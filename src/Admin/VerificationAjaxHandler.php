<?php
/**
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;


defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.

/**
 * Handles the AJAX endpoint that lets a licensed user verify a completed backup's
 * archive checksums (issue #654). Registered only in the Pro build.
 *
 * @since 1.34.0
 */
class VerificationAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for on-demand verification.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
	}

}
