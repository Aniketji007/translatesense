<?php
/**
 * In-memory collector and checkpoint committer for compact v2 hash manifests.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Re_Translate;

use TranslateSense\Includes\Content\Parser\Dom_Filter;
use TranslateSense\Includes\Helper\Utils;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Buffers `source_hash_key => target_hash` mappings in memory per target post
 * and commits them in a single consolidated `_translatesense_translation_manifest`
 * write only after target content persistence succeeds.
 */
class Re_Translate_Manifest_Collector {

	/**
	 * Source post ID (not stored inside manifest).
	 *
	 * @var int
	 */
	private $source_post_id;

	/**
	 * Target post ID (not stored inside manifest).
	 *
	 * @var int
	 */
	private $target_post_id;

	/**
	 * Whether target post already existed when this collector was created.
	 *
	 * @var bool
	 */
	private $had_existing_target;

	/**
	 * Manifest storage helper.
	 *
	 * @var Re_Translate_Manifest
	 */
	private $manifest_store;

	/**
	 * Manager helper for source fingerprinting.
	 *
	 * @var Re_Translate_Manager
	 */
	private $manager;

	/**
	 * Working copy of the target manifest.
	 *
	 * @var array{version: int, title: string, excerpt: string, post_name: string, meta_fields: array<string, string>, content: array<string, string>}
	 */
	private $manifest;

	/**
	 * Originally loaded manifest for optimistic concurrency merge.
	 *
	 * @var array{version: int, title: string, excerpt: string, post_name: string, meta_fields: array<string, string>, content: array<string, string>}
	 */
	private $loaded_manifest;

	/**
	 * MD5 signature of the loaded manifest.
	 *
	 * @var string
	 */
	private $loaded_hash = '';

	/**
	 * Error encountered while loading an existing manifest, if any.
	 *
	 * @var WP_Error|null
	 */
	private $load_error = null;

	/**
	 * Source post fingerprint captured before translation began.
	 *
	 * @var string
	 */
	private $source_fingerprint = '';

	/**
	 * Running duplicate occurrence counts keyed by base source MD5 hash.
	 *
	 * @var array<string, int>
	 */
	private $source_counts = array();

	/**
	 * Staged (uncommitted) content entries keyed by batch key.
	 *
	 * @var array<string, array<int, array{source_key: string, target_hash: string, resolved: bool}>>
	 */
	private $staged = array();

	/**
	 * Staged (uncommitted) source title hash keyed by batch key.
	 *
	 * @var array<string, string>
	 */
	private $staged_title = array();

	/**
	 * Staged (uncommitted) source excerpt hash keyed by batch key.
	 *
	 * @var array<string, string>
	 */
	private $staged_excerpt = array();

	/**
	 * Staged (uncommitted) source post_name (slug) hash keyed by batch key.
	 *
	 * @var array<string, string>
	 */
	private $staged_post_name = array();

	/**
	 * Staged (uncommitted) meta field source hashes keyed by batch key then meta path.
	 *
	 * @var array<string, array<string, string>>
	 */
	private $staged_meta = array();

	/**
	 * Staged (uncommitted) source taxonomy term IDs keyed by batch key.
	 *
	 * @var array<string, array<string, int[]>>
	 */
	private $staged_taxonomy = array();

	/**
	 * Staged (uncommitted) source featured image attachment ID keyed by batch key.
	 *
	 * @var array<string, int>
	 */
	private $staged_featured_image = array();

	/**
	 * Staged (uncommitted) source WooCommerce gallery image IDs keyed by batch key.
	 *
	 * @var array<string, int[]>
	 */
	private $staged_product_gallery = array();

	/**
	 * Telemetry counters.
	 *
	 * @var int
	 */
	private $manifest_reads = 0;

	/**
	 * Telemetry counter for writes.
	 *
	 * @var int
	 */
	private $manifest_writes = 0;

	/**
	 * Telemetry counter for recorded packages.
	 *
	 * @var int
	 */
	private $packages_recorded = 0;

	/**
	 * Core post meta names excluded from body occurrence hash maps.
	 *
	 * @var array<string, bool>
	 */
	private const IGNORED_WIDGETS = array(
		'post_title'   => true,
		'post_excerpt' => true,
		'post_name'    => true,
	);

