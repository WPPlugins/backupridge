<?php
/**
 * Encrypted-archive awareness for builds that cannot decrypt (#1391).
 *
 * A Pro-era backup made with archive encryption stays encrypted on disk after a
 * guard the extractor fails with a generic "Failed to open archive" that blames the file.
 *
 * @package BackupRidge
 * @since   1.45.3
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Class EncryptedArchiveGuard
 *
 * @since 1.45.3
 */
class EncryptedArchiveGuard {

	/**
	 * Machine-readable error code surfaced with the refusal.
	 *
	 * @since 1.45.3
	 */
	public const ERROR_CODE = 'archive_encrypted_requires_pro';

	/**
	 * Option holding the archive encryption key (owned by the Pro ArchiveEncryption class).
	 *
	 * @since 1.45.3
	 */
	private const KEY_OPTION = 'backupridge_archive_encryption_key';

	/**
	 * Whether a job's archives are encrypted: the stamped `encrypted` flag (#1391), or, for
	 * jobs recorded before the flag existed, the settings snapshot taken at backup time.
	 *
	 * @since 1.45.3
	 *
	 * @param array<string, mixed> $job Job record.
	 * @return bool
	 */
	public static function is_encrypted_job( array $job ): bool {
		if ( ! empty( $job['encrypted'] ) ) {
			return true;
		}
		$snapshot = $job['settings_snapshot'] ?? null;
		return is_array( $snapshot ) && ! empty( $snapshot['encrypt_archive'] );
	}

	/**
	 * Whether this build can decrypt archives (Pro build only).
	 *
	 * @since 1.45.3
	 *
	 * @return bool
	 */
	public static function can_decrypt(): bool {
		$can_decrypt = false;
		return $can_decrypt;
	}

	/**
	 * Whether a restore of this job must be refused because it is encrypted and this build
	 * cannot decrypt it.
	 *
	 * @since 1.45.3
	 *
	 * @param array<string, mixed> $job Job record.
	 * @return bool
	 */
	public static function should_refuse( array $job ): bool {
		return ! self::can_decrypt() && self::is_encrypted_job( $job );
	}

	/**
	 * User-facing refusal text.
	 *
	 * @since 1.45.3
	 *
	 * @return string
	 */
	public static function refusal_message(): string {
		return __( 'This backup is encrypted, and restoring encrypted backups requires BackupRidge Pro. Reinstall Pro to restore it, or download your encryption key from Settings and decrypt the archive manually.', 'backupridge' );
	}

	/**
	 * Read the archive encryption key as 64-char hex without ever generating one.
	 *
	 * Mirrors the Pro key resolution: a wp-config constant wins when it decodes to a usable
	 * 32-byte key, otherwise the stored option (hex, or legacy raw 32+ bytes). Read-only, so
	 *
	 * @since 1.45.3
	 *
	 * @return string Hex key, or '' when none is stored.
	 */
	public static function read_key_hex(): string {
		if ( defined( 'BACKUPRIDGE_ARCHIVE_ENCRYPTION_KEY' ) && '' !== (string) constant( 'BACKUPRIDGE_ARCHIVE_ENCRYPTION_KEY' ) ) {
			$from_constant = self::decode_to_hex( (string) constant( 'BACKUPRIDGE_ARCHIVE_ENCRYPTION_KEY' ) );
			if ( '' !== $from_constant ) {
				return $from_constant;
			}
		}
		return self::decode_to_hex( get_option( self::KEY_OPTION, '' ) );
	}

	/**
	 * Normalise a stored key value (hex or legacy raw binary) to 64-char lowercase hex.
	 *
	 * @param mixed $stored Raw value.
	 * @return string Hex key or ''.
	 */
	private static function decode_to_hex( $stored ): string {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		if ( 64 === strlen( $stored ) && 1 === preg_match( '/^[0-9a-f]{64}$/i', $stored ) ) {
			return strtolower( $stored );
		}
		if ( strlen( $stored ) >= 32 ) {
			return bin2hex( substr( $stored, 0, 32 ) );
		}
		return '';
	}
}
