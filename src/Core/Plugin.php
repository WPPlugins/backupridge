<?php
/**
 * Main plugin class
 *
 * @package BackupRidge
 */

// phpcs:disable WordPress.Files.FileName -- PSR-4 class naming convention
// phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- PSR-4 class naming convention
namespace BackupRidge\Core;

use BackupRidge\Core\BackupEngine;
use BackupRidge\Core\TaskManager;
use BackupRidge\Core\Scheduler;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\ErrorHandler;
use BackupRidge\Utils\MemoryManager;
use BackupRidge\Utils\SystemClock;
use BackupRidge\Utils\TimeoutManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Progress\LogManager;
use BackupRidge\Admin\SettingsManager;
use BackupRidge\Database\DatabaseBackup;
use BackupRidge\Database\MysqldumpHandler;
use BackupRidge\Database\PhpExportHandler;
use BackupRidge\Files\FileBackup;
use BackupRidge\Files\FileScanner;
use BackupRidge\Files\ExclusionManager;
use BackupRidge\Archive\ArchiveManager;
use BackupRidge\Storage\StorageManager;
use BackupRidge\Storage\ChunkedUploader;
use BackupRidge\Utils\Security;
use BackupRidge\Restore\ChunkedUploadHandler;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Request action checked for known value before use.

/**
 * Main plugin class
 */
class Plugin {
	/**
	 * Singleton instance
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Scheduler instance
	 *
	 * @var Scheduler|null
	 */
	private static $scheduler = null;

	/**
	 * Job queue manager instance
	 *
	 * @var JobQueueManager|null
	 */
	private static $job_queue_manager = null;

	/**
	 * Get singleton instance
	 *
	 * @return Plugin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * One-time migration: clear legacy backupridge_* cron hooks so backupridge_* hooks take over.
	 *
	 * Runs once per install after upgrade. Does not re-register; Scheduler::register_hooks() does that.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function maybe_migrate_cron_hooks(): void {
		if ( \get_option( 'backupridge_cron_hooks_migrated', false ) ) {
			return;
		}
		$legacy_hooks = [
			'backupridge_main_backup',
			'backupridge_cleanup',
			'backupridge_health_check',
			'backupridge_cleanup_upload_parts',
			'backupridge_backup_watchdog',
			'backupridge_backup_resume',
			'backupridge_backup_monitor',
		];
		foreach ( $legacy_hooks as $hook ) {
			\wp_clear_scheduled_hook( $hook );
		}
		\update_option( 'backupridge_cron_hooks_migrated', true, false );
	}

	/**
	 * Option key storing the last-seen plugin version (for upgrade detection).
	 *
	 * @var string
	 */
	private const VERSION_OPTION_KEY = 'backupridge_plugin_version';

	/**
	 * Transient key set during install/upgrade cooldown.
	 *
	 * @var string
	 */
	public const COOLDOWN_TRANSIENT = 'backupridge_install_upgrade_cooldown';

	/**
	 * Cooldown duration in seconds after install or upgrade (5 minutes).
	 *
	 * @var int
	 */
	private const COOLDOWN_SECONDS = 300;

	/**
	 * Option key used to track one-time storage migration status.
	 *
	 * @var string
	 */
	private const STORAGE_MIGRATION_OPTION_KEY = 'backupridge_storage_migration_v1';

	/**
	 * Transient key used to show one-time migration notice.
	 *
	 * @var string
	 */
	private const STORAGE_MIGRATION_NOTICE_KEY = 'backupridge_storage_migration_notice';

	/**
	 * Transient key used to show deferred migration progress notice.
	 *
	 * @var string
	 */
	private const STORAGE_MIGRATION_PROGRESS_NOTICE_KEY = 'backupridge_storage_migration_progress_notice';

	/**
	 * Cron hook used for deferred legacy storage migration.
	 *
	 * @var string
	 */
	private const STORAGE_MIGRATION_CRON_HOOK = 'backupridge_migrate_legacy_dir';

	/**
	 * Detect plugin upgrade (version change) and set a cooldown transient.
	 *
	 * Prevents automatic backups from starting immediately after an upgrade,
	 * which can stall slow websites.
	 *
	 * @since 1.19.0
	 *
	 * @return void
	 */
	private static function maybe_set_upgrade_cooldown(): void {
		if ( ! \defined( 'BACKUPRIDGE_VERSION' ) ) {
			return;
		}
		$stored = \get_option( self::VERSION_OPTION_KEY, '' );
		if ( (string) BACKUPRIDGE_VERSION === (string) $stored ) {
			return;
		}
		// Version changed (or first install before activation hook ran).
		\set_transient( self::COOLDOWN_TRANSIENT, \time(), self::COOLDOWN_SECONDS );
		\update_option( self::VERSION_OPTION_KEY, (string) BACKUPRIDGE_VERSION, false );
	}

	/**
	 * Check whether the install/upgrade cooldown is active.
	 *
	 * @since 1.19.0
	 *
	 * @return bool True if cooldown is active (backups should not auto-start).
	 */
	public static function is_install_upgrade_cooldown_active(): bool {
		return false !== \get_transient( self::COOLDOWN_TRANSIENT );
	}

