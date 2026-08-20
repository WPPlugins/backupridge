<?php
/**
 * Chunked Upload Completion Deferred Exception
 *
 * @package BackupRidge
 * @since   1.40.0
 */

namespace BackupRidge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by {@see ChunkedUploader::upload()} when a multipart completion call has failed at
 * least once but has not yet exhausted its retry budget (#1041).
 *
 * Every part upload happened; only the provider's completion/commit call is failing. The
 * checkpoint (upload_id, parts, offset) is deliberately left in place so the next resumption
 * slice resumes at the completion step instead of re-uploading every chunk. Callers should
 * treat this the same as "not yet done" -- not a hard failure -- and must not log it as a
 * fresh warning on every occurrence, since the whole point is to stop that per-cycle spam.
 *
 * @since 1.40.0
 */
class ChunkedUploadCompletionDeferredException extends \RuntimeException {

}
