<?php
/**
 * Extracts translatable strings from Elementor page data.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Content\Parser\Builders;

use TranslateSense\Includes\XML\Xml_Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Elementor Page Builder Parser.
 */
class Elementor_Builder extends Base_Builder {

	/**
	 * Style and layout attributes excluded from translation processing.
	 *
	 * @var array<string>
	 */
	protected static $style_attributes_blocklist = array(
		'content_width',
		'title_size',
		'font_size',
		'margin',
		'padding',
		'background',
		'border',
		'color',
		'text_align',
		'font_weight',
		'font_family',
		'line_height',
		'letter_spacing',
		'text_transform',
		'border_radius',
		'box_shadow',
		'opacity',
		'width',
		'height',
		'display',
		'position',
		'z_index',
		'visibility',
		'align',
		'max_width',
		'content_typography_typography',
		'flex_justify_content',
		'title_color',
		'description_color',
		'email_content',
	);

	/**
	 * Partial key tokens indicating candidate translatable content.
	 *
	 * @var array<string>
	 */
	protected static $translatable_key_tokens = array(
		'title',
		'description',
		'editor',
		'text',
		'content',
		'label',
	);

	/**
	 * Exact attribute names indicating candidate translatable content.
	 *
	 * @var array<string>
	 */
	protected static $translatable_exact_keys = array(
		'caption',
		'heading',
		'sub_heading',
		'testimonial_content',
		'testimonial_job',
		'testimonial_name',
		'name',
	);

	/**
	 * Supported atomic control property keys.
	 *
	 * @var array<string>
	 */
	protected static $atomic_content_keys = array(
		'placeholder',
		'paragraph',
	);

	/**
	 * Cached Elementor widget metadata (human-readable title and controls) keyed by widget name.
	 *
	 * @var array<string, array{title: string, controls: array}>
	 */
	protected array $widget_metadata_cache = array();

	/**
	 * Builder slug.
	 */
	public function get_builder_slug(): string {
		return 'elementor';
	}

	/**
	 * Parse Elementor element structure into translatable strings.
	 *
	 * @param mixed  $content Elementor JSON string, decoded array, or empty (fetches post meta).
	 * @param int    $post_id Target post ID.
	 * @param string $lang Source language.
	 * @param array  $rules Elementor builder XML configuration rules.
	 * @return array
	 */
	public function parse( $content, int $post_id = 0, string $lang = '', array $rules = array() ): array {
		if ( empty( $rules ) ) {
			$all_engine_rules = Xml_Engine::get_all_rules();
			$rules            = $all_engine_rules['elementor'] ?? array();
		}

		$element_tree = array();
		if ( is_array( $content ) ) {
			$element_tree = $content;
		} elseif ( is_string( $content ) && ! empty( $content ) ) {
			$decoded_payload = json_decode( $content, true );
			if ( is_array( $decoded_payload ) ) {
				$element_tree = $decoded_payload;
			}
		}

		// Fallback to database post meta if elements not supplied in content.
		if ( empty( $element_tree ) && $post_id > 0 ) {
			$raw_meta = get_post_meta( $post_id, '_elementor_data', true );
			if ( ! empty( $raw_meta ) ) {
				$element_tree = is_string( $raw_meta ) ? json_decode( $raw_meta, true ) : $raw_meta;
			}
		}

		$extracted = array();
		if ( is_array( $element_tree ) && ! empty( $element_tree ) ) {
			$pending_rules = array();
			$this->extract_elements_recursive( $element_tree, $rules, $post_id, $lang, $extracted, 0, $pending_rules );
			$this->persist_discovered_rules_batch( $pending_rules );
		}

		return $extracted;
	}

