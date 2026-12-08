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
	 * @param SimpleXMLElement $xml  XML document.
	 * @param string           $name Widget name.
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
	 * Append a single `<field>` DOM element in WPML Elementor format (`<field type="..." editor_type="...">key</field>`).
	 *
	 * @param DOMDocument $dom         Owner document.
	 * @param DOMElement  $parent_elem Parent container (`<fields>` or `<fields-in-item>`).
	 * @param string      $path        Field path or key.
	 * @param array       $info        Field metadata (`type`, `editor_type`, optional `key_of`, `noTranslate`).
	 */
	private function append_field_element_dom( DOMDocument $dom, DOMElement $parent_elem, string $path, array $info ): void {
		$path = trim( $path );
		if ( '' === $path ) {
			return;
		}

		$f_node = $dom->createElement( 'field' );
		$f_node->setAttribute( 'type', ! empty( $info['type'] ) ? (string) $info['type'] : 'title' );

		$key_of     = ! empty( $info['key_of'] ) ? trim( (string) $info['key_of'] ) : '';
		$field_text = $path;
		if ( '' !== $key_of ) {
			$f_node->setAttribute( 'key_of', $key_of );
			$prefix = $key_of . '>';
			if ( 0 === strpos( $field_text, $prefix ) ) {
				$field_text = substr( $field_text, strlen( $prefix ) );
			}
		}

		$f_node->setAttribute( 'editor_type', ! empty( $info['editor_type'] ) ? (string) $info['editor_type'] : 'LINE' );

		if ( ! empty( $info['noTranslate'] ) ) {
			$f_node->setAttribute( 'noTranslate', 'true' );
		}

		$f_node->appendChild( $dom->createTextNode( $field_text ) );
		$parent_elem->appendChild( $f_node );
	}

	/**
	 * Parse `<field>` children of a SimpleXML container into active and no-translate maps.
	 *
	 * @param SimpleXMLElement|null $container        Container node (`<fields>` or `<fields-in-item>`).
	 * @param string                $prefix           Optional repeater prefix (e.g. `items_of`).
	 * @param array                 $fields_out       Parsed translatable fields.
	 * @param array                 $no_translate_out Parsed non-translatable fields.
	 */
	private function collect_container_fields( ?SimpleXMLElement $container, string $prefix, array &$fields_out, array &$no_translate_out ): void {
		if ( ! $container || ! isset( $container->field ) ) {
			return;
		}
		foreach ( $container->field as $f_node ) {
			$this->parse_field_node_recursive( $f_node, $prefix, $fields_out, $no_translate_out );
		}
	}

	/**
	 * Sync a `<fields>` or `<fields-in-item>` DOM container against an incoming SimpleXML container layer.
	 *
	 * @param DOMDocument           $owner_doc      Owner document.
	 * @param DOMElement            $container_elem Existing `<fields>` or `<fields-in-item>` DOM element.
	 * @param SimpleXMLElement|null $new_container  Incoming SimpleXML container node (or null when omitted/emptied).
	 */
	private function sync_fields_container( DOMDocument $owner_doc, DOMElement $container_elem, ?SimpleXMLElement $new_container ): void {
		$existing_fields       = array();
		$existing_no_translate = array();
		$existing_xml          = simplexml_import_dom( $container_elem );
		$this->collect_container_fields( $existing_xml ?: null, '', $existing_fields, $existing_no_translate );

		$new_fields       = array();
		$new_no_translate = array();
		$this->collect_container_fields( $new_container, '', $new_fields, $new_no_translate );

		$mark_no_translate = static function ( string $path, $primary, $fallback = null ): array {
			$base = is_array( $primary ) ? $primary : ( is_array( $fallback ) ? $fallback : array(
				'path'        => $path,
				'type'        => 'title',
				'editor_type' => 'LINE',
			) );
			return array_merge( $base, array( 'noTranslate' => true ) );
		};

		$final_specs = array();

		// 1. Existing active fields: keep/update, mark explicit or first-time removals noTranslate="true".
		foreach ( $existing_fields as $path => $info ) {
			if ( isset( $new_fields[ $path ] ) ) {
				$final_specs[ $path ] = $new_fields[ $path ];
				continue;
			}
			if ( isset( $new_no_translate[ $path ] ) ) {
				$final_specs[ $path ] = $mark_no_translate( (string) $path, $new_no_translate[ $path ], $info );
				continue;
			}
			// Skip legacy bare keys (e.g. `url`) superseded by an incoming `key_of>url` entry.
			if ( false === strpos( (string) $path, '>' ) ) {
				$suffix = '>' . $path;
				foreach ( array_merge( $new_fields, $new_no_translate ) as $new_path => $new_spec ) {
					if ( is_array( $new_spec ) && ! empty( $new_spec['key_of'] ) && substr( (string) $new_path, -strlen( $suffix ) ) === $suffix ) {
						continue 2;
					}
				}
			}
			$final_specs[ $path ] = $mark_no_translate( (string) $path, $info );
		}

		// 2. Existing noTranslate fields: restore if active, keep if still noTranslate, drop otherwise.
		foreach ( $existing_no_translate as $path => $info ) {
			if ( isset( $new_fields[ $path ] ) ) {
				$final_specs[ $path ] = $new_fields[ $path ];
			} elseif ( isset( $new_no_translate[ $path ] ) ) {
				$final_specs[ $path ] = $mark_no_translate( (string) $path, $new_no_translate[ $path ], $info );
			}
		}

		// 3. New active and noTranslate fields added in $new_container.
		foreach ( $new_fields as $path => $info ) {
			if ( ! isset( $existing_fields[ $path ] ) && ! isset( $existing_no_translate[ $path ] ) ) {
				$final_specs[ $path ] = $info;
			}
		}
		foreach ( $new_no_translate as $path => $info ) {
			if ( ! isset( $existing_fields[ $path ] ) && ! isset( $existing_no_translate[ $path ] ) ) {
				$final_specs[ $path ] = $mark_no_translate( (string) $path, $info );
			}
		}

		while ( $container_elem->firstChild ) {
			$container_elem->removeChild( $container_elem->firstChild );
		}
		foreach ( $final_specs as $path => $spec ) {
			$this->append_field_element_dom( $owner_doc, $container_elem, (string) $path, is_array( $spec ) ? $spec : array() );
		}
	}

	/**
	 * Generate standalone XML snippet for a widget.
	 *
	 * @param string $name          Widget name.
	 * @param array  $field_details Path-keyed field specs.
	 * @return string
	 */
	public function generate_snippet( string $name, array $field_details ): string {
		$dom               = new DOMDocument( '1.0', 'UTF-8' );
		$dom->formatOutput = true;
		$root              = $dom->createElement( 'wpml-config' );
		$section           = $dom->createElement( $this->section_name );
		$widget            = $dom->createElement( 'widget' );
		$fields            = $dom->createElement( 'fields' );

		$widget->setAttribute( 'name', $name );
		foreach ( $field_details as $path => $info ) {
			$this->append_field_element_dom( $dom, $fields, (string) $path, is_array( $info ) ? $info : array() );
		}

		$widget->appendChild( $fields );
		$section->appendChild( $widget );
		$root->appendChild( $section );
		$dom->appendChild( $root );

		return $dom->saveXML();
	}

	/**
	 * Sync an existing widget DOM element with an incoming SimpleXMLElement layer.
	 *
	 * @param DOMElement       $existing_widget Existing widget element.
	 * @param SimpleXMLElement $new_widget      Incoming widget element.
	 * @return void
	 */
	public function sync_node( DOMElement $existing_widget, SimpleXMLElement $new_widget ): void {
		$owner_doc          = $existing_widget->ownerDocument;
		$fields_elem        = null;
		$conditions_elem    = null;
		$existing_fii_elems = array();

		for ( $i = 0; $i < $existing_widget->childNodes->length; $i++ ) {
			$child = $existing_widget->childNodes->item( $i );
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}
			if ( 'fields' === $child->nodeName ) {
				$fields_elem = $child;
			} elseif ( 'conditions' === $child->nodeName ) {
				$conditions_elem = $child;
			} elseif ( 'fields-in-item' === $child->nodeName ) {
				$existing_fii_elems[ trim( (string) $child->getAttribute( 'items_of' ) ) ] = $child;
			}
		}

		// Sync `<fields-in-item items_of="...">` containers.
		$new_fii_map = array();
		if ( isset( $new_widget->{'fields-in-item'} ) ) {
			foreach ( $new_widget->{'fields-in-item'} as $fii_node ) {
				$new_fii_map[ trim( (string) $fii_node['items_of'] ) ] = $fii_node;
			}
		}
		foreach ( $existing_fii_elems as $items_of => $fii_elem ) {
			$this->sync_fields_container( $owner_doc, $fii_elem, $new_fii_map[ $items_of ] ?? null );
		}
		foreach ( $new_fii_map as $items_of => $new_fii_node ) {
			if ( isset( $existing_fii_elems[ $items_of ] ) ) {
				continue;
			}
			$created_fii = $owner_doc->createElement( 'fields-in-item' );
			if ( '' !== $items_of ) {
				$created_fii->setAttribute( 'items_of', $items_of );
			}
			$fields_elem ? $existing_widget->insertBefore( $created_fii, $fields_elem ) : $existing_widget->appendChild( $created_fii );
			$this->sync_fields_container( $owner_doc, $created_fii, $new_fii_node );
		}

		// Sync `<fields>` container.
		if ( ! $fields_elem && isset( $new_widget->fields ) ) {
			$fields_elem = $existing_widget->appendChild( $owner_doc->createElement( 'fields' ) );
		}
		if ( $fields_elem ) {
			$this->sync_fields_container( $owner_doc, $fields_elem, isset( $new_widget->fields ) ? $new_widget->fields : null );
		}

		// Replace `<conditions>` at top of `<widget>` if present in incoming layer.
		if ( isset( $new_widget->conditions ) ) {
			if ( $conditions_elem ) {
				$existing_widget->removeChild( $conditions_elem );
			}
			$imported      = $owner_doc->importNode( dom_import_simplexml( $new_widget->conditions ), true );
			$first_element = null;
			for ( $i = 0; $i < $existing_widget->childNodes->length; $i++ ) {
				$child = $existing_widget->childNodes->item( $i );
				if ( XML_ELEMENT_NODE === $child->nodeType ) {
					$first_element = $child;
					break;
				}
			}
			$first_element ? $existing_widget->insertBefore( $imported, $first_element ) : $existing_widget->appendChild( $imported );
		}
	}

	/**
	 * Append missing rule fields into the builder XML document.
	 *
	 * @param SimpleXMLElement $xml           Target XML root.
	 * @param string           $name          Widget name.
	 * @param array            $field_details Path-keyed field specs.
	 * @param array            $conditions    Unused conditions parameter kept for signature compatibility.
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
		if ( ! isset( $found_widget->fields ) ) {
			$found_widget->addChild( 'fields' );
		}

		$existing_fields       = array();
		$existing_no_translate = array();
		$this->collect_container_fields( $found_widget->fields, '', $existing_fields, $existing_no_translate );

		$fields_dom = dom_import_simplexml( $found_widget->fields );
		foreach ( $field_details as $path => $info ) {
			$path_str   = trim( (string) $path );
			$normalized = str_replace( '.', '>', $path_str );
			if ( '' === $path_str
				|| isset( $existing_fields[ $path_str ] ) || isset( $existing_no_translate[ $path_str ] )
				|| isset( $existing_fields[ $normalized ] ) || isset( $existing_no_translate[ $normalized ] ) ) {
				continue;
			}
			$spec = is_array( $info ) ? $info : array();
			$this->append_field_element_dom( $fields_dom->ownerDocument, $fields_dom, $path_str, $spec );
			$existing_fields[ $path_str ] = $spec;
		}
	}

	/**
	 * Recursively parse `<field>` XML nodes into path-mapped rule arrays.
	 *
	 * @param SimpleXMLElement $field_node       Field node.
	 * @param string           $prefix           Parent path prefix.
	 * @param array            $fields_out       Translatable fields output.
	 * @param array            $no_translate_out Non-translatable fields output.
	 */
	public function parse_field_node_recursive( SimpleXMLElement $field_node, string $prefix, array &$fields_out, array &$no_translate_out ): void {
		$key = isset( $field_node['key'] ) ? trim( (string) $field_node['key'] ) : '';
		if ( '' === $key ) {
			$key = trim( (string) $field_node );
		}

		$key_of       = isset( $field_node['key_of'] ) ? trim( (string) $field_node['key_of'] ) : '';
		$node_segment = ( '' !== $key_of && '' !== $key ) ? ( $key_of . '>' . $key ) : $key;
		$current_path = ( '' !== $prefix && '' !== $node_segment )
			? ( $prefix . '>' . $node_segment )
			: $node_segment;

		if ( isset( $field_node->field ) && count( $field_node->field ) > 0 ) {
			foreach ( $field_node->field as $child_field ) {
				$this->parse_field_node_recursive( $child_field, $current_path, $fields_out, $no_translate_out );
			}
			return;
		}

		if ( '' === $current_path ) {
			return;
		}

		$field_data = array(
			'path'        => $current_path,
			'type'        => (string) ( $field_node['type'] ?? 'title' ),
			'editor_type' => (string) ( $field_node['editor_type'] ?? 'LINE' ),
		);
		if ( '' !== $key_of ) {
			$field_data['key_of'] = $key_of;
		}

		$is_link_type    = isset( $field_node['type'] ) && 'link' === strtolower( (string) $field_node['type'] );
		$is_no_translate = $is_link_type || ( isset( $field_node['noTranslate'] ) && in_array( strtolower( (string) $field_node['noTranslate'] ), array( 'true', '1', 'yes' ), true ) );
		if ( $is_no_translate ) {
			unset( $fields_out[ $current_path ] );
			$no_translate_out[ $current_path ] = $field_data;
			return;
		}

		$fields_out[ $current_path ] = $field_data;
	}

	/**
	 * Parse Elementor widget rules from a SimpleXML document into `$rules`.
	 *
	 * @param SimpleXMLElement $xml    XML document.
	 * @param array            $rules  Accumulated rules array, passed by reference.
	 * @param string           $source Layer source (`core`, `plugin`, or `custom`).
	 */
	public function parse_rules( SimpleXMLElement $xml, array &$rules, string $source = 'core' ): void {
		if ( ! isset( $xml->{$this->section_name}->widget ) ) {
			return;
		}

		foreach ( $xml->{$this->section_name}->widget as $widget ) {
			$name = (string) $widget['name'];
			if ( ! isset( $rules['elementor'][ $name ] ) ) {
				$rules['elementor'][ $name ] = array(
					'name'         => $name,
					'source'       => $source,
					'conditions'   => array(),
					'fields'       => array(),
					'no_translate' => array(),
				);
			} else {
				if ( 'custom' === $source ) {
					$rules['elementor'][ $name ]['source'] = 'custom';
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

			$containers = array();
			if ( isset( $widget->{'fields-in-item'} ) ) {
				foreach ( $widget->{'fields-in-item'} as $fii_node ) {
					$containers[] = array( trim( (string) $fii_node['items_of'] ), $fii_node );
				}
			}
			if ( isset( $widget->fields ) ) {
				$containers[] = array( '', $widget->fields );
			}

			foreach ( $containers as list( $prefix, $container_node ) ) {
				$layer_fields       = array();
				$layer_no_translate = array();
				$this->collect_container_fields( $container_node, $prefix, $layer_fields, $layer_no_translate );
				foreach ( $layer_fields as $f_path => $f_data ) {
					$rules['elementor'][ $name ]['fields'][ $f_path ] = $f_data;
					unset( $rules['elementor'][ $name ]['no_translate'][ $f_path ] );
				}
				foreach ( $layer_no_translate as $nt_path => $nt_data ) {
					unset( $rules['elementor'][ $name ]['fields'][ $nt_path ] );
					$rules['elementor'][ $name ]['no_translate'][ $nt_path ] = $nt_data;
				}
			}
		}
	}
}
