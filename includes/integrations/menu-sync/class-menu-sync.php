<?php
/**
 * Polylang navigation menu synchronization.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Integrations\Menu_Sync;

use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Synchronizes the structure of a source navigation menu to other languages.
 *
 * Safety principles:
 * - Disabled unless translatesense_settings['menu_sync'] is truthy.
 * - Only synchronizes after a menu is saved in the admin.
 * - Uses Polylang's real nav-menu storage (`polylang['nav_menus'][theme][location][lang]`
 *   and raw `theme_mods_{theme}` for the default language) via `Polylang_Bridge`.
 * - Uses TranslateSense-owned metadata to track managed menus and items.
 * - Never deletes target menu items or target menus automatically.
 * - Never replaces a target-language menu already assigned to a theme location.
 * - Never links a translated menu item to a source-language or unpublished post/term.
 *
 * Menu item titles and custom URLs are copied only when an item is first
 * created (home links are localized via `pll_home_url()`). Existing target items
 * retain their own title, description, and custom URL.
 *
 * @since 1.0.0
 */
class Menu_Sync {

	/**
	 * Term meta key storing the source menu ID for a managed translated menu.
	 *
	 * @var string
	 */
	const MENU_SOURCE_META = '_translatesense_menu_sync_source';

	/**
	 * Term meta key storing the language slug for a managed menu.
	 *
	 * @var string
	 */
	const MENU_LANGUAGE_META = '_translatesense_menu_sync_language';

	/**
	 * Post meta key storing the source menu-item ID for synced items.
	 *
	 * @var string
	 */
	const ITEM_SOURCE_META = '_translatesense_menu_sync_source_item';

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Prevents recursive synchronization while this class creates or updates
	 * target menus and menu items.
	 *
	 * @var bool
	 */
	private $is_syncing = false;

	/**
	 * Menus touched during the current request, flushed once on `shutdown`.
	 *
	 * @var array<int, bool>
	 */
	private $dirty_menus = array();

