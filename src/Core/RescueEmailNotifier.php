<?php
/**
 * "Site rescued" email notification (#1013, part of self-healing epic #1009).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class RescueEmailNotifier
 *
 * Same content as {@see \BackupRidge\Admin\SiteRescuedNotice}, delivered by email so
 * the admin hears about a rescue even if they don't load wp-admin soon after. Sent
 * unconditionally (no separate on/off toggle beyond the self_healing_* toggles
 * already gating whether a rescue happens at all) -- unlike routine backup success/
 * failure email, a self-healing rescue is exactly the kind of event an admin wants to
 * hear about regardless of their `email_on_success`/`email_on_failure` preference.
 *
 * @since 1.41.0
 */
class RescueEmailNotifier {

	/**
	 * Send the rescue email.
	 *
	 * @since 1.41.0
	 *
	 * @param array<string, mixed> $record   A rescue record (see {@see RescueRecordStore::record()}).
	 * @param array<string, mixed> $settings Plugin settings (for notification_email).
	 * @param callable|null        $mailer   Optional mailer callable (to, subject, body), for testing.
	 *                                       When null, wp_mail() is used.
	 * @return void
	 */
	public static function send( array $record, array $settings, ?callable $mailer = null ): void {
		$to = ! empty( $settings['notification_email'] ) ? (string) $settings['notification_email'] : (string) \get_option( 'admin_email', '' );
		if ( '' === $to ) {
			return;
		}

		$description = RescueRecordStore::describe( $record );

		$subject = \sprintf(
			/* translators: %s: site name */
			\__( '[%s] Your site was rescued', 'backupridge' ),
			\function_exists( 'get_bloginfo' ) ? \get_bloginfo( 'name' ) : ''
		);

		$body = \sprintf(
			/* translators: 1: what broke, e.g. "Akismet 1.0 → 1.1", 2: action taken, e.g. "Files restored", 3: job id */
			\__( "What broke: %1\$s\nAction taken: %2\$s\nRestore point: %3\$s\n\nThe database was not touched -- only files. Open the Restore Points widget in wp-admin for the full rollback, including the database if you need it.\n", 'backupridge' ),
			$description['what_broke'],
			$description['action_label'],
			(string) ( $record['job_id'] ?? '' )
		);

		if ( null !== $mailer ) {
			$mailer( $to, $subject, $body );
		} elseif ( \function_exists( 'wp_mail' ) ) {
			\wp_mail( $to, $subject, $body );
		}
	}
}
