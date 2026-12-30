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

		$title_changed     = $this->has_source_hash_changed( $manifest['title'], $this->extract_title_hash( $source_post_id ) ) ? 1 : 0;
		$excerpt_changed   = $this->has_source_hash_changed( $manifest['excerpt'], $this->extract_excerpt_hash( $source_post_id ) ) ? 1 : 0;
		$post_name_changed = $this->has_source_hash_changed( $manifest['post_name'], $this->extract_post_name_hash( $source_post_id ) ) ? 1 : 0;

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

		$total   = $modified_count + $added_count + $removed_count + $title_changed + $excerpt_changed + $post_name_changed + $meta_changed;
		$details = array(
			'is_outdated' => $total > 0,
			'total'       => $total,
			'modified'    => $modified_count,
			'added'       => $added_count,
			'removed'     => $removed_count,
			'title'       => $title_changed,
			'excerpt'     => $excerpt_changed,
			'post_name'   => $post_name_changed,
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
		if ( ! is_array( $cached ) || empty( $cached['is_outdated'] ) || (int) ( $cached['total'] ?? 0 ) <= 0 ) {
			return $empty;
		}

		return array(
			'is_outdated' => true,
			'total'       => absint( $cached['total'] ?? 0 ),
			'modified'    => absint( $cached['modified'] ?? 0 ),
			'added'       => absint( $cached['added'] ?? 0 ),
			'removed'     => absint( $cached['removed'] ?? 0 ),
			'title'       => absint( $cached['title'] ?? 0 ),
			'excerpt'     => absint( $cached['excerpt'] ?? 0 ),
			'post_name'   => absint( $cached['post_name'] ?? 0 ),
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
	 * Verify a target post's current translated value against its saved baseline target hash.
	 *
	 * @param int                        $target_post_id       Target post ID.
	 * @param string                     $source_hash_key      Associative source hash key (`<md5>` or `<md5>_<n>`).
	 * @param string                     $current_target_value Current translated string content.
	 * @param array<string, string>|null $hashes               Optional pre-loaded hashes map.
	 * @param string                     $name                 Optional block, widget, or classic unit name.
	 * @param string                     $key                  Optional node/attribute key (for Classic Editor node index position).
	 * @return array{status: string, expected_hash: ?string, actual_hash: string}
	 */
	public function verify_target_occurrence(
		int $target_post_id,
		string $source_hash_key,
		string $current_target_value,
		?array $hashes = null,
		string $name = '',
		string $key = ''
	): array {
		if ( null === $hashes ) {
			$manifest = $this->manifest->read( $target_post_id );
			$hashes   = ( ! is_wp_error( $manifest ) && isset( $manifest['content'] ) ) ? $manifest['content'] : array();
		}

		$expected = array_key_exists( $source_hash_key, $hashes ) ? (string) $hashes[ $source_hash_key ] : null;

		return $this->detector->verify_target_hash( $expected, $current_target_value, $name, $key );
	}

	/**
	 * Filter extracted source strings down to changed/new top-level Gutenberg blocks
	 * or Elementor widgets using the compact v2 `source_hash_key => target_hash` map.
	 *
	 * Always diffs document-ordered source occurrences against the document-ordered
	 * baseline manifest (never trusting `/extract-strings` sort order), and aligns
	 * top-level source vs. target block/widget types with LCS so a modified existing
	 * block shifted by an insertion above it is classified as `update`, not `insert`.
	 *
	 * @param int    $target_post_id Translated target post ID.
	 * @param array  $strings        Strings from `/extract-strings`.
	 * @param string $target_lang    Target language slug.
	 * @param int    $source_post_id Optional source post ID for block/widget grouping.
	 * @return array{strings: array, has_manifest: bool}
	 */
	public function filter_changed_strings( int $target_post_id, array $strings, string $target_lang = '', int $source_post_id = 0 ): array {
		$manifest = $this->manifest->read( $target_post_id );
		if (
			is_wp_error( $manifest )
			|| ( empty( $manifest['content'] ) && '' === $manifest['title'] && '' === $manifest['excerpt'] && '' === $manifest['post_name'] && empty( $manifest['meta_fields'] ) )
		) {
			return array(
				'strings'      => $strings,
				'has_manifest' => false,
			);
		}

		$baseline_hashes    = $manifest['content'];
		$baseline_title     = $manifest['title'];
		$baseline_excerpt   = $manifest['excerpt'];
		$baseline_post_name = $manifest['post_name'];
		$baseline_meta      = $manifest['meta_fields'];
		$lang               = '' !== $target_lang ? $target_lang : (string) Polylang_Bridge::get_post_language( $target_post_id );
		if ( $source_post_id <= 0 ) {
			$source_post_id = absint( get_post_meta( $target_post_id, '_translatesense_source_id', true ) );
		}

		// Diff TRUE document-ordered source occurrences against the baseline manifest
		// so md5-sorted `/extract-strings` output never corrupts positional matching.
		$source_occurrences = $source_post_id > 0 ? $this->extract_occurrences( $source_post_id, true ) : array();

		$doc_diff_by_hash = array();
		$use_doc_order    = ! empty( $source_occurrences );
		$target_items     = null; // Lazily loaded only if we need target hash verification.

		if ( $use_doc_order ) {
			$doc_keys = $this->build_hash_keys( $source_occurrences );
			$doc_diff = $this->detector->diff_hashes( $baseline_hashes, $doc_keys );

			foreach ( $source_occurrences as $pos => $occ ) {
				$s_key     = $doc_keys[ $pos ];
				$base_hash = $occ['hash'];

				if ( isset( $doc_diff['modified'][ $s_key ] ) ) {
					$mod_info = $doc_diff['modified'][ $s_key ];
					$entry    = array(
						'dirty'               => true,
						'change_type'         => 'update',
						'source_hash'         => Re_Translate_Manifest::strip_hash_suffix( $s_key ),
						'position'            => $mod_info['new_index'],
						'target_index'        => $mod_info['old_index'],
						'target_verification' => 'unverified',
						'target_conflict'     => false,
						'occurrence'          => $occ,
					);

					if ( null === $target_items ) {
						$target_items = $this->extract_occurrences( $target_post_id );
					}
					$old_idx       = (int) $mod_info['old_index'];
					$actual_target = isset( $target_items[ $old_idx ]['hash'] ) ? (string) $target_items[ $old_idx ]['hash'] : '';
					$expected_t    = $mod_info['expected_target_hash'];

					if ( null !== $expected_t && '' !== $expected_t ) {
						if ( '' !== $actual_target && hash_equals( $expected_t, $actual_target ) ) {
							$entry['target_verification'] = 'match';
						} else {
							$entry['target_verification'] = 'conflict';
							$entry['target_conflict']     = true;
						}
					}

					$doc_diff_by_hash[ $base_hash ][] = $entry;
				} elseif ( isset( $doc_diff['added'][ $s_key ] ) ) {
					$doc_diff_by_hash[ $base_hash ][] = array(
						'dirty'        => true,
						'change_type'  => 'insert',
						'source_hash'  => Re_Translate_Manifest::strip_hash_suffix( $s_key ),
						'position'     => $doc_diff['added'][ $s_key ],
						'target_index' => null,
						'occurrence'   => $occ,
					);
				} else {
					$doc_diff_by_hash[ $base_hash ][] = array(
						'dirty'       => false,
						'change_type' => 'update',
					);
				}
			}
		}

		// Separate core metadata/custom fields from body content strings.
		$changed_meta    = array();
		$content_entries = array();
		$current_keys    = array();
		$source_counts   = array();

		foreach ( $strings as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$name  = isset( $item['name'] ) ? (string) $item['name'] : '';
			$value = isset( $item['value'] ) ? (string) $item['value'] : '';
			if ( '' === trim( $value ) ) {
				continue;
			}

			if ( 'post_name' === $name ) {
				if ( '' !== $baseline_post_name ) {
					$cur_hash = $this->hash_value( $value );
					if ( ! hash_equals( strtolower( $baseline_post_name ), $cur_hash ) ) {
						$item['change_type']  = 'update';
						$item['source_hash']  = $cur_hash;
						$changed_meta[ $idx ] = $item;
					}
				}
				continue;
			}

			if ( 'post_title' === $name ) {
				$cur_hash = $this->hash_value( $value );
				if ( '' !== $baseline_title ) {
					if ( ! hash_equals( strtolower( $baseline_title ), $cur_hash ) ) {
						$item['change_type']  = 'update';
						$item['source_hash']  = $cur_hash;
						$changed_meta[ $idx ] = $item;
					}
					continue;
				}
				// Title hash not recorded yet: fall back to cache check.
				$cached = ( '' !== $lang && class_exists( Hashing_Db::class ) )
					? Hashing_Db::get_cached_translation( md5( $value ), $lang )
					: null;
				if ( null === $cached || '' === trim( $cached ) ) {
					$item['change_type']  = 'update';
					$changed_meta[ $idx ] = $item;
				}
				continue;
			}

			if ( 0 === strpos( $name, 'custom_field' ) ) {
				$meta_key = isset( $item['key'] ) ? (string) $item['key'] : '';
				$cur_hash = $this->hash_value( $value );
				if ( ! empty( $baseline_meta ) && '' !== $meta_key ) {
					if ( isset( $baseline_meta[ $meta_key ] ) ) {
						if ( ! hash_equals( strtolower( $baseline_meta[ $meta_key ] ), $cur_hash ) ) {
							$item['change_type']  = 'update';
							$item['source_hash']  = $cur_hash;
							$changed_meta[ $idx ] = $item;
						}
					} else {
						$item['change_type']  = 'insert';
						$item['source_hash']  = $cur_hash;
						$changed_meta[ $idx ] = $item;
					}
					continue;
				}
				// Meta field hashes not recorded yet: fall back to cache check.
				$cached = ( '' !== $lang && class_exists( Hashing_Db::class ) )
					? Hashing_Db::get_cached_translation( md5( $value ), $lang )
					: null;
				if ( null === $cached || '' === trim( $cached ) ) {
					$item['change_type']  = 'update';
					$changed_meta[ $idx ] = $item;
				}
				continue;
			}

			if ( 'post_excerpt' === $name ) {
				$cur_hash = $this->hash_value( $value );
				if ( '' !== $baseline_excerpt ) {
					if ( ! hash_equals( strtolower( $baseline_excerpt ), $cur_hash ) ) {
						$item['change_type']  = 'update';
						$item['source_hash']  = $cur_hash;
						$changed_meta[ $idx ] = $item;
					}
					continue;
				}
				// Excerpt hash not recorded yet: fall back to cache check.
				$cached = ( '' !== $lang && class_exists( Hashing_Db::class ) )
					? Hashing_Db::get_cached_translation( md5( $value ), $lang )
					: null;
				if ( null === $cached || '' === trim( $cached ) ) {
					$item['change_type']  = 'update';
					$changed_meta[ $idx ] = $item;
				}
				continue;
			}

			$key               = isset( $item['key'] ) ? (string) $item['key'] : '';
			$base_hash         = $this->hash_value( $value, $name, $key );
			$source_key        = Re_Translate_Manifest::next_hash_key( $base_hash, $source_counts );
			$current_keys[]    = $source_key;
			$content_entries[] = array(
				'idx'        => $idx,
				'item'       => $item,
				'base_hash'  => $base_hash,
				'source_key' => $source_key,
			);
		}

		$diff = $use_doc_order ? null : $this->detector->diff_hashes( $baseline_hashes, $current_keys );

		// Map content occurrences to top-level Gutenberg blocks or Elementor widgets
		// and align source vs. target blocks using weighted LCS (unchanged blocks whose
		// expected target hashes match actual target blocks anchor strongly so a newly
		// inserted block of the same type can never steal an existing unchanged block).
		$group_data    = $this->build_block_group_map( $source_post_id, true );
		$group_map     = $group_data['map'];
		$source_blocks = $group_data['blocks'];
		$target_blocks = ( $target_post_id > 0 && ! empty( $source_blocks ) )
			? $this->build_target_block_signatures( $target_post_id )
			: array();

		// Annotate each source block with expected target hashes for its baseline-matched strings.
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

		$block_action_map = ( ! empty( $source_blocks ) && ! empty( $target_blocks ) )
			? $this->align_block_sequences( $source_blocks, $target_blocks )
			: array();

		$group_cursor      = array();
		$doc_cursor        = array();
		$template_by_hash  = array();
		$dirty_groups      = array();
		$group_has_old     = array();
		$group_has_sync    = array();
		$group_has_conflct = array();
		$processed         = array();

		foreach ( $content_entries as $entry ) {
			$idx        = $entry['idx'];
			$item       = $entry['item'];
			$base_hash  = $entry['base_hash'];
			$source_key = $entry['source_key'];

			if ( ! isset( $template_by_hash[ $base_hash ] ) ) {
				$template_by_hash[ $base_hash ] = $item;
			}

			$group = null;
			if ( ! empty( $group_map[ $base_hash ] ) ) {
				$cursor = $group_cursor[ $base_hash ] ?? 0;
				if ( isset( $group_map[ $base_hash ][ $cursor ] ) ) {
					$group                      = $group_map[ $base_hash ][ $cursor ];
					$group_cursor[ $base_hash ] = $cursor + 1;
				} else {
					$group = $group_map[ $base_hash ][0];
				}
			}

			$is_dirty    = false;
			$change_type = 'update';
			$is_conflict = false;

			if ( $use_doc_order ) {
				$d_cursor = $doc_cursor[ $base_hash ] ?? 0;
				$d_entry  = $doc_diff_by_hash[ $base_hash ][ $d_cursor ] ?? null;
				if ( null !== $d_entry ) {
					$doc_cursor[ $base_hash ] = $d_cursor + 1;
					if ( ! empty( $d_entry['dirty'] ) ) {
						$is_dirty             = true;
						$change_type          = $d_entry['change_type'];
						$item['change_type']  = $change_type;
						$item['source_hash']  = Re_Translate_Manifest::strip_hash_suffix( $d_entry['source_hash'] );
						$item['position']     = $d_entry['position'];
						$item['target_index'] = $d_entry['target_index'];
						if ( isset( $d_entry['target_verification'] ) ) {
							$item['target_verification'] = $d_entry['target_verification'];
						}
						if ( ! empty( $d_entry['target_conflict'] ) ) {
							$item['target_conflict'] = true;
							$is_conflict             = true;
						}
					} else {
						$item['change_type'] = 'update';
					}
				} else {
					$item_type = isset( $item['type'] ) ? (string) $item['type'] : '';
					if ( ! in_array( $item_type, array( 'media', 'taxonomy' ), true ) ) {
						// Stale package row no longer present in live parsed source content
						// (e.g. after a core-config.xml rule change); live occurrences are
						// synthesized below with accurate block_index/block_name/position.
						continue;
					}
					$is_dirty             = true;
					$change_type          = 'insert';
					$item['change_type']  = 'insert';
					$item['source_hash']  = Re_Translate_Manifest::strip_hash_suffix( $source_key );
					$item['target_index'] = null;
				}
			} elseif ( isset( $diff['modified'][ $source_key ] ) ) {
				$mod_info             = $diff['modified'][ $source_key ];
				$change_type          = 'update';
				$item['change_type']  = 'update';
				$item['source_hash']  = Re_Translate_Manifest::strip_hash_suffix( $source_key );
				$item['position']     = $mod_info['new_index'];
				$item['target_index'] = $mod_info['old_index'];
				$is_dirty             = true;

				if ( null === $target_items ) {
					$target_items = $this->extract_occurrences( $target_post_id );
				}

				$old_idx       = (int) $mod_info['old_index'];
				$actual_target = isset( $target_items[ $old_idx ]['hash'] ) ? (string) $target_items[ $old_idx ]['hash'] : '';
				$expected_t    = $mod_info['expected_target_hash'];

				if ( null === $expected_t || '' === $expected_t ) {
					$item['target_verification'] = 'unverified';
				} elseif ( '' !== $actual_target && hash_equals( $expected_t, $actual_target ) ) {
					$item['target_verification'] = 'match';
				} else {
					$item['target_verification'] = 'conflict';
					$item['target_conflict']     = true;
					$is_conflict                 = true;
				}
			} elseif ( isset( $diff['added'][ $source_key ] ) ) {
				$change_type          = 'insert';
				$item['change_type']  = 'insert';
				$item['source_hash']  = Re_Translate_Manifest::strip_hash_suffix( $source_key );
				$item['position']     = $diff['added'][ $source_key ];
				$item['target_index'] = null;
				$is_dirty             = true;
			} else {
				// Unchanged or purely moved occurrence: never re-translate.
				$item['change_type'] = 'update';
			}

			if ( null !== $group ) {
				$gid                 = $group['group_id'];
				$item['block_index'] = $group['block_index'];
				$item['block_name']  = $group['block_name'];

				if ( $is_dirty ) {
					$dirty_groups[ $gid ] = true;
					if ( 'update' === $change_type ) {
						$group_has_old[ $gid ] = true;
					}
					if ( $is_conflict ) {
						$group_has_conflct[ $gid ] = true;
					}
				} else {
					$group_has_sync[ $gid ] = true;
				}
			}

			$processed[ $idx ] = array(
				'item'     => $item,
				'is_dirty' => $is_dirty,
				'group_id' => null !== $group ? $group['group_id'] : null,
			);
		}

		// Synthesize duplicate occurrences that `Hashing_Db::get_post_package()` deduplicated
		// by `package_hash`. Without this, inserting a second block with identical content
		// (e.g. a duplicate `essential-blocks/timeline` at index 23 matching existing index 21)
		// leaves the new occurrence unconsumed in `$doc_diff_by_hash` and omitted from output.
		$extra_processed = array();
		if ( $use_doc_order ) {
			foreach ( $doc_diff_by_hash as $base_hash => $d_list ) {
				$consumed = $doc_cursor[ $base_hash ] ?? 0;
				$total    = count( $d_list );
				if ( $consumed >= $total ) {
					continue;
				}

				for ( $d_idx = $consumed; $d_idx < $total; ++$d_idx ) {
					$d_entry = $d_list[ $d_idx ];
					if ( empty( $d_entry['dirty'] ) ) {
						continue;
					}

					if ( isset( $template_by_hash[ $base_hash ] ) ) {
						$syn_item = $template_by_hash[ $base_hash ];
					} elseif ( ! empty( $d_entry['occurrence'] ) && is_array( $d_entry['occurrence'] ) ) {
						$occ      = $d_entry['occurrence'];
						$occ_val  = isset( $occ['value'] ) ? (string) $occ['value'] : '';
						$occ_name = isset( $occ['name'] ) ? (string) $occ['name'] : '';
						$syn_item = array(
							'hash'        => '' !== (string) ( $occ['package_hash'] ?? '' ) ? (string) $occ['package_hash'] : md5( $occ_name . '|' . $occ_val ),
							'name'        => $occ_name,
							'key'         => isset( $occ['key'] ) ? (string) $occ['key'] : '',
							'source'      => isset( $occ['source'] ) ? (string) $occ['source'] : $occ_val,
							'value'       => $occ_val,
							'string_hash' => md5( $occ_val ),
						);
					} else {
						continue;
					}
					$syn_change_type          = $d_entry['change_type'];
					$syn_item['change_type']  = $syn_change_type;
					$syn_item['source_hash']  = Re_Translate_Manifest::strip_hash_suffix( $d_entry['source_hash'] );
					$syn_item['position']     = $d_entry['position'];
					$syn_item['target_index'] = $d_entry['target_index'];
					$syn_is_conflict          = false;

					if ( isset( $d_entry['target_verification'] ) ) {
						$syn_item['target_verification'] = $d_entry['target_verification'];
					}
					if ( ! empty( $d_entry['target_conflict'] ) ) {
						$syn_item['target_conflict'] = true;
						$syn_is_conflict             = true;
					}

					$syn_group = null;
					if ( ! empty( $group_map[ $base_hash ] ) ) {
						$syn_group = $group_map[ $base_hash ][ $d_idx ] ?? $group_map[ $base_hash ][ count( $group_map[ $base_hash ] ) - 1 ];
					}

					if ( null !== $syn_group ) {
						$syn_gid                  = $syn_group['group_id'];
						$syn_item['block_index']  = $syn_group['block_index'];
						$syn_item['block_name']   = $syn_group['block_name'];
						$dirty_groups[ $syn_gid ] = true;
						if ( 'update' === $syn_change_type ) {
							$group_has_old[ $syn_gid ] = true;
						}
						if ( $syn_is_conflict ) {
							$group_has_conflct[ $syn_gid ] = true;
						}
					}

					$extra_processed[] = array(
						'item'     => $syn_item,
						'is_dirty' => true,
						'group_id' => null !== $syn_group ? $syn_group['group_id'] : null,
					);
				}
			}
		}

		$finalize_entry = static function ( array $entry ) use ( $dirty_groups, $block_action_map, $group_has_sync, $group_has_old, $group_has_conflct ): ?array {
			$gid = $entry['group_id'];

			if ( null !== $gid && isset( $dirty_groups[ $gid ] ) ) {
				$item        = $entry['item'];
				$block_index = isset( $item['block_index'] ) ? (int) $item['block_index'] : -1;

				// Prefer structural source-vs-target block alignment when available so an
				// existing block shifted by an insertion above is always `update` and carries
				// its original physical `target_block_index` before insertions run.
				if ( isset( $block_action_map[ $block_index ] ) ) {
					$item['change_type'] = $block_action_map[ $block_index ]['action'];
					if ( 'insert' === $item['change_type'] ) {
						// A brand-new block has no existing target block to conflict with.
						unset( $item['target_conflict'], $item['target_verification'] );
						$item['target_index'] = null;
					} elseif ( null !== $block_action_map[ $block_index ]['target_index'] ) {
						$item['target_block_index'] = (int) $block_action_map[ $block_index ]['target_index'];
					}
				} else {
					$item['change_type'] = ( ! empty( $group_has_sync[ $gid ] ) || ! empty( $group_has_old[ $gid ] ) )
						? 'update'
						: ( $item['change_type'] ?? 'insert' );
				}
				if ( 'insert' !== $item['change_type'] && ! empty( $group_has_conflct[ $gid ] ) ) {
					$item['target_conflict']     = true;
					$item['target_verification'] = 'conflict';
				}
				return $item;
			}

			if ( null === $gid && $entry['is_dirty'] ) {
				return $entry['item'];
			}

			return null;
		};

		$filtered = array();
		foreach ( $strings as $idx => $unused ) {
			if ( isset( $changed_meta[ $idx ] ) ) {
				$filtered[] = $changed_meta[ $idx ];
				continue;
			}

			if ( ! isset( $processed[ $idx ] ) ) {
				continue;
			}

			$final_item = $finalize_entry( $processed[ $idx ] );
			if ( null !== $final_item ) {
				$filtered[] = $final_item;
			}
		}

		foreach ( $extra_processed as $entry ) {
			$final_item = $finalize_entry( $entry );
			if ( null !== $final_item ) {
				$filtered[] = $final_item;
			}
		}

		$block_moves = array();
		if ( ! empty( $source_blocks ) && ! empty( $target_blocks ) ) {
			foreach ( $this->detect_block_moves( $source_blocks, $target_blocks, $block_action_map ) as $mv ) {
				$block_moves[] = $mv;
				// Unchanged moved block is repositioned on the client, never inserted/re-translated.
				unset( $block_action_map[ $mv['to_index'] ] );
			}
		}

		return array(
			'strings'      => $filtered,
			'has_manifest' => true,
			'block_moves'  => $block_moves,
		);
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
	 * Check whether a target post has any pending incremental source changes
	 * compared against its saved v2 hash baseline.
	 *
	 * @param int $target_post_id Translated target post ID.
	 * @return bool
	 */
	public function has_pending_changes( int $target_post_id ): bool {
		$manifest = $this->manifest->read( $target_post_id );
		if (
			is_wp_error( $manifest )
			|| ( empty( $manifest['content'] ) && '' === $manifest['title'] && '' === $manifest['excerpt'] && '' === $manifest['post_name'] && empty( $manifest['meta_fields'] ) )
		) {
			return false;
		}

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

		if ( $source_post_id <= 0 ) {
			return false;
		}

		$current_keys = $this->build_hash_keys( $this->extract_occurrences( $source_post_id ) );
		$diff         = $this->detector->diff_hashes( $manifest['content'], $current_keys );

		if ( $this->detector->has_actionable_changes( $diff ) ) {
			return true;
		}

		if ( $this->has_source_hash_changed( $manifest['title'], $this->extract_title_hash( $source_post_id ) ) ) {
			return true;
		}

		if ( $this->has_source_hash_changed( $manifest['excerpt'], $this->extract_excerpt_hash( $source_post_id ) ) ) {
			return true;
		}

		if ( $this->has_source_hash_changed( $manifest['post_name'], $this->extract_post_name_hash( $source_post_id ) ) ) {
			return true;
		}

		return $this->has_meta_fields_changed( $manifest['meta_fields'], $this->extract_meta_fields( $source_post_id ) );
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
	 * @param string $key   Optional node/attribute key (for Classic Editor node index position).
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
