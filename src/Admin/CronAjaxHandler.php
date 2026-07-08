<?php
/**
 * AJAX handlers for cron testing and management endpoints.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.

/**
 * Handles AJAX requests for cron: test, trigger, regenerate key.
 *
 * @since 1.27.0
 */
class CronAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for cron endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_test_cron', [ $this, 'handle_test_cron' ] );
		\add_action( 'wp_ajax_backupridge_trigger_cron', [ $this, 'handle_trigger_cron' ] );
		\add_action( 'wp_ajax_backupridge_regenerate_cron_api_key', [ $this, 'handle_regenerate_cron_api_key' ] );
	}

	/**
	 * Handle test_cron AJAX request.
	 *
	 * Tests WP-Cron functionality and returns diagnostic information.
	 *
	 * @return void
	 */
	public function handle_test_cron(): void {
		\backupridge_verify_ajax_request();

		$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
		if ( ! $scheduler ) {
			$this->send_error( \__( 'Scheduler not available.', 'backupridge' ), 500 );
			return;
		}

		$results = $scheduler->test_cron();
		$this->send_success( $results );
	}

	/**
	 * Handle trigger_cron AJAX request (run overdue scheduled backup now).
	 *
	 * Fires wp-cron.php so any overdue backupridge_main_backup event runs. Does not
	 * schedule a new backup when the next run is in the future.
	 *
	 * @return void
	 */
	public function handle_trigger_cron(): void {
		\backupridge_verify_ajax_request();

		$triggered = \BackupRidge\Core\Scheduler::trigger_cron_now( true );
		if ( ! $triggered ) {
			$msg = \__( 'Could not trigger WP-Cron. It may be disabled (DISABLE_WP_CRON) or the server could not reach itself (e.g. in Docker, the plugin will retry using port 80).', 'backupridge' );
			$this->send_error( $msg, 400 );
			return;
		}
		$this->send_success(
			[
				'message' => \__( 'WP-Cron was triggered. If a backup was overdue, it should run to completion. Refresh the dashboard to see status.', 'backupridge' ),
			]
		);
	}

	/**
	 * Handle regenerate_cron_api_key AJAX request.
	 *
	 * Regenerates the cron trigger key and returns the new URL so the Settings
	 * page can update the display without reload. The previous URL stops working.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_regenerate_cron_api_key(): void {
		\backupridge_verify_ajax_request();

		if ( ! \function_exists( 'backupridge_regenerate_cron_trigger_key' ) || ! \function_exists( 'backupridge_get_cron_trigger_url' ) ) {
			$this->send_error( \__( 'Cron API key regeneration is not available.', 'backupridge' ), 500 );
			return;
		}

		\backupridge_regenerate_cron_trigger_key();
		$cron_trigger_url = \backupridge_get_cron_trigger_url();

		$this->send_success(
			[
				'message'             => \__( 'Cron API key regenerated. Update your crontab with the new key below.', 'backupridge' ),
				'cron_trigger_url'    => $cron_trigger_url,
				'cron_trigger_key'    => \function_exists( 'backupridge_get_cron_trigger_key' ) ? \backupridge_get_cron_trigger_key() : '',
				'cron_trigger_header' => \function_exists( 'backupridge_cron_trigger_header' ) ? \backupridge_cron_trigger_header() : 'X-BackupRidge-Cron-Key',
			]
		);
	}
}
