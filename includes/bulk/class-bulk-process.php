<?php
/**
 * Background queue processing for bulk translation.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Bulk;

use TranslateSense\Includes\Content\Parser\Media\Media_Parser;
use TranslateSense\Includes\Content\Parser\Taxonomy\Taxonomy_Parser;
use TranslateSense\Includes\Translation\Translate;
use TranslateSense\Includes\Translation\Media\Media_Translator;
use TranslateSense\Includes\Translation\Taxonomy\Taxonomy_Translator;
use TranslateSense\Includes\Database\Hashing_Db;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\Admin\Admin_Menu;
use TranslateSense\Includes\Admin\Editor_Integration;
use TranslateSense\Includes\Content\Parser\Dom_Filter;
use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Re_Translate\Re_Translate;
use TranslateSense\Includes\Re_Translate\Re_Translate_Change_Detector;
use TranslateSense\Includes\Re_Translate\Re_Translate_Manifest;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-bulk-process-dispatcher.php';

/**
 * Background queue processing for bulk translation.
 */
class Bulk_Process {

	use Bulk_Process_Dispatcher_Trait;

	const AS_HOOK                    = 'translatesense_bulk_process';
	const AS_GROUP                   = 'translatesense';
	const LEGACY_CRON_HOOK           = 'translatesense_bulk_process_cron';
	const LEGACY_IMMEDIATE_CRON_HOOK = 'translatesense_bulk_process_now';
	const WATCHDOG_HOOK              = 'translatesense_bulk_watchdog';
	const WATCHDOG_INTERVAL          = 'translatesense_bulk_watchdog_interval';
	const RUNNING_JOB_TIMEOUT        = 10 * MINUTE_IN_SECONDS;
	const MAX_RETRY_ATTEMPTS         = 5;
	const RETRY_META_OPTION          = 'translatesense_bulk_retry_meta';
	const DIAGNOSTICS_OPTION         = 'translatesense_bulk_diagnostics';
	const TAXONOMY_JOB_TIMEOUT       = 30 * MINUTE_IN_SECONDS;

