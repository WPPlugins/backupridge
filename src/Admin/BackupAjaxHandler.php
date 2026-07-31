<?php
/**
 * AJAX handlers for backup job control endpoints.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Progress\StatusManager;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized in handler methods after verification.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Stream I/O in handlers requires direct file ops.
// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used intentionally for long-running backup operations.

/**
 * Handles AJAX requests for backup job lifecycle:
 * get_status, start, stop, continue, retry, resume.
 *
 * @since 1.27.0
 */
class BackupAjaxHandler extends AjaxHandler {

	/**
	 * Seconds to wait before cron fallback runs when the self-call does not start the backup.
	 *
	 * Zero so the fallback is immediate when loopback is disabled (e.g. Docker).
	 */
	private const DISPATCH_CRON_FALLBACK_DELAY = 0;

	/**
	 * Register wp_ajax hooks for backup control endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_get_status', [ $this, 'handle_get_status' ] );
		\add_action( 'wp_ajax_backupridge_start_backup', [ $this, 'handle_start_backup' ] );
		\add_action( 'wp_ajax_backupridge_stop_backup', [ $this, 'handle_stop_backup' ] );
		\add_action( 'wp_ajax_backupridge_retry_backup', [ $this, 'handle_retry_backup' ] );
		\add_action( 'wp_ajax_backupridge_continue_backup', [ $this, 'handle_continue_backup' ] );
		\add_action( 'wp_ajax_backupridge_resume_backup', [ $this, 'handle_resume_backup' ] );
		\add_action( 'wp_ajax_nopriv_backupridge_resume_backup', [ $this, 'handle_resume_backup' ] );
	}

	/**
	 * Handle get_status AJAX request.
	 *
	 *
	 * @return void
	 */
	public function handle_get_status(): void {
		\backupridge_verify_ajax_request();

		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? $_GET['job_id'] ?? '' ) );

		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$job    = $this->task_manager->get_job( $job_id );
		$status = \get_option( 'backupridge_status_' . $job_id, [] );

		if ( ! $job ) {
			$this->send_error( \__( 'Job not found.', 'backupridge' ), 404 );
			return;
		}

		if ( \in_array( $job['status'] ?? '', [ 'running', 'pending' ], true ) ) {
			$job = $this->reconcile_stale_job_if_needed( $job );
		}

		$log_content = $this->log_manager->get_log_contents( $job_id );
		$log_lines   = array_filter( explode( "\n", $log_content ) );
		$log_entries = [];
		foreach ( array_slice( $log_lines, -50 ) as $line ) {
			if ( \preg_match( '/^\[([^\]]+)\]\s*\[([^\]]+)\]\s*(.*)$/s', trim( $line ), $m ) ) {
				$log_entries[] = [
					'timestamp' => $m[1],
					'level'     => $m[2],
					'message'   => $m[3],
				];
			} else {
				$log_entries[] = [
					'timestamp' => \gmdate( 'c' ),
					'level'     => 'INFO',
					'message'   => $line,
				];
			}
		}

		$phases_ordered = [ 'init', 'db', 'files', 'archive', 'upload', 'finalize' ];
		$job_status_val = $job['status'] ?? '';
		if ( 'complete' === $job_status_val || 'complete_with_warnings' === $job_status_val || 'complete' === ( $status['phase'] ?? '' ) ) {
			$current_phase = 'complete';
		} else {
			$completed     = $job['completed_phases'] ?? $status['completed_phases'] ?? [];
			$idx_from_done = 0;
			foreach ( $phases_ordered as $i => $p ) {
				if ( ! in_array( $p, $completed, true ) ) {
					$idx_from_done = $i;
					break;
				}
				$idx_from_done = $i + 1;
			}
			$phase_from_status = $status['phase'] ?? $job['current_phase'] ?? 'init';
			$idx_from_status   = array_search( $phase_from_status, $phases_ordered, true );
			$idx_from_status   = ( false !== $idx_from_status ) ? $idx_from_status : 0;
			$idx               = max( $idx_from_done, $idx_from_status );
			$idx               = min( $idx, count( $phases_ordered ) - 1 );
			$current_phase     = $phases_ordered[ $idx ];
		}

		$items_processed = $status['items_processed'] ?? 0;
		$items_total     = $status['items_total'] ?? 0;
		if ( isset( $status['session_items_processed'], $status['session_items_total'] ) ) {
			$session_total = (int) $status['session_items_total'];
			if ( 'complete' === $current_phase || ( $session_total > 0 && $items_total < $session_total ) ) {
				$items_processed = (int) $status['session_items_processed'];
				$items_total     = $session_total;
			}
		}

		$size_bytes    = null;
		$archive_count = null;
		if ( 'complete' === $current_phase ) {
			$archives = $job['archives'] ?? [];
			if ( empty( $archives ) && ! empty( $job['archive_path'] ) && \is_string( $job['archive_path'] ) ) {
				$archives = [ $job['archive_path'] ];
			}
			$archives      = \array_values( \array_unique( \array_filter( $archives, 'is_string' ) ) );
			$size_bytes    = 0;
			$archive_count = 0;
			foreach ( $archives as $path ) {
				if ( \is_string( $path ) && \file_exists( $path ) ) {
					$size_bytes += (int) \filesize( $path );
					++$archive_count;
				}
			}
			if ( 0 === $size_bytes && isset( $job['archive_total_bytes'] ) && (int) $job['archive_total_bytes'] > 0 ) {
				$size_bytes = (int) $job['archive_total_bytes'];
			}
		}

		$start_time       = isset( $status['start_time'] ) ? (int) $status['start_time'] : 0;
		$elapsed_time     = $start_time > 0 ? \time() - $start_time : (int) ( $status['elapsed_time'] ?? 0 );
		$bytes_processed  = (int) ( $status['bytes_processed'] ?? 0 );
		$bytes_total      = (int) ( $status['bytes_total'] ?? 0 );
		$bytes_per_second = ( $elapsed_time > 0 && $bytes_processed > 0 )
			? $bytes_processed / $elapsed_time
			: (float) ( $status['bytes_per_second'] ?? 0 );

		$remaining_time = $status['remaining_time'] ?? null;
		if ( 'complete' === $current_phase ) {
			$remaining_time = 0;
		} elseif ( null === $remaining_time && $elapsed_time >= StatusManager::ETA_MIN_ELAPSED_SECONDS && $bytes_per_second > 0 && $bytes_total > $bytes_processed ) {
			$remaining_time = (int) \ceil( ( $bytes_total - $bytes_processed ) / $bytes_per_second );
			$remaining_time = min( $remaining_time, StatusManager::ETA_MAX_REMAINING_SECONDS );
		}

		$response = [
			'job_id'                  => $job['id'],
			'status'                  => $job['status'],
			'type'                    => $job['type'] ?? 'manual',
			'created_at'              => $job['created_at'] ?? '',
			'current_phase'           => $current_phase,
			'completed_phases'        => $job['completed_phases'] ?? $status['completed_phases'] ?? [],
			'overall_progress'        => $status['progress'] ?? 0,
			'phase_progress'          => $status['phase_progress'] ?? 0,
			'current_item'            => $status['current_item'] ?? '',
			'current_component'       => $status['current_component'] ?? '',
			'last_updated'            => isset( $status['last_updated'] ) ? (int) $status['last_updated'] : null,
			'items_processed'         => $items_processed,
			'items_total'             => $items_total,
			'bytes_processed'         => $bytes_processed,
			'bytes_total'             => $bytes_total,
			'bytes_per_second'        => $bytes_per_second,
			'elapsed_time'            => $elapsed_time,
			'remaining_time'          => $remaining_time,
			'resumption_count'        => $job['resumption_count'] ?? 0,
			'max_resumption_attempts' => (int) ( ( $job['settings_snapshot']['resume_max_attempts'] ?? null ) ?? \get_option( 'backupridge_settings', [] )['resume_max_attempts'] ?? \BackupRidge\Admin\SettingsManager::get_defaults()['resume_max_attempts'] ),
			'log'                     => $log_entries,
			'error_message'           => $job['error_message'] ?? $status['error_message'] ?? null,
			// Backup health advisor (#522): rolling throughput, projected ETA, and
			// sustained-degradation/advisory flags so the status UI can show an ETA and
			// surface an early warning next to the progress bar.
			'rolling_files_per_minute' => (float) ( $status['rolling_files_per_minute'] ?? 0.0 ),
			'rolling_bytes_per_minute' => (float) ( $status['rolling_bytes_per_minute'] ?? 0.0 ),
			'rolling_eta_seconds'      => $status['rolling_eta_seconds'] ?? null,
			'degradation_detected'     => (bool) ( $status['degradation_detected'] ?? false ),
			'health_advisory'          => $status['health_advisory'] ?? null,
		];
		if ( isset( $status['session_items_processed'], $status['session_items_total'] ) ) {
			$response['session_items_processed'] = (int) $status['session_items_processed'];
			$response['session_items_total']     = (int) $status['session_items_total'];
		}
		if ( null !== $size_bytes ) {
			$response['size_bytes'] = $size_bytes;
		}
		if ( 'queued' === ( $job['status'] ?? '' ) && null !== $this->job_queue_manager ) {
			$response['queue_position']  = $this->job_queue_manager->get_queue_position( $job_id );
			$scheduled_for               = isset( $job['scheduled_for'] ) ? (int) $job['scheduled_for'] : 0;
			$response['scheduled_for']   = $scheduled_for > 0 ? $scheduled_for : null;
			$response['overdue_seconds'] = $scheduled_for > 0 && $scheduled_for < \time() ? \time() - $scheduled_for : 0;
		}
		if ( null !== $archive_count ) {
			$response['archive_count'] = $archive_count;
		}

		$this->send_success( $response );
	}

	/**
	 * Handle start_backup AJAX request.
	 *
	 *
	 * @return void
	 */
	public function handle_start_backup(): void {
		\backupridge_verify_ajax_request();

		$components_raw = \array_map( 'sanitize_text_field', (array) \wp_unslash( $_POST['components'] ?? [] ) );
		$destinations   = \array_map( 'sanitize_text_field', \wp_unslash( $_POST['destinations'] ?? [] ) );
		$note           = \sanitize_text_field( \wp_unslash( $_POST['note'] ?? '' ) );

		$provider_map  = \BackupRidge\Storage\StorageManager::get_provider_map();
		$allowed_types = array_keys( $provider_map );
		$settings      = $this->settings_manager->get_all();
		$providers     = isset( $settings['storage_providers'] ) && is_array( $settings['storage_providers'] ) ? $settings['storage_providers'] : [];
		foreach ( $destinations as $dest_id ) {
			if ( '' === $dest_id || 'local' === $dest_id ) {
				continue;
			}
			$provider = $providers[ $dest_id ] ?? null;
			$type     = is_array( $provider ) && isset( $provider['type'] ) ? $provider['type'] : '';
			if ( '' === $type || ! \in_array( $type, $allowed_types, true ) ) {
				$this->send_error(
					\__( 'The storage provider type for this destination is not supported. Please remove it or reconfigure.', 'backupridge' ),
					403
				);
				return;
			}
			$dest_status = is_array( $provider ) ? ( $provider['status'] ?? '' ) : '';
			if ( 'unavailable' === $dest_status || 'key_mismatch' === $dest_status ) {
				$provider_name = isset( $provider['name'] ) ? (string) $provider['name'] : $dest_id;
				$this->send_error(
					sprintf(
						/* translators: %s: storage provider name */
						\__( 'The storage provider "%s" is currently unavailable. Please test and re-enable it before running a backup to this destination.', 'backupridge' ),
						$provider_name
					),
					422
				);
				return;
			}
		}

		$components = [];
		foreach ( [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ] as $comp ) {
			$val                 = $components_raw[ $comp ] ?? false;
			$components[ $comp ] = (bool) \filter_var( $val, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE );
		}

		$has_selected_component = false;
		foreach ( $components as $enabled ) {
			if ( true === $enabled ) {
				$has_selected_component = true;
				break;
			}
		}
		if ( ! $has_selected_component ) {
			$this->send_error(
				\__( 'Please select at least one component to back up.', 'backupridge' ),
				400
			);
			return;
		}

		$job_data = [
			'type'                => 'manual',
			'backup_components'   => $components,
			'remote_destinations' => $destinations,
			'note'                => $note,
		];

		$job_queue_manager = $this->require_job_queue_manager( 'backupridge_start_backup' );
		if ( null === $job_queue_manager ) {
			return;
		}
		$result = $job_queue_manager->request_backup( $job_data, [ 'start_async' => false ] );
		if ( 'rejected' === $result['action'] ) {
			\wp_send_json_error(
				[
					'message'         => \__( 'An identical backup is already running or queued.', 'backupridge' ),
					'code'            => 'duplicate_backup',
					'existing_job_id' => $result['existing_job_id'] ?? null,
				],
				409
			);
			return;
		}
		if ( 'queued' === $result['action'] ) {
			$job      = $result['job'];
			$position = $job_queue_manager->get_queue_position( $job['id'] );
			$this->send_success(
				[
					'job_id'         => $job['id'],
					'status'         => 'queued',
					'queue_position' => $position,
				]
			);
			return;
		}
		$job = $result['job'];

		\ignore_user_abort( true );
		if ( \function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional: backup runs in the same process after the HTTP response is flushed; unlimited time needed.
			@\set_time_limit( 0 );
		}
		if ( ! \headers_sent() ) {
			\status_header( 200 );
			\header( 'Content-Type: application/json; charset=utf-8' );
		}

		$ob_level_before = \ob_get_level();
		while ( \ob_get_level() > $ob_level_before ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Buffer may be uncleanable in test/CLI env.
			if ( ! @\ob_end_clean() ) {
				break;
			}
		}

		// $response is wp_json_encode() output — XSS-safe.
		$response = \wp_json_encode( [ 'success' => true, 'data' => [ 'job_id' => $job['id'] ] ] );
		$length   = \strlen( $response );
		if ( ! \headers_sent() ) {
			\header( 'Content-Length: ' . $length, true );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $response is wp_json_encode() output; see comment above.
		echo $response;
		$this->close_connection();

		$this->dispatch_backup( $job['id'] );
		$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
		if ( $scheduler ) {
			$scheduler->resume_backup( $job['id'], 0 );
		}
		\wp_clear_scheduled_hook( 'backupridge_backup_resume', [ $job['id'], 0 ] );
	}

	/**
	 * Handle stop_backup AJAX request.
	 *
	 *
	 * @return void
	 */
	public function handle_stop_backup(): void {
		\backupridge_verify_ajax_request();

		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );

		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$job    = $this->task_manager->get_job( $job_id );
		$status = $job['status'] ?? '';
		if ( $job && 'queued' === $status ) {
			if ( $this->job_queue_manager && $this->job_queue_manager->cancel_queued_job( $job_id ) ) {
				$this->send_success(
					[
						'message' => \__( 'Backup removed from queue.', 'backupridge' ),
						'status'  => 'aborted',
					]
				);
				return;
			}
		}

		$this->lock_manager->create_abort_flag( $job_id );

		if ( $job && ( 'running' === $status || 'pending' === $status ) ) {
			$abort_message = \__( 'Stopped by user.', 'backupridge' );
			$this->task_manager->transition_status( $job_id, 'aborted', $abort_message );
			\BackupRidge\Core\Scheduler::clear_all_resume_events( $job_id );
			$snapshot = \get_option( 'backupridge_status_' . $job_id, [] );
			StatusManager::log_failure_summary_from_snapshot( $this->log_manager, $job_id, $abort_message, \is_array( $snapshot ) ? $snapshot : [], true );
			$this->send_success(
				[
					'message'       => \__( 'Backup stop requested.', 'backupridge' ),
					'status'        => 'aborted',
					'error_message' => $abort_message,
				]
			);
			return;
		}

		\BackupRidge\Core\Scheduler::clear_all_resume_events( $job_id );
		$this->send_success( [ 'message' => \__( 'Backup stop requested.', 'backupridge' ) ] );
	}

	/**
	 * Handle continue_backup AJAX request.
	 *
	 * Resumes the same failed/aborted job from its last checkpoint (no new job).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_continue_backup(): void {
		\backupridge_verify_ajax_request();

		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job ) {
			$this->send_error( \__( 'Job not found.', 'backupridge' ), 404 );
			return;
		}

		$status = $job['status'] ?? '';
		if ( 'failed' !== $status && 'aborted' !== $status ) {
			$this->send_error( \__( 'Only failed or aborted backups can be continued.', 'backupridge' ), 400 );
			return;
		}

		$checkpoints = \get_option( 'backupridge_checkpoints_' . $job_id, [] );
		if ( empty( $checkpoints ) || ! \is_array( $checkpoints ) ) {
			$this->send_error( \__( 'No checkpoint found; use Retry to start a new backup.', 'backupridge' ), 400 );
			return;
		}

		if ( null !== $this->job_queue_manager ) {
			$active = $this->job_queue_manager->get_active_job_count();
			$max    = $this->job_queue_manager->get_max_concurrent();
			if ( $active >= $max ) {
				$this->task_manager->transition_status( $job_id, 'queued' );
				$this->task_manager->update_job( $job_id, [ 'queued_at' => \time() ] );
				$position = $this->job_queue_manager->get_queue_position( $job_id );
				$this->send_success( [ 'job_id' => $job_id, 'status' => 'queued', 'queue_position' => $position ] );
				return;
			}
		}

		$this->task_manager->transition_status( $job_id, 'running' );

		$resumption_count = (int) ( $job['resumption_count'] ?? 0 );
		\wp_schedule_single_event( \time(), 'backupridge_backup_resume', [ $job_id, $resumption_count ] );

		\wp_send_json_success( [ 'job_id' => $job_id ] );
	}

	/**
	 * Handle retry_backup AJAX request.
	 *
	 * Creates a new job with the same configuration as a failed job.
	 *
	 * @return void
	 */
	public function handle_retry_backup(): void {
		\backupridge_verify_ajax_request();

		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job ) {
			$this->send_error( \__( 'Job not found.', 'backupridge' ), 404 );
			return;
		}

		if ( 'failed' !== ( $job['status'] ?? '' ) && 'aborted' !== ( $job['status'] ?? '' ) ) {
			$this->send_error( \__( 'Only failed or aborted backups can be retried.', 'backupridge' ), 400 );
			return;
		}

		$remote_destinations = $job['remote_destinations'] ?? [];
		$remote_destinations = \is_array( $remote_destinations ) ? $remote_destinations : [];
		if ( empty( $remote_destinations ) ) {
			$remote_destinations = [ 'local' ];
		}

		$job_data = [
			'type'                => 'manual',
			'backup_components'   => $job['backup_components'] ?? [],
			'remote_destinations' => $remote_destinations,
			'note'                => ! empty( $job['note'] ) ? $job['note'] . ' (retry)' : __( 'Retry', 'backupridge' ),
		];

		$job_queue_manager = $this->require_job_queue_manager( 'backupridge_retry_backup' );
		if ( null === $job_queue_manager ) {
			return;
		}
		$result = $job_queue_manager->request_backup( $job_data, [ 'start_async' => false ] );
		if ( 'rejected' === $result['action'] ) {
			\wp_send_json_error(
				[
					'message'         => \__( 'An identical backup is already running or queued.', 'backupridge' ),
					'code'            => 'duplicate_backup',
					'existing_job_id' => $result['existing_job_id'] ?? null,
				],
				409
			);
			return;
		}
		if ( 'queued' === $result['action'] ) {
			$new_job  = $result['job'];
			$position = $job_queue_manager->get_queue_position( $new_job['id'] );
			$this->send_success(
				[
					'job_id'         => $new_job['id'],
					'status'         => 'queued',
					'queue_position' => $position,
				]
			);
			return;
		}
		$new_job = $result['job'];

		\ignore_user_abort( true );
		if ( \function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional: retry runs in the same process after the HTTP response is flushed; unlimited time needed.
			@\set_time_limit( 0 );
		}
		if ( ! \headers_sent() ) {
			\status_header( 200 );
			\header( 'Content-Type: application/json; charset=utf-8' );
		}

		$ob_level_before = \ob_get_level();
		while ( \ob_get_level() > $ob_level_before ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Buffer may be uncleanable in test/CLI env.
			if ( ! @\ob_end_clean() ) {
				break;
			}
		}

		// $response is wp_json_encode() output — XSS-safe.
		$response = \wp_json_encode( [ 'success' => true, 'data' => [ 'job_id' => $new_job['id'] ] ] );
		$length   = \strlen( $response );
		if ( ! \headers_sent() ) {
			\header( 'Content-Length: ' . $length, true );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $response is wp_json_encode() output; see comment above.
		echo $response;
		$this->close_connection();

		$this->dispatch_backup( $new_job['id'] );
	}

	/**
	 * Handle resume_backup AJAX request.
	 *
	 * Used for async scheduled backups. Verifies nonce but allows non-authenticated requests
	 * for self-calls from scheduled backups.
	 *
	 * @return void
	 */
	public function handle_resume_backup(): void {
		$job_id     = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? $_GET['job_id'] ?? '' ) );
		$resumption = \absint( $_POST['resumption'] ?? $_GET['resumption'] ?? 0 );
		$nonce      = \sanitize_text_field( \wp_unslash( $_POST['security'] ?? $_GET['security'] ?? '' ) );
		$token      = \sanitize_text_field( \wp_unslash( $_POST['token'] ?? $_GET['token'] ?? '' ) );

		if ( empty( $job_id ) ) {
			\status_header( 400 );
			exit;
		}

		if ( ! $this->is_resume_request_authorized( $job_id, $nonce, $token ) ) {
			\status_header( 403 );
			exit;
		}

		\ignore_user_abort( true );
		if ( \function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional: resume runs in the same process after the HTTP response is flushed; unlimited time needed.
			@\set_time_limit( 0 );
		}
		if ( ! \headers_sent() ) {
			\status_header( 200 );
			\header( 'Content-Type: text/plain' );
			\header( 'Content-Length: 0' );
		}

		$ob_level_before = \ob_get_level();
		while ( \ob_get_level() > $ob_level_before ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Buffer may be uncleanable in test/CLI env.
			if ( ! @\ob_end_clean() ) {
				break;
			}
		}

		echo '';
		$this->close_connection();

		$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
		if ( $scheduler ) {
			$scheduler->resume_backup( $job_id, $resumption );
		}
	}

	/**
	 * Check whether resume-backup request is authorized by token or nonce.
	 *
	 * @since 1.23.13
	 *
	 * @param string $job_id Job id.
	 * @param string $nonce  Resume nonce from request.
	 * @param string $token  Job-scoped resume token from request.
	 * @return bool
	 */
	private function is_resume_request_authorized( string $job_id, string $nonce, string $token ): bool {
		$job          = $this->task_manager->get_job( $job_id );
		$stored_token = is_array( $job ) && isset( $job['resume_token'] ) && is_string( $job['resume_token'] ) ? $job['resume_token'] : '';
		$has_token    = '' !== $token && '' !== $stored_token;
		$token_ok     = false;

		if ( $has_token && \function_exists( 'hash_equals' ) ) {
			$token_ok = \hash_equals( $stored_token, $token );
		} elseif ( $has_token ) {
			$token_ok = ( $stored_token === $token );
		}

		if ( $token_ok ) {
			return true;
		}

		return '' !== $nonce && (bool) \wp_verify_nonce( $nonce, 'backupridge_resume_' . $job_id );
	}

	/**
	 * Dispatch backup via non-blocking self-call to backupridge_resume_backup (resumption 0).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function dispatch_backup( string $job_id ): void {
		$url = \BackupRidge\Utils\ResumptionManager::build_resume_url( $job_id, 0, false );
		\wp_remote_post(
			$url,
			[
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => false,
			]
		);
		\wp_schedule_single_event( \time() + self::DISPATCH_CRON_FALLBACK_DELAY, 'backupridge_backup_resume', [ $job_id, 0 ] );
	}
}
