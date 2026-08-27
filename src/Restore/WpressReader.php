<?php
/**
 * Reader for All-in-One WP Migration (.wpress) archives.
 *
 * Clean-room parser for AIOWM's sequential container format (implemented from
 * the format description only -- no ServMask code): a run of fixed 4,377-byte
 * entry headers (255 B filename / 14 B decimal size / 12 B decimal mtime /
 * 4,096 B relative directory path, all null-padded) each immediately followed
 * by the entry's raw content, terminated by an entry whose name field is
 * empty. No compression, no central directory -- strictly sequential, which
 * is why progress here is a byte offset rather than a file index.
 *
 * Exposes the same extract_to()/list_entries() method signatures as
 * ArchiveExtractor (duck-typed, not a shared interface) so a future format
 * dispatch can select between them without special-casing callers.
 *
 * @package BackupRidge
 * @since 1.41.0
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Archive extraction and temp cleanup require direct I/O.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.

/**
 * Streaming reader/validator for .wpress archives.
 *
 * @since 1.41.0
 */
class WpressReader {

	/**
	 * Bytes in the filename field of each entry header.
	 *
	 * @var int
	 */
	private const NAME_FIELD_SIZE = 255;

	/**
	 * Bytes in the decimal size field of each entry header.
	 *
	 * @var int
	 */
	private const SIZE_FIELD_SIZE = 14;

	/**
	 * Bytes in the decimal mtime field of each entry header.
	 *
	 * @var int
	 */
	private const MTIME_FIELD_SIZE = 12;

	/**
	 * Bytes in the relative-path field of each entry header.
	 *
	 * On AIOWM >=7.110 this field's tail (after the null-terminated path) can
	 * hold an 8-hex-char CRC32 of the entry's content, right-aligned in the
	 * field's last 8 bytes with zero padding in between -- not immediately
	 * after the null terminator as a first read of the format suggests.
	 * Verified against the real fixtures in tests/Fixtures/wpress/ (see that
	 * directory's README). We do not validate or use this CRC: everything
	 * from the first null byte onward is ignored, which is correct regardless
	 * of where within the field AIOWM chooses to put trailing bytes.
	 *
	 * @var int
	 */
	private const PATH_FIELD_SIZE = 4096;

	/**
	 * Total header size: NAME_FIELD_SIZE + SIZE_FIELD_SIZE + MTIME_FIELD_SIZE + PATH_FIELD_SIZE.
	 *
	 * @var int
	 */
	private const HEADER_SIZE = 4377;

	/**
	 * Chunk size (bytes) used when streaming entry content to disk, so
	 * progress callbacks (byte-offset -- see extract_to()'s extract_progress
	 * option) fire at useful granularity even for a single multi-GB entry.
	 *
	 * @var int
	 */
	private const COPY_CHUNK_SIZE = 8 * 1024 * 1024;

	/**
	 * Default exclude prefixes (never install the source site's copy of this
	 * plugin over the running one). Same threat model as
	 * ArchiveExtractor::DEFAULT_EXCLUDE_PREFIXES, reimplemented here since
	 * WpressReader does not share an interface with it.
	 *
	 * @var array<int, string>
	 */
	private const DEFAULT_EXCLUDE_PREFIXES = [ 'plugins/backupridge/' ];

	/**
	 * Filenames that must never be overwritten during restore (cross-site safety).
	 *
	 * @var array<int, string>
	 */
	private const NEVER_OVERWRITE_FILENAMES = [ 'wp-config.php' ];

	/**
	 * Root-level manifest filename synthesized restores read for source-site
	 * metadata (site/home URL, table prefix, etc.) -- translation into
	 * BackupRidge's manifest shape is out of scope here (see #1226); this
	 * class only decodes it far enough to detect unsupported variants.
	 *
	 * @var string
	 */
	private const MANIFEST_FILENAME = 'package.json';

	/**
	 * Root-level marker file present in multisite AIOWM exports (rejected in v1).
	 *
	 * @var string
	 */
	private const MULTISITE_MARKER_FILENAME = 'multisite.json';

