<?php
/**
 * Compact source-to-target hash manifest storage, validation, and migration.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Re_Translate;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores and validates compact per-target-post translation hash mappings.
 *
 * Stored in `_translatesense_translation_manifest` on each translated post:
 *
 *     array(
 *         'version'     => 1,
 *         'title'       => '<md5_source_title>',
 *         'excerpt'     => '<md5_source_excerpt>',
 *         'post_name'   => '<md5_source_post_name>',
 *         'meta_fields' => array(
 *             '<meta_key_or_path>' => '<md5_source_value>',
 *         ),
 *         'content'     => array(
 *             '<md5_source>'   => '<md5_target>',
 *             '<md5_source>_0' => '<md5_target>',
 *         ),
 *         // Optional source asset IDs (stored only when present):
 *         'taxonomy'        => array(
 *             'category' => array( 5, 12 ),
 *         ),
 *         'featured_image'  => 104,
 *         'product_gallery' => array( 105, 106 ),
 *     )
 */
class Re_Translate_Manifest {

	/**
	 * Post meta key for the translation manifest.
	 */
	public const META_KEY = '_translatesense_translation_manifest';

	/**
	 * Current manifest schema version.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Manifest inspection state constants.
	 */
	public const STATE_MISSING = 'missing';
	public const STATE_INVALID = 'invalid';
	public const STATE_VALID   = 'valid';

	/**
	 * Per-request deduplication map so each `(post_id, reason)` logs at most once.
	 *
	 * @var array<string, bool>
	 */
	private static $logged_issues = array();

	/**
	 * Return an empty valid manifest structure.
	 *
	 * @return array{version: int, title: string, excerpt: string, post_name: string, meta_fields: array<string, string>, content: array<string, string>}
	 */
	public function empty_manifest(): array {
		return array(
			'version'     => self::SCHEMA_VERSION,
			'title'       => '',
			'excerpt'     => '',
			'post_name'   => '',
			'meta_fields' => array(),
			'content'     => array(),
		);
	}

	/**
	 * Build the canonical hash context prefix from a block, widget, or Classic unit.
	 *
	 * - Gutenberg / Elementor: uses block or widget name (e.g. `core/paragraph`, `heading`).
	 * - Classic Editor (`classic_*`): appends the node index key when present
	 *   (e.g. `classic_p|post_content>p[0]`).
	 *
	 * @param string $name Block, widget, or classic unit name.
	 * @param string $key  Optional node/attribute key (used for Classic Editor node index position).
	 * @return string Normalized context prefix, or empty string when none is supplied.
	 */
	public static function build_hash_context( string $name = '', string $key = '' ): string {
		$name = trim( $name );
		$key  = trim( $key );

		if ( '' === $name ) {
			return '';
		}

		if ( 0 === strpos( $name, 'classic_' ) && '' !== $key ) {
			return $name . '|' . $key;
		}

		return $name;
	}

	/**
	 * Compute the canonical MD5 hash for normalized content (without any suffix).
	 *
	 * When a block/widget/unit name (and for Classic Editor, node index key) is supplied,
	 * it is prepended before hashing so identical text in different blocks, widgets,
	 * or Classic nodes produces distinct hashes.
	 *
	 * @param string $value Raw or filtered content string.
	 * @param string $name  Optional block, widget, or classic unit name.
	 * @param string $key   Optional node/attribute key (used for Classic Editor node index position).
	 * @return string 32-char lowercase MD5 hex digest.
	 */
	public static function hash_content( string $value, string $name = '', string $key = '' ): string {
		$normalized = trim( str_replace( array( "\r\n", "\r" ), "\n", $value ) );
		$context    = self::build_hash_context( $name, $key );

		if ( '' !== $context ) {
			return md5( $context . '_' . $normalized );
		}

		return md5( $normalized );
	}

