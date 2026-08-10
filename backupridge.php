<?php
/**
 * Plugin Name: BackupRidge
 * Plugin URI: https://backupridge.com
 * Description: Reliable WordPress backup plugin with resumable backups and remote storage
 * Version: 1.34.1
 * Author: Stava Tech
 * Author URI: https://stavatech.no
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: backupridge
 * Domain Path: /languages
 * Requires at least: 6.7
 * Requires PHP: 8.0
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;

// Define plugin constants.
define( 'BACKUPRIDGE_VERSION', '1.34.1' );
define( 'BACKUPRIDGE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BACKUPRIDGE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BACKUPRIDGE_PLUGIN_FILE', __FILE__ );
define( 'BACKUPRIDGE_DOCS_URL', 'https://backupridge.com/docs' );
// Set BACKUPRIDGE_DEBUG to true in wp-config.php to enable diagnostic logging (resumption, cron, archive parts) to the PHP error log.
if ( ! defined( 'BACKUPRIDGE_DEBUG' ) ) {
	define( 'BACKUPRIDGE_DEBUG', ( defined( 'WP_DEBUG' ) && \WP_DEBUG ) );
}

register_activation_hook(
	BACKUPRIDGE_PLUGIN_FILE,
	static function (): void {
		update_option( 'backupridge_show_welcome_notice', true, false );
		// First-activation timestamp for conversion-moment gating (#311, e.g. the
		// WP.org review request's "≥14 days since activation" condition). add_option()
		// is a no-op if it already exists, so reactivating never resets the clock.
		add_option( 'backupridge_activated_at', time(), '', false );
		// Prevent automatic backups from starting immediately after install/upgrade (slow hosts can stall).
		set_transient( 'backupridge_install_upgrade_cooldown', time(), 300 );
		// Ensure a real encryption key exists for credential storage.
		\BackupRidge\Utils\Security::ensure_key();
		// Harden the data directories against direct web access (C-1) on first activation.
		if ( \function_exists( 'backupridge_harden_data_dirs' ) ) {
			\backupridge_harden_data_dirs();
			\update_option( 'backupridge_data_dirs_hardened', BACKUPRIDGE_VERSION, false );
		}
	}
);

register_deactivation_hook(
	BACKUPRIDGE_PLUGIN_FILE,
	static function (): void {
		require_once BACKUPRIDGE_PLUGIN_DIR . 'vendor/autoload.php';
		\BackupRidge\Core\Deactivator::run();
	}
);

// Load plugin on all requests so resumption can be triggered from any page load or REST cron-trigger URL (CORE-F-033).
require_once BACKUPRIDGE_PLUGIN_DIR . 'vendor/autoload.php';
require_once BACKUPRIDGE_PLUGIN_DIR . 'src/functions.php';
require_once BACKUPRIDGE_PLUGIN_DIR . 'src/Core/Plugin.php';
BackupRidge\Core\Plugin::get_instance()->init();

// Run settings migrations on admin load so user settings survive plugin updates.
add_action( 'admin_init', [ \BackupRidge\Admin\SettingsManager::class, 'maybe_migrate' ] );
// Priority 1, ahead of maybe_migrate(), so a dismiss-link click redirects before any output starts (#775).
add_action( 'admin_init', [ \BackupRidge\Admin\SettingsManager::class, 'handle_dismiss_encryption_key_export_notice' ], 1 );
