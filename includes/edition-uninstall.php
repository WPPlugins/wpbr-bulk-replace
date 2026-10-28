<?php
/**
 * The uninstaller, included by uninstall.php once it has established that the
 * data is this edition's alone. It is WP Bulk Replace's own uninstaller;
 * WPBRDIR_UNINSTALL_FILE stands for uninstall.php.
 */

if (!defined('ABSPATH')) exit;
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

// paths.php supplies the directory helpers and the setting accessor they use;
// it declares functions only, so loading it here has no side effects.
require_once plugin_dir_path(WPBRDIR_UNINSTALL_FILE) . 'includes/paths.php';
require_once plugin_dir_path(WPBRDIR_UNINSTALL_FILE) . 'includes/data-inventory.php';
// Functions only. The backups a failed restore left as the only good copy of a file are kept below.
require_once plugin_dir_path(WPBRDIR_UNINSTALL_FILE) . 'includes/backup-protection.php';
// Functions only. A row whose write was recorded as intended and never concluded holds its backup like a row waiting for attention.
require_once plugin_dir_path(WPBRDIR_UNINSTALL_FILE) . 'includes/storage-intent.php';
// Functions only. The roots that ever held backups: old ones are cleaned like the current one, a private one is never touched.
require_once plugin_dir_path(WPBRDIR_UNINSTALL_FILE) . 'includes/private-storage.php';

$wpbr_settings = get_option('wpbr_settings', array());
$wpbr_delete   = is_array($wpbr_settings) && !empty($wpbr_settings['delete_data_on_uninstall']);

if (!$wpbr_delete) {
    return; // Opted out, which is the default. Leave every byte in place.
}

/**
 * The backups the database held as waiting for attention when uninstall began.
 *
 * Set once, before the tables are dropped; read by the sweep afterwards.
 *
 * @param array<string,object>|null $set Pass the set to remember it; nothing to read it back.
 * @return array<string,object>
 */
function wpbr_uninstall_held($set = null) {
    static $held = array();
    if ($set !== null) $held = $set;
    return $held;
}

/**
 * The filesystem WordPress itself would use to remove a directory.
 *
 * delete_plugins() has already set one up when the person deleted the plugin
 * from the Plugins screen; WP-CLI and anything else that includes this file
 * directly has not. Initialized with no credentials, so it can never prompt:
 * where WordPress cannot write without asking, this returns null and the
 * emptied folders are left for the person to remove.
 */
function wpbr_uninstall_filesystem() {
    global $wp_filesystem;
    if (empty($wp_filesystem)) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
    }
    return empty($wp_filesystem) ? null : $wp_filesystem;
}

/**
 * Remove a plugin-owned directory and its contents.
 *
 * The decision of what may be removed is wpbr_dir_is_removable_on_uninstall()
 * in paths.php: strictly inside wp-content, and nothing else. A corrupted
 * setting cannot turn uninstall into a recursive delete of an arbitrary path,
 * and neither can a WPBR_STAGING_DIR or WPBR_BACKUPS_DIR constant pointing
 * outside wp-content - those folders are used during normal operation and left
 * standing here. Symlinks are unlinked, never followed.
 *
 * The walk is ours rather than WP_Filesystem::delete( $dir, true ), because
 * that recursion asks is_dir() of every entry and so follows a symlink into
 * whatever it points at. Each file is removed with wp_delete_file(), each
 * emptied directory (never a recursive delete) with the filesystem above.
 */
