<?php
/**
 * Chunked Uploader
 *
 * Uploads files to storage providers in chunks with resumption and retry support.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage;

use BackupRidge\Contracts\MultipartUploadInterface;
use BackupRidge\Utils\BackupAbortedException;
use BackupRidge\Utils\BackupThrottle;
use BackupRidge\Utils\OptionPersistence;
use BackupRidge\Utils\ResumptionManager;
use BackupRidge\Progress\StatusManager;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Chunked stream handling requires direct fclose on temp handles.

/**
 * Class ChunkedUploader
 *
 * Implements chunked file upload with retry logic and resumption support.
 *
 * @since 1.0.0
 */
class ChunkedUploader {

	/**
	 * Resumption manager.
	 *
	 * @since 1.0.0
	 * @var ResumptionManager
	 */
	private ResumptionManager $resumption;

	/**
	 * Status manager.
	 *
	 * @since 1.0.0
	 * @var StatusManager
	 */
	private StatusManager $status;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param ResumptionManager $resumption Resumption manager instance.
	 * @param StatusManager     $status     Status manager instance.
	 */
	public function __construct( ResumptionManager $resumption, StatusManager $status ) {
		$this->resumption = $resumption;
		$this->status     = $status;
	}

	/**
	 * Upload a local file to a remote destination with chunking and resumption.
	 *
	 * 1. Determine file size
	 * 2. Load existing upload offset from checkpoint
	 * 3. Seek to offset
	 * 4. Read chunk_size bytes at a time
	 * 5. Per chunk: check resumption, retry, update progress
	 * 6. Finalize multipart if applicable
	 * 7. Clear upload checkpoint
	 *
	 * @since 1.0.0
	 *
	 * @param string           $job_id      Job identifier.
	 * @param string           $local_file  Local file path.
	 * @param string           $remote_path Remote destination path.
	 * @param AbstractProvider $provider    Storage provider instance.
	 * @param callable|null    $abort_check Optional. Callable(): bool; when true, save state and throw BackupAbortedException.
	 * @param string           $provider_key Optional. Unique destination identifier used to scope the
	 *                                       resumption checkpoint so multiple destinations uploading the
	 *                                       same archive do not share multipart state. Empty = unscoped.
	 *
	 * @throws \RuntimeException If upload fails after all retries.
	 * @throws BackupAbortedException When abort is requested via $abort_check.
	 */
	public function upload(
		string $job_id,
		string $local_file,
		string $remote_path,
		AbstractProvider $provider,
		?callable $abort_check = null,
		string $provider_key = ''
	): void {
		$settings    = \get_option( 'backupridge_settings', [] );
		$chunk_size  = $this->get_chunk_size( $settings, $provider );
		$max_retries = (int) ( $settings['upload_max_retries'] ?? 3 );
		$retry_delay = (int) ( $settings['upload_retry_delay'] ?? 5 );
		// Cooperative throttle (#449/#589): a small pause after each uploaded chunk yields
		// IO/CPU to live site traffic. 'unrestricted' (default) pauses 0.
		$backup_intensity = (string) ( $settings['backup_intensity'] ?? 'unrestricted' );

		// Step 1: Determine file size.
		if ( ! \file_exists( $local_file ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "File not found or unreadable: {$local_file}" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_filesize -- Direct file operation required.
		$file_size = filesize( $local_file );

		// Use a single upload_file call when:
		// - the provider does not support multipart, or
		// - the file fits in one chunk (multipart would produce a single part, which is wasteful
		// and which some backends reject — e.g. B2 large files require at least two parts).
		$is_multipart = $provider instanceof MultipartUploadInterface && $provider->supports_chunked_upload();
		if ( ! $is_multipart || ( $chunk_size > 0 && $file_size <= $chunk_size ) ) {
			$this->upload_single( $provider, $local_file, $remote_path, $max_retries, $retry_delay );
			return;
		}

		if ( $chunk_size <= 0 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "Invalid chunk size: {$chunk_size}" );
		}

		// Step 2: Load existing upload offset from checkpoint.
		// The checkpoint key MUST be scoped to the destination ($provider_key): every provider
		// computes the same remote_path for a given archive (base + '/' + filename), so a key of
		// md5($remote_path) alone is shared across destinations. That let one provider read another
		// provider's in-flight upload_id/offset/parts (e.g. OneDrive reading a Dropbox session id as
		// its upload URL → "A valid URL was not provided", or S3/R2 reading each other's UploadId →
		// NoSuchUpload). Scoping by provider_key keeps each destination's multipart state isolated.
		$cp_key       = 'upload_' . md5( '' !== $provider_key ? $provider_key . '|' . $remote_path : $remote_path );
		$upload_state = \get_option( 'backupridge_upload_state_' . $job_id, [] );
		$offset       = (int) ( $upload_state[ $cp_key ]['offset'] ?? 0 );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Required for chunked reading.
		$handle = fopen( $local_file, 'rb' );
		if ( false === $handle ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "Failed to open file: {$local_file}" );
		}

		// Step 3: Seek to offset.
		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		// Multipart initialization (Step 2 continued). We already bailed above if not multipart-capable.
		$upload_id = null;
		if ( $provider instanceof MultipartUploadInterface ) {
			$upload_id = $upload_state[ $cp_key ]['upload_id'] ?? null;
			if ( ! $upload_id ) {
				$upload_id                              = $provider->initiate_multipart_upload( $remote_path );
				$upload_state[ $cp_key ]['upload_id']   = $upload_id;
				// Remember which destination and remote path this upload_id belongs to. The cp_key
				// is a one-way hash of provider_key + remote_path, so anything that later needs to
				// abort this upload_id from outside this call (TaskManager::delete_job(), the
				// abandoned-upload reaper, provider-deletion cleanup) cannot recover either value
				// from the key alone (#428).
				$upload_state[ $cp_key ]['remote_path']  = $remote_path;
				$upload_state[ $cp_key ]['provider_key'] = $provider_key;
				OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job_id, $upload_state, false );
			}
		}