	/**
	 * Constructor.
	 *
	 * @param int                   $source_post_id     Source post ID.
	 * @param int                   $target_post_id     Existing target post ID, or 0 for a new target post.
	 * @param Re_Translate_Manifest $manifest_store     Manifest storage instance.
	 * @param Re_Translate_Manager  $manager            Re-translate manager instance.
	 * @param string                $source_fingerprint Optional pre-captured source fingerprint.
	 */
	public function __construct(
		int $source_post_id,
		int $target_post_id,
		Re_Translate_Manifest $manifest_store,
		Re_Translate_Manager $manager,
		string $source_fingerprint = ''
	) {
		$this->source_post_id      = max( 0, $source_post_id );
		$this->target_post_id      = max( 0, $target_post_id );
		$this->had_existing_target = $this->target_post_id > 0;
		$this->manifest_store      = $manifest_store;
		$this->manager             = $manager;

		$this->load_initial_state( $source_fingerprint );
	}

	/**
	 * Load manifest and source fingerprint once into memory.
	 *
	 * @param string $source_fingerprint Optional pre-captured source fingerprint.
	 */
	private function load_initial_state( string $source_fingerprint ): void {
		if ( $this->target_post_id > 0 ) {
			++$this->manifest_reads;
			$loaded = $this->manifest_store->read( $this->target_post_id );
			if ( is_wp_error( $loaded ) ) {
				$this->load_error      = $loaded;
				$this->manifest        = $this->manifest_store->empty_manifest();
				$this->loaded_manifest = $this->manifest_store->empty_manifest();
			} else {
				$this->manifest        = $this->normalize_manifest_array( $loaded );
				$this->loaded_manifest = $this->manifest;
			}
		} else {
			$this->manifest        = $this->manifest_store->empty_manifest();
			$this->loaded_manifest = $this->manifest_store->empty_manifest();
		}

		$this->loaded_hash = $this->hash_structure( $this->loaded_manifest );

		if ( $this->source_post_id > 0 ) {
			$this->source_fingerprint = '' !== $source_fingerprint
				? $source_fingerprint
				: $this->manager->capture_source_fingerprint( $this->source_post_id );
		}
	}

	/**
	 * Assign the target post ID once a newly created translation post is persisted.
	 *
	 * @param int $target_post_id Persisted target post ID.
	 */
	public function set_target_post_id( int $target_post_id ): void {
		$target_post_id = max( 0, $target_post_id );
		if ( $target_post_id > 0 ) {
			$this->target_post_id = $target_post_id;
		}
	}

	/**
	 * Get bound target post ID.
	 *
	 * @return int
	 */
	public function get_target_post_id(): int {
		return $this->target_post_id;
	}

	/**
	 * Get bound source post ID.
	 *
	 * @return int
	 */
	public function get_source_post_id(): int {
		return $this->source_post_id;
	}

	/**
	 * Stage a source-to-target hash pair directly from `Translate::translate_string()`.
	 *
	 * Generates MD5 hashes from normalized content only (never including suffixes
	 * or array indexes), then applies `_0`, `_1`, ... suffixes for duplicate sources.
	 *
	 * @param string $raw_source      Raw source string passed to translate_string().
	 * @param string $filtered_source DOM-filtered source string.
	 * @param string $translated_text Translated filtered text (or original on failure).
	 * @param string $widget_id       Block, widget, or classic unit name.
	 * @param string $manifest_key    Optional rule/attribute/XPath key (used for Classic Editor node index position).
	 * @param bool   $resolved        True when translation resolved, false on fallback/failure.
	 * @param string $batch_key       Checkpoint batch key.
	 */
	public function record_from_translate(
		string $raw_source,
		string $filtered_source,
		string $translated_text,
		string $widget_id,
		string $manifest_key = '',
		bool $resolved = true,
		string $batch_key = 'default'
	): void {
		if ( isset( self::IGNORED_WIDGETS[ $widget_id ] ) ) {
			return;
		}

		$source_val = '' !== $filtered_source ? $filtered_source : $raw_source;
		if ( '' === trim( $source_val ) ) {
			return;
		}

		if ( Utils::is_email_or_url( $source_val ) || Utils::is_email_or_url( $raw_source ) ) {
			return;
		}

		if ( class_exists( Dom_Filter::class ) && ! Dom_Filter::has_text_content( $source_val ) ) {
			return;
		}

		$target_val = $translated_text;
		if ( $resolved && '' !== $target_val && false !== strpos( $target_val, '<' ) && class_exists( Dom_Filter::class ) ) {
			$filtered_target = Dom_Filter::filter_dom_content( $target_val );
			if ( is_string( $filtered_target ) && '' !== trim( $filtered_target ) ) {
				$target_val = $filtered_target;
			}
		}

		$source_hash = Re_Translate_Manifest::hash_content( $source_val, $widget_id, $manifest_key );
		$target_hash = $resolved ? Re_Translate_Manifest::hash_content( $target_val, $widget_id, $manifest_key ) : '';

		$this->record_hash_pair( $source_hash, $target_hash, $resolved, $batch_key );
	}

