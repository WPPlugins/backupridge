<?php
/**
 * WordPress-routed download handler for proxy-mode backups.
 *
 * Replaces the former standalone `download-file.php` gateway. Downloads are
 * served through `admin-post.php` (action `backupridge_download`), so the
 * request always runs inside a fully-loaded WordPress: there is no directly
 * accessible plugin entry point and no hand-rolled `ABSPATH` definition.
 *
 * `admin-post.php` lives under `wp-admin/`, where PHP execution is always
 * permitted — this also serves the original goal of the gateway (hosts that
 * disable PHP under `wp-content/uploads`).
 *
 * Authorization is the time-limited capability token issued by
 * {@see DirectDownloadManager::prepare()} and stored server-side in a
 * transient; the `f` request parameter only selects a key from that
 * server-controlled file map.
 *
 * @package BackupRidge
 * @since   1.28.2
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams archives via readfile() (binary passthrough); WP_Filesystem buffers whole files in memory.
// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit required for large download streams.

/**
 * Serves tokenized backup downloads via admin-post.php.
 *
 * @since 1.28.2
 */
class DownloadRequestHandler {

	/**
	 * The admin-post.php action name for download requests.
	 *
	 * @var string
	 */
	public const ACTION = 'backupridge_download';

	/**
	 * Transient key prefix for the per-token download manifest.
	 *
	 * @var string
	 */
	public const TRANSIENT_PREFIX = 'backupridge_dl_';

