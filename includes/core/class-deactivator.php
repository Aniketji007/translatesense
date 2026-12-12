<?php
/**
 * Plugin deactivation tasks.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Core;

use TranslateSense\Includes\Bulk\Bulk_Process;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin deactivation tasks.
 */
class Deactivator {

	/**
	 * Run deactivation tasks.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'translatesense_cache_cleanup' );
		Bulk_Process::unschedule_actions();
	}
}
