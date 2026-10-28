<?php
/**
 * A site that holds the only good copy of a file is not deleted from under it (SAF-9).
 *
 * Deleting a Multisite site drops its tables and empties its uploads folder, and the backups folder is
 * inside that. So a site with a protected original - the only verified copy of a file that a failed
 * replacement could not put back - would lose it, with the database row that says it exists.
 *
 * THE VETO. WordPress asks plugins before it deletes a site (`wp_validate_site_deletion`); adding an
 * error refuses the deletion, in the Network admin, in WP-CLI and in wpmu_delete_blog(). This adds one
 * for a site with a row waiting for attention or a protected backup on disk, naming both.
 *
 * THE FAIL-SAFE. A deletion can still arrive by a path that skips the question (wp_uninitialize_site() called
 * directly). Before core empties the uploads folder, the protected backups and their markers are copied
 * into the MAIN site's backups folder - and only if that folder is proven private by the same gate that
 * guards every backup (wpbr_rescue_directory()) - each copy verified, marked on disk, and listed in the note
 * an uninstall leaves. If that cannot be shown for every file, the uploads folder is left exactly as it is:
 * an orphaned folder is a cost; a destroyed original, or one published to the web, is not one this plugin
 * may cause.
 *
 * Uninstalling the plugin from a network runs uninstall.php once, in the main site's context, and has
 * always swept only that site's folders and tables. A subsite's data - and so its protected backups -
 * is never visited by it. That is unchanged here and stated by tests/integration/SiteDeletionGuardTest.php.
 */

if (!defined('ABSPATH')) exit;

/**
 * What a site holds that deleting the site would DESTROY: the protected backups that sit inside the site's own uploads
 * folder, which core empties. A protected backup in a private location outside it survives the deletion untouched (its
 * marker is on disk, not in the dropped tables), so it neither vetoes the deletion nor needs rescuing.
 *
 * @param int $blog_id
 * @return array<string,array|null>
 */
function wpbr_site_backups_at_risk($blog_id) {
    $held = wpbr_site_protected_backups($blog_id);
    if (!$held) return array();
    $switched = false;
    if ((int) get_current_blog_id() !== (int) $blog_id) {
        switch_to_blog((int) $blog_id);
        $switched = true;
    }
    try {
        $uploads = wp_upload_dir();
        $base    = $uploads['basedir'];
    } finally {
        if ($switched) restore_current_blog();
    }
    $at_risk = array();
    foreach ($held as $path => $info) {
        if (wpbr_path_is_within($base, $path)) $at_risk[$path] = $info;
    }
    return $at_risk;
}

/**
 * What a site holds that must not be destroyed: [backup path => what its marker says].
 *
 * Either marker is enough: a file with a `.wpbr-protected` marker beside it, or a row waiting for
 * attention that points at a backup on disk.
 *
 * @param int $blog_id
 * @return array<string,array|null>
 */
function wpbr_site_protected_backups($blog_id) {
    global $wpdb;
    $switched = false;
    if ((int) get_current_blog_id() !== (int) $blog_id) {
        switch_to_blog((int) $blog_id);
        $switched = true;
    }
    $found = array();
    try {
        $found = wpbr_protected_backups_in_roots();

        // A site the plugin never ran on has no such table: the read fails, which is the answer "nothing held".
        $quiet = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides whether a site may be deleted, so it is never cached.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT backup_path FROM {$wpdb->prefix}wpbr_batch_items WHERE status = %s AND backup_path IS NOT NULL AND backup_path != ''", 'needs_attention'));
        $wpdb->suppress_errors($quiet);
        foreach ((array) $rows as $row) {
            if (is_file($row->backup_path) && !isset($found[$row->backup_path])) {
                $found[$row->backup_path] = wpbr_read_protection($row->backup_path);
            }
        }
    } finally {
        if ($switched) restore_current_blog();
    }
    return $found;
}

add_action('wp_validate_site_deletion', 'wpbr_validate_site_deletion', 10, 2);
/**
 * @param WP_Error $errors
 * @param WP_Site  $old_site
 */
