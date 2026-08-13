<?php
/**
 *
 * Wraps StorageManager::find_orphan_groups() / delete_orphan_group() (#457/#459) -- the same
 * detector and delete primitive behind the admin UI's "Remote orphans" screen (#458) -- so an
 * agency running BackupRidge across many sites can drive them without an admin-UI scanner.
 * Adopt is deliberately not exposed here: it needs a human decision per #422's rationale (adopting
 * can push the retention pool over its configured count with no way for a script to see the
 * warning a human would act on).
 *
 * @package BackupRidge
 * @since 1.36.0
 */

namespace BackupRidge\Core;

use BackupRidge\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI remote orphan scan/delete commands.
 */
class WpCliRemoteOrphanCommand {

	/**
	 * Register WP-CLI commands.
	 *
	 * @since 1.36.0
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		$instance = new self();
		\WP_CLI::add_command( 'backupridge remote-orphans scan', [ $instance, 'scan' ] );
		\WP_CLI::add_command( 'backupridge remote-orphans delete', [ $instance, 'delete' ] );
	}

	/**
	 * List orphaned remote archive groups for one configured storage provider, with
	 * classification (#457) -- the scriptable equivalent of the Dashboard's "Remote orphans"
	 * scan (#458).
	 *
	 * @since 1.36.0
	 *
	 * @param array<int, string>   $args       Positional args: [provider-id].
	 * @param array<string, mixed> $assoc_args Assoc args (unused).
	 * @return void
	 */
	public function scan( array $args, array $assoc_args ): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		$manager = StorageManager::create_minimal();
		if ( null === $manager ) {
			\WP_CLI::warning( 'Storage is not available. Use this command from WP-CLI inside the site.' );
			return;
		}

		$providers   = $manager->get_configured_providers();
		$provider_id = trim( (string) ( $args[0] ?? '' ) );
		if ( '' === $provider_id ) {
			if ( empty( $providers ) ) {
				\WP_CLI::warning( 'No storage providers are configured.' );
				return;
			}
			\WP_CLI::warning( 'Usage: wp backupridge remote-orphans scan <provider-id>. Configured providers: ' . implode( ', ', array_keys( $providers ) ) );
			return;
		}

		$provider_config = $providers[ $provider_id ] ?? null;
		if ( null === $provider_config ) {
			\WP_CLI::warning( 'Provider not found: ' . $provider_id );
			return;
		}

		try {
			$provider = $manager->instantiate_provider( $provider_config );
			$groups   = $manager->find_orphan_groups( $provider );
		} catch ( \Throwable $e ) {
			\WP_CLI::warning( $e->getMessage() );
			return;
		}

		$manager->prune_dismissed_orphan_groups( $provider_id, $groups );
		$groups = array_values(
			array_filter(
				$groups,
				static function ( array $group ) use ( $manager, $provider_id ): bool {
					return ! $manager->is_orphan_group_dismissed( $provider_id, (string) $group['key'] );
				}
			)
		);

		if ( empty( $groups ) ) {
			\WP_CLI::success( 'No orphaned remote archives found for provider: ' . $provider_id );
			return;
		}

		foreach ( $groups as $group ) {
			$classification = (string) $group['classification'];
			$deletable      = StorageManager::is_deletable_orphan_class( $classification );
			\WP_CLI::log(
				sprintf(
					"%s\t%s\t%d part(s)\t%d bytes\t%s",
					$group['key'],
					$classification,
					$group['part_count'],
					$group['total_size'],
					$deletable ? 'deletable' : 'protected'
				)
			);
		}

		\WP_CLI::success( sprintf( '%d orphaned group(s) found for provider: %s', count( $groups ), $provider_id ) );
	}

	/**
	 * Delete one orphaned remote archive group, by explicit provider and group key (#459) -- the
	 * scriptable equivalent of the Dashboard's per-group delete action. Every safety decision
	 * (trusted-stem guard, deletable-classification check) is delegated to
	 * {@see StorageManager::delete_orphan_group()}, which re-verifies the group's classification
	 * itself from a fresh provider listing rather than trusting this command's arguments.
	 *
	 * @since 1.36.0
	 *
	 * @param array<int, string>   $args       Positional args: [provider-id, group-key].
	 * @param array<string, mixed> $assoc_args Assoc args: --yes (skip confirmation).
	 * @return void
	 */
	public function delete( array $args, array $assoc_args ): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		$provider_id = trim( (string) ( $args[0] ?? '' ) );
		$group_key   = trim( (string) ( $args[1] ?? '' ) );
		if ( '' === $provider_id || '' === $group_key ) {
			\WP_CLI::warning( 'Usage: wp backupridge remote-orphans delete <provider-id> <group-key> [--yes]' );
			return;
		}

		$manager = StorageManager::create_minimal();
		if ( null === $manager ) {
			\WP_CLI::warning( 'Storage is not available. Use this command from WP-CLI inside the site.' );
			return;
		}

		$provider_config = $manager->get_configured_providers()[ $provider_id ] ?? null;
		if ( null === $provider_config ) {
			\WP_CLI::warning( 'Provider not found: ' . $provider_id );
			return;
		}

		\WP_CLI::confirm(
			sprintf( 'Permanently delete orphaned archive group "%s" from provider "%s"? This cannot be undone.', $group_key, $provider_id ),
			$assoc_args
		);

		try {
			$provider = $manager->instantiate_provider( $provider_config );
			$errors   = $manager->delete_orphan_group( $provider, $group_key );
		} catch ( \Throwable $e ) {
			\WP_CLI::warning( $e->getMessage() );
			return;
		}

		if ( ! empty( $errors ) ) {
			\WP_CLI::warning( 'Some files in this group could not be deleted: ' . implode( '; ', array_slice( $errors, 0, 5 ) ) );
			return;
		}

		\WP_CLI::success( 'Orphaned archive group deleted: ' . $group_key );
	}
}
