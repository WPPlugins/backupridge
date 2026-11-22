<?php
/**
 * AJAX handlers for restore and search-replace endpoints.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

use BackupRidge\Restore\ArchiveAvailability;
use BackupRidge\Restore\EncryptedArchiveGuard;
use BackupRidge\Restore\RestoreEngine;
use BackupRidge\Restore\SearchReplace;
use BackupRidge\Restore\UploadedArchiveHandler;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_request() before dispatching to handlers.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized in handler methods after verification.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Stream I/O in handlers requires direct file ops.
// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used intentionally for long-running restore operations.

/**
 * Handles AJAX requests for restore, search-replace, and DB table listing.
 *
 * @since 1.27.0
 */
class RestoreAjaxHandler extends AjaxHandler {

	/**
	 * Register wp_ajax hooks for restore endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		\add_action( 'wp_ajax_backupridge_start_restore', [ $this, 'handle_start_restore' ] );
		\add_action( 'wp_ajax_backupridge_get_restore_status', [ $this, 'handle_get_restore_status' ] );
		\add_action( 'wp_ajax_backupridge_continue_database_restore', [ $this, 'handle_continue_database_restore' ] );
		\add_action( 'wp_ajax_nopriv_backupridge_continue_database_restore', [ $this, 'handle_continue_database_restore' ] );
		\add_action( 'wp_ajax_backupridge_check_restore_availability', [ $this, 'handle_check_restore_availability' ] );
		\add_action( 'wp_ajax_backupridge_upload_restore_archive', [ $this, 'handle_upload_restore_archive' ] );
		\add_action( 'wp_ajax_backupridge_search_replace', [ $this, 'handle_search_replace' ] );
		\add_action( 'wp_ajax_backupridge_list_db_tables', [ $this, 'handle_list_db_tables' ] );
	}

	/**
	 * Handle start_restore AJAX request.
	 *
	 *
	 * @return void
	 */
	public function handle_start_restore(): void {
		\backupridge_verify_ajax_request();

		$job_id         = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		$components_raw = \array_map( 'sanitize_text_field', (array) \wp_unslash( $_POST['components'] ?? [] ) );
		$source         = \sanitize_text_field( \wp_unslash( $_POST['source'] ?? 'local' ) );
		if ( ! \in_array( $source, [ 'local', 'remote', 'upload' ], true ) ) {
			$source = 'local';
		}
		$upload_path = \sanitize_text_field( \wp_unslash( $_POST['upload_path'] ?? '' ) );

		$acknowledge_incremental_raw = \sanitize_text_field( \wp_unslash( $_POST['acknowledge_incremental_restore'] ?? '' ) );
		$acknowledge_incremental     = ! empty( $acknowledge_incremental_raw )
			&& \filter_var( $acknowledge_incremental_raw, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE );

		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$valid_keys   = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];
		$job_override = null;

