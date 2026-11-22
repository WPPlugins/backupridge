<?php
/**
 * Streaming SQL statement reader for restore imports.
 *
 * Splits SQL dumps into statement chunks using a semicolon-newline delimiter,
 * without loading the full file into memory at once.
 *
 * @package BackupRidge
 * @since 1.17.2
 */

namespace BackupRidge\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * SqlStatementReader.
 *
 * Reads a SQL file and yields raw statement chunks split on `";\n"` or `";\r\n"`.
 * Each yielded chunk excludes the delimiter itself.
 */
class SqlStatementReader {

	/**
	 * Cumulative bytes read from the file via fread (for restore progress).
	 *
	 * @since 1.21.4
	 *
	 * @var int
	 */
	private int $bytes_read = 0;

	/**
	 * Byte offset after the latest statement and its delimiter.
	 *
	 * @var int
	 */
	private int $statement_end_offset = 0;

	/**
	 * Return the next byte to read after the latest yielded statement.
	 *
	 * @return int Absolute byte offset.
	 */
	public function get_statement_end_offset(): int {
		return $this->statement_end_offset;
	}

	/**
	 * Bytes read from the SQL file so far in this read_statement_chunks() run.
	 *
	 * @since 1.21.4
	 *
	 * @return int Non-negative byte count.
	 */
	public function get_bytes_read(): int {
		return $this->bytes_read;
	}

	/**
	 * Read statement chunks from a SQL file.
	 *
	 * Note: This intentionally uses the same delimiter concept as the previous
	 * implementation (`explode(";\n", ...)`) but adds support for CRLF so restore
	 * can proceed when dumps are generated on Windows-like environments.
	 *
	 * @since 1.17.2
	 *
	 * @param string $path Absolute path to SQL file.
	 * @param int    $offset Absolute offset at a statement boundary.
	 *
	 * @return \Generator<int, string> Generator yielding raw chunks.
	 *
	 * @throws \RuntimeException When the file is not readable.
	 */
	public function read_statement_chunks( string $path, int $offset = 0 ): \Generator {
		if ( '' === $path || ! is_readable( $path ) ) {
			throw new \RuntimeException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
				__( 'SQL file is missing or not readable.', 'backupridge' )
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming large SQL dumps; WP_Filesystem is not suitable for binary chunk reads.
		$handle = \fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw new \RuntimeException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
				__( 'Could not open SQL file for reading.', 'backupridge' )
			);
		}

		$this->bytes_read           = $offset;
		$this->statement_end_offset = $offset;

		$delimiter_lf       = ";\n";
		$delimiter_crlf     = ";\r\n";
		$delimiter_lf_len   = \strlen( $delimiter_lf );
		$delimiter_crlf_len = \strlen( $delimiter_crlf );

		$chunk_size       = 1048576; // 1MB.
		$max_buffer_bytes = 64 * 1024 * 1024; // 64MB safety cap.

		$buffer = '';
		try {
			if ( $offset < 0 || 0 !== \fseek( $handle, $offset ) ) {
				throw new \RuntimeException(
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
					__( 'Could not seek to the database restore position.', 'backupridge' )
				);
			}
			while ( ! \feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming SQL dump in fixed-size chunks.
				$read = \fread( $handle, $chunk_size );
				if ( false === $read ) {
					throw new \RuntimeException(
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
						__( 'Could not read the database restore file.', 'backupridge' )
					);
				}
				if ( '' === $read ) {
					continue;
				}

				$this->bytes_read += \strlen( $read );

				$buffer .= $read;
				if ( \strlen( $buffer ) > $max_buffer_bytes ) {
					throw new \RuntimeException(
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not HTML output.
						__( 'SQL restore input buffer exceeded a safety limit.', 'backupridge' )
					);
				}

				while ( true ) {
					$pos_lf   = \strpos( $buffer, $delimiter_lf );
					$pos_crlf = \strpos( $buffer, $delimiter_crlf );

					if ( false === $pos_lf && false === $pos_crlf ) {
						break;
					}

					if ( false === $pos_lf || ( false !== $pos_crlf && $pos_crlf < $pos_lf ) ) {
						$pos      = $pos_crlf;
						$drop_len = $delimiter_crlf_len;
					} else {
						$pos      = $pos_lf;
						$drop_len = $delimiter_lf_len;
					}

					$statement                   = \substr( $buffer, 0, $pos );
					$this->statement_end_offset += $pos + $drop_len;
					yield $statement;
					$buffer = \substr( $buffer, $pos + $drop_len );
				}
			}

			if ( '' !== $buffer ) {
				$this->statement_end_offset = $this->bytes_read;
				yield $buffer;
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen above for streaming SQL.
			\fclose( $handle );
		}
	}
}
