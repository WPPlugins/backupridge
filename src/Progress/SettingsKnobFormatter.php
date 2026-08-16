<?php
/**
 * Shared knob-label/value formatting for every surface that names a
 * performance-tuning setting in plain language (#1028).
 *
 * Extracted from SettingsDriftAdvisor so the disclosure tier (serious-issue
 * drift-from-job, still on the health-advisory pipeline) and the suggestion
 * tier (PerformanceSuggestions) describe the same knob identically instead of
 * drifting into two wordings for one setting.
 *
 * @package BackupRidge
 * @since 1.37.2
 */

namespace BackupRidge\Progress;

defined( 'ABSPATH' ) || exit;

/**
 * Class SettingsKnobFormatter
 *
 * @since 1.37.2
 */
class SettingsKnobFormatter {

	/**
	 * Map a drifted option key to the field label the Settings page shows for it, so
	 * a message names things the reader can actually find in the UI (#957). Falls
	 * back to the raw key for a knob the map does not know (a new drift source must
	 * add its label here).
	 *
	 * @since 1.37.2
	 *
	 * @param string $knob Option key as reported by the drift/suggestion sources.
	 * @return string Human-readable label.
	 */
	public static function label( string $knob ): string {
		$labels = [
			'db_chunk_size'        => __( 'Rows per chunk', 'backupridge' ),
			'db_insert_buffer_kb'  => __( 'INSERT buffer size', 'backupridge' ),
			'file_batch_size'      => __( 'File batch size', 'backupridge' ),
			'upload_chunk_size_mb' => __( 'Upload chunk size', 'backupridge' ),
			'backup_intensity'     => __( 'Backup intensity', 'backupridge' ),
			'archive_max_size_mb'  => __( 'Maximum archive size', 'backupridge' ),
		];

		return $labels[ $knob ] ?? $knob;
	}

	/**
	 * Format a knob's value for display: numbers get locale formatting and the unit
	 * the Settings page shows next to the field; backup_intensity values map to
	 * their Settings-page option labels (#957).
	 *
	 * @since 1.37.2
	 *
	 * @param string $knob  Option key as reported by the drift/suggestion sources.
	 * @param mixed  $value Saved or suggested value.
	 * @return string Human-readable value.
	 */
	public static function format_value( string $knob, $value ): string {
		if ( 'backup_intensity' === $knob ) {
			$intensity_labels = [
				'unrestricted' => __( 'Unrestricted', 'backupridge' ),
				'light'        => __( 'Light pacing', 'backupridge' ),
				'moderate'     => __( 'Moderate pacing', 'backupridge' ),
				'aggressive'   => __( 'Aggressive pacing', 'backupridge' ),
			];
			return $intensity_labels[ (string) $value ] ?? (string) $value;
		}

		$formatted = is_numeric( $value ) ? number_format_i18n( (float) $value ) : (string) $value;

		$units = [
			'db_insert_buffer_kb'  => __( 'KB', 'backupridge' ),
			'upload_chunk_size_mb' => __( 'MB', 'backupridge' ),
			'archive_max_size_mb'  => __( 'MB', 'backupridge' ),
		];
		if ( isset( $units[ $knob ] ) ) {
			return sprintf(
				/* translators: %1$s: formatted number, %2$s: unit (KB/MB). */
				__( '%1$s %2$s', 'backupridge' ),
				$formatted,
				$units[ $knob ]
			);
		}

		return $formatted;
	}
}
