<?php
/**
 * Feature bootstrap and hook registration for incremental re-translation.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Re_Translate;

use TranslateSense\Includes\Content\Processor\Block_Processor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides the shared re-translate manager and commits manifests after translation.
 * Source save/Elementor before_save/delete hooks are handled directly in Content_Parser.
 */
class Re_Translate {

	/**
	 * Shared manager instance.
	 *
	 * @var Re_Translate_Manager|null
	 */
	private static $manager = null;

	/**
	 * Register post-translated manifest commit hook.
	 */
	public static function init(): void {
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
				delete_post_meta( $target_post_id, Re_Translate_Manager::OUTDATED_META_KEY );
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
}
