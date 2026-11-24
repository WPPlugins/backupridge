<?php
/**
 * OAuth controller for storage providers (Google Drive, Dropbox, OneDrive).
 *
 * Builds authorize URLs, handles callback with code exchange, and stores
 * refresh_token in provider config. State is stored in transients (single-use).
 *
 * - Quick connect: filter backupridge_oauth_credentials_{type} (e.g. mu-plugin).
 * - Use your own app: UI form, or constants in wp-config.php so secrets are
 *   never typed or stored in DB. See docs/OAUTH_CREDENTIALS.md.
 * - Quick connect via remote server: redirects to the remote relay for OAuth; server
 *   returns tokens via one-time code. Base URL is BACKUPRIDGE_OAUTH_REMOTE_AUTH_URL if
 *   defined, else DEFAULT_REMOTE_AUTH_URL, and the backupridge_oauth_remote_auth_url
 *   filter (e.g. a test stub, or a filter returning '' to disable the remote path
 *   entirely) always has the final say. See docs/OAUTH_REMOTE_SERVER.md.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Progress\LogManager;
use BackupRidge\Progress\StatusManager;
use BackupRidge\Utils\LockManager;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Utils\Security;
use BackupRidge\Utils\SystemClock;
use BackupRidge\Utils\TimeoutManager;

defined( 'ABSPATH' ) || exit;

/**
 * Class OAuthController
 *
 * @since 1.0.0
 */
class OAuthController {

	/**
	 * Transient key prefix for OAuth state.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const STATE_TRANSIENT_PREFIX = 'backupridge_oauth_state_';

	/**
	 * State TTL in seconds (10 minutes).
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const STATE_TTL = 600;

	/**
	 * Production remote OAuth relay base URL, used when no constant/filter overrides it.
	 *
	 * Mirrors RemoteLicenseConnector::DEFAULT_SERVER_URL (issue #849); Quick Connect and
	 * license activation share the same production relay, reached via Vercel's rewrite of
	 * /oauth/:path* to the Fly API app.
	 *
	 * @since 1.36.1
	 */
	const DEFAULT_REMOTE_AUTH_URL = 'https://backupridge.com';

	/**
	 * Whether an OAuth state value is pending (valid transient exists).
	 *
	 * Used when Microsoft redirects to admin.php without page/action query args.
	 *
	 * @since 1.23.31
	 *
	 * @param string $state State from OAuth callback query.
	 * @return bool True when state transient exists.
	 */
	public static function has_valid_oauth_state( string $state ): bool {
		if ( '' === $state ) {
			return false;
		}

		return false !== \get_transient( self::STATE_TRANSIENT_PREFIX . $state );
	}

	/**
	 * Security utility.
	 *
	 * @since 1.0.0
	 * @var Security
	 */
	private Security $security;

	/**
	 * Settings manager.
	 *
	 * @since 1.0.0
	 * @var SettingsManager
	 */
	private SettingsManager $settings_manager;

	/**
	 * Storage manager used to test a connection before persisting it (#969). Lazily built via
	 * {@see get_storage_manager()} when not injected, so tests can supply a double instead of
	 * exercising a real network round trip to Google/Dropbox/Microsoft.
	 *
	 * @since 1.36.3
	 * @var StorageManager|null
	 */
	private ?StorageManager $storage_manager;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Security        $security         Security utility.
	 * @param SettingsManager $settings_manager Settings manager.
	 * @param StorageManager  $storage_manager  Optional storage manager (for testing); built lazily otherwise.
	 */
	public function __construct( Security $security, SettingsManager $settings_manager, ?StorageManager $storage_manager = null ) {
		$this->security         = $security;
		$this->settings_manager = $settings_manager;
		$this->storage_manager  = $storage_manager;
	}

