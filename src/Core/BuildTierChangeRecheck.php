<?php
/**
 *
 * @package BackupRidge
 * @since 1.47.0
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules a one-off storage connection check when the build tier changes.
 *
 * instantiated, so an upload or check marks it `unavailable` in settings. Reinstalling Pro
 * did not clear that: only a manual Test Connection or the daily health check did, and in
 * the meantime Settings refuses to keep the destination on a schedule. This watches the
 * version-change hook) is covered too.
 *
 * @since 1.47.0
 */
final class BuildTierChangeRecheck {

	/**
	 *
	 * @since 1.47.0
	 */
	public const OPTION = 'backupridge_build_tier';

	/**
	 * Cron hook that runs StorageManager::run_scheduled_connection_checks().
	 *
	 * @since 1.47.0
	 */
	public const CHECK_HOOK = 'backupridge_storage_connection_check';

	/**
	 * Delay before the re-check, so it runs in a cron request, not the page load that noticed.
	 *
	 * @since 1.47.0
	 */
	public const DELAY_SECONDS = 60;

	/**
	 * Test override for Pro build detection (null = real signal).
	 *
	 * @var bool|null
	 */
	private static ?bool $pro_override = null;

	/**
	 * Set the Pro build override for tests.
	 *
	 * @since 1.47.0
	 *
	 * @return void
	 */
	public static function set_pro_override( ?bool $value ): void {
		self::$pro_override = $value;
	}

	/**
	 * Current build tier.
	 *
	 * Reads the Pro build constant, not class_exists(), so an autoload failure can never
	 *
	 * @since 1.47.0
	 *
	 */
	private static function current_tier(): string {
		if ( null !== self::$pro_override ) {
			return self::$pro_override ? 'pro' : 'free';
		}
		return 'free';
	}

	/**
	 * Record the tier and, on a change, queue a re-check if any enabled destination is
	 * flagged unavailable. Called early in Plugin::init() on every request; an unchanged
	 * tier costs one autoloaded option read.
	 *
	 * @since 1.47.0
	 *
	 * @return void
	 */
	public static function maybe_schedule(): void {
		$tier   = self::current_tier();
		$stored = \get_option( self::OPTION, '' );
		if ( $tier === $stored ) {
			return;
		}
		\update_option( self::OPTION, $tier, true );

		if ( ! self::has_unavailable_destination() ) {
			return;
		}
		if ( false !== \wp_next_scheduled( self::CHECK_HOOK ) ) {
			return;
		}
		\wp_schedule_single_event( \time() + self::DELAY_SECONDS, self::CHECK_HOOK );
	}

	/**
	 * Whether any enabled configured destination is currently flagged unavailable.
	 *
	 * @since 1.47.0
	 *
	 * @return bool
	 */
	private static function has_unavailable_destination(): bool {
		$settings = \get_option( 'backupridge_settings', [] );
		if ( ! \is_array( $settings ) || ! isset( $settings['storage_providers'] ) || ! \is_array( $settings['storage_providers'] ) ) {
			return false;
		}
		foreach ( $settings['storage_providers'] as $config ) {
			if ( ! \is_array( $config ) || ! ( $config['enabled'] ?? true ) ) {
				continue;
			}
			if ( 'unavailable' === ( $config['status'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}
}
