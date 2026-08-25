<?php
/**
 * Rolling (low-disk) upload coordinator (#1095).
 *
 * BackupEngine's phase model normally builds the whole local archive first, then uploads
 * it, then (optionally) deletes the local copy -- so peak local disk is always the full
 * archive size, regardless of how many destinations are remote. This coordinator listens
 * for the {@see \BackupRidge\Archive\SplittingTrait} `backupridge_archive_part_finished`
 * hook fired as each archive part closes for good (#1095), and for that one part: hashes
 * it, uploads it to every configured remote destination, and deletes it locally -- so peak
 * local disk drops to roughly one archive part instead of the whole backup.
 *
 * Opt-in only (`rolling_upload_enabled` setting, default off) and only ever engaged when
 * every configured destination is remote (no local destination) -- see is_enabled() /
 * applies_to(). A failed upload part-way through means the already-deleted earlier parts
 * cannot be recovered locally: a recoverable "backup failed, retry" outcome becomes an
 * unrecoverable "no usable backup exists" one. That trade is only acceptable because the
 * alternative, on the host this exists for, is that the backup could not be built at all.
 *
 * Every state mutation here (archives list, per-part checksum, remote_archives) is
 * idempotent per part path: handle_part_finished() may be called more than once for the
 * same part (a retried slice, a duplicate hook dispatch) without re-uploading or
 * double-counting, because the part's local file is deleted only after every destination
 * confirms it, and a missing local file is the "already handled" signal on retry.
 *
 * {@see \BackupRidge\Files\FileBackup::register_rolling_identity_verification()} listens
 * on the same backupridge_archive_part_finished hook at a lower priority (5, vs. this
 * class's 10), so it always verifies a part's contents by name before this class ever
 * uploads or deletes it (#1131).
 *
 * @package BackupRidge
 * @since   1.40.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Core\TaskManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\ResumptionManager;

defined( 'ABSPATH' ) || exit;

/**
 * Class RollingUploadCoordinator
 *
 * @since 1.40.0
 */
class RollingUploadCoordinator {

	/**
	 * Task manager.
	 *
	 * @var TaskManager
	 */
	private TaskManager $task_manager;

	/**
	 * Storage manager (uploads each part to every configured destination).
	 *
	 * @var StorageManager
	 */
	private StorageManager $storage_manager;

	/**
	 * Status manager (job logging).
	 *
	 * @var StatusManager
	 */
	private StatusManager $status;

	/**
	 * Lock manager (heartbeat refresh + abort check during a part's upload).
	 *
	 * @var LockManager
	 */
	private LockManager $lock_manager;

	/**
	 * Resumption manager (slice-budget yield during a part's upload).
	 *
	 * @var ResumptionManager
	 */
	private ResumptionManager $resumption;

	/**
	 * Constructor.
	 *
	 * @since 1.40.0
	 *
	 * @param TaskManager       $task_manager    Task manager.
	 * @param StorageManager    $storage_manager Storage manager.
	 * @param StatusManager     $status          Status manager (job logging).
	 * @param LockManager       $lock_manager    Lock manager.
	 * @param ResumptionManager $resumption      Resumption manager.
	 */
	public function __construct(
		TaskManager $task_manager,
		StorageManager $storage_manager,
		StatusManager $status,
		LockManager $lock_manager,
		ResumptionManager $resumption
	) {
		$this->task_manager    = $task_manager;
		$this->storage_manager = $storage_manager;
		$this->status          = $status;
		$this->lock_manager    = $lock_manager;
		$this->resumption      = $resumption;
	}

	/**
	 * Whether rolling upload mode is switched on for this site.
	 *
	 * @since 1.40.0
	 * @return bool True when enabled.
	 */
	public static function is_enabled(): bool {
		$settings = \get_option( 'backupridge_settings', [] );
		return ! empty( $settings['rolling_upload_enabled'] );
	}