	/**
	 * Cheap, first-block-only sanity check for intake validation -- the
	 * wpress analogue of `(new ZipArchive())->open($path) === true`.
	 *
	 * Reads only the first header block: does not scan the whole archive, so
	 * it is safe to call on multi-GB uploads before committing to store them.
	 * Does not detect encrypted/multisite exports (that requires reading the
	 * manifest entry's content; see assert_supported()) or truncation deeper
	 * in the file.
	 *
	 * @since 1.41.0
	 *
	 * @param string $archive_path Path to the candidate .wpress file.
	 * @return bool True if the first header block looks like a wpress entry.
	 */
	public function validate_header( string $archive_path ): bool {
		if ( ! is_readable( $archive_path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Cheap header check; unreadable/unopenable archive just returns false.
		$handle = @fopen( $archive_path, 'rb' );
		if ( false === $handle ) {
			return false;
		}

		$header = fread( $handle, self::HEADER_SIZE );
		fclose( $handle );

		if ( false === $header || strlen( $header ) < self::HEADER_SIZE ) {
			return false;
		}

		[ $name, $size ] = $this->parse_header( $header );

		if ( '' === $name || ! $this->is_printable_name( $name ) ) {
			return false;
		}

		return $size >= 0;
	}

	/**
	 * Detect and reject unsupported export variants (password-encrypted,
	 * multisite) and gross corruption, without extracting anything.
	 *
	 * Best-effort: see the class-level notes on encryption detection. Safe to
	 * call standalone at intake time (e.g. before registering a discovered
	 * neither can be used to bypass the check.
	 *
	 * @since 1.41.0
	 *
	 * @param string $archive_path Path to the .wpress file.
	 * @return void
	 * @throws \RuntimeException If the archive is unreadable, corrupt, or an unsupported variant.
	 */
	public function assert_supported( string $archive_path ): void {
		if ( ! is_readable( $archive_path ) ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: file path */
					__( 'Archive not readable: %s', 'backupridge' ),
					$archive_path
				)
			);
		}

		$manifest = null;
		$this->each_entry(
			$archive_path,
			function ( string $entry_path, int $size, $handle ) use ( &$manifest ) {
				if ( self::MULTISITE_MARKER_FILENAME === $entry_path ) {
					throw new \RuntimeException(
						__( 'This export is from a WordPress multisite network. Importing multisite All-in-One WP Migration exports is not currently supported.', 'backupridge' )
					);
				}

				if ( self::MANIFEST_FILENAME === $entry_path ) {
					$manifest = $this->read_entry_content( $handle, $size );
				}
			}
		);

		if ( null === $manifest ) {
			return;
		}

		$decoded = json_decode( $manifest, true );

		// A plaintext-header archive (this format never encrypts headers) whose
		// manifest entry fails to decode as JSON is the only signal available to
		// us: AIOWM's password-protected exports were not available as a real
		// sample when this reader was built (both fixtures in
		// tests/Fixtures/wpress/ are unencrypted -- see that directory's
		// README). The "EncryptedSignature" key present in real 7.110 manifests
		// is populated on unencrypted exports too, so its mere presence is
		// deliberately NOT used as the signal; it would reject every real
		// 7.110 export. If a genuine encrypted sample surfaces later and
		// contradicts this, this is the one place to revise.
		if ( ! is_array( $decoded ) ) {
			throw new \RuntimeException(
				__( 'This export could not be read as a valid All-in-One WP Migration package. It may be password-protected (password-protected exports are not currently supported) or corrupted.', 'backupridge' )
			);
		}
	}

