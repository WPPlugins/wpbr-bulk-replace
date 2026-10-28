<?php
/**
 * What happens after a write that may have damaged the live file (SAF-5).
 *
 * wpbr_safe_overwrite() reports `unverified` when the new bytes were renamed into place and the
 * read-back did not match: the live file may now be half a file. Two things follow, in this order.
 *
 *   1. RESTORE. The backup is checked against the hash of the original recorded when it was taken
 *      (SAF-4), put back by the same temp-then-rename method, and the live file is hashed again.
 *      Only a live file that hashes to the original counts. The row stays `matched`, the outcome is
 *      `failed_restored`, and the chunk stops.
 *   2. PROTECT. If the restore did not succeed, or the backup could not be shown to be the original,
 *      the backup is marked protected FIRST (backup-protection.php), then the row is moved to
 *      `needs_attention`. That status is not eligible for any chunk, so the browser's retry loop
 *      cannot make things worse, and the message names the one place the good copy is.
 *
 * Nothing here deletes, moves or rewrites the backup.
 */

if (!defined('ABSPATH')) exit;

/** Outcomes after which no further row may start in the same request. */
function wpbr_halting_outcomes() {
    return array('failed_restored', 'needs_attention_restore_failed', 'needs_attention_backup_unverified', 'blocked_exposed', 'blocked_unmeasured', 'blocked_unproven', 'blocked_unsupported_storage');
}

/**
 * Put the original back over a live file that may be damaged, and prove it.
 *
 * @param object $item        The batch item (original_sha256 may be empty on a row from before SAF-4).
 * @param string $live_path
 * @param string $backup_path
 * @param string $expected_live_sha If given, the original is put back only over a live file that still hashes to this; anything else is someone else's change and is not written over.
 * @return array{state:string,backup_sha256:string} state: restored | backup_unverified | restore_failed
 */
function wpbr_restore_original($item, $live_path, $backup_path, $expected_live_sha = '') {
    $backup_hash = wpbr_file_sha256($backup_path);
    $expected    = !empty($item->original_sha256) ? (string) $item->original_sha256 : '';

    // A backup that cannot be shown to be the original is not put back: it could replace a damaged
    // file with a different damaged file and call that recovery.
    if ($backup_hash === '' || ($expected !== '' && $backup_hash !== $expected)) {
        return array('state' => 'backup_unverified', 'backup_sha256' => $backup_hash);
    }

    $written = wpbr_local_adapter_write($backup_path, $live_path, $expected_live_sha);
    if ($written['stage'] === 'written' && wpbr_file_sha256($live_path) === $backup_hash) {
        return array('state' => 'restored', 'backup_sha256' => $backup_hash);
    }
    return array('state' => 'restore_failed', 'backup_sha256' => $backup_hash);
}

/**
 * Move a row to `needs_attention` with its backup protected.
 *
 * Order matters: the file-level marker is written before the database says anything, so a crash in
 * between still leaves the backup protected.
 *
 * @param object $item
 * @param string $live_path
 * @param string $backup_path
 * @param string $reason        Why: restore_failed | backup_unverified | rollback_restore_failed.
 * @param string $backup_sha256 The backup's hash as just measured ('' if it could not be read).
 * @return array{marker:bool,checked_at:string}
 */
function wpbr_mark_needs_attention($item, $live_path, $backup_path, $reason, $backup_sha256) {
    global $wpdb;
    $checked_at = current_time('mysql');

    $marker = wpbr_protect_backup($backup_path, array(
        'sha256'          => $backup_sha256,
        'original_sha256' => !empty($item->original_sha256) ? (string) $item->original_sha256 : '',
        'live_path'       => (string) (realpath($live_path) ?: $live_path),
        'item_id'         => (int) $item->id,
        'batch_id'        => (int) $item->batch_id,
        'reason'          => $reason,
    ));

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; a write, and nothing here is cached, so there is nothing to invalidate.
    $wpdb->update(wpbr_table_items(), array('status' => 'needs_attention', 'processed_at' => null), array('id' => (int) $item->id));

    return array('marker' => $marker, 'checked_at' => $checked_at);
}

/**
 * The sentence that tells a person where the good copy is and what to do. One next step, and never
 * "rolled back" or "failed" without saying whether the live file is known good.
 */
function wpbr_needs_attention_message($item, $live_path, $backup_path, $backup_verified, $marker, $checked_at) {
    $message = $backup_verified
        ? sprintf(
            /* translators: 1: a file path (the live file), 2: a file path (the backup), 3: a date and time. */
            __('NEEDS ATTENTION: %1$s may be damaged and could not be put back automatically. Your original is safe at %2$s (checked %3$s). To restore it, copy that file over %1$s. The new file is still in staging.', 'wpbr-bulk-replace'),
            $live_path, $backup_path, $checked_at
        )
        : sprintf(
            /* translators: 1: a file path (the live file), 2: a file path (the backup), 3: a date and time. */
            __('NEEDS ATTENTION: %1$s may be damaged, and the backup at %2$s could not be confirmed to match the original (checked %3$s), so it was not put back. Do not delete either file. Ask your host for a backup of %1$s from before this run. The new file is still in staging.', 'wpbr-bulk-replace'),
            $live_path, $backup_path, $checked_at
        );
    if (!$marker) {
        $message .= ' ' . __('The marker that protects the backup from clean-up could not be written next to it, so only the database record protects it.', 'wpbr-bulk-replace');
    }
    return $message;
}

/**
 * After a replace whose write could not be confirmed: restore, and if that fails, protect.
 *
 * @return array The row's result, as the engine builds it.
 */
