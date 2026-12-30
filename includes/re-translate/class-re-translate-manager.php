<?php
/**
 * Tracks source changes via compact source-to-target MD5 mappings and
 * dispatches incremental re-translation through Bulk_Process.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Re_Translate;

use TranslateSense\Includes\Content\Parser\Content_Parser;
use TranslateSense\Includes\Content\Parser\Custom_Fields\Custom_Field_Parser;
use TranslateSense\Includes\Content\Parser\Media\Media_Parser;
use TranslateSense\Includes\Content\Parser\Taxonomy\Taxonomy_Parser;
use TranslateSense\Includes\Database\Hashing_Db;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\XML\Custom_Field_Rule_Resolver;
use TranslateSense\Includes\XML\Xml_Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates compact v2 `source_hash_key => target_hash` manifest diffs,
 * target integrity verification (`hash_equals()`), collector lifecycle, and
 * optional background re-translation dispatch via Bulk_Process.
 */
class Re_Translate_Manager {

	/**
	 * Post meta key storing cached outdated change counts on each target post.
	 */
	public const OUTDATED_META_KEY = '_translatesense_outdated_changes';

	/**
	 * Manifest helper.
	 *
	 * @var Re_Translate_Manifest
	 */
	private $manifest;

	/**
	 * Change detector.
	 *
	 * @var Re_Translate_Change_Detector
	 */
	private $detector;

	/**
	 * Active in-memory manifest collectors isolated by target post ID.
	 *
	 * @var array<int, Re_Translate_Manifest_Collector>
	 */
	private $collectors = array();

	/**
	 * Constructor.
	 *
	 * @param Re_Translate_Manifest|null        $manifest Optional manifest service.
	 * @param Re_Translate_Change_Detector|null $detector Optional change detector.
	 */
	public function __construct(
		?Re_Translate_Manifest $manifest = null,
		?Re_Translate_Change_Detector $detector = null
	) {
		$this->manifest = $manifest instanceof Re_Translate_Manifest ? $manifest : new Re_Translate_Manifest();
		$this->detector = $detector instanceof Re_Translate_Change_Detector ? $detector : new Re_Translate_Change_Detector( $this->manifest );
	}

	/**
	 * Backfill missing manifests on target posts linked to a saved source post
	 * via `_translatesense_source_id`, and delete cached outdated counts
	 * (`_translatesense_outdated_changes`) without recalculating on save.
	 *
	 * Never overwrites an existing manifest and never auto-triggers re-translation.
	 * Pass `$source_override` (pre-save snapshot of `post_content`, `elementor_data`,
	 * `post_title`, `post_excerpt`) when called from `save_post` so newly inserted
	 * blocks/widgets are NOT baked into the baseline manifest.
	 *
	 * @param int   $source_post_id  Source post ID.
	 * @param array $source_override Optional pre-save source snapshot.
	 * @return int Number of target manifests initialized.
	 */
	public function sync_missing_target_manifests( int $source_post_id, array $source_override = array() ): int {
		$targets = $this->get_target_posts_by_lang( $source_post_id );

		if ( empty( $targets ) ) {
			return 0;
		}

		$initialized = 0;
		foreach ( $targets as $target_post_id ) {
			$existing = metadata_exists( 'post', $target_post_id, Re_Translate_Manifest::META_KEY )
				? get_post_meta( $target_post_id, Re_Translate_Manifest::META_KEY, true )
				: null;

			if ( is_array( $existing ) && ! empty( $existing ) ) {
				continue;
			}

			$this->mark_target_synced( $source_post_id, $target_post_id, $source_override );
			++$initialized;
		}

		$this->clear_target_outdated_cache( $source_post_id, $targets );

		return $initialized;
	}

	/**
	 * Delete cached outdated change counts (`_translatesense_outdated_changes`)
	 * on all linked target posts when a source post is saved or updated.
	 *
	 * @param int   $source_post_id Source post ID.
	 * @param int[] $targets        Optional pre-fetched target post IDs.
	 * @return int Number of target cache entries deleted.
	 */
	public function clear_target_outdated_cache( int $source_post_id, array $targets = array() ): int {
		if ( $source_post_id <= 0 ) {
			return 0;
		}

		if ( empty( $targets ) ) {
			$targets = $this->get_target_posts_by_lang( $source_post_id );
		}

		if ( empty( $targets ) ) {
			return 0;
		}

		$cleared = 0;
		foreach ( $targets as $target_post_id ) {
			$target_post_id = absint( $target_post_id );
			if ( $target_post_id <= 0 ) {
				continue;
			}
			if ( metadata_exists( 'post', $target_post_id, self::OUTDATED_META_KEY ) ) {
				delete_post_meta( $target_post_id, self::OUTDATED_META_KEY );
				++$cleared;
			}
		}

		return $cleared;
	}

	/**
	 * Check whether a target post has the `_translatesense_translated` meta flag.
	 *
	 * @param int $target_post_id Target post ID.
	 * @return bool
	 */
	public function is_target_translated( int $target_post_id ): bool {
		if ( $target_post_id <= 0 ) {
			return false;
		}

		return metadata_exists( 'post', $target_post_id, '_translatesense_translated' )
			&& ! empty( get_post_meta( $target_post_id, '_translatesense_translated', true ) );
	}

