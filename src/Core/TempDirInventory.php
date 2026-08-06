<?php
/**
 * TempDirInventory - inventory of job working directories under uploads/backupridge/tmp
 *
 * @package BackupRidge
 * @since 1.33.0
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Temp dir inventory and cleanup require direct unlink/rmdir.

/**
 * Reads, classifies, and removes the job working directories under uploads/backupridge/tmp.
 *
 * Owns the filesystem half of #605's sweep so the automatic cron pass
 * ({@see Scheduler::purge_orphaned_temp_dirs()}) and the admin UI's read-only listing plus
 * manual reclaim (#621) decide what is orphaned by exactly the same rules.
 *
 * @since 1.33.0
 */
class TempDirInventory {

	/**
	 * Directory is claimed by a job that has not reached a terminal state.
	 *
	 * @var string
	 */
	public const STATE_IN_USE = 'in_use';

	/**
	 * Directory is unclaimed but something inside it was written very recently.
	 *
	 * @var string
	 */
	public const STATE_RECENT = 'recent';

	/**
	 * Directory is unclaimed and idle — debris, safe to reclaim.
	 *
	 * @var string
	 */
	public const STATE_ORPHANED = 'orphaned';

	/**
	 * How long a directory must sit untouched before a manual delete will take it, in seconds.
	 *
	 * Claim detection reads job records, and a run that has started writing before its record
	 * is persisted is briefly invisible to it. The automatic sweep rides out that window with
	 * its 12 h threshold; a manual reclaim wants to act now, so it uses this much shorter one
	 * instead of trusting the claim check alone.
	 *
	 * @var int
	 */
	public const MANUAL_DELETE_MIN_IDLE = 900;

	/**
	 * Job statuses after which a job can no longer own a working directory.
	 *
	 * @var array<int, string>
	 */
	private const TERMINAL_JOB_STATUSES = [ 'complete', 'complete_with_warnings', 'failed', 'aborted' ];

	/**
	 * Task manager instance.
	 *
	 * @var TaskManager
	 */
	private TaskManager $task_manager;

	/**
	 * Constructor.
	 *
	 * @param TaskManager $task_manager Task manager instance.
	 */
	public function __construct( TaskManager $task_manager ) {
		$this->task_manager = $task_manager;
	}

	/**
	 * Absolute path of the temp root, or '' when the uploads directory cannot be resolved.
	 *
	 * @since 1.33.0
	 *
	 * @return string Temp root path.
	 */
	public function get_temp_root(): string {
		$base = $this->get_backupridge_dir();

		return '' === $base ? '' : $base . '/tmp';
	}

	/**
	 * List every job working directory with its size, idle time, and state.
	 *
	 * Ordered largest first: the reason to look at this list at all is disk pressure, so the
	 * directory worth reclaiming should be the one on top.
	 *
	 * @since 1.33.0
	 *
	 * @return array<int, array{name: string, path: string, bytes: int, modified: int, idle: int, state: string, deletable: bool}> Entries.
	 */
	public function list_dirs(): array {
		$tmp_root = $this->get_temp_root();
		if ( '' === $tmp_root || ! \is_dir( $tmp_root ) ) {
			return [];
		}

		$dirs = \glob( $tmp_root . '/*', GLOB_ONLYDIR );
		if ( false === $dirs || [] === $dirs ) {
			return [];
		}

		$claimed  = $this->collect_live_job_temp_dirs();
		$now      = \time();
		$min_idle = $this->get_manual_delete_min_idle();

		$entries = [];
		foreach ( $dirs as $dir ) {
			$stats   = $this->measure_temp_dir( $dir );
			$idle    = \max( 0, $now - $stats['newest'] );
			$state   = $this->classify( $dir, $claimed, $idle, $min_idle );
			$entries[] = [
				'name'      => \basename( $dir ),
				'path'      => $dir,
				'bytes'     => $stats['bytes'],
				'modified'  => $stats['newest'],
				'idle'      => $idle,
				'state'     => $state,
				'deletable' => self::STATE_ORPHANED === $state,
			];
		}

		\usort(
			$entries,
			static function ( array $a, array $b ): int {
				return $b['bytes'] <=> $a['bytes'];
			}
		);

		return $entries;
	}

