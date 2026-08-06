<?php
/**
 * Persistent host performance profile
 *
 * Learns real host behavior from actual backup runs -- observed kill window, slice
 * survival rate, and file archiving throughput -- persisted across jobs so the
 * plugin stops re-learning the same lessons on every backup (#520).
 *
 * Same architectural pattern as ArchiveOperationEstimator: WordPress options,
 * EMA-blended (60% existing / 40% new sample), autoload disabled. Unlike that
 * estimator, an unrecorded metric here returns null rather than falling back to a
 * hardcoded numeric default -- callers (HostCapabilityDetector, TaskManager) already
 * have their own probe-based/configured fallback and only want to override it once a
 * real measurement exists.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Cross-job host performance profile.
 *
 * @since 1.0.0
 */
class HostPerformanceProfile {

	/**
	 * Option key for the learned kill window (seconds a slice can safely run before
	 * the host is observed to terminate PHP without a voluntary hand-off).
	 *
	 * @var string
	 */
	private const KILL_WINDOW_OPTION_KEY = 'backupridge_host_kill_window_seconds';

	/**
	 * Option key for the kill window's last-updated timestamp.
	 *
	 * @var string
	 */
	private const KILL_WINDOW_UPDATED_OPTION_KEY = 'backupridge_host_kill_window_updated';

	/**
	 * Option key for the learned slice survival rate (EMA of 1.0 = voluntary
	 * hand-off, 0.0 = watchdog-detected kill).
	 *
	 * @var string
	 */
	private const SURVIVAL_RATE_OPTION_KEY = 'backupridge_host_slice_survival_rate';

	/**
	 * Option key for the survival rate's last-updated timestamp.
	 *
	 * @var string
	 */
	private const SURVIVAL_RATE_UPDATED_OPTION_KEY = 'backupridge_host_slice_survival_rate_updated';

	/**
	 * Option key for the learned files-per-minute archiving rate.
	 *
	 * @var string
	 */
	private const FILES_PER_MINUTE_OPTION_KEY = 'backupridge_host_files_per_minute';

	/**
	 * Option key for the files-per-minute rate's last-updated timestamp.
	 *
	 * @var string
	 */
	private const FILES_PER_MINUTE_UPDATED_OPTION_KEY = 'backupridge_host_files_per_minute_updated';

	/**
	 * Option key for the learned archive-part close throughput (seconds per MB).
	 *
	 * A descriptive copy of ArchiveOperationEstimator's own persisted rate, kept here
	 * so this class's summary (support bundle, job log environment line, dashboard)
	 * can surface it without every consumer having to know about the estimator (#665).
	 * ArchiveOperationEstimator::get_close_seconds_per_mb() remains the sole authority
	 * the part-size cap math itself reads from.
	 *
	 * @var string
	 */
	private const CLOSE_SECONDS_PER_MB_OPTION_KEY = 'backupridge_host_close_seconds_per_mb';

	/**
	 * Option key for the close-throughput rate's last-updated timestamp.
	 *
	 * @var string
	 */
	private const CLOSE_SECONDS_PER_MB_UPDATED_OPTION_KEY = 'backupridge_host_close_seconds_per_mb_updated';

	/**
	 * Option key for the last observed loopback (self-request) probe outcome, as
	 * returned by HostCapabilityDetector::detect() (#659). Unlike the metrics above
	 * this is a status string, not a blended number: the latest probe simply
	 * replaces the previous one.
	 *
	 * @var string
	 */
	private const LOOPBACK_STATUS_OPTION_KEY = 'backupridge_host_loopback_status';

	/**
	 * Option key for the loopback status's last-updated timestamp.
	 *
	 * @var string
	 */
	private const LOOPBACK_STATUS_UPDATED_OPTION_KEY = 'backupridge_host_loopback_status_updated';

	/**
	 * Loopback statuses (see HostCapabilityDetector::test_loopback()) that count as
	 * "known-good" for callers deciding whether to rely on loopback dispatch.
	 *
	 * @var string[]
	 */
	private const LOOPBACK_GOOD_STATUSES = [ 'ok', 'reachable' ];

