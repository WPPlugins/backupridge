<?php
/**
 * Chunked migration assembler — destination-side chunk assembly.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Direct I/O required for binary chunk assembly.

/**
 * Assembles incoming binary chunks into a complete archive on the destination site.
 *
 * Chunks are appended to {migration_id}.part; on last chunk the file is renamed
 * to {migration_id}.archive.  Each received chunk index is tracked in a sidecar
 * {migration_id}.idx option so duplicate chunks can be silently dropped.
 *
 * @since 1.25.0
 */
class ChunkedMigrationAssembler {

	/**
	 * Default upper bound on chunk_total (defense against unbounded loops/state).
	 *
	 * @var int
	 */
	private const DEFAULT_MAX_CHUNK_TOTAL = 100000;

	/**
	 * Default upper bound on total assembled bytes per migration id (disk-exhaustion guard).
	 *
	 * @var int
	 */
	private const DEFAULT_MAX_ASSEMBLED_BYTES = 107374182400; // 100 GB.

	/**
	 * Base directory for assembly files.
	 *
	 * @var string
	 */
	private string $base_dir;

	/**
	 * Constructor.
	 *
	 * Creates the base directory if it does not exist.
	 *
	 * @param string $base_dir Writable directory for temp assembly files.
	 */
	public function __construct( string $base_dir ) {
		$this->base_dir = rtrim( $base_dir, '/\\' );
		if ( ! is_dir( $this->base_dir ) ) {
			if ( \function_exists( 'wp_mkdir_p' ) ) {
				\wp_mkdir_p( $this->base_dir );
			} else {
				mkdir( $this->base_dir, 0755, true );
			}
		}
	}

	/**
	 * Append one chunk to the assembly file.
	 *
	 * Duplicate chunk indexes are silently dropped.  When the last chunk is
	 * received the .part file is renamed to .archive.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @param int    $chunk_index  Zero-based chunk index.
	 * @param int    $chunk_total  Total number of chunks.
	 * @param string $chunk_data   Raw binary chunk bytes.
	 * @return bool True when the chunk was accepted; false when rejected (bound exceeded).
	 */
	public function append_chunk(
		string $migration_id,
		int $chunk_index,
		int $chunk_total,
		string $chunk_data
	): bool {
		if ( $chunk_total < 1 || $chunk_total > $this->max_chunk_total() ) {
			return false;
		}

		$received = $this->load_received_indexes( $migration_id );

		if ( in_array( $chunk_index, $received, true ) ) {
			return true;
		}

		$part_path     = $this->part_path( $migration_id );
		$existing_size = file_exists( $part_path ) ? (int) filesize( $part_path ) : 0;
		if ( $existing_size + strlen( $chunk_data ) > $this->max_assembled_bytes() ) {
			return false;
		}

		$mode = ( 0 === $chunk_index && ! file_exists( $part_path ) ) ? 'wb' : 'ab';
		$fh   = fopen( $part_path, $mode );
		if ( false !== $fh ) {
			fwrite( $fh, $chunk_data );
			fclose( $fh );
		}

		$received[] = $chunk_index;
		$this->save_received_indexes( $migration_id, $received );

		if ( count( $received ) >= $chunk_total ) {
			$archive_path = $this->archive_path( $migration_id );
			if ( file_exists( $part_path ) ) {
				rename( $part_path, $archive_path );
			}
			$this->delete_index_file( $migration_id );
		}

		return true;
	}

	/**
	 * Return true if all chunks have been received and the archive file exists.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return bool
	 */
	public function is_complete( string $migration_id ): bool {
		return file_exists( $this->archive_path( $migration_id ) );
	}

	/**
	 * Return the final assembled archive path.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return string
	 */
	public function get_archive_path( string $migration_id ): string {
		return $this->archive_path( $migration_id );
	}

	/**
	 * Verify a chunk's SHA-256 checksum.
	 *
	 * @param string $data     Raw chunk bytes.
	 * @param string $checksum Expected SHA-256 hex string.
	 * @return bool
	 */
	public function verify_checksum( string $data, string $checksum ): bool {
		return hash_equals( hash( 'sha256', $data ), $checksum );
	}

	/**
	 * Return the number of chunks received so far for a migration.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return int
	 */
	public function get_received_chunk_count( string $migration_id ): int {
		if ( $this->is_complete( $migration_id ) ) {
			return -1;
		}
		return count( $this->load_received_indexes( $migration_id ) );
	}

	/**
	 * Remove all assembly files for a migration (part, archive, index).
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return void
	 */
	public function cleanup( string $migration_id ): void {
		$paths = [
			$this->part_path( $migration_id ),
			$this->archive_path( $migration_id ),
			$this->index_path( $migration_id ),
		];
		foreach ( $paths as $path ) {
			if ( file_exists( $path ) ) {
				unlink( $path );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Path to the in-progress .part file.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return string
	 */
	private function part_path( string $migration_id ): string {
		return $this->base_dir . '/' . basename( $migration_id ) . '.part';
	}

	/**
	 * Path to the finalized .archive file.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return string
	 */
	private function archive_path( string $migration_id ): string {
		return $this->base_dir . '/' . basename( $migration_id ) . '.archive';
	}

	/**
	 * Path to the received-indexes sidecar file.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return string
	 */
	private function index_path( string $migration_id ): string {
		return $this->base_dir . '/' . basename( $migration_id ) . '.idx';
	}

	/**
	 * Upper bound on chunk_total, filterable for unusually large migrations.
	 *
	 * @return int
	 */
	private function max_chunk_total(): int {
		return (int) apply_filters( 'backupridge_migration_max_chunk_total', self::DEFAULT_MAX_CHUNK_TOTAL );
	}

	/**
	 * Upper bound on total assembled bytes per migration id, filterable for unusually large migrations.
	 *
	 * @return int
	 */
	private function max_assembled_bytes(): int {
		return (int) apply_filters( 'backupridge_migration_max_assembled_bytes', self::DEFAULT_MAX_ASSEMBLED_BYTES );
	}

	/**
	 * Load the list of already-received chunk indexes.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return int[]
	 */
	private function load_received_indexes( string $migration_id ): array {
		$path = $this->index_path( $migration_id );
		if ( ! file_exists( $path ) ) {
			return [];
		}
		$raw = file_get_contents( $path );
		if ( '' === $raw || false === $raw ) {
			return [];
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Persist the list of received chunk indexes to disk.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @param int[]  $indexes      Received chunk index list.
	 * @return void
	 */
	private function save_received_indexes( string $migration_id, array $indexes ): void {
		file_put_contents( $this->index_path( $migration_id ), (string) json_encode( $indexes ) );
	}

	/**
	 * Delete the index sidecar file.
	 *
	 * @param string $migration_id Unique migration identifier.
	 * @return void
	 */
	private function delete_index_file( string $migration_id ): void {
		$path = $this->index_path( $migration_id );
		if ( file_exists( $path ) ) {
			unlink( $path );
		}
	}
}
