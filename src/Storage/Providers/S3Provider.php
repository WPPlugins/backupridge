<?php
/**
 * Amazon S3 Storage Provider
 *
 * Stores backup archives on Amazon S3 or S3-compatible services using raw HTTP
 * requests with AWS Signature V4 authentication. No AWS SDK dependency.
 *
 * @package BackupRidge
 * @since   1.0.0
 */

namespace BackupRidge\Storage\Providers;

use BackupRidge\Contracts\MultipartUploadInterface;
use BackupRidge\Storage\AbstractProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Class S3Provider
 *
 * Implements S3 storage with multipart upload support.
 *
 * @since 1.0.0
 */
class S3Provider extends AbstractProvider implements MultipartUploadInterface {

	/**
	 * AWS service name for signing.
	 *
	 * @var string
	 */
	private const SERVICE = 's3';

	/**
	 * Algorithm for AWS Signature V4.
	 *
	 * @var string
	 */
	private const ALGORITHM = 'AWS4-HMAC-SHA256';

	/**
	 * Unsigned payload hash constant.
	 *
	 * @var string
	 */
	private const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';

	/**
	 * Marker object name under the remote prefix (zero-byte object; creates the "folder" in S3).
	 *
	 * @since 1.23.31
	 * @var string
	 */
	private const PREFIX_MARKER_NAME = '.backupridge-prefix';

	/**
	 * Hard ceiling on the number of ListObjectsV2 pages list_files() will follow.
	 *
	 * Guards against a pathological bucket (or a continuation-token loop) hanging a request
	 * forever. At 1000 keys/page this covers 500,000 objects, far beyond any real backup
	 * folder; a bucket exceeding this returns a truncated (not empty) result rather than
	 * looping indefinitely.
	 *
	 * @since 1.29.1
	 * @var int
	 */
	private const MAX_LIST_PAGES = 500;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config Provider configuration.
	 *                                     Required: 'access_key', 'secret_key', 'bucket', 'region'.
	 */
	public function __construct( array $config ) {
		parent::__construct( $config );
		$this->validate_config( [ 'access_key', 'secret_key', 'bucket', 'region' ] );
	}

	/**
	 * Test the S3 connection by listing objects.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if the bucket is accessible.
	 */
	public function test_connection(): bool {
		if ( ! $this->ensure_remote_prefix_exists() ) {
			return false;
		}

		$query  = [
			'list-type' => '2',
			'max-keys'  => '1',
		];
		$prefix = $this->get_s3_prefix();
		if ( '' !== $prefix ) {
			$query['prefix'] = $prefix;
		}
		$response = $this->make_request( 'GET', '/', $query );
		$code     = \wp_remote_retrieve_response_code( $response );
		return 200 === (int) $code;
	}

	/**
	 * Ensure the configured remote path prefix exists in the bucket (S3 has no real folders).
	 *
	 * Uploads a zero-byte marker object under the prefix so the path is created and writable.
	 * Safe to call when the user changes Remote path — no manual IAM prefix updates needed if
	 * the IAM user can write to arn:aws:s3:::bucket/* (recommended for a dedicated backup bucket).
	 *
	 * @since 1.23.31
	 *
	 * @return bool True if the prefix is present or was created successfully.
	 */
	public function ensure_remote_prefix_exists(): bool {
		$prefix = $this->get_s3_prefix();
		if ( '' === $prefix ) {
			return true;
		}

		$marker_key = $prefix . self::PREFIX_MARKER_NAME;
		$head       = $this->make_request( 'HEAD', '/' . $marker_key );
		$head_code  = (int) \wp_remote_retrieve_response_code( $head );
		if ( 200 === $head_code ) {
			return true;
		}
		if ( 404 !== $head_code ) {
			return false;
		}

		return $this->put_empty_object( $marker_key );
	}

