<?php
/**
 * Archive manager for selecting and managing archive handlers
 *
 * Selects the appropriate archive handler based on format and availability.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Archive handler temp file cleanup requires direct I/O.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

use BackupRidge\Contracts\ArchiveHandlerInterface;
use BackupRidge\Utils\HostEnvironmentSnapshot;

/**
 * Manages archive handler selection and creation
 *
 *
 * @since 1.0.0
 */
class ArchiveManager {

	/**
	 * Temporary directory for archives
	 *
	 * @var string
	 */
	private string $tmp_dir;

	/**
	 * Cached system zip binary path
	 *
	 * @var string|null
	 */
	private static ?string $cached_zip_binary = null;

	/**
	 * Constructor
	 *
	 * @param string $tmp_dir Temporary directory path.
	 */
	public function __construct( string $tmp_dir ) {
		$this->tmp_dir = $tmp_dir;
	}

	/**
	 * Get archive handler for the specified format
	 *
	 *
	 * @param string $format Archive format ('zip', 'tar.gz', etc.).
	 * @return ArchiveHandlerInterface Archive handler instance.
	 * @throws \RuntimeException If no suitable handler is available.
	 */
	public function get_handler( string $format = 'zip' ): ArchiveHandlerInterface {
		$cache_key = 'backupridge_archive_handler_cache';
		$cached    = get_transient( $cache_key );

		if ( $cached && isset( $cached[ $format ] ) ) {
			$class = $cached[ $format ];
			if ( class_exists( $class ) ) {
				$max_size = $this->get_max_size();
				// Handle different constructor signatures.
				if ( BinZipHandler::class === $class ) {
					$zip_binary = self::find_system_zip();
					if ( $zip_binary ) {
						return new BinZipHandler( $max_size, $zip_binary );
					}
					// Binary not found, fall through to re-detect.
				} elseif ( ZipArchiveHandler::class === $class ) {
					return new ZipArchiveHandler( $max_size, $this->get_compression_level() );
				} else {
					return new $class( $max_size );
				}
			}
		}

		$handler = $this->detect_handler( $format );
		$class   = get_class( $handler );

		// Cache the result.
		$cache            = is_array( $cached ) ? $cached : [];
		$cache[ $format ] = $class;
		set_transient( $cache_key, $cache, DAY_IN_SECONDS );

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log( \sprintf( 'BackupRidge: Selected archive handler: %s for format %s', $class, $format ) );
		}

