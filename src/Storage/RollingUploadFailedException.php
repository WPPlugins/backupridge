<?php
/**
 * Rolling-upload failure marker (#1095)
 *
 * Thrown when an archive part cannot be confirmed uploaded to every configured remote
 * destination during rolling (low-disk) upload mode. Unlike a normal upload-phase
 * failure -- where the complete local archive survives and only the upload needs a
 * retry -- rolling mode has already deleted earlier parts once they were confirmed
 * uploaded, so a mid-run failure here means no complete backup exists anywhere. This
 * must fail the job loudly rather than continue, per the "abort loudly on the first
 * unrecoverable per-part upload failure" design constraint from the originating issue.
 *
 * @package BackupRidge
 * @since 1.40.0
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Class RollingUploadFailedException
 *
 * @since 1.40.0
 */
class RollingUploadFailedException extends \RuntimeException {

	/**
	 * Archive part path that could not be confirmed uploaded everywhere.
	 *
	 * @var string
	 */
	private string $part_path;

	/**
	 * Provider ID => failure message, for destinations that did not confirm this part.
	 *
	 * @var array<string, string>
	 */
	private array $failures;

	/**
	 * Construct the exception.
	 *
	 * @since 1.40.0
	 *
	 * @param string                $message   Exception message.
	 * @param string                $part_path Archive part path that failed.
	 * @param array<string, string> $failures  Provider ID => failure message.
	 */
	public function __construct( string $message, string $part_path, array $failures ) {
		parent::__construct( $message );
		$this->part_path = $part_path;
		$this->failures  = $failures;
	}

	/**
	 * Get the archive part path that could not be confirmed uploaded everywhere.
	 *
	 * @since 1.40.0
	 * @return string Archive part path.
	 */
	public function get_part_path(): string {
		return $this->part_path;
	}

	/**
	 * Get the per-provider failure messages.
	 *
	 * @since 1.40.0
	 * @return array<string, string> Provider ID => failure message.
	 */
	public function get_failures(): array {
		return $this->failures;
	}
}
