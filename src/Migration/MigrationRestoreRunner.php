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
use BackupRidge\Core\JobQueueManager;
use BackupRidge\Core\Plugin;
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
 * When the source asked for a restore point (`pre_snapshot`, #323), the run is
 * two-stage: `restore_pending` requests a `pre_migration` backup of the components
 * about to be overwritten and parks the job in `snapshotting`; once that backup
 * completes (its status-change hook reschedules this cron event, and every status
 * poll re-checks), the restore proceeds. If the snapshot fails, the restore never
 * starts -- nothing is overwritten without the restore point the source promised.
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
		\add_action( 'backupridge_backup_status_changed', [ self::class, 'on_backup_status_changed' ], 10, 3 );
	}

	/**
	 * Job queue manager used to request the pre-migration snapshot; null = Plugin's shared one.
	 *
	 * @var JobQueueManager|null
	 */
	private $job_queue_manager;

	/**
	 * Task manager used to read the snapshot job's state.
	 *
	 * @var TaskManager
	 */
	private $task_manager;

	/**
	 * Constructor.
	 *
	 * @param JobQueueManager|null $job_queue_manager Optional; defaults to Plugin::get_job_queue_manager() at use.
	 * @param TaskManager|null     $task_manager      Optional; defaults to a new TaskManager.
	 */
	public function __construct( ?JobQueueManager $job_queue_manager = null, ?TaskManager $task_manager = null ) {
		$this->job_queue_manager = $job_queue_manager;
		$this->task_manager      = $task_manager ?? new TaskManager();
	}

	/**
	 * Resume a migration as soon as its pre-migration snapshot reaches a terminal state.
	 *
	 * Hooked to `backupridge_backup_status_changed`. Schedules (rather than runs) the
	 * restore: this fires inside the snapshot's own BackupEngine request, whose
	 * post-completion work must not race a database replace.
	 *
	 * @param string $job_id     Backup job ID.
	 * @param string $old_status Previous status.
	 * @param string $new_status New status.
	 * @return void
	 */
	public static function on_backup_status_changed( $job_id, $old_status, $new_status ): void {
		unset( $old_status );
		if ( ! in_array( (string) $new_status, [ 'complete', 'complete_with_warnings', 'failed', 'aborted' ], true ) ) {
			return;
		}

		$job = ( new TaskManager() )->get_job( (string) $job_id );
		if ( null === $job || ! PreMigrationSnapshot::is_snapshot_job( $job ) ) {
			return;
		}
		$migration_id = (string) ( $job['migration_metadata']['migration_id'] ?? '' );
		if ( ! MigrationReceiver::is_valid_migration_id( $migration_id ) ) {
			return;
		}

		if ( ! \wp_next_scheduled( self::CRON_HOOK, [ $migration_id ] ) ) {
			\wp_schedule_single_event( time(), self::CRON_HOOK, [ $migration_id ] );
		}
	}

	/**
	 * Execute the restore for a received push migration.
	 *
	 * Idempotent: only proceeds from the 'restore_pending' or 'snapshotting'
	 * states, guarded by a transient lock so the cron event and the status-endpoint
	 * fallback cannot both run it.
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
		if ( ! is_array( $job ) ) {
			return;
		}
		$state = (string) ( $job['status'] ?? '' );
		if ( 'restore_pending' !== $state && 'snapshotting' !== $state ) {
			return;
		}

		$lock_key = 'backupridge_lock_migrestore_' . $migration_id;
		if ( false !== \get_transient( $lock_key ) ) {
			return;
		}
		\set_transient( $lock_key, \time(), 30 * MINUTE_IN_SECONDS );

		try {
			if ( 'restore_pending' === $state && ! empty( $job['pre_snapshot'] ) ) {
				$this->start_snapshot( $migration_id, $job );
				return;
			}
			if ( 'snapshotting' === $state ) {
				$restore_point = $this->resolve_snapshot( $job );
				if ( null === $restore_point ) {
					return; // Snapshot still queued/running; the next poll or completion hook resumes.
				}
				$job['restore_point'] = $restore_point;
			}

			\ignore_user_abort( true );
			if ( \function_exists( 'set_time_limit' ) ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional: destination restore must not be cut short mid-import.
				@\set_time_limit( 0 );
			}

			$job['status'] = 'restoring';
			\update_option( $job_option, $job, false );

			$archives = [];
			foreach ( (array) ( $job['restore_archives'] ?? [] ) as $path ) {
				if ( is_string( $path ) && is_readable( $path ) ) {
					$archives[] = $path;
				}
			}
			if ( empty( $archives ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
				throw new \RuntimeException( \__( 'No readable migration archives found to restore.', 'backupridge' ) );
			}

			$valid_keys = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
			$components = $this->restore_components( $job );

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
			$restore_point      = $job['restore_point'] ?? null;
			$job                = is_array( \get_option( $job_option, null ) ) ? \get_option( $job_option ) : $job;
			$job['status']      = 'restored';
			$job['health']      = $health;
			$job['restored_at'] = \time();
			if ( null !== $restore_point ) {
				$job['restore_point'] = $restore_point;
			}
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
	 * Request the pre-migration restore point and park the job in `snapshotting`.
	 *
	 * @param string               $migration_id Receiver migration ID.
	 * @param array<string, mixed> $job          Receiver job (status restore_pending).
	 * @return void
	 * @throws \RuntimeException When the snapshot cannot be requested (recorded as restore_failed by run()).
	 */
	private function start_snapshot( string $migration_id, array $job ): void {
		$job_queue_manager = $this->job_queue_manager ?? Plugin::get_job_queue_manager();
		if ( null === $job_queue_manager ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new \RuntimeException( \__( 'Could not start the pre-migration restore point on the destination. Nothing was overwritten. Try again, or push without a restore point.', 'backupridge' ) );
		}

		$result = $job_queue_manager->request_backup(
			PreMigrationSnapshot::build_job_data(
				$migration_id,
				(string) ( $job['source_url'] ?? '' ),
				$this->restore_components( $job )
			)
		);

		$snapshot_job_id = (string) ( $result['job']['id'] ?? '' );
		if ( '' === $snapshot_job_id && 'rejected' === $result['action'] ) {
			// An identical pre_migration backup is already running (a retried finalize): wait on it.
			$snapshot_job_id = (string) ( $result['existing_job_id'] ?? '' );
		}
		if ( '' === $snapshot_job_id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new \RuntimeException( \__( 'Could not start the pre-migration restore point on the destination. Nothing was overwritten. Try again, or push without a restore point.', 'backupridge' ) );
		}

		$job['status']                = 'snapshotting';
		$job['snapshot_job_id']       = $snapshot_job_id;
		$job['snapshot_requested_at'] = time();
		\update_option( 'backupridge_migration_job_' . $migration_id, $job, false );
	}

	/**
	 * Check the pre-migration snapshot job.
	 *
	 * @param array<string, mixed> $job Receiver job (status snapshotting).
	 * @return array<string, mixed>|null Restore-point descriptor when complete; null while still running.
	 * @throws \RuntimeException When the snapshot failed, was aborted, or vanished.
	 */
	private function resolve_snapshot( array $job ): ?array {
		$snapshot_job_id = (string) ( $job['snapshot_job_id'] ?? '' );
		$snapshot        = '' !== $snapshot_job_id ? $this->task_manager->get_job( $snapshot_job_id ) : null;
		$status          = null !== $snapshot ? (string) ( $snapshot['status'] ?? '' ) : 'missing';

		if ( 'complete' === $status || 'complete_with_warnings' === $status ) {
			return [
				'job_id'     => $snapshot_job_id,
				'created_at' => (int) ( $snapshot['backup_start_time'] ?? $snapshot['created_at'] ?? time() ),
				'components' => array_keys( array_filter( (array) ( $snapshot['backup_components'] ?? [] ) ) ),
			];
		}
		if ( in_array( $status, [ 'queued', 'pending', 'running' ], true ) ) {
			return null;
		}

		$error   = (string) ( $snapshot['error_message'] ?? '' );
		$message = '' !== $error
			/* translators: %s: backup error message */
			? sprintf( \__( 'The pre-migration restore point on the destination failed, so nothing was overwritten: %s', 'backupridge' ), $error )
			: \__( 'The pre-migration restore point on the destination failed, so nothing was overwritten. Check Backup History on the destination, then try again or push without a restore point.', 'backupridge' );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
		throw new \RuntimeException( $message );
	}

	/**
	 * Components the restore will overwrite, validated, with the historical default.
	 *
	 * @param array<string, mixed> $job Receiver job.
	 * @return string[]
	 */
	private function restore_components( array $job ): array {
		$valid_keys = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
		$components = array_values( array_intersect( array_map( 'strval', (array) ( $job['restore_components'] ?? [] ) ), $valid_keys ) );
		return empty( $components ) ? [ 'database', 'themes', 'plugins', 'uploads', 'wp_content_other' ] : $components;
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
		// The plugin's own dir under uploads, like every other LockManager caller: the uploads
		// root has no locks/ dir on a real site, so the restore lock could never be taken.
		$uploads_basedir = \function_exists( 'backupridge_get_uploads_basedir' )
			? \backupridge_get_uploads_basedir()
			: \wp_upload_dir()['basedir'];
		$backupridge_dir = $uploads_basedir . '/backupridge';
		\wp_mkdir_p( $backupridge_dir . '/logs' );
		\wp_mkdir_p( $backupridge_dir . '/locks' );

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
