<?php
/**
 * Bridge between TranslateSense and the Polylang API.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Integrations\Polylang;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bridge between TranslateSense and the Polylang API.
 */
class Polylang_Bridge {

	/**
	 * Check if Polylang is installed and active.
	 */
	public static function is_polylang_active() {
		return function_exists( 'pll_languages_list' ) || defined( 'POLYLANG_VERSION' ) || class_exists( 'Polylang' );
	}

	/**
	 * Check if Polylang custom fields synchronization is enabled.
	 *
	 * When enabled, Polylang automatically copies and synchronizes custom fields (post_meta)
	 * across translations, so custom fields should not be translated independently.
	 *
	 * @return bool
	 */
	public static function is_custom_fields_sync_enabled(): bool {
		if ( ! self::is_polylang_active() ) {
			return false;
		}

		if ( function_exists( 'PLL' ) ) {
			$polylang = PLL();
			if ( is_object( $polylang ) && isset( $polylang->options['sync'] ) && is_array( $polylang->options['sync'] ) ) {
				return in_array( 'post_meta', $polylang->options['sync'], true );
			}
		}

		$pll_options = get_option( 'polylang' );
		if ( is_array( $pll_options ) && ! empty( $pll_options['sync'] ) && is_array( $pll_options['sync'] ) ) {
			return in_array( 'post_meta', $pll_options['sync'], true );
		}

		return false;
	}

	/**
	 * Check if Polylang Media translation is enabled.
	 *
	 * Supports both legacy array options and Polylang 3.7+ ArrayAccess Options objects.
	 *
	 * @return bool
	 */
	public static function is_media_translation_enabled(): bool {
		if ( ! self::is_polylang_active() || ! function_exists( 'PLL' ) ) {
			return false;
		}

		$polylang = PLL();
		if ( ! is_object( $polylang ) || ! isset( $polylang->options ) || empty( $polylang->model->post ) ) {
			return false;
		}

		$options = $polylang->options;
		if ( ( ! is_array( $options ) && ! ( $options instanceof \ArrayAccess ) ) || empty( $options['media_support'] ) ) {
			return false;
		}

		return ! function_exists( 'pll_is_translated_post_type' ) || (bool) pll_is_translated_post_type( 'attachment' );
	}

	/**
	 * Check if a post type is translated / supported by Polylang.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function is_translated_post_type( $post_type ) {
		if ( empty( $post_type ) ) {
			return false;
		}

		if ( self::is_polylang_active() && function_exists( 'pll_is_translated_post_type' ) ) {
			return (bool) pll_is_translated_post_type( $post_type );
		}

		// Fallback for public post types when Polylang isn't fully initialized.
		$public_types = get_post_types( array( 'public' => true ), 'names' );

		return in_array( $post_type, $public_types, true );
	}

	/**
	 * Get all post types supported/translated by Polylang.
	 *
	 * @return array
	 */
	public static function get_translated_post_types() {
		$public_types = get_post_types( array( 'public' => true ), 'names' );
		$translated   = array();

		foreach ( $public_types as $post_type ) {
			if ( self::is_translated_post_type( $post_type ) ) {
				$translated[] = $post_type;
			}
		}

		return ! empty( $translated ) ? $translated : array( 'post', 'page' );
	}