	/**
	 * Recursively extract translatable strings from Elementor element trees.
	 *
	 * @param array      $elements Elementor element nodes.
	 * @param array      $elementor_rules Active elementor rules reference.
	 * @param int        $post_id Post ID.
	 * @param string     $lang Language code.
	 * @param array      $extracted Extracted string packages reference.
	 * @param int        $depth Nesting depth.
	 * @param array|null $pending_rules Optional accumulator for discovered rules to persist after traversal.
	 */
	public function extract_elements_recursive( array $elements, array &$elementor_rules, int $post_id, string $lang, array &$extracted, int $depth = 0, ?array &$pending_rules = null ): void {
		if ( empty( $elements ) || $depth > 100 ) {
			return;
		}

		$is_local_batch = ( null === $pending_rules );
		if ( $is_local_batch ) {
			$pending_rules = array();
		}

		foreach ( $elements as $element_node ) {
			if ( ! is_array( $element_node ) ) {
				continue;
			}

			$node_type   = $element_node['elType'] ?? '';
			$widget_name = $element_node['widgetType'] ?? ( 'widget' === $node_type ? ( $element_node['name'] ?? '' ) : '' );

			if ( 'widget' === $node_type && ! empty( $widget_name ) ) {
				$widget_settings     = $element_node['settings'] ?? array();
				$configured_fields   = $elementor_rules[ $widget_name ]['fields'] ?? array();
				$no_translate_fields = $elementor_rules[ $widget_name ]['no_translate'] ?? array();
				$mapped_rule_paths   = array();

				// Pre-register all noTranslate ghost fields to prevent extraction and discovery.
				foreach ( $no_translate_fields as $blocked_path => $is_blocked ) {
					$mapped_rule_paths[ (string) $blocked_path ] = true;
				}

				// 1. Extract strings according to pre-existing XML rules (skipping noTranslate)
				if ( ! empty( $configured_fields ) && is_array( $widget_settings ) ) {
					foreach ( $configured_fields as $field_path => $field_spec ) {
						if ( isset( $no_translate_fields[ (string) $field_path ] ) || ( is_array( $field_spec ) && isset( $field_spec['type'] ) && 'link' === strtolower( (string) $field_spec['type'] ) ) ) {
							continue;
						}
						$resolved_values = $this->resolve_field_path_values( $widget_settings, (string) $field_path );
						foreach ( $resolved_values as $string_val ) {
							if ( is_string( $string_val ) && '' !== trim( $string_val ) ) {
								$this->record_extracted_string( $post_id, $lang, $widget_name, (string) $field_path, $string_val, $extracted );
							}
						}
						$mapped_rule_paths[ (string) $field_path ] = true;
					}
				}

				// 2. Discover unmapped candidate text attributes using TranslateSense detection logic
				if ( is_array( $widget_settings ) && ! empty( $widget_settings ) ) {
					$discovered_rules = array();
					$this->discover_unmapped_widget_strings(
						$widget_settings,
						$widget_name,
						$mapped_rule_paths,
						$post_id,
						$lang,
						$extracted,
						$discovered_rules
					);

					// Collect discovered rules in memory and persist once after recursive traversal completes.
					if ( ! empty( $discovered_rules ) ) {
						if ( ! isset( $pending_rules[ $widget_name ] ) ) {
							$pending_rules[ $widget_name ] = array();
						}
						foreach ( $discovered_rules as $new_path => $schema_info ) {
							$pending_rules[ $widget_name ][ $new_path ]             = $schema_info;
							$elementor_rules[ $widget_name ]['fields'][ $new_path ] = array(
								'path'        => $new_path,
								'name'        => $new_path,
								'type'        => $schema_info['type'] ?? 'title',
								'editor_type' => $schema_info['editor_type'] ?? 'LINE',
							);
						}
					}
				}
			}

			// Traverse nested containers/elements.
			if ( ! empty( $element_node['elements'] ) && is_array( $element_node['elements'] ) ) {
				$this->extract_elements_recursive( $element_node['elements'], $elementor_rules, $post_id, $lang, $extracted, $depth + 1, $pending_rules );
			}
		}

		if ( $is_local_batch && ! empty( $pending_rules ) ) {
			$this->persist_discovered_rules_batch( $pending_rules );
		}
	}

