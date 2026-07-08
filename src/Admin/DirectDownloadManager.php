<?php
/**
 * Creates temporary, web-accessible download directories so the web server
 * can serve backup archives directly — bypassing PHP entirely during the
 * actual file transfer. This is the only reliable approach on hosts with
 * hard PHP memory / execution-time limits.
 *
 * Security: the directory name includes a 128-bit random token; directory
 * listing is disabled via .htaccess; files are cleaned up within one hour.
 *
 * Fallback chain: symlink → hardlink → WordPress-routed handler
 * ({@see DownloadRequestHandler}, served via admin-post.php). The proxy path
 * never writes PHP into the uploads directory; the file map lives server-side
 * in a transient.
 *
 * @package BackupRidge
 * @since 1.20.12
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Direct filesystem ops required for symlinks and temp download dirs.

/**
 * Manages temporary download directories for direct web-server file serving.
 *
 * @since 1.20.12
 */
class DirectDownloadManager {

	/**
	 * Subdirectory name under the backupridge base for temporary download dirs.
	 *
	 * @var string
	 */
	private const DOWNLOADS_SUBDIR = 'downloads';

	/**
	 * Maximum age of a download directory before cleanup (seconds).
	 *
	 * @var int
	 */
	private const MAX_AGE_SECONDS = 3600;

	/**
	 * Prepare direct download URLs for a set of archive files.
	 *
	 * Creates a temporary directory with symlinks (or fallbacks) and returns
	 * browser-accessible URLs that the web server will serve directly.
	 *
	 * @since 1.20.12
	 *
	 * @param array<string> $file_paths Absolute paths to archive files on disk.
	 *
	 * @return array{urls: array<string, string>, token: string, method: string, error: string}
	 */
	public function prepare( array $file_paths ): array {
		$result = [
			'urls'   => [],
			'token'  => '',
			'method' => '',
			'error'  => '',
		];

		$valid_paths = $this->validate_paths( $file_paths );
		if ( empty( $valid_paths ) ) {
			$result['error'] = 'No readable archive files found.';
			return $result;
		}

		$token  = \bin2hex( \random_bytes( 16 ) );
		$parent = $this->get_backupridge_parent_dir();
		if ( '' === $parent ) {
			$result['error'] = 'Could not resolve downloads base directory.';
			return $result;
		}
		$base_dir = $parent . '/' . self::DOWNLOADS_SUBDIR;
		$dir      = $base_dir . '/' . $token;

		if ( ! \wp_mkdir_p( $dir ) ) {
			$result['error'] = 'Could not create download directory.';
			return $result;
		}

		$this->protect_base_dir( $base_dir );
		$this->write_htaccess( $dir );
		$this->write_index_html( $dir );

		// with zero PHP. When unavailable, fall back to the WordPress-routed handler
		// (admin-post.php) — always available, no standalone entry point.
		$method = $this->create_file_links( $dir, $valid_paths );
		if ( '' === $method ) {
			$method = 'proxy';
		}

		$urls = [];
		if ( 'proxy' === $method ) {
			$handler_url = DownloadRequestHandler::build_url( $token );
			foreach ( $valid_paths as $path ) {
				$name          = \basename( $path );
				$urls[ $name ] = \add_query_arg( 'f', \rawurlencode( $name ), $handler_url );
			}
		} else {
			$base_url = $this->get_base_url( $base_dir, $token );
			if ( '' === $base_url ) {
				$this->remove_directory( $dir );
				$result['error'] = 'Could not resolve downloads URL.';
				return $result;
			}
			foreach ( $valid_paths as $path ) {
				$name          = \basename( $path );
				$urls[ $name ] = $base_url . '/' . \rawurlencode( $name );
			}
		}

		$result['urls']   = $urls;
		$result['token']  = $token;
		$result['method'] = $method;

		// Server-side download manifest consumed by DownloadRequestHandler. Storing the
		// file map in a transient (not a file under uploads) keeps authorization data out
		// of the web root and means no PHP is ever written to the uploads directory.
		\set_transient(
			'backupridge_dl_' . $token,
			[
				'files'   => $this->build_file_map( $valid_paths ),
				'root'    => $parent,
				'expires' => time() + self::MAX_AGE_SECONDS,
			],
			self::MAX_AGE_SECONDS
		);

		return $result;
	}

	/**
	 * Build a basename => absolute-path map for the download manifest.
	 *
	 * @since 1.28.2
	 *
	 * @param array<string> $paths Validated archive paths.
	 *
	 * @return array<string, string>
	 */
	private function build_file_map( array $paths ): array {
		$map = [];
		foreach ( $paths as $path ) {
			$map[ \basename( $path ) ] = $path;
		}
		return $map;
	}

