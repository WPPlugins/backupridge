<?php
/**
 * Security utility for encryption and decryption
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

/**
 * Security utility class
 */
class Security {

	/**
	 * Legacy CBC encryption method.
	 *
	 * @var string
	 */
	private const METHOD_CBC = 'aes-256-cbc';

	/**
	 * Modern authenticated encryption method.
	 *
	 * @var string
	 */
	private const METHOD_GCM = 'aes-256-gcm';

	/**
	 * V2 wire format prefix (ASCII) — avoids collision with random CBC IVs.
	 *
	 * @var string
	 */
	private const V2_PREFIX = 'BUR2';

	/**
	 * GCM IV length in bytes.
	 *
	 * @var int
	 */
	private const GCM_IV_LENGTH = 12;

	/**
	 * GCM authentication tag length.
	 *
	 * @var int
	 */
	private const GCM_TAG_LENGTH = 16;

	/**
	 * HKDF info string for deriving the credential-encryption subkey from the site key material.
	 *
	 * @var string
	 */
	private const HKDF_INFO_CRED = 'BackupRidge:Security:cred:v2';

	/**
	 * Magic prefix prepended to plaintext before encryption so wrong-key decryption can be detected.
	 * Without this, re-encrypt(decrypt(cipher, K), K) === cipher for any K (CBC has no auth).
	 *
	 * @var string
	 */
	private const MAGIC_PREFIX = "BUR\1";

	/**
	 * Encrypt a value using AES-256-GCM (preferred) with legacy CBC decrypt support.
	 *
	 * @param string $plaintext Plaintext to encrypt.
	 * @return string Base64-encoded ciphertext.
	 *
	 * @throws \RuntimeException When OpenSSL is not available (H-3).
	 */
	public function encrypt( string $plaintext ): string {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			throw new \RuntimeException( 'OpenSSL is required for BackupRidge encryption.' );
		}

		$key_bin = $this->get_derived_key_v2_cred( $this->get_site_key_material_32() );
		$iv      = \random_bytes( self::GCM_IV_LENGTH );
		$payload = self::MAGIC_PREFIX . $plaintext;
		$tag     = '';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.random_bytes_random_bytes -- random_bytes is the correct API.
		$ciphertext = \openssl_encrypt(
			$payload,
			self::METHOD_GCM,
			$key_bin,
			\OPENSSL_RAW_DATA,
			$iv,
			$tag,
			'',
			self::GCM_TAG_LENGTH
		);
		if ( false === $ciphertext || strlen( $tag ) !== self::GCM_TAG_LENGTH ) {
			throw new \RuntimeException( 'Encryption failed.' );
		}
		$wire = self::V2_PREFIX . $iv . $tag . $ciphertext;

