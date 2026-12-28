<?php
/**
 * Tracks source changes via compact source-to-target SHA-256 mappings and
 * dispatches incremental re-translation through Bulk_Process.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Re_Translate;

use TranslateSense\Includes\Bulk\Bulk_Process;
use TranslateSense\Includes\Content\Parser\Content_Parser;
use TranslateSense\Includes\Database\Hashing_Db;
use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;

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
	 * Compare a saved source post against each target post's saved hash baseline
	 * without mutating target baselines prior to successful re-translation.
	 *
	 * @param int $source_post_id Source post ID.
	 * @return array{changed_languages: string[], batch_id: string, skipped: bool}
	 */
	public function handle_source_update( int $source_post_id ): array {
		$result = array(
			'changed_languages' => array(),
			'batch_id'          => '',
			'skipped'           => false,
		);

		$targets = $this->get_target_posts_by_lang( $source_post_id );
		if ( empty( $targets ) ) {
			$result['skipped'] = true;
			return $result;
		}

		$current_items = $this->extract_occurrences( $source_post_id );
		$current_keys  = $this->build_hash_keys( $current_items );
		$changed_langs = array();

		foreach ( $targets as $lang => $target_post_id ) {
			$manifest = $this->manifest->read( $target_post_id );
			if ( is_wp_error( $manifest ) || empty( $manifest['hashes'] ) ) {
				continue;
			}

			$diff = $this->detector->diff_hashes( $manifest['hashes'], $current_keys );
			if ( $this->detector->has_actionable_changes( $diff ) ) {
				$changed_langs[] = $lang;
			}
		}

		if ( empty( $changed_langs ) ) {
			return $result;
		}

		$result['changed_languages'] = $changed_langs;

		/**
		 * Whether to automatically enqueue background Bulk_Process jobs on source save.
		 * Defaults to false so target baselines remain intact for editor Re-Translate.
		 *
		 * @param bool  $auto_queue     Whether to auto-queue background re-translation.
		 * @param int   $source_post_id Source post ID.
		 * @param array $changed_langs  Target language slugs with pending changes.
		 */
		if ( ! apply_filters( 'translatesense_auto_retranslate_on_save', false, $source_post_id, $changed_langs ) ) {
			return $result;
		}

		$provider = $this->resolve_server_provider();
		if ( '' === $provider ) {
			return $result;
		}

		$batch = Bulk_Process::create_batch(
			array( $source_post_id ),
			$changed_langs,
			$provider,
			array( 'force_retranslate' => true )
		);

		$result['batch_id'] = isset( $batch['batch_id'] ) ? (string) $batch['batch_id'] : '';

		return $result;
	}

	/**
	 * Save compact `source_hash_key => target_hash` mapping after an editor save
	 * finalizes translation (zero re-translation; extracts current source & target once).
	 *
	 * @param int $source_post_id Source post ID.
	 * @param int $target_post_id Translated target post ID.
	 */
	public function mark_target_synced( int $source_post_id, int $target_post_id ): void {
		if ( $source_post_id <= 0 || $target_post_id <= 0 || $source_post_id === $target_post_id ) {
			return;
		}

		$source_items = $this->extract_occurrences( $source_post_id );
		$target_items = $this->extract_occurrences( $target_post_id );
		$collector    = $this->create_collector( $source_post_id, $target_post_id );

		try {
			foreach ( $source_items as $idx => $src ) {
				$target_item = $target_items[ $idx ] ?? null;
				$has_target  = is_array( $target_item ) && '' !== (string) ( $target_item['hash'] ?? '' );

				$collector->record_hash_pair(
					(string) $src['hash'],
					$has_target ? (string) $target_item['hash'] : '',
					$has_target
				);
			}

			$collector->commit_batch(
				'default',
				array(
					'is_full_commit' => true,
					'check_source'   => false,
				)
			);
		} finally {
			$this->release_collector( $target_post_id );
		}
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
	 * @return string SHA-256 fingerprint or empty string if post is unavailable.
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

		return hash( 'sha256', $modified . '|' . $editor_type . '|' . $normalized );
	}

	/**
	 * Extract normalized occurrences by reusing the existing Content_Parser builder
	 * with post_id=0 and lang='' so extraction never writes packages to the DB.
	 *
	 * @param int  $post_id         Post ID.
	 * @param bool $include_payload When true, include source/value/package_hash for synthesizing missing live items.
	 * @return array<int, array<string, mixed>>
	 */
	public function extract_occurrences( int $post_id, bool $include_payload = false ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$editor  = Content_Parser::detect_builder( (string) $post->post_content, $post_id );
		$builder = Content_Parser::get_builder( $editor );
		if ( ! $builder ) {
			return array();
		}

		$content = ( 'elementor' === $editor )
			? get_post_meta( $post_id, '_elementor_data', true )
			: (string) $post->post_content;

		$raw_items   = $builder->parse( $content, 0, '' );
		$occurrences = array();
		$index       = 0;

		foreach ( $raw_items as $item ) {
			$value = isset( $item['value'] ) ? (string) $item['value'] : '';
			if ( '' === trim( $value ) ) {
				continue;
			}
			$entry = array(
				'index' => $index,
				'hash'  => $this->hash_value( $value ),
				'name'  => isset( $item['name'] ) ? (string) $item['name'] : '',
				'key'   => isset( $item['key'] ) ? (string) $item['key'] : '',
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
	 * @param string                     $source_hash_key      Associative source hash key (`<sha256>` or `<sha256>_<n>`).
	 * @param string                     $current_target_value Current translated string content.
	 * @param array<string, string>|null $hashes               Optional pre-loaded hashes map.
	 * @return array{status: string, expected_hash: ?string, actual_hash: string}
	 */
	public function verify_target_occurrence(
		int $target_post_id,
		string $source_hash_key,
		string $current_target_value,
		?array $hashes = null
	): array {
		if ( null === $hashes ) {
			$manifest = $this->manifest->read( $target_post_id );
			$hashes   = ( ! is_wp_error( $manifest ) && isset( $manifest['hashes'] ) ) ? $manifest['hashes'] : array();
		}

		$expected = array_key_exists( $source_hash_key, $hashes ) ? (string) $hashes[ $source_hash_key ] : null;

		return $this->detector->verify_target_hash( $expected, $current_target_value );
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
		if ( is_wp_error( $manifest ) || empty( $manifest['hashes'] ) ) {
			return array(
				'strings'      => $strings,
				'has_manifest' => false,
			);
		}

		$baseline_hashes = $manifest['hashes'];
		$lang            = '' !== $target_lang ? $target_lang : (string) Polylang_Bridge::get_post_language( $target_post_id );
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
			if ( '' === trim( $value ) || 'post_name' === $name ) {
				continue;
			}

			if ( in_array( $name, array( 'post_title', 'post_excerpt' ), true ) || 0 === strpos( $name, 'custom_field' ) ) {
				$cached = ( '' !== $lang && class_exists( Hashing_Db::class ) )
					? Hashing_Db::get_cached_translation( md5( $value ), $lang )
					: null;
				if ( null === $cached || '' === trim( $cached ) ) {
					$item['change_type']  = 'update';
					$changed_meta[ $idx ] = $item;
				}
				continue;
			}

			$base_hash         = $this->hash_value( $value );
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
		if ( is_wp_error( $manifest ) || empty( $manifest['hashes'] ) ) {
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
		$diff         = $this->detector->diff_hashes( $manifest['hashes'], $current_keys );

		return $this->detector->has_actionable_changes( $diff );
	}

	/**
	 * Return linked translated post IDs keyed by language slug.
	 *
	 * @param int $source_post_id Source post ID.
	 * @return array<string, int>
	 */
	public function get_target_posts_by_lang( int $source_post_id ): array {
		if ( ! Polylang_Bridge::is_polylang_active() ) {
			return array();
		}

		$targets      = array();
		$source_lang  = Polylang_Bridge::get_post_language( $source_post_id );
		$default_lang = Polylang_Bridge::get_default_language();
		$is_default   = ( '' !== (string) $source_lang && $source_lang === $default_lang );

		foreach ( (array) Polylang_Bridge::get_post_translations( $source_post_id ) as $lang => $post_id ) {
			$post_id = absint( $post_id );
			$lang    = sanitize_key( (string) $lang );
			if ( $post_id <= 0 || '' === $lang || $post_id === $source_post_id ) {
				continue;
			}
			$linked_source = absint( get_post_meta( $post_id, '_translatesense_source_id', true ) );
			if ( $linked_source === $source_post_id || ( 0 === $linked_source && $is_default ) ) {
				$targets[ $lang ] = $post_id;
			}
		}

		return $targets;
	}

	/**
	 * Compute the canonical SHA-256 hash consistent across extraction and diffing.
	 *
	 * @param string $value Raw or filtered string value.
	 * @return string
	 */
	public function hash_value( string $value ): string {
		return Re_Translate_Manifest::hash_content( $value );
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
					$base_hash           = $this->hash_value( $value );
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
							$base_hash           = $this->hash_value( $value );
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
							$t_hashes[ $this->hash_value( $val ) ] = true;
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
									$t_hashes[ $this->hash_value( $val ) ] = true;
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

	/**
	 * Resolve an enabled server-side provider for background Bulk_Process jobs.
	 *
	 * @return string Provider slug or empty string when none is enabled.
	 */
	private function resolve_server_provider(): string {
		$provider = Utils::normalize_provider( Utils::get_default_provider() );
		if ( ! Utils::is_browser_provider( $provider ) && '' !== $provider ) {
			return $provider;
		}

		$enabled = Utils::get_enabled_providers();
		$server  = array_values( array_intersect( $enabled, Utils::SERVER_PROVIDERS ) );

		return $server[0] ?? '';
	}
}
