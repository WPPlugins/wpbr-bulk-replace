<?php
/**
 * Protection of the one verified copy of a file (SAF-5).
 *
 * When a replacement failed and the original could not be put back, the backup is the only good
 * copy of that file. A warning is not protection: uninstall runs after the plugin's code is gone
 * with nobody to ask, and nothing in WordPress can veto it. So the rule is preserve, never prompt,
 * and it rests on markers that do not depend on one another:
 *
 *   1. the row's status, `needs_attention` (database);
 *   2. a sidecar file beside the backup, `<backup>.wpbr-protected`, written BEFORE the row is moved
 *      and before anything is reported - so a crash between the two still leaves the file protected,
 *      and a database restored from an older snapshot cannot unprotect it;
 *   3. one deletion gateway, wpbr_delete_backup(), which refuses when either marker is present.
 *      No other code removes a backup.
 *
 * This file declares functions only and is loaded by uninstall.php as well as the plugin, so it must
 * stay free of side effects and of anything that needs the rest of the plugin to have loaded.
 */

if (!defined('ABSPATH')) exit;

/** The suffix of the file that marks a backup as protected. */
define('WPBR_PROTECTED_SUFFIX', '.wpbr-protected');

/** The note left beside protected backups when a sweep keeps them. */
define('WPBR_PROTECTED_MANIFEST', 'PROTECTED-BACKUPS.txt');

/**
 * Where the marker for a backup lives.
 */
function wpbr_protection_sidecar_path($backup_path) {
    return (string) $backup_path . WPBR_PROTECTED_SUFFIX;
}

/**
 * What the marker for this backup says, or null when there is none (or it cannot be read).
 *
 * An unreadable or malformed marker still PROTECTS - wpbr_backup_is_protected() asks only whether
 * the file exists - it just cannot say more than that.
 *
 * @return array|null
 */
function wpbr_read_protection($backup_path) {
    $sidecar = wpbr_protection_sidecar_path($backup_path);
    if (!is_file($sidecar) || !is_readable($sidecar)) return null;
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local marker file beside the backup, not a URL; WP_Filesystem would add nothing.
    $data = json_decode((string) file_get_contents($sidecar), true);
    return is_array($data) ? $data : null;
}

/**
 * Mark a backup as protected. Atomic: written to a sibling and renamed, so the marker is either
 * absent or whole.
 *
 * @param string $backup_path Absolute path of the backup.
 * @param array  $info        sha256, original_sha256, live_path, item_id, batch_id, reason.
 * @return bool Whether the marker is now on disk.
 */
