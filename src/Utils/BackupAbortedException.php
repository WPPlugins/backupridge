<?php
/**
 * Exception thrown when a backup is aborted by user request (stop button).
 *
 * @package BackupRidge
 */

namespace BackupRidge\Utils;

use RuntimeException;

/**
 * Thrown when abort flag is set and phase handler stops mid-phase.
 *
 * @since 1.0.0
 */
class BackupAbortedException extends RuntimeException {
}
