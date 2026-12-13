<?php
/**
 * Translates Advanced Custom Fields values.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Translation\Custom_Fields;

use TranslateSense\Includes\XML\Custom_Field_Rule_Resolver;
use TranslateSense\Includes\XML\Xml_Engine;
use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\Translation\Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles ACF-specific target metadata application, structure reconstruction, and ID mapping.
 */
class Acf {

	/**
	 * Apply value and reference key for a single ACF field or container.
	 *
	 * @param int    $source_post_id Source post ID.
	 * @param int    $target_post_id Target post ID.
	 * @param string $root_meta_key Root meta key.
	 * @param string $current_path Current path.
	 * @param string $field_type Field type.
	 * @param string $field_key Field key.
	 * @param array  $field_def Field def.
	 * @param string $action Action name.
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param bool   $is_existing Is existing.
	 * @param array  $resolved_rules Resolved rules.
	 * @param array  $custom_opts Custom options.
	 * @param array  $user_rules User XML rules.
	 */
	public static function apply_field_value(
		int $source_post_id,
		int $target_post_id,
		string $root_meta_key,
		string $current_path,
		string $field_type,
		string $field_key,
		array $field_def,
		string $action,
		string $source_lang,
		string $target_lang,
		bool $is_existing,
		array $resolved_rules,
		array $custom_opts,
		array $user_rules = array()
	): void {
		if ( empty( $user_rules ) ) {
			$user_rules = Xml_Engine::get_user_custom_field_rules();
		}
		switch ( $field_type ) {
			case 'text':
			case 'textarea':
			case 'wysiwyg':
				$raw_val = get_post_meta( $source_post_id, $current_path, true );
				if ( Custom_Field_Rule_Resolver::ACTION_TRANSLATE === $action ) {
					if ( is_string( $raw_val ) && '' !== trim( $raw_val ) ) {
						// If value contains only numbers, save as-is without translation.
						if ( Utils::is_only_numbers( $raw_val ) ) {
							update_post_meta( $target_post_id, $current_path, wp_slash( $raw_val ) );
						} else {
							$res        = Translate::translate_string( $raw_val, $source_lang, $target_lang, 'custom_field_' . $current_path, $custom_opts );
							$translated = ! empty( $res['translated'] ) ? (string) $res['translated'] : $raw_val;

							update_post_meta( $target_post_id, $current_path, wp_slash( $translated ) );
						}
					} else {
						update_post_meta( $target_post_id, $current_path, is_string( $raw_val ) ? wp_slash( $raw_val ) : $raw_val );
					}
				} else {
					update_post_meta( $target_post_id, $current_path, is_string( $raw_val ) ? wp_slash( $raw_val ) : $raw_val );
				}
				self::write_reference_key( $target_post_id, $current_path, $field_key );
				break;

			case 'link':
				$source_val = get_post_meta( $source_post_id, $current_path, true );
				if ( is_string( $source_val ) && is_serialized( $source_val ) ) {
					$source_val = Utils::safe_unserialize( $source_val );
				}

				if ( is_array( $source_val ) ) {
					$link_target = $source_val;
					if ( Custom_Field_Rule_Resolver::ACTION_TRANSLATE === $action && ! empty( $source_val['title'] ) && is_string( $source_val['title'] ) ) {
						$res        = Translate::translate_string( (string) $source_val['title'], $source_lang, $target_lang, 'custom_field_' . $current_path, $custom_opts );
						$translated = ! empty( $res['translated'] ) ? (string) $res['translated'] : (string) $source_val['title'];

						$link_target['title'] = $translated;
					}
					update_post_meta( $target_post_id, $current_path, $link_target );
				} else {
					update_post_meta( $target_post_id, $current_path, is_string( $source_val ) ? wp_slash( $source_val ) : $source_val );
				}
				self::write_reference_key( $target_post_id, $current_path, $field_key );
				break;

			case 'image':
			case 'file':
				$raw_id = get_post_meta( $source_post_id, $current_path, true );
				if ( is_numeric( $raw_id ) && (int) $raw_id > 0 ) {
					update_post_meta( $target_post_id, $current_path, self::map_attachment_id( (int) $raw_id, $target_lang ) );
				} else {
					update_post_meta( $target_post_id, $current_path, $raw_id );
				}
				self::write_reference_key( $target_post_id, $current_path, $field_key );
				break;

			case 'gallery':
				$raw_gallery = get_post_meta( $source_post_id, $current_path, true );
				if ( is_string( $raw_gallery ) && is_serialized( $raw_gallery ) ) {
					$raw_gallery = Utils::safe_unserialize( $raw_gallery );
				}
				if ( is_array( $raw_gallery ) ) {
					$mapped = array();
					foreach ( $raw_gallery as $item_id ) {
						$mapped[] = is_numeric( $item_id ) ? self::map_attachment_id( (int) $item_id, $target_lang ) : $item_id;
					}
					update_post_meta( $target_post_id, $current_path, $mapped );
				} else {
					update_post_meta( $target_post_id, $current_path, $raw_gallery );
				}
				self::write_reference_key( $target_post_id, $current_path, $field_key );
				break;

			case 'relationship':
			case 'post_object':
			case 'page_link':
				$raw_rel = get_post_meta( $source_post_id, $current_path, true );
				if ( is_string( $raw_rel ) && is_serialized( $raw_rel ) ) {
					$raw_rel = Utils::safe_unserialize( $raw_rel );
				}
				if ( is_array( $raw_rel ) ) {
					$mapped = array();
					foreach ( $raw_rel as $p_id ) {
						$mapped[] = is_numeric( $p_id ) ? self::map_post_id( (int) $p_id, $target_lang ) : $p_id;
					}
					update_post_meta( $target_post_id, $current_path, $mapped );
				} elseif ( is_numeric( $raw_rel ) && (int) $raw_rel > 0 ) {
					update_post_meta( $target_post_id, $current_path, self::map_post_id( (int) $raw_rel, $target_lang ) );
				} else {
					update_post_meta( $target_post_id, $current_path, $raw_rel );
				}
				self::write_reference_key( $target_post_id, $current_path, $field_key );
				break;

			case 'taxonomy':
				$raw_terms = get_post_meta( $source_post_id, $current_path, true );
				if ( is_string( $raw_terms ) && is_serialized( $raw_terms ) ) {
					$raw_terms = Utils::safe_unserialize( $raw_terms );
				}
				if ( is_array( $raw_terms ) ) {
					$mapped = array();
					foreach ( $raw_terms as $t_id ) {
						$mapped[] = is_numeric( $t_id ) ? self::map_term_id( (int) $t_id, $target_lang ) : $t_id;
					}
					update_post_meta( $target_post_id, $current_path, $mapped );
				} elseif ( is_numeric( $raw_terms ) && (int) $raw_terms > 0 ) {
					update_post_meta( $target_post_id, $current_path, self::map_term_id( (int) $raw_terms, $target_lang ) );
				} else {
					update_post_meta( $target_post_id, $current_path, $raw_terms );
				}
				self::write_reference_key( $target_post_id, $current_path, $field_key );
				break;

			default:
				$raw_val = get_post_meta( $source_post_id, $current_path, true );
				update_post_meta( $target_post_id, $current_path, is_string( $raw_val ) ? wp_slash( $raw_val ) : $raw_val );
				self::write_reference_key( $target_post_id, $current_path, $field_key );
				break;
		}
	}