	/**
	 * Get queue table name.
	 *
	 * @return string
	 */
	final public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'translatesense_queue';
	}

	/**
	 * Compute outdated translation breakdown for an existing target post using the
	 * unmodified Re_Translate API (`Re_Translate_Manifest`, `Re_Translate_Change_Detector`,
	 * and `Re_Translate_Manager`).
	 *
	 * @param int $source_post_id Source post ID.
	 * @param int $target_post_id Existing translated target post ID.
	 * @return array{is_outdated: bool, total: int, modified: int, added: int, removed: int, title: int, excerpt: int, post_name: int, meta_fields: int}
	 */
	private static function get_outdated_details( int $source_post_id, int $target_post_id ): array {
		$empty = array(
			'is_outdated' => false,
			'total'       => 0,
			'modified'    => 0,
			'added'       => 0,
			'removed'     => 0,
			'title'       => 0,
			'excerpt'     => 0,
			'post_name'   => 0,
			'meta_fields' => 0,
		);

		if (
			$source_post_id <= 0
			|| $target_post_id <= 0
			|| ! class_exists( Re_Translate::class )
			|| ! class_exists( Re_Translate_Manifest::class )
			|| ! class_exists( Re_Translate_Change_Detector::class )
			|| ! metadata_exists( 'post', $target_post_id, Re_Translate_Manifest::META_KEY )
		) {
			return $empty;
		}

		$manifest_store = new Re_Translate_Manifest();
		$manifest       = $manifest_store->read( $target_post_id );
		if (
			is_wp_error( $manifest )
			|| ( empty( $manifest['content'] ) && '' === $manifest['title'] && '' === $manifest['excerpt'] && '' === $manifest['post_name'] && empty( $manifest['meta_fields'] ) )
		) {
			return $empty;
		}

		$manager  = Re_Translate::manager();
		$detector = new Re_Translate_Change_Detector( $manifest_store );

		$current_keys = $manager->build_hash_keys( $manager->extract_occurrences( $source_post_id ) );
		$diff         = $detector->diff_hashes( $manifest['content'], $current_keys );

		$modified_count = count( $diff['modified'] );
		$added_count    = count( $diff['added'] );
		$removed_count  = count( $diff['removed'] );

		$cur_title     = $manager->extract_title_hash( $source_post_id );
		$cur_excerpt   = $manager->extract_excerpt_hash( $source_post_id );
		$cur_post_name = $manager->extract_post_name_hash( $source_post_id );

		$title_changed     = ( '' !== $manifest['title'] && '' !== $cur_title && ! hash_equals( strtolower( $manifest['title'] ), strtolower( $cur_title ) ) ) ? 1 : 0;
		$excerpt_changed   = ( '' !== $manifest['excerpt'] && '' !== $cur_excerpt && ! hash_equals( strtolower( $manifest['excerpt'] ), strtolower( $cur_excerpt ) ) ) ? 1 : 0;
		$post_name_changed = ( '' !== $manifest['post_name'] && '' !== $cur_post_name && ! hash_equals( strtolower( $manifest['post_name'] ), strtolower( $cur_post_name ) ) ) ? 1 : 0;

		$meta_changed = 0;
		if ( ! empty( $manifest['meta_fields'] ) ) {
			$current_meta = $manager->extract_meta_fields( $source_post_id );
			foreach ( $manifest['meta_fields'] as $meta_key => $saved_hash ) {
				if ( ! array_key_exists( $meta_key, $current_meta ) || ! hash_equals( strtolower( $saved_hash ), strtolower( $current_meta[ $meta_key ] ) ) ) {
					++$meta_changed;
				}
			}
			foreach ( $current_meta as $meta_key => $cur_hash ) {
				if ( ! array_key_exists( $meta_key, $manifest['meta_fields'] ) ) {
					++$meta_changed;
				}
			}
		}

		$total = $modified_count + $added_count + $removed_count + $title_changed + $excerpt_changed + $post_name_changed + $meta_changed;
		if ( $total <= 0 ) {
			return $empty;
		}

		return array(
			'is_outdated' => true,
			'total'       => $total,
			'modified'    => $modified_count,
			'added'       => $added_count,
			'removed'     => $removed_count,
			'title'       => $title_changed,
			'excerpt'     => $excerpt_changed,
			'post_name'   => $post_name_changed,
			'meta_fields' => $meta_changed,
		);
	}

	/**
	 * Check if a translated post already exists for a post and target language.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $target_lang Target language code.
	 * @return int Target post ID if exists, or 0 if not
	 */
	public static function get_existing_translation_post_id( int $post_id, string $target_lang ): int {
		return Polylang_Bridge::get_existing_translation_post_id(
			absint( $post_id ),
			sanitize_key( $target_lang )
		);
	}

	/**
	 * Filter and deduplicate user-passed post IDs for bulk translation so that
	 * linked translations of the same content are not duplicated in the batch.
	 *
	 * @param array $post_ids Raw or sanitized post IDs passed by the user.
	 * @return int[] Filtered post IDs with linked duplicates removed.
	 */
	public static function filter_linked_posts( array $post_ids ): array {
		$clean_post_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $post_ids )
				)
			)
		);

		if ( empty( $clean_post_ids ) ) {
			return array();
		}

		// If Polylang is not active, posts cannot be linked translations via Polylang.
		if ( ! class_exists( Polylang_Bridge::class ) || ! Polylang_Bridge::is_polylang_active() ) {
			return $clean_post_ids;
		}

		$default_lang = Polylang_Bridge::get_default_language();

		$processed_group_keys = array();
		$filtered_post_ids    = array();
		$selected_lookup      = array_fill_keys( $clean_post_ids, true );
		$filtered_lookup      = array();

		foreach ( $clean_post_ids as $post_id ) {
			if ( $post_id <= 0 ) {
				continue;
			}

			// Retrieve all linked translations for this post.
			$translations = (array) Polylang_Bridge::get_post_translations( $post_id );

			// If no linked translations found, keep the post as-is.
			if ( empty( $translations ) ) {
				if ( ! isset( $filtered_lookup[ $post_id ] ) ) {
					$filtered_post_ids[]         = $post_id;
					$filtered_lookup[ $post_id ] = true;
				}
				continue;
			}

			// Create a unique group key based on sorted translation post IDs.
			$group_ids = array_values( array_unique( array_filter( array_map( 'absint', $translations ) ) ) );
			sort( $group_ids );
			$group_key = implode( '_', $group_ids );

			// If this translation group has already been handled, skip.
			if ( isset( $processed_group_keys[ $group_key ] ) ) {
				continue;
			}
			$processed_group_keys[ $group_key ] = true;

			// Posts from this translation group that were passed in the user's post_ids.
			$selected_in_group = array();
			foreach ( $group_ids as $pid ) {
				if ( isset( $selected_lookup[ $pid ] ) ) {
					$selected_in_group[] = $pid;
				}
			}

			if ( empty( $selected_in_group ) ) {
				continue;
			}

			// Identify default language post ID for this group.
			$default_post_id      = isset( $translations[ $default_lang ] ) ? absint( $translations[ $default_lang ] ) : 0;
			$default_in_user_list = ( $default_post_id > 0 && in_array( $default_post_id, $selected_in_group, true ) );

			// Check which selected posts have package strings saved in translatesense_packages.
			$posts_with_packages = array();
			if ( class_exists( Hashing_Db::class ) ) {
				foreach ( $selected_in_group as $pid ) {
					if ( Hashing_Db::has_post_packages( $pid ) ) {
						$posts_with_packages[] = $pid;
					}
				}
			}

			$chosen_id = 0;

			if ( ! empty( $posts_with_packages ) ) {
				if ( $default_in_user_list && in_array( $default_post_id, $posts_with_packages, true ) ) {
					$chosen_id = $default_post_id;
				} else {
					$chosen_id = $posts_with_packages[0];
				}
			} elseif ( $default_in_user_list ) {
					$chosen_id = $default_post_id;
			} else {
				$chosen_id = $selected_in_group[0];
			}

			if ( $chosen_id > 0 && ! isset( $filtered_lookup[ $chosen_id ] ) ) {
				$filtered_post_ids[]           = $chosen_id;
				$filtered_lookup[ $chosen_id ] = true;
			}
		}

		return $filtered_post_ids;
	}

	/**
	 * Create batch.
	 *
	 * @param array  $post_ids Post ids.
	 * @param array  $target_languages List of target language codes.
	 * @param string $provider AI provider ID.
	 * @param array  $options Options array.
	 * @return array
	 */
	public static function create_batch( array $post_ids, array $target_languages, string $provider = 'openai', array $options = array() ): array {
		global $wpdb;

		$table          = self::get_table_name();
		$batch_id       = wp_generate_uuid4();
		$provider       = Utils::normalize_provider( $provider );
		$provider_check = Utils::validate_enabled_provider( $provider );

		if ( is_wp_error( $provider_check ) ) {
			return array(
				'batch_id'   => '',
				'total_jobs' => 0,
				'jobs'       => array(),
				'post_ids'   => array(),
				'is_backend' => false,
				'provider'   => '',
				'error'      => $provider_check->get_error_message(),
			);
		}

		$subtype = sanitize_key( (string) ( $options['subtype'] ?? '' ) );
		$type    = sanitize_key( (string) ( $options['type'] ?? '' ) );
		if ( 'media' === $type || 'attachment' === $subtype ) {
			$type    = 'media';
			$subtype = 'attachment';
		} elseif ( 'term' !== $type && '' !== $subtype && taxonomy_exists( $subtype ) ) {
			$type = 'term';
		} elseif ( 'term' !== $type ) {
			$type = 'post';
		}

		$is_term  = ( 'term' === $type );
		$is_media = ( 'media' === $type );
		if ( $is_term && '' === $subtype && ! empty( $post_ids ) ) {
			$first_term = get_term( absint( reset( $post_ids ) ) );
			if ( $first_term instanceof \WP_Term ) {
				$subtype = sanitize_key( (string) $first_term->taxonomy );
			}
		}

		if ( $is_term && ( '' === $subtype || ! Taxonomy_Parser::is_translatable_taxonomy( $subtype ) ) ) {
			return array(
				'batch_id'   => '',
				'type'       => 'term',
				'subtype'    => $subtype,
				'total_jobs' => 0,
				'jobs'       => array(),
				'post_ids'   => array(),
				'is_backend' => false,
				'provider'   => $provider,
				'error'      => __( 'The selected taxonomy is not registered or supported for translation in Polylang.', 'translatesense' ),
			);
		}

		if ( $is_media && ! Polylang_Bridge::is_media_translation_enabled() ) {
			return array(
				'batch_id'   => '',
				'type'       => 'media',
				'subtype'    => 'attachment',
				'total_jobs' => 0,
				'jobs'       => array(),
				'post_ids'   => array(),
				'is_backend' => false,
				'provider'   => $provider,
				'error'      => __( 'Polylang Media translation is not enabled.', 'translatesense' ),
			);
		}

		$is_chrome_ai = Utils::is_browser_provider( $provider );
		$is_backend   = ! $is_chrome_ai && ! $is_term && ! $is_media;

		if ( $is_term ) {
			$filtered_terms = Taxonomy_Parser::filter_linked_terms( $post_ids, $subtype );
			$ordered_terms  = Taxonomy_Parser::order_terms_parent_first( $filtered_terms, $subtype );
			$post_ids       = array_keys( $ordered_terms );
		} elseif ( $is_media ) {
			$post_ids = Media_Parser::filter_linked_attachments( $post_ids );
		} else {
			$post_ids = self::filter_linked_posts( $post_ids );
		}

		$now_utc          = gmdate( 'Y-m-d H:i:s' );
		$created_by       = absint( get_current_user_id() );
		$item_type        = $is_term ? 'taxonomy' : ( $is_media ? 'media' : 'post' );
		$created_jobs     = array();
		$has_pending_jobs = false;
		$languages        = ( ! $is_term && ! $is_media ) ? Polylang_Bridge::get_languages() : array();
		$seen_pairs       = array();
		$cutoff           = time() - DAY_IN_SECONDS;
		$cutoff_mysql     = gmdate( 'Y-m-d H:i:s', $cutoff );
		$target_languages = array_values( array_unique( $target_languages ) );

		$unused_job_response_keys = array(
			'batch_id'     => true,
			'item_type'    => true,
			'created_by'   => true,
			'sent_data'    => true,
			'receive_data' => true,
			'updated_at'   => true,
		);

		foreach ( $post_ids as $p_id ) {
			$item_id          = (int) $p_id;
			$source_term      = $is_term ? get_term( $item_id, $subtype ) : null;
			$source_post      = ! $is_term ? get_post( $item_id ) : null;
			$source_item_lang = '';

			if ( $is_term ? ( ! $source_term instanceof \WP_Term ) : ( ! $source_post instanceof \WP_Post || ( $is_media && 'attachment' !== $source_post->post_type ) ) ) {
				continue;
			}
			$item_subtype = $is_term ? (string) $source_term->taxonomy : (string) $source_post->post_type;

			$item_has_language = true;
			if ( $is_term ) {
				if ( function_exists( 'pll_get_term_language' ) ) {
					$source_item_lang = pll_get_term_language( $item_id, 'slug' );
					if ( empty( $source_item_lang ) ) {
						$item_has_language = false;
					}
				}
			} elseif ( function_exists( 'pll_get_post_language' ) ) {
					$source_item_lang = pll_get_post_language( $item_id, 'slug' );
				if ( empty( $source_item_lang ) ) {
					$item_has_language = false;
				}
			}

			$source_edit_url = $is_term
				? (string) get_edit_term_link( $item_id, $item_subtype )
				: (string) get_edit_post_link( $item_id, 'raw' );

			foreach ( $target_languages as $lang ) {
				if ( ! is_string( $lang ) || is_numeric( $lang ) ) {
					continue;
				}

				$target_lang = sanitize_key( $lang );

				if ( '' === $target_lang || ( $item_has_language && $source_item_lang === $target_lang ) ) {
					continue;
				}

				$pair_key = $item_id . ':' . $target_lang;
				if ( isset( $seen_pairs[ $pair_key ] ) ) {
					continue;
				}
				$seen_pairs[ $pair_key ] = true;

				if ( ! $is_term && ! $is_media && $item_has_language ) {
					// A recent pending or active job already covers this post and language.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$pending_job_id = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT id FROM {$table} WHERE post_id = %d AND item_type = %s AND target_language = %s AND status IN ('pending', 'running') AND created_at >= %s AND provider IN ('openai', 'gemini', 'deepseek', 'claude') ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							$item_id,
							$item_type,
							$target_lang,
							$cutoff_mysql
						)
					);
					if ( $pending_job_id ) {
						continue;
					}
				}

				$error_message      = null;
				$is_trashed_target  = false;
				$outdated_details   = array();
				$is_outdated_target = false;

				if ( ! $item_has_language ) {
					$job_status      = 'skipped';
					$progress_status = 'No Language';
					$error_message   = 'no_language';
					$target_post_id  = 0;
				} elseif ( $source_term instanceof \WP_Term ) {
					$term_state          = Taxonomy_Translator::term_has_completed_translation( $item_id, $source_term->taxonomy, $target_lang );
					$existing_target_id  = (int) $term_state['target_term_id'];
					$has_existing_target = $term_state['exists'] && ! $term_state['is_same_lang'] && $existing_target_id > 0;
					$should_skip         = $term_state['is_same_lang'] || ( $term_state['exists'] && ! $term_state['needs_update'] );

					$job_status      = $should_skip ? 'already_exists' : 'processing';
					$progress_status = $term_state['is_same_lang']
						? 'Source term already uses target language'
						: ( $has_existing_target
							? ( $term_state['needs_update'] ? 'Queued to update existing translation' : 'Already exists' )
							: 'Queued' );
					$target_post_id  = $has_existing_target ? $existing_target_id : 0;
				} elseif ( $is_media ) {
					$media_state         = Media_Translator::attachment_has_completed_translation( $item_id, $target_lang );
					$existing_target_id  = (int) $media_state['target_attachment_id'];
					$has_existing_target = $media_state['exists'] && ! $media_state['is_same_lang'] && $existing_target_id > 0;
					$should_skip         = $media_state['is_same_lang'] || ( $media_state['exists'] && ! $media_state['needs_update'] );

					$job_status      = $should_skip ? 'already_exists' : 'processing';
					$progress_status = $media_state['is_same_lang']
						? 'Source media already uses target language'
						: ( $has_existing_target
							? ( $media_state['needs_update'] ? 'Queued to update existing translation' : 'Already exists' )
							: 'Queued' );
					$target_post_id  = $has_existing_target ? $existing_target_id : 0;
				} else {
					$existing_trans_id   = self::get_existing_translation_post_id( $item_id, $target_lang );
					$is_same_lang        = ( $existing_trans_id > 0 && $existing_trans_id === $item_id );
					$has_existing_target = $existing_trans_id > 0 && $existing_trans_id !== $item_id;
					$target_post_id      = $has_existing_target ? $existing_trans_id : 0;
					$target_lang_name    = ! empty( $languages[ $target_lang ]['name'] )
						? sanitize_text_field( (string) $languages[ $target_lang ]['name'] )
						: strtoupper( $target_lang );

					$job_status      = $existing_trans_id ? 'already_exists' : 'pending';
					$progress_status = $is_same_lang
						? 'Source already uses target language'
						: ( $has_existing_target ? 'Already exists' : 'Queued' );

					if ( $has_existing_target ) {
						$existing_post   = get_post( $existing_trans_id );
						$existing_status = ( $existing_post instanceof \WP_Post ) ? (string) $existing_post->post_status : '';

						if ( 'trash' === $existing_status ) {
							$is_trashed_target = true;
							$progress_status   = 'Already Exist in Trash';
							$error_message     = sprintf(
								/* translators: %s: Target language name */
								__( 'This post already has a %s translation in the Trash. Delete the existing translated post first if you want to translate it again.', 'translatesense' ),
								$target_lang_name
							);
						} else {
							$details = self::get_outdated_details( $item_id, $existing_trans_id );
							if ( ! empty( $details['is_outdated'] ) ) {
								$is_outdated_target = true;
								$outdated_details   = $details;
								$progress_status    = 'outdated';
							}
						}
					}
				}

				$insert_data = array(
					'batch_id'          => $batch_id,
					'item_type'         => $item_type,
					'post_id'           => $item_id,
					'created_by'        => $created_by,
					'target_language'   => $target_lang,
					'provider'          => $provider,
					'status'            => $job_status,
					'progress_status'   => $progress_status,
					'total_strings'     => 0,
					'completed_strings' => 0,
					'sent_data'         => null,
					'receive_data'      => null,
					'error_message'     => $error_message,
					'target_post_id'    => $target_post_id,
					'created_at'        => $now_utc,
					'updated_at'        => $now_utc,
				);

				$temp_data = array();

				if ( $source_term instanceof \WP_Term ) {
					$target_term_obj                = $has_existing_target ? get_term( $target_post_id, $source_term->taxonomy ) : null;
					$temp_data['editor_type']       = 'taxonomy';
					$temp_data['post_title']        = ! empty( $source_term->name ) ? Dom_Filter::decode_html_string( $source_term->name ) : sprintf( '#%d', $item_id );
					$temp_data['target_post_title'] = ( $target_term_obj instanceof \WP_Term ) ? Dom_Filter::decode_html_string( $target_term_obj->name ) : '';
					$temp_data['view_url']          = $has_existing_target ? self::get_safe_term_link( $target_post_id, $source_term->taxonomy ) : '';
					$temp_data['edit_url']          = $has_existing_target ? (string) get_edit_term_link( $target_post_id, $source_term->taxonomy ) : '';
				} else {
					$raw_source_title               = get_the_title( $item_id );
					$raw_target_title               = $has_existing_target ? get_the_title( $target_post_id ) : '';
					$temp_data['editor_type']       = $is_media ? 'media' : Editor_Integration::get_post_editor_type( $has_existing_target ? $target_post_id : $item_id );
					$temp_data['post_title']        = ! empty( $raw_source_title ) ? Dom_Filter::decode_html_string( $raw_source_title ) : sprintf( '#%d', $item_id );
					$temp_data['target_post_title'] = ! empty( $raw_target_title ) ? Dom_Filter::decode_html_string( $raw_target_title ) : '';
					$temp_data['view_url']          = ( $has_existing_target && ! $is_trashed_target )
						? ( $is_media ? Utils::get_safe_attachment_url( $target_post_id ) : get_permalink( $target_post_id ) )
						: '';
					$temp_data['edit_url']          = ( $has_existing_target && $target_post_id && ! $is_trashed_target )
						? ( $is_media ? (string) get_edit_post_link( $target_post_id, 'raw' ) : Editor_Integration::get_post_edit_link( $target_post_id ) )
						: '';
				}

				// Existing translations are informational only; do not persist them as
				// queue jobs because there is no work left for the batch to process.

				if ( 'already_exists' === $job_status ) {
					$temp_data['is_outdated']      = $is_outdated_target;
					$temp_data['outdated_details'] = $is_outdated_target ? $outdated_details : null;
					$temp_data['pro_url']          = $is_outdated_target ? Admin_Menu::get_pro_url( 'bulk_progress_modal', 'retranslate_pro' ) : '';
					if ( $is_outdated_target ) {
						$insert_data['progress_status'] = __( 'Post is outdated. To translate this post again, you need the Pro version.', 'translatesense' );
					}
					$created_jobs[] = array_diff_key( array_merge( $insert_data, $temp_data ), $unused_job_response_keys );
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				if ( false === $wpdb->insert( $table, $insert_data, array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s' ) ) ) {
					continue;
				}

				$job_id = (int) $wpdb->insert_id;
				if ( $job_id <= 0 ) {
					continue;
				}

				if ( 'pending' === $job_status ) {
					$has_pending_jobs = true;
				}

				$insert_data['id']              = $job_id;
				$insert_data['source_edit_url'] = $source_edit_url;
				$insert_data['created_at']      = str_replace( ' ', 'T', $now_utc ) . 'Z';

				$created_jobs[] = array_diff_key( array_merge( $insert_data, $temp_data ), $unused_job_response_keys );
			}
		}

		// If backend post queue needs Action Scheduler, enqueue and trigger dispatch.
		if ( $is_backend && $has_pending_jobs && self::has_pending_or_running_jobs() ) {
			self::schedule_cron_if_needed();
			self::trigger_async_cron();
		}

		return array(
			'batch_id' => $batch_id,
			'jobs'     => $created_jobs,
		);
	}

	/**
	 * Authorize a user to retry a queued job row.
	 *
	 * Verifies batch ownership (or `manage_options` for cross-user/legacy batches)
	 * and validates that the retrying user holds all required source, target creation,
	 * taxonomy, or media capabilities for the job's item type.
	 *
	 * @param array $row     Queue job row.
	 * @param int   $user_id Retrying user ID.
	 * @return true|WP_Error
	 */
	public static function authorize_retry_job_row( array $row, int $user_id ) {
		$user = $user_id > 0 ? get_userdata( $user_id ) : null;
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You must be logged in to retry translation jobs.', 'translatesense' ),
				array( 'status' => 401 )
			);
		}

		$row_created_by = isset( $row['created_by'] ) ? absint( $row['created_by'] ) : 0;
		if ( ( $row_created_by <= 0 || $row_created_by !== $user_id ) && ! user_can( $user, 'manage_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to retry a translation batch created by another user.', 'translatesense' ),
				array( 'status' => 403 )
			);
		}

		$post_id     = isset( $row['post_id'] ) ? absint( $row['post_id'] ) : 0;
		$target_lang = isset( $row['target_language'] ) ? sanitize_key( (string) $row['target_language'] ) : '';
		$item_type   = ! empty( $row['item_type'] ) ? sanitize_key( (string) $row['item_type'] ) : 'post';
		$provider    = isset( $row['provider'] ) ? sanitize_key( (string) $row['provider'] ) : '';

		if ( '' === $target_lang ) {
			return new WP_Error(
				'rest_invalid_target_language',
				__( 'A valid target language is required to retry this job.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		if ( 'taxonomy' === $item_type ) {
			$source_term = $post_id > 0 ? get_term( $post_id ) : null;
			if ( ! $source_term instanceof \WP_Term || ! Taxonomy_Parser::is_translatable_taxonomy( (string) $source_term->taxonomy ) ) {
				return new WP_Error(
					'rest_term_not_found',
					__( 'A taxonomy term associated with this batch could not be found.', 'translatesense' ),
					array( 'status' => 404 )
				);
			}

			return Taxonomy_Translator::check_terms_permissions(
				array( $post_id ),
				(string) $source_term->taxonomy,
				$target_lang,
				$user_id
			);
		}

		if ( 'media' === $item_type ) {
			if ( ! Polylang_Bridge::is_media_translation_enabled() ) {
				return new WP_Error(
					'translatesense_media_translation_disabled',
					__( 'Polylang Media translation is not enabled.', 'translatesense' ),
					array( 'status' => 400 )
				);
			}

			if ( $post_id <= 0 || ! Media_Parser::is_valid_attachment( $post_id ) ) {
				return new WP_Error(
					'rest_attachment_not_found',
					__( 'A media attachment associated with this batch could not be found.', 'translatesense' ),
					array( 'status' => 404 )
				);
			}

			return Media_Translator::check_attachments_permissions(
				array( $post_id ),
				$target_lang,
				$user_id
			);
		}

		if ( 'post' !== $item_type ) {
			return new WP_Error(
				'rest_invalid_type',
				__( 'Invalid item type specified.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$source_post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $source_post instanceof \WP_Post ) {
			return new WP_Error(
				'rest_post_not_found',
				__( 'One or more requested posts could not be found.', 'translatesense' ),
				array( 'status' => 404 )
			);
		}

		if ( ! user_can( $user, 'edit_post', $post_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to translate one or more requested posts.', 'translatesense' ),
				array( 'status' => 403 )
			);
		}

		$post_type_obj = get_post_type_object( $source_post->post_type );
		if ( ! $post_type_obj ) {
			return new WP_Error(
				'rest_invalid_post_type',
				__( 'A requested post has an invalid post type.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$target_post_id = self::get_existing_translation_post_id( $post_id, $target_lang );
		if ( $target_post_id > 0 && $target_post_id !== $post_id ) {
			if ( ! get_post( $target_post_id ) ) {
				return new WP_Error(
					'rest_target_post_not_found',
					__( 'A translation target associated with this post could not be found.', 'translatesense' ),
					array( 'status' => 404 )
				);
			}
			if ( ! user_can( $user, 'edit_post', $target_post_id ) ) {
				return new WP_Error(
					'rest_forbidden',
					__( 'You are not allowed to update one or more target translation posts.', 'translatesense' ),
					array( 'status' => 403 )
				);
			}
		} else {
			$create_capability = ! empty( $post_type_obj->cap->create_posts )
				? $post_type_obj->cap->create_posts
				: 'edit_posts';
			if ( ! user_can( $user, $create_capability ) ) {
				return new WP_Error(
					'rest_forbidden',
					__( 'You are not allowed to create one or more target translation posts.', 'translatesense' ),
					array( 'status' => 403 )
				);
			}
		}

		if ( ! Utils::is_browser_provider( $provider ) ) {
			$taxonomy_auth = Taxonomy_Translator::check_post_permissions( $post_id, $target_lang, $user_id );
			if ( is_wp_error( $taxonomy_auth ) ) {
				return $taxonomy_auth;
			}
		}

		return true;
	}

	/**
	 * Retry failed and language-unassigned translation jobs for a specific batch.
	 *
	 * @param string $batch_id Batch UUID.
	 * @return array
	 */
	public static function retry_failed_batch( string $batch_id ): array {
		global $wpdb;

		$table           = self::get_table_name();
		$batch_id        = sanitize_text_field( $batch_id );
		$current_user_id = absint( get_current_user_id() );
		if ( $current_user_id <= 0 ) {
			return array(
				'success'          => false,
				'retried_count'    => 0,
				'unassigned_count' => 0,
				'retried_jobs'     => array(),
				'batch'            => array(),
				'message'          => __( 'You must be logged in to retry translation jobs.', 'translatesense' ),
			);
		}

		if ( empty( $batch_id ) ) {
			return array(
				'success'          => false,
				'retried_count'    => 0,
				'unassigned_count' => 0,
				'retried_jobs'     => array(),
				'batch'            => array(),
				'message'          => __( 'Invalid batch ID.', 'translatesense' ),
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE batch_id = %s AND ( status = 'failed' OR ( status = 'skipped' AND error_message = 'no_language' ) ) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_id
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array(
				'success'          => true,
				'retried_count'    => 0,
				'unassigned_count' => 0,
				'retried_jobs'     => array(),
				'batch'            => self::get_batch_status( $batch_id ),
				'message'          => __( 'No failed or language-unassigned jobs to retry in this batch.', 'translatesense' ),
			);
		}

		$retried_jobs      = array();
		$retried_count     = 0;
		$unassigned_count  = 0;
		$has_backend_queue = false;
		$now_utc           = gmdate( 'Y-m-d H:i:s' );

		foreach ( $rows as $row ) {
			$job_id      = (int) $row['id'];
			$post_id     = (int) $row['post_id'];
			$target_lang = sanitize_key( (string) $row['target_language'] );
			$item_type   = ! empty( $row['item_type'] ) ? sanitize_key( (string) $row['item_type'] ) : 'post';
			$is_term     = ( 'taxonomy' === $item_type );
			$is_media    = ( 'media' === $item_type );
			$provider    = sanitize_key( (string) $row['provider'] );

			$auth = self::authorize_retry_job_row( $row, $current_user_id );
			if ( is_wp_error( $auth ) ) {
				continue;
			}

			// Validate if language is assigned now.
			$has_lang = true;
			if ( $is_term ) {
				if ( function_exists( 'pll_get_term_language' ) ) {
					$term_lang = pll_get_term_language( $post_id, 'slug' );
					if ( empty( $term_lang ) ) {
						$has_lang = false;
					}
				}
			} elseif ( function_exists( 'pll_get_post_language' ) ) {
					$post_lang = pll_get_post_language( $post_id, 'slug' );
				if ( empty( $post_lang ) ) {
					$has_lang = false;
				}
			}

			if ( ! $has_lang ) {
				++$unassigned_count;
				continue;
			}

			// Check if target translation already exists.
			$is_already_exists = false;
			$target_id         = 0;
			$progress_status   = 'Queued';

			if ( $is_term ) {
				$source_term = get_term( $post_id );
				if ( $source_term instanceof \WP_Term ) {
					$term_state = Taxonomy_Translator::term_has_completed_translation( $post_id, $source_term->taxonomy, $target_lang );
					if ( $term_state['exists'] && ! $term_state['is_same_lang'] && ! $term_state['needs_update'] && ! empty( $term_state['target_term_id'] ) ) {
						$is_already_exists = true;
						$target_id         = (int) $term_state['target_term_id'];
						$progress_status   = 'Already exists';
					}
				}
			} elseif ( $is_media ) {
				$media_state = Media_Translator::attachment_has_completed_translation( $post_id, $target_lang );
				if ( $media_state['exists'] && ! $media_state['is_same_lang'] && ! $media_state['needs_update'] && ! empty( $media_state['target_attachment_id'] ) ) {
					$is_already_exists = true;
					$target_id         = (int) $media_state['target_attachment_id'];
					$progress_status   = 'Already exists';
				}
			} else {
				$existing_trans_id = self::get_existing_translation_post_id( $post_id, $target_lang );
				if ( $existing_trans_id > 0 && $existing_trans_id !== $post_id ) {
					$is_already_exists = true;
					$target_id         = $existing_trans_id;
					$progress_status   = 'Already exists';
				}
			}

			$new_status = $is_already_exists ? 'already_exists' : 'pending';

			$update_data = array(
				'status'            => $new_status,
				'progress_status'   => $progress_status,
				'completed_strings' => $is_already_exists ? (int) $row['total_strings'] : 0,
				'error_message'     => null,
				'target_post_id'    => $target_id,
				'created_by'        => $current_user_id,
				'updated_at'        => $now_utc,
			);

			// Taxonomy and media jobs are executed by the browser, so claim their retry atomically
			// to prevent two browser from processing the same job.
			$is_client_driven   = $is_term || $is_media;
			$retry_where        = $is_client_driven
				? array(
					'id'     => $job_id,
					'status' => (string) $row['status'],
				)
				: array( 'id' => $job_id );
			$retry_where_format = $is_client_driven ? array( '%d', '%s' ) : array( '%d' );

			$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$table,
				$update_data,
				$retry_where,
				array( '%s', '%s', '%d', '%s', '%d', '%d', '%s' ),
				$retry_where_format
			);
			if ( $is_client_driven && 1 !== $updated ) {
				continue;
			}

			if ( 'pending' === $new_status ) {
				self::clear_job_retry_meta( $job_id );
				$is_chrome_ai = Utils::is_browser_provider( $provider );
				if ( ! $is_chrome_ai && ! $is_client_driven ) {
					$has_backend_queue = true;
				}

				// Build job record for client execution if needed.
				$retried_jobs[] = array_merge( $row, $update_data );
				++$retried_count;
			}
		}

		if ( $has_backend_queue && self::has_pending_or_running_jobs() ) {
			self::schedule_cron_if_needed();
			self::trigger_async_cron();
		}

		return array(
			'success'          => true,
			'retried_count'    => $retried_count,
			'unassigned_count' => $unassigned_count,
			'retried_jobs'     => $retried_jobs,
			'batch'            => self::get_batch_status( $batch_id ),
			'message'          => $retried_count > 0
				? sprintf(
					/* translators: %d: number of retried jobs */
					_n( '%d translation job restarted.', '%d translation jobs restarted.', $retried_count, 'translatesense' ),
					$retried_count
				)
				: ( $unassigned_count > 0
					? __( 'Selected items still do not have a language assigned in Polylang. Please assign a language first.', 'translatesense' )
					: __( 'No failed jobs were restarted.', 'translatesense' ) ),
		);
	}

	/**
	 * Resolve a permalink URL for a translated term without WP_Error propagation.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return string
	 */
	public static function get_safe_term_link( int $term_id, string $taxonomy ): string {
		$link = get_term_link( $term_id, $taxonomy );
		return is_wp_error( $link ) ? '' : $link;
	}

	/**
	 * Mark queue posts older than 1 day (24 hours) as failed so they are not translated.
	 *
	 * @return int Number of updated expired jobs.
	 */
	public static function cleanup_expired_jobs(): int {
		global $wpdb;
		$table      = self::get_table_name();
		$cutoff     = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$updated_at = gmdate( 'Y-m-d H:i:s' );
		$error      = __( 'Translation job expired: it remained pending for more than 1 day.', 'translatesense' );
		$label      = __( 'Failed: Job expired (more than 1 day old)', 'translatesense' );

		// Only expire jobs that have not started. A running AI request can take longer
		// than a day on some providers and must not be failed by a polling request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'failed', progress_status = %s, error_message = %s, updated_at = %s WHERE status = 'pending' AND item_type = 'post' AND created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$label,
				$error,
				$updated_at,
				$cutoff
			)
		);

		$post_jobs_cleaned = false === $result ? 0 : (int) $result;

		if ( $post_jobs_cleaned > 0 ) {
			self::prune_retry_meta();
		}

		return $post_jobs_cleaned + self::recover_stale_taxonomy_jobs();
	}

	/**
	 * Reconcile browser-driven taxonomy and media jobs that did not report a final
	 * status before the recovery timeout.
	 *
	 * @return int Number of reconciled jobs.
	 */
	private static function recover_stale_taxonomy_jobs(): int {
		global $wpdb;

		$table   = self::get_table_name();
		$timeout = (int) apply_filters( 'translatesense_taxonomy_job_timeout', self::TAXONOMY_JOB_TIMEOUT );
		$timeout = max( 5 * MINUTE_IN_SECONDS, $timeout );
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - $timeout );
		$now     = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$jobs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, item_type, post_id, target_language, updated_at FROM {$table} WHERE item_type IN ('taxonomy', 'media') AND status = 'processing' AND updated_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			),
			ARRAY_A
		);

		$reconciled = 0;
		foreach ( (array) $jobs as $job ) {
			$job_id      = absint( $job['id'] ?? 0 );
			$item_type   = sanitize_key( (string) ( $job['item_type'] ?? 'taxonomy' ) );
			$is_media    = ( 'media' === $item_type );
			$item_id     = absint( $job['post_id'] ?? 0 );
			$target_lang = sanitize_key( (string) ( $job['target_language'] ?? '' ) );
			$updated_at  = (string) ( $job['updated_at'] ?? '' );

			$term     = ( ! $is_media && $item_id > 0 ) ? get_term( $item_id ) : null;
			$is_valid = $job_id > 0 && '' !== $target_lang && ( $is_media ? Media_Parser::is_valid_attachment( $item_id ) : $term instanceof \WP_Term );

			if ( ! $is_valid ) {
				$updates = array(
					'status'          => 'failed',
					'progress_status' => $is_media ? __( 'Failed: Media job could not be recovered', 'translatesense' ) : __( 'Failed: Taxonomy job could not be recovered', 'translatesense' ),
					'error_message'   => __( 'The source item or target language is no longer valid.', 'translatesense' ),
					'updated_at'      => $now,
				);
			} else {
				$state     = $is_media
					? Media_Translator::attachment_has_completed_translation( $item_id, $target_lang )
					: Taxonomy_Translator::term_has_completed_translation( $item_id, (string) $term->taxonomy, $target_lang );
				$target_id = (int) ( $is_media ? $state['target_attachment_id'] : $state['target_term_id'] );

				if ( $state['exists'] && ! $state['needs_update'] ) {
					$updates = array(
						'status'          => 'completed',
						'progress_status' => __( 'Completed successfully (recovered)', 'translatesense' ),
						'error_message'   => null,
						'target_post_id'  => $target_id,
						'updated_at'      => $now,
					);
				} else {
					$updates = array(
						'status'          => 'failed',
						'progress_status' => $is_media ? __( 'Failed: Media job timed out', 'translatesense' ) : __( 'Failed: Taxonomy job timed out', 'translatesense' ),
						'error_message'   => __( 'The browser translation did not finish before the recovery timeout. Retry this job to continue.', 'translatesense' ),
						'updated_at'      => $now,
					);
				}
			}

			// Only claim the stale state observed above; a late client completion wins.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$result = $wpdb->update(
				$table,
				$updates,
				array(
					'id'         => $job_id,
					'item_type'  => $item_type,
					'status'     => 'processing',
					'updated_at' => $updated_at,
				),
				null,
				array( '%d', '%s', '%s', '%s' )
			);

			if ( 1 === $result ) {
				++$reconciled;
			}
		}

		return $reconciled;
	}

	/**
	 * Return SQL-escaped list of browser-only provider slugs excluded from PHP workers.
	 *
	 * @return string
	 */
	private static function get_browser_provider_sql_list(): string {
		$providers = array();
		foreach ( Utils::BROWSER_PROVIDERS as $provider ) {
			$clean = sanitize_key( (string) $provider );
			if ( '' !== $clean ) {
				$providers[] = "'" . esc_sql( $clean ) . "'";
			}
		}

		return ! empty( $providers ) ? implode( ', ', $providers ) : "'chrome_ai'";
	}

	/**
	 * Check if table has pending or running jobs that require backend processing.
	 */
	public static function has_pending_or_running_jobs(): bool {
		global $wpdb;
		$table              = self::get_table_name();
		$excluded_providers = self::get_browser_provider_sql_list();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = (int) $wpdb->get_var(
			"SELECT COUNT(id) FROM {$table} WHERE status IN ('pending', 'running') AND item_type = 'post' AND provider NOT IN ({$excluded_providers})" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return $count > 0;
	}

	/**
	 * Check if table has active backend background jobs for eligible AI providers (OpenAI, Gemini).
	 */
	public static function has_active_background_jobs(): bool {
		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = (int) $wpdb->get_var(
			"SELECT COUNT(id) FROM {$table} WHERE status IN ('pending', 'running', 'cancelling') AND item_type = 'post' AND provider IN ('openai', 'gemini', 'deepseek', 'claude')" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return $count > 0;
	}

	/**
	 * Get list of active background batches (OpenAI / Gemini) with status.
	 *
	 * @return array
	 */
	public static function get_active_background_batches(): array {
		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$batch_ids = $wpdb->get_col(
			"SELECT DISTINCT batch_id FROM {$table} WHERE status IN ('pending', 'running', 'cancelling') AND item_type = 'post' AND provider IN ('openai', 'gemini', 'deepseek', 'claude') ORDER BY id DESC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( empty( $batch_ids ) ) {
			return array();
		}

		$batches = array();
		foreach ( $batch_ids as $b_id ) {
			$batch_status = self::get_batch_status( (string) $b_id );
			if ( ! empty( $batch_status['items'] ) ) {
				$batches[] = $batch_status;
			}
		}

		return $batches;
	}

	/**
	 * Synchronously translate a complete post (Title, Content, Elementor/Gutenberg data) and create Polylang linked post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $target_lang Target language code.
	 * @param string $provider AI provider ID.
	 * @param array  $in_memory_translations In memory translations.
	 * @param array  $options Options array.
	 * @return array|WP_Error
	 */
	public static function execute_post_translation_sync( int $post_id, string $target_lang, string $provider, array $in_memory_translations = array(), array $options = array() ) {
		return Translate::translate_post( $post_id, $target_lang, $provider, $in_memory_translations, $options );
	}

	/**
	 * Get a single job row by ID.
	 *
	 * @param int $job_id Job ID.
	 * @return object|null
	 */
	public static function get_job( int $job_id ) {
		if ( $job_id <= 0 ) {
			return null;
		}

		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$job = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$job_id
			)
		);

		if ( $job ) {
			if ( ! empty( $job->receive_data ) && false !== strpos( $job->receive_data, '\u' ) ) {
				$decoded = json_decode( $job->receive_data, true );
				if ( is_array( $decoded ) ) {
					$job->receive_data = wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				}
			}
			if ( ! empty( $job->sent_data ) && false !== strpos( $job->sent_data, '\u' ) ) {
				$decoded = json_decode( $job->sent_data, true );
				if ( is_array( $decoded ) ) {
					$job->sent_data = wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				}
			}
		}

		return $job;
	}

	/**
	 * Update a job row in the bulk translation table.
	 *
	 * @param int   $job_id Job ID.
	 * @param array $data Data array.
	 * @return bool
	 */
	public static function update_job( int $job_id, array $data ): bool {
		global $wpdb;
		$table = self::get_table_name();

		if ( ! isset( $data['updated_at'] ) ) {
			$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$table,
			$data,
			array( 'id' => $job_id )
		);

		return false !== $result;
	}

	/**
	 * Mark an active queue job as failed and return the originating WP_Error.
	 *
	 * @param int      $job_id          Queue job ID.
	 * @param string   $progress_status Human-readable failure progress status.
	 * @param WP_Error $error           Failure error object.
	 * @return WP_Error
	 */
	public static function fail_job( int $job_id, string $progress_status, WP_Error $error ): WP_Error {
		if ( $job_id > 0 ) {
			self::update_job(
				$job_id,
				array(
					'progress_status' => $progress_status,
					'status'          => 'failed',
					'error_message'   => $error->get_error_message(),
				)
			);
		}

		return $error;
	}

	/**
	 * Get aggregated batch status for 5-second polling endpoint.
	 *
	 * @param string $batch_id Batch ID.
	 * @param int    $post_id Post ID.
	 * @return array
	 */
	public static function get_batch_status( string $batch_id, int $post_id = 0 ): array {
		self::cleanup_expired_jobs();
		global $wpdb;

		$table = self::get_table_name();

		if ( ! empty( $batch_id ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id = %s ORDER BY id ASC", $batch_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
		} elseif ( $post_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d ORDER BY id DESC LIMIT 20", $post_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
		} else {
			// An unscoped status request must not expose recent queue records.
			$rows = array();
		}

		if ( empty( $rows ) ) {
			return array(
				'batch_id'             => $batch_id,
				'overall_status'       => 'completed',
				'progress_percent'     => 100,
				'current_status'       => __( 'All selected translations already exist.', 'translatesense' ),
				'total_jobs'           => 0,
				'completed_jobs'       => 0,
				'already_exists_jobs'  => 0,
				'outdated_jobs'        => 0,
				'retrying_jobs'        => 0,
				'total_retry_requests' => 0,
				'skipped_jobs'         => 0,
				'items'                => array(),
			);
		}

		$total_jobs           = count( $rows );
		$completed_jobs       = 0;
		$already_exists_jobs  = 0;
		$outdated_jobs        = 0;
		$failed_jobs          = 0;
		$running_jobs         = 0;
		$retrying_jobs        = 0;
		$skipped_jobs         = 0;
		$active_retry_running = 0;

		$retry_meta_map       = self::get_retry_meta_map();
		$diag                 = self::get_diagnostics();
		$batch_retry_job_ids  = ( ! empty( $batch_id ) && isset( $diag['retry_job_ids_by_batch'][ $batch_id ] ) && is_array( $diag['retry_job_ids_by_batch'][ $batch_id ] ) )
			? $diag['retry_job_ids_by_batch'][ $batch_id ]
			: array();
		$unique_retry_job_ids = array();
		foreach ( $batch_retry_job_ids as $r_jid => $unused_flag ) {
			$unique_retry_job_ids[ (int) $r_jid ] = true;
		}

		$items = array();

		foreach ( $rows as $row ) {
			$post_id      = (int) $row['post_id'];
			$row_type     = ! empty( $row['item_type'] ) ? sanitize_key( (string) $row['item_type'] ) : 'post';
			$is_taxonomy  = ( 'taxonomy' === $row_type );
			$is_media     = ( 'media' === $row_type );
			$required_cap = $is_taxonomy ? 'edit_term' : 'edit_post';

			if ( $post_id <= 0 || ! is_user_logged_in() || ! current_user_can( $required_cap, $post_id ) ) {
				continue;
			}

			$job_id         = (int) $row['id'];
			$retry_entry    = isset( $retry_meta_map[ $job_id ] ) && is_array( $retry_meta_map[ $job_id ] ) ? $retry_meta_map[ $job_id ] : array();
			$retry_attempts = (int) ( $retry_entry['attempts'] ?? 0 );
			$rl_failures    = (int) ( $retry_entry['rate_limit_failures'] ?? 0 );
			$has_retry_meta = ! empty( $retry_entry ) && ( $retry_attempts > 0 || $rl_failures > 0 );
			$status         = $row['status'];
			$is_scheduled_r = ( 'pending' === $status && $has_retry_meta );
			$is_active_r    = ( 'running' === $status && $has_retry_meta );
			$is_retrying    = ( $is_scheduled_r || $is_active_r );

			if ( $has_retry_meta ) {
				$unique_retry_job_ids[ $job_id ] = true;
			}

			if ( 'completed' === $status ) {
				++$completed_jobs;
			} elseif ( 'already_exists' === $status ) {
				++$already_exists_jobs;
			} elseif ( 'failed' === $status ) {
				++$failed_jobs;
			} elseif ( $is_retrying ) {
				++$retrying_jobs;
				if ( $is_active_r ) {
					++$active_retry_running;
				}
			} elseif ( 'running' === $status || 'cancelling' === $status ) {
				++$running_jobs;
			} elseif ( 'skipped' === $status ) {
				++$skipped_jobs;
			}

			$t_str = (int) $row['total_strings'];
			$c_str = (int) $row['completed_strings'];

			$target_post_id = (int) $row['target_post_id'];
			if ( $is_taxonomy ) {
				$source_term       = get_term( $post_id );
				$term_taxonomy     = ( $source_term instanceof \WP_Term ) ? (string) $source_term->taxonomy : '';
				$post_title        = ( $source_term instanceof \WP_Term ) ? Dom_Filter::decode_html_string( $source_term->name ) : sprintf( '#%d', $post_id );
				$target_term       = ( $target_post_id > 0 && '' !== $term_taxonomy ) ? get_term( $target_post_id, $term_taxonomy ) : null;
				$target_post_title = ( $target_term instanceof \WP_Term ) ? Dom_Filter::decode_html_string( $target_term->name ) : '';
				$editor_type       = 'taxonomy';
				$edit_url          = ( $target_term instanceof \WP_Term ) ? (string) get_edit_term_link( $target_post_id, $term_taxonomy ) : '';
				$source_edit_url   = ( $source_term instanceof \WP_Term ) ? (string) get_edit_term_link( $post_id, $term_taxonomy ) : '';
				$view_url          = ( $target_term instanceof \WP_Term && current_user_can( 'edit_term', $target_post_id ) ) ? self::get_safe_term_link( $target_post_id, $term_taxonomy ) : '';

				if ( $target_post_id && ! get_term( $target_post_id, $term_taxonomy ) ) {
					self::update_job( (int) $row['id'], array( 'status' => 'failed' ) );
					$status = 'failed';
				}
			} else {
				$post              = get_post( $post_id );
				$post_title        = $post ? Dom_Filter::decode_html_string( $post->post_title ) : sprintf( '#%d', $post_id );
				$target_post       = $target_post_id ? get_post( $target_post_id ) : null;
				$target_post_title = $target_post ? Dom_Filter::decode_html_string( $target_post->post_title ) : '';
				$is_trashed_target = ( $target_post instanceof \WP_Post && 'trash' === $target_post->post_status );
				$editor_type       = $is_media ? 'media' : ( $target_post_id ? Editor_Integration::get_post_editor_type( $target_post_id ) : ( $row['editor_type'] ?? 'classic' ) );
				$edit_url          = ( $target_post_id && ! $is_trashed_target )
					? ( $is_media ? (string) get_edit_post_link( $target_post_id, 'raw' ) : Editor_Integration::get_post_edit_link( $target_post_id ) )
					: '';
				$source_edit_url   = $post ? (string) get_edit_post_link( $post_id, 'raw' ) : '';
				$view_url          = ( $target_post_id && ! $is_trashed_target && current_user_can( 'edit_post', $target_post_id ) )
					? ( $is_media ? Utils::get_safe_attachment_url( $target_post_id ) : get_permalink( $target_post_id ) )
					: '';

				if ( $target_post_id && ( $is_media ? ! Media_Parser::is_valid_attachment( $target_post_id ) : ! get_post( $target_post_id ) ) ) {
					self::update_job( (int) $row['id'], array( 'status' => 'failed' ) );
					$status = 'failed';
				}
			}

			if ( 'completed' === $status || 'already_exists' === $status || 'skipped' === $status ) {
				$item_progress = 100;
			} elseif ( 'running' === $status || 'processing' === $status || 'cancelling' === $status ) {
				$item_progress = $t_str > 0 ? (int) round( min( 100, max( 0, ( $c_str / $t_str ) * 100 ) ) ) : 0;
			} elseif ( 'failed' === $status ) {
				$item_progress = $t_str > 0 ? (int) round( min( 100, max( 0, ( $c_str / $t_str ) * 100 ) ) ) : 0;
			} else {
				$item_progress = 0;
			}

			$t_chars = 0;
			if ( ! empty( $row['sent_data'] ) ) {
				$sent_arr = json_decode( $row['sent_data'], true );
				if ( is_array( $sent_arr ) ) {
					foreach ( $sent_arr as $item_text ) {
						$t_chars += Utils::strlen_utf8( (string) $item_text );
					}
				}
			}
			if ( 0 === $t_chars && $t_str > 0 ) {
				$t_chars = $t_str * 45;
			}
			$c_chars = ( 'completed' === $status || 'already_exists' === $status )
				? $t_chars
				: ( $t_str > 0 ? (int) round( ( $c_str / $t_str ) * $t_chars ) : 0 );

			$raw_progress_status = (string) ( $row['progress_status'] ?? '' );
			$is_outdated         = 'already_exists' === $status && ! $is_taxonomy && ! $is_media && ( 'outdated' === $raw_progress_status || 0 === strpos( $raw_progress_status, 'outdated:' ) );
			$outdated_details    = $is_outdated ? self::get_outdated_details( $post_id, $target_post_id ) : null;
			if ( $is_outdated ) {
				++$outdated_jobs;
			}

			$items[] = array(
				'id'                   => (int) $row['id'],
				'post_id'              => $post_id,
				'post_title'           => $post_title,
				'target_language'      => $row['target_language'],
				'provider'             => $row['provider'],
				'editor_type'          => $editor_type,
				'status'               => $status,
				'is_outdated'          => $is_outdated,
				'outdated_details'     => $outdated_details,
				'pro_url'              => $is_outdated ? Admin_Menu::get_pro_url( 'bulk_progress_modal', 'retranslate_pro' ) : '',
				'is_retrying'          => $is_retrying,
				'retry_state'          => $is_scheduled_r ? 'scheduled' : ( $is_active_r ? 'running' : '' ),
				'retry_attempt'        => max( $retry_attempts, $rl_failures ),
				'retry_max'            => self::get_max_retry_attempts(),
				'next_retry_at'        => $is_scheduled_r ? (int) ( $retry_entry['next_retry_at'] ?? 0 ) : 0,
				'retry_error_category' => $is_retrying ? sanitize_key( (string) ( $retry_entry['last_error_code'] ?? '' ) ) : '',
				'progress_status'      => $is_outdated ? __( 'Post is outdated. To translate this post again, you need the Pro version.', 'translatesense' ) : $raw_progress_status,
				'progress_percent'     => $item_progress,
				'total_strings'        => $t_str,
				'completed_strings'    => $c_str,
				'total_characters'     => $t_chars,
				'completed_characters' => $c_chars,
				'target_post_id'       => $target_post_id,
				'target_post_title'    => Dom_Filter::decode_html_string( $target_post_title ),
				'edit_url'             => $edit_url,
				'source_edit_url'      => $source_edit_url,
				'view_url'             => $view_url,
				'error_message'        => $row['error_message'],
				'created_at'           => ! empty( $row['created_at'] ) ? str_replace( ' ', 'T', (string) $row['created_at'] ) . 'Z' : '',
			);

		}

		$total_jobs           = count( $items );
		$total_retry_requests = count( $unique_retry_job_ids );

		// Calculate overall batch progress percentage (post-weighted: each post contributes equally).
		$overall_progress = 0;
		if ( $total_jobs > 0 ) {
			$total_progress_sum = 0;
			foreach ( $items as $it ) {
				$st = $it['status'];
				if ( 'completed' === $st || 'already_exists' === $st || 'skipped' === $st ) {
					$total_progress_sum += 100;
				} elseif ( 'running' === $st || 'processing' === $st || 'failed' === $st || 'cancelling' === $st ) {
					$it_t = (int) $it['total_strings'];
					$it_c = (int) $it['completed_strings'];
					if ( $it_t > 0 ) {
						$total_progress_sum += min( 100, max( 0, ( $it_c / $it_t ) * 100 ) );
					}
				}
			}
			$overall_progress = (int) round( min( 100, max( 0, $total_progress_sum / $total_jobs ) ) );
		}

		$overall_status = 'pending';
		$done_jobs      = $completed_jobs + $already_exists_jobs + $failed_jobs + $skipped_jobs;
		if ( $total_jobs > 0 && $done_jobs === $total_jobs ) {
			if ( $failed_jobs === $total_jobs ) {
				$overall_status = 'failed';
			} elseif ( $skipped_jobs === $total_jobs ) {
				$overall_status = 'skipped';
			} else {
				$overall_status = 'completed';
			}
		} elseif ( $running_jobs > 0 || $retrying_jobs > 0 || $completed_jobs > 0 ) {
			$overall_status = 'running';
		}

		$current_status = 'Queued';
		if ( 'completed' === $overall_status ) {
			if ( $already_exists_jobs > 0 && $completed_jobs > 0 ) {
				/* translators: 1: Number of translated posts, 2: Number of already existing posts */
				$current_status = sprintf( __( 'Completed! %1$d posts translated, %2$d already existed.', 'translatesense' ), $completed_jobs, $already_exists_jobs );
			} elseif ( $already_exists_jobs > 0 && 0 === $completed_jobs && 0 === $failed_jobs ) {
				/* translators: %d: Number of already existing posts */
				$current_status = sprintf( __( 'All %d selected translations already exist.', 'translatesense' ), $already_exists_jobs );
			} elseif ( $failed_jobs > 0 && 0 === $completed_jobs ) {
				/* translators: %d: Number of failed translation jobs */
				$current_status = sprintf( __( 'Completed with %d failed.', 'translatesense' ), $failed_jobs );
			} else {
				/* translators: %d: Number of translated posts */
				$current_status = sprintf( __( 'Completed! %d posts translated successfully.', 'translatesense' ), $completed_jobs );
			}
			if ( $skipped_jobs > 0 ) {
				/* translators: %d: Number of skipped translation jobs */
				$current_status .= sprintf( ' (' . __( '%d skipped', 'translatesense' ) . ')', $skipped_jobs );
			}
		} elseif ( 'skipped' === $overall_status ) {
			$current_status = __( 'Batch translations skipped.', 'translatesense' );
		} elseif ( 'failed' === $overall_status ) {
			$current_status = __( 'Batch translation failed.', 'translatesense' );
		} elseif ( $retrying_jobs > 0 && $active_retry_running > 0 ) {
			/* translators: 1: Active retrying requests count, 2: Total retry requests in batch */
			$current_status = sprintf( __( 'Retry attempt in progress (%1$d/%2$d retry requests)...', 'translatesense' ), $retrying_jobs, $total_retry_requests );
		} elseif ( $retrying_jobs > 0 && 0 === $running_jobs ) {
			/* translators: 1: Active retrying requests count, 2: Total retry requests in batch */
			$current_status = sprintf( __( 'Request failed. Retrying (%1$d/%2$d retry requests)...', 'translatesense' ), $retrying_jobs, $total_retry_requests );
		} elseif ( $running_jobs > 0 ) {
			/* translators: 1: Completed jobs count, 2: Total jobs count */
			$current_status = sprintf( __( 'Processing (%1$d/%2$d jobs)...', 'translatesense' ), $completed_jobs + $already_exists_jobs + $skipped_jobs + 1, $total_jobs );
		}

		return array(
			'batch_id'             => $batch_id,
			'overall_status'       => $overall_status,
			'progress_percent'     => $overall_progress,
			'current_status'       => $current_status,
			'total_jobs'           => $total_jobs,
			'completed_jobs'       => $completed_jobs,
			'already_exists_jobs'  => $already_exists_jobs,
			'outdated_jobs'        => $outdated_jobs,
			'retrying_jobs'        => $retrying_jobs,
			'total_retry_requests' => $total_retry_requests,
			'skipped_jobs'         => $skipped_jobs,
			'items'                => $items,
		);
	}


	/**
	 * Stop or update all pending and running jobs for a batch.
	 *
	 * @param string $batch_id       Batch ID.
	 * @param string $status         New job status.
	 * @param string $status_message Status message.
	 * @return array|WP_Error
	 */
	public static function update_batch_status(
		string $batch_id,
		$status = 'cancelled',
		$status_message = ''
	) {
		global $wpdb;

		$table = self::get_table_name();

		// Validate batch ID.
		$batch_id = sanitize_text_field( $batch_id );

		if ( '' === $batch_id ) {
			return new WP_Error(
				'invalid_parameters',
				__( 'Invalid batch ID provided.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		// Validate status.
		$valid_job_status = array(
			'pending',
			'running',
			'retrying',
			'waiting',
			'completed',
			'failed',
			'skipped',
			'cancelled',
		);

		$status = sanitize_key( $status );

		if ( ! in_array( $status, $valid_job_status, true ) ) {
			return new WP_Error(
				'invalid_status',
				__( 'Invalid job status provided.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$status_message = sanitize_text_field( $status_message );
		$now            = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$update_count = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, progress_status = %s, updated_at = %s WHERE batch_id = %s AND status != %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$status,
				$status_message,
				$now,
				$batch_id,
				$status
			)
		);

		if ( false === $update_count ) {
			return new WP_Error(
				'database_update_failed',
				__( 'Unable to update batch status.', 'translatesense' ),
				array( 'status' => 500 )
			);
		}

		// Check whether the batch exists if no rows were updated.
		if ( 0 === (int) $update_count ) {
			$batch_exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE batch_id = %s LIMIT 1", // // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$batch_id
				)
			);

			if ( null === $batch_exists ) {
				return new WP_Error(
					'batch_not_found',
					__( 'Batch not found.', 'translatesense' ),
					array( 'status' => 404 )
				);
			}
		}

		return array(
			'success'        => true,
			'message'        => __( 'Batch status updated successfully.', 'translatesense' ),
			'batch_id'       => $batch_id,
			'status'         => $status,
			'status_message' => $status_message,
			'update_count'   => (int) $update_count,
		);
	}

	/**
	 * Skip pending and record cancellation for running background translations of a specific post in a batch.
	 *
	 * Restricted strictly to OpenAI and Gemini server-side background translation jobs.
	 *
	 * @param string $batch_id Batch UUID.
	 * @param int    $post_id  Source Post ID.
	 * @return array|WP_Error
	 */
	public static function skip_post_in_batch( string $batch_id, int $post_id ) {
		global $wpdb;
		$table = self::get_table_name();

		if ( empty( $batch_id ) || $post_id <= 0 ) {
			return new WP_Error(
				'invalid_parameters',
				__( 'Invalid batch ID or post ID provided.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		// Verify job records exist for this batch and post.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$jobs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, item_type, provider, status FROM {$table} WHERE batch_id = %s AND post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_id,
				$post_id
			),
			ARRAY_A
		);

		if ( empty( $jobs ) ) {
			return new WP_Error(
				'jobs_not_found',
				__( 'No translation jobs found for the specified batch and item.', 'translatesense' ),
				array( 'status' => 404 )
			);
		}

		$is_taxonomy_item = false;
		foreach ( $jobs as $j ) {
			if ( 'taxonomy' === ( $j['item_type'] ?? 'post' ) ) {
				$is_taxonomy_item = true;
				break;
			}
		}

		$required_cap = $is_taxonomy_item ? 'edit_term' : 'edit_post';
		if ( ! is_user_logged_in() || ! current_user_can( $required_cap, $post_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to manage translation jobs for this item.', 'translatesense' ),
				array( 'status' => 403 )
			);
		}

		// Validate provider: MUST be a server-side background provider.
		foreach ( $jobs as $j ) {
			$prov = strtolower( (string) $j['provider'] );
			if ( ! in_array( $prov, array( 'openai', 'gemini', 'deepseek', 'claude' ), true ) ) {
				return new WP_Error(
					'unsupported_provider',
					__( 'Skip functionality is only available for server-side background AI translations.', 'translatesense' ),
					array( 'status' => 400 )
				);
			}
		}

		// Check if any job is pending or running.
		$has_active = false;
		foreach ( $jobs as $j ) {
			if ( in_array( $j['status'], array( 'pending', 'running' ), true ) ) {
				$has_active = true;
				break;
			}
		}

		if ( ! $has_active ) {
			return new WP_Error(
				'no_active_jobs',
				__( 'No pending or running translation jobs remain to skip for this post.', 'translatesense' ),
				array( 'status' => 400 )
			);
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// 1. Atomically update all pending jobs for this post & batch to skipped
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$skipped_count = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'skipped', progress_status = %s, updated_at = %s WHERE batch_id = %s AND post_id = %d AND status = 'pending' AND provider IN ('openai', 'gemini', 'deepseek', 'claude')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				__( 'Skipped by user', 'translatesense' ),
				$now,
				$batch_id,
				$post_id
			)
		);

		// 2. Atomically record cancellation request for active running job
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$cancelling_count = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'cancelling', progress_status = %s, updated_at = %s WHERE batch_id = %s AND post_id = %d AND status = 'running' AND provider IN ('openai', 'gemini', 'deepseek', 'claude')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				__( 'Cancellation requested...', 'translatesense' ),
				$now,
				$batch_id,
				$post_id
			)
		);

		// If no active jobs left, unschedule cron.
		self::unschedule_cron_if_idle();

		// Return updated batch status.
		$updated_status = self::get_batch_status( $batch_id );

		return array(
			'success'          => true,
			'message'          => __( 'Translations skipped successfully.', 'translatesense' ),
			'batch_id'         => $batch_id,
			'post_id'          => $post_id,
			'skipped_count'    => $skipped_count,
			'cancelling_count' => $cancelling_count,
			'batch_status'     => $updated_status,
		);
	}
}
