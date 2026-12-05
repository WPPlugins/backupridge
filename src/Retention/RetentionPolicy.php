<?php
/**
 * Pure GFS (Grandfather-Father-Son) retention policy evaluator.
 *
 * Decides which backup runs to keep given a last/daily/weekly/monthly/yearly
 * spec. Contains no calls to WordPress functions, get_option(), or time() --
 * the timezone and run timestamps are injected -- so both retention call
 * sites (local cleanup and remote-storage cleanup) can share one evaluator
 * and never disagree.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Retention;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates a GFS retention spec against a set of backup runs.
 */
final class RetentionPolicy {

	/**
	 * Reason label used for runs kept by the "last N" tier, and for the
	 * fail-closed safety net that always protects the newest run.
	 */
	private const REASON_KEEP_LAST = 'keep-last';

	/**
	 * Reason label used for every run when the spec is all-zero or
	 * malformed and the evaluator falls back to keeping everything.
	 */
	private const REASON_NO_POLICY = 'no-retention-policy';

	/**
	 * Anchor strategy: the bucket's slot is always the newest run in it, regardless of
	 * whether that run is a full backup or a differential. Used by `daily`/`weekly` -- they
	 * exist for granularity, and the resulting restore chain is short and local (#416).
	 */
	private const ANCHOR_NEWEST_RUN = 'newest';

	/**
	 * Anchor strategy: the bucket's slot is the newest *full* backup in it, when at least one
	 * exists; only a bucket containing exclusively differentials falls back to the newest run.
	 * Used by `monthly`/`yearly` -- a long-term archive should be a self-contained
	 * single-archive restore, not a multi-archive chain (#416).
	 */
	private const ANCHOR_PREFER_FULL = 'prefer_full';

	/**
	 * Tier definitions in the order they are evaluated (finest to coarsest).
	 * Each entry names the spec key, the label used in the "keep" reason, the PHP date()
	 * bucket format (applied in the configured timezone), and the anchor strategy used to pick
	 * which run in a selected bucket receives that tier's "keep" reason (#416).
	 *
	 * @var array<int, array{spec_key:string,label:string,format:string,anchor:string}>
	 */
	private const TIERS = [
		[
			'spec_key' => 'daily',
			'label'    => 'daily',
			'format'   => 'Y-m-d',
			'anchor'   => self::ANCHOR_NEWEST_RUN,
		],
		[
			'spec_key' => 'weekly',
			'label'    => 'weekly',
			'format'   => 'o-\WW',
			'anchor'   => self::ANCHOR_NEWEST_RUN,
		],
		[
			'spec_key' => 'monthly',
			'label'    => 'monthly',
			'format'   => 'Y-m',
			'anchor'   => self::ANCHOR_PREFER_FULL,
		],
		[
			'spec_key' => 'yearly',
			'label'    => 'yearly',
			'format'   => 'Y',
			'anchor'   => self::ANCHOR_PREFER_FULL,
		],
	];

	/**
	 * Sanitized retention spec (non-negative integers, missing/invalid
	 * fields coerced to zero).
	 *
	 * @var array{last:int,daily:int,weekly:int,monthly:int,yearly:int}
	 */
	private array $spec;

	/**
	 * Timezone used to compute bucket keys.
	 *
	 * @var \DateTimeZone
	 */
	private \DateTimeZone $tz;

	/**
	 * Construct a policy for a given retention spec and timezone.
	 *
	 * @param array{last:int,daily:int,weekly:int,monthly:int,yearly:int} $spec Retention counts per tier.
	 * @param \DateTimeZone                                               $tz   Timezone used for all bucket-key math.
	 */
	public function __construct( array $spec, \DateTimeZone $tz ) {
		$this->spec = $this->sanitize_spec( $spec );
		$this->tz   = $tz;
	}

	/**
	 * Component aliases some job records use, mapped to the names the rest use.
	 *
	 * @var array<string, string>
	 */
	private const COMPONENT_ALIASES = [
		'other' => 'wp_content_other',
		'core'  => 'wp_core',
	];

	/**
	 * Normalize a job's `backup_components` map into the component list a run carries.
	 *
	 * Keeps the names whose value is truthy, maps the `other`/`core` aliases to
	 * `wp_content_other`/`wp_core`, and sorts the result, so two jobs that hold the same parts
	 * of the site always compare equal.
	 *
	 * @since 1.50.1
	 *
	 * @param mixed $components A job's `backup_components` (name => bool), or anything else.
	 * @return array<int, string> Sorted, unique component names; empty when unknown.
	 */
	public static function component_set( $components ): array {
		if ( ! is_array( $components ) ) {
			return [];
		}
		$set = [];
		foreach ( $components as $name => $included ) {
			if ( ! is_string( $name ) || '' === $name || ! $included ) {
				continue;
			}
			$set[ self::COMPONENT_ALIASES[ $name ] ?? $name ] = true;
		}
		$names = array_keys( $set );
		sort( $names );
		return $names;
	}

