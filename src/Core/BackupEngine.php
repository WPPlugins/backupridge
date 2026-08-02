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
use BackupRidge\Storage\StorageManager;
use BackupRidge\Admin\SettingsManager;
use BackupRidge\Utils\HostEnvironmentSnapshot;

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
	 * Max retries for archive part transfer (move/copy) with verification.
	 *
	 * @var int
	 */
	private const ARCHIVE_TRANSFER_MAX_RETRIES = 3;

	/**
	 * Delay in seconds between transfer retries (slow/unreliable hosts).
	 *
	 * @var int
	 */
	private const ARCHIVE_TRANSFER_RETRY_DELAY_SEC = 2;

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
	private function get_backup_dir(): string {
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
	private function get_temp_dir( array $job ): string {
		if ( ! empty( $job['temp_dir'] ) ) {
			return (string) $job['temp_dir'];
		}
		$base_name = $this->get_backup_name( $job );
		$suffix    = \preg_replace( '/[^a-z0-9]/i', '', \substr( (string) $job['id'], -6 ) );
		$dir_name  = $base_name . '_' . $suffix;
		return $this->get_backup_dir() . '/tmp/' . $dir_name;
	}

	/**
	 * Get backups directory (final location for backup archives).
	 *
	 * @since 1.0.0
	 *
	 * @return string Path to wp-content/backupridge/backups (or configured base + /backups).
	 */
	private function get_backups_dir(): string {
		return \function_exists( 'backupridge_get_backups_dir' ) ? \backupridge_get_backups_dir() : ( $this->get_backup_dir() . '/backups' );
	}

	/**
	 * Get backup name (stem) for file naming; fallback to job id when missing.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return string Backup name stem or job id.
	 */
	private function get_backup_name( array $job ): string {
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

		// Create temp directory.
		$temp_dir = $this->get_temp_dir( $job );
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

		// Set archive path and format for FileBackup phase. Temp dir is under backupridge/tmp; archive
		// and other temp filenames use the same format as settings (prefix_YYYYMMDD_HHMMSS from backup_name).
		// Completed archives are moved to backupridge/backups in phase_archive.
		$settings       = $job['settings_snapshot'] ?? \get_option( 'backupridge_settings', [] );
		$archive_format = $settings['archive_format'] ?? 'zip';
		$archive_ext    = 'zip' === $archive_format ? '.zip' : ( 'tar.gz' === $archive_format ? '.tar.gz' : '.zip' );
		$base_name      = $this->get_backup_name( $job );
		$archive_path   = $temp_dir . '/' . $base_name . $archive_ext;
		$max_size_mb    = (int) ( $settings['archive_max_size_mb'] ?? 100 );

		// Store temp directory, archive path, and format.
		$this->task_manager->update_job(
			$job['id'],
			[
				'temp_dir'      => $temp_dir,
				'archive_path'  => $archive_path,
				'archive_format' => $archive_format,
			]
		);

		$this->status->log( $job['id'], 'info', sprintf( 'Archive format: %s, Max size: %d MB', $archive_format, $max_size_mb ) );

		// Skip size estimate at init; real total is set from the file scan at the start of the files phase.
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

		$job_id = $job['id'] ?? '';
		foreach ( $file_components as $key => $component ) {
			if ( ! empty( $components[ $key ] ) ) {
				$root = $this->get_component_root( $component );
				if ( $root && \is_dir( $root ) ) {
					$total += $this->estimate_component_size( $root, $component, $components, $job_id );
				}
			}
		}

		return $total > 0 ? $total : 1024 * 1024; // Minimum 1 MB.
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
	 * @since 1.0.0
	 *
	 * @param string               $root       Root directory path.
	 * @param string               $component  Component name (for logging context).
	 * @param array<string, mixed> $components All selected components (for component-specific exclusions).
	 * @param string               $job_id     Job ID (for backup log when fallback is used).
	 * @return int Estimated size in bytes.
	 */
	private function estimate_component_size( string $root, string $component, array $components, string $job_id ): int {
		$total = 0;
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

		try {
			// Do not use CATCH_GET_CHILD: when init runs with limited permissions, skipping
			// every unreadable subdir would yield a tiny partial total (e.g. 917 KB) while the
			// backup (often a different process) can read all dirs. On first unreadable dir we
			// throw and use the 50 MB fallback so the progress bar stays usable.
			// Skip descending into this plugin's build directory to avoid permission-denied
			// on dev setups (ExclusionManager also excludes it from the backup).
			$inner    = new \RecursiveDirectoryIterator( $root, \RecursiveDirectoryIterator::SKIP_DOTS );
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
			}
		} catch ( \Throwable $e ) {
			// If scanning fails, fall back to a conservative estimate and log to backup log.
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( \sprintf( 'Failed to estimate size for component %s: %s', $component, $e->getMessage() ) );
			}
			if ( '' !== $job_id ) {
				$message = $this->format_estimation_failure_message( $component, $e );
				$this->status->log( $job_id, 'warning', $message );
			}
			return 50 * 1024 * 1024; // Fallback: 50 MB per component.
		}

		return $total;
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
				\__( 'Size estimation skipped for %1$s — %3$s (path: %2$s). Progress bar may be approximate.', 'backupridge' ),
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
		// Apply filter hook (allows override).
		$base_weights = apply_filters( 'backupridge_phase_weights', self::DEFAULT_WEIGHTS );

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
	 */
	public function execute( string $job_id ): void {
		// Step 1: Load Job.
		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job ) {
			return; // Job not found, exit gracefully.
		}

		// Job status is already 'running' only when a previous execute() call already made
		// the pending/failed -> running transition below and this call is therefore a
		// resumption (self-call or WP-Cron), not the job's first slice (#523).
		if ( 'running' === ( $job['status'] ?? '' ) ) {
			$this->maybe_check_version_mismatch( $job );
		}

		// Step 2: Transition to running.
		if ( 'pending' === $job['status'] || 'failed' === $job['status'] ) {
			$this->task_manager->transition_status( $job_id, 'running' );
			$job = $this->task_manager->get_job( $job_id );
		}
		if ( 'running' !== $job['status'] ) {
			return; // Invalid state, exit.
		}

		// Clear trigger throttles so the next pause can be kicked from any request or dashboard if needed.
		\delete_transient( 'backupridge_status_poll_trigger_' . $job_id );
		\delete_transient( 'backupridge_any_request_trigger_' . $job_id );

		// Register shutdown handler so fatal errors (timeout, OOM, other) are handled and lock released.
		$task_manager     = $this->task_manager;
		$lock             = $this->lock;
		$resumption_count = (int) ( $job['resumption_count'] ?? 0 );
		\set_transient( 'backupridge_current_job_id', $job_id, 3600 );
		\set_transient( 'backupridge_current_job_resumption_count', $resumption_count, 3600 );
		\register_shutdown_function(
			function () use ( $task_manager, $lock ): void {
				$error      = \error_get_last();
				$job_id     = \get_transient( 'backupridge_current_job_id' );
				$resumption = (int) \get_transient( 'backupridge_current_job_resumption_count' );
				ShutdownHandler::handle( $error, \is_string( $job_id ) ? $job_id : null, $resumption, $task_manager, $lock, null );
			}
		);

		$window = (int) ( $job['resume_interval'] ?? 120 );
		if ( ! $this->lock->acquire( $job_id, $window ) ) {
			// Another process active; increase interval and back off.
			$settings     = get_option( 'backupridge_settings', [] );
			$new_interval = min(
				$window + 120,
				(int) ( $settings['resume_interval_max'] ?? 900 )
			);
			$this->task_manager->update_job( $job_id, [ 'resume_interval' => $new_interval ] );
			return;
		}

		// Reload after lock acquisition so we do not proceed with stale in-memory state.
		// Another worker may have completed/aborted the job between the initial get_job()
		// call and lock acquisition.
		$job = $this->task_manager->get_job( $job_id );
		if ( ! is_array( $job ) ) {
			$this->lock->release( $job_id );
			return;
		}
		if ( 'running' !== ( $job['status'] ?? '' ) ) {
			$this->lock->release( $job_id );
			return;
		}

		// Clear watchdog retry count so this segment gets full retries if the next resumption fails.
		\delete_transient( 'backupridge_watchdog_retry_' . $job_id );

		$this->resumption->init_for_job(
			$job,
			function ( string $jid, string $level, string $msg ): void {
				$this->status->log( $jid, $level, $msg );
			}
		);
		$this->status->init_for_job( $job );
		$this->memory->attempt_increase_limit();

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
				$this->task_manager->update_job( $job_id, [ 'current_phase' => $phase ] );
				$this->status->set_phase( $phase );
				$this->status->log_if_changed( $job_id, 'info', 'starting_phase', sprintf( 'Starting phase: %s', $phase ) );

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
			$final_status = ! empty( $job['upload_failures'] ) ? 'complete_with_warnings' : 'complete';
			$this->task_manager->transition_status( $job_id, $final_status );
			$this->status->set_complete(
				[
					'resumption_count'      => (int) ( $job['resumption_count'] ?? 0 ),
					'archive_count'         => count( $job['archives'] ?? [] ),
					'archive_total_bytes'   => (int) ( $job['archive_total_bytes'] ?? 0 ),
				]
			);

			// Enforce retention now that the job has reached its terminal status. Moved here
			// from StorageManager::upload_all()'s per-provider loop (#409 items 2/3): running
			// mid-upload skipped any provider that finished in an earlier resumption segment
			// (early-exit before housekeeping), and running before the job's final status was
			// persisted meant cleanup_old_backups() didn't yet count the job that just
			// finished. Isolated in its own try/catch — a retention failure must never turn a
			// successfully completed backup into a failed one.
			try {
				$this->storage_manager->enforce_retention_for_job( $job );
				$post_completion_scheduler = \BackupRidge\Core\Plugin::get_scheduler();
				if ( null !== $post_completion_scheduler ) {
					$post_completion_scheduler->cleanup_old_backups();
				}
			} catch ( \Throwable $e ) {
				\do_action( 'backupridge_retention_error', $e->getMessage() );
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
				'critical',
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
				$this->send_failure_notification( $job_after );
				// A failed job has no further use for its partially-built archive/DB dump —
				// there is no resumption to preserve it for. Without this, the tmp dir is only
				// ever swept by the 30-day purge_old_failed_jobs() cron, so a repeatedly
				// failing site silently accumulates multi-hundred-MB debris under
				// wp-content/uploads/backupridge/tmp/ until then (#534).
				try {
					$this->cleanup_temp_files( $job_after );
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
			\delete_transient( 'backupridge_current_job_id' );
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
		if ( $e instanceof \Error && ( strpos( $msg, 'memory' ) !== false || strpos( $msg, 'exhausted' ) !== false ) ) {
			if ( 'upload' === $current_phase ) {
				return \__( 'Backup ran out of memory during upload. Try reducing the maximum archive size (Settings → Archive) so each part fits within the PHP memory limit.', 'backupridge' );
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

		$temp_dir    = $this->get_temp_dir( $job );
		$base_name   = $this->get_backup_name( $job );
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
	 */
	private function phase_files( array $job ): void {
		$abort_check = function () use ( $job ): bool {
			return $this->lock->is_abort_requested( $job['id'] );
		};
		$paths       = $this->file_backup->backup( $job, $abort_check );
		if ( ! empty( $paths ) ) {
			$this->task_manager->update_job( $job['id'], [ 'archives' => $paths ] );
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

			$stem       = ! empty( $job['backup_name_stem'] ) ? (string) $job['backup_name_stem'] : $this->get_backup_name( $job );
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

				$basename   = \is_string( $src_path ) ? \basename( $src_path ) : '';
				$ext        = ( \strlen( $basename ) >= 7 && '.tar.gz' === \substr( $basename, -7 ) ) ? 'tar.gz' : ( \is_string( $src_path ) ? \pathinfo( $src_path, PATHINFO_EXTENSION ) : 'zip' );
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

		$this->status->log( $job['id'], 'info', sprintf( 'Upload phase: Uploading to %d destination(s)', count( $job['remote_destinations'] ) ) );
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
				$status->log( $job_id, 'info', sprintf( 'Upload phase: %s provider %s (%s)', $verb, $provider_id, $provider_type ) );
			},
			10,
			4
		);
		\add_action(
			'backupridge_upload_provider_skipped',
			static function ( string $provider_id ) use ( $status, $job_id ): void {
				$status->log( $job_id, 'info', sprintf( 'Upload phase: Provider %s already completed, skipping', $provider_id ) );
			}
		);

		$upload_results = $this->storage_manager->upload_all( $job, $abort_check, $resumption_check );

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
						__( 'Upload phase: Provider %1$s failed — %2$s', 'backupridge' ),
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
		if ( ! empty( $upload_failures ) ) {
			$updates['upload_failures'] = $upload_failures;
		}
		if ( ! empty( $updates ) ) {
			$this->task_manager->update_job( $job['id'], $updates );
		}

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
		$this->status->log( $job['id'], 'info', 'Finalize phase: Creating manifest and sending notifications' );

		// Create manifest (checksums are time-bounded to avoid finalize timeout).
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
		$this->cleanup_temp_files( $job );

		$this->status->log( $job['id'], 'info', 'Finalize phase: Completed' );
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
			$base_name = $this->get_backup_name( $job );
			$db_file   = $this->get_temp_dir( $job ) . '/' . $base_name . '_database.sql';
		}

		return [
			'version'          => defined( 'BACKUPRIDGE_VERSION' ) ? BACKUPRIDGE_VERSION : '1.0.0',
			'job_id'           => $job['id'],
			'created_at'       => $job['created_at'] ?? time(),
			'completed_at'     => time(),
			'components'       => $job['backup_components'] ?? [],
			'archives'         => $job['archives'] ?? [],
			'database_file'    => $db_file,
			'checksums'        => $this->calculate_checksums( $job ),
			'host_environment' => HostEnvironmentSnapshot::capture(),
		];
	}

	/**
	 * Calculate SHA-256 checksums for all archives (time-bounded to avoid finalize timeout).
	 *
	 * On large backups (many or large parts), hashing can exceed PHP max_execution_time and
	 * cause the process to exit before "Completed phase: finalize", leaving the job stuck.
	 * This method stops after a time budget and returns partial checksums so finalize can complete.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job           Job data.
	 * @param int                  $time_budget_sec Maximum seconds to spend hashing (default 90).
	 * @return array<string, string> Filename => checksum map (may be partial if budget exceeded).
	 */
	private function calculate_checksums( array $job, int $time_budget_sec = 90 ): array {
		$checksums = [];
		$deadline  = time() + $time_budget_sec;
		$archives  = $job['archives'] ?? [];

		foreach ( $archives as $path ) {
			if ( time() >= $deadline ) {
				continue;
			}
			if ( file_exists( $path ) ) {
				$checksums[ basename( $path ) ] = hash_file( 'sha256', $path );
			}
		}

		$total = count( $archives );
		if ( count( $checksums ) < $total ) {
			$this->status->log(
				$job['id'],
				'info',
				sprintf(
					/* translators: 1: number of archive parts with checksums, 2: total parts */
					__( 'Finalize: checksums computed for %1$d of %2$d parts (time budget reached).', 'backupridge' ),
					count( $checksums ),
					$total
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
		$send            = ( $settings['email_on_success'] ?? $settings['notification_on_success'] ?? true ) ? true : false;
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
			$body = $this->format_notification_body( $job, $has_warnings ? 'complete_with_warnings' : 'success' );
			if ( null !== $this->mailer ) {
				( $this->mailer )( $email, $subject, $body );
			} else {
				wp_mail( $email, $subject, $body );
			}
		}

		$webhook_on_success = ( $settings['webhook_on_success'] ?? true ) ? true : false;
		if ( $webhook_on_success ) {
			do_action( 'backupridge_send_webhook', $job );
		}
	}

	/**
	 * Send failure notification (email and/or webhook per settings).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data (with settings_snapshot).
	 * @return void
	 */
	private function send_failure_notification( array $job ): void {
		$settings = $job['settings_snapshot'] ?? [];
		if ( ! empty( $settings['email_on_failure'] ) ) {
			$email   = ! empty( $settings['notification_email'] ) ? $settings['notification_email'] : get_option( 'admin_email' );
			$subject = sprintf(
				/* translators: %s: site name */
				__( '[%s] Backup Failed', 'backupridge' ),
				function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : ''
			);
			$body = $this->format_notification_body( $job, 'failed' );
			if ( null !== $this->mailer ) {
				( $this->mailer )( $email, $subject, $body );
			} elseif ( function_exists( 'wp_mail' ) ) {
				wp_mail( $email, $subject, $body );
			}
		}

		$webhook_on_failure = ( $settings['webhook_on_failure'] ?? false ) ? true : false;
		if ( $webhook_on_failure ) {
			do_action( 'backupridge_send_webhook', $job );
		}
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
	private function format_notification_body( array $job, string $status ): string {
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

		$upload_failures = $job['upload_failures'] ?? [];
		if ( ! empty( $upload_failures ) ) {
			$body .= "\n" . __( 'Upload Failures:', 'backupridge' ) . "\n";
			foreach ( $upload_failures as $provider_id => $message ) {
				$body .= sprintf( "  - %s: %s\n", $provider_id, $message );
			}
		}

		return $body;
	}

	/**
	 * Clean up temporary files
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 */
	private function cleanup_temp_files( array $job ): void {
		$temp_dir = $this->get_temp_dir( $job );
		if ( is_dir( $temp_dir ) ) {
			$this->recursive_delete( $temp_dir );
		}
	}

	/**
	 * Recursively delete directory
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function recursive_delete( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = glob( $dir . '/*', GLOB_MARK );
		if ( false === $files ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( is_dir( $file ) ) {
				$this->recursive_delete( $file );
			} else {
				unlink( $file );
			}
		}
		rmdir( $dir );
	}
}
