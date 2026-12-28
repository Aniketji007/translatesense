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
 *         'version' => 2,
 *         'hashes'  => array(
 *             '<sha256_source>'   => '<sha256_target>',
 *             '<sha256_source>_0' => '<sha256_target>',
 *             '<sha256_source>_1' => '<sha256_target>',
 *         ),
 *     )
 *
 * Legacy v0/v1 manifests are migrated safely in memory without overwriting
 * existing post meta until a new translation commit succeeds.
 */
class Re_Translate_Manifest {

	/**
	 * Post meta key for the translation manifest.
	 */
	public const META_KEY = '_translatesense_translation_manifest';

	/**
	 * Current manifest schema version.
	 */
	public const SCHEMA_VERSION = 2;

	/**
	 * Return an empty valid v2 manifest structure.
	 *
	 * @return array{version: int, hashes: array<string, string>}
	 */
	public function empty_manifest(): array {
		return array(
			'version' => self::SCHEMA_VERSION,
			'hashes'  => array(),
		);
	}

	/**
	 * Compute the canonical SHA-256 hash for normalized content (without any suffix).
	 *
	 * @param string $value Raw or filtered content string.
	 * @return string 64-char lowercase SHA-256 hex digest.
	 */
	public static function hash_content( string $value ): string {
		return hash( 'sha256', trim( str_replace( array( "\r\n", "\r" ), "\n", $value ) ) );
	}

	/**
	 * Assign the next unique associative key for a base source hash using the
	 * `_0`, `_1`, ... duplicate suffix convention.
	 *
	 * @param string             $base_hash Base SHA-256 hash (no suffix).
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
	 * @return string Base SHA-256 hash.
	 */
	public static function strip_hash_suffix( string $hash_key ): string {
		$pos = strpos( $hash_key, '_' );
		return false === $pos ? $hash_key : substr( $hash_key, 0, $pos );
	}

	/**
	 * Read, validate, and safely migrate (in memory) the manifest stored on a target post.
	 *
	 * @param int $target_post_id Translated post ID.
	 * @return array{version: int, hashes: array<string, string>}|WP_Error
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

		$migrated = $this->migrate( $raw );
		if ( is_wp_error( $migrated ) ) {
			$this->log_issue( $target_post_id, $migrated->get_error_code() );
			return $migrated;
		}

		$valid_hashes = array();
		foreach ( $migrated['hashes'] as $source_key => $target_hash ) {
			if ( ! $this->is_valid_hash_key( $source_key ) || ! $this->is_valid_hash( $target_hash ) ) {
				$this->log_issue( $target_post_id, 'invalid_hash_entry' );
				continue;
			}
			$valid_hashes[ (string) $source_key ] = strtolower( $target_hash );
		}

		return array(
			'version' => self::SCHEMA_VERSION,
			'hashes'  => $valid_hashes,
		);
	}

	/**
	 * Persist a validated v2 source-to-target hash manifest to target post meta.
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

		if ( ! isset( $manifest['version'] ) || self::SCHEMA_VERSION !== (int) $manifest['version'] || ! isset( $manifest['hashes'] ) || ! is_array( $manifest['hashes'] ) ) {
			return new WP_Error( 'invalid_manifest_shape', __( 'Manifest does not match the required v2 hash schema.', 'translatesense' ) );
		}

		$sanitized_hashes = array();
		foreach ( $manifest['hashes'] as $source_key => $target_hash ) {
			if ( $this->is_valid_hash_key( $source_key ) && $this->is_valid_hash( $target_hash ) ) {
				$sanitized_hashes[ (string) $source_key ] = strtolower( $target_hash );
			}
		}

		$sanitized = array(
			'version' => self::SCHEMA_VERSION,
			'hashes'  => $sanitized_hashes,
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
	 * Migrate legacy v0/v1 manifests to the compact v2 `hashes` schema in memory.
	 *
	 * Never writes back to the database directly so legacy data remains intact
	 * until a real translation commit succeeds.
	 *
	 * @param array $raw Raw manifest array from post meta.
	 * @return array{version: int, hashes: array<string, string>}|WP_Error
	 */
	public function migrate( array $raw ) {
		$version = isset( $raw['version'] ) ? (int) $raw['version'] : 0;

		if ( self::SCHEMA_VERSION === $version ) {
			if ( ! isset( $raw['hashes'] ) || ! is_array( $raw['hashes'] ) ) {
				return new WP_Error( 'missing_hashes_key', __( 'Translation manifest is missing its hashes map.', 'translatesense' ) );
			}
			return array(
				'version' => self::SCHEMA_VERSION,
				'hashes'  => $raw['hashes'],
			);
		}

		// Legacy v1 shape: ['version' => 1, 'packages' => ['occ_*' => [...]]].
		// Legacy v0 shape: flat package map or ['packages' => [...]] without version.
		if ( 1 === $version || 0 === $version ) {
			$packages = isset( $raw['packages'] ) && is_array( $raw['packages'] ) ? $raw['packages'] : ( 0 === $version ? $raw : null );
			if ( ! is_array( $packages ) ) {
				return new WP_Error( 'missing_packages_key', __( 'Legacy translation manifest is missing its packages map.', 'translatesense' ) );
			}

			$counts = array();
			$hashes = array();

			foreach ( $packages as $record ) {
				if ( ! is_array( $record ) ) {
					continue;
				}
				if ( empty( $record['translated'] ) ) {
					continue;
				}

				$source_hash = isset( $record['old_hash'] ) && is_string( $record['old_hash'] ) ? strtolower( $record['old_hash'] ) : '';
				$target_hash = isset( $record['target']['hash'] ) && is_string( $record['target']['hash'] ) ? strtolower( $record['target']['hash'] ) : '';

				if ( ! $this->is_valid_hash( $source_hash ) || ! $this->is_valid_hash( $target_hash ) ) {
					continue;
				}

				$key            = self::next_hash_key( $source_hash, $counts );
				$hashes[ $key ] = $target_hash;
			}

			return array(
				'version' => self::SCHEMA_VERSION,
				'hashes'  => $hashes,
			);
		}

		/**
		 * Allow custom migration paths for future manifest versions.
		 *
		 * @param array|WP_Error $result  Default unsupported-version error.
		 * @param array          $raw     Original raw manifest.
		 * @param int            $version Detected manifest version.
		 */
		return apply_filters(
			'translatesense_migrate_translation_manifest',
			new WP_Error( 'unsupported_manifest_version', __( 'Unsupported translation manifest version.', 'translatesense' ) ),
			$raw,
			$version
		);
	}

	/**
	 * Validate a source hash associative key (`<sha256>` or `<sha256>_<n>`).
	 *
	 * @param mixed $key Candidate key.
	 * @return bool
	 */
	public function is_valid_hash_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{64}(?:_[0-9]+)?$/i', $key );
	}

	/**
	 * Validate a plain SHA-256 hex digest (no suffix).
	 *
	 * @param mixed $hash Candidate hash string.
	 * @return bool
	 */
	public function is_valid_hash( $hash ): bool {
		return is_string( $hash ) && 1 === preg_match( '/^[a-f0-9]{64}$/i', $hash );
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
