<?php
/**
 * Core translation service that sends strings to the selected AI provider.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Translation;

use TranslateSense\Includes\Translation\Builders\Base_Builder;
use TranslateSense\Includes\Translation\Builders\Gutenberg_Builder;
use TranslateSense\Includes\Translation\Builders\Elementor_Builder;
use TranslateSense\Includes\Translation\Builders\Classic_Builder;
use TranslateSense\Includes\Admin\Editor_Integration;
use TranslateSense\Includes\Content\Parser\Content_Parser;
use TranslateSense\Includes\Content\Parser\Dom_Filter;
use TranslateSense\Includes\Database\Hashing_Db;
use TranslateSense\Includes\AI\Ai_Connector_Bridge;
use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\Translation\Custom_Fields\Custom_Field_Translator;
use TranslateSense\Includes\Translation\InternalLinks\Internal_Link_Translator;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core Translate Subsystem Class.
 * Coordinates full post translation, builder dispatching, string translation, and provider execution.
 */
class Translate {

	/**
	 * Registered builder instances.
	 *
	 * @var array<string, Base_Builder>
	 */
	private static $builders = array();

	/**
	 * Initialization state.
	 *
	 * @var bool
	 */
	private static $initialized = false;


	/**
	 * Initialize builder instances.
	 */
	public static function init_builders(): void {
		if ( self::$initialized ) {
			return;
		}

		self::register_builder( 'gutenberg', new Gutenberg_Builder() );
		self::register_builder( 'elementor', new Elementor_Builder() );
		self::register_builder( 'classic', new Classic_Builder() );

		self::$initialized = true;
	}

	/**
	 * Register or override a builder instance.
	 *
	 * @param string       $slug Slug.
	 * @param Base_Builder $builder Builder name.
	 */
	public static function register_builder( string $slug, Base_Builder $builder ): void {
		self::$builders[ sanitize_key( $slug ) ] = $builder;
	}

	/**
	 * Get builder instance by slug.
	 *
	 * @param string $slug Slug.
	 * @return Base_Builder|null
	 */
	public static function get_builder( string $slug ): ?Base_Builder {
		self::init_builders();
		$slug = sanitize_key( $slug );
		if ( 'core' === $slug ) {
			$slug = 'gutenberg';
		}
		return self::$builders[ $slug ] ?? self::$builders['classic'] ?? null;
	}

	/**
	 * Detect builder type for post.
	 *
	 * @param mixed $content Content to process.
	 * @param int   $post_id Post ID.
	 * @return string
	 */
	public static function detect_builder( $content = '', int $post_id = 0 ): string {
		if ( class_exists( Content_Parser::class ) ) {
			return Content_Parser::detect_builder( $content, $post_id );
		}
		if ( $post_id > 0 && class_exists( Editor_Integration::class ) ) {
			return Editor_Integration::get_post_editor_type( $post_id );
		}
		return 'classic';
	}