		// base64_encode: AES-256-GCM produces binary output; base64 is required to store it safely
		// in wp_options (text column). This is not obfuscation — the IV and tag remain separate.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding binary ciphertext for text storage, not obfuscating code.
		return \base64_encode( $wire );
	}

	/**
	 * Decrypt a value (GCM v2, migrate-on-write; legacy CBC supported).
	 *
	 * When a `BACKUPRIDGE_ENCRYPTION_KEY` constant is active and a `backupridge_encryption_key`
	 * option value also exists and differs from it, a failed decrypt under the constant retries
	 * once under the option's key material (#937) -- ciphertext written before the constant was
	 * defined must keep decrypting rather than silently failing. Encryption always uses the
	 * constant going forward; nothing here rewrites the stored ciphertext, matching this method's
	 * existing "migrate-on-write" legacy-CBC handling (the next save under the current key is
	 * what actually migrates a given value).
	 *
	 * @param string $encoded Base64-encoded ciphertext.
	 * @return string|false Plaintext on success, false on failure.
	 */
	public function decrypt( string $encoded ) {
		$result = $this->decrypt_with_key_material( $encoded, $this->get_site_key_material_32() );
		if ( false !== $result ) {
			return $result;
		}

		$fallback = $this->get_fallback_key_material_32();
		if ( null === $fallback ) {
			return false;
		}
		return $this->decrypt_with_key_material( $encoded, $fallback );
	}

	/**
	 * Core decrypt implementation, parameterized by 32-byte key material rather than reading
	 * {@see get_encryption_key()} directly, so {@see decrypt()} can retry under a fallback key.
	 *
	 * @since 1.41.0
	 *
	 * @param string $encoded  Base64-encoded ciphertext.
	 * @param string $km_32    32-byte key material (site key, truncated/padded).
	 * @return string|false Plaintext on success, false on failure.
	 */
	private function decrypt_with_key_material( string $encoded, string $km_32 ) {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return false;
		}
		// base64_decode: reverses the encoding applied in encrypt(). Strict mode (true) rejects
		// characters outside the base64 alphabet, preventing padding-oracle edge-cases.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding stored binary ciphertext, not obfuscating code.
		$data = \base64_decode( $encoded, true );
		if ( false === $data || '' === $data ) {
			return false;
		}

		if ( \strlen( $data ) >= \strlen( self::V2_PREFIX ) && \substr( $data, 0, \strlen( self::V2_PREFIX ) ) === self::V2_PREFIX ) {
			return $this->decrypt_v2_gcm( \substr( $data, \strlen( self::V2_PREFIX ) ), $km_32 );
		}

		return $this->decrypt_legacy_cbc( $data, $km_32 );
	}

	/**
	 * Decrypt GCM v2 payload (after prefix strip): IV | tag | ciphertext.
	 *
	 * @param string $blob  Binary blob.
	 * @param string $km_32 32-byte key material.
	 * @return string|false Plaintext or false.
	 */
	private function decrypt_v2_gcm( string $blob, string $km_32 ) {
		$need = self::GCM_IV_LENGTH + self::GCM_TAG_LENGTH + 1;
		if ( \strlen( $blob ) < $need ) {
			return false;
		}
		$iv         = \substr( $blob, 0, self::GCM_IV_LENGTH );
		$tag        = \substr( $blob, self::GCM_IV_LENGTH, self::GCM_TAG_LENGTH );
		$ciphertext = \substr( $blob, self::GCM_IV_LENGTH + self::GCM_TAG_LENGTH );

		$this->clear_openssl_errors();

		$key_bin = $this->get_derived_key_v2_cred( $km_32 );
		$result  = \openssl_decrypt(
			$ciphertext,
			self::METHOD_GCM,
			$key_bin,
			\OPENSSL_RAW_DATA,
			$iv,
			$tag,
			''
		);
		if ( false === $result || '' === $result ) {
			return false;
		}
		if ( \substr( $result, 0, \strlen( self::MAGIC_PREFIX ) ) !== self::MAGIC_PREFIX ) {
			return false;
		}

		return \substr( $result, \strlen( self::MAGIC_PREFIX ) );
	}

	/**
	 * Legacy AES-256-CBC decrypt (IV prefixed; magic prefix verification).
	 *
	 * @param string $data  Raw decoded data (IV + ciphertext).
	 * @param string $km_32 32-byte key material.
	 * @return string|false
	 */
	private function decrypt_legacy_cbc( string $data, string $km_32 ) {
		$iv_len = \openssl_cipher_iv_length( self::METHOD_CBC );
		if ( \strlen( $data ) < $iv_len ) {
			return false;
		}
		$iv     = \substr( $data, 0, $iv_len );
		$cipher = \substr( $data, $iv_len );

		$this->clear_openssl_errors();

		$result = \openssl_decrypt( $cipher, self::METHOD_CBC, $km_32, \OPENSSL_RAW_DATA, $iv );
		if ( false === $result || '' === $result ) {
			return false;
		}
		if ( \substr( $result, 0, \strlen( self::MAGIC_PREFIX ) ) !== self::MAGIC_PREFIX ) {
			return false;
		}

		return \substr( $result, \strlen( self::MAGIC_PREFIX ) );
	}

	/**
	 * Clear OpenSSL error queue.
	 *
	 * @return void
	 */
	private function clear_openssl_errors(): void {
		// Drain the OpenSSL error queue; openssl_error_string() must be called in a loop
		// until it returns false to clear all pending entries. The loop body is intentionally
		// empty — the side-effect happens in the condition expression.
		// phpcs:disable Generic.CodeAnalysis.EmptyStatement.DetectedWhile, WordPress.CodeAnalysis.EmptyStatement -- Side-effect is in the condition: openssl_error_string() pops one entry per call; loop must run until it returns false to drain the queue.
		while ( false !== \openssl_error_string() ) {
		}
		// phpcs:enable Generic.CodeAnalysis.EmptyStatement.DetectedWhile, WordPress.CodeAnalysis.EmptyStatement
	}

	/**
	 * 32-byte key material matching OpenSSL behaviour for AES-256 (first 32 bytes of the current
	 * key string -- the wp-config constant when active, else the wp_options value).
	 *
	 * @return string 32 bytes.
	 */
	private function get_site_key_material_32(): string {
		return $this->truncate_to_32( $this->get_encryption_key() );
	}

	/**
	 * The wp_options key's 32-byte material, for {@see decrypt()}'s fallback retry (#937) --
	 * only meaningful when a `BACKUPRIDGE_ENCRYPTION_KEY` constant is active and an option value
	 * also exists and differs from it (ciphertext written before the constant was defined).
	 *
	 * @since 1.41.0
	 *
	 * @return string|null 32 bytes, or null when there is nothing to fall back to.
	 */
	private function get_fallback_key_material_32(): ?string {
		if ( ! self::has_constant_key() ) {
			return null;
		}
		$option = (string) \get_option( 'backupridge_encryption_key', '' );
		if ( '' === $option || (string) \constant( 'BACKUPRIDGE_ENCRYPTION_KEY' ) === $option ) {
			return null;
		}
		return $this->truncate_to_32( $option );
	}

	/**
	 * Truncate/pad a key string to exactly 32 bytes, matching OpenSSL's own behaviour for
	 * AES-256 when handed a longer key (first 32 bytes).
	 *
	 * @since 1.41.0
	 *
	 * @param string $km Raw key string.
	 * @return string 32 bytes.
	 */
	private function truncate_to_32( string $km ): string {
		return \strlen( $km ) >= 32 ? \substr( $km, 0, 32 ) : \str_pad( $km, 32, "\0" );
	}

	/**
	 * HKDF-derived key for GCM credential encryption (v2).
	 *
	 * @param string $km_32 32-byte key material.
	 * @return string 32 bytes.
	 */
	private function get_derived_key_v2_cred( string $km_32 ): string {
		if ( ! \function_exists( 'hash_hkdf' ) ) {
			return \hash( 'sha256', self::HKDF_INFO_CRED . '|' . $km_32, true );
		}

		return \hash_hkdf( 'sha256', $km_32, 32, self::HKDF_INFO_CRED, '' );
	}

	/**
	 * Generate a 64-character random encryption key
	 *
	 * @return string 64-character hex string.
	 */
	public function generate_key(): string {
		return \bin2hex( \random_bytes( 32 ) );
	}

	/**
	 * Whether a `BACKUPRIDGE_ENCRYPTION_KEY` wp-config constant is active (#937): defining it
	 * moves the credential-encryption key out of the database, so a DB-read primitive elsewhere
	 * (SQL injection in another plugin, a leaked DB dump, an exposed adminer) no longer also
	 * yields the key that decrypts every stored storage-provider credential.
	 *
	 * @since 1.41.0
	 *
	 * @return bool
	 */
	private static function has_constant_key(): bool {
		return \defined( 'BACKUPRIDGE_ENCRYPTION_KEY' ) && '' !== (string) \constant( 'BACKUPRIDGE_ENCRYPTION_KEY' );
	}

	/**
	 * Ensure the site encryption key exists; generate and persist one if not.
	 *
	 * Safe to call on every activation and on every settings migration run — it
	 * is a no-op when the key is already present, and does nothing at all once a
	 * `BACKUPRIDGE_ENCRYPTION_KEY` constant is active (#937): that constant is already the
	 * authoritative key, so there is no reason to also mint an unused option value.
	 *
	 * @since 1.25.1
	 *
	 * @return void
	 */
	public static function ensure_key(): void {
		if ( self::has_constant_key() ) {
			return;
		}
		if ( '' !== (string) \get_option( 'backupridge_encryption_key', '' ) ) {
			return;
		}
		$key = \bin2hex( \random_bytes( 32 ) );
		\add_option( 'backupridge_encryption_key', $key );
	}

	/**
	 * Encrypt all sensitive fields in a provider config array
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config Provider configuration array.
	 * @return array<string, mixed> Config with encrypted sensitive fields.
	 */
	public function encrypt_provider_config( array $config ): array {
		$sensitive = [ 'password', 'secret_key', 'access_token', 'refresh_token', 'private_key', 'client_secret' ];
		foreach ( $sensitive as $field ) {
			if ( isset( $config[ $field ] ) && '' !== $config[ $field ] ) {
				$config[ $field ] = $this->encrypt( $config[ $field ] );
			}
		}
		return $config;
	}

	/**
	 * Decrypt all sensitive fields in a provider config array
	 *
	 * @param array<string, mixed> $config Provider configuration array.
	 * @return array<string, mixed> Config with decrypted sensitive fields.
	 */
	public function decrypt_provider_config( array $config ): array {
		$sensitive = [ 'password', 'secret_key', 'access_token', 'refresh_token', 'private_key', 'client_secret' ];
		foreach ( $sensitive as $field ) {
			if ( isset( $config[ $field ] ) && '' !== $config[ $field ] ) {
				$decrypted = $this->decrypt( $config[ $field ] );
				if ( false !== $decrypted ) {
					$config[ $field ] = $decrypted;
				}
			}
		}
		return $config;
	}

	/**
	 * Scan a map of storage providers and return IDs whose credentials cannot
	 * be decrypted with the current encryption key (key mismatch after DB restore
	 * or stack reset).
	 *
	 * A provider is flagged when at least one sensitive field is non-empty AND
	 * decrypt() returns false for it — meaning the stored ciphertext was produced
	 * under a different key.
	 *
	 * @since 1.26.3
	 *
	 * @param array<string, mixed> $providers storage_providers map from plugin settings.
	 * @return string[] Provider IDs with at least one undecryptable credential.
	 */
	public function detect_provider_key_mismatches( array $providers ): array {
		$sensitive  = [ 'password', 'secret_key', 'access_token', 'refresh_token', 'private_key', 'client_secret' ];
		$mismatched = [];

		foreach ( $providers as $provider_id => $provider ) {
			if ( ! \is_array( $provider ) ) {
				continue;
			}
			$config = \is_array( $provider['config'] ?? null ) ? $provider['config'] : [];
			foreach ( $sensitive as $field ) {
				$val = $config[ $field ] ?? '';
				if ( '' === $val ) {
					continue;
				}
				if ( false === $this->decrypt( (string) $val ) ) {
					$mismatched[] = (string) $provider_id;
					break;
				}
			}
		}

		return $mismatched;
	}

	/**
	 * Get the current credential-encryption key: the `BACKUPRIDGE_ENCRYPTION_KEY` wp-config
	 * constant when defined and non-empty (#937), else the wp_options value.
	 *
	 * @return string Encryption key.
	 */
	private function get_encryption_key(): string {
		if ( self::has_constant_key() ) {
			return (string) \constant( 'BACKUPRIDGE_ENCRYPTION_KEY' );
		}
		return (string) \get_option( 'backupridge_encryption_key', '' );
	}
}