	/**
	 * Get current language slug.
	 *
	 * @return string
	 */
	public static function get_current_language() {
		if ( ! self::is_polylang_active() ) {
			return '';
		}

		if ( function_exists( 'pll_current_language' ) ) {
			return pll_current_language();
		}

		$language = isset( $_GET['language'] ) ? sanitize_text_field( wp_unslash( $_GET['language'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! empty( $language ) ) {
			return $language;
		}

		return '';
	}

	/**
	 * Get configured Polylang languages list.
	 * Returns array of languages: [ [ 'slug' => 'en', 'name' => 'English', 'locale' => 'en_US', 'is_default' => true ], ... ]
	 */
	public static function get_languages() {
		if ( ! self::is_polylang_active() || ! function_exists( 'pll_languages_list' ) ) {
			return array();
		}

		$languages    = pll_languages_list( array( 'fields' => array() ) );
		$default_lang = function_exists( 'pll_default_language' ) ? pll_default_language() : '';

		$result = array();
		if ( ! empty( $languages ) ) {
			foreach ( $languages as $lang ) {
				$flag_url              = $lang->flag_url ?? ( $lang->flag ?? '' );
				$result[ $lang->slug ] = array(
					'slug'       => $lang->slug,
					'name'       => $lang->name,
					'locale'     => $lang->locale,
					'flag'       => is_string( $flag_url ) ? $flag_url : '',
					'is_default' => ( $lang->slug === $default_lang ),
				);
			}
		}

		return $result;
	}

	/**
	 * Get default site language slug.
	 */
	public static function get_default_language() {
		if ( self::is_polylang_active() && function_exists( 'pll_default_language' ) ) {
			return pll_default_language();
		}
		return substr( get_locale(), 0, 2 );
	}

	/**
	 * Get language of a post.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function get_post_language( $post_id ) {
		if ( self::is_polylang_active() && function_exists( 'pll_get_post_language' ) ) {
			return pll_get_post_language( $post_id );
		}
		return self::get_default_language();
	}

	/**
	 * Set language of a post.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $lang_slug Language slug.
	 */
	public static function set_post_language( $post_id, $lang_slug ) {
		if ( self::is_polylang_active() && function_exists( 'pll_set_post_language' ) ) {
			return pll_set_post_language( $post_id, $lang_slug );
		}
		return true;
	}

	/**
	 * Get post translations map (slug => post_id).
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function get_post_translations( $post_id ) {
		if ( self::is_polylang_active() && function_exists( 'pll_get_post_translations' ) ) {
			return pll_get_post_translations( $post_id );
		}
		return array();
	}

	/**
	 * Save translation links between posts.
	 *
	 * @param mixed $translations_array Translations array.
	 */
	public static function save_post_translations( $translations_array ) {
		if ( self::is_polylang_active() && function_exists( 'pll_save_post_translations' ) ) {
			return pll_save_post_translations( $translations_array );
		}
		return true;
	}

	/**
	 * Clear Polylang static page cache.
	 */
	public static function clear_static_page_cache() {
		if ( function_exists( 'PLL' ) ) {
			$polylang = PLL();

			if (
			isset( $polylang->model->languages ) &&
			is_object( $polylang->model->languages ) &&
			is_callable( array( $polylang->model->languages, 'clean_cache' ) )
			) {
				$polylang->model->languages->clean_cache();
			}
		}
	}

	/**
	 * Find the target-language translation for a source post.
	 *
	 * Polylang's translation map is authoritative. The TranslateSense source
	 * marker is a processor fallback for interrupted imports/older plugin builds.
	 *
	 * @param int    $source_post_id Source post ID.
	 * @param string $target_lang    Target language slug.
	 * @return int Target post ID, or 0 when none exists.
	 */
	public static function get_existing_translation_post_id( int $source_post_id, string $target_lang ): int {
		$source_post_id = absint( $source_post_id );
		$target_lang    = sanitize_key( $target_lang );

		if ( $source_post_id <= 0 || '' === $target_lang ) {
			return 0;
		}

		$source_language = self::get_post_language( $source_post_id );
		if ( $source_language && $source_language === $target_lang ) {
			return $source_post_id;
		}

		$translations = (array) self::get_post_translations( $source_post_id );
		$target_id    = isset( $translations[ $target_lang ] ) ? absint( $translations[ $target_lang ] ) : 0;

		if ( $target_id > 0 && $target_id !== $source_post_id ) {
			$target_post = get_post( $target_id );
			if ( $target_post ) {
				return $target_id;
			}
		}

		$searchable_statuses = array_values(
			array_diff(
				get_post_stati( array(), 'names' ),
				array( 'trash', 'auto-draft' )
			)
		);

		$candidate_ids = get_posts(
			array(
				'post_type'              => get_post_type( $source_post_id ),
				'post_status'            => $searchable_statuses,
				'meta_key'               => '_translatesense_source_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'             => $source_post_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'                 => 'ids',
				'posts_per_page'         => 20,
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		foreach ( (array) $candidate_ids as $candidate_id ) {
			$candidate_id = absint( $candidate_id );
			if ( $candidate_id > 0 && $candidate_id !== $source_post_id && self::get_post_language( $candidate_id ) === $target_lang ) {
				return $candidate_id;
			}
		}

		return 0;
	}

	/**
	 * Create or update a translated version of a post.
	 *
	 * @param mixed $source_post_id Source post ID.
	 * @param mixed $target_lang Target language code.
	 * @param mixed $translated_title Translated title.
	 * @param mixed $translated_content Translated content.
	 * @param array $args Arguments.
	 */
	public static function create_or_update_translated_post( $source_post_id, $target_lang, $translated_title, $translated_content, $args = array() ) {
		$source_post_id = absint( $source_post_id );
		$target_lang    = sanitize_key( (string) $target_lang );
		$args           = is_array( $args ) ? $args : array();

		if ( $source_post_id <= 0 || '' === $target_lang ) {
			return new WP_Error( 'invalid_translation_request', __( 'A valid source post and target language are required.', 'translatesense' ) );
		}

		$source_post = get_post( $source_post_id );
		if ( ! $source_post ) {
			return new WP_Error( 'post_not_found', __( 'Source post not found.', 'translatesense' ) );
		}

		// Refuse unsupported target languages before creating or modifying posts.
		if ( function_exists( 'pll_languages_list' ) ) {
			$language_slugs = pll_languages_list( array( 'fields' => 'slug' ) );
			if ( is_array( $language_slugs ) && ! in_array( $target_lang, $language_slugs, true ) ) {
				return new WP_Error( 'invalid_target_language', __( 'The requested target language is not configured in Polylang.', 'translatesense' ) );
			}
		}

		$target_post_id = self::get_existing_translation_post_id( $source_post_id, $target_lang );
		if ( $target_post_id === $source_post_id ) {
			return new WP_Error( 'source_is_target_language', __( 'The source post already belongs to the requested target language.', 'translatesense' ) );
		}

		$is_existing = $target_post_id > 0;
		$target_post = $is_existing ? get_post( $target_post_id ) : null;

		if ( $is_existing && ( ! $target_post instanceof \WP_Post || $target_post->post_type !== $source_post->post_type ) ) {
			return new WP_Error( 'invalid_translation_target', __( 'The existing translated post is not a valid target for this source post.', 'translatesense' ) );
		}

		if ( $is_existing ) {
			$existing_language = self::get_post_language( $target_post_id );
			if ( $existing_language && $existing_language !== $target_lang ) {
				return new WP_Error( 'translation_language_mismatch', __( 'The existing translated post belongs to a different language.', 'translatesense' ) );
			}
		}

		// A translated parent must be used for hierarchical post types.
		$target_parent_id = 0;
		if ( ! empty( $source_post->post_parent ) ) {
			$target_parent_id = self::get_existing_translation_post_id( (int) $source_post->post_parent, $target_lang );
			if ( $target_parent_id === (int) $source_post->post_parent ) {
				$target_parent_id = 0;
			}
		}

		$allowed_statuses = array( 'publish', 'draft', 'pending', 'private', 'future' );

		// Existing translations retain their editorial status. Bulk status
		// preferences apply only to newly inserted target posts.
		$post_status = 'draft';

		if ( $is_existing ) {
			$post_status = $target_post->post_status;
		} else {
			$requested_status = isset( $args['post_status'] )
				? sanitize_key( (string) $args['post_status'] )
				: '';

			if ( 'publish' === $source_post->post_status ) {
				$post_status = in_array( $requested_status, array( 'publish', 'draft' ), true )
					? $requested_status
					: 'publish';
			} else {
				$post_status = in_array( $source_post->post_status, $allowed_statuses, true )
					? $source_post->post_status
					: 'draft';
			}
		}

		$translated_excerpt = isset( $args['post_excerpt'] ) && is_string( $args['post_excerpt'] )
			? $args['post_excerpt']
			: $source_post->post_excerpt;

		if ( $is_existing ) {
			// target-specific slug, status, author, dates and settings.
			$post_data = array(
				'ID'           => $target_post_id,
				'post_title'   => is_string( $translated_title ) && '' !== $translated_title ? $translated_title : $target_post->post_title,
				'post_content' => $translated_content,
				'post_excerpt' => $translated_excerpt,
			);

			// Synchronize parent if a translated parent exists and is not yet set.
			if ( $target_parent_id > 0 && (int) $target_post->post_parent !== $target_parent_id ) {
				$post_data['post_parent'] = $target_parent_id;
			}
		} else {
			$post_data = array(
				'post_title'     => is_string( $translated_title ) && '' !== $translated_title ? $translated_title : $source_post->post_title,
				'post_content'   => $translated_content,
				'post_status'    => $post_status,
				'post_type'      => $source_post->post_type,
				'post_author'    => $source_post->post_author,
				'post_excerpt'   => $translated_excerpt,
				'post_parent'    => $target_parent_id,
				'post_date'      => $source_post->post_date,
				'post_date_gmt'  => $source_post->post_date_gmt,
				'comment_status' => $source_post->comment_status,
				'ping_status'    => $source_post->ping_status,
				'menu_order'     => (int) $source_post->menu_order,
				'post_password'  => $source_post->post_password,
			);
		}

		// Slugs are creation-time data. Never include post_name in an update
		// for an existing translation, even if a caller accidentally passes it.
		if ( ! $is_existing ) {
			$requested_slug = isset( $args['post_name'] ) ? sanitize_title( (string) rawurldecode( $args['post_name'] ) ) : '';

			if ( '' === $requested_slug && isset( $args['post_title'] ) && ! empty( $args['post_title'] ) ) {
				$requested_slug = sanitize_title( $args['post_title'] );
			}

			if ( ! empty( $requested_slug ) ) {
				$post_data['post_name'] = wp_unique_post_slug(
					$requested_slug,
					0,
					$post_status,
					$source_post->post_type,
					$target_parent_id
				);
			}

			// New target post: honor Polylang's post-field synchronization filter.
			$sync_fields = array_keys( $post_data );
			$sync_fields = array_combine( $sync_fields, $sync_fields );

			/**
			 * Filters the post fields copied from the source when creating a translation.
		 *
			 * @param array  $fields      Associative list of allowed post fields.
			 * @param int    $post_id     Source post ID.
			 * @param string $target_lang        Target language slug.
			 * @param bool   $save_group  Whether the translation group is saved.
			 */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Polylang integration filter.
			$sync_fields = apply_filters( 'pll_sync_post_fields', $sync_fields, $source_post_id, $target_lang, true );
			$sync_fields = is_array( $sync_fields ) ? $sync_fields : array();

			$always_keep = array_intersect_key(
				$post_data,
				array_flip( array( 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_type', 'post_status' ) )
			);
			$post_data   = array_merge( array_intersect_key( $post_data, $sync_fields ), $always_keep );

			// WordPress always needs the post type and selected creation status.
			$post_data['post_type']   = $source_post->post_type;
			$post_data['post_status'] = $post_status;
		}

		/**
		 * Fires immediately before TranslateSense inserts or updates a target post.
		 *
		 * @param int    $source_post_id Source post ID.
		 * @param int    $target_post_id Existing target ID, or 0 for a new post.
		 * @param string $target_lang    Target language slug.
		 * @param bool   $is_existing    Whether post is existing.
		 * @param array  $post_data      Prepared wp_insert_post/wp_update_post data.
		 */
		$target_post_id = apply_filters( 'translatesense_before_save_translated_post', $target_post_id, $source_post_id, $target_lang, $is_existing, $post_data );

		$has_target_post = ( $is_existing || $target_post_id > 0 );

		if ( $has_target_post ) {
			if ( ! isset( $post_data['ID'] ) ) {
				$post_data['ID'] = $target_post_id;
			}

			$saved_id = wp_update_post( wp_slash( $post_data ), true );

			if ( is_wp_error( $saved_id ) ) {
				return $saved_id;
			}
			if ( absint( $saved_id ) !== $target_post_id ) {
				return new WP_Error( 'translated_post_update_failed', __( 'The existing translated post could not be updated.', 'translatesense' ) );
			}
		} else {
			$saved_id = wp_insert_post( wp_slash( $post_data ), true );
			if ( is_wp_error( $saved_id ) ) {
				return $saved_id;
			}
			$target_post_id = absint( $saved_id );
		}

		if ( $target_post_id <= 0 ) {
			return new WP_Error( 'translated_post_save_failed', __( 'The translated post could not be saved.', 'translatesense' ) );
		}

		// Language must be assigned before translation group and sync operations.
		self::set_post_language( $target_post_id, $target_lang );
		update_post_meta( $target_post_id, '_translatesense_translated', $target_post_id );
		update_post_meta( $target_post_id, '_translatesense_source_id', $source_post_id );

		$translations                 = (array) self::get_post_translations( $source_post_id );
		$translations[ $target_lang ] = $target_post_id;
		$source_lang                  = self::get_post_language( $source_post_id );
		if ( $source_lang ) {
			$translations[ $source_lang ] = $source_post_id;
		}
		self::save_post_translations( $translations );

		// Synchronize parent on existing translations of any child posts.
		self::update_child_translations_parent( $source_post_id, $target_post_id, $target_lang );

		// Generic taxonomy/meta duplication runs only on first creation.
		$sync_result = Polylang_Synchronizer::synchronize(
			$source_post_id,
			$target_post_id,
			$target_lang,
			! $is_existing,
			array(
				'sync_taxonomies' => empty( $args['skip_taxonomies_sync'] ),
			)
		);

		update_post_meta(
			$target_post_id,
			'_translatesense_sync_status',
			! empty( $sync_result['skipped'] ) ? 'not_required' : ( ! empty( $sync_result['success'] ) ? 'complete' : 'partial' )
		);

		if ( ! empty( $sync_result['warnings'] ) ) {
			update_post_meta( $target_post_id, '_translatesense_sync_warnings', array_map( 'sanitize_text_field', (array) $sync_result['warnings'] ) );
		} else {
			delete_post_meta( $target_post_id, '_translatesense_sync_warnings' );
		}

		if ( 'post' === $source_post->post_type && function_exists( 'is_sticky' ) && function_exists( 'stick_post' ) && function_exists( 'unstick_post' ) ) {
			if ( is_sticky( $source_post_id ) ) {
				stick_post( $target_post_id );
			} else {
				unstick_post( $target_post_id );
			}
		}

		/**
		 * Fires after TranslateSense saves and links a target translation.
		 *
		 * @param int    $source_post_id Source post ID.
		 * @param int    $target_post_id Saved target post ID.
		 * @param string $target_lang    Target language slug.
		 * @param bool   $is_existing    Whether an existing translation was updated.
		 * @param array  $sync_result    Synchronization result and warnings.
		 * @param array  $args           Additional context arguments (provider, in_memory_translations, etc.).
		 */
		$target_post_id = apply_filters( 'translatesense_after_save_translated_post', $target_post_id, $source_post_id, $target_lang, $is_existing, $sync_result, $args );

		return $target_post_id;
	}

	/**
	 * Update the post_parent of any existing translations of the source post's children.
	 *
	 * When a parent post is translated, any child posts that were translated into
	 * the same target language beforehand may still have post_parent = 0.
	 * This finds all child posts of the source post and updates their corresponding
	 * target-language translations to have post_parent = $target_post_id.
	 *
	 * @param int    $source_post_id Source parent post ID.
	 * @param int    $target_post_id Translated parent post ID in the target language.
	 * @param string $target_lang    Target language slug.
	 * @return int Number of child translations updated.
	 */
	public static function update_child_translations_parent( int $source_post_id, int $target_post_id, string $target_lang ): int {
		$source_post_id = absint( $source_post_id );
		$target_post_id = absint( $target_post_id );
		$target_lang    = sanitize_key( $target_lang );

		if ( $source_post_id <= 0 || $target_post_id <= 0 || '' === $target_lang ) {
			return 0;
		}

		$source_post = get_post( $source_post_id );
		if ( ! $source_post ) {
			return 0;
		}

		// Fetch all direct children, including non-public editorial statuses,
		// while excluding posts that are no longer valid translation candidates.
		$searchable_statuses = array_values(
			array_diff(
				get_post_stati( array(), 'names' ),
				array( 'trash', 'auto-draft' )
			)
		);

		$child_ids = get_posts(
			array(
				'post_type'              => $source_post->post_type,
				'post_status'            => $searchable_statuses,
				'post_parent'            => $source_post_id,
				'fields'                 => 'ids',
				'posts_per_page'         => -1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		if ( empty( $child_ids ) || ! is_array( $child_ids ) ) {
			return 0;
		}

		$updated_count = 0;

		foreach ( $child_ids as $child_id ) {
			$child_id = absint( $child_id );
			if ( $child_id <= 0 || $child_id === $source_post_id ) {
				continue;
			}

			// Get the translation of this child post in the same target language.
			$target_child_id = self::get_existing_translation_post_id( $child_id, $target_lang );

			if ( $target_child_id <= 0 || $target_child_id === $child_id || $target_child_id === $target_post_id ) {
				continue;
			}

			$target_child_post = get_post( $target_child_id );
			if ( ! $target_child_post || 'trash' === $target_child_post->post_status ) {
				continue;
			}

			// Verify that the child translation belongs to the expected target language.
			$child_lang = self::get_post_language( $target_child_id );
			if ( $child_lang && $child_lang !== $target_lang ) {
				continue;
			}

			// Update only if post_parent is not already set to $target_post_id.
			if ( (int) $target_child_post->post_parent !== $target_post_id ) {
				$result = wp_update_post(
					array(
						'ID'          => $target_child_id,
						'post_parent' => $target_post_id,
					),
					true
				);

				if ( ! is_wp_error( $result ) ) {
					clean_post_cache( $target_child_id );
					++$updated_count;

					/**
					 * Fires after a child translation's post_parent is updated to match the translated parent.
					 *
					 * @param int    $target_child_id Child translation post ID.
					 * @param int    $target_post_id  Parent translation post ID.
					 * @param int    $child_id        Source child post ID.
					 * @param int    $source_post_id  Source parent post ID.
					 * @param string $target_lang     Target language slug.
					 */
					do_action( 'translatesense_child_translation_parent_updated', $target_child_id, $target_post_id, $child_id, $source_post_id, $target_lang );
				}
			}
		}

		return $updated_count;
	}

	/**
	 * Theme-registered navigation menu locations snapshotted prior to `admin_init`.
	 *
	 * @var array<string, string>|null
	 */
	private static $base_menu_locations = null;

	/**
	 * Verify that the Polylang helpers needed for menu synchronization are loaded.
	 *
	 * @return bool
	 */
	public static function is_menu_sync_ready(): bool {
		return function_exists( 'pll_languages_list' )
			&& function_exists( 'pll_default_language' )
			&& function_exists( 'pll_get_post' )
			&& function_exists( 'pll_get_term' );
	}

	/**
	 * Store the active theme's registered menu locations before Polylang appends
	 * per-language suffixes (`<location>___<lang>`) during `admin_init`.
	 *
	 * @return void
	 */
	public static function capture_nav_menu_locations(): void {
		if ( ! function_exists( 'get_registered_nav_menus' ) ) {
			return;
		}

		$menus = get_registered_nav_menus();
		if ( is_array( $menus ) && ! empty( $menus ) ) {
			self::$base_menu_locations = $menus;
		}
	}

	/**
	 * Return base theme nav menu locations as `[ slug => label ]`.
	 *
	 * @return array<string, string>
	 */
	public static function get_nav_menu_locations(): array {
		$has_snapshot = is_array( self::$base_menu_locations );
		$source       = $has_snapshot
			? self::$base_menu_locations
			: ( function_exists( 'get_registered_nav_menus' ) ? get_registered_nav_menus() : array() );

		if ( ! is_array( $source ) ) {
			return array();
		}

		$clean = array();
		foreach ( $source as $slug => $label ) {
			$slug = (string) $slug;
			if ( ! $has_snapshot ) {
				$parts = explode( '___', $slug, 2 );
				$slug  = $parts[0];
			}

			if ( '' !== $slug && ! isset( $clean[ $slug ] ) ) {
				$clean[ $slug ] = (string) $label;
			}
		}

		return $clean;
	}

	/**
	 * Fetch Polylang's `nav_menus` map (`[ theme ][ location ][ lang ] => menu_id`)
	 * across both legacy array options and Polylang 3.7+ `Options` objects.
	 *
	 * @return array
	 */
	public static function get_polylang_nav_menus(): array {
		if ( function_exists( 'PLL' ) ) {
			$pll = PLL();
			if ( is_object( $pll ) && isset( $pll->options ) ) {
				$opts = $pll->options;
				if ( is_object( $opts ) && method_exists( $opts, 'get' ) ) {
					$value = $opts->get( 'nav_menus' );
					return is_array( $value ) ? $value : array();
				}
				if ( ( is_array( $opts ) || $opts instanceof \ArrayAccess ) && isset( $opts['nav_menus'] ) && is_array( $opts['nav_menus'] ) ) {
					return $opts['nav_menus'];
				}
			}
		}

		$stored = get_option( 'polylang', array() );
		return ( is_array( $stored ) && isset( $stored['nav_menus'] ) && is_array( $stored['nav_menus'] ) )
			? $stored['nav_menus']
			: array();
	}

	/**
	 * Read the raw `nav_menu_locations` array stored in the active theme's `theme_mods`
	 * option, excluding any Polylang language-suffixed keys.
	 *
	 * @param string $theme Active stylesheet slug.
	 * @return array<string, int>
	 */
	private static function get_raw_theme_menu_locations( string $theme ): array {
		$mods = get_option( 'theme_mods_' . $theme );
		if ( ! is_array( $mods ) || empty( $mods['nav_menu_locations'] ) || ! is_array( $mods['nav_menu_locations'] ) ) {
			return array();
		}

		$result = array();
		foreach ( $mods['nav_menu_locations'] as $location => $raw_id ) {
			$location = (string) $location;
			if ( false !== strpos( $location, '___' ) ) {
				continue;
			}
			$result[ $location ] = is_scalar( $raw_id ) ? absint( $raw_id ) : 0;
		}

		return $result;
	}

	/**
	 * Resolve the existing menu ID assigned to a theme location for a language.
	 *
	 * Checks Polylang's option map first, then the active theme's raw `theme_mods`
	 * for the default language only. Returns `0` for unassigned or deleted menus.
	 *
	 * @param string $location Theme location slug.
	 * @param string $lang     Language slug.
	 * @return int
	 */
	public static function get_nav_menu_id_for_location( string $location, string $lang ): int {
		$theme = get_option( 'stylesheet' );
		if ( '' === $location || '' === $lang || ! is_string( $theme ) || '' === $theme ) {
			return 0;
		}

		$nav_menus = self::get_polylang_nav_menus();
		$raw_id    = $nav_menus[ $theme ][ $location ][ $lang ] ?? 0;
		$menu_id   = is_scalar( $raw_id ) ? absint( $raw_id ) : 0;

		if ( ! $menu_id && sanitize_key( (string) self::get_default_language() ) === sanitize_key( $lang ) ) {
			$theme_locs = self::get_raw_theme_menu_locations( $theme );
			$menu_id    = $theme_locs[ $location ] ?? 0;
		}

		if ( $menu_id && ! ( wp_get_nav_menu_object( $menu_id ) instanceof \WP_Term ) ) {
			return 0;
		}

		return $menu_id;
	}

	/**
	 * List every `(location, lang)` pair currently mapped to the given menu ID.
	 *
	 * @param int $menu_id Nav menu term ID.
	 * @return array<int, array{location: string, lang: string}>
	 */
	public static function get_nav_menu_assignments( int $menu_id ): array {
		$menu_id = absint( $menu_id );
		$theme   = get_option( 'stylesheet' );
		if ( ! $menu_id || ! is_string( $theme ) || '' === $theme ) {
			return array();
		}

		$indexed   = array();
		$nav_menus = self::get_polylang_nav_menus();

		foreach ( ( $nav_menus[ $theme ] ?? array() ) as $location => $per_lang ) {
			if ( ! is_array( $per_lang ) ) {
				continue;
			}
			foreach ( $per_lang as $lang => $raw_id ) {
				if ( ( is_scalar( $raw_id ) ? absint( $raw_id ) : 0 ) === $menu_id ) {
					$lang_key                               = sanitize_key( (string) $lang );
					$indexed[ $location . '|' . $lang_key ] = array(
						'location' => (string) $location,
						'lang'     => $lang_key,
					);
				}
			}
		}

		$default_lang = sanitize_key( (string) self::get_default_language() );
		if ( '' !== $default_lang ) {
			foreach ( self::get_raw_theme_menu_locations( $theme ) as $location => $assigned_id ) {
				if ( $assigned_id === $menu_id ) {
					$indexed[ $location . '|' . $default_lang ] = array(
						'location' => $location,
						'lang'     => $default_lang,
					);
				}
			}
		}

		return array_values( $indexed );
	}

	/**
	 * Check whether a menu is currently bound to any active-theme location in Polylang.
	 *
	 * @param int $menu_id Nav menu term ID.
	 * @return bool
	 */
	public static function is_nav_menu_assigned( int $menu_id ): bool {
		return ! empty( self::get_nav_menu_assignments( $menu_id ) );
	}

	/**
	 * Bind a nav menu ID to a Polylang location/language slot (and raw `theme_mods`
	 * when targeting the default language).
	 *
	 * @param string $location Theme location slug.
	 * @param string $lang     Language slug.
	 * @param int    $menu_id  Nav menu term ID.
	 * @return bool
	 */
	public static function assign_nav_menu_location( string $location, string $lang, int $menu_id ): bool {
		$menu_id = absint( $menu_id );
		$lang    = sanitize_key( $lang );
		$theme   = get_option( 'stylesheet' );

		if ( '' === $location || '' === $lang || ! $menu_id || ! is_string( $theme ) || '' === $theme ) {
			return false;
		}

		$nav_menus = self::get_polylang_nav_menus();
		if ( ! isset( $nav_menus[ $theme ] ) || ! is_array( $nav_menus[ $theme ] ) ) {
			$nav_menus[ $theme ] = array();
		}
		if ( ! isset( $nav_menus[ $theme ][ $location ] ) || ! is_array( $nav_menus[ $theme ][ $location ] ) ) {
			$nav_menus[ $theme ][ $location ] = array();
		}
		$nav_menus[ $theme ][ $location ][ $lang ] = $menu_id;

		$saved = false;
		if ( function_exists( 'PLL' ) ) {
			$pll = PLL();
			if ( is_object( $pll ) && isset( $pll->options ) && is_object( $pll->options ) && method_exists( $pll->options, 'set' ) ) {
				$res = $pll->options->set( 'nav_menus', $nav_menus );
				if ( ! is_wp_error( $res ) || empty( $res->errors ) ) {
					$saved = true;
					if ( method_exists( $pll->options, 'save' ) ) {
						$pll->options->save();
					}
				}
			}
		}

		if ( ! $saved ) {
			$stored              = get_option( 'polylang', array() );
			$stored              = is_array( $stored ) ? $stored : array();
			$stored['nav_menus'] = $nav_menus;
			$saved               = update_option( 'polylang', $stored );
		}

		if ( sanitize_key( (string) self::get_default_language() ) === $lang ) {
			$mods = get_option( 'theme_mods_' . $theme );
			$mods = is_array( $mods ) ? $mods : array();
			if ( ! isset( $mods['nav_menu_locations'] ) || ! is_array( $mods['nav_menu_locations'] ) ) {
				$mods['nav_menu_locations'] = array();
			}
			$mods['nav_menu_locations'][ $location ] = $menu_id;
			update_option( 'theme_mods_' . $theme, $mods );
		}

		return (bool) $saved;
	}
}