	/**
	 * Whether rolling mode can engage for this specific job: the setting is on, at least
	 * one remote destination is configured, and no destination is 'local' (constraint 3 --
	 * LocalProvider::upload_file() no-ops when source and dest resolve to the same file,
	 * and there is nothing to gain from streaming to a destination on the same disk being
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return bool True when rolling mode applies to this job.
	 */
	public static function applies_to( array $job ): bool {
		if ( ! self::is_enabled() ) {
			return false;
		}
		$destinations = $job['remote_destinations'] ?? [];
		if ( ! is_array( $destinations ) || empty( $destinations ) ) {
			return false;
		}
		if ( in_array( 'local', $destinations, true ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Register the per-part listener for one job's file-backup phase.
	 *
	 * Call once per phase_files() invocation (i.e. once per resumption slice) -- the
	 * listener itself is idempotent (see class docblock), so re-registering across
	 * slices is safe.
	 *
	 * @since 1.40.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	public function register_for_job( string $job_id ): void {
		add_action(
			'backupridge_archive_part_finished',
			function ( string $part_path, int $part_number, int $size_bytes, int $entry_count = -1 ) use ( $job_id ): void {
				$this->handle_part_finished( $job_id, $part_path, $part_number, $size_bytes, $entry_count );
			},
			10,
			4
		);
	}

	/**
	 * Compute the clean, final-scheme name a part should upload/checksum/record under, and
	 * rename it there if it is not already (#1095).
	 *
	 * Archive parts are written under a `.building`-suffixed temp name for atomicity
	 * (renamed to their final name only once, by FileBackup, after the *whole* archive is
	 * done -- see BackupEngine's phase_archive for the non-rolling equivalent). Rolling mode
	 * uploads and deletes each part long before that point, so without this, every uploaded
	 * object and every manifest checksum key would carry the `.building` suffix forever.
	 * Mirrors FileBackup's own final-rename formula exactly (same $archive_path, same
	 * `.partN.` numbering) so a rolling backup's remote naming matches what a non-rolling
	 * backup with the same settings would have produced.
	 *
	 * Idempotent: a part already renamed by an earlier, interrupted attempt is detected
	 * (the final name already exists) and used as-is rather than renamed again.
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed> $job         Job data.
	 * @param string               $part_path  Part's current local path (possibly already the final name).
	 * @param int                  $part_number Part number (1-based).
	 * @return string The path to use from here on (final name if resolvable, otherwise $part_path unchanged).
	 */
	private function resolve_final_part_path( array $job, string $part_path, int $part_number ): string {
		$archive_path = (string) ( $job['archive_path'] ?? '' );
		if ( '' === $archive_path ) {
			return $part_path;
		}

		if ( 1 === $part_number ) {
			$final = $archive_path;
		} else {
			$final = dirname( $archive_path ) . '/' . pathinfo( $archive_path, PATHINFO_FILENAME )
				. '.part' . $part_number . '.' . pathinfo( $archive_path, PATHINFO_EXTENSION );
		}

		if ( $part_path === $final || file_exists( $final ) ) {
			return $final;
		}
		if ( file_exists( $part_path ) ) {
			// Same WP_Filesystem::move() pattern already used for this plugin's other
			// same-volume file moves (Plugin::migrate_legacy_storage_directory()), with the
			// same copy-then-delete fallback for a context where WP_Filesystem never
			// bootstraps (e.g. unit tests, or a host where it genuinely cannot init).
			$filesystem = function_exists( 'backupridge_wp_filesystem' ) ? backupridge_wp_filesystem() : null;
			if ( null !== $filesystem && method_exists( $filesystem, 'move' ) && $filesystem->move( $part_path, $final, true ) ) {
				return $final;
			}
			if ( copy( $part_path, $final ) ) {
				if ( function_exists( 'wp_delete_file' ) ) {
					wp_delete_file( $part_path );
				}
				return $final;
			}
		}
		return $part_path;
	}

	/**
	 * Handle one archive part finishing: rename to its final name, hash, count its entries
	 * toward the job's rolling verification total, upload to every destination, release
	 * locally. Called from the backupridge_archive_part_finished listener registered by
	 * register_for_job(), and from resume_pending_uploads() for a part that finished
	 * writing in an earlier slice but was not yet confirmed uploaded.
	 *
	 * @since 1.40.0
	 *
	 * @param string $job_id      Job ID.
	 * @param string $part_path   Archive part's local path (possibly not yet its final name).
	 * @param int    $part_number Part number (1-based).
	 * @param int    $size_bytes  Part size in bytes (0 if unknown; re-measured from disk if so).
	 * @param int    $entry_count Entries in this part's ZIP central directory, or -1 if unverifiable.
	 * @return void
	 * @throws RollingUploadFailedException When any configured destination cannot confirm this part.
	 */
	public function handle_part_finished( string $job_id, string $part_path, int $part_number, int $size_bytes = 0, int $entry_count = -1 ): void {
		$job = $this->task_manager->get_job( $job_id );
		if ( null === $job ) {
			return;
		}

		$part_path = $this->resolve_final_part_path( $job, $part_path, $part_number );

		// Already uploaded and released (idempotency: a duplicate dispatch, or a part this
		// slice already finished before a resumption yielded mid-way through a later one).
		if ( ! file_exists( $part_path ) ) {
			return;
		}

		$this->lock_manager->refresh( $job_id );
		$this->resumption->record_activity();

		if ( $size_bytes <= 0 ) {
			$size_bytes = (int) filesize( $part_path );
		}

		$archives = array_values( array_filter( (array) ( $job['archives'] ?? [] ), 'is_string' ) );
		if ( ! in_array( $part_path, $archives, true ) ) {
			$archives[] = $part_path;
		}

		// Checksum at close time (#1095 constraint 1): the part will be deleted below once
		// every destination confirms it, so this is the only chance to record its hash for
		// the manifest -- BackupEngine::calculate_checksums() re-hashes local files, which
		// will not exist once rolling mode has run.
		$basename  = basename( $part_path );
		$checksums = (array) ( $job['manifest_checksums'] ?? [] );
		$is_new    = ! isset( $checksums[ $basename ] );
		if ( $is_new ) {
			$hash = hash_file( 'sha256', $part_path );
			if ( false !== $hash ) {
				$checksums[ $basename ] = $hash;
			}
		}

		$rolling_total_bytes  = (int) ( $job['rolling_total_bytes'] ?? 0 );
		$rolling_verified     = (int) ( $job['rolling_verified_entries'] ?? 0 );
		$rolling_inconclusive = ! empty( $job['rolling_verification_inconclusive'] );
		$rolling_part_count   = (int) ( $job['rolling_part_count'] ?? 0 );
		if ( $is_new ) {
			$rolling_total_bytes += $size_bytes;
			$rolling_part_count   = max( $rolling_part_count, $part_number );
			// Entry-count verification (#1095, the count-only half of #401/#402 for rolling
			// mode -- see FileBackup::verify_rolling_archive_entry_count()): -1 means this
			// host could not verify this part, which makes the whole job's count
			// inconclusive, same as the non-rolling check's own "skip entirely rather than
			// risk a false failure" rule.
			if ( $entry_count < 0 ) {
				$rolling_inconclusive = true;
			} else {
				$rolling_verified += $entry_count;
			}
		}

		$this->task_manager->update_job(
			$job_id,
			[
				'archives'                          => $archives,
				'manifest_checksums'                => $checksums,
				'rolling_total_bytes'                => $rolling_total_bytes,
				'rolling_verified_entries'           => $rolling_verified,
				'rolling_verification_inconclusive'  => $rolling_inconclusive,
				'rolling_part_count'                 => $rolling_part_count,
				'rolling_upload_active'              => true,
			]
		);
		$job = $this->task_manager->get_job( $job_id ) ?? $job;

		$abort_check      = function () use ( $job_id ): bool {
			return $this->lock_manager->is_abort_requested( $job_id );
		};
		$resumption_check = function () use ( $job_id ): bool {
			if ( $this->resumption->should_resume() ) {
				$this->resumption->schedule_resumption( $job_id ); // Throws ResumptionRequiredException.
				return true; // Unreachable.
			}
			return false;
		};
		$defer_retry      = function ( array $provider_ids, int $round, int $backoff_seconds ) use ( $job_id ): void {
			$this->status->log(
				$job_id,
				'info',
				sprintf(
					/* translators: 1: comma-separated destination ids, 2: retry round, 3: backoff seconds */
					__( 'Rolling upload: retrying %1$s (round %2$d) after %3$d second(s).', 'backupridge' ),
					implode( ', ', $provider_ids ),
					$round,
					$backoff_seconds
				)
			);
			$this->resumption->schedule_resumption( $job_id, (float) $backoff_seconds ); // Throws.
		};

		// Upload just this one part, not the job's whole (growing, partly-already-deleted)
		// archives list: StorageManager::upload_all() clears its own completed-parts
		// bookkeeping at the end of any call it considers "clean" (every archive it was
		// asked about landed) -- correct for its normal one-call-per-job use, but it means a
		// second call with more archives added would not remember part 1 was already done,
		// and would try to re-upload a file rolling mode has since deleted. Scoping the
		// archives list to this one part sidesteps that entirely: each call is its own
		// clean, self-contained "job" as far as upload_all() is concerned.
		$part_job             = $job;
		$part_job['archives'] = [ $part_path ];
		$upload_results       = $this->storage_manager->upload_all( $part_job, $abort_check, $resumption_check, $defer_retry );

		$remote_archives = (array) ( $job['remote_archives'] ?? [] );
		$failures        = [];
		foreach ( $upload_results as $provider_id => $result ) {
			if ( empty( $result['success'] ) ) {
				$failures[ $provider_id ] = '' !== $result['message'] ? $result['message'] : __( 'Unknown error.', 'backupridge' );
				continue;
			}
			$existing = (array) ( $remote_archives[ $provider_id ] ?? [] );
			foreach ( (array) $result['remote_paths'] as $remote_path ) {
				if ( ! in_array( $remote_path, $existing, true ) ) {
					$existing[] = $remote_path;
				}
			}
			$remote_archives[ $provider_id ] = $existing;
		}

		if ( ! empty( $failures ) ) {
			$this->task_manager->update_job( $job_id, [ 'upload_failures' => $failures ] );
			$message = sprintf(
				/* translators: 1: archive part filename, 2: comma-separated "provider: error" pairs */
				__( 'Rolling upload failed for part %1$s -- %2$s. Earlier parts were already uploaded and released locally, so this backup cannot be completed or recovered from local disk.', 'backupridge' ),
				$basename,
				implode(
					'; ',
					array_map(
						static function ( $provider_id, $msg ) {
							return $provider_id . ': ' . $msg;
						},
						array_keys( $failures ),
						$failures
					)
				)
			);
			$this->status->log( $job_id, 'critical', $message );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not HTML.
			throw new RollingUploadFailedException( $message, $part_path, $failures );
		}

		$this->task_manager->update_job( $job_id, [ 'remote_archives' => $remote_archives ] );

		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $part_path );
		}

		$this->status->log(
			$job_id,
			'info',
			sprintf(
				/* translators: 1: archive part filename, 2: number of destinations, 3: part size */
				__( 'Rolling upload: part %1$s uploaded to %2$d destination(s) and released locally (%3$s).', 'backupridge' ),
				$basename,
				count( $remote_archives ),
				size_format( $size_bytes, 2 )
			)
		);
	}

	/**
	 * Finish uploading any part that finished writing in an earlier slice but was not yet
	 * confirmed uploaded to every destination -- a mid-upload resumption yield, or a host
	 * kill during the upload. Call at the start of every phase_files() slice, before
	 * resuming file-scanning, so an interrupted upload is retried before any new part is
	 * even opened (#1095 constraint 4: "uploaded" must be durable before the part is
	 * deleted, and retried before more work piles up behind it).
	 *
	 * @since 1.40.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 * @throws RollingUploadFailedException When a pending part cannot be confirmed uploaded everywhere.
	 */
	public function resume_pending_uploads( string $job_id ): void {
		$job = $this->task_manager->get_job( $job_id );
		if ( null === $job ) {
			return;
		}
		// Archives are appended strictly in part order by handle_part_finished() itself, so
		// each path's 1-based position is its part number.
		$archives = array_values( array_filter( (array) ( $job['archives'] ?? [] ), 'is_string' ) );
		foreach ( $archives as $index => $path ) {
			if ( file_exists( $path ) ) {
				$this->handle_part_finished( $job_id, $path, $index + 1 );
			}
		}
	}
}
