<?php
/**
 * Builds JSON bodies for outbound webhook notifications.
 *
 * Supports generic JSON (default), Slack incoming webhooks (text field), and
 * Discord webhook API (content field).
 *
 * @package BackupRidge
 * @since 1.22.0
 */

namespace BackupRidge\Utils;

use BackupRidge\Core\FreeBuildLicenseNotifier;
use BackupRidge\Core\RescueRecordStore;

defined( 'ABSPATH' ) || exit;

/**
 * Encodes webhook payloads for generic, Slack, and Discord endpoints.
 *
 * @since 1.22.0
 */
class WebhookPayloadBuilder {

	public const FORMAT_GENERIC = 'generic';
	public const FORMAT_SLACK   = 'slack';
	public const FORMAT_DISCORD = 'discord';

	/**
	 * Formats accepted by {@see self::normalize_format()}.
	 *
	 * @return array<int, string>
	 */
	public static function allowed_formats(): array {
		return [
			self::FORMAT_GENERIC,
			self::FORMAT_SLACK,
			self::FORMAT_DISCORD,
		];
	}

	/**
	 * Formats allowed for validation and UI (default: generic, Slack, Discord).
	 *
	 * The filter `backupridge_webhook_allowed_formats` receives this list by default so Pro can add
	 * future format keys without editing core (extend {@see self::allowed_formats()} when introducing new built-ins).
	 *
	 * @since 1.23.0
	 *
	 * @return array<int, string> Subset of known format keys; non-unknown keys are ignored.
	 */
	public static function get_effective_allowed_formats(): array {
		$master = self::allowed_formats();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Filter API.
		$passed = \apply_filters( 'backupridge_webhook_allowed_formats', $master );
		if ( ! \is_array( $passed ) ) {
			return $master;
		}
		$out = [];
		foreach ( $passed as $fmt ) {
			$k = \sanitize_key( (string) $fmt );
			if ( \in_array( $k, $master, true ) ) {
				$out[] = $k;
			}
		}
		$out = \array_values( \array_unique( $out ) );
		return ! empty( $out ) ? $out : $master;
	}

	/**
	 * Normalize a stored or posted format string.
	 *
	 * @since 1.22.0
	 *
	 * @param string $format Raw format.
	 * @return string One of {@see self::get_effective_allowed_formats()}.
	 */
	public static function normalize_format( string $format ): string {
		$f       = \sanitize_key( $format );
		$allowed = self::get_effective_allowed_formats();
		if ( \in_array( $f, $allowed, true ) ) {
			return $f;
		}
		return self::FORMAT_GENERIC;
	}

	/**
	 * JSON body for the "test webhook" action (matches backup completion shape per format).
	 *
	 * @since 1.22.0
	 *
	 * @param string               $format One of {@see self::allowed_formats()}.
	 * @param array<string, mixed> $base   Generic payload (event, timestamp, site_url).
	 * @return string JSON string for {@see wp_remote_post()} body.
	 */
	public static function encode_test( string $format, array $base ): string {
		$format = self::normalize_format( $format );
		if ( self::FORMAT_SLACK === $format ) {
			$site = isset( $base['site_url'] ) ? (string) $base['site_url'] : '';
			$ts   = isset( $base['timestamp'] ) ? (int) $base['timestamp'] : \time();
			$text = \sprintf(
				"*%s*\n%s: %s\n%s: %s UTC",
				\__( 'BackupRidge webhook test', 'backupridge' ),
				\__( 'Site', 'backupridge' ),
				$site,
				\__( 'Time', 'backupridge' ),
				\gmdate( 'Y-m-d H:i:s', $ts )
			);
			return (string) \wp_json_encode( [ 'text' => $text ] );
		}
		if ( self::FORMAT_DISCORD === $format ) {
			$site    = isset( $base['site_url'] ) ? (string) $base['site_url'] : '';
			$ts      = isset( $base['timestamp'] ) ? (int) $base['timestamp'] : \time();
			$content = \sprintf(
				"**%s**\n%s: %s\n%s: %s UTC",
				\__( 'BackupRidge webhook test', 'backupridge' ),
				\__( 'Site', 'backupridge' ),
				$site,
				\__( 'Time', 'backupridge' ),
				\gmdate( 'Y-m-d H:i:s', $ts )
			);
			$content = self::truncate_discord_content( $content );
			return (string) \wp_json_encode( [ 'content' => $content ] );
		}
		return (string) \wp_json_encode( $base );
	}

