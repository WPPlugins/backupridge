<?php
/**
 * Builds the user-facing text for "expired backup's remote copies could not be deleted".
 *
 * @package BackupRidge
 * @since 1.49.0
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Plain-text messages for the retention-cleanup failure raised from
 * {@see \BackupRidge\Core\Scheduler} (#1422, #1525), shared by the job log and the dashboard
 * notice.
 *
 * Each message is a few complete sentences joined by a space, never one sentence wrapped in
 * another, so each translates on its own and the admin notice can print it as-is. Every
 * string goes through __() / _n().
 *
 * @since 1.49.0
 */
class RetentionDeleteFailureMessage {

	/**
	 * Context `kind` for "will retry on the next pass".
	 *
	 * @since 1.49.0
	 */
	public const KIND_DEFERRED = 'remote_delete_deferred';

	/**
	 * Context `kind` for "gave up after the grace window, copies orphaned".
	 *
	 * @since 1.49.0
	 */
	public const KIND_GAVE_UP = 'remote_delete_gave_up';

	/**
	 * Longest provider error shown to the user, in characters.
	 *
	 * @since 1.49.0
	 */
	public const MAX_REASON_LENGTH = 200;

	/**
	 * Message for backups whose remote copies could not be deleted and will be retried.
	 *
	 * @since 1.49.0
	 *
	 * @param string             $destination Destination display name (never the provider ID).
	 * @param array<int, string> $backups     Labels of the affected backups; one is named, several are counted.
	 * @param string             $reason      Provider error; sanitised here. Empty when unknown.
	 * @param int                $give_up_at  Unix time BackupRidge stops retrying (earliest first failure + 30 days).
	 * @return string
	 */
	public static function deferred( string $destination, array $backups, string $reason, int $give_up_at ): string {
		$count = \count( $backups );
		$parts = [];

		if ( 1 === $count ) {
			$parts[] = \sprintf(
				/* translators: 1: backup name, 2: storage destination name. */
				\__( 'BackupRidge couldn\'t delete the expired backup "%1$s" from %2$s.', 'backupridge' ),
				\reset( $backups ),
				$destination
			);
		} else {
			$parts[] = \sprintf(
				/* translators: 1: number of backups, 2: storage destination name. */
				\_n( 'BackupRidge couldn\'t delete %1$d expired backup from %2$s.', 'BackupRidge couldn\'t delete %1$d expired backups from %2$s.', $count, 'backupridge' ),
				$count,
				$destination
			);
		}

		$parts[] = self::error_sentence( $destination, $reason );

		$parts[] = \_n(
			'It is kept in the backup list so its remote copies aren\'t lost track of, and BackupRidge will retry at the next backup.',
			'They are kept in the backup list so their remote copies aren\'t lost track of, and BackupRidge will retry at the next backup.',
			$count,
			'backupridge'
		);

		$parts[] = \sprintf(
			/* translators: 1: date, 2: storage destination name. */
			\_n(
				'If it still fails on %1$s, BackupRidge will stop trying and you\'ll need to delete those files in %2$s yourself.',
				'If they still fail on %1$s, BackupRidge will stop trying and you\'ll need to delete those files in %2$s yourself.',
				$count,
				'backupridge'
			),
			\wp_date( (string) \get_option( 'date_format', 'F j, Y' ), $give_up_at ),
			$destination
		);

		return self::join( $parts );
	}

	/**
	 * Message for backups BackupRidge stopped trying to delete remotely; their records are removed
	 * and the remote copies are orphaned.
	 *
	 * @since 1.49.0
	 *
	 * @param string             $destination Destination display name (never the provider ID).
	 * @param array<int, string> $backups     Labels of the affected backups; one is named, several are counted.
	 * @param string             $reason      Provider error; sanitised here. Empty when unknown.
	 * @param int                $days        Days since the first failure.
	 * @return string
	 */
	public static function gave_up( string $destination, array $backups, string $reason, int $days ): string {
		$count = \count( $backups );
		$parts = [];

		if ( 1 === $count ) {
			$parts[] = \sprintf(
				/* translators: 1: backup name, 2: storage destination name. */
				\__( 'BackupRidge gave up deleting the expired backup "%1$s" from %2$s.', 'backupridge' ),
				\reset( $backups ),
				$destination
			);
		} else {
			$parts[] = \sprintf(
				/* translators: 1: number of backups, 2: storage destination name. */
				\_n( 'BackupRidge gave up deleting %1$d expired backup from %2$s.', 'BackupRidge gave up deleting %1$d expired backups from %2$s.', $count, 'backupridge' ),
				$count,
				$destination
			);
		}

		// Its own sentence, so the backup count and the day count each pick their own plural form.
		$parts[] = \sprintf(
			/* translators: %d: number of days. */
			\_n( 'Deletion kept failing for %d day.', 'Deletion kept failing for %d days.', $days, 'backupridge' ),
			$days
		);

		$parts[] = self::error_sentence( $destination, $reason );

		$parts[] = \sprintf(
			/* translators: %s: storage destination name. */
			\_n(
				'The backup record has been removed, so its remote copy is now orphaned. Delete that file in %s yourself.',
				'The backup records have been removed, so their remote copies are now orphaned. Delete those files in %s yourself.',
				$count,
				'backupridge'
			),
			$destination
		);

		return self::join( $parts );
	}