	/**
	 * Assign the next unique associative key for a base source hash using the
	 * `_0`, `_1`, ... duplicate suffix convention.
	 *
	 * @param string             $base_hash Base MD5 hash (no suffix).
	 * @param array<string, int> $counts    Running occurrence counts keyed by base hash.
	 * @return string
	 */
	public static function next_hash_key( string $base_hash, array &$counts ): string {
		$seen                 = $counts[ $base_hash ] ?? 0;
		$counts[ $base_hash ] = $seen + 1;

		return 0 === $seen ? $base_hash : $base_hash . '_' . ( $seen - 1 );
	}

	/**
	 * Strip any duplicate suffix (`_0`, `_1`, ...) from a source hash key.
	 *
	 * @param string $hash_key Associative source hash key.
	 * @return string Base MD5 hash.
	 */
	public static function strip_hash_suffix( string $hash_key ): string {
		$pos = strpos( $hash_key, '_' );
		return false === $pos ? $hash_key : substr( $hash_key, 0, $pos );
	}

	/**
	 * Inspect manifest meta-key existence separately from its stored value.
	 *
	 * Distinguishes between:
	 * 1. `missing`: meta key does not exist (zero `get_post_meta()` reads).
	 * 2. `invalid`: meta key exists but value is empty, corrupt, wrong version, or has no tracked entries.
	 * 3. `valid`: meta key exists and contains a valid manifest with tracked entries.
	 *
	 * @param int $target_post_id Translated post ID.
	 * @return array{state: string, manifest: array|null, error: WP_Error|null}
	 */
	public function inspect( int $target_post_id ): array {
		if ( $target_post_id <= 0 ) {
			return array(
				'state'    => self::STATE_INVALID,
				'manifest' => null,
				'error'    => new WP_Error( 'invalid_target_post_id', __( 'Invalid target post ID for manifest lookup.', 'translatesense' ) ),
			);
		}

		if ( ! metadata_exists( 'post', $target_post_id, self::META_KEY ) ) {
			return array(
				'state'    => self::STATE_MISSING,
				'manifest' => null,
				'error'    => null,
			);
		}

		$raw = get_post_meta( $target_post_id, self::META_KEY, true );
		if ( '' === $raw || null === $raw ) {
			$this->log_issue( $target_post_id, 'manifest_empty' );
			return array(
				'state'    => self::STATE_INVALID,
				'manifest' => null,
				'error'    => new WP_Error( 'empty_manifest', __( 'Translation manifest exists but is empty.', 'translatesense' ) ),
			);
		}

		$validated = $this->validate_raw_manifest( $raw, $target_post_id );
		if ( is_wp_error( $validated ) ) {
			return array(
				'state'    => self::STATE_INVALID,
				'manifest' => null,
				'error'    => $validated,
			);
		}

		if ( ! $this->has_tracked_entries( $validated ) ) {
			return array(
				'state'    => self::STATE_INVALID,
				'manifest' => null,
				'error'    => new WP_Error( 'empty_manifest', __( 'Translation manifest contains no tracked entries.', 'translatesense' ) ),
			);
		}

		return array(
			'state'    => self::STATE_VALID,
			'manifest' => $validated,
			'error'    => null,
		);
	}

	/**
	 * Whether a validated manifest contains at least one tracked hash entry.
	 *
	 * @param array $manifest Validated manifest array.
	 * @return bool
	 */
	public function has_tracked_entries( array $manifest ): bool {
		return ! empty( $manifest['content'] )
			|| '' !== (string) ( $manifest['title'] ?? '' )
			|| '' !== (string) ( $manifest['excerpt'] ?? '' )
			|| '' !== (string) ( $manifest['post_name'] ?? '' )
			|| ! empty( $manifest['meta_fields'] );
	}

