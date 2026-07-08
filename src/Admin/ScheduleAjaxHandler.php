<?php
/**
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Storage\OAuthController;
use BackupRidge\Utils\Security;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized in handler methods after verification.

/**
 *
 * Registered only in the Pro build.
 *
 * @since 1.27.0
 */
class ScheduleAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for schedule, license, and OAuth endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
	}

}
