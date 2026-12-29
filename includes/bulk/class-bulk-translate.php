<?php
/**
 * Bulk translation entry points in the admin list tables.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Bulk;

use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\Admin\Admin_Menu;
use TranslateSense\Includes\AI\Ai_Connector_Bridge;
use TranslateSense\Includes\Content\Parser\Taxonomy\Taxonomy_Parser;
use TranslateSense\Includes\Helper\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bulk translation entry points in the admin list tables.
 */
class Bulk_Translate {

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_bulk_assets' ) );
		add_action( 'manage_posts_extra_tablenav', array( __CLASS__, 'render_filter_translate_button' ), 20, 1 );
	}

	/**
	 * Helper to get current Polylang-translatable taxonomy on edit-tags.php when authorized.
	 */
	private static function get_current_screen_translatable_taxonomy(): string {
		global $current_screen, $taxnow;
		$taxonomy = ! empty( $taxnow )
			? sanitize_key( (string) $taxnow )
			: ( $current_screen && ! empty( $current_screen->taxonomy ) ? sanitize_key( (string) $current_screen->taxonomy ) : '' );

		if ( '' === $taxonomy || ! Taxonomy_Parser::is_translatable_taxonomy( $taxonomy ) ) {
			return '';
		}

		$tax_obj = get_taxonomy( $taxonomy );
		if ( ! $tax_obj || ! current_user_can( $tax_obj->cap->manage_terms ) ) {
			return '';
		}

		return $taxonomy;
	}

	/**
	 * Helper to get current post type on edit.php screen.
	 */
	private static function get_current_screen_post_type() {
		global $typenow, $current_screen;
		if ( ! empty( $typenow ) ) {
			return $typenow;
		}
		if ( $current_screen && ! empty( $current_screen->post_type ) ) {
			return $current_screen->post_type;
		}
		if ( isset( $_GET['post_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$type = sanitize_key( wp_unslash( $_GET['post_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( post_type_exists( $type ) ) {
				return $type;
			}
		}
		return 'post';
	}

	/**
	 * Render quick Translate button in top and bottom tablenav (only on Polylang translated post types).
	 *
	 * @param mixed $which Table navigation position, either "top" or "bottom".
	 */
	public static function render_filter_translate_button( $which ) {
		if ( self::is_trash_list_screen() ) {
			return;
		}
		$post_type = self::get_current_screen_post_type();
		if ( ! Polylang_Bridge::is_translated_post_type( $post_type ) ) {
			return;
		}

		$btn_id = ( 'bottom' === $which ) ? 'ts-quick-filter-translate-btn-bottom' : 'ts-quick-filter-translate-btn';
		?>
		<button type="button" id="<?php echo esc_attr( $btn_id ); ?>" class="button button-primary ts-filter-action-btn">
			<span class="dashicons dashicons-translation"></span>
			<?php esc_html_e( 'Bulk Translate', 'translatesense' ); ?>
			<span class="ts-active-pulse-dot" style="display: none;" title="<?php esc_attr_e( 'Background translations running', 'translatesense' ); ?>"></span>
		</button>
		<?php
	}

	/**
	 * Check whether the current user can run bulk media translation on upload.php.
	 *
	 * @return bool
	 */
	private static function can_use_media_bulk_translate(): bool {
		if ( ! Polylang_Bridge::is_media_translation_enabled() ) {
			return false;
		}

		$att_obj = get_post_type_object( 'attachment' );
		if ( ! $att_obj ) {
			return false;
		}

		$edit_cap = ! empty( $att_obj->cap->edit_posts ) ? (string) $att_obj->cap->edit_posts : 'upload_files';
		return current_user_can( 'upload_files' ) && current_user_can( $edit_cap );
	}

	/**
	 * Check whether the current posts list table is viewing the Trash filter.
	 *
	 * @return bool
	 */
	private static function is_trash_list_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post_status = isset( $_GET['post_status'] ) ? sanitize_key( wp_unslash( $_GET['post_status'] ) ) : '';
		return 'trash' === $post_status;
	}

	/**
	 * Enqueue shared translation provider scripts (Chrome AI, AI services, Google Translate).
	 *
	 * @param array $enable_providers Enabled provider slugs.
	 */
	public static function enqueue_provider_scripts( array $enable_providers ): void {
		$assets_ext = sanitize_text_field( TRANSLATESENSE_ASSETS_EXT );

		wp_enqueue_script(
			'translatesense-chrome-languages',
			TRANSLATESENSE_PLUGIN_URL . 'assets/js/translation/providers/chrome-ai/chrome-languages' . $assets_ext . '.js',
			array(),
			TRANSLATESENSE_VERSION,
			true
		);
		wp_enqueue_script(
			'translatesense-chrome-ai',
			TRANSLATESENSE_PLUGIN_URL . 'assets/js/translation/providers/chrome-ai/chrome-built-translate' . $assets_ext . '.js',
			array( 'translatesense-chrome-languages', 'wp-i18n' ),
			TRANSLATESENSE_VERSION,
			true
		);
		wp_set_script_translations( 'translatesense-chrome-ai', 'translatesense', TRANSLATESENSE_PLUGIN_DIR . 'languages' );

		wp_enqueue_script(
			'translatesense-string-modal',
			TRANSLATESENSE_PLUGIN_URL . 'assets/js/translation/string-modal' . $assets_ext . '.js',
			array(),
			TRANSLATESENSE_VERSION,
			true
		);
		wp_enqueue_script(
			'translatesense-google-languages',
			TRANSLATESENSE_PLUGIN_URL . 'assets/js/translation/providers/google-translate/languages' . $assets_ext . '.js',
			array(),
			TRANSLATESENSE_VERSION,
			true
		);
		wp_enqueue_script(
			'translatesense-google-translate',
			TRANSLATESENSE_PLUGIN_URL . 'assets/js/translation/providers/google-translate/google-translate' . $assets_ext . '.js',
			array( 'translatesense-string-modal', 'translatesense-google-languages', 'wp-i18n' ),
			TRANSLATESENSE_VERSION,
			true
		);
		wp_set_script_translations( 'translatesense-google-translate', 'translatesense', TRANSLATESENSE_PLUGIN_DIR . 'languages' );

		if ( in_array( 'google_translate', $enable_providers, true ) ) {
			wp_enqueue_script(
				'translatesense-google-translate-element',
				'https://translate.google.com/translate_a/element.js?cb=TranslateSenseGoogleTranslateElementReady',
				array( 'translatesense-google-translate' ),
				null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- External Google Translate widget loader.
				true
			);
			wp_add_inline_script(
				'translatesense-google-translate-element',
				'window.TranslateSenseGoogleTranslateElementReady = window.TranslateSenseGoogleTranslateElementReady || function () {};',
				'before'
			);
		}

		wp_enqueue_script(
			'translatesense-ai',
			TRANSLATESENSE_PLUGIN_URL . 'assets/js/translation/providers/ai-services/ai-translate' . $assets_ext . '.js',
			array( 'wp-i18n' ),
			TRANSLATESENSE_VERSION,
			true
		);
		wp_set_script_translations( 'translatesense-ai', 'translatesense', TRANSLATESENSE_PLUGIN_DIR . 'languages' );

		wp_enqueue_script(
			'translatesense-providers',
			TRANSLATESENSE_PLUGIN_URL . 'assets/js/translation/providers/index' . $assets_ext . '.js',
			array( 'translatesense-chrome-ai', 'translatesense-google-translate', 'translatesense-ai' ),
			TRANSLATESENSE_VERSION,
			true
		);
	}

	/**
	 * Enqueue assets on edit.php (Polylang translated post types), edit-tags.php (Polylang translated taxonomies),
	 * and upload.php (WordPress Media Library when Polylang Media translation is enabled).
	 *
	 * @param mixed $hook Hook.
	 */
	public static function enqueue_bulk_assets( $hook ) {
		$post_type       = '';
		$taxonomy        = '';
		$is_media_screen = false;

		if ( 'edit.php' === $hook ) {
			if ( self::is_trash_list_screen() ) {
				return;
			}
			$post_type = self::get_current_screen_post_type();
			if ( ! Polylang_Bridge::is_translated_post_type( $post_type ) ) {
				return;
			}
		} elseif ( 'edit-tags.php' === $hook ) {
			$taxonomy = self::get_current_screen_translatable_taxonomy();
			if ( '' === $taxonomy ) {
				return;
			}
		} elseif ( 'upload.php' === $hook ) {
			if ( ! self::can_use_media_bulk_translate() ) {
				return;
			}
			$is_media_screen = true;
		} else {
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

		$asset_file = TRANSLATESENSE_PLUGIN_DIR . 'assets/build/bulk/index.asset.php';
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
			'translatesense-bulk',
			TRANSLATESENSE_PLUGIN_URL . 'assets/build/bulk/index.css',
			array( 'translatesense-common' ),
			$asset['version']
		);

		self::enqueue_provider_scripts( $enable_providers );

		// 5. Bulk Translation React App Bundle
		$bulk_deps = array_merge(
			array( 'jquery', 'translatesense-providers' ),
			$asset['dependencies']
		);

		wp_enqueue_script(
			'translatesense-bulk',
			esc_url( TRANSLATESENSE_PLUGIN_URL . 'assets/build/bulk/index.js' ),
			$bulk_deps,
			$asset['version'],
			true
		);
		wp_set_script_translations( 'translatesense-bulk', 'translatesense', TRANSLATESENSE_PLUGIN_DIR . 'languages' );

		$is_taxonomy_screen = ( '' !== $taxonomy );

		if ( $is_media_screen ) {
			$localized_type = 'media';
			$subtype        = 'attachment';
			$item_label     = __( 'Media', 'translatesense' );
			$item_singular  = __( 'media item', 'translatesense' );
			$item_plural    = __( 'media items', 'translatesense' );
		} elseif ( $is_taxonomy_screen ) {
			$localized_type = 'term';
			$subtype        = $taxonomy;
			$label_obj      = get_taxonomy( $taxonomy );
			$item_label     = ! empty( $label_obj->labels->name ) ? (string) $label_obj->labels->name : 'Terms';
			$item_singular  = strtolower( ! empty( $label_obj->labels->singular_name ) ? (string) $label_obj->labels->singular_name : 'term' );
			$item_plural    = strtolower( $item_label );
		} else {
			$localized_type = 'post';
			$subtype        = $post_type;
			$label_obj      = get_post_type_object( $post_type );
			$item_label     = ! empty( $label_obj->labels->name ) ? (string) $label_obj->labels->name : 'Posts';
			$item_singular  = strtolower( ! empty( $label_obj->labels->singular_name ) ? (string) $label_obj->labels->singular_name : 'post' );
			$item_plural    = strtolower( $item_label );
		}

		wp_localize_script(
			'translatesense-bulk',
			'TranslateSenseBulkData',
			array(
				'type'                      => $localized_type,
				'subtype'                   => $subtype,
				'itemLabel'                 => $item_label,
				'itemSingular'              => $item_singular,
				'itemPlural'                => $item_plural,
				'restUrl'                   => esc_url_raw( rest_url( 'translatesense/v1/' ) ),
				'nonce'                     => wp_create_nonce( 'wp_rest' ),
				'polylangActive'            => Polylang_Bridge::is_polylang_active(),
				'isCustomFieldsSyncEnabled' => Polylang_Bridge::is_custom_fields_sync_enabled(),
				'defaultLanguage'           => Polylang_Bridge::get_default_language(),
				'languages'                 => Polylang_Bridge::get_languages(),
				'defaultProvider'           => $settings['provider'] ?? '',
				'enabledProviders'          => $active_providers,
				'pluginUrl'                 => TRANSLATESENSE_PLUGIN_URL,
				'docsUrl'                   => defined( 'TRANSLATESENSE_DOCS_URL' ) ? TRANSLATESENSE_DOCS_URL : 'https://docs.dragwyb.com/',
				'proUrl'                    => Admin_Menu::get_pro_url( 'bulk_progress_modal', 'retranslate_pro' ),
				'settingsUrl'               => Admin_Menu::get_dashboard_url( 'settings' ),
				'connectorsUrl'             => admin_url( 'options-connectors.php' ),
				'hasOpenAiKey'              => ! empty( $settings['openai_api_key'] ),
				'hasGeminiKey'              => ! empty( $settings['gemini_api_key'] ),
				'hasDeepSeekKey'            => ! empty( $settings['deepseek_api_key'] ),
				'slugTranslation'           => Utils::get_slug_translation( is_array( $settings ) ? $settings : array() ),
				'postStatus'                => ( isset( $settings['post_status'] ) && in_array( sanitize_key( (string) $settings['post_status'] ), array( 'publish', 'draft' ), true ) ) ? sanitize_key( (string) $settings['post_status'] ) : 'draft',
			) + Admin_Menu::get_review_notice_data()
		);
	}
}
