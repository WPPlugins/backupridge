<?php
/**
 * File backup orchestrator
 *
 * Orchestrates file backup operations including scanning, archiving, and resumption.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Files;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Part file rename and temp cleanup require direct unlink/rename.

use BackupRidge\Archive\ArchiveManager;
use BackupRidge\Archive\PartPathNaming;
use BackupRidge\Contracts\ArchiveHandlerInterface;
use BackupRidge\Files\ExclusionManager;
use BackupRidge\Utils\ArchiveOperationEstimator;
use BackupRidge\Utils\BackupThrottle;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\ResumptionRequiredException;
use BackupRidge\Utils\MemoryManager;
use BackupRidge\Utils\KillForensics;
use BackupRidge\Progress\LogManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Utils\HostEnvironmentSnapshot;
use BackupRidge\Utils\HostPerformanceProfile;

/**
 * Orchestrates file backup operations
 *
 *
 * @since 1.0.0
 */
class FileBackup {

	/**
	 * File scanner instance
	 *
	 * @var FileScanner
	 */
	private FileScanner $scanner;

	/**
	 * Archive manager instance
	 *
	 * @var ArchiveManager
	 */
	private ArchiveManager $archive;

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
	 * Optional memory manager for low-memory resumption (null = no check).
	 *
	 * @var MemoryManager|null
	 */
	private $memory = null;

	/**
	 * Base exclusion manager for job-specific overrides via with_settings (null = use scanner default only).
	 *
	 * @var ExclusionManager|null
	 */
	private $exclusion_manager = null;

	/**
	 * Minimum interval in seconds between checkpoint option writes (throttle).
	 *
	 * @var int
	 */
	private const CHECKPOINT_THROTTLE_INTERVAL = 5;

	/**
	 * Consecutive HTTP requests with identical file-phase checkpoint fingerprint before failing the job.
	 *
	 * @var int
	 */
	private const CHECKPOINT_STALL_MAX = 10;

	/**
	 * Checkpoint key recording that the archive container has been opened.
	 *
	 * The `_zip` suffix is historical: the key used to be built from the job's
	 * archive_format, which is gone now that ZIP is the only format (#729). The
	 * literal is kept so a job checkpointed by an earlier version resumes cleanly.
	 *
	 * @var string
	 */
	private const CHECKPOINT_ARCHIVE_OPEN = 'archive_open_zip';

	/**
	 * Checkpoint key recording the current archive part number.
	 *
	 * @var string
	 */
	private const CHECKPOINT_ARCHIVE_PART = 'archive_part_zip';

	/**
	 * Checkpoint key set in rolling (low-disk) mode once the finalize close has run:
	 * the last part's number and the metadata entry names the close added (#1533).
	 *
	 * The close fires the part-finished hook, whose upload can hand off or be killed.
	 * The next slice must then finish that part and the final check, not open a new
	 * part and add the manifest a second time.
	 *
	 * @var string
	 */
	private const CHECKPOINT_ROLLING_FINAL_CLOSE = 'rolling_final_close';

	/**
	 * Minimum fractional difference between the currently active archive part-size
	 * cap and a mid-job recomputed one for the recompute to actually be applied
	 * (#665). Damps a recompute that would land on essentially the same value as
	 * what is already active from replacing it (and logging a no-op change) purely
	 * because of estimate noise.
	 *
	 * @var float
	 */
	private const MID_JOB_CAP_CHANGE_MARGIN = 0.1;

	/**
	 * How many replaced-entry names to keep for the verification log line (#735).
	 *
	 * Enough to show the operator what a killed slice re-archived without letting a
	 * pathological run write thousands of paths into the checkpoint option (which is
	 * persisted on every hand-off) or into a single log line.
	 *
	 * @var int
	 */
	private const REPLACED_ENTRY_NAME_SAMPLE = 10;

	/**
	 * Last time checkpoint option was persisted (microtime).
	 *
	 * @var float
	 */
	private $last_checkpoint_persist_time = 0.0;

	/**
	 * The identity manifest whose size persist_checkpoints() stamps into every
	 * checkpoint write (#1482): the component currently being archived, or null.
	 *
	 * @var array{path: string, key: string}|null
	 */
	private $identity_manifest_tracking = null;

	/**
	 * Cumulative adds that replaced an entry the open archive part already held,
	 * rather than creating a new one (#735).
	 *
	 * A resumption after a slice that was killed mid-close re-archives files the dead
	 * slice had already written. Re-adding a name the part already holds succeeds and
	 * is counted as an added file, but the writer replaces the existing entry instead
	 * of appending a second one, so the archive's entry count does not move. Left
	 * untracked, each such collapse makes the finalized archive look one entry short
	 * of what was tracked as added -- which is how a complete, restorable backup was
	 * failed at 100% over a single re-archived file. Carried across slices in the
	 * checkpoint so the correction survives the resumption that caused it.
	 *
	 * @var int
	 */
	private int $entries_replaced_total = 0;

	/**
	 * Bounded sample of the archive-entry names counted in $entries_replaced_total,
	 * so the verification log can name what was re-archived instead of reporting a
	 * bare count the operator cannot act on (#735).
	 *
	 * @var array<int, string>
	 */
	private array $replaced_entry_names = [];

	/**
	 * Whether this job pinned the configured part size, bypassing every derived
	 * part-size objective (#692): the slice-top cap derivation, the #665 mid-job
	 * recompute, and the #580 marginal-throughput rotation. Benchmark-only — set
	 * via the archive_part_size_pinned settings-snapshot key that WP-CLI
	 * benchmark-start's --pin-part-size writes, never from the admin UI. Exists so
	 * the #692 part-size-vs-wall-clock sweep measures the part size it asked for:
	 * without it, any host with a measured close throughput collapses every run to
	 * the same effective cap and the sweep variable is inert. The budget-driven
	 * slice hand-offs stay active — pinning fixes the part size, not slice safety.
	 *
	 * @var bool
	 */
	private $part_size_pinned = false;

	/**
	 * A slice hand-off raised inside a part close, held until the caller has saved its
	 * checkpoint (#1531).
	 *
	 * In rolling (low-disk) mode a close fires backupridge_archive_part_finished, and
	 * RollingUploadCoordinator uploads the part from inside that hook. When the slice is
	 * out of time, the upload yields by throwing ResumptionRequiredException (after
	 * schedule_resumption() has already run). Unwinding straight out of the close skipped
	 * the caller's checkpoint, so the next slice re-archived the batch into a new part,
	 * and on every timed hand-off the remote gained a part. The closes catch it here
	 * instead; callers persist, then rethrow it via rethrow_deferred_yield() or
	 * hand_off(), and never schedule a second resumption for the same slice.
	 *
	 * @var ResumptionRequiredException|null
	 */
	private $deferred_yield = null;

	/**
	 * Component root directory mapping
	 *
	 * Maps component keys to WordPress functions/constants.
	 *
	 * @var array<string, string>
	 */
	private const COMPONENT_ROOTS = [
		'themes'           => 'get_theme_root',
		'plugins'          => 'WP_PLUGIN_DIR',
		'uploads'          => 'wp_upload_dir',
		'wp_content_other' => 'WP_CONTENT_DIR',
		'wp_core'          => 'ABSPATH',
	];

	/**
	 * Components whose root directory is commonly absent on a normal WordPress site
	 * (e.g. mu-plugins). A missing root for these is expected, so it is logged at info
	 * rather than ERROR — it is not a failed selection (#271).
	 *
	 * @var string[]
	 */
	private const OPTIONAL_COMPONENTS = [ 'mu_plugins' ];

	/**
	 * Clock used to rate-limit database embed reports across requests.
	 *
	 * @var \Closure(): float
	 */
	private \Closure $embed_clock;

	/**
	 * Constructor
	 *
	 * @param FileScanner           $scanner    File scanner instance.
	 * @param ArchiveManager        $archive    Archive manager instance.
	 * @param ResumptionManager     $resumption Resumption manager instance.
	 * @param StatusManager         $status     Status manager instance.
	 * @param MemoryManager|null    $memory             Optional. When set, backup stops and reschedules if memory is low (avoids OOM).
	 * @param ExclusionManager|null $exclusion_manager  Optional. When set, job settings_snapshot is used for exclusion overrides during scan.
	 * @param \Closure|null         $embed_clock        Optional. Clock returning seconds as a float.
	 */
	public function __construct(
		FileScanner $scanner,
		ArchiveManager $archive,
		ResumptionManager $resumption,
		StatusManager $status,
		MemoryManager $memory = null,
		ExclusionManager $exclusion_manager = null,
		?\Closure $embed_clock = null
	) {
		$this->scanner           = $scanner;
		$this->archive           = $archive;
		$this->resumption        = $resumption;
		$this->status            = $status;
		$this->memory            = $memory;
		$this->exclusion_manager = $exclusion_manager;
		$this->embed_clock       = $embed_clock ?? static fn(): float => \microtime( true );
	}

	/**
	 * Back up all file components specified in the Job
	 *
	 * @param array<string, mixed> $job         Job configuration array.
	 * @param callable|null        $abort_check Optional. Callable(): bool; when true, persist checkpoints and throw BackupAbortedException.
	 * @return array<int, string> Archive file paths (empty if no file components).
	 * @throws \BackupRidge\Utils\BackupAbortedException When abort is requested via $abort_check.
	 * @throws \RuntimeException When backup stalls without checkpoint progress.
	 */
	public function backup( array $job, ?callable $abort_check = null ): array {
		$this->deferred_yield  = null;
		$settings              = $job['settings_snapshot'] ?? get_option( 'backupridge_settings', [] );
		$batch_size            = (int) ( $settings['file_batch_size'] ?? 200 );
		$configured_batch_size = $batch_size;
		$batch_size_bound_by   = null;
		// Auto-tune: use observed throughput from last run (capped by configured batch size).
		$auto = get_option( 'backupridge_auto_tune', [] );
		if ( ! empty( $auto['last_slice_files'] ) && $auto['last_slice_files'] > 0 ) {
			$suggested = (int) ceil( $auto['last_slice_files'] * 1.5 );
			$narrowed  = min( $batch_size, max( 200, $suggested ) );
			if ( $narrowed < $batch_size ) {
				$batch_size_bound_by = 'measured_io';
			}
			$batch_size = $narrowed;
		}
		// Cap batch size when memory is already low (reduces peak usage and OOM risk).
		if ( null !== $this->memory ) {
			$before_memory_cap = $batch_size;
			$batch_size        = $this->memory->suggest_batch_size( $batch_size, 512 );
			if ( $batch_size < $before_memory_cap ) {
				$batch_size_bound_by = 'available_memory';
			}
		}
		$job_id                             = $job['id'] ?? '';
		$checkpoints                        = get_option( 'backupridge_checkpoints_' . $job_id, [] );
		$this->last_checkpoint_persist_time = 0.0;
		$this->identity_manifest_tracking   = null;

		// Record which constraint narrowed each tuning knob below its configured value, so a
		// slow-host bundle can answer "why did this host use N-file batches" without
		// reconstructing the narrowing chain by hand across call sites (#640). Only knobs that
		// actually differ from the configured value are recorded; carried forward across slices
		// via checkpoints since a later slice's narrowing must not erase an earlier one's.
		$effective_limits_before = \is_array( $checkpoints['effective_limits'] ?? null ) ? $checkpoints['effective_limits'] : [];
		$effective_limits        = $effective_limits_before;
		if ( $batch_size !== $configured_batch_size ) {
			$effective_limits['file_batch_size'] = [
				'configured' => $configured_batch_size,
				'effective'  => $batch_size,
				'bound_by'   => $batch_size_bound_by ?? 'measured_io',
			];
		}

		$components   = $job['backup_components'] ?? [];
		$archive_path = $job['archive_path'] ?? '';

		$exclusion_override = null;
		if ( null !== $this->exclusion_manager && ! empty( $job['settings_snapshot'] ) && is_array( $job['settings_snapshot'] ) ) {
			$exclusion_override = $this->exclusion_manager->with_settings( $job['settings_snapshot'] );
		}

		// The archive cursor can outlive a failed status patch or a killed request.
		if ( isset( $checkpoints['db_embed_base_bytes'] ) ) {
			$this->status->reconcile_database_embed_bytes(
				(int) $checkpoints['db_embed_base_bytes'] + (int) ( $checkpoints['db_embed_offset'] ?? 0 )
			);
		}

		// If the archive was already finalized on an earlier segment, return the
		// recorded part paths instead of rebuilding. This stops a redundant
		// resumption (e.g. a watchdog-spawned duplicate worker) from discarding the
		// completed archive and reporting "no archives created" (#280).
		if ( ! empty( $checkpoints['archive_finalized'] ) ) {
			$recorded_paths = [];
			foreach ( (array) ( $checkpoints['archive_final_paths'] ?? [] ) as $recorded_path ) {
				if ( \is_string( $recorded_path ) && \file_exists( $recorded_path ) ) {
					$recorded_paths[] = $recorded_path;
				}
			}
			\delete_option( 'backupridge_finalizing_' . $job_id );
			$this->status->log( $job_id, 'info', sprintf( 'Archive already finalized; returning %d existing part(s).', count( $recorded_paths ) ) );
			return $recorded_paths;
		}

		// Check if any components need processing before getting handler.
		$has_uncompleted_components = false;
		// Cumulative count of files added across every resumption segment, persisted
		// in checkpoints. Used so the empty-archive guard stays correct even when the
		// finalize step runs on a segment that itself added no new files (#280).
		$files_added_total = (int) ( $checkpoints['files_added_total'] ?? 0 );
		// Files that vanished or became unreadable between scan and add — tracked
		// separately so they never inflate files_added_total (and thus the entry-count
		// verification's expected_entries), while still being visible in logs (#471).
		$files_skipped_total = (int) ( $checkpoints['files_skipped_total'] ?? 0 );
		// Subset of files_added_total that are chunked database parts rather than source
		// files. Counted separately purely so the verification line can spell out what the
		// archive-entry total is made of, instead of leaving the operator to reconcile it
		// against the completion line's source-file count by hand (#603).
		$db_entries_added_total = (int) ( $checkpoints['db_entries_added_total'] ?? 0 );
		// Subset of files_added_total whose add replaced an entry the open part already
		// held instead of creating a new one, so verification compares against the number
		// of entries the archive can actually contain (#735). See the property docblock.
		$this->entries_replaced_total = (int) ( $checkpoints['entries_replaced_total'] ?? 0 );
		$this->replaced_entry_names   = [];
		foreach ( (array) ( $checkpoints['replaced_entry_names'] ?? [] ) as $replaced_name ) {
			if ( \is_string( $replaced_name ) ) {
				$this->replaced_entry_names[] = $replaced_name;
			}
		}
		foreach ( $components as $component => $enabled ) {
			if ( ! $enabled || 'database' === $component ) {
				continue;
			}
			$cp_key = 'files_' . $component . '_complete';
			if ( empty( $checkpoints[ $cp_key ] ) ) {
				$has_uncompleted_components = true;
				break;
			}
		}

		// Rolling mode: an earlier slice already ran the finalize close. Finish its last
		// part and the final check; the archive must not be opened again (#1533).
		$rolling_final_close = ! empty( $job['rolling_upload_active'] ) ? ( $checkpoints[ self::CHECKPOINT_ROLLING_FINAL_CLOSE ] ?? null ) : null;
		if ( \is_array( $rolling_final_close ) ) {
			return $this->finish_rolling_final_close( $job, $checkpoints, $components, $rolling_final_close, $files_added_total, $files_skipped_total, $db_entries_added_total );
		}

		// Open (or reopen) the archive handler when work remains. That means there are
		// uncompleted file components; or the archive was opened on a prior segment but
		// not yet finalized, so we must still embed the database and close it (finalize
		// is resumable, #280); or this is a database-only backup whose SQL file still
		// needs an archive container.
		//
		// Normal mode keeps part 1 under its .building name until finalize, so that file
		// shows the archive is still open. Rolling mode uploads and deletes each part as
		// it finishes, part 1 long before finalize, so there the job's own state decides:
		// opened and not finalized (the early-out above) means finalize is pending (#1533).
		$archive_open_key = self::CHECKPOINT_ARCHIVE_OPEN;
		$finalize_pending = ! empty( $checkpoints[ $archive_open_key ] )
			&& '' !== $archive_path
			&& ( ! empty( $job['rolling_upload_active'] ) || \file_exists( $archive_path . '.building' ) );
		$handler          = null;
		$max_size_bytes   = 0;
		$max_size_mb      = 0;
		// Final path and number of a finished-but-unrecorded rolling part found on resume.
		$orphaned_rolling_part        = '';
		$orphaned_rolling_part_number = 0;
		if ( $has_uncompleted_components || $finalize_pending || ( ! empty( $components['database'] ) && ! $this->has_file_components( $components ) ) ) {
			$handler = $this->archive->get_handler();

			// Log archive handler selection and max size setting.
			$settings    = $job['settings_snapshot'] ?? get_option( 'backupridge_settings', [] );
			$max_size_mb = (int) ( $settings['archive_max_size_mb'] ?? 100 );
			$this->status->log_if_changed( $job_id, 'info', 'archive_handler', sprintf( 'Archive handler: %s, Max size: %d MB (compressed)', get_class( $handler ), $max_size_mb ) );

			$this->part_size_pinned = ! empty( $settings['archive_part_size_pinned'] );

			// Tighten the part-size ceiling to what this slice's measured close throughput
			// and time budget can actually finish closing, so a full-part rewrite never
			// grows past what a single slice can complete (#518). Recomputed every slice:
			// a kill window that shrinks mid-job (#402) tightens the cap along with it.
			// Uses get_slice_budget_seconds(), not get_resume_interval(): the latter is the
			// adaptive self-call/cron interval, which grows past the deadline gate's actual
			// (fixed) window as slices run long, oversizing this cap (#661).
			// A pinned job (#692, see $part_size_pinned) takes the configured size as-is.
			$max_size_bytes = $this->part_size_pinned
				? $max_size_mb * 1024 * 1024
				: ArchiveOperationEstimator::compute_max_part_bytes(
					$this->resumption->get_slice_budget_seconds(),
					$max_size_mb * 1024 * 1024
				);
			$handler->set_max_size( $max_size_bytes );
			if ( $this->part_size_pinned ) {
				$this->status->log_if_changed( $job_id, 'info', 'part_size_pinned', sprintf( 'Part size pinned at %d MB for this job (benchmark, #692): derived part-size objectives are bypassed.', $max_size_mb ) );
			}

			// Tell the health advisor whether auto-detect has already narrowed the part
			// size as far as it goes (#742): when it has, "review Auto-detect host
			// capabilities" is a misleading remedy for a slow/long-projected run, since
			// there is nothing left for auto-detect to reduce.
			$part_size_bound_by = $this->part_size_pinned
				? null
				: ArchiveOperationEstimator::part_size_bound_by( $this->resumption->get_slice_budget_seconds(), $max_size_mb * 1024 * 1024 );
			$this->status->set_part_size_at_floor(
				'safety_cap' === $part_size_bound_by
					&& ArchiveOperationEstimator::is_part_size_at_floor( $max_size_bytes )
			);

			// Disclose the derived part-size recommendation whenever one is available
			// (#739): unlike the pre-#739 objective, this can never change what
			// $max_size_bytes actually is -- it is a settings-dashboard-style
			// recommendation surfaced in the job log too, the same principle as
			// #668's job-start disclosure, so the operator can see it without
			// waiting for a finalized job's advisory notice.
			$part_overhead     = ArchiveOperationEstimator::get_part_fixed_overhead_seconds();
			$recommended_bytes = ArchiveOperationEstimator::recommended_part_size_bytes( $max_size_mb * 1024 * 1024 );
			if ( ! $this->part_size_pinned && null !== $recommended_bytes ) {
				$this->status->log_if_changed(
					$job_id,
					'info',
					'part_size_objective',
					self::describe_part_size_objective( $part_overhead )
				);
			}
			if ( $max_size_bytes < $max_size_mb * 1024 * 1024 ) {
				// Name the actual mechanism (#989): the close-fit question is no longer
				// always judged against this slice's own pacing budget -- it can be
				// judged against a learned tolerance instead, which is evidence the
				// operator should see, not just "this slice's time budget" again.
				// Persisted onto effective_limits too (#1027) so a later render (the
				// Settings-page disclosure) can name it without re-deriving a guess
				// from a since-changed slice budget.
				// close_fit_seconds is the budget the cap was actually derived against
				// (#961): the effective value is slice-relative, so a later consumer that
				// changes the slice (HostCapabilityDetector::suggest_settings()) must
				// re-derive rather than replay it as an absolute ceiling.
				$close_fit_basis                         = ArchiveOperationEstimator::close_fit_tolerance_basis( $this->resumption->get_slice_budget_seconds() );
				$effective_limits['archive_max_size_mb'] = [
					'configured'        => $max_size_mb,
					'effective'         => (int) round( $max_size_bytes / ( 1024 * 1024 ) ),
					'bound_by'          => $part_size_bound_by ?? ArchiveOperationEstimator::part_size_bound_by( $this->resumption->get_slice_budget_seconds(), $max_size_mb * 1024 * 1024 ),
					'close_fit_basis'   => $close_fit_basis,
					'close_fit_seconds' => ArchiveOperationEstimator::close_fit_tolerance_seconds( $this->resumption->get_slice_budget_seconds() ),
				];
				$basis_phrase                            = ArchiveOperationEstimator::close_fit_basis_phrase( $close_fit_basis );
				$this->status->log(
					$job_id,
					'info',
					sprintf(
						/* translators: 1: effective max part size, 2: configured max part size, 3: reason phrase naming the evidence basis, 4: measured close throughput in seconds per MB */
						__( 'Part size capped to %1$s this slice (configured max %2$s) -- %3$s, measured close throughput %4$.2f s/MB.', 'backupridge' ),
						size_format( $max_size_bytes, 2 ),
						size_format( $max_size_mb * 1024 * 1024, 2 ),
						$basis_phrase,
						ArchiveOperationEstimator::get_close_seconds_per_mb()
					)
				);
			}

			// Surface slow pure-PHP fallback so the operator can enable a faster handler (#260).
			$handler_notice = $this->archive->describe_selected_handler( $handler );
			if ( '' !== $handler_notice ) {
				$this->status->log( $job_id, 'warning', $handler_notice );
			}

			// Open archive if not already open (checkpoint might indicate it's open).
			// Use a .building path so the final file is written atomically (avoids 0-byte zip on some hosts/libzip).
			$building_path    = ( '' !== $archive_path ) ? $archive_path . '.building' : '';
			$archive_open_key = self::CHECKPOINT_ARCHIVE_OPEN;
			$archive_part_key = self::CHECKPOINT_ARCHIVE_PART;
			if ( empty( $checkpoints[ $archive_open_key ] ) && '' !== $building_path ) {
				$handler->open( $building_path );
				$checkpoints[ $archive_open_key ] = true;
				$checkpoints[ $archive_part_key ] = 1;
				$this->persist_checkpoints( $job_id, $checkpoints, true );
				$this->status->log( $job_id, 'info', sprintf( 'Opened archive: %s', basename( $archive_path ) ) );
			} elseif ( ! empty( $checkpoints[ $archive_open_key ] ) && '' !== $building_path ) {
				// Resuming: handler is a new instance; reopen current part for append (same .building path).
				$part = (int) ( $checkpoints[ $archive_part_key ] ?? 1 );
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					$info = [];
					for ( $p = 1; $p <= $part + 2; $p++ ) {
						$path   = PartPathNaming::for_part( $archive_path . '.building', $p );
						$info[] = 'p' . $p . '=' . ( \file_exists( $path ) ? ( \filesize( $path ) . 'b' ) : 'MISSING' );
					}
					\backupridge_debug_log(
						sprintf(
							'FileBackup resume job=%s checkpoint_part=%d archive_path=%s parts(%s)',
							$job_id,
							$part,
							$archive_path,
							implode( ', ', $info )
						)
					);
				}

				// Decide rotate-vs-reopen *before* reopening (#724). The #545 and #580
				// hatches below both run after reopen_for_resumption(), which is harmless
				// only while reopening is cheap — for ZipArchive the cost is in the close,
				// not the reopen. It is not cheap for the PclZip fallback, which rewrites
				// the whole part in pure PHP before a single file can be added, so once the
				// part is large enough the guard that exists to avoid that cost only ever
				// runs after paying it. Every slice is then killed inside the reopen having
				// committed nothing, and the job cannot converge (the field case: 4.5 of 6.2
				// hours in dead reopen gaps). Probing the part's size on disk needs no
				// archive to be open, so the same marginal-throughput test can be applied
				// first and the part left untouched on a fresh one.
				$resume_part_path = PartPathNaming::for_part( $archive_path . '.building', $part );
				\clearstatcache( true, $resume_part_path );
				$resume_part_size  = \file_exists( $resume_part_path ) ? (int) \filesize( $resume_part_path ) : 0;
				$reopen_too_costly = ! $this->part_size_pinned
					&& $resume_part_size > 0
					&& ArchiveOperationEstimator::close_cost_exceeds_marginal_fraction( $resume_part_size, $this->resumption->get_slice_budget_seconds() );

				// Read the parts before either branch touches them, so the measurement sees
				// exactly what the killed slice committed and nothing this slice has done
				// since (#735). Logging stays below, after the resumed-archive line.
				$unfinished_close_uncounted = $this->consume_unfinished_close_marker( $job_id, $handler, $archive_path, $files_added_total, (int) ( $checkpoints['rearchive_allowance'] ?? 0 ) );

				// Rolling (low-disk) mode: a hand-off that closed part N with data in it also
				// finished it, so the coordinator has uploaded it (or will, from
				// resume_pending_uploads()) and deleted it locally, while the checkpoint can
				// still name N. Reopening N would start a second, empty part N whose upload
				// replaces the first one on the remote (#1531). Only a part the coordinator
				// has not recorded -- one a split opened and nothing was written to -- may be
				// reopened.
				$rolling_part_finished = $this->rolling_part_already_finished( $job_id, $part );

				// A host kill between the coordinator renaming part N to its final name and
				// recording it leaves N finished but unrecorded: no .building file, the
				// final-named part on disk, rolling_part_count below N. Reopening N then
				// started an empty part whose finish resolved to the old final file and
				// uploaded it as if it held the new part's files. Hand the finished part
				// to the coordinator instead, once the identity listener is registered
				// below, and continue on N+1. The checkpoint keeps naming N until then, so
				// a slice that ends first finds the same part again (#1531 review).
				$orphaned_rolling_part = $rolling_part_finished ? '' : $this->rolling_part_renamed_but_unrecorded( $job_id, $archive_path, $building_path, $part );

				if ( '' !== $orphaned_rolling_part ) {
					$orphaned_rolling_part_number = $part;
					$handler->resume_with_new_part( $building_path, $part );
					$this->status->log_if_changed( $job_id, 'info', 'resumed_archive', sprintf( 'Resumed archive: %s (part %d)', basename( $archive_path ), $handler->get_part_count() ) );
					$this->log_unfinished_close( $job_id, $unfinished_close_uncounted, $checkpoints );
				} elseif ( $rolling_part_finished ) {
					$handler->resume_with_new_part( $building_path, $part );
					$checkpoints[ $archive_part_key ] = $handler->get_part_count();
					$this->persist_checkpoints( $job_id, $checkpoints, true );
					$this->status->log_if_changed( $job_id, 'info', 'resumed_archive', sprintf( 'Resumed archive: %s (part %d)', basename( $archive_path ), $handler->get_part_count() ) );
					$this->log_unfinished_close( $job_id, $unfinished_close_uncounted, $checkpoints );
					$this->status->log(
						$job_id,
						'info',
						sprintf(
							/* translators: %d: part number already uploaded */
							__( 'Resuming on a new archive part: part %d was already uploaded and released in low-disk mode.', 'backupridge' ),
							$part
						)
					);
				} elseif ( $reopen_too_costly ) {
					$handler->resume_with_new_part( $building_path, $part );
					if ( ! empty( $job['rolling_upload_active'] ) ) {
						// Rolling mode: part N stays on disk unrecorded (for example after the
						// embed's hand-off) and nothing else would ever finish it. Hand it to the
						// coordinator like a renamed-but-unrecorded part, below, once the identity
						// listener is registered; only then does the checkpoint move on (#1534 review).
						$orphaned_rolling_part        = $resume_part_path;
						$orphaned_rolling_part_number = $part;
					} else {
						$checkpoints[ $archive_part_key ] = $handler->get_part_count();
						$this->persist_checkpoints( $job_id, $checkpoints, true );
					}
					$this->status->log_if_changed( $job_id, 'info', 'resumed_archive', sprintf( 'Resumed archive: %s (part %d)', basename( $archive_path ), $handler->get_part_count() ) );
					$this->log_unfinished_close( $job_id, $unfinished_close_uncounted, $checkpoints );
					$this->status->log(
						$job_id,
						'info',
						sprintf(
							/* translators: 1: part number left as it is, 2: formatted size of that part */
							__( 'Resuming on a new archive part: reopening part %1$d (%2$s) would cost most of this slice before a single file could be added, so it is left as it is.', 'backupridge' ),
							$part,
							size_format( $resume_part_size, 2 )
						)
					);
				} else {
					$handler->reopen_for_resumption( $building_path, $part );
					$this->status->log_if_changed( $job_id, 'info', 'resumed_archive', sprintf( 'Resumed archive: %s (part %d)', basename( $archive_path ), $handler->get_part_count() ) );
					$this->log_unfinished_close( $job_id, $unfinished_close_uncounted, $checkpoints );

					// If the reopened part already exceeds the split threshold (e.g. duplicate writes
					// from lost checkpoints), split immediately so ZipArchive::close() stays bounded.
					// Uses the same slice-aware $max_size_bytes set on the handler above (#518), not
					// the raw user setting, so a tightened cap is honored immediately on resumption too.
					if ( $max_size_bytes > 0 ) {
						$current_part_size = $handler->get_current_part_disk_size();
						$split_threshold   = (int) ( $max_size_bytes * 0.95 );
						if ( $current_part_size >= $split_threshold ) {
							$handler->end_batch();
							$checkpoints[ $archive_part_key ] = $handler->get_part_count();
							$this->persist_checkpoints( $job_id, $checkpoints, true );
							$this->status->log(
								$job_id,
								'info',
								sprintf(
									/* translators: 1: formatted current part size, 2: formatted maximum part size */
									__( 'Resumed archive part reached the split threshold (%1$s of %2$s max); starting a new part.', 'backupridge' ),
									size_format( $current_part_size, 2 ),
									size_format( $max_size_bytes, 2 )
								)
							);
						} elseif ( ! $this->part_size_pinned && ArchiveOperationEstimator::close_cost_exceeds_marginal_fraction( $current_part_size, $this->resumption->get_slice_budget_seconds() ) ) {
							// Marginal-throughput escape hatch (#580), a strictly earlier-firing
							// sibling of the #545 fresh-slice-budget extreme below: the part is
							// under the size threshold and its close could still technically fit a
							// slice, but the close alone would already eat most of that slice's
							// usable budget for comparatively little data gained — the field log's
							// "10 slices, 21 minutes, 5.6 MB gained" pattern. Reopening for append
							// would keep paying a near-full-slice rewrite every time; rotate to a
							// new part instead, capping that cost at one final close. Nothing is
							// buffered at this point (the part was just reopened), so the
							// rotation's close is not recorded as a throughput sample.
							// The #724 pre-reopen check above applies the same test to the same
							// part file (reopen_for_resumption() always opens the part the
							// checkpoint names), so this only fires if that file changed size
							// between the two reads. Kept as a guard.
							$handler->rotate_part();
							$checkpoints[ $archive_part_key ] = $handler->get_part_count();
							$this->persist_checkpoints( $job_id, $checkpoints, true );
							$this->status->log(
								$job_id,
								'info',
								sprintf(
									/* translators: %s: formatted current part size */
									__( 'Closing the resumed archive part (%s) would consume most of this slice\'s time budget for comparatively little data; starting a new part to keep throughput up.', 'backupridge' ),
									size_format( $current_part_size, 2 )
								)
							);
						}
					}
				}
			}
		}

