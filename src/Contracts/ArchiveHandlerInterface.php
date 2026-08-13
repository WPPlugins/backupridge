<?php
/**
 * Archive handler interface
 *
 * Defines the contract for archive handlers.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Interface for archive handlers
 *
 *
 * @since 1.0.0
 */
interface ArchiveHandlerInterface {

	/**
	 * Open an archive file for writing
	 *
	 * @param string $file_path Path to the archive file.
	 * @return void
	 */
	public function open( string $file_path ): void;

	/**
	 * Add a file to the archive
	 *
	 * A source file that no longer exists between the caller's scan and this call
	 * (deleted, rotated, or otherwise vanished) is skipped rather than treated as
	 * an error: this is a normal race on a busy site, not archive corruption.
	 * The return value is how the caller distinguishes a skip from a real write,
	 * so it can count "added to archive" separately from "iterated" (#471).
	 *
	 * @param string $source_path   Path to the source file.
	 * @param string $archive_path  Path within the archive.
	 * @param bool   $compress      Whether to compress the file.
	 * @return bool True if the file was written to the archive, false if it was
	 *              skipped because the source no longer exists.
	 */
	public function add_file( string $source_path, string $archive_path, bool $compress = true ): bool;

	/**
	 * Add string content to the archive
	 *
	 * @param string $content       Content to add.
	 * @param string $archive_path Path within the archive.
	 * @param bool   $compress     Whether to compress the content.
	 * @return void
	 */
	public function add_string( string $content, string $archive_path, bool $compress = true ): void;

	/**
	 * Close the archive
	 *
	 * @return void
	 */
	public function close(): void;

	/**
	 * Get the total size of the archive(s)
	 *
	 * @return int Size in bytes.
	 */
	public function get_size(): int;

	/**
	 * Current part file size on disk (for split checks; uses the same path as end_batch size check).
	 *
	 * @return int Size in bytes.
	 */
	public function get_current_part_disk_size(): int;

	/**
	 * Get the number of archive parts
	 *
	 * @return int Number of parts.
	 */
	public function get_part_count(): int;

	/**
	 * Get paths to all archive parts
	 *
	 * @return string[] Array of file paths.
	 */
	public function get_all_part_paths(): array;

	/**
	 * End-of-batch callback for close-then-check splitting
	 *
	 * Called periodically (e.g., every 50 files) to close the archive, check its
	 * compressed size on disk, and either reopen for append or open a new part.
	 *
	 * @return void
	 */
	public function end_batch(): void;

	/**
	 * Force rotation to a new part regardless of the size-based split decision
	 *
	 * Closes the current part once and opens the next one. Escape hatch for a part
	 * whose estimated close no longer fits even a fresh slice's usable time budget:
	 * reopening it for append would pay a full-part rewrite every slice while
	 * committing almost nothing, the #545 livelock. Rotating caps that cost at one
	 * final close and guarantees forward progress on a fresh, small part.
	 *
	 * @return void
	 */
	public function rotate_part(): void;

	/**
	 * Reopen the archive for resumption after a timeout or new request
	 *
	 * When the backup resumes in a new request, the handler is a fresh instance.
	 * This method restores the handler state to the given part so appending can continue.
	 *
	 * @param string $base_path   Base archive path (same as passed to open() for part 1).
	 * @param int    $part_number Current part number (1-based) to reopen for append.
	 * @return void
	 */
	public function reopen_for_resumption( string $base_path, int $part_number ): void;

	/**
	 * Resume onto a brand-new part, leaving the completed part untouched on disk
	 *
	 * The O(1) alternative to reopen_for_resumption() for handlers whose reopen is
	 * O(part size) — PclZip rewrites the whole part in pure PHP before a single new
	 * file can be added. Once that fixed cost outgrows a slice's time budget the job
	 * can never converge, because every slice is killed inside the reopen having
	 * committed nothing (#724). A caller that can tell ahead of time that reopening
	 * this part would consume the slice calls this instead: nothing about part N is
	 * read or rewritten, and appending continues on part N+1.
	 *
	 * Handlers whose reopen is already cheap (ZipArchive) behave identically either
	 * way; the choice is the caller's, made from the part's size on disk.
	 *
	 * @param string $base_path             Base archive path (same as passed to open() for part 1).
	 * @param int    $completed_part_number Part number (1-based) that is finished on disk. The
	 *                                      next part is opened after it; values below 1 are
	 *                                      treated as part 1, matching reopen_for_resumption().
	 * @return void
	 */
	public function resume_with_new_part( string $base_path, int $completed_part_number ): void;

	/**
	 * Tighten (or relax) the part-size ceiling used by the close-then-check split
	 * decision, for the current slice only.
	 *
	 * Callers recompute this once per slice from measured close throughput and the
	 * slice's own time budget, since the effective cost of a full-part rewrite grows
	 * with the part and a fixed user-configured ceiling has no way to account for
	 * that (#518). Not persisted; a fresh handler instance in a later slice starts
	 * from the constructor's max size again until this is called.
	 *
	 * @param int $max_size_bytes New part-size ceiling in bytes (0 = unlimited).
	 * @return void
	 */
	public function set_max_size( int $max_size_bytes ): void;

	/**
	 * Count entries in a finished archive part, read-only.
	 *
	 * Used to verify a finalized archive actually contains what was tracked as added,
	 * so a concurrent-write or transfer bug produces a loud failure instead of a
	 * false "completed successfully" over a silently truncated archive.
	 *
	 * @param string $part_path Path to a finished (closed) archive part.
	 * @return int Entry count, or -1 if it could not be determined on this host.
	 */
	public function count_entries( string $part_path ): int;

	/**
	 * Number of entries the part currently held open already contains, including
	 * adds made in this session that have not been committed to disk yet.
	 *
	 * Adding an entry name that the open part already holds does not create a second
	 * entry -- the writer replaces the existing one and reports success. A resumption
	 * that re-archives work a killed slice had already written therefore increments
	 * the caller's "files added" tally without increasing the archive's entry count,
	 * which the finalized-archive verification would otherwise read as a missing entry
	 * and fail an intact backup over (#735). Callers compare this before and after an
	 * add to tell a new entry from a replacement.
	 *
	 * @return int Entry count in the open part, or -1 when no part is open or the
	 *             handler cannot report it (in which case the caller must not assume
	 *             either outcome).
	 */
	public function get_open_part_entry_count(): int;

	/**
	 * List entry names in a finished archive part, read-only.
	 *
	 * Sibling to count_entries() (#885): an integer count cannot distinguish "every
	 * file present once" from "one file present N times" -- N duplicate entries
	 * mask N missing ones behind an identical total. Callers use this to verify
	 * identity (which names are actually present) rather than just quantity.
	 *
	 * @param string $part_path Path to a finished (closed) archive part.
	 * @return array<int, string>|null Entry names, or null if they could not be
	 *              determined on this host -- callers must skip identity
	 *              verification entirely in that case, the same as count_entries()'s
	 *              -1 sentinel, rather than risk a false failure from an
	 *              inconclusive read.
	 */
	public function list_entry_names( string $part_path ): ?array;
}
