<?php
/**
 * Kill-resilient driver for the post-completion remote retention pass.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

use BackupRidge\Progress\StatusManager;
use BackupRidge\Retention\RetentionPools;

/**
 * Drives {@see StorageManager::enforce_retention_for_destination()} across a completed job's
 * remote destinations with a persisted per-destination checkpoint and a WP-Cron watchdog, so
 * the pass survives the process being killed mid-flight (#1146).
 *
 * Why this exists: the retention tail used to run as one uninterrupted stretch of the job's
 * final execution slice (listings + deletions for every destination). On kill-prone hosts
 * (LiteSpeed etc.) the process is terminated a few minutes past finalize — after the deletion
 * plan is logged but before any deletion executes — and nothing records that the pass died.
 * The next run re-plans from scratch, gets capped again (#1055), and the backlog never drains.
 *
 * Mechanism:
 * - {@see start()} persists the destination list as a state option, schedules a watchdog
 *   cron event, then processes destinations one at a time — checkpointing (attempt count +
 *   heartbeat) before each destination and removing it from the pending list after it
 *   completes. On a healthy host the pass drains inline, the state option is deleted and the
 *   watchdog unscheduled: zero behavior change beyond a few option writes.
 * - If the process is killed mid-pass, the state option survives with the unfinished
 *   remainder. The watchdog fires {@see resume()}, which re-enters and drains what's left —
 *   rescheduling itself first, so a second kill still leaves a live watchdog.
 * - A destination whose attempt count exceeds {@see self::MAX_ATTEMPTS} is dropped with a
 *   `backupridge_retention_error` (visible in the job log) instead of crash-looping; the
 *   daily `backupridge_cleanup` sweep remains the backstop for it.
 *
 * All retention events raised during a pass (`backupridge_retention_error`, `_capped` (#1270),
 * `_orphan_files`, `_baseline_protected`, and the `_pass_summary` added by #1146) are written
 * to the owning job's log for the duration of the pass — including cron re-entries, which is
 * why the listener wiring lives here and not in BackupEngine (#424 moved here by #1146).
 *
 * @since 1.40.0
 */
class RetentionPassRunner {

	/**
	 * Cron hook fired by the watchdog to re-enter an unfinished pass.
	 *
	 * @var string
	 */
	public const RESUME_HOOK = 'backupridge_retention_pass_resume';

	/**
	 * Option name prefix for per-job pass state ("{prefix}{job_id}").
	 *
	 * @var string
	 */
	public const OPTION_PREFIX = 'backupridge_retention_pass_';

	/**
	 * Seconds between watchdog checks.
	 *
	 * @var int
	 */
	public const WATCHDOG_DELAY = 120;

	/**
	 * Seconds after the last heartbeat before the pass is presumed dead and re-entered.
	 * Generous on purpose: a single provider listing has been observed taking 4+ minutes
	 * (OneDrive, #680 field logs), and the heartbeat only advances between destinations.
	 *
	 * @var int
	 */
	public const STALE_AFTER = 600;

	/**
	 * Maximum processing attempts per destination before it is dropped from the pass.
	 *
	 * @var int
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Storage manager (listing/deletion/retention).
	 *
	 * @var StorageManager
	 */
	private StorageManager $storage;

	/**
	 * Status manager (job log writes).
	 *
	 * @var StatusManager
	 */
	private StatusManager $status;

	/**
	 * Constructor.
	 *
	 * @param StorageManager $storage Storage manager.
	 * @param StatusManager  $status  Status manager for job-log writes.
	 */
	public function __construct( StorageManager $storage, StatusManager $status ) {
		$this->storage = $storage;
		$this->status  = $status;
	}

	/**
	 * Build a runner with minimally wired dependencies for cron re-entry, where no engine
	 * instance exists. Mirrors {@see StorageManager::create_minimal()}'s dependency wiring.
	 *
	 * @since 1.40.0
	 *
	 * @return self|null Runner, or null when the storage manager cannot be wired up.
	 */
	public static function create_minimal(): ?self {
		$storage = StorageManager::create_minimal();
		if ( null === $storage ) {
			return null;
		}
		try {
			$backupridge_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
			if ( '' === $backupridge_dir && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
				$basedir         = \backupridge_get_uploads_basedir();
				$backupridge_dir = '' !== $basedir ? $basedir . '/backupridge' : '';
			}
			$log_manager = new \BackupRidge\Progress\LogManager( $backupridge_dir . '/logs' );
			$status      = new StatusManager( $log_manager );
		} catch ( \Exception $e ) {
			return null;
		}
		return new self( $storage, $status );
	}

