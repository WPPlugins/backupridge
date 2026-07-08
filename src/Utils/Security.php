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

		$key_bin = $this->get_derived_key_v2_cred();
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
	 * @param string $encoded Base64-encoded ciphertext.
	 * @return string|false Plaintext on success, false on failure.
	 */
	public function decrypt( string $encoded ) {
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
			return $this->decrypt_v2_gcm( \substr( $data, \strlen( self::V2_PREFIX ) ) );
		}

		return $this->decrypt_legacy_cbc( $data );
	}

	/**
	 * Decrypt GCM v2 payload (after prefix strip): IV | tag | ciphertext.
	 *
	 * @param string $blob Binary blob.
	 * @return string|false Plaintext or false.
	 */
	private function decrypt_v2_gcm( string $blob ) {
		$need = self::GCM_IV_LENGTH + self::GCM_TAG_LENGTH + 1;
		if ( \strlen( $blob ) < $need ) {
			return false;
		}
		$iv         = \substr( $blob, 0, self::GCM_IV_LENGTH );
		$tag        = \substr( $blob, self::GCM_IV_LENGTH, self::GCM_TAG_LENGTH );
		$ciphertext = \substr( $blob, self::GCM_IV_LENGTH + self::GCM_TAG_LENGTH );

		$this->clear_openssl_errors();

		$key_bin = $this->get_derived_key_v2_cred();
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
	 * @param string $data Raw decoded data (IV + ciphertext).
	 * @return string|false
	 */
	private function decrypt_legacy_cbc( string $data ) {
		$key    = $this->get_encryption_key();
		$iv_len = \openssl_cipher_iv_length( self::METHOD_CBC );
		if ( \strlen( $data ) < $iv_len ) {
			return false;
		}
		$iv     = \substr( $data, 0, $iv_len );
		$cipher = \substr( $data, $iv_len );

		$this->clear_openssl_errors();

		$result = \openssl_decrypt( $cipher, self::METHOD_CBC, $key, \OPENSSL_RAW_DATA, $iv );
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
	 * 32-byte key material matching OpenSSL behaviour for AES-256 (first 32 bytes of option string).
	 *
	 * @return string 32 bytes.
	 */
	private function get_site_key_material_32(): string {
		$km = $this->get_encryption_key();
		$km = \strlen( $km ) >= 32 ? \substr( $km, 0, 32 ) : \str_pad( $km, 32, "\0" );

		return $km;
	}

	/**
	 * HKDF-derived key for GCM credential encryption (v2).
	 *
	 * @return string 32 bytes.
	 */
	private function get_derived_key_v2_cred(): string {
		$km = $this->get_site_key_material_32();
		if ( ! \function_exists( 'hash_hkdf' ) ) {
			return \hash( 'sha256', self::HKDF_INFO_CRED . '|' . $km, true );
		}

		return \hash_hkdf( 'sha256', $km, 32, self::HKDF_INFO_CRED, '' );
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
	 * Ensure the site encryption key exists; generate and persist one if not.
	 *
	 * Safe to call on every activation and on every settings migration run — it
	 * is a no-op when the key is already present.
	 *
	 * @since 1.25.1
	 *
	 * @return void
	 */
	public static function ensure_key(): void {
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
	 * Get encryption key from options
	 *
	 * @return string Encryption key.
	 */
	private function get_encryption_key(): string {
		return (string) \get_option( 'backupridge_encryption_key', '' );
	}
}