	/**
	 * Initialize plugin
	 *
	 * @return void
	 */
	public function init(): void {
		// Record the host's max_execution_time before any plugin code calls
		// set_time_limit() in this request (#611). The AJAX "run now" path calls
		// set_time_limit( 0 ) and then runs the engine in-process, so a value read
		// later in a backup is the plugin's own setting, not the host's.
		\BackupRidge\Utils\TimeoutManager::snapshot_host_execution_limits();

		self::maybe_migrate_cron_hooks();
		self::maybe_set_upgrade_cooldown();
		\BackupRidge\Core\BuildTierChangeRecheck::maybe_schedule();
		// Backfill for installs that predate the activation-timestamp tracking added in
		// #311 (register_activation_hook() in backupridge.php only runs on activation,
		// never on a version upgrade of an already-active install). add_option() is a
		// no-op once the value exists, so this only ever sets it once, using "first
		// request on a version that tracks it" as the approximation for pre-existing
		// installs.
		\add_option( 'backupridge_activated_at', \time(), '', false );

		\BackupRidge\Core\BackupStatsTracker::register();
		\BackupRidge\Core\RestoreSuccessTracker::register();
		\BackupRidge\Core\FailureNotifier::register();

		// Load translations on init priority 0 (WP 6.7+) so no __() calls run too early.
		\add_action( 'init', [ $this, 'load_textdomain' ], 0 );

		// Defer BackupRidge's own auto-update (and warn on manual update) while a backup
		// job is active (#523). Registered unconditionally: the auto_update_plugin filter
		// fires from WP-Cron, not just wp-admin.
		\BackupRidge\Core\UpdateGuard::register_hooks();

		// Pre-update snapshot coverage for background auto-updates (#782, part of epic
		// #778): defer one cron pass, snapshot, then let the update through. Registered
		// unconditionally for the same reason as UpdateGuard above; reads
		// self::get_job_queue_manager() lazily inside its filter callbacks, not here, so
		// it does not depend on create_scheduler() (below) having already run.
		\BackupRidge\Core\PreUpdateAutoUpdateGuard::register_hooks();

		// Self-healing after a broken interactive update (#1010, part of epic #1009):
		// loopback-check the front end once WordPress's own upgrader finishes and, if the
		// site did not come back healthy, roll the just-updated files back to the pre-update
		// snapshot automatically. Registered unconditionally for the same reason as the
		// guards above: `upgrader_process_complete` can fire from an admin-ajax request
		// this early in init(), and the handler itself reads settings/wp_doing_cron() lazily.
		\BackupRidge\Core\PostUpdateHealthChecker::register_hooks();

		// Flags a pre-update snapshot an update outran (#1369): unlike the health checker
		// above, this always runs -- it does not gate on the self-healing settings, since
		// the Restore Points "may include post-update files" warning must stay accurate
		// regardless of whether self-healing is enabled.
		\BackupRidge\Core\PreUpdateSnapshotStampingGuard::register_hooks();

		// Crash sentinel (#1011, part of epic #1009): attribute a fatal error on a later
		// request to a recent background auto-update and auto-quarantine the broken
		// plugin. Registered unconditionally for the same reason as the guards above --
		// arms a shutdown handler only when its own correlation-window option says to.
		\BackupRidge\Core\CrashSentinel::register_hooks();

		// Captures the most recent retention-pass error for the admin notice (#424).
		// Registered unconditionally for the same reason as the guards above: retention runs
		// from WP-Cron, not just wp-admin requests.
		\BackupRidge\Storage\RetentionErrorNotifier::register_hooks();

		// Captures the most recent capped-but-converging retention pass for its own actionable
		// admin notice (#1060), separate from the generic failure notice above.
		\BackupRidge\Storage\RetentionCappedNotifier::register_hooks();

		// Pro (#995), so if a downgrade already happened -- via #1415's original bug, a
		// manual ZIP replace, or anything else -- this is what tells the site owner.
		// Called directly (not hooked) so it also runs on the front-end/WP-Cron
		// requests this init() already fires from, not just wp-admin loads; is_applicable()
		\BackupRidge\Core\FreeBuildLicenseNotifier::maybe_notify();

		if ( is_admin() ) {
			$admin_page = new \BackupRidge\Admin\AdminPage();
			$admin_page->register_menu();

			$migration_admin_page = new \BackupRidge\Admin\MigrationAdminPage();
			$migration_admin_page->register_hooks();

			// Recovery notice for an interactive pre-update snapshot whose update never ran
			// because the requesting browser tab went away (#1407).
			\BackupRidge\Core\PreUpdateStalledUpdates::register_hooks();

			\add_action( 'admin_init', [ $this, 'maybe_migrate_legacy_storage_to_uploads' ] );
			\add_action( 'admin_notices', [ $this, 'maybe_render_storage_migration_notice' ] );
			\add_action( 'admin_notices', [ $this, 'maybe_render_cron_trigger_auth_notice' ] );
		}

		// Ensure backupridge directories exist (needed for LockManager, LogManager, ArchiveManager).
		$backupridge_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
		if ( '' === $backupridge_dir && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
			$basedir         = \backupridge_get_uploads_basedir();
			$backupridge_dir = '' !== $basedir ? $basedir . '/backupridge' : '';
		}
		if ( function_exists( 'wp_mkdir_p' ) ) {
			\wp_mkdir_p( $backupridge_dir . '/logs' );
			\wp_mkdir_p( $backupridge_dir . '/locks' );
			\wp_mkdir_p( $backupridge_dir . '/tmp' );
		}

		// Harden data directories against direct web access (C-1). Version-gated so it
		// self-heals on plugin upgrade without re-stat'ing protection files every request.
		if ( \function_exists( 'backupridge_harden_data_dirs' ) ) {
			$hardened_version = defined( 'BACKUPRIDGE_VERSION' ) ? BACKUPRIDGE_VERSION : '0';
			if ( (string) \get_option( 'backupridge_data_dirs_hardened', '' ) !== $hardened_version ) {
				\backupridge_harden_data_dirs();
				\update_option( 'backupridge_data_dirs_hardened', $hardened_version, false );
			}
		}

		// Initialize Scheduler for cron hook registration (needed for WP-Cron).
		$scheduler = $this->create_scheduler( $backupridge_dir );
		if ( $scheduler ) {
			$scheduler->register_hooks();
			self::$scheduler = $scheduler;
			if ( null !== self::$job_queue_manager ) {
				self::$job_queue_manager->register_hooks();
			}
		}

		// Scheduled storage connection check (runs from health_check).
		\add_action( 'backupridge_storage_connection_check', [ $this, 'run_storage_connection_check' ] );
		\add_action( self::STORAGE_MIGRATION_CRON_HOOK, [ $this, 'run_deferred_storage_migration' ] );

		// Daily cleanup of orphaned chunked upload .part files (older than 24 hours).
		\add_action( 'backupridge_cleanup_upload_parts', [ $this, 'run_cleanup_upload_parts' ] );
		if ( ! \wp_next_scheduled( 'backupridge_cleanup_upload_parts' ) ) {
			\wp_schedule_event( \time(), 'daily', 'backupridge_cleanup_upload_parts' );
		}

		// Abort any live multipart upload before a job's upload_state option is deleted (#428).
		\add_action( 'backupridge_job_upload_state_deleting', [ $this, 'run_abort_job_upload_state' ] );

		// Reap upload_state options left behind by abandoned/orphaned jobs (backupridge_cleanup
		// already fires daily via Scheduler::health_check()) (#428).
		\add_action( 'backupridge_cleanup', [ $this, 'run_reap_abandoned_uploads' ] );

		// Cron fallback for remote retention enforcement (#409 item 2). The primary trigger is
		// BackupEngine::execute() calling StorageManager::enforce_retention_for_job() once a job
		// completes; this daily catch-all covers a run that never reached that point cleanly
		// (crashed, killed mid-job, etc.) so a configured destination is never left unpruned
		// indefinitely.
		//
		// Explicit priority 5 (before Scheduler::cleanup_old_backups()/purge_old_failed_jobs(),
		// registered above at the default priority 10): trusted stems for the remote sweep come
		// from currently-existing complete job records (#423). Scheduler already deletes a
		// pruned job's own remote archives inline before removing its record (#409 item 4), but
		// only for jobs whose `remote_destinations` metadata is populated; a job that predates
		// that field (or whose inline deletion failed non-fatally) still has a live remote
		// archive after its local record is gone. Once that record is gone, its stem can never
		// be trusted again, and any surviving remote archive for it becomes a permanent orphan
		// that no future retention pass will ever delete. Running this sweep first, while every
		// completed job record is still present, is the only way to catch that case. Priority is
		// explicit rather than left to same-priority registration-order ties, per #423.
		\add_action( 'backupridge_cleanup', [ $this, 'run_enforce_remote_retention' ], 5 );

		// Sweep terminal-state migration jobs (restored/restore_failed) whose staged
		// archives or wp_options row have outlived the retention window (#934).
		\add_action( 'backupridge_cleanup', [ $this, 'run_purge_stale_migration_jobs' ] );

		// Watchdog re-entry for a post-completion retention pass killed mid-flight (#1146): the
		// pass persists its own remaining-destinations checkpoint and re-arms this event before
		// each destination, so a kill-prone host still drains the pass across re-entries instead
		// of silently losing whatever wasn't reached yet.
		\add_action( \BackupRidge\Storage\RetentionPassRunner::RESUME_HOOK, [ $this, 'run_retention_pass_resume' ] );

		// Watchdog re-entry for the whole post-completion tail (cleanup_old_backups(),
		// maybe_cleanup_pre_update_snapshots(), and the retention pass) killed mid-flight
		// (#1241): covers the window before RetentionPassRunner::start() is even reached,
		// which the watchdog above cannot -- it only exists once that call has run.
		\add_action( PostCompletionTailRunner::RESUME_HOOK, [ $this, 'run_post_completion_tail_resume' ] );

		\add_action(
			'backupridge_continue_database_restore',
			static function ( string $job_id, string $token ) use ( $backupridge_dir ): void {
				$engine = \BackupRidge\Restore\RestoreOrchestrator::build_restore_engine(
					new TaskManager(),
					new \BackupRidge\Utils\LockManager( $backupridge_dir . '/locks' ),
					new \BackupRidge\Progress\LogManager( $backupridge_dir . '/logs' ),
					new \BackupRidge\Admin\SettingsManager()
				);
				$engine->continue_database_restore( $job_id, $token );
			},
			10,
			2
		);

		if ( wp_doing_ajax() ) {
			// Initialize global dependencies for AjaxHandler.
			$task_manager     = new \BackupRidge\Core\TaskManager();
			$log_manager      = new \BackupRidge\Progress\LogManager( $backupridge_dir . '/logs' );
			$lock_manager     = new \BackupRidge\Utils\LockManager( $backupridge_dir . '/locks' );
			$settings_manager = new \BackupRidge\Admin\SettingsManager();

			$ajax_handler = new \BackupRidge\Admin\AjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			);
			$ajax_handler->register_hooks();

			( new \BackupRidge\Admin\LogAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();

			( new \BackupRidge\Admin\SettingsAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();

			( new \BackupRidge\Admin\StorageAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();

			( new \BackupRidge\Admin\RestoreAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();

			( new \BackupRidge\Admin\BackupAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();

			( new \BackupRidge\Admin\BackupListAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();

			( new \BackupRidge\Admin\CronAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();

			( new \BackupRidge\Admin\SupportAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();

			( new \BackupRidge\Admin\PreUpdateSnapshotAjaxHandler(
				$task_manager,
				$log_manager,
				$lock_manager,
				$settings_manager,
				self::get_job_queue_manager()
			) )->register_hooks();


			$migration_ajax = new \BackupRidge\Admin\MigrationAjaxHandler();
			$migration_ajax->register_hooks();
		}

		// Advanced (multi-endpoint) webhook dispatcher takes over the backupridge_send_webhook
		// behavior when the `reporting` feature is not enabled (#911). Exactly one handler is ever
			\BackupRidge\Reporting\SimpleWebhookNotifier::register();

		// Founding-offer remote flag checker (#364): background-refreshed, short-TTL cache
		// feeding backupridge_founding_offer_active() so CTA routing can flip across the
		// both ship this — the /get-pro CTA it feeds appears in both builds.
		\BackupRidge\Core\FoundingOfferFlagChecker::register();

		// Backup health advisor (#522): admin notice + email for the ETA/degradation warning.
		\BackupRidge\Progress\HealthAdvisoryNotifier::register();

		// Settings-drift advisor (#639): same pipeline, triggered when a job's own
		// effective_limits show the safety cap genuinely narrowed it below the saved
		// setting -- the "degradation" tier's job-specific disclosure (#1028).
		\BackupRidge\Progress\SettingsDriftAdvisor::register();

		// Performance suggestions (#1028): the "suggestion" tier -- optimization advice
		// that used to ride the health-advisory pipeline above, now delivered through
		// its own never-emailed, batched surface instead.
		\BackupRidge\Progress\PerformanceSuggestions::register();

		\BackupRidge\Migration\MigrationRestoreRunner::register();



		// Trigger past-due resumptions on any request that loads the plugin (not just dashboard).
		add_action( 'init', [ $this, 'maybe_trigger_past_due_resumptions' ], 1 );

		// Cleanup expired direct-download directories (cron hook + admin_init safety net).
		add_action( 'backupridge_cleanup_direct_downloads', [ $this, 'cleanup_direct_downloads' ] );
		if ( is_admin() ) {
			add_action( 'admin_init', [ $this, 'cleanup_direct_downloads' ] );
		}

		// WP-routed download handler (admin-post.php) for proxy-mode backups.
		\BackupRidge\Admin\DownloadRequestHandler::register();

		// REST endpoint for system cron so resumption can run when DISABLE_WP_CRON or no traffic.
		add_action( 'rest_api_init', [ $this, 'register_cron_trigger_route' ] );

		add_action( 'rest_api_init', [ $this, 'register_migration_routes' ] );

		// WP-CLI commands (backupridge run, schedules list, run-due) when system_cron feature enabled.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action( 'cli_init', [ \BackupRidge\Core\WpCliBackupCommand::class, 'register' ] );
			// Remote orphan scan/delete (#463) -- scriptable equivalent of the Dashboard's
			// "Remote orphans" screen, for agencies driving many sites without an admin UI.
			add_action( 'cli_init', [ \BackupRidge\Core\WpCliRemoteOrphanCommand::class, 'register' ] );
			// Benchmark harness for the extreme-site fixture (plugin#524 / docker-dev#80,
			// epic #516). Testing/tooling only; harmless to ship (WP-CLI-only, no admin UI).
			add_action( 'cli_init', [ \BackupRidge\Core\WpCliBenchmarkCommand::class, 'register' ] );
		}
	}

	/**
	 * Text domain hook (priority 0 on init).
	 *
	 * WordPress 4.6+ loads translations for plugins hosted in the Plugin Directory automatically.
	 * Manual load_plugin_textdomain() is unnecessary there and is flagged by Plugin Check; this
	 * method remains so early init order is preserved and custom/mu-plugin installs can still rely
	 * on the hook if needed for future extensions.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		// Intentionally empty: translations load via WordPress core for wordpress.org distribution.
	}

	/**
	 * Trigger past-due resumptions once per request when safe (no recursion, throttled per job).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function maybe_trigger_past_due_resumptions(): void {
		if ( \wp_doing_cron() ) {
			return;
		}
		if ( \wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'backupridge_resume_backup' === \sanitize_text_field( \wp_unslash( $_REQUEST['action'] ) ) ) {
			return;
		}
		if ( self::is_install_upgrade_cooldown_active() ) {
			return;
		}
		$scheduler = self::get_scheduler();
		if ( $scheduler ) {
			$scheduler->trigger_past_due_resumptions( 45 );
		}
	}

	/**
	 * Remove expired direct-download directories.
	 *
	 * @since 1.20.12
	 *
	 * @return void
	 */
	public function cleanup_direct_downloads(): void {
		$manager = new \BackupRidge\Admin\DirectDownloadManager();
		$manager->cleanup_expired();
	}

	/**
	 * Register REST route for system-cron resumption trigger (key-protected).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_cron_trigger_route(): void {
		\register_rest_route(
			'backupridge/v1',
			'cron-trigger',
			[
				'methods'             => 'GET',
				'permission_callback' => [ $this, 'cron_trigger_permission_check' ],
				'callback'            => [ $this, 'handle_cron_trigger' ],
				'args'                => [
					'key' => [
						'required'          => false,
						'type'               => 'string',
						'sanitize_callback'  => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Register migration REST routes under backupridge/v1/migration/*.
	 *
	 * All routes validate the X-BackupRidge-Migration-Key header.
	 *
	 * @since 1.25.0
	 *
	 * @return void
	 */
	public function register_migration_routes(): void {
		$receiver = new \BackupRidge\Migration\MigrationReceiver();

		\register_rest_route(
			'backupridge/v1',
			'migration/handshake',
			[
				'methods'             => 'POST',
				'permission_callback' => [ $this, 'migration_key_permission_check' ],
				'callback'            => static function ( \WP_REST_Request $req ) use ( $receiver ) {
					$key    = (string) $req->get_header( 'x_backupridge_migration_key' );
					$params = (array) $req->get_body_params();
					$result = $receiver->handle_handshake( $key, $params );
					$status = ( 'ok' === $result['status'] ) ? 200 : 400;
					return new \WP_REST_Response( $result, $status );
				},
			]
		);

		\register_rest_route(
			'backupridge/v1',
			'migration/chunk',
			[
				'methods'             => 'POST',
				'permission_callback' => [ $this, 'migration_key_permission_check' ],
				'callback'            => static function ( \WP_REST_Request $req ) use ( $receiver ) {
					$key          = (string) $req->get_header( 'x_backupridge_migration_key' );
					$migration_id = (string) $req->get_header( 'x_backupridge_migration_id' );
					$chunk_index  = (int) $req->get_header( 'x_backupridge_chunk_index' );
					$chunk_total  = (int) $req->get_header( 'x_backupridge_chunk_total' );
					$checksum     = (string) $req->get_header( 'x_backupridge_chunk_checksum' );
					$chunk_data   = (string) $req->get_body();
					$file_info    = [
						'index' => (int) $req->get_header( 'x_backupridge_file_index' ),
						'total' => (int) $req->get_header( 'x_backupridge_file_total' ),
						'name'  => (string) $req->get_header( 'x_backupridge_file_name' ),
						'size'  => (int) $req->get_header( 'x_backupridge_file_size' ),
					];
					$result       = $receiver->handle_chunk( $key, $migration_id, $chunk_index, $chunk_total, $checksum, $chunk_data, $file_info );
					$status       = ( 'accepted' === $result['status'] ) ? 200 : 422;
					return new \WP_REST_Response( $result, $status );
				},
			]
		);

		\register_rest_route(
			'backupridge/v1',
			'migration/status',
			[
				'methods'             => 'GET',
				'permission_callback' => [ $this, 'migration_status_permission_check' ],
				'callback'            => static function ( \WP_REST_Request $req ) use ( $receiver ) {
					$key          = (string) $req->get_header( 'x_backupridge_migration_key' );
					$migration_id = (string) $req->get_param( 'migration_id' );
					$result       = $receiver->handle_status( $key, $migration_id );
					$status       = ( 'error' === $result['status'] ) ? 404 : 200;
					return new \WP_REST_Response( $result, $status );
				},
			]
		);

		\register_rest_route(
			'backupridge/v1',
			'migration/cancel',
			[
				'methods'             => 'DELETE',
				'permission_callback' => [ $this, 'migration_key_permission_check' ],
				'callback'            => static function ( \WP_REST_Request $req ) use ( $receiver ) {
					$key          = (string) $req->get_header( 'x_backupridge_migration_key' );
					$migration_id = (string) $req->get_param( 'migration_id' );
					$result       = $receiver->handle_cancel( $key, $migration_id );
					return new \WP_REST_Response( $result, 200 );
				},
			]
		);

		\register_rest_route(
			'backupridge/v1',
			'migration/finalize',
			[
				'methods'             => 'POST',
				'permission_callback' => [ $this, 'migration_key_permission_check' ],
				'callback'            => static function ( \WP_REST_Request $req ) use ( $receiver ) {
					$key          = (string) $req->get_header( 'x_backupridge_migration_key' );
					$migration_id = (string) ( $req->get_param( 'migration_id' ) ?? $req->get_header( 'x_backupridge_migration_id' ) );
					$result       = $receiver->handle_finalize( $key, $migration_id, (array) $req->get_body_params() );
					$status       = ( 'error' === $result['status'] ) ? 400 : 200;
					return new \WP_REST_Response( $result, $status );
				},
			]
		);
	}

	/**
	 * Permission check for migration routes: X-BackupRidge-Migration-Key header must match stored key.
	 *
	 * @since 1.25.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool True if key is valid.
	 */
	public function migration_key_permission_check( \WP_REST_Request $request ): bool {
		$provided = (string) $request->get_header( 'x_backupridge_migration_key' );
		if ( '' === $provided ) {
			return false;
		}
		return \BackupRidge\Migration\MigrationKeyManager::validate( $provided );
	}

	/**
	 * Permission check for GET /migration/status: the live key, or a key burned within
	 * MigrationKeyManager's status-only grace window (#323) -- the restore that burns the
	 * key usually lands in a cron request, before the source's next status poll.
	 *
	 * @since 1.48.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool True if key may read migration status.
	 */
	public function migration_status_permission_check( \WP_REST_Request $request ): bool {
		$provided = (string) $request->get_header( 'x_backupridge_migration_key' );
		if ( '' === $provided ) {
			return false;
		}
		return \BackupRidge\Migration\MigrationKeyManager::validate_for_status( $provided );
	}

	/**
	 * Permission check for cron-trigger: key must match stored option.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool True if key is valid.
	 */
	public function cron_trigger_permission_check( \WP_REST_Request $request ): bool {
		$stored = \backupridge_get_cron_trigger_key();
		if ( '' === $stored ) {
			return false;
		}
		$header_key = $request->get_header( 'x_backupridge_cron_key' );

		if ( is_string( $header_key ) && '' !== $header_key && hash_equals( $stored, $header_key ) ) {
			\update_option( 'backupridge_cron_trigger_last_auth', 'header', false );
			return true;
		}

		// Query-string key auth is OFF by default (M-3): a key in the URL leaks into access
		// logs and Referer headers. Hosts that cannot send a custom header may opt back in with
		// define( 'BACKUPRIDGE_ALLOW_CRON_QUERY_KEY', true ) in wp-config.php.
		if ( \defined( 'BACKUPRIDGE_ALLOW_CRON_QUERY_KEY' ) && \BACKUPRIDGE_ALLOW_CRON_QUERY_KEY ) {
			$query_key = $request->get_param( 'key' );
			if ( is_string( $query_key ) && '' !== $query_key && hash_equals( $stored, $query_key ) ) {
				\update_option( 'backupridge_cron_trigger_last_auth', 'query', false );
				return true;
			}
		}

		return false;
	}

	/**
	 * Render cron trigger auth guidance notice when query-string auth is detected.
	 *
	 * @since 1.23.13
	 *
	 * @return void
	 */
	public function maybe_render_cron_trigger_auth_notice(): void {
		if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}
		$last_auth = (string) \get_option( 'backupridge_cron_trigger_last_auth', '' );
		if ( 'query' !== $last_auth ) {
			return;
		}

		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'    => \__( 'BackupRidge: cron trigger sends its key in the URL', 'backupridge' ),
				'severity' => 'warning',
				'details'  => \__( 'BackupRidge detected cron-trigger authentication via URL query key. For better security, switch your system cron to use the X-BackupRidge-Cron-Key header so secrets are not written to server logs.', 'backupridge' ),
			]
		);
	}

	/**
	 * Handle REST cron-trigger: run one past-due segment in this request, then trigger others.
	 *
	 * Running a segment in-process avoids depending on loopback or WP-Cron on hosts where
	 * self-call fails (e.g. LiteSpeed). The request may run for up to the segment time limit
	 * (e.g. 90–120 seconds); system cron should use a long timeout (e.g. 300s).
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function handle_cron_trigger( \WP_REST_Request $request ): \WP_REST_Response {
		$scheduler = self::get_scheduler();
		$ran       = 0;
		$triggered = 0;
		if ( $scheduler ) {
			$ran       = $scheduler->run_one_past_due_resumption();
			$triggered = $scheduler->trigger_past_due_resumptions( 30 );
		}
		return new \WP_REST_Response(
			[
				'ok'        => true,
				'ran'       => $ran,
				'triggered' => $triggered,
			],
			200
		);
	}

	/**
	 * Get Scheduler instance
	 *
	 * @return Scheduler|null Scheduler instance or null if not available.
	 */
	public static function get_scheduler(): ?Scheduler {
		return self::$scheduler;
	}

	/**
	 * Get the job queue manager instance (created with Scheduler).
	 *
	 * @return JobQueueManager|null
	 */
	public static function get_job_queue_manager(): ?JobQueueManager {
		return self::$job_queue_manager;
	}

	/**
	 * Create Scheduler instance with all dependencies
	 *
	 * @param string $backupridge_dir Base directory for backupridge.
	 * @return Scheduler|null Scheduler instance or null if creation fails.
	 */
	private function create_scheduler( string $backupridge_dir ): ?Scheduler {
		try {
			$task_manager            = new TaskManager();
			$job_queue_manager       = new JobQueueManager( $task_manager );
			self::$job_queue_manager = $job_queue_manager;
			$log_manager             = new LogManager( $backupridge_dir . '/logs' );
			$lock_manager            = new LockManager( $backupridge_dir . '/locks' );
			$error_handler           = new ErrorHandler();
			$memory_manager          = new MemoryManager();

			// Retire dead running/pending records before a new request counts slots (#1377).
			$job_queue_manager->set_stale_job_reaper( new StaleJobReaper( $task_manager, $lock_manager, $log_manager ) );

			// Create domain components.
			$status_manager    = new StatusManager( $log_manager );
			$settings_manager  = new SettingsManager();
			$exclusion_manager = new ExclusionManager( $settings_manager );
			$file_scanner      = new FileScanner( $exclusion_manager );
			$archive_manager   = new ArchiveManager( $backupridge_dir . '/tmp' );
			$security          = new Security();

			// Create resumption manager components (needed for ChunkedUploader).
			$clock              = new SystemClock();
			$timeout_manager    = new TimeoutManager( $clock );
			$resumption_manager = new ResumptionManager( $clock, $timeout_manager, $lock_manager );

			$chunked_uploader = new ChunkedUploader( $resumption_manager, $status_manager );
			$storage_manager  = new StorageManager( $chunked_uploader, $security );

			// Create database backup components.
			$db_creds           = [
				'host'     => \defined( 'DB_HOST' ) ? \DB_HOST : 'localhost',
				'user'     => \defined( 'DB_USER' ) ? \DB_USER : '',
				'password' => \defined( 'DB_PASSWORD' ) ? \DB_PASSWORD : '',
				'name'     => \defined( 'DB_NAME' ) ? \DB_NAME : '',
			];
			$table_prefix       = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb']->prefix : 'wp_';
			$settings           = \array_merge( SettingsManager::get_defaults(), \get_option( 'backupridge_settings', [] ) );
			$db_table_excl_raw  = (string) ( $settings['db_table_exclusions'] ?? '' );
			$table_exclusions   = \array_values( \array_filter( \array_map( 'trim', \explode( ',', $db_table_excl_raw ) ) ) );
			$mysqldump_handler  = new MysqldumpHandler( $db_creds, null, null, null, null, $table_exclusions, $table_prefix );
			$db_chunk           = \max( 1, (int) ( $settings['db_chunk_size'] ?? 10000 ) );
			$db_buffer_kb       = \max( 1, (int) ( $settings['db_insert_buffer_kb'] ?? 50 ) );
			$php_export_handler = new PhpExportHandler( $resumption_manager, $db_chunk, $db_buffer_kb, null, $table_prefix, null, null, [], $table_exclusions, $log_manager );
			$db_backup          = new DatabaseBackup(
				$mysqldump_handler,
				$php_export_handler,
				$status_manager,
				fn() => \get_option( 'backupridge_settings', [] )
			);

			// Create file backup (with memory manager so we can stop and reschedule when memory is low).
			$file_backup = new FileBackup(
				$file_scanner,
				$archive_manager,
				$resumption_manager,
				$status_manager,
				$memory_manager,
				$exclusion_manager
			);

			// Create backup engine.
			$backup_engine = new BackupEngine(
				$task_manager,
				$resumption_manager,
				$status_manager,
				$error_handler,
				$db_backup,
				$file_backup,
				$archive_manager,
				$storage_manager,
				$lock_manager,
				$memory_manager
			);

			// Create scheduler and inject into job queue manager.
			$scheduler = new Scheduler( $backup_engine, $task_manager );
			$job_queue_manager->set_scheduler( $scheduler );
			return $scheduler;
		} catch ( \Exception $e ) {
			// If creation fails, return null (scheduler won't be available).
			return null;
		}
	}

	/**
	 * Run scheduled storage connection checks (callback for backupridge_storage_connection_check).
	 *
	 * Tests all configured storage providers and marks them available or unavailable.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_storage_connection_check(): void {
		$manager = $this->create_storage_manager_for_check();
		if ( $manager ) {
			$manager->run_scheduled_connection_checks();
		}
	}

	/**
	 * Run daily cleanup of orphaned chunked upload .part files (older than 24 hours).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_cleanup_upload_parts(): void {
		$backupridge_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
		if ( '' === $backupridge_dir && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
			$basedir         = \backupridge_get_uploads_basedir();
			$backupridge_dir = '' !== $basedir ? $basedir . '/backupridge' : '';
		}
		$handler = new ChunkedUploadHandler( $backupridge_dir );
		$handler->cleanup_orphaned_part_files( 24 * 3600 );
	}

	/**
	 * Abort any live multipart upload recorded in a job's upload_state before TaskManager
	 * deletes the option (callback for backupridge_job_upload_state_deleting).
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id Job ID whose upload_state is about to be deleted.
	 * @return void
	 */
	public function run_abort_job_upload_state( string $job_id ): void {
		$manager = $this->create_storage_manager_for_check();
		if ( $manager ) {
			$manager->abort_job_upload_state( $job_id );
		}
	}

	/**
	 * Reap upload_state options left behind by jobs with no surviving job record (callback
	 * for backupridge_cleanup, which already runs daily via Scheduler::health_check()).
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function run_reap_abandoned_uploads(): void {
		$manager = $this->create_storage_manager_for_check();
		if ( $manager ) {
			$manager->reap_abandoned_uploads();
		}
	}

	/**
	 * Cron fallback: enforce remote retention across every currently configured storage
	 * provider (callback for `backupridge_cleanup`, #409 item 2).
	 *
	 * The primary enforcement path is BackupEngine::execute() calling
	 * StorageManager::enforce_retention_for_job() once a job completes. This runs daily as a
	 * safety net for any run that never reached that point (crash, kill, etc.), so a
	 * configured destination is never left unpruned indefinitely.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function run_enforce_remote_retention(): void {
		$manager = $this->create_storage_manager_for_check();
		if ( $manager ) {
			$manager->enforce_retention_for_configured_providers();
		}
	}

	/**
	 * Cron callback: sweep terminal-state migration jobs older than the retention window
	 * (callback for `backupridge_cleanup`, #934).
	 *
	 * @since 1.40.0
	 *
	 * @return void
	 */
	public function run_purge_stale_migration_jobs(): void {
		( new \BackupRidge\Migration\MigrationReceiver() )->purge_stale_jobs();
	}

	/**
	 * Watchdog re-entry for a post-completion retention pass that may have been killed mid-flight
	 * (callback for {@see \BackupRidge\Storage\RetentionPassRunner::RESUME_HOOK}, #1146).
	 *
	 * @since 1.40.0
	 *
	 * @param string $job_id Job ID the pass belongs to.
	 * @return void
	 */
	public function run_retention_pass_resume( string $job_id ): void {
		$runner = \BackupRidge\Storage\RetentionPassRunner::create_minimal();
		if ( null !== $runner ) {
			$runner->resume( $job_id );
		}
	}

	/**
	 * Watchdog re-entry for a post-completion tail that may have been killed mid-flight
	 * (callback for {@see PostCompletionTailRunner::RESUME_HOOK}, #1241).
	 *
	 * @since 1.43.0
	 *
	 * @param string $job_id Job ID the tail belongs to.
	 * @return void
	 */
	public function run_post_completion_tail_resume( string $job_id ): void {
		$runner = PostCompletionTailRunner::create_minimal();
		if ( null !== $runner ) {
			$runner->resume( $job_id );
		}
	}

	/**
	 * Create a StorageManager for scheduled connection checks (minimal dependencies).
	 *
	 * @since 1.0.0
	 *
	 * @return StorageManager|null StorageManager instance or null on failure.
	 */
	private function create_storage_manager_for_check(): ?StorageManager {
		return StorageManager::create_minimal();
	}

	/**
	 * Migrate legacy storage from wp-content/backupridge to uploads/backupridge.
	 *
	 * @since 1.23.13
	 *
	 * @param bool $allow_defer If true, skip migration for non-admin requests.
	 * @return void
	 */
	public function maybe_migrate_legacy_storage_to_uploads( bool $allow_defer = true ): void {
		if ( $allow_defer && ! \current_user_can( \backupridge_admin_capability() ) ) {
			return;
		}
		$status = (string) \get_option( self::STORAGE_MIGRATION_OPTION_KEY, '' );
		if ( \in_array( $status, [ 'no_legacy_dir', 'target_not_empty', 'migrated', 'failed' ], true ) ) {
			return;
		}

		$uploads_base = \function_exists( 'backupridge_get_uploads_basedir' ) ? \backupridge_get_uploads_basedir() : '';
		if ( '' === $uploads_base ) {
			return;
		}

		$target_dir = $uploads_base . '/backupridge';
		$legacy_dir = \defined( 'WP_CONTENT_DIR' ) ? \wp_normalize_path( \WP_CONTENT_DIR . '/backupridge' ) : '';

		if ( '' === $legacy_dir || ! \is_dir( $legacy_dir ) ) {
			\update_option( self::STORAGE_MIGRATION_OPTION_KEY, 'no_legacy_dir', false );
			return;
		}

		$target_has_files = \is_dir( $target_dir ) && ! empty( \array_diff( (array) \scandir( $target_dir ), [ '.', '..' ] ) );
		if ( $target_has_files ) {
			\update_option( self::STORAGE_MIGRATION_OPTION_KEY, 'target_not_empty', false );
			$this->log_storage_migration_event(
				$target_dir,
				\__( 'Storage migration skipped because uploads/backupridge already contains files.', 'backupridge' ),
				'info'
			);
			return;
		}

		if ( $allow_defer && $this->should_defer_storage_migration( $legacy_dir ) ) {
			if ( ! \wp_next_scheduled( self::STORAGE_MIGRATION_CRON_HOOK ) ) {
				\wp_schedule_single_event( \time() + 30, self::STORAGE_MIGRATION_CRON_HOOK );
			}
			\update_option( self::STORAGE_MIGRATION_OPTION_KEY, 'scheduled', false );
			\set_transient( self::STORAGE_MIGRATION_PROGRESS_NOTICE_KEY, '1', 3600 );
			$this->log_storage_migration_event(
				$target_dir,
				\__( 'Storage migration deferred to background task due to large legacy directory size.', 'backupridge' ),
				'info'
			);
			return;
		}

		\wp_mkdir_p( \dirname( $target_dir ) );
		$migrated = false;
		if ( ! \is_dir( $target_dir ) ) {
			$filesystem = \function_exists( 'backupridge_wp_filesystem' ) ? \backupridge_wp_filesystem() : null;
			if ( null !== $filesystem && \method_exists( $filesystem, 'move' ) ) {
				$migrated = (bool) $filesystem->move( $legacy_dir, $target_dir, true );
			}
		}

		if ( ! $migrated ) {
			$migrated = $this->copy_directory_recursive( $legacy_dir, $target_dir );
			if ( $migrated ) {
				$this->remove_directory_recursive( $legacy_dir );
			}
		}

		if ( $migrated ) {
			\update_option( self::STORAGE_MIGRATION_OPTION_KEY, 'migrated', false );
			\set_transient( self::STORAGE_MIGRATION_NOTICE_KEY, '1', 3600 );
			\delete_transient( self::STORAGE_MIGRATION_PROGRESS_NOTICE_KEY );
			$this->log_storage_migration_event(
				$target_dir,
				\__( 'Storage migration completed: moved legacy wp-content/backupridge into uploads/backupridge.', 'backupridge' ),
				'info'
			);
		} else {
			\update_option( self::STORAGE_MIGRATION_OPTION_KEY, 'failed', false );
			\delete_transient( self::STORAGE_MIGRATION_PROGRESS_NOTICE_KEY );
			// One-time housekeeping failure: plugin keeps working; legacy dir is left in place.
			// `critical` is reserved for "plugin unusable"; use `error` instead.
			$this->log_storage_migration_event(
				$target_dir,
				\__( 'Storage migration failed while moving legacy wp-content/backupridge into uploads/backupridge.', 'backupridge' ),
				LogManager::LEVEL_ERROR
			);
		}
	}

	/**
	 * Render one-time admin notice after successful migration.
	 *
	 * @since 1.23.13
	 *
	 * @return void
	 */
	public function maybe_render_storage_migration_notice(): void {
		$notice          = \get_transient( self::STORAGE_MIGRATION_NOTICE_KEY );
		$progress_notice = \get_transient( self::STORAGE_MIGRATION_PROGRESS_NOTICE_KEY );
		if ( '1' !== $notice && '1' !== $progress_notice ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! \is_string( $screen->id ) || false === \strpos( $screen->id, 'backupridge' ) ) {
			return;
		}

		if ( '1' === $notice ) {
			\delete_transient( self::STORAGE_MIGRATION_NOTICE_KEY );
			\BackupRidge\Admin\NoticeRenderer::render(
				[
					'title'       => \__( 'BackupRidge: legacy backup data moved to uploads/backupridge', 'backupridge' ),
					'severity'    => 'success',
					'dismissible' => true,
					'details'     => \__( 'BackupRidge moved legacy backup data to uploads/backupridge for WordPress.org compliance.', 'backupridge' ),
				]
			);
			return;
		}

		\BackupRidge\Admin\NoticeRenderer::render(
			[
				'title'       => \__( 'BackupRidge: migrating legacy backup data in the background', 'backupridge' ),
				'severity'    => 'info',
				'dismissible' => true,
				'details'     => \__( 'BackupRidge is migrating legacy backup data in the background. Backups remain available during migration.', 'backupridge' ),
			]
		);
	}

	/**
	 * Recursively copy one directory into another.
	 *
	 * @since 1.23.13
	 *
	 * @param string $source Source directory.
	 * @param string $target Target directory.
	 * @return bool True when copy succeeds.
	 */
	private function copy_directory_recursive( string $source, string $target ): bool {
		if ( ! \is_dir( $source ) ) {
			return false;
		}

		\wp_mkdir_p( $target );
		$entries = \scandir( $source );
		if ( false === $entries ) {
			return false;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$src = $source . '/' . $entry;
			$dst = $target . '/' . $entry;
			if ( \is_dir( $src ) ) {
				if ( ! $this->copy_directory_recursive( $src, $dst ) ) {
					return false;
				}
				continue;
			}

			if ( ! \copy( $src, $dst ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Recursively remove a directory tree.
	 *
	 * @since 1.23.13
	 *
	 * @param string $path Directory to delete.
	 * @return void
	 */
	private function remove_directory_recursive( string $path ): void {
		$entries = \scandir( $path );
		if ( false === $entries ) {
			return;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$item = $path . '/' . $entry;
			if ( \is_dir( $item ) ) {
				$this->remove_directory_recursive( $item );
			} elseif ( \is_file( $item ) ) {
				\wp_delete_file( $item );
			}
		}

		$filesystem = \function_exists( 'backupridge_wp_filesystem' ) ? \backupridge_wp_filesystem() : null;
		if ( null !== $filesystem && \method_exists( $filesystem, 'rmdir' ) ) {
			$filesystem->rmdir( $path, false );
		}
	}

	/**
	 * Run deferred storage migration from cron.
	 *
	 * @since 1.23.13
	 *
	 * @return void
	 */
	public function run_deferred_storage_migration(): void {
		$this->maybe_migrate_legacy_storage_to_uploads( false );
	}

	/**
	 * Decide whether storage migration should be deferred to cron.
	 *
	 * @since 1.23.13
	 *
	 * @param string $legacy_dir Legacy storage directory path.
	 * @return bool True when migration should be deferred.
	 */
	private function should_defer_storage_migration( string $legacy_dir ): bool {
		$deadline = \microtime( true ) + 2;
		$count    = 0;
		$entries  = \scandir( $legacy_dir );
		if ( false === $entries ) {
			return false;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			++$count;
			if ( $count > 5000 || \microtime( true ) > $deadline ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Write a storage migration event to plugin logs when possible.
	 *
	 * @since 1.23.13
	 *
	 * @param string $target_dir Migration target directory.
	 * @param string $message    Message to log.
	 * @param string $level      Log level.
	 * @return void
	 */
	private function log_storage_migration_event( string $target_dir, string $message, string $level ): void {
		$log_dir = \rtrim( $target_dir, '/\\' ) . '/logs';
		\wp_mkdir_p( $log_dir );
		try {
			$logger = new LogManager( $log_dir );
			$logger->log( 'storage-migration', $level, $message );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
