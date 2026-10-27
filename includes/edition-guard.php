<?php
/**
 * One plugin, two distributions: keep them from running on top of each other.
 *
 * WPBR Bulk Replace is the WordPress.org edition of WP Bulk Replace. Both are
 * built from the same source, so they declare the same wpbr_* functions and
 * keep their data in the same place: the wpbr_* tables, the wpbr_* options and
 * the staging and backups folders. That sharing is deliberate - it is what lets
 * a site move from one edition to the other without losing a batch, a backup
 * or a setting - but it means the two can never both be loaded in one request.
 * If they were, the second to load would stop with "Cannot redeclare".
 *
 * WordPress sorts the active plugin list, so wp-bulk-replace/ loads before
 * wpbr-bulk-replace/ whenever both are active. That order is safe: this file
 * is the only code in this edition that runs before the shared code is
 * declared, it recognises an independent edition that is active or already
 * loaded, and it decides one of three things:
 *
 *   paused  The independent edition is active (or its code is already loaded).
 *           This edition declares nothing, says so on the admin screens, and
 *           refuses to be activated on top of it.
 *   yield   This request is about to load the independent edition's code -
 *           activating it, or deleting it, which runs its uninstall.php. This
 *           edition declares nothing for this one request so that code can
 *           load. Activation is then refused with an explanation, and a
 *           deletion keeps the shared data, which this edition is still using.
 *   run     Neither. The shared code loads normally, and the Plugins screen
 *           explains how the two editions relate.
 *
 * Nothing here deactivates, deletes or edits the other edition, and nothing
 * here writes to the shared data. Every function uses the wpbrdir_ prefix, which
 * the shared code never uses, so this file can load beside either edition.
 *
 * This file ships only in the WordPress.org package; bin/build-directory.sh
 * adds it. The independent edition has no equivalent and needs none: this
 * edition always checks for it first and stands aside, whichever of the two
 * WordPress loads first, so the independent edition never has to.
 */

if (!defined('ABSPATH')) exit;

/** The independent edition's bootstrap filename, which its folder name may not match. */
define('WPBRDIR_INDEPENDENT_BOOTSTRAP', 'wp-bulk-replace.php');

/** Its conventional path, used when a message has to name it. */
define('WPBRDIR_INDEPENDENT_PLUGIN', 'wp-bulk-replace/wp-bulk-replace.php');

/**
 * Does an active-plugin entry or a plugin argument refer to the independent edition?
 *
 * Compares the bootstrap filename as a whole path segment, so a renamed folder
 * still counts and "wp-bulk-replace-pro.php" does not. A bare "wp-bulk-replace"
 * is how WP-CLI names it.
 *
 * @param string $plugin A path relative to the plugins folder, or a WP-CLI slug.
 * @return bool
 */
function wpbrdir_is_independent_path($plugin) {
    $plugin = str_replace('\\', '/', trim((string) $plugin));
    if ($plugin === '') return false;
    return $plugin === 'wp-bulk-replace' || basename($plugin) === WPBRDIR_INDEPENDENT_BOOTSTRAP;
}

/**
 * Is the independent edition active, or is the shared code already loaded?
 *
 * Reads the active plugin lists rather than calling is_plugin_active(), which is
 * not loaded on the front end. A guard that only works in wp-admin is not a
 * guard against a fatal error.
 *
 * @return bool
 */
function wpbrdir_independent_is_active() {
    if (defined('WPBR_PLUGIN_DIR')) {
        return true;
    }
    foreach ((array) get_option('active_plugins', array()) as $plugin) {
        if (wpbrdir_is_independent_path($plugin)) return true;
    }
    if (is_multisite()) {
        foreach (array_keys((array) get_site_option('active_sitewide_plugins', array())) as $plugin) {
            if (wpbrdir_is_independent_path($plugin)) return true;
        }
    }
    return false;
}

/**
 * The independent edition's bootstrap, relative to the plugins folder, if it is installed.
 *
 * A directory listing rather than get_plugins(): this is asked from uninstall
 * and from the plugin bootstrap, where the admin plugin API is not loaded.
 *
 * @return string Empty when it is not installed.
 */