	/**
	 * Initialize the singleton instance.
	 *
	 * @return self
	 */
	public static function init(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	public function __construct() {
		// Capture theme nav-menu locations before Polylang mutates them on `admin_init`.
		add_action( 'wp_loaded', array( Polylang_Bridge::class, 'capture_nav_menu_locations' ), 1 );

		// Mark menus dirty during admin saves and flush once after Polylang persists options (priority 1000).
		add_action( 'wp_update_nav_menu', array( $this, 'mark_dirty' ), 20, 1 );
		add_action( 'wp_update_nav_menu_item', array( $this, 'mark_dirty' ), 20, 1 );
		add_action( 'shutdown', array( $this, 'flush_dirty_menus' ), 1001 );
	}

	/**
	 * Queue a saved menu to be synchronized once on `shutdown`.
	 *
	 * @param int $menu_id Saved menu ID.
	 * @return void
	 */
	public function mark_dirty( $menu_id ): void {
		$menu_id = absint( $menu_id );

		if ( $menu_id && ! $this->is_syncing && Utils::is_menu_sync_enabled() ) {
			$this->dirty_menus[ $menu_id ] = true;
		}
	}

	/**
	 * Flush all menus marked dirty during the current request.
	 *
	 * Runs after Polylang persists its `nav_menus` option at `shutdown` priority 1000.
	 *
	 * @return void
	 */
	public function flush_dirty_menus(): void {
		if ( $this->is_syncing || empty( $this->dirty_menus ) ) {
			return;
		}

		$menu_ids          = array_keys( $this->dirty_menus );
		$this->dirty_menus = array();

		foreach ( $menu_ids as $menu_id ) {
			$this->maybe_sync_menu( $menu_id );
		}
	}

	/**
	 * Check the global setting and synchronize a saved menu when enabled.
	 *
	 * @param int $menu_id Saved menu ID.
	 * @return void
	 */
	public function maybe_sync_menu( $menu_id ): void {
		if ( $this->is_syncing || ! Utils::is_menu_sync_enabled() ) {
			return;
		}

		if ( ! is_admin() || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		if ( ! Polylang_Bridge::is_menu_sync_ready() ) {
			return;
		}

		$menu_id = absint( $menu_id );

		if ( ! $menu_id || ! taxonomy_exists( 'nav_menu' ) ) {
			return;
		}

		$source_menu = wp_get_nav_menu_object( $menu_id );

		if ( ! $source_menu || is_wp_error( $source_menu ) ) {
			return;
		}

		/*
		 * If a translated menu is saved, resolve it to its canonical source.
		 * This prevents a target menu from being treated as a new source and
		 * creating a second, duplicate translation group.
		 */
		$canonical_source_id = absint( get_term_meta( $menu_id, self::MENU_SOURCE_META, true ) );

		if ( $canonical_source_id && $canonical_source_id !== $menu_id ) {
			$canonical_menu = wp_get_nav_menu_object( $canonical_source_id );

			if ( $canonical_menu && ! is_wp_error( $canonical_menu ) ) {
				$menu_id     = $canonical_source_id;
				$source_menu = $canonical_menu;
			}
		}

		$assignments     = Polylang_Bridge::get_nav_menu_assignments( $menu_id );
		$source_language = '';
		$locations       = array();

		foreach ( $assignments as $assignment ) {
			if ( '' === $source_language && ! empty( $assignment['lang'] ) ) {
				$source_language = $assignment['lang'];
			}
			if ( ! empty( $assignment['location'] ) && $assignment['lang'] === $source_language ) {
				$locations[] = $assignment['location'];
			}
		}

		if ( '' === $source_language ) {
			$meta_lang = sanitize_key( (string) get_term_meta( $menu_id, self::MENU_LANGUAGE_META, true ) );
			if ( '' !== $meta_lang ) {
				$source_language = $meta_lang;
			}
		}

		if ( '' === $source_language ) {
			// A menu without an explicit Polylang location/language is not a safe source.
			return;
		}

		$languages = pll_languages_list(
			array(
				'hide_empty' => 0,
				'fields'     => 'slug',
			)
		);

		if ( ! is_array( $languages ) || count( $languages ) < 2 ) {
			return;
		}

		$languages = array_values( array_unique( array_filter( array_map( 'sanitize_key', $languages ) ) ) );

		if ( ! in_array( $source_language, $languages, true ) ) {
			return;
		}

		$locations        = array_values( array_unique( $locations ) );
		$this->is_syncing = true;

		try {
			$this->sync_menu( $source_menu, $source_language, $languages, $locations );
		} catch ( \Throwable $throwable ) {
			/**
			 * Allows the plugin to log synchronization failures without
			 * exposing internal errors to the site visitor.
			 *
			 * @param \Throwable $throwable Error.
			 * @param int        $menu_id   Source menu ID.
			 */
			do_action( 'translatesense_menu_sync_error', $throwable, $menu_id );
		} finally {
			$this->is_syncing = false;
		}
	}

	/**
	 * Synchronize a source menu to all other configured languages.
	 *
	 * @param \WP_Term $source_menu     Source menu.
	 * @param string   $source_language Source language slug.
	 * @param string[] $languages       Configured language slugs.
	 * @param string[] $locations       Theme locations assigned to the source menu for `$source_language`.
	 * @return void
	 */
	private function sync_menu( $source_menu, string $source_language, array $languages, array $locations ): void {
		$source_menu_id = absint( $source_menu->term_id );
		$target_menus   = array();

		foreach ( $languages as $language ) {
			if ( $language === $source_language ) {
				continue;
			}

			$target_menu_id = $this->get_or_create_target_menu(
				$source_menu,
				$language,
				$locations
			);

			if ( ! $target_menu_id ) {
				continue;
			}

			$target_menus[ $language ] = $target_menu_id;
		}

		// Persist language on the source menu and source/language links on each target menu.
		update_term_meta( $source_menu_id, self::MENU_LANGUAGE_META, sanitize_key( $source_language ) );

		foreach ( $target_menus as $language => $target_menu_id ) {
			if ( $target_menu_id && $target_menu_id !== $source_menu_id ) {
				update_term_meta( $target_menu_id, self::MENU_SOURCE_META, $source_menu_id );
				update_term_meta( $target_menu_id, self::MENU_LANGUAGE_META, sanitize_key( $language ) );
			}
		}

		$source_items = wp_get_nav_menu_items(
			$source_menu_id,
			array(
				'post_status' => 'publish',
				'orderby'     => 'menu_order',
				'order'       => 'ASC',
			)
		);

		if ( ! is_array( $source_items ) ) {
			return;
		}

		foreach ( $target_menus as $target_language => $target_menu_id ) {
			$this->sync_menu_items(
				$source_items,
				$source_menu_id,
				$target_menu_id,
				$source_language,
				$target_language
			);
		}
	}

	/**
	 * Find an existing Polylang-assigned or TranslateSense-managed target menu, or create one.
	 *
	 * Never replaces a menu already assigned to a theme location for `$target_language`, and
	 * never hijacks an unrelated menu assigned to another location. When a slot is unassigned,
	 * the target menu is assigned in Polylang's `nav_menus` option.
	 *
	 * @param \WP_Term $source_menu     Source menu.
	 * @param string   $target_language Target language slug.
	 * @param string[] $locations       Theme locations assigned to the source menu.
	 * @return int
	 */
	private function get_or_create_target_menu( $source_menu, string $target_language, array $locations ): int {
		$source_menu_id = absint( $source_menu->term_id );
		$target_menu_id = 0;

		// 1. Respect an existing Polylang location assignment for this language.
		foreach ( $locations as $location ) {
			$assigned_id = Polylang_Bridge::get_nav_menu_id_for_location( $location, $target_language );
			if ( $assigned_id && $assigned_id !== $source_menu_id ) {
				$target_menu_id = $assigned_id;
				break;
			}
		}

		// 2. Look up by TranslateSense ownership metadata.
		if ( ! $target_menu_id ) {
			$target_menu_id = $this->find_managed_target_menu( $source_menu_id, $target_language );
		}

		// 3. Reuse an unassigned menu with the generated name, or create a new one.
		if ( ! $target_menu_id ) {
			$language_name = $this->get_language_name( $target_language );
			$menu_name     = sprintf(
			/* translators: 1: source menu name, 2: target language name. */
				__( '%1$s (%2$s)', 'translatesense' ),
				$source_menu->name,
				$language_name
			);

			$existing_by_name = wp_get_nav_menu_object( $menu_name );
			if ( $existing_by_name instanceof \WP_Term ) {
				$existing_id = absint( $existing_by_name->term_id );
				if ( Polylang_Bridge::is_nav_menu_assigned( $existing_id ) ) {
					do_action(
						'translatesense_menu_sync_error',
						new \WP_Error(
							'menu_name_conflict',
							sprintf(
							/* translators: %s: menu name. */
								__( 'A menu named "%s" already exists and is assigned to another location.', 'translatesense' ),
								$menu_name
							)
						),
						$source_menu_id
					);
					return 0;
				}
				$target_menu_id = $existing_id;
			} else {
				$created_menu_id = wp_update_nav_menu_object(
					0,
					array(
						'menu-name' => wp_slash( $menu_name ),
					)
				);

				if ( is_wp_error( $created_menu_id ) || ! $created_menu_id ) {
					do_action(
						'translatesense_menu_sync_error',
						is_wp_error( $created_menu_id ) ? $created_menu_id : new \WP_Error( 'menu_create_failed', __( 'Could not create translated menu.', 'translatesense' ) ),
						$source_menu_id
					);
					return 0;
				}

				$target_menu_id = absint( $created_menu_id );
			}

			update_term_meta( $target_menu_id, self::MENU_SOURCE_META, $source_menu_id );
			update_term_meta( $target_menu_id, self::MENU_LANGUAGE_META, sanitize_key( $target_language ) );
		}

		// Assign the target menu only to locations that are currently unassigned in Polylang.
		foreach ( $locations as $location ) {
			if ( ! Polylang_Bridge::get_nav_menu_id_for_location( $location, $target_language ) ) {
				Polylang_Bridge::assign_nav_menu_location( $location, $target_language, $target_menu_id );
			}
		}

		return absint( $target_menu_id );
	}

	/**
	 * Find a target menu by TranslateSense ownership metadata.
	 *
	 * @param int    $source_menu_id Source menu ID.
	 * @param string $language       Target language.
	 * @return int
	 */
	private function find_managed_target_menu( int $source_menu_id, string $language ): int {
		$menus = get_terms(
			array(
				'taxonomy'               => 'nav_menu',
				'hide_empty'             => false,
				'number'                 => 1,
				'update_term_meta_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array(
						'key'   => self::MENU_SOURCE_META,
						'value' => (string) $source_menu_id,
					),
					array(
						'key'   => self::MENU_LANGUAGE_META,
						'value' => $language,
					),
				),
			)
		);

		if ( is_wp_error( $menus ) || empty( $menus ) ) {
			return 0;
		}

		return absint( $menus[0]->term_id );
	}

