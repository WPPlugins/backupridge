<?php
/**
 * Migration job value object
 *
 * @package BackupRidge
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value object holding the state of a single migration job.
 *
 * @since 1.25.0
 */
class MigrationJob {

	/** Default chunk size: 5 MB. */
	public const DEFAULT_CHUNK_SIZE_BYTES = 5242880;

	/**
	 * Unique job identifier (UUID or similar).
	 *
	 * @var string
	 */
	public string $migration_id;

	/**
	 * Source site URL.
	 *
	 * @var string
	 */
	public string $source_url;

	/**
	 * Destination site URL.
	 *
	 * @var string
	 */
	public string $destination_url;

	/**
	 * Selected backup components.
	 *
	 * @var string[]
	 */
	public array $components;

	/**
	 * Chunk size in bytes.
	 *
	 * @var int
	 */
	public int $chunk_size_bytes;

	/**
	 * Index of last chunk sent (source side); -1 if none sent yet.
	 *
	 * @var int
	 */
	public int $last_sent_chunk;

	/**
	 * Index of last chunk received (destination side); -1 if none received yet.
	 *
	 * @var int
	 */
	public int $last_received_chunk;

	/**
	 * Job status (pending, running, completed, failed, cancelled).
	 *
	 * @var string
	 */
	public string $status;

	/**
	 * Unix timestamp when the job was created.
	 *
	 * @var int
	 */
	public int $created_at;

	/**
	 * Private constructor; use from_array() to create instances.
	 *
	 * @param string   $migration_id        Unique job identifier.
	 * @param string   $source_url          Source site URL.
	 * @param string   $destination_url     Destination site URL.
	 * @param string[] $components          Selected backup components.
	 * @param int      $chunk_size_bytes    Chunk size in bytes.
	 * @param int      $last_sent_chunk     Index of last sent chunk.
	 * @param int      $last_received_chunk Index of last received chunk.
	 * @param string   $status              Job status string.
	 * @param int      $created_at          Unix timestamp of creation.
	 */
	private function __construct(
		string $migration_id,
		string $source_url,
		string $destination_url,
		array $components,
		int $chunk_size_bytes,
		int $last_sent_chunk,
		int $last_received_chunk,
		string $status,
		int $created_at
	) {
		$this->migration_id        = $migration_id;
		$this->source_url          = $source_url;
		$this->destination_url     = $destination_url;
		$this->components          = $components;
		$this->chunk_size_bytes    = $chunk_size_bytes;
		$this->last_sent_chunk     = $last_sent_chunk;
		$this->last_received_chunk = $last_received_chunk;
		$this->status              = $status;
		$this->created_at          = $created_at;
	}

	/**
	 * Create from a persisted array (e.g. from get_option).
	 *
	 * @param array<string,mixed> $data Stored data array.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		return new self(
			(string) ( $data['migration_id'] ?? '' ),
			(string) ( $data['source_url'] ?? '' ),
			(string) ( $data['destination_url'] ?? '' ),
			(array) ( $data['components'] ?? [] ),
			(int) ( $data['chunk_size_bytes'] ?? self::DEFAULT_CHUNK_SIZE_BYTES ),
			(int) ( $data['last_sent_chunk'] ?? -1 ),
			(int) ( $data['last_received_chunk'] ?? -1 ),
			(string) ( $data['status'] ?? 'pending' ),
			(int) ( $data['created_at'] ?? time() )
		);
	}

	/**
	 * Serialize to array for storage.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return [
			'migration_id'        => $this->migration_id,
			'source_url'          => $this->source_url,
			'destination_url'     => $this->destination_url,
			'components'          => $this->components,
			'chunk_size_bytes'    => $this->chunk_size_bytes,
			'last_sent_chunk'     => $this->last_sent_chunk,
			'last_received_chunk' => $this->last_received_chunk,
			'status'              => $this->status,
			'created_at'          => $this->created_at,
		];
	}

	/**
	 * Return a copy with a new status.
	 *
	 * @param string $status New status.
	 * @return self
	 */
	public function with_status( string $status ): self {
		$data           = $this->to_array();
		$data['status'] = $status;
		return self::from_array( $data );
	}

	/**
	 * Return a copy with the last sent chunk index updated.
	 *
	 * @param int $index Chunk index.
	 * @return self
	 */
	public function with_last_sent_chunk( int $index ): self {
		$data                    = $this->to_array();
		$data['last_sent_chunk'] = $index;
		return self::from_array( $data );
	}

	/**
	 * Return a copy with the last received chunk index updated.
	 *
	 * @param int $index Chunk index.
	 * @return self
	 */
	public function with_last_received_chunk( int $index ): self {
		$data                        = $this->to_array();
		$data['last_received_chunk'] = $index;
		return self::from_array( $data );
	}
}