	/**
	 * Option key for the archive_max_size_mb value the most recent completed job's
	 * measured close throughput actually supported, when that narrowed the part-size
	 * cap below the saved setting (#664's effective_limits, disclosed via #668).
	 * Latest-wins, like loopback status -- a job-specific fact, not something to blend
	 * across runs the way a throughput rate is.
	 *
	 * @var string
	 */
	private const EFFECTIVE_ARCHIVE_MAX_SIZE_MB_OPTION_KEY = 'backupridge_host_effective_archive_max_size_mb';

	/**
	 * Option key for the effective archive_max_size_mb's last-updated timestamp.
	 *
	 * @var string
	 */
	private const EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY = 'backupridge_host_effective_archive_max_size_mb_updated';

	/**
	 * Weight given to the existing (previously blended) value when a new sample
	 * arrives. Matches ArchiveOperationEstimator::record_duration() so a single
	 * outlier run does not destabilize the estimate.
	 *
	 * @var float
	 */
	private const EXISTING_WEIGHT = 0.6;

	/**
	 * Weight given to the newly observed sample.
	 *
	 * @var float
	 */
	private const NEW_WEIGHT = 0.4;

	/**
	 * How long a measurement is trusted before it is considered stale and callers
	 * fall back to their own probe/configured default.
	 *
	 * 45 days is a middle ground between the 30-60 day range considered: sites that
	 * back up weekly or monthly should not have a perfectly good measurement age out
	 * between runs, but a host migration (new hardware/hosting plan) is very unlikely
	 * to go 45+ days without at least one backup surfacing the change.
	 *
	 * @var int
	 */
	private const STALENESS_SECONDS = 45 * DAY_IN_SECONDS;

	/**
	 * Record an observed kill window sample.
	 *
	 * Fed from two sources (#520): a watchdog-detected kill (Scheduler::shrink_resume_interval_after_kill(),
	 * which passes the newly shrunk -- and therefore more conservative -- interval),
	 * and a voluntary, near-full-budget slice hand-off (ResumptionManager::adjust_interval(),
	 * which passes the elapsed seconds as evidence the host tolerates at least that long).
	 *
	 * @since 1.0.0
	 *
	 * @param float $seconds Observed seconds.
	 * @return void
	 */
	public static function record_kill_window_sample( float $seconds ): void {
		if ( $seconds <= 0.0 ) {
			return;
		}
		self::blend( self::KILL_WINDOW_OPTION_KEY, self::KILL_WINDOW_UPDATED_OPTION_KEY, $seconds );
	}

	/**
	 * Record whether a slice ended with a voluntary hand-off (survived) or was
	 * rescued by the watchdog after an apparent kill (not survived).
	 *
	 * @since 1.0.0
	 *
	 * @param bool $survived True for a scheduled/voluntary hand-off, false for a watchdog rescue.
	 * @return void
	 */
	public static function record_slice_outcome( bool $survived ): void {
		self::blend( self::SURVIVAL_RATE_OPTION_KEY, self::SURVIVAL_RATE_UPDATED_OPTION_KEY, $survived ? 1.0 : 0.0 );
	}

	/**
	 * Record an observed files-per-minute archiving rate for a completed run.
	 *
	 * @since 1.0.0
	 *
	 * @param float $files_per_minute Observed files processed per minute.
	 * @return void
	 */
	public static function record_files_per_minute_sample( float $files_per_minute ): void {
		if ( $files_per_minute <= 0.0 ) {
			return;
		}
		self::blend( self::FILES_PER_MINUTE_OPTION_KEY, self::FILES_PER_MINUTE_UPDATED_OPTION_KEY, $files_per_minute );
	}

	/**
	 * Record an observed archive-part close throughput sample (#665).
	 *
	 * @since 1.0.0
	 *
	 * @param float $seconds_per_mb Observed seconds per MB for one close.
	 * @return void
	 */
	public static function record_close_throughput_sample( float $seconds_per_mb ): void {
		if ( $seconds_per_mb <= 0.0 ) {
			return;
		}
		self::blend( self::CLOSE_SECONDS_PER_MB_OPTION_KEY, self::CLOSE_SECONDS_PER_MB_UPDATED_OPTION_KEY, $seconds_per_mb );
	}