	/**
	 * Stage a pre-computed `source_hash => target_hash` pair in memory without DB calls.
	 *
	 * @param string $source_hash Normalized MD5 source content hash (no suffix).
	 * @param string $target_hash Normalized MD5 target content hash (empty if unresolved).
	 * @param bool   $resolved    True when target content was successfully translated/resolved.
	 * @param string $batch_key   Checkpoint batch identifier.
	 */
	public function record_hash_pair(
		string $source_hash,
		string $target_hash,
		bool $resolved = true,
		string $batch_key = 'default'
	): void {
		$source_hash = strtolower( $source_hash );
		if ( ! $this->manifest_store->is_valid_hash( $source_hash ) ) {
			return;
		}

		$is_resolved = $resolved && $this->manifest_store->is_valid_hash( $target_hash );
		$target_val  = $is_resolved ? strtolower( $target_hash ) : '';
		$batch_key   = '' !== $batch_key ? $batch_key : 'default';

		if ( $is_resolved ) {
			$source_key = Re_Translate_Manifest::next_hash_key( $source_hash, $this->source_counts );
		} else {
			// Do not burn duplicate suffix slots on unresolved calls that have no
			// prior committed target hash (prevents shifted _5/_6/_7 keys).
			$seen       = $this->source_counts[ $source_hash ] ?? 0;
			$source_key = 0 === $seen ? $source_hash : $source_hash . '_' . ( $seen - 1 );
			if ( ! isset( $this->manifest['content'][ $source_key ] ) ) {
				return;
			}
			$this->source_counts[ $source_hash ] = $seen + 1;
		}

		$this->staged[ $batch_key ][] = array(
			'source_key'  => $source_key,
			'target_hash' => $target_val,
			'resolved'    => $is_resolved,
		);

		++$this->packages_recorded;
	}

	/**
	 * Stage the source post title MD5 hash in memory (no target hash stored).
	 *
	 * @param string $source_hash Normalized MD5 source title hash.
	 * @param string $batch_key   Checkpoint batch identifier.
	 */
	public function record_title( string $source_hash, string $batch_key = 'default' ): void {
		$source_hash = strtolower( $source_hash );
		if ( ! $this->manifest_store->is_valid_hash( $source_hash ) ) {
			return;
		}

		$batch_key                        = '' !== $batch_key ? $batch_key : 'default';
		$this->staged_title[ $batch_key ] = $source_hash;
	}

	/**
	 * Stage the source post excerpt MD5 hash in memory (no target hash stored).
	 *
	 * @param string $source_hash Normalized MD5 source excerpt hash.
	 * @param string $batch_key   Checkpoint batch identifier.
	 */
	public function record_excerpt( string $source_hash, string $batch_key = 'default' ): void {
		$source_hash = strtolower( $source_hash );
		if ( ! $this->manifest_store->is_valid_hash( $source_hash ) ) {
			return;
		}

		$batch_key                          = '' !== $batch_key ? $batch_key : 'default';
		$this->staged_excerpt[ $batch_key ] = $source_hash;
	}

