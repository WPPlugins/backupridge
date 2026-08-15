<?php
/**
 * Backup completion webhook delivery (all plugin builds).
 *
 * POSTs JSON to the configured webhook URL using the selected format: generic JSON,
 * Slack incoming webhook, or Discord webhook. BackupRidge Pro may later register
 * additional handlers for custom templates and advanced routing.
 *
 * @package BackupRidge
 * @since 1.23.0
 */

namespace BackupRidge\Reporting;

use BackupRidge\Utils\WebhookPayloadBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Sends webhook notifications when backups complete or fail (per notification settings).
 *
 * @since 1.23.0
 */
class SimpleWebhookNotifier {

	/**
	 * Register the backupridge_send_webhook handler.
	 *
	 * @since 1.23.0
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'backupridge_send_webhook', [ self::class, 'send' ], 10, 1 );
	}

	/**
	 * Fire-and-forget POST using the configured webhook format.
	 *
	 * @since 1.23.0
	 *
	 * @param array<string, mixed> $job Job data.
	 *
	 * @return void
	 */
	public static function send( array $job ): void {
		$settings = $job['settings_snapshot'] ?? \get_option( 'backupridge_settings', [] );
		if ( empty( $settings['webhook_enabled'] ) ) {
			return;
		}
		$url = (string) ( $settings['webhook_url'] ?? '' );
		if ( '' === $url || ! \wp_http_validate_url( $url ) ) {
			return;
		}
		$format = WebhookPayloadBuilder::normalize_format(
			(string) ( $settings['webhook_format'] ?? WebhookPayloadBuilder::FORMAT_GENERIC )
		);
		$body   = WebhookPayloadBuilder::encode_job( $format, $job );
		\wp_remote_post(
			$url,
			[
				'body'      => $body,
				'headers'   => [ 'Content-Type' => 'application/json' ],
				'timeout'   => 10,
				'blocking'  => false,
			]
		);
	}
}