		if ( 'backupridge-restore-upload' === $job_id && 'upload' === $source && '' !== $upload_path ) {
			$components = [];
			foreach ( $valid_keys as $key ) {
				if ( ! empty( $components_raw[ $key ] ) && \filter_var( $components_raw[ $key ], \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE ) ) {
					$components[] = $key;
				}
			}
			if ( empty( $components ) ) {
				$this->send_error( \__( 'Select at least one component to restore.', 'backupridge' ), 400 );
				return;
			}
			$job_override = [
				'id'                => $job_id,
				'status'            => 'complete',
				'backup_components' => array_fill_keys( $valid_keys, true ),
				'archives'          => [],
				'manifest'          => [],
			];
		} else {
			$job = $this->task_manager->get_job( $job_id );
			if ( ! $job ) {
				$this->send_error( \__( 'Job not found.', 'backupridge' ), 404 );
				return;
			}
			$job_status = $job['status'] ?? '';
			if ( 'complete' !== $job_status && 'complete_with_warnings' !== $job_status ) {
				$this->send_error( \__( 'Backup is not complete. Only completed backups can be restored.', 'backupridge' ), 400 );
				return;
			}
			if ( EncryptedArchiveGuard::should_refuse( $job ) ) {
				// letting the extractor fail with a generic "Failed to open archive".
				$this->send_error(
					EncryptedArchiveGuard::refusal_message(),
					409,
					[ 'error_code' => EncryptedArchiveGuard::ERROR_CODE ]
				);
				return;
			}
			if ( \BackupRidge\Core\TaskManager::is_differential_job( $job ) && ! $acknowledge_incremental ) {
				$this->send_error(
					\__( 'This backup only contains files that changed since an earlier full backup. Restoring it by itself will leave the site incomplete.', 'backupridge' ),
					409,
					[ 'error_code' => 'incremental_standalone' ]
				);
				return;
			}
			$backup_components = $job['backup_components'] ?? [];
			$components        = [];
			foreach ( $valid_keys as $key ) {
				if ( ! empty( $components_raw[ $key ] ) && \filter_var( $components_raw[ $key ], \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE ) && ! empty( $backup_components[ $key ] ) ) {
					$components[] = $key;
				}
			}
			if ( empty( $components ) ) {
				$this->send_error( \__( 'Select at least one component to restore.', 'backupridge' ), 400 );
				return;
			}
		}

		$provider_id = \sanitize_text_field( \wp_unslash( $_POST['provider_id'] ?? '' ) );

		if ( 'remote' === $source && '' === $provider_id ) {
			$this->send_error( \__( 'Provider ID is required for restore from remote storage.', 'backupridge' ), 400 );
			return;
		}
		if ( 'upload' === $source && '' === $upload_path ) {
			$this->send_error( \__( 'Upload path is required for restore from uploaded file.', 'backupridge' ), 400 );
			return;
		}

		$source_options = [ 'source' => $source ];
		if ( 'remote' === $source ) {
			$source_options['provider_id'] = $provider_id;
		}
		if ( 'upload' === $source ) {
			$source_options['upload_path'] = $upload_path;
		}
		$pre_restore_snapshot_raw                          = \sanitize_text_field( \wp_unslash( $_POST['pre_restore_snapshot'] ?? '' ) );
		$source_options['pre_restore_snapshot']            = ! empty( $pre_restore_snapshot_raw )
			&& \filter_var( $pre_restore_snapshot_raw, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE );
		$source_options['acknowledge_incremental_restore'] = $acknowledge_incremental;

		\ignore_user_abort( true );
		if ( \function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Intentional: restore runs in the same process after the HTTP response is flushed; unlimited time needed.
			@\set_time_limit( 0 );
		}
		RestoreEngine::set_initial_restore_status( $job_id );

		if ( ! \headers_sent() ) {
			\status_header( 200 );
			\header( 'Content-Type: application/json; charset=utf-8' );
		}

		$ob_level_before = \ob_get_level();
		while ( \ob_get_level() > $ob_level_before ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Buffer may be uncleanable in test/CLI env.
			if ( ! @\ob_end_clean() ) {
				break;
			}
		}
		$status_url = RestoreEngine::get_restore_status_url( $job_id );
		$data       = [ 'job_id' => $job_id ];
		if ( \in_array( 'database', $components, true ) ) {
			$token                                = \bin2hex( \random_bytes( 32 ) );
			$source_options['continuation_token'] = $token;
			$data['continuation_token']           = $token;
		}
		if ( '' !== $status_url ) {
			$data['status_url'] = $status_url;
		}
		// $response is wp_json_encode() output — a JSON-encoded string, XSS-safe.
		$response = \wp_json_encode( [ 'success' => true, 'data' => $data ] );
		if ( ! \headers_sent() ) {
			\header( 'Content-Length: ' . \strlen( $response ), true );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $response is wp_json_encode() output; see comment above.
		echo $response;
		$this->close_connection();

		$this->run_restore_engine_safely( $job_id, $components, $source_options, $job_override );
	}

