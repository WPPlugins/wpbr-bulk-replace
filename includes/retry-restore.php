<?php
/**
 * Retry restore (SAF-6): put the original back after the automatic restore failed.
 *
 * Interactive only. It never runs from cron, never runs on its own a second time, and trusts nothing
 * from the request that failed. On every invocation, in order:
 *
 *   1. FRESHLY VERIFY the backup: it exists, is readable, and hashes to the `original_sha256` recorded
 *      when it was taken. Otherwise nothing is written (`refused_backup_unverified`). A row from before
 *      the hash existed cannot be verified and is not offered a retry (`refused_no_recorded_hash`).
 *   2. INSPECT the live file and classify it (wpbr_retry_classify_live()).
 *   3. Only the classes that are known damage are restored without being asked. Contents nobody can
 *      account for (`unexpected`) are replaced only on a confirmation bound to the fingerprint that was
 *      inspected; if the file differs when the action runs, nothing is written (`refused_confirmation_stale`).
 *   4. NOTHING IS DESTROYED: unexpected contents are copied aside and the copy is verified before they are
 *      overwritten, and the copy is itself protected (`refused_could_not_keep_current_contents` otherwise).
 *   5. The restore uses the same temp-then-rename method and is accepted only when the live file hashes
 *      to the original. Success releases the protection LAST, so a crash before the release leaves a row
 *      that the next retry resolves as `already_original`. Failure leaves the row `needs_attention` with
 *      the backup untouched.
 */

if (!defined('ABSPATH')) exit;

/**
 * Is $candidate a strict byte-for-byte prefix of $whole? (Equal files are not "a prefix" here.)
 */
function wpbr_file_is_prefix_of($candidate, $whole) {
    $cs = @filesize($candidate);
    $ws = @filesize($whole);
    if ($cs === false || $ws === false || $cs >= $ws) return false;
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a local file in blocks to compare bytes; WP_Filesystem reads whole files into memory.
    $a = @fopen($candidate, 'rb');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a local file in blocks to compare bytes; WP_Filesystem reads whole files into memory.
    $b = @fopen($whole, 'rb');
    if (!$a || !$b) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the handle opened above for the streaming compare.
        if ($a) fclose($a);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the handle opened above for the streaming compare.
        if ($b) fclose($b);
        return false;
    }
    $same = true;
    $left = $cs;
    while ($left > 0) {
        $n  = min(65536, $left);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Block reads of a local file to compare bytes without loading it whole.
        $x  = fread($a, $n);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Block reads of a local file to compare bytes without loading it whole.
        $y  = fread($b, $n);
        if ($x === false || $y === false || $x !== $y) { $same = false; break; }
        $left -= $n;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the handle opened above for the streaming compare.
    fclose($a);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the handle opened above for the streaming compare.
    fclose($b);
    return $same;
}

/**
 * What the live file is, in terms of the original (in the backup) and the replacement (in staging).
 *
 * @return array{class:string,fingerprint:?array,size:?int}
 *   class: absent | empty | original | replacement | partial_replacement | partial_original | unexpected
 */
function wpbr_retry_classify_live($live_path, $backup_path, $staged_path, $original_sha256) {
    if (wpbr_ref_is_stream_uri($live_path)) {
        return wpbr_retry_classify_remote($live_path, $staged_path, $original_sha256);   // host-managed storage: includes/storage-remote.php
    }
    clearstatcache(true, $live_path);
    if (!file_exists($live_path)) {
        return array('class' => 'absent', 'fingerprint' => null, 'size' => null);
    }
    $size = (int) filesize($live_path);
    $hash = wpbr_file_sha256($live_path);
    $fp   = array('sha256' => $hash, 'size' => $size, 'mtime' => (int) filemtime($live_path));
    if ($size === 0) {
        return array('class' => 'empty', 'fingerprint' => $fp, 'size' => 0);
    }
    if ($hash !== '' && $hash === $original_sha256) {
        return array('class' => 'original', 'fingerprint' => $fp, 'size' => $size);
    }
    $have_staged = $staged_path && is_file($staged_path);
    if ($hash !== '' && $have_staged && $hash === wpbr_file_sha256($staged_path)) {
        return array('class' => 'replacement', 'fingerprint' => $fp, 'size' => $size);
    }
    if ($hash !== '' && $have_staged && wpbr_file_is_prefix_of($live_path, $staged_path)) {
        return array('class' => 'partial_replacement', 'fingerprint' => $fp, 'size' => $size);
    }
    if ($hash !== '' && wpbr_file_is_prefix_of($live_path, $backup_path)) {
        return array('class' => 'partial_original', 'fingerprint' => $fp, 'size' => $size);
    }
    return array('class' => 'unexpected', 'fingerprint' => $fp, 'size' => $size);
}

