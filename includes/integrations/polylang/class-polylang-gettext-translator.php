<?php
/**
 * Domain-scoped WordPress gettext compatibility layer for Polylang string translations.
 *
 * One shared translation engine with two independent initialization paths:
 * - Frontend: `pll_language_defined` (priority 99)
 * - Admin:    `init` (priority 1), gated by TranslateSense settings
 *
 * Intercepts gettext filters only for text domains that have strings registered
 * via TranslateSense String Discovery, never intercepts WordPress core ('default'),
 * and always falls back to WordPress's original translation when Polylang has no
 * matching entry.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Integrations\Polylang;

use TranslateSense\Includes\Helper\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared request-local gettext compatibility engine for frontend and admin requests.
 */
class Polylang_Gettext_Translator {

	/**
	 * Active language slug currently loaded in the adapter.
	 *
	 * @var string
	 */
	private static $active_slug = '';

	/**
	 * Isolated Polylang translation adapter instance.
	 *
	 * @var Polylang_Translation_Adapter|null
	 */
	private static $adapter = null;

	/**
	 * O(1) allowlist of enabled text domains derived from registered discovered strings.
	 *
	 * @var array<string, bool>
	 */
	private static $allowed_domains = array();

	/**
	 * Request-local in-memory lookup cache keyed by language, type, domain, context, and text.
	 *
	 * @var array<string, string>
	 */
	private static $cache = array();

	/**
	 * Request-local cache for localized JS Jed JSON payloads keyed by language and domain.
	 *
	 * @var array<string, string|false>
	 */
	private static $js_cache = array();

	/**
	 * Whether the gettext filters have already been registered for this request.
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Re-entrancy guard to prevent recursive gettext interception.
	 *
	 * @var bool
	 */
	private static $in_lookup = false;

	/**
	 * Register both independent frontend and admin lifecycle hooks.
	 */
	public static function init(): void {
		add_action( 'pll_language_defined', array( __CLASS__, 'on_language_defined' ), 99, 2 );
		add_action( 'init', array( __CLASS__, 'on_admin_init' ), 1 );
	}

	/**
	 * Frontend initialization via Polylang's `pll_language_defined` hook.
	 *
	 * Skips when running in admin or under Polylang's admin implementation.
	 *
	 * @param mixed $slug     Polylang language slug.
	 * @param mixed $language Expected PLL_Language instance.
	 */
	public static function on_language_defined( $slug, $language ): void {
		if ( is_admin() || Polylang_Translation_Adapter::is_admin_instance() ) {
			return;
		}

		$settings = Utils::settings()->get_settings(
			array( 'frontend_string_translation' )
		);

		if ( array_key_exists( 'frontend_string_translation', $settings ) && empty( $settings['frontend_string_translation'] ) ) {
			return;
		}

		$slug = is_string( $slug ) ? sanitize_key( $slug ) : '';
		if ( '' === $slug ) {
			return;
		}

		self::boot( $slug, $language );
	}

	/**
	 * Admin initialization via `init` at priority 1 (TTfP architecture).
	 *
	 * Does not modify Polylang's content language or post editing state.
	 */
	public static function on_admin_init(): void {
		if ( ! is_admin() || ! Polylang_Bridge::is_polylang_active() || ! Polylang_Translation_Adapter::is_admin_instance() ) {
			return;
		}

		$settings = Utils::settings()->get_settings(
			array( 'admin_string_translation' )
		);

		if ( array_key_exists( 'admin_string_translation', $settings ) && empty( $settings['admin_string_translation'] ) ) {
			return;
		}

		$mode     = 'default';
		$language = self::resolve_admin_language( $mode );
		$slug     = Polylang_Translation_Adapter::get_language_slug( $language );

		if ( '' === $slug ) {
			return;
		}

		self::boot( $slug, $language );
	}

