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
	 * Constructor
	 *
	 * @param ClockInterface $clock Clock instance.
	 */
	public function __construct( ClockInterface $clock ) {
		$this->clock = $clock;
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

		// Attempt to extend time limit.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional error suppression for timeout management.
		if ( ! @set_time_limit( 900 ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional: set_time_limit is often restricted on shared hosts; failure is expected and handled by conservative deadline logic below.
			@set_time_limit( 300 );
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
	 * Get the safety deadline timestamp
	 *
	 * Deadline = execution_start + (resume_interval - 30s buffer).
	 * When slice_seconds is set, cap at slice so we hand off before host timeout.
	 * When PHP max_execution_time is restricted (e.g. shared hosting), use the
	 * shorter of (resume_interval - 30) or (effective_php_limit - 15) so we
	 * stop and resume before the process is killed.
	 *
	 * @return float Deadline timestamp.
	 */
	public function get_deadline(): float {
		$safety_seconds = $this->resume_interval - 30;
		if ( $this->slice_seconds > 0 ) {
			$safety_seconds = (int) min( $safety_seconds, $this->slice_seconds );
		}
		if ( $this->effective_php_limit > 0 ) {
			$php_safety     = $this->effective_php_limit - 15;
			$safety_seconds = (int) min( $safety_seconds, max( 15, $php_safety ) );
		}
		return $this->execution_start + $safety_seconds;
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