function wpbr_uninstall_rmdir($dir) {
    if (!wpbr_dir_is_removable_on_uninstall($dir)) return;

    $real = rtrim(str_replace('\\', '/', realpath($dir)), '/');
    $fs   = wpbr_uninstall_filesystem();

    // A sweep, not a wipe: every protected backup and its marker is kept, and so are the files that
    // stop the web serving them (.htaccess, index.php, web.config) - removing those would publish
    // the very file being protected. Delete-all-data is allowed to be incomplete; it is never allowed
    // to destroy the only verified original.
    //
    // TWO RECORDS, EITHER ONE KEEPS A FILE. The marker beside a backup, and the database row that says it
    // needs attention. The row is read before the tables are dropped (wpbr_uninstall_held()) and is
    // trusted on its own: a marker that could not be written must not turn "the only good copy" into
    // "an ordinary backup" at the moment the tables disappear.
    $keep_backups = array();
    foreach (array_keys(wpbr_protected_backups_in($real)) as $backup) {
        $keep_backups[wpbr_normalise_path($backup)] = true;
    }
    foreach (array_keys(wpbr_uninstall_held()) as $backup) {
        if (strpos($backup, $real . '/') === 0) {
            $keep_backups[$backup] = true;
        }
    }
    $keep_backups = array_keys($keep_backups);
    $kept = array();
    foreach ($keep_backups as $backup) {
        $kept[] = $backup;
        $kept[] = wpbr_protection_sidecar_path($backup);
    }
    if ($kept) {
        foreach (array('.htaccess', 'index.php', 'web.config') as $guard) {
            $kept[] = $real . '/' . $guard;
        }
        wpbr_write_protected_manifest($real, array_filter($keep_backups, 'is_file'));
        $kept[] = $real . '/' . WPBR_PROTECTED_MANIFEST;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if (in_array(str_replace('\\', '/', $item->getPathname()), $kept, true)) {
            continue;
        }
        if ($item->isLink() || $item->isFile()) {
            wp_delete_file($item->getPathname());
        } elseif ($item->isDir() && $fs) {
            $fs->rmdir($item->getPathname(), false);
        }
    }
    if ($fs && !$kept) {
        $fs->rmdir($real, false);
    }
}

// Directories first: they are resolved from settings, which the options pass
// below is about to delete. Any of them that sits outside wp-content - a
// folder pinned by wp-config.php - is left exactly as it is.
// Before the tables go: what the database says is held is read once and remembered, then a marker is
// attempted for each. The marker is a convenience for whoever finds the folder; the remembered set is
// what the sweep obeys, so a marker that fails to write cannot cost anyone their only original.
wpbr_uninstall_held(wpbr_db_held_backups());
wpbr_ensure_protection_markers();

foreach (wpbr_owned_directories() as $wpbr_dir) {
    wpbr_uninstall_rmdir($wpbr_dir);
}

// The plugin's own public folder for the exposure control (<uploads>/<plugin folder name>/, named by the basename WordPress passes in WP_UNINSTALL_PLUGIN): empty between checks. Only that
// exact folder, never through a link, and only what is in it is the plugin's own control files.
$wpbr_slug    = preg_replace('/[^a-z0-9_\-]/', '', strtolower(dirname((string) WP_UNINSTALL_PLUGIN)));
$wpbr_control = rtrim(str_replace('\\', '/', (string) wp_upload_dir()['basedir']), '/') . '/' . $wpbr_slug;
if ($wpbr_slug !== '' && is_dir($wpbr_control) && !is_link($wpbr_control)) {
    foreach ((array) glob($wpbr_control . '/wpbr-control-*') as $wpbr_left) {
        if (is_file($wpbr_left) && !is_link($wpbr_left)) wp_delete_file($wpbr_left);
    }
    $wpbr_fs = wpbr_uninstall_filesystem();
    if ($wpbr_fs && !glob($wpbr_control . '/*')) $wpbr_fs->rmdir($wpbr_control, false);
}

global $wpdb;

// The four tables wpbr_owned_tables() names, in one fixed statement. Fixed
// because the inventory is fixed: this is not a list that can grow from
// anything a site or a request supplies. tests/UninstallManifestTest.php fails
// if this statement and the inventory ever disagree.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own tables is the point of uninstalling; there is no API for it, and nothing is read, so nothing is cached.
$wpdb->query("DROP TABLE IF EXISTS `{$wpdb->prefix}wpbr_batches`, `{$wpdb->prefix}wpbr_batch_items`, `{$wpdb->prefix}wpbr_import_log`, `{$wpdb->prefix}wpbr_log`");

foreach (wpbr_owned_transients() as $wpbr_transient) {
    delete_transient($wpbr_transient);
}

foreach (wpbr_owned_options() as $wpbr_option) {
    delete_option($wpbr_option);
}

// The one key, from every user: delete_metadata() with $delete_all removes
// that meta key wherever it is stored, and touches no other user data.
foreach (wpbr_owned_user_meta() as $wpbr_meta_key) {
    delete_metadata('user', 0, $wpbr_meta_key, '', true);
}
