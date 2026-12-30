<?php
/**
 * Shared base for the translation builders that write translations back to content.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Translation\Builders;

use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Translation\Translate;
use TranslateSense\Includes\Translation\Custom_Fields\Custom_Field_Translator;
use TranslateSense\Includes\Translation\InternalLinks\Internal_Link_Translator;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Synchronizer;
use TranslateSense\Includes\Translation\Media\Media_Translator;
use TranslateSense\Includes\Translation\Taxonomy\Taxonomy_Translator;
use TranslateSense\Includes\Admin\Editor_Integration;
use TranslateSense\Includes\Integrations\WC\WC_Integration;
use TranslateSense\Includes\Integrations\WC\Product_Attribute_Translator;
use TranslateSense\Includes\Re_Translate\Re_Translate;

use WP_Post;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abstract Base Builder for Translation.
 * Handles common post translation routines including title, slug, excerpt, and Polylang post linking.
 */
abstract class Base_Builder {

	/**
	 * Get the builder slug identifier (e.g. 'gutenberg', 'elementor', 'classic').
	 *
	 * @return string
	 */
	abstract public function get_builder_slug(): string;

	/**
	 * Translate builder-specific content structure.
	 * Returns string for block/classic editors or structured data (e.g. array) for page builders.
	 *
	 * @param WP_Post $source_post Source post.
	 * @param string  $source_lang Source language code.
	 * @param string  $target_lang Target language code.
	 * @param array   $custom_opts Custom options.
	 * @return mixed
	 */
	abstract public function translate_content( WP_Post $source_post, string $source_lang, string $target_lang, array $custom_opts = array() );

	/**
	 * Translate post title.
	 *
	 * @param string $title Title.
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param array  $custom_opts Custom options.
	 * @return string
	 */
	public function translate_title( string $title, string $source_lang, string $target_lang, array $custom_opts = array() ): string {
		if ( empty( trim( $title ) ) ) {
			return $title;
		}

		$res = Translate::translate_string(
			$title,
			$source_lang,
			$target_lang,
			'post_title',
			$custom_opts
		);

		return ! empty( $res['translated'] ) ? (string) $res['translated'] : $title;
	}

	/**
	 * Translate post excerpt.
	 *
	 * @param string $excerpt Post excerpt.
	 * @param string $source_lang Source language code.
	 * @param string $target_lang Target language code.
	 * @param array  $custom_opts Custom options.
	 * @return string
	 */
	public function translate_excerpt( string $excerpt, string $source_lang, string $target_lang, array $custom_opts = array() ): string {
		if ( empty( trim( $excerpt ) ) ) {
			return $excerpt;
		}

		$res = Translate::translate_string(
			$excerpt,
			$source_lang,
			$target_lang,
			'post_excerpt',
			$custom_opts
		);

		return ! empty( $res['translated'] ) ? (string) $res['translated'] : $excerpt;
	}

