<?php
/**
 * Founding-offer flag checker: caches a remote "is the founding-member offer still active" flag.
 *
 * Polls the public GET /v1/plugin/latest endpoint on a recurring cron and caches the boolean
 * result in a transient, so backupridge_founding_offer_active() (src/functions.php) can flip
 * licensed or not — via a single server-side change instead of a plugin release (#364).
 *
 * ZIP) rather than depending on it.
 *
 * @package BackupRidge
 * @since 1.35.1
 */

namespace BackupRidge\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class FoundingOfferFlagChecker
 *
 * @since 1.35.1
 */
class FoundingOfferFlagChecker {

	/**
	 * WP-Cron hook that refreshes the cached flag.
	 *
	 * @since 1.35.1
	 */
	const CRON_HOOK = 'backupridge_refresh_founding_offer_flag';

	/**
	 * Transient key the cached flag is stored under.
	 *
	 * @since 1.35.1
	 */
	const TRANSIENT_KEY = 'backupridge_founding_offer_active_remote';

	/**
	 * Production server base URL, used when no constant/env/filter overrides it. Same physical
	 *
	 * @since 1.35.1
	 */
	const DEFAULT_SERVER_URL = 'https://backupridge.com';

	/**
	 * How long a successfully-fetched value is cached for. Deliberately longer than the cron
	 * recurrence (twicedaily, ~12h) so a site whose cron is delayed or skips a tick keeps serving
	 * the last known-good value instead of the transient expiring and the caller falling back to
	 * the hardcoded default.
	 *
	 * @since 1.35.1
	 */
	const TRANSIENT_TTL = 3 * \DAY_IN_SECONDS;

	/**
	 * When the founding-member offer closes: 2 Nov 2026 09:00 CET. Compared locally so a stale
	 * cached `true`, a delayed cron, or a site that can't reach the server can't keep CTAs on
	 * /get-pro after the close (#1465). The server can still close the offer earlier.
	 *
	 * @since 1.47.1
	 */
	const DEADLINE_UTC = '2026-11-02T08:00:00Z';

	/**
	 * Unix timestamp of the founder deadline, filterable via backupridge_founding_offer_deadline.
	 *
	 * @since 1.47.1
	 *
	 * @return int
	 */
	public static function get_deadline_timestamp(): int {
		$deadline = (int) strtotime( self::DEADLINE_UTC );
		return (int) apply_filters( 'backupridge_founding_offer_deadline', $deadline );
	}

	/**
	 * Whether the founder deadline has passed.
	 *
	 * @since 1.47.1
	 *
	 * @return bool
	 */
	public static function is_past_deadline(): bool {
		return time() >= self::get_deadline_timestamp();
	}

	/**
	 * Register the recurring cron hook and its callback.
	 *
	 * After the deadline there is nothing left to poll for: unschedule the refresh (and drop the
	 * cached flag with it) once, instead of making a pointless twice-daily HTTP call (#1465). The
	 * cleanup is keyed on the scheduled event so it costs no extra query on later requests.
	 *
	 * @since 1.35.1
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::is_past_deadline() ) {
			if ( wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
				delete_transient( self::TRANSIENT_KEY );
			}
			return;
		}

		add_action( self::CRON_HOOK, [ __CLASS__, 'refresh' ] );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'twicedaily', self::CRON_HOOK );
		}
	}

	/**
	 * Get the BackupRidge server base URL (no trailing slash).
	 *
	 * Reads BACKUPRIDGE_LICENSE_SERVER_URL (e.g. from Docker wp-config) or getenv(), falling back
	 * to DEFAULT_SERVER_URL, then applies the backupridge_license_server_url filter — the same
	 * the same server, so a docker-dev/E2E override applies to both.
	 *
	 * @since 1.35.1
	 *
	 * @return string
	 */
	public static function get_server_url(): string {
		$url = '';
		if ( defined( 'BACKUPRIDGE_LICENSE_SERVER_URL' ) && is_string( constant( 'BACKUPRIDGE_LICENSE_SERVER_URL' ) ) ) {
			$url = trim( (string) constant( 'BACKUPRIDGE_LICENSE_SERVER_URL' ) );
		}
		// Reject unexpanded placeholders (e.g. ${BACKUPRIDGE_LICENSE_SERVER_URL:-...} in wp-config).
		if ( '' !== $url && str_contains( $url, '${' ) ) {
			$url = '';
		}
		if ( '' === $url && function_exists( 'getenv' ) ) {
			$env = getenv( 'BACKUPRIDGE_LICENSE_SERVER_URL' );
			if ( false !== $env && is_string( $env ) && '' !== trim( $env ) ) {
				$url = trim( $env );
			}
		}
		if ( '' === $url ) {
			$url = self::DEFAULT_SERVER_URL;
		}
		$url = apply_filters( 'backupridge_license_server_url', $url );
		return is_string( $url ) ? rtrim( trim( $url ), '/' ) : '';
	}

	/**
	 * Cron callback: fetch the remote flag and cache it. Any failure (transport error, non-200,
	 * unparseable body, missing key) leaves the existing cached value untouched.
	 *
	 * @since 1.35.1
	 *
	 * @return void
	 */
	public static function refresh(): void {
		$base = self::get_server_url();
		if ( '' === $base ) {
			return;
		}

		$response = wp_remote_get( $base . '/v1/plugin/latest', [ 'timeout' => 8 ] );
		if ( is_wp_error( $response ) ) {
			return;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! array_key_exists( 'foundingOfferActive', $data ) ) {
			return;
		}

		// get_transient() returns false both when a transient is unset and when its cached value
		// is the boolean false, so a plain bool can't round-trip through it. Store an explicit
		// 'true'/'false' string instead; get_cached_value() decodes it back to bool|null.
		set_transient( self::TRANSIENT_KEY, $data['foundingOfferActive'] ? 'true' : 'false', self::TRANSIENT_TTL );
	}

	/**
	 * Get the cached remote value.
	 *
	 * @since 1.35.1
	 *
	 * @return bool|null True/false if a value has been cached, null otherwise.
	 */
	public static function get_cached_value(): ?bool {
		$value = get_transient( self::TRANSIENT_KEY );
		if ( 'true' === $value ) {
			return true;
		}
		if ( 'false' === $value ) {
			return false;
		}
		return null;
	}
}