/**
 * The file that was damaged: the path the protection marker recorded, else the one the post references now.
 */
function wpbr_retry_live_path($item, $batch) {
    $info = $item->backup_path ? wpbr_read_protection($item->backup_path) : null;
    if (is_array($info) && !empty($info['live_path'])) {
        if (wpbr_ref_is_stream_uri($info['live_path'])) {
            if (wpbr_remote_ref_allowed($info['live_path'])) return (string) $info['live_path'];
        } elseif (wpbr_path_is_in_uploads($info['live_path'])) {
            return (string) $info['live_path'];
        }
    }
    $url  = wpbr_reference_current($batch, $item->matched_post_id)['value'];
    $path = $url ? wpbr_url_to_upload_path($url) : '';
    if ($path && wpbr_ref_is_stream_uri($path)) {
        return wpbr_remote_ref_allowed($path) ? $path : '';
    }
    return ($path && wpbr_path_is_in_uploads($path)) ? $path : '';
}

/**
 * Look, without writing. What Retry restore would find and do for one row.
 *
 * @return array{ok:bool,outcome:string,message:string,class?:string,fingerprint?:?array,needs_confirmation?:bool,choice_required?:bool,backup_path?:string,live_path?:string,backup_sha256?:string,checked_at?:string}
 */
function wpbr_retry_inspect($item_id) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides what the next write does, so it is never cached.
    $item = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}wpbr_batch_items WHERE id = %d", (int) $item_id));
    if ($item && $item->status !== 'needs_attention' && $item->backup_path && is_file(wpbr_protection_sidecar_path($item->backup_path))) {
        // A transition that was interrupted after the marker and before the status: finish it, then carry on.
        wpbr_complete_interrupted_attention((int) $item->batch_id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides what the next write does, so it is never cached.
        $item = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}wpbr_batch_items WHERE id = %d", (int) $item_id));
    }
    if (!$item || $item->status !== 'needs_attention') {
        return wpbr_retry_refusal('refused_not_waiting', $item ? $item->staged_filename : '', __('This row is not waiting for attention, so there is nothing to restore.', 'wpbr-bulk-replace'));
    }
    $name  = $item->staged_filename;
    $batch = wpbr_get_batch((int) $item->batch_id);

    if (empty($item->original_sha256)) {
        return wpbr_retry_refusal('refused_no_recorded_hash', $name, sprintf(
            /* translators: %s is the path of the backup. */
            __('This backup was taken before original files were fingerprinted, so it cannot be verified and nothing was written. Copy %s over the live file by hand, or ask your host for a backup from before this run.', 'wpbr-bulk-replace'),
            (string) $item->backup_path
        ));
    }
    $backup_hash = ($item->backup_path && wpbr_backup_available($item)) ? wpbr_file_sha256($item->backup_path) : '';
    if ($backup_hash === '' || $backup_hash !== $item->original_sha256) {
        return wpbr_retry_refusal('refused_backup_unverified', $name, sprintf(
            /* translators: %s is the path of the backup. */
            __('The backup at %s no longer matches the original it was taken from, so it can no longer be trusted and nothing was written. Keep that file and ask your host for a backup of the live file from before this run.', 'wpbr-bulk-replace'),
            (string) $item->backup_path
        ));
    }
    $live = $batch ? wpbr_retry_live_path($item, $batch) : '';
    if ($live === '') {
        return wpbr_retry_refusal('refused_not_waiting', $name, __('The live file this row replaced can no longer be found from the post, so nothing was written.', 'wpbr-bulk-replace'));
    }

    $c = wpbr_retry_classify_live($live, $item->backup_path, $item->staged_path, $item->original_sha256);
    return array(
        'ok'                 => true,
        'outcome'            => '',
        'message'            => '',
        'item'               => $item,
        'class'              => $c['class'],
        'fingerprint'        => $c['fingerprint'],
        'needs_confirmation' => $c['class'] === 'unexpected',
        'choice_required'    => $c['class'] === 'replacement',
        'backup_path'        => $item->backup_path,
        'live_path'          => $live,
        'backup_sha256'      => $backup_hash,
        'checked_at'         => current_time('mysql'),
    );
}

/**
 * A refusal: nothing was written. Built with the engine's own result shape so it carries a registered code.
 */