	/**
	 * Persist collected unmapped Elementor widget rules in a single batch after traversal.
	 *
	 * @param array<string, array> $pending_rules Discovered rules grouped by widget name.
	 */
	protected function persist_discovered_rules_batch( array $pending_rules ): void {
		if ( empty( $pending_rules ) ) {
			return;
		}

		$authorized_rules = array();
		foreach ( $pending_rules as $widget_name => $discovered_rules ) {
			if ( empty( $discovered_rules ) ) {
				continue;
			}
			$can_persist = current_user_can( 'manage_options' ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() );
			$can_persist = (bool) apply_filters( 'translatesense_can_persist_xml_rules', $can_persist, 'elementor', $widget_name, $discovered_rules );

			if ( $can_persist ) {
				$authorized_rules[ $widget_name ] = $discovered_rules;
			} else {
				$this->log_xml_rule_persistence_issue( $widget_name, $discovered_rules, 'persistence_not_authorized' );
			}
		}

		if ( ! empty( $authorized_rules ) ) {
			$persist_result = Xml_Engine::append_custom_rules( 'elementor', $authorized_rules );
			if ( false === $persist_result || is_wp_error( $persist_result ) ) {
				foreach ( $authorized_rules as $widget_name => $discovered_rules ) {
					$this->log_xml_rule_persistence_issue( $widget_name, $discovered_rules, 'append_custom_rule_returned_false' );
				}
			}
		}
	}

	/**
	 * Inspect widget settings to extract unmapped translatable strings and register new XML definitions.
	 *
	 * @param array  $settings Widget control settings.
	 * @param string $widget_name Widget identifier.
	 * @param array  $mapped_rule_paths Mapped XML paths to skip.
	 * @param int    $post_id Post ID.
	 * @param string $lang Language code.
	 * @param array  $extracted Extracted output accumulator.
	 * @param array  $discovered_rules Discovered XML rule fields accumulator.
	 */
	protected function discover_unmapped_widget_strings( array $settings, string $widget_name, array $mapped_rule_paths, int $post_id, string $lang, array &$extracted, array &$discovered_rules ): void {
		foreach ( $settings as $attr_name => $attr_payload ) {
			$attr_key = (string) $attr_name;

			// Skip CSS / layout formatting controls.
			if ( $this->is_style_attribute( $attr_key ) ) {
				continue;
			}

			// Discover translatable strings and rules recursively (including repeaters & inner childs).
			$this->discover_nested_settings_recursive(
				$attr_payload,
				$attr_key,
				$widget_name,
				$mapped_rule_paths,
				$post_id,
				$lang,
				$extracted,
				$discovered_rules
			);
		}
	}

