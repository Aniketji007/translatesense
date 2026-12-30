<?php
/**
 * AI Connector Bridge Class.
 *
 * Bridges WordPress 7.0 Core AI Connectors with TranslateSense legacy direct API fallbacks (OpenAI, Gemini).
 *
 * @package TranslateSense
 * @subpackage Includes
 */

declare(strict_types=1);

namespace TranslateSense\Includes\AI;

use WP_Error;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use TranslateSense\Includes\Content\Parser\Dom_Filter;
use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Translation\Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Ai_Connector_Bridge
 *
 * Abstract all AI API communications for TranslateSense, prioritizing the native
 * WordPress 7.0 AI Client when available, and falling back to direct HTTP requests
 * (OpenAI / Google Gemini) for older WordPress versions or unregistered providers.
 */
class Ai_Connector_Bridge {

	/**
	 * Minimum WordPress version required for native AI Client / Connector support.
	 *
	 * @var string
	 */
	const MIN_WP_AI_VERSION = '7.0';

	/**
	 * Stores whether the WP 7.0 Core AI Client is active and available.
	 *
	 * @var bool
	 */
	private $has_wp_ai = false;

	/**
	 * Stores custom API keys saved in TranslateSense settings.
	 *
	 * @var array
	 */
	private $legacy_keys = array();

	/**
	 * Cache of currently active/available AI providers.
	 *
	 * @var array|null
	 */
	private $active_providers = null;

	/**
	 * Singleton instance.
	 *
	 * @var Ai_Connector_Bridge|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return Ai_Connector_Bridge
	 */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Construct.
	 */
	public function __construct() {
		$this->detect_wp_ai_capabilities();
		$this->load_saved_settings();
	}

	/**
	 * Get the currently installed WordPress version string.
	 *
	 * @return string
	 */
	public function get_wp_version(): string {
		global $wp_version;
		if ( isset( $wp_version ) && is_string( $wp_version ) && '' !== trim( $wp_version ) ) {
			return trim( $wp_version );
		}
		if ( function_exists( 'get_bloginfo' ) ) {
			return trim( (string) get_bloginfo( 'version' ) );
		}
		return '0.0';
	}

	/**
	 * Check whether the installed WordPress version supports Core AI Client / Connectors.
	 *
	 * @return bool
	 */
	public function is_wp_version_supported(): bool {
		return version_compare( $this->get_wp_version(), self::MIN_WP_AI_VERSION, '>=' );
	}

	/**
	 * Detect if WordPress 7.0+ native AI APIs / Connectors are available.
	 *
	 * @return void
	 */
	private function detect_wp_ai_capabilities(): void {
		$is_wp7 = $this->is_wp_version_supported();

		$this->has_wp_ai = ( $is_wp7 || function_exists( 'wp_is_connector_registered' ) )
			&& ( function_exists( 'wp_ai_client_prompt' ) || function_exists( 'wp_is_connector_registered' ) || class_exists( 'WordPress\AiClient\AiClient' ) );
	}

	/**
	 * Load custom saved API keys and provider configurations from WordPress options.
	 *
	 * @return void
	 */
	private function load_saved_settings(): void {
		$main_settings = Utils::settings()->get_settings( array( 'openai_api_key', 'gemini_api_key', 'deepseek_api_key' ) );
		$legacy_opt    = get_option( 'translatesense_api_keys', array() );

		$this->legacy_keys = array(
			'openai'   => isset( $main_settings['openai_api_key'] ) ? (string) $main_settings['openai_api_key'] : ( ! empty( $legacy_opt['openai'] ) ? (string) $legacy_opt['openai'] : '' ),
			'gemini'   => isset( $main_settings['gemini_api_key'] ) ? (string) $main_settings['gemini_api_key'] : ( ! empty( $legacy_opt['gemini'] ) ? (string) $legacy_opt['gemini'] : '' ),
			'deepseek' => isset( $main_settings['deepseek_api_key'] ) ? (string) $main_settings['deepseek_api_key'] : ( ! empty( $legacy_opt['deepseek'] ) ? (string) $legacy_opt['deepseek'] : '' ),
		);
	}

	/**
	 * Map a TranslateSense provider slug to its WordPress AI Client / Connector ID.
	 *
	 * @param string $provider TranslateSense provider slug.
	 * @return string
	 */
	private function map_to_core_provider( string $provider ): string {
		$provider = sanitize_key( $provider );
		if ( 'gemini' === $provider ) {
			return 'google';
		}
		if ( 'claude' === $provider ) {
			return 'anthropic';
		}
		return $provider;
	}