	/**
	 * Decide which runs to keep and which are deletion candidates.
	 *
	 * The daily/weekly/monthly/yearly tiers never let a backup give up its slot to one that
	 * holds less (#1567). The tiers run over the whole pool first, exactly as before. Then,
	 * for each distinct component set S among the runs, they run again over the runs that
	 * hold at least everything in S, and those anchors are kept too. So a nightly full-site
	 * backup keeps its daily slot when a database-only backup runs later the same day, and the
	 * database-only backup keeps the slot it already had. The pass only ever adds kept runs:
	 * a run without `components` (or with an empty list) takes part in the whole-pool pass
	 * only, which is the old behavior. `last` counts the whole pool only.
	 *
	 * @since 1.50.1 Runs may carry `components`.
	 *
	 * @param array<int, array{key: string, ts: int, is_full?: bool, components?: array<int, string>}> $runs Backup
	 *        runs (any order). `is_full` is optional and defaults to true (a caller that has not
	 *        been updated to pass it reproduces pre-#416 newest-run-anchors-bucket behavior for
	 *        every tier). `components` is optional, from {@see component_set()}.
	 * @return array{keep: array<string, string>, delete: array<int, string>}
	 */
	public function evaluate( array $runs ): array {
		if ( [] === $runs ) {
			return [
				'keep'   => [],
				'delete' => [],
			];
		}

		$sorted = array_map(
			static function ( array $run ): array {
				$run['is_full']    = ! array_key_exists( 'is_full', $run ) || (bool) $run['is_full'];
				$run['components'] = is_array( $run['components'] ?? null )
					? array_values( array_filter( $run['components'], 'is_string' ) )
					: [];
				return $run;
			},
			$runs
		);
		usort( $sorted, [ $this, 'compare_runs' ] );

		$total = $this->spec['last'] + $this->spec['daily'] + $this->spec['weekly'] + $this->spec['monthly'] + $this->spec['yearly'];

		// Fail-closed: an all-zero (or fully malformed, which sanitizes to
		// all-zero) spec must never be interpreted as "delete everything".
		if ( 0 === $total ) {
			$keep = [];
			foreach ( $sorted as $index => $run ) {
				$keep[ $run['key'] ] = ( 0 === $index ) ? self::REASON_KEEP_LAST : self::REASON_NO_POLICY;
			}
			return [
				'keep'   => $keep,
				'delete' => [],
			];
		}

		$keep = [];

		// The newest $last runs are always kept, regardless of buckets.
		$run_count = count( $sorted );
		for ( $i = 0; $i < $this->spec['last'] && $i < $run_count; $i++ ) {
			$keep[ $sorted[ $i ]['key'] ] = self::REASON_KEEP_LAST;
		}

		$this->keep_tier_anchors( $sorted, $keep );

		// Again over the runs that hold at least each component set, so a backup never gives
		// up its slot to one that holds less (#1567). A subset as large as the whole pool is
		// the whole pool again and is skipped.
		foreach ( $this->distinct_component_sets( $sorted ) as $set ) {
			$holders = array_values(
				array_filter(
					$sorted,
					static fn( array $run ): bool => [] === array_diff( $set, $run['components'] )
				)
			);
			if ( count( $holders ) < $run_count ) {
				$this->keep_tier_anchors( $holders, $keep );
			}
		}

		// Defensive safety net: the newest run is never a deletion candidate,
		// even if every tier count is somehow exhausted before reaching it.
		$newest_key = $sorted[0]['key'];
		if ( ! isset( $keep[ $newest_key ] ) ) {
			$keep[ $newest_key ] = self::REASON_KEEP_LAST;
		}

		$delete = [];
		foreach ( $sorted as $run ) {
			if ( ! isset( $keep[ $run['key'] ] ) ) {
				$delete[] = $run['key'];
			}
		}

		return [
			'keep'   => $keep,
			'delete' => $delete,
		];
	}

	/**
	 * Keep each bucket tier's anchors over one newest -> oldest run list.
	 *
	 * Walks each tier newest -> oldest, taking the first N distinct buckets. Which run within a
	 * taken bucket receives the tier's "keep" reason depends on the tier's anchor strategy
	 * (#416): `daily`/`weekly` always anchor the newest run in the bucket; `monthly`/`yearly`
	 * anchor the newest *full* backup in the bucket when one exists, falling back to the newest
	 * run only when the bucket is all differentials. A run already kept keeps its first reason.
	 *
	 * @param array<int, array{key: string, ts: int, is_full: bool, components: array<int, string>}> $sorted Runs, newest -> oldest.
	 * @param array<string, string>                                                                  $keep   Key => reason, added to.
	 * @return void
	 */
	private function keep_tier_anchors( array $sorted, array &$keep ): void {
		foreach ( self::TIERS as $tier ) {
			$count = $this->spec[ $tier['spec_key'] ];
			if ( 0 >= $count ) {
				continue;
			}

			$used = 0;
			foreach ( $this->group_into_buckets( $sorted, $tier['format'] ) as $bucket ) {
				if ( $used >= $count ) {
					break;
				}
				++$used;

				$anchor = $this->select_bucket_anchor( $bucket['runs'], $tier['anchor'] );
				if ( ! isset( $keep[ $anchor['key'] ] ) ) {
					$keep[ $anchor['key'] ] = $tier['label'] . ' ' . $bucket['bucket'];
				}
			}
		}
	}

