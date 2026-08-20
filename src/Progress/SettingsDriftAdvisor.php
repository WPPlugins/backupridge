<?php
/**
 * Discloses the "degradation" tier's job-specific safety-cap narrowing
 * (#1028's NotificationTier::DEGRADATION): when a just-finished job's own
 * measured close throughput forced the effective archive part size below the
 * saved setting (#664/#668), this is a concrete "this happened this run",
 * not a general recommendation -- it stays on the health-advisory pipeline
 * (`backupridge_health_advisory_triggered`) so HealthAdvisoryNotifier's admin
 * notice, "Apply recommended settings" button, and rate-limited email all
 * keep working for it.
 *
 * Until #1028, this class also carried two *recommendation*-class checks
 * (HostCapabilityDetector::detect_io_constrained_drift() and a throughput-derived
 * archive_max_size_mb suggestion) through the same pipeline -- "this could be
 * better" dressed as "this broke". Both moved to PerformanceSuggestions, which
 * delivers them through the new suggestion tier instead (notice-info, never
 * emailed, batched, long snooze). This class now only ever fires for the
 * evidenced, job-specific narrowing.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Progress;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Utils\ArchiveOperationEstimator;
use BackupRidge\Utils\HostPerformanceProfile;

defined( 'ABSPATH' ) || exit;

/**
 * Class SettingsDriftAdvisor
 *
 * @since 1.0.0
 */
class SettingsDriftAdvisor {

	/**
	 * Option storing a signature of the last-notified drift, so the advisory fires
	 * once per host-profile change rather than once per job (#639): every job has a
	 * unique id, so HealthAdvisoryNotifier's own per-job email cooldown cannot dedupe
	 * this on its own. Cleared whenever the drift resolves, so a later recurrence --
	 * even one that happens to match a prior signature -- notifies again instead of
	 * being silently suppressed by stale state.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const LAST_SIGNATURE_OPTION = 'backupridge_settings_drift_signature';

	/**
	 * Register the action listener (call once, e.g. from Plugin::init()).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'backupridge_backup_finalized', [ self::class, 'on_backup_finalized' ], 10, 1 );
	}

	/**
	 * Compare the just-finalized job's own effective_limits against the saved
	 * setting and, when the safety cap genuinely narrowed it (a concrete "this
	 * happened this run"), fire the existing health-advisory pipeline naming the
	 * specific knob and evidence.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Finalized job array (as passed by BackupEngine).
	 * @return void
	 */
	public static function on_backup_finalized( array $job ): void {
		$settings = ( new SettingsManager() )->get_all();
		$job_id   = (string) ( $job['id'] ?? '' );

		$drift = self::archive_max_size_drift_from_job( $job, $settings );

		if ( empty( $drift ) ) {
			// Nothing looser than the evidence supports right now -- clear any stored
			// signature so a future recurrence (even one identical to an old one)
			// notifies again rather than being mistaken for "already told them", and
			// auto-resolve a still-visible notice this same job's own evidence no
			// longer supports (#1028 direction 4).
			\delete_option( self::LAST_SIGNATURE_OPTION );
			HealthAdvisoryNotifier::clear_for_job( $job_id );
			return;
		}

		$signature = \md5( (string) \wp_json_encode( $drift ) );
		if ( \get_option( self::LAST_SIGNATURE_OPTION ) === $signature ) {
			return;
		}
		\update_option( self::LAST_SIGNATURE_OPTION, $signature, false );

		$message = self::build_message( $drift, ArchiveOperationEstimator::get_close_seconds_per_mb() );

		\do_action( 'backupridge_health_advisory_triggered', $job_id, $message );
	}

