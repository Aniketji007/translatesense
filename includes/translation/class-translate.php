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
		if ( empty( trim( (string) $source_string ) ) || $source_lang === $target_lang || self::is_email_or_url( (string) $source_string ) ) {
			return array(
				'translated' => $source_string,
				'cached'     => true,
				'hash'       => md5( (string) $widget_id . '_' . (string) $source_string ),
			);
		}

		// Filter DOM content to extract translatable substring (matching Content_Parser extraction).
		$filtered_string = $source_string;

		$hash = Hashing_Db::generate_hash( (string) $widget_id, (string) $filtered_string );

		// Step 3.2b: Check in-memory translations (Chrome Local AI / custom maps).
		if ( ! empty( $custom_options['in_memory_translations'] ) && is_array( $custom_options['in_memory_translations'] ) ) {
			if ( isset( $custom_options['in_memory_translations'][ $hash ] ) && '' !== trim( (string) $custom_options['in_memory_translations'][ $hash ] ) ) {
				$translated_text = self::sanitize_string( $source_string, $custom_options['in_memory_translations'][ $hash ] );

				return array(
					'translated' => Dom_Filter::replace_filtered_content( (string) $source_string, $translated_text ),
					'cached'     => false,
					'hash'       => $hash,
				);
			}

			$filtered_string = Dom_Filter::filter_dom_content( (string) $source_string );

			if ( ! empty( $filtered_string ) && $filtered_string !== $source_string ) {
				$filtered_hash = Hashing_Db::generate_hash( (string) $widget_id, (string) $filtered_string );

				if ( isset( $custom_options['in_memory_translations'][ $filtered_hash ] ) && '' !== trim( (string) $custom_options['in_memory_translations'][ $filtered_hash ] ) ) {
					$translated_text = self::sanitize_string( $filtered_string, $custom_options['in_memory_translations'][ $filtered_hash ] );

					return array(
						'translated' => Dom_Filter::replace_filtered_content( (string) $source_string, $translated_text ),
						'cached'     => false,
						'hash'       => $filtered_hash,
					);
				}
			}
		}

		if ( $filtered_string === $source_string ) {
			$filtered_string = Dom_Filter::filter_dom_content( (string) $source_string );
			$filtered_hash   = md5( (string) $filtered_string );

			$cached = Hashing_Db::get_cached_translation( $filtered_hash, $target_lang );
			if ( null !== $cached ) {
				return array(
					'translated' => Dom_Filter::replace_filtered_content( (string) $source_string, self::sanitize_string( $filtered_string, $cached ) ),
					'cached'     => true,
					'hash'       => $filtered_hash,
				);
			}
		}

		return array(
			'translated' => $source_string,
			'cached'     => false,
			'hash'       => $hash,
		);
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
	 * Sanitize translated content while preserving source formatting.
	 *
	 * @param string $source_string     Original source content.
	 * @param string $translated_string Dynamic translated content.
	 * @return string
	 */
	private static function sanitize_string(
		string $source_string,
		string $translated_string
	): string {

		if (
		'' === trim( $source_string ) ||
		'' === trim( $translated_string ) ||
		$source_string === $translated_string
		) {
			return $source_string;
		}

		// Reject invalid UTF-8.
		if (
		1 !== preg_match( '//u', $source_string ) ||
		1 !== preg_match( '//u', $translated_string )
		) {
			return $source_string;
		}

		/*
		 * CASE 1: Plain text source.
		 *
		 * Do not allow AI to introduce HTML when the original
		 * content does not contain HTML markup.
		 */
		if ( ! self::contains_html_markup( $source_string ) ) {

			$sanitized_value = sanitize_text_field( $translated_string );

			if ( $sanitized_value === $translated_string ) {
				return $sanitized_value;
			}

			$filtered_string = wp_strip_all_tags(
				$translated_string,
				false
			);

			if ( '' === trim( $filtered_string ) ) {
				return $source_string;
			}

			return self::preserve_outer_whitespace(
				$source_string,
				$filtered_string
			);
		}

		/*
		 * CASE 2: HTML source.
		 *
		 * Use source tags and attributes.
		 * Only accept translated text nodes.
		 */
		$source_tokens = self::tokenize_html(
			$source_string
		);

		$translated_tokens = self::tokenize_html(
			$translated_string
		);

		if (
		empty( $source_tokens ) ||
		empty( $translated_tokens ) ||
		count( $source_tokens ) !== count( $translated_tokens )
		) {
			return $source_string;
		}

		// This is the final sanitized HTML fragment.
		$filtered_string = '';

		$count = count( $source_tokens );

		for ( $i = 0; $i < $count; $i++ ) {

			$source_token     = $source_tokens[ $i ];
			$translated_token = $translated_tokens[ $i ];

			if (
			$source_token['type'] !== $translated_token['type']
			) {
				return $source_string;
			}

			/*
			 * Preserve original HTML tags, comments and attributes.
			 * Never use AI-generated HTML tags.
			 */
			if ( 'tag' === $source_token['type'] ) {

				if (
				self::get_tag_signature( $source_token['value'] ) !==
				self::get_tag_signature( $translated_token['value'] )
				) {
					return $source_string;
				}

				$filtered_string .= $source_token['value'];

				continue;
			}

			$source_value = $source_token['value'];

			$translated_value = $translated_token['value'];

			// Preserve original whitespace-only nodes.
			if ( '' === trim( $source_value ) ) {

				$filtered_string .= $source_value;

				continue;
			}

			// Prevent translation from deleting source text.
			if ( '' === trim( $translated_value ) ) {

				$filtered_string .= $source_value;

				continue;
			}

			if ( $source_value === $translated_value ) {

				$filtered_string .= $source_value;

				continue;
			}

			/*
			 * Sanitize the dynamic translated text node.
			 */
			$safe_value = self::sanitize_translated_text_node(
				$source_value,
				$translated_value
			);

			$filtered_string .= $safe_value;
		}

		// Return the complete reconstructed HTML fragment.
		return $filtered_string;
	}

	/**
	 * Contains html markup.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function contains_html_markup(
		string $value
	): bool {

		return 1 === preg_match(
			'~(?:<!--|<!\[CDATA\[|<!DOCTYPE\b|</?[a-z][a-z0-9:-]*(?:\s|/?>))~i',
			$value
		);
	}

	/**
	 * Sanitize translated text node.
	 *
	 * @param string $source_value Source value.
	 * @param string $translated_value Translated value.
	 * @return string
	 */
	private static function sanitize_translated_text_node(
		string $source_value,
		string $translated_value
	): string {

		// Decode HTML entities before sanitization.
		$source_decoded = html_entity_decode(
			$source_value,
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);

		$translated_decoded = html_entity_decode(
			$translated_value,
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);

		if (
		1 !== preg_match( '//u', $translated_decoded ) ||
		'' === trim( $translated_decoded )
		) {
			return $source_value;
		}

		// Preserve source leading whitespace.
		$leading = '';

		if (
		preg_match(
			'/\A[\s\p{Z}]+/u',
			$source_decoded,
			$matches
		)
		) {
			$leading = $matches[0];
		}

		// Preserve source trailing whitespace.
		$trailing = '';

		if (
		preg_match(
			'/[\s\p{Z}]+\z/u',
			$source_decoded,
			$matches
		)
		) {
			$trailing = $matches[0];
		}

		// Keep translated text without changing its meaning.
		$translated_core = preg_replace(
			'/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u',
			'',
			$translated_decoded
		);

		if (
		! is_string( $translated_core ) ||
		'' === $translated_core
		) {
			return $source_value;
		}

		// Escape only HTML text content.
		$safe_value = esc_html( $translated_core );

		return $leading . $safe_value . $trailing;
	}

	/**
	 * Preserve outer whitespace.
	 *
	 * @param string $source Source string.
	 * @param string $translated Translated value.
	 * @return string
	 */
	private static function preserve_outer_whitespace(
		string $source,
		string $translated
	): string {

		$leading  = '';
		$trailing = '';

		if ( preg_match( '/\A[\s\p{Z}]+/u', $source, $matches ) ) {
			$leading = $matches[0];
		}

		if ( preg_match( '/[\s\p{Z}]+\z/u', $source, $matches ) ) {
			$trailing = $matches[0];
		}

		return $leading . trim( $translated ) . $trailing;
	}

	/**
	 * Split HTML into tags and text nodes while recording byte offsets.
	 *
	 * This scanner recognizes quoted attributes containing " > " characters.
	 *
	 * @param string $html HTML fragment.
	 * @return array
	 */
	private static function tokenize_html( string $html ): array {
		$tokens = array();
		$length = strlen( $html );
		$offset = 0;
		$depth  = 0;

		while ( $offset < $length ) {
			if ( $depth > 200 ) {
				return array();
			}

			if ( '<' !== $html[ $offset ] ) {
				$next_tag = strpos( $html, '<', $offset );

				if ( false === $next_tag ) {
					$next_tag = $length;
				}

				$tokens[] = array(
					'type'  => 'text',
					'value' => substr( $html, $offset, $next_tag - $offset ),
					'start' => $offset,
				);

				$offset = $next_tag;
				continue;
			}

			// Handle HTML comments as indivisible tokens.
			if ( substr( $html, $offset, 4 ) === '<!--' ) {
				$comment_end = strpos( $html, '-->', $offset + 4 );

				if ( false === $comment_end ) {
					return array();
				}

				$end = $comment_end + 3;
			} else {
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
			}

			$tokens[] = array(
				'type'  => 'tag',
				'value' => substr( $html, $offset, $end - $offset ),
				'start' => $offset,
			);

			$offset = $end;
			++$depth;
		}

		return $tokens;
	}

	/**
	 * Identify a tag's structural signature, ignoring its attributes.
	 *
	 * @param string $tag HTML tag token.
	 * @return string
	 */
	private static function get_tag_signature( string $tag ): string {
		if ( preg_match( '~^<\s*!\s*~', $tag ) ) {
			return strtolower( $tag );
		}

		if (
		! preg_match(
			'~^<\s*(/?)\s*([a-z][a-z0-9:-]*)\b~i',
			$tag,
			$matches
		)
		) {
			return $tag;
		}

		return strtolower( $matches[1] . $matches[2] );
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
		// Validate provider.
		$provider = isset( $custom_options['provider'] )
		? sanitize_key( (string) $custom_options['provider'] )
		: '';

		if ( 'google' === $provider ) {
			$provider = 'gemini';
		}

		if ( ! in_array( $provider, array( 'openai', 'gemini' ), true ) ) {
			return new \WP_Error(
				'invalid_provider',
				__( 'Invalid translation provider.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$results      = array();
		$hashes       = array();
		$pending      = array(); // idx => original string, still unresolved.
		$is_same_lang = ( (string) $source_lang === (string) $target_lang );

		// PASS 1: hash everything once, short-circuit trivial strings, collect the rest.
		foreach ( $strings_array as $idx => $str ) {
			$str_cast       = (string) $str;
			$hashes[ $idx ] = $hash = md5( $str_cast );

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
						'translated' => $found,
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
					'translated' => $cached_map[ $hash ],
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

		// Execute provider batch translation.
		$translated_batch = self::execute_provider_batch_translation(
			$to_translate,
			$source_lang,
			$target_lang,
			$provider,
			get_option( 'translatesense_settings', array() )
		);

		if ( is_wp_error( $translated_batch ) ) {
			return $translated_batch;
		}

		// Loop-invariant checks hoisted out of the loop.
		$can_decode_unicode = class_exists( Dom_Filter::class );
		$should_cache       = self::should_cache_provider( $provider );

		// PASS 4: process translated results.
		foreach ( $to_translate as $idx => $unused ) {
			$hash  = $hashes[ $idx ];
			$trans = isset( $translated_batch[ $idx ] ) && '' !== trim( (string) $translated_batch[ $idx ] )
			? (string) $translated_batch[ $idx ]
			: (string) $strings_array[ $idx ];

			// Decode Unicode escapes.
			if ( $can_decode_unicode && false !== strpos( $trans, '\u' ) ) {
				$trans = Dom_Filter::decode_unicode_escapes( $trans );
			}

			// Restore protected hyphens.
			$trans = str_replace( '[TS_HYPEN_PROTECTED]', '-', $trans );

			// Save translation to cache.
			if ( $should_cache && '' !== trim( $trans ) && md5( $trans ) !== $hash ) {
				Hashing_Db::save_translation_result( $hash, $target_lang, $trans );
			}

			$results[ $idx ] = array(
				'translated' => $trans,
				'cached'     => false,
				'hash'       => $hash,
			);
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
		$no_cache_providers = array( 'gemini', 'openai' );
		return in_array( $provider, $no_cache_providers, true );
	}

	/**
	 * Provider batch translation dispatcher preserving array indices.
	 *
	 * @param array  $texts Array of string indexed by key/integer [ 0 => '...', 1 => '...' ].
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param string $provider AI provider ID.
	 * @param array  $settings Settings array.
	 * @return array|WP_Error Array of translated strings with identical keys [ 0 => '...', 1 => '...' ]
	 */
	public static function execute_provider_batch_translation( array $texts, string $source_lang, string $target_lang, string $provider, array $settings ) {
		if ( empty( $texts ) ) {
			return array();
		}

		$bridge_settings                = $settings;
		$bridge_settings['source_lang'] = $source_lang;
		$bridge_settings['target_lang'] = $target_lang;
		$model                          = '';
		if ( 'openai' === $provider ) {
			$model = $settings['openai_model'] ?? 'gpt-4o-mini';
		} elseif ( 'gemini' === $provider ) {
			$model = $settings['gemini_model'] ?? 'gemini-3.5-flash-lite';
		}

			$batch_size  = ! empty( $settings['batch_size'] ) ? max( 1, (int) $settings['batch_size'] ) : 25;
			$chunks      = array_chunk( $texts, $batch_size, true );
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
			$saved    = get_option( 'translatesense_settings', array() );
			$settings = is_array( $saved ) ? $saved : array();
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
	 * Build standardized prompt for batch string translation.
	 *
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param array  $values_seq Values sequence.
	 * @param array  $settings Settings array.
	 * @return string
	 */
	public static function build_batch_translation_prompt( string $source_lang, string $target_lang, array $values_seq, array $settings = array() ): string {
		$template = self::get_prompt( $settings );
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
			$post_name           = get_post_field( 'post_name', $post_id );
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
