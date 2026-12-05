<?php
/**
 * Status manager for backup operations
 *
 * Manages backup progress status and persistence.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Progress;

use BackupRidge\Utils\DurationFormatter;
use BackupRidge\Utils\HostCapabilityDetector;
use BackupRidge\Utils\HostPerformanceProfile;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\TimeoutManager;

/**
 * Status manager class
 */
class StatusManager {
	/**
	 * Terminal phase for a job that finished but did not reach every configured
	 * upload destination (#597). Distinct from plain 'complete' so the status
	 * payload driving the progress UI can tell the two outcomes apart, matching the
	 * job's own complete_with_warnings status.
	 *
	 * @var string
	 */
	public const PHASE_COMPLETE_WITH_WARNINGS = 'complete_with_warnings';

	/**
	 * Minimum elapsed seconds before showing ETA (avoids noisy early estimate).
	 *
	 * @var int
	 */
	public const ETA_MIN_ELAPSED_SECONDS = 5;

	/**
	 * Maximum remaining seconds to report (24 hours).
	 *
	 * @var int
	 */
	public const ETA_MAX_REMAINING_SECONDS = 86400;

	/**
	 * EMA factor for smoothing bytes_per_second (0.1–0.3 typical).
	 *
	 * @var float
	 */
	private const ETA_BPS_SMOOTHING_ALPHA = 0.2;

	/**
	 * Minimum wall-clock seconds between two throughput samples (#522). Samples
	 * closer together than this add noise without adding signal.
	 *
	 * @var int
	 */
	private const THROUGHPUT_SAMPLE_MIN_INTERVAL_SECONDS = 30;

	/**
	 * Number of most recent throughput samples used for the rolling rate/ETA (#522).
	 *
	 * @var int
	 */
	private const THROUGHPUT_ROLLING_WINDOW = 5;

	/**
	 * Maximum number of throughput samples retained (older samples are dropped).
	 *
	 * @var int
	 */
	private const THROUGHPUT_HISTORY_MAX_SAMPLES = 10;

	/**
	 * Default hours threshold for the "projected duration is too long" advisory,
	 * filterable via `backupridge_eta_warning_threshold_hours` (#522).
	 *
	 * @var float
	 */
	private const DEFAULT_ETA_WARNING_THRESHOLD_HOURS = 24.0;

	/**
	 * Minimum interval between re-emitting the health advisory once it has already
	 * fired for the current phase (#581). Before this, the advisory logged exactly
	 * once per phase and then never updated: a 2026-08-02 field review found the
	 * "projected to take 114h" warning fired once mid-crawl and never re-evaluated in
	 * the following 7 hours, even as the projection materially changed -- an operator
	 * reading the log has no way to tell whether an intervention helped.
	 *
	 * @var int
	 */
	private const HEALTH_ADVISORY_RELOG_INTERVAL_SECONDS = 30 * MINUTE_IN_SECONDS;

	/**
	 * Fractional change in the projected ETA that forces a re-log even before
	 * HEALTH_ADVISORY_RELOG_INTERVAL_SECONDS has elapsed (#581) -- a halving or
	 * doubling of the projection is worth surfacing immediately in either direction,
	 * not just decay (an operator's fix visibly working is as newsworthy as a stall).
	 *
	 * @var float
	 */
	private const HEALTH_ADVISORY_RELOG_ETA_CHANGE_FRACTION = 0.5;

	/**
	 * Minimum number of throughput samples required before an ETA may be projected
	 * or the ETA-exceeds-threshold advisory can fire (#548). Below this, a rate is
	 * effectively single-point data and projections from it are noise, not signal.
	 *
	 * @var int
	 */
	private const THROUGHPUT_MIN_SAMPLES_FOR_ETA = 3;

	/**
	 * Minimum total wall-clock seconds the evidence samples must span before an ETA
	 * may be projected (#548), alongside {@see THROUGHPUT_MIN_SAMPLES_FOR_ETA}.
	 *
	 * Must not exceed THROUGHPUT_ROLLING_WINDOW * THROUGHPUT_SAMPLE_MIN_INTERVAL_SECONDS
	 * (#1078) -- that product is the most wall-clock time the rolling window can ever
	 * accumulate at the sampler's own minimum cadence (each persist() samples at most
	 * once every THROUGHPUT_SAMPLE_MIN_INTERVAL_SECONDS, and only the last
	 * THROUGHPUT_ROLLING_WINDOW samples count as evidence). A threshold above that
	 * product is unreachable in production regardless of how long a backup runs: a
	 * field run at 611/620 parts and 11h39m elapsed still had a null ETA because the
	 * old value (300s) sat above 5 * 30s = 150s. The invariant is asserted in
	 * StatusManagerHealthAdvisorTest (#1079) so the constants cannot drift apart again.
	 *
	 * @var float
	 */
	private const THROUGHPUT_MIN_DURATION_FOR_ETA_SECONDS = 150.0;

	/**
	 * Maximum phase-progress percentage at which the health advisory may still
	 * (re-)log (#742). A warning that fires with only a sliver of the phase left
	 * arrives too late to act on -- e.g. the field case where the decay warning fired
	 * at 92% of the upload phase, 8 minutes before it finished. Filterable via
	 * `backupridge_health_advisory_max_phase_progress_percent`.
	 *
	 * @var float
	 */
	private const DEFAULT_HEALTH_ADVISORY_MAX_PHASE_PROGRESS_PERCENT = 90.0;

	/**
	 * Minimum phase-progress percentage before the ETA-exceeds-threshold advisory may
	 * fire (#1353). Early slices are dominated by DB export and scan overhead with
	 * near-zero archive-byte progress, so a rate extrapolated from them says nothing
	 * about steady state: run 86 warned "projected to take more than 7 days" 11 minutes
	 * into a run that finished in 3h 59m. Gates only the ETA signal -- decay detection is
	 * unaffected -- and only the advisory; the ETA itself is still published. Filterable
	 * via `backupridge_health_advisory_min_phase_progress_percent`.
	 *
	 * @var float
	 */
	private const DEFAULT_HEALTH_ADVISORY_MIN_PHASE_PROGRESS_PERCENT = 5.0;

	/**
	 * Site-wide (not per-job) option holding the fingerprint of the last health
	 * advisory logged at WARNING and when it was logged (#1007). The dedup above
	 * (health_advisory_logged, HEALTH_ADVISORY_RELOG_INTERVAL_SECONDS) lives in
	 * per-job status and is deliberately reset every run -- correct for a transient
	 * condition, but on a host that is chronically at its limits it means every run
	 * logs the identical WARNING from scratch. This gives the advisory memory across
	 * runs: mirrors SettingsDriftAdvisor::LAST_SIGNATURE_OPTION's shape for the same
	 * reason (a job id is unique per run and cannot dedupe across them on its own).
	 *
	 * @var string
	 */
	private const HEALTH_ADVISORY_CROSS_RUN_OPTION = 'backupridge_health_advisory_cross_run';

	/**
	 * Default cooldown before an unchanged health-advisory fingerprint (#1007) may
	 * re-escalate from INFO back to WARNING. Filterable via
	 * `backupridge_health_advisory_cross_run_cooldown_seconds`.
	 *
	 * @var int
	 */
	private const DEFAULT_HEALTH_ADVISORY_CROSS_RUN_COOLDOWN_SECONDS = 7 * DAY_IN_SECONDS;

	/**
	 * Maximum number of archive-close samples retained for degradation detection
	 * (#608). Mirrors THROUGHPUT_HISTORY_MAX_SAMPLES.
	 *
	 * @var int
	 */
	private const ARCHIVE_CLOSE_HISTORY_MAX_SAMPLES = 10;

	/**
	 * Minimum basis bytes for an archive-close sample to be recorded (#608). Matches
	 * ArchiveOperationEstimator::MIN_SAMPLE_BYTES -- a close below this is dominated by
	 * fixed overhead rather than throughput and would add noise, not signal, to the
	 * per-MB series.
	 *
	 * @var int
	 */
	private const ARCHIVE_CLOSE_MIN_SAMPLE_BYTES = 100 * 1024;

	/**
	 * Minimum total wall-clock seconds the archive-close series must span before it is
	 * trusted to drive a degradation verdict (#713). On a fast host each close takes
	 * 0.02-0.2s, dominated by fixed overhead, so mb_per_second is proportional to close
	 * size rather than host speed until enough closes have accumulated to be a real
	 * measurement -- mirrors the evidence-duration guard already used on the ETA path,
	 * {@see THROUGHPUT_MIN_DURATION_FOR_ETA_SECONDS} (#548).
	 *
	 * @var float
	 */
	private const ARCHIVE_CLOSE_MIN_DURATION_FOR_DECAY_SECONDS = 30.0;

	/**
	 * Absolute sanity floor, in seconds/MB, at or below which recent archive-close
	 * throughput is too fast to be a real sustained-decay signal (#713). No real
	 * archive write sustains the 100+ MB/s an overhead-dominated close reports (the
	 * #713 repro measured 105-340 MB/s apparent); recent closes at or below this floor
	 * mean the series is still overhead noise, not a real host-speed measurement, no
	 * matter how much evidence duration has accumulated.
	 *
	 * @var float
	 */
	private const ARCHIVE_CLOSE_ABSOLUTE_FLOOR_SECONDS_PER_MB = 0.2;

	/**
	 * Maximum number of upload-part samples retained for degradation detection (#804).
	 * Mirrors ARCHIVE_CLOSE_HISTORY_MAX_SAMPLES.
	 *
	 * @var int
	 */
	private const UPLOAD_PART_HISTORY_MAX_SAMPLES = 10;

	/**
	 * Minimum total wall-clock seconds the upload-part series must span before it is
	 * trusted to drive a degradation verdict (#804). Chunked multipart uploads complete
	 * in bursts -- several parts finish within a couple of seconds, then a fixed
	 * wall-clock sample window contains mostly in-flight progress -- so the
	 * time-windowed bytes/min series the upload phase otherwise falls back to can read
	 * that cadence as a throughput collapse within the first couple of minutes. Sampling
	 * per completed part instead compares like with like (bytes actually transferred per
	 * second that part took) and is immune to the artifact, but still wants enough
	 * accumulated evidence before a verdict is trusted, mirroring the evidence-duration
	 * guard used for archive closes, {@see ARCHIVE_CLOSE_MIN_DURATION_FOR_DECAY_SECONDS}
	 * (#713).
	 *
	 * @var float
	 */
	private const UPLOAD_PART_MIN_DURATION_FOR_DECAY_SECONDS = 30.0;

	/**
	 * Log manager instance
	 *
	 * @var LogManager
	 */
	private $log_manager;

	/**
	 * Job ID
	 *
	 * @var string|null
	 */
	private $job_id = null;

	/**
	 * Status array
	 *
	 * @var array<string, mixed>
	 */
	private $status = [];

	/**
	 * Last persist time
	 *
	 * @var float
	 */
	private $last_persist_time = 0.0;

	/**
	 * Whether this instance is forbidden from persisting the job status option (#272).
	 *
	 * @since 1.33.0
	 * @var bool
	 */
	private bool $status_writes_muted = false;

