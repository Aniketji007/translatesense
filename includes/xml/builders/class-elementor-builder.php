<?php
/**
 * Builds the Elementor section of the XML translation configuration.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\XML\Builders;

use SimpleXMLElement;
use DOMDocument;
use DOMElement;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the Elementor section of the XML translation configuration.
 */
class Elementor_Builder extends Base_Builder {

	/**
	 * Builder slug.
	 *
	 * @var string
	 */
	protected $builder_slug = 'elementor';

	/**
	 * Section name.
	 *
	 * @var string
	 */
	protected $section_name = 'elementor-widgets';

	/**
	 * Get default XML skeleton.
	 *
	 * @return string
	 */
	public function get_default_skeleton(): string {
		return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<wpml-config>\n    <elementor-widgets>\n    </elementor-widgets>\n</wpml-config>";
	}

	/**
	 * Extract widget snippet.
	 *
	 * @param SimpleXMLElement $xml XML string.
	 * @param string           $name Name.
	 * @return string|null
	 */
	public function extract_widget_snippet( SimpleXMLElement $xml, string $name ) {
		if ( isset( $xml->{'elementor-widgets'}->widget ) ) {
			foreach ( $xml->{'elementor-widgets'}->widget as $wdg ) {
				if ( (string) $wdg['name'] === $name ) {
					return self::wrap_node_in_config( $wdg, $this->section_name );
				}
			}
		}
		return null;
	}

	/**
	 * Convert flat path list into nested tree.
	 *
	 * @param array $field_details Field details.
	 * @return array
	 */
	public function build_fields_tree( array $field_details ): array {
		$tree = array();
		foreach ( $field_details as $path => $info ) {
			$delimiter = false !== strpos( (string) $path, '>' ) ? '>' : ( false !== strpos( (string) $path, '.' ) ? '.' : '' );
			$segments  = empty( $delimiter ) ? array( (string) $path ) : explode( $delimiter, (string) $path );
			$cursor    = &$tree;
			$len       = count( $segments );
			foreach ( $segments as $i => $segment ) {
				$segment = trim( $segment );
				if ( '' === $segment ) {
					continue;
				}
				if ( $i === $len - 1 ) {
					if ( ! isset( $cursor[ $segment ] ) || ! is_array( $cursor[ $segment ] ) ) {
						$cursor[ $segment ] = array();
					}
					$cursor[ $segment ]['__leaf__'] = $info;
				} else {
					if ( ! isset( $cursor[ $segment ] ) || ! is_array( $cursor[ $segment ] ) ) {
						$cursor[ $segment ] = array();
					}
					$cursor = &$cursor[ $segment ];
				}
			}
		}
		return $tree;
	}

	/**
	 * Recursively append tree nodes into DOMElement.
	 *
	 * @param DOMDocument $dom DOM document.
	 * @param DOMElement  $parent_element Parent element.
	 * @param array       $tree Tree.
	 */
	private function append_tree_to_dom( DOMDocument $dom, DOMElement $parent_element, array $tree ): void {
		foreach ( $tree as $key => $sub_tree ) {
			$f_node = $dom->createElement(
				'field',
				htmlspecialchars( (string) $key, ENT_XML1 | ENT_COMPAT, 'UTF-8' )
			);

			if ( isset( $sub_tree['__leaf__'] ) ) {
				$info = $sub_tree['__leaf__'];
				$f_node->setAttribute( 'type', $info['type'] ?? 'title' );
				$f_node->setAttribute( 'editor_type', $info['editor_type'] ?? 'LINE' );
				if ( ! empty( $info['noTranslate'] ) ) {
					$f_node->setAttribute( 'noTranslate', 'true' );
				}
			}

			$child_tree = array_filter(
				$sub_tree,
				function ( $k ) {
					return '__leaf__' !== $k;
				},
				ARRAY_FILTER_USE_KEY
			);

			if ( ! empty( $child_tree ) ) {
				$this->append_tree_to_dom( $dom, $f_node, $child_tree );
			}

			$parent_element->appendChild( $f_node );
		}
	}