	/**
	 * Synchronize source menu items to one target menu.
	 *
	 * Existing target items are updated only when TranslateSense previously
	 * created and marked them as managed. Target-only/manual items are kept.
	 *
	 * @param array  $source_items    Source menu items.
	 * @param int    $source_menu_id  Source menu ID.
	 * @param int    $target_menu_id  Target menu ID.
	 * @param string $source_language Source language slug.
	 * @param string $target_language Target language slug.
	 * @return void
	 */
	private function sync_menu_items( array $source_items, int $source_menu_id, int $target_menu_id, string $source_language, string $target_language ): void {
		$item_map           = array();
		$source_index       = array();
		$claimed_target_ids = array();
		$target_by_source   = array();
		$target_by_key      = array();

		$existing_target_items = wp_get_nav_menu_items(
			$target_menu_id,
			array(
				'post_status' => array( 'publish', 'draft', 'private' ),
			)
		);

		if ( is_array( $existing_target_items ) ) {
			foreach ( $existing_target_items as $target_item ) {
				$target_id = absint( $target_item->ID );
				if ( ! $target_id ) {
					continue;
				}

				$linked_source_id = absint( get_post_meta( $target_id, self::ITEM_SOURCE_META, true ) );
				if ( $linked_source_id && ! isset( $target_by_source[ $linked_source_id ] ) ) {
					$target_by_source[ $linked_source_id ] = $target_id;
				}

				$target_key = $this->get_item_match_key(
					isset( $target_item->type ) ? (string) $target_item->type : '',
					isset( $target_item->object ) ? (string) $target_item->object : '',
					isset( $target_item->object_id ) ? absint( $target_item->object_id ) : 0,
					isset( $target_item->url ) ? (string) $target_item->url : '',
					$target_language
				);

				if ( '' !== $target_key ) {
					$target_by_key[ $target_key ][] = $target_id;
				}
			}
		}

		// Index source items by ID and claim exact source-item-ID matches first.
		foreach ( $source_items as $source_item ) {
			$source_item_id                  = absint( $source_item->ID );
			$source_index[ $source_item_id ] = $source_item;

			if ( isset( $target_by_source[ $source_item_id ] ) ) {
				$matched_id                        = $target_by_source[ $source_item_id ];
				$item_map[ $source_item_id ]       = $matched_id;
				$claimed_target_ids[ $matched_id ] = true;
			}
		}

		foreach ( $source_items as $source_item ) {
			$source_item_id = absint( $source_item->ID );
			$target_item_id = isset( $item_map[ $source_item_id ] ) ? $item_map[ $source_item_id ] : 0;

			$item_data = $this->build_target_item_data( $source_item, $source_language, $target_language );

			if ( is_wp_error( $item_data ) || false === $item_data ) {
				// Keep the target menu untouched when a referenced translation
				// does not exist, is unpublished, or the source item is unsupported.
				continue;
			}

			// Re-link an unclaimed target item with the same destination or switcher
			// (e.g. after recreating a deleted source menu) instead of duplicating it.
			if ( ! $target_item_id ) {
				$match_key = $this->get_item_match_key(
					(string) $item_data['menu-item-type'],
					(string) $item_data['menu-item-object'],
					absint( $item_data['menu-item-object-id'] ),
					isset( $item_data['menu-item-url'] ) ? (string) $item_data['menu-item-url'] : '',
					$target_language
				);

				if ( '' !== $match_key && ! empty( $target_by_key[ $match_key ] ) ) {
					foreach ( $target_by_key[ $match_key ] as $candidate_id ) {
						if ( ! isset( $claimed_target_ids[ $candidate_id ] ) ) {
							$target_item_id                      = $candidate_id;
							$item_map[ $source_item_id ]         = $candidate_id;
							$claimed_target_ids[ $candidate_id ] = true;
							update_post_meta( $candidate_id, self::ITEM_SOURCE_META, $source_item_id );
							break;
						}
					}
				}
			}

			// New menu items are created with parent 0 first. A second pass
			// assigns their translated parents after all IDs are known.
			if ( ! $target_item_id ) {
				$item_data['menu-item-parent-id'] = 0;

				$target_item_id = wp_update_nav_menu_item(
					$target_menu_id,
					0,
					$item_data
				);

				if ( is_wp_error( $target_item_id ) || ! $target_item_id ) {
					do_action(
						'translatesense_menu_sync_error',
						is_wp_error( $target_item_id ) ? $target_item_id : new \WP_Error( 'menu_item_create_failed', __( 'Could not create translated menu item.', 'translatesense' ) ),
						$source_menu_id
					);
					continue;
				}

				update_post_meta( $target_item_id, self::ITEM_SOURCE_META, $source_item_id );
				$this->copy_pll_switcher_meta( $source_item_id, absint( $target_item_id ), $source_item );
				$item_map[ $source_item_id ]                     = absint( $target_item_id );
				$claimed_target_ids[ absint( $target_item_id ) ] = true;
			} else {
				// Preserve the translated title, description, custom URL, and current parent.
				// Update structural/link fields only for managed items.
				$existing = get_post( $target_item_id );

				if ( ! $existing || 'nav_menu_item' !== $existing->post_type ) {
					continue;
				}

				$existing_item = wp_setup_nav_menu_item( $existing );

				if ( ! $existing_item ) {
					continue;
				}

				$existing_classes = is_array( $existing_item->classes )
				? implode( ' ', array_filter( array_map( 'sanitize_html_class', $existing_item->classes ) ) )
				: '';

				$item_data['menu-item-parent-id']   = absint( get_post_meta( $target_item_id, '_menu_item_menu_item_parent', true ) );
				$item_data['menu-item-title']       = wp_slash( (string) $existing_item->title );
				$item_data['menu-item-description'] = wp_slash( (string) $existing_item->description );
				$item_data['menu-item-attr-title']  = wp_slash( (string) $existing_item->attr_title );
				$item_data['menu-item-target']      = (string) $existing_item->target;
				$item_data['menu-item-classes']     = $existing_classes;
				$item_data['menu-item-xfn']         = (string) $existing_item->xfn;

				if ( 'custom' === $source_item->type ) {
					$item_data['menu-item-url'] = esc_url_raw( (string) $existing_item->url );
				}

				$result = wp_update_nav_menu_item(
					$target_menu_id,
					$target_item_id,
					$item_data
				);

				if ( is_wp_error( $result ) ) {
					do_action( 'translatesense_menu_sync_error', $result, $source_menu_id );
				} else {
					$this->copy_pll_switcher_meta( $source_item_id, $target_item_id, $source_item );
				}
			}
		}

		// Set translated parent IDs only after every source item has a target ID.
		// Update meta directly so other menu item fields are never overwritten by
		// wp_update_nav_menu_item() defaults.
		foreach ( $source_items as $source_item ) {
			$source_item_id = absint( $source_item->ID );

			if ( empty( $item_map[ $source_item_id ] ) ) {
				continue;
			}

			$parent_source_id = absint( $source_item->menu_item_parent );
			$target_parent_id = $this->resolve_parent_item_id( $parent_source_id, $source_index, $item_map );
			$target_item_id   = absint( $item_map[ $source_item_id ] );

			// Do not overwrite hierarchy on an item that is no longer linked to a source item.
			if ( ! absint( get_post_meta( $target_item_id, self::ITEM_SOURCE_META, true ) ) ) {
				continue;
			}

			$target_post = get_post( $target_item_id );

			if ( ! $target_post || 'nav_menu_item' !== $target_post->post_type ) {
				continue;
			}

			$current_parent = absint( get_post_meta( $target_item_id, '_menu_item_menu_item_parent', true ) );

			if ( $current_parent !== $target_parent_id ) {
				update_post_meta( $target_item_id, '_menu_item_menu_item_parent', $target_parent_id );
			}
		}
	}

