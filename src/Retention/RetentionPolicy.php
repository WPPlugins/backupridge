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
	 * Tier definitions in the order they are evaluated (finest to coarsest).
	 * Each entry names the spec key, the label used in the "keep" reason,
	 * and the PHP date() bucket format (applied in the configured timezone).
	 *
	 * @var array<int, array{spec_key:string,label:string,format:string}>
	 */
	private const TIERS = [
		[
			'spec_key' => 'daily',
			'label'    => 'daily',
			'format'   => 'Y-m-d',
		],
		[
			'spec_key' => 'weekly',
			'label'    => 'weekly',
			'format'   => 'o-\WW',
		],
		[
			'spec_key' => 'monthly',
			'label'    => 'monthly',
			'format'   => 'Y-m',
		],
		[
			'spec_key' => 'yearly',
			'label'    => 'yearly',
			'format'   => 'Y',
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
	 * Decide which runs to keep and which are deletion candidates.
	 *
	 * @param array<int, array{key: string, ts: int}> $runs Backup runs (any order).
	 * @return array{keep: array<string, string>, delete: array<int, string>}
	 */
	public function evaluate( array $runs ): array {
		if ( [] === $runs ) {
			return [
				'keep'   => [],
				'delete' => [],
			];
		}

		$sorted = $runs;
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

		// Walk each tier newest -> oldest, keeping the first run seen in
		// every not-yet-filled bucket, until the tier's bucket count is used.
		foreach ( self::TIERS as $tier ) {
			$count = $this->spec[ $tier['spec_key'] ];
			if ( 0 >= $count ) {
				continue;
			}

			$seen_buckets = [];
			foreach ( $sorted as $run ) {
				if ( count( $seen_buckets ) >= $count ) {
					break;
				}

				$bucket = $this->bucket_key( $run['ts'], $tier['format'] );
				if ( isset( $seen_buckets[ $bucket ] ) ) {
					continue;
				}
				$seen_buckets[ $bucket ] = true;

				if ( ! isset( $keep[ $run['key'] ] ) ) {
					$keep[ $run['key'] ] = $tier['label'] . ' ' . $bucket;
				}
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
