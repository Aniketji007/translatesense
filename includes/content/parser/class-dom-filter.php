<?php
/**
 * Filters DOM nodes to find translatable text.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Content\Parser;

use DOMDocument;
use DOMNode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filters and extracts translatable text/DOM content from HTML nodes.
 *
 * Uses in-memory caching and restores original self-closing syntax for
 * HTML void elements after DOM serialization.
 */
class Dom_Filter {

	/**
	 * In-memory cache.
	 *
	 * @var array<string, mixed>
	 */
	private static $cache = array();

	/**
	 * Cache of attribute placeholders.
	 *
	 * @var array<string, string>
	 */
	private static $attr_placeholders_cache = array();

	/**
	 * HTML void elements.
	 *
	 * @var string
	 */
	private const VOID_ELEMENTS_PATTERN = 'area|base|br|col|embed|hr|img|input|link|meta|param|source|track|wbr';

	/**
	 * Check whether a string contains meaningful text.
	 *
	 * @param string $text Input text.
	 * @return bool
	 */
	public static function has_text_content( string $text ): bool {

		$text = self::decode_html_string( $text );

		if ( '' === trim( $text ) ) {
			return false;
		}

		$decoded = html_entity_decode(
			wp_strip_all_tags( $text ),
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);

		$clean = preg_replace(
			'/[\s\x{00a0}\x{200b}\x{200e}\x{200f}]+/u',
			'',
			$decoded
		);

		return '' !== (string) $clean;
	}

	/**
	 * Decode Unicode escape sequences (\uXXXX) into UTF-8 characters.
	 *
	 * Handles both standard \uXXXX and UTF-16 surrogate pairs (\uD800..\uDBFF\uDC00..\uDFFF).
	 *
	 * @param string $text Input text containing possible unicode escape sequences.
	 * @return string Decoded UTF-8 text.
	 */
	public static function decode_unicode_escapes( string $text ): string {
		if ( '' === $text || false === strpos( $text, '\u' ) ) {
			return $text;
		}

		// Handle UTF-16 surrogate pairs (e.g. \uD83D\uDE00 -> emoji).
		$surrogate_pattern = '/\\\\u([dD][89abAB][0-9a-fA-F]{2})\\\\u([dD][c-fC-F][0-9a-fA-F]{2})/i';
		$text              = preg_replace_callback(
			$surrogate_pattern,
			static function ( $m ) {
				$high = hexdec( $m[1] );
				$low  = hexdec( $m[2] );
				$code = 0x10000 + ( ( $high - 0xD800 ) << 10 ) + ( $low - 0xDC00 );
				return mb_chr( $code, 'UTF-8' );
			},
			$text
		);

		// Handle standard BMP \uXXXX.
		$text = preg_replace_callback(
			'/\\\\u([0-9a-fA-F]{4})/i',
			static function ( $m ) {
				return mb_chr( (int) hexdec( $m[1] ), 'UTF-8' );
			},
			$text
		);

		return $text;
	}

	/**
	 * Decode HTML entities and clean selected invisible characters.
	 *
	 * @param string $text Input string.
	 * @return string
	 */
	public static function decode_html_string( string $text ): string {

		if ( ! isset( $text ) || empty( $text ) ) {
			return $text;
		}

		$decoded = self::decode_unicode_escapes( $text );

		$decoded = html_entity_decode(
			$decoded,
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);

		return preg_replace(
			'/[\x{00a0}\x{200b}\x{200e}\x{200f}]+/u',
			' ',
			$decoded
		);
	}