	/**
	 * Read and validate the manifest stored on a target post.
	 *
	 * @param int $target_post_id Translated post ID.
	 * @return array{version: int, title: string, excerpt: string, post_name: string, meta_fields: array<string, string>, content: array<string, string>}|WP_Error
	 */
	public function read( int $target_post_id ) {
		if ( $target_post_id <= 0 ) {
			return new WP_Error( 'invalid_target_post_id', __( 'Invalid target post ID for manifest lookup.', 'translatesense' ) );
		}

		if ( ! metadata_exists( 'post', $target_post_id, self::META_KEY ) ) {
			return $this->empty_manifest();
		}

		$raw = get_post_meta( $target_post_id, self::META_KEY, true );
		if ( '' === $raw || null === $raw ) {
			return $this->empty_manifest();
		}

		return $this->validate_raw_manifest( $raw, $target_post_id );
	}

	/**
	 * Validate and sanitize a raw manifest value read from post meta.
	 *
	 * @param mixed $raw            Raw post meta value.
	 * @param int   $target_post_id Translated post ID.
	 * @return array{version: int, title: string, excerpt: string, post_name: string, meta_fields: array<string, string>, content: array<string, string>}|WP_Error
	 */
	private function validate_raw_manifest( $raw, int $target_post_id ) {
		if ( ! is_array( $raw ) ) {
			$this->log_issue( $target_post_id, 'manifest_not_array' );
			return new WP_Error( 'corrupted_manifest', __( 'Translation manifest is corrupted and requires a rebuild.', 'translatesense' ) );
		}

		if ( ! isset( $raw['version'] ) || self::SCHEMA_VERSION !== (int) $raw['version'] ) {
			$this->log_issue( $target_post_id, 'unsupported_manifest_version' );
			return new WP_Error( 'unsupported_manifest_version', __( 'Unsupported translation manifest version.', 'translatesense' ) );
		}

		if ( ! isset( $raw['content'] ) || ! is_array( $raw['content'] ) ) {
			$this->log_issue( $target_post_id, 'missing_content_key' );
			return new WP_Error( 'missing_content_key', __( 'Translation manifest is missing its content map.', 'translatesense' ) );
		}

		$valid_title     = array_key_exists( 'title', $raw ) ? $this->sanitize_single_hash( $raw['title'], $target_post_id ) : '';
		$valid_excerpt   = array_key_exists( 'excerpt', $raw ) ? $this->sanitize_single_hash( $raw['excerpt'], $target_post_id ) : '';
		$valid_post_name = array_key_exists( 'post_name', $raw ) ? $this->sanitize_single_hash( $raw['post_name'], $target_post_id ) : '';
		$valid_meta      = ( isset( $raw['meta_fields'] ) && is_array( $raw['meta_fields'] ) ) ? $this->sanitize_meta_fields_map( $raw['meta_fields'], $target_post_id ) : array();
		$valid_body      = ! empty( $raw['content'] ) ? $this->sanitize_hash_map( $raw['content'], $target_post_id ) : array();

		$result = array(
			'version'     => self::SCHEMA_VERSION,
			'title'       => $valid_title,
			'excerpt'     => $valid_excerpt,
			'post_name'   => $valid_post_name,
			'meta_fields' => $valid_meta,
			'content'     => $valid_body,
		);

		$this->append_optional_assets( $result, $raw );

		return $result;
	}