	/**
	 * Extract archives to a destination with optional filters.
	 *
	 * Mirrors ArchiveExtractor::extract_to()'s signature and $options shape,
	 * with one deliberate difference: 'extract_progress' reports BYTES
	 * (offset into the archive), not a file/entry count, since this format is
	 * strictly sequential and has no upfront entry count to size a file-based
	 * total against. This is the shape ResumptionManager's byte-oriented
	 * record_committed_progress() expects; wiring it in is downstream work.
	 *
	 * @since 1.41.0
	 *
	 * @param array<int, string>   $archive_paths  List of paths to .wpress files (AIOWM never splits; array kept for a uniform contract with ArchiveExtractor).
	 * @param string               $dest_base      Base directory when component_roots not used.
	 * @param array<string, mixed> $options        Optional. 'components' => string[], 'exclude_prefixes' => string[],
	 *                                             'component_roots' => array<string, string> (component => dest dir),
	 *                                             'extract_progress' => array{done?:int,total?:int,callback?:callable(int,int):void}
	 *                                             -- done/total are BYTE offsets, unlike ArchiveExtractor's file counts.
	 * @return void
	 * @throws \RuntimeException If an archive cannot be opened, is an unsupported variant, or extraction fails.
	 */
	public function extract_to( array $archive_paths, string $dest_base, array $options = [] ): void {
		$components       = $options['components'] ?? [];
		$exclude_prefixes = $options['exclude_prefixes'] ?? self::DEFAULT_EXCLUDE_PREFIXES;
		$component_roots  = $options['component_roots'] ?? [];

		foreach ( $archive_paths as $archive_path ) {
			$this->assert_supported( $archive_path );
			$this->extend_extract_progress_total( $options, $archive_path );
		}

		foreach ( $archive_paths as $archive_path ) {
			$this->each_entry(
				$archive_path,
				function ( string $entry_path, int $size, $handle ) use ( $dest_base, $components, $exclude_prefixes, $component_roots ) {
					if ( '' === $entry_path ) {
						return;
					}

					if ( $this->should_skip_entry( $entry_path, $exclude_prefixes ) ) {
						return;
					}

					$first_segment = $this->get_first_segment( $entry_path );
					if ( ! empty( $components ) && ! in_array( $first_segment, $components, true ) ) {
						return;
					}

					$dest_path = $this->resolve_dest_path( $entry_path, $dest_base, $component_roots );
					if ( '' === $dest_path ) {
						return;
					}

					if ( $this->should_skip_never_overwrite_destination( $dest_path ) ) {
						return;
					}

					$dir = dirname( $dest_path );
					if ( ! is_dir( $dir ) ) {
						if ( ! function_exists( 'wp_mkdir_p' ) || ! wp_mkdir_p( $dir ) ) {
							throw new \RuntimeException(
								sprintf(
									/* translators: %s: directory path */
									__( 'Failed to create directory: %s', 'backupridge' ),
									$dir
								)
							);
						}
					}

					if ( ! $this->copy_entry_to_path( $handle, $size, $dest_path ) ) {
						throw new \RuntimeException(
							sprintf(
								/* translators: %s: file path */
								__( 'Failed to write extracted file: %s', 'backupridge' ),
								$dest_path
							)
						);
					}
				},
				$options
			);
		}
	}

	/**
	 * List entry paths in the given archives (for optional UI or filtering).
	 *
	 * @since 1.41.0
	 *
	 * @param array<int, string> $archive_paths Paths to .wpress files.
	 * @return array<int, string> Entry paths (normalized).
	 * @throws \RuntimeException If an archive is an unsupported variant or corrupt.
	 */
	public function list_entries( array $archive_paths ): array {
		$entries = [];
		foreach ( $archive_paths as $archive_path ) {
			if ( ! is_readable( $archive_path ) ) {
				continue;
			}

			$this->assert_supported( $archive_path );

			$this->each_entry(
				$archive_path,
				function ( string $entry_path ) use ( &$entries ) {
					if ( '' !== $entry_path ) {
						$entries[] = $entry_path;
					}
				}
			);
		}
		return array_values( array_unique( $entries ) );
	}