	/**
	 * Recursively append tree nodes into SimpleXMLElement.
	 *
	 * @param SimpleXMLElement $parent_node Parent node.
	 * @param array            $tree Tree.
	 */
	private function append_tree_to_simplexml( SimpleXMLElement $parent_node, array $tree ): void {
		foreach ( $tree as $key => $sub_tree ) {
			$target_node = null;
			if ( isset( $parent_node->field ) ) {
				foreach ( $parent_node->field as $fld ) {
					$fld_key = isset( $fld['key'] ) ? (string) $fld['key'] : trim( (string) $fld );
					if ( $fld_key === (string) $key ) {
						$target_node = $fld;
						break;
					}
				}
			}

			if ( ! $target_node ) {
				$target_node = $parent_node->addChild(
					'field',
					htmlspecialchars( (string) $key, ENT_XML1 | ENT_COMPAT, 'UTF-8' )
				);
			}

			if ( isset( $sub_tree['__leaf__'] ) ) {
				$info = $sub_tree['__leaf__'];
				if ( ! isset( $target_node['type'] ) ) {
					$target_node->addAttribute( 'type', $info['type'] ?? 'title' );
				}
				if ( ! isset( $target_node['editor_type'] ) ) {
					$target_node->addAttribute( 'editor_type', $info['editor_type'] ?? 'LINE' );
				}
			}

			$child_tree = array_filter(
				$sub_tree,
				function ( $k ) {
					return '__leaf__' !== $k;
				},
				ARRAY_FILTER_USE_KEY
			);

			if ( ! empty( $child_tree ) ) {
				$this->append_tree_to_simplexml( $target_node, $child_tree );
			}
		}
	}

	/**
	 * Split field specs into normal `<fields>` entries and `<fields-in-item>` repeater groups.
	 *
	 * @param array $field_details Field details.
	 * @return array{0: array, 1: array<string, array>}
	 */
	private function split_repeater_fields( array $field_details ): array {
		$normal    = array();
		$repeaters = array();

		foreach ( $field_details as $path => $info ) {
			if ( is_array( $info ) && ! empty( $info['fields-in-item'] ) ) {
				$parent_key                             = (string) $info['fields-in-item'];
				$child_key                              = ! empty( $info['field_key'] ) ? (string) $info['field_key'] : preg_replace( '/^' . preg_quote( $parent_key . '>', '/' ) . '/', '', (string) $path );
				$repeaters[ $parent_key ][ $child_key ] = $info;
			} else {
				$normal[ $path ] = $info;
			}
		}

		return array( $normal, $repeaters );
	}

	/**
	 * Generate snippet XML.
	 *
	 * @param string $name Name.
	 * @param array  $field_details Field details.
	 * @return string
	 */
	public function generate_snippet( string $name, array $field_details ): string {
		$dom               = new DOMDocument( '1.0', 'UTF-8' );
		$dom->formatOutput = true;
		$root              = $dom->createElement( 'wpml-config' );
		$dom->appendChild( $root );

		$section = $dom->createElement( $this->section_name );
		$widget  = $dom->createElement( 'widget' );
		$widget->setAttribute( 'name', $name );

		$conditions = $dom->createElement( 'conditions' );
		$condition  = $dom->createElement( 'condition' );
		$condition->setAttribute( 'key', 'widgetType' );
		$condition->appendChild( $dom->createTextNode( $name ) );
		$conditions->appendChild( $condition );
		$widget->appendChild( $conditions );

		list( $normal_fields, $repeater_groups ) = $this->split_repeater_fields( $field_details );

		if ( ! empty( $normal_fields ) || empty( $repeater_groups ) ) {
			$fields = $dom->createElement( 'fields' );
			$this->append_tree_to_dom( $dom, $fields, $this->build_fields_tree( $normal_fields ) );
			$widget->appendChild( $fields );
		}

		foreach ( $repeater_groups as $parent_key => $child_fields ) {
			$fii = $dom->createElement( 'fields-in-item' );
			$fii->setAttribute( 'key', (string) $parent_key );
			$this->append_tree_to_dom( $dom, $fii, $this->build_fields_tree( $child_fields ) );
			$widget->appendChild( $fii );
		}

		$section->appendChild( $widget );
		$root->appendChild( $section );

		return $dom->saveXML();
	}

