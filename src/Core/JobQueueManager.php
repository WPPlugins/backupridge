<?php
/**
 * Job queue and concurrency manager
 *
 * Single entry point for requesting backups; handles queuing, duplicate detection,
 * and concurrency limits per BUR-JQCC-001.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Core;

use BackupRidge\Admin\SettingsManager;

defined( 'ABSPATH' ) || exit;

/**
 * Class JobQueueManager
 *
 * Centralizes queue logic: request_backup(), drain_queue(), duplicate detection via fingerprint.
 *
 * @since 1.0.0
 */
class JobQueueManager {

	/**
	 * Task manager instance.
	 *
	 * @var TaskManager
	 */
	private $task_manager;

	/**
	 * Scheduler instance (nullable for unit tests).
	 *
	 * @var Scheduler|null
	 */
	private $scheduler;

	/**
	 * Stale active-job reaper (null until wired by Plugin; unit tests inject one).
	 *
	 * @var StaleJobReaper|null
	 */
	private $stale_job_reaper = null;

	/**
	 * Canonical component keys (6-key format), sorted.
	 *
	 * @var string[]
	 */
	private const CANONICAL_KEYS = [ 'core', 'database', 'other', 'plugins', 'themes', 'uploads' ];

	/**
	 * Map 7-key / alias keys to canonical key.
	 *
	 * @var array<string, string>
	 */
	private const COMPONENT_ALIASES = [
		'mu_plugins'      => 'plugins',
		'wp_content_other' => 'other',
		'wp_core'         => 'core',
	];

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param TaskManager    $task_manager Task manager.
	 * @param Scheduler|null $scheduler    Scheduler (null in unit tests).
	 */
	public function __construct( TaskManager $task_manager, ?Scheduler $scheduler = null ) {
		$this->task_manager = $task_manager;
		$this->scheduler    = $scheduler;
	}

	/**
	 * Register hooks (backupridge_backup_status_changed for drain and circuit breaker).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'backupridge_backup_status_changed', [ $this, 'on_status_changed' ], 20, 3 );
	}

	/**
	 * Set scheduler (called by Plugin after Scheduler is created).
	 *
	 * @since 1.0.0
	 *
	 * @param Scheduler $scheduler Scheduler instance.
	 * @return void
	 */
	public function set_scheduler( Scheduler $scheduler ): void {
		$this->scheduler = $scheduler;
	}

	/**
	 * Set the stale active-job reaper consulted before a request counts active slots (#1377).
	 *
	 * @since 1.47.0
	 *
	 * @param StaleJobReaper $reaper Reaper.
	 * @return void
	 */
	public function set_stale_job_reaper( StaleJobReaper $reaper ): void {
		$this->stale_job_reaper = $reaper;
	}

	/**
	 * Request a backup. Creates job (queued or started), rejects duplicates, respects concurrency.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job_data Job creation data (type, backup_components, etc.).
	 * @param array<string, mixed> $options  Optional: scheduled_for (int), start_async (bool, default true).
	 * @return array{job: array<string, mixed>|null, action: string, existing_job_id?: string|null} 'started' | 'queued' | 'rejected'.
	 */
	public function request_backup( array $job_data, array $options = [] ): array {
		// A dead running/pending record would otherwise hold the slot (or, with the same
		// fingerprint, reject this request as a duplicate) forever (#1377).
		$this->reap_stale_active_jobs();

		$fingerprint = $this->compute_fingerprint( $job_data );
		if ( $this->is_duplicate( $fingerprint ) ) {
			$existing_id = $this->get_active_job_id_for_fingerprint( $fingerprint );
			return [ 'job' => null, 'action' => 'rejected', 'existing_job_id' => $existing_id ];
		}

		$now           = time();
		$scheduled_for = isset( $options['scheduled_for'] ) ? (int) $options['scheduled_for'] : null;
		$create_data   = array_merge(
			$job_data,
			[
				'status'              => 'queued',
				'source_fingerprint'  => $fingerprint,
				'queued_at'           => $now,
			]
		);
		if ( null !== $scheduled_for ) {
			$create_data['scheduled_for'] = $scheduled_for;
		}

		$job = $this->task_manager->create_job( $create_data );

		$active = $this->get_active_job_count();
		$max    = $this->get_max_concurrent();
		if ( $active < $max ) {
			$this->task_manager->transition_status( $job['id'], 'pending' );
			$start_async = $options['start_async'] ?? true;
			if ( $start_async && null !== $this->scheduler ) {
				$this->scheduler->schedule_monitor( $job['id'] );
				$this->scheduler->start_backup_async( $job['id'] );
			}
			$job['status'] = 'pending';
			return [ 'job' => $job, 'action' => 'started' ];
		}

		return [ 'job' => $job, 'action' => 'queued' ];
	}

