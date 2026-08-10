<?php
/**
 * AJAX handler base class for all endpoints
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Core\BackupEngine;
use BackupRidge\Core\JobQueueManager;
use BackupRidge\Core\TaskManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Progress\LogManager;
use BackupRidge\Utils\LockManager;
use BackupRidge\Storage\StorageManager;
use BackupRidge\Storage\ChunkedUploader;
use BackupRidge\Storage\OAuthController;
use BackupRidge\Utils\Security;
use BackupRidge\Restore\RestoreEngine;
use BackupRidge\Restore\ArchiveAvailability;
use BackupRidge\Restore\UploadedArchiveHandler;
use BackupRidge\Restore\RemoteArchiveDownloader;
use BackupRidge\Restore\SearchReplace;
use BackupRidge\Database\DatabaseBackup;
use BackupRidge\Database\MysqldumpHandler;
use BackupRidge\Database\PhpExportHandler;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\TimeoutManager;
use BackupRidge\Utils\SystemClock;
use BackupRidge\Utils\WebhookPayloadBuilder;
use BackupRidge\Core\FilenameTemplate;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized in handler methods after verification.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Temp dir cleanup and stream I/O in handlers require direct file ops.
// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used intentionally for long-running backup/restore operations.

/**
 * Handles AJAX requests with security verification and response formatting
 *
 */
class AjaxHandler {

	/**
	 * TaskManager instance
	 *
	 * @var TaskManager
	 */
	protected TaskManager $task_manager;

	/**
	 * LogManager instance
	 *
	 * @var LogManager
	 */
	protected LogManager $log_manager;

	/**
	 * LockManager instance
	 *
	 * @var LockManager
	 */
	protected LockManager $lock_manager;

	/**
	 * SettingsManager instance
	 *
	 * @var SettingsManager
	 */
	protected SettingsManager $settings_manager;

	/**
	 * Job queue manager instance (nullable for backward compat).
	 *
	 * @var JobQueueManager|null
	 */
	protected $job_queue_manager;

	/**
	 * Constructor
	 *
	 * @param TaskManager          $task_manager      TaskManager instance.
	 * @param LogManager           $log_manager       LogManager instance.
	 * @param LockManager          $lock_manager      LockManager instance.
	 * @param SettingsManager      $settings_manager  SettingsManager instance.
	 * @param JobQueueManager|null $job_queue_manager Job queue manager (optional).
	 */
	public function __construct(
		TaskManager $task_manager,
		LogManager $log_manager,
		LockManager $lock_manager,
		SettingsManager $settings_manager,
		?JobQueueManager $job_queue_manager = null
	) {
		$this->task_manager      = $task_manager;
		$this->log_manager       = $log_manager;
		$this->lock_manager      = $lock_manager;
		$this->settings_manager  = $settings_manager;
		$this->job_queue_manager = $job_queue_manager;
	}

	/**
	 * Register all AJAX hooks
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// All domain-specific handlers are registered by dedicated subclasses (Plugin.php).
		// This base class register_hooks() is intentionally empty — it exists so
		// subclasses can call parent::register_hooks() if needed in future.
		//
		// Handlers by class:
		// BackupAjaxHandler         — get_status, start/stop/continue/retry/resume backup
		// BackupListAjaxHandler      — get_backup_list, delete/download/upload/scan
		// RestoreAjaxHandler         — start_restore, get_restore_status, search_replace, list_db_tables
		// SettingsAjaxHandler        — save/reset settings, email/webhook test, loopback, onboarding
		// StorageAjaxHandler         — test/save/delete storage provider
		// LogAjaxHandler             — get/list/delete log
		// CronAjaxHandler            — test/trigger/regenerate cron key
		// PreUpdateSnapshotAjaxHandler — pre-update snapshot request (#781)
		// ScheduleAjaxHandler (Pro)  — schedules, license, OAuth
	}

	/**
	 * Whether the E2E test-scaffolding AJAX handlers may be registered.
	 *
	 * True only when the BACKUPRIDGE_E2E constant or environment variable is set, so this
	 * test-only surface is never exposed on a production site. Overridable for tests.
	 *
	 * @since 1.25.8
	 *
	 * @return bool
	 */
	protected function e2e_handlers_enabled(): bool {
		if ( \defined( 'BACKUPRIDGE_E2E' ) && \BACKUPRIDGE_E2E ) {
			return true;
		}
		$env = \getenv( 'BACKUPRIDGE_E2E' );
		return \is_string( $env ) && '' !== $env && '0' !== $env && 'false' !== \strtolower( $env );
	}

