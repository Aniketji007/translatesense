<?php
/**
 * Dispatcher and background worker trait for bulk translation.
 *
 * @package TranslateSense
 */

declare(strict_types=1);

namespace TranslateSense\Includes\Bulk;

use TranslateSense\Includes\Content\Parser\Content_Parser;
use TranslateSense\Includes\Content\Parser\Custom_Fields\Custom_Field_Manager;
use TranslateSense\Includes\Content\Parser\Media\Media_Parser;
use TranslateSense\Includes\Content\Parser\Taxonomy\Taxonomy_Parser;
use TranslateSense\Includes\Translation\Translate;
use TranslateSense\Includes\Translation\Taxonomy\Taxonomy_Translator;
use TranslateSense\Includes\Database\Hashing_Db;
use TranslateSense\Includes\Integrations\Polylang\Polylang_Bridge;
use TranslateSense\Includes\Admin\Editor_Integration;
use TranslateSense\Includes\Translation\Statics;
use TranslateSense\Includes\Content\Processor\Block_Processor;
use TranslateSense\Includes\Helper\Utils;
use TranslateSense\Includes\Integrations\WC\Product_Attribute_Translator;
use TranslateSense\Includes\Re_Translate\Re_Translate;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background queue dispatcher, Action Scheduler, locking, watchdog, retry, and worker methods.
 */
trait Bulk_Process_Dispatcher_Trait {
	/**
	 * Tracks whether a backend translation job has already run in this PHP request.
	 *
	 * @var bool
	 */
	private static $processed_in_current_request = false;