	/**
	 * Resolve the Polylang language object for admin string translation according to mode:
	 * - 'default': pll_default_language()
	 *
	 * @param string $mode One of: default, content.
	 * @return object|null PLL_Language instance or null when unavailable.
	 */
	public static function resolve_admin_language( string $mode ) {
		$language = null;

		if ( null === $language ) {
			$language = Polylang_Translation_Adapter::get_current_language();
		}

		return $language;
	}

	/**
	 * Boot or switch the shared request-local translator for a Polylang language.
	 *
	 * Uses a shared guard so frontend and admin paths never register duplicate filters.
	 *
	 * @param string $slug     Validated language slug.
	 * @param mixed  $language Expected PLL_Language instance.
	 * @return bool True if active and hooked.
	 */
	public static function boot( string $slug, $language ): bool {
		if ( self::$active_slug === $slug && self::$hooked && null !== self::$adapter ) {
			return true;
		}

		$domains = self::load_allowed_domains();
		if ( empty( $domains ) ) {
			return false;
		}

		$adapter = new Polylang_Translation_Adapter();
		if ( ! $adapter->load( $language ) ) {
			return false;
		}

		self::$active_slug     = $slug;
		self::$adapter         = $adapter;
		self::$allowed_domains = $domains;
		self::$cache           = array();
		self::$js_cache        = array();

		if ( ! self::$hooked ) {
			add_filter( 'gettext', array( __CLASS__, 'translate_gettext' ), 99, 3 );
			add_filter( 'gettext_with_context', array( __CLASS__, 'translate_gettext_with_context' ), 99, 4 );
			add_filter( 'ngettext', array( __CLASS__, 'translate_ngettext' ), 99, 5 );
			add_filter( 'ngettext_with_context', array( __CLASS__, 'translate_ngettext_with_context' ), 99, 6 );
			add_filter( 'pre_load_script_translations', array( __CLASS__, 'filter_script_translations' ), 10, 4 );
			self::$hooked = true;
		}

		return true;
	}

	/**
	 * Build the allowed text-domain map using ONLY the lightweight domain registry option.
	 *
	 * Never loads or deserializes the main discovered strings option.
	 * Explicitly excludes WordPress core ('default') and empty domains (ID 0).
	 *
	 * @return array<string, bool>
	 */
	private static function load_allowed_domains(): array {
		return Polylang_String_Registry::get_allowed_domains();
	}

	/**
	 * Check whether a text domain is allowed for interception (excludes WP core).
	 *
	 * @param mixed $domain Text domain passed to gettext.
	 * @return bool
	 */
	private static function is_allowed_domain( $domain ): bool {
		return is_string( $domain )
			&& '' !== $domain
			&& 'default' !== $domain
			&& isset( self::$allowed_domains[ $domain ] );
	}

	/**
	 * Filter WordPress singular `gettext` lookups for enabled text domains only.
	 *
	 * @param string $translation Existing WordPress translation.
	 * @param string $text        Original singular source string.
	 * @param string $domain      Text domain passed to gettext.
	 * @return string
	 */
	public static function translate_gettext( $translation, $text, $domain ) {
		if ( self::$in_lookup || null === self::$adapter || ! self::is_allowed_domain( $domain ) ) {
			return $translation;
		}

		if ( ! is_string( $text ) || '' === $text ) {
			return $translation;
		}

		$cache_key = self::$active_slug . "\0g\0" . $domain . "\0" . $text;
		if ( array_key_exists( $cache_key, self::$cache ) ) {
			$cached = self::$cache[ $cache_key ];
			return '' !== $cached ? $cached : $translation;
		}

		self::$in_lookup = true;
		$translated      = self::$adapter->translate( $text );
		self::$in_lookup = false;

		self::$cache[ $cache_key ] = $translated;

		return '' !== $translated ? $translated : $translation;
	}

