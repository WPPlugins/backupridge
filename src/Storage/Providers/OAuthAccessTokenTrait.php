<?php
/**
 * Shared OAuth access-token handling for the refresh-token providers.
 *
 * @package BackupRidge
 * @since   1.49.1
 */

namespace BackupRidge\Storage\Providers;

use BackupRidge\Contracts\OAuthTokenStoreInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Trait OAuthAccessTokenTrait
 *
 * Google Drive, Dropbox and OneDrive each had the same get_access_token(): redeem the stored
 * refresh token on every call, ignore a rotated refresh token in the reply, and return '' on
 * any failure without saying why (#1524). This trait replaces all three:
 *
 * - The access token is reused, in memory and through the destination's token store, until
 *   five minutes before it expires: one token call per pass instead of one per archive part.
 * - A refresh token the endpoint rotates is saved back to the destination through the store,
 *   which only writes it over the token it was redeemed from, so a slower concurrent refresh
 *   can never put an older token back.
 * - A failed refresh records the endpoint's `error` and `error_description` (secrets removed)
 *   for the log and for the exception messages callers raise. A permanent auth error
 *   (invalid_grant and the like) marks the destination as needing to be reconnected, and the
 *   provider stops calling the endpoint for the rest of its life.
 *
 * Using classes implement {@see \BackupRidge\Contracts\OAuthTokenRefreshingInterface} and
 * define oauth_token_endpoint() and oauth_service_name().
 *
 * @since 1.49.1
 */
trait OAuthAccessTokenTrait {

	/**
	 * Access token held for this instance.
	 *
	 * @var string
	 */
	private string $oauth_access_token = '';

	/**
	 * Unix time {@see self::$oauth_access_token} expires.
	 *
	 * @var int
	 */
	private int $oauth_access_token_expires_at = 0;

	/**
	 * The destination's token store; null for credentials that are not saved (connection
	 * tests before save, unit tests).
	 *
	 * @var OAuthTokenStoreInterface|null
	 */
	private ?OAuthTokenStoreInterface $oauth_token_store = null;

	/**
	 * Last token-endpoint failure, or null after a successful refresh.
	 *
	 * @var array{error: string, description: string, http: int, permanent: bool}|null
	 */
	private ?array $oauth_token_error = null;

	/**
	 * Token endpoint URL.
	 *
	 * @since 1.49.1
	 *
	 * @return string
	 */
	abstract protected function oauth_token_endpoint(): string;

	/**
	 * Service name for messages ("OneDrive").
	 *
	 * @since 1.49.1
	 *
	 * @return string
	 */
	abstract protected function oauth_service_name(): string;

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.49.1
	 *
	 * @param OAuthTokenStoreInterface $store Token store for this destination.
	 * @return void
	 */
	public function set_token_store( OAuthTokenStoreInterface $store ): void {
		$this->oauth_token_store = $store;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.49.1
	 *
	 * @return bool
	 */
	public function needs_reconnect(): bool {
		return null !== $this->oauth_token_error && $this->oauth_token_error['permanent'];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.49.1
	 *
	 * @return string
	 */
	public function get_reconnect_message(): string {
		if ( ! $this->needs_reconnect() ) {
			return '';
		}
		return \sprintf(
			/* translators: 1: storage service name (e.g. OneDrive), 2: OAuth error detail (e.g. "invalid_grant: AADSTS70008 ...") */
			\__( '%1$s needs to be reconnected: the saved sign-in was refused (%2$s). Open Remote Storage and connect this destination again.', 'backupridge' ),
			$this->oauth_service_name(),
			$this->oauth_token_error_detail()
		);
	}

	/**
	 * Seconds before expiry at which a held access token is refreshed instead of reused.
	 *
	 * @since 1.49.1
	 *
	 * @return int
	 */
	private function oauth_refresh_margin(): int {
		return 5 * MINUTE_IN_SECONDS;
	}

	/**
	 * OAuth error codes that no retry can fix: the grant is expired or revoked, the client is
	 * no longer accepted, or the user has to sign in again.
	 *
	 * @since 1.49.1
	 *
	 * @return array<int, string>
	 */
	private function oauth_permanent_error_codes(): array {
		return [ 'invalid_grant', 'invalid_client', 'unauthorized_client', 'interaction_required', 'consent_required' ];
	}

	/**
	 * Get a valid access token, refreshing only when the held or cached one is about to expire.
	 *
	 * @since 1.0.0
	 * @since 1.49.1 Caches the token, saves a rotated refresh token, records the endpoint's
	 *               error, and stops after a permanent auth error (#1524).
	 *
	 * @return string Access token, or '' on failure (see {@see oauth_token_error_detail()}).
	 */
	private function get_access_token(): string {
		if ( $this->needs_reconnect() ) {
			return '';
		}
		$margin = $this->oauth_refresh_margin();
		if ( '' !== $this->oauth_access_token && $this->oauth_access_token_expires_at - $margin > \time() ) {
			return $this->oauth_access_token;
		}

		$refresh = '';
		if ( null !== $this->oauth_token_store ) {
			$stored = $this->oauth_token_store->get_current_refresh_token();
			if ( '' !== $stored ) {
				$refresh = $stored;
				$cached  = $this->oauth_token_store->get_cached_access_token( $stored, $margin );
				if ( null !== $cached ) {
					$this->oauth_access_token            = $cached['token'];
					$this->oauth_access_token_expires_at = $cached['expires_at'];
					return $this->oauth_access_token;
				}
			}
		}
		if ( '' === $refresh ) {
			$refresh = (string) $this->get_config( 'refresh_token', '' );
		}
		$client_id     = (string) $this->get_config( 'client_id', '' );
		$client_secret = (string) $this->get_config( 'client_secret', '' );
		if ( '' === $refresh || '' === $client_id || '' === $client_secret ) {
			return '';
		}
		$this->config['refresh_token'] = $refresh;

		$response = \wp_remote_post(
			$this->oauth_token_endpoint(),
			[
				'body'    => [
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
					'refresh_token' => $refresh,
					'grant_type'    => 'refresh_token',
				],
				'timeout' => 15,
			]
		);
		if ( \is_wp_error( $response ) ) {
			$this->record_oauth_token_error( 0, [ 'error' => 'request_failed', 'error_description' => $response->get_error_message() ], $refresh, $client_secret );
			return '';
		}
		$code = (int) \wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) \wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! \is_array( $data ) || empty( $data['access_token'] ) || ! \is_string( $data['access_token'] ) ) {
			$this->record_oauth_token_error( $code, \is_array( $data ) ? $data : [], $refresh, $client_secret );
			return '';
		}

		$this->oauth_token_error = null;
		$access_token            = $data['access_token'];
		$expires_in              = isset( $data['expires_in'] ) && \is_numeric( $data['expires_in'] ) ? (int) $data['expires_in'] : 0;
		$expires_at              = \time() + ( $expires_in > 0 ? $expires_in : HOUR_IN_SECONDS );

		// Microsoft rotates the refresh token on every redemption and does not extend the old
		// one; a destination that keeps redeeming its first token stops working when that
		// token's lifetime ends (#1524). Google and Dropbox normally send none back.
		$rotated     = isset( $data['refresh_token'] ) && \is_string( $data['refresh_token'] ) ? $data['refresh_token'] : '';
		$cache_under = $refresh;
		if ( '' !== $rotated && $rotated !== $refresh ) {
			$this->config['refresh_token'] = $rotated;
			if ( null !== $this->oauth_token_store ) {
				$saved = $this->oauth_token_store->save_rotated_refresh_token( $refresh, $rotated );
				// Not saved: another process rotated first and its token stays. That process
				// caches its own access token; this one keeps its token in memory only.
				$cache_under = $saved ? $rotated : '';
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'%s: refresh token rotated by the token endpoint; %s',
							$this->oauth_service_name(),
							$saved ? 'saved to the destination' : 'not saved, the destination already holds a newer one'
						)
					);
				}
			}
		}
		if ( null !== $this->oauth_token_store && '' !== $cache_under ) {
			$this->oauth_token_store->cache_access_token( $access_token, $expires_at, $cache_under );
		}

		$this->oauth_access_token            = $access_token;
		$this->oauth_access_token_expires_at = $expires_at;
		return $access_token;
	}

	/**
	 * Record a failed token refresh: the endpoint's error code and description, secrets removed.
	 *
	 * @since 1.49.1
	 *
	 * @param int                  $http          HTTP status, 0 when the request itself failed.
	 * @param array<string, mixed> $data          Decoded response body.
	 * @param string               $refresh       The refresh token that was redeemed (never logged).
	 * @param string               $client_secret The client secret (never logged).
	 * @return void
	 */
	private function record_oauth_token_error( int $http, array $data, string $refresh, string $client_secret ): void {
		$secrets = [ $refresh, $client_secret ];
		$error = isset( $data['error'] ) && \is_string( $data['error'] ) && '' !== $data['error']
			? \substr( (string) \preg_replace( '/[^a-z0-9_.\-]/i', '', $data['error'] ), 0, 64 )
			: ( $http > 0 ? 'http_' . $http : 'unknown_error' );

		$description = isset( $data['error_description'] ) && \is_string( $data['error_description'] ) ? $data['error_description'] : '';
		foreach ( $secrets as $secret ) {
			if ( '' !== $secret ) {
				$description = \str_replace( $secret, '[redacted]', $description );
			}
		}
		$description = \trim( (string) \preg_replace( '/\s+/', ' ', \wp_strip_all_tags( $description ) ) );
		if ( \strlen( $description ) > 300 ) {
			$description = \substr( $description, 0, 300 ) . '...';
		}

		$permanent = $http >= 400 && $http < 500 && \in_array( $error, $this->oauth_permanent_error_codes(), true );

		$this->oauth_token_error             = [
			'error'       => $error,
			'description' => $description,
			'http'        => $http,
			'permanent'   => $permanent,
		];
		$this->oauth_access_token            = '';
		$this->oauth_access_token_expires_at = 0;

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'%s: token refresh failed (HTTP %d): %s%s',
					$this->oauth_service_name(),
					$http,
					$this->oauth_token_error_detail(),
					$permanent ? ' -- destination needs to be reconnected' : ''
				)
			);
		}

		if ( $permanent && null !== $this->oauth_token_store ) {
			$this->oauth_token_store->mark_needs_reconnect( $error, $refresh );
		}
	}

	/**
	 * The last token failure as "error: description", or '' when there was none.
	 *
	 * @since 1.49.1
	 *
	 * @return string
	 */
	private function oauth_token_error_detail(): string {
		if ( null === $this->oauth_token_error ) {
			return '';
		}
		return '' !== $this->oauth_token_error['description']
			? $this->oauth_token_error['error'] . ': ' . $this->oauth_token_error['description']
			: $this->oauth_token_error['error'];
	}

	/**
	 * Message for a caller that could not get an access token, with the endpoint's reason.
	 *
	 * @since 1.49.1
	 *
	 * @param string $context Message prefix, e.g. "OneDriveProvider list_files".
	 * @return string
	 */
	private function access_token_failure_message( string $context ): string {
		if ( $this->needs_reconnect() ) {
			return $context . ': failed to obtain access token. ' . $this->get_reconnect_message();
		}
		$detail = $this->oauth_token_error_detail();
		return '' !== $detail
			? $context . ': failed to obtain access token (' . $detail . ').'
			: $context . ': failed to obtain access token.';
	}
}
