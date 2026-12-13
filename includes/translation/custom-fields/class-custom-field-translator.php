<?php
/**
 * Translates custom field values.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Translation\Custom_Fields;

use TranslateSense\Includes\XML\Xml_Engine;
use TranslateSense\Includes\XML\Custom_Field_Rule_Resolver;
use TranslateSense\Includes\Content\Parser\Custom_Fields\Custom_Field_Parser;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\Translation\Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies custom field (standard meta and ACF) translations, copy rules, and target metadata.
 */
class Custom_Field_Translator {

	/**
	 * Apply custom-field rules and translations to target post.
	 *
	 * @param int    $source_post_id Source post ID.
	 * @param int    $target_post_id Target post ID.
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param bool   $is_existing Is existing.
	 * @param array  $custom_opts Custom options.
	 */
	public static function apply_target_metadata(
		int $source_post_id,
		int $target_post_id,
		string $source_lang,
		string $target_lang,
		bool $is_existing = false,
		array $custom_opts = array()
	): array {

		if ( ! isset( $custom_opts['translate_links'] ) ) {
			$custom_opts['translate_links'] = true;
		}

		if ( $source_post_id <= 0 || $target_post_id <= 0 || empty( $target_lang ) ) {
			return array();
		}

		// If Polylang custom fields synchronization is enabled, skip translating custom fields.
		if ( Polylang_Bridge::is_custom_fields_sync_enabled() ) {
			return array();
		}

		$fields = Custom_Field_Parser::get_post_fields( $source_post_id );
		if ( empty( $fields ) ) {
			return array();
		}

		$user_rules     = Xml_Engine::get_user_custom_field_rules();
		$resolved_rules = Custom_Field_Rule_Resolver::resolve_all_rules( $fields, $user_rules );
		$applied        = array();

		foreach ( $fields as $meta_key => $field_info ) {
			// Never overwrite media keys when Polylang media translation is enabled.
			if ( Polylang_Bridge::is_media_translation_enabled() && in_array( $meta_key, array( '_thumbnail_id', '_product_image_gallery' ), true ) ) {
				continue;
			}

			$rule   = $resolved_rules[ $meta_key ] ?? null;
			$action = $rule['action'] ?? Custom_Field_Rule_Resolver::ACTION_COPY;

			// Action: Ignore.
			if ( Custom_Field_Rule_Resolver::ACTION_IGNORE === $action ) {
				$applied[ $meta_key ] = 'ignore';
				continue;
			}

			// Action: Copy-Once on existing target post.
			if ( Custom_Field_Rule_Resolver::ACTION_COPY_ONCE === $action && $is_existing && metadata_exists( 'post', $target_post_id, $meta_key ) ) {
				$applied[ $meta_key ] = 'copy-once-skipped';
				continue;
			}

			$source_type = $field_info['source_type'] ?? ( ! empty( $field_info['field_key'] ) ? 'acf' : 'custom_field' );

			if ( 'acf' === $source_type ) {
				Acf::apply_field_value(
					$source_post_id,
					$target_post_id,
					$meta_key,
					$meta_key,
					(string) ( $field_info['field_type'] ?? 'text' ),
					(string) ( $field_info['field_key'] ?? '' ),
					$field_info['field_def'] ?? array(),
					$action,
					$source_lang,
					$target_lang,
					$is_existing,
					$resolved_rules,
					$custom_opts,
					$user_rules
				);
			} else {
				// Standard custom field application.
				$raw_val = get_post_meta( $source_post_id, $meta_key, true );
				if ( Custom_Field_Rule_Resolver::ACTION_TRANSLATE === $action ) {
					if ( is_string( $raw_val ) && '' !== trim( $raw_val ) ) {
						// If value contains only numbers, save as-is without translation.
						if ( Custom_Field_Parser::is_only_numbers( $raw_val ) ) {
							update_post_meta( $target_post_id, $meta_key, wp_slash( $raw_val ) );
						} else {
							$res = Translate::translate_string( $raw_val, $source_lang, $target_lang, 'custom_field_' . $meta_key, $custom_opts );

							$translated = ! empty( $res['translated'] ) ? (string) $res['translated'] : $raw_val;
							update_post_meta( $target_post_id, $meta_key, wp_slash( $translated ) );
						}
					} else {
						update_post_meta( $target_post_id, $meta_key, is_string( $raw_val ) ? wp_slash( $raw_val ) : $raw_val );
					}
				} else {
					update_post_meta( $target_post_id, $meta_key, is_string( $raw_val ) ? wp_slash( $raw_val ) : $raw_val );
				}
			}

			$applied[ $meta_key ] = $action;
		}

		return $applied;
	}
}
