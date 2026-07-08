<?php
/**
 * Lock manager for backup operations
 *
 * Manages file-based locks to prevent concurrent backup executions.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

// phpcs:disable WordPress.WP.AlternativeFunctions -- File-based locking requires direct fopen/fwrite/touch/unlink.

/**
 * Lock manager class
 */
class LockManager {
	/**
	 * Base directory for lock files
	 *
	 * @var string
	 */
	private $base_dir;

	/**
	 * Open file handles for acquired locks (job_id => resource).
	 *
	 * @var array<string, resource>
	 */
	private $handles = [];

	/**
	 * Constructor
	 *
	 * @param string $base_dir Base directory for lock files.
	 */
	public function __construct( string $base_dir ) {
		$this->base_dir = $base_dir;
	}

	/**
	 * Attempt to acquire a lock for a Job
	 *
	 * Uses flock(LOCK_EX|LOCK_NB) for atomic acquisition. Returns false if another
	 * process holds an active lock. Stale locks (mtime older than overlap_window) are
	 *
	 * @param string $job_id         Job ID.
	 * @param int    $overlap_window Overlap window in seconds (default 30).
	 * @return bool True if lock acquired, false if active lock exists.
	 */
	public function acquire( string $job_id, int $overlap_window = 30 ): bool {
		$path = $this->lock_path( $job_id );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Lock file I/O required for flock.
		$handle = fopen( $path, 'c' );
		if ( false === $handle ) {
			return false;
		}

		$got_lock = flock( $handle, LOCK_EX | LOCK_NB );
		if ( $got_lock ) {
			$this->write_pid_and_touch( $handle, $path );
			$this->handles[ $job_id ] = $handle;
			return true;
		}

		// Could not get lock. Check if lock file is stale (no active owner).
		clearstatcache( true, $path );
		$age = file_exists( $path ) ? time() - (int) filemtime( $path ) : $overlap_window;
		fclose( $handle );
		if ( $age < $overlap_window ) {
			return false;
		}
		@unlink( $path );
		// Retry once: open and try flock again.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Lock file I/O required for flock.
		$handle = fopen( $path, 'c' );
		if ( false === $handle ) {
			return false;
		}
		$got_lock = flock( $handle, LOCK_EX | LOCK_NB );
		if ( ! $got_lock ) {
			fclose( $handle );
			return false;
		}
		$this->write_pid_and_touch( $handle, $path );
		$this->handles[ $job_id ] = $handle;
		return true;
	}

	/**
	 * Write current PID to lock file and update mtime.
	 *
	 * @param resource $handle Open lock file handle.
	 * @param string   $path   Lock file path (for touch).
	 * @return void
	 */
	private function write_pid_and_touch( $handle, string $path ): void {
		ftruncate( $handle, 0 );
		rewind( $handle );
		fwrite( $handle, (string) getmypid() );
		fflush( $handle );
		touch( $path );
	}

	/**
	 * Refresh lock timestamp
	 *
	 * Updates PID in lock file and mtime. If this process holds the lock handle,
	 * uses it; otherwise touches the file only (e.g. after external reopen).
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function refresh( string $job_id ): void {
		$path = $this->lock_path( $job_id );
		if ( isset( $this->handles[ $job_id ] ) && is_resource( $this->handles[ $job_id ] ) ) {
			$this->write_pid_and_touch( $this->handles[ $job_id ], $path );
			return;
		}
		touch( $path );
	}

	/**
	 * Release lock
	 *
	 * Releases flock, closes handle, and removes lock file.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function release( string $job_id ): void {
		$path = $this->lock_path( $job_id );
		if ( isset( $this->handles[ $job_id ] ) && is_resource( $this->handles[ $job_id ] ) ) {
			flock( $this->handles[ $job_id ], LOCK_UN );
			fclose( $this->handles[ $job_id ] );
			unset( $this->handles[ $job_id ] );
		}
		if ( file_exists( $path ) ) {
			@unlink( $path );
		}
	}

	/**
	 * Check if abort is requested
	 *
	 *
	 * @param string $job_id Job ID.
	 * @return bool True if abort flag exists.
	 */
	public function is_abort_requested( string $job_id ): bool {
		return file_exists( $this->abort_path( $job_id ) );
	}

	/**
	 * Create abort flag
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function create_abort_flag( string $job_id ): void {
		touch( $this->abort_path( $job_id ) );
	}

	/**
	 * Clear abort flag
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function clear_abort_flag( string $job_id ): void {
		$path = $this->abort_path( $job_id );
		if ( file_exists( $path ) ) {
			@unlink( $path );
		}
	}

	/**
	 * Check if a lock is currently active (exists and recently modified).
	 *
	 * Used to detect orphaned "running" jobs where the process died.
	 *
	 * @param string $job_id Job ID.
	 * @param int    $window Seconds within which lock mtime must fall (default 300 = 5 min).
	 * @return bool True if lock exists and was modified within window.
	 */
	public function is_lock_active( string $job_id, int $window = 300 ): bool {
		$path = $this->lock_path( $job_id );
		if ( ! file_exists( $path ) ) {
			return false;
		}
		$age = time() - (int) filemtime( $path );
		return $age < $window;
	}

	/**
	 * Get lock file path
	 *
	 * @param string $job_id Job ID.
	 * @return string Lock file path.
	 */
	private function lock_path( string $job_id ): string {
		return $this->base_dir . '/.lock-' . $job_id;
	}

	/**
	 * Get abort flag path
	 *
	 * @param string $job_id Job ID.
	 * @return string Abort flag path.
	 */
	private function abort_path( string $job_id ): string {
		return $this->base_dir . '/.abort-' . $job_id;
	}
}
