<?php
/**
 * Disk-full failure marker (#1096)
 *
 * Thrown instead of a generic \RuntimeException at the specific write/close/transfer
 * target volume), so format_failure_message() and ErrorHandler::categorize() can give
 * the condition a distinct, actionable message and log category instead of surfacing a
 * raw libzip/filesystem error string. Also a signal to the caller: unlike a transient
 * write failure, this is never worth retrying via schedule_resumption() -- the disk
 * will not un-fill itself between resumption slices.
 *
 * @package BackupRidge
 * @since 1.39.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Class DiskFullException
 *
 * @since 1.39.0
 */
class DiskFullException extends \RuntimeException {

	/**
	 * Directory on the volume that was found near-full.
	 *
	 * @var string
	 */
	private string $volume_path;

	/**
	 * determine it.
	 *
	 * @var int|null
	 */
	private ?int $free_bytes;

	/**
	 * Construct the exception.
	 *
	 * @since 1.39.0
	 *
	 * @param string   $message     Exception message.
	 * @param string   $volume_path Directory on the volume that was found near-full.
	 */
	public function __construct( string $message, string $volume_path, ?int $free_bytes ) {
		parent::__construct( $message );
		$this->volume_path = $volume_path;
		$this->free_bytes  = $free_bytes;
	}

	/**
	 * Get the directory on the volume that was found near-full.
	 *
	 * @since 1.39.0
	 * @return string Directory on the volume that was found near-full.
	 */
	public function get_volume_path(): string {
		return $this->volume_path;
	}

	/**
	 *
	 * @since 1.39.0
	 */
	public function get_free_bytes(): ?int {
		return $this->free_bytes;
	}
}
