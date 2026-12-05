<?php
/**
 * Global helper functions for BackupRidge.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional debug logging when BACKUPRIDGE_DEBUG is set.

/**
 * Log a message to PHP error_log when BACKUPRIDGE_DEBUG is enabled.
 *
 * Use for diagnosing resumption, cron, and archive-part issues. Set BACKUPRIDGE_DEBUG
 * in wp-config.php (or enable WP_DEBUG) to get output in the server error log.
 *
 * @since 1.0.0
 *
 * @param string $message Message to log (prefix "BackupRidge [debug]:" is added).
 * @return void
 */
function backupridge_debug_log( string $message ): void {
	if ( ! ( defined( 'BACKUPRIDGE_DEBUG' ) && BACKUPRIDGE_DEBUG ) || ! function_exists( 'error_log' ) ) {
		return;
	}
	\error_log( 'BackupRidge [debug]: ' . $message );
}

/**
 * Escape and backtick-quote a SQL identifier (table or column name) (M-4).
 *
 * `$wpdb->prepare()` cannot parameterize identifiers, so dynamic table/column names must be
 * escaped by hand. Centralizing it here means a caller can never interpolate a raw identifier
 * by accident. Values must still go through `$wpdb->prepare()` — this is for identifiers only.
 *
 * @since 1.25.8
 *
 * @param string $identifier Table or column name (already validated as a known DB identifier).
 * @return string Backtick-quoted, backtick-escaped identifier, e.g. `column`.
 */
function backupridge_esc_sql_identifier( string $identifier ): string {
	return '`' . \str_replace( '`', '``', $identifier ) . '`';
}

/**
 * Allow-list for {@see wp_kses()} when outputting inline admin icons (Dashicons span or bundled SVG).
 *
 * @since 1.23.7
 *
 * @return array<string, mixed> Map of tag names to allowed attributes for {@see wp_kses()}.
 */
function backupridge_inline_icon_allowed_html(): array {
	return [
		'span'   => [
			'class'       => true,
			'aria-hidden' => true,
		],
		'svg'    => [
			'class'                 => true,
			'xmlns'                 => true,
			'width'                 => true,
			'height'                => true,
			'viewbox'               => true,
			'viewBox'               => true,
			'aria-hidden'           => true,
			'role'                  => true,
			'focusable'             => true,
			'preserveaspectratio'     => true,
			'preserveAspectRatio'     => true,
		],
		'defs'   => [],
		'style'  => [
			'type' => true,
		],
		'path'   => [
			'd'            => true,
			'class'        => true,
			'fill'         => true,
			'fill-rule'    => true,
			'clip-rule'    => true,
			'stroke'       => true,
			'stroke-width' => true,
			'style'        => true,
		],
		'g'      => [
			'class'     => true,
			'fill'      => true,
			'transform' => true,
		],
		'rect'   => [
			'width'  => true,
			'height' => true,
			'x'      => true,
			'y'      => true,
			'rx'     => true,
			'fill'   => true,
		],
		'circle' => [
			'cx'   => true,
			'cy'   => true,
			'r'    => true,
			'fill' => true,
		],
		'title'  => [],
		'lineargradient' => [
			'id'                => true,
			'x1'                => true,
			'y1'                => true,
			'x2'                => true,
			'y2'                => true,
			'gradientunits'     => true,
			'gradientUnits'     => true,
			'gradienttransform' => true,
			'gradientTransform' => true,
		],
		'radialgradient' => [
			'id'                => true,
			'cx'                => true,
			'cy'                => true,
			'r'                 => true,
			'fx'                => true,
			'fy'                => true,
			'gradientunits'     => true,
			'gradientUnits'     => true,
			'gradienttransform' => true,
			'gradientTransform' => true,
		],
		'stop'   => [
			'offset'       => true,
			'stop-color'   => true,
			'stop-opacity' => true,
			'style'        => true,
		],
	];
}

/**
 * Escape inline admin icon HTML (Dashicons span or bundled SVG from templates) for safe output.
 *
 * @since 1.23.7
 *
 * @param string $html Markup from trusted template partials.
 * @return string Escaped HTML safe for admin screens.
 */
function backupridge_escaped_inline_icon_html( string $html ): string {
	return \wp_kses( $html, backupridge_inline_icon_allowed_html() );
}

/**
 * Resolve WordPress uploads base directory for plugin storage.
 *
 * @since 1.23.13
 *
 * @return string Uploads base directory, or empty string when unavailable.
 */
function backupridge_get_uploads_basedir(): string {
	if ( \function_exists( 'wp_get_upload_dir' ) ) {
		$upload = \wp_get_upload_dir();
		if ( ! empty( $upload['basedir'] ) && \is_string( $upload['basedir'] ) ) {
			return \wp_normalize_path( $upload['basedir'] );
		}
	}

	if ( \function_exists( 'wp_upload_dir' ) ) {
		// Request path data without forcing directory creation.
		$upload = \wp_upload_dir( null, false );
		if ( ! empty( $upload['basedir'] ) && \is_string( $upload['basedir'] ) ) {
			return \wp_normalize_path( $upload['basedir'] );
		}
	}

	return '';
}

/**
 * Initialize and return WP_Filesystem instance when available.
 *
 * @since 1.23.13
 *
 * @return object|null WP_Filesystem instance or null when unavailable.
 */
function backupridge_wp_filesystem() {
	if ( ! \function_exists( 'WP_Filesystem' ) ) {
		$filesystem_loader = ABSPATH . 'wp-admin/includes/file.php';
		if ( \file_exists( $filesystem_loader ) ) {
			require_once $filesystem_loader;
		}
	}

	if ( ! \function_exists( 'WP_Filesystem' ) ) {
		return null;
	}

	\WP_Filesystem();
	global $wp_filesystem;

	if ( isset( $wp_filesystem ) && \is_object( $wp_filesystem ) ) {
		return $wp_filesystem;
	}

	return null;
}

/**
 * Get the effective default local backup directory path.
 *
 * Always resolves under uploads/backupridge, with an optional validated subdirectory.
 * Used by BackupEngine, StorageManager, and Settings UI.
 *
 * @since 1.23.13
 *
 * @return string Full path to the default local backup directory.
 */
function backupridge_get_default_local_backup_path(): string {
	$basedir = \backupridge_get_uploads_basedir();
	if ( '' === $basedir ) {
		return '';
	}

	$resolved = $basedir . '/backupridge';
	$settings = \get_option( 'backupridge_settings', [] );
	$raw      = isset( $settings['local_backup_subdirectory'] ) ? \trim( (string) $settings['local_backup_subdirectory'] ) : '';
	if ( '' === $raw ) {
		return $resolved;
	}

	$subdirectory = \trim( \str_replace( '\\', '/', $raw ), '/' );
	if ( '' !== $subdirectory && false === \strpos( $subdirectory, '..' ) ) {
		if ( 1 === \preg_match( '/^[a-z0-9][a-z0-9_-]*(\/[a-z0-9][a-z0-9_-]*)*$/', $subdirectory ) ) {
			$resolved .= '/' . $subdirectory;
		}
	}

	return $resolved;
}