	/**
	 * Record the outcome of a loopback (self-request) probe (#659).
	 *
	 * @since 1.33.0
	 *
	 * @param string $status One of HostCapabilityDetector::test_loopback()'s return values ('ok'|'reachable'|'error'|'unknown').
	 * @return void
	 */
	public static function record_loopback_status( string $status ): void {
		if ( '' === $status ) {
			return;
		}
		\update_option( self::LOOPBACK_STATUS_OPTION_KEY, $status, false );
		\update_option( self::LOOPBACK_STATUS_UPDATED_OPTION_KEY, \time(), false );
	}

	/**
	 * Record the archive_max_size_mb value a completed job's measured close
	 * throughput actually supported, when that narrowed the part-size cap below the
	 * saved setting (#668). SettingsDriftAdvisor calls this so
	 * HostCapabilityDetector::suggest_settings() -- and therefore "Apply recommended
	 * settings" -- can offer it without a live probe having to rediscover it.
	 *
	 * @since 1.0.0
	 *
	 * @param int $mb Effective archive_max_size_mb in MB.
	 * @return void
	 */
	public static function record_effective_archive_max_size_mb( int $mb ): void {
		if ( $mb <= 0 ) {
			return;
		}
		\update_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_OPTION_KEY, $mb, false );
		\update_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY, \time(), false );
	}

	/**
	 * Get the learned kill window in seconds, regardless of staleness.
	 *
	 * @since 1.0.0
	 * @return float|null Seconds, or null if never recorded.
	 */
	public static function get_kill_window_seconds(): ?float {
		return self::read( self::KILL_WINDOW_OPTION_KEY );
	}

	/**
	 * Get the learned kill window in seconds, only when the measurement is fresh.
	 *
	 * This is the precedence rule callers should use: a fresh measurement beats a
	 * probe or configured default; a stale or absent one means "defer to your own
	 * fallback" (#520).
	 *
	 * @since 1.0.0
	 * @return int|null Whole seconds, or null when absent/stale.
	 */
	public static function get_fresh_kill_window_seconds(): ?int {
		$value = self::get_kill_window_seconds();
		if ( null === $value || ! self::is_fresh( self::KILL_WINDOW_UPDATED_OPTION_KEY ) ) {
			return null;
		}
		return (int) round( $value );
	}

	/**
	 * Get the learned slice survival rate (0.0-1.0).
	 *
	 * @since 1.0.0
	 * @return float|null Survival rate, or null if never recorded.
	 */
	public static function get_slice_survival_rate(): ?float {
		return self::read( self::SURVIVAL_RATE_OPTION_KEY );
	}

	/**
	 * Get the learned files-per-minute archiving rate.
	 *
	 * @since 1.0.0
	 * @return float|null Files per minute, or null if never recorded.
	 */
	public static function get_files_per_minute(): ?float {
		return self::read( self::FILES_PER_MINUTE_OPTION_KEY );
	}

	/**
	 * Get the learned archive-part close throughput in seconds per MB.
	 *
	 * @since 1.0.0
	 * @return float|null Seconds per MB, or null if never recorded.
	 */
	public static function get_close_seconds_per_mb(): ?float {
		return self::read( self::CLOSE_SECONDS_PER_MB_OPTION_KEY );
	}

	/**
	 * Get the archive_max_size_mb value the most recent completed job's measured
	 * close throughput supported, only when that measurement is still fresh (#668).
	 * A stale value means "defer to your own default" -- same precedence rule as
	 * get_fresh_kill_window_seconds().
	 *
	 * @since 1.0.0
	 * @return int|null Effective archive_max_size_mb in MB, or null when absent/stale.
	 */
	public static function get_fresh_effective_archive_max_size_mb(): ?int {
		if ( ! self::is_fresh( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY ) ) {
			return null;
		}
		$value = \get_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_OPTION_KEY, null );
		return \is_numeric( $value ) && (int) $value > 0 ? (int) $value : null;
	}

	/**
	 * Get the last observed loopback probe status, regardless of staleness.
	 *
	 * @since 1.33.0
	 * @return string|null Status string, or null if never recorded.
	 */
	public static function get_loopback_status(): ?string {
		$value = \get_option( self::LOOPBACK_STATUS_OPTION_KEY, null );
		return \is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Whether loopback is known-good: the last probe succeeded ('ok' or 'reachable')
	 * and is still fresh. The single check callers (e.g. AdminPage's parallel-uploads
	 * nudge, #659) should use instead of reading the raw status themselves.
	 *
	 * @since 1.33.0
	 * @return bool True when a fresh, successful loopback probe is on record.
	 */
	public static function is_loopback_known_good(): bool {
		if ( ! self::is_fresh( self::LOOPBACK_STATUS_UPDATED_OPTION_KEY ) ) {
			return false;
		}
		return \in_array( self::get_loopback_status(), self::LOOPBACK_GOOD_STATUSES, true );
	}

	/**
	 * Build a summary of the whole profile for display (support bundle, future
	 * "explain yourself" UI in #521).
	 *
	 * @since 1.0.0
	 * @return array<string, mixed> Summary of all tracked metrics.
	 */
	public static function get_summary(): array {
		return [
			'kill_window_seconds'                   => self::get_kill_window_seconds(),
			'kill_window_fresh'                     => self::is_fresh( self::KILL_WINDOW_UPDATED_OPTION_KEY ),
			'kill_window_updated'                    => self::updated_at_iso( self::KILL_WINDOW_UPDATED_OPTION_KEY ),
			'slice_survival_rate'                    => self::get_slice_survival_rate(),
			'slice_survival_rate_updated'            => self::updated_at_iso( self::SURVIVAL_RATE_UPDATED_OPTION_KEY ),
			'files_per_minute'                       => self::get_files_per_minute(),
			'files_per_minute_updated'               => self::updated_at_iso( self::FILES_PER_MINUTE_UPDATED_OPTION_KEY ),
			'close_seconds_per_mb'                   => self::get_close_seconds_per_mb(),
			'close_seconds_per_mb_updated'           => self::updated_at_iso( self::CLOSE_SECONDS_PER_MB_UPDATED_OPTION_KEY ),
			'loopback_status'                        => self::get_loopback_status(),
			'loopback_known_good'                    => self::is_loopback_known_good(),
			'loopback_status_updated'                => self::updated_at_iso( self::LOOPBACK_STATUS_UPDATED_OPTION_KEY ),
			'effective_archive_max_size_mb'          => self::get_fresh_effective_archive_max_size_mb(),
			'effective_archive_max_size_mb_updated'  => self::updated_at_iso( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY ),
		];
	}

	/**
	 * Blend a new sample into a learned metric via a 60/40 weighted average and
	 * stamp the last-updated timestamp.
	 *
	 * @param string $value_key   Option key holding the blended value.
	 * @param string $updated_key Option key holding the last-updated timestamp.
	 * @param float  $sample      Newly observed sample.
	 * @return void
	 */
	private static function blend( string $value_key, string $updated_key, float $sample ): void {
		$existing = self::read( $value_key );
		$updated  = ( null !== $existing ) ? ( $existing * self::EXISTING_WEIGHT + $sample * self::NEW_WEIGHT ) : $sample;
		\update_option( $value_key, $updated, false );
		\update_option( $updated_key, \time(), false );
	}

	/**
	 * Read a blended metric value.
	 *
	 * @param string $value_key Option key to read.
	 * @return float|null Value, or null if never recorded.
	 */
	private static function read( string $value_key ): ?float {
		$value = \get_option( $value_key, null );
		return \is_numeric( $value ) ? (float) $value : null;
	}

	/**
	 * Whether a metric's last-updated timestamp is within the staleness window.
	 *
	 * @param string $updated_key Option key holding the last-updated timestamp.
	 * @return bool True if recorded and fresh.
	 */
	private static function is_fresh( string $updated_key ): bool {
		$updated = \get_option( $updated_key, 0 );
		if ( ! \is_numeric( $updated ) || (int) $updated <= 0 ) {
			return false;
		}
		return ( \time() - (int) $updated ) <= self::STALENESS_SECONDS;
	}

	/**
	 * Format a metric's last-updated timestamp for display.
	 *
	 * @param string $updated_key Option key holding the last-updated timestamp.
	 * @return string|null ISO-ish UTC string, or null if never recorded.
	 */
	private static function updated_at_iso( string $updated_key ): ?string {
		$updated = \get_option( $updated_key, 0 );
		if ( ! \is_numeric( $updated ) || (int) $updated <= 0 ) {
			return null;
		}
		return \gmdate( 'Y-m-d H:i:s', (int) $updated ) . ' UTC';
	}
}