	/**
	 * Advance a database restore using the secret issued at the authenticated start.
	 *
	 * The restore can replace both the admin session and the user who started it.
	 */
	public function handle_continue_database_restore(): void {
		$job   = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		$token = \sanitize_text_field( \wp_unslash( $_POST['continuation_token'] ?? '' ) );
		if ( '' !== $job && $this->create_restore_engine()->continue_database_restore( $job, $token ) ) {
			$this->send_success( RestoreEngine::get_restore_status( $job ) );
			return;
		}
		$this->send_error( \__( 'No active database restore was found.', 'backupridge' ), 404 );
	}

	/**
	 * Run RestoreEngine and provide a safety-net for the failed-status write.
	 *
	 * Fires `backupridge_restore_completed` on a clean finish -- this is the only
	 * call path a user-initiated restore takes (including a #783 pre-update-snapshot
	 * rollback the user clicked), so it doubles as the "user-initiated" signal
	 * {@see \BackupRidge\Core\RestoreSuccessTracker} needs for #1336's second
	 * review-request trigger. The automatic self-healing rollback (#1010/#1011)
	 * calls `RestoreOrchestrator::start_restore()` directly and never reaches here.
	 *
	 * @since 1.24.0
	 *
	 * @param string                    $job_id         Job ID.
	 * @param array<int, string>        $components     Components to restore.
	 * @param array<string, mixed>      $source_options Source options.
	 * @param array<string, mixed>|null $job_override   Optional in-memory job.
	 *
	 * @return void
	 */
	protected function run_restore_engine_safely(
		string $job_id,
		array $components,
		array $source_options,
		?array $job_override
	): void {
		\BackupRidge\Restore\RestoreOrchestrator::run_safely(
			$this->create_restore_engine(),
			$job_id,
			$components,
			$source_options,
			$job_override
		);

		$status = RestoreEngine::get_restore_status( $job_id );
		if ( 'complete' === ( $status['phase'] ?? '' ) ) {
			\do_action( 'backupridge_restore_completed', $job_id );
		}
	}

