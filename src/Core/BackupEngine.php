<?php
/**
 * Backup Engine - Central orchestrator for backup operations
 *
 * Coordinates all backup phases (init, db, files, archive, upload, finalize)
 * with resumption, error handling, and abort support.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Core;

use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\ResumptionRequiredException;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\ErrorHandler;
use BackupRidge\Utils\ShutdownHandler;
use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\MemoryManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Database\DatabaseBackup;
use BackupRidge\Files\FileBackup;
use BackupRidge\Files\ExclusionManager;
use BackupRidge\Archive\ArchiveManager;
use BackupRidge\Storage\ParallelUploadCoordinator;
use BackupRidge\Storage\RetentionPassRunner;
use BackupRidge\Storage\RollingUploadCoordinator;
use BackupRidge\Storage\StorageManager;
use BackupRidge\Admin\SettingsManager;
use BackupRidge\Utils\HostEnvironmentSnapshot;
use BackupRidge\Utils\DurationFormatter;
use BackupRidge\Utils\DiskFullException;
use BackupRidge\Utils\DiskSpaceReserve;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Backup staging dir and temp file cleanup require direct mkdir/unlink/rmdir.

/**
 * Backup Engine class
 *
 * @since 1.0.0
 */
class BackupEngine {
	/**
	 *
	 * @var array<int, string>
	 */
	private const PHASES = [ 'init', 'db', 'files', 'archive', 'upload', 'finalize' ];

	/**
	 *
	 * @var array<string, int>
	 */
	private const DEFAULT_WEIGHTS = [
		'init'     => 1,
		'db'       => 5,
		'files'    => 75,
		'archive'  => 3,
		'upload'   => 12,
		'finalize' => 4,
	];

	/**
	 * Cap on the destination-count multiplier applied to the upload weight (#1087).
	 *
	 * Past this many destinations the bar would be nearly all upload phase, which
	 * stops being informative about the rest of the job.
	 *
	 * @var int
	 */
	private const UPLOAD_WEIGHT_DESTINATION_CAP = 8;

	/**
	 * Max retries for archive part transfer (move/copy) with verification.
	 *
	 * @var int
	 */
	private const ARCHIVE_TRANSFER_MAX_RETRIES = 3;

	/**
	 * Max slices that may attempt to hash a single archive part in finalize (#601).
	 *
	 * An attempt is recorded before hashing starts, so a slice killed mid-hash burns one. Past
	 * this limit the part is left out of the manifest (flagged there as unverified) instead of
	 * being retried until the stall guard fails an otherwise finished backup.
	 *
	 * @var int
	 */
	private const CHECKSUM_MAX_ATTEMPTS = 2;

	/**
	 * Delay in seconds between transfer retries (slow/unreliable hosts).
	 *
	 * @var int
	 */
	private const ARCHIVE_TRANSFER_RETRY_DELAY_SEC = 2;

	/**
	 * Multiplier applied to the disk-preflight estimate (#1094) for the "warn but
	 * advisory (#1098) but lets the backup start. 1.5x mirrors the precedent already
	 * set by the migration path's HandshakeValidator::check_disk_space().
	 *
	 * @var float
	 */
	private const DISK_PREFLIGHT_WARN_MULTIPLIER = 1.5;

	/**
	 * How often (seconds of wall-clock time), while walking a component's directory tree
	 * in estimate_component_size(), to ping the PHP execution timer and refresh the job
	 * lock via ResumptionManager::record_activity() (#1372).
	 *
	 * This walk originally had no checkpointing at all -- a phase only ever resumed at
	 * whole-phase granularity -- so on a large/slow component tree it previously ran with
	 * zero timeout awareness: nothing reset PHP's own execution-time limit or the lock's
	 * heartbeat while it counted files. On hosts where set_time_limit() only grants the
	 * conservative 300s fallback (TimeoutManager::init()), that let a single component
	 * walk get hard-killed by PHP mid-scan; since init has no partial progress to resume
	 * from, the next slice restarted the walk from zero, over and over, for as long as the
	 * tree took to enumerate -- a fully silent stall (#680 run 88: 90-137 minutes, no log
	 * output) that also starved WP-Cron re-entries into bouncing off the held lock.
	 * Pinging on the same cadence FileBackup already uses for its own long-running scan
	 * lets one slice actually finish the walk instead of restarting it indefinitely.
	 *
	 * On sites whose component trees are too large to enumerate even in one activity-ping-
	 * extended slice, the ping alone was not enough (#1396: #680 run 90 restarted the same
	 * `uploads` component's walk from file 0 nine times in an hour). estimate_component_size()
	 * now also checkpoints per top-level child of the component root (see
	 * get_size_estimate_checkpoint()/save_size_estimate_checkpoint()), so a kill mid-walk only
	 * loses the one child directory that was in progress, not the whole component.
	 *
	 * @var int
	 */
	private const DISK_PREFLIGHT_ACTIVITY_PING_SECONDS = 5;

	/**
	 * How often (seconds of wall-clock time) to write a breadcrumb log line while
	 * estimate_component_size() is still walking a component's directory tree (#1372
	 * ask 2). Sparser than the activity ping above -- this is purely for a human reading
	 * the job log to see which component a long init is stuck in, not a liveness signal.
	 *
	 * @var int
	 */
	private const DISK_PREFLIGHT_BREADCRUMB_SECONDS = 30;

	/**
	 * Cumulative wall-clock budget (seconds), tracked across every slice via the
	 * persisted size-estimate checkpoint, for the whole disk-preflight size estimate
	 * (all components combined) before giving up on exact sizing (#1396).
	 *
	 * The per-component checkpoint (see get_size_estimate_checkpoint()) already lets a
	 * slow/huge site make forward progress across slices instead of restarting from
	 * zero, but a pathological tree (millions of files, a slow network filesystem) could
	 * still take unbounded wall-clock time to finish exactly. Once this budget is
	 * exhausted, any component not yet fully sized is frozen at its best available
	 * estimate (the partial total counted so far, or the flat 50 MB fallback if nothing
	 * was counted yet) so `init` always proceeds to `db` instead of stalling forever just
	 * to size a progress bar.
	 *
	 * @var int
	 */
	private const DISK_PREFLIGHT_MAX_TOTAL_ESTIMATE_SECONDS = 1200;

	/**
	 * Task manager instance
	 *
	 * @var TaskManager
	 */
	private TaskManager $task_manager;

	/**
	 * Resumption manager instance
	 *
	 * @var ResumptionManager
	 */
	private ResumptionManager $resumption;

	/**
	 * Status manager instance
	 *
	 * @var StatusManager
	 */
	private StatusManager $status;

	/**
	 * Error handler instance
	 *
	 * @var ErrorHandler
	 */
	private ErrorHandler $errors;

	/**
	 * Database backup instance
	 *
	 * @var DatabaseBackup
	 */
	private DatabaseBackup $db_backup;

	/**
	 * File backup instance
	 *
	 * @var FileBackup
	 */
	private FileBackup $file_backup;

	/**
	 * Archive manager instance
	 *
	 * @var ArchiveManager
	 */
	private ArchiveManager $archive_manager;

	/**
	 * Storage manager instance
	 *
	 * @var StorageManager
	 */
	private StorageManager $storage_manager;

	/**
	 * Lock manager instance
	 *
	 * @var LockManager
	 */
	private LockManager $lock;

	/**
	 * Memory manager instance
	 *
	 * @var MemoryManager
	 */
	private MemoryManager $memory;

	/**
	 * Optional mailer callable for testing (to, subject, body). When null, wp_mail is used.
	 *
	 * @var callable|null
	 */
	private $mailer;

	/**
	 * Transient key prefix (suffixed with the job ID) guarding against a failure
	 * notification being sent twice for the same job: the engine's own catch block
	 * calls {@see self::send_failure_notification()} directly, and
	 * {@see \BackupRidge\Core\FailureNotifier} calls it again from the
	 * `backupridge_backup_status_changed` listener that fires synchronously inside
	 * the same `transition_status()` call (#1025).
	 *
	 * @since 1.37.1
	 * @var string
	 */
	public const FAILURE_NOTIFIED_TRANSIENT_PREFIX = 'backupridge_failure_notified_';

	/**
	 * Transient key prefix (suffixed with the job ID) holding a job's lock-contention
	 * backoff window, in seconds (#1504). Kept out of the job record on purpose: the
	 * process that writes it is by definition the one that did NOT get the lock, and
	 * TaskManager::update_job() is a whole-record read-modify-write, so a backoff write
	 * there could land on top of the lock holder's own concurrent write and silently
	 * revert it (the 1.48.0-rc.1 S3 drill lost init's archive_path that way).
	 *
	 * @since 1.48.0
	 * @var string
	 */
	public const LOCK_BACKOFF_TRANSIENT_PREFIX = 'backupridge_lock_backoff_';

	/**
	 * Constructor
	 *
	 * @since 1.0.0
	 *
	 * @param TaskManager       $task_manager    Task manager instance.
	 * @param ResumptionManager $resumption      Resumption manager instance.
	 * @param StatusManager     $status          Status manager instance.
	 * @param ErrorHandler      $errors          Error handler instance.
	 * @param DatabaseBackup    $db_backup       Database backup instance.
	 * @param FileBackup        $file_backup     File backup instance.
	 * @param ArchiveManager    $archive_manager Archive manager instance.
	 * @param StorageManager    $storage_manager Storage manager instance.
	 * @param LockManager       $lock            Lock manager instance.
	 * @param MemoryManager     $memory          Memory manager instance.
	 */
	public function __construct(
		TaskManager $task_manager,
		ResumptionManager $resumption,
		StatusManager $status,
		ErrorHandler $errors,
		DatabaseBackup $db_backup,
		FileBackup $file_backup,
		ArchiveManager $archive_manager,
		StorageManager $storage_manager,
		LockManager $lock,
		MemoryManager $memory
	) {
		$this->task_manager    = $task_manager;
		$this->resumption      = $resumption;
		$this->status          = $status;
		$this->errors          = $errors;
		$this->db_backup       = $db_backup;
		$this->file_backup     = $file_backup;
		$this->archive_manager = $archive_manager;
		$this->storage_manager = $storage_manager;
		$this->lock            = $lock;
		$this->memory          = $memory;
	}

	/**
	 * Get the storage manager instance.
	 *
	 * Used by {@see \BackupRidge\Core\Scheduler::delete_job_with_files()} (#409 item 4) so
	 * remote archives can be deleted before the local job record naming them is removed,
	 * without Scheduler needing its own separately-wired StorageManager instance.
	 *
	 * @since 1.30.0
	 *
	 * @return StorageManager Storage manager instance.
	 */
	public function get_storage_manager(): StorageManager {
		return $this->storage_manager;
	}