	/**
	 * Check whether credentials exist for a WordPress AI Connector without exposing secret values.
	 *
	 * @param array $connector_data Connector definition from wp_get_connector().
	 * @return bool
	 */
	private function has_connector_api_key( array $connector_data ): bool {
		$auth = isset( $connector_data['authentication'] ) && is_array( $connector_data['authentication'] )
			? $connector_data['authentication']
			: array();

		$env_var_name = isset( $auth['env_var_name'] ) ? (string) $auth['env_var_name'] : '';
		if ( '' !== $env_var_name ) {
			$env_val = getenv( $env_var_name );
			if ( false !== $env_val && '' !== $env_val ) {
				return true;
			}
		}

		$constant_name = isset( $auth['constant_name'] ) ? (string) $auth['constant_name'] : '';
		if ( '' !== $constant_name && defined( $constant_name ) ) {
			$const_val = constant( $constant_name );
			if ( is_string( $const_val ) && '' !== $const_val ) {
				return true;
			}
		}

		$setting_name = isset( $auth['setting_name'] ) ? (string) $auth['setting_name'] : '';
		if ( '' !== $setting_name ) {
			$db_val = get_option( $setting_name, '' );
			if ( is_string( $db_val ) && '' !== trim( $db_val ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Inspect Anthropic Claude availability and diagnostic status via WordPress AI Connector.
	 *
	 * @param bool $refresh Whether to bypass transient status cache.
	 * @return array
	 */
	public function get_claude_availability( bool $refresh = false ): array {
		$wp_version      = $this->get_wp_version();
		$min_wp_version  = self::MIN_WP_AI_VERSION;
		$credentials_url = 'https://platform.claude.com/settings/keys';

		$base = array(
			'isConnected'       => false,
			'connectors'        => true,
			'isProviderInstall' => false,
			'isProviderActive'  => false,
			'hasWpAi'           => false,
			'hasApiKey'         => false,
			'wpVersion'         => $wp_version,
			'minWpVersion'      => $min_wp_version,
			'credentialsUrl'    => $credentials_url,
			'status'            => 'wp_version_unsupported',
			'reason'            => '',
		);

		$has_wp_connector_api = function_exists( 'wp_is_connector_registered' )
			&& function_exists( 'wp_get_connector' )
			&& function_exists( 'wp_ai_client_prompt' )
			&& class_exists( 'WordPress\AiClient\AiClient' );

		// A. WordPress Version / Core AI Client not supported.
		if ( ! $this->is_wp_version_supported() || ! $has_wp_connector_api ) {
			$base['status'] = 'wp_version_unsupported';
			$base['reason'] = sprintf(
				/* translators: 1: Minimum required WordPress version, 2: Current WordPress version. */
				__( 'Anthropic Claude requires WordPress %1$s or newer with WordPress AI Connector support. Your site is running WordPress %2$s. Please update WordPress to use Claude.', 'translatesense' ),
				$min_wp_version,
				$wp_version
			);
			return $base;
		}

		$base['hasWpAi'] = true;

		// C. Check whether Anthropic connector is registered, installed, and active.
		$is_registered = (bool) wp_is_connector_registered( 'anthropic' );
		if ( ! $is_registered ) {
			$base['status'] = 'provider_inactive';
			$base['reason'] = __( 'The Anthropic provider is not registered in the WordPress AI Connector. Please install and activate the Anthropic AI provider connector plugin.', 'translatesense' );
			return $base;
		}

		$provider_connector = wp_get_connector( 'anthropic' );
		if ( ! is_array( $provider_connector ) ) {
			$base['status'] = 'provider_inactive';
			$base['reason'] = __( 'Unable to read Anthropic connector details from WordPress AI Connector. Please verify the connector plugin installation.', 'translatesense' );
			return $base;
		}

		if ( ! empty( $provider_connector['authentication']['credentials_url'] ) ) {
			$base['credentialsUrl'] = esc_url_raw( (string) $provider_connector['authentication']['credentials_url'] );
		}

		$plugin_file  = isset( $provider_connector['plugin']['file'] ) ? (string) $provider_connector['plugin']['file'] : '';
		$is_activated = isset( $provider_connector['plugin']['is_active'] ) && is_callable( $provider_connector['plugin']['is_active'] )
			? (bool) call_user_func( $provider_connector['plugin']['is_active'] )
			: false;

		$registry = method_exists( AiClient::class, 'defaultRegistry' ) ? AiClient::defaultRegistry() : null;
		if ( ! $is_activated && $registry && method_exists( $registry, 'hasProvider' ) ) {
			try {
				$is_activated = (bool) $registry->hasProvider( 'anthropic' );
			} catch ( \Throwable $e ) {
				$is_activated = false;
			}
		}

		if ( ! $is_activated && '' !== $plugin_file && ! function_exists( 'validate_plugin' ) && defined( 'ABSPATH' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$is_installed = $is_activated || ( '' !== $plugin_file && function_exists( 'validate_plugin' ) && 0 === validate_plugin( $plugin_file ) );
		$has_key_meta = $this->has_connector_api_key( $provider_connector );

		$base['isProviderInstall'] = $is_installed;
		$base['isProviderActive']  = $is_activated;
		$base['hasApiKey']         = $has_key_meta;

		if ( ! $is_installed ) {
			$base['status'] = 'provider_inactive';
			$base['reason'] = __( 'The Anthropic provider connector plugin is not installed. Install and activate it from WordPress AI Connectors to enable Claude.', 'translatesense' );
			return $base;
		}

		if ( ! $is_activated ) {
			$base['status'] = 'provider_inactive';
			$base['reason'] = __( 'The Anthropic provider connector plugin is installed but not active. Activate it in WordPress AI Connectors to enable Claude.', 'translatesense' );
			return $base;
		}

		// B. Provider is active — verify credentials via WordPress AI Client registry.
		$transient_key = 'translatesense_provider_activated_anthropic';
		if ( $refresh ) {
			delete_transient( $transient_key );
		}

		$is_connected = false;
		if ( $registry && method_exists( $registry, 'isProviderConfigured' ) ) {
			try {
				$cached = $refresh ? false : get_transient( $transient_key );
				if ( $cached ) {
					$is_connected = (bool) $cached;
				} else {
					$is_connected = (bool) $registry->isProviderConfigured( 'anthropic' );
					if ( $is_connected ) {
						set_transient( $transient_key, true, 300 );
					}
				}
			} catch ( \Throwable $e ) {
				$is_connected = false;
			}
		}

		$base['isConnected'] = $is_connected;
		$base['hasApiKey']   = $is_connected || $has_key_meta;

		if ( ! $is_connected ) {
			$base['status'] = 'missing_api_key';
			return $base;
		}

		// D. Ready.
		$base['status'] = 'ready';
		$base['reason'] = '';
		return $base;
	}

	/**
	 * Main entry point for initiating a translation.
	 *
	 * @param array  $strings  Array of strings indexed by key/integer [ 0 => '...', 'header' => '...' ].
	 * @param string $prompt   The translation prompt template or instructions.
	 * @param string $model    The model name (e.g. 'gpt-6-luna', 'gemini-1.5-flash').
	 * @param array  $settings Additional configuration options (temperature, timeout, max_tokens, etc.).
	 * @param string $provider Optional specific provider slug ('openai', 'gemini', etc.).
	 * @return array<string|int, string>|WP_Error Array of translated strings maintaining exact keys, or WP_Error on failure.
	 */
	public function translate_strings( array $strings, string $prompt = '', string $model = '', array $settings = array(), string $provider = '' ) {
		if ( empty( $strings ) ) {
			return array();
		}

		$custom_error = new \WP_Error();

		if ( empty( $provider ) ) {
			$custom_error->add( 'no_provider', __( 'No provider specified', 'translatesense' ) );
			return $custom_error;
		}

		$provider       = Utils::normalize_provider( (string) $provider );
		$provider_check = Utils::validate_enabled_provider( $provider, Utils::SERVER_PROVIDERS );
		if ( is_wp_error( $provider_check ) ) {
			return $provider_check;
		}

		// Set default prompt if not supplied.
		if ( empty( $prompt ) ) {
			$source_lang = $settings['source_lang'] ?? 'en';
			$target_lang = $settings['target_lang'] ?? 'es';
			$prompt      = $this->build_default_prompt( $strings, (string) $source_lang, (string) $target_lang, $settings );
		}

		$active_providers = $this->get_active_providers( false, array( $provider ) );
		$provider_info    = $active_providers[ $provider ] ?? null;

		// Claude must exclusively use the WordPress AI Connector (no native API fallback).
		if ( 'claude' === $provider ) {
			$claude_status = $provider_info['status'] ?? 'wp_version_unsupported';
			if ( 'missing_api_key' === $claude_status ) {
				return new WP_Error(
					'claude_missing_api_key',
					__( 'Claude API key is missing. Please configure your Anthropic credentials through the WordPress AI Connector.', 'translatesense' ),
					array(
						'status'      => 401,
						'provider'    => 'claude',
						'error_state' => 'missing_api_key',
					)
				);
			}
			if ( 'ready' !== $claude_status ) {
				return new WP_Error(
					'claude_unavailable',
					__( 'Anthropic Claude is currently unavailable. Please check TranslateSense dashboard settings for details.', 'translatesense' ),
					array(
						'status'      => 503,
						'provider'    => 'claude',
						'error_state' => 'unavailable',
					)
				);
			}

			$core_result = $this->translate_via_wp_core( $strings, $prompt, $model, $settings, 'claude' );
			if ( ! is_wp_error( $core_result ) ) {
				return $core_result;
			}

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( '[TranslateSense AI Bridge] WP Core Connector translation error (claude): %s', $core_result->get_error_message() ) );
			}

			return $this->standardize_error( $core_result, 'claude' );
		}

		// Condition A: If WP 7.0+ and connectors are installed for this provider, always send request through WP Core Connectors.
		if ( ! empty( $provider_info['connectors'] ) && ! empty( $provider_info['isProviderInstall'] ) ) {
			if ( empty( $provider_info['isConnected'] ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( sprintf( '[TranslateSense] Provider %s is not connected or configured in WordPress AI Connectors.', $provider ) );
				}
				return new \WP_Error(
					'provider_not_connected',
					/* translators: %s: Provider name */
					sprintf( __( 'Provider %s is not connected or configured in WordPress AI Connectors.', 'translatesense' ), strtoupper( $provider ) ),
					array( 'status' => 401 )
				);
			}

			if ( empty( $provider_info['isProviderActive'] ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( sprintf( '[TranslateSense] Provider plugin is not active: %s', $provider ) );
				}
				return new \WP_Error(
					'provider_inactive',
					/* translators: %s: Provider name */
					sprintf( __( 'Provider connector plugin for %s is not active.', 'translatesense' ), strtoupper( $provider ) ),
					array( 'status' => 400 )
				);
			}

			$core_result = $this->translate_via_wp_core( $strings, $prompt, $model, $settings, $provider );

			// If Core AI succeeded, return result.
			if ( ! is_wp_error( $core_result ) ) {
				return $core_result;
			}

			// Core AI Connector failed: log error and return standardized error (do not trigger legacy direct API fallback).
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( '[TranslateSense AI Bridge] WP Core Connector translation error (%s): %s', $provider, $core_result->get_error_message() ) );
			}

			return $this->standardize_error( $core_result, $provider );
		}

		// Condition B: For providers without connectors or uninstalled connector plugins, use legacy direct API endpoints.
		$legacy_result = $this->translate_via_legacy_api( $strings, $prompt, $model, $provider, $settings );

		if ( is_wp_error( $legacy_result ) ) {
			return $this->standardize_error( $legacy_result, $provider );
		}

		return $legacy_result;
	}

	/**
	 * Check if a provider/model is registered in WordPress 7.0 Core AI Client.
	 *
	 * @param string $provider AI provider ID.
	 * @param string $model AI model ID.
	 * @return bool
	 */
	public function is_provider_registered_in_core( string $provider, string $model = '' ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Required by the callback signature or kept for API compatibility.
		if ( ! $this->has_wp_ai ) {
			return false;
		}

		if ( function_exists( 'wp_ai_get_providers' ) ) {
			$core_providers = (array) wp_ai_get_providers();
			if ( isset( $core_providers[ $provider ] ) || in_array( $provider, $core_providers, true ) ) {
				return true;
			}
		}

		if ( function_exists( 'wp_get_ai_client' ) ) {
			$client = wp_get_ai_client();
			if ( is_object( $client ) ) {
				if ( method_exists( $client, 'has_provider' ) && $client->has_provider( $provider ) ) {
					return true;
				}
				if ( method_exists( $client, 'get_available_providers' ) ) {
					$available = (array) $client->get_available_providers();
					if ( isset( $available[ $provider ] ) || in_array( $provider, $available, true ) ) {
						return true;
					}
				}
			}
		}

		// If WP 7.0 general AI is available without provider restrictions.
		if ( 'wp_core' === $provider || 'core' === $provider || 'WordPress' === $provider ) {
			return true;
		}

		return false;
	}

	/**
	 * Translate a batch of strings using the WordPress Core AI Client.
	 *
	 * @param array  $strings  Strings to translate.
	 * @param string $prompt   Translation prompt.
	 * @param string $model    AI model ID.
	 * @param array  $settings AI request settings.
	 * @param string $provider AI provider ID.
	 *
	 * @return array|WP_Error Parsed translations or WP_Error on failure.
	 */
	private function translate_via_wp_core(
		array $strings,
		string $prompt,
		string $model = '',
		array $settings = array(),
		string $provider = 'openai'
	) {
		$keys = array_keys( $strings );

		if ( empty( $keys ) ) {
			return new WP_Error(
				'empty_strings',
				__( 'No strings were provided for translation.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$prompt = trim( $prompt );
		if ( '' === $prompt ) {
			return new WP_Error(
				'empty_prompt',
				__( 'No translation prompt was provided.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$provider = sanitize_key( $provider );
		$model    = is_string( $model ) ? trim( $model ) : '';

		if ( '' === $provider ) {
			return new WP_Error(
				'invalid_provider',
				__( 'Invalid AI provider.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		/*
		 * TranslateSense uses "gemini" and "claude" internally while the WordPress
		 * AI Client registry uses "google" and "anthropic".
		 */
		$core_provider = $this->map_to_core_provider( $provider );

		/*
		 * WordPress AI Client is required for Connector-based requests.
		 */
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new WP_Error(
				'ai_client_unavailable',
				__( 'The WordPress AI Client is not available.', 'translatesense' ),
				array( 'status' => 503 )
			);
		}

		/*
		 * Validate the request timeout.
		 */
		$timeout = isset( $settings['timeout'] )
		? absint( $settings['timeout'] )
		: 60;

		if ( $timeout <= 0 ) {
			$timeout = 60;
		}

		/*
		 * Apply the timeout only for this request.
		 */
		$timeout_filter = static function ( $current_timeout ) use ( $timeout ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Required by the callback signature or kept for API compatibility.
			return $timeout;
		};

		add_filter(
			'wp_ai_client_default_request_timeout',
			$timeout_filter,
			10,
			1
		);

		try {
			/*
			 * Get the WordPress AI Client registry.
			 */
			if (
				! class_exists( '\WordPress\AiClient\AiClient' )
				|| ! method_exists( '\WordPress\AiClient\AiClient', 'defaultRegistry' )
				) {
					return new WP_Error(
						'ai_registry_unavailable',
						__( 'The WordPress AI Client registry is not available.', 'translatesense' ),
						array( 'status' => 503 )
					);
			}

			$registry = \WordPress\AiClient\AiClient::defaultRegistry();

			/*
			 * Connector must be configured before making a request.
			 */
			if ( ! $registry->isProviderConfigured( $core_provider ) ) {
				return new WP_Error(
					'provider_not_configured',
					__( 'The selected AI provider is not configured.', 'translatesense' ),
					array( 'status' => 400 )
				);
			}

			/*
			 * Resolve the provider class.
			 */
			$provider_class = $registry->getProviderClassName( $core_provider );

			if (
			! is_string( $provider_class )
			|| '' === $provider_class
			|| ! class_exists( $provider_class )
			) {
				return new WP_Error(
					'invalid_provider',
					__( 'The selected AI provider is invalid.', 'translatesense' ),
					array( 'status' => 400 )
				);
			}

			/*
			 * Create the AI prompt builder.
			 */
			$builder = wp_ai_client_prompt();

			if ( ! is_object( $builder ) ) {
				return new WP_Error(
					'prompt_builder_error',
					__( 'Unable to initialize the WordPress AI Client.', 'translatesense' ),
					array( 'status' => 503 )
				);
			}

			/*
			 * Use explicitly selected model when available.
			 *
			 * When no model is selected, WordPress/provider default
			 * model selection is used.
			 */
			if ( '' !== $model ) {
				try {
					$ai_model = $provider_class::model( $model );
				} catch ( \Throwable $e ) {
					return new WP_Error(
						'invalid_model',
						__( 'The selected AI model is invalid.', 'translatesense' ),
						array(
							'status'    => 400,
							'exception' => $e,
						)
					);
				}

				$builder->using_model( $ai_model );
			}

			/*
			 * Generate the response using the WordPress AI Client Connector.
			 */
			$raw_response = $builder
			->using_provider( $core_provider )
			->with_text( $prompt )
			->generate_text();

			/*
			 * Handle WP_Error returned directly by the AI Client.
			 */
			if ( is_wp_error( $raw_response ) ) {
				return $raw_response;
			}

			if ( ! is_string( $raw_response ) || empty( $raw_response ) ) {
				return new WP_Error(
					'wp_ai_empty_response',
					__( 'Empty response received from the WordPress AI Client.', 'translatesense' ),
					array( 'status' => 502 )
				);
			}

			$response_text = $raw_response;

			/*
			 * Convert the JSON response into the expected translation map.
			 */
			$parsed = $this->parse_batch_json_response(
				$response_text,
				$keys
			);

			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}

			if ( null === $parsed ) {
				return new WP_Error(
					'wp_ai_json_parse_error',
					__( 'Failed to parse translations from the WordPress AI response.', 'translatesense' ),
					array( 'status' => 422 )
				);
			}

			return $parsed;

		} catch ( \Throwable $e ) {
			/*
			 * Do not expose the raw provider exception to the user.
			 * Keep it in WP_Error data for optional logging/debugging.
			 */
			return new WP_Error(
				'wp_ai_core_exception',
				__( 'An error occurred while processing the AI translation request.', 'translatesense' ),
				array(
					'status'    => 500,
					'exception' => $e,
				)
			);

		} finally {
			/*
			 * Important: do not leave our timeout filter active for
			 * subsequent AI requests.
			 */
			remove_filter(
				'wp_ai_client_default_request_timeout',
				$timeout_filter,
				10
			);
		}
	}

	/**
	 * Execute a chat-completions request against an OpenAI-compatible API endpoint.
	 *
	 * @param string $provider    Provider slug ('openai', 'deepseek').
	 * @param string $label       Human-readable provider label for error messages.
	 * @param string $url         Chat completions endpoint URL.
	 * @param string $api_key     API key.
	 * @param string $model       Model identifier.
	 * @param string $prompt      Prompt content.
	 * @param array  $keys        Input string keys.
	 * @param int    $timeout     Request timeout in seconds.
	 * @param float  $temperature Sampling temperature.
	 * @return array|WP_Error
	 */
	private function execute_openai_compatible_request(
		string $provider,
		string $label,
		string $url,
		string $api_key,
		string $model,
		string $prompt,
		array $keys,
		int $timeout,
		float $temperature
	) {
		if ( empty( $api_key ) ) {
			return new WP_Error(
				'missing_api_key',
				sprintf(
					/* translators: %s: Provider name. */
					__( '%s API key is missing. Please configure it in TranslateSense Settings.', 'translatesense' ),
					$label
				),
				array( 'status' => 401 )
			);
		}

		$body = array(
			'model'           => $model,
			'messages'        => array(
				array(
					'role'    => 'system',
					'content' => 'You are a translation API. You output ONLY valid JSON matching {"translations": ["..."]}.',
				),
				array(
					'role'    => 'user',
					'content' => $prompt,
				),
			),
			'temperature'     => $temperature,
			'response_format' => array( 'type' => 'json_object' ),
		);

		// GPT-6 Luna defaults to active reasoning, which rejects custom sampling parameters like `temperature`.
		// Disable reasoning for low-latency, deterministic JSON translation and temperature compatibility.
		if ( 'openai' === $provider && 0 === strpos( strtolower( trim( $model ) ), 'gpt-6-luna' ) ) {
			$body['reasoning_effort'] = 'none';
		}

		$response = wp_remote_post(
			$url,
			array(
				'headers'     => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
				),
				'body'        => wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'timeout'     => $timeout,
				'data_format' => 'body',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body    = wp_remote_retrieve_body( $response );
		$data        = json_decode( $raw_body, true );

		if ( $status_code < 200 || $status_code >= 300 ) {
			$error_msg = $data['error']['message'] ?? sprintf(
				/* translators: 1: Provider name, 2: HTTP status code */
				__( '%1$s HTTP Error %2$d', 'translatesense' ),
				$label,
				$status_code
			);
			return new WP_Error( $provider . '_api_error', $error_msg, array( 'status' => $status_code ) );
		}

		if ( empty( $data['choices'][0]['message']['content'] ) ) {
			return new WP_Error(
				$provider . '_empty_content',
				sprintf(
					/* translators: %s: Provider name. */
					__( '%s returned an empty content choice.', 'translatesense' ),
					$label
				),
				array( 'status' => 502 )
			);
		}

		$parsed = $this->parse_batch_json_response( (string) $data['choices'][0]['message']['content'], $keys );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		if ( null === $parsed ) {
			return new WP_Error(
				$provider . '_json_parse_error',
				sprintf(
					/* translators: %s: Provider name. */
					__( 'Could not parse JSON translations from %s response.', 'translatesense' ),
					$label
				),
				array( 'status' => 422 )
			);
		}

		return $parsed;
	}

	/**
	 * Execute translation via legacy direct HTTP API calls (OpenAI, Gemini, DeepSeek).
	 *
	 * @param array  $strings  Array of strings to translate.
	 * @param string $prompt   Prompt content.
	 * @param string $model    Model name.
	 * @param string $provider Provider slug ('openai', 'gemini', 'deepseek').
	 * @param array  $settings Configuration parameters.
	 * @return array|WP_Error
	 */
	private function translate_via_legacy_api( array $strings, string $prompt, string $model, string $provider, array $settings ) {
		$keys = array_keys( $strings );

		$timeout     = ! empty( $settings['response_timeout'] ) ? (int) $settings['response_timeout'] : 30;
		$temperature = isset( $settings['temperature'] ) && '' !== $settings['temperature'] ? (float) $settings['temperature'] : 0.2;

		switch ( $provider ) {
			case 'openai':
				$api_key = ! empty( $settings['openai_api_key'] ) ? (string) $settings['openai_api_key'] : ( $this->legacy_keys['openai'] ?? '' );
				$model   = ! empty( $model ) ? trim( $model ) : ( ! empty( $settings['openai_model'] ) ? trim( (string) $settings['openai_model'] ) : 'gpt-6-luna' );
				return $this->execute_openai_compatible_request(
					'openai',
					'OpenAI',
					'https://api.openai.com/v1/chat/completions', // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
					$api_key,
					$model,
					$prompt,
					$keys,
					$timeout,
					$temperature
				);

			case 'deepseek':
				$api_key = ! empty( $settings['deepseek_api_key'] ) ? (string) $settings['deepseek_api_key'] : ( $this->legacy_keys['deepseek'] ?? '' );
				$model   = ! empty( $model ) ? $model : ( $settings['deepseek_model'] ?? 'deepseek-chat' );
				return $this->execute_openai_compatible_request(
					'deepseek',
					'DeepSeek',
					'https://api.deepseek.com/chat/completions', // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
					$api_key,
					$model,
					$prompt,
					$keys,
					$timeout,
					$temperature
				);

			case 'gemini':
				$api_key = ! empty( $settings['gemini_api_key'] ) ? (string) $settings['gemini_api_key'] : ( $this->legacy_keys['gemini'] ?? '' );
				$model   = ! empty( $model ) ? $model : ( $settings['gemini_model'] ?? 'gemini-3.5-flash-lite' );

				if ( empty( $api_key ) ) {
					return new WP_Error( 'missing_api_key', __( 'Google Gemini API key is missing. Please configure it in TranslateSense Settings.', 'translatesense' ), array( 'status' => 401 ) );
				}

				$url  = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent'; // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
				$body = array(
					'contents'         => array(
						array(
							'parts' => array(
								array( 'text' => $prompt ),
							),
						),
					),
					'generationConfig' => array(
						'temperature'      => $temperature,
						'responseMimeType' => 'application/json',
					),
				);

				$response = wp_remote_post(
					$url,
					array(
						'headers'     => array(
							'Content-Type'   => 'application/json',
							'x-goog-api-key' => $api_key,
						),
						'body'        => wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'timeout'     => $timeout,
						'data_format' => 'body',
					)
				);

				if ( is_wp_error( $response ) ) {
					return $response;
				}

				$status_code = (int) wp_remote_retrieve_response_code( $response );
				$raw_body    = wp_remote_retrieve_body( $response );
				$data        = json_decode( $raw_body, true );

				if ( $status_code < 200 || $status_code >= 300 ) {
					$error_msg = $data['error']['message'] ?? sprintf( /* translators: %d: HTTP status code */ __( 'Gemini HTTP Error %d', 'translatesense' ), $status_code );
					return new WP_Error( 'gemini_api_error', $error_msg, array( 'status' => $status_code ) );
				}

				if ( empty( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
					return new WP_Error( 'gemini_empty_content', __( 'Gemini returned an empty response candidate.', 'translatesense' ), array( 'status' => 502 ) );
				}

				$parsed = $this->parse_batch_json_response( (string) $data['candidates'][0]['content']['parts'][0]['text'], $keys );
				if ( is_wp_error( $parsed ) ) {
					return $parsed;
				}
				if ( null === $parsed ) {
					return new WP_Error( 'gemini_json_parse_error', __( 'Could not parse JSON translations from Gemini response.', 'translatesense' ), array( 'status' => 422 ) );
				}

				return $parsed;

			default:
				return new WP_Error(
					'unsupported_provider',
					sprintf( /* translators: %s: Provider slug */ __( 'Translation provider "%s" is not supported by TranslateSense or WordPress Core.', 'translatesense' ), $provider ),
					array( 'status' => 400 )
				);
		}
	}

	/**
	 * Parse batch AI response JSON and map items back to input keys.
	 *
	 * @param string $raw_json Raw JSON.
	 * @param array  $keys List of keys.
	 * @return array<string|int, string>|WP_Error|null
	 */
	private function parse_batch_json_response( string $raw_json, array $keys ) {
		$clean_json = trim( $raw_json );

		// Strip markdown code fences around the JSON payload.
		if ( 0 === strpos( $clean_json, '```' ) ) {
			$clean_json = preg_replace( '/^```(?:json)?\s*/i', '', $clean_json );
			$clean_json = preg_replace( '/\s*```$/', '', $clean_json );
			$clean_json = trim( (string) $clean_json );
		}

		$decoded = json_decode( $clean_json, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['translations'] ) || ! is_array( $decoded['translations'] ) ) {
			return null;
		}

		$translations_seq = array_values( $decoded['translations'] );
		$mapped           = array();

		if ( count( $keys ) !== count( $translations_seq ) ) {
			return new WP_Error(
				'wp_ai_json_parse_error',
				sprintf( /* translators: %1$d: Number of translations, %2$d: Number of keys */ __( 'Number of translations (%1$d) does not match the number of input keys (%2$d).', 'translatesense' ), count( $translations_seq ), count( $keys ) ),
				array( 'status' => 422 )
			);
		}

		foreach ( $keys as $i => $orig_key ) {
			if ( isset( $translations_seq[ $i ] ) ) {
				$val = (string) $translations_seq[ $i ];
				if ( false !== strpos( $val, '\u' ) && class_exists( Dom_Filter::class ) ) {
					$val = Dom_Filter::decode_unicode_escapes( $val );
				}
				$mapped[ $orig_key ] = $val;
			}
		}

		return ! empty( $mapped ) ? $mapped : null;
	}

	/**
	 * Build default prompt template for batch string translation.
	 *
	 * @param array  $strings List of strings.
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param array  $settings Settings array.
	 * @return string
	 */
	private function build_default_prompt( array $strings, string $source_lang, string $target_lang, array $settings = array() ): string {
		return Translate::build_batch_translation_prompt( $source_lang, $target_lang, array_values( $strings ), $settings );
	}

	/**
	 * Save or update custom API keys when the user is not relying on site-wide WP AI configuration.
	 *
	 * @param array<string, string> $keys List of API keys indexed by provider ID.
	 * @return bool
	 */
	public function update_api_keys( array $keys ): bool {
		$sanitized = array();

		foreach ( $keys as $provider => $key_val ) {
			$provider_clean = sanitize_key( (string) $provider );
			// Claude credentials are managed exclusively by the WordPress AI Connector.
			if ( empty( $provider_clean ) || in_array( $provider_clean, array( 'claude', 'anthropic' ), true ) ) {
				continue;
			}
			$sanitized[ $provider_clean ] = sanitize_text_field( trim( (string) $key_val ) );
		}

		$updated = update_option( 'translatesense_api_keys', $sanitized );

		// Synchronize with main plugin settings for backward compatibility.
		$settings_manager = Utils::settings();
		$main_settings    = $settings_manager->get_settings();

		if ( isset( $sanitized['openai'] ) ) {
			$main_settings['openai_api_key'] = $sanitized['openai'];
		}
		if ( isset( $sanitized['gemini'] ) ) {
			$main_settings['gemini_api_key'] = $sanitized['gemini'];
		}
		if ( isset( $sanitized['deepseek'] ) ) {
			$main_settings['deepseek_api_key'] = $sanitized['deepseek'];
		}

		$settings_manager->update_settings( $main_settings, null, true );

		$this->legacy_keys      = $sanitized;
		$this->active_providers = null; // Invalidate cached providers.

		return $updated;
	}

	/**
	 * Return a unified list of available providers for the TranslateSense settings & editor UI.
	 *
	 * @param bool         $refresh       Force cache refresh.
	 * @param array|string $get_providers Providers to return.
	 * @return array
	 */
	public function get_active_providers( bool $refresh = false, $get_providers = array( 'openai', 'gemini', 'deepseek', 'claude', 'chrome_ai', 'google_translate' ) ): array {
		if ( null === $this->active_providers || $refresh ) {
			$this->load_saved_settings();
			$providers = array();

			// 1. If WordPress 7.0+ Core AI is active, query core registry for site-level providers
			if ( $this->has_wp_ai ) {
				if ( function_exists( 'wp_is_connector_registered' ) && function_exists( 'wp_get_connector' ) ) {
					$providers_arr = array( 'openai', 'google' );
					$registry      = class_exists( 'WordPress\AiClient\AiClient' ) ? AiClient::defaultRegistry() : null;
					foreach ( $providers_arr as $id ) {
						$connector_registry = wp_is_connector_registered( $id );
						$key_id             = ( 'google' === $id ) ? 'gemini' : $id;

						if ( $connector_registry ) {
							$provider_connector = wp_get_connector( $id );
							$file               = $provider_connector['plugin']['file'];
							$is_activated       = (bool) call_user_func( $provider_connector['plugin']['is_active'] );
							if ( ! $is_activated && ! function_exists( 'validate_plugin' ) && defined( 'ABSPATH' ) ) {
								require_once ABSPATH . 'wp-admin/includes/plugin.php';
							}
							$is_installed = $is_activated || ( function_exists( 'validate_plugin' ) && 0 === validate_plugin( $file ) );

							if ( ! $is_installed ) {
								continue;
							}

							$is_connected = false;
							if ( $is_activated && $is_installed && $registry && method_exists( $registry, 'isProviderConfigured' ) ) {
								if ( $is_activated && $is_installed ) {
									$provider_statu_transient_key = 'translatesense_provider_activated_' . $id;
									$is_activated_transient_value = get_transient( $provider_statu_transient_key );

									if ( $is_activated_transient_value ) {
										$is_connected = (bool) $is_activated_transient_value;
									} else {
										$is_connected = (bool) $registry->isProviderConfigured( $id );

										if ( $is_connected ) {
											set_transient( $provider_statu_transient_key, $is_connected, 300 );
										}
									}
								}
							}

							$providers[ $key_id ] = array(
								'isConnected'       => (bool) $is_connected,
								'connectors'        => true,
								'isProviderActive'  => $is_activated,
								'isProviderInstall' => $is_installed,
							);

						}
					}
				}
			}
			// 2. Check legacy / custom configured API keys for providers without registered core connectors
			if ( ! isset( $providers['openai'] ) ) {
				$has_openai          = ! empty( $this->legacy_keys['openai'] );
				$providers['openai'] = array(
					'isConnected' => (bool) $has_openai,
					'connectors'  => false,
				);
			}

			if ( ! isset( $providers['gemini'] ) ) {
				$has_gemini          = ! empty( $this->legacy_keys['gemini'] );
				$providers['gemini'] = array(
					'isConnected' => (bool) $has_gemini,
					'connectors'  => false,
				);
			}

			$providers['deepseek'] = array(
				'isConnected' => ! empty( $this->legacy_keys['deepseek'] ),
				'connectors'  => false,
			);

			// Anthropic Claude is always included with WordPress AI Connector diagnostics.
			$providers['claude'] = $this->get_claude_availability( $refresh );

			// 3. Built-in On-Device browser AI
			$providers['chrome_ai'] = array(
				'isConnected' => true,
				'connectors'  => false,
			);

			// 4. Google Translate Widget (client-side)
			$providers['google_translate'] = array(
				'isConnected' => true,
				'connectors'  => false,
			);

			$this->active_providers = $providers;
		}

		if ( empty( $get_providers ) ) {
			return $this->active_providers;
		}

		// Normalize requested providers list (mapping aliases e.g. 'google' => 'gemini', 'anthropic' => 'claude').
		$requested_providers = array_map(
			static function ( $p ) {
				return Utils::normalize_provider( (string) $p );
			},
			(array) $get_providers
		);

		return array_intersect_key( $this->active_providers, array_flip( $requested_providers ) );
	}

	/**
	 * Standardize and format WP_Error for consistent UI and REST API output.
	 *
	 * @param WP_Error $error Error object or message.
	 * @param string   $provider AI provider ID.
	 * @return WP_Error
	 */
	private function standardize_error( WP_Error $error, string $provider ): WP_Error {
		$code       = $error->get_error_code();
		$msg        = $error->get_error_message();
		$error_data = (array) $error->get_error_data();
		$status     = $error_data['status'] ?? 500;

		if ( 429 === $status || false !== stripos( $msg, 'quota' ) || false !== stripos( $msg, 'rate limit' ) ) {
			/* translators: %s: Provider name in uppercase */
			$msg    = sprintf( __( 'API Quota / Rate Limit reached for %s. Please verify your billing plan or API quota limits.', 'translatesense' ), strtoupper( $provider ) );
			$status = 429;
		} elseif ( 401 === $status || 403 === $status || false !== stripos( $msg, 'unauthorized' ) || false !== stripos( $msg, 'invalid api key' ) ) {
			if ( 'claude' === $provider ) {
				$msg = __( 'Authentication failed for Anthropic Claude. Please verify your Anthropic API key in the WordPress AI Connector.', 'translatesense' );
			} else {
				/* translators: %s: Provider name in uppercase */
				$msg = sprintf( __( 'Authentication failed for %s. Please verify that your API key is correct in TranslateSense Settings.', 'translatesense' ), strtoupper( $provider ) );
			}
			$status = 401;
		}

		$payload_data = array(
			'status'   => $status,
			'provider' => $provider,
		);

		if ( current_user_can( 'manage_options' ) ) {
			$payload_data['original'] = $error->get_error_message();
		}

		return new WP_Error(
			'translatesense_ai_' . $code,
			$msg,
			$payload_data
		);
	}

	/**
	 * Check if WP Core AI is active.
	 *
	 * @return bool
	 */
	public function has_wp_ai(): bool {
		return $this->has_wp_ai;
	}

	/**
	 * Get legacy custom API keys.
	 *
	 * @return array<string, string>
	 */
	public function get_legacy_keys(): array {
		return $this->legacy_keys;
	}

	/**
	 * Get provider models either from WP Core AI Connectors, provider API endpoint with 1h transient cache, or static cache.
	 *
	 * @param string $id        Provider identifier ('openai', 'gemini'/'google', 'chrome_ai').
	 * @param array  $provider_options Provider options.
	 * @return array<int, array<string, string>> Array of models containing 'id' and 'name'.
	 */
	private function get_provider_models( string $id, array $provider_options ): array {
		$provider_id   = Utils::normalize_provider( $id );
		$core_provider = $this->map_to_core_provider( $provider_id );

		if ( ! in_array( $core_provider, array( 'google', 'openai', 'anthropic', 'deepseek' ), true ) ) {
			return array();
		}

		// 1. If provider connector is true and provider plugin is installed, always get models from WordPress AI Connectors registry
		if ( ! empty( $provider_options['connectors'] ) && ! empty( $provider_options['isProviderInstall'] ) ) {

			if ( empty( $provider_options['isConnected'] ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( sprintf( '[TranslateSense] Provider %s is not connected or configured in WordPress AI Connectors.', $provider_id ) );
				}
				return array();
			}

			if ( empty( $provider_options['isProviderActive'] ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( sprintf( '[TranslateSense] Provider connector plugin for %s is not active.', $provider_id ) );
				}
				return array();
			}

			// 2. Check 1-hour transient cache for connector models.
			$transient_key = 'translatesense_models_' . $provider_id;
			$cached_models = get_transient( $transient_key );

			if ( false !== $cached_models && is_array( $cached_models ) && ! empty( $cached_models ) ) {
				return $cached_models;
			}

			try {
				// Resolve CapabilityEnum.
				$capability = null;
				if ( class_exists( CapabilityEnum::class ) ) {
					$capability = CapabilityEnum::textGeneration();
				}
				// Resolve MessagePart & UserMessage.
				$messages = array();
				if ( class_exists( '\WordPress\AiClient\Messages\DTO\MessagePart' ) && class_exists( '\WordPress\AiClient\Messages\DTO\UserMessage' ) ) {
					$part       = new \WordPress\AiClient\Messages\DTO\MessagePart( 'hello' );
					$messages[] = new \WordPress\AiClient\Messages\DTO\UserMessage( array( $part ) );
				} elseif ( class_exists( '\MessagePart' ) && class_exists( '\UserMessage' ) ) {
					$part       = new \MessagePart( 'hello' );
					$messages[] = new \UserMessage( array( $part ) );
				}

				// Resolve ModelConfig.
				$modal_config = null;
				if ( class_exists( '\WordPress\AiClient\Providers\Models\DTO\ModelConfig' ) ) {
					$modal_config = new \WordPress\AiClient\Providers\Models\DTO\ModelConfig();
				} elseif ( class_exists( '\ModelConfig' ) ) {
					$modal_config = new \ModelConfig();
				}

				// Build ModelRequirements.
				$requirements = null;

				if ( null !== $capability && ! empty( $messages ) && null !== $modal_config ) {
					if ( class_exists( '\WordPress\AiClient\Providers\Models\DTO\ModelRequirements' ) && method_exists( '\WordPress\AiClient\Providers\Models\DTO\ModelRequirements', 'fromPromptData' ) ) {
						$requirements = \WordPress\AiClient\Providers\Models\DTO\ModelRequirements::fromPromptData( $capability, $messages, $modal_config );
					} elseif ( class_exists( '\ModelRequirements' ) && method_exists( '\ModelRequirements', 'fromPromptData' ) ) {
						$requirements = \ModelRequirements::fromPromptData( $capability, $messages, $modal_config );
					}
				}

				// Query registry for models matching requirements.
				if ( null !== $requirements && class_exists( '\WordPress\AiClient\AiClient' ) && method_exists( '\WordPress\AiClient\AiClient', 'defaultRegistry' ) ) {
					$providers_registry = \WordPress\AiClient\AiClient::defaultRegistry();
					$modal_list         = $providers_registry->findModelsMetadataForSupport( $requirements );

					$connector_models = array();
					if ( is_iterable( $modal_list ) ) {
						foreach ( $modal_list as $provider_models ) {
							if ( is_object( $provider_models ) && method_exists( $provider_models, 'getProvider' ) && method_exists( $provider_models, 'getModels' ) ) {
								$provider_obj = $provider_models->getProvider();
								$p_id         = is_object( $provider_obj ) && method_exists( $provider_obj, 'getId' ) ? $provider_obj->getId() : '';

								if ( $p_id === $core_provider || $p_id === $provider_id ) {
									$model_metas = (array) $provider_models->getModels();
									foreach ( $model_metas as $model_meta ) {
										if ( is_object( $model_meta ) && method_exists( $model_meta, 'getId' ) ) {
											$connector_models[] = array(
												'id'   => (string) $model_meta->getId(),
												'name' => method_exists( $model_meta, 'getName' ) ? (string) $model_meta->getName() : (string) $model_meta->getId(),
											);
										}
									}
									break;
								}
							}
						}
					}

					if ( ! empty( $connector_models ) ) {
						set_transient( $transient_key, $connector_models, HOUR_IN_SECONDS );
						return $connector_models;
					}
				}
			} catch ( \Throwable $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( sprintf( '[TranslateSense] Failed to retrieve connector models for %s: %s', $provider_id, $e->getMessage() ) );
				}
			}

			// Do not fall back to manual API endpoint if connector is installed.
			return array();
		}

		// 2. If connector is false, check 1-hour transient cache
		$transient_key = 'translatesense_models_' . $provider_id;
		$cached_models = get_transient( $transient_key );

		if ( false !== $cached_models && is_array( $cached_models ) && ! empty( $cached_models ) ) {
			return $cached_models;
		}

		// 3. If transient does not exist, custom fetch models from provider's endpoint
		$fetched_models = $this->fetch_remote_provider_models( $provider_id );

		if ( ! empty( $fetched_models ) && is_array( $fetched_models ) ) {
			set_transient( $transient_key, $fetched_models, HOUR_IN_SECONDS );
			return $fetched_models;
		}

		// 4. Return from static cache
		return array();
	}

	/**
	 * Alias for get_provider_models.
	 *
	 * @param string $id Item ID.
	 * @param array  $provider_options Provider options.
	 * @return array
	 */
	public function get_models( string $id, array $provider_options = array() ): array {
		if ( empty( $provider_options ) ) {
			$active_providers = $this->get_active_providers( false, array( $id ) );
			$provider_options = $active_providers[ $id ] ?? array();
		}
		return $this->get_provider_models( $id, $provider_options );
	}

	/**
	 * Validate provider API key.
	 *
	 * @param string $provider Provider identifier.
	 * @param string $api_key  Optional. API key to validate.
	 * @return array<int, array<string, string>>|\WP_Error
	 */
	public function api_key_validation( string $provider, string $api_key = '' ) {
		$provider_clean = Utils::normalize_provider( $provider );

		// Claude credentials are managed exclusively by the WordPress AI Connector.
		if ( 'claude' === $provider_clean ) {
			return new WP_Error(
				'claude_connector_managed',
				__( 'Anthropic Claude credentials are managed exclusively through the WordPress AI Connector.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		if ( ! empty( $api_key ) ) {
			$this->legacy_keys[ $provider_clean ] = $api_key;
		}

		return $this->fetch_remote_provider_models( $provider_clean );
	}

	/**
	 * Fetch models list from an OpenAI-compatible `/models` endpoint.
	 *
	 * @param string        $url     Models endpoint URL.
	 * @param string        $api_key Bearer API key.
	 * @param callable|null $filter  Optional model ID filter callback.
	 * @return array<int, array<string, string>>|\WP_Error
	 */
	private function fetch_openai_compatible_models( string $url, string $api_key, ?callable $filter = null ) {
		if ( empty( $api_key ) ) {
			return array();
		}

		$response = wp_remote_get(
			$url,
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$message = ! empty( $body['error']['message'] ) ? (string) $body['error']['message'] : wp_remote_retrieve_response_message( $response );
			return new \WP_Error( (string) wp_remote_retrieve_response_code( $response ), $message );
		}

		$models = array();
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['data'] ) && is_array( $body['data'] ) ) {
			foreach ( $body['data'] as $item ) {
				if ( ! empty( $item['id'] ) && is_string( $item['id'] ) ) {
					$model_id = $item['id'];
					if ( null === $filter || (bool) $filter( $model_id ) ) {
						$models[] = array(
							'id'   => $model_id,
							'name' => $model_id,
						);
					}
				}
			}

			usort(
				$models,
				static function ( $a, $b ) {
					return strcasecmp( (string) $a['id'], (string) $b['id'] );
				}
			);
		}

		return $models;
	}

	/**
	 * Custom fetch models directly from provider API endpoints.
	 *
	 * @param string $provider_id AI provider ID.
	 * @return array<int, array<string, string>>|\WP_Error
	 */
	private function fetch_remote_provider_models( string $provider_id ) {
		$models         = array();
		$provider_clean = Utils::normalize_provider( $provider_id );
		if ( 'claude' === $provider_clean ) {
			return array();
		}
		if ( empty( $this->legacy_keys[ $provider_clean ] ) ) {
			$this->load_saved_settings();
		}

		switch ( $provider_clean ) {
			case 'openai':
				$api_key = ! empty( $this->legacy_keys['openai'] ) ? (string) $this->legacy_keys['openai'] : '';
				return $this->fetch_openai_compatible_models(
					'https://api.openai.com/v1/models', // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
					$api_key,
					static function ( string $model_id ): bool {
						return (
							0 === strpos( $model_id, 'gpt-' ) ||
							0 === strpos( $model_id, 'o1' ) ||
							0 === strpos( $model_id, 'o3' ) ||
							0 === strpos( $model_id, 'chatgpt' )
						);
					}
				);

			case 'deepseek':
				$api_key = ! empty( $this->legacy_keys['deepseek'] ) ? (string) $this->legacy_keys['deepseek'] : '';
				return $this->fetch_openai_compatible_models(
					'https://api.deepseek.com/models', // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
					$api_key
				);

			case 'gemini':
			case 'google':
				$api_key = ! empty( $this->legacy_keys['gemini'] ) ? (string) $this->legacy_keys['gemini'] : '';
				if ( empty( $api_key ) ) {
					return array();
				}

				$url      = 'https://generativelanguage.googleapis.com/v1beta/models'; // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
				$response = wp_remote_get(
					$url,
					array(
						'headers' => array(
							'x-goog-api-key' => $api_key,
						),
						'timeout' => 15,
					)
				);

				if ( is_wp_error( $response ) ) {
					return $response;
				}

				if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
					$body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
					$message = ! empty( $body['error']['message'] ) ? (string) $body['error']['message'] : wp_remote_retrieve_response_message( $response );
					return new \WP_Error( (string) wp_remote_retrieve_response_code( $response ), $message );
				}

				$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
				if ( ! empty( $body['models'] ) && is_array( $body['models'] ) ) {
					foreach ( $body['models'] as $item ) {
						if ( ! empty( $item['name'] ) && is_string( $item['name'] ) ) {
							$methods = $item['supportedGenerationMethods'] ?? array();
							if ( is_array( $methods ) && ( in_array( 'generateContent', $methods, true ) || in_array( 'generateMessage', $methods, true ) ) ) {
								$clean_id     = preg_replace( '#^models/#', '', (string) $item['name'] );
								$display_name = ! empty( $item['displayName'] ) ? (string) $item['displayName'] : $clean_id;

								$models[] = array(
									'id'   => $clean_id,
									'name' => $display_name,
								);
							}
						}
					}
				}
				break;
		}

		return $models;
	}
}