	/**
	 * Phase weights
	 *
	 * @var array<string, float>
	 */
	private $phase_weights = [];

	/**
	 * Constructor
	 *
	 * @param LogManager $log_manager Log manager instance.
	 */
	public function __construct( LogManager $log_manager ) {
		$this->log_manager = $log_manager;
	}

	/**
	 * Build a short PHP environment string for backup log (host profiling).
	 *
	 * Attributes every value to whoever set it (#611). This line used to be a bare
	 * `ini_get( 'max_execution_time' )`, but by the time it runs the plugin has
	 * already called `set_time_limit( 900 )` in TimeoutManager::init() -- so it
	 * reported the plugin's own setting back to itself under a label that reads as
	 * host configuration. A field log showing `max_execution_time=900` against ~240s
	 * slices read as "using 27% of budget" when the host's real answer was "no limit"
	 * and the actual constraint was a measured ~280s request kill; see
	 * get_execution_window_for_log() for that half.
	 *
	 * The SAPI is included because it is often what explains the kill behaviour
	 * (litespeed/CloudLinux hosts terminate requests regardless of PHP's limits).
	 *
	 * @since 1.0.0
	 *
	 * @return string e.g. "sapi=litespeed, memory_limit=768M, host max_execution_time=0 (no limit), plugin set_time_limit=900"
	 */
	public static function get_php_environment_for_log(): string {
		$host_max     = \trim( TimeoutManager::get_host_max_execution_time() );
		$host_display = ( '' === $host_max || '0' === $host_max ) ? '0 (no limit)' : $host_max . 's';

		$applied         = TimeoutManager::get_applied_time_limit();
		$applied_display = ( null === $applied ) ? 'unavailable' : (string) $applied;

		return \sprintf(
			'sapi=%s, memory_limit=%s, host max_execution_time=%s, plugin set_time_limit=%s',
			PHP_SAPI,
			(string) \ini_get( 'memory_limit' ),
			$host_display,
			$applied_display
		);
	}

	/**
	 * Build the execution-window line for the backup log (#611).
	 *
	 * Reports the constraint that actually governs the run: the kill window measured
	 * from real slices on this host, the slice length it has to be read against, and
	 * how often slices are surviving. The engine already trusts the measurement over
	 * every probe (HostCapabilityDetector::calculate_effective_window()); until now
	 * the log did not report it, so a support reader working from the log alone could
	 * not tell whether slices were sized sensibly for the host.
	 *
	 * Reads only cheap, already-persisted values (HostPerformanceProfile summary, the
	 * settings option, the cached I/O probe) -- never triggers a probe, since this
	 * runs at the start of a backup.
	 *
	 * @since 1.0.0
	 *
	 * @param int $resume_interval Optional. The job's current resume interval in seconds; 0 to omit.
	 * @return string e.g. "measured kill window 280s (fresh), slice 240s, resume interval 280s, slice survival 100%, io_tier=moderate"
	 */
	public static function get_execution_window_for_log( int $resume_interval = 0 ): string {
		$profile = HostPerformanceProfile::get_summary();
		$parts   = [];

		$kill_window = $profile['kill_window_seconds'] ?? null;
		if ( null === $kill_window ) {
			$parts[] = 'measured kill window not yet learned';
		} else {
			$parts[] = \sprintf(
				'measured kill window %ds (%s)',
				(int) \round( (float) $kill_window ),
				empty( $profile['kill_window_fresh'] ) ? 'stale, not used' : 'fresh'
			);
		}

		// The opposite bound, reported alongside it (#726). A reader comparing the two
		// can tell a host that genuinely kills from one that has simply never been
		// observed to -- the distinction the single blended number used to hide.
		$tolerated_window = $profile['tolerated_window_seconds'] ?? null;
		if ( null !== $tolerated_window ) {
			$parts[] = \sprintf(
				'tolerated window %ds (%s)',
				(int) \round( (float) $tolerated_window ),
				empty( $profile['tolerated_window_fresh'] ) ? 'stale, not used' : 'fresh'
			);
		}

		$settings = \get_option( 'backupridge_settings', [] );
		$slice    = \is_array( $settings ) ? (int) ( $settings['resumption_slice_seconds'] ?? 0 ) : 0;
		$parts[]  = $slice > 0 ? \sprintf( 'slice %ds', $slice ) : 'slice disabled';

		if ( $resume_interval > 0 ) {
			$parts[] = \sprintf( 'resume interval %ds', $resume_interval );
		}

		$survival = $profile['slice_survival_rate'] ?? null;
		if ( null !== $survival ) {
			$parts[] = \sprintf( 'slice survival %d%%', (int) \round( (float) $survival * 100 ) );
		}

		$io_probe = HostCapabilityDetector::get_cached_io_probe();
		if ( null !== $io_probe && ! empty( $io_probe['io_tier'] ) ) {
			$parts[] = 'io_tier=' . (string) $io_probe['io_tier'];
		}

		return \implode( ', ', $parts );
	}

	/**
	 * Build a plugin/host fingerprint string for the backup log: plugin version, tier
	 *
	 * Support/incident investigations otherwise have to infer the version a run executed
	 * under from side effects (e.g. #401's investigation had to infer ≤1.28.6 vs ≥1.28.7 —
	 * which decides whether uploads-webpc is excluded and whether the #278-#280 fixes were
	 * active — purely from scan-count changes). Logged next to the existing Environment
	 * line so every emailed/support-bundle log is self-describing (#405).
	 *
	 * @since 1.0.0
	 *
	 */
	public static function get_plugin_fingerprint_for_log(): string {
		$version = \defined( 'BACKUPRIDGE_VERSION' ) ? BACKUPRIDGE_VERSION : 'unknown';
		$tier = 'Free';
		$wp = \function_exists( 'get_bloginfo' ) ? \get_bloginfo( 'version' ) : 'unknown';

		return \sprintf(
			'BackupRidge %s (%s), WordPress %s, PHP %s',
			$version,
			$tier,
			$wp,
			PHP_VERSION
		);
	}

	/**
	 * Stop this instance from writing the job's status option.
	 *
	 * A parallel upload worker (#272) runs in its own request beside the process that owns the
	 * job status. Both hold their own in-memory copy, so letting the worker persist would
	 * overwrite the coordinator's live phase/progress with the worker's partial view. Muted
	 * instances still keep their in-memory status accurate and still write to the job log, which
	 * is append-only and safe to share.
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	public function mute_status_writes(): void {
		$this->status_writes_muted = true;
	}

	/**
	 * Initialize for a Job execution
	 *
	 * @param array<string, mixed> $job Job array.
	 * @return void
	 */
	public function init_for_job( array $job ): void {
		$this->job_id = $job['id'];
		$this->status = $this->get_default_status( $job );
		$existing     = \get_option( 'backupridge_status_' . $this->job_id, [] );
		// Preserve session file count across resumptions (set when files phase completed in a prior run).
		if ( isset( $existing['session_items_processed'], $existing['session_items_total'] ) ) {
			$this->status['session_items_processed'] = (int) $existing['session_items_processed'];
			$this->status['session_items_total']     = (int) $existing['session_items_total'];
		}
		// Preserve cumulative items_processed/items_total so the status UI shows correct count across resumptions.
		if ( isset( $existing['items_processed'], $existing['items_total'] ) ) {
			$this->status['items_processed'] = (int) $existing['items_processed'];
			$this->status['items_total']     = (int) $existing['items_total'];
		}
		// Preserve bytes_processed/bytes_total so "Data: X MB / Y MB" does not reset on resume.
		if ( isset( $existing['bytes_processed'] ) ) {
			$this->status['bytes_processed'] = (int) $existing['bytes_processed'];
		}
		if ( isset( $existing['bytes_total'] ) ) {
			$this->status['bytes_total'] = (int) $existing['bytes_total'];
		}
		if ( isset( $existing['database_embed'] ) ) {
			$this->status['database_embed'] = $existing['database_embed'];
		}

		// Preserve the upload-phase cumulative byte/part model (#1064) the same way. Without
		// this, a resumption segment starts with upload_bytes_done reset to 0 in memory
		// until StorageManager's first update_upload_progress() call of the new segment
		// arrives -- and update_health_metrics() would read that transient 0 against the
		// *preserved* last_sample_bytes_processed baseline from before the resumption,
		// recording a false zero-throughput sample and corrupting the rolling ETA (#1066).
		if ( isset( $existing['upload_bytes_done'] ) ) {
			$this->status['upload_bytes_done'] = (int) $existing['upload_bytes_done'];
		}
		if ( isset( $existing['upload_bytes_total'] ) ) {
			$this->status['upload_bytes_total'] = (int) $existing['upload_bytes_total'];
		}
		if ( isset( $existing['upload_parts_done'] ) ) {
			$this->status['upload_parts_done'] = (int) $existing['upload_parts_done'];
		}
		if ( isset( $existing['upload_parts_total'] ) ) {
			$this->status['upload_parts_total'] = (int) $existing['upload_parts_total'];
		}
		// Preserve the per-destination upload breakdown (#1082) the same way, so it does not
		// blank out for the segment between resumption start and StorageManager's first
		// archive_started/completed call of the new segment.
		if ( isset( $existing['upload_destinations_total'] ) ) {
			$this->status['upload_destinations_total'] = (int) $existing['upload_destinations_total'];
		}
		if ( isset( $existing['upload_destinations_done'] ) ) {
			$this->status['upload_destinations_done'] = (int) $existing['upload_destinations_done'];
		}
		if ( isset( $existing['upload_destinations'] ) && is_array( $existing['upload_destinations'] ) ) {
			$this->status['upload_destinations'] = $existing['upload_destinations'];
		}
		// Preserve start_time so elapsed_time and bytes_per_second reflect total since job start, not just current segment.
		if ( isset( $existing['start_time'] ) && (int) $existing['start_time'] > 0 ) {
			$this->status['start_time'] = (int) $existing['start_time'];
		}
		// Preserve smoothed rate across resumptions so ETA does not spike.
		if ( isset( $existing['bytes_per_second_smoothed'] ) ) {
			$this->status['bytes_per_second_smoothed'] = (float) $existing['bytes_per_second_smoothed'];
		}
		// Preserve health-advisor state (throughput history, degradation, advisory) across
		// resumptions (#522) — each resumption is a stateless request, so without this the
		// rolling window would reset every slice and degradation could never be detected.
		if ( isset( $existing['throughput_history'] ) && is_array( $existing['throughput_history'] ) ) {
			$this->status['throughput_history'] = $existing['throughput_history'];
		}
		// Preserve the archive-close sample history (#608) the same way: it feeds the files
		// phase's degradation signal and must accumulate across resumption slices of the
		// same phase, not reset on every stateless request.
		if ( isset( $existing['archive_close_history'] ) && is_array( $existing['archive_close_history'] ) ) {
			$this->status['archive_close_history'] = $existing['archive_close_history'];
		}
		// Preserve the upload-part sample history (#804) the same way and for the same
		// reason: it feeds the upload phase's degradation signal and must accumulate
		// across resumption slices of the same phase.
		if ( isset( $existing['upload_part_history'] ) && is_array( $existing['upload_part_history'] ) ) {
			$this->status['upload_part_history'] = $existing['upload_part_history'];
		}
		if ( isset( $existing['last_sample_time'] ) ) {
			$this->status['last_sample_time'] = (int) $existing['last_sample_time'];
		}
		if ( isset( $existing['last_sample_items_processed'] ) ) {
			$this->status['last_sample_items_processed'] = (int) $existing['last_sample_items_processed'];
		}
		if ( isset( $existing['last_sample_bytes_processed'] ) ) {
			$this->status['last_sample_bytes_processed'] = (int) $existing['last_sample_bytes_processed'];
		}
		if ( isset( $existing['last_sample_items_total'] ) ) {
			$this->status['last_sample_items_total'] = (int) $existing['last_sample_items_total'];
		}
		if ( isset( $existing['part_size_at_floor'] ) ) {
			$this->status['part_size_at_floor'] = (bool) $existing['part_size_at_floor'];
		}
		if ( isset( $existing['degradation_detected'] ) ) {
			$this->status['degradation_detected'] = (bool) $existing['degradation_detected'];
		}
		if ( isset( $existing['health_advisory'] ) ) {
			$this->status['health_advisory'] = $existing['health_advisory'];
		}
		if ( isset( $existing['health_advisory_logged'] ) ) {
			$this->status['health_advisory_logged'] = (bool) $existing['health_advisory_logged'];
		}
		if ( isset( $existing['health_advisory_last_logged_at'] ) ) {
			$this->status['health_advisory_last_logged_at'] = (int) $existing['health_advisory_last_logged_at'];
		}
		if ( array_key_exists( 'health_advisory_last_eta_seconds', $existing ) ) {
			$this->status['health_advisory_last_eta_seconds'] = null === $existing['health_advisory_last_eta_seconds']
				? null
				: (int) $existing['health_advisory_last_eta_seconds'];
		}
		// Preserve phase, completed_phases, phase_progress and progress so the dashboard does not show 0% when
		// the user returns during or right after a resumption (progress would otherwise reset until set_phase runs).
		if ( ! empty( $existing['phase'] ) && 'init' !== $existing['phase'] ) {
			$this->status['phase'] = $existing['phase'];
		}
		if ( isset( $existing['completed_phases'] ) && is_array( $existing['completed_phases'] ) ) {
			$this->status['completed_phases'] = $existing['completed_phases'];
		}
		if ( isset( $existing['phase_progress'] ) ) {
			$this->status['phase_progress'] = (float) $existing['phase_progress'];
		}
		if ( isset( $existing['progress'] ) ) {
			$this->status['progress'] = (float) $existing['progress'];
		}
		// Preserve the "job header already logged" flag and the per-key log dedup state
		// (#539) across resumptions — each resumption is a fresh request/instance, so
		// without this the header lines and boilerplate resumption lines would repeat
		// on every segment instead of only when their content actually changes.
		if ( isset( $existing['header_logged'] ) ) {
			$this->status['header_logged'] = (bool) $existing['header_logged'];
		}
		if ( isset( $existing['dedup_log_keys'] ) && is_array( $existing['dedup_log_keys'] ) ) {
			$this->status['dedup_log_keys'] = $existing['dedup_log_keys'];
		}

		// Job header (plugin/host fingerprint + environment limits): log once per job,
		// not once per resumption segment (#539) — on a slow host with dozens of
		// resumptions this was otherwise the single largest source of duplicate lines.
		if ( empty( $this->status['header_logged'] ) ) {
			$this->log_manager->log( $this->job_id, 'info', 'Status tracking initialized.' );
			$this->log_manager->log( $this->job_id, 'info', self::get_plugin_fingerprint_for_log() );
			$this->log_manager->log(
				$this->job_id,
				'info',
				'Environment: ' . self::get_php_environment_for_log()
			);
			$this->status['header_logged'] = true;
		}

		// Execution window (#611): logged outside the once-per-job header because the
		// measured kill window and survival rate are learned *from* this job's slices
		// and legitimately move as it runs. log_if_changed keeps it to one line per
		// actual change rather than one per resumption segment (#539).
		$this->log_if_changed(
			$this->job_id,
			'info',
			'execution_window',
			'Execution window: ' . self::get_execution_window_for_log( (int) ( $job['resume_interval'] ?? 0 ) )
		);

		$this->persist( true );
	}