		return $handler;
	}

	/**
	 * Detect the best available handler for the given format
	 *
	 * The plugin does not install zip extensions or system packages. It checks all known
	 * handlers and selects the first that is available and functional. For zip format:
	 * ZipArchive (PHP extension) first, then BinZip (system zip), then PclZip (WordPress
	 * core) as last fallback so a default WP install always has at least one handler.
	 *
	 *
	 * @param string $format Archive format.
	 * @return ArchiveHandlerInterface Archive handler instance.
	 * @throws \RuntimeException If no suitable handler is available.
	 */
	private function detect_handler( string $format ): ArchiveHandlerInterface {
		$max_size    = $this->get_max_size();
		$max_size_mb = round( $max_size / 1024 / 1024, 2 );

		if ( 'zip' === $format ) {
			$this->ensure_tmp_dir_writable();

			// Priority 1: ZipArchiveHandler (PHP zip extension — preferred: native, fast).
			if ( class_exists( '\ZipArchive' ) && $this->test_zip_archive() ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( \sprintf( 'BackupRidge: Selected ZipArchiveHandler with max_size=%s MB', $max_size_mb ) );
				}
				return new ZipArchiveHandler( $max_size, $this->get_compression_level() );
			}

			// Priority 2: BinZipHandler (system zip command).
			$zip_binary = self::find_system_zip();
			if ( $zip_binary ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( \sprintf( 'BackupRidge: Selected BinZipHandler with max_size=%s MB', $max_size_mb ) );
				}
				return new BinZipHandler( $max_size, $zip_binary );
			}

			// Priority 3: PclZipHandler (WordPress core — last fallback; always on default WP).
			if ( $this->test_pclzip() ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( \sprintf( 'BackupRidge: Selected PclZipHandler with max_size=%s MB', $max_size_mb ) );
				}
				return new PclZipHandler( $max_size );
			}

			delete_transient( 'backupridge_archive_handler_cache' );
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Path to the backup temporary directory. */
					\__( 'No suitable archive handler available for format zip. WordPress includes PclZip by default; if this error appears, the backup temporary directory may not be writable (%s) or the WordPress installation may be incomplete.', 'backupridge' ),
					$this->tmp_dir
				)
			);
		}

		if ( 'tar.gz' === $format ) {
			if ( class_exists( '\PharData' ) ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log( \sprintf( 'BackupRidge: Selected TarGzHandler with max_size=%s MB', $max_size_mb ) );
				}
				return new TarGzHandler( $max_size );
			}

			throw new \RuntimeException(
				\__( 'No suitable archive handler available for format tar.gz. PharData extension required.', 'backupridge' )
			);
		}

		throw new \RuntimeException(
			sprintf(
				/* translators: %s: Archive format */
				\__( 'Unsupported archive format: %s', 'backupridge' ),
				$format
			)
		);
	}

	/**
	 * Describe why a slower archive handler is in use, for the backup log.
	 *
	 * The native handlers (PHP ZipArchive, then the system zip binary) are tried
	 * first; both are fast. Only when neither is available does the plugin fall back
	 * to PclZip, a pure-PHP implementation that is significantly slower on large
	 * sites. This surfaces that fallback — and the specific reason for it — so the
	 * operator can act (e.g. ask the host to enable the PHP zip extension) instead of
	 * silently getting slow backups (#260). Returns an empty string for the fast
	 * handlers (no notice needed).
	 *
	 * @since 1.0.0
	 *
	 * @param ArchiveHandlerInterface $handler Selected handler.
	 * @return string Human-readable notice, or '' when a fast handler is in use.
	 */
	public function describe_selected_handler( ArchiveHandlerInterface $handler ): string {
		if ( ! $handler instanceof PclZipHandler ) {
			return '';
		}

		$reasons = [];
		if ( ! class_exists( '\ZipArchive' ) ) {
			$reasons[] = \__( 'the PHP zip extension (ZipArchive) is not installed', 'backupridge' );
		} else {
			$reasons[] = \__( 'the PHP ZipArchive extension failed a functional self-test (the backup temp directory may not be writable)', 'backupridge' );
		}
		if ( null === self::find_system_zip() ) {
			$reasons[] = \__( 'no system zip binary was found', 'backupridge' );
		}

		return \sprintf(
			/* translators: %s: reason(s) the faster archive handlers are unavailable. */
			\__( 'Using the PclZip (pure-PHP) archive handler because %s. This fallback is much slower on large sites; ask your host to enable the PHP zip extension for faster backups.', 'backupridge' ),
			\implode( \__( ' and ', 'backupridge' ), $reasons )
		);
	}

	/**
	 * Ensure the temporary directory exists and is writable (for handler tests and archive creation).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function ensure_tmp_dir_writable(): void {
		if ( '' === $this->tmp_dir ) {
			return;
		}
		if ( ! is_dir( $this->tmp_dir ) && function_exists( 'wp_mkdir_p' ) ) {
			wp_mkdir_p( $this->tmp_dir );
		}
	}

	/**
	 * Test if ZipArchive is available and functional
	 *
	 *
	 * @return bool True if ZipArchive works, false otherwise.
	 */
	private function test_zip_archive(): bool {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return false;
		}

		try {
			$test_file = $this->tmp_dir . '/test_zip_' . uniqid() . '.zip';
			$zip       = new \ZipArchive();
			$result    = $zip->open( $test_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );

			if ( true !== $result ) {
				return false;
			}

			// Add test content.
			$zip->addFromString( 'test.txt', 'test content' );
			$zip->close();

			// Verify archive can be read back.
			$zip2    = new \ZipArchive();
			$result2 = $zip2->open( $test_file, \ZipArchive::RDONLY );

			if ( true !== $result2 ) {
				@unlink( $test_file );
				return false;
			}

			$content = $zip2->getFromName( 'test.txt' );
			$zip2->close();

			// Clean up.
			@unlink( $test_file );

			return 'test content' === $content;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Test if PclZip is available and functional
	 *
	 *
	 * @return bool True if PclZip works, false otherwise.
	 */
	private function test_pclzip(): bool {
		$pclzip_file = ABSPATH . 'wp-admin/includes/class-pclzip.php';
		if ( ! file_exists( $pclzip_file ) ) {
			return false;
		}

		try {
			require_once $pclzip_file;

			if ( ! class_exists( 'PclZip' ) ) {
				return false;
			}

			$test_file = $this->tmp_dir . '/test_pclzip_' . uniqid() . '.zip';
			$archive   = new \PclZip( $test_file );

			// Add test content.
			$result = $archive->create( [ 'test content' ], PCLZIP_OPT_ADD_PATH, 'test.txt' );

			if ( 0 === $result ) {
				return false;
			}

			// Verify archive can be read back.
			$list = $archive->listContent();
			@unlink( $test_file );

			return ! empty( $list );
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Find system zip binary
	 *
	 *
	 * @return string|null Path to zip binary, or null if not found.
	 */
	private static function find_system_zip(): ?string {
		// Use cached result if available.
		if ( null !== self::$cached_zip_binary ) {
			if ( self::$cached_zip_binary ) {
				return self::$cached_zip_binary;
			}
			return null;
		}

		$candidates = [
			'/usr/bin/zip',
			'/usr/local/bin/zip',
			'/bin/zip',
		];


		foreach ( $candidates as $candidate ) {
			if ( is_executable( $candidate ) ) {
				self::$cached_zip_binary = $candidate;
				return $candidate;
			}
		}

		self::$cached_zip_binary = '';
		return null;
	}

	/**
	 * Get maximum archive size in bytes
	 *
	 *
	 * @return int Maximum size in bytes (minimum 25MB enforced).
	 */
	private function get_max_size(): int {
		$settings    = get_option( 'backupridge_settings', [] );
		$max_size_mb = (int) ( $settings['archive_max_size_mb'] ?? 100 );

		$max_size_mb = max( 25, $max_size_mb );

		return $max_size_mb * 1024 * 1024;
	}

	/**
	 * Get compression level (0-9) from settings.
	 *
	 * @return int Compression level (default 5).
	 */
	private function get_compression_level(): int {
		$settings = get_option( 'backupridge_settings', [] );
		$level    = (int) ( $settings['compression_level'] ?? 5 );
		return max( 0, min( 9, $level ) );
	}

	/**
	 * Generate manifest file
	 *
	 *
	 * @param array $job Job data array.
	 * @return string Path to manifest file.
	 * @throws \RuntimeException If manifest cannot be written.
	 */
	public function generate_manifest( array $job ): string {
		$manifest = [
			'plugin_version'    => defined( 'BACKUPRIDGE_VERSION' ) ? BACKUPRIDGE_VERSION : '1.0.0',
			'wp_version'        => function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : 'unknown',
			'php_version'       => PHP_VERSION,
			'created_at'        => gmdate( 'c' ),
			'site_url'          => function_exists( 'get_site_url' ) ? get_site_url() : '',
			'site_path'         => defined( 'ABSPATH' ) ? ABSPATH : '',
			'db_name'           => defined( 'DB_NAME' ) ? DB_NAME : '',
			'db_prefix'         => $GLOBALS['table_prefix'] ?? 'wp_',
			'backup_components' => $job['backup_components'] ?? [],
			'archives'          => [],
			'total_size'        => 0,
			'note'              => $job['note'] ?? '',
			'host_environment'  => HostEnvironmentSnapshot::capture(),
		];

		// Process archives.
		$archives = $job['archives'] ?? [];
		foreach ( $archives as $archive_path ) {
			$filename = basename( $archive_path );
			$size     = file_exists( $archive_path ) ? filesize( $archive_path ) : 0;
			$checksum = file_exists( $archive_path ) ? hash_file( 'sha256', $archive_path ) : '';

			$manifest['archives'][] = [
				'filename'        => $filename,
				'size'            => $size,
				'checksum_sha256' => $checksum,
			];

			$manifest['total_size'] += $size;
		}

		// Write manifest file.
		$job_name      = $job['backup_name'] ?? $job['name'] ?? $job['id'] ?? 'backup';
		$manifest_path = $this->tmp_dir . '/' . $job_name . '_manifest.json';
		$json          = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		if ( false === $json ) {
			throw new \RuntimeException(
				\__( 'Failed to encode manifest JSON', 'backupridge' )
			);
		}

		$written = file_put_contents( $manifest_path, $json );

		if ( false === $written ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: Manifest file path */
					\__( 'Failed to write manifest file: %s', 'backupridge' ),
					$manifest_path
				)
			);
		}

		return $manifest_path;
	}
}