	/**
	 * Sync a `<fields>` or `<fields-in-item>` container, preserving removed fields as `noTranslate="true"`.
	 *
	 * @param DOMDocument           $owner_doc      Owner document.
	 * @param DOMElement            $container_elem Existing container DOM element.
	 * @param SimpleXMLElement|null $new_container  Incoming container SimpleXMLElement.
	 */
	private function sync_fields_container( DOMDocument $owner_doc, DOMElement $container_elem, ?SimpleXMLElement $new_container ): void {
		$existing_fields       = array();
		$existing_no_translate = array();
		$existing_xml          = simplexml_import_dom( $container_elem );
		if ( $existing_xml && isset( $existing_xml->field ) ) {
			foreach ( $existing_xml->field as $f_node ) {
				$this->parse_field_node_recursive( $f_node, '', $existing_fields, $existing_no_translate );
			}
		}

		$new_fields       = array();
		$new_no_translate = array();
		if ( $new_container && isset( $new_container->field ) ) {
			foreach ( $new_container->field as $f_node ) {
				$this->parse_field_node_recursive( $f_node, '', $new_fields, $new_no_translate );
			}
		}

		$final_specs = array();

		foreach ( $existing_fields as $path => $info ) {
			if ( isset( $new_fields[ $path ] ) ) {
				$final_specs[ $path ] = $new_fields[ $path ];
			} elseif ( isset( $new_no_translate[ $path ] ) ) {
				$spec                 = is_array( $new_no_translate[ $path ] ) ? $new_no_translate[ $path ] : $info;
				$final_specs[ $path ] = array_merge( $spec, array( 'noTranslate' => true ) );
			} else {
				$spec                 = is_array( $info ) ? $info : array(
					'path'        => $path,
					'type'        => 'title',
					'editor_type' => 'LINE',
				);
				$final_specs[ $path ] = array_merge( $spec, array( 'noTranslate' => true ) );
			}
		}

		foreach ( $existing_no_translate as $path => $info ) {
			if ( isset( $new_fields[ $path ] ) ) {
				$final_specs[ $path ] = $new_fields[ $path ];
			} elseif ( isset( $new_no_translate[ $path ] ) ) {
				$spec                 = is_array( $new_no_translate[ $path ] ) ? $new_no_translate[ $path ] : $info;
				$final_specs[ $path ] = array_merge( $spec, array( 'noTranslate' => true ) );
			}
		}

		foreach ( $new_fields as $path => $info ) {
			if ( ! isset( $existing_fields[ $path ] ) && ! isset( $existing_no_translate[ $path ] ) ) {
				$final_specs[ $path ] = $info;
			}
		}

		foreach ( $new_no_translate as $path => $info ) {
			if ( ! isset( $existing_fields[ $path ] ) && ! isset( $existing_no_translate[ $path ] ) ) {
				$final_specs[ $path ] = array_merge( is_array( $info ) ? $info : array(), array( 'noTranslate' => true ) );
			}
		}

		while ( $container_elem->firstChild ) {
			$container_elem->removeChild( $container_elem->firstChild );
		}

		if ( ! empty( $final_specs ) ) {
			$this->append_tree_to_dom( $owner_doc, $container_elem, $this->build_fields_tree( $final_specs ) );
		}
	}