	/**
	 * Set phase weights
	 *
	 * @param array<string, float> $weights Phase weights.
	 * @return void
	 */
	public function set_phase_weights( array $weights ): void {
		$this->phase_weights = $weights;
	}

	/**
	 * Set phase
	 *
	 * @param string $phase Phase name.
	 * @return void
	 */
	public function set_phase( string $phase ): void {
		// Re-entering the phase that is already running (#546): the phase loop calls
		// set_phase() on every resumption slice, but the per-phase reset below is only
		// correct for a genuine transition. On re-entry it would erase the advisor
		// state init_for_job() deliberately preserved across the slice boundary,
		// re-arming the health advisory (one email per slice) and emptying the
		// rolling throughput window every slice.
		if ( ( $this->status['phase'] ?? '' ) === $phase ) {
			return;
		}
		unset( $this->status['database_embed'] );
		$this->status['phase']          = $phase;
		$this->status['phase_progress'] = 0.0;
		$this->status['current_item']   = '';
		// Reset per-phase health-advisor state (#522): items_processed/bytes_processed
		// mean different things in different phases (e.g. upload overwrites items_* with
		// byte offsets), so a throughput sample spanning a phase boundary would be
		// meaningless. A fresh phase starts its own rolling window and its own advisory.
		$this->status['throughput_history']               = [];
		$this->status['archive_close_history']            = [];
		$this->status['upload_part_history']              = [];
		$this->status['last_sample_time']                 = 0;
		$this->status['last_sample_items_processed']      = 0;
		$this->status['last_sample_bytes_processed']      = 0;
		$this->status['last_sample_items_total']          = 0;
		$this->status['part_size_at_floor']               = false;
		$this->status['degradation_detected']             = false;
		$this->status['rolling_files_per_minute']         = 0.0;
		$this->status['rolling_bytes_per_minute']         = 0.0;
		$this->status['rolling_eta_seconds']              = null;
		$this->status['health_advisory']                  = null;
		$this->status['health_advisory_logged']           = false;
		$this->status['health_advisory_last_logged_at']   = 0;
		$this->status['health_advisory_last_eta_seconds'] = null;
		$this->persist( true );
		// Note: Phase start logging is handled in BackupEngine to avoid duplicate logs.
	}

	/**
	 * Complete phase
	 *
	 * @param string $phase Phase name.
	 * @return void
	 */
	public function complete_phase( string $phase ): void {
		if ( ! isset( $this->status['completed_phases'] ) ) {
			$this->status['completed_phases'] = [];
		}
		// Idempotent (#1065): BackupEngine's phase loop is the only intended caller, but a
		// phase handler calling this too (as DatabaseBackup::export() used to for 'db')
		// must not double-count the phase's weight in calculate_overall_progress().
		if ( ! \in_array( $phase, $this->status['completed_phases'], true ) ) {
			$this->status['completed_phases'][] = $phase;
		}
		$this->status['phase_progress']     = 100.0;
		if ( 'files' === $phase ) {
			$this->preserve_file_phase_session_totals();
		}
		$this->persist( true );
		// Note: Phase completion logging is handled in BackupEngine to avoid duplicate logs.
	}

	/**
	 * Preserve the current items_processed/items_total as the file phase's session
	 * totals, without marking the phase complete.
	 *
	 * Complete_phase( 'files' ) normally captures these once BackupEngine's phase loop
	 * confirms the files phase returned successfully. A failure that happens after all
	 * files are processed but before that -- archive-entry verification, for instance --
	 * throws first, so the completion line's accounting was never captured and a failure
	 * summary built from the raw items_* counters could read a finished file phase as
	 * incomplete, or (once a later phase overwrites items_* with its own units, e.g.
	 * upload's byte offsets) as something else's numbers entirely (#740). Never decrease
	 * session total: later segments must not overwrite with a lower value.
	 *
	 * @return void
	 */
	public function preserve_file_phase_session_totals(): void {
		$current_processed                       = (int) ( $this->status['items_processed'] ?? 0 );
		$current_total                           = (int) ( $this->status['items_total'] ?? 0 );
		$existing_session                        = (int) ( $this->status['session_items_total'] ?? 0 );
		$this->status['session_items_processed'] = $current_processed;
		$this->status['session_items_total']     = $current_total > $existing_session ? $current_total : $existing_session;
	}

	/**
	 * Update phase progress
	 *
	 * During the files phase, later resumptions may only have a subset of components
	 * (e.g. only wp_core), so the per-resumption total can be smaller than the
	 * cumulative total. Never decrease items_total so the UI does not show a lower
	 * total than already displayed.
	 *
	 * @param int $processed Items processed.
	 * @param int $total     Total items.
	 * @return void
	 */
	public function update_phase_progress( int $processed, int $total ): void {
		$existing_total = (int) ( $this->status['items_total'] ?? 0 );
		if ( 'files' === ( $this->status['phase'] ?? '' ) && $existing_total > 0 && $total < $existing_total ) {
			$total = $existing_total;
		}
		$this->status['items_processed'] = $processed;
		$this->status['items_total']     = $total;
		$this->status['phase_progress']  = $total > 0 ? ( $processed / $total ) * 100 : 0;
		$this->persist();
	}

	/**
	 * Update cumulative upload-phase progress (#1064).
	 *
	 * A dedicated sibling of update_phase_progress(), which is scoped to whatever the
	 * caller passes as processed/total -- ChunkedUploader used to set that to the
	 * *current archive part's* byte offset/size, so the whole-phase phase_progress
	 * sawtoothed 0->100 once per part instead of advancing across the phase, and
	 * items_processed/items_total (the Files row's counters) were stomped with byte
	 * offsets in the process. Here, $bytes_done/$bytes_total are the caller's cumulative
	 * view across every part and every destination in the upload phase (StorageManager
	 * computes the baseline from each destination's persisted completed-parts checkpoint,
	 * which is idempotent across retries and resumption segments), so phase_progress
	 * advances monotonically for the phase as a whole. items_processed/items_total are
	 * left untouched -- the Files/Data row already falls back to session_items_total
	 * during this phase (#740) and does not need a byte-offset substitute.
	 *
	 * @since 1.0.0
	 *
	 * @param int $bytes_done  Bytes committed so far across every part and destination in the upload phase.
	 * @param int $bytes_total Total bytes the upload phase will transfer across every part and destination.
	 * @param int $parts_done  Archive parts fully committed so far across every destination.
	 * @param int $parts_total Total archive parts the upload phase will transfer across every destination.
	 * @return void
	 */
	public function update_upload_progress( int $bytes_done, int $bytes_total, int $parts_done, int $parts_total ): void {
		$this->status['upload_bytes_done']  = $bytes_done;
		$this->status['upload_bytes_total'] = $bytes_total;
		$this->status['upload_parts_done']  = $parts_done;
		$this->status['upload_parts_total'] = $parts_total;

		$computed = $bytes_total > 0 ? min( 100.0, ( $bytes_done / $bytes_total ) * 100.0 ) : 0.0;
		// Never let phase_progress regress: callers are expected to report a monotonically
		// non-decreasing view, but this is cheap insurance against a stale/out-of-order
		// call (e.g. a retried part re-reporting a lower in-flight offset) visibly walking
		// the bar backwards.
		$existing                       = (float) ( $this->status['phase_progress'] ?? 0.0 );
		$this->status['phase_progress'] = max( $existing, $computed );
		$this->persist();
	}

