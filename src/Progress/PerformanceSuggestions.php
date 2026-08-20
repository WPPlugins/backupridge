<?php
/**
 * Collects and delivers the "suggestion" notification tier (#1028):
 * optimization advice that is true regardless of whether anything is
 * currently wrong, as opposed to the "degradation" tier's disclosure of an
 * actual problem (see NotificationTier).
 *
 * Owns the two recommendation sources SettingsDriftAdvisor used to also feed
 * into the health-advisory pipeline before #1028: HostCapabilityDetector's
 * io_constrained baseline drift, and the archive_max_size_mb size
 * recommendation derived from measured close throughput (#739). Both are
 * "this could be better", never "this broke" -- routing them through
 * `backupridge_health_advisory_triggered` (⚠ notice-warning, "Backup Health
 * Warning" email subject) trained users to dismiss a channel that also
 * carries real degradation warnings, which #1028 exists to stop.
 *
 * Same trigger point as SettingsDriftAdvisor (`backupridge_backup_finalized`,
 * the moment the engine already has the user's attention) but a different
 * delivery: persists to a plain options-backed snapshot (OPTION_KEY) that
 * AdminPage's suggestion notice reads at render time, rather than firing a
 * hook. Never emailed, batched into one card, long snooze -- see
 * AdminPage::maybe_show_performance_suggestions_notice().
 *
 * @package BackupRidge
 * @since 1.37.2
 */

namespace BackupRidge\Progress;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Utils\ArchiveOperationEstimator;
use BackupRidge\Utils\HostCapabilityDetector;
use BackupRidge\Utils\HostPerformanceProfile;

defined( 'ABSPATH' ) || exit;

/**
 * Class PerformanceSuggestions
 *
 * @since 1.37.2
 */
class PerformanceSuggestions {

	/**
	 * Option key holding the current batch of suggestions (replaced wholesale on
	 * every finalize, not accumulated -- a suggestion no longer supported by fresh
	 * evidence must disappear, not linger).
	 *
	 * @since 1.37.2
	 * @var string
	 */
	public const OPTION_KEY = 'backupridge_performance_suggestions';

	/**
	 * Register the action listener (call once, e.g. from Plugin::init()).
	 *
	 * @since 1.37.2
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'backupridge_backup_finalized', [ self::class, 'on_backup_finalized' ], 10, 1 );
	}

	/**
	 * Recompute the current suggestion batch after a job finishes and persist it
	 * (or clear it once nothing is left to suggest -- the same auto-resolve
	 * principle SettingsDriftAdvisor's signature-clearing already used, #1028
	 * direction 4).
	 *
	 * @since 1.37.2
	 *
	 * @param array<string, mixed> $job Finalized job array (as passed by BackupEngine). Unused directly:
	 *                                  the suggestion set is evaluated fresh against current settings and
	 *                                  the host profile, not the specific job that triggered the recompute.
	 * @return void
	 */
	public static function on_backup_finalized( array $job ): void {
		unset( $job );
		$settings    = ( new SettingsManager() )->get_all();
		$suggestions = self::collect( $settings );

		if ( empty( $suggestions ) ) {
			\delete_option( self::OPTION_KEY );
			return;
		}

		\update_option(
			self::OPTION_KEY,
			[
				'suggestions'          => $suggestions,
				'measured_io_mbps'     => HostCapabilityDetector::get_measured_io_mbps(),
				'close_seconds_per_mb' => ArchiveOperationEstimator::get_close_seconds_per_mb(),
				'updated_at'           => \time(),
			],
			false
		);
	}

	/**
	 * Gather every current suggestion. Public (unlike SettingsDriftAdvisor's
	 * private equivalents were) so a future evidence source can be added without
	 * this class needing to know about it, and so tests can exercise the pure
	 * derivation without needing a job-finalize round-trip.
	 *
	 * @since 1.37.2
	 *
	 * @param array<string, mixed> $settings SettingsManager::get_all() shape.
	 * @return array<string, array{current: mixed, suggested: mixed}> Suggested knob => {current, suggested}.
	 */
	public static function collect( array $settings ): array {
		return HostCapabilityDetector::detect_io_constrained_drift( $settings )
			+ self::archive_max_size_recommendation( $settings );
	}

