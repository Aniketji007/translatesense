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
	 * Working copy of the target v2 manifest.
	 *
	 * @var array{version: int, hashes: array<string, string>}
	 */
	private $manifest;

	/**
	 * Originally loaded v2 manifest for optimistic concurrency merge.
	 *
	 * @var array{version: int, hashes: array<string, string>}
	 */
	private $loaded_manifest;

	/**
	 * SHA-256 signature of the loaded manifest.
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
	 * Running duplicate occurrence counts keyed by base source SHA-256 hash.
	 *
	 * @var array<string, int>
	 */
	private $source_counts = array();

	/**
	 * Staged (uncommitted) entries keyed by batch key.
	 *
	 * @var array<string, array<int, array{source_key: string, target_hash: string, resolved: bool}>>
	 */
	private $staged = array();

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
	 * Generates SHA-256 hashes from normalized content only (never including suffixes
	 * or array indexes), then applies `_0`, `_1`, ... suffixes for duplicate sources.
	 *
	 * @param string $raw_source      Raw source string passed to translate_string().
	 * @param string $filtered_source DOM-filtered source string.
	 * @param string $translated_text Translated filtered text (or original on failure).
	 * @param string $widget_id       Block, widget, or classic unit name.
	 * @param string $manifest_key    Optional rule/attribute/XPath key (unused in compact map).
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
		unset( $manifest_key );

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

		$source_hash = Re_Translate_Manifest::hash_content( $source_val );
		$target_hash = $resolved ? Re_Translate_Manifest::hash_content( $target_val ) : '';

		$this->record_hash_pair( $source_hash, $target_hash, $resolved, $batch_key );
	}

	/**
	 * Stage a pre-computed `source_hash => target_hash` pair in memory without DB calls.
	 *
	 * @param string $source_hash Normalized SHA-256 source content hash (no suffix).
	 * @param string $target_hash Normalized SHA-256 target content hash (empty if unresolved).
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

		$source_key = Re_Translate_Manifest::next_hash_key( $source_hash, $this->source_counts );
		$target_val = ( $resolved && $this->manifest_store->is_valid_hash( $target_hash ) ) ? strtolower( $target_hash ) : '';
		$batch_key  = '' !== $batch_key ? $batch_key : 'default';

		$this->staged[ $batch_key ][] = array(
			'source_key'  => $source_key,
			'target_hash' => $target_val,
			'resolved'    => $resolved && '' !== $target_val,
		);

		++$this->packages_recorded;
	}

	/**
	 * Discard staged entries for a failed batch without touching committed state or DB.
	 *
	 * @param string $batch_key Checkpoint batch identifier.
	 */
	public function rollback_batch( string $batch_key = 'default' ): void {
		unset( $this->staged[ $batch_key ] );
	}

	/**
	 * Check whether there are staged entries waiting to be committed for a batch.
	 *
	 * @param string $batch_key Checkpoint batch identifier.
	 * @return bool
	 */
	public function has_staged( string $batch_key = 'default' ): bool {
		return ! empty( $this->staged[ $batch_key ] );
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

		$staged_items = $this->staged[ $batch_key ] ?? array();
		if ( empty( $staged_items ) && ! $is_full_commit ) {
			return true;
		}

		// Guard against stale jobs whose source post changed during translation.
		if ( $check_source && $this->source_post_id > 0 && '' !== $this->source_fingerprint ) {
			$current_fp = $this->manager->capture_source_fingerprint( $this->source_post_id );
			if ( '' !== $current_fp && ! hash_equals( $this->source_fingerprint, $current_fp ) ) {
				unset( $this->staged[ $batch_key ] );
				return new WP_Error( 'stale_source_post', __( 'Source post changed during translation; skipping stale manifest commit.', 'translatesense' ) );
			}
		}

		$touched     = array();
		$next_hashes = $is_full_commit ? array() : $this->manifest['hashes'];

		foreach ( $staged_items as $item ) {
			$key             = $item['source_key'];
			$touched[ $key ] = true;

			if ( $item['resolved'] ) {
				$next_hashes[ $key ] = $item['target_hash'];
			} elseif ( isset( $this->manifest['hashes'][ $key ] ) ) {
				// Failed/unresolved entry: preserve previous valid target hash.
				$next_hashes[ $key ] = $this->manifest['hashes'][ $key ];
			}
		}

		$next_manifest = $this->normalize_manifest_array(
			array(
				'version' => Re_Translate_Manifest::SCHEMA_VERSION,
				'hashes'  => $next_hashes,
			)
		);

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
					$touched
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
		unset( $this->staged[ $batch_key ] );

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
	 * @param array $loaded   Manifest originally loaded by this collector.
	 * @param array $db       Current manifest read from DB.
	 * @param array $proposed Proposed manifest computed by this collector.
	 * @param array $touched  Source hash keys touched by this commit.
	 * @return array
	 */
	private function merge_concurrent_manifest( array $loaded, array $db, array $proposed, array $touched ): array {
		$merged_hashes = $db['hashes'];

		foreach ( $touched as $key => $unused ) {
			$loaded_val = $loaded['hashes'][ $key ] ?? null;
			$db_val     = $db['hashes'][ $key ] ?? null;

			if ( $loaded_val === $db_val ) {
				if ( isset( $proposed['hashes'][ $key ] ) ) {
					$merged_hashes[ $key ] = $proposed['hashes'][ $key ];
				} else {
					unset( $merged_hashes[ $key ] );
				}
			}
		}

		return array(
			'version' => Re_Translate_Manifest::SCHEMA_VERSION,
			'hashes'  => $merged_hashes,
		);
	}

	/**
	 * Normalize a v2 manifest preserving insertion/document order.
	 *
	 * @param array $manifest Manifest array.
	 * @return array{version: int, hashes: array<string, string>}
	 */
	private function normalize_manifest_array( array $manifest ): array {
		$clean  = array();
		$hashes = isset( $manifest['hashes'] ) && is_array( $manifest['hashes'] ) ? $manifest['hashes'] : array();

		foreach ( $hashes as $key => $val ) {
			if ( $this->manifest_store->is_valid_hash_key( $key ) && $this->manifest_store->is_valid_hash( $val ) ) {
				$clean[ (string) $key ] = strtolower( $val );
			}
		}

		return array(
			'version' => Re_Translate_Manifest::SCHEMA_VERSION,
			'hashes'  => $clean,
		);
	}

	/**
	 * Compute an order-independent SHA-256 signature of a v2 manifest.
	 *
	 * @param array $data Manifest array to hash.
	 * @return string
	 */
	private function hash_structure( array $data ): string {
		if ( isset( $data['hashes'] ) && is_array( $data['hashes'] ) ) {
			ksort( $data['hashes'] );
		}

		$encoded = function_exists( 'wp_json_encode' )
			? wp_json_encode( $data )
			: json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode

		return hash( 'sha256', is_string( $encoded ) ? $encoded : '' );
	}
}
