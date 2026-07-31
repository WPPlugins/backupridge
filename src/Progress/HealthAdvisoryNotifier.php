<?php
/**
 * Delivers the backup health advisory (#522) to the existing notification channels.
 *
 * StatusManager fires `backupridge_health_advisory_triggered` once per job/phase when
 * the ETA-warning threshold is exceeded or sustained throughput degradation is
 * detected. This class reacts to that hook: it surfaces an admin notice, and — for
 * unattended scheduled backups — reuses the existing email notification channel so the
 * job does not grind silently for hours/days without anyone noticing. Advisory only:
 * never aborts or alters a running job.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Progress;

defined( 'ABSPATH' ) || exit;

/**
 * Class HealthAdvisoryNotifier
 *
 * @since 1.0.0
 */
class HealthAdvisoryNotifier {

	/**
	 * Transient key holding the most recent advisory for the admin notice.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const NOTICE_TRANSIENT = 'backupridge_health_advisory_notice';

	/**
	 * How long the admin notice transient is kept (6 hours).
	 *
	 * @since 1.0.0
	 * @var int
	 */
	public const NOTICE_TTL_SECONDS = 21600;

	/**
	 * Register the action listener (call once, e.g. from Plugin::init()).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'backupridge_health_advisory_triggered', [ self::class, 'handle' ], 10, 2 );
	}

	/**
	 * Handle a triggered health advisory: set the admin-notice transient and, for
	 * unattended scheduled backups, email the site's existing backup-notification
	 *
	 * Webhook delivery is intentionally not wired here: the existing webhook payload
	 * builder is shaped around a completed job (duration, archive size, status), and
	 * reusing it mid-run would produce a confusing payload; see PR description for #522.
	 *
	 * @since 1.0.0
	 *
	 * @param string        $job_id  Job ID.
	 * @param string        $message Advisory message (plain language, already built by StatusManager).
	 * @param callable|null $mailer  Optional mailer override for testing: (string $to, string $subject, string $body): void.
	 * @return void
	 */
	public static function handle( string $job_id, string $message, ?callable $mailer = null ): void {
		\set_transient(
			self::NOTICE_TRANSIENT,
			[
				'job_id'  => $job_id,
				'message' => $message,
			],
			self::NOTICE_TTL_SECONDS
		);

		$job = \get_option( 'backupridge_job_' . $job_id );
		if ( ! \is_array( $job ) ) {
			return;
		}

		$settings      = $job['settings_snapshot'] ?? \get_option( 'backupridge_settings', [] );
		$email_enabled = ! empty( $settings['email_on_failure'] ) || ! empty( $settings['email_on_success'] );
		if ( ! $email_enabled ) {
			return;
		}

		$to      = ! empty( $settings['notification_email'] ) ? $settings['notification_email'] : \get_option( 'admin_email' );
		$subject = \sprintf(
			/* translators: %s: site name */
			\__( '[%s] Backup Health Warning', 'backupridge' ),
			\function_exists( 'get_bloginfo' ) ? \get_bloginfo( 'name' ) : ''
		);

		if ( null !== $mailer ) {
			$mailer( $to, $subject, $message );
		} elseif ( \function_exists( 'wp_mail' ) ) {
			\wp_mail( $to, $subject, $message );
		}
	}

	/**
	 * Get the current advisory notice (if any) for rendering in wp-admin.
	 *
	 * @since 1.0.0
	 *
	 * @return array{job_id: string, message: string}|null
	 */
	public static function get_notice(): ?array {
		$notice = \get_transient( self::NOTICE_TRANSIENT );
		if ( ! \is_array( $notice ) || empty( $notice['message'] ) ) {
			return null;
		}
		return [
			'job_id'  => (string) ( $notice['job_id'] ?? '' ),
			'message' => (string) $notice['message'],
		];
	}
}