	/**
	 * One-line next step shown under the failure text.
	 *
	 * @since 1.49.0
	 *
	 * @return string
	 */
	public static function next_step(): string {
		return \__( 'Check this destination under Remote Storage: use Test connection, and reconnect it if its access has expired.', 'backupridge' );
	}

	/**
	 * Troubleshooting page section for this notice.
	 *
	 * @since 1.49.0
	 *
	 * @return string
	 */
	public static function learn_more_url(): string {
		return \rtrim( \backupridge_get_docs_url(), '/' ) . '/troubleshooting#retention-cleanup-failed';
	}

	/**
	 * Make a provider exception message safe and short enough to show.
	 *
	 * Drops markup, query strings on URLs, bearer tokens, `token=`/`secret=`-style pairs and any
	 * long opaque string (JWTs, keys), collapses whitespace, truncates to
	 * {@see MAX_REASON_LENGTH} and removes trailing punctuation so the template owns it.
	 *
	 * @since 1.49.0
	 *
	 * @param string $reason Raw provider error.
	 * @return string
	 */
	public static function sanitize_reason( string $reason ): string {
		$reason = \wp_strip_all_tags( $reason );
		// Query strings on URLs commonly carry signatures and tokens.
		$reason = (string) \preg_replace( '#(https?://[^\s?]+)\?\S*#i', '$1', $reason );
		$reason = (string) \preg_replace( '/\b(Bearer|Basic)\s+\S+/i', '$1 [redacted]', $reason );
		$reason = (string) \preg_replace( '/\bAuthorization\s*:\s*\S+(\s+\[redacted\])?/i', 'Authorization: [redacted]', $reason );
		$reason = (string) \preg_replace(
			'/\b([\w-]*(?:token|secret|password|passwd|key|signature|credential|auth|sig)[\w-]*)=\S+/i',
			'$1=[redacted]',
			$reason
		);
		// JWTs (dot-separated base64url), then other long opaque strings. Hostnames, paths and
		// backup file names are what the user needs to see, so a long run is only redacted when it
		// looks random: pure hex, or mixed upper case, lower case and digits (#1525).
		$reason = (string) \preg_replace( '/\beyJ[\w-]{4,}\.[\w-]{4,}(?:\.[\w-]*)?/', '[redacted]', $reason );
		// Pass 1 lets '/' belong to the run (base64 keys contain it) but leaves absolute paths alone.
		$reason = (string) \preg_replace_callback(
			'#[A-Za-z0-9_+=/-]{32,}#',
			static fn( array $m ): string => '/' !== $m[0][0] && self::looks_opaque( $m[0] ) ? '[redacted]' : $m[0],
			$reason
		);
		// Pass 2 checks each path segment or host label run on its own.
		$reason = (string) \preg_replace_callback(
			'#[A-Za-z0-9_+=-]{32,}#',
			static fn( array $m ): string => self::looks_opaque( $m[0] ) ? '[redacted]' : $m[0],
			$reason
		);
		$reason = \trim( (string) \preg_replace( '/\s+/', ' ', $reason ) );

		if ( \mb_strlen( $reason ) > self::MAX_REASON_LENGTH ) {
			$reason = \rtrim( \mb_substr( $reason, 0, self::MAX_REASON_LENGTH ) ) . '…';
		}

		return \rtrim( $reason, " \t.,;:!?" );
	}

	/**
	 * Whether a long run of characters looks like a secret rather than a word, host or file name.
	 *
	 * @param string $run Run of at least 32 token characters.
	 * @return bool
	 */
	private static function looks_opaque( string $run ): bool {
		if ( 1 === \preg_match( '/^[0-9a-fA-F]+$/', $run ) ) {
			return true;
		}
		return 1 === \preg_match( '/[A-Z]/', $run ) && 1 === \preg_match( '/[a-z]/', $run ) && 1 === \preg_match( '/\d/', $run );
	}

	/**
	 * The "Error from <destination>: <reason>." sentence, or '' when there is no reason.
	 *
	 * @param string $destination Destination display name.
	 * @param string $reason      Raw provider error.
	 * @return string
	 */
	private static function error_sentence( string $destination, string $reason ): string {
		$reason = self::sanitize_reason( $reason );
		if ( '' === $reason ) {
			return '';
		}

		return \sprintf(
			/* translators: 1: storage destination name, 2: the error message it returned. */
			\__( 'Error from %1$s: %2$s.', 'backupridge' ),
			$destination,
			$reason
		);
	}

	/**
	 * Join sentences with one space, skipping empty ones.
	 *
	 * @param array<int, string> $parts Sentences.
	 * @return string
	 */
	private static function join( array $parts ): string {
		return \implode( ' ', \array_filter( $parts, static fn( string $p ): bool => '' !== $p ) );
	}
}