	/**
	 * Return cached outdated change details for a target post, lazily computing
	 * and persisting `_translatesense_outdated_changes` on cache miss.
	 *
	 * Only checks re-translation diff and saves cache when the target post has
	 * `_translatesense_translated` meta and a valid saved manifest.
	 *
	 * @param int $target_post_id Translated target post ID.
	 * @param int $source_post_id Optional source post ID (auto-resolved when 0).
	 * @return array{is_outdated: bool, total: int, modified: int, added: int, removed: int, title: int, excerpt: int, post_name: int, meta_fields: int}
	 */
	public function get_or_update_outdated_details( int $target_post_id, int $source_post_id = 0 ): array {
		$empty = array(
			'is_outdated' => false,
			'total'       => 0,
			'modified'    => 0,
			'added'       => 0,
			'removed'     => 0,
			'title'       => 0,
			'excerpt'     => 0,
			'post_name'   => 0,
			'meta_fields' => 0,
		);

		if ( $target_post_id <= 0 || ! $this->is_target_translated( $target_post_id ) ) {
			return $empty;
		}

		if ( metadata_exists( 'post', $target_post_id, self::OUTDATED_META_KEY ) ) {
			return $this->get_cached_outdated_details( $target_post_id );
		}

		if ( ! metadata_exists( 'post', $target_post_id, Re_Translate_Manifest::META_KEY ) ) {
			return $empty;
		}

		$manifest = $this->manifest->read( $target_post_id );
		if (
			is_wp_error( $manifest )
			|| ( empty( $manifest['content'] ) && '' === $manifest['title'] && '' === $manifest['excerpt'] && '' === $manifest['post_name'] && empty( $manifest['meta_fields'] ) )
		) {
			return $empty;
		}

		if ( $source_post_id <= 0 ) {
			$source_post_id = absint( get_post_meta( $target_post_id, '_translatesense_source_id', true ) );
			if ( $source_post_id <= 0 && Polylang_Bridge::is_polylang_active() ) {
				$default_lang = Polylang_Bridge::get_default_language();
				$translations = (array) Polylang_Bridge::get_post_translations( $target_post_id );
				if ( '' !== (string) $default_lang && ! empty( $translations[ $default_lang ] ) ) {
					$candidate = absint( $translations[ $default_lang ] );
					if ( $candidate > 0 && $candidate !== $target_post_id ) {
						$source_post_id = $candidate;
					}
				}
			}
		}

		if ( $source_post_id <= 0 ) {
			return $empty;
		}

		$current_keys      = $this->build_hash_keys( $this->extract_occurrences( $source_post_id ) );
		$source_group_data = $this->build_block_group_map( $source_post_id, true );
		$source_blocks     = isset( $source_group_data['blocks'] ) && is_array( $source_group_data['blocks'] ) ? $source_group_data['blocks'] : array();
		$diff              = $this->detector->diff_hashes( $manifest['content'], $current_keys );

		$modified_count = 0;
		$added_count    = 0;
		$removed_count  = 0;

		if ( ! empty( $source_blocks ) ) {
			$baseline_hashes = $manifest['content'];
			$target_blocks   = $this->build_target_block_signatures( $target_post_id );

			foreach ( $source_blocks as &$s_blk ) {
				$expected = array();
				foreach ( $s_blk['source_keys'] as $s_key ) {
					if ( isset( $baseline_hashes[ $s_key ] ) ) {
						$expected[ $baseline_hashes[ $s_key ] ] = true;
					}
				}
				$s_blk['expected_targets'] = $expected;
			}
			unset( $s_blk );

			$block_action_map = ! empty( $target_blocks )
				? $this->align_block_sequences( $source_blocks, $target_blocks )
				: array();
			$moved_to_indices = array();
			$moved_from_idxs  = array();

			if ( ! empty( $target_blocks ) && ! empty( $block_action_map ) ) {
				foreach ( $this->detect_block_moves( $source_blocks, $target_blocks, $block_action_map ) as $mv ) {
					$moved_to_indices[ (int) $mv['to_index'] ]  = true;
					$moved_from_idxs[ (int) $mv['from_index'] ] = true;
				}
			}

			foreach ( $source_blocks as $block_index => $s_blk ) {
				if ( isset( $moved_to_indices[ (int) $block_index ] ) ) {
					continue;
				}

				$is_dirty      = false;
				$has_unchanged = false;
				$has_modified  = false;
				foreach ( $s_blk['source_keys'] as $s_key ) {
					if ( isset( $diff['modified'][ $s_key ] ) ) {
						$is_dirty     = true;
						$has_modified = true;
					} elseif ( isset( $diff['added'][ $s_key ] ) ) {
						$is_dirty = true;
					} else {
						$has_unchanged = true;
					}
				}

				if ( ! $is_dirty ) {
					continue;
				}

				$action = isset( $block_action_map[ $block_index ]['action'] )
					? $block_action_map[ $block_index ]['action']
					: ( ( $has_unchanged || $has_modified ) ? 'update' : 'insert' );

				if ( 'insert' === $action ) {
					++$added_count;
				} else {
					++$modified_count;
				}
			}

			if ( ! empty( $diff['removed'] ) ) {
				if ( ! empty( $target_blocks ) && ! empty( $block_action_map ) ) {
					$matched_targets = $moved_from_idxs;
					foreach ( $block_action_map as $info ) {
						if ( 'update' === $info['action'] && null !== $info['target_index'] ) {
							$matched_targets[ (int) $info['target_index'] ] = true;
						}
					}
					foreach ( $target_blocks as $t_idx => $t_blk ) {
						if ( ! isset( $matched_targets[ (int) $t_idx ] ) && ! empty( $t_blk['target_hashes'] ) ) {
							++$removed_count;
						}
					}
				} else {
					$removed_count = count( $diff['removed'] );
				}
			}
		} else {
			// Classic Editor fallback: no top-level block structure.
			$modified_count = count( $diff['modified'] );
			$added_count    = count( $diff['added'] );
			$removed_count  = count( $diff['removed'] );
		}

		$title_changed   = $this->has_source_hash_changed( $manifest['title'], $this->extract_title_hash( $source_post_id ) ) ? 1 : 0;
		$excerpt_changed = $this->has_source_hash_changed( $manifest['excerpt'], $this->extract_excerpt_hash( $source_post_id ) ) ? 1 : 0;

		$meta_changed = 0;
		if ( ! empty( $manifest['meta_fields'] ) ) {
			$current_meta = $this->extract_meta_fields( $source_post_id );
			foreach ( $manifest['meta_fields'] as $meta_key => $saved_hash ) {
				if ( ! array_key_exists( $meta_key, $current_meta ) || ! hash_equals( strtolower( $saved_hash ), strtolower( $current_meta[ $meta_key ] ) ) ) {
					++$meta_changed;
				}
			}
			foreach ( $current_meta as $meta_key => $cur_hash ) {
				if ( ! array_key_exists( $meta_key, $manifest['meta_fields'] ) ) {
					++$meta_changed;
				}
			}
		}

		// `post_name` stays saved in the manifest for Pro, but is excluded from Free
		// outdated counts and UI in both bulk and editor re-translation.
		$total   = $modified_count + $added_count + $removed_count + $title_changed + $excerpt_changed + $meta_changed;
		$details = array(
			'is_outdated' => $total > 0,
			'total'       => $total,
			'modified'    => $modified_count,
			'added'       => $added_count,
			'removed'     => $removed_count,
			'title'       => $title_changed,
			'excerpt'     => $excerpt_changed,
			'post_name'   => 0,
			'meta_fields' => $meta_changed,
		);

		// Cache both outdated and up-to-date results so subsequent lookups hit meta only
		// until the source post is next updated (which deletes this key).
		update_post_meta( $target_post_id, self::OUTDATED_META_KEY, $details );

		return $details;
	}