	/**
	 * JSON body after a backup job completes (or fails).
	 *
	 * @since 1.22.0
	 *
	 * @param string               $format One of {@see self::allowed_formats()}.
	 * @param array<string, mixed> $job    Job array from the backup engine.
	 * @return string JSON string for {@see wp_remote_post()} body.
	 */
	public static function encode_job( string $format, array $job ): string {
		$format = self::normalize_format( $format );
		if ( 'site_rescued' === ( $job['status'] ?? '' ) ) {
			return self::encode_site_rescued( $format, $job );
		}
		if ( 'free_build_license_orphaned' === ( $job['status'] ?? '' ) ) {
			return self::encode_free_build_license_orphaned( $format, $job );
		}
		$duration = self::job_duration_seconds( $job );
		$size     = self::job_total_size_bytes( $job );
		$payload  = [
			'job_id'    => $job['id'] ?? '',
			'status'    => $job['status'] ?? 'complete',
			'size'      => $size,
			'duration'  => $duration,
			'timestamp' => \time(),
		];
		if ( self::FORMAT_GENERIC === $format ) {
			return (string) \wp_json_encode( $payload );
		}
		$job_id = (string) $payload['job_id'];
		$status = (string) $payload['status'];
		$site   = \home_url( '/' );

		if ( self::FORMAT_SLACK === $format ) {
			$text = \sprintf(
				"*%s*\n%s: `%s`\n%s: %s\n%s: %s\n%s: %s\n%s: %s",
				\__( 'BackupRidge backup notification', 'backupridge' ),
				\__( 'Job ID', 'backupridge' ),
				$job_id,
				\__( 'Status', 'backupridge' ),
				$status,
				\__( 'Size (bytes)', 'backupridge' ),
				\number_format_i18n( $size ),
				\__( 'Duration (seconds)', 'backupridge' ),
				\number_format_i18n( $duration ),
				\__( 'Site', 'backupridge' ),
				$site
			);
			return (string) \wp_json_encode( [ 'text' => $text ] );
		}
		$content = \sprintf(
			"**%s**\n%s: %s\n%s: %s\n%s: %s\n%s: %s\n%s: %s",
			\__( 'BackupRidge backup notification', 'backupridge' ),
			\__( 'Job ID', 'backupridge' ),
			$job_id,
			\__( 'Status', 'backupridge' ),
			$status,
			\__( 'Size (bytes)', 'backupridge' ),
			\number_format_i18n( $size ),
			\__( 'Duration (seconds)', 'backupridge' ),
			\number_format_i18n( $duration ),
			\__( 'Site', 'backupridge' ),
			$site
		);
		$content = self::truncate_discord_content( $content );
		return (string) \wp_json_encode( [ 'content' => $content ] );
	}

