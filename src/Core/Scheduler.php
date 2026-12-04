<?php
/**
 * Scheduler - WordPress cron scheduling for backups
 *
 * Manages WP-Cron events for scheduled backups, resumption, monitoring,
 * cleanup, and health checks.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Core;

use Cron\CronExpression;
use BackupRidge\Admin\SettingsManager;
use BackupRidge\Core\BackupEngine;
use BackupRidge\Core\TaskManager;
use BackupRidge\Progress\LogManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Retention\RetentionPolicy;
use BackupRidge\Storage\AbstractProvider;
use BackupRidge\Storage\ParallelUploadCoordinator;
use BackupRidge\Storage\RetentionDeleteFailureMessage;
use BackupRidge\Utils\HostPerformanceProfile;
use BackupRidge\Utils\KillForensics;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\ProgressFingerprint;
use BackupRidge\Utils\ResumptionManager;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Cron log and temp file cleanup require direct unlink/rmdir.

/**
 * Scheduler class
 *
 *
 * @since 1.0.0
 */
class Scheduler {

	/**
	 * Backup engine instance
	 *
	 * @var BackupEngine
	 */
	private BackupEngine $engine;

	/**
	 * Task manager instance
	 *
	 * @var TaskManager
	 */
	private TaskManager $task_manager;

	/**
	 * Destinations whose remote delete already failed during this Scheduler instance's lifetime
	 * (one request/pass), keyed by provider ID, so later records skip the retry (#1422). The
	 * value is the provider's error (raw, '' when unknown), so later records report it too (#1525).
	 *
	 * @var array<string, string>
	 */
	private array $remote_delete_failed_destinations = [];

	/**
	 * Failures of this pass grouped by outcome and destination, so one notice can say "3 backups"
	 * instead of naming only the last one (#1525). `kind` => provider ID => aggregate.
	 *
	 * @var array<string, array<string, array{backups: array<string, string>, since: int, days: int, reason: string}>>
	 */
	private array $remote_delete_pass = [
		RetentionDeleteFailureMessage::KIND_DEFERRED => [],
		RetentionDeleteFailureMessage::KIND_GAVE_UP  => [],
	];

	/**
	 * Record pools ('' or a schedule id) whose pass hit the deletion cap during this Scheduler
	 * instance's lifetime (one request). They are not evaluated again until the next request,
	 * so one backup or one daily cron deletes at most half of a pool, and the job log's
	 * "deferred to the next pass" is true (#1558): the post-completion tail and the daily cron
	 * both fire `backupridge_retention_enforced`, which runs cleanup_old_backups() again.
	 *
	 * @var array<string, true>
	 */
	private array $capped_record_scopes = [];

	/**
	 * How long a pruned job is kept while its remote copies cannot be deleted before the prune
	 * proceeds anyway (#1422). Filterable via `backupridge_remote_delete_give_up_seconds`.
	 *
	 * @var int
	 */
	private const REMOTE_DELETE_GIVE_UP_SECONDS = 30 * \DAY_IN_SECONDS;

	/**
	 * Constructor
	 *
	 * @param BackupEngine $engine       Backup engine instance.
	 * @param TaskManager  $task_manager Task manager instance.
	 */
	public function __construct( BackupEngine $engine, TaskManager $task_manager ) {
		$this->engine       = $engine;
		$this->task_manager = $task_manager;
	}