	/**
	 * Resolve the closest synced target ancestor ID using cycle-safe traversal.
	 *
	 * @param int   $parent_source_id Direct source parent item ID.
	 * @param array $source_index     Source items keyed by ID.
	 * @param array $item_map         Mapping of source item ID to target item ID.
	 * @return int Target parent ID, or `0` for top-level.
	 */
	private function resolve_parent_item_id( int $parent_source_id, array $source_index, array $item_map ): int {
		$current_id = absint( $parent_source_id );
		$visited    = array();

		while ( $current_id && ! isset( $visited[ $current_id ] ) ) {
			if ( isset( $item_map[ $current_id ] ) ) {
				return absint( $item_map[ $current_id ] );
			}
			if ( ! isset( $source_index[ $current_id ] ) ) {
				return 0;
			}

				$visited[ $current_id ] = true;
				$current_id             = absint( $source_index[ $current_id ]->menu_item_parent );
		}

		return 0;
	}

	/**
	 * Build target-language menu item data.
	 *
	 * @param \WP_Post $source_item     Source menu item.
	 * @param string   $source_language Source language slug.
	 * @param string   $target_language Target language slug.
	 * @return array|false|\WP_Error
	 */
	private function build_target_item_data( $source_item, string $source_language, string $target_language ) {
		$type        = isset( $source_item->type ) ? $source_item->type : '';
		$object      = isset( $source_item->object ) ? $source_item->object : '';
		$object_id   = isset( $source_item->object_id ) ? absint( $source_item->object_id ) : 0;
		$title       = isset( $source_item->title ) ? (string) $source_item->title : '';
		$description = isset( $source_item->description ) ? (string) $source_item->description : '';
		$attr_title  = isset( $source_item->attr_title ) ? (string) $source_item->attr_title : '';
		$target      = isset( $source_item->target ) ? (string) $source_item->target : '';
		$classes     = isset( $source_item->classes ) && is_array( $source_item->classes )
		? implode( ' ', array_filter( array_map( 'sanitize_html_class', $source_item->classes ) ) )
		: '';
		$xfn         = isset( $source_item->xfn ) ? (string) $source_item->xfn : '';
		$url         = isset( $source_item->url ) ? (string) $source_item->url : '';

		if ( 'post_type' === $type ) {
			if ( function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( $object ) ) {
				if ( ! function_exists( 'pll_get_post' ) ) {
					return false;
				}

				$translated_id = absint( pll_get_post( $object_id, $target_language ) );

				if ( ! $translated_id ) {
					return false;
				}

				if ( function_exists( 'get_post_status' ) && 'publish' !== get_post_status( $translated_id ) ) {
					return false;
				}

				$source_post = get_post( $object_id );
				$target_post = get_post( $translated_id );

				if ( ! $source_post || ! $target_post ) {
					return false;
				}

				$object_id = $translated_id;

				// Automatically use translated title only when source menu label
				// was not manually customized.
				if ( $title === $source_post->post_title ) {
					$title = $target_post->post_title;
				}
			}
		} elseif ( 'taxonomy' === $type ) {
			if ( function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $object ) ) {
				if ( ! function_exists( 'pll_get_term' ) ) {
					return false;
				}

				$translated_id = absint( pll_get_term( $object_id, $target_language ) );

				if ( ! $translated_id ) {
					return false;
				}

				$source_term = get_term( $object_id, $object );
				$target_term = get_term( $translated_id, $object );

				if ( ! $source_term || is_wp_error( $source_term ) || ! $target_term || is_wp_error( $target_term ) ) {
					return false;
				}

				$object_id = $translated_id;

				if ( $title === $source_term->name ) {
					$title = $target_term->name;
				}
			}
		} elseif ( 'custom' === $type ) {
			if ( '#pll_switcher' !== $url && $this->is_home_url( $url, $source_language ) && function_exists( 'pll_home_url' ) ) {
				$target_home = pll_home_url( $target_language );
				if ( is_string( $target_home ) && '' !== $target_home ) {
					$url = $target_home;
				}
			}
		} elseif ( 'post_type_archive' !== $type ) {
			// Unknown menu item types are not copied automatically.
			return false;
		}

