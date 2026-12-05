<?php
/**
 * Log manager for backup operations
 *
 * Manages log file writing and reading.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Progress;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Local log file rotation requires direct unlink (see phpcs.xml).

/**
 * Log manager class
 */
class LogManager {
	/**
	 * Canonical informational level.
	 */
	public const LEVEL_INFO = 'info';

	/**
	 * Canonical warning level.
	 */
	public const LEVEL_WARNING = 'warning';

	/**
	 * Canonical error level.
	 */
	public const LEVEL_ERROR = 'error';

	/**
	 * Canonical critical level.
	 */
	public const LEVEL_CRITICAL = 'critical';

	/**
	 * Canonical debug level -- diagnostic detail meant for the Technical log view only,
	 * hidden from Simple mode client-side (#1086).
	 */
	public const LEVEL_DEBUG = 'debug';

	/**
	 * Allowlist of canonical log levels (case-insensitive at the input boundary).
	 *
	 * @var array<int, string>
	 */
	private const VALID_LEVELS = [
		self::LEVEL_INFO,
		self::LEVEL_WARNING,
		self::LEVEL_ERROR,
		self::LEVEL_CRITICAL,
		self::LEVEL_DEBUG,
	];

	/**
	 * Log directory
	 *
	 * @var string
	 */
	private $log_dir;

	/**
	 * Constructor
	 *
	 * @param string $log_dir Log directory path.
	 */
	public function __construct( string $log_dir ) {
		$this->log_dir = $log_dir;
	}

