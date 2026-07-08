<?php
/**
 * Server-rendered backup history rows (no-JS / before-AJAX fallback).
 *
 * Matches default list preferences (filters, sort, per_page) from PHP.
 *
 * @package BackupRidge
 *
 * @var array{jobs: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int} $backupridge_ssr_history SSR payload from AjaxHandler::get_backup_list_ssr().
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $backupridge_ssr_history ) || ! is_array( $backupridge_ssr_history ) ) {
	return;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Local variables in this SSR template partial (included scope); not WordPress globals.

$ssr_jobs = $backupridge_ssr_history['jobs'] ?? [];
if ( ! is_array( $ssr_jobs ) ) {
	return;
}

$ssr_job_count = count( $ssr_jobs );
if ( 0 === $ssr_job_count ) {
	return;
}

$ssr_format_duration = static function ( int $seconds ): string {
	if ( $seconds < 60 ) {
		$s = max( 1, $seconds );
		/* translators: %d: second count */
		return sprintf( _n( '%d s', '%d s', $s, 'backupridge' ), $s );
	}
	$m = (int) floor( $seconds / 60 );
	$s = $seconds % 60;
	/* translators: 1: minutes, 2: seconds */
	return sprintf( __( '%1$dm %2$ds', 'backupridge' ), $m, $s );
};

$ssr_nonce = wp_create_nonce( 'backupridge_nonce' );
/* translators: %s: backup job display name */
$download_title_fmt = __( 'Download backup archive for %s', 'backupridge' );

$component_labels = [
	'database'         => __( 'Database', 'backupridge' ),
	'themes'           => __( 'Themes', 'backupridge' ),
	'plugins'          => __( 'Plugins', 'backupridge' ),
	'mu_plugins'       => __( 'Must-Use Plugins', 'backupridge' ),
	'uploads'          => __( 'Uploads', 'backupridge' ),
	'wp_content_other' => __( 'Other wp-content', 'backupridge' ),
	'wp_core'          => __( 'WordPress core', 'backupridge' ),
];

