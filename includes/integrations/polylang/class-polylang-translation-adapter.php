<?php
/**
 * Isolated adapter around Polylang's PLL_MO, PLL_Admin_Base, and language model APIs.
 *
 * Keeps Polylang internal class usage in one place so TranslateSense's gettext
 * compatibility engine stays decoupled from Polylang internals.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Integrations\Polylang;

use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves Polylang languages and queries string translations for a single language.
 */
class Polylang_Translation_Adapter {

	/**
	 * Loaded PLL_MO instance for the active language.
	 *
	 * @var object|null
	 */
	private $translator = null;

	/**
	 * Check whether Polylang is running its admin implementation in this request.
	 *
	 * @return bool
	 */
	public static function is_admin_instance(): bool {
		return function_exists( 'PLL' )
			&& class_exists( '\PLL_Admin_Base' )
			&& ( PLL() instanceof \PLL_Admin_Base );
	}

	/**
	 * Resolve a Polylang language object from a language slug or WordPress locale.
	 *
	 * Does not modify Polylang's active or content-editing language state.
	 *
	 * @param string $identifier Language slug (e.g. "hi") or locale (e.g. "hi_IN").
	 * @return object|null PLL_Language instance or null when unavailable.
	 */
	public static function resolve_language( string $identifier ) {
		$identifier = trim( $identifier );
		if ( '' === $identifier || ! preg_match( '/^[a-zA-Z0-9_-]{2,20}$/', $identifier ) ) {
			return null;
		}

		if ( ! class_exists( '\PLL_Language' ) || ! function_exists( 'PLL' ) ) {
			return null;
		}

		$pll = PLL();

		if ( ! is_object( $pll ) || empty( $pll->model ) || ! is_object( $pll->model ) || ( ! method_exists( $pll->model, 'get_language' ) && ! is_callable( array( $pll->model, 'get_language' ) ) ) ) {
			return null;
		}

		$language = $pll->model->get_language( $identifier );
		return ( $language instanceof \PLL_Language ) ? $language : null;
	}

	/**
	 * Return Polylang's current language object.
	 *
	 * @return object|null PLL_Language instance or null when unavailable.
	 */
	public static function get_current_language() {
		$slug = Polylang_Bridge::get_current_language();

		if ( empty( $slug ) ) {
			return null;
		}

		return self::resolve_language( $slug );
	}

	/**
	 * Extract the validated slug string from a PLL_Language object.
	 *
	 * @param mixed $language Candidate language object.
	 * @return string
	 */
	public static function get_language_slug( $language ): string {
		if ( ! class_exists( '\PLL_Language' ) || ! ( $language instanceof \PLL_Language ) ) {
			return '';
		}

		return isset( $language->slug ) && is_string( $language->slug ) ? sanitize_key( $language->slug ) : '';
	}

	/**
	 * Import Polylang string translations for the given language object.
	 *
	 * @param mixed $language Expected PLL_Language instance.
	 * @return bool True when translations loaded successfully.
	 */
	public function load( $language ): bool {
		$this->translator = null;

		if (
			! class_exists( '\PLL_MO' )
			|| ! class_exists( '\PLL_Language' )
			|| ! ( $language instanceof \PLL_Language )
		) {
			return false;
		}

		$translator = new \PLL_MO();
		if ( ! method_exists( $translator, 'import_from_db' ) ) {
			return false;
		}

		$translator->import_from_db( $language );
		$this->translator = $translator;

		return true;
	}

	/**
	 * Return the saved Polylang translation for a singular source string, or empty
	 * string when no translation exists.
	 *
	 * @param string $text Original singular source string.
	 * @return string Translated value or '' when missing.
	 */
	public function translate( string $text ): string {
		if ( null === $this->translator || '' === $text ) {
			return '';
		}

		// Prefer Polylang 3.7+ translate_if_any(), which returns '' when missing.
		if ( method_exists( $this->translator, 'translate_if_any' ) ) {
			$translated = $this->translator->translate_if_any( $text );
			return is_string( $translated ) ? $translated : '';
		}

		if ( method_exists( $this->translator, 'translate' ) ) {
			$translated = $this->translator->translate( $text );
			if ( is_string( $translated ) && '' !== $translated && $translated !== $text ) {
				return $translated;
			}
		}

		return '';
	}

	/**
	 * Attempt a context-preserving translation lookup.
	 *
	 * Note: Polylang's PLL_MO::export_to_db() persists only [ singular, translation ]
	 * without context, so entries saved via Polylang's UI have empty context and will
	 * never match a non-empty context lookup (preserving WordPress fallback safely).
	 *
	 * @param string $text    Original singular source string.
	 * @param string $context Gettext context.
	 * @return string Translated value or '' when no context-matched entry exists.
	 */
	public function translate_with_context( string $text, string $context ): string {
		if ( null === $this->translator || '' === $text ) {
			return '';
		}

		if ( '' === $context ) {
			return $this->translate( $text );
		}

		if ( ! class_exists( '\Translation_Entry' ) || ! method_exists( $this->translator, 'translate_entry' ) ) {
			return '';
		}

		$entry   = new \Translation_Entry(
			array(
				'singular' => $text,
				'context'  => $context,
			)
		);
		$matched = $this->translator->translate_entry( $entry );

		if ( $matched instanceof \Translation_Entry && ! empty( $matched->translations ) && is_string( $matched->translations[0] ) ) {
			return $matched->translations[0];
		}

		return '';
	}

	/**
	 * Attempt a plural-aware (and optional context-aware) translation lookup.
	 *
	 * Note: Polylang's PLL_MO::export_to_db() does not store plural forms, so plural
	 * lookups only return a value when a genuine plural Translation_Entry exists;
	 * otherwise '' is returned so WordPress keeps its original plural translation.
	 *
	 * @param string $single  Singular form.
	 * @param string $plural  Plural form.
	 * @param int    $number  Item count.
	 * @param string $context Optional gettext context.
	 * @return string Translated plural form or '' when unsupported/missing.
	 */
	public function translate_plural( string $single, string $plural, int $number, string $context = '' ): string {
		if ( null === $this->translator || '' === $single ) {
			return '';
		}

		if ( ! class_exists( '\Translation_Entry' ) || ! method_exists( $this->translator, 'translate_entry' ) || ! method_exists( $this->translator, 'select_plural_form' ) ) {
			return '';
		}

		$args = array(
			'singular' => $single,
			'plural'   => $plural,
		);
		if ( '' !== $context ) {
			$args['context'] = $context;
		}

		$entry   = new \Translation_Entry( $args );
		$matched = $this->translator->translate_entry( $entry );

		if ( ! ( $matched instanceof \Translation_Entry ) || empty( $matched->is_plural ) || empty( $matched->translations ) ) {
			return '';
		}

		$index = (int) $this->translator->select_plural_form( $number );
		if ( isset( $matched->translations[ $index ] ) && is_string( $matched->translations[ $index ] ) && '' !== $matched->translations[ $index ] ) {
			return $matched->translations[ $index ];
		}

		return '';
	}
}