	/**
	 * Start the retention pass for a just-completed job.
	 *
	 * Persists the pass state and arms the watchdog before processing, so a kill at any
	 * later point leaves a resumable record behind.
	 *
	 * @since 1.40.0
	 *
	 * @param array<string, mixed> $job Completed job data.
	 * @return void
	 */
	public function start( array $job ): void {
		$job_id       = (string) ( $job['id'] ?? '' );
		$destinations = $job['remote_destinations'] ?? [];
		if ( '' === $job_id || ! \is_array( $destinations ) ) {
			return;
		}

		$destinations = \array_values( \array_filter( $destinations, 'is_string' ) );
		if ( [] === $destinations ) {
			return;
		}

		$state = [
			'job_id'     => $job_id,
			'pending'    => $destinations,
			'attempts'   => [],
			'created_at' => \time(),
			'heartbeat'  => \time(),
		];
		\update_option( self::OPTION_PREFIX . $job_id, $state, false );
		\wp_schedule_single_event( \time() + self::WATCHDOG_DELAY, self::RESUME_HOOK, [ $job_id ] );

		$this->process( $job_id );
	}

	/**
	 * Watchdog re-entry (callback for {@see self::RESUME_HOOK}).
	 *
	 * No state option means the pass drained cleanly — nothing to do. A fresh heartbeat
	 * means a pass may still be alive in another request (a slow provider listing), so only
	 * re-arm the watchdog; a stale one means the process died mid-pass, so re-enter and
	 * drain the remainder.
	 *
	 * @since 1.40.0
	 *
	 * @param string $job_id Job ID the pass belongs to.
	 * @return void
	 */
	public function resume( string $job_id ): void {
		$state = \get_option( self::OPTION_PREFIX . $job_id, null );
		if ( ! \is_array( $state ) ) {
			return;
		}

		if ( ( \time() - (int) ( $state['heartbeat'] ?? 0 ) ) < self::STALE_AFTER ) {
			\wp_schedule_single_event( \time() + self::WATCHDOG_DELAY, self::RESUME_HOOK, [ $job_id ] );
			return;
		}

		// Re-arm before processing: if this re-entry is killed too, the watchdog survives it.
		\wp_schedule_single_event( \time() + self::WATCHDOG_DELAY, self::RESUME_HOOK, [ $job_id ] );

		$this->process( $job_id );
	}