	/**
	 * Get (building on first use, if not injected) the StorageManager used to test a connection
	 * before persisting it.
	 *
	 * @since 1.36.3
	 *
	 * @return StorageManager
	 */
	private function get_storage_manager(): StorageManager {
		if ( null !== $this->storage_manager ) {
			return $this->storage_manager;
		}

		$backupridge_dir = \function_exists( 'backupridge_get_default_local_backup_path' ) ? \backupridge_get_default_local_backup_path() : '';
		$clock           = new SystemClock();
		$timeout         = new TimeoutManager( $clock );
		$lock            = new LockManager( $backupridge_dir . '/locks' );
		$resumption      = new ResumptionManager( $clock, $timeout, $lock );
		$log_manager     = new LogManager( $backupridge_dir . '/logs' );
		$status_manager  = new StatusManager( $log_manager );
		$uploader        = new ChunkedUploader( $resumption, $status_manager );

		$this->storage_manager = new StorageManager( $uploader, $this->security );
		return $this->storage_manager;
	}

	/**
	 * Get built-in OAuth credentials for a provider (plugin-owned app), if configured.
	 *
	 * Filter: backupridge_oauth_credentials_{provider_type} (e.g. backupridge_oauth_credentials_gdrive).
	 * Return array with 'client_id' and 'client_secret' keys, or null to require user's own app.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type One of gdrive, dropbox, onedrive.
	 * @return array{client_id: string, client_secret: string}|null
	 */
	public function get_builtin_credentials( string $provider_type ): ?array {
		$allowed = [ 'gdrive', 'dropbox', 'onedrive' ];
		if ( ! in_array( $provider_type, $allowed, true ) ) {
			return null;
		}
		$creds = apply_filters( 'backupridge_oauth_credentials_' . $provider_type, null );
		if ( ! is_array( $creds ) ) {
			return null;
		}
		$id     = isset( $creds['client_id'] ) && is_string( $creds['client_id'] ) ? trim( $creds['client_id'] ) : '';
		$secret = isset( $creds['client_secret'] ) && is_string( $creds['client_secret'] ) ? trim( $creds['client_secret'] ) : '';
		if ( '' === $id || '' === $secret ) {
			return null;
		}
		return [ 'client_id' => $id, 'client_secret' => $secret ];
	}

	/**
	 * Get base URL of the remote OAuth server (same as license server).
	 *
	 * Falls back to DEFAULT_REMOTE_AUTH_URL when BACKUPRIDGE_OAUTH_REMOTE_AUTH_URL is not
	 * defined, so a shipped build with nothing configured still resolves to the production
	 * relay instead of leaving Quick Connect permanently disabled (issue #921, same bug class
	 * as #849's license server default). The default is applied before the filter runs, so a
	 * filter forcing an empty string (e.g. an E2E stub, or a white-label build that wants to
	 * disable the remote path entirely) still has the final say.
	 *
	 * @since 1.0.0
	 *
	 * @return string Empty only if explicitly disabled via filter.
	 */
	public function get_remote_auth_base_url(): string {
		$url = defined( 'BACKUPRIDGE_OAUTH_REMOTE_AUTH_URL' ) && is_string( constant( 'BACKUPRIDGE_OAUTH_REMOTE_AUTH_URL' ) )
			? trim( (string) constant( 'BACKUPRIDGE_OAUTH_REMOTE_AUTH_URL' ) )
			: '';
		if ( '' === $url ) {
			$url = self::DEFAULT_REMOTE_AUTH_URL;
		}
		$url = apply_filters( 'backupridge_oauth_remote_auth_url', $url );
		return is_string( $url ) ? trim( $url ) : '';
	}