	/**
	 * Register the admin-post hooks.
	 *
	 * Both the logged-in and logged-out variants point at the same handler:
	 * the capability token (not the WordPress session) authorizes the download,
	 * matching the prior gateway behavior and the symlink/hardlink URLs.
	 *
	 * @since 1.28.2
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle' ] );
		\add_action( 'admin_post_nopriv_' . self::ACTION, [ self::class, 'handle' ] );
	}

	/**
	 * Handle an admin-post download request.
	 *
	 * @since 1.28.2
	 *
	 * @return void
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorized by the time-limited capability token validated against a server-side transient below.
		$token = self::parse_token_from_query( $_GET );
		if ( 32 !== strlen( $token ) ) {
			self::respond( 400, 'Bad request' );
		}

		$manifest = \get_transient( self::TRANSIENT_PREFIX . $token );
		if ( ! is_array( $manifest ) || empty( $manifest['files'] ) || ! is_array( $manifest['files'] ) ) {
			self::respond( 403, 'Forbidden' );
		}

		if ( isset( $manifest['expires'] ) && time() > (int) $manifest['expires'] ) {
			self::respond( 410, 'Expired' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token-validated above; $requested only selects a key from the server-side file map.
		$raw_file  = isset( $_GET['f'] ) ? \sanitize_text_field( \wp_unslash( (string) $_GET['f'] ) ) : '';
		$requested = '' !== $raw_file ? basename( $raw_file ) : '';
		if ( '' === $requested || ! isset( $manifest['files'][ $requested ] ) ) {
			self::respond( 404, 'Not found' );
		}

		$path = (string) $manifest['files'][ $requested ];

		// Defense-in-depth: even though the map is server-controlled, confine the
		// streamed file to the manifest's backup root (realpath() follows symlinks).
		$root = isset( $manifest['root'] ) ? (string) $manifest['root'] : '';
		if ( '' !== $root && ! self::is_within_root( $path, $root ) ) {
			self::respond( 404, 'File not available' );
		}

		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			self::respond( 404, 'File not available' );
		}

		self::echo_download_token_cookie();
		self::stream_file( $path, $requested );
	}

	/**
	 * Build the public admin-post.php URL for a download (without per-file args).
	 *
	 * @since 1.28.2
	 *
	 * @param string $token Capability token.
	 *
	 * @return string Absolute URL ending in `?action=...&t=token`.
	 */
	public static function build_url( string $token ): string {
		return \add_query_arg(
			[
				'action' => self::ACTION,
				't'      => $token,
			],
			\admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Normalize a download token from query parameters.
	 *
	 * @since 1.28.2
	 *
	 * @param array<string, mixed> $query Request query parameters.
	 *
	 * @return string Hex token, or shorter string when invalid.
	 */
	public static function parse_token_from_query( array $query ): string {
		$raw_token = isset( $query['t'] ) ? (string) $query['t'] : '';
		if ( '' === $raw_token && isset( $query['token'] ) ) {
			$raw_token = (string) $query['token'];
		}

		return (string) preg_replace( '/[^a-f0-9]/', '', $raw_token );
	}

	/**
	 * Whether a path resolves to a location inside the given root directory.
	 *
	 * Resolves both operands with realpath() (which follows symbolic links), so a
	 * path escaping the backup tree via a symlink or `..` segment is rejected.
	 * Separator-normalized for cross-platform comparison.
	 *
	 * @since 1.28.2
	 *
	 * @param string $path Candidate file or directory path.
	 * @param string $root Directory the path must reside within.
	 *
	 * @return bool True when $path is $root or a descendant of it.
	 */
	private static function is_within_root( string $path, string $root ): bool {
		$rp_path = realpath( $path );
		$rp_root = realpath( $root );
		if ( false === $rp_path || false === $rp_root ) {
			return false;
		}
		$rp_path = str_replace( '\\', '/', $rp_path );
		$rp_root = rtrim( str_replace( '\\', '/', $rp_root ), '/' ) . '/';

		return 0 === strncmp( $rp_path . '/', $rp_root, strlen( $rp_root ) );
	}

	/**
	 * Echo back the client-supplied download_token as a cookie so the browser
	 * can detect that the download response has arrived and dismiss the toast.
	 *
	 * @since 1.28.2
	 *
	 * @return void
	 */
	private static function echo_download_token_cookie(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Opaque UI correlation value echoed verbatim; not an authorization input.
		$raw = isset( $_GET['download_token'] ) ? \sanitize_text_field( \wp_unslash( (string) $_GET['download_token'] ) ) : '';
		if ( '' === $raw || strlen( $raw ) > 64 ) {
			return;
		}
		if ( headers_sent() ) {
			return;
		}
		\setcookie(
			'backupridge_download',
			$raw,
			[
				'expires'  => time() + 300,
				'path'     => '/',
				'secure'   => \is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			]
		);
	}

	/**
	 * Stream a file to the client and terminate the request.
	 *
	 * @since 1.28.2
	 *
	 * @param string $path     Absolute path to the archive on disk.
	 * @param string $filename Suggested download filename.
	 *
	 * @return void
	 */
	private static function stream_file( string $path, string $filename ): void {
		set_time_limit( 0 );
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$size         = (int) filesize( $path );
		$ext          = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$content_type = 'application/octet-stream';
		if ( 'zip' === $ext ) {
			$content_type = 'application/zip';
		} elseif ( 'tar' === $ext ) {
			$content_type = 'application/x-tar';
		} elseif ( 'gz' === $ext || 'tgz' === $ext ) {
			$content_type = 'application/gzip';
		}

		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . $size );
		header( 'Cache-Control: no-cache, must-revalidate' );
		header( 'X-Accel-Buffering: no' );
		// Reduce token-in-URL leakage (M-1): never send this URL as a referrer and keep it out
		// of search indexes if it is ever exposed in a log, sitemap, or shared link.
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		readfile( $path );
		exit;
	}

	/**
	 * Send an error response and stop execution.
	 *
	 * @since 1.28.2
	 *
	 * @param int    $status  HTTP status code.
	 * @param string $message Plain-text response body.
	 *
	 * @return void
	 */
	private static function respond( int $status, string $message ): void {
		\status_header( $status );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		echo \esc_html( $message );
		exit;
	}
}