	/**
	 * Stage the source post_name (slug) MD5 hash in memory (no target hash stored).
	 *
	 * @param string $source_hash Normalized MD5 source post_name hash.
	 * @param string $batch_key   Checkpoint batch identifier.
	 */
	public function record_post_name( string $source_hash, string $batch_key = 'default' ): void {
		$source_hash = strtolower( $source_hash );
		if ( ! $this->manifest_store->is_valid_hash( $source_hash ) ) {
			return;
		}

		$batch_key                            = '' !== $batch_key ? $batch_key : 'default';
		$this->staged_post_name[ $batch_key ] = $source_hash;
	}

	/**
	 * Stage a translatable meta field `meta_path => source_hash` entry in memory (no target hash stored).
	 *
	 * @param string $meta_path   Custom field meta key or ACF field path.
	 * @param string $source_hash Normalized MD5 source field value hash.
	 * @param string $batch_key   Checkpoint batch identifier.
	 */
	public function record_meta_field( string $meta_path, string $source_hash, string $batch_key = 'default' ): void {
		$source_hash = strtolower( $source_hash );
		if ( ! $this->manifest_store->is_valid_meta_key( $meta_path ) || ! $this->manifest_store->is_valid_hash( $source_hash ) ) {
			return;
		}

		$batch_key                                     = '' !== $batch_key ? $batch_key : 'default';
		$this->staged_meta[ $batch_key ][ $meta_path ] = $source_hash;
	}

	/**
	 * Stage source taxonomy term IDs in memory.
	 *
	 * @param array  $taxonomy_ids Map of `taxonomy_slug => int[]`.
	 * @param string $batch_key    Checkpoint batch identifier.
	 */
	public function record_taxonomy( array $taxonomy_ids, string $batch_key = 'default' ): void {
		$batch_key = '' !== $batch_key ? $batch_key : 'default';
		$clean     = $this->manifest_store->sanitize_taxonomy_map( $taxonomy_ids );
		if ( ! empty( $clean ) ) {
			$this->staged_taxonomy[ $batch_key ] = $clean;
		}
	}

	/**
	 * Stage the source featured image attachment ID in memory.
	 *
	 * @param int    $attachment_id Source thumbnail attachment ID.
	 * @param string $batch_key     Checkpoint batch identifier.
	 */
	public function record_featured_image( int $attachment_id, string $batch_key = 'default' ): void {
		$batch_key     = '' !== $batch_key ? $batch_key : 'default';
		$attachment_id = absint( $attachment_id );
		if ( $attachment_id > 0 ) {
			$this->staged_featured_image[ $batch_key ] = $attachment_id;
		}
	}

	/**
	 * Stage source WooCommerce product gallery attachment IDs in memory.
	 *
	 * @param array  $gallery_ids Ordered list of source gallery attachment IDs.
	 * @param string $batch_key   Checkpoint batch identifier.
	 */
	public function record_product_gallery( array $gallery_ids, string $batch_key = 'default' ): void {
		$batch_key = '' !== $batch_key ? $batch_key : 'default';
		$clean     = $this->manifest_store->sanitize_id_list( $gallery_ids );
		if ( ! empty( $clean ) ) {
			$this->staged_product_gallery[ $batch_key ] = $clean;
		}
	}

	/**
	 * Clear staged entries and duplicate suffix counters for a fresh pass.
	 *
	 * @param string $batch_key Checkpoint batch identifier.
	 */
	public function reset_batch( string $batch_key = 'default' ): void {
		$batch_key = '' !== $batch_key ? $batch_key : 'default';
		unset(
			$this->staged[ $batch_key ],
			$this->staged_title[ $batch_key ],
			$this->staged_excerpt[ $batch_key ],
			$this->staged_post_name[ $batch_key ],
			$this->staged_meta[ $batch_key ],
			$this->staged_taxonomy[ $batch_key ],
			$this->staged_featured_image[ $batch_key ],
			$this->staged_product_gallery[ $batch_key ]
		);
		$this->source_counts = array();
	}