	/**
	 * Drain pending destinations, writing every retention event raised to the job's log.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function process( string $job_id ): void {
		$listeners = $this->add_job_log_listeners( $job_id );
		try {
			$this->drain( $job_id );
		} finally {
			$this->remove_job_log_listeners( $listeners );
		}
	}

	/**
	 * Process each pending destination with a checkpoint write on either side.
	 *
	 * The attempt counter is persisted *before* a destination is processed, so a kill during
	 * processing is counted against it on the next re-entry.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function drain( string $job_id ): void {
		$option_name = self::OPTION_PREFIX . $job_id;
		$state       = \get_option( $option_name, null );
		if ( ! \is_array( $state ) ) {
			return;
		}

		$pending  = \is_array( $state['pending'] ?? null ) ? $state['pending'] : [];
		$attempts = \is_array( $state['attempts'] ?? null ) ? $state['attempts'] : [];

		while ( [] !== $pending ) {
			$provider_id = (string) \array_shift( $pending );
			if ( '' === $provider_id ) {
				continue;
			}

			$attempts[ $provider_id ] = (int) ( $attempts[ $provider_id ] ?? 0 ) + 1;

			if ( $attempts[ $provider_id ] > self::MAX_ATTEMPTS ) {
				\do_action(
					'backupridge_retention_error',
					\sprintf(
						'retention pass for destination "%s" was interrupted %d times; giving up for this run (the daily cleanup will retry it)',
						$provider_id,
						self::MAX_ATTEMPTS
					)
				);
				$state['pending']  = $pending;
				$state['attempts'] = $attempts;
				\update_option( $option_name, $state, false );
				continue;
			}

			// Checkpoint before processing: a kill mid-destination must not lose the pass.
			$state['pending']   = \array_merge( [ $provider_id ], $pending );
			$state['attempts']  = $attempts;
			$state['heartbeat'] = \time();
			\update_option( $option_name, $state, false );

			$this->storage->enforce_retention_for_destination( $provider_id );

			// Destination done: drop it from the pending list.
			$state['pending']   = $pending;
			$state['heartbeat'] = \time();
			\update_option( $option_name, $state, false );
		}

		\delete_option( $option_name );
		\wp_clear_scheduled_hook( self::RESUME_HOOK, [ $job_id ] );
		\do_action( 'backupridge_retention_enforced' );
	}

	/**
	 * Attach job-log listeners for every retention event a pass can raise (#424, #1146).
	 *
	 * Listeners are attached immediately before a pass and removed immediately after so they
	 * never fire for a retention pass belonging to a different job — in particular,
	 * {@see StorageManager::enforce_retention_for_configured_providers()}'s daily-cron sweep
	 * runs independent of any job and relies on the RetentionErrorNotifier admin notice
	 * instead.
	 *
	 * @param string $job_id Job ID whose log receives the events.
	 * @return array<string, callable> Hook name => attached callable, for removal.
	 */
	private function add_job_log_listeners( string $job_id ): array {
		$status = $this->status;

		$listeners = [
			'backupridge_retention_error'              => static function ( string $message, ?AbstractProvider $provider = null ) use ( $status, $job_id ): void {
				$label = null !== $provider ? $provider->get_display_name() : '';
				$status->log(
					$job_id,
					'warning',
					'' !== $label ? \sprintf( 'Retention (%s): %s', $label, $message ) : \sprintf( 'Retention: %s', $message )
				);
			},
			'backupridge_retention_capped'             => static function ( string $provider_id, AbstractProvider $provider, array $deferred_keys, int $planned, int $partition_size, int $capped_count ) use ( $status, $job_id ): void {
				$status->log(
					$job_id,
					'info',
					\sprintf(
						'Retention (%s): deletion cap: %d of %d runs were due for deletion; pruned the oldest %d (half the partition), remainder deferred to the next pass',
						$provider->get_display_name(),
						$planned,
						$partition_size,
						$capped_count
					)
				);
			},
			'backupridge_retention_orphan_files'       => static function ( array $orphan_groups, AbstractProvider $provider ) use ( $status, $job_id ): void {
				$scoped = StorageManager::scope_orphan_groups_for_log( $orphan_groups );
				$detail = $scoped['keys'];
				if ( $scoped['ignored_count'] > 0 ) {
					$detail[] = \sprintf( '%d unrelated entries ignored', $scoped['ignored_count'] );
				}
				$status->log(
					$job_id,
					'info',
					\sprintf(
						'Retention (%s): %d orphan archive group(s) not counted or deleted (review under Remote Storage): %s',
						$provider->get_display_name(),
						\count( $scoped['keys'] ),
						\implode( ', ', $detail )
					)
				);
			},
			'backupridge_retention_baseline_protected' => static function ( array $group, AbstractProvider $provider, string $reason = '' ) use ( $status, $job_id ): void {
				// Name the real reason (#1558); this line used to blame a differential for every kept group.
				$why = [
					'pinned'      => 'it is pinned',
					'newest_full' => 'it is the newest full-site backup',
					'baseline'    => 'a differential backup that is kept still depends on it',
				];
				$status->log(
					$job_id,
					'info',
					\sprintf(
						'Retention (%s): kept %s -- %s',
						$provider->get_display_name(),
						(string) ( $group['key'] ?? '' ),
						$why[ $reason ] ?? 'it is protected'
					)
				);
			},
			'backupridge_retention_pass_summary'       => static function ( int $deleted, int $planned, AbstractProvider $provider, ?string $scope = null, bool $with_merged = false ) use ( $status, $job_id ): void {
				// Name the pool the pass pruned (#1567), in the words the record pass uses.
				$label = null !== $scope
					? \sprintf( '%s, %s', $provider->get_display_name(), RetentionPools::describe( $scope, $with_merged ) )
					: $provider->get_display_name();
				$status->log(
					$job_id,
					$deleted < $planned ? 'warning' : 'info',
					\sprintf(
						'Retention (%s): deleted %d of %d planned backup group(s) this pass',
						$label,
						$deleted,
						$planned
					)
				);
			},
		];

		foreach ( $listeners as $hook => $callback ) {
			// The pass summary takes 5 arguments (#1567); the others take up to 6.
			\add_action( $hook, $callback, 10, 'backupridge_retention_pass_summary' === $hook ? 5 : 6 );
		}

		return $listeners;
	}

	/**
	 * Detach listeners attached by {@see add_job_log_listeners()}.
	 *
	 * @param array<string, callable> $listeners Hook name => callable.
	 * @return void
	 */
	private function remove_job_log_listeners( array $listeners ): void {
		foreach ( $listeners as $hook => $callback ) {
			\remove_action( $hook, $callback, 10 );
		}
	}
}
