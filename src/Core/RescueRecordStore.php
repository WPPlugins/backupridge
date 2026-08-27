<?php
/**
 * Rescue record storage for the self-healing epic (#1009).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class RescueRecordStore
 *
 * Single source of truth for "an auto-action happened" records, written by
 * {@see PostUpdateHealthChecker} (#1010, mechanism 'loopback') and the crash sentinel
 * (#1011, mechanism 'sentinel'), read by the "site rescued" notice, email, and webhook
 * layer (#1013). Keyed by the triggering pre_update job's id so a mechanism can safely
 * call {@see record()} more than once for the same job without creating duplicates.
 *
 * @since 1.41.0
 */
class RescueRecordStore {

	/**
	 * Option name the records are stored under (single array, autoload off).
	 *
	 * @since 1.41.0
	 */
	public const OPTION_KEY = 'backupridge_rescue_records';

	/**
	 * Maximum number of records to retain (oldest by detected_at dropped first).
	 *
	 * @since 1.41.0
	 */
	private const MAX_RECORDS = 50;

	/**
	 * Record an auto-action.
	 *
	 * Expected keys: job_id (the triggering pre_update job's id), mechanism ('loopback'
	 * or 'sentinel'), target (update target: type/slug/name/from_version/to_version),
	 * action_taken ('files_restored' or 'plugin_deactivated'), and optionally
	 * detected_at (Unix timestamp; defaults to now).
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed> $record Rescue record fields, see above.
	 * @return array<string, mixed> The stored (normalized) record.
	 */
	public static function record( array $record ): array {
		$normalized = [
			'job_id'            => (string) ( $record['job_id'] ?? '' ),
			'mechanism'         => (string) ( $record['mechanism'] ?? '' ),
			'target'            => is_array( $record['target'] ?? null ) ? $record['target'] : [],
			'action_taken'      => (string) ( $record['action_taken'] ?? '' ),
			'detected_at'       => isset( $record['detected_at'] ) ? (int) $record['detected_at'] : time(),
			'dismissed_by_user' => [],
		];

		$records                          = self::all();
		$records[ $normalized['job_id'] ] = $normalized;

		if ( count( $records ) > self::MAX_RECORDS ) {
			uasort(
				$records,
				static function ( array $a, array $b ): int {
					return $b['detected_at'] <=> $a['detected_at'];
				}
			);
			$records = array_slice( $records, 0, self::MAX_RECORDS, true );
		}

		\update_option( self::OPTION_KEY, $records, false );

		return $normalized;
	}

	/**
	 * Fetch a single record by job_id.
	 *
	 * @since 1.41.0
	 *
	 * @param string $job_id Job id.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $job_id ): ?array {
		$records = self::all();
		return $records[ $job_id ] ?? null;
	}

	/**
	 * Fetch every stored record, keyed by job_id.
	 *
	 * @since 1.41.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$records = \get_option( self::OPTION_KEY, [] );
		return is_array( $records ) ? $records : [];
	}

	/**
	 * Most recent record this user has not dismissed, or null if none.
	 *
	 * @since 1.41.0
	 *
	 * @param int $user_id User id.
	 * @return array<string, mixed>|null
	 */
	public static function get_most_recent_undismissed( int $user_id ): ?array {
		$undismissed = array_filter(
			self::all(),
			static function ( array $record ) use ( $user_id ): bool {
				return empty( $record['dismissed_by_user'][ $user_id ] );
			}
		);

		if ( empty( $undismissed ) ) {
			return null;
		}

		uasort(
			$undismissed,
			static function ( array $a, array $b ): int {
				return $b['detected_at'] <=> $a['detected_at'];
			}
		);

		return reset( $undismissed );
	}

	/**
	 * Human-readable description of a rescue record, shared by the admin notice
	 * (#1013's SiteRescuedNotice), the rescue email, and the webhook payload
	 * (WebhookPayloadBuilder::encode_site_rescued()) so all three agree on wording.
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed> $record A rescue record (or webhook-payload-shaped
	 *                                     array with the same target/action_taken keys).
	 * @return array{what_broke: string, action_label: string}
	 */
	public static function describe( array $record ): array {
		$target       = is_array( $record['target'] ?? null ) ? $record['target'] : [];
		$target_name  = (string) ( $target['name'] ?? $target['slug'] ?? \__( 'a plugin', 'backupridge' ) );
		$from_version = (string) ( $target['from_version'] ?? '' );
		$to_version   = (string) ( $target['to_version'] ?? '' );
		$what_broke   = '' !== $from_version && '' !== $to_version
			? \sprintf( '%1$s %2$s → %3$s', $target_name, $from_version, $to_version )
			: $target_name;

		$action_label = 'plugin_deactivated' === ( $record['action_taken'] ?? '' )
			? \__( 'Plugin deactivated', 'backupridge' )
			: \__( 'Files restored', 'backupridge' );

		return [
			'what_broke'    => $what_broke,
			'action_label'  => $action_label,
		];
	}

	/**
	 * Mark a record dismissed by a user. No-op if the record does not exist.
	 *
	 * @since 1.41.0
	 *
	 * @param string $job_id  Job id.
	 * @param int    $user_id User id.
	 * @return void
	 */
	public static function dismiss( string $job_id, int $user_id ): void {
		$records = self::all();
		if ( ! isset( $records[ $job_id ] ) ) {
			return;
		}
		$records[ $job_id ]['dismissed_by_user'][ $user_id ] = time();
		\update_option( self::OPTION_KEY, $records, false );
	}
}