	/**
	 * Discard staged entries for a failed batch without touching committed state or DB.
	 *
	 * @param string $batch_key Checkpoint batch identifier.
	 */
	public function rollback_batch( string $batch_key = 'default' ): void {
		unset(
			$this->staged[ $batch_key ],
			$this->staged_title[ $batch_key ],
			$this->staged_excerpt[ $batch_key ],
			$this->staged_post_name[ $batch_key ],
			$this->staged_meta[ $batch_key ],
			$this->staged_taxonomy[ $batch_key ],
			$this->staged_featured_image[ $batch_key ],
			$this->staged_product_gallery[ $batch_key ]
		);
	}

	/**
	 * Check whether there are staged entries waiting to be committed for a batch.
	 *
	 * @param string $batch_key Checkpoint batch identifier.
	 * @return bool
	 */
	public function has_staged( string $batch_key = 'default' ): bool {
		return ! empty( $this->staged[ $batch_key ] )
			|| ! empty( $this->staged_title[ $batch_key ] )
			|| ! empty( $this->staged_excerpt[ $batch_key ] )
			|| ! empty( $this->staged_post_name[ $batch_key ] )
			|| ! empty( $this->staged_meta[ $batch_key ] )
			|| ! empty( $this->staged_taxonomy[ $batch_key ] )
			|| ! empty( $this->staged_featured_image[ $batch_key ] )
			|| ! empty( $this->staged_product_gallery[ $batch_key ] );
	}

