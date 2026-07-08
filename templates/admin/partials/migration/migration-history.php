<?php
/**
 * Migration history partial
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;

$backupridge_migration_log = (array) \get_option( 'backupridge_migration_log', [] );
$backupridge_history_limit = 5;
$backupridge_migration_log = array_slice( array_reverse( $backupridge_migration_log ), 0, $backupridge_history_limit );
?>
<section class="backupridge-migration-history" id="backupridge-migration-history">
	<h2 class="backupridge-section-title">
		<?php esc_html_e( 'Migration History', 'backupridge' ); ?>
	</h2>

	<?php if ( empty( $backupridge_migration_log ) ) : ?>
	<p class="backupridge-muted"><?php esc_html_e( 'No migrations recorded yet.', 'backupridge' ); ?></p>
	<?php else : ?>
	<table class="backupridge-table backupridge-migration-history__table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Date', 'backupridge' ); ?></th>
				<th><?php esc_html_e( 'Source', 'backupridge' ); ?></th>
				<th><?php esc_html_e( 'Destination', 'backupridge' ); ?></th>
				<th><?php esc_html_e( 'Method', 'backupridge' ); ?></th>
				<th><?php esc_html_e( 'Status', 'backupridge' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $backupridge_migration_log as $backupridge_entry ) :
				$backupridge_entry = (array) $backupridge_entry;
				?>
			<tr>
				<td><?php echo esc_html( wp_date( get_option( 'date_format' ), (int) ( $backupridge_entry['created_at'] ?? 0 ) ) ); ?></td>
				<td class="backupridge-migration-history__url"><?php echo esc_html( (string) ( $backupridge_entry['source_url'] ?? '—' ) ); ?></td>
				<td class="backupridge-migration-history__url"><?php echo esc_html( (string) ( $backupridge_entry['destination_url'] ?? '—' ) ); ?></td>
				<td><?php echo esc_html( (string) ( $backupridge_entry['method'] ?? '—' ) ); ?></td>
				<td>
					<?php
					$backupridge_status = (string) ( $backupridge_entry['status'] ?? '' );
					$backupridge_status_class = 'complete' === $backupridge_status ? 'backupridge-pill--success' : 'backupridge-pill--error';
					?>
					<span class="backupridge-pill <?php echo esc_attr( $backupridge_status_class ); ?>">
						<?php echo esc_html( $backupridge_status ?: '—' ); ?>
					</span>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( 5 === $backupridge_history_limit && count( (array) \get_option( 'backupridge_migration_log', [] ) ) > 5 ) : ?>
	<p class="backupridge-muted">
		<?php esc_html_e( 'Showing last 5 migrations. Upgrade to Pro for unlimited history.', 'backupridge' ); ?>
	</p>
	<?php endif; ?>
	<?php endif; ?>
</section>