	/**
	 * Get fingerprint for job data (for duplicate detection and testing).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job_data Job creation data.
	 * @return string 32-character hex fingerprint.
	 */
	public function get_fingerprint_for_job_data( array $job_data ): string {
		return $this->compute_fingerprint( $job_data );
	}

	/**
	 * Compute deterministic fingerprint from job data.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job_data Job creation data.
	 * @return string 32-character hex fingerprint.
	 */
	private function compute_fingerprint( array $job_data ): string {
		$payload = [
			'type'                => $job_data['type'] ?? 'manual',
			'schedule_id'         => $job_data['schedule_id'] ?? '',
			'backup_components'   => $this->normalize_components( $job_data['backup_components'] ?? [] ),
			'remote_destinations' => $this->normalize_destinations( $job_data['remote_destinations'] ?? [] ),
		];
		return \md5( \wp_json_encode( $payload ) );
	}

	/**
	 * Normalize backup components to canonical 6-key format (sorted keys).
	 *
	 * Maps mu_plugins → plugins, wp_content_other → other, wp_core → core.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, bool> $components Component key => enabled.
	 * @return array<string, bool> Canonical keys with boolean values.
	 */
	private function normalize_components( array $components ): array {
		$canonical = [];
		foreach ( self::CANONICAL_KEYS as $key ) {
			$canonical[ $key ] = false;
		}
		foreach ( $components as $key => $enabled ) {
			if ( ! is_bool( $enabled ) ) {
				$enabled = (bool) $enabled;
			}
			$canonical_key = self::COMPONENT_ALIASES[ $key ] ?? $key;
			if ( array_key_exists( $canonical_key, $canonical ) ) {
				$canonical[ $canonical_key ] = $canonical[ $canonical_key ] || $enabled;
			}
		}
		return $canonical;
	}

	/**
	 * Abort every running/pending job the reaper finds stale.
	 *
	 * @since 1.47.0
	 *
	 * @return int Number of jobs aborted.
	 */
	public function reap_stale_active_jobs(): int {
		if ( null === $this->stale_job_reaper ) {
			return 0;
		}

		$result = $this->task_manager->list_jobs( 1, 100 );
		$reaped = 0;
		foreach ( $result['jobs'] ?? [] as $job ) {
			if ( $this->stale_job_reaper->reap_if_stale( $job ) ) {
				++$reaped;
			}
		}

		return $reaped;
	}