	/**
	 * Persist the per-destination upload-phase breakdown (#1082): which destinations are
	 * pending/active/complete/failed, and each one's own parts/bytes progress. A sibling of
	 * update_upload_progress() -- that method keeps the flattened phase-wide sum the
	 * "Uploaded:" row reads today, this keeps the per-destination detail a multi-destination
	 * job needs to say *which* destinations are done versus which one is still going.
	 *
	 * Callers (StorageManager, via the backupridge_upload_archive_started/completed and
	 * backupridge_upload_provider_failed actions) re-derive the whole map fresh from
	 * upload_state on every call rather than mutating one destination's row in place, so this
	 * is idempotent across retries and resumption segments the same way the checkpoint itself
	 * is.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, array<string, mixed>> $by_provider Provider ID => row (id, label, type,
	 *                                                          state, parts_done, parts_total,
	 *                                                          bytes_done, bytes_total, started_at,
	 *                                                          bytes_per_second, error).
	 * @return void
	 */
	public function update_upload_destinations( array $by_provider ): void {
		$destinations = array_values( $by_provider );

		$done = 0;
		foreach ( $destinations as $row ) {
			// "Done" means no further work will happen on this destination in this job run --
			// a failed destination is not still in flight, even though it never reached
			// 'complete'.
			if ( in_array( $row['state'] ?? '', [ 'complete', 'failed' ], true ) ) {
				++$done;
			}
		}

		$this->status['upload_destinations_total'] = count( $destinations );
		$this->status['upload_destinations_done']  = $done;
		$this->status['upload_destinations']       = $destinations;
		$this->persist();
	}

	/**
	 * Set current item
	 *
	 * @param string $item Current item name.
	 * @return void
	 */
	public function set_current_item( string $item ): void {
		$this->status['current_item'] = $item;
		// Do NOT persist for every item — throttling handles it.
	}

	/**
	 * Update sub-phase status
	 *
	 * @param string $sub_phase Sub-phase description.
	 * @return void
	 */
	public function update_sub_phase( string $sub_phase ): void {
		$this->status['current_item'] = $sub_phase;
		// Do NOT persist for every update — throttling handles it.
	}

	/**
	 * Publish committed database bytes and the last report time for the next request.
	 *
	 * @param int        $done        Committed bytes from the SQL dump.
	 * @param int        $total       Total bytes in the SQL dump.
	 * @param string     $message     Formatted progress shared with the job log.
	 * @param float      $reported_at Time of this report in seconds.
	 * @param float|null $deadline Monotonic deadline for an opportunistic patch.
	 * @return bool Whether a progress report was published.
	 */
	public function update_database_embed_progress( int $done, int $total, string $message, float $reported_at, ?float $deadline = null ): bool {
		if ( $this->status_writes_muted ) {
			return false;
		}

		$embed = [
			'done'        => $done,
			'total'       => $total,
			'message'     => $message,
			'reported_at' => $reported_at,
		];
		$last_updated = \time();
		$previous     = OptionPersistence::patch_array(
			'backupridge_status_' . $this->job_id,
			static function ( ?array $current ) use ( $embed, $reported_at, $last_updated ): ?array {
				if ( 'files' !== ( $current['phase'] ?? '' ) ) {
					return null;
				}
				$last_report = $current['database_embed']['reported_at'] ?? null;
				if ( null !== $last_report && $reported_at - $last_report < MINUTE_IN_SECONDS ) {
					return null;
				}
				return [
					'database_embed' => $embed,
					'last_updated'   => $last_updated,
				];
			},
			$deadline
		);
		if ( null === $previous ) {
			return false;
		}

		$this->status['database_embed'] = $embed;
		$this->status['last_updated']   = $last_updated;
		$this->last_persist_time        = \microtime( true );
		return true;
	}

	/**
	 * Recover the byte total from the archive checkpoint after a lost status write.
	 *
	 * @param int $bytes Cumulative processed bytes at the durable archive cursor.
	 */
	public function reconcile_database_embed_bytes( int $bytes ): void {
		$delta = $bytes - (int) ( $this->status['bytes_processed'] ?? 0 );
		if ( 0 !== $delta ) {
			$this->add_bytes_processed( $delta, false );
		}
	}

	/**
	 * Save the cumulative byte counters on an embed hand-off.
	 */
	public function persist_database_embed_counters(): void {
		if ( $this->status_writes_muted ) {
			return;
		}
		try {
			$this->refresh_timing();
			$counters = array_intersect_key(
				$this->status,
				array_flip( [ 'bytes_processed', 'bytes_per_second', 'bytes_per_second_smoothed', 'elapsed_time', 'last_updated', 'remaining_time', 'estimated_completion' ] )
			);
			OptionPersistence::patch_array(
				'backupridge_status_' . $this->job_id,
				static fn( ?array $current ): ?array => 'files' === ( $current['phase'] ?? '' ) ? $counters : null,
				\hrtime( true ) / 1e9 + 0.1
			);
		} catch ( \Throwable $ignored ) {
			// Status counters are advisory. The archive cursor is already checkpointed.
			return;
		}
	}

	/**
	 * Add bytes processed
	 *
	 * @param int  $bytes   Bytes processed.
	 * @param bool $persist Whether to publish immediately under the standard status throttle.
	 * @return void
	 */
	public function add_bytes_processed( int $bytes, bool $persist = true ): void {
		$this->status['bytes_processed']  = ( $this->status['bytes_processed'] ?? 0 ) + $bytes;
		$elapsed                          = max( 1, \time() - ( $this->status['start_time'] ?? \time() ) );
		$this->status['bytes_per_second'] = $this->status['bytes_processed'] / $elapsed;
		$prev                             = (float) ( $this->status['bytes_per_second_smoothed'] ?? 0 );
		if ( $prev <= 0 ) {
			$this->status['bytes_per_second_smoothed'] = $this->status['bytes_per_second'];
		} else {
			$alpha                                     = self::ETA_BPS_SMOOTHING_ALPHA;
			$this->status['bytes_per_second_smoothed'] = $alpha * $this->status['bytes_per_second'] + ( 1 - $alpha ) * $prev;
		}
		if ( $persist ) {
			$this->persist();
		}
	}

	/**
	 * Set bytes total
	 *
	 * @param int $bytes Total bytes.
	 * @return void
	 */
	public function set_bytes_total( int $bytes ): void {
		$this->status['bytes_total'] = $bytes;
	}

	/**
	 * Record whether the effective archive part-size ceiling is currently pinned to
	 * the ArchiveOperationEstimator floor rather than a value auto-detect can still
	 * narrow further (#742).
	 *
	 * Lets the health advisory's remedy text say what is actually binding instead of
	 * always pointing at "Auto-detect host capabilities", even on a run where
	 * auto-detect has already done everything it can and the host's own disk/CPU
	 * speed is the real constraint.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $at_floor Whether this slice's effective part-size ceiling is pinned to the floor.
	 * @return void
	 */
	public function set_part_size_at_floor( bool $at_floor ): void {
		$this->status['part_size_at_floor'] = $at_floor;
	}

	/**
	 * Record an archive-close sample for degradation detection (#608).
	 *
	 * The periodic files/bytes-per-minute sampling in update_health_metrics() is a
	 * fixed wall-clock-time signal: a sample window that happens to contain a part
	 * close reads as a throughput collapse even when the close is proportional to the
	 * part's own size and nothing about the host got slower. Archive closes are
	 * already timed precisely by FileBackup (the same measurement that feeds
	 * ArchiveOperationEstimator's seconds-per-MB model); recording each one here keeps
	 * a short chronological series of per-close throughput (MB/s, i.e. basis bytes
	 * divided by close duration) that update_health_metrics() prefers over the
	 * time-windowed series while in the files phase, because it compares like with
	 * like (bytes actually rewritten per second the close took) instead of being
	 * shaped by how the sampling window happened to land relative to a close.
	 *
	 * Mirrors ArchiveOperationEstimator::record_duration()'s minimum-bytes guard: a
	 * close below ARCHIVE_CLOSE_MIN_SAMPLE_BYTES is dominated by fixed overhead, not
	 * throughput, and would skew the series rather than inform it.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $basis_bytes Disk-size basis of the close (pre-close part size plus committed bytes).
	 * @param float $duration    Wall-clock seconds the close took.
	 * @return void
	 */
	public function record_archive_close_sample( int $basis_bytes, float $duration ): void {
		if ( $basis_bytes < self::ARCHIVE_CLOSE_MIN_SAMPLE_BYTES || $duration <= 0.0 ) {
			return;
		}

		$megabytes = $basis_bytes / ( 1024 * 1024 );

		$history   = $this->status['archive_close_history'] ?? [];
		$history[] = [
			'basis_bytes'      => $basis_bytes,
			'duration_seconds' => $duration,
			'seconds_per_mb'   => $duration / $megabytes,
			'mb_per_second'    => $megabytes / $duration,
			'ts'               => \time(),
		];
		if ( count( $history ) > self::ARCHIVE_CLOSE_HISTORY_MAX_SAMPLES ) {
			$history = array_slice( $history, -self::ARCHIVE_CLOSE_HISTORY_MAX_SAMPLES );
		}
		$this->status['archive_close_history'] = $history;

		$this->persist( true );
	}

	/**
	 * Record an upload-part sample for degradation detection (#804).
	 *
	 * Mirrors {@see record_archive_close_sample()} for the upload phase: the periodic
	 * bytes-per-minute sampling in update_health_metrics() is a fixed wall-clock-time
	 * signal, and chunked multipart uploads complete in bursts (several parts finish
	 * within a couple of seconds, then a sample window contains mostly in-flight
	 * progress), so a window that lands across that cadence reads as a throughput
	 * collapse with no real slowdown behind it. ChunkedUploader already times each part
	 * upload for retry bookkeeping; recording it here keeps a short chronological series
	 * of per-part throughput (MB/s) that update_health_metrics() prefers over the
	 * time-windowed series while in the upload phase, because it compares like with like
	 * (bytes actually transferred per second that part took) instead of being shaped by
	 * how the sampling window happened to land relative to part completions.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $bytes    Size of the completed part, in bytes.
	 * @param float $duration Wall-clock seconds the part upload took.
	 * @return void
	 */
	public function record_upload_part_sample( int $bytes, float $duration ): void {
		if ( $bytes <= 0 || $duration <= 0.0 ) {
			return;
		}

		$megabytes = $bytes / ( 1024 * 1024 );

		$history   = $this->status['upload_part_history'] ?? [];
		$history[] = [
			'bytes'            => $bytes,
			'duration_seconds' => $duration,
			'mb_per_second'    => $megabytes / $duration,
			'ts'               => \time(),
		];
		if ( count( $history ) > self::UPLOAD_PART_HISTORY_MAX_SAMPLES ) {
			$history = array_slice( $history, -self::UPLOAD_PART_HISTORY_MAX_SAMPLES );
		}
		$this->status['upload_part_history'] = $history;

		$this->persist( true );
	}

