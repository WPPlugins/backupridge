<?php
/**
 * Storage Manager
 *
 * Orchestrates storage provider operations: upload to multiple destinations,
 * connection testing, retention enforcement, and provider instantiation.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\ResumptionRequiredException;
use BackupRidge\Utils\Security;
use BackupRidge\Storage\Providers\LocalProvider;
use BackupRidge\Storage\Providers\FtpProvider;
use BackupRidge\Storage\Providers\SftpProvider;
use BackupRidge\Storage\Providers\S3Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Class StorageManager
 *
 * Manages provider registry, upload orchestration, retention enforcement,
 * and connection testing.
 *
 * @since 1.0.0
 */
class StorageManager {

	/**
	 * Chunked uploader instance.
	 *
	 * @since 1.0.0
	 * @var ChunkedUploader
	 */
	private ChunkedUploader $uploader;

	/**
	 * Security utility for credential encryption/decryption.
	 *
	 * @since 1.0.0
	 * @var Security
	 */
	private Security $security;

	/**
	 * Provider type to class map.
	 *
	 * @since 1.0.0
	 * @var array<string, class-string<AbstractProvider>>
	 */
	private const PROVIDER_MAP = [
		'local' => LocalProvider::class,
		'ftp'   => FtpProvider::class,
		'sftp'  => SftpProvider::class,
		's3'    => S3Provider::class,
		'r2'    => S3Provider::class,
	];

	/**
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const PREMIUM_CLOUD_PROVIDER_TYPES = [ 'gdrive', 'dropbox', 'onedrive', 'b2' ];

	/**
	 * OAuth2 cloud provider types (authorization via Connect button, not manual refresh token).
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	public const OAUTH_PROVIDER_TYPES = [ 'gdrive', 'dropbox', 'onedrive' ];

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param ChunkedUploader $uploader Chunked uploader instance.
	 * @param Security        $security Security utility.
	 */
	public function __construct( ChunkedUploader $uploader, Security $security ) {
		$this->uploader = $uploader;
		$this->security = $security;
	}