function wpbr_validate_site_deletion($errors, $old_site) {
    if (!($errors instanceof WP_Error) || !is_object($old_site) || empty($old_site->blog_id)) return;
    $held = wpbr_site_backups_at_risk((int) $old_site->blog_id);
    if (!$held) return;
    $errors->add('wpbr_protected_backups', sprintf(
        /* translators: 1: a site address, 2: a number of files. */
        _n(
            'WPBR Bulk Replace is holding %2$d file for %1$s: the only verified copy of a document that a failed replacement could not put back. Deleting the site would destroy it. Restore it from the batch screen, or copy it out of the site\'s uploads folder, and then delete the site.',
            'WPBR Bulk Replace is holding %2$d files for %1$s: the only verified copies of documents that a failed replacement could not put back. Deleting the site would destroy them. Restore them from the batch screen, or copy them out of the site\'s uploads folder, and then delete the site.',
            count($held),
            'wpbr-bulk-replace'
        ),
        trim($old_site->domain . $old_site->path, '/'),
        count($held)
    ));
}

/** Sites whose rescue did not complete in this request: their uploads folder is not to be emptied. */
function wpbr_rescue_failed_sites($set = null) {
    static $failed = array();
    if ($set !== null) $failed[(int) $set] = true;
    return $failed;
}

add_action('wp_uninitialize_site', 'wpbr_rescue_protected_backups', 1, 1);

/**
 * Where a rescued original may be put: the MAIN site's backups folder, and only if that folder is proven private.
 *
 * Not a folder of this plugin's own invention under wp-content: that is served by the web server, and a
 * .htaccess or web.config in it protects nothing on nginx. The main site's backups folder is judged by the same
 * gate that decides whether any backup may be written (SAF-7: a probe that asks the web server, an
 * outside-the-document-root proof, or the deployer's attestation). If it passes, a rescued original is no more
 * exposed than any other backup; if it does not, there is nowhere safe to put the copy and the deletion's
 * folder is left alone.
 *
 * @param string[] $files The files about to be copied there; a test file of each one's type must have been refused.
 * @return array{dir:string,reason:string} dir is '' when there is no safe place; reason says why.
 */
function wpbr_rescue_directory(array $files = array()) {
    if (!is_multisite()) return array('dir' => '', 'reason' => 'not_multisite');
    switch_to_blog(get_main_site_id());
    try {
        $dir = wpbr_backups_dir();
        if (!wp_mkdir_p($dir)) return array('dir' => '', 'reason' => 'folder_not_writable');
        if (!wpbr_protect_dir($dir)) return array('dir' => '', 'reason' => 'deny_rules_not_written');
        $gate = wpbr_privacy_gate('backups', array('max_age' => 0, 'files' => $files));
        if (!$gate['allow']) return array('dir' => '', 'reason' => 'not_proven_private');
        return array('dir' => $dir, 'reason' => '');
    } finally {
        restore_current_blog();
    }
}

/**
 * A name for a rescued file that no other rescued file can have: the site, the full original path hashed, then
 * the file's own name. Two originals called doc.pdf from different folders stay two files; the same original
 * rescued twice lands on the same name and is verified rather than overwritten.
 */
function wpbr_rescue_destination($dir, $blog_id, $backup, $want, $sha256) {
    $stem = 'rescued-site-' . (int) $blog_id . '-' . substr(sha1((string) $backup), 0, 12) . '-';
    for ($i = 0; $i < 25; $i++) {
        $dest = $dir . '/' . $stem . ($i === 0 ? '' : 'n' . $i . '-') . basename($backup);
        if (!file_exists($dest)) return $dest;
        // Already there: acceptable only if it is exactly this file's bytes, never over something else.
        if (is_file($dest) && call_user_func($sha256, $dest) === $want) return $dest;
    }
    return '';
}

/**
 * Before core empties the uploads folder: copy the protected backups out, verified, marked, and listed.
 *
 * Any step that cannot be shown to have worked fails the whole rescue: what this run wrote is removed, the site
 * is recorded as not rescued, and core is pointed away from the uploads folder so it empties nothing.
 *
 * @param WP_Site $old_site
 */