	/**
	 * Upload a file to S3.
	 *
	 * @since 1.0.0
	 *
	 * @param string $local_path  Local file path.
	 * @param string $remote_path Remote object key.
	 * @return bool True on success.
	 */
	public function upload_file( string $local_path, string $remote_path ): bool {
		if ( ! file_exists( $local_path ) ) {
			return false;
		}

		if ( ! $this->ensure_remote_prefix_exists() ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local file for upload.
		$body = file_get_contents( $local_path );
		if ( false === $body ) {
			return false;
		}

		$key      = $this->build_object_key( $remote_path );
		$response = $this->make_request(
			'PUT',
			'/' . $key,
			[],
			$body,
			[
				'Content-Type' => 'application/octet-stream',
			]
		);

		$code = \wp_remote_retrieve_response_code( $response );
		return 200 === (int) $code;
	}

	/**
	 * Download a file from S3.
	 *
	 * Streams the response to the local file to avoid loading large archives into memory.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote object key.
	 * @param string $local_path  Local file path.
	 * @return bool True on success.
	 */
	public function download_file( string $remote_path, string $local_path ): bool {
		$key      = $this->build_object_key( $remote_path );
		$response = $this->make_request( 'GET', '/' . $key, [], '', [], $local_path );
		$code     = \wp_remote_retrieve_response_code( $response );

		if ( 200 !== (int) $code ) {
			return false;
		}

		return \is_readable( $local_path ) && \filesize( $local_path ) > 0;
	}

	/**
	 * Delete an object from S3.
	 *
	 * Unlike the other providers (#1150/#1161), S3's DeleteObject is idempotent by design --
	 * it returns 204 for a key that is already gone, same as a key that existed -- so there is
	 * no "already gone" case to special-case here. Only {@see AbstractProvider::$last_delete_error}
	 * capture on a genuine failure is added, for the same retention-warning diagnostic as every
	 * other provider.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote object key.
	 * @return bool True on success.
	 */
	public function delete_file( string $remote_path ): bool {
		$this->last_delete_error = '';

		$key      = $this->build_object_key( $remote_path );
		$response = $this->make_request( 'DELETE', '/' . $key );
		if ( \is_wp_error( $response ) ) {
			$this->last_delete_error = $response->get_error_message();
			return false;
		}
		$code = (int) \wp_remote_retrieve_response_code( $response );
		if ( 204 === $code || 200 === $code ) {
			return true;
		}
		$snippet                 = substr( (string) \wp_remote_retrieve_body( $response ), 0, 300 );
		$this->last_delete_error = "HTTP {$code}: {$snippet}";
		return false;
	}

	/**
	 * List objects in S3 bucket.
	 *
	 * Paginates via ListObjectsV2's `IsTruncated`/`NextContinuationToken`, looping until the
	 * bucket is exhausted or {@see MAX_LIST_PAGES} is reached. A non-200 response throws rather
	 * than returning an empty array, so callers (notably retention) can tell "nothing here" apart
	 * from "the request failed" (#427).
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Prefix to list (empty for configured remote_path).
	 * @return array<int, array{name: string, size: int, modified: string, key?: string}> File info array.
	 *
	 * @throws \RuntimeException If a page request fails (non-200 response).
	 */
	public function list_files( string $path = '' ): array {
		$prefix = '' !== $path ? $this->build_object_key( $path ) : $this->get_s3_prefix();

		$files              = [];
		$continuation_token = null;
		$page_count         = 0;

		do {
			$query = [ 'list-type' => '2', 'prefix' => $prefix ];
			if ( null !== $continuation_token ) {
				$query['continuation-token'] = $continuation_token;
			}
			$response = $this->make_request( 'GET', '/', $query );
			$code     = \wp_remote_retrieve_response_code( $response );

			if ( 200 !== (int) $code ) {
				$snippet = substr( (string) \wp_remote_retrieve_body( $response ), 0, 300 );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
				throw new \RuntimeException( sprintf( 'S3Provider list_files HTTP %d: %s', $code, $snippet ) );
			}

			$body               = \wp_remote_retrieve_body( $response );
			$files              = array_merge( $files, $this->parse_list_response( $body ) );
			$continuation_token = $this->extract_next_continuation_token( $body );
			++$page_count;
		} while ( null !== $continuation_token && $page_count < self::MAX_LIST_PAGES );

		return $files;
	}

	/**
	 * Get storage quota. S3 has no quota API.
	 *
	 * @since 1.0.0
	 *
	 * @return null Always null for S3.
	 */
	public function get_quota(): ?array {
		return null;
	}

	/**
	 * S3 supports chunked/multipart uploads.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True.
	 */
	public function supports_chunked_upload(): bool {
		return true;
	}

	/**
	 * S3-compatible services enforce a 5 MiB minimum for every part except the last;
	 * smaller parts fail at CompleteMultipartUpload with EntityTooSmall (#959).
	 * Applies to AWS S3, Cloudflare R2, and Backblaze B2's S3-compatible endpoint
	 * alike. (Garage, the CI stand-in, does not enforce it — do not trust green
	 * remote-storage runs on sub-5 MiB parts.)
	 *
	 * @since 1.37.0
	 *
	 * @return int 5 MiB in bytes.
	 */
	public function min_part_bytes(): int {
		return 5 * 1024 * 1024;
	}

	/**
	 * Initiate a multipart upload.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote object key.
	 * @return string Upload ID.
	 *
	 * @throws \RuntimeException If initiation fails.
	 */
	public function initiate_multipart_upload( string $remote_path ): string {
		$key      = $this->build_object_key( $remote_path );
		$response = $this->make_request(
			'POST',
			'/' . $key,
			[ 'uploads' => '' ],
			'',
			[
				'Content-Type' => 'application/octet-stream',
			]
		);

		if ( \is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( 'Failed to initiate multipart upload: ' . $response->get_error_message() );
		}

		$code = \wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $code ) {
			$body_snippet = \substr( (string) \wp_remote_retrieve_body( $response ), 0, 300 );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "Failed to initiate multipart upload (HTTP {$code}): {$body_snippet}" );
		}