		// Custom URLs are copied on first creation (home URLs localized). Existing target URLs
		// are preserved by sync_menu_items().
		$data = array(
			'menu-item-object-id'   => absint( $object_id ),
			'menu-item-object'      => sanitize_key( $object ),
			'menu-item-parent-id'   => 0,
			'menu-item-position'    => absint( $source_item->menu_order ),
			'menu-item-type'        => sanitize_key( $type ),
			'menu-item-title'       => wp_slash( $title ),
			'menu-item-description' => wp_slash( $description ),
			'menu-item-attr-title'  => wp_slash( $attr_title ),
			'menu-item-target'      => sanitize_text_field( $target ),
			'menu-item-classes'     => $classes,
			'menu-item-xfn'         => sanitize_text_field( $xfn ),
			'menu-item-status'      => 'publish',
		);

		if ( 'custom' === $type ) {
			$data['menu-item-url'] = esc_url_raw( $url );
		}

		return $data;
	}

	/**
	 * Copy Polylang language switcher configuration (`_pll_menu_item`) when syncing `#pll_switcher` items.
	 *
	 * @param int      $source_item_id Source menu item ID.
	 * @param int      $target_item_id Target menu item ID.
	 * @param \WP_Post $source_item    Source menu item object.
	 * @return void
	 */
	private function copy_pll_switcher_meta( int $source_item_id, int $target_item_id, $source_item ): void {
		if ( ! isset( $source_item->url ) || '#pll_switcher' !== $source_item->url ) {
			return;
		}

		$pll_meta = get_post_meta( $source_item_id, '_pll_menu_item', true );
		if ( is_array( $pll_meta ) ) {
			update_post_meta( $target_item_id, '_pll_menu_item', $pll_meta );
		}
	}

	/**
	 * Return whether a URL matches either the site root or the source language home URL.
	 *
	 * @param string $url             Candidate URL.
	 * @param string $source_language Source language slug.
	 * @return bool
	 */
	private function is_home_url( string $url, string $source_language ): bool {
		if ( '' === $url ) {
			return false;
		}

		$candidates = array( untrailingslashit( (string) home_url( '/' ) ) );
		if ( function_exists( 'pll_home_url' ) ) {
			$lang_home = pll_home_url( $source_language );
			if ( is_string( $lang_home ) && '' !== $lang_home ) {
				$candidates[] = untrailingslashit( $lang_home );
			}
		}

		return in_array( untrailingslashit( $url ), $candidates, true );
	}

	/**
	 * Build a stable match key for pairing an unlinked target item with a resolved source item.
	 *
	 * @param string $type        Menu item type (`post_type`, `taxonomy`, `custom`, `post_type_archive`).
	 * @param string $object_name Post type or taxonomy slug.
	 * @param int    $object_id   Resolved object ID in the target language.
	 * @param string $url         Item URL (used for custom items and `#pll_switcher`).
	 * @param string $language    Language slug used to normalize home URLs.
	 * @return string Match key, or empty string when the item cannot be matched safely.
	 */
	private function get_item_match_key( string $type, string $object_name, int $object_id, string $url, string $language ): string {
		if ( 'post_type' === $type || 'taxonomy' === $type ) {
			return ( '' !== $object_name && $object_id > 0 ) ? $type . ':' . $object_name . ':' . $object_id : '';
		}

		if ( 'post_type_archive' === $type ) {
			return '' !== $object_name ? 'post_type_archive:' . $object_name : '';
		}

		if ( 'custom' === $type ) {
			$trimmed = trim( $url );
			if ( '' === $trimmed ) {
				return '';
			}
			if ( '#pll_switcher' === $trimmed ) {
				return 'custom:#pll_switcher';
			}
			if ( $this->is_home_url( $trimmed, $language ) ) {
				return 'custom:@home';
			}
			return 'custom:' . untrailingslashit( $trimmed );
		}

		return '';
	}

	/**
	 * Get a human-readable Polylang language name.
	 *
	 * @param string $language Language slug.
	 * @return string
	 */
	private function get_language_name( string $language ): string {
		$languages = Polylang_Bridge::get_languages();

		if ( isset( $languages[ $language ]['name'] ) && '' !== $languages[ $language ]['name'] ) {
			return sanitize_text_field( (string) $languages[ $language ]['name'] );
		}

		return strtoupper( $language );
	}
}
