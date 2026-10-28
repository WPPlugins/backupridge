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
	 * Transient key prefix (suffixed with the job ID) marking that an advisory email
	 * has already been sent for a job, so repeat triggers within the cooldown window
	 * cannot flood the recipient's inbox (#547). Only the email channel is capped;
	 * the admin-notice transient keeps updating on every trigger.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const EMAIL_SENT_TRANSIENT_PREFIX = 'backupridge_health_advisory_sent_';

	/**
	 * Minimum window between advisory emails for the same job (6 hours, matching
	 * NOTICE_TTL_SECONDS).
	 *
	 * @since 1.0.0
	 * @var int
	 */
	public const EMAIL_COOLDOWN_SECONDS = self::NOTICE_TTL_SECONDS;

	/**
	 * Register the action listener (call once, e.g. from Plugin::init()).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'backupridge_health_advisory_triggered', [ self::class, 'handle' ], 10, 2 );
		\add_action( 'backupridge_backup_finalized', [ self::class, 'maybe_auto_resolve' ], 10, 1 );
	}

	/**
	 * Handle a triggered health advisory: set the admin-notice transient and, for
	 * unattended scheduled backups, email the site's existing backup-notification
	 * The email channel is rate-limited to one send per job per EMAIL_COOLDOWN_SECONDS
	 * so a re-triggering advisory can never flood the inbox (#547).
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
		$email_enabled = ! empty( $settings['email_on_failure'] ) || ! empty( $settings['email_on_success'] ) || ! empty( $settings['email_on_scheduled_success'] );
		if ( ! $email_enabled ) {
			return;
		}

		if ( false !== \get_transient( self::EMAIL_SENT_TRANSIENT_PREFIX . $job_id ) ) {
			return;
		}
		\set_transient( self::EMAIL_SENT_TRANSIENT_PREFIX . $job_id, \time(), self::EMAIL_COOLDOWN_SECONDS );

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

	/**
	 * Clear the displayed notice, but only when it belongs to the given job
	 * (#1028 direction 4). Job-scoped rather than unconditional so a job that
	 * finishes clean cannot clear a *different*, still-relevant job's warning
	 * out from under it -- e.g. two schedules overlapping, one degrading while
	 * the other completes without incident.
	 *
	 * @since 1.37.2
	 *
	 * @param string $job_id Job ID to clear the notice for.
	 * @return void
	 */
	public static function clear_for_job( string $job_id ): void {
		if ( '' === $job_id ) {
			return;
		}
		$notice = self::get_notice();
		if ( null !== $notice && $notice['job_id'] === $job_id ) {
			\delete_transient( self::NOTICE_TRANSIENT );
		}
	}

	/**
	 * Auto-resolve the degradation-tier notice once its own job finishes without
	 * the condition that triggered it still being observed (#1028 direction 4):
	 * the same principle SettingsDriftAdvisor's signature-clearing already
	 * applied to its own dedup state, extended here to the user-visible notice
	 * itself. A finished job is, by definition, no longer degrading or running
	 * long -- StatusManager's last recorded verdict for it (persisted per
	 * status update, not just at finalize) is the freshest evidence available.
	 *
	 * @since 1.37.2
	 *
	 * @param array<string, mixed> $job Finalized job array (as passed by BackupEngine).
	 * @return void
	 */
	public static function maybe_auto_resolve( array $job ): void {
		$job_id = (string) ( $job['id'] ?? '' );
		if ( '' === $job_id ) {
			return;
		}
		// Distinguish "no status record at all" (unknown -- leave the notice alone)
		// from "a status record that explicitly shows no degradation" (resolved):
		// absence of evidence is not evidence of resolution.
		$status = \get_option( 'backupridge_status_' . $job_id, null );
		if ( ! \is_array( $status ) ) {
			return;
		}
		if ( empty( $status['degradation_detected'] ) ) {
			self::clear_for_job( $job_id );
		}
	}
}