function wpbr_retry_refusal($code, $name, $message) {
    $codes = wpbr_outcome_codes();
    return array(
        'ok'      => false,
        'outcome' => isset($codes[$code]) ? $code : WPBR_OUTCOME_UNCLASSIFIED,
        'result'  => isset($codes[$code]) ? $codes[$code] : 'failed',
        'message' => $message,
    );
}

/**
 * Copy the live file aside before it is overwritten, verify the copy, and protect it.
 *
 * @return string The path of the kept copy, or '' when it could not be made and verified.
 */
function wpbr_retry_keep_current_contents($live_path, array $fingerprint, $item) {
    if (wpbr_ref_is_stream_uri($live_path)) {
        return wpbr_retry_keep_remote($live_path, $fingerprint, $item);   // host-managed storage: includes/storage-remote.php
    }
    $dir  = wpbr_backups_dir();
    $name = basename($item->backup_path) . '.unexpected-' . substr((string) $fingerprint['sha256'], 0, 12);
    $dest = $dir . '/' . wp_unique_filename($dir, $name);
    $ops  = wpbr_fs_ops();
    if (!@call_user_func($ops['copy'], $live_path, $dest)) {
        @unlink($dest); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- A partial copy that failed verification; nothing else refers to it.
        return '';
    }
    if (call_user_func($ops['sha256'], $dest) !== $fingerprint['sha256']) {
        @unlink($dest); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- A copy that did not verify; the live file is still the only holder of those bytes.
        return '';
    }
    // Protected like the backup, but it holds no live path: it is not a reason to block writes to the file.
    // THE MARKER IS PART OF KEEPING THE COPY. A verified copy with no marker is an ordinary backup that the next
    // cleanup or uninstall is free to delete, and the caller is about to overwrite the only other holder of
    // those bytes. If the marker is not on disk the copy is removed and nothing is overwritten.
    $marked = wpbr_protect_backup($dest, array(
        'sha256'          => $fingerprint['sha256'],
        'original_sha256' => '',
        'live_path'       => '',
        'item_id'         => (int) $item->id,
        'batch_id'        => (int) $item->batch_id,
        'reason'          => 'unexpected_contents_kept_before_restore',
    ));
    if (!$marked || !is_file(wpbr_protection_sidecar_path($dest))) {
        @unlink($dest); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- A verified copy that could not be protected; the live file still holds these bytes and is left untouched.
        return '';
    }
    return $dest;
}

/**
 * Put the original back for one row waiting for attention.
 *
 * @param int   $item_id
 * @param array $args {
 *     @type array|null $fingerprint The {sha256,size,mtime} the person was shown. Required for `unexpected` contents.
 *     @type string     $choice      'restore' or 'keep'. Required when the replacement is already in place.
 * }
 * @return array{outcome:string,result:string,message:string,class?:string,fingerprint?:?array}
 */