	/**
	 * Sync node.
	 *
	 * @param DOMElement       $existing_widget Existing widget.
	 * @param SimpleXMLElement $new_widget New widget.
	 * @return void
	 */
	public function sync_node( DOMElement $existing_widget, SimpleXMLElement $new_widget ): void {
		$owner_doc          = $existing_widget->ownerDocument;
		$fields_elem        = null;
		$existing_fii_elems = array();

		for ( $i = 0; $i < $existing_widget->childNodes->length; $i++ ) {
			$child = $existing_widget->childNodes->item( $i );
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}
			if ( 'fields' === $child->nodeName ) {
				$fields_elem = $child;
			} elseif ( 'fields-in-item' === $child->nodeName ) {
				$fii_key = $child->getAttribute( 'key' );

				if ( $fii_key ) {
					$fii_key = $child->getAttribute( 'items_of' );
				}

				$fii_key                        = trim( (string) $fii_key );
				$existing_fii_elems[ $fii_key ] = $child;
			}
		}

		$new_fii_map = array();
		if ( isset( $new_widget->{'fields-in-item'} ) ) {
			foreach ( $new_widget->{'fields-in-item'} as $fii_node ) {
				$fii_key                 = trim( (string) ( $fii_node['key'] ?? $fii_node['items_of'] ?? '' ) );
				$new_fii_map[ $fii_key ] = $fii_node;
			}
		}

		foreach ( $existing_fii_elems as $fii_key => $fii_elem ) {
			$this->sync_fields_container( $owner_doc, $fii_elem, $new_fii_map[ $fii_key ] ?? null );
		}
		foreach ( $new_fii_map as $fii_key => $new_fii_node ) {
			if ( ! isset( $existing_fii_elems[ $fii_key ] ) ) {
				$created_fii = $owner_doc->createElement( 'fields-in-item' );
				if ( '' !== $fii_key ) {
					$created_fii->setAttribute( 'key', $fii_key );
				}
				$existing_widget->appendChild( $created_fii );
				$this->sync_fields_container( $owner_doc, $created_fii, $new_fii_node );
			}
		}

		if ( ! $fields_elem && isset( $new_widget->fields ) ) {
			$fields_elem = $existing_widget->appendChild( $owner_doc->createElement( 'fields' ) );
		}
		if ( $fields_elem ) {
			$this->sync_fields_container( $owner_doc, $fields_elem, isset( $new_widget->fields ) ? $new_widget->fields : null );
		}

