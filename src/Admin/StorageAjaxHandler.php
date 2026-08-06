<?php
/**
 * AJAX handlers for storage provider management endpoints.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Core\TempDirInventory;
use BackupRidge\Storage\ChunkedUploader;
use BackupRidge\Storage\StorageManager;
use BackupRidge\Utils\Security;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized per provider type in sanitize_provider_config().

/**
 * Handles AJAX requests for storage provider test, save, and delete.
 *
 * @since 1.27.0
 */
class StorageAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for storage endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_test_storage', [ $this, 'handle_test_storage' ] );
		\add_action( 'wp_ajax_backupridge_save_storage', [ $this, 'handle_save_storage' ] );
		\add_action( 'wp_ajax_backupridge_delete_storage', [ $this, 'handle_delete_storage' ] );
		\add_action( 'wp_ajax_backupridge_list_incomplete_multiparts', [ $this, 'handle_list_incomplete_multiparts' ] );
		\add_action( 'wp_ajax_backupridge_abort_incomplete_multiparts', [ $this, 'handle_abort_incomplete_multiparts' ] );
		\add_action( 'wp_ajax_backupridge_scan_remote_orphans', [ $this, 'handle_scan_remote_orphans' ] );
		\add_action( 'wp_ajax_backupridge_delete_remote_orphan_group', [ $this, 'handle_delete_remote_orphan_group' ] );
		\add_action( 'wp_ajax_backupridge_dismiss_orphan_group', [ $this, 'handle_dismiss_orphan_group' ] );
		\add_action( 'wp_ajax_backupridge_scan_temp_dirs', [ $this, 'handle_scan_temp_dirs' ] );
		\add_action( 'wp_ajax_backupridge_delete_temp_dir', [ $this, 'handle_delete_temp_dir' ] );
	}

	/**
	 * Handle test_storage AJAX request.
	 *
	 * @return void
	 */
	public function handle_test_storage(): void {
		\backupridge_verify_ajax_request();

		$provider_id   = \sanitize_text_field( \wp_unslash( $_POST['provider_id'] ?? '' ) );
		$provider_type = \sanitize_text_field( \wp_unslash( $_POST['provider_type'] ?? '' ) );

		if ( empty( $provider_id ) && empty( $provider_type ) ) {
			$this->send_error( \__( 'Missing provider_id or provider_type parameter.', 'backupridge' ), 400 );
			return;
		}

		$provider_config = null;
		if ( ! empty( $provider_id ) ) {
			$settings_manager = new SettingsManager();
			$settings         = $settings_manager->get_all();
			$provider_config  = $settings['storage_providers'][ $provider_id ] ?? null;

			if ( ! $provider_config ) {
				$this->send_error( \__( 'Provider not found.', 'backupridge' ), 404 );
				return;
			}

			$config_json_raw = \sanitize_text_field( \wp_unslash( $_POST['config_json'] ?? '' ) );
			if ( '' !== $config_json_raw ) {
				$security        = new Security();
				$existing_config = $provider_config['config'] ?? [];
				$decrypted       = $security->decrypt_provider_config( $existing_config );
				$resolved_type   = '' !== $provider_type ? $provider_type : $provider_config['type'];
				$sanitized       = $this->sanitize_provider_config( $resolved_type, $this->normalize_storage_config_input() );
				$merged_config   = $this->merge_provider_config_for_update( $decrypted, $sanitized );
				$provider_config = array_merge(
					$provider_config,
					[
						'type'        => $provider_config['type'],
						'config'      => $merged_config,
						'remote_path' => \sanitize_text_field( $merged_config['remote_path'] ?? $provider_config['remote_path'] ?? '/backups' ),
					]
				);
			}
		} else {
			$valid_types = array_keys( StorageManager::get_provider_map() );
			if ( ! \in_array( $provider_type, $valid_types, true ) ) {
				$this->send_error( StorageManager::get_invalid_provider_type_message( $provider_type ), 400 );
				return;
			}
			if ( $this->reject_storage_host_requirements_missing( $provider_type ) ) {
				return;
			}
			$sanitized_config = $this->sanitize_provider_config( $provider_type, $this->normalize_storage_config_input() );
			if ( StorageManager::oauth_config_missing_authorization( $provider_type, $sanitized_config ) ) {
				$this->send_error( StorageManager::get_missing_oauth_authorization_message( $provider_type ), 422 );
				return;
			}
			$provider_config = [
				'type'   => $provider_type,
				'name'   => \__( 'Unsaved provider', 'backupridge' ),
				'config' => $sanitized_config,
			];
		}

		$test_type = isset( $provider_config['type'] ) ? (string) $provider_config['type'] : '';
		if ( '' !== $test_type && $this->reject_storage_host_requirements_missing( $test_type ) ) {
			return;
		}

		$security       = new Security();
		$upload_dir     = \wp_upload_dir()['basedir'];
		$clock          = new \BackupRidge\Utils\SystemClock();
		$timeout        = new \BackupRidge\Utils\TimeoutManager( $clock );
		$lock           = new \BackupRidge\Utils\LockManager( $upload_dir . '/backupridge-locks' );
		$resumption     = new \BackupRidge\Utils\ResumptionManager( $clock, $timeout, $lock );
		$status_manager = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$uploader       = new ChunkedUploader( $resumption, $status_manager );
		$manager        = new StorageManager( $uploader, $security );

		$result = $manager->test_provider_connection( $provider_config );

		if ( ! empty( $provider_id ) ) {
			$manager->mark_provider_status( $provider_id, $result['success'] ? 'available' : 'unavailable' );
		}

		if ( $result['success'] ) {
			$this->send_success(
				[
					'connected' => true,
					'message'   => $result['message'],
				]
			);
		} else {
			$this->send_error( $result['message'], 422 );
		}
	}

	/**
	 * Handle save_storage AJAX request.
	 *
	 * @return void
	 */
	public function handle_save_storage(): void {
		\backupridge_verify_ajax_request();

		$provider_type     = \sanitize_text_field( \wp_unslash( $_POST['type'] ?? '' ) );
		$provider_name     = \sanitize_text_field( \wp_unslash( $_POST['name'] ?? '' ) );
		$provider_id_param = \sanitize_text_field( \wp_unslash( $_POST['provider_id'] ?? '' ) );
		$provider_config   = $this->normalize_storage_config_input();

		if ( empty( $provider_type ) || empty( $provider_name ) ) {
			$this->send_error( \__( 'Missing required fields.', 'backupridge' ), 400 );
			return;
		}

		$valid_types = array_keys( StorageManager::get_provider_map() );
		if ( ! \in_array( $provider_type, $valid_types, true ) ) {
			$this->send_error( StorageManager::get_invalid_provider_type_message( $provider_type ), 400 );
			return;
		}

		if ( $this->reject_storage_host_requirements_missing( $provider_type ) ) {
			return;
		}

		$sanitized_config = $this->sanitize_provider_config( $provider_type, $provider_config );

		$settings_manager = new SettingsManager();
		$settings         = $settings_manager->get_all();
		$security         = new Security();
		$is_update        = '' !== $provider_id_param && isset( $settings['storage_providers'][ $provider_id_param ] );

		$name_normalized = \strtolower( \trim( $provider_name ) );
		foreach ( $settings['storage_providers'] as $pid => $provider ) {
			if ( $is_update && $pid === $provider_id_param ) {
				continue;
			}
			$existing_name = isset( $provider['name'] ) ? \strtolower( \trim( (string) $provider['name'] ) ) : '';
			if ( '' !== $existing_name && $existing_name === $name_normalized ) {
				$this->send_error( \__( 'A storage destination with this name already exists.', 'backupridge' ), 422 );
				return;
			}
		}

		if ( $is_update ) {
			$existing_config = $settings['storage_providers'][ $provider_id_param ]['config'] ?? [];
			$decrypted       = $security->decrypt_provider_config( $existing_config );
			$merged_config   = $this->merge_provider_config_for_update( $decrypted, $sanitized_config );
			$config_for_test = [
				'type'        => $provider_type,
				'config'      => $merged_config,
				'remote_path' => \sanitize_text_field( $merged_config['remote_path'] ?? '/backups' ),
			];
		} else {
			$config_for_test = [
				'type'        => $provider_type,
				'config'      => $sanitized_config,
				'remote_path' => \sanitize_text_field( $sanitized_config['remote_path'] ?? '/backups' ),
			];
		}

		if ( StorageManager::oauth_config_missing_authorization( $provider_type, $config_for_test['config'] ) ) {
			$this->send_error( StorageManager::get_missing_oauth_authorization_message( $provider_type ), 422 );
			return;
		}

		$upload_dir           = \wp_upload_dir()['basedir'];
		$clock                = new \BackupRidge\Utils\SystemClock();
		$timeout              = new \BackupRidge\Utils\TimeoutManager( $clock );
		$lock                 = new \BackupRidge\Utils\LockManager( $upload_dir . '/backupridge-locks' );
		$resumption           = new \BackupRidge\Utils\ResumptionManager( $clock, $timeout, $lock );
		$status_manager       = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$uploader             = new ChunkedUploader( $resumption, $status_manager );
		$storage_manager      = new StorageManager( $uploader, $security );
		$skip_connection_test = (bool) apply_filters( 'backupridge_skip_storage_connection_test', false );
		if ( ! $skip_connection_test ) {
			$test_result = $storage_manager->test_provider_connection( $config_for_test );
			if ( ! $test_result['success'] ) {
				$this->send_error(
					\__( 'Connection test failed. Fix the issue before saving.', 'backupridge' ) . ' ' . $test_result['message'],
					422
				);
				return;
			}
		}

		if ( $is_update ) {
			$provider_id   = $provider_id_param;
			$existing      = $settings['storage_providers'][ $provider_id ];
			$existing_type = $existing['type'] ?? '';
			if ( $existing_type !== $provider_type ) {
				$this->send_error( \__( 'Cannot change provider type when updating.', 'backupridge' ), 400 );
				return;
			}
			$merged_config                                 = $config_for_test['config'];
			$encrypted_config                              = $security->encrypt_provider_config( $merged_config );
			$remote_path                                   = \sanitize_text_field( $merged_config['remote_path'] ?? '/backups' );
			$settings['storage_providers'][ $provider_id ] = [
				'id'          => $provider_id,
				'name'        => $provider_name,
				'type'        => $provider_type,
				'config'      => $encrypted_config,
				'remote_path' => $remote_path,
				'enabled'     => ! empty( $existing['enabled'] ),
				'status'      => 'available',
			];
		} else {
			$encrypted_config                              = $security->encrypt_provider_config( $sanitized_config );
			$remote_path                                   = \sanitize_text_field( $sanitized_config['remote_path'] ?? '/backups' );
			$provider_id                                   = \wp_generate_uuid4();
			$settings['storage_providers'][ $provider_id ] = [
				'id'          => $provider_id,
				'name'        => $provider_name,
				'type'        => $provider_type,
				'config'      => $encrypted_config,
				'remote_path' => $remote_path,
				'enabled'     => true,
				'status'      => 'available',
			];
		}

		$settings_manager->save( $settings );

		$this->send_success(
			[
				'provider_id' => $provider_id,
				'message'     => \__( 'Storage provider saved', 'backupridge' ),
			]
		);
	}

	/**
	 * Handle delete_storage AJAX request.
	 *
	 * @return void
	 */
	public function handle_delete_storage(): void {
		\backupridge_verify_ajax_request();

		$provider_id = \sanitize_text_field( \wp_unslash( $_POST['provider_id'] ?? '' ) );

		if ( empty( $provider_id ) ) {
			$this->send_error( \__( 'Missing provider_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$settings_manager = new SettingsManager();
		$settings         = $settings_manager->get_all();

		if ( ! isset( $settings['storage_providers'][ $provider_id ] ) ) {
			$this->send_error( \__( 'Provider not found.', 'backupridge' ), 404 );
			return;
		}

		// Abort any live multipart uploads this provider holds across every job's
		// upload_state, and strip its keys from each job's state, WHILE credentials are still
		// available. Capture the config before it is removed below — once gone, an in-flight
		// upload_id under this provider becomes permanently unabortable (#428). The previous
		// `delete_option( 'backupridge_upload_state_' . $provider_id )` here was dead code:
		// upload_state is keyed by job_id, not provider_id, so it never matched anything.
		$provider_config = $settings['storage_providers'][ $provider_id ];
		$security        = new Security();
		$upload_dir      = \wp_upload_dir()['basedir'];
		$clock           = new \BackupRidge\Utils\SystemClock();
		$timeout         = new \BackupRidge\Utils\TimeoutManager( $clock );
		$lock            = new \BackupRidge\Utils\LockManager( $upload_dir . '/backupridge-locks' );
		$resumption      = new \BackupRidge\Utils\ResumptionManager( $clock, $timeout, $lock );
		$status_manager  = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$uploader        = new ChunkedUploader( $resumption, $status_manager );
		$storage_manager = new StorageManager( $uploader, $security );
		$storage_manager->abort_and_strip_provider_from_all_jobs( $provider_id, $provider_config );

		unset( $settings['storage_providers'][ $provider_id ] );
		$settings_manager->save( $settings );

		$this->send_success( [ 'message' => \__( 'Storage provider deleted', 'backupridge' ) ] );
	}

	/**
	 * Handle list_incomplete_multiparts AJAX request.
	 *
	 * Lists all incomplete multipart uploads across all configured S3/R2 providers.
	 * Requires s3:ListBucketMultipartUploads on each bucket.
	 *
	 * @return void
	 */
	public function handle_list_incomplete_multiparts(): void {
		\backupridge_verify_ajax_request();

		$security         = new \BackupRidge\Utils\Security();
		$settings_manager = new SettingsManager();
		$settings         = $settings_manager->get_all();
		$providers        = $settings['storage_providers'] ?? [];
		$results          = [];

		foreach ( $providers as $provider_id => $provider ) {
			$type = (string) ( $provider['type'] ?? '' );
			if ( ! in_array( $type, [ 's3', 'r2' ], true ) ) {
				continue;
			}
			$config = $security->decrypt_provider_config( $provider['config'] ?? [] );
			$config = array_merge(
				$config,
				[
					'backup_dir' => '',
					'bucket'     => $config['bucket'] ?? '',
					'region'     => $config['region'] ?? ( 's3' === $type ? 'us-east-1' : 'auto' ),
				]
			);
			try {
				$s3_provider = new \BackupRidge\Storage\Providers\S3Provider( $config );
				$uploads     = $s3_provider->list_incomplete_multipart_uploads();
				if ( ! empty( $uploads ) ) {
					$results[] = [
						'provider_id'   => \sanitize_text_field( (string) $provider_id ),
						'provider_name' => \esc_html( (string) ( $provider['name'] ?? $provider_id ) ),
						'type'          => $type,
						'uploads'       => array_map(
							static function ( array $u ): array {
								return [
									'key'       => \sanitize_text_field( (string) $u['key'] ),
									'upload_id' => \sanitize_text_field( (string) $u['upload_id'] ),
									'initiated' => \sanitize_text_field( (string) $u['initiated'] ),
								];
							},
							$uploads
						),
					];
				}
			} catch ( \Throwable $e ) {
				$results[] = [
					'provider_id'   => \sanitize_text_field( (string) $provider_id ),
					'provider_name' => \esc_html( (string) ( $provider['name'] ?? $provider_id ) ),
					'type'          => $type,
					'error'         => \esc_html( $e->getMessage() ),
					'uploads'       => [],
				];
			}
		}

		$this->send_success( [ 'providers' => $results ] );
	}

	/**
	 * Handle abort_incomplete_multiparts AJAX request.
	 *
	 * Aborts all incomplete multipart uploads for a given provider (by provider_id).
	 * Requires s3:AbortMultipartUpload permission on the bucket.
	 *
	 * @return void
	 */
	public function handle_abort_incomplete_multiparts(): void {
		\backupridge_verify_ajax_request();

		$provider_id = \sanitize_text_field( \wp_unslash( $_POST['provider_id'] ?? '' ) );
		if ( '' === $provider_id ) {
			$this->send_error( \__( 'Missing provider_id.', 'backupridge' ), 400 );
			return;
		}

		$security         = new \BackupRidge\Utils\Security();
		$settings_manager = new SettingsManager();
		$settings         = $settings_manager->get_all();
		$provider         = $settings['storage_providers'][ $provider_id ] ?? null;

		if ( null === $provider ) {
			$this->send_error( \__( 'Provider not found.', 'backupridge' ), 404 );
			return;
		}

		$type = (string) ( $provider['type'] ?? '' );
		if ( ! in_array( $type, [ 's3', 'r2' ], true ) ) {
			$this->send_error( \__( 'Provider does not support multipart cleanup.', 'backupridge' ), 422 );
			return;
		}

		$config = $security->decrypt_provider_config( $provider['config'] ?? [] );
		$config = array_merge(
			$config,
			[
				'backup_dir' => '',
				'bucket'     => $config['bucket'] ?? '',
				'region'     => $config['region'] ?? ( 's3' === $type ? 'us-east-1' : 'auto' ),
			]
		);

		try {
			$s3_provider = new \BackupRidge\Storage\Providers\S3Provider( $config );
			$aborted     = $s3_provider->abort_all_incomplete_multipart_uploads();
			// translators: %d = number of aborted incomplete multipart uploads.
			$abort_message = \sprintf( \__( 'Aborted %d incomplete multipart upload(s).', 'backupridge' ), $aborted );
			$this->send_success(
				[
					'message' => $abort_message,
					'aborted' => $aborted,
				]
			);
		} catch ( \Throwable $e ) {
			$this->send_error( \esc_html( $e->getMessage() ), 500 );
		}
	}

	/**
	 * Handle scan_remote_orphans AJAX request.
	 *
	 * Scans exactly one provider's remote storage for archive groups this site's job history no
	 * longer tracks, classified via {@see StorageManager::find_orphan_groups()} (#457). Read-only
	 * — no delete or adopt action is taken here; those are separate sub-issues of #422. Groups
	 * previously dismissed via {@see handle_dismiss_orphan_group()} (#460) are excluded from the
	 * response, and the dismissed-groups store is pruned of any key no longer present in this
	 * scan so it never grows unbounded once the underlying archive is gone.
	 * Only ever scans one provider per request (never loops every configured provider in one
	 * call) since a remote listing is slow and network-bound; the admin UI is expected to trigger
	 * this per-provider, on demand, never on cron or page load.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function handle_scan_remote_orphans(): void {
		\backupridge_verify_ajax_request();

		$provider_id = \sanitize_text_field( \wp_unslash( $_POST['provider_id'] ?? '' ) );
		if ( '' === $provider_id ) {
			$this->send_error( \__( 'Missing provider_id.', 'backupridge' ), 400 );
			return;
		}

		$settings_manager = new SettingsManager();
		$settings         = $settings_manager->get_all();
		$provider_config  = $settings['storage_providers'][ $provider_id ] ?? null;

		if ( null === $provider_config ) {
			$this->send_error( \__( 'Provider not found.', 'backupridge' ), 404 );
			return;
		}

		$security       = new Security();
		$upload_dir     = \wp_upload_dir()['basedir'];
		$clock          = new \BackupRidge\Utils\SystemClock();
		$timeout        = new \BackupRidge\Utils\TimeoutManager( $clock );
		$lock           = new \BackupRidge\Utils\LockManager( $upload_dir . '/backupridge-locks' );
		$resumption     = new \BackupRidge\Utils\ResumptionManager( $clock, $timeout, $lock );
		$status_manager = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$uploader       = new ChunkedUploader( $resumption, $status_manager );
		$manager        = new StorageManager( $uploader, $security );

		try {
			$provider = $manager->instantiate_provider( $provider_config );
			$groups   = $manager->find_orphan_groups( $provider );
		} catch ( \Throwable $e ) {
			$this->send_error( \esc_html( $e->getMessage() ), 500 );
			return;
		}

		$manager->prune_dismissed_orphan_groups( $provider_id, $groups );
		$groups = \array_values(
			\array_filter(
				$groups,
				static function ( array $group ) use ( $manager, $provider_id ): bool {
					return ! $manager->is_orphan_group_dismissed( $provider_id, (string) $group['key'] );
				}
			)
		);

		$this->send_success(
			[
				'provider_id'   => $provider_id,
				'provider_name' => \sanitize_text_field( (string) ( $provider_config['name'] ?? $provider_id ) ),
				'groups'        => \array_map(
					static function ( array $group ): array {
						return [
							'key'            => \sanitize_text_field( (string) $group['key'] ),
							'part_count'     => (int) $group['part_count'],
							'total_size'     => (int) $group['total_size'],
							'modified'       => (int) $group['modified'],
							'classification' => \sanitize_text_field( (string) $group['classification'] ),
						];
					},
					$groups
				),
			]
		);
	}

	/**
	 * Handle delete_remote_orphan_group AJAX request (#459).
	 *
	 * Per-group, explicitly confirmed delete for one archive group surfaced by
	 * {@see StorageManager::find_orphan_groups()} (#457) / the scan_remote_orphans read-only list
	 * (#458). Delegates every safety decision — the trusted-stem guard and the deletable-
	 * classification check — to {@see StorageManager::delete_orphan_group()}, which re-verifies
	 * the group's classification itself rather than trusting the `classification` this request may
	 * carry; only that server-side recheck decides whether the delete proceeds.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function handle_delete_remote_orphan_group(): void {
		\backupridge_verify_ajax_request();

		$provider_id = \sanitize_text_field( \wp_unslash( $_POST['provider_id'] ?? '' ) );
		$group_key   = \sanitize_text_field( \wp_unslash( $_POST['group_key'] ?? '' ) );
		if ( '' === $provider_id || '' === $group_key ) {
			$this->send_error( \__( 'Missing provider_id or group_key.', 'backupridge' ), 400 );
			return;
		}

		$settings_manager = new SettingsManager();
		$settings         = $settings_manager->get_all();
		$provider_config  = $settings['storage_providers'][ $provider_id ] ?? null;

		if ( null === $provider_config ) {
			$this->send_error( \__( 'Provider not found.', 'backupridge' ), 404 );
			return;
		}

		$security       = new Security();
		$upload_dir     = \wp_upload_dir()['basedir'];
		$clock          = new \BackupRidge\Utils\SystemClock();
		$timeout        = new \BackupRidge\Utils\TimeoutManager( $clock );
		$lock           = new \BackupRidge\Utils\LockManager( $upload_dir . '/backupridge-locks' );
		$resumption     = new \BackupRidge\Utils\ResumptionManager( $clock, $timeout, $lock );
		$status_manager = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$uploader       = new ChunkedUploader( $resumption, $status_manager );
		$manager        = new StorageManager( $uploader, $security );

		try {
			$provider = $manager->instantiate_provider( $provider_config );
			$errors   = $manager->delete_orphan_group( $provider, $group_key );
		} catch ( \Throwable $e ) {
			$this->send_error( \esc_html( $e->getMessage() ), 409 );
			return;
		}

		if ( ! empty( $errors ) ) {
			$this->send_success(
				[
					'message' => \__( 'Some files in this group could not be deleted:', 'backupridge' ) . ' ' . implode( '; ', array_slice( $errors, 0, 5 ) ),
				]
			);
			return;
		}

		$this->send_success( [ 'message' => \__( 'Orphaned files deleted.', 'backupridge' ) ] );
	}

	/**
	 * Handle dismiss_orphan_group AJAX request.
	 *
	 * Persists an "ignore" for one orphan group (#460) so it stops reappearing in future
	 * {@see handle_scan_remote_orphans()} results for this site. Per-site only; no cross-site
	 * state. Does not verify the group still exists in the provider's remote storage before
	 * dismissing — an already-gone group is harmless to dismiss and will simply never resurface,
	 * and the next scan's pruning removes it from the store once it can confirm that.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function handle_dismiss_orphan_group(): void {
		\backupridge_verify_ajax_request();

		$provider_id = \sanitize_text_field( \wp_unslash( $_POST['provider_id'] ?? '' ) );
		if ( '' === $provider_id ) {
			$this->send_error( \__( 'Missing provider_id.', 'backupridge' ), 400 );
			return;
		}

		$key = \sanitize_text_field( \wp_unslash( $_POST['key'] ?? '' ) );
		if ( '' === $key ) {
			$this->send_error( \__( 'Missing key.', 'backupridge' ), 400 );
			return;
		}

		$settings_manager = new SettingsManager();
		$settings         = $settings_manager->get_all();
		if ( ! isset( $settings['storage_providers'][ $provider_id ] ) ) {
			$this->send_error( \__( 'Provider not found.', 'backupridge' ), 404 );
			return;
		}

		$security       = new Security();
		$upload_dir     = \wp_upload_dir()['basedir'];
		$clock          = new \BackupRidge\Utils\SystemClock();
		$timeout        = new \BackupRidge\Utils\TimeoutManager( $clock );
		$lock           = new \BackupRidge\Utils\LockManager( $upload_dir . '/backupridge-locks' );
		$resumption     = new \BackupRidge\Utils\ResumptionManager( $clock, $timeout, $lock );
		$status_manager = new \BackupRidge\Progress\StatusManager( $this->log_manager );
		$uploader       = new ChunkedUploader( $resumption, $status_manager );
		$manager        = new StorageManager( $uploader, $security );

		$manager->dismiss_orphan_group( $provider_id, $key );

		$this->send_success(
			[
				'message' => \__( 'Orphan group ignored. It will no longer appear in scan results.', 'backupridge' ),
			]
		);
	}

	/**
	 * Handle scan_temp_dirs AJAX request (#621).
	 *
	 * Read-only listing of the local job working directories under uploads/backupridge/tmp,
	 * the local counterpart to {@see handle_scan_remote_orphans()}. Purely local and cheap —
	 * no network call — but still on-demand rather than on page load, since measuring a temp
	 * root holding several GB of archive parts walks every file in it.
	 *
	 * The automatic sweep ({@see \BackupRidge\Core\Scheduler::purge_orphaned_temp_dirs()})
	 * already keeps this correct on a 12 h threshold; what this adds is visibility and an
	 * immediate manual reclaim.
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	public function handle_scan_temp_dirs(): void {
		\backupridge_verify_ajax_request();

		$entries = ( new TempDirInventory( $this->task_manager ) )->list_dirs();

		$total       = 0;
		$reclaimable = 0;
		$payload     = [];
		foreach ( $entries as $entry ) {
			$total += $entry['bytes'];
			if ( $entry['deletable'] ) {
				$reclaimable += $entry['bytes'];
			}
			$payload[] = [
				'name'      => \sanitize_text_field( $entry['name'] ),
				'bytes'     => $entry['bytes'],
				'modified'  => $entry['modified'],
				'idle'      => $entry['idle'],
				'state'     => $entry['state'],
				'deletable' => $entry['deletable'],
			];
		}

		$this->send_success(
			[
				'entries'           => $payload,
				'total_bytes'       => $total,
				'reclaimable_bytes' => $reclaimable,
			]
		);
	}

	/**
	 * Handle delete_temp_dir AJAX request (#621).
	 *
	 * Per-directory, explicitly confirmed reclaim of one local job working directory. Every
	 * safety decision belongs to {@see TempDirInventory::delete()}, which re-resolves the name
	 * against the temp root and re-runs the claim and idle checks rather than trusting the
	 * state the scan reported to the browser.
	 *
	 * @since 1.33.0
	 *
	 * @return void
	 */
	public function handle_delete_temp_dir(): void {
		\backupridge_verify_ajax_request();

		$name = \sanitize_text_field( \wp_unslash( $_POST['name'] ?? '' ) );
		if ( '' === $name ) {
			$this->send_error( \__( 'Missing name.', 'backupridge' ), 400 );
			return;
		}

		$result = ( new TempDirInventory( $this->task_manager ) )->delete( $name );

		if ( $result['deleted'] ) {
			$this->send_success(
				[
					/* translators: %s: human-readable size reclaimed, e.g. "412 MB". */
					'message' => \sprintf( \__( 'Temporary files deleted, reclaiming %s.', 'backupridge' ), \size_format( $result['bytes'] ) ),
					'name'    => $name,
					'bytes'   => $result['bytes'],
				]
			);
			return;
		}

		$this->send_error( $this->get_temp_dir_delete_error_message( $result['code'] ), $this->get_temp_dir_delete_error_status( $result['code'] ) );
	}

	/**
	 * Message for a refused temp directory delete.
	 *
	 * @since 1.33.0
	 *
	 * @param string $code Outcome code from {@see TempDirInventory::delete()}.
	 * @return string Message.
	 */
	private function get_temp_dir_delete_error_message( string $code ): string {
		switch ( $code ) {
			case TempDirInventory::STATE_IN_USE:
				return \__( 'This directory belongs to a backup that has not finished. It will be cleaned up when the job ends.', 'backupridge' );
			case TempDirInventory::STATE_RECENT:
				return \__( 'This directory was written to moments ago, so it may still belong to a running backup. Try again in a few minutes.', 'backupridge' );
			case 'not_found':
				return \__( 'This directory no longer exists.', 'backupridge' );
			case 'delete_failed':
				return \__( 'Some files could not be deleted. Check the permissions on the backupridge/tmp directory.', 'backupridge' );
			default:
				return \__( 'Invalid directory name.', 'backupridge' );
		}
	}

	/**
	 * HTTP status for a refused temp directory delete.
	 *
	 * @since 1.33.0
	 *
	 * @param string $code Outcome code from {@see TempDirInventory::delete()}.
	 * @return int Status code.
	 */
	private function get_temp_dir_delete_error_status( string $code ): int {
		switch ( $code ) {
			case TempDirInventory::STATE_IN_USE:
			case TempDirInventory::STATE_RECENT:
				return 409;
			case 'not_found':
				return 404;
			case 'delete_failed':
				return 500;
			default:
				return 400;
		}
	}

	/**
	 * Normalise storage config input: JSON string (config_json) or legacy form array (config).
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,mixed>
	 */
	protected function normalize_storage_config_input(): array {
		$config_json = isset( $_POST['config_json'] ) ? \sanitize_text_field( \wp_unslash( $_POST['config_json'] ) ) : '';
		if ( '' !== \trim( (string) $config_json ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded and sanitized per provider type.
			$decoded = \json_decode( $config_json, true );
			return \is_array( $decoded ) ? $this->sanitize_recursive_text_fields( $decoded ) : [];
		}
		$raw = isset( $_POST['config'] ) ? \wp_unslash( $_POST['config'] ) : [];
		return \is_array( $raw ) ? $raw : [];
	}

	/**
	 * Merge sanitized (form) config with existing decrypted config for update.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $existing_decrypted Decrypted existing config.
	 * @param array<string,mixed> $sanitized          Sanitized form config.
	 * @return array<string,mixed>
	 */
	protected function merge_provider_config_for_update( array $existing_decrypted, array $sanitized ): array {
		$sensitive = [ 'password', 'secret_key', 'access_token', 'refresh_token', 'private_key' ];
		$merged    = array_merge( $existing_decrypted, $sanitized );
		foreach ( $sanitized as $key => $value ) {
			$is_keep = ( 'BACKUPRIDGE_KEEP_EXISTING' === $value )
				|| ( \in_array( $key, $sensitive, true ) && '' === (string) $value );
			if ( $is_keep && \array_key_exists( $key, $existing_decrypted ) ) {
				$merged[ $key ] = $existing_decrypted[ $key ];
			}
		}
		return $merged;
	}

	/**
	 * Send error and return true when FTP/SFTP is blocked by missing PHP extensions.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key.
	 * @return bool True when rejected.
	 */
	protected function reject_storage_host_requirements_missing( string $provider_type ): bool {
		if ( StorageManager::is_provider_type_host_available( $provider_type ) ) {
			return false;
		}
		$this->send_error( StorageManager::get_host_unavailable_message( $provider_type ), 422 );
		return true;
	}

	/**
	 * Sanitize provider configuration fields per provider type.
	 *
	 * @since 1.0.0
	 *
	 * @param string              $type   Provider type.
	 * @param array<string,mixed> $config Raw config array.
	 * @return array<string,mixed>
	 */
	protected function sanitize_provider_config( string $type, $config ): array {
		if ( ! is_array( $config ) ) {
			$config = [];
		}

		$sanitized = [];

		switch ( $type ) {
			case 'local':
				$sanitized['backup_dir'] = \sanitize_text_field( $config['backup_dir'] ?? '' );
				break;

			case 'ftp':
				$sanitized['host']        = \sanitize_text_field( $config['host'] ?? '' );
				$sanitized['port']        = \absint( $config['port'] ?? 21 );
				$sanitized['username']    = \sanitize_text_field( $config['username'] ?? '' );
				$sanitized['password']    = $config['password'] ?? '';
				$sanitized['passive']     = ! empty( $config['passive'] );
				$sanitized['ssl']         = ! empty( $config['ssl'] );
				$sanitized['remote_path'] = \sanitize_text_field( $config['remote_path'] ?? '/' );
				break;

			case 'sftp':
				$sanitized['host']        = \sanitize_text_field( $config['host'] ?? '' );
				$sanitized['port']        = \absint( $config['port'] ?? 22 );
				$sanitized['username']    = \sanitize_text_field( $config['username'] ?? '' );
				$sanitized['password']    = $config['password'] ?? '';
				$sanitized['private_key'] = $config['private_key'] ?? '';
				$sanitized['remote_path'] = \sanitize_text_field( $config['remote_path'] ?? '/' );
				break;

			case 'r2':
				$sanitized['access_key']  = \sanitize_text_field( $config['access_key'] ?? '' );
				$sanitized['secret_key']  = $config['secret_key'] ?? '';
				$sanitized['bucket']      = \sanitize_text_field( $config['bucket'] ?? '' );
				$sanitized['region']      = 'auto';
				$sanitized['endpoint']    = \esc_url_raw( $config['endpoint'] ?? '' );
				$sanitized['remote_path'] = \sanitize_text_field( $config['remote_path'] ?? '/backups' );
				break;

			case 's3':
				$sanitized['access_key']  = \sanitize_text_field( $config['access_key'] ?? '' );
				$sanitized['secret_key']  = $config['secret_key'] ?? '';
				$sanitized['bucket']      = \sanitize_text_field( $config['bucket'] ?? '' );
				$sanitized['region']      = \sanitize_text_field( $config['region'] ?? 'us-east-1' );
				$sanitized['endpoint']    = \esc_url_raw( $config['endpoint'] ?? '' );
				$sanitized['remote_path'] = \sanitize_text_field( $config['remote_path'] ?? '/backups' );
				break;

			case 'b2':
				$sanitized['key_id']          = \sanitize_text_field( $config['key_id'] ?? '' );
				$sanitized['application_key'] = $config['application_key'] ?? '';
				$sanitized['bucket_id']       = \sanitize_text_field( $config['bucket_id'] ?? '' );
				$sanitized['bucket_name']     = \sanitize_text_field( $config['bucket_name'] ?? '' );
				$sanitized['remote_path']     = \sanitize_text_field( $config['remote_path'] ?? '/backups' );
				break;

			case 'gdrive':
				$sanitized['client_id']     = \sanitize_text_field( $config['client_id'] ?? '' );
				$sanitized['client_secret'] = $config['client_secret'] ?? '';
				$sanitized['refresh_token'] = $config['refresh_token'] ?? '';
				$sanitized['folder_id']     = \sanitize_text_field( $config['folder_id'] ?? '' );
				$sanitized['remote_path']   = \sanitize_text_field( $config['remote_path'] ?? '/backups' );
				break;

			case 'dropbox':
				$sanitized['client_id']     = \sanitize_text_field( $config['client_id'] ?? '' );
				$sanitized['client_secret'] = $config['client_secret'] ?? '';
				$sanitized['refresh_token'] = $config['refresh_token'] ?? '';
				$sanitized['remote_path']   = \sanitize_text_field( $config['remote_path'] ?? '/backups' );
				break;

			case 'onedrive':
				$sanitized['client_id']     = \sanitize_text_field( $config['client_id'] ?? '' );
				$sanitized['client_secret'] = $config['client_secret'] ?? '';
				$sanitized['refresh_token'] = $config['refresh_token'] ?? '';
				$sanitized['folder_id']     = \sanitize_text_field( $config['folder_id'] ?? '' );
				$sanitized['remote_path']   = \sanitize_text_field( $config['remote_path'] ?? '/backups' );
				break;
		}

		if ( isset( $sanitized['remote_path'] ) ) {
			$sanitized['remote_path'] = \backupridge_normalize_storage_remote_path(
				(string) $sanitized['remote_path'],
				\backupridge_default_storage_remote_path( $type )
			);
		}

		return $sanitized;
	}
}