		if ( $effective_limits !== $effective_limits_before ) {
			$checkpoints['effective_limits'] = $effective_limits;
			$this->persist_checkpoints( $job_id, $checkpoints, true );
		} else {
			$checkpoints['effective_limits'] = $effective_limits;
		}

		// ── Pass 1: Scan components (with split manifest cache for fast resumption) ──
		// On slow hosts, scanning ~200K files can take minutes. Caching scan results
		// in manifest files avoids re-scanning on every resumption. V2 stores an index
		// plus per-component files so we only deserialize the current component's list
		// (e.g. 27K entries instead of 193K).
		$manifest_path    = $this->get_manifest_path( $job );
		$manifest_dir     = $this->get_manifest_dir( $job );
		$component_index  = [];
		$total_file_count = 0;

		// In-memory cache for component scan data that was freshly scanned (not from manifest).
		$fresh_scan_data = [];
		// V2 component summaries loaded from manifest (already have .dat files on disk).
		$cached_components = [];
		// Components freshly scanned by *this* segment whose .dat file has already been
		// written (via the per-component checkpoint below); merged into cached_components
		// on later save_scan_manifest() calls this segment so they are not rewritten (#741).
		$flushed_this_run = [];

		$manifest = $this->load_scan_manifest( $manifest_path, $job_id );

		if ( null !== $manifest ) {
			$version = (int) $manifest['version'];

			// Files belonging to components a previous segment already finished. They are
			// deliberately left out of $component_index (and so out of $total_file_count),
			// which is why the cache line below reports *remaining* files, not the job's
			// source-file total — spelling that difference out is the whole point of #603.
			$already_archived_count = 0;

			// Build component index (v2 already has summary; v1 has full file lists).
			foreach ( $manifest['components'] as $comp => $comp_data ) {
				if ( ! empty( $checkpoints[ 'files_' . $comp . '_complete' ] ) ) {
					$already_archived_count += (int) ( $comp_data['file_count'] ?? count( $comp_data['files'] ?? [] ) );
					continue;
				}
				if ( 1 === $version ) {
					// V1 monolithic: store in fresh_scan_data for immediate use.
					$component_index[ $comp ] = [
						'root'       => $comp_data['root'],
						'file_count' => count( $comp_data['files'] ),
						'total_size' => array_sum( array_column( $comp_data['files'], 'size' ) ),
					];
					$fresh_scan_data[ $comp ] = $comp_data;
				} else {
					$component_index[ $comp ]   = $comp_data;
					$cached_components[ $comp ] = $comp_data;
				}
			}

			// Recompute total from actual component summaries to prevent inflation.
			foreach ( $component_index as $comp_summary ) {
				$total_file_count += (int) ( $comp_summary['file_count'] ?? count( $comp_summary['files'] ?? [] ) );
			}

			$this->status->log_if_changed(
				$job_id,
				'info',
				'loaded_scan_cache',
				$already_archived_count > 0
					? sprintf(
						'Loaded file scan from cache (%d files remaining across %d components; %d already archived)',
						$total_file_count,
						count( $component_index ),
						$already_archived_count
					)
					: sprintf(
						'Loaded file scan from cache (%d files across %d components)',
						$total_file_count,
						count( $component_index )
					)
			);
		}

		// Scan any components not yet in manifest (first run or partial resume).
		foreach ( $components as $component => $enabled ) {
			if ( ! $enabled || 'database' === $component ) {
				continue;
			}

			$cp_key = 'files_' . $component . '_complete';
			if ( ! empty( $checkpoints[ $cp_key ] ) ) {
				continue;
			}

			if ( isset( $component_index[ $component ] ) ) {
				continue; // Already in manifest.
			}

			$root = $this->resolve_component_root( $component );
			if ( ! $root || ! is_dir( $root ) ) {
				if ( in_array( $component, self::OPTIONAL_COMPONENTS, true ) ) {
					// Optional component (e.g. mu-plugins) simply not present — normal, not an error (#271).
					$this->status->log( $job_id, 'info', sprintf( 'Component %s: not present, skipping.', $component ) );
				} else {
					// A required component the user selected is missing — that is a real problem.
					$this->status->log( $job_id, LogManager::LEVEL_ERROR, sprintf( 'Component %s: root directory not found (%s)', $component, $root ?? 'null' ) );
				}
				$checkpoints[ 'files_' . $component . '_complete' ] = true;
				$this->persist_checkpoints( $job_id, $checkpoints, true );
				continue;
			}

			$this->status->update_sub_phase( 'Scanning ' . $component );

			// Heartbeat during a long scan (#741): FileScanner has no other way to signal
			// "still walking the tree" back to the job that owns activity/watchdog state,
			// and a long single-component scan otherwise produces no output at all between
			// "Starting backup of component" and "Found N files" -- indistinguishable from
			// a stalled slice, and the watchdog's staleness window can lapse with no heartbeat.
			$scan_progress_listener = function ( string $scanned_root, int $count ) use ( $job_id, $component ): void {
				$this->resumption->record_activity();
				$this->status->log_if_changed(
					$job_id,
					'info',
					'scan_progress_' . $component,
					sprintf( 'Scanning %s: %d entries visited so far...', $component, $count )
				);
			};
			add_action( 'backupridge_file_scan_progress', $scan_progress_listener, 10, 2 );
			$scan_and_filter_result = $this->scan_and_filter_component( $component, $root, $exclusion_override, $this->resolve_temp_dir( $job ) );
			remove_action( 'backupridge_file_scan_progress', $scan_progress_listener, 10 );
			$files = $scan_and_filter_result['files'];
			$this->status->log( $job_id, 'info', sprintf( 'Starting backup of component: %s (root: %s)', $component, $root ) );
			$this->status->log( $job_id, 'info', sprintf( 'Component %s: Found %d files', $component, count( $files ) ) );
			$this->log_builtin_exclusions(
				$job_id,
				$component,
				$scan_and_filter_result['excluded_builtin_count'],
				$scan_and_filter_result['excluded_builtin_bytes'],
				$scan_and_filter_result['excluded_own_storage_count'],
				$scan_and_filter_result['excluded_own_storage_bytes'],
				$scan_and_filter_result['excluded_own_storage_breakdown']
			);
			$this->log_top_subdirectories( $job_id, $component, $root, $files );

			// Pass the component root (4th arg) so listeners can compute in-archive relative
			// paths via FileBackup::archive_relative_path() for the self-describing manifest (#345).
			$files = apply_filters( 'backupridge_file_backup_files', $files, $component, $job, $root );

			$fresh_scan_data[ $component ] = [
				'root'  => $root,
				'files' => $files,
			];
			$component_index[ $component ] = [
				'root'       => $root,
				'file_count' => count( $files ),
				'total_size' => array_sum( array_column( $files, 'size' ) ),
			];
			$total_file_count             += count( $files );

			// Checkpoint this component's scan result immediately, rather than waiting for
			// should_resume() (a graceful hand-off) or the end of the whole scan loop: a
			// slice can be hard-killed by the host between components, or mid-component
			// with no graceful hand-off at all, and previously nothing had been written to
			// disk yet in either case, so the next slice re-scanned every component this
			// one had already finished (#741). Already-flushed components are folded into
			// cached_components so this call only (re)writes the one that just finished.
			$this->save_scan_manifest(
				$manifest_path,
				[ $component => $fresh_scan_data[ $component ] ],
				$total_file_count,
				$job_id,
				$cached_components + $flushed_this_run
			);
			$flushed_this_run[ $component ] = $component_index[ $component ];

			// Scanning a component is forward progress -- it walks the filesystem and can
			// itself consume most of a slice on a large component -- but nothing here
			// called record_activity() before, so a slice that only scanned (handing off
			// via should_resume() below before ever reaching the archive loop) looked
			// identical to a stalled slice to detect_stall_or_abort(), producing a false
			// "No forward progress" warning right after a genuine "Found N files" line (#581).
			$this->resumption->record_activity();

			// During scan only the total count is updated; processed stays 0 until files are actually processed.
			$this->status->update_phase_progress( 0, $total_file_count );

			// Update bytes_total so "Data: X / Y" includes this component's size as we progress.
			$running_bytes_total = $this->compute_bytes_total_for_files_phase( $manifest, $component_index, $components, $job );
			if ( $running_bytes_total > 0 ) {
				$status_now    = $this->status->get_status();
				$current_total = (int) ( $status_now['bytes_total'] ?? 0 );
				$this->status->set_bytes_total( max( $current_total, $running_bytes_total ) );
				$this->status->force_persist();
			}

			// Check time after each component to avoid spending entire budget on scanning.
			// The manifest is already fully up to date (checkpointed per component above),
			// so all that remains here is deciding whether to hand off.
			if ( $this->resumption->should_resume() ) {
				$this->record_auto_tune( 0 );
				$this->status->log( $job_id, 'info', __( 'Approaching time limit during scan; stopping and scheduling resumption.', 'backupridge' ) );
				$this->resumption->schedule_resumption( $job_id );
				return []; // Unreachable: schedule_resumption throws.
			}
		}

		// Set progress total so "Data: X MB / Y MB" reflects all selected components (including completed).
		$full_bytes_total = $this->compute_bytes_total_for_files_phase( $manifest, $component_index, $components, $job );
		if ( $full_bytes_total > 0 ) {
			$status_now    = $this->status->get_status();
			$current_total = (int) ( $status_now['bytes_total'] ?? 0 );
			$this->status->set_bytes_total( max( $current_total, $full_bytes_total ) );
			$this->status->force_persist();
		}

		// ── Pass 2: Process files — load each component lazily from manifest ──
		$cumulative_processed = 0;
		$status_now           = $this->status->get_status();
		$base_processed       = (int) ( $status_now['items_processed'] ?? 0 );

		// Set total so UI shows "0 / N" (or "X / N" on resume) as soon as scan is done or loaded from cache.
		$this->status->update_phase_progress( $base_processed, max( 1, $total_file_count ) );

		$stall_request_fingerprint = '';
		$archive_open_stall_key    = self::CHECKPOINT_ARCHIVE_OPEN;
		if ( null !== $handler && $has_uncompleted_components && ! empty( $checkpoints[ $archive_open_stall_key ] ) ) {
			$stall_request_fingerprint = $this->build_checkpoint_stall_fingerprint( $checkpoints );
			$prev_fp                   = (string) ( $checkpoints['stall_last_http_start_fingerprint'] ?? '' );
			$stall_count               = (int) ( $checkpoints['stall_count'] ?? 0 );
			if ( '' !== $prev_fp && $stall_request_fingerprint === $prev_fp ) {
				++$stall_count;
			} else {
				$stall_count = 0;
			}
			$checkpoints['stall_count'] = $stall_count;
			if ( $stall_count >= 3 && $stall_count < self::CHECKPOINT_STALL_MAX ) {
				$this->status->log(
					$job_id,
					'warning',
					sprintf(
						/* translators: %d: number of consecutive runs */
						__( 'Backup checkpoint unchanged for %d consecutive runs; possible stall.', 'backupridge' ),
						$stall_count
					)
				);
			}
			if ( $stall_count >= self::CHECKPOINT_STALL_MAX ) {
				$this->persist_checkpoints(
					$job_id,
					$checkpoints,
					true,
					$stall_request_fingerprint
				);
				throw new \RuntimeException( 'Backup stalled: no checkpoint progress after 10 consecutive resumptions' );
			}
		}

		$last_checkpoint_time = \microtime( true );
		// Guarantee at least one batch is processed before yielding (prevents infinite stall
		// when scan overhead consumes most of the time budget).
		$made_progress = false;

		// $max_size_bytes here is the slice-aware cap already computed and pushed onto
		// $handler above (#518), not a fresh read of the raw user setting.
		$stall_fp_arg = ( '' !== $stall_request_fingerprint ) ? $stall_request_fingerprint : null;
		// Learned close throughput (seconds/MB), fetched once per call rather than per file
		// so the budget checks below stay cheap arithmetic (#478).
		$close_seconds_per_mb = ArchiveOperationEstimator::get_close_seconds_per_mb();

		// Incremental per-part identity verification for rolling-upload jobs (#1131): the
		// count-only check below (verify_rolling_archive_entry_count()) already covers this
		// job via RollingUploadCoordinator's own listener; this registers a second listener
		// on the same backupridge_archive_part_finished hook, at a lower priority so it runs
		// first, and reads each part's actual entry names while the part still exists on
		// disk -- RollingUploadCoordinator's priority-10 listener uploads and deletes it
		// right after. See register_rolling_identity_verification()'s docblock.
		// A slice that only resumes finalize has no unfinished component in the scan
		// index, but the part still open can hold the last files: check those against
		// every enabled component (#1533).
		$rolling_identity_components = ! empty( $component_index )
			? array_keys( $component_index )
			: ( $finalize_pending ? $this->get_enabled_file_component_keys( $components ) : [] );
		if ( null !== $handler && ! empty( $job['rolling_upload_active'] ) && ! empty( $rolling_identity_components ) ) {
			$this->register_rolling_identity_verification( $job, $rolling_identity_components, $handler );
		}

		// Finish the part a killed slice left renamed but unrecorded (see the resume
		// block): both listeners are registered now, so the part is verified, recorded,
		// uploaded and released like any other. Only then does the checkpoint move on.
		if ( null !== $handler && '' !== $orphaned_rolling_part ) {
			$this->fire_part_finished_hook_for_current_part( $handler, $orphaned_rolling_part, $orphaned_rolling_part_number );
			$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
			$this->persist_checkpoints( $job_id, $checkpoints, true );
			$this->status->log(
				$job_id,
				'info',
				sprintf(
					/* translators: %d: archive part number */
					__( 'Resuming on a new archive part: part %d was closed but not yet uploaded when the previous run stopped, so it was uploaded first.', 'backupridge' ),
					$orphaned_rolling_part_number
				)
			);
		}

		foreach ( $component_index as $component => $comp_summary ) {
			$this->status->set_current_component( $component );
			// Skips are cumulative across resumption segments, exactly like files_added_total:
			// a component that spans several slices must report its whole-job skip count on
			// the completion line below, not just whatever the slice that happened to finish
			// it saw. Initialising this to 0 each slice silently dropped every earlier
			// slice's skips, which on a multi-slice job (the norm on the hosts this plugin
			// targets) means the line never appears at all (#736).
			$component_skipped_key = 'files_' . $component . '_skipped';
			$component_skipped     = (int) ( $checkpoints[ $component_skipped_key ] ?? 0 );
			// Lazy-load file list: from fresh scan memory, or from per-component manifest file.
			if ( isset( $fresh_scan_data[ $component ] ) ) {
				$root  = $fresh_scan_data[ $component ]['root'];
				$files = $fresh_scan_data[ $component ]['files'];
			} else {
				$root  = $comp_summary['root'];
				$files = $this->load_component_files( $manifest_dir, $component, $manifest ?? [] );
				if ( null === $files ) {
					$this->status->log( $job_id, 'warning', sprintf( 'Component %s: manifest data missing, skipping.', $component ) );
					continue;
				}
			}
			$component_total = count( $files );
			$batches         = array_chunk( $files, $batch_size );

			// Resume from saved batch index and optional offset within batch.
			$batch_cp_key   = 'files_' . $component . '_batch';
			$offset_cp_key  = 'files_' . $component . '_offset';
			$current_batch  = (int) ( $checkpoints[ $batch_cp_key ] ?? 0 );
			$current_offset = (int) ( $checkpoints[ $offset_cp_key ] ?? 0 );
			$batch_count    = count( $batches );

			// This component has not processed any batches yet -- either the job's first
			// slice, or a later slice reaching it for the first time. Either way, drop any
			// stale identity manifest content before this slice starts appending (#885).
			if ( 0 === $current_batch && 0 === $current_offset ) {
				$this->reset_identity_manifest( $job, $component );
			} elseif ( isset( $checkpoints[ self::identity_manifest_bytes_key( $component ) ] ) ) {
				// Resuming mid-component: drop any names appended after the last committed
				// checkpoint. A kill between a batch's manifest append and the close that
				// persists its cursor rolls the cursor back but not the manifest; this
				// slice re-archives those batches and would append their names a second
				// time, which verification then reports as missing files (#1482).
				$this->rollback_identity_manifest( $job, $component, (int) $checkpoints[ self::identity_manifest_bytes_key( $component ) ] );
			}
			$this->track_identity_manifest_for_checkpoints( $job, $component );

			$flush_threshold       = $this->calculate_flush_threshold( $handler, $max_size_bytes );
			$total_unflushed_bytes = 0;

			for ( $i = $current_batch; $i < $batch_count; $i++ ) {
				$batch_written_paths = [];
				$persist_mid_batch   = function ( int $next_file_index ) use (
					&$checkpoints,
					&$batch_written_paths,
					$job,
					$component,
					$job_id,
					$i,
					$batch_cp_key,
					$offset_cp_key,
					$handler,
					$stall_fp_arg
				): void {
					// Every name buffered so far was just committed by the close that
					// precedes this call, so record it now: the manifest length stamped
					// below must cover exactly what the persisted cursor covers (#1482).
					$this->append_identity_manifest_entries( $job, $component, $batch_written_paths );
					$batch_written_paths = [];

					$checkpoints[ $batch_cp_key ]                 = $i;
					$checkpoints[ $offset_cp_key ]                = $next_file_index;
					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
				};
				$start_offset      = ( $i === $current_batch ) ? $current_offset : 0;
				if ( null !== $abort_check && $abort_check() ) {
					$checkpoints[ $batch_cp_key ]                 = $i;
					$checkpoints[ $offset_cp_key ]                = $start_offset;
					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
					$this->status->force_persist();
					throw new \BackupRidge\Utils\BackupAbortedException( 'Backup aborted by user.' );
				}
				// Stop and reschedule if time limit is approaching.
				if ( 0 === $start_offset && $made_progress && $this->resumption->should_resume() ) {
					if ( $total_unflushed_bytes > 0 ) {
						$this->close_and_record( $handler, $total_unflushed_bytes, $job_id );
						$total_unflushed_bytes = 0;
						$this->maybe_recompute_mid_job_cap( $handler, $max_size_bytes, $max_size_mb, $checkpoints, $job_id );
					}
					$checkpoints[ $batch_cp_key ]                 = $i;
					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					unset( $checkpoints[ $offset_cp_key ] );
					$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
					if ( $this->abort_requested_after_handoff_checkpoint( $job_id, $abort_check ) ) {
						throw new \BackupRidge\Utils\BackupAbortedException( 'Backup aborted by user.' );
					}
					$this->record_auto_tune( $cumulative_processed );
					$this->status->update_phase_progress( $base_processed + $cumulative_processed, max( 1, $total_file_count ) );
					$this->status->force_persist();
					$this->status->log( $job_id, 'info', __( 'Approaching time limit; stopping and scheduling resumption.', 'backupridge' ) );
					$this->hand_off( $job_id );
					return []; // Resuming: archive not complete, paths updated on final run.
				}
				// Stop and reschedule if memory is low to avoid OOM (next segment starts with fresh process).
				//
				// Two independent signals, checked together (#1313): is_memory_low() sees
				// only this PHP process against its own memory_limit, which cannot catch a
				// CloudLinux LVE-style account-wide cap -- the 2026-09-01 field incident hit
				// exactly that: the account's shared 768 MB PMEM ceiling was exhausted by the
				// combined footprint of this process, concurrent visitor requests, and MySQL,
				// while this process's own memory_limit still looked comfortable.
				// is_host_memory_critical() is the aggregate-pressure signal that view is
				// missing; either one tripping is reason enough to yield.
				$host_memory_critical = null !== $this->memory && $this->memory->is_host_memory_critical();
				if ( null !== $this->memory && $made_progress && ( $this->memory->is_memory_low() || $host_memory_critical ) ) {
					if ( $total_unflushed_bytes > 0 ) {
						$this->close_and_record( $handler, $total_unflushed_bytes, $job_id );
						$total_unflushed_bytes = 0;
						$this->maybe_recompute_mid_job_cap( $handler, $max_size_bytes, $max_size_mb, $checkpoints, $job_id );
					}
					$checkpoints[ $batch_cp_key ]                 = $i;
					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					unset( $checkpoints[ $offset_cp_key ] );
					if ( $host_memory_critical ) {
						// Forensic breadcrumb for future field incidents (#1313's "profile the
						// archive phase" ask): peak RSS (includes ZipArchive's own buffers,
						// which memory_get_usage() cannot see) alongside the event count.
						$checkpoints['host_memory_pressure_events'] = (int) ( $checkpoints['host_memory_pressure_events'] ?? 0 ) + 1;
						$peak_rss = $this->memory->get_peak_rss_bytes();
						if ( null !== $peak_rss ) {
							$checkpoints['host_memory_pressure_peak_rss_bytes'] = max(
								(int) ( $checkpoints['host_memory_pressure_peak_rss_bytes'] ?? 0 ),
								$peak_rss
							);
						}
					}
					$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
					if ( $this->abort_requested_after_handoff_checkpoint( $job_id, $abort_check ) ) {
						throw new \BackupRidge\Utils\BackupAbortedException( 'Backup aborted by user.' );
					}
					$this->record_auto_tune( $cumulative_processed );
					$this->status->update_phase_progress( $base_processed + $cumulative_processed, max( 1, $total_file_count ) );
					$this->status->force_persist();
					if ( $host_memory_critical ) {
						$peak_rss = $checkpoints['host_memory_pressure_peak_rss_bytes'] ?? null;
						$this->status->log(
							$job_id,
							'warning',
							null !== $peak_rss
								? sprintf(
									/* translators: %s: peak resident memory this segment, human-readable (e.g. "620 MB"). */
									__( 'Host memory pressure detected (account/system memory running low, independent of this process\'s own PHP memory_limit); stopping and scheduling resumption. Peak memory this segment: %s.', 'backupridge' ),
									size_format( (int) $peak_rss, 2 )
								)
								: __( 'Host memory pressure detected (account/system memory running low, independent of this process\'s own PHP memory_limit); stopping and scheduling resumption.', 'backupridge' )
						);
					} else {
						$this->status->log( $job_id, 'info', __( 'Memory limit approaching; stopping and scheduling resumption.', 'backupridge' ) );
					}
					$this->hand_off( $job_id );
					return []; // Resuming: next segment runs in a new process with fresh memory.
				}

				// Buffered here (not written to disk per file) and flushed once below, at
				// the same per-batch cadence as $written -- one append per processed batch
				// instead of one per file (#885).
				//
				// Rolling-upload jobs (#1131) write through immediately instead: a part can
				// close mid-batch (the projected-size preflight and budget hand-offs inside
				// process_batch()), and the per-part identity check registered above
				// (verify_rolling_part_identity()) must see every entry physically in that
				// part the moment its backupridge_archive_part_finished hook fires --
				// which happens synchronously inside process_batch(), before this batch's
				// single end-of-batch flush would otherwise run. The extra per-file write
				// only applies to this opt-in, disk-constrained mode.
				$batch_written_paths = [];
				$is_rolling_job      = ! empty( $job['rolling_upload_active'] );
				$on_entry_written    = function ( string $rel_path ) use ( &$batch_written_paths, $is_rolling_job, $job, $component ): void {
					if ( $is_rolling_job ) {
						$this->append_identity_manifest_entries( $job, $component, [ $rel_path ] );
						return;
					}
					$batch_written_paths[] = $rel_path;
				};
				list( $processed, $stopped_early, $batch_unflushed, $aborted, $written, $skipped ) = $this->process_batch(
					$batches[ $i ],
					$start_offset,
					$root,
					$component,
					$job,
					$handler,
					$flush_threshold,
					$base_processed + $cumulative_processed,
					$total_file_count,
					$abort_check,
					$persist_mid_batch,
					$close_seconds_per_mb,
					$max_size_bytes,
					$on_entry_written
				);
				$this->append_identity_manifest_entries( $job, $component, $batch_written_paths );
				$files_added_total                    += $written;
				$checkpoints['files_added_total']      = $files_added_total;
				$files_skipped_total                  += $skipped;
				$checkpoints['files_skipped_total']    = $files_skipped_total;
				$component_skipped                    += $skipped;
				$checkpoints[ $component_skipped_key ] = $component_skipped;
				$cumulative_processed                 += $processed;
				$made_progress                         = true;
				// Adds that replaced an existing entry are inside $written; record them
				// alongside it so verification can subtract them again (#735).
				$this->sync_replaced_entry_checkpoints( $checkpoints );

				if ( ! empty( $aborted ) ) {
					$total_unflushed_bytes                        = 0;
					$checkpoints[ $batch_cp_key ]                 = $i;
					$checkpoints[ $offset_cp_key ]                = $start_offset + $processed;
					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
					$this->status->force_persist();
					throw new \BackupRidge\Utils\BackupAbortedException( 'Backup aborted by user.' );
				}
				if ( $stopped_early ) {
					$total_unflushed_bytes                        = 0;
					$checkpoints[ $batch_cp_key ]                 = $i;
					$checkpoints[ $offset_cp_key ]                = $start_offset + $processed;
					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
					if ( $this->abort_requested_after_handoff_checkpoint( $job_id, $abort_check ) ) {
						throw new \BackupRidge\Utils\BackupAbortedException( 'Backup aborted by user.' );
					}
					$this->record_auto_tune( $cumulative_processed );
					$this->status->update_phase_progress( $base_processed + $cumulative_processed, max( 1, $total_file_count ) );
					$this->status->force_persist();
					$this->status->log( $job_id, 'info', __( 'Approaching time limit; stopping and scheduling resumption.', 'backupridge' ) );
					$this->hand_off( $job_id );
					return []; // Resuming: archive not complete.
				}

				$this->status->update_phase_progress( $base_processed + $cumulative_processed, max( 1, $total_file_count ) );
				$this->resumption->record_activity();
				if ( $total_file_count > 0 ) {
					// Batch-granularity arm of the throughput guard (#549), covering slices
					// whose batches finish without ever hitting the in-batch tick above.
					$this->resumption->set_work_remaining_fraction( 1.0 - ( ( $base_processed + $cumulative_processed ) / max( 1, $total_file_count ) ) );
				}

				// Log progress milestones (every 10% or every 500 files).
				$component_processed = min( ( $i + 1 ) * $batch_size, $component_total );
				$progress_pct        = $component_total > 0 ? round( ( $component_processed / $component_total ) * 100 ) : 0;
				if ( 0 === ( $i % max( 1, (int) ceil( $batch_count / 20 ) ) ) || 0 === $component_processed % 500 ) {
					$label = \ucfirst( \str_replace( '_', ' ', $component ) );
					$this->status->log_if_changed(
						$job_id,
						'info',
						'progress_' . $component,
						sprintf( '%s: %d/%d files (%d%%)', $label, $component_processed, $component_total, $progress_pct )
					);
				}

				$total_unflushed_bytes       += $batch_unflushed;
				$checkpoints[ $batch_cp_key ] = $i + 1;
				unset( $checkpoints[ $offset_cp_key ] );

				// A close is estimated against the part's current on-disk size plus what's
				// buffered, not the buffer alone — libzip-style close() rewrites the whole
				// part, so cost is ≈f(part size) regardless of buffer size (#517). When a
				// close estimated this way would no longer fit the remaining slice budget,
				// flushing now would not make it any cheaper (shrinking the buffer doesn't
				// shrink the part being rewritten); it would just perform the same expensive
				// rewrite sooner and keep going. Hand off instead: close while there is still
				// time for the close to complete, then stop so the next close (if any) starts
				// with a fresh slice's full budget, same as the should_resume()/memory-low
				// hand-offs above.
				$close_would_exceed_budget = $total_unflushed_bytes > 0
					&& $this->resumption->exceeds_budget_for(
						ArchiveOperationEstimator::estimate_seconds( $handler->get_current_part_disk_size() + $total_unflushed_bytes, $close_seconds_per_mb )
					);
				if ( $close_would_exceed_budget ) {
					$this->close_and_record( $handler, $total_unflushed_bytes, $job_id );
					$total_unflushed_bytes = 0;
					$this->maybe_recompute_mid_job_cap( $handler, $max_size_bytes, $max_size_mb, $checkpoints, $job_id );
					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
					if ( $this->abort_requested_after_handoff_checkpoint( $job_id, $abort_check ) ) {
						throw new \BackupRidge\Utils\BackupAbortedException( 'Backup aborted by user.' );
					}
					$this->record_auto_tune( $cumulative_processed );
					$this->status->update_phase_progress( $base_processed + $cumulative_processed, max( 1, $total_file_count ) );
					$this->status->force_persist();
					$this->status->log( $job_id, 'info', __( 'Approaching time limit; stopping and scheduling resumption.', 'backupridge' ) );
					$this->hand_off( $job_id );
					return []; // Resuming: archive not complete, paths updated on final run.
				}

				// Flush and persist: tie checkpoint persistence to archive flushes for data
				// consistency. Triggers: (1) size threshold, (2) 20 s safety net (#470).
				$now                = \microtime( true );
				$time_since_persist = $now - $last_checkpoint_time;
				$should_persist     = ( $total_unflushed_bytes >= $flush_threshold )
					|| ( $total_unflushed_bytes > 0 && $time_since_persist >= 20.0 );

				if ( $should_persist ) {
					// Close (commit to the ZIP central directory) before persisting the
					// checkpoint. A host kill during ZipArchive::close() leaves the previous
					// part contents intact but discards whatever was buffered since the last
					// successful close; persisting the checkpoint first would advance it past
					// entries that were never durably written, and the resumption would skip
					// them forever. Closing first means a kill here only costs a redo of this
					// batch (add_file() overwrite semantics make that idempotent) instead of
					// silent data loss (#470).
					$this->end_batch_and_record( $handler, $total_unflushed_bytes, $job_id );
					$total_unflushed_bytes = 0;
					$this->maybe_recompute_mid_job_cap( $handler, $max_size_bytes, $max_size_mb, $checkpoints, $job_id );
					$flush_threshold = $this->calculate_flush_threshold( $handler, $max_size_bytes );

					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
					$last_checkpoint_time = $now;
					// A rolling upload that yielded inside this flush's split ends the
					// slice now that its cursor is saved (#1531).
					$this->rethrow_deferred_yield();
				}
			}

			if ( $total_unflushed_bytes > 0 ) {
				// Same ordering as above: commit before persisting (#470).
				$this->end_batch_and_record( $handler, $total_unflushed_bytes, $job_id );
				$total_unflushed_bytes = 0;
				$this->maybe_recompute_mid_job_cap( $handler, $max_size_bytes, $max_size_mb, $checkpoints, $job_id );
				$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
				$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
				$this->rethrow_deferred_yield();
			}

			$cp_key                 = 'files_' . $component . '_complete';
			$checkpoints[ $cp_key ] = true;
			unset( $checkpoints[ $batch_cp_key ] );
			$this->persist_checkpoints( $job_id, $checkpoints, true, $stall_fp_arg );
			$component_bytes = array_sum( array_column( $files, 'size' ) );
			$this->status->log(
				$job_id,
				'info',
				sprintf(
					'Completed backup of component: %s (%d files processed, %s on disk)',
					$component,
					$component_total,
					size_format( $component_bytes, 2 )
				)
			);
			if ( $component_skipped > 0 ) {
				$this->status->log(
					$job_id,
					'warning',
					sprintf(
						/* translators: 1: component name, 2: number of skipped files */
						__( 'Component %1$s: %2$d files disappeared or became unreadable between scan and archive (skipped).', 'backupridge' ),
						$component,
						$component_skipped
					)
				);
			}
		}

