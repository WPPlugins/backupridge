<?php
/**
 * Migration key manager
 *
 * Generates, stores, validates, and burns single-use migration keys used to
 * authenticate incoming push migrations on the destination site.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the destination-site migration authentication key.
 *
 * The key is 48 hex characters (24 random bytes), stored in wp_options with a
 * configurable TTL (default 24 h). Validation uses hash_equals() to prevent
 * timing attacks. The key is burned (deleted) on successful migration finalize.
 *
 * @since 1.25.0
 */
class MigrationKeyManager {

	private const KEY_OPTION     = 'backupridge_migration_key';
	private const EXPIRES_OPTION = 'backupridge_migration_key_expires';

	/**
	 * Generate a new migration key, store it, and return it.
	 *
	 * Any previously stored key is overwritten.
	 *
	 * @return string 48-character lowercase hex key.
	 */
	public static function generate(): string {
		$key      = bin2hex( random_bytes( 24 ) );
		$settings = (array) \get_option( 'backupridge_settings', [] );
		$ttl      = (int) ( $settings['migration_key_ttl_hours'] ?? 24 );
		$ttl      = max( 1, $ttl ) * 3600;
		$expiry   = time() + $ttl;

		\update_option( self::KEY_OPTION, $key, false );
		\update_option( self::EXPIRES_OPTION, $expiry, false );

		return $key;
	}

	/**
	 * Validate a provided key against the stored key.
	 *
	 * Returns false when no key is stored, the key is expired, or the value
	 * does not match. Uses hash_equals() for constant-time comparison.
	 *
	 * @param string $provided_key Key provided by the caller.
	 * @return bool
	 */
	public static function validate( string $provided_key ): bool {
		$stored  = (string) \get_option( self::KEY_OPTION, '' );
		$expires = (int) \get_option( self::EXPIRES_OPTION, 0 );

		if ( '' === $stored ) {
			return false;
		}

		if ( time() > $expires ) {
			return false;
		}

		return hash_equals( $stored, $provided_key );
	}

	/**
	 * Burn (delete) the stored key so it cannot be reused.
	 *
	 * @return void
	 */
	public static function burn(): void {
		\delete_option( self::KEY_OPTION );
		\update_option( self::EXPIRES_OPTION, 0, false );
	}

	/**
	 * Check whether a valid (non-expired) key currently exists.
	 *
	 * @return bool
	 */
	public static function has_active_key(): bool {
		$stored  = (string) \get_option( self::KEY_OPTION, '' );
		$expires = (int) \get_option( self::EXPIRES_OPTION, 0 );

		return '' !== $stored && time() <= $expires;
	}

	/**
	 * Return the stored expiry timestamp, or 0 if no key is set.
	 *
	 * @return int Unix timestamp.
	 */
	public static function get_expiry(): int {
		return (int) \get_option( self::EXPIRES_OPTION, 0 );
	}
}
