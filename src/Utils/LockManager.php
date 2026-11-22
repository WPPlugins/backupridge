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
	 * reclaimed, but only once the recorded owner PID is confirmed dead — a live worker
	 * blocked inside a long operation (e.g. ZipArchive::close() on a large part) will not
	 * refresh the lock's mtime, so mtime alone is not proof of abandonment. Reclaiming from
	 * a still-live owner would delete-and-recreate the lock file, which silently breaks
	 * mutual exclusion (flock is per-inode: the live owner keeps its lock on the old inode
	 * while the new owner locks the new one), letting two workers write the same archive
	 *
	 * @param string $job_id         Job ID.
	 * @param int    $overlap_window Overlap window in seconds (default 30), or zero to rely only on flock.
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

		if ( 0 === $overlap_window ) {
			fclose( $handle );
			return false;
		}

		// Could not get lock. Check if lock file looks stale (no recent heartbeat).
		clearstatcache( true, $path );
		$age          = file_exists( $path ) ? time() - (int) filemtime( $path ) : $overlap_window;
		$lock_content = file_exists( $path ) ? (string) file_get_contents( $path ) : '';
		fclose( $handle );
		if ( $age < $overlap_window ) {
			return false;
		}
		if ( $this->is_pid_alive( $lock_content ) ) {
			// Owner is verifiably still running; a stale mtime just means it is blocked in
			// a long operation without a heartbeat, not that the lock was abandoned.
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
	 * Best-effort check for whether a recorded lock-owner PID is still running.
	 *
	 * Used only to decide whether a stale-looking lock is safe to reclaim. When liveness
	 * cannot be determined (no PID recorded, or no liveness check available on this host),
	 * this returns false so the existing mtime-based staleness check governs reclaim,
	 * matching prior behavior on platforms without posix/procfs.
	 *
	 * @param string $lock_content Raw contents of the lock file (expected to be a PID).
	 * @return bool True if the PID is confirmed to still be running.
	 */
	private function is_pid_alive( string $lock_content ): bool {
		$pid = self::parse_pid( $lock_content );
		if ( null === $pid ) {
			return false;
		}

		return true === self::pid_liveness( $pid );
	}

	/**
	 * Tri-state liveness check for a specific PID.
	 *
	 * Unlike {@see is_pid_alive()}, which collapses "confirmed dead" and "cannot tell"
	 * into false because both mean "safe to reclaim" for its caller, this distinguishes
	 * the two: a caller deciding whether a *lock*, not just a stale-looking mtime, still
	 * has a live owner needs to know when it simply cannot tell (#1360).
	 *
	 * @param int $pid Process ID to check.
	 * @return bool|null True/false when determinable; null when this host offers no
	 *                    posix/procfs liveness primitive to decide with.
	 */
	private static function pid_liveness( int $pid ): ?bool {
		if ( $pid <= 0 ) {
			return null;
		}

		if ( \function_exists( 'posix_kill' ) && \function_exists( 'posix_get_last_error' ) ) {
			// Signal 0 sends nothing; it only checks whether the PID exists and is reachable.
			// EPERM (process exists, owned by someone else) still counts as "alive".
			if ( @posix_kill( $pid, 0 ) ) {
				return true;
			}
			return \defined( 'POSIX_EPERM' ) ? POSIX_EPERM === posix_get_last_error() : 1 === posix_get_last_error();
		}

		if ( @is_dir( '/proc' ) ) {
			return @is_dir( '/proc/' . $pid );
		}

		return null;
	}

	/**
	 * Parse a lock file's raw contents into the PID it records.
	 *
	 * @param string $lock_content Raw contents of the lock file (expected to be a PID).
	 * @return int|null The PID, or null when the contents do not look like one.
	 */
	private static function parse_pid( string $lock_content ): ?int {
		$pid_str = trim( $lock_content );
		if ( '' === $pid_str || ! ctype_digit( $pid_str ) ) {
			return null;
		}
		$pid = (int) $pid_str;

		return $pid > 0 ? $pid : null;
	}

	/**
	 * Whether the process recorded as a job lock's current owner is confirmed alive.
	 *
	 * Consulted by the slice watchdog (#1360) as real liveness evidence before declaring a
	 * stale-*looking* slice dead: a lock file whose mtime has not been touched recently only
	 * means the owner has not heartbeated -- not that it is gone -- exactly the ambiguity
	 * PR#1298/#1304 resolved for parallel upload workers by treating checkpoint progress as
	 * proof of life. This reads the PID directly from the lock file on disk (there is no open
	 * handle to consult: the watchdog runs in a different request/process than the slice it
	 * is evaluating).
	 *
	 * @since 1.44.1
	 *
	 * @param string $job_id Job ID.
	 * @return bool|null True/false when determinable; null when the lock file is missing,
	 *                    unreadable, records no PID, or this host offers no posix/procfs
	 *                    liveness primitive to decide with.
	 */
	public function is_owner_process_alive( string $job_id ): ?bool {
		$path = $this->lock_path( $job_id );
		if ( ! file_exists( $path ) ) {
			return null;
		}

		$pid = self::parse_pid( (string) file_get_contents( $path ) );
		if ( null === $pid ) {
			return null;
		}

		return self::pid_liveness( $pid );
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
	 * @param string $job_id    Job ID.
	 * @param bool   $keep_file Keep the inode stable for flock-only callers.
	 * @return void
	 */
	public function release( string $job_id, bool $keep_file = false ): void {
		$path = $this->lock_path( $job_id );
		if ( isset( $this->handles[ $job_id ] ) && is_resource( $this->handles[ $job_id ] ) ) {
			flock( $this->handles[ $job_id ], LOCK_UN );
			fclose( $this->handles[ $job_id ] );
			unset( $this->handles[ $job_id ] );
		}
		if ( ! $keep_file && file_exists( $path ) ) {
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