	/**
	 * Translate a complete post by automatically dispatching to the appropriate builder.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $target_lang Target language code.
	 * @param string $provider AI provider ID.
	 * @param array  $in_memory_translations In memory translations.
	 * @param array  $options Options array.
	 * @return array|WP_Error
	 */
	public static function translate_post( int $post_id, string $target_lang, string $provider = '', array $in_memory_translations = array(), array $options = array() ) {
		if ( ! $post_id || empty( $target_lang ) ) {
			return new WP_Error( 'invalid_params', __( 'Post ID and Target Language are required.', 'translatesense' ), array( 'status' => 400 ) );
		}

		$source_post = get_post( $post_id );
		if ( ! $source_post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'translatesense' ), array( 'status' => 404 ) );
		}

		$builder_slug = self::detect_builder( $source_post->post_content, $post_id );
		$builder      = self::get_builder( $builder_slug );

		if ( ! $builder ) {
			$builder = self::get_builder( 'classic' );
		}

		return $builder->translate_post( $post_id, $target_lang, $provider, $in_memory_translations, $options );
	}

	/**
	 * Translate a single string.
	 *
	 * @param string $source_string Source string.
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param string $widget_id Widget ID.
	 * @param array  $custom_options Custom options.
	 * @return array array( 'translated' => string, 'cached' => bool, 'hash' => string )
	 */
	public static function translate_string( $source_string, $source_lang, $target_lang, $widget_id = 'generic', $custom_options = array() ) {
		$on_string_translated = ( isset( $custom_options['on_string_translated'] ) && is_callable( $custom_options['on_string_translated'] ) )
			? $custom_options['on_string_translated']
			: null;
		$manifest_key         = isset( $custom_options['manifest_key'] ) ? (string) $custom_options['manifest_key'] : '';
		$source_str           = (string) $source_string;

		if ( empty( trim( $source_str ) ) || $source_lang === $target_lang || self::is_email_or_url( $source_str ) ) {
			if ( null !== $on_string_translated && $source_lang === $target_lang ) {
				$filtered = Dom_Filter::filter_dom_content( $source_str );
				$on_string_translated( $source_str, is_string( $filtered ) ? $filtered : $source_str, is_string( $filtered ) ? $filtered : $source_str, (string) $widget_id, $manifest_key, true );
			}
			return array(
				'translated' => $source_string,
				'cached'     => true,
				'hash'       => md5( (string) $widget_id . '_' . $source_str ),
			);
		}

		$is_translate_links = ( isset( $custom_options['translate_links'] ) && true === $custom_options['translate_links'] );

		// Filter DOM content to extract translatable substring (matching Content_Parser extraction).
		$filtered_string = $source_string;

		$hash = Hashing_Db::generate_hash( (string) $widget_id, (string) $filtered_string );

		// Step 3.2b: Check in-memory translations (Chrome Local AI / custom maps).
		if ( ! empty( $custom_options['in_memory_translations'] ) && is_array( $custom_options['in_memory_translations'] ) ) {
			if ( isset( $custom_options['in_memory_translations'][ $hash ] ) && '' !== trim( (string) $custom_options['in_memory_translations'][ $hash ] ) ) {
				$translated_text = self::sanitize_string( $source_string, $custom_options['in_memory_translations'][ $hash ] );

				if ( null !== $on_string_translated ) {
					$filtered = Dom_Filter::filter_dom_content( $source_str );
					$on_string_translated( $source_str, is_string( $filtered ) ? $filtered : $source_str, $translated_text, (string) $widget_id, $manifest_key, true );
				}

				return array(
					'translated' => self::replace_filtered_content( $source_str, $translated_text, $is_translate_links, $target_lang ),
					'cached'     => false,
					'hash'       => $hash,
				);
			}

			$filtered_string = Dom_Filter::filter_dom_content( $source_str );

			if ( ! empty( $filtered_string ) && $filtered_string !== $source_string ) {
				$filtered_hash = Hashing_Db::generate_hash( (string) $widget_id, (string) $filtered_string );

				if ( isset( $custom_options['in_memory_translations'][ $filtered_hash ] ) && '' !== trim( (string) $custom_options['in_memory_translations'][ $filtered_hash ] ) ) {
					$translated_text = self::sanitize_string( $filtered_string, $custom_options['in_memory_translations'][ $filtered_hash ] );

					if ( null !== $on_string_translated ) {
						$on_string_translated( $source_str, (string) $filtered_string, $translated_text, (string) $widget_id, $manifest_key, true );
					}

					return array(
						'translated' => self::replace_filtered_content( $source_str, $translated_text, $is_translate_links, $target_lang ),
						'cached'     => false,
						'hash'       => $filtered_hash,
					);
				}
			}
		}

		if ( $filtered_string === $source_string ) {
			$filtered_string = Dom_Filter::filter_dom_content( $source_str );
			$filtered_hash   = md5( (string) $filtered_string );

			$cached = Hashing_Db::get_cached_translation( $filtered_hash, $target_lang );
			if ( null !== $cached ) {
				$sanitized_cached = self::sanitize_string( $filtered_string, $cached );
				if ( null !== $on_string_translated ) {
					$on_string_translated( $source_str, (string) $filtered_string, $sanitized_cached, (string) $widget_id, $manifest_key, true );
				}
				return array(
					'translated' => self::replace_filtered_content( $source_str, $sanitized_cached, $is_translate_links, $target_lang ),
					'cached'     => true,
					'hash'       => $filtered_hash,
				);
			}
		}

		if ( null !== $on_string_translated ) {
			$filtered = is_string( $filtered_string ) ? $filtered_string : $source_str;
			$on_string_translated( $source_str, $filtered, $filtered, (string) $widget_id, $manifest_key, false );
		}

		return array(
			'translated' => $source_string,
			'cached'     => false,
			'hash'       => $hash,
		);
	}

	/**
	 * Replace filtered content.
	 *
	 * @param string  $source_string - source string.
	 * @param string  $translated_string - translated string.
	 * @param boolean $is_translate_links - flag if the links should be translated.
	 * @param string  $lang - target language.
	 * @return string
	 */
	private static function replace_filtered_content( string $source_string, string $translated_string, bool $is_translate_links = false, string $lang = 'en' ) {
		$filtered_content = Dom_Filter::replace_filtered_content( $source_string, $translated_string );

		if ( true === $is_translate_links && $source_string !== $filtered_content && ! empty( $filtered_content ) ) {
			$translator       = new Internal_Link_Translator();
			$translated_batch = $translator->translate_batch( array( 'content' => $filtered_content ), $lang );

			if ( isset( $translated_batch['content'] ) && ! empty( $translated_batch['content'] ) && is_string( $translated_batch['content'] ) ) {
				$filtered_content = $translated_batch['content'];
			}
		}

		return $filtered_content;
	}

	/**
	 * Sanitize translated text.
	 *
	 * @param string $source_string - source string.
	 * @param string $translated_string - translated string.
	 * @return string
	 */
	public static function sanitize_translated_text( string $source_string, string $translated_string ) {
		return self::sanitize_string( $source_string, $translated_string );
	}

	/**
	 * Sanitize translated content while preserving the source HTML structure.
	 *
	 * The source markup is authoritative. AI output may change text nodes and a
	 * small allowlist of existing user-facing attributes, but cannot add, remove,
	 * reorder, or change HTML elements or technical attributes.
	 *
	 * @param string $source_string     Original content.
	 * @param string $translated_string Translated content.
	 * @return string
	 */
	private static function sanitize_string( string $source_string, string $translated_string ): string {
		if ( '' === trim( $source_string ) || '' === trim( $translated_string ) || $source_string === $translated_string ) {
			return $source_string;
		}

		if ( 1 !== preg_match( '//u', $source_string ) || 1 !== preg_match( '//u', $translated_string ) ) {
			return $source_string;
		}

		// Plain-text input must remain plain text. Protect comparison operators
		// such as "5 < 10" before WordPress strips actual markup.
		if ( ! self::contains_html_markup( $source_string ) ) {
			$token     = '__TS_LITERAL_LT_' . substr( hash( 'sha256', $translated_string ), 0, 16 ) . '__';
			$protected = self::protect_non_tag_lt( $translated_string, $token );
			$clean     = sanitize_text_field( $protected );

			if ( $clean !== $protected ) {
				$clean = wp_strip_all_tags( $protected, false );
			}

			$clean = str_replace( $token, '<', (string) $clean );
			if ( '' === trim( $clean ) ) {
				return $source_string;
			}

			return self::preserve_outer_whitespace( $source_string, $clean );
		}

		$source_tokens     = self::tokenize_html( $source_string );
		$translated_tokens = self::tokenize_html( $translated_string );

		if ( empty( $source_tokens ) || empty( $translated_tokens ) || count( $source_tokens ) !== count( $translated_tokens ) ) {
			return $source_string;
		}

		if ( ! self::validate_html_structure( $source_tokens ) || ! self::validate_html_structure( $translated_tokens ) ) {
			return $source_string;
		}

		$output = '';
		$count  = count( $source_tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$source_token = $source_tokens[ $i ];
			$target_token = $translated_tokens[ $i ];

			if ( $source_token['type'] !== $target_token['type'] ) {
				return $source_string;
			}

			if ( 'tag' === $source_token['type'] ) {
				if ( self::get_tag_signature( $source_token['value'] ) !== self::get_tag_signature( $target_token['value'] ) ) {
					return $source_string;
				}
				$output .= self::merge_translatable_tag_attributes( $source_token['value'], $target_token['value'] );
				continue;
			}

			// Comments and declarations are structural source content, not text.
			if ( 'raw' === $source_token['type'] ) {
				if ( $source_token['value'] !== $target_token['value'] ) {
					return $source_string;
				}
				$output .= $source_token['value'];
				continue;
			}

			$source_text = $source_token['value'];
			$target_text = $target_token['value'];
			if ( '' === trim( $source_text ) || '' === trim( $target_text ) || $source_text === $target_text ) {
				$output .= $source_text;
				continue;
			}

			$output .= self::sanitize_translated_text_node( $source_text, $target_text );
		}

		return $output;
	}

	/**
	 * Determine whether a value contains recognizable HTML markup.
	 *
	 * @param string $value - value.
	 * @return bool
	 */
	private static function contains_html_markup( string $value ): bool {
		return 1 === preg_match( '~(?:<!--|<!\\[CDATA\\[|<!DOCTYPE\\b|</?[a-z][a-z0-9:-]*(?:\\s|/?>))~i', $value );
	}

	/**
	 * Sanitize translated text node.
	 *
	 * @param string $source_value - source value.
	 * @param string $translated_value - translated value.
	 * @return string
	 */
	private static function sanitize_translated_text_node( string $source_value, string $translated_value ): string {
		$source_decoded = html_entity_decode( $source_value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$target_decoded = html_entity_decode( $translated_value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( 1 !== preg_match( '//u', $target_decoded ) || '' === trim( $target_decoded ) ) {
			return $source_value;
		}

		$leading  = '';
		$trailing = '';
		if ( preg_match( '/\\A[\\s\\p{Z}]+/u', $source_decoded, $matches ) ) {
			$leading = $matches[0];
		}
		if ( preg_match( '/[\\s\\p{Z}]+\\z/u', $source_decoded, $matches ) ) {
			$trailing = $matches[0];
		}

		$core = preg_replace( '/\\A[\\s\\p{Z}]+|[\\s\\p{Z}]+\\z/u', '', $target_decoded );
		if ( ! is_string( $core ) || '' === $core ) {
			return $source_value;
		}

		return $leading . esc_html( $core ) . $trailing;
	}

	/**
	 * Preserve leading and trailing whitespace from the source string.
	 *
	 * @param string $source - source.
	 * @param string $translated - translated.
	 * @return string
	 */
	private static function preserve_outer_whitespace( string $source, string $translated ): string {
		$leading  = '';
		$trailing = '';
		if ( preg_match( '/\\A[\\s\\p{Z}]+/u', $source, $matches ) ) {
			$leading = $matches[0];
		}
		if ( preg_match( '/[\\s\\p{Z}]+\\z/u', $source, $matches ) ) {
			$trailing = $matches[0];
		}
		return $leading . trim( $translated ) . $trailing;
	}

	/**
	 * Protect literal less-than characters without hiding real HTML tags.
	 *
	 * @param string $value - value.
	 * @param string $token - token.
	 * @return string
	 */
	private static function protect_non_tag_lt( string $value, string $token ): string {
		if ( false === strpos( $value, '<' ) ) {
			return $value;
		}
		$result = preg_replace_callback(
			'~<!--.*?-->|<!\\[CDATA\\[.*?\\]\\]>|<!DOCTYPE\\b[^>]*>|</?[a-z][a-z0-9:-]*(?:\\s[^<>]*?)?\\s*/?>|<~is',
			static function ( array $matches ) use ( $token ): string {
				return '<' === $matches[0] ? $token : $matches[0];
			},
			$value
		);
		return null === $result ? $value : $result;
	}

	/**
	 * Merge only approved translated attributes already present on the source tag.
	 *
	 * @param string $source_tag - source tag.
	 * @param string $translated_tag - translated tag.
	 * @return string
	 */
	private static function merge_translatable_tag_attributes( string $source_tag, string $translated_tag ): string {
		$parsed = self::parse_html_tag( $source_tag );
		if ( false === $parsed || $parsed['closing'] || $parsed['declaration'] || $source_tag === $translated_tag ) {
			return $source_tag;
		}

		$allowed = array( 'alt', 'title', 'aria-label', 'aria-description', 'placeholder' );
		$result  = $source_tag;
		foreach ( $allowed as $attribute ) {
			$pattern = '~(?<![\\w:-])(' . preg_quote( $attribute, '~' ) . ')(\\s*=\\s*)(["\\\'])(.*?)\\3~is';
			if ( ! preg_match( $pattern, $translated_tag, $target_match ) ) {
				continue;
			}
			$new_value = html_entity_decode( $target_match[4], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$new_value = trim( wp_strip_all_tags( $new_value, false ) );
			if ( '' === $new_value || 1 !== preg_match( '//u', $new_value ) ) {
				continue;
			}

			$result = (string) preg_replace_callback(
				$pattern,
				static function ( array $source_match ) use ( $new_value ): string {
					$old_value = trim( html_entity_decode( $source_match[4], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					if ( '' === $old_value || $old_value === $new_value ) {
						return $source_match[0];
					}
					return $source_match[1] . $source_match[2] . $source_match[3] . esc_attr( $new_value ) . $source_match[3];
				},
				$result,
				1
			);
		}
		return $result;
	}

	/**
	 * Tokenize a fragment without splitting quoted attribute values.
	 *
	 * @param string $html - html.
	 * @return array
	 */
	private static function tokenize_html( string $html ): array {
		$tokens = array();
		$length = strlen( $html );
		$offset = 0;
		$limit  = 10000;

		while ( $offset < $length ) {
			if ( count( $tokens ) >= $limit ) {
				return array();
			}
			if ( '<' !== $html[ $offset ] ) {
				$next = strpos( $html, '<', $offset );
				if ( false === $next ) {
					$next = $length;
				}
				$tokens[] = array(
					'type'  => 'text',
					'value' => substr( $html, $offset, $next - $offset ),
				);
				$offset   = $next;
				continue;
			}

			if ( ! preg_match( '~^<(?:[a-z][a-z0-9:-]*(?:\\s|/?>)|/\\s*[a-z])|^<!|^<\\?~i', substr( $html, $offset ) ) ) {
				$next = strpos( $html, '<', $offset + 1 );
				if ( false === $next ) {
					$next = $length;
				}
				$tokens[] = array(
					'type'  => 'text',
					'value' => substr( $html, $offset, $next - $offset ),
				);
				$offset   = $next;
				continue;
			}

			if ( 0 === strpos( substr( $html, $offset ), '<!--' ) ) {
				$end = strpos( $html, '-->', $offset + 4 );
				if ( false === $end ) {
					return array();
				}
				$end     += 3;
				$tokens[] = array(
					'type'  => 'raw',
					'value' => substr( $html, $offset, $end - $offset ),
				);
				$offset   = $end;
				continue;
			}

			$quote = null;
			$end   = null;
			for ( $i = $offset + 1; $i < $length; $i++ ) {
				$char = $html[ $i ];
				if ( null !== $quote ) {
					if ( $char === $quote ) {
						$quote = null;
					}
					continue;
				}
				if ( '"' === $char || "'" === $char ) {
					$quote = $char;
					continue;
				}
				if ( '>' === $char ) {
					$end = $i + 1;
					break;
				}
			}
			if ( null === $end ) {
				return array();
			}
			$tag = substr( $html, $offset, $end - $offset );
			if ( false === self::parse_html_tag( $tag ) ) {
				return array();
			}
			$tokens[] = array(
				'type'  => 'tag',
				'value' => $tag,
			);
			$offset   = $end;
		}
		return $tokens;
	}

	/**
	 * Parse and validate one HTML tag token.
	 *
	 * @param string $tag - tag.
	 * @return array|false
	 */
	private static function parse_html_tag( string $tag ) {
		if ( preg_match( '~^<!|^<\\?~', $tag ) ) {
			return array(
				'declaration'  => true,
				'closing'      => false,
				'name'         => '',
				'void'         => false,
				'self_closing' => true,
			);
		}
		if ( ! preg_match( '~^<\\s*(/?)\\s*([a-z][a-z0-9:-]*)\\b(.*?)>$~is', $tag, $matches ) ) {
			return false;
		}
		$closing = '/' === $matches[1];
		$name    = strtolower( $matches[2] );
		$tail    = $matches[3];
		$voids   = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );
		$void    = in_array( $name, $voids, true );
		$self    = ! $closing && (bool) preg_match( '~/\\s*$~', $tail );
		if ( $closing && ( '' !== trim( $tail ) || ! preg_match( '~^<\\s*/\\s*[a-z][a-z0-9:-]*\\s*>$~i', $tag ) ) ) {
			return false;
		}
		if ( $closing && $void ) {
			return false;
		}
		if ( $self && ! $void ) {
			return false;
		}
		return array(
			'declaration'  => false,
			'closing'      => $closing,
			'name'         => $name,
			'void'         => $void,
			'self_closing' => $self,
		);
	}

	/**
	 * Validate balanced nesting and reject malformed or unsupported structures.
	 *
	 * @param array $tokens - tokens.
	 * @return bool
	 */
	private static function validate_html_structure( array $tokens ): bool {
		$stack = array();
		foreach ( $tokens as $token ) {
			if ( 'tag' !== $token['type'] ) {
				continue;
			}
			$tag = self::parse_html_tag( $token['value'] );
			if ( false === $tag ) {
				return false;
			}
			if ( $tag['declaration'] || $tag['void'] || $tag['self_closing'] ) {
				continue;
			}
			if ( $tag['closing'] ) {
				$last = array_pop( $stack );
				if ( $last !== $tag['name'] ) {
					return false;
				}
			} else {
				$stack[] = $tag['name'];
				if ( count( $stack ) > 200 ) {
					return false;
				}
			}
		}
		return empty( $stack );
	}

	/**
	 * Return a normalized structural signature, ignoring attribute values.
	 *
	 * @param string $tag - tag.
	 * @return string
	 */
	private static function get_tag_signature( string $tag ): string {
		$parsed = self::parse_html_tag( $tag );
		if ( false === $parsed ) {
			return '';
		}
		if ( $parsed['declaration'] ) {
			return strtolower( $tag );
		}
		return implode( ':', array( $parsed['closing'] ? 'closing' : 'opening', $parsed['name'], $parsed['void'] ? 'void' : 'normal' ) );
	}


	/**
	 * Check if a string is an email, URL, or asset path.
	 *
	 * @param string $str String.
	 * @return bool
	 */
	public static function is_email_or_url( string $str ): bool {
		return Utils::is_email_or_url( $str );
	}

	/**
	 * Translate a batch of strings.
	 *
	 * @param array  $strings_array Strings array.
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param array  $custom_options Custom options.
	 * @return array|\WP_Error
	 */
	public static function translate_batch( $strings_array, $source_lang, $target_lang, $custom_options = array() ) {
		// Validate provider allowlist and enabled status.
		$raw_provider     = isset( $custom_options['provider'] ) ? (string) $custom_options['provider'] : '';
		$provider         = Utils::normalize_provider( $raw_provider );
		$provider_check   = Utils::validate_enabled_provider( $provider, Utils::SERVER_PROVIDERS );
		$translation_type = isset( $custom_options['translation_type'] ) && in_array( $custom_options['translation_type'], array( 'post', 'strings' ), true ) ? $custom_options['translation_type'] : 'post';

		if ( is_wp_error( $provider_check ) ) {
			return $provider_check;
		}

		$results      = array();
		$hashes       = array();
		$pending      = array(); // idx => original string, still unresolved.
		$is_same_lang = ( (string) $source_lang === (string) $target_lang );

		// PASS 1: hash everything once, short-circuit trivial strings, collect the rest.
		foreach ( $strings_array as $idx => $str ) {
			$str_cast       = (string) $str;
			$hash           = md5( $str_cast );
			$hashes[ $idx ] = $hash;

			if ( $is_same_lang || '' === trim( $str_cast ) || self::is_email_or_url( $str_cast ) ) {
				$results[ $idx ] = array(
					'translated' => $str,
					'cached'     => true,
					'hash'       => $hash,
				);
			} else {
				$pending[ $idx ] = $str;
			}
		}

		if ( empty( $pending ) ) {
			ksort( $results );
			return $results;
		}

		// PASS 2: in-memory translations (only iterates unresolved strings).
		if ( ! empty( $custom_options['in_memory_translations'] ) && is_array( $custom_options['in_memory_translations'] ) ) {
			$in_memory = $custom_options['in_memory_translations'];

			foreach ( $pending as $idx => $str ) {
				$hash  = $hashes[ $idx ];
				$found = null;

				if ( isset( $in_memory[ $hash ] ) && '' !== trim( (string) $in_memory[ $hash ] ) ) {
					$found = (string) $in_memory[ $hash ];
				} elseif ( isset( $in_memory[ $str ] ) && '' !== trim( (string) $in_memory[ $str ] ) ) {
					$found = (string) $in_memory[ $str ];
				}

				if ( null !== $found ) {
					$results[ $idx ] = array(
						'translated' => self::sanitize_string( (string) $str, $found ),
						'cached'     => false,
						'hash'       => $hash,
					);
					unset( $pending[ $idx ] );
				}
			}

			if ( empty( $pending ) ) {
				ksort( $results );
				return $results;
			}
		}

		// PASS 3: database cache lookup. Hashes are derived straight from $pending.
		$remaining_hashes = array_values( array_intersect_key( $hashes, $pending ) );
		$cached_map       = Hashing_Db::get_cached_translations_batch( $remaining_hashes, $target_lang );

		$to_translate = array();

		foreach ( $pending as $idx => $str ) {
			$hash = $hashes[ $idx ];

			if ( isset( $cached_map[ $hash ] ) ) {
				$results[ $idx ] = array(
					'translated' => self::sanitize_string( (string) $str, (string) $cached_map[ $hash ] ),
					'cached'     => true,
					'hash'       => $hash,
				);
			} else {
				$protected            = self::protect_hyphenated_value( $str );
				$to_translate[ $idx ] = $protected['text'];
			}
		}

		if ( empty( $to_translate ) ) {
			ksort( $results );
			return $results;
		}

		// Loop-invariant checks hoisted out of the loop.
		$can_decode_unicode = class_exists( Dom_Filter::class );
		$should_cache       = self::should_cache_provider( $provider );
		$on_chunk_success   = ( isset( $custom_opts['on_chunk_success'] ) && is_callable( $custom_opts['on_chunk_success'] ) )
			? $custom_opts['on_chunk_success']
			: null;

		// Persist each completed chunk immediately so delayed retries resume from the failed chunk.
		$persist_chunk = static function ( array $chunk_translations ) use ( &$results, $strings_array, $hashes, $target_lang, $can_decode_unicode, $should_cache, $on_chunk_success ): void {
			if ( null !== $on_chunk_success ) {
				$on_chunk_success();
			}

			foreach ( $chunk_translations as $idx => $raw_trans ) {
				if ( ! isset( $hashes[ $idx ] ) || ! array_key_exists( $idx, $strings_array ) ) {
					continue;
				}

				$hash   = $hashes[ $idx ];
				$source = (string) $strings_array[ $idx ];
				$trans  = '' !== trim( (string) $raw_trans ) ? (string) $raw_trans : $source;

				// Decode Unicode escapes.
				if ( $can_decode_unicode && false !== strpos( $trans, '\u' ) ) {
					$trans = Dom_Filter::decode_unicode_escapes( $trans );
				}

				// Restore protected hyphens before validating the final output.
				$trans = str_replace( '[TS_HYPEN_PROTECTED]', '-', $trans );
				$trans = self::sanitize_string( $source, $trans );

				// Cache only the validated translation, never raw provider output.
				if ( $should_cache && '' !== trim( $trans ) && md5( $trans ) !== $hash ) {
					Hashing_Db::save_translation_result( $hash, $target_lang, $trans );
				}

				$results[ $idx ] = array(
					'translated' => $trans,
					'cached'     => false,
					'hash'       => $hash,
				);
			}
		};

		// Execute provider batch translation.
		$translated_batch = self::execute_provider_batch_translation(
			$to_translate,
			$source_lang,
			$target_lang,
			$provider,
			array_merge( Utils::settings()->get_settings(), array( 'translation_type' => $translation_type ) ),
			$persist_chunk
		);

		if ( is_wp_error( $translated_batch ) ) {
			return $translated_batch;
		}

		// PASS 4: ensure any string omitted by the provider falls back cleanly.
		foreach ( $to_translate as $idx => $unused ) {
			if ( ! isset( $results[ $idx ] ) ) {
				$fallback = isset( $translated_batch[ $idx ] ) ? (string) $translated_batch[ $idx ] : (string) $strings_array[ $idx ];
				$persist_chunk( array( $idx => $fallback ) );
			}
		}

		// Maintain original input order.
		ksort( $results );

		return $results;
	}


	/**
	 * Protect hyphens in standalone human-readable values.
	 *
	 * @param string $value Original translation string.
	 * @return array Protected text and hyphen count.
	 */
	private static function protect_hyphenated_value( $value ) {
		$value = (string) $value;

		// Skip empty values, URLs, and non-hyphenated values.
		if (
		'' === $value ||
		self::is_email_or_url( $value ) ||
		false === strpos( $value, '-' ) ||
		! preg_match( '/\A[\p{L}\p{M}\p{N}]+(?:-[\p{L}\p{M}\p{N}]+)+\z/u', $value )
		) {
			return array(
				'text'  => $value,
				'count' => 0,
			);
		}

		return array(
			'text'  => str_replace( '-', '[TS_HYPEN_PROTECTED]', $value ),
			'count' => substr_count( $value, '-' ),
		);
	}


	/**
	 * Determine if provider results should be cached in translations table.
	 *
	 * @param string $provider AI provider ID.
	 * @return bool
	 */
	public static function should_cache_provider( $provider ) {
		$cache_providers = array( 'gemini', 'openai', 'deepseek', 'claude' );
		return in_array( $provider, $cache_providers, true );
	}

	/**
	 * Estimate input token count for text (ASCII and UTF-8 multibyte scripts).
	 *
	 * @param string $text Input text.
	 * @return int Estimated input tokens.
	 */
	public static function estimate_input_tokens( string $text ): int {
		$byte_len = strlen( $text );
		if ( 0 === $byte_len ) {
			return 0;
		}

		$char_len    = Utils::strlen_utf8( $text );
		$extra_bytes = max( 0, $byte_len - $char_len );

		return max( 1, (int) ceil( ( $char_len / 3.5 ) + ( $extra_bytes / 2.0 ) ) );
	}

	/**
	 * Partition translatable strings into sequential chunks based on the configured input token budget.
	 *
	 * Never splits an individual string; oversized strings are placed alone in their own chunk.
	 * Preserves original keys, order, placeholders, and metadata.
	 *
	 * @param array $texts           Associative or indexed map of source strings.
	 * @param int   $max_tokens      Configured maximum input token budget per request chunk.
	 * @return array<int, array<int|string, string>>
	 */
	public static function build_token_chunks( array $texts, int $max_tokens ): array {
		if ( empty( $texts ) ) {
			return array();
		}

		$max_tokens = max( 1, min( 10000, $max_tokens ) );
		// Reserve full prompt overhead when budget allows; cap at 25% for small settings so chunks stay multi-string.
		$budget = max( 1, $max_tokens );

		$chunks         = array();
		$current_chunk  = array();
		$current_tokens = 0;

		foreach ( $texts as $idx => $text ) {
			$str = (string) $text;
			// Include minor per-item JSON framing overhead (quotes, comma, escaping).
			$est_tokens = self::estimate_input_tokens( $str ) + 3;

			if ( $est_tokens > $budget ) {
				if ( ! empty( $current_chunk ) ) {
					$chunks[]       = $current_chunk;
					$current_chunk  = array();
					$current_tokens = 0;
				}
				$chunks[] = array( $idx => $str );
				continue;
			}

			if ( ! empty( $current_chunk ) && ( $current_tokens + $est_tokens ) > $budget ) {
				$chunks[]       = $current_chunk;
				$current_chunk  = array();
				$current_tokens = 0;
			}

			$current_chunk[ $idx ] = $str;
			$current_tokens       += $est_tokens;
		}

		if ( ! empty( $current_chunk ) ) {
			$chunks[] = $current_chunk;
		}

		return $chunks;
	}

	/**
	 * Provider batch translation dispatcher preserving array indices.
	 *
	 * @param array         $texts             Array of string indexed by key/integer [ 0 => '...', 1 => '...' ].
	 * @param string        $source_lang       Source language code.
	 * @param string        $target_lang       Target language code.
	 * @param string        $provider          AI provider ID.
	 * @param array         $settings          Settings array.
	 * @param callable|null $on_chunk_complete Optional callback invoked immediately after each chunk succeeds.
	 * @return array|WP_Error Array of translated strings with identical keys [ 0 => '...', 1 => '...' ]
	 */
	public static function execute_provider_batch_translation( array $texts, string $source_lang, string $target_lang, string $provider, array $settings, ?callable $on_chunk_complete = null ) {
		if ( empty( $texts ) ) {
			return array();
		}

		$bridge_settings                = $settings;
		$bridge_settings['source_lang'] = $source_lang;
		$bridge_settings['target_lang'] = $target_lang;
		$model                          = '';
		if ( 'openai' === $provider ) {
			$model = ! empty( $settings['openai_model'] ) ? trim( (string) $settings['openai_model'] ) : 'gpt-6-luna';
		} elseif ( 'gemini' === $provider ) {
			$model = $settings['gemini_model'] ?? 'gemini-3.5-flash-lite';
		} elseif ( 'deepseek' === $provider ) {
			$model = $settings['deepseek_model'] ?? 'deepseek-chat';
		} elseif ( 'claude' === $provider ) {
			$model = $settings['claude_model'] ?? '';
		}

		$max_tokens  = ! empty( $settings['max_tokens'] ) ? max( 1, min( 10000, (int) $settings['max_tokens'] ) ) : 500;
		$chunks      = self::build_token_chunks( $texts, $max_tokens );
		$all_results = array();

		foreach ( $chunks as $chunk ) {
			$prompt = self::build_batch_translation_prompt( $source_lang, $target_lang, array_values( $chunk ), $settings );
			$res    = Ai_Connector_Bridge::get_instance()->translate_strings(
				$chunk,
				$prompt,
				$model,
				$bridge_settings,
				$provider
			);

			if ( is_wp_error( $res ) ) {
				return $res;
			}

			if ( null !== $on_chunk_complete && is_array( $res ) ) {
				$on_chunk_complete( $res );
			}

			foreach ( $res as $idx => $val ) {
				$all_results[ $idx ] = $val;
			}
		}

		return $all_results;
	}

	/**
	 * Get the batch translation prompt template, appending context-aware instructions if configured.
	 *
	 * @param array $settings Optional settings array.
	 * @return string
	 */
	public static function get_prompt( array $settings = array() ): string {
		if ( ! array_key_exists( 'translation_context', $settings ) ) {
			$settings = Utils::settings()->get_settings( array( 'translation_context' ) );
		}

		$context = isset( $settings['translation_context'] )
			? trim( sanitize_textarea_field( (string) $settings['translation_context'] ) )
			: '';

		$instruction_9 = '';
		if ( '' !== $context ) {
			$instruction_9 = "\n\nInstruction 9: Apply the following translation context and brand/tone guidance where appropriate, while strictly adhering to all formatting, placeholder, HTML, and JSON rules above:\n" . $context;
		}

		return "You are a professional multilingual translator.\n\n### Translation Rules\n\n1. Instruction 1: Translate each provided string semantically from `{source_lang}` to `{target_lang}`. Provide accurate, natural, meaning-based translations without assuming the content type.\n\nInstruction 2: Do not translate or modify content inside square brackets [], including shortcodes and dynamic placeholders. Preserve actual URLs containing recognizable domains or hostnames unchanged. However, translate standalone human-readable paths and slugs such as `hello/word/` and `about-us`. Do not treat every slash-separated or hyphenated string as a URL.\n\nInstruction 3: Preserve all HTML tags, structure and technical attributes such as class, id, data-*, href and src. Translate visible text and user-facing attribute values without altering the HTML structure.\n\nInstruction 4: Return a JSON object containing a `translations` array with the translated strings in the exact same order and count as the input `strings` array. Preserve all entries exactly.\n\nInstruction 5: Do not unnecessarily escape double quotes. Return valid JSON with escaping only where required by JSON syntax.\n\nInstruction 6: Translate every input string, even if its value is already in the target language. Ensure the JSON is complete and well-formed.\n\nInstruction 7: Decode &lt; and &gt; into < and > where they represent encoded HTML markup. Preserve other entities, whitespace and line breaks.\n\nInstruction 8: If a string contains `[TS_HYPEN_PROTECTED]`, translate all surrounding human-readable content naturally while preserving the placeholder exactly in its original position. Never translate, remove, modify, duplicate or generate this placeholder if it is absent from the original string."
			. $instruction_9
			. "\n\n### Output Format\n\nReturn ONLY a valid JSON object:\n\n{\"translations\":[\"translated string 1\",\"translated string 2\"]}\n\nThe `translations` array MUST contain exactly {count} items. Return valid JSON only, without explanations or additional text.\n\nStrings to translate:\n\n{json_strings}";
	}

	/**
	 * Get the batch translation prompt template for strings.
	 *
	 * @param array $settings Optional settings array.
	 * @return string
	 */
	public static function get_strings_prompt( array $settings = array() ): string {
		if ( ! array_key_exists( 'translation_context', $settings ) ) {
			$settings = Utils::settings()->get_settings( array( 'translation_context' ) );
		}

		$context = isset( $settings['translation_context'] )
		? trim( sanitize_textarea_field( (string) $settings['translation_context'] ) )
		: '';

		$instruction_9 = '';

		if ( '' !== $context ) {
			$instruction_9 = "\n\nAdditional context: {$context}"
			. "\nApply this context only to human-readable content. "
			. 'It must not override any preservation or output requirements.';
		}

		return 'You are a professional multilingual translator.\n\n"
		. "### Translation Rules\n\n"
		. "1. Translate each input string naturally and accurately from `{source_lang}` to `{target_lang}`. Preserve its original meaning, intent and tone. Do not add, remove or assume information.\n\n"
		. "2. Preserve all placeholders and dynamic variables exactly as provided, including `%s`, `%d`, `%1$s`, `%%`, `{name}`, `{{name}}`, `${value}` and application-specific tokens. Never translate, remove, modify, reorder or duplicate them.\n\n"
		. "3. Preserve all HTML tags, comments, attributes, shortcodes and their structure. Translate only human-readable text. Never modify technical identifiers, variable names, class names, IDs, CSS selectors or code.\n\n"
		. "4. Keep actual URLs, domains, email addresses, file paths, HTML entities and escaped characters unchanged. Do not mistake ordinary readable text, paths or hyphenated words for URLs.\n\n"
		. "5. Preserve PHP date/time format strings such as `F j, Y`, `g:i a`, `Y-m-d` and `H:i:s` when they represent formatting instructions. Do not interpret ordinary text as date formats.\n\n"
		. "6. Preserve whitespace, line breaks, punctuation and formatting wherever possible. Do not unnecessarily escape characters or alter the original string structure.\n\n"
		. "7. If `[TS_HYPEN_PROTECTED]` exists in the input, preserve it exactly in its original position. Never generate it if absent.\n\n'
		. "8. Translate every input string individually. If a string contains only numbers, symbols, placeholders or non-translatable technical content, return it unchanged. Do not skip, merge, split or duplicate entries.\n\n"
		. '9. Return ONLY a valid JSON object containing a `translations` array. It must contain exactly `{count}` strings in the same order as the input. Do not include explanations, Markdown or additional properties.'
		. $instruction_9
		. "\n\n### Input Strings\n\n{json_strings}";
	}

	/**
	 * Build standardized prompt for batch string translation.
	 *
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param array  $values_seq Values sequence.
	 * @param array  $settings Settings array.
	 * @return string
	 */
	public static function build_batch_translation_prompt( string $source_lang, string $target_lang, array $values_seq, array $settings = array() ): string {
		$template = isset( $settings['translation_type'] ) && 'strings' === $settings['translation_type'] ? self::get_strings_prompt( $settings ) : self::get_prompt( $settings );
		$json_str = wp_json_encode( array( 'strings' => $values_seq ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		$replacements = array(
			'{source_lang}'  => $source_lang,
			'{target_lang}'  => $target_lang,
			'{count}'        => (string) count( $values_seq ),
			'{json_strings}' => (string) $json_str,
		);

		return strtr( $template, $replacements );
	}

	/**
	 * Translate slug based on the slug translation setting.
	 *
	 * @param string $slug        Original post, taxonomy, or media slug.
	 * @param string $title       Translated post title, taxonomy name, or media title.
	 * @param string $source_lang Source language of the post, taxonomy, or media.
	 * @param string $target_lang Target language to translate slug to.
	 * @param array  $custom_opts Custom options for translation.
	 * @param string $key         Type of the field to translate.
	 * @return string
	 */
	public static function translate_slug( string $slug, string $title, string $source_lang, string $target_lang, array $custom_opts = array(), string $key = 'post_name' ): string {
		$mode = Utils::get_slug_translation();

		$slug = rawurldecode( $slug );

		if ( 'keep_orignal' === $mode ) {
			return empty( trim( $slug ) ) ? Dom_Filter::decode_html_string( $title ) : Dom_Filter::decode_html_string( $slug );
		} elseif ( 'title_based' === $mode ) {
			return empty( trim( $title ) ) ? Dom_Filter::decode_html_string( $slug ) : Dom_Filter::decode_html_string( $title );
		} elseif ( 'slug_translate' === $mode ) {
			if ( empty( trim( $slug ) ) ) {
				return '';
			}

			$res = self::translate_string(
				$slug,
				$source_lang,
				$target_lang,
				$key,
				$custom_opts
			);

			$slug = ! empty( $res['translated'] ) ? (string) $res['translated'] : $slug;

			return Dom_Filter::decode_html_string( $slug );
		}

		return '';
	}

	/**
	 * Update the pending translation state of a translated post.
	 *
	 * @param int   $source_id   Source post ID.
	 * @param int   $post_id     Translated post ID.
	 * @param array $custom_opts Translation options.
	 */
	public static function update_pending_translation( int $source_id, int $post_id, array $custom_opts ) {
		if ( $source_id <= 0 || $post_id <= 0 ) {
			return;
		}

		$user_id = ( array_key_exists( 'user_id', $custom_opts ) && null !== $custom_opts['user_id'] )
			? (int) $custom_opts['user_id']
			: null;

		if ( ! Utils::user_has_cap( $user_id, 'edit_post', $post_id ) || ! Utils::user_has_cap( $user_id, 'edit_post', $source_id ) ) {
			return;
		}

		$source_lang = Polylang_Bridge::get_post_language( $source_id );
		$target_lang = Polylang_Bridge::get_post_language( $post_id );
		$is_existing = true;

		$front_page_id = absint( get_option( 'page_on_front' ) );

		if ( $front_page_id && in_array( $front_page_id, array( $source_id, $post_id ), true ) ) {
			$post_name           = rawurldecode( get_post_field( 'post_name', $post_id ) );
			$elementor_post_name = 'elementor-' . $post_id;

			if ( $post_name === $elementor_post_name ) {
				$source_post_title = get_the_title( $source_id );
				$source_title_hash = Hashing_Db::generate_hash( 'post_title', $source_post_title );

				if ( isset( $custom_opts['in_memory_translations'][ $source_title_hash ] ) ) {
					$translated_title = $custom_opts['in_memory_translations'][ $source_title_hash ];

					if ( ! empty( $translated_title ) ) {
						wp_update_post(
							array(
								'ID'        => $post_id,
								'post_name' => sanitize_title( $translated_title ),
							)
						);
					}
				}

				Polylang_Bridge::clear_static_page_cache();
			}
		}

		Custom_Field_Translator::apply_target_metadata(
			$source_id,
			$post_id,
			$source_lang,
			$target_lang,
			$is_existing,
			$custom_opts
		);
	}
}
