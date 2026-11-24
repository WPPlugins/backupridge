<?php
/**
 * OAuth token store for one saved storage destination.
 *
 * @package BackupRidge
 * @since   1.49.1
 */

namespace BackupRidge\Storage;

use BackupRidge\Contracts\OAuthTokenStoreInterface;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Class DestinationTokenStore
 *
 * Keeps an OAuth destination's tokens across requests (#1524):
 *
 * - The refresh token lives where it always has, encrypted in the destination's entry in
 *   `backupridge_settings`. A rotated one is written there through
 *   {@see StorageManager::update_configured_provider()} (the storage-settings lock, fresh
 *   read), and only over the token it was redeemed from.
 * - The access token is cached in a transient keyed to the destination, encrypted, with a
 *   fingerprint of the refresh token saved when it was issued. A reconnect saves a different
 *   refresh token, so the old account's access token is never served after it.
 *
 * @since 1.49.1
 */
class DestinationTokenStore implements OAuthTokenStoreInterface {

	/**
	 * Destination (provider) ID.
	 *
	 * @var string
	 */
	private string $provider_id;

	/**
	 * Credential encryption.
	 *
	 * @var Security
	 */
	private Security $security;

	/**
	 * Storage manager, for the locked settings write.
	 *
	 * @var StorageManager
	 */
	private StorageManager $storage_manager;

	/**
	 * Constructor.
	 *
	 * @since 1.49.1
	 *
	 * @param string         $provider_id     Destination ID.
	 * @param Security       $security        Credential encryption.
	 * @param StorageManager $storage_manager Storage manager.
	 */
	public function __construct( string $provider_id, Security $security, StorageManager $storage_manager ) {
		$this->provider_id     = $provider_id;
		$this->security        = $security;
		$this->storage_manager = $storage_manager;
	}

