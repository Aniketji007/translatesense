<?php
/**
 * Shared base for the builders that extract translatable strings.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Content\Parser\Builders;

use TranslateSense\Includes\Database\Hashing_Db;
use TranslateSense\Includes\Content\Parser\Dom_Filter;
use TranslateSense\Includes\Helper\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abstract Base Builder class for content parsing and string extraction.
 */
abstract class Base_Builder {

	/**
	 * Get the builder slug identifier (e.g. 'gutenberg', 'elementor', 'classic').
	 *
	 * @return string
	 */
	abstract public function get_builder_slug(): string;

	/**
	 * Parse content and extract translatable strings.
	 *
	 * @param mixed  $content Raw content (string, array of blocks, JSON, etc.).
	 * @param int    $post_id Post ID if applicable.
	 * @param string $lang Source language code.
	 * @param array  $rules Optional specific builder XML rules.
	 * @return array Array of extracted string items with hash, name, key, source, and value
	 */
	abstract public function parse( $content, int $post_id = 0, string $lang = '', array $rules = array() ): array;

	/**
	 * Helper method to record an extracted string in the database and append it to the result set.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $lang Language code.
	 * @param string $name Context / component name (e.g. block name, widget type, module name).
	 * @param string $key Key / attribute path (e.g. 'title', 'settings>text', 'innerHTML').
	 * @param string $value String value to record.
	 * @param array  $extracted Extracted strings reference array.
	 * @param string $builder Optional builder slug override.
	 * @return array Formatted item, or empty array if skipped
	 */
	protected function record_extracted_string( int $post_id, string $lang, string $name, string $key, string $value, array &$extracted, string $builder = '' ): array {
		$filtered_value = $this->filter_dom_content( $value );

		if ( false === $filtered_value || ! Dom_Filter::has_text_content( (string) $filtered_value ) ) {
			return array();
		}

		// Skip email addresses, URLs, and file path references.
		if ( $this->is_email_or_url( (string) $filtered_value ) || $this->is_email_or_url( $value ) ) {
			return array();
		}

		$builder_slug = ! empty( $builder ) ? $builder : $this->get_builder_slug();
		$hash         = Hashing_Db::generate_hash( $name, $filtered_value );

		if ( $post_id > 0 && ! empty( $lang ) ) {
			Hashing_Db::record_package( $post_id, $lang, $hash, $builder_slug, $name, $key, $value, $filtered_value );
		}

		$item = array(
			'hash'    => $hash,
			'name'    => $name,
			'key'     => $key,
			'source'  => $value,
			'value'   => $filtered_value,
			'builder' => $builder_slug,
		);

		$extracted[] = $item;
		return $item;
	}

	/**
	 * Check if a string is an email address, URL, or URL-related value.
	 *
	 * @param string $str String.
	 * @return bool
	 */
	public function is_email_or_url( string $str ): bool {
		return Utils::is_email_or_url( $str );
	}

	/**
	 * Filter HTML content using DOMDocument to unwrap single-child non-text wrapper nodes.
	 *
	 * @param string $value Value.
	 * @return string|false
	 */
	protected function filter_dom_content( string $value ) {
		return Dom_Filter::filter_dom_content( $value );
	}
}