	/**
	 * Get backup directory path
	 *
	 * @since 1.0.0
	 *
	 * @return string Backup directory path.
	 */
	private static function get_backup_dir(): string {
		if ( \function_exists( 'backupridge_get_default_local_backup_path' ) ) {
			$path = \backupridge_get_default_local_backup_path();
			if ( '' !== $path ) {
				return $path;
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
	 * Get temp directory path for a job using backup_name format.
	 *
	 * Uses stored temp_dir for resumption compatibility. For new jobs, computes
	 * dir name as backup_name + unique job suffix (e.g. backupridge_20260311_190736_2e925f).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data array.
	 * @return string Temp directory path.
	 */
	private static function get_temp_dir( array $job ): string {
		if ( ! empty( $job['temp_dir'] ) ) {
			return (string) $job['temp_dir'];
		}
		$base_name = self::get_backup_name( $job );
		$suffix    = \preg_replace( '/[^a-z0-9]/i', '', \substr( (string) $job['id'], -6 ) );
		$dir_name  = $base_name . '_' . $suffix;
		return self::get_backup_dir() . '/tmp/' . $dir_name;
	}

	/**
	 * Get backups directory (final location for backup archives).
	 *
	 * @since 1.0.0
	 *
	 * @return string Path to wp-content/backupridge/backups (or configured base + /backups).
	 */
	private function get_backups_dir(): string {
		return \function_exists( 'backupridge_get_backups_dir' ) ? \backupridge_get_backups_dir() : ( self::get_backup_dir() . '/backups' );
	}

	/**
	 * Get backup name (stem) for file naming; fallback to job id when missing.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return string Backup name stem or job id.
	 */
	private static function get_backup_name( array $job ): string {
		return ! empty( $job['backup_name'] ) ? (string) $job['backup_name'] : (string) $job['id'];
	}

	/**
	 * Execute init phase
	 *
	 * Validates settings, estimates total size, creates temp directory.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data array.
	 * @return void
	 * @throws \InvalidArgumentException If no components selected.
	 * @throws \RuntimeException If temp directory cannot be created.
	 */
	private function phase_init( array $job ): void {
		// Validate: At least one component must be selected.
		if ( empty( $job['backup_components'] ) || ! array_filter( $job['backup_components'] ) ) {
			throw new \InvalidArgumentException( 'No backup components selected.' );
		}

		// Sweep unclaimed temp dirs from earlier runs before this job starts filling the same
		// tree. A job that is about to write several GB is the ideal moment to reclaim debris
		// a hard-killed predecessor left behind; Scheduler protects any dir a live job claims
		// and anything written recently (#605).
		\do_action( 'backupridge_sweep_orphaned_temp_dirs' );

		// Prune surplus completed backups down to the current retention policy before this job
		// claims disk space (#1101) -- the backstop for #1090 (save-time enforcement) that
		// drains a surplus left by a retention_count reduction applied via WP-CLI/filter, an
		// import, or a save whose async enforcement never ran. Local-files-only (see
		// Scheduler::prune_surplus_local_files_at_job_start() for why) and never fatal: a
		// retention failure here must not turn a backup that would otherwise succeed into a
		// failed job. Must run before run_disk_preflight() below so any space it reclaims is
		// reflected in that check.
		try {
			$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
			if ( null !== $scheduler ) {
				$scheduler->prune_surplus_local_files_at_job_start();
			}
		} catch ( \Throwable $e ) {
			\do_action( 'backupridge_retention_error', $e->getMessage() );
		}

		// Create temp directory.
		$temp_dir = self::get_temp_dir( $job );
		if ( ! is_dir( $temp_dir ) ) {
			if ( function_exists( 'wp_mkdir_p' ) ) {
				$created = wp_mkdir_p( $temp_dir );
				if ( ! $created || ! is_dir( $temp_dir ) ) {
					throw new \RuntimeException(
						sprintf(
							/* translators: %s: Directory path */
							\esc_html( \__( 'Failed to create temporary directory: %s', 'backupridge' ) ),
							\esc_html( $temp_dir )
						)
					);
				}
			} else {
				// Fallback if wp_mkdir_p doesn't exist (shouldn't happen in WordPress).
				$created = @mkdir( $temp_dir, 0755, true );
				if ( ! $created || ! is_dir( $temp_dir ) ) {
					throw new \RuntimeException(
						sprintf(
							/* translators: %s: Directory path */
							\esc_html( \__( 'Failed to create temporary directory: %s', 'backupridge' ) ),
							\esc_html( $temp_dir )
						)
					);
				}
			}
		}

		// Harden the temp tree against direct web access (C-1): mid-backup it holds the raw
		// DB dump and staged archives. Deny the parent tmp dir so every job subdir inherits.
		if ( \function_exists( 'backupridge_harden_directory' ) ) {
			\backupridge_harden_directory( \dirname( $temp_dir ), true );
		}

		// Set archive path for FileBackup phase. Temp dir is under backupridge/tmp; archive
		// and other temp filenames use the same format as settings (prefix_YYYYMMDD_HHMMSS from backup_name).
		// Completed archives are moved to backupridge/backups in phase_archive.
		// ZIP is the only archive format the plugin produces (#729).
		$settings     = $job['settings_snapshot'] ?? \get_option( 'backupridge_settings', [] );
		$base_name    = self::get_backup_name( $job );
		$archive_path = $temp_dir . '/' . $base_name . '.zip';
		$max_size_mb  = (int) ( $settings['archive_max_size_mb'] ?? 100 );

		// Store temp directory and archive path.
		$this->task_manager->update_job(
			$job['id'],
			[
				'temp_dir'     => $temp_dir,
				'archive_path' => $archive_path,
			]
		);

		$this->status->log( $job['id'], 'info', sprintf( 'Archive format: zip, Max size: %d MB', $max_size_mb ) );

		// Real progress total is still set from the file scan at the start of the files phase
		// (that scan is authoritative); this estimate exists only to decide, before a single
		// byte is written, whether the backup can possibly fit (#1094). Accepting a second,
		// coarser directory walk here is a deliberate tradeoff: the alternative is starting a
		// backup that fills the disk and cannot be undone.
		$this->run_disk_preflight( $job, $temp_dir );
	}

	/**
	 * will need, before phase_db/phase_files write a single byte (#1094).
	 *
	 * backup that cannot possibly fit just fills the disk and can wedge WordPress
	 * itself (uploads, other plugins' caches, and on shared hosting where the DB
	 * shares the quota, MySQL writes). Warns and proceeds between the estimate and
	 * DISK_PREFLIGHT_WARN_MULTIPLIER x the estimate. This is a one-shot check at
	 * job start; #1102's DiskSpaceReserve is the complementary, continuously
	 * enforced floor that protects the rest of the run against a passed preflight
	 * turning out wrong (compression ratio, site growth, other processes on the host).
	 *
	 * @since 1.39.0
	 *
	 * @param array<string, mixed> $job      Job data.
	 * @param string               $temp_dir Job's temp directory (already created; lives on the volume being checked).
	 * @return void
	 */
	private function run_disk_preflight( array $job, string $temp_dir ): void {
		$job_id = (string) ( $job['id'] ?? '' );

		$estimated_bytes = $this->estimate_total_bytes( $job );
		$required_bytes  = (int) \apply_filters( 'backupridge_disk_preflight_required_bytes', $estimated_bytes, $job );
		if ( $required_bytes <= 0 ) {
			return;
		}

		$status     = DiskSpaceReserve::check_path( $temp_dir, DiskSpaceReserve::MODE_ABSOLUTE, $required_bytes / ( 1024 * 1024 ), 0.0 );
		$free_bytes = $status['free_bytes'];

		if ( null === $free_bytes ) {
			// rather than blocking every backup on a host where this signal is unavailable.
			$this->status->log( $job_id, 'info', __( 'Could not determine free disk space; skipping the pre-backup disk-space check.', 'backupridge' ) );
			return;
		}

		if ( ! $status['ok'] ) {
			// Rolling (low-disk) upload mode (#1095): when it's already turned on and this
			// job's destinations qualify (remote-only, no local destination -- see
			// RollingUploadCoordinator::applies_to()), switch instead of failing. This is the
			// "remember" half of the issue's inform -> offer -> remember design: the switch
			// only ever happens because an admin deliberately turned the setting on ahead of
			// time, never silently on a first encounter (see the else-branch message below).
			if ( RollingUploadCoordinator::applies_to( $job ) ) {
				$this->task_manager->update_job( $job_id, [ 'rolling_upload_active' => true ] );
				$this->status->log(
					$job_id,
					'warning',
					sprintf(
						/* translators: 1: free disk space, 2: estimated space required */
						__( 'Not enough free disk space to build this backup normally (%1$s free, ~%2$s required). Switching to low-disk mode: each archive part will be uploaded and deleted locally as soon as it is ready, instead of building the whole archive on disk first. A failed upload partway through this run cannot be recovered locally -- see the "Low-disk mode" setting for the full trade-off.', 'backupridge' ),
						size_format( $free_bytes, 1 ),
						size_format( $required_bytes, 1 )
					)
				);
				return;
			}

			$bypass = (bool) \apply_filters( 'backupridge_disk_preflight_bypass', false, $job, $free_bytes, $required_bytes );
			if ( ! $bypass ) {
				// Local-only destinations can never use rolling mode (RollingUploadCoordinator's
				// own eligibility check) -- surfacing "turn on low-disk mode" for a host that
				// cannot actually use it would be a dead end, not an offer.
				$destinations       = is_array( $job['remote_destinations'] ?? null ) ? $job['remote_destinations'] : [];
				$has_local_dest     = in_array( 'local', $destinations, true );
				$has_remote_dest    = ! empty( array_diff( $destinations, [ 'local' ] ) );
				$rolling_would_help = $has_remote_dest && ! $has_local_dest && ! RollingUploadCoordinator::is_enabled();
				if ( $rolling_would_help ) {
					throw new \RuntimeException(
						sprintf(
							/* translators: 1: free disk space, 2: estimated space required */
							\esc_html__( 'Not enough free disk space to start this backup: %1$s free, approximately %2$s required. This backup only uses remote destinations, so turning on "Low-disk mode" in Settings would let it build without holding the whole archive locally -- read the trade-off there before enabling it, since a failed upload partway through cannot be recovered locally. Otherwise, exclude large components (e.g. uploads), free up space, or raise your host quota, then try again.', 'backupridge' ),
							\esc_html( size_format( $free_bytes, 1 ) ),
							\esc_html( size_format( $required_bytes, 1 ) )
						)
					);
				}
				throw new \RuntimeException(
					sprintf(
						/* translators: 1: free disk space, 2: estimated space required */
						\esc_html__( 'Not enough free disk space to start this backup: %1$s free, approximately %2$s required. Exclude large components (e.g. uploads), free up space, or raise your host quota, then try again.', 'backupridge' ),
						\esc_html( size_format( $free_bytes, 1 ) ),
						\esc_html( size_format( $required_bytes, 1 ) )
					)
				);
			}
			$this->status->log(
				$job_id,
				'warning',
				sprintf(
					/* translators: 1: free disk space, 2: estimated space required */
					__( 'Disk-space preflight failed (%1$s free, ~%2$s required) but was bypassed via the backupridge_disk_preflight_bypass filter.', 'backupridge' ),
					size_format( $free_bytes, 1 ),
					size_format( $required_bytes, 1 )
				)
			);
			return;
		}

		if ( $free_bytes < (int) ( $required_bytes * self::DISK_PREFLIGHT_WARN_MULTIPLIER ) ) {
			$message = sprintf(
				/* translators: 1: free disk space, 2: estimated space required */
				__( 'Low disk space before starting this backup: %1$s free, approximately %2$s required. The backup may fail partway through if the estimate is off.', 'backupridge' ),
				size_format( $free_bytes, 1 ),
				size_format( $required_bytes, 1 )
			);
			$this->status->log( $job_id, 'warning', $message );
			// Reuse the existing health-advisory channel (admin notice + optional email,
			// #1098) rather than building a second notification path for the same concern.
			\do_action( 'backupridge_health_advisory_triggered', $job_id, $message );
		}
	}

	/**
	 * Estimate total bytes for backup
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return int Estimated total bytes.
	 */
	private function estimate_total_bytes( array $job ): int {
		$total      = 0;
		$components = $job['backup_components'] ?? [];

		// Estimate database size.
		if ( ! empty( $components['database'] ) ) {
			global $wpdb;
			if ( $wpdb ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- information_schema aggregate has no WP API equivalent; result is volatile per-request so caching would mislead size estimates.
				$result = $wpdb->get_var(
					'SELECT SUM(data_length + index_length)
					FROM information_schema.TABLES
					WHERE table_schema = DATABASE()'
				);
				if ( $result ) {
					$total += (int) $result;
				}
			}
		}

		// Estimate file sizes by scanning directories.
		$file_components = [
			'themes'           => 'themes',
			'plugins'          => 'plugins',
			'mu_plugins'       => 'mu_plugins',
			'uploads'          => 'uploads',
			'wp_content_other' => 'wp_content_other',
			'wp_core'          => 'wp_core',
		];

		$job_id = (string) ( $job['id'] ?? '' );
		$state  = '' !== $job_id ? $this->get_size_estimate_checkpoint( $job_id ) : [];
		if ( '' !== $job_id && empty( $state['started_at'] ) ) {
			// Start the cumulative budget clock on the very first attempt for this job and
			// persist it immediately, so it survives across every later slice/restart (#1396).
			$state['started_at'] = time();
			$this->save_size_estimate_checkpoint( $job_id, $state );
		}
		$deadline = ! empty( $state['started_at'] )
			? (int) $state['started_at'] + self::DISK_PREFLIGHT_MAX_TOTAL_ESTIMATE_SECONDS
			: PHP_INT_MAX;

		$budget_message_logged = false;

		foreach ( $file_components as $key => $component ) {
			if ( empty( $components[ $key ] ) ) {
				continue;
			}
			$root = $this->get_component_root( $component );
			if ( ! $root || ! \is_dir( $root ) ) {
				continue;
			}

			$comp_state = $state['components'][ $component ] ?? [];
			if ( ! empty( $comp_state['complete'] ) ) {
				// Already fully sized (or frozen at an approximate size) in an earlier
				// slice -- use the cached total rather than walking the tree again (#1396).
				$total += (int) $comp_state['total_size'];
				continue;
			}

			if ( '' !== $job_id && time() >= $deadline ) {
				// at its best available estimate instead of walking any further (#1396).
				$fallback_size                     = ! empty( $comp_state['total_size'] ) ? (int) $comp_state['total_size'] : 50 * 1024 * 1024;
				$comp_state['complete']            = true;
				$comp_state['total_size']          = $fallback_size;
				$state['components'][ $component ] = $comp_state;
				$this->save_size_estimate_checkpoint( $job_id, $state );
				$total += $fallback_size;

				if ( ! $budget_message_logged ) {
					$this->status->log(
						$job_id,
						'warning',
						__( 'Size estimation exceeded its time budget; using an approximate size for the remaining components so the backup can proceed.', 'backupridge' )
					);
					$budget_message_logged = true;
				}
				continue;
			}

			$total += $this->estimate_component_size( $root, $component, $components, $job_id, $state );
		}

		return $total > 0 ? $total : 1024 * 1024; // Minimum 1 MB.
	}

	/**
	 * Load this job's persisted size-estimate checkpoint (#1396).
	 *
	 * Stored under the same per-job `backupridge_checkpoints_{job_id}` option every other
	 * BackupEngine/FileBackup checkpoint uses, rather than a separate file, since the
	 * per-component state is small (a handful of top-level directory names and their
	 * counted size/file count -- never a full file list).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return array{started_at?: int, components?: array<string, array{complete?: bool, total_size?: int, file_count?: int, done_children?: array<string, array{size: int, count: int}>}>} Checkpoint state, or an empty array if none exists yet.
	 */
	private function get_size_estimate_checkpoint( string $job_id ): array {
		$checkpoints = \get_option( 'backupridge_checkpoints_' . $job_id, [] );
		if ( ! \is_array( $checkpoints ) ) {
			return [];
		}
		$state = $checkpoints['size_estimate'] ?? [];
		return \is_array( $state ) ? $state : [];
	}

	/**
	 * Persist this job's size-estimate checkpoint (#1396).
	 *
	 * @since 1.0.0
	 *
	 * @param string               $job_id Job ID.
	 * @param array<string, mixed> $state  Checkpoint state (see get_size_estimate_checkpoint()).
	 * @return void
	 */
	private function save_size_estimate_checkpoint( string $job_id, array $state ): void {
		$checkpoints = \get_option( 'backupridge_checkpoints_' . $job_id, [] );
		if ( ! \is_array( $checkpoints ) ) {
			$checkpoints = [];
		}
		$checkpoints['size_estimate'] = $state;
		\update_option( 'backupridge_checkpoints_' . $job_id, $checkpoints, false );
	}

	/**
	 * Get the root directory path for a component
	 *
	 * @since 1.0.0
	 *
	 * @param string $component Component name.
	 * @return string|null Root directory path or null if not found.
	 */
	private function get_component_root( string $component ): ?string {
		switch ( $component ) {
			case 'themes':
				return \get_theme_root();
			case 'plugins':
				return \defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : null;
			case 'mu_plugins':
				// Use WPMU_PLUGIN_DIR only; do not concatenate WP_CONTENT_DIR . '/mu-plugins' (custom wp-content locations).
				return \defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : null;
			case 'uploads':
				$upload_dir = \wp_upload_dir();
				return $upload_dir['basedir'] ?? null;
			case 'wp_content_other':
				return \defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : null;
			case 'wp_core':
				return \defined( 'ABSPATH' ) ? ABSPATH : null;
			default:
				return null;
		}
	}

	/**
	 * Estimate the size of a component directory by scanning files
	 *
	 * Uses a quick recursive scan to sum file sizes. Applies the same exclusion
	 * patterns as the actual backup process to ensure accurate estimates.
	 *
	 * Checkpoints per top-level child of $root (#1396): each direct child (file or
	 * subdirectory) of the component root is summed once, then recorded in the job's
	 * persisted size-estimate checkpoint before moving to the next child. If this slice
	 * is killed mid-component, the next slice skips every child already recorded and
	 * only re-walks the one that was in progress, instead of restarting the whole
	 * component from file 0 (#680 run 90 saw the same `uploads` walk restart nine times
	 * in an hour with no checkpoint at all).
	 *
	 * @since 1.0.0
	 *
	 * @param string               $root       Root directory path.
	 * @param string               $component  Component name (for logging context).
	 * @param array<string, mixed> $components All selected components (for component-specific exclusions).
	 * @param string               $job_id     Job ID (for backup log when fallback is used, and to key the checkpoint).
	 * @param array<string, mixed> $state      This job's size-estimate checkpoint (see get_size_estimate_checkpoint()); updated and persisted in place as children complete.
	 * @return int Estimated size in bytes.
	 */
	private function estimate_component_size( string $root, string $component, array $components, string $job_id, array &$state ): int {
		// Use same path normalization as FileScanner (no realpath) so path comparison with
		// exclude_prefixes matches the actual backup; realpath would resolve symlinks and can
		// produce a path format that does not match WP_CONTENT_DIR etc.
		$root = \rtrim( \wp_normalize_path( $root ), '/' );
		if ( '' === $root || ! \is_dir( $root ) ) {
			return 0;
		}

		// Use the same ExclusionManager as the actual backup process.
		$settings_manager  = new SettingsManager();
		$exclusion_manager = new ExclusionManager( $settings_manager );

		// Component-specific exclusion prefixes (to avoid double-counting when multiple components selected).
		$exclude_prefixes = [];
		if ( 'wp_content_other' === $component ) {
			// Exclude themes, plugins, mu-plugins, uploads if they're also selected.
			$exclude_prefixes = \array_filter(
				[
					! empty( $components['themes'] ) ? \get_theme_root() : null,
					! empty( $components['plugins'] ) && \defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : null,
					! empty( $components['mu_plugins'] ) && \defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : null,
					! empty( $components['uploads'] ) ? ( \wp_upload_dir()['basedir'] ?? null ) : null,
				]
			);
			$exclude_prefixes = \array_map( 'wp_normalize_path', $exclude_prefixes );
		} elseif ( 'wp_core' === $component && \defined( 'WP_CONTENT_DIR' ) ) {
			// Exclude wp-content if wp_content_other or any wp-content sub-components are selected.
			if ( ! empty( $components['wp_content_other'] )
				|| ! empty( $components['themes'] )
				|| ! empty( $components['plugins'] )
				|| ! empty( $components['mu_plugins'] )
				|| ! empty( $components['uploads'] ) ) {
				$exclude_prefixes = [ \wp_normalize_path( WP_CONTENT_DIR ) ];
			}
		}

		$comp_state    = \is_array( $state['components'][ $component ] ?? null ) ? $state['components'][ $component ] : [];
		$done_children = \is_array( $comp_state['done_children'] ?? null ) ? $comp_state['done_children'] : [];
		$total         = (int) ( $comp_state['total_size'] ?? 0 );
		$file_count    = (int) ( $comp_state['file_count'] ?? 0 );

		// Do not use CATCH_GET_CHILD: when init runs with limited permissions, skipping
		// every unreadable subdir would yield a tiny partial total (e.g. 917 KB) while the
		// backup (often a different process) can read all dirs. On the root itself being
		// unlistable, use the 50 MB fallback so the progress bar stays usable.
		$entries = @\scandir( $root );
		if ( false === $entries ) {
			return $this->finalize_component_estimate_failure(
				$component,
				$job_id,
				new \RuntimeException( \sprintf( 'Unable to list directory: %s', $root ) ),
				$comp_state,
				$state,
				$total,
				$file_count
			);
		}
		\sort( $entries ); // Deterministic order so "already-done children" line up across slices.

		try {

			$scan_started_at = microtime( true );
			$last_ping_at    = $scan_started_at;
			$last_crumb_at   = $scan_started_at;

			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				if ( isset( $done_children[ $entry ] ) ) {
					// Already summed and checkpointed in an earlier slice -- do not re-walk it (#1396).
					continue;
				}

				$entry_path = $root . '/' . $entry;
				$norm_path  = \wp_normalize_path( $entry_path );

				// Skip descending into this plugin's build directory to avoid permission-denied
				// on dev setups (ExclusionManager also excludes it from the backup).
				if ( \is_dir( $entry_path ) && \str_contains( $norm_path, '/backupridge/build' ) ) {
					$done_children[ $entry ] = [
						'size'  => 0,
						'count' => 0,
					];
				} elseif ( \is_dir( $entry_path ) ) {
					$child                   = $this->estimate_subtree_size(
						$entry_path,
						$exclusion_manager,
						$exclude_prefixes,
						$component,
						$job_id,
						$scan_started_at,
						$last_ping_at,
						$last_crumb_at,
						$file_count
					);
					$total                  += $child['size'];
					$file_count             += $child['count'];
					$done_children[ $entry ] = $child;
				} else {
					// Use resolved size so symlinks count target size (matches bytes written to archive).
					$size = (int) @\filesize( $entry_path );

					// Use the same exclusion logic as the actual backup.
					if ( $exclusion_manager->is_excluded( $norm_path, $size ) ) {
						$done_children[ $entry ] = [
							'size'  => 0,
							'count' => 0,
						];
					} else {
						$excluded_by_component = false;
						foreach ( $exclude_prefixes as $prefix ) {
							if ( '' !== $prefix && \str_starts_with( $norm_path, $prefix . '/' ) ) {
								$excluded_by_component = true;
								break;
							}
						}

						$entry_size = ( ! $excluded_by_component && $size > 0 ) ? $size : 0;
						$total     += $entry_size;
						++$file_count;
						$done_children[ $entry ] = [
							'size'  => $entry_size,
							'count' => 1,
						];
					}
				}

				// Checkpoint after every top-level child finishes (#1396): this is the
				// resumption granularity -- a kill mid-walk only loses the one child in
				// progress when this loop resumed, not everything counted before it.
				$comp_state['done_children']       = $done_children;
				$comp_state['total_size']          = $total;
				$comp_state['file_count']          = $file_count;
				$state['components'][ $component ] = $comp_state;
				if ( '' !== $job_id ) {
					$this->save_size_estimate_checkpoint( $job_id, $state );
				}

				// Ping on wall-clock time, not a file-count stride: a slow (e.g. network)
				// filesystem can take this long to enumerate even a modest file count (#1372).
				$now = microtime( true );
				if ( $now - $last_ping_at >= self::DISK_PREFLIGHT_ACTIVITY_PING_SECONDS ) {
					$this->resumption->record_activity();
					$last_ping_at = $now;
				}
				if ( '' !== $job_id && $now - $last_crumb_at >= self::DISK_PREFLIGHT_BREADCRUMB_SECONDS ) {
					$this->status->log(
						$job_id,
						'info',
						sprintf(
							/* translators: 1: component name, 2: number of files scanned so far, 3: elapsed seconds */
							__( 'Estimating backup size: still scanning %1$s (%2$d files, %3$ds elapsed)...', 'backupridge' ),
							$component,
							$file_count,
							(int) round( $now - $scan_started_at )
						)
					);
					$last_crumb_at = $now;
				}
			}
		} catch ( \Throwable $e ) {
			return $this->finalize_component_estimate_failure( $component, $job_id, $e, $comp_state, $state, $total, $file_count );
		}

		$comp_state['complete']            = true;
		$comp_state['total_size']          = $total;
		$comp_state['file_count']          = $file_count;
		$state['components'][ $component ] = $comp_state;
		if ( '' !== $job_id ) {
			$this->save_size_estimate_checkpoint( $job_id, $state );
		}

		return $total;
	}

	/**
	 * unreadable path does not keep re-triggering the same failure on every slice
	 * (#1396: checkpointing an outright failure the same way a successful component
	 * is checkpointed, instead of leaving it to retry from scratch indefinitely).
	 *
	 * @since 1.0.0
	 *
	 * @param string               $component  Component name.
	 * @param string               $job_id     Job ID (for backup log; checkpoint is skipped when empty).
	 * @param \Throwable           $e          The error that stopped the walk.
	 * @param array<string, mixed> $comp_state This component's checkpoint entry so far.
	 * @param array<string, mixed> $state      This job's whole size-estimate checkpoint; updated and persisted in place.
	 * @param int                  $total      Bytes already counted for this component before the failure.
	 * @param int                  $file_count Files already counted for this component before the failure.
	 * @return int The frozen fallback total (bytes).
	 */
	private function finalize_component_estimate_failure( string $component, string $job_id, \Throwable $e, array $comp_state, array &$state, int $total, int $file_count ): int {
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( \sprintf( 'Failed to estimate size for component %s: %s', $component, $e->getMessage() ) );
		}
		if ( '' !== $job_id ) {
			$message = $this->format_estimation_failure_message( $component, $e );
			$this->status->log( $job_id, 'warning', $message );
		}
		$fallback_total                    = $total > 0 ? $total : 50 * 1024 * 1024; // Fallback: 50 MB per component.
		$comp_state['complete']            = true;
		$comp_state['total_size']          = $fallback_total;
		$comp_state['file_count']          = $file_count;
		$state['components'][ $component ] = $comp_state;
		if ( '' !== $job_id ) {
			$this->save_size_estimate_checkpoint( $job_id, $state );
		}
		return $fallback_total;
	}

	/**
	 * Sum the size of one top-level child subtree of a component root (#1396).
	 *
	 * Split out of estimate_component_size() so that method can checkpoint after every
	 * direct child of the component root finishes, instead of only after the whole
	 * component's recursive walk completes. Applies the same exclusion rules and the
	 * same activity-ping / breadcrumb cadence (#1372) as the walk previously applied
	 * to the whole component, just scoped to one child directory at a time; the ping/
	 * breadcrumb timer state is threaded through by reference so the cadence is
	 * continuous across children within one component, not reset per child.
	 *
	 * @since 1.0.0
	 *
	 * @param string             $subtree_root     Absolute path to the child directory to sum.
	 * @param ExclusionManager   $exclusion_manager Shared exclusion manager (same instance as the actual backup uses).
	 * @param array<int, string> $exclude_prefixes Component-specific exclusion prefixes (to avoid double-counting).
	 * @param string             $component        Component name (for logging context).
	 * @param string             $job_id           Job ID (for breadcrumb logging).
	 * @param float              $scan_started_at  Wall-clock time (microtime) the whole component's walk started, for breadcrumb elapsed-time display.
	 * @param float              $last_ping_at     Wall-clock time of the last record_activity() ping; updated by reference.
	 * @param float              $last_crumb_at    Wall-clock time of the last breadcrumb log line; updated by reference.
	 * @param int                $file_count_so_far Files already counted for this component before this child, for breadcrumb display.
	 * @return array{size: int, count: int} This child's summed size and file count.
	 */
	private function estimate_subtree_size(
		string $subtree_root,
		ExclusionManager $exclusion_manager,
		array $exclude_prefixes,
		string $component,
		string $job_id,
		float $scan_started_at,
		float &$last_ping_at,
		float &$last_crumb_at,
		int $file_count_so_far
	): array {
		$total = 0;
		$count = 0;

		$inner    = new \RecursiveDirectoryIterator( $subtree_root, \RecursiveDirectoryIterator::SKIP_DOTS );
		$filter   = new class( $inner ) extends \RecursiveFilterIterator {
			/**
			 * Accept file unless it is under this plugin's build directory.
			 *
			 * @return bool True to accept the current file.
			 */
			public function accept(): bool {
				$c = $this->current();
				if ( $c->isDir() && \str_contains( \wp_normalize_path( $c->getPathname() ), '/backupridge/build/' ) ) {
					return false;
				}
				return true;
			}
		};
		$iterator = new \RecursiveIteratorIterator(
			$filter,
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}

			$file_path = \wp_normalize_path( $file->getPathname() );
			// Use resolved size so symlinks count target size (matches bytes written to archive).
			$size = (int) @\filesize( $file_path );

			// Use the same exclusion logic as the actual backup.
			if ( $exclusion_manager->is_excluded( $file_path, $size ) ) {
				continue;
			}

			// Apply component-specific exclusions.
			$excluded_by_component = false;
			foreach ( $exclude_prefixes as $prefix ) {
				if ( '' !== $prefix && \str_starts_with( $file_path, $prefix . '/' ) ) {
					$excluded_by_component = true;
					break;
				}
			}

			if ( ! $excluded_by_component && $size > 0 ) {
				$total += $size;
			}
			++$count;

			$now = microtime( true );
			if ( $now - $last_ping_at >= self::DISK_PREFLIGHT_ACTIVITY_PING_SECONDS ) {
				$this->resumption->record_activity();
				$last_ping_at = $now;
			}
			if ( '' !== $job_id && $now - $last_crumb_at >= self::DISK_PREFLIGHT_BREADCRUMB_SECONDS ) {
				$this->status->log(
					$job_id,
					'info',
					sprintf(
						/* translators: 1: component name, 2: number of files scanned so far, 3: elapsed seconds */
						__( 'Estimating backup size: still scanning %1$s (%2$d files, %3$ds elapsed)...', 'backupridge' ),
						$component,
						$file_count_so_far + $count,
						(int) round( $now - $scan_started_at )
					)
				);
				$last_crumb_at = $now;
			}
		}

		return [
			'size'  => $total,
			'count' => $count,
		];
	}

