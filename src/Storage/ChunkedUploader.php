<?php
/**
 * Chunked Uploader
 *
 * Uploads files to storage providers in chunks with resumption and retry support.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Contracts\MultipartUploadInterface;
use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\BackupThrottle;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Progress\StatusManager;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Chunked stream handling requires direct fclose on temp handles.

/**
 * Class ChunkedUploader
 *
 * Implements chunked file upload with retry logic and resumption support.
 *
 * @since 1.0.0
 */
class ChunkedUploader {

	/**
	 * Minimum seconds between in-part progress lines written to the job log.
	 *
	 * The status payload is updated on every chunk for the AJAX poller, but the job log
	 * is read after the fact by a human (or pasted into a support thread), so it wants a
	 * heartbeat, not a transcript: a 2.7 GB upload at 5 MB chunks is ~560 chunks.
	 *
	 * @since 1.33.0
	 * @var int
	 */
	private const PART_PROGRESS_LOG_INTERVAL = 15;

	/**
	 * Maximum number of times a single part's multipart completion call is retried before the
	 * upload is aborted for good (#1041).
	 *
	 * Combined with the backoff schedule below this covers a little over 3 hours of retrying --
	 * enough to ride out a transient provider-side condition (rate limiting, a token hiccup)
	 * without looping at full speed forever, and without silently retrying for so long that a
	 * genuinely permanent condition (destination full) goes unreported for a whole day.
	 *
	 * @since 1.40.0
	 * @var int
	 */
	private const MAX_COMPLETION_ATTEMPTS = 10;

	/**
	 * Base delay, in seconds, before the first completion retry. Doubles on each subsequent
	 * attempt (capped by {@see COMPLETION_BACKOFF_CAP_SECONDS}) -- the same shape as
	 * {@see \BackupRidge\Storage\StorageManager}'s cross-slice round backoff and
	 *
	 * @since 1.40.0
	 * @var int
	 */
	private const COMPLETION_BACKOFF_BASE_SECONDS = 60;

	/**
	 * Upper bound on the per-attempt completion backoff delay.
	 *
	 * @since 1.40.0
	 * @var int
	 */
	private const COMPLETION_BACKOFF_CAP_SECONDS = 1800;

	/**
	 * Case-insensitive substrings that identify a completion failure as destination-full
	 * rather than transient (#1130).
	 *
	 * Matched against the provider's raw error detail (HTTP status/body or WP_Error
	 * message from {@see \BackupRidge\Storage\AbstractProvider::get_last_multipart_error()}).
	 * Covers Dropbox (`path/insufficient_space`), Google Drive (`storageQuotaExceeded`),
	 * OneDrive/Graph (`quotaLimitReached`, HTTP 507 "Insufficient Storage"), and the
	 * generic S3-family `QuotaExceeded` error code some S3-compatible services return.
	 * A destination reporting one of these is doomed for every remaining part of this
	 * payload -- the condition doesn't clear between retries -- so it isn't worth
	 * spending the transient-failure backoff budget above rediscovering that (the field
	 * case this fixes spent ~8h48m and re-uploaded 30-40GB overnight before a human
	 * noticed).
	 *
	 * @since 1.40.0
	 * @var array<int, string>
	 */
	private const QUOTA_EXHAUSTED_ERROR_MARKERS = [
		'insufficient_space',
		'insufficient storage',
		'quotaexceeded',
		'quota_exceeded',
		'quotalimitreached',
		'quota exceeded',
		'not enough storage',
	];

	/**
	 * Unix timestamp of the last in-part progress line, or 0.0 if none has been written
	 * in this request yet.
	 *
	 * The throttle is per-request and shared across every upload() call, not per file:
	 * a slice that races through dozens of small archive parts already gets one
	 * completion line each from BackupEngine and does not need an in-part line as well
	 * (#607). A resumption starts a fresh request, so every slice logs at least once —
	 * which is the point: five silent slices is what #607 is about.
	 *
	 * @since 1.33.0
	 * @var float
	 */
	private float $last_part_log_at = 0.0;

	/**
	 * Resumption manager.
	 *
	 * @since 1.0.0
	 * @var ResumptionManager
	 */
	private ResumptionManager $resumption;

	/**
	 * Status manager.
	 *
	 * @since 1.0.0
	 * @var StatusManager
	 */
	private StatusManager $status;