	/**
	 * Set complete
	 *
	 * Logs a detailed summary line (files, data, duration, resumptions, parts) then the
	 * terminal line. When one or more upload destinations failed (#597) the job's real
	 * terminal status is complete_with_warnings, so the log must not sign off with an
	 * unqualified success message and the status payload must stay distinguishable from
	 * a clean run — otherwise the downloaded log contradicts the "Backup Complete with
	 * Warnings" email sent about the same job.
	 *
	 * @param array<string, int>    $context           Optional: resumption_count, unscheduled_restart_count, archive_count for the summary.
	 * @param array<string, string> $upload_failures   Failed destinations as label => error message
	 *                                                 (see StorageManager::describe_upload_failures()).
	 * @param int                   $destination_total Total destinations attempted, for the "N of M" wording.
	 * @return void
	 */
	public function set_complete( array $context = [], array $upload_failures = [], int $destination_total = 0 ): void {
		$has_warnings = ! empty( $upload_failures );

		$this->status['progress']       = 100.0;
		$this->status['phase']          = $has_warnings ? self::PHASE_COMPLETE_WITH_WARNINGS : 'complete';
		$this->status['phase_progress'] = 100.0;
		if ( $has_warnings ) {
			$this->status['upload_failures'] = $upload_failures;
		}
		// Align total with actual so progress display shows e.g. 78 MB / 78 MB at 100%, not 78 / 124.
		$processed = (int) ( $this->status['bytes_processed'] ?? 0 );
		if ( $processed > 0 ) {
			$this->status['bytes_total'] = $processed;
		}
		// Restore file count for completion summary (upload phase overwrites items_* with bytes).
		if ( isset( $this->status['session_items_processed'], $this->status['session_items_total'] ) ) {
			$this->status['items_processed'] = $this->status['session_items_processed'];
			$this->status['items_total']     = $this->status['session_items_total'];
		}
		$this->persist( true );

		$this->record_files_per_minute();

		$summary = $this->build_completion_summary_message( $context );
		if ( '' !== $summary ) {
			$this->log_manager->log( $this->job_id, 'info', $summary );
		}

		if ( $has_warnings ) {
			$this->log_manager->log(
				$this->job_id,
				'warning',
				self::build_completion_warning_message( $upload_failures, $destination_total )
			);
			return;
		}

		$this->log_manager->log( $this->job_id, 'info', 'Backup completed successfully.' );
	}

	/**
	 * Build the terminal log line for a job that finished with upload failures (#597).
	 *
	 * Names the failed destination(s) and their error so the downloaded log is
	 * self-sufficient for support — the reader should not have to correlate it with
	 * the notification email to learn the backup never reached offsite storage.
	 *
	 * @param array<string, string> $upload_failures   Failed destinations as label => error message.
	 * @param int                   $destination_total Total destinations attempted (0 when unknown).
	 * @return string
	 */
	private static function build_completion_warning_message( array $upload_failures, int $destination_total ): string {
		$failed_count = count( $upload_failures );
		$total        = $destination_total >= $failed_count ? $destination_total : $failed_count;

		$details = [];
		foreach ( $upload_failures as $destination => $message ) {
			$details[] = '' !== (string) $message
				? sprintf( '%s: %s', $destination, $message )
				: (string) $destination;
		}

		return sprintf(
			/* translators: 1: number of failed destinations, 2: total destinations, 3: semicolon-separated "destination: error" list */
			\__( 'Backup completed with warnings: %1$d of %2$d destinations failed (%3$s). The backup did not reach every configured destination.', 'backupridge' ),
			$failed_count,
			$total,
			implode( '; ', $details )
		);
	}

	/**
	 * Feed this run's files/minute archiving rate into the cross-job host performance
	 * profile (#520), so per-run throughput is not thrown away once the job completes.
	 *
	 * @return void
	 */
	private function record_files_per_minute(): void {
		$files = (int) ( $this->status['session_items_total'] ?? $this->status['items_total'] ?? 0 );
		if ( $files <= 0 ) {
			return;
		}
		$elapsed = (int) ( $this->status['elapsed_time'] ?? 0 );
		if ( 0 === $elapsed ) {
			$elapsed = \time() - ( (int) ( $this->status['start_time'] ?? \time() ) );
		}
		if ( $elapsed <= 0 ) {
			return;
		}
		HostPerformanceProfile::record_files_per_minute_sample( $files / ( $elapsed / 60 ) );
	}

	/**
	 * Log a failure summary to the backup log (instance: uses current status).
	 *
	 * @param string $reason Failure reason message.
	 * @return void
	 */
	public function log_failure_summary( string $reason ): void {
		self::log_failure_summary_from_snapshot( $this->log_manager, $this->job_id ?? '', $reason, $this->get_status() );
	}

	/**
	 * Log a failure summary to the backup log (static: for use when status is from option or snapshot).
	 *
	 * @param LogManager          $log_manager Log manager instance.
	 * @param string              $job_id     Job ID.
	 * @param string              $reason     Failure reason.
	 * @param array<string,mixed> $snapshot   Optional status snapshot (progress, phase, items_*, bytes_*).
	 * @param bool                $aborted    True if job was stopped by user (logs as warning, "Backup stopped.").
	 * @return void
	 */
	public static function log_failure_summary_from_snapshot( LogManager $log_manager, string $job_id, string $reason, array $snapshot = [], bool $aborted = false ): void {
		$msg   = self::build_failure_summary_message( $reason, $snapshot, $aborted );
		$level = $aborted ? 'warning' : 'error';
		$log_manager->log( $job_id, $level, $msg );
	}

	/**
	 * Build completion summary one-line message.
	 *
	 * @param array<string, int> $context Optional resumption_count, unscheduled_restart_count, archive_count.
	 * @return string Summary line or empty if nothing to report.
	 */
	private function build_completion_summary_message( array $context ): string {
		$files   = (int) ( $this->status['session_items_total'] ?? $this->status['items_total'] ?? 0 );
		$bytes   = (int) ( $this->status['bytes_processed'] ?? 0 );
		$elapsed = (int) ( $this->status['elapsed_time'] ?? 0 );
		if ( 0 === $elapsed ) {
			$elapsed = \time() - ( (int) ( $this->status['start_time'] ?? \time() ) );
		}
		$parts   = [];
		$parts[] = 'Files: ' . $files;
		$parts[] = 'Data: ' . ( \function_exists( 'size_format' ) ? \size_format( $bytes, 2 ) : ( round( $bytes / 1024 / 1024, 2 ) . ' MB' ) );
		$parts[] = 'Duration: ' . self::format_duration_seconds( $elapsed );
		if ( isset( $context['archive_total_bytes'] ) && $context['archive_total_bytes'] > 0 ) {
			$compressed = (int) $context['archive_total_bytes'];
			$parts[]    = 'Compressed: ' . ( \function_exists( 'size_format' ) ? \size_format( $compressed, 2 ) : ( round( $compressed / 1024 / 1024, 2 ) . ' MB' ) );
		}
		$scheduled   = (int) ( $context['resumption_count'] ?? 0 );
		$unscheduled = (int) ( $context['unscheduled_restart_count'] ?? 0 );
		if ( $unscheduled > 0 ) {
			// #700: restarts the watchdog had to force (host killed the slice before it
			// could hand off) never increment resumption_count; reporting only the
			// scheduled number made a kill-riddled run read as an unremarkable backup.
			$parts[] = 'Resumptions: ' . $scheduled . ' scheduled, ' . $unscheduled . ' unscheduled (host killed the slice)';
		} elseif ( $scheduled > 0 ) {
			$parts[] = 'Resumptions: ' . $scheduled;
		}
		if ( isset( $context['archive_count'] ) && $context['archive_count'] > 0 ) {
			$parts[] = 'Parts: ' . (int) $context['archive_count'];
		}
		return 'Backup complete. ' . implode( ', ', $parts );
	}

	/**
	 * Build failure summary one-line message from snapshot.
	 *
	 * @param string              $reason   Failure reason.
	 * @param array<string,mixed> $snapshot Status snapshot.
	 * @param bool                $aborted  True if backup was stopped by user.
	 * @return string Summary line.
	 */
	private static function build_failure_summary_message( string $reason, array $snapshot, bool $aborted = false ): string {
		$prefix = $aborted ? 'Backup stopped.' : 'Backup failed.';
		if ( empty( $snapshot ) ) {
			return $prefix . ' Reason: ' . $reason;
		}
		$progress = isset( $snapshot['progress'] ) ? round( (float) $snapshot['progress'], 1 ) : null;
		$phase    = $snapshot['phase'] ?? '';
		// Prefer the file phase's preserved session totals over the raw items_* counters,
		// same as the completion line: a failure that happens once all files are already
		// processed (verification, or any later phase where upload's byte-offset writes
		// have since overwritten items_*) must report the file count that was actually
		// reached, not whatever items_processed/items_total happen to hold now (#740).
		$session_items_total = isset( $snapshot['session_items_total'] ) ? (int) $snapshot['session_items_total'] : 0;
		if ( $session_items_total > 0 ) {
			$items_p = (int) ( $snapshot['session_items_processed'] ?? $session_items_total );
			$items_t = $session_items_total;
		} else {
			$items_p = (int) ( $snapshot['items_processed'] ?? 0 );
			$items_t = (int) ( $snapshot['items_total'] ?? 0 );
		}
		$bytes_p = (int) ( $snapshot['bytes_processed'] ?? 0 );
		$bytes_t = (int) ( $snapshot['bytes_total'] ?? 0 );
		$parts   = [ $prefix ];
		if ( null !== $progress ) {
			$parts[] = 'Progress: ' . $progress . '%';
		}
		if ( '' !== $phase ) {
			$parts[] = 'Phase: ' . $phase;
		}
		if ( $items_t > 0 ) {
			$parts[] = 'Files: ' . $items_p . '/' . $items_t;
		}
		if ( $bytes_t > 0 ) {
			$data_str = \function_exists( 'size_format' ) ? \size_format( $bytes_p, 2 ) . ' / ' . \size_format( $bytes_t, 2 ) : ( $bytes_p . ' / ' . $bytes_t . ' B' );
			$parts[]  = 'Data: ' . $data_str;
		}
		$parts[] = 'Reason: ' . $reason;
		return implode( ' ', $parts );
	}

	/**
	 * Format seconds as human-readable duration (e.g. 14m 22s).
	 *
	 * @param int $seconds Elapsed seconds.
	 * @return string Formatted duration.
	 */
	private static function format_duration_seconds( int $seconds ): string {
		return DurationFormatter::format_seconds( $seconds );
	}

	/**
	 * Log a message (delegates to LogManager)
	 *
	 * @param string $job_id  Job ID.
	 * @param string $level   Log level (info, warning, error, critical).
	 * @param string $message Log message.
	 * @param bool   $nonblocking Skip the entry if the log is locked.
	 * @return void
	 */
	public function log( string $job_id, string $level, string $message, bool $nonblocking = false ): void {
		$this->log_manager->log( $job_id, $level, $message, $nonblocking );
	}

