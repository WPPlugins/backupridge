<?php
/**
 * Resumption manager for backup operations
 *
 * Manages resumable backup execution with adaptive intervals.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

use BackupRidge\Contracts\ClockInterface;

/**
 * Resumption manager class
 *
 * @package BackupRidge
 * @since 1.0.0
 */
class ResumptionManager {
	/**
	 * Maximum number of consecutive resumptions without forward progress before the
	 * job is aborted as stalled. Progress is signalled by record_activity(), which
	 * every phase calls when it does real work (database export, file archiving,
	 * chunk upload, archive part transfer). This is a universal backstop against
	 * infinite resumption loops in any phase (#258); the files phase additionally has
	 * its own, earlier checkpoint-based guard. It is intentionally independent of
	 * resume_max_attempts, which is a soft threshold that does not abort the job.
	 *
	 * @var int
	 */
	private const STALL_RESUMPTION_MAX = 12;

	/**
	 * Clock instance
	 *
	 * @var ClockInterface
	 */
	private $clock;

	/**
	 * Timeout manager instance
	 *
	 * @var TimeoutManager
	 */
	private $timeout;

	/**
	 * Lock manager instance
	 *
	 * @var LockManager
	 */
	private $lock;

	/**
	 * Job ID
	 *
	 * @var string
	 */
	private $job_id = '';

	/**
	 * Resumption count
	 *
	 * @var int
	 */
	private $resumption_count = 0;

	/**
	 * Resume interval in seconds
	 *
	 * @var int
	 */
	private $resume_interval = 120;

	/**
	 * Minimum interval in seconds
	 *
	 * @var int
	 */
	private $min_interval;

	/**
	 * Maximum interval in seconds
	 *
	 * @var int
	 */
	private $max_interval;

	/**
	 * Maximum attempts
	 *
	 * @var int
	 */
	private $max_attempts;

	/**
	 * Consecutive self-call failures counter (persisted via transient).
	 *
	 * @var int
	 */
	private $self_call_failures = 0;

	/**
	 * Last activity time
	 *
	 * @var float
	 */
	private $last_activity_time = 0.0;

	/**
	 * Cumulative count of record_activity() calls, persisted across resumptions so
	 * forward progress can be detected between stateless slices (#258).
	 *
	 * @var int
	 */
	private $activity_count = 0;

	/**
	 * Value of $activity_count at the start of the current slice (set in
	 * init_for_job). The slice made progress iff $activity_count later exceeds this.
	 *
	 * @var int
	 */
	private $activity_count_at_init = 0;

	/**
	 * Number of consecutive resumptions that made no forward progress (#258).
	 *
	 * @var int
	 */
	private $no_progress_count = 0;

	/**
	 * Whether resumption is allowed (false for one-shot exports e.g. pre-restore snapshot).
	 *
	 * @var bool
	 */
	private $allow_resumption = true;

	/**
	 * Optional logger for backup log (job_id, level, message). Set in init_for_job.
	 * Signature: (string $job_id, string $level, string $message): void
	 *
	 * @var \Closure|null
	 */
	private $job_logger = null;

	/**
	 * Constructor
	 *
	 * @param ClockInterface $clock           Clock instance.
	 * @param TimeoutManager $timeout        Timeout manager instance.
	 * @param LockManager    $lock           Lock manager instance.
	 * @param bool           $allow_resumption When false, should_resume() always returns false (one-shot mode).
	 */
	public function __construct( ClockInterface $clock, TimeoutManager $timeout, LockManager $lock, bool $allow_resumption = true ) {
		$this->clock            = $clock;
		$this->timeout          = $timeout;
		$this->lock             = $lock;
		$this->allow_resumption = $allow_resumption;
	}

