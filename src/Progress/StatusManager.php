<?php
/**
 * Status manager for backup operations
 *
 * Manages backup progress status and persistence.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Progress;

use BackupRidge\Utils\OptionPersistence;

/**
 * Status manager class
 */
class StatusManager {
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
	 * @since 1.0.0
	 *
	 * @return string e.g. "max_execution_time=120, memory_limit=256M"
	 */
	public static function get_php_environment_for_log(): string {
		$max_time = \ini_get( 'max_execution_time' );
		$memory   = \ini_get( 'memory_limit' );
		return \sprintf( 'max_execution_time=%s, memory_limit=%s', $max_time, $memory );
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
		// Preserve start_time so elapsed_time and bytes_per_second reflect total since job start, not just current segment.
		if ( isset( $existing['start_time'] ) && (int) $existing['start_time'] > 0 ) {
			$this->status['start_time'] = (int) $existing['start_time'];
		}
		// Preserve smoothed rate across resumptions so ETA does not spike.
		if ( isset( $existing['bytes_per_second_smoothed'] ) ) {
			$this->status['bytes_per_second_smoothed'] = (float) $existing['bytes_per_second_smoothed'];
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
		$this->persist( true );
		$this->log_manager->log( $this->job_id, 'info', 'Status tracking initialized.' );
		$this->log_manager->log( $this->job_id, 'info', self::get_plugin_fingerprint_for_log() );
		$this->log_manager->log(
			$this->job_id,
			'info',
			'Environment: ' . self::get_php_environment_for_log()
		);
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
		$this->status['phase']          = $phase;
		$this->status['phase_progress'] = 0.0;
		$this->status['current_item']   = '';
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
		$this->status['completed_phases'][] = $phase;
		$this->status['phase_progress']     = 100.0;
		// Preserve file count for session summary; upload phase overwrites items_* with bytes.
		// Never decrease session total (later segments must not overwrite with a lower value).
		if ( 'files' === $phase ) {
			$current_processed                       = (int) ( $this->status['items_processed'] ?? 0 );
			$current_total                           = (int) ( $this->status['items_total'] ?? 0 );
			$existing_session                        = (int) ( $this->status['session_items_total'] ?? 0 );
			$this->status['session_items_processed'] = $current_processed;
			$this->status['session_items_total']     = $current_total > $existing_session ? $current_total : $existing_session;
		}
		$this->persist( true );
		// Note: Phase completion logging is handled in BackupEngine to avoid duplicate logs.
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
	 * Add bytes processed
	 *
	 * @param int $bytes Bytes processed.
	 * @return void
	 */
	public function add_bytes_processed( int $bytes ): void {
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
		$this->persist();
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
	 * Set complete
	 *
	 * Logs a detailed summary line (files, data, duration, resumptions, parts) then the success message.
	 *
	 * @param array<string, int> $context Optional: resumption_count, archive_count for the summary.
	 * @return void
	 */
	public function set_complete( array $context = [] ): void {
		$this->status['progress']       = 100.0;
		$this->status['phase']          = 'complete';
		$this->status['phase_progress'] = 100.0;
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

		$summary = $this->build_completion_summary_message( $context );
		if ( '' !== $summary ) {
			$this->log_manager->log( $this->job_id, 'info', $summary );
		}
		$this->log_manager->log( $this->job_id, 'info', 'Backup completed successfully.' );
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
	 * @param array<string, int> $context Optional resumption_count, archive_count.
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
		if ( isset( $context['resumption_count'] ) && $context['resumption_count'] > 0 ) {
			$parts[] = 'Resumptions: ' . (int) $context['resumption_count'];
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
		$items_p  = (int) ( $snapshot['items_processed'] ?? 0 );
		$items_t  = (int) ( $snapshot['items_total'] ?? 0 );
		$bytes_p  = (int) ( $snapshot['bytes_processed'] ?? 0 );
		$bytes_t  = (int) ( $snapshot['bytes_total'] ?? 0 );
		$parts    = [ $prefix ];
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
		if ( $seconds < 60 ) {
			return $seconds . 's';
		}
		$minutes = (int) floor( $seconds / 60 );
		$secs    = $seconds % 60;
		if ( $minutes < 60 ) {
			return $minutes . 'm ' . $secs . 's';
		}
		$hours = (int) floor( $minutes / 60 );
		$mins  = $minutes % 60;
		return $hours . 'h ' . $mins . 'm';
	}

	/**
	 * Log a message (delegates to LogManager)
	 *
	 * @param string $job_id  Job ID.
	 * @param string $level   Log level (info, warning, error, critical).
	 * @param string $message Log message.
	 * @return void
	 */
	public function log( string $job_id, string $level, string $message ): void {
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
		// Short-circuit when backup is complete.
		if ( 'complete' === ( $this->status['phase'] ?? '' ) ) {
			return 100.0;
		}

		// Weights are set after init_for_job in BackupEngine; until then keep existing progress so the dashboard
		// does not show 0% when status is read right after a resumption starts.
		if ( empty( $this->phase_weights ) ) {
			return (float) ( $this->status['progress'] ?? 0 );
		}

		$completed = $this->status['completed_phases'] ?? [];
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
		$smoothed = (float) ( $this->status['bytes_per_second_smoothed'] ?? 0 );
		$bps      = $smoothed > 0 ? $smoothed : ( (float) ( $this->status['bytes_per_second'] ?? 0 ) );
		if ( $bps <= 0 ) {
			return null;
		}
		$remaining         = ( $this->status['bytes_total'] ?? 0 ) - ( $this->status['bytes_processed'] ?? 0 );
		$remaining_seconds = (int) ceil( $remaining / $bps );
		if ( $remaining_seconds > self::ETA_MAX_REMAINING_SECONDS ) {
			$remaining_seconds = self::ETA_MAX_REMAINING_SECONDS;
		}
		return $remaining_seconds;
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
		$this->status['progress']             = $this->calculate_overall_progress();
		$this->status['remaining_time']       = $this->estimate_completion_time();
		$this->status['estimated_completion'] = $this->status['remaining_time']
			? \time() + $this->status['remaining_time']
			: null;
		$this->status['elapsed_time']         = \time() - ( $this->status['start_time'] ?? \time() );
		$this->status['last_updated']         = \time();

		// Throttle DB writes to at most once per second (PERF-NF-003).
		$now = \microtime( true );
		if ( ! $force && ( $now - $this->last_persist_time ) < 1.0 ) {
			return;
		}

		OptionPersistence::persist_with_retry( 'backupridge_status_' . $this->job_id, $this->status, false );
		$this->last_persist_time = $now;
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