	/**
	 * Execute full post translation workflow for this builder.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $target_lang Target language code.
	 * @param string $provider AI provider ID.
	 * @param array  $in_memory_translations In memory translations.
	 * @param array  $options Options array.
	 * @return array|WP_Error
	 */
	public function translate_post( int $post_id, string $target_lang, string $provider = '', array $in_memory_translations = array(), array $options = array() ) {
		$source_post = get_post( $post_id );
		if ( ! $source_post ) {
			return new WP_Error( 'post_not_found', __( 'Source post not found.', 'translatesense' ), array( 'status' => 404 ) );
		}

		$existing_post_id = Polylang_Bridge::get_existing_translation_post_id( $post_id, $target_lang );
		$is_existing      = $existing_post_id > 0 && $existing_post_id !== $post_id;
		Polylang_Synchronizer::reset_media_tracking();

		$raw_post_status  = sanitize_key( (string) Utils::settings()->get_setting( 'post_status', 'draft' ) );
		$bulk_post_status = in_array( $raw_post_status, array( 'publish', 'draft' ), true ) ? $raw_post_status : 'draft';

		if ( function_exists( 'pll_get_post_language' ) && empty( pll_get_post_language( $post_id, 'slug' ) ) ) {
			return new WP_Error( 'no_language', __( 'The source post does not have a language assigned in Polylang.', 'translatesense' ), array( 'status' => 400 ) );
		}

		// Initialize WooCommerce Integration.
		if ( 'product' === $source_post->post_type ) {
			WC_Integration::translate_wc();
		}

		$source_lang = Polylang_Bridge::get_post_language( $post_id );

		if ( ! $source_lang ) {
			return new WP_Error( 'no_language', __( 'The post does not have a language.', 'translatesense' ), array( 'status' => 400 ) );
		}

		$custom_opts = array();

		if ( ! empty( $provider ) ) {
			$custom_opts['provider'] = $provider;
		}
		if ( ! empty( $in_memory_translations ) && is_array( $in_memory_translations ) ) {
			$custom_opts['in_memory_translations'] = $in_memory_translations;
		}

		/**
		 * Fires before TranslateSense translates a source post for a target language.
		 *
		 * @param int    $post_id          Source post ID.
		 * @param string $target_lang      Target language slug.
		 * @param bool   $is_existing      Whether a target translation already exists.
		 * @param int    $existing_post_id Existing target post ID, if any.
		 */
		do_action( 'translatesense_before_translate_post', $post_id, $target_lang, $is_existing, $existing_post_id );

		// 1. Translate Title & Excerpt.
		$translated_title   = $this->translate_title( $source_post->post_title, $source_lang, $target_lang, $custom_opts );
		$translated_excerpt = $this->translate_excerpt( $source_post->post_excerpt, $source_lang, $target_lang, $custom_opts );

		// Initialize one isolated in-memory manifest collector for this target post.
		$expected_fp     = isset( $options['expected_source_fingerprint'] ) && is_string( $options['expected_source_fingerprint'] )
			? $options['expected_source_fingerprint']
			: '';
		$re_manager      = class_exists( Re_Translate::class ) ? Re_Translate::manager() : null;
		$collector       = $re_manager
			? $re_manager->create_collector( $post_id, $is_existing ? $existing_post_id : 0, $expected_fp )
			: null;
		$created_post_id = 0;

		try {
			$content_opts = $custom_opts;
			if ( null !== $collector ) {
				$content_opts['on_string_translated'] = static function (
					string $raw_source,
					string $filtered_source,
					string $translated_text,
					string $widget_id,
					string $manifest_key = '',
					bool $resolved = true
				) use ( $collector ): void {
					$collector->record_from_translate(
						$raw_source,
						$filtered_source,
						$translated_text,
						$widget_id,
						$manifest_key,
						$resolved
					);
				};
			}

			// Allow style CSS properities temporarily.
			add_filter( 'safe_style_css', array( $this, 'allowed_css_properties' ), 10, 1 );

			// 2. Translate Builder Content
			$translated_content = $this->translate_content( $source_post, $source_lang, $target_lang, $content_opts );

			// Remove filter after translation.
			remove_filter( 'safe_style_css', array( $this, 'allowed_css_properties' ), 10, 1 );

			$wp_post_content = ! empty( $translated_content ) && is_string( $translated_content ) ? $translated_content : $source_post->post_content;

			// Translate internal references (URLs and media) across content strings in batch.
			$translator         = new Internal_Link_Translator();
			$content_batch      = array(
				'post_content' => $wp_post_content,
				'post_excerpt' => $translated_excerpt,
			);
			$translated_batch   = $translator->translate_batch( $content_batch, $target_lang );
			$wp_post_content    = is_string( $translated_batch['post_content'] ?? null ) ? $translated_batch['post_content'] : $wp_post_content;
			$translated_excerpt = is_string( $translated_batch['post_excerpt'] ?? null ) ? $translated_batch['post_excerpt'] : $translated_excerpt;

			$taxonomy_options = array(
				'user_id'             => ( array_key_exists( 'user_id', $options ) && null !== $options['user_id'] ) ? (int) $options['user_id'] : null,
				'enforce_permissions' => array_key_exists( 'enforce_permissions', $options ) ? (bool) $options['enforce_permissions'] : true,
				'skip_unauthorized'   => ! empty( $options['skip_unauthorized'] ),
			);

			// Existing translations are updated in place. Slug and status settings
			// are creation-only and must not overwrite editorial choices on a target.
			$create_args = array(
				'post_excerpt'           => $translated_excerpt,
				'provider'               => $provider,
				'in_memory_translations' => $in_memory_translations,
				'user_id'                => $taxonomy_options['user_id'],
				'enforce_permissions'    => $taxonomy_options['enforce_permissions'],
			);

			if ( 'product' === $source_post->post_type ) {
				Product_Attribute_Translator::set_current_context(
					array(
						'provider'               => $provider,
						'in_memory_translations' => $in_memory_translations,
						'source_lang'            => $source_lang,
						'target_lang'            => $target_lang,
						'user_id'                => $taxonomy_options['user_id'],
						'enforce_permissions'    => $taxonomy_options['enforce_permissions'],
					)
				);
			}

			if ( ! $is_existing ) {
				$create_args['post_status'] = $bulk_post_status;
				$tranlsated_slug            = sanitize_title( Translate::translate_slug( $source_post->post_name, $translated_title, $source_lang, $target_lang, $custom_opts ) );

				if ( ! empty( $tranlsated_slug ) ) {
					$create_args['post_name'] = $tranlsated_slug;
				}
			}

			$include_taxonomies    = ! array_key_exists( 'include_taxonomies', $options ) || ! empty( $options['include_taxonomies'] );
			$translated_taxonomies = array();

			// 3. Resolve taxonomy translations before creating/updating the target post (Bulk workflow only).
			// This ensures Polylang can link existing translated terms during its copy pass.
			if ( $include_taxonomies ) {
				$translated_taxonomies = Taxonomy_Translator::prepare_post_translation(
					$post_id,
					$target_lang,
					(string) $source_lang,
					(string) $provider,
					$in_memory_translations,
					$taxonomy_options
				);

				if ( is_wp_error( $translated_taxonomies ) ) {
					if ( null !== $collector ) {
						$collector->rollback_batch();
					}
					if ( 'product' === $source_post->post_type ) {
						Product_Attribute_Translator::clear_current_context();
					}
					return $translated_taxonomies;
				}
			} else {
				$create_args['skip_taxonomies_sync'] = true;
			}

			// 3b. Resolve featured-image and product gallery media translation before creating/updating the target post.
			$include_media         = Polylang_Bridge::is_media_translation_enabled();
			$featured_media_result = array();
			$gallery_media_result  = array();

			if ( $include_media ) {
				$featured_media_result = Media_Translator::prepare_featured_image_for_post(
					$post_id,
					$target_lang,
					(string) $source_lang,
					(string) $provider,
					$in_memory_translations,
					$taxonomy_options
				);

				if ( 'product' === $source_post->post_type ) {
					$gallery_media_result           = Media_Translator::prepare_product_gallery_for_post(
						$post_id,
						$target_lang,
						(string) $source_lang,
						(string) $provider,
						$in_memory_translations,
						$taxonomy_options
					);
					$create_args['gallery_handled'] = true;
				}
			}

			// 4. Create or update Polylang translated post.
			$created_post_id = Polylang_Bridge::create_or_update_translated_post(
				$post_id,
				$target_lang,
				$translated_title,
				$wp_post_content,
				$create_args
			);

			if ( is_wp_error( $created_post_id ) ) {
				if ( null !== $collector ) {
					$collector->rollback_batch();
				}
				if ( 'product' === $source_post->post_type ) {
					Product_Attribute_Translator::clear_current_context();
				}
				return $created_post_id;
			}

			// 4b. Builder-specific persistence runs after the post and Polylang links exist.
			$this->after_save_post( $created_post_id );

			// Bind collector so `translatesense_after_translate_post` commits it once
			// without re-extracting content. On save failure, roll back staged entries
			// and keep the empty collector registered so the hook does not fall back to
			// full re-extraction and overwrite valid prior manifest state.
			if ( null !== $collector && null !== $re_manager ) {
				if ( ! $this->did_last_save_succeed() ) {
					$collector->rollback_batch();
				}
				$re_manager->register_collector( (int) $created_post_id, $collector );
			}

			Polylang_Synchronizer::attach_translated_media_to_post( $created_post_id );

			$sync_warnings_to_merge = Taxonomy_Translator::get_last_warnings();
			if ( ! empty( $featured_media_result['warning'] ) ) {
				$sync_warnings_to_merge[] = (string) $featured_media_result['warning'];
			}
			if ( ! empty( $gallery_media_result['warnings'] ) && is_array( $gallery_media_result['warnings'] ) ) {
				foreach ( $gallery_media_result['warnings'] as $gallery_warn ) {
					$sync_warnings_to_merge[] = (string) $gallery_warn;
				}
			}
			if ( ! empty( $sync_warnings_to_merge ) ) {
				$existing_warnings = (array) get_post_meta( $created_post_id, '_translatesense_sync_warnings', true );
				update_post_meta( $created_post_id, '_translatesense_sync_warnings', array_values( array_unique( array_merge( $existing_warnings, $sync_warnings_to_merge ) ) ) );
			}

			// Assign resolved translated featured image and product gallery (or clear stale/source safely).
			if ( $include_media ) {
				Media_Translator::assign_featured_image_to_post(
					$created_post_id,
					$featured_media_result,
					$is_existing
				);

				if ( 'product' === get_post_type( $created_post_id ) ) {
					Media_Translator::assign_product_gallery_to_post(
						$created_post_id,
						$gallery_media_result,
						$is_existing
					);
				}
			}

			// Replace copied source-language assignments with resolved target-language terms.
			if ( $include_taxonomies ) {
				$taxonomy_assignment = Taxonomy_Translator::assign_translated_terms(
					$created_post_id,
					$translated_taxonomies,
					$is_existing,
					$post_id,
					$taxonomy_options
				);

				if ( is_wp_error( $taxonomy_assignment ) ) {
					// Never leave source-language terms attached to a newly created target.
					if ( ! $is_existing ) {
						foreach ( array_keys( $translated_taxonomies ) as $failed_taxonomy ) {
							wp_set_object_terms( $created_post_id, array(), $failed_taxonomy, false );
						}
					}
					return $taxonomy_assignment;
				}
			}

			// 5. Apply dynamic custom-field and ACF translation, copy, and copy-once rules.
			Custom_Field_Translator::apply_target_metadata(
				$post_id,
				$created_post_id,
				$source_lang,
				$target_lang,
				$is_existing,
				$custom_opts
			);

			/**
			 * Fires after the complete TranslateSense post translation pipeline.
			 *
			 * @param int    $source_post_id Source post ID.
			 * @param int    $target_post_id Target post ID.
			 * @param string $target_lang    Target language slug.
			 * @param bool   $is_existing    Whether an existing translation was updated.
			 */
			do_action( 'translatesense_after_translate_post', $post_id, $created_post_id, $target_lang, $is_existing );

			$edit_url = Editor_Integration::get_post_edit_link( $created_post_id );

			return array(
				'target_post_id'   => $created_post_id,
				'translated_title' => $translated_title,
				'sync_warnings'    => get_post_meta( $created_post_id, '_translatesense_sync_warnings', true ),
				'edit_url'         => $edit_url,
				'view_url'         => get_permalink( $created_post_id ),
			);
		} finally {
			if ( null !== $re_manager ) {
				$release_id = is_int( $created_post_id ) && $created_post_id > 0 ? $created_post_id : ( $is_existing ? $existing_post_id : 0 );
				if ( $release_id > 0 ) {
					$re_manager->release_collector( $release_id );
				}
			}
		}
	}

	/**
	 * Report whether builder-specific persistence in after_save_post() succeeded.
	 *
	 * @return bool
	 */
	public function did_last_save_succeed(): bool {
		return true;
	}

	/**
	 * Lifecycle method called immediately after target post is inserted/updated.
	 * Override in specific builder (e.g. Elementor_Builder) to update builder-specific meta & settings.
	 *
	 * @param int $target_post_id Target post ID.
	 */
	public function after_save_post( int $target_post_id ): void {
		// Base implementation - can be extended by builders.
	}

	/**
	 * Allow all CSS properties for builder content translation
	 *
	 * @param array $properties Properties.
	 * @return array
	 */
	public function allowed_css_properties( array $properties ): array {
		$layout_styles = array(
			'display',
			'justify-content',
			'align-items',
			'flex-direction',
			'flex-wrap',
			'gap',
			'fill',
		);

		return apply_filters( 'translatesense_allowed_css_properties', array_merge( $properties, $layout_styles ) );
	}
}
