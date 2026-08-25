<?php
/**
 * Revocable Provider Interface
 *
 * Defines the contract for storage providers that can revoke BackupRidge's
 * own OAuth grant on the remote account, independent of local config deletion.
 *
 * @package BackupRidge
 * @since   1.41.0
 */

namespace BackupRidge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Interface RevocableProviderInterface
 *
 * OAuth-based providers SHALL implement this interface in addition to
 * extending AbstractProvider. Providers whose remote API has no third-party
 * revoke endpoint (e.g. OneDrive/Microsoft Graph) still implement it and
 * return false, so callers can treat "not supported" and "revoke failed"
 * uniformly rather than special-casing provider types.
 *
 * @since 1.41.0
 */
interface RevocableProviderInterface {

	/**
	 * Revoke BackupRidge's OAuth grant on the remote account.
	 *
	 * @since 1.41.0
	 *
	 * @return bool True on success, false on failure or if unsupported.
	 */
	public function revoke(): bool;
}
