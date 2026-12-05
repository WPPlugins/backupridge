<?php
/**
 * Storage Manager
 *
 * Orchestrates storage provider operations: upload to multiple destinations,
 * connection testing, retention enforcement, and provider instantiation.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Contracts\OAuthTokenRefreshingInterface;
use BackupRidge\Admin\SettingsManager;
use BackupRidge\Retention\RetentionPolicy;
use BackupRidge\Retention\RetentionPools;
use BackupRidge\Utils\ArchiveOperationEstimator;
use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\ResumptionRequiredException;
use BackupRidge\Utils\Security;
use BackupRidge\Utils\SystemClock;
use BackupRidge\Utils\TimeoutManager;
use BackupRidge\Progress\LogManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Storage\Providers\LocalProvider;
use BackupRidge\Storage\Providers\FtpProvider;
use BackupRidge\Storage\Providers\SftpProvider;
use BackupRidge\Storage\Providers\S3Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Class StorageManager
 *
 * Manages provider registry, upload orchestration, retention enforcement,
 * and connection testing.
 *
 * @since 1.0.0
 */
class StorageManager {

	/**
	 * Chunked uploader instance.
	 *
	 * @since 1.0.0
	 * @var ChunkedUploader
	 */
	private ChunkedUploader $uploader;

	/**
	 * Security utility for credential encryption/decryption.
	 *
	 * @since 1.0.0
	 * @var Security
	 */
	private Security $security;

	/**
	 * Provider type to class map.
	 *
	 * @since 1.0.0
	 * @var array<string, class-string<AbstractProvider>>
	 */
	private const PROVIDER_MAP = [
		'local' => LocalProvider::class,
		'ftp'   => FtpProvider::class,
		'sftp'  => SftpProvider::class,
		's3'    => S3Provider::class,
		'r2'    => S3Provider::class,
	];

	/**
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const PREMIUM_CLOUD_PROVIDER_TYPES = [ 'gdrive', 'dropbox', 'onedrive', 'b2' ];

	/**
	 * OAuth2 cloud provider types (authorization via Connect button, not manual refresh token).
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const OAUTH_PROVIDER_TYPES = [ 'gdrive', 'dropbox', 'onedrive' ];

	/**
	 * Find_orphan_groups() classification: mtime falls at/after when a currently pending/running
	 * job started — may still be uploading. Never offer any action.
	 *
	 * @since 1.30.0
	 */
	public const ORPHAN_CLASS_IN_FLIGHT = 'in_flight';

	/**
	 * Find_orphan_groups() classification: stem does not match this site's naming convention —
	 * likely another site sharing the same bucket/prefix. Never offer bulk delete.
	 *
	 * @since 1.30.0
	 */
	public const ORPHAN_CLASS_FOREIGN = 'foreign';

	/**
	 * Find_orphan_groups() classification: stem matches a 'failed' or 'aborted' job record.
	 *
	 * @since 1.30.0
	 */
	public const ORPHAN_CLASS_FAILED_RUN = 'failed_run';

	/**
	 * Find_orphan_groups() classification: gap in the group's `_NNN` part sequence, or a `.part`
	 * marker id.
	 *
	 * @since 1.30.0
	 */
	public const ORPHAN_CLASS_PARTIAL_UPLOAD = 'partial_upload';

	/**
	 * Find_orphan_groups() classification: matches this site's naming convention, no job record,
	 * no structural defect — the job history entry was likely pruned while the archive survived.
	 *
	 * @since 1.30.0
	 */
	public const ORPHAN_CLASS_PURGED_JOB = 'purged_job';

	/**
	 * Classifications {@see delete_orphan_group()} will act on. Deliberately excludes
	 * {@see self::ORPHAN_CLASS_IN_FLIGHT} (may still be uploading) and
	 * {@see self::ORPHAN_CLASS_FOREIGN} (not confidently this site's own object) — per #459,
	 * those two must never be offered a delete action.
	 *
	 * @since 1.30.0
	 *
	 * @var string[]
	 */
	private const DELETABLE_ORPHAN_CLASSES = [
		self::ORPHAN_CLASS_FAILED_RUN,
		self::ORPHAN_CLASS_PARTIAL_UPLOAD,
		self::ORPHAN_CLASS_PURGED_JOB,
	];

	/**
	 * Classifications {@see resolve_adoptable_orphan_group()} will act on — the disaster-recovery
	 * path from #716: a rebuilt site connects the bucket its predecessor backed up to, and this is
	 * the only classification whose archives are believably a *complete, finished* backup run of
	 * this site that simply has no job record here.
	 *
	 * Every other classification is refused, and each for a reason that would produce a broken
	 * restore rather than merely an untidy list:
	 * - {@see self::ORPHAN_CLASS_IN_FLIGHT} — parts are still being written; adopting mid-upload
	 *   would register a job over an archive set that is not finished.
	 * - {@see self::ORPHAN_CLASS_PARTIAL_UPLOAD} — a gap in the `_NNN` sequence. A split archive
	 *   missing a part cannot be extracted, so the adopted job would look restorable and fail at
	 *   restore time. This signal is only trustworthy because #622's per-part isolation (#600)
	 *   made a half-delivered destination leave the surviving parts in place instead of nothing.
	 * - {@see self::ORPHAN_CLASS_FAILED_RUN} — the local record says this run failed; its archives
	 *   are leftovers, not a backup.
	 * - {@see self::ORPHAN_CLASS_FOREIGN} — not confidently this site's own object; adopting a
	 *   stem we cannot attribute would be a guess, and a wrong guess writes another site's archive
	 *   into this site's retention pool. The cross-domain DR case (old site used a
	 *   `site_url`/`site_name` prefix, so its stems classify foreign on the rebuilt site) is real
	 *   and common, so it still gets an adopt path — deliberately a *separate*, explicitly
	 *   user-confirmed one, {@see describe_foreign_adoptable_orphan_group()} (#717), never folded
	 *   into this list or any bulk action.
	 *
	 * @since 1.34.0
	 *
	 * @var string[]
	 */
	private const ADOPTABLE_ORPHAN_CLASSES = [
		self::ORPHAN_CLASS_PURGED_JOB,
	];

	/**
	 * Share of a destination's used space, in percent, at which reclaimable orphan bytes are
	 * called out in the quota pre-flight message (#1424).
	 *
	 * @since 1.46.0
	 *
	 * @var int
	 */
	private const ORPHAN_ADVISORY_MIN_PERCENT = 10;

	/**
	 * Option name backing {@see dismiss_orphan_group()}: `{provider_id: {key: true}}`.
	 *
	 * @since 1.30.0
	 */
	private const DISMISSED_ORPHANS_OPTION = 'backupridge_dismissed_orphan_groups';

	/**
	 * Lock id guarding {@see mark_provider_status()}'s read-modify-write of the settings
	 * option, so two callers (e.g. parallel destination uploads, #272) cannot lose one
	 * another's status update.
	 *
	 * @since 1.33.0
	 */
	private const PROVIDER_STATUS_LOCK_ID = 'storage-provider-status';

	/**
	 * Lock id prefix guarding {@see test_provider_connection()} per provider_id (#970), so a
	 * second concurrent test for the same provider (e.g. a manual "Test Connection" click racing
	 * the scheduled twice-daily check, or a stray double-click) gets a clean rejection instead of
	 * racing the first attempt against the live provider API with the same credentials.
	 *
	 * @since 1.36.3
	 */
	private const TEST_CONNECTION_LOCK_PREFIX = 'test-connection-';

	/**
	 * Default number of *extra* upload rounds a failed destination gets across resumption
	 * slices, on top of the in-slice `provider_upload_max_retries` attempts (#600).
	 *
	 * Overridable via the `provider_upload_max_rounds` setting. Kept small on purpose: each
	 * round costs a resumption slice, and the point is to survive a transient error, not to
	 * grind against a destination that is genuinely misconfigured.
	 *
	 * @since 1.33.0
	 */
	private const DEFAULT_UPLOAD_MAX_ROUNDS = 2;

	/**
	 * Ceiling on the backoff handed to the resumption scheduler between upload rounds (#600).
	 *
	 * @since 1.33.0
	 */
	private const MAX_ROUND_BACKOFF_SECONDS = 300;

	/**
	 * Number of failed part names quoted in a destination's failure message before it is
	 * truncated. Keeps the message readable in the job log, the history row and the warning
	 * email when a destination loses dozens of parts (#600).
	 *
	 * @since 1.33.0
	 */
	private const FAILURE_MESSAGE_PART_SAMPLE = 3;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param ChunkedUploader $uploader Chunked uploader instance.
	 * @param Security        $security Security utility.
	 */
	public function __construct( ChunkedUploader $uploader, Security $security ) {
		$this->uploader = $uploader;
		$this->security = $security;
	}