	/**
	 * Verify AJAX request security
	 *
	 * Checks capability and nonce. Sends a JSON error and exits if verification fails.
	 *
	 *
	 * @return void
	 */
	protected function verify_request(): void {
		\backupridge_verify_ajax_request();
	}

	/**
	 * Verify nonce and capability for file download responses (GET stream).
	 *
	 * Uses wp_die() so iframe/download clients receive HTML errors, not JSON.
	 *
	 * @since 1.23.28
	 *
	 * @return void
	 */
	protected function verify_download_request(): void {
		\backupridge_verify_download_request();
	}

	/**
	 * Send success response
	 *
	 * @param array<string, mixed> $data Response data.
	 * @return void
	 */
	protected function send_success( array $data = [] ): void {
		\wp_send_json_success( $data );
	}

	/**
	 * Send error response
	 *
	 * @param string               $message Error message.
	 * @param int                  $code    HTTP status code (default 400).
	 * @param array<string,string> $errors  Additional error details (optional).
	 * @return void
	 */
	protected function send_error( string $message, int $code = 400, array $errors = [] ): void {
		$data = [ 'message' => $message, 'code' => $code ];
		if ( ! empty( $errors ) ) {
			$data['errors'] = $errors;
		}
		\wp_send_json_error( $data, $code );
	}

	/**
	 * Move a job to a new status, answering 409 instead of dying if the move is not allowed.
	 *
	 * TaskManager::transition_status() throws on an invalid transition. Uncaught inside an AJAX
	 * handler that is a PHP fatal and a 500 with no JSON body, so the admin UI shows nothing at
	 * all (#637). The status a handler validated can also go stale before it acts on it — a
	 * concurrent worker can finish or abort the job in between — so treat a refused transition as
	 * a conflict the caller can report, not as a crash.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id     Job identifier.
	 * @param string $new_status Status to move the job to.
	 * @return bool True when the job moved; false when a 409 has already been sent.
	 */
	protected function transition_status_or_conflict( string $job_id, string $new_status ): bool {
		try {
			$this->task_manager->transition_status( $job_id, $new_status );
			return true;
		} catch ( \RuntimeException $e ) {
			$this->log_manager->log( $job_id, 'warning', 'Rejected status change: ' . $e->getMessage() );
			$this->send_error(
				\__( 'This backup is no longer in a state that allows this action. Reload the page to see its current status.', 'backupridge' ),
				409
			);
			return false;
		}
	}

	/**
	 * Require the JobQueueManager to be available for queue-backed actions.
	 *
	 * @since 1.0.0
	 *
	 * @param string $action_name Logical action name for diagnostics.
	 * @return JobQueueManager|null Queue manager or null when unavailable.
	 */
	protected function require_job_queue_manager( string $action_name ): ?JobQueueManager {
		if ( null !== $this->job_queue_manager ) {
			return $this->job_queue_manager;
		}

		$this->log_manager->log(
			'system',
			'error',
			\sprintf(
				/* translators: %s: AJAX action name. */
				\__( 'JobQueueManager unavailable during %s. Scheduler bootstrap may have failed.', 'backupridge' ),
				$action_name
			)
		);
		$this->send_error( \__( 'Backup queue service unavailable. Please reload and try again.', 'backupridge' ), 503 );
		return null;
	}

