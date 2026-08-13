<?php
/**
 * Tells the user when saved performance settings disagree with measured host
 * evidence, not just what Auto-detect would recommend (#639).
 *
 * HostCapabilityDetector::detect_io_constrained_drift() already knows how to diff a
 * saved configuration against measured archive throughput; this class is the trigger
 * point and the delivery. It reacts to `backupridge_backup_finalized` -- the point at
 * which the engine already has the user's attention -- and, when the saved settings
 * are looser than the measurement supports, fires the existing health-advisory
 * pipeline (`backupridge_health_advisory_triggered`) so HealthAdvisoryNotifier's
 * admin notice, "Apply recommended settings" button, and rate-limited email all work
 * unchanged.
 *
 * Also folds in the just-finalized job's own effective_limits.archive_max_size_mb
 * (#664/#668): a job-specific measured value the preset-baseline drift check above
 * deliberately does not cover -- see archive_max_size_drift_from_job().
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Progress;

use BackupRidge\Admin\SettingsManager;
use BackupRidge\Utils\ArchiveOperationEstimator;
use BackupRidge\Utils\HostCapabilityDetector;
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
	 * Compare the saved settings against measured IO evidence and, when they
	 * disagree in the direction that matters (saved is looser than measured), fire
	 * the existing health-advisory pipeline naming the specific knobs and evidence.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $job Finalized job array (as passed by BackupEngine).
	 * @return void
	 */
	public static function on_backup_finalized( array $job ): void {
		$settings = ( new SettingsManager() )->get_all();

		// Job-specific evidence (a concrete "this happened this run") takes priority
		// over the general recommendation below when both would name
		// archive_max_size_mb: only compute -- and let its HostPerformanceProfile
		// persistence run -- the general recommendation when the job-specific check
		// found nothing, so the two can never race to persist different values for
		// the same knob (#739).
		$archive_max_size_drift = self::archive_max_size_drift_from_job( $job, $settings );
		$drift                  = HostCapabilityDetector::detect_io_constrained_drift( $settings )
			+ $archive_max_size_drift
			+ ( empty( $archive_max_size_drift ) ? self::archive_max_size_recommendation( $settings ) : [] );

		if ( empty( $drift ) ) {
			// Nothing looser than the evidence supports right now -- clear any stored
			// signature so a future recurrence (even one identical to an old one)
			// notifies again rather than being mistaken for "already told them".
			\delete_option( self::LAST_SIGNATURE_OPTION );
			return;
		}

		$signature = \md5( (string) \wp_json_encode( $drift ) );
		if ( \get_option( self::LAST_SIGNATURE_OPTION ) === $signature ) {
			return;
		}
		\update_option( self::LAST_SIGNATURE_OPTION, $signature, false );

		$job_id  = (string) ( $job['id'] ?? '' );
		$message = self::build_message( $drift, HostCapabilityDetector::get_measured_io_mbps() );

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
	 * Also deliberately separate from archive_max_size_recommendation() below (#739):
	 * that method surfaces a throughput-derived *recommendation* independent of
	 * whether any job actually ran narrower -- this one only fires when the
	 * configured size genuinely caused a problem this run (the sanctioned
	 * "serious issue" auto-shrink, #739's policy). PART_SIZE_MEASURED_BOUND_REASONS
	 * is 'safety_cap' only since #739 removed the throughput objective from the
	 * binding path -- a job's own effective_limits can no longer disagree with its
	 * configured size for any other reason.
	 *
	 * Persists the value to HostPerformanceProfile so
	 * HostCapabilityDetector::suggest_settings() -- and therefore "Apply recommended
	 * settings" -- can offer it without needing a fresh probe to rediscover it. Never
	 * writes to backupridge_settings itself (#668's auto-apply policy: part count
	 * changes the shape of the artifact, so persisting the setting stays the user's
	 * call even while the job ran at the better effective value).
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

		HostPerformanceProfile::record_effective_archive_max_size_mb( $effective );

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
	 * Surface a part-size *recommendation* sourced directly from
	 * ArchiveOperationEstimator's throughput derivation, independent of whether
	 * this (or any) job's own configured size was ever actually narrowed (#739).
	 *
	 * Distinct from archive_max_size_drift_from_job() above: that method only fires
	 * when the safety cap genuinely forced this job below its configured size (a
	 * problem that happened). This one fires whenever measured evidence indicates a
	 * *materially* better size exists -- smaller on a slow host, or larger on a
	 * fast host once real per-part overhead is measured (the #689 P* case) -- even
	 * on a job that completed at its configured size without incident. Delivered
	 * through the same advisory pipeline and never auto-applied (#668's rule);
	 * ArchiveOperationEstimator::recommended_part_size_bytes() already applies the
	 * #714 materiality gate so an imperceptible saving is not surfaced as "drift".
	 *
	 * When both this and archive_max_size_drift_from_job() would fire for the same
	 * job, the caller's array union keeps the job-specific evidence (a concrete
	 * "this happened") over the general recommendation.
	 *
	 * @since 1.0.0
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
			// reaches the operator through the advisory message text below.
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
	 * Build the plain-language advisory message naming the specific knobs and the
	 * measured evidence behind them -- never the preset labels (#639): after #631 the
	 * effective configuration is a combination of presets, and naming one would
	 * misdescribe it.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, array{current: mixed, suggested: mixed}> $drift            Drifted knobs from detect_io_constrained_drift().
	 * @param float|null                                             $measured_io_mbps Measured sustained throughput in MB/s, if known.
	 * @return string Advisory message.
	 */
	private static function build_message( array $drift, ?float $measured_io_mbps ): string {
		$knob_descriptions = [];
		foreach ( $drift as $knob => $values ) {
			$knob_descriptions[] = sprintf( '%s (%s → %s)', $knob, $values['current'], $values['suggested'] );
		}

		$intro = null !== $measured_io_mbps
			? sprintf(
				/* translators: %s: measured sustained disk write throughput in MB/s. */
				__( 'Your backups are writing at ~%s MB/s, measured across real runs on this host.', 'backupridge' ),
				number_format_i18n( $measured_io_mbps, 2 )
			)
			: __( 'This host has measured disk throughput slower than several saved settings assume.', 'backupridge' );

		$knob_list = sprintf(
			/* translators: %1$d: number of settings, %2$s: comma-separated "name (from -> to)" list. */
			_n(
				'%1$d saved setting is looser than that measurement supports: %2$s.',
				'%1$d saved settings are looser than that measurement supports: %2$s.',
				count( $drift ),
				'backupridge'
			),
			count( $drift ),
			implode( ', ', $knob_descriptions )
		);

		return __( 'Settings drift: ', 'backupridge' ) . $intro . ' ' . $knob_list . ' ' . __( 'Apply recommended settings to bring them in line.', 'backupridge' );
	}
}
