<?php
/**
 * Host capability detector
 *
 * Probes PHP and server configuration to detect limitations and suggest
 * optimal backup settings. Run via AJAX when the user clicks "Auto-detect"
 * in the Resumption & Reliability settings section.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit used during capability probe only.

/**
 * Detects host capabilities and suggests optimal backup settings.
 *
 * @since 1.0.0
 */
class HostCapabilityDetector {

	/**
	 * Disk write throughput at or below this (MB/s) recommends the io_constrained preset (#449/#588).
	 *
	 * @since 1.0.0
	 */
	private const IO_CONSTRAINED_MBPS_THRESHOLD = 10.0;

	/**
	 * Disk write throughput at or below this (MB/s), but above the constrained
	 * threshold, is classified as the 'moderate' io_tier (#449/#588).
	 *
	 * @since 1.0.0
	 */
	private const IO_MODERATE_MBPS_THRESHOLD = 50.0;

	/**
	 * Option key caching the last measured disk I/O probe result so it can be
	 * embedded in backup manifests / support bundles (#449/#591) without ever
	 * re-running the probe during a backup -- the probe only ever runs here, from
	 * the manual "Auto-detect" AJAX action.
	 *
	 * @since 1.0.0
	 */
	private const IO_PROBE_CACHE_OPTION_KEY = 'backupridge_last_io_probe';

	/**
	 * `io_tier_source` value meaning the tier came from sustained, real-workload
	 * archive throughput observed across backups (#610).
	 *
	 * @since 1.0.0
	 */
	public const IO_TIER_SOURCE_MEASURED = 'measured';

	/**
	 * `io_tier_source` value meaning the tier came from the short synthetic write
	 * probe only, because no real backup throughput has been observed yet (#610).
	 *
	 * @since 1.0.0
	 */
	public const IO_TIER_SOURCE_PROBE = 'probe';

	/**
	 * `io_tier_source` value meaning the tier came from the Auto-detect zip-close
	 * probe's *seed* of the estimator (#666) rather than from real backup runs (#963).
	 *
	 * The in-between state #610's two labels had no room for. The seed is a genuine
	 * ZipArchive close timed on the same basis real samples use -- good enough to tune
	 * a first job from, which is why it is still consumed as the effective IO figure --
	 * but it is one synthetic sample, not sustained throughput across real backups.
	 * Reporting it as `measured` is what let manifests and support bundles describe a
	 * single probe as backup evidence, and it is exactly the mislabeled provenance that
	 * produced wrong analyses in #611's history.
	 *
	 * Consumers that gate on evidence quality (detect_io_constrained_drift(),
	 * RestoreEngine::map_io_tier_to_import_overrides()) test for
	 * IO_TIER_SOURCE_MEASURED specifically, so they correctly decline to act on this.
	 *
	 * @since 1.39.1
	 */
	public const IO_TIER_SOURCE_PROBE_SEEDED = 'probe_seeded';

	/**
	 * `io_tier_source` value recorded in environment snapshots when no measurement of
	 * any kind exists yet — Auto-detect never run, no timed archive-part close (#660).
	 * A diagnostic record only: nothing tunes from it, and the tier stays null.
	 *
	 * @since 1.0.0
	 */
	public const IO_TIER_SOURCE_NEVER_MEASURED = 'never_measured';

	/**
	 * Recommend the closest performance preset id for the current host.
	 *
	 * Auto-detect uses this as a baseline, then fine-tunes based on capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Detected capabilities from detect().
	 * @return string Preset id (e.g. low_ram, slow, default, fast).
	 */
	public function recommend_preset_id( array $capabilities ): string {
		$window      = (int) ( $capabilities['effective_execution_window'] ?? 30 );
		$loopback_ok = 'ok' === ( $capabilities['loopback_status'] ?? 'unknown' );
		$stl_works   = ! empty( $capabilities['set_time_limit_works'] );
		$mem_bytes   = (int) ( $capabilities['memory_limit_bytes'] ?? 0 );

		$system_total_bytes = $this->get_system_ram_bytes();

		// Strong signal for low RAM.
		if ( ( $mem_bytes > 0 && $mem_bytes <= 512 * 1024 * 1024 )
			|| ( $system_total_bytes > 0 && $system_total_bytes <= 4 * 1024 * 1024 * 1024 ) ) {
			return 'low_ram';
		}

		// Effective IO throughput at or below the threshold: the host is
		// IO-constrained (#449/#588). Sustained, observed archive throughput wins over
		// the synthetic burst probe when both exist (#610). RAM is checked first above
		// since a low-RAM host is handled by a dedicated preset regardless of disk speed.
		$io_mbps = $this->effective_io_mbps( $capabilities );
		if ( null !== $io_mbps && $io_mbps <= self::IO_CONSTRAINED_MBPS_THRESHOLD ) {
			return 'io_constrained';
		}

		// When loopback fails, resumption tends to be less reliable; use the "large site / unreliable cron" preset as baseline.
		if ( ! $loopback_ok ) {
			return 'large_site';
		}

		// Fast host: long effective window and can extend time limits.
		if ( $window >= 200 && $stl_works ) {
			return 'fast';
		}

		// Window-based fallback, reached only when nothing above matched (adequate RAM,
		// IO not constrained, loopback fine, but the window is too short for 'fast').
		//
		// The band names read backwards at a glance and are worth stating plainly
		// (#964 item 5): a *longer* window selects 'slow' (180 s slices) while a
		// *shorter* one selects 'default' (45 s). That is deliberate, not inverted.
		// The preset names describe the host's throughput class, not how restricted it
		// is, and the slice length is bounded by the window regardless: a host that can
		// only run 40 s per request cannot use 180 s slices, so offering it the 'slow'
		// preset would just be clamped straight back down by the window clamp in
		// suggest_settings(). Handing it 'default' instead states the same outcome
		// without implying a long-slice strategy it cannot execute. Only a host with
		// room to actually spend 180 s in one request is offered that trade.
		if ( $window >= 60 ) {
			return 'slow';
		}

		return 'default';
	}