	/**
	 * Initialize for a Job execution
	 *
	 * @param array<string, mixed> $job   Job array.
	 * @param \Closure|null        $logger Optional. (string $job_id, string $level, string $message): void for backup log.
	 * @return void
	 */
	public function init_for_job( array $job, ?\Closure $logger = null ): void {
		$this->job_id           = $job['id'];
		$this->resumption_count = (int) ( $job['resumption_count'] ?? 0 );
		$this->resume_interval  = (int) ( $job['resume_interval'] ?? 120 );
		$this->job_logger       = $logger;

		$settings           = \get_option( 'backupridge_settings', [] );
		$this->min_interval = (int) ( $settings['resume_interval_min'] ?? 60 );
		$this->max_interval = (int) ( $settings['resume_interval_max'] ?? 900 );
		$this->max_attempts = (int) ( $settings['resume_max_attempts'] ?? 50 );

		$this->last_activity_time = $this->clock->microtime();
		$this->self_call_failures = (int) \get_transient( 'backupridge_self_call_failures' );

		// Load cross-slice progress tracking so the stall guard survives hand-offs (#258).
		$this->activity_count         = (int) ( $job['activity_count'] ?? 0 );
		$this->activity_count_at_init = $this->activity_count;
		$this->no_progress_count      = (int) ( $job['no_progress_count'] ?? 0 );

		$slice_seconds = (int) ( $settings['resumption_slice_seconds'] ?? 0 );
		$this->timeout->init( $this->resume_interval, null, $slice_seconds );
	}

	/**
	 * Check if a resumption is needed
	 *
	 *
	 * @return bool True if resumption needed.
	 */
	public function should_resume(): bool {
		if ( ! $this->allow_resumption ) {
			return false;
		}
		return $this->timeout->is_approaching_timeout();
	}

	/**
	 * Record useful activity and ping PHP execution timer to avoid timeout on slow hosts.
	 *
	 * @return void
	 */
	public function record_activity(): void {
		$this->last_activity_time = $this->clock->microtime();
		++$this->activity_count;
		$this->lock->refresh( $this->job_id );
		$this->timeout->touch();
	}

	/**
	 * Adjust the resumption interval adaptively
	 *
	 *
	 * @return void
	 */
	public function adjust_interval(): void {
		$elapsed = $this->timeout->get_elapsed();

		// Step 1: Grow the interval after a slice that ran for most of its budget.
		// The voluntary deadline is (resume_interval - 30), so a deadline-bound slice
		// has elapsed ≈ 0.75–0.97 × resume_interval. The previous condition
		// ( elapsed >= resume_interval ) was therefore unreachable: the deadline always
		// stops the slice 30s short, which pinned slices near the 120s default forever
		// and produced dozens of needless resumptions on capable hosts (#257). A 0.7
		// threshold still ignores early/forced hand-offs (e.g. memory pressure) that did
		// not consume most of their budget, so those do not inflate the interval.
		if ( $elapsed >= 0.7 * $this->resume_interval ) {
			$this->resume_interval = (int) ceil( $elapsed * 1.5 );
		}

		// Step 2: Recent activity → enforce at least resume_interval_min (respects admin setting).
		$since_activity = $this->clock->microtime() - $this->last_activity_time;
		if ( $since_activity < 10 ) {
			$this->resume_interval = max( $this->resume_interval, $this->min_interval );
		}

		// Step 3: Clamp to [min, max].
		$this->resume_interval = max( $this->min_interval, min( $this->max_interval, $this->resume_interval ) );

		// Step 4: Cap at 600 for first two resumptions.
		if ( $this->resumption_count <= 2 && $this->resume_interval > 600 ) {
			$this->resume_interval = 600;
		}
	}

	/**
	 * Update the no-progress counter for the slice that just ended and abort the job
	 * if it has resumed too many times without making forward progress.
	 *
	 * A slice is productive when record_activity() was called at least once during it;
	 * every phase calls it when it does real work. Because each slice runs in its own
	 * stateless request, the counters are persisted to the job and reloaded in
	 * init_for_job so the check spans the self-call / WP-Cron hand-offs (#258).
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 * @throws \RuntimeException When the job has stalled (no progress for STALL_RESUMPTION_MAX resumptions).
	 */
	private function detect_stall_or_abort( string $job_id ): void {
		if ( $this->activity_count > $this->activity_count_at_init ) {
			$this->no_progress_count = 0;
			return;
		}

		++$this->no_progress_count;

		if ( $this->no_progress_count < self::STALL_RESUMPTION_MAX ) {
			return;
		}

		if ( null !== $this->job_logger ) {
			( $this->job_logger )(
				$job_id,
				'error',
				\sprintf(
					/* translators: %d: number of consecutive resumptions without progress. */
					\__( 'Backup stalled: no forward progress after %d consecutive resumptions; aborting.', 'backupridge' ),
					$this->no_progress_count
				)
			);
		}

		// Persist the stalled state before unwinding; the engine marks the job failed.
		$this->persist_to_job( $job_id );

		throw new \RuntimeException(
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
			\sprintf( 'Backup stalled: no forward progress after %d consecutive resumptions.', $this->no_progress_count )
		);
	}

