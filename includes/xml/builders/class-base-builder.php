<?php
/**
 * Shared base for the XML configuration builders.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\XML\Builders;

use TranslateSense\Includes\Helper\Utils;
use SimpleXMLElement;
use DOMDocument;
use DOMElement;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared base for the XML configuration builders.
 */
abstract class Base_Builder {

	/**
	 * Builder slug identifier.
	 *
	 * @var string
	 */
	protected $builder_slug = '';

	/**
	 * Section tag name in WPML XML.
	 *
	 * @var string
	 */
	protected $section_name = '';

	/**
	 * Get section tag name.
	 *
	 * @return string
	 */
	public function get_section_name(): string {
		return $this->section_name;
	}

	/**
	 * Extract builder section from full XML document.
	 *
	 * @param string $xml_string XML string.
	 * @return string
	 */
	public function extract_section( string $xml_string ): string {
		if ( empty( trim( $xml_string ) ) || false !== stripos( $xml_string, '<!DOCTYPE' ) ) {
			return '';
		}

		return (string) Utils::with_libxml_internal_errors(
			function () use ( $xml_string ) {
				$xml = simplexml_load_string( $xml_string, 'SimpleXMLElement', LIBXML_NONET );
				if ( ! $xml || ! isset( $xml->{$this->section_name} ) ) {
					return '';
				}

				$wrapper = new SimpleXMLElement( '<?xml version="1.0" encoding="UTF-8"?><wpml-config></wpml-config>' );
				self::simplexml_append_child( $wrapper, $xml->{$this->section_name} );

				return self::format_simplexml_to_string( $wrapper );
			}
		);
	}

	/**
	 * Get default XML skeleton for this builder.
	 *
	 * @return string
	 */
	abstract public function get_default_skeleton(): string;

	/**
	 * Extract exact widget/block snippet from an XML document.
	 *
	 * @param SimpleXMLElement $xml XML string.
	 * @param string           $name Name.
	 * @return string|null
	 */
	abstract public function extract_widget_snippet( SimpleXMLElement $xml, string $name );

	/**
	 * Build a standalone XML snippet from fields array.
	 *
	 * @param string $name Name.
	 * @param array  $field_details Field details.
	 * @return string
	 */
	abstract public function generate_snippet( string $name, array $field_details ): string;

	/**
	 * Sync an existing DOM element with a new SimpleXMLElement definition.
	 * Preserves removed keys/fields by setting noTranslate="true".
	 *
	 * @param DOMElement       $existing_elem Existing element.
	 * @param SimpleXMLElement $new_elem New element.
	 * @return void
	 */
	abstract public function sync_node( DOMElement $existing_elem, SimpleXMLElement $new_elem ): void;

	/**
	 * Append or update a rule in the builder XML.
	 *
	 * @param SimpleXMLElement $xml XML string.
	 * @param string           $name Name.
	 * @param array            $field_details Field details.
	 * @return void
	 */
	abstract public function append_rule( SimpleXMLElement $xml, string $name, array $field_details ): void;

	/**
	 * Parse rules from SimpleXMLElement into the rules array.
	 *
	 * @param SimpleXMLElement $xml XML string.
	 * @param array            $rules List of rules.
	 * @param string           $source Source string.
	 * @return void
	 */
	abstract public function parse_rules( SimpleXMLElement $xml, array &$rules, string $source = 'core' ): void;

	/**
	 * Helper: Wrap SimpleXMLElement node in <wpml-config><section-name>...</section-name></wpml-config>.
	 *
	 * @param SimpleXMLElement $node DOM node.
	 * @param string           $section_name Section name.
	 * @return string
	 */
	public static function wrap_node_in_config( SimpleXMLElement $node, string $section_name ): string {
		$wrapper = new SimpleXMLElement( '<?xml version="1.0" encoding="UTF-8"?><wpml-config><' . $section_name . '></' . $section_name . '></wpml-config>' );
		self::simplexml_append_child( $wrapper->{$section_name}, $node );

		return self::format_simplexml_to_string( $wrapper );
	}

	/**
	 * Helper: Format SimpleXMLElement into pretty printed XML string.
	 *
	 * @param SimpleXMLElement $xml XML string.
	 * @return string
	 */
	public static function format_simplexml_to_string( SimpleXMLElement $xml ): string {
		return (string) Utils::with_libxml_internal_errors(
			static function () use ( $xml ) {
				$dom                     = new DOMDocument( '1.0' );
				$dom->preserveWhiteSpace = false;
				$dom->formatOutput       = true;
				$dom->loadXML( (string) $xml->asXML(), LIBXML_NONET );
				return (string) $dom->saveXML();
			}
		);
	}

	/**
	 * Helper: Append SimpleXMLElement child recursively.
	 *
	 * @param SimpleXMLElement $to To.
	 * @param SimpleXMLElement $from From.
	 * @return void
	 */
	public static function simplexml_append_child( SimpleXMLElement $to, SimpleXMLElement $from ): void {
		$to_dom   = dom_import_simplexml( $to );
		$from_dom = dom_import_simplexml( $from );
		$to_dom->appendChild( $to_dom->ownerDocument->importNode( $from_dom, true ) );
	}
}
