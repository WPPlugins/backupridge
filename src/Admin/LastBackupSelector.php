<?php
/**
 * Picks the job the dashboard "Last Backup" status bar shows.
 *
 * One selector for both writers of the bar: the first render
 * (AdminPage::get_dashboard_data()) and every History list response
 * (BackupListAjaxHandler::handle_get_backup_list()), so the bar never depends
 * on the History table's sort, filter or page (#1349).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Newest complete / complete_with_warnings job, in the one `last_backup` shape.
 */
class LastBackupSelector {

	/**
	 * Statuses that count as a finished backup.
	 *
	 * @var string[]
	 */
	private const COMPLETE_STATUSES = [ 'complete', 'complete_with_warnings' ];

	/**
	 * Select the newest finished job from raw job records.
	 *
	 * @param array<int, array<string, mixed>> $jobs Raw jobs from TaskManager, in any order.
	 * @return array{id: string, date: int, status: string, size_bytes: int, archive_count: int, duration_sec: int}|null
	 */
	public static function select( array $jobs ): ?array {
		$newest = null;
		foreach ( $jobs as $job ) {
			if ( ! \in_array( $job['status'] ?? '', self::COMPLETE_STATUSES, true ) ) {
				continue;
			}
			if ( null === $newest || (int) ( $job['created_at'] ?? 0 ) > (int) ( $newest['created_at'] ?? 0 ) ) {
				$newest = $job;
			}
		}
		if ( null === $newest ) {
			return null;
		}

		$created = (int) ( $newest['created_at'] ?? 0 );
		// completed_at is immune to metadata-only updates (e.g. pin/unpin) that also bump
		// updated_at (#800); older jobs fall back to updated_at, then created_at.
		$completed = (int) ( $newest['completed_at'] ?? ( $newest['updated_at'] ?? $created ) );

		$size     = 0;
		$count    = 0;
		$archives = $newest['archives'] ?? [];
		if ( empty( $archives ) && ! empty( $newest['archive_path'] ) && \is_string( $newest['archive_path'] ) ) {
			$archives = [ $newest['archive_path'] ];
		}
		foreach ( \array_unique( \array_filter( (array) $archives, 'is_string' ) ) as $path ) {
			if ( \file_exists( $path ) ) {
				$size += (int) \filesize( $path );
				++$count;
			}
		}
		// Same fallbacks as the History table: a remote-only job, or a host that reports 0
		// bytes for a local file, uses the persisted total.
		if ( 0 === $size && (int) ( $newest['archive_total_bytes'] ?? 0 ) > 0 ) {
			$remote = $newest['remote_archives'] ?? [];
			if ( $count > 0 || ( ! empty( $remote ) && \is_array( $remote ) ) ) {
				$size = (int) $newest['archive_total_bytes'];
			}
		}

		return [
			'id'            => (string) ( $newest['id'] ?? '' ),
			'date'          => $completed,
			'status'        => (string) $newest['status'],
			'size_bytes'    => $size,
			'archive_count' => $count,
			'duration_sec'  => \max( 0, $completed - $created ),
		];
	}
}