	/**
	 * Mark originally self-closing HTML void elements before DOM parsing.
	 *
	 * A temporary attribute identifies the corresponding element after
	 * serialization, avoiding reliance on the original byte positions.
	 *
	 * @param string $html Original HTML.
	 * @return array{html: string, attribute: string, suffixes: array<int, string>}
	 */
	private static function mark_self_closing_tags( string $html ): array {
		$attribute = 'data-ts-sc-' . substr( md5( $html ), 0, 12 );
		$suffixes  = array();
		$index     = 0;

		$pattern = '~<(' . self::VOID_ELEMENTS_PATTERN . ')\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*>~i';

		$marked_html = preg_replace_callback(
			$pattern,
			static function ( $matches ) use ( &$suffixes, &$index, $attribute ) {
				$tag = $matches[0];

				// Only mark elements that originally had a closing slash.
				if ( ! preg_match( '~(\s*)/(\s*)>$~', $tag, $slash_match ) ) {
					return $tag;
				}

				// Preserve whitespace on both sides of the slash.
				$suffix = $slash_match[1] . '/' . $slash_match[2];

				// Remove the original slash and trailing whitespace.
				$remove_length = strlen( $slash_match[0] );
				$tag_prefix    = substr( $tag, 0, -$remove_length );

				// Use a unique per-element marker.
				$id              = $index++;
				$suffixes[ $id ] = $suffix;

				return $tag_prefix
					. ' '
					. $attribute
					. '-'
					. $id
					. '="'
					. $id
					. '">';
			},
			$html
		);

		return array(
			'html'      => null === $marked_html ? $html : $marked_html,
			'attribute' => $attribute,
			'suffixes'  => $suffixes,
		);
	}

	/**
	 * Restore original self-closing syntax and remove temporary markers.
	 *
	 * @param string             $html      DOM-generated HTML.
	 * @param string             $attribute Temporary marker prefix.
	 * @param array<int, string> $suffixes  Original slash syntax by marker ID.
	 * @return string
	 */
	private static function restore_self_closing_tags(
		string $html,
		string $attribute,
		array $suffixes
	): string {
		if ( empty( $suffixes ) || false === strpos( $html, $attribute ) ) {
			return $html;
		}

		$attribute_pattern = preg_quote( $attribute, '~' );

		$pattern = '~<([a-zA-Z][a-zA-Z0-9:-]*)\b((?:"[^"]*"|\'[^\']*\'|[^\'">])*)>~s';

		$result = preg_replace_callback(
			$pattern,
			static function ( $matches ) use ( $attribute_pattern, $suffixes ) {
				$tag_name   = $matches[1];
				$attributes = $matches[2];

				if (
					! preg_match(
						'~(?:^|\s)' . $attribute_pattern . '-(\d+)="(\d+)"~',
						$attributes,
						$marker
					)
				) {
					return $matches[0];
				}

				$id = (int) $marker[1];

				if (
					! array_key_exists( $id, $suffixes )
					|| $id !== (int) $marker[2]
				) {
					return $matches[0];
				}

				// Remove the temporary marker attribute.
				$clean_attributes = preg_replace(
					'~\s+' . $attribute_pattern . '-' . $id . '="' . $id . '"~',
					'',
					$attributes,
					1
				);

				if ( null === $clean_attributes ) {
					return $matches[0];
				}

				// Remove any slash the serializer may already have emitted.
				$clean_attributes = preg_replace(
					'~/\s*$~',
					'',
					$clean_attributes
				);

				if ( null === $clean_attributes ) {
					return $matches[0];
				}

				return '<'
					. $tag_name
					. $clean_attributes
					. $suffixes[ $id ]
					. '>';
			},
			$html
		);

		return null === $result ? $html : $result;
	}