	/**
	 * Get the number of currently active (running + pending) jobs.
	 *
	 * @since 1.0.0
	 *
	 * @return int Active job count.
	 */
	public function get_active_job_count(): int {
		$result = $this->task_manager->list_jobs( 1, 100 );
		$jobs   = $result['jobs'] ?? [];
		$count  = 0;
		foreach ( $jobs as $job ) {
			$status = $job['status'] ?? '';
			if ( 'running' === $status || 'pending' === $status ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Get the maximum allowed concurrent jobs (1-3, Pro-gated for > 1).
	 *
	 * @since 1.0.0
	 *
	 * @return int Max concurrent (1, 2, or 3).
	 */
	public function get_max_concurrent(): int {
		// build must enforce the single-slot limit even if a stale Pro-era value is stored
		// (#1390). Only the Pro build upgrades it, inside the block, when entitled.
		$max = 1;

		// Defense-in-depth alongside the SettingsManager::validate() gate (#317): a stored
		// value above 1 (stale option, direct import, a lapsed license) must never grant


		return $max;
	}

	/**
	 * Drain the queue: promote up to available_slots queued jobs to running.
	 *
	 * Uses transient lock to prevent concurrent drain. Called on status change (running→terminal).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function drain_queue(): void {
		$lock_key = 'backupridge_queue_drain_lock';
		if ( \get_transient( $lock_key ) ) {
			return;
		}
		if ( $this->should_circuit_break() ) {
			return;
		}
		\set_transient( $lock_key, time(), 30 );
		try {
			$available_slots = $this->get_max_concurrent() - $this->get_active_job_count();
			if ( $available_slots <= 0 ) {
				return;
			}
			$queued_jobs = $this->get_queued_jobs();
			$started     = 0;
			foreach ( $queued_jobs as $job ) {
				if ( $started >= $available_slots ) {
					break;
				}
				$this->promote_job( $job['id'] );
				++$started;
			}
		} finally {
			\delete_transient( $lock_key );
		}
	}

	/**
	 * Promote a queued job to pending and start it (transition, schedule monitor, start async).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	/**
	 * Whether the circuit breaker has tripped (3+ consecutive promotion failures).
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	private function should_circuit_break(): bool {
		$recent_failures = (int) \get_transient( 'backupridge_queue_consecutive_failures' );
		return $recent_failures >= 3;
	}

	/**
	 * Promote a queued job to pending and start it; resets circuit breaker on success.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function promote_job( string $job_id ): void {
		$this->task_manager->transition_status( $job_id, 'pending' );
		if ( null !== $this->scheduler ) {
			$this->scheduler->schedule_monitor( $job_id );
			$this->scheduler->start_backup_async( $job_id );
		}
		\delete_transient( 'backupridge_queue_consecutive_failures' );
	}

	/**
	 * Get all queued jobs, FIFO order (queued_at ASC).
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>> Queued jobs.
	 */
	public function get_queued_jobs(): array {
		return $this->task_manager->list_jobs_by_status( [ 'queued' ] );
	}

	/**
	 * Cancel a queued job (transition to aborted).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return bool True if cancelled, false if job not found or not queued.
	 */
	public function cancel_queued_job( string $job_id ): bool {
		$job = $this->task_manager->get_job( $job_id );
		if ( null === $job || ( $job['status'] ?? '' ) !== 'queued' ) {
			return false;
		}
		$this->task_manager->transition_status( $job_id, 'aborted' );
		return true;
	}

	/**
	 * Hook: backupridge_backup_status_changed. Drains queue when a running/pending job reaches terminal state; increments circuit breaker on failure.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id     Job ID.
	 * @param string $old_status Previous status.
	 * @param string $new_status New status.
	 * @return void
	 */
	public function on_status_changed( string $job_id, string $old_status, string $new_status ): void {
		if ( in_array( $old_status, [ 'running', 'pending' ], true ) ) {
			if ( 'failed' === $new_status ) {
				$job = $this->task_manager->get_job( $job_id );
				if ( null !== $job && array_key_exists( 'queued_at', $job ) ) {
					$count = (int) \get_transient( 'backupridge_queue_consecutive_failures' );
					\set_transient( 'backupridge_queue_consecutive_failures', $count + 1, 300 );
				}
			}
			$this->drain_queue();
		}
	}

	/**
	 * Get queue position for a job (1-based), or null if not queued.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return int|null 1-based position or null.
	 */
	public function get_queue_position( string $job_id ): ?int {
		$queued = $this->get_queued_jobs();
		$count  = count( $queued );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ( $queued[ $i ]['id'] ?? '' ) === $job_id ) {
				return $i + 1;
			}
		}
		return null;
	}

	/**
	 * Check if a job with the same fingerprint is already active (queued, pending, or running).
	 *
	 * @since 1.0.0
	 *
	 * @param string $fingerprint Fingerprint from get_fingerprint_for_job_data().
	 * @return bool True if duplicate found.
	 */
	public function is_duplicate( string $fingerprint ): bool {
		return null !== $this->get_active_job_id_for_fingerprint( $fingerprint );
	}

	/**
	 * Get the first active (queued/pending/running) job ID with the given fingerprint.
	 *
	 * @since 1.0.0
	 *
	 * @param string $fingerprint Fingerprint from get_fingerprint_for_job_data().
	 * @return string|null Job ID or null if none.
	 */
	public function get_active_job_id_for_fingerprint( string $fingerprint ): ?string {
		$result = $this->task_manager->list_jobs( 1, 100 );
		$jobs   = $result['jobs'] ?? [];
		$active = [ 'queued', 'pending', 'running' ];
		foreach ( $jobs as $job ) {
			$status = $job['status'] ?? '';
			if ( ! in_array( $status, $active, true ) ) {
				continue;
			}
			if ( ( $job['source_fingerprint'] ?? '' ) === $fingerprint ) {
				return $job['id'] ?? null;
			}
		}
		return null;
	}

	/**
	 * Normalize remote destinations to sorted list of IDs.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int|string, mixed> $destinations List of IDs or associative.
	 * @return array<int, string> Sorted destination IDs.
	 */
	private function normalize_destinations( array $destinations ): array {
		$ids = [];
		foreach ( $destinations as $key => $value ) {
			$id    = is_string( $value ) ? $value : (string) $key;
			$ids[] = $id;
		}
		sort( $ids );
		return array_values( array_unique( $ids ) );
	}
}
