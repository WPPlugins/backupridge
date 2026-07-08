<?php
/**
 * Mysqldump handler for database export
 *
 *
 * @package BackupRidge
 */

namespace BackupRidge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Mysqldump handler class
 */
class MysqldumpHandler {

	/**
	 * Search paths for mysqldump binary (order matters).
	 *
	 * /usr/local is checked before /usr so a manually installed Oracle mysql client wins over
	 * distro packages that often ship MariaDB’s mysqldump as mysql-client.
	 *
	 * @var array<int, string>
	 */
	private const SEARCH_PATHS = [
		'/usr/local/bin/mysqldump',
		'/usr/bin/mysqldump',
		'/bin/mysqldump',
		'/usr/sfw/bin/mysqldump',
		'/usr/xdg4/bin/mysqldump',
		'/opt/bin/mysqldump',
	];

	/**
	 * Database host
	 *
	 * @var string
	 */
	private $host;

	/**
	 * Database user
	 *
	 * @var string
	 */
	private $user;

	/**
	 * Database password
	 *
	 * @var string
	 */
	private $password;

	/**
	 * Database name
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Optional exec runner for testing (command => [output lines, exit code])
	 *
	 * @var callable|null
	 */
	private $exec_runner;

	/**
	 * Optional binary finder for testing (returns path or null)
	 *
	 * @var callable|null
	 */
	private $binary_finder;

	/**
	 * Optional is_executable check for testing
	 *
	 * @var callable|null
	 */
	private $is_executable_check;

	/**
	 * Optional logger when exec fails (message, output lines)
	 *
	 * @var callable|null
	 */
	private $log_on_failure;

	/**
	 * Table names to exclude from dump (--ignore-table=db.table for each).
	 *
	 * @var array<int, string>
	 */
	private $table_exclusions = [];

	/**
	 * WordPress table prefix (used to locate the options table for row-level filtering).
	 *
	 * @var string
	 */
	private $table_prefix;

	/**
	 * Cached after mysqldump --version: whether the binary identifies as MariaDB (vs Oracle MySQL client).
	 *
	 * Drives TLS CLI flags (--skip-ssl vs --ssl-mode=DISABLED) and GTID (--set-gtid-purged=OFF only on Oracle).
	 *
	 * @var bool|null Null before probe; then true if MariaDB, false if Oracle/MySQL Community.
	 */
	private $mysqldump_client_is_mariadb;

	/**
	 * Constructor
	 *
	 * @param array<string, string> $credentials         DB credentials: host, user, password, name.
	 * @param callable|null         $exec_runner         Optional. Callable( string $cmd ): array{0: array, 1: int}. Default uses the native shell runner.
	 * @param callable|null         $binary_finder       Optional. Callable(): ?string. When set, find_binary() uses this instead of scanning paths.
	 * @param callable|null         $is_executable_check Optional. Callable( string $path ): bool. When set, used instead of is_executable().
	 * @param callable|null         $log_on_failure      Optional. Callable( string $message, array $output ): void. Called when exec returns non-zero.
	 * @param array<int, string>    $table_exclusions   Optional. Table names to exclude (mysqldump --ignore-table=db.table).
	 * @param string                $table_prefix        Optional. WordPress table prefix, used to locate the options table for row-level filtering. Default 'wp_'.
	 */
	public function __construct(
		array $credentials,
		?callable $exec_runner = null,
		?callable $binary_finder = null,
		?callable $is_executable_check = null,
		?callable $log_on_failure = null,
		array $table_exclusions = [],
		string $table_prefix = 'wp_'
	) {
		$this->host                = $credentials['host'] ?? '';
		$this->user                = $credentials['user'] ?? '';
		$this->password            = $credentials['password'] ?? '';
		$this->name                = $credentials['name'] ?? '';
		$this->exec_runner         = $exec_runner;
		$this->binary_finder       = $binary_finder;
		$this->is_executable_check = $is_executable_check;
		$this->log_on_failure      = $log_on_failure;
		$this->table_exclusions    = $table_exclusions;
		$this->table_prefix        = $table_prefix;
	}

	/**
	 * Fully-qualified options table name (table_prefix + 'options').
	 *
	 * @return string
	 */
	private function get_options_table(): string {
		return $this->table_prefix . 'options';
	}

	/**
	 * Whether mysqldump is available (exec enabled and binary found)
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		if ( ! function_exists( 'exec' ) ) {
			return false;
		}
		return null !== $this->find_binary();
	}

	/**
	 * Find mysqldump binary path
	 *
	 * Checks SEARCH_PATHS in order, then falls back to `which mysqldump`.
	 *
	 * @return string|null Path to binary or null if not found.
	 */
	public function find_binary(): ?string {
		if ( null !== $this->binary_finder ) {
			return ( $this->binary_finder )();
		}

		$check = $this->is_executable_check ?? 'is_executable';

		foreach ( self::SEARCH_PATHS as $path ) {
			if ( $check( $path ) ) {
				return $path;
			}
		}

		$result = $this->run_exec( 'which mysqldump 2>/dev/null' );
		if ( 0 === $result[1] && ! empty( $result[0] ) ) {
			$line = trim( (string) $result[0][0] );
			return '' !== $line ? $line : null;
		}

		return null;
	}