	/**
	 * Replace translatable attributes with placeholders.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function set_attr_placeholder( $content ) {
		if ( empty( $content ) || ! is_string( $content ) ) {
			return $content;
		}

		// Characters that may require attribute value preservation.
		$special_chars = array(
			':',
			'/',
			'%',
			'&',
			'=',
			'+',
			'#',
			'?',
			'@',
			';',
			',',
			'[',
			']',
			'{',
			'}',
			'\\',
		);

		$special_chars_pattern = preg_quote(
			implode( '', $special_chars ),
			'~'
		);

		$pattern = '~([a-zA-Z_:][a-zA-Z0-9:._-]*)\s*=\s*(["\'])((?:(?!\2).)*?['
			. $special_chars_pattern
			. '](?:(?!\2).)*)\2~s';

		if ( ! preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
			return $content;
		}

		foreach ( $matches as $match ) {
			$attribute_name                                = $match[1];
			$quote_char                                    = $match[2];
			$attribute_value                               = substr( $match[0], strpos( $match[0], $quote_char ) + 1, -1 );
			$placeholder                                   = '__ts_ph__' . count( self::$attr_placeholders_cache ) . '__ts_ph__';
			self::$attr_placeholders_cache[ $placeholder ] = array(
				'quote' => $quote_char,
				'value' => $attribute_value,
			);
			$content                                       = self::str_replace_first( $match[0], $attribute_name . '="' . $placeholder . '"', $content );
		}

		return $content;
	}

	/**
	 * Replace placeholders with original attributes.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function replace_attr_placeholders( $content ) {
		if ( empty( $content ) || ! is_string( $content ) || empty( self::$attr_placeholders_cache ) ) {
			return $content;
		}

		foreach ( self::$attr_placeholders_cache as $placeholder => $entry ) {
			$quote           = is_array( $entry ) ? (string) ( $entry['quote'] ?? '"' ) : '"';
			$attribute_value = is_array( $entry ) ? (string) ( $entry['value'] ?? '' ) : (string) $entry;
			$quoted_search   = '="' . $placeholder . '"';
			if ( false !== strpos( $content, $quoted_search ) ) {
				$content = str_replace( $quoted_search, '=' . $quote . $attribute_value . $quote, $content );
			} else {
				$content = str_replace( $placeholder, $attribute_value, $content );
			}
		}

		self::$attr_placeholders_cache = array();
		return $content;
	}

	/**
	 * Filter HTML content, unwrapping single-child wrapper elements.
	 *
	 * @param string $value HTML or text content.
	 * @return string|false
	 */
	public static function filter_dom_content( string $value ) {
		self::$attr_placeholders_cache = array();

		if ( '' === trim( $value ) ) {
			return false;
		}

		$cache_key = 'filter_' . md5( $value );

		if ( array_key_exists( $cache_key, self::$cache ) ) {
			return self::$cache[ $cache_key ];
		}

		$decoded = self::decode_html_string( $value );

		if ( ! self::has_text_content( $decoded ) ) {
			self::$cache[ $cache_key ] = false;
			return false;
		}

		// Return plain text without creating a DOM.
		if ( false === strpos( $decoded, '<' ) || ! class_exists( 'DOMDocument' ) ) {
			$result = self::has_text_content( $decoded ) ? $decoded : false;

			self::$cache[ $cache_key ] = $result;

			return $result;
		}

		// Mark original self-closing tags before parsing.
		$marked = self::mark_self_closing_tags(
			self::set_attr_placeholder( $decoded )
		);

		$dom = new DOMDocument( '1.0', 'UTF-8' );

		$previous_errors = libxml_use_internal_errors( true );

		try {
			$html = '<?xml encoding="UTF-8"><body>'
				. $marked['html']
				. '</body>';

			$loaded = $dom->loadHTML(
				$html,
				LIBXML_HTML_NOIMPLIED
					| LIBXML_HTML_NODEFDTD
					| LIBXML_NONET
			);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_errors );
		}

		if ( ! $loaded ) {
			$result = self::has_text_content( $decoded ) ? self::replace_attr_placeholders( $decoded ) : false;

			self::$cache[ $cache_key ] = $result;

			return $result;
		}

		$body = $dom->getElementsByTagName( 'body' )->item( 0 );

		if ( ! $body ) {
			$result = self::has_text_content( $decoded ) ? self::replace_attr_placeholders( $decoded ) : false;

			self::$cache[ $cache_key ] = $result;

			return $result;
		}

		if ( ! self::has_text_content( $body->textContent ) ) {
			self::$cache[ $cache_key ] = false;
			return false;
		}

		$current = $body;

