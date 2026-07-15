<?php
/**
 * AJAX handler for the one-click Support Bundle (diagnostics export).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Utils\HostCapabilityDetector;
use BackupRidge\Utils\HostEnvironmentSnapshot;
use BackupRidge\Utils\SupportBundle;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams the support bundle via a short-lived temp file (readfile()); WP_Filesystem buffers the whole file in memory.

/**
 * Handles the AJAX request that assembles and serves the Support Bundle.
 *
 * @since 1.30.0
 */
class SupportAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for the Support Bundle endpoint.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_get_support_bundle', [ $this, 'handle_get_support_bundle' ] );
	}

	/**
	 * Handle get_support_bundle AJAX request.
	 *
	 * Returns the bundle as JSON (for copy-to-clipboard), or streams it as a
	 * hardened plain-text download when `download=1` is present.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function handle_get_support_bundle(): void {
		\backupridge_verify_ajax_request();

		$download = ! empty( $_POST['download'] ?? $_GET['download'] ?? '' );

		$settings          = $this->settings_manager->get_all();
		$scheduler         = \BackupRidge\Core\Plugin::get_scheduler();
		$cron_diagnostics  = $scheduler ? $scheduler->test_cron() : [];
		$host_snapshot     = HostEnvironmentSnapshot::capture();
		$host_capabilities = ( new HostCapabilityDetector() )->detect();

		$bundle = SupportBundle::generate( $settings, $host_snapshot, $host_capabilities, $cron_diagnostics );

		if ( $download ) {
			$filename    = 'backupridge-support-bundle-' . \gmdate( 'Y-m-d-His' ) . '.txt';
			$bundle_safe = \wp_strip_all_tags( $bundle );
			$temp_path   = \tempnam( \sys_get_temp_dir(), 'br_support_bundle_' );

			if ( false === $temp_path || false === \file_put_contents( $temp_path, $bundle_safe ) ) {
				$this->send_error( __( 'Could not assemble the support bundle.', 'backupridge' ) );
				return;
			}

			\header( 'Content-Type: text/plain; charset=utf-8' );
			\header( 'Content-Disposition: attachment; filename="' . \esc_attr( $filename ) . '"' );
			\header( 'Content-Length: ' . (string) \strlen( $bundle_safe ) );
			\header( 'Cache-Control: no-cache, must-revalidate' );
			\header( 'Referrer-Policy: no-referrer' );
			\header( 'X-Robots-Tag: noindex, nofollow' );
			\readfile( $temp_path );
			\unlink( $temp_path );
			$this->exit_after_raw_response();
		}

		$this->send_success( [ 'bundle' => $bundle ] );
	}
}