	/**
	 * Surface a part-size *recommendation* sourced directly from
	 * ArchiveOperationEstimator's throughput derivation, independent of whether
	 * any job's own configured size was ever actually narrowed (#739).
	 *
	 * Moved here from SettingsDriftAdvisor::archive_max_size_recommendation()
	 * (#1028 direction 3): a materially-better size existing is a suggestion
	 * ("this could be better"), not evidence a real job was ever narrowed by the
	 * safety cap ("this happened this run", which stays on the health-advisory
	 * pipeline as SettingsDriftAdvisor::archive_max_size_drift_from_job()).
	 * ArchiveOperationEstimator::recommended_part_size_bytes() already applies
	 * the #714 materiality gate so an imperceptible saving is not surfaced.
	 *
	 * @since 1.37.2
	 *
	 * @param array<string, mixed> $settings SettingsManager::get_all() shape.
	 * @return array<string, array{current: mixed, suggested: mixed}> Zero or one entry keyed 'archive_max_size_mb'.
	 */
	private static function archive_max_size_recommendation( array $settings ): array {
		$configured_mb = (int) ( $settings['archive_max_size_mb'] ?? 0 );
		if ( $configured_mb <= 0 ) {
			return [];
		}

		$recommended_bytes = ArchiveOperationEstimator::recommended_part_size_bytes( $configured_mb * 1024 * 1024 );
		if ( null === $recommended_bytes ) {
			return [];
		}

		$recommended_mb = (int) round( $recommended_bytes / ( 1024 * 1024 ) );
		if ( $recommended_mb === $configured_mb || $recommended_mb <= 0 ) {
			return [];
		}

		if ( $recommended_mb < $configured_mb ) {
			// HostCapabilityDetector::suggest_settings() only ever narrows
			// archive_max_size_mb via min() against this persisted value (#664) --
			// persisting a *larger* recommendation here would be silently discarded
			// there, so only the narrowing direction is worth recording for
			// "Apply recommended settings" to pick up. The widening direction still
			// reaches the operator through the suggestion text.
			HostPerformanceProfile::record_effective_archive_max_size_mb( $recommended_mb );
		}

		return [
			'archive_max_size_mb' => [
				'current'   => $configured_mb,
				'suggested' => $recommended_mb,
			],
		];
	}

	/**
	 * Get the currently persisted suggestion batch, if any.
	 *
	 * @since 1.37.2
	 *
	 * @return array{suggestions: array<string, array{current: mixed, suggested: mixed}>, measured_io_mbps: float|null, close_seconds_per_mb: float|null, updated_at: int}|null
	 */
	public static function get_current(): ?array {
		$stored = \get_option( self::OPTION_KEY, null );
		if ( ! \is_array( $stored ) || empty( $stored['suggestions'] ) || ! \is_array( $stored['suggestions'] ) ) {
			return null;
		}
		return $stored;
	}

	/**
	 * Knobs whose suggested *target* is derived from this host's own measurement,
	 * rather than being a fixed preset constant (#962).
	 *
	 * Only archive_max_size_mb qualifies: it comes from
	 * ArchiveOperationEstimator's measured close throughput. Every knob
	 * detect_io_constrained_drift() reports is the io_constrained preset's
	 * constant, identical for every host at or below the 10 MB/s threshold -- the
	 * measurement decides *whether* to suggest, never *what* to suggest.
	 *
	 * @since 1.39.1
	 * @var array<int, string>
	 */
	private const MEASURED_TARGET_KNOBS = [ 'archive_max_size_mb' ];

	/**
	 * Build one human-readable "Setting name from X to Y" line per suggested
	 * knob, using the same label/unit formatting the health-advisory disclosure
	 * uses (#957/#1028) so the two tiers describe the same settings identically.
	 *
	 * Each line also states where its target came from (#962). Before this, the
	 * notice introduced every suggestion as "measured evidence", which was true of
	 * exactly one of them; a user who checked what the others actually do would
	 * find fixed constants and conclude the recommendation engine does not
	 * understand its own settings. Saying which is which costs a clause and keeps
	 * the measured recommendation trustworthy.
	 *
	 * @since 1.37.2
	 *
	 * @param array<string, array{current: mixed, suggested: mixed}> $suggestions Suggested knob => {current, suggested}.
	 * @return array<int, string> One formatted line per knob.
	 */
	public static function describe( array $suggestions ): array {
		$lines = [];
		foreach ( $suggestions as $knob => $values ) {
			$change = sprintf(
				/* translators: %1$s: setting name as shown on the Settings page, %2$s: currently saved value, %3$s: suggested value. */
				__( '%1$s from %2$s to %3$s', 'backupridge' ),
				SettingsKnobFormatter::label( $knob ),
				SettingsKnobFormatter::format_value( $knob, $values['current'] ),
				SettingsKnobFormatter::format_value( $knob, $values['suggested'] )
			);

			$basis = in_array( $knob, self::MEASURED_TARGET_KNOBS, true )
				/* translators: appended to a suggested settings change whose target value was calculated from this site's own measurements. */
				? __( 'calculated from this server\'s measured backup speed', 'backupridge' )
				/* translators: appended to a suggested settings change whose target value is a fixed safer default, not a calculated one. */
				: __( 'a safer standard value for slow servers, not calculated from your measurements', 'backupridge' );

			$lines[] = sprintf(
				/* translators: %1$s: "Setting name from X to Y", %2$s: short phrase saying where the suggested value came from. */
				__( '%1$s -- %2$s', 'backupridge' ),
				$change,
				$basis
			);
		}
		return $lines;
	}
}
