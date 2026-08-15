<?php
/**
 * Multipart Upload Interface
 *
 * Defines the contract for storage providers that support chunked/multipart uploads.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Interface MultipartUploadInterface
 *
 * Providers that support chunked or multipart upload SHALL implement this interface
 * in addition to extending AbstractProvider.
 *
 * @since 1.0.0
 */
interface MultipartUploadInterface {

	/**
	 * Whether this provider supports chunked/multipart uploads.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if chunked upload is supported.
	 */
	public function supports_chunked_upload(): bool;

	/**
	 * Minimum size in bytes for every part except the last, or 0 for no minimum.
	 *
	 * S3-compatible services (AWS S3, Cloudflare R2, Backblaze B2) reject smaller
	 * parts at CompleteMultipartUpload with EntityTooSmall — after every byte has
	 * already been uploaded (#959). ChunkedUploader raises the configured chunk size
	 * to this floor before starting a multipart upload.
	 *
	 * @since 1.37.0
	 *
	 * @return int Minimum part size in bytes, or 0.
	 */
	public function min_part_bytes(): int;

	/**
	 * Required alignment in bytes for every part except the last, or 0 for none.
	 *
	 * OneDrive requires fragments in multiples of 320 KiB, Google Drive in multiples
	 * of 256 KiB (#959). ChunkedUploader aligns the configured chunk size down to the
	 * nearest multiple (never below one multiple) before starting a multipart upload.
	 *
	 * @since 1.37.0
	 *
	 * @return int Part size alignment in bytes, or 0.
	 */
	public function part_size_multiple_bytes(): int;

	/**
	 * Initiate a multipart upload session.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @return string Upload ID for subsequent part uploads.
	 */
	public function initiate_multipart_upload( string $remote_path ): string;

	/**
	 * Upload a single part of a multipart upload.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @param string $upload_id   Upload ID from initiate_multipart_upload().
	 * @param int    $part_number Part number (1-based).
	 * @param string $data        Part data.
	 * @param int    $total_size  Total size of the complete file in bytes, or 0 if unknown.
	 *                            Required by providers whose chunk protocol needs the final
	 *                            length in a Content-Range header (Google Drive, OneDrive);
	 *                            ignored by part-based providers (S3/R2) and offset-based
	 *                            providers (Dropbox).
	 * @return string ETag or identifier for the uploaded part.
	 */
	public function upload_part( string $remote_path, string $upload_id, int $part_number, string $data, int $total_size = 0 ): string;

	/**
	 * Complete a multipart upload by assembling all parts.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $remote_path Remote file path.
	 * @param string               $upload_id   Upload ID.
	 * @param array<int, string[]> $parts       Array of part metadata (PartNumber, ETag).
	 * @return bool True on success.
	 */
	public function complete_multipart_upload( string $remote_path, string $upload_id, array $parts ): bool;

	/**
	 * Abort a multipart upload and clean up server-side resources.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote file path.
	 * @param string $upload_id   Upload ID.
	 * @return bool True on success.
	 */
	public function abort_multipart_upload( string $remote_path, string $upload_id ): bool;
}
