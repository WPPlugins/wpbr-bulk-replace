<?php
if (!defined('ABSPATH')) exit;

/**
 * Getting one site of a Multisite network ready, wherever the request started.
 *
 * Activation runs once, on the site that pressed the button, and a network
 * activation presses it once for the whole network. Every other site therefore
 * has no tables and no schema version until somebody opens ITS admin, where
 * admin_init creates them. A coordinator that reaches a subsite with
 * switch_to_blog() never takes that path, so it calls this first.
 *
 * It does exactly what opening the site's own admin does, in the same order
 * (legacy data first, tables second), and nothing more. Idempotent: on a site
 * that is ready it reads two options and returns. It is deliberately NOT run for
 * every site on activation - a network can have thousands and an activation
 * request must not visit them.
 *
 * @return bool True when the current site's tables answer afterwards.
 */
function wpbr_prepare_current_site() {
    wpbr_maybe_migrate_legacy();
    wpbr_maybe_upgrade_db();
    return get_option('wpbr_db_version') === WPBR_DB_VERSION;
}

/**
 * Whether this plugin is active for the whole network.
 */
function wpbr_is_network_active() {
    if (!is_multisite()) return false;
    if (!function_exists('is_plugin_active_for_network')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    return is_plugin_active_for_network(plugin_basename(WPBRDIR_PLUGIN_FILE));
}

/**
 * A site created after a network activation starts ready.
 *
 * Only when the plugin really is network-active: on a per-site activation the
 * new site has not chosen this plugin and gets nothing. One site, one request;
 * never a loop over the network.
 *
 * @param WP_Site $new_site The site that was just created.
 */
function wpbr_initialize_new_site($new_site) {
    if (!wpbr_is_network_active()) return;
    switch_to_blog((int) $new_site->blog_id);
    try {
        wpbr_prepare_current_site();
    } finally {
        restore_current_blog();
    }
}
add_action('wp_initialize_site', 'wpbr_initialize_new_site', 900);
