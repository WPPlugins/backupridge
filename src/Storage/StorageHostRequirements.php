<?php
/**
 * PHP host requirements for FTP/SFTP storage providers.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Detects whether required PHP extensions are loaded for protocol-specific providers.
 *
 * @since 1.0.0
 */
class StorageHostRequirements {

	/**
	 * Provider types that depend on optional PHP extensions on the host.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const EXTENSION_DEPENDENT_TYPES = [ 'ftp', 'sftp' ];

	/**
	 * Whether the PHP ftp extension is loaded (FtpProvider).
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when ftp_connect() is available.
	 */
	public static function is_ftp_extension_loaded(): bool {
		return \function_exists( 'ftp_connect' );
	}

	/**
	 * Whether the PHP ssh2 extension is loaded (SftpProvider).
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when ssh2_connect() is available.
	 */
	public static function is_sftp_extension_loaded(): bool {
		return \function_exists( 'ssh2_connect' );
	}

	/**
	 * Whether a provider type can run on this PHP host.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key (ftp, sftp, s3, …).
	 * @return bool True when host extensions satisfy the provider.
	 */
	public static function is_provider_type_host_available( string $provider_type ): bool {
		if ( 'ftp' === $provider_type ) {
			return self::is_ftp_extension_loaded();
		}
		if ( 'sftp' === $provider_type ) {
			return self::is_sftp_extension_loaded();
		}
		return true;
	}

	/**
	 * Provider types blocked on this host (subset of ftp/sftp).
	 *
	 * @since 1.0.0
	 *
	 * @return string[] List of unavailable type keys.
	 */
	public static function get_unavailable_provider_types(): array {
		$blocked = [];
		foreach ( self::EXTENSION_DEPENDENT_TYPES as $type ) {
			if ( ! self::is_provider_type_host_available( $type ) ) {
				$blocked[] = $type;
			}
		}
		return $blocked;
	}

	/**
	 * Documentation URL for FTP/SFTP host setup (filterable).
	 *
	 * @since 1.0.0
	 *
	 * @return string Absolute URL.
	 */
	public static function get_requirements_docs_url(): string {
		if ( \function_exists( 'backupridge_get_storage_host_requirements_docs_url' ) ) {
			return \backupridge_get_storage_host_requirements_docs_url();
		}
		$base = \function_exists( 'backupridge_get_docs_url' ) ? \rtrim( \backupridge_get_docs_url(), '/' ) : 'https://backupridge.com/docs';
		return $base . '/cloud-storage#ftp-sftp-host-requirements';
	}

	/**
	 * Short label for the missing PHP extension.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type ftp or sftp.
	 * @return string Extension name for messages (e.g. ftp, ssh2).
	 */
	public static function get_required_extension_name( string $provider_type ): string {
		if ( 'sftp' === $provider_type ) {
			return 'ssh2';
		}
		return 'ftp';
	}

	/**
	 * User-facing error when the host lacks extensions for this provider type.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key (ftp or sftp).
	 * @return string Translated message with link to setup documentation.
	 */
	public static function get_unavailable_message( string $provider_type ): string {
		$extension = self::get_required_extension_name( $provider_type );
		$docs_url  = self::get_requirements_docs_url();
		$docs_link = '<a href="' . \esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">' . \esc_html__(
			'host requirements documentation',
			'backupridge'
		) . '</a>';

		if ( 'ftp' === $provider_type ) {
			return \sprintf(
				/* translators: 1: PHP extension name (ftp), 2: HTML link to documentation. */
				\__(
					'FTP storage is not available on this server because the PHP %1$s extension is not installed. Ask your host to enable it, or see %2$s for setup steps (Docker, custom images, and other environments).',
					'backupridge'
				),
				$extension,
				$docs_link
			);
		}