	/**
	 * Get search paths (for testing)
	 *
	 * @return array<int, string>
	 */
	public static function get_search_paths(): array {
		return self::SEARCH_PATHS;
	}

	/**
	 * Split WordPress DB_HOST into hostname and optional TCP port (e.g. mysql:3306).
	 *
	 * @since 1.0.0
	 *
	 * @return array{0: string, 1: int|null} Host and port, or null port when not host:port.
	 */
	private function split_db_host(): array {
		$raw = $this->host;
		if ( '' === $raw ) {
			return [ 'localhost', null ];
		}
		if ( preg_match( '/^(.+):(\d+)$/', $raw, $m ) ) {
			return [ $m[1], (int) $m[2] ];
		}
		return [ $raw, null ];
	}

	/**
	 * Write a temporary MySQL option file with credentials (0600). Removes password from process argv (M-4).
	 *
	 * @return string Absolute path, or empty string on failure.
	 */
	private function create_defaults_extra_file(): string {
		$host_port = $this->split_db_host();
		$lines     = [
			'[client]',
			'user=' . $this->encode_defaults_ini_value( $this->user ),
			'password=' . $this->encode_defaults_ini_value( $this->password ),
			'host=' . $this->encode_defaults_ini_value( $host_port[0] ),
		];
		if ( null !== $host_port[1] ) {
			$lines[] = 'port=' . (string) (int) $host_port[1];
		}
		$body = implode( "\n", $lines ) . "\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam -- Secure temp option file for mysqldump.
		$path = tempnam( sys_get_temp_dir(), 'br_mysqldump_' );
		if ( false === $path ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing mysqldump defaults file.
		if ( false === file_put_contents( $path, $body ) ) {
			$this->delete_temp_file( $path );
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restrict credential file permissions.
		chmod( $path, 0600 );
		return $path;
	}

	/**
	 * Escape special characters for a line in a MySQL option file.
	 *
	 * @param string $value Raw value.
	 * @return string Escaped value.
	 */
	private function encode_defaults_ini_value( string $value ): string {
		return str_replace( [ "\r", "\n", '\\' ], [ '\\r', '\\n', '\\\\' ], $value );
	}

	/**
	 * Probe mysqldump --version once and cache whether the client is MariaDB.
	 *
	 * MariaDB keeps --skip-ssl; Oracle MySQL 8.0+ removed --skip-ssl (use --ssl-mode=DISABLED).
	 * MariaDB rejects --set-gtid-purged; Oracle may need it with --single-transaction on GTID-enabled servers.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function detect_mysqldump_client_flavor(): void {
		if ( null !== $this->mysqldump_client_is_mariadb ) {
			return;
		}

		$binary = $this->find_binary();
		if ( null === $binary ) {
			$this->mysqldump_client_is_mariadb = true;
			return;
		}

		$probe  = escapeshellarg( $binary ) . ' --version 2>&1';
		$result = $this->run_exec( $probe );
		if ( 0 !== $result[1] ) {
			$this->mysqldump_client_is_mariadb = true;
			return;
		}

		$text                              = implode( "\n", $result[0] );
		$this->mysqldump_client_is_mariadb = false !== stripos( $text, 'MariaDB' );
	}

	/**
	 * Build mysqldump command (credentials read from defaults file, not argv).
	 *
	 * When $only_table is set, the command dumps just that table (structure + data) and
	 * appends to $output_file instead of truncating it — used for the options-table pass,
	 * which is dumped separately with a row filter (see export()).
	 *
	 * @param string      $output_file         Absolute path to output SQL file.
	 * @param string      $defaults_extra_file Absolute path to MySQL option file ([client] user/password/host/port).
	 * @param string|null $only_table          Optional. Dump only this table, appending to $output_file.
	 * @param string|null $where_clause        Optional. --where condition, only used with $only_table.
	 * @return string Full command string.
	 */
	public function build_command( string $output_file, string $defaults_extra_file, ?string $only_table = null, ?string $where_clause = null ): string {
		$binary = $this->find_binary();
		if ( null === $binary ) {
			return '';
		}

		$name = $this->escape_arg( $this->name );
		$out  = $this->escape_arg( $output_file );
		$def  = $this->escape_arg( $defaults_extra_file );

		$this->detect_mysqldump_client_flavor();

		// TLS: MariaDB supports --skip-ssl; Oracle MySQL 8.0+ mysqldump rejects --skip-ssl (use --ssl-mode=DISABLED).
		// --no-tablespaces: avoids requiring PROCESS privilege when dumping tablespace metadata.
		// --set-gtid-purged=OFF: Oracle client only (MariaDB rejects it).
		$flags = '--no-tablespaces --single-transaction';
		if ( true === $this->mysqldump_client_is_mariadb ) {
			$flags .= ' --skip-ssl';
		} else {
			$flags .= ' --ssl-mode=DISABLED';
		}
		if ( false === $this->mysqldump_client_is_mariadb ) {
			$flags .= ' --set-gtid-purged=OFF';
		}
		$flags .= ' --quick --lock-tables=false';
		$flags .= ' --add-drop-table --routines --triggers --events';
		$flags .= ' --default-character-set=utf8mb4';

		$target = $name;
		if ( null !== $only_table ) {
			$target .= ' ' . $this->escape_arg( $only_table );
			if ( null !== $where_clause && '' !== $where_clause ) {
				$flags .= ' --where=' . $this->escape_arg( $where_clause );
			}
		} else {
			foreach ( $this->table_exclusions as $table ) {
				$flags .= ' --ignore-table=' . $this->escape_arg( $this->name . '.' . $table );
			}
			// The options table always gets dumped in a separate, row-filtered pass (see export())
			// so live plugin job/status state never lands in the dump (#296).
			if ( ! \in_array( $this->get_options_table(), $this->table_exclusions, true ) ) {
				$flags .= ' --ignore-table=' . $this->escape_arg( $this->name . '.' . $this->get_options_table() );
			}
		}

		// Redirect only stdout to the SQL file; do not merge stderr (mysqldump errors would corrupt the dump).
		// The options-table pass appends (it runs after the main dump already created the file).
		$redirect = ( null !== $only_table ) ? ' >> ' . $out : ' > ' . $out;
		$cmd      = $binary . ' --defaults-extra-file=' . $def . ' ' . $target . ' ' . $flags . $redirect . ' 2>/dev/null';
		return $cmd;
	}

	/**
	 * Run export to file
	 *
	 * The options table is dumped in a second, row-filtered pass so live plugin job/status
	 * state (job rows, transient markers, keys) never lands in the dump — a mysqldump-only
	 * gap that let a restored backup resurrect and re-run its own source job (#296).
	 *
	 * @param string $output_file Absolute path to output SQL file.
	 * @return bool True on success (exit 0 and file exists with size > 0).
	 */
	public function export( string $output_file ): bool {
		$binary = $this->find_binary();
		if ( null === $binary ) {
			return false;
		}

		$defaults = $this->create_defaults_extra_file();
		if ( '' === $defaults ) {
			return false;
		}
		try {
			$cmd = $this->build_command( $output_file, $defaults );
			if ( '' === $cmd ) {
				return false;
			}
			$result = $this->run_exec( $cmd );
			if ( 0 !== $result[1] ) {
				if ( null !== $this->log_on_failure ) {
					( $this->log_on_failure )( 'mysqldump failed', $result[0] );
				}
				return false;
			}

			if ( ! \in_array( $this->get_options_table(), $this->table_exclusions, true ) ) {
				$options_cmd = $this->build_command( $output_file, $defaults, $this->get_options_table(), OptionsRowExclusion::build_sql_condition() );
				if ( '' !== $options_cmd ) {
					$options_result = $this->run_exec( $options_cmd );
					if ( 0 !== $options_result[1] ) {
						if ( null !== $this->log_on_failure ) {
							( $this->log_on_failure )( 'mysqldump failed (options table)', $options_result[0] );
						}
						return false;
					}
				}
			}
		} finally {
			if ( is_file( $defaults ) ) {
				$this->delete_temp_file( $defaults );
			}
		}

		return file_exists( $output_file ) && filesize( $output_file ) > 0;
	}

	/**
	 * Delete temporary file using WordPress helper when available.
	 *
	 * @param string $path File path.
	 * @return void
	 */
	private function delete_temp_file( string $path ): void {
		if ( '' === $path ) {
			return;
		}
		if ( function_exists( 'wp_delete_file' ) ) {
			\wp_delete_file( $path );
		}
	}

	/**
	 * Run a shell command
	 *
	 * @param string $command Full command string.
	 * @return array{0: array<int, string>, 1: int} [output lines, exit code].
	 */
	private function run_exec( string $command ): array {
		if ( null !== $this->exec_runner ) {
			return ( $this->exec_runner )( $command );
		}

		$output = [];
		$code   = -1;


		return [ $output, $code ];
	}

	/**
	 * Escape a value for shell (uses escapeshellarg when available)
	 *
	 * @param string $value Value to escape.
	 * @return string
	 */
	private function escape_arg( string $value ): string {
		if ( function_exists( 'escapeshellarg' ) ) {
			return escapeshellarg( $value );
		}
		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}
}
