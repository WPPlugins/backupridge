<?php
/**
 * Persists the most recent retention-pass error for the admin notice.
 *
 * @package BackupRidge
 * @since 1.35.2
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Listens for `backupridge_retention_error` and stores the most recent occurrence in a
 * transient so {@see \BackupRidge\Admin\AdminPage::maybe_show_retention_error_notice()} can
 * surface it. The pass that raises this action typically runs on WP-Cron — a one-off
 * admin_notices render at the moment of failure would never be seen — so the error is
 * captured here and read back on the next admin page load instead (#424).
 *
 * Registered unconditionally in {@see \BackupRidge\Core\Plugin::init()}, not gated behind
 * is_admin(), for the same reason as {@see \BackupRidge\Core\UpdateGuard}: the event this
 * reacts to fires from cron.
 *
 * @since 1.35.2
 */
class RetentionErrorNotifier {

	/**
	 * Transient key holding the most recent retention error.
	 *
	 * @since 1.35.2
	 */
	public const TRANSIENT_KEY = 'backupridge_retention_last_error';

	/**
	 * How long the stored error survives before {@see get_last_error()} stops returning it,
	 * even if never dismissed — an error from a month ago naming a destination that may no
	 * longer even be configured is no longer useful to surface.
	 *
	 * @since 1.35.2
	 */
	private const TRANSIENT_TTL = 30 * \DAY_IN_SECONDS;

	/**
	 * Register the listener.
	 *
	 * @since 1.35.2
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'backupridge_retention_error', [ self::class, 'record' ], 10, 3 );
	}

	/**
	 * Store the error for the admin notice.
	 *
	 * @since 1.35.2
	 *
	 * @param string                $message  Error message.
	 * @param AbstractProvider|null $provider Destination the error occurred on, or null when
	 *                                        the failure isn't scoped to one provider.
	 * @param array<string, string> $context  Optional. `kind`: a {@see RetentionDeleteFailureMessage}
	 *                                        KIND_* constant, meaning $message is a complete,
	 *                                        user-ready text the notice prints as-is (#1525).
	 *                                        `destination`: display name to use when no $provider
	 *                                        object could be built.
	 * @return void
	 */
	public static function record( string $message, ?AbstractProvider $provider = null, array $context = [] ): void {
		$destination = null !== $provider ? $provider->get_display_name() : (string) ( $context['destination'] ?? '' );
		\set_transient(
			self::TRANSIENT_KEY,
			[
				'message'  => $message,
				'provider' => $destination,
				'kind'     => (string) ( $context['kind'] ?? '' ),
				'time'     => \time(),
			],
			self::TRANSIENT_TTL
		);
	}

	/**
	 * Get the stored error, if any.
	 *
	 * @since 1.35.2
	 *
	 * @return array{message: string, provider: string, kind: string, time: int}|null
	 */
	public static function get_last_error(): ?array {
		$stored = \get_transient( self::TRANSIENT_KEY );
		if ( ! \is_array( $stored ) || ! isset( $stored['message'], $stored['time'] ) ) {
			return null;
		}

		return [
			'message'  => (string) $stored['message'],
			'provider' => isset( $stored['provider'] ) ? (string) $stored['provider'] : '',
			'kind'     => isset( $stored['kind'] ) ? (string) $stored['kind'] : '',
			'time'     => (int) $stored['time'],
		];
	}

	/**
	 * Clear the stored error, but only when it was recorded for this destination (#1453).
	 *
	 * Called by {@see StorageManager::enforce_retention()} after a pass on $provider finishes
	 * without raising any retention error, so the notice stops claiming pruning is broken once
	 * the destination has recovered. The transient holds a single slot, so an error that
	 * belongs to another destination is left alone. An error stored with no destination
	 * (raised outside a per-provider pass, e.g. by the backup engine or the scheduler) is also
	 * left alone: one clean destination says nothing about it, so it stays until it is
	 * dismissed, overwritten by a newer error, or ages out on the transient TTL.
	 *
	 * Destinations are matched by display name, the only identity record() stores.
	 *
	 * @since 1.47.1
	 *
	 * @param AbstractProvider $provider Destination whose retention pass just succeeded.
	 * @return void
	 */
	public static function clear_for_provider( AbstractProvider $provider ): void {
		$error = self::get_last_error();
		if ( null === $error || '' === $error['provider'] ) {
			return;
		}
		if ( $error['provider'] !== $provider->get_display_name() ) {
			return;
		}
		self::clear();
	}

	/**
	 * Clear the stored error. Used by tests and {@see clear_for_provider()}; dismissal of the notice itself is tracked
	 * separately in user meta (see AdminPage) so a fresh error still surfaces even while an
	 * older one is dismissed.
	 *
	 * @since 1.35.2
	 *
	 * @return void
	 */
	public static function clear(): void {
		\delete_transient( self::TRANSIENT_KEY );
	}
}