	/**
	 * Remove ALL backupridge_backup_resume cron events for a given job, regardless of resumption_count.
	 *
	 * Unlike wp_clear_scheduled_hook which requires exact arg matching, this iterates
	 * the cron array and removes every event whose first arg matches the job ID.
	 *
	 * @since 1.6.0
	 *
	 * @param string $job_id Job ID to clear events for.
	 * @return void
	 */
	public static function clear_all_resume_events( string $job_id ): void {
		if ( ! \function_exists( '_get_cron_array' ) || ! \function_exists( '_set_cron_array' ) ) {
			return;
		}

		$cron = \_get_cron_array();
		if ( ! \is_array( $cron ) ) {
			return;
		}

		$changed = false;
		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! isset( $hooks['backupridge_backup_resume'] ) ) {
				continue;
			}
			foreach ( $hooks['backupridge_backup_resume'] as $hash => $event ) {
				$args = $event['args'] ?? [];
				if ( isset( $args[0] ) && $args[0] === $job_id ) {
					unset( $cron[ $timestamp ]['backupridge_backup_resume'][ $hash ] );
					$changed = true;
					if ( empty( $cron[ $timestamp ]['backupridge_backup_resume'] ) ) {
						unset( $cron[ $timestamp ]['backupridge_backup_resume'] );
					}
					if ( empty( $cron[ $timestamp ] ) ) {
						unset( $cron[ $timestamp ] );
					}
				}
			}
		}

		if ( $changed ) {
			\_set_cron_array( $cron );
		}
	}

	/**
	 * Timestamp of the latest backupridge_backup_resume event for a job, whatever its
	 * resumption number (same arg matching as clear_all_resume_events()).
	 *
	 * @since 1.47.0
	 *
	 * @param string $job_id Job ID.
	 * @return int|null Unix timestamp, or null when no resume event is scheduled.
	 */
	public static function latest_resume_event_time( string $job_id ): ?int {
		if ( ! \function_exists( '_get_cron_array' ) ) {
			return null;
		}

		$cron = \_get_cron_array();
		if ( ! \is_array( $cron ) ) {
			return null;
		}

		$latest = null;
		foreach ( $cron as $timestamp => $hooks ) {
			foreach ( $hooks['backupridge_backup_resume'] ?? [] as $event ) {
				$args = $event['args'] ?? [];
				if ( isset( $args[0] ) && $args[0] === $job_id ) {
					$latest = \max( (int) $latest, (int) $timestamp );
				}
			}
		}

		return $latest;
	}

	/**
	 * Get the task manager instance.
	 *
	 * @since 1.0.0
	 *
	 * @return TaskManager Task manager instance.
	 */
	public function get_task_manager(): TaskManager {
		return $this->task_manager;
	}

	/** Maximum watchdog reschedule retries before marking a running job as failed. */
	private const WATCHDOG_MAX_RETRIES = 15;

	/**
	 * Factor applied to resume_interval the first time the watchdog observes a slice
	 * that ended without a voluntary hand-off (#473). ResumptionManager::adjust_interval()
	 * only ever grows the interval, and only from a clean stop that reaches
	 * schedule_resumption() -- a slice the host kills mid-run never reaches that code, so
	 * on a host whose real limit is below what ini_get('max_execution_time') reports the
	 * interval would otherwise never come back down and keeps re-losing slices to the
	 * same kill window.
	 */
	private const KILL_INTERVAL_SHRINK_FACTOR = 0.6;

	/**
	 * Minimum grace period (seconds) granted to a job in the archive-finalize step.
	 *
	 * The final embed-database + ZipArchive::close() can run well past the lock window
	 * on a slow host without refreshing the heartbeat. While the worker advertises that
	 * it is finalizing (option backupridge_finalizing_<job_id>), the watchdog must not
	 * declare it dead and double-dispatch a duplicate resumption (#278). The effective
	 * grace is the larger of this floor and the host's maximum slice budget
	 * (resume_interval_max) so it covers a finalize that legitimately ran for a full
	 * slice on a slow-host profile; it is filterable via the
	 * 'backupridge_watchdog_finalize_grace' hook. Bounded so a genuinely dead finalize
	 * is still recovered (finalize is idempotent — #280).
	 */
	private const WATCHDOG_FINALIZE_GRACE = 600;

	/**
	 * Floor (seconds) for the watchdog's general staleness expectations (the "is this
	 * lock/heartbeat too old to be alive" window and the "has this job's updated_at gone
	 * quiet too long" idle threshold). Matches the pre-#1360 fixed constants so a job at
	 * the default 60s resume_interval keeps its existing prompt dead-slice detection.
	 */
	private const WATCHDOG_WINDOW_FLOOR = 120;

	/**
	 * Extra grace (seconds) added on top of a job's own resume_interval when sizing the
	 * watchdog's staleness expectations (#1360).
	 *
	 * A fixed staleness window cannot survive an adaptive resume_interval that legitimately
	 * grows toward resume_interval_max (900s) on a slow host: run 87 (#680) showed the
	 * watchdog killing slices that were 1-2 minutes into a 900s budget, on a metronomic
	 * 5-minute cadence matching its own fixed window rather than anything the host actually
	 * did. The same slow-host conditions that grow resume_interval also stretch the gaps
	 * between activity/lock-heartbeat touches (record_activity() only fires per
	 * file/table, not on a timer), so the watchdog must expect at least "this slice's own
	 * budget, plus a grace period" of silence before treating it as stale.
	 */
	private const WATCHDOG_INTERVAL_GRACE = 60;

	/**
	 * Floor (seconds) for the watchdog's tolerance of an already-scheduled resumption
	 * event that has not fired yet. Unrelated to slice length -- this only covers cron
	 * dispatch drift -- so it scales far more mildly than the staleness window.
	 */
	private const WATCHDOG_PAST_DUE_FLOOR = 45;

	/**
	 * Fallback resume_interval (seconds) for a job record missing the field entirely.
	 * Matches SettingsManager's resume_interval_initial default; should not occur in
	 * practice since every job is created with the field set.
	 */
	private const DEFAULT_RESUME_INTERVAL = 60;

	/**
	 * Default age (seconds, 12h) after which an unclaimed job temp directory is swept.
	 *
	 * Deliberately independent of `log_retention_days`: that knob governs diagnostics, and
	 * an operator raising it to keep logs around while debugging a slow host must not
	 * silently extend how long GB-scale archive debris survives (#605). Twelve hours is
	 * comfortably longer than any single job run observed on the slowest hosts, and the
	 * sweep additionally refuses to touch a directory claimed by a live job. Filterable via
	 * 'backupridge_orphaned_temp_dir_max_age'; 0 disables the sweep.
	 */
	public const ORPHANED_TEMP_DIR_MAX_AGE = 43200;

	/**
	 * Get the BUR base directory (backups, logs, locks, tmp).
	 *
	 * @since 1.0.0
	 *
	 * @return string Full path to wp-content/backupridge (or configured default).
	 */
	private function get_backupridge_dir(): string {
		if ( \function_exists( 'backupridge_get_default_local_backup_path' ) ) {
			$dir = \backupridge_get_default_local_backup_path();
			if ( '' !== $dir ) {
				return $dir;
			}
		}
		if ( \function_exists( 'backupridge_get_uploads_basedir' ) ) {
			$basedir = \backupridge_get_uploads_basedir();
			if ( '' !== $basedir ) {
				return $basedir . '/backupridge';
			}
		}
		return '';
	}

	/**
	 * Register custom cron intervals (static, called from entry point).
	 *
	 *
	 * @param array<string, array<string, int|string>> $schedules Existing cron schedules.
	 * @return array<string, array<string, int|string>> Modified schedules array.
	 */
	public static function register_intervals( array $schedules ): array {
		// backupridge_1min (60 s) is used exclusively by the backup watchdog and progress monitor.
		// Backup jobs can run for hours on large sites; without a 1-minute poll the watchdog cannot
		// detect a PHP-timeout mid-backup quickly enough to reschedule resumption before the site
		// appears stuck. No 1-minute events are scheduled during idle (non-backup) periods.
		$custom = [
			'backupridge_1min'        => [
				'interval' => 60,
				'display'  => __( 'Every minute (BackupRidge watchdog -- active during backups only)', 'backupridge' ),
			],
			'backupridge_2min'        => [
				'interval' => 120,
				'display'  => __( 'Every 2 minutes', 'backupridge' ),
			],
			'backupridge_hourly'      => [
				'interval' => 3600,
				'display'  => __( 'Every hour', 'backupridge' ),
			],
			'backupridge_2hours'      => [
				'interval' => 7200,
				'display'  => __( 'Every 2 hours', 'backupridge' ),
			],
			'backupridge_4hours'      => [
				'interval' => 14400,
				'display'  => __( 'Every 4 hours', 'backupridge' ),
			],
			'backupridge_6hours'      => [
				'interval' => 21600,
				'display'  => __( 'Every 6 hours', 'backupridge' ),
			],
			'backupridge_8hours'      => [
				'interval' => 28800,
				'display'  => __( 'Every 8 hours', 'backupridge' ),
			],
			'backupridge_12hours'     => [
				'interval' => 43200,
				'display'  => __( 'Every 12 hours', 'backupridge' ),
			],
			'backupridge_daily'       => [
				'interval' => 86400,
				'display'  => __( 'Daily', 'backupridge' ),
			],
			'backupridge_weekly'      => [
				'interval' => 604800,
				'display'  => __( 'Weekly', 'backupridge' ),
			],
			'backupridge_fortnightly' => [
				'interval' => 1209600,
				'display'  => __( 'Fortnightly', 'backupridge' ),
			],
			'backupridge_monthly'     => [
				'interval' => 2592000,
				'display'  => __( 'Monthly', 'backupridge' ),
			],
		];

		foreach ( $custom as $key => $def ) {
			if ( ! isset( $schedules[ $key ] ) ) {
				$schedules[ $key ] = $def;
			}
		}

		return $schedules;
	}

	/**
	 * Register all WP-Cron hooks.
	 *
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Register custom intervals early so WP-Cron can reschedule backupridge_backup_watchdog (backupridge_1min) and other events.
		\add_filter( 'cron_schedules', [ self::class, 'register_intervals' ], 30 );
		\add_action( 'backupridge_main_backup', [ $this, 'execute_backup' ] );
		\add_action( 'backupridge_backup_resume', [ $this, 'resume_backup' ], 10, 2 );
		\add_action( 'backupridge_backup_monitor', [ $this, 'monitor_backup' ], 10, 1 );
		\add_action( \BackupRidge\Storage\ParallelUploadCoordinator::WORKER_CRON_HOOK, [ $this, 'run_upload_worker' ], 10, 2 );
		\add_action( 'backupridge_backup_watchdog', [ $this, 'run_watchdog' ] );
		\add_action( 'backupridge_cleanup', [ $this, 'cleanup_old_backups' ], 10, 0 );
		\add_action( 'backupridge_cleanup', [ $this, 'cleanup_pre_update_snapshots' ] );
		\add_action( 'backupridge_cleanup', [ $this, 'cleanup_pre_migration_snapshots' ] );
		\add_action( 'backupridge_cleanup', [ $this, 'purge_old_failed_jobs' ] );
		\add_action( 'backupridge_cleanup', [ $this, 'purge_orphaned_temp_dirs' ] );
		// Measure (never delete) backups left in the pre-1.23.13 wp-content/backupridge (#1558).
		\add_action( 'backupridge_cleanup', [ \BackupRidge\Storage\LegacyStorageDetector::class, 'run_daily_scan' ], 20, 0 );
		// Trimming the pre-update snapshot bucket right after one finalizes is NOT wired via
		// the backupridge_backup_finalized hook: that fires from inside
		// BackupEngine::phase_finalize(), before the job's own status is persisted as
		// complete, so cleanup_pre_update_snapshots()'s list_jobs() re-query never counted the
		// job that had just triggered it -- the bucket steady-stated at N+1 instead of
		// converging to keep-last-N (#867). BackupEngine::run() now calls
		// maybe_cleanup_pre_update_snapshots() directly, right after transition_status()
		// persists the final status (see cleanup_old_backups() call at the same site, moved
		// there for the identical reason in #409). The daily backupridge_cleanup pass above
		// remains a correct backstop and needs no change.
		// Fired by BackupEngine at the start of a run: the ideal moment to notice dead weight
		// in the directory the job is about to write several GB into (#605).
		\add_action( 'backupridge_sweep_orphaned_temp_dirs', [ $this, 'purge_orphaned_temp_dirs' ] );
		\add_action( 'backupridge_retention_enforced', [ $this, 'cleanup_old_backups' ], 10, 0 );
		\add_action( 'backupridge_health_check', [ $this, 'health_check' ] );
		\add_filter( 'cron_request', [ $this, 'allow_cron_spawn_to_complete' ], 10, 2 );
	}

	/**
	 * Execute a scheduled backup (backupridge_main_backup fires).
	 *
	 *
	 * @return void
	 */
	public function execute_backup(): void {
		try {
			if ( Plugin::is_install_upgrade_cooldown_active() ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( 'BackupRidge: skipping scheduled backup (install/upgrade cooldown active).' );
				}
				return;
			}

			$settings = \get_option( 'backupridge_settings', [] );

			// Ensure the event is rescheduled for next run (WordPress should do this automatically,
			// but we ensure it happens in case of issues with custom intervals).
			// Check if next scheduled run exists; if not, reschedule it.
			if ( ! \wp_next_scheduled( 'backupridge_main_backup' ) && ! empty( $settings['schedule_enabled'] ) ) {
				$this->recover_missing_main_backup_schedule( $settings );
			}

			// Map schedule_backup_type to backup_components.
			$backup_type = $settings['schedule_backup_type'] ?? 'files+db';
			$components  = $this->map_backup_type_to_components( $backup_type, $settings );

			$job_data = [
				'type'                => 'scheduled',
				'backup_components'   => $components,
				'remote_destinations' => $this->get_scheduled_destinations( $settings ),
			];

			$jqm = \BackupRidge\Core\Plugin::get_job_queue_manager();
			if ( null !== $jqm ) {
				$result = $jqm->request_backup( $job_data, [ 'scheduled_for' => \time() ] );
				if ( null === $result['job'] ) {
					return;
				}
				return;
			}

			$job = $this->task_manager->create_job( array_merge( $job_data, [ 'status' => 'pending' ] ) );
			$this->schedule_monitor( $job['id'] );
			$this->start_backup_async( $job['id'] );
		} finally {
			$this->schedule_next_main_backup_cron_if_needed();
		}
	}

	/**
	 * Run a scheduled backup with given config (used by Advanced Scheduler).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config Must contain backup_components and remote_destinations.
	 * @return array<string, mixed>|null Job data or null on failure.
	 */
	public function run_scheduled_backup( array $config ): ?array {
		if ( Plugin::is_install_upgrade_cooldown_active() ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'BackupRidge: skipping advanced scheduled backup (install/upgrade cooldown active).' );
			}
			return null;
		}

		$components = $config['backup_components'] ?? [];
		$dests      = $config['remote_destinations'] ?? [ 'local' ];
		if ( empty( $components ) ) {
			$settings    = \get_option( 'backupridge_settings', [] );
			$backup_type = $config['backup_type'] ?? 'files+db';
			$components  = $this->map_backup_type_to_components( $backup_type, $settings );
		}
		$job_data = [
			'type'                => 'scheduled',
			'backup_components'   => $components,
			'remote_destinations' => is_array( $dests ) ? $dests : [ 'local' ],
		];
		if ( isset( $config['schedule_id'] ) ) {
			$job_data['schedule_id'] = $config['schedule_id'];
		}
		if ( ! empty( $config['settings_snapshot'] ) && is_array( $config['settings_snapshot'] ) ) {
			$job_data['settings_snapshot'] = $config['settings_snapshot'];
		}

		$settings = \array_merge( \BackupRidge\Admin\SettingsManager::get_defaults(), \get_option( 'backupridge_settings', [] ) );
		$window   = \max( 1, (int) ( $settings['overlap_detection_window'] ?? 30 ) );
		$active   = $this->task_manager->get_active_jobs_updated_within( $window );
		if ( ! empty( $active ) ) {
			return null;
		}

		$jqm = \BackupRidge\Core\Plugin::get_job_queue_manager();
		if ( null !== $jqm ) {
			$result = $jqm->request_backup( $job_data, [ 'scheduled_for' => \time() ] );
			return $result['job'];
		}

		$job = $this->task_manager->create_job( array_merge( $job_data, [ 'status' => 'pending' ] ) );
		$this->schedule_monitor( $job['id'] );
		$this->start_backup_async( $job['id'] );
		return $job;
	}

	/**
	 * Start backup asynchronously via immediate resumption event
	 *
	 * This prevents WP-Cron from timing out during backup execution.
	 * Schedules resumption for immediate execution and triggers WP-Cron.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function start_backup_async( string $job_id ): void {
		// Schedule resumption event for immediate execution (no delay).
		\wp_schedule_single_event(
			\time(), // Immediate execution.
			'backupridge_backup_resume',
			[ $job_id, 0 ] // resumption_number = 0 for initial execution.
		);

		// Trigger WP-Cron spawn for immediate execution (non-blocking).
		// This ensures the resumption event fires right away.
		if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
			\spawn_cron();
		}
	}

	/**
	 * Resume a backup (backupridge_backup_resume fires).
	 *
	 *
	 * @param string $job_id            Job ID.
	 * @param int    $resumption_number Resumption number.
	 * @return void
	 */
	public function resume_backup( string $job_id, int $resumption_number ): void {
		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job ) {
			return;
		}

		$status = $job['status'] ?? 'unknown';
		$job_rc = (int) ( $job['resumption_count'] ?? 0 );

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'Scheduler resume_backup job=%s resumption_number=%d status=%s job_resumption_count=%d',
					$job_id,
					$resumption_number,
					$status,
					$job_rc
				)
			);
		}

		// For initial start (resumption_number = 0), accept 'pending' status.
		// For actual resumptions (resumption_number > 0), require 'running' status.
		if ( 0 === $resumption_number ) {
			if ( 'pending' !== $status && 'running' !== $status ) {
				$this->log_resumption_rejected( $job_id, $resumption_number, $status, 'invalid state for initial start' );
				return;
			}
		} else {
			if ( 'running' !== $status ) {
				// A job BackupEngine deliberately hard-failed (#472) carries this marker and
				// must never be resurrected, even if its resumption_count matches -- that
				// failure is final, unlike the reconciler case below.
				$hard_failed = false !== \get_transient( 'backupridge_hard_failed_' . $job_id );
				// Job was likely marked failed by the stale-job reconciler while waiting
				// for resumption. Attempt recovery: BackupEngine::execute() re-transitions it
				// to running once it holds the job lock. Transitioning here, before the lock,
				// let two concurrent deliveries of this event both write the job record, the
				// lost-update hazard behind #1504/#1506.
				if ( 'failed' === $status && ! $hard_failed && ( $job['resumption_count'] ?? 0 ) === $resumption_number ) {
					$this->log_resumption_rejected( $job_id, $resumption_number, $status, 'recovering stale-failed job' );
					// Extended idle window (10 min) so status poll does not re-fail immediately on flaky hosts.
					\set_transient( 'backupridge_recovered_at_' . $job_id, (string) \time(), 600 );
				} else {
					$reason = ( 'failed' === $status && $hard_failed ) ? 'hard-failed job, resumption not resurrected' : 'must be running for resumption';
					$this->log_resumption_rejected( $job_id, $resumption_number, $status, $reason );
					return;
				}
			}
			if ( $job_rc !== $resumption_number ) {
				$this->log_resumption_rejected(
					$job_id,
					$resumption_number,
					$status,
					'stale event (job count: ' . $job_rc . ')'
				);
				return;
			}
		}

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( \sprintf( 'Scheduler resume_backup job=%s resumption_number=%d accepted, calling engine->execute', $job_id, $resumption_number ) );
		}

		// Clear stale-recovery marker and fingerprint so a future stall gets one recovery attempt.
		\delete_transient( 'backupridge_stale_recovery_attempted_' . $job_id );
		\delete_transient( 'backupridge_stale_recovery_fingerprint_' . $job_id );
		// Clear watchdog retry bookkeeping only when there is real evidence this job made
		// progress since the watchdog last restarted it (#1360) -- see
		// maybe_clear_watchdog_retry_state() for why an unconditional clear here breaks
		// down when this very resumption is itself a false-kill restart that gets killed
		// again moments later.
		self::maybe_clear_watchdog_retry_state( $job_id, $job );

		try {
			$this->engine->execute( $job_id );
		} catch ( \Throwable $e ) {
			// Do not mark job failed when the only error is failing to persist job state:
			// the backup may still be running and will resume; marking failed would show
			// "Backup Failed" while history still shows RUNNING.
			if ( $this->is_job_persist_failure( $e ) ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'BackupRidge: could not persist job state for %s (job left running): %s',
							$job_id,
							$e->getMessage()
						)
					);
				}
				return;
			}
			// Ensure job is marked failed on any unexpected error so the UI and history update (no silent failure).
			try {
				$this->task_manager->transition_status( $job_id, 'failed', $e->getMessage() );
			} catch ( \Throwable $persist_ex ) {
				// If options/DB are unwritable, persisting failed state can also throw; avoid Fatal and log both.
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'BackupRidge: could not persist failed status for job %s: %s',
							$job_id,
							$persist_ex->getMessage()
						)
					);
				}
			}
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'BackupRidge: resumption failed for job %s: %s in %s:%d',
						$job_id,
						$e->getMessage(),
						$e->getFile(),
						$e->getLine()
					)
				);
			}
		}
	}

	/**
	 * Whether the throwable is a job-option persist failure (could not save state; backup may still run).
	 *
	 * When we fail to persist backupridge_job_*, we must not mark the job failed so the UI stays consistent
	 * and the backup can continue on next resumption.
	 *
	 * @since 1.0.0
	 *
	 * @param \Throwable $e Caught exception.
	 * @return bool True if this is a "Failed to persist option backupridge_job_..." failure.
	 */
	private function is_job_persist_failure( \Throwable $e ): bool {
		$msg = $e->getMessage();
		return ( $e instanceof \RuntimeException )
			&& \str_contains( $msg, 'Failed to persist option' )
			&& \str_contains( $msg, 'backupridge_job_' );
	}

	/**
	 * Log when a resumption is rejected for diagnostics.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id            Job ID.
	 * @param int    $resumption_number Resumption number.
	 * @param string $status            Current job status.
	 * @param string $reason            Rejection reason.
	 * @return void
	 */
	private function log_resumption_rejected( string $job_id, int $resumption_number, string $status, string $reason ): void {
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'Scheduler resume_backup REJECTED job=%s resumption_number=%d status=%s reason=%s',
					$job_id,
					$resumption_number,
					$status,
					$reason
				)
			);
		}
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'BackupRidge: resumption #%d rejected for job %s (status: %s): %s',
					$resumption_number,
					$job_id,
					$status,
					$reason
				)
			);
		}
	}

	/**
	 * Run one parallel upload worker (cron fallback for the worker self-call, #272).
	 *
	 * Hosts that block loopback POSTs get their workers started from cron instead. Arriving here
	 * while the loopback-started worker is still running is harmless: the second process cannot
	 * take the destination lock and returns immediately.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id      Job ID.
	 * @param string $destination Destination (provider) ID.
	 * @return void
	 */
	public function run_upload_worker( string $job_id, string $destination ): void {
		$worker = \BackupRidge\Storage\UploadWorker::create();
		if ( null === $worker ) {
			return;
		}

		$worker->run( $job_id, $destination );
	}

	/**
	 * Monitor a backup for staleness (backupridge_backup_monitor fires).
	 *
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function monitor_backup( string $job_id ): void {
		$job      = $this->task_manager->get_job( $job_id );
		$settings = \get_option( 'backupridge_settings', [] );

		if ( $job && 'pending' === $job['status'] ) {
			// Never started: nothing to resume, so a stale pending job is retired outright (#1377).
			if ( ! $this->create_stale_job_reaper()->reap_if_stale( $job ) ) {
				$this->schedule_monitor( $job_id );
			}
			return;
		}

		if ( ! $job || 'running' !== $job['status'] ) {
			return;
		}

		$stale_threshold = (int) ( $settings['stale_job_threshold'] ?? 900 );
		$time_since      = \time() - ( $job['updated_at'] ?? 0 );

		if ( $time_since > $stale_threshold ) {
			$log_manager = new LogManager( $this->get_backupridge_dir() . '/logs' );
			$log_manager->log(
				$job_id,
				'warning',
				sprintf(
					/* translators: %d: seconds since last update */
					\__( 'Backup job appears stuck (no activity for %d seconds).', 'backupridge' ),
					$time_since
				)
			);

			$recovery_transient    = 'backupridge_stale_recovery_attempted_' . $job_id;
			$fingerprint_transient = 'backupridge_stale_recovery_fingerprint_' . $job_id;
			if ( false !== \get_transient( $recovery_transient ) ) {
				// Check for progress via fingerprint (e.g. phase/checkpoint advanced without updated_at).
				$stored_fp     = \get_transient( $fingerprint_transient );
				$current_fp    = ProgressFingerprint::get( $job_id );
				$progress_made = ( \is_string( $stored_fp ) && $current_fp !== $stored_fp );
				if ( $progress_made ) {
					\delete_transient( $recovery_transient );
					\delete_transient( $fingerprint_transient );
					$this->schedule_monitor( $job_id );
					return;
				}
				// No progress — fail.
				$log_manager->log(
					$job_id,
					'error',
					\__( 'Job made no progress after recovery attempt. Marking as failed.', 'backupridge' )
				);
				$this->task_manager->transition_status(
					$job_id,
					'failed',
					\__( 'Job made no progress after recovery attempt.', 'backupridge' )
				);
				\delete_transient( $recovery_transient );
				\delete_transient( $fingerprint_transient );
				return;
			}

			// First time stale: schedule one recovery attempt and set transients.
			$resumption_count = (int) ( $job['resumption_count'] ?? 0 );
			$next             = $resumption_count + 1;
			\wp_schedule_single_event(
				\time() + 60,
				'backupridge_backup_resume',
				[ $job_id, $next ]
			);
			$job['resumption_count'] = $next;
			$this->task_manager->update_job( $job_id, $job );
			\set_transient( $recovery_transient, '1', 86400 );
			\set_transient( $fingerprint_transient, ProgressFingerprint::get( $job_id ), 86400 );

			$log_manager->log(
				$job_id,
				'info',
				sprintf(
					/* translators: %d: resumption attempt number */
					\__( 'Scheduling resumption attempt #%d.', 'backupridge' ),
					$next
				)
			);
		} else {
			// Still active; check again in 10 minutes.
			$this->schedule_monitor( $job_id );
		}
	}

	/**
	 * Build a StaleJobReaper over this scheduler's task manager and data directory.
	 *
	 * @since 1.47.0
	 *
	 * @return StaleJobReaper
	 */
	private function create_stale_job_reaper(): StaleJobReaper {
		$backupridge_dir = $this->get_backupridge_dir();

		return new StaleJobReaper(
			$this->task_manager,
			new LockManager( $backupridge_dir . '/locks' ),
			new LogManager( $backupridge_dir . '/logs' )
		);
	}

	/**
	 * Watchdog: detect running jobs with missed resumption and retry or mark failed.
	 *
	 * Runs every 2 minutes. For each running job with no active lock and a resumption
	 * that was due more than 60s ago, either re-schedules one immediate resumption attempt
	 * (and logs to backup log) or marks the job failed if a retry was already attempted.
	 *
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_watchdog(): void {
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			$schedules = \wp_get_schedules();
			\backupridge_debug_log(
				\sprintf(
					'Scheduler run_watchdog backupridge_1min in schedules=%s (needed for reschedule)',
					isset( $schedules['backupridge_1min'] ) ? 'yes' : 'no'
				)
			);
		}
		$result = $this->task_manager->list_jobs( 1, 500 );
		$jobs   = $result['jobs'] ?? [];

		// A job that never left `pending` (the start request died after answering) has no
		// lock, no resume event and no monitor of its own; retire it here once it is stale so
		// it stops holding the concurrency slot. drain_queue() then runs off the transition (#1377).
		$pending = array_filter( $jobs, fn( $j ) => 'pending' === ( $j['status'] ?? '' ) );
		if ( ! empty( $pending ) ) {
			$reaper = $this->create_stale_job_reaper();
			foreach ( $pending as $job ) {
				$reaper->reap_if_stale( $job );
			}
		}

		$running = array_filter( $jobs, fn( $j ) => 'running' === ( $j['status'] ?? '' ) );
		if ( empty( $running ) ) {
			$jqm = \BackupRidge\Core\Plugin::get_job_queue_manager();
			if ( null !== $jqm ) {
				$jqm->drain_queue();
			}
			return;
		}

		$backupridge_dir = $this->get_backupridge_dir();
		$lock_manager    = new LockManager( $backupridge_dir . '/locks' );
		$log_manager     = new LogManager( $backupridge_dir . '/logs' );

		foreach ( $running as $job ) {
			$job_id = $job['id'] ?? '';
			if ( '' === $job_id ) {
				continue;
			}

			// #1360: staleness expectations scale with this job's own adaptive
			// resume_interval instead of a fixed window -- a slice legitimately budgeted
			// 900s is not dead at 121s just because a fixed 120s constant says so.
			$watchdog_window = $this->watchdog_staleness_window( $job );
			$min_idle_sec    = $watchdog_window;
			$past_due_sec    = $this->watchdog_past_due_seconds( $job );

			if ( $lock_manager->is_lock_active( $job_id, $watchdog_window ) ) {
				continue;
			}

			// A worker in the archive-finalize step (embed DB + close) can run far past
			// the lock window without a heartbeat. While it advertises finalizing, leave
			// it alone rather than double-dispatching a duplicate resumption (#278). The
			// grace is bounded so a genuinely dead finalize is still recovered.
			$finalizing_at = (int) \get_option( 'backupridge_finalizing_' . $job_id, 0 );
			if ( $finalizing_at > 0 && ( \time() - $finalizing_at ) < $this->finalize_grace_seconds( $job_id ) ) {
				continue;
			}

			// A worker mid- add_file()/close() on a large archive part has no heartbeat call
			// (#403 sub-problem 2: ZipArchiveHandler never calls record_activity()), so the
			// lock/job-updated_at heartbeat can look stale for minutes while it is genuinely
			// alive. Treat recent writes anywhere in the job's own temp dir (archive parts,
			// .building files, DB dump) as an external activity signal — zero cost in the
			// worker's hot path since it only reads filesystem timestamps the worker already
			// touches by writing.
			if ( self::archive_temp_dir_recently_written( (string) ( $job['temp_dir'] ?? '' ), $watchdog_window ) ) {
				continue;
			}

			$time_since_update = \time() - (int) ( $job['updated_at'] ?? 0 );
			if ( $time_since_update < $min_idle_sec ) {
				continue;
			}

			$rc       = (int) ( $job['resumption_count'] ?? 0 );
			$next_run = \wp_next_scheduled( 'backupridge_backup_resume', [ $job_id, $rc ] );
			$pending  = $next_run && $next_run >= ( \time() - $past_due_sec );
			if ( $pending ) {
				continue;
			}

			// #1360: a stale lock/heartbeat only proves the owner has not touched them
			// recently, not that it is gone -- the same ambiguity PR#1298/#1304 resolved
			// for parallel upload workers by consulting real liveness evidence before
			// declaring a worker lost. Consult the lock's real owner-PID liveness and the
			// kill-forensics breadcrumb (#1219) the same way: every "looks lost" verdict is
			// logged with its evidence, whether or not it proceeds, so a future false-kill
			// is diagnosable from the job log alone. A verdict with no crash breadcrumb AND
			// a confirmed-alive owner is inconclusive -- log the suspicion and re-check on
			// the next tick rather than double-dispatching a slice that may simply be
			// running long between activity ticks.
			$owner_alive     = $lock_manager->is_owner_process_alive( $job_id );
			$raw_checkpoints = \get_option( 'backupridge_checkpoints_' . $job_id, [] );
			$forensics       = KillForensics::classify( \is_array( $raw_checkpoints ) ? $raw_checkpoints : [] );
			$has_breadcrumb  = ! empty( $forensics['available'] );
			$inconclusive    = ( true === $owner_alive ) && ! $has_breadcrumb;

			$this->log_watchdog_liveness_evidence(
				$log_manager,
				$job_id,
				$time_since_update,
				$watchdog_window,
				$owner_alive,
				$has_breadcrumb,
				! $inconclusive
			);

			if ( $inconclusive ) {
				continue;
			}

			// Serialize the retry-decision + dispatch below across concurrent run_watchdog()
			// invocations for this job (e.g. a WP-Cron tick overlapping an AJAX status-poll
			// trigger, both calling run_watchdog() around the same time). Without this, both
			// invocations can read the same "no pending event" state before either dispatches,
			// and both then dispatch — a retry storm (#403 sub-problem 1: 4-5 dispatches
			// observed within 5-90s in production logs). A miss here just means this job is
			// picked up on the very next watchdog tick, not skipped.
			$watchdog_dispatch_key = $job_id . '-watchdog-dispatch';
			if ( ! $lock_manager->acquire( $watchdog_dispatch_key, $watchdog_window ) ) {
				continue;
			}

			try {
				$retry_key          = 'backupridge_watchdog_retry_' . $job_id;
				$first_retry_key    = 'backupridge_watchdog_first_retry_' . $job_id;
				$first_retry_fp_key = 'backupridge_watchdog_first_retry_fingerprint_' . $job_id;
				$retry_count        = (int) \get_transient( $retry_key );

				if ( $retry_count >= self::WATCHDOG_MAX_RETRIES ) {
					$first_retry_at       = \get_transient( $first_retry_key );
					$first_retry_fp       = \get_transient( $first_retry_fp_key );
					$job_updated          = (int) ( $job['updated_at'] ?? 0 );
					$updated_advanced     = ( '' !== $first_retry_at && \is_numeric( $first_retry_at ) && $job_updated > (int) $first_retry_at );
					$current_fp           = ProgressFingerprint::get( $job_id );
					$fingerprint_advanced = ( \is_string( $first_retry_fp ) && $current_fp !== $first_retry_fp );
					$progress_made        = $updated_advanced || $fingerprint_advanced;
					if ( $progress_made ) {
						\delete_transient( $retry_key );
						\delete_transient( $first_retry_key );
						\delete_transient( $first_retry_fp_key );
						\wp_clear_scheduled_hook( 'backupridge_backup_resume', [ $job_id, $rc ] );
						\wp_schedule_single_event( \time(), 'backupridge_backup_resume', [ $job_id, $rc ] );
						if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
							\spawn_cron();
						}
						$log_manager->log(
							$job_id,
							'info',
							\__( 'Watchdog: progress detected; retry count reset.', 'backupridge' )
						);
						continue;
					}
					$message = \__( 'Process terminated or timed out (watchdog).', 'backupridge' );
					$this->task_manager->transition_status( $job_id, 'failed', $message );
					$lock_manager->clear_abort_flag( $job_id );
					$lock_manager->release( $job_id );
					// Job is now `failed`; agree with the failure-summary line below
					// (and with `transition_status('failed', ...)`) at ERROR level.
					$log_manager->log( $job_id, LogManager::LEVEL_ERROR, $message );
					$snapshot = \get_option( 'backupridge_status_' . $job_id, [] );
					StatusManager::log_failure_summary_from_snapshot( $log_manager, $job_id, $message, \is_array( $snapshot ) ? $snapshot : [] );
					\delete_transient( $retry_key );
					\delete_transient( $first_retry_key );
					\delete_transient( $first_retry_fp_key );
					continue;
				}

				if ( 0 === $retry_count ) {
					// #700: this branch runs exactly once per kill episode (resume_backup()
					// clears the retry transient whenever a resumption actually executes), so
					// it is the one place a restart that never went through a scheduled
					// hand-off -- the host killed the slice first -- can be counted.
					// resumption_count never sees these, and the completion summary built
					// from it alone made a kill-riddled run read as an unremarkable backup.
					$kill_episode = (int) ( $job['unscheduled_restart_count'] ?? 0 ) + 1;
					$this->task_manager->update_job(
						$job_id,
						[ 'unscheduled_restart_count' => $kill_episode ]
					);
					$this->shrink_resume_interval_after_kill( $job_id, $job, $log_manager, $kill_episode );
					// Baseline for the retry-exhaustion progress check, captured AFTER the
					// update_job() writes above: update_job() bumps the job's updated_at, so
					// a baseline taken before them would read the watchdog's own bookkeeping
					// write as job progress and grant an extra retry cycle every episode.
					\set_transient( $first_retry_key, (string) \time(), 600 );
					\set_transient( $first_retry_fp_key, ProgressFingerprint::get( $job_id ), 600 );
				}
				\set_transient( $retry_key, (string) ( $retry_count + 1 ), 600 );
				\wp_clear_scheduled_hook( 'backupridge_backup_resume', [ $job_id, $rc ] );
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					$after_clear = \wp_next_scheduled( 'backupridge_backup_resume', [ $job_id, $rc ] );
					\backupridge_debug_log(
						\sprintf(
							'Scheduler run_watchdog after clear job=%s rc=%d next_scheduled=%s (expect false if clear worked)',
							$job_id,
							$rc,
							$after_clear ? \gmdate( 'Y-m-d H:i:s', $after_clear ) . ' UTC' : 'false'
						)
					);
				}
				\wp_schedule_single_event( \time(), 'backupridge_backup_resume', [ $job_id, $rc ] );
				if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
					\spawn_cron();
				}
				$log_manager->log(
					$job_id,
					'info',
					\sprintf(
						/* translators: 1: retry number, 2: max retries */
						\__( 'Watchdog: rescheduling resumption (attempt %1$d of %2$d; self-call or cron may have failed).', 'backupridge' ),
						$retry_count + 1,
						self::WATCHDOG_MAX_RETRIES
					)
				);
			} finally {
				$lock_manager->release( $watchdog_dispatch_key );
			}
		}

		$jqm = \BackupRidge\Core\Plugin::get_job_queue_manager();
		if ( null !== $jqm ) {
			$jqm->drain_queue();
		}
	}

	/**
	 * Effective watchdog staleness window (seconds) for a job: how long its lock may go
	 * without a heartbeat, or its record without an updated_at bump, before it looks lost.
	 *
	 * Scales with the job's own resume_interval (#1360) instead of a fixed constant --
	 * see WATCHDOG_INTERVAL_GRACE's docblock for why a fixed window cannot survive an
	 * adaptive interval that legitimately reaches resume_interval_max on a slow host.
	 * Floored at WATCHDOG_WINDOW_FLOOR so a job at the 60s default keeps its existing
	 * prompt dead-slice detection.
	 *
	 * @since 1.44.1
	 *
	 * @param array<string, mixed> $job Job array.
	 * @return int Staleness window in seconds.
	 */
	private function watchdog_staleness_window( array $job ): int {
		$resume_interval = (int) ( $job['resume_interval'] ?? self::DEFAULT_RESUME_INTERVAL );

		return \max( self::WATCHDOG_WINDOW_FLOOR, $resume_interval + self::WATCHDOG_INTERVAL_GRACE );
	}

	/**
	 * Effective tolerance (seconds) for an already-scheduled resumption event that has not
	 * fired yet, before the watchdog stops treating it as merely pending.
	 *
	 * Scales mildly with resume_interval -- this covers cron dispatch drift, not slice
	 * length, so it does not need the full budget-plus-grace treatment
	 * {@see watchdog_staleness_window()} applies.
	 *
	 * @since 1.44.1
	 *
	 * @param array<string, mixed> $job Job array.
	 * @return int Past-due tolerance in seconds.
	 */
	private function watchdog_past_due_seconds( array $job ): int {
		$resume_interval = (int) ( $job['resume_interval'] ?? self::DEFAULT_RESUME_INTERVAL );

		return \max( self::WATCHDOG_PAST_DUE_FLOOR, (int) \ceil( $resume_interval * 0.1 ) );
	}

	/**
	 * Log the liveness evidence behind a "slice looks lost" watchdog verdict (#1360),
	 * whether or not it proceeds to a restart.
	 *
	 * Same principle as ParallelUploadCoordinator::log_liveness_evidence() (#1297/#1304):
	 * a stale heartbeat alone is not proof of death, so every verdict must be diagnosable
	 * from the job's backup log -- including a suspicion that does NOT lead to a restart,
	 * not only the restarts that follow one.
	 *
	 * @since 1.44.1
	 *
	 * @param LogManager $log_manager        Log manager for the job's backup log.
	 * @param string     $job_id             Job ID.
	 * @param int        $time_since_update  Seconds since the job record was last updated.
	 * @param int        $watchdog_window    Effective staleness window applied.
	 * @param bool|null  $owner_alive        Result of LockManager::is_owner_process_alive().
	 * @param bool       $has_breadcrumb     Whether KillForensics::classify() found a breadcrumb.
	 * @param bool       $proceeding         Whether the watchdog is proceeding to restart.
	 * @return void
	 */
	private function log_watchdog_liveness_evidence( LogManager $log_manager, string $job_id, int $time_since_update, int $watchdog_window, ?bool $owner_alive, bool $has_breadcrumb, bool $proceeding ): void {
		if ( null === $owner_alive ) {
			$owner_state = \__( 'unverifiable', 'backupridge' );
		} elseif ( $owner_alive ) {
			$owner_state = \__( 'alive', 'backupridge' );
		} else {
			$owner_state = \__( 'not found', 'backupridge' );
		}

		$log_manager->log(
			$job_id,
			'warning',
			\sprintf(
				/* translators: 1: idle seconds, 2: staleness window in seconds, 3: owner liveness state, 4: breadcrumb presence, 5: verdict */
				\__( 'Watchdog: slice looks lost -- idle %1$ds (beyond %2$ds), owner process %3$s, crash breadcrumb %4$s. %5$s', 'backupridge' ),
				$time_since_update,
				$watchdog_window,
				$owner_state,
				$has_breadcrumb ? \__( 'present', 'backupridge' ) : \__( 'absent', 'backupridge' ),
				$proceeding
					? \__( 'Proceeding with restart.', 'backupridge' )
					: \__( 'No confirmed death and no breadcrumb; treating as inconclusive, not restarting this tick.', 'backupridge' )
			)
		);
	}

	/**
	 * Clear the watchdog's per-incident retry bookkeeping for a job, but only when there
	 * is real evidence of forward progress since the watchdog last restarted it (#1360).
	 *
	 * Both resume_backup() and BackupEngine::execute() call this at the point a
	 * resumption actually starts running. Previously they cleared
	 * backupridge_watchdog_retry_<job_id> unconditionally, on the theory that a
	 * resumption which got this far earned a fresh set of retries. That reasoning breaks
	 * when the freshly-dispatched resumption is itself a false-kill restart that gets
	 * killed again moments later (the loop #1360 reports): the counter resets to 0 every
	 * time, so every verdict logs "attempt 1 of 15" and the incident never converges on
	 * either recovery or the WATCHDOG_MAX_RETRIES failure path, even though
	 * HostPerformanceProfile and unscheduled_restart_count show it is the same continuing
	 * incident.
	 *
	 * Progress is judged the same way the existing retry-exhaustion check already does
	 * (backupridge_watchdog_first_retry_<job_id> / backupridge_watchdog_first_retry_fingerprint_<job_id>):
	 * either the job record's updated_at has moved past the value recorded when the
	 * watchdog first restarted this incident, or the job's ProgressFingerprint has
	 * changed. No first-retry baseline recorded at all means no watchdog incident is in
	 * progress for this job (the common case), so clearing is always safe there.
	 *
	 * @since 1.44.1
	 *
	 * @param string               $job_id Job ID.
	 * @param array<string, mixed> $job    Job array as read at the start of this resumption.
	 * @return void
	 */
	public static function maybe_clear_watchdog_retry_state( string $job_id, array $job ): void {
		$retry_key          = 'backupridge_watchdog_retry_' . $job_id;
		$first_retry_key    = 'backupridge_watchdog_first_retry_' . $job_id;
		$first_retry_fp_key = 'backupridge_watchdog_first_retry_fingerprint_' . $job_id;

		$first_retry_at = \get_transient( $first_retry_key );
		if ( false === $first_retry_at || ! \is_numeric( $first_retry_at ) ) {
			// No watchdog incident baseline recorded -- nothing to gate. Clear
			// unconditionally so a future missed resumption gets the full retry budget.
			\delete_transient( $retry_key );
			\delete_transient( $first_retry_key );
			\delete_transient( $first_retry_fp_key );
			return;
		}

		$job_updated      = (int) ( $job['updated_at'] ?? 0 );
		$updated_advanced = $job_updated > (int) $first_retry_at;

		$first_retry_fp       = \get_transient( $first_retry_fp_key );
		$current_fp           = ProgressFingerprint::get( $job_id );
		$fingerprint_advanced = ( \is_string( $first_retry_fp ) && $current_fp !== $first_retry_fp );

		if ( $updated_advanced || $fingerprint_advanced ) {
			\delete_transient( $retry_key );
			\delete_transient( $first_retry_key );
			\delete_transient( $first_retry_fp_key );
		}
		// Otherwise: leave the counters in place so a false-kill restart of this same
		// segment continues the same incident's attempt count instead of resetting to
		// "attempt 1 of 15" (#1360).
	}

	/**
	 * Record a watchdog-observed kill and, where there is still room, shrink the job's
	 * resume_interval (#473).
	 *
	 * A clean slice reaches ResumptionManager::schedule_resumption(), which calls
	 * adjust_interval() and persists the result; that path only ever grows the interval.
	 * Reaching this method means the previous slice never got there -- the host almost
	 * certainly killed the PHP process mid-run. That observation is recorded in the
	 * cross-job profile unconditionally: a host that killed a slice killed a slice, and
	 * that fact does not stop being true once resume_interval is already pinned at
	 * resume_interval_min (#750). Only the interval write and the log line are gated on
	 * there being room left to shrink; left alone, a host whose real kill window is
	 * shorter than resume_interval keeps re-losing the same slice indefinitely.
	 *
	 * Two observations are withheld from the cross-job ceiling. First, when this job's own
	 * parallel upload fan-out was recently active (ParallelUploadCoordinator::was_fanout_active_recently(),
	 * #1056), the kill is plausibly collateral damage from the extra host load the fan-out
	 * itself created rather than a steady-state measurement of what the host tolerates.
	 * Second (#1219), when the last checkpoint breadcrumb the killed slice left behind
	 * shows peak memory near its own memory_limit, the kill is plausibly a kernel/LVE
	 * memory (PMEM) enforcement kill rather than a time/load-based one -- it says nothing
	 * about how long this host tolerates a *running* slice, so folding it into the
	 * time-based ceiling would optimize the wrong variable on memory-constrained hosts.
	 * Blending either kind in anyway would ratchet the learned window down and reset the
	 * counter-evidence recovery streak (HostPerformanceProfile::maybe_recover_kill_window())
	 * on every such night, starving recovery on exactly the hosts that need it most -- the
	 * failure mode #1056 documents and #1219 generalizes. The interval is still shrunk and
	 * the slice-outcome is still recorded either way: both are true regardless of cause,
	 * only the cross-job ceiling is the one thing these kills must not be allowed to define.
	 *
	 * @since 1.30.0
	 *
	 * @param string               $job_id       Job ID.
	 * @param array<string, mixed> $job          Job array (pre-update).
	 * @param LogManager           $log_manager  Log manager for the job's backup log.
	 * @param int                  $kill_episode This job's unscheduled_restart_count *after* the
	 *                                           caller's increment, identifying the kill being
	 *                                           reported so the restarted slice's own detector
	 *                                           does not count it a second time (#749).
	 * @return void
	 */
	private function shrink_resume_interval_after_kill( string $job_id, array $job, LogManager $log_manager, int $kill_episode ): void {
		$settings     = \get_option( 'backupridge_settings', [] );
		$min_interval = (int) ( $settings['resume_interval_min'] ?? 60 );
		$current      = (int) ( $job['resume_interval'] ?? $min_interval );

		// The ceiling sample is always the budget the killed slice actually had --
		// the only thing observed. The post-shrink next-attempt interval computed below
		// is a forward-looking scheduling decision, not an observation: a 152s slice
		// killed near its end does not mean the host kills at 91s (#1026).
		$ceiling_sample = (float) $current;
		$shrunk         = null;

		if ( $current > $min_interval ) {
			$candidate = max( $min_interval, (int) floor( $current * self::KILL_INTERVAL_SHRINK_FACTOR ) );
			if ( $candidate < $current ) {
				$shrunk = $candidate;
			}
		}

		// Kill-forensics breadcrumb (#1219): the last checkpoint the killed slice left
		// behind, read back and classified so the ceiling-withholding decision below and
		// the log line can tell a memory-suspect kill apart from a time/load-suspect one.
		$checkpoints = \get_option( 'backupridge_checkpoints_' . $job_id, [] );
		$forensics   = KillForensics::classify( \is_array( $checkpoints ) ? $checkpoints : [] );

		// Feed the real, host-observed kill window and the negative outcome back into
		// the cross-job profile so the next backup does not start optimistic and
		// re-lose the same slice (#520). Recorded unconditionally (#750): whether or not
		// the interval itself had room to shrink, a kill was observed.
		//
		// Recorded as a ceiling (#726): a kill bounds the window from above and must
		// never widen it. The keyed slice outcome lets the restarted slice's own
		// incomplete-hand-off detector recognise this kill as already counted (#749).
		//
		// The ceiling is skipped when this job's parallel upload fan-out was recently active
		// (#1056) or the last checkpoint is classified memory-suspect (#1219): see this
		// method's docblock for why neither kind of self-explained kill may pollute the
		// cross-job window or reset its recovery streak.
		if ( ParallelUploadCoordinator::was_fanout_active_recently( $job_id ) ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'Scheduler kill for job=%s withheld from kill-window ceiling: parallel upload fan-out was recently active (#1056)',
						$job_id
					)
				);
			}
		} elseif ( 'memory-suspect' === ( $forensics['classification'] ?? '' ) ) {
			HostPerformanceProfile::record_memory_suspect_kill();
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'Scheduler kill for job=%s withheld from kill-window ceiling: last checkpoint classified memory-suspect (#1219)',
						$job_id
					)
				);
			}
		} else {
			HostPerformanceProfile::record_kill_window_ceiling_sample( $ceiling_sample );
		}
		HostPerformanceProfile::record_slice_outcome( false, $job_id . ':' . $kill_episode );

		if ( null === $shrunk ) {
			return;
		}

		$this->task_manager->update_job( $job_id, [ 'resume_interval' => $shrunk ] );

		$log_manager->log(
			$job_id,
			'warning',
			\sprintf(
				/* translators: 1: previous budget in seconds, 2: new budget in seconds. */
				\__( 'Watchdog: previous slice ended without a hand-off (likely killed by the host before it could hand off); shrinking resumption budget from %1$ds to %2$ds.', 'backupridge' ),
				$current,
				$shrunk
			) . KillForensics::describe( $forensics )
		);
	}

	/**
	 * Effective watchdog grace period (seconds) for a finalizing job.
	 *
	 * Defaults to the larger of the floor (WATCHDOG_FINALIZE_GRACE) and the host's
	 * maximum slice budget (resume_interval_max), so a finalize that legitimately ran
	 * for a full slice on a slow-host profile is not mistaken for a dead worker.
	 * Overridable via the 'backupridge_watchdog_finalize_grace' filter.
	 *
	 * @since 1.28.6
	 *
	 * @param string $job_id Job ID (passed to the filter for per-job tuning).
	 * @return int Grace period in seconds (never negative).
	 */
	private function finalize_grace_seconds( string $job_id ): int {
		$settings  = \array_merge( \BackupRidge\Admin\SettingsManager::get_defaults(), \get_option( 'backupridge_settings', [] ) );
		$slice_max = (int) ( $settings['resume_interval_max'] ?? 900 );
		$grace     = \max( self::WATCHDOG_FINALIZE_GRACE, $slice_max );

		/**
		 * Filters the watchdog grace period (seconds) for a job in the archive-finalize step.
		 *
		 * @since 1.28.6
		 *
		 * @param int    $grace  Grace period in seconds (max of the floor and resume_interval_max).
		 * @param string $job_id Job ID being evaluated.
		 */
		$grace = (int) \apply_filters( 'backupridge_watchdog_finalize_grace', $grace, $job_id );

		return \max( 0, $grace );
	}

	/**
	 * Whether any file in the job's own temp directory was written within the window.
	 *
	 * Substitutes for a heartbeat during long, blocking archive operations
	 * (ZipArchive::add_file()/close() on a large part has no progress callback and can run
	 * for minutes on a slow host with no other activity signal). The temp directory is
	 * unique per job (suffixed with part of the job ID), so any recent mtime there — an
	 * archive part, a `.building` file, the DB dump — proves a worker is actively writing,
	 * without adding any cost to the worker's hot path (#403).
	 *
	 * @since 1.0.0
	 *
	 * @param string $temp_dir Job's temp directory (job['temp_dir']; may be empty pre-init).
	 * @param int    $window   Seconds within which a file mtime counts as recent activity.
	 * @return bool True if a file in $temp_dir was modified within the window.
	 */
	public static function archive_temp_dir_recently_written( string $temp_dir, int $window ): bool {
		if ( '' === $temp_dir || ! \is_dir( $temp_dir ) ) {
			return false;
		}

		$entries = @\scandir( $temp_dir );
		if ( false === $entries ) {
			return false;
		}

		$now = \time();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $temp_dir . '/' . $entry;
			\clearstatcache( true, $path );
			$mtime = @\filemtime( $path );
			if ( false !== $mtime && ( $now - $mtime ) < $window ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Trigger one immediate resumption attempt (schedule cron now + self-call).
	 *
	 * Used by the watchdog and by status-poll fallback when resumption is past due.
	 * Caller should check that the job is running, lock inactive, and resumption past due.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job array (must contain id, resumption_count).
	 * @return bool True if resumption was triggered, false if skipped (e.g. lock active or still pending).
	 */
	public function trigger_resumption_once( array $job ): bool {
		$job_id = $job['id'] ?? '';
		$rc     = (int) ( $job['resumption_count'] ?? 0 );
		if ( '' === $job_id ) {
			return false;
		}

		$lock_manager = new LockManager( $this->get_backupridge_dir() . '/locks' );

		if ( $lock_manager->is_lock_active( $job_id, 120 ) ) {
			return false;
		}

		$past_due_threshold = 45;
		$next_run           = \wp_next_scheduled( 'backupridge_backup_resume', [ $job_id, $rc ] );
		if ( $next_run && $next_run >= ( \time() - $past_due_threshold ) ) {
			return false;
		}

		\wp_clear_scheduled_hook( 'backupridge_backup_resume', [ $job_id, $rc ] );
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			$after_clear = \wp_next_scheduled( 'backupridge_backup_resume', [ $job_id, $rc ] );
			\backupridge_debug_log(
				\sprintf(
					'Scheduler trigger_resumption_once after clear job=%s rc=%d next_scheduled=%s (expect false if clear worked)',
					$job_id,
					$rc,
					$after_clear ? \gmdate( 'Y-m-d H:i:s', $after_clear ) . ' UTC' : 'false'
				)
			);
		}
		\wp_schedule_single_event( \time(), 'backupridge_backup_resume', [ $job_id, $rc ] );
		if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
			\spawn_cron();
		}
		ResumptionManager::fire_resumption_request( $job_id, $rc );
		return true;
	}

	/**
	 * For all active jobs with past-due resumption, trigger one attempt each (throttled per job).
	 *
	 * Used by: any request (init), REST cron-trigger endpoint, and watchdog. Ensures backups
	 * can resume when self-call and WP-Cron both fail, without requiring the dashboard to be open.
	 *
	 * @since 1.0.0
	 *
	 * @param int $throttle_seconds Min seconds between triggers per job from this path (default 60).
	 * @return int Number of jobs for which resumption was triggered.
	 */
	public function trigger_past_due_resumptions( int $throttle_seconds = 60 ): int {
		$result = $this->task_manager->list_jobs( 1, 500 );
		$jobs   = $result['jobs'] ?? [];
		$active = array_filter( $jobs, fn( $j ) => \in_array( $j['status'] ?? '', [ 'running', 'pending' ], true ) );
		if ( empty( $active ) ) {
			return 0;
		}

		$lock_manager = new LockManager( $this->get_backupridge_dir() . '/locks' );
		$past_due_sec = 45;
		$triggered    = 0;

		foreach ( $active as $job ) {
			$job_id = $job['id'] ?? '';
			if ( '' === $job_id ) {
				continue;
			}
			if ( $lock_manager->is_lock_active( $job_id, 120 ) ) {
				continue;
			}
			$rc       = (int) ( $job['resumption_count'] ?? 0 );
			$next_run = \wp_next_scheduled( 'backupridge_backup_resume', [ $job_id, $rc ] );
			if ( $next_run && $next_run >= ( \time() - $past_due_sec ) ) {
				continue;
			}
			$throttle_key = 'backupridge_any_request_trigger_' . $job_id;
			if ( \get_transient( $throttle_key ) ) {
				continue;
			}
			if ( $this->trigger_resumption_once( $job ) ) {
				\set_transient( $throttle_key, '1', $throttle_seconds );
				++$triggered;
			}
		}

		return $triggered;
	}

	/**
	 * Run one past-due backup segment in the current request (no self-call or WP-Cron).
	 *
	 * Used by the system-cron trigger URL so that when the URL is hit (e.g. every minute),
	 * one backup segment runs in that same request. This avoids depending on loopback or
	 * WP-Cron on hosts where self-call fails (e.g. LiteSpeed, shared hosting).
	 *
	 * @since 1.0.0
	 *
	 * @return int 1 if a segment was run, 0 otherwise.
	 */
	public function run_one_past_due_resumption(): int {
		$result = $this->task_manager->list_jobs( 1, 500 );
		$jobs   = $result['jobs'] ?? [];
		$active = array_filter( $jobs, fn( $j ) => \in_array( $j['status'] ?? '', [ 'running', 'pending' ], true ) );
		if ( empty( $active ) ) {
			return 0;
		}

		$lock_manager = new LockManager( $this->get_backupridge_dir() . '/locks' );
		$past_due_sec = 45;

		$candidates = [];
		foreach ( $active as $job ) {
			$job_id = $job['id'] ?? '';
			if ( '' === $job_id ) {
				continue;
			}
			if ( $lock_manager->is_lock_active( $job_id, 120 ) ) {
				continue;
			}
			$rc       = (int) ( $job['resumption_count'] ?? 0 );
			$next_run = \wp_next_scheduled( 'backupridge_backup_resume', [ $job_id, $rc ] );
			if ( $next_run && $next_run >= ( \time() - $past_due_sec ) ) {
				continue;
			}
			$candidates[] = [ 'job' => $job, 'rc' => $rc ];
		}

		if ( empty( $candidates ) ) {
			return 0;
		}

		// Run the segment for the first past-due job (oldest updated_at so we make progress on one job).
		usort(
			$candidates,
			fn( $a, $b ) => (int) ( $a['job']['updated_at'] ?? 0 ) <=> (int) ( $b['job']['updated_at'] ?? 0 )
		);
		$pick   = $candidates[0];
		$job_id = $pick['job']['id'] ?? '';
		$rc     = $pick['rc'];
		if ( '' === $job_id ) {
			return 0;
		}

		$this->resume_backup( $job_id, $rc );
		return 1;
	}

	/**
	 * Enforce retention policy (backupridge_cleanup fires).
	 *
	 * {@see SettingsManager::get_effective_retention_spec()}) to jobs without a schedule_id,
	 * then enforces per-schedule retention for every schedule that has completed jobs
	 * ({@see cleanup_schedule_retention()}). Each schedule's spec comes from the
	 * (the schedule's own policy, or the global one for a schedule that no longer exists).
	 * left alone, as before.
	 *
	 * This is the one place per-schedule retention runs from (#1558): the post-completion tail,
	 * the daily `backupridge_cleanup` cron and `backupridge_retention_enforced` all call it. It
	 * used to run only from a status-change hook that skipped `complete_with_warnings` runs
	 * and schedules that had been deleted, so on those sites scheduled backups were never
	 * pruned.
	 *
	 * `type => 'import'` jobs (adopted via "scan for unregistered backups" or the restore
	 * upload UI, #429) are excluded from the pool entirely: adopting a pre-existing archive
	 * is presented to the user as a purely additive, read-only operation, so it must never
	 * itself trigger deletion of the site's real backups by pushing them past retention.
	 *
	 * `type => 'pre_update'` jobs (#780) are excluded the same way: they have their own
	 * independent retention bucket, {@see cleanup_pre_update_snapshots()}. So are
	 * `type => 'pre_migration'` restore points (#323), {@see cleanup_pre_migration_snapshots()}.
	 *
	 *
	 * @since 1.30.0 Routed through {@see RetentionPolicy} so GFS and count mode share one
	 *               keep/delete code path (#413).
	 * @since 1.43.0 Accepts an optional per-job callback so a caller wrapping this in a
	 *               kill-survival watchdog (#1241) can refresh its heartbeat between
	 *               deletions instead of only before/after the whole call.
	 * @since 1.49.2 Also enforces per-schedule retention, and fires
	 *               `backupridge_retention_records_pass_summary` once per pool (#1558).
	 *
	 * @param callable|null $on_job_deleted Optional callback invoked after each pruned job's
	 *                                      files (local + remote) and record are deleted.
	 * @return void
	 */
	public function cleanup_old_backups( ?callable $on_job_deleted = null ): void {
		$dry_run = (bool) \apply_filters( 'backupridge_retention_dry_run', false );
		$jobs    = $this->list_jobs_for_retention();

		if ( ! $this->record_scope_capped_this_request( '' ) ) {
			$this->run_records_pass( '', $this->compute_retention_delete_candidates( $jobs ), $dry_run, $on_job_deleted );
		}

		foreach ( $this->list_schedule_ids_with_completed_jobs( $jobs ) as $schedule_id ) {
			if ( $this->record_scope_capped_this_request( $schedule_id ) ) {
				continue;
			}

			// One schedule's failure (its spec lookup included) must not stop the others from
			// being pruned.
			try {
				/**
				 * Filters the retention spec for one schedule's job pool.
				 *
				 * global effective policy when the schedule no longer exists. Return null to
				 * leave the pool alone this pass.
				 *
				 * @since 1.49.2
				 *
				 * @param array<string, int>|null $spec        Retention spec (see RetentionPolicy), or null.
				 * @param string                  $schedule_id Schedule ID found on completed jobs.
				 */
				$spec = \apply_filters( 'backupridge_schedule_retention_spec', null, $schedule_id );
				if ( \is_array( $spec ) ) {
					$this->enforce_schedule_pool( $schedule_id, self::normalize_retention_spec( $spec ), $jobs, $dry_run, $on_job_deleted );
				}
			} catch ( \Throwable $e ) {
				\do_action(
					'backupridge_retention_error',
					\sprintf( 'retention for schedule "%s" failed: %s', $schedule_id, $e->getMessage() )
				);
			}
		}
	}

	/**
	 * Whether a pool's pass already hit the deletion cap in this request (#1558).
	 *
	 * @since 1.49.2
	 *
	 * @param string $scope '' or schedule id.
	 * @return bool
	 */
	private function record_scope_capped_this_request( string $scope ): bool {
		if ( ! isset( $this->capped_record_scopes[ $scope ] ) ) {
			return false;
		}
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf( 'retention%s: skipped, this pool was capped earlier in this request; the rest waits for the next pass', '' === $scope ? '' : \sprintf( ' [schedule %s]', $scope ) )
			);
		}
		return true;
	}

	/**
	 * Every job record retention looks at, read once per pass.
	 *
	 * @since 1.49.2
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function list_jobs_for_retention(): array {
		$result = $this->task_manager->list_jobs( 1, 1000 );
		$jobs   = \is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		return \array_values( \array_filter( $jobs, 'is_array' ) );
	}

	/**
	 * Whether a job finished in a state retention counts (complete, or complete with warnings).
	 *
	 * A run that ended `complete_with_warnings` (for example one destination on the schedule
	 * failed) still holds a good local backup and counts toward retention exactly like a
	 * `complete` one (#1558).
	 *
	 * @param array<string, mixed> $job Job row.
	 * @return bool
	 */
	private static function is_retention_countable( array $job ): bool {
		$status = $job['status'] ?? '';
		return 'complete' === $status || 'complete_with_warnings' === $status;
	}

	/**
	 * Distinct schedule ids found on completed jobs, in first-seen order.
	 *
	 * Read from the job records rather than the schedule list, so the runs of a schedule
	 * that has since been deleted are still found (#1558).
	 *
	 * @param array<int, array<string, mixed>> $jobs Job rows.
	 * @return array<int, string>
	 */
	private function list_schedule_ids_with_completed_jobs( array $jobs ): array {
		$ids = [];
		foreach ( $jobs as $job ) {
			$schedule_id = $job['schedule_id'] ?? '';
			if ( ! \is_string( $schedule_id ) || '' === $schedule_id || ! self::is_retention_countable( $job ) ) {
				continue;
			}
			$ids[ $schedule_id ] = true;
		}
		return \array_keys( $ids );
	}

	/**
	 * Coerce a filtered spec into the RetentionPolicy shape (missing tiers are 0).
	 *
	 * @param array<string, mixed> $spec Raw spec.
	 * @return array{last:int,daily:int,weekly:int,monthly:int,yearly:int}
	 */
	private static function normalize_retention_spec( array $spec ): array {
		return [
			'last'    => \max( 0, (int) ( $spec['last'] ?? 0 ) ),
			'daily'   => \max( 0, (int) ( $spec['daily'] ?? 0 ) ),
			'weekly'  => \max( 0, (int) ( $spec['weekly'] ?? 0 ) ),
			'monthly' => \max( 0, (int) ( $spec['monthly'] ?? 0 ) ),
			'yearly'  => \max( 0, (int) ( $spec['yearly'] ?? 0 ) ),
		];
	}

	/**
	 * Evaluate and prune one schedule's job pool.
	 *
	 * @param string                                                      $schedule_id    Schedule ID.
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int} $policy         Retention spec.
	 * @param array<int, array<string, mixed>>                            $jobs           Job rows.
	 * @param bool                                                        $dry_run        Report only, delete nothing.
	 * @param callable|null                                               $on_job_deleted Optional callback after each pruned job.
	 * @return void
	 */
	private function enforce_schedule_pool( string $schedule_id, array $policy, array $jobs, bool $dry_run, ?callable $on_job_deleted ): void {
		$total = $policy['last'] + $policy['daily'] + $policy['weekly'] + $policy['monthly'] + $policy['yearly'];
		if ( $total <= 0 ) {
			// An all-zero spec would keep nothing; RetentionPolicy fails closed, and so do we.
			return;
		}

		$pool = \array_filter(
			$jobs,
			static function ( array $j ) use ( $schedule_id ): bool {
				return self::is_retention_countable( $j ) && ( $j['schedule_id'] ?? '' ) === $schedule_id;
			}
		);

		$this->run_records_pass(
			$schedule_id,
			$this->evaluate_retention_pool( $pool, $policy, \sprintf( 'deletion cap for schedule "%s"', $schedule_id ) ),
			$dry_run,
			$on_job_deleted
		);
	}

	/**
	 * Log, delete and report one evaluated pool.
	 *
	 * Fires `backupridge_retention_records_pass_summary` with the pool's scope ('' for backups
	 * with no schedule, otherwise the schedule id) and its counts, so the post-completion tail
	 * can write one line per pool to the job log (#1558).
	 *
	 * @param string        $scope          '' or schedule id.
	 * @param array         $evaluation     Output of evaluate_retention_pool().
	 * @param bool          $dry_run        Report only, delete nothing.
	 * @param callable|null $on_job_deleted Optional callback after each pruned job.
	 * @phpstan-param array{candidate_delete: array<int, string>, jobs_by_id: array<string, array<string, mixed>>, runs: array<int, array{key: string, ts: int, is_full: bool}>, evaluated: array{keep: array<string, string>, delete: array<int, string>}, protected: array<string, string>, deferred: int} $evaluation
	 * @return void
	 */
	private function run_records_pass( string $scope, array $evaluation, bool $dry_run, ?callable $on_job_deleted ): void {
		$candidate_delete = $evaluation['candidate_delete'];
		$jobs_by_id       = $evaluation['jobs_by_id'];
		$evaluated        = $evaluation['evaluated'];
		$delete_lookup    = array_fill_keys( $candidate_delete, true );
		$prefix           = '' === $scope ? 'retention' : \sprintf( 'retention [schedule %s]', $scope );

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			foreach ( $evaluation['runs'] as $run ) {
				$key = $run['key'];
				if ( isset( $evaluated['keep'][ $key ] ) ) {
					\backupridge_debug_log( \sprintf( '%s: keep %s (%s)', $prefix, $key, $evaluated['keep'][ $key ] ) );
				} elseif ( isset( $delete_lookup[ $key ] ) ) {
					\backupridge_debug_log( \sprintf( '%s: %sdelete %s', $prefix, $dry_run ? 'dry-run ' : '', $key ) );
				} elseif ( isset( $evaluation['protected'][ $key ] ) ) {
					\backupridge_debug_log( \sprintf( '%s: keep %s (protected: %s)', $prefix, $key, $evaluation['protected'][ $key ] ) );
				} else {
					\backupridge_debug_log( \sprintf( '%s: keep %s (deferred by the deletion cap)', $prefix, $key ) );
				}
			}
		}

		if ( $evaluation['deferred'] > 0 ) {
			$this->capped_record_scopes[ $scope ] = true;
		}

		$deleted = 0;
		if ( ! $dry_run ) {
			foreach ( $candidate_delete as $job_id ) {
				if ( $this->delete_job_with_files( $jobs_by_id[ $job_id ] ) ) {
					++$deleted;
				}
				if ( null !== $on_job_deleted ) {
					$on_job_deleted();
				}
			}
		}

		/**
		 * Fires after a retention pass over one pool of backup records.
		 *
		 * @since 1.49.2
		 *
		 * @param string $scope   '' for backups with no schedule, otherwise the schedule id.
		 * @param array  $summary {
		 *     @type int  $runs      Completed backups in the pool.
		 *     @type int  $due       Backups the policy would remove.
		 *     @type int  $protected Of those, kept because they are pinned, the newest full-site
		 *                           backup, or a baseline a kept differential needs.
		 *     @type int  $planned   Backups this pass set out to delete (after the deletion cap).
		 *     @type int  $deleted   Backups actually deleted (0 on a dry run).
		 *     @type int  $deferred  Backups the deletion cap held back for a later pass.
		 *     @type bool $dry_run   Whether the dry-run filter was on.
		 * }
		 */
		\do_action(
			'backupridge_retention_records_pass_summary',
			$scope,
			[
				'runs'      => \count( $evaluation['runs'] ),
				'due'       => \count( $evaluated['delete'] ),
				'protected' => \count( $evaluation['protected'] ),
				'planned'   => \count( $candidate_delete ),
				'deleted'   => $deleted,
				'deferred'  => $evaluation['deferred'],
				'dry_run'   => $dry_run,
			]
		);
	}

	/**
	 * Compute which completed unscheduled jobs currently sit outside the effective retention
	 * policy, without deleting anything.
	 *
	 * Shared by {@see cleanup_old_backups()} (full deletion: job record + local + remote,
	 * driven by the daily `backupridge_cleanup` cron) and
	 * {@see prune_surplus_local_files_at_job_start()} (#1101: local-files-only backstop run
	 * at the start of every job). Both must agree on exactly which jobs are outside the
	 * current policy, so the pool filter (excluding in-flight/import/pre_update/scheduled
	 * jobs) lives here, and the protections and the 50% deletion cap (#1055) live in
	 * {@see evaluate_retention_pool()}, which the per-schedule passes share too.
	 *
	 * @since 1.39.0
	 * @since 1.49.2 Accepts the job rows already read for this pass.
	 *
	 * @param array<int, array<string, mixed>>|null $jobs Job rows, or null to read them.
	 * @return array{
	 *     candidate_delete: array<int, string>,
	 *     jobs_by_id: array<string, array<string, mixed>>,
	 *     runs: array<int, array{key: string, ts: int, is_full: bool}>,
	 *     evaluated: array{keep: array<string, string>, delete: array<int, string>},
	 *     protected: array<string, string>,
	 *     deferred: int
	 * }
	 */
	private function compute_retention_delete_candidates( ?array $jobs = null ): array {
		$completed = \array_filter(
			$jobs ?? $this->list_jobs_for_retention(),
			static function ( array $j ): bool {
				if ( ! self::is_retention_countable( $j ) ) {
					return false;
				}
				// Adopted/imported backups never count toward or against retention (#429).
				if ( 'import' === ( $j['type'] ?? '' ) ) {
					return false;
				}
				// Pre-update snapshots have their own bucket (keep-last-N + max-age; see
				// cleanup_pre_update_snapshots()) so a burst of plugin/theme/core updates can
				// never push a user's real scheduled/manual backups past retention_count (#780).
				if ( 'pre_update' === ( $j['type'] ?? '' ) ) {
					return false;
				}
				// Same for pre-migration restore points (#323): a site whose retention_count is
				// 1 would otherwise lose the only way back from a push on the next nightly run.
				if ( 'pre_migration' === ( $j['type'] ?? '' ) ) {
					return false;
				}
				$sid = $j['schedule_id'] ?? null;
				return null === $sid || '' === $sid;
			}
		);

		return $this->evaluate_retention_pool( $completed, SettingsManager::get_effective_retention_spec(), 'deletion cap' );
	}

	/**
	 * Decide which jobs in one retention pool to delete, oldest first, without deleting.
	 *
	 * The one copy of the record-retention safety rails, shared by the unscheduled pool and
	 * every schedule's pool (#1558):
	 * - a baseline a surviving differential still needs is kept (#328);
	 * - the newest backup in the pool with files in it is kept (#419);
	 * - a backup the user pinned "keep forever" is kept (#421);
	 * - at most half the pool is deleted per pass, oldest first, unless the
	 *   `backupridge_retention_allow_bulk_delete` filter allows more (#413, #1055).
	 *
	 * Protections only ever remove runs from the evaluator's delete list, never add to it.
	 *
	 * @since 1.49.2
	 *
	 * @param array<int|string, array<string, mixed>>                     $pool      Completed jobs in this pool.
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int} $spec      Retention spec.
	 * @param string                                                      $cap_label Prefix for the deletion-cap message.
	 * @return array{
	 *     candidate_delete: array<int, string>,
	 *     jobs_by_id: array<string, array<string, mixed>>,
	 *     runs: array<int, array{key: string, ts: int, is_full: bool}>,
	 *     evaluated: array{keep: array<string, string>, delete: array<int, string>},
	 *     protected: array<string, string>,
	 *     deferred: int
	 * }
	 */
	private function evaluate_retention_pool( array $pool, array $spec, string $cap_label ): array {
		// Stem => why it is protected. Order matters only for the label: a stem with several
		// reasons is named by the first one that applies.
		$protected_reasons = [];
		foreach ( PinManager::get_pinned_stems() as $pinned_stem ) {
			$protected_reasons[ $pinned_stem ] = 'pinned';
		}
		$newest_full_stem = TaskManager::find_newest_full_backup_stem( $pool );
		if ( null !== $newest_full_stem && ! isset( $protected_reasons[ $newest_full_stem ] ) ) {
			$protected_reasons[ $newest_full_stem ] = 'newest full-site backup';
		}
		foreach ( $this->task_manager->get_protected_baseline_stems() as $baseline_stem ) {
			if ( ! isset( $protected_reasons[ $baseline_stem ] ) ) {
				$protected_reasons[ $baseline_stem ] = 'baseline a kept differential needs';
			}
		}

		// Build the run set for this partition, keyed by job id (unique and always present,
		// unlike backup_name_stem) so the evaluator's delete list maps back to job rows even
		// when a stem is missing. Canonical timestamp mirrors get_complete_job_run_map() (#411).
		$runs       = [];
		$jobs_by_id = [];
		foreach ( $pool as $job_row ) {
			$job_id = (string) ( $job_row['id'] ?? '' );
			if ( '' === $job_id ) {
				continue;
			}
			$jobs_by_id[ $job_id ] = $job_row;
			$runs[]                = [
				'key'     => $job_id,
				'ts'      => (int) ( $job_row['backup_start_time'] ?? $job_row['created_at'] ?? 0 ),
				'is_full' => ! TaskManager::is_differential_job( $job_row ),
			];
		}

		$policy    = new RetentionPolicy( $spec, \wp_timezone() );
		$evaluated = $policy->evaluate( $runs );

		// Subtract protected stems from the evaluator's delete list; never add to it.
		$candidate_delete = [];
		$protected        = [];
		foreach ( $evaluated['delete'] as $job_id ) {
			$job_row = $jobs_by_id[ $job_id ] ?? null;
			if ( null === $job_row ) {
				continue;
			}
			$stem = (string) ( $job_row['backup_name_stem'] ?? $job_row['backup_name'] ?? '' );
			if ( '' !== $stem && isset( $protected_reasons[ $stem ] ) ) {
				$protected[ $job_id ] = $protected_reasons[ $stem ];
				continue;
			}
			$candidate_delete[] = $job_id;
		}

		// Delete oldest-first, matching the pre-GFS behavior (the evaluator's own delete
		// list is newest-first among non-kept runs).
		\usort(
			$candidate_delete,
			static function ( string $a, string $b ) use ( $jobs_by_id ): int {
				$ts_a = (int) ( $jobs_by_id[ $a ]['backup_start_time'] ?? $jobs_by_id[ $a ]['created_at'] ?? 0 );
				$ts_b = (int) ( $jobs_by_id[ $b ]['backup_start_time'] ?? $jobs_by_id[ $b ]['created_at'] ?? 0 );
				return $ts_a <=> $ts_b;
			}
		);

		// Deletion cap: a misconfigured policy must degrade to "deleted less than intended",
		// never to a surprise bulk purge. Capping to the oldest half instead of skipping the
		// whole pass lets a legitimate backlog drain over a few passes instead of wedging
		// forever once it first crosses 50% (#1055).
		$deferred       = 0;
		$partition_size = \count( $runs );
		if ( $partition_size > 0 && \count( $candidate_delete ) > ( $partition_size * 0.5 ) ) {
			$allow_bulk = (bool) \apply_filters( 'backupridge_retention_allow_bulk_delete', false, $candidate_delete, $runs );
			if ( ! $allow_bulk ) {
				$planned          = \count( $candidate_delete );
				$candidate_delete = \array_slice( $candidate_delete, 0, (int) floor( $partition_size * 0.5 ) );
				$deferred         = $planned - \count( $candidate_delete );
				$cap_message      = \sprintf(
					'%s: %d of %d runs were due for deletion; capping this pass to the oldest %d (half the partition), remainder deferred to the next run',
					$cap_label,
					$planned,
					$partition_size,
					\count( $candidate_delete )
				);
				// A capped pass is a backlog draining by design, not a failure, so it is not a
				// backupridge_retention_error ("retention cleanup failed" notice) any more; the
				// remote passes made the same change in #1270. An updated install with a backlog
				// hits this on its first passes (#1558). The job log gets the deferred count
				// through backupridge_retention_records_pass_summary.
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( 'retention: ' . $cap_message );
				}
				/**
				 * Fires when a record-retention pass is capped to the oldest half of its pool.
				 *
				 * @since 1.49.2
				 *
				 * @param string $cap_message    Log-ready description of the cap.
				 * @param int    $planned        Runs that were due for deletion before capping.
				 * @param int    $partition_size Runs evaluated in the pool.
				 * @param int    $capped_count   Runs this pass will delete.
				 */
				\do_action( 'backupridge_retention_records_capped', $cap_message, $planned, $partition_size, \count( $candidate_delete ) );
			}
		}

		return [
			'candidate_delete' => $candidate_delete,
			'jobs_by_id'       => $jobs_by_id,
			'runs'             => $runs,
			'evaluated'        => $evaluated,
			'protected'        => $protected,
			'deferred'         => $deferred,
		];
	}

	/**
	 * Prune surplus completed backups down to the current retention policy at job start,
	 * deleting only their local archive/manifest files (#1101).
	 *
	 * This is the backstop for #1090 (apply a stricter policy at save time): it drains a
	 * surplus left by a retention_count reduction applied via WP-CLI or a filter, an import,
	 * or a save whose async enforcement never ran — at the moment the reclaimed space actually
	 * matters (the start of a job that is about to need it), instead of waiting up to 24h for
	 * the next `backupridge_cleanup` cron. With this in place peak local disk for a run becomes
	 * a deterministic N+1 (the incoming archive plus the N already-kept backups) rather than
	 * `old_count + 1`.
	 *
	 * Deliberately local-files-only: it never deletes the job record or remote copies.
	 * `cleanup_old_backups()` still owns full deletion (job record + remote archives, #409 item
	 * 4) for the same jobs the next time it runs — deleting a remote archive is live provider
	 * network I/O, and #232 exists precisely because an inline remote call like that stalled a
	 * pipeline on a slow/hung endpoint. A job whose local files this pass already removed is
	 * unaffected when that later pass reaches it: `delete_job_with_files()` already guards each
	 * unlink with `file_exists()`, so re-deleting an already-missing local file is a no-op, and
	 * in the meantime the job stays visible in Backup History as "fileless" (#1106) rather than
	 * orphaned, since its remote `storage_status` is untouched.
	 *
	 * Reuses {@see compute_retention_delete_candidates()} — the same pool filter that excludes
	 * incomplete jobs (no terminal status yet) is what keeps the in-flight job this method runs
	 * ahead of out of its own candidate list; there is no separate "in-flight job id" parameter
	 * to get wrong.
	 *
	 * Non-fatal by design: the caller (`BackupEngine::phase_init()`) already wraps this call in
	 * a try/catch so a retention failure never turns a backup that would otherwise succeed into
	 * a failed job, but local filesystem errors are swallowed here too rather than thrown.
	 *
	 * @since 1.39.0
	 *
	 * @return int Number of jobs whose local files were pruned.
	 */
	public function prune_surplus_local_files_at_job_start(): int {
		if ( (bool) \apply_filters( 'backupridge_retention_dry_run', false ) ) {
			return 0;
		}

		$candidates = $this->compute_retention_delete_candidates();
		$pruned     = 0;

		foreach ( $candidates['candidate_delete'] as $job_id ) {
			$job = $candidates['jobs_by_id'][ $job_id ] ?? null;
			if ( null === $job ) {
				continue;
			}
			if ( $this->delete_local_archive_files_only( $job ) ) {
				++$pruned;
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf( 'Retention: pruned surplus local files for job %s at job start (#1101)', (string) ( $job['id'] ?? '' ) )
					);
				}
			}
		}

		return $pruned;
	}

	/**
	 * Delete a job's local archive and manifest files without touching its job record, log,
	 * temp dir, or remote copies (#1101).
	 *
	 * Mirrors only the local-archive-file portion of {@see delete_job_with_files()}; the job
	 * record, remote archives, log file, and temp dir are left exactly as they are.
	 *
	 * @since 1.39.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return bool True if at least one local archive file existed and was removed.
	 */
	private function delete_local_archive_files_only( array $job ): bool {
		$archives = $job['archives'] ?? [];
		if ( empty( $archives ) && ! empty( $job['archive_path'] ) && \is_string( $job['archive_path'] ) ) {
			$archives = [ $job['archive_path'] ];
		}

		$deleted = false;
		foreach ( $archives as $archive_path ) {
			if ( \is_string( $archive_path ) && \file_exists( $archive_path ) ) {
				if ( @\unlink( $archive_path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup; matches delete_job_with_files().
					$deleted = true;
				}
			}
		}

		$manifest_path = $job['manifest_path'] ?? '';
		if ( \is_string( $manifest_path ) && \file_exists( $manifest_path ) ) {
			@\unlink( $manifest_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup; matches delete_job_with_files().
		}

		return $deleted;
	}

	/**
	 * Enforce the pre-update snapshot bucket's own retention (#780, part of epic #778).
	 *
	 * `type => 'pre_update'` jobs are excluded from {@see cleanup_old_backups()}'s pool
	 * entirely (a burst of plugin updates must never push a user's real scheduled/manual
	 * backups past their configured retention_count), so they need an independent cap of
	 * their own or they would otherwise accumulate on disk forever.
	 *
	 * Two caps, evaluated independently — a snapshot outside *either* is deleted:
	 * - **keep-last-N** (default 3, `backupridge_pre_update_retention_count`): bounds disk
	 *   growth from a burst of updates in a short window.
	 * - **max-age** (default 30 days, `backupridge_pre_update_retention_max_age_days`):
	 *   bounds how long a snapshot from an infrequently-updated site lingers unrolled-back.
	 *
	 * Pinned stems ({@see PinManager}) are protected here exactly as in
	 * cleanup_old_backups() — a user can pin a pre-update snapshot to keep it past either cap.
	 *
	 * A pre-update snapshot can also be promoted to an incremental stream's baseline (see
	 * so this must consult {@see TaskManager::get_protected_baseline_stems()} exactly as
	 * cleanup_old_backups() / cleanup_schedule_retention() / StorageManager::enforce_retention()
	 * do — otherwise a snapshot outside either cap is deleted out from under a surviving
	 * differential that still depends on it, leaving that differential unrestorable (#1191).
	 *
	 * @since 1.34.0
	 *
	 * @return void
	 */
	public function cleanup_pre_update_snapshots(): void {
		$this->cleanup_snapshot_bucket(
			'pre_update',
			\max( 0, (int) \apply_filters( 'backupridge_pre_update_retention_count', 3 ) ),
			\max( 0, (int) \apply_filters( 'backupridge_pre_update_retention_max_age_days', 30 ) )
		);
	}

	/**
	 * Enforce the pre-migration restore-point bucket's own retention (#323).
	 *
	 * Same shape as {@see cleanup_pre_update_snapshots()}: `type => 'pre_migration'` jobs are
	 * excluded from cleanup_old_backups()'s pool, so they get their own caps --
	 * keep-last-N (default 2, `backupridge_pre_migration_retention_count`) and max-age
	 * (default 30 days, `backupridge_pre_migration_retention_max_age_days`). Pinned stems
	 * are kept past both.
	 *
	 * @since 1.48.0
	 *
	 * @return void
	 */
	public function cleanup_pre_migration_snapshots(): void {
		$this->cleanup_snapshot_bucket(
			'pre_migration',
			\max( 0, (int) \apply_filters( 'backupridge_pre_migration_retention_count', 2 ) ),
			\max( 0, (int) \apply_filters( 'backupridge_pre_migration_retention_max_age_days', 30 ) )
		);
	}

	/**
	 * Apply keep-last-N + max-age caps to one snapshot job type's bucket.
	 *
	 * @since 1.48.0 Extracted from cleanup_pre_update_snapshots().
	 *
	 * @param string $type         Job type whose completed jobs form the bucket.
	 * @param int    $keep_count   Newest N kept.
	 * @param int    $max_age_days Older than this is deleted.
	 * @return void
	 */
	private function cleanup_snapshot_bucket( string $type, int $keep_count, int $max_age_days ): void {
		$result    = $this->task_manager->list_jobs( 1, 1000 );
		$snapshots = \array_filter(
			$result['jobs'],
			static function ( $j ) use ( $type ) {
				$s = $j['status'] ?? '';
				return ( $j['type'] ?? '' ) === $type && ( 'complete' === $s || 'complete_with_warnings' === $s );
			}
		);

		// Newest first: index position doubles as "how many are kept ahead of this one" for the count cap.
		\usort(
			$snapshots,
			static function ( $a, $b ) {
				$ts_a = (int) ( $a['backup_start_time'] ?? $a['created_at'] ?? 0 );
				$ts_b = (int) ( $b['backup_start_time'] ?? $b['created_at'] ?? 0 );
				return $ts_b <=> $ts_a;
			}
		);

		$protected_stems = array_fill_keys( $this->task_manager->get_protected_baseline_stems(), true );

		foreach ( PinManager::get_pinned_stems() as $pinned_stem ) {
			$protected_stems[ $pinned_stem ] = true;
		}

		$cutoff = \time() - ( $max_age_days * \DAY_IN_SECONDS );

		$index = 0;
		foreach ( $snapshots as $job_row ) {
			$stem = (string) ( $job_row['backup_name_stem'] ?? $job_row['backup_name'] ?? '' );
			if ( '' !== $stem && isset( $protected_stems[ $stem ] ) ) {
				++$index;
				continue;
			}
			$ts             = (int) ( $job_row['backup_start_time'] ?? $job_row['created_at'] ?? 0 );
			$within_count   = $index < $keep_count;
			$within_max_age = $ts >= $cutoff;
			if ( ! $within_count || ! $within_max_age ) {
				$this->delete_job_with_files( $job_row );
			}
			++$index;
		}
	}

	/**
	 * Trims the pre-update snapshot bucket immediately after a pre-update snapshot completes
	 * (#780), so a burst of same-day plugin updates self-trims instead of waiting for the
	 * next daily backupridge_cleanup pass. Does the same for the pre-migration bucket when
	 * a pre-migration restore point completes (#323).
	 *
	 * Called directly by BackupEngine::run(), right after transition_status() persists the
	 * job's final status -- not off the backupridge_backup_finalized hook, which fires too
	 * early (before that persistence) for a job to count itself in its own cleanup pass (#867).
	 *
	 * @since 1.34.0
	 *
	 * @param array<string, mixed> $job Finalized job.
	 * @return void
	 */
	public function maybe_cleanup_pre_update_snapshots( array $job ): void {
		if ( 'pre_update' === ( $job['type'] ?? '' ) ) {
			$this->cleanup_pre_update_snapshots();
		}
		if ( 'pre_migration' === ( $job['type'] ?? '' ) ) {
			$this->cleanup_pre_migration_snapshots();
		}
	}

	/**
	 *
	 * Deletes completed jobs for this schedule_id that the given retention policy would not
	 * keep. Routed through the same {@see RetentionPolicy} evaluator as cleanup_old_backups()
	 * and StorageManager::enforce_retention(), so a schedule's own policy can be a plain "keep
	 * last N" (`{last: N, daily: 0, weekly: 0, monthly: 0, yearly: 0}`), a full GFS spec, or the
	 * global effective policy resolved by the caller at enforcement time -- see
	 *
	 * Same protections as cleanup_old_backups(), scoped to this schedule's own job pool: a
	 * baseline a surviving incremental needs (#328), the newest full-site backup in this pool
	 * (#419), a backup the user has pinned "keep forever" (#421), and the same >50%-of-partition
	 * deletion cap (#413) so a misconfigured per-schedule policy degrades to "deleted less than
	 * intended" rather than a surprise bulk purge.
	 *
	 * @since 1.0.0
	 * @since 1.36.0 Takes a {@see RetentionPolicy} spec array instead of a bare retention_count
	 *               int, so a schedule can carry its own GFS tiers or inherit the global
	 *               effective policy (#415).
	 *
	 * @since 1.49.2 Honours the `backupridge_retention_dry_run` filter, fires
	 *               `backupridge_retention_records_pass_summary`, and is also run for every
	 *               schedule by {@see cleanup_old_backups()} (#1558).
	 *
	 * @param string                                                      $schedule_id    Schedule ID.
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int} $policy         Retention spec (see {@see RetentionPolicy}).
	 * @param callable|null                                               $on_job_deleted Optional callback after each pruned job.
	 * @return void
	 */
	public function cleanup_schedule_retention( string $schedule_id, array $policy, ?callable $on_job_deleted = null ): void {
		$this->enforce_schedule_pool(
			$schedule_id,
			$policy,
			$this->list_jobs_for_retention(),
			(bool) \apply_filters( 'backupridge_retention_dry_run', false ),
			$on_job_deleted
		);
	}

	/**
	 * Purge failed/aborted job records older than the configured log retention window.
	 *
	 * Failed and aborted backups never count toward `retention_count` (see {@see cleanup_old_backups()}),
	 * so without an independent housekeeping step they accumulate in the Backup History table forever.
	 * This method deletes their job records, log files, and any leftover temp dir once they are older
	 * than `log_retention_days` (default 30). The window is aligned with log retention so a backup's
	 * record and its log expire together.
	 *
	 * Running/queued/pending jobs are never touched — only terminal-failure states.
	 *
	 * @since 1.24.0
	 *
	 * @return void
	 */
	public function purge_old_failed_jobs(): void {
		$settings     = \get_option( 'backupridge_settings', [] );
		$max_age_days = (int) ( $settings['log_retention_days'] ?? 30 );
		if ( $max_age_days < 1 ) {
			return;
		}
		$cutoff = \time() - ( $max_age_days * \DAY_IN_SECONDS );

		$result = $this->task_manager->list_jobs( 1, 1000 );
		$jobs   = \is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];

		$deleted = 0;
		foreach ( $jobs as $job ) {
			if ( ! \is_array( $job ) ) {
				continue;
			}
			$status = $job['status'] ?? '';
			if ( 'failed' !== $status && 'aborted' !== $status ) {
				continue;
			}
			$reference_ts = (int) ( $job['updated_at'] ?? $job['created_at'] ?? 0 );
			if ( 0 === $reference_ts || $reference_ts >= $cutoff ) {
				continue;
			}
			$this->delete_job_with_files( $job );
			++$deleted;
		}

		if ( $deleted > 0 && \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'Failed-job purge: removed %d failed/aborted record(s) older than %d days.',
					$deleted,
					$max_age_days
				)
			);
		}
	}

	/**
	 * Sweep unclaimed job temp directories under uploads/backupridge/tmp.
	 *
	 * Driven by the filesystem, not by job records. A job killed hard — PHP fatal, OOM, or
	 * the host killing the process mid-run — runs no handler at all, and if its record is
	 * missing or in a state {@see purge_old_failed_jobs()} does not match, nothing else ever
	 * removes its tmp dir. Runs on the daily cleanup cron and again at the start of every
	 * backup, which is the moment it matters most: a job about to write several GB into this
	 * directory should not find hundreds of MB of dead weight already in it (#605).
	 *
	 * A directory is removed only when both hold:
	 *  - no live (non-terminal) job claims it, and
	 *  - nothing inside it has been written for ORPHANED_TEMP_DIR_MAX_AGE seconds.
	 *
	 * The walk itself lives in {@see TempDirInventory} so this sweep and the admin UI's
	 * listing plus manual reclaim (#621) judge "orphaned" by one shared implementation.
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	public function purge_orphaned_temp_dirs(): void {
		/**
		 * Filter the age at which an unclaimed job temp directory is swept.
		 *
		 * @since 1.33.0
		 *
		 * @param int $max_age Age in seconds. 0 disables the sweep.
		 */
		$max_age = (int) \apply_filters( 'backupridge_orphaned_temp_dir_max_age', self::ORPHANED_TEMP_DIR_MAX_AGE );
		if ( $max_age < 1 ) {
			return;
		}

		$result = ( new TempDirInventory( $this->task_manager ) )->purge( $max_age );

		if ( $result['removed'] > 0 && \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'Orphaned temp sweep: removed %d unclaimed job temp dir(s), reclaiming %d bytes (idle > %d seconds).',
					$result['removed'],
					$result['freed'],
					$max_age
				)
			);
		}
	}

	/**
	 * Health check (backupridge_health_check fires twice daily).
	 *
	 *
	 * @return void
	 */
	public function health_check(): void {
		$settings = \get_option( 'backupridge_settings', [] );

		// 1. Verify main backup is scheduled.
		if ( ! empty( $settings['schedule_enabled'] ) && ! \wp_next_scheduled( 'backupridge_main_backup' ) ) {
			$this->recover_missing_main_backup_schedule( $settings );
		}

		// 2. Verify cleanup is scheduled.
		if ( ! \wp_next_scheduled( 'backupridge_cleanup' ) ) {
			\wp_schedule_event( \time(), 'daily', 'backupridge_cleanup' );
		}

		// 3. Delete stale lock files.
		$max_interval = (int) ( $settings['resume_interval_max'] ?? 900 );
		$stale_age    = $max_interval * 2;
		$this->purge_stale_files( '.lock-*', $stale_age );

		// 4. Delete stale abort flags.
		$this->purge_stale_files( '.abort-*', 3600 );

		// 5. Purge old logs.
		$log_days = (int) ( $settings['log_retention_days'] ?? 30 );
		$this->purge_old_logs( $log_days );

		// 6. Ensure backup watchdog is scheduled (every minute for reliable resumption).
		\add_filter( 'cron_schedules', [ self::class, 'register_intervals' ], 30 );
		$this->ensure_watchdog_scheduled();

		// 7. Test storage connections and mark providers available/unavailable.
		\do_action( 'backupridge_storage_connection_check' );

		// AdvancedScheduler never registers to consume 'backupridge_scheduled_backup' events,
		// but WP-Cron reschedules a recurring event's next run regardless of whether anything
		// is hooked to it -- any events left over from before a downgrade would otherwise keep
		// firing into the void forever. The hook name is hardcoded (matching
		// Deactivator::CRON_HOOKS) rather than referencing AdvancedScheduler::HOOK, since that
		// advanced schedules unless a licensed Pro build's gate says otherwise.
		$scheduling_gate_enabled = false;
		if ( ! $scheduling_gate_enabled ) {
			\wp_unschedule_hook( 'backupridge_scheduled_backup' );
		}
	}

	/**
	 * Fields that determine when backupridge_main_backup fires. save_schedule() only
	 * clears + re-derives the cron event when one of these actually changed vs the
	 * previously persisted settings (#1048) -- otherwise a settings save on an unrelated
	 * tab would yank an already-correctly-scheduled backup forward.
	 *
	 * @var string[]
	 */
	private const SCHEDULE_TIMING_FIELDS = [
		'schedule_enabled',
		'schedule_timing_mode',
		'schedule_frequency',
		'schedule_start_time',
		'schedule_weekday',
		'schedule_month_day',
		'schedule_cron_expression',
	];

	/**
	 * Whether any field that affects when backupridge_main_backup fires differs
	 * between the new and previously persisted settings.
	 *
	 * @param array<string, mixed> $settings          New settings.
	 * @param array<string, mixed> $previous_settings Previously persisted settings ([] treats everything as changed).
	 * @return bool
	 */
	private function schedule_timing_changed( array $settings, array $previous_settings ): bool {
		foreach ( self::SCHEDULE_TIMING_FIELDS as $field ) {
			if ( ( $settings[ $field ] ?? null ) !== ( $previous_settings[ $field ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Save schedule configuration and update cron events
	 *
	 *
	 * @param array<string, mixed> $settings          Settings array.
	 * @param array<string, mixed> $previous_settings Previously persisted settings, used to detect whether
	 *                                                 scheduling-relevant fields actually changed. Pass [] (the
	 *                                                 default) to always clear + re-derive the cron event.
	 * @return void
	 */
	public function save_schedule( array $settings, array $previous_settings = [] ): void {
		// Ensure custom intervals are registered before scheduling.
		\add_filter( 'cron_schedules', [ self::class, 'register_intervals' ], 30 );

		$schedule_enabled    = ! empty( $settings['schedule_enabled'] );
		$currently_scheduled = false !== \wp_next_scheduled( 'backupridge_main_backup' );
		$needs_reschedule    = $this->schedule_timing_changed( $settings, $previous_settings ) || ! $currently_scheduled;

		if ( ! $schedule_enabled ) {
			// Clear existing main backup event when scheduling is (or remains) disabled.
			if ( $currently_scheduled ) {
				\wp_clear_scheduled_hook( 'backupridge_main_backup' );
			}
		} elseif ( $needs_reschedule ) {
			// Clear + re-derive only when a scheduling-relevant field changed or the event is
			// missing (self-heal); otherwise leave the existing, correctly-timed event alone.
			\wp_clear_scheduled_hook( 'backupridge_main_backup' );

			$timing_mode = $settings['schedule_timing_mode'] ?? 'preset';
			if ( 'cron' === $timing_mode ) {
				$this->schedule_next_main_backup_cron_if_needed( $settings );
			} else {
				$recurrence = $settings['schedule_frequency'] ?? 'backupridge_daily';

				// Verify the recurrence exists in available schedules.
				$schedules = \wp_get_schedules();
				if ( ! isset( $schedules[ $recurrence ] ) ) {
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log( 'WBP: Invalid recurrence "' . $recurrence . '" - cannot schedule backup event.' );
					}
					return;
				}

				$start_time = isset( $settings['schedule_start_time'] ) ? \trim( (string) $settings['schedule_start_time'] ) : '';
				// A blank start time falls back to "one interval from now" (matches
				// recover_missing_main_backup_schedule()'s fallback) rather than an
				// almost-immediate time()+60, which ignored the configured frequency (#1048).
				$next_ts = '' !== $start_time
					? $this->calculate_next_main_backup_run_timestamp( $recurrence, $start_time, $settings )
					: \time() + (int) $schedules[ $recurrence ]['interval'];

				$result = \wp_schedule_event( $next_ts, $recurrence, 'backupridge_main_backup' );
				if ( false === $result && \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( 'WBP: Failed to schedule backup event with recurrence "' . $recurrence . '".' );
				}
			}
		}

		// Ensure cleanup is scheduled (daily).
		if ( ! \wp_next_scheduled( 'backupridge_cleanup' ) ) {
			\wp_schedule_event( \time(), 'daily', 'backupridge_cleanup' );
		}

		// Ensure health check is scheduled (twice daily).
		if ( ! \wp_next_scheduled( 'backupridge_health_check' ) ) {
			\wp_schedule_event( \time(), 'twicedaily', 'backupridge_health_check' );
		}

		// Ensure watchdog is scheduled (every minute) for running-job oversight.
		\add_filter( 'cron_schedules', [ self::class, 'register_intervals' ], 30 );
		$this->ensure_watchdog_scheduled();
	}

	/**
	 * Recover main backup schedule when the cron entry is missing.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return void
	 */
	private function recover_missing_main_backup_schedule( array $settings ): void {
		if ( empty( $settings['schedule_enabled'] ) ) {
			return;
		}
		$timing_mode = $settings['schedule_timing_mode'] ?? 'preset';
		if ( 'cron' === $timing_mode ) {
			$this->schedule_next_main_backup_cron_if_needed( $settings );
			return;
		}
		\add_filter( 'cron_schedules', [ self::class, 'register_intervals' ], 30 );
		$recurrence = $settings['schedule_frequency'] ?? 'backupridge_daily';
		$schedules  = \wp_get_schedules();
		if ( ! isset( $schedules[ $recurrence ] ) ) {
			return;
		}
		$start_time = isset( $settings['schedule_start_time'] ) ? \trim( (string) $settings['schedule_start_time'] ) : '';
		if ( '' !== $start_time ) {
			$next_ts = $this->calculate_next_main_backup_run_timestamp( $recurrence, $start_time, $settings );
			\wp_schedule_event( $next_ts, $recurrence, 'backupridge_main_backup' );
		} else {
			\wp_schedule_event( \time() + (int) $schedules[ $recurrence ]['interval'], $recurrence, 'backupridge_main_backup' );
		}
	}

	/**
	 * Schedule the next single WP-Cron event for main backup when using a cron expression.
	 *
	 * @param array<string, mixed>|null $settings Optional settings; defaults to saved option.
	 * @return void
	 */
	private function schedule_next_main_backup_cron_if_needed( ?array $settings = null ): void {
		if ( null === $settings ) {
			$settings = \get_option( 'backupridge_settings', [] );
		}
		if ( empty( $settings['schedule_enabled'] ) ) {
			return;
		}
		if ( 'cron' !== ( $settings['schedule_timing_mode'] ?? 'preset' ) ) {
			return;
		}
		$expr = \trim( (string) ( $settings['schedule_cron_expression'] ?? '' ) );
		if ( '' === $expr || ! $this->cron_expression_is_valid( $expr ) ) {
			return;
		}
		\wp_clear_scheduled_hook( 'backupridge_main_backup' );
		$next = $this->cron_expression_next_timestamp( $expr );
		if ( $next > \time() ) {
			\wp_schedule_single_event( $next, 'backupridge_main_backup' );
		}
	}

	/**
	 * Whether a cron expression is valid.
	 *
	 * @param string $expression Five-field expression.
	 * @return bool True if valid.
	 */
	private function cron_expression_is_valid( string $expression ): bool {
		$trimmed = \trim( $expression );
		if ( '' === $trimmed ) {
			return false;
		}
		try {
			CronExpression::factory( $trimmed );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Next run timestamp for a cron expression in the site timezone.
	 *
	 * @param string $expression Five-field cron expression.
	 * @return int Unix timestamp.
	 */
	private function cron_expression_next_timestamp( string $expression ): int {
		$cron = CronExpression::factory( \trim( $expression ) );
		$from = $this->site_now_immutable( \wp_timezone() );
		// Pass the same timezone name WordPress uses for wp_date(); the library converts
		$tz_name = \wp_timezone_string();
		$next    = $cron->getNextRunDate( $from, 0, false, $tz_name );
		return (int) $next->getTimestamp();
	}

	/**
	 * Current moment as DateTimeImmutable using WordPress site time (wp_timezone()).
	 *
	 * @param \DateTimeZone $timezone Site timezone (must match wp_timezone()); used when current_datetime() is unavailable.
	 * @return \DateTimeImmutable Now in the site timezone context.
	 */
	private function site_now_immutable( \DateTimeZone $timezone ): \DateTimeImmutable {
		if ( \function_exists( '\current_datetime' ) ) {
			return \current_datetime();
		}
		return new \DateTimeImmutable( 'now', $timezone );
	}

	/**
	 * Calendar date and clock time in the site timezone (avoids DateTime::setTime offset quirks; see dragonmantank/cron-expression and PHP #81074).
	 *
	 * @param \DateTimeZone $timezone Site timezone.
	 * @param int           $year     Year.
	 * @param int           $month    Month 1-12.
	 * @param int           $day      Day of month.
	 * @param int           $hour     Hour 0-23.
	 * @param int           $minute   Minute 0-59.
	 * @return \DateTimeImmutable Local wall time.
	 */
	private function local_datetime_immutable( \DateTimeZone $timezone, int $year, int $month, int $day, int $hour, int $minute ): \DateTimeImmutable {
		$str = \sprintf( '%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute );
		$dt  = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $str, $timezone );
		if ( false === $dt ) {
			return ( new \DateTimeImmutable( 'now', $timezone ) )->setDate( $year, $month, $day )->setTime( $hour, $minute, 0 );
		}
		return $dt;
	}

	/**
	 * Next occurrence of a weekday at a given local time.
	 *
	 * @param \DateTimeZone $timezone Site timezone.
	 * @param int           $hour     Hour 0-23.
	 * @param int           $minute   Minute 0-59.
	 * @param int           $weekday_n Weekday 1 (Monday) through 7 (Sunday).
	 * @return \DateTime Candidate datetime.
	 */
	private function next_weekday_occurrence( \DateTimeZone $timezone, int $hour, int $minute, int $weekday_n ): \DateTime {
		$weekday_n = min( 7, max( 1, $weekday_n ) );
		$now       = $this->site_now_immutable( $timezone );
		$date_part = $now->format( 'Y-m-d' );
		$candidate = \DateTimeImmutable::createFromFormat(
			'!Y-m-d H:i:s',
			$date_part . \sprintf( ' %02d:%02d:00', $hour, $minute ),
			$timezone
		);
		if ( false === $candidate ) {
			$candidate = $now->setTime( $hour, $minute, 0 );
		}
		$dow        = (int) $candidate->format( 'N' );
		$days_ahead = $weekday_n - $dow;
		if ( $days_ahead < 0 ) {
			$days_ahead += 7;
		}
		if ( 0 === $days_ahead && $candidate->getTimestamp() <= $now->getTimestamp() ) {
			$days_ahead = 7;
		}
		if ( $days_ahead > 0 ) {
			$candidate = $candidate->modify( '+' . $days_ahead . ' days' );
		}
		return \DateTime::createFromImmutable( $candidate );
	}

	/**
	 * Next occurrence of a calendar day-of-month at a given local time.
	 *
	 * @param \DateTimeZone $timezone Site timezone.
	 * @param int           $hour Hour.
	 * @param int           $minute Minute.
	 * @param int           $day_of_month Day 1-31 (clamped to month length).
	 * @return \DateTime Candidate datetime.
	 */
	private function next_month_day_occurrence( \DateTimeZone $timezone, int $hour, int $minute, int $day_of_month ): \DateTime {
		$day_of_month = min( 31, max( 1, $day_of_month ) );
		$now          = $this->site_now_immutable( $timezone );
		$year         = (int) $now->format( 'Y' );
		$month        = (int) $now->format( 'n' );
		$dim          = (int) $now->format( 't' );
		$use_day      = min( $day_of_month, $dim );
		$candidate    = $this->local_datetime_immutable( $timezone, $year, $month, $use_day, $hour, $minute );
		if ( $candidate->getTimestamp() <= $now->getTimestamp() ) {
			$cursor    = $now->modify( 'first day of next month' );
			$year      = (int) $cursor->format( 'Y' );
			$month     = (int) $cursor->format( 'n' );
			$dim       = (int) $cursor->format( 't' );
			$use_day   = min( $day_of_month, $dim );
			$candidate = $this->local_datetime_immutable( $timezone, $year, $month, $use_day, $hour, $minute );
		}
		return \DateTime::createFromImmutable( $candidate );
	}

	/**
	 * Calculate the next `backupridge_main_backup` timestamp aligned to schedule_start_time.
	 *
	 * @since 1.16.3
	 *
	 * @param string               $recurrence      WP-Cron recurrence slug (e.g. backupridge_daily).
	 * @param string               $start_time_hhmm Start time in `HH:MM` (site local timezone).
	 * @param array<string, mixed> $settings        Settings (weekday / month day for weekly+).
	 *
	 * @return int Unix timestamp for the next run.
	 */
	private function calculate_next_main_backup_run_timestamp( string $recurrence, string $start_time_hhmm, array $settings = [] ): int {
		$timezone = \wp_timezone();

		$parts = \explode( ':', $start_time_hhmm );
		if ( 2 !== \count( $parts ) ) {
			return \time() + 60;
		}
		$hour   = (int) $parts[0];
		$minute = (int) $parts[1];

		$weekday_n = isset( $settings['schedule_weekday'] ) ? (int) $settings['schedule_weekday'] : 1;
		$weekday_n = min( 7, max( 1, $weekday_n ) );
		$month_day = isset( $settings['schedule_month_day'] ) ? (int) $settings['schedule_month_day'] : 1;
		$month_day = min( 31, max( 1, $month_day ) );

		if ( 'backupridge_weekly' === $recurrence || 'backupridge_fortnightly' === $recurrence ) {
			$candidate = $this->next_weekday_occurrence( $timezone, $hour, $minute, $weekday_n );
			return (int) $candidate->getTimestamp();
		}

		if ( 'backupridge_monthly' === $recurrence ) {
			$candidate = $this->next_month_day_occurrence( $timezone, $hour, $minute, $month_day );
			return (int) $candidate->getTimestamp();
		}

		$now       = $this->site_now_immutable( $timezone );
		$date_part = $now->format( 'Y-m-d' );
		$candidate = \DateTimeImmutable::createFromFormat(
			'!Y-m-d H:i:s',
			$date_part . \sprintf( ' %02d:%02d:00', $hour, $minute ),
			$timezone
		);
		if ( false === $candidate ) {
			$candidate = $now->setTime( $hour, $minute, 0 );
		}

		if ( $candidate->getTimestamp() <= $now->getTimestamp() ) {
			$interval = new \DateInterval( 'PT1H' );
			switch ( $recurrence ) {
				case 'backupridge_hourly':
					$interval = new \DateInterval( 'PT1H' );
					break;
				case 'backupridge_2hours':
					$interval = new \DateInterval( 'PT2H' );
					break;
				case 'backupridge_4hours':
					$interval = new \DateInterval( 'PT4H' );
					break;
				case 'backupridge_6hours':
					$interval = new \DateInterval( 'PT6H' );
					break;
				case 'backupridge_8hours':
					$interval = new \DateInterval( 'PT8H' );
					break;
				case 'backupridge_12hours':
					$interval = new \DateInterval( 'PT12H' );
					break;
				case 'backupridge_daily':
					$interval = new \DateInterval( 'P1D' );
					break;
				case 'backupridge_weekly':
					$interval = new \DateInterval( 'P7D' );
					break;
				case 'backupridge_fortnightly':
					$interval = new \DateInterval( 'P14D' );
					break;
				case 'backupridge_monthly':
					$interval = new \DateInterval( 'P1M' );
					break;
			}
			$candidate = $candidate->add( $interval );
		}

		return (int) $candidate->getTimestamp();
	}

	/**
	 * Ensure backupridge_backup_watchdog is scheduled on backupridge_1min (migrate from backupridge_2min if present).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function ensure_watchdog_scheduled(): void {
		$next = \wp_next_scheduled( 'backupridge_backup_watchdog' );
		if ( $next ) {
			$event = \wp_get_scheduled_event( 'backupridge_backup_watchdog' );
			if ( $event && isset( $event->schedule ) && 'backupridge_2min' === $event->schedule ) {
				\wp_clear_scheduled_hook( 'backupridge_backup_watchdog' );
				$next = false;
			}
		}
		if ( ! $next ) {
			\wp_schedule_event( \time() + 60, 'backupridge_1min', 'backupridge_backup_watchdog' );
		}
	}

	/**
	 * Fix cron spawn URL and allow spawn to complete when inside a cron run.
	 *
	 * 1. URL fix: In Docker/port-mapped setups, site_url() may be http://localhost:8080.
	 *    From inside the container nothing listens on 8080, so the spawn fails and cron
	 *    never runs on page load. Rewrite the request URL to use port 80 so the spawn
	 *    succeeds and due events (e.g. backupridge_main_backup) run.
	 * 2. When already inside a cron run (DOING_CRON), make the spawn blocking with a
	 *    long timeout so the backup resumption chain can complete.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $request        Cron request array (url, key, args).
	 * @param string               $_doing_wp_cron Timestamp lock for the cron run (required by filter signature; not used here).
	 * @return array<string, mixed> Modified request.
	 */
	public function allow_cron_spawn_to_complete( array $request, string $_doing_wp_cron ): array {
		// Fix spawn URL so it is reachable from inside the server (e.g. Docker: use port 80).
		if ( ! empty( $request['url'] ) && \is_string( $request['url'] ) ) {
			$parsed = \wp_parse_url( $request['url'] );
			if ( ! empty( $parsed['port'] ) && 80 !== (int) $parsed['port'] ) {
				$scheme         = $parsed['scheme'] ?? 'http';
				$host           = $parsed['host'] ?? 'localhost';
				$path           = $parsed['path'] ?? '/wp-cron.php';
				$query          = isset( $parsed['query'] ) ? '?' . $parsed['query'] : '';
				$request['url'] = $scheme . '://' . $host . $path . $query;
			}
		}

		if ( \defined( 'DOING_CRON' ) && \DOING_CRON && isset( $request['args'] ) && \is_array( $request['args'] ) ) {
			$request['args']['timeout']  = 300;
			$request['args']['blocking'] = true;
		}
		return $request;
	}

	/**
	 * Get next scheduled run time
	 *
	 * @return array<string, mixed> Keys: utc (int), local (`Y-m-d H:i:s` site TZ), local_display (site TZ per date/time format and locale).
	 */
	public function get_next_run(): array {
		$utc_timestamp = \wp_next_scheduled( 'backupridge_main_backup' );
		if ( false === $utc_timestamp ) {
			return [
				'utc'           => null,
				'local'         => null,
				'local_display' => null,
			];
		}

		// Convert UTC to local time (same zone as wp_date() via wp_timezone()).
		$timezone = \wp_timezone();
		$datetime = new \DateTime( '@' . $utc_timestamp, new \DateTimeZone( 'UTC' ) );
		$datetime->setTimezone( $timezone );
		$local_formatted = $datetime->format( 'Y-m-d H:i:s' );

		$date_format   = \get_option( 'date_format' );
		$time_format   = \get_option( 'time_format' );
		$local_display = \wp_date( $date_format . ' ' . $time_format, $utc_timestamp );

		return [
			'utc'           => $utc_timestamp,
			'local'         => $local_formatted,
			'local_display' => $local_display,
		];
	}

	/**
	 * Test WP-Cron health and return diagnostic data for the Test WP-Cron UI.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Keys: wp_cron_disabled, events, next_run, warnings.
	 */
	public function test_cron(): array {
		$wp_cron_disabled = \defined( 'DISABLE_WP_CRON' ) && \DISABLE_WP_CRON;

		$hooks       = [ 'backupridge_main_backup', 'backupridge_cleanup', 'backupridge_health_check' ];
		$events      = [];
		$date_format = \get_option( 'date_format' );
		$time_format = \get_option( 'time_format' );
		foreach ( $hooks as $hook ) {
			$next             = \wp_next_scheduled( $hook );
			$next_run_display = null;
			if ( false !== $next ) {
				$next_run_display = \wp_date( $date_format . ' ' . $time_format, $next );
			}
			$events[ $hook ] = [
				'scheduled'          => false !== $next,
				'next_run'           => false !== $next ? $next : null,
				'next_run_display'   => $next_run_display,
			];
		}

		$next_run = $this->get_next_run();
		$warnings = [];

		if ( $wp_cron_disabled ) {
			$warnings[] = \__( 'WP-Cron is disabled. Use system cron to trigger wp-cron.php for scheduled backups.', 'backupridge' );
		}

		$settings = \get_option( 'backupridge_settings', [] );
		if ( ! empty( $settings['schedule_enabled'] ) && ! \wp_next_scheduled( 'backupridge_main_backup' ) ) {
			$warnings[] = \__( 'Scheduled backups are enabled but the main backup event is not scheduled.', 'backupridge' );
		}

		$main_next = \wp_next_scheduled( 'backupridge_main_backup' );
		if ( false !== $main_next && $main_next < \time() ) {
			$warnings[] = \__( 'Next scheduled backup is overdue. WP-Cron runs on page load; ensure traffic or use system cron.', 'backupridge' );
		}

		return [
			'wp_cron_disabled' => $wp_cron_disabled,
			'events'           => $events,
			'next_run'         => $next_run,
			'warnings'         => $warnings,
		];
	}

	/**
	 * Trigger WP-Cron via HTTP so overdue events run.
	 *
	 * Sets the doing_cron transient to match the doing_wp_cron URL parameter so
	 * wp-cron.php's lock check passes and events actually run (WordPress requires
	 * this match). When blocking is true, waits for the request so the backup
	 * resumption chain can progress.
	 *
	 * In Docker or port-mapped setups, loopback may fail; use the backupridge_cron_trigger_url
	 * filter to supply a URL the server can reach (e.g. http://localhost/wp-cron.php).
	 *
	 * @since 1.0.0
	 *
	 * @param bool $blocking If true, wait for the request (up to 300s). Default false.
	 * @return bool True if the request was sent (or completed when blocking).
	 */
	public static function trigger_cron_now( bool $blocking = false ): bool {
		if ( \defined( 'DISABLE_WP_CRON' ) && \DISABLE_WP_CRON ) {
			return false;
		}

		// WordPress wp-cron.php only runs when doing_wp_cron matches the doing_cron transient.
		// Set the transient first (same as spawn_cron) so the request is allowed to run.
		$doing_wp_cron = \sprintf( '%.22F', \microtime( true ) );
		$lock_timeout  = \defined( 'WP_CRON_LOCK_TIMEOUT' ) ? (int) \WP_CRON_LOCK_TIMEOUT : 60;
		\set_transient( 'doing_cron', $doing_wp_cron, $blocking ? \max( 300, $lock_timeout ) : $lock_timeout );

		$base_url = \apply_filters( 'backupridge_cron_trigger_url', \site_url( 'wp-cron.php' ) );
		$url      = \add_query_arg( 'doing_wp_cron', $doing_wp_cron, $base_url );
		$args     = [
			'timeout'   => $blocking ? 300 : 0.01,
			'blocking'  => $blocking,
			// 'https_local_ssl_verify' is a long-standing WordPress core filter for local loopback
			// SSL verification — this apply_filters() CONSUMES the existing WP core hook, it does
			// not register a new plugin-prefixed hook. PHPCS cannot distinguish the two.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Consuming existing WordPress core filter, not registering a plugin hook.
			'sslverify' => \apply_filters( 'https_local_ssl_verify', false ),
		];
		$args     = \apply_filters( 'backupridge_trigger_cron_args', $args );
		$response = \wp_remote_get( $url, $args );

		// Fallback: in Docker/port-mapped setups, site_url may use host port (e.g. :8080)
		// which is not reachable from inside the container. Retry with same host and path, port 80.
		if ( \is_wp_error( $response ) ) {
			$parsed = \wp_parse_url( $base_url );
			if ( ! empty( $parsed['port'] ) && 80 !== (int) $parsed['port'] ) {
				$path     = $parsed['path'] ?? '/wp-cron.php';
				$host_80  = ( $parsed['scheme'] ?? 'http' ) . '://' . ( $parsed['host'] ?? 'localhost' );
				$url_80   = \add_query_arg( 'doing_wp_cron', $doing_wp_cron, $host_80 . $path );
				$response = \wp_remote_get( $url_80, $args );
			}
		}
		if ( \is_wp_error( $response ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Schedule monitor event for a backup job
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function schedule_monitor( string $job_id ): void {
		if ( ! \wp_next_scheduled( 'backupridge_backup_monitor', [ $job_id ] ) ) {
			\wp_schedule_single_event( \time() + 600, 'backupridge_backup_monitor', [ $job_id ] );
		}
	}

	/**
	 * Get scheduled destinations from settings
	 *
	 * @param array<string, mixed> $settings Settings array.
	 * @return array<string> Array of destination provider IDs.
	 */
	private function get_scheduled_destinations( array $settings ): array {
		return $settings['schedule_storage'] ?? [ 'local' ];
	}

	/**
	 * Map schedule_backup_type to backup_components array
	 *
	 * @param string               $backup_type Backup type ('files+db', 'files', 'db').
	 * @param array<string, mixed> $settings    Settings array.
	 * @return array<string, bool> Backup components array.
	 */
	private function map_backup_type_to_components( string $backup_type, array $settings ): array {
		$raw = $settings['components'] ?? [
			'database'         => true,
			'themes'           => true,
			'plugins'          => true,
			'uploads'          => true,
			'wp_content_other' => true,
			'wp_core'          => true,
		];
		$default_components = [
			'database'         => (bool) ( $raw['database'] ?? true ),
			'themes'           => (bool) ( $raw['themes'] ?? true ),
			'plugins'          => (bool) ( $raw['plugins'] ?? true ),
			'uploads'          => (bool) ( $raw['uploads'] ?? true ),
			'wp_content_other' => (bool) ( $raw['wp_content_other'] ?? $raw['other'] ?? true ),
			'wp_core'          => (bool) ( $raw['wp_core'] ?? $raw['core'] ?? true ),
		];

		switch ( $backup_type ) {
			case 'db':
				return [
					'database'         => true,
					'themes'           => false,
					'plugins'          => false,
					'uploads'          => false,
					'wp_content_other' => false,
					'wp_core'          => false,
				];
			case 'files':
				return [
					'database'         => false,
					'themes'           => $default_components['themes'],
					'plugins'          => $default_components['plugins'],
					'uploads'          => $default_components['uploads'],
					'wp_content_other' => $default_components['wp_content_other'],
					'wp_core'          => $default_components['wp_core'],
				];
			case 'files+db':
			default:
				return $default_components;
		}
	}

	/**
	 * Delete job and associated archive files, log, and temp dir.
	 *
	 * Removes the job record so the backup history table no longer shows this entry.
	 *
	 * Remote archive copies are deleted BEFORE the job record (#409 item 4): once the job
	 * record is gone, its stem disappears from
	 * {@see \BackupRidge\Storage\StorageManager::get_complete_job_run_map()} forever, and any
	 * surviving remote archive for that stem becomes an unprunable orphan —
	 * {@see \BackupRidge\Storage\StorageManager::enforce_retention()} would skip it (never
	 * counted, never deleted) on every future retention pass. Deleting remote first means the
	 * stem never has to outlive its last local trace. This ordering applies equally to
	 * {@see purge_old_failed_jobs()}, which also calls this method.
	 *
	 * That ordering only helps if the remote delete actually succeeded (#1422): when a
	 * destination is unreachable the whole job (record, local files, log) is kept and retried on
	 * the next pass, up to {@see REMOTE_DELETE_GIVE_UP_SECONDS}, after which the prune proceeds
	 * with a loud job-log warning rather than pinning the record forever.
	 *
	 * @since 1.49.2 Returns whether the job record was actually removed (#1558), so the
	 *               retention passes can report deleted versus planned.
	 *
	 * @param array<string, mixed> $job Job array.
	 * @return bool True when the job record is gone; false when it was kept (no id, a deferred
	 *              remote delete, or a database failure).
	 */
	private function delete_job_with_files( array $job ): bool {
		$job_id = $job['id'] ?? '';
		if ( empty( $job_id ) ) {
			return false;
		}

		$failed_destinations = $this->delete_remote_archives_before_job_record_removed( $job );
		if ( ! empty( $failed_destinations ) && $this->defer_job_removal_for_failed_remote_delete( $job, $failed_destinations ) ) {
			return false;
		}

		// Remove the job record first. If the database layer fails, do not delete archive files
		// (avoids orphaned UI entries or missing files when delete_option silently fails).
		$this->task_manager->delete_job( $job_id );
		if ( null !== $this->task_manager->get_job( $job_id ) ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'Retention cleanup: delete_job did not remove job %s; skipping file deletion.',
						(string) $job_id
					)
				);
			}
			return false;
		}

		// Delete archive files only after the job record is gone.
		$archives = $job['archives'] ?? [];
		if ( empty( $archives ) && ! empty( $job['archive_path'] ) && \is_string( $job['archive_path'] ) ) {
			$archives = [ $job['archive_path'] ];
		}

		foreach ( $archives as $archive_path ) {
			if ( \is_string( $archive_path ) && \file_exists( $archive_path ) ) {
				@\unlink( $archive_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup; file may have been deleted already by another process.
			}
		}

		// Delete manifest if exists.
		$manifest_path = $job['manifest_path'] ?? '';
		if ( \is_string( $manifest_path ) && \file_exists( $manifest_path ) ) {
			@\unlink( $manifest_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup; file may have been deleted already by another process.
		}

		$this->delete_job_log( $job );

		$this->delete_job_temp_dir( $job );

		return true;
	}

	/**
	 * Decide whether a pruned job must be kept because its remote copies could not be deleted (#1422).
	 *
	 * Records the first-failure timestamp on the job, writes the outcome to the job's own log
	 * (the debug log is off in production) and raises `backupridge_retention_error` for the admin
	 * notice. Returns false once the give-up window has elapsed, so a permanently dead
	 * destination (revoked app, deleted account) cannot pin records forever; that prune is
	 * logged as an accepted orphan instead of being silent.
	 *
	 * @since 1.45.3
	 * @since 1.49.0 Names the destination, carries the provider's error and aggregates per destination (#1525).
	 *
	 * @param array<string, mixed>  $job                 Job array.
	 * @param array<string, string> $failed_destinations Provider ID => the provider's error ('' when unknown) for
	 *                                                   each destination whose remote copies survive.
	 * @return bool True when the caller must keep the job; false when it may proceed with the prune.
	 */
	private function defer_job_removal_for_failed_remote_delete( array $job, array $failed_destinations ): bool {
		$job_id  = (string) ( $job['id'] ?? '' );
		$now     = \time();
		$since   = (int) ( $job['remote_delete_pending_since'] ?? 0 );
		$window  = \max( 0, (int) \apply_filters( 'backupridge_remote_delete_give_up_seconds', self::REMOTE_DELETE_GIVE_UP_SECONDS ) );
		$give_up = $since > 0 && ( $now - $since ) >= $window;
		$label   = $this->describe_job_for_retention_message( $job );
		$kind    = $give_up ? RetentionDeleteFailureMessage::KIND_GAVE_UP : RetentionDeleteFailureMessage::KIND_DEFERRED;
		$first   = $since > 0 ? $since : $now;
		$days    = (int) \floor( ( $now - $first ) / \DAY_IN_SECONDS );

		if ( ! $give_up && 0 === $since ) {
			$this->task_manager->update_job( $job_id, [ 'remote_delete_pending_since' => $now ] );
		}

		foreach ( $failed_destinations as $destination => $reason ) {
			$destination = (string) $destination;
			$resolved    = $this->resolve_retention_destination( $destination );

			// Aggregate for the dashboard notice: the stored notice is the last one raised, so it
			// must already count every backup of this destination seen so far in the pass.
			$aggregate                      = $this->remote_delete_pass[ $kind ][ $destination ] ?? [
				'backups' => [],
				'since'   => $first,
				'days'    => 0,
				'reason'  => '',
			];
			$aggregate['backups'][ $job_id ] = $label;
			$aggregate['since']             = \min( $aggregate['since'], $first );
			$aggregate['days']              = \max( $aggregate['days'], $days );
			if ( '' === $aggregate['reason'] ) {
				$aggregate['reason'] = $reason;
			}
			$this->remote_delete_pass[ $kind ][ $destination ] = $aggregate;

			if ( $give_up ) {
				$job_message = RetentionDeleteFailureMessage::gave_up( $resolved['name'], [ $label ], $reason, $days );
				$message     = RetentionDeleteFailureMessage::gave_up( $resolved['name'], \array_values( $aggregate['backups'] ), $aggregate['reason'], $aggregate['days'] );
			} else {
				$job_message = RetentionDeleteFailureMessage::deferred( $resolved['name'], [ $label ], $reason, $first + $window );
				$message     = RetentionDeleteFailureMessage::deferred( $resolved['name'], \array_values( $aggregate['backups'] ), $aggregate['reason'], $aggregate['since'] + $window );
			}

			$this->log_job_retention_message( $job_id, LogManager::LEVEL_WARNING, $job_message );
			\do_action(
				'backupridge_retention_error',
				$message,
				$resolved['provider'],
				[
					'kind'        => $kind,
					'destination' => $resolved['name'],
				]
			);
		}

		return ! $give_up;
	}

	/**
	 * Short label for a job in a retention message: its backup name, else its stem, else its date.
	 *
	 * @param array<string, mixed> $job Job array.
	 * @return string
	 */
	private function describe_job_for_retention_message( array $job ): string {
		foreach ( [ 'backup_name', 'backup_name_stem' ] as $key ) {
			if ( isset( $job[ $key ] ) && \is_string( $job[ $key ] ) && '' !== \trim( $job[ $key ] ) ) {
				return \trim( $job[ $key ] );
			}
		}
		$created = (int) ( $job['created_at'] ?? 0 );
		if ( $created > 0 ) {
			return \wp_date( (string) \get_option( 'date_format', 'F j, Y' ), $created );
		}
		return \__( 'unnamed backup', 'backupridge' );
	}

	/**
	 * Display name and provider object for a destination ID, for naming it in a message and
	 * passing it to `backupridge_retention_error`. Never throws; the name is never the raw ID.
	 *
	 * @param string $provider_id Provider ID.
	 * @return array{name: string, provider: AbstractProvider|null}
	 */
	private function resolve_retention_destination( string $provider_id ): array {
		$name     = '';
		$provider = null;
		try {
			$storage_manager = $this->engine->get_storage_manager();
			$name            = \trim( $storage_manager->get_destination_name( $provider_id ) );
			$provider        = $storage_manager->get_provider_instance( $provider_id );
		} catch ( \Throwable $e ) {
			unset( $e ); // Fall through to the generic label.
		}
		if ( '' === $name || $name === $provider_id ) {
			$name = \__( 'a storage destination', 'backupridge' );
		}

		return [
			'name'     => $name,
			'provider' => $provider,
		];
	}

	/**
	 * Append a retention message to a job's own log (best-effort).
	 *
	 * @since 1.45.3
	 *
	 * @param string $job_id  Job ID.
	 * @param string $level   LogManager level constant.
	 * @param string $message Message.
	 * @return void
	 */
	private function log_job_retention_message( string $job_id, string $level, string $message ): void {
		$logs_dir = $this->get_backupridge_dir() . '/logs';
		if ( '' === $job_id || ! \is_dir( $logs_dir ) ) {
			return;
		}
		( new LogManager( $logs_dir ) )->log( $job_id, $level, $message );
	}

	/**
	 * Delete a job's remote archive copies before its local job record is removed (#409 item 4).
	 *
	 * Never throws. Returns the destinations that could not be cleaned so
	 * {@see delete_job_with_files()} can keep the record instead of orphaning the remote copy
	 * (#1422). A destination that already failed earlier in this Scheduler instance's pass is
	 * not re-tried for later records — one dead provider would otherwise cost a full timeout per
	 * pruned record on a kill-prone host — but still counts as failed for them.
	 *
	 * @since 1.30.0
	 * @since 1.45.3 Returns failed destination IDs (#1422).
	 * @since 1.49.0 Returns provider ID => the provider's error, so the notice can show it (#1525).
	 *
	 * @param array<string, mixed> $job Job array (uses 'backup_name_stem'/'backup_name' and 'remote_destinations').
	 * @return array<string, string> Provider ID => error message ('' when unknown) for each destination whose remote copies survive.
	 */
	private function delete_remote_archives_before_job_record_removed( array $job ): array {
		$stem = (string) ( $job['backup_name_stem'] ?? $job['backup_name'] ?? '' );
		if ( '' === $stem ) {
			return [];
		}
		$destinations = $job['remote_destinations'] ?? [];
		if ( ! is_array( $destinations ) || empty( $destinations ) ) {
			return [];
		}

		$known_dead = [];
		$attempt    = [];
		foreach ( $destinations as $destination ) {
			if ( \is_string( $destination ) && isset( $this->remote_delete_failed_destinations[ $destination ] ) ) {
				$known_dead[ $destination ] = $this->remote_delete_failed_destinations[ $destination ];
			} else {
				$attempt[] = $destination;
			}
		}
		if ( empty( $attempt ) ) {
			return $known_dead;
		}

		$failed = [];
		try {
			$storage_manager = $this->engine->get_storage_manager();
			foreach ( $storage_manager->delete_remote_archives_for_stem( $stem, $attempt ) as $provider_id => $error ) {
				$failed[ (string) $provider_id ] = $error;
			}
		} catch ( \Throwable $e ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'Retention cleanup: remote archive deletion failed for job %s (stem %s): %s',
						(string) ( $job['id'] ?? '' ),
						$stem,
						$e->getMessage()
					)
				);
			}
			$failed = [];
			foreach ( $attempt as $destination ) {
				if ( \is_string( $destination ) ) {
					$failed[ $destination ] = $e->getMessage();
				}
			}
		}

		foreach ( $failed as $destination => $reason ) {
			$this->remote_delete_failed_destinations[ $destination ] = $reason;
		}

		return $known_dead + $failed;
	}

	/**
	 * Delete the log file associated with a job.
	 *
	 * Resolves the log filename from the job's backup_name (same stem as backup files) or
	 * falls back to the job_id-based name when no backup_name exists.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data array.
	 * @return void
	 */
	private function delete_job_log( array $job ): void {
		$logs_dir = $this->get_backupridge_dir() . '/logs';
		if ( ! \is_dir( $logs_dir ) ) {
			return;
		}

		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' === $job_id ) {
			return;
		}

		$log_manager = new LogManager( $logs_dir );
		$log_path    = $log_manager->get_log_path( $job_id );
		if ( \file_exists( $log_path ) ) {
			@\unlink( $log_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup; file may have been deleted already by another process.
		}
	}

	/**
	 * Delete the temp directory associated with a job.
	 *
	 * Checks the stored temp_dir first; falls back to job_id-based name.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data array.
	 * @return void
	 */
	private function delete_job_temp_dir( array $job ): void {
		$job_id   = (string) ( $job['id'] ?? '' );
		$temp_dir = ! empty( $job['temp_dir'] ) ? (string) $job['temp_dir'] : '';

		if ( '' === $temp_dir && '' !== $job_id ) {
			$temp_dir = $this->get_backupridge_dir() . '/tmp/' . $job_id;
		}

		if ( '' !== $temp_dir && \is_dir( $temp_dir ) ) {
			$this->recursive_delete_dir( $temp_dir );
		}
	}

	/**
	 * Recursively delete a directory and its contents.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function recursive_delete_dir( string $dir ): void {
		if ( ! \is_dir( $dir ) ) {
			return;
		}
		$files = \glob( $dir . '/*', GLOB_MARK );
		if ( false === $files ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( \is_dir( $file ) ) {
				$this->recursive_delete_dir( $file );
			} else {
				@\unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup; file may have been deleted already by another process.
			}
		}
		@\rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup; directory may not be empty or may already be gone.
	}

	/**
	 * Purge stale files matching pattern
	 *
	 * @param string $pattern File pattern (glob).
	 * @param int    $max_age Maximum age in seconds.
	 * @return void
	 */
	private function purge_stale_files( string $pattern, int $max_age ): void {
		$locks_dir = $this->get_backupridge_dir() . '/locks';
		if ( ! \is_dir( $locks_dir ) ) {
			return;
		}

		$files = \glob( $locks_dir . '/' . $pattern );
		if ( false === $files ) {
			return;
		}

		$now = \time();
		foreach ( $files as $file ) {
			if ( \is_file( $file ) ) {
				$age = $now - \filemtime( $file );
				if ( $age > $max_age ) {
					@\unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort stale-file purge; file may have been removed by a concurrent process.
				}
			}
		}
	}

	/**
	 * Purge old log files
	 *
	 * @param int $days Number of days to retain.
	 * @return int Number of files deleted.
	 */
	private function purge_old_logs( int $days ): int {
		$logs_dir = $this->get_backupridge_dir() . '/logs';
		if ( ! \is_dir( $logs_dir ) ) {
			return 0;
		}

		$log_manager = new LogManager( $logs_dir );
		return $log_manager->purge_old_logs( $days );
	}
}
