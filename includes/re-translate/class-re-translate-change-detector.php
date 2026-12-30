<?php
/**
 * Compares compact source-to-target hash mappings to classify incremental changes.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Re_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Classifies source occurrences against a saved v2 `source_hash_key => target_hash`
 * baseline into unchanged, moved, modified, added, and removed entries.
 */
class Re_Translate_Change_Detector {

	/**
	 * Manifest helper instance.
	 *
	 * @var Re_Translate_Manifest
	 */
	private $manifest;

	/**
	 * Constructor.
	 *
	 * @param Re_Translate_Manifest|null $manifest Optional manifest helper.
	 */
	public function __construct( ?Re_Translate_Manifest $manifest = null ) {
		$this->manifest = $manifest instanceof Re_Translate_Manifest ? $manifest : new Re_Translate_Manifest();
	}

	/**
	 * Diff latest ordered source hash keys against a saved target baseline map.
	 *
	 * Pure position shifts are classified as `moved` (never `modified`) so moved
	 * blocks/widgets are not unnecessarily re-translated.
	 *
	 * @param array<string, string> $baseline_hashes Saved `source_hash_key => target_hash` map.
	 * @param array<int, string>    $current_keys    Latest ordered source hash keys.
	 * @return array{
	 *     unchanged: array<int, string>,
	 *     moved: array<string, array{old_index: int, new_index: int}>,
	 *     modified: array<string, array{old_key: string, old_index: int, new_index: int, expected_target_hash: ?string}>,
	 *     added: array<string, int>,
	 *     removed: array<string, int>
	 * }
	 */
	public function diff_hashes( array $baseline_hashes, array $current_keys ): array {
		$baseline_keys = array_keys( $baseline_hashes );
		$baseline_pos  = array_flip( $baseline_keys );
		$current_set   = array_flip( $current_keys );

		$unchanged     = array();
		$moved         = array();
		$unmatched_new = array();
		$unmatched_old = array();
		$matched_old   = array();

		foreach ( $current_keys as $new_idx => $key ) {
			if ( array_key_exists( $key, $baseline_hashes ) ) {
				$old_idx             = (int) $baseline_pos[ $key ];
				$matched_old[ $key ] = true;
				if ( $old_idx === (int) $new_idx ) {
					$unchanged[ (int) $new_idx ] = $key;
				} else {
					$moved[ $key ] = array(
						'old_index' => $old_idx,
						'new_index' => (int) $new_idx,
					);
				}
			} else {
				$unmatched_new[ (int) $new_idx ] = $key;
			}
		}

		foreach ( $baseline_keys as $old_idx => $old_key ) {
			if ( ! isset( $matched_old[ $old_key ] ) && ! isset( $current_set[ $old_key ] ) ) {
				$unmatched_old[ (int) $old_idx ] = (string) $old_key;
			}
		}

		$modified   = array();
		$paired_new = array();
		$paired_old = array();

		// Stage 1: Pair replacements at the exact same structural index as `modified`.
		foreach ( $unmatched_new as $new_idx => $new_key ) {
			if ( isset( $unmatched_old[ $new_idx ] ) ) {
				$old_key                = $unmatched_old[ $new_idx ];
				$paired_new[ $new_idx ] = true;
				$paired_old[ $new_idx ] = true;
				$expected               = isset( $baseline_hashes[ $old_key ] ) && $this->manifest->is_valid_hash( $baseline_hashes[ $old_key ] )
					? strtolower( $baseline_hashes[ $old_key ] )
					: null;
				$modified[ $new_key ]   = array(
					'old_key'              => $old_key,
					'old_index'            => $new_idx,
					'new_index'            => $new_idx,
					'expected_target_hash' => $expected,
				);
			}
		}

		$rem_new = array_diff_key( $unmatched_new, $paired_new );
		$rem_old = array_diff_key( $unmatched_old, $paired_old );

		// Stage 2: When a single leftover old key and single leftover new key remain
		// (e.g., an edit combined with an insert/delete above), treat it as `modified`.
		if ( 1 === count( $rem_new ) && 1 === count( $rem_old ) ) {
			$new_idx = (int) array_key_first( $rem_new );
			$old_idx = (int) array_key_first( $rem_old );
			$new_key = $rem_new[ $new_idx ];
			$old_key = $rem_old[ $old_idx ];

			$expected             = isset( $baseline_hashes[ $old_key ] ) && $this->manifest->is_valid_hash( $baseline_hashes[ $old_key ] )
				? strtolower( $baseline_hashes[ $old_key ] )
				: null;
			$modified[ $new_key ] = array(
				'old_key'              => $old_key,
				'old_index'            => $old_idx,
				'new_index'            => $new_idx,
				'expected_target_hash' => $expected,
			);
			$rem_new              = array();
			$rem_old              = array();
		}

		$added = array();
		foreach ( $rem_new as $new_idx => $new_key ) {
			$added[ $new_key ] = (int) $new_idx;
		}

		$removed = array();
		foreach ( $rem_old as $old_idx => $old_key ) {
			$removed[ $old_key ] = (int) $old_idx;
		}

		return array(
			'unchanged' => $unchanged,
			'moved'     => $moved,
			'modified'  => $modified,
			'added'     => $added,
			'removed'   => $removed,
		);
	}

	/**
	 * Check whether a diff result requires re-translation or target removal.
	 *
	 * Pure `moved` entries return false.
	 *
	 * @param array $diff Output from diff_hashes().
	 * @return bool
	 */
	public function has_actionable_changes( array $diff ): bool {
		return ! empty( $diff['modified'] ) || ! empty( $diff['added'] ) || ! empty( $diff['removed'] );
	}

	/**
	 * Verify current translated content against the saved target hash using hash_equals().
	 *
	 * @param string|null $expected_hash        Expected MD5 target hash from baseline manifest.
	 * @param string      $current_target_value Current translated block/widget string value.
	 * @param string      $name                 Optional block, widget, or classic unit name.
	 * @param string      $key                  Optional node/attribute key (for Classic Editor node index position).
	 * @return array{status: string, expected_hash: ?string, actual_hash: string}
	 */
	public function verify_target_hash( ?string $expected_hash, string $current_target_value, string $name = '', string $key = '' ): array {
		$actual = Re_Translate_Manifest::hash_content( $current_target_value, $name, $key );
		if ( null === $expected_hash || '' === $expected_hash ) {
			return array(
				'status'        => 'unverified',
				'expected_hash' => null,
				'actual_hash'   => $actual,
			);
		}

		$normalized_expected = strtolower( $expected_hash );
		$matches             = hash_equals( $normalized_expected, $actual );

		return array(
			'status'        => $matches ? 'match' : 'conflict',
			'expected_hash' => $normalized_expected,
			'actual_hash'   => $actual,
		);
	}
}