	/**
	 * Commit a staged batch into `_translatesense_translation_manifest` in a single write.
	 *
	 * Callers must only invoke this AFTER target content persistence succeeds.
	 *
	 * Options:
	 * - `is_full_commit` (bool): Default true. Prunes deleted source keys not present in the batch.
	 * - `check_source`   (bool): Default true. Aborts commit if the source post changed since load.
	 *
	 * @param string $batch_key Checkpoint batch identifier.
	 * @param array  $options   Commit options.
	 * @return bool|WP_Error True on success (or idempotent no-op), WP_Error on staleness/error.
	 */
	public function commit_batch( string $batch_key = 'default', array $options = array() ) {
		if ( null !== $this->load_error ) {
			return $this->load_error;
		}

		if ( $this->target_post_id <= 0 ) {
			return new WP_Error( 'invalid_target_post_id', __( 'Invalid target post ID for manifest commit.', 'translatesense' ) );
		}

		$is_full_commit = ! array_key_exists( 'is_full_commit', $options ) || ! empty( $options['is_full_commit'] );
		$check_source   = ! array_key_exists( 'check_source', $options ) || ! empty( $options['check_source'] );

		$staged_items     = $this->staged[ $batch_key ] ?? array();
		$staged_title     = $this->staged_title[ $batch_key ] ?? null;
		$staged_excerpt   = $this->staged_excerpt[ $batch_key ] ?? null;
		$staged_post_name = $this->staged_post_name[ $batch_key ] ?? null;
		$staged_meta      = $this->staged_meta[ $batch_key ] ?? array();
		$staged_taxonomy  = $this->staged_taxonomy[ $batch_key ] ?? null;
		$staged_featured  = $this->staged_featured_image[ $batch_key ] ?? null;
		$staged_gallery   = $this->staged_product_gallery[ $batch_key ] ?? null;
		if (
			empty( $staged_items )
			&& null === $staged_title
			&& null === $staged_excerpt
			&& null === $staged_post_name
			&& empty( $staged_meta )
			&& null === $staged_taxonomy
			&& null === $staged_featured
			&& null === $staged_gallery
			&& ! $is_full_commit
		) {
			return true;
		}

		// Guard against stale jobs whose source post changed during translation.
		if ( $check_source && $this->source_post_id > 0 && '' !== $this->source_fingerprint ) {
			$current_fp = $this->manager->capture_source_fingerprint( $this->source_post_id );
			if ( '' !== $current_fp && ! hash_equals( $this->source_fingerprint, $current_fp ) ) {
				$this->rollback_batch( $batch_key );
				return new WP_Error( 'stale_source_post', __( 'Source post changed during translation; skipping stale manifest commit.', 'translatesense' ) );
			}
		}

		$touched_content = array();
		$next_content    = $is_full_commit ? array() : $this->manifest['content'];

		foreach ( $staged_items as $item ) {
			$key                     = $item['source_key'];
			$touched_content[ $key ] = true;

			if ( $item['resolved'] ) {
				$next_content[ $key ] = $item['target_hash'];
			} elseif ( isset( $this->manifest['content'][ $key ] ) ) {
				// Failed/unresolved entry: preserve previous valid target hash.
				$next_content[ $key ] = $this->manifest['content'][ $key ];
			}
		}

		$touched_title = false;
		$next_title    = $is_full_commit ? '' : $this->manifest['title'];
		if ( null !== $staged_title ) {
			$touched_title = true;
			$next_title    = $staged_title;
		} elseif ( $is_full_commit && '' !== $this->manifest['title'] ) {
			$touched_title = true;
		}

		$touched_excerpt = false;
		$next_excerpt    = $is_full_commit ? '' : $this->manifest['excerpt'];
		if ( null !== $staged_excerpt ) {
			$touched_excerpt = true;
			$next_excerpt    = $staged_excerpt;
		} elseif ( $is_full_commit && '' !== $this->manifest['excerpt'] ) {
			$touched_excerpt = true;
		}

		$touched_post_name = false;
		$next_post_name    = $is_full_commit ? '' : $this->manifest['post_name'];
		if ( null !== $staged_post_name ) {
			$touched_post_name = true;
			$next_post_name    = $staged_post_name;
		} elseif ( $is_full_commit && '' !== $this->manifest['post_name'] ) {
			$touched_post_name = true;
		}

		$touched_meta = array();
		$next_meta    = $is_full_commit ? array() : $this->manifest['meta_fields'];
		foreach ( $staged_meta as $meta_path => $source_hash ) {
			$touched_meta[ $meta_path ] = true;
			$next_meta[ $meta_path ]    = $source_hash;
		}

		$touched_assets = array();
		$proposed_data  = array(
			'version'     => Re_Translate_Manifest::SCHEMA_VERSION,
			'title'       => $next_title,
			'excerpt'     => $next_excerpt,
			'post_name'   => $next_post_name,
			'meta_fields' => $next_meta,
			'content'     => $next_content,
		);

		if ( null !== $staged_taxonomy ) {
			$touched_assets['taxonomy'] = true;
			$proposed_data['taxonomy']  = $staged_taxonomy;
		} elseif ( ! $is_full_commit && isset( $this->manifest['taxonomy'] ) ) {
			$proposed_data['taxonomy'] = $this->manifest['taxonomy'];
		} elseif ( $is_full_commit && isset( $this->manifest['taxonomy'] ) ) {
			$touched_assets['taxonomy'] = true;
		}

		if ( null !== $staged_featured ) {
			$touched_assets['featured_image'] = true;
			$proposed_data['featured_image']  = $staged_featured;
		} elseif ( ! $is_full_commit && isset( $this->manifest['featured_image'] ) ) {
			$proposed_data['featured_image'] = $this->manifest['featured_image'];
		} elseif ( $is_full_commit && isset( $this->manifest['featured_image'] ) ) {
			$touched_assets['featured_image'] = true;
		}

		if ( null !== $staged_gallery ) {
			$touched_assets['product_gallery'] = true;
			$proposed_data['product_gallery']  = $staged_gallery;
		} elseif ( ! $is_full_commit && isset( $this->manifest['product_gallery'] ) ) {
			$proposed_data['product_gallery'] = $this->manifest['product_gallery'];
		} elseif ( $is_full_commit && isset( $this->manifest['product_gallery'] ) ) {
			$touched_assets['product_gallery'] = true;
		}

		$next_manifest = $this->normalize_manifest_array( $proposed_data );

		// Optimistic concurrency check for existing target posts.
		$current_db_hash = $this->loaded_hash;
		if ( $this->had_existing_target ) {
			++$this->manifest_reads;
			$db_manifest = $this->manifest_store->read( $this->target_post_id );
			if ( is_wp_error( $db_manifest ) ) {
				return $db_manifest;
			}

			$db_manifest     = $this->normalize_manifest_array( $db_manifest );
			$current_db_hash = $this->hash_structure( $db_manifest );

			if ( ! hash_equals( $this->loaded_hash, $current_db_hash ) ) {
				$next_manifest = $this->merge_concurrent_manifest(
					$this->loaded_manifest,
					$db_manifest,
					$next_manifest,
					$touched_content,
					$touched_title,
					$touched_excerpt,
					$touched_post_name,
					$touched_meta,
					$touched_assets
				);
				$next_manifest = $this->normalize_manifest_array( $next_manifest );
			}
		}

		$next_hash = $this->hash_structure( $next_manifest );

		// Idempotent no-op: skip DB write entirely when persisted state already matches.
		if ( ! hash_equals( $current_db_hash, $next_hash ) ) {
			$written = $this->manifest_store->write( $this->target_post_id, $next_manifest, true );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
			++$this->manifest_writes;
		}

		$this->manifest        = $next_manifest;
		$this->loaded_manifest = $next_manifest;
		$this->loaded_hash     = $next_hash;
		$this->rollback_batch( $batch_key );

		return true;
	}