	/**
	 * Optional replacement for the job-level slice hand-off.
	 *
	 * A parallel upload worker (#272) owns one destination inside its own request; it must NOT
	 * call ResumptionManager::schedule_resumption(), which bumps the *job's* resumption count and
	 * fires a job-level self-call — that would start a second BackupEngine on the same job while
	 * the coordinator is still waiting. The worker installs its own handler here so a mid-file
	 * yield re-dispatches only that worker. Null (default) keeps the job-level behaviour.
	 *
	 * @since 1.33.0
	 * @var callable|null
	 */
	private $yield_handler = null;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param ResumptionManager $resumption Resumption manager instance.
	 * @param StatusManager     $status     Status manager instance.
	 */
	public function __construct( ResumptionManager $resumption, StatusManager $status ) {
		$this->resumption = $resumption;
		$this->status     = $status;
	}

	/**
	 * Install a slice hand-off handler used instead of job-level resumption.
	 *
	 * The handler is expected to throw (it must not return into the chunk loop); the checkpoint is
	 * already persisted and the file handle closed when it runs.
	 *
	 * @since 1.33.0
	 *
	 * @param callable|null $handler Callable(string $job_id): void, or null to restore the default.
	 * @return void
	 */
	public function set_yield_handler( ?callable $handler ): void {
		$this->yield_handler = $handler;
	}

	/**
	 * Whether the current slice has reached its deadline, without yielding (#1523).
	 *
	 * The same check this uploader makes before each chunk, exposed so StorageManager can
	 * decide between parts whether a cut-short pass spends an attempt before it yields.
	 *
	 * @since 1.49.0
	 *
	 * @return bool True when the slice should hand off.
	 */
	public function is_slice_deadline_reached(): bool {
		return $this->resumption->should_resume();
	}