	/**
	 * Schedule a resumption and terminate
	 *
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 * @throws ResumptionRequiredException Always thrown to unwind the call stack.
	 */
	public function schedule_resumption( string $job_id ): void {
		if ( $this->lock->is_abort_requested( $job_id ) ) {
			throw new ResumptionRequiredException( 'Abort requested; resumption not scheduled.' );
		}

		// Abort a job that keeps resuming without making any forward progress (#258).
		$this->detect_stall_or_abort( $job_id );

		$at_limit = $this->resumption_count >= $this->max_attempts;

		if ( ! $at_limit ) {
			++$this->resumption_count;
		}

		$this->adjust_interval();
		// No artificial delay: non-blocking self-call runs next; WP-Cron is scheduled for now as fallback.
		// spawn_cron() below helps the fallback fire promptly when cron is enabled.
		$cron_delay_sec = 0;

		if ( ! $at_limit ) {
			\wp_clear_scheduled_hook( 'backupridge_backup_resume', [ $job_id, $this->resumption_count - 1 ] );
		}

		\wp_schedule_single_event(
			\time() + $cron_delay_sec,
			'backupridge_backup_resume',
			[ $job_id, $this->resumption_count ]
		);

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			$next      = \wp_next_scheduled( 'backupridge_backup_resume', [ $job_id, $this->resumption_count ] );
			$count_job = 0;
			if ( \function_exists( '_get_cron_array' ) ) {
				$cron = \_get_cron_array();
				if ( \is_array( $cron ) ) {
					foreach ( $cron as $hooks ) {
						if ( isset( $hooks['backupridge_backup_resume'] ) ) {
							foreach ( $hooks['backupridge_backup_resume'] as $event ) {
								$args = isset( $event['args'] ) ? $event['args'] : [];
								if ( isset( $args[0] ) && $args[0] === $job_id ) {
									++$count_job;
								}
							}
						}
					}
				}
			}
			\backupridge_debug_log(
				\sprintf(
					'ResumptionManager schedule_resumption job=%s rc=%d at_limit=%s next_scheduled=%s backupridge_backup_resume_events_for_job=%d',
					$job_id,
					$this->resumption_count,
					$at_limit ? 'true' : 'false',
					$next ? \gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : 'false',
					$count_job
				)
			);
		}

		// Persist Job state (resumption_count unchanged when at_limit).
		$this->persist_to_job( $job_id );

		if ( null !== $this->job_logger ) {
			if ( $at_limit ) {
				$msg = \sprintf(
					/* translators: 1: resumption number. Extended at max attempts so backup can continue. */
					\__( 'Resumption #%1$d extended (at max attempts). Continuing immediately (self-call; WP-Cron fallback if needed).', 'backupridge' ),
					$this->resumption_count
				);
			} else {
				$msg = \sprintf(
					/* translators: 1: resumption number. */
					\__( 'Resumption #%1$d scheduled. Continuing immediately (self-call; WP-Cron fallback if needed).', 'backupridge' ),
					$this->resumption_count
				);
			}
			( $this->job_logger )( $job_id, 'info', $msg );
		}

