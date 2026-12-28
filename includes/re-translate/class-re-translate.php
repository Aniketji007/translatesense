<?php
/**
 * Feature bootstrap and hook registration for incremental re-translation.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Re_Translate;

use TranslateSense\Includes\Bulk\Bulk_Process;
use TranslateSense\Includes\Content\Processor\Block_Processor;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers source-save and post-translated hooks that delegate background
 * re-translation to the existing Bulk_Process queue.
 */
class Re_Translate {

	/**
	 * Shared manager instance.
	 *
	 * @var Re_Translate_Manager|null
	 */
	private static $manager = null;

	/**
	 * Register incremental re-translation hooks.
	 */
	public static function init(): void {
		add_action( 'save_post', array( __CLASS__, 'handle_save_post' ), 30, 2 );
		add_action( 'elementor/document/after_save', array( __CLASS__, 'handle_elementor_after_save' ), 20, 1 );
		add_action( 'translatesense_after_translate_post', array( __CLASS__, 'handle_after_translate_post' ), 10, 2 );
	}

	/**
	 * Get the shared manager instance.
	 *
	 * @return Re_Translate_Manager
	 */
	public static function manager(): Re_Translate_Manager {
		if ( null === self::$manager ) {
			self::$manager = new Re_Translate_Manager();
		}

		return self::$manager;
	}

	/**
	 * Handle Gutenberg / Classic source post saves.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object.
	 */
	public static function handle_save_post( $post_id, $post = null ): void {
		$post_id = absint( $post_id );
		if ( ! self::should_process_source_post( $post_id, $post ) ) {
			return;
		}

		if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) && defined( 'ELEMENTOR_VERSION' ) ) {
			return;
		}

		self::manager()->handle_source_update( $post_id );
	}

	/**
	 * Handle Elementor source document saves.
	 *
	 * @param mixed $document Elementor document instance.
	 */
	public static function handle_elementor_after_save( $document ): void {
		if ( ! is_object( $document ) || ! method_exists( $document, 'get_id' ) ) {
			return;
		}

		if ( ( method_exists( $document, 'is_autosave' ) && $document->is_autosave() ) || ( method_exists( $document, 'is_revision' ) && $document->is_revision() ) ) {
			return;
		}

		$post_id = absint( $document->get_id() );
		if ( ! self::should_process_source_post( $post_id ) ) {
			return;
		}

		self::manager()->handle_source_update( $post_id );
	}

	/**
	 * Commit or synchronize target manifest after translation completes.
	 *
	 * Triggered by `translatesense_after_translate_post` (bulk and sync flows)
	 * and by `Content_Parser::finalize_pending_translation()` (editor saves).
	 * When an in-memory collector is active for the target post, it is committed
	 * directly without re-extracting source or target content.
	 *
	 * @param int $source_post_id Source post ID.
	 * @param int $target_post_id Target translated post ID.
	 */
	public static function handle_after_translate_post( int $source_post_id, int $target_post_id ): void {
		$source_post_id = absint( $source_post_id );
		$target_post_id = absint( $target_post_id );

		if ( $source_post_id <= 0 || $target_post_id <= 0 || $source_post_id === $target_post_id ) {
			return;
		}

		$manager   = self::manager();
		$collector = $manager->get_collector( $target_post_id );
		if ( null !== $collector ) {
			if ( $collector->has_staged( 'default' ) ) {
				// Align bulk manifest keys and duplicate suffixes with the canonical
				// persisted source/target extraction used by editor translation.
				$manager->populate_collector_from_posts( $collector, $source_post_id, $target_post_id );

				$collector->commit_batch(
					'default',
					array(
						'is_full_commit' => true,
						'check_source'   => true,
					)
				);
			}
			return;
		}

		if (
			metadata_exists( 'post', $target_post_id, '_translatesense_translation_update_pending' )
			|| metadata_exists( 'post', $target_post_id, Block_Processor::META_FLAG )
		) {
			return;
		}

		$manager->mark_target_synced( $source_post_id, $target_post_id );
	}

	/**
	 * Check whether a saved post is an eligible source post.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Optional post object.
	 * @return bool
	 */
	private static function should_process_source_post( int $post_id, $post = null ): bool {
		if ( $post_id <= 0 || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return false;
		}

		if ( doing_action( Bulk_Process::AS_HOOK ) ) {
			return false;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return false;
		}

		if (
			metadata_exists( 'post', $post_id, '_translatesense_translation_update_pending' )
			|| metadata_exists( 'post', $post_id, Block_Processor::META_FLAG )
		) {
			return false;
		}

		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || 'ts_config_post' === $post->post_type ) {
			return false;
		}

		if ( ! Polylang_Bridge::is_polylang_active() || ! Polylang_Bridge::is_translated_post_type( (string) $post->post_type ) ) {
			return false;
		}

		$source_id = absint( get_post_meta( $post_id, '_translatesense_source_id', true ) );
		if ( $source_id > 0 && $source_id !== $post_id ) {
			return false;
		}

		// Also treat non-default-language Polylang translations as targets even when
		// `_translatesense_source_id` was not set yet (e.g. posts created before plugin activation).
		$post_lang    = Polylang_Bridge::get_post_language( $post_id );
		$default_lang = Polylang_Bridge::get_default_language();
		if ( '' !== (string) $post_lang && '' !== (string) $default_lang && $post_lang !== $default_lang ) {
			$translations = (array) Polylang_Bridge::get_post_translations( $post_id );
			if ( ! empty( $translations[ $default_lang ] ) && absint( $translations[ $default_lang ] ) !== $post_id ) {
				return false;
			}
		}

		return current_user_can( 'edit_post', $post_id );
	}
}