	/**
	 * Delete one working directory by name, on explicit admin request.
	 *
	 * Never trusts the caller's view of what is orphaned: the name is required to be a direct
	 * child of the temp root (no traversal, no absolute path), and the claim and idle checks
	 * are re-run here before anything is removed.
	 *
	 * @since 1.33.0
	 *
	 * @param string $name Directory name (basename only).
	 * @return array{deleted: bool, bytes: int, code: string} Outcome; `code` is a state constant,
	 *                                                        'invalid_name', 'not_found',
	 *                                                        'delete_failed', or 'deleted'.
	 */
	public function delete( string $name ): array {
		$tmp_root = $this->get_temp_root();
		if ( '' === $tmp_root || ! $this->is_valid_dir_name( $name ) ) {
			return $this->delete_result( false, 0, 'invalid_name' );
		}

		$dir = $tmp_root . '/' . $name;
		\clearstatcache( true, $dir );
		if ( ! \is_dir( $dir ) ) {
			return $this->delete_result( false, 0, 'not_found' );
		}

		$claimed = $this->collect_live_job_temp_dirs();
		$stats   = $this->measure_temp_dir( $dir );
		$idle    = \max( 0, \time() - $stats['newest'] );
		$state   = $this->classify( $dir, $claimed, $idle, $this->get_manual_delete_min_idle() );

		if ( self::STATE_ORPHANED !== $state ) {
			return $this->delete_result( false, $stats['bytes'], $state );
		}

		if ( ! $this->remove_temp_dir( $dir, $stats['bytes'] ) ) {
			return $this->delete_result( false, $stats['bytes'], 'delete_failed' );
		}

		return $this->delete_result( true, $stats['bytes'], 'deleted' );
	}

	/**
	 * Remove every unclaimed working directory idle for longer than $max_age.
	 *
	 * The filesystem-driven half of #605: a job killed hard runs no handler at all, so nothing
	 * job-record-driven ever removes its directory.
	 *
	 * @since 1.33.0
	 *
	 * @param int $max_age Idle seconds a directory must exceed to be swept.
	 */
	public function purge( int $max_age ): array {
		$tmp_root = $this->get_temp_root();
		if ( '' === $tmp_root || ! \is_dir( $tmp_root ) || $max_age < 1 ) {
			return [
				'removed' => 0,
				'freed'   => 0,
			];
		}

		$dirs = \glob( $tmp_root . '/*', GLOB_ONLYDIR );
		if ( false === $dirs || [] === $dirs ) {
			return [
				'removed' => 0,
				'freed'   => 0,
			];
		}

		$claimed = $this->collect_live_job_temp_dirs();
		$cutoff  = \time() - $max_age;
		$removed = 0;
		$freed   = 0;

		foreach ( $dirs as $dir ) {
			if ( isset( $claimed[ $this->temp_dir_key( $dir ) ] ) ) {
				continue;
			}

			$stats = $this->measure_temp_dir( $dir );
			if ( $stats['newest'] >= $cutoff ) {
				continue;
			}

			if ( ! $this->remove_temp_dir( $dir, $stats['bytes'] ) ) {
				continue;
			}

			++$removed;
			$freed += $stats['bytes'];
		}

		return [
			'removed' => $removed,
			'freed'   => $freed,
		];
	}