		$parts       = $upload_state[ $cp_key ]['parts'] ?? [];
		$part_number = count( $parts ) + 1;

		// Step 4 & 5: Read chunks and upload.
		while ( ! feof( $handle ) ) {
			// Step 5a: Check abort and resumption.
			if ( null !== $abort_check && $abort_check() ) {
				if ( $upload_id && $provider instanceof MultipartUploadInterface ) {
					$provider->abort_multipart_upload( $remote_path, $upload_id );
				}
				$upload_state[ $cp_key ]['offset'] = $offset;
				$upload_state[ $cp_key ]['parts']  = $parts;
				OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job_id, $upload_state, false );
				fclose( $handle );
				throw new BackupAbortedException( 'Backup aborted by user.' );
			}
			if ( $this->resumption->should_resume() ) {
				$upload_state[ $cp_key ]['offset'] = $offset;
				$upload_state[ $cp_key ]['parts']  = $parts;
				OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job_id, $upload_state, false );
				fclose( $handle );
				$this->resumption->schedule_resumption( $job_id );
				return; // schedule_resumption throws, but this is for clarity.
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Required for chunked reading.
			$chunk = fread( $handle, $chunk_size );
			if ( false === $chunk ) {
				fclose( $handle );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
				throw new \RuntimeException( "fread failed on: {$local_file}" );
			}
			if ( '' === $chunk ) {
				break;
			}

			// Step 5b: Upload with retry.
			$this->upload_chunk_with_retry(
				$provider,
				$remote_path,
				$upload_id,
				$part_number,
				$chunk,
				$parts,
				$max_retries,
				$retry_delay,
				(int) $file_size
			);

			// Step 5d: Advance offset.
			$offset += strlen( $chunk );
			++$part_number;

			// Step 5e: Update progress.
			$this->status->update_phase_progress( $offset, $file_size );

			// Step 5f: Record activity.
			$this->resumption->record_activity();