	/**
	 * Read cached outdated change counts stored on a target post (zero extraction cost).
	 *
	 * @param int $target_post_id Translated target post ID.
	 * @return array{is_outdated: bool, total: int, modified: int, added: int, removed: int, title: int, excerpt: int, post_name: int, meta_fields: int}
	 */
	public function get_cached_outdated_details( int $target_post_id ): array {
		$empty = array(
			'is_outdated' => false,
			'total'       => 0,
			'modified'    => 0,
			'added'       => 0,
			'removed'     => 0,
			'title'       => 0,
			'excerpt'     => 0,
			'post_name'   => 0,
			'meta_fields' => 0,
		);

		if ( $target_post_id <= 0 ) {
			return $empty;
		}

		$cached = get_post_meta( $target_post_id, self::OUTDATED_META_KEY, true );
		if ( ! is_array( $cached ) || empty( $cached['is_outdated'] ) ) {
			return $empty;
		}

		$total = max( 0, absint( $cached['total'] ?? 0 ) - absint( $cached['post_name'] ?? 0 ) );
		if ( $total <= 0 ) {
			return $empty;
		}

		return array(
			'is_outdated' => true,
			'total'       => $total,
			'modified'    => absint( $cached['modified'] ?? 0 ),
			'added'       => absint( $cached['added'] ?? 0 ),
			'removed'     => absint( $cached['removed'] ?? 0 ),
			'title'       => absint( $cached['title'] ?? 0 ),
			'excerpt'     => absint( $cached['excerpt'] ?? 0 ),
			'post_name'   => 0,
			'meta_fields' => absint( $cached['meta_fields'] ?? 0 ),
		);
	}

	/**
	 * Delete stored manifests from all target posts translated from a deleted source post.
	 *
	 * @param int $source_post_id Deleted source post ID.
	 * @return int Number of target manifests removed.
	 */
	public function delete_target_manifests( int $source_post_id ): int {
		$targets = $this->get_target_posts_by_lang( $source_post_id );
		if ( empty( $targets ) ) {
			return 0;
		}

		$removed = 0;
		foreach ( $targets as $target_post_id ) {
			if ( metadata_exists( 'post', $target_post_id, Re_Translate_Manifest::META_KEY ) ) {
				delete_post_meta( $target_post_id, Re_Translate_Manifest::META_KEY );
				++$removed;
			}
			delete_post_meta( $target_post_id, self::OUTDATED_META_KEY );
		}

		return $removed;
	}

	/**
	 * Save compact `source_hash_key => target_hash` mapping after an editor save
	 * finalizes translation (zero re-translation; extracts current source & target once).
	 *
	 * @param int   $source_post_id  Source post ID.
	 * @param int   $target_post_id  Translated target post ID.
	 * @param array $source_override Optional pre-save source snapshot.
	 */
	public function mark_target_synced( int $source_post_id, int $target_post_id, array $source_override = array() ): void {
		if ( $source_post_id <= 0 || $target_post_id <= 0 || $source_post_id === $target_post_id ) {
			return;
		}

		$collector = $this->create_collector( $source_post_id, $target_post_id );

		try {
			$this->populate_collector_from_posts( $collector, $source_post_id, $target_post_id, $source_override );

			$collector->commit_batch(
				'default',
				array(
					'is_full_commit' => true,
					'check_source'   => false,
				)
			);
			delete_post_meta( $target_post_id, self::OUTDATED_META_KEY );
		} finally {
			$this->release_collector( $target_post_id );
		}
	}

