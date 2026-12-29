<?php
/**
 * Parses post content into translatable strings.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Content\Parser;

use TranslateSense\Includes\Content\Parser\Builders\Base_Builder;
use TranslateSense\Includes\Content\Parser\Builders\Gutenberg_Builder;
use TranslateSense\Includes\Content\Parser\Builders\Elementor_Builder;
use TranslateSense\Includes\Content\Parser\Builders\Classic_Builder;
use TranslateSense\Includes\Admin\Editor_Integration;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\Database\Hashing_Db;
use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Integrations\WC\Product_Attribute_Translator;
use TranslateSense\Includes\Re_Translate\Re_Translate;
use TranslateSense\Includes\Translation\Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core Content Parser Class.
 * Coordinates parsing post content for strings across Gutenberg, Elementor, and Classic builders.
 */
class Content_Parser {

	/**
	 * Registered builder instances.
	 *
	 * @var array<string, Base_Builder>
	 */
	private static $builders = array();

	/**
	 * Whether builders have been initialized.
	 *
	 * @var bool
	 */
	private static $initialized = false;

	/**
	 * Temporary in-memory cache of existing post content before update.
	 *
	 * @var array<int, string>
	 */
	private static $existing_post_content = array();

	/**
	 * Temporary in-memory cache of pre-update post content, title, excerpt, and slug snapshots.
	 *
	 * @var array<int, array{post_content: string, post_title: string, post_excerpt: string, post_name: string}>
	 */
	private static $existing_post_before = array();

	/**
	 * In-memory cache of finalized post IDs during the current request.
	 *
	 * @var array<int, bool>
	 */
	private static $finalized_posts = array();

	/**
	 * Private clean updated post ids cache
	 *
	 * @var array<int, bool>
	 */
	private static $clean_updated_ids = array();

	/**
	 * Initialize the Content Parser subsystem and register hooks.
	 */
	public static function init(): void {
		self::init_builders();
		// Hook before post update to capture existing post_content before it is overwritten in DB.
		add_action( 'post_updated', array( __CLASS__, 'capture_post_updated' ), 10, 3 );

		// Hook into post save lifecycle to check for content modifications.
		add_action( 'save_post', array( __CLASS__, 'handle_save_post' ), 25, 2 );

		// Hook into elementor post save lifecycle to check for element modifications.
		add_action( 'elementor/document/before_save', array( __CLASS__, 'handle_elementor_save_post' ), 10, 2 );
		add_action( 'elementor/document/after_save', array( __CLASS__, 'handle_elementor_after_save_post' ), 10, 2 );

		// Hook into permanent post deletion lifecycle to purge package data.
		add_action( 'before_delete_post', array( __CLASS__, 'handle_delete_post' ), 10, 1 );
	}

	/**
	 * Capture existing post_content from post_updated hook ($post_before).
	 *
	 * @param int      $post_id     Post ID.
	 * @param \WP_Post $post_after  Post object following the update.
	 * @param \WP_Post $post_before Post object before the update.
	 */
	public static function capture_post_updated( int $post_id, \WP_Post $post_after, \WP_Post $post_before ): void {
		self::$existing_post_content[ $post_id ] = (string) $post_before->post_content;
		self::$existing_post_before[ $post_id ]  = array(
			'post_content' => (string) $post_before->post_content,
			'post_title'   => (string) $post_before->post_title,
			'post_excerpt' => (string) $post_before->post_excerpt,
			'post_name'    => (string) $post_before->post_name,
		);
	}

	/**
	 * Initialize default builder parsers.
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
	 * Register or override a builder parser instance.
	 *
	 * @param string       $slug Slug.
	 * @param Base_Builder $builder Builder name.
	 */
	public static function register_builder( string $slug, Base_Builder $builder ): void {
		self::$builders[ sanitize_key( $slug ) ] = $builder;
	}

	/**
	 * Get a builder parser instance by slug.
	 *
	 * @param string $slug Slug.
	 * @return Base_Builder|null
	 */
	public static function get_builder( string $slug ): ?Base_Builder {
		self::init_builders();
		$slug = sanitize_key( $slug );
		return self::$builders[ $slug ] ?? null;
	}

