<?php
/**
 * Persistent host performance profile
 *
 * Learns real host behavior from actual backup runs -- observed kill window, slice
 * survival rate, and file archiving throughput -- persisted across jobs so the
 * plugin stops re-learning the same lessons on every backup (#520).
 *
 * The execution-window half is two metrics, not one, and the distinction is the
 * point (#726): the *kill window* is an upper bound fed only by observed kills and
 * can only move down, while the *tolerated window* is a lower bound fed only by
 * slices that ran near their full budget and handed off, and can only move up.
 * Recording an observation against the wrong one is the bug #726 fixed, so each has
 * a single producer method that enforces its direction.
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
	 * Option key for the learned tolerated window (the longest slice this host has
	 * been observed to run to completion and hand off from voluntarily), #726.
	 *
	 * Deliberately a separate metric from KILL_WINDOW_OPTION_KEY rather than another
	 * producer feeding it: the two are opposite bounds. A kill says "not longer than
	 * N"; a voluntary hand-off says "at least N". Blending them into one number --
	 * which is what shipped between #520 and #726 -- and then consuming that number as
	 * a ceiling let tolerance observations ratchet the slice budget down with no path
	 * back up, because a voluntary hand-off's elapsed is bounded above by the budget
	 * that produced it and so can never exceed the current slice.
	 *
	 * @var string
	 */
	private const TOLERATED_WINDOW_OPTION_KEY = 'backupridge_host_tolerated_window_seconds';

	/**
	 * Option key for the tolerated window's last-updated timestamp.
	 *
	 * @var string
	 */
	private const TOLERATED_WINDOW_UPDATED_OPTION_KEY = 'backupridge_host_tolerated_window_updated';

	/**
	 * Option key holding the identity of the most recent slice kill already counted
	 * against the survival rate, so two detectors reporting the same kill count once
	 * (#749). See record_slice_outcome()'s $kill_key parameter.
	 *
	 * @var string
	 */
	private const LAST_KILL_KEY_OPTION_KEY = 'backupridge_host_last_counted_kill_key';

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
	 * Floor applied to a ceiling observation before it is blended in (#737).
	 *
	 * Matches the floor HostCapabilityDetector::suggest_settings() already puts under
	 * the slice budget, so an archive close that happened to start seconds into a
	 * slice cannot pull the learned window down to a value no host could work with.
	 * A host that genuinely kills below this is not one the plugin can back up either
	 * way, so nothing real is lost by clamping.
	 *
	 * @var float
	 */
	private const MIN_KILL_WINDOW_CEILING_SECONDS = 30.0;

	/**
	 * Above this, a ceiling observation is discarded rather than recorded (#737).
	 *
	 * Two reasons, one principled and one defensive. A bound looser than the longest
	 * slice the plugin will ever schedule (TaskManager clamps the resume interval to
	 * 900s) constrains nothing, so recording it would only stamp the profile fresh
	 * around a value carrying no information -- and on a host with no prior sample
	 * that fresh stamp would then out-rank the probes in
	 * HostCapabilityDetector::calculate_effective_window(), *widening* the window off
	 * a kill. It also catches a slice position measured against an uninitialized
	 * timer, which reads as an epoch-sized elapsed rather than a plausible one.
	 *
	 * @var float
	 */
	private const MAX_KILL_WINDOW_CEILING_SECONDS = 900.0;

	/**
	 * Above this, a tolerance observation is discarded rather than recorded (#726).
	 *
	 * Same bound as the ceiling producer's, for the mirror-image reason. TaskManager
	 * clamps the resume interval to 900s, so a slice cannot legitimately run longer
	 * than this; a larger reading means the slice timer, not the host. And because the
	 * tolerated window is consumed as a *floor* under the effective execution window,
	 * an inflated one would widen the slice budget past anything the plugin schedules
	 * -- the one direction a floor must never be wrong in.
	 *
	 * @var float
	 */
	private const MAX_TOLERATED_WINDOW_SECONDS = 900.0;

	/**
	 * Record a slice the host was observed to *tolerate*: it ran for most of its
	 * budget and still reached a voluntary hand-off (#726).
	 *
	 * The mirror image of record_kill_window_ceiling_sample(). This is a lower bound --
	 * "this host allows at least $seconds" -- so it only ever moves the stored value
	 * *up*. An observation at or below what is already stored carries no new lower
	 * bound and is not blended in; between #520 and #726 it was, into the kill window
	 * itself, which is what pinned capable hosts to whatever slice length they happened
	 * to be running (a voluntary hand-off can never observe more than the budget it was
	 * given, so the value could only ratchet down).
	 *
	 * Unlike the ceiling producer, a sub-floor observation still refreshes the
	 * freshness stamp. The host handing off voluntarily is evidence *for* the stored
	 * floor -- it is not killing us -- so a site backing up regularly should not have a
	 * good window age out from under it. A host that has genuinely become stricter
	 * announces itself through the ceiling producers, which outrank this everywhere it
	 * is consumed.
	 *
	 * @since 1.34.0
	 *
	 * @param float $seconds Seconds the tolerated slice ran for before handing off.
	 * @return void
	 */
	public static function record_tolerated_window_sample( float $seconds ): void {
		if ( $seconds <= 0.0 || $seconds > self::MAX_TOLERATED_WINDOW_SECONDS ) {
			return;
		}
		$existing = self::read( self::TOLERATED_WINDOW_OPTION_KEY );
		if ( null !== $existing && $seconds <= $existing ) {
			\update_option( self::TOLERATED_WINDOW_UPDATED_OPTION_KEY, \time(), false );
			return;
		}
		self::blend( self::TOLERATED_WINDOW_OPTION_KEY, self::TOLERATED_WINDOW_UPDATED_OPTION_KEY, $seconds );
	}

	/**
	 * Record a kill-window sample from an unambiguous ceiling observation: the host
	 * was seen to kill the process at (or after) this many seconds into a slice (#737).
	 *
	 * The learned window is consumed as a *cap* on the slice budget
	 * (HostCapabilityDetector::calculate_effective_window() -> suggest_settings()), so
	 * a producer that has proof the host kills must be able to tighten that cap. It
	 * must equally never widen it: a kill says only "not longer than this", never
	 * "this host would have tolerated more", so this method only ever moves the stored
	 * value down. An observation at or above what is already stored is dropped rather
	 * than blended, which is what keeps it a ceiling. Recovering a window that is pinned
	 * too low is the other half of the split and belongs to
	 * record_tolerated_window_sample() (#726).
	 *
	 * Blended rather than assigned, so one unlucky slice cannot slam the window down
	 * in a single step; repeated kills converge on the observed bound. Observations
	 * outside MIN/MAX_KILL_WINDOW_CEILING_SECONDS are clamped and dropped respectively.
	 *
	 * @since 1.34.0
	 *
	 * @param float $seconds Seconds into the killed slice at which the host was last known to be running us.
	 * @return void
	 */
	public static function record_kill_window_ceiling_sample( float $seconds ): void {
		if ( $seconds <= 0.0 || $seconds > self::MAX_KILL_WINDOW_CEILING_SECONDS ) {
			return;
		}
		$seconds  = max( self::MIN_KILL_WINDOW_CEILING_SECONDS, $seconds );
		$existing = self::read( self::KILL_WINDOW_OPTION_KEY );
		if ( null !== $existing && $seconds >= $existing ) {
			// Carries no new upper bound. Deliberately does not refresh the freshness
			// stamp either: the stored value is what would be re-blessed, and this
			// observation is evidence against it, not for it.
			return;
		}
		self::blend( self::KILL_WINDOW_OPTION_KEY, self::KILL_WINDOW_UPDATED_OPTION_KEY, $seconds );
	}

	/**
	 * Record whether a slice ended with a voluntary hand-off (survived) or was killed
	 * by the host before it could hand off (not survived).
	 *
	 * Two independent detectors observe a kill: the watchdog notices a job whose slice
	 * went quiet without scheduling a successor (Scheduler::shrink_resume_interval_after_kill()),
	 * and the next slice notices an archive close that was still in flight when the
	 * process stopped (FileBackup::consume_unfinished_close_marker()). Both can fire for
	 * the *same* kill -- the watchdog is what restarts the job, and the restarted slice
	 * is what finds the dangling close marker -- so counting both would push the blended
	 * rate down twice for one event. Passing $kill_key makes the recording idempotent
	 * per kill: whichever detector arrives first counts it, the second is a no-op. This
	 * is why the survival half of the fix could not ride along with #737's kill-window
	 * half, where two observations of one kill converge harmlessly (#749).
	 *
	 * @since 1.0.0
	 *
	 * @param bool   $survived True for a scheduled/voluntary hand-off, false for a host kill.
	 * @param string $kill_key Optional. Identity of the kill being reported, stable across
	 *                         detectors ("<job id>:<unscheduled restart count>"). Empty
	 *                         (the default, and the only sensible value for $survived=true)
	 *                         records unconditionally.
	 * @return void
	 */
	public static function record_slice_outcome( bool $survived, string $kill_key = '' ): void {
		if ( ! $survived && '' !== $kill_key ) {
			if ( \get_option( self::LAST_KILL_KEY_OPTION_KEY, '' ) === $kill_key ) {
				return;
			}
			\update_option( self::LAST_KILL_KEY_OPTION_KEY, $kill_key, false );
		}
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
	 * Get the learned tolerated window in seconds, regardless of staleness (#726).
	 *
	 * @since 1.34.0
	 * @return float|null Seconds, or null if never recorded.
	 */
	public static function get_tolerated_window_seconds(): ?float {
		return self::read( self::TOLERATED_WINDOW_OPTION_KEY );
	}

	/**
	 * Get the learned tolerated window in seconds, only when the measurement is fresh.
	 *
	 * The floor counterpart to get_fresh_kill_window_seconds(), and consumed the same
	 * way: a fresh value raises what the caller would otherwise have used, a stale or
	 * absent one means "defer to your own fallback" (#726). Never overrides a fresh
	 * kill window -- an observed kill outranks an observed tolerance everywhere both
	 * are read, since only one of the two can cost the site a slice.
	 *
	 * @since 1.34.0
	 * @return int|null Whole seconds, or null when absent/stale.
	 */
	public static function get_fresh_tolerated_window_seconds(): ?int {
		$value = self::get_tolerated_window_seconds();
		if ( null === $value || ! self::is_fresh( self::TOLERATED_WINDOW_UPDATED_OPTION_KEY ) ) {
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
			'tolerated_window_seconds'               => self::get_tolerated_window_seconds(),
			'tolerated_window_fresh'                 => self::is_fresh( self::TOLERATED_WINDOW_UPDATED_OPTION_KEY ),
			'tolerated_window_updated'               => self::updated_at_iso( self::TOLERATED_WINDOW_UPDATED_OPTION_KEY ),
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