function wpbrdir_independent_installed() {
    $found = glob(trailingslashit(WP_PLUGIN_DIR) . '*/' . WPBRDIR_INDEPENDENT_BOOTSTRAP);
    if (!$found) return '';
    sort($found);
    return basename(dirname($found[0])) . '/' . WPBRDIR_INDEPENDENT_BOOTSTRAP;
}

/**
 * Is this request about to load the independent edition's code?
 *
 * Activating a plugin includes its bootstrap; deleting one includes its
 * uninstall.php. With this edition loaded, either would stop on the first
 * function the two editions share. Only the request is read: nothing is acted
 * on here, and the action itself is still checked by WordPress (its nonce, the
 * user's capability) exactly as it would be without this edition.
 *
 * @return string 'activate', 'delete', or '' for anything else.
 */
function wpbrdir_request_targets_independent() {
    // phpcs:disable WordPress.Security.NonceVerification -- Read-only: decides whether this edition stands aside for one request. WordPress verifies the nonce for the action itself.
    if (defined('WP_CLI') && WP_CLI) {
        $args = isset($GLOBALS['argv']) ? array_values((array) $GLOBALS['argv']) : array();
        $at   = array_search('plugin', $args, true);
        if ($at === false || !isset($args[$at + 1])) return '';
        $verb = (string) $args[$at + 1];
        $kind = in_array($verb, array('activate', 'toggle'), true) ? 'activate'
            : (in_array($verb, array('delete', 'uninstall'), true) ? 'delete' : '');
        if ($kind === '') return '';
        foreach (array_slice($args, $at + 2) as $arg) {
            if (wpbrdir_is_independent_path($arg)) return $kind;
        }
        return '';
    }

    if (!is_admin()) return '';

    if (wp_doing_ajax()) {
        $action = isset($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        $plugin = isset($_POST['plugin']) ? sanitize_text_field(wp_unslash($_POST['plugin'])) : '';
        return ($action === 'delete-plugin' && wpbrdir_is_independent_path($plugin)) ? 'delete' : '';
    }

    global $pagenow;
    if ($pagenow !== 'plugins.php') return '';

    $action = '';
    foreach (array('action', 'action2') as $field) {
        if (isset($_REQUEST[$field]) && $_REQUEST[$field] !== '-1') {
            $action = sanitize_key(wp_unslash($_REQUEST[$field]));
            break;
        }
    }
    if (in_array($action, array('activate', 'error_scrape'), true)) {
        $plugin = isset($_REQUEST['plugin']) ? sanitize_text_field(wp_unslash($_REQUEST['plugin'])) : '';
        return wpbrdir_is_independent_path($plugin) ? 'activate' : '';
    }
    if (in_array($action, array('activate-selected', 'delete-selected'), true)) {
        $checked = isset($_REQUEST['checked']) ? array_map('sanitize_text_field', (array) wp_unslash($_REQUEST['checked'])) : array();
        foreach ($checked as $plugin) {
            if (wpbrdir_is_independent_path($plugin)) {
                return $action === 'activate-selected' ? 'activate' : 'delete';
            }
        }
    }
    return '';
    // phpcs:enable
}

/**
 * Decide, before any shared code is declared, whether this edition loads.
 *
 * @param string $bootstrap This edition's main plugin file.
 * @return bool True when this edition must not declare anything in this request.
 */
function wpbrdir_stands_aside($bootstrap) {
    if (wpbrdir_independent_is_active()) {
        wpbrdir_pause($bootstrap);
        return true;
    }
    $target = wpbrdir_request_targets_independent();
    if ($target !== '') {
        wpbrdir_yield($target);
        return true;
    }
    wpbrdir_own_plugin(plugin_basename($bootstrap));
    add_action('admin_init', 'wpbrdir_register_plugins_screen_notes');
    add_action('pre_uninstall_plugin', 'wpbrdir_refuse_unsafe_uninstall');
    return false;
}

/**
 * The independent edition is running: say so, and refuse to be activated on top of it.
 *
 * @param string $bootstrap This edition's main plugin file.
 */
function wpbrdir_pause($bootstrap) {
    register_activation_hook($bootstrap, 'wpbrdir_refuse_own_activation');
    add_action('admin_notices', 'wpbrdir_paused_notice');
    add_action('network_admin_notices', 'wpbrdir_paused_notice');
}

/** Activating this edition while the independent one runs would load the shared code twice. */
function wpbrdir_refuse_own_activation() {
    wp_die(
        wp_kses_post(__('<strong>WPBR Bulk Replace was not activated.</strong> WP Bulk Replace is active on this site. They are two editions of the same plugin and share the same batches, backups and settings, so only one can be active at a time.', 'wpbr-bulk-replace'))
        . '</p><p>'
        . esc_html__('To switch, deactivate WP Bulk Replace, then activate WPBR Bulk Replace. Nothing is lost: WPBR Bulk Replace picks up your existing batches, backups and settings.', 'wpbr-bulk-replace'),
        esc_html__('WPBR Bulk Replace was not activated', 'wpbr-bulk-replace'),
        array('back_link' => true, 'response' => 409)
    );
}

/** Shown while both are active, which WordPress only allows through a direct database edit or network activation. */
function wpbrdir_paused_notice() {
    if (!current_user_can('activate_plugins')) return;
    echo '<div class="notice notice-warning"><p>'
        . wp_kses_post(__('<strong>WPBR Bulk Replace is paused.</strong> WP Bulk Replace is also active. They are two editions of the same plugin and share the same batches, backups and settings, so only one runs at a time, and WP Bulk Replace is the one running now.', 'wpbr-bulk-replace'))
        . ' '
        . esc_html__('Deactivate whichever edition you do not want to keep using. Nothing is lost either way.', 'wpbr-bulk-replace')
        . '</p></div>';
}

/**
 * Stand aside for one request that loads the independent edition's code.
 *
 * @param string $target 'activate' or 'delete'.
 */
function wpbrdir_yield($target) {
    if ($target === 'activate') {
        add_action('activate_plugin', 'wpbrdir_refuse_independent_activation', 0);
        return;
    }
    // Its uninstall.php reads the shared settings to decide whether to delete the
    // shared data. This edition is active and still using that data, so for this
    // one request the answer is "keep it". The stored setting is not changed.
    add_filter('option_wpbr_settings', 'wpbrdir_keep_shared_data');
    add_filter('default_option_wpbr_settings', 'wpbrdir_keep_shared_data');
}

/**
 * Refuse to activate the independent edition while this one is active.
 *
 * @param string $plugin The plugin being activated.
 */
function wpbrdir_refuse_independent_activation($plugin) {
    if (!wpbrdir_is_independent_path($plugin)) return;
    wp_die(
        wp_kses_post(__('<strong>WP Bulk Replace was not activated.</strong> WPBR Bulk Replace is active on this site. They are two editions of the same plugin and share the same batches, backups and settings, so only one can be active at a time.', 'wpbr-bulk-replace'))
        . '</p><p>'
        . esc_html__('To switch, deactivate WPBR Bulk Replace, then activate WP Bulk Replace. Nothing is lost: both editions use the same data.', 'wpbr-bulk-replace'),
        esc_html__('WP Bulk Replace was not activated', 'wpbr-bulk-replace'),
        array('back_link' => true, 'response' => 409)
    );
}

/**
 * The shared settings, as the independent edition's uninstaller sees them while this edition is active.
 *
 * @param mixed $settings The stored settings.
 * @return mixed
 */
function wpbrdir_keep_shared_data($settings) {
    if (is_array($settings)) {
        $settings['delete_data_on_uninstall'] = 0;
    }
    return $settings;
}

/**
 * A deletion of the independent edition that the request check did not see.
 *
 * Its uninstall.php would stop on the first shared function, part way through
 * WordPress's deletion. Refusing first, with a reason, is the better failure.
 *
 * @param string $plugin The plugin being uninstalled.
 */
function wpbrdir_refuse_unsafe_uninstall($plugin) {
    if (!wpbrdir_is_independent_path($plugin)) return;
    $message = __('WP Bulk Replace cannot be deleted from here while WPBR Bulk Replace is active, because both editions run the same code. Delete it from the Plugins screen, or deactivate WPBR Bulk Replace first. Your batches, backups and settings are kept.', 'wpbr-bulk-replace');
    if (wp_doing_ajax()) {
        wp_send_json_error(array('errorMessage' => $message));
    }
    wp_die(esc_html($message), esc_html__('WP Bulk Replace was not deleted', 'wpbr-bulk-replace'), array('back_link' => true, 'response' => 409));
}

/**
 * This edition's own entry in the plugin list, e.g. wpbr-bulk-replace/wpbr-bulk-replace.php.
 *
 * @param string|null $set Recorded once by wpbrdir_stands_aside().
 * @return string
 */
function wpbrdir_own_plugin($set = null) {
    static $own = '';
    if ($set !== null) $own = (string) $set;
    return $own;
}

/** Is "Delete all data when the plugin is deleted" switched on? Read only. */
function wpbrdir_delete_data_is_on() {
    $settings = get_option('wpbr_settings', array());
    return is_array($settings) && !empty($settings['delete_data_on_uninstall']);
}

/** Explain, on both editions' Plugins rows, how the two relate and what deleting does. */
function wpbrdir_register_plugins_screen_notes() {
    $installed = wpbrdir_independent_installed();
    if ($installed === '') return;
    add_action('after_plugin_row_' . $installed, 'wpbrdir_independent_row_note', 10, 0);
    if (wpbrdir_own_plugin() !== '' && wpbrdir_delete_data_is_on()) {
        add_action('after_plugin_row_' . wpbrdir_own_plugin(), 'wpbrdir_own_row_warning', 10, 0);
    }
}

/** One row of notice under a plugin, the way core shows an update under one. */
function wpbrdir_row_notice($type, $text) {
    if (!current_user_can('activate_plugins')) return;
    $columns = (int) (function_exists('get_column_count') ? get_column_count() : 4);
    echo '<tr class="plugin-update-tr active"><td colspan="' . esc_attr((string) max(1, $columns)) . '" class="plugin-update colspanchange">'
        . '<div class="notice inline notice-' . esc_attr($type) . ' notice-alt"><p>' . esc_html($text) . '</p></div></td></tr>';
}

/** Under the independent edition. */
function wpbrdir_independent_row_note() {
    $note = __('This is the independently distributed edition of WPBR Bulk Replace, which is active. They share the same batches, backups and settings, so only one can be active at a time. Deleting this edition while WPBR Bulk Replace is active keeps that data.', 'wpbr-bulk-replace');
    if (wpbrdir_delete_data_is_on()) {
        $note .= ' ' . __('"Delete all data when the plugin is deleted" is on: if WPBR Bulk Replace is deactivated first, deleting this edition deletes the shared data.', 'wpbr-bulk-replace');
    }
    wpbrdir_row_notice(wpbrdir_delete_data_is_on() ? 'warning' : 'info', $note);
}

/**
 * Under this edition, when deactivating it would leave the shared data unprotected.
 *
 * WP Bulk Replace's uninstaller honours "delete all data" and knows nothing of
 * this edition. While this edition is active it keeps that data; once it is
 * deactivated none of its code runs, so nothing can. This is the moment to say so.
 */
function wpbrdir_own_row_warning() {
    wpbrdir_row_notice('warning', __('"Delete all data when the plugin is deleted" is on, and WP Bulk Replace is installed. If you deactivate WPBR Bulk Replace and then delete WP Bulk Replace, the batches, backups and settings both editions share are deleted. To keep them, delete WP Bulk Replace while WPBR Bulk Replace is active, or switch that setting off first.', 'wpbr-bulk-replace'));
}