	/**
	 * Automatically detect builder type from post ID or content structure.
	 *
	 * @param mixed $content Content to process.
	 * @param int   $post_id Post ID.
	 * @return string 'gutenberg' | 'elementor' | 'classic'
	 */
	public static function detect_builder( $content = '', int $post_id = 0 ): string {
		if ( $post_id > 0 && class_exists( 'TranslateSense\\Includes\\Admin\\Editor_Integration' ) ) {
			$editor_type = Editor_Integration::get_post_editor_type( $post_id );
			if ( ! empty( $editor_type ) ) {
				return $editor_type;
			}
		}

		// Check Elementor edit mode post meta.
		if ( $post_id > 0 && 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) && defined( 'ELEMENTOR_VERSION' ) ) {
			return 'elementor';
		}

		// Check Gutenberg blocks.
		if ( is_array( $content ) || ( is_string( $content ) && function_exists( 'has_blocks' ) && has_blocks( $content ) ) ) {
			return 'gutenberg';
		}

		return 'classic';
	}

	/**
	 * Parse content for translatable strings using the appropriate builder.
	 *
	 * @param mixed  $content Content string, block array, or Elementor JSON/array.
	 * @param int    $post_id Post ID (optional).
	 * @param string $lang Source language code (optional, auto-detected if empty).
	 * @param string $builder Builder slug (optional, auto-detected if empty).
	 * @return array Extracted strings array
	 */
	public static function parse( $content = '', int $post_id = 0, string $lang = '', string $builder = '' ): array {
		self::init_builders();

		// Auto-detect source language.
		if ( empty( $lang ) && $post_id > 0 && class_exists( 'TranslateSense\\Includes\\Integrations\\Polylang\\Polylang_Bridge' ) ) {
			$lang = Polylang_Bridge::get_post_language( $post_id );
		}

		// If content is empty and post_id is provided, retrieve content from post.
		if ( empty( $content ) && $post_id > 0 ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$content = $post->post_content;
			}
		}

		// Auto-detect builder.
		if ( empty( $builder ) ) {
			$builder = self::detect_builder( $content, $post_id );
		}

		$builder = sanitize_key( $builder );
		if ( 'core' === $builder ) {
			$builder = 'gutenberg';
		}

		$parser = self::get_builder( $builder );
		if ( ! $parser ) {
			$parser = self::get_builder( 'classic' );
		}

		if ( ! $parser ) {
			return array();
		}

		$extracted = array();

		// Save and append core post fields (post_title, post_name, post_excerpt).
		if ( $post_id > 0 && ! empty( $lang ) && class_exists( Hashing_Db::class ) ) {
			$post_obj = get_post( $post_id );
			if ( $post_obj ) {
				$existing_names = array_column( (array) $extracted, 'name' );

				// 1. Post Title
				$title = $post_obj->post_title;
				if ( ! empty( $title ) && '' !== trim( (string) $title ) && ! in_array( 'post_title', $existing_names, true ) ) {
					$title_hash  = Hashing_Db::generate_hash( 'post_title', $title );
					$string_hash = md5( $title );
					$string_id   = Hashing_Db::get_or_create_string_id( $title, $title );
					if ( $string_id > 0 ) {
						Hashing_Db::record_package( $post_id, $lang, $title_hash, $builder, 'post_title', 'Post/Page Title', $title, $title, $string_hash );
						$extracted[] = array(
							'hash'        => $title_hash,
							'name'        => 'post_title',
							'key'         => 'Post/Page Title',
							'source'      => $title,
							'value'       => $title,
							'string_hash' => $string_hash,
						);
					}
				}

				// 2. Post Name (Slug) - Extracted only when slug translation is enabled.
				if ( 'slug_translate' === Utils::get_slug_translation() ) {
					$slug = rawurldecode( $post_obj->post_name );

					if ( ! empty( $slug ) && '' !== trim( (string) $slug ) && ! in_array( 'post_name', $existing_names, true ) ) {
						$slug_hash   = Hashing_Db::generate_hash( 'post_name', $slug );
						$string_hash = md5( $slug );
						$string_id   = Hashing_Db::get_or_create_string_id( $slug, $slug );
						if ( $string_id > 0 ) {
							Hashing_Db::record_package( $post_id, $lang, $slug_hash, $builder, 'post_name', 'Post/Page Slug', $slug, $slug, $string_hash );
							$extracted[] = array(
								'hash'        => $slug_hash,
								'name'        => 'post_name',
								'key'         => 'Post/Page Slug',
								'source'      => $slug,
								'value'       => $slug,
								'string_hash' => $string_hash,
							);
						}
					}
				}

				// 3. Post Excerpt
				$excerpt = $post_obj->post_excerpt;
				if ( ! empty( $excerpt ) && '' !== trim( (string) $excerpt ) && ! in_array( 'post_excerpt', $existing_names, true ) ) {
					$excerpt_hash = Hashing_Db::generate_hash( 'post_excerpt', $excerpt );
					$string_hash  = md5( $excerpt );
					$string_id    = Hashing_Db::get_or_create_string_id( $excerpt, $excerpt );
					if ( $string_id > 0 ) {
						Hashing_Db::record_package( $post_id, $lang, $excerpt_hash, $builder, 'post_excerpt', 'Post/Page Excerpt', $excerpt, $excerpt, $string_hash );
						$extracted[] = array(
							'hash'        => $excerpt_hash,
							'name'        => 'post_excerpt',
							'key'         => 'Post/Page Excerpt',
							'source'      => $excerpt,
							'value'       => $excerpt,
							'string_hash' => $string_hash,
						);
					}
				}

				// 4. WooCommerce product attributes & variation descriptions
				if ( 'product' === $post_obj->post_type ) {
					$wc_extracted = Product_Attribute_Translator::extract_translatable_product_strings( $post_id, (string) $lang, (string) $builder );
					if ( ! empty( $wc_extracted ) ) {
						$extracted = array_merge( $extracted, $wc_extracted );
					}
				}
			}
		}

		$extracted = array_merge( $extracted, $parser->parse( $content, $post_id, $lang ) );

		return array_values( (array) $extracted );
	}

	/**
	 * Check whether is save package.
	 *
	 * @param mixed $post_id Post ID.
	 * @return bool
	 */
	public static function is_save_package( $post_id ): bool {
		if ( ! $post_id ) {
			return false;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return false;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		$is_translated_post = get_post_meta( $post_id, '_translatesense_source_id', true );

		if ( ! empty( $is_translated_post ) && intval( $is_translated_post ) !== intval( $post_id ) ) {
			return false;
		}

		if ( get_post_meta( $post_id, '_translatesense_translated', true ) ) {
			return false;
		}

		// Check all linked Polylang translation posts.
		if ( class_exists( 'TranslateSense\\Includes\\Integrations\\Polylang\\Polylang_Bridge' ) && Polylang_Bridge::is_polylang_active() ) {
			$default_lang = Polylang_Bridge::get_default_language();
			$post_lang    = Polylang_Bridge::get_post_language( $post_id );
			$translations = Polylang_Bridge::get_post_translations( $post_id );

			if ( ! empty( $translations ) && is_array( $translations ) ) {
				foreach ( $translations as $lang => $linked_post_id ) {
					$linked_post_id = (int) $linked_post_id;
					if ( $linked_post_id > 0 && $linked_post_id !== (int) $post_id ) {
						// If any linked post is in Polylang default language and already has packages saved, return false.
						if ( $lang === $default_lang && class_exists( Hashing_Db::class ) && Hashing_Db::has_post_packages( $linked_post_id ) ) {
							return false;
						}
						// If this post is not default language, and another linked post already has packages saved, return false.
						if ( $post_lang !== $default_lang && class_exists( Hashing_Db::class ) && Hashing_Db::has_post_packages( $linked_post_id ) ) {
							return false;
						}
					}
				}
			}
		}

		$post = get_post( $post_id );

		if ( ! $post || 'trash' === $post->post_status || 'auto-draft' === $post->post_status || 'ts_config_post' === $post->post_type ) {
			return false;
		}

		return true;
	}

	/**
	 * Handle Elementor document save action.
	 * Compares new update data with existing saved data for _elementor_data.
	 * If they are not the same, triggers delete_post_packages (does not re-parse content).
	 *
	 * @param \Elementor\Core\DocumentTypes\Page|\Elementor\Core\Base\Document $document Elementor document.
	 * @param array                                                            $data Post data.
	 */
	public static function handle_elementor_save_post( $document, $data ): void {
		if ( ! isset( $data ) || ! is_array( $data ) || count( $data ) === 0 ) {
			return;
		}

		if ( ! $document || ! is_object( $document ) || ! method_exists( $document, 'get_id' ) ) {
			return;
		}

		$post_id = (int) $document->get_id();

		if ( ! self::is_save_package( $post_id ) ) {
			return;
		}

		// Read existing pre-save _elementor_data once for both manifest backfill and change comparison.
		$existing_raw = get_post_meta( $post_id, '_elementor_data', true );

		// Initialize missing baseline manifests on linked TranslateSense targets using pre-save source data
		// so newly inserted widgets are NOT baked into the baseline manifest.
		if ( class_exists( Re_Translate::class ) ) {
			$existing_post = get_post( $post_id );
			Re_Translate::manager()->sync_missing_target_manifests(
				$post_id,
				array(
					'elementor_data' => $existing_raw,
					'post_title'     => $existing_post instanceof \WP_Post ? (string) $existing_post->post_title : '',
					'post_excerpt'   => $existing_post instanceof \WP_Post ? (string) $existing_post->post_excerpt : '',
					'post_name'      => $existing_post instanceof \WP_Post ? (string) $existing_post->post_name : '',
				)
			);
		}

		// Detect source language.
		$lang = Polylang_Bridge::get_post_language( $post_id );

		// Extract new elements data from payload.
		$new_elements = null;
		if ( isset( $data['elements'] ) ) {
			$new_elements = $data['elements'];
		} elseif ( isset( $data[0] ) || isset( $data['elType'] ) ) {
			$new_elements = $data;
		} else {
			// No element tree in payload (e.g. settings-only update), element data did not change.
			$override_meta = array();
			if ( isset( $data['settings']['post_title'] ) && is_string( $data['settings']['post_title'] ) ) {
				$override_meta['post_title'] = $data['settings']['post_title'];
			}
			if ( isset( $data['settings']['post_excerpt'] ) && is_string( $data['settings']['post_excerpt'] ) ) {
				$override_meta['post_excerpt'] = $data['settings']['post_excerpt'];
			}
			self::check_and_delete_changed_metadata_packages( $post_id, null, $override_meta );
			return;
		}

		$new_data_array = is_string( $new_elements ) ? json_decode( $new_elements, true ) : $new_elements;

		// Reuse pre-save _elementor_data already loaded above.
		$existing_data_array = is_string( $existing_raw ) && '' !== trim( $existing_raw )
			? json_decode( $existing_raw, true )
			: ( is_array( $existing_raw ) ? $existing_raw : null );

		// Compare new and existing _elementor_data.
		$is_changed = false;
		if ( empty( $new_data_array ) && empty( $existing_data_array ) ) {
			$is_changed = false;
		} elseif ( empty( $new_data_array ) || empty( $existing_data_array ) ) {
			$is_changed = true;
		} else {
			// Loose comparison on purpose: only values matter here, not key order.
			$is_changed = ( $new_data_array != $existing_data_array ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
		}

		// If new or existing data not same, trigger only delete_post_packages (do not parse here).
		if ( $is_changed && class_exists( Hashing_Db::class ) ) {
			Hashing_Db::delete_post_packages( $post_id, ! empty( $lang ) ? $lang : null, 'elementor' );
		} else {
			// Elements condition is false: delete post_title / post_name package if changed.
			$override_meta = array();
			if ( isset( $data['settings']['post_title'] ) && is_string( $data['settings']['post_title'] ) ) {
				$override_meta['post_title'] = $data['settings']['post_title'];
			}
			if ( isset( $data['settings']['post_excerpt'] ) && is_string( $data['settings']['post_excerpt'] ) ) {
				$override_meta['post_excerpt'] = $data['settings']['post_excerpt'];
			}
			self::check_and_delete_changed_metadata_packages( $post_id, null, $override_meta );
		}
	}

	/**
	 * Handle Elementor document after save action.
	 * Finalizes pending translation metadata only after Elementor has successfully persisted the document.
	 *
	 * @param \Elementor\Core\DocumentTypes\Page|\Elementor\Core\Base\Document|mixed $document Elementor document.
	 * @param array|null                                                             $data     Post data.
	 */
	public static function handle_elementor_after_save_post( $document, $data = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Required by the callback signature or kept for API compatibility.
		if ( ! $document || ! is_object( $document ) || ! method_exists( $document, 'get_id' ) ) {
			return;
		}

		if ( method_exists( $document, 'is_autosave' ) && $document->is_autosave() ) {
			return;
		}

		if ( method_exists( $document, 'is_revision' ) && $document->is_revision() ) {
			return;
		}

		$post_id = (int) $document->get_id();
		if ( $post_id <= 0 ) {
			return;
		}

		self::finalize_pending_translation( $post_id );

		if ( self::is_save_package( $post_id ) && class_exists( Re_Translate::class ) ) {
			Re_Translate::manager()->clear_target_outdated_cache( $post_id );
		}
	}

	/**
	 * Finalize pending translation metadata if pending flag is set.
	 *
	 * @param int $post_id Post ID.
	 * @return bool True if finalized, false otherwise.
	 */
	private static function finalize_pending_translation( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		if ( isset( self::$clean_updated_ids[ $post_id ] ) ) {
			return (bool) self::$clean_updated_ids[ $post_id ];
		}

		// 3. Exclude autosaves and revisions.
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return false;
		}

		// Prevent duplicate processing during the same request lifecycle.
		if ( isset( self::$finalized_posts[ $post_id ] ) ) {
			return (bool) self::$finalized_posts[ $post_id ];
		}

		// 2. Check whether _translatesense_translation_update_pending exists.
		if ( ! metadata_exists( 'post', $post_id, '_translatesense_translation_update_pending' ) ) {
			return false;
		}

		$pending = get_post_meta( $post_id, '_translatesense_translation_update_pending', true );
		if ( empty( $pending ) ) {
			return self::clean_pending_meta_key( false, $post_id );
		}

		// 3. Confirm that the post exists.
		$post = get_post( $post_id );
		if ( ! $post || ! ( $post instanceof \WP_Post ) ) {
			return self::clean_pending_meta_key( false, $post_id );
		}

		$pending_memory_translations = array();
		if ( is_array( $pending ) ) {
			if ( ! isset( $pending['post_id'] ) || $post_id !== (int) $pending['post_id'] ) {
				return self::clean_pending_meta_key( false, $post_id );
			}
			$pending_memory_translations = isset( $pending['in_memory_translation'] ) && is_array( $pending['in_memory_translation'] ) ? $pending['in_memory_translation'] : array();
		} elseif ( ! is_numeric( $pending ) || $post_id !== (int) $pending ) {
			return self::clean_pending_meta_key( false, $post_id );
		}

		// Identify the source and target posts (fallback to Polylang link for pre-existing translations).
		$source_id = absint( get_post_meta( $post_id, '_translatesense_source_id', true ) );
		if ( $source_id <= 0 && class_exists( Editor_Integration::class ) ) {
			$source_id = Editor_Integration::get_source_post_id( $post_id );
			if ( $source_id > 0 && $source_id !== $post_id ) {
				update_post_meta( $post_id, '_translatesense_source_id', $source_id );
			}
		}
		$source_post = $source_id > 0 ? get_post( $source_id ) : null;
		$target_lang = Polylang_Bridge::get_post_language( $post_id );

		if ( $source_id > 0 && $source_post instanceof \WP_Post ) {
			if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'edit_post', $source_id ) ) {
				return false;
			}

			if ( ! empty( $target_lang ) ) {
				self::$finalized_posts[ $post_id ] = false;
				$custom_opts                       = array(
					'in_memory_translations' => $pending_memory_translations,
					'user_id'                => get_current_user_id(),
					'skip_unauthorized'      => true,
				);
				Translate::update_pending_translation( $source_id, $post_id, $custom_opts );
			}
		}

		// 5. Update _translatesense_translated to 1.
		update_post_meta( $post_id, '_translatesense_translated', $post_id );

		// 6. Delete _translatesense_translation_update_pending only after the translated status has been successfully persisted.
		$stored_translated = get_post_meta( $post_id, '_translatesense_translated', true );
		if ( $post_id === (int) $stored_translated ) {
			$status                            = self::clean_pending_meta_key( true, $post_id );
			self::$finalized_posts[ $post_id ] = $status;

			if ( $status && $source_id > 0 && $source_post instanceof \WP_Post ) {
				Re_Translate::handle_after_translate_post( $source_id, $post_id );
			}

			return $status;
		}

		return self::clean_pending_meta_key( false, $post_id );
	}

	/**
	 * Clean pending translation metadata.
	 *
	 * @param bool $status True if cleaned, false otherwise.
	 * @param int  $post_id Post ID.
	 *
	 * @return bool True if cleaned, false otherwise.
	 */
	private static function clean_pending_meta_key( bool $status, int $post_id ): bool {
		self::$clean_updated_ids[ $post_id ] = $status;
		delete_post_meta( $post_id, '_translatesense_translation_update_pending' );
		return $status;
	}

	/**
	 * Handle WordPress save_post action.
	 * Compares new update data with existing saved data for post_content.
	 * If they are not the same, triggers delete_post_packages (does not re-parse content).
	 * If content did not change (delete condition false), deletes post_name or post_title package if value changed.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post Post object.
	 */
	public static function handle_save_post( int $post_id, $post = null ): void {

		self::finalize_pending_translation( $post_id );

		if ( ! self::is_save_package( $post_id ) ) {
			unset( self::$existing_post_content[ $post_id ], self::$existing_post_before[ $post_id ] );
			return;
		}

		if ( ! $post ) {
			$post = get_post( $post_id );
		}

		if ( ! $post ) {
			unset( self::$existing_post_content[ $post_id ], self::$existing_post_before[ $post_id ] );
			return;
		}

		// Detect source language.
		$lang = '';
		if ( class_exists( 'TranslateSense\\Includes\\Integrations\\Polylang\\Polylang_Bridge' ) ) {
			$lang = Polylang_Bridge::get_post_language( $post_id );
		}

		if ( ! $lang ) {
			unset( self::$existing_post_content[ $post_id ], self::$existing_post_before[ $post_id ] );
			return;
		}

		// Detect editor type / builder.
		$builder = self::detect_builder( $post->post_content, $post_id );

		// Elementor content (_elementor_data) and pre-save manifest backfill are handled in handle_elementor_save_post.
		if ( 'elementor' === $builder ) {
			unset( self::$existing_post_content[ $post_id ], self::$existing_post_before[ $post_id ] );
			// If an Elementor post is saved via WP admin, check and delete changed title or slug.
			self::check_and_delete_changed_metadata_packages( $post_id, $post );
			return;
		}

		// Initialize missing baseline manifests using the PRE-SAVE snapshot from post_updated
		// so newly inserted blocks/title/excerpt edits are detected on Re-Translate instead of
		// being baked into the baseline manifest. Only delete cached outdated counts on save;
		// they are lazily recomputed in Bulk and extract-strings.
		$before_snapshot = self::$existing_post_before[ $post_id ] ?? array();
		unset( self::$existing_post_before[ $post_id ] );
		if ( class_exists( Re_Translate::class ) ) {
			if ( ! empty( $before_snapshot ) ) {
				Re_Translate::manager()->sync_missing_target_manifests( $post_id, $before_snapshot );
			} else {
				Re_Translate::manager()->clear_target_outdated_cache( $post_id );
			}
		}

		$existing_content = self::$existing_post_content[ $post_id ] ?? null;
		unset( self::$existing_post_content[ $post_id ] );

		// If there is no existing content recorded (e.g. brand new post), check metadata.
		if ( null === $existing_content ) {
			self::check_and_delete_changed_metadata_packages( $post_id, $post );
			return;
		}

		$new_content = (string) $post->post_content;

		// Normalize line breaks for accurate comparison.
		$normalized_new      = str_replace( "\r\n", "\n", $new_content );
		$normalized_existing = str_replace( "\r\n", "\n", (string) $existing_content );

		// If new or existing data not same, trigger only delete_post_packages (do not parse here).
		if ( $normalized_new !== $normalized_existing && class_exists( Hashing_Db::class ) ) {
			Hashing_Db::delete_post_packages( $post_id, ! empty( $lang ) ? $lang : null, ! empty( $builder ) ? $builder : null );
		} else {
			// Content condition is false: delete post_title / post_name package if value changed.
			self::check_and_delete_changed_metadata_packages( $post_id, $post );
		}
	}

	/**
	 * Check if post_title, post_name, or post_excerpt have changed compared to saved packages,
	 * and simply delete the changed package record(s) so they are automatically
	 * re-extracted during translation without deleting any content block packages.
	 *
	 * @param int           $post_id           Post ID.
	 * @param \WP_Post|null $post              Post object (optional).
	 * @param array         $override_metadata Explicit metadata overrides (optional).
	 * @return bool True if any metadata package was deleted, false otherwise.
	 */
	public static function check_and_delete_changed_metadata_packages(
		int $post_id,
		$post = null,
		array $override_metadata = array()
	): bool {
		if ( $post_id <= 0 || ! class_exists( Hashing_Db::class ) ) {
			return false;
		}

		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		$current_title   = isset( $override_metadata['post_title'] ) ? trim( (string) $override_metadata['post_title'] ) : trim( (string) $post->post_title );
		$current_slug    = isset( $override_metadata['post_name'] ) ? trim( (string) $override_metadata['post_name'] ) : trim( (string) $post->post_name );
		$current_excerpt = isset( $override_metadata['post_excerpt'] ) ? trim( (string) $override_metadata['post_excerpt'] ) : trim( (string) $post->post_excerpt );

		global $wpdb;
		$packages_table = Hashing_Db::get_packages_table();
		$strings_table  = Hashing_Db::get_strings_table();

		// Fetch currently saved post_title, post_name, and post_excerpt packages for this post.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$saved_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.widget_name, s.source_string
				FROM {$packages_table} p
				INNER JOIN {$strings_table} s ON p.string_hash = s.string_hash
				WHERE p.post_id = %d AND p.widget_name IN ('post_title', 'post_name', 'post_excerpt')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $saved_rows ) ) {
			return false;
		}

		$delete_keys = array();
		foreach ( $saved_rows as $row ) {
			if ( 'post_title' === $row['widget_name'] && '' !== $current_title && $current_title !== (string) $row['source_string'] ) {
				$delete_keys[] = 'post_title';
			} elseif ( 'post_name' === $row['widget_name'] && '' !== $current_slug && $current_slug !== (string) $row['source_string'] ) {
				$delete_keys[] = 'post_name';
			} elseif ( 'post_excerpt' === $row['widget_name'] && trim( (string) $row['source_string'] ) !== $current_excerpt ) {
				$delete_keys[] = 'post_excerpt';
			}
		}

		if ( empty( $delete_keys ) ) {
			return false;
		}

		$delete_keys  = array_unique( $delete_keys );
		$placeholders = implode( ',', array_fill( 0, count( $delete_keys ), '%s' ) );
		$params       = array_merge( array( $post_id ), $delete_keys );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$packages_table} WHERE post_id = %d AND widget_name IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		if ( $deleted ) {
			Hashing_Db::cleanup_unused_strings();
		}

		return ! empty( $deleted );
	}

	/**
	 * Handle permanent post deletion.
	 * Removes all stored package records associated with the deleted post.
	 *
	 * @param int $post_id Post ID being permanently deleted.
	 */
	public static function handle_delete_post( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( class_exists( 'TranslateSense\\Includes\\Database\\Hashing_Db' ) ) {
			Hashing_Db::delete_post_packages( $post_id );
		}

		if ( class_exists( Re_Translate::class ) ) {
			Re_Translate::manager()->delete_target_manifests( $post_id );
		}
	}
}