	/**
	 * Format a user-friendly message when size estimation fails for a component.
	 *
	 * Extracts path and reason from common exception formats (e.g. RecursiveDirectoryIterator)
	 * so the backup log is readable instead of showing raw PHP exception text.
	 *
	 * @since 1.0.0
	 *
	 * @param string     $component Component name.
	 * @param \Throwable $e        The caught exception.
	 * @return string Formatted message for the backup log.
	 */
	private function format_estimation_failure_message( string $component, \Throwable $e ): string {
		$raw = $e->getMessage();
		// RecursiveDirectoryIterator::__construct(path): reason.
		if ( \preg_match( '/^RecursiveDirectoryIterator::__construct\((.+)\):\s*(.+)$/s', $raw, $m ) ) {
			$path   = \trim( $m[1] );
			$reason = \trim( $m[2] );
			// Shorten path for display (keep last two segments if long).
			$max_path_len = 80;
			if ( \strlen( $path ) > $max_path_len ) {
				$path = '...' . \substr( $path, -$max_path_len + 3 );
			}
			return sprintf(
				/* translators: 1: component name, 2: path, 3: reason (e.g. Permission denied) */
				\__( 'Size estimation skipped for %1$s -- %3$s (path: %2$s). Progress bar may be approximate.', 'backupridge' ),
				$component,
				$path,
				$reason
			);
		}
		// Fallback: use full message, truncated.
		$msg = \strlen( $raw ) > 120 ? \substr( $raw, 0, 117 ) . '...' : $raw;
		return sprintf(
			/* translators: 1: component name, 2: error message */
			\__( 'Size estimation skipped for %1$s (%2$s). Progress bar may be approximate.', 'backupridge' ),
			$component,
			$msg
		);
	}

	/**
	 * Determine which phases apply based on backup components
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return array<int, string> Active phase names.
	 */
	private function get_effective_phases( array $job ): array {
		$phases     = self::PHASES;
		$components = $job['backup_components'] ?? [];

		$has_db     = ! empty( $components['database'] );
		$has_files  = $this->has_file_components( $components );
		$has_remote = ! empty( $job['remote_destinations'] );

		if ( ! $has_db ) {
			$phases = array_diff( $phases, [ 'db' ] );
		}
		// Keep 'files' phase even if no file components selected, because FileBackup
		// handles database-only backups by creating archive with just the database file.
		// Keep 'archive' phase too: it moves archives from tmp to backups/ and sets
		// archive_total_bytes so the dashboard can report correct size.
		if ( ! $has_files && ! $has_db ) {
			// Only remove files/archive if neither files nor database selected.
			$phases = array_diff( $phases, [ 'files', 'archive' ] );
		}
		if ( ! $has_remote ) {
			$phases = array_diff( $phases, [ 'upload' ] );
		}

		return array_values( $phases );
	}

	/**
	 * Check if job has any file components selected
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $components Backup components.
	 * @return bool True if any file components selected.
	 */
	private function has_file_components( array $components ): bool {
		return ! empty( $components['themes'] )
			|| ! empty( $components['plugins'] )
			|| ! empty( $components['mu_plugins'] )
			|| ! empty( $components['uploads'] )
			|| ! empty( $components['wp_content_other'] )
			|| ! empty( $components['other'] )
			|| ! empty( $components['wp_core'] )
			|| ! empty( $components['core'] );
	}

	/**
	 * Redistribute weights for active phases
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job    Job data.
	 * @param array<int, string>   $phases Active phases.
	 * @return array<string, float> Phase weights (sum = 100).
	 */
	private function get_effective_weights( array $job, array $phases ): array {
		$base_weights = self::DEFAULT_WEIGHTS;

		// #1087: the default upload weight is calibrated for a single destination, but the
		// upload phase moves the whole archive once per destination -- at 5 destinations it
		// owned ~85% of a field run's wall clock while holding 12% of the bar. Scale by the
		// configured destination count and let the normalisation below bring the total back
		// to 100. remote_destinations is fixed at job creation, so every resumption slice
		// computes the same weights -- overall progress stays monotonic (never adjust this
		// mid-flight from runtime upload state).
		$destination_count = \is_array( $job['remote_destinations'] ?? null ) ? \count( $job['remote_destinations'] ) : 0;
		if ( $destination_count > 1 ) {
			$base_weights['upload'] *= \min( $destination_count, self::UPLOAD_WEIGHT_DESTINATION_CAP );
		}

		// Apply filter hook (allows override; runs after destination scaling so it stays
		// the final escape hatch for unusual setups).
		$base_weights = apply_filters( 'backupridge_phase_weights', $base_weights, $job );

		// Sum active phase weights.
		$active_sum = 0;
		foreach ( $phases as $p ) {
			$active_sum += $base_weights[ $p ] ?? 0;
		}

		// Scale so active phases sum to 100.
		$weights = [];
		foreach ( $phases as $p ) {
			$weights[ $p ] = ( $active_sum > 0 )
				? round( ( $base_weights[ $p ] ?? 0 ) / $active_sum * 100, 2 )
				: 0;
		}

		return $weights;
	}

