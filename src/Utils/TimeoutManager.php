<?php
/**
 * Timeout manager for backup execution
 *
 * Manages execution time limits and deadline detection.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used intentionally for long-running backup operations.

use BackupRidge\Contracts\ClockInterface;

/**
 * Timeout manager class
 */
class TimeoutManager {
	/**
	 * Clock instance
	 *
	 * @var ClockInterface
	 */
	private $clock;

	/**
	 * Execution start time
	 *
	 * @var float
	 */
	private $execution_start = 0.0;

	/**
	 * Resume interval in seconds
	 *
	 * @var int
	 */
	private $resume_interval = 120;

	/**
	 * Max run time per request (slice) in seconds. 0 = use resume_interval only (no slice).
	 *
	 * @var int
	 */
	private $slice_seconds = 0;

	/**
	 * Effective PHP max_execution_time when restricted (e.g. shared hosting).
	 * 0 means use resume_interval for deadline.
	 *
	 * @var int
	 */
	private $effective_php_limit = 0;

	/**
	 * The host's own max_execution_time, captured before any plugin code overwrote it
	 * in this request (#611).
	 *
	 * Every set_time_limit() call rewrites the ini value, so a plain ini_get() taken
	 * later in a backup request reports the plugin's own setting -- which the job log
	 * then presented as host configuration, hiding the real constraint.
	 *
	 * @var string|null
	 */
	private static $host_max_execution_time = null;

	/**
	 * Execution limit the plugin last applied in init(), or null when the host refused
	 * every attempt (set_time_limit() disabled) (#611).
	 *
	 * @var int|null
	 */
	private static $applied_time_limit = null;

	/**
	 * Constructor
	 *
	 * @param ClockInterface $clock Clock instance.
	 */
	public function __construct( ClockInterface $clock ) {
		$this->clock = $clock;
	}

	/**
	 * Capture the host's max_execution_time before the plugin changes it (#611).
	 *
	 * Idempotent: the first call in a request wins, so a later call from a code path
	 * that already ran set_time_limit() (e.g. the AJAX handler's set_time_limit( 0 )
	 * before the engine runs in-process) cannot overwrite the pristine value. Called
	 * from Plugin::init() on every request, and defensively from init() below.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function snapshot_host_execution_limits(): void {
		if ( null === self::$host_max_execution_time ) {
			self::$host_max_execution_time = (string) \ini_get( 'max_execution_time' );
		}
	}

	/**
	 * Get the host's own max_execution_time as a string, e.g. "0" or "30" (#611).
	 *
	 * @since 1.0.0
	 * @return string Host-reported value; falls back to the current ini value when no
	 *                snapshot was taken this request.
	 */
	public static function get_host_max_execution_time(): string {
		self::snapshot_host_execution_limits();
		return (string) self::$host_max_execution_time;
	}

	/**
	 * Get the execution limit the plugin applied in init() (#611).
	 *
	 * @since 1.0.0
	 * @return int|null Applied seconds, or null when init() has not run or the host
	 *                  refused set_time_limit() entirely.
	 */
	public static function get_applied_time_limit(): ?int {
		return self::$applied_time_limit;
	}