/**
 * Validate and resolve the optional local backup subdirectory under uploads/backupridge.
 *
 * Used by the Settings AJAX handler for inline checks. Does not persist settings.
 *
 * @since 1.23.13
 *
 * @param string $raw Raw subdirectory input from the form (or empty for default).
 * @return array{ok:bool, code:string, subdirectory:string, resolved:string} Result payload.
 */
function backupridge_validate_local_backup_subdirectory( string $raw ): array {
	$raw = \trim( $raw );
	if ( 255 < \strlen( $raw ) ) {
		return array(
			'ok'           => false,
			'code'         => 'too_long',
			'subdirectory' => '',
			'resolved'     => '',
		);
	}

	$subdirectory = '';
	if ( '' !== $raw ) {
		if ( false !== \strpos( $raw, '://' ) ) {
			return array(
				'ok'           => false,
				'code'         => 'invalid_chars',
				'subdirectory' => '',
				'resolved'     => '',
			);
		}
		$normalized = \str_replace( '\\', '/', $raw );
		if ( 0 === \strpos( $normalized, '/' ) || 1 === \preg_match( '/^[A-Za-z]:\//', $normalized ) ) {
			return array(
				'ok'           => false,
				'code'         => 'traversal',
				'subdirectory' => '',
				'resolved'     => '',
			);
		}
		$subdirectory = \trim( $normalized, '/' );
		if ( false !== \strpos( $subdirectory, '..' ) ) {
			return array(
				'ok'           => false,
				'code'         => 'traversal',
				'subdirectory' => '',
				'resolved'     => '',
			);
		}
		if ( '' === $subdirectory || 1 !== \preg_match( '/^[a-z0-9][a-z0-9_-]*(\/[a-z0-9][a-z0-9_-]*)*$/', $subdirectory ) ) {
			return array(
				'ok'           => false,
				'code'         => 'invalid_chars',
				'subdirectory' => '',
				'resolved'     => '',
			);
		}
		if ( 190 < \strlen( $subdirectory ) ) {
			return array(
				'ok'           => false,
				'code'         => 'too_long',
				'subdirectory' => '',
				'resolved'     => '',
			);
		}
	}

	$basedir = \backupridge_get_uploads_basedir();
	if ( '' === $basedir ) {
		return array(
			'ok'           => false,
			'code'         => 'outside_uploads',
			'subdirectory' => $subdirectory,
			'resolved'     => '',
		);
	}
	$target = \wp_normalize_path( $basedir . '/backupridge' . ( '' !== $subdirectory ? '/' . $subdirectory : '' ) );

	if ( ! \is_dir( $target ) ) {
		if ( ! \function_exists( 'wp_mkdir_p' ) || ! \wp_mkdir_p( $target ) ) {
			return array(
				'ok'           => false,
				'code'         => 'mkdir_failed',
				'subdirectory' => $subdirectory,
				'resolved'     => $target,
			);
		}
	}

	$real = \realpath( $target );
	if ( false === $real ) {
		return array(
			'ok'           => false,
			'code'         => 'outside_uploads',
			'subdirectory' => $subdirectory,
			'resolved'     => $target,
		);
	}

	$real_norm       = \wp_normalize_path( $real );
	$real_norm_slash = \trailingslashit( $real_norm );
	$uploads_slash   = \trailingslashit( \wp_normalize_path( $basedir ) );
	if ( 0 !== \strpos( $real_norm_slash, $uploads_slash ) ) {
		return array(
			'ok'           => false,
			'code'         => 'outside_uploads',
			'subdirectory' => $subdirectory,
			'resolved'     => $real_norm,
		);
	}

	if ( ! \wp_is_writable( $real_norm ) ) {
		return array(
			'ok'           => false,
			'code'         => 'not_writable',
			'subdirectory' => $subdirectory,
			'resolved'     => $real_norm,
		);
	}

	return array(
		'ok'           => true,
		'code'         => 'ok',
		'subdirectory' => $subdirectory,
		'resolved'     => $real_norm,
	);
}

/**
 * Get the backups subdirectory (final location for backup archives).
 *
 * Returns {base}/backups where base is backupridge_get_default_local_backup_path().
 * Callers must ensure the directory exists (e.g. wp_mkdir_p) before writing.
 *
 * @since 1.0.0
 *
 * @return string Full path to uploads/backupridge[/subdirectory]/backups.
 */
function backupridge_get_backups_dir(): string {
	$base = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
	if ( '' === $base && \function_exists( 'backupridge_get_uploads_basedir' ) ) {
		$basedir = \backupridge_get_uploads_basedir();
		$base    = '' !== $basedir ? $basedir . '/backupridge' : '';
	}

	return '' !== $base ? $base . '/backups' : '';
}

/**
 * Write web-access protection files to a BackupRidge data directory (C-1).
 *
 * Backups, logs, and temp files live under a web-accessible uploads path. This drops
 * deny rules (Apache .htaccess + IIS web.config) and an index.php so the directory and
 * its contents cannot be fetched or listed directly. Idempotent and best-effort: existing
 * files are left in place, except a stale .htaccess on a deny directory that lacks the
 * Apache 2.4 `Require all denied` rule (listing-only, or legacy 2.2-only `Deny from all`,
 * which Apache 2.4 without mod_access_compat silently ignores — #935) is upgraded to the
 * dual-syntax deny rules.
 *
 * Never pass $deny = true for a directory that contains a deliberately servable child
 * (e.g. the base above the token-gated downloads/ directory): on Apache 2.4 a parent
 * `Require all denied` blocks the child. Use $deny = false (listing-only) for those.
 *
 * @since 1.25.8
 *
 * @param string $dir  Absolute directory path (created if missing).
 * @param bool   $deny True to deny all HTTP access; false to only prevent directory listing.
 * @return void
 */
