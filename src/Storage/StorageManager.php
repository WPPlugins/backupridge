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

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Retention\RetentionPolicy;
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
						if ( null !== $last_provider ) {
							$this->abort_provider_upload_checkpoints( $job['id'], $provider_id, $last_provider, $job );
						}

						$retry_state = \get_option( 'backupridge_upload_state_' . $job['id'], [] );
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
					// The final attempt's multipart upload (if any) is never aborted anywhere else:
					// only the top of a *future* retry cleans up the *previous* attempt, and there is
					// no future retry once the provider is marked terminally failed below. Without
					// this, the last attempt's upload_id dangles as a billed, invisible multipart
					// upload on the provider (#428).
					if ( null !== $last_provider ) {
						$this->abort_provider_upload_checkpoints( $job['id'], $provider_id, $last_provider, $job );
					}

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

				// Retention enforcement and job-history cleanup used to run here, per-provider,
				// mid-loop. That had two bugs (#409 item 2): a provider whose archives all
				// finished uploading in an earlier resumption segment hit the "already done"
				// early-exit above and never reached this point at all, and running before the
				// job's final status was set meant the just-finished job wasn't counted by
				// cleanup_old_backups() yet (item 3), leaving retention_count + 1 rows until the
				// next daily cron. Retention is now enforced once, after the whole job reaches
				// its terminal 'complete'/'complete_with_warnings' status — see
				// BackupEngine::execute() (calls enforce_retention_for_job()) and the
				// `backupridge_cleanup` cron fallback (enforce_retention_for_configured_providers()).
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
	 * The keep/delete decision is ordered by canonical run timestamp, not by the provider's
	 * reported `modified` (mtime). The job record is the single source of truth for when a run
	 * happened — the provider's clock can be minutes off, or a resumed upload can rewrite an
	 * object's mtime — so two independently-derived orderings (local job history vs. remote
	 * listing) must never disagree about which run is oldest (#411). $run_map supplies that
	 * canonical timestamp per stem (see {@see get_complete_job_run_map()}); provider mtime is
	 * used only as a fallback for a trusted stem the map doesn't cover, which in practice never
	 * happens for a deletion decision since orphans (stems absent from the map) are already
	 * skipped above rather than deleted.
	 *
	 *
	 * @since 1.0.0
	 *
	 * @param AbstractProvider                                                 $provider        Storage provider.
	 * @param int                                                              $retention_count Number of backups to retain. Ignored when $spec
	 *                                                                                          is given; otherwise folded into the GFS spec shape
	 *                                                                                          as `{last: $retention_count}` (#413).
	 * @param array<int, string>|null                                          $trusted_stems   Optional. Stems (without part suffix) that belong
	 *                                                                                          to completed backup jobs. When provided, only
	 *                                                                                          matching groups participate in retention.
	 * @param array<int, string>|null                                          $protected_stems Optional. Baseline stems to never delete.
	 * @param array<string, int>|null                                          $run_map         Optional. Stem => canonical run timestamp (job
	 *                                                                                          `backup_start_time` or `created_at`), from
	 *                                                                                          {@see get_complete_job_run_map()}. When provided,
	 *                                                                                          this is the sole input for keep/delete ordering;
	 *                                                                                          provider `modified` is used only when a group's
	 *                                                                                          stem is absent from the map.
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int}|null $spec Optional. GFS
	 *                                                 spec from {@see SettingsManager::get_effective_retention_spec()}.
	 *                                                 When null, $retention_count drives count mode.
	 */
	public function enforce_retention( AbstractProvider $provider, int $retention_count, ?array $trusted_stems = null, ?array $protected_stems = null, ?array $run_map = null, ?array $spec = null ): void {
		if ( null === $spec && $retention_count <= 0 ) {
			return;
		}

		$effective_spec = $spec ?? [
			'last'    => $retention_count,
			'daily'   => 0,
			'weekly'  => 0,
			'monthly' => 0,
			'yearly'  => 0,
		];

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

			// Build the run set for this partition — key is the group's stem (already unique),
			// ts is the canonical run timestamp (job record, not provider mtime, #411).
			$groups_by_key = [];
			$runs          = [];
			foreach ( $trusted_groups as $group ) {
				$key = (string) $group['key'];
				if ( '' === $key ) {
					continue;
				}
				$groups_by_key[ $key ] = $group;
				$runs[]                = [
					'key' => $key,
					'ts'  => self::resolve_group_decision_ts( $group, $run_map ),
				];
			}

			if ( [] === $runs ) {
				return;
			}

			$policy    = new RetentionPolicy( $effective_spec, \wp_timezone() );
			$evaluated = $policy->evaluate( $runs );

			$protected_lookup = null !== $protected_stems
				? array_fill_keys( array_map( 'strval', $protected_stems ), true )
				: [];

			// A user-pinned "keep forever" backup (#421) is protected here directly from the
			// PinManager option, not only via caller-supplied $protected_stems, so remote
			// retention still honors the pin even when the local job record backing
			// $trusted_stems/$protected_stems is already gone.
			foreach ( \BackupRidge\Core\PinManager::get_pinned_stems() as $pinned_stem ) {
				$protected_lookup[ $pinned_stem ] = true;
			}

			// Subtract protected baselines from the evaluator's delete list; never add to it.
			$candidate_delete = [];
			foreach ( $evaluated['delete'] as $key ) {
				if ( isset( $protected_lookup[ $key ] ) ) {
					\do_action( 'backupridge_retention_baseline_protected', $groups_by_key[ $key ], $provider );
					continue;
				}
				$candidate_delete[] = $key;
			}

			// Delete oldest-first, matching the pre-GFS behavior.
			$ts_by_key = array_column( $runs, 'ts', 'key' );
			\usort(
				$candidate_delete,
				static fn( string $a, string $b ): int => ( $ts_by_key[ $a ] ?? 0 ) <=> ( $ts_by_key[ $b ] ?? 0 )
			);

			// Deletion cap: a misconfigured policy must degrade to "deleted less than intended",
			// never to a surprise bulk purge.
			// $runs is never empty here (checked above), so $partition_size is always > 0.
			$partition_size = count( $runs );
			if ( count( $candidate_delete ) > ( $partition_size * 0.5 ) ) {
				$allow_bulk = (bool) \apply_filters( 'backupridge_retention_allow_bulk_delete', false, $candidate_delete, $runs );
				if ( ! $allow_bulk ) {
					\do_action(
						'backupridge_retention_error',
						\sprintf(
							'Retention: deletion cap tripped (%d of %d runs), skipping pass',
							count( $candidate_delete ),
							$partition_size
						)
					);
					return;
				}
			}

			$dry_run       = (bool) \apply_filters( 'backupridge_retention_dry_run', false );
			$delete_lookup = array_fill_keys( $candidate_delete, true );

			if ( \function_exists( 'backupridge_debug_log' ) ) {
				foreach ( $runs as $run ) {
					$key = $run['key'];
					if ( isset( $evaluated['keep'][ $key ] ) ) {
						\backupridge_debug_log( \sprintf( 'retention: keep %s (%s)', $key, $evaluated['keep'][ $key ] ) );
					} elseif ( isset( $delete_lookup[ $key ] ) ) {
						\backupridge_debug_log( \sprintf( 'retention: %sdelete %s', $dry_run ? 'dry-run ' : '', $key ) );
					} else {
						\backupridge_debug_log( \sprintf( 'retention: keep %s (protected)', $key ) );
					}
				}
			}

			if ( $dry_run ) {
				return;
			}

			// A group is a split backup's parts sharing one stem. delete_file() can fail
			// per-part (expired token, non-2xx response, missing object); if it does,
			// remaining parts of that same group are left in place rather than attempted
			// blind, since a caller could otherwise end up with an unrestorable partial
			// group and no record that anything went wrong (#430).
			foreach ( $candidate_delete as $key ) {
				foreach ( $groups_by_key[ $key ]['ids'] as $id ) {
					if ( ! is_string( $id ) || '' === $id ) {
						continue;
					}
					if ( $provider->delete_file( $id ) ) {
						continue;
					}
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf( 'retention: delete_file failed for %s (group %s), aborting group', $id, $key )
						);
					}
					\do_action(
						'backupridge_retention_error',
						\sprintf(
							'Retention: failed to delete %s (group %s); remaining parts of this group left in place',
							$id,
							$key
						)
					);
					continue 2;
				}
			}
		} catch ( \Throwable $e ) {
			// Retention failure is non-fatal; log but continue.
			\do_action( 'backupridge_retention_error', $e->getMessage() );
		}
	}

	/**
	 * Compute the shared retention decision inputs used by every {@see enforce_retention()}
	 * caller: the global retention_count, the effective GFS spec, the trusted stems and
	 * canonical run-timestamp map from complete jobs, and the protected baseline/full-backup
	 * stems.
	 *
	 * @since 1.30.0
	 *
	 * @return array{retention_count: int, trusted_stems: array<int, string>, protected_stems: array<int, string>, run_map: array<string, int>, spec: array{last:int,daily:int,weekly:int,monthly:int,yearly:int}}
	 */
	private function get_retention_context(): array {
		$settings        = \get_option( 'backupridge_settings', [] );
		$retention_count = (int) ( $settings['retention_count'] ?? 3 );
		$run_map         = $this->get_complete_job_run_map();
		$trusted_stems   = array_keys( $run_map );
		$protected_stems = $this->get_protected_baseline_stems();
		$full_stem       = $this->get_protected_full_backup_stem();
		if ( null !== $full_stem ) {
			$protected_stems[] = $full_stem;
		}

		return [
			'retention_count' => $retention_count,
			'trusted_stems'   => $trusted_stems,
			'protected_stems' => $protected_stems,
			'run_map'         => $run_map,
			'spec'            => SettingsManager::get_effective_retention_spec(),
		];
	}

	/**
	 * Enforce remote retention for every destination a job actually uploaded to.
	 *
	 * Intended to run exactly once, after the job has reached its terminal
	 * 'complete'/'complete_with_warnings' status (see {@see \BackupRidge\Core\BackupEngine::execute()}),
	 * rather than from inside {@see upload_all()}'s per-provider loop (#409 items 2 and 3):
	 * - Item 2: a provider whose archives all finished uploading in an earlier resumption
	 *   segment hit the "already done" early-exit in upload_all() and never reached the old
	 *   housekeeping call at all. Iterating `$job['remote_destinations']` directly here (not
	 *   upload_state) means every configured destination is enforced regardless of which
	 *   resumption segment finished it.
	 * - Item 3: running before the job's final status was persisted meant
	 *   {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()} didn't count the job that
	 *   had just finished, leaving retention_count + 1 rows in the Backup History table until
	 *   the next daily cron. Calling this only after the terminal status is set resolves that
	 *   naturally.
	 *
	 * Non-fatal: a provider that can't be instantiated is skipped so the remaining
	 * destinations still get enforced; any other failure is reported via
	 * `backupridge_retention_error` instead of propagating into the caller.
	 *
	 * @since 1.30.0
	 *
	 * @param array<string, mixed> $job Completed job data (uses 'remote_destinations').
	 * @return void
	 */
	public function enforce_retention_for_job( array $job ): void {
		$destinations = $job['remote_destinations'] ?? [];
		if ( ! is_array( $destinations ) || empty( $destinations ) ) {
			return;
		}

		try {
			$context   = $this->get_retention_context();
			$providers = $this->get_configured_providers();

			foreach ( $destinations as $provider_id ) {
				if ( ! is_string( $provider_id ) ) {
					continue;
				}

				$config = $providers[ $provider_id ] ?? null;

				// Built-in "local" destination: synthesize config when not in storage_providers,
				// matching upload_all()'s handling of the Dashboard "Local Storage" checkbox.
				if ( null === $config && 'local' === $provider_id ) {
					$config = [
						'type'        => 'local',
						'enabled'     => true,
						'config'      => [ 'backup_dir' => \backupridge_get_default_local_backup_path() ],
						'remote_path' => '/backups',
					];
				}

				if ( null === $config || ! ( $config['enabled'] ?? true ) ) {
					continue;
				}

				try {
					$provider = $this->instantiate_provider( $config );
				} catch ( \Throwable $e ) {
					continue; // Provider unavailable; best-effort, try the next destination.
				}

				$this->enforce_retention(
					$provider,
					$context['retention_count'],
					$context['trusted_stems'],
					$context['protected_stems'],
					$context['run_map'],
					$context['spec']
				);
			}

			\do_action( 'backupridge_retention_enforced' );
		} catch ( \Throwable $e ) {
			\do_action( 'backupridge_retention_error', $e->getMessage() );
		}
	}

	/**
	 * Enforce remote retention across every currently configured storage provider, independent
	 * of any single job.
	 *
	 * Fallback safety net for the `backupridge_cleanup` daily cron (#409 item 2: "there is also
	 * no cron fallback — nothing ever calls enforce_retention() outside the upload loop"). Covers
	 * the case where {@see enforce_retention_for_job()} never ran for a given run (the job
	 * crashed before finalize, PHP was killed, etc.).
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function enforce_retention_for_configured_providers(): void {
		try {
			$context = $this->get_retention_context();

			foreach ( $this->get_configured_providers() as $config ) {
				if ( ! is_array( $config ) || ! ( $config['enabled'] ?? true ) ) {
					continue;
				}
				try {
					$provider = $this->instantiate_provider( $config );
				} catch ( \Throwable $e ) {
					continue;
				}
				$this->enforce_retention(
					$provider,
					$context['retention_count'],
					$context['trusted_stems'],
					$context['protected_stems'],
					$context['run_map'],
					$context['spec']
				);
			}

			\do_action( 'backupridge_retention_enforced' );
		} catch ( \Throwable $e ) {
			\do_action( 'backupridge_retention_error', $e->getMessage() );
		}
	}

	/**
	 * Delete every remote copy of a backup run (all archive parts) across the providers a job
	 * actually uploaded to, before the caller removes the local job record naming that run.
	 *
	 * Ordering matters (#409 item 4): once a job record is gone, its stem disappears from
	 * {@see get_complete_job_run_map()} forever, and {@see enforce_retention()} treats any
	 * surviving remote archive for that stem as an unprunable orphan — never counted, never
	 * deleted, only ever surfaced via the `backupridge_retention_orphan_files` action. Deleting
	 * the remote copies first (called from
	 * {@see \BackupRidge\Core\Scheduler::delete_job_with_files()} before it deletes the job
	 * record) means the stem never has to outlive its last local trace.
	 *
	 * Honors a user-pinned "keep forever" stem (#421) directly via
	 * {@see \BackupRidge\Core\PinManager}, the same source of truth {@see enforce_retention()}
	 * already consults — a pinned stem's remote copies are never touched here.
	 *
	 * Best-effort throughout: a specific provider being unreachable (revoked credentials,
	 * network error, #427 list_files() now throwing instead of returning []) does not stop the
	 * caller from deleting the local job record; failures are logged, never fatal.
	 *
	 * @since 1.30.0
	 *
	 * @param string             $stem         Archive stem (backup_name_stem, without part suffix or extension).
	 * @param array<int, string> $destinations Provider IDs the job uploaded to (job['remote_destinations']).
	 * @return void
	 */
	public function delete_remote_archives_for_stem( string $stem, array $destinations ): void {
		if ( '' === $stem || empty( $destinations ) ) {
			return;
		}
		if ( \BackupRidge\Core\PinManager::is_stem_pinned( $stem ) ) {
			return;
		}

		$providers = $this->get_configured_providers();

		foreach ( $destinations as $provider_id ) {
			if ( ! is_string( $provider_id ) || 'local' === $provider_id ) {
				continue; // Local archive files are deleted directly by the caller.
			}
			$config = $providers[ $provider_id ] ?? null;
			if ( null === $config || ! ( $config['enabled'] ?? true ) ) {
				continue;
			}

			try {
				$provider = $this->instantiate_provider( $config );
				$files    = $provider->list_files();
			} catch ( \Throwable $e ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'StorageManager delete_remote_archives_for_stem: provider %s unreachable for stem %s: %s',
							$provider_id,
							$stem,
							$e->getMessage()
						)
					);
				}
				continue;
			}

			foreach ( $files as $file ) {
				if ( ! is_array( $file ) ) {
					continue;
				}
				$id = $this->get_provider_file_identifier( $file );
				if ( '' === $id || self::derive_retention_run_key( $id ) !== $stem ) {
					continue;
				}
				try {
					$provider->delete_file( $id );
				} catch ( \Throwable $e ) {
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager delete_remote_archives_for_stem: provider %s failed to delete %s: %s',
								$provider_id,
								$id,
								$e->getMessage()
							)
						);
					}
				}
			}
		}
	}

	/**
	 * Resolve the canonical decision timestamp for a retention group.
	 *
	 * The job record (via $run_map) is the single source of truth for when a run happened.
	 * Provider `modified` is only consulted when the group's stem is absent from the map —
	 * a case that never arises for a trusted, non-orphan group in practice (#411).
	 *
	 * @since 1.30.0
	 *
	 * @param array{key: string, modified: int, ids: array<int, string>} $group   Retention group.
	 * @param array<string, int>|null                                    $run_map Stem => canonical timestamp map, or null.
	 * @return int Unix timestamp to sort/decide on.
	 */
	private static function resolve_group_decision_ts( array $group, ?array $run_map ): int {
		$key = (string) $group['key'];
		if ( null !== $run_map && isset( $run_map[ $key ] ) ) {
			return (int) $run_map[ $key ];
		}
		return (int) $group['modified'];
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
	 * Stem of the newest complete job with at least one file component, across every schedule
	 * and manual run. Remote objects carry no component metadata of their own (#419), so unlike
	 * the local per-pool protection in {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()}
	 * this is computed globally, matching the flat unscoped pool {@see enforce_retention()}
	 * already prunes over.
	 *
	 * @since 1.29.1
	 *
	 * @return string|null Protected stem, or null when TaskManager is unavailable or no job qualifies.
	 */
	private function get_protected_full_backup_stem(): ?string {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return null;
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$result       = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return null;
		}

		$jobs      = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$completed = array_filter(
			$jobs,
			static function ( $j ) {
				$status = is_array( $j ) ? ( $j['status'] ?? '' ) : '';
				return 'complete' === $status || 'complete_with_warnings' === $status;
			}
		);

		return \BackupRidge\Core\TaskManager::find_newest_full_backup_stem( $completed );
	}

	/**
	 * Map backup_name_stem => canonical run timestamp for every complete job currently tracked.
	 *
	 * Used by retention enforcement both to distinguish trusted archives (belong to a complete
	 * job, i.e. present as a key in this map) from orphans (failed/aborted leftovers, manual
	 * imports, etc.) and, critically, to supply the *decision* timestamp for keep/delete
	 * ordering — the provider's `modified` mtime is a remote clock's report of when an upload
	 * finished, which can disagree with when the run actually happened (clock skew, a
	 * resumption re-upload rewriting mtime, or a run straddling a day boundary). The canonical
	 * timestamp for a run is `backup_start_time` (when the backup began), falling back to
	 * `created_at` for older job records that predate that field. This mirrors the source
	 * {@see \BackupRidge\Core\Scheduler::cleanup_old_backups()} already sorts by, so the local
	 * and remote retention paths bucket runs identically (#411).
	 *
	 * @since 1.24.0 As get_complete_job_stems() (list of stems only).
	 * @since 1.30.0 Widened to a stem => canonical timestamp map (#411).
	 *
	 * @return array<string, int> Canonical run timestamp keyed by stem, for jobs whose status is
	 *                            'complete' or 'complete_with_warnings'. Empty when TaskManager is unavailable.
	 */
	private function get_complete_job_run_map(): array {
		if ( ! \class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return [];
		}

		try {
			$task_manager = new \BackupRidge\Core\TaskManager();
			$result       = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return [];
		}

		$jobs = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$map  = [];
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
			if ( '' === $stem ) {
				continue;
			}
			$map[ $stem ] = (int) ( $job['backup_start_time'] ?? $job['created_at'] ?? 0 );
		}

		return $map;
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
	 * Thin wrapper around {@see derive_retention_run_key()} — kept as a private, non-static
	 * public static helper so other stem-deriving code (e.g. the #429 import/re-attach path)
	 * can reuse the identical logic instead of re-implementing it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $identifier Provider identifier (may include path).
	 * @return string Run key for grouping.
	 */
	private function get_retention_run_key_from_identifier( string $identifier ): string {
		return self::derive_retention_run_key( $identifier );
	}

	/**
	 * Derive the retention "run key" (bare stem) from a provider file identifier or filename.
	 *
	 * Strips the part suffix (`_001.zip`, `_002.tar.gz`, etc.) so all parts of a split backup
	 * are grouped together. For an UNSPLIT, single-file backup — the common case — also strips
	 * a trailing `.zip`/`.tar.gz` extension so it groups on the same bare stem a split backup's
	 * parts would use.
	 *
	 * That second step is the fix for #409 item 1: {@see FilenameTemplate::format_sequence_suffix()}
	 * returns an empty string when `part_count <= 1`, so the remote filename for an unsplit
	 * backup is `{stem}.zip` with no `_001` suffix — it never matches the part-suffix regex
	 * below. Without stripping the extension here, the run key stayed `{stem}.zip`, which never
	 * appears in {@see get_complete_job_run_map()} (keyed on the bare `backup_name_stem`), so
	 * every unsplit backup was permanently classified as an orphan: never counted toward
	 * retention_count, never eligible for deletion. Since most installs never split their
	 * archives, this made remote pruning appear to never happen at all.
	 *
	 * @since 1.30.0
	 *
	 * @param string $identifier Provider identifier or filename (may include a path).
	 * @return string Bare run key/stem for grouping.
	 */
	public static function derive_retention_run_key( string $identifier ): string {
		$filename = basename( $identifier );

		// Match part suffix format produced by FilenameTemplate: `${stem}_${NNN}.${ext}`.
		// Examples: mysite_20260317_183726_001.zip, mysite_20260317_183726_012.tar.gz.
		if ( preg_match( '/^(?P<stem>.+)_\d{3}\.(?P<ext>zip|tar\.gz)$/i', $filename, $m ) ) {
			return (string) $m['stem'];
		}

		// Unsplit, single-file backup: strip the archive extension so it groups on the same
		// bare stem a split backup's parts would use, instead of keying on `{stem}.zip`.
		$stripped = preg_replace( '/\.(?:zip|tar\.gz)$/i', '', $filename );
		return null !== $stripped ? $stripped : $filename;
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
	 * Abort any live multipart uploads a provider holds for a job, then clear those
	 * checkpoint entries from upload_state.
	 *
	 * Shared by two callers: the top of a provider retry (aborting the *previous* attempt's
	 * partial upload before starting a new one) and terminal retry exhaustion (aborting the
	 * *final* attempt's partial upload, since no future retry will ever reach the top-of-retry
	 * cleanup once the provider is marked failed). Without both call sites, one of the two
	 * multipart uploads for a failing provider always dangles (#428).
	 *
	 * Each abort is isolated in its own try/catch so one provider failure (revoked
	 * credentials, network error) cannot block cleanup of the remaining archives or bubble up
	 * into the caller.
	 *
	 * @since 1.30.0
	 *
	 * @param string               $job_id      Job ID.
	 * @param string               $provider_id Provider ID (destination key); must match the
	 *                                           provider_key ChunkedUploader was given so the
	 *                                           checkpoint key hash matches.
	 * @param AbstractProvider     $provider    Provider instance to abort against.
	 * @param array<string, mixed> $job         Job data (used for its 'archives' list).
	 * @return void
	 */
	private function abort_provider_upload_checkpoints( string $job_id, string $provider_id, AbstractProvider $provider, array $job ): void {
		if ( ! ( $provider instanceof \BackupRidge\Contracts\MultipartUploadInterface ) ) {
			return;
		}

		$state = \get_option( 'backupridge_upload_state_' . $job_id, [] );
		if ( ! is_array( $state ) || empty( $state ) ) {
			return;
		}

		$changed = false;
		foreach ( (array) ( $job['archives'] ?? [] ) as $arch_path ) {
			$remote_key = $provider->get_remote_path( \basename( (string) $arch_path ) );
			// Must match ChunkedUploader's destination-scoped checkpoint key.
			$cp_key = 'upload_' . \md5( $provider_id . '|' . $remote_key );
			if ( ! isset( $state[ $cp_key ] ) || ! is_array( $state[ $cp_key ] ) ) {
				continue;
			}
			$entry = $state[ $cp_key ];
			if ( isset( $entry['upload_id'] ) && \is_string( $entry['upload_id'] ) && '' !== $entry['upload_id'] ) {
				try {
					$provider->abort_multipart_upload( $remote_key, $entry['upload_id'] );
				} catch ( \Throwable $abort_ex ) {
					if ( \function_exists( 'backupridge_debug_log' ) ) {
						\backupridge_debug_log(
							\sprintf(
								'StorageManager abort_provider_upload_checkpoints: provider %s abort multipart failed: %s',
								$provider_id,
								$abort_ex->getMessage()
							)
						);
					}
				}
			}
			unset( $state[ $cp_key ] );
			$changed = true;
		}

		if ( ! $changed ) {
			return;
		}

		if ( empty( $state ) ) {
			\delete_option( 'backupridge_upload_state_' . $job_id );
		} else {
			OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job_id, $state, false );
		}
	}

	/**
	 * Enumerate all `backupridge_upload_state_*` option names.
	 *
	 * Uses a direct `wp_options` prefix scan (no WP API equivalent exists for this) when a
	 * real $wpdb is available, falling back to {@see \OptionsStore::get_keys_with_prefix()}
	 * in the unit-test environment where no database is present — mirrors
	 * {@see \BackupRidge\Core\TaskManager::get_active_jobs_updated_within()}.
	 *
	 * Returns null when neither is available, so callers can fail closed rather than assume
	 * there is nothing to do.
	 *
	 * @since 1.30.0
	 *
	 * @return array<int, string>|null Option names, or null if they could not be safely enumerated.
	 */
	private function list_upload_state_option_names(): ?array {
		global $wpdb;

		if ( isset( $wpdb ) && $wpdb && \method_exists( $wpdb, 'get_results' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prefix scan on wp_options has no WP API equivalent.
			$results = $wpdb->get_results(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'backupridge_upload_state_%'",
				ARRAY_A
			);
			if ( ! is_array( $results ) ) {
				return null; // Fail closed: the query errored, don't guess.
			}
			$names = [];
			foreach ( $results as $row ) {
				if ( is_array( $row ) && isset( $row['option_name'] ) ) {
					$names[] = (string) $row['option_name'];
				}
			}
			return $names;
		}

		if ( class_exists( 'OptionsStore' ) && method_exists( 'OptionsStore', 'get_keys_with_prefix' ) ) {
			return \OptionsStore::get_keys_with_prefix( 'backupridge_upload_state_' );
		}

		return null; // Fail closed: no safe way to enumerate.
	}

	/**
	 * Abort every live multipart upload_id recorded in a job's upload_state, resolving each
	 * entry's provider from its stored `provider_key` against the currently configured
	 * providers. Does not modify or delete the option — callers own that.
	 *
	 * Used both by {@see abort_job_upload_state()} (called before TaskManager deletes the
	 * option outright) and {@see abort_and_delete_orphaned_upload_state()} (reaper, which
	 * deletes the option itself afterward).
	 *
	 * @since 1.30.0
	 *
	 * @param string               $job_id       Job ID (for logging only).
	 * @param array<string, mixed> $upload_state Upload state as loaded from the option.
	 * @return void
	 */
	private function abort_all_upload_ids_in_state( string $job_id, array $upload_state ): void {
		$providers = $this->get_configured_providers();

		foreach ( $upload_state as $cp_key => $entry ) {
			if ( ! is_string( $cp_key ) || 0 !== strpos( $cp_key, 'upload_' ) || ! is_array( $entry ) ) {
				continue;
			}
			$upload_id    = $entry['upload_id'] ?? null;
			$remote_path  = $entry['remote_path'] ?? null;
			$provider_key = is_string( $entry['provider_key'] ?? null ) ? $entry['provider_key'] : '';
			if ( ! is_string( $upload_id ) || '' === $upload_id || ! is_string( $remote_path ) || '' === $remote_path ) {
				continue;
			}

			$config = $providers[ $provider_key ] ?? null;
			if ( null === $config ) {
				// Provider no longer configured; credentials unavailable, cannot abort.
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'StorageManager: job %s provider %s no longer configured; cannot abort upload_id %s.',
							$job_id,
							$provider_key,
							$upload_id
						)
					);
				}
				continue;
			}

			try {
				$provider = $this->instantiate_provider( $config );
				if ( $provider instanceof \BackupRidge\Contracts\MultipartUploadInterface ) {
					$provider->abort_multipart_upload( $remote_path, $upload_id );
				}
			} catch ( \Throwable $e ) {
				if ( \function_exists( 'backupridge_debug_log' ) ) {
					\backupridge_debug_log(
						\sprintf(
							'StorageManager: job %s provider %s abort failed: %s',
							$job_id,
							$provider_key,
							$e->getMessage()
						)
					);
				}
			}
		}
	}

	/**
	 * Abort any live multipart uploads recorded in a job's upload_state before the option is
	 * deleted. Intended as the callback for `backupridge_job_upload_state_deleting`, fired by
	 * {@see \BackupRidge\Core\TaskManager::delete_job()} immediately before it removes the
	 * option — once gone, any upload_id it held becomes permanently unabortable (#428).
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id Job ID whose upload_state is about to be deleted.
	 * @return void
	 */
	public function abort_job_upload_state( string $job_id ): void {
		$upload_state = \get_option( 'backupridge_upload_state_' . $job_id, [] );
		if ( ! is_array( $upload_state ) || empty( $upload_state ) ) {
			return;
		}

		$this->abort_all_upload_ids_in_state( $job_id, $upload_state );
	}

	/**
	 * Abort any live multipart uploads recorded in an abandoned job's upload_state (the job
	 * record is already gone), then delete the option.
	 *
	 * @since 1.30.0
	 *
	 * @param string $job_id      Job ID (already confirmed to have no surviving job record).
	 * @param string $option_name Full option name (`backupridge_upload_state_{job_id}`).
	 * @return void
	 */
	private function abort_and_delete_orphaned_upload_state( string $job_id, string $option_name ): void {
		$upload_state = \get_option( $option_name, [] );
		if ( ! is_array( $upload_state ) ) {
			\delete_option( $option_name );
			return;
		}

		$this->abort_all_upload_ids_in_state( $job_id, $upload_state );

		\delete_option( $option_name );
	}

	/**
	 * Reap abandoned upload_state options: options whose job no longer has a surviving job
	 * record (deleted directly, purged before this cleanup existed, etc.) but still hold a
	 * live multipart upload_id. Aborts each upload against its still-configured provider, then
	 * deletes the option.
	 *
	 * Fails closed: if the set of upload_state options or the job list cannot be resolved, no
	 * option is touched at all — this never guesses which options are safe to delete (#428).
	 * Intended to run periodically from `backupridge_cleanup`.
	 *
	 * @since 1.30.0
	 *
	 * @return void
	 */
	public function reap_abandoned_uploads(): void {
		$names = $this->list_upload_state_option_names();
		if ( null === $names || empty( $names ) ) {
			return;
		}

		if ( ! class_exists( \BackupRidge\Core\TaskManager::class ) ) {
			return;
		}

		$task_manager = new \BackupRidge\Core\TaskManager();
		try {
			$result = $task_manager->list_jobs( 1, 1000 );
		} catch ( \Throwable $e ) {
			return; // Fail closed: cannot confirm which jobs still exist.
		}

		$jobs             = is_array( $result['jobs'] ?? null ) ? $result['jobs'] : [];
		$existing_job_ids = [];
		foreach ( $jobs as $job ) {
			if ( is_array( $job ) && isset( $job['id'] ) ) {
				$existing_job_ids[ (string) $job['id'] ] = true;
			}
		}

		$prefix = 'backupridge_upload_state_';
		foreach ( $names as $option_name ) {
			if ( ! is_string( $option_name ) || 0 !== strpos( $option_name, $prefix ) ) {
				continue;
			}
			$job_id = substr( $option_name, strlen( $prefix ) );
			if ( '' === $job_id || isset( $existing_job_ids[ $job_id ] ) ) {
				continue; // Job still exists; not abandoned.
			}

			$this->abort_and_delete_orphaned_upload_state( $job_id, $option_name );
		}
	}

	/**
	 * Abort any live multipart uploads a specific provider holds across every job's
	 * upload_state, then strip that provider's keys (`upload_*`, `completed_*`, `failed_*`,
	 * `started_*`) from each job.
	 *
	 * Called when a storage provider is deleted, with $provider_config captured *before* the
	 * provider is removed from settings — once it is gone, any live upload_id it holds
	 * becomes permanently unabortable (no credentials left to call the API with) (#428).
	 *
	 * @since 1.30.0
	 *
	 * @param string               $provider_id     Provider ID being removed.
	 * @param array<string, mixed> $provider_config  Provider configuration, captured before deletion.
	 * @return void
	 */
	public function abort_and_strip_provider_from_all_jobs( string $provider_id, array $provider_config ): void {
		$names = $this->list_upload_state_option_names();
		if ( null === $names || empty( $names ) ) {
			return;
		}

		$provider = null;
		try {
			$provider = $this->instantiate_provider( $provider_config );
		} catch ( \Throwable $e ) {
			$provider = null; // Keys are still stripped below even when we can't abort.
		}

		foreach ( $names as $option_name ) {
			if ( ! is_string( $option_name ) ) {
				continue;
			}
			$upload_state = \get_option( $option_name, [] );
			if ( ! is_array( $upload_state ) || empty( $upload_state ) ) {
				continue;
			}

			$changed        = false;
			$provider_marks = [ 'completed_' . $provider_id, 'failed_' . $provider_id, 'started_' . $provider_id ];
			foreach ( $upload_state as $key => $entry ) {
				if ( ! is_string( $key ) ) {
					continue;
				}
				if ( in_array( $key, $provider_marks, true ) ) {
					unset( $upload_state[ $key ] );
					$changed = true;
					continue;
				}
				if ( 0 !== strpos( $key, 'upload_' ) || ! is_array( $entry ) ) {
					continue;
				}
				if ( ( $entry['provider_key'] ?? '' ) !== $provider_id ) {
					continue;
				}

				$upload_id   = $entry['upload_id'] ?? null;
				$remote_path = $entry['remote_path'] ?? null;
				if ( null !== $provider && $provider instanceof \BackupRidge\Contracts\MultipartUploadInterface
					&& is_string( $upload_id ) && '' !== $upload_id
					&& is_string( $remote_path ) && '' !== $remote_path
				) {
					try {
						$provider->abort_multipart_upload( $remote_path, $upload_id );
					} catch ( \Throwable $e ) {
						// Best-effort; the entry is still stripped below so it doesn't linger
						// pointing at a now-unreachable upload_id.
						unset( $e );
					}
				}
				unset( $upload_state[ $key ] );
				$changed = true;
			}

			if ( ! $changed ) {
				continue;
			}

			if ( empty( $upload_state ) ) {
				\delete_option( $option_name );
			} else {
				OptionPersistence::persist_with_retry( $option_name, $upload_state, false );
			}
		}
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