function wpbr_retry_restore($item_id, array $args = array()) {
    global $wpdb;

    if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI && empty($args['allow_cli']))) {
        return wpbr_retry_finish(wpbr_retry_refusal('refused_not_interactive', '', __('Retry restore only runs when a person asks for it.', 'wpbr-bulk-replace')), null);
    }

    $look = wpbr_retry_inspect($item_id);
    if (!$look['ok']) {
        return wpbr_retry_finish($look, null);
    }
    $item  = $look['item'];
    $name  = $item->staged_filename;
    $class = $look['class'];
    $live  = $look['live_path'];
    $backup = $look['backup_path'];
    $codes  = wpbr_outcome_codes();

    $done = function ($code, $message) use ($item, $look, $codes) {
        wpbr_record_outcome($item->id, $code);
        wpbr_log((int) $item->batch_id, (int) $item->id, $item->staged_filename, 'retry_restore', $codes[$code] === 'success' ? 'success' : 'failed', $message);
        return array('ok' => $codes[$code] === 'success', 'outcome' => $code, 'result' => $codes[$code], 'message' => $message, 'class' => $look['class'], 'fingerprint' => $look['fingerprint']);
    };

    // The live file already holds the replacement: nothing to repair, and which way to go is the person's call.
    if ($class === 'replacement') {
        $choice = isset($args['choice']) ? $args['choice'] : '';
        if ($choice === 'keep') {
            wpbr_asset_version_register($live);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; a write, and nothing here is cached, so there is nothing to invalidate.
            $wpdb->update(wpbr_table_items(), array('status' => 'replaced', 'processed_at' => current_time('mysql')) + wpbr_intent_committed(is_array($look['fingerprint']) && isset($look['fingerprint']['sha256']) ? (string) $look['fingerprint']['sha256'] : ''), array('id' => (int) $item->id));   // the bytes kept are the bytes a later rollback must find there
            @unlink(wpbr_protection_sidecar_path($backup)); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Releasing the marker is the last step, after the row no longer needs the protection.
            return wpbr_retry_finish($done('retry_replacement_kept', __('The new file was already in place and has been kept. The original is still saved and this row can be rolled back.', 'wpbr-bulk-replace')), $look);
        }
        if ($choice !== 'restore') {
            return wpbr_retry_finish(wpbr_retry_refusal('refused_choice_required', $name, __('The new file turned out to be in place after all. Choose whether to keep it or to put the original back. Nothing was written.', 'wpbr-bulk-replace')), $look);
        }
        // fall through: restore on purpose
    }

    // Already the original: nothing to write; the row is resolved.
    if ($class === 'original') {
        return wpbr_retry_finish($done('retry_already_original', wpbr_retry_release($item, $backup, $live, __('The original file is already in place and checked. Nothing was written, and the row can be run again.', 'wpbr-bulk-replace'))), $look);
    }

    // Contents nobody can account for: only on a confirmation bound to what was inspected.
    $kept = '';
    if ($class === 'unexpected') {
        $given = isset($args['fingerprint']) && is_array($args['fingerprint']) ? $args['fingerprint'] : null;
        if ($given === null) {
            return wpbr_retry_finish(wpbr_retry_refusal('refused_confirmation_required', $name, sprintf(
                /* translators: %s is a file path. */
                __('The file at %s has contents this plugin cannot account for. Review them, then confirm to replace them with the original. Nothing was written.', 'wpbr-bulk-replace'),
                $live
            )), $look);
        }
        $now = $look['fingerprint'];
        if (!is_array($now) || (string) ($given['sha256'] ?? '') !== $now['sha256'] || (int) ($given['size'] ?? -1) !== $now['size'] || (int) ($given['mtime'] ?? -1) !== $now['mtime']) {
            return wpbr_retry_finish(wpbr_retry_refusal('refused_confirmation_stale', $name, __('The file changed after you looked at it, so your confirmation no longer applies. Nothing was written. Review its current contents and confirm again.', 'wpbr-bulk-replace')), $look);
        }
        $kept = wpbr_retry_keep_current_contents($live, $now, $item);
        if ($kept === '') {
            return wpbr_retry_finish(wpbr_retry_refusal('refused_could_not_keep_current_contents', $name, __('A verified copy of the current contents could not be kept, so they were not overwritten. Nothing was written.', 'wpbr-bulk-replace')), $look);
        }
    }

    // Host-managed storage: the adapter puts the original back only over exactly what was inspected, and the answer is read fresh.
    if (wpbr_ref_is_stream_uri($live)) {
        $remote = wpbr_retry_write_remote($backup, $live, $look['fingerprint'], $item->original_sha256);
        if ($remote['stage'] === 'conflict') {
            return wpbr_retry_finish(wpbr_retry_refusal('refused_confirmation_stale', $name, __('The file changed after you looked at it, so it was not overwritten. Nothing was written. Review its current contents and confirm again.', 'wpbr-bulk-replace')), $look);
        }
        if (!$remote['verified']) {
            return wpbr_retry_finish($done('needs_attention_retry_failed', __('The original could not be put back this time either. It is still safe and unchanged in the backups folder. Check that the storage is reachable and that this site may write to it, then try again, or copy the backup over the live file by hand.', 'wpbr-bulk-replace')), $look);
        }
        $text = $kept !== ''
            ? sprintf(
                /* translators: %s is the path of the copy that was kept. */
                __('The original was put back and checked. The contents it replaced are kept at %s.', 'wpbr-bulk-replace'),
                $kept
            )
            : __('The original was put back and checked.', 'wpbr-bulk-replace');
        return wpbr_retry_finish($done('retry_restored', wpbr_retry_release($item, $backup, $live, $text)), $look);
    }

    // Restore, and accept only a live file that hashes to the original.
    $written = wpbr_safe_overwrite($backup, $live);
    if ($written['stage'] === 'busy') {
        // Another request holds the file right now (a second retry, or a run). Nothing was changed by this one.
        return wpbr_retry_finish($done('skipped_file_busy', __('Another request is writing this file right now. Nothing was changed; try again in a moment.', 'wpbr-bulk-replace')), $look);
    }
    if ($written['stage'] === 'lock_unavailable') {
        // Nothing was changed by this request; the original is still safe in the backups folder.
        return wpbr_retry_finish($done('blocked_lock_unavailable', ucfirst(wpbr_lock_unavailable_message())), $look);
    }
    $ok = $written['stage'] === 'written' && wpbr_file_sha256($live) === $item->original_sha256;
    if (!$ok) {
        $text = __('The original could not be put back this time either. It is still safe and unchanged in the backups folder. Check that the folder is writable and has space, then try again, or copy the backup over the live file by hand.', 'wpbr-bulk-replace');
        return wpbr_retry_finish($done('needs_attention_retry_failed', $text), $look);
    }

    $text = $kept !== ''
        ? sprintf(
            /* translators: %s is the path of the copy that was kept. */
            __('The original was put back and checked. The contents it replaced are kept at %s.', 'wpbr-bulk-replace'),
            $kept
        )
        : __('The original was put back and checked.', 'wpbr-bulk-replace');
    return wpbr_retry_finish($done('retry_restored', wpbr_retry_release($item, $backup, $live, $text)), $look);
}

