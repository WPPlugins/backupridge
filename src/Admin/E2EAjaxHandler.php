<?php
/**
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Utils\Security;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized in handler methods after verification.

/**
 * Handles E2E test-scaffolding AJAX endpoints.
 *
 * entirely. Never registers on a production site.
 *
 * @since 1.27.0
 */
class E2EAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for E2E scaffolding endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
	}

}