	/**
	 * Handle get_restore_status AJAX request.
	 *
	 *
	 * @return void
	 */
	public function handle_get_restore_status(): void {
		\backupridge_verify_ajax_request();

		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? $_GET['job_id'] ?? '' ) );

		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$status = RestoreEngine::get_restore_status( $job_id );
		if ( empty( $status ) || ! isset( $status['phase'] ) ) {
			$status = [
				'phase'    => 'pending',
				'message'  => \__( 'Waiting for restore to start...', 'backupridge' ),
				'progress' => 0,
			];
		}
		$this->send_success( $status );
	}

	/**
	 * Handle check_restore_availability AJAX request.
	 *
	 * Returns which sources have the backup archives available for restore (REST-F-002).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_check_restore_availability(): void {
		\backupridge_verify_ajax_request();

		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? $_GET['job_id'] ?? '' ) );

		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$job = $this->task_manager->get_job( $job_id );
		if ( ! $job ) {
			$this->send_error( \__( 'Job not found.', 'backupridge' ), 404 );
			return;
		}

		$restore_job_status = $job['status'] ?? '';
		if ( 'complete' !== $restore_job_status && 'complete_with_warnings' !== $restore_job_status ) {
			$this->send_error( \__( 'Backup is not complete.', 'backupridge' ), 400 );
			return;
		}

		$settings             = $this->settings_manager->get_all();
		$configured_providers = isset( $settings['storage_providers'] ) && is_array( $settings['storage_providers'] ) ? $settings['storage_providers'] : [];
		if ( ! empty( $job['remote_destinations'] ) && in_array( 'local', $job['remote_destinations'], true ) && ! isset( $configured_providers['local'] ) ) {
			$configured_providers['local'] = [
				'id'      => 'local',
				'name'    => \__( 'Local Storage', 'backupridge' ),
				'type'    => 'local',
				'enabled' => true,
			];
		}

		$checker = new ArchiveAvailability();
		$result  = $checker->check( $job, $configured_providers );

		$remote_sources = [];
		foreach ( $result->remote_available as $provider_id => $available ) {
			$config           = $configured_providers[ $provider_id ] ?? null;
			$name             = ( $config['name'] ?? $provider_id );
			$type             = ( $config['type'] ?? 'unknown' );
			$remote_sources[] = [
				'provider_id' => $provider_id,
				'name'        => is_string( $name ) ? $name : $provider_id,
				'type'        => is_string( $type ) ? $type : 'unknown',
				'available'   => $available,
			];
		}

		$missing_basenames = array_map( 'basename', $result->missing_local_paths );

		$this->send_success(
			[
				'local_available'      => $result->local_available,
				'local_partial'        => $result->local_partial,
				'missing_local_paths'  => $missing_basenames,
				'remote_sources'       => $remote_sources,
				'upload_allowed'       => false,
				'any_source_available' => $result->any_source_available,
				'is_incremental'       => \BackupRidge\Core\TaskManager::is_differential_job( $job ),
				'incremental_chain'    => $this->build_incremental_chain_summary( $job ),
				'encrypted'            => EncryptedArchiveGuard::is_encrypted_job( $job ),
				'encrypted_blocked'    => EncryptedArchiveGuard::should_refuse( $job ),
				'encrypted_message'    => EncryptedArchiveGuard::should_refuse( $job ) ? EncryptedArchiveGuard::refusal_message() : '',
				'key_export_url'       => EncryptedArchiveGuard::should_refuse( $job ) ? \wp_nonce_url( \admin_url( 'admin-ajax.php?action=backupridge_export_encryption_key' ), 'backupridge_nonce', 'security' ) : '',
			]
		);
	}

	/**
	 * Summarise the differential restore chain for the restore modal (#339).
	 *
	 * Lets the UI show the resolved 2-archive plan (baseline + differential) before the
	 * user confirms, or surface why a differential cannot be chain-restored.
	 *
	 * @since 1.29.0
	 *
	 * @param array<string, mixed> $job Job data.
	 * @return array<string, mixed>|null Null for a full backup; otherwise a chain summary.
	 */
	private function build_incremental_chain_summary( array $job ): ?array {
		if ( ! \BackupRidge\Core\TaskManager::is_differential_job( $job ) ) {
			return null;
		}

		$baseline_id = isset( $job['incremental_baseline_id'] ) ? (string) $job['incremental_baseline_id'] : '';
		if ( '' === $baseline_id || ( $job['id'] ?? '' ) === $baseline_id ) {
			// Legacy incremental job with no resolvable baseline (#329 acknowledged restore).
			return [ 'mode' => 'legacy' ];
		}

		$baseline = $this->task_manager->get_job( $baseline_id );
		$status   = is_array( $baseline ) ? (string) ( $baseline['status'] ?? '' ) : '';
		if ( ! is_array( $baseline ) || ( 'complete' !== $status && 'complete_with_warnings' !== $status ) ) {
			return [
				'mode'        => 'baseline_missing',
				'baseline_id' => $baseline_id,
			];
		}

		$when = (int) ( $baseline['backup_start_time'] ?? $baseline['created_at'] ?? 0 );
		return [
			'mode'          => 'chain',
			'baseline_id'   => $baseline_id,
			'baseline_name' => isset( $baseline['backup_name'] ) ? (string) $baseline['backup_name'] : $baseline_id,
			'baseline_date' => $when > 0 && function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i', $when ) : '',
		];
	}

	/**
	 * Handle upload_restore_archive AJAX request.
	 *
	 * Accepts a ZIP file upload for restore-from-file.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_upload_restore_archive(): void {
		\backupridge_verify_ajax_request();

		$job_id = \sanitize_text_field( \wp_unslash( $_POST['job_id'] ?? '' ) );
		if ( empty( $job_id ) ) {
			$this->send_error( \__( 'Missing job_id parameter.', 'backupridge' ), 400 );
			return;
		}

		$file_key = 'restore_archive';
		if ( empty( $_FILES[ $file_key ] ) || ! is_array( $_FILES[ $file_key ] ) ) {
			$this->send_error( \__( 'No file uploaded. Use the field name restore_archive.', 'backupridge' ), 400 );
			return;
		}

		$backupridge_dir = \function_exists( 'wp_upload_dir' ) ? ( \wp_upload_dir()['basedir'] ?? '' ) . '/backupridge' : '';
		if ( '' === $backupridge_dir || ! is_dir( $backupridge_dir ) ) {
			$this->send_error( \__( 'Upload directory not available.', 'backupridge' ), 500 );
			return;
		}

		try {
			$handler = new UploadedArchiveHandler( $backupridge_dir );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by handler (tmp file, type, size).
			$path = $handler->handle_upload( $_FILES[ $file_key ], $job_id );
			$this->send_success( [ 'path' => $path ] );
		} catch ( \RuntimeException $e ) {
			$this->send_error( $e->getMessage(), 400 );
		}
	}

	/**
	 * Handle search_replace AJAX request (REST-F-004).
	 *
	 * Runs URL search-and-replace for migration.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_search_replace(): void {
		\backupridge_verify_ajax_request();

		$old_url = \sanitize_text_field( \wp_unslash( $_POST['old_url'] ?? '' ) );
		$new_url = \sanitize_text_field( \wp_unslash( $_POST['new_url'] ?? '' ) );

		if ( '' === $old_url || '' === $new_url ) {
			$this->send_error( \__( 'Both old_url and new_url are required.', 'backupridge' ), 400 );
			return;
		}

		$old_url = \untrailingslashit( $old_url );
		$new_url = \untrailingslashit( $new_url );
		if ( $old_url === $new_url ) {
			$this->send_success( [ 'tables_processed' => 0, 'replacements' => 0, 'message' => \__( 'URLs are identical; no replacement needed.', 'backupridge' ) ] );
			return;
		}

		$search_replace = new SearchReplace();
		$result         = $search_replace->run( $old_url, $new_url );
		// Also rewrite plugin (custom) tables (#322), matching the parity the
		// automatic restore-time replace already has (RestoreEngine::maybe_run_search_replace()).
		$plugin_result = $search_replace->run_plugin_tables( $old_url, $new_url );

		$total_replacements = $result['replacements'] + $plugin_result['replacements'];

		$this->send_success(
			[
				'tables_processed'    => $result['tables_processed'] + $plugin_result['tables_processed'],
				'replacements'        => $total_replacements,
				'core_replacements'   => $result['replacements'],
				'plugin_replacements' => $plugin_result['replacements'],
				'message'             => \sprintf(
					/* translators: %d: number of replacements */
					\__( 'Search and replace completed: %d replacements.', 'backupridge' ),
					$total_replacements
				),
			]
		);
	}

	/**
	 * Returns database table names for table exclusions (read-only SHOW TABLES).
	 *
	 * @since 1.22.0
	 *
	 * @return void
	 */
	public function handle_list_db_tables(): void {
		\backupridge_verify_ajax_request();

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only schema list for admin exclusions helper.
		$tables = $wpdb->get_col( 'SHOW TABLES' );

		if ( ! \is_array( $tables ) ) {
			$this->send_error( \__( 'Could not read database tables.', 'backupridge' ), 500 );
			return;
		}

		$tables = \array_values(
			\array_filter(
				\array_map( 'strval', $tables ),
				static function ( string $t ): bool {
					return '' !== $t;
				}
			)
		);
		\natcasesort( $tables );
		$tables      = \array_values( $tables );
		$table_count = \count( $tables );
		if ( $table_count > 2000 ) {
			$tables = \array_slice( $tables, 0, 2000 );
		}

		$this->send_success(
			[
				'tables'       => $tables,
				'total_tables' => $table_count,
			]
		);
	}
}