	/**
	 * Populate a collector from the persisted source and target post occurrences
	 * so bulk and editor manifests always use identical keys and duplicate suffixes.
	 *
	 * @param Re_Translate_Manifest_Collector $collector       Active collector.
	 * @param int                             $source_post_id  Source post ID.
	 * @param int                             $target_post_id  Persisted target post ID.
	 * @param array                           $source_override Optional pre-save source snapshot.
	 * @return bool True when source occurrences/meta were extracted and staged.
	 */
	public function populate_collector_from_posts(
		Re_Translate_Manifest_Collector $collector,
		int $source_post_id,
		int $target_post_id,
		array $source_override = array()
	): bool {
		if ( $source_post_id <= 0 || $target_post_id <= 0 ) {
			return false;
		}

		$override_content = null;
		if ( array_key_exists( 'elementor_data', $source_override ) ) {
			$override_content = $source_override['elementor_data'];
		} elseif ( array_key_exists( 'post_content', $source_override ) ) {
			$override_content = $source_override['post_content'];
		}
		$override_title     = array_key_exists( 'post_title', $source_override ) ? (string) $source_override['post_title'] : null;
		$override_excerpt   = array_key_exists( 'post_excerpt', $source_override ) ? (string) $source_override['post_excerpt'] : null;
		$override_post_name = array_key_exists( 'post_name', $source_override ) ? (string) $source_override['post_name'] : null;

		$source_items     = $this->extract_occurrences( $source_post_id, false, $override_content );
		$target_items     = $this->extract_occurrences( $target_post_id );
		$source_title     = null !== $override_title
			? ( '' === trim( $override_title ) ? '' : $this->hash_value( $override_title ) )
			: $this->extract_title_hash( $source_post_id );
		$source_excerpt   = null !== $override_excerpt
			? ( '' === trim( $override_excerpt ) ? '' : $this->hash_value( $override_excerpt ) )
			: $this->extract_excerpt_hash( $source_post_id );
		$source_post_name = null !== $override_post_name
			? ( '' === trim( $override_post_name ) ? '' : $this->hash_value( $override_post_name ) )
			: $this->extract_post_name_hash( $source_post_id );
		$source_meta      = $this->extract_meta_fields( $source_post_id );
		$source_taxonomy  = $this->extract_taxonomy_ids( $source_post_id );
		$source_featured  = $this->extract_featured_image_id( $source_post_id );
		$source_gallery   = $this->extract_product_gallery_ids( $source_post_id );

		if (
			empty( $source_items )
			&& '' === $source_title
			&& '' === $source_excerpt
			&& '' === $source_post_name
			&& empty( $source_meta )
			&& empty( $source_taxonomy )
			&& 0 === $source_featured
			&& empty( $source_gallery )
		) {
			return false;
		}

		$collector->reset_batch( 'default' );

		if ( '' !== $source_title ) {
			$collector->record_title( $source_title );
		}

		if ( '' !== $source_excerpt ) {
			$collector->record_excerpt( $source_excerpt );
		}

		if ( '' !== $source_post_name ) {
			$collector->record_post_name( $source_post_name );
		}

		foreach ( $source_meta as $meta_path => $src_hash ) {
			$collector->record_meta_field( $meta_path, $src_hash );
		}

		if ( ! empty( $source_taxonomy ) ) {
			$collector->record_taxonomy( $source_taxonomy );
		}

		if ( $source_featured > 0 ) {
			$collector->record_featured_image( $source_featured );
		}

		if ( ! empty( $source_gallery ) ) {
			$collector->record_product_gallery( $source_gallery );
		}

		if ( ! empty( $source_items ) && ! empty( $target_items ) ) {
			foreach ( $source_items as $idx => $src ) {
				$target_item = $target_items[ $idx ] ?? null;
				$has_target  = is_array( $target_item ) && '' !== (string) ( $target_item['hash'] ?? '' );

				$collector->record_hash_pair(
					(string) $src['hash'],
					$has_target ? (string) $target_item['hash'] : '',
					$has_target
				);
			}
		}

		return true;
	}

	/**
	 * Extract normalized MD5 hash for a post's title.
	 *
	 * @param int $post_id Post ID.
	 * @return string MD5 digest or empty string when blank/missing.
	 */
	public function extract_title_hash( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post || ! isset( $post->post_title ) ) {
			return '';
		}