		// Entering the archive-finalize step (embed DB + close). Mark it so the
		// watchdog grants a grace period instead of mistaking the long, heartbeat-
		// light close() for a dead worker and double-dispatching a resumption (#278).
		// Deliberately does not call record_activity() here: mere entry into this
		// branch is not progress, and doing so every slice defeats
		// detect_stall_or_abort() by resetting no_progress_count even when the
		// DB-embed budget check below defers forever without ever advancing (#490).
		if ( null !== $handler ) {
			\update_option( 'backupridge_finalizing_' . $job_id, \time(), false );
		}

		// Add database file to archive if database component is selected.
		// This must be done before closing the archive. Guarded by a checkpoint so a
		// resumption that only needs to close the archive does not embed it twice (#280).

		/*
		 * Chunked database-embed checkpoint schema (#491; groundwork for #492's embed
		 * loop and #493's restore reassembly). Mirrors the files_{component}_batch /
		 * files_{component}_offset two-tier pattern used by the file-batch loop above,
		 * adapted for a single large .sql split into bounded, resumable archive-entry
		 * parts instead of many small files:
		 *
		 * - db_embed_part_size  (int)  Bytes per part. Computed once via
		 *   ArchiveOperationEstimator::compute_embed_part_size() and frozen in
		 *   checkpoints from then on for this job, so a resumption never recomputes a
		 *   different part size mid-embed from a since-changed estimate.
		 * - db_embed_base_bytes (int)  Total processed bytes before the embed.
		 * - db_embed_offset     (int)  Byte offset into the source .sql already embedded.
		 * - db_embed_part_index (int)  Next part number to write; drives the
		 *   archive-entry name database/{base_name}_database.sql.part{NNN} (zero-padded).
		 * - db_embedded         (bool) Final flag, set only once
		 *   db_embed_offset >= filesize.
		 */
		if ( null !== $handler && ! empty( $components['database'] ) && empty( $checkpoints['db_embedded'] ) ) {
			$temp_dir  = $this->resolve_temp_dir( $job );
			$base_name = ! empty( $job['backup_name'] ) ? (string) $job['backup_name'] : $job_id;
			$db_file   = $temp_dir . '/' . $base_name . '_database.sql';
			if ( \file_exists( $db_file ) && \is_readable( $db_file ) ) {
				$db_size = (int) \filesize( $db_file );

				$db_embed_offset     = (int) ( $checkpoints['db_embed_offset'] ?? 0 );
				$db_embed_part_index = (int) ( $checkpoints['db_embed_part_index'] ?? 1 );
				if ( ! isset( $checkpoints['db_embed_base_bytes'] ) ) {
					// For a pre-existing cursor, the old counter is the best available baseline.
					$bytes_at_entry                     = (int) ( $this->status->get_status()['bytes_processed'] ?? 0 );
					$checkpoints['db_embed_base_bytes'] = max( 0, $bytes_at_entry - $db_embed_offset );
				}
				$last_embed_report   = $this->status->get_status()['database_embed']['reported_at'] ?? null;
				$report_embed        = function () use ( $job_id, $db_size, &$db_embed_offset, &$last_embed_report ): void {
					try {
						$now = ( $this->embed_clock )();
						if ( null !== $last_embed_report && $now - $last_embed_report < MINUTE_IN_SECONDS ) {
							return;
						}
						// Failed attempts also consume this minute's reporting slot.
						$last_embed_report = $now;
						$deadline          = \hrtime( true ) / 1e9 + 0.1;
						$message           = sprintf(
							/* translators: 1: bytes of the database embedded so far, 2: total database size */
							__( 'Embedding database: %1$s / %2$s', 'backupridge' ),
							size_format( $db_embed_offset, 2 ),
							size_format( $db_size, 2 )
						);
						if ( $this->status->update_database_embed_progress( $db_embed_offset, $db_size, $message, $now, $deadline )
							&& \hrtime( true ) / 1e9 < $deadline ) {
							$this->status->log( $job_id, LogManager::LEVEL_INFO, $message, true );
						}
					} catch ( \Throwable $ignored ) {
						// Telemetry must not interrupt archive creation,.
						return;
					}
				};
				$report_embed();

				// Part size is computed once per job and frozen in checkpoints so a
				// resumption never recomputes a different size mid-embed from a
				// since-changed throughput estimate (#491).
				$db_embed_part_size = (int) ( $checkpoints['db_embed_part_size'] ?? 0 );
				if ( $db_embed_part_size <= 0 ) {
					$db_embed_part_size = ArchiveOperationEstimator::compute_embed_part_size( $this->resumption->get_remaining_seconds() );

					// Rotate off whatever part the files phase left open before the embed
					// starts writing to it. embed_database_chunk()'s end_batch() rewrites
					// the *entire current part* on every chunk, so appending straight into
					// a large files-phase part billed every chunk's close to that part's
					// full size for the rest of the embed -- the #577 silent crawl. Skipped
					// when the current part is already no bigger than a single embed chunk,
					// since rotating then would only add a redundant close to the common
					// case of a small or database-only job.
					if ( $handler->get_current_part_disk_size() > $db_embed_part_size ) {
						$handler->rotate_part();
						$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();
					}

					$checkpoints['db_embed_part_size'] = $db_embed_part_size;
					$this->persist_checkpoints( $job_id, $checkpoints, true );
				}

				while ( $db_embed_offset < $db_size ) {
					list( $chunk_written, $chunk_bytes ) = $this->embed_database_chunk(
						$handler,
						$db_file,
						$temp_dir,
						$base_name,
						$db_embed_offset,
						$db_embed_part_size,
						$db_embed_part_index
					);

					// The chunk's end_batch() may have split to a new part. Every persist
					// below must carry the part the handler is on now, or the next slice
					// reopens the part the embed started on and loses track of the parts
					// written since -- the same rule every files-phase persist follows.
					$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $handler->get_part_count();

					if ( ! $chunk_written ) {
						// Do not advance offset/part_index: retry the same range next slice.
						// Deliberately does not call record_activity() here — a chunk that
						// cannot be written is not progress, and a permanently broken chunk
						// (e.g. the source .sql vanished mid-embed) must eventually trip
						// ResumptionManager's stall guard instead of retrying forever (#490).
						// Yielding immediately (rather than looping again in this same slice)
						// avoids a tight retry loop against a still-broken chunk with no
						// wall-clock progress to trip should_resume() on its own.
						$this->status->log(
							$job_id,
							LogManager::LEVEL_ERROR,
							sprintf(
								/* translators: 1: part number, 2: byte offset, 3: database file size */
								__( 'Database embed part %1$d failed at offset %2$d of %3$d bytes; will retry.', 'backupridge' ),
								$db_embed_part_index,
								$db_embed_offset,
								$db_size
							)
						);
						$this->persist_checkpoints( $job_id, $checkpoints, true );
						$report_embed();
						$this->hand_off( $job_id, true );
						return []; // Unreachable: schedule_resumption() throws.
					}

					++$files_added_total;
					++$db_entries_added_total;
					$checkpoints['files_added_total']      = $files_added_total;
					$checkpoints['db_entries_added_total'] = $db_entries_added_total;
					$this->sync_replaced_entry_checkpoints( $checkpoints );
					$this->status->add_bytes_processed( $chunk_bytes, false );

					$db_embed_offset += $chunk_bytes;
					++$db_embed_part_index;
					$checkpoints['db_embed_offset']     = $db_embed_offset;
					$checkpoints['db_embed_part_index'] = $db_embed_part_index;
					$this->persist_checkpoints( $job_id, $checkpoints, true );
					$this->resumption->record_activity();
					$report_embed();
					// A rolling upload that yielded inside this chunk's split ends the slice
					// now that the offset past the chunk is saved (#1531).
					$this->rethrow_deferred_yield( true );

					// Arm the committed-throughput guard (#549) for the embed tail (#579):
					// record_activity() alone only proves the slice did *something*, which is
					// exactly what let a 2-4 MB/slice crawl (#577) look permanently healthy to
					// the binary guard while the blunt at_limit_streak ceiling (#578) was the
					// only thing left to (wrongly) kill it. Reporting bytes committed and the
					// database's own remaining fraction lets detect_throughput_stall_or_abort()
					// tell a genuinely crawling embed from a healthy one in the tail, the same
					// way it already does for the file-batch loop.
					$this->resumption->record_committed_progress( 0, $chunk_bytes );
					$this->resumption->set_work_remaining_fraction( ( $db_size - $db_embed_offset ) / $db_size );

					if ( $this->resumption->should_resume() ) {
						$this->hand_off( $job_id, true );
						return []; // Unreachable: schedule_resumption() throws.
					}
				}

				$checkpoints['db_embedded'] = true;
				$this->persist_checkpoints( $job_id, $checkpoints, true );
			} else {
				// Mirror the chunk-retry branch above (#510): a missing/unreadable source
				// .sql must not be silently skipped -- retry via schedule_resumption() so a
				// one-off transient blip (e.g. filesystem caching lag) can heal itself, and a
				// permanently missing file eventually trips ResumptionManager's stall guard
				// and fails the job loudly instead of completing with no database embedded.
				$this->status->log( $job_id, LogManager::LEVEL_ERROR, sprintf( 'Database file not found or not readable: %s; will retry.', $db_file ) );
				$this->persist_checkpoints( $job_id, $checkpoints, true );
				$this->hand_off( $job_id, true );
				return []; // Unreachable: schedule_resumption() throws.
			}
		}

		// Every close that can hold a rolling upload's hand-off is followed by a checkpoint
		// and rethrow above; never finalize past one that slipped through (#1531).
		$this->rethrow_deferred_yield();

		// Log total size on disk (files + database) before closing the archive.
		$status     = $this->status->get_status();
		$total_disk = (int) ( $status['bytes_processed'] ?? 0 );
		if ( $total_disk > 0 ) {
			$this->status->log( $job_id, 'info', sprintf( 'Total size on disk: %s', size_format( $total_disk, 2 ) ) );
		}

		// Close archive when all components are done and collect paths for the job.
		if ( null !== $handler ) {
			// Check if any files were added (cumulatively across all segments). If not,
			// abort backup instead of creating an empty archive. Note: the database file
			// counts as a file, so a database-only backup still has content (#280).
			if ( 0 === $files_added_total ) {
				$handler->close();
				// Delete empty archive file if it was created.
				$empty_paths = $handler->get_all_part_paths();
				foreach ( $empty_paths as $path ) {
					if ( file_exists( $path ) ) {
						@unlink( $path );
					}
				}
				// Mark finalized (with no parts) so a redundant resumption returns [] via
				// the early-out instead of trying to reopen the deleted archive (#280).
				$checkpoints['archive_finalized']   = true;
				$checkpoints['archive_final_paths'] = [];
				$this->persist_checkpoints( $job_id, $checkpoints, true );
				\delete_option( 'backupridge_finalizing_' . $job_id );
				$this->status->log( $job_id, LogManager::LEVEL_ERROR, 'No files found in selected components. Backup skipped to avoid creating empty archive.' );
				// Return empty array instead of throwing - BackupEngine will handle gracefully.
				return [];
			}

			// Embed a dataset manifest inside the archive so it is always available
			// for manual copy/restore operations (component detection, etc.).
			$enabled_component_keys = [];
			foreach ( $components as $comp_key => $enabled ) {
				if ( ! empty( $enabled ) ) {
					$enabled_component_keys[] = (string) $comp_key;
				}
			}
			$backup_manifest      = [
				'version'           => 1,
				'job_id'            => $job_id,
				'created_at'       => \gmdate( 'c' ),
				'components'       => $enabled_component_keys,
				'backup_components' => $components,
				'host_environment' => HostEnvironmentSnapshot::capture(),
				'effective_limits' => $checkpoints['effective_limits'] ?? [],
			];
			$backup_manifest_json = \wp_json_encode( $backup_manifest, \JSON_UNESCAPED_SLASHES );

			// Close first so ZipArchive flushes to disk; then read size and paths (avoids 0-byte files on some hosts).
			$handler->add_string( (string) $backup_manifest_json, 'backupridge-manifest.json', false );

			// Let listeners embed additional self-describing files inside the archive (#345):
			// the incremental integration contributes backupridge-fullstate.json (the complete
			// per-component path set + baseline/stream metadata) so a chain restore (#339) and
			$embedded_files = apply_filters( 'backupridge_archive_embedded_files', [], $job );
			if ( \is_array( $embedded_files ) ) {
				foreach ( $embedded_files as $embed_name => $embed_content ) {
					if ( \is_string( $embed_name ) && '' !== $embed_name && \is_string( $embed_content ) ) {
						$handler->add_string( $embed_content, $embed_name, true );
					}
				}
			}

			// a plain path list, read straight off the on-disk identity manifest already
			// built incrementally during archiving above, one component's text at a time,
			// so embedding never requires materializing every component's path list into
			// one PHP array. Below, this same on-disk content is what identity
			// verification compares against; embedding it also carries it inside the
			// archive itself, for a restore-time preflight to use later.
			//
			// Every enabled file component, not array_keys( $component_index ): that scan
			// cache only ever holds components a *prior* segment has not already finished
			// (#603), so on the final slice of a multi-resumption job it silently drops
			// every component that finished earlier -- their identity manifests still sit
			// on disk in full but would never be embedded, verified, or cleaned up (#1409).
			$identity_entry_names = [];
			foreach ( $this->get_enabled_file_component_keys( $components ) as $identity_component ) {
				$identity_content = $this->read_identity_manifest_raw( $job, $identity_component );
				if ( '' === $identity_content ) {
					continue;
				}
				$identity_entry_name = 'backupridge-entries/' . $identity_component . '.txt';
				$handler->add_string( $identity_content, $identity_entry_name, true );
				$identity_entry_names[] = $identity_entry_name;
			}
			// Refresh the lock + PHP time limit immediately before the long close() so a
			// slow finalize is less likely to look stale to the watchdog (#278).
			$this->resumption->record_activity();
			$handler->close();
			\clearstatcache( true );
			$part_count = $handler->get_part_count();
			$total_size = $handler->get_size();
			$this->status->log( $job_id, 'info', sprintf( 'Closing archive. Parts: %d, Total size: %s', $part_count, size_format( $total_size, 2 ) ) );

			// Handlers support get_all_part_paths() for single or multi-part archives. Fetched
			// here (moved up from just before the rename loop below, #1095) and reused for
			// both: the part-finished hook needs the last-closed part's *pre-rename* path (its
			// consumer, e.g. rolling upload, is responsible for its own rename/use of it), and
			// re-fetching after firing the hook would see nothing where rolling mode has
			// already deleted the part.
			$building_paths = $handler->get_all_part_paths();

			// Rolling mode: the hook below uploads the last part, and that upload can hand
			// off or be killed. Record the close first, so the next slice finishes this
			// part and the final check instead of adding the manifest to a new part (#1533).
			if ( ! empty( $job['rolling_upload_active'] ) ) {
				$checkpoints[ self::CHECKPOINT_ROLLING_FINAL_CLOSE ] = [
					'part'           => $part_count,
					'identity_names' => $identity_entry_names,
					'embedded_names' => \is_array( $embedded_files ) ? array_map( 'strval', array_keys( $embedded_files ) ) : [],
				];
				$checkpoints[ self::CHECKPOINT_ARCHIVE_PART ] = $part_count;
				$this->persist_checkpoints( $job_id, $checkpoints, true );
			}

			if ( ! empty( $building_paths ) ) {
				$this->fire_part_finished_hook_for_current_part( $handler, (string) end( $building_paths ), $part_count );
			}

			// Clean up scan manifest files; no longer needed after successful archive.
			$this->delete_scan_manifests( $job );

			// Rename .building files to final paths so the zip is on disk atomically (avoids 0-byte file on some hosts).
			$archive_dir  = \dirname( $archive_path );
			$archive_stem = \pathinfo( $archive_path, \PATHINFO_FILENAME );
			$archive_ext  = \pathinfo( $archive_path, \PATHINFO_EXTENSION );
			$paths        = [];
			$path_count   = count( $building_paths );
			for ( $i = 0; $i < $path_count; $i++ ) {
				$src   = $building_paths[ $i ];
				$final = ( 0 === $i )
					? $archive_path
					: $archive_dir . '/' . $archive_stem . '.part' . ( $i + 1 ) . '.' . $archive_ext;
				if ( \file_exists( $src ) && $src !== $final ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional; fallback to src path on rename failure.
					@\rename( $src, $final );
				}
				$paths[] = \file_exists( $final ) ? $final : $src;
			}
			if ( count( $paths ) > 1 ) {
				$this->status->log( $job_id, 'info', self::describe_archive_split( count( $paths ), $max_size_bytes, $max_size_mb ) );
			}

			// Job-level skip total, logged once here so the headline number is present even
			// when no component boundary happened to fall in this final slice — the
			// per-component lines above are only emitted by the slice that completes a
			// component (#736). Deliberately sits immediately before the entry-count
			// verification: that is where a reader chasing a shortfall needs it, since
			// skipped files never enter expected_entries and so can be ruled out as the
			// cause rather than guessed at.
			$this->log_job_skipped_total( $job_id, $files_skipped_total );

			// All files have been attempted and the archive is closed: preserve the file
			// count now, before verification can throw, so a failure summary built from
			// this point on reports the file phase as done rather than in progress (#740).
			$this->status->preserve_file_phase_session_totals();

			// Every enabled file component (#1409), not array_keys( $component_index ) --
			// see the embed step above for why that scan cache under-reports on a
			// multi-resumption job's final slice.
			$enabled_identity_components = $this->get_enabled_file_component_keys( $components );

			$this->verify_archive_entry_count( $job_id, $handler, $archive_path, $paths, $files_added_total, $embedded_files, $db_entries_added_total, (int) ( $checkpoints['rearchive_allowance'] ?? 0 ), $files_skipped_total, $job, $enabled_identity_components, $identity_entry_names, (int) ( $checkpoints['unfinished_close_kills'] ?? 0 ) );

			// The identity manifests fed into the embed step and verification above are
			// no longer needed on disk once a successful run has used them, mirroring the
			// scan manifest cleanup above (#885). The per-component watermark (#1131) is
			// only ever written for a rolling-upload job, but deleting it unconditionally
			// is a harmless no-op for every other job (the file never existed).
			foreach ( $enabled_identity_components as $identity_component ) {
				$this->delete_identity_manifest( $job, $identity_component );
				$this->delete_identity_watermark( $job, $identity_component );
			}

			// Record the finalized archive so a redundant resumption (e.g. a watchdog-
			// spawned duplicate worker) returns these paths via the early-out instead of
			// rebuilding or reporting "no archives created" (#280). Clear the finalize
			// marker so the watchdog resumes normal supervision (#278).
			$checkpoints['archive_finalized']   = true;
			$checkpoints['archive_final_paths'] = $paths;
			$this->persist_checkpoints( $job_id, $checkpoints, true );
			\delete_option( 'backupridge_finalizing_' . $job_id );
			return $paths;
		}