	/**
	 * Log the execution-window line unconditionally, bypassing the per-key dedup that
	 * normally collapses it to one line per actual change (#737).
	 *
	 * The dedup (#539) is right for the steady state and wrong immediately after a
	 * kill: that is the one moment the reader needs the line, and it is exactly when
	 * the string is most likely to be unchanged (a kill the learner has already
	 * converged on repeats the same numbers). Suppressing it there hides whether the
	 * window responded to the event at all -- the observability gap #737 documents
	 * from the field log, where every post-kill `Execution window:` line was dropped.
	 *
	 * Records the emitted line as the dedup baseline, so the next ordinary
	 * log_if_changed() call still measures "changed" against what was really last
	 * written to the log.
	 *
	 * @since 1.34.0
	 *
	 * Takes the job ID explicitly, like log() and log_if_changed() and unlike the
	 * instance's own $job_id: callers reach this from the archive-resume path, which
	 * runs with a job ID in hand and cannot assume init_for_job() has bound this
	 * instance to it.
	 *
	 * @param string $job_id          Job ID.
	 * @param int    $resume_interval Optional. The job's current resume interval in seconds; 0 to omit.
	 * @return void
	 */
	public function log_execution_window( string $job_id, int $resume_interval = 0 ): void {
		$message                        = 'Execution window: ' . self::get_execution_window_for_log( $resume_interval );
		$dedup                          = $this->status['dedup_log_keys'] ?? [];
		$dedup['execution_window']      = $message;
		$this->status['dedup_log_keys'] = $dedup;
		$this->persist( true );
		$this->log_manager->log( $job_id, 'info', $message );
	}

	/**
	 * Log a message only if it differs from the last message logged under the same key.
	 *
	 * Used to collapse per-resumption boilerplate (archive handler selection, resumed
	 * archive part, cached file scan summary, phase start, progress percentages) that
	 * would otherwise repeat verbatim on every resumption segment (#539) — a slow host
	 * with dozens of segments could otherwise print the same line 15+ times. The last
	 * message per key is persisted on the job status so the dedup survives resumption's
	 * stateless request boundary.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id  Job ID.
	 * @param string $level   Log level (info, warning, error, critical).
	 * @param string $key     Dedup key identifying this line's call site (e.g. 'archive_handler').
	 * @param string $message Log message.
	 * @return void
	 */
	public function log_if_changed( string $job_id, string $level, string $key, string $message ): void {
		$dedup = $this->status['dedup_log_keys'] ?? [];
		if ( \array_key_exists( $key, $dedup ) && $dedup[ $key ] === $message ) {
			return;
		}
		$dedup[ $key ]                  = $message;
		$this->status['dedup_log_keys'] = $dedup;
		$this->persist( true );
		$this->log_manager->log( $job_id, $level, $message );
	}

	/**
	 * Get status
	 *
	 * @return array<string, mixed> Status array.
	 */
	public function get_status(): array {
		return $this->status;
	}

	/**
	 * Force persist status to database immediately.
	 *
	 * Use when the total estimate has been refined (e.g. after DB export) so the
	 * updated value is saved before the next phase or resumption.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function force_persist(): void {
		$this->persist( true );
	}

	/**
	 * Calculate overall progress using weighted phase calculation
	 *
	 *
	 * @return float Progress percentage (0-100).
	 */
	private function calculate_overall_progress(): float {
		// Short-circuit when backup is complete. complete_with_warnings (#597) is also
		// terminal at 100% — without it, persist() would recompute progress from the
		// phase weights and drop a finished job back below 100.
		$phase = $this->status['phase'] ?? '';
		if ( 'complete' === $phase || self::PHASE_COMPLETE_WITH_WARNINGS === $phase ) {
			return 100.0;
		}

		// Weights are set after init_for_job in BackupEngine; until then keep existing progress so the dashboard
		// does not show 0% when status is read right after a resumption starts.
		if ( empty( $this->phase_weights ) ) {
			return (float) ( $this->status['progress'] ?? 0 );
		}

		// array_unique defends against status options persisted before #1065 (a duplicate
		// 'db' entry written by an older version of DatabaseBackup::export()) so an
		// upgrade does not keep rendering an inflated total from stale data.
		$completed = \array_unique( (array) ( $this->status['completed_phases'] ?? [] ) );
		$current   = $this->status['phase'] ?? 'init';
		$phase_pct = $this->status['phase_progress'] ?? 0.0;

		$total = 0.0;
		foreach ( $completed as $p ) {
			$total += $this->phase_weights[ $p ] ?? 0;
		}

		// Only add current-phase fractional progress if it is NOT already in completed_phases.
		// complete_phase() adds the phase to completed_phases but does not change status['phase'],
		// so without this guard the current phase weight would be double-counted.
		if ( ! in_array( $current, $completed, true ) ) {
			$total += ( $phase_pct / 100.0 ) * ( $this->phase_weights[ $current ] ?? 0 );
		}

		return round( min( 100.0, $total ), 2 );
	}

	/**
	 * Estimate completion time
	 *
	 *
	 * @return int|null Estimated seconds remaining, or null if cannot calculate.
	 */
	private function estimate_completion_time(): ?int {
		$elapsed = \time() - ( $this->status['start_time'] ?? \time() );
		if ( $elapsed < self::ETA_MIN_ELAPSED_SECONDS ) {
			return null;
		}

		$phase = (string) ( $this->status['phase'] ?? '' );

		// The upload phase's byte counters (bytes_processed/bytes_total) belong to
		// (#1066) -- bytes_total - bytes_processed is 0 for the whole phase, which used
		// to render as the false "Almost done" (remaining_time = 0, not null). Use the
		// upload-phase rolling ETA instead: update_health_metrics() now samples
		// upload_bytes_done/upload_bytes_total (#1064) into the same rolling-throughput
		// projection every other phase uses, correctly returning null (evidence guards
		// pending, renders "Calculating...") rather than a false zero.
		if ( 'upload' === $phase ) {
			$rolling = $this->status['rolling_eta_seconds'] ?? null;
			if ( null === $rolling ) {
				return null;
			}
			return min( (int) round( $rolling ), self::ETA_MAX_REMAINING_SECONDS );
		}

		$smoothed = (float) ( $this->status['bytes_per_second_smoothed'] ?? 0 );
		$bps      = $smoothed > 0 ? $smoothed : ( (float) ( $this->status['bytes_per_second'] ?? 0 ) );
		if ( $bps <= 0 ) {
			return null;
		}
		$remaining = ( $this->status['bytes_total'] ?? 0 ) - ( $this->status['bytes_processed'] ?? 0 );
		// Zero (or negative) bytes remaining outside the finalize phase means the byte
		// model simply hasn't started reflecting this phase yet, not that the job is
		// genuinely about to finish -- reporting 0 here is what used to render "Almost
		// done" for phases that were nowhere near done (#1066). Only finalize is allowed
		// to be genuinely at zero remaining.
		if ( $remaining <= 0 && 'finalize' !== $phase ) {
			return null;
		}
		$remaining_seconds = (int) ceil( max( 0, $remaining ) / $bps );
		if ( $remaining_seconds > self::ETA_MAX_REMAINING_SECONDS ) {
			$remaining_seconds = self::ETA_MAX_REMAINING_SECONDS;
		}
		return $remaining_seconds;
	}

	/**
	 * Whether the archive-close series carries enough evidence to drive a degradation
	 * verdict on its own (#713).
	 *
	 * Two independent guards, both required, keep an overhead-dominated close series
	 * (fast hosts, sub-second closes) from masquerading as a real throughput decay:
	 *
	 * - Evidence duration: mirrors the ETA evidence guard (#548) -- the series must
	 *   span at least ARCHIVE_CLOSE_MIN_DURATION_FOR_DECAY_SECONDS of total measured
	 *   close time, not just DegradationDetector::DEFAULT_MIN_SAMPLES samples. A
	 *   handful of closes that together took under a second cannot distinguish real
	 *   decay from size-proportional overhead noise.
	 * - Absolute floor: even once there is enough duration, the recent closes must be
	 *   slower than ARCHIVE_CLOSE_ABSOLUTE_FLOOR_SECONDS_PER_MB seconds/MB. No real
	 *   archive write sustains the 100+ MB/s an overhead-dominated close reports;
	 *   recent throughput at or above that floor means the closes are still overhead
	 *   noise, not a real measurement of host speed, however many of them there are.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{duration_seconds?: float, seconds_per_mb?: float}> $close_history Chronological archive-close samples.
	 * @return bool
	 */
	private function close_series_has_decay_evidence( array $close_history ): bool {
		if ( count( $close_history ) < DegradationDetector::DEFAULT_MIN_SAMPLES ) {
			return false;
		}

		if ( ! ThroughputProjector::has_sufficient_evidence( $close_history, DegradationDetector::DEFAULT_MIN_SAMPLES, self::ARCHIVE_CLOSE_MIN_DURATION_FOR_DECAY_SECONDS ) ) {
			return false;
		}

		$half         = (int) floor( count( $close_history ) / 2 );
		$recent_slice = array_slice( $close_history, count( $close_history ) - $half );
		$recent_rates = array_column( $recent_slice, 'seconds_per_mb' );
		if ( empty( $recent_rates ) ) {
			return false;
		}
		$recent_avg_seconds_per_mb = array_sum( $recent_rates ) / count( $recent_rates );

		return $recent_avg_seconds_per_mb > self::ARCHIVE_CLOSE_ABSOLUTE_FLOOR_SECONDS_PER_MB;
	}

	/**
	 * Whether the upload-part series carries enough evidence to drive a degradation
	 * verdict on its own (#804).
	 *
	 * Unlike the archive-close guard this needs only the evidence-duration check, not an
	 * absolute-floor check: the floor on the archive-close side exists to tell a genuine
	 * host-speed measurement apart from sub-second, overhead-dominated closes, which has
	 * no equivalent artifact here -- network throughput legitimately spans orders of
	 * magnitude across sites/providers, so there is no single seconds/MB value that is
	 * "too fast to be real" the way there is for a local archive write. Requiring enough
	 * accumulated evidence duration is sufficient because sampling per completed part
	 * (rather than per fixed wall-clock window) already removes the burst-cadence
	 * artifact this exists to guard against.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{duration_seconds?: float}> $upload_part_history Chronological upload-part samples.
	 * @return bool
	 */
	private function upload_part_series_has_decay_evidence( array $upload_part_history ): bool {
		if ( count( $upload_part_history ) < DegradationDetector::DEFAULT_MIN_SAMPLES ) {
			return false;
		}

		return ThroughputProjector::has_sufficient_evidence( $upload_part_history, DegradationDetector::DEFAULT_MIN_SAMPLES, self::UPLOAD_PART_MIN_DURATION_FOR_DECAY_SECONDS );
	}