		while ( true ) {
			$children = array();

			if ( $current->hasChildNodes() ) {
				foreach ( $current->childNodes as $child ) {
					// Ignore whitespace-only text nodes.
					if (
						XML_TEXT_NODE === $child->nodeType
						&& ! self::has_text_content( $child->nodeValue ?? '' )
					) {
						continue;
					}

					// Ignore comments.
					if ( XML_COMMENT_NODE === $child->nodeType ) {
						continue;
					}

					$children[] = $child;
				}
			}

			$count = count( $children );

			if ( 1 !== $count ) {
				break;
			}

			$only_child = $children[0];

			if ( XML_TEXT_NODE === $only_child->nodeType ) {
				break;
			}

			if ( XML_ELEMENT_NODE === $only_child->nodeType ) {
				$current = $only_child;
				continue;
			}

			break;
		}

		if ( ! self::has_text_content( $current->textContent ) ) {
			self::$cache[ $cache_key ] = false;
			return false;
		}

		$result = self::get_inner_html( $current, $dom );

		// Restore only the elements marked before DOM parsing.
		$result = self::restore_self_closing_tags(
			self::replace_attr_placeholders( $result ),
			$marked['attribute'],
			$marked['suffixes']
		);

		if ( '' === $result || ! self::has_text_content( $result ) ) {
			self::$cache[ $cache_key ] = false;
			return false;
		}

		self::$cache[ $cache_key ] = $result;

