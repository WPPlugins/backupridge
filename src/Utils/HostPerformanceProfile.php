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
 * a single kill can only move it down, while the *tolerated window* is a lower
 * bound fed only by slices that ran near their full budget and handed off, and can
 * only move up. Recording an observation against the wrong one is the bug #726
 * fixed, so each has a single producer method that enforces its direction. The kill
 * window's only path back up is counter-evidence recovery (#1008, #1260): a
 * *sustained streak* of voluntary hand-offs recorded while the tolerated window
 * sits materially above it, bounded and blended the same slow way as everything
 * else here -- never a single observation, which stays the tolerated window's
 * exclusive province.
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
	 * Option key for the running count of kills whose last checkpoint breadcrumb was
	 * classified memory-suspect (#1219) -- withheld from the time-based kill-window
	 * ceiling (KillForensics::classify(), Scheduler::shrink_resume_interval_after_kill())
	 * because a kernel/LVE memory kill says nothing about a time ceiling. Recorded
	 * distinctly rather than discarded so a memory-constrained host's kills remain
	 * visible somewhere (get_summary()) even though they cannot inform the window.
	 *
	 * @var string
	 */
	private const MEMORY_SUSPECT_KILL_COUNT_OPTION_KEY = 'backupridge_host_memory_suspect_kill_count';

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
	 * Option key for which ArchiveOperationEstimator::CLOSE_FIT_BASIS_* evidence
	 * source produced the most recent effective_archive_max_size_mb narrowing
	 * (#1027): the job-log disclosure (#989) already names this mechanism at the
	 * time it happens; this persists it alongside the value so a later render
	 * (the Settings-page disclosure) can name it too without re-deriving a guess
	 * from the current (possibly since-changed) slice budget.
	 *
	 * @var string
	 */
	private const EFFECTIVE_ARCHIVE_MAX_SIZE_MB_BASIS_OPTION_KEY = 'backupridge_host_effective_archive_max_size_mb_basis';

	/**
	 * Option key for the slice budget (in seconds) the persisted effective
	 * archive_max_size_mb was actually derived against (#961).
	 *
	 * The value is slice-relative, not absolute: at 2.0 s/MB a 45 s slice supports
	 * ~10 MB while a 240 s slice supports ~53 MB
	 * (ArchiveOperationEstimator::compute_safety_cap_bytes()). Without this context a
	 * consumer that *changes* the slice -- exactly what
	 * HostCapabilityDetector::suggest_settings() does when it recommends the
	 * io_constrained baseline's 240 s -- silently min()s in a number from a different
	 * regime, recommending ~5x more parts than its own suggested slice needs.
	 *
	 * Zero (or absent) means "not slice-derived": PerformanceSuggestions records a
	 * throughput-optimal size (#739) that no slice budget produced, and re-deriving
	 * that against a slice would discard evidence the slice has no bearing on.
	 * Written on every record so the context can never outlive the value it describes.
	 *
	 * @var string
	 */
	private const EFFECTIVE_ARCHIVE_MAX_SIZE_MB_SLICE_OPTION_KEY = 'backupridge_host_effective_archive_max_size_mb_slice';

	/**
	 * Option key prefix for a metric's observation count (#1027/#1008 item 3):
	 * how many samples have ever been blended into it, so a display can
	 * distinguish a ceiling learned from one anomalous night from one backed by
	 * hundreds of clean runs. Suffixed with the metric's own value option key.
	 * Counts only ever go up -- even the kill window's down-only ratchet and the
	 * tolerated window's up-only floor both still represent one more observation.
	 *
	 * @var string
	 */
	private const SAMPLE_COUNT_OPTION_KEY_SUFFIX = '_sample_count';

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
	 * Option key for the counter-evidence recovery streak: the number of consecutive
	 * tolerated-window samples recorded materially above the current kill window,
	 * uninterrupted by a kill observation (#1008).
	 *
	 * @var string
	 */
	private const KILL_WINDOW_RECOVERY_STREAK_OPTION_KEY = 'backupridge_host_kill_window_recovery_streak';

	/**
	 * How far above the stored kill window the *tolerated* window (the up-only,
	 * cross-job floor, not a single sample) must sit before it counts as
	 * counter-evidence rather than noise (#1008, #1260). A tolerated window that
	 * merely ties the pinned kill window says nothing new; one that clears it by a
	 * wide margin is the signal a genuinely stricter-than-learned host is not what
	 * is happening.
	 *
	 * Gated against the persisted tolerated window rather than the individual
	 * incoming sample (#1260): a slice budget derived from the pinned kill window
	 * structurally cannot itself run 1.5x that window, so gating per-sample made
	 * the margin nearly impossible to clear except by an accidental overrun, and
	 * recovery starved after the rare overrun that made the initial step possible.
	 * The tolerated window is not bound by the current budget the same way -- it is
	 * a running high-water mark that can pre-date a since-tightened kill window (a
	 * generous early slice, a subsequent kill, then years of budgeted slices too
	 * short to ever re-witness what the floor already proved) -- so checking it
	 * directly uses evidence recovery already has instead of demanding recovery
	 * re-earn it one impossible sample at a time.
	 *
	 * @var float
	 */
	private const RECOVERY_MARGIN_MULTIPLIER = 1.5;

	/**
	 * Ceiling on how far a single recovery step may raise the kill window relative
	 * to its current value, expressed as a multiplier (#1260). Recovery gating
	 * (RECOVERY_MARGIN_MULTIPLIER) now runs off the tolerated window's full
	 * high-water mark rather than one sample, so without a separate per-step cap a
	 * single completed streak could blend the window most of the way to a tolerated
	 * value recorded long ago and never re-confirmed -- the same "one lucky
	 * observation must not erase caution" concern RECOVERY_STREAK_THRESHOLD exists
	 * for, applied to step *size* instead of step *frequency*. Recovery still
	 * reaches the full tolerated window eventually -- each step's wider kill window
	 * lowers the margin bar for the next one -- just gradually, one bounded step at
	 * a time, the way every other metric in this class is blended rather than
	 * assigned.
	 *
	 * @var float
	 */
	private const RECOVERY_STEP_MULTIPLIER = 1.25;

	/**
	 * Materially-above-window tolerated samples (since the last kill or recovery
	 * step) required before the kill window is allowed to recover a step (#1008).
	 * Mirrors "sustained" in the issue: one lucky slice must not erase a real
	 * ceiling, only a run of them.
	 *
	 * Was 5 when a below-margin sample still reset the streak and the count was
	 * therefore consecutive; after #1133 removed that reset, the count became
	 * "since the last kill" and the safety load sits with the margin, the 60/40
	 * blend, and the kill reset -- so 3 keeps the "sustained, material" bar while
	 * recovering a sample-starved host (differential-heavy schedules produce few
	 * qualifying hand-offs) in fewer baseline days per step (#1144).
	 *
	 * @var int
	 */
	private const RECOVERY_STREAK_THRESHOLD = 3;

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
	 * Every call here also feeds maybe_recover_kill_window() (#1008, #1260): a
	 * sustained streak of voluntary hand-offs recorded while the *tolerated* window
	 * -- not this one sample -- sits materially above the *kill* window is the one
	 * path that lets a pinned kill window recover.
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
			self::increment_sample_count( self::TOLERATED_WINDOW_OPTION_KEY );
		} else {
			self::blend( self::TOLERATED_WINDOW_OPTION_KEY, self::TOLERATED_WINDOW_UPDATED_OPTION_KEY, $seconds );
		}

		self::maybe_recover_kill_window();
	}

	/**
	 * Counter-evidence recovery for a kill window pinned below what the host
	 * currently tolerates (#1008).
	 *
	 * The ceiling producer, record_kill_window_ceiling_sample(), only ever moves the
	 * window down, by design -- a single kill is unambiguous proof of a ceiling. Left
	 * alone that is a one-way ratchet: a short anomalous episode (a self-induced
	 * overload night, a since-fixed fabricated sample) can pin the window well below
	 * what the host actually allows, with no organic way back up short of 45 days
	 * with zero kills. Every voluntary hand-off recorded afterwards -- however far
	 * above the pinned window -- previously had no path to say anything about it.
	 *
	 * Gated against the *tolerated* window, not the sample that just came in
	 * (#1260). The first shipped version (#1008/#1133/#1144) required the
	 * triggering sample itself to clear RECOVERY_MARGIN_MULTIPLIER, but a slice's
	 * elapsed time is bounded above by the budget that produced it, and that budget
	 * is itself derived from the pinned kill window -- so a budgeted hand-off can
	 * essentially never clear 1.5x its own ceiling. Only an accidental overrun
	 * could ever qualify, which is what let recovery reach one step above the floor
	 * (the overrun that made the first step possible) and then starve permanently:
	 * each step raised the margin further beyond what any budgeted slice could
	 * produce. The tolerated window is not subject to that bound -- it is a
	 * standing high-water mark (record_tolerated_window_sample()'s ratchet) that
	 * can already hold evidence from before the kill window was last tightened, or
	 * from an early job stage that ran a generous slice before settling into the
	 * budgeted cadence. Checking it directly turns every ordinary voluntary
	 * hand-off into a chance to confirm counter-evidence that already exists,
	 * rather than requiring each one to independently re-manufacture it.
	 *
	 * Mirrors the down producer's caution rather than its mechanism: a single lucky
	 * moment must not erase a real ceiling, so only a *sustained* streak of
	 * hand-offs recorded while the tolerated window sits materially above the
	 * current one (RECOVERY_MARGIN_MULTIPLIER) counts, and a kill observation that
	 * genuinely tightens the stored ceiling resets the streak -- unambiguous proof
	 * the host kills below where recovery had climbed to. A kill observation that
	 * carries no new upper bound leaves the streak untouched instead (#1260): it is
	 * silent on whether the current window still holds, not evidence against it, so
	 * it must not erase counter-evidence recovery has already gathered. Once the
	 * streak reaches RECOVERY_STREAK_THRESHOLD the window is blended (not replaced) toward
	 * min(tolerated window, current window x RECOVERY_STEP_MULTIPLIER) via the same
	 * 60/40 weighting as every other metric here, and the streak resets so the next
	 * recovery step needs its own run. The step cap keeps a single streak from
	 * jumping most of the way to a tolerated value recorded long ago and not
	 * re-confirmed since; each step still narrows the gap, which is what keeps
	 * lowering the margin bar for the next streak until the window converges on
	 * what the host has actually been observed to tolerate.
	 *
	 * @since 1.37.1
	 *
	 * @return void
	 */
	private static function maybe_recover_kill_window(): void {
		$existing = self::read( self::KILL_WINDOW_OPTION_KEY );
		if ( null === $existing ) {
			return;
		}

		$tolerated = self::read( self::TOLERATED_WINDOW_OPTION_KEY );
		if ( null === $tolerated || $tolerated < $existing * self::RECOVERY_MARGIN_MULTIPLIER ) {
			return;
		}

		$streak = (int) \get_option( self::KILL_WINDOW_RECOVERY_STREAK_OPTION_KEY, 0 ) + 1;

		if ( $streak < self::RECOVERY_STREAK_THRESHOLD ) {
			\update_option( self::KILL_WINDOW_RECOVERY_STREAK_OPTION_KEY, $streak, false );
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'HostPerformanceProfile recovery streak advance=%d/%d kill_window=%.1f tolerated_window=%.1f',
						$streak,
						self::RECOVERY_STREAK_THRESHOLD,
						$existing,
						$tolerated
					)
				);
			}
			return;
		}

		\update_option( self::KILL_WINDOW_RECOVERY_STREAK_OPTION_KEY, 0, false );
		$target = min( $tolerated, $existing * self::RECOVERY_STEP_MULTIPLIER, self::MAX_KILL_WINDOW_CEILING_SECONDS );
		self::blend( self::KILL_WINDOW_OPTION_KEY, self::KILL_WINDOW_UPDATED_OPTION_KEY, $target );

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'HostPerformanceProfile recovery step kill_window %.1f -> %.1f (target=%.1f, tolerated=%.1f)',
					$existing,
					(float) self::read( self::KILL_WINDOW_OPTION_KEY ),
					$target,
					$tolerated
				)
			);
		}
	}

	/**
	 * Tick the counter-evidence recovery streak for a voluntary hand-off that did not
	 * also qualify as a tolerated-window sample (#1287).
	 *
	 * The record_tolerated_window_sample() method already ticks recovery for a
	 * deadline-bound slice, as a side effect of recording that slice's elapsed time as a *value*
	 * observation. But recovery's gate (maybe_recover_kill_window()) has run off the
	 * standing tolerated window, not the incoming sample, since #1260 -- the sample is
	 * merely evidence that a slice completed without a kill. Restricting that tick to
	 * only deadline-bound slices tied its cadence to
	 * ResumptionManager::adjust_interval()'s elapsed >= 0.7x resume_interval gate,
	 * which self-inflates by up to 1.05x its own triggering elapsed on every firing:
	 * each sample raises the bar the next slice's elapsed must clear, so on a host
	 * whose slices settle into a steady cadence rather than growing every single time,
	 * qualifying hand-offs became rare within one or two firings per run -- starving
	 * the streak even while the host kept handing off cleanly for hundreds of slices
	 * (#1287 field data: kill window pinned at 122s across four full runs, resume
	 * intervals reaching 248s). Any voluntary hand-off is equally valid counter-evidence
	 * -- the host did not kill us -- so this method lets ResumptionManager tick the
	 * streak for the hand-offs that don't happen to also produce a value observation,
	 * making recovery's pace depend on hand-off frequency alone rather than on the
	 * interval mechanics.
	 *
	 * @since 1.42.2
	 *
	 * @return void
	 */
	public static function record_kill_window_recovery_tick(): void {
		self::maybe_recover_kill_window();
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
	 * record_tolerated_window_sample() -> maybe_recover_kill_window() (#726, #1008).
	 *
	 * Blended rather than assigned, so one unlucky slice cannot slam the window down
	 * in a single step; repeated kills converge on the observed bound. Observations
	 * outside MIN/MAX_KILL_WINDOW_CEILING_SECONDS are clamped and dropped respectively.
	 *
	 * A kill observation that carries no new upper bound (at or above what is already
	 * stored) also leaves an in-progress counter-evidence recovery streak untouched
	 * (#1260). It says nothing about whether the *current* window is still accurate --
	 * it is silent on that question, not evidence against it -- so treating it as
	 * proof the host kills there is unjustified. This matters in practice:
	 * Scheduler::shrink_resume_interval_after_kill() reports the killed slice's
	 * *budget*, which self-inflates well past the stored window over a healthy run's
	 * successive hand-offs (ResumptionManager::adjust_interval()), so a real kill late
	 * in an otherwise clean run routinely reports a ceiling far above the window it
	 * can do nothing to inform. Zeroing the streak for that would silently discard
	 * counter-evidence the same run had already gathered, for zero informational
	 * gain -- the field failure mode #1260 was reopened over: the window stayed flat
	 * across five full runs, most of them with no kill that ever registered on the
	 * visible kill count either. A kill that genuinely tightens the ceiling still
	 * resets the streak unconditionally, immediately below.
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
		$seconds = max( self::MIN_KILL_WINDOW_CEILING_SECONDS, $seconds );

		$existing = self::read( self::KILL_WINDOW_OPTION_KEY );
		if ( null !== $existing && $seconds >= $existing ) {
			// Carries no new upper bound. Deliberately does not refresh the freshness
			// stamp, does not count as a sample, and -- #1260 -- does not reset an
			// in-progress recovery streak: it is silent on whether the window is still
			// accurate, not evidence against it.
			return;
		}

		// A genuine tightening of the ceiling is unambiguous proof the host kills
		// below where recovery had climbed to, so it breaks any counter-evidence
		// recovery streak in progress (#1008).
		$reset_streak = (int) \get_option( self::KILL_WINDOW_RECOVERY_STREAK_OPTION_KEY, 0 );
		\update_option( self::KILL_WINDOW_RECOVERY_STREAK_OPTION_KEY, 0, false );

		if ( $reset_streak > 0 && \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'HostPerformanceProfile recovery streak reset (was %d) -- lowering kill observation seconds=%.1f existing=%.1f',
					$reset_streak,
					$seconds,
					$existing ?? -1.0
				)
			);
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
	 * Record a kill whose last checkpoint breadcrumb was classified memory-suspect
	 * (#1219) -- a running count, not blended, since this is presence/absence evidence
	 * of a kernel/LVE memory kill rather than a measurement with a "true value" to
	 * average toward.
	 *
	 * @since 1.43.0
	 * @return void
	 */
	public static function record_memory_suspect_kill(): void {
		$count = (int) \get_option( self::MEMORY_SUSPECT_KILL_COUNT_OPTION_KEY, 0 );
		\update_option( self::MEMORY_SUSPECT_KILL_COUNT_OPTION_KEY, $count + 1, false );
	}

	/**
	 * Get the running count of kills classified memory-suspect (#1219).
	 *
	 * @since 1.43.0
	 * @return int
	 */
	public static function get_memory_suspect_kill_count(): int {
		return (int) \get_option( self::MEMORY_SUSPECT_KILL_COUNT_OPTION_KEY, 0 );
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
	 * @param int    $mb    Effective archive_max_size_mb in MB.
	 * @param string $basis Optional. Which ArchiveOperationEstimator::CLOSE_FIT_BASIS_*
	 *                      evidence source produced this narrowing (#1027), so a later
	 *                      display can name the mechanism without re-deriving it.
	 *                      Empty string leaves the previously recorded basis (if any)
	 *                      untouched -- callers that never learned a basis do not
	 *                      overwrite one an earlier call already established.
	 * @param float  $slice_seconds Optional. The slice budget this value was derived
	 *                      against (#961). Zero means the value is not slice-derived
	 *                      (a throughput optimum, #739). Unlike $basis this is written
	 *                      on every call, including as zero: the context describes
	 *                      *this* value, so a stale one left behind would make a
	 *                      throughput-derived number look slice-relative.
	 * @return void
	 */
	public static function record_effective_archive_max_size_mb( int $mb, string $basis = '', float $slice_seconds = 0.0 ): void {
		if ( $mb <= 0 ) {
			return;
		}
		\update_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_OPTION_KEY, $mb, false );
		\update_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY, \time(), false );
		\update_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_SLICE_OPTION_KEY, max( 0.0, $slice_seconds ), false );
		if ( '' !== $basis ) {
			\update_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_BASIS_OPTION_KEY, $basis, false );
		}
		self::increment_sample_count( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_OPTION_KEY );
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
	 * Get how many kill observations have ever been blended into the learned
	 * kill window (#1027/#1008 item 3).
	 *
	 * @since 1.37.2
	 * @return int Observation count (0 if never recorded).
	 */
	public static function get_kill_window_sample_count(): int {
		return self::sample_count( self::KILL_WINDOW_OPTION_KEY );
	}

	/**
	 * Get how many tolerated-slice observations have ever been recorded for the
	 * learned tolerated window (#1027/#1008 item 3).
	 *
	 * @since 1.37.2
	 * @return int Observation count (0 if never recorded).
	 */
	public static function get_tolerated_window_sample_count(): int {
		return self::sample_count( self::TOLERATED_WINDOW_OPTION_KEY );
	}

	/**
	 * Get how many close-throughput observations have ever been blended into
	 * the learned seconds-per-MB rate (#1027/#1008 item 3).
	 *
	 * @since 1.37.2
	 * @return int Observation count (0 if never recorded).
	 */
	public static function get_close_seconds_per_mb_sample_count(): int {
		return self::sample_count( self::CLOSE_SECONDS_PER_MB_OPTION_KEY );
	}

	/**
	 * Get how many voluntary-hand-off/kill observations have ever been recorded
	 * for the learned slice survival rate (#1027, host-profile panel).
	 *
	 * @since 1.37.2
	 * @return int Observation count (0 if never recorded).
	 */
	public static function get_slice_survival_rate_sample_count(): int {
		return self::sample_count( self::SURVIVAL_RATE_OPTION_KEY );
	}

	/**
	 * Get how many files-per-minute observations have ever been blended into
	 * the learned archiving rate (#1027, host-profile panel).
	 *
	 * @since 1.37.2
	 * @return int Observation count (0 if never recorded).
	 */
	public static function get_files_per_minute_sample_count(): int {
		return self::sample_count( self::FILES_PER_MINUTE_OPTION_KEY );
	}

	/**
	 * Get how many times a job's own effective_limits has narrowed
	 * archive_max_size_mb below the saved setting (#1027, host-profile panel).
	 *
	 * @since 1.37.2
	 * @return int Observation count (0 if never recorded).
	 */
	public static function get_effective_archive_max_size_mb_sample_count(): int {
		return self::sample_count( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_OPTION_KEY );
	}

	/**
	 * Get which ArchiveOperationEstimator::CLOSE_FIT_BASIS_* evidence source
	 * produced the freshest effective_archive_max_size_mb narrowing (#1027).
	 *
	 * @since 1.37.2
	 * @return string|null Basis constant, or null when absent/stale/never recorded.
	 */
	public static function get_fresh_effective_archive_max_size_mb_basis(): ?string {
		if ( ! self::is_fresh( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY ) ) {
			return null;
		}
		$value = \get_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_BASIS_OPTION_KEY, null );
		return \is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Get the slice budget the freshest effective_archive_max_size_mb was derived
	 * against, or null when that value is not slice-derived at all (#961).
	 *
	 * A caller about to *replay* the recorded cap into a recommendation that changes
	 * the slice must consult this first: a non-null value means the number only holds
	 * for that slice length and has to be re-derived for whichever slice the
	 * recommendation proposes, rather than min()-ed in as an absolute ceiling.
	 *
	 * @since 1.39.1
	 * @return float|null Slice budget in seconds, or null when absent/stale/not slice-derived.
	 */
	public static function get_fresh_effective_archive_max_size_mb_slice_seconds(): ?float {
		if ( ! self::is_fresh( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY ) ) {
			return null;
		}
		$value = \get_option( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_SLICE_OPTION_KEY, null );
		return \is_numeric( $value ) && (float) $value > 0.0 ? (float) $value : null;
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
			'kill_window_sample_count'               => self::get_kill_window_sample_count(),
			'tolerated_window_seconds'               => self::get_tolerated_window_seconds(),
			'tolerated_window_fresh'                 => self::is_fresh( self::TOLERATED_WINDOW_UPDATED_OPTION_KEY ),
			'tolerated_window_updated'               => self::updated_at_iso( self::TOLERATED_WINDOW_UPDATED_OPTION_KEY ),
			'tolerated_window_sample_count'          => self::get_tolerated_window_sample_count(),
			'slice_survival_rate'                    => self::get_slice_survival_rate(),
			'slice_survival_rate_updated'            => self::updated_at_iso( self::SURVIVAL_RATE_UPDATED_OPTION_KEY ),
			'slice_survival_rate_sample_count'        => self::get_slice_survival_rate_sample_count(),
			'memory_suspect_kill_count'               => self::get_memory_suspect_kill_count(),
			'files_per_minute'                       => self::get_files_per_minute(),
			'files_per_minute_updated'               => self::updated_at_iso( self::FILES_PER_MINUTE_UPDATED_OPTION_KEY ),
			'files_per_minute_sample_count'          => self::get_files_per_minute_sample_count(),
			'close_seconds_per_mb'                   => self::get_close_seconds_per_mb(),
			'close_seconds_per_mb_updated'           => self::updated_at_iso( self::CLOSE_SECONDS_PER_MB_UPDATED_OPTION_KEY ),
			'close_seconds_per_mb_sample_count'      => self::get_close_seconds_per_mb_sample_count(),
			'loopback_status'                        => self::get_loopback_status(),
			'loopback_known_good'                    => self::is_loopback_known_good(),
			'loopback_status_updated'                => self::updated_at_iso( self::LOOPBACK_STATUS_UPDATED_OPTION_KEY ),
			'effective_archive_max_size_mb'          => self::get_fresh_effective_archive_max_size_mb(),
			'effective_archive_max_size_mb_updated'  => self::updated_at_iso( self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY ),
			'effective_archive_max_size_mb_sample_count' => self::get_effective_archive_max_size_mb_sample_count(),
			'effective_archive_max_size_mb_basis'    => self::get_fresh_effective_archive_max_size_mb_basis(),
			'effective_archive_max_size_mb_slice_seconds' => self::get_fresh_effective_archive_max_size_mb_slice_seconds(),
		];
	}

	/**
	 * Clear every learned host-profile option so the next runs re-learn from
	 * scratch (#1027): the recovery affordance for an operator who knows the
	 * profile was polluted by an anomalous episode (e.g. #1008's field case)
	 * and does not want to wait out the 45-day staleness horizon.
	 *
	 * Deliberately clears everything rather than offering per-metric resets:
	 * the metrics are cross-derived (close_fit_tolerance_seconds() reads both
	 * window bounds together, suggest_settings() reads several at once), so a
	 * partial reset would leave the profile in a combination no probe would
	 * ever produce on its own.
	 *
	 * @since 1.37.2
	 * @return void
	 */
	public static function reset_profile(): void {
		$option_keys = [
			self::KILL_WINDOW_OPTION_KEY,
			self::KILL_WINDOW_UPDATED_OPTION_KEY,
			self::TOLERATED_WINDOW_OPTION_KEY,
			self::TOLERATED_WINDOW_UPDATED_OPTION_KEY,
			self::LAST_KILL_KEY_OPTION_KEY,
			self::MEMORY_SUSPECT_KILL_COUNT_OPTION_KEY,
			self::SURVIVAL_RATE_OPTION_KEY,
			self::SURVIVAL_RATE_UPDATED_OPTION_KEY,
			self::FILES_PER_MINUTE_OPTION_KEY,
			self::FILES_PER_MINUTE_UPDATED_OPTION_KEY,
			self::CLOSE_SECONDS_PER_MB_OPTION_KEY,
			self::CLOSE_SECONDS_PER_MB_UPDATED_OPTION_KEY,
			self::LOOPBACK_STATUS_OPTION_KEY,
			self::LOOPBACK_STATUS_UPDATED_OPTION_KEY,
			self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_OPTION_KEY,
			self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_UPDATED_OPTION_KEY,
			self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_BASIS_OPTION_KEY,
			self::EFFECTIVE_ARCHIVE_MAX_SIZE_MB_SLICE_OPTION_KEY,
			self::KILL_WINDOW_RECOVERY_STREAK_OPTION_KEY,
		];
		foreach ( $option_keys as $key ) {
			\delete_option( $key );
			\delete_option( $key . self::SAMPLE_COUNT_OPTION_KEY_SUFFIX );
		}
	}

	/**
	 * Blend a new sample into a learned metric via a 60/40 weighted average,
	 * stamp the last-updated timestamp, and increment its observation count
	 * (#1027/#1008 item 3).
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
		self::increment_sample_count( $value_key );
	}

	/**
	 * Increment the observation count tracked alongside a metric's value option
	 * key (#1027/#1008 item 3).
	 *
	 * @param string $value_key Option key holding the metric's blended value.
	 * @return void
	 */
	private static function increment_sample_count( string $value_key ): void {
		$count_key = $value_key . self::SAMPLE_COUNT_OPTION_KEY_SUFFIX;
		\update_option( $count_key, (int) \get_option( $count_key, 0 ) + 1, false );
	}

	/**
	 * Read a metric's observation count.
	 *
	 * @param string $value_key Option key holding the metric's blended value.
	 * @return int Number of samples ever blended into this metric.
	 */
	private static function sample_count( string $value_key ): int {
		return (int) \get_option( $value_key . self::SAMPLE_COUNT_OPTION_KEY_SUFFIX, 0 );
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