	/**
	 * Update rolling throughput, ETA projection, degradation detection and the
	 * early advisory (#522).
	 *
	 * Samples files/min and bytes/min at most once every
	 * THROUGHPUT_SAMPLE_MIN_INTERVAL_SECONDS, keeps the last
	 * THROUGHPUT_HISTORY_MAX_SAMPLES samples, and derives a rolling rate, a
	 * throughput-based ETA, and a sustained-degradation verdict from them. The ETA is
	 * only published once the evidence window has at least THROUGHPUT_MIN_SAMPLES_FOR_ETA
	 * samples spanning at least THROUGHPUT_MIN_DURATION_FOR_ETA_SECONDS (#548) — below
	 * that, a rate is effectively single-point data and the projection it implies is
	 * noise (e.g. a 20-year ETA from one slice that committed 2 files). When either the
	 * projected ETA exceeds the filterable warning threshold or degradation is
	 * detected, logs a single plain-language advisory (never
	 * repeated for the same phase) via the existing log mechanism and fires an
	 * action hook so other channels (admin notice, email) can react.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function update_health_metrics(): void {
		$now              = \time();
		$last_sample_time = (int) ( $this->status['last_sample_time'] ?? 0 );
		$items_processed  = (int) ( $this->status['items_processed'] ?? 0 );
		// The upload phase reports its own cumulative byte model via
		// update_upload_progress() (#1064/#1066) rather than bytes_processed, which is the
		// keep this phase's throughput_history at a permanent zero delta, and with it
		// rolling_eta_seconds and remaining_time (see below).
		$is_upload_phase  = 'upload' === ( $this->status['phase'] ?? '' );
		$bytes_processed  = $is_upload_phase
			? (int) ( $this->status['upload_bytes_done'] ?? 0 )
			: (int) ( $this->status['bytes_processed'] ?? 0 );
		$items_total      = (int) ( $this->status['items_total'] ?? 0 );

		if ( $last_sample_time > 0 && ( $now - $last_sample_time ) >= self::THROUGHPUT_SAMPLE_MIN_INTERVAL_SECONDS ) {
			$duration    = $now - $last_sample_time;
			$files_delta = max( 0, $items_processed - (int) ( $this->status['last_sample_items_processed'] ?? 0 ) );
			$bytes_delta = max( 0, $bytes_processed - (int) ( $this->status['last_sample_bytes_processed'] ?? 0 ) );
			$total_delta = max( 0, $items_total - (int) ( $this->status['last_sample_items_total'] ?? 0 ) );

			// A slice with zero files/bytes progress while items_total grew is the files
			// phase's scan pass discovering more work, not a slow/stalled archiving rate
			// (#742): update_phase_progress(0, ...) is called as each component's file
			// count is found, before anything is actually archived. Recording that
			// wall-clock time as a near-zero throughput sample anchors the rolling
			// window -- and the ETA it drives -- on scan overhead rather than the real
			// archiving rate once it starts, so skip recording a sample for it and only
			// refresh the baseline, the same as the very first observation below.
			$is_scan_dominated = ( 0 === $files_delta && 0 === $bytes_delta && $total_delta > 0 );

			if ( ! $is_scan_dominated ) {
				$history   = $this->status['throughput_history'] ?? [];
				$history[] = [
					'files_delta'      => $files_delta,
					'bytes_delta'      => $bytes_delta,
					'duration_seconds' => (float) $duration,
					'files_per_minute' => ( $files_delta / $duration ) * 60.0,
					'bytes_per_minute' => ( $bytes_delta / $duration ) * 60.0,
					'ts'               => $now,
				];
				if ( count( $history ) > self::THROUGHPUT_HISTORY_MAX_SAMPLES ) {
					$history = array_slice( $history, -self::THROUGHPUT_HISTORY_MAX_SAMPLES );
				}
				$this->status['throughput_history'] = $history;
			}
			$this->status['last_sample_time']            = $now;
			$this->status['last_sample_items_processed'] = $items_processed;
			$this->status['last_sample_bytes_processed'] = $bytes_processed;
			$this->status['last_sample_items_total']     = $items_total;
		} elseif ( 0 === $last_sample_time ) {
			// First observation for this phase: establish the baseline only, no sample yet.
			// Deliberately NOT updated on every call (only here and in the branch above) —
			// otherwise the checkpoint would keep sliding forward on every persist() and the
			// delta at the next real sample would always be ~0 regardless of real progress.
			$this->status['last_sample_time']            = $now;
			$this->status['last_sample_items_processed'] = $items_processed;
			$this->status['last_sample_bytes_processed'] = $bytes_processed;
			$this->status['last_sample_items_total']     = $items_total;
		}

		$history                                  = $this->status['throughput_history'] ?? [];
		$rolling                                  = ThroughputProjector::rolling_throughput( $history, self::THROUGHPUT_ROLLING_WINDOW );
		$this->status['rolling_files_per_minute'] = $rolling['files_per_minute'];
		$this->status['rolling_bytes_per_minute'] = $rolling['bytes_per_minute'];

		$has_eta_evidence = ThroughputProjector::has_sufficient_evidence(
			$history,
			self::THROUGHPUT_MIN_SAMPLES_FOR_ETA,
			self::THROUGHPUT_MIN_DURATION_FOR_ETA_SECONDS,
			self::THROUGHPUT_ROLLING_WINDOW
		);

		$bytes_total_for_phase                = $is_upload_phase
			? (int) ( $this->status['upload_bytes_total'] ?? 0 )
			: (int) ( $this->status['bytes_total'] ?? 0 );
		$remaining_bytes                     = max( 0, $bytes_total_for_phase - $bytes_processed );
		$eta_seconds                         = ( $has_eta_evidence && $rolling['bytes_per_minute'] > 0 )
			? ThroughputProjector::project_eta_seconds( (float) $remaining_bytes, $rolling['bytes_per_minute'] )
			: null;
		$this->status['rolling_eta_seconds'] = $eta_seconds;

		$phase = (string) ( $this->status['phase'] ?? '' );

		// In the files phase, prefer the archive-close throughput series (MB/s, from
		// FileBackup's own close timings) over the time-windowed files/bytes-per-minute
		// series once there is enough of it (#608): a fixed wall-clock sample window
		// that happens to contain a part close reads as a throughput collapse purely
		// because the close is proportional to the part's own size, not because the
		// host got slower. The close series compares like with like and is immune to
		// that artifact. Below the evidence threshold, or outside the files phase (e.g.
		// upload, where no archive closes happen), fall back to the original signal.
		$close_history = $this->status['archive_close_history'] ?? [];
		// Same idea in the upload phase, but against ChunkedUploader's per-part timings
		// (#804): chunked multipart uploads complete in bursts, so a fixed wall-clock
		// window can read that cadence as a throughput collapse within the first couple
		// of minutes of an otherwise steady transfer. Below the evidence threshold, fall
		// back to the time-windowed signal same as the files phase does.
		$upload_part_history = $this->status['upload_part_history'] ?? [];
		if ( 'files' === $phase && $this->close_series_has_decay_evidence( $close_history ) ) {
			$rate_series = array_column( $close_history, 'mb_per_second' );
		} elseif ( 'upload' === $phase && $this->upload_part_series_has_decay_evidence( $upload_part_history ) ) {
			$rate_series = array_column( $upload_part_history, 'mb_per_second' );
		} else {
			// Files/min is the primary decay signal (matches the field case); fall back to
			// bytes/min for phases where item counts aren't meaningful (e.g. upload, which
			// overwrites items_* with byte offsets and so never has a files/min series).
			$rate_series = array_column( $history, 'files_per_minute' );
			if ( 0.0 === array_sum( $rate_series ) ) {
				$rate_series = array_column( $history, 'bytes_per_minute' );
			}
		}
		$degraded                             = DegradationDetector::is_degrading( $rate_series );
		$this->status['degradation_detected'] = $degraded;

		$phase_progress_percent = (float) ( $this->status['phase_progress'] ?? 0.0 );
		$min_advisory_percent   = (float) \apply_filters(
			'backupridge_health_advisory_min_phase_progress_percent',
			self::DEFAULT_HEALTH_ADVISORY_MIN_PHASE_PROGRESS_PERCENT
		);

		$threshold_hours       = (float) \apply_filters( 'backupridge_eta_warning_threshold_hours', self::DEFAULT_ETA_WARNING_THRESHOLD_HOURS );
		$eta_exceeds_threshold = null !== $eta_seconds
			&& $phase_progress_percent >= $min_advisory_percent
			&& $eta_seconds > ( $threshold_hours * HOUR_IN_SECONDS );

		$max_advisory_percent   = (float) \apply_filters(
			'backupridge_health_advisory_max_phase_progress_percent',
			self::DEFAULT_HEALTH_ADVISORY_MAX_PHASE_PROGRESS_PERCENT
		);
		// A warning this close to the phase finishing cannot be acted on -- the field
		// case fired the decay warning at 92% of the upload phase, 8 minutes before it
		// finished (#742). Gating here (rather than only inside
		// should_log_health_advisory()) also blocks the very first fire, not just
		// re-logs of an advisory that tripped earlier while still actionable.
		$still_actionable = $phase_progress_percent < $max_advisory_percent;

		if ( $still_actionable && ( $degraded || $eta_exceeds_threshold ) && $this->should_log_health_advisory( $eta_seconds ) ) {
			$message                                        = $this->build_health_advisory_message( $degraded, $eta_exceeds_threshold, $eta_seconds, $phase );
			$this->status['health_advisory']                = $message;
			$this->status['health_advisory_logged']         = true;
			$this->status['health_advisory_last_logged_at'] = \time();
			$this->status['health_advisory_last_eta_seconds'] = $eta_seconds;

			// A muted instance is a parallel upload worker (#272) computing a partial,
			// single-destination view -- it must not write to the shared job log or the
			// cross-run fingerprint below; the coordinator owns job-level health (#1006).
			if ( ! $this->status_writes_muted ) {
				$fingerprint = self::build_health_advisory_fingerprint( $phase, $degraded, ! empty( $this->status['part_size_at_floor'] ) );
				if ( self::health_advisory_fingerprint_escalates( $fingerprint ) ) {
					self::record_health_advisory_fingerprint( $fingerprint );
					$this->log_manager->log( $this->job_id, 'warning', $message );
				} else {
					$this->log_manager->log( $this->job_id, 'info', self::health_advisory_repeat_message( $degraded ) );
				}
				\do_action( 'backupridge_health_advisory_triggered', $this->job_id, $message, $this->status );
			}
		}
	}

	/**
	 * Build the cross-run dedup fingerprint for a health-advisory condition (#1007):
	 * phase + which signal tripped it (decay takes priority over a slow-but-steady ETA,
	 * matching build_health_advisory_message()'s own precedence) + whether the archive
	 * part size is already at its measured floor, the detail that tells the operator
	 * whether anything could still change. Two fires with the same fingerprint describe
	 * the same underlying condition even when the exact numbers (ETA, rate) differ.
	 *
	 * @param string $phase    Phase the verdict was computed in.
	 * @param bool   $degraded Whether sustained throughput degradation was detected.
	 * @param bool   $at_floor Whether the archive part size is already at its measured floor.
	 * @return string Fingerprint, e.g. "files/decay/at-floor".
	 */
	private static function build_health_advisory_fingerprint( string $phase, bool $degraded, bool $at_floor ): string {
		$condition = $degraded ? 'decay' : 'eta';
		return $phase . '/' . $condition . '/' . ( $at_floor ? 'at-floor' : 'no-floor' );
	}

