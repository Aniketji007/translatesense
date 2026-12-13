<?php
/**
 * Extracts translatable strings from custom fields.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Content\Parser\Custom_Fields;

use TranslateSense\Includes\XML\Xml_Engine;
use TranslateSense\Includes\XML\Custom_Field_Rule_Resolver;
use TranslateSense\Includes\Content\Parser\Dom_Filter;
use TranslateSense\Includes\Helper\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discovers custom fields (both ACF and standard post meta), computes change hashes, and extracts strings.
 */
class Custom_Field_Parser {

	const MAX_DEPTH        = 10;
	const MAX_STRING_LIMIT = 500;

	/**
	 * Get all custom fields for a post (ACF fields and user XML custom meta).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $editor_type Editor type, such as gutenberg, elementor or classic.
	 */
	public static function get_post_fields( int $post_id, string $editor_type = 'all' ): array {
		if ( $post_id <= 0 ) {
			return array();
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$fields = array();

		// 1. Discover ACF fields if ACF is active
		if ( Acf::is_active() ) {
			$fields = Acf::get_fields( $post_id );
		}

		// 2. Discover standard custom meta fields configured in user XML rules
		$user_rules = Xml_Engine::get_user_custom_field_rules( $editor_type );
		if ( ! empty( $user_rules ) ) {
			$post_meta = get_post_meta( $post_id );
			if ( is_array( $post_meta ) ) {
				foreach ( $post_meta as $meta_key => $values ) {
					$meta_key = (string) $meta_key;

					// Skip already-discovered ACF fields and internal underscore keys unless explicitly/wildcard-matched in user rules.
					if ( isset( $fields[ $meta_key ] ) ) {
						continue;
					}

					$matched = Custom_Field_Rule_Resolver::matches_user_rule( $meta_key, $user_rules );
					if ( ! $matched ) {
						continue;
					}

					$fields[ $meta_key ] = array(
						'meta_key'    => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'field_key'   => '',
						'field_type'  => 'text',
						'parent_key'  => '',
						'field_def'   => array(),
						'source_type' => 'custom_field',
					);
				}
			}
		}

		return $fields;
	}

	/**
	 * Get deterministic schema hash for fields.
	 *
	 * @param array $fields List of fields.
	 */
	public static function get_schema_hash( array $fields ): string {
		$summary = array();
		foreach ( $fields as $key => $info ) {
			$summary[ $key ] = (string) ( $info['field_type'] ?? '' ) . ':' . (string) ( $info['field_key'] ?? '' );
		}
		ksort( $summary );
		return md5( (string) wp_json_encode( $summary ) );
	}

	/**
	 * Get deterministic hash of source values for change detection.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $fields List of fields.
	 */
	public static function get_values_hash( int $post_id, array $fields ): string {
		if ( $post_id <= 0 || empty( $fields ) ) {
			return '';
		}

		$all_meta        = get_post_meta( $post_id );
		$all_meta        = is_array( $all_meta ) ? $all_meta : array();
		$container_types = array( 'repeater', 'group', 'flexible_content', 'clone' );
		$values_map      = array();

		foreach ( $fields as $meta_key => $field_info ) {
			$meta_key_str = (string) $meta_key;
			$raw_val      = get_post_meta( $post_id, $meta_key_str, true );
			if ( is_string( $raw_val ) ) {
				$raw_val = str_replace( "\r\n", "\n", $raw_val );
			}
			$values_map[ $meta_key_str ] = $raw_val;

			$field_type = strtolower( (string) ( $field_info['field_type'] ?? '' ) );
			if ( in_array( $field_type, $container_types, true ) && ! empty( $all_meta ) ) {
				$sub_prefix = $meta_key_str . '_';
				foreach ( $all_meta as $sub_key => $sub_values ) {
					$sub_key_str = (string) $sub_key;
					if ( 0 !== strpos( $sub_key_str, $sub_prefix ) || 0 === strpos( $sub_key_str, '_' ) ) {
						continue;
					}
					$sub_val = is_array( $sub_values ) && array_key_exists( 0, $sub_values ) ? $sub_values[0] : $sub_values;
					if ( is_string( $sub_val ) ) {
						$sub_val = str_replace( "\r\n", "\n", $sub_val );
					}
					$values_map[ $sub_key_str ] = $sub_val;
				}
			}
		}
		ksort( $values_map );
		return md5( (string) wp_json_encode( $values_map ) );
	}

	/**
	 * Check if a value contains only numbers.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_only_numbers( $value ): bool {
		return Utils::is_only_numbers( $value );
	}

	/**
	 * Extract eligible translatable strings from custom fields.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $fields List of fields.
	 * @param array $resolved_rules Resolved rules.
	 * @param int   $max_depth Max depth.
	 * @param array $user_rules User custom field rules.
	 */
	public static function extract_strings(
		int $post_id,
		array $fields,
		array $resolved_rules,
		int $max_depth = self::MAX_DEPTH,
		array $user_rules = array()
	): array {
		if ( $post_id <= 0 || empty( $fields ) ) {
			return array();
		}

		if ( empty( $user_rules ) ) {
			$user_rules = Xml_Engine::get_user_custom_field_rules();
		}

		$strings = array();

		foreach ( $fields as $meta_key => $field_info ) {
			if ( count( $strings ) >= self::MAX_STRING_LIMIT ) {
				break;
			}

			$rule = $resolved_rules[ $meta_key ] ?? null;
			if ( ! $rule || Custom_Field_Rule_Resolver::ACTION_TRANSLATE !== $rule['action'] ) {
				continue;
			}

			$source_type = $field_info['source_type'] ?? ( ! empty( $field_info['field_key'] ) ? 'acf' : 'custom_field' );

			if ( 'acf' === $source_type ) {
				Acf::extract_field_strings(
					$post_id,
					$meta_key,
					$meta_key,
					(string) ( $field_info['field_type'] ?? 'text' ),
					(string) ( $field_info['field_key'] ?? '' ),
					$field_info['field_def'] ?? array(),
					$resolved_rules,
					$strings,
					0,
					$max_depth,
					$user_rules
				);
			} else {
				// Standard custom field string extraction.
				$raw_val = get_post_meta( $post_id, $meta_key, true );
				if ( is_string( $raw_val ) && '' !== trim( $raw_val ) ) {
					$clean_val = trim( $raw_val );

					// Skip values that contain only numbers.
					if ( self::is_only_numbers( $clean_val ) ) {
						continue;
					}

					if ( class_exists( Dom_Filter::class ) ) {
						$filtered = Dom_Filter::filter_dom_content( $clean_val );
						if ( false !== $filtered && '' !== trim( (string) $filtered ) ) {
							$clean_val = trim( (string) $filtered );
						}
					}

					if ( self::is_only_numbers( $clean_val ) ) {
						continue;
					}

					$strings[] = array(
						'meta_key'    => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'path'        => $meta_key,
						'value'       => $clean_val,
						'raw_value'   => $raw_val,
						'field_type'  => 'custom_field',
						'field_key'   => '',
						'source_type' => 'custom_field',
					);
				}
			}
		}

		return $strings;
	}
}