	/**
	 * Build redirect URL to remote OAuth server for Quick connect (no local credentials).
	 *
	 * Stores state in transient; remote server will redirect back with state and one-time code.
	 * The remote server gates this relay behind a valid license (issue #27/#318), so the request
	 * is only built when a license key is stored locally; otherwise callers should show a
	 * client-side message via has_stored_license_key() rather than round-tripping to the server.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type One of gdrive, dropbox, onedrive.
	 * @param string $provider_id   Existing provider ID or empty for new.
	 * @return string Full URL to redirect the user to, or empty if remote or license not configured.
	 */
	public function get_remote_authorize_url( string $provider_type, string $provider_id ): string {
		$allowed = [ 'gdrive', 'dropbox', 'onedrive' ];
		if ( ! in_array( $provider_type, $allowed, true ) ) {
			return '';
		}
		$base = $this->get_remote_auth_base_url();
		if ( '' === $base ) {
			return '';
		}
		$license_key = $this->get_stored_license_key();
		if ( '' === $license_key ) {
			return '';
		}
		$base  = rtrim( $base, '/' );
		$state = bin2hex( random_bytes( 16 ) );
		$value = $provider_type . '|' . $provider_id . '|' . time();
		\set_transient( self::STATE_TRANSIENT_PREFIX . $state, $value, self::STATE_TTL );

		$return_url = \admin_url( 'admin.php?page=backupridge-storage&action=oauth-callback&source=remote' );
		return $base . '/oauth/authorize?' . \http_build_query(
			[
				'provider'   => $provider_type,
				'return_url' => $return_url,
				'state'      => $state,
				'key'        => $license_key,
				'site_url'   => \home_url(),
			]
		);
	}

	/**
	 * Whether a Pro license key is currently stored locally.
	 *
	 * Used by callers (e.g. the Quick Connect AJAX handler) to fail fast with a clear
	 * message instead of building a remote authorize URL that the server would reject.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if a non-empty license key is stored.
	 */
	public function has_stored_license_key(): bool {
		return '' !== $this->get_stored_license_key();
	}

