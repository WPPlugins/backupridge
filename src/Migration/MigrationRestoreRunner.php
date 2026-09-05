<?php
/**
 * Migration restore runner — destination-side restore executor for push migrations.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used intentionally so the destination restore is not cut short mid-import.

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Core\TaskManager;
use BackupRidge\Database\DatabaseBackup;
use BackupRidge\Database\MysqldumpHandler;
use BackupRidge\Database\PhpExportHandler;
use BackupRidge\Progress\LogManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Restore\RestoreEngine;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\SystemClock;
use BackupRidge\Utils\TimeoutManager;

/**
 * Runs the restore step of an incoming push migration.
 *
 * Triggered by the `backupridge_migration_restore_run` cron event scheduled
 * from the finalize endpoint (with an inline fallback from the status
 * endpoint when cron does not fire). Restores the assembled archives via the
 * standard RestoreEngine with migration source options (URL search-replace),
 * then applies requested staging actions and runs the post-migration health
 * check. Progress is written back onto the receiver job option so the source
 * site can observe it via GET /migration/status.
 *
 * @since 1.29.0
 */
class MigrationRestoreRunner {

	/**
	 * Cron hook that triggers the destination restore.
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'backupridge_migration_restore_run';

	/**
	 * Email plugin slugs deactivated by the disable_email_plugins staging action.
	 *
	 *
	 * @var string[]
	 */
	private const EMAIL_PLUGIN_SLUGS = [
		'wp-mail-smtp/wp_mail_smtp.php',
		'post-smtp/postman-smtp.php',
		'easy-wp-smtp/easy-wp-smtp.php',
		'sendgrid-email-delivery-simplified/wpsendgrid.php',
		'mailgun/mailgun.php',
	];

	/**
	 * Register the cron hook.
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( self::CRON_HOOK, [ new self(), 'run' ] );
	}

	/**
	 * Execute the restore for a received push migration.
	 *
	 * Idempotent: only proceeds from the 'restore_pending' state, guarded by a
	 * transient lock so the cron event and the status-endpoint fallback cannot
	 * both run it.
	 *
	 * @param string $migration_id Receiver migration ID.
	 * @return void
	 * @throws \RuntimeException Never escapes: caught below and recorded as restore_failed on the job.
	 */
	public function run( string $migration_id ): void {
		if ( ! MigrationReceiver::is_valid_migration_id( $migration_id ) ) {
			return;
		}

		$job_option = 'backupridge_migration_job_' . $migration_id;
		$job        = \get_option( $job_option, null );
		if ( ! is_array( $job ) || 'restore_pending' !== ( $job['status'] ?? '' ) ) {
			return;
		}

		$lock_key = 'backupridge_lock_migrestore_' . $migration_id;
		if ( false !== \get_transient( $lock_key ) ) {
			return;
		}
		\set_transient( $lock_key, \time(), 30 * MINUTE_IN_SECONDS );

		\ignore_user_abort( true );
		if ( \function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional: destination restore must not be cut short mid-import.
			@\set_time_limit( 0 );
		}

		$job['status'] = 'restoring';
		\update_option( $job_option, $job, false );

		try {
			$archives = [];
			foreach ( (array) ( $job['restore_archives'] ?? [] ) as $path ) {
				if ( is_string( $path ) && is_readable( $path ) ) {
					$archives[] = $path;
				}
			}
			if ( empty( $archives ) ) {
				throw new \RuntimeException( \__( 'No readable migration archives found to restore.', 'backupridge' ) );
			}

			$valid_keys = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
			$components = array_values( array_intersect( array_map( 'strval', (array) ( $job['restore_components'] ?? [] ) ), $valid_keys ) );
			if ( empty( $components ) ) {
				$components = [ 'database', 'themes', 'plugins', 'uploads', 'wp_content_other' ];
			}

			$restore_job_id = 'backupridge-migration-' . $migration_id;
			$job_override   = [
				'id'                => $restore_job_id,
				'status'            => 'complete',
				'backup_components' => array_fill_keys( $valid_keys, true ),
				'archives'          => $archives,
				'manifest'          => [],
			];

			$source_options           = MigrationRestorer::build_source_options(
				(string) ( $job['source_url'] ?? '' ),
				\home_url()
			);
			$source_options['source'] = 'local';

			RestoreEngine::set_initial_restore_status( $restore_job_id );
			$engine = $this->create_restore_engine();
			$engine->run( $restore_job_id, $components, $source_options, $job_override );

			$this->apply_staging_actions( (array) ( $job['staging_actions'] ?? [] ), (string) ( $job['source_url'] ?? '' ) );

			$health = ( new PostMigrationHealthChecker() )->run();

			// Re-read: the DB was just replaced, so write the terminal state fresh.
			$job                = is_array( \get_option( $job_option, null ) ) ? \get_option( $job_option ) : $job;
			$job['status']      = 'restored';
			$job['health']      = $health;
			$job['restored_at'] = \time();
			\update_option( $job_option, $job, false );

			// Migration-receive is always initiated by an admin pairing this site as a
			// destination -- no automatic-rollback-style path exists here to exclude
			// (see RestoreAjaxHandler::run_restore_engine_safely() for the restore side).
			\do_action( 'backupridge_migration_restore_completed', $migration_id );

			// Single-use contract: burn the key now that the restore has landed,
			// so a leaked key cannot authorize a second full-site-overwrite push.
			// Deliberately after the 'restored' write, not before: a failure
			// between burn() and here would otherwise strand the source with a
			// dead key and no way to retry.
			MigrationKeyManager::burn();

			// Staged archives (full-site DB dump incl. password hashes, plus files) are no
			// longer needed once the restore has landed; leaving them in place indefinitely
			// is both a disk-space leak and an unbounded extension of #933's exposure window.
			// The restore_failed path is left for MigrationReceiver::purge_stale_jobs() to
			// sweep after a grace period so a failed restore's archives stay available for
			// support debugging in the meantime (#934).
			foreach ( $archives as $path ) {
				if ( \file_exists( $path ) ) {
					\wp_delete_file( $path );
				}
			}
		} catch ( \Throwable $e ) {
			$job                  = is_array( \get_option( $job_option, null ) ) ? \get_option( $job_option ) : $job;
			$job['status']        = 'restore_failed';
			$job['restore_error'] = $e->getMessage();
			\update_option( $job_option, $job, false );
		} finally {
			\delete_transient( $lock_key );
		}
	}