	/**
	 * Transient name for this destination's cached access token.
	 *
	 * @since 1.49.1
	 *
	 * @param string $provider_id Destination ID.
	 * @return string
	 */
	public static function access_token_transient( string $provider_id ): string {
		return 'backupridge_oauth_at_' . md5( $provider_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.49.1
	 *
	 * @return string
	 */
	public function get_current_refresh_token(): string {
		// The row itself: get_option() would serve an autoloaded row from the request-start
		// alloptions copy (#1524 review).
		$settings = OptionPersistence::read_row_fresh( 'backupridge_settings', [] );
		$entry    = \is_array( $settings ) ? ( $settings['storage_providers'][ $this->provider_id ] ?? null ) : null;
		if ( ! \is_array( $entry ) ) {
			return '';
		}
		return $this->decrypt_refresh_token( $entry );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.49.1
	 *
	 * @param string $current_refresh_token The refresh token saved now.
	 * @param int    $min_remaining         Seconds the token must still be valid for.
	 * @return array{token: string, expires_at: int}|null
	 */
	public function get_cached_access_token( string $current_refresh_token, int $min_remaining ): ?array {
		$cached = \get_transient( self::access_token_transient( $this->provider_id ) );
		if ( ! \is_array( $cached ) || ! isset( $cached['token'], $cached['expires_at'], $cached['rt'] ) ) {
			return null;
		}
		if ( (int) $cached['expires_at'] - $min_remaining <= \time() ) {
			return null;
		}
		if ( ! \hash_equals( (string) $cached['rt'], self::fingerprint( $current_refresh_token ) ) ) {
			return null;
		}
		$token = $this->security->decrypt( (string) $cached['token'] );
		if ( ! \is_string( $token ) || '' === $token ) {
			return null;
		}
		return [
			'token'      => $token,
			'expires_at' => (int) $cached['expires_at'],
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.49.1
	 *
	 * @param string $access_token  Access token.
	 * @param int    $expires_at    Unix time the token expires.
	 * @param string $refresh_token Refresh token saved for the destination after this refresh.
	 * @return void
	 */
	public function cache_access_token( string $access_token, int $expires_at, string $refresh_token ): void {
		$ttl = $expires_at - \time();
		if ( $ttl <= 0 || '' === $access_token || '' === $refresh_token ) {
			return;
		}
		\set_transient(
			self::access_token_transient( $this->provider_id ),
			[
				'token'      => $this->security->encrypt( $access_token ),
				'expires_at' => $expires_at,
				'rt'         => self::fingerprint( $refresh_token ),
			],
			$ttl
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.49.1
	 *
	 * @param string $redeemed The refresh token sent to the token endpoint.
	 * @param string $rotated  The refresh token the endpoint returned.
	 * @return bool
	 */
	public function save_rotated_refresh_token( string $redeemed, string $rotated ): bool {
		if ( '' === $redeemed || '' === $rotated || $redeemed === $rotated ) {
			return false;
		}
		$security = $this->security;
		try {
			return $this->storage_manager->update_configured_provider(
				$this->provider_id,
				function ( array $entry ) use ( $redeemed, $rotated, $security ): ?array {
					// Compare-and-swap: when the saved token is no longer the one this request
					// redeemed, another request rotated it first. Its token is at least as new
					// as ours, so it stays.
					if ( ! \hash_equals( $this->decrypt_refresh_token( $entry ), $redeemed ) ) {
						return null;
					}
					$config = \is_array( $entry['config'] ?? null ) ? $entry['config'] : [];
					// Same encryption path as every other save of this destination's credentials.
					$config['refresh_token'] = $security->encrypt_provider_config( [ 'refresh_token' => $rotated ] )['refresh_token'];
					$entry['config']         = $config;
					return $entry;
				},
				10
			);
		} catch ( \Throwable $e ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'DestinationTokenStore: could not save rotated refresh token: ' . $e->getMessage() );
			}
			return false;
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.49.1
	 *
	 * @param string $error_code OAuth error code.
	 * @param string $refused    The refresh token the endpoint refused.
	 * @return bool
	 */
	public function mark_needs_reconnect( string $error_code, string $refused ): bool {
		$error_code = '' !== $error_code ? $error_code : 'invalid_grant';
		try {
			$marked = $this->storage_manager->update_configured_provider(
				$this->provider_id,
				function ( array $entry ) use ( $error_code, $refused ): ?array {
					// Compared like the rotation save: when the saved token is no longer the
					// refused one, the user reconnected (or another request rotated) while this
					// token call was in flight, and the new grant must not be marked.
					if ( '' === $refused || ! \hash_equals( $this->decrypt_refresh_token( $entry ), $refused ) ) {
						return null;
					}
					$entry['status']          = 'unavailable';
					$entry['needs_reconnect'] = $error_code;
					return $entry;
				},
				5
			);
			if ( $marked ) {
				\delete_transient( self::access_token_transient( $this->provider_id ) );
			}
			return $marked;
		} catch ( \Throwable $e ) {
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log( 'DestinationTokenStore: could not mark destination for reconnect: ' . $e->getMessage() );
			}
			return false;
		}
	}

	/**
	 * Decrypted refresh token of a saved destination entry, or '' when absent.
	 *
	 * @since 1.49.1
	 *
	 * @param array<string, mixed> $entry Saved destination entry.
	 * @return string
	 */
	private function decrypt_refresh_token( array $entry ): string {
		$stored = $entry['config']['refresh_token'] ?? '';
		if ( ! \is_string( $stored ) || '' === $stored ) {
			return '';
		}
		// Same fallback as Security::decrypt_provider_config(), which built the provider's own
		// config: a value that does not decrypt is used as stored.
		$plain = $this->security->decrypt( $stored );
		return \is_string( $plain ) ? $plain : $stored;
	}

	/**
	 * Non-reversible fingerprint of a refresh token, for matching a cached access token to it.
	 *
	 * @since 1.49.1
	 *
	 * @param string $refresh_token Refresh token.
	 * @return string
	 */
	private static function fingerprint( string $refresh_token ): string {
		return \hash( 'sha256', $refresh_token );
	}
}
