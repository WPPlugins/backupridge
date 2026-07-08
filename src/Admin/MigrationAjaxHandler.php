<?php
/**
 * AJAX handler for migration UI operations
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Migration\MigrationKeyManager;
use BackupRidge\Migration\HandshakeValidator;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() at the top of every handler.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in handlers.

/**
 * Registers and handles wp_ajax_backupridge_migration_* actions.
 *
 * @since 1.25.0
 */
class MigrationAjaxHandler {

	/**
	 * Register AJAX action hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_generate_migration_key', [ $this, 'handle_generate_migration_key' ] );
		\add_action( 'wp_ajax_backupridge_get_migration_key_info', [ $this, 'handle_get_migration_key_info' ] );
		\add_action( 'wp_ajax_backupridge_run_preflight_check', [ $this, 'handle_run_preflight_check' ] );
		\add_action( 'wp_ajax_backupridge_list_migration_history', [ $this, 'handle_list_migration_history' ] );
		\add_action( 'wp_ajax_backupridge_delete_migration_history_entry', [ $this, 'handle_delete_migration_history_entry' ] );
		\add_action( 'wp_ajax_backupridge_start_migration', [ $this, 'handle_start_migration' ] );
		\add_action( 'wp_ajax_backupridge_push_preflight', [ $this, 'handle_push_preflight' ] );
		\add_action( 'wp_ajax_backupridge_get_migration_status', [ $this, 'handle_get_migration_status' ] );
		\add_action( 'wp_ajax_backupridge_cancel_migration', [ $this, 'handle_cancel_migration' ] );
	}

	// -------------------------------------------------------------------------
	// Handlers
	// -------------------------------------------------------------------------

	/**
	 * Generate (or regenerate) a migration key.
	 *
	 * @return void
	 */
	public function handle_generate_migration_key(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );

		$key = MigrationKeyManager::generate();

		$this->send_success(
			[
				'key'    => $key,
				'expiry' => MigrationKeyManager::get_expiry(),
			]
		);
	}

	/**
	 * Return info about the active migration key (status + expiry, NOT the key itself).
	 *
	 * @return void
	 */
	public function handle_get_migration_key_info(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );

		$this->send_success(
			[
				'has_key' => MigrationKeyManager::has_active_key(),
				'expiry'  => MigrationKeyManager::get_expiry(),
			]
		);
	}

	/**
	 * Run destination-side pre-flight checks and return results.
	 *
	 * @return void
	 */
	public function handle_run_preflight_check(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );

		$estimated_size = isset( $_POST['estimated_size_bytes'] )
			? (int) \sanitize_text_field( wp_unslash( $_POST['estimated_size_bytes'] ) )
			: 0;

		$checks = HandshakeValidator::check_destination(
			[
				'estimated_size_bytes' => $estimated_size,
			]
		);

		$this->send_success(
			[
				'checks'   => $checks,
				'has_fail' => HandshakeValidator::has_blocking_failures( $checks ),
			]
		);
	}

	/**
	 * Return migration history log.
	 *
	 * @return void
	 */
	public function handle_list_migration_history(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );

		$log   = (array) \get_option( 'backupridge_migration_log', [] );
		$limit = 5;
		$log = array_slice( array_reverse( $log ), 0, $limit );

		$this->send_success( [ 'log' => $log ] );
	}

	/**
	 * Delete a single migration history entry by migration_id.
	 *
	 * @return void
	 */
	public function handle_delete_migration_history_entry(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );

		$migration_id = isset( $_POST['migration_id'] )
			? \sanitize_text_field( wp_unslash( $_POST['migration_id'] ) )
			: '';

		if ( '' === $migration_id ) {
			$this->send_error( 'migration_id required', 400 );
		}

		$log = (array) \get_option( 'backupridge_migration_log', [] );
		$log = array_values(
			array_filter(
				$log,
				static function ( $entry ) use ( $migration_id ) {
					return ( (array) $entry )['migration_id'] !== $migration_id;
				}
			)
		);
		\update_option( 'backupridge_migration_log', $log, false );

		$this->send_success( [] );
	}

	/**
	 * Start a Pro push migration job.
	 *
	 * existing restore AJAX actions after upload); this starts the Pro
	 *
	 * @return void
	 */
	public function handle_start_migration(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );


		$this->send_error( \__( 'Push migration requires BackupRidge Pro.', 'backupridge' ), 403 );
	}

	/**
	 * Run a destination preflight check for the push wizard's Connect step.
	 *
	 * Performs a probe handshake against the destination without persisting a
	 * job there, so the wizard can show preflight results before starting.
	 *
	 * @return void
	 */
	public function handle_push_preflight(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );


		$this->send_error( \__( 'Push migration requires BackupRidge Pro.', 'backupridge' ), 403 );
	}

	/**
	 * Return current migration job status.
	 *
	 * @return void
	 */
	public function handle_get_migration_status(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );

		$migration_id = isset( $_POST['migration_id'] )
			? \sanitize_text_field( wp_unslash( $_POST['migration_id'] ) )
			: '';

		if ( '' === $migration_id ) {
			$this->send_error( 'migration_id required', 400 );
		}

		$status = \get_option( 'backupridge_migration_status_' . $migration_id, null );
		if ( null === $status ) {
			$this->send_error( 'Migration not found.', 404 );
		}

		$status = (array) $status;
		unset( $status['migration_key'] );


		$this->send_success( $status );
	}

	/**
	 * Cancel a migration job.
	 *
	 * @return void
	 */
	public function handle_cancel_migration(): void {
		\backupridge_verify_migration_request( 'backupridge_migration_nonce' );

		$migration_id = isset( $_POST['migration_id'] )
			? \sanitize_text_field( wp_unslash( $_POST['migration_id'] ) )
			: '';

		if ( '' === $migration_id ) {
			$this->send_error( 'migration_id required', 400 );
		}


		\delete_option( 'backupridge_migration_job_' . $migration_id );
		\delete_option( 'backupridge_migration_status_' . $migration_id );

		$this->send_success( [] );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Send a successful JSON response and exit.
	 *
	 * @param array<string,mixed> $data Response data.
	 */
	private function send_success( array $data ): void {
		\wp_send_json_success( $data );
	}

	/**
	 * Send an error JSON response and exit.
	 *
	 * @param string $message Error message.
	 * @param int    $status  HTTP status code.
	 */
	private function send_error( string $message, int $status = 400 ): void {
		\wp_send_json_error( [ 'message' => $message ], $status );
	}
}