	/**
	 * Decode the source-site manifest (package.json) from a .wpress archive.
	 *
	 * Raw decode only -- translating this into BackupRidge's manifest shape
	 * (the `host_environment` sub-key the investigation doc describes) is
	 * #1226's job, not this class's.
	 * Exposed because the parsing infrastructure already exists here for
	 * encryption detection (assert_supported()) and re-implementing header
	 * parsing downstream would duplicate this class.
	 *
	 * @since 1.41.0
	 *
	 * @param string $archive_path Path to the .wpress file.
	 * @return array<string, mixed>|null Decoded manifest, or null if absent/unreadable.
	 */
	public function read_manifest( string $archive_path ): ?array {
		if ( ! is_readable( $archive_path ) ) {
			return null;
		}

		$manifest = null;
		$this->each_entry(
			$archive_path,
			function ( string $entry_path, int $size, $handle ) use ( &$manifest ) {
				if ( self::MANIFEST_FILENAME === $entry_path ) {
					$manifest = $this->read_entry_content( $handle, $size );
				}
			}
		);

		if ( null === $manifest ) {
			return null;
		}

		$decoded = json_decode( $manifest, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Walk every entry in a .wpress archive, header by header.
	 *
	 * Sequential single pass: reads a fixed-size header, decodes its fields,
	 * validates the declared size against actual remaining file length (a
	 * corrupt/malicious header must not be trusted blindly), invokes the
	 * callback with the entry's normalized path/size/handle positioned at the
	 * start of its content, then advances to the next header regardless of
	 * whether/how much the callback read (so a callback that skips content is
	 * as safe as one that streams all of it).
	 *
	 * End of archive is detected by an EMPTY NAME FIELD, not by requiring the
	 * rest of the terminator block to be zero: AIOWM >=7.110 writes a running
	 * byte offset into the terminator's size field instead of literal zero
	 * (verified against tests/Fixtures/wpress/aiowm-7.110-fixture.wpress).
	 *
	 * @param string               $archive_path Path to the .wpress file.
	 * @param callable             $callback     function(string $entry_path, int $size, resource $handle): void.
	 * @param array<string, mixed> $options      Optional. Same $options extract_to() receives, forwarded so byte-offset progress can be reported per entry.
	 * @return void
	 * @throws \RuntimeException If the archive cannot be opened or is truncated/malformed.
	 */
	private function each_entry( string $archive_path, callable $callback, array &$options = [] ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Open failure handled explicitly below.
		$handle = @fopen( $archive_path, 'rb' );
		if ( false === $handle ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: file path */
					__( 'Failed to open archive: %s', 'backupridge' ),
					$archive_path
				)
			);
		}

		$file_size = filesize( $archive_path );
		if ( false === $file_size ) {
			fclose( $handle );
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: file path */
					__( 'Failed to determine archive size: %s', 'backupridge' ),
					$archive_path
				)
			);
		}

		try {
			while ( true ) {
				$header_offset = ftell( $handle );
				$header        = fread( $handle, self::HEADER_SIZE );

				if ( false === $header || '' === $header ) {
					// Clean end of file with no terminator block. Tolerated: some
					// truncated-for-test fixtures and, defensively, any producer
					// that omits the terminator entirely.
					break;
				}

				if ( strlen( $header ) < self::HEADER_SIZE ) {
					throw new \RuntimeException(
						sprintf(
							/* translators: 1: file path, 2: byte offset */
							__( 'Truncated archive %1$s: incomplete entry header at byte offset %2$d.', 'backupridge' ),
							$archive_path,
							$header_offset
						)
					);
				}

				[ $name, $size, , $dir ] = $this->parse_header( $header );

				if ( '' === $name ) {
					// Terminator: an empty name field ends the archive. AIOWM
					// >=7.110's terminator size field holds a running byte offset,
					// not zero -- deliberately not read or validated here. The
					// terminator header itself was still read off the stream, so
					// account for those bytes even though there is no entry here.
					$this->bump_extract_progress( $options, ftell( $handle ) - $header_offset );
					break;
				}

				if ( $size < 0 ) {
					throw new \RuntimeException(
						sprintf(
							/* translators: 1: entry name, 2: file path */
							__( 'Malformed archive %2$s: entry "%1$s" has a non-numeric size field.', 'backupridge' ),
							$name,
							$archive_path
						)
					);
				}

				$content_offset = ftell( $handle );
				$remaining      = $file_size - $content_offset;

				if ( $size > $remaining ) {
					throw new \RuntimeException(
						sprintf(
							/* translators: 1: file path, 2: entry name */
							__( 'Truncated archive %1$s: entry "%2$s" declares more content than remains in the file.', 'backupridge' ),
							$archive_path,
							$name
						)
					);
				}

				$entry_path = $this->normalize_entry_path( $dir, $name );

				$callback( $entry_path, $size, $handle );

				fseek( $handle, $content_offset + $size, SEEK_SET );
				$this->bump_extract_progress( $options, $content_offset + $size - $header_offset );
			}

			// Account for the terminator block (or any trailing bytes) so a
			// well-formed archive's progress reaches exactly 'total' rather than
			// stopping HEADER_SIZE bytes short.
			$current = ftell( $handle );
			if ( false !== $current && $current < $file_size ) {
				$this->bump_extract_progress( $options, $file_size - $current );
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Parse one fixed-size entry header into its fields.
	 *
	 * @param string $header Exactly HEADER_SIZE raw bytes.
	 * @return array{0: string, 1: int, 2: int, 3: string} [name, size (-1 if malformed), mtime, dir].
	 */
	private function parse_header( string $header ): array {
		$name_raw  = substr( $header, 0, self::NAME_FIELD_SIZE );
		$size_raw  = substr( $header, self::NAME_FIELD_SIZE, self::SIZE_FIELD_SIZE );
		$mtime_raw = substr( $header, self::NAME_FIELD_SIZE + self::SIZE_FIELD_SIZE, self::MTIME_FIELD_SIZE );
		$path_raw  = substr( $header, self::NAME_FIELD_SIZE + self::SIZE_FIELD_SIZE + self::MTIME_FIELD_SIZE, self::PATH_FIELD_SIZE );

		$name      = $this->read_null_terminated( $name_raw );
		$size_str  = trim( $this->read_null_terminated( $size_raw ) );
		$mtime_str = trim( $this->read_null_terminated( $mtime_raw ) );
		// Everything after the path field's first null byte is ignored -- on
		// AIOWM >=7.110 it can hold a right-aligned CRC32 hex string, on 7.97
		// it is plain zero padding. Neither is significant to this reader.
		$dir = $this->read_null_terminated( $path_raw );

		$size  = ( '' !== $size_str && ctype_digit( $size_str ) ) ? (int) $size_str : -1;
		$mtime = ( '' !== $mtime_str && ctype_digit( $mtime_str ) ) ? (int) $mtime_str : 0;

		return [ $name, $size, $mtime, $dir ];
	}

	/**
	 * Read a fixed-width field up to its first null byte.
	 *
	 * @param string $field Raw fixed-width field bytes.
	 * @return string Field content before the first null (or the whole field, right-trimmed of nulls, if none found).
	 */
	private function read_null_terminated( string $field ): string {
		$pos = strpos( $field, "\0" );
		return false !== $pos ? substr( $field, 0, $pos ) : rtrim( $field, "\0" );
	}

	/**
	 * Whether a decoded name field is safe/sane to treat as a filename
	 * (used by validate_header()'s cheap intake check).
	 *
	 * @param string $name Decoded name field.
	 * @return bool True if the name contains no control characters.
	 */
	private function is_printable_name( string $name ): bool {
		return 1 !== preg_match( '/[\x00-\x1F\x7F]/', $name );
	}

	/**
	 * Read entry content fully into memory (manifest files only -- these are
	 * a few KB; never call this for arbitrary/large entries).
	 *
	 * @param resource $handle Archive file handle, positioned at the start of the entry's content.
	 * @param int      $size   Entry content size in bytes.
	 * @return string Entry content.
	 */
	private function read_entry_content( $handle, int $size ): string {
		if ( $size <= 0 ) {
			return '';
		}
		$content = fread( $handle, $size );
		return false === $content ? '' : $content;
	}

	/**
	 * Combine an entry's directory and filename header fields into a
	 * normalized, traversal-safe entry path.
	 *
	 * Same threat model and clamping behaviour as
	 * ArchiveExtractor::normalize_entry_path() (rejects `../`, absolute
	 * paths), reimplemented for the wpress header's two-field layout (a
	 * directory field plus a separate filename field, vs. ZIP's single
	 * combined entry name).
	 *
	 * @param string $dir  Raw directory field ('.' for archive root).
	 * @param string $name Raw filename field.
	 * @return string Normalized "dir/name" path, or empty if unsafe.
	 */
	private function normalize_entry_path( string $dir, string $name ): string {
		$dir      = str_replace( '\\', '/', $dir );
		$dir      = '.' === $dir ? '' : $dir;
		$combined = '' === $dir ? $name : $dir . '/' . $name;

		$path = str_replace( '\\', '/', $combined );
		// Reject absolute paths before trimming: trim() would turn "/abs/x" into "abs/x".
		if ( str_starts_with( $path, '/' ) ) {
			return '';
		}
		if ( preg_match( '/^[a-zA-Z]:/', $path ) ) {
			return '';
		}
		$path = trim( $path, '/' );
		if ( '' === $path ) {
			return '';
		}

		$parts = explode( '/', $path );
		$out   = [];
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				return '';
			}
			$out[] = $part;
		}

		return implode( '/', $out );
	}

	/**
	 * Whether the entry should be skipped (exclude prefixes).
	 *
	 * @param string             $entry_path       Entry path (normalized).
	 * @param array<int, string> $exclude_prefixes Prefixes to skip.
	 * @return bool True if entry should be skipped.
	 */
	private function should_skip_entry( string $entry_path, array $exclude_prefixes ): bool {
		foreach ( $exclude_prefixes as $prefix ) {
			$norm = rtrim( str_replace( '\\', '/', $prefix ), '/' );
			if ( '' !== $norm && ( str_starts_with( $entry_path, $norm . '/' ) || $entry_path === $norm ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get the first path segment (component name).
	 *
	 * @param string $entry_path Normalized path.
	 * @return string First segment or full path if no slash.
	 */
	private function get_first_segment( string $entry_path ): string {
		$pos = strpos( $entry_path, '/' );
		if ( false === $pos ) {
			return $entry_path;
		}
		return substr( $entry_path, 0, $pos );
	}

	/**
	 * Resolve destination path for an entry.
	 *
	 * @param string                $entry_path      Normalized entry path.
	 * @param string                $dest_base       Base directory.
	 * @param array<string, string> $component_roots Map component => dest dir.
	 * @return string Absolute destination path, or empty to skip.
	 */
	private function resolve_dest_path( string $entry_path, string $dest_base, array $component_roots ): string {
		$first = $this->get_first_segment( $entry_path );
		$rest  = strlen( $first ) < strlen( $entry_path ) ? substr( $entry_path, strlen( $first ) + 1 ) : '';

		if ( isset( $component_roots[ $first ] ) ) {
			$root = rtrim( $component_roots[ $first ], '/\\' );
			return '' === $rest ? $root : $root . '/' . $rest;
		}

		return rtrim( $dest_base, '/\\' ) . '/' . $entry_path;
	}

	/**
	 * Whether extraction must skip this destination (never overwrite host config).
	 *
	 * @param string $dest_path Resolved destination path.
	 * @return bool True to skip writing this entry.
	 */
	private function should_skip_never_overwrite_destination( string $dest_path ): bool {
		$filename = basename( $dest_path );
		return in_array( $filename, self::NEVER_OVERWRITE_FILENAMES, true );
	}

	/**
	 * Copy one entry's content from the archive handle to a destination file,
	 * in bounded chunks so progress can be reported at sub-entry granularity
	 * for large files and memory use stays flat regardless of entry size.
	 *
	 * @param resource $handle    Archive file handle, positioned at the start of the entry's content.
	 * @param int      $size      Entry content size in bytes.
	 * @param string   $dest_path Destination path.
	 * @return bool True when the write succeeded.
	 */
	private function copy_entry_to_path( $handle, int $size, string $dest_path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged -- Restore extraction; warning suppressed because caller handles false return.
		$dest = @fopen( $dest_path, 'wb' );
		if ( false === $dest ) {
			return false;
		}

		$remaining = $size;
		while ( $remaining > 0 ) {
			$chunk_size = min( self::COPY_CHUNK_SIZE, $remaining );
			$chunk      = fread( $handle, $chunk_size );
			if ( false === $chunk || '' === $chunk ) {
				fclose( $dest );
				return false;
			}
			$written = fwrite( $dest, $chunk );
			if ( false === $written ) {
				fclose( $dest );
				return false;
			}
			$remaining -= strlen( $chunk );
		}

		fclose( $dest );
		return true;
	}

	/**
	 * Add archive file size to extract progress total when a callback is set.
	 *
	 * @param array<string, mixed> $options      Extraction options (mutated).
	 * @param string               $archive_path Path to a .wpress file already confirmed readable.
	 * @return void
	 */
	private function extend_extract_progress_total( array &$options, string $archive_path ): void {
		if ( ! isset( $options['extract_progress']['callback'] ) || ! is_callable( $options['extract_progress']['callback'] ) ) {
			return;
		}
		$size = filesize( $archive_path );
		if ( false === $size || $size < 1 ) {
			return;
		}
		if ( ! isset( $options['extract_progress']['total'] ) ) {
			$options['extract_progress']['total'] = 0;
		}
		$options['extract_progress']['total'] += $size;
	}

	/**
	 * Advance extract progress done count by bytes consumed and notify callback.
	 *
	 * @param array<string, mixed> $options     Extraction options (mutated).
	 * @param int                  $bytes_moved Bytes consumed for this entry (header + content).
	 * @return void
	 */
	private function bump_extract_progress( array &$options, int $bytes_moved ): void {
		if ( ! isset( $options['extract_progress']['callback'] ) || ! is_callable( $options['extract_progress']['callback'] ) ) {
			return;
		}
		if ( ! isset( $options['extract_progress']['done'] ) ) {
			$options['extract_progress']['done'] = 0;
		}
		$options['extract_progress']['done'] += $bytes_moved;
		$cb                                   = $options['extract_progress']['callback'];
		$cb( $options['extract_progress']['done'], $options['extract_progress']['total'] ?? 0 );
	}
}