	/**
	 * Return collector telemetry for diagnostics and automated tests.
	 *
	 * @return array{manifest_reads: int, manifest_writes: int, packages_recorded: int, staged_batches: int}
	 */
	public function get_stats(): array {
		return array(
			'manifest_reads'    => $this->manifest_reads,
			'manifest_writes'   => $this->manifest_writes,
			'packages_recorded' => $this->packages_recorded,
			'staged_batches'    => count( $this->staged ),
		);
	}

	/**
	 * Merge proposed hash mappings onto a concurrently modified DB manifest without
	 * clobbering keys updated by another job after load.
	 *
	 * @param array $loaded          Manifest originally loaded by this collector.
	 * @param array $db              Current manifest read from DB.
	 * @param array $proposed        Proposed manifest computed by this collector.
	 * @param array $touched_content Source hash keys touched in `content`.
	 * @param bool  $touched_title     Whether `title` was updated by this commit.
	 * @param bool  $touched_excerpt   Whether `excerpt` was updated by this commit.
	 * @param bool  $touched_post_name Whether `post_name` was updated by this commit.
	 * @param array $touched_meta      Meta field paths touched in `meta_fields`.
	 * @param array $touched_assets    Optional asset keys touched (`taxonomy`, `featured_image`, `product_gallery`).
	 * @return array
	 */
	private function merge_concurrent_manifest(
		array $loaded,
		array $db,
		array $proposed,
		array $touched_content,
		bool $touched_title,
		bool $touched_excerpt,
		bool $touched_post_name,
		array $touched_meta,
		array $touched_assets = array()
	): array {
		$merged_content = $db['content'];
		foreach ( $touched_content as $key => $unused ) {
			$loaded_val = $loaded['content'][ $key ] ?? null;
			$db_val     = $db['content'][ $key ] ?? null;

			if ( $loaded_val === $db_val ) {
				if ( isset( $proposed['content'][ $key ] ) ) {
					$merged_content[ $key ] = $proposed['content'][ $key ];
				} else {
					unset( $merged_content[ $key ] );
				}
			}
		}

		$merged_title = $db['title'];
		if ( $touched_title && $loaded['title'] === $db['title'] ) {
			$merged_title = $proposed['title'];
		}

		$merged_excerpt = $db['excerpt'];
		if ( $touched_excerpt && $loaded['excerpt'] === $db['excerpt'] ) {
			$merged_excerpt = $proposed['excerpt'];
		}

		$merged_post_name = $db['post_name'];
		if ( $touched_post_name && $loaded['post_name'] === $db['post_name'] ) {
			$merged_post_name = $proposed['post_name'];
		}

		$merged_meta = $db['meta_fields'];
		foreach ( $touched_meta as $meta_path => $unused ) {
			$loaded_val = $loaded['meta_fields'][ $meta_path ] ?? null;
			$db_val     = $db['meta_fields'][ $meta_path ] ?? null;

			if ( $loaded_val === $db_val ) {
				if ( isset( $proposed['meta_fields'][ $meta_path ] ) ) {
					$merged_meta[ $meta_path ] = $proposed['meta_fields'][ $meta_path ];
				} else {
					unset( $merged_meta[ $meta_path ] );
				}
			}
		}

		$merged = array(
			'version'     => Re_Translate_Manifest::SCHEMA_VERSION,
			'title'       => $merged_title,
			'excerpt'     => $merged_excerpt,
			'post_name'   => $merged_post_name,
			'meta_fields' => $merged_meta,
			'content'     => $merged_content,
		);

		foreach ( array( 'taxonomy', 'featured_image', 'product_gallery' ) as $asset_key ) {
			if ( ! empty( $touched_assets[ $asset_key ] ) && ( $loaded[ $asset_key ] ?? null ) === ( $db[ $asset_key ] ?? null ) ) {
				if ( isset( $proposed[ $asset_key ] ) ) {
					$merged[ $asset_key ] = $proposed[ $asset_key ];
				}
			} elseif ( isset( $db[ $asset_key ] ) ) {
				$merged[ $asset_key ] = $db[ $asset_key ];
			}
		}

		return $merged;
	}