		$title = (string) $post->post_title;
		return '' === trim( $title ) ? '' : $this->hash_value( $title );
	}

	/**
	 * Extract normalized MD5 hash for a post's excerpt.
	 *
	 * @param int $post_id Post ID.
	 * @return string MD5 digest or empty string when blank/missing.
	 */
	public function extract_excerpt_hash( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post || ! isset( $post->post_excerpt ) ) {
			return '';
		}

		$excerpt = (string) $post->post_excerpt;

		return '' === trim( $excerpt ) ? '' : $this->hash_value( $excerpt );
	}

	/**
	 * Extract normalized MD5 hash for a post's slug (`post_name`).
	 *
	 * @param int $post_id Post ID.
	 * @return string MD5 digest or empty string when blank/missing.
	 */
	public function extract_post_name_hash( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post || ! isset( $post->post_name ) ) {
			return '';
		}

		$post_name = (string) $post->post_name;

		return '' === trim( $post_name ) ? '' : $this->hash_value( $post_name );
	}

	/**
	 * Extract assigned source taxonomy term IDs grouped by taxonomy slug,
	 * reusing Taxonomy_Parser (excludes internal Polylang taxonomies).
	 *
	 * @param int $post_id Source post ID.
	 * @return array<string, int[]>
	 */
	public function extract_taxonomy_ids( int $post_id ): array {
		if ( $post_id <= 0 || ! class_exists( Taxonomy_Parser::class ) ) {
			return array();
		}

		$taxonomy_ids = array();

		$term_tree = Taxonomy_Parser::get_post_term_tree( $post_id );
		foreach ( $term_tree as $taxonomy => $terms ) {
			$ids = array();
			foreach ( (array) $terms as $term ) {
				if ( is_object( $term ) && isset( $term->term_id ) ) {
					$ids[] = absint( $term->term_id );
				}
			}
			$ids = $this->manifest->sanitize_id_list( $ids );
			if ( ! empty( $ids ) ) {
				$taxonomy_ids[ sanitize_key( (string) $taxonomy ) ] = $ids;
			}
		}

		$non_translatable = Taxonomy_Parser::get_post_non_translatable_terms( $post_id );
		foreach ( $non_translatable as $taxonomy => $term_ids ) {
			$ids = $this->manifest->sanitize_id_list( (array) $term_ids );
			if ( ! empty( $ids ) ) {
				$taxonomy_ids[ sanitize_key( (string) $taxonomy ) ] = $ids;
			}
		}

		return $this->manifest->sanitize_taxonomy_map( $taxonomy_ids );
	}

	/**
	 * Extract the source post's featured image attachment ID.
	 *
	 * @param int $post_id Source post ID.
	 * @return int Attachment ID or 0 when none is set.
	 */
	public function extract_featured_image_id( int $post_id ): int {
		if ( $post_id <= 0 || ! function_exists( 'get_post_thumbnail_id' ) ) {
			return 0;
		}

		return absint( get_post_thumbnail_id( $post_id ) );
	}

	/**
	 * Extract WooCommerce product gallery attachment IDs, reusing Media_Parser.
	 *
	 * @param int $post_id Source product post ID.
	 * @return int[]
	 */
	public function extract_product_gallery_ids( int $post_id ): array {
		if ( $post_id <= 0 || ! class_exists( Media_Parser::class ) ) {
			return array();
		}

		return $this->manifest->sanitize_id_list( Media_Parser::get_product_gallery_image_ids( $post_id ) );
	}

	/**
	 * Extract normalized MD5 hashes for translation-supported custom fields
	 * using the existing Custom_Field_Parser and XML rule resolver.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, string> Map of `meta_path => md5_hash`.
	 */
	public function extract_meta_fields( int $post_id ): array {
		if (
			$post_id <= 0
			|| ! class_exists( Custom_Field_Parser::class )
			|| ! class_exists( Custom_Field_Rule_Resolver::class )
			|| ! class_exists( Xml_Engine::class )
		) {
			return array();
		}

		if ( method_exists( Polylang_Bridge::class, 'is_custom_fields_sync_enabled' ) && Polylang_Bridge::is_custom_fields_sync_enabled() ) {
			return array();
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$editor         = Content_Parser::detect_builder( (string) $post->post_content, $post_id );
		$fields         = Custom_Field_Parser::get_post_fields( $post_id, $editor );
		$user_rules     = Xml_Engine::get_user_custom_field_rules( $editor );
		$resolved_rules = Custom_Field_Rule_Resolver::resolve_all_rules( $fields, $user_rules );
		$strings        = Custom_Field_Parser::extract_strings( $post_id, $fields, $resolved_rules, Custom_Field_Parser::MAX_DEPTH, $user_rules );
		$hashes         = array();

		foreach ( $strings as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$path  = isset( $entry['path'] ) ? (string) $entry['path'] : '';
			$value = isset( $entry['value'] ) ? (string) $entry['value'] : '';
			if ( '' === $path || '' === trim( $value ) ) {
				continue;
			}
			$hashes[ $path ] = $this->hash_value( $value );
		}

		return $hashes;
	}

	/**
	 * Check whether a single source-only hash field (title, excerpt, post_name) changed
	 * compared against the saved source baseline hash.
	 *
	 * @param string $baseline_hash Saved source MD5 hash.
	 * @param string $current_hash  Current source MD5 hash.
	 * @return bool
	 */
	private function has_source_hash_changed( string $baseline_hash, string $current_hash ): bool {
		if ( '' === $baseline_hash || '' === $current_hash ) {
			return false;
		}

		return ! hash_equals( strtolower( $baseline_hash ), strtolower( $current_hash ) );
	}

	/**
	 * Check whether any translatable meta field was added, modified, or removed.
	 *
	 * @param array<string, string> $baseline_meta Saved `meta_path => source_hash` map.
	 * @param array<string, string> $current_meta  Current `meta_path => source_hash` map.
	 * @return bool
	 */
	private function has_meta_fields_changed( array $baseline_meta, array $current_meta ): bool {
		if ( empty( $baseline_meta ) && empty( $current_meta ) ) {
			return false;
		}

		if ( empty( $baseline_meta ) ) {
			return false;
		}

		foreach ( $current_meta as $path => $cur_hash ) {
			if ( ! isset( $baseline_meta[ $path ] ) || ! hash_equals( strtolower( $baseline_meta[ $path ] ), strtolower( $cur_hash ) ) ) {
				return true;
			}
		}

		foreach ( $baseline_meta as $path => $unused ) {
			if ( ! array_key_exists( $path, $current_meta ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Create an isolated in-memory manifest collector for a source/target post pair.
	 *
	 * @param int    $source_post_id     Source post ID.
	 * @param int    $target_post_id     Existing target post ID, or 0 for a new target post.
	 * @param string $source_fingerprint Optional pre-captured source fingerprint.
	 * @return Re_Translate_Manifest_Collector
	 */
	public function create_collector( int $source_post_id, int $target_post_id = 0, string $source_fingerprint = '' ): Re_Translate_Manifest_Collector {
		$collector = new Re_Translate_Manifest_Collector(
			$source_post_id,
			$target_post_id,
			$this->manifest,
			$this,
			$source_fingerprint
		);

		if ( $target_post_id > 0 ) {
			$this->collectors[ $target_post_id ] = $collector;
		}

		return $collector;
	}

	/**
	 * Bind a collector instance to a target post ID in the active registry.
	 *
	 * @param int                             $target_post_id Target post ID.
	 * @param Re_Translate_Manifest_Collector $collector      Active collector instance.
	 */
	public function register_collector( int $target_post_id, Re_Translate_Manifest_Collector $collector ): void {
		if ( $target_post_id > 0 ) {
			$collector->set_target_post_id( $target_post_id );
			$this->collectors[ $target_post_id ] = $collector;
		}
	}

	/**
	 * Retrieve the active collector bound to a target post ID, if any.
	 *
	 * @param int $target_post_id Target post ID.
	 * @return Re_Translate_Manifest_Collector|null
	 */
	public function get_collector( int $target_post_id ): ?Re_Translate_Manifest_Collector {
		return $this->collectors[ $target_post_id ] ?? null;
	}

	/**
	 * Release a target post's collector from memory after commit or rollback.
	 *
	 * @param int $target_post_id Target post ID.
	 */
	public function release_collector( int $target_post_id ): void {
		unset( $this->collectors[ $target_post_id ] );
	}

	/**
	 * Compute a lightweight fingerprint of the source post's current revision/content
	 * to reject stale commits if the source post changed during translation.
	 *
	 * @param int         $source_post_id Source post ID.
	 * @param string|null $editor         Optional pre-detected editor type.
	 * @param mixed       $content        Optional pre-loaded content or Elementor data.
	 * @return string MD5 fingerprint or empty string if post is unavailable.
	 */
	public function capture_source_fingerprint( int $source_post_id, ?string $editor = null, $content = null ): string {
		if ( $source_post_id <= 0 ) {
			return '';
		}

		$post = get_post( $source_post_id );
		if ( ! $post ) {
			return '';
		}

		$editor_type = null !== $editor && '' !== $editor
			? $editor
			: Content_Parser::detect_builder( (string) $post->post_content, $source_post_id );

		if ( null === $content ) {
			if ( 'elementor' === $editor_type ) {
				$raw     = get_post_meta( $source_post_id, '_elementor_data', true );
				$content = is_string( $raw ) ? $raw : (string) wp_json_encode( $raw );
			} else {
				$content = (string) $post->post_content;
			}
		} elseif ( ! is_string( $content ) ) {
			$content = (string) wp_json_encode( $content );
		}

		$normalized = trim( str_replace( array( "\r\n", "\r" ), "\n", $content ) );
		$modified   = isset( $post->post_modified_gmt ) ? (string) $post->post_modified_gmt : '';

		return md5( $modified . '|' . $editor_type . '|' . $normalized );
	}

	/**
	 * Extract normalized occurrences by reusing the existing Content_Parser builder
	 * with post_id=0 and lang='' so extraction never writes packages to the DB.
	 *
	 * @param int   $post_id          Post ID.
	 * @param bool  $include_payload  When true, include source/value/package_hash for synthesizing missing live items.
	 * @param mixed $override_content Optional pre-save content or Elementor data override.
	 * @return array<int, array<string, mixed>>
	 */
	public function extract_occurrences( int $post_id, bool $include_payload = false, $override_content = null ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$raw_content = null !== $override_content ? $override_content : (string) $post->post_content;
		$editor      = Content_Parser::detect_builder( is_string( $raw_content ) ? $raw_content : (string) $post->post_content, $post_id );
		$builder     = Content_Parser::get_builder( $editor );
		if ( ! $builder ) {
			return array();
		}

		if ( null !== $override_content ) {
			$content = $override_content;
		} elseif ( 'elementor' === $editor ) {
			$content = get_post_meta( $post_id, '_elementor_data', true );
		} else {
			$content = (string) $post->post_content;
		}

		$raw_items   = $builder->parse( $content, 0, '' );
		$occurrences = array();
		$index       = 0;

		foreach ( $raw_items as $item ) {
			$value = isset( $item['value'] ) ? (string) $item['value'] : '';
			if ( '' === trim( $value ) ) {
				continue;
			}
			$name  = isset( $item['name'] ) ? (string) $item['name'] : '';
			$key   = isset( $item['key'] ) ? (string) $item['key'] : '';
			$entry = array(
				'index' => $index,
				'hash'  => $this->hash_value( $value, $name, $key ),
				'name'  => $name,
				'key'   => $key,
			);
			if ( $include_payload ) {
				$entry['package_hash'] = isset( $item['hash'] ) ? (string) $item['hash'] : '';
				$entry['source']       = isset( $item['source'] ) ? (string) $item['source'] : $value;
				$entry['value']        = $value;
			}
			$occurrences[] = $entry;
			++$index;
		}

		return $occurrences;
	}

	/**
	 * Detect unchanged blocks/widgets whose content matches a baseline target block
	 * but moved out of LCS order (so the client can reposition them without re-translating).
	 *
	 * @param array $source_blocks    Source block descriptors from build_block_group_map().
	 * @param array $target_blocks    Target block descriptors from build_target_block_signatures().
	 * @param array $block_action_map Alignment map returned by align_block_sequences().
	 * @return array<int, array{block_name: string, from_index: int, to_index: int}>
	 */
	private function detect_block_moves( array $source_blocks, array $target_blocks, array $block_action_map ): array {
		$matched_targets = array();
		foreach ( $block_action_map as $info ) {
			if ( 'update' === $info['action'] && null !== $info['target_index'] ) {
				$matched_targets[ (int) $info['target_index'] ] = true;
			}
		}

		$unmatched_targets = array();
		foreach ( $target_blocks as $t_idx => $t_blk ) {
			if ( ! isset( $matched_targets[ $t_idx ] ) && ! empty( $t_blk['target_hashes'] ) ) {
				$unmatched_targets[ $t_idx ] = $t_blk;
			}
		}

		if ( empty( $unmatched_targets ) ) {
			return array();
		}

		$moves = array();
		foreach ( $source_blocks as $s_idx => $s_blk ) {
			if ( ! isset( $block_action_map[ $s_idx ] ) || 'insert' !== $block_action_map[ $s_idx ]['action'] ) {
				continue;
			}
			if ( empty( $s_blk['expected_targets'] ) ) {
				continue;
			}

			foreach ( $unmatched_targets as $t_idx => $t_blk ) {
				if ( $s_blk['name'] !== $t_blk['name'] ) {
					continue;
				}
				$overlap = false;
				foreach ( $s_blk['expected_targets'] as $hash => $unused ) {
					if ( isset( $t_blk['target_hashes'][ $hash ] ) ) {
						$overlap = true;
						break;
					}
				}
				if ( $overlap ) {
					$moves[] = array(
						'block_name' => (string) $s_blk['name'],
						'from_index' => (int) $t_idx,
						'to_index'   => (int) $s_idx,
					);
					unset( $unmatched_targets[ $t_idx ] );
					break;
				}
			}
		}

		usort(
			$moves,
			static function ( array $a, array $b ): int {
				return $a['to_index'] <=> $b['to_index'];
			}
		);

		return $moves;
	}

	/**
	 * Build ordered source hash keys (with `_0`, `_1`, ... suffixes for duplicates).
	 *
	 * @param array<int, array{hash: string}> $occurrences Extracted occurrences.
	 * @return array<int, string>
	 */
	public function build_hash_keys( array $occurrences ): array {
		$counts = array();
		$keys   = array();

		foreach ( $occurrences as $occ ) {
			$hash = isset( $occ['hash'] ) ? (string) $occ['hash'] : '';
			if ( '' === $hash ) {
				continue;
			}
			$keys[] = Re_Translate_Manifest::next_hash_key( $hash, $counts );
		}

		return $keys;
	}

	/**
	 * Return linked target post IDs translated from the source post with TranslateSense
	 * (strictly matched via `_translatesense_source_id`).
	 *
	 * @param int $source_post_id Source post ID.
	 * @return array<string, int>
	 */
	public function get_target_posts_by_lang( int $source_post_id ): array {
		if ( ! Polylang_Bridge::is_polylang_active() ) {
			return array();
		}

		$targets = array();

		foreach ( (array) Polylang_Bridge::get_post_translations( $source_post_id ) as $lang => $post_id ) {
			$post_id = absint( $post_id );
			$lang    = sanitize_key( (string) $lang );
			if ( $post_id <= 0 || '' === $lang || $post_id === $source_post_id ) {
				continue;
			}
			$linked_source = absint( get_post_meta( $post_id, '_translatesense_source_id', true ) );
			if ( $linked_source === $source_post_id ) {
				$targets[ $lang ] = $post_id;
			}
		}

		return $targets;
	}

	/**
	 * Compute the canonical MD5 hash consistent across extraction and diffing.
	 *
	 * @param string $value Raw or filtered string value.
	 * @param string $name  Optional block, widget, or classic unit name.
	 * @param string $key   Unused optional key kept for signature compatibility.
	 * @return string
	 */
	public function hash_value( string $value, string $name = '', string $key = '' ): string {
		return Re_Translate_Manifest::hash_content( $value, $name, $key );
	}

	/**
	 * Build a hash => list of `{ group_id, block_index, block_name }` entries
	 * mapping every content occurrence to its top-level Gutenberg block or Elementor widget.
	 *
	 * @param int  $source_post_id   Source post ID.
	 * @param bool $include_sequence When true, returns `['map' => ..., 'blocks' => array[]]`.
	 * @return array
	 */
	private function build_block_group_map( int $source_post_id, bool $include_sequence = false ): array {
		$empty = $include_sequence ? array(
			'map'    => array(),
			'blocks' => array(),
		) : array();

		if ( $source_post_id <= 0 ) {
			return $empty;
		}

		$post = get_post( $source_post_id );
		if ( ! $post ) {
			return $empty;
		}

		$editor  = Content_Parser::detect_builder( (string) $post->post_content, $source_post_id );
		$builder = Content_Parser::get_builder( $editor );
		if ( ! $builder ) {
			return $empty;
		}

		$map           = array();
		$block_list    = array();
		$source_counts = array();

		if ( 'gutenberg' === $editor && function_exists( 'parse_blocks' ) ) {
			$blocks      = parse_blocks( (string) $post->post_content );
			$block_index = 0;

			foreach ( $blocks as $block ) {
				if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
					continue;
				}

				$block_name  = (string) $block['blockName'];
				$items       = $builder->parse( array( $block ), 0, '' );
				$source_keys = array();

				foreach ( $items as $item ) {
					$value = isset( $item['value'] ) ? (string) $item['value'] : '';
					if ( '' === trim( $value ) ) {
						continue;
					}
					$item_name           = ! empty( $item['name'] ) ? (string) $item['name'] : $block_name;
					$item_key            = isset( $item['key'] ) ? (string) $item['key'] : '';
					$base_hash           = $this->hash_value( $value, $item_name, $item_key );
					$source_keys[]       = Re_Translate_Manifest::next_hash_key( $base_hash, $source_counts );
					$map[ $base_hash ][] = array(
						'group_id'    => 'gb_' . $block_index,
						'block_index' => $block_index,
						'block_name'  => $block_name,
					);
				}

				$block_list[] = array(
					'name'        => $block_name,
					'source_keys' => $source_keys,
				);

				++$block_index;
			}

			return $include_sequence ? array(
				'map'    => $map,
				'blocks' => $block_list,
			) : $map;
		}

		if ( 'elementor' === $editor ) {
			$raw_meta = get_post_meta( $source_post_id, '_elementor_data', true );
			$elements = is_string( $raw_meta ) ? json_decode( $raw_meta, true ) : $raw_meta;
			if ( ! is_array( $elements ) ) {
				return $empty;
			}

			$widget_index = 0;
			$walk         = function ( array $nodes ) use ( &$walk, &$widget_index, &$map, &$block_list, &$source_counts, $builder ): void {
				foreach ( $nodes as $node ) {
					if ( ! is_array( $node ) ) {
						continue;
					}
					$el_type = isset( $node['elType'] ) ? (string) $node['elType'] : '';
					if ( 'widget' === $el_type ) {
						$widget_name = isset( $node['widgetType'] ) ? (string) $node['widgetType'] : 'widget';
						$items       = $builder->parse( array( $node ), 0, '' );
						$source_keys = array();

						foreach ( $items as $item ) {
							$value = isset( $item['value'] ) ? (string) $item['value'] : '';
							if ( '' === trim( $value ) ) {
								continue;
							}
							$item_name           = ! empty( $item['name'] ) ? (string) $item['name'] : $widget_name;
							$item_key            = isset( $item['key'] ) ? (string) $item['key'] : '';
							$base_hash           = $this->hash_value( $value, $item_name, $item_key );
							$source_keys[]       = Re_Translate_Manifest::next_hash_key( $base_hash, $source_counts );
							$map[ $base_hash ][] = array(
								'group_id'    => 'el_' . $widget_index,
								'block_index' => $widget_index,
								'block_name'  => $widget_name,
							);
						}

						$block_list[] = array(
							'name'        => $widget_name,
							'source_keys' => $source_keys,
						);

						++$widget_index;
					}
					if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
						$walk( $node['elements'] );
					}
				}
			};
			$walk( $elements );
		}

		return $include_sequence ? array(
			'map'    => $map,
			'blocks' => $block_list,
		) : $map;
	}

	/**
	 * Extract ordered target block/widget signatures (name + normalized target content hashes)
	 * so weighted LCS can anchor unchanged blocks before pairing modified blocks.
	 *
	 * @param int $post_id Target post ID.
	 * @return array<int, array{name: string, target_hashes: array<string, bool>}>
	 */
	private function build_target_block_signatures( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$editor     = Content_Parser::detect_builder( (string) $post->post_content, $post_id );
		$builder    = Content_Parser::get_builder( $editor );
		$signatures = array();

		if ( 'gutenberg' === $editor && function_exists( 'parse_blocks' ) ) {
			foreach ( parse_blocks( (string) $post->post_content ) as $block ) {
				if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
					continue;
				}
				$t_hashes = array();
				if ( $builder ) {
					foreach ( $builder->parse( array( $block ), 0, '' ) as $item ) {
						$val = isset( $item['value'] ) ? (string) $item['value'] : '';
						if ( '' !== trim( $val ) ) {
							$t_name = ! empty( $item['name'] ) ? (string) $item['name'] : (string) $block['blockName'];
							$t_key  = isset( $item['key'] ) ? (string) $item['key'] : '';
							$t_hashes[ $this->hash_value( $val, $t_name, $t_key ) ] = true;
						}
					}
				}
				$signatures[] = array(
					'name'          => (string) $block['blockName'],
					'target_hashes' => $t_hashes,
				);
			}
			return $signatures;
		}

		if ( 'elementor' === $editor ) {
			$raw_meta = get_post_meta( $post_id, '_elementor_data', true );
			$elements = is_string( $raw_meta ) ? json_decode( $raw_meta, true ) : $raw_meta;
			if ( ! is_array( $elements ) ) {
				return array();
			}

			$walk = function ( array $nodes ) use ( &$walk, &$signatures, $builder ): void {
				foreach ( $nodes as $node ) {
					if ( ! is_array( $node ) ) {
						continue;
					}
					if ( 'widget' === ( $node['elType'] ?? '' ) ) {
						$t_hashes = array();
						if ( $builder ) {
							foreach ( $builder->parse( array( $node ), 0, '' ) as $item ) {
								$val = isset( $item['value'] ) ? (string) $item['value'] : '';
								if ( '' !== trim( $val ) ) {
									$t_name = ! empty( $item['name'] ) ? (string) $item['name'] : ( isset( $node['widgetType'] ) ? (string) $node['widgetType'] : 'widget' );
									$t_key  = isset( $item['key'] ) ? (string) $item['key'] : '';
									$t_hashes[ $this->hash_value( $val, $t_name, $t_key ) ] = true;
								}
							}
						}
						$signatures[] = array(
							'name'          => isset( $node['widgetType'] ) ? (string) $node['widgetType'] : 'widget',
							'target_hashes' => $t_hashes,
						);
					}
					if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
						$walk( $node['elements'] );
					}
				}
			};
			$walk( $elements );
		}

		return $signatures;
	}

	/**
	 * Align source and target top-level blocks/widgets using weighted LCS.
	 *
	 * Matches where both block type AND expected target hashes overlap score 1000
	 * (anchoring unchanged blocks tightly so a newly inserted block of the same
	 * type is never mistaken for an update of an existing unchanged block).
	 * Same-type matches without target-hash overlap score 1 (pairing modified blocks).
	 *
	 * @param array<int, array{name: string, expected_targets: array<string, bool>}> $source_blocks Source block descriptors.
	 * @param array<int, array{name: string, target_hashes: array<string, bool>}>    $target_blocks Target block descriptors.
	 * @return array<int, array{action: string, target_index: ?int}>
	 */
	private function align_block_sequences( array $source_blocks, array $target_blocks ): array {
		$m = count( $source_blocks );
		$n = count( $target_blocks );

		if ( 0 === $m ) {
			return array();
		}

		$match_score = static function ( array $s_blk, array $t_blk ): int {
			if ( $s_blk['name'] !== $t_blk['name'] ) {
				return 0;
			}
			if ( ! empty( $s_blk['expected_targets'] ) && ! empty( $t_blk['target_hashes'] ) ) {
				foreach ( $s_blk['expected_targets'] as $hash => $unused ) {
					if ( isset( $t_blk['target_hashes'][ $hash ] ) ) {
						return 1000;
					}
				}
			}
			return 1;
		};

		$dp = array_fill( 0, $m + 1, array_fill( 0, $n + 1, 0 ) );
		for ( $i = $m - 1; $i >= 0; --$i ) {
			for ( $j = $n - 1; $j >= 0; --$j ) {
				$score = $match_score( $source_blocks[ $i ], $target_blocks[ $j ] );
				if ( $score > 0 ) {
					$dp[ $i ][ $j ] = max(
						$dp[ $i + 1 ][ $j + 1 ] + $score,
						$dp[ $i + 1 ][ $j ],
						$dp[ $i ][ $j + 1 ]
					);
				} else {
					$dp[ $i ][ $j ] = max( $dp[ $i + 1 ][ $j ], $dp[ $i ][ $j + 1 ] );
				}
			}
		}

		$map = array();
		$i   = 0;
		$j   = 0;

		while ( $i < $m && $j < $n ) {
			$score = $match_score( $source_blocks[ $i ], $target_blocks[ $j ] );
			if ( $score > 0 && $dp[ $i ][ $j ] === $dp[ $i + 1 ][ $j + 1 ] + $score ) {
				$map[ $i ] = array(
					'action'       => 'update',
					'target_index' => $j,
				);
				++$i;
				++$j;
			} elseif ( $dp[ $i + 1 ][ $j ] >= $dp[ $i ][ $j + 1 ] ) {
				$map[ $i ] = array(
					'action'       => 'insert',
					'target_index' => null,
				);
				++$i;
			} else {
				++$j;
			}
		}

		while ( $i < $m ) {
			$map[ $i ] = array(
				'action'       => 'insert',
				'target_index' => null,
			);
			++$i;
		}

		return $map;
	}
}