	/**
	 * Diff the just-finalized job's own effective_limits.archive_max_size_mb against
	 * the saved setting (#668), i.e. surface it as a *serious-issue* override notice:
	 * the safety cap (#518) actually narrowed a real job below the configured size
	 * because a close at that size did not fit the slice budget.
	 *
	 * Deliberately separate from detect_io_constrained_drift(): that method compares
	 * the saved settings against the io_constrained *preset baseline*, and explicitly
	 * excludes archive_max_size_mb because a preset baseline has no evidence-only safe
	 * direction for it (see HostCapabilityDetector::apply_io_constrained_floor()'s
	 * docblock). This closes that gap with a more precise signal: not a preset guess,
	 * but the actual value this specific job's measured close throughput supported,
	 * already recorded in its manifest.
	 *
	 * PART_SIZE_MEASURED_BOUND_REASONS is 'safety_cap' only since #739 removed the
	 * throughput objective from the binding path -- a job's own effective_limits
	 * can no longer disagree with its configured size for any other reason.
	 * PerformanceSuggestions::archive_max_size_recommendation() is the separate,
	 * general-recommendation counterpart to this job-specific check (#1028): it
	 * fires whenever measured evidence indicates a materially better size exists,
	 * independent of whether any job actually ran narrower.
	 *
	 * Persists the value (and which CLOSE_FIT_BASIS_* evidence produced it, #1027)
	 * to HostPerformanceProfile so HostCapabilityDetector::suggest_settings() --
	 * and therefore "Apply recommended settings" -- can offer it without needing a
	 * fresh probe to rediscover it. Never writes to backupridge_settings itself
	 * (#668's auto-apply policy: part count changes the shape of the artifact, so
	 * persisting the setting stays the user's call even while the job ran at the
	 * better effective value).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job      Finalized job array (as passed by BackupEngine).
	 * @param array<string, mixed> $settings SettingsManager::get_all() shape.
	 * @return array<string, array{current: mixed, suggested: mixed}> Zero or one entry keyed 'archive_max_size_mb'.
	 */
	private static function archive_max_size_drift_from_job( array $job, array $settings ): array {
		$limits = $job['manifest']['effective_limits']['archive_max_size_mb'] ?? null;
		if ( ! is_array( $limits ) || ! in_array( $limits['bound_by'] ?? null, ArchiveOperationEstimator::PART_SIZE_MEASURED_BOUND_REASONS, true ) ) {
			return [];
		}

		$configured = (int) ( $limits['configured'] ?? 0 );
		$effective  = (int) ( $limits['effective'] ?? 0 );
		if ( $effective <= 0 || $effective >= $configured ) {
			return [];
		}

		$basis = (string) ( $limits['close_fit_basis'] ?? '' );
		// The budget that cap was derived against travels with it (#961): the value is
		// slice-relative, and suggest_settings() -- which may itself propose a longer
		// slice -- has to re-derive rather than replay a number from another regime.
		$close_fit_seconds = (float) ( $limits['close_fit_seconds'] ?? 0.0 );
		HostPerformanceProfile::record_effective_archive_max_size_mb( $effective, $basis, $close_fit_seconds );

		$saved = (int) ( $settings['archive_max_size_mb'] ?? $configured );
		if ( $saved <= $effective ) {
			// The saved setting has already caught up (or was already tighter) since
			// this job started -- nothing left to disclose.
			return [];
		}

		return [
			'archive_max_size_mb' => [
				'current'   => $saved,
				'suggested' => $effective,
			],
		];
	}

	/**
	 * Build the plain-language advisory message naming the specific knobs and the
	 * measured evidence behind them -- never the preset labels (#639): after #631 the
	 * effective configuration is a combination of presets, and naming one would
	 * misdescribe it.
	 *
	 * Written for a non-technical reader deciding between "Apply recommended
	 * settings" and "Dismiss" (#957): knobs are named by their Settings-page field
	 * labels with units (never raw option keys), and the message states what keeping
	 * the current values risks, what accepting changes, and when dismissing is fine.
	 * Must stay plain text: the admin notice renders it through esc_html() and the
	 * advisory email sends it verbatim as the body.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, array{current: mixed, suggested: mixed}> $drift                Drifted knobs from archive_max_size_drift_from_job().
	 * @param float|null                                             $close_seconds_per_mb Measured archive-part close throughput in seconds per MB, if known.
	 * @return string Advisory message.
	 */
	private static function build_message( array $drift, ?float $close_seconds_per_mb ): string {
		$knob_descriptions = [];
		foreach ( $drift as $knob => $values ) {
			$knob_descriptions[] = sprintf(
				/* translators: %1$s: setting name as shown on the Settings page, %2$s: currently saved value, %3$s: recommended value. */
				__( '%1$s from %2$s to %3$s', 'backupridge' ),
				SettingsKnobFormatter::label( $knob ),
				SettingsKnobFormatter::format_value( $knob, $values['current'] ),
				SettingsKnobFormatter::format_value( $knob, $values['suggested'] )
			);
		}

		$intro = null !== $close_seconds_per_mb
			? sprintf(
				/* translators: %s: measured archive-part close throughput in seconds per MB. */
				__( 'Backup performance check: during recent backups, closing an archive part on this server took about %s seconds per MB.', 'backupridge' ),
				number_format_i18n( $close_seconds_per_mb, 2 )
			)
			: __( 'Backup performance check: recent backups show this server writes backup data more slowly than your saved settings expect.', 'backupridge' );

		$risk = sprintf(
			/* translators: %d: number of affected settings. */
			_n(
				'%d of your saved backup settings is tuned for a faster server than that, which makes backups more likely to slow down your site, hit server time limits, or fail partway through.',
				'%d of your saved backup settings are tuned for a faster server than that, which makes backups more likely to slow down your site, hit server time limits, or fail partway through.',
				count( $drift ),
				'backupridge'
			),
			count( $drift )
		);

		$decision = __( 'Accepting the recommendation resizes each backup step to match the speed this server can actually sustain, so backups are more likely to finish reliably; the trade-off is that a backup may take somewhat longer. What gets backed up stays exactly the same, and you can change any setting back later. If your backups already complete without problems, you can dismiss this and keep your current settings.', 'backupridge' );

		$knob_list = sprintf(
			/* translators: %s: semicolon-separated list of "Setting name from X to Y" items. */
			__( 'Recommended changes: %s.', 'backupridge' ),
			implode( '; ', $knob_descriptions )
		);

		return $intro . ' ' . $risk . ' ' . $decision . ' ' . $knob_list;
	}
}