	/**
	 * Run all host capability probes.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Detected capabilities.
	 */
	public function detect(): array {
		$max_exec     = (int) \ini_get( 'max_execution_time' );
		$capabilities = [
			'php_version'                     => PHP_VERSION,
			'max_execution_time'              => $max_exec,
			'max_execution_time_display'      => $this->format_max_execution_time_display( $max_exec ),
			'set_time_limit_works'            => $this->test_set_time_limit(),
			'memory_limit'               => (string) \ini_get( 'memory_limit' ),
			'memory_limit_bytes'         => $this->parse_bytes( (string) \ini_get( 'memory_limit' ) ),
			'disabled_functions'         => $this->get_disabled_functions(),
			'php_extensions'             => $this->get_relevant_extensions(),
			'server_software'            => \sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ?? '' ) ),
			'sapi'                       => PHP_SAPI,
			'wp_cron_disabled'           => \defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'loopback_status'            => $this->test_loopback(),
			'disk_free_bytes'            => $this->get_disk_free_space(),
			'backups_dir_bytes'          => $this->get_backups_dir_bytes(),
			'mysqldump_available'        => $this->test_mysqldump(),
			'effective_execution_window' => 0,
		];

		// Persist this probe outcome (#659): unlike the rest of this array, which is
		// re-derived fresh every call, the loopback result is otherwise only ever
		// seen by the "Auto-detect" AJAX response and thrown away. Storing it lets
		// AdminPage's parallel-uploads nudge rely on a fresh, real probe instead of
		// re-testing loopback on every page load.
		HostPerformanceProfile::record_loopback_status( $capabilities['loopback_status'] );

		$capabilities += $this->test_disk_io();

		$capabilities['effective_execution_window'] = $this->calculate_effective_window( $capabilities );

		// Cross-job measured host profile (#520): rides along in the capabilities
		// array so it is automatically included wherever detect() output already
		// flows, e.g. the Support Bundle (SupportBundle::generate()).
		$capabilities['measured_host_profile'] = HostPerformanceProfile::get_summary();

		return $capabilities;
	}

	/**
	 * Explain, in plain language, which measurements or probes drove the
	 * recommendation -- shown alongside the suggestion so a one-click "Apply
	 * recommended settings" action (#521) is trustworthy rather than a black box.
	 *
	 * Prefers measured, cross-job data (#520/#522) over same-request probes: a
	 * measured kill window or archiving rate reflects what the host actually does
	 * across real backup runs, while a probe only reflects what PHP reports on this
	 * one request.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Detected capabilities from detect().
	 * @return array<int, string> Human-readable explanation lines.
	 */
	public function explain( array $capabilities ): array {
		$profile = $capabilities['measured_host_profile'] ?? HostPerformanceProfile::get_summary();
		$lines   = [];

		if ( ! empty( $profile['kill_window_fresh'] ) && null !== ( $profile['kill_window_seconds'] ?? null ) ) {
			$lines[] = sprintf(
				/* translators: %d: measured kill window in seconds. */
				__( 'Measured kill window: ~%ds, based on real backup runs on this host (not just a probe).', 'backupridge' ),
				(int) round( $profile['kill_window_seconds'] )
			);
		} else {
			$window  = (int) ( $capabilities['effective_execution_window'] ?? 0 );
			$lines[] = sprintf(
				/* translators: %d: probed execution window in seconds. */
				__( 'Estimated execution window: ~%ds, based on this request\'s PHP limits (no measured data yet -- this will improve after your first backups run).', 'backupridge' ),
				$window
			);
		}

		if ( null !== ( $profile['files_per_minute'] ?? null ) ) {
			$lines[] = sprintf(
				/* translators: %s: measured files-per-minute archiving rate. */
				__( 'Measured file archiving rate: ~%s files/min.', 'backupridge' ),
				number_format_i18n( (float) $profile['files_per_minute'], 1 )
			);
		}

		if ( null !== ( $profile['slice_survival_rate'] ?? null ) ) {
			$lines[] = sprintf(
				/* translators: %d: percentage of slices that hand off voluntarily rather than being watchdog-rescued. */
				__( 'Measured slice reliability: %d%% of recent segments finished on their own (the rest were rescued after an apparent host kill).', 'backupridge' ),
				(int) round( (float) $profile['slice_survival_rate'] * 100 )
			);
		}

		if ( ArchiveOperationEstimator::has_measured_close_throughput() ) {
			$seconds_per_mb = ArchiveOperationEstimator::get_close_seconds_per_mb();
			if ( $seconds_per_mb > 0.0 ) {
				$lines[] = sprintf(
					/* translators: %s: measured archive-part close throughput in MB/s. */
					__( 'Measured archive close throughput: ~%s MB/s.', 'backupridge' ),
					number_format_i18n( 1 / $seconds_per_mb, 2 )
				);
			}
		}

		$disk_write_mbps = $capabilities['disk_write_mbps'] ?? null;
		if ( null !== $disk_write_mbps ) {
			$lines[] = sprintf(
				/* translators: %s: archive-close probe throughput in MB/s. */
				__( 'Archive close probe: ~%s MB/s (timed while closing two real zip archives during Auto-detect -- the same operation backups spend their time on, but a single short sample rather than sustained throughput).', 'backupridge' ),
				number_format_i18n( (float) $disk_write_mbps, 2 )
			);
		}

		$lines = array_merge( $lines, $this->explain_io_tier( $capabilities ) );

		$mem_bytes = (int) ( $capabilities['memory_limit_bytes'] ?? 0 );
		if ( $mem_bytes > 0 ) {
			$lines[] = sprintf(
				/* translators: %s: PHP memory_limit, human-readable. */
				__( 'PHP memory limit: %s.', 'backupridge' ),
				size_format( $mem_bytes )
			);
		}

		return $lines;
	}

	/**
	 * Explain which IO signal the recommendation is acting on, and say so plainly
	 * when the synthetic probe and the observed archive throughput disagree (#610).
	 *
	 * A support bundle that reports `io_tier: fast` next to an active
	 * `performance_preset: io_constrained` is unreadable without this: the lines below
	 * name the number the engine is actually using and the one it is overriding.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Detected capabilities from detect().
	 * @return array<int, string> Human-readable explanation lines (possibly empty).
	 */
	private function explain_io_tier( array $capabilities ): array {
		$tier = $capabilities['io_tier'] ?? null;
		if ( null === $tier ) {
			return [];
		}

		$lines            = [];
		$measured_io_mbps = $capabilities['measured_io_mbps'] ?? null;

		$source = $capabilities['io_tier_source'] ?? null;

		if ( self::IO_TIER_SOURCE_MEASURED === $source && null !== $measured_io_mbps ) {
			$lines[] = sprintf(
				/* translators: 1: IO tier id (constrained/moderate/fast), 2: measured sustained throughput in MB/s. */
				__( 'IO tier: %1$s, from measured archive throughput (~%2$s MB/s) across real backup runs -- this is what the recommendation acts on.', 'backupridge' ),
				$tier,
				number_format_i18n( (float) $measured_io_mbps, 2 )
			);
		} elseif ( self::IO_TIER_SOURCE_PROBE_SEEDED === $source && null !== $measured_io_mbps ) {
			// Named distinctly from both neighbours (#963): this figure came from the
			// Auto-detect close probe, which is the right operation but a single sample.
			$lines[] = sprintf(
				/* translators: 1: IO tier id (constrained/moderate/fast), 2: probe-derived throughput in MB/s. */
				__( 'IO tier: %1$s, from the Auto-detect archive close probe (~%2$s MB/s). This is what the recommendation acts on for now; it will be replaced once real backup runs have measured sustained throughput.', 'backupridge' ),
				$tier,
				number_format_i18n( (float) $measured_io_mbps, 2 )
			);
		} else {
			$lines[] = sprintf(
				/* translators: %s: IO tier id (constrained/moderate/fast). */
				__( 'IO tier: %s, from the write probe only (no backup has run yet -- this will be replaced by measured throughput once one has).', 'backupridge' ),
				$tier
			);
		}

		$probe_tier = $capabilities['probe_io_tier'] ?? null;
		if ( null !== $probe_tier && $probe_tier !== $tier ) {
			$lines[] = sprintf(
				/* translators: 1: IO tier the disk probe reported, 2: IO tier measured from real backups. */
				__( 'The disk probe rated this host %1$s, but real backup throughput measures %2$s; the measurement wins, because a short probe can run inside a host IO allowance that sustained work does not.', 'backupridge' ),
				$probe_tier,
				$tier
			);
		}

		return $lines;
	}

	/**
	 * Suggest optimal settings based on detected capabilities.
	 *
	 * Returns only performance-related keys (same shape as SettingsManager presets)
	 * so the result can be merged into existing settings.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Detected capabilities from detect().
	 * @return array<string, mixed> Suggested settings keyed by setting name.
	 */
	public function suggest_settings( array $capabilities ): array {
		$window      = (int) ( $capabilities['effective_execution_window'] ?? 30 );
		$loopback_ok = 'ok' === ( $capabilities['loopback_status'] ?? 'unknown' );
		$mem_bytes   = (int) ( $capabilities['memory_limit_bytes'] ?? 0 );

		$preset_id = $this->recommend_preset_id( $capabilities );
		$baselines = self::preset_baselines();

		$suggestions = $baselines[ $preset_id ] ?? $baselines['default'];

		// Memory-aware upload chunk. Never below 5: a 5 MB in-memory chunk fits even a
		// 64 MB PHP limit, and anything smaller fails S3-family multipart's 5 MiB part
		// minimum at CompleteMultipartUpload — after uploading all the data (#959).
		if ( $mem_bytes > 0 && $mem_bytes < 256 * 1024 * 1024 ) {
			$suggestions['upload_chunk_size_mb'] = min( (int) $suggestions['upload_chunk_size_mb'], 5 );
		}

		$php_upload_cap                      = (int) ( PhpUploadLimits::get_import_chunk_limits()['effective_max_chunk_mb'] ?? 100 );
		$suggestions['upload_chunk_size_mb'] = min( (int) $suggestions['upload_chunk_size_mb'], $php_upload_cap );

		// Cap file_batch_size by PHP memory limit and optionally by system RAM.
		$suggestions['file_batch_size'] = $this->cap_file_batch_size_by_memory(
			(int) ( $suggestions['file_batch_size'] ?? 200 ),
			$mem_bytes
		);

		// Keep slice within the effective window when the host is restricted.
		//
		// Clamped to the window itself, with no 30 s floor under it (#964). The floor
		// used to keep the suggestion at 30 s even where the window was shorter -- a
		// host reporting max_execution_time 30 with no working set_time_limit() has a
		// 15 s window -- so the suggested slice exceeded what the host actually
		// enforces, guaranteeing a watchdog rescue every slice on precisely the most
		// restricted hosts. A shorter-than-30 s suggestion is not a problem to protect
		// against here: the engine's own margin logic (ResumptionManager's
		// remaining-time gate, and ArchiveOperationEstimator sizing work against the
		// usable budget) already handles a small budget correctly.
		if ( $window > 0 && (int) $suggestions['resumption_slice_seconds'] > 0 ) {
			$suggestions['resumption_slice_seconds'] = min( (int) $suggestions['resumption_slice_seconds'], $window );
		}

		// When loopback fails, prefer shorter max interval (WP-Cron can be sluggish).
		if ( ! $loopback_ok ) {
			$suggestions['resume_interval_max'] = min( (int) $suggestions['resume_interval_max'], 300 );
		}

		// Honor a measured IO constraint even when another signal picked the baseline
		// preset (#610).
		if ( 'io_constrained' !== $preset_id
			&& 'constrained' === self::classify_io_tier( $this->effective_io_mbps( $capabilities ) ) ) {
			$suggestions = $this->apply_io_constrained_floor( $suggestions, $baselines['io_constrained'] );
		}

		// Deliberately excluded from apply_io_constrained_floor() above: a preset
		// baseline has no evidence-only safe direction for archive_max_size_mb (it's a
		// ceiling the runtime cap tightens, not a preset concern). This is the more
		// precise signal that gap left open -- the actual value a real completed job's
		// measured close throughput supported (#664/#668), not a preset guess.
		$measured_archive_cap = $this->measured_archive_cap_mb( (int) ( $suggestions['resumption_slice_seconds'] ?? 0 ) );
		if ( null !== $measured_archive_cap ) {
			$suggestions['archive_max_size_mb'] = min( (int) $suggestions['archive_max_size_mb'], $measured_archive_cap );
		}

		// Cap archive_max_size_mb on hosts with limited total system RAM (#1313): a
		// CloudLinux LVE-capped account (768 MB-1 GB PMEM ceilings are common on cheap
		// shared hosting) can be pushed over its account-wide memory cap by
		// ZipArchive::close()'s buffering at part rotation even though PHP's own
		// memory_limit looks fine, because the LVE ceiling covers every concurrent
		// process on the account, not just this one. Same system-RAM signal
		// cap_file_batch_size_by_memory() already uses for the files phase, applied
		// here to the archive phase's own memory-sensitive knob. Deliberately narrower
		// than that method's tiers -- a part being built is held in memory for the
		// whole part, not one item at a time -- so smaller thresholds bite here.
		$suggestions['archive_max_size_mb'] = $this->cap_archive_max_size_by_memory( (int) $suggestions['archive_max_size_mb'] );

		return $suggestions;
	}

	/**
	 * Cap archive_max_size_mb by total system RAM (#1313).
	 *
	 * @since 1.43.0
	 *
	 * @param int $suggested Suggested archive_max_size_mb before this cap.
	 * @return int Capped archive_max_size_mb.
	 */
	private function cap_archive_max_size_by_memory( int $suggested ): int {
		$system_total_bytes = $this->get_system_ram_bytes();
		if ( $system_total_bytes <= 0 ) {
			// System RAM unknown (e.g. /proc/meminfo not readable on LiteSpeed/shared) --
			// nothing to tighten against; leave the measured/preset value as-is.
			return $suggested;
		}
		if ( $system_total_bytes <= 1024 * 1024 * 1024 ) {
			return min( $suggested, 40 );
		}
		if ( $system_total_bytes <= 2 * 1024 * 1024 * 1024 ) {
			return min( $suggested, 75 );
		}
		if ( $system_total_bytes <= 4 * 1024 * 1024 * 1024 ) {
			return min( $suggested, 100 );
		}
		return $suggested;
	}

	/**
	 * The measured archive part-size ceiling this suggestion should be held to, stated
	 * for the slice the suggestion itself proposes (#961).
	 *
	 * The persisted cap (HostPerformanceProfile) is not an absolute number. When it
	 * came from the runtime safety cap it is slice-relative -- at 2.0 s/MB a 45 s slice
	 * supports ~10 MB while a 240 s slice supports ~53 MB -- and this method is called
	 * from a suggestion that routinely *changes* the slice (the io_constrained baseline
	 * raises it to 240 s). Replaying the stored number there recommended a value from a
	 * regime that no longer applies: ~5x more parts than the suggested slice needs, each
	 * paying #689's per-part fixed overhead.
	 *
	 * So a slice-relative cap is re-derived against the suggested slice through the same
	 * formula the runtime uses (compute_safety_cap_bytes(), which also honours a learned
	 * kill/tolerated window over the pacing slice, #989). A cap with no slice context is
	 * a throughput optimum (#739) that no slice produced, and is replayed as-is. When a
	 * slice-relative cap cannot be re-derived -- no measured close throughput on record,
	 * or the suggested preset does not slice at all -- there is no defensible number to
	 * offer and none is: the preset baseline stands on its own.
	 *
	 * @since 1.39.1
	 *
	 * @param int $suggested_slice_seconds The resumption_slice_seconds this suggestion proposes (0 = no slicing).
	 * @return int|null Cap in MB, or null when no measured cap applies.
	 */
	private function measured_archive_cap_mb( int $suggested_slice_seconds ): ?int {
		$recorded_mb = HostPerformanceProfile::get_fresh_effective_archive_max_size_mb();
		if ( null === $recorded_mb ) {
			return null;
		}

		$recorded_slice = HostPerformanceProfile::get_fresh_effective_archive_max_size_mb_slice_seconds();
		if ( null === $recorded_slice ) {
			return $recorded_mb;
		}

		if ( $suggested_slice_seconds <= 0 || ! ArchiveOperationEstimator::has_measured_close_throughput() ) {
			return null;
		}

		$cap_bytes = ArchiveOperationEstimator::compute_safety_cap_bytes( (float) $suggested_slice_seconds );
		if ( $cap_bytes <= 0 ) {
			return null;
		}

		return max( 1, (int) \floor( $cap_bytes / ( 1024 * 1024 ) ) );
	}

	/**
	 * Per-preset baseline settings, keyed by preset id. THE single source of truth for
	 * every recommendation path: SettingsManager::get_presets() reads its settings
	 * arrays from here (#960 — the two tables had drifted, giving "Apply recommended"
	 * materially worse survival odds than the same-named UI preset), and
	 * suggest_settings() / detect_io_constrained_drift() (#639) consume it directly so
	 * no two paths can quote different figures for the same knob.
	 *
	 * The upload_chunk_size_mb value never goes below 5 in any preset: S3-compatible services
	 * reject multipart parts under 5 MiB at CompleteMultipartUpload, after all data
	 * has been uploaded (#959). ChunkedUploader clamps at runtime as the last line of
	 * defense, but the recommendation must not steer users into the clamp.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>> Preset id => flat settings array.
	 */
	public static function preset_baselines(): array {
		return [
			'low_ram'     => [
				'archive_max_size_mb'      => 250,
				'db_chunk_size'            => 5000,
				'db_insert_buffer_kb'      => 32,
				'file_batch_size'          => 100,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 90,
				'resume_interval_initial'  => 90,
				'resume_interval_min'      => 60,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 50,
				'upload_chunk_size_mb'     => 5,
				'compression_level'        => 3,
			],
			'slow'        => [
				'archive_max_size_mb'      => 500,
				'db_chunk_size'            => 2000,
				'db_insert_buffer_kb'      => 16,
				'file_batch_size'          => 150,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 180,
				'resume_interval_initial'  => 180,
				'resume_interval_min'      => 180,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 50,
				'upload_chunk_size_mb'     => 5,
				'compression_level'        => 2,
			],
			'io_constrained' => [
				// Never above the plugin default (#961). The original 750 predates the
				// #663/#664 close measurements, which established the opposite for
				// exactly this host class: a ZipArchive-style close rewrites the whole
				// part on every flush, so total close work grows with part size
				// (#623's field data confirmed the rewrite amplification). Relaxing the
				// ceiling 7.5x on the slowest hosts also made "Apply recommended
				// settings" *loosen* a limit on a probe-classified host, which #623's
				// exit criterion 2 forbids -- and the runtime safety cap narrowed it
				// again on the first job, so the recommendation immediately tripped the
				// plugin's own drift advisory against itself. Measured evidence still
				// tightens this further at runtime; the preset just no longer guesses
				// upward.
				'archive_max_size_mb'      => 100,
				'db_chunk_size'            => 2000,
				'db_insert_buffer_kb'      => 16,
				// Not above the default (#964). apply_io_constrained_floor() documents
				// this knob as one where "smaller is safer under both memory pressure and
				// IO pressure", and it is in that method's tighten set -- a baseline of
				// 250, larger than default (200), slow (150) and low_ram (100),
				// contradicted its own stated rationale even though the min() still
				// behaved.
				'file_batch_size'          => 200,
				// More pacing by default on measured/selected IO-constrained hosts (#449/#589):
				// yields IO to live traffic instead of just accepting the sustained pressure.
				'backup_intensity'         => 'moderate',
				'resumption_slice_seconds' => 240,
				'resume_interval_initial'  => 240,
				'resume_interval_min'      => 240,
				'resume_interval_max'      => 900,
				// The resume-heaviest host class: the #582 field host passed resumption #49
				// mid-run, and since #549 sitting at the attempts limit for a streak of
				// slices hard-aborts the job — 50 here vs 500 in the UI preset was the
				// completed-vs-aborted difference #960 was filed about.
				'resume_max_attempts'      => 500,
				'upload_chunk_size_mb'     => 5,
				'compression_level'        => 2,
			],
			'large_site'  => [
				'archive_max_size_mb'      => 500,
				'db_chunk_size'            => 10000,
				'db_insert_buffer_kb'      => 50,
				'file_batch_size'          => 200,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 90,
				'resume_interval_initial'  => 180,
				'resume_interval_min'      => 120,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 500,
				'upload_chunk_size_mb'     => 5,
				'compression_level'        => 3,
			],
			'default'     => [
				'archive_max_size_mb'      => 100,
				'db_chunk_size'            => 10000,
				'db_insert_buffer_kb'      => 50,
				'file_batch_size'          => 200,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 45,
				'resume_interval_initial'  => 60,
				'resume_interval_min'      => 60,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 50,
				'upload_chunk_size_mb'     => 5,
				'compression_level'        => 3,
			],
			'fast'        => [
				'archive_max_size_mb'      => 1024,
				'db_chunk_size'            => 25000,
				'db_insert_buffer_kb'      => 128,
				'file_batch_size'          => 500,
				'backup_intensity'         => 'unrestricted',
				'resumption_slice_seconds' => 0,
				'resume_interval_initial'  => 120,
				'resume_interval_min'      => 60,
				'resume_interval_max'      => 900,
				'resume_max_attempts'      => 300,
				'upload_chunk_size_mb'     => 10,
				'compression_level'        => 6,
			],
		];
	}

	/**
	 * Combine a chosen preset with the IO-constrained baseline on a host whose measured
	 * throughput says it is IO-constrained (#610).
	 *
	 * The two constraints are not alternatives to choose between: they mostly govern
	 * different knobs, and where they overlap, one direction is safer for both. This
	 * takes that direction per knob rather than letting whichever preset won the
	 * `recommend_preset_id()` vote silently discard the other's evidence:
	 *
	 * - `db_chunk_size`, `db_insert_buffer_kb`, `file_batch_size`,
	 *   `upload_chunk_size_mb` -- smaller is safer under both memory pressure and IO
	 *   pressure, so the tighter of the two values is taken.
	 * - `backup_intensity` -- pure IO/CPU yielding with no memory cost, so an
	 *   unrestricted suggestion is escalated to the IO baseline's pacing. This is the
	 *   knob #589 built for exactly this purpose.
	 *
	 * Three knobs are deliberately left to the chosen preset:
	 *
	 * - `resumption_slice_seconds` is the one genuine conflict -- the IO baseline wants
	 *   long slices so a multi-minute part close fits in one, while a low-RAM host wants
	 *   short ones to keep peak per-request memory down. Memory wins: an OOM is a hard
	 *   failure, whereas a close too large for a short slice is already handled at
	 *   runtime, because ArchiveOperationEstimator::compute_max_part_bytes() sizes parts
	 *   against the slice budget it is actually given, using measured close throughput.
	 * - `archive_max_size_mb` for the same reason -- it is a ceiling the runtime cap
	 *   tightens from real close measurements, so a preset constant has no evidence to
	 *   add here. (Until #961 the IO baseline's value was also *higher* than every
	 *   other preset's, which would have made applying it here relax rather than
	 *   constrain; that is fixed, but the knob still stays out of this set, because
	 *   the measured cap re-derived in suggest_settings() is the better signal.)
	 * - `compression_level` cuts both ways on a slow disk (less CPU per byte, but more
	 *   bytes written), so there is no safe direction to take without measuring it.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $suggestions Suggested settings from the chosen preset.
	 * @param array<string, mixed> $io_baseline The io_constrained baseline to floor against.
	 * @return array<string, mixed> Suggestions honoring both constraints.
	 */
	private function apply_io_constrained_floor( array $suggestions, array $io_baseline ): array {
		$tighten_to_smaller = [
			'db_chunk_size',
			'db_insert_buffer_kb',
			'file_batch_size',
			'upload_chunk_size_mb',
		];

		foreach ( $tighten_to_smaller as $key ) {
			$suggestions[ $key ] = min( (int) $suggestions[ $key ], (int) $io_baseline[ $key ] );
		}

		if ( 'unrestricted' === $suggestions['backup_intensity'] ) {
			$suggestions['backup_intensity'] = $io_baseline['backup_intensity'];
		}

		return $suggestions;
	}

	/**
	 * Calculate the effective execution window in seconds.
	 *
	 * This is the number of seconds of useful work the plugin can do per request,
	 * accounting for PHP max_execution_time, set_time_limit availability, and
	 * safety buffers.
	 *
	 * A fresh measured kill window (HostPerformanceProfile, #520) takes precedence
	 * over every probe below: probes only observe what PHP *reports*
	 * (max_execution_time, whether set_time_limit() appears to succeed), while the
	 * measured value comes from real backup runs and reflects what the host actually
	 * *enforces*. This is the field case the profile exists for -- a host advertising
	 * set_time_limit() success (probe says 270s) that in practice kills PHP after
	 * ~150s. Once real data exists, it wins regardless of what any probe says.
	 *
	 * A fresh *tolerated* window (#726) sits underneath, and only where no kill has
	 * been observed. That measurement is the opposite bound -- slices this host ran to
	 * completion and handed off from -- so it can only raise the window above what the
	 * probes would allow, never lower it. Before #726 both observations were blended
	 * into the kill window and consumed here as a ceiling, which is how a host with no
	 * execution limit and 100% slice survival ended up capped at whatever slice length
	 * it happened to be running: the tolerance samples could never exceed the budget
	 * that produced them, so the value had no path back up.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Raw capabilities from probe methods.
	 * @return int Effective execution window in seconds.
	 */
	private function calculate_effective_window( array $capabilities ): int {
		$measured = HostPerformanceProfile::get_fresh_kill_window_seconds();
		if ( null !== $measured ) {
			return $measured;
		}

		$max_exec  = (int) ( $capabilities['max_execution_time'] ?? 0 );
		$stl_works = ! empty( $capabilities['set_time_limit_works'] );

		if ( $stl_works || 0 === $max_exec ) {
			// set_time_limit works (we can extend to 300-900s), or execution time is
			// unlimited (CLI or permissive host): the effective window is large.
			$window = 270;
		} else {
			// Restricted: effective window = max_execution_time minus 15s safety buffer.
			$window = max( 15, $max_exec - 15 );
		}

		$tolerated = HostPerformanceProfile::get_fresh_tolerated_window_seconds();
		if ( null !== $tolerated ) {
			$window = max( $window, $tolerated );
		}

		return $window;
	}

	/**
	 * Format max_execution_time for display (0 = no limit in PHP).
	 *
	 * @since 1.0.0
	 *
	 * @param int $max_exec Value from ini_get( 'max_execution_time' ).
	 * @return string Display string, e.g. "30s" or "0 (no limit)".
	 */
	private function format_max_execution_time_display( int $max_exec ): string {
		if ( 0 === $max_exec ) {
			return __( '0 (no limit)', 'backupridge' );
		}
		return $max_exec . 's';
	}

	/**
	 * Test whether set_time_limit() actually works on this host.
	 *
	 * Some hosts disable it or silently ignore it.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if set_time_limit successfully changes the limit.
	 */
	private function test_set_time_limit(): bool {
		if ( ! \function_exists( 'set_time_limit' ) ) {
			return false;
		}

		$disabled = $this->get_disabled_functions();
		if ( in_array( 'set_time_limit', $disabled, true ) ) {
			return false;
		}

		$original = (int) \ini_get( 'max_execution_time' );
		$target   = $original + 60;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Intentional probe.
		$result = @set_time_limit( $target );

		if ( ! $result ) {
			return false;
		}

		$after = (int) \ini_get( 'max_execution_time' );

		// Restore original.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Restoring original limit after probe.
		@set_time_limit( $original );

		return $after === $target;
	}

	/**
	 * Get the list of disabled PHP functions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string> Disabled function names.
	 */
	private function get_disabled_functions(): array {
		$disabled_str = (string) \ini_get( 'disable_functions' );
		if ( '' === $disabled_str ) {
			return [];
		}
		return array_map( 'trim', explode( ',', $disabled_str ) );
	}

	/**
	 * Get relevant PHP extensions and their availability.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, bool> Extension name => loaded.
	 */
	private function get_relevant_extensions(): array {
		$extensions = [ 'zip', 'mysqli', 'curl', 'openssl', 'zlib', 'mbstring', 'json' ];
		$result     = [];
		foreach ( $extensions as $ext ) {
			$result[ $ext ] = \extension_loaded( $ext );
		}
		return $result;
	}

	/**
	 * Test loopback connectivity (whether self-calls to admin-ajax.php will work).
	 *
	 * @since 1.0.0
	 *
	 * @return string 'ok', 'reachable', 'error', or 'unknown'.
	 */
	private function test_loopback(): string {
		$rand_suffix   = \random_int( 1000, 9999 );
		$token         = \wp_generate_password( 24, false, false ) . '-' . $rand_suffix;
		$challenge_key = 'backupridge_loopback_challenge';
		$confirm_key   = 'backupridge_loopback_confirm_' . \md5( $token );
		\set_transient( $challenge_key, [ 'token' => $token ], 30 );

		$primary_ok = $this->test_loopback_non_blocking_roundtrip( $token, false );
		if ( $primary_ok ) {
			\delete_transient( $challenge_key );
			\delete_transient( $confirm_key );
			return 'ok';
		}

		$loopback_ok = $this->test_loopback_non_blocking_roundtrip( $token, true );
		if ( $loopback_ok ) {
			\delete_transient( $challenge_key );
			\delete_transient( $confirm_key );
			return 'ok';
		}

		$reachable = $this->test_loopback_blocking_reachability( false ) || $this->test_loopback_blocking_reachability( true );
		\delete_transient( $challenge_key );
		\delete_transient( $confirm_key );

		return $reachable ? 'reachable' : 'error';
	}

	/**
	 * Test non-blocking loopback POST and wait for confirmation transient.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Loopback challenge token.
	 * @param bool   $use_127 Whether to use 127.0.0.1 base URL.
	 * @return bool True when handler confirms receipt.
	 */
	private function test_loopback_non_blocking_roundtrip( string $token, bool $use_127 ): bool {
		$base_url = \BackupRidge\Utils\ResumptionManager::get_loopback_base_url( $use_127 );
		$url      = \add_query_arg( 'action', 'backupridge_loopback_test', $base_url );

		$response = \wp_remote_post(
			$url,
			[
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => \apply_filters( 'backupridge_sslverify', false ),
				'body'      => [
					'token' => $token,
				],
			]
		);
		if ( \is_wp_error( $response ) ) {
			return false;
		}

		$confirm_key = 'backupridge_loopback_confirm_' . \md5( $token );
		$attempts    = 6;
		for ( $i = 0; $i < $attempts; ++$i ) {
			$confirmed = \get_transient( $confirm_key );
			if ( ! empty( $confirmed ) ) {
				return true;
			}
			\usleep( 500000 );
		}

		return false;
	}

	/**
	 * Test only loopback reachability using a blocking GET request.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $use_127 Whether to use 127.0.0.1 base URL.
	 * @return bool True when endpoint is reachable.
	 */
	private function test_loopback_blocking_reachability( bool $use_127 ): bool {
		$base_url = \BackupRidge\Utils\ResumptionManager::get_loopback_base_url( $use_127 );
		$url      = \add_query_arg( 'action', 'backupridge_loopback_test', $base_url );

		$response = \wp_remote_get(
			$url,
			[
				'timeout'   => 10,
				'sslverify' => \apply_filters( 'backupridge_sslverify', false ),
			]
		);
		if ( \is_wp_error( $response ) ) {
			return false;
		}

		$code = \wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 500;
	}

	/**
	 * Get available disk space in the uploads directory.
	 *
	 * @since 1.0.0
	 *
	 */
	private function get_disk_free_space(): ?int {
		$disabled = $this->get_disabled_functions();
		if ( in_array( 'disk_free_space', $disabled, true ) ) {
			return null;
		}

		$upload_dir = \wp_upload_dir();
		$path       = $upload_dir['basedir'] ?? '';
		if ( '' === $path || ! \is_dir( $path ) ) {
			return null;
		}

		$free_bytes = @\disk_free_space( $path );
		return false !== $free_bytes ? (int) $free_bytes : null;
	}

	/**
	 * Sum the size of every file already stored in the local backups directory
	 * invisible capacity constraint into an obvious one in the host-capabilities
	 * table.
	 *
	 * @since 1.39.0
	 *
	 * @return int|null Total bytes, or null when the directory does not exist or cannot be scanned.
	 */
	private function get_backups_dir_bytes(): ?int {
		$dir = \function_exists( 'backupridge_get_backups_dir' ) ? \backupridge_get_backups_dir() : '';
		if ( '' === $dir || ! \is_dir( $dir ) ) {
			return null;
		}

		$total = 0;
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$total += $file->getSize();
				}
			}
		} catch ( \Throwable $e ) {
			// An unreadable subdirectory mid-walk would otherwise under-report a partial
			// total silently; null ("unknown") is more honest than a wrong small number.
			return null;
		}
		return $total;
	}

	/**
	 * Test whether mysqldump binary is available.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if mysqldump can be executed.
	 */
	private function test_mysqldump(): bool {
		$disabled = $this->get_disabled_functions();
		if ( in_array( 'exec', $disabled, true ) && in_array( 'proc_open', $disabled, true ) ) {
			return false;
		}

		if ( ! \function_exists( 'exec' ) ) {
			return false;
		}

		$output = [];
		$code   = 1;

		return 0 === $code && ! empty( $output );
	}

	/**
	 * Determine the host's IO tier, preferring measured throughput over the probe.
	 *
	 * Runs the bounded zip-close probe below and combines it with sustained archive
	 * throughput observed during real backups; the measurement wins whenever it
	 * exists (#610). Only ever runs on the manual "Auto-detect" AJAX action (or
	 * support bundle generation) -- never during a backup -- same pattern as the
	 * loopback/mysqldump probes above (#449/#588).
	 *
	 * The tier this call returns is resolved from whatever measured evidence already
	 * existed *before* this probe ran, so a probe result never immediately relabels
	 * itself "measured" within the very call that seeds it (#610's trust boundary:
	 * "measured" means real backup evidence, not a synthetic sample). The estimator
	 * seed below is a side effect for future calls, not this one's return value.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> disk_write_mbps, measured_io_mbps, probe_io_tier,
	 *                              io_tier, io_tier_source.
	 */
	private function test_disk_io(): array {
		$was_unmeasured = ! ArchiveOperationEstimator::has_measured_close_throughput();

		$probe                = $this->probe_zip_close_seconds_per_mb();
		$probe_seconds_per_mb = null;
		$probe_mbps           = null;
		if ( null !== $probe && $probe['seconds_per_mb'] > 0.0 ) {
			$probe_seconds_per_mb = $probe['seconds_per_mb'];
			$probe_mbps           = round( 1 / $probe_seconds_per_mb, 2 );
		}

		$result = self::resolve_io_tier( $probe_mbps ) + [ 'disk_write_mbps' => $probe_mbps ];

		if ( null !== $probe_seconds_per_mb && $was_unmeasured ) {
			// Seed the estimator so this host's very first job already benefits from a
			// realistic starting rate instead of the uncalibrated 2.0 s/MB default
			// (#664/#665's throughput objective is gated on a rate existing at all).
			// Never overwrites real evidence: gated on $was_unmeasured, captured before
			// this probe ran (#666). Recorded as a seed rather than a sample (#963) so
			// later reads can still tell this apart from real backup evidence -- the
			// $was_unmeasured capture only protects the label within *this* call.
			ArchiveOperationEstimator::seed_close_throughput_from_probe( 1024 * 1024, $probe_seconds_per_mb );
		}

		if ( null !== $probe_mbps || null !== $result['io_tier'] ) {
			\update_option(
				self::IO_PROBE_CACHE_OPTION_KEY,
				$result + [ 'measured_at' => \time() ],
				false
			);
		}

		return $result;
	}

	/**
	 * Resolve the effective IO tier from a burst probe figure plus whatever sustained
	 * archive throughput this host has actually demonstrated (#610).
	 *
	 * Mirrors how a measured kill window already beats the `set_time_limit()` probe in
	 * calculate_effective_window(): the probe writes a few MB in one request, which on
	 * a throttled host (e.g. a CloudLinux LVE account) completes inside the account's
	 * IO allowance and reports a rate multi-gigabyte backups never see. Archive part
	 * closes are timed on every close of every job, so they measure the same property
	 * under the workload that actually matters.
	 *
	 * @since 1.0.0
	 *
	 * @param float|null $probe_mbps Burst write probe result in MB/s, or null if unmeasured.
	 * @return array<string, mixed> measured_io_mbps, probe_io_tier, io_tier, io_tier_source.
	 */
	private static function resolve_io_tier( ?float $probe_mbps ): array {
		$measured_mbps = self::get_measured_io_mbps();
		$measured_tier = self::classify_io_tier( $measured_mbps );
		$probe_tier    = self::classify_io_tier( $probe_mbps );

		$tier = $measured_tier ?? $probe_tier;
		if ( null === $tier ) {
			$source = null;
		} elseif ( null !== $measured_tier ) {
			// A rate that only the Auto-detect probe seeded is still the best figure to
			// tune from, but it is not the "sustained throughput across real backups"
			// claim `measured` makes (#963).
			$source = ArchiveOperationEstimator::close_throughput_is_probe_seed_only()
				? self::IO_TIER_SOURCE_PROBE_SEEDED
				: self::IO_TIER_SOURCE_MEASURED;
		} else {
			$source = self::IO_TIER_SOURCE_PROBE;
		}

		return [
			'measured_io_mbps' => $measured_mbps,
			'probe_io_tier'    => $probe_tier,
			'io_tier'          => $tier,
			'io_tier_source'   => $source,
		];
	}

	/**
	 * Sustained IO throughput in MB/s as observed by real backups, or null when this
	 * host has never completed a timed archive-part close (#610).
	 *
	 * Derived from ArchiveOperationEstimator's learned close throughput -- bytes of
	 * archive written and flushed per second, sampled thousands of times per job --
	 * rather than from any synthetic probe. Returns null (rather than the estimator's
	 * conservative default) until a real sample exists, so callers can tell a
	 * measurement from a placeholder.
	 *
	 * @since 1.0.0
	 *
	 * @return float|null Sustained MB/s, or null if never measured.
	 */
	public static function get_measured_io_mbps(): ?float {
		if ( ! ArchiveOperationEstimator::has_measured_close_throughput() ) {
			return null;
		}

		$seconds_per_mb = ArchiveOperationEstimator::get_close_seconds_per_mb();
		if ( $seconds_per_mb <= 0.0 ) {
			return null;
		}

		return round( 1 / $seconds_per_mb, 2 );
	}

	/**
	 * Effective IO tier for callers that must not run a probe -- the backup manifest
	 * snapshot and any diagnostics taken mid-job (#610).
	 *
	 * Reads only options: the last cached probe result plus the live measured archive
	 * throughput, so the tier recorded in a manifest tracks what the host has been
	 * clicked Auto-detect.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> io_tier, io_tier_source, measured_io_mbps,
	 *                              disk_write_mbps, probe_io_tier, measured_at.
	 */
	public static function get_effective_io_tier(): array {
		$cached     = self::get_cached_io_probe();
		$probe_mbps = isset( $cached['disk_write_mbps'] ) && \is_numeric( $cached['disk_write_mbps'] )
			? (float) $cached['disk_write_mbps']
			: null;

		return self::resolve_io_tier( $probe_mbps ) + [
			'disk_write_mbps' => $probe_mbps,
			'measured_at'     => isset( $cached['measured_at'] ) ? (int) $cached['measured_at'] : null,
		];
	}

	/**
	 * Compare saved settings against the io_constrained baseline when measured archive
	 * throughput -- not the synthetic probe -- says this host is IO-constrained (#639).
	 *
	 * A site can sit indefinitely on a configuration its own backups contradict, with
	 * the mismatch visible only to someone who clicks "Auto-detect". This surfaces it
	 * without ever probing: get_effective_io_tier() reads cached options only, so this
	 * is safe to call from a job-completion hook.
	 *
	 * Deliberately narrower than suggest_settings(): it never widens a knob, and it
	 * only reports knobs where the io_constrained baseline is unambiguously the safer
	 * direction regardless of which preset produced the saved value -- almost the same
	 * knob set apply_io_constrained_floor() tightens, for the reasons documented there
	 * (resumption_slice_seconds, archive_max_size_mb, and compression_level have no
	 * evidence-only safe direction and are excluded here for the same reasons; since
	 * #962 db_insert_buffer_kb is excluded too, for a different reason given below).
	 *
	 * Note what these targets are and are not: they are the io_constrained preset's
	 * fixed constants, identical for every host at or below the 10 MB/s threshold
	 * whether it measured 0.5 MB/s or 9.9 MB/s. The measurement decides *whether* to
	 * suggest, never *what* to suggest. Only PerformanceSuggestions' separate
	 * archive_max_size_mb recommendation is derived from the measured figure itself,
	 * and the suggestion copy names that distinction rather than presenting all of
	 * these as measurement-derived (#962).
	 *
	 * Only fires when the tier came from sustained archive throughput observed across
	 * real backups (IO_TIER_SOURCE_MEASURED). A tier from the Auto-detect probe alone
	 * is exactly the unreliable signal #610 exists to not act on, and there is no
	 * evidence yet that would justify nagging the user to tighten anything. Since #963
	 * that correctly excludes a probe *seed* too (IO_TIER_SOURCE_PROBE_SEEDED), which
	 * previously satisfied this gate by writing the same option a real sample does.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $current_settings SettingsManager::get_all() shape.
	 * @return array<string, array{current: mixed, suggested: mixed}> Drifted knob name
	 *                                                                 => {current, suggested}; empty when nothing has drifted or the evidence isn't measured.
	 */
	public static function detect_io_constrained_drift( array $current_settings ): array {
		$io = self::get_effective_io_tier();
		if ( self::IO_TIER_SOURCE_MEASURED !== ( $io['io_tier_source'] ?? null ) || 'constrained' !== ( $io['io_tier'] ?? null ) ) {
			return [];
		}

		$baseline = self::preset_baselines()['io_constrained'];
		$drift    = [];

		// db_insert_buffer_kb is deliberately absent (#962). It is the flush threshold of
		// a *text buffer* PhpExportHandler fwrite()s to the dump file, so 50 KB vs 16 KB
		// writes land in the page cache either way -- if anything, smaller flushes mean
		// more write calls for the same bytes -- and there is no memory argument at this
		// magnitude either. Recommending it as an IO remedy costs the advisory more
		// credibility than the knob could ever return: a user who looks up what it does
		// concludes the recommendation engine does not understand its own settings. It
		// stays in the preset baselines, where it is harmless.
		foreach ( [ 'db_chunk_size', 'file_batch_size', 'upload_chunk_size_mb' ] as $key ) {
			$current = (int) ( $current_settings[ $key ] ?? 0 );
			$target  = (int) $baseline[ $key ];
			if ( $current > $target ) {
				$drift[ $key ] = [
					'current'   => $current,
					'suggested' => $target,
				];
			}
		}

		if ( 'unrestricted' === ( $current_settings['backup_intensity'] ?? null ) ) {
			$drift['backup_intensity'] = [
				'current'   => 'unrestricted',
				'suggested' => $baseline['backup_intensity'],
			];
		}

		return $drift;
	}

	/**
	 * Probe real ZipArchive close() cost at two sizes and fit a line through the
	 * results, in the uploads directory (#666).
	 *
	 * Replaces the old burst-write probe: a raw sequential write measures a
	 * completely different operation from what a backup actually spends its life
	 * doing. Archive close is a rewrite of the whole part plus deflate at the
	 * configured compression level -- on the #582 field host, measured close
	 * throughput was 0.49 s/MB against a burst-write probe reporting 217.9 MB/s, a
	 * 107x gap that is not noise (#610).
	 *
	 * Builds a real zip in the uploads dir, adding pseudo-random (incompressible)
	 * and repetitive (compressible) data in a fixed 50/50 ratio so the deflate cost
	 * resembles a real backup's content mix, and times close() at two cumulative
	 * sizes (~8 MB, then ~24 MB after reopening and adding more). Each close's basis
	 * is its own on-disk size at that point -- the same basis
	 * ArchiveOperationEstimator::record_close_duration() uses -- so the two points
	 * are directly comparable to real recorded samples. Fitting a line through them
	 * gives both terms that matter: the slope is seconds-per-MB (the k this
	 * estimator already consumes) and the intercept is the per-close fixed cost,
	 * which nothing currently measures.
	 *
	 * Costs roughly 4s + 12s on the #582 host -- too slow for a page load, entirely
	 * acceptable for the explicit, user-initiated "Auto-detect" action this only
	 * ever runs from.
	 *
	 * Skips cleanly (returns null) if ZipArchive is unavailable, the uploads dir
	 * isn't writable, or either close fails.
	 *
	 * @since 1.0.0
	 *
	 * @return array{seconds_per_mb: float, intercept_seconds: float}|null Fitted slope and
	 *                                                                     intercept, or null if unmeasurable.
	 */
	private function probe_zip_close_seconds_per_mb(): ?array {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return null;
		}

		$upload_dir = \wp_upload_dir();
		$basedir    = (string) ( $upload_dir['basedir'] ?? '' );
		if ( '' === $basedir ) {
			return null;
		}

		$probe_dir = rtrim( $basedir, '/' ) . '/backupridge';
		if ( ! is_dir( $probe_dir ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Directory may not be creatable on some hosts; probe skips cleanly on failure.
			if ( ! @wp_mkdir_p( $probe_dir ) ) {
				return null;
			}
		}
		if ( ! \wp_is_writable( $probe_dir ) ) {
			return null;
		}

		$probe_file       = $probe_dir . '/.io-probe-' . wp_generate_password( 12, false, false ) . '.zip';
		$checkpoint_bytes = [ 8 * 1024 * 1024, 24 * 1024 * 1024 ];
		$points           = [];

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $probe_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return null;
		}

		$written_so_far = 0;
		foreach ( $checkpoint_bytes as $index => $target_bytes ) {
			$to_add = $target_bytes - $written_so_far;
			if ( $to_add > 0 ) {
				$half = (int) ( $to_add / 2 );
				$zip->addFromString( 'probe-' . $index . '-compressible.dat', str_repeat( 'B', $half ) );
				$zip->setCompressionName( 'probe-' . $index . '-compressible.dat', \ZipArchive::CM_DEFLATE, 5 );
				$zip->addFromString( 'probe-' . $index . '-random.dat', random_bytes( $to_add - $half ) );
				$zip->setCompressionName( 'probe-' . $index . '-random.dat', \ZipArchive::CM_DEFLATE, 5 );
			}

			$started = microtime( true );
			if ( ! $zip->close() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Cleanup of our own temp probe file.
				@unlink( $probe_file );
				return null;
			}
			$points[]       = [ $target_bytes, microtime( true ) - $started ];
			$written_so_far = $target_bytes;

			$has_more_checkpoints = $index < count( $checkpoint_bytes ) - 1;
			if ( $has_more_checkpoints && true !== $zip->open( $probe_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Cleanup of our own temp probe file.
				@unlink( $probe_file );
				return null;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Cleanup of our own temp probe file.
		@unlink( $probe_file );

		if ( count( $points ) < 2 ) {
			return null;
		}

		[ $size1_bytes, $t1 ] = $points[0];
		[ $size2_bytes, $t2 ] = $points[1];
		$mb1                  = $size1_bytes / ( 1024 * 1024 );
		$mb2                  = $size2_bytes / ( 1024 * 1024 );
		if ( $mb2 <= $mb1 ) {
			return null;
		}

		$slope     = ( $t2 - $t1 ) / ( $mb2 - $mb1 );
		$intercept = $t1 - ( $slope * $mb1 );

		return [
			'seconds_per_mb'    => max( 0.0, $slope ),
			'intercept_seconds' => max( 0.0, $intercept ),
		];
	}

	/**
	 * Get the last cached disk I/O probe result (#449/#591), if one has ever been
	 * measured. Never triggers a fresh probe -- read-only access to the value
	 * `test_disk_io()` last persisted from a manual "Auto-detect" run.
	 *
	 * Callers that want the tier the engine is actually acting on should use
	 * `get_effective_io_tier()` instead -- it layers measured archive throughput over
	 * this cached probe (#610).
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>|null Cached probe result (disk_write_mbps, io_tier,
	 *                                    io_tier_source, measured_at), or null if never measured.
	 */
	public static function get_cached_io_probe(): ?array {
		$cached = \get_option( self::IO_PROBE_CACHE_OPTION_KEY, null );
		return \is_array( $cached ) ? $cached : null;
	}

	/**
	 * Classify a write throughput figure into a coarse, user-facing tier.
	 *
	 * Known caveat, documented rather than corrected (#962): the "measured IO" figure
	 * this classifies is archive-*close* throughput, which conflates deflate CPU with
	 * disk IO -- a close is a rewrite of the whole part plus compression. That makes
	 * the classification mildly self-referential, because applying the io_constrained
	 * preset lowers compression_level 3 -> 2, which reduces CPU per byte and so *raises*
	 * the measured MB/s. A host sitting just under the 10 MB/s threshold can therefore
	 * measure just over it after its own recommendation is applied, and stop being
	 * classified constrained.
	 *
	 * Not treated as a bug to fix here. The feedback is in the stabilising direction
	 * (the tier is only re-evaluated from later real backups, which run under the new
	 * setting, so the figure describes the configuration actually in force), and the
	 * knobs the tier drives are all safe-direction: nothing is loosened by drifting
	 * back across the boundary, the suggestion simply stops firing. Normalising the
	 * figure for compression level would mean measuring deflate cost separately from
	 * write cost, which no current instrumentation separates -- a larger change than
	 * the ambiguity justifies. Recorded so a future reader does not mistake the
	 * oscillation for a measurement bug.
	 *
	 * @since 1.0.0
	 *
	 * @param float|null $write_mbps Write throughput in MB/s, or null if unmeasured.
	 * @return string|null 'constrained', 'moderate', 'fast', or null if unmeasured.
	 */
	private static function classify_io_tier( ?float $write_mbps ): ?string {
		if ( null === $write_mbps ) {
			return null;
		}
		if ( $write_mbps <= self::IO_CONSTRAINED_MBPS_THRESHOLD ) {
			return 'constrained';
		}
		if ( $write_mbps <= self::IO_MODERATE_MBPS_THRESHOLD ) {
			return 'moderate';
		}
		return 'fast';
	}

	/**
	 * The IO throughput figure a recommendation should act on: sustained throughput
	 * observed during real backups when available, the burst probe otherwise (#610).
	 *
	 * Falls back to whatever the capabilities array carries so callers that build one
	 * by hand (or that predate the measured field) keep working.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $capabilities Detected capabilities from detect().
	 * @return float|null Throughput in MB/s, or null when the host has neither signal.
	 */
	private function effective_io_mbps( array $capabilities ): ?float {
		$measured = $capabilities['measured_io_mbps'] ?? self::get_measured_io_mbps();
		if ( null !== $measured ) {
			return (float) $measured;
		}

		$probe = $capabilities['disk_write_mbps'] ?? null;
		return null !== $probe ? (float) $probe : null;
	}

	/**
	 * Cap file batch size by PHP memory limit and optionally by system RAM.
	 *
	 * PHP memory_limit only limits the PHP process; mysqldump child, MySQL, and the
	 * web server use additional system RAM. On hosts with limited total RAM (e.g. 3 GB),
	 * we suggest smaller batches so Auto-detect yields safer defaults.
	 *
	 * @since 1.0.0
	 *
	 * @param int $suggested Window-based suggested file_batch_size.
	 * @param int $mem_bytes PHP memory_limit in bytes (0 = unlimited).
	 * @return int Capped file_batch_size.
	 */
	private function cap_file_batch_size_by_memory( int $suggested, int $mem_bytes ): int {
		$cap_by_php = $suggested;
		if ( $mem_bytes > 0 ) {
			if ( $mem_bytes <= 256 * 1024 * 1024 ) {
				$cap_by_php = min( $suggested, 75 );
			} elseif ( $mem_bytes <= 512 * 1024 * 1024 ) {
				$cap_by_php = min( $suggested, 150 );
			} elseif ( $mem_bytes <= 768 * 1024 * 1024 ) {
				$cap_by_php = min( $suggested, 200 );
			}
		}

		// On Linux, if total system RAM is low (e.g. 2–4 GB), cap further to reduce
		// risk of system OOM (PHP + mysqldump + MySQL + web server).
		$system_total_bytes = $this->get_system_ram_bytes();
		if ( $system_total_bytes > 0 && $system_total_bytes <= 4 * 1024 * 1024 * 1024 ) {
			$cap_by_php = min( $cap_by_php, 100 );
		} elseif ( 0 === $system_total_bytes && $mem_bytes > 0 && $mem_bytes <= 768 * 1024 * 1024 ) {
			// System RAM unknown (e.g. /proc/meminfo not readable on LiteSpeed/shared).
			// Be conservative: cap at 150 so we don't suggest 200 on low-RAM hosts.
			$cap_by_php = min( $cap_by_php, 150 );
		}

		return $cap_by_php;
	}

	/**
	 * Get total system RAM in bytes when readable (e.g. /proc/meminfo on Linux).
	 *
	 * @since 1.0.0
	 *
	 * @return int Total RAM in bytes, or 0 if unavailable.
	 */
	private function get_system_ram_bytes(): int {
		if ( ! is_readable( '/proc/meminfo' ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- /proc/meminfo on Linux; may be unreadable.
		$content = @file_get_contents( '/proc/meminfo' );
		if ( false === $content ) {
			return 0;
		}
		if ( preg_match( '/^MemTotal:\s+(\d+)\s+kB/m', $content, $m ) ) {
			return (int) $m[1] * 1024;
		}
		return 0;
	}

	/**
	 * Parse a PHP ini shorthand byte value (e.g. '128M') to bytes.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value PHP ini value string.
	 * @return int Bytes.
	 */
	private function parse_bytes( string $value ): int {
		$value = \trim( $value );
		if ( '' === $value || '-1' === $value ) {
			return 0;
		}

		$last = \strtolower( \substr( $value, -1 ) );
		$num  = (int) $value;

		switch ( $last ) {
			case 'g':
				$num *= 1024 * 1024 * 1024;
				break;
			case 'm':
				$num *= 1024 * 1024;
				break;
			case 'k':
				$num *= 1024;
				break;
		}

		return $num;
	}
}
