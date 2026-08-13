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
		\add_action( 'backupridge_retention_error', [ self::class, 'record' ], 10, 2 );
	}

	/**
	 * Store the error for the admin notice.
	 *
	 * @since 1.35.2
	 *
	 * @param string                $message  Error message.
	 * @param AbstractProvider|null $provider Destination the error occurred on, or null when
	 *                                        the failure isn't scoped to one provider.
	 * @return void
	 */
	public static function record( string $message, ?AbstractProvider $provider = null ): void {
		\set_transient(
			self::TRANSIENT_KEY,
			[
				'message'  => $message,
				'provider' => null !== $provider ? $provider->get_display_name() : '',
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
	 * @return array{message: string, provider: string, time: int}|null
	 */
	public static function get_last_error(): ?array {
		$stored = \get_transient( self::TRANSIENT_KEY );
		if ( ! \is_array( $stored ) || ! isset( $stored['message'], $stored['time'] ) ) {
			return null;
		}

		return [
			'message'  => (string) $stored['message'],
			'provider' => isset( $stored['provider'] ) ? (string) $stored['provider'] : '',
			'time'     => (int) $stored['time'],
		];
	}

	/**
	 * Clear the stored error. Used by tests; dismissal of the notice itself is tracked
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
