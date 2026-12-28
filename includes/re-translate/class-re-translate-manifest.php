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
 *         'title'       => array(
 *             '<md5_source_title>' => '<md5_target_title>',
 *         ),
 *         'excerpt'     => array(
 *             '<md5_source_excerpt>' => '<md5_target_excerpt>',
 *         ),
 *         'meta_fields' => array(
 *             '<meta_key_or_path>' => array(
 *                 '<md5_source_value>' => '<md5_target_value>',
 *             ),
 *         ),
 *         'content'     => array(
 *             '<md5_source>'   => '<md5_target>',
 *             '<md5_source>_0' => '<md5_target>',
 *         ),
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
	 * Return an empty valid manifest structure.
	 *
	 * @return array{version: int, title: array<string, string>, excerpt: array<string, string>, meta_fields: array<string, array<string, string>>, content: array<string, string>}
	 */
	public function empty_manifest(): array {
		return array(
			'version'     => self::SCHEMA_VERSION,
			'title'       => array(),
			'excerpt'     => array(),
			'meta_fields' => array(),
			'content'     => array(),
		);
	}

	/**
	 * Compute the canonical MD5 hash for normalized content (without any suffix).
	 *
	 * @param string $value Raw or filtered content string.
	 * @return string 32-char lowercase MD5 hex digest.
	 */
	public static function hash_content( string $value ): string {
		return md5( trim( str_replace( array( "\r\n", "\r" ), "\n", $value ) ) );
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
	 * Read and validate the manifest stored on a target post.
	 *
	 * @param int $target_post_id Translated post ID.
	 * @return array{version: int, title: array<string, string>, excerpt: array<string, string>, meta_fields: array<string, array<string, string>>, content: array<string, string>}|WP_Error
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

		$valid_title   = $this->sanitize_hash_map( isset( $raw['title'] ) && is_array( $raw['title'] ) ? $raw['title'] : array(), $target_post_id );
		$valid_excerpt = $this->sanitize_hash_map( isset( $raw['excerpt'] ) && is_array( $raw['excerpt'] ) ? $raw['excerpt'] : array(), $target_post_id );
		$valid_meta    = $this->sanitize_meta_fields_map( isset( $raw['meta_fields'] ) && is_array( $raw['meta_fields'] ) ? $raw['meta_fields'] : array(), $target_post_id );
		$valid_body    = $this->sanitize_hash_map( $raw['content'], $target_post_id );

		return array(
			'version'     => self::SCHEMA_VERSION,
			'title'       => $valid_title,
			'excerpt'     => $valid_excerpt,
			'meta_fields' => $valid_meta,
			'content'     => $valid_body,
		);
	}

	/**
	 * Persist a validated manifest (`title`, `excerpt`, `meta_fields`, `content`) to target post meta.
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
			'title'       => $this->sanitize_hash_map( isset( $manifest['title'] ) && is_array( $manifest['title'] ) ? $manifest['title'] : array() ),
			'excerpt'     => $this->sanitize_hash_map( isset( $manifest['excerpt'] ) && is_array( $manifest['excerpt'] ) ? $manifest['excerpt'] : array() ),
			'meta_fields' => $this->sanitize_meta_fields_map( isset( $manifest['meta_fields'] ) && is_array( $manifest['meta_fields'] ) ? $manifest['meta_fields'] : array() ),
			'content'     => $this->sanitize_hash_map( $manifest['content'] ),
		);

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
		$clean = array();
		foreach ( $map as $source_key => $target_hash ) {
			if ( ! $this->is_valid_hash_key( $source_key ) || ! $this->is_valid_hash( $target_hash ) ) {
				if ( $target_post_id > 0 ) {
					$this->log_issue( $target_post_id, 'invalid_hash_entry' );
				}
				continue;
			}
			$clean[ (string) $source_key ] = strtolower( $target_hash );
		}

		return $clean;
	}

	/**
	 * Sanitize a `meta_path => [source_hash => target_hash]` map.
	 *
	 * @param array $meta_map       Raw meta_fields map.
	 * @param int   $target_post_id Optional post ID for issue logging.
	 * @return array<string, array<string, string>>
	 */
	private function sanitize_meta_fields_map( array $meta_map, int $target_post_id = 0 ): array {
		$clean = array();
		foreach ( $meta_map as $meta_path => $pairs ) {
			if ( ! $this->is_valid_meta_key( $meta_path ) || ! is_array( $pairs ) ) {
				if ( $target_post_id > 0 ) {
					$this->log_issue( $target_post_id, 'invalid_meta_entry' );
				}
				continue;
			}
			$sanitized_pairs = $this->sanitize_hash_map( $pairs, $target_post_id );
			if ( ! empty( $sanitized_pairs ) ) {
				$clean[ (string) $meta_path ] = $sanitized_pairs;
			}
		}

		return $clean;
	}

	/**
	 * Log manifest validation or migration issues without leaking post content.
	 *
	 * @param int    $target_post_id Target post ID.
	 * @param string $reason         Short reason code.
	 */
	private function log_issue( int $target_post_id, string $reason ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				sprintf(
					'TranslateSense re-translate manifest issue on post %d: %s',
					$target_post_id,
					sanitize_text_field( $reason )
				)
			);
		}
	}
}
