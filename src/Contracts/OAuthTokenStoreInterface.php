<?php
/**
 * OAuth Token Store Interface
 *
 * Where an OAuth storage provider keeps what outlives one request: the destination's current
 * refresh token, a short-lived access-token cache, and the "needs to be reconnected" mark.
 *
 * @package BackupRidge
 * @since   1.49.1
 */

namespace BackupRidge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Interface OAuthTokenStoreInterface
 *
 * One store belongs to one configured destination. A provider built without one (a connection
 * test of credentials that are not saved yet, a unit test) keeps its tokens in memory only.
 *
 * @since 1.49.1
 */
interface OAuthTokenStoreInterface {

	/**
	 * The refresh token saved for this destination now, read fresh from the database.
	 *
	 * Another process may have rotated it since this one loaded its settings (#1524).
	 *
	 * @since 1.49.1
	 *
	 * @return string Decrypted refresh token, or '' when the destination is gone or unreadable.
	 */
	public function get_current_refresh_token(): string;

	/**
	 * A cached access token for this destination that is still good for at least
	 * `$min_remaining` seconds and was issued for the refresh token saved now.
	 *
	 * @since 1.49.1
	 *
	 * @param string $current_refresh_token The refresh token saved now ({@see get_current_refresh_token()}).
	 * @param int    $min_remaining         Seconds the token must still be valid for.
	 * @return array{token: string, expires_at: int}|null Null on a miss.
	 */
	public function get_cached_access_token( string $current_refresh_token, int $min_remaining ): ?array;

	/**
	 * Cache an access token for this destination until `$expires_at`.
	 *
	 * @since 1.49.1
	 *
	 * @param string $access_token  Access token.
	 * @param int    $expires_at    Unix time the token expires.
	 * @param string $refresh_token The refresh token saved for the destination after this refresh.
	 * @return void
	 */
	public function cache_access_token( string $access_token, int $expires_at, string $refresh_token ): void;

	/**
	 * Save a rotated refresh token, but only over the token it was redeemed from.
	 *
	 * Compare-and-swap under the storage-settings lock: when the saved token is no longer
	 * `$redeemed`, another process already rotated it and its token is kept (#1524).
	 *
	 * @since 1.49.1
	 *
	 * @param string $redeemed The refresh token sent to the token endpoint.
	 * @param string $rotated  The refresh token the endpoint returned.
	 * @return bool True when the rotated token was written.
	 */
	public function save_rotated_refresh_token( string $redeemed, string $rotated ): bool;

	/**
	 * Mark the destination as needing to be reconnected (a permanent auth error such as
	 * invalid_grant) and drop its cached access token, but only while the saved refresh token
	 * is still the refused one: a reconnect that landed during the refused token call keeps
	 * its new grant, status and token.
	 *
	 * @since 1.49.1
	 *
	 * @param string $error_code OAuth error code, e.g. 'invalid_grant'.
	 * @param string $refused    The refresh token the endpoint refused.
	 * @return bool True when the mark was written.
	 */
	public function mark_needs_reconnect( string $error_code, string $refused ): bool;
}