	/**
	 * Remove a directory and report whether it is actually gone.
	 *
	 * Debris that resists deletion is still debris — say so rather than retry silently on every
	 * cron tick and every backup (#605).
	 *
	 * @since 1.33.0
	 *
	 * @param string $dir   Directory path.
	 * @param int    $bytes Measured size, for the reclaim action and the failure log.
	 * @return bool True when the directory no longer exists.
	 */
	private function remove_temp_dir( string $dir, int $bytes ): bool {
		$this->recursive_delete_dir( $dir );
		\clearstatcache( true, $dir );

		if ( \is_dir( $dir ) ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'Orphaned temp sweep: could not remove %s (%d bytes remain) -- check permissions.',
						$dir,
						$bytes
					)
				);
			}

			return false;
		}

		/**
		 * Fires after an orphaned job temp directory has been removed.
		 *
		 * Fires for both the automatic sweep and an admin's manual reclaim (#621).
		 *
		 * @since 1.33.0
		 *
		 * @param string $dir   Directory that was removed.
		 * @param int    $bytes Bytes reclaimed.
		 */
		\do_action( 'backupridge_orphaned_temp_dir_removed', $dir, $bytes );

		return true;
	}

	/**
	 * Classify one directory.
	 *
	 * @since 1.33.0
	 *
	 * @param string              $dir      Directory path.
	 * @param array<string, true> $claimed  Claimed directory key set.
	 * @param int                 $idle     Seconds since the newest write inside the directory.
	 * @param int                 $min_idle Idle seconds required before a manual delete may take it.
	 * @return string One of the STATE_* constants.
	 */
	private function classify( string $dir, array $claimed, int $idle, int $min_idle ): string {
		if ( isset( $claimed[ $this->temp_dir_key( $dir ) ] ) ) {
			return self::STATE_IN_USE;
		}

		return $idle < $min_idle ? self::STATE_RECENT : self::STATE_ORPHANED;
	}

	/**
	 * Idle seconds a directory must reach before a manual delete will take it.
	 *
	 * @since 1.33.0
	 *
	 * @return int Seconds.
	 */
	private function get_manual_delete_min_idle(): int {
		/**
		 * Filter how long a job temp directory must sit untouched before the admin UI will
		 * delete it on request.
		 *
		 * Independent of `backupridge_orphaned_temp_dir_max_age`, which governs only the
		 * automatic sweep — disabling that sweep does not disable manual reclaim.
		 *
		 * @since 1.33.0
		 *
		 * @param int $min_idle Idle seconds. 0 allows deleting a directory written to just now.
		 */
		$min_idle = (int) \apply_filters( 'backupridge_temp_dir_manual_delete_min_idle', self::MANUAL_DELETE_MIN_IDLE );

		return \max( 0, $min_idle );
	}

	/**
	 * Whether a requested directory name is a plain direct child of the temp root.
	 *
	 * @since 1.33.0
	 *
	 * @param string $name Requested name.
	 * @return bool True when the name is safe to resolve against the temp root.
	 */
	private function is_valid_dir_name( string $name ): bool {
		if ( '' === $name || '.' === $name || '..' === $name ) {
			return false;
		}
		if ( \basename( $name ) !== $name ) {
			return false;
		}

		return ! \preg_match( '#[/\\\\]#', $name );
	}

	/**
	 * Build a delete() result array.
	 *
	 * @since 1.33.0
	 *
	 * @param bool   $deleted Whether the directory was removed.
	 * @param int    $bytes   Bytes measured (reclaimed when $deleted).
	 * @param string $code    Outcome code.
	 * @return array{deleted: bool, bytes: int, code: string} Result.
	 */
	private function delete_result( bool $deleted, int $bytes, string $code ): array {
		return [
			'deleted' => $deleted,
			'bytes'   => $bytes,
			'code'    => $code,
		];
	}

	/**
	 * Collect the temp directories of every job that is not in a terminal state.
	 *
	 * Keyed by resolved path so a candidate can be looked up directly.
	 *
	 * @since 1.33.0
	 *
	 * @return array<string, true> Set of protected temp directory keys.
	 */
	private function collect_live_job_temp_dirs(): array {
		$result = $this->task_manager->list_jobs( 1, 1000 );
		$jobs   = \is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];

		$claimed = [];
		foreach ( $jobs as $job ) {
			if ( ! \is_array( $job ) ) {
				continue;
			}
			$status = (string) ( $job['status'] ?? '' );
			if ( \in_array( $status, self::TERMINAL_JOB_STATUSES, true ) ) {
				continue;
			}
			foreach ( $this->candidate_temp_dirs( $job ) as $candidate ) {
				$claimed[ $this->temp_dir_key( $candidate ) ] = true;
			}
		}

		return $claimed;
	}

	/**
	 * List the temp directory paths a job could own.
	 *
	 * `temp_dir` is only stamped on the job once the init phase has run, so a job that is
	 * queued or mid-init is matched by the same name BackupEngine::get_temp_dir() would
	 * derive for it, plus the job-id form Scheduler::delete_job_temp_dir() falls back to.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return array<int, string> Candidate absolute paths.
	 */
	private function candidate_temp_dirs( array $job ): array {
		$candidates = [];
		if ( ! empty( $job['temp_dir'] ) ) {
			$candidates[] = (string) $job['temp_dir'];
		}

		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' === $job_id ) {
			return $candidates;
		}

		$tmp_root     = $this->get_temp_root();
		$candidates[] = $tmp_root . '/' . $job_id;

		$base_name = ! empty( $job['backup_name'] ) ? (string) $job['backup_name'] : $job_id;
		$suffix    = (string) \preg_replace( '/[^a-z0-9]/i', '', \substr( $job_id, -6 ) );
		if ( '' !== $suffix ) {
			$candidates[] = $tmp_root . '/' . $base_name . '_' . $suffix;
		}

		return $candidates;
	}

	/**
	 * Normalise a temp directory path for set lookups.
	 *
	 * @since 1.33.0
	 *
	 * @param string $dir Directory path.
	 * @return string Lookup key.
	 */
	private function temp_dir_key( string $dir ): string {
		$real = \realpath( $dir );

		return \rtrim( false !== $real ? $real : $dir, '/' );
	}

	/**
	 * Measure a temp directory: newest mtime anywhere inside it, and total size.
	 *
	 * The directory's own mtime is not enough — writes into a subdirectory do not bubble up
	 * to it, so a job actively writing archive parts into a nested path could otherwise look
	 * untouched.
	 *
	 * @since 1.33.0
	 *
	 * @param string $dir Directory path.
	 * @return array{newest: int, bytes: int} Newest mtime found and total bytes.
	 */
	private function measure_temp_dir( string $dir ): array {
		$stats = [
			'newest' => 0,
			'bytes'  => 0,
		];

		\clearstatcache( true, $dir );
		$own_mtime = @\filemtime( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Best-effort stat; an unreadable entry simply contributes nothing.
		if ( false !== $own_mtime ) {
			$stats['newest'] = (int) $own_mtime;
		}

		$entries = \glob( $dir . '/*' );
		foreach ( false !== $entries ? $entries : [] as $entry ) {
			if ( \is_dir( $entry ) ) {
				$child           = $this->measure_temp_dir( $entry );
				$stats['newest'] = \max( $stats['newest'], $child['newest'] );
				$stats['bytes'] += $child['bytes'];
				continue;
			}

			\clearstatcache( true, $entry );
			$mtime = @\filemtime( $entry ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Best-effort stat; an unreadable entry simply contributes nothing.
			if ( false !== $mtime ) {
				$stats['newest'] = \max( $stats['newest'], (int) $mtime );
			}
			$size = @\filesize( $entry ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Best-effort stat; an unreadable entry simply contributes nothing.
			if ( false !== $size ) {
				$stats['bytes'] += (int) $size;
			}
		}

		return $stats;
	}

	/**
	 * Recursively delete a directory and its contents.
	 *
	 * @since 1.33.0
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
	 * Resolve the plugin's uploads directory.
	 *
	 * @since 1.33.0
	 *
	 * @return string Absolute path, or '' when it cannot be resolved.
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
}