		if ( isset( $new_widget->conditions ) ) {
			for ( $i = 0; $i < $existing_widget->childNodes->length; $i++ ) {
				$child = $existing_widget->childNodes->item( $i );
				if ( XML_ELEMENT_NODE === $child->nodeType && 'conditions' === $child->nodeName ) {
					$existing_widget->removeChild( $child );
					break;
				}
			}
			$cond_dom      = dom_import_simplexml( $new_widget->conditions );
			$first_element = null;
			for ( $i = 0; $i < $existing_widget->childNodes->length; $i++ ) {
				$child = $existing_widget->childNodes->item( $i );
				if ( XML_ELEMENT_NODE === $child->nodeType ) {
					$first_element = $child;
					break;
				}
			}
			$imported = $owner_doc->importNode( $cond_dom, true );
			$first_element ? $existing_widget->insertBefore( $imported, $first_element ) : $existing_widget->appendChild( $imported );
		}
	}

	/**
	 * Append rule.
	 *
	 * @param SimpleXMLElement $xml XML string.
	 * @param string           $name Name.
	 * @param array            $field_details Field details.
	 * @param array            $conditions Conditions.
	 * @return void
	 */
	public function append_rule( SimpleXMLElement $xml, string $name, array $field_details, array $conditions = array() ): void {
		if ( ! isset( $xml->{$this->section_name} ) ) {
			$xml->addChild( $this->section_name );
		}
		$found_widget = null;
		foreach ( $xml->{$this->section_name}->widget as $wdg ) {
			if ( (string) $wdg['name'] === $name ) {
				$found_widget = $wdg;
				break;
			}
		}
		if ( ! $found_widget ) {
			$found_widget = $xml->{$this->section_name}->addChild( 'widget' );
			$found_widget->addAttribute( 'name', $name );
		}

		if ( ! isset( $found_widget->conditions ) ) {
			$widget_dom        = dom_import_simplexml( $found_widget );
			$owner_doc         = $widget_dom->ownerDocument;
			$conds_elem        = $owner_doc->createElement( 'conditions' );
			$target_conditions = ! empty( $conditions ) ? $conditions : array( 'widgetType' => $name );
			foreach ( $target_conditions as $cond_key => $cond_val ) {
				$cond_elem = $owner_doc->createElement( 'condition' );
				$cond_elem->setAttribute( 'key', (string) $cond_key );
				$cond_elem->appendChild( $owner_doc->createTextNode( (string) $cond_val ) );
				$conds_elem->appendChild( $cond_elem );
			}
			$widget_dom->firstChild ? $widget_dom->insertBefore( $conds_elem, $widget_dom->firstChild ) : $widget_dom->appendChild( $conds_elem );
		}

		list( $normal_fields, $repeater_groups ) = $this->split_repeater_fields( $field_details );

		if ( ! empty( $normal_fields ) ) {
			if ( ! isset( $found_widget->fields ) ) {
				$found_widget->addChild( 'fields' );
			}
			$this->append_tree_to_simplexml( $found_widget->fields, $this->build_fields_tree( $normal_fields ) );
		}

		foreach ( $repeater_groups as $parent_key => $child_fields ) {
			$fii_node = null;
			if ( isset( $found_widget->{'fields-in-item'} ) ) {
				foreach ( $found_widget->{'fields-in-item'} as $candidate ) {
					if ( (string) ( $candidate['key'] ?? '' ) === (string) $parent_key ) {
						$fii_node = $candidate;
						break;
					}
				}
			}
			if ( ! $fii_node ) {
				$fii_node = $found_widget->addChild( 'fields-in-item' );
				$fii_node->addAttribute( 'key', (string) $parent_key );
			}
			$this->append_tree_to_simplexml( $fii_node, $this->build_fields_tree( $child_fields ) );
		}
	}

	/**
	 * Recursively parse <field> XML nodes into path-mapped rule arrays.
	 *
	 * @param SimpleXMLElement $field_node Field node.
	 * @param string           $prefix Prefix.
	 * @param array            $fields_out Fields out.
	 * @param array            $no_translate_out No translate out.
	 */
	public function parse_field_node_recursive( SimpleXMLElement $field_node, string $prefix, array &$fields_out, array &$no_translate_out ): void {
		$key = '';
		if ( isset( $field_node['key'] ) ) {
			$key = trim( (string) $field_node['key'] );
		}
		if ( empty( $key ) ) {
			$key = trim( (string) $field_node );
		}

		$key_of       = isset( $field_node['key_of'] ) ? trim( (string) $field_node['key_of'] ) : '';
		$node_segment = ( '' !== $key_of && '' !== $key ) ? ( $key_of . '>' . $key ) : $key;
		$current_path = ( '' !== $prefix && '' !== $node_segment ) ? ( $prefix . '>' . $node_segment ) : $node_segment;

		if ( isset( $field_node->field ) && count( $field_node->field ) > 0 ) {
			foreach ( $field_node->field as $child_field ) {
				$this->parse_field_node_recursive( $child_field, $current_path, $fields_out, $no_translate_out );
			}
		} else {
			if ( empty( $current_path ) ) {
				return;
			}

			$field_data = array(
				'path'        => $current_path,
				'type'        => (string) ( $field_node['type'] ?? 'title' ),
				'editor_type' => (string) ( $field_node['editor_type'] ?? 'LINE' ),
			);

			$is_link_type    = isset( $field_node['type'] ) && 'link' === strtolower( (string) $field_node['type'] );
			$is_no_translate = $is_link_type || ( isset( $field_node['noTranslate'] ) && in_array( strtolower( (string) $field_node['noTranslate'] ), array( 'true', '1', 'yes' ), true ) );
			if ( $is_no_translate ) {
				unset( $fields_out[ $current_path ] );
				$no_translate_out[ $current_path ] = $field_data;
				return;
			}

			$fields_out[ $current_path ] = $field_data;
		}
	}

	/**
	 * Parse rules.
	 *
	 * @param SimpleXMLElement $xml XML string.
	 * @param array            $rules List of rules.
	 * @param string           $source Source string.
	 * @return void
	 */
	public function parse_rules( SimpleXMLElement $xml, array &$rules, string $source = 'core' ): void {
		if ( ! isset( $xml->{$this->section_name}->widget ) ) {
			return;
		}

		foreach ( $xml->{$this->section_name}->widget as $widget ) {
			$name = (string) $widget['name'];
			if ( ! isset( $rules['elementor'][ $name ] ) ) {
				$rules['elementor'][ $name ] = array(
					'name'           => $name,
					'source'         => $source,
					'conditions'     => array(),
					'fields'         => array(),
					'fields-in-item' => array(),
					'no_translate'   => array(),
				);
			} else {
				if ( 'custom' === $source ) {
					$rules['elementor'][ $name ]['source'] = 'custom';
				}
				if ( ! isset( $rules['elementor'][ $name ]['fields-in-item'] ) ) {
					$rules['elementor'][ $name ]['fields-in-item'] = array();
				}
				if ( ! isset( $rules['elementor'][ $name ]['no_translate'] ) ) {
					$rules['elementor'][ $name ]['no_translate'] = array();
				}
			}

			if ( isset( $widget->conditions->condition ) ) {
				foreach ( $widget->conditions->condition as $cond ) {
					$rules['elementor'][ $name ]['conditions'][ (string) $cond['key'] ] = (string) $cond;
				}
			}

			if ( isset( $widget->fields->field ) ) {
				foreach ( $widget->fields->field as $fld ) {
					$this->parse_field_node_recursive( $fld, '', $rules['elementor'][ $name ]['fields'], $rules['elementor'][ $name ]['no_translate'] );
				}
			}

			if ( isset( $widget->{'fields-in-item'} ) ) {
				foreach ( $widget->{'fields-in-item'} as $fii_node ) {
					$fii_key = trim( (string) ( $fii_node['key'] ?? $fii_node['items_of'] ?? '' ) );
					if ( ! isset( $fii_node->field ) ) {
						continue;
					}
					$fii_fields       = array();
					$fii_no_translate = array();
					foreach ( $fii_node->field as $fld ) {
						$this->parse_field_node_recursive( $fld, '', $fii_fields, $fii_no_translate );
					}
					foreach ( $fii_fields as $child_path => $f_data ) {
						$full_path = '' !== $fii_key ? ( $fii_key . '>' . $child_path ) : $child_path;
						$rules['elementor'][ $name ]['fields'][ $full_path ] = array_merge( $f_data, array( 'path' => $full_path ) );
						unset( $rules['elementor'][ $name ]['no_translate'][ $full_path ] );
						if ( '' !== $fii_key ) {
							$rules['elementor'][ $name ]['fields-in-item'][ $fii_key ][ $child_path ] = $f_data;
						}
					}
					foreach ( $fii_no_translate as $child_path => $nt_data ) {
						$full_path = '' !== $fii_key ? ( $fii_key . '>' . $child_path ) : $child_path;
						unset( $rules['elementor'][ $name ]['fields'][ $full_path ] );
						$rules['elementor'][ $name ]['no_translate'][ $full_path ] = array_merge( $nt_data, array( 'path' => $full_path ) );
						unset( $rules['elementor'][ $name ]['fields-in-item'][ $fii_key ][ $child_path ] );
						if ( empty( $rules['elementor'][ $name ]['fields-in-item'][ $fii_key ] ) ) {
							unset( $rules['elementor'][ $name ]['fields-in-item'][ $fii_key ] );
						}
					}
				}
			}
		}
	}
}