	/**
	 * Execute (or resume) a backup Job
	 *
	 * Algorithm:
	 * 1. Load Job
	 * 2. Transition to 'running'
	 * 3. Acquire lock (overlap detection)
	 * 4. Initialize infrastructure
	 * 5. Calculate effective phases/weights
	 * 6. Iterate phases, skip completed
	 * 7. Delegate to phase handler
	 * 8. Mark phase complete
	 * 9. On completion, transition to 'complete'
	 * 10. On error, transition to 'failed'
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job identifier.
	 * @return void
	 * @throws \Throwable When the pending/failed -> running transition cannot be persisted (lock released first).
	 */
	public function execute( string $job_id ): void {
		// Step 1: Load Job.
		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job ) {
			return; // Job not found, exit gracefully.
		}

		// Step 2: Only statuses this call could run get as far as the lock. Nothing before
		// lock acquisition may write job state (#1506): TaskManager::transition_status() and
		// update_job() both rewrite the whole job record, so a write from a process that then
		// loses the lock race can revert whatever the lock holder persisted in between (#1504
		// lost init's archive_path that way). The pending/failed -> running transition, the
		// version-mismatch stamp, the trigger-throttle reset and the shutdown handler all
		// happen below, once this process holds the lock.
		$entry_status = (string) ( $job['status'] ?? '' );
		if ( ! in_array( $entry_status, [ 'pending', 'failed', 'running' ], true ) ) {
			return; // Invalid state, exit.
		}

		// resume_interval (a lock shouldn't be assumed stale before at least one legitimate
		// slice's worth of time has passed) but, once contention starts, grows via the
		// dedicated lock_backoff_interval field below rather than by overwriting
		// resume_interval itself -- see the backoff branch's comment for why (#1372).
		// The job record's lock_backoff_interval is only read as a fallback for a job that
		// bounced on a pre-#1504 build; new bounces go to the transient.
		$backoff_key    = self::LOCK_BACKOFF_TRANSIENT_PREFIX . $job_id;
		$legacy_backoff = (int) ( $job['lock_backoff_interval'] ?? 0 );
		$base_window    = (int) ( $job['resume_interval'] ?? 120 );
		$backoff_window = max( (int) \get_transient( $backoff_key ), $legacy_backoff );
		$window         = max( $base_window, $backoff_window );
		if ( ! $this->lock->acquire( $job_id, $window ) ) {
			// Another process still holds this job's lock; increase the backoff window and
			// return without doing any work. This used to overwrite the job's persisted
			// resume_interval directly -- but resume_interval also sizes every future slice's
			// execution budget (ResumptionManager::init_for_job() -> TimeoutManager::init()),
			// so a few bounces caused by the job's OWN long-running slice (e.g. #1372's
			// unbounded init-phase disk-preflight walk) ratcheted the interval to its 900s max
			// and left it there for the rest of the run, well past the point contention
			// actually cleared. lock_backoff_interval is a separate field so contention backoff
			// can never leak into legitimate slice sizing, which stays governed solely by
			// ResumptionManager::adjust_interval()'s own, more careful logic.
			//
			// It is a transient, not a job-record field, because this process does not hold
			// the lock (#1504): update_job() re-reads and rewrites the whole record, so a
			// write from here could overwrite whatever the lock holder persisted in between,
			// e.g. init's temp_dir/archive_path, and fail the job later with "Archive is not
			// open". Nothing on this path may write the job record.
			$settings     = get_option( 'backupridge_settings', [] );
			$new_interval = min(
				$window + 120,
				(int) ( $settings['resume_interval_max'] ?? 900 )
			);
			\set_transient( $backoff_key, $new_interval, \DAY_IN_SECONDS );
			$this->status->log(
				$job_id,
				'info',
				sprintf(
					/* translators: 1: how long the lock has been considered active for, in seconds, 2: seconds to wait before the next retry is allowed to reclaim it */
					__( 'Another process still holds this job\'s lock (active window %1$ds); backing off, next retry window %2$ds.', 'backupridge' ),
					$window,
					$new_interval
				)
			);
			return;
		}

		// Lock acquired: any prior contention has cleared, so drop the backoff window rather
		// than letting it linger and inflate the overlap window on some unrelated future
		// contention episode.
		if ( $backoff_window > 0 ) {
			\delete_transient( $backoff_key );
		}
		if ( $legacy_backoff > 0 ) {
			// Safe to write the record here: this process holds the lock.
			$this->task_manager->update_job( $job_id, [ 'lock_backoff_interval' => 0 ] );
		}

		// Register shutdown handler so fatal errors (timeout, OOM, other) are handled and lock
		// released. The job context is captured here rather than read back from site-global
		// transients (#1506): those were written before the lock check, so a process that
		// lost the race -- or one running a different job -- could repoint the lock holder's
		// handler at the wrong job or resumption count. 'armed' is cleared on every exit
		// below so a fatal later in the same request is never blamed on this job.
		$task_manager = $this->task_manager;
		$lock         = $this->lock;
		$shutdown     = new \ArrayObject(
			[
				'armed'            => true,
				'resumption_count' => (int) ( $job['resumption_count'] ?? 0 ),
			]
		);
		\register_shutdown_function(
			function () use ( $task_manager, $lock, $job_id, $shutdown ): void {
				if ( empty( $shutdown['armed'] ) ) {
					return;
				}
				ShutdownHandler::handle( \error_get_last(), $job_id, (int) $shutdown['resumption_count'], $task_manager, $lock, null );
			}
		);

		// Reload after lock acquisition so we do not proceed with stale in-memory state.
		// Another worker may have completed/aborted the job between the initial get_job()
		// call and lock acquisition.
		$job = $this->task_manager->get_job( $job_id );
		// The status must still be the one this call was dispatched for. Anything else means
		// another worker moved the job while this one waited: it completed, was aborted, or
		// was failed -- possibly hard-failed (#472), which must never be resurrected just
		// because this process now sees 'failed'.
		if ( ! is_array( $job ) || ( $job['status'] ?? '' ) !== $entry_status
			|| ( 'failed' === $entry_status && false !== \get_transient( 'backupridge_hard_failed_' . $job_id ) ) ) {
			$shutdown['armed'] = false;
			$this->lock->release( $job_id );
			return;
		}
		$shutdown['resumption_count'] = (int) ( $job['resumption_count'] ?? 0 );

		// Job status is already 'running' only when a previous execute() call already made
		// the pending/failed -> running transition below and this call is therefore a
		// resumption (self-call or WP-Cron), not the job's first slice (#523).
		if ( 'running' === $entry_status ) {
			$this->maybe_check_version_mismatch( $job );
		}

		// Transition to running, now that this process holds the lock (#1506). Done before
		// the lock, two entries that both read 'pending' would both transition: the later
		// one either reverted the holder's first writes or threw "Invalid transition:
		// running -> running", which Scheduler::resume_backup() turns into marking the
		// holder's live job failed.
		if ( 'running' !== $entry_status ) {
			try {
				$this->task_manager->transition_status( $job_id, 'running' );
			} catch ( \Throwable $e ) {
				// Leave nothing held for a job that never started this slice.
				$shutdown['armed'] = false;
				$this->lock->release( $job_id );
				throw $e;
			}
			$job = $this->task_manager->get_job( $job_id );
		}
		if ( ! is_array( $job ) || 'running' !== ( $job['status'] ?? '' ) ) {
			$shutdown['armed'] = false;
			$this->lock->release( $job_id );
			return;
		}

		// Clear trigger throttles so the next pause can be kicked from any request or dashboard if needed.
		\delete_transient( 'backupridge_status_poll_trigger_' . $job_id );
		\delete_transient( 'backupridge_any_request_trigger_' . $job_id );

		// Clear watchdog retry bookkeeping only when there is real evidence this job made
		// progress since the watchdog last restarted it (#1360) -- see
		// Scheduler::maybe_clear_watchdog_retry_state() for why an unconditional clear
		// here breaks down when this very resumption is itself a false-kill restart that
		// gets killed again moments later.
		Scheduler::maybe_clear_watchdog_retry_state( $job_id, $job );

		$this->resumption->init_for_job(
			$job,
			function ( string $jid, string $level, string $msg ): void {
				$this->status->log( $jid, $level, $msg );
			}
		);
		$this->status->init_for_job( $job );
		$this->memory->attempt_increase_limit();

		// Record when this slice's budget runs below the configured
		// resumption_slice_seconds, so the manifest and Support Bundle can explain
		// short slices the same way #640 explains narrowed batch/part-size knobs (#652).
		$this->record_slice_narrowing( $job_id );

		$phases  = $this->get_effective_phases( $job );
		$weights = $this->get_effective_weights( $job, $phases );
		$this->status->set_phase_weights( $weights );