	/**
	 * Apply requested staging actions after a successful staging restore.
	 *
	 * Always discourages search engines on staging mode; the remaining
	 * actions follow the flags the source sent with the handshake/finalize.
	 *
	 * @param array<int, string> $actions    Action keys from the source wizard.
	 * @param string             $source_url Source site URL (for the tagline prefix context).
	 * @return void
	 */
	private function apply_staging_actions( array $actions, string $source_url ): void {
		if ( empty( $actions ) ) {
			return;
		}

		// Staging clones must never be indexed, regardless of checkbox choices.
		\update_option( 'blog_public', 0 );
		\set_transient( 'backupridge_is_staging_environment', [ 'source_url' => $source_url, 'cloned_at' => \time() ], 0 );

		if ( in_array( 'prefix_blogdescription', $actions, true ) ) {
			$tagline = (string) \get_option( 'blogdescription', '' );
			if ( 0 !== strpos( $tagline, '[STAGING]' ) ) {
				\update_option( 'blogdescription', trim( '[STAGING] ' . $tagline ) );
			}
		}

		if ( in_array( 'disable_scheduled_backups', $actions, true ) ) {
			$settings = \get_option( 'backupridge_settings', [] );
			if ( is_array( $settings ) ) {
				$settings['schedule_enabled'] = false;
				\update_option( 'backupridge_settings', $settings );
			}
		}

		if ( in_array( 'disable_email_plugins', $actions, true ) && \function_exists( 'deactivate_plugins' ) ) {
			\deactivate_plugins( self::EMAIL_PLUGIN_SLUGS, true );
		}
	}

	/**
	 * Build a RestoreEngine with the standard dependency set.
	 *
	 * Mirrors the construction used by the CLI restore command.
	 *
	 * @return RestoreEngine
	 */
	private function create_restore_engine(): RestoreEngine {
		$backupridge_dir = \function_exists( 'backupridge_get_uploads_basedir' )
			? \backupridge_get_uploads_basedir()
			: \wp_upload_dir()['basedir'] . '/backupridge';

		$task_manager = new TaskManager();
		$settings     = new SettingsManager();
		$log_manager  = new LogManager( $backupridge_dir . '/logs' );
		$lock_manager = new LockManager( $backupridge_dir . '/locks' );

		$clock          = new SystemClock();
		$timeout        = new TimeoutManager( $clock );
		$resumption     = new ResumptionManager( $clock, $timeout, $lock_manager, false );
		$status_manager = new StatusManager( $log_manager );
		$table_prefix   = $GLOBALS['wpdb']->prefix;
		$db_creds       = [
			'host'     => \defined( 'DB_HOST' ) ? \DB_HOST : 'localhost',
			'user'     => \defined( 'DB_USER' ) ? \DB_USER : '',
			'password' => \defined( 'DB_PASSWORD' ) ? \DB_PASSWORD : '',
			'name'     => \defined( 'DB_NAME' ) ? \DB_NAME : '',
		];

		$mysqldump  = new MysqldumpHandler( $db_creds, null, null, null, null, [], $table_prefix );
		$all        = $settings->get_all();
		$db_chunk   = \max( 1, (int) ( $all['db_chunk_size'] ?? 10000 ) );
		$db_buffer  = \max( 1, (int) ( $all['db_insert_buffer_kb'] ?? 50 ) );
		$php_export = new PhpExportHandler( $resumption, $db_chunk, $db_buffer, null, $table_prefix, null, null, [], [], $log_manager );
		$db_backup  = new DatabaseBackup( $mysqldump, $php_export, $status_manager );

		return new RestoreEngine( $task_manager, $db_backup, $log_manager, $lock_manager, $backupridge_dir, null );
	}
}