	/**
	 * Tracks whether an async loopback kick is pending after Action Scheduler releases its batch claim.
	 *
	 * @var bool
	 */
	private static $pending_after_queue_kick = false;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( self::AS_HOOK, array( __CLASS__, 'process_cron_tick' ) );
		// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Conservative watchdog fallback interval (default 2 minutes) to recover missed loopback dispatches.
		add_filter( 'cron_schedules', array( __CLASS__, 'add_watchdog_cron_schedule' ) );
		add_action( self::WATCHDOG_HOOK, array( __CLASS__, 'run_watchdog' ) );
		add_action( 'init', array( __CLASS__, 'maybe_migrate_legacy_cron' ), 20 );
		add_filter( 'action_scheduler_maximum_execution_time_likely_to_be_exceeded', array( __CLASS__, 'limit_queue_runner_after_job' ), 999 );
		add_action( 'action_scheduler_after_process_queue', array( __CLASS__, 'maybe_kick_after_queue' ) );
	}

	/**
	 * Register conservative WP-Cron schedule for the bulk queue watchdog fallback.
	 *
	 * @param mixed $schedules Existing cron schedules.
	 * @return array
	 */
	public static function add_watchdog_cron_schedule( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			$schedules = array();
		}

		$interval = (int) apply_filters( 'translatesense_bulk_watchdog_interval', 2 * MINUTE_IN_SECONDS );
		$interval = max( MINUTE_IN_SECONDS, $interval );

		$schedules[ self::WATCHDOG_INTERVAL ] = array(
			'interval' => $interval,
			'display'  => __( 'Every 2 Minutes (TranslateSense Bulk Watchdog)', 'translatesense' ),
		);

		return $schedules;
	}

	/**
	 * Stop Action Scheduler's queue runner after one TranslateSense backend job executes in this request.
	 *
	 * @param mixed $likely_exceeded Existing runner limit state.
	 * @return bool
	 */
	public static function limit_queue_runner_after_job( $likely_exceeded ): bool {
		if ( self::$processed_in_current_request && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}

		return (bool) $likely_exceeded;
	}

	/**
	 * Migrate any legacy WP-Cron bulk translation events to Action Scheduler.
	 *
	 * @return void
	 */
	public static function maybe_migrate_legacy_cron(): void {
		$has_legacy = wp_next_scheduled( self::LEGACY_CRON_HOOK ) || wp_next_scheduled( self::LEGACY_IMMEDIATE_CRON_HOOK );
		if ( ! $has_legacy ) {
			return;
		}

		wp_clear_scheduled_hook( self::LEGACY_CRON_HOOK );
		wp_clear_scheduled_hook( self::LEGACY_IMMEDIATE_CRON_HOOK );

		$next_delay = self::get_next_backend_dispatch_delay();
		if ( $next_delay >= 0 ) {
			self::schedule_dispatcher( $next_delay );
			self::ensure_watchdog_scheduled();
			if ( 0 === $next_delay ) {
				self::kick_async_dispatcher();
			}
		}
	}

	/**
	 * Remove retry metadata entries for jobs that are no longer pending or running.
	 *
	 * @return void
	 */
	private static function prune_retry_meta(): void {
		$map = self::get_retry_meta_map();
		if ( empty( $map ) ) {
			return;
		}

		global $wpdb;
		$table              = self::get_table_name();
		$excluded_providers = self::get_browser_provider_sql_list();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$active_ids = $wpdb->get_col(
			"SELECT id FROM {$table} WHERE status IN ('pending', 'running') AND item_type = 'post' AND provider NOT IN ({$excluded_providers})" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$active_lookup = array_flip( array_map( 'intval', (array) $active_ids ) );
		$pruned        = array();
		foreach ( $map as $jid => $entry ) {
			$job_id = (int) $jid;
			if ( isset( $active_lookup[ $job_id ] ) ) {
				$pruned[ $job_id ] = $entry;
			}
		}

		if ( empty( $pruned ) ) {
			delete_option( self::RETRY_META_OPTION );
		} elseif ( count( $pruned ) !== count( $map ) ) {
			update_option( self::RETRY_META_OPTION, $pruned, false );
		}
	}

	/**
	 * Check whether Action Scheduler public APIs are available and initialized.
	 *
	 * @return bool
	 */
	private static function is_action_scheduler_ready(): bool {
		return ( function_exists( 'as_enqueue_async_action' ) || function_exists( 'as_schedule_single_action' ) )
			&& ( function_exists( 'as_has_scheduled_action' ) || function_exists( 'as_next_scheduled_action' ) )
			&& function_exists( 'as_unschedule_all_actions' )
			&& class_exists( 'ActionScheduler', false )
			&& \ActionScheduler::is_initialized();
	}

	/**
	 * Ensure Action Scheduler is loaded and initialized before calling its APIs.
	 *
	 * @return bool
	 */
	private static function ensure_action_scheduler_initialized(): bool {
		if ( self::is_action_scheduler_ready() ) {
			return true;
		}

		$bootstrap = TRANSLATESENSE_PLUGIN_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

		if ( ! class_exists( 'ActionScheduler', false ) && file_exists( $bootstrap ) && is_readable( $bootstrap ) ) {
			require_once $bootstrap;
		}

		// Action Scheduler initializes itself on `init` priority 1; avoid calling APIs earlier.
		if ( ! did_action( 'init' ) ) {
			return self::is_action_scheduler_ready();
		}

		if ( ! class_exists( 'ActionScheduler', false ) && did_action( 'plugins_loaded' ) && class_exists( 'ActionScheduler_Versions', false ) ) {
			$versions = \ActionScheduler_Versions::instance();
			if ( ! $versions->latest_version() && function_exists( 'action_scheduler_register_3_dot_9_dot_3' ) ) {
				action_scheduler_register_3_dot_9_dot_3();
			}
			if ( $versions->latest_version() ) {
				\ActionScheduler_Versions::initialize_latest_version();
			}
		}

		return self::is_action_scheduler_ready();
	}

	/**
	 * Check whether any dispatcher action (pending or in-progress) is scheduled.
	 *
	 * @return bool
	 */
	private static function has_scheduled_dispatcher_action(): bool {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return (bool) as_has_scheduled_action( self::AS_HOOK, null, self::AS_GROUP );
		}

		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return false !== as_next_scheduled_action( self::AS_HOOK, null, self::AS_GROUP );
		}

		return false;
	}

	/**
	 * Check whether a pending dispatcher action is already queued in Action Scheduler.
	 *
	 * @return bool
	 */
	private static function has_pending_dispatcher_action(): bool {
		if ( ! self::ensure_action_scheduler_initialized() ) {
			return false;
		}

		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$pending_actions = as_get_scheduled_actions(
				array(
					'hook'     => self::AS_HOOK,
					'group'    => self::AS_GROUP,
					'status'   => 'pending',
					'per_page' => 1,
					'orderby'  => 'none',
				),
				'ids'
			);

			return ! empty( $pending_actions );
		}

		return false !== as_next_scheduled_action( self::AS_HOOK, null, self::AS_GROUP );
	}

	/**
	 * Acquire a short MySQL advisory lock around dispatcher scheduling to prevent duplicate actions.
	 *
	 * @param string $lock_name Deterministic site-scoped lock identifier.
	 * @param int    $timeout   Wait timeout in seconds.
	 * @return bool
	 */
	private static function acquire_db_lock( string $lock_name, int $timeout = 0 ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, max( 0, $timeout ) ) );
		return '1' === (string) $lock;
	}

	/**
	 * Release a previously acquired MySQL advisory lock.
	 *
	 * @param string $lock_name Deterministic site-scoped lock identifier.
	 * @return void
	 */
	private static function release_db_lock( string $lock_name ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	/**
	 * Build deterministic site-scoped MySQL lock name within the 64-char limit.
	 *
	 * @param string $prefix Short lock prefix.
	 * @return string
	 */
	private static function get_lock_name( string $prefix = 'ts_bulk_' ): string {
		return substr( $prefix, 0, 16 ) . substr( hash( 'sha256', (string) site_url() ), 0, 32 );
	}

	/**
	 * Schedule the Action Scheduler bulk dispatcher if no pending action exists.
	 *
	 * @param int $delay Optional delay in seconds before the action runs.
	 * @return int Scheduled action ID, or 0 if not scheduled.
	 */
	private static function schedule_dispatcher( int $delay = 0 ): int {
		if ( ! self::ensure_action_scheduler_initialized() ) {
			return 0;
		}

		$sched_lock    = self::get_lock_name( 'ts_bulk_sched_' );
		$lock_acquired = self::acquire_db_lock( $sched_lock, 2 );

		try {
			if ( self::has_pending_dispatcher_action() ) {
				return 0;
			}

			/*
			 * Action Scheduler's $unique flag rejects scheduling while an action with
			 * the same hook and group is `in-progress`. Use `$unique = true` when no
			 * dispatcher is pending or running for atomic deduplication; when a
			 * dispatcher is currently running (e.g. continuation from inside
			 * `process_cron_tick()` or a concurrent batch creation), the scheduler
			 * lock serializes queueing of a single pending successor action.
			 */
			$use_unique = ! self::has_scheduled_dispatcher_action();

			if ( ! $lock_acquired && ! $use_unique ) {
				return 0;
			}

			if ( $delay <= 0 && function_exists( 'as_enqueue_async_action' ) ) {
				return (int) as_enqueue_async_action( self::AS_HOOK, array(), self::AS_GROUP, $use_unique );
			}

			if ( function_exists( 'as_schedule_single_action' ) ) {
				return (int) as_schedule_single_action( time() + max( 0, $delay ), self::AS_HOOK, array(), self::AS_GROUP, $use_unique );
			}
		} finally {
			if ( $lock_acquired ) {
				self::release_db_lock( $sched_lock );
			}
		}

		return 0;
	}

	/**
	 * Isolated adapter to prompt Action Scheduler's async loopback runner safely.
	 * Falls back to WP-Cron (`spawn_cron`) if loopback dispatch fails.
	 *
	 * @return string Dispatch outcome code for diagnostics.
	 */
	private static function kick_async_dispatcher(): string {
		if ( ! apply_filters( 'translatesense_bulk_allow_async_kick', true ) ) {
			return 'skipped_filtered';
		}

		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			return 'skipped_cli_or_uninstall';
		}

		// When already inside Action Scheduler's own async request handler, AS dispatches on completion.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'as_async_request_queue_runner' === sanitize_key( wp_unslash( $_REQUEST['action'] ) ) ) {
			return 'deferred_to_as_runner';
		}

		if ( ! self::ensure_action_scheduler_initialized() || ! has_action( 'action_scheduler_run_queue' ) ) {
			return 'unavailable';
		}

		if ( method_exists( '\ActionScheduler', 'runner' ) && \ActionScheduler::runner()->has_maximum_concurrent_batches() ) {
			return 'skipped_max_batches';
		}

		if ( method_exists( '\ActionScheduler', 'store' ) && ! \ActionScheduler::store()->has_pending_actions_due() ) {
			return 'skipped_not_due';
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( ! apply_filters( 'action_scheduler_allow_async_request_runner', true ) ) {
			return 'skipped_as_filter';
		}

		$target_url = add_query_arg(
			array(
				'action' => 'as_async_request_queue_runner',
				'nonce'  => wp_create_nonce( 'as_async_request_queue_runner' ),
			),
			admin_url( 'admin-ajax.php' )
		);

		$cookies = array();
		if ( is_user_logged_in() && ! empty( $_COOKIE ) && is_array( $_COOKIE ) ) {
			foreach ( $_COOKIE as $cookie_name => $cookie_val ) {
				if ( is_scalar( $cookie_val ) ) {
					$cookies[ sanitize_key( (string) $cookie_name ) ] = sanitize_text_field( wp_unslash( (string) $cookie_val ) );
				}
			}
		}

		$response = wp_remote_post(
			esc_url_raw( $target_url ),
			array(
				'timeout'     => 0.01,
				'blocking'    => false,
				'redirection' => 0,
				'cookies'     => $cookies,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
			return 'loopback_error:' . sanitize_key( $response->get_error_code() );
		}

		return 'dispatched';
	}

	/**
	 * Ensure the conservative WP-Cron watchdog fallback event is scheduled while queue work exists.
	 *
	 * @return void
	 */
	private static function ensure_watchdog_scheduled(): void {
		if ( ! wp_next_scheduled( self::WATCHDOG_HOOK ) ) {
			wp_schedule_event( time() + ( 2 * MINUTE_IN_SECONDS ), self::WATCHDOG_INTERVAL, self::WATCHDOG_HOOK );
		}
	}

	/**
	 * Watchdog fallback: restores a missing dispatcher if eligible backend work or stale running jobs remain.
	 * Never executes translations directly and never duplicates an active dispatcher.
	 *
	 * @return void
	 */
	public static function run_watchdog(): void {
		if ( ! self::has_pending_or_running_jobs() ) {
			self::unschedule_actions();
			return;
		}

		if ( ! self::ensure_action_scheduler_initialized() ) {
			return;
		}

		// If a dispatcher action is already pending or in-progress, let it handle the queue.
		if ( self::has_scheduled_dispatcher_action() ) {
			return;
		}

		$next_delay = self::get_next_backend_dispatch_delay();
		if ( $next_delay >= 0 ) {
			$action_id    = self::schedule_dispatcher( $next_delay );
			$kick_outcome = ( 0 === $next_delay ) ? self::kick_async_dispatcher() : 'delayed_' . $next_delay;
			self::record_dispatch_metric( $action_id, $next_delay, 'watchdog:' . $kick_outcome );
			return;
		}

		// No pending jobs exist; schedule recovery only if a running job has gone stale.
		if ( self::has_stale_running_jobs() ) {
			$action_id    = self::schedule_dispatcher( 0 );
			$kick_outcome = self::kick_async_dispatcher();
			self::record_dispatch_metric( $action_id, 0, 'watchdog_stale:' . $kick_outcome );
		}
	}

	/**
	 * Schedule Action Scheduler dispatcher if needed for backend jobs.
	 */
	public static function schedule_cron_if_needed(): void {
		$next_delay = self::get_next_backend_dispatch_delay();
		if ( $next_delay < 0 ) {
			$next_delay = 0;
		}

		$action_id = self::schedule_dispatcher( $next_delay );
		self::ensure_watchdog_scheduled();

		if ( $action_id > 0 ) {
			self::record_dispatch_metric( $action_id, $next_delay, 'scheduled' );
		}
	}

	/**
	 * Unschedule all bulk translation dispatcher actions, watchdog fallback, and legacy WP-Cron hooks.
	 *
	 * @return void
	 */
	public static function unschedule_actions(): void {
		wp_clear_scheduled_hook( self::LEGACY_CRON_HOOK );
		wp_clear_scheduled_hook( self::LEGACY_IMMEDIATE_CRON_HOOK );
		wp_clear_scheduled_hook( self::WATCHDOG_HOOK );

		if ( self::ensure_action_scheduler_initialized() ) {
			as_unschedule_all_actions( self::AS_HOOK, array(), self::AS_GROUP );
		}
	}

	/**
	 * Remove queue dispatcher actions only when no backend jobs remain.
	 */
	public static function unschedule_cron_if_idle(): void {
		if ( self::has_pending_or_running_jobs() ) {
			return;
		}

		self::unschedule_actions();
	}

	/**
	 * Ensure the async dispatcher is queued and request prompt loopback execution.
	 */
	public static function trigger_async_cron(): void {
		$next_delay = self::get_next_backend_dispatch_delay();
		if ( $next_delay < 0 ) {
			$next_delay = 0;
		}

		$action_id = self::schedule_dispatcher( $next_delay );
		self::ensure_watchdog_scheduled();

		if ( 0 === $next_delay ) {
			$kick_outcome = self::kick_async_dispatcher();
			self::record_dispatch_metric( $action_id, 0, $kick_outcome );
		} elseif ( $action_id > 0 ) {
			self::record_dispatch_metric( $action_id, $next_delay, 'delayed_' . $next_delay );
		}
	}

	/**
	 * Dispatch the deferred async loopback kick once Action Scheduler releases its queue claim.
	 *
	 * @return void
	 */
	public static function maybe_kick_after_queue(): void {
		if ( ! self::$pending_after_queue_kick ) {
			return;
		}

		self::$pending_after_queue_kick = false;
		$kick_outcome                   = self::kick_async_dispatcher();
		self::record_dispatch_metric( 0, 0, $kick_outcome );
	}

	/**
	 * Main background worker.
	 *
	 * Processes at most ONE eligible backend translation job per PHP request,
	 * releases the worker lock after persisting final state, and schedules/kicks
	 * the next dispatcher when work remains.
	 *
	 * @return void
	 */
	public static function process_cron_tick(): void {
		if ( ! self::ensure_action_scheduler_initialized() ) {
			return;
		}

		$lock_name = self::get_lock_name( 'ts_bulk_' );
		if ( ! self::acquire_db_lock( $lock_name, 0 ) ) {
			self::increment_diagnostic_counter( 'lock_contentions' );
			return;
		}

		$worker_started_at = gmdate( 'Y-m-d H:i:s' );
		$worker_start_ts   = microtime( true );
		$job_event         = null;
		$next_delay        = -1;
		$has_running       = false;

		try {
			self::cleanup_expired_jobs();
			self::recover_stale_running_jobs();

			$job_event   = self::process_next_backend_job();
			$next_delay  = self::get_next_backend_dispatch_delay();
			$has_running = ( $next_delay < 0 ) ? self::has_pending_or_running_jobs() : true;
		} finally {
			self::release_db_lock( $lock_name );
		}

		$dispatch_action_id = 0;
		$kick_outcome       = 'none';

		if ( $next_delay >= 0 ) {
			$dispatch_action_id = self::schedule_dispatcher( $next_delay );
			self::ensure_watchdog_scheduled();
			if ( 0 === $next_delay ) {
				if ( doing_action( 'action_scheduler_run_queue' ) ) {
					self::$pending_after_queue_kick = true;
					$kick_outcome                   = 'deferred_after_queue';
				} else {
					$kick_outcome = self::kick_async_dispatcher();
				}
			} else {
				$kick_outcome = 'delayed_' . $next_delay;
			}
			self::record_dispatch_metric( $dispatch_action_id, $next_delay, $kick_outcome );
		} elseif ( $has_running ) {
			self::ensure_watchdog_scheduled();
		} else {
			self::unschedule_cron_if_idle();
		}

		if ( is_array( $job_event ) ) {
			$job_event['started_at']         = $job_event['started_at'] ?? $worker_started_at;
			$job_event['ended_at']           = $job_event['ended_at'] ?? gmdate( 'Y-m-d H:i:s' );
			$job_event['duration_ms']        = $job_event['duration_ms'] ?? (int) round( ( microtime( true ) - $worker_start_ts ) * 1000 );
			$job_event['lock_acquired']      = true;
			$job_event['dispatch_action_id'] = $dispatch_action_id;
			$job_event['kick_outcome']       = $kick_outcome;
			self::record_worker_diagnostic_event( $job_event );
		}
	}

	/**
	 * Check for due pending backend jobs without running cleanup queries.
	 *
	 * @return bool
	 */
	private static function has_pending_backend_jobs(): bool {
		return 0 === self::get_next_backend_dispatch_delay();
	}

	/**
	 * Determine the delay (in seconds) before the next backend job is eligible to run.
	 *
	 * @return int -1 when no pending backend jobs exist, 0 when due now, >0 when all pending jobs are backed off.
	 */
	private static function get_next_backend_dispatch_delay(): int {
		global $wpdb;
		$table              = self::get_table_name();
		$excluded_providers = self::get_browser_provider_sql_list();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$pending_ids = $wpdb->get_col(
			"SELECT id FROM {$table} WHERE status = 'pending' AND item_type = 'post' AND provider NOT IN ({$excluded_providers}) ORDER BY id ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( empty( $pending_ids ) ) {
			return -1;
		}

		$meta            = self::get_retry_meta_map();
		$now             = time();
		$earliest_future = null;

		foreach ( $pending_ids as $raw_id ) {
			$jid           = (int) $raw_id;
			$next_retry_at = isset( $meta[ $jid ]['next_retry_at'] ) ? (int) $meta[ $jid ]['next_retry_at'] : 0;
			if ( $next_retry_at <= $now ) {
				return 0;
			}
			if ( null === $earliest_future || $next_retry_at < $earliest_future ) {
				$earliest_future = $next_retry_at;
			}
		}

		return null !== $earliest_future ? max( 1, $earliest_future - $now ) : 0;
	}

	/**
	 * Check whether any backend post jobs have remained in `running` past the stale lease timeout.
	 *
	 * @return bool
	 */
	private static function has_stale_running_jobs(): bool {
		global $wpdb;
		$table              = self::get_table_name();
		$excluded_providers = self::get_browser_provider_sql_list();
		$timeout            = self::get_running_job_timeout();
		$cutoff             = gmdate( 'Y-m-d H:i:s', time() - $timeout );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$stale_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE status = 'running' AND item_type = 'post' AND updated_at < %s AND provider NOT IN ({$excluded_providers}) LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			)
		);

		return ! empty( $stale_id );
	}

	/**
	 * Get stale-running recovery timeout in seconds.
	 *
	 * @return int
	 */
	private static function get_running_job_timeout(): int {
		$timeout = (int) apply_filters( 'translatesense_bulk_running_job_timeout', self::RUNNING_JOB_TIMEOUT );
		return max( 2 * MINUTE_IN_SECONDS, $timeout );
	}

	/**
	 * Get bounded maximum attempt count for backend translation jobs.
	 *
	 * @return int
	 */
	private static function get_max_retry_attempts(): int {
		$max = (int) apply_filters( 'translatesense_bulk_max_attempts', self::MAX_RETRY_ATTEMPTS );
		return max( 1, min( 5, $max ) );
	}

	/**
	 * Recover backend post jobs left in `running` beyond the lease timeout after an unexpected worker exit.
	 * Must be called while holding the site-wide worker lock.
	 *
	 * @return int Number of recovered or finalized stale jobs.
	 */
	private static function recover_stale_running_jobs(): int {
		global $wpdb;
		$table              = self::get_table_name();
		$excluded_providers = self::get_browser_provider_sql_list();
		$cutoff             = gmdate( 'Y-m-d H:i:s', time() - self::get_running_job_timeout() );
		$now                = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$stale_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, batch_id, provider, updated_at FROM {$table} WHERE status = 'running' AND item_type = 'post' AND updated_at < %s AND provider NOT IN ({$excluded_providers}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			),
			ARRAY_A
		);

		if ( empty( $stale_rows ) ) {
			return 0;
		}

		$recovered    = 0;
		$max_attempts = self::get_max_retry_attempts();

		foreach ( $stale_rows as $row ) {
			$job_id       = (int) $row['id'];
			$observed_at  = (string) $row['updated_at'];
			$meta         = self::get_job_retry_meta( $job_id );
			$next_attempt = (int) ( $meta['attempts'] ?? 0 ) + 1;

			if ( $next_attempt < $max_attempts ) {
				$updates = array(
					'status'          => 'pending',
					'progress_status' => __( 'Recovered interrupted job; retrying...', 'translatesense' ),
					'error_message'   => __( 'Previous worker stopped unexpectedly; job requeued automatically.', 'translatesense' ),
					'updated_at'      => $now,
				);
			} else {
				$updates = array(
					'status'          => 'failed',
					'progress_status' => __( 'Failed: Worker timed out repeatedly', 'translatesense' ),
					'error_message'   => __( 'The background translation worker stopped unexpectedly before finishing this job. Please retry.', 'translatesense' ),
					'updated_at'      => $now,
				);
			}

			// Atomic claim on the observed stale timestamp so an active update is never overwritten.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->update(
				$table,
				$updates,
				array(
					'id'         => $job_id,
					'status'     => 'running',
					'updated_at' => $observed_at,
				),
				array( '%s', '%s', '%s', '%s' ),
				array( '%d', '%s', '%s' )
			);

			if ( 1 === (int) $updated ) {
				++$recovered;
				self::increment_diagnostic_counter( 'stale_jobs_recovered' );

				if ( 'pending' === $updates['status'] ) {
					self::set_job_retry_meta( $job_id, $next_attempt, time() + 15, 'worker_interrupted' );
				} else {
					self::clear_job_retry_meta( $job_id );
					self::increment_diagnostic_counter( 'jobs_failed' );
				}
			}
		}

		return $recovered;
	}

	/**
	 * Load per-job retry metadata map.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function get_retry_meta_map(): array {
		$raw = get_option( self::RETRY_META_OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Get retry metadata for a single job ID.
	 *
	 * @param int $job_id Queue job ID.
	 * @return array<string, mixed>
	 */
	private static function get_job_retry_meta( int $job_id ): array {
		$map = self::get_retry_meta_map();
		return isset( $map[ $job_id ] ) && is_array( $map[ $job_id ] ) ? $map[ $job_id ] : array();
	}

	/**
	 * Persist retry metadata for a single job ID.
	 *
	 * @param int      $job_id              Queue job ID.
	 * @param int      $attempts            Number of completed attempts.
	 * @param int      $next_retry_at       UTC Unix timestamp when the job becomes eligible again.
	 * @param string   $last_error_code     Sanitized error category/code.
	 * @param int|null $rate_limit_failures Optional consecutive rate-limit failure counter.
	 * @return void
	 */
	private static function set_job_retry_meta( int $job_id, int $attempts, int $next_retry_at, string $last_error_code, ?int $rate_limit_failures = null ): void {
		if ( $job_id <= 0 ) {
			return;
		}

		$map      = self::get_retry_meta_map();
		$existing = isset( $map[ $job_id ] ) && is_array( $map[ $job_id ] ) ? $map[ $job_id ] : array();
		$entry    = array(
			'attempts'        => max( 0, $attempts ),
			'next_retry_at'   => max( 0, $next_retry_at ),
			'last_error_code' => sanitize_key( $last_error_code ),
		);

		if ( null !== $rate_limit_failures ) {
			$entry['rate_limit_failures'] = max( 0, $rate_limit_failures );
		} elseif ( isset( $existing['rate_limit_failures'] ) ) {
			$entry['rate_limit_failures'] = max( 0, (int) $existing['rate_limit_failures'] );
		}

		$map[ $job_id ] = $entry;

		update_option( self::RETRY_META_OPTION, $map, false );
	}

	/**
	 * Reset the consecutive rate-limit failure counter for a job after a successful AI request.
	 *
	 * @param int $job_id Queue job ID.
	 * @return void
	 */
	private static function reset_rate_limit_counter( int $job_id ): void {
		if ( $job_id <= 0 ) {
			return;
		}

		$map = self::get_retry_meta_map();
		if ( ! isset( $map[ $job_id ] ) || ! is_array( $map[ $job_id ] ) ) {
			return;
		}

		if ( empty( $map[ $job_id ]['rate_limit_failures'] ) ) {
			return;
		}

		$map[ $job_id ]['rate_limit_failures'] = 0;
		update_option( self::RETRY_META_OPTION, $map, false );
	}

	/**
	 * Detect whether a job error represents a provider quota/rate-limit error
	 * from either direct API requests (`wp_remote_post()`) or the WordPress AI Client connector.
	 *
	 * @param \Throwable    $e        Caught exception.
	 * @param WP_Error|null $wp_error Optional originating WP_Error.
	 * @return bool
	 */
	private static function is_rate_limit_error( \Throwable $e, ?WP_Error $wp_error = null ): bool {
		$error_data   = $wp_error ? $wp_error->get_error_data() : null;
		$status       = ( is_array( $error_data ) && isset( $error_data['status'] ) ) ? (int) $error_data['status'] : 0;
		$original_msg = ( is_array( $error_data ) && ! empty( $error_data['original'] ) ) ? strtolower( (string) $error_data['original'] ) : '';
		$msg_lower    = strtolower( $e->getMessage() );
		$haystack     = $msg_lower . ' ' . $original_msg;

		// Never misclassify explicit auth or disabled billing errors as retryable rate limits.
		if (
			in_array( $status, array( 400, 401, 403, 404, 422 ), true )
			|| false !== strpos( $original_msg, 'billing_not_active' )
			|| false !== strpos( $original_msg, 'api key not valid' )
			|| false !== strpos( $original_msg, 'incorrect api key' )
		) {
			return false;
		}

		if ( 429 === $status ) {
			return true;
		}

		$patterns = array(
			'api quota / rate limit reached',
			'rate limit',
			'too many requests',
			'resource exhausted',
			'resource_exhausted',
			'exceeded your current quota',
		);

		foreach ( $patterns as $pattern ) {
			if ( false !== strpos( $haystack, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove retry metadata for a finalized or manually retried job ID.
	 *
	 * @param int $job_id Queue job ID.
	 * @return void
	 */
	private static function clear_job_retry_meta( int $job_id ): void {
		if ( $job_id <= 0 ) {
			return;
		}

		$map = self::get_retry_meta_map();
		if ( isset( $map[ $job_id ] ) ) {
			unset( $map[ $job_id ] );
			if ( empty( $map ) ) {
				delete_option( self::RETRY_META_OPTION );
			} else {
				update_option( self::RETRY_META_OPTION, $map, false );
			}
		}
	}

	/**
	 * Return job IDs currently waiting out a retry backoff window.
	 *
	 * @param int $now Current UTC Unix timestamp.
	 * @return int[]
	 */
	private static function get_delayed_job_ids( int $now ): array {
		$map     = self::get_retry_meta_map();
		$delayed = array();

		foreach ( $map as $jid => $info ) {
			$job_id = (int) $jid;
			if ( $job_id > 0 && is_array( $info ) && ! empty( $info['next_retry_at'] ) && (int) $info['next_retry_at'] > $now ) {
				$delayed[] = $job_id;
			}
		}

		return $delayed;
	}

	/**
	 * Classify a job failure into retryable (`rate_limit` / `transient`) or `non_retryable`.
	 *
	 * @param \Throwable    $e        Caught exception.
	 * @param WP_Error|null $wp_error Optional originating WP_Error.
	 * @return array{ retryable: bool, category: string }
	 */
	private static function classify_job_failure( \Throwable $e, ?WP_Error $wp_error = null ): array {
		if ( $e instanceof \UnexpectedValueException ) {
			return array(
				'retryable' => false,
				'category'  => 'invalid_response',
			);
		}

		$code         = $wp_error ? sanitize_key( (string) $wp_error->get_error_code() ) : '';
		$raw_code     = ( 0 === strpos( $code, 'translatesense_ai_' ) ) ? substr( $code, strlen( 'translatesense_ai_' ) ) : $code;
		$error_data   = $wp_error ? $wp_error->get_error_data() : null;
		$status       = ( is_array( $error_data ) && isset( $error_data['status'] ) ) ? (int) $error_data['status'] : 0;
		$original_msg = ( is_array( $error_data ) && ! empty( $error_data['original'] ) ) ? strtolower( (string) $error_data['original'] ) : '';
		$msg_lower    = strtolower( $e->getMessage() );

		$non_retryable_codes = array(
			'missing_api_key',
			'claude_missing_api_key',
			'claude_unavailable',
			'provider_not_connected',
			'provider_inactive',
			'invalid_provider',
			'unsupported_provider',
			'invalid_model',
			'empty_strings',
			'empty_prompt',
			'openai_json_parse_error',
			'gemini_json_parse_error',
			'deepseek_json_parse_error',
			'wp_ai_json_parse_error',
		);

		if ( in_array( $raw_code, $non_retryable_codes, true ) || in_array( $status, array( 400, 401, 403, 404, 422 ), true ) ) {
			return array(
				'retryable' => false,
				'category'  => '' !== $raw_code ? $raw_code : 'client_error_' . $status,
			);
		}

		// Handle provider quota/rate-limit errors with a fixed 60-second automatic retry cooldown.
		if ( self::is_rate_limit_error( $e, $wp_error ) ) {
			return array(
				'retryable' => true,
				'category'  => 'rate_limit',
			);
		}

		// Explicit provider-reported billing/quota exhaustion is non-retryable.
		$quota_haystack = '' !== $original_msg ? $original_msg : $msg_lower;
		if (
			false !== strpos( $quota_haystack, 'insufficient_quota' )
			|| false !== strpos( $quota_haystack, 'billing_not_active' )
			|| false !== strpos( $quota_haystack, 'exceeded your current quota' )
		) {
			return array(
				'retryable' => false,
				'category'  => 'quota_exceeded',
			);
		}

		if ( 429 === $status || false !== strpos( $msg_lower, 'rate limit' ) || false !== strpos( $msg_lower, 'too many requests' ) || false !== strpos( $msg_lower, 'resource exhausted' ) ) {
			return array(
				'retryable' => true,
				'category'  => 'rate_limit',
			);
		}

		$transient_codes = array(
			'http_request_failed',
			'openai_empty_content',
			'gemini_empty_content',
			'deepseek_empty_content',
			'wp_ai_empty_response',
		);

		if (
			in_array( $raw_code, $transient_codes, true )
			|| in_array( $status, array( 408, 409, 425, 500, 502, 503, 504, 520, 521, 522, 523, 524 ), true )
			|| false !== strpos( $msg_lower, 'timed out' )
			|| false !== strpos( $msg_lower, 'timeout' )
			|| false !== strpos( $msg_lower, 'curl error' )
		) {
			return array(
				'retryable' => true,
				'category'  => 'transient',
			);
		}

		return array(
			'retryable' => false,
			'category'  => '' !== $raw_code ? $raw_code : 'non_retryable',
		);
	}

	/**
	 * Compute bounded exponential backoff delay in seconds for a retryable failure.
	 *
	 * @param string        $category Failure category (`rate_limit` or `transient`).
	 * @param int           $attempt  Completed attempt number (1-based).
	 * @param WP_Error|null $wp_error Optional originating WP_Error.
	 * @return int Delay in seconds.
	 */
	private static function calculate_retry_backoff( string $category, int $attempt, ?WP_Error $wp_error = null ): int {
		if ( 'rate_limit' === $category ) {
			return 60;
		}

		$error_data = $wp_error ? $wp_error->get_error_data() : null;
		if ( is_array( $error_data ) && ! empty( $error_data['retry_after'] ) ) {
			return max( 5, min( 300, (int) $error_data['retry_after'] ) );
		}

		$attempt    = max( 1, $attempt );
		$base       = ( 'rate_limit' === $category ) ? 30 : 15;
		$max_delay  = ( 'rate_limit' === $category ) ? 300 : 180;
		$multiplier = (int) pow( 2, $attempt - 1 );

		return (int) min( $max_delay, $base * $multiplier );
	}

	/**
	 * Load persisted bulk worker diagnostics metrics without autoloading.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_diagnostics(): array {
		$defaults = array(
			'worker_requests_total'    => 0,
			'worker_requests_by_batch' => array(),
			'retry_job_ids_by_batch'   => array(),
			'lock_contentions'         => 0,
			'loopback_kicks'           => 0,
			'loopback_failures'        => 0,
			'rate_limit_responses'     => 0,
			'stale_jobs_recovered'     => 0,
			'jobs_completed'           => 0,
			'jobs_failed'              => 0,
			'jobs_retried'             => 0,
			'total_duration_ms'        => 0,
			'avg_duration_ms'          => 0,
			'max_duration_ms'          => 0,
			'last_dispatch'            => array(),
			'recent_events'            => array(),
		);

		$stored = get_option( self::DIAGNOSTICS_OPTION, array() );
		return is_array( $stored ) ? array_merge( $defaults, $stored ) : $defaults;
	}

	/**
	 * Record a unique retried job ID against its batch so retry totals are never double-counted.
	 *
	 * @param string $batch_id Batch ID.
	 * @param int    $job_id   Queue job ID.
	 * @return void
	 */
	private static function record_batch_retry_job( string $batch_id, int $job_id ): void {
		if ( '' === $batch_id || $job_id <= 0 ) {
			return;
		}

		$diag = self::get_diagnostics();
		if ( ! isset( $diag['retry_job_ids_by_batch'] ) || ! is_array( $diag['retry_job_ids_by_batch'] ) ) {
			$diag['retry_job_ids_by_batch'] = array();
		}
		if ( ! isset( $diag['retry_job_ids_by_batch'][ $batch_id ] ) || ! is_array( $diag['retry_job_ids_by_batch'][ $batch_id ] ) ) {
			$diag['retry_job_ids_by_batch'][ $batch_id ] = array();
		}

		if ( isset( $diag['retry_job_ids_by_batch'][ $batch_id ][ $job_id ] ) ) {
			return;
		}

		$diag['retry_job_ids_by_batch'][ $batch_id ][ $job_id ] = true;
		if ( count( $diag['retry_job_ids_by_batch'] ) > 20 ) {
			$diag['retry_job_ids_by_batch'] = array_slice( $diag['retry_job_ids_by_batch'], -20, null, true );
		}

		update_option( self::DIAGNOSTICS_OPTION, $diag, false );
	}

	/**
	 * Increment a scalar counter in bulk diagnostics.
	 *
	 * @param string $key Counter key.
	 * @return void
	 */
	private static function increment_diagnostic_counter( string $key ): void {
		$diag         = self::get_diagnostics();
		$diag[ $key ] = isset( $diag[ $key ] ) ? (int) $diag[ $key ] + 1 : 1;
		update_option( self::DIAGNOSTICS_OPTION, $diag, false );
	}

	/**
	 * Record dispatch scheduling and async kick outcome metrics.
	 *
	 * @param int    $action_id    Action Scheduler action ID (0 if already queued or unscheduled).
	 * @param int    $delay        Scheduled delay in seconds.
	 * @param string $kick_outcome Sanitized kick outcome code.
	 * @return void
	 */
	private static function record_dispatch_metric( int $action_id, int $delay, string $kick_outcome ): void {
		$diag = self::get_diagnostics();

		if ( false !== strpos( $kick_outcome, 'dispatched' ) ) {
			++$diag['loopback_kicks'];
		} elseif ( false !== strpos( $kick_outcome, 'loopback_error' ) ) {
			++$diag['loopback_failures'];
		}

		$diag['last_dispatch'] = array(
			'action_id'    => $action_id,
			'delay'        => $delay,
			'kick_outcome' => sanitize_text_field( $kick_outcome ),
			'timestamp'    => gmdate( 'Y-m-d H:i:s' ),
		);

		update_option( self::DIAGNOSTICS_OPTION, $diag, false );
	}

	/**
	 * Record a sanitized worker execution diagnostic record (no content, prompts, or secrets).
	 *
	 * @param array<string, mixed> $event Sanitized event fields.
	 * @return void
	 */
	private static function record_worker_diagnostic_event( array $event ): void {
		$diag     = self::get_diagnostics();
		$batch_id = sanitize_text_field( (string) ( $event['batch_id'] ?? '' ) );
		$duration = max( 0, (int) ( $event['duration_ms'] ?? 0 ) );

		++$diag['worker_requests_total'];
		if ( '' !== $batch_id ) {
			if ( ! is_array( $diag['worker_requests_by_batch'] ) ) {
				$diag['worker_requests_by_batch'] = array();
			}
			$diag['worker_requests_by_batch'][ $batch_id ] = isset( $diag['worker_requests_by_batch'][ $batch_id ] )
				? (int) $diag['worker_requests_by_batch'][ $batch_id ] + 1
				: 1;
			if ( count( $diag['worker_requests_by_batch'] ) > 20 ) {
				$diag['worker_requests_by_batch'] = array_slice( $diag['worker_requests_by_batch'], -20, null, true );
			}
		}

		$diag['total_duration_ms'] += $duration;
		if ( $duration > (int) $diag['max_duration_ms'] ) {
			$diag['max_duration_ms'] = $duration;
		}
		if ( $diag['worker_requests_total'] > 0 ) {
			$diag['avg_duration_ms'] = (int) round( $diag['total_duration_ms'] / $diag['worker_requests_total'] );
		}

		$record = array(
			'batch_id'           => $batch_id,
			'job_id'             => absint( $event['job_id'] ?? 0 ),
			'provider'           => sanitize_key( (string) ( $event['provider'] ?? '' ) ),
			'attempt'            => max( 1, (int) ( $event['attempt'] ?? 1 ) ),
			'status'             => sanitize_key( (string) ( $event['status'] ?? '' ) ),
			'error_category'     => sanitize_key( (string) ( $event['error_category'] ?? '' ) ),
			'started_at'         => sanitize_text_field( (string) ( $event['started_at'] ?? '' ) ),
			'ended_at'           => sanitize_text_field( (string) ( $event['ended_at'] ?? '' ) ),
			'duration_ms'        => $duration,
			'lock_acquired'      => ! empty( $event['lock_acquired'] ),
			'dispatch_action_id' => absint( $event['dispatch_action_id'] ?? 0 ),
			'kick_outcome'       => sanitize_text_field( (string) ( $event['kick_outcome'] ?? '' ) ),
		);

		$events   = is_array( $diag['recent_events'] ) ? $diag['recent_events'] : array();
		$events[] = $record;
		if ( count( $events ) > 25 ) {
			$events = array_slice( $events, -25 );
		}
		$diag['recent_events'] = $events;

		update_option( self::DIAGNOSTICS_OPTION, $diag, false );

		/**
		 * Fires after a bulk worker execution completes with sanitized diagnostic data.
		 *
		 * @param array<string, mixed> $record Sanitized worker diagnostic summary.
		 */
		do_action( 'translatesense_bulk_worker_diagnostic', $record );
	}

	/**
	 * Build a sanitized worker diagnostic event payload.
	 *
	 * @param string $batch_id       Batch UUID.
	 * @param int    $job_id         Queue job ID.
	 * @param string $provider       Provider slug.
	 * @param int    $attempt        Attempt number.
	 * @param string $status         Outcome status.
	 * @param string $error_category Sanitized error category.
	 * @param string $started_at_utc Worker start timestamp (UTC).
	 * @param float  $start_time     Worker start microtime.
	 * @return array<string, mixed>
	 */
	private static function build_worker_event(
		string $batch_id,
		int $job_id,
		string $provider,
		int $attempt,
		string $status,
		string $error_category,
		string $started_at_utc,
		float $start_time
	): array {
		return array(
			'batch_id'       => $batch_id,
			'job_id'         => $job_id,
			'provider'       => $provider,
			'attempt'        => $attempt,
			'status'         => $status,
			'error_category' => $error_category,
			'started_at'     => $started_at_utc,
			'ended_at'       => gmdate( 'Y-m-d H:i:s' ),
			'duration_ms'    => (int) round( ( microtime( true ) - $start_time ) * 1000 ),
		);
	}

	/**
	 * Finalize a claimed job as skipped if cancellation was requested.
	 *
	 * @param int $job_id Queue job ID.
	 * @return bool True if job was cancelled/skipped, false otherwise.
	 */
	private static function maybe_finalize_cancelled_job( int $job_id ): bool {
		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$status = $wpdb->get_var(
			$wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $job_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( 'cancelling' !== $status && 'skipped' !== $status ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'skipped', progress_status = %s, updated_at = %s WHERE id = %d AND status IN ('cancelling', 'running')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				__( 'Skipped by user', 'translatesense' ),
				gmdate( 'Y-m-d H:i:s' ),
				$job_id
			)
		);

		self::clear_job_retry_meta( $job_id );
		return true;
	}

	/**
	 * Process exactly one eligible backend job. The public worker owns the global lock
	 * and schedules the next dispatcher only after this job is finalized and lock released.
	 *
	 * @return array<string, mixed>|null Sanitized diagnostic summary for the claimed job, or null if none claimed.
	 *
	 * @throws \Exception When the post of a queued job no longer exists.
	 * @throws \UnexpectedValueException When the translation package or provider response is invalid.
	 * @throws \RuntimeException When the translation provider request fails.
	 */
	private static function process_next_backend_job(): ?array {
		global $wpdb;
		$table              = self::get_table_name();
		$excluded_providers = self::get_browser_provider_sql_list();

		// Clean up any stale cancelling jobs older than 10 minutes.
		$stale_cancelling_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( 10 * MINUTE_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'skipped', progress_status = 'Skipped by user', updated_at = %s WHERE status = 'cancelling' AND item_type = 'post' AND updated_at < %s AND provider NOT IN ({$excluded_providers})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s' ),
				$stale_cancelling_cutoff
			)
		);

		$delayed_ids = self::get_delayed_job_ids( time() );
		$not_in_sql  = '';
		if ( ! empty( $delayed_ids ) ) {
			$not_in_sql = ' AND id NOT IN (' . implode( ',', array_map( 'absint', $delayed_ids ) ) . ')';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$job = $wpdb->get_row(
			"SELECT * FROM {$table} WHERE status = 'pending' AND item_type = 'post' AND provider NOT IN ({$excluded_providers}){$not_in_sql} ORDER BY id ASC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! $job ) {
			return null;
		}

		$job_id                  = (int) $job['id'];
		$batch_id                = (string) ( $job['batch_id'] ?? '' );
		$post_id                 = (int) $job['post_id'];
		$stored_user_id          = isset( $job['created_by'] ) ? absint( $job['created_by'] ) : 0;
		$target_lang             = $job['target_language'];
		$provider                = $job['provider'];
		$existing_target_post_id = absint( $job['target_post_id'] );
		$is_retranslation        = $existing_target_post_id > 0 && $existing_target_post_id !== $post_id;
		$retry_meta              = self::get_job_retry_meta( $job_id );
		$attempt                 = (int) ( $retry_meta['attempts'] ?? 0 ) + 1;
		$is_retry_attempt        = ( (int) ( $retry_meta['attempts'] ?? 0 ) > 0 || (int) ( $retry_meta['rate_limit_failures'] ?? 0 ) > 0 );
		$retry_attempt_num       = max( (int) ( $retry_meta['attempts'] ?? 0 ), (int) ( $retry_meta['rate_limit_failures'] ?? 0 ) );

		// Double-check: if queue post is more than 1 day old, fail it immediately and do not translate.
		$created_ts = ! empty( $job['created_at'] ) ? strtotime( $job['created_at'] . ' UTC' ) : 0;
		if ( $created_ts > 0 && ( time() - $created_ts ) >= DAY_IN_SECONDS ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array(
					'status'          => 'failed',
					'progress_status' => 'Failed: Job expired (more than 1 day old)',
					'error_message'   => __( 'Translation job expired: queued for more than 1 day.', 'translatesense' ),
					'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => $job_id ),
				array( '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			self::clear_job_retry_meta( $job_id );
			return null;
		}

		$claim_status = $is_retry_attempt
			? sprintf(
				/* translators: %d: Retry attempt number. */
				__( 'Retry attempt #%d in progress...', 'translatesense' ),
				$retry_attempt_num
			)
			: ( $is_retranslation ? 'Preparing existing translation update...' : 'Extracting strings...' );

		// Atomically claim and mark as running.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'running', progress_status = %s, updated_at = %s WHERE id = %d AND status = 'pending'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$claim_status,
				gmdate( 'Y-m-d H:i:s' ),
				$job_id
			)
		);

		if ( 1 !== (int) $claimed ) {
			return null;
		}

		// Ensure Action Scheduler does not process another TranslateSense job in this same PHP request.
		self::$processed_in_current_request = true;

		$started_at_utc = gmdate( 'Y-m-d H:i:s' );
		$start_time     = microtime( true );
		$total_str      = 0;
		$total_chars    = 0;
		$last_wp_error  = null;
		$final_status   = 'failed';
		$error_category = '';

		try {
			$source_post = get_post( $post_id );
			if ( ! $source_post ) {
				throw new \Exception( sprintf( 'Post #%d does not exist.', $post_id ) );
			}

			$perm_context = self::validate_cron_job_permissions( $stored_user_id, $post_id, $target_lang, $existing_target_post_id );

			$source_lang = Polylang_Bridge::get_post_language( $post_id );
			$editor_type = Editor_Integration::get_post_editor_type( $post_id );
			// Capture source revision fingerprint before extraction/AI request to guard against stale commits.
			$initial_source_fp = class_exists( Re_Translate::class )
				? Re_Translate::manager()->capture_source_fingerprint( $post_id, $editor_type )
				: '';

			$package_options = array();
			if ( Polylang_Bridge::is_custom_fields_sync_enabled() ) {
				$package_options['exclude'] = array( 'custom_field' ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude
			}

			// 1. Extract packages array (contains hash, strings, widget info)
			$packages = Hashing_Db::get_post_package( $post_id, $source_lang, $editor_type, $package_options );

			if ( empty( $packages ) ) {
				$packages = Content_Parser::parse( '', $post_id, $source_lang, $editor_type );
			}

			// Synchronize dynamic custom-field packages and refresh package list.
			Custom_Field_Manager::ensure_package_prepared( $post_id, $source_lang, $editor_type );

			if ( 'product' === $source_post->post_type ) {
				Product_Attribute_Translator::ensure_product_package_prepared( $post_id, $source_lang, $editor_type );
			}

			$packages = Hashing_Db::get_post_package( $post_id, $source_lang, $editor_type, $package_options );

			if ( ! is_array( $packages ) ) {
				throw new \UnexpectedValueException( 'The translation package data is invalid.' );
			}

			$taxonomy_strings = Taxonomy_Parser::extract_strings(
				$post_id,
				$target_lang,
				$perm_context['user_id'],
				$perm_context['enforce_permissions']
			);
			if ( ! empty( $taxonomy_strings ) ) {
				$packages = array_merge( $packages, $taxonomy_strings );
			}

			// Runtime featured-image and WooCommerce gallery strings (extracted in memory only; never persisted as package rows).
			if ( Polylang_Bridge::is_media_translation_enabled() ) {
				$media_strings = Media_Parser::extract_featured_image_strings(
					$post_id,
					$target_lang,
					$perm_context['user_id'],
					$perm_context['enforce_permissions']
				);
				if ( ! empty( $media_strings ) ) {
					$packages = array_merge( $packages, $media_strings );
				}

				if ( 'product' === $source_post->post_type ) {
					$gallery_strings = Media_Parser::extract_product_gallery_strings(
						$post_id,
						$target_lang,
						$perm_context['user_id'],
						$perm_context['enforce_permissions']
					);
					if ( ! empty( $gallery_strings ) ) {
						$packages = array_merge( $packages, $gallery_strings );
					}
				}
			}

			$packages = array_values( $packages );
			foreach ( $packages as $package ) {
				if ( ! is_array( $package ) ) {
					throw new \UnexpectedValueException( 'A translation package has an invalid format.' );
				}
			}

			// Extract pure strings indexed by array index.
			$slug_translation = Utils::get_slug_translation();
			$strings_to_send  = array();
			$total_chars      = 0;

			foreach ( $packages as $idx => $pkg ) {
				$pkg_name      = sanitize_key( is_array( $pkg ) ? ( $pkg['name'] ?? ( $pkg['widget_name'] ?? '' ) ) : '' );
				$is_slug_field = 'post_name' === $pkg_name
					|| ( isset( $pkg['term_field'] ) && 'slug' === $pkg['term_field'] )
					|| ( isset( $pkg['media_field'] ) && 'post_name' === $pkg['media_field'] );

				if ( ( $is_retranslation || 'slug_translate' !== $slug_translation ) && $is_slug_field ) {
					continue;
				}
				if ( isset( $pkg['value'] ) && ! empty( $pkg['value'] ) ) {
					$str                     = (string) $pkg['value'];
					$strings_to_send[ $idx ] = $str;
					$total_chars            += Utils::strlen_utf8( $str );
				}
			}

			$total_str = count( $strings_to_send );

			// Check if cancellation was requested before calling AI.
			if ( self::maybe_finalize_cancelled_job( $job_id ) ) {
				return self::build_worker_event( $batch_id, $job_id, $provider, $attempt, 'skipped', '', $started_at_utc, $start_time );
			}

			// Save AI request data with clean source strings array.
			self::update_job(
				$job_id,
				array(
					'total_strings'   => $total_str,
					'progress_status' => $is_retry_attempt
						? sprintf(
							/* translators: 1: retry attempt number, 2: number of strings found */
							__( 'Retry attempt #%1$d in progress (%2$d strings)...', 'translatesense' ),
							$retry_attempt_num,
							$total_str
						)
						: ( $is_retranslation
							? sprintf(
								/* translators: %d: Number of strings. */
								__( 'Updating existing translation (%d strings)...', 'translatesense' ),
								$total_str
							)
							: sprintf(
								/* translators: %d: Number of strings found. */
								__( 'Translating strings (%d found)...', 'translatesense' ),
								$total_str
							) ),
					'sent_data'       => wp_json_encode( $strings_to_send, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
				)
			);

			// 2. Send indexed string array to AI
			$batch_options = array(
				'provider'         => $provider,
				'on_chunk_success' => static function () use ( $job_id ): void {
					self::reset_rate_limit_counter( $job_id );
				},
			);

			$ai_response = Translate::translate_batch(
				$strings_to_send,
				$source_lang,
				$target_lang,
				$batch_options
			);

			if ( is_wp_error( $ai_response ) ) {
				$last_wp_error = $ai_response;
				throw new \RuntimeException( 'Failed to translate strings: ' . $ai_response->get_error_message() );
			}
			if ( ! is_array( $ai_response ) ) {
				throw new \UnexpectedValueException( 'The translation provider returned an invalid response.' );
			}

			// Check if cancellation was requested while AI was processing.
			if ( self::maybe_finalize_cancelled_job( $job_id ) ) {
				return self::build_worker_event( $batch_id, $job_id, $provider, $attempt, 'skipped', '', $started_at_utc, $start_time );
			}

			$translated_content     = array();
			$in_memory_translations = array();

			// 3. Match AI response by index in packages array and set translated value to hash
			foreach ( $strings_to_send as $idx => $orig_str ) {
				if ( ! isset( $ai_response[ $idx ] ) || ! is_array( $ai_response[ $idx ] ) || ! array_key_exists( 'translated', $ai_response[ $idx ] ) || ! is_scalar( $ai_response[ $idx ]['translated'] ) ) {
					throw new \UnexpectedValueException( sprintf( 'The translation provider did not return a valid translation for string index %s.', (string) $idx ) );
				}

				$translated_str = (string) $ai_response[ $idx ]['translated'];

				// Save translated content in smart indexed format.
				$translated_content[ $idx ] = $translated_str;

				// Match index with packages array to resolve hash.
				if ( isset( $packages[ $idx ] ) ) {
					$pkg  = $packages[ $idx ];
					$hash = is_array( $pkg ) ? ( $pkg['hash'] ?? ( $pkg['package_hash'] ?? '' ) ) : '';

					if ( empty( $hash ) && '' !== $orig_str ) {
						$w_id = is_array( $pkg ) ? ( $pkg['widget_name'] ?? ( $pkg['widget_id'] ?? 'generic' ) ) : 'generic';
						$hash = Hashing_Db::generate_hash( (string) $w_id, (string) $orig_str );
					}

					if ( ! empty( $hash ) ) {
						$in_memory_translations[ $hash ] = $translated_str;
					}
				}

				if ( ! empty( $orig_str ) ) {
					$in_memory_translations[ $orig_str ] = $translated_str;
					if ( Translate::should_cache_provider( $provider ) && $orig_str !== $translated_str ) {
						$string_hash = md5( (string) $orig_str );
						Hashing_Db::save_translation_result( $string_hash, $target_lang, $translated_str );
					}
				}
			}

			// Update receive_data in queue table immediately upon receiving AI response.
			self::update_job(
				$job_id,
				array(
					'receive_data' => wp_json_encode( $translated_content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
				)
			);

			// Final pre-save check: ensure cancellation was not requested immediately before DB write.
			if ( self::maybe_finalize_cancelled_job( $job_id ) ) {
				return self::build_worker_event( $batch_id, $job_id, $provider, $attempt, 'skipped', '', $started_at_utc, $start_time );
			}

			// Revalidate initiating user capabilities right before applying translations.
			$perm_context = self::validate_cron_job_permissions( $stored_user_id, $post_id, $target_lang, $existing_target_post_id );

			// Heartbeat before applying post translation to keep the running lease fresh.
			self::update_job(
				$job_id,
				array(
					'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);

			// 4. Execute post translation.
			$result = self::execute_post_translation_sync(
				$post_id,
				$target_lang,
				$provider,
				$in_memory_translations,
				array(
					'user_id'                     => $perm_context['user_id'],
					'enforce_permissions'         => $perm_context['enforce_permissions'],
					'skip_unauthorized'           => false,
					'expected_source_fingerprint' => $initial_source_fp,
				)
			);

			if ( is_wp_error( $result ) ) {
				$last_wp_error = $result;
				throw new \RuntimeException( $result->get_error_message() );
			}
			if ( ! is_array( $result ) || empty( $result['target_post_id'] ) ) {
				throw new \UnexpectedValueException( 'The translated post could not be created or updated.' );
			}

			$target_post_id  = isset( $result['target_post_id'] ) ? absint( $result['target_post_id'] ) : 0;
			$sync_warnings   = ! empty( $result['sync_warnings'] ) ? (array) $result['sync_warnings'] : array();
			$completed_label = $is_retranslation
				? __( 'Existing translation updated successfully', 'translatesense' )
				: __( 'Completed successfully', 'translatesense' );

			if ( ! empty( $sync_warnings ) ) {
				$completed_label = __( 'Translation completed with synchronization warnings. Review the target post.', 'translatesense' );
			}

			// If target post contains Gutenberg blocks, mark for block processor check.
			if ( $target_post_id > 0 ) {
				$target_post = get_post( $target_post_id );
				if ( $target_post && function_exists( 'has_blocks' ) && has_blocks( $target_post->post_content ) ) {
					Block_Processor::mark_process_pending( $target_post_id );
				}
			}

			// 5. Mark as completed and save translated strings array (only if job was still running)
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$completed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = 'completed', progress_status = %s, completed_strings = %d, target_post_id = %d, receive_data = %s, error_message = NULL, updated_at = %s WHERE id = %d AND status = 'running'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$completed_label,
					$total_str,
					$target_post_id,
					wp_json_encode( $translated_content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					gmdate( 'Y-m-d H:i:s' ),
					$job_id
				)
			);

			if ( 1 !== (int) $completed ) {
				throw new \RuntimeException( 'The job status changed before completion could be saved.' );
			}

			$elapsed_ms = (int) round( ( microtime( true ) - $start_time ) * 1000 );
			Statics::update_translation_statistics(
				array(
					'status'           => 'success',
					'total_characters' => $total_chars,
					'total_strings'    => $total_str,
					'provider'         => $provider,
					'time_take'        => $elapsed_ms,
					'request_id'       => 'bulk_cron_job_' . $job_id,
				)
			);

			self::clear_job_retry_meta( $job_id );
			self::increment_diagnostic_counter( 'jobs_completed' );
			$final_status = 'completed';
		} catch ( \Throwable $e ) {
			if ( self::maybe_finalize_cancelled_job( $job_id ) ) {
				$final_status = 'skipped';
			} else {
				$classification = self::classify_job_failure( $e, $last_wp_error );
				$error_category = $classification['category'];
				$is_rate_limit  = ( 'rate_limit' === $error_category );
				$max_attempts   = self::get_max_retry_attempts();

				if ( $is_rate_limit ) {
					self::increment_diagnostic_counter( 'rate_limit_responses' );
				}

				$current_retry_meta   = self::get_job_retry_meta( $job_id );
				$consecutive_rl       = $is_rate_limit ? ( (int) ( $current_retry_meta['rate_limit_failures'] ?? 0 ) + 1 ) : null;
				$effective_attempt    = $is_rate_limit ? $consecutive_rl : $attempt;
				$should_schedule_next = $classification['retryable'] && ( $is_rate_limit ? ( $consecutive_rl <= $max_attempts ) : ( $attempt < $max_attempts ) );

				if ( $should_schedule_next ) {
					$backoff = self::calculate_retry_backoff( $error_category, $effective_attempt, $last_wp_error );
					self::set_job_retry_meta(
						$job_id,
						$is_rate_limit ? max( 0, $attempt - 1 ) : $attempt,
						time() + $backoff,
						$error_category,
						$consecutive_rl
					);
					self::record_batch_retry_job( $batch_id, $job_id );

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$table,
						array(
							'status'          => 'pending',
							'progress_status' => $is_rate_limit
								? sprintf(
									/* translators: 1: consecutive retry count, 2: max retry attempts, 3: delay in seconds */
									__( 'Request failed. Retrying (#%1$d/%2$d) after %3$ds...', 'translatesense' ),
									$consecutive_rl,
									$max_attempts,
									$backoff
								)
								: sprintf(
									/* translators: 1: next attempt number, 2: max attempts, 3: delay in seconds */
									__( 'Request failed. Retrying (%1$d/%2$d) after %3$ds...', 'translatesense' ),
									$attempt + 1,
									$max_attempts,
									$backoff
								),
							'error_message'   => $e->getMessage(),
							'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
						),
						array(
							'id'     => $job_id,
							'status' => 'running',
						),
						array( '%s', '%s', '%s', '%s' ),
						array( '%d', '%s' )
					);

					self::increment_diagnostic_counter( 'jobs_retried' );
					$final_status = 'retry_scheduled';
				} else {
					self::clear_job_retry_meta( $job_id );
					self::update_job(
						$job_id,
						array(
							'status'          => 'failed',
							'progress_status' => 'Failed: ' . substr( $e->getMessage(), 0, 80 ),
							'error_message'   => $e->getMessage(),
							'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
						)
					);

					$elapsed_ms = isset( $start_time ) ? (int) round( ( microtime( true ) - $start_time ) * 1000 ) : 0;
					Statics::update_translation_statistics(
						array(
							'status'           => 'failed',
							'total_characters' => 0,
							'total_strings'    => 0,
							'provider'         => $provider,
							'time_take'        => $elapsed_ms,
							'request_id'       => 'bulk_cron_job_' . $job_id,
						)
					);

					self::increment_diagnostic_counter( 'jobs_failed' );
					$final_status = 'failed';
				}
			}
		}

		return self::build_worker_event( $batch_id, $job_id, $provider, $attempt, $final_status, $error_category, $started_at_utc, $start_time );
	}

	/**
	 * Validate the stored initiating user's current capabilities for a cron job.
	 *
	 * Requires a valid initiating user (`created_by > 0`) who still exists and
	 * currently holds post and taxonomy capabilities via `user_can()`.
	 *
	 * @param int    $user_id                 Stored initiating user ID.
	 * @param int    $post_id                 Source post ID.
	 * @param string $target_lang             Target language slug.
	 * @param int    $existing_target_post_id Existing target post ID if known.
	 * @return array{ user_id: int, enforce_permissions: bool }
	 * @throws \RuntimeException When the initiating user is missing, no longer exists, or lacks required capabilities.
	 */
	private static function validate_cron_job_permissions(
		int $user_id,
		int $post_id,
		string $target_lang,
		int $existing_target_post_id = 0
	): array {
		if ( $user_id <= 0 ) {
			throw new \RuntimeException( esc_html__( 'The translation job has no valid initiating user.', 'translatesense' ) );
		}

		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			throw new \RuntimeException( esc_html__( 'The initiating user no longer exists.', 'translatesense' ) );
		}

		$source_post = get_post( $post_id );
		if ( ! $source_post || ! user_can( $user, 'edit_post', $post_id ) ) {
			throw new \RuntimeException( esc_html__( 'The initiating user no longer has permission to edit the source post.', 'translatesense' ) );
		}

		$target_post_id = $existing_target_post_id > 0
			? $existing_target_post_id
			: self::get_existing_translation_post_id( $post_id, $target_lang );

		if ( $target_post_id > 0 && $target_post_id !== $post_id ) {
			if ( ! get_post( $target_post_id ) || ! user_can( $user, 'edit_post', $target_post_id ) ) {
				throw new \RuntimeException( esc_html__( 'The initiating user no longer has permission to update the target translation post.', 'translatesense' ) );
			}
		} else {
			$post_type_obj     = get_post_type_object( $source_post->post_type );
			$create_capability = ( $post_type_obj && ! empty( $post_type_obj->cap->create_posts ) )
				? $post_type_obj->cap->create_posts
				: 'edit_posts';

			if ( ! user_can( $user, $create_capability ) ) {
				throw new \RuntimeException( esc_html__( 'The initiating user no longer has permission to create target translation posts.', 'translatesense' ) );
			}
		}

		$taxonomy_auth = Taxonomy_Translator::check_post_permissions( $post_id, $target_lang, $user_id );
		if ( is_wp_error( $taxonomy_auth ) ) {
			throw new \RuntimeException( esc_html( $taxonomy_auth->get_error_message() ) );
		}

		return array(
			'user_id'             => $user_id,
			'enforce_permissions' => true,
		);
	}
}