		try {
			// Step 6-8: Phase loop.
			foreach ( $phases as $phase ) {
				if ( in_array( $phase, $job['completed_phases'] ?? [], true ) ) {
					continue; // Already done.
				}

				// Update current phase.
				$job['current_phase'] = $phase;
				$this->task_manager->update_job( $job_id, [ 'current_phase' => $phase ] );
				$this->status->set_phase( $phase );
				$this->status->log_if_changed( $job_id, 'info', 'starting_phase', sprintf( 'Starting phase: %s', $phase ) );

				// Advanced webhooks' phase_transition event (#912). Cheap subscriber check first
				// so sites with no multi-endpoint webhooks configured (the vast majority) pay no
				// per-phase dispatch overhead at all -- do_action() is only reached when at least
				// one enabled webhooks[] entry actually subscribes to phase_transition or all.
				if ( $this->has_phase_transition_subscriber( $job ) ) {
					do_action( 'backupridge_send_webhook', $job, 'phase_transition' );
				}

				if ( $this->lock->is_abort_requested( $job_id ) ) {
					$this->handle_abort( $job );
					return;
				}

				// Delegate to phase handler.
				$this->execute_phase( $phase, $job );

				// Mark phase complete.
				$job['completed_phases']   = $job['completed_phases'] ?? [];
				$job['completed_phases'][] = $phase;
				$this->task_manager->update_job( $job_id, [ 'completed_phases' => $job['completed_phases'] ] );
				$this->status->complete_phase( $phase );
				$this->status->log( $job_id, 'info', sprintf( 'Completed phase: %s', $phase ) );

				// Refresh lock.
				$this->lock->refresh( $job_id );

				// Reload job (checkpoints may have changed).
				$job = $this->task_manager->get_job( $job_id );
			}

			// Step 9: Complete. Use complete_with_warnings when any upload destination failed.
			$upload_failures = \is_array( $job['upload_failures'] ?? null ) ? $job['upload_failures'] : [];
			$final_status    = ! empty( $upload_failures ) ? 'complete_with_warnings' : 'complete';
			$this->task_manager->transition_status( $job_id, $final_status );
			// Pass the failures through so the job log's terminal line and the status
			// payload reflect the same outcome as the job status and the notification
			// email, instead of an unqualified "completed successfully" (#597).
			$this->status->set_complete(
				[
					'resumption_count'          => (int) ( $job['resumption_count'] ?? 0 ),
					'unscheduled_restart_count' => (int) ( $job['unscheduled_restart_count'] ?? 0 ),
					'archive_count'             => count( $job['archives'] ?? [] ),
					'archive_total_bytes'       => (int) ( $job['archive_total_bytes'] ?? 0 ),
				],
				self::describe_upload_failures( $job ),
				$this->count_upload_destinations( $job )
			);

			// Enforce retention now that the job has reached its terminal status. Moved here
			// from StorageManager::upload_all()'s per-provider loop (#409 items 2/3): running
			// mid-upload skipped any provider that finished in an earlier resumption segment
			// (early-exit before housekeeping), and running before the job's final status was
			// persisted meant cleanup_old_backups() didn't yet count the job that just
			// finished. Isolated in its own try/catch — a retention failure must never turn a
			// successfully completed backup into a failed one.
			//
			// maybe_cleanup_pre_update_snapshots() call is here for the same reason (#867): it
			// used to run off the backupridge_backup_finalized hook fired from inside
			// phase_finalize(), i.e. before this job's own status was persisted as complete, so
			// cleanup_pre_update_snapshots()'s re-query of list_jobs() never counted the job
			// that had just triggered it. That left the bucket steady-stating at N+1 instead of
			// converging to keep-last-N.
			//
			// RetentionPassRunner (not StorageManager::enforce_retention_for_job() directly)
			// drives the retention pass so it survives the process being killed mid-flight
			// (#1146): it checkpoints progress per destination and arms a WP-Cron watchdog that
			// re-enters and drains whatever's left if this request never gets to release it.
			// That watchdog re-enters the pass itself, but nothing re-enters cleanup_old_backups()
			// -- so on a kill-prone host that dies inside the (still slow, multi-destination)
			// pass, the local job record survived every re-entry while local files were already
			// gone (#1101's job-start prune), leaving a permanently fileless-but-listed row that
			// also pins its baseline full via the retention system's own protection rule (#1192).
			// Running cleanup_old_backups()/maybe_cleanup_pre_update_snapshots() first, before
			// the pass starts, means local record cleanup no longer depends on the pass ever
			// finishing. This is safe to reorder ahead of the remote pass even though the daily
			// backupridge_cleanup cron deliberately stays remote-first (#423, Plugin::register
			// -- that sweep is independent of any single job and needs every current job record
			// to compute trusted stems for *other* jobs' archives): delete_job_with_files()
			// already deletes a pruned job's own remote copies inline before removing its record
			// (#409 item 4), so this job's own pass starting one job record short of what it
			// would have seen pre-#1192 only means one already-cleaned-up stem is briefly untrusted
			// for the remote listing, not that anything is deleted or orphaned.
			//
			// Each step gets its own try/catch (#1241 original fix): the three used to share
			// one, so a throw from cleanup_old_backups() silently skipped both
			// maybe_cleanup_pre_update_snapshots() and the remote pass entirely -- and every
			// run, since RetentionPassRunner only wires backupridge_retention_error's job-log
			// listener inside process(), reached from a successful start() call. Before this,
			// the same throw's do_action() landed with no listener attached and was recorded
			// only in RetentionErrorNotifier's admin-notice transient, leaving the job's own
			// View Log completely silent (#680 runs 45-47).
			//
			// That per-step try/catch only covers a thrown exception, not the field host's
			// actual failure mode: a SIGKILL during cleanup_old_backups()'s inline remote
			// deletions, with nothing thrown at all (#680 runs 45-58 -- 12 consecutive silent
			// scheduled runs across 1.41.0/1.42.0). PostCompletionTailRunner wraps the whole
			// tail in the same persisted-checkpoint-plus-WP-Cron-watchdog mechanism
			// RetentionPassRunner already uses for the remote pass itself (#1146), one layer
			// further out, so a kill anywhere in the tail -- not just inside the pass -- is
			// re-entered instead of silently never finishing.
			$post_completion_scheduler = \BackupRidge\Core\Plugin::get_scheduler();
			if ( null !== $post_completion_scheduler ) {
				( new PostCompletionTailRunner( $post_completion_scheduler, $this->storage_manager, $this->status, $this->task_manager ) )->start( $job );
			} else {
				// No scheduler available (edge case) -- fall back to running just the remote
				// pass directly, matching pre-#1241 behavior for this unlikely path.
				try {
					( new RetentionPassRunner( $this->storage_manager, $this->status ) )->start( $job );
				} catch ( \Throwable $e ) {
					$this->log_post_completion_tail_error( $job_id, 'RetentionPassRunner::start', $e );
				}
			}

			// Clear resumption checkpoints so a stale re-execution cannot
			// skip DB tables or resume an archive that no longer exists.
			\delete_option( 'backupridge_checkpoints_' . $job_id );
			// Clear the finalize marker (watchdog grace) now the job is done (#278).
			\delete_option( 'backupridge_finalizing_' . $job_id );

			// Clear any remaining cron events for this job to prevent redundant triggers.
			\BackupRidge\Core\Scheduler::clear_all_resume_events( $job_id );

			$this->lock->release( $job_id );

		} catch ( \BackupRidge\Utils\ResumptionRequiredException $e ) {
			// Resumption already scheduled by ResumptionManager. Release lock so the
			// resumption process (self-call or cron) can acquire it and continue.
			$this->lock->release( $job_id );
			return;

		} catch ( BackupAbortedException $e ) {
			// User requested stop (abort flag); phase handler threw after saving checkpoints.
			$job_abort = $this->task_manager->get_job( $job_id );
			if ( $job_abort ) {
				$this->handle_abort( $job_abort );
			} else {
				$this->lock->release( $job_id );
			}
			return;

		} catch ( \Throwable $e ) {
			// Do not mark job failed when the only error is failing to persist job state;
			// the backup may still be running and will resume on next segment.
			if ( $this->is_job_persist_failure( $e ) ) {
				$this->lock->release( $job_id );
				return;
			}
			// Step 10: Failed.
			$this->errors->log(
				$this->errors->categorize( $e->getMessage(), $e ),
				sprintf(
					'Backup failed: %s in %s:%d',
					$e->getMessage(),
					$e->getFile(),
					$e->getLine()
				),
				$e
			);
			$job_at_failure   = $this->task_manager->get_job( $job_id );
			$phase_at_failure = is_array( $job_at_failure ) ? (string) ( $job_at_failure['current_phase'] ?? '' ) : '';
			$message          = $this->format_failure_message( $e, $phase_at_failure );
			$this->status->log_failure_summary( $message );
			$this->task_manager->transition_status( $job_id, 'failed', $message );
			// Mark this as a deliberate hard failure so Scheduler::resume_backup()'s
			// stale-job recovery branch does not mistake it for a job the reconciler
			// failed while it was legitimately waiting on a resumption, and resurrect
			// it into a second, misleading run (#472).
			\set_transient( 'backupridge_hard_failed_' . $job_id, '1', \DAY_IN_SECONDS );
			// A terminal state must cancel pending work, exactly as the success path
			// does, so a resumption already in the cron queue cannot fire against a
			// job that just failed (#472).
			\BackupRidge\Core\Scheduler::clear_all_resume_events( $job_id );
			$job_after = $this->task_manager->get_job( $job_id );
			if ( is_array( $job_after ) && ! empty( $job_after ) ) {
				self::send_failure_notification( $job_after, $this->mailer );
				// A failed job has no further use for its partially-built archive/DB dump —
				// there is no resumption to preserve it for. Without this, the tmp dir is only
				// ever swept by the 30-day purge_old_failed_jobs() cron, so a repeatedly
				// failing site silently accumulates multi-hundred-MB debris under
				// wp-content/uploads/backupridge/tmp/ until then (#534).
				try {
					self::cleanup_temp_files( $job_after, $this->status );
				} catch ( \Throwable $cleanup_error ) {
					\do_action( 'backupridge_temp_cleanup_error', $cleanup_error->getMessage() );
				}
			}
			$this->lock->clear_abort_flag( $job_id );
			// Clear the finalize marker so the watchdog does not keep granting grace to a
			// job that has already failed (#278).
			\delete_option( 'backupridge_finalizing_' . $job_id );
			$this->lock->release( $job_id );
		} finally {
			$shutdown['armed'] = false;
		}
	}

	/**
	 * Warn and re-validate checkpoint structure when resuming a job under a different
	 * plugin version than the one that stamped it at creation (#523).
	 *
	 * A resumption slice trusts checkpoints, scan caches, archive-part state, and
	 * estimator options it did not itself write. Most of the time the version that wrote
	 * them and the version reading them back are the same, but a WP-Cron resumption can
	 * land after BackupRidge auto-updates mid-job (the field case behind epic #516), so
	 * this is a defensive check, not a hard stop: it logs prominently and re-validates
	 * structure rather than aborting the job outright, since most version bumps make no
	 * incompatible job-state changes at all.
	 *
	 * @since 1.30.0
	 *
	 * @param array<string, mixed> $job Job array (already confirmed to be resuming, not starting).
	 * @return void
	 */
	private function maybe_check_version_mismatch( array $job ): void {
		$job_id          = (string) ( $job['id'] ?? '' );
		$stamped_version = isset( $job['plugin_version'] ) ? (string) $job['plugin_version'] : '';
		$current_version = \defined( 'BACKUPRIDGE_VERSION' ) ? (string) \BACKUPRIDGE_VERSION : '';

		if ( '' === $job_id || '' === $stamped_version || $stamped_version === $current_version ) {
			return;
		}

		// Warn and re-validate once per version pair per job (#1023): every resumption slice
		// after a mid-job update lands here, and a job resuming every ~55s for over an hour
		// logged 72 identical warnings that buried every other line in the log. A different
		// pair (a second mid-job update) is a new event and warns again.
		$version_pair = $stamped_version . '>' . $current_version;
		if ( ( $job['version_mismatch_validated'] ?? '' ) === $version_pair ) {
			return;
		}

		$this->status->log(
			$job_id,
			'warning',
			\sprintf(
				/* translators: 1: plugin version the job was created under, 2: plugin version currently running. */
				\__( 'Resuming under a different BackupRidge version than this job started with (was %1$s, now %2$s). Re-validating checkpoint data before continuing.', 'backupridge' ),
				$stamped_version,
				$current_version
			)
		);

		$this->validate_checkpoint_structure( $job_id );
		$this->task_manager->update_job( $job_id, [ 'version_mismatch_validated' => $version_pair ] );
	}

	/**
	 * Defensive structural check of a job's persisted checkpoint/completed-phase state,
	 * used after a plugin-version mismatch is detected across a resumption (#523).
	 *
	 * This does not attempt to validate every individual checkpoint key written by every
	 * phase handler (Database, Files, Archive, Storage) — that would require each phase
	 * to know how to upgrade or discard state written by an arbitrary older/newer version,
	 * which is out of scope for a defensive guard. It confirms the two structural
	 * invariants every phase handler already assumes without checking: `completed_phases`
	 * is a list (used directly by the phase loop to decide what to skip), and the
	 * checkpoints option is itself an array (every phase handler reads specific keys out
	 * of it via `$checkpoints[...] ?? ...`, which silently misbehaves rather than erroring
	 * if the option holds something else). Either failing is reset to a safe empty state
	 * so the affected phase(s) simply restart rather than run against unreadable data.
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function validate_checkpoint_structure( string $job_id ): void {
		$reset_needed = false;

		$job = $this->task_manager->get_job( $job_id );
		if ( \is_array( $job ) && ! \is_array( $job['completed_phases'] ?? [] ) ) {
			$this->task_manager->update_job( $job_id, [ 'completed_phases' => [] ] );
			$reset_needed = true;
		}

		$checkpoints = \get_option( 'backupridge_checkpoints_' . $job_id, [] );
		if ( ! \is_array( $checkpoints ) ) {
			\delete_option( 'backupridge_checkpoints_' . $job_id );
			$reset_needed = true;
		}

		if ( $reset_needed ) {
			$this->status->log(
				$job_id,
				'warning',
				\__( 'Checkpoint data did not match the expected structure after the version change; resetting the affected state so the backup can continue safely.', 'backupridge' )
			);
		}
	}

	/**
	 * Record a post-completion tail step's failure (#1241) to the job's own log.
	 *
	 * The tail's do_action( 'backupridge_retention_error', ... ) call is kept alongside this so
	 * {@see \BackupRidge\Storage\RetentionErrorNotifier}'s admin-notice transient still picks it
	 * up, but that action alone is not enough: RetentionPassRunner only attaches its own job-log
	 * listener for it inside process(), reached solely via a successful start() call. A throw
	 * from cleanup_old_backups() or maybe_cleanup_pre_update_snapshots() -- both of which run
	 * before RetentionPassRunner is even constructed -- previously fired that action with no
	 * listener attached, so the failure never reached the job's View Log.
	 *
	 * @since 1.41.0
	 *
	 * @param string     $job_id Job ID whose log receives the failure.
	 * @param string     $step   Which post-completion step failed (for the log line).
	 * @param \Throwable $e      The caught exception.
	 * @return void
	 */
	private function log_post_completion_tail_error( string $job_id, string $step, \Throwable $e ): void {
		$this->status->log(
			$job_id,
			'error',
			\sprintf( 'Post-completion %s failed: %s', $step, $e->getMessage() )
		);
		\do_action( 'backupridge_retention_error', $e->getMessage() );
	}

	/**
	 * Whether the throwable is a job-option persist failure (could not save state; backup may still run).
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
	 * Format a user-facing failure message (e.g. friendly OOM message).
	 *
	 * @since 1.0.0
	 *
	 * @param \Throwable $e            Caught exception or error.
	 * @param string     $current_phase Phase that was active when the error occurred.
	 * @return string Message to store and show to the user.
	 */
	private function format_failure_message( \Throwable $e, string $current_phase = '' ): string {
		$msg = $e->getMessage();
		if ( $e instanceof DiskFullException ) {
			return sprintf(
				/* translators: 1: free space on the volume, 2: directory that ran out of space */
				__( 'Backup stopped: the disk is full. %1$s free on %2$s. Free up space, exclude large components (e.g. uploads), or raise your host\'s disk quota, then try again.', 'backupridge' ),
				null === $e->get_free_bytes() ? __( 'Unknown', 'backupridge' ) : size_format( $e->get_free_bytes(), 1 ),
				$e->get_volume_path()
			);
		}
		if ( $e instanceof \Error && ( strpos( $msg, 'memory' ) !== false || strpos( $msg, 'exhausted' ) !== false ) ) {
			if ( 'upload' === $current_phase ) {
				return \__( 'Backup ran out of memory during upload. Try reducing the maximum archive size (Settings > Archive) so each part fits within the PHP memory limit.', 'backupridge' );
			}
			return \__( 'Backup ran out of memory. Try reducing the file batch size in Settings (Resumption & Reliability) or excluding large files.', 'backupridge' );
		}
		return $msg;
	}

	/**
	 * Dispatch a single phase to its handler
	 *
	 * @since 1.0.0
	 *
	 * @param string               $phase Phase name.
	 * @param array<string, mixed> $job   Job data.
	 * @return void
	 */
	private function execute_phase( string $phase, array $job ): void {
		switch ( $phase ) {
			case 'init':
				$this->phase_init( $job );
				break;
			case 'db':
				$this->phase_db( $job );
				break;
			case 'files':
				$this->phase_files( $job );
				break;
			case 'archive':
				$this->phase_archive( $job );
				break;
			case 'upload':
				$this->phase_upload( $job );
				break;
			case 'finalize':
				$this->phase_finalize( $job );
				break;
		}
	}

	/**
	 * Handle abort request
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 */
	private function handle_abort( array $job ): void {
		$this->lock->clear_abort_flag( $job['id'] );
		$this->lock->release( $job['id'] );

		Scheduler::clear_all_resume_events( $job['id'] );

		$current = $this->task_manager->get_job( $job['id'] );
		$status  = \is_array( $current ) ? ( $current['status'] ?? '' ) : '';
		if ( 'aborted' !== $status ) {
			$this->task_manager->transition_status( $job['id'], 'aborted', 'User requested abort.' );
		}

		// An abort is terminal: nothing resumes afterwards, so the partially built archive
		// and DB dump have no further use — exactly the rationale the failure path already
		// applies (#534). Without this the tmp dir waits for purge_old_failed_jobs(), which
		// is keyed to log_retention_days (30 by default), so every abort left hundreds of MB
		// on disk for up to a month (#605).
		$job_for_cleanup = \is_array( $current ) && ! empty( $current ) ? $current : $job;
		try {
			self::cleanup_temp_files( $job_for_cleanup, $this->status );
		} catch ( \Throwable $cleanup_error ) {
			\do_action( 'backupridge_temp_cleanup_error', $cleanup_error->getMessage() );
		}
	}

	/**
	 * Execute database backup phase
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 */
	private function phase_db( array $job ): void {
		if ( empty( $job['backup_components']['database'] ) ) {
			return; // Shouldn't reach here (phase skipping), but defensive.
		}

		$temp_dir    = self::get_temp_dir( $job );
		$base_name   = self::get_backup_name( $job );
		$output_file = $temp_dir . '/' . $base_name . '_database.sql';

		// The export itself has no partial-progress checkpoint, so a request that
		// re-enters this phase after a prior attempt was killed mid-export (a
		// resumption) restarts the whole dump from byte 0 -- identically to a genuinely
		// fresh start. Before this, both logged the same "Starting database export..."
		// line, so a log reader could not tell "first attempt" from "an earlier attempt
		// was killed and this one is starting over" (#581).
		$resumption_count = (int) ( $job['resumption_count'] ?? 0 );
		$this->status->log(
			$job['id'],
			'info',
			$resumption_count > 0
				? sprintf(
					/* translators: %d: resumption number. */
					__( 'Starting database export (restarting from the beginning after resumption #%d; the export does not resume incrementally)...', 'backupridge' ),
					$resumption_count
				)
				: __( 'Starting database export...', 'backupridge' )
		);
		$abort_check = function () use ( $job ): bool {
			return $this->lock->is_abort_requested( $job['id'] );
		};
		$this->db_backup->export( $job['id'], $output_file, $job['settings_snapshot'] ?? [], $abort_check );

		$db_size = \file_exists( $output_file ) ? (int) \filesize( $output_file ) : 0;
		$this->status->log( $job['id'], 'info', sprintf( 'Database export completed. Size: %s', size_format( $db_size, 2 ) ) );

		// Set progress total to DB size for now; files phase will set the full total from the real scan.
		if ( $db_size > 0 ) {
			$this->status->set_bytes_total( $db_size );
			$this->status->force_persist();
		}

		// Update job with DB file path.
		$temp_files   = $job['temp_files'] ?? [];
		$temp_files[] = $output_file;
		$this->task_manager->update_job( $job['id'], [ 'temp_files' => $temp_files ] );
	}

	/**
	 * Execute file backup phase
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 *
	 * @throws \RuntimeException When a rolling job's archive was opened but never finalized (#1533).
	 */
	private function phase_files( array $job ): void {
		$abort_check = function () use ( $job ): bool {
			return $this->lock->is_abort_requested( $job['id'] );
		};

		if ( ! empty( $job['rolling_upload_active'] ) ) {
			$coordinator = new RollingUploadCoordinator( $this->task_manager, $this->storage_manager, $this->status, $this->lock, $this->resumption );
			// Finish anything a previous slice closed but did not manage to fully upload
			// and release before it was reset (#1095 constraint 4) -- e.g. a mid-upload
			// resumption yield, or a host kill during the upload -- before any new part is
			// even opened, so an interrupted upload is never left behind an ever-growing
			// pile of newly-written ones.
			$coordinator->resume_pending_uploads( $job['id'] );
			$coordinator->register_for_job( $job['id'] );
		}

		$paths = $this->file_backup->backup( $job, $abort_check );
		// Rolling mode already persisted job['archives'] incrementally as the complete,
		// historical list of every part ever created (RollingUploadCoordinator keeps
		// uploaded-and-deleted parts in that list deliberately, for checksums/manifest/
		// reporting) -- get_all_part_paths() here only reflects parts still on disk, which
		// for a rolling job is the last still-open one at most. Overwriting with that would
		// throw away every part rolling mode already released.
		if ( ! empty( $paths ) && empty( $job['rolling_upload_active'] ) ) {
			$this->task_manager->update_job( $job['id'], [ 'archives' => $paths ] );
		}

		// Rolling mode has no local archive for the archive phase to find missing, so a
		// files phase that returns with the archive still open would end complete without
		// the database, the manifest or the last part. Fail it instead (#1533).
		if ( ! empty( $job['rolling_upload_active'] ) ) {
			$checkpoints = \get_option( 'backupridge_checkpoints_' . $job['id'], [] );
			if ( \is_array( $checkpoints ) && FileBackup::is_archive_unfinished( $checkpoints ) ) {
				$message = __( 'Low-disk mode: the backup archive was started but never finished, so the database, the backup manifest or the last part may be missing. This backup has been marked failed instead of complete. Run the backup again.', 'backupridge' );
				$this->status->log( $job['id'], 'error', $message );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
				throw new \RuntimeException( $message );
			}
		}
	}

	/**
	 * Execute archive finalization phase
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 *
	 * @throws ResumptionRequiredException When archive transfer must resume on a later request.
	 * @throws \RuntimeException When file data was processed but no archive is present (data loss).
	 */
	private function phase_archive( array $job ): void {
		// Reload job so we have the archives paths set by phase_files (in-memory $job may be stale).
		$job      = $this->task_manager->get_job( $job['id'] ) ?? $job;
		$archives = $job['archives'] ?? [];

		// Rolling mode (#1095) already uploaded and deleted every part as it was written --
		// there is nothing left locally to move to backups/, and archive_total_bytes is set
		// from rolling_total_bytes (accumulated as each part was released) instead.
		if ( ! empty( $job['rolling_upload_active'] ) ) {
			$this->task_manager->update_job(
				$job['id'],
				[ 'archive_total_bytes' => (int) ( $job['rolling_total_bytes'] ?? 0 ) ]
			);
			$this->status->log( $job['id'], 'info', 'Archive phase: skipped -- rolling upload mode already uploaded and released every part.' );
			return;
		}

		// Archive creation is handled by FileBackup in the files phase.
		// This phase moves (or copies) archives from tmp to backups/ with verify-and-retry, then updates job.
		if ( ! empty( $archives ) ) {
			$backups_dir = $this->get_backups_dir();
			if ( '' !== $backups_dir && ( ! \is_dir( $backups_dir ) ) && \function_exists( 'wp_mkdir_p' ) ) {
				\wp_mkdir_p( $backups_dir );
			}
			// Deny direct web access to the final archive directory (C-1) — covers a local
			// backup subdirectory configured after the version-gated init hardening ran.
			if ( '' !== $backups_dir && \function_exists( 'backupridge_harden_directory' ) ) {
				\backupridge_harden_directory( $backups_dir, true );
			}

			$stem       = ! empty( $job['backup_name_stem'] ) ? (string) $job['backup_name_stem'] : self::get_backup_name( $job );
			$template   = new FilenameTemplate();
			$part_count = count( $archives );
			$moved      = [];
			// Count of parts actually transferred this segment (excludes already-moved
			// parts that are re-skipped on resume). Guards the mid-loop resumption check
			// so every segment makes forward progress before yielding (#264).
			$transferred_this_run = 0;

			foreach ( $archives as $index => $src_path ) {
				// Yield gracefully between parts when the time budget is nearly exhausted,
				// so a slow host moving many large parts resumes cleanly instead of being
				// killed mid-phase. Only after at least one transfer this segment, so the
				// segment always progresses; already-moved parts are re-skipped below on
				// the next run (#264).
				if ( $transferred_this_run > 0 && $this->resumption->should_resume() ) {
					$this->status->log( $job['id'], 'info', __( 'Archive phase: approaching time limit; scheduling resumption to move remaining parts.', 'backupridge' ) );
					$this->resumption->schedule_resumption( $job['id'] );
					throw new ResumptionRequiredException(
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
						__( 'Archive phase yielded; resumption scheduled.', 'backupridge' )
					);
				}

				$ext        = \is_string( $src_path ) ? \pathinfo( $src_path, PATHINFO_EXTENSION ) : 'zip';
				$seq_suffix = $template->format_sequence_suffix( $index + 1, $part_count );
				$base       = $stem . $seq_suffix . ( '' !== $ext ? '.' . $ext : '' );
				$dest_path  = '' !== $backups_dir ? $backups_dir . '/' . $base : $src_path;

				// Source missing (e.g. already moved on a previous run that timed out before update_job).
				if ( ! \is_string( $src_path ) || ! \file_exists( $src_path ) ) {
					\clearstatcache( true, $dest_path );
					$dest_size = '' !== $dest_path && \file_exists( $dest_path ) ? (int) \filesize( $dest_path ) : 0;
					if ( '' !== $backups_dir && $dest_size > 0 && \is_readable( $dest_path ) ) {
						$this->status->log( $job['id'], 'info', sprintf( 'Archive part %d: source missing, dest already present (%s)', $index + 1, size_format( $dest_size, 2 ) ) );
						$moved[] = $dest_path;
						continue;
					}
					$this->status->log( $job['id'], 'warning', sprintf( 'Archive part %d: source missing (%s)', $index + 1, $src_path ) );
					// No dest and no source: skip this path and continue. This preserves
					// historical behaviour (phase_archive tolerates non-existent entries
					// in job['archives']) while still hardening real transfer failures
					// via move_or_copy_archive_part_with_verify().
					continue;
				}

				\clearstatcache( true, $src_path );
				$src_size = (int) \filesize( $src_path );

				$this->status->log( $job['id'], 'info', sprintf( 'Archive part %d: src=%s (%s), dest=%s', $index + 1, $src_path, size_format( $src_size, 2 ), $dest_path ) );

				if ( '' !== $backups_dir && $dest_path !== $src_path ) {
					$final_path = $this->move_or_copy_archive_part_with_verify(
						$src_path,
						$dest_path,
						$src_size,
						$job['id'],
						$index + 1,
						$part_count
					);
					if ( null === $final_path ) {
						$this->status->log( $job['id'], 'warning', sprintf( 'Archive part %d: transfer failed after retries; resumption scheduled.', $index + 1 ) );
						$this->resumption->schedule_resumption( $job['id'] );
						throw new ResumptionRequiredException(
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
							__( 'Archive part transfer or verification failed; resumption scheduled.', 'backupridge' )
						);
					}
					$moved[] = $final_path;
					++$transferred_this_run;
					// Signal forward progress (also refreshes the lock) so the stall guard
					// does not mistake a slow multi-part archive phase for a stall (#264, #258).
					$this->resumption->record_activity();
				} else {
					$moved[] = $src_path;
				}
			}

			$archives   = $moved;
			$total_size = 0;
			foreach ( $archives as $archive_path ) {
				if ( \file_exists( $archive_path ) ) {
					\clearstatcache( true, $archive_path );
					$total_size += (int) \filesize( $archive_path );
				}
			}
			$this->status->log( $job['id'], 'info', sprintf( 'Archive phase: %d archive part(s), total size: %s', count( $archives ), size_format( $total_size, 2 ) ) );
			$this->task_manager->update_job( $job['id'], [ 'archives' => $archives, 'archive_total_bytes' => $total_size ] );
		} else {
			// No archives present. If the run already processed file data, an empty
			// archive list means the finalized archive was lost (e.g. a duplicate worker
			// raced the finalize) — that is silent data loss, not an empty selection.
			// Fail loudly instead of uploading nothing and reporting success (#279).
			$status_snapshot = $this->status->get_status();
			$bytes_processed = (int) ( $status_snapshot['bytes_processed'] ?? 0 );
			if ( $bytes_processed > 0 ) {
				$message = sprintf(
					/* translators: %s: human-readable size of data processed. */
					__( 'Archive phase: %s of data was processed but no archive is present; aborting to avoid a false-success backup with no data.', 'backupridge' ),
					size_format( $bytes_processed, 2 )
				);
				$this->status->log( $job['id'], 'error', $message );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
				throw new \RuntimeException( $message );
			}
			// No archives created and no data processed (all selected components were
			// empty or excluded) — a genuinely empty backup.
			$this->status->log( $job['id'], 'info', 'Archive phase: No archives created (no files found in selected components)' );
			$this->task_manager->update_job( $job['id'], [ 'archives' => $archives ] );
		}
	}

	/**
	 * Move or copy a single archive part to backups dir with verification and retries.
	 *
	 * Prefers rename (move) to reduce I/O on slow hosts; falls back to copy+unlink if
	 * rename fails (e.g. cross-filesystem). Verifies dest exists and size matches after
	 * each attempt; retries up to ARCHIVE_TRANSFER_MAX_RETRIES with delay.
	 *
	 * @since 1.0.0
	 *
	 * @param string $src_path   Full path to source file (tmp).
	 * @param string $dest_path  Full path to destination (backups dir).
	 * @param int    $src_size   Expected size in bytes (for verification).
	 * @param string $job_id     Job ID for logging.
	 * @param int    $part_num   Part number (1-based) for log messages.
	 * @param int    $part_count Total number of parts.
	 *
	 * @return string|null Dest path on success, null on failure after retries.
	 */
	private function move_or_copy_archive_part_with_verify( string $src_path, string $dest_path, int $src_size, string $job_id, int $part_num, int $part_count ): ?string {
		$max_retries = self::ARCHIVE_TRANSFER_MAX_RETRIES;
		$delay_sec   = self::ARCHIVE_TRANSFER_RETRY_DELAY_SEC;

		for ( $attempt = 1; $attempt <= $max_retries; $attempt++ ) {
			$done = false;
			// Prefer rename (move) — less I/O, atomic on same filesystem.
			if ( @\rename( $src_path, $dest_path ) ) {
				$done = $this->verify_archive_part_dest( $dest_path, $src_size );
				if ( ! $done ) {
					// Undo: move back so we can retry.
					@\rename( $dest_path, $src_path );
				}
			} elseif ( @\copy( $src_path, $dest_path ) ) {
				// Fallback: copy then unlink source only after verification (e.g. cross-filesystem).
				$done = $this->verify_archive_part_dest( $dest_path, $src_size );
				if ( $done ) {
					@\unlink( $src_path );
				} else {
					@\unlink( $dest_path );
				}
			}

			if ( $done ) {
				\clearstatcache( true, $dest_path );
				$dest_size = (int) \filesize( $dest_path );
				$this->status->log( $job_id, 'info', sprintf( 'Archive part %d: transferred and verified OK, dest size=%s', $part_num, size_format( $dest_size, 2 ) ) );
				return $dest_path;
			}

			if ( $attempt < $max_retries ) {
				$this->status->log( $job_id, 'info', sprintf( 'Archive part %d: verify failed (attempt %d/%d), retrying in %d s.', $part_num, $attempt, $max_retries, $delay_sec ) );
				if ( \function_exists( 'sleep' ) ) {
					\sleep( $delay_sec );
				}
			}
		}

		// Every attempt failed. The caller's default response is to schedule a resumption
		// and retry the whole phase later -- correct for a transient failure, but a disk
		// that is genuinely full will not un-fill itself between resumption slices, and
		// retrying it burns through resume_max_attempts while the host sits pinned at 100%
		// disk (#1096). Classify against the destination volume and fail the job outright
		// instead of returning null (which the caller reads as "retry via resumption").
		$check = DiskSpaceReserve::is_near_full( \dirname( $dest_path ) );
		if ( $check['near_full'] ) {
			$dest_dir = \dirname( $dest_path );
			$message  = sprintf(
				/* translators: 1: archive part number, 2: directory being written to, 3: free space remaining on that volume */
				__( 'Archive part %1$d transfer failed: the disk holding %2$s is full (%3$s free).', 'backupridge' ),
				$part_num,
				$dest_dir,
				null === $check['free_bytes'] ? __( 'unknown', 'backupridge' ) : size_format( $check['free_bytes'], 1 )
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			throw new DiskFullException( $message, $dest_dir, $check['free_bytes'] );
		}

		return null;
	}

	/**
	 * Verify destination archive part exists and has expected size.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dest_path Path to destination file.
	 * @param int    $expected_size Expected size in bytes.
	 *
	 * @return bool True if file exists and size matches.
	 */
	private function verify_archive_part_dest( string $dest_path, int $expected_size ): bool {
		\clearstatcache( true, $dest_path );
		if ( ! \file_exists( $dest_path ) || ! \is_readable( $dest_path ) ) {
			return false;
		}
		$actual = (int) \filesize( $dest_path );
		return $actual === $expected_size;
	}

	/**
	 * Re-key a job's upload failures by human-readable destination label (#597).
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return array<string, string> Failure messages keyed by destination label.
	 */
	private static function describe_upload_failures( array $job ): array {
		$failures = \is_array( $job['upload_failures'] ?? null ) ? $job['upload_failures'] : [];
		if ( empty( $failures ) ) {
			return [];
		}

		$settings  = $job['settings_snapshot'] ?? [];
		$providers = \is_array( $settings['storage_providers'] ?? null ) ? $settings['storage_providers'] : [];

		return StorageManager::describe_upload_failures( $failures, $providers );
	}

	/**
	 * Count the upload destinations this job attempted, for the "N of M destinations
	 * failed" wording on the terminal log line (#597).
	 *
	 * Prefers the configured destination list; falls back to what the upload phase
	 * actually reported when the list is missing (e.g. an older job resumed across an
	 * upgrade), so the denominator is never smaller than the failure count.
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return int
	 */
	private function count_upload_destinations( array $job ): int {
		$configured = $job['remote_destinations'] ?? null;
		if ( \is_array( $configured ) && count( $configured ) > 0 ) {
			return count( $configured );
		}

		$succeeded = \is_array( $job['remote_archives'] ?? null ) ? count( $job['remote_archives'] ) : 0;
		$failed    = \is_array( $job['upload_failures'] ?? null ) ? count( $job['upload_failures'] ) : 0;

		return $succeeded + $failed;
	}

	/**
	 * Execute upload phase
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 */
	private function phase_upload( array $job ): void {
		do_action( 'backupridge_before_upload_archives', $job );

		if ( empty( $job['remote_destinations'] ) ) {
			$this->status->log( $job['id'], 'info', 'Upload phase: No remote destinations configured, skipping upload' );
			return; // Shouldn't reach here, but defensive.
		}

		// Rolling mode (#1095) already uploaded every part to every destination as it was
		// written, via RollingUploadCoordinator -- job['remote_archives'] is already
		// complete. Re-running the normal upload path here would try to upload archive
		// paths that no longer exist locally.
		if ( ! empty( $job['rolling_upload_active'] ) ) {
			$this->status->log( $job['id'], 'info', 'Upload phase: skipped -- rolling upload mode already uploaded every part.' );
			return;
		}

		// Phase boilerplate goes through log_if_changed (#539): the 2026-08-04 field run
		// spent 19 minutes over 5 resumption slices and the *only* thing it logged was these
		// lines, repeated verbatim once per slice (#607).
		$this->status->log_if_changed(
			$job['id'],
			'info',
			'upload_phase_start',
			sprintf( 'Upload phase: Uploading to %d destination(s)', count( $job['remote_destinations'] ) )
		);
		$abort_check      = function () use ( $job ): bool {
			return $this->lock->is_abort_requested( $job['id'] );
		};
		$resumption_check = function () use ( $job ): bool {
			// When the slice budget is spent, yield through ResumptionManager so the
			// resumption_count is bumped, stale same-numbered events are cleared, exactly one
			// new resume is scheduled, and the self-call fires — identical to a mid-file chunk
			// yield. schedule_resumption() throws ResumptionRequiredException to unwind. Throwing
			// a bare exception here (as the upload loop otherwise would) skips the count bump,
			// leaving leftover safety-net/watchdog events to re-run the SAME resumption number
			// and race multiple slices on the in-flight multipart session.
			if ( $this->resumption->should_resume() ) {
				$this->resumption->schedule_resumption( $job['id'] );
				return true; // Unreachable: schedule_resumption() throws.
			}
			return false;
		};

		$status = $this->status;
		$job_id = $job['id'];
		\add_action(
			'backupridge_upload_provider_start',
			static function ( string $provider_id, string $provider_type, array $provider_job = [], bool $resuming = false ) use ( $status, $job_id ): void {
				$verb = $resuming ? 'Resuming' : 'Starting';
				$status->log_if_changed(
					$job_id,
					'info',
					'upload_provider_' . $provider_id,
					sprintf( 'Upload phase: %s provider %s (%s)', $verb, $provider_id, $provider_type )
				);
			},
			10,
			4
		);
		\add_action(
			'backupridge_upload_provider_skipped',
			static function ( string $provider_id ) use ( $status, $job_id ): void {
				$status->log_if_changed(
					$job_id,
					'info',
					'upload_provider_' . $provider_id,
					sprintf( 'Upload phase: Provider %s already completed, skipping', $provider_id )
				);
			}
		);

		// Status-panel current-item position (#1068). Fired right before a part starts, so
		// current_item names where the upload actually is for as long as that part takes --
		// not just after it lands, which is what backupridge_upload_archive_completed below
		// is for. Index/total are phase-wide (cumulative across every destination), matching
		// the Uploaded row driven by update_upload_progress() (#1064).
		\add_action(
			'backupridge_upload_archive_started',
			static function ( string $provider_id, string $archive_name, int $index, int $total, array $meta = [] ) use ( $status ): void {
				$status->set_current_item(
					sprintf(
						/* translators: 1: part number, 2: total parts (phase-wide, across every destination), 3: destination label */
						__( 'Part %1$d/%2$d (all destinations) -> %3$s', 'backupridge' ),
						$index,
						$total,
						(string) ( $meta['provider_label'] ?? $provider_id )
					)
				);
				// Per-destination breakdown (#1082): StorageManager recomputes the whole map
				// fresh on every archive_started/completed call, so any single event -- for
				// whichever destination is currently active -- carries an up-to-date view of
				// every destination, including ones that finished or failed earlier this
				// segment.
				if ( isset( $meta['destinations'] ) && is_array( $meta['destinations'] ) ) {
					$status->update_upload_destinations( $meta['destinations'] );
				}
			},
			10,
			5
		);

		// Per-part and per-destination progress (#607). Before this, 65 archive parts and
		// 2.74 GB could go to a destination without a single one being named, so a log
		// reader could not tell how far a failed upload had got — the exact question #598
		// left unanswerable.
		\add_action(
			'backupridge_upload_archive_completed',
			static function ( string $provider_id, string $archive_name, int $index, int $total, array $meta = [] ) use ( $status, $job_id ): void {
				$status->log(
					$job_id,
					'info',
					sprintf(
						/* translators: 1: destination label, 2: part number (scoped to this destination), 3: total parts for this destination, 4: archive part name, 5: size, 6: duration */
						__( 'Upload: %1$s part %2$d/%3$d %4$s (%5$s, %6$s)', 'backupridge' ),
						(string) ( $meta['provider_label'] ?? $provider_id ),
						$index,
						$total,
						$archive_name,
						size_format( (int) ( $meta['bytes'] ?? 0 ), 2 ),
						DurationFormatter::format_seconds( (int) ( $meta['seconds'] ?? 0 ) )
					)
				);
				if ( isset( $meta['destinations'] ) && is_array( $meta['destinations'] ) ) {
					$status->update_upload_destinations( $meta['destinations'] );
				}
			},
			10,
			5
		);
		\add_action(
			'backupridge_upload_provider_completed',
			static function ( string $provider_id, int $uploaded, int $total, int $bytes, array $meta = [] ) use ( $status, $job_id ): void {
				$status->log(
					$job_id,
					'info',
					sprintf(
						/* translators: 1: destination label, 2: parts uploaded, 3: total parts, 4: total size, 5: duration */
						__( 'Upload: %1$s completed -- %2$d/%3$d parts, %4$s in %5$s', 'backupridge' ),
						(string) ( $meta['provider_label'] ?? $provider_id ),
						$uploaded,
						$total,
						size_format( $bytes, 2 ),
						DurationFormatter::format_seconds( (int) ( $meta['seconds'] ?? 0 ) )
					)
				);
			},
			10,
			5
		);

		// A part that failed is now named and counted rather than silently taking its whole
		// destination down with it (#600).
		\add_action(
			'backupridge_upload_archive_failed',
			static function ( string $provider_id, string $archive_name, int $index, int $total, array $meta = [] ) use ( $status, $job_id ): void {
				$status->log(
					$job_id,
					'warning',
					sprintf(
						/* translators: 1: destination label, 2: part number (scoped to this destination), 3: total parts for this destination, 4: archive part name, 5: error message */
						__( 'Upload: %1$s part %2$d/%3$d %4$s failed, continuing with remaining parts -- %5$s', 'backupridge' ),
						(string) ( $meta['provider_label'] ?? $provider_id ),
						$index,
						$total,
						$archive_name,
						(string) ( $meta['message'] ?? '' )
					)
				);
			},
			10,
			5
		);

		// A destination that gave up terminally should read as failed in the per-destination
		// breakdown right away (#1082/#1083 point 3), not wait for the next part event on some
		// other destination to refresh the map -- and not wait until the job completes, which
		// is when complete_with_warnings (#597) surfaced it before.
		\add_action(
			'backupridge_upload_provider_failed',
			static function ( string $provider_id, ?\Throwable $exception, array $failed_job = [], array $destinations = [] ) use ( $status ): void {
				if ( ! empty( $destinations ) ) {
					$status->update_upload_destinations( $destinations );
				}
			},
			10,
			4
		);

		// A destination that failed but still has rounds left is announced as a scheduled retry,
		// not as a loss. Before #600 the first failure was the last word (#600).
		\add_action(
			'backupridge_upload_provider_deferred',
			static function ( string $provider_id, int $round, int $max_rounds, string $message, array $meta = [] ) use ( $status, $job_id ): void {
				$status->log(
					$job_id,
					'warning',
					sprintf(
						/* translators: 1: destination id, 2: parts uploaded, 3: total parts, 4: retry round, 5: maximum rounds, 6: error message */
						__( 'Upload: %1$s incomplete -- %2$d/%3$d parts; retry %4$d of %5$d scheduled for the next slice -- %6$s', 'backupridge' ),
						$provider_id,
						(int) ( $meta['parts_uploaded'] ?? 0 ),
						(int) ( $meta['parts_total'] ?? 0 ),
						$round,
						$max_rounds,
						$message
					)
				);
			},
			10,
			5
		);

		// A failed attempt that StorageManager has persisted is progress towards a terminal
		// state, even though no part landed (#1523): the attempt/round budget is bounded, so
		// each spent attempt brings the destination one step closer to failed_*. Without this,
		// a destination failing every part made every slice read as "no forward progress", and
		// the stall detector aborted the whole job (dropping the destinations that succeeded)
		// before that destination's budget ran out.
		// A round handed to the next slice is the same kind of step (a slice can begin by
		// recording the round its previous slice ran out of time to record).
		$resumption = $this->resumption;
		foreach ( [ 'backupridge_upload_provider_attempt_spent', 'backupridge_upload_provider_deferred' ] as $towards_terminal ) {
			\add_action(
				$towards_terminal,
				static function () use ( $resumption ): void {
					$resumption->record_activity();
				},
				10,
				0
			);
		}

		// Hand a destination that has spent its in-slice attempts to the resumption machinery
		// for another round, one slice later. schedule_resumption() throws
		// ResumptionRequiredException to unwind, so upload_state keeps the parts that already
		// landed and the next slice resumes from what is missing (#600).
		$defer_retry = function ( array $provider_ids, int $round, int $backoff_seconds ) use ( $job ): void {
			$this->status->log(
				$job['id'],
				'info',
				sprintf(
					/* translators: 1: comma-separated destination ids, 2: backoff duration */
					__( 'Upload phase: Retrying %1$s after %2$s.', 'backupridge' ),
					implode( ', ', $provider_ids ),
					DurationFormatter::format_seconds( $backoff_seconds )
				)
			);
			$this->resumption->schedule_resumption( $job['id'], (float) $backoff_seconds );
		};

		// Multi-destination jobs may fan the destinations out to one background worker each so
		// their uploads overlap (#272). Opt-in, capped, and self-limiting: run() returns null when
		// no worker could be started on this host, and the sequential path below runs instead.
		$upload_results = null;
		if ( ParallelUploadCoordinator::applies_to( $job ) ) {
			$coordinator    = new ParallelUploadCoordinator( $this->status, $this->resumption, $this->storage_manager );
			$upload_results = $coordinator->run( $job, $abort_check, $resumption_check, $defer_retry );
		}

		if ( null === $upload_results ) {
			$upload_results = $this->storage_manager->upload_all( $job, $abort_check, $resumption_check, $defer_retry );
		}

		// Separate successes from failures; log each failure.
		$remote_archives = [];
		$upload_failures = [];
		foreach ( $upload_results as $provider_id => $result ) {
			if ( ! empty( $result['success'] ) && ! empty( $result['remote_paths'] ) ) {
				$remote_archives[ $provider_id ] = $result['remote_paths'];
			} elseif ( empty( $result['success'] ) ) {
				$upload_failures[ $provider_id ] = $result['message'] ?? __( 'Unknown error.', 'backupridge' );
				$this->status->log(
					$job['id'],
					'warning',
					sprintf(
						/* translators: 1: provider id, 2: error message */
						__( 'Upload phase: Provider %1$s failed -- %2$s', 'backupridge' ),
						$provider_id,
						$result['message'] ?? __( 'Unknown error.', 'backupridge' )
					)
				);
			}
		}

		$updates = [];
		if ( ! empty( $remote_archives ) ) {
			$updates['remote_archives'] = $remote_archives;
		}
		// Written unconditionally, including empty. A re-run of the upload phase over a job that
		// previously recorded failures -- the post-job push path (#600) -- must be able to clear
		// them, otherwise the job stays complete_with_warnings after its offsite copy has
		// actually landed.
		$updates['upload_failures'] = $upload_failures;
		$this->task_manager->update_job( $job['id'], $updates );

		if ( ! empty( $upload_failures ) ) {
			$failure_count = count( $upload_failures );
			if ( 1 === $failure_count ) {
				/* translators: %d: number of failed upload destinations */
				$failure_msg = \__( 'Upload phase: %d destination failed.', 'backupridge' );
			} else {
				/* translators: %d: number of failed upload destinations */
				$failure_msg = \__( 'Upload phase: %d destinations failed.', 'backupridge' );
			}
			$this->status->log( $job['id'], 'warning', sprintf( $failure_msg, $failure_count ) );
		}

		$this->status->log( $job['id'], 'info', 'Upload phase: Completed' );
	}

	/**
	 * Execute finalization phase
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 */
	private function phase_finalize( array $job ): void {
		// Deduped (#539): finalize re-runs from the top on every checksum resumption (#601), and
		// this header line carries no per-slice information.
		$this->status->log_if_changed( $job['id'], 'info', 'finalize_start', 'Finalize phase: Creating manifest and sending notifications' );

		// Create manifest. Checksum hashing may hand off for resumption here (#601); everything
		// below (notifications, finalized hook, cleanup) runs only once hashing is done.
		$manifest = $this->create_manifest( $job );
		$this->task_manager->update_job( $job['id'], [ 'manifest' => $manifest ] );

		$reloaded = $this->task_manager->get_job( $job['id'] );
		if ( is_array( $reloaded ) ) {
			$job = $reloaded;
		}

		// Send notifications.
		$this->send_notifications( $job );

		do_action( 'backupridge_backup_finalized', $job );

		// Clean up temp files — archives have been copied to backups/ by phase_archive.
		$this->status->log( $job['id'], 'info', 'Finalize phase: Cleaning up temporary files' );
		self::cleanup_temp_files( $job, $this->status );

		// Honour the "Delete local after upload" setting (#627). This runs here, not at the end
		// of phase_upload, because the manifest checksums and the backupridge_backup_finalized
		// listeners above all read the local archive files. StorageManager keeps the local copy
		// unless every destination succeeded and at least one is off-site.
		$deleted_local = $this->storage_manager->delete_local_after_upload( $job );
		if ( $deleted_local > 0 ) {
			$this->status->log(
				$job['id'],
				'info',
				sprintf(
					/* translators: %d: number of local archive files deleted */
					_n(
						'Finalize phase: Deleted %d local archive after upload (Delete local after upload is enabled).',
						'Finalize phase: Deleted %d local archives after upload (Delete local after upload is enabled).',
						$deleted_local,
						'backupridge'
					),
					$deleted_local
				)
			);
		}

		$this->status->log( $job['id'], 'info', 'Finalize phase: Completed' );
	}

	/**
	 * Record this slice's resumption_slice_seconds narrowing into the job's
	 * checkpoints under effective_limits (#652), merging with the knobs
	 * FileBackup::backup() records there (#640).
	 *
	 * Keeps the narrowest slice observed across segments: the adaptive interval grows
	 * as a job proceeds, so a later, wider slice would otherwise mask how tight the
	 * budget was when it actually bound. Writes nothing when the slice ran at its
	 * configured budget — effective_limits lists only knobs that actually differed.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function record_slice_narrowing( string $job_id ): void {
		$narrowing = $this->resumption->describe_slice_narrowing();
		if ( null === $narrowing ) {
			return;
		}

		$checkpoints = \get_option( 'backupridge_checkpoints_' . $job_id, [] );
		if ( ! \is_array( $checkpoints ) ) {
			$checkpoints = [];
		}
		$existing = $checkpoints['effective_limits']['resumption_slice_seconds'] ?? null;
		if ( \is_array( $existing ) && (int) ( $existing['effective'] ?? PHP_INT_MAX ) <= $narrowing['effective'] ) {
			return;
		}

		$checkpoints['effective_limits']['resumption_slice_seconds'] = $narrowing;
		\update_option( 'backupridge_checkpoints_' . $job_id, $checkpoints, false );
	}

	/**
	 * Create manifest file
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return array<string, mixed> Manifest structure.
	 */
	private function create_manifest( array $job ): array {
		$db_file = '';
		if ( ! empty( $job['backup_components']['database'] ) ) {
			$base_name = self::get_backup_name( $job );
			$db_file   = self::get_temp_dir( $job ) . '/' . $base_name . '_database.sql';
		}

		$checksums = $this->calculate_checksums( $job );
		$missing   = $this->unchecksummed_parts( $job, $checksums );

		// Narrowing recorded live in FileBackup::backup() and carried across resumption
		// segments in the job's checkpoints option (#640); read here rather than recomputed,
		// since by finalize the checkpoints option reflects every slice's narrowing decisions.
		$checkpoints      = \get_option( 'backupridge_checkpoints_' . $job['id'], [] );
		$effective_limits = ( \is_array( $checkpoints ) && \is_array( $checkpoints['effective_limits'] ?? null ) )
			? $checkpoints['effective_limits']
			: [];

		return [
			'version'            => defined( 'BACKUPRIDGE_VERSION' ) ? BACKUPRIDGE_VERSION : '1.0.0',
			'job_id'             => $job['id'],
			'created_at'         => $job['created_at'] ?? time(),
			'completed_at'       => time(),
			'components'         => $job['backup_components'] ?? [],
			'archives'           => $job['archives'] ?? [],
			'database_file'      => $db_file,
			'checksums'          => $checksums,
			// Restore (RemoteArchiveDownloader) verifies only the parts present in the map, so a
			// partial map is otherwise indistinguishable from a complete one (#601). These two
			// keys make the difference explicit for restore and verification tooling.
			'checksums_complete' => empty( $missing ),
			'checksums_missing'  => $missing,
			'host_environment'   => HostEnvironmentSnapshot::capture(),
			'effective_limits'   => $effective_limits,
		];
	}

	/**
	 * List archive parts that ended up without a checksum in the manifest.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>  $job       Job data.
	 * @param array<string, string> $checksums Filename => checksum map.
	 * @return string[] Filenames of parts with no checksum.
	 */
	private function unchecksummed_parts( array $job, array $checksums ): array {
		$missing = [];
		foreach ( (array) ( $job['archives'] ?? [] ) as $path ) {
			if ( ! is_string( $path ) ) {
				continue;
			}
			$name = basename( $path );
			if ( ! isset( $checksums[ $name ] ) ) {
				$missing[] = $name;
			}
		}

		return array_values( array_unique( $missing ) );
	}

	/**
	 * Calculate SHA-256 checksums for all archives, resuming across slices as needed.
	 *
	 * Hashing many (or large) parts can outlast the slice budget on a slow-IO host. Rather than
	 * abandoning the remaining parts — which shipped a manifest covering as little as 3 of 20
	 * parts while its mere presence implied verification had happened (#601) — this checkpoints
	 * every checksum into the job record and hands off through ResumptionManager, so the next
	 * slice picks up exactly where this one stopped.
	 *
	 * Two properties keep the hand-off safe:
	 *
	 * - At least one part is hashed per slice before yielding, so the job always makes forward
	 *   progress and cannot ping-pong through resumptions into the stall guard.
	 * - Each part's attempt is recorded *before* hashing starts, so a part whose hashing outlives
	 *   the slice (host kill, no checkpoint written) is retried once and then given up on rather
	 *   than retried forever. A part that cannot be hashed leaves the manifest flagged incomplete
	 *   (see create_manifest()); it never fails an otherwise finished backup.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return array<string, string> Filename => checksum map (partial only when a part exhausted its attempts).
	 */
	private function calculate_checksums( array $job ): array {
		$job_id    = (string) ( $job['id'] ?? '' );
		$archives  = (array) ( $job['archives'] ?? [] );
		$checksums = is_array( $job['manifest_checksums'] ?? null ) ? $job['manifest_checksums'] : [];
		$attempts  = is_array( $job['checksum_attempts'] ?? null ) ? $job['checksum_attempts'] : [];
		$hashed    = 0;

		foreach ( $archives as $path ) {
			if ( ! is_string( $path ) ) {
				continue;
			}
			$name = basename( $path );

			if ( isset( $checksums[ $name ] ) ) {
				continue; // Hashed in an earlier slice.
			}
			if ( (int) ( $attempts[ $name ] ?? 0 ) >= self::CHECKSUM_MAX_ATTEMPTS ) {
				continue; // Hashing this part has already outlived two slices; stop retrying it.
			}
			if ( ! file_exists( $path ) ) {
				continue;
			}

			// Hand off rather than start another part with the budget spent — but only once this
			// slice has hashed something, so a single part that outlasts a whole slice still
			// advances instead of yielding forever.
			if ( $hashed > 0 && $this->resumption->should_resume() ) {
				$this->status->log(
					$job_id,
					'info',
					sprintf(
						/* translators: 1: number of archive parts with checksums, 2: total parts */
						__( 'Finalize: checksums computed for %1$d of %2$d parts; resuming to hash the rest.', 'backupridge' ),
						count( $checksums ),
						count( $archives )
					)
				);
				$this->resumption->schedule_resumption( $job_id ); // Throws ResumptionRequiredException.
				return $checksums; // Unreachable: schedule_resumption() throws.
			}

			// Record the attempt before hashing so a slice killed mid-hash is visible next time.
			$attempts[ $name ] = (int) ( $attempts[ $name ] ?? 0 ) + 1;
			$this->task_manager->update_job( $job_id, [ 'checksum_attempts' => $attempts ] );

			$hash = hash_file( 'sha256', $path );
			if ( false === $hash ) {
				continue;
			}

			$checksums[ $name ] = $hash;
			++$hashed;
			$this->task_manager->update_job( $job_id, [ 'manifest_checksums' => $checksums ] );
			// A completed part is genuine forward progress for the stall guard (#490) — recorded
			// only after the checksum is persisted, never before hashing.
			$this->resumption->record_activity();
		}

		$missing = $this->unchecksummed_parts( $job, $checksums );
		if ( ! empty( $missing ) ) {
			$this->status->log(
				$job_id,
				'warning',
				sprintf(
					/* translators: 1: number of archive parts without checksums, 2: total parts, 3: comma-separated filenames */
					__( 'Finalize: %1$d of %2$d archive parts could not be checksummed (%3$s). The manifest records them as unverified.', 'backupridge' ),
					count( $missing ),
					count( $archives ),
					implode( ', ', $missing )
				)
			);
		}

		return $checksums;
	}

	/**
	 * Send email notifications
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 */
	private function send_notifications( array $job ): void {
		$settings        = $job['settings_snapshot'] ?? [];
		$email           = ! empty( $settings['notification_email'] ) ? $settings['notification_email'] : get_option( 'admin_email' );
		$send            = self::should_email_on_success( $job );
		$upload_failures = $job['upload_failures'] ?? [];
		$has_warnings    = ! empty( $upload_failures );

		if ( $send && ( null !== $this->mailer || ( function_exists( 'wp_mail' ) && function_exists( 'get_bloginfo' ) ) ) ) {
			$subject = $has_warnings
				? sprintf(
					/* translators: %s: site name */
					__( '[%s] Backup Complete with Warnings', 'backupridge' ),
					function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : ''
				)
				: sprintf(
					/* translators: %s: site name */
					__( '[%s] Backup Complete', 'backupridge' ),
					function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : ''
				);
			$body = self::format_notification_body( $job, $has_warnings ? 'complete_with_warnings' : 'success' );
			if ( null !== $this->mailer ) {
				( $this->mailer )( $email, $subject, $body );
			} else {
				wp_mail( $email, $subject, $body );
			}
		}

		$webhook_on_success = ( $settings['webhook_on_success'] ?? true ) ? true : false;
		if ( $webhook_on_success ) {
			// (#911); SimpleWebhookNotifier's hook callback ignores the extra argument.
			do_action( 'backupridge_send_webhook', $job, 'backup_success' );
		}
	}

	/**
	 * Whether a successful job should be emailed, by trigger (#1348).
	 *
	 * Scheduled runs follow `email_on_scheduled_success` (off on fresh installs, so a
	 * nightly schedule does not mail daily); every other trigger follows `email_on_success`.
	 * A scheduled job whose snapshot predates the scheduled toggle (in flight across the
	 * update) falls back to `email_on_success`, i.e. the pre-#1348 behaviour.
	 *
	 * @param array<string, mixed> $job Job data (with settings_snapshot).
	 * @return bool
	 */
	private static function should_email_on_success( array $job ): bool {
		$settings = $job['settings_snapshot'] ?? [];
		$legacy   = $settings['email_on_success'] ?? $settings['notification_on_success'] ?? true;
		if ( 'scheduled' === ( $job['type'] ?? '' ) ) {
			return (bool) ( $settings['email_on_scheduled_success'] ?? $legacy );
		}
		return (bool) $legacy;
	}

	/**
	 * Send failure notification (email and/or webhook per settings).
	 *
	 * Public and static so {@see \BackupRidge\Core\FailureNotifier} can invoke the exact
	 * same logic for failures declared outside this engine's own process (watchdog
	 * retry-exhaustion, ShutdownHandler OOM/fatal) via the `backupridge_backup_status_changed`
	 * hook, instead of every failure path re-deriving its own notification behavior (#1025).
	 * Guarded per job so the engine's own catch block (which calls this directly, in
	 * addition to the listener firing from the same `transition_status()` call) cannot
	 * send the same failure notification twice.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job    Job data (with settings_snapshot).
	 * @param callable|null        $mailer Optional mailer override for testing: (string $to, string $subject, string $body): void.
	 * @return void
	 */
	public static function send_failure_notification( array $job, ?callable $mailer = null ): void {
		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' !== $job_id ) {
			if ( false !== \get_transient( self::FAILURE_NOTIFIED_TRANSIENT_PREFIX . $job_id ) ) {
				return;
			}
			\set_transient( self::FAILURE_NOTIFIED_TRANSIENT_PREFIX . $job_id, '1', 10 * \MINUTE_IN_SECONDS );
		}

		$settings = $job['settings_snapshot'] ?? [];
		if ( ! empty( $settings['email_on_failure'] ) ) {
			$email   = ! empty( $settings['notification_email'] ) ? $settings['notification_email'] : get_option( 'admin_email' );
			$subject = sprintf(
				/* translators: %s: site name */
				__( '[%s] Backup Failed', 'backupridge' ),
				function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : ''
			);
			$body = self::format_notification_body( $job, 'failed' );
			if ( null !== $mailer ) {
				$mailer( $email, $subject, $body );
			} elseif ( function_exists( 'wp_mail' ) ) {
				wp_mail( $email, $subject, $body );
			}
		}

		$webhook_on_failure = ( $settings['webhook_on_failure'] ?? false ) ? true : false;
		if ( $webhook_on_failure ) {
			do_action( 'backupridge_send_webhook', $job, 'backup_failure' );
		}
	}

	/**
	 * Whether at least one enabled advanced webhook entry subscribes to the
	 * `phase_transition` event (or `all`), i.e. whether firing that event is
	 * worth the dispatch overhead at all (#912).
	 *
	 * Reads `webhooks[]` directly rather than checking the reporting feature
	 * gate: when that gate is disabled, SettingsManager::validate() already
	 * strips `webhooks` to an empty array on save (#910), so an unlicensed or
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return bool True when at least one enabled entry subscribes.
	 */
	private function has_phase_transition_subscriber( array $job ): bool {
		$settings = $job['settings_snapshot'] ?? get_option( 'backupridge_settings', [] );
		if ( ! is_array( $settings ) || empty( $settings['webhooks'] ) || ! is_array( $settings['webhooks'] ) ) {
			return false;
		}

		foreach ( $settings['webhooks'] as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['enabled'] ) ) {
				continue;
			}
			$events = (array) ( $entry['events'] ?? [] );
			if ( in_array( 'phase_transition', $events, true ) || in_array( 'all', $events, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Format email notification body
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job    Job data.
	 * @param string               $status 'success' or 'failed'.
	 * @return string Email body.
	 */
	private static function format_notification_body( array $job, string $status ): string {
		$duration = ( $job['updated_at'] ?? time() ) - ( $job['created_at'] ?? time() );
		$size     = 0;
		foreach ( $job['archives'] ?? [] as $path ) {
			$size += file_exists( $path ) ? filesize( $path ) : 0;
		}

		$body = sprintf(
			/* translators: 1: status, 2: job ID, 3: duration in seconds, 4: formatted size */
			__( "Backup Status: %1\$s\nJob ID: %2\$s\nDuration: %3\$d seconds\nTotal Size: %4\$s\n", 'backupridge' ),
			ucfirst( str_replace( '_', ' ', $status ) ),
			$job['id'],
			$duration,
			function_exists( 'size_format' ) ? size_format( $size ) : ( $size / 1024 / 1024 ) . ' MB'
		);

		// Labelled rather than raw provider ids (#597) so the recipient can tell which
		// destination missed out without cross-referencing Settings.
		$upload_failures = self::describe_upload_failures( $job );
		if ( ! empty( $upload_failures ) ) {
			$body .= "\n" . __( 'Upload Failures:', 'backupridge' ) . "\n";
			foreach ( $upload_failures as $destination => $message ) {
				$body .= sprintf( "  - %s: %s\n", $destination, $message );
			}
		}

		return $body;
	}

	/**
	 * Clean up temporary files
	 *
	 * Debris is never silent: whatever survives the delete (permission error, NFS lock, a
	 * handle still open) is reported to the job log and to the `backupridge_temp_cleanup_incomplete`
	 * action with the path and the byte count left behind, so leftover GB can be attributed
	 * to a cause instead of being discovered by hand months later (#605).
	 *
	 * Public and static so {@see \BackupRidge\Core\FailureNotifier} can run the exact same
	 * cleanup for failures declared outside this engine's own process (watchdog
	 * retry-exhaustion, ShutdownHandler OOM/fatal), which previously left the temp dir
	 * behind for the 30-day purge to eventually sweep (#1025). Safe to call more than
	 * once for the same job: once the temp dir is gone, later calls are a no-op.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job    Job data.
	 * @param StatusManager|null   $status Optional status manager to log an incomplete-cleanup
	 *                                     warning against the job. When null (no status manager
	 *                                     available, e.g. from the watchdog/shutdown paths), the
	 *                                     `backupridge_debug_log()` call and the
	 *                                     `backupridge_temp_cleanup_incomplete` action still fire.
	 * @return void
	 */
	public static function cleanup_temp_files( array $job, ?StatusManager $status = null ): void {
		$temp_dir = self::get_temp_dir( $job );
		if ( ! is_dir( $temp_dir ) ) {
			return;
		}

		$residue = self::recursive_delete( $temp_dir );
		if ( $residue['failed'] < 1 ) {
			return;
		}

		$size    = \function_exists( 'size_format' ) ? (string) \size_format( $residue['bytes'] ) : $residue['bytes'] . ' B';
		$message = \sprintf(
			/* translators: 1: number of files or directories, 2: formatted size, 3: directory path */
			\__( 'Temp cleanup incomplete: %1$d item(s) (%2$s) could not be removed from %3$s. Check permissions on that directory -- the space stays used until it is cleared.', 'backupridge' ),
			$residue['failed'],
			$size,
			$temp_dir
		);

		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' !== $job_id && null !== $status ) {
			$status->log( $job_id, 'warning', $message );
		}
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( $message );
		}

		\do_action( 'backupridge_temp_cleanup_incomplete', $temp_dir, $residue['failed'], $residue['bytes'] );
	}

	/**
	 * Recursively delete directory, reporting anything it could not remove.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir Directory path.
	 * @return array{failed: int, bytes: int} Count of entries left behind and their total size in bytes.
	 */
	private static function recursive_delete( string $dir ): array {
		$residue = [
			'failed' => 0,
			'bytes'  => 0,
		];

		if ( ! is_dir( $dir ) ) {
			return $residue;
		}

		$files = glob( $dir . '/*', GLOB_MARK );
		if ( false === $files ) {
			// The directory exists but cannot be listed — it stays on disk, so report it.
			$residue['failed'] = 1;
			return $residue;
		}

		foreach ( $files as $file ) {
			$file = rtrim( $file, '/' );
			if ( is_dir( $file ) ) {
				$child              = self::recursive_delete( $file );
				$residue['failed'] += $child['failed'];
				$residue['bytes']  += $child['bytes'];
				continue;
			}

			$size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Size is diagnostic only; a vanished file simply reports 0.
			if ( ! @unlink( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Plugin-owned temp file; the return value is checked and reported below.
				++$residue['failed'];
				$residue['bytes'] += $size;
			}
		}

		// A directory that still holds undeletable children cannot be removed either; count
		// it only when nothing under it failed, so the tally stays a count of real debris.
		if ( ! @rmdir( $dir ) && is_dir( $dir ) && $residue['failed'] < 1 ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Return value is checked; failure is reported by the caller.
			$residue['failed'] = 1;
		}

		return $residue;
	}
}