			BackupThrottle::maybe_pause( $backup_intensity );
		}

		fclose( $handle );

		// Step 6: Finalize multipart.
		if ( $upload_id && $provider instanceof MultipartUploadInterface ) {
			if ( empty( $parts ) ) {
				$provider->abort_multipart_upload( $remote_path, $upload_id );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
				throw new \RuntimeException( "Multipart upload produced zero parts for: {$local_file}" );
			}
			if ( ! $provider->complete_multipart_upload( $remote_path, $upload_id, $parts ) ) {
				// Completion failed after all parts were uploaded; nothing else ever aborts this
				// upload_id (the caller sees a thrown exception, not a "retry" it can hook into
				// here), so it would otherwise dangle as a billed, invisible multipart upload (#428).
				try {
					$provider->abort_multipart_upload( $remote_path, $upload_id );
				} catch ( \Throwable $abort_ex ) {
					// Best-effort: the completion failure below is the primary error to surface.
					unset( $abort_ex );
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
				throw new \RuntimeException( "Failed to complete multipart upload for: {$remote_path}" );
			}
		}

		// Step 7: Clear upload checkpoint.
		unset( $upload_state[ $cp_key ] );
		if ( empty( $upload_state ) ) {
			\delete_option( 'backupridge_upload_state_' . $job_id );
		} else {
			OptionPersistence::persist_with_retry( 'backupridge_upload_state_' . $job_id, $upload_state, false );
		}
	}

	/**
	 * Upload a single chunk with retry logic.
	 *
	 * @since 1.0.0
	 *
	 * @param AbstractProvider $provider    Storage provider.
	 * @param string           $remote_path Remote path.
	 * @param string|null      $upload_id   Multipart upload ID (null for non-multipart).
	 * @param int              $part_number Part number.
	 * @param string           $chunk       Chunk data.
	 * @param array            $parts       Parts array (passed by reference for multipart).
	 * @param int              $max_retries Maximum retry attempts.
	 * @param int              $retry_delay Delay between retries in seconds.
	 * @param int              $total_size  Total file size in bytes (for Content-Range providers).
	 *
	 * @throws \RuntimeException If all retries fail.
	 */
	private function upload_chunk_with_retry(
		AbstractProvider $provider,
		string $remote_path,
		?string $upload_id,
		int $part_number,
		string $chunk,
		array &$parts,
		int $max_retries,
		int $retry_delay,
		int $total_size = 0
	): void {
		if ( null === $upload_id || ! ( $provider instanceof MultipartUploadInterface ) ) {
			throw new \RuntimeException( 'upload_chunk_with_retry is only for multipart providers with upload_id.' );
		}
		for ( $attempt = 1; $attempt <= $max_retries; ++$attempt ) {
			try {
				$etag    = $provider->upload_part( $remote_path, $upload_id, $part_number, $chunk, $total_size );
				$parts[] = [ 'PartNumber' => $part_number, 'ETag' => $etag ];
				return; // Success.
			} catch ( \Throwable $e ) {
				if ( $attempt >= $max_retries ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
					throw new \RuntimeException(
						sprintf(
							'Upload failed after %d attempts: %s',
							$max_retries,
							$e->getMessage()
						)
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions -- Sleep is required for retry delay.
				sleep( $retry_delay );
			}
		}
	}

	/**
	 * Upload a small file in a single operation with retry.
	 *
	 * @since 1.0.0
	 *
	 * @param AbstractProvider $provider    Storage provider.
	 * @param string           $local_file  Local file path.
	 * @param string           $remote_path Remote path.
	 * @param int              $max_retries Maximum retry attempts.
	 * @param int              $retry_delay Delay between retries.
	 *
	 * @throws \RuntimeException If upload fails after all retries.
	 */
	private function upload_single(
		AbstractProvider $provider,
		string $local_file,
		string $remote_path,
		int $max_retries,
		int $retry_delay
	): void {
		for ( $attempt = 1; $attempt <= $max_retries; ++$attempt ) {
			try {
				if ( $provider->upload_file( $local_file, $remote_path ) ) {
					return;
				}
				throw new \RuntimeException( 'upload_file returned false' );
			} catch ( \Throwable $e ) {
				if ( $attempt >= $max_retries ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message.
					throw new \RuntimeException(
						sprintf(
							'Upload failed after %d attempts: %s',
							$max_retries,
							$e->getMessage()
						)
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				sleep( $retry_delay );
			}
		}
	}

	/**
	 * Get the chunk size from settings, with filter support.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $settings Plugin settings.
	 * @param AbstractProvider    $provider Storage provider (for filter context).
	 * @return int Chunk size in bytes.
	 */
	private function get_chunk_size( array $settings, AbstractProvider $provider ): int {
		$chunk_mb = (int) ( $settings['upload_chunk_size_mb'] ?? 5 );
		$bytes    = $chunk_mb * 1024 * 1024;

		/**
		 * Filters the upload chunk size.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $bytes         Chunk size in bytes.
		 * @param string $provider_type Provider class name.
		 */
		return (int) \apply_filters( 'backupridge_upload_chunk_size', $bytes, get_class( $provider ) );
	}
}