	/**
	 * Upload all archives for a job to all configured remote destinations.
	 *
	 * If one destination fails, the others SHALL still be attempted (STOR-F-005).
	 * Returns a result array per provider.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job              Job data array.
	 * @param callable|null        $abort_check      Optional. Callable(): bool; when true, chunked upload aborts and throws BackupAbortedException.
	 * @param callable|null        $resumption_check Optional. Callable(): bool; when true, the execution slice deadline has been reached and upload must yield.
	 * @return array<string, array{success: bool, message: string, remote_paths: array<int, string>}> Results per provider ID (remote_paths for restore-from-remote).
	 *
	 * @throws ResumptionRequiredException When a provider upload is interrupted by a time-limit resumption (caller must reschedule).
	 * @throws BackupAbortedException When a provider upload is interrupted by an abort request.
	 */
	public function upload_all( array $job, ?callable $abort_check = null, ?callable $resumption_check = null ): array {
		$providers = $this->get_configured_providers();
		$results   = [];

		$destinations = $job['remote_destinations'] ?? [];

		if ( \function_exists( 'backupridge_debug_log' ) ) {
			\backupridge_debug_log(
				\sprintf(
					'StorageManager upload_all: job=%s destinations=[%s] archives=[%s]',
					$job['id'],
					\implode( ', ', $destinations ),
					\implode( ', ', \array_map( 'basename', $job['archives'] ?? [] ) )
				)
			);
		}

		// Keys of completed_*/failed_* entries to remove from upload_state at the end of a clean
		// run. We keep them live throughout so resumptions can skip providers that have already
		// finished or exhausted their retries — preventing an unreachable provider from consuming
		// every resumption slice and looping the job forever (fixes upload resumption deadlock).
		$completed_keys_to_clear = [];
		$loop_completed_cleanly  = false;

		try {
			foreach ( $destinations as $provider_id ) {
				// Yield before starting a new provider when the slice budget is already spent.
				// Without this check, a resumed segment that arrives mid-slice immediately starts
				// uploading and cannot make progress before timing out again.
				if ( null !== $resumption_check && $resumption_check() ) {
					throw new ResumptionRequiredException( 'Yielding slice before next provider.' );
				}

				$config = $providers[ $provider_id ] ?? null;

				// Built-in "local" destination: use synthetic config when not in storage_providers (e.g. Dashboard "Local Storage" checkbox).
				if ( null === $config && 'local' === $provider_id ) {
					$config = [
						'type'         => 'local',
						'enabled'      => true,
						'config'       => [ 'backup_dir' => \backupridge_get_default_local_backup_path() ],
						'remote_path'  => '/backups',
					];
				}

				if ( ! $config ) {
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => \__( 'Provider not found.', 'backupridge' ),
						'remote_paths' => [],
					];
					continue;
				}

				if ( ! ( $config['enabled'] ?? true ) ) {
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => \__( 'Provider is disabled.', 'backupridge' ),
						'remote_paths' => [],
					];
					continue;
				}

				// Skip provider if all its archives were already uploaded in a previous segment
				// (completed_* key is kept alive until the end of a clean upload_all run).
				$upload_state  = \get_option( 'backupridge_upload_state_' . $job['id'], [] );
				$completed_key = 'completed_' . $provider_id;
				if ( isset( $upload_state[ $completed_key ] ) ) {
					$already_done = (array) $upload_state[ $completed_key ];
					$all_archives = $job['archives'] ?? [];
					$pending      = array_filter(
						$all_archives,
						static function ( string $p ) use ( $already_done ): bool {
							return ! in_array( $p, $already_done, true );
						}
					);
					if ( empty( $pending ) ) {
						// All archives already uploaded; collect remote_paths and continue.
						$provider_config = $this->instantiate_provider( $config );
						$remote_paths    = [];
						foreach ( $all_archives as $archive_path ) {
							$remote_paths[] = $provider_config->get_remote_path( basename( $archive_path ) );
						}
						$results[ $provider_id ]   = [
							'success'      => true,
							'message'      => \__( 'Upload complete.', 'backupridge' ),
							'remote_paths' => $remote_paths,
						];
						$completed_keys_to_clear[] = $completed_key;
						\do_action( 'backupridge_upload_provider_skipped', $provider_id, $job );
						continue;
					}
				}

				// Skip a provider that already exhausted all its retries earlier in this job.
				// Its terminal failure is recorded so subsequent resumption segments do not
				// retry it from scratch — otherwise a permanently-unreachable provider (bad
				// credentials, deterministic API error) consumes the whole slice every segment
				// and the job loops indefinitely without ever finalizing.
				$failed_key = 'failed_' . $provider_id;
				if ( isset( $upload_state[ $failed_key ] ) ) {
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => (string) $upload_state[ $failed_key ],
						'remote_paths' => [],
					];
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager upload_all: provider %s skipping (already failed this job): %s',
								$provider_id,
								(string) $upload_state[ $failed_key ]
							)
						);
					}
					continue;
				}

				$p_settings     = \get_option( 'backupridge_settings', [] );
				$p_max_retries  = (int) ( $p_settings['provider_upload_max_retries'] ?? 2 );
				$p_retry_delay  = (int) ( $p_settings['provider_upload_retry_delay'] ?? 5 );
				$last_exception = null;
				$succeeded      = false;
				$last_provider  = null;

				// A provider processed in a later segment may be a fresh start (first time
				// reached) or a resume of a partial multipart upload. Flag which so the log
				// says "Resuming" rather than implying a restart (#273).
				$resuming = $this->provider_started_before( $job['id'], $provider_id, $upload_state );
				\do_action( 'backupridge_upload_provider_start', $provider_id, $config['type'] ?? '', $job, $resuming );

				// Instantiate once outside the retry loop. Provider-config errors (unknown type,
				// decryption failure) are not transient — retrying with sleep would waste the
				try {
					$last_provider = $this->instantiate_provider( $config );
				} catch ( \Throwable $e ) {
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager upload_all: provider %s (%s) instantiation failed — %s',
								$provider_id,
								$config['type'] ?? 'unknown',
								$e->getMessage()
							)
						);
					}
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => $e->getMessage(),
						'remote_paths' => [],
					];
					$this->mark_provider_status( $provider_id, 'unavailable' );
					\do_action( 'backupridge_upload_provider_failed', $provider_id, $e, $job );
					continue;
				}

				for ( $attempt = 0; $attempt <= $p_max_retries; $attempt++ ) {
					if ( $attempt > 0 ) {
						\do_action( 'backupridge_provider_upload_retry', $provider_id, $attempt, $last_exception, $job );
						// Yield before sleeping when the slice is already spent. This prevents
						// the retry delay from consuming the remaining budget and allows the next
						// segment to restart the provider cleanly instead of sleeping past the limit.
						if ( null !== $resumption_check && $resumption_check() ) {
							throw new ResumptionRequiredException( 'Yielding slice before provider retry sleep.' );
						}
						if ( $p_retry_delay > 0 ) {
							\sleep( $p_retry_delay );
						}
						// Reset upload state for this provider on retry. Also abort any in-flight
						// multipart upload from the previous attempt to avoid orphaned parts on S3/R2.
						$retry_state = \get_option( 'backupridge_upload_state_' . $job['id'], [] );
						if ( $last_provider instanceof \BackupRidge\Contracts\MultipartUploadInterface ) {
							foreach ( (array) ( $job['archives'] ?? [] ) as $arch_path ) {
								$remote_key = $last_provider->get_remote_path( \basename( (string) $arch_path ) );
								// Must match ChunkedUploader's destination-scoped checkpoint key.
								$cp_key = 'upload_' . \md5( $provider_id . '|' . $remote_key );
								if ( isset( $retry_state[ $cp_key ] ) ) {
									$entry = $retry_state[ $cp_key ];
									if ( \is_array( $entry ) && isset( $entry['upload_id'] ) && \is_string( $entry['upload_id'] ) ) {
										try {
											$last_provider->abort_multipart_upload( $remote_key, $entry['upload_id'] );
										} catch ( \Throwable $abort_ex ) {
											if ( \function_exists( 'backupridge_debug_log' ) ) {
												\backupridge_debug_log(
													\sprintf(
														'StorageManager upload_all: provider %s abort multipart failed: %s',
														$provider_id,
														$abort_ex->getMessage()
													)
												);
											}
										}
									}
									unset( $retry_state[ $cp_key ] );
								}
							}
						}
						unset( $retry_state[ $completed_key ] );
						if ( empty( $retry_state ) ) {
							\delete_option( 'backupridge_upload_state_' . $job['id'] );
						} else {
							OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job['id'], $retry_state, false );
						}
					}

					try {
						$provider = $last_provider;

						$upload_state  = \get_option( 'backupridge_upload_state_' . $job['id'], [] );
						$completed_set = $upload_state[ $completed_key ] ?? [];

						$remote_paths = [];
						foreach ( $job['archives'] ?? [] as $archive_path ) {
							$remote         = $provider->get_remote_path( basename( $archive_path ) );
							$remote_paths[] = $remote;

							if ( in_array( $archive_path, $completed_set, true ) ) {
								if ( \function_exists( 'backupridge_debug_log' ) ) {
									\backupridge_debug_log(
										\sprintf(
											'StorageManager upload_all: provider %s skipping already-uploaded %s',
											$provider_id,
											basename( $archive_path )
										)
									);
								}
								continue;
							}

							if ( \function_exists( 'backupridge_debug_log' ) ) {
								\backupridge_debug_log(
									\sprintf(
										'StorageManager upload_all: provider %s attempt %d uploading %s (%s bytes) → %s',
										$provider_id,
										$attempt,
										basename( $archive_path ),
										\file_exists( $archive_path ) ? (string) \filesize( $archive_path ) : 'missing',
										$remote
									)
								);
							}

							$this->uploader->upload( $job['id'], $archive_path, $remote, $provider, $abort_check, $provider_id );

							$completed_set[]                = $archive_path;
							$upload_state[ $completed_key ] = $completed_set;
							OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job['id'], $upload_state, false );

							if ( \function_exists( 'backupridge_debug_log' ) ) {
								\backupridge_debug_log(
									\sprintf(
										'StorageManager upload_all: provider %s uploaded %s OK',
										$provider_id,
										basename( $archive_path )
									)
								);
							}
						}

						// Upload succeeded: record result and mark for deferred checkpoint cleanup
						// BEFORE housekeeping so exceptions there cannot corrupt the provider result
						// or cause the next resumption to re-upload (fixes #230, #233).
						$results[ $provider_id ]   = [
							'success'      => true,
							'message'      => \__( 'Upload complete.', 'backupridge' ),
							'remote_paths' => $remote_paths,
						];
						$completed_keys_to_clear[] = $completed_key;
						$succeeded                 = true;
						if ( \function_exists( 'backupridge_debug_log' ) ) {
							\backupridge_debug_log(
								\sprintf(
									'StorageManager upload_all: provider %s all archives done',
									$provider_id
								)
							);
						}
						break;
					} catch ( ResumptionRequiredException | BackupAbortedException $e ) {
						throw $e;
					} catch ( \Throwable $e ) {
						if ( \function_exists( 'backupridge_debug_log' ) ) {
							\backupridge_debug_log(
								\sprintf(
									'StorageManager upload_all: provider %s attempt %d threw %s: %s',
									$provider_id,
									$attempt,
									\get_class( $e ),
									$e->getMessage()
								)
							);
						}
						$last_exception = $e;
					}
				}

				if ( ! $succeeded ) {
					$failure_message         = $last_exception ? $last_exception->getMessage() : \__( 'Unknown error.', 'backupridge' );
					$results[ $provider_id ] = [
						'success'      => false,
						'message'      => $failure_message,
						'remote_paths' => [],
					];
					// Record the terminal failure so later resumption segments skip this provider
					// instead of retrying it from scratch and re-consuming the slice (see skip check
					// above). The failed_* key lives in the per-job upload_state and is cleared with
					// the rest of the state when the job leaves the upload phase.
					$fail_state                = \get_option( 'backupridge_upload_state_' . $job['id'], [] );
					$fail_state[ $failed_key ] = $failure_message;
					OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job['id'], $fail_state, false );
					$this->mark_provider_status( $provider_id, 'unavailable' );
					\do_action( 'backupridge_upload_provider_failed', $provider_id, $last_exception, $job );
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager upload_all: provider %s FAILED after %d attempts: %s',
								$provider_id,
								$p_max_retries + 1,
								$last_exception ? $last_exception->getMessage() : 'unknown'
							)
						);
					}
					continue;
				}

				$this->mark_provider_status( $provider_id, 'available' );

				// Post-upload housekeeping: retention enforcement and job-history cleanup.
				// Isolated in its own try/catch so a slow or failed list_files() API call
				// (e.g. a hung OAuth provider) or a DB write failure cannot propagate into
				// the upload loop and block remaining destinations (fixes #232, #230).
				try {
					$settings        = \get_option( 'backupridge_settings', [] );
					$retention_count = (int) ( $settings['retention_count'] ?? 3 );
					$trusted_stems   = $this->get_complete_job_stems();
					$protected_stems = $this->get_protected_baseline_stems();
					if ( null !== $last_provider ) {
						$this->enforce_retention( $last_provider, $retention_count, $trusted_stems, $protected_stems );
					}
					\do_action( 'backupridge_retention_enforced' );

					$scheduler = \BackupRidge\Core\Plugin::get_scheduler();
					if ( null !== $scheduler ) {
						$scheduler->cleanup_old_backups();
					}
				} catch ( \Throwable $e ) {
					// Housekeeping failure is non-fatal. Log via action so admin notices can surface it.
					\do_action( 'backupridge_retention_error', $e->getMessage() );
				}
			}
			$loop_completed_cleanly = true;
		} finally {
			// Clean up completed_*/failed_* keys only when the loop exits without an unhandled
			// exception. If ResumptionRequiredException or BackupAbortedException escapes, the
			// keys remain so the next segment can skip providers that already finished or failed
			// (fixes #228 Fix 2 and the upload resumption deadlock).
			if ( $loop_completed_cleanly ) {
				$final_state = \get_option( 'backupridge_upload_state_' . $job['id'], [] );
				foreach ( $completed_keys_to_clear as $key ) {
					unset( $final_state[ $key ] );
				}
				foreach ( array_keys( $final_state ) as $key ) {
					// Drop failed_* (terminal failures) and started_* (resume-vs-start markers,
					// #273) on a clean run so a re-run begins fresh.
					if ( is_string( $key ) && ( str_starts_with( $key, 'failed_' ) || str_starts_with( $key, 'started_' ) ) ) {
						unset( $final_state[ $key ] );
					}
				}
				if ( empty( $final_state ) ) {
					\delete_option( 'backupridge_upload_state_' . $job['id'] );
				} else {
					OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job['id'], $final_state, false );
				}
			}
		}

		return $results;
	}

	/**
	 * Test a provider connection by performing a full test sequence.
	 *
	 * Follows STOR-F-004:
	 * 1. Call test_connection()
	 * 2. Upload a small test file
	 * 3. List files to verify
	 * 4. Delete the test file
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config Provider configuration.
	 * @return array{success: bool, message: string} Test result.
	 */
	public function test_provider_connection( array $config ): array {
		try {
			$provider = $this->instantiate_provider( $config );

			// Step 1: Basic connection test.
			if ( ! $provider->test_connection() ) {
				$message = \__( 'Connection failed. Please check your credentials and settings.', 'backupridge' );
				if ( 's3' === ( $config['type'] ?? '' ) || 'r2' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For S3-compatible storage, use a dedicated backup bucket and IAM that allows s3:ListBucket on the bucket and s3:PutObject on arn:aws:s3:::bucket/* so Remote path can be changed without updating IAM. BackupRidge creates the remote folder automatically.',
						'backupridge'
					);
				}
				return [
					'success' => false,
					'message' => $message,
				];
			}

			// Step 2: Upload a test file.
			$test_content  = 'BackupRidge connection test: ' . gmdate( 'Y-m-d H:i:s' );
			$test_filename = 'backupridge-connection-test-' . md5( (string) time() ) . '.txt';
			$temp_file     = sys_get_temp_dir() . '/' . $test_filename;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file for test.
			file_put_contents( $temp_file, $test_content );

			$uploaded = $provider->upload_file( $temp_file, $test_filename );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up temp file.
			@unlink( $temp_file );

			if ( ! $uploaded ) {
				$message = \__( 'Connection succeeded but file upload test failed.', 'backupridge' );
				if ( 'gdrive' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For Google Drive, enable the Google Drive API for the same Google Cloud project as your OAuth client (APIs & Services → Library → Google Drive API → Enable), then wait a few minutes and test again.',
						'backupridge'
					);
				}
				if ( 'dropbox' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For Dropbox, open your app in the Dropbox Developer Console → Permissions: enable files.content.write, files.content.read, files.metadata.read, and files.metadata.write, click Submit, then Connect with Dropbox again.',
						'backupridge'
					);
				}
				if ( 'b2' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For Backblaze B2, use the Bucket ID (not the bucket name), an application key with write access to that bucket, and confirm the bucket is not read-only.',
						'backupridge'
					);
				}
				if ( 's3' === ( $config['type'] ?? '' ) || 'r2' === ( $config['type'] ?? '' ) ) {
					$message .= ' ' . \__(
						'For S3-compatible storage, check bucket name, region, and IAM (s3:PutObject on bucket objects). BackupRidge creates the Remote path folder on test and upload. Leave custom endpoint empty for AWS.',
						'backupridge'
					);
				}
				return [
					'success' => false,
					'message' => $message,
				];
			}

			// Step 3: Verify by listing.
			$files      = $provider->list_files();
			$found_test = false;
			foreach ( $files as $file ) {
				$name = $file['name'] ?? '';
				$key  = $file['key'] ?? $name;
				if ( $name === $test_filename || $key === $test_filename || str_ends_with( (string) $key, $test_filename ) ) {
					$found_test = true;
					break;
				}
			}

			// Step 4: Delete test file.
			$provider->delete_file( $test_filename );

			if ( ! $found_test ) {
				$list_empty = 0 === count( $files );
				$message    = $list_empty
					? \__( 'Upload succeeded but file listing returned no objects. For S3/MinIO, ensure the bucket policy or IAM user allows s3:ListBucket (list objects) on the bucket or prefix, not only s3:PutObject.', 'backupridge' )
					: \__( 'Upload succeeded but file listing verification failed. The uploaded test file was not found in the listing (path or prefix may differ).', 'backupridge' );
				return [
					'success' => false,
					'message' => $message,
				];
			}

			return [
				'success' => true,
				'message' => \__( 'Connection test passed successfully.', 'backupridge' ),
			];

		} catch ( \Throwable $e ) {
			return [
				'success' => false,
				'message' => $e->getMessage(),
			];
		}
	}

	/**
	 * Get all configured storage providers from settings.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>> Provider configs indexed by ID.
	 */
	public function get_configured_providers(): array {
		$settings = \get_option( 'backupridge_settings', [] );
		return $settings['storage_providers'] ?? [];
	}

	/**
	 * Create a provider instance from configuration.
	 *
	 * Decrypts sensitive credential fields before instantiation.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config Provider configuration.
	 * @return AbstractProvider Provider instance.
	 *
	 * @throws \RuntimeException If provider type is unknown.
	 */
	public function instantiate_provider( array $config ): AbstractProvider {
		$type = $config['type'] ?? '';

		$map   = self::get_provider_map();
		$class = $map[ $type ] ?? null;
		if ( ! $class ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
			throw new \RuntimeException(
				sprintf( 'Unknown storage provider type: %s', $type )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Decrypt sensitive fields in the nested config.
		$provider_config = $config['config'] ?? [];
		$decrypted       = $this->security->decrypt_provider_config( $provider_config );

		// Merge top-level config with decrypted nested config.
		$remote_path_default = \backupridge_default_storage_remote_path( $type );
		$merged              = array_merge(
			$decrypted,
			[
				'remote_path' => \backupridge_normalize_storage_remote_path(
					(string) ( $config['remote_path'] ?? $remote_path_default ),
					$remote_path_default
				),
			]
		);

		// Local provider requires backup_dir; use default path when empty.
		if ( 'local' === $type && ( ! isset( $merged['backup_dir'] ) || '' === (string) $merged['backup_dir'] ) ) {
			$merged['backup_dir'] = \backupridge_get_default_local_backup_path();
		}

		return new $class( $merged );
	}

	/**
	 * Enforce retention policy on a remote storage provider.
	 *
	 * Lists existing backups and deletes the oldest exceeding retention_count.
	 *
	 * Only file groups whose stem appears in $trusted_stems count toward the retention
	 * limit and are eligible for deletion. Groups whose stem is not in $trusted_stems are
	 * treated as orphans (failed-job leftovers, manual imports, partial transfers, etc.):
	 * they are skipped — neither counted nor deleted — and surfaced via the
	 * `backupridge_retention_orphan_files` action so admins can review them.
	 *
	 * Passing null for $trusted_stems preserves the pre-1.24 behavior (every group counts).
	 *
	 * $protected_stems (see {@see \BackupRidge\Core\TaskManager::get_protected_baseline_stems()})
	 * are full-backup baselines that a surviving incremental job still depends on; they are
	 * excluded from deletion even when they fall among the oldest groups. This can leave more
	 * than $retention_count groups retained — correct, since pruning the baseline would make
	 * every dependent incremental unrestorable (#328).
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param AbstractProvider        $provider        Storage provider.
	 * @param int                     $retention_count Number of backups to retain.
	 * @param array<int, string>|null $trusted_stems   Optional. Stems (without part suffix) that belong
	 *                                                 to completed backup jobs. When provided, only
	 *                                                 matching groups participate in retention.
	 * @param array<int, string>|null $protected_stems Optional. Baseline stems to never delete.
	 */
	public function enforce_retention( AbstractProvider $provider, int $retention_count, ?array $trusted_stems = null, ?array $protected_stems = null ): void {
		if ( $retention_count <= 0 ) {
			return;
		}

		try {
			$files = $provider->list_files();

			$groups = $this->group_files_for_retention( $files );

			$trusted_groups = [];
			$orphan_groups  = [];
			if ( null === $trusted_stems ) {
				$trusted_groups = $groups;
			} else {
				$trusted_lookup = array_fill_keys( array_map( 'strval', $trusted_stems ), true );
				foreach ( $groups as $group ) {
					$key = (string) $group['key'];
					if ( '' !== $key && isset( $trusted_lookup[ $key ] ) ) {
						$trusted_groups[] = $group;
					} else {
						$orphan_groups[] = $group;
					}
				}
			}

			if ( ! empty( $orphan_groups ) ) {
				// Surface orphan files so the user can decide what to do. No deletion here.
				\do_action( 'backupridge_retention_orphan_files', $orphan_groups, $provider );
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					$orphan_keys = array_map(
						static function ( array $g ): string {
							return (string) $g['key'];
						},
						$orphan_groups
					);
					\backupridge_debug_log(
						\sprintf(
							'Retention: %d orphan archive group(s) skipped (no matching complete job): %s',
							count( $orphan_groups ),
							\implode( ', ', $orphan_keys )
						)
					);
				}
			}

			if ( count( $trusted_groups ) <= $retention_count ) {
				return;
			}

			// Sort by modified time (oldest first).
			usort(
				$trusted_groups,
				static function ( array $a, array $b ): int {
					return ( $a['modified'] ) <=> ( $b['modified'] );
				}
			);

			$protected_lookup = null !== $protected_stems
				? array_fill_keys( array_map( 'strval', $protected_stems ), true )
				: [];

			$to_delete = count( $trusted_groups ) - $retention_count;
			for ( $i = 0; $i < $to_delete; ++$i ) {
				$group = $trusted_groups[ $i ];
				if ( isset( $protected_lookup[ (string) $group['key'] ] ) ) {
					\do_action( 'backupridge_retention_baseline_protected', $group, $provider );
					continue;
				}
				$ids = $group['ids'];
				foreach ( $ids as $id ) {
					if ( is_string( $id ) && '' !== $id ) {
						$provider->delete_file( $id );
					}
				}
			}
		} catch ( \Throwable $e ) {
			// Retention failure is non-fatal; log but continue.
			\do_action( 'backupridge_retention_error', $e->getMessage() );
		}
	}

	/**
	 * Collect baseline stems that a surviving incremental job still depends on.
	 *
	 * Delegates to {@see \BackupRidge\Core\TaskManager::get_protected_baseline_stems()} so
	 * retention (here and in {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()}) never
	 * prunes a full-backup archive out from under a dependent incremental (#328).
	 *
	 * @since 1.29.0
	 *
	 * @return array<int, string> Protected baseline stems. Empty when TaskManager is unavailable.
	 */
	private function get_protected_baseline_stems(): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			return $task_manager->get_protected_baseline_stems();
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * Collect backup_name_stem values for every complete job currently tracked.
	 *
	 * Used by retention enforcement to distinguish trusted archives (belong to a complete
	 * job) from orphans (failed/aborted leftovers, manual imports, etc.).
	 *
	 * @since 1.24.0
	 *
	 * @return array<int, string> Stems for jobs whose status is 'complete'. Empty when TaskManager is unavailable.
	 */
	private function get_complete_job_stems(): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$result       = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return [];
		}

		$jobs  = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$stems = [];
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$j_status = $job['status'] ?? '';
			if ( 'complete' !== $j_status && 'complete_with_warnings' !== $j_status ) {
				continue;
			}
			$stem = '';
			if ( ! empty( $job['backup_name_stem'] ) && is_string( $job['backup_name_stem'] ) ) {
				$stem = $job['backup_name_stem'];
			} elseif ( ! empty( $job['backup_name'] ) && is_string( $job['backup_name'] ) ) {
				$stem = $job['backup_name'];
			}
			if ( '' !== $stem ) {
				$stems[] = $stem;
			}
		}

		return array_values( array_unique( $stems ) );
	}

	/**
	 * Group provider file listings into "backup runs" for retention decisions.
	 *
	 * Retention is defined in terms of complete backup runs (a logical backup), not
	 * individual archive parts. When a backup is split into parts (e.g. `_001.zip` …
	 * `_043.zip`), all parts share the same stem and must be retained/deleted together.
	 *
	 * Files that do not match the part naming convention are treated as single-file runs.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $files Provider list_files() results.
	 * @return array<int, array{key: string, modified: int, ids: array<int, string>}> Grouped runs.
	 */
	private function group_files_for_retention( array $files ): array {
		$groups = [];

		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}

			$id       = $this->get_provider_file_identifier( $file );
			$modified = $this->normalize_modified_time( $file['modified'] ?? 0 );

			if ( '' === $id ) {
				continue;
			}

			$run_key = $this->get_retention_run_key_from_identifier( $id );
			if ( ! isset( $groups[ $run_key ] ) ) {
				$groups[ $run_key ] = [
					'key'      => $run_key,
					'modified' => $modified,
					'ids'      => [ $id ],
				];
				continue;
			}

			$groups[ $run_key ]['ids'][] = $id;
			if ( $modified > (int) $groups[ $run_key ]['modified'] ) {
				$groups[ $run_key ]['modified'] = $modified;
			}
		}

		return array_values( $groups );
	}

	/**
	 * Get the provider identifier for a file record.
	 *
	 * Some providers return a "key" (full remote path) in addition to a name; delete_file()
	 * typically expects the same identifier that list_files() returns.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $file File info entry from list_files().
	 * @return string Identifier to pass to delete_file().
	 */
	private function get_provider_file_identifier( array $file ): string {
		$id = $file['key'] ?? ( $file['name'] ?? '' );
		return is_string( $id ) ? $id : '';
	}

	/**
	 * Normalize a provider "modified" value to a unix timestamp.
	 *
	 * Providers may return an int timestamp or an ISO 8601 string. Unknown formats map to 0.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $modified Provider modified field.
	 * @return int Unix timestamp (seconds).
	 */
	private function normalize_modified_time( $modified ): int {
		if ( is_int( $modified ) ) {
			return $modified;
		}
		if ( is_string( $modified ) ) {
			$ts = strtotime( $modified );
			return $ts ? (int) $ts : 0;
		}
		if ( is_numeric( $modified ) ) {
			return (int) $modified;
		}
		return 0;
	}

	/**
	 * Determine the retention "run key" from a provider identifier.
	 *
	 * Strips the part suffix (`_001.zip`, `_002.tar.gz`, etc.) so that all parts
	 * of the same backup are grouped together.
	 *
	 * @since 1.0.0
	 *
	 * @param string $identifier Provider identifier (may include path).
	 * @return string Run key for grouping.
	 */
	private function get_retention_run_key_from_identifier( string $identifier ): string {
		$filename = basename( $identifier );

		// Match part suffix format produced by FilenameTemplate: `${stem}_${NNN}.${ext}`.
		// Examples: mysite_20260317_183726_001.zip, mysite_20260317_183726_012.tar.gz.
		if ( preg_match( '/^(?P<stem>.+)_\d{3}\.(?P<ext>zip|tar\.gz)$/i', $filename, $m ) ) {
			return (string) $m['stem'];
		}

		// Fallback: one-file backup run; key is the filename without directory.
		return $filename;
	}

	/**
	 * Delete local archive files after successful remote upload.
	 *
	 * Only deletes if the upload_delete_local setting is enabled.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Job data with 'archives' key.
	 */
	public function delete_local_after_upload( array $job ): void {
		$settings = \get_option( 'backupridge_settings', [] );

		if ( ! ( $settings['upload_delete_local'] ?? false ) ) {
			return;
		}

		foreach ( $job['archives'] ?? [] as $archive_path ) {
			if ( file_exists( $archive_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deleting local backup archives.
				@unlink( $archive_path );
			}
		}
	}

	/**
	 * Mark a provider as started for this job and report whether it was already started
	 * — i.e. whether this segment is resuming a partial upload rather than beginning a
	 * fresh one. Used so the upload log can say "Resuming" instead of implying a restart
	 * (#273). The marker lives in the per-job upload_state, which is cleared when the
	 * upload completes, so a re-run starts fresh.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $job_id       Job ID.
	 * @param string               $provider_id  Provider ID.
	 * @param array<string, mixed> $upload_state Current upload state (by reference; the marker is added on first start).
	 * @return bool True if the provider was already started (resuming); false on first start.
	 */
	private function provider_started_before( string $job_id, string $provider_id, array &$upload_state ): bool {
		$key = 'started_' . $provider_id;
		if ( isset( $upload_state[ $key ] ) ) {
			return true;
		}
		$upload_state[ $key ] = \time();
		OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job_id, $upload_state, false );
		return false;
	}

	/**
	 * Update a provider's status in settings (e.g. available, unavailable).
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_id Provider ID.
	 * @param string $status      Status value (e.g. 'available', 'unavailable', 'not_tested').
	 * @return void
	 */
	public function mark_provider_status( string $provider_id, string $status ): void {
		$settings  = \get_option( 'backupridge_settings', [] );
		$providers = $settings['storage_providers'] ?? [];
		if ( ! isset( $providers[ $provider_id ] ) ) {
			return;
		}
		$providers[ $provider_id ]['status'] = $status;
		$settings['storage_providers']       = $providers;
		\BackupRidge\Utils\OptionPersistence::persist_with_retry( 'backupridge_settings', $settings, true );
	}

	/**
	 * Run connection tests for all configured storage providers and update their status.
	 *
	 * Scheduled to run periodically (e.g. twicedaily). Marks providers as available
	 * or unavailable based on test result.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_scheduled_connection_checks(): void {
		$providers = $this->get_configured_providers();
		foreach ( array_keys( $providers ) as $provider_id ) {
			$config = $providers[ $provider_id ];
			if ( ! ( $config['enabled'] ?? true ) ) {
				continue;
			}
			$result = $this->test_provider_connection( $config );
			$this->mark_provider_status( $provider_id, $result['success'] ? 'available' : 'unavailable' );
		}
	}

	/**
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key.
	 * @return bool True when type is gdrive, dropbox, onedrive, or b2.
	 */
	public static function is_premium_cloud_provider_type( string $provider_type ): bool {
		return \in_array( $provider_type, self::PREMIUM_CLOUD_PROVIDER_TYPES, true );
	}

	/**
	 * Whether the provider uses OAuth2 sign-in (refresh token obtained via Connect flow).
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key.
	 * @return bool True for gdrive, dropbox, or onedrive.
	 */
	public static function is_oauth_provider_type( string $provider_type ): bool {
		return \in_array( $provider_type, self::OAUTH_PROVIDER_TYPES, true );
	}

	/**
	 * Whether OAuth provider config lacks a refresh token (user has not completed Connect).
	 *
	 * @since 1.0.0
	 *
	 * @param string              $provider_type Provider type key.
	 * @param array<string,mixed> $config        Decrypted provider config.
	 * @return bool True when OAuth type and refresh_token is empty.
	 */
	public static function oauth_config_missing_authorization( string $provider_type, array $config ): bool {
		if ( ! self::is_oauth_provider_type( $provider_type ) ) {
			return false;
		}
		$refresh = isset( $config['refresh_token'] ) ? \trim( (string) $config['refresh_token'] ) : '';
		return '' === $refresh;
	}

	/**
	 * User-facing error when an OAuth provider is saved or tested before Connect.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key (gdrive, dropbox, onedrive).
	 * @return string Translated error message.
	 */
	public static function get_missing_oauth_authorization_message( string $provider_type ): string {
		$connect_labels = [
			'gdrive'   => \__( 'Google', 'backupridge' ),
			'dropbox'  => \__( 'Dropbox', 'backupridge' ),
			'onedrive' => \__( 'Microsoft', 'backupridge' ),
		];
		$connect        = $connect_labels[ $provider_type ] ?? \__( 'your account', 'backupridge' );

		return \sprintf(
			/* translators: %s: provider name shown on the Connect button (e.g. Google, Dropbox). */
			\__( 'This provider is not connected yet. Click Connect with %s to sign in, then save or test the connection.', 'backupridge' ),
			$connect
		);
	}

	/**
	 * Whether FTP/SFTP can run on this PHP host (extension loaded).
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key from the request.
	 * @return bool True when required PHP extensions are present.
	 */
	public static function is_provider_type_host_available( string $provider_type ): bool {
		return StorageHostRequirements::is_provider_type_host_available( $provider_type );
	}

	/**
	 * User-facing error when FTP/SFTP is requested but PHP extensions are missing.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key (ftp or sftp).
	 * @return string Translated plain-text message for AJAX responses.
	 */
	public static function get_host_unavailable_message( string $provider_type ): string {
		return StorageHostRequirements::get_unavailable_message_plain( $provider_type );
	}

	/**
	 * User-facing error when a provider type is not in the active provider map.
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_type Provider type key from the request.
	 * @return string Translated error message.
	 */
	public static function get_invalid_provider_type_message( string $provider_type ): string {
		if ( ! self::is_provider_type_host_available( $provider_type ) ) {
			return self::get_host_unavailable_message( $provider_type );
		}

		if ( ! self::is_premium_cloud_provider_type( $provider_type ) ) {
			return \__( 'Invalid provider type.', 'backupridge' );
		}


		return \__(
			'This cloud storage provider requires BackupRidge Pro.',
			'backupridge'
		);
	}

	/**
	 *
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, class-string<AbstractProvider>> Type to class map.
	 */
	public static function get_provider_map(): array {
		$extra = apply_filters( 'backupridge_storage_provider_map', [] );
		return is_array( $extra ) ? array_merge( self::PROVIDER_MAP, $extra ) : self::PROVIDER_MAP;
	}
}