/**
 * The row is resolved: the live file is the original. Update the row, then release the protection last.
 *
 * @return string The message, unchanged.
 */
function wpbr_retry_release($item, $backup, $live, $message) {
    global $wpdb;
    wpbr_asset_version_register($live);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; a write, and nothing here is cached, so there is nothing to invalidate.
    $wpdb->update(wpbr_table_items(), array('status' => 'matched', 'processed_at' => null), array('id' => (int) $item->id));
    // Last: until this line a crash leaves the marker and the status in place, and the next retry finds the original and releases.
    @unlink(wpbr_protection_sidecar_path($backup)); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Releasing the marker is the last step, after the live file is proven to be the original.
    return $message;
}

/**
 * Normalise the return so a caller always finds outcome, result and message.
 */
function wpbr_retry_finish(array $r, $look) {
    $codes = wpbr_outcome_codes();
    if (!isset($r['result'])) {
        $r['result'] = isset($codes[$r['outcome']]) ? $codes[$r['outcome']] : 'failed';
    }
    if (is_array($look)) {
        $r += array('class' => $look['class'], 'fingerprint' => $look['fingerprint']);
    }
    return $r;
}

add_action('wp_ajax_wpbr_retry_inspect', 'wpbr_ajax_retry_inspect');
function wpbr_ajax_retry_inspect() {
    if (!current_user_can('manage_options')) wp_send_json_error(__('Not allowed', 'wpbr-bulk-replace'));
    $batch_id = isset($_POST['batch_id']) ? intval($_POST['batch_id']) : 0;
    check_ajax_referer('wpbr_process_chunk_' . $batch_id, 'nonce');
    $item_id = isset($_POST['item_id']) ? intval($_POST['item_id']) : 0;
    $look = wpbr_retry_inspect($item_id);
    if (!empty($look['item'])) {
        // Belongs to the batch the nonce was issued for.
        if ((int) $look['item']->batch_id !== $batch_id) {
            wp_send_json_error(__('Not allowed', 'wpbr-bulk-replace'));
        }
        unset($look['item']);
    }
    wp_send_json_success($look);
}

add_action('wp_ajax_wpbr_retry_restore', 'wpbr_ajax_retry_restore');
function wpbr_ajax_retry_restore() {
    if (!current_user_can('manage_options')) wp_send_json_error(__('Not allowed', 'wpbr-bulk-replace'));
    $batch_id = isset($_POST['batch_id']) ? intval($_POST['batch_id']) : 0;
    check_ajax_referer('wpbr_process_chunk_' . $batch_id, 'nonce');
    $item_id = isset($_POST['item_id']) ? intval($_POST['item_id']) : 0;

    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides whether the request may act on the row, so it is never cached.
    $owner = $wpdb->get_var($wpdb->prepare("SELECT batch_id FROM {$wpdb->prefix}wpbr_batch_items WHERE id = %d", $item_id));
    if ((int) $owner !== $batch_id) {
        wp_send_json_error(__('Not allowed', 'wpbr-bulk-replace'));
    }

    $args = array();
    if (isset($_POST['choice'])) {
        $choice = sanitize_key(wp_unslash($_POST['choice']));
        $args['choice'] = in_array($choice, array('keep', 'restore'), true) ? $choice : '';
    }
    if (isset($_POST['fp_sha256'])) {
        $args['fingerprint'] = array(
            'sha256' => sanitize_text_field(wp_unslash($_POST['fp_sha256'])),
            'size'   => isset($_POST['fp_size']) ? intval($_POST['fp_size']) : -1,
            'mtime'  => isset($_POST['fp_mtime']) ? intval($_POST['fp_mtime']) : -1,
        );
    }
    wp_send_json_success(wpbr_retry_restore($item_id, $args));
}