	/**
	 * Clean up expired download directories.
	 *
	 * Called on a wp-cron hook and on admin_init as a safety net.
	 *
	 * @since 1.20.12
	 *
	 * @return int Number of directories removed.
	 */
	public function cleanup_expired(): int {
		$base_dir = $this->get_base_dir();
		if ( ! \is_dir( $base_dir ) ) {
			return 0;
		}

		$removed = 0;
		$now     = time();
		$entries = \scandir( $base_dir );
		if ( false === $entries ) {
			return 0;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $base_dir . '/' . $entry;
			if ( ! \is_dir( $path ) ) {
				continue;
			}
			$age = $now - (int) \filemtime( $path );
			if ( $age > self::MAX_AGE_SECONDS ) {
				$this->remove_directory( $path );
				\delete_transient( 'backupridge_dl_' . $entry );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Get the base directory for all temporary download dirs.
	 *
	 * Uses the same backupridge parent path as the rest of the plugin
	 * (e.g. wp-content/backupridge/downloads/).
	 *
	 * @since 1.20.12
	 *
	 * @return string Absolute path.
	 */
	private function get_base_dir(): string {
		$parent = $this->get_backupridge_parent_dir();
		return '' !== $parent ? $parent . '/' . self::DOWNLOADS_SUBDIR : '';
	}

	/**
	 * Resolve the backupridge parent directory using the same logic as the
	 * rest of the plugin (settings → uploads-based fallback).
	 *
	 * @since 1.20.12
	 *
	 * @return string Absolute path to the backupridge directory.
	 */
	private function get_backupridge_parent_dir(): string {
		if ( \function_exists( 'backupridge_get_default_local_backup_path' ) ) {
			$path = \backupridge_get_default_local_backup_path();
			if ( '' !== $path ) {
				return $path;
			}
		}
		if ( \function_exists( 'backupridge_get_uploads_basedir' ) ) {
			$basedir = \backupridge_get_uploads_basedir();
			if ( '' !== $basedir ) {
				return $basedir . '/backupridge';
			}
		}
		return '';
	}

	/**
	 * Build the public URL for a token directory.
	 *
	 * Computes the path relative to WP_CONTENT_DIR so content_url()
	 * produces the correct URL regardless of custom backup paths.
	 *
	 * @since 1.20.12
	 *
	 * @param string $base_dir Absolute path to the downloads base dir.
	 * @param string $token    Random directory token.
	 *
	 * @return string Public URL.
	 */
	private function get_base_url( string $base_dir, string $token ): string {
		if ( ! \function_exists( 'wp_upload_dir' ) ) {
			return '';
		}
		$upload_dir = \wp_upload_dir();
		$baseurl    = isset( $upload_dir['baseurl'] ) ? (string) $upload_dir['baseurl'] : '';
		$basedir    = isset( $upload_dir['basedir'] ) ? \wp_normalize_path( (string) $upload_dir['basedir'] ) : '';
		$base_norm  = \wp_normalize_path( $base_dir );
		if ( '' === $baseurl || '' === $basedir || ! str_starts_with( $base_norm . '/', rtrim( $basedir, '/' ) . '/' ) ) {
			return '';
		}

		$relative = ltrim( substr( $base_norm, strlen( rtrim( $basedir, '/' ) ) ), '/\\' );
		return rtrim( $baseurl, '/' ) . '/' . $relative . '/' . $token;
	}

	/**
	 * Ensure the base downloads directory blocks directory listing only.
	 *
	 * Token subdirectories use their own .htaccess with Require all granted.
	 * Do not use Require all denied here — on Apache 2.4 it is merged with
	 * child rules and blocks every file under downloads/, including proxy URLs.
	 *
	 * @since 1.20.12
	 *
	 * @param string $base_dir Base downloads directory.
	 *
	 * @return void
	 */
	private function protect_base_dir( string $base_dir ): void {
		$htaccess = $base_dir . '/.htaccess';
		$rules    = $this->get_base_dir_htaccess_rules();
		if ( ! \is_file( $htaccess ) ) {
			file_put_contents( $htaccess, $rules );
		} elseif ( $this->base_dir_htaccess_blocks_subdirs( $htaccess ) ) {
			file_put_contents( $htaccess, $rules );
		}
		$index = $base_dir . '/index.html';
		if ( ! \is_file( $index ) ) {
			file_put_contents( $index, '' );
		}
	}

	/**
	 * .htaccess rules for the downloads base directory (listing only).
	 *
	 * @since 1.23.27
	 *
	 * @return string
	 */
	private function get_base_dir_htaccess_rules(): string {
		return "Options -Indexes\n";
	}

	/**
	 * Whether an existing base .htaccess denies all HTTP access (legacy bug).
	 *
	 * @since 1.23.27
	 *
	 * @param string $htaccess_path Absolute path to .htaccess.
	 *
	 * @return bool
	 */
	private function base_dir_htaccess_blocks_subdirs( string $htaccess_path ): bool {
		$content = (string) file_get_contents( $htaccess_path );
		if ( '' === $content ) {
			return false;
		}
		return false !== strpos( $content, 'Require all denied' )
			|| false !== strpos( $content, 'Deny from all' );
	}

	/**
	 * Filter paths to only those that exist and are readable.
	 *
	 * @since 1.20.12
	 *
	 * @param array<string> $paths File paths.
	 *
	 * @return array<string> Valid paths.
	 */
	private function validate_paths( array $paths ): array {
		$valid = [];
		foreach ( $paths as $path ) {
			if ( \is_string( $path ) && \is_file( $path ) && \is_readable( $path ) ) {
				$valid[] = $path;
			}
		}
		return $valid;
	}

	/**
	 * Write .htaccess to prevent directory listing but allow file access.
	 *
	 * @since 1.20.12
	 *
	 * @param string $dir Directory path.
	 *
	 * @return void
	 */
	private function write_htaccess( string $dir ): void {
		// Referrer-Policy / X-Robots-Tag reduce token-in-URL leakage (M-1) for downloads served
		// directly by the web server (symlink method), which PHP response headers cannot reach.
		$htaccess = "Options -Indexes\n"
			. "<IfModule mod_headers.c>\n"
			. "  <FilesMatch \"\\.(zip|tar|tgz|gz)$\">\n"
			. "    Header set Content-Disposition \"attachment\"\n"
			. "    Header set Referrer-Policy \"no-referrer\"\n"
			. "    Header set X-Robots-Tag \"noindex, nofollow\"\n"
			. "  </FilesMatch>\n"
			. "</IfModule>\n"
			. "<IfModule mod_authz_core.c>\n"
			. "  Require all granted\n"
			. "</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n"
			. "  Order allow,deny\n"
			. "  Allow from all\n"
			. "</IfModule>\n";
		file_put_contents( $dir . '/.htaccess', $htaccess );
	}

	/**
	 * Write an empty index.html as a fallback against directory listing.
	 *
	 * @since 1.20.12
	 *
	 * @param string $dir Directory path.
	 *
	 * @return void
	 */
	private function write_index_html( string $dir ): void {
		file_put_contents( $dir . '/index.html', '' );
	}

	/**
	 * Try to create symlinks or hardlinks to archive files.
	 *
	 * @since 1.20.12
	 *
	 * @param string        $dir   Temp directory.
	 * @param array<string> $paths Archive paths.
	 *
	 * @return string 'symlink', 'hardlink', or '' on failure.
	 */
	private function create_file_links( string $dir, array $paths ): string {
		if ( $this->try_symlinks( $dir, $paths ) ) {
			return 'symlink';
		}
		if ( $this->try_hardlinks( $dir, $paths ) ) {
			return 'hardlink';
		}
		return '';
	}

	/**
	 * Try to symlink all files into the directory.
	 *
	 * @since 1.20.12
	 *
	 * @param string        $dir   Target directory.
	 * @param array<string> $paths Source file paths.
	 *
	 * @return bool True if all symlinks succeeded.
	 */
	private function try_symlinks( string $dir, array $paths ): bool {
		if ( ! \function_exists( 'symlink' ) ) {
			return false;
		}

		$success = false;

		return $success;
	}

	/**
	 * Try to hardlink all files into the directory.
	 *
	 * @since 1.20.12
	 *
	 * @param string        $dir   Target directory.
	 * @param array<string> $paths Source file paths.
	 *
	 * @return bool True if all hardlinks succeeded.
	 */
	private function try_hardlinks( string $dir, array $paths ): bool {
		if ( ! \function_exists( 'link' ) ) {
			return false;
		}

		$success = false;

		return $success;
	}

	/**
	 * Remove symlinks/hardlinks from a directory (but keep .htaccess, index.html).
	 *
	 * @since 1.20.12
	 *
	 * @param string $dir Directory.
	 *
	 * @return void
	 */
	private function remove_links_in_dir( string $dir ): void {
		$entries = \scandir( $dir );
		if ( false === $entries ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || '.htaccess' === $entry || 'index.html' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( \is_link( $path ) || \is_file( $path ) ) {
				\unlink( $path );
			}
		}
	}

	/**
	 * Recursively remove a download directory and all its contents.
	 *
	 * @since 1.20.12
	 *
	 * @param string $dir Directory to remove.
	 *
	 * @return void
	 */
	private function remove_directory( string $dir ): void {
		if ( ! \is_dir( $dir ) ) {
			return;
		}
		$entries = \scandir( $dir );
		if ( false === $entries ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( \is_link( $path ) ) {
				\unlink( $path );
			} elseif ( \is_dir( $path ) ) {
				$this->remove_directory( $path );
			} else {
				\unlink( $path );
			}
		}
		\rmdir( $dir );
	}
}
