<?php
/**
 * Dedicated settings manager for TranslateSense main plugin options.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Centralizes database reads, writes, caching, and migrations for `translatesense_settings`.
 */
class Settings {

	/**
	 * Main WordPress option name.
	 *
	 * @var string
	 */
	const OPTION_NAME = 'translatesense_settings';

	/**
	 * Internal schema version key stored inside the settings option.
	 *
	 * @var string
	 */
	const VERSION_KEY = '_setting_version';

	/**
	 * Singleton instance.
	 *
	 * @var Settings|null
	 */
	private static $instance = null;

	/**
	 * Current settings schema version.
	 *
	 * @var string
	 */
	private $settings_version = '1.1.0';

	/**
	 * In-memory cache of the complete settings array.
	 *
	 * @var array|null
	 */
	private $settings = null;

	/**
	 * Return the single shared Settings instance.
	 *
	 * @return Settings
	 */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Return default plugin settings including the current schema version.
	 *
	 * @return array
	 */
	private function get_defaults(): array {
		return array(
			self::VERSION_KEY             => $this->settings_version,
			'provider'                    => 'openai',
			'enabled_providers'           => Utils::get_default_enabled_providers_map(),
			'openai_api_key'              => '',
			'openai_model'                => 'gpt-4o-mini',
			'gemini_api_key'              => '',
			'gemini_model'                => 'gemini-3.5-flash-lite',
			'deepseek_api_key'            => '',
			'deepseek_model'              => 'deepseek-chat',
			'claude_model'                => '',
			'auto_translate_save'         => false,
			'response_timeout'            => 60,
			'max_tokens'                  => 500,
			'temperature'                 => 0.2,
			'translation_context'         => '',
			'slug_translation'            => 'slug_translate',
			'post_status'                 => 'draft',
			'enable_string_translation'   => true,
			'admin_string_translation'    => false,
			'frontend_string_translation' => false,
			'menu_sync'                   => false,
		);
	}

	/**
	 * Retrieve all settings or only the requested keys.
	 *
	 * Loads from the database once per instance and migrates when the saved version differs.
	 *
	 * @param array $keys Optional list of setting keys to return.
	 * @return array
	 */
	public function get_settings( $keys = array() ): array {
		if ( null === $this->settings && function_exists( 'get_option' ) ) {
			$saved = get_option( self::OPTION_NAME, false );

			if ( ! is_array( $saved ) ) {
				$defaults = $this->get_defaults();
				update_option( self::OPTION_NAME, $defaults );
				$this->settings = $defaults;
			} else {
				$saved_version = isset( $saved[ self::VERSION_KEY ] ) ? (string) $saved[ self::VERSION_KEY ] : '';
				if ( $saved_version !== $this->settings_version ) {
					$saved = $this->migration_settings( $saved );
				}
				$this->settings = $saved;
			}
		}

		if ( empty( $keys ) || ! is_array( $keys ) ) {
			return $this->settings;
		}

		$valid_keys = array_filter(
			$keys,
			static function ( $key ): bool {
				return is_string( $key ) || is_int( $key );
			}
		);

		return array_intersect_key( $this->settings, array_flip( $valid_keys ) );
	}

	/**
	 * Retrieve a single setting value with fallback default.
	 *
	 * @param string $key           Setting key.
	 * @param mixed  $default_value Default value returned when key does not exist.
	 * @return mixed
	 */
	public function get_setting( string $key, $default_value = null ) {
		$settings = $this->get_settings();

		return array_key_exists( $key, $settings ) ? $settings[ $key ] : $default_value;
	}

	/**
	 * Update one setting or replace the complete settings array.
	 *
	 * - Individual update: pass `$key` with `$force === false`.
	 * - Complete replacement: pass an array `$value` with `$force === true`.
	 * - Skips without modifying DB or cache when `$key` is empty and `$force === false`.
	 *
	 * @param mixed       $value New setting value or complete settings array when forcing replacement.
	 * @param string|null $key   Setting key for individual update.
	 * @param bool        $force Whether to replace the complete settings array.
	 * @return array Current settings array after the operation.
	 */
	public function update_settings( $value, $key = null, $force = false ): array {
		$current = $this->get_settings();

		if ( true === $force ) {
			if ( ! is_array( $value ) ) {
				return $current;
			}

			unset( $value[ self::VERSION_KEY ] );
			$new_settings                      = array_merge( $this->get_defaults(), $value );
			$new_settings[ self::VERSION_KEY ] = $this->settings_version;
		} else {
			if ( empty( $key ) || ! is_string( $key ) || self::VERSION_KEY === $key ) {
				return $current;
			}

			$new_settings                      = $current;
			$new_settings[ $key ]              = $value;
			$new_settings[ self::VERSION_KEY ] = $this->settings_version;
		}

		if ( $new_settings === $current ) {
			return $current;
		}

		if ( update_option( self::OPTION_NAME, $new_settings ) ) {
			$this->settings = $new_settings;
		}

		return $this->settings;
	}

	/**
	 * Run sequential version-based settings migrations and persist the current schema version.
	 *
	 * @param array $settings Existing saved settings array.
	 * @return array Migrated settings array.
	 */
	private function migration_settings( array $settings ): array {
		$saved_version = isset( $settings[ self::VERSION_KEY ] ) ? (string) $settings[ self::VERSION_KEY ] : '0.0.0';

		if ( version_compare( $saved_version, $this->settings_version, '<' ) ) {
			if ( isset( $settings['enabled_providers'] ) && is_array( $settings['enabled_providers'] ) ) {
				$raw_enabled  = $settings['enabled_providers'];
				$provider_map = array();
				$is_map       = ! empty( $raw_enabled );

				foreach ( $raw_enabled as $key => $value ) {
					if ( ! is_string( $key ) || is_numeric( $key ) || ! is_bool( $value ) ) {
						$is_map = false;
						break;
					}
				}

				if ( ! $is_map ) {
					$existing = array();
					foreach ( $raw_enabled as $item ) {
						if ( is_string( $item ) || is_numeric( $item ) ) {
							$normalized = Utils::normalize_provider( (string) $item );
							if ( '' !== $normalized ) {
								$existing[ $normalized ] = true;
							}
						}
					}

					foreach ( Utils::LEGACY_PROVIDERS as $legacy_provider ) {
						$provider_map[ $legacy_provider ] = isset( $existing[ $legacy_provider ] );
					}

					$provider_map = $existing + $provider_map;
				} else {
					foreach ( $raw_enabled as $provider_id => $is_enabled ) {
						$normalized = Utils::normalize_provider( (string) $provider_id );
						if ( '' !== $normalized ) {
							$provider_map[ $normalized ] = (bool) $is_enabled;
						}
					}
				}

				foreach ( array_diff( Utils::ALL_PROVIDERS, Utils::LEGACY_PROVIDERS ) as $new_provider ) {
					if ( ! array_key_exists( $new_provider, $provider_map ) ) {
						$provider_map[ $new_provider ] = true;
					}
				}

				$settings['enabled_providers'] = $provider_map;
			}

			unset( $settings['custom_prompt'], $settings['default_prompt'] );

			if ( isset( $settings['max_tokens'] ) && 4096 === $settings['max_tokens'] ) {
				$settings['max_tokens'] = 500;
			}
		}

		$migrated                      = array_merge( $this->get_defaults(), $settings );
		$migrated[ self::VERSION_KEY ] = $this->settings_version;

		update_option( self::OPTION_NAME, $migrated );

		return $migrated;
	}
}