	/**
	 * JSON body for a `site_rescued` event (#1013, part of epic #1009): an automatic
	 * loopback rollback (#1010) or crash-sentinel plugin deactivation (#1011). Kept
	 * separate from {@see encode_job()}'s normal branch since size/duration are
	 * meaningless here and the message should name what broke and what was done about it.
	 *
	 * @since 1.41.0
	 *
	 * @param string               $format Already-normalized format.
	 * @param array<string, mixed> $job    Job array merged with mechanism/action_taken/target.
	 * @return string JSON string for {@see wp_remote_post()} body.
	 */
	private static function encode_site_rescued( string $format, array $job ): string {
		$job_id       = (string) ( $job['id'] ?? '' );
		$mechanism    = (string) ( $job['mechanism'] ?? '' );
		$action_taken = (string) ( $job['action_taken'] ?? '' );
		$target       = is_array( $job['target'] ?? null ) ? $job['target'] : [];
		$description  = RescueRecordStore::describe( $job );
		$what_broke   = $description['what_broke'];
		$action_label = $description['action_label'];

		if ( self::FORMAT_GENERIC === $format ) {
			return (string) \wp_json_encode(
				[
					'job_id'       => $job_id,
					'status'       => 'site_rescued',
					'mechanism'    => $mechanism,
					'action_taken' => $action_taken,
					'target'       => $target,
					'timestamp'    => \time(),
				]
			);
		}

		$site = \home_url( '/' );
		$body = \sprintf(
			"%s: %s\n%s: %s\n%s: %s",
			\__( 'What broke', 'backupridge' ),
			$what_broke,
			\__( 'Action taken', 'backupridge' ),
			$action_label,
			\__( 'Site', 'backupridge' ),
			$site
		);

		if ( self::FORMAT_SLACK === $format ) {
			$text = \sprintf( "*%s*\n%s", \__( 'BackupRidge rescued your site', 'backupridge' ), $body );
			return (string) \wp_json_encode( [ 'text' => $text ] );
		}

		$content = \sprintf( "**%s**\n%s", \__( 'BackupRidge rescued your site', 'backupridge' ), $body );
		$content = self::truncate_discord_content( $content );
		return (string) \wp_json_encode( [ 'content' => $content ] );
	}

	/**
	 * downgrade it cannot self-heal from (#995). Kept separate from {@see encode_job()}'s
	 * normal branch for the same reason as {@see encode_site_rescued()}: size/duration
	 * are meaningless here.
	 *
	 * @since 1.45.3
	 *
	 * @param string               $format Already-normalized format.
	 * @return string JSON string for {@see wp_remote_post()} body.
	 */
	private static function encode_free_build_license_orphaned( string $format, array $job ): string {
		$message = FreeBuildLicenseNotifier::message();
		$site    = \home_url( '/' );

		if ( self::FORMAT_GENERIC === $format ) {
			return (string) \wp_json_encode(
				[
					'job_id'    => (string) ( $job['id'] ?? '' ),
					'status'    => 'free_build_license_orphaned',
					'message'   => $message,
					'timestamp' => \time(),
				]
			);
		}

		$body = \sprintf( "%s\n%s: %s", $message, \__( 'Site', 'backupridge' ), $site );

		if ( self::FORMAT_SLACK === $format ) {
			$text = \sprintf( "*%s*\n%s", \__( 'BackupRidge Pro license detected on a Free build', 'backupridge' ), $body );
			return (string) \wp_json_encode( [ 'text' => $text ] );
		}

		$content = \sprintf( "**%s**\n%s", \__( 'BackupRidge Pro license detected on a Free build', 'backupridge' ), $body );
		$content = self::truncate_discord_content( $content );
		return (string) \wp_json_encode( [ 'content' => $content ] );
	}

	/**
	 * Seconds between job created_at and updated_at.
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return int
	 */
	private static function job_duration_seconds( array $job ): int {
		$updated = isset( $job['updated_at'] ) ? (int) $job['updated_at'] : \time();
		$created = isset( $job['created_at'] ) ? (int) $job['created_at'] : $updated;
		return $updated - $created;
	}

	/**
	 * Sum of archive file sizes when paths exist.
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return int
	 */
	private static function job_total_size_bytes( array $job ): int {
		$size = 0;
		foreach ( (array) ( $job['archives'] ?? [] ) as $path ) {
			if ( \is_string( $path ) && '' !== $path && \file_exists( $path ) ) {
				$size += (int) \filesize( $path );
			}
		}
		return $size;
	}

	/**
	 * Discord content field must be at most 2000 characters.
	 *
	 * @param string $content Message body.
	 * @return string
	 */
	private static function truncate_discord_content( string $content ): string {
		$len = \function_exists( 'mb_strlen' ) ? \mb_strlen( $content, 'UTF-8' ) : \strlen( $content );
		if ( $len <= 2000 ) {
			return $content;
		}
		if ( \function_exists( 'mb_substr' ) ) {
			return \mb_substr( $content, 0, 1997, 'UTF-8' ) . '...';
		}
		return \substr( $content, 0, 1997 ) . '...';
	}
}