	/**
	 * Recursively discover translatable fields within complex settings, repeaters, and inner child objects.
	 *
	 * @param mixed  $data Setting value or array node.
	 * @param string $path_prefix Current path prefix.
	 * @param string $widget_name Widget identifier.
	 * @param array  $mapped_rule_paths Already mapped paths to skip.
	 * @param int    $post_id Post ID.
	 * @param string $lang Language code.
	 * @param array  $extracted Extracted output accumulator.
	 * @param array  $discovered_rules Discovered XML rule fields accumulator.
	 * @param string $repeater_key Repeater key.
	 */
	protected function discover_nested_settings_recursive( $data, string $path_prefix, string $widget_name, array $mapped_rule_paths, int $post_id, string $lang, array &$extracted, array &$discovered_rules, string $repeater_key = '' ): void {
		if ( is_string( $data ) ) {
			$last_segment = substr( strrchr( '>' . $path_prefix, '>' ), 1 );
			if ( $this->is_translatable_attribute_key( $last_segment ) && '' !== trim( $data ) ) {
				if ( ! isset( $mapped_rule_paths[ $path_prefix ] ) ) {
					$this->record_extracted_string( $post_id, $lang, $widget_name, $path_prefix, $data, $extracted );
					$discovered_rules[ $path_prefix ] = $this->infer_field_xml_schema( $path_prefix, $data, $widget_name, $repeater_key );
				}
			}
			return;
		}

		if ( ! is_array( $data ) || empty( $data ) ) {
			return;
		}

		// Case: Atomic control payload ($$type schema).
		if ( isset( $data['$$type'] ) ) {
			$last_segment = substr( strrchr( '>' . $path_prefix, '>' ), 1 );
			$atomic_items = $this->resolve_atomic_control_strings( $data, $last_segment, $path_prefix );
			foreach ( $atomic_items as $sub_path => $atomic_text ) {
				if ( ! isset( $mapped_rule_paths[ $sub_path ] ) ) {
					$this->record_extracted_string( $post_id, $lang, $widget_name, $sub_path, $atomic_text, $extracted );
					$discovered_rules[ $sub_path ] = $this->infer_field_xml_schema( $sub_path, $atomic_text, $widget_name, $repeater_key );
				}
			}
			return;
		}

		// Case: Sequential list or repeater collection (numeric keys starting at zero).
		if ( array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
			foreach ( $data as $item ) {
				if ( is_array( $item ) ) {
					$item_repeater_key = ( '' === $repeater_key ) ? $path_prefix : $repeater_key;
					foreach ( $item as $prop_name => $prop_val ) {
						$prop_key = (string) $prop_name;
						if ( $this->is_style_attribute( $prop_key ) ) {
							continue;
						}
						$sub_path = $path_prefix . '>' . $prop_key;
						$this->discover_nested_settings_recursive( $prop_val, $sub_path, $widget_name, $mapped_rule_paths, $post_id, $lang, $extracted, $discovered_rules, $item_repeater_key );
					}
				} elseif ( is_string( $item ) ) {
					$this->discover_nested_settings_recursive( $item, $path_prefix, $widget_name, $mapped_rule_paths, $post_id, $lang, $extracted, $discovered_rules, $repeater_key );
				}
			}
			return;
		}

		// Case: Associative dictionary / nested inner child object ([ 'tab_title' => '...', 'link' => [ 'url' => '...' ] ]).
		foreach ( $data as $prop_name => $prop_val ) {
			$prop_key = (string) $prop_name;
			if ( $this->is_style_attribute( $prop_key ) ) {
				continue;
			}
			$sub_path = ( '' !== $path_prefix ) ? ( $path_prefix . '>' . $prop_key ) : $prop_key;
			$this->discover_nested_settings_recursive( $prop_val, $sub_path, $widget_name, $mapped_rule_paths, $post_id, $lang, $extracted, $discovered_rules, $repeater_key );
		}
	}

	/**
	 * Retrieve all string values matching a delimited or repeater path specification.
	 *
	 * @param array  $settings Widget settings array.
	 * @param string $field_path Target path (e.g. 'title', 'link>url', 'tabs>tab_title').
	 * @return array<string>
	 */
	protected function resolve_field_path_values( array $settings, string $field_path ): array {
		$delimiter = false !== strpos( $field_path, '>' ) ? '>' : ( false !== strpos( $field_path, '.' ) ? '.' : '' );
		if ( empty( $delimiter ) ) {
			if ( isset( $settings[ $field_path ] ) && is_string( $settings[ $field_path ] ) ) {
				return array( $settings[ $field_path ] );
			}
			return array();
		}

		$path_segments  = explode( $delimiter, $field_path );
		$active_cursors = array( $settings );

		foreach ( $path_segments as $segment ) {
			$next_cursors = array();
			foreach ( $active_cursors as $cursor ) {
				if ( ! is_array( $cursor ) ) {
					continue;
				}

				if ( isset( $cursor[ $segment ] ) ) {
					$entry = $cursor[ $segment ];
					if ( is_array( $entry ) && array_keys( $entry ) === range( 0, count( $entry ) - 1 ) ) {
						// Indexed list / repeater items.
						foreach ( $entry as $item_node ) {
							if ( is_array( $item_node ) ) {
								$next_cursors[] = $item_node;
							}
						}
					} else {
						$next_cursors[] = $entry;
					}
				}
			}
			$active_cursors = $next_cursors;
		}

		$resolved_strings = array();
		foreach ( $active_cursors as $leaf_val ) {
			if ( is_string( $leaf_val ) && '' !== trim( $leaf_val ) ) {
				$resolved_strings[] = $leaf_val;
			}
		}

		return $resolved_strings;
	}