		// Step 6: Trigger WP-Cron spawn so the scheduled event fires promptly
		// even when the self-call (Step 7) fails (DNS, firewall, LiteSpeed, etc.).
		if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
			\spawn_cron();
		}

		// Step 7: Non-blocking self-call (CORE-F-034).
		$self_call_dispatched = $this->issue_self_call( $job_id );

		// Safety-net fallback event at +60s, only when the self-call did not even dispatch
		// (DNS/connection failure) — i.e. only when we have concrete reason to believe the
		// immediate event above might not run. When the self-call dispatches successfully,
		// scheduling this unconditionally used to race a slow-but-alive worker: the worker
		// can legitimately still be mid-slice (e.g. inside a multi-minute ZipArchive::close()
		// on a slow host) 60s later, and job['resumption_count'] does not advance until the
		// worker itself finishes and calls schedule_resumption() again — so this event was
		// still accepted as "current" and ran a genuine second worker on the same job
		// (#403 sub-problem 3). WP-Cron running only periodically (e.g. external system cron
		// every minute) is exactly the scenario a failed self-call needs this net for; a
		// dispatched self-call does not.
		if ( ! $self_call_dispatched ) {
			\wp_schedule_single_event(
				\time() + 60,
				'backupridge_backup_resume',
				[ $job_id, $this->resumption_count ]
			);
			if ( ! \defined( 'DISABLE_WP_CRON' ) || ! \DISABLE_WP_CRON ) {
				\spawn_cron();
			}
		}

		// Step 7: Terminate.
		throw new ResumptionRequiredException( 'Resumption scheduled.' );
	}

	/**
	 * Non-blocking self-call with failure logging and loopback health tracking.
	 *
	 * Tries primary URL then 127.0.0.1 fallback when loopback blocks the site URL.
	 *
	 * @param string $job_id Job ID.
	 * @return bool True if the request dispatched without an immediate WP_Error (DNS/
	 *              connection failure). Does not mean the worker finished or even started —
	 *              only that the non-blocking POST left without erroring at dispatch time.
	 */
	private function issue_self_call( string $job_id ): bool {
		$primary_url  = self::build_resume_url( $job_id, $this->resumption_count, false );
		$fallback_url = self::build_resume_url( $job_id, $this->resumption_count, true );

		$timeout = \apply_filters( 'backupridge_self_call_timeout', 0.01 );
		$args    = [
			'timeout'   => $timeout,
			'blocking'  => false,
			'sslverify' => \apply_filters( 'backupridge_sslverify', false ),
		];
		$args    = \apply_filters( 'backupridge_self_call_args', $args );

		$result = \wp_remote_post( $primary_url, $args );
		if ( \is_wp_error( $result ) && $fallback_url !== $primary_url ) {
			$result = \wp_remote_post( $fallback_url, $args );
		}

		// Track loopback health. wp_remote_post returns WP_Error immediately on DNS/connection failure
		// even with blocking=false (the error occurs before the request body is sent).
		if ( \is_wp_error( $result ) ) {
			++$this->self_call_failures;
			\set_transient( 'backupridge_self_call_failures', $this->self_call_failures, 3600 );

			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'BackupRidge: self-call failed for job %s (attempt %d, consecutive failures: %d): %s',
						$job_id,
						$this->resumption_count,
						$this->self_call_failures,
						$result->get_error_message()
					)
				);
			}

			if ( null !== $this->job_logger ) {
				$msg = \sprintf(
					/* translators: 1: error message. Next segment will rely on WP-Cron. */
					\__( 'Self-call failed (next segment will rely on WP-Cron): %1$s', 'backupridge' ),
					$result->get_error_message()
				);
				( $this->job_logger )( $job_id, 'warning', $msg );
			}

			return false;
		}

		if ( $this->self_call_failures > 0 ) {
			$this->self_call_failures = 0;
			\delete_transient( 'backupridge_self_call_failures' );
		}

		return true;
	}

	/**
	 * Return the base URL used for loopback/self-calls (admin-ajax.php), normalized for Docker/port-mapped hosts.
	 *
	 * Applies backupridge_self_call_url filter and strips non-80 port (or uses 127.0.0.1 when $use_127).
	 * Used by the capability detector loopback test and by build_resume_url.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $use_127 When true, return http(s)://127.0.0.1 + path for shared/Docker hosts.
	 * @return string Base URL (no query string).
	 */
	public static function get_loopback_base_url( bool $use_127 = false ): string {
		$base_url = \apply_filters( 'backupridge_self_call_url', \admin_url( 'admin-ajax.php' ) );
		$parsed   = \wp_parse_url( $base_url );
		$scheme   = $parsed['scheme'] ?? 'http';
		$path     = $parsed['path'] ?? \wp_parse_url( \admin_url( 'admin-ajax.php' ), \PHP_URL_PATH );
		if ( $use_127 ) {
			return $scheme . '://127.0.0.1' . $path;
		}
		// In Docker/port-mapped setups, admin_url may be http://localhost:8081; from inside
		// the container nothing listens on 8081. Omit non-80 port so loopback can succeed.
		$host = $parsed['host'] ?? 'localhost';
		if ( ! empty( $parsed['port'] ) && 80 !== (int) $parsed['port'] ) {
			return $scheme . '://' . $host . $path;
		}
		return $base_url;
	}

	/**
	 * Build the resume-backup URL for self-call (and optional 127.0.0.1 fallback).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id            Job ID.
	 * @param int    $resumption_count Resumption count to pass.
	 * @param bool   $use_loopback_host When true, use 127.0.0.1 and no port for shared/Docker hosts.
	 * @return string Full URL for backupridge_resume_backup.
	 */
	public static function build_resume_url( string $job_id, int $resumption_count, bool $use_loopback_host = false ): string {
		$nonce    = \wp_create_nonce( 'backupridge_resume_' . $job_id );
		$job      = \get_option( 'backupridge_job_' . $job_id, null );
		$token    = is_array( $job ) && isset( $job['resume_token'] ) && is_string( $job['resume_token'] ) ? $job['resume_token'] : '';
		$base_url = self::get_loopback_base_url( $use_loopback_host );

		$args = [
			'action'     => 'backupridge_resume_backup',
			'job_id'     => $job_id,
			'resumption' => $resumption_count,
			'security'   => $nonce,
		];
		if ( '' !== $token ) {
			$args['token'] = $token;
		}
		return \add_query_arg(
			$args,
			$base_url
		);
	}

	/**
	 * Fire a non-blocking resumption request (for watchdog and status-poll fallback).
	 *
	 * Tries primary URL then 127.0.0.1 fallback. Does not track or log; caller may log.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id            Job ID.
	 * @param int    $resumption_count  Resumption count to pass.
	 * @return void
	 */
	public static function fire_resumption_request( string $job_id, int $resumption_count ): void {
		$primary_url  = self::build_resume_url( $job_id, $resumption_count, false );
		$fallback_url = self::build_resume_url( $job_id, $resumption_count, true );

		$timeout = \apply_filters( 'backupridge_self_call_timeout', 0.01 );
		$args    = [
			'timeout'   => $timeout,
			'blocking'  => false,
			'sslverify' => \apply_filters( 'backupridge_sslverify', false ),
		];
		$args    = \apply_filters( 'backupridge_self_call_args', $args );

		$result = \wp_remote_post( $primary_url, $args );
		if ( \is_wp_error( $result ) && $fallback_url !== $primary_url ) {
			\wp_remote_post( $fallback_url, $args );
		}
	}

	/**
	 * Persist state to job
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function persist_to_job( string $job_id ): void {
		$job = \get_option( 'backupridge_job_' . $job_id );
		if ( ! is_array( $job ) ) {
			return;
		}

		$status = $job['status'] ?? '';
		if ( 'aborted' === $status || 'complete' === $status ) {
			return;
		}

		$job['resumption_count']  = $this->resumption_count;
		$job['resume_interval']   = $this->resume_interval;
		$job['activity_count']    = $this->activity_count;
		$job['no_progress_count'] = $this->no_progress_count;
		$job['updated_at']        = \time();
		OptionPersistence::persist_with_retry( 'backupridge_job_' . $job_id, $job, false );
	}

	/**
	 * Get resume interval
	 *
	 * @return int Resume interval in seconds.
	 */
	public function get_resume_interval(): int {
		return $this->resume_interval;
	}

	/**
	 * Get resumption count
	 *
	 * @return int Resumption count.
	 */
	public function get_resumption_count(): int {
		return $this->resumption_count;
	}
}
