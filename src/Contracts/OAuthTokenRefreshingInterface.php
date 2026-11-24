<?php
/**
 * OAuth Token Refreshing Interface
 *
 * Storage providers that redeem a refresh token for access tokens (Google Drive, Dropbox,
 * OneDrive).
 *
 * @package BackupRidge
 * @since   1.49.1
 */

namespace BackupRidge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Interface OAuthTokenRefreshingInterface
 *
 * @since 1.49.1
 */
interface OAuthTokenRefreshingInterface {

	/**
	 * Attach the destination's token store, so rotated refresh tokens are saved and access
	 * tokens are shared between requests (#1524).
	 *
	 * @since 1.49.1
	 *
	 * @param OAuthTokenStoreInterface $store Token store for this destination.
	 * @return void
	 */
	public function set_token_store( OAuthTokenStoreInterface $store ): void;

	/**
	 * Whether the token endpoint refused the refresh token for good (invalid_grant and
	 * similar). Retrying cannot help; the user has to reconnect the destination.
	 *
	 * @since 1.49.1
	 *
	 * @return bool
	 */
	public function needs_reconnect(): bool;

	/**
	 * User-facing message for a destination that needs to be reconnected, naming the error
	 * code. '' when {@see needs_reconnect()} is false.
	 *
	 * @since 1.49.1
	 *
	 * @return string
	 */
	public function get_reconnect_message(): string;
}