	/**
	 * Reconcile an active job when resumption is past due (no lock, no pending resumption).
	 *
	 * Used by BackupAjaxHandler (handle_get_status) and BackupListAjaxHandler (load_formatted_backup_list).
	 *
	 * @param array<string, mixed> $job Job array.
	 * @return array<string, mixed>
	 */
	protected function reconcile_stale_job_if_needed( array $job ): array {
		$stale_window       = 300;
		$past_due_threshold = 45;

		if ( ! \in_array( $job['status'] ?? '', [ 'running', 'pending' ], true ) ) {
			return $job;
		}

		if ( $this->lock_manager->is_lock_active( $job['id'], $stale_window ) ) {
			return $job;
		}

		$time_since_update = \time() - (int) ( $job['updated_at'] ?? 0 );

		$rc       = (int) ( $job['resumption_count'] ?? 0 );
		$next_run = \wp_next_scheduled( 'backupridge_backup_resume', [ $job['id'], $rc ] );
		$pending  = $next_run && $next_run >= ( \time() - $past_due_threshold );

		if ( $pending ) {
			return $job;
		}

		$scheduler   = \BackupRidge\Core\Plugin::get_scheduler();
		$trigger_key = 'backupridge_status_poll_trigger_' . $job['id'];

		$recovered_at    = \get_transient( 'backupridge_recovered_at_' . $job['id'] );
		$past_due_window = ( '' !== $recovered_at && \is_numeric( $recovered_at ) ) ? 600 : 300;

		if ( $scheduler && ! \get_transient( $trigger_key ) && $scheduler->trigger_resumption_once( $job ) ) {
			\set_transient( $trigger_key, '1', 20 );
			// Polling-transport detail (the browser hitting the status endpoint), not a
			// backup-job event — kept out of the persisted job log and behind
			// BACKUPRIDGE_DEBUG instead, since it carries no information the next
			// segment's own log entry does not already establish (#539).
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'Status poll: triggered resumption attempt for job ' . $job['id'] . ' (next segment via self-call or cron).' );
			}
		}

		if ( $scheduler && $time_since_update < $past_due_window && $time_since_update > 60 ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'Status poll: running one segment in this request for job ' . $job['id'] . ' (cron/self-call may be unavailable).' );
			}
			$scheduler->resume_backup( $job['id'], $rc );
			$updated = $this->task_manager->get_job( $job['id'] );
			return \is_array( $updated ) ? $updated : $job;
		}

		return $job;
	}

	/**
	 * Close browser connection to allow background processing
	 *
	 *
	 * @return void
	 */
	protected function close_connection(): void {
		// LiteSpeed: prevent script abort when connection is closed (ignore_user_abort alone may not suffice).
		if ( ! \headers_sent() ) {
			\header( 'X-LiteSpeed-Noabort: on' );
		}
		// Try FastCGI first (PHP-FPM).
		if ( \function_exists( 'fastcgi_finish_request' ) ) {
			\fastcgi_finish_request();
			return;
		}

		// Fallback to LiteSpeed.
		if ( \function_exists( 'litespeed_finish_request' ) ) {
			\litespeed_finish_request();
			return;
		}

		// Flush our output to the client. Buffers were already cleaned before our echo.
		\flush();
	}

	/**
	 * Create BackupEngine instance with all dependencies
	 *
	 * @param string $job_id Job ID for job-specific managers.
	 * @return BackupEngine
	 */
	protected function create_backup_engine( string $job_id ): BackupEngine {
		// Clock, timeout, lock, resumption.
		$clock              = new \BackupRidge\Utils\SystemClock();
		$timeout_manager    = new \BackupRidge\Utils\TimeoutManager( $clock );
		$resumption_manager = new \BackupRidge\Utils\ResumptionManager( $clock, $timeout_manager, $this->lock_manager );

		// Status, errors, memory.
		$status_manager = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$error_handler  = new \BackupRidge\Utils\ErrorHandler();
		$memory_manager = new \BackupRidge\Utils\MemoryManager();

		// Database backup: MysqldumpHandler, PhpExportHandler.
		$db_creds     = [
			'host' => \defined( 'DB_HOST' ) ? \DB_HOST : 'localhost',
			'user' => \defined( 'DB_USER' ) ? \DB_USER : '',
			'password' => \defined( 'DB_PASSWORD' ) ? \DB_PASSWORD : '',
			'name' => \defined( 'DB_NAME' ) ? \DB_NAME : '',
		];
		$table_prefix = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb']->prefix : 'wp_';
		$mysqldump    = new \BackupRidge\Database\MysqldumpHandler( $db_creds, null, null, null, null, [], $table_prefix );
		$settings     = $this->settings_manager->get_all();
		$db_chunk     = \max( 1, (int) ( $settings['db_chunk_size'] ?? 10000 ) );
		$db_buffer_kb = \max( 1, (int) ( $settings['db_insert_buffer_kb'] ?? 50 ) );
		$php_export   = new \BackupRidge\Database\PhpExportHandler( $resumption_manager, $db_chunk, $db_buffer_kb, null, $table_prefix );
		$db_backup    = new \BackupRidge\Database\DatabaseBackup( $mysqldump, $php_export, $status_manager );

		// File backup: FileScanner, ArchiveManager, ResumptionManager, StatusManager.
		$exclusion_manager      = new \BackupRidge\Files\ExclusionManager( $this->settings_manager );
		$file_scanner           = new \BackupRidge\Files\FileScanner( $exclusion_manager );
		$backupridge_upload_dir = \wp_upload_dir()['basedir'] . '/backupridge';
		$archive_tmp_dir        = $backupridge_upload_dir . '/tmp';
		$archive_manager        = new \BackupRidge\Archive\ArchiveManager( $archive_tmp_dir );
		$file_backup            = new \BackupRidge\Files\FileBackup( $file_scanner, $archive_manager, $resumption_manager, $status_manager );

		// Storage manager: ChunkedUploader, Security.
		$chunked_uploader = new \BackupRidge\Storage\ChunkedUploader( $resumption_manager, $status_manager );
		$security         = new \BackupRidge\Utils\Security();
		$storage_manager  = new \BackupRidge\Storage\StorageManager( $chunked_uploader, $security );

		return new BackupEngine(
			$this->task_manager,
			$resumption_manager,
			$status_manager,
			$error_handler,
			$db_backup,
			$file_backup,
			$archive_manager,
			$storage_manager,
			$this->lock_manager,
			$memory_manager
		);
	}

	/**
	 * Create RestoreEngine instance with dependencies (for handle_start_restore).
	 *
	 * @return RestoreEngine
	 */
	protected function create_restore_engine(): RestoreEngine {
		$backupridge_dir = \wp_upload_dir()['basedir'] . '/backupridge';
		$clock           = new SystemClock();
		$timeout         = new TimeoutManager( $clock );
		$resumption      = new ResumptionManager( $clock, $timeout, $this->lock_manager, false );
		$status_manager  = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$table_prefix    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb']->prefix : 'wp_';
		$db_creds        = [
			'host'     => \defined( 'DB_HOST' ) ? \DB_HOST : 'localhost',
			'user'     => \defined( 'DB_USER' ) ? \DB_USER : '',
			'password' => \defined( 'DB_PASSWORD' ) ? \DB_PASSWORD : '',
			'name'     => \defined( 'DB_NAME' ) ? \DB_NAME : '',
		];
		$mysqldump       = new MysqldumpHandler( $db_creds, null, null, null, null, [], $table_prefix );
		$settings        = $this->settings_manager->get_all();
		$db_chunk        = \max( 1, (int) ( $settings['db_chunk_size'] ?? 10000 ) );
		$db_buffer       = \max( 1, (int) ( $settings['db_insert_buffer_kb'] ?? 50 ) );
		$php_export      = new PhpExportHandler( $resumption, $db_chunk, $db_buffer, null, $table_prefix, null, null, [], [], $this->log_manager );
		$db_backup       = new DatabaseBackup( $mysqldump, $php_export, $status_manager );

		$chunked_uploader  = new \BackupRidge\Storage\ChunkedUploader( $resumption, $status_manager );
		$storage_manager   = new \BackupRidge\Storage\StorageManager( $chunked_uploader, new \BackupRidge\Utils\Security() );
		$remote_downloader = new RemoteArchiveDownloader( $storage_manager, $this->log_manager, $backupridge_dir );
		return new RestoreEngine( $this->task_manager, $db_backup, $this->log_manager, $this->lock_manager, $backupridge_dir, $remote_downloader );
	}

	/**
	 * Terminate the request after raw body output. Integration tests skip exit so PHPUnit continues.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	protected function exit_after_raw_response(): void {
		if ( defined( 'BACKUPRIDGE_INTEGRATION_TEST' ) && BACKUPRIDGE_INTEGRATION_TEST ) {
			return;
		}
		exit;
	}

	/**
	 * Recursively sanitize array/string values using sanitize_text_field.
	 *
	 * Used by schedule handlers and StorageAjaxHandler (inherited).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Value to sanitize.
	 * @return mixed
	 */
	protected function sanitize_recursive_text_fields( $value ) {
		if ( is_array( $value ) ) {
			$sanitized = [];
			foreach ( $value as $key => $item ) {
				$sanitized[ $key ] = $this->sanitize_recursive_text_fields( $item );
			}
			return $sanitized;
		}

		if ( is_string( $value ) ) {
			$stripped = \wp_strip_all_tags( $value );
			return \sanitize_text_field( $stripped );
		}

		return $value;
	}
}