	/**
	 * Whether a health-advisory fingerprint should log at WARNING (and be recorded as
	 * the new cross-run baseline) rather than INFO (#1007): true the first time any
	 * fingerprint has been recorded, true again once
	 * DEFAULT_HEALTH_ADVISORY_CROSS_RUN_COOLDOWN_SECONDS has elapsed since the stored
	 * one was, and true whenever the fingerprint itself has changed -- a different
	 * phase/cause, or the part size newly hitting its floor, is worth a WARNING
	 * immediately rather than being held to a cooldown that exists only to quiet an
	 * *unchanged* condition repeating run after run.
	 *
	 * @param string $fingerprint Fingerprint from build_health_advisory_fingerprint().
	 * @return bool True when this occurrence should escalate to WARNING.
	 */
	private static function health_advisory_fingerprint_escalates( string $fingerprint ): bool {
		$stored = \get_option( self::HEALTH_ADVISORY_CROSS_RUN_OPTION, [] );
		if ( ! is_array( $stored ) || ( $stored['fingerprint'] ?? null ) !== $fingerprint ) {
			return true;
		}

		$cooldown_seconds = (int) \apply_filters(
			'backupridge_health_advisory_cross_run_cooldown_seconds',
			self::DEFAULT_HEALTH_ADVISORY_CROSS_RUN_COOLDOWN_SECONDS
		);

		return ( \time() - (int) ( $stored['last_logged_at'] ?? 0 ) ) >= $cooldown_seconds;
	}

	/**
	 * Persist the fingerprint just escalated to WARNING as the new cross-run baseline
	 * (#1007), so the next run hitting the same, unchanged condition is held to the
	 * cooldown instead of re-firing a WARNING immediately.
	 *
	 * @param string $fingerprint Fingerprint from build_health_advisory_fingerprint().
	 * @return void
	 */
	private static function record_health_advisory_fingerprint( string $fingerprint ): void {
		\update_option(
			self::HEALTH_ADVISORY_CROSS_RUN_OPTION,
			[
				'fingerprint'    => $fingerprint,
				'last_logged_at' => \time(),
			],
			false
		);
	}

	/**
	 * Short plain-language log line for a repeat occurrence of an unchanged
	 * health-advisory fingerprint within the cross-run cooldown (#1007) -- the full
	 * diagnosis was already logged (and surfaced via the admin notice / email) the
	 * first time; repeating it verbatim on every run of a chronically slow host is
	 * exactly the heartbeat this issue exists to quiet.
	 *
	 * @param bool $degraded Whether sustained throughput degradation was detected.
	 * @return string Short INFO-level message.
	 */
	private static function health_advisory_repeat_message( bool $degraded ): string {
		$condition = $degraded
			? __( 'this host is still limited by its measured speed', 'backupridge' )
			: __( 'the projected duration is still unusually long', 'backupridge' );

		return sprintf(
			/* translators: %s: short description of the unchanged condition. */
			__( 'Backup health notice: %s (previously reported; unchanged since then).', 'backupridge' ),
			$condition
		);
	}

	/**
	 * Whether the health advisory should (re-)log this persist (#581).
	 *
	 * True the first time it trips for this phase. After that, true again once
	 * HEALTH_ADVISORY_RELOG_INTERVAL_SECONDS has elapsed since the last log, or the
	 * projected ETA has moved by at least HEALTH_ADVISORY_RELOG_ETA_CHANGE_FRACTION
	 * since then -- so a log reader can tell whether a long-running advisory is still
	 * accurate, not just that it fired once and went stale.
	 *
	 * @param int|null $eta_seconds Current projected ETA in seconds, if any.
	 * @return bool True when the advisory should log now.
	 */
	private function should_log_health_advisory( ?int $eta_seconds ): bool {
		if ( empty( $this->status['health_advisory_logged'] ) ) {
			return true;
		}

		// A positive last_logged_at is required, not just "elapsed since 0": a job whose
		// advisory was logged before this field existed (or synthetic/legacy state)
		// must not read as instantly overdue and force an immediate re-log.
		$last_logged_at = (int) ( $this->status['health_advisory_last_logged_at'] ?? 0 );
		if ( $last_logged_at > 0 && \time() - $last_logged_at >= self::HEALTH_ADVISORY_RELOG_INTERVAL_SECONDS ) {
			return true;
		}

		$last_eta = $this->status['health_advisory_last_eta_seconds'] ?? null;
		if ( null !== $eta_seconds && null !== $last_eta && $last_eta > 0 ) {
			$change_fraction = abs( $eta_seconds - $last_eta ) / $last_eta;
			if ( $change_fraction >= self::HEALTH_ADVISORY_RELOG_ETA_CHANGE_FRACTION ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build the plain-language health advisory message (#522).
	 *
	 * The "growing archive part" diagnosis and its archive-settings remedy are only
	 * meaningful while the files phase is actively building a part (#608): during
	 * upload (or any other phase) there is no archive part to grow and the recommended
	 * settings cannot affect a network transfer, so a phase-appropriate cause and
	 * remedy is used instead.
	 *
	 * @since 1.0.0
	 *
	 * @param bool     $degraded    Whether sustained throughput degradation was detected.
	 * @param bool     $eta_exceeds Whether the projected ETA exceeds the warning threshold.
	 * @param int|null $eta_seconds Projected seconds remaining (for the message), if any.
	 * @param string   $phase       Phase the degradation/ETA verdict was computed in.
	 * @return string Advisory message.
	 */
	private function build_health_advisory_message( bool $degraded, bool $eta_exceeds, ?int $eta_seconds, string $phase = '' ): string {
		$parts = [];
		if ( $degraded ) {
			$parts[] = 'files' === $phase
				? __( 'Backup throughput is decaying -- each save step is taking longer as the archive grows. This is often caused by a growing archive part on a slow-storage host.', 'backupridge' )
				: __( 'Backup throughput is decaying -- transferring completed data is taking longer over time. This is often caused by network conditions or throttling from the remote storage provider.', 'backupridge' );
		}
		if ( $eta_exceeds && null !== $eta_seconds ) {
			$parts[] = sprintf(
				/* translators: %s: human-readable projected duration (e.g. "2h 30m"). */
				__( 'At the current rate this backup is projected to take %s to finish, which is unusually long.', 'backupridge' ),
				self::format_duration_seconds( $eta_seconds )
			);
		}
		if ( 'files' === $phase && ! empty( $this->status['part_size_at_floor'] ) ) {
			// Auto-detect has already narrowed the part size as far as it goes (#742) --
			// pointing the operator back at the setting that produced this run's
			// configuration would not change the outcome.
			$parts[] = __( 'The archive part size is already at the minimum this host\'s measured close speed allows, so Auto-detect host capabilities cannot reduce it further; the host\'s disk/CPU speed is what is limiting this run.', 'backupridge' );
		} else {
			$parts[] = 'files' === $phase
				? __( 'Review the resumption and performance settings (Settings > Performance & delivery > Auto-detect host capabilities) for a recommended configuration.', 'backupridge' )
				: __( 'Review your network connection and remote storage provider status; the resumption and performance settings (Settings > Performance & delivery) affect archive building, not the upload transfer.', 'backupridge' );
		}

		return __( 'Backup health warning: ', 'backupridge' ) . implode( ' ', $parts );
	}

	/**
	 * Persist status to database
	 *
	 * Throttled to at most once per second (PERF-NF-003).
	 *
	 * @param bool $force Force persist even if throttled.
	 * @return void
	 */
	private function persist( bool $force = false ): void {
		// Always recalculate derived fields in memory so get_status() is accurate.
		$this->status['progress'] = $this->calculate_overall_progress();
		// The upload ETA uses the latest health metrics.
		$this->update_health_metrics();
		$this->refresh_timing();

		// A muted instance (a parallel upload worker, #272) keeps its status in memory but never
		// writes it: the job status option belongs to the process coordinating the job.
		if ( $this->status_writes_muted ) {
			return;
		}

		// Throttle DB writes to at most once per second (PERF-NF-003).
		$now = \microtime( true );
		if ( ! $force && ( $now - $this->last_persist_time ) < 1.0 ) {
			return;
		}

		OptionPersistence::persist_with_retry( 'backupridge_status_' . $this->job_id, $this->status, false );
		$this->last_persist_time = $now;
	}

	/**
	 * Refresh elapsed time and ETA from the current counters.
	 */
	private function refresh_timing(): void {
		$now                                 = \time();
		$this->status['elapsed_time']         = $now - ( $this->status['start_time'] ?? $now );
		$this->status['last_updated']         = $now;
		$this->status['remaining_time']       = $this->estimate_completion_time();
		$this->status['estimated_completion'] = $this->status['remaining_time']
			? $now + $this->status['remaining_time']
			: null;
	}

	/**
	 * Get default status structure
	 *
	 *
	 * @param array<string, mixed> $job Job array.
	 * @return array<string, mixed> Default status structure.
	 */
	private function get_default_status( array $job ): array {
		return [
			'job_id'                   => $job['id'],
			'phase'                    => 'init',
			'phase_progress'           => 0.0,
			'progress'                 => 0.0,
			'completed_phases'         => [],
			'items_processed'          => 0,
			'items_total'              => 0,
			'bytes_processed'          => 0,
			'bytes_total'              => 0,
			'bytes_per_second'         => 0,
			'bytes_per_second_smoothed' => 0.0,
			'current_item'             => '',
			'current_component'        => '',
			'last_updated'             => \time(),
			'start_time'               => \time(),
			'elapsed_time'             => 0,
			'remaining_time'           => null,
			'estimated_completion'     => null,
			'upload_bytes_done'          => 0,
			'upload_bytes_total'         => 0,
			'upload_parts_done'          => 0,
			'upload_parts_total'         => 0,
			'upload_destinations_total'  => 0,
			'upload_destinations_done'   => 0,
			'upload_destinations'        => [],
			'throughput_history'         => [],
			'archive_close_history'      => [],
			'upload_part_history'        => [],
			'last_sample_time'           => 0,
			'last_sample_items_processed' => 0,
			'last_sample_bytes_processed' => 0,
			'last_sample_items_total'    => 0,
			'part_size_at_floor'         => false,
			'rolling_files_per_minute'   => 0.0,
			'rolling_bytes_per_minute'   => 0.0,
			'rolling_eta_seconds'        => null,
			'degradation_detected'       => false,
			'health_advisory'            => null,
			'health_advisory_logged'     => false,
			'health_advisory_last_logged_at'   => 0,
			'health_advisory_last_eta_seconds' => null,
			'header_logged'              => false,
			'dedup_log_keys'             => [],
		];
	}

	/**
	 * Set current component (e.g. uploads, themes) for files phase.
	 *
	 * @since 1.0.0
	 *
	 * @param string $component Component key (e.g. uploads, wp_core).
	 * @return void
	 */
	public function set_current_component( string $component ): void {
		$this->status['current_component'] = $component;
	}
}