		return [];
	}

	/**
	 * Verify a finished archive actually contains what was tracked as added.
	 *
	 * On slow hosts a concurrent-write race (or any other truncation) can silently drop
	 * entries while every progress counter along the way still reports success (#401).
	 * This is the detection half of the fix (#402): reading each part's central directory
	 * is cheap even on slow hosts, so a completed backup is provably complete or it fails
	 * the plugin's core promise.
	 *
	 * @since 1.0.0
	 *
	 * @param string                  $job_id             Job ID (for logging).
	 * @param ArchiveHandlerInterface $handler            Archive handler used to write the archive.
	 * @param string                  $archive_path       Part 1's final path (base name parts are derived from).
	 * @param string[]                $paths              Final archive part paths, as derived by the handler
	 *                                                     and the rename-to-final-name step.
	 * @param int                     $files_added_total  Files (incl. database) tracked as added.
	 * @param mixed                   $embedded_files      Extra self-describing files embedded via the
	 *                                                     backupridge_archive_embedded_files filter.
	 * @param int                     $db_entries_added    Subset of $files_added_total that are chunked
	 *                                                     database parts, for the breakdown in the log (#603).
	 * @param int                     $rearchive_allowance Entries a killed slice had written without accounting
	 *                                                     for them, banked by log_unfinished_close() (#735). Bounds
	 *                                                     how far short the archive may legitimately come in.
	 * @param int                     $files_skipped       Files skipped across the whole job (vanished or
	 *                                                     unreadable between scan and archive), for the
	 *                                                     failure message (#736).
	 * @param array<string, mixed>    $job                 Job configuration array, for reading each
	 *                                                     component's on-disk identity manifest (#885).
	 * @param string[]                $components          Component names processed this job, for the
	 *                                                     identity check (#885).
	 * @param string[]                $identity_entry_names Archive entry names the identity manifests
	 *                                                     themselves were embedded under, excluded from the
	 *                                                     identity comparison as metadata rather than content (#885).
	 * @param int                     $unfinished_close_kills Host kills detected mid-part-close this backup
	 *                                                     (consumed close markers), counted by
	 *                                                     log_unfinished_close() whether or not their
	 *                                                     replayed entries could be measured (#1031).
	 * @return void
	 * @throws \RuntimeException When the archive contains fewer entries than were tracked as added,
	 *                          by more than re-archiving after an interrupted hand-off can explain,
	 *                          when the part paths themselves cannot be trusted (#730), or when a
	 *                          specific tracked file is not present in the archive by name (#885).
	 */
	private function verify_archive_entry_count( string $job_id, ArchiveHandlerInterface $handler, string $archive_path, array $paths, int $files_added_total, $embedded_files, int $db_entries_added = 0, int $rearchive_allowance = 0, int $files_skipped = 0, array $job = [], array $components = [], array $identity_entry_names = [], int $unfinished_close_kills = 0 ): void {
		// Rolling upload mode (#1095): every part was already uploaded and deleted locally
		// as it closed, so there is nothing left on disk here to re-open, re-scan, or run
		// the whole-archive identity check (#885) against in one pass. The count-only half
		// of this verification is still possible: RollingUploadCoordinator read each
		// part's own entry count and accumulated it (job['rolling_verified_entries'])
		// right before deleting that part, while it still existed locally. The identity
		// half is covered too, just not from here: register_rolling_identity_verification()
		// (registered earlier in backup(), before any part could close) already ran a
		// per-part identity check against each part while it still existed (#1131).
		if ( ! empty( $job['rolling_upload_active'] ) ) {
			$this->verify_rolling_archive_entry_count( $job_id, $job, $files_added_total, $embedded_files, $db_entries_added, $rearchive_allowance, $identity_entry_names );
			return;
		}

		if ( empty( $paths ) ) {
			// Nothing to verify against; a real handler with files_added_total > 0 always
			// yields at least one part path here (guaranteed by the empty-archive guard above).
			return;
		}

		// Verify the part paths themselves before trusting them to count entries (#730):
		// counting entries at paths the writer merely believes it wrote can only confirm
		// the writer's own bookkeeping, not what is actually on disk.
		$discovered_paths = $this->discover_part_paths_from_disk( $archive_path );
		$this->verify_part_path_integrity( $job_id, $paths, $discovered_paths );
		$paths = $discovered_paths;

		// Identity-based check (#885): compares each component's on-disk identity
		// manifest against the entry names actually present, so N duplicate entries
		// can no longer mask N missing ones behind a total that still balances below.
		// Deliberately runs, and can throw, before the count-only comparison: a
		// specific missing file is the more actionable failure to report.
		$known_metadata_names   = $identity_entry_names;
		$known_metadata_names[] = 'backupridge-manifest.json';
		if ( is_array( $embedded_files ) ) {
			foreach ( array_keys( $embedded_files ) as $embed_name ) {
				if ( is_string( $embed_name ) ) {
					$known_metadata_names[] = $embed_name;
				}
			}
		}
		$this->verify_archive_entry_identity( $job_id, $handler, $paths, $job, $components, $known_metadata_names );

		// +1 for backupridge-manifest.json, always embedded above.
		$metadata_entries = 1 + count( $identity_entry_names );
		if ( is_array( $embedded_files ) ) {
			$metadata_entries += count( $embedded_files );
		}
		// Compare against the entry count the job's own counters imply, not the raw add
		// tally: an add that replaced an entry the part already held produced no entry to
		// be short of (#735). See implied_entry_count() for why only the replacements
		// beyond what a killed slice left uncounted are a genuine over-count.
		$expected_entries = $this->implied_entry_count( $files_added_total, $rearchive_allowance ) + $metadata_entries;

		$verified_entries = 0;
		foreach ( $paths as $part_path ) {
			$part_entries = $handler->count_entries( $part_path );
			if ( $part_entries < 0 ) {
				// Could not verify this part on this host (no ZipArchive/PclZip
				// available for reading, or the part is unreadable). Skip verification
				// entirely rather than risk a false failure from an inconclusive read.
				return;
			}
			$verified_entries += $part_entries;
		}

		if ( $verified_entries < $expected_entries ) {
			$deficit = $expected_entries - $verified_entries;
			if ( $deficit <= $rearchive_allowance ) {
				// The same event as the surplus branch below, and it must not get the
				// opposite verdict (#735). A slice killed mid-close leaves entries on disk
				// that no checkpoint accounted for; the retry re-archives exactly those
				// files, and each one either duplicates into a later part (a surplus, warned
				// about below) or replaces its earlier copy in the same part (this shortfall).
				// Which one you get is decided by nothing more than where the part boundary
				// fell. The file is in the archive either way, so failing here destroyed
				// complete, restorable backups -- a 3.26 GB one in the field report. The
				// allowance is measured from what the killed slice actually left behind, so
				// a shortfall beyond it is still unexplained and still fails, below.
				$this->status->log(
					$job_id,
					LogManager::LEVEL_WARNING,
					sprintf(
						/* translators: 1: entries found, 2: entries expected, 3: number of archive parts, 4: shortfall, 5: entries a killed slice re-archived, 6: named entries or a note that none could be named, 7: breakdown of what the expected entries are */
						__( 'Archive verification: found %1$d/%2$d archive entries across %3$d part(s) -- %4$d fewer than expected (%7$s). A slice was killed mid-close after writing %5$d entries it never accounted for, and re-archiving them replaced those entries instead of adding new ones, so the shortfall is accounting rather than missing data: %6$s. The backup is complete and is being kept.', 'backupridge' ),
						$verified_entries,
						$expected_entries,
						count( $paths ),
						$deficit,
						$rearchive_allowance,
						$this->describe_replaced_entries(),
						$this->describe_archive_entry_composition( $expected_entries, $db_entries_added, $metadata_entries )
					)
				);
				return;
			}

			$message = sprintf(
				/* translators: 1: entries found, 2: entries expected, 3: number of archive parts, 4: number of missing entries, 5: how much of it re-archiving explains, 6: breakdown of what the expected entries are */
				__( 'Archive verification failed: found %1$d of %2$d expected archive entries across %3$d part(s) (%4$d missing, of which re-archiving after an interrupted hand-off explains at most %5$d; %6$s). Failing this backup instead of reporting a false success.', 'backupridge' ),
				$verified_entries,
				$expected_entries,
				count( $paths ),
				$deficit,
				$rearchive_allowance,
				$this->describe_archive_entry_composition( $expected_entries, $db_entries_added, $metadata_entries )
			);
			// Carry the skip total into the failure itself, not just the log: this message
			// becomes the job's stored failure reason and the failure notification, and
			// "how many files were legitimately skipped?" is the first question a deficit
			// raises. Skipped files are already excluded from expected_entries, so saying
			// so here rules them out instead of leaving them to be guessed at (#736).
			if ( $files_skipped > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: %d: number of files skipped across the whole job */
					_n(
						'%d file was skipped during this backup (disappeared or became unreadable between scan and archive); skipped files are already excluded from the expected count and do not explain this shortfall.',
						'%d files were skipped during this backup (disappeared or became unreadable between scan and archive); skipped files are already excluded from the expected count and do not explain this shortfall.',
						$files_skipped,
						'backupridge'
					),
					$files_skipped
				);
			}
			$this->status->log( $job_id, LogManager::LEVEL_ERROR, $message );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			throw new \RuntimeException( $message );
		}

		if ( $verified_entries > $expected_entries ) {
			// A surplus is not the failure #401/#402 was built to catch, but it is not a
			// clean pass either (#699): the same run that logged one of the watchdog's
			// forced restarts (#700) is the run most likely to have re-archived entries a
			// killed slice already wrote before it could hand off. Duplicate ZIP entries
			// extract to the same path on restore (last write wins), so this stays a
			// warning rather than failing the backup, but it must read as an anomaly
			// instead of folding into the same line a clean match would produce.
			$surplus = $verified_entries - $expected_entries;
			$message = sprintf(
				/* translators: 1: entries found, 2: entries expected, 3: number of archive parts, 4: surplus entry count, 5: entries a killed slice re-archived, 6: breakdown of what the expected entries are */
				__( 'Archive verification: found %1$d/%2$d archive entries across %3$d part(s) -- %4$d more than expected (%6$s). This usually means a resumption slice was killed and its entries were re-archived on retry (%5$d such entries were recorded for this backup); restore is not expected to be affected (duplicate ZIP entries extract to the same path), but the surplus was not otherwise investigated.', 'backupridge' ),
				$verified_entries,
				$expected_entries,
				count( $paths ),
				$surplus,
				$rearchive_allowance,
				$this->describe_archive_entry_composition( $expected_entries, $db_entries_added, $metadata_entries )
			);
			// The recorded-entry counter only sees replays the resume could measure;
			// a kill that left its part unreadable, or whose entries were already
			// checkpointed before the close, contributes 0 to it. When the run
			// recorded such kills, saying so keeps the warning from blaming its
			// usual cause and then denying it applies (#1031).
			if ( $surplus > $rearchive_allowance && $unfinished_close_kills > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: %d: number of slices the host killed while an archive part close was in progress */
					_n(
						'This backup also recorded %d slice killed by the host while an archive part close was in progress; entries re-archived after such a kill are not individually counted and most likely account for the surplus.',
						'This backup also recorded %d slices killed by the host while an archive part close was in progress; entries re-archived after such kills are not individually counted and most likely account for the surplus.',
						$unfinished_close_kills,
						'backupridge'
					),
					$unfinished_close_kills
				);
			}
			$this->status->log( $job_id, LogManager::LEVEL_WARNING, $message );
			return;
		}

		$this->status->log(
			$job_id,
			LogManager::LEVEL_INFO,
			sprintf(
				/* translators: 1: entries found, 2: entries expected, 3: number of archive parts, 4: breakdown of what those entries are */
				__( 'Archive verification: %1$d/%2$d archive entries confirmed across %3$d part(s) (%4$s).', 'backupridge' ),
				$verified_entries,
				$expected_entries,
				count( $paths ),
				$this->describe_archive_entry_composition( $expected_entries, $db_entries_added, $metadata_entries )
			)
		);
	}

	/**
	 * Read the job as stored now, not the copy this slice started with.
	 *
	 * RollingUploadCoordinator records each finished part in the stored job, so state
	 * about finished parts must be read from here (#1531).
	 *
	 * @param string $job_id Job ID.
	 * @return array<string, mixed>|null The stored job, or null if it cannot be read.
	 */
	private function read_stored_job( string $job_id ): ?array {
		return ( new \BackupRidge\Core\TaskManager() )->get_job( $job_id );
	}

	/**
	 * Whether rolling (low-disk) mode has already finished the given part: closed it,
	 * recorded it, and uploaded it or queued it for resume_pending_uploads() (#1531).
	 *
	 * Parts finish in order, so rolling_part_count is the highest finished part number.
	 *
	 * @param string $job_id Job ID.
	 * @param int    $part   Part number (1-based).
	 * @return bool True when this is a rolling job and $part has already finished.
	 */
	private function rolling_part_already_finished( string $job_id, int $part ): bool {
		$stored_job = $this->read_stored_job( $job_id );
		return null !== $stored_job
			&& ! empty( $stored_job['rolling_upload_active'] )
			&& (int) ( $stored_job['rolling_part_count'] ?? 0 ) >= $part;
	}

	/**
	 * The final-named path of a rolling part that was finished but never recorded, or ''.
	 *
	 * RollingUploadCoordinator renames a finished part from its .building name to its
	 * final name before recording it in the job (it hashes the whole part in between).
	 * A slice killed in that window leaves no .building file for the part, the final
	 * file on disk, and rolling_part_count below the part. Same final-name rule as
	 * RollingUploadCoordinator::resolve_final_part_path() and the rename at finalize.
	 *
	 * @param string $job_id        Job ID.
	 * @param string $archive_path  Part 1's final path.
	 * @param string $building_path Part 1's .building path.
	 * @param int    $part          Part number (1-based) the checkpoint names.
	 * @return string Final path of the unrecorded part, or '' when it is not one.
	 */
	private function rolling_part_renamed_but_unrecorded( string $job_id, string $archive_path, string $building_path, int $part ): string {
		$stored_job = $this->read_stored_job( $job_id );
		if ( null === $stored_job || empty( $stored_job['rolling_upload_active'] ) || (int) ( $stored_job['rolling_part_count'] ?? 0 ) >= $part ) {
			return '';
		}
		if ( \file_exists( PartPathNaming::for_part( $building_path, $part ) ) ) {
			return '';
		}
		$final = ( $part <= 1 )
			? $archive_path
			: \dirname( $archive_path ) . '/' . \pathinfo( $archive_path, \PATHINFO_FILENAME ) . '.part' . $part . '.' . \pathinfo( $archive_path, \PATHINFO_EXTENSION );
		\clearstatcache( true, $final );
		return \file_exists( $final ) ? $final : '';
	}

	/**
	 * Whether a job's checkpoints show an archive that was opened and never finalized.
	 *
	 * BackupEngine checks this after the files phase of a rolling (low-disk) job, so a
	 * job that skipped part of finalize fails instead of ending complete (#1533).
	 *
	 * @param array<string, mixed> $checkpoints The job's backupridge_checkpoints_{id} option.
	 * @return bool
	 */
	public static function is_archive_unfinished( array $checkpoints ): bool {
		return ! empty( $checkpoints[ self::CHECKPOINT_ARCHIVE_OPEN ] ) && empty( $checkpoints['archive_finalized'] );
	}

	/**
	 * Finish a rolling (low-disk) archive whose finalize close ran on an earlier slice
	 * (#1533).
	 *
	 * That close added the database tail, the manifest and the entries lists to the last
	 * part and fired the part-finished hook, whose upload then handed off or was killed.
	 * The coordinator's resume_pending_uploads() has already finished a part it recorded.
	 * A part it never recorded (a kill before that) is still on disk under its .building
	 * or final name and is handed to the coordinator here. Then the final entry-count
	 * check runs, with the metadata entries the close recorded, and the archive is
	 * marked finalized.
	 *
	 * @param array<string, mixed> $job                    Job data, as the slice started.
	 * @param array<string, mixed> $checkpoints            Checkpoints.
	 * @param array<string, mixed> $components             Backup components.
	 * @param array<string, mixed> $final_close            The CHECKPOINT_ROLLING_FINAL_CLOSE record.
	 * @param int                  $files_added_total      Entries added across the job.
	 * @param int                  $files_skipped_total    Files skipped across the job.
	 * @param int                  $db_entries_added_total Database entries added.
	 * @return string[] Always empty: rolling mode keeps no part locally.
	 * @throws \RuntimeException When the last part is gone without having been recorded, or verification fails.
	 */
	private function finish_rolling_final_close( array $job, array $checkpoints, array $components, array $final_close, int $files_added_total, int $files_skipped_total, int $db_entries_added_total ): array {
		$job_id       = (string) ( $job['id'] ?? '' );
		$archive_path = (string) ( $job['archive_path'] ?? '' );
		$part         = (int) ( $final_close['part'] ?? 0 );

		if ( $part > 0 && ! $this->rolling_part_already_finished( $job_id, $part ) ) {
			$building_path = $archive_path . '.building';
			$part_path     = PartPathNaming::for_part( $building_path, $part );
			\clearstatcache( true, $part_path );
			if ( ! \file_exists( $part_path ) ) {
				$part_path = $this->rolling_part_renamed_but_unrecorded( $job_id, $archive_path, $building_path, $part );
			}
			if ( '' === $part_path ) {
				$message = sprintf(
					/* translators: %d: archive part number */
					__( 'Low-disk mode: the last archive part (part %d, with the database and the backup manifest) is no longer on disk and was never uploaded, so this backup is incomplete. Run the backup again.', 'backupridge' ),
					$part
				);
				$this->status->log( $job_id, LogManager::LEVEL_ERROR, $message );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
				throw new \RuntimeException( $message );
			}
			$handler = $this->archive->get_handler();
			$this->register_rolling_identity_verification( $job, $this->get_enabled_file_component_keys( $components ), $handler );
			$this->status->log(
				$job_id,
				'info',
				sprintf(
					/* translators: %d: archive part number */
					__( 'Finishing the archive: the last part (part %d) was closed but not yet uploaded when the previous run stopped.', 'backupridge' ),
					$part
				)
			);
			$this->fire_part_finished_hook_for_current_part( $handler, $part_path, $part );
		}

		$this->delete_scan_manifests( $job );
		$this->log_job_skipped_total( $job_id, $files_skipped_total );
		$this->status->preserve_file_phase_session_totals();

		$embedded_names = array_map( 'strval', (array) ( $final_close['embedded_names'] ?? [] ) );
		$this->verify_rolling_archive_entry_count(
			$job_id,
			$job,
			$files_added_total,
			array_fill_keys( $embedded_names, '' ),
			$db_entries_added_total,
			(int) ( $checkpoints['rearchive_allowance'] ?? 0 ),
			array_map( 'strval', (array) ( $final_close['identity_names'] ?? [] ) )
		);

		foreach ( $this->get_enabled_file_component_keys( $components ) as $identity_component ) {
			$this->delete_identity_manifest( $job, $identity_component );
			$this->delete_identity_watermark( $job, $identity_component );
		}

		$checkpoints['archive_finalized']   = true;
		$checkpoints['archive_final_paths'] = [];
		$this->persist_checkpoints( $job_id, $checkpoints, true );
		\delete_option( 'backupridge_finalizing_' . $job_id );
		return [];
	}

	/**
	 * Delete the scan manifest files once the archive is closed.
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return void
	 */
	private function delete_scan_manifests( array $job ): void {
		$manifest_path = $this->get_manifest_path( $job );
		if ( \file_exists( $manifest_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Internal temp file cleanup.
			@\unlink( $manifest_path );
		}
		// Remove per-component manifest files (v2 split format).
		$manifest_dir = $this->get_manifest_dir( $job );
		foreach ( $this->get_file_component_keys() as $comp_key ) {
			$comp_manifest = $manifest_dir . '/scan_manifest_' . $comp_key . '.dat';
			if ( \file_exists( $comp_manifest ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Internal temp file cleanup.
				@\unlink( $comp_manifest );
			}
		}
	}

	/**
	 * Log the job-level skipped-file total before the entry-count verification (#736).
	 *
	 * @param string $job_id        Job ID.
	 * @param int    $files_skipped Files skipped across the whole job.
	 * @return void
	 */
	private function log_job_skipped_total( string $job_id, int $files_skipped ): void {
		if ( $files_skipped <= 0 ) {
			return;
		}
		$this->status->log(
			$job_id,
			LogManager::LEVEL_WARNING,
			sprintf(
				/* translators: %d: number of files skipped across the whole job */
				_n(
					'%d file disappeared or became unreadable between scan and archive and was skipped (whole job). Skipped files are excluded from the archive-entry verification below.',
					'%d files disappeared or became unreadable between scan and archive and were skipped (whole job). Skipped files are excluded from the archive-entry verification below.',
					$files_skipped,
					'backupridge'
				),
				$files_skipped
			)
		);
	}

	/**
	 * Count-only entry verification for a rolling-upload backup (#1095).
	 *
	 * This is the total-count half only -- the identity (by-name) half runs separately,
	 * incrementally, per part, while each part still exists locally: see
	 * register_rolling_identity_verification() / verify_rolling_part_identity() (#1131).
	 * That used to be a disclosed gap for this mode (a duplicated file masking a missing
	 * one could pass here undetected); it no longer is.
	 *
	 * Mirrors verify_archive_entry_count()'s deficit/surplus/exact-match comparison and
	 * messaging, sourced from RollingUploadCoordinator's running total
	 * (job['rolling_verified_entries']) instead of re-reading parts that no longer exist,
	 * against the same $expected_entries this method's non-rolling counterpart computes.
	 *
	 * @since 1.40.0
	 *
	 * @param string               $job_id              Job ID.
	 * @param array<string, mixed> $job          Job data.
	 * @param int                  $files_added_total   Total files added across the whole job.
	 * @param mixed                $embedded_files      Extra embedded files (name => content) or not an array.
	 * @param int                  $db_entries_added    Database entries added.
	 * @param int                  $rearchive_allowance Entries a killed slice re-archived (accounting tolerance).
	 * @param array<int, string>   $identity_entry_names Identity manifest entry names embedded.
	 * @return void
	 * @throws \RuntimeException When the shortfall exceeds the rearchive allowance.
	 */
	private function verify_rolling_archive_entry_count( string $job_id, array $job, int $files_added_total, $embedded_files, int $db_entries_added, int $rearchive_allowance, array $identity_entry_names ): void {
		// RollingUploadCoordinator records each part in the stored job as it finishes,
		// including parts finished during this slice and the last part, finished just
		// before this check. $job is the copy this slice started with, so read the
		// stored job: the stale copy skipped verification when every part finished in
		// one slice and failed a complete backup when they spanned slices (#1531).
		$stored_job = $this->read_stored_job( $job_id );
		if ( null !== $stored_job ) {
			$job = $stored_job;
		}

		if ( ! empty( $job['rolling_verification_inconclusive'] ) ) {
			$this->status->log( $job_id, LogManager::LEVEL_INFO, 'Archive verification: skipped for this rolling-upload backup -- entry count could not be verified for at least one part on this host.' );
			return;
		}

		$part_count = (int) ( $job['rolling_part_count'] ?? 0 );
		if ( $part_count < 1 ) {
			// No parts were ever reported as finished -- nothing to verify against.
			return;
		}

		$metadata_entries = 1 + count( $identity_entry_names );
		if ( is_array( $embedded_files ) ) {
			$metadata_entries += count( $embedded_files );
		}
		$expected_entries = $this->implied_entry_count( $files_added_total, $rearchive_allowance ) + $metadata_entries;
		$verified_entries = (int) ( $job['rolling_verified_entries'] ?? 0 );

		if ( $verified_entries < $expected_entries ) {
			$deficit = $expected_entries - $verified_entries;
			if ( $deficit <= $rearchive_allowance ) {
				$this->status->log(
					$job_id,
					LogManager::LEVEL_WARNING,
					sprintf(
						/* translators: 1: entries found, 2: entries expected, 3: number of archive parts, 4: shortfall, 5: entries a killed slice re-archived, 6: named entries or a note that none could be named, 7: breakdown of what the expected entries are */
						__( 'Archive verification (rolling upload): found %1$d/%2$d archive entries across %3$d part(s) -- %4$d fewer than expected (%7$s). A slice was killed mid-close after writing %5$d entries it never accounted for, and re-archiving them replaced those entries instead of adding new ones, so the shortfall is accounting rather than missing data: %6$s. The backup is complete and is being kept.', 'backupridge' ),
						$verified_entries,
						$expected_entries,
						$part_count,
						$deficit,
						$rearchive_allowance,
						$this->describe_replaced_entries(),
						$this->describe_archive_entry_composition( $expected_entries, $db_entries_added, $metadata_entries )
					)
				);
				return;
			}

			$message = sprintf(
				/* translators: 1: entries found, 2: entries expected, 3: number of archive parts, 4: number of missing entries, 5: how much of it re-archiving explains, 6: breakdown of what the expected entries are */
				__( 'Archive verification failed (rolling upload): found %1$d of %2$d expected archive entries across %3$d part(s) (%4$d missing, of which re-archiving after an interrupted hand-off explains at most %5$d; %6$s). Every part was already uploaded and deleted locally, so this cannot be re-checked or retried from local disk.', 'backupridge' ),
				$verified_entries,
				$expected_entries,
				$part_count,
				$deficit,
				$rearchive_allowance,
				$this->describe_archive_entry_composition( $expected_entries, $db_entries_added, $metadata_entries )
			);
			$this->status->log( $job_id, LogManager::LEVEL_ERROR, $message );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			throw new \RuntimeException( $message );
		}

		if ( $verified_entries > $expected_entries ) {
			$this->status->log(
				$job_id,
				LogManager::LEVEL_WARNING,
				sprintf(
					/* translators: 1: entries found, 2: entries expected, 3: number of archive parts, 4: surplus entry count, 5: entries a killed slice re-archived, 6: breakdown of what the expected entries are */
					__( 'Archive verification (rolling upload): found %1$d/%2$d archive entries across %3$d part(s) -- %4$d more than expected (%6$s). This usually means a resumption slice was killed and its entries were re-archived on retry (%5$d such entries were recorded for this backup); restore is not expected to be affected (duplicate ZIP entries extract to the same path), but the surplus was not otherwise investigated.', 'backupridge' ),
					$verified_entries,
					$expected_entries,
					$part_count,
					$verified_entries - $expected_entries,
					$rearchive_allowance,
					$this->describe_archive_entry_composition( $expected_entries, $db_entries_added, $metadata_entries )
				)
			);
			return;
		}

		$this->status->log(
			$job_id,
			LogManager::LEVEL_INFO,
			sprintf(
				/* translators: 1: entries found, 2: entries expected, 3: number of archive parts, 4: breakdown of what those entries are */
				__( 'Archive verification (rolling upload): %1$d/%2$d archive entries confirmed across %3$d part(s) (%4$s).', 'backupridge' ),
				$verified_entries,
				$expected_entries,
				$part_count,
				$this->describe_archive_entry_composition( $expected_entries, $db_entries_added, $metadata_entries )
			)
		);
	}

	/**
	 * Compare each component's on-disk identity manifest against the entry names
	 * actually present in the finished archive, by name rather than by count (#885).
	 *
	 * The count-based check above can only compare totals: a file duplicated
	 * N times and a different file missing N times net to zero there and pass as a
	 * clean match. This walks the expected set one component's manifest at a time
	 * (never holding more than one component's path list in memory, matching the
	 * scan manifest's per-component-file-on-disk discipline) against a single
	 * name -> count map built from every part's actual entries, so a duplicate
	 * masking a loss is caught even when the totals agree.
	 *
	 * Skips identity verification entirely, the same as the count-based check above,
	 * when this host cannot enumerate entry names for a part -- an inconclusive read
	 * must never manufacture a false failure.
	 *
	 * @since 1.36.0
	 *
	 * @param string                  $job_id               Job ID, for logging.
	 * @param ArchiveHandlerInterface $handler              Archive handler used to write the archive.
	 * @param string[]                $paths                Disk-discovered part paths.
	 * @param array<string, mixed>    $job                  Job configuration array.
	 * @param string[]                $components           Component names processed this job.
	 * @param string[]                $known_metadata_names Archive entry names that are metadata, not
	 *                                                       tracked content, and so excluded from the comparison.
	 * @return void
	 * @throws \RuntimeException When a file tracked as archived is not present in the
	 *                          finished archive by name.
	 */
	private function verify_archive_entry_identity( string $job_id, ArchiveHandlerInterface $handler, array $paths, array $job, array $components, array $known_metadata_names ): void {
		if ( empty( $components ) ) {
			return;
		}

		$actual_counts = [];
		foreach ( $paths as $part_path ) {
			$names = $handler->list_entry_names( $part_path );
			if ( null === $names ) {
				// Could not enumerate this part's entries on this host (no ZipArchive/PclZip
				// available for reading, or the part is unreadable) -- skip identity
				// verification entirely, the same bail-out as count_entries()'s -1.
				return;
			}
			foreach ( $names as $name ) {
				$actual_counts[ $name ] = ( $actual_counts[ $name ] ?? 0 ) + 1;
			}
		}
		foreach ( $known_metadata_names as $metadata_name ) {
			unset( $actual_counts[ $metadata_name ] );
		}
		// Database chunks (embed_database_chunk()'s fixed 'database/{name}.sql.partNNN'
		// convention) are added outside process_batch() entirely, so no identity manifest
		// ever tracks them; without this they would misreport as "unexpected" on every
		// backup that combines the database with file components -- the common case.
		foreach ( array_keys( $actual_counts ) as $actual_name ) {
			if ( str_starts_with( $actual_name, 'database/' ) ) {
				unset( $actual_counts[ $actual_name ] );
			}
		}

		$sample_cap     = 20;
		$missing_total  = 0;
		$missing_sample = [];
		foreach ( $components as $component ) {
			foreach ( $this->read_identity_manifest_entries( $job, $component ) as $expected_name ) {
				if ( ( $actual_counts[ $expected_name ] ?? 0 ) > 0 ) {
					--$actual_counts[ $expected_name ];
					continue;
				}
				++$missing_total;
				if ( count( $missing_sample ) < $sample_cap ) {
					$missing_sample[] = $expected_name;
				}
			}
		}

		if ( $missing_total > 0 ) {
			$message = sprintf(
				/* translators: 1: number of missing files, 2: sample of missing entry names */
				__( 'Archive verification failed: %1$d file(s) tracked as archived are not present in the finished archive by name (examples: %2$s). The overall entry count can still balance when a different file was duplicated in its place -- this check compares names, not just totals, specifically to catch that. Failing this backup instead of reporting a false success.', 'backupridge' ),
				$missing_total,
				implode( ', ', $missing_sample )
			);
			$this->status->log( $job_id, LogManager::LEVEL_ERROR, $message );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			throw new \RuntimeException( $message );
		}

		// Whatever is left over, after every expected occurrence claimed one match, is
		// either a genuine duplicate of an expected file (harmless -- last write wins on
		// restore) or an entirely unrecognised name; both are reported by name here, not
		// failed, matching the tolerant surplus handling in verify_archive_entry_count().
		$duplicate_total  = 0;
		$duplicate_sample = [];
		foreach ( $actual_counts as $name => $count ) {
			if ( $count <= 0 ) {
				continue;
			}
			$duplicate_total += $count;
			if ( count( $duplicate_sample ) < $sample_cap ) {
				$duplicate_sample[] = $name;
			}
		}
		if ( $duplicate_total > 0 ) {
			$this->status->log(
				$job_id,
				LogManager::LEVEL_WARNING,
				sprintf(
					/* translators: 1: number of surplus entries, 2: sample of duplicated/unexpected entry names */
					__( 'Archive verification: %1$d archive entry name(s) appear more times than expected, or were not tracked as added (examples: %2$s). Every tracked file was found by name; restore is not expected to be affected (duplicate ZIP entries extract to the same path).', 'backupridge' ),
					$duplicate_total,
					implode( ', ', $duplicate_sample )
				)
			);
			return;
		}

		$this->status->log( $job_id, LogManager::LEVEL_INFO, __( 'Archive verification: every tracked file was confirmed present in the archive by name.', 'backupridge' ) );
	}

	/**
	 * Register the per-part identity-verification listener for one rolling-upload job (#1131).
	 *
	 * The verify_archive_entry_identity() method above compares the whole finished
	 * archive against the whole identity manifest in one pass -- rolling mode (#1095)
	 * has already uploaded and deleted each part by the time that pass would run, so
	 * verify_rolling_archive_entry_count() can only re-run the count-only half. This
	 * closes that gap by listening on the same backupridge_archive_part_finished hook
	 * RollingUploadCoordinator itself listens on, at priority 5 (lower than its 10) so
	 * this always runs first, while the part it names still exists locally --
	 * RollingUploadCoordinator's own listener uploads and deletes it immediately after.
	 * A mismatch throws from here, before that part is ever uploaded.
	 *
	 * Call once per backup() invocation (i.e. once per resumption slice), mirroring
	 * RollingUploadCoordinator::register_for_job()'s own call cadence -- re-registering
	 * on every slice is safe because each listener only reads state (the watermark
	 * files) durable on disk, never anything held only in this request's memory.
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed>    $job        Job configuration array.
	 * @param string[]                $components Every component this job processes (identity
	 *                                             manifests are checked for all of them at every
	 *                                             part boundary, regardless of which component(s)
	 *                                             actually wrote entries into that specific part).
	 * @param ArchiveHandlerInterface $handler    Archive handler, for list_entry_names().
	 * @return void
	 */
	private function register_rolling_identity_verification( array $job, array $components, ArchiveHandlerInterface $handler ): void {
		add_action(
			'backupridge_archive_part_finished',
			function ( string $part_path, int $part_number ) use ( $job, $components, $handler ): void {
				$this->verify_rolling_part_identity( $job, $components, $handler, $part_path, $part_number );
			},
			5,
			2
		);
	}

	/**
	 * Verify one just-finished rolling-upload archive part's identity against the slice
	 * of each component's identity manifest written while that part was open (#1131).
	 *
	 * Mirrors verify_archive_entry_identity()'s multiset comparison and
	 * missing-fails/surplus-warns semantics exactly, just scoped to one part's own
	 * entries instead of the whole archive: a file duplicated within this part and a
	 * different file missing from it can still net to a matching count, which is
	 * exactly what this check (like #885's) exists to catch by name instead.
	 *
	 * The "expected for this part" slice comes from
	 * read_identity_manifest_entries_since_watermark(), which returns only the
	 * manifest lines appended since the previous part boundary and advances a
	 * persisted byte-offset watermark -- so a component's manifest is read once per
	 * part in O(that part's own entries), never re-read from the start on every part
	 * boundary, preserving the O(one component's list at a time) memory discipline
	 * #885's own manifest design already committed to (see that method's docblock).
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed>    $job         Job configuration array.
	 * @param string[]                $components  Every component this job processes.
	 * @param ArchiveHandlerInterface $handler     Archive handler, for list_entry_names().
	 * @param string                  $part_path   The part that just finished.
	 * @param int                     $part_number Part number (1-based), for logging.
	 * @return void
	 * @throws \RuntimeException When a file tracked as archived while this part was open
	 *                          is not present in it by name.
	 */
	private function verify_rolling_part_identity( array $job, array $components, ArchiveHandlerInterface $handler, string $part_path, int $part_number ): void {
		$job_id = (string) ( $job['id'] ?? '' );

		$expected = [];
		foreach ( $components as $component ) {
			foreach ( $this->read_identity_manifest_entries_since_watermark( $job, $component ) as $name ) {
				$expected[ $name ] = ( $expected[ $name ] ?? 0 ) + 1;
			}
		}
		if ( empty( $expected ) ) {
			// Nothing tracked for this part (e.g. a database-only part, or a part built
			// entirely from components with no identity manifest of their own).
			return;
		}

		if ( ! file_exists( $part_path ) ) {
			// Already gone: a duplicate hook dispatch, or this part was already checked
			// and released by an earlier attempt at this same close. Idempotent no-op,
			// same reasoning as RollingUploadCoordinator::handle_part_finished()'s own
			// file_exists() guard.
			return;
		}

		$names = $handler->list_entry_names( $part_path );
		if ( null === $names ) {
			// Could not enumerate this part's entries on this host -- skip identity
			// verification for this part rather than risk a false failure from an
			// inconclusive read, the same bail-out verify_archive_entry_identity() uses.
			$this->status->log(
				$job_id,
				LogManager::LEVEL_INFO,
				sprintf(
					/* translators: %d: archive part number */
					__( 'Archive verification (rolling upload): identity check skipped for part %d -- entry names could not be enumerated on this host.', 'backupridge' ),
					$part_number
				)
			);
			return;
		}

		$actual = [];
		foreach ( $names as $name ) {
			$actual[ $name ] = ( $actual[ $name ] ?? 0 ) + 1;
		}
		// Metadata and database-chunk entries are never tracked in an identity manifest
		// (see verify_archive_entry_identity()'s own exclusions), so they can only ever
		// appear as "unexpected" surplus below -- strip them the same way so they don't
		// inflate that warning on every rolling part.
		foreach ( array_keys( $actual ) as $actual_name ) {
			if ( str_starts_with( $actual_name, 'database/' )
				|| 'backupridge-manifest.json' === $actual_name
				|| str_starts_with( $actual_name, 'backupridge-entries/' )
			) {
				unset( $actual[ $actual_name ] );
			}
		}

		$sample_cap     = 20;
		$missing_total  = 0;
		$missing_sample = [];
		foreach ( $expected as $name => $count ) {
			for ( $n = 0; $n < $count; $n++ ) {
				if ( ( $actual[ $name ] ?? 0 ) > 0 ) {
					--$actual[ $name ];
					continue;
				}
				++$missing_total;
				if ( count( $missing_sample ) < $sample_cap ) {
					$missing_sample[] = $name;
				}
			}
		}

		if ( $missing_total > 0 ) {
			$message = sprintf(
				/* translators: 1: number of missing files, 2: archive part number, 3: sample of missing entry names */
				__( 'Archive verification failed (rolling upload): %1$d file(s) tracked as archived in part %2$d are not present in it by name (examples: %3$s). The overall entry count can still balance when a different file was duplicated in its place -- this check compares names, not just totals, specifically to catch that. Every earlier part was already uploaded and released locally, so this cannot be re-checked or retried from local disk. Failing this backup instead of reporting a false success.', 'backupridge' ),
				$missing_total,
				$part_number,
				implode( ', ', $missing_sample )
			);
			$this->status->log( $job_id, LogManager::LEVEL_ERROR, $message );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			throw new \RuntimeException( $message );
		}

		// Whatever is left over, after every expected occurrence claimed one match, is
		// either a genuine duplicate of an expected file (harmless -- last write wins on
		// restore) or an entirely unrecognised name; both are reported by name here, not
		// failed, matching the tolerant surplus handling in verify_archive_entry_identity().
		$duplicate_total  = 0;
		$duplicate_sample = [];
		foreach ( $actual as $name => $count ) {
			if ( $count <= 0 ) {
				continue;
			}
			$duplicate_total += $count;
			if ( count( $duplicate_sample ) < $sample_cap ) {
				$duplicate_sample[] = $name;
			}
		}
		if ( $duplicate_total > 0 ) {
			$this->status->log(
				$job_id,
				LogManager::LEVEL_WARNING,
				sprintf(
					/* translators: 1: number of surplus entries, 2: archive part number, 3: sample of duplicated/unexpected entry names */
					__( 'Archive verification (rolling upload): part %2$d has %1$d archive entry name(s) that appear more times than expected, or were not tracked as added (examples: %3$s). Every tracked file in this part was found by name; restore is not expected to be affected (duplicate ZIP entries extract to the same path).', 'backupridge' ),
					$duplicate_total,
					$part_number,
					implode( ', ', $duplicate_sample )
				)
			);
			return;
		}

		$this->status->log(
			$job_id,
			LogManager::LEVEL_INFO,
			sprintf(
				/* translators: 1: archive part number, 2: number of entries checked */
				__( 'Archive verification (rolling upload): part %1$d -- every tracked file confirmed present by name (%2$d checked).', 'backupridge' ),
				$part_number,
				array_sum( $expected )
			)
		);
	}

	/**
	 * Discover an archive's part paths from disk, independent of the writing handler (#730).
	 *
	 * Calling get_all_part_paths() replays the same handler that wrote the archive: if
	 * that handler's own part-path derivation is broken, the writer and a verifier built on
	 * top of it agree on the wrong answer. #727 was exactly this shape -- every part
	 * number resolved to the same path, file_exists() passed on every call, and the
	 * bug was invisible to any check built from that method. Part paths follow one
	 * fixed, handler-independent convention (enforced by the rename step above): part 1
	 * is the archive's base path, and part N (N >= 2) is "{stem}.part{N}.{ext}" beside
	 * it. Globbing for that pattern answers "what is actually on disk" without asking
	 * the writer anything.
	 *
	 * @since 1.36.0
	 *
	 * @param string $archive_path Part 1's final path.
	 * @return string[] Discovered part paths, ordered by part number ascending.
	 */
	private function discover_part_paths_from_disk( string $archive_path ): array {
		$discovered = [];
		if ( file_exists( $archive_path ) ) {
			$discovered[1] = $archive_path;
		}

		$archive_dir  = dirname( $archive_path );
		$archive_stem = pathinfo( $archive_path, PATHINFO_FILENAME );
		$archive_ext  = pathinfo( $archive_path, PATHINFO_EXTENSION );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_glob -- Local backup-directory scan, not a remote path.
		$matches = glob( $archive_dir . '/' . $archive_stem . '.part*.' . $archive_ext );
		if ( is_array( $matches ) ) {
			$suffix_pattern = '/\.part(\d+)\.' . preg_quote( $archive_ext, '/' ) . '$/';
			foreach ( $matches as $match ) {
				if ( preg_match( $suffix_pattern, $match, $part_match ) ) {
					$part_number = (int) $part_match[1];
					if ( $part_number >= 2 ) {
						$discovered[ $part_number ] = $match;
					}
				}
			}
		}

		ksort( $discovered, SORT_NUMERIC );
		return array_values( $discovered );
	}

	/**
	 * Assert that an archive's part paths can be trusted before they are used to count
	 * entries (#730).
	 *
	 * Two independent guards:
	 * - Distinctness: if the writer's own path list contains the same path more than
	 *   once, part numbers have collapsed onto each other -- #727's shape, where a
	 *   multi-part archive silently lost every part but one while every add appeared to
	 *   succeed. One duplicate is enough to prove the archive is not what it claims.
	 * - Agreement with disk: the writer's list and an independent glob of the plugin's
	 *   own naming convention (discover_part_paths_from_disk()) must describe the same
	 *   set of files. A verifier that only re-reads the writer's own list can confirm
	 *   the writer's bookkeeping but not catch the writer being wrong about it.
	 *
	 * @since 1.36.0
	 *
	 * @param string   $job_id            Job ID (for logging).
	 * @param string[] $writer_paths      Final part paths as derived by the handler and rename step.
	 * @param string[] $discovered_paths  Final part paths discovered independently via disk glob.
	 * @return void
	 * @throws \RuntimeException When the writer's paths are not distinct, or disagree with disk.
	 */
	private function verify_part_path_integrity( string $job_id, array $writer_paths, array $discovered_paths ): void {
		$distinct_paths = array_unique( $writer_paths );
		if ( count( $distinct_paths ) !== count( $writer_paths ) ) {
			$message = sprintf(
				/* translators: 1: number of part paths reported, 2: number of distinct paths among them */
				__( 'Archive verification failed: the archive writer reported %1$d part path(s) but only %2$d distinct path(s) among them -- multiple part numbers resolved to the same file. This is the shape of a known data-loss bug (#727): entries from the collapsed parts are missing even though every write appeared to succeed. Failing this backup instead of reporting a false success.', 'backupridge' ),
				count( $writer_paths ),
				count( $distinct_paths )
			);
			$this->status->log( $job_id, LogManager::LEVEL_ERROR, $message );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			throw new \RuntimeException( $message );
		}

		$writer_sorted     = $writer_paths;
		$discovered_sorted = $discovered_paths;
		sort( $writer_sorted );
		sort( $discovered_sorted );
		if ( $writer_sorted !== $discovered_sorted ) {
			$message = sprintf(
				/* translators: 1: number of parts the writer reported, 2: number of parts found on disk */
				__( 'Archive verification failed: the archive writer reports %1$d part(s), but %2$d part(s) matching this job\'s naming pattern were found on disk. Verifying against what was actually written, independently of the writer\'s own path derivation, instead of trusting it (#730).', 'backupridge' ),
				count( $writer_paths ),
				count( $discovered_paths )
			);
			$this->status->log( $job_id, LogManager::LEVEL_ERROR, $message );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			throw new \RuntimeException( $message );
		}
	}

	/**
	 * Describe what an archive's entry count is made of, for the verification log line.
	 *
	 * An archive holds more entries than the job has source files: the chunked database
	 * parts and the self-describing metadata files are entries too. Without this breakdown
	 * the verification line's total looks like it contradicts the completion line's
	 * "Files: N" — which cost real forensic time on a field log to reconcile by hand (#603).
	 * Zero-valued groups are omitted so a file-only or database-only job reads cleanly.
	 *
	 * @since 1.0.0
	 *
	 * @param int $expected_entries Total entries expected in the archive.
	 * @param int $db_entries       Chunked database part entries.
	 * @param int $metadata_entries Manifest plus any filter-embedded metadata entries.
	 * @return string Human-readable breakdown, e.g. "123335 files + 67 database parts + 1 metadata entry".
	 */
	private function describe_archive_entry_composition( int $expected_entries, int $db_entries, int $metadata_entries ): string {
		$file_entries = $expected_entries - $db_entries - $metadata_entries;
		$parts        = [];
		if ( $file_entries > 0 ) {
			/* translators: %d: number of source-file entries in the archive */
			$parts[] = sprintf( _n( '%d file', '%d files', $file_entries, 'backupridge' ), $file_entries );
		}
		if ( $db_entries > 0 ) {
			/* translators: %d: number of chunked database part entries in the archive */
			$parts[] = sprintf( _n( '%d database part', '%d database parts', $db_entries, 'backupridge' ), $db_entries );
		}
		if ( $metadata_entries > 0 ) {
			/* translators: %d: number of metadata entries (manifest and similar) in the archive */
			$parts[] = sprintf( _n( '%d metadata entry', '%d metadata entries', $metadata_entries, 'backupridge' ), $metadata_entries );
		}
		return implode( ' + ', $parts );
	}

	/**
	 * Name the entries a re-archive replaced, for the verification log line (#735).
	 *
	 * "1 missing" out of 121,672 across 119 parts, with no entry name and no part
	 * number, told the operator of the field report nothing they could act on -- not
	 * even whether the shortfall was a user file or the manifest. Naming what was
	 * re-archived turns that into a claim the operator can check against the restored
	 * site. Only the writers that can report an in-part replacement produce names;
	 * the pure-PHP and system-`zip` fallbacks say so rather than implying nothing was
	 * re-archived. Identity-based verification of every entry is #730's job, not this
	 * line's.
	 *
	 * @since 1.0.0
	 *
	 * @return string Human-readable list of replaced entry names, or a note that none could be named.
	 */
	private function describe_replaced_entries(): string {
		if ( empty( $this->replaced_entry_names ) ) {
			return __( 'this archive writer cannot report which entries were replaced, so they cannot be named here', 'backupridge' );
		}

		$named     = implode( ', ', $this->replaced_entry_names );
		$remaining = $this->entries_replaced_total - count( $this->replaced_entry_names );
		if ( $remaining > 0 ) {
			return sprintf(
				/* translators: 1: comma-separated archive entry names, 2: how many further replaced entries are not listed */
				__( 'replaced entries include %1$s and %2$d more', 'backupridge' ),
				$named,
				$remaining
			);
		}

		return sprintf(
			/* translators: %s: comma-separated archive entry names */
			__( 'replaced entries: %s', 'backupridge' ),
			$named
		);
	}

	/**
	 * Build the "Archive split into N parts" summary line logged once finalize()
	 * closes a multi-part archive.
	 *
	 * Self-explains in place when the effective part-size cap that actually
	 * produced this split sat below the user's configured max (#715): without this,
	 * a total archive size well under the configured max still shows up split into
	 * several parts with no reconciliation on this line, and the explanation (the
	 * part-size objective log line, tens of lines earlier) is easy to miss.
	 *
	 * @since 1.0.0
	 *
	 * @param int $part_count     Number of parts the archive was split into (> 1).
	 * @param int $max_size_bytes Effective part-size cap in bytes that was active when this archive was built.
	 * @param int $max_size_mb    User-configured max part size in MB (the un-derived setting).
	 * @return string Log message.
	 */
	private static function describe_archive_split( int $part_count, int $max_size_bytes, int $max_size_mb ): string {
		if ( $max_size_bytes > 0 && $max_size_mb > 0 && $max_size_bytes < $max_size_mb * 1024 * 1024 ) {
			return sprintf(
				/* translators: 1: number of parts, 2: effective part size that produced the split, 3: user-configured max part size */
				__( 'Archive split into %1$d parts (effective part size %2$s, below configured max %3$s -- see part-size objective above)', 'backupridge' ),
				$part_count,
				size_format( $max_size_bytes, 2 ),
				size_format( $max_size_mb * 1024 * 1024, 2 )
			);
		}

		return sprintf(
			/* translators: %d: number of parts */
			__( 'Archive split into %d parts', 'backupridge' ),
			$part_count
		);
	}

	/**
	 * Build the part-size objective disclosure line logged at job start whenever
	 * ArchiveOperationEstimator::recommended_part_size_bytes() has something to
	 * recommend (#689, re-gated by #739 on the recommendation itself rather than on
	 * a measured per-part overhead alone -- #739's motivating field case is exactly
	 * the interim-floor scenario where $part_overhead is still 0.0).
	 *
	 * Distinguishes a genuinely derived optimum from the MIN_PART_CAP_BYTES floor
	 * (#715): printing the floor constant as "derived optimal part size" is
	 * misleading given the stated inputs -- when the objective is floored the line
	 * says so explicitly, and includes the raw pre-floor value when one was
	 * actually computed (ArchiveOperationEstimator::throughput_target_raw_bytes()
	 * is null only when the formula never ran at all).
	 *
	 * Also formats the per-part upload overhead with adaptive precision instead of
	 * a fixed one decimal place: a small real overhead (e.g. ~0.02 s) rounded to
	 * one decimal prints as "0.0 s", indistinguishable from the genuinely
	 * unmeasured (0.0) case (#715).
	 *
	 * @since 1.0.0
	 *
	 * @param float $part_overhead Measured per-part upload overhead in seconds; 0.0 when unmeasured.
	 * @return string Log message.
	 */
	private static function describe_part_size_objective( float $part_overhead ): string {
		$is_floored = ArchiveOperationEstimator::throughput_target_is_floored();
		$raw_bytes  = ArchiveOperationEstimator::throughput_target_raw_bytes();

		if ( $is_floored ) {
			$target_description = ( null !== $raw_bytes )
				? sprintf(
					/* translators: 1: raw derived optimum part size before flooring, 2: floor part size */
					__( 'derived optimum %1$s, floored at %2$s', 'backupridge' ),
					size_format( max( 1, $raw_bytes ), 2 ),
					size_format( ArchiveOperationEstimator::throughput_target_bytes(), 2 )
				)
				: sprintf(
					/* translators: %s: floor part size */
					__( 'floored at %s (insufficient evidence for a derived optimum)', 'backupridge' ),
					size_format( ArchiveOperationEstimator::throughput_target_bytes(), 2 )
				);
		} else {
			$target_description = sprintf(
				/* translators: %s: derived optimal part size */
				__( 'derived optimal part size %s', 'backupridge' ),
				size_format( ArchiveOperationEstimator::throughput_target_bytes(), 2 )
			);
		}

		return sprintf(
			/* translators: 1: measured close throughput in seconds per MB, 2: measured per-part upload overhead in seconds (adaptive precision), 3: formatted average flush increment, 4: floored-or-derived part-size description */
			__( 'Part-size objective: measured close throughput %1$.2f s/MB, per-part upload overhead %2$s s, average flush increment %3$s -- %4$s.', 'backupridge' ),
			ArchiveOperationEstimator::get_close_seconds_per_mb(),
			self::format_gating_seconds( $part_overhead ),
			size_format( max( 1, ArchiveOperationEstimator::get_average_flush_increment_bytes() ), 2 ),
			$target_description
		);
	}

	/**
	 * Format a seconds value that gates a disclosed decision (#715), with just
	 * enough decimal precision that a nonzero value never rounds to the literal
	 * string "0.0" -- which would make the gate that required it to be > 0.0 look
	 * self-contradictory in the log.
	 *
	 * @since 1.0.0
	 *
	 * @param float $seconds Seconds value; expected > 0.0 (callers gate on this).
	 * @return string Formatted value, e.g. "0.02" instead of "0.0".
	 */
	private static function format_gating_seconds( float $seconds ): string {
		$precision = 1;
		while ( $precision < 4 && $seconds > 0.0 && 0.0 === round( $seconds, $precision ) ) {
			++$precision;
		}
		return sprintf( '%.' . $precision . 'f', $seconds );
	}

	/**
	 * Process a single batch of files (or a slice from start_offset).
	 *
	 * Time checks (should_resume) happen every N files and are cheap (timestamp
	 * comparison only). ZIP close/reopen (end_batch) is expensive and only triggered
	 * when enough uncompressed data has accumulated (flush_threshold) that compressed
	 * size might approach the split threshold. The caller is responsible for flushing
	 * remaining data between batches (via end_batch) and before checkpoint persists.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{path: string, size: int}> $files           Files in the batch.
	 * @param int                                        $start_offset    Index into $files to start from (for mid-batch resume).
	 * @param string                                     $root            Component root directory.
	 * @param string                                     $component       Component name.
	 * @param array<string, mixed>                       $job             Job configuration.
	 * @param ArchiveHandlerInterface                    $handler         Archive handler instance.
	 * @param int                                        $flush_threshold         Bytes of uncompressed data before triggering a size-check flush.
	 * @param int                                        $processed_before_batch  Cumulative files processed before this batch (for progress UI). Use -1 to skip progress updates.
	 * @param int                                        $total_file_count        Total file count for progress (0 = do not report).
	 * @param callable|null                              $abort_check             Optional. Callable(): bool; when true, stop and return aborted flag.
	 * @param callable|null                              $persist_mid_batch_checkpoint Optional. Callable( int $next_file_index ): void; persists the checkpoint after the inner end_batch() has committed it (#470).
	 * @param float                                      $close_seconds_per_mb    Optional. Learned close throughput (seconds/MB, from ArchiveOperationEstimator::get_close_seconds_per_mb()); 0.0 disables the budget-aware early flush (#478).
	 * @param int                                        $max_size_bytes          Optional. Effective part-size ceiling in bytes; 0 disables the per-file projected-ceiling check (#738).
	 * @param callable|null                              $on_entry_written        Optional. Callable( string $rel_path ): void; invoked immediately after each successful add_file(), so the caller can record the identity manifest at the same batch cadence as files_added_total (#885).
	 * @return array{0: int, 1: bool, 2: int, 3: bool, 4: int, 5: int} [files_processed, stopped_early, unflushed_bytes, aborted, files_written, files_skipped].
	 */
	private function process_batch( array $files, int $start_offset, string $root, string $component, array $job, ArchiveHandlerInterface $handler, int $flush_threshold, int $processed_before_batch = -1, int $total_file_count = 0, ?callable $abort_check = null, ?callable $persist_mid_batch_checkpoint = null, float $close_seconds_per_mb = 0.0, int $max_size_bytes = 0, ?callable $on_entry_written = null ): array {
		$settings     = $job['settings_snapshot'] ?? get_option( 'backupridge_settings', [] );
		$skip_ext_str = $settings['skip_compression_extensions'] ?? 'jpg,jpeg,png,gif,zip,rar,7z,tar,gz,bz2';
		$skip_exts    = array_map( 'trim', explode( ',', strtolower( $skip_ext_str ) ) );
		// Cooperative throttle (#449/#589): a small pause after each written file yields
		// IO/CPU to live site traffic. 'unrestricted' (default) pauses 0 -- no behavior
		// change unless the user (or the io_constrained preset) opts into pacing.
		$backup_intensity = (string) ( $settings['backup_intensity'] ?? 'unrestricted' );

		$time_check_interval = (int) apply_filters( 'backupridge_file_batch_interval', 50 );
		$time_check_interval = max( 1, min( 500, $time_check_interval ) );

		// $count tracks files iterated (written or skipped) — it drives the mid-batch
		// resume offset and progress UI. $written/$skipped are the honest split of that
		// total: only $written feeds files_added_total, so a skip can never inflate the
		// entry-count verification's expected_entries (#471).
		$count             = 0;
		$written           = 0;
		$skipped           = 0;
		$bytes_since_flush = 0;
		$file_count        = count( $files );
		// The part's on-disk size only changes when this loop itself closes it (the
		// flush-due branch below) -- nothing else in this batch rewrites the part -- so
		// read it once and reuse it, instead of paying get_current_part_disk_size()'s
		// two syscalls (file_exists + filesize) on every file. At 100k+ files that read
		// used to run unconditionally on every iteration once the first byte was
		// buffered, for a value that was almost always still the one already known (#662).
		$current_part_disk_size = $handler->get_current_part_disk_size();
		for ( $idx = $start_offset; $idx < $file_count; $idx++ ) {
			$file_info = $files[ $idx ];
			$path      = $file_info['path'];

			if ( ! \file_exists( $path ) || ! \is_readable( $path ) ) {
				++$count;
				++$skipped;
				// A skip still advances the checkpoint offset — genuine forward progress
				// for the throughput guard, just with no bytes archived (#549).
				$this->resumption->record_committed_progress( 1, 0 );
				continue;
			}

			// Check the projected part size against the ceiling before adding this file,
			// not only on the periodic/byte-threshold tick below: that trigger only fires
			// once $bytes_since_flush reaches $flush_threshold, which calculate_flush_threshold()
			// can set as high as half the part's remaining budget for a fresh part -- a run
			// of many medium files can cross the ceiling well before the tick ever notices
			// (#738). This is two cheap arithmetic ops against values already in scope, and
			// forces the same flush-and-check path (end_batch_and_record() ->
			// should_split_part()) just earlier, against the same 95% hard-ceiling fraction
			// should_split_part() itself uses, instead of adding a second, competing one.
			if ( $max_size_bytes > 0 && $bytes_since_flush > 0 ) {
				$projected_size = $current_part_disk_size + $bytes_since_flush + (int) $file_info['size'];
				if ( $projected_size >= (int) ( $max_size_bytes * 0.95 ) ) {
					$this->end_batch_and_record( $handler, $bytes_since_flush, (string) ( $job['id'] ?? '' ) );
					if ( null !== $persist_mid_batch_checkpoint ) {
						$persist_mid_batch_checkpoint( $idx );
					}
					if ( null !== $this->deferred_yield ) {
						// A rolling upload yielded inside that split: the cursor is saved, so
						// stop here and let the caller end the slice (#1531).
						return [ $count, true, 0, false, $written, $skipped ];
					}
					$bytes_since_flush      = 0;
					$current_part_disk_size = $handler->get_current_part_disk_size();
					$this->resumption->record_activity();
				}
			}

			$rel_path = self::archive_relative_path( $component, $root, $path );
			$ext      = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$compress = ! in_array( $ext, $skip_exts, true );

			// The handler re-checks existence immediately before writing: the file can
			// still vanish in the gap between the check above and here (#471).
			$entries_before_add = $handler->get_open_part_entry_count();
			if ( $handler->add_file( $path, $rel_path, $compress ) ) {
				$this->note_add_replaced_existing_entry( $handler, $entries_before_add, $rel_path );
				if ( null !== $on_entry_written ) {
					$on_entry_written( $rel_path );
				}
				$this->status->add_bytes_processed( $file_info['size'] );
				$bytes_since_flush += $file_info['size'];
				++$written;
				// Feed the committed-throughput guard (#549): by the time the slice-end
				// check reads this, every voluntary hand-off has durably flushed and
				// checkpointed the file (#470/#545).
				$this->resumption->record_committed_progress( 1, (int) $file_info['size'] );
				BackupThrottle::maybe_pause( $backup_intensity );
			} else {
				++$skipped;
				$this->resumption->record_committed_progress( 1, 0 );
			}
			$this->status->set_current_item( basename( $path ) );
			++$count;

			// Run the periodic checks on a file-count tick OR once enough bytes have
			// accumulated to warrant a flush. The byte trigger is essential for
			// components with few but large files (a handful of big media files): with a
			// count-only gate they bypass every size/split and resumption check, so a
			// part balloons far past the configured max and should_resume() is never
			// evaluated while the large files are added (#270).
			//
			// A close is estimated against the part's current on-disk size plus what's
			// buffered, not the buffer alone: libzip-style close() rewrites the whole
			// part, so its cost is ≈f(part size), essentially independent of how little
			// is buffered (#517). $close_would_exceed_budget therefore means "a close
			// attempted right now would not fit the remaining slice" — and flushing
			// early would not make that close any cheaper, since shrinking the buffer
			// does not shrink the part being rewritten. So this condition triggers a
			// hand-off (close while there is still time, then stop this slice) rather
			// than a flush-and-continue; see the branch below.
			$close_would_exceed_budget = $bytes_since_flush > 0
				&& $this->resumption->exceeds_budget_for(
					ArchiveOperationEstimator::estimate_seconds( $current_part_disk_size + $bytes_since_flush, $close_seconds_per_mb )
				);
			$flush_due                 = ( $bytes_since_flush >= $flush_threshold ) || $close_would_exceed_budget;
			if ( 0 === ( $count % $time_check_interval ) || $flush_due ) {
				// Refresh the lock heartbeat on this tick, not only once the whole batch
				// finishes. A batch is only fully accounted for (record_activity() called)
				// after all of its files are processed elsewhere in the caller; on a slow or
				// contended host a single batch can run past the watchdog's lock-staleness
				// window with no heartbeat, so the watchdog double-dispatches a duplicate
				// resumption while this worker is still alive — two writers on the same tmp
				// archive, silently dropping entries (#389).
				$this->resumption->record_activity();

				// Report progress so the UI bar updates during long batches (persist is throttled to 1s).
				if ( $total_file_count > 0 && $processed_before_batch >= 0 ) {
					$this->status->update_phase_progress( $processed_before_batch + $count, max( 1, $total_file_count ) );
					// Arm the throughput guard for this slice (#549): a livelocked slice
					// still reaches this tick via its flush-due hand-off, so the guard
					// always knows how much of the phase remains.
					$this->resumption->set_work_remaining_fraction( 1.0 - ( ( $processed_before_batch + $count ) / max( 1, $total_file_count ) ) );
				}
				if ( null !== $abort_check && $abort_check() ) {
					// No backupridge_archive_part_finished here (#1095): this is a user-cancelled
					// job, and a rolling-mode listener uploading a part from an abandoned backup
					// would leave a partial, unusable archive sitting on remote storage.
					$handler->close();
					return [ $count, true, 0, true, $written, $skipped ];
				}
				if ( $this->resumption->should_resume() ) {
					$this->close_and_record( $handler, $bytes_since_flush, (string) ( $job['id'] ?? '' ) );
					return [ $count, true, 0, false, $written, $skipped ];
				}

				// Part-close boundary is the natural yield point for the disk-space reserve
				// (#1102): checking here, rather than adding a new check elsewhere, means
				// every hand-off still lands right after a durable, checkpointed part close.
				if ( $this->resumption->disk_reserve_exceeded( $this->resolve_temp_dir( $job ) ) ) {
					$this->log_disk_reserve_stop( (string) ( $job['id'] ?? '' ) );
					$this->close_and_record( $handler, $bytes_since_flush, (string) ( $job['id'] ?? '' ) );
					return [ $count, true, 0, false, $written, $skipped ];
				}

				if ( $close_would_exceed_budget ) {
					// A close no longer fits this slice's remaining budget. Hand off now,
					// while there is still time for the close itself to complete, instead of
					// forcing a flush that would perform the same expensive full-part rewrite
					// and continue the slice regardless (#517) — the checkpoint was not yet
					// advanced past $idx, so resumption restarts from here and closes fresh at
					// the start of a new slice's full time budget. The close is timed and
					// recorded (#545): these are precisely the closes whose cost the estimator
					$this->close_and_record( $handler, $bytes_since_flush, (string) ( $job['id'] ?? '' ) );
					return [ $count, true, 0, false, $written, $skipped ];
				}

				if ( $flush_due ) {
					// Close before persisting the mid-batch checkpoint, same reasoning as the
					// end-of-batch flush above: a kill during end_batch() must not leave the
					// checkpoint pointing past entries that were never durably committed (#470).
					$this->end_batch_and_record( $handler, $bytes_since_flush, (string) ( $job['id'] ?? '' ) );
					if ( null !== $persist_mid_batch_checkpoint ) {
						$persist_mid_batch_checkpoint( $idx + 1 );
					}
					if ( null !== $this->deferred_yield ) {
						// Same as the pre-add split above (#1531).
						return [ $count, true, 0, false, $written, $skipped ];
					}
					$bytes_since_flush = 0;
					// The close above just rewrote the part on disk -- refresh the cached
					// size so the next iteration's budget check is not comparing against a
					// stale pre-close value.
					$current_part_disk_size = $handler->get_current_part_disk_size();
				}
			}
		}

		return [ $count, false, $bytes_since_flush, false, $written, $skipped ];
	}

	/**
	 * Commit buffered archive data via end_batch(), timing the call so
	 * ArchiveOperationEstimator can learn this host's close throughput (#478).
	 *
	 * Libzip-style close() rewrites the whole part on disk, not just what was buffered
	 * since the last flush — real cost is ≈f(part_disk_size), essentially independent
	 * of how little was buffered. The basis recorded here is therefore the part's
	 * pre-close on-disk size plus what this close commits, not $bytes alone; recording
	 * against buffered bytes only was the root cause of the #517 throughput death
	 * spiral (a big rewrite attributed to a tiny buffer balloons the learned rate,
	 * which then forces ever-earlier flushes, which balloon it further).
	 *
	 * @since 1.0.0
	 *
	 * @param ArchiveHandlerInterface $handler Archive handler instance.
	 * @param int                     $bytes   Buffered (uncompressed) bytes this close is committing.
	 * @param string                  $job_id  Job ID, for per-close duration logging (benchmark harness, #524).
	 * @return void
	 */
	private function end_batch_and_record( ArchiveHandlerInterface $handler, int $bytes, string $job_id = '' ): void {
		$basis_bytes = $handler->get_current_part_disk_size() + $bytes;
		$started     = \microtime( true );
		$this->mark_close_started( $job_id );
		// A split fires the part-finished hook after the part is closed, so a rolling
		// upload that yields there leaves the committed data on disk: hold the yield for
		// the caller's checkpoint (see $deferred_yield).
		$this->defer_upload_yield(
			static function () use ( $handler ): void {
				$handler->end_batch();
			}
		);
		$this->mark_close_finished( $job_id );
		$this->record_close_sample( $basis_bytes, \microtime( true ) - $started, $job_id, $bytes );
	}

	/**
	 * Run a part close, holding a rolling upload's slice hand-off for the caller (#1531).
	 *
	 * @param callable $commit The close; may fire backupridge_archive_part_finished.
	 * @return void
	 */
	private function defer_upload_yield( callable $commit ): void {
		try {
			$commit();
		} catch ( ResumptionRequiredException $e ) {
			if ( null === $this->deferred_yield ) {
				$this->deferred_yield = $e;
			}
		}
	}

	/**
	 * Rethrow a held slice hand-off, once the caller has saved its checkpoint (#1531).
	 *
	 * The coordinator already scheduled the resumption before throwing, so this ends
	 * the slice without scheduling (and stall-counting) it a second time.
	 *
	 * @param bool $database_embed Whether only the embed counters need to be persisted.
	 * @return void
	 * @throws ResumptionRequiredException When a close held one.
	 */
	private function rethrow_deferred_yield( bool $database_embed = false ): void {
		if ( null === $this->deferred_yield ) {
			return;
		}
		$yield                = $this->deferred_yield;
		$this->deferred_yield = null;
		if ( $database_embed ) {
			$this->status->persist_database_embed_counters();
		} else {
			$this->status->force_persist();
		}
		throw $yield;
	}

	/**
	 * End the slice after its hand-off checkpoint is saved: rethrow a held hand-off if a
	 * close raised one, otherwise schedule the resumption (#1531).
	 *
	 * @param string $job_id         Job ID.
	 * @param bool   $database_embed Whether only the embed counters need to be persisted.
	 * @return void
	 * @throws ResumptionRequiredException Always.
	 */
	private function hand_off( string $job_id, bool $database_embed = false ): void {
		$this->rethrow_deferred_yield( $database_embed );
		if ( $database_embed ) {
			$this->status->persist_database_embed_counters();
		}
		$this->resumption->schedule_resumption( $job_id );
	}

	/**
	 * Close the archive for a slice hand-off, timing the close so the estimator
	 * keeps learning exactly in the regime where close cost matters most (#545).
	 *
	 * The budget/should_resume/memory-low hand-off paths used to call
	 * $handler->close() bare: on a host where every close overran the budget, no
	 * sample was ever recorded again, the learned rate froze at a value from earlier
	 * small closes, and the too-generous part-size cap it produced kept the part
	 * below the split threshold forever — the #545 livelock.
	 *
	 * With nothing buffered the close commits no rewrite, so timing it would
	 * attribute a near-zero duration to the whole part's size and drag the learned
	 * rate down; those closes are performed without recording.
	 *
	 * @since 1.0.0
	 *
	 * @param ArchiveHandlerInterface $handler Archive handler instance.
	 * @param int                     $bytes   Buffered (uncompressed) bytes this close is committing.
	 * @param string                  $job_id  Job ID, for per-close duration logging (benchmark harness, #524).
	 * @return void
	 */
	private function close_and_record( ArchiveHandlerInterface $handler, int $bytes, string $job_id = '' ): void {
		// Every caller is a hand-off that saves its checkpoint next: a rolling upload that
		// yields inside the part-finished hook is held for it (see $deferred_yield).
		$fire_part_finished = function () use ( $handler ): void {
			$this->fire_part_finished_hook_for_last_closed_part( $handler );
		};
		if ( $bytes <= 0 ) {
			$this->mark_close_started( $job_id );
			$handler->close();
			$this->mark_close_finished( $job_id );
			$this->defer_upload_yield( $fire_part_finished );
			return;
		}
		$basis_bytes = $handler->get_current_part_disk_size() + $bytes;
		$started     = \microtime( true );
		$this->mark_close_started( $job_id );
		$handler->close();
		$this->mark_close_finished( $job_id );
		$this->record_close_sample( $basis_bytes, \microtime( true ) - $started, $job_id, $bytes );
		$this->defer_upload_yield( $fire_part_finished );
	}

	/**
	 * Fire backupridge_archive_part_finished for the part a direct $handler->close() call
	 * (i.e. one that bypassed end_batch()/rotate_part(), such as a slice hand-off) just
	 * permanently closed (#1095). Looks the path up itself via get_all_part_paths() /
	 * get_part_count() -- unlike fire_part_finished_hook_for_current_part(), no caller
	 * already has these values in hand at this call site, so there is no double-call risk
	 * to avoid by threading them through as parameters.
	 *
	 * This close() is always a genuine finalization, never followed by a reopen of the
	 * same part: resumption always continues on a brand-new part number
	 * (resume_with_new_part(), #724's "the completed part is never opened"). So unlike
	 * close_current_part() alone -- which end_batch()'s non-split branch routinely follows
	 * with reopen_current_part_for_append() -- every call to close() (direct or via this
	 * helper) is safe to treat as "this part will not grow further."
	 *
	 * @since 1.40.0
	 *
	 * @param ArchiveHandlerInterface $handler Archive handler instance, just closed.
	 * @return void
	 */
	private function fire_part_finished_hook_for_last_closed_part( ArchiveHandlerInterface $handler ): void {
		$paths = $handler->get_all_part_paths();
		if ( empty( $paths ) ) {
			return;
		}
		$this->fire_part_finished_hook_for_current_part( $handler, (string) end( $paths ), $handler->get_part_count() );
	}

	/**
	 * Fire backupridge_archive_part_finished for one already-closed archive part (#1095).
	 *
	 * Safe to call even when nothing changed since the last time this part was reported:
	 * rolling-upload's consumer is idempotent per part path (checked before acting), so a
	 * duplicate dispatch here is a no-op there, not a double-upload.
	 *
	 * @since 1.40.0
	 *
	 * @param ArchiveHandlerInterface $handler    Archive handler instance (for count_entries()).
	 * @param string                  $part_path  The closed part's path.
	 * @param int                     $part_number Part number (1-based) that just closed.
	 * @return void
	 */
	private function fire_part_finished_hook_for_current_part( ArchiveHandlerInterface $handler, string $part_path, int $part_number ): void {
		if ( '' === $part_path || ! file_exists( $part_path ) ) {
			return;
		}
		$size        = (int) filesize( $part_path );
		$entry_count = $handler->count_entries( $part_path );
		do_action( 'backupridge_archive_part_finished', $part_path, $part_number, $size, $entry_count );
	}

	/**
	 * Log a distinct outcome for a disk-space-reserve hand-off (#1102), so an
	 * operator reading the job log can tell it apart from a generic time-budget
	 * resumption or the disk-full condition in #1096.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function log_disk_reserve_stop( string $job_id ): void {
		$reserve_status = $this->resumption->get_last_disk_reserve_status();
		$free_bytes     = $reserve_status['free_bytes'] ?? null;
		$this->status->log(
			$job_id,
			LogManager::LEVEL_WARNING,
			sprintf(
				/* translators: 1: reserved amount (e.g. "1 GB"), 2: free space remaining (e.g. "850 MB" or "unknown") */
				__( 'Stopped to protect %1$s of reserved disk space (%2$s free); will resume once space is available.', 'backupridge' ),
				size_format( (int) ( $reserve_status['reserve_bytes'] ?? 0 ), 1 ),
				null === $free_bytes ? __( 'unknown', 'backupridge' ) : size_format( $free_bytes, 1 )
			)
		);
	}

	/**
	 * Record that an uninterruptible archive close/end_batch() is about to start, so a
	 * host kill mid-operation can be detected on the next resume instead of vanishing
	 * silently (#661).
	 *
	 * ZipArchive::close() (and the end_batch()/rotate_part() calls built on it) cannot
	 * be paused or checkpointed: if the host kills the process mid-close, the slice
	 * never reaches schedule_resumption() to log a hand-off, and nothing before this
	 * fix recorded that the close was even attempted. mark_close_finished() clears this
	 * the moment the call returns; consume_unfinished_close_marker() checks it when the
	 * next slice reopens the archive.
	 *
	 * The marker also carries how far into the slice the close started (#737). A slice
	 * that gets killed cannot report anything about itself, so whatever the next slice
	 * is to learn from the kill has to be written down here, before it happens.
	 * Pre-#737 markers are a bare float (the wall-clock start), which
	 * consume_unfinished_close_marker() still reads.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID; empty string no-ops (no job to attribute the marker to).
	 * @return void
	 */
	private function mark_close_started( string $job_id ): void {
		if ( '' === $job_id ) {
			return;
		}
		\update_option(
			'backupridge_archive_closing_' . $job_id,
			[
				'at'      => \microtime( true ),
				'elapsed' => $this->resumption->get_elapsed_seconds(),
			],
			false
		);
	}

	/**
	 * Clear the in-flight close marker set by mark_close_started() (#661).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID; empty string no-ops.
	 * @return void
	 */
	private function mark_close_finished( string $job_id ): void {
		if ( '' === $job_id ) {
			return;
		}
		\delete_option( 'backupridge_archive_closing_' . $job_id );
	}

	/**
	 * Record that a successful add replaced an entry the open part already held rather
	 * than creating a new one (#735).
	 *
	 * A resumption after a slice killed mid-close re-archives files the dead slice had
	 * already written. Re-adding a name that is already in the open part succeeds and
	 * is counted as an added file, but the writer overwrites the existing entry instead
	 * of appending a second one, so the archive's entry count does not move. Counting
	 * those adds here is what keeps the finalized-archive verification comparing
	 * like with like; without it every such collapse looks like one lost entry, and
	 * the run that logged the hand-off warning is exactly the run that fails on it.
	 *
	 * The comparison is deliberately conservative: a handler that cannot report its open
	 * part's entry count returns -1, and an empty part cannot have anything to replace,
	 * so both leave the tally untouched and the deficit allowance recorded at the
	 * interrupted hand-off is the only correction those hosts get.
	 *
	 * @since 1.0.0
	 *
	 * @param ArchiveHandlerInterface $handler        Archive handler the add was made through.
	 * @param int                     $entries_before Open-part entry count read immediately before the add.
	 * @param string                  $archive_path   Entry name that was added.
	 * @return void
	 */
	private function note_add_replaced_existing_entry( ArchiveHandlerInterface $handler, int $entries_before, string $archive_path ): void {
		if ( $entries_before <= 0 ) {
			return;
		}
		$entries_after = $handler->get_open_part_entry_count();
		if ( $entries_after < 0 || $entries_after !== $entries_before ) {
			return;
		}

		++$this->entries_replaced_total;
		if ( count( $this->replaced_entry_names ) < self::REPLACED_ENTRY_NAME_SAMPLE ) {
			$this->replaced_entry_names[] = $archive_path;
		}
	}

	/**
	 * Copy the re-archiving corrections tracked on this instance into the checkpoint
	 * array, so they survive the resumption that produced them (#735).
	 *
	 * Called wherever files_added_total is written back, since the two are only
	 * meaningful together: verification subtracts one from the other.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $checkpoints Checkpoint array, modified in place.
	 * @return void
	 */
	private function sync_replaced_entry_checkpoints( array &$checkpoints ): void {
		$checkpoints['entries_replaced_total'] = $this->entries_replaced_total;
		$checkpoints['replaced_entry_names']   = $this->replaced_entry_names;
	}

	/**
	 * Detect whether the previous slice was killed mid-close (its in-flight marker is
	 * still set, meaning the process never reached mark_close_finished()) and log it
	 * so the event is visible in the job's backup log instead of only being inferable
	 * by diffing timestamps by hand (#661). Clears the marker either way so this slice
	 * starts clean.
	 *
	 * Also measures how much work the dead slice had committed to disk but not yet
	 * accounted for, so log_unfinished_close() can bank it as the allowance the
	 * finalized-archive verification may write off as re-archiving rather than data
	 * loss (#735). See measure_rearchive_allowance() for why that number bounds the
	 * damage. Measuring is split from logging so it can run before the caller reopens
	 * or rotates a part, while the archive on disk is still exactly what the killed
	 * slice left behind.
	 *
	 * And feeds the kill back into the cross-job host profile (#737). This is the
	 * plugin's best evidence that the host enforces an execution limit: the archive
	 * layer's own state says a close was in flight, and the process is gone -- no
	 * inference from timestamps, no waiting for the watchdog to notice a dead worker.
	 * Recorded as a ceiling (record_kill_window_ceiling_sample()), using the slice
	 * position the close started at. That is a lower bound on when the host actually
	 * killed us -- the close ran for some unknown time after it -- and a lower bound is
	 * the conservative end for a value consumed as a cap on the slice budget: it can
	 * only ask for slices shorter than the truth, never longer.
	 *
	 * The same kill also counts against the slice survival rate (#749). Until now only
	 * the watchdog fed that metric, so a kill this detector caught and the watchdog did
	 * not left the log reporting "slice survival 100%" a few lines below a warning that
	 * the host had killed the previous slice. Keyed by the job's kill-episode identity
	 * so the common case -- watchdog restarts the job, restarted slice finds the
	 * dangling marker, both reporting one kill -- is counted once.
	 *
	 * @since 1.0.0
	 *
	 * @param string                  $job_id            Job ID.
	 * @param ArchiveHandlerInterface $handler           Archive handler, for reading the parts already on disk.
	 * @param string                  $archive_path        Final archive path the building parts derive from.
	 * @param int                     $files_added_total   Files tracked as added as of the last persisted checkpoint.
	 * @param int                     $rearchive_allowance Allowance banked by earlier interrupted hand-offs.
	 * @return int|null Entries the killed slice wrote without accounting for them, or
	 *                  null when the previous slice handed off cleanly (nothing to report).
	 */
	private function consume_unfinished_close_marker( string $job_id, ArchiveHandlerInterface $handler, string $archive_path, int $files_added_total, int $rearchive_allowance ): ?int {
		if ( '' === $job_id ) {
			return null;
		}
		$marker = \get_option( 'backupridge_archive_closing_' . $job_id, 0 );
		if ( empty( $marker ) ) {
			return null;
		}
		\delete_option( 'backupridge_archive_closing_' . $job_id );

		// Absent on a pre-#737 marker (a bare wall-clock float), which carries no slice
		// position; everything else about the kill is still worth recording without it.
		$killed_at_elapsed = \is_array( $marker ) ? (float) ( $marker['elapsed'] ?? 0.0 ) : 0.0;
		if ( $killed_at_elapsed > 0.0 ) {
			HostPerformanceProfile::record_kill_window_ceiling_sample( $killed_at_elapsed );
		}

		// Unconditional, unlike the ceiling sample above: a pre-#737 marker carries no
		// slice position, but the kill it evidences is just as real and still belongs in
		// the survival rate (#749).
		HostPerformanceProfile::record_slice_outcome(
			false,
			$job_id . ':' . $this->resumption->get_unscheduled_restart_count()
		);

		return '' === $archive_path ? 0 : $this->measure_rearchive_allowance( $handler, $archive_path, $files_added_total, $rearchive_allowance );
	}

	/**
	 * Log an interrupted hand-off detected by consume_unfinished_close_marker() and
	 * bank its re-archiving allowance in the checkpoint (#661, #735).
	 *
	 * @since 1.0.0
	 *
	 * @param string               $job_id      Job ID.
	 * @param int|null             $uncounted   Return value of consume_unfinished_close_marker(); null means nothing to log.
	 * @param array<string, mixed> $checkpoints Checkpoint array, modified in place.
	 * @return void
	 */
	private function log_unfinished_close( string $job_id, ?int $uncounted, array &$checkpoints ): void {
		if ( null === $uncounted ) {
			return;
		}

		// Every consumed marker is one detected host kill, counted regardless of
		// whether the measurement below could attribute entries to it -- an
		// unreadable killed part or entries checkpointed before the close both
		// measure 0, and the verification surplus warning needs to know those
		// kills happened to avoid denying its own stated cause (#1031).
		$checkpoints['unfinished_close_kills'] = (int) ( $checkpoints['unfinished_close_kills'] ?? 0 ) + 1;

		$this->status->log(
			$job_id,
			'warning',
			__( 'This slice resumed without a completed hand-off from the previous one: an archive part close was still in progress when the process stopped, meaning the host likely killed it before it could finish. If this repeats, lowering the archive part size gives each close less to rewrite.', 'backupridge' )
		);

		// Re-state the execution window right after the kill, past the dedup that would
		// normally drop an unchanged line (#737). Without this the log shows the kill
		// and nothing about whether the budget moved in response -- which is precisely
		// what a support reader is trying to establish at this point in the file.
		$this->status->log_execution_window( $job_id, $this->resumption->get_resume_interval() );

		if ( $uncounted <= 0 ) {
			return;
		}

		// The measurement reads the whole archive, so it is an absolute count of the
		// uncounted entries standing on disk right now, not this event's increment --
		// summing successive events would double-count the ones still left over from an
		// earlier kill. Kept monotonic instead: a later measurement legitimately shrinks
		// as the replay pays those entries off, and letting the allowance shrink with it
		// would retract the correction that replay already earned.
		$allowance                          = max( (int) ( $checkpoints['rearchive_allowance'] ?? 0 ), $uncounted );
		$checkpoints['rearchive_allowance'] = $allowance;
		$this->status->log(
			$job_id,
			'info',
			sprintf(
				/* translators: 1: entries the killed slice had written but not accounted for, 2: cumulative allowance for this backup */
				__( 'The interrupted slice had already written %1$d archive entries it never accounted for; re-archiving them may replace those entries rather than add new ones (%2$d such entries so far in this backup).', 'backupridge' ),
				$uncounted,
				$allowance
			)
		);
	}

	/**
	 * Measure how many entries the killed slice committed to disk without accounting
	 * for them, which bounds how far the finalized archive may legitimately fall short
	 * of what was tracked as added (#735).
	 *
	 * The files_added_total tally is only written back once a batch returns, while the
	 * entries themselves reach disk on the flushes inside that batch. A slice killed mid-close
	 * therefore leaves the archive holding entries no checkpoint knows about, and the
	 * retry re-archives exactly those files. Every one of them either lands in the same
	 * part and replaces its earlier copy (no new entry, but counted as added -- the
	 * shortfall this allowance covers) or lands in a later part and duplicates it (an
	 * entry surplus, already tolerated). So the gap measured here is an upper bound on
	 * the shortfall that re-archiving can produce, and anything beyond it is not
	 * explained by this event and must still fail the backup.
	 *
	 * Reading every part's central directory costs about what the final verification
	 * pass costs, and only happens on a resume that follows an interrupted close, so it
	 * is not on any hot path. An unreadable part makes the measurement inconclusive and
	 * yields no allowance at all, keeping the strict verdict rather than guessing.
	 *
	 * @since 1.0.0
	 *
	 * @param ArchiveHandlerInterface $handler             Archive handler, for count_entries().
	 * @param string                  $archive_path        Final archive path the building parts derive from.
	 * @param int                     $files_added_total   Files tracked as added as of the last persisted checkpoint.
	 * @param int                     $rearchive_allowance Allowance banked by earlier interrupted hand-offs.
	 * @return int Entries on disk that no checkpoint accounts for; 0 when there are none
	 *             or the archive could not be read conclusively.
	 */
	private function measure_rearchive_allowance( ArchiveHandlerInterface $handler, string $archive_path, int $files_added_total, int $rearchive_allowance ): int {
		$entries_on_disk = 0;
		for ( $part = 1; ; $part++ ) {
			$part_path = PartPathNaming::for_part( $archive_path . '.building', $part );
			\clearstatcache( true, $part_path );
			if ( ! \file_exists( $part_path ) ) {
				break;
			}
			$part_entries = $handler->count_entries( $part_path );
			if ( $part_entries < 0 ) {
				return 0;
			}
			$entries_on_disk += $part_entries;
		}

		return max( 0, $entries_on_disk - $this->implied_entry_count( $files_added_total, $rearchive_allowance ) );
	}

	/**
	 * How many archive entries the job's own counters say the archive holds (#735).
	 *
	 * The files_added_total tally counts successful adds, which is not the same as
	 * entries: an add that replaced an entry the part already held produced none. Subtracting every such
	 * replacement would be wrong too, though, because a replacement that overwrote an
	 * entry a killed slice had written is paying off an entry that was never counted in
	 * the first place -- the pair nets out to one entry and one add, exactly as a clean
	 * add would. So only replacements beyond the uncounted entries left on disk are a
	 * genuine over-count. With no interrupted hand-off both terms are zero and this is
	 * plain files_added_total, as it always was.
	 *
	 * @since 1.0.0
	 *
	 * @param int $files_added_total   Files tracked as added.
	 * @param int $rearchive_allowance Uncounted entries a killed slice left on disk.
	 * @return int Entry count the counters imply.
	 */
	private function implied_entry_count( int $files_added_total, int $rearchive_allowance ): int {
		return $files_added_total - max( 0, $this->entries_replaced_total - $rearchive_allowance );
	}

	/**
	 * Record a timed archive close with ArchiveOperationEstimator and the job log.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $basis_bytes     Disk-size basis of the close (pre-close part size plus committed bytes).
	 * @param float  $duration        Wall-clock seconds the close took.
	 * @param string $job_id          Job ID; empty string skips the log line.
	 * @param int    $increment_bytes Buffered bytes this close committed (the flush increment B, #689).
	 * @return void
	 */
	private function record_close_sample( int $basis_bytes, float $duration, string $job_id, int $increment_bytes = 0 ): void {
		$accepted = ArchiveOperationEstimator::record_close_duration( $basis_bytes, $duration, $increment_bytes );
		if ( $accepted ) {
			// Descriptive copy for HostPerformanceProfile's summary (support bundle, job
			// log, dashboard) so it stays visible without every consumer needing to know
			// about ArchiveOperationEstimator (#665). Gated on the same acceptance the
			// estimator itself applied, so a sample too small to matter there does not
			// skew this copy either.
			HostPerformanceProfile::record_close_throughput_sample( $duration / ( $basis_bytes / ( 1024 * 1024 ) ) );
			// Feeds the files-phase health-advisory degradation signal (#608) with the same
			// timing already measured here, instead of the time-windowed sampling that the
			// advisor falls back to when there isn't yet enough close history.
			$this->status->record_archive_close_sample( $basis_bytes, $duration );
		}
		// Logged unconditionally (cheap, low-frequency) so the extreme-site benchmark
		// harness (plugin#524 / docker-dev#80) can extract individual close durations
		// from the job log without needing BACKUPRIDGE_DEBUG or a separate instrumentation path.
		if ( '' !== $job_id ) {
			$this->status->log(
				$job_id,
				'info',
				sprintf( 'Archive close: %.3fs (basis %s)', $duration, size_format( $basis_bytes, 2 ) )
			);
		}
	}

	/**
	 * Recompute the archive part-size cap once this run has recorded enough close
	 * samples for the estimate to be trusted, so a fresh host self-corrects during
	 * its first job instead of only benefiting the next one (#665).
	 *
	 * Part size is decided once at the top of backup() from whatever estimate exists
	 * when the slice starts; on a host with no prior history that is the conservative
	 * default, no matter how wrong it turns out to be. Archive parts are independent
	 * compute_embed_part_size()), so nothing stops later parts from using a better
	 * estimate once one exists. This fires at most once per job:
	 * has_stable_close_estimate() only flips false -> true once (it is host-lifetime,
	 * not per-job), and the checkpoint flag below stops every later close from
	 * re-checking a threshold that has already fired.
	 *
	 * @since 1.0.0
	 *
	 * @param ArchiveHandlerInterface $handler        Archive handler instance; receives the new cap via set_max_size() when applied.
	 * @param int                     $max_size_bytes Currently active part-size cap in bytes; updated in place when recomputed.
	 * @param int                     $max_size_mb    User-configured max part size in MB (the un-derived setting).
	 * @param array<string, mixed>    $checkpoints    Job checkpoints; updated in place and persisted.
	 * @param string                  $job_id         Job ID.
	 * @return void
	 */
	private function maybe_recompute_mid_job_cap( ArchiveHandlerInterface $handler, int &$max_size_bytes, int $max_size_mb, array &$checkpoints, string $job_id ): void {
		if ( $this->part_size_pinned ) {
			return;
		}
		if ( ! empty( $checkpoints['archive_mid_job_cap_checked'] ) ) {
			return;
		}
		if ( ! ArchiveOperationEstimator::has_stable_close_estimate() ) {
			return;
		}
		$checkpoints['archive_mid_job_cap_checked'] = true;

		$recomputed = ArchiveOperationEstimator::compute_max_part_bytes(
			$this->resumption->get_slice_budget_seconds(),
			$max_size_mb * 1024 * 1024
		);

		// Damp: a recompute landing within the margin of what is already active is
		// noise, not a real correction -- skip applying and logging it, but still
		// persist the checked flag so this does not re-run on the next close.
		$changed_enough = $max_size_bytes <= 0
			|| abs( $recomputed - $max_size_bytes ) > $max_size_bytes * self::MID_JOB_CAP_CHANGE_MARGIN;
		if ( ! $changed_enough ) {
			$this->persist_checkpoints( $job_id, $checkpoints, true );
			return;
		}

		$previous_bytes = $max_size_bytes;
		$max_size_bytes = $recomputed;
		$handler->set_max_size( $max_size_bytes );

		$part_size_bound_by = ArchiveOperationEstimator::part_size_bound_by( $this->resumption->get_slice_budget_seconds(), $max_size_mb * 1024 * 1024 );
		$this->status->set_part_size_at_floor(
			'safety_cap' === $part_size_bound_by
				&& ArchiveOperationEstimator::is_part_size_at_floor( $max_size_bytes )
		);

		if ( $max_size_bytes < $max_size_mb * 1024 * 1024 ) {
			// Same provenance the job-start narrowing records (#1027/#961): a mid-run
			// recompute replaces that entry wholesale, so omitting the evidence basis
			// and the slice it was derived against here would silently drop both.
			$checkpoints['effective_limits']['archive_max_size_mb'] = [
				'configured'        => $max_size_mb,
				'effective'         => (int) round( $max_size_bytes / ( 1024 * 1024 ) ),
				'bound_by'          => $part_size_bound_by,
				'close_fit_basis'   => ArchiveOperationEstimator::close_fit_tolerance_basis( $this->resumption->get_slice_budget_seconds() ),
				'close_fit_seconds' => ArchiveOperationEstimator::close_fit_tolerance_seconds( $this->resumption->get_slice_budget_seconds() ),
			];
		}

		$this->status->log(
			$job_id,
			'info',
			sprintf(
				/* translators: 1: previous effective part size, 2: new effective part size, 3: measured close throughput in seconds per MB */
				__( 'Archive part size recalculated mid-run: %1$s -> %2$s, now that this run has recorded a stable measured close throughput (%3$.2f s/MB).', 'backupridge' ),
				size_format( $previous_bytes, 2 ),
				size_format( $max_size_bytes, 2 ),
				ArchiveOperationEstimator::get_close_seconds_per_mb()
			)
		);

		$this->persist_checkpoints( $job_id, $checkpoints, true );
	}

	/**
	 * Embed one bounded, checkpointable part of a chunked database-embed (#492).
	 *
	 * Reads a $part_size byte range starting at $offset from the source .sql dump into a
	 * small scratch part file, embeds that part as its own archive entry (add_file() +
	 * end_batch(), timed to refine ArchiveOperationEstimator's throughput estimate with
	 * frequent small samples instead of one large one), then deletes the scratch file.
	 * Never throws; a failed read or write is reported via the return value so the caller
	 * can decide whether to retry the same range rather than silently losing it.
	 *
	 * @since 1.0.0
	 *
	 * @param ArchiveHandlerInterface $handler    Archive handler instance.
	 * @param string                  $db_file    Path to the source .sql dump.
	 * @param string                  $temp_dir   Directory for the scratch part file.
	 * @param string                  $base_name  Backup base name (drives the archive-entry name).
	 * @param int                     $offset     Byte offset into $db_file to start reading from.
	 * @param int                     $part_size  Target chunk size in bytes (frozen db_embed_part_size).
	 * @param int                     $part_index Part number; drives the archive-entry suffix (zero-padded).
	 * @return array{0: bool, 1: int} [written, bytes_read]. bytes_read is 0 when written is false.
	 */
	private function embed_database_chunk( ArchiveHandlerInterface $handler, string $db_file, string $temp_dir, string $base_name, int $offset, int $part_size, int $part_index ): array {
		$remaining = (int) \filesize( $db_file ) - $offset;
		if ( $remaining <= 0 ) {
			return [ false, 0 ];
		}
		$chunk_bytes = min( $part_size, $remaining );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Byte-range read required for chunked embed.
		$source = \fopen( $db_file, 'rb' );
		if ( false === $source ) {
			return [ false, 0 ];
		}
		\fseek( $source, $offset );
		$chunk = \fread( $source, $chunk_bytes );
		\fclose( $source );
		if ( false === $chunk || '' === $chunk ) {
			return [ false, 0 ];
		}

		$part_suffix    = sprintf( '%03d', $part_index );
		$part_name      = 'database/' . $base_name . '_database.sql.part' . $part_suffix;
		$part_temp_path = $temp_dir . '/' . $base_name . '_database.sql.part' . $part_suffix . '.tmp';
		$bytes_written  = \file_put_contents( $part_temp_path, $chunk );
		if ( false === $bytes_written || $bytes_written < \strlen( $chunk ) ) {
			// A short write (disk full/quota) leaves a truncated scratch file; discard it
			// rather than embedding a corrupt database chunk into the archive (#1097).
			if ( \file_exists( $part_temp_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Scratch part file cleanup.
				\unlink( $part_temp_path );
			}
			return [ false, 0 ];
		}

		// Basis is the rewrite cost end_batch() actually pays: the part's pre-close
		// on-disk size plus what this chunk commits, not the chunk alone. end_batch()
		// rewrites the whole current part regardless of how little was just added, so
		// billing only the chunk's bytes against its duration understated the true
		// per-MB cost by up to two orders of magnitude once a part grew large -- the
		// #577 misattribution that collapsed compute_embed_part_size() to its floor.
		$basis_bytes = $handler->get_current_part_disk_size() + \strlen( $chunk );

		$embed_started  = \microtime( true );
		$entries_before = $handler->get_open_part_entry_count();
		$written        = $handler->add_file( $part_temp_path, $part_name, true );
		if ( $written ) {
			// A retried chunk re-uses its part name, so this add can replace the entry an
			// interrupted slice already wrote instead of creating a new one (#735).
			$this->note_add_replaced_existing_entry( $handler, $entries_before, $part_name );
		}
		// The chunk is committed before a split fires the part-finished hook, so a rolling
		// upload that yields there is held until the embed loop has saved the advanced
		// offset (#1531); otherwise the chunk was embedded again into the next part.
		$this->defer_upload_yield(
			static function () use ( $handler ): void {
				$handler->end_batch();
			}
		);
		ArchiveOperationEstimator::record_embed_duration( $basis_bytes, \microtime( true ) - $embed_started );

		if ( \file_exists( $part_temp_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Scratch part file cleanup.
			\unlink( $part_temp_path );
		}

		return [ (bool) $written, \strlen( $chunk ) ];
	}

	/**
	 * Calculate adaptive flush threshold based on archive fill level.
	 *
	 * When the archive is mostly empty, we flush rarely (large threshold) to reduce
	 * expensive ZIP close/reopen cycles. As the archive fills toward the split point,
	 * the threshold shrinks so we detect the split threshold accurately.
	 *
	 * @since 1.4.5
	 *
	 * @param ArchiveHandlerInterface $handler        Archive handler instance.
	 * @param int                     $max_size_bytes Maximum archive size in bytes (0 = no splitting).
	 * @return int Flush threshold in bytes.
	 */
	private function calculate_flush_threshold( ArchiveHandlerInterface $handler, int $max_size_bytes ): int {
		if ( 0 === $max_size_bytes ) {
			return PHP_INT_MAX;
		}

		$current_size = $handler->get_size();
		$fill_ratio   = $current_size / $max_size_bytes;

		if ( $fill_ratio < 0.5 ) {
			$threshold = max( 50 * 1024 * 1024, (int) ( $max_size_bytes * 0.30 ) );
		} elseif ( $fill_ratio < 0.8 ) {
			$threshold = max( 20 * 1024 * 1024, (int) ( $max_size_bytes * 0.20 ) );
		} else {
			$threshold = max( 10 * 1024 * 1024, (int) ( $max_size_bytes * 0.10 ) );
		}

		// Cap the threshold so one flush cannot push the current part past max_size.
		// get_current_part_disk_size() is the post-close (on-disk) size; in-flight
		// ZipArchive additions are not yet reflected, so remaining is accurate.
		// For CM_STORE files (images) compressed ≈ uncompressed, so the threshold in
		// uncompressed bytes maps 1:1 to archive growth. Using half the remaining space
		// ensures end_batch() fires with enough headroom for the 95% split ceiling.
		$current_part_size = $handler->get_current_part_disk_size();
		$remaining         = $max_size_bytes - $current_part_size;
		if ( $remaining < $threshold ) {
			$threshold = max( 1 * 1024 * 1024, (int) ( $remaining * 0.5 ) );
		}

		return (int) apply_filters( 'backupridge_file_flush_threshold', $threshold );
	}

	/**
	 * Check for a user abort right after a hand-off checkpoint is persisted, before the
	 * "stopping and scheduling resumption" log/call.
	 *
	 * The abort flag can flip true between the loop-top abort_check() and a later
	 * should_resume()/memory-low/budget hand-off in the same iteration. Without this
	 * check the slice would log "stopping and scheduling resumption" and call
	 * schedule_resumption(), which silently no-ops on an aborted job (#550) — leaving a
	 * misleading final log line, and (via the update_phase_progress()/force_persist()
	 * calls that normally follow) still eligible to fire a health advisory after the
	 * stop was already recorded.
	 *
	 * @param string        $job_id      Job ID.
	 * @param callable|null $abort_check Optional abort-check callback.
	 * @return bool True if abort was requested (caller must throw BackupAbortedException).
	 */
	private function abort_requested_after_handoff_checkpoint( string $job_id, ?callable $abort_check ): bool {
		if ( null === $abort_check || ! $abort_check() ) {
			return false;
		}
		$this->status->force_persist();
		$this->status->log( $job_id, 'info', __( 'Abort requested; not scheduling resumption.', 'backupridge' ) );
		return true;
	}

	/**
	 * Persist checkpoints with throttle and retry
	 *
	 * Writes at most once per CHECKPOINT_THROTTLE_INTERVAL seconds unless $force is true.
	 * Force when opening archive, scheduling resumption, or completing a component.
	 *
	 * Every persisted write is also stamped with a kill-forensics breadcrumb (#1219):
	 * elapsed time, peak memory, and a short activity description, so that if this is
	 * the last checkpoint the watchdog ever sees (the host silently killed the process
	 * before a voluntary hand-off), it can classify the kill as memory-suspect or
	 * time-suspect from real per-slice data instead of guessing. Piggybacks on this
	 * existing write -- no new hot-path writes.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $job_id                   Job ID.
	 * @param array       $checkpoints              Checkpoint data.
	 * @param bool        $force                    If true, persist regardless of throttle.
	 * @param string|null $stall_request_fingerprint Optional. When set, stored so the next run can detect identical checkpoint fingerprints (stall guard).
	 * @return void
	 */
	private function persist_checkpoints( string $job_id, array $checkpoints, bool $force, ?string $stall_request_fingerprint = null ): void {
		$now = \microtime( true );
		if ( ! $force && $this->last_checkpoint_persist_time > 0 ) {
			$elapsed = $now - $this->last_checkpoint_persist_time;
			if ( $elapsed < self::CHECKPOINT_THROTTLE_INTERVAL ) {
				return;
			}
		}
		if ( null !== $stall_request_fingerprint && '' !== $stall_request_fingerprint ) {
			$checkpoints['stall_last_http_start_fingerprint'] = $stall_request_fingerprint;
		}
		if ( null !== $this->identity_manifest_tracking ) {
			// Committed in the same write as the cursor, so a resume can trim the
			// manifest back to exactly what that cursor covers (#1482).
			\clearstatcache( true, $this->identity_manifest_tracking['path'] );
			$checkpoints[ $this->identity_manifest_tracking['key'] ] = \file_exists( $this->identity_manifest_tracking['path'] )
				? (int) \filesize( $this->identity_manifest_tracking['path'] )
				: 0;
		}
		$checkpoints = KillForensics::stamp(
			$checkpoints,
			$this->resumption->get_elapsed_seconds(),
			KillForensics::describe_archive_activity( $checkpoints, self::CHECKPOINT_ARCHIVE_PART ),
			$this->memory
		);
		OptionPersistence::persist_with_retry( 'backupridge_checkpoints_' . $job_id, $checkpoints, false );
		$this->last_checkpoint_persist_time = $now;
	}

	/**
	 * Build a stable fingerprint of file-phase progress for stall detection.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $checkpoints Raw checkpoint option.
	 * @return string MD5 hex digest.
	 */
	private function build_checkpoint_stall_fingerprint( array $checkpoints ): string {
		$payload = [];
		foreach ( $checkpoints as $key => $value ) {
			if ( ! \is_string( $key ) ) {
				continue;
			}
			if ( 1 === \preg_match( '/^files_[a-z0-9_]+_(batch|offset)$/', $key ) ) {
				$payload[ $key ] = $value;
			}
		}
		$part_key = self::CHECKPOINT_ARCHIVE_PART;
		if ( \array_key_exists( $part_key, $checkpoints ) ) {
			$payload[ $part_key ] = $checkpoints[ $part_key ];
		}
		\ksort( $payload );

		$json = \function_exists( 'wp_json_encode' ) ? \wp_json_encode( $payload ) : \json_encode( $payload );
		if ( ! \is_string( $json ) ) {
			$json = '';
		}

		return \md5( $json );
	}

	/**
	 * Record files processed in this slice for auto-tuning batch size on next run.
	 *
	 * @param int $files_this_slice Number of files processed in this execution slice.
	 * @return void
	 */
	private function record_auto_tune( int $files_this_slice ): void {
		if ( $files_this_slice <= 0 ) {
			return;
		}
		OptionPersistence::persist_with_retry( 'backupridge_auto_tune', [ 'last_slice_files' => $files_this_slice ], false );
	}

	/**
	 * Canonical list of file components a job can process (excludes 'database',
	 * which has its own identity path). Single source of truth so a per-slice
	 * subset like $component_index -- deliberately narrowed to exclude components
	 * a prior segment already finished (#603) -- is never mistaken for "every
	 * component this job touched" by identity embed/verify/cleanup call sites (#1409).
	 *
	 * @since 1.45.1
	 *
	 * @return string[]
	 */
	private function get_file_component_keys(): array {
		return [ 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
	}

	/**
	 * Every file component enabled for this job, regardless of which of them
	 * a prior resumption segment already finished. Unlike array_keys() on the
	 * scan-cache $component_index (which only ever holds components still
	 * pending this slice, see #603), this stays complete across every slice of
	 * a multi-resumption job -- the identity manifest .dat file for an
	 * already-finished component still sits on disk and still needs to be
	 * embedded, verified, and cleaned up at finalize time (#1409).
	 *
	 * @since 1.45.1
	 *
	 * @param array<string, bool> $components Enabled components from job.
	 * @return string[]
	 */
	private function get_enabled_file_component_keys( array $components ): array {
		return array_values(
			array_filter(
				$this->get_file_component_keys(),
				static function ( string $component ) use ( $components ): bool {
					return ! empty( $components[ $component ] );
				}
			)
		);
	}

	/**
	 * Check if any file components (non-database) are enabled
	 *
	 * @param array<string, bool> $components Component configuration.
	 * @return bool True if any file components are enabled.
	 */
	private function has_file_components( array $components ): bool {
		foreach ( $components as $component => $enabled ) {
			if ( $enabled && 'database' !== $component ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Compute total bytes for the files phase (DB + all file components) for progress display.
	 *
	 * Used to set bytes_total so "Data: X / Y" reflects known size. Call after each component
	 * scan so the total grows as we progress (db + themes + plugins + …).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>|null                                             $manifest         Loaded scan manifest or null.
	 * @param array<string, array{root: string, file_count: int, total_size?: int}> $component_index Component summaries (from manifest and/or fresh scan).
	 * @param array<string, bool>                                                   $components       Enabled components from job.
	 * @param array<string, mixed>                                                  $job              Job config (temp_dir, etc.).
	 * @return int Total bytes (database + file components).
	 */
	private function compute_bytes_total_for_files_phase( $manifest, array $component_index, array $components, array $job ): int {
		$total = 0;
		foreach ( $this->get_file_component_keys() as $c ) {
			if ( empty( $components[ $c ] ) ) {
				continue;
			}
			if ( null !== $manifest && isset( $manifest['components'][ $c ] ) ) {
				$total += $this->get_component_total_size( $manifest['components'][ $c ], (int) ( $manifest['version'] ?? 1 ) );
			} elseif ( isset( $component_index[ $c ] ) ) {
				$total += (int) ( $component_index[ $c ]['total_size'] ?? 0 );
			}
		}
		if ( ! empty( $components['database'] ) ) {
			$temp_dir  = $this->resolve_temp_dir( $job );
			$job_id    = $job['id'] ?? '';
			$base_name = ! empty( $job['backup_name'] ) ? (string) $job['backup_name'] : $job_id;
			$db_file   = ( '' !== $temp_dir && '' !== $base_name ) ? $temp_dir . '/' . $base_name . '_database.sql' : '';
			if ( '' !== $db_file && \file_exists( $db_file ) ) {
				$total += (int) \filesize( $db_file );
			}
		}
		return $total;
	}

	/**
	 * Get total byte size for a component from manifest comp_data (v1 or v2).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $comp_data Component data from manifest.
	 * @param int                  $version   Manifest version (1 = has 'files', 2 = has 'total_size').
	 * @return int Total size in bytes.
	 */
	private function get_component_total_size( array $comp_data, int $version = 2 ): int {
		if ( isset( $comp_data['total_size'] ) ) {
			return (int) $comp_data['total_size'];
		}
		if ( 1 === $version && isset( $comp_data['files'] ) && is_array( $comp_data['files'] ) ) {
			return (int) array_sum( array_column( $comp_data['files'], 'size' ) );
		}
		return 0;
	}

	/**
	 * Minimum file count before a component's largest-subdirectory summary is logged.
	 * Below this, the summary adds noise without helping identify bloat.
	 */
	private const TOP_SUBDIR_MIN_FILES = 5000;

	/**
	 * Subdirectories of BackupRidge's own storage reported as their own category in the
	 * exclusion disclosure, in display order. Anything else under a storage root (or in a
	 * root the plugin can no longer resolve) is tallied as 'other' (#606). 'current_job_tmp'
	 * is never a real path segment -- it's assigned in categorize_own_storage_exclusions()
	 * to files under 'tmp' that belong to the currently running job, not a filesystem name (#803).
	 */
	private const OWN_STORAGE_CATEGORIES = [ 'backups', 'tmp', 'current_job_tmp', 'logs' ];

	/**
	 * Log how many files a component's scan excluded via built-in (plugin-shipped)
	 * exclusion patterns, so a version that adds/changes a default (e.g. the 1.28.7
	 * uploads-webpc exclusion, which silently dropped 70,645 files on one site and was
	 * mistaken for data loss) is self-explanatory from the log alone (#404). Custom
	 * user patterns and the size-limit exclusion are not included — those are choices
	 * the user already made.
	 *
	 * Files excluded because they live in BackupRidge's own backup/temp storage are
	 * called out in a separate line rather than folded into the generic
	 * cache/node_modules/other-plugin bucket (#534): a site with a large number here has
	 * leaked temp files from failed jobs or retained local backups piling up, which reads
	 * as "go check your local backup retention / failed jobs", not as unexplained data
	 * loss the way an unqualified 80+ GB "built-in patterns" figure did in the field.
	 *
	 * That own-storage line is broken down by the subtree each file came from (#606).
	 * A single combined figure mixes three unrelated things — retained backups working
	 * exactly as configured, genuine leftover job debris, and log files — under wording
	 * that implies the whole number may be a problem: on one field site 85% of a reported
	 * 3.62 GB was legitimate retention, while the 550 MB of orphaned temp data that did
	 * warrant attention was invisible inside the aggregate. The "go look at this" advice
	 * is therefore attached only to the leftover-temp category.
	 *
	 * @since 1.0.0
	 *
	 * @param string                                       $job_id                     Job ID.
	 * @param string                                       $component                  Component name.
	 * @param int                                          $excluded_builtin_count     Number of files excluded by generic built-in patterns.
	 * @param int                                          $excluded_builtin_bytes     Total size of those excluded files.
	 * @param int                                          $excluded_own_storage_count Number of files excluded because they live in BackupRidge's own backup/temp storage.
	 * @param int                                          $excluded_own_storage_bytes Total size of those excluded files.
	 * @param array<string, array{count: int, bytes: int}> $own_storage_breakdown    Per-category tallies from categorize_own_storage_exclusions().
	 * @return void
	 */
	private function log_builtin_exclusions( string $job_id, string $component, int $excluded_builtin_count, int $excluded_builtin_bytes, int $excluded_own_storage_count = 0, int $excluded_own_storage_bytes = 0, array $own_storage_breakdown = [] ): void {
		if ( $excluded_own_storage_count > 0 ) {
			$this->log_own_storage_exclusions( $job_id, $component, $excluded_own_storage_count, $excluded_own_storage_bytes, $own_storage_breakdown );
		}

		if ( $excluded_builtin_count <= 0 ) {
			return;
		}

		$this->status->log(
			$job_id,
			'info',
			sprintf(
				/* translators: 1: component name, 2: number of files excluded, 3: human-readable size excluded. */
				__( 'Component %1$s: excluded %2$d files (%3$s) by built-in patterns (cache, node_modules, other backup plugins, uploads-webpc, etc.)', 'backupridge' ),
				$component,
				$excluded_builtin_count,
				size_format( $excluded_builtin_bytes, 2 )
			)
		);
	}

	/**
	 * Emit the own-storage disclosure: one line giving the total plus a per-category
	 * breakdown, and — only when there is leftover job temp data — a second line pointing
	 * at the one category that ever indicates a problem (#606).
	 *
	 * @since 1.0.0
	 *
	 * @param string                                       $job_id    Job ID.
	 * @param string                                       $component Component name.
	 * @param int                                          $count     Total own-storage files excluded.
	 * @param int                                          $bytes     Total size of those files.
	 * @param array<string, array{count: int, bytes: int}> $breakdown Per-category tallies, in display order.
	 * @return void
	 */
	private function log_own_storage_exclusions( string $job_id, string $component, int $count, int $bytes, array $breakdown ): void {
		$parts = [];
		foreach ( $breakdown as $category => $totals ) {
			$parts[] = sprintf(
				/* translators: 1: category name (e.g. "retained backups"), 2: number of files, 3: human-readable size. */
				__( '%1$s %2$d files (%3$s)', 'backupridge' ),
				self::own_storage_category_label( (string) $category ),
				$totals['count'],
				size_format( $totals['bytes'], 2 )
			);
		}

		if ( empty( $parts ) ) {
			// No usable breakdown (own-storage roots undeterminable, e.g. a filter removed the
			// patterns) — still disclose the total, but without implying it is a problem.
			$this->status->log(
				$job_id,
				'info',
				sprintf(
					/* translators: 1: component name, 2: number of files excluded, 3: human-readable size excluded. */
					__( 'Component %1$s: excluded %2$d files (%3$s) from BackupRidge\'s own backup/temp storage (retained local backups, job temp data and logs)', 'backupridge' ),
					$component,
					$count,
					size_format( $bytes, 2 )
				)
			);
			return;
		}

		$this->status->log(
			$job_id,
			'info',
			sprintf(
				/* translators: 1: component name, 2: number of files excluded, 3: human-readable size excluded, 4: comma-separated per-category breakdown. */
				__( 'Component %1$s: excluded %2$d files (%3$s) from BackupRidge\'s own backup/temp storage: %4$s', 'backupridge' ),
				$component,
				$count,
				size_format( $bytes, 2 ),
				implode( ', ', $parts )
			)
		);

		// Retained backups matching the configured retention, log files, and the running
		// job's own working data (categorized separately, #803) are not warnings — only
		// leftover temp data from a *different*, failed or interrupted job is, so the
		// advice rides on that row alone.
		if ( empty( $breakdown['tmp'] ) ) {
			return;
		}

		$this->status->log(
			$job_id,
			'info',
			sprintf(
				/* translators: 1: component name, 2: number of leftover temp files, 3: human-readable size. */
				__( 'Component %1$s: of that, %2$d files (%3$s) is leftover temp data in tmp/ from failed or interrupted jobs -- check recent job failures if this is large; the other categories are expected.', 'backupridge' ),
				$component,
				$breakdown['tmp']['count'],
				size_format( $breakdown['tmp']['bytes'], 2 )
			)
		);
	}

	/**
	 * Translate an own-storage category key into the label used in the log line.
	 *
	 * @since 1.0.0
	 *
	 * @param string $category Category key from categorize_own_storage_exclusions().
	 * @return string Human-readable label.
	 */
	private static function own_storage_category_label( string $category ): string {
		switch ( $category ) {
			case 'backups':
				return __( 'retained backups', 'backupridge' );
			case 'tmp':
				return __( 'leftover job temp', 'backupridge' );
			case 'current_job_tmp':
				return __( 'current job working data', 'backupridge' );
			case 'logs':
				return __( 'logs', 'backupridge' );
			default:
				return __( 'other', 'backupridge' );
		}
	}

	/**
	 * Split a list of own-storage-excluded files into the subtrees they came from, so the
	 * disclosure line can distinguish retained backups (working as configured) from
	 * leftover job temp data (the only category that indicates a problem) and log files,
	 * rather than reporting one aggregate that mixes all three (#606).
	 *
	 * Files under a root but not in a recognised subdirectory, and files matching no root
	 * at all, land in 'other' so the per-category counts always sum to the reported total.
	 *
	 * The currently running job's own temp directory (its DB dump, in-progress archive
	 * parts) lives under 'tmp/' too, but it isn't debris from a *failed* job -- it's this
	 * run's own working data, growing as the run proceeds. Without a carve-out it lands in
	 * 'tmp' alongside genuine orphaned temp dirs and triggers the "check recent job
	 * failures" advice on every healthy run with a sizeable DB export. When
	 * $current_job_temp_dir is given, files under it are tallied as 'current_job_tmp'
	 * instead of 'tmp' (#803).
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{path: string, size: int}> $files                Own-storage-excluded files.
	 * @param string[]                                   $roots                Own-storage directory prefixes, each with a trailing slash.
	 * @param string                                     $current_job_temp_dir Optional. Absolute path to the running job's own temp directory.
	 * @return array<string, array{count: int, bytes: int}> Non-empty categories keyed by name, in display order.
	 */
	public static function categorize_own_storage_exclusions( array $files, array $roots, string $current_job_temp_dir = '' ): array {
		// Longest root first, so a custom local backup base nested inside the legacy
		// uploads/backupridge/ root is categorised against its own subtree.
		usort( $roots, static fn( string $a, string $b ) => strlen( $b ) <=> strlen( $a ) );

		$current_job_temp_dir = '' !== $current_job_temp_dir
			? rtrim( wp_normalize_path( $current_job_temp_dir ), '/' ) . '/'
			: '';

		$totals = [];
		foreach ( $files as $file ) {
			$path     = wp_normalize_path( $file['path'] );
			$category = 'other';

			foreach ( $roots as $root ) {
				if ( ! str_starts_with( $path, $root ) ) {
					continue;
				}
				$relative = substr( $path, strlen( $root ) );
				$slash    = strpos( $relative, '/' );
				$segment  = ( false === $slash ) ? '' : substr( $relative, 0, $slash );
				if ( in_array( $segment, self::OWN_STORAGE_CATEGORIES, true ) ) {
					$category = $segment;
				}
				break;
			}

			if ( 'tmp' === $category && '' !== $current_job_temp_dir && str_starts_with( $path, $current_job_temp_dir ) ) {
				$category = 'current_job_tmp';
			}

			if ( ! isset( $totals[ $category ] ) ) {
				$totals[ $category ] = [ 'count' => 0, 'bytes' => 0 ];
			}
			++$totals[ $category ]['count'];
			$totals[ $category ]['bytes'] += (int) $file['size'];
		}

		// Fixed display order so the line reads the same way on every site and every run.
		$ordered = [];
		foreach ( array_merge( self::OWN_STORAGE_CATEGORIES, [ 'other' ] ) as $category ) {
			if ( isset( $totals[ $category ] ) ) {
				$ordered[ $category ] = $totals[ $category ];
			}
		}

		return $ordered;
	}

	/**
	 * Log the subdirectories contributing the most files in a component, so the user
	 * can spot bloat (caches, other plugins' backups, logs) and add an exclusion to
	 * speed up backups. Only emitted for components large enough to matter (#261).
	 *
	 * @since 1.0.0
	 *
	 * @param string                                     $job_id    Job ID.
	 * @param string                                     $component Component name.
	 * @param string                                     $root      Component root directory.
	 * @param array<int, array{path: string, size: int}> $files     Scanned files.
	 * @return void
	 */
	private function log_top_subdirectories( string $job_id, string $component, string $root, array $files ): void {
		if ( count( $files ) < self::TOP_SUBDIR_MIN_FILES ) {
			return;
		}

		$top_dirs = self::compute_top_subdirectories( $files, $root, 5 );
		if ( empty( $top_dirs ) ) {
			return;
		}

		$parts = [];
		foreach ( $top_dirs as $dir => $file_count ) {
			$parts[] = sprintf( '%s (%d)', $dir, $file_count );
		}

		$this->status->log(
			$job_id,
			'info',
			sprintf(
				/* translators: 1: component name, 2: comma-separated "directory (file count)" list. */
				__( 'Component %1$s: largest subdirectories by file count: %2$s', 'backupridge' ),
				$component,
				implode( ', ', $parts )
			)
		);
	}

	/**
	 * Tally files by their first-level subdirectory under the component root and
	 * return the busiest ones in descending order. Files directly under the root are
	 * grouped under "(root)". Pure helper for log_top_subdirectories() (#261).
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{path: string, size: int}> $files Scanned files.
	 * @param string                                     $root  Component root directory.
	 * @param int                                        $limit Maximum number of entries to return.
	 * @return array<string, int> Map of subdirectory name to file count, highest first.
	 */
	private static function compute_top_subdirectories( array $files, string $root, int $limit ): array {
		$root_norm = rtrim( wp_normalize_path( $root ), '/' ) . '/';
		$counts    = [];

		foreach ( $files as $file ) {
			$path = wp_normalize_path( $file['path'] );
			$rel  = str_starts_with( $path, $root_norm ) ? substr( $path, strlen( $root_norm ) ) : $path;

			$slash = strpos( $rel, '/' );
			$top   = ( false === $slash ) ? '(root)' : substr( $rel, 0, $slash );

			$counts[ $top ] = ( $counts[ $top ] ?? 0 ) + 1;
		}

		arsort( $counts );

		return array_slice( $counts, 0, max( 1, $limit ), true );
	}

	/**
	 * Scan a component directory and apply component-specific exclusion filters
	 *
	 * @since 1.0.0
	 *
	 * @param string                $component            Component name.
	 * @param string                $root                 Component root directory.
	 * @param ExclusionManager|null $exclusion_override   Optional. Exclusion rules override for this scan.
	 * @param string                $current_job_temp_dir Optional. Absolute path to the running job's own temp directory (#803).
	 * @return array{files: array<int, array{path: string, size: int}>, excluded_builtin_count: int, excluded_builtin_bytes: int, excluded_own_storage_count: int, excluded_own_storage_bytes: int, excluded_own_storage_breakdown: array<string, array{count: int, bytes: int}>} Filtered file list plus built-in-exclusion stats (#404, #474, #534, #606).
	 */
	private function scan_and_filter_component( string $component, string $root, ?ExclusionManager $exclusion_override = null, string $current_job_temp_dir = '' ): array {
		$scan_result = $this->scanner->scan( $root, $exclusion_override );
		$keep        = $this->component_scope_predicate( $component );

		$files = null === $keep ? $scan_result['files'] : array_values( array_filter( $scan_result['files'], $keep ) );

		// The built-in-exclusion disclosure (#404) must reflect only the files that would
		// otherwise have landed in *this* component, not the whole scanned tree — otherwise
		// wp_content_other and wp_core both report every excluded file under their (wider)
		// scan roots, double-counting the same files and wildly overstating what's missing (#474).
		$excluded_builtin_files = null === $keep
			? $scan_result['excluded_builtin_files']
			: array_values( array_filter( $scan_result['excluded_builtin_files'], $keep ) );

		// Same scoping applies to the own-storage bucket (#534).
		$excluded_own_storage_files = null === $keep
			? $scan_result['excluded_own_storage_files']
			: array_values( array_filter( $scan_result['excluded_own_storage_files'], $keep ) );

		$excluded_builtin_count = count( $excluded_builtin_files );
		$excluded_builtin_bytes = array_sum( array_column( $excluded_builtin_files, 'size' ) );

		$excluded_own_storage_count = count( $excluded_own_storage_files );
		$excluded_own_storage_bytes = array_sum( array_column( $excluded_own_storage_files, 'size' ) );

		return [
			'files'                          => $files,
			'excluded_builtin_count'         => $excluded_builtin_count,
			'excluded_builtin_bytes'         => $excluded_builtin_bytes,
			'excluded_own_storage_count'     => $excluded_own_storage_count,
			'excluded_own_storage_bytes'     => $excluded_own_storage_bytes,
			// Split by subtree so the log can tell retained backups from real debris (#606).
			'excluded_own_storage_breakdown' => self::categorize_own_storage_exclusions(
				$excluded_own_storage_files,
				$scan_result['own_storage_roots'],
				$current_job_temp_dir
			),
		];
	}

	/**
	 * Build the predicate used to narrow a whole-tree scan down to one component's scope.
	 *
	 * mu-plugins, uploads"; wp_core = "WordPress core files (wp-admin, wp-includes,
	 * root-level PHP files)". Both scan a wider root than their component actually owns
	 * (wp-content, public_html respectively) to avoid double-counting when multiple
	 * components are selected together, so the wider scan must be narrowed back down —
	 * for both the archived file list and the built-in-exclusion stats (#474).
	 *
	 * @since 1.29.2
	 *
	 * @param string $component Component name.
	 * @return (callable(array{path: string, size: int}): bool)|null Predicate returning true to
	 *         keep a file, or null when the component has no narrower scope than its scan root.
	 */
	private function component_scope_predicate( string $component ): ?callable {
		if ( 'wp_content_other' === $component || 'other' === $component ) {
			$exclude_prefixes = array_filter(
				[
					get_theme_root(),
					defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : null,
					defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : null,
					( wp_upload_dir() )['basedir'] ?? null,
				]
			);
			$exclude_prefixes = array_map( 'wp_normalize_path', $exclude_prefixes );

			return function ( array $file_info ) use ( $exclude_prefixes ): bool {
				$path = wp_normalize_path( $file_info['path'] );
				foreach ( $exclude_prefixes as $prefix ) {
					if ( '' !== $prefix && str_starts_with( $path, $prefix . '/' ) ) {
						return false; // Excluded: under themes, plugins, mu-plugins, or uploads.
					}
				}
				return true;
			};
		}

		if ( ( 'wp_core' === $component || 'core' === $component ) && defined( 'WP_CONTENT_DIR' ) ) {
			$content_dir = wp_normalize_path( WP_CONTENT_DIR );

			return function ( array $file_info ) use ( $content_dir ): bool {
				$path = wp_normalize_path( $file_info['path'] );
				return '' === $content_dir || ! str_starts_with( $path, $content_dir . '/' );
			};
		}

		return null;
	}

	/**
	 * Compute the in-archive relative path for a file (single source of truth).
	 *
	 * Files are stored under `<component>/<path-relative-to-component-root>`. The
	 * self-describing full-state manifest (#345) and restore's deletion reconciliation
	 * (#339) must use exactly this convention, so both call this helper rather than
	 * re-deriving it.
	 *
	 * @since 1.29.0
	 *
	 * @param string $component Component name.
	 * @param string $root      Absolute component root directory.
	 * @param string $path      Absolute file path under the root.
	 * @return string Archive-relative path, e.g. "themes/twentytwentyone/style.css".
	 */
	public static function archive_relative_path( string $component, string $root, string $path ): string {
		return $component . '/' . ltrim( str_replace( wp_normalize_path( $root ), '', wp_normalize_path( $path ) ), '/' );
	}

	/**
	 * Resolve component root directory
	 *
	 * @param string $component Component name.
	 * @return string|null Root directory path or null if not found.
	 */
	private function resolve_component_root( string $component ): ?string {
		if ( 'other' === $component ) {
			$component = 'wp_content_other';
		} elseif ( 'core' === $component ) {
			$component = 'wp_core';
		}
		switch ( $component ) {
			case 'themes':
				return get_theme_root();
			case 'plugins':
				return defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : null;
			case 'mu_plugins':
				return defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : null;
			case 'uploads':
				$dir = wp_upload_dir();
				return $dir['basedir'] ?? null;
			case 'wp_content_other':
				return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : null;
			case 'wp_core':
				return defined( 'ABSPATH' ) ? ABSPATH : null;
			default:
				return null;
		}
	}

	/**
	 * Resolve the temporary directory for a job.
	 *
	 * Uses stored temp_dir when available (set during phase_init). For fallback,
	 * constructs path from backup_name + unique suffix for consistent naming.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job configuration array.
	 * @return string Temp directory path.
	 */
	private function resolve_temp_dir( array $job ): string {
		$temp_dir = $job['temp_dir'] ?? '';
		if ( '' === $temp_dir ) {
			$base = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
			if ( '' === $base && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
				$basedir = \backupridge_get_uploads_basedir();
				$base    = '' !== $basedir ? $basedir . '/backupridge' : '';
			}
			$job_id = $job['id'] ?? '';
			// Use backup_name + unique suffix (same format as BackupEngine::get_temp_dir).
			$backup_name = ! empty( $job['backup_name'] ) ? (string) $job['backup_name'] : $job_id;
			$suffix      = \preg_replace( '/[^a-z0-9]/i', '', \substr( $job_id, -6 ) );
			$dir_name    = '' !== $suffix ? $backup_name . '_' . $suffix : $backup_name;
			$temp_dir    = ( '' !== $base ? $base . '/tmp/' . $dir_name : '' );
		}
		return $temp_dir;
	}

	/**
	 * Get the manifest directory for a job.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job configuration array.
	 * @return string Manifest directory path.
	 */
	private function get_manifest_dir( array $job ): string {
		return $this->resolve_temp_dir( $job );
	}

	/**
	 * Get the path to the scan manifest index file for a job.
	 *
	 * The index is a small file with component names, file counts, and total sizes.
	 * Per-component file lists are stored separately to avoid loading all 200K+ entries
	 * on every resumption.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job configuration array.
	 * @return string Manifest index file path.
	 */
	private function get_manifest_path( array $job ): string {
		return $this->resolve_temp_dir( $job ) . '/scan_manifest.dat';
	}

	/**
	 * Path to the on-disk identity manifest for one component (#885).
	 *
	 * One plain-text file per component, one archive-relative path per line --
	 * deliberately the same per-component-file-on-disk shape as the scan manifest
	 * (get_manifest_path()/load_component_files()), so a 100K+ entry site never
	 * requires holding every component's file list in memory at once, either to
	 * write it during archiving or to diff it during verification.
	 *
	 * @since 1.36.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return string Identity manifest file path.
	 */
	private function get_identity_manifest_path( array $job, string $component ): string {
		return $this->resolve_temp_dir( $job ) . '/identity_manifest_' . $component . '.dat';
	}

	/**
	 * Discard any stale identity manifest content for a component before its first
	 * batch of this job starts appending (#885).
	 *
	 * Called only when a component's checkpoint shows no batches processed yet, so a
	 * resumed slice picking up mid-component never truncates entries an earlier
	 * slice already recorded.
	 *
	 * @since 1.36.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return void
	 */
	private function reset_identity_manifest( array $job, string $component ): void {
		$this->write_file_with_retry( $this->get_identity_manifest_path( $job, $component ), '' );
	}

	/**
	 * Checkpoint key holding a component's committed identity-manifest length in bytes (#1482).
	 *
	 * @since 1.48.0
	 *
	 * @param string $component Component name.
	 * @return string Checkpoint key.
	 */
	public static function identity_manifest_bytes_key( string $component ): string {
		return 'identity_manifest_bytes_' . $component;
	}

	/**
	 * Make persist_checkpoints() stamp this component's identity-manifest length into
	 * every checkpoint write from now on (#1482).
	 *
	 * The cursor and the manifest are then committed in the same option write, so a
	 * resume can tell exactly which manifest lines the persisted cursor covers.
	 *
	 * @since 1.48.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return void
	 */
	private function track_identity_manifest_for_checkpoints( array $job, string $component ): void {
		$this->identity_manifest_tracking = [
			'path' => $this->get_identity_manifest_path( $job, $component ),
			'key'  => self::identity_manifest_bytes_key( $component ),
		];
	}

	/**
	 * Trim a component's identity manifest back to the length committed with the last
	 * persisted checkpoint (#1482).
	 *
	 * Names appended after that checkpoint belong to batches whose cursor never
	 * persisted; the resuming slice re-archives those batches and appends their names
	 * again, so keeping the old lines would track each name twice and verification
	 * would report the second copy as a missing file. A rolling-upload watermark
	 * (#1131) past the new end is pulled back with it, so the re-appended names are
	 * still checked at the next part boundary.
	 *
	 * @since 1.48.0
	 *
	 * @param array<string, mixed> $job             Job configuration array.
	 * @param string               $component       Component name.
	 * @param int                  $committed_bytes Manifest length recorded with the last persisted checkpoint.
	 * @return void
	 */
	private function rollback_identity_manifest( array $job, string $component, int $committed_bytes ): void {
		$path = $this->get_identity_manifest_path( $job, $component );
		\clearstatcache( true, $path );
		if ( $committed_bytes < 0 || ! \file_exists( $path ) ) {
			return;
		}
		$size = (int) \filesize( $path );
		if ( $size > $committed_bytes ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Internal temp file, truncated in place.
			$handle = \fopen( $path, 'r+' );
			if ( false !== $handle ) {
				\ftruncate( $handle, $committed_bytes );
				\fclose( $handle );
			}
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( \sprintf( 'identity manifest rollback component=%s from=%db to=%db (#1482)', $component, $size, $committed_bytes ) );
			}
		}

		$watermark_path = $this->get_identity_watermark_path( $job, $component );
		if ( \file_exists( $watermark_path ) ) {
			$raw = \file_get_contents( $watermark_path );
			if ( false !== $raw && (int) \trim( $raw ) > $committed_bytes ) {
				$this->write_file_with_retry( $watermark_path, (string) $committed_bytes );
			}
		}
	}

	/**
	 * Append the archive-relative paths written by one batch to a component's
	 * identity manifest (#885).
	 *
	 * One append per batch (not per file) keeps this at the same I/O cadence as
	 * the rest of process_batch()'s per-batch bookkeeping. Written independently of
	 * files_added_total's checkpoint commit, but at the same call boundary, so the
	 * two can never drift apart: a kill before process_batch() returns loses both
	 * identically, exactly like the existing count-based accounting already does.
	 *
	 * @since 1.36.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @param string[]             $rel_paths Archive-relative paths successfully added this batch.
	 * @return void
	 */
	private function append_identity_manifest_entries( array $job, string $component, array $rel_paths ): void {
		if ( empty( $rel_paths ) ) {
			return;
		}
		$path = $this->get_identity_manifest_path( $job, $component );
		$data = \implode( "\n", $rel_paths ) . "\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Internal temp file; append-only, one write per processed batch.
		@\file_put_contents( $path, $data, \FILE_APPEND | \LOCK_EX );
	}

	/**
	 * Read one component's identity manifest content, raw (#885).
	 *
	 * Used both to embed the manifest inside the finished archive (streamed
	 * straight from disk, one component's text at a time, so embedding never
	 * requires materializing every component's path list in one PHP array) and to
	 * read it back for verification.
	 *
	 * @since 1.36.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return string Raw manifest content (newline-delimited paths), or '' if missing/unreadable.
	 */
	private function read_identity_manifest_raw( array $job, string $component ): string {
		$path = $this->get_identity_manifest_path( $job, $component );
		if ( ! \file_exists( $path ) || ! \is_readable( $path ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Internal temp file.
		$raw = \file_get_contents( $path );
		return false !== $raw ? $raw : '';
	}

	/**
	 * Read one component's identity manifest as a list of archive-relative paths (#885).
	 *
	 * @since 1.36.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return string[] Archive-relative paths recorded for this component.
	 */
	private function read_identity_manifest_entries( array $job, string $component ): array {
		$raw = $this->read_identity_manifest_raw( $job, $component );
		if ( '' === $raw ) {
			return [];
		}
		return \array_values(
			\array_filter(
				\explode( "\n", $raw ),
				static function ( string $line ): bool {
					return '' !== $line;
				}
			)
		);
	}

	/**
	 * Delete a component's identity manifest file (#885).
	 *
	 * @since 1.36.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return void
	 */
	private function delete_identity_manifest( array $job, string $component ): void {
		$path = $this->get_identity_manifest_path( $job, $component );
		if ( \file_exists( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Internal temp file cleanup.
			@\unlink( $path );
		}
	}

	/**
	 * Path to the byte-offset watermark tracking how much of a component's identity
	 * manifest has already been consumed by a rolling-upload part boundary (#1131).
	 *
	 * Sibling to get_identity_manifest_path(), same one-file-per-component,
	 * flat-temp-dir shape. Only ever written for rolling-upload jobs.
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return string Watermark file path.
	 */
	private function get_identity_watermark_path( array $job, string $component ): string {
		return $this->resolve_temp_dir( $job ) . '/identity_watermark_' . $component . '.dat';
	}

	/**
	 * Delete a component's identity-manifest watermark file (#1131).
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return void
	 */
	private function delete_identity_watermark( array $job, string $component ): void {
		$path = $this->get_identity_watermark_path( $job, $component );
		if ( \file_exists( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Internal temp file cleanup.
			@\unlink( $path );
		}
	}

	/**
	 * Read the identity-manifest entries a component has accumulated since the last
	 * time this was called for it, and advance the persisted watermark past them (#1131).
	 *
	 * Used only by the rolling-upload per-part identity check
	 * (verify_rolling_part_identity()): each part boundary needs just the slice of a
	 * component's manifest written while that part was open, not the whole thing.
	 * Seeks straight to the last consumed byte offset and reads forward from there, so
	 * the cost of each call is proportional to what is new since the last one, not to
	 * the manifest's total size so far -- reading the whole (growing) file from the
	 * start at every one of a job's many part boundaries would make total verification
	 * cost scale with parts x manifest size instead of manifest size alone, exactly the
	 * kind of memory/IO regression this feature's own docblock warns against.
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed> $job       Job configuration array.
	 * @param string               $component Component name.
	 * @return string[] Archive-relative paths appended since the last call for this component.
	 */
	private function read_identity_manifest_entries_since_watermark( array $job, string $component ): array {
		$path = $this->get_identity_manifest_path( $job, $component );
		if ( ! \file_exists( $path ) || ! \is_readable( $path ) ) {
			return [];
		}

		$watermark_path = $this->get_identity_watermark_path( $job, $component );
		$offset         = 0;
		if ( \file_exists( $watermark_path ) ) {
			$raw = \file_get_contents( $watermark_path );
			if ( false !== $raw ) {
				$offset = (int) \trim( $raw );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Internal temp file, sequential read from a saved offset.
		$handle = \fopen( $path, 'rb' );
		if ( false === $handle ) {
			return [];
		}
		if ( $offset > 0 ) {
			\fseek( $handle, $offset );
		}
		$entries = [];
		while ( true ) {
			$line = \fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$line = \trim( $line, "\n\r" );
			if ( '' !== $line ) {
				$entries[] = $line;
			}
		}
		$new_offset = \ftell( $handle );
		\fclose( $handle );

		if ( false !== $new_offset ) {
			$this->write_file_with_retry( $watermark_path, (string) $new_offset );
		}

		return $entries;
	}

	/**
	 * Save scan manifest: a small index plus per-component files.
	 *
	 * On slow hosts, filesystem scanning can take minutes for large sites.
	 * Caching the results avoids re-scanning on every resumption. Splitting
	 * by component avoids deserializing 200K+ entries when only 27K are needed
	 * for the current component.
	 *
	 * @since 1.0.0
	 *
	 * @param string                                                                                $path              Manifest index file path.
	 * @param array<string, array{root: string, files: array<int, array{path: string, size: int}>}> $component_data    Freshly scanned data keyed by component name.
	 * @param int                                                                                   $total_file_count  Total file count across all components.
	 * @param string                                                                                $job_id            Job ID for validation on reload.
	 * @param array<string, array{root: string, file_count: int, total_size: int}>                  $cached_components V2 component summaries already on disk (their .dat files are not rewritten).
	 * @return bool True on success.
	 */
	private function save_scan_manifest( string $path, array $component_data, int $total_file_count, string $job_id, array $cached_components = [] ): bool {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			\wp_mkdir_p( $dir );
		}

		// Build lightweight index with per-component summaries (no file lists).
		$index_components = [];

		// Preserve previously cached V2 components (their .dat files already exist on disk).
		foreach ( $cached_components as $component => $summary ) {
			if ( ! isset( $component_data[ $component ] ) ) {
				$index_components[ $component ] = $summary;
			}
		}

		// Write freshly scanned components (with verify and retry).
		$max_write_attempts = 3;
		$delay_ms           = 10;
		foreach ( $component_data as $component => $data ) {
			$index_components[ $component ] = [
				'root'       => $data['root'],
				'file_count' => count( $data['files'] ),
				'total_size' => array_sum( array_column( $data['files'], 'size' ) ),
			];

			$component_path = $dir . '/scan_manifest_' . $component . '.dat';
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Internal temp cache; faster than JSON for large file lists.
			$serialized = \serialize( $data['files'] );
			if ( ! $this->write_file_with_retry( $component_path, $serialized, $max_write_attempts, $delay_ms ) ) {
				return false;
			}
		}

		$index = [
			'version'     => 2,
			'job_id'      => $job_id,
			'total_files' => $total_file_count,
			'components'  => $index_components,
		];
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Internal temp cache.
		$serialized = \serialize( $index );
		return $this->write_file_with_retry( $path, $serialized, $max_write_attempts, $delay_ms );
	}

	/**
	 * Write a file with retry on failure
	 *
	 * @since 1.0.0
	 *
	 * @param string $path     File path.
	 * @param string $contents File contents.
	 * @param int    $max_attempts Maximum attempts. Default 3.
	 * @param int    $delay_ms Delay between retries in milliseconds. Default 10.
	 * @return bool True on success.
	 */
	private function write_file_with_retry( string $path, string $contents, int $max_attempts = 3, int $delay_ms = 10 ): bool {
		$attempt = 0;
		while ( $attempt < $max_attempts ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Internal temp cache file.
			// Suppress warning so callers get bool return; PHPUnit converts warnings to exceptions (e.g. permission denied on CI).
			$result = @\file_put_contents( $path, $contents );
			if ( false !== $result && \strlen( $contents ) === $result ) {
				return true;
			}
			++$attempt;
			if ( $attempt < $max_attempts && $delay_ms > 0 ) {
				if ( $delay_ms >= 1000 ) {
					\sleep( (int) ( $delay_ms / 1000 ) );
				} else {
					\usleep( $delay_ms * 1000 );
				}
			}
		}
		return false;
	}

	/**
	 * Load the manifest index (lightweight, no file lists).
	 *
	 * Returns null when the file is missing, corrupt, or belongs to a different job.
	 * Also handles v1 manifests (monolithic) for backward compatibility.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path   Manifest index file path.
	 * @param string $job_id Expected job ID for validation.
	 * @return array{version: int, job_id: string, total_files: int, components: array<string, mixed>}|null Manifest index or null on failure.
	 */
	private function load_scan_manifest( string $path, string $job_id ): ?array {
		if ( ! \file_exists( $path ) || ! \is_readable( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Internal temp cache file.
		$raw = \file_get_contents( $path );
		if ( false === $raw || '' === $raw ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Internal cache; error suppressed for corrupt data handling.
		$data = @\unserialize( $raw, [ 'allowed_classes' => false ] );
		if ( ! is_array( $data ) || empty( $data['components'] ) || ! isset( $data['total_files'] ) ) {
			return null;
		}
		if ( isset( $data['job_id'] ) && $data['job_id'] !== $job_id ) {
			return null;
		}
		return $data;
	}

	/**
	 * Load a single component's file list from its per-component manifest file.
	 *
	 * Falls back to the monolithic manifest (v1) if the per-component file is missing.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $manifest_dir Manifest directory.
	 * @param string               $component    Component name.
	 * @param array<string, mixed> $index        Manifest index data (for v1 fallback).
	 * @return array<int, array{path: string, size: int}>|null File list or null on failure.
	 */
	private function load_component_files( string $manifest_dir, string $component, array $index ): ?array {
		$component_path = $manifest_dir . '/scan_manifest_' . $component . '.dat';
		if ( \file_exists( $component_path ) && \is_readable( $component_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Internal temp cache file.
			$raw = \file_get_contents( $component_path );
			if ( false !== $raw && '' !== $raw ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Internal cache.
				$files = @\unserialize( $raw, [ 'allowed_classes' => false ] );
				if ( is_array( $files ) ) {
					return $files;
				}
			}
		}

		// V1 fallback: monolithic manifest with 'files' inside component data.
		$version = (int) ( $index['version'] ?? 1 );
		if ( 1 === $version && isset( $index['components'][ $component ]['files'] ) ) {
			return $index['components'][ $component ]['files'];
		}

		return null;
	}
}
