<?php
/**
 * Pre-migration snapshot request builder (destination side).
 *
 * @package BackupRidge
 * @since 1.48.0
 */

namespace BackupRidge\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Class PreMigrationSnapshot
 *
 * Turns "an incoming push migration is about to overwrite these components" into a
 * so is a local backup. The snapshot is an ordinary BackupRidge backup job -- it appears
 * in Backup History and in the Dashboard's "Restore points" widget, and rolling the
 * migration back is a standard restore of that job. That is what the push wizard's
 * "so you can roll back if needed" checkbox promises; a bare SQL export (the old
 * PreRestoreSafety path) has no way back in and does not cover the pushed files.
 *
 * Scoped to exactly the components the migration overwrites, local-only (no remote
 * upload: the restore point must exist before the restore starts, and a slow remote
 * would hold the whole migration), and always a full backup (Pro's incremental backups
 * force `pre_migration` jobs full) so a rollback never depends on a baseline retention
 * might prune.
 *
 * @since 1.48.0
 */
class PreMigrationSnapshot {

	/**
	 * Backup job type for pre-migration restore points.
	 *
	 * @var string
	 */
	public const JOB_TYPE = 'pre_migration';

	/**
	 * Receiver job capability advertised in the handshake response, so a source can refuse
	 * to promise a restore point an older destination would silently not take.
	 *
	 * @var string
	 */
	public const CAPABILITY = 'pre_migration_snapshot';

	/**
	 * Components a migration can restore (same 7-key set as backup_components).
	 *
	 * @var string[]
	 */
	private const COMPONENT_KEYS = [ 'database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core' ];

	/**
	 * Build the backup_components map covering exactly the components being restored.
	 *
	 * @param array<int, mixed> $restore_components Components the migration restore will overwrite.
	 * @return array<string, bool> backup_components map (7-key format).
	 */
	public static function build_components( array $restore_components ): array {
		$requested  = array_map( 'strval', $restore_components );
		$components = [];
		foreach ( self::COMPONENT_KEYS as $key ) {
			$components[ $key ] = in_array( $key, $requested, true );
		}
		return $components;
	}

	/**
	 * Build the JobQueueManager::request_backup() payload for a migration's restore point.
	 *
	 * @param string            $migration_id       Receiver migration ID.
	 * @param string            $source_url         Source site URL (for the restore-point label).
	 * @param array<int, mixed> $restore_components Components the migration restore will overwrite.
	 * @return array<string, mixed>
	 */
	public static function build_job_data( string $migration_id, string $source_url, array $restore_components ): array {
		// Bare host[:port] for the label: the restore's URL search-and-replace rewrites every
		// stored copy of the source URL (this job's own record included) to the destination's,
		// but its pairs are URL-shaped, so a host without a scheme survives.
		$source_host = (string) \wp_parse_url( $source_url, PHP_URL_HOST );
		$source_port = \wp_parse_url( $source_url, PHP_URL_PORT );
		if ( '' !== $source_host && \is_int( $source_port ) ) {
			$source_host .= ':' . $source_port;
		}

		return [
			'type'                => self::JOB_TYPE,
			'backup_components'   => self::build_components( $restore_components ),
			'remote_destinations' => [],
			'note'                => '' !== $source_host
				/* translators: %s: source site host name, e.g. example.com or example.com:8080 */
				? sprintf( \__( 'Before push migration from %s', 'backupridge' ), $source_host )
				: \__( 'Before push migration', 'backupridge' ),
			'migration_metadata'  => [
				'migration_id' => $migration_id,
				'source_url'   => $source_url,
				'source_host'  => $source_host,
				'requested_at' => time(),
			],
		];
	}

	/**
	 * Whether a backup job is a pre-migration restore point.
	 *
	 * @param array<string, mixed> $job Backup job record.
	 * @return bool
	 */
	public static function is_snapshot_job( array $job ): bool {
		return self::JOB_TYPE === ( $job['type'] ?? '' );
	}
}
