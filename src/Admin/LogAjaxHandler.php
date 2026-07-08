<?php
/**
 * AJAX handlers for log viewer endpoints.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized in handler methods after verification.

/**
 * Handles AJAX requests for log viewer: get, list, delete.
 *
 * @since 1.27.0
 */
class LogAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for log endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_get_log', [ $this, 'handle_get_log' ] );
		\add_action( 'wp_ajax_backupridge_list_logs', [ $this, 'handle_list_logs' ] );
		\add_action( 'wp_ajax_backupridge_delete_log', [ $this, 'handle_delete_log' ] );
	}

	/**
	 * Handle get_log AJAX request.
	 *
	 * Returns log content for a job, or streams it as a plain-text download.
	 *
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_get_log(): void {
		\backupridge_verify_ajax_request();

		// Frontend sends via POST; accept both GET and POST.
		$job_id   = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? $_GET['job_id'] ?? '' ) );
		$download = ! empty( $_POST['download'] ?? $_GET['download'] ?? '' );

		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		if ( ! $this->log_manager->validate_job_id( $job_id ) ) {
			$this->send_error( \__( 'Invalid job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$log_content = $this->log_manager->get_log_contents( $job_id );

		if ( $download ) {
			$job              = $this->task_manager->get_job( $job_id );
			$name             = ( \is_array( $job ) && ! empty( $job['backup_name'] ) ) ? (string) $job['backup_name'] : $job_id;
			$filename         = 'backup-log-' . $name . '.txt';
			$log_content_safe = \wp_strip_all_tags( $log_content );
			\header( 'Content-Type: text/plain; charset=utf-8' );
			\header( 'Content-Disposition: attachment; filename="' . \esc_attr( $filename ) . '"' );
			\header( 'Content-Length: ' . (string) \strlen( $log_content_safe ) );
			\header( 'Cache-Control: no-cache, must-revalidate' );
			\header( 'Referrer-Policy: no-referrer' );
			\header( 'X-Robots-Tag: noindex, nofollow' );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text download (Content-Disposition: attachment + Content-Type: text/plain); wp_strip_all_tags() already applied above.
			echo $log_content_safe;
			$this->exit_after_raw_response();
		}

		$this->send_success( [ 'log' => $log_content ] );
	}

	/**
	 * Handle list_logs AJAX request.
	 *
	 * Returns the current list of log files for AJAX refresh.
	 *
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_list_logs(): void {
		\backupridge_verify_ajax_request();

		$this->send_success( [ 'logFiles' => $this->log_manager->list_log_files() ] );
	}

	/**
	 * Delete a log file by list identifier (log stem / job id).
	 *
	 * @since 1.22.0
	 *
	 * @return void
	 */
	public function handle_delete_log(): void {
		\backupridge_verify_ajax_request();

		$log_id = \sanitize_text_field( \wp_unslash( $_POST['log_id'] ?? '' ) );
		if ( '' === $log_id || ! $this->log_manager->validate_job_id( $log_id ) ) {
			$this->send_error( \__( 'Invalid log file identifier.', 'backupridge' ), 400 );
			return;
		}

		if ( ! $this->log_manager->delete_log_file( $log_id ) ) {
			$this->send_error( \__( 'Could not delete log file.', 'backupridge' ), 404 );
			return;
		}

		$this->send_success(
			[
				'message'  => \__( 'Log file deleted.', 'backupridge' ),
				'logFiles' => $this->log_manager->list_log_files(),
			]
		);
	}
}