	/**
	 * Write ACF reference key (_meta_key => field_key) to target post.
	 *
	 * @param int    $target_post_id Target post ID.
	 * @param string $meta_key Meta key.
	 * @param string $field_key Field key.
	 */
	public static function write_reference_key( int $target_post_id, string $meta_key, string $field_key ): void {
		if ( '' !== $field_key && 0 === strpos( $field_key, 'field_' ) ) {
			update_post_meta( $target_post_id, '_' . $meta_key, $field_key );
		}
	}

	/**
	 * Map attachment ID to translated attachment in target language.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $target_lang Target language code.
	 */
	public static function map_attachment_id( int $attachment_id, string $target_lang ): int {
		if ( ! Polylang_Bridge::is_media_translation_enabled() ) {
			return $attachment_id;
		}

		if ( $attachment_id > 0 && function_exists( 'pll_get_post' ) ) {
			$trans = pll_get_post( $attachment_id, $target_lang );
			if ( is_numeric( $trans ) && (int) $trans > 0 ) {
				return (int) $trans;
			}
		}

		return $attachment_id;
	}

	/**
	 * Map post ID to translated post in target language.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $target_lang Target language code.
	 */
	public static function map_post_id( int $post_id, string $target_lang ): int {
		if ( $post_id > 0 && class_exists( Polylang_Bridge::class ) ) {
			$trans = Polylang_Bridge::get_existing_translation_post_id( $post_id, $target_lang );
			if ( $trans > 0 && $trans !== $post_id ) {
				return $trans;
			}
		}

		return $post_id;
	}

	/**
	 * Map term ID to translated term in target language.
	 *
	 * @param int    $term_id Term ID.
	 * @param string $target_lang Target language code.
	 */
	public static function map_term_id( int $term_id, string $target_lang ): int {
		if ( $term_id > 0 && function_exists( 'pll_get_term' ) ) {
			$trans = pll_get_term( $term_id, $target_lang );
			if ( is_numeric( $trans ) && (int) $trans > 0 ) {
				return (int) $trans;
			}
		}

		return $term_id;
	}
}