	/**
	 * Build a StorageManager with minimal wired-up dependencies, for callers that only need
	 * provider instantiation / retention / listing-and-deletion, not an active upload run.
	 *
	 * Shared by {@see \BackupRidge\Core\Plugin::create_storage_manager_for_check()} (scheduled
	 * connection checks) and uninstall.php's opt-in remote-backup deletion (#826) -- both need
	 * a real ChunkedUploader instance to satisfy the constructor even though neither uses it.
	 *
	 * @since 1.34.4
	 *
	 * @return self|null Instance, or null if the local paths needed to wire up dependencies are unavailable.
	 */
	public static function create_minimal(): ?self {
		try {
			$backupridge_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
			if ( '' === $backupridge_dir && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
				$basedir         = \backupridge_get_uploads_basedir();
				$backupridge_dir = '' !== $basedir ? $basedir . '/backupridge' : '';
			}
			$lock           = new LockManager( $backupridge_dir . '/locks' );
			$log_manager    = new LogManager( $backupridge_dir . '/logs' );
			$status_manager = new StatusManager( $log_manager );
			$clock          = new SystemClock();
			$timeout        = new TimeoutManager( $clock );
			$resumption     = new ResumptionManager( $clock, $timeout, $lock );
			$uploader       = new ChunkedUploader( $resumption, $status_manager );
			$security       = new Security();
			return new self( $uploader, $security );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Upload all archives for a job to all configured remote destinations.
	 *
	 * If one destination fails, the others SHALL still be attempted (STOR-F-005).
	 * Returns a result array per provider.
	 *
	 * A part that fails to upload no longer cancels the rest of its destination: the remaining
	 * parts are still attempted, the ones that landed stay recorded, and the destination's
	 * failure message reports how many of how many parts made it (#600). A destination that
	 * still has failures once its in-slice attempts are spent is handed to `$defer_retry` for
	 * up to `provider_upload_max_rounds` further rounds — one resumption slice apart, which is
	 * both the retry vehicle and the backoff — before it is recorded as terminally failed.
	 * The attempts a round has spent are persisted as they fail (`attempts_<id>`, #1523), so a
	 * slice that yields between attempts does not reset them, and the first attempt of a slice
	 * continues the previous slice's checkpoints rather than retrying. A slice that the deadline
	 * cuts between parts, with real part failures and no part landed for the destination, spends
	 * its attempt too (on the round's last attempt the pass ends there and the round is recorded).
	 * So a destination that fails every part reaches failed_* within about
	 * (max_retries + 1) x (max_rounds + 1) slices, as long as each slice gets as far as one part
	 * failing: however long the pass, but not when something before the first part (such as a
	 * slow quota pre-flight) uses up the whole slice. That case still ends in a stall abort.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job              Job data array.
	 * @param callable|null        $abort_check      Optional. Callable(): bool; when true, chunked upload aborts and throws BackupAbortedException.
	 * @param callable|null        $resumption_check Optional. Callable(): bool; when true, the execution slice deadline has been reached and upload must yield.
	 * @param callable|null        $defer_retry      Optional. Callable(string[] $provider_ids, int $round, int $backoff_seconds): void, expected to yield the
	 *                                               slice by throwing ResumptionRequiredException. When null, a destination that exhausts its in-slice
	 *                                               attempts fails terminally at once (the pre-#600 behaviour) — used by callers with no resumption
	 *                                               machinery behind them, such as the post-job push path.
	 * @param string               $state_scope      Optional. Upload-state option scope (#272). A parallel upload worker passes its own
	 *                                               destination id so its checkpoint read-modify-writes cannot clobber a concurrent
	 *                                               worker's. Empty (default) = the shared per-job option used by sequential uploads.
	 * @return array<string, array{success: bool, message: string, remote_paths: array<int, string>, parts_uploaded?: int, parts_total?: int, deferred?: bool}> Results per provider ID (remote_paths for restore-from-remote).
	 *
	 * @throws ResumptionRequiredException When a provider upload is interrupted by a time-limit resumption (caller must reschedule).
	 * @throws BackupAbortedException When a provider upload is interrupted by an abort request.
	 */
	public function upload_all( array $job, ?callable $abort_check = null, ?callable $resumption_check = null, ?callable $defer_retry = null, string $state_scope = '' ): array {
		$providers    = $this->get_configured_providers();
		$results      = [];
		$state_option = UploadState::option_name( (string) $job['id'], $state_scope );

		$destinations = $job['remote_destinations'] ?? [];

		// Cumulative upload-phase byte/part model (#1064): every destination that will
		// actually attempt an upload re-uploads the full archive set, so the phase total is
		// the archive set's size times how many destinations can actually contribute bytes.
		// Pre-scanned here (rather than reduced during the loop below as each skipped
		// destination is reached) so the total is independent of iteration order --
		// destinations skipped before any upload is attempted (not found / disabled) are
		// simply never counted, wherever they fall in the list.
		$archive_paths       = (array) ( $job['archives'] ?? [] );
		$archive_total_bytes = $this->total_archive_size( $archive_paths );
		$archive_part_count  = count( $archive_paths );

		$attemptable_destination_count = 0;
		// Destination IDs that will actually attempt an upload, in job order (#1082) --
		// same filter as the count above, kept as a list too so the per-destination
		// progress breakdown never lists a disabled/not-found destination the phase
		// totals already exclude.
		$attemptable_destinations = [];
		foreach ( $destinations as $destination_id ) {
			$destination_config = $providers[ $destination_id ] ?? null;
			if ( null === $destination_config && 'local' === $destination_id ) {
				$destination_config = [ 'enabled' => true ];
			}
			if ( null !== $destination_config && ( $destination_config['enabled'] ?? true ) ) {
				++$attemptable_destination_count;
				$attemptable_destinations[] = $destination_id;
			}
		}
		$phase_bytes_total = $archive_total_bytes * $attemptable_destination_count;
		$phase_parts_total = $archive_part_count * $attemptable_destination_count;

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'StorageManager upload_all: job=%s destinations=[%s] archives=[%s]',
					$job['id'],
					\implode( ', ', $destinations ),
					\implode( ', ', \array_map( 'basename', $job['archives'] ?? [] ) )
				)
			);
		}

		// Keys of completed_*/failed_* entries to remove from upload_state at the end of a clean
		// run. We keep them live throughout so resumptions can skip providers that have already
		// finished or exhausted their retries — preventing an unreachable provider from consuming
		// every resumption slice and looping the job forever (fixes upload resumption deadlock).
		$completed_keys_to_clear = [];
		$loop_completed_cleanly  = false;

		// Destinations that failed this round but still have rounds left in their budget (#600):
		// provider_id => round just consumed. Handed to $defer_retry after the loop, which
		// yields the slice so the next resumption retries them.
		$deferred_providers = [];

		try {
			foreach ( $destinations as $provider_id ) {
				// Yield before starting a new provider when the slice budget is already spent.
				// Without this check, a resumed segment that arrives mid-slice immediately starts
				// uploading and cannot make progress before timing out again.
				if ( null !== $resumption_check && $resumption_check() ) {
					throw new ResumptionRequiredException( 'Yielding slice before next provider.' );
				}

				$config = $providers[ $provider_id ] ?? null;

				// Built-in "local" destination: use synthetic config when not in storage_providers (e.g. Dashboard "Local Storage" checkbox).
				if ( null === $config && 'local' === $provider_id ) {
					$config = [
						'type'         => 'local',
						'enabled'      => true,
						'config'       => [ 'backup_dir' => \backupridge_get_default_local_backup_path() ],
						'remote_path'  => '/backups',
					];
				}

				if ( ! $config ) {
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => \__( 'Provider not found.', 'backupridge' ),
						'remote_paths' => [],
					];
					continue;
				}

				if ( ! ( $config['enabled'] ?? true ) ) {
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => \__( 'Provider is disabled.', 'backupridge' ),
						'remote_paths' => [],
					];
					continue;
				}

				// Skip provider if all its archives were already uploaded in a previous segment
				// (completed_* key is kept alive until the end of a clean upload_all run).
				$upload_state  = \get_option( $state_option, [] );
				$completed_key = 'completed_' . $provider_id;
				if ( isset( $upload_state[ $completed_key ] ) ) {
					$already_done = (array) $upload_state[ $completed_key ];
					$all_archives = $job['archives'] ?? [];
					$pending      = array_filter(
						$all_archives,
						static function ( string $p ) use ( $already_done ): bool {
							return ! in_array( $p, $already_done, true );
						}
					);
					if ( empty( $pending ) ) {
						// All archives already uploaded; collect remote_paths and continue.
						$provider_config = $this->instantiate_provider( $config );
						$remote_paths    = [];
						foreach ( $all_archives as $archive_path ) {
							$remote_paths[] = $provider_config->get_remote_path( basename( $archive_path ) );
						}
						$results[ $provider_id ]   = [
							'success'      => true,
							'message'      => \__( 'Upload complete.', 'backupridge' ),
							'remote_paths' => $remote_paths,
						];
						$completed_keys_to_clear[] = $completed_key;
						\do_action( 'backupridge_upload_provider_skipped', $provider_id, $job );
						continue;
					}
				}

				// Skip a provider that already exhausted all its retries earlier in this job.
				// Its terminal failure is recorded so subsequent resumption segments do not
				// retry it from scratch — otherwise a permanently-unreachable provider (bad
				// credentials, deterministic API error) consumes the whole slice every segment
				// and the job loops indefinitely without ever finalizing.
				$failed_key = 'failed_' . $provider_id;
				if ( isset( $upload_state[ $failed_key ] ) ) {
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => (string) $upload_state[ $failed_key ],
						'remote_paths' => [],
					];
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager upload_all: provider %s skipping (already failed this job): %s',
								$provider_id,
								(string) $upload_state[ $failed_key ]
							)
						);
					}
					continue;
				}

				$p_settings     = \get_option( 'backupridge_settings', [] );
				$p_max_retries  = (int) ( $p_settings['provider_upload_max_retries'] ?? 2 );
				$p_retry_delay  = (int) ( $p_settings['provider_upload_retry_delay'] ?? 5 );
				$last_exception = null;
				$succeeded      = false;
				$last_provider  = null;
				// Whether the most recent attempt's only outstanding part failures were multipart
				// completion backoffs (#1041), not real errors -- see the attempt loop below. Read
				// once the loop exits to decide whether this destination should spend its
				// round/retry budget or just wait for the job's normal resumption cadence.
				$last_attempt_deferred_only = false;

				// A provider processed in a later segment may be a fresh start (first time
				// reached) or a resume of a partial multipart upload. Flag which so the log
				// says "Resuming" rather than implying a restart (#273).
				$resuming = $this->provider_started_before( $state_option, $provider_id, $upload_state );
				\do_action( 'backupridge_upload_provider_start', $provider_id, $config['type'] ?? '', $job, $resuming );

				// Instantiate once outside the retry loop. Provider-config errors (unknown type,
				// decryption failure) are not transient — retrying with sleep would waste the
				try {
					$last_provider = $this->instantiate_provider( $config, (string) $provider_id );
				} catch ( \Throwable $e ) {
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager upload_all: provider %s (%s) instantiation failed — %s',
								$provider_id,
								$config['type'] ?? 'unknown',
								$e->getMessage()
							)
						);
					}
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => $e->getMessage(),
						'remote_paths' => [],
					];
					$this->mark_provider_status( $provider_id, 'unavailable' );
					\do_action( 'backupridge_upload_provider_failed', $provider_id, $e, $job );
					continue;
				}

				// because it never sees the partition as over keep-count -- so fail it now
				// rather than spending the retry/backoff budget discovering that 30+ GB and
				// several hours later via insufficient_space completion errors. Runs once per
				// destination start (fresh or resumed), not per attempt, so it costs one API
				// call rather than latency on every retry. get_quota() returns null for
				// providers with no quota concept (S3-family) or on any lookup failure, and a
				// null here is treated the same as "unknown" -- the upload is allowed to proceed
				// rather than being blocked by a quota-check hiccup.
				try {
					$quota = $last_provider->get_quota();
				} catch ( \Throwable $e ) {
					$quota = null;
				}
				if ( null !== $quota ) {
					$pending_now  = \array_values(
						\array_filter(
							(array) ( $job['archives'] ?? [] ),
							static function ( $path ) use ( $upload_state, $completed_key ): bool {
								return ! \in_array( $path, (array) ( $upload_state[ $completed_key ] ?? [] ), true );
							}
						)
					);
					$needed_bytes = $this->total_archive_size( $pending_now );
					$free_bytes   = \max( 0, (int) $quota['total'] - (int) $quota['used'] );
					if ( $needed_bytes > $free_bytes ) {
						$retention_count = (int) ( $p_settings['retention_count'] ?? 3 );
						$orphan_bytes    = $this->reclaimable_orphan_bytes( $last_provider, $provider_id );
						$message         = $this->build_quota_shortfall_message( $provider_id, $config, $quota, $needed_bytes, $retention_count, $archive_total_bytes, $orphan_bytes );
						if ( \function_exists( 'backupridge_debug_log' ) ) {
							\backupridge_debug_log(
								\sprintf( 'StorageManager upload_all: provider %s quota pre-flight failed -- %s', $provider_id, $message )
							);
						}
						$results[ $provider_id ] = [
							'success'      => false,
							'message'      => $message,
							'remote_paths' => [],
						];
						$this->mark_provider_status( $provider_id, 'unavailable' );
						\do_action( 'backupridge_upload_provider_failed', $provider_id, new \RuntimeException( $message ), $job );
						continue;
					}
				}

				// The token endpoint refused this destination's sign-in for good (invalid_grant and
				// the like, #1524). No retry can fix that, so the destination fails for this job at
				// once instead of redeeming the dead token again for every part, attempt and round.
				// The quota pre-flight above already made the one token call that finds out.
				$needs_reconnect = $last_provider instanceof OAuthTokenRefreshingInterface && $last_provider->needs_reconnect();

				// Attempts this round already spent in earlier slices (#1523). The slice check
				// before each retry yields *between* attempts, before the round logic below is
				// reached, so without this a host whose slice fits two failing passes but not
				// three restarted every slice at attempt 0: the round never advanced, failed_*
				// was never written, and the stall detector aborted the whole job, dropping the
				// destinations that had succeeded.
				$per_round     = \max( 0, $p_max_retries ) + 1;
				$attempts_key  = 'attempts_' . $provider_id;
				$error_key     = 'attempt_error_' . $provider_id;
				$first_attempt = \min( \max( 0, (int) ( $upload_state[ $attempts_key ] ?? 0 ) ), $per_round );
				if ( $first_attempt >= $per_round ) {
					// The round's last attempt was spent in an earlier slice that ended before the
					// round could be recorded (cut mid-part, or killed). Go straight to the round
					// logic below with that attempt's error rather than re-running it.
					$last_exception = new \RuntimeException( (string) ( $upload_state[ $error_key ] ?? \__( 'Unknown error.', 'backupridge' ) ) );
				}
				// Whether a part of this destination landed in this request. A slice cut short
				// with real part failures and nothing landed still spends the attempt (#1523).
				$landed_this_slice = false;
				// Set when the slice deadline cuts a pass between parts. The hand-off itself is
				// made after the attempt loop, outside the attempt's try (see there).
				$cut_for_slice = false;

				for ( $attempt = $first_attempt; $attempt < $per_round; $attempt++ ) {
					// The first attempt of a slice continues where the previous slice stopped: it
					// is not a retry, so it must not abort the checkpoints that slice saved (a
					// part spanning slices would restart from byte 0 every slice) or delete a
					// completion-backoff checkpoint whose backoff has expired (#1041).
					if ( $attempt > $first_attempt ) {
						\do_action( 'backupridge_provider_upload_retry', $provider_id, $attempt, $last_exception, $job );
						// Yield before sleeping when the slice is already spent. This prevents
						// the retry delay from consuming the remaining budget and allows the next
						// segment to restart the provider cleanly instead of sleeping past the limit.
						if ( null !== $resumption_check && $resumption_check() ) {
							throw new ResumptionRequiredException( 'Yielding slice before provider retry sleep.' );
						}
						if ( $p_retry_delay > 0 ) {
							\sleep( $p_retry_delay );
						}
						// Abort any in-flight multipart upload left by the previous attempt so no
						// orphaned parts are billed on S3/R2 — but only for the parts still
						// outstanding. Parts that already landed keep their completed_* entry and
						// are not re-uploaded: before #600 this block dropped the whole
						// completed_* set, so one bad part at the end of a 20-part destination
						// threw away 19 good transfers on every retry.
						$retry_state   = \get_option( $state_option, [] );
						$retry_done    = (array) ( $retry_state[ $completed_key ] ?? [] );
						$retry_pending = \array_values(
							\array_filter(
								(array) ( $job['archives'] ?? [] ),
								static function ( $path ) use ( $retry_done ): bool {
									return ! \in_array( $path, $retry_done, true );
								}
							)
						);
						if ( null !== $last_provider ) {
							$this->abort_provider_upload_checkpoints( $job['id'], $provider_id, $last_provider, $job, $retry_pending, $state_option );
						}
					}

					if ( $needs_reconnect ) {
						break;
					}

					try {
						$provider = $last_provider;

						$upload_state  = \get_option( $state_option, [] );
						$completed_set = $upload_state[ $completed_key ] ?? [];

						$remote_paths  = [];
						$archive_total = count( (array) ( $job['archives'] ?? [] ) );
						// basename => error message, for the parts that failed in this attempt.
						// Collected rather than thrown so the remaining parts are still tried (#600).
						$part_failures = [];
						// Count of $part_failures entries that were completion-backoff defers, not
						// real errors (#1041) -- see the ChunkedUploadCompletionDeferredException
						// catch below.
						$deferred_part_failures = 0;
						foreach ( $job['archives'] ?? [] as $archive_path ) {
							$remote         = $provider->get_remote_path( basename( $archive_path ) );
							$remote_paths[] = $remote;

							if ( in_array( $archive_path, $completed_set, true ) ) {
								if ( \function_exists( 'backupridge_debug_log' ) ) {
									\backupridge_debug_log(
										\sprintf(
											'StorageManager upload_all: provider %s skipping already-uploaded %s',
											$provider_id,
											basename( $archive_path )
										)
									);
								}
								continue;
							}

							// Slice deadline between parts (#1523). The uploader only checks it inside
							// its chunk loop, so a pass whose parts fail before that loop (token,
							// connect or initiate failing slowly) ran past the deadline. A slice
							// cut here with real failures and nothing landed spends this attempt;
							// on the round's last attempt the pass ends instead, so the round is
							// recorded in this slice rather than never.
							if ( null !== $resumption_check && $this->uploader->is_slice_deadline_reached() ) {
								if ( ! $landed_this_slice && count( $part_failures ) > $deferred_part_failures ) {
									if ( $attempt + 1 >= $per_round ) {
										break;
									}
									$this->record_spent_attempt(
										$state_option,
										$provider_id,
										$attempt + 1,
										$per_round,
										$this->format_part_failure_message( $part_failures, count( $completed_set ), $archive_total ),
										$job
									);
								}
								$cut_for_slice = true;
								break;
							}

							if ( \function_exists( 'backupridge_debug_log' ) ) {
								\backupridge_debug_log(
									\sprintf(
										'StorageManager upload_all: provider %s attempt %d uploading %s (%s bytes) → %s',
										$provider_id,
										$attempt,
										basename( $archive_path ),
										\file_exists( $archive_path ) ? (string) \filesize( $archive_path ) : 'missing',
										$remote
									)
								);
							}

							// Baseline for the phase-wide byte/part model (#1064): re-derived fresh
							// from the persisted completed-parts checkpoint on every archive rather
							// than accumulated in a running counter, so it is correct whether this is
							// a first attempt, a retry of a failed part, or a fresh resumption
							// segment -- no separate add/subtract bookkeeping to keep in sync with
							// those paths.
							$progress_baseline = $this->committed_upload_progress( $archive_paths, $attemptable_destinations, $upload_state, $providers );

							// Name the part that is *about* to upload, not just the ones that already
							// landed (#1068): before this, current_item stayed blank for the entire
							// upload phase -- set_phase('upload') clears it and nothing else in the
							// upload path ever set it, so a multi-part upload that spent a long time on
							// one large part showed no in-phase position at all. Index is phase-wide
							// (cumulative across every destination), matching the Uploaded row.
							\do_action(
								'backupridge_upload_archive_started',
								$provider_id,
								basename( $archive_path ),
								$progress_baseline['parts'] + 1,
								$phase_parts_total,
								[
									'provider_label' => $provider->get_display_name(),
									'provider_type'  => (string) ( $config['type'] ?? '' ),
									'destinations'   => $progress_baseline['by_provider'],
								]
							);

							$archive_started = \microtime( true );
							$cp_key          = 'upload_' . \md5( $provider_id . '|' . $remote );
							$offset_before   = (int) ( ( \get_option( $state_option, [] )[ $cp_key ]['offset'] ?? 0 ) );
							try {
								$this->uploader->upload(
									$job['id'],
									$archive_path,
									$remote,
									$provider,
									$abort_check,
									$provider_id,
									$state_scope,
									$progress_baseline['bytes'],
									$phase_bytes_total,
									$progress_baseline['parts'],
									$phase_parts_total
								);
							} catch ( ResumptionRequiredException | BackupAbortedException $e ) {
								// Slice hand-off and abort are control flow, not part failures:
								// they must unwind so the caller can reschedule or stop. A hand-off
								// from inside the uploader before this part moved, after real
								// failures and with nothing landed, still spends the attempt
								// (#1523); the next slice then records the round if it was the last.
								if ( $e instanceof ResumptionRequiredException
									&& ! $landed_this_slice
									&& count( $part_failures ) > $deferred_part_failures
									&& (int) ( ( \get_option( $state_option, [] )[ $cp_key ]['offset'] ?? 0 ) ) <= $offset_before
								) {
									$this->record_spent_attempt(
										$state_option,
										$provider_id,
										$attempt + 1,
										$per_round,
										$this->format_part_failure_message( $part_failures, count( $completed_set ), $archive_total ),
										$job
									);
								}
								throw $e;
							} catch ( ChunkedUploadCompletionDeferredException $deferred ) {
								// Multipart completion is backing off, not permanently failed
								// (#1041): still record it as an incomplete part so this destination
								// is not marked done and the next resumption picks it back up (the
								// checkpoint ChunkedUploader left behind resumes at the completion
								// step, not a re-upload), but skip the loud
								// backupridge_upload_archive_failed action and its job-log warning --
								// ChunkedUploader already logged the state change itself, and firing
								// that action here on every backed-off slice is exactly the
								// per-cycle WARNING spam #1041 fixes.
								$part_failures[ \basename( $archive_path ) ] = $deferred->getMessage();
								++$deferred_part_failures;
								if ( \function_exists( 'backupridge_debug_log' ) ) {
									\backupridge_debug_log(
										\sprintf(
											'StorageManager upload_all: provider %s part %s deferred (completion backoff): %s',
											$provider_id,
											\basename( $archive_path ),
											$deferred->getMessage()
										)
									);
								}
								continue;
							} catch ( \Throwable $part_e ) {
								// One part is one part. Record it and move to the next rather than
								// forfeiting the whole destination — the #600 field failure lost
								// 20 of 20 parts to a single failed CompleteMultipartUpload.
								$part_failures[ \basename( $archive_path ) ] = $part_e->getMessage();
								\do_action(
									'backupridge_upload_archive_failed',
									$provider_id,
									\basename( $archive_path ),
									count( $completed_set ) + count( $part_failures ),
									$archive_total,
									[
										'message'        => $part_e->getMessage(),
										'provider_label' => $provider->get_display_name(),
										'provider_type'  => (string) ( $config['type'] ?? '' ),
										'job'            => $job,
									]
								);
								if ( \function_exists( 'backupridge_debug_log' ) ) {
									\backupridge_debug_log(
										\sprintf(
											'StorageManager upload_all: provider %s part %s failed (continuing with remaining parts): %s',
											$provider_id,
											\basename( $archive_path ),
											$part_e->getMessage()
										)
									);
								}
								if ( $provider instanceof OAuthTokenRefreshingInterface && $provider->needs_reconnect() ) {
									// Every remaining part would fail the same way (#1524).
									$needs_reconnect = true;
									break;
								}
								continue;
							}

							$completed_set[]                = $archive_path;
							$upload_state[ $completed_key ] = $completed_set;
							OptionPersistence::persist_with_retry( $state_option, $upload_state, false );
							$landed_this_slice = true;

							// Per-part upload sample for the #689 part-size objective: wall time
							// vs part size, whose fitted intercept is the per-part fixed overhead
							// c_p. Recorded only for real completed uploads (never probes, #610).
							ArchiveOperationEstimator::record_part_upload_duration(
								$this->archive_size( $archive_path ),
								\microtime( true ) - $archive_started
							);

							// Announce the landed part so the job log can name it. The index is
							// count($completed_set), which is cumulative for the job rather than
							// per-slice, so a 5-slice upload reads "part 41/65" and not "part 1/65"
							// five times over (#607).
							\do_action(
								'backupridge_upload_archive_completed',
								$provider_id,
								basename( $archive_path ),
								count( $completed_set ),
								$archive_total,
								[
									'bytes'          => $this->archive_size( $archive_path ),
									'seconds'        => (int) round( \microtime( true ) - $archive_started ),
									'provider_label' => $provider->get_display_name(),
									'provider_type'  => (string) ( $config['type'] ?? '' ),
									'job'            => $job,
									'destinations'   => $this->committed_upload_progress( $archive_paths, $attemptable_destinations, $upload_state, $providers )['by_provider'],
								]
							);

							if ( \function_exists( 'backupridge_debug_log' ) ) {
								\backupridge_debug_log(
									\sprintf(
										'StorageManager upload_all: provider %s uploaded %s OK',
										$provider_id,
										basename( $archive_path )
									)
								);
							}
						}

						if ( $needs_reconnect ) {
							// Terminal, handled after the attempt loop (#1524).
							break;
						}

						if ( $cut_for_slice ) {
							break;
						}

						// Some parts did not make it. The attempt failed, but every part that did
						// land is already in completed_set and persisted, so the next attempt (and
						// the next round, and the post-job push) resumes from what is missing
						// rather than from zero (#600).
						if ( ! empty( $part_failures ) ) {
							$last_attempt_deferred_only = count( $part_failures ) === $deferred_part_failures;
							$last_exception             = new \RuntimeException(
								$this->format_part_failure_message( $part_failures, count( $completed_set ), $archive_total )
							);
							// A pass that only met completion backoffs is not a failure and
							// must not spend the destination's budget (#1041).
							if ( ! $last_attempt_deferred_only ) {
								$this->record_spent_attempt( $state_option, $provider_id, $attempt + 1, $per_round, $last_exception->getMessage(), $job );
							}
							continue;
						}

						// Upload succeeded: record result and mark for deferred checkpoint cleanup
						// BEFORE housekeeping so exceptions there cannot corrupt the provider result
						// or cause the next resumption to re-upload (fixes #230, #233).
						$results[ $provider_id ]   = [
							'success'      => true,
							'message'      => \__( 'Upload complete.', 'backupridge' ),
							'remote_paths' => $remote_paths,
						];
						$completed_keys_to_clear[] = $completed_key;
						$succeeded                 = true;

						// Close the destination out with figures a reader can check the run
						// against. Counts and bytes come from completed_set (job-cumulative), and
						// the elapsed time from the started_* marker laid down on this
						// destination's first slice — both survive resumption, unlike anything
						// scoped to the current request (#607).
						$provider_started = (int) ( $upload_state[ 'started_' . $provider_id ] ?? 0 );
						\do_action(
							'backupridge_upload_provider_completed',
							$provider_id,
							count( $completed_set ),
							$archive_total,
							$this->total_archive_size( $completed_set ),
							[
								'seconds'        => $provider_started > 0 ? max( 0, \time() - $provider_started ) : 0,
								'provider_label' => $provider->get_display_name(),
								'provider_type'  => (string) ( $config['type'] ?? '' ),
								'job'            => $job,
							]
						);

						if ( \function_exists( 'backupridge_debug_log' ) ) {
							\backupridge_debug_log(
								\sprintf(
									'StorageManager upload_all: provider %s all archives done',
									$provider_id
								)
							);
						}
						break;
					} catch ( ResumptionRequiredException | BackupAbortedException $e ) {
						throw $e;
					} catch ( \Throwable $e ) {
						if ( \function_exists( 'backupridge_debug_log' ) ) {
							\backupridge_debug_log(
								\sprintf(
									'StorageManager upload_all: provider %s attempt %d threw %s: %s',
									$provider_id,
									$attempt,
									\get_class( $e ),
									$e->getMessage()
								)
							);
						}
						$last_exception = $e;
						$this->record_spent_attempt( $state_option, $provider_id, $attempt + 1, $per_round, $e->getMessage(), $job );
					}
				}

				if ( $cut_for_slice ) {
					// Hand the slice off here, outside the attempt's try. The caller's check
					// schedules the next slice and throws; when the stall detector fires it throws
					// a plain RuntimeException instead, which inside the try would be caught as a
					// failed attempt, spend budget, record activity and reset the detector, so a
					// job that logged "aborting" would carry on (#1523 review).
					$resumption_check();
					throw new ResumptionRequiredException( 'Yielding slice before next part.' );
				}

				if ( ! $succeeded && $last_attempt_deferred_only && ! $needs_reconnect ) {
					// Every outstanding part this attempt was backing off a multipart completion
					// retry, not genuinely failing (#1041) -- ChunkedUploader is already tracking
					// its own backoff/attempt budget per part (see MAX_COMPLETION_ATTEMPTS), so
					// spending this destination's separate round/retry budget on the same
					// condition would fail the whole destination early for no reason. Yield the
					// slice the same way any other "not done yet" resumption point in this method
					// does -- NOT a plain `continue`: upload_all() returning normally is read by
					// phase_upload() as the whole upload phase being finished (success or terminal
					// failure) for every destination, so silently omitting this one from $results
					// would let the job finalize while this destination is still mid-retry.
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager upload_all: provider %s has only completion-backoff parts outstanding; yielding slice instead of spending round budget',
								$provider_id
							)
						);
					}
					throw new ResumptionRequiredException( 'Yielding slice for multipart completion backoff.' );
				}

				if ( ! $succeeded && $needs_reconnect && $last_provider instanceof OAuthTokenRefreshingInterface ) {
					// Terminal for this job without spending rounds (#1524): failed_* makes later
					// slices skip the destination.
					$failure_message = $last_provider->get_reconnect_message();
					$fail_state      = \get_option( $state_option, [] );
					$still_pending   = \array_values(
						\array_filter(
							(array) ( $job['archives'] ?? [] ),
							static function ( $path ) use ( $fail_state, $completed_key ): bool {
								return ! \in_array( $path, (array) ( $fail_state[ $completed_key ] ?? [] ), true );
							}
						)
					);
					$this->abort_provider_upload_checkpoints( $job['id'], $provider_id, $last_provider, $job, $still_pending, $state_option );
					$fail_state                = \get_option( $state_option, [] );
					$fail_state[ $failed_key ] = $failure_message;
					// A terminal failure needs no round counter (#1523).
					unset( $fail_state[ $attempts_key ], $fail_state[ $error_key ] );
					OptionPersistence::persist_with_retry( $state_option, $fail_state, false );

					$results[ $provider_id ] = [
						'success'        => false,
						'message'        => $failure_message,
						'remote_paths'   => [],
						'parts_uploaded' => count( (array) ( $fail_state[ $completed_key ] ?? [] ) ),
						'parts_total'    => count( (array) ( $job['archives'] ?? [] ) ),
					];
					// No mark_provider_status() here: the token store already marked the destination,
					// and only if its saved token was still the refused one. An unconditional mark
					// would mark a grant the user reconnected meanwhile as unavailable.
					\do_action(
						'backupridge_upload_provider_failed',
						$provider_id,
						new \RuntimeException( $failure_message ),
						$job,
						$this->committed_upload_progress( $archive_paths, $attemptable_destinations, $fail_state, $providers )['by_provider']
					);
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf( 'StorageManager upload_all: provider %s FAILED, needs to be reconnected: %s', $provider_id, $failure_message )
						);
					}
					continue;
				}

				if ( ! $succeeded ) {
					$fail_state      = \get_option( $state_option, [] );
					$parts_done      = count( (array) ( $fail_state[ $completed_key ] ?? [] ) );
					$parts_total     = count( (array) ( $job['archives'] ?? [] ) );
					$failure_message = $last_exception ? $last_exception->getMessage() : \__( 'Unknown error.', 'backupridge' );

					// The final attempt's multipart upload (if any) is never aborted anywhere else:
					// only the top of a *future* retry cleans up the *previous* attempt, and there is
					// no future retry once the provider is marked terminally failed below. Without
					// this, the last attempt's upload_id dangles as a billed, invisible multipart
					// upload on the provider (#428). Scoped to the parts still outstanding so the
					// ones that landed keep their completed_* entry (#600).
					if ( null !== $last_provider ) {
						$still_pending = \array_values(
							\array_filter(
								(array) ( $job['archives'] ?? [] ),
								static function ( $path ) use ( $fail_state, $completed_key ): bool {
									return ! \in_array( $path, (array) ( $fail_state[ $completed_key ] ?? [] ), true );
								}
							)
						);
						$this->abort_provider_upload_checkpoints( $job['id'], $provider_id, $last_provider, $job, $still_pending, $state_option );
						$fail_state = \get_option( $state_option, [] );
					}

					// Bounded retry across resumption slices (#600). A destination that has spent
					// its in-slice attempts is not terminal yet: it gets up to
					// provider_upload_max_rounds further rounds, each one slice later, which is
					// both the retry and the backoff. Only when that budget is gone is failed_*
					// written — the key that makes later segments skip the destination outright.
					$rounds_key = 'rounds_' . $provider_id;
					$round      = (int) ( $fail_state[ $rounds_key ] ?? 0 ) + 1;
					$max_rounds = (int) ( $p_settings['provider_upload_max_rounds'] ?? self::DEFAULT_UPLOAD_MAX_ROUNDS );
					$can_defer  = null !== $defer_retry && $round <= $max_rounds;
					// This round's attempts are spent: the next round (if any) starts with a
					// full set, and a terminal failure needs no counter (#1523).
					unset( $fail_state[ $attempts_key ], $fail_state[ $error_key ] );

					if ( $can_defer ) {
						$fail_state[ $rounds_key ] = $round;
						OptionPersistence::persist_with_retry( $state_option, $fail_state, false );

						$results[ $provider_id ]            = [
							'success'        => false,
							'message'        => $failure_message,
							'remote_paths'   => [],
							'parts_uploaded' => $parts_done,
							'parts_total'    => $parts_total,
							'deferred'       => true,
						];
						$deferred_providers[ $provider_id ] = $round;

						\do_action(
							'backupridge_upload_provider_deferred',
							$provider_id,
							$round,
							$max_rounds,
							$failure_message,
							[
								'parts_uploaded' => $parts_done,
								'parts_total'    => $parts_total,
								'job'            => $job,
							]
						);
						if ( \function_exists( 'backupridge_debug_log' ) ) {
							\backupridge_debug_log(
								\sprintf(
									'StorageManager upload_all: provider %s deferred to round %d/%d (%d/%d parts uploaded): %s',
									$provider_id,
									$round,
									$max_rounds,
									$parts_done,
									$parts_total,
									$failure_message
								)
							);
						}
						continue;
					}

					$results[ $provider_id ] = [
						'success'        => false,
						'message'        => $failure_message,
						'remote_paths'   => [],
						'parts_uploaded' => $parts_done,
						'parts_total'    => $parts_total,
					];
					// Record the terminal failure so later resumption segments skip this provider
					// instead of retrying it from scratch and re-consuming the slice (see skip check
					// above). The failed_* key lives in the per-job upload_state and is cleared with
					// the rest of the state when the job leaves the upload phase.
					$fail_state[ $failed_key ] = $failure_message;
					OptionPersistence::persist_with_retry( $state_option, $fail_state, false );
					$this->mark_provider_status( $provider_id, 'unavailable' );
					\do_action(
						'backupridge_upload_provider_failed',
						$provider_id,
						$last_exception,
						$job,
						$this->committed_upload_progress( $archive_paths, $attemptable_destinations, $fail_state, $providers )['by_provider']
					);
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager upload_all: provider %s FAILED after %d rounds x %d attempts (%d/%d parts uploaded): %s',
								$provider_id,
								$round,
								$p_max_retries + 1,
								$parts_done,
								$parts_total,
								$last_exception ? $last_exception->getMessage() : 'unknown'
							)
						);
					}
					continue;
				}

				$this->mark_provider_status( $provider_id, 'available' );

				// Retention enforcement and job-history cleanup used to run here, per-provider,
				// mid-loop. That had two bugs (#409 item 2): a provider whose archives all
				// finished uploading in an earlier resumption segment hit the "already done"
				// early-exit above and never reached this point at all, and running before the
				// job's final status was set meant the just-finished job wasn't counted by
				// cleanup_old_backups() yet (item 3), leaving retention_count + 1 rows until the
				// next daily cron. Retention is now enforced once, after the whole job reaches
				// its terminal 'complete'/'complete_with_warnings' status — see
				// BackupEngine::execute() (calls enforce_retention_for_job()) and the
				// `backupridge_cleanup` cron fallback (enforce_retention_for_configured_providers()).
			}

			// Hand the deferred destinations back to the caller's resumption machinery (#600).
			// $defer_retry is expected to throw ResumptionRequiredException, which leaves
			// $loop_completed_cleanly false so completed_*/rounds_* survive into the next slice
			// and the retry resumes from the parts that are actually missing. If it returns
			// anyway (a caller that cannot resume after all), fall through and record the
			// destinations as terminally failed rather than reporting a clean run.
			if ( ! empty( $deferred_providers ) && null !== $defer_retry ) {
				$round   = max( $deferred_providers );
				$backoff = (int) min(
					self::MAX_ROUND_BACKOFF_SECONDS,
					max( 1, (int) ( \get_option( 'backupridge_settings', [] )['provider_upload_retry_delay'] ?? 5 ) ) * ( 2 ** $round )
				);
				$defer_retry( array_keys( $deferred_providers ), $round, $backoff );

				$fallback_state = \get_option( $state_option, [] );
				foreach ( array_keys( $deferred_providers ) as $deferred_id ) {
					$fallback_state[ 'failed_' . $deferred_id ] = (string) ( $results[ $deferred_id ]['message'] ?? \__( 'Unknown error.', 'backupridge' ) );
					unset( $results[ $deferred_id ]['deferred'] );
					$this->mark_provider_status( $deferred_id, 'unavailable' );
				}
				OptionPersistence::persist_with_retry( $state_option, $fallback_state, false );
			}

			$loop_completed_cleanly = true;
		} finally {
			// Clean up completed_*/failed_* keys only when the loop exits without an unhandled
			// exception. If ResumptionRequiredException or BackupAbortedException escapes, the
			// keys remain so the next segment can skip providers that already finished or failed
			// (fixes #228 Fix 2 and the upload resumption deadlock).
			if ( $loop_completed_cleanly ) {
				$final_state = \get_option( $state_option, [] );
				foreach ( $completed_keys_to_clear as $key ) {
					unset( $final_state[ $key ] );
				}
				foreach ( array_keys( $final_state ) as $key ) {
					// Drop failed_* (terminal failures), started_* (resume-vs-start markers,
					// #273), rounds_* (cross-resumption retry budget, #600) and attempts_*
					// / attempt_error_* (attempts spent in the current round, #1523) on a clean
					// run so a re-run begins fresh.
					if ( is_string( $key ) && ( str_starts_with( $key, 'failed_' ) || str_starts_with( $key, 'started_' ) || str_starts_with( $key, 'rounds_' ) || str_starts_with( $key, 'attempts_' ) || str_starts_with( $key, 'attempt_error_' ) ) ) {
						unset( $final_state[ $key ] );
					}
				}
				if ( empty( $final_state ) ) {
					\delete_option( $state_option );
				} else {
					OptionPersistence::persist_with_retry( $state_option, $final_state, false );
				}
			}
		}

		return $results;
	}

	/**
	 * Persist how many of the current round's attempts a destination has spent (#1523), and
	 * announce it.
	 *
	 * Written as soon as an attempt fails, so a slice yield before the next attempt cannot
	 * hand the destination a fresh set of attempts. The `backupridge_upload_provider_attempt_spent`
	 * action is how the caller learns the destination moved towards a terminal state even though
	 * no part landed: BackupEngine counts it as activity, so the stall detector does not abort a
	 * job whose only problem is one destination working through a bounded retry budget.
	 *
	 * @since 1.49.0
	 *
	 * @param string               $state_option Upload-state option name.
	 * @param string               $provider_id  Destination ID.
	 * @param int                  $spent        Attempts spent in this round, including the one that just failed.
	 * @param int                  $per_round    Attempts a round allows (provider_upload_max_retries + 1).
	 * @param string               $message      The attempt's failure message, kept for a slice that has to record the round.
	 * @param array<string, mixed> $job          Job data.
	 * @return void
	 */
	private function record_spent_attempt( string $state_option, string $provider_id, int $spent, int $per_round, string $message, array $job ): void {
		$state = \get_option( $state_option, [] );
		$state = \is_array( $state ) ? $state : [];
		if ( (int) ( $state[ 'attempts_' . $provider_id ] ?? 0 ) >= $spent ) {
			return; // Already recorded (a cut slice whose pass then ran to its end).
		}
		$state[ 'attempts_' . $provider_id ]      = $spent;
		$state[ 'attempt_error_' . $provider_id ] = $message;
		OptionPersistence::persist_with_retry( $state_option, $state, false );

		\do_action( 'backupridge_upload_provider_attempt_spent', $provider_id, $spent, $per_round, $job );
	}

	/**
	 * Test a provider connection by performing a full test sequence.
	 *
	 * Follows STOR-F-004:
	 * 1. Call test_connection()
	 * 2. Upload a small test file
	 * 3. List files to verify
	 * 4. Delete the test file
	 *
	 * When $provider_id is given, guarded by a short, non-blocking per-provider lock (#970) so a
	 * second concurrent call for the same provider is rejected cleanly instead of racing this one
	 * against the live provider API with the same credentials. Callers must not treat a locked
	 * result (`$result['locked']`) as a genuine connection failure -- e.g. skip marking the
	 * provider unavailable off it, since nothing about the provider itself was actually tested.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config      Provider configuration.
	 * @param string               $provider_id Provider ID to lock on, or '' to skip locking (e.g. an unsaved provider under test).
	 * @return array{success: bool, message: string, locked?: bool, quota?: array{used: int, total: int}|null} Test result.
	 */
	public function test_provider_connection( array $config, string $provider_id = '' ): array {
		if ( '' === $provider_id ) {
			return $this->run_provider_connection_test( $config );
		}

		$lock_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
		if ( '' === $lock_dir ) {
			return $this->run_provider_connection_test( $config );
		}
		$lock_dir .= '/locks';
		if ( \function_exists( 'wp_mkdir_p' ) ) {
			\wp_mkdir_p( $lock_dir );
		}

		$lock    = new LockManager( $lock_dir );
		$lock_id = self::TEST_CONNECTION_LOCK_PREFIX . $provider_id;
		if ( ! $lock->acquire( $lock_id, 90 ) ) {
			return [
				'success' => false,
				'message' => \__( 'A connection test is already running for this provider. Please wait for it to finish.', 'backupridge' ),
				'locked'  => true,
			];
		}
		try {
			return $this->run_provider_connection_test( $config );
		} finally {
			$lock->release( $lock_id );
		}
	}

	/**
	 * Run the actual provider connection test sequence (moved out of test_provider_connection()
	 * so the per-provider lock in that method wraps the whole thing without duplicating it).
	 *
	 * @since 1.36.3
	 *
	 * @param array<string, mixed> $config Provider configuration.
	 * @return array{success: bool, message: string, quota?: array{used: int, total: int}|null} Test result.
	 */
	private function run_provider_connection_test( array $config ): array {
		try {
			$provider = $this->instantiate_provider( $config );

			// Step 1: Basic connection test.
			if ( ! $provider->test_connection() ) {
				$message = \__( 'Connection failed. Please check your credentials and settings.', 'backupridge' );
				if ( 's3' === ( $config['type'] ?? '' ) || 'r2' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For S3-compatible storage, use a dedicated backup bucket and IAM that allows s3:ListBucket on the bucket and s3:PutObject on arn:aws:s3:::bucket/* so Remote path can be changed without updating IAM. BackupRidge creates the remote folder automatically.',
						'backupridge'
					);
				}
				return [
					'success' => false,
					'message' => $message,
				];
			}

			// Step 2: Upload a test file.
			$test_content  = 'BackupRidge connection test: ' . gmdate( 'Y-m-d H:i:s' );
			$test_filename = 'backupridge-connection-test-' . md5( (string) time() ) . '.txt';
			$temp_file     = sys_get_temp_dir() . '/' . $test_filename;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file for test.
			file_put_contents( $temp_file, $test_content );

			$uploaded = $provider->upload_file( $temp_file, $test_filename );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up temp file.
			@unlink( $temp_file );

			if ( ! $uploaded ) {
				$message      = \__( 'Connection succeeded but file upload test failed.', 'backupridge' );
				$error_detail = $provider->get_last_multipart_error();
				if ( '' !== $error_detail ) {
					$message .= ' ' . \sprintf(
						/* translators: %s: provider-reported error detail */
						\__( 'Provider error: %s', 'backupridge' ),
						$error_detail
					);
				}
				if ( 'gdrive' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For Google Drive, enable the Google Drive API for the same Google Cloud project as your OAuth client (APIs & Services → Library → Google Drive API → Enable), then wait a few minutes and test again.',
						'backupridge'
					);
				}
				if ( 'dropbox' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For Dropbox, open your app in the Dropbox Developer Console → Permissions: enable files.content.write, files.content.read, files.metadata.read, and files.metadata.write, click Submit, then Connect with Dropbox again.',
						'backupridge'
					);
				}
				if ( 'b2' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For Backblaze B2, use the Bucket ID (not the bucket name), an application key with write access to that bucket, and confirm the bucket is not read-only.',
						'backupridge'
					);
				}
				if ( 's3' === ( $config['type'] ?? '' ) || 'r2' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For S3-compatible storage, check bucket name, region, and IAM (s3:PutObject on bucket objects). BackupRidge creates the Remote path folder on test and upload. Leave custom endpoint empty for AWS.',
						'backupridge'
					);
				}
				return [
					'success' => false,
					'message' => $message,
				];
			}

			// Step 3: Verify by listing.
			$files      = $provider->list_files();
			$found_test = false;
			foreach ( $files as $file ) {
				$name = $file['name'] ?? '';
				$key  = $file['key'] ?? $name;
				if ( $name === $test_filename || $key === $test_filename || str_ends_with( (string) $key, $test_filename ) ) {
					$found_test = true;
					break;
				}
			}

			// Step 4: Delete test file.
			$provider->delete_file( $test_filename );

			if ( ! $found_test ) {
				$list_empty = 0 === count( $files );
				$message    = $list_empty
					? \__( 'Upload succeeded but file listing returned no objects. For S3/MinIO, ensure the bucket policy or IAM user allows s3:ListBucket (list objects) on the bucket or prefix, not only s3:PutObject.', 'backupridge' )
					: \__( 'Upload succeeded but file listing verification failed. The uploaded test file was not found in the listing (path or prefix may differ).', 'backupridge' );
				return [
					'success' => false,
					'message' => $message,
				];
			}

			// Exercise get_quota() on every successful test (#1098): it is implemented on
			// every provider but, until now, had zero callers outside tests. A null return
			// (S3/FTP/SFTP/OAuth providers today) just means "no quota concept" and the UI
			// omits the row; a provider that does return a figure gets it surfaced for the
			// first time.
			return [
				'success' => true,
				'message' => \__( 'Connection test passed successfully.', 'backupridge' ),
				'quota'   => $provider->get_quota(),
			];

		} catch ( \Throwable $e ) {
			return [
				'success' => false,
				'message' => $e->getMessage(),
			];
		}
	}

	/**
	 * Get all configured storage providers from settings.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>> Provider configs indexed by ID.
	 */
	public function get_configured_providers(): array {
		$settings = \get_option( 'backupridge_settings', [] );
		return $settings['storage_providers'] ?? [];
	}

	/**
	 * Display name of a configured destination, for messages. Never the provider ID: falls back
	 * to the configured type, then to a generic label (#1525).
	 *
	 * @since 1.49.0
	 *
	 * @param string $provider_id Provider ID.
	 * @return string
	 */
	public function get_destination_name( string $provider_id ): string {
		$config = $this->get_configured_providers()[ $provider_id ] ?? null;
		if ( \is_array( $config ) ) {
			$name = isset( $config['name'] ) && \is_string( $config['name'] ) ? \trim( $config['name'] ) : '';
			if ( '' !== $name ) {
				return $name;
			}
			$type = isset( $config['type'] ) && \is_string( $config['type'] ) ? \trim( $config['type'] ) : '';
			if ( '' !== $type ) {
				return $type;
			}
		}
		return \__( 'a storage destination', 'backupridge' );
	}

	/**
	 * Provider instance for a configured destination, or null when it is not configured or cannot
	 * be built (unknown type, broken credentials). Lets callers pass the provider to
	 * `backupridge_retention_error` so the notice names it and recovery clears it (#1525).
	 *
	 * @since 1.49.0
	 *
	 * @param string $provider_id Provider ID.
	 * @return AbstractProvider|null
	 */
	public function get_provider_instance( string $provider_id ): ?AbstractProvider {
		$config = $this->get_configured_providers()[ $provider_id ] ?? null;
		if ( ! \is_array( $config ) ) {
			return null;
		}
		try {
			return $this->instantiate_provider( $config );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Create a provider instance from configuration.
	 *
	 * Decrypts sensitive credential fields before instantiation.
	 *
	 * An OAuth provider built for a saved destination gets that destination's token store
	 * (#1524), so it saves rotated refresh tokens and shares its access token between requests.
	 * The destination is `$provider_id`, else the entry's own `id`, else the saved entry equal
	 * to `$config`. A config that is not a saved entry (a connection test of credentials being
	 * entered) gets no store and keeps its tokens in memory.
	 *
	 * @since 1.0.0
	 * @since 1.49.1 Added `$provider_id`; attaches the OAuth token store.
	 *
	 * @param array<string, mixed> $config      Provider configuration.
	 * @param string               $provider_id Optional. ID of the saved destination `$config` belongs to.
	 * @return AbstractProvider Provider instance.
	 *
	 */
	public function instantiate_provider( array $config, string $provider_id = '' ): AbstractProvider {
		$type = $config['type'] ?? '';

		$map   = self::get_provider_map();
		$class = $map[ $type ] ?? null;
		if ( ! $class ) {
			// Pro so the job log and the "completed with warnings" summary are actionable (#997).
			if ( self::is_premium_cloud_provider_type( (string) $type ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
				throw new \RuntimeException( self::get_invalid_provider_type_message( (string) $type ) );
			}
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
			throw new \RuntimeException(
				sprintf( 'Unknown storage provider type: %s', $type )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Decrypt sensitive fields in the nested config.
		$provider_config = $config['config'] ?? [];
		$decrypted       = $this->security->decrypt_provider_config( $provider_config );

		// Merge top-level config with decrypted nested config.
		$remote_path_default = \backupridge_default_storage_remote_path( $type );
		$merged              = array_merge(
			$decrypted,
			[
				'remote_path' => \backupridge_normalize_storage_remote_path(
					(string) ( $config['remote_path'] ?? $remote_path_default ),
					$remote_path_default
				),
				// 'name'/'type' were previously dropped here, so every provider instance built
				// by this factory silently fell back to get_display_name()'s last resort (the
				// PHP class name) in admin-facing messages that ask for the destination's label
				// -- retention job-log lines (#424) and now the upload-phase current_item
				// (#1068). $config carries the user-set name at the top level, not inside the
				// nested provider-config that $decrypted comes from.
				'name'        => (string) ( $config['name'] ?? '' ),
				'type'        => $type,
			]
		);

		// Local provider requires backup_dir; use default path when empty.
		if ( 'local' === $type && ( ! isset( $merged['backup_dir'] ) || '' === (string) $merged['backup_dir'] ) ) {
			$merged['backup_dir'] = \backupridge_get_default_local_backup_path();
		}

		$provider = new $class( $merged );

		if ( $provider instanceof OAuthTokenRefreshingInterface ) {
			$destination_id = $this->resolve_saved_destination_id( $config, $provider_id );
			if ( '' !== $destination_id ) {
				$provider->set_token_store( new DestinationTokenStore( $destination_id, $this->security, $this ) );
			}
		}

		return $provider;
	}

	/**
	 * ID of the saved destination a config belongs to, or '' when it is not a saved entry.
	 *
	 * @since 1.49.1
	 *
	 * @param array<string, mixed> $config      Provider configuration as passed to instantiate_provider().
	 * @param string               $provider_id Caller-supplied ID, trusted when it is configured.
	 * @return string
	 */
	private function resolve_saved_destination_id( array $config, string $provider_id ): string {
		$configured = $this->get_configured_providers();
		if ( '' !== $provider_id ) {
			return isset( $configured[ $provider_id ] ) ? $provider_id : '';
		}
		// The entry's own id counts only when the config is that entry's saved credentials: a
		// connection test of edited or freshly authorized credentials must not be pointed at
		// the saved refresh token instead of the one being tested.
		$own_id = isset( $config['id'] ) && \is_string( $config['id'] ) ? $config['id'] : '';
		if ( '' !== $own_id && isset( $configured[ $own_id ] ) && ( $configured[ $own_id ]['config'] ?? null ) === ( $config['config'] ?? null ) ) {
			return $own_id;
		}
		foreach ( $configured as $id => $entry ) {
			if ( $entry === $config ) {
				return (string) $id;
			}
		}
		return '';
	}

	/**
	 * Enforce retention policy on a remote storage provider.
	 *
	 * Lists existing backups and deletes the oldest exceeding retention_count.
	 *
	 * Only file groups whose stem appears in $trusted_stems count toward the retention
	 * limit and are eligible for deletion. Groups whose stem is not in $trusted_stems are
	 * treated as orphans (failed-job leftovers, manual imports, partial transfers, etc.):
	 * they are skipped — neither counted nor deleted — and surfaced via the
	 * `backupridge_retention_orphan_files` action so admins can review them.
	 *
	 * Passing null for $trusted_stems preserves the pre-1.24 behavior (every group counts).
	 *
	 * $protected_stems (see {@see \BackupRidge\Core\TaskManager::get_protected_baseline_stems()})
	 * are full-backup baselines that a surviving incremental job still depends on; they are
	 * excluded from deletion even when they fall among the oldest groups. This can leave more
	 * than $retention_count groups retained — correct, since pruning the baseline would make
	 * every dependent incremental unrestorable (#328).
	 *
	 * The keep/delete decision is ordered by canonical run timestamp, not by the provider's
	 * reported `modified` (mtime). The job record is the single source of truth for when a run
	 * happened — the provider's clock can be minutes off, or a resumed upload can rewrite an
	 * object's mtime — so two independently-derived orderings (local job history vs. remote
	 * listing) must never disagree about which run is oldest (#411). $run_map supplies that
	 * canonical timestamp per stem (see {@see get_complete_job_run_map()}); provider mtime is
	 * used only as a fallback for a trusted stem the map doesn't cover, which in practice never
	 * happens for a deletion decision since orphans (stems absent from the map) are already
	 * skipped above rather than deleted.
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param AbstractProvider                                                 $provider        Storage provider.
	 * @param int                                                              $retention_count Number of backups to retain. Ignored when $spec
	 *                                                                                          is given; otherwise folded into the GFS spec shape
	 *                                                                                          as `{last: $retention_count}` (#413).
	 * @param array<int, string>|null                                          $trusted_stems   Optional. Stems (without part suffix) that belong
	 *                                                                                          to completed backup jobs. When provided, only
	 *                                                                                          matching groups participate in retention.
	 * @param array<int, string>|null                                          $protected_stems Optional. Baseline stems to never delete.
	 * @param array<string, int>|null                                          $run_map         Optional. Stem => canonical run timestamp (job
	 *                                                                                          `backup_start_time` or `created_at`), from
	 *                                                                                          {@see get_complete_job_run_map()}. When provided,
	 *                                                                                          this is the sole input for keep/delete ordering;
	 *                                                                                          provider `modified` is used only when a group's
	 *                                                                                          stem is absent from the map.
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int}|null $spec Optional. GFS
	 *                                                 spec from {@see SettingsManager::get_effective_retention_spec()}.
	 *                                                 When null, $retention_count drives count mode.
	 * @param array<string, bool>|null                                         $is_full_map     Optional. Stem => is-full-backup, from
	 *                                                                                           {@see get_complete_job_is_full_map()} (#416).
	 *                                                                                           Feeds RetentionPolicy's monthly/yearly
	 *                                                                                           full-over-differential bucket anchoring; a
	 *                                                                                           stem absent from the map defaults to full
	 *                                                                                           (RetentionPolicy's own safe default).
	 * @param array<string, string>|null                                       $job_id_map      Optional. Stem => job ID, from
	 *                                                                                           {@see get_complete_job_id_map()} (#1105). When
	 *                                                                                           provided together with $provider_id, a group whose
	 *                                                                                           deletion succeeds in full has that provider's entry
	 *                                                                                           removed from the job record's `remote_archives` so
	 *                                                                                           the record stops claiming a remote copy that no
	 *                                                                                           longer exists.
	 * @param string|null                                                      $provider_id     Optional. The configured-provider key (e.g. 's3',
	 *                                                                                           'gdrive') this $provider instance was built from,
	 *                                                                                           used only for the $job_id_map bookkeeping above.
	 * @param array<string, mixed>|null                                        $pools           Optional. The record pools from {@see get_retention_pools()}
	 *                                                                                           (#1567): scope => the pool's spec, its stems with
	 *                                                                                           their component sets, and its newest full-site stem.
	 *                                                                                           When given, each pool is evaluated on its own spec,
	 *                                                                                           with its own deletion cap, exactly as the record
	 *                                                                                           pass prunes it, and $spec/$retention_count are
	 *                                                                                           unused. A trusted group in no pool is left alone.
	 *                                                                                           An empty array evaluates nothing (the pools could not
	 *                                                                                           be read). Null keeps one pool of every trusted group.
	 * @phpstan-param array<string, array{spec: array{last:int,daily:int,weekly:int,monthly:int,yearly:int}, stems: array<string, array<int, string>>, newest_full: string|null, with_merged: bool}>|null $pools
	 */
	public function enforce_retention( AbstractProvider $provider, int $retention_count, ?array $trusted_stems = null, ?array $protected_stems = null, ?array $run_map = null, ?array $spec = null, ?array $is_full_map = null, ?array $job_id_map = null, ?string $provider_id = null, ?array $pools = null ): void {
		if ( null === $spec && $retention_count <= 0 ) {
			return;
		}

		$effective_spec = $spec ?? [
			'last'    => $retention_count,
			'daily'   => 0,
			'weekly'  => 0,
			'monthly' => 0,
			'yearly'  => 0,
		];

		try {
			$files = $provider->list_files();

			$groups = $this->group_files_for_retention( $files );

			$partitioned    = $this->partition_groups_by_trusted_stems( $groups, $trusted_stems );
			$trusted_groups = $partitioned['trusted'];
			$orphan_groups  = $partitioned['orphan'];

			if ( ! empty( $orphan_groups ) ) {
				// Surface orphan files so the user can decide what to do. No deletion here.
				\do_action( 'backupridge_retention_orphan_files', $orphan_groups, $provider );
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					$scoped = self::scope_orphan_groups_for_log( $orphan_groups );
					$detail = $scoped['keys'];
					if ( $scoped['ignored_count'] > 0 ) {
						$detail[] = \sprintf( '%d unrelated entries ignored', $scoped['ignored_count'] );
					}
					\backupridge_debug_log(
						\sprintf(
							'Retention: %d orphan archive group(s) skipped (no matching complete job): %s',
							count( $scoped['keys'] ),
							\implode( ', ', $detail )
						)
					);
				}
			}

			$groups_by_key = [];
			foreach ( $trusted_groups as $group ) {
				$key = (string) $group['key'];
				if ( '' !== $key ) {
					$groups_by_key[ $key ] = $group;
				}
			}
			$partitions = $this->build_retention_partitions( $groups_by_key, $run_map, $is_full_map, $effective_spec, $pools, $provider );

			if ( [] === $partitions ) {
				// Silent on purpose in the past -- indistinguishable in the field logs from
				// the pass never having dispatched at all (#1061). A destination legitimately
				// has nothing to evaluate whenever it lists zero files (no complete job has
				// uploaded to it yet, or every archive it does have is scoped-listing-invisible,
				// e.g. #1032) or every listed group turned out to be an orphan -- both already
				// silent branches above this point. Logging that explicitly closes the gap that
				// made "did retention run for this destination tonight?" unanswerable from the
				// field logs alone.
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'Retention (%s): pass executed, nothing to evaluate (%d file(s) listed, %d trusted group(s), %d orphan group(s))',
							$provider->get_display_name(),
							count( $files ),
							count( $trusted_groups ),
							count( $orphan_groups )
						)
					);
				}
				// The listing succeeded and nothing needed deleting: a clean pass (#1453).
				RetentionErrorNotifier::clear_for_provider( $provider );
				return;
			}

			$protected_lookup = null !== $protected_stems
				? array_fill_keys( array_map( 'strval', $protected_stems ), true )
				: [];

			// A user-pinned "keep forever" backup (#421) is protected here directly from the
			// PinManager option, not only via caller-supplied $protected_stems, so remote
			// retention still honors the pin even when the local job record backing
			// $trusted_stems/$protected_stems is already gone.
			$pinned_lookup = [];
			foreach ( \BackupRidge\Core\PinManager::get_pinned_stems() as $pinned_stem ) {
				$protected_lookup[ $pinned_stem ] = true;
				$pinned_lookup[ $pinned_stem ]    = true;
			}

			// Each pool is evaluated, protected and capped on its own (#1567), exactly like the
			// record pass, before anything is deleted from any of them.
			$plans            = [];
			$capped           = [
				'deferred'       => [],
				'planned'        => 0,
				'partition_size' => 0,
				'capped_count'   => 0,
			];
			$newest_full_stem = false;
			foreach ( $partitions as $partition ) {
				$runs      = $partition['runs'];
				$policy    = new RetentionPolicy( $partition['spec'], \wp_timezone() );
				$evaluated = $policy->evaluate( $runs );

				// Subtract protected stems from the evaluator's delete list; never add to it.
				// The event names why each group was kept (#1558): 'pinned', 'newest_full' or
				// 'baseline'. The site-wide newest full stem is looked up only when a
				// non-pinned group is kept; the pool's own newest full is kept as well, as the
				// record pass keeps it.
				$candidate_delete = [];
				foreach ( $evaluated['delete'] as $key ) {
					if ( null !== $partition['newest_full'] && $partition['newest_full'] === $key && ! isset( $pinned_lookup[ $key ] ) ) {
						\do_action( 'backupridge_retention_baseline_protected', $groups_by_key[ $key ], $provider, 'newest_full' );
						continue;
					}
					if ( isset( $protected_lookup[ $key ] ) ) {
						if ( isset( $pinned_lookup[ $key ] ) ) {
							$reason = 'pinned';
						} else {
							if ( false === $newest_full_stem ) {
								$newest_full_stem = $this->get_protected_full_backup_stem();
							}
							$reason = $newest_full_stem === $key ? 'newest_full' : 'baseline';
						}
						\do_action( 'backupridge_retention_baseline_protected', $groups_by_key[ $key ], $provider, $reason );
						continue;
					}
					$candidate_delete[] = $key;
				}

				// Delete oldest-first, matching the pre-GFS behavior.
				$ts_by_key = array_column( $runs, 'ts', 'key' );
				\usort(
					$candidate_delete,
					static fn( string $a, string $b ): int => ( $ts_by_key[ $a ] ?? 0 ) <=> ( $ts_by_key[ $b ] ?? 0 )
				);

				// Deletion cap: a misconfigured policy must degrade to "deleted less than intended",
				// never to a surprise bulk purge. Capping to the oldest half instead of skipping the
				// whole pass lets a legitimate backlog (a newly added destination, an outage that
				// paused retention) drain over a few passes instead of wedging forever once it first
				// crosses 50% -- the fraction over the cap only grows if nothing is ever deleted (#1055).
				// The cap applies per pool, so a backlog in one pool never holds back another.
				// A partition is never empty, so $partition_size is always > 0.
				$partition_size = count( $runs );
				if ( count( $candidate_delete ) > ( $partition_size * 0.5 ) ) {
					$allow_bulk = (bool) \apply_filters( 'backupridge_retention_allow_bulk_delete', false, $candidate_delete, $runs );
					if ( ! $allow_bulk ) {
						$planned          = count( $candidate_delete );
						$capped_delete    = \array_slice( $candidate_delete, 0, (int) floor( $partition_size * 0.5 ) );
						$capped           = [
							'deferred'       => \array_merge( $capped['deferred'], \array_slice( $candidate_delete, count( $capped_delete ) ) ),
							'planned'        => $capped['planned'] + $planned,
							'partition_size' => $capped['partition_size'] + $partition_size,
							'capped_count'   => $capped['capped_count'] + count( $capped_delete ),
						];
						$candidate_delete = $capped_delete;
					}
				}

				$plans[] = [
					'partition' => $partition,
					'evaluated' => $evaluated,
					'delete'    => $candidate_delete,
				];
			}

			if ( 0 < $capped['planned'] ) {
				// Deliberately not also raised as backupridge_retention_error (#1270): a
				// capped-but-converging pass is not a failure needing investigation, it's a
				// backlog draining as designed, and raising both put a "failed, resolve this"
				// and an "expected, no action" notice on the dashboard for one occurrence.
				// AdminPage renders this as an actionable notice (list the deferred runs, offer
				// a one-click "prune them now" override); the job log line comes from
				// RetentionPassRunner's own listener for this event. Fired once per destination
				// with the capped pools added up, so the notice lists every deferred run.
				\do_action(
					'backupridge_retention_capped',
					$provider_id,
					$provider,
					$capped['deferred'],
					$capped['planned'],
					$capped['partition_size'],
					$capped['capped_count']
				);
			}

			$dry_run = (bool) \apply_filters( 'backupridge_retention_dry_run', false );

			if ( \function_exists( 'backupridge_debug_log' ) ) {
				foreach ( $plans as $plan ) {
					$prefix        = null === $plan['partition']['scope']
						? 'retention: '
						: \sprintf(
							'retention (%s, %s): ',
							$provider->get_display_name(),
							RetentionPools::describe( $plan['partition']['scope'], $plan['partition']['with_merged'] )
						);
					$delete_lookup = array_fill_keys( $plan['delete'], true );
					foreach ( $plan['partition']['runs'] as $run ) {
						$key = $run['key'];
						if ( isset( $plan['evaluated']['keep'][ $key ] ) ) {
							\backupridge_debug_log( \sprintf( '%skeep %s (%s)', $prefix, $key, $plan['evaluated']['keep'][ $key ] ) );
						} elseif ( isset( $delete_lookup[ $key ] ) ) {
							\backupridge_debug_log( \sprintf( '%s%sdelete %s', $prefix, $dry_run ? 'dry-run ' : '', $key ) );
						} else {
							\backupridge_debug_log( \sprintf( '%skeep %s (protected)', $prefix, $key ) );
						}
					}
				}
			}

			if ( $dry_run ) {
				return;
			}

			// A group is a split backup's parts sharing one stem. delete_file() can fail
			// per-part (expired token, non-2xx response); if it does, remaining parts of that
			// same group are left in place rather than attempted blind, since a caller could
			// otherwise end up with an unrestorable partial group and no record that anything
			// went wrong (#430). A part already missing on the remote is NOT a failure here --
			// providers report that as success so a group interrupted mid-delete on a prior
			// pass drains the rest of the way instead of wedging at its first now-absent part
			// forever (#1150).
			$pass_errored = false;
			foreach ( $plans as $plan ) {
				$deleted_count = 0;
				foreach ( $plan['delete'] as $key ) {
					foreach ( $groups_by_key[ $key ]['ids'] as $id ) {
						if ( ! is_string( $id ) || '' === $id ) {
							continue;
						}
						if ( $provider->delete_file( $id ) ) {
							continue;
						}
						// Surface the provider's own diagnosis when it captured one (#1150) --
						// without this, a 429 throttle, a 404 the provider still reported as a
						// failure, and a genuine auth error are all indistinguishable in the log.
						$error_detail = $provider->get_last_delete_error();
						$error_suffix = '' !== $error_detail ? \sprintf( ' (%s)', $error_detail ) : '';
						if ( \function_exists( 'backupridge_debug_log' ) ) {
							\backupridge_debug_log(
								\sprintf( 'retention: delete_file failed for %s (group %s)%s, aborting group', $id, $key, $error_suffix )
							);
						}
						\do_action(
							'backupridge_retention_error',
							\sprintf(
								'Retention: failed to delete %s (group %s)%s; remaining parts of this group left in place',
								$id,
								$key,
								$error_suffix
							),
							$provider
						);
						$pass_errored = true;
						continue 2;
					}

					// Group fully deleted from this provider (#1105): if the job record behind
					// this stem is known, drop this provider from its `remote_archives` so the
					// record stops claiming a remote copy that no longer exists. Without this,
					// enforce_retention() deletes provider-side files but the job record never
					// learns about it, so a backup whose last surviving copy was just deleted
					// here still reads as `storage_status: remote_only` with a stale size
					// forever instead of correctly falling to "no files anywhere".
					if ( null !== $job_id_map && null !== $provider_id && isset( $job_id_map[ $key ] ) ) {
						$this->clear_remote_archive_entry( $job_id_map[ $key ], $provider_id );
					}

					++$deleted_count;
				}

				// Job-log-visible pass result (#1146): success today was debug-log-only
				// (backupridge_debug_log(), gated behind BACKUPRIDGE_DEBUG), so a pass that planned
				// deletions and silently died before executing any of them was indistinguishable
				// from a healthy one without cross-run partition arithmetic against the field logs.
				// Fired per pool, and only when something was actually planned in it -- a pool
				// already within its policy has nothing to report. The 4th and 5th arguments name
				// the pool (#1567): its scope (null without pools) and whether scheduled backups
				// joined the pool without a schedule.
				if ( [] !== $plan['delete'] ) {
					\do_action(
						'backupridge_retention_pass_summary',
						$deleted_count,
						count( $plan['delete'] ),
						$provider,
						$plan['partition']['scope'],
						$plan['partition']['with_merged']
					);
				}
			}

			// Clear this destination's stored retention error once a pass on it has run clean,
			// so the admin notice doesn't keep claiming pruning is broken for up to 30 days after
			// it recovered (#1453). A pass with any failed delete is not clean. A dry run returns
			// above without deleting anything, so it never gets here and never clears.
			if ( ! $pass_errored ) {
				RetentionErrorNotifier::clear_for_provider( $provider );
			}
		} catch ( \Throwable $e ) {
			// Retention failure is non-fatal; log but continue.
			\do_action( 'backupridge_retention_error', $e->getMessage(), $provider );
		}
	}

	/**
	 * Remove one provider's entry from a job's `remote_archives` after
	 * {@see enforce_retention()} has fully deleted that provider's copy of the backup
	 * (#1105). Best-effort bookkeeping only: TaskManager unavailable, the job already gone,
	 * or no matching entry are all silently ignored, since the remote deletion itself
	 * already succeeded and must not be undone by a bookkeeping failure.
	 *
	 * @since 1.40.0
	 *
	 * @param string $job_id      Job ID the deleted stem belongs to.
	 * @param string $provider_id Provider key whose copy was just deleted.
	 * @return void
	 */
	private function clear_remote_archive_entry( string $job_id, string $provider_id ): void {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return;
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$job          = $task_manager->get_job( $job_id );
			if ( null === $job ) {
				return;
			}

			$remote_archives = is_array( $job['remote_archives'] ?? null ) ? $job['remote_archives'] : [];
			if ( ! isset( $remote_archives[ $provider_id ] ) ) {
				return;
			}

			unset( $remote_archives[ $provider_id ] );
			$task_manager->update_job( $job_id, [ 'remote_archives' => $remote_archives ] );
		} catch ( \Throwable $e ) {
			// Best-effort bookkeeping; the remote deletion already succeeded regardless.
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( \sprintf( 'clear_remote_archive_entry failed for job %s: %s', $job_id, $e->getMessage() ) );
			}
		}
	}

	/**
	 * Compute the shared retention decision inputs used by every {@see enforce_retention()}
	 * caller: the global retention_count, the effective GFS spec, the trusted stems and
	 * canonical run-timestamp map from complete jobs, and the protected baseline/full-backup
	 * stems.
	 *
	 * @since 1.30.0
	 *
	 * @return array{retention_count: int, trusted_stems: array<int, string>, protected_stems: array<int, string>, run_map: array<string, int>, is_full_map: array<string, bool>, spec: array{last:int,daily:int,weekly:int,monthly:int,yearly:int}, job_id_map: array<string, string>, pools: array<string, array{spec: array{last:int,daily:int,weekly:int,monthly:int,yearly:int}, stems: array<string, array<int, string>>, newest_full: string|null, with_merged: bool}>}
	 */
	private function get_retention_context(): array {
		$settings        = \get_option( 'backupridge_settings', [] );
		$retention_count = (int) ( $settings['retention_count'] ?? 3 );
		$run_map         = $this->get_complete_job_run_map();
		$trusted_stems   = array_keys( $run_map );
		$protected_stems = $this->get_protected_baseline_stems();
		$full_stem       = $this->get_protected_full_backup_stem();
		if ( null !== $full_stem ) {
			$protected_stems[] = $full_stem;
		}

		return [
			'retention_count' => $retention_count,
			'trusted_stems'   => $trusted_stems,
			'protected_stems' => $protected_stems,
			'run_map'         => $run_map,
			'is_full_map'     => $this->get_complete_job_is_full_map(),
			'spec'            => SettingsManager::get_effective_retention_spec(),
			'job_id_map'      => $this->get_complete_job_id_map(),
			'pools'           => $this->get_retention_pools(),
		];
	}

	/**
	 * The record pools the file pass prunes in (#1567, #1568).
	 *
	 * The same pools {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()} prunes the job
	 * records in, from {@see RetentionPools}: the backups without a schedule on the effective
	 * retention spec, and each advanced schedule on its own spec. A pool whose spec keeps
	 * nothing is left out (left alone), and so are the jobs retention never touches (imports,
	 * pre-update and pre-migration snapshots) and the jobs of a schedule nobody answered for or
	 * whose spec lookup failed, which the record pass leaves alone too. The record pass reports
	 * a failed lookup; this pass only notes it in the debug log.
	 *
	 * Fails closed: when the jobs cannot be read, there are no pools, so this pass deletes
	 * nothing. It never falls back to one pool of every trusted group on the global spec, the
	 * pass that deleted the field site's nightlies (#1567).
	 *
	 * @since 1.50.1
	 *
	 * @return array<string, array{spec: array{last:int,daily:int,weekly:int,monthly:int,yearly:int}, stems: array<string, array<int, string>>, newest_full: string|null, with_merged: bool}>
	 *         Scope => pool; empty when the jobs cannot be read.
	 */
	private function get_retention_pools(): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$result       = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'Retention: backup list unavailable (' . \get_class( $e ) . '), remote files left alone this pass' );
			}
			return [];
		}

		$jobs     = \array_values( \array_filter( is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [], 'is_array' ) );
		$resolved = RetentionPools::resolve( $jobs );
		if ( \function_exists( 'backupridge_debug_log' ) ) {
			foreach ( $resolved['errors'] as $schedule_id => $message ) {
				\backupridge_debug_log( \sprintf( 'Retention: files of schedule "%s" left alone this pass: %s', $schedule_id, $message ) );
			}
		}

		$specs  = [ RetentionPools::UNSCHEDULED => $resolved['unscheduled'] ] + $resolved['schedules'];
		$merged = \array_fill_keys( $resolved['merged'], true );
		$pooled = [];
		foreach ( $jobs as $job ) {
			$scope = RetentionPools::scope_of( $job, $merged );
			if ( null === $scope || ! isset( $specs[ $scope ] ) || ! RetentionPools::has_policy( $specs[ $scope ] ) ) {
				continue;
			}
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' === $stem ) {
				continue;
			}
			$pooled[ $scope ][ $stem ] = $job;
		}

		$pools = [];
		foreach ( $pooled as $scope => $pool_jobs ) {
			$scope           = (string) $scope;
			$pools[ $scope ] = [
				'spec'        => $specs[ $scope ],
				'stems'       => \array_map(
					static fn( array $job ): array => RetentionPolicy::component_set( $job['backup_components'] ?? [] ),
					$pool_jobs
				),
				'newest_full' => \BackupRidge\Core\TaskManager::find_newest_full_backup_stem( \array_values( $pool_jobs ) ),
				'with_merged' => RetentionPools::UNSCHEDULED === $scope && [] !== $merged,
			];
		}

		return $pools;
	}

	/**
	 * Split a destination's trusted groups into the partitions {@see enforce_retention()}
	 * evaluates, each with its spec and its runs.
	 *
	 * @param array<string, array<string, mixed>>                         $groups_by_key Trusted groups keyed by stem.
	 * @param array<string, int>|null                                     $run_map       Stem => canonical run timestamp.
	 * @param array<string, bool>|null                                    $is_full_map   Stem => is-full-backup.
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int} $spec          Spec of the single partition without pools.
	 * @param array<string, mixed>|null                                   $pools         Record pools, or null.
	 * @param AbstractProvider                                            $provider      Destination, for the debug log.
	 * @return array<int, array{scope: string|null, with_merged: bool, spec: array{last:int,daily:int,weekly:int,monthly:int,yearly:int}, newest_full: string|null, runs: array<int, array{key: string, ts: int, is_full: bool, components: array<int, string>}>}>
	 *         Non-empty partitions only.
	 * @phpstan-param array<string, array{spec: array{last:int,daily:int,weekly:int,monthly:int,yearly:int}, stems: array<string, array<int, string>>, newest_full: string|null, with_merged: bool}>|null $pools
	 */
	private function build_retention_partitions( array $groups_by_key, ?array $run_map, ?array $is_full_map, array $spec, ?array $pools, AbstractProvider $provider ): array {
		// The run set is keyed by the group's stem (already unique); ts is the canonical run
		// timestamp (job record, not provider mtime, #411).
		$run_of = static function ( string $key, array $components ) use ( $groups_by_key, $run_map, $is_full_map ): array {
			return [
				'key'        => $key,
				'ts'         => self::resolve_group_decision_ts( $groups_by_key[ $key ], $run_map ),
				'is_full'    => $is_full_map[ $key ] ?? true,
				'components' => $components,
			];
		};

		if ( null === $pools ) {
			$runs = [];
			foreach ( \array_keys( $groups_by_key ) as $key ) {
				$runs[] = $run_of( (string) $key, [] );
			}
			return [] === $runs ? [] : [
				[
					'scope'       => null,
					'with_merged' => false,
					'spec'        => $spec,
					'newest_full' => null,
					'runs'        => $runs,
				],
			];
		}

		$partitions = [];
		$pooled     = [];
		foreach ( $pools as $scope => $pool ) {
			$runs = [];
			foreach ( $pool['stems'] as $stem => $components ) {
				$stem = (string) $stem;
				if ( isset( $groups_by_key[ $stem ] ) ) {
					$runs[]          = $run_of( $stem, $components );
					$pooled[ $stem ] = true;
				}
			}
			if ( [] !== $runs ) {
				$partitions[] = [
					'scope'       => (string) $scope,
					'with_merged' => $pool['with_merged'],
					'spec'        => $pool['spec'],
					'newest_full' => $pool['newest_full'],
					'runs'        => $runs,
				];
			}
		}

		$unpooled = \array_diff_key( $groups_by_key, $pooled );
		if ( [] !== $unpooled && \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'Retention (%s): %d backup group(s) outside every retention pool left alone: %s',
					$provider->get_display_name(),
					count( $unpooled ),
					\implode( ', ', \array_map( 'strval', \array_keys( $unpooled ) ) )
				)
			);
		}

		return $partitions;
	}

	/**
	 * Companion to {@see get_complete_job_run_map()}: stem => job ID, for the same complete-job
	 * pool. Lets {@see enforce_retention()} resolve a deleted stem back to the job record it
	 * belongs to so it can clear that provider from `remote_archives` (#1105).
	 *
	 * @since 1.40.0
	 *
	 * @return array<string, string> Job ID keyed by stem. Empty when TaskManager is unavailable.
	 */
	private function get_complete_job_id_map(): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$result       = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return [];
		}

		$jobs = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$map  = [];
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$j_status = $job['status'] ?? '';
			if ( 'complete' !== $j_status && 'complete_with_warnings' !== $j_status ) {
				continue;
			}
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' === $stem || empty( $job['id'] ) || ! is_string( $job['id'] ) ) {
				continue;
			}
			$map[ $stem ] = $job['id'];
		}

		return $map;
	}

	/**
	 * Enforce remote retention for every destination a job actually uploaded to.
	 *
	 * Intended to run exactly once, after the job has reached its terminal
	 * 'complete'/'complete_with_warnings' status (see {@see \BackupRidge\Core\BackupEngine::execute()}),
	 * rather than from inside {@see upload_all()}'s per-provider loop (#409 items 2 and 3):
	 * - Item 2: a provider whose archives all finished uploading in an earlier resumption
	 *   segment hit the "already done" early-exit in upload_all() and never reached the old
	 *   housekeeping call at all. Iterating `$job['remote_destinations']` directly here (not
	 *   upload_state) means every configured destination is enforced regardless of which
	 *   resumption segment finished it.
	 * - Item 3: running before the job's final status was persisted meant
	 *   {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()} didn't count the job that
	 *   had just finished, leaving retention_count + 1 rows in the Backup History table until
	 *   the next daily cron. Calling this only after the terminal status is set resolves that
	 *   naturally.
	 *
	 * Non-fatal: a provider that can't be instantiated is skipped so the remaining
	 * destinations still get enforced; any other failure is reported via
	 * `backupridge_retention_error` instead of propagating into the caller.
	 *
	 * Delegates per destination to {@see enforce_retention_for_destination()}, which is also
	 * the entry point {@see RetentionPassRunner} drives one destination at a time so the pass
	 * survives a process kill between destinations (#1146).
	 *
	 * @since 1.30.0
	 *
	 * @param array<string, mixed> $job Completed job data (uses 'remote_destinations').
	 * @return void
	 */
	public function enforce_retention_for_job( array $job ): void {
		$destinations = $job['remote_destinations'] ?? [];
		if ( ! is_array( $destinations ) || empty( $destinations ) ) {
			return;
		}

		foreach ( $destinations as $provider_id ) {
			if ( ! is_string( $provider_id ) ) {
				continue;
			}
			$this->enforce_retention_for_destination( $provider_id );
		}

		\do_action( 'backupridge_retention_enforced' );
	}

	/**
	 * Enforce remote retention against a single configured destination.
	 *
	 * Self-contained on purpose: the retention decision inputs ({@see get_retention_context()})
	 * are global (derived from complete job history and current settings), not specific to any
	 * one job, so a single destination can be enforced from a fresh request with nothing more
	 * than its provider ID. This is what lets {@see RetentionPassRunner} re-enter a destination
	 * from a WP-Cron watchdog after the process that started the pass was killed (#1146),
	 * without needing to carry the original job array across requests.
	 *
	 * Non-fatal: a provider that can't be instantiated, or any other failure building the
	 * retention context, is reported via `backupridge_retention_error` instead of propagating
	 * into the caller.
	 *
	 * @since 1.40.0
	 *
	 * @param string $provider_id Configured storage provider key (or 'local').
	 * @return void
	 */
	public function enforce_retention_for_destination( string $provider_id ): void {
		try {
			$context   = $this->get_retention_context();
			$providers = $this->get_configured_providers();

			$config = $providers[ $provider_id ] ?? null;

			// Built-in "local" destination: synthesize config when not in storage_providers,
			// matching upload_all()'s handling of the Dashboard "Local Storage" checkbox.
			if ( null === $config && 'local' === $provider_id ) {
				$config = [
					'type'        => 'local',
					'enabled'     => true,
					'config'      => [ 'backup_dir' => \backupridge_get_default_local_backup_path() ],
					'remote_path' => '/backups',
				];
			}

			if ( null === $config || ! ( $config['enabled'] ?? true ) ) {
				return;
			}

			try {
				$provider = $this->instantiate_provider( $config, (string) $provider_id );
			} catch ( \Throwable $e ) {
				$this->report_retention_provider_unavailable( $provider_id, $config, $e );
				return; // Provider unavailable; best-effort.
			}

			$this->enforce_retention(
				$provider,
				$context['retention_count'],
				$context['trusted_stems'],
				$context['protected_stems'],
				$context['run_map'],
				$context['spec'],
				$context['is_full_map'],
				$context['job_id_map'],
				$provider_id,
				$context['pools']
			);
		} catch ( \Throwable $e ) {
			\do_action( 'backupridge_retention_error', $e->getMessage() );
		}
	}

	/**
	 * Destination ids already reported as un-instantiable in the current retention run (#1389).
	 *
	 * @var array<string, true>
	 */
	private array $retention_unavailable_reported = [];

	/**
	 * Surface a destination whose provider could not be built during remote retention.
	 *
	 * so their remote archives grew unbounded with no signal (#1389, epic #1380 finding 4).
	 * Reported once per run per destination via `backupridge_retention_error`.
	 *
	 * @since 1.45.3
	 *
	 * @param string               $provider_id Destination id.
	 * @param array<string, mixed> $config      Destination config.
	 * @param \Throwable           $error       Instantiation failure.
	 * @return void
	 */
	private function report_retention_provider_unavailable( string $provider_id, array $config, \Throwable $error ): void {
		if ( isset( $this->retention_unavailable_reported[ $provider_id ] ) ) {
			return;
		}
		$this->retention_unavailable_reported[ $provider_id ] = true;

		$type   = (string) ( $config['type'] ?? '' );
		$name   = isset( $config['name'] ) && '' !== (string) $config['name'] ? (string) $config['name'] : $provider_id;
		$reason = self::is_provider_type_usable( $type )
			? $error->getMessage()
			: self::get_invalid_provider_type_message( $type );

		\do_action(
			'backupridge_retention_error',
			sprintf(
				/* translators: 1: destination name, 2: reason */
				\__( 'Remote retention skipped for "%1$s": %2$s Old backups on this destination are not being pruned.', 'backupridge' ),
				$name,
				$reason
			)
		);
	}

	/**
	 * Enforce remote retention across every currently configured storage provider, independent
	 * of any single job.
	 *
	 * Fallback safety net for the `backupridge_cleanup` daily cron (#409 item 2: "there is also
	 * no cron fallback — nothing ever calls enforce_retention() outside the upload loop"). Covers
	 * the case where {@see enforce_retention_for_job()} never ran for a given run (the job
	 * crashed before finalize, PHP was killed, etc.).
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function enforce_retention_for_configured_providers(): void {
		$this->retention_unavailable_reported = []; // New run: report each destination once again.
		try {
			$context = $this->get_retention_context();

			foreach ( $this->get_configured_providers() as $provider_id => $config ) {
				if ( ! is_array( $config ) || ! ( $config['enabled'] ?? true ) ) {
					continue;
				}
				try {
					$provider = $this->instantiate_provider( $config, (string) $provider_id );
				} catch ( \Throwable $e ) {
					$this->report_retention_provider_unavailable( (string) $provider_id, $config, $e );
					continue;
				}
				$this->enforce_retention(
					$provider,
					$context['retention_count'],
					$context['trusted_stems'],
					$context['protected_stems'],
					$context['run_map'],
					$context['spec'],
					$context['is_full_map'],
					$context['job_id_map'],
					$provider_id,
					$context['pools']
				);
			}

			\do_action( 'backupridge_retention_enforced' );
		} catch ( \Throwable $e ) {
			\do_action( 'backupridge_retention_error', $e->getMessage() );
		}
	}

	/**
	 * Re-run retention for one destination with the deletion cap overridden for this pass only
	 * (#1060), so a legitimate backlog an admin has reviewed and approved can be pruned
	 * immediately instead of waiting out however many nightly passes it would otherwise take to
	 * converge on its own.
	 *
	 * Forces {@see enforce_retention()}'s `backupridge_retention_allow_bulk_delete` filter to
	 * `true` for the single call this method makes, then removes the override -- every other
	 * retention pass on this or any other destination is unaffected. All other decision inputs
	 * (trusted stems, protected stems, GFS spec, run/job-id maps) come from
	 * {@see get_retention_context()}, identical to the automatic cron sweep, so this can only
	 * delete what the automatic pass would already have deleted had the cap not capped it.
	 *
	 * Silently no-ops if the provider is no longer configured or can't be instantiated -- the
	 * caller (the dashboard notice's "prune now" action) has nothing more specific to do with a
	 * destination that has since been removed.
	 *
	 * @since 1.40.0
	 *
	 * @param string $provider_id Provider key to approve a capped pass for.
	 * @return void
	 */
	public function approve_capped_retention_pass( string $provider_id ): void {
		$config = $this->get_configured_providers()[ $provider_id ] ?? null;
		if ( ! is_array( $config ) || ! ( $config['enabled'] ?? true ) ) {
			return;
		}

		try {
			$provider = $this->instantiate_provider( $config, (string) $provider_id );
		} catch ( \Throwable $e ) {
			return;
		}

		$context    = $this->get_retention_context();
		$allow_bulk = static fn(): bool => true;
		\add_filter( 'backupridge_retention_allow_bulk_delete', $allow_bulk );
		try {
			$this->enforce_retention(
				$provider,
				$context['retention_count'],
				$context['trusted_stems'],
				$context['protected_stems'],
				$context['run_map'],
				$context['spec'],
				$context['is_full_map'],
				$context['job_id_map'],
				$provider_id,
				$context['pools']
			);
		} finally {
			\remove_filter( 'backupridge_retention_allow_bulk_delete', $allow_bulk );
		}
	}

	/**
	 * Delete every file from every currently configured remote storage provider.
	 *
	 * Used only by uninstall.php's opt-in `delete_remote_backups_on_uninstall` setting (#826) --
	 * a deliberate blanket wipe across all destinations, unlike
	 * {@see enforce_retention_for_configured_providers()} which prunes to a retention policy.
	 * Best-effort throughout: an unreachable provider (revoked OAuth token, network error) or a
	 * single file that fails to delete is logged and skipped rather than aborting the whole
	 * uninstall -- see class docblock note on `delete_remote_archives_for_stem()` for the same
	 * posture.
	 *
	 * @since 1.34.4
	 *
	 * @return array<string, int> Count of files deleted, keyed by provider ID.
	 */
	public function delete_all_files_for_configured_providers(): array {
		$deleted_counts = [];

		foreach ( $this->get_configured_providers() as $provider_id => $config ) {
			if ( ! is_array( $config ) || ! ( $config['enabled'] ?? true ) ) {
				continue;
			}
			if ( 'local' === $provider_id ) {
				continue; // Local files are removed directly by uninstall.php.
			}

			try {
				$provider = $this->instantiate_provider( $config, (string) $provider_id );
				$files    = $provider->list_files();
			} catch ( \Throwable $e ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'StorageManager delete_all_files_for_configured_providers: provider %s unreachable: %s',
							$provider_id,
							$e->getMessage()
						)
					);
				}
				continue;
			}

			$deleted_counts[ $provider_id ] = 0;
			foreach ( $files as $file ) {
				if ( ! is_array( $file ) ) {
					continue;
				}
				$id = $this->get_provider_file_identifier( $file );
				if ( '' === $id ) {
					continue;
				}
				try {
					if ( $provider->delete_file( $id ) ) {
						++$deleted_counts[ $provider_id ];
					}
				} catch ( \Throwable $e ) {
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager delete_all_files_for_configured_providers: provider %s failed to delete %s: %s',
								$provider_id,
								$id,
								$e->getMessage()
							)
						);
					}
				}
			}
		}

		return $deleted_counts;
	}

	/**
	 * Delete every remote copy of a backup run (all archive parts) across the providers a job
	 * actually uploaded to, before the caller removes the local job record naming that run.
	 *
	 * Ordering matters (#409 item 4): once a job record is gone, its stem disappears from
	 * {@see get_complete_job_run_map()} forever, and {@see enforce_retention()} treats any
	 * surviving remote archive for that stem as an unprunable orphan — never counted, never
	 * deleted, only ever surfaced via the `backupridge_retention_orphan_files` action. Deleting
	 * the remote copies first (called from
	 * {@see \BackupRidge\Core\Scheduler::delete_job_with_files()} before it deletes the job
	 * record) means the stem never has to outlive its last local trace.
	 *
	 * Honors a user-pinned "keep forever" stem (#421) directly via
	 * {@see \BackupRidge\Core\PinManager}, the same source of truth {@see enforce_retention()}
	 * already consults — a pinned stem's remote copies are never touched here.
	 *
	 * Never throws: a specific provider being unreachable (revoked credentials, network error,
	 * #427 list_files() now throwing instead of returning [], an unregistered provider type)
	 * is reported in the return value instead, so the caller can decide what to do with the
	 * local job record. Deleting that record while a remote copy survives turns the copy into a
	 * permanent orphan (#1422), so the caller should defer the prune for any destination listed.
	 * Disabled or no-longer-configured destinations are intentional skips, not failures.
	 *
	 * @since 1.30.0
	 * @since 1.45.3 Returns the IDs of destinations that could not be fully cleaned (#1422).
	 *
	 * @since 1.49.0 Returns provider ID => the provider's own error instead of a list of IDs (#1525).
	 *
	 * @param string             $stem         Archive stem (backup_name_stem, without part suffix or extension).
	 * @param array<int, string> $destinations Provider IDs the job uploaded to (job['remote_destinations']).
	 * @return array<string, string> Failed provider ID => the first error message that provider raised (raw:
	 *                               sanitise before showing it, see
	 *                               {@see RetentionDeleteFailureMessage::sanitize_reason()}); empty when all
	 *                               succeeded or were skipped.
	 */
	public function delete_remote_archives_for_stem( string $stem, array $destinations ): array {
		if ( '' === $stem || empty( $destinations ) ) {
			return [];
		}
		if ( \BackupRidge\Core\PinManager::is_stem_pinned( $stem ) ) {
			return [];
		}

		$failed    = [];
		$providers = $this->get_configured_providers();

		foreach ( $destinations as $provider_id ) {
			if ( ! is_string( $provider_id ) || 'local' === $provider_id ) {
				continue; // Local archive files are deleted directly by the caller.
			}
			$config = $providers[ $provider_id ] ?? null;
			if ( null === $config || ! ( $config['enabled'] ?? true ) ) {
				continue;
			}

			try {
				$provider = $this->instantiate_provider( $config, (string) $provider_id );
				$files    = $provider->list_files();
			} catch ( \Throwable $e ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'StorageManager delete_remote_archives_for_stem: provider %s unreachable for stem %s: %s',
							$provider_id,
							$stem,
							$e->getMessage()
						)
					);
				}
				$failed[ $provider_id ] = $e->getMessage();
				continue;
			}

			foreach ( $files as $file ) {
				if ( ! is_array( $file ) ) {
					continue;
				}
				$id = $this->get_provider_file_identifier( $file );
				if ( '' === $id || self::derive_retention_run_key( $id ) !== $stem ) {
					continue;
				}
				try {
					$provider->delete_file( $id );
				} catch ( \Throwable $e ) {
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager delete_remote_archives_for_stem: provider %s failed to delete %s: %s',
								$provider_id,
								$id,
								$e->getMessage()
							)
						);
					}
					if ( ! isset( $failed[ $provider_id ] ) ) {
						$failed[ $provider_id ] = $e->getMessage();
					}
				}
			}
		}

		return $failed;
	}

	/**
	 * Resolve the canonical decision timestamp for a retention group.
	 *
	 * The job record (via $run_map) is the single source of truth for when a run happened.
	 * Provider `modified` is only consulted when the group's stem is absent from the map —
	 * a case that never arises for a trusted, non-orphan group in practice (#411).
	 *
	 * @since 1.30.0
	 *
	 * @param array{key: string, modified: int, ids: array<int, string>} $group   Retention group.
	 * @param array<string, int>|null                                    $run_map Stem => canonical timestamp map, or null.
	 * @return int Unix timestamp to sort/decide on.
	 */
	private static function resolve_group_decision_ts( array $group, ?array $run_map ): int {
		$key = (string) $group['key'];
		if ( null !== $run_map && isset( $run_map[ $key ] ) ) {
			return (int) $run_map[ $key ];
		}
		return (int) $group['modified'];
	}

	/**
	 * Collect baseline stems that a surviving incremental job still depends on.
	 *
	 * Delegates to {@see \BackupRidge\Core\TaskManager::get_protected_baseline_stems()} so
	 * retention (here and in {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()}) never
	 * prunes a full-backup archive out from under a dependent incremental (#328).
	 *
	 * @since 1.29.0
	 *
	 * @return array<int, string> Protected baseline stems. Empty when TaskManager is unavailable.
	 */
	private function get_protected_baseline_stems(): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			return $task_manager->get_protected_baseline_stems();
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * Stem of the newest complete job with at least one file component, across every schedule
	 * and manual run. Remote objects carry no component metadata of their own (#419), so unlike
	 * the local per-pool protection in {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()}
	 * this is computed globally, matching the flat unscoped pool {@see enforce_retention()}
	 * already prunes over.
	 *
	 * @since 1.29.1
	 *
	 * @return string|null Protected stem, or null when TaskManager is unavailable or no job qualifies.
	 */
	private function get_protected_full_backup_stem(): ?string {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return null;
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$result       = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return null;
		}

		$jobs      = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$completed = array_filter(
			$jobs,
			static function ( $j ) {
				$status = is_array( $j ) ? ( $j['status'] ?? '' ) : '';
				return 'complete' === $status || 'complete_with_warnings' === $status;
			}
		);

		return \BackupRidge\Core\TaskManager::find_newest_full_backup_stem( $completed );
	}

	/**
	 * Map backup_name_stem => canonical run timestamp for every complete job currently tracked.
	 *
	 * Used by retention enforcement both to distinguish trusted archives (belong to a complete
	 * job, i.e. present as a key in this map) from orphans (failed/aborted leftovers, manual
	 * imports, etc.) and, critically, to supply the *decision* timestamp for keep/delete
	 * ordering — the provider's `modified` mtime is a remote clock's report of when an upload
	 * finished, which can disagree with when the run actually happened (clock skew, a
	 * resumption re-upload rewriting mtime, or a run straddling a day boundary). The canonical
	 * timestamp for a run is `backup_start_time` (when the backup began), falling back to
	 * `created_at` for older job records that predate that field. This mirrors the source
	 * {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()} already sorts by, so the local
	 * and remote retention paths bucket runs identically (#411).
	 *
	 * @since 1.24.0 As get_complete_job_stems() (list of stems only).
	 * @since 1.30.0 Widened to a stem => canonical timestamp map (#411).
	 *
	 * @return array<string, int> Canonical run timestamp keyed by stem, for jobs whose status is
	 *                            'complete' or 'complete_with_warnings'. Empty when TaskManager is unavailable.
	 */
	private function get_complete_job_run_map(): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$result       = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return [];
		}

		$jobs = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$map  = [];
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$j_status = $job['status'] ?? '';
			if ( 'complete' !== $j_status && 'complete_with_warnings' !== $j_status ) {
				continue;
			}
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' === $stem ) {
				continue;
			}
			$map[ $stem ] = (int) ( $job['backup_start_time'] ?? $job['created_at'] ?? 0 );
		}

		return $map;
	}

	/**
	 * Companion to {@see get_complete_job_run_map()}: stem => whether the job is a full backup
	 * (as opposed to a differential), for the same complete-job pool. Feeds RetentionPolicy's
	 * `is_full` run field (#416) so the remote retention path can apply the same
	 * full-over-differential monthly/yearly bucket preference as the local path.
	 *
	 * @since 1.36.0
	 *
	 * @return array<string, bool> is_full keyed by stem. Empty when TaskManager is unavailable.
	 */
	private function get_complete_job_is_full_map(): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$result       = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return [];
		}

		$jobs = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$map  = [];
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$j_status = $job['status'] ?? '';
			if ( 'complete' !== $j_status && 'complete_with_warnings' !== $j_status ) {
				continue;
			}
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' === $stem ) {
				continue;
			}
			$map[ $stem ] = ! \BackupRidge\Core\TaskManager::is_differential_job( $job );
		}

		return $map;
	}

	/**
	 * Detect remote archive groups that exist in $provider's storage but are not tracked by a
	 * complete job record on this site, classified by likely cause.
	 *
	 * Read-only: performs no deletion, adoption, or dismissal — those are separate sub-issues of
	 * #422. Reuses {@see group_files_for_retention()} and the exact trusted/orphan split
	 * {@see enforce_retention()} already performs via {@see partition_groups_by_trusted_stems()},
	 * so the two paths can never disagree about what counts as an orphan.
	 *
	 * Classification precedence (first match wins), from most to least protective:
	 * 1. {@see self::ORPHAN_CLASS_IN_FLIGHT} — the group's mtime falls at or after when a
	 *    currently pending/running job started, so it may be a part that job is still uploading.
	 * 2. {@see self::ORPHAN_CLASS_FOREIGN} — the stem does not match this site's
	 *    `filename_prefix` naming convention. Checked before every rule below so a foreign
	 *    object (e.g. another site sharing the bucket, #422) is never reclassified by a
	 *    heuristic that assumes it belongs to this site.
	 * 3. {@see self::ORPHAN_CLASS_FAILED_RUN} — the stem matches a 'failed' or 'aborted' job
	 *    record.
	 * 4. {@see self::ORPHAN_CLASS_PARTIAL_UPLOAD} — the group has a gap in its `_NNN` part
	 *    sequence, or an id ending `.part`.
	 * 5. {@see self::ORPHAN_CLASS_PURGED_JOB} — matches this site's naming convention, no job
	 *    record, no structural defect; the job history entry was likely pruned while the
	 *    archive itself survived.
	 *
	 * Guard: when the underlying job lookups fail (TaskManager unavailable, DB error), every
	 * group is still reported here rather than silently dropped — this method takes no
	 * destructive action, so unlike {@see enforce_retention()} there is nothing for the
	 * "trust nothing on error" guard to protect against.
	 *
	 * @since 1.30.0
	 *
	 * @param AbstractProvider $provider Storage provider to scan.
	 * @return array<int, array{key: string, part_count: int, total_size: int, modified: int, ids: array<int, string>, classification: string}>
	 *
	 * @throws \RuntimeException If the provider's listing request fails (propagated from {@see AbstractProvider::list_files()} or {@see AbstractProvider::list_legacy_root_files()}).
	 */
	public function find_orphan_groups( AbstractProvider $provider ): array {
		return $this->analyze_provider_groups( $provider )['orphan'];
	}

	/**
	 * Recover a provider's legacy pre-scoped-folder archives (#1032), filtered to this site's
	 * own naming convention before they ever reach grouping/classification.
	 *
	 * {@see AbstractProvider::list_legacy_root_files()} is a whole-account root listing for
	 * GDrive/OneDrive -- it can contain arbitrary files that have nothing to do with backups
	 * (the account's normal personal/business files). Filtering here, not just relying on
	 * {@see classify_orphan_group()}'s later foreign-vs-own check, keeps anything that isn't at
	 * least shaped like a BackupRidge archive out of the orphan-review pipeline entirely --
	 * it must never surface someone's unrelated Drive/OneDrive filenames in this plugin's UI.
	 * Returns nothing when `$prefix_pattern` is null (empty configured prefix): with no pattern
	 * to filter by, there is no safe way to tell a legacy archive from an arbitrary file, so the
	 * sweep is skipped rather than risking that exposure.
	 *
	 * @since 1.40.0
	 *
	 * @param AbstractProvider $provider       Storage provider to scan.
	 * @param string|null      $prefix_pattern From {@see get_site_stem_pattern()}.
	 * @return array<int, array<string, mixed>>
	 */
	private function filter_legacy_root_files( AbstractProvider $provider, ?string $prefix_pattern ): array {
		if ( null === $prefix_pattern ) {
			return [];
		}
		$legacy = $provider->list_legacy_root_files();
		if ( [] === $legacy ) {
			return $legacy;
		}
		return array_values(
			array_filter(
				$legacy,
				static function ( array $file ) use ( $prefix_pattern ): bool {
					return 1 === preg_match( $prefix_pattern, (string) ( $file['name'] ?? '' ) );
				}
			)
		);
	}

	/**
	 * List one provider's file groups once and return them split into the trusted set (stem
	 * belongs to a complete job record here) and the classified orphan set.
	 *
	 * Extracted from {@see find_orphan_groups()} so {@see describe_adoptable_orphan_group()} can
	 * see *both* halves — it needs the orphan's classification to decide adoptability and the
	 * trusted count to compute the retention-pool impact — without listing the provider twice. A
	 * remote listing is slow and network-bound, and both halves must come from the same snapshot
	 * anyway, or the two answers could describe different states of the bucket.
	 *
	 * @since 1.34.0
	 *
	 * @param AbstractProvider $provider Storage provider to scan.
	 * @return array{trusted: array<int, array{key: string, part_count: int, total_size: int, modified: int, ids: array<int, string>}>, orphan: array<int, array{key: string, part_count: int, total_size: int, modified: int, ids: array<int, string>, classification: string}>}
	 *
	 * @throws \RuntimeException If the provider's listing request fails (propagated from {@see AbstractProvider::list_files()} or {@see AbstractProvider::list_legacy_root_files()}).
	 */
	private function analyze_provider_groups( AbstractProvider $provider ): array {
		$prefix_pattern = $this->get_site_stem_pattern();
		$files          = array_merge( $provider->list_files(), $this->filter_legacy_root_files( $provider, $prefix_pattern ) );
		$groups         = $this->group_files_for_retention( $files );

		$run_map       = $this->get_complete_job_run_map();
		$trusted_stems = array_keys( $run_map );

		$split = $this->partition_groups_by_trusted_stems( $groups, $trusted_stems );

		$trusted = [];
		foreach ( $split['trusted'] as $group ) {
			$trusted[] = [
				'key'        => (string) $group['key'],
				'part_count' => count( $group['ids'] ),
				'total_size' => (int) $group['size'],
				'modified'   => (int) $group['modified'],
				'ids'        => $group['ids'],
			];
		}

		if ( [] === $split['orphan'] ) {
			return [
				'trusted' => $trusted,
				'orphan'  => [],
			];
		}

		$failed_stems     = $this->get_incomplete_job_stems( [ 'failed', 'aborted' ] );
		$in_flight_cutoff = $this->get_earliest_active_job_start();

		$orphan = [];
		foreach ( $split['orphan'] as $group ) {
			$orphan[] = [
				'key'            => (string) $group['key'],
				'part_count'     => count( $group['ids'] ),
				'total_size'     => (int) $group['size'],
				'modified'       => (int) $group['modified'],
				'ids'            => $group['ids'],
				'classification' => $this->classify_orphan_group( $group, $failed_stems, $in_flight_cutoff, $prefix_pattern ),
			];
		}

		return [
			'trusted' => $trusted,
			'orphan'  => $orphan,
		];
	}

	/**
	 * Resolve one detected orphan group into an adoptable backup, together with the retention
	 * impact adopting it would have (#462 — the missing link for #716's disaster-recovery path).
	 *
	 * Read-only: writes nothing. The caller creates the job record; this method exists so the
	 * *decision* — is this group adoptable, and will adopting it push the retention pool over the
	 * limit — is made server-side from a fresh provider listing, never from what the client
	 * happens to have posted back. That mirrors {@see delete_orphan_group()}, which re-verifies
	 * classification itself rather than trusting the request: an AJAX handler must not let client
	 * input decide whether an action is safe.
	 *
	 * Deliberately *without* {@see delete_orphan_group()}'s empty-trusted-stem guard. There, an
	 * empty trusted set is ambiguous — it could mean "no job history" or "could not read job
	 * history" — and since that path deletes, the ambiguity had to be refused. Here an empty
	 * trusted set is the normal, expected state of the exact scenario this feature exists for: a
	 * blank WordPress install that has never run a backup, connecting the bucket its predecessor
	 * wrote to. Refusing on it would refuse every fresh-install adoption, which is all of #716.
	 * Adoption writes no remote state and is undone by deleting the job record, so there is
	 * nothing for such a guard to protect.
	 *
	 * The retention warning is not advisory noise.
	 * {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()} excludes `type === 'import'` jobs
	 * from *local* retention (#429), but {@see get_complete_job_run_map()} does not — so adopting
	 * genuinely adds this stem to the *remote* retention pool, and the next pass on this provider
	 * can prune a real backup to get back under the limit. Per #462 the user must see that before
	 * confirming.
	 *
	 * @since 1.34.0
	 *
	 * @param AbstractProvider $provider  Storage provider holding the group.
	 * @param string           $group_key Group key (stem) as returned by {@see find_orphan_groups()}.
	 * @return array{group: array{key: string, part_count: int, total_size: int, modified: int, ids: array<int, string>, classification: string}, retention_count: int, pool_after_adoption: int, exceeds_retention: bool}
	 *
	 * @throws \RuntimeException If the group is no longer a detected orphan, or its classification
	 *                            is not adoptable.
	 */
	public function describe_adoptable_orphan_group( AbstractProvider $provider, string $group_key ): array {
		$described = $this->locate_orphan_group_with_retention_impact( $provider, $group_key );

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages, escaped by the AJAX handler before output.
		if ( ! \in_array( $described['group']['classification'], self::ADOPTABLE_ORPHAN_CLASSES, true ) ) {
			throw new \RuntimeException(
				\__( 'This archive set cannot be added to Backup History: it is not a confirmed complete backup of this site.', 'backupridge' )
			);
		}
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

		return $described;
	}

	/**
	 * Resolve one *foreign*-classified orphan group into an adoptable backup (#717) — the
	 * cross-domain counterpart to {@see describe_adoptable_orphan_group()}.
	 *
	 * {@see self::ORPHAN_CLASS_FOREIGN} exists to protect bulk actions from guessing wrong about
	 * an object this site cannot confidently attribute to itself (#422/#459) — see
	 * {@see self::ADOPTABLE_ORPHAN_CLASSES}'s docblock for why that classification is otherwise
	 * refused everywhere. This method is the sole, deliberate exception: a single, explicitly
	 * chosen group, adopted only after the caller has shown the user a confirmation (the AJAX
	 * handler always answers `requires_confirmation` on an unconfirmed call here, unlike the
	 * purged_job path where that only fires when retention would be exceeded) — never a bulk or
	 * automatic action.
	 *
	 * Still refuses a structurally incomplete set: {@see classify_orphan_group()}'s precedence
	 * checks `foreign` before the part-gap signal that would otherwise produce
	 * {@see self::ORPHAN_CLASS_PARTIAL_UPLOAD}, so a foreign group can carry that same defect
	 * without ever being classified for it. Adopting a set missing a part would register a job
	 * that looks restorable and fails at restore time, exactly the reason
	 * {@see describe_adoptable_orphan_group()} refuses `partial_upload`.
	 *
	 * @since 1.34.0
	 *
	 * @param AbstractProvider $provider  Storage provider holding the group.
	 * @param string           $group_key Group key (stem) as returned by {@see find_orphan_groups()}.
	 * @return array{group: array{key: string, part_count: int, total_size: int, modified: int, ids: array<int, string>, classification: string}, retention_count: int, pool_after_adoption: int, exceeds_retention: bool}
	 *
	 * @throws \RuntimeException If the group is no longer a detected orphan, is not classified
	 *                            foreign, or has a gap in its part sequence.
	 */
	public function describe_foreign_adoptable_orphan_group( AbstractProvider $provider, string $group_key ): array {
		$described = $this->locate_orphan_group_with_retention_impact( $provider, $group_key );
		$group     = $described['group'];

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages, escaped by the AJAX handler before output.
		if ( self::ORPHAN_CLASS_FOREIGN !== $group['classification'] ) {
			throw new \RuntimeException(
				\__( 'This archive set is not classified as belonging to another site — use "Add to Backup History" instead.', 'backupridge' )
			);
		}
		if ( $this->group_has_partial_upload_signal( $group ) ) {
			throw new \RuntimeException(
				\__( 'This archive set is missing a part and cannot be restored, so it cannot be adopted.', 'backupridge' )
			);
		}
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

		return $described;
	}

	/**
	 * Whether a foreign-classified orphan group (from {@see find_orphan_groups()} /
	 * {@see analyze_provider_groups()}) may be offered the "Adopt from another site" action
	 * (#717). Exposed so the scan endpoint can flag each row from the same rule
	 * {@see describe_foreign_adoptable_orphan_group()} enforces, rather than the admin JS
	 * carrying its own copy. The server still re-checks on adopt; this only decides whether a
	 * button is rendered.
	 *
	 * @since 1.34.0
	 *
	 * @param array{classification: string, ids: array<int, string>} $group Orphan group.
	 * @return bool
	 */
	public function is_foreign_adoptable_orphan_group( array $group ): bool {
		return self::ORPHAN_CLASS_FOREIGN === $group['classification']
			&& ! $this->group_has_partial_upload_signal( $group );
	}

	/**
	 * Re-list a provider, locate one orphan group by key, and compute what adopting it would do
	 * to the retention pool. Shared by {@see describe_adoptable_orphan_group()} and
	 * {@see describe_foreign_adoptable_orphan_group()} — both re-derive the group from a fresh
	 * listing rather than trusting client input, and both need the same retention-impact math.
	 * Does not decide adoptability; callers apply their own eligibility rule to the returned
	 * group's classification.
	 *
	 * @since 1.34.0
	 *
	 * @param AbstractProvider $provider  Storage provider holding the group.
	 * @param string           $group_key Group key (stem) as returned by {@see find_orphan_groups()}.
	 * @return array{group: array{key: string, part_count: int, total_size: int, modified: int, ids: array<int, string>, classification: string}, retention_count: int, pool_after_adoption: int, exceeds_retention: bool}
	 *
	 * @throws \RuntimeException If the group is no longer a detected orphan.
	 */
	private function locate_orphan_group_with_retention_impact( AbstractProvider $provider, string $group_key ): array {
		$analysis = $this->analyze_provider_groups( $provider );

		$group = null;
		foreach ( $analysis['orphan'] as $candidate ) {
			if ( $candidate['key'] === $group_key ) {
				$group = $candidate;
				break;
			}
		}

		if ( null === $group ) {
			throw new \RuntimeException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, escaped by the AJAX handler before output.
				\__( 'This backup is no longer listed as untracked in this storage — it may already have been added, or removed.', 'backupridge' )
			);
		}

		$retention_count     = (int) $this->get_retention_context()['retention_count'];
		$pool_after_adoption = count( $analysis['trusted'] ) + 1;

		return [
			'group'               => $group,
			'retention_count'     => $retention_count,
			'pool_after_adoption' => $pool_after_adoption,
			'exceeds_retention'   => $retention_count > 0 && $pool_after_adoption > $retention_count,
		];
	}

	/**
	 * Whether an orphan classification may be offered an "add to Backup History" action.
	 *
	 * Exposed so the scan endpoint can mark each row adoptable from the same single source of
	 * truth {@see describe_adoptable_orphan_group()} enforces, rather than the admin JS carrying
	 * its own copy of the rule. The server still re-checks on adopt; this only decides whether a
	 * button is rendered.
	 *
	 * @since 1.34.0
	 *
	 * @param string $classification One of the self::ORPHAN_CLASS_* constants.
	 * @return bool
	 */
	public static function is_adoptable_orphan_class( string $classification ): bool {
		return \in_array( $classification, self::ADOPTABLE_ORPHAN_CLASSES, true );
	}

	/**
	 * Whether an orphan classification may be offered a delete action.
	 *
	 * Exposed so callers listing orphan groups (e.g. the WP-CLI scan command, #463) can mark each
	 * row deletable from the same single source of truth {@see delete_orphan_group()} enforces,
	 * rather than duplicating {@see self::DELETABLE_ORPHAN_CLASSES}. Delete itself still re-checks
	 * this server-side regardless; this only decides what a listing reports.
	 *
	 * @since 1.36.0
	 *
	 * @param string $classification One of the self::ORPHAN_CLASS_* constants.
	 * @return bool
	 */
	public static function is_deletable_orphan_class( string $classification ): bool {
		return \in_array( $classification, self::DELETABLE_ORPHAN_CLASSES, true );
	}

	/**
	 * Split orphan groups into keys safe to name in a log versus a count of everything else,
	 * so a job log never prints the name of a file that is not plausibly one of this plugin's
	 * own archives (#976).
	 *
	 * A group counts as archive-like when at least one of its ids ends in `.zip` (a complete
	 * archive or a `_NNN.zip` split part) or `.part` (an in-progress multipart marker, mirroring
	 * {@see group_has_partial_upload_signal()}'s own id check). Everything else -- this plugin's
	 * own local guard files (`.htaccess`, `index.php`, `web.config`), or a user's unrelated
	 * files sitting in an OAuth provider folder that is not scoped to backups only -- is folded
	 * into `ignored_count` instead: its filename must never reach a log, because a job log is
	 * exactly what a user attaches to a support request.
	 *
	 * Deliberately permissive about *which* site's archive it is: a differently-prefixed `.zip`
	 * (e.g. another site sharing the same bucket) still structurally looks like a backup and is
	 * kept, since that is the genuinely reviewable case {@see classify_orphan_group()}'s
	 * `foreign` classification exists for -- only the filename shape is being screened here, not
	 * ownership.
	 *
	 * @since 1.36.3
	 *
	 * @param array<int, array{key: string, ids?: array<int, string>}> $orphan_groups Groups from {@see group_files_for_retention()} (or the `backupridge_retention_orphan_files` action payload).
	 * @return array{keys: array<int, string>, ignored_count: int} Archive-like group keys, safe to name, and how many other groups were silently ignored.
	 */
	public static function scope_orphan_groups_for_log( array $orphan_groups ): array {
		$keys          = [];
		$ignored_count = 0;

		foreach ( $orphan_groups as $group ) {
			if ( ! \is_array( $group ) ) {
				continue;
			}
			if ( self::group_looks_like_archive( $group ) ) {
				$keys[] = (string) $group['key'];
			} else {
				++$ignored_count;
			}
		}

		return [
			'keys'          => $keys,
			'ignored_count' => $ignored_count,
		];
	}

	/**
	 * Whether a group's ids include at least one filename that structurally looks like a
	 * BackupRidge archive. See {@see scope_orphan_groups_for_log()} for why this exists.
	 *
	 * @since 1.36.3
	 *
	 * @param array{ids?: array<int, string>} $group Group from {@see group_files_for_retention()}.
	 * @return bool
	 */
	private static function group_looks_like_archive( array $group ): bool {
		foreach ( (array) ( $group['ids'] ?? [] ) as $id ) {
			if ( ! \is_string( $id ) ) {
				continue;
			}
			$filename = \basename( $id );
			if ( 1 === \preg_match( '/\.(?:zip|part)$/i', $filename ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Delete every remote file in one orphan group detected by {@see find_orphan_groups()} (#459).
	 *
	 * Re-runs find_orphan_groups() itself rather than trusting a caller-supplied classification —
	 * an AJAX handler must not let client input decide whether a delete is safe. Only groups
	 * classified {@see self::DELETABLE_ORPHAN_CLASSES} (failed_run, partial_upload, purged_job)
	 * are ever deleted; in_flight (may still be uploading) and foreign (not confidently this
	 * site's own object) are always refused, matching #422's "why it must not auto-delete"
	 * rationale for an undifferentiated bulk action.
	 *
	 * Guard: when the trusted-stem set (see {@see get_complete_job_run_map()}) is empty, every
	 * remote group would classify as an orphan regardless of whether it is genuinely untracked or
	 * this call simply couldn't read job history (TaskManager unavailable, DB error) — the same
	 * ambiguity {@see partition_groups_by_trusted_stems()} already documents for
	 * {@see enforce_retention()}. Unlike that read-only path, this one deletes, so a transient
	 * error must never be able to present as "everything is safe to delete": refuse outright
	 * rather than guess.
	 *
	 * @since 1.30.0
	 *
	 * @param AbstractProvider $provider   Storage provider to delete from.
	 * @param string           $group_key  Group key (stem) as returned by {@see find_orphan_groups()}.
	 * @return string[] Per-file error messages; empty array means every file in the group was deleted.
	 *
	 * @throws \RuntimeException If the trusted-stem set is empty, the group can no longer be
	 *                            found among current orphans, or its classification is not
	 *                            deletable.
	 */
	public function delete_orphan_group( AbstractProvider $provider, string $group_key ): array {
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages, escaped by the AJAX handler before output.
		if ( [] === array_keys( $this->get_complete_job_run_map() ) ) {
			throw new \RuntimeException(
				\__( 'Cannot verify this site\'s backup history right now, so no remote files can be deleted. Try again shortly.', 'backupridge' )
			);
		}

		$groups = $this->find_orphan_groups( $provider );

		$group = null;
		foreach ( $groups as $candidate ) {
			if ( $candidate['key'] === $group_key ) {
				$group = $candidate;
				break;
			}
		}

		if ( null === $group ) {
			throw new \RuntimeException(
				\__( 'This group is no longer a detected orphan; refusing to delete it.', 'backupridge' )
			);
		}

		if ( ! \in_array( $group['classification'], self::DELETABLE_ORPHAN_CLASSES, true ) ) {
			throw new \RuntimeException(
				\__( 'This group\'s classification does not allow deletion.', 'backupridge' )
			);
		}
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

		return $this->delete_orphan_group_files( $provider, $group );
	}

	/**
	 * Orphan groups a bulk prune may delete, and the ones it must leave alone (#1424).
	 *
	 * Starts from the same {@see find_orphan_groups()} classification the per-group delete uses,
	 * so the two can never disagree about what is "confidently this site's own leftover", then
	 * narrows it: only {@see self::DELETABLE_ORPHAN_CLASSES}, never a stem the user pinned as
	 * "keep forever" (#421) and never a group they chose to Ignore (#460). Everything is scoped
	 * to the provider's own folder because the listing already is (#982/#990).
	 *
	 * Same empty-trusted-stem guard as {@see delete_orphan_group()}: an unreadable job history
	 * would otherwise classify every remote group as an orphan.
	 *
	 * @since 1.46.0
	 *
	 * @param AbstractProvider $provider    Storage provider to plan against.
	 * @param string           $provider_id Provider ID, to look up dismissed groups.
	 * @return array{groups: array<int, array<string, mixed>>, bytes: int, skipped_pinned: int} Prunable groups (as from find_orphan_groups()), their total size, and how many pinned groups were held back.
	 *
	 * @throws \RuntimeException If job history cannot be read.
	 */
	public function plan_orphan_prune( AbstractProvider $provider, string $provider_id ): array {
		if ( [] === array_keys( $this->get_complete_job_run_map() ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the AJAX handler before output.
			throw new \RuntimeException( \__( 'Cannot verify this site\'s backup history right now, so no remote files can be deleted. Try again shortly.', 'backupridge' ) );
		}

		$groups         = [];
		$bytes          = 0;
		$skipped_pinned = 0;
		foreach ( $this->find_orphan_groups( $provider ) as $group ) {
			if ( ! \in_array( $group['classification'], self::DELETABLE_ORPHAN_CLASSES, true ) ) {
				continue;
			}
			if ( $this->is_orphan_group_dismissed( $provider_id, (string) $group['key'] ) ) {
				continue;
			}
			if ( \BackupRidge\Core\PinManager::is_stem_pinned( (string) $group['key'] ) ) {
				++$skipped_pinned;
				continue;
			}
			$groups[] = $group;
			$bytes   += (int) $group['total_size'];
		}

		return [
			'groups'         => $groups,
			'bytes'          => $bytes,
			'skipped_pinned' => $skipped_pinned,
		];
	}

	/**
	 * Delete every group {@see plan_orphan_prune()} would offer (#1424).
	 *
	 * Best-effort per group: one group failing (quota API hiccup, permissions) does not stop the
	 * rest, and its file errors are returned so the caller can report a partial reclaim honestly.
	 *
	 * @since 1.46.0
	 *
	 * @param AbstractProvider $provider    Storage provider to prune.
	 * @param string           $provider_id Provider ID.
	 *
	 * @throws \RuntimeException If job history cannot be read.
	 */
	public function prune_orphan_groups( AbstractProvider $provider, string $provider_id ): array {
		$plan   = $this->plan_orphan_prune( $provider, $provider_id );
		$result = [
			'deleted_groups' => 0,
			'freed_bytes'    => 0,
			'skipped_pinned' => $plan['skipped_pinned'],
			'errors'         => [],
		];

		foreach ( $plan['groups'] as $group ) {
			$errors = $this->delete_orphan_group_files( $provider, $group );
			if ( [] === $errors ) {
				++$result['deleted_groups'];
				$result['freed_bytes'] += (int) $group['total_size'];
				continue;
			}
			$result['errors'] = \array_merge( $result['errors'], $errors );
		}

		return $result;
	}

	/**
	 * Delete every file id of one already-vetted orphan group.
	 *
	 * @since 1.46.0
	 *
	 * @param AbstractProvider     $provider Storage provider to delete from.
	 * @param array<string, mixed> $group    Group as returned by {@see find_orphan_groups()}.
	 * @return string[] Per-file error messages; empty when every file was deleted.
	 */
	private function delete_orphan_group_files( AbstractProvider $provider, array $group ): array {
		$errors = [];
		foreach ( (array) $group['ids'] as $id ) {
			if ( ! \is_string( $id ) || '' === $id ) {
				continue;
			}
			try {
				if ( ! $provider->delete_file( $id ) ) {
					$errors[] = $id . ': ' . \__( 'Failed to delete file.', 'backupridge' );
				}
			} catch ( \Throwable $e ) {
				$errors[] = $id . ': ' . $e->getMessage();
			}
		}

		return $errors;
	}

	/**
	 * Bytes held by orphan groups a prune could reclaim, for the quota advisory (#1424).
	 *
	 * Never throws: this only decorates an error message, so an unreadable history or a failed
	 * listing reads as "nothing to report" rather than masking the real quota failure.
	 *
	 * @since 1.46.0
	 *
	 * @param AbstractProvider $provider    Storage provider.
	 * @param string           $provider_id Provider ID.
	 * @return int Reclaimable bytes; 0 when none or unknown.
	 */
	private function reclaimable_orphan_bytes( AbstractProvider $provider, string $provider_id ): int {
		try {
			return $this->plan_orphan_prune( $provider, $provider_id )['bytes'];
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Persist a dismissal for one orphan group so it stops reappearing in future scans.
	 *
	 * Keyed by provider + group key (per-site only; #460). Callers rendering an orphan list
	 * (e.g. {@see \BackupRidge\Admin\StorageAjaxHandler::handle_scan_remote_orphans()}) should
	 * exclude dismissed keys via {@see is_orphan_group_dismissed()} and prune stale ones via
	 * {@see prune_dismissed_orphan_groups()} on every scan.
	 *
	 * @since 1.30.0
	 *
	 * @param string $provider_id Provider ID (destination key), e.g. 's3'.
	 * @param string $key         Orphan group key, from {@see find_orphan_groups()}'s `key` field.
	 * @return void
	 */
	public function dismiss_orphan_group( string $provider_id, string $key ): void {
		$dismissed                         = $this->get_dismissed_orphan_groups_option();
		$dismissed[ $provider_id ][ $key ] = true;
		OptionPersistence::persist_with_retry( self::DISMISSED_ORPHANS_OPTION, $dismissed );
	}

	/**
	 * Whether a group has been dismissed for the given provider.
	 *
	 * @since 1.30.0
	 *
	 * @param string $provider_id Provider ID.
	 * @param string $key         Orphan group key.
	 * @return bool
	 */
	public function is_orphan_group_dismissed( string $provider_id, string $key ): bool {
		$dismissed = $this->get_dismissed_orphan_groups_option();
		return isset( $dismissed[ $provider_id ][ $key ] );
	}

	/**
	 * Drop dismissed keys for $provider_id whose archive is no longer among the current orphan
	 * groups — i.e. the underlying archive disappeared (deleted out-of-band, bucket cleaned up
	 * manually). Without this the dismissed-groups option would grow forever (#460).
	 *
	 * @since 1.30.0
	 *
	 * @param string                                                 $provider_id    Provider ID.
	 * @param array<int, array{key: string, classification: string}> $current_groups Fresh result from {@see find_orphan_groups()} for this provider.
	 * @return void
	 */
	public function prune_dismissed_orphan_groups( string $provider_id, array $current_groups ): void {
		$dismissed = $this->get_dismissed_orphan_groups_option();
		if ( empty( $dismissed[ $provider_id ] ) ) {
			return;
		}

		$current_keys = [];
		foreach ( $current_groups as $group ) {
			$current_keys[ (string) $group['key'] ] = true;
		}

		$pruned = array_intersect_key( $dismissed[ $provider_id ], $current_keys );
		if ( $pruned === $dismissed[ $provider_id ] ) {
			return;
		}

		if ( [] === $pruned ) {
			unset( $dismissed[ $provider_id ] );
		} else {
			$dismissed[ $provider_id ] = $pruned;
		}
		OptionPersistence::persist_with_retry( self::DISMISSED_ORPHANS_OPTION, $dismissed );
	}

	/**
	 * Read the raw dismissed-orphans option.
	 *
	 * @since 1.30.0
	 *
	 * @return array<string, array<string, bool>> provider_id => key => true.
	 */
	private function get_dismissed_orphan_groups_option(): array {
		$dismissed = \get_option( self::DISMISSED_ORPHANS_OPTION, [] );
		return is_array( $dismissed ) ? $dismissed : [];
	}

	/**
	 * Classify a single orphan group per the precedence documented on {@see find_orphan_groups()}.
	 *
	 * @since 1.30.0
	 *
	 * @param array{key: string, modified: int, ids: array<int, string>, size: int} $group            Orphan group.
	 * @param array<string, bool>                                                   $failed_stems     From {@see get_incomplete_job_stems()}.
	 * @param int|null                                                              $in_flight_cutoff From {@see get_earliest_active_job_start()}.
	 * @param string|null                                                           $prefix_pattern   From {@see get_site_stem_pattern()}.
	 * @return string One of the self::ORPHAN_CLASS_* constants.
	 */
	private function classify_orphan_group( array $group, array $failed_stems, ?int $in_flight_cutoff, ?string $prefix_pattern ): string {
		if ( null !== $in_flight_cutoff && (int) $group['modified'] >= $in_flight_cutoff ) {
			return self::ORPHAN_CLASS_IN_FLIGHT;
		}

		$key = (string) $group['key'];
		if ( null === $prefix_pattern || 1 !== \preg_match( $prefix_pattern, $key ) ) {
			return self::ORPHAN_CLASS_FOREIGN;
		}

		if ( isset( $failed_stems[ $key ] ) ) {
			return self::ORPHAN_CLASS_FAILED_RUN;
		}

		if ( $this->group_has_partial_upload_signal( $group ) ) {
			return self::ORPHAN_CLASS_PARTIAL_UPLOAD;
		}

		return self::ORPHAN_CLASS_PURGED_JOB;
	}

	/**
	 * Whether a group shows structural evidence of an incomplete multipart upload: a numbered
	 * part missing from its `_NNN` sequence (or duplicated), or any id ending in `.part` (an
	 * in-progress multipart marker some providers may write before finalizing an object).
	 *
	 * @since 1.30.0
	 *
	 * @param array{ids: array<int, string>} $group Group from {@see group_files_for_retention()}.
	 * @return bool
	 */
	private function group_has_partial_upload_signal( array $group ): bool {
		$part_numbers = [];
		foreach ( $group['ids'] as $id ) {
			if ( ! is_string( $id ) ) {
				continue;
			}
			$filename = basename( $id );
			if ( preg_match( '/\.part$/i', $filename ) ) {
				return true;
			}
			if ( preg_match( '/_(\d{3})\.zip$/i', $filename, $m ) ) {
				$part_numbers[] = (int) $m[1];
			}
		}

		if ( [] === $part_numbers ) {
			return false;
		}

		// Expect exactly parts 1..max, one each; anything else is a gap or a duplicate.
		$max = max( $part_numbers );
		return count( array_unique( $part_numbers ) ) !== $max || count( $part_numbers ) !== $max;
	}

	/**
	 * Bare stems (matching {@see get_complete_job_run_map()}'s key format) of every job
	 * currently in one of $statuses. Used by {@see find_orphan_groups()} to recognize a
	 * "failed-run leftover": an archive whose upload started but whose job never reached
	 * 'complete'.
	 *
	 * @since 1.30.0
	 *
	 * @param array<int, string> $statuses Job statuses to include (e.g. ['failed', 'aborted']).
	 * @return array<string, bool> Stem => true lookup. Empty when TaskManager is unavailable.
	 */
	private function get_incomplete_job_stems( array $statuses ): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$jobs         = $task_manager->list_jobs_by_status( $statuses, 1000 );
		} catch ( \Throwable $e ) {
			return [];
		}

		$stems = [];
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' !== $stem ) {
				$stems[ $stem ] = true;
			}
		}

		return $stems;
	}

	/**
	 * Earliest `backup_start_time` among currently pending/running jobs, i.e. the cutoff after
	 * which a remote object's mtime could belong to a backup that is still uploading. Used by
	 * {@see find_orphan_groups()} for the 'in_flight' classification so an in-progress
	 * multi-part upload is never mistaken for an orphan mid-scan.
	 *
	 * @since 1.30.0
	 *
	 * @return int|null Earliest active job start time, or null when no job is active (or
	 *                   TaskManager is unavailable).
	 */
	private function get_earliest_active_job_start(): ?int {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return null;
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$active       = $task_manager->list_jobs_by_status( [ 'pending', 'running' ], 1000 );
		} catch ( \Throwable $e ) {
			return null;
		}

		$starts = [];
		foreach ( $active as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$starts[] = (int) ( $job['backup_start_time'] ?? $job['created_at'] ?? 0 );
		}

		return [] === $starts ? null : min( $starts );
	}

	/**
	 * Regex matching this site's backup filename stem convention
	 * ({@see \BackupRidge\Core\FilenameTemplate::build_backup_stem()}: `{prefix}_{YYYYMMDD}_{HHMMSS}`,
	 * optionally followed by the `-{archive_secret}` suffix {@see \BackupRidge\Core\TaskManager::create_job()}
	 * bakes into `backup_name_stem`). Used by {@see find_orphan_groups()} to separate this
	 * site's own untracked archives from a foreign object sharing the same bucket/prefix path
	 * (#422) — a stem this pattern doesn't match is never further classified as
	 * failed/purged/partial, only 'foreign'.
	 *
	 * Matches the current prefix and every prefix this site wrote archives under before
	 * ({@see \BackupRidge\Core\FilenamePrefixHistory}), so changing `filename_prefix` does
	 * not turn the site's older orphans foreign (#1441).
	 *
	 * site using one will see its own archives classified 'foreign' here, which is the safe
	 * (never-offer-bulk-delete) outcome rather than a wrong guess at an arbitrary template's
	 * shape.
	 *
	 * Anchored at the start only, not the end: a group key that {@see derive_retention_run_key()}
	 * could not fully normalize (e.g. an id ending `.part`, which matches neither the `_NNN.zip`
	 * part-suffix pattern nor the plain-extension fallback, so the whole filename survives as the
	 * key) must still be recognized as this site's own for {@see group_has_partial_upload_signal()}
	 * to ever be reached — trailing cruft after the `prefix_YYYYMMDD_HHMMSS` shape does not make a
	 * stem foreign.
	 *
	 * @since 1.30.0
	 *
	 * @return string|null Regex pattern, or null when no prefix can be resolved.
	 */
	private function get_site_stem_pattern(): ?string {
		$settings   = \get_option( 'backupridge_settings', [] );
		$prefix_key = is_array( $settings ) && isset( $settings['filename_prefix'] ) && is_string( $settings['filename_prefix'] )
			? $settings['filename_prefix']
			: (string) \BackupRidge\Admin\SettingsManager::get_defaults()['filename_prefix'];

		$prefix = ( new \BackupRidge\Core\FilenameTemplate() )->resolve_prefix( $prefix_key );

		return \BackupRidge\Core\FilenamePrefixHistory::build_stem_pattern(
			array_merge( [ $prefix ], \BackupRidge\Core\FilenamePrefixHistory::get() )
		);
	}

	/**
	 * Split provider file groups into a trusted set (stem belongs to a complete job) and an
	 * orphan set (it does not), given a list of trusted stems.
	 *
	 * Shared by {@see enforce_retention()}, which acts only on the trusted set, and
	 * {@see find_orphan_groups()}, which classifies only the orphan set — both must agree on
	 * what counts as an orphan, so this split exists in exactly one place (#457).
	 *
	 * Passing null for $trusted_stems treats every group as trusted (pre-1.24 behavior); passing
	 * `[]` trusts nothing, so every group is reported as an orphan. Callers driving a destructive
	 * action from this split must apply {@see enforce_retention()}'s existing guard themselves:
	 * an empty $trusted_stems caused by an upstream error must never be read as "delete
	 * everything" (find_orphan_groups() is report-only, so this guard does not apply to it).
	 *
	 * @since 1.30.0
	 *
	 * @param array<int, array{key: string, modified: int, ids: array<int, string>, size: int}> $groups        Groups from {@see group_files_for_retention()}.
	 * @param array<int, string>|null                                                           $trusted_stems Trusted stems, or null to trust every group.
	 * @return array{trusted: array<int, array<string, mixed>>, orphan: array<int, array<string, mixed>>}
	 */
	private function partition_groups_by_trusted_stems( array $groups, ?array $trusted_stems ): array {
		if ( null === $trusted_stems ) {
			return [
				'trusted' => $groups,
				'orphan'  => [],
			];
		}

		$trusted_lookup = array_fill_keys( array_map( 'strval', $trusted_stems ), true );
		$trusted_groups = [];
		$orphan_groups  = [];
		foreach ( $groups as $group ) {
			$key = (string) $group['key'];
			if ( '' !== $key && isset( $trusted_lookup[ $key ] ) ) {
				$trusted_groups[] = $group;
			} else {
				$orphan_groups[] = $group;
			}
		}

		return [
			'trusted' => $trusted_groups,
			'orphan'  => $orphan_groups,
		];
	}

	/**
	 * Group provider file listings into "backup runs" for retention decisions.
	 *
	 * Retention is defined in terms of complete backup runs (a logical backup), not
	 * individual archive parts. When a backup is split into parts (e.g. `_001.zip` …
	 * `_043.zip`), all parts share the same stem and must be retained/deleted together.
	 *
	 * Files that do not match the part naming convention are treated as single-file runs.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $files Provider list_files() results.
	 * @return array<int, array{key: string, modified: int, ids: array<int, string>, size: int}> Grouped runs.
	 */
	private function group_files_for_retention( array $files ): array {
		$groups = [];

		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}

			$id       = $this->get_provider_file_identifier( $file );
			$modified = $this->normalize_modified_time( $file['modified'] ?? 0 );
			$size     = isset( $file['size'] ) && is_numeric( $file['size'] ) ? (int) $file['size'] : 0;

			if ( '' === $id ) {
				continue;
			}

			$run_key = $this->get_retention_run_key_from_identifier( $id );
			if ( ! isset( $groups[ $run_key ] ) ) {
				$groups[ $run_key ] = [
					'key'      => $run_key,
					'modified' => $modified,
					'ids'      => [ $id ],
					'size'     => $size,
				];
				continue;
			}

			$groups[ $run_key ]['ids'][] = $id;
			$groups[ $run_key ]['size'] += $size;
			if ( $modified > (int) $groups[ $run_key ]['modified'] ) {
				$groups[ $run_key ]['modified'] = $modified;
			}
		}

		return array_values( $groups );
	}

	/**
	 * Get the provider identifier for a file record.
	 *
	 * Some providers return a "key" (full remote path) in addition to a name; delete_file()
	 * typically expects the same identifier that list_files() returns.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $file File info entry from list_files().
	 * @return string Identifier to pass to delete_file().
	 */
	private function get_provider_file_identifier( array $file ): string {
		$id = $file['key'] ?? ( $file['name'] ?? '' );
		return is_string( $id ) ? $id : '';
	}

	/**
	 * Normalize a provider "modified" value to a unix timestamp.
	 *
	 * Providers may return an int timestamp or an ISO 8601 string. Unknown formats map to 0.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $modified Provider modified field.
	 * @return int Unix timestamp (seconds).
	 */
	private function normalize_modified_time( $modified ): int {
		if ( is_int( $modified ) ) {
			return $modified;
		}
		if ( is_string( $modified ) ) {
			$ts = strtotime( $modified );
			return $ts ? (int) $ts : 0;
		}
		if ( is_numeric( $modified ) ) {
			return (int) $modified;
		}
		return 0;
	}

	/**
	 * Determine the retention "run key" from a provider identifier.
	 *
	 * Thin wrapper around {@see derive_retention_run_key()} — kept as a private, non-static
	 * public static helper so other stem-deriving code (e.g. the #429 import/re-attach path)
	 * can reuse the identical logic instead of re-implementing it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $identifier Provider identifier (may include path).
	 * @return string Run key for grouping.
	 */
	private function get_retention_run_key_from_identifier( string $identifier ): string {
		return self::derive_retention_run_key( $identifier );
	}

	/**
	 * Derive the retention "run key" (bare stem) from a provider file identifier or filename.
	 *
	 * Strips the part suffix (`_001.zip`, `_002.zip`, etc.) so all parts of a split backup
	 * are grouped together. For an UNSPLIT, single-file backup — the common case — also strips
	 * a trailing `.zip` extension so it groups on the same bare stem a split backup's
	 * parts would use.
	 *
	 * That second step is the fix for #409 item 1: {@see FilenameTemplate::format_sequence_suffix()}
	 * returns an empty string when `part_count <= 1`, so the remote filename for an unsplit
	 * backup is `{stem}.zip` with no `_001` suffix — it never matches the part-suffix regex
	 * below. Without stripping the extension here, the run key stayed `{stem}.zip`, which never
	 * appears in {@see get_complete_job_run_map()} (keyed on the bare `backup_name_stem`), so
	 * every unsplit backup was permanently classified as an orphan: never counted toward
	 * retention_count, never eligible for deletion. Since most installs never split their
	 * archives, this made remote pruning appear to never happen at all.
	 *
	 * @since 1.30.0
	 *
	 * @param string $identifier Provider identifier or filename (may include a path).
	 * @return string Bare run key/stem for grouping.
	 */
	public static function derive_retention_run_key( string $identifier ): string {
		$filename = basename( $identifier );

		// Match part suffix format produced by FilenameTemplate: `${stem}_${NNN}.${ext}`.
		// Examples: mysite_20260317_183726_001.zip, mysite_20260317_183726_012.zip.
		if ( preg_match( '/^(?P<stem>.+)_\d{3}\.zip$/i', $filename, $m ) ) {
			return (string) $m['stem'];
		}

		// Unsplit, single-file backup: strip the archive extension so it groups on the same
		// bare stem a split backup's parts would use, instead of keying on `{stem}.zip`.
		$stripped = preg_replace( '/\.zip$/i', '', $filename );
		return null !== $stripped ? $stripped : $filename;
	}

	/**
	 *
	 * Called from BackupEngine::phase_finalize() once every destination has been accounted for
	 * and everything that reads the local archives (manifest checksums, the
	 * `backupridge_backup_finalized` listeners) has run — deleting earlier, from the upload
	 *
	 * This is a destructive action driven by a single checkbox, so it is deliberately
	 * conservative: the local copy is kept unless every configured destination reported success
	 * and at least one of those is genuinely off-site. Specifically it does nothing when:
	 *
	 * - the `upload_delete_local` setting is off;
	 * - any destination failed, or a configured destination never reported a result at all
	 *   (a resumption segment that ended early, say) — a partial remote copy is not a copy;
	 * - a local-filesystem destination succeeded: the built-in "local" destination stores the
	 *   archive at the very path listed in `archives` (LocalProvider::upload_file() skips the
	 *   copy when source and destination resolve to the same file), so deleting it would
	 *   destroy the backup that was just "uploaded".
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data with 'archives', 'remote_destinations',
	 *                                  'remote_archives' and (on failure) 'upload_failures' keys.
	 * @return int Number of archive files deleted.
	 */
	public function delete_local_after_upload( array $job ): int {
		$settings = \get_option( 'backupridge_settings', [] );

		if ( ! ( $settings['upload_delete_local'] ?? false ) ) {
			return 0;
		}

		if ( ! $this->remote_copy_is_complete( $job ) ) {
			return 0;
		}

		$deleted = 0;
		foreach ( (array) ( $job['archives'] ?? [] ) as $archive_path ) {
			if ( ! \is_string( $archive_path ) || '' === $archive_path ) {
				continue;
			}
			\clearstatcache( true, $archive_path );
			if ( ! file_exists( $archive_path ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deleting local backup archives.
			if ( @unlink( $archive_path ) ) {
				++$deleted;
			}
		}

		if ( $deleted > 0 && \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'StorageManager delete_local_after_upload: job=%s deleted %d local archive(s) after successful remote upload',
					(string) ( $job['id'] ?? '' ),
					$deleted
				)
			);
		}

		return $deleted;
	}

	/**
	 * Whether every configured destination for this job holds a complete remote copy, and at
	 * least one of them is off-site — the precondition for discarding the local archives.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return bool True when the local copies are safe to delete.
	 */
	private function remote_copy_is_complete( array $job ): bool {
		$destinations = (array) ( $job['remote_destinations'] ?? [] );
		if ( empty( $destinations ) ) {
			return false;
		}

		if ( ! empty( $job['upload_failures'] ) ) {
			return false;
		}

		$succeeded = (array) ( $job['remote_archives'] ?? [] );
		$providers = $this->get_configured_providers();

		foreach ( $destinations as $provider_id ) {
			$provider_id = (string) $provider_id;
			if ( empty( $succeeded[ $provider_id ] ) ) {
				// Configured but never reported a successful upload.
				return false;
			}

			$type = (string) ( $providers[ $provider_id ]['type'] ?? ( 'local' === $provider_id ? 'local' : '' ) );
			if ( 'local' === $type ) {
				// The "remote" copy is the local file itself — nothing to fall back on.
				return false;
			}
		}

		// Non-empty destination list, every entry succeeded and none of them was local-only.
		return true;
	}

	/**
	 * Mark a provider as started for this job and report whether it was already started
	 * — i.e. whether this segment is resuming a partial upload rather than beginning a
	 * fresh one. Used so the upload log can say "Resuming" instead of implying a restart
	 * (#273). The marker lives in the per-job upload_state, which is cleared when the
	 * upload completes, so a re-run starts fresh.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $state_option Upload-state option name (job-wide or destination-scoped, #272).
	 * @param string               $provider_id  Provider ID.
	 * @param array<string, mixed> $upload_state Current upload state (by reference; the marker is added on first start).
	 * @return bool True if the provider was already started (resuming); false on first start.
	 */
	private function provider_started_before( string $state_option, string $provider_id, array &$upload_state ): bool {
		$key = 'started_' . $provider_id;
		if ( isset( $upload_state[ $key ] ) ) {
			return true;
		}
		$upload_state[ $key ] = \time();
		OptionPersistence::persist_with_retry( $state_option, $upload_state, false );
		return false;
	}

	/**
	 * Size of one archive on disk, or 0 when it is gone (delete-local-after-upload can
	 * have removed it by the time a later slice reports totals).
	 *
	 * @since 1.33.0
	 *
	 * @param string $archive_path Absolute path to the archive.
	 * @return int Size in bytes.
	 */
	private function archive_size( string $archive_path ): int {
		if ( ! \file_exists( $archive_path ) ) {
			return 0;
		}
		$size = \filesize( $archive_path );
		return false === $size ? 0 : (int) $size;
	}

	/**
	 * Combined size of a set of archives.
	 *
	 * @since 1.33.0
	 *
	 * @param array<int, string> $archive_paths Absolute archive paths.
	 * @return int Total size in bytes.
	 */
	private function total_archive_size( array $archive_paths ): int {
		$total = 0;
		foreach ( $archive_paths as $archive_path ) {
			$total += $this->archive_size( (string) $archive_path );
		}
		return $total;
	}

	/**
	 * Build the user-actionable message for a quota pre-flight failure (#1130).
	 *
	 * When keep-count times the current backup's size exceeds the destination's total
	 * calls that out explicitly rather than letting the user believe a manual cleanup fixed
	 * it for good.
	 *
	 * @since 1.40.0
	 *
	 * @param string                       $provider_id         Destination ID.
	 * @param array<string, mixed>         $config              Destination config (for its display name/type).
	 * @param array{used: int, total: int} $quota             Quota as reported by the provider.
	 * @param int                          $needed_bytes        Bytes still pending upload to this destination.
	 * @param int                          $retention_count     Global retention keep-count setting.
	 * @param int                          $recent_backup_bytes Size of the current job's archive set, as a stand-in for "a recent backup".
	 * @param int                          $orphan_bytes        Bytes held by orphan groups a prune could reclaim (#1424); 0 when none or unknown.
	 * @return string
	 */
	private function build_quota_shortfall_message( string $provider_id, array $config, array $quota, int $needed_bytes, int $retention_count, int $recent_backup_bytes, int $orphan_bytes = 0 ): string {
		$free_bytes = \max( 0, $quota['total'] - $quota['used'] );
		$name       = (string) ( $config['name'] ?? '' );
		$label      = '' !== $name ? $name : (string) ( $config['type'] ?? $provider_id );

		$message = \sprintf(
			/* translators: 1: destination label, 2: free space at the destination, 3: bytes this upload still needs to send */
			\__( '%1$s has %2$s free but this backup still needs to send %3$s. Free space at the destination or reduce retention for this destination.', 'backupridge' ),
			$label,
			\size_format( $free_bytes, 1 ),
			\size_format( $needed_bytes, 1 )
		);

		// Say so once they are a material share of what's used, and point at the way out (#1424).
		if ( $orphan_bytes > 0 && $quota['used'] > 0 && ( $orphan_bytes * 100 ) >= ( $quota['used'] * self::ORPHAN_ADVISORY_MIN_PERCENT ) ) {
			$message .= ' ' . \sprintf(
				/* translators: 1: bytes held by orphaned backup files, 2: bytes used at the destination */
				\__( 'About %1$s of the %2$s used here is leftover backup files this site no longer tracks, and retention cannot remove them. In Storage, choose "Find backups in this storage", then delete the leftovers to reclaim that space.', 'backupridge' ),
				\size_format( $orphan_bytes, 1 ),
				\size_format( $quota['used'], 1 )
			);
		}

		if ( $retention_count > 0 && $recent_backup_bytes > 0 && ( $retention_count * $recent_backup_bytes ) > $quota['total'] ) {
			$message .= ' ' . \sprintf(
				/* translators: 1: retention keep-count, 2: bytes that many backups need, 3: destination's total quota */
				\__( 'This is structural, not one-off: keeping %1$d backups here needs about %2$s, more than the %3$s this destination has in total, so freeing space by hand will only last until the next run. Lower the retention count for this destination or move it to storage with more room.', 'backupridge' ),
				$retention_count,
				\size_format( $retention_count * $recent_backup_bytes, 1 ),
				\size_format( $quota['total'], 1 )
			);
		}

		return $message;
	}

	/**
	 * Bytes and parts already committed across every destination for this job, derived
	 * from each destination's persisted completed-parts checkpoint (#1064).
	 *
	 * This is the "already done" baseline the upload phase's cumulative progress model is
	 * built from. Deriving it fresh from the same completed_* checkpoint entries
	 * upload_all() already uses to decide what to skip -- rather than accumulating it in a
	 * separate running counter alongside that logic -- makes it correct by construction
	 * for a first attempt, a retry of a failed part, and a fresh resumption segment alike,
	 * with no add/subtract bookkeeping that could drift out of sync with the checkpoint.
	 *
	 * @since 1.0.0
	 *
	 * Also builds the same baseline broken out per destination (#1082): with more than one
	 * destination configured, the flattened bytes/parts pair cannot say which destinations
	 * have finished, which is in flight, or which has failed -- the field run behind #1077
	 * had a `610/620` row that actually meant "4 of 5 destinations done, 115 of 124 parts
	 * into the fifth" and the UI never said so. Every field this loop needs (completed_*,
	 * failed_*, started_* per destination) is already in upload_state, so the breakdown is
	 * re-derived fresh here rather than accumulated separately -- keeping the same
	 * resumption-safe property as the flattened sum: correct by construction whether this
	 * is a first attempt, a retry, or a fresh resumption segment, with nothing that could
	 * drift out of sync with the checkpoint.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>                  $archive_paths Archive part file paths (same set for every destination).
	 * @param array<int, string>                  $destinations  Attemptable destination provider IDs (#1082).
	 * @param array<string, mixed>                $upload_state  Current upload_state option contents.
	 * @param array<string, array<string, mixed>> $providers     Provider configs keyed by ID, for label/type (#1082).
	 * @return array{bytes: int, parts: int, by_provider: array<string, array<string, mixed>>}
	 */
	private function committed_upload_progress( array $archive_paths, array $destinations, array $upload_state, array $providers = [] ): array {
		$sizes = [];
		foreach ( $archive_paths as $archive_path ) {
			$sizes[ $archive_path ] = $this->archive_size( (string) $archive_path );
		}
		$archive_total_bytes = array_sum( $sizes );
		$archive_part_count  = count( $archive_paths );

		$bytes       = 0;
		$parts       = 0;
		$by_provider = [];
		foreach ( $destinations as $provider_id ) {
			$completed      = (array) ( $upload_state[ 'completed_' . $provider_id ] ?? [] );
			$provider_bytes = 0;
			foreach ( $completed as $archive_path ) {
				$provider_bytes += $sizes[ $archive_path ] ?? 0;
			}
			$parts_done = count( $completed );
			$bytes     += $provider_bytes;
			$parts     += $parts_done;

			$error      = $upload_state[ 'failed_' . $provider_id ] ?? null;
			$started_at = (int) ( $upload_state[ 'started_' . $provider_id ] ?? 0 );

			if ( null !== $error ) {
				$state = 'failed';
			} elseif ( $archive_part_count > 0 && $parts_done >= $archive_part_count ) {
				$state = 'complete';
			} elseif ( $started_at > 0 ) {
				$state = 'active';
			} else {
				$state = 'pending';
			}

			$config = $providers[ $provider_id ] ?? ( 'local' === $provider_id ? [ 'type' => 'local' ] : [] );
			$name   = is_string( $config['name'] ?? null ) ? \trim( (string) $config['name'] ) : '';
			$type   = (string) ( $config['type'] ?? '' );
			$label  = '' !== $name ? $name : ( '' !== $type ? $type : $provider_id );

			// Simple average, not a rolling rate -- good enough to tell "this one is
			// crawling" from the breakdown without duplicating the phase's rolling-window
			// throughput machinery (#1078/#1079) per destination.
			$elapsed = ( 'active' === $state && $started_at > 0 ) ? max( 1, \time() - $started_at ) : 0;

			$by_provider[ $provider_id ] = [
				'id'               => $provider_id,
				'label'            => $label,
				'type'             => $type,
				'state'            => $state,
				'parts_done'       => $parts_done,
				'parts_total'      => $archive_part_count,
				'bytes_done'       => $provider_bytes,
				'bytes_total'      => $archive_total_bytes,
				'started_at'       => $started_at > 0 ? $started_at : null,
				'bytes_per_second' => $elapsed > 0 ? (int) round( $provider_bytes / $elapsed ) : null,
				'error'            => null !== $error ? (string) $error : null,
			];
		}

		return [
			'bytes'       => $bytes,
			'parts'       => $parts,
			'by_provider' => $by_provider,
		];
	}

	/**
	 * Build a destination's failure message from the parts that failed in one attempt (#600).
	 *
	 * Leads with the count that answers the question a reader actually has -- how much of this
	 * backup is offsite -- then names a sample of the failed parts and the first underlying
	 * error. The old message quoted a single part name with no denominator, so "Failed to
	 * complete multipart upload for: ..._001.zip" read identically whether 19 of 20 parts had
	 * landed or none had.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, string> $part_failures Basename => error message.
	 * @param int                   $uploaded      Parts uploaded so far for this destination.
	 * @param int                   $total         Total parts in the job.
	 * @return string
	 */
	private function format_part_failure_message( array $part_failures, int $uploaded, int $total ): string {
		$names = \array_keys( $part_failures );
		$shown = \array_slice( $names, 0, self::FAILURE_MESSAGE_PART_SAMPLE );
		$list  = \implode( ', ', $shown );
		if ( count( $names ) > count( $shown ) ) {
			$list .= \sprintf(
				/* translators: %d: number of further failed archive parts not listed by name */
				\__( ' and %d more', 'backupridge' ),
				count( $names ) - count( $shown )
			);
		}

		return \sprintf(
			/* translators: 1: parts uploaded, 2: total parts, 3: comma-separated failed part names, 4: first underlying error message */
			\__( '%1$d of %2$d parts uploaded; failed parts: %3$s (%4$s)', 'backupridge' ),
			$uploaded,
			$total,
			$list,
			(string) \reset( $part_failures )
		);
	}

	/**
	 * Abort any live multipart uploads a provider holds for a job, then clear those
	 * checkpoint entries from upload_state.
	 *
	 * Shared by two callers: the top of a provider retry (aborting the *previous* attempt's
	 * partial upload before starting a new one) and terminal retry exhaustion (aborting the
	 * *final* attempt's partial upload, since no future retry will ever reach the top-of-retry
	 * cleanup once the provider is marked failed). Without both call sites, one of the two
	 * multipart uploads for a failing provider always dangles (#428).
	 *
	 * Each abort is isolated in its own try/catch so one provider failure (revoked
	 * credentials, network error) cannot block cleanup of the remaining archives or bubble up
	 * into the caller.
	 *
	 * @since 1.30.0
	 *
	 * @param string                  $job_id       Job ID.
	 * @param string                  $provider_id  Provider ID (destination key); must match the
	 *                                              provider_key ChunkedUploader was given so the
	 *                                              checkpoint key hash matches.
	 * @param AbstractProvider        $provider     Provider instance to abort against.
	 * @param array<string, mixed>    $job          Job data (used for its 'archives' list).
	 * @param array<int, string>|null $limit_to     Optional. Restrict the abort to these archive
	 *                                              paths. Callers pass the parts still outstanding
	 *                                              so a part that already uploaded keeps its
	 *                                              checkpoint state and is not re-sent (#600).
	 *                                              Null aborts every archive in the job.
	 * @param string                  $state_option Optional. Upload-state option name to operate on. Empty
	 *                                              (default) = the shared per-job option; a parallel worker
	 *                                              passes its destination-scoped option (#272).
	 * @return void
	 */
	private function abort_provider_upload_checkpoints( string $job_id, string $provider_id, AbstractProvider $provider, array $job, ?array $limit_to = null, string $state_option = '' ): void {
		$state_option = '' !== $state_option ? $state_option : UploadState::option_name( $job_id );
		if ( ! ( $provider instanceof \BackupRidge\Contracts\MultipartUploadInterface ) ) {
			return;
		}

		$state = \get_option( $state_option, [] );
		if ( ! is_array( $state ) || empty( $state ) ) {
			return;
		}

		$targets = null === $limit_to ? (array) ( $job['archives'] ?? [] ) : $limit_to;

		$changed = false;
		foreach ( $targets as $arch_path ) {
			$remote_key = $provider->get_remote_path( \basename( (string) $arch_path ) );
			// Must match ChunkedUploader's destination-scoped checkpoint key.
			$cp_key = 'upload_' . \md5( $provider_id . '|' . $remote_key );
			if ( ! isset( $state[ $cp_key ] ) || ! is_array( $state[ $cp_key ] ) ) {
				continue;
			}
			$entry = $state[ $cp_key ];

			// Skip an entry that is mid-backoff on a multipart completion retry (#1041): every
			// part is already at the provider and the checkpoint is deliberately being kept so
			// the next resumption slice retries only the completion call. This method previously
			// ran unconditionally before every in-slice retry attempt, so it would abort the
			// upload and force a full re-upload of every chunk on the very next attempt --
			// exactly the cost #1041 removes.
			$completion_retry_at = (int) ( $entry['completion_next_retry_at'] ?? 0 );
			if ( $completion_retry_at > \time() ) {
				continue;
			}

			if ( isset( $entry['upload_id'] ) && \is_string( $entry['upload_id'] ) && '' !== $entry['upload_id'] ) {
				try {
					$provider->abort_multipart_upload( $remote_key, $entry['upload_id'] );
				} catch ( \Throwable $abort_ex ) {
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager abort_provider_upload_checkpoints: provider %s abort multipart failed: %s',
								$provider_id,
								$abort_ex->getMessage()
							)
						);
					}
				}
			}
			unset( $state[ $cp_key ] );
			$changed = true;
		}

		if ( ! $changed ) {
			return;
		}

		if ( empty( $state ) ) {
			\delete_option( $state_option );
		} else {
			OptionPersistence::persist_with_retry( $state_option, $state, false );
		}
	}

	/**
	 * Enumerate all `backupridge_upload_state_*` option names.
	 *
	 * Uses a direct `wp_options` prefix scan (no WP API equivalent exists for this) when a
	 * real $wpdb is available, falling back to {@see \OptionsStore::get_keys_with_prefix()}
	 * in the unit-test environment where no database is present — mirrors
	 * {@see \BackupRidge\Core\TaskManager::get_active_jobs_updated_within()}.
	 *
	 * Returns null when neither is available, so callers can fail closed rather than assume
	 * there is nothing to do.
	 *
	 * @since 1.30.0
	 *
	 * @return array<int, string>|null Option names, or null if they could not be safely enumerated.
	 */
	private function list_upload_state_option_names(): ?array {
		global $wpdb;

		if ( isset( $wpdb ) && $wpdb && \method_exists( $wpdb, 'get_results' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prefix scan on wp_options has no WP API equivalent.
			$results = $wpdb->get_results(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'backupridge_upload_state_%'",
				ARRAY_A
			);
			if ( ! is_array( $results ) ) {
				return null; // Fail closed: the query errored, don't guess.
			}
			$names = [];
			foreach ( $results as $row ) {
				if ( is_array( $row ) && isset( $row['option_name'] ) ) {
					$names[] = (string) $row['option_name'];
				}
			}
			return $names;
		}

		if ( class_exists( 'OptionsStore' ) && method_exists( 'OptionsStore', 'get_keys_with_prefix' ) ) {
			return \OptionsStore::get_keys_with_prefix( 'backupridge_upload_state_' );
		}

		return null; // Fail closed: no safe way to enumerate.
	}

	/**
	 * Abort every live multipart upload_id recorded in a job's upload_state, resolving each
	 * entry's provider from its stored `provider_key` against the currently configured
	 * providers. Does not modify or delete the option — callers own that.
	 *
	 * Used both by {@see abort_job_upload_state()} (called before TaskManager deletes the
	 * option outright) and {@see abort_and_delete_orphaned_upload_state()} (reaper, which
	 * deletes the option itself afterward).
	 *
	 * @since 1.30.0
	 *
	 * @param string               $job_id       Job ID (for logging only).
	 * @param array<string, mixed> $upload_state Upload state as loaded from the option.
	 * @return void
	 */
	private function abort_all_upload_ids_in_state( string $job_id, array $upload_state ): void {
		$providers = $this->get_configured_providers();

		foreach ( $upload_state as $cp_key => $entry ) {
			if ( ! is_string( $cp_key ) || 0 !== strpos( $cp_key, 'upload_' ) || ! is_array( $entry ) ) {
				continue;
			}
			$upload_id    = $entry['upload_id'] ?? null;
			$remote_path  = $entry['remote_path'] ?? null;
			$provider_key = is_string( $entry['provider_key'] ?? null ) ? $entry['provider_key'] : '';
			if ( ! is_string( $upload_id ) || '' === $upload_id || ! is_string( $remote_path ) || '' === $remote_path ) {
				continue;
			}

			$config = $providers[ $provider_key ] ?? null;
			if ( null === $config ) {
				// Provider no longer configured; credentials unavailable, cannot abort.
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'StorageManager: job %s provider %s no longer configured; cannot abort upload_id %s.',
							$job_id,
							$provider_key,
							$upload_id
						)
					);
				}
				continue;
			}

			try {
				$provider = $this->instantiate_provider( $config, (string) $provider_key );
				if ( $provider instanceof \BackupRidge\Contracts\MultipartUploadInterface ) {
					$provider->abort_multipart_upload( $remote_path, $upload_id );
				}
			} catch ( \Throwable $e ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'StorageManager: job %s provider %s abort failed: %s',
							$job_id,
							$provider_key,
							$e->getMessage()
						)
					);
				}
			}
		}
	}

	/**
	 * Abort any live multipart uploads recorded in a job's upload_state before the option is
	 * deleted. Intended as the callback for `backupridge_job_upload_state_deleting`, fired by
	 * {@see \BackupRidge\Core\TaskManager::delete_job()} immediately before it removes the
	 * option — once gone, any upload_id it held becomes permanently unabortable (#428).
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id Job ID whose upload_state is about to be deleted.
	 * @return void
	 */
	public function abort_job_upload_state( string $job_id ): void {
		// A parallel run (#272) keeps one scoped option per destination alongside (or instead of)
		// the shared one, so every option belonging to this job has to be walked — an upload_id
		// left in a scoped option would become unabortable the moment the options are deleted.
		foreach ( $this->list_job_upload_state_option_names( $job_id ) as $option_name ) {
			$upload_state = \get_option( $option_name, [] );
			if ( ! is_array( $upload_state ) || empty( $upload_state ) ) {
				continue;
			}

			$this->abort_all_upload_ids_in_state( $job_id, $upload_state );
		}
	}

	/**
	 * Every upload-state option name belonging to one job: the shared option plus any
	 * destination-scoped worker options (#272).
	 *
	 * @since 1.33.0
	 *
	 * @param string $job_id Job ID.
	 * @return string[] Option names (the shared one first).
	 */
	private function list_job_upload_state_option_names( string $job_id ): array {
		$names  = [ UploadState::option_name( $job_id ) ];
		$all    = $this->list_upload_state_option_names();
		$prefix = UploadState::option_name( $job_id ) . UploadState::SCOPE_SEPARATOR;

		foreach ( (array) $all as $option_name ) {
			if ( is_string( $option_name ) && 0 === strpos( $option_name, $prefix ) ) {
				$names[] = $option_name;
			}
		}

		return $names;
	}

	/**
	 * Abort any live multipart uploads recorded in an abandoned job's upload_state (the job
	 * record is already gone), then delete the option.
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id      Job ID (already confirmed to have no surviving job record).
	 * @param string $option_name Full option name (`backupridge_upload_state_{job_id}`).
	 * @return void
	 */
	private function abort_and_delete_orphaned_upload_state( string $job_id, string $option_name ): void {
		$upload_state = \get_option( $option_name, [] );
		if ( ! is_array( $upload_state ) ) {
			\delete_option( $option_name );
			return;
		}

		$this->abort_all_upload_ids_in_state( $job_id, $upload_state );

		\delete_option( $option_name );
	}

	/**
	 * Reap abandoned upload_state options: options whose job no longer has a surviving job
	 * record (deleted directly, purged before this cleanup existed, etc.) but still hold a
	 * live multipart upload_id. Aborts each upload against its still-configured provider, then
	 * deletes the option.
	 *
	 * Fails closed: if the set of upload_state options or the job list cannot be resolved, no
	 * option is touched at all — this never guesses which options are safe to delete (#428).
	 * Intended to run periodically from `backupridge_cleanup`.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function reap_abandoned_uploads(): void {
		$names = $this->list_upload_state_option_names();
		if ( null === $names || empty( $names ) ) {
			return;
		}

		if ( ! class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return;
		}

		$task_manager = new \BackupRidge\Core\TaskManager();
		try {
			$result = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return; // Fail closed: cannot confirm which jobs still exist.
		}

		$jobs             = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$existing_job_ids = [];
		foreach ( $jobs as $job ) {
			if ( is_array( $job ) && isset( $job['id'] ) ) {
				$existing_job_ids[ (string) $job['id'] ] = true;
			}
		}

		$prefix = 'backupridge_upload_state_';
		foreach ( $names as $option_name ) {
			if ( ! is_string( $option_name ) || 0 !== strpos( $option_name, $prefix ) ) {
				continue;
			}
			$job_id = substr( $option_name, strlen( $prefix ) );
			// Destination-scoped options (#272) carry "<job_id>__<destination>"; the job id is the
			// part before the separator. Without this the scoped options of a *running* job look
			// like they belong to a job that does not exist, and the reaper aborts live multipart
			// uploads out from under it.
			$separator_at = strpos( $job_id, UploadState::SCOPE_SEPARATOR );
			if ( false !== $separator_at ) {
				$job_id = substr( $job_id, 0, $separator_at );
			}
			if ( '' === $job_id || isset( $existing_job_ids[ $job_id ] ) ) {
				continue; // Job still exists; not abandoned.
			}

			$this->abort_and_delete_orphaned_upload_state( $job_id, $option_name );
		}
	}

	/**
	 * Abort any live multipart uploads a specific provider holds across every job's
	 * upload_state, then strip that provider's keys (`upload_*`, `completed_*`, `failed_*`,
	 * `started_*`) from each job.
	 *
	 * Called when a storage provider is deleted, with $provider_config captured *before* the
	 * provider is removed from settings — once it is gone, any live upload_id it holds
	 * becomes permanently unabortable (no credentials left to call the API with) (#428).
	 *
	 * @since 1.30.0
	 *
	 * @param string               $provider_id     Provider ID being removed.
	 * @param array<string, mixed> $provider_config  Provider configuration, captured before deletion.
	 * @return void
	 */
	public function abort_and_strip_provider_from_all_jobs( string $provider_id, array $provider_config ): void {
		$names = $this->list_upload_state_option_names();
		if ( null === $names || empty( $names ) ) {
			return;
		}

		$provider = null;
		try {
			$provider = $this->instantiate_provider( $provider_config );
		} catch ( \Throwable $e ) {
			$provider = null; // Keys are still stripped below even when we can't abort.
		}

		foreach ( $names as $option_name ) {
			if ( ! is_string( $option_name ) ) {
				continue;
			}
			$upload_state = \get_option( $option_name, [] );
			if ( ! is_array( $upload_state ) || empty( $upload_state ) ) {
				continue;
			}

			$changed        = false;
			$provider_marks = [ 'completed_' . $provider_id, 'failed_' . $provider_id, 'started_' . $provider_id ];
			foreach ( $upload_state as $key => $entry ) {
				if ( ! is_string( $key ) ) {
					continue;
				}
				if ( in_array( $key, $provider_marks, true ) ) {
					unset( $upload_state[ $key ] );
					$changed = true;
					continue;
				}
				if ( 0 !== strpos( $key, 'upload_' ) || ! is_array( $entry ) ) {
					continue;
				}
				if ( ( $entry['provider_key'] ?? '' ) !== $provider_id ) {
					continue;
				}

				$upload_id   = $entry['upload_id'] ?? null;
				$remote_path = $entry['remote_path'] ?? null;
				if ( null !== $provider && $provider instanceof \BackupRidge\Contracts\MultipartUploadInterface
					&& is_string( $upload_id ) && '' !== $upload_id
					&& is_string( $remote_path ) && '' !== $remote_path
				) {
					try {
						$provider->abort_multipart_upload( $remote_path, $upload_id );
					} catch ( \Throwable $e ) {
						// Best-effort; the entry is still stripped below so it doesn't linger
						// pointing at a now-unreachable upload_id.
						unset( $e );
					}
				}
				unset( $upload_state[ $key ] );
				$changed = true;
			}

			if ( ! $changed ) {
				continue;
			}

			if ( empty( $upload_state ) ) {
				\delete_option( $option_name );
			} else {
				OptionPersistence::persist_with_retry( $option_name, $upload_state, false );
			}
		}
	}

	/**
	 * Update a provider's status in settings (e.g. available, unavailable).
	 *
	 * Reads the whole settings option, edits one nested field, and writes the whole thing
	 * back. Guarded by a short, non-blocking lock (#658) so two callers of this method
	 * cannot lose one another's edit — most acutely when two parallel destination uploads
	 * (#272) each report their own provider's status at the same instant. When the lock is
	 * already held, this call is skipped rather than racing it: the field is advisory
	 * (cosmetic admin-UI availability marker) and gets refreshed on the next test or upload
	 * attempt for this provider. This does not protect against a concurrent settings save
	 * (e.g. the admin Save button) clobbering or being clobbered by this write — that window
	 * remains open.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_id Provider ID.
	 * @param string $status      Status value (e.g. 'available', 'unavailable', 'not_tested').
	 * @return void
	 */
	public function mark_provider_status( string $provider_id, string $status ): void {
		$this->update_configured_provider(
			$provider_id,
			static function ( array $entry ) use ( $status ): array {
				$entry['status'] = $status;
				// A destination that works again no longer needs reconnecting (#1524).
				if ( 'available' === $status ) {
					unset( $entry['needs_reconnect'] );
				}
				return $entry;
			}
		);
	}

	/**
	 * Read-modify-write one configured destination under the storage-settings lock.
	 *
	 * Every write that changes a single destination's entry in place (status marks, a rotated
	 * OAuth refresh token, #1524) goes through here, so they cannot lose one another's edit.
	 * The settings are read fresh from the database inside the lock: a long-running upload
	 * worker's request-local copy can be minutes old, and writing it back would undo a
	 * refresh token another process saved in the meantime.
	 *
	 * @since 1.49.1
	 *
	 * @param string   $provider_id  Provider ID.
	 * @param callable $mutate       Receives the stored entry (array), returns the new entry, or
	 *                               null to leave it unchanged.
	 * @param int      $wait_seconds How long to wait for the lock; 0 skips the write when another
	 *                               process holds it.
	 * @return bool True when the entry was written.
	 */
	public function update_configured_provider( string $provider_id, callable $mutate, int $wait_seconds = 0 ): bool {
		$lock_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
		if ( '' === $lock_dir ) {
			return false;
		}
		$lock_dir .= '/locks';
		if ( \function_exists( 'wp_mkdir_p' ) ) {
			\wp_mkdir_p( $lock_dir );
		}

		$lock     = new \BackupRidge\Utils\LockManager( $lock_dir );
		$deadline = \microtime( true ) + \max( 0, $wait_seconds );
		while ( ! $lock->acquire( self::PROVIDER_STATUS_LOCK_ID, 5 ) ) {
			if ( \microtime( true ) >= $deadline ) {
				return false;
			}
			\usleep( 100000 );
		}
		try {
			// The row itself, not get_option(): an autoloaded row is served from the alloptions
			// cache this process loaded at request start (#1524 review).
			$settings = OptionPersistence::read_row_fresh( 'backupridge_settings', [] );
			if ( ! \is_array( $settings ) || ! isset( $settings['storage_providers'][ $provider_id ] ) || ! \is_array( $settings['storage_providers'][ $provider_id ] ) ) {
				return false;
			}
			$updated = $mutate( $settings['storage_providers'][ $provider_id ] );
			if ( ! \is_array( $updated ) ) {
				return false;
			}
			$settings['storage_providers'][ $provider_id ] = $updated;
			// update_option() without an autoload argument leaves the row's flag as it is
			OptionPersistence::persist_with_retry(
				'backupridge_settings',
				$settings,
				false,
				6,
				150,
				static function ( string $option, $value ): bool {
					return \update_option( $option, $value );
				}
			);
			return true;
		} finally {
			// Keep the lock file: unlinking it lets a process that opened the old inode and a
			// process that creates a new one both hold "the" lock at once.
			$lock->release( self::PROVIDER_STATUS_LOCK_ID, true );
		}
	}

	/**
	 * Run connection tests for all configured storage providers and update their status.
	 *
	 * Scheduled to run periodically (e.g. twicedaily). Marks providers as available
	 * or unavailable based on test result.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_scheduled_connection_checks(): void {
		$providers = $this->get_configured_providers();
		foreach ( array_keys( $providers ) as $provider_id ) {
			$config = $providers[ $provider_id ];
			if ( ! ( $config['enabled'] ?? true ) ) {
				continue;
			}
			$result = $this->test_provider_connection( $config );
			$this->mark_provider_status( $provider_id, $result['success'] ? 'available' : 'unavailable' );
		}
	}

	/**
	 * Re-key upload failures by human-readable destination label (#597).
	 *
	 * `upload_failures` is keyed by provider id, which for configured cloud destinations
	 * is a UUID — useless in a log line, an email, or a status panel a site owner has to
	 * act on. Resolve each id to its configured name (falling back to the provider type,
	 * then the raw id) so "which destination missed out" is answerable without opening
	 * Settings.
	 *
	 * @since 1.33.0
	 *
	 * @param array<string, mixed> $upload_failures Failure messages keyed by provider id.
	 * @param array<string, mixed> $providers       storage_providers config keyed by provider id.
	 * @return array<string, string> Failure messages keyed by destination label.
	 */
	public static function describe_upload_failures( array $upload_failures, array $providers ): array {
		$described = [];
		foreach ( $upload_failures as $provider_id => $message ) {
			$config = \is_array( $providers[ $provider_id ] ?? null ) ? $providers[ $provider_id ] : [];
			$label  = \trim( (string) ( $config['name'] ?? '' ) );
			if ( '' === $label ) {
				$label = \trim( (string) ( $config['type'] ?? '' ) );
			}
			if ( '' === $label ) {
				$label = (string) $provider_id;
			}
			// Two destinations can share a name; keep both rather than silently collapsing.
			if ( isset( $described[ $label ] ) ) {
				$label .= ' (' . $provider_id . ')';
			}
			$described[ $label ] = (string) $message;
		}

		return $described;
	}

	/**
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key.
	 * @return bool True when type is gdrive, dropbox, onedrive, or b2.
	 */
	public static function is_premium_cloud_provider_type( string $provider_type ): bool {
		return \in_array( $provider_type, self::PREMIUM_CLOUD_PROVIDER_TYPES, true );
	}

	/**
	 * Whether the provider uses OAuth2 sign-in (refresh token obtained via Connect flow).
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key.
	 * @return bool True for gdrive, dropbox, or onedrive.
	 */
	public static function is_oauth_provider_type( string $provider_type ): bool {
		return \in_array( $provider_type, self::OAUTH_PROVIDER_TYPES, true );
	}

	/**
	 * Whether OAuth provider config lacks a refresh token (user has not completed Connect).
	 *
	 * @since 1.0.0
	 *
	 * @param string              $provider_type Provider type key.
	 * @param array<string,mixed> $config        Decrypted provider config.
	 * @return bool True when OAuth type and refresh_token is empty.
	 */
	public static function oauth_config_missing_authorization( string $provider_type, array $config ): bool {
		if ( ! self::is_oauth_provider_type( $provider_type ) ) {
			return false;
		}
		$refresh = isset( $config['refresh_token'] ) ? \trim( (string) $config['refresh_token'] ) : '';
		return '' === $refresh;
	}

	/**
	 * User-facing error when an OAuth provider is saved or tested before Connect.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key (gdrive, dropbox, onedrive).
	 * @return string Translated error message.
	 */
	public static function get_missing_oauth_authorization_message( string $provider_type ): string {
		$connect_labels = [
			'gdrive'   => \__( 'Google', 'backupridge' ),
			'dropbox'  => \__( 'Dropbox', 'backupridge' ),
			'onedrive' => \__( 'Microsoft', 'backupridge' ),
		];
		$connect        = $connect_labels[ $provider_type ] ?? \__( 'your account', 'backupridge' );

		return \sprintf(
			/* translators: %s: provider name shown on the Connect button (e.g. Google, Dropbox). */
			\__( 'This provider is not connected yet. Click Connect with %s to sign in, then save or test the connection.', 'backupridge' ),
			$connect
		);
	}

	/**
	 * Whether FTP/SFTP can run on this PHP host (extension loaded).
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key from the request.
	 * @return bool True when required PHP extensions are present.
	 */
	public static function is_provider_type_host_available( string $provider_type ): bool {
		return StorageHostRequirements::is_provider_type_host_available( $provider_type );
	}

	/**
	 * User-facing error when FTP/SFTP is requested but PHP extensions are missing.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key (ftp or sftp).
	 * @return string Translated plain-text message for AJAX responses.
	 */
	public static function get_host_unavailable_message( string $provider_type ): string {
		return StorageHostRequirements::get_unavailable_message_plain( $provider_type );
	}

	/**
	 * User-facing error when a provider type is not in the active provider map.
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key from the request.
	 * @return string Translated error message.
	 */
	public static function get_invalid_provider_type_message( string $provider_type ): string {
		if ( ! self::is_provider_type_host_available( $provider_type ) ) {
			return self::get_host_unavailable_message( $provider_type );
		}

		if ( ! self::is_premium_cloud_provider_type( $provider_type ) ) {
			return \__( 'Invalid provider type.', 'backupridge' );
		}


		return \__(
			'This cloud storage provider requires BackupRidge Pro.',
			'backupridge'
		);
	}

	/**
	 * Whether a stored provider type is instantiable in this build.
	 *
	 * downgrade, and for unknown types (#1389, epic #1380).
	 *
	 * @since 1.45.3
	 *
	 * @param string $provider_type Provider type key.
	 * @return bool
	 */
	public static function is_provider_type_usable( string $provider_type ): bool {
		return '' !== $provider_type && isset( self::get_provider_map()[ $provider_type ] );
	}

	/**
	 * Split stored provider configs into ones this build can use and ones it cannot.
	 *
	 * The UI boundary uses this so a Pro-typed destination left behind by a downgrade is never
	 * offered as a selectable/checkable destination (#1389). Locked entries carry only what the
	 * "Requires Pro" card needs (name, type, message) — never credentials.
	 *
	 * @since 1.45.3
	 *
	 * @param array<string, mixed> $providers Stored `storage_providers` setting.
	 * @return array{usable: array<string, mixed>, locked: array<string, array{name: string, type: string, message: string}>}
	 */
	public static function partition_providers_by_type( array $providers ): array {
		$usable = [];
		$locked = [];
		foreach ( $providers as $provider_id => $config ) {
			$type = is_array( $config ) ? (string) ( $config['type'] ?? '' ) : '';
			if ( ! is_array( $config ) || self::is_provider_type_usable( $type ) ) {
				$usable[ $provider_id ] = $config;
				continue;
			}
			$name                   = isset( $config['name'] ) ? (string) $config['name'] : '';
			$locked[ $provider_id ] = [
				'name'    => '' !== $name ? $name : (string) $provider_id,
				'type'    => $type,
				'message' => self::get_invalid_provider_type_message( $type ),
			];
		}
		return [
			'usable' => $usable,
			'locked' => $locked,
		];
	}

	/**
	 *
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, class-string<AbstractProvider>> Type to class map.
	 */
	public static function get_provider_map(): array {
		$extra = apply_filters( 'backupridge_storage_provider_map', [] );
		return is_array( $extra ) ? array_merge( self::PROVIDER_MAP, $extra ) : self::PROVIDER_MAP;
	}
}
