<?php
/**
 * Single source of truth for archive part file naming
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Archive;

defined( 'ABSPATH' ) || exit;

/**
 * Computes the on-disk path of a given archive part from a base path.
 *
 * Shared by SplittingTrait (the handlers' actual write path) and FileBackup
 * (which has to probe a part's size/existence before an archive handler is
 * open) so the two naming rules cannot drift apart (#1312).
 *
 * @since 1.0.0
 */
final class PartPathNaming {

	/**
	 * Path of a given part relative to a base path.
	 *
	 * Part 1 is the base path itself. Later parts carry a ".partN" infix
	 * inserted before the base path's extension (if any) -- e.g. base path
	 * "name.zip.building" (a ".building" path a handler was opened with)
	 * yields part 2 as "name.zip.part2.building".
	 *
	 * @param string $base_path Base path parts are derived from.
	 * @param int    $part      Part number (1-based).
	 * @return string Path to that part.
	 */
	public static function for_part( string $base_path, int $part ): string {
		if ( $part <= 1 ) {
			return $base_path;
		}

		$info = \pathinfo( $base_path );
		$ext  = \array_key_exists( 'extension', $info ) && '' !== (string) $info['extension'] ? '.' . $info['extension'] : '';
		return $info['dirname'] . '/' . $info['filename'] . '.part' . $part . $ext;
	}
}