	/**
	 * Initialize at the start of a Job execution
	 *
	 *
	 * @param int      $resume_interval Resume interval in seconds.
	 * @param int|null $effective_php_limit_override Optional override for testing (e.g. 60 for shared host).
	 * @param int      $slice_seconds Max run time per request (self-call hand-off). 0 = disabled.
	 * @return void
	 */
	public function init( int $resume_interval, ?int $effective_php_limit_override = null, int $slice_seconds = 0 ): void {
		$this->resume_interval     = $resume_interval;
		$this->slice_seconds       = $slice_seconds;
		$this->execution_start     = $this->clock->microtime();
		$this->effective_php_limit = 0;

		// Capture what the host itself reports before the calls below overwrite it (#611).
		self::snapshot_host_execution_limits();

		// Attempt to extend time limit, remembering what actually took effect so the
		// job log can attribute the value to the plugin instead of to the host (#611).
		self::$applied_time_limit = null;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional error suppression for timeout management.
		if ( @set_time_limit( 900 ) ) {
			self::$applied_time_limit = 900;
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional: set_time_limit is often restricted on shared hosts; failure is expected and handled by conservative deadline logic below.
		} elseif ( @set_time_limit( 300 ) ) {
			self::$applied_time_limit = 300;
		}
		// On shared hosts set_time_limit is often disabled. Use a conservative deadline
		// so we stop and resume before PHP kills the process with no chance to log.
		if ( null !== $effective_php_limit_override && $effective_php_limit_override > 0 ) {
			$this->effective_php_limit = $effective_php_limit_override;
		} else {
			$max_exec = (int) \ini_get( 'max_execution_time' );
			if ( $max_exec > 0 && $max_exec < 120 ) {
				$this->effective_php_limit = $max_exec;
			}
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- ignore_user_abort may be disabled on restricted hosts; failure is non-fatal, resumption handles mid-request disconnects.
		@ignore_user_abort( true );
	}

	/**
	 * Get the duration (seconds) a fresh slice is granted before the deadline gate
	 * (is_approaching_timeout()/get_remaining()) will stop it.
	 *
	 * Deadline = execution_start + (resume_interval - 30s buffer), further capped by
	 * slice_seconds and effective_php_limit when set — see get_deadline(). Callers
	 * that size or gate work against "how big is a slice's budget" (e.g.
	 * ArchiveOperationEstimator sizing a part-size cap, #661) must use this, the same
	 * window the deadline itself enforces, rather than the raw resume_interval:
	 * resume_interval grows unboundedly across slices (adjust_interval()) while
	 * resumption_slice_seconds/effective_php_limit stay fixed, so budgeting against
	 * resume_interval alone can size work well past what the deadline gate ever grants.
	 *
	 * @since 1.0.0
	 * @return float Slice budget in seconds.
	 */
	public function get_slice_budget_seconds(): float {
		$safety_seconds = $this->resume_interval - 30;
		if ( $this->slice_seconds > 0 ) {
			$safety_seconds = (int) min( $safety_seconds, $this->slice_seconds );
		}
		if ( $this->effective_php_limit > 0 ) {
			$php_safety     = $this->effective_php_limit - 15;
			$safety_seconds = (int) min( $safety_seconds, max( 15, $php_safety ) );
		}
		return (float) $safety_seconds;
	}

	/**
	 * Describe how far below the configured resumption_slice_seconds this slice's
	 * budget was narrowed, in #640's effective_limits shape (#652).
	 *
	 * Of the tuning knobs, resumption_slice_seconds is the one whose live narrowing
	 * happens here rather than in FileBackup::backup(): get_slice_budget_seconds() takes the
	 * minimum of the adaptive resume interval's safety window, the configured slice,
	 * and the host's effective PHP limit. When one of the other two terms wins, the
	 * slices a job actually ran bear no resemblance to the saved setting, and until
	 * now nothing recorded why.
	 *
	 * Returns null when the knob is disabled (0) or ran at its configured value —
	 * effective_limits lists only knobs that actually differ from their configured
	 * values.
	 *
	 * @since 1.0.0
	 * @return array{configured: int, effective: int, bound_by: string}|null Narrowing
	 *                 record, bound_by 'host_php_limit' or 'resume_interval', or null.
	 */
	public function describe_slice_narrowing(): ?array {
		if ( $this->slice_seconds <= 0 ) {
			return null;
		}
		$budget = (int) $this->get_slice_budget_seconds();
		if ( $budget >= $this->slice_seconds ) {
			return null;
		}

		// Attribute the bound to whichever competing term produced the minimum; on a
		// tie the host limit wins the label, since it is the constraint the operator
		// cannot lift from the plugin's settings screen.
		$interval_term = $this->resume_interval - 30;
		$php_term      = $this->effective_php_limit > 0 ? max( 15, $this->effective_php_limit - 15 ) : PHP_INT_MAX;

		return [
			'configured' => $this->slice_seconds,
			'effective'  => $budget,
			'bound_by'   => $php_term <= $interval_term ? 'host_php_limit' : 'resume_interval',
		];
	}

	/**
	 * Get the safety deadline timestamp
	 *
	 * Deadline = execution_start + get_slice_budget_seconds().
	 *
	 * @return float Deadline timestamp.
	 */
	public function get_deadline(): float {
		return $this->execution_start + $this->get_slice_budget_seconds();
	}

	/**
	 * Reset PHP execution timer (ping) to avoid being killed on slow hosts.
	 *
	 * Call periodically during long-running work (e.g. each batch). Only has
	 * effect when the host allows set_time_limit(); when disabled, this is a no-op.
	 * voluntary deadline for consistent behavior on all hosts.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function touch(): void {
		if ( ! \function_exists( 'set_time_limit' ) ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional error suppression for timeout management.
		@set_time_limit( 300 );
	}

	/**
	 * Check if approaching timeout
	 *
	 * @return bool True if approaching timeout.
	 */
	public function is_approaching_timeout(): bool {
		return $this->clock->microtime() >= $this->get_deadline();
	}

	/**
	 * Get elapsed time since execution start
	 *
	 * @return float Elapsed time in seconds.
	 */
	public function get_elapsed(): float {
		return $this->clock->microtime() - $this->execution_start;
	}

	/**
	 * Get remaining time until the safety deadline.
	 *
	 * Used to decide, before starting an uninterruptible operation (e.g. an archive
	 * part close or database embed), whether it can complete before the deadline (#478).
	 * Can be negative once the deadline has passed.
	 *
	 * @since 1.0.0
	 * @return float Remaining seconds (negative if the deadline has already passed).
	 */
	public function get_remaining(): float {
		return $this->get_deadline() - $this->clock->microtime();
	}

	/**
	 * Get execution start time
	 *
	 * @return float Execution start timestamp.
	 */
	public function get_execution_start(): float {
		return $this->execution_start;
	}
}
