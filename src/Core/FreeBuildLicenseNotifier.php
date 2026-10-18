<?php
/**
 *
 * @package BackupRidge
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 *
 * silently replacing a licensed Pro build: that guard stops the swap from starting,
 * but does nothing for a swap that already happened some other way (a manual ZIP
 * cannot self-heal back to Pro (#995), so the only thing left to do is make sure the
 * site owner finds out -- a persistent admin notice (see
 * one email/webhook so it reaches someone who isn't watching wp-admin.
 *
 * Reads `backupridge_license_key`/`backupridge_license_status` directly via
 * cannot ask them.
 *
 * @since 1.45.3
 */
class FreeBuildLicenseNotifier {

	/**
	 * Option flag recording that the one-time email/webhook has already fired for the
	 * currently-detected condition, so reloading wp-admin doesn't resend it every time.
	 *
	 * @since 1.45.3
	 */
	public const OPTION_NOTIFIED = 'backupridge_free_build_license_notified';

	/**
	 * Test override for Pro build detection (null = use the real build-type signal).
	 * Same-purpose override already used elsewhere for the equivalent reason
	 * assuming test afterwards.
	 *
	 * @var bool|null
	 */
	private static ?bool $pro_override = null;

	/**
	 * Set Pro build override for tests. When non-null, is_applicable() treats this as
	 * the build type instead of checking the real signal.
	 *
	 * @since 1.45.3
	 *
	 * @return void
	 */
	public static function set_pro_override( ?bool $value ): void {
		self::$pro_override = $value;
	}

	/**
	 * Whether the current build is Pro (real signal or test override).
	 *
	 *
	 * @since 1.45.3
	 *
	 * @return bool
	 */
	private static function is_pro_build(): bool {
		if ( null !== self::$pro_override ) {
			return self::$pro_override;
		}
		return false;
	}

	/**
	 * left over from before a downgrade (plugin#1417's detection condition).
	 *
	 * saved) and for a site that has since cleared its own license option (e.g. an
	 * intentional Pro uninstall) -- both leave backupridge_license_key empty.
	 *
	 * @since 1.45.3
	 *
	 * @return bool
	 */
	public static function is_applicable(): bool {
		if ( self::is_pro_build() ) {
			return false;
		}
		$license_key = \get_option( 'backupridge_license_key', '' );
		if ( ! \is_string( $license_key ) || '' === \trim( $license_key ) ) {
			return false;
		}
		return 'valid' === \get_option( 'backupridge_license_status', '' );
	}

	/**
	 * Message shared by the admin notice, the email, and the webhook.
	 *
	 * @since 1.45.3
	 *
	 * @return string
	 */
	public static function message(): string {
		return \__(
			'This site was running BackupRidge Pro with a valid license, but is now running the Free build. Some features (advanced scheduling, cloud storage destinations, encryption, GFS retention tiers) are no longer active.',
			'backupridge'
		);
	}

	/**
	 * Send the one-time email + webhook the first time is_applicable() is seen true.
	 * Resets the "already notified" flag once the condition clears, so a later
	 * recurrence (e.g. the license option reappearing after another bad swap) notifies
	 * again instead of staying silent forever.
	 *
	 * @since 1.45.3
	 *
	 * @param callable|null $mailer Optional mailer callable (to, subject, body), for testing.
	 *                              When null, wp_mail() is used.
	 * @return void
	 */
	public static function maybe_notify( ?callable $mailer = null ): void {
		if ( ! self::is_applicable() ) {
			if ( \get_option( self::OPTION_NOTIFIED, false ) ) {
				\delete_option( self::OPTION_NOTIFIED );
			}
			return;
		}
		if ( \get_option( self::OPTION_NOTIFIED, false ) ) {
			return;
		}

		$settings = \get_option( 'backupridge_settings', [] );
		self::send_email( \is_array( $settings ) ? $settings : [], $mailer );
		\do_action(
			'backupridge_send_webhook',
			[
				'id'     => 'free-build-license-' . \time(),
				'status' => 'free_build_license_orphaned',
			]
		);

		\update_option( self::OPTION_NOTIFIED, \time(), false );
	}

	/**
	 * Send the email half of maybe_notify().
	 *
	 * @since 1.45.3
	 *
	 * @param array<string, mixed> $settings Plugin settings (for notification_email).
	 * @param callable|null        $mailer   Optional mailer callable, see maybe_notify().
	 * @return void
	 */
	private static function send_email( array $settings, ?callable $mailer ): void {
		$to = ! empty( $settings['notification_email'] ) ? (string) $settings['notification_email'] : (string) \get_option( 'admin_email', '' );
		if ( '' === $to ) {
			return;
		}

		$subject = \sprintf(
			/* translators: %s: site name */
			\__( '[%s] Pro license detected on a Free build', 'backupridge' ),
			\function_exists( 'get_bloginfo' ) ? \get_bloginfo( 'name' ) : ''
		);

		if ( null !== $mailer ) {
			$mailer( $to, $subject, self::message() );
		} elseif ( \function_exists( 'wp_mail' ) ) {
			\wp_mail( $to, $subject, self::message() );
		}
	}
}