	/**
	 * Filter WordPress `gettext_with_context` (`_x`, `_ex`) preserving context identity.
	 *
	 * @param string $translation Existing WordPress translation.
	 * @param string $text        Original singular source string.
	 * @param string $context     Gettext context.
	 * @param string $domain      Text domain passed to gettext.
	 * @return string
	 */
	public static function translate_gettext_with_context( $translation, $text, $context, $domain ) {
		if ( self::$in_lookup || null === self::$adapter || ! self::is_allowed_domain( $domain ) ) {
			return $translation;
		}

		if ( ! is_string( $text ) || '' === $text || ! is_string( $context ) ) {
			return $translation;
		}

		$cache_key = self::$active_slug . "\0gc\0" . $domain . "\0" . $context . "\0" . $text;
		if ( array_key_exists( $cache_key, self::$cache ) ) {
			$cached = self::$cache[ $cache_key ];
			return '' !== $cached ? $cached : $translation;
		}

		self::$in_lookup = true;
		$translated      = self::$adapter->translate_with_context( $text, $context );
		self::$in_lookup = false;

		self::$cache[ $cache_key ] = $translated;

		return '' !== $translated ? $translated : $translation;
	}

	/**
	 * Filter WordPress `ngettext` (`_n`) without flattening plurals into singular strings.
	 *
	 * @param string $translation Existing WordPress translation.
	 * @param string $single      Singular source string.
	 * @param string $plural      Plural source string.
	 * @param int    $number      Item count.
	 * @param string $domain      Text domain passed to gettext.
	 * @return string
	 */
	public static function translate_ngettext( $translation, $single, $plural, $number, $domain ) {
		if ( self::$in_lookup || null === self::$adapter || ! self::is_allowed_domain( $domain ) ) {
			return $translation;
		}

		if ( ! is_string( $single ) || '' === $single || ! is_string( $plural ) ) {
			return $translation;
		}

		$count     = (int) $number;
		$cache_key = self::$active_slug . "\0n\0" . $domain . "\0" . $count . "\0" . $single . "\0" . $plural;
		if ( array_key_exists( $cache_key, self::$cache ) ) {
			$cached = self::$cache[ $cache_key ];
			return '' !== $cached ? $cached : $translation;
		}

		self::$in_lookup = true;
		$translated      = self::$adapter->translate_plural( $single, $plural, $count );
		self::$in_lookup = false;

		self::$cache[ $cache_key ] = $translated;

		return '' !== $translated ? $translated : $translation;
	}

	/**
	 * Filter WordPress `ngettext_with_context` (`_nx`) preserving both context and plural form.
	 *
	 * @param string $translation Existing WordPress translation.
	 * @param string $single      Singular source string.
	 * @param string $plural      Plural source string.
	 * @param int    $number      Item count.
	 * @param string $context     Gettext context.
	 * @param string $domain      Text domain passed to gettext.
	 * @return string
	 */
	public static function translate_ngettext_with_context( $translation, $single, $plural, $number, $context, $domain ) {
		if ( self::$in_lookup || null === self::$adapter || ! self::is_allowed_domain( $domain ) ) {
			return $translation;
		}

		if ( ! is_string( $single ) || '' === $single || ! is_string( $plural ) || ! is_string( $context ) ) {
			return $translation;
		}

		$count     = (int) $number;
		$cache_key = self::$active_slug . "\0nc\0" . $domain . "\0" . $context . "\0" . $count . "\0" . $single . "\0" . $plural;
		if ( array_key_exists( $cache_key, self::$cache ) ) {
			$cached = self::$cache[ $cache_key ];
			return '' !== $cached ? $cached : $translation;
		}

		self::$in_lookup = true;
		$translated      = self::$adapter->translate_plural( $single, $plural, $count, $context );
		self::$in_lookup = false;

		self::$cache[ $cache_key ] = $translated;

		return '' !== $translated ? $translated : $translation;
	}

