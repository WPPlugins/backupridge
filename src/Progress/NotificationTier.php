<?php
/**
 * Names the three severities the plugin ever tells the user something in
 * (#1028), so every notification surface can be reasoned about by which tier
 * it belongs to instead of each new one inventing its own styling/channel
 * rules from scratch.
 *
 * This is a documentation/constants class, not a dispatcher: each tier's
 * existing delivery mechanism stays where it is (a hook, a transient, an
 * options-backed collector) rather than being funneled through one method
 * here, because the three tiers differ in more than styling -- incident and
 * degradation are both push-notified (admin notice + rate-limited email),
 * while a suggestion is deliberately pull-only (never emailed, see
 * PerformanceSuggestions). What this class gives every call site is a shared
 * vocabulary and a single place documenting which concrete pipeline
 * implements which tier.
 *
 * @package BackupRidge
 * @since 1.37.2
 */

namespace BackupRidge\Progress;

defined( 'ABSPATH' ) || exit;

/**
 * Class NotificationTier
 *
 * @since 1.37.2
 */
class NotificationTier {

	/**
	 * Backup failed, or is certain to: retention pass failure, failed job email.
	 * Delivered by \BackupRidge\Core\FailureNotifier (#1025) and
	 * \BackupRidge\Storage\RetentionErrorNotifier. Always actionable, never
	 * batched or snoozed.
	 *
	 * @var string
	 */
	public const INCIDENT = 'incident';

	/**
	 * Running (or a specific just-finished job) but sick: sustained throughput
	 * decay, an ETA blowout, or the safety cap actually narrowing a real job
	 * below its configured size (#664/#668). Delivered via the
	 * `backupridge_health_advisory_triggered` pipeline
	 * (\BackupRidge\Progress\HealthAdvisoryNotifier, fed by StatusManager's
	 * live degradation/ETA check and SettingsDriftAdvisor's job-specific
	 * drift-from-job disclosure). Rendered as notice-warning, rate-limited
	 * email for unattended scheduled runs, and auto-resolves once the
	 * condition is no longer observed.
	 *
	 * @var string
	 */
	public const DEGRADATION = 'degradation';

	/**
	 * Everything already works; settings could be tuned better. Delivered by
	 * \BackupRidge\Progress\PerformanceSuggestions (#1028) -- notice-info,
	 * never emailed, batched into one card, long snooze. Never routed through
	 * the health-advisory pipeline: an optimization hint is not evidence of a
	 * problem, and presenting it with incident/degradation styling is what
	 * trained users to dismiss the channel that also carries real warnings
	 * (the #1028 field observation).
	 *
	 * @var string
	 */
	public const SUGGESTION = 'suggestion';
}