	/**
	 * Persist a validated manifest (`title`, `excerpt`, `post_name`, `meta_fields`, `content`) to target post meta.
	 *
	 * @param int   $target_post_id      Translated post ID.
	 * @param array $manifest            Manifest array to persist.
	 * @param bool  $skip_existing_check Skip pre-write get_post_meta() when caller already verified changes.
	 * @return bool|WP_Error True when persisted (or unchanged), WP_Error on failure.
	 */
	public function write( int $target_post_id, array $manifest, bool $skip_existing_check = false ) {
		if ( $target_post_id <= 0 ) {
			return new WP_Error( 'invalid_target_post_id', __( 'Invalid target post ID for manifest save.', 'translatesense' ) );
		}

		if (
			! isset( $manifest['version'] )
			|| self::SCHEMA_VERSION !== (int) $manifest['version']
			|| ! isset( $manifest['content'] )
			|| ! is_array( $manifest['content'] )
		) {
			return new WP_Error( 'invalid_manifest_shape', __( 'Manifest does not match the required hash schema.', 'translatesense' ) );
		}

		$sanitized = array(
			'version'     => self::SCHEMA_VERSION,
			'title'       => $this->sanitize_single_hash( $manifest['title'] ?? '' ),
			'excerpt'     => $this->sanitize_single_hash( $manifest['excerpt'] ?? '' ),
			'post_name'   => $this->sanitize_single_hash( $manifest['post_name'] ?? '' ),
			'meta_fields' => $this->sanitize_meta_fields_map( isset( $manifest['meta_fields'] ) && is_array( $manifest['meta_fields'] ) ? $manifest['meta_fields'] : array() ),
			'content'     => $this->sanitize_hash_map( $manifest['content'] ),
		);

		$this->append_optional_assets( $sanitized, $manifest );

		if ( ! $skip_existing_check ) {
			$existing = get_post_meta( $target_post_id, self::META_KEY, true );
			if ( $existing === $sanitized ) {
				return true;
			}
		}

		$updated = update_post_meta( $target_post_id, self::META_KEY, $sanitized );
		if ( false === $updated ) {
			$re_read = get_post_meta( $target_post_id, self::META_KEY, true );
			if ( $re_read === $sanitized ) {
				return true;
			}
			return new WP_Error( 'manifest_save_failed', __( 'Failed to persist translation manifest.', 'translatesense' ) );
		}

		return true;
	}

	/**
	 * Append optional `taxonomy`, `featured_image`, and `product_gallery` keys
	 * only when they contain valid non-empty data.
	 *
	 * @param array $target Normalized manifest array (passed by reference).
	 * @param array $source Raw manifest array.
	 */
	public function append_optional_assets( array &$target, array $source ): void {
		if ( isset( $source['taxonomy'] ) && is_array( $source['taxonomy'] ) ) {
			$taxonomy = $this->sanitize_taxonomy_map( $source['taxonomy'] );
			if ( ! empty( $taxonomy ) ) {
				$target['taxonomy'] = $taxonomy;
			}
		}

		if ( isset( $source['featured_image'] ) ) {
			$featured_id = absint( $source['featured_image'] );
			if ( $featured_id > 0 ) {
				$target['featured_image'] = $featured_id;
			}
		}

		if ( isset( $source['product_gallery'] ) && is_array( $source['product_gallery'] ) ) {
			$gallery_ids = $this->sanitize_id_list( $source['product_gallery'] );
			if ( ! empty( $gallery_ids ) ) {
				$target['product_gallery'] = $gallery_ids;
			}
		}
	}

	/**
	 * Sanitize a `taxonomy_slug => int[]` map.
	 *
	 * @param array $taxonomy_map Raw taxonomy map.
	 * @return array<string, int[]>
	 */
	public function sanitize_taxonomy_map( array $taxonomy_map ): array {
		$clean = array();
		foreach ( $taxonomy_map as $taxonomy => $term_ids ) {
			$slug = sanitize_key( (string) $taxonomy );
			if ( '' === $slug || ! is_array( $term_ids ) ) {
				continue;
			}
			$ids = $this->sanitize_id_list( $term_ids );
			if ( ! empty( $ids ) ) {
				sort( $ids, SORT_NUMERIC );
				$clean[ $slug ] = $ids;
			}
		}
		ksort( $clean );

		return $clean;
	}