function wpbr_rescue_protected_backups($old_site) {
    if (!is_object($old_site) || empty($old_site->blog_id)) return;
    $blog_id = (int) $old_site->blog_id;
    $held    = wpbr_site_backups_at_risk($blog_id);
    if (!$held) return;

    $target = wpbr_rescue_directory(array_keys($held));
    if ($target['dir'] === '') {
        wpbr_rescue_failed_sites($blog_id);
        return;
    }
    $dir = $target['dir'];

    $ops     = wpbr_fs_ops();
    $created = array();   // files and markers this run made, removed again if the rescue does not complete
    $fail    = static function () use (&$created, $blog_id) {
        foreach ($created as $path) {
            if (is_file($path)) @unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- A copy or marker this run made for a rescue that did not complete; the originals are untouched.
        }
        wpbr_rescue_failed_sites($blog_id);
    };

    foreach (array_keys($held) as $backup) {
        $want = call_user_func($ops['sha256'], $backup);
        if ($want === '') return $fail();
        $dest = wpbr_rescue_destination($dir, $blog_id, $backup, $want, $ops['sha256']);
        if ($dest === '') return $fail();
        if (!is_file($dest)) {
            $created[] = $dest;
            if (!@call_user_func($ops['copy'], $backup, $dest) || call_user_func($ops['sha256'], $dest) !== $want) {
                return $fail();
            }
        }
        // The marker goes with it, re-pointed at the file's new home, so it stays protected there. It must be on disk.
        $info = is_array($held[$backup]) ? $held[$backup] : array();
        $info['rescued_from_site'] = $blog_id;
        $info['rescued_from_path'] = $backup;
        $marker = wpbr_protection_sidecar_path($dest);
        $had    = is_file($marker);
        if (!$had) $created[] = $marker;
        if (!wpbr_protect_backup($dest, $info + array('sha256' => $want)) || !is_file($marker)) {
            return $fail();
        }
    }
    // The note lists everything protected in the folder, the main site's own included, not just this site's.
    if (!wpbr_write_protected_manifest($dir, array_keys(wpbr_protected_backups_in($dir)))) {
        return $fail();
    }
}

add_filter('wpmu_delete_blog_upload_dir', 'wpbr_keep_uploads_when_rescue_failed', 10, 2);
/**
 * If the rescue did not complete, point core at a folder that does not exist, so it empties nothing.
 */
function wpbr_keep_uploads_when_rescue_failed($basedir, $site_id) {
    $failed = wpbr_rescue_failed_sites();
    if (isset($failed[(int) $site_id])) {
        return WP_CONTENT_DIR . '/wpbr-nothing-to-delete-' . (int) $site_id;
    }
    return $basedir;
}

add_action('wp_uninitialize_site', 'wpbr_record_orphaned_private_location', 2, 1);
/**
 * A deleted site's private backups location is left in place; remember where it is.
 *
 * Deleting a site drops its tables and options, so the registry that said where its backups were goes with it, and nothing
 * would list the folder any more. A network-wide record names the folder and the site it belonged to, and a note beside the
 * files says the same. Nothing is moved or deleted: the folder is outside the site's uploads, so core does not touch it.
 *
 * @param WP_Site $old_site
 */
function wpbr_record_orphaned_private_location($old_site) {
    if (!is_object($old_site) || empty($old_site->blog_id)) return;
    $blog_id = (int) $old_site->blog_id;
    switch_to_blog($blog_id);
    try {
        $registry = wpbr_storage_registry();
        $active   = $registry['active'];
        if (!$active) return;
        $dir = wpbr_storage_norm($active['dir']);
        $address = trim($old_site->domain . $old_site->path, '/');
    } finally {
        restore_current_blog();
    }
    $orphans = get_site_option('wpbr_storage_orphaned', array());
    $orphans = is_array($orphans) ? $orphans : array();
    foreach ($orphans as $o) {
        if (is_array($o) && isset($o['dir']) && $o['dir'] === $dir) return;   // already recorded
    }
    $orphans[] = array('site_id' => $blog_id, 'address' => $address, 'dir' => $dir, 'root' => isset($active['root']) ? $active['root'] : '', 'deleted_at' => time());
    update_site_option('wpbr_storage_orphaned', $orphans);

    if (is_dir($dir) && wp_is_writable($dir)) {
        /* translators: 1: a site address, 2: its former site id. */
        $note = sprintf(__('The site %1$s (id %2$d) was deleted. These are the backups it kept. They have not been moved or deleted.', 'wpbr-bulk-replace'), $address, $blog_id) . "\n"
            . __('Each backup is a plain copy of a file the plugin replaced; a file ending in .wpbr-protected beside it records its sha256 and the live path it came from.', 'wpbr-bulk-replace') . "\n";
        @file_put_contents(rtrim($dir, '/') . '/SITE-DELETED-' . $blog_id . '.txt', $note);
    }
}