	/**
	 * Extract text from Elementor atomic structure objects ($$type: 'html-v3', 'string', or 'escaped-html').
	 *
	 * @param mixed  $control_payload Elementor control payload.
	 * @param string $attribute_key Key name.
	 * @param string $path_prefix Path prefix.
	 * @return array<string, string> Map of path => string content
	 */
	protected function resolve_atomic_control_strings( $control_payload, string $attribute_key, string $path_prefix ): array {
		if ( ! is_array( $control_payload ) || empty( $control_payload['$$type'] ) ) {
			return array();
		}

		if ( ! $this->is_translatable_attribute_key( $attribute_key ) && ! in_array( strtolower( $attribute_key ), self::$atomic_content_keys, true ) ) {
			return array();
		}

		$resolved_map = array();
		$type_tag     = $control_payload['$$type'];

		if ( 'html-v3' === $type_tag ) {
			if ( isset( $control_payload['value']['content'] ) && is_array( $control_payload['value']['content'] ) ) {
				$inner_content = $control_payload['value']['content'];
				if ( isset( $inner_content['$$type'] ) && 'string' === $inner_content['$$type'] && isset( $inner_content['value'] ) && is_string( $inner_content['value'] ) && '' !== trim( $inner_content['value'] ) ) {
					$resolved_map[ $path_prefix . '>value>content>value' ] = $inner_content['value'];
				}
			}
		} elseif ( in_array( $type_tag, array( 'string', 'escaped-html' ), true ) ) {
			if ( isset( $control_payload['value'] ) && is_string( $control_payload['value'] ) && '' !== trim( $control_payload['value'] ) ) {
				$resolved_map[ $path_prefix . '>value' ] = $control_payload['value'];
			}
		}

		return $resolved_map;
	}

	/**
	 * Resolve `Widget Name: Setting Label` from Elementor widget and control definitions.
	 *
	 * @param string $widget_name  Elementor widget name.
	 * @param string $field_path   Full field path.
	 * @param string $repeater_key Optional repeater parent key.
	 * @return string
	 */
	protected function resolve_field_type_label( string $widget_name, string $field_path, string $repeater_key = '' ): string {
		if ( ! isset( $this->widget_metadata_cache[ $widget_name ] ) ) {
			$title    = '';
			$controls = array();
			if ( class_exists( '\Elementor\Plugin' ) && ! empty( \Elementor\Plugin::$instance->widgets_manager ) ) {
				try {
					$widget_obj = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $widget_name );
					if ( is_object( $widget_obj ) ) {
						$title    = method_exists( $widget_obj, 'get_title' ) ? (string) $widget_obj->get_title() : '';
						$controls = method_exists( $widget_obj, 'get_controls' ) ? (array) $widget_obj->get_controls() : array();
					}
				} catch ( \Throwable $exception ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Fallback below formats labels safely.
				}
			}
			$this->widget_metadata_cache[ $widget_name ] = array(
				'title'    => $title,
				'controls' => $controls,
			);
		}

		$clean    = static fn( string $val ): string => trim( wp_strip_all_tags( html_entity_decode( $val, ENT_QUOTES, 'UTF-8' ) ) );
		$humanize = static fn( string $val ): string => ucwords( trim( (string) preg_replace( '/[_-]+/', ' ', $val ) ) );

		$meta         = $this->widget_metadata_cache[ $widget_name ];
		$controls     = $meta['controls'];
		$widget_label = $clean( $meta['title'] );

		if ( ! $widget_label ) {
			$widget_label = $humanize( $widget_name );
		}

		$setting_key = '' !== $repeater_key
			? (string) strtok( 0 === strpos( $field_path, $repeater_key . '>' ) ? substr( $field_path, strlen( $repeater_key ) + 1 ) : $field_path, '>' )
			: (string) strtok( $field_path, '>' );