function backupridge_harden_directory( string $dir, bool $deny = true ): void {
	if ( '' === $dir ) {
		return;
	}
	if ( ! is_dir( $dir ) && \function_exists( 'wp_mkdir_p' ) ) {
		\wp_mkdir_p( $dir );
	}
	if ( is_dir( $dir ) ) {
		// Unconditionally (not just "if this call created it") widen the directory's local
		// filesystem permissions. is_writable() from the current process's own point of view
		// would already report true for whichever process just created the directory -- that
		// check alone can never catch the actual problem: activation (register_activation_hook,
		// which is what actually calls this via backupridge_harden_data_dirs()) commonly runs as
		// a *different* OS user than the one serving live HTTP requests -- e.g. `wp plugin
		// activate --allow-root` (WP-CLI as root, a documented, supported pattern for automated
		// deploys/CI/Docker) with PHP-FPM/Apache serving as www-data. wp_mkdir_p()'s default
		// FS_CHMOD_DIR (0755) leaves the directory writable only to its creator, so the first
		// real request that needs to write here (e.g. UploadedArchiveHandler::handle_upload()'s
		// tmp/restore-upload-* staging dir) fails with a generic "Failed to save uploaded file."
		// -- indistinguishable from a real bug. This also covers a directory this call did NOT
		// create (pre-existing from an earlier, differently-privileged call, or a startup race
		// elsewhere) -- backupridge_harden_directory() is called repeatedly/idempotently
		// throughout the plugin specifically so a later call can self-heal permissions left by an
		// earlier one, matching backupridge-docker-dev's own E2E seed script, which applies the
		// same unconditional chmod for the same reason. Only affects local filesystem access; the
		// deny-all .htaccess/web.config rules written below (for $deny directories) are what
		// actually gate *web* access, so this does not widen HTTP exposure.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Bridges/repairs a UID mismatch between whichever process created or previously touched this directory (e.g. WP-CLI --allow-root) and the one serving requests; HTTP access is still denied via .htaccess/web.config below, so this only affects local filesystem access.
		@chmod( $dir, 0777 );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Read-only writability probe before dropping protection files; WP_Filesystem not guaranteed during early load/activation.
	if ( ! is_dir( $dir ) || ! is_writable( $dir ) ) {
		return;
	}

	// Widening $dir itself (above) does not retroactively fix a protection file that already
	// existed under it from an earlier, differently-privileged call (e.g. index.php left
	// root-owned by a prior WP-CLI-as-root activation): a later write into $dir that needs to
	// *replace* one of these files (a real-world example: a `.wpress` files-only import
	// extracting into the WordPress uploads tree can legitimately need to overwrite
	// uploads/migrations/index.php) needs the file itself writable, not just the directory.
	// Track which of these three this call actually touches and widen only those, at the end,
	// once each has been created/confirmed -- same reasoning and same 0777-bridges-activation-vs
	// -serving-UID rationale as the directory chmod above, just applied per-file.
	$protection_files = [];

	$index              = $dir . '/index.php';
	$protection_files[] = $index;
	if ( ! file_exists( $index ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Static silence-is-golden stub; WP_Filesystem is not guaranteed during early load/activation.
		file_put_contents( $index, "<?php\n// Silence is golden.\n" );
	}

	if ( $deny ) {
		$rules = "# BackupRidge: deny all web access to plugin data.\n"
			. "Options -Indexes\n"
			. "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";

		$webconfig          = $dir . '/web.config';
		$protection_files[] = $webconfig;
		if ( ! file_exists( $webconfig ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Static IIS deny rule; WP_Filesystem not guaranteed during early load/activation.
			file_put_contents(
				$webconfig,
				"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
					. "<configuration>\n  <system.webServer>\n    <authorization>\n"
					. "      <deny users=\"*\" />\n    </authorization>\n  </system.webServer>\n</configuration>\n"
			);
		}
	} else {
		$rules = "# BackupRidge: prevent directory listing.\nOptions -Indexes\n";
	}

	$htaccess           = $dir . '/.htaccess';
	$protection_files[] = $htaccess;
	$needs_write        = ! file_exists( $htaccess );
	if ( ! $needs_write && $deny ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local .htaccess to decide whether to upgrade it; not a remote URL.
		$existing    = (string) file_get_contents( $htaccess );
		$needs_write = false === strpos( $existing, 'Require all denied' );
	}
	if ( $needs_write ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Static .htaccess deny/listing rule; WP_Filesystem not guaranteed during early load/activation.
		file_put_contents( $htaccess, $rules );
	}

	foreach ( $protection_files as $protection_file ) {
		if ( file_exists( $protection_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Same cross-UID rationale as the directory chmod above (no execute bit needed for a plain data file); HTTP access is still denied via .htaccess/web.config content, not filesystem permissions.
			@chmod( $protection_file, 0666 );
		}
	}
}

/**
 * Harden every BackupRidge data directory under the uploads tree (C-1).
 *
 * Deny-all on the leaf directories that are never web-served (backups, tmp, logs, locks);
 * listing-only on the base/local path, which contains the token-gated downloads/ directory
 * that must remain servable (see DirectDownloadManager). Safe to call repeatedly.
 *
 * @since 1.25.8
 *
 * @return void
 */
function backupridge_harden_data_dirs(): void {
	$uploads = \backupridge_get_uploads_basedir();
	$base    = '' !== $uploads ? $uploads . '/backupridge' : '';
	$local   = \backupridge_get_default_local_backup_path();

	// Listing-only: parents that may hold the deliberately servable downloads/ subdir.
	foreach ( array_unique( array_filter( [ $base, $local ] ) ) as $listing_dir ) {
		\backupridge_harden_directory( $listing_dir, false );
	}

	// Deny-all: sensitive leaf dirs (archives, temp working files, logs, lock files,
	// restore-upload staging — see ChunkedUploadHandler, #935; migration assembly/staging
	// — see MigrationReceiver::get_assembly_dir(), #933).
	$deny_dirs = array_filter(
		[
			\backupridge_get_backups_dir(),
			'' !== $local ? $local . '/tmp' : '',
			'' !== $local ? $local . '/logs' : '',
			'' !== $local ? $local . '/locks' : '',
			'' !== $local ? $local . '/uploads' : '',
			'' !== $uploads ? $uploads . '/migrations' : '',
		]
	);
	foreach ( $deny_dirs as $deny_dir ) {
		\backupridge_harden_directory( $deny_dir, true );
	}
}

/**
 * Capability required to manage BackupRidge (M-6).
 *
 * Backup, restore, and migration operate on the shared filesystem and can read the entire
 * database, so on multisite they require a network super admin (`manage_network_options`),
 * not an ordinary per-site administrator. On single-site installs this is `manage_options`.
 *
 * @since 1.25.8
 *
 * @return string Capability slug.
 */
function backupridge_admin_capability(): string {
	return ( \function_exists( 'is_multisite' ) && \is_multisite() ) ? 'manage_network_options' : 'manage_options';
}

/**
 * Verify an admin AJAX request: nonce + capability gate.
 *
 * verification through a named global function (it cannot trace $this->method()
 * calls). Behavior is identical to AjaxHandler::verify_request().
 *
 * @since 1.26.3
 *
 * @param string $action Nonce action (default: backupridge_nonce).
 * @return void Sends JSON 403 and exits on failure.
 */
function backupridge_verify_ajax_request( string $action = 'backupridge_nonce' ): void {
	if ( ! \check_ajax_referer( $action, 'security', false ) ) {
		\wp_send_json_error( [ 'message' => \__( 'Invalid security token.', 'backupridge' ), 'code' => 403 ], 403 );
	}
	if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
		\wp_send_json_error( [ 'message' => \__( 'Unauthorized access.', 'backupridge' ), 'code' => 403 ], 403 );
	}
}

/**
 * Verify a pre-update snapshot AJAX request's nonce (#781, part of epic #778).
 *
 * NonceVerification sniff can trace the check through a named global function.
 *
 * Deliberately does NOT check backupridge_admin_capability() (manage_options): this endpoint
 * is dispatched from the plugins/themes/update-core screens, which WordPress itself gates on
 * update_plugins/update_themes/update_core -- a user who can trigger an update from those
 * screens must be able to trigger the snapshot that protects it, even on a site where a
 * custom role grants update capabilities without manage_options. The caller
 * (PreUpdateSnapshotAjaxHandler) checks the specific capability required by the requested
 * target types after this nonce check passes.
 *
 * @since 1.34.0
 *
 * @return void Sends JSON 403 and exits on failure.
 */
function backupridge_verify_pre_update_ajax_nonce(): void {
	if ( ! \check_ajax_referer( 'backupridge_pre_update_nonce', 'security', false ) ) {
		\wp_send_json_error( [ 'message' => \__( 'Invalid security token.', 'backupridge' ), 'code' => 403 ], 403 );
	}
}

/**
 * Verify an admin file-download request: nonce + capability gate.
 *
 * Like backupridge_verify_ajax_request() but uses wp_die() (HTML) instead of
 * wp_send_json_error() (JSON) so iframe/download clients receive legible errors.
 *
 * @since 1.26.3
 *
 * @return void Calls wp_die() with 403 on failure.
 */
function backupridge_verify_download_request(): void {
	if ( ! \check_ajax_referer( 'backupridge_nonce', 'security', false ) ) {
		\wp_die( \esc_html__( 'Invalid security token.', 'backupridge' ), '', 403 );
	}
	if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
		\wp_die( \esc_html__( 'Unauthorized.', 'backupridge' ), '', 403 );
	}
}

/**
 * Verify a migration AJAX request: capability + nonce gate.
 *
 * Migration handlers read the nonce from $_POST['nonce'] or $_GET['nonce'] with
 * a per-action nonce string (not the central backupridge_nonce). This global
 * wrapper lets WPCS trace nonce verification at migration handler call sites.
 *
 * @since 1.26.3
 *
 * @param string $action Nonce action (e.g. 'backupridge_migration_nonce').
 * @return void Sends JSON 403 and exits on failure.
 */
function backupridge_verify_migration_request( string $action ): void {
	if ( ! \current_user_can( \backupridge_admin_capability() ) ) {
		\wp_send_json_error( [ 'message' => 'Forbidden.' ], 403 );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce field is 'nonce', not 'security'; verified below via wp_verify_nonce().
	$nonce = isset( $_POST['nonce'] )
		? \sanitize_text_field( \wp_unslash( $_POST['nonce'] ) )
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same as above; GET nonce fallback for REST-style migration calls.
		: ( isset( $_GET['nonce'] ) ? \sanitize_text_field( \wp_unslash( $_GET['nonce'] ) ) : '' );
	if ( ! \wp_verify_nonce( $nonce, $action ) ) {
		\wp_send_json_error( [ 'message' => 'Invalid nonce.' ], 403 );
	}
}

/**
 * Get the store or pricing URL for upgrade CTAs.
 *
 * Can be overridden via constant BACKUPRIDGE_STORE_URL (e.g. in wp-config.php) or filter backupridge_store_url.
 * While the founding-member offer is active, the default points at the higher-converting
 * /get-pro waitlist page instead of /pricing (see backupridge_founding_offer_active()).
 *
 * @since 1.0.0
 *
 * @return string Store or pricing page URL.
 */
function backupridge_get_store_url(): string {
	if ( defined( 'BACKUPRIDGE_STORE_URL' ) && is_string( constant( 'BACKUPRIDGE_STORE_URL' ) ) ) {
		$default = trim( constant( 'BACKUPRIDGE_STORE_URL' ) );
	} else {
		$default = backupridge_founding_offer_active()
			? 'https://backupridge.com/get-pro'
			: 'https://backupridge.com/pricing';
	}
	return (string) apply_filters( 'backupridge_store_url', $default );
}

/**
 * Get an upgrade-CTA URL with campaign attribution appended.
 *
 * Wraps backupridge_get_store_url() and appends utm_source/utm_medium/utm_campaign
 * (plus utm_content and an optional plan) so each in-plugin upgrade surface is
 * distinguishable in website analytics/campaign tracking. Parameters are appended
 * to whatever base URL results, so the BACKUPRIDGE_STORE_URL constant and the
 * backupridge_store_url filter still control the destination.
 *
 * @since 1.29.0
 *
 * @param string      $surface Campaign identifier for the CTA surface, e.g. 'header-cta',
 *                             'gopro-page', 'offer-incremental', 'storage-modal'.
 * @param string|null $plan    Optional tier to deep-link on the website: 'personal', 'business', or 'agency'.
 * @return string Store/pricing URL with campaign query parameters appended.
 */
function backupridge_get_upgrade_url( string $surface, ?string $plan = null ): string {
	$build = 'free';
	$args = [
		'utm_source'   => 'plugin',
		'utm_medium'   => 'admin',
		'utm_campaign' => $surface,
		'utm_content'  => $build . '-' . BACKUPRIDGE_VERSION,
	];
	if ( null !== $plan ) {
		$args['plan'] = $plan;
	}
	return add_query_arg( $args, backupridge_get_store_url() );
}

/**
 * Whether the running build is a pre-release (`-dev`, `-rc.N`, ...) rather than a public release.
 *
 * Fail-closed: anything other than a plain MAJOR.MINOR.PATCH counts as pre-release (plugin#1423).
 *
 * @since 1.46.0
 *
 * @param string|null $version Version to test; null = the running BACKUPRIDGE_VERSION.
 * @return bool
 */
function backupridge_is_prerelease_build( ?string $version = null ): bool {
	if ( null === $version ) {
		$version = \defined( 'BACKUPRIDGE_VERSION' ) ? (string) BACKUPRIDGE_VERSION : '';
	}
	return 1 !== \preg_match( '/^\d+(\.\d+)*$/', $version );
}

/**
 * Get the tier-aware cache-busting version string for plugin assets.
 *
 * sharing the same plugin slug and file paths, so a bare-version ver lets a
 * assets indefinitely (#1015). Baking the tier into the ver query arg makes
 * the two builds cache-distinct; within one tier, same version ⇒ same bytes.
 *
 * Use this for every plugin asset enqueue instead of BACKUPRIDGE_VERSION.
 *
 * @since 1.37.1
 *
 * @return string Version string with tier suffix, e.g. '1.37.1-pro'.
 */
function backupridge_asset_version(): string {
	$build = 'free';
	return BACKUPRIDGE_VERSION . '-' . $build;
}

/**
 * Whether any non-local storage destination is configured.
 *
 * Used to gate the offsite-protection dashboard card (#311): the card's copy
 * ("your backup is stored on this server only") would be misleading once the
 * site already has a remote destination set up.
 *
 * @since 1.34.0
 *
 * @return bool True when at least one configured provider is not 'local'.
 */
function backupridge_has_remote_storage_configured(): bool {
	$settings  = get_option( 'backupridge_settings', [] );
	$providers = is_array( $settings ) ? ( $settings['storage_providers'] ?? [] ) : [];
	if ( ! is_array( $providers ) ) {
		return false;
	}
	foreach ( $providers as $provider_id => $config ) {
		$type = is_array( $config ) ? (string) ( $config['type'] ?? $provider_id ) : (string) $provider_id;
		if ( 'local' !== $type ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether the one-time offsite-protection card should render on the dashboard (#311).
 *
 * Shown once a site has at least one successful backup and no remote storage
 * destination configured yet, until the current user dismisses it.
 *
 * @since 1.34.0
 *
 * @return bool True when the card should render for the current user.
 */
function backupridge_should_show_offsite_card(): bool {
	if ( get_user_meta( get_current_user_id(), 'backupridge_offsite_card_dismissed', true ) ) {
		return false;
	}
	$stats = \BackupRidge\Core\BackupStatsTracker::get_stats();
	if ( $stats['success_count'] < 1 ) {
		return false;
	}
	return ! backupridge_has_remote_storage_configured();
}

/**
 * Whether the founding-member offer campaign is currently active.
 *
 * Controls the default destination of backupridge_get_store_url(). Once the founder deadline
 * (FoundingOfferFlagChecker::DEADLINE_UTC) has passed the default is false regardless of any
 * cached remote value, so a stale cache or an unreachable server can't keep CTAs on /get-pro
 * (#1465). Before the deadline the default consults FoundingOfferFlagChecker's cached remote
 * flag (#364) when one has been fetched, so the server can still close the offer early;
 * otherwise (no cache yet) it defaults to true.
 * Flip per-site via the `backupridge_founding_offer_active` filter (or override
 * BACKUPRIDGE_STORE_URL directly), which always has the final say over the remote value.
 *
 * @since 1.29.0
 *
 * @return bool True while CTAs should route to the /get-pro offer page.
 */
function backupridge_founding_offer_active(): bool {
	if ( \BackupRidge\Core\FoundingOfferFlagChecker::is_past_deadline() ) {
		$default = false;
	} else {
		$remote  = \BackupRidge\Core\FoundingOfferFlagChecker::get_cached_value();
		$default = null !== $remote ? $remote : true;
	}
	return (bool) apply_filters( 'backupridge_founding_offer_active', $default );
}

/**
 * Get the current in-plugin "starting price" string for the paid tiers.
 *
 * A conservative static value (matches the Personal tier at backupridge.com/pricing) rather
 * than a remote fetch, so it can't fail or slow down admin pages. Update at release time if
 * pricing changes; filterable for translators or white-label builds.
 *
 * @since 1.29.0
 *
 * @return string e.g. "$49/year".
 */
function backupridge_get_pro_starting_price(): string {
	return (string) apply_filters( 'backupridge_pro_starting_price', __( '$49/year', 'backupridge' ) );
}

/**
 * Get or create the cron-trigger key for the system-cron resumption URL.
 *
 * Used by the REST cron-trigger endpoint and the Settings UI. Key is generated on first use.
 * Keys are alphanumeric only (A-Za-z0-9) so they are safe in URLs and when pasted into
 * crontab or shell commands without quoting issues ($ # ; etc.).
 *
 * @since 1.0.0
 *
 * @return string The key (32 chars) or empty if options unavailable.
 */
function backupridge_get_cron_trigger_key(): string {
	$key = \get_option( 'backupridge_cron_trigger_key', '' );
	if ( '' === $key ) {
		$key = \wp_generate_password( 32, false, false );
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( 'backupridge_cron_trigger_key', $key, false );
	}
	return $key;
}

/**
 * Regenerate the cron-trigger API key and persist it.
 *
 * The previous URL will stop working; the user must update their crontab or
 * external trigger with the new URL. Used when the user requests a new key
 * (e.g. after a suspected leak or key rotation).
 *
 * @since 1.0.0
 *
 * @return string The new key (32 chars) or empty on failure.
 */
function backupridge_regenerate_cron_trigger_key(): string {
	$key = \wp_generate_password( 32, false, false );
	\BackupRidge\Utils\OptionPersistence::persist_with_retry( 'backupridge_cron_trigger_key', $key, false );
	return $key;
}

/**
 * Get the URL for the system-cron resumption trigger (REST endpoint, no secret in the URL).
 *
 * When hit (e.g. every 1–2 minutes via system cron), past-due backup resumptions are triggered.
 * Use when DISABLE_WP_CRON is set or when the site has no traffic. Authentication is the cron key
 * sent in the X-BackupRidge-Cron-Key header (M-3) — the key is intentionally NOT in this URL so it
 * does not leak into access logs or Referer headers. See backupridge_get_cron_trigger_key().
 *
 * @since 1.0.0
 *
 * @return string REST endpoint URL (no key).
 */
function backupridge_get_cron_trigger_url(): string {
	return \rest_url( 'backupridge/v1/cron-trigger' );
}

/**
 * Header name carrying the cron-trigger key for system-cron authentication (M-3).
 *
 * @since 1.25.8
 *
 * @return string HTTP header name.
 */
function backupridge_cron_trigger_header(): string {
	return 'X-BackupRidge-Cron-Key';
}

/**
 * Get the documentation URL.
 *
 * Can be overridden via constant BACKUPRIDGE_DOCS_URL or filter backupridge_docs_url.
 *
 * @since 1.1.0
 *
 * @return string Documentation URL.
 */
function backupridge_get_docs_url(): string {
	$default = defined( 'BACKUPRIDGE_DOCS_URL' ) && is_string( constant( 'BACKUPRIDGE_DOCS_URL' ) )
		? trim( constant( 'BACKUPRIDGE_DOCS_URL' ) )
		: 'https://backupridge.com/docs';
	return (string) apply_filters( 'backupridge_docs_url', $default );
}

/**
 * Documentation path for each BackupRidge admin screen, relative to the docs URL.
 *
 * Keys are admin page slugs (the `page` query argument). A path may end in a
 * `#section` anchor; a path that is only `#section` stays on the docs home.
 * Filter `backupridge_docs_page_paths` to change or add screens.
 *
 * @since 1.49.2
 *
 * @return array<string, string> Page slug => path.
 */
function backupridge_get_docs_page_paths(): array {
	$paths = [
		'backupridge-dashboard' => '/backups',
		'backupridge-settings'  => '/settings',
		'backupridge-migrate'   => '/restore#migration',
		'backupridge-storage'   => '/cloud-storage',
		'backupridge-logs'      => '/troubleshooting',
		'backupridge-gopro'     => '/install-pro',
		'backupridge-premium'   => '/install-pro',
	];

	$filtered = apply_filters( 'backupridge_docs_page_paths', $paths );

	return is_array( $filtered ) ? $filtered : $paths;
}

/**
 * Get the documentation URL for one admin screen.
 *
 * Built on backupridge_get_docs_url(), so the BACKUPRIDGE_DOCS_URL constant and
 * the backupridge_docs_url filter move every per-screen link too. An unknown
 * page slug returns the docs home. Filter `backupridge_page_docs_url` to change
 * the final URL.
 *
 * @since 1.49.2
 *
 * @param string $page Admin page slug, for example `backupridge-settings`.
 * @return string Documentation URL.
 */
function backupridge_get_page_docs_url( string $page ): string {
	$base  = \backupridge_get_docs_url();
	$paths = \backupridge_get_docs_page_paths();
	$path  = isset( $paths[ $page ] ) && is_string( $paths[ $page ] ) ? trim( $paths[ $page ] ) : '';
	$url   = $base;

	if ( '' !== $path ) {
		$url = '#' === $path[0]
			? rtrim( $base, '/' ) . $path
			: rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
	}

	return (string) apply_filters( 'backupridge_page_docs_url', $url, $page );
}

/**
 * Get the documentation URL for the Migrate section of the restore docs.
 *
 * @since 1.49.2
 *
 * @return string URL to the migration section of the restore docs.
 */
function backupridge_get_migration_docs_url(): string {
	$base = \rtrim( \backupridge_get_docs_url(), '/' );
	$url  = $base . '/restore#migration';
	return (string) apply_filters( 'backupridge_migration_docs_url', $url );
}

/**
 * Get the Google Drive setup documentation URL (website).
 *
 * @since 1.23.31
 *
 * @return string URL to cloud storage docs, Google Drive section.
 */
function backupridge_get_gdrive_docs_url(): string {
	$base = \backupridge_get_docs_url();
	$base = \rtrim( $base, '/' );
	$url  = $base . '/cloud-storage#google-drive';
	return (string) apply_filters( 'backupridge_gdrive_docs_url', $url );
}

/**
 * Get the Dropbox setup documentation URL (website).
 *
 * @since 1.23.31
 *
 * @return string URL to cloud storage docs, Dropbox section.
 */
function backupridge_get_dropbox_docs_url(): string {
	$base = \backupridge_get_docs_url();
	$base = \rtrim( $base, '/' );
	$url  = $base . '/cloud-storage#dropbox';
	return (string) apply_filters( 'backupridge_dropbox_docs_url', $url );
}

/**
 * Get the OneDrive setup documentation URL (website).
 *
 * @since 1.23.31
 *
 * @return string URL to cloud storage docs, OneDrive section.
 */
function backupridge_get_onedrive_docs_url(): string {
	$base = \backupridge_get_docs_url();
	$base = \rtrim( $base, '/' );
	$url  = $base . '/cloud-storage#onedrive';
	return (string) apply_filters( 'backupridge_onedrive_docs_url', $url );
}

/**
 * Get the Amazon S3 setup documentation URL (website).
 *
 * @since 1.23.31
 *
 * @return string URL to cloud storage docs, Amazon S3 section.
 */
function backupridge_get_s3_docs_url(): string {
	$base = \backupridge_get_docs_url();
	$base = \rtrim( $base, '/' );
	$url  = $base . '/cloud-storage#amazon-s3';
	return (string) apply_filters( 'backupridge_s3_docs_url', $url );
}

/**
 * Get the Backblaze B2 setup documentation URL (website).
 *
 * @since 1.23.31
 *
 * @return string URL to cloud storage docs, Backblaze B2 section.
 */
function backupridge_get_b2_docs_url(): string {
	$base = \backupridge_get_docs_url();
	$base = \rtrim( $base, '/' );
	$url  = $base . '/cloud-storage#backblaze-b2';
	return (string) apply_filters( 'backupridge_b2_docs_url', $url );
}

/**
 * Get the Cloudflare R2 setup documentation URL (website).
 *
 * @since 1.23.31
 *
 * @return string URL to cloud storage docs, Cloudflare R2 section.
 */
function backupridge_get_r2_docs_url(): string {
	$base = \backupridge_get_docs_url();
	$base = \rtrim( $base, '/' );
	$url  = $base . '/cloud-storage#cloudflare-r2';
	return (string) apply_filters( 'backupridge_r2_docs_url', $url );
}

/**
 * Default remote path for a storage provider type.
 *
 * FTP/SFTP use server root; cloud providers use /backups.
 *
 * @since 1.23.31
 *
 * @param string $provider_type Provider type key (s3, ftp, gdrive, etc.).
 * @return string Default path (leading slash, no trailing slash except root "/").
 */
function backupridge_default_storage_remote_path( string $provider_type ): string {
	$default = \in_array( $provider_type, [ 'ftp', 'sftp' ], true ) ? '/' : '/backups';
	return (string) apply_filters( 'backupridge_default_storage_remote_path', $default, $provider_type );
}

/**
 * Normalize a storage remote path for save, display, and provider use.
 *
 * Ensures a leading slash, strips trailing slashes (except root "/"), and rejects "..".
 * Empty input returns $default.
 *
 * @since 1.23.31
 *
 * @param string $path    Raw path from UI or settings.
 * @param string $default Used when $path is empty or invalid (e.g. "/backups" or "/").
 * @return string Normalized path.
 */
function backupridge_normalize_storage_remote_path( string $path, string $default = '/backups' ): string {
	$path = trim( $path );
	if ( '' === $path || false !== strpos( $path, '..' ) ) {
		return $default;
	}
	if ( '/' !== $path[0] ) {
		$path = '/' . $path;
	}
	if ( strlen( $path ) > 1 ) {
		$path = rtrim( $path, '/' );
		if ( '' === $path ) {
			$path = '/';
		}
	}
	return (string) apply_filters( 'backupridge_normalize_storage_remote_path', $path, $default );
}

/**
 * OAuth redirect URI for a storage provider (must match the provider app console).
 *
 * Microsoft Entra ID does not allow query strings in registered redirect URIs, so
 * OneDrive uses wp-admin/admin.php only; Google and Dropbox use the full callback URL.
 *
 * @since 1.23.31
 *
 * @param string $provider_type gdrive, dropbox, or onedrive.
 * @return string Redirect URI sent in authorize and token requests.
 */
function backupridge_get_storage_oauth_redirect_uri( string $provider_type ): string {
	if ( 'onedrive' === $provider_type ) {
		$uri = \admin_url( 'admin.php' );
		return (string) apply_filters( 'backupridge_onedrive_oauth_redirect_uri', $uri );
	}

	$uri = \admin_url( 'admin.php?page=backupridge-storage&action=oauth-callback' );
	return (string) apply_filters( 'backupridge_oauth_redirect_uri', $uri, $provider_type );
}

/**
 * Microsoft Entra authority segment for OneDrive OAuth (authorize + token URLs).
 *
 * Must match the app’s “Supported account types” in Azure:
 * - Personal Microsoft accounts only → consumers (default)
 * - Work + personal (multitenant) → common
 * - Work/school only → organizations or your tenant ID
 *
 * Override via BACKUPRIDGE_ONEDRIVE_OAUTH_AUTHORITY or filter backupridge_onedrive_oauth_authority.
 *
 * @since 1.23.31
 *
 * @return string Authority segment (e.g. consumers, common).
 */
function backupridge_get_onedrive_oauth_authority(): string {
	$default = 'consumers';
	if ( \defined( 'BACKUPRIDGE_ONEDRIVE_OAUTH_AUTHORITY' ) && \is_string( \constant( 'BACKUPRIDGE_ONEDRIVE_OAUTH_AUTHORITY' ) ) ) {
		$from_const = \trim( \constant( 'BACKUPRIDGE_ONEDRIVE_OAUTH_AUTHORITY' ) );
		if ( '' !== $from_const ) {
			$default = $from_const;
		}
	}

	$authority = (string) \apply_filters( 'backupridge_onedrive_oauth_authority', $default );
	$authority = \trim( $authority, " \t\n\r\0\x0B/" );
	if ( '' === $authority ) {
		$authority = 'consumers';
	}

	return $authority;
}

/**
 * OneDrive OAuth authorize endpoint URL for the configured Entra authority.
 *
 * @since 1.23.31
 *
 * @return string Authorize URL base (without query string).
 */
function backupridge_get_onedrive_oauth_authorize_url(): string {
	$authority = \backupridge_get_onedrive_oauth_authority();
	return 'https://login.microsoftonline.com/' . $authority . '/oauth2/v2.0/authorize';
}

/**
 * OneDrive OAuth token endpoint URL for the configured Entra authority.
 *
 * @since 1.23.31
 *
 * @return string Token URL.
 */
function backupridge_get_onedrive_oauth_token_url(): string {
	$authority = \backupridge_get_onedrive_oauth_authority();
	return 'https://login.microsoftonline.com/' . $authority . '/oauth2/v2.0/token';
}

/**
 * Get documentation URL for FTP/SFTP PHP host requirements.
 *
 * @since 1.0.0
 *
 * @return string URL to cloud storage docs, FTP/SFTP host requirements section.
 */
function backupridge_get_storage_host_requirements_docs_url(): string {
	$base = \backupridge_get_docs_url();
	$base = \rtrim( $base, '/' );
	$url  = $base . '/cloud-storage#ftp-sftp-host-requirements';
	return (string) apply_filters( 'backupridge_storage_host_requirements_docs_url', $url );
}

/**
 *
 * Can be overridden via constant BACKUPRIDGE_SUPPORT_FORUM_URL or filter
 * backupridge_support_forum_url.
 *
 * @since 1.30.0
 *
 * @return string WP.org support forum URL.
 */
function backupridge_get_support_forum_url(): string {
	$default = defined( 'BACKUPRIDGE_SUPPORT_FORUM_URL' ) && is_string( constant( 'BACKUPRIDGE_SUPPORT_FORUM_URL' ) )
		? trim( constant( 'BACKUPRIDGE_SUPPORT_FORUM_URL' ) )
		: 'https://wordpress.org/support/plugin/backupridge/';
	return (string) apply_filters( 'backupridge_support_forum_url', $default );
}

/**
 * Get the support URL (help, contact, or community).
 *
 * forum; licensed installs are routed to the contact form with the license
 * key + plan deep-linked so tickets can be prioritised at intake (see
 * backupridge/backupridge-website#94). The license key is only ever appended
 *
 * Can be overridden via constant BACKUPRIDGE_SUPPORT_URL or filter
 * backupridge_support_url, which take precedence over tier routing.
 *
 * @since 1.23.0
 *
 * @return string Support URL.
 */
function backupridge_get_support_url(): string {
	if ( defined( 'BACKUPRIDGE_SUPPORT_URL' ) && is_string( constant( 'BACKUPRIDGE_SUPPORT_URL' ) ) ) {
		return (string) apply_filters( 'backupridge_support_url', trim( constant( 'BACKUPRIDGE_SUPPORT_URL' ) ) );
	}

	$default = backupridge_get_support_forum_url();


	return (string) apply_filters( 'backupridge_support_url', $default );
}

/**
 * Get the changelog / release notes URL.
 *
 * Can be overridden via constant BACKUPRIDGE_CHANGELOG_URL or filter backupridge_changelog_url.
 *
 * @since 1.23.0
 *
 * @return string Changelog URL.
 */
function backupridge_get_changelog_url(): string {
	$default = defined( 'BACKUPRIDGE_CHANGELOG_URL' ) && is_string( constant( 'BACKUPRIDGE_CHANGELOG_URL' ) )
		? trim( constant( 'BACKUPRIDGE_CHANGELOG_URL' ) )
		: 'https://backupridge.com/changelog';
	return (string) apply_filters( 'backupridge_changelog_url', $default );
}

/**
 * Steps of the onboarding setup guide that hand off to another admin page (#708).
 *
 * The onboarding wizard (Dashboard) and the setup checklist strip both send the
 * user to Settings or Remote Storage to complete a step. Those destinations render
 * a guided-landing notice keyed by the same slug, so the step number, target
 * section, and instruction text must come from one place.
 *
 * `target` is the element ID that gets the highlight pulse on arrival; an empty
 * string means the notice itself is the only highlight (the Remote Storage page
 * has no single section to point at).
 *
 * @since 1.34.0
 *
 * @return array<string, array{step: int, total: int, page: string, target: string}>
 */
function backupridge_get_setup_guide_steps(): array {
	return array(
		'schedule' => array(
			'step'   => 2,
			'total'  => 4,
			'page'   => 'backupridge-settings',
			'target' => 'backupridge-section-schedule',
		),
		'storage'  => array(
			'step'   => 3,
			'total'  => 4,
			'page'   => 'backupridge-storage',
			'target' => '',
		),
	);
}

/**
 * Build the admin URL a setup-guide step hands off to, tagged so the destination
 * page knows to show its guided-landing notice (#708).
 *
 * @since 1.34.0
 *
 * @param string $slug Step slug from {@see backupridge_get_setup_guide_steps()}.
 * @return string Admin URL, or the plain Dashboard URL for an unknown slug.
 */
function backupridge_get_setup_guide_url( string $slug ): string {
	$steps = backupridge_get_setup_guide_steps();
	if ( ! isset( $steps[ $slug ] ) ) {
		return admin_url( 'admin.php?page=backupridge-dashboard' );
	}
	$url = admin_url( 'admin.php?page=' . $steps[ $slug ]['page'] . '&bur_setup=' . $slug );
	if ( '' !== $steps[ $slug ]['target'] ) {
		$url .= '#' . $steps[ $slug ]['target'];
	}
	return $url;
}

/**
 * Dashboard URL that reopens the onboarding wizard at the step the user left off
 * on — the "back to setup guide" escape hatch on a handed-off page (#708).
 *
 * @since 1.34.0
 *
 * @return string Dashboard admin URL.
 */
function backupridge_get_setup_guide_return_url(): string {
	return admin_url( 'admin.php?page=backupridge-dashboard&bur_setup=resume' );
}

/**
 * Output the guided-landing notice for one setup-guide step (#708).
 *
 * Rendered hidden on every visit and revealed by core JS only when the request
 * carries the matching `bur_setup` slug. Keeping the reveal in JS avoids reading
 * `$_GET` here for a purely presentational hint, and keeps the strings in PHP
 * where translators can see them.
 *
 * @since 1.34.0
 *
 * @param string $slug        Step slug from {@see backupridge_get_setup_guide_steps()}.
 * @param string $instruction What to do on this page, already translated.
 * @return void
 */
function backupridge_render_setup_guide_notice( string $slug, string $instruction ): void {
	$steps = backupridge_get_setup_guide_steps();
	if ( ! isset( $steps[ $slug ] ) ) {
		return;
	}
	$step   = $steps[ $slug ];
	$title  = sprintf(
		/* translators: 1: current step number, 2: total number of steps. */
		__( 'Setup guide · Step %1$d of %2$d', 'backupridge' ),
		$step['step'],
		$step['total']
	);
	?>
	<div
		class="backupridge-setup-guide"
		data-setup-guide="<?php echo esc_attr( $slug ); ?>"
		data-setup-guide-target="<?php echo esc_attr( $step['target'] ); ?>"
		tabindex="-1"
		hidden
		style="display: none;"
	>
		<span class="backupridge-setup-guide__icon dashicons dashicons-flag" aria-hidden="true"></span>
		<div class="backupridge-setup-guide__body">
			<p class="backupridge-setup-guide__title"><?php echo esc_html( $title ); ?></p>
			<p class="backupridge-setup-guide__text"><?php echo esc_html( $instruction ); ?></p>
		</div>
		<a class="backupridge-setup-guide__back" href="<?php echo esc_url( backupridge_get_setup_guide_return_url() ); ?>">
			<?php esc_html_e( '← Back to setup guide', 'backupridge' ); ?>
		</a>
		<button
			type="button"
			class="backupridge-setup-guide__dismiss"
			data-setup-guide-dismiss
			aria-label="<?php esc_attr_e( 'Dismiss setup guidance', 'backupridge' ); ?>"
		>
			<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
		</button>
	</div>
	<?php
}

/**
 * Output the BackupRidge logo icon (mountain badge) as inline SVG.
 *
 * Used in page headers and empty states. Use unique gradient ID to avoid duplicate IDs when multiple icons on the same page.
 *
 * @since 1.0.0
 *
 * @param int    $size          Optional. Width and height in pixels. Default 32.
 * @param string $wrapper_class Optional. CSS class for the wrapper span. Default 'backupridge-page-title__logo'.
 * @return void
 */
function backupridge_render_logo_icon( int $size = 32, string $wrapper_class = 'backupridge-page-title__logo' ): void {
	$uid  = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'backupridge-logo-' ) : uniqid( 'backupridge-logo-', true );
	$grad = 'backupridge-ridge-' . $uid;
	$size = max( 16, min( 128, $size ) );
	?>
	<span class="<?php echo esc_attr( $wrapper_class ); ?>" aria-hidden="true" style="width:<?php echo (int) $size; ?>px;height:<?php echo (int) $size; ?>px;">
		<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 60 60" width="<?php echo (int) $size; ?>" height="<?php echo (int) $size; ?>" role="img" aria-hidden="true">
			<defs>
				<linearGradient id="<?php echo esc_attr( $grad ); ?>" x1="0%" y1="0%" x2="100%" y2="100%">
					<stop offset="0%" style="stop-color:#2d5a7b"/>
					<stop offset="100%" style="stop-color:#1a3a52"/>
				</linearGradient>
			</defs>
			<rect x="0" y="0" width="60" height="60" rx="12" fill="url(#<?php echo esc_attr( $grad ); ?>)"/>
			<path d="M10 44 L22 20 L30 30 L38 14 L50 44" fill="none" stroke="#5b9bbf" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
			<path d="M10 44 L50 44" fill="none" stroke="#5b9bbf" stroke-width="2.5" stroke-linecap="round"/>
		</svg>
	</span>
	<?php
}

/**
 * Output the tier badge HTML for the page header.
 *
 * when the license is active. Pro-installed-but-unlicensed shows nothing.
 *
 * @since 1.0.0
 *
 * @return void
 */
function backupridge_render_tier_badge(): void {
}

/**
 * Output the header CTA (Go Pro or Activate) based on plugin tier.
 *
 * Pro installed but not licensed: "Activate" pill linking to the Pro page.
 * Pro active: no CTA.
 *
 * @since 1.0.0
 *
 * @return void
 */
function backupridge_render_header_cta(): void {
	?>
	<a href="<?php echo esc_url( backupridge_get_upgrade_url( 'header-cta' ) ); ?>" class="backupridge-header-cta backupridge-header-cta--upgrade" target="_blank" rel="noopener noreferrer">
		<?php esc_html_e( 'Go Pro', 'backupridge' ); ?>
	</a>
	<?php
}

/**
 *
 * @since 1.0.0
 *
 * @param array<string, mixed> $args {
 *     Feature offer arguments. Pass translated strings with __() at the call site.
 *
 *     @type string        $id          Optional. HTML id attribute.
 *     @type string        $class       Optional. Classes after `backupridge-offer` (e.g. modifier).
 *     @type string        $icon        Optional. Dashicons class for the tile icon.
 *     @type string        $label       Heading text.
 *     @type string        $description Lead paragraph.
 *     @type array<string> $features    Optional. List of feature line strings.
 *     @type bool          $coming_soon Optional. When true, shows a Coming soon pill and roadmap-style list markers.
 *     @type string        $price_line  Optional. Short pricing hint (e.g. link to plans). Empty string hides the line.
 *     @type string        $campaign    Optional. utm_campaign value for the CTA link; falls back to $id when omitted.
 *     @type string        $plan        Optional. Tier to deep-link on the website: 'personal', 'business', or 'agency'.
 * }
 * @return void
 */
function backupridge_render_feature_offer( array $args ): void {
	$defaults = array(
		'id'          => '',
		'class'       => '',
		'icon'        => 'dashicons-star-filled',
		'label'       => '',
		'description' => '',
		'features'    => array(),
		'coming_soon' => false,
		'price_line'  => (string) \apply_filters(
			'backupridge_feature_offer_default_price_line',
			sprintf(
				/* translators: %s: starting price, e.g. "$49/year". */
				__( 'Included in Pro — from %s', 'backupridge' ),
				backupridge_get_pro_starting_price()
			)
		),
		'campaign'    => '',
		'plan'        => null,
	);
	$config = wp_parse_args( $args, $defaults );

	$backupridge_offer_id          = (string) $config['id'];
	$backupridge_offer_extra_class = (string) $config['class'];
	$backupridge_offer_icon        = (string) $config['icon'];
	$backupridge_offer_label       = (string) $config['label'];
	$backupridge_offer_description = (string) $config['description'];
	$backupridge_offer_features    = array_map( 'strval', (array) $config['features'] );
	$backupridge_offer_coming_soon = (bool) $config['coming_soon'];
	$backupridge_offer_price_line  = isset( $config['price_line'] ) ? (string) $config['price_line'] : '';
	$backupridge_offer_campaign    = '' !== (string) $config['campaign'] ? (string) $config['campaign'] : $backupridge_offer_id;
	$backupridge_offer_plan        = isset( $config['plan'] ) ? (string) $config['plan'] : null;

	$backupridge_partial = BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/feature-offer.php';
	if ( is_readable( $backupridge_partial ) ) {
		require $backupridge_partial;
	}
}