function wpbr_recover_failed_overwrite($item, $live_path, $backup_path, $observed_sha = '') {
    // $observed_sha is what the read-back saw after our write: the restore puts the original back only over exactly that.
    $restore = wpbr_restore_original($item, $live_path, $backup_path, $observed_sha);

    if ($restore['state'] === 'restored') {
        wpbr_intent_clear($item->id);   // the original is proved back: nothing is pending
        return wpbr_run_result('failed', $item->staged_filename, sprintf(
            /* translators: 1: a file path. */
            __('failed: the new file did not match the staged file when it was read back, so the original was put back and checked. %1$s is as it was. The row was not replaced; nothing else in this run was started.', 'wpbr-bulk-replace'),
            $live_path
        ), 'failed_restored');
    }

    $verified = $restore['state'] === 'restore_failed';
    $held     = wpbr_mark_needs_attention($item, $live_path, $backup_path, $verified ? 'restore_failed' : 'backup_unverified', $restore['backup_sha256']);
    $message  = wpbr_needs_attention_message($item, $live_path, $backup_path, $verified, $held['marker'], $held['checked_at']);

    if ($verified) {
        return wpbr_run_result('failed', $item->staged_filename, $message, 'needs_attention_restore_failed');
    }
    return wpbr_run_result('failed', $item->staged_filename, $message, 'needs_attention_backup_unverified');
}

/**
 * Is another row's unresolved failure holding this file? True when any protected backup records this
 * live path, or when a row waiting for attention resolves to it. A file in that state is not touched
 * again by any row, in any batch, until the first is resolved.
 *
 * @param string $live_path
 * @param string $own_backup The calling row's own backup, whose pending-intent marker does not hold the path against that row.
 * @return bool
 */
function wpbr_live_path_is_held($live_path, $own_backup = '') {
    $want = wp_normalize_path((string) (realpath($live_path) ?: $live_path));

    foreach (wpbr_protected_backups_in_roots() as $backup => $info) {
        if (is_array($info) && !empty($info['live_path']) && wp_normalize_path($info['live_path']) === $want) {
            // A row's OWN pending intent protects its backup from the moment it is recorded (so a release that does not know the intent
            // still holds the path). That marker is how the row finds its way back to the file, not a reason to refuse it: it is
            // concluded by the intent classification. Any other marker, and every row waiting for attention, still holds the path.
            if ($own_backup !== '' && wp_normalize_path((string) $backup) === wp_normalize_path($own_backup) && isset($info['reason']) && $info['reason'] === 'intent_pending') {
                continue;
            }
            return true;
        }
    }

    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides whether a file may be written, so it is never cached.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id, batch_id, matched_post_id FROM {$wpdb->prefix}wpbr_batch_items WHERE status = %s", 'needs_attention'));
    foreach ((array) $rows as $row) {
        $batch = wpbr_get_batch((int) $row->batch_id);
        if (!$batch) continue;
        $url  = wpbr_reference_current($batch, $row->matched_post_id)['value'];
        $path = $url ? wpbr_url_to_upload_path($url) : '';
        if ($path && wp_normalize_path((string) (realpath($path) ?: $path)) === $want) {
            return true;
        }
    }
    return false;
}

/**
 * Finish a move to `needs_attention` that a request did not live to finish.
 *
 * The marker beside the backup is written BEFORE the status changes, so a request killed in between leaves a
 * row that is still `matched` (or `replaced`) while its file is already protected and held: the engine would
 * refuse it and Retry restore would say it is not waiting - a dead end. The marker is definitive (it is
 * removed only when a restore is proved), so a row whose own backup carries one is waiting for attention.
 * The kept-aside copies of a retry carry markers too but are no row's backup, so they never match here.
 *
 * @param int $batch_id 0 for every batch.
 * @return int How many rows were moved.
 */
function wpbr_complete_interrupted_attention($batch_id = 0) {
    global $wpdb;
    $batch_id = (int) $batch_id;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides what the next write does, so it is never cached. The batch filter is a prepared placeholder, 0 meaning every batch.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id, backup_path FROM {$wpdb->prefix}wpbr_batch_items WHERE status IN ('matched','replaced','verified','confirmed_new_attach') AND backup_path IS NOT NULL AND backup_path != '' AND (%d = 0 OR batch_id = %d)", $batch_id, $batch_id));
    $moved = 0;
    foreach ((array) $rows as $row) {
        if (!is_file(wpbr_protection_sidecar_path($row->backup_path))) continue;
        $info = wpbr_read_protection($row->backup_path);
        // A remote write protects its backup the moment its intent is recorded (so a release that does not know the intent still holds
        // it). That is a write in progress, not a failure waiting for a person: the next run concludes it from what is stored.
        if (is_array($info) && isset($info['reason']) && $info['reason'] === 'intent_pending') continue;
        $code = (is_array($info) && isset($info['reason']) && $info['reason'] === 'backup_unverified') ? 'needs_attention_backup_unverified' : 'needs_attention_restore_failed';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; a write, and nothing here is cached, so there is nothing to invalidate.
        $wpdb->update(wpbr_table_items(), array('status' => 'needs_attention', 'processed_at' => null), array('id' => (int) $row->id));
        wpbr_record_outcome($row->id, $code);
        $moved++;
    }
    return $moved;
}

/**
 * How many rows in a batch are waiting for attention.
 */
function wpbr_batch_needs_attention_count($batch_id) {
    global $wpdb;
    wpbr_complete_interrupted_attention($batch_id);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides whether a run may start, so it is never cached.
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}wpbr_batch_items WHERE batch_id = %d AND status = %s", (int) $batch_id, 'needs_attention'));
}
