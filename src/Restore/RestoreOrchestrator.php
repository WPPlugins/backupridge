<?php
/**
 * Restore engine construction + synchronous-restore-outside-a-request-context helpers.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Restore;

use BackupRidge\Core\TaskManager;
use BackupRidge\Database\DatabaseBackup;
use BackupRidge\Database\MysqldumpHandler;
use BackupRidge\Database\PhpExportHandler;
use BackupRidge\Progress\LogManager;
use BackupRidge\Admin\SettingsManager;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\SystemClock;
use BackupRidge\Utils\TimeoutManager;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used intentionally for long-running restore operations, same as RestoreAjaxHandler.

/**
 * Class RestoreOrchestrator
 *
 * Builds a fully-wired {@see RestoreEngine} and drives a restore outside of the
 * {@see \BackupRidge\Admin\RestoreAjaxHandler} request/response cycle, so automatic
 * self-healing rollbacks (#1010/#1011, epic #1009) can trigger the exact same restore
 * path a user gets from the Restore Points widget (#783) without going through
 * `$_POST`/AJAX. `RestoreAjaxHandler` delegates its own construction/run-safely logic
 * here too, so there is exactly one place that wires a {@see RestoreEngine} together.
 *
 * @since 1.41.0
 */
class RestoreOrchestrator {

	/**
	 * Build a fully-wired RestoreEngine.
	 *
	 * Mirrors the dependency graph a restore needs: DB backup/export handlers, chunked
	 * upload + storage manager (for remote-source restores), and a remote archive
	 * downloader -- identical to what {@see \BackupRidge\Admin\RestoreAjaxHandler} has
	 * always constructed for a manual restore.
	 *
	 * @since 1.41.0
	 *
	 * @param TaskManager     $task_manager     Task manager.
	 * @param LockManager     $lock_manager     Lock manager.
	 * @param LogManager      $log_manager      Log manager.
	 * @param SettingsManager $settings_manager Settings manager.
	 * @return RestoreEngine
	 */
	public static function build_restore_engine(
		TaskManager $task_manager,
		LockManager $lock_manager,
		LogManager $log_manager,
		SettingsManager $settings_manager
	): RestoreEngine {
		$backupridge_dir = \wp_upload_dir()['basedir'] . '/backupridge';
		$clock           = new SystemClock();
		$timeout         = new TimeoutManager( $clock );
		$resumption      = new ResumptionManager( $clock, $timeout, $lock_manager, false );
		$status_manager  = new \BackupRidge\Progress\StatusManager( $log_manager );
		$table_prefix    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb']->prefix : 'wp_';
		$db_creds        = [
			'host'     => \defined( 'DB_HOST' ) ? \DB_HOST : 'localhost',
			'user'     => \defined( 'DB_USER' ) ? \DB_USER : '',
			'password' => \defined( 'DB_PASSWORD' ) ? \DB_PASSWORD : '',
			'name'     => \defined( 'DB_NAME' ) ? \DB_NAME : '',
		];
		$mysqldump       = new MysqldumpHandler( $db_creds, null, null, null, null, [], $table_prefix );
		$settings        = $settings_manager->get_all();
		$db_chunk        = \max( 1, (int) ( $settings['db_chunk_size'] ?? 10000 ) );
		$db_buffer       = \max( 1, (int) ( $settings['db_insert_buffer_kb'] ?? 50 ) );
		$php_export      = new PhpExportHandler( $resumption, $db_chunk, $db_buffer, null, $table_prefix, null, null, [], [], $log_manager );
		$db_backup       = new DatabaseBackup( $mysqldump, $php_export, $status_manager );

		$chunked_uploader  = new \BackupRidge\Storage\ChunkedUploader( $resumption, $status_manager );
		$storage_manager   = new \BackupRidge\Storage\StorageManager( $chunked_uploader, new \BackupRidge\Utils\Security() );
		$remote_downloader = new RemoteArchiveDownloader( $storage_manager, $log_manager, $backupridge_dir );

		return new RestoreEngine( $task_manager, $db_backup, $log_manager, $lock_manager, $backupridge_dir, $remote_downloader );
	}

	/**
	 * Run a restore, converting any exception into a failed restore status rather than
	 * letting it propagate. Identical to what `RestoreAjaxHandler::handle_start_restore()`
	 * has always done after writing its HTTP response.
	 *
	 * @since 1.41.0
	 *
	 * @param RestoreEngine             $engine         Restore engine.
	 * @param string                    $job_id         Backup job id.
	 * @param array<string>             $components     Components to restore.
	 * @param array<string, mixed>      $source_options Source options (see {@see RestoreEngine::run()}).
	 * @param array<string, mixed>|null $job_override   Optional stub job (upload-without-a-job case).
	 * @return void
	 */
	public static function run_safely(
		RestoreEngine $engine,
		string $job_id,
		array $components,
		array $source_options = [],
		?array $job_override = null
	): void {
		try {
			$engine->run( $job_id, $components, $source_options, $job_override );
		} catch ( \Throwable $e ) {
			RestoreEngine::set_failed_restore_status( $job_id, $e->getMessage() );
			unset( $e );
		}
	}

	/**
	 * Start a restore outside of an AJAX/$_POST context: marks the initial restore
	 * status, detaches from any request time limit, then runs the restore safely.
	 *
	 * Used by the self-healing mechanisms (#1010/#1011), which trigger a rollback from
	 * a hook callback rather than a user-initiated "Roll back" click, so there is no
	 * existing HTTP response to flush first the way `RestoreAjaxHandler` does.
	 *
	 * @since 1.41.0
	 *
	 * @param RestoreEngine        $engine         Restore engine.
	 * @param string               $job_id         Backup job id.
	 * @param array<string>        $components     Components to restore.
	 * @param array<string, mixed> $source_options Source options (see {@see RestoreEngine::run()}).
	 * @return void
	 */
	public static function start_restore(
		RestoreEngine $engine,
		string $job_id,
		array $components,
		array $source_options = []
	): void {
		RestoreEngine::set_initial_restore_status( $job_id );
		\ignore_user_abort( true );
		if ( \function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional: the restore may run long; no request is waiting on this response.
			@\set_time_limit( 0 );
		}
		self::run_safely( $engine, $job_id, $components, $source_options );
	}
}