		return $result;
	}

	/**
	 * Replace the filtered substring in the original HTML.
	 *
	 * @param string $original_string Original HTML.
	 * @param string $translated_filtered_string Translated filtered HTML.
	 * @return string
	 */
	public static function replace_filtered_content(
		string $original_string,
		string $translated_filtered_string
	): string {
		if ( '' === trim( $original_string ) ) {
			return $translated_filtered_string;
		}

		$cache_key = 'replace_' . md5(
			$original_string . '::' . $translated_filtered_string
		);

		if ( array_key_exists( $cache_key, self::$cache ) ) {
			return self::$cache[ $cache_key ];
		}

		$filtered = self::filter_dom_content( $original_string );

		if (
			false === $filtered
			|| $filtered === $original_string
			|| false === strpos( $original_string, '<' )
		) {
			self::$cache[ $cache_key ] = $translated_filtered_string;
			return $translated_filtered_string;
		}

		// Prefer replacing the exact filtered fragment in the original HTML.
		if ( false !== strpos( $original_string, $filtered ) ) {
			$replaced = self::str_replace_first(
				$filtered,
				$translated_filtered_string,
				$original_string
			);

			self::$cache[ $cache_key ] = $replaced;

			return $replaced;
		}

		// Fallback: locate the entity-decoded / tag-normalized span inside $original_string
		// without replacing the entire HTML fragment with entity-decoded output.
		$replaced = self::replace_decoded_fragment_in_source(
			$original_string,
			(string) $filtered,
			$translated_filtered_string
		);
		if ( null !== $replaced ) {
			self::$cache[ $cache_key ] = $replaced;
			return $replaced;
		}

		self::$cache[ $cache_key ] = $translated_filtered_string;

		return $translated_filtered_string;
	}

	/**
	 * Locate an entity-decoded fragment inside raw source HTML and replace only that byte span,
	 * preserving outer HTML tags, attributes, and unrelated entities elsewhere in the fragment.
	 *
	 * @param string $original_string            Original HTML fragment.
	 * @param string $filtered                   Filtered (unwrapped/decoded) fragment.
	 * @param string $translated_filtered_string Translated filtered fragment.
	 * @return string|null Updated HTML, or null if no unambiguous span matched.
	 */
	private static function replace_decoded_fragment_in_source(
		string $original_string,
		string $filtered,
		string $translated_filtered_string
	): ?string {
		$trimmed_filtered = trim( $filtered );
		if ( '' === $trimmed_filtered ) {
			return null;
		}

		// Reuse the class decoder so matching handles HTML entities, Unicode escapes,
		// and the same invisible-character normalization as the filtering stage.
		$decode = static function ( string $value ): string {
			return self::decode_html_string( $value );
		};

		$pattern = '~<!--.*?-->|<!\[CDATA\[.*?\]\]>|<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>|[^<]+~s';
		if ( ! preg_match_all( $pattern, $original_string, $orig_matches, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$orig_tokens = $orig_matches[0];
		$orig_count  = count( $orig_tokens );

		// Case 1: Plain-text filtered fragment (no real HTML tags) — match a single raw text token.
		if ( 1 !== preg_match( '~(?:<!--|<!\[CDATA\[|</?[a-z][a-z0-9:-]*(?:\s|/?>))~i', $trimmed_filtered ) ) {
			$norm_target = trim( $decode( $trimmed_filtered ) );
			for ( $i = 0; $i < $orig_count; $i++ ) {
				$tok = $orig_tokens[ $i ][0];
				if ( '' === $tok || '<' === $tok[0] ) {
					continue;
				}
				if ( trim( $decode( $tok ) ) === $norm_target ) {
					$lead_ws  = preg_match( '/^\s+/u', $tok, $m ) ? strlen( $m[0] ) : 0;
					$trail_ws = preg_match( '/\s+$/u', $tok, $m ) ? strlen( $m[0] ) : 0;
					$start    = $orig_tokens[ $i ][1] + $lead_ws;
					$len      = strlen( $tok ) - $lead_ws - $trail_ws;
					if ( $len > 0 ) {
						return substr_replace( $original_string, $translated_filtered_string, $start, $len );
					}
				}
			}
			return null;
		}

		// Case 2: Fragment containing HTML tags — match token-for-token against $original_string.
		if ( ! preg_match_all( $pattern, $trimmed_filtered, $filt_matches ) ) {
			return null;
		}
		$filt_tokens = $filt_matches[0];
		$filt_count  = count( $filt_tokens );
		if ( 0 === $filt_count || $filt_count > $orig_count ) {
			return null;
		}

		for ( $i = 0; $i <= $orig_count - $filt_count; $i++ ) {
			$matched = true;
			for ( $j = 0; $j < $filt_count; $j++ ) {
				$o_tok = $orig_tokens[ $i + $j ][0];
				$f_tok = $filt_tokens[ $j ];
				if ( '' !== $o_tok && '<' === $o_tok[0] ) {
					if ( '' === $f_tok || '<' !== $f_tok[0] ) {
						$matched = false;
						break;
					}
					$o_norm = preg_replace( '~\s*/\s*>$~', '>', strtolower( $o_tok ) );
					$f_norm = preg_replace( '~\s*/\s*>$~', '>', strtolower( $f_tok ) );
					if ( $o_norm !== $f_norm ) {
						$matched = false;
						break;
					}
				} else {
					if ( '' !== $f_tok && '<' === $f_tok[0] ) {
						$matched = false;
						break;
					}
					if ( trim( $decode( $o_tok ) ) !== trim( $decode( $f_tok ) ) ) {
						$matched = false;
						break;
					}
				}
			}

			if ( $matched ) {
				$first_tok = $orig_tokens[ $i ];
				$last_tok  = $orig_tokens[ $i + $filt_count - 1 ];
				$start     = $first_tok[1];
				$end       = $last_tok[1] + strlen( $last_tok[0] );
				return substr_replace( $original_string, $translated_filtered_string, $start, $end - $start );
			}
		}

		return null;
	}

	/**
	 * Get inner HTML without the outer element wrapper.
	 *
	 * @param DOMNode     $node DOM node.
	 * @param DOMDocument $dom  Owning document.
	 * @return string
	 */
	public static function get_inner_html( DOMNode $node, DOMDocument $dom ): string {
		try {
			$inner_html = '';

			if ( $node->hasChildNodes() ) {
				foreach ( $node->childNodes as $child ) {
					$inner_html .= $dom->saveHTML( $child );
				}
			}

			return trim( $inner_html );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Replace only the first occurrence of a string.
	 *
	 * @param string $search  Search string.
	 * @param string $replace Replacement string.
	 * @param string $subject Original string.
	 * @return string
	 */
	public static function str_replace_first(
		string $search,
		string $replace,
		string $subject
	): string {
		$pos = strpos( $subject, $search );

		if ( false !== $pos ) {
			return substr_replace(
				$subject,
				$replace,
				$pos,
				strlen( $search )
			);
		}

		return $subject;
	}
}