		$body = \wp_remote_retrieve_body( $response );
		if ( preg_match( '/<UploadId>(.+?)<\/UploadId>/', $body, $matches ) ) {
			return $matches[1];
		}

		throw new \RuntimeException( 'Failed to parse UploadId from response' );
	}

	/**
	 * Upload a part of a multipart upload.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote object key.
	 * @param string $upload_id   Upload ID.
	 * @param int    $part_number Part number.
	 * @param string $data        Part data.
	 * @param int    $total_size  Total file size in bytes (unused; S3 parts are size-independent).
	 * @return string ETag of uploaded part.
	 *
	 * @throws \RuntimeException If upload fails.
	 */
	public function upload_part( string $remote_path, string $upload_id, int $part_number, string $data, int $total_size = 0 ): string {
		$key   = $this->build_object_key( $remote_path );
		$query = [
			'partNumber' => (string) $part_number,
			'uploadId'   => $upload_id,
		];

		$response = $this->make_request( 'PUT', '/' . $key, $query, $data );

		if ( \is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "Failed to upload part {$part_number}: " . $response->get_error_message() );
		}

		$code = \wp_remote_retrieve_response_code( $response );

		if ( 200 !== (int) $code ) {
			$body_snippet = \substr( (string) \wp_remote_retrieve_body( $response ), 0, 300 );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not user output.
			throw new \RuntimeException( "Failed to upload part {$part_number} (HTTP {$code}): {$body_snippet}" );
		}

		$etag = \wp_remote_retrieve_header( $response, 'etag' );
		if ( '' === $etag ) {
			throw new \RuntimeException( 'Missing ETag in upload part response' );
		}

		return $etag;
	}

	/**
	 * Complete a multipart upload.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $remote_path Remote object key.
	 * @param string               $upload_id   Upload ID.
	 * @param array<int, string[]> $parts       Array of part metadata.
	 * @return bool True on success.
	 */
	public function complete_multipart_upload( string $remote_path, string $upload_id, array $parts ): bool {
		$key  = $this->build_object_key( $remote_path );
		$body = $this->build_complete_multipart_xml( $parts );

		$response = $this->make_request(
			'POST',
			'/' . $key,
			[ 'uploadId' => $upload_id ],
			$body,
			[
				'Content-Type' => 'application/xml',
			]
		);

		if ( \is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic string surfaced via get_last_multipart_error(), not echoed.
			$this->last_multipart_error = 'Request error: ' . $response->get_error_message();
			return false;
		}

		$code = \wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $code ) {
			$body_snippet = \substr( (string) \wp_remote_retrieve_body( $response ), 0, 300 );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic string surfaced via get_last_multipart_error(), not echoed.
			$this->last_multipart_error = "HTTP {$code}: {$body_snippet}";
			if ( \function_exists( 'backupridge_debug_log' ) ) {
				\backupridge_debug_log(
					\sprintf(
						'S3Provider complete_multipart_upload: key=%s upload_id=%s %s',
						$key,
						$upload_id,
						$this->last_multipart_error
					)
				);
			}
			return false;
		}

		$this->last_multipart_error = '';
		return true;
	}

	/**
	 * Abort a multipart upload.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_path Remote object key.
	 * @param string $upload_id   Upload ID.
	 * @return bool True on success.
	 */
	public function abort_multipart_upload( string $remote_path, string $upload_id ): bool {
		$key      = $this->build_object_key( $remote_path );
		$response = $this->make_request( 'DELETE', '/' . $key, [ 'uploadId' => $upload_id ] );
		$code     = \wp_remote_retrieve_response_code( $response );
		return 204 === (int) $code || 200 === (int) $code;
	}

	/**
	 * List all incomplete multipart uploads in this bucket (under the configured prefix).
	 *
	 * Calls the S3 ListMultipartUploads API. Requires s3:ListBucketMultipartUploads
	 * permission on the bucket. Supported by AWS S3 and Cloudflare R2.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array{key: string, upload_id: string, initiated: string}> List of incomplete uploads.
	 */
	public function list_incomplete_multipart_uploads(): array {
		$query  = [ 'uploads' => '' ];
		$prefix = $this->get_s3_prefix();
		if ( '' !== $prefix ) {
			$query['prefix'] = rtrim( $prefix, '/' ) . '/';
		}
		$response = $this->make_request( 'GET', '/', $query );
		$code     = (int) \wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return [];
		}
		$xml     = \wp_remote_retrieve_body( $response );
		$uploads = [];
		if ( preg_match_all( '/<Upload>(.*?)<\/Upload>/s', (string) $xml, $matches ) ) {
			foreach ( $matches[1] as $upload ) {
				$key       = '';
				$upload_id = '';
				$initiated = '';
				if ( preg_match( '/<Key>(.+?)<\/Key>/', $upload, $m ) ) {
					$key = trim( $m[1] );
				}
				if ( preg_match( '/<UploadId>(.+?)<\/UploadId>/', $upload, $m ) ) {
					$upload_id = trim( $m[1] );
				}
				if ( preg_match( '/<Initiated>(.+?)<\/Initiated>/', $upload, $m ) ) {
					$initiated = trim( $m[1] );
				}
				if ( '' !== $key && '' !== $upload_id ) {
					$uploads[] = [
						'key'       => $key,
						'upload_id' => $upload_id,
						'initiated' => $initiated,
					];
				}
			}
		}
		return $uploads;
	}

	/**
	 * Abort all incomplete multipart uploads returned by list_incomplete_multipart_uploads().
	 *
	 * Iterates the list and calls AbortMultipartUpload for each. Returns a count of
	 * how many were successfully aborted.
	 *
	 * @since 1.0.0
	 *
	 * @return int Number of uploads successfully aborted.
	 */
	public function abort_all_incomplete_multipart_uploads(): int {
		$uploads = $this->list_incomplete_multipart_uploads();
		$aborted = 0;
		foreach ( $uploads as $upload ) {
			$response = $this->make_request( 'DELETE', '/' . $upload['key'], [ 'uploadId' => $upload['upload_id'] ] );
			$code     = (int) \wp_remote_retrieve_response_code( $response );
			if ( 204 === $code || 200 === $code ) {
				++$aborted;
			}
		}
		return $aborted;
	}

	/**
	 * Make an authenticated S3 HTTP request.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $method         HTTP method.
	 * @param string               $path           URI path (starting with /).
	 * @param array<string,string> $query_params   Query parameters.
	 * @param string               $body           Request body.
	 * @param array<string,string> $extra_headers  Extra headers.
	 * @param string|null          $stream_to_file Optional. If set, stream response body to this file path (avoids loading into memory).
	 * @return array|\WP_Error Response array or WP_Error.
	 */
	private function make_request(
		string $method,
		string $path,
		array $query_params = [],
		string $body = '',
		array $extra_headers = [],
		?string $stream_to_file = null
	) {
		$path     = $this->get_request_path( $path );
		$endpoint = $this->get_endpoint();
		$region   = (string) $this->config['region'];
		$now      = gmdate( 'Ymd\THis\Z' );
		$date     = gmdate( 'Ymd' );

		// Build the full URL.
		$url = $endpoint . $path;
		if ( ! empty( $query_params ) ) {
			ksort( $query_params );
			$url .= '?' . http_build_query( $query_params, '', '&', PHP_QUERY_RFC3986 );
		}

		// Determine payload hash.
		$payload_hash = '' === $body ? hash( 'sha256', '' ) : hash( 'sha256', $body );

		// Build headers.
		$host    = wp_parse_url( $endpoint, PHP_URL_HOST );
		$headers = array_merge(
			[
				'Host'                 => $host,
				'x-amz-date'          => $now,
				'x-amz-content-sha256' => $payload_hash,
			],
			$extra_headers
		);

		// Sign the request.
		$auth_header              = $this->sign_request( $method, $path, $query_params, $headers, $payload_hash, $region, $date, $now );
		$headers['Authorization'] = $auth_header;

		// Make the request via WordPress HTTP API. Stream large downloads to file to avoid memory exhaustion.
		$args = [
			'method'  => $method,
			'headers' => $headers,
			'body'    => '' !== $body ? $body : null,
			'timeout' => null !== $stream_to_file ? 600 : 60,
		];
		if ( null !== $stream_to_file ) {
			$args['stream']   = true;
			$args['filename'] = $stream_to_file;
		}

		/**
		 * Filters the S3 request arguments before sending.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $args   Request arguments.
		 * @param string $url    Request URL.
		 * @param string $method HTTP method.
		 */
		$args = \apply_filters( 'backupridge_s3_request_args', $args, $url, $method );

		return \wp_remote_request( $url, $args );
	}

	/**
	 * Generate AWS Signature V4 Authorization header.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $method       HTTP method.
	 * @param string               $path         URI path.
	 * @param array<string,string> $query_params Query parameters.
	 * @param array<string,string> $headers      Request headers.
	 * @param string               $payload_hash SHA-256 hash of payload.
	 * @param string               $region       AWS region.
	 * @param string               $date         Date in Ymd format.
	 * @param string               $datetime     DateTime in Ymd\THis\Z format.
	 * @return string Authorization header value.
	 */
	private function sign_request(
		string $method,
		string $path,
		array $query_params,
		array $headers,
		string $payload_hash,
		string $region,
		string $date,
		string $datetime
	): string {
		// Step 1: Create canonical request.
		$canonical_uri = $path;

		// Canonical query string.
		ksort( $query_params );
		$canonical_query = http_build_query( $query_params, '', '&', PHP_QUERY_RFC3986 );

		// Canonical headers and signed headers.
		$canonical_headers = [];
		$signed_headers    = [];
		$lower_headers     = [];

		foreach ( $headers as $key => $value ) {
			$lower_key                   = strtolower( $key );
			$lower_headers[ $lower_key ] = trim( (string) $value );
		}
		ksort( $lower_headers );

		foreach ( $lower_headers as $key => $value ) {
			$canonical_headers[] = $key . ':' . $value;
			$signed_headers[]    = $key;
		}

		$canonical_headers_str = implode( "\n", $canonical_headers ) . "\n";
		$signed_headers_str    = implode( ';', $signed_headers );

		$canonical_request = implode(
			"\n",
			[
				$method,
				$canonical_uri,
				$canonical_query,
				$canonical_headers_str,
				$signed_headers_str,
				$payload_hash,
			]
		);

		// Step 2: Create string to sign.
		$scope          = $date . '/' . $region . '/' . self::SERVICE . '/aws4_request';
		$string_to_sign = implode(
			"\n",
			[
				self::ALGORITHM,
				$datetime,
				$scope,
				hash( 'sha256', $canonical_request ),
			]
		);

		// Step 3: Calculate signing key.
		$signing_key = $this->get_signing_key( $date, $region );

		// Step 4: Calculate signature.
		$signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		// Build Authorization header.
		return sprintf(
			'%s Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			self::ALGORITHM,
			$this->config['access_key'],
			$scope,
			$signed_headers_str,
			$signature
		);
	}

	/**
	 * Derive the signing key via HMAC chain.
	 *
	 * @since 1.0.0
	 *
	 * @param string $date   Date in Ymd format.
	 * @param string $region AWS region.
	 * @return string Binary signing key.
	 */
	private function get_signing_key( string $date, string $region ): string {
		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $this->config['secret_key'], true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', self::SERVICE, $k_region, true );
		return hash_hmac( 'sha256', 'aws4_request', $k_service, true );
	}

	/**
	 * Whether the client uses path-style URLs (bucket in path). True when using a custom endpoint (e.g. MinIO).
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if path-style.
	 */
	private function use_path_style(): bool {
		return ! empty( $this->config['endpoint'] );
	}

	/**
	 * Get the request path, including bucket for path-style (custom endpoint) so ListObjects and object ops hit the correct bucket.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Logical path (e.g. '/' for list, '/key' for object).
	 * @return string Path to use in the request.
	 */
	private function get_request_path( string $path ): string {
		if ( ! $this->use_path_style() ) {
			return $path;
		}
		$bucket = (string) $this->config['bucket'];
		// ListObjectsV2: path must be /bucket (bucket in path). Object ops: /bucket/key.
		if ( '/' === $path || '' === $path ) {
			return '/' . $bucket;
		}
		return '/' . $bucket . $path;
	}

	/**
	 * Get the S3 endpoint URL.
	 *
	 * Uses the configured endpoint as-is (include port when required, e.g. MinIO at :9000 or Garage at :3900).
	 * Do not guess a port: HTTPS endpoints such as Cloudflare R2 use the default TLS port.
	 *
	 * @since 1.0.0
	 *
	 * @return string Endpoint URL.
	 */
	private function get_endpoint(): string {
		if ( ! empty( $this->config['endpoint'] ) ) {
			return rtrim( (string) $this->config['endpoint'], '/' );
		}

		$bucket = (string) $this->config['bucket'];
		$region = (string) $this->config['region'];
		return "https://{$bucket}.s3.{$region}.amazonaws.com";
	}

	/**
	 * Build an object key from a relative path.
	 *
	 * If the path already starts with the configured prefix (e.g. from get_remote_path()),
	 * do not prepend it again to avoid keys like "backups/backups/file.zip".
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative_path Relative path or full path (may already include prefix).
	 * @return string Object key (no leading slash).
	 */
	private function build_object_key( string $relative_path ): string {
		$path   = ltrim( $relative_path, '/' );
		$prefix = $this->get_s3_prefix();
		if ( '' !== $prefix && str_starts_with( $path, $prefix ) ) {
			return $path;
		}
		return $prefix . $path;
	}

	/**
	 * Get the configured S3 prefix (remote_path).
	 *
	 * @since 1.0.0
	 *
	 * @return string Prefix ending with /.
	 */
	private function get_s3_prefix(): string {
		$path = (string) ( $this->config['remote_path'] ?? '/backups' );
		if ( \function_exists( 'backupridge_normalize_storage_remote_path' ) ) {
			$path = \backupridge_normalize_storage_remote_path( $path, '/backups' );
		} else {
			$path = trim( $path, '/' );
			$path = '' !== $path ? '/' . ltrim( $path, '/' ) : '/backups';
			if ( strlen( $path ) > 1 ) {
				$path = rtrim( $path, '/' );
			}
		}
		$path = trim( $path, '/' );
		return '' !== $path ? $path . '/' : '';
	}

	/**
	 * Upload a zero-byte object (used for prefix marker).
	 *
	 * @since 1.23.31
	 *
	 * @param string $key Object key relative to bucket root (no leading slash).
	 * @return bool True on success.
	 */
	private function put_empty_object( string $key ): bool {
		$response = $this->make_request(
			'PUT',
			'/' . $key,
			[],
			'',
			[
				'Content-Type'   => 'application/octet-stream',
				'Content-Length' => '0',
			]
		);
		$code     = \wp_remote_retrieve_response_code( $response );
		return 200 === (int) $code;
	}

	/**
	 * Extract the ListObjectsV2 continuation token, if the response was truncated.
	 *
	 * @since 1.29.1
	 *
	 * @param string $xml XML response body.
	 * @return string|null Next continuation token, or null when the listing is complete.
	 */
	private function extract_next_continuation_token( string $xml ): ?string {
		if ( ! preg_match( '/<IsTruncated>true<\/IsTruncated>/i', $xml ) ) {
			return null;
		}
		if ( preg_match( '/<NextContinuationToken>(.+?)<\/NextContinuationToken>/', $xml, $m ) ) {
			return trim( $m[1] );
		}
		return null;
	}

	/**
	 * Parse ListObjectsV2 XML response.
	 *
	 * @since 1.0.0
	 *
	 * @param string $xml XML response body.
	 * @return array<int, array{name: string, size: int, modified: string, key: string}> File list.
	 */
	private function parse_list_response( string $xml ): array {
		$files = [];

		// Use regex to avoid XML extension dependency. Allow optional XML namespace on Key/Size/LastModified.
		if ( preg_match_all( '/<Contents>(.*?)<\/Contents>/s', $xml, $matches ) ) {
			foreach ( $matches[1] as $content ) {
				$name     = '';
				$full_key = '';
				$size     = 0;
				$modified = '';

				if ( preg_match( '/<Key>(.+?)<\/Key>/', $content, $m ) ) {
					$full_key = trim( $m[1] );
					$name     = basename( $full_key );
				}
				if ( preg_match( '/<Size>(\d+)<\/Size>/', $content, $m ) ) {
					$size = (int) $m[1];
				}
				if ( preg_match( '/<LastModified>(.+?)<\/LastModified>/', $content, $m ) ) {
					$modified = trim( $m[1] );
				}

				if ( '' !== $name ) {
					$files[] = [
						'name'     => $name,
						'size'     => $size,
						'modified' => $modified,
						'key'      => $full_key,
					];
				}
			}
		}

		return $files;
	}

	/**
	 * Build XML body for CompleteMultipartUpload.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{PartNumber: int, ETag: string}> $parts Part list.
	 * @return string XML body.
	 */
	private function build_complete_multipart_xml( array $parts ): string {
		$xml = '<CompleteMultipartUpload>';
		foreach ( $parts as $part ) {
			$xml .= '<Part>';
			$xml .= '<PartNumber>' . (int) $part['PartNumber'] . '</PartNumber>';
			$xml .= '<ETag>' . htmlspecialchars( $part['ETag'], ENT_XML1 ) . '</ETag>';
			$xml .= '</Part>';
		}
		$xml .= '</CompleteMultipartUpload>';
		return $xml;
	}
}
