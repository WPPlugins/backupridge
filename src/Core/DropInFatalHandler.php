<?php
/**
 * Opt-in wp-content/fatal-error-handler.php drop-in installer.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Static drop-in file, same direct-write convention as backupridge_harden_directory() in src/functions.php; WP_Filesystem is not guaranteed to have credentials on every host, and this file is plain PHP with no user input.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local file to check for the BackupRidge marker, not a remote URL.
// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- Removing a static file this class itself may have written.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Read-only writability probe before writing.

/**
 * Class DropInFatalHandler
 *
 * Third piece of the self-healing epic (#1009), opt-in and default off. WordPress loads
 * `wp-content/fatal-error-handler.php` (if present) very early in `wp-settings.php` --
 * before most plugins, including BackupRidge itself, have loaded -- and lets it override
 * the shutdown handler WordPress otherwise registers (`wp_register_fatal_error_handler()`
 * in wp-includes/error-protection.php). That earlier registration point is this drop-in's
 * entire reason to exist: it catches fatals that happen too early for
 * {@see CrashSentinel}'s own `plugins_loaded`-time shutdown registration (#1011) to have
 * even run yet -- e.g. a fatal while a plugin that loads before BackupRidge is included.
 *
 * The installed file delegates to {@see CrashSentinel::handle_fatal_error()} so there is
 * exactly one implementation of "attribute a fatal to a recent update and quarantine the
 * plugin" -- this class only manages installing/removing the small delegating file.
 *
 * @since 1.41.0
 */
class DropInFatalHandler {

	/**
	 * Marker string identifying a drop-in this class wrote, so it never overwrites or
	 * deletes a third-party fatal-error-handler.php.
	 *
	 * @since 1.41.0
	 */
	private const MARKER = 'BackupRidge fatal-error-handler drop-in';

	/**
	 * Drop-in filename WordPress looks for under WP_CONTENT_DIR.
	 *
	 * @since 1.41.0
	 */
	private const FILENAME = 'fatal-error-handler.php';

	/**
	 * Absolute path to the drop-in file.
	 *
	 * @since 1.41.0
	 *
	 * @param string|null $wp_content_dir Directory to use instead of WP_CONTENT_DIR (tests).
	 * @return string Empty string if no directory is available.
	 */
	public static function get_dropin_path( ?string $wp_content_dir = null ): string {
		$dir = $wp_content_dir ?? ( \defined( 'WP_CONTENT_DIR' ) ? \WP_CONTENT_DIR : '' );
		return '' !== $dir ? \rtrim( $dir, '/' ) . '/' . self::FILENAME : '';
	}

	/**
	 * Whether a BackupRidge-written drop-in is currently installed.
	 *
	 * @since 1.41.0
	 *
	 * @param string|null $wp_content_dir Directory to use instead of WP_CONTENT_DIR (tests).
	 * @return bool
	 */
	public static function is_installed( ?string $wp_content_dir = null ): bool {
		$path = self::get_dropin_path( $wp_content_dir );
		return '' !== $path && \file_exists( $path ) && false !== \strpos( (string) \file_get_contents( $path ), self::MARKER );
	}

	/**
	 * Whether a drop-in exists but was not written by BackupRidge (never touch it).
	 *
	 * @since 1.41.0
	 *
	 * @param string|null $wp_content_dir Directory to use instead of WP_CONTENT_DIR (tests).
	 * @return bool
	 */
	public static function is_foreign_dropin_present( ?string $wp_content_dir = null ): bool {
		$path = self::get_dropin_path( $wp_content_dir );
		return '' !== $path && \file_exists( $path ) && false === \strpos( (string) \file_get_contents( $path ), self::MARKER );
	}

	/**
	 * Install the drop-in. Refuses if a foreign drop-in is present or the directory is
	 * not writable; safe/idempotent to call when already installed (rewrites the same
	 * content).
	 *
	 * @since 1.41.0
	 *
	 * @param string      $plugin_basename Plugin directory basename (e.g. "backupridge"), resolved
	 *                                     at runtime against WP_PLUGIN_DIR rather than baked in as an
	 *                                     absolute path, so a moved/cloned site still resolves correctly.
	 * @param string|null $wp_content_dir  Directory to use instead of WP_CONTENT_DIR (tests).
	 * @return bool
	 */
	public static function install( string $plugin_basename, ?string $wp_content_dir = null ): bool {
		if ( self::is_foreign_dropin_present( $wp_content_dir ) ) {
			return false;
		}
		$path = self::get_dropin_path( $wp_content_dir );
		if ( '' === $path || ! \is_writable( \dirname( $path ) ) ) {
			return false;
		}
		$written = false !== \file_put_contents( $path, self::build_contents( $plugin_basename ) );
		// A check-immediately-after-write in the same request can otherwise see PHP's
		// stat cache for $path, which is populated by the is_foreign_dropin_present()
		// file_exists() call above.
		\clearstatcache( true, $path );
		return $written;
	}

	/**
	 * Remove the drop-in. No-op (success) if nothing is installed; refuses to delete a
	 * foreign drop-in.
	 *
	 * @since 1.41.0
	 *
	 * @param string|null $wp_content_dir Directory to use instead of WP_CONTENT_DIR (tests).
	 * @return bool
	 */
	public static function remove( ?string $wp_content_dir = null ): bool {
		$path = self::get_dropin_path( $wp_content_dir );
		if ( '' === $path || ! \file_exists( $path ) ) {
			return true;
		}
		if ( ! self::is_installed( $wp_content_dir ) ) {
			return false;
		}
		$removed = \unlink( $path );
		\clearstatcache( true, $path );
		return $removed;
	}

	/**
	 * Build the drop-in file's PHP source.
	 *
	 * @since 1.41.0
	 *
	 * @param string $plugin_basename Plugin directory basename.
	 * @return string
	 */
	private static function build_contents( string $plugin_basename ): string {
		$basename_literal = "'" . \addcslashes( $plugin_basename, "'\\" ) . "'";

		return "<?php\n"
			. '// ' . self::MARKER . " (#1012, part of epic #1009).\n"
			. "// Delegates to CrashSentinel so a fatal caught this early (before most plugins\n"
			. "// load) still gets attributed to a recent auto-update. Installed/removed by\n"
			. "// toggling Settings > Self-healing > Advanced: crash-recovery drop-in.\n\n"
			. "class BackupRidge_FatalErrorHandler extends WP_Fatal_Error_Handler {\n"
			. "\tpublic function handle() {\n"
			. "\t\ttry {\n"
			. "\t\t\t\$plugin_dir = rtrim( WP_PLUGIN_DIR, '/' ) . '/' . {$basename_literal} . '/';\n"
			. "\t\t\t\$autoload   = \$plugin_dir . 'vendor/autoload.php';\n"
			. "\t\t\tif ( is_readable( \$autoload ) ) {\n"
			. "\t\t\t\trequire_once \$autoload;\n"
			. "\t\t\t\tif ( class_exists( '\\\\BackupRidge\\\\Core\\\\CrashSentinel' ) ) {\n"
			. "\t\t\t\t\t\\BackupRidge\\Core\\CrashSentinel::handle_fatal_error( error_get_last() );\n"
			. "\t\t\t\t}\n"
			. "\t\t\t}\n"
			. "\t\t} catch ( \\Throwable \$e ) {\n"
			. "\t\t\t// Never let this enhancement itself break WordPress's own fatal handling.\n"
			. "\t\t}\n"
			. "\t\tparent::handle();\n"
			. "\t}\n"
			. "}\n\n"
			. "return new BackupRidge_FatalErrorHandler();\n";
	}
}
