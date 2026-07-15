<?php
/**
 * Pin manager - persistent registry of backup archive stems marked "keep forever".
 *
 * @package BackupRidge
 * @since 1.30.0
 */

namespace BackupRidge\Core;

use BackupRidge\Utils\OptionPersistence;

defined( 'ABSPATH' ) || exit;

/**
 * Static registry of pinned backup stems (#421).
 *
 * A pinned backup must never be deleted by any automatic retention path: {@see Scheduler::cleanup_old_backups()},
 * {@see Scheduler::cleanup_schedule_retention()}, {@see \BackupRidge\Storage\StorageManager::enforce_retention()},
 * and (future, #413) the GFS retention evaluator.
 *
 * Pins are persisted as a flat list of archive stems in a single `wp_options` entry rather than
 * only as a flag on the job record, because `enforce_retention()` groups remote files purely by
 * stem and must be able to honor a pin even after the local job record has been deleted (purged,
 * or removed some other way) — this option is the single source of truth. {@see TaskManager}
 * mirrors the pin state onto the job record's `pinned` flag, but only for UI display; that flag
 * is never consulted by retention logic.
 *
 * @since 1.30.0
 */
class PinManager {

	/**
	 * Option name holding the list of pinned archive stems.
	 *
	 * @since 1.30.0
	 */
	private const OPTION_NAME = 'backupridge_pinned_backups';

	/**
	 * Get all pinned archive stems.
	 *
	 * @since 1.30.0
	 *
	 * @return array<int, string> Pinned stems (deduplicated, reindexed, string values only).
	 */
	public static function get_pinned_stems(): array {
		$stems = \get_option( self::OPTION_NAME, [] );
		if ( ! \is_array( $stems ) ) {
			return [];
		}
		return \array_values( \array_unique( \array_filter( $stems, 'is_string' ) ) );
	}

	/**
	 * Whether a given archive stem is pinned.
	 *
	 * Small, reusable helper so every retention call site (and the future GFS evaluator caller,
	 * #413) can subtract pinned stems from a delete-set the same way protected baseline stems
	 * are already subtracted, without inlining the pin-lookup logic more than once.
	 *
	 * @since 1.30.0
	 *
	 * @param string $stem Archive stem (backup_name_stem, without part suffix or extension).
	 * @return bool True when the stem is pinned.
	 */
	public static function is_stem_pinned( string $stem ): bool {
		if ( '' === $stem ) {
			return false;
		}
		return \in_array( $stem, self::get_pinned_stems(), true );
	}

	/**
	 * Pin an archive stem (no-op if already pinned or the stem is empty).
	 *
	 * @since 1.30.0
	 *
	 * @param string $stem Archive stem to pin.
	 * @return void
	 */
	public static function pin_stem( string $stem ): void {
		if ( '' === $stem ) {
			return;
		}
		$stems = self::get_pinned_stems();
		if ( \in_array( $stem, $stems, true ) ) {
			return;
		}
		$stems[] = $stem;
		OptionPersistence::persist_with_retry( self::OPTION_NAME, \array_values( $stems ), false );
	}

	/**
	 * Unpin an archive stem (no-op if not currently pinned or the stem is empty).
	 *
	 * @since 1.30.0
	 *
	 * @param string $stem Archive stem to unpin.
	 * @return void
	 */
	public static function unpin_stem( string $stem ): void {
		if ( '' === $stem ) {
			return;
		}
		$stems = self::get_pinned_stems();
		$index = \array_search( $stem, $stems, true );
		if ( false === $index ) {
			return;
		}
		unset( $stems[ $index ] );
		$remaining = \array_values( $stems );
		if ( empty( $remaining ) ) {
			\delete_option( self::OPTION_NAME );
		} else {
			OptionPersistence::persist_with_retry( self::OPTION_NAME, $remaining, false );
		}
	}
}