	/**
	 * Write a log entry for a Job
	 *
	 * Format: [{ISO8601}] [{LEVEL}] {message}
	 *
	 * Unknown or typo'd levels (e.g. `'warn'`, `'fatal'`) are normalized to
	 * `LEVEL_INFO` so the on-disk log stays within the documented vocabulary.
	 *
	 * @param string $job_id  Job ID.
	 * @param string $level   Log level (info, warning, error, critical, debug).
	 * @param string $message Log message.
	 * @param bool   $nonblocking Skip the entry if the log is locked.
	 * @return void
	 */
	public function log( string $job_id, string $level, string $message, bool $nonblocking = false ): void {
		if ( ! $this->validate_job_id( $job_id ) ) {
			return;
		}
		$path  = $this->get_log_path( $job_id );
		$entry = sprintf(
			"[%s] [%s] %s\n",
			\gmdate( 'c' ),
			\strtoupper( self::normalize_level( $level ) ),
			$message
		);
		if ( ! $nonblocking ) {
			\file_put_contents( $path, $entry, FILE_APPEND | LOCK_EX );
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Nonblocking append requires access to the log handle.
		$stream = \fopen( $path, 'ab' );
		if ( false === $stream ) {
			return;
		}
		try {
			if ( \flock( $stream, LOCK_EX | LOCK_NB ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Append under the already-acquired nonblocking lock.
				\fwrite( $stream, $entry );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the advisory lock with the handle.
			\fclose( $stream );
		}
	}

	/**
	 * Normalize a caller-supplied level to one of the canonical lowercase values.
	 *
	 * Performs a case-insensitive match against {@see self::VALID_LEVELS} and
	 * falls back to {@see self::LEVEL_INFO} for any unknown input.
	 *
	 * @since 1.24.0
	 *
	 * @param string $level Raw level supplied by the caller.
	 * @return string Canonical lowercase level.
	 */
	private static function normalize_level( string $level ): string {
		$candidate = \strtolower( \trim( $level ) );
		if ( \in_array( $candidate, self::VALID_LEVELS, true ) ) {
			return $candidate;
		}
		return self::LEVEL_INFO;
	}

	/**
	 * Get log contents for a Job
	 *
	 * @param string $job_id Job ID.
	 * @return string Log contents.
	 */
	public function get_log_contents( string $job_id ): string {
		if ( ! $this->validate_job_id( $job_id ) ) {
			return '';
		}
		$path = $this->get_log_path( $job_id );
		return \file_exists( $path ) ? \file_get_contents( $path ) : '';
	}

	/**
	 * Get log file path for a Job
	 *
	 * Log files use the same base stem as backup archives (`backup_name_stem`, e.g. prefix_YYYYMMDD_HHMMSS-{secret}).
	 * part of the filename. When a job row exists, `backup_name_stem` is preferred (matches the on-disk archive
	 * name), with `backup_name` as a fallback. Otherwise the path is `{identifier}.log` (log list basename or
	 * legacy `job_id.log`).
	 *
	 * @param string $job_id Job id from the job record, or the log file stem shown on the Logs page.
	 * @return string Log file path.
	 */
	public function get_log_path( string $job_id ): string {
		$job = \get_option( 'backupridge_job_' . $job_id, null );
		if ( \is_array( $job ) ) {
			$raw  = ! empty( $job['backup_name_stem'] ) ? (string) $job['backup_name_stem'] : ( ! empty( $job['backup_name'] ) ? (string) $job['backup_name'] : '' );
			$stem = \preg_replace( '/[^a-zA-Z0-9._-]/', '', $raw );
			if ( '' !== $stem ) {
				return $this->log_dir . '/' . $stem . '.log';
			}
		}
		return $this->log_dir . '/' . $job_id . '.log';
	}

	/**
	 * Validate that a job_id is safe for use in file paths.
	 *
	 * Allows only alphanumeric characters, hyphens, underscores, and dots.
	 * Rejects path separators and traversal patterns.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID to validate.
	 * @return bool True if the job_id is safe.
	 */
	public function validate_job_id( string $job_id ): bool {
		if ( '' === $job_id ) {
			return false;
		}
		return 1 === \preg_match( '/^[a-zA-Z0-9._-]+$/', $job_id );
	}

	/**
	 * List log files in the log directory (for Logs page).
	 *
	 * @return array<int, array{id: string, name: string, size: int, modified: int}> List of log file info.
	 */
	public function list_log_files(): array {
		$files = \glob( $this->log_dir . '/*.log' );
		if ( false === $files ) {
			return [];
		}
		$out = [];
		foreach ( $files as $path ) {
			$basename = \basename( $path, '.log' );
			$out[]    = [
				'id'       => $basename,
				'name'     => $basename . '.log',
				'size'     => \file_exists( $path ) ? (int) \filesize( $path ) : 0,
				'modified' => \file_exists( $path ) ? (int) \filemtime( $path ) : 0,
			];
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['modified'] <=> $a['modified'];
			}
		);
		return $out;
	}

	/**
	 * Delete a single log file by list id (filename stem).
	 *
	 * The file must reside under the configured log directory (path traversal safe).
	 *
	 * @since 1.22.0
	 *
	 * @param string $log_id Log list id (basename without .log).
	 *
	 * @return bool True if the file existed and was removed.
	 */
	public function delete_log_file( string $log_id ): bool {
		if ( ! $this->validate_job_id( $log_id ) ) {
			return false;
		}
		$path      = $this->log_dir . '/' . $log_id . '.log';
		$real_dir  = \realpath( $this->log_dir );
		$real_file = \file_exists( $path ) ? \realpath( $path ) : false;
		if ( false === $real_dir || false === $real_file ) {
			return false;
		}
		$dir_with_sep = $real_dir . \DIRECTORY_SEPARATOR;
		if ( 0 !== \strpos( $real_file, $dir_with_sep ) && $real_file !== $real_dir ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink -- Best-effort log deletion; file may already be gone. VIPMinimum unlink restriction is irrelevant outside VIP hosting.
		return @\unlink( $real_file );
	}

	/**
	 * Purge logs older than specified days
	 *
	 * @param int $days Number of days.
	 * @return int Number of files deleted.
	 */
	public function purge_old_logs( int $days ): int {
		$cutoff = \time() - ( $days * DAY_IN_SECONDS );
		$count  = 0;
		$files  = \glob( $this->log_dir . '/*.log' );

		$files_array = false !== $files ? $files : [];
		foreach ( $files_array as $file ) {
			if ( \filemtime( $file ) < $cutoff ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink -- Best-effort purge of stale log files; file may already be gone. VIPMinimum restriction is irrelevant outside VIP hosting.
				@\unlink( $file );
				++$count;
			}
		}

		return $count;
	}
}