	/**
	 * Supply Polylang-translated JavaScript strings to WordPress via `pre_load_script_translations`.
	 *
	 * Returns a Jed-format JSON string containing only JS-origin strings belonging to `$domain`
	 * (merging onto `$file` when a readable JSON file already exists). Returns the original
	 * `$translations` (null) when the domain is not allowed or has no saved JS translations.
	 *
	 * @param string|false|null $translations Pre-filtered JSON translation string. Default null.
	 * @param string|false      $file         Path to the translation JSON file or false.
	 * @param string            $handle       Registered script handle.
	 * @param string            $domain       Text domain passed to wp_set_script_translations().
	 * @return string|false|null
	 */
	public static function filter_script_translations( $translations, $file, $handle, $domain ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Required by filter signature.
		if ( null !== $translations || self::$in_lookup || null === self::$adapter || ! self::is_allowed_domain( $domain ) ) {
			return $translations;
		}

		$cache_key = self::$active_slug . "\0" . $domain . "\0" . ( is_string( $file ) ? $file : '' );
		if ( array_key_exists( $cache_key, self::$js_cache ) ) {
			return false === self::$js_cache[ $cache_key ] ? $translations : self::$js_cache[ $cache_key ];
		}

		$domain_cache_key = self::$active_slug . "\0" . $domain;
		if ( ! isset( self::$js_cache[ $domain_cache_key ] ) ) {
			$js_strings = Polylang_String_Registry::get_js_strings_for_domain( $domain );
			if ( empty( $js_strings ) ) {
				self::$js_cache[ $domain_cache_key ] = false;
				self::$js_cache[ $cache_key ]        = false;
				return $translations;
			}

			$messages        = array();
			self::$in_lookup = true;
			try {
				foreach ( $js_strings as $source ) {
					$translated = self::$adapter->translate( $source );
					if ( '' !== $translated ) {
						$messages[ $source ] = array( $translated );
					}
				}
			} finally {
				self::$in_lookup = false;
			}

			if ( empty( $messages ) ) {
				self::$js_cache[ $domain_cache_key ] = false;
				self::$js_cache[ $cache_key ]        = false;
				return $translations;
			}

			$locale = function_exists( 'determine_locale' ) ? determine_locale() : self::$active_slug;
			$jed    = array(
				'translation-revision-date' => '',
				'generator'                 => 'TranslateSense',
				'domain'                    => 'messages',
				'locale_data'               => array(
					'messages' => array(
						'' => array(
							'domain' => 'messages',
							'lang'   => $locale,
						),
					) + $messages,
				),
			);

			self::$js_cache[ $domain_cache_key ] = wp_json_encode( $jed, JSON_UNESCAPED_UNICODE );
		}

		if ( false === self::$js_cache[ $domain_cache_key ] ) {
			self::$js_cache[ $cache_key ] = false;
			return $translations;
		}

		// Merge Polylang overrides on top of an existing readable WP JSON file when present.
		if ( is_string( $file ) && '' !== $file && is_readable( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local WP script translation JSON.
			$existing_raw = file_get_contents( $file );
			$existing     = is_string( $existing_raw ) ? json_decode( $existing_raw, true ) : null;
			$overrides    = json_decode( (string) self::$js_cache[ $domain_cache_key ], true );

			if ( is_array( $existing ) && isset( $existing['locale_data'] ) && is_array( $existing['locale_data'] ) && isset( $overrides['locale_data']['messages'] ) ) {
				$bucket = isset( $existing['locale_data'][ $domain ] ) && is_array( $existing['locale_data'][ $domain ] ) ? $domain : 'messages';
				if ( ! isset( $existing['locale_data'][ $bucket ] ) || ! is_array( $existing['locale_data'][ $bucket ] ) ) {
					$existing['locale_data'][ $bucket ] = array( '' => array( 'domain' => $bucket ) );
				}
				foreach ( $overrides['locale_data']['messages'] as $msg_key => $msg_val ) {
					if ( '' === $msg_key ) {
						continue;
					}
					$existing['locale_data'][ $bucket ][ $msg_key ] = $msg_val;
				}
				$merged                       = wp_json_encode( $existing, JSON_UNESCAPED_UNICODE );
				self::$js_cache[ $cache_key ] = is_string( $merged ) ? $merged : self::$js_cache[ $domain_cache_key ];
				return self::$js_cache[ $cache_key ];
			}
		}

		self::$js_cache[ $cache_key ] = self::$js_cache[ $domain_cache_key ];
		return self::$js_cache[ $cache_key ];
	}
}