function wpbr_protect_backup($backup_path, array $info) {
    $sidecar = wpbr_protection_sidecar_path($backup_path);
    $record  = array_merge(array(
        'backup_path'     => (string) $backup_path,
        'sha256'          => '',
        'original_sha256' => '',
        'live_path'       => '',
        'item_id'         => 0,
        'batch_id'        => 0,
        'reason'          => '',
    ), $info, array(
        'site_id'      => function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1,
        'site_url'     => function_exists('home_url') ? home_url() : '',
        'protected_at' => gmdate('c'),
        'note'         => __('This is the only verified copy of the original file. WPBR Bulk Replace will not delete it.', 'wpbr-bulk-replace'),
    ));

    $tmp = $sidecar . '.tmp' . bin2hex(random_bytes(4));
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A marker beside the backup that has to be written whole or not at all; WP_Filesystem has no atomic write.
    if (false === @file_put_contents($tmp, wp_json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) {
        @unlink($tmp); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The marker's own temp file, removed on a failed write.
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The atomic step that makes the marker appear whole; WP_Filesystem::move() is not guaranteed atomic.
    if (!@rename($tmp, $sidecar)) {
        @unlink($tmp); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The marker's own temp file, removed on a failed write.
        return false;
    }
    return is_file($sidecar);
}

/**
 * Is this backup protected? True when its marker file exists OR a row that is waiting for attention
 * records it. Either alone is enough; neither is required.
 */
function wpbr_backup_is_protected($backup_path) {
    $backup_path = (string) $backup_path;
    if ($backup_path === '') return false;
    if (file_exists(wpbr_protection_sidecar_path($backup_path))) return true;

    global $wpdb;
    if (!isset($wpdb)) return false;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides whether a file may be deleted, so it is never cached.
    $hit = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}wpbr_batch_items WHERE backup_path = %s AND status = %s LIMIT 1", $backup_path, 'needs_attention'));
    return !empty($hit);
}

/**
 * Release the marker beside a backup once what it protected is settled (a restore proved, or a write committed).
 */
function wpbr_release_backup_protection($backup_path) {
    $sidecar = wpbr_protection_sidecar_path($backup_path);
    if (is_file($sidecar)) {
        @unlink($sidecar); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Releasing the marker after the thing it protected is settled.
    }
}

/**
 * The only code that removes a backup.
 *
 * @return array{deleted:bool,reason:string} reason: deleted | protected | outside_folder | missing | failed
 */
function wpbr_delete_backup($backup_path) {
    $backup_path = (string) $backup_path;
    if ($backup_path === '' || !file_exists($backup_path)) {
        return array('deleted' => false, 'reason' => 'missing');
    }
    if (wpbr_backup_is_protected($backup_path)) {
        return array('deleted' => false, 'reason' => 'protected');
    }
    if (!wpbr_path_in_storage_roots($backup_path)) {
        return array('deleted' => false, 'reason' => 'outside_folder');
    }
    wp_delete_file(realpath($backup_path));
    if (file_exists($backup_path)) {
        return array('deleted' => false, 'reason' => 'failed');
    }
    /**
     * A backup was deleted through the gateway (it was not protected, and it was inside the backups folder).
     *
     * For an extension that keeps a second copy elsewhere. Told after the fact; nothing it returns is read.
     *
     * @param string $backup_path Absolute path that no longer exists.
     */
    do_action('wpbr_backup_deleted', $backup_path);
    return array('deleted' => true, 'reason' => 'deleted');
}

/**
 * Is the backup for this row on disk, bringing it back first if an extension can?
 *
 * The filter lets an extension that keeps a second copy elsewhere put the verified bytes back at EXACTLY the recorded
 * `backup_path`. That is all it may do. This function trusts nothing it says: it only asks whether the file is there, and
 * everything the engine already checks about a backup (inside the backups folder, hash equal to `original_sha256`) is
 * checked afterwards, so an extension that returns true and puts the wrong bytes there changes nothing.
 *
 * A subscription is not asked about here and must not be: restoring an original never depends on one.
 *
 * @param object $item The row (`backup_path`, `original_sha256`).
 * @return bool
 */
function wpbr_backup_available($item) {
    $path = (string) (isset($item->backup_path) ? $item->backup_path : '');
    if ($path === '') return false;
    if (file_exists($path)) return true;
    // Where a backup may live: the recorded backup locations when the engine tracks them (a private location), else the backups folder.
    $inside = function_exists('wpbr_path_in_storage_roots') ? wpbr_path_in_storage_roots($path) : wpbr_path_is_within(wpbr_backups_dir(), $path);
    if (!$inside) return false;
    apply_filters('wpbr_restore_missing_backup', false, $item);
    clearstatcache(true, $path);
    return file_exists($path);
}

/**
 * Every protected backup in a folder, as the markers describe them.
 *
 * @return array<string,array|null> backup path => what its marker says (null when unreadable)
 */
function wpbr_protected_backups_in($dir) {
    $found = array();
    foreach ((array) glob(rtrim((string) $dir, '/') . '/*' . WPBR_PROTECTED_SUFFIX) as $sidecar) {
        $backup = substr($sidecar, 0, -strlen(WPBR_PROTECTED_SUFFIX));
        $found[$backup] = wpbr_read_protection($backup);
    }
    return $found;
}

/**
 * The backups the database says are the only good copy of a file: rows waiting for attention that point at a
 * backup still on disk. This is the record uninstall trusts first. A marker is a second record of the same
 * fact and can fail to be written (a read-only folder, a full disk, a name already taken); the row cannot
 * be missing a marker and still be deletable.
 *
 * @return array<string,object> normalised backup path => the row (id, batch_id, backup_path, original_sha256)
 */
/**
 * The rows whose backup uninstall must keep: those waiting for attention, and - when the schema has the intent columns - those
 * whose write was recorded as intended and never concluded, because the backup is then the only proof of the original.
 * A site still on 2.9, or part-way through the migration, has no such column and does not ask for one.
 *
 * @return object[] id, batch_id, backup_path, original_sha256
 */
function wpbr_held_backup_rows() {
    global $wpdb;
    if (function_exists('wpbr_intent_available') && wpbr_intent_available()) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; read once, before the tables are dropped, and it decides what uninstall may delete.
        return (array) $wpdb->get_results($wpdb->prepare("SELECT id, batch_id, backup_path, original_sha256 FROM {$wpdb->prefix}wpbr_batch_items WHERE (status = %s OR intent_state = %s) AND backup_path IS NOT NULL AND backup_path != ''", 'needs_attention', 'pending'));
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; the same read for a site without the intent columns, so it is never cached.
    return (array) $wpdb->get_results($wpdb->prepare("SELECT id, batch_id, backup_path, original_sha256 FROM {$wpdb->prefix}wpbr_batch_items WHERE status = %s AND backup_path IS NOT NULL AND backup_path != ''", 'needs_attention'));
}

function wpbr_db_held_backups() {
    global $wpdb;
    $held = array();
    if (!isset($wpdb)) return $held;
    $rows = wpbr_held_backup_rows();
    foreach ((array) $rows as $row) {
        if (!is_file($row->backup_path)) continue;
        $held[wpbr_normalise_path($row->backup_path)] = $row;
    }
    return $held;
}

/**
 * A path in one comparable spelling: the folder resolved, the file name kept as it is, forward slashes.
 */
function wpbr_normalise_path($path) {
    $path = str_replace('\\', '/', (string) $path);
    $dir  = realpath(dirname($path));
    return ($dir !== false ? rtrim(str_replace('\\', '/', $dir), '/') : rtrim(dirname($path), '/')) . '/' . basename($path);
}

/**
 * Give every row that is waiting for attention a marker, while the tables still exist. Uninstall
 * runs this first, so a row that was marked in the database but whose marker was never written
 * (the folder was read-only at the time) is covered before the sweep begins.
 *
 * @return int How many markers were added.
 */
function wpbr_ensure_protection_markers() {
    global $wpdb;
    if (!isset($wpdb)) return 0;
    $rows = wpbr_held_backup_rows();
    $added = 0;
    foreach ((array) $rows as $row) {
        if (!is_file($row->backup_path) || is_file(wpbr_protection_sidecar_path($row->backup_path))) continue;
        if (wpbr_protect_backup($row->backup_path, array(
            'sha256'          => (string) @hash_file('sha256', $row->backup_path),
            'original_sha256' => (string) $row->original_sha256,
            'item_id'         => (int) $row->id,
            'batch_id'        => (int) $row->batch_id,
            'reason'          => 'marked_at_uninstall',
        ))) {
            $added++;
        }
    }
    return $added;
}

/**
 * The note left in a backups folder that still holds protected files after a sweep, so the person
 * who finds it knows what the files are and where each one belongs.
 *
 * @param string[] $backups Absolute paths of the kept backups.
 * @return bool Whether the note was written.
 */
function wpbr_write_protected_manifest($dir, array $backups) {
    $lines = array(
        __('WPBR Bulk Replace kept these files when it was uninstalled.', 'wpbr-bulk-replace'),
        '',
        __('Each is the only verified copy of a file that a replacement failed to restore. They were not deleted because deleting them could not be undone. Copy each one back over its live file, then delete the backup and its .wpbr-protected marker yourself.', 'wpbr-bulk-replace'),
        '',
    );
    $unknown = __('(not recorded)', 'wpbr-bulk-replace');
    foreach ($backups as $backup) {
        $info    = wpbr_read_protection($backup);
        $lines[] = basename($backup);
        $lines[] = '  sha256:        ' . (is_array($info) && !empty($info['sha256']) ? $info['sha256'] : (string) @hash_file('sha256', $backup));
        /* translators: %s is a file path. */
        $lines[] = '  ' . sprintf(__('original at: %s', 'wpbr-bulk-replace'), is_array($info) && !empty($info['live_path']) ? $info['live_path'] : $unknown);
        /* translators: %s is a web address. */
        $lines[] = '  ' . sprintf(__('site: %s', 'wpbr-bulk-replace'), is_array($info) && !empty($info['site_url']) ? $info['site_url'] : $unknown);
        $lines[] = '';
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A plain note in the plugin's own folder, written during uninstall where WP_Filesystem may not be available.
    return false !== @file_put_contents(rtrim($dir, '/') . '/' . WPBR_PROTECTED_MANIFEST, implode("\n", $lines));
}
