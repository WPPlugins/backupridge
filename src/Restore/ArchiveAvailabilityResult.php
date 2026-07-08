<?php
/**
 * Result of archive availability check for a backup job.
 *
 * Indicates which sources (local, remote providers) have the backup archives
 * available for restore (REST-F-002).
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Value object for archive availability check result.
 *
 * @since 1.0.0
 */
class ArchiveAvailabilityResult {

	/**
	 * All local archive files exist and are readable.
	 *
	 * @var bool
	 */
	public bool $local_available;

	/**
	 * Some but not all local archives exist.
	 *
	 * @var bool
	 */
	public bool $local_partial;

	/**
	 * Per provider_id: true if provider still configured, enabled, and has remote_archives for this job.
	 *
	 * @var array<string, bool>
	 */
	public array $remote_available;

	/**
	 * At least one source (local or remote) can provide all archives.
	 *
	 * @var bool
	 */
	public bool $any_source_available;

	/**
	 * Local file paths that are missing (from job['archives']).
	 *
	 * @var array<int, string>
	 */
	public array $missing_local_paths;

	/**
	 * Whether the uploads directory has at least one backup set (for restore from uploaded files).
	 *
	 * @var bool
	 */
	public bool $uploaded_available;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param bool                $local_available      All local archives readable.
	 * @param bool                $local_partial       Some local archives missing.
	 * @param array<string, bool> $remote_available    Per-provider availability.
	 * @param bool                $any_source_available At least one full source.
	 * @param array<int, string>  $missing_local_paths  Missing local paths.
	 * @param bool                $uploaded_available   Whether uploads dir has backup sets (default false).
	 */
	public function __construct(
		bool $local_available,
		bool $local_partial,
		array $remote_available,
		bool $any_source_available,
		array $missing_local_paths,
		bool $uploaded_available = false
	) {
		$this->local_available      = $local_available;
		$this->local_partial        = $local_partial;
		$this->remote_available     = $remote_available;
		$this->any_source_available = $any_source_available;
		$this->missing_local_paths  = $missing_local_paths;
		$this->uploaded_available   = $uploaded_available;
	}
}