	/**
	 * Upload a local file to a remote destination with chunking and resumption.
	 *
	 * 1. Determine file size
	 * 2. Load existing upload offset from checkpoint
	 * 3. Seek to offset
	 * 4. Read chunk_size bytes at a time
	 * 5. Per chunk: check resumption, retry, update progress
	 * 6. Finalize multipart if applicable
	 * 7. Clear upload checkpoint
	 *
	 * @since 1.0.0
	 *
	 * @param string           $job_id      Job identifier.
	 * @param string           $local_file  Local file path.
	 * @param string           $remote_path Remote destination path.
	 * @param AbstractProvider $provider    Storage provider instance.
	 * @param callable|null    $abort_check Optional. Callable(): bool; when true, save state and throw BackupAbortedException.
	 * @param string           $provider_key Optional. Unique destination identifier used to scope the
	 *                                       resumption checkpoint so multiple destinations uploading the
	 *                                       same archive do not share multipart state. Empty = unscoped.
	 * @param string           $state_scope  Optional. Upload-state option scope (#272). A parallel
	 *                                       worker passes its destination id so its read-modify-write
	 *                                       of the checkpoint cannot clobber a concurrent worker's.
	 *                                       Empty = the shared per-job option.
	 * @param int              $phase_bytes_before Optional (#1064). Bytes already committed across every
	 *                                       other part/destination in the upload phase before this file
	 *                                       starts. 0 (default) = report only per-file progress via the
	 *                                       legacy update_phase_progress() path, for callers (migration
	 *                                       push, connection tests, manual restore-from-remote) that have
	 *                                       no phase-wide byte model to report against.
	 * @param int              $phase_bytes_total  Optional. Total bytes the whole upload phase will
	 *                                       transfer across every part and destination. 0 = legacy path.
	 * @param int              $phase_parts_before Optional. Archive parts already committed across every
	 *                                       other destination before this file starts.
	 * @param int              $phase_parts_total  Optional. Total archive parts the whole upload phase
	 *                                       will transfer across every destination.
	 *
	 * @throws \RuntimeException If upload fails after all retries.
	 * @throws BackupAbortedException When abort is requested via $abort_check.
	 * @throws ChunkedUploadCompletionDeferredException When a multipart completion call has
	 *         failed but has not yet exhausted its retry budget (#1041); this is not a hard
	 *         failure -- see the exception's own docblock.
	 */
	public function upload(
		string $job_id,
		string $local_file,
		string $remote_path,
		AbstractProvider $provider,
		?callable $abort_check = null,
		string $provider_key = '',
		string $state_scope = '',
		int $phase_bytes_before = 0,
		int $phase_bytes_total = 0,
		int $phase_parts_before = 0,
		int $phase_parts_total = 0
	): void {
		$state_option = UploadState::option_name( $job_id, $state_scope );
		$settings     = \get_option( 'backupridge_settings', [] );
		$chunk_size   = $this->get_chunk_size( $settings, $provider, $job_id );
		$max_retries  = (int) ( $settings['upload_max_retries'] ?? 3 );
		$retry_delay  = (int) ( $settings['upload_retry_delay'] ?? 5 );
		// Cooperative throttle (#449/#589): a small pause after each uploaded chunk yields
		// IO/CPU to live site traffic. 'unrestricted' (default) pauses 0.
		$backup_intensity = (string) ( $settings['backup_intensity'] ?? 'unrestricted' );

		// Step 1: Determine file size.
		if ( ! \file_exists( $local_file ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "File not found or unreadable: {$local_file}" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_filesize -- Direct file operation required.
		$file_size = filesize( $local_file );

		// Use a single upload_file call when:
		// - the provider does not support multipart, or
		// - the file fits in one chunk (multipart would produce a single part, which is wasteful
		// and which some backends reject — e.g. B2 large files require at least two parts).
		$is_multipart = $provider instanceof MultipartUploadInterface && $provider->supports_chunked_upload();
		if ( ! $is_multipart || ( $chunk_size > 0 && $file_size <= $chunk_size ) ) {
			$this->upload_single( $provider, $local_file, $remote_path, $max_retries, $retry_delay );
			// This path has no per-chunk boundary to report against (#657): the whole file lands
			// in one call, so the whole size is reported once upload_single() returns without
			// throwing -- the same "report what committed, not what was attempted" rule (#490)
			// as the chunked path below, just at file granularity instead of chunk granularity.
			$this->resumption->record_committed_progress( 0, (int) $file_size );
			// A landed part is forward progress, the same tick the chunk loop gives per chunk.
			// Without it a slice that lands only single-shot parts (FTP, SFTP, local, or a part
			// no larger than one chunk) read as "no forward progress" to the stall detector.
			$this->resumption->record_activity();
			// Non-multipart uploads previously reported nothing to the phase-wide progress
			// model at all (#1064) -- the file lands in one call, so report it complete now.
			if ( $phase_bytes_total > 0 ) {
				$this->status->update_upload_progress(
					$phase_bytes_before + (int) $file_size,
					$phase_bytes_total,
					$phase_parts_before + 1,
					$phase_parts_total
				);
			}
			return;
		}

		if ( $chunk_size <= 0 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "Invalid chunk size: {$chunk_size}" );
		}

		// Step 2: Load existing upload offset from checkpoint.
		// The checkpoint key MUST be scoped to the destination ($provider_key): every provider
		// computes the same remote_path for a given archive (base + '/' + filename), so a key of
		// md5($remote_path) alone is shared across destinations. That let one provider read another
		// provider's in-flight upload_id/offset/parts (e.g. OneDrive reading a Dropbox session id as
		// its upload URL → "A valid URL was not provided", or S3/R2 reading each other's UploadId →
		// NoSuchUpload). Scoping by provider_key keeps each destination's multipart state isolated.
		$cp_key       = 'upload_' . md5( '' !== $provider_key ? $provider_key . '|' . $remote_path : $remote_path );
		$upload_state = \get_option( $state_option, [] );
		$offset       = (int) ( $upload_state[ $cp_key ]['offset'] ?? 0 );

		// A prior slice's multipart completion call failed and this part is backing off
		// (#1041): skip the whole attempt -- no fopen, no HTTP calls -- until the backoff
		// expires, so other parts/destinations in this slice are not held up behind it and
		// the provider is not hammered with a completion retry every resumption cycle.
		$completion_retry_at = (int) ( $upload_state[ $cp_key ]['completion_next_retry_at'] ?? 0 );
		if ( $completion_retry_at > \time() ) {
			$deferred_message = sprintf(
				'Completion retry for %s is backing off (attempt %d/%d) until %s.',
				$remote_path,
				(int) ( $upload_state[ $cp_key ]['completion_attempts'] ?? 0 ),
				self::MAX_COMPLETION_ATTEMPTS,
				gmdate( 'c', $completion_retry_at )
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new ChunkedUploadCompletionDeferredException( $deferred_message );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Required for chunked reading.
		$handle = fopen( $local_file, 'rb' );
		if ( false === $handle ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "Failed to open file: {$local_file}" );
		}

		// Step 3: Seek to offset.
		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		// Multipart initialization (Step 2 continued). We already bailed above if not multipart-capable.
		$upload_id = null;
		if ( $provider instanceof MultipartUploadInterface ) {
			$upload_id = $upload_state[ $cp_key ]['upload_id'] ?? null;
			if ( ! $upload_id ) {
				$upload_id                            = $provider->initiate_multipart_upload( $remote_path );
				$upload_state[ $cp_key ]['upload_id'] = $upload_id;
				// Remember which destination and remote path this upload_id belongs to. The cp_key
				// is a one-way hash of provider_key + remote_path, so anything that later needs to
				// abort this upload_id from outside this call (TaskManager::delete_job(), the
				// abandoned-upload reaper, provider-deletion cleanup) cannot recover either value
				// from the key alone (#428).
				$upload_state[ $cp_key ]['remote_path']  = $remote_path;
				$upload_state[ $cp_key ]['provider_key'] = $provider_key;
				OptionPersistence::persist_with_retry( $state_option, $upload_state, false );
			}
		}

		$parts       = $upload_state[ $cp_key ]['parts'] ?? [];
		$part_number = count( $parts ) + 1;

		// Step 4 & 5: Read chunks and upload.
		while ( ! feof( $handle ) ) {
			// Step 5a: Check abort and resumption.
			if ( null !== $abort_check && $abort_check() ) {
				if ( $upload_id && $provider instanceof MultipartUploadInterface ) {
					$provider->abort_multipart_upload( $remote_path, $upload_id );
				}
				$upload_state[ $cp_key ]['offset'] = $offset;
				$upload_state[ $cp_key ]['parts']  = $parts;
				OptionPersistence::persist_with_retry( $state_option, $upload_state, false );
				fclose( $handle );
				throw new BackupAbortedException( 'Backup aborted by user.' );
			}
			if ( $this->resumption->should_resume() ) {
				$upload_state[ $cp_key ]['offset'] = $offset;
				$upload_state[ $cp_key ]['parts']  = $parts;
				OptionPersistence::persist_with_retry( $state_option, $upload_state, false );
				fclose( $handle );
				if ( null !== $this->yield_handler ) {
					( $this->yield_handler )( $job_id );
					return; // The handler throws; this is for clarity.
				}
				$this->resumption->schedule_resumption( $job_id );
				return; // schedule_resumption throws, but this is for clarity.
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Required for chunked reading.
			$chunk = fread( $handle, $chunk_size );
			if ( false === $chunk ) {
				fclose( $handle );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
				throw new \RuntimeException( "fread failed on: {$local_file}" );
			}
			if ( '' === $chunk ) {
				break;
			}

			// Step 5b: Upload with retry.
			$this->upload_chunk_with_retry(
				$provider,
				$remote_path,
				$upload_id,
				$part_number,
				$chunk,
				$parts,
				$max_retries,
				$retry_delay,
				(int) $file_size
			);

			// Feed the committed-throughput guard (#549/#578) the same way the files phase does
			// (#657): a chunk only reaches here after upload_chunk_with_retry() returned, i.e.
			// the provider accepted it and (for multipart) recorded it in $parts, so this is
			// committed work, not merely attempted work (#490).
			$this->resumption->record_committed_progress( 0, strlen( $chunk ) );

			// Step 5d: Advance offset.
			$offset += strlen( $chunk );
			++$part_number;

			// Step 5e: Update progress. Cumulative phase-wide byte model when the caller has
			// one (#1064); otherwise fall back to the legacy per-file offset/size, scoped to
			// just this file, for callers with no phase-wide total (migration push,
			// connection tests, manual restore-from-remote).
			if ( $phase_bytes_total > 0 ) {
				$this->status->update_upload_progress(
					$phase_bytes_before + $offset,
					$phase_bytes_total,
					$phase_parts_before,
					$phase_parts_total
				);
			} else {
				$this->status->update_phase_progress( $offset, $file_size );
			}

			// update_phase_progress() only feeds the AJAX poller, so a downloaded job log
			// showed nothing at all while a large part was in flight — the upload phase ran
			// 19 minutes over 5 slices with only resumption boilerplate to show for it, and
			// a mid-run failure could not be placed (#607). Mirror the finalize phase's
			// `Embedding database: X / Y` heartbeat, throttled so it stays readable.
			$this->maybe_log_part_progress( $job_id, $remote_path, $provider->get_display_name(), $offset, (int) $file_size );

			// Step 5f: Record activity.
			$this->resumption->record_activity();

			BackupThrottle::maybe_pause( $backup_intensity );
		}

		fclose( $handle );

		// Step 6: Finalize multipart.
		if ( $upload_id && $provider instanceof MultipartUploadInterface ) {
			if ( empty( $parts ) ) {
				$provider->abort_multipart_upload( $remote_path, $upload_id );
				// The upload_id is dead at the provider now, so the checkpoint holding it must go
				// too — see the completion-failure branch below for why (#599).
				$this->clear_checkpoint( $state_option, $upload_state, $cp_key );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
				throw new \RuntimeException( "Multipart upload produced zero parts for: {$local_file}" );
			}
			if ( ! $provider->complete_multipart_upload( $remote_path, $upload_id, $parts ) ) {
				// The provider's own error (HTTP status/body, or a WP_Error from the request
				// layer) is what would have actually diagnosed this the last time it happened:
				// the job log carried nothing past "Failed to complete multipart upload for:
				// ...", so an R2 completion failure was undiagnosable from the field (#598).
				$error_detail        = $provider->get_last_multipart_error();
				$completion_attempts = (int) ( $upload_state[ $cp_key ]['completion_attempts'] ?? 0 ) + 1;

				// #1130 cheap variant: a destination-full error is deterministic for the rest
				// of this payload, unlike the transient conditions (rate limiting, a token
				// hiccup) the backoff schedule below exists for. Skip straight to giving up
				// rather than burning the ~3h backoff budget rediscovering the same wall on
				// every retry.
				$quota_exhausted = '' !== $error_detail && $this->is_quota_exhausted_error( $error_detail );

				if ( ! $quota_exhausted && $completion_attempts < self::MAX_COMPLETION_ATTEMPTS ) {
					// Retry the completion call itself on a later slice instead of aborting
					// immediately (#1041): every part is already at the provider, so aborting now
					// would force a full re-upload of all of them just to retry one failed commit.
					// Keep upload_id/parts/offset in the checkpoint so the next resumption slice
					// (gated by the cooldown check near the top of this method) skips straight back
					// to this step. Exponential backoff keeps a stuck destination from being
					// hammered every cron cycle -- the field case this fixes was ~85 completion
					// attempts in 82 minutes, each re-uploading the whole part first.
					$backoff_seconds                                     = min(
						self::COMPLETION_BACKOFF_BASE_SECONDS * ( 2 ** ( $completion_attempts - 1 ) ),
						self::COMPLETION_BACKOFF_CAP_SECONDS
					);
					$upload_state[ $cp_key ]['completion_attempts']      = $completion_attempts;
					$upload_state[ $cp_key ]['completion_next_retry_at'] = \time() + $backoff_seconds;
					$upload_state[ $cp_key ]['offset']                   = $offset;
					$upload_state[ $cp_key ]['parts']                    = $parts;
					OptionPersistence::persist_with_retry( $state_option, $upload_state, false );

					// Only the first failure logs at 'warning' -- later retries within the same
					// backoff schedule log at 'info', so a multi-hour retry run does not repeat the
					// same WARNING every cycle the way the pre-#1041 unbounded retry loop did
					// (~680 duplicate WARNING lines in the field case this fixes).
					$this->status->log(
						$job_id,
						1 === $completion_attempts ? 'warning' : 'info',
						'' !== $error_detail
							? \sprintf(
								/* translators: 1: remote path of the archive part, 2: provider-reported error detail, 3: attempt number, 4: max attempts, 5: seconds until the next retry */
								\__( 'Upload: failed to complete multipart upload for %1$s -- %2$s (attempt %3$d/%4$d, retrying in %5$ds)', 'backupridge' ),
								$remote_path,
								$error_detail,
								$completion_attempts,
								self::MAX_COMPLETION_ATTEMPTS,
								$backoff_seconds
							)
							: \sprintf(
								/* translators: 1: remote path of the archive part, 2: attempt number, 3: max attempts, 4: seconds until the next retry */
								\__( 'Upload: failed to complete multipart upload for %1$s -- no error detail available from provider (attempt %2$d/%3$d, retrying in %4$ds)', 'backupridge' ),
								$remote_path,
								$completion_attempts,
								self::MAX_COMPLETION_ATTEMPTS,
								$backoff_seconds
							)
					);

					$deferred_message = sprintf(
						'Completion of %s deferred (attempt %d/%d)%s',
						$remote_path,
						$completion_attempts,
						self::MAX_COMPLETION_ATTEMPTS,
						'' !== $error_detail ? " -- {$error_detail}" : ''
					);
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
					throw new ChunkedUploadCompletionDeferredException( $deferred_message );
				}

				// Completion failed after all parts were uploaded, and the retry budget above is
				// exhausted; nothing else ever aborts this upload_id (the caller sees a thrown
				// exception, not a "retry" it can hook into here), so it would otherwise dangle as
				// a billed, invisible multipart upload (#428).
				try {
					$provider->abort_multipart_upload( $remote_path, $upload_id );
				} catch ( \Throwable $abort_ex ) {
					// Best-effort: the completion failure below is the primary error to surface.
					unset( $abort_ex );
				}
				// Drop the checkpoint alongside the abort. Leaving it behind wedges the destination
				// for this remote path: the next attempt rehydrates the now-aborted upload_id (so no
				// new multipart upload is initiated) with the offset already at EOF (so the chunk
				// loop adds no parts), and fails at completion again, identically, forever (#599).
				// Cleared even when the abort itself threw — the entry can only cause that loop from
				// here on, and StorageManager's reaper re-aborts what it can from its own bookkeeping.
				$this->clear_checkpoint( $state_option, $upload_state, $cp_key );

				// #1130: a destination-full error is reported after however many attempts it
				// took to recognize it (often just 1), so "giving up after N attempts" would
				// misleadingly read like the full retry budget was spent. Say plainly that
				// retrying was skipped because the destination is full instead.
				$giveup_reason = $quota_exhausted
					? \sprintf(
						/* translators: %d: number of completion attempts made before recognizing a destination-full error */
						\__( 'destination appears full, not retrying further (after %d attempt(s))', 'backupridge' ),
						$completion_attempts
					)
					: \sprintf(
						/* translators: %d: number of completion attempts made */
						\__( 'giving up after %d attempts', 'backupridge' ),
						$completion_attempts
					);

				// Write the detail to the job log, not just the (opt-in, PHP-error-log) debug
				// log a provider may already write to -- this is what a downloaded or pasted
				// job log needs to diagnose a recurrence without another multi-day field wait.
				$this->status->log(
					$job_id,
					'warning',
					'' !== $error_detail
						? \sprintf(
							/* translators: 1: remote path of the archive part, 2: provider-reported error detail, 3: reason retrying stopped */
							\__( 'Upload: failed to complete multipart upload for %1$s -- %2$s (%3$s)', 'backupridge' ),
							$remote_path,
							$error_detail,
							$giveup_reason
						)
						: \sprintf(
							/* translators: 1: remote path of the archive part, 2: reason retrying stopped */
							\__( 'Upload: failed to complete multipart upload for %1$s -- no error detail available from provider (%2$s)', 'backupridge' ),
							$remote_path,
							$giveup_reason
						)
				);

				$exception_message = '' !== $error_detail
					? "Failed to complete multipart upload for: {$remote_path} -- {$error_detail} ({$giveup_reason})"
					: "Failed to complete multipart upload for: {$remote_path} ({$giveup_reason})";
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
				throw new \RuntimeException( $exception_message );
			}
		}

		// Step 7: Clear upload checkpoint.
		$this->clear_checkpoint( $state_option, $upload_state, $cp_key );

		// This file is now fully committed (multipart completed, or the loop exhausted the
		// file with no multipart to complete) -- count it toward parts_done (#1064). The
		// in-loop calls above only ever reported phase_parts_before (this file in flight,
		// not yet landed).
		if ( $phase_bytes_total > 0 ) {
			$this->status->update_upload_progress(
				$phase_bytes_before + (int) $file_size,
				$phase_bytes_total,
				$phase_parts_before + 1,
				$phase_parts_total
			);
		}
	}

	/**
	 * Whether a completion-failure error detail identifies the destination as full (#1130).
	 *
	 * @since 1.40.0
	 *
	 * @param string $error_detail Provider-reported error detail, already known non-empty.
	 * @return bool
	 */
	private function is_quota_exhausted_error( string $error_detail ): bool {
		$haystack = \strtolower( $error_detail );
		foreach ( self::QUOTA_EXHAUSTED_ERROR_MARKERS as $marker ) {
			if ( false !== \strpos( $haystack, $marker ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove one destination's checkpoint entry and persist what remains.
	 *
	 * Deletes the whole per-job option once the last entry is gone so a finished job leaves no
	 * `backupridge_upload_state_*` rows behind.
	 *
	 * @since 1.32.1
	 *
	 * @param string               $state_option Upload-state option name (job-wide or destination-scoped, #272).
	 * @param array<string, mixed> $upload_state Current upload state (by reference; the entry is removed in place).
	 * @param string               $cp_key       Destination-scoped checkpoint key.
	 */
	private function clear_checkpoint( string $state_option, array &$upload_state, string $cp_key ): void {
		unset( $upload_state[ $cp_key ] );
		if ( empty( $upload_state ) ) {
			\delete_option( $state_option );
		} else {
			OptionPersistence::persist_with_retry( $state_option, $upload_state, false );
		}
	}

	/**
	 * Write a byte-level progress line for the part currently in flight, at most once per
	 * {@see PART_PROGRESS_LOG_INTERVAL} seconds per request.
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id         Job identifier.
	 * @param string $remote_path    Remote destination path (its basename names the archive part).
	 * @param string $provider_label Destination display name, or '' when unscoped.
	 * @param int    $offset         Bytes uploaded so far.
	 * @param int    $file_size      Total size of this part in bytes.
	 * @return void
	 */
	private function maybe_log_part_progress( string $job_id, string $remote_path, string $provider_label, int $offset, int $file_size ): void {
		$now = \microtime( true );
		if ( $this->last_part_log_at > 0.0 && ( $now - $this->last_part_log_at ) < self::PART_PROGRESS_LOG_INTERVAL ) {
			return;
		}
		$this->last_part_log_at = $now;

		$label = \basename( $remote_path );
		if ( '' !== $provider_label ) {
			$label .= ' -> ' . $provider_label;
		}

		$this->status->log(
			$job_id,
			// 'debug', not 'info': this line is a near-duplicate of the per-part completion
			// line BackupEngine logs seconds later, so Simple log mode hides it and only
			// Technical mode -- useful when diagnosing a stalled single large part -- sees it (#1086).
			'debug',
			\sprintf(
				/* translators: 1: archive part name and destination, 2: bytes uploaded so far, 3: total size of the part */
				\__( 'Upload: %1$s -- %2$s / %3$s', 'backupridge' ),
				$label,
				\size_format( $offset, 2 ),
				\size_format( $file_size, 2 )
			)
		);
	}

	/**
	 * Upload a single chunk with retry logic.
	 *
	 * @since 1.0.0
	 *
	 * @param AbstractProvider $provider    Storage provider.
	 * @param string           $remote_path Remote path.
	 * @param string|null      $upload_id   Multipart upload ID (null for non-multipart).
	 * @param int              $part_number Part number.
	 * @param string           $chunk       Chunk data.
	 * @param array            $parts       Parts array (passed by reference for multipart).
	 * @param int              $max_retries Maximum retry attempts.
	 * @param int              $retry_delay Delay between retries in seconds.
	 * @param int              $total_size  Total file size in bytes (for Content-Range providers).
	 *
	 * @throws \RuntimeException If all retries fail.
	 */
	private function upload_chunk_with_retry(
		AbstractProvider $provider,
		string $remote_path,
		?string $upload_id,
		int $part_number,
		string $chunk,
		array &$parts,
		int $max_retries,
		int $retry_delay,
		int $total_size = 0
	): void {
		if ( null === $upload_id || ! ( $provider instanceof MultipartUploadInterface ) ) {
			throw new \RuntimeException( 'upload_chunk_with_retry is only for multipart providers with upload_id.' );
		}
		for ( $attempt = 1; $attempt <= $max_retries; ++$attempt ) {
			try {
				$started = \microtime( true );
				$etag    = $provider->upload_part( $remote_path, $upload_id, $part_number, $chunk, $total_size );
				// Feeds the upload-phase health-advisory degradation signal (#804) with a
				// per-part timing that compares like with like, instead of the
				// time-windowed sampling the advisor falls back to when there isn't yet
				// enough part history.
				$this->status->record_upload_part_sample( strlen( $chunk ), \microtime( true ) - $started );
				$parts[] = [ 'PartNumber' => $part_number, 'ETag' => $etag ];
				return; // Success.
			} catch ( \Throwable $e ) {
				// A refused OAuth grant fails every retry the same way (#1524): stop now.
				$reconnect = $provider instanceof \BackupRidge\Contracts\OAuthTokenRefreshingInterface && $provider->needs_reconnect();
				if ( $reconnect || $attempt >= $max_retries ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
					throw new \RuntimeException(
						sprintf(
							'Upload failed after %d attempts: %s',
							$max_retries,
							$e->getMessage()
						)
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions -- Sleep is required for retry delay.
				sleep( $retry_delay );
			}
		}
	}

	/**
	 * Upload a small file in a single operation with retry.
	 *
	 * @since 1.0.0
	 *
	 * @param AbstractProvider $provider    Storage provider.
	 * @param string           $local_file  Local file path.
	 * @param string           $remote_path Remote path.
	 * @param int              $max_retries Maximum retry attempts.
	 * @param int              $retry_delay Delay between retries.
	 *
	 * @throws \RuntimeException If upload fails after all retries.
	 */
	private function upload_single(
		AbstractProvider $provider,
		string $local_file,
		string $remote_path,
		int $max_retries,
		int $retry_delay
	): void {
		for ( $attempt = 1; $attempt <= $max_retries; ++$attempt ) {
			try {
				if ( $provider->upload_file( $local_file, $remote_path ) ) {
					return;
				}
				throw new \RuntimeException( 'upload_file returned false' );
			} catch ( \Throwable $e ) {
				// A refused OAuth grant fails every retry the same way (#1524): stop now.
				$reconnect = $provider instanceof \BackupRidge\Contracts\OAuthTokenRefreshingInterface && $provider->needs_reconnect();
				if ( $reconnect || $attempt >= $max_retries ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
					throw new \RuntimeException(
						sprintf(
							'Upload failed after %d attempts: %s',
							$max_retries,
							$e->getMessage()
						)
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				sleep( $retry_delay );
			}
		}
	}

	/**
	 * Get the chunk size from settings, with filter support and provider hard limits.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $settings Plugin settings.
	 * @param AbstractProvider    $provider Storage provider (for filter context).
	 * @param string              $job_id   Job identifier, for the job-log line when the
	 *                                      size is adjusted; empty logs nothing.
	 * @return int Chunk size in bytes.
	 */
	private function get_chunk_size( array $settings, AbstractProvider $provider, string $job_id = '' ): int {
		$chunk_mb = (int) ( $settings['upload_chunk_size_mb'] ?? 5 );
		$bytes    = $chunk_mb * 1024 * 1024;

		/**
		 * Filters the upload chunk size.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $bytes         Chunk size in bytes.
		 * @param string $provider_type Provider class name.
		 */
		$bytes = (int) \apply_filters( 'backupridge_upload_chunk_size', $bytes, get_class( $provider ) );

		// Provider hard limits (#959), applied after the filter because they are API
		// requirements, not tuning preferences: S3-compatible services reject multipart
		// parts under 5 MiB at CompleteMultipartUpload (EntityTooSmall) — after every
		// byte has already been uploaded — and OneDrive / Google Drive require fragment
		// sizes in multiples of 320 KiB / 256 KiB. Garage (the CI S3 stand-in) enforces
		// none of this, so a bad size here reaches the field unseen by integration tests.
		if ( $provider instanceof MultipartUploadInterface && $bytes > 0 ) {
			$requested = $bytes;

			$multiple = $provider->part_size_multiple_bytes();
			if ( $multiple > 0 ) {
				$bytes = max( $multiple, (int) floor( $bytes / $multiple ) * $multiple );
			}

			$min = $provider->min_part_bytes();
			if ( $min > 0 && $bytes < $min ) {
				$bytes = $min;
			}

			if ( $bytes !== $requested && '' !== $job_id ) {
				$this->status->log(
					$job_id,
					'info',
					\sprintf(
						/* translators: 1: configured chunk size in bytes, 2: adjusted chunk size in bytes, 3: storage provider class name */
						\__( 'Upload: adjusted chunk size from %1$d to %2$d bytes to meet the part-size requirements of %3$s.', 'backupridge' ),
						$requested,
						$bytes,
						get_class( $provider )
					)
				);
			}
		}

		return $bytes;
	}
}
