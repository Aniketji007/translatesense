<?php
/**
 * Polylang existing strings translation integration.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Integrations\Polylang;

use TranslateSense\Includes\Admin\Admin_Menu;
use TranslateSense\Includes\AI\Ai_Connector_Bridge;
use TranslateSense\Includes\Bulk\Bulk_Translate;
use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Translation\Translate;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrates TranslateSense AI translation into Polylang's Strings Translations screen.
 */
class Polylang_Strings {

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Check whether the current admin hook is Polylang's strings translations screen.
	 *
	 * @param mixed $hook Current admin page hook suffix.
	 * @return bool
	 */
	private static function is_strings_screen( $hook ): bool {
		if ( ! Polylang_Bridge::is_polylang_active() ) {
			return false;
		}

		if ( class_exists( '\PLL_Admin_Base' ) && method_exists( '\PLL_Admin_Base', 'get_screen_id' ) ) {
			if ( \PLL_Admin_Base::get_screen_id( 'strings' ) === (string) $hook ) {
				return true;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 'mlang_strings' === $page;
	}

	/**
	 * Get language objects the current user is allowed to translate in Polylang.
	 *
	 * @return array
	 */
	public static function get_allowed_translator_languages(): array {
		if ( ! Polylang_Bridge::is_polylang_active() || ! function_exists( 'PLL' ) ) {
			return array();
		}

		$pll = PLL();
		if ( ! is_object( $pll ) || empty( $pll->model->languages ) ) {
			return array();
		}

		$languages = $pll->model->languages->filter( 'translator' )->get_list();
		return is_array( $languages ) ? $languages : array();
	}

	/**
	 * Get language slugs the current user is allowed to translate in Polylang.
	 *
	 * @return string[]
	 */
	public static function get_allowed_translator_language_slugs(): array {
		$slugs = array();
		foreach ( self::get_allowed_translator_languages() as $language ) {
			if ( is_object( $language ) && ! empty( $language->slug ) ) {
				$slugs[] = (string) $language->slug;
			}
		}
		return $slugs;
	}

	/**
	 * Enqueue TranslateSense assets on Polylang's Strings Translations admin page.
	 *
	 * @param mixed $hook Current admin hook suffix.
	 */
	public static function enqueue_assets( $hook ): void {
		if ( ! self::is_strings_screen( $hook ) ) {
			return;
		}

		if ( empty( self::get_allowed_translator_language_slugs() ) ) {
			return;
		}

		$settings         = Utils::settings()->get_settings();
		$enable_providers = Utils::get_enabled_providers();
		$active_providers = array();

		if ( class_exists( Ai_Connector_Bridge::class ) ) {
			$active_providers = Ai_Connector_Bridge::get_instance()->get_active_providers();
			foreach ( $active_providers as $key => $value ) {
				if ( ! in_array( $key, $enable_providers, true ) ) {
					unset( $active_providers[ $key ] );
				}
			}
		}

		$asset_file = TRANSLATESENSE_PLUGIN_DIR . 'assets/build/pll-strings/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: array(
				'dependencies' => array( 'react', 'wp-element' ),
				'version'      => TRANSLATESENSE_VERSION,
			);

		wp_enqueue_style(
			'translatesense-common',
			TRANSLATESENSE_PLUGIN_URL . 'assets/css/common' . sanitize_text_field( TRANSLATESENSE_ASSETS_EXT ) . '.css',
			array(),
			TRANSLATESENSE_VERSION
		);

		wp_enqueue_style(
			'translatesense-pll-strings',
			TRANSLATESENSE_PLUGIN_URL . 'assets/build/pll-strings/index.css',
			array( 'translatesense-common' ),
			$asset['version']
		);

		Bulk_Translate::enqueue_provider_scripts( $enable_providers );

		wp_enqueue_script(
			'translatesense-pll-strings',
			esc_url( TRANSLATESENSE_PLUGIN_URL . 'assets/build/pll-strings/index.js' ),
			array_merge( array( 'translatesense-providers' ), $asset['dependencies'] ),
			$asset['version'],
			true
		);
		wp_set_script_translations( 'translatesense-pll-strings', 'translatesense', TRANSLATESENSE_PLUGIN_DIR . 'languages' );

		// Use TranslateSenseBulkData so existing provider scripts and API client reuse it directly.
		wp_localize_script(
			'translatesense-pll-strings',
			'TranslateSenseBulkData',
			array(
				'type'                      => 'pll_strings',
				'restUrl'                   => esc_url_raw( rest_url( 'translatesense/v1/' ) ),
				'nonce'                     => wp_create_nonce( 'wp_rest' ),
				'polylangActive'            => true,
				'isCustomFieldsSyncEnabled' => false,
				'defaultLanguage'           => Polylang_Bridge::get_default_language(),
				'languages'                 => Polylang_Bridge::get_languages(),
				'allowedLanguages'          => self::get_allowed_translator_language_slugs(),
				'defaultProvider'           => $settings['provider'] ?? '',
				'enabledProviders'          => $active_providers,
				'pluginUrl'                 => TRANSLATESENSE_PLUGIN_URL,
				'docsUrl'                   => defined( 'TRANSLATESENSE_DOCS_URL' ) ? TRANSLATESENSE_DOCS_URL : 'https://docs.dragwyb.com/',
				'settingsUrl'               => Admin_Menu::get_dashboard_url( 'settings' ),
				'connectorsUrl'             => admin_url( 'options-connectors.php' ),
				'hasOpenAiKey'              => ! empty( $settings['openai_api_key'] ),
				'hasGeminiKey'              => ! empty( $settings['gemini_api_key'] ),
			)
		);
	}

	/**
	 * Supported string retrieval scopes.
	 *
	 * @var string[]
	 */
	const SUPPORTED_SCOPES = array(
		'all',
		'missing_all',
		'current_page',
		'missing_current_page',
	);

	/**
	 * Filter, sort, and paginate registered strings to mirror Polylang's PLL_Table_String::prepare_items().
	 *
	 * @param array $registered  All registered Polylang strings.
	 * @param array $page_params Query params from the current strings admin URL (group, s, orderby, order, paged).
	 * @param array $mo_by_lang  Imported PLL_MO instances keyed by language slug.
	 * @return array
	 */
	private static function get_current_page_candidates( array $registered, array $page_params, array $mo_by_lang ): array {
		$data = $registered;

		$group = isset( $page_params['group'] ) ? sanitize_text_field( (string) $page_params['group'] ) : '';
		if ( '' !== $group && '-1' !== $group ) {
			$data = wp_list_filter( $data, array( 'context' => $group ) );
		}

		$search = isset( $page_params['s'] ) ? trim( sanitize_text_field( (string) $page_params['s'] ) ) : '';
		if ( '' !== $search ) {
			$matched_translations = array();
			foreach ( $mo_by_lang as $mo ) {
				foreach ( wp_list_pluck( $mo->entries, 'translations' ) as $orig => $trans ) {
					if ( isset( $trans[0] ) && false !== stripos( (string) $trans[0], $search ) ) {
						$matched_translations[ $orig ] = true;
					}
				}
			}

			foreach ( $data as $key => $row ) {
				$name   = isset( $row['name'] ) ? (string) $row['name'] : '';
				$string = isset( $row['string'] ) ? (string) $row['string'] : '';
				if ( false === stripos( $name, $search ) && false === stripos( $string, $search ) && ! isset( $matched_translations[ $string ] ) ) {
					unset( $data[ $key ] );
				}
			}
		}

		$orderby = isset( $page_params['orderby'] ) ? sanitize_key( (string) $page_params['orderby'] ) : '';
		$order   = ( isset( $page_params['order'] ) && 'desc' === strtolower( (string) $page_params['order'] ) ) ? 'desc' : 'asc';
		if ( in_array( $orderby, array( 'string', 'name', 'context' ), true ) ) {
			uasort(
				$data,
				static function ( $a, $b ) use ( $orderby, $order ): int {
					$cmp = strcmp( (string) ( $a[ $orderby ] ?? '' ), (string) ( $b[ $orderby ] ?? '' ) );
					return 'asc' === $order ? $cmp : -$cmp;
				}
			);
		}

		$per_page = (int) get_user_meta( get_current_user_id(), 'pll_strings_per_page', true );
		if ( $per_page < 1 ) {
			$per_page = 20;
		}
		$paged = isset( $page_params['paged'] ) ? max( 1, absint( $page_params['paged'] ) ) : 1;

		return array_slice( $data, ( $paged - 1 ) * $per_page, $per_page, true );
	}

	/**
	 * Retrieve registered Polylang strings and existing translations for the requested scope.
	 *
	 * Loads PLL_MO only for selected target languages and evaluates missing translations
	 * independently for each (string_key, target_language) pair.
	 *
	 * @param string   $scope            One of: all, missing_all, current_page, missing_current_page.
	 * @param string[] $target_languages Selected target language slugs.
	 * @param string[] $string_keys      Optional explicit Polylang string keys for current-page scopes.
	 * @param array    $page_params      Optional current-page query params (group, s, orderby, order, paged).
	 * @return array|WP_Error
	 */
	public static function retrieve_strings( string $scope, array $target_languages, array $string_keys = array(), array $page_params = array() ) {
		if ( ! class_exists( '\PLL_Admin_Strings' ) || ! class_exists( '\PLL_MO' ) ) {
			return new WP_Error(
				'polylang_unavailable',
				__( 'Polylang string translation API is unavailable.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		if ( ! in_array( $scope, self::SUPPORTED_SCOPES, true ) ) {
			return new WP_Error(
				'invalid_scope',
				__( 'Invalid string translation scope.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$allowed_objects = self::get_allowed_translator_languages();
		$allowed_by_slug = array();
		foreach ( $allowed_objects as $lang_obj ) {
			if ( is_object( $lang_obj ) && ! empty( $lang_obj->slug ) ) {
				$allowed_by_slug[ (string) $lang_obj->slug ] = $lang_obj;
			}
		}

		$selected_langs = array();
		foreach ( $target_languages as $raw_slug ) {
			$slug = sanitize_key( (string) $raw_slug );
			if ( '' !== $slug && isset( $allowed_by_slug[ $slug ] ) && ! isset( $selected_langs[ $slug ] ) ) {
				$selected_langs[ $slug ] = $allowed_by_slug[ $slug ];
			}
		}

		if ( empty( $selected_langs ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'No permitted target languages were selected.', 'translatesense' ),
				array( 'status' => 403 )
			);
		}

		$registered      = \PLL_Admin_Strings::get_strings();
		$is_current_page = ( 'current_page' === $scope || 'missing_current_page' === $scope );
		$is_missing_only = ( 'missing_all' === $scope || 'missing_current_page' === $scope );
		$lang_slugs      = array_keys( $selected_langs );

		// Import each selected target language's MO data once.
		$mo_by_lang = array();
		foreach ( $selected_langs as $slug => $lang_obj ) {
			$mo = new \PLL_MO();
			$mo->import_from_db( $lang_obj );
			$mo_by_lang[ $slug ] = $mo;
		}

		// Build candidate map from explicit keys, backend page params, or all registered strings.
		$candidates = array();
		if ( $is_current_page ) {
			if ( ! empty( $string_keys ) ) {
				foreach ( $string_keys as $raw_key ) {
					$key = sanitize_key( (string) $raw_key );
					if ( '' !== $key && isset( $registered[ $key ] ) && ! isset( $candidates[ $key ] ) ) {
						$candidates[ $key ] = $registered[ $key ];
					}
				}
			} else {
				$candidates = self::get_current_page_candidates( $registered, $page_params, $mo_by_lang );
			}
		} else {
			$candidates = $registered;
		}

		$strings_out   = array();
		$languages_out = array();
		$meta_out      = array();
		$missing_pairs = 0;

		foreach ( $lang_slugs as $slug ) {
			$languages_out[ $slug ] = array();
		}

		foreach ( $candidates as $key => $entry ) {
			$original = isset( $entry['string'] ) ? (string) $entry['string'] : '';
			if ( '' === trim( $original ) ) {
				continue;
			}

			$row_translations = array();
			$has_missing      = false;
			$row_missing      = 0;

			foreach ( $lang_slugs as $slug ) {
				$existing                  = (string) $mo_by_lang[ $slug ]->translate_if_any( $original );
				$row_translations[ $slug ] = $existing;
				if ( '' === trim( $existing ) ) {
					$has_missing = true;
					++$row_missing;
				}
			}

			if ( $is_missing_only && ! $has_missing ) {
				continue;
			}

			$strings_out[ $key ] = $original;
			$meta_out[ $key ]    = array(
				'name'      => isset( $entry['name'] ) ? (string) $entry['name'] : '',
				'context'   => isset( $entry['context'] ) ? (string) $entry['context'] : '',
				'multiline' => ! empty( $entry['multiline'] ),
			);

			foreach ( $lang_slugs as $slug ) {
				$languages_out[ $slug ][ $key ] = $row_translations[ $slug ];
			}

			$missing_pairs += $row_missing;
		}

		return array(
			'scope'         => $scope,
			'strings'       => $strings_out,
			'languages'     => $languages_out,
			'meta'          => $meta_out,
			'total_strings' => count( $strings_out ),
			'missing_pairs' => $missing_pairs,
		);
	}

	/**
	 * Translate registered Polylang strings by key using TranslateSense's existing batch engine.
	 *
	 * @param string[] $keys        Polylang string registry keys (md5 hashes).
	 * @param string   $source_lang Source language slug.
	 * @param string   $target_lang Target language slug.
	 * @param string   $provider    Server AI provider slug.
	 * @return array|WP_Error
	 */
	public static function translate_strings( array $keys, string $source_lang, string $target_lang, string $provider ) {
		if ( ! class_exists( '\PLL_Admin_Strings' ) ) {
			return new WP_Error(
				'polylang_unavailable',
				__( 'Polylang string translation API is unavailable.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$provider       = Utils::normalize_provider( $provider );
		$provider_check = Utils::validate_enabled_provider( $provider, Utils::SERVER_PROVIDERS );
		if ( is_wp_error( $provider_check ) ) {
			return $provider_check;
		}

		$registered = \PLL_Admin_Strings::get_strings();
		$results    = array();
		$to_send    = array();
		$key_map    = array();

		foreach ( $keys as $raw_key ) {
			$key = sanitize_key( (string) $raw_key );
			if ( '' === $key || ! isset( $registered[ $key ] ) ) {
				$results[ $key ] = array(
					'translated' => '',
					'cached'     => false,
					'error'      => __( 'Registered Polylang string not found.', 'translatesense' ),
				);
				continue;
			}

			$original = (string) ( $registered[ $key ]['string'] ?? '' );
			if ( '' === trim( $original ) ) {
				$results[ $key ] = array(
					'translated' => $original,
					'cached'     => true,
				);
				continue;
			}

			$key_map[] = $key;
			$to_send[] = $original;
		}

		if ( empty( $to_send ) ) {
			return array( 'results' => $results );
		}

		$batch_results = Translate::translate_batch(
			$to_send,
			$source_lang,
			$target_lang,
			array( 'provider' => $provider )
		);

		if ( is_wp_error( $batch_results ) ) {
			return $batch_results;
		}

		foreach ( $key_map as $idx => $key ) {
			$entry = $batch_results[ $idx ] ?? null;
			if ( is_array( $entry ) && isset( $entry['translated'] ) && '' !== trim( (string) $entry['translated'] ) ) {
				$results[ $key ] = array(
					'translated' => (string) $entry['translated'],
					'cached'     => ! empty( $entry['cached'] ),
				);
			} else {
				$results[ $key ] = array(
					'translated' => '',
					'cached'     => false,
					'error'      => __( 'Translation missing or empty.', 'translatesense' ),
				);
			}
		}

		return array( 'results' => $results );
	}

	/**
	 * Save edited Polylang string translations via Polylang's supported PLL_MO API.
	 * Returns individual success/failure results per (language, string_key).
	 *
	 * @param array $translations Map of language_slug => [ string_key => translated_value ].
	 * @return array|WP_Error
	 */
	public static function save_translations( array $translations ) {
		if ( ! class_exists( '\PLL_Admin_Strings' ) || ! class_exists( '\PLL_MO' ) ) {
			return new WP_Error(
				'polylang_unavailable',
				__( 'Polylang string translation API is unavailable.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$registered      = \PLL_Admin_Strings::get_strings();
		$allowed_objects = self::get_allowed_translator_languages();
		$allowed_by_slug = array();
		foreach ( $allowed_objects as $lang_obj ) {
			if ( is_object( $lang_obj ) && ! empty( $lang_obj->slug ) ) {
				$allowed_by_slug[ (string) $lang_obj->slug ] = $lang_obj;
			}
		}

		$saved_count  = 0;
		$failed_count = 0;
		$results      = array();
		$any_saved    = false;

		foreach ( $translations as $raw_slug => $lang_entries ) {
			$slug = sanitize_key( (string) $raw_slug );
			if ( '' === $slug || ! is_array( $lang_entries ) ) {
				continue;
			}

			$results[ $slug ] = array();

			if ( ! isset( $allowed_by_slug[ $slug ] ) ) {
				foreach ( array_keys( $lang_entries ) as $raw_key ) {
					$key                      = sanitize_key( (string) $raw_key );
					$results[ $slug ][ $key ] = array(
						'success' => false,
						'error'   => __( 'You are not allowed to save translations for this language.', 'translatesense' ),
					);
					++$failed_count;
				}
				continue;
			}

			$mo = new \PLL_MO();
			$mo->import_from_db( $allowed_by_slug[ $slug ] );
			$lang_saved = 0;

			foreach ( $lang_entries as $raw_key => $raw_value ) {
				$key = sanitize_key( (string) $raw_key );

				if ( '' === $key || ! isset( $registered[ $key ] ) ) {
					$results[ $slug ][ $key ] = array(
						'success' => false,
						'error'   => __( 'Registered Polylang string not found.', 'translatesense' ),
					);
					++$failed_count;
					continue;
				}

				if ( ! is_scalar( $raw_value ) ) {
					$results[ $slug ][ $key ] = array(
						'success' => false,
						'error'   => __( 'Invalid translation value.', 'translatesense' ),
					);
					++$failed_count;
					continue;
				}

				$entry       = $registered[ $key ];
				$translation = trim( (string) $raw_value );
				$previous    = (string) $mo->translate_if_any( $entry['string'] );

				/** This filter is documented in Polylang (table-string.php). */
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Invoking Polylang's native sanitization filter.
				$translation = apply_filters( 'pll_sanitize_string_translation', $translation, $entry['name'], $entry['context'], $entry['string'], $previous );

				$mo->add_entry(
					$mo->make_entry(
						$entry['string'],
						$translation
					)
				);

				$results[ $slug ][ $key ] = array(
					'success' => true,
					'value'   => (string) $translation,
				);
				++$lang_saved;
			}

			if ( $lang_saved > 0 ) {
				$mo->export_to_db( $allowed_by_slug[ $slug ] );
				$saved_count += $lang_saved;
				$any_saved    = true;
			}
		}

		if ( $any_saved ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Invoking Polylang's native post-save action.
			do_action( 'pll_save_strings_translations' );
		}

		return array(
			'saved_count'  => $saved_count,
			'failed_count' => $failed_count,
			'results'      => $results,
		);
	}
}