	/**
	 * The distinct non-empty component sets among the runs, in newest-first order of first use.
	 *
	 * @param array<int, array{key: string, ts: int, is_full: bool, components: array<int, string>}> $sorted Runs, newest -> oldest.
	 * @return array<int, array<int, string>>
	 */
	private function distinct_component_sets( array $sorted ): array {
		$sets = [];
		foreach ( $sorted as $run ) {
			if ( [] === $run['components'] ) {
				continue;
			}
			$names = array_unique( $run['components'] );
			sort( $names );
			$sets[ implode( ',', $names ) ] = $names;
		}
		return array_values( $sets );
	}

	/**
	 * Comparator for a newest -> oldest sort with a deterministic tie-break:
	 * when two runs share a timestamp, the one with the lexicographically
	 * greater key sorts first, so results are stable across PHP versions.
	 *
	 * @param array{key: string, ts: int} $a First run.
	 * @param array{key: string, ts: int} $b Second run.
	 * @return int
	 */
	private function compare_runs( array $a, array $b ): int {
		if ( $a['ts'] !== $b['ts'] ) {
			return $b['ts'] <=> $a['ts'];
		}
		return strcmp( $b['key'], $a['key'] );
	}

	/**
	 * Format a Unix timestamp into a bucket key in the configured timezone.
	 *
	 * @param int    $ts     Unix timestamp.
	 * @param string $format PHP date() format string.
	 * @return string
	 */
	private function bucket_key( int $ts, string $format ): string {
		$date = new \DateTimeImmutable( '@' . $ts );
		$date = $date->setTimezone( $this->tz );
		return $date->format( $format );
	}

	/**
	 * Group a newest -> oldest sorted run list into contiguous buckets for a tier's date
	 * format, preserving newest -> oldest order both across buckets and within each bucket.
	 *
	 * Contiguity holds because bucket key is a monotonic function of ts and $runs is already
	 * ts-sorted: every run belonging to a given calendar bucket (day/week/month/year) sits
	 * together in the sorted list, with no other bucket's run interleaved.
	 *
	 * @param array<int, array{key: string, ts: int, is_full: bool}> $sorted_runs Runs, newest -> oldest.
	 * @param string                                                 $format      PHP date() bucket format.
	 * @return array<int, array{bucket: string, runs: array<int, array{key: string, ts: int, is_full: bool}>}>
	 */
	private function group_into_buckets( array $sorted_runs, string $format ): array {
		$buckets       = [];
		$current_key   = null;
		$current_index = -1;

		foreach ( $sorted_runs as $run ) {
			$bucket = $this->bucket_key( $run['ts'], $format );
			if ( $bucket !== $current_key ) {
				$current_key = $bucket;
				++$current_index;
				$buckets[ $current_index ] = [
					'bucket' => $bucket,
					'runs'   => [],
				];
			}
			$buckets[ $current_index ]['runs'][] = $run;
		}

		return $buckets;
	}

	/**
	 * Select which run within a chosen bucket anchors it -- i.e. receives the tier's "keep"
	 * reason and is the run whose selection "uses up" that bucket slot (#416).
	 *
	 * @param array<int, array{key: string, ts: int, is_full: bool}> $bucket_runs Runs in the
	 *                                                                bucket, newest -> oldest.
	 * @param string                                                 $strategy    One of the
	 *                                                                self::ANCHOR_* constants.
	 * @return array{key: string, ts: int, is_full: bool}
	 */
	private function select_bucket_anchor( array $bucket_runs, string $strategy ): array {
		if ( self::ANCHOR_PREFER_FULL === $strategy ) {
			foreach ( $bucket_runs as $run ) {
				if ( $run['is_full'] ) {
					return $run;
				}
			}
		}
		return $bucket_runs[0];
	}

	/**
	 * Coerce a potentially malformed spec into safe non-negative integers.
	 * Missing keys, non-integer values, and negative values all sanitize to
	 * zero rather than triggering a fatal error or an aggressive deletion.
	 *
	 * @param array<string, mixed> $spec Raw spec.
	 * @return array{last:int,daily:int,weekly:int,monthly:int,yearly:int}
	 */
	private function sanitize_spec( array $spec ): array {
		return [
			'last'    => $this->sanitize_count( $spec['last'] ?? null ),
			'daily'   => $this->sanitize_count( $spec['daily'] ?? null ),
			'weekly'  => $this->sanitize_count( $spec['weekly'] ?? null ),
			'monthly' => $this->sanitize_count( $spec['monthly'] ?? null ),
			'yearly'  => $this->sanitize_count( $spec['yearly'] ?? null ),
		];
	}

	/**
	 * Coerce a single spec value into a safe non-negative integer.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	private function sanitize_count( $value ): int {
		return ( is_int( $value ) && 0 <= $value ) ? $value : 0;
	}
}