		return \sprintf(
			/* translators: 1: PHP extension name (ssh2), 2: HTML link to documentation. */
			\__(
				'SFTP storage is not available on this server because the PHP %1$s extension is not installed. Ask your host to enable it, or see %2$s for setup steps (Docker, custom images, and other environments).',
				'backupridge'
			),
			$extension,
			$docs_link
		);
	}

	/**
	 * Plain-text unavailable message (no HTML) for JSON/AJAX responses.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key (ftp or sftp).
	 * @return string Translated message.
	 */
	public static function get_unavailable_message_plain( string $provider_type ): string {
		$extension = self::get_required_extension_name( $provider_type );
		$docs_url  = self::get_requirements_docs_url();

		if ( 'ftp' === $provider_type ) {
			return \sprintf(
				/* translators: 1: PHP extension name (ftp), 2: documentation URL. */
				\__(
					'FTP storage is not available on this server because the PHP %1$s extension is not installed. See %2$s for setup steps.',
					'backupridge'
				),
				$extension,
				$docs_url
			);
		}

		return \sprintf(
			/* translators: 1: PHP extension name (ssh2), 2: documentation URL. */
			\__(
				'SFTP storage is not available on this server because the PHP %1$s extension is not installed. See %2$s for setup steps.',
				'backupridge'
			),
			$extension,
			$docs_url
		);
	}

	/**
	 * Data for admin UI (localized script + template).
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Host requirement status for FTP/SFTP.
	 */
	public static function get_admin_localize_data(): array {
		$providers = [];
		foreach ( self::EXTENSION_DEPENDENT_TYPES as $type ) {
			$available          = self::is_provider_type_host_available( $type );
			$providers[ $type ] = [
				'available'       => $available,
				'extension'       => self::get_required_extension_name( $type ),
				'message'         => $available ? '' : self::get_unavailable_message_plain( $type ),
				'cardHint'        => $available ? '' : self::get_card_hint( $type ),
			];
		}

		$unavailable = self::get_unavailable_provider_types();

		return [
			'requirementsUrl' => self::get_requirements_docs_url(),
			'providers'       => $providers,
			'anyUnavailable'  => ! empty( $unavailable ),
			'noticeHtml'      => self::get_notice_html(),
		];
	}

	/**
	 * Short hint shown on disabled provider cards in the modal.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type ftp or sftp.
	 * @return string Translated hint.
	 */
	public static function get_card_hint( string $provider_type ): string {
		$extension = self::get_required_extension_name( $provider_type );
		return \sprintf(
			/* translators: %s: PHP extension name (ftp or ssh2). */
			\__( 'Requires PHP %s extension', 'backupridge' ),
			$extension
		);
	}

	/**
	 * Notice HTML for the storage modal when any protocol provider is blocked.
	 *
	 * @since 1.0.0
	 *
	 * @return string Empty when all protocol providers are available; otherwise safe HTML.
	 */
	public static function get_notice_html(): string {
		$unavailable = self::get_unavailable_provider_types();
		if ( empty( $unavailable ) ) {
			return '';
		}

		$labels = [
			'ftp'  => \__( 'FTP', 'backupridge' ),
			'sftp' => \__( 'SFTP', 'backupridge' ),
		];
		$names  = [];
		foreach ( $unavailable as $type ) {
			if ( isset( $labels[ $type ] ) ) {
				$names[] = $labels[ $type ];
			}
		}
		$list = implode( ', ', $names );
		$docs = self::get_requirements_docs_url();

		$message = \sprintf(
			/* translators: 1: comma-separated provider names (FTP, SFTP), 2: start of link HTML, 3: end link tag. */
			\__(
				'%1$s cannot be added on this server because required PHP extensions are missing. %2$sLearn what is required and how to enable them%3$s.',
				'backupridge'
			),
			$list,
			'<a href="' . \esc_url( $docs ) . '" target="_blank" rel="noopener noreferrer">',
			'</a>'
		);

		return '<div class="backupridge-info-box backupridge-storage-host-requirements-notice" role="note">'
			. '<span class="dashicons dashicons-info backupridge-storage-host-requirements-notice__icon" aria-hidden="true"></span>'
			. '<div class="backupridge-info-box__content"><p class="backupridge-storage-host-requirements-notice__text">'
			. \wp_kses(
				$message,
				[
					'a' => [
						'href'   => true,
						'target' => true,
						'rel'    => true,
					],
				]
			)
			. '</p></div></div>';
	}
}