	/**
	 * Normalize a manifest preserving insertion/document order.
	 *
	 * @param array $manifest Manifest array.
	 * @return array{version: int, title: string, excerpt: string, post_name: string, meta_fields: array<string, string>, content: array<string, string>}
	 */
	private function normalize_manifest_array( array $manifest ): array {
		$clean_content = array();
		$content       = isset( $manifest['content'] ) && is_array( $manifest['content'] ) ? $manifest['content'] : array();
		foreach ( $content as $key => $val ) {
			if ( $this->manifest_store->is_valid_hash_key( $key ) && $this->manifest_store->is_valid_hash( $val ) ) {
				$clean_content[ (string) $key ] = strtolower( $val );
			}
		}

		$clean_title     = isset( $manifest['title'] ) && $this->manifest_store->is_valid_hash( $manifest['title'] ) ? strtolower( $manifest['title'] ) : '';
		$clean_excerpt   = isset( $manifest['excerpt'] ) && $this->manifest_store->is_valid_hash( $manifest['excerpt'] ) ? strtolower( $manifest['excerpt'] ) : '';
		$clean_post_name = isset( $manifest['post_name'] ) && $this->manifest_store->is_valid_hash( $manifest['post_name'] ) ? strtolower( $manifest['post_name'] ) : '';

		$clean_meta = array();
		$meta       = isset( $manifest['meta_fields'] ) && is_array( $manifest['meta_fields'] ) ? $manifest['meta_fields'] : array();
		foreach ( $meta as $meta_path => $val ) {
			if ( $this->manifest_store->is_valid_meta_key( $meta_path ) && $this->manifest_store->is_valid_hash( $val ) ) {
				$clean_meta[ (string) $meta_path ] = strtolower( $val );
			}
		}

		$normalized = array(
			'version'     => Re_Translate_Manifest::SCHEMA_VERSION,
			'title'       => $clean_title,
			'excerpt'     => $clean_excerpt,
			'post_name'   => $clean_post_name,
			'meta_fields' => $clean_meta,
			'content'     => $clean_content,
		);

		$this->manifest_store->append_optional_assets( $normalized, $manifest );

		return $normalized;
	}

	/**
	 * Compute an order-independent MD5 signature of a manifest.
	 *
	 * @param array $data Manifest array to hash.
	 * @return string
	 */
	private function hash_structure( array $data ): string {
		if ( isset( $data['meta_fields'] ) && is_array( $data['meta_fields'] ) ) {
			ksort( $data['meta_fields'] );
		}
		if ( isset( $data['content'] ) && is_array( $data['content'] ) ) {
			ksort( $data['content'] );
		}
		if ( isset( $data['taxonomy'] ) && is_array( $data['taxonomy'] ) ) {
			ksort( $data['taxonomy'] );
			foreach ( $data['taxonomy'] as &$term_ids ) {
				if ( is_array( $term_ids ) ) {
					sort( $term_ids, SORT_NUMERIC );
				}
			}
			unset( $term_ids );
		}

		$encoded = function_exists( 'wp_json_encode' )
			? wp_json_encode( $data )
			: json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode

		return md5( is_string( $encoded ) ? $encoded : '' );
	}
}