	/**
	 * Sanitize a list of positive integer IDs preserving order and uniqueness.
	 *
	 * @param array $raw_ids Raw ID list.
	 * @return int[]
	 */
	public function sanitize_id_list( array $raw_ids ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );
	}

	/**
	 * Validate a source hash associative key (`<md5>` or `<md5>_<n>`).
	 *
	 * @param mixed $key Candidate key.
	 * @return bool
	 */
	public function is_valid_hash_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{32}(?:_[0-9]+)?$/i', $key );
	}

	/**
	 * Validate a plain MD5 hex digest (no suffix).
	 *
	 * @param mixed $hash Candidate hash string.
	 * @return bool
	 */
	public function is_valid_hash( $hash ): bool {
		return is_string( $hash ) && 1 === preg_match( '/^[a-f0-9]{32}$/i', $hash );
	}

	/**
	 * Validate a meta field path/key string.
	 *
	 * @param mixed $key Candidate meta field path.
	 * @return bool
	 */
	public function is_valid_meta_key( $key ): bool {
		return is_string( $key ) && '' !== trim( $key ) && strlen( $key ) <= 255;
	}

	/**
	 * Sanitize a flat `source_hash_key => target_hash` map.
	 *
	 * @param array $map            Raw map.
	 * @param int   $target_post_id Optional post ID for issue logging.
	 * @return array<string, string>
	 */
	private function sanitize_hash_map( array $map, int $target_post_id = 0 ): array {
		$clean         = array();
		$invalid_count = 0;

		foreach ( $map as $source_key => $target_hash ) {
			if ( ! $this->is_valid_hash_key( $source_key ) || ! $this->is_valid_hash( $target_hash ) ) {
				++$invalid_count;
				continue;
			}
			$clean[ (string) $source_key ] = strtolower( $target_hash );
		}

		if ( $invalid_count > 0 && $target_post_id > 0 ) {
			$this->log_issue( $target_post_id, 'invalid_hash_entry', $invalid_count );
		}

		return $clean;
	}

	/**
	 * Sanitize a single source-only MD5 hash string.
	 *
	 * @param mixed $hash           Candidate hash value.
	 * @param int   $target_post_id Optional post ID for issue logging.
	 * @return string Lowercase 32-char MD5 hex digest or empty string.
	 */
	private function sanitize_single_hash( $hash, int $target_post_id = 0 ): string {
		if ( '' === $hash || null === $hash ) {
			return '';
		}
		if ( ! $this->is_valid_hash( $hash ) ) {
			if ( $target_post_id > 0 ) {
				$this->log_issue( $target_post_id, 'invalid_hash_entry' );
			}
			return '';
		}

		return strtolower( $hash );
	}

	/**
	 * Sanitize a `meta_path => source_md5_hash` map.
	 *
	 * @param array $meta_map       Raw meta_fields map.
	 * @param int   $target_post_id Optional post ID for issue logging.
	 * @return array<string, string>
	 */
	private function sanitize_meta_fields_map( array $meta_map, int $target_post_id = 0 ): array {
		$clean         = array();
		$invalid_count = 0;

		foreach ( $meta_map as $meta_path => $source_hash ) {
			if ( ! $this->is_valid_meta_key( $meta_path ) || ! $this->is_valid_hash( $source_hash ) ) {
				++$invalid_count;
				continue;
			}
			$clean[ (string) $meta_path ] = strtolower( $source_hash );
		}

		if ( $invalid_count > 0 && $target_post_id > 0 ) {
			$this->log_issue( $target_post_id, 'invalid_meta_entry', $invalid_count );
		}

		return $clean;
	}

	/**
	 * Log manifest validation issues at most once per `(post_id, reason)` per request.
	 *
	 * @param int    $target_post_id Target post ID.
	 * @param string $reason         Short reason code.
	 * @param int    $count          Optional count of invalid entries skipped.
	 */
	private function log_issue( int $target_post_id, string $reason, int $count = 0 ): void {
		$key = $target_post_id . ':' . $reason;
		if ( isset( self::$logged_issues[ $key ] ) ) {
			return;
		}
		self::$logged_issues[ $key ] = true;

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			$suffix = $count > 1 ? sprintf( ' (%d skipped)', $count ) : '';
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				sprintf(
					'TranslateSense re-translate manifest issue on post %d: %s%s',
					$target_post_id,
					sanitize_text_field( $reason ),
					$suffix
				)
			);
		}
	}
}
