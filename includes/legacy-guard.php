<?php
/**
 * Refuse to initialize beside the legacy Bulk Attachment Manager plugin.
 *
 * WordPress identifies a plugin by its directory and bootstrap filename, so
 * after the rename to wp-bulk-replace/ the two are different plugins and can
 * both be active at once.
 *
 * The original reason for this guard was redeclaration: both plugins used the
 * bam_ prefix, so whichever loaded second fatalled. That is no longer true -
 * after Slice 2a there is not one function name in common between the two, as
 * LegacyGuardTest asserts. The guard stays for a stronger reason.
 *
 * WP Bulk Replace migrates the six database tables from wp_bam_* to wp_wpbr_*
 * on first run. Once it has, the legacy plugin is querying tables that no
 * longer exist, and its own upgrade check would answer that by recreating
 * empty ones - leaving two divergent sets of batch data on the same site, one
 * of them silently detached from the files on disk. Both plugins also write
 * the same staging and backups folders under different naming conventions.
 *
 * So this is not a load-order safety net any more, it is a refusal to run a
 * migration while the thing being migrated away from is still live.
 *
 * Checking `defined('BAM_PLUGIN_DIR')` alone is not enough: it only detects
 * the legacy plugin when it happens to load first. WordPress loads plugins in
 * the order they appear in the active_plugins option, which is insertion
 * order, not alphabetical - so the reverse order is entirely possible. The
 * active plugin list is therefore consulted directly rather than inferred
 * from load order.
 */

if (!defined('ABSPATH')) exit;

/** The bootstrap filename the legacy plugin has always used. */
define('WPBR_LEGACY_BOOTSTRAP', 'bulk-attachment-manager.php');

/** Its conventional install path, for the common case. */
define('WPBR_LEGACY_PLUGIN', 'bulk-attachment-manager/' . WPBR_LEGACY_BOOTSTRAP);

/**
 * Is the legacy Bulk Attachment Manager plugin active right now?
 *
 * Deliberately reads the active_plugins option rather than calling
 * is_plugin_active(), which lives in wp-admin/includes/plugin.php and is not
 * loaded on front-end requests. A guard that only works in wp-admin is not a
 * guard against a fatal.
 *
 * @param bool|null $already_loaded Injectable for tests. Null means detect it
 *                                  from the constant the legacy plugin sets.
 * @return bool
 */
function wpbr_legacy_bam_is_active($already_loaded = null) {
    if ($already_loaded === null) {
        $already_loaded = defined('BAM_PLUGIN_DIR');
    }
    // Cheapest case: it loaded before us in this same request.
    if ($already_loaded) {
        return true;
    }

    foreach ((array) get_option('active_plugins', array()) as $plugin) {
        if (wpbr_is_legacy_plugin_path($plugin)) {
            return true;
        }
    }

    // Network activation is out of scope for 1.0, but a fatal is not something
    // to leave reachable just because the configuration is unsupported.
    if (function_exists('is_multisite') && is_multisite()) {
        $network = get_site_option('active_sitewide_plugins', array());
        foreach (array_keys((array) $network) as $plugin) {
            if (wpbr_is_legacy_plugin_path($plugin)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Does this active-plugin entry refer to the legacy plugin?
 *
 * Matches the conventional path, and also any entry whose bootstrap filename
 * matches - the containing directory can be renamed at install time, and the
 * consequence of missing it is a fatal rather than a cosmetic problem.
 *
 * Compares whole path segments, never substrings, so a hypothetical
 * "bulk-attachment-manager-pro" is not mistaken for the legacy plugin.
 *
 * @param string $plugin Path relative to the plugins directory.
 * @return bool
 */
function wpbr_is_legacy_plugin_path($plugin) {
    $plugin = trim((string) $plugin);
    if ($plugin === '') return false;

    $plugin = str_replace('\\', '/', $plugin);
    if ($plugin === WPBR_LEGACY_PLUGIN) return true;

    return basename($plugin) === WPBR_LEGACY_BOOTSTRAP;
}

/**
 * Tell the administrator what to do about it.
 *
 * Registered instead of loading the plugin, so it must not depend on anything
 * the plugin would otherwise have set up.
 */
function wpbr_register_legacy_conflict_notice() {
    add_action('admin_notices', function () {
        if (!current_user_can('activate_plugins')) return;

        // One sentence per idea, translated whole. Assembling this from six
        // fragments gave a translator clauses without a sentence to put them
        // in, and word order is not the same in every language.
        echo '<div class="notice notice-error"><p>'
            . wp_kses_post(__('<strong>WPBR Bulk Replace is not running.</strong> The older <em>Bulk Attachment Manager</em> plugin is still active, and the two cannot run on the same site at once: WPBR Bulk Replace moves the shared database tables to new names on first run, which would leave the older plugin reading tables that are no longer there.', 'wpbr-bulk-replace'))
            . ' '
            . esc_html__('Deactivate and delete Bulk Attachment Manager, then reload this page.', 'wpbr-bulk-replace')
            . ' '
            . wp_kses_post(__('<strong>Your batches, history, backups and settings live in the database and are not affected.</strong> WPBR Bulk Replace picks them up automatically once it can start.', 'wpbr-bulk-replace'))
            . '</p></div>';
    });
}