foreach ( $ssr_jobs as $job ) {
	if ( ! is_array( $job ) ) {
		continue;
	}
	$job_id     = isset( $job['id'] ) ? (string) $job['id'] : '';
	$display    = isset( $job['display_name'] ) ? (string) $job['display_name'] : $job_id;
	$created    = (int) ( $job['created_at'] ?? 0 );
	$job_status = isset( $job['status'] ) ? (string) $job['status'] : '';
	$job_type   = isset( $job['type'] ) && 'scheduled' === $job['type'] ? __( 'Scheduled', 'backupridge' ) : __( 'Manual', 'backupridge' );
	$duration_s = (int) ( $job['duration_seconds'] ?? 0 );
	$size_bytes = (int) ( $job['size_bytes'] ?? 0 );
	$arch_count = (int) ( $job['archive_count'] ?? 0 );
	$note       = isset( $job['note'] ) ? (string) $job['note'] : '';

	$date_str = $created > 0 ? wp_date( 'M j, Y', $created ) : '—';
	$time_str = $created > 0 ? wp_date( 'H:i', $created ) : '';

	$dur_str = '—';
	if ( 'running' === $job_status && $created > 0 ) {
		$dur_str = $ssr_format_duration( time() - $created );
	} elseif ( $duration_s > 0 ) {
		$dur_str = $ssr_format_duration( $duration_s );
	} elseif ( 0 === $duration_s && 'complete' === $job_status ) {
		$dur_str = __( '< 1 s', 'backupridge' );
	}

	$comps_in = isset( $job['backup_components'] ) && is_array( $job['backup_components'] ) ? $job['backup_components'] : [];
	$comp_parts = [];
	foreach ( $component_labels as $key => $label ) {
		if ( ! empty( $comps_in[ $key ] ) ) {
			$comp_parts[] = $label;
		}
	}
	$comp_count     = count( $comp_parts );
	$comp_full      = implode( ', ', $comp_parts );
	$comp_keys_total = count( $component_labels );
	if ( 0 === $comp_count ) {
		$components_html = '—';
	} elseif ( $comp_count === $comp_keys_total ) {
		$components_html = '<span class="backupridge-components-summary" title="' . esc_attr( $comp_full ) . '">' . esc_html__( 'Full site', 'backupridge' ) . '</span>';
	} elseif ( $comp_count <= 2 ) {
		$components_html = '<span class="backupridge-components-summary" title="' . esc_attr( $comp_full ) . '">' . esc_html( $comp_full ) . '</span>';
	} else {
		$more_n          = $comp_count - 2;
		$more_label      = sprintf(
			/* translators: %d: number of additional components not shown in the summary. */
			_n( '%d more', '%d more', $more_n, 'backupridge' ),
			$more_n
		);
		$components_html = '<span class="backupridge-components-summary" title="' . esc_attr( $comp_full ) . '">' . esc_html( $comp_parts[0] ) . ', ' . esc_html( $comp_parts[1] ) . ' +' . esc_html( $more_label ) . '</span>';
	}

	$size_disp = '—';
	if ( 'complete' === $job_status ) {
		if ( 0 === $arch_count ) {
			$size_disp = __( 'No files', 'backupridge' );
		} elseif ( $size_bytes > 0 ) {
			$size_disp = size_format( $size_bytes );
		}
	}

	$storage_list = isset( $job['storage'] ) && is_array( $job['storage'] ) ? $job['storage'] : [ 'local' ];
	$storage_disp = '—';
	if ( 'complete' === $job_status || 'running' === $job_status ) {
		$labels = [];
		foreach ( $storage_list as $storage_slug ) {
			$labels[] = 'local' === $storage_slug ? __( 'Local', 'backupridge' ) : (string) $storage_slug;
		}
		$labels    = array_values( array_unique( $labels ) );
		$label_cnt = count( $labels );
		if ( 0 === $label_cnt ) {
			$storage_disp = '—';
		} elseif ( $label_cnt <= 2 ) {
			$storage_disp = implode( ', ', $labels );
		} else {
			$full_title   = implode( ', ', $labels );
			$more_storage = $label_cnt - 1;
			$more_txt     = sprintf(
				/* translators: %d: number of additional storage destinations not shown in the summary. */
				_n( '+%d more', '+%d more', $more_storage, 'backupridge' ),
				$more_storage
			);
			$storage_disp = '<span class="backupridge-storage-summary" title="' . esc_attr( $full_title ) . '">' . esc_html( $labels[0] ) . ' <span class="backupridge-text-secondary">' . esc_html( $more_txt ) . '</span></span>';
		}
	}

	$status_label = $job_status;
	if ( 'complete' === $job_status ) {
		$status_label = __( 'Complete', 'backupridge' );
	} elseif ( 'running' === $job_status ) {
		$status_label = __( 'Running', 'backupridge' );
	} elseif ( 'failed' === $job_status ) {
		$status_label = __( 'Failed', 'backupridge' );
	} elseif ( 'aborted' === $job_status ) {
		$status_label = __( 'Stopped', 'backupridge' );
	} elseif ( 'queued' === $job_status ) {
		$status_label = __( 'Queued', 'backupridge' );
	} elseif ( 'pending' === $job_status ) {
		$status_label = __( 'Pending', 'backupridge' );
	}

	$row_classes = 'backupridge-history-ssr-row';
	if ( 'running' === $job_status ) {
		$row_classes .= ' is-running';
	} elseif ( 'failed' === $job_status || 'aborted' === $job_status ) {
		$row_classes .= ' is-failed';
	}

	?>
	<tr class="<?php echo esc_attr( $row_classes ); ?>" data-ssr-row="1" data-job-id="<?php echo esc_attr( $job_id ); ?>">
		<td><input type="checkbox" disabled class="backupridge-history-row-select" aria-disabled="true" title="<?php esc_attr_e( 'Requires JavaScript for bulk actions.', 'backupridge' ); ?>"></td>
		<td>
			<div class="backupridge-backup-name" title="<?php echo esc_attr( $display ); ?>"><?php echo esc_html( $display ); ?></div>
			<?php if ( '' !== $note ) : ?>
				<div class="backupridge-backup-note"><?php echo esc_html( $note ); ?></div>
			<?php endif; ?>
			<div class="backupridge-backup-meta"><?php echo esc_html( $date_str . ' · ' . $time_str . ' · ' . $job_type ); ?></div>
		</td>
		<td><?php echo wp_kses_post( $components_html ); ?></td>
		<td class="backupridge-cell-duration"><?php echo esc_html( $dur_str ); ?></td>
		<td class="backupridge-cell-size"><?php echo esc_html( wp_strip_all_tags( $size_disp ) ); ?></td>
		<td><?php echo wp_kses_post( $storage_disp ); ?></td>
		<td><span class="backupridge-badge"><?php echo esc_html( $status_label ); ?></span></td>
		<td class="backupridge-history-ssr-actions">
			<a class="backupridge-link" href="<?php echo esc_url( admin_url( 'admin.php?page=backupridge-logs' ) ); ?>"><?php esc_html_e( 'Logs', 'backupridge' ); ?></a>
			<?php
			if ( 'complete' === $job_status && $arch_count > 0 && '' !== $job_id ) {
				$p_max = $arch_count;
				for ( $p = 0; $p < $p_max; $p++ ) {
					$dl = add_query_arg(
						[
							'action'   => 'backupridge_download_backup',
							'security' => $ssr_nonce,
							'job_id'   => $job_id,
							'part'     => $p,
						],
						admin_url( 'admin-ajax.php' )
					);
					$part_label = 1 === $arch_count
						? __( 'Download', 'backupridge' )
						/* translators: %d: archive part number (1-based). */
						: sprintf( __( 'Download part %d', 'backupridge' ), $p + 1 );
					$download_title = sprintf( $download_title_fmt, $display );
					echo ' <span class="backupridge-ssr-action-sep" aria-hidden="true">·</span> ';
					echo '<a class="backupridge-link" href="' . esc_url( $dl ) . '" title="' . esc_attr( $download_title ) . '">' . esc_html( $part_label ) . '</a>';
				}
			}
			?>
		</td>
	</tr>
	<?php
}

// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