	/**
	 * Read the stored Pro license key.
	 *
	 * src/Database/OptionsRowExclusion.php for the same pattern.
	 *
	 * @since 1.0.0
	 *
	 * @return string Trimmed license key, or empty if none stored.
	 */
	private function get_stored_license_key(): string {
		$key = \get_option( 'backupridge_license_key', '' );
		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * Get OAuth credentials from wp-config.php constants or environment (use-your-own-app).
	 *
	 * can define constants so credentials are never typed in the UI or stored in the database.
	 * Constant names: BACKUPRIDGE_OAUTH_{GDRIVE|DROPBOX|ONEDRIVE}_CLIENT_ID and _CLIENT_SECRET.
	 * Environment fallback: BACKUPRIDGE_OAUTH_GDRIVE_CLIENT_ID, etc.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type One of gdrive, dropbox, onedrive.
	 * @return array{client_id: string, client_secret: string}|null
	 */
	public function get_config_credentials( string $provider_type ): ?array {
		$allowed = [ 'gdrive', 'dropbox', 'onedrive' ];
		if ( ! in_array( $provider_type, $allowed, true ) ) {
			return null;
		}
		$upper        = strtoupper( $provider_type );
		$id_const     = 'BACKUPRIDGE_OAUTH_' . $upper . '_CLIENT_ID';
		$secret_const = 'BACKUPRIDGE_OAUTH_' . $upper . '_CLIENT_SECRET';
		$id           = defined( $id_const ) ? (string) constant( $id_const ) : (string) getenv( $id_const );
		$secret       = defined( $secret_const ) ? (string) constant( $secret_const ) : (string) getenv( $secret_const );
		$id           = trim( $id );
		$secret       = trim( $secret );
		if ( '' === $id || '' === $secret ) {
			return null;
		}
		return [ 'client_id' => $id, 'client_secret' => $secret ];
	}

	/**
	 * Build OAuth authorize URL and store state in transient.
	 *
	 * If client_id is non-empty, uses UI credentials. If empty: when is_quick_connect
	 * uses built-in (filter); otherwise uses config (constants/env) for use-your-own-app.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type     One of gdrive, dropbox, onedrive.
	 * @param string $provider_id       Existing provider ID or empty for new.
	 * @param string $client_id         OAuth client ID (empty to use built-in or config).
	 * @param string $client_secret     OAuth client secret (ignored when using built-in/config).
	 * @param bool   $is_quick_connect  True to use filter (Quick connect), false to use constants (own app).
	 * @return string Redirect URL or empty on failure.
	 */
	public function get_authorize_url( string $provider_type, string $provider_id, string $client_id, string $client_secret, bool $is_quick_connect = true ): string {
		$allowed = [ 'gdrive', 'dropbox', 'onedrive' ];
		if ( ! in_array( $provider_type, $allowed, true ) ) {
			return '';
		}
		if ( '' !== $client_id ) {
			$use_id     = $client_id;
			$use_secret = $client_secret;
		} elseif ( $is_quick_connect ) {
			$builtin = $this->get_builtin_credentials( $provider_type );
			if ( null === $builtin ) {
				return '';
			}
			$use_id     = $builtin['client_id'];
			$use_secret = $builtin['client_secret'];
		} else {
			$config = $this->get_config_credentials( $provider_type );
			if ( null === $config ) {
				return '';
			}
			$use_id     = $config['client_id'];
			$use_secret = $config['client_secret'];
		}

		$state = bin2hex( random_bytes( 16 ) );
		$value = $provider_type . '|' . $provider_id . '|' . time();
		\set_transient( self::STATE_TRANSIENT_PREFIX . $state, $value, self::STATE_TTL );

		$redirect_uri = \backupridge_get_storage_oauth_redirect_uri( $provider_type );

		// Store client_secret in transient for callback (keyed by state); callback will consume and delete.
		// is_quick_connect is carried through so the callback can record how these credentials
		// were sourced (#971) -- the storage editor needs this to pick the right edit-modal
		// default instead of always assuming Quick Connect.
		$pending = [
			'client_id'        => $use_id,
			'client_secret'    => $use_secret,
			'provider_id'      => $provider_id,
			'provider_type'    => $provider_type,
			'is_quick_connect' => '' === $client_id && $is_quick_connect,
		];
		\set_transient( 'backupridge_oauth_pending_' . $state, $pending, self::STATE_TTL );

		switch ( $provider_type ) {
			case 'gdrive':
				$scope = 'https://www.googleapis.com/auth/drive.file';
				return 'https://accounts.google.com/o/oauth2/v2/auth?' . \http_build_query(
					[
						'client_id'     => $use_id,
						'redirect_uri'  => $redirect_uri,
						'response_type' => 'code',
						'scope'         => $scope,
						'state'         => $state,
						'access_type'   => 'offline',
						'prompt'        => 'consent',
					]
				);
			case 'dropbox':
				// Omit scope by default: Dropbox requests all permissions enabled on the app
				// (Permissions tab + Submit). Passing scopes not enabled yields
				// "No scope requested can be granted". Filter to request an explicit subset.
				$params = [
					'client_id'         => $use_id,
					'redirect_uri'      => $redirect_uri,
					'response_type'     => 'code',
					'token_access_type' => 'offline',
					'state'             => $state,
				];
				$scope  = (string) \apply_filters(
					'backupridge_dropbox_oauth_scopes',
					''
				);
				if ( '' !== \trim( $scope ) ) {
					$params['scope'] = $scope;
				}
				return 'https://www.dropbox.com/oauth2/authorize?' . \http_build_query( $params );
			case 'onedrive':
				$scope = 'https://graph.microsoft.com/Files.ReadWrite.AppFolder offline_access';
				return \backupridge_get_onedrive_oauth_authorize_url() . '?' . \http_build_query(
					[
						'client_id'     => $use_id,
						'redirect_uri'  => $redirect_uri,
						'response_type' => 'code',
						'scope'         => $scope,
						'state'         => $state,
					]
				);
			default:
				return '';
		}
	}

	/**
	 * Handle OAuth callback: validate state, exchange code for tokens, save provider config.
	 *
	 * @since 1.0.0
	 *
	 * @param string $state State from query.
	 * @param string $code  Authorization code from query.
	 * @return array{success: bool, message: string, provider_id?: string}
	 */
	public function handle_callback( string $state, string $code ): array {
		if ( '' === $state || '' === $code ) {
			return [ 'success' => false, 'message' => \__( 'Missing state or code.', 'backupridge' ) ];
		}

		$transient_key = self::STATE_TRANSIENT_PREFIX . $state;
		$stored        = \get_transient( $transient_key );
		if ( false === $stored || ! is_string( $stored ) ) {
			return [ 'success' => false, 'message' => \__( 'Invalid or expired state.', 'backupridge' ) ];
		}

		\delete_transient( $transient_key );

		$parts         = explode( '|', $stored, 3 );
		$provider_type = $parts[0] ?? '';
		$provider_id   = $parts[1] ?? '';
		$allowed       = [ 'gdrive', 'dropbox', 'onedrive' ];
		if ( ! in_array( $provider_type, $allowed, true ) ) {
			return [ 'success' => false, 'message' => \__( 'Invalid provider type.', 'backupridge' ) ];
		}

		$pending_key = 'backupridge_oauth_pending_' . $state;
		$pending     = \get_transient( $pending_key );
		if ( false === $pending || ! is_array( $pending ) ) {
			return [ 'success' => false, 'message' => \__( 'Missing pending OAuth data.', 'backupridge' ) ];
		}

		\delete_transient( $pending_key );

		$client_id        = $pending['client_id'] ?? '';
		$client_secret    = $pending['client_secret'] ?? '';
		$is_quick_connect = $pending['is_quick_connect'] ?? true;
		$redirect_uri     = \backupridge_get_storage_oauth_redirect_uri( $provider_type );

		$tokens = $this->exchange_code_for_tokens( $provider_type, $code, $client_id, $client_secret, $redirect_uri );
		if ( ! is_array( $tokens ) || empty( $tokens['refresh_token'] ) ) {
			return [ 'success' => false, 'message' => \__( 'Failed to obtain tokens.', 'backupridge' ) ];
		}

		$base_config = [
			'client_id'        => $client_id,
			'client_secret'    => $client_secret,
			'refresh_token'    => $tokens['refresh_token'],
			'remote_path'      => '/backups',
			'is_quick_connect' => (bool) $is_quick_connect,
		];
		if ( 'gdrive' === $provider_type || 'onedrive' === $provider_type ) {
			$base_config['folder_id'] = 'root';
		}

		return $this->test_and_persist_provider( $provider_type, $provider_id, $base_config );
	}

	/**
	 * Handle callback after remote OAuth: exchange one-time code for tokens and save provider.
	 *
	 * @since 1.0.0
	 *
	 * @param string $state State from redirect (same as stored when building remote authorize URL).
	 * @param string $code  One-time code from remote server redirect.
	 * @return array{success: bool, message: string, provider_id?: string}
	 */
	public function handle_remote_callback( string $state, string $code ): array {
		if ( '' === $state || '' === $code ) {
			return [ 'success' => false, 'message' => \__( 'Missing state or code.', 'backupridge' ) ];
		}

		$transient_key = self::STATE_TRANSIENT_PREFIX . $state;
		$stored        = \get_transient( $transient_key );
		if ( false === $stored || ! is_string( $stored ) ) {
			return [ 'success' => false, 'message' => \__( 'Invalid or expired state.', 'backupridge' ) ];
		}

		\delete_transient( $transient_key );

		$parts         = explode( '|', $stored, 3 );
		$provider_type = $parts[0] ?? '';
		$provider_id   = $parts[1] ?? '';
		$allowed       = [ 'gdrive', 'dropbox', 'onedrive' ];
		if ( ! in_array( $provider_type, $allowed, true ) ) {
			return [ 'success' => false, 'message' => \__( 'Invalid provider type.', 'backupridge' ) ];
		}

		$base_url = $this->get_remote_auth_base_url();
		if ( '' === $base_url ) {
			return [ 'success' => false, 'message' => \__( 'Remote auth not configured.', 'backupridge' ) ];
		}
		$base_url = rtrim( $base_url, '/' );
		$exchange = $base_url . '/oauth/exchange';
		$body     = [
			'state'    => $state,
			'code'     => $code,
			'site_url' => \home_url(),
		];
		$response = \wp_remote_post(
			$exchange,
			[
				'body'    => \wp_json_encode( $body ),
				'timeout' => 15,
				'headers' => [
					'Content-Type' => 'application/json',
					'Accept'        => 'application/json',
				],
			]
		);

		if ( \is_wp_error( $response ) ) {
			return [ 'success' => false, 'message' => \__( 'Could not reach auth server.', 'backupridge' ) ];
		}
		$code_http = \wp_remote_retrieve_response_code( $response );
		$body_raw  = \wp_remote_retrieve_body( $response );
		$data      = '' !== $body_raw ? json_decode( $body_raw, true ) : null;
		if ( 200 !== $code_http ) {
			// Surface the server's own message (e.g. license revoked/expired between authorize and
			// exchange, issue #27/#318) rather than a generic failure.
			$message = is_array( $data ) && ! empty( $data['message'] ) && is_string( $data['message'] )
				? $data['message']
				: \__( 'Auth server returned an error.', 'backupridge' );
			return [ 'success' => false, 'message' => $message ];
		}
		if ( ! is_array( $data ) || empty( $data['refresh_token'] ) || empty( $data['client_id'] ) || empty( $data['client_secret'] ) ) {
			return [ 'success' => false, 'message' => \__( 'Invalid response from auth server.', 'backupridge' ) ];
		}

		// The remote relay exchange is Quick Connect by definition -- there is no local
		// pending client secret and no "own app" path through this method (#971).
		$base_config = [
			'client_id'        => $data['client_id'],
			'client_secret'    => $data['client_secret'],
			'refresh_token'    => $data['refresh_token'],
			'remote_path'      => '/backups',
			'is_quick_connect' => true,
		];
		if ( 'gdrive' === $provider_type || 'onedrive' === $provider_type ) {
			$base_config['folder_id'] = 'root';
		}

		return $this->test_and_persist_provider( $provider_type, $provider_id, $base_config );
	}

	/**
	 * Test the freshly obtained OAuth credentials and persist the provider only if the test
	 * passes (#969) -- mirrors StorageAjaxHandler::handle_save_storage()'s existing test-before-save
	 * pattern instead of saving sight-unseen with status 'not_tested' and relying on a client-side
	 * auto-test to catch a bad connection after the fact.
	 *
	 * On reconnect, a failing test leaves the prior (still working) credentials and status
	 * untouched rather than overwriting them with the new, untested ones.
	 *
	 * @since 1.36.3
	 *
	 * @param string               $provider_type One of gdrive, dropbox, onedrive.
	 * @param string               $provider_id   Existing provider ID to reconnect, or '' for a new provider.
	 * @param array<string, mixed> $base_config   Plain (unencrypted) provider config to test and persist.
	 * @return array{success: bool, message: string, provider_id?: string}
	 */
	private function test_and_persist_provider( string $provider_type, string $provider_id, array $base_config ): array {
		$settings     = $this->settings_manager->get_all();
		$providers    = $settings['storage_providers'] ?? [];
		$is_reconnect = '' !== $provider_id && isset( $providers[ $provider_id ] );

		if ( $is_reconnect ) {
			$decrypted    = $this->security->decrypt_provider_config( $providers[ $provider_id ]['config'] ?? [] );
			$final_config = array_merge( $decrypted, $base_config );
		} else {
			$final_config = $base_config;
		}

		$config_for_test = [
			'type'        => $provider_type,
			'config'      => $final_config,
			'remote_path' => $final_config['remote_path'] ?? '/backups',
		];
		$test_result     = $this->get_storage_manager()->test_provider_connection( $config_for_test, $provider_id );
		if ( ! $test_result['success'] ) {
			return [
				'success' => false,
				'message' => \__( 'Connection test failed.', 'backupridge' ) . ' ' . $test_result['message'],
			];
		}

		$encrypted = $this->security->encrypt_provider_config( $final_config );

		if ( $is_reconnect ) {
			$existing                            = $providers[ $provider_id ];
			$providers[ $provider_id ]['config'] = $encrypted;
			$providers[ $provider_id ]['status'] = 'available';
			$providers[ $provider_id ]['name']   = $existing['name'] ?? $this->default_provider_name( $provider_type );
			// Reconnected: the refused grant is gone (#1524).
			unset( $providers[ $provider_id ]['needs_reconnect'] );
			$settings['storage_providers']       = $providers;
			$this->settings_manager->save( $settings );
			return [
				'success'     => true,
				'message'     => \__( 'Authorization successful.', 'backupridge' ),
				'provider_id' => $provider_id,
			];
		}

		$new_id                        = \wp_generate_uuid4();
		$providers[ $new_id ]          = [
			'id'          => $new_id,
			'name'        => $this->default_provider_name( $provider_type ),
			'type'        => $provider_type,
			'config'      => $encrypted,
			'remote_path' => '/backups',
			'enabled'     => true,
			'status'      => 'available',
		];
		$settings['storage_providers'] = $providers;
		$this->settings_manager->save( $settings );

		return [
			'success'     => true,
			'message'     => \__( 'Authorization successful. Name this provider and save.', 'backupridge' ),
			'provider_id' => $new_id,
		];
	}

	/**
	 * Default display name for a newly connected OAuth provider.
	 *
	 * @since 1.36.3
	 *
	 * @param string $provider_type One of gdrive, dropbox, onedrive.
	 * @return string
	 */
	private function default_provider_name( string $provider_type ): string {
		if ( 'dropbox' === $provider_type ) {
			return \__( 'Dropbox', 'backupridge' );
		}
		if ( 'onedrive' === $provider_type ) {
			return \__( 'OneDrive', 'backupridge' );
		}
		return \__( 'Google Drive', 'backupridge' );
	}

	/**
	 * Exchange authorization code for access and refresh tokens.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type  gdrive, dropbox, onedrive.
	 * @param string $code           Authorization code.
	 * @param string $client_id      Client ID.
	 * @param string $client_secret  Client secret.
	 * @param string $redirect_uri   Redirect URI used in authorize request.
	 * @return array{access_token?: string, refresh_token?: string}|null Token array or null on failure.
	 */
	private function exchange_code_for_tokens( string $provider_type, string $code, string $client_id, string $client_secret, string $redirect_uri ): ?array {
		$body = [
			'code'          => $code,
			'client_id'     => $client_id,
			'client_secret' => $client_secret,
			'redirect_uri'  => $redirect_uri,
			'grant_type'    => 'authorization_code',
		];

		$url = '';
		switch ( $provider_type ) {
			case 'gdrive':
				$url = 'https://oauth2.googleapis.com/token';
				break;
			case 'dropbox':
				$url  = 'https://api.dropboxapi.com/oauth2/token';
				$body = [
					'code'          => $code,
					'grant_type'    => 'authorization_code',
					'redirect_uri'  => $redirect_uri,
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
				];
				break;
			case 'onedrive':
				$url = \backupridge_get_onedrive_oauth_token_url();
				break;
			default:
				return null;
		}

		$response = \wp_remote_post(
			$url,
			[
				'body'    => $body,
				'timeout' => 15,
				'headers' => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
			]
		);

		if ( \is_wp_error( $response ) ) {
			return null;
		}

		$code_response = \wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $code_response ) {
			return null;
		}

		$data = json_decode( \wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$refresh = $data['refresh_token'] ?? $data['access_token'] ?? '';
		if ( '' === $refresh ) {
			return null;
		}

		return [
			'access_token'  => $data['access_token'] ?? '',
			'refresh_token' => $refresh,
		];
	}
}