		$raw_label = '';
		if ( '' !== $repeater_key && isset( $controls[ $repeater_key ]['fields'] ) && is_array( $controls[ $repeater_key ]['fields'] ) ) {
			$rep_fields = $controls[ $repeater_key ]['fields'];
			if ( ! empty( $rep_fields[ $setting_key ]['label'] ) ) {
				$raw_label = (string) $rep_fields[ $setting_key ]['label'];
			} else {
				foreach ( $rep_fields as $field_def ) {
					if ( is_array( $field_def ) && ( $field_def['name'] ?? '' ) === $setting_key && ! empty( $field_def['label'] ) ) {
						$raw_label = (string) $field_def['label'];
						break;
					}
				}
			}
		} elseif ( ! empty( $controls[ $setting_key ]['label'] ) ) {
			$raw_label = (string) $controls[ $setting_key ]['label'];
		}

		$setting_label = $clean( $raw_label );

		if ( ! $setting_label ) {
			$setting_label = $humanize( $setting_key );
		}

		return sprintf( '%s: %s', $widget_label, $setting_label );
	}

	/**
	 * Infer XML field type (`Widget Name: Setting Label`), editor type, and optional repeater metadata.
	 *
	 * @param string $field_path   Path name.
	 * @param string $sample_val   Sample string value.
	 * @param string $widget_name  Elementor widget name.
	 * @param string $repeater_key Optional repeater parent setting key.
	 * @return array{type: string, editor_type: string, fields-in-item?: string, field_key?: string}
	 */
	protected function infer_field_xml_schema( string $field_path, string $sample_val, string $widget_name = '', string $repeater_key = '' ): array {
		$is_visual_content = ( strlen( $sample_val ) > 50 || false !== strpos( $sample_val, '<' ) );
		$type_label        = '' !== $widget_name
			? $this->resolve_field_type_label( $widget_name, $field_path, $repeater_key )
			: ucwords( trim( (string) preg_replace( '/[_-]+/', ' ', $field_path ) ) );

		$schema = array(
			'type'        => $type_label,
			'editor_type' => $is_visual_content ? 'VISUAL' : 'LINE',
		);

		if ( '' !== $repeater_key ) {
			$child_key = ( 0 === strpos( $field_path, $repeater_key . '>' ) )
				? substr( $field_path, strlen( $repeater_key ) + 1 )
				: $field_path;
			if ( '' !== $child_key ) {
				$schema['fields-in-item'] = $repeater_key;
				$schema['field_key']      = $child_key;
			}
		}

		return $schema;
	}

	/**
	 * Verify if an attribute represents a CSS or styling parameter.
	 *
	 * @param string $attribute_key Attribute key.
	 * @return bool
	 */
	protected function is_style_attribute( string $attribute_key ): bool {
		$normalized = strtolower( $attribute_key );
		foreach ( self::$style_attributes_blocklist as $style_prop ) {
			if ( false !== strpos( $normalized, $style_prop ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Verify if an attribute name matches translatable text patterns.
	 *
	 * @param string $attribute_key Attribute key.
	 * @return bool
	 */
	protected function is_translatable_attribute_key( string $attribute_key ): bool {
		$normalized = strtolower( $attribute_key );

		foreach ( self::$translatable_key_tokens as $token ) {
			if ( false !== strpos( $normalized, $token ) ) {
				return true;
			}
		}

		foreach ( self::$translatable_exact_keys as $exact_key ) {
			if ( strtolower( $exact_key ) === $normalized ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Log discovered Elementor rules that could not be persisted.
	 *
	 * Avoid logging field values because they may contain private page content.
	 *
	 * @param string $widget_name      Elementor widget name.
	 * @param array  $discovered_rules Discovered field rules.
	 * @param string $reason           Persistence failure reason.
	 */
	protected function log_xml_rule_persistence_issue( string $widget_name, array $discovered_rules, string $reason ): void {
		$paths   = array_map( 'strval', array_keys( $discovered_rules ) );
		$message = sprintf(
			'TranslateSense Elementor XML rule persistence issue. Widget: %s. Reason: %s. Paths: %s',
			sanitize_key( $widget_name ),
			sanitize_key( $reason ),
			implode( ', ', array_map( 'sanitize_text_field', $paths ) )
		);

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		do_action( 'translatesense_elementor_xml_rule_persistence_issue', $widget_name, $discovered_rules, $reason );
	}
}
