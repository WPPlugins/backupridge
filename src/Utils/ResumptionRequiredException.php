<?php
/**
 * Resumption required exception
 *
 * Thrown when a resumption has been scheduled and the process must exit.
 *
 * @package BackupRidge
 * @since 1.0.0
 */

namespace BackupRidge\Utils;

/**
 * Resumption required exception
 *
 * Thrown when a resumption has been scheduled and the process must exit.
 * This exception is used to cleanly unwind the call stack when a backup
 * needs to be resumed after a timeout.
 *
 * @package BackupRidge
 * @since 1.0.0
 */
class ResumptionRequiredException extends \RuntimeException {}
