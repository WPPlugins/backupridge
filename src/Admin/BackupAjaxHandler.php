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
		\add_action( 'wp_ajax_backupridge_retry_offsite_upload', [ $this, 'handle_retry_offsite_upload' ] );
		\add_action( 'wp_ajax_backupridge_resume_backup', [ $this, 'handle_resume_backup' ] );
		\add_action( 'wp_ajax_nopriv_backupridge_resume_backup', [ $this, 'handle_resume_backup' ] );
		\add_action( 'wp_ajax_' . \BackupRidge\Storage\ParallelUploadCoordinator::WORKER_ACTION, [ $this, 'handle_upload_worker' ] );
		\add_action( 'wp_ajax_nopriv_' . \BackupRidge\Storage\ParallelUploadCoordinator::WORKER_ACTION, [ $this, 'handle_upload_worker' ] );
	}

	/**
	 * Read the parameters of a token-authorised nopriv self-call.
	 *
	 * Shared by the two self-call endpoints (resumption and the #272 upload worker). Both are
	 * dispatched by the plugin itself, not by a logged-in user, so they carry the job's resume
	 * token instead of a nonce — see {@see self::is_resume_request_authorized()}, which every
	 * caller must run before acting on anything returned here.
	 *
	 * Reading each superglobal exactly once (rather than field by field in each handler) keeps
	 * this pattern to two reviewer-visible "no nonce" findings for the whole class instead of one
	 * per field per handler.
	 *
	 * @since 1.33.0
	 *
	 * @return array{job_id: string, resumption: int, destination: string, nonce: string, token: string} Sanitised parameters.
	 */
	private function read_self_call_request(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Token-authorised self-call; is_resume_request_authorized() validates before any action.
		$post = (array) \wp_unslash( $_POST );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token-authorised self-call; is_resume_request_authorized() validates before any action.
		$get = (array) \wp_unslash( $_GET );

		// POST wins over GET, matching how these endpoints have always read their parameters.
		$params = \array_merge( $get, $post );

		return [
			'job_id'      => \sanitize_text_field( (string) ( $params['job_id'] ?? '' ) ),
			'resumption'  => \absint( $params['resumption'] ?? 0 ),
			'destination' => \sanitize_text_field( (string) ( $params['destination'] ?? '' ) ),
			'nonce'       => \sanitize_text_field( (string) ( $params['security'] ?? '' ) ),
			'token'       => \sanitize_text_field( (string) ( $params['token'] ?? '' ) ),
		];
	}

	/**
	 * Handle a parallel upload worker request (#272).
	 *
	 * Authorised exactly like a resumption self-call — the job's resume token — and, like it,
	 * responds and closes the connection before doing any work so the dispatching request is not
	 * held open. One destination per request; the worker itself decides whether it may run.
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	public function handle_upload_worker(): void {
		$request     = $this->read_self_call_request();
		$job_id      = $request['job_id'];
		$destination = $request['destination'];

		if ( '' === $job_id || '' === $destination ) {
			\status_header( 400 );
			exit;
		}

		if ( ! $this->is_resume_request_authorized( $job_id, $request['nonce'], $request['token'] ) ) {
			\status_header( 403 );
			exit;
		}

		\ignore_user_abort( true );
		if ( \function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional: the worker runs in this process after the response is flushed.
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

		\BackupRidge\Storage\UploadWorker::create()?->run( $job_id, $destination );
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

		$start_time               = isset( $status['start_time'] ) ? (int) $status['start_time'] : 0;
		$elapsed_time              = $start_time > 0 ? \time() - $start_time : (int) ( $status['elapsed_time'] ?? 0 );
		$bytes_processed           = (int) ( $status['bytes_processed'] ?? 0 );
		$bytes_total               = (int) ( $status['bytes_total'] ?? 0 );
		$rolling_bytes_per_minute  = (float) ( $status['rolling_bytes_per_minute'] ?? 0.0 );
		if ( 'upload' === $current_phase && $rolling_bytes_per_minute > 0 ) {
			// During upload, bytes_processed/elapsed_time is the source-archiving average from
			// the earlier files phase (only FileBackup writes that counter) diluted by however
			// long the transfer has taken — the opposite of upload throughput (#1067). The
			// rolling window already sampled from real part-upload timings (#804) is what the
			// "Speed" field should show instead.
			$bytes_per_second = $rolling_bytes_per_minute / 60;
		} else {
			$bytes_per_second = ( $elapsed_time > 0 && $bytes_processed > 0 )
				? $bytes_processed / $elapsed_time
				: (float) ( $status['bytes_per_second'] ?? 0 );
		}

		// StatusManager::estimate_completion_time() (#1078) is already the single source
		// for remaining_time: it is phase-aware (upload routes through the evidence-guarded
		// rolling projection instead of the frozen files-phase byte counters) and applies the
		// same evidence/cap guards this used to re-derive here. Recomputing from
		// bytes_total/bytes_processed was dead weight -- that condition is false for the
		// ends), the one phase where remaining_time is reliably null (#1081).
		$remaining_time = $status['remaining_time'] ?? null;
		if ( 'complete' === $current_phase ) {
			$remaining_time = 0;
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
			'database_embed'          => 'files' === $current_phase && 'running' === $job['status'] ? ( $status['database_embed'] ?? null ) : null,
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
			'rolling_bytes_per_minute' => $rolling_bytes_per_minute,
			'rolling_eta_seconds'      => $status['rolling_eta_seconds'] ?? null,
			'degradation_detected'     => (bool) ( $status['degradation_detected'] ?? false ),
			'health_advisory'          => $status['health_advisory'] ?? null,
		];
		if ( isset( $status['session_items_processed'], $status['session_items_total'] ) ) {
			$response['session_items_processed'] = (int) $status['session_items_processed'];
			$response['session_items_total']     = (int) $status['session_items_total'];
		}
		// Phase-scoped Uploaded row (#1068): cumulative bytes/parts across every part and
		// destination in the upload phase, populated by update_upload_progress() (#1064).
		// Only present once the upload phase has started reporting -- absent before that, so
		// the JS can tell "no upload phase yet" apart from "0 of N so far".
		if ( isset( $status['upload_bytes_total'] ) ) {
			$response['upload_bytes_done']  = (int) ( $status['upload_bytes_done'] ?? 0 );
			$response['upload_bytes_total'] = (int) $status['upload_bytes_total'];
			$response['upload_parts_done']  = (int) ( $status['upload_parts_done'] ?? 0 );
			$response['upload_parts_total'] = (int) $status['upload_parts_total'];
		}
		// Per-destination upload breakdown (#1082): additive alongside the fields above --
		// absent until StorageManager's first archive_started/completed call of the upload
		// phase has reported at least one destination, so the JS can fall back to the single
		// flattened row when this key is missing (older status options mid-resumption, or a
		// single-destination job where the breakdown is redundant).
		if ( isset( $status['upload_destinations_total'] ) && (int) $status['upload_destinations_total'] > 0 ) {
			$response['upload_destinations_total'] = (int) $status['upload_destinations_total'];
			$response['upload_destinations_done']  = (int) ( $status['upload_destinations_done'] ?? 0 );
			$response['upload_destinations']       = array_values( (array) ( $status['upload_destinations'] ?? [] ) );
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
		// Failed upload destinations (#597), so a complete_with_warnings run can say which
		// destination missed out instead of reporting a clean success. Keyed by label, not
		// provider id — a UUID tells the site owner nothing.
		$upload_failures = $job['upload_failures'] ?? $status['upload_failures'] ?? [];
		if ( \is_array( $upload_failures ) && ! empty( $upload_failures ) ) {
			$providers                   = $job['settings_snapshot']['storage_providers'] ?? [];
			$response['upload_failures'] = \BackupRidge\Storage\StorageManager::describe_upload_failures(
				$upload_failures,
				\is_array( $providers ) ? $providers : []
			);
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

		$provider_map     = \BackupRidge\Storage\StorageManager::get_provider_map();
		$allowed_types    = array_keys( $provider_map );
		$settings         = $this->settings_manager->get_all();
		$providers        = isset( $settings['storage_providers'] ) && is_array( $settings['storage_providers'] ) ? $settings['storage_providers'] : [];
		$skipped_warnings = [];
		$usable_selected  = [];
		foreach ( $destinations as $dest_id ) {
			if ( '' === $dest_id ) {
				continue;
			}
			if ( 'local' === $dest_id ) {
				$usable_selected[] = $dest_id;
				continue;
			}
			$provider = $providers[ $dest_id ] ?? null;
			$type     = is_array( $provider ) && isset( $provider['type'] ) ? $provider['type'] : '';
			if ( '' === $type || ! \in_array( $type, $allowed_types, true ) ) {
				// destination with a warning instead of refusing the whole job; refused below only
				// when no usable destination remains (#1389, #1377).
				$provider_name      = is_array( $provider ) && isset( $provider['name'] ) ? (string) $provider['name'] : $dest_id;
				$skipped_warnings[] = sprintf(
					/* translators: 1: storage destination name, 2: reason */
					\__( 'Skipped destination "%1$s": %2$s', 'backupridge' ),
					$provider_name,
					\BackupRidge\Storage\StorageManager::get_invalid_provider_type_message( (string) $type )
				);
				continue;
			}
			$usable_selected[] = $dest_id;
			$dest_status       = is_array( $provider ) ? ( $provider['status'] ?? '' ) : '';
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

		if ( ! empty( $skipped_warnings ) ) {
			if ( empty( $usable_selected ) ) {
				$this->send_error(
					\__( 'The storage provider type for this destination is not supported. Please remove it or reconfigure.', 'backupridge' ),
					403
				);
				return;
			}
			$destinations = $usable_selected;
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
		}
		if ( 'queued' === $result['action'] ) {
			$job      = $result['job'];
			$position = $job_queue_manager->get_queue_position( $job['id'] );
			$this->send_success(
				[
					'job_id'         => $job['id'],
					'status'         => 'queued',
					'queue_position' => $position,
					'warnings'       => $skipped_warnings,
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
		$response = \wp_json_encode( [ 'success' => true, 'data' => [ 'job_id' => $job['id'], 'warnings' => $skipped_warnings ] ] );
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
	 * Resumes the same failed job from its last checkpoint (no new job).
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

		// Continue resumes the same job from its checkpoint, so it needs the working files that
		// checkpoint points at. An abort is terminal — TaskManager::VALID_TRANSITIONS has no exit
		// from 'aborted', and handle_abort() deletes the job's temp directory on the way out
		// (#605) — so there is nothing left to continue from. Retry, which starts a fresh job, is
		// the path for a stopped backup (#637).
		$status = $job['status'] ?? '';
		if ( 'failed' !== $status ) {
			$this->send_error( \__( 'Only failed backups can be continued; use Retry to start a new backup.', 'backupridge' ), 400 );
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
				if ( ! $this->transition_status_or_conflict( $job_id, 'queued' ) ) {
					return;
				}
				$this->task_manager->update_job( $job_id, [ 'queued_at' => \time() ] );
				$position = $this->job_queue_manager->get_queue_position( $job_id );
				$this->send_success( [ 'job_id' => $job_id, 'status' => 'queued', 'queue_position' => $position ] );
				return;
			}
		}

		if ( ! $this->transition_status_or_conflict( $job_id, 'running' ) ) {
			return;
		}

		$resumption_count = (int) ( $job['resumption_count'] ?? 0 );
		\wp_schedule_single_event( \time(), 'backupridge_backup_resume', [ $job_id, $resumption_count ] );

		\wp_send_json_success( [ 'job_id' => $job_id ] );
	}

	/**
	 * Handle retry_offsite_upload AJAX request (#600).
	 *
	 * Pushes an existing backup to the destinations that failed, without re-running the backup.
	 * The archive parts are already on disk, complete and verified; the only thing that failed
	 * was the transfer, and before this the only way to get a second attempt was to spend
	 * another several hours rebuilding the same archive.
	 *
	 * Rather than uploading inline -- which would hand a multi-gigabyte transfer to a single
	 * admin-ajax request and its execution limit -- this re-enters the job's own upload phase
	 * through the resumption machinery: the upload and finalize phases are un-completed, the
	 * destinations that already succeeded are seeded as done so they are skipped rather than
	 * re-sent, and the job is handed back to the scheduler.
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	public function handle_retry_offsite_upload(): void {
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

		$status = (string) ( $job['status'] ?? '' );
		if ( ! \in_array( $status, [ 'complete_with_warnings', 'failed' ], true ) ) {
			$this->send_error( \__( 'This backup has no failed destination to retry.', 'backupridge' ), 400 );
			return;
		}

		$failures = $job['upload_failures'] ?? [];
		if ( ! \is_array( $failures ) || empty( $failures ) ) {
			$this->send_error( \__( 'This backup has no failed destination to retry.', 'backupridge' ), 400 );
			return;
		}

		// The whole point of this path is that the parts are still on disk. Without every one of
		// them the upload phase would produce a partial set at the destination, which is worse
		// than no copy at all because it looks like one.
		$archives = \array_values( \array_filter( (array) ( $job['archives'] ?? [] ), 'is_string' ) );
		if ( empty( $archives ) ) {
			$this->send_error( \__( 'The local archive parts for this backup are no longer available.', 'backupridge' ), 409 );
			return;
		}
		foreach ( $archives as $archive_path ) {
			if ( ! \file_exists( $archive_path ) ) {
				$this->send_error( \__( 'The local archive parts for this backup are no longer available.', 'backupridge' ), 409 );
				return;
			}
		}

		if ( null !== $this->job_queue_manager ) {
			$active = $this->job_queue_manager->get_active_job_count();
			$max    = $this->job_queue_manager->get_max_concurrent();
			if ( $active >= $max ) {
				if ( ! $this->transition_status_or_conflict( $job_id, 'queued' ) ) {
					return;
				}
				$this->task_manager->update_job( $job_id, [ 'queued_at' => \time() ] );
				$this->send_success(
					[
						'job_id'         => $job_id,
						'status'         => 'queued',
						'queue_position' => $this->job_queue_manager->get_queue_position( $job_id ),
					]
				);
				return;
			}
		}

		// Seed the destinations that already landed as complete so upload_all()'s "already
		// done" early-exit skips them and only the failed ones are transferred again. Every
		// other upload_state key (in-flight multipart checkpoints, terminal failed_* markers,
		// the rounds_* retry budget) is dropped so this run starts from a clean slate.
		$seed_state = [];
		foreach ( \array_keys( (array) ( $job['remote_archives'] ?? [] ) ) as $done_provider ) {
			if ( \is_string( $done_provider ) && ! isset( $failures[ $done_provider ] ) ) {
				$seed_state[ 'completed_' . $done_provider ] = $archives;
			}
		}
		if ( empty( $seed_state ) ) {
			\delete_option( 'backupridge_upload_state_' . $job_id );
		} else {
			\update_option( 'backupridge_upload_state_' . $job_id, $seed_state, false );
		}

		// Un-complete upload and finalize so execute() runs them again. Everything before
		// them stays done: the archive is built and is not rebuilt.
		$completed_phases = \array_values(
			\array_filter(
				(array) ( $job['completed_phases'] ?? [] ),
				static function ( $phase ): bool {
					return ! \in_array( $phase, [ 'upload', 'finalize' ], true );
				}
			)
		);
		$this->task_manager->update_job(
			$job_id,
			[
				'completed_phases' => $completed_phases,
				'upload_failures'  => [],
				'current_phase'    => 'upload',
			]
		);

		if ( ! $this->transition_status_or_conflict( $job_id, 'running' ) ) {
			return;
		}

		$resumption_count = (int) ( $job['resumption_count'] ?? 0 );
		\wp_schedule_single_event( \time(), 'backupridge_backup_resume', [ $job_id, $resumption_count ] );

		$this->send_success(
			[
				'job_id'       => $job_id,
				'status'       => 'running',
				'destinations' => \array_keys( $failures ),
				'message'      => \__( 'Offsite upload restarted for the destinations that failed.', 'backupridge' ),
			]
		);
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
		$request    = $this->read_self_call_request();
		$job_id     = $request['job_id'];
		$resumption = $request['resumption'];

		if ( empty( $job_id ) ) {
			\status_header( 400 );
			exit;
		}

		if ( ! $this->is_resume_request_authorized( $job_id, $request['nonce'], $request['token'] ) ) {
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
