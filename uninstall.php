<?php
/**
 * Uninstall handler for BackupRidge.
 *
 * Removes options, scheduled cron events, and plugin data directories
 * (legacy wp-content/backupridge and uploads/backupridge) when the plugin is deleted via Plugins → Delete.
 *
 * @package BackupRidge
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Uninstall must remove plugin data directory and files.
require_once __DIR__ . '/src/Uninstall/OptionsCleanup.php';

global $wpdb;

if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
	$backupridge_site_ids = get_sites(
		array(
			'fields' => 'ids',
		)
	);
	foreach ( $backupridge_site_ids as $backupridge_site_id ) {
		switch_to_blog( (int) $backupridge_site_id );
		\BackupRidge\Uninstall\OptionsCleanup::delete_options_for_current_blog( $wpdb );
		restore_current_blog();
	}
} else {
	\BackupRidge\Uninstall\OptionsCleanup::delete_options_for_current_blog( $wpdb );
}

// Clear all scheduled cron events for BackupRidge hooks that are always scheduled without args.
$backupridge_cron_hooks = array(
	'backupridge_main_backup',
	'backupridge_cleanup',
	'backupridge_health_check',
	'backupridge_cleanup_upload_parts',
	'backupridge_backup_watchdog',
);
foreach ( $backupridge_cron_hooks as $backupridge_hook ) {
	wp_clear_scheduled_hook( $backupridge_hook );
}

// backupridge_backup_resume and backupridge_backup_monitor are always scheduled with
// job-specific args (job ID, resumption count). wp_clear_scheduled_hook() matches on
// hook name AND args together, so calling it with no args (as above) would silently
// leave every real-world instance of these two hooks in place. Sweep the cron array
// directly and remove any event for these hooks regardless of args.
if ( function_exists( '_get_cron_array' ) && function_exists( '_set_cron_array' ) ) {
	$backupridge_args_hooks = array( 'backupridge_backup_resume', 'backupridge_backup_monitor' );
	$backupridge_cron       = _get_cron_array();
	if ( is_array( $backupridge_cron ) ) {
		$backupridge_cron_changed = false;
		foreach ( $backupridge_cron as $backupridge_ts => $backupridge_hooks ) {
			foreach ( $backupridge_args_hooks as $backupridge_args_hook ) {
				if ( ! isset( $backupridge_hooks[ $backupridge_args_hook ] ) ) {
					continue;
				}
				unset( $backupridge_cron[ $backupridge_ts ][ $backupridge_args_hook ] );
				$backupridge_cron_changed = true;
			}
			if ( empty( $backupridge_cron[ $backupridge_ts ] ) ) {
				unset( $backupridge_cron[ $backupridge_ts ] );
			}
		}
		if ( $backupridge_cron_changed ) {
			_set_cron_array( $backupridge_cron );
		}
	}
}

/**
 * Remove a backupridge data directory if it exists and lies under the expected parent root.
 *
 * @param string $backupridge_dir Absolute path to .../backupridge.
 * @param string $parent_root     Absolute path that must prefix the directory (e.g. WP_CONTENT_DIR or uploads basedir).
 * @return void
 */
$backupridge_remove_dir_if_safe = static function ( string $backupridge_dir, string $parent_root ): void {
	if ( '' === $backupridge_dir || '' === $parent_root || ! is_dir( $backupridge_dir ) ) {
		return;
	}
	$rp_dir = realpath( $backupridge_dir );
	$rp_par = realpath( $parent_root );
	if ( false === $rp_dir || false === $rp_par ) {
		return;
	}
	$rp_dir_slash = trailingslashit( $rp_dir );
	$rp_par_slash = trailingslashit( $rp_par );
	if ( strpos( $rp_dir_slash, $rp_par_slash ) !== 0 ) {
		return;
	}

	// Use WP_Filesystem when available so deletion works on constrained hosts.
	if ( function_exists( 'WP_Filesystem' ) ) {
		WP_Filesystem();
		global $wp_filesystem;
		if ( isset( $wp_filesystem ) && is_object( $wp_filesystem ) ) {
			$wp_filesystem->rmdir( $rp_dir, true );
		}
		return;
	}

	// Fallback: recursive delete with standard PHP (no plugin classes).
	$backupridge_iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $rp_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $backupridge_iterator as $backupridge_item ) {
		if ( $backupridge_item->isDir() ) {
			rmdir( $backupridge_item->getRealPath() );
		} else {
			unlink( $backupridge_item->getRealPath() );
		}
	}
	rmdir( $rp_dir );
};

$backupridge_dirs = array();
if ( defined( 'WP_CONTENT_DIR' ) && is_string( WP_CONTENT_DIR ) && '' !== WP_CONTENT_DIR ) {
	$backupridge_dirs[] = array(
		'dir'  => WP_CONTENT_DIR . '/backupridge',
		'root' => WP_CONTENT_DIR,
	);
}
if ( function_exists( 'wp_upload_dir' ) ) {
	$backupridge_upload = wp_upload_dir();
	if ( empty( $backupridge_upload['error'] ) && ! empty( $backupridge_upload['basedir'] ) ) {
		$backupridge_dirs[] = array(
			'dir'  => $backupridge_upload['basedir'] . '/backupridge',
			'root' => $backupridge_upload['basedir'],
		);
	}
}

foreach ( $backupridge_dirs as $backupridge_entry ) {
	$backupridge_remove_dir_if_safe( $backupridge_entry['dir'], $backupridge_entry['root'] );
}
