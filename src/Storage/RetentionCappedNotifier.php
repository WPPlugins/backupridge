<?php
/**
 * Persists the most recent capped-but-converging retention pass for the admin notice.
 *
 * @package BackupRidge
 * @since 1.40.0
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Listens for `backupridge_retention_capped` and stores the most recent occurrence in a
 * transient so {@see \BackupRidge\Admin\AdminPage::maybe_show_retention_capped_notice()} can
 * surface it. Deliberately separate from {@see RetentionErrorNotifier}: a capped-but-converging
 * pass (a legitimate backlog draining over a few nightly runs, by design since #1055) is not a
 * failure needing investigation, and mixing the two into one "last event wins" slot would let an
 * unrelated destination's genuine failure silently replace an actionable capped notice, or vice
 * versa (#1060).
 *
 * Registered unconditionally in {@see \BackupRidge\Core\Plugin::init()}, not gated behind
 * is_admin(), for the same reason as {@see RetentionErrorNotifier}: the event this reacts to
 * fires from cron.
 *
 * @since 1.40.0
 */
class RetentionCappedNotifier {

	/**
	 * Transient key holding the most recent capped retention pass.
	 *
	 * @since 1.40.0
	 */
	public const TRANSIENT_KEY = 'backupridge_retention_last_capped';

	/**
	 * How long the stored notice survives before {@see get_last_capped()} stops returning it,
	 * even if never dismissed -- matches {@see RetentionErrorNotifier}'s TTL for the same
	 * reason: a capped pass from a month ago naming a destination that may no longer even be
	 * configured is no longer useful to surface.
	 *
	 * @since 1.40.0
	 */
	private const TRANSIENT_TTL = 30 * \DAY_IN_SECONDS;

	/**
	 * Register the listener.
	 *
	 * @since 1.40.0
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'backupridge_retention_capped', [ self::class, 'record' ], 10, 6 );
	}

	/**
	 * Store the capped pass for the admin notice.
	 *
	 * @since 1.40.0
	 *
	 * @param string            $provider_id    Configured-provider key the pass ran against.
	 * @param AbstractProvider  $provider       Destination the pass ran against.
	 * @param array<int,string> $deferred_stems Run stems deferred past this pass by the cap.
	 * @param int               $planned        Runs that were due for deletion before capping.
	 * @param int               $partition_size Total runs evaluated this pass.
	 * @param int               $capped_count   Runs actually deleted this pass (after capping).
	 * @return void
	 */
	public static function record( string $provider_id, AbstractProvider $provider, array $deferred_stems, int $planned, int $partition_size, int $capped_count ): void {
		\set_transient(
			self::TRANSIENT_KEY,
			[
				'provider_id'    => $provider_id,
				'provider'       => $provider->get_display_name(),
				'deferred_stems' => array_values( array_map( 'strval', $deferred_stems ) ),
				'planned'        => $planned,
				'partition_size' => $partition_size,
				'capped_count'   => $capped_count,
				'time'           => \time(),
			],
			self::TRANSIENT_TTL
		);
	}

	/**
	 * Get the stored capped pass, if any.
	 *
	 * @since 1.40.0
	 *
	 * @return array{provider_id: string, provider: string, deferred_stems: array<int,string>, planned: int, partition_size: int, capped_count: int, time: int}|null
	 */
	public static function get_last_capped(): ?array {
		$stored = \get_transient( self::TRANSIENT_KEY );
		if ( ! \is_array( $stored ) || ! isset( $stored['provider_id'], $stored['time'] ) ) {
			return null;
		}

		return [
			'provider_id'    => (string) $stored['provider_id'],
			'provider'       => isset( $stored['provider'] ) ? (string) $stored['provider'] : '',
			'deferred_stems' => isset( $stored['deferred_stems'] ) && is_array( $stored['deferred_stems'] )
				? array_values( array_map( 'strval', $stored['deferred_stems'] ) )
				: [],
			'planned'        => isset( $stored['planned'] ) ? (int) $stored['planned'] : 0,
			'partition_size' => isset( $stored['partition_size'] ) ? (int) $stored['partition_size'] : 0,
			'capped_count'   => isset( $stored['capped_count'] ) ? (int) $stored['capped_count'] : 0,
			'time'           => (int) $stored['time'],
		];
	}

	/**
	 * Clear the stored notice. Called once the admin approves the pass (its cause is resolved)
	 * and used by tests; dismissal without approving is tracked separately in user meta (see
	 * AdminPage) so a fresh capped pass still surfaces even while an older one is dismissed.
	 *
	 * @since 1.40.0
	 *
	 * @return void
	 */
	public static function clear(): void {
		\delete_transient( self::TRANSIENT_KEY );
	}
}
