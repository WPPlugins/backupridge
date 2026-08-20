<?php
/**
 *
 * A continuously enforced floor, complementary to the one-shot preflight
 * and .../backups must never be allowed to drop below a configured reserve,
 * regardless of what any size estimate said (#1102).
 *
 * Pure decision logic lives here (no WordPress calls), mirroring
 * Retention\RetentionPolicy so it stays trivially unit-testable; the thin
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Disk space reserve evaluator
 */
class DiskSpaceReserve {

	/**
	 * Reserve expressed as an absolute amount (disk_reserve_value_mb).
	 *
	 * @var string
	 */
	public const MODE_ABSOLUTE = 'absolute';

	/**
	 * Reserve expressed as a percentage of total disk capacity (disk_reserve_value_percent).
	 *
	 * @var string
	 */
	public const MODE_PERCENTAGE = 'percentage';

	/**
	 * Compute the reserve threshold in bytes for a given configuration.
	 *
	 * Percentage mode is computed against a manually declared quota when one is
	 * set, in preference to $total_bytes. This is the cheap, honest mitigation
	 * called for by #1102: on a lot of shared hosting, disk_total_space() (like
	 * device is meaningless headroom while the real, much smaller quota fills.
	 * A user-declared quota fixes the denominator even though it cannot fix
	 *
	 * @param string $mode              MODE_ABSOLUTE or MODE_PERCENTAGE.
	 * @param float  $value_mb          Reserve amount in MB (absolute mode).
	 * @param float  $value_percent     Reserve amount in percent, 0-100 (percentage mode).
	 * @param int    $total_bytes       Total disk capacity in bytes (percentage mode; from disk_total_space()).
	 * @param int    $manual_quota_mb   Optional. User-declared host quota in MB; when > 0, overrides $total_bytes for percentage mode.
	 * @return int Reserve threshold in bytes (never negative).
	 */
	public static function reserve_bytes( string $mode, float $value_mb, float $value_percent, int $total_bytes, int $manual_quota_mb = 0 ): int {
		if ( self::MODE_PERCENTAGE === $mode ) {
			$total = $manual_quota_mb > 0 ? $manual_quota_mb * 1024 * 1024 : $total_bytes;
			if ( $total <= 0 ) {
				return 0;
			}
			return (int) round( $total * ( max( 0.0, min( 100.0, $value_percent ) ) / 100 ) );
		}
		return (int) round( max( 0.0, $value_mb ) * 1024 * 1024 );
	}

	/**
	 *
	 * @param int      $reserve_bytes Reserve threshold in bytes.
	 *              blocking every backup on a host where this signal is unavailable).
	 */
	public static function has_room( ?int $free_bytes, int $reserve_bytes ): bool {
		if ( null === $free_bytes ) {
			return true;
		}
		return $free_bytes >= $reserve_bytes;
	}

	/**
	 *
	 * @param string $path            Directory to check (the local volume holding tmp/backups).
	 * @param string $mode            MODE_ABSOLUTE or MODE_PERCENTAGE.
	 * @param float  $value_mb        Reserve amount in MB (absolute mode).
	 * @param float  $value_percent   Reserve amount in percent, 0-100 (percentage mode).
	 * @param int    $manual_quota_mb Optional. User-declared host quota in MB; overrides detected total for percentage mode.
	 */
	public static function check_path( string $path, string $mode, float $value_mb, float $value_percent, int $manual_quota_mb = 0 ): array {
		// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- disk_*_space() warn on paths PHP cannot stat (e.g. open_basedir); false is the documented failure signal.
		$free = @disk_free_space( $path );
		$total = @disk_total_space( $path );

		$free_bytes  = ( false === $free ) ? null : (int) $free;
		$total_bytes = ( false === $total ) ? 0 : (int) $total;

		$reserve = self::reserve_bytes( $mode, $value_mb, $value_percent, $total_bytes, $manual_quota_mb );

		return [
			'ok'            => self::has_room( $free_bytes, $reserve ),
			'free_bytes'    => $free_bytes,
			'reserve_bytes' => $reserve,
		];
	}

	/**
	 * Filterable "practically full" threshold used to classify a write/close/transfer
	 * failure as disk-full rather than some other I/O error (#1096). A static accessor
	 * rather than a raw constant so tests can force both branches deterministically
	 * against a real filesystem -- the same technique check_path()'s own tests already
	 *
	 * @since 1.39.0
	 * @return int Threshold in bytes.
	 */
	public static function disk_full_threshold_bytes(): int {
		return (int) \apply_filters( 'backupridge_disk_full_threshold_bytes', 5 * 1024 * 1024 );
	}

	/**
	 * (#1096) -- the reactive counterpart to check_path()'s continuously-enforced,
	 * user-configurable reserve (#1102). This one has no setting: its only job is
	 * telling a genuine near-ENOSPC failure apart from a transient or
	 * permissions-related one at the point a write/close/transfer already failed.
	 *
	 * @since 1.39.0
	 *
	 * @param string $path Directory on the volume to check.
	 */
	public static function is_near_full( string $path ): array {
		$result = self::check_path( $path, self::MODE_ABSOLUTE, self::disk_full_threshold_bytes() / ( 1024 * 1024 ), 0.0 );
		return [
			'near_full'  => ! $result['ok'],
			'free_bytes' => $result['free_bytes'],
		];
	}
}
