<?php
/**
 * Uninstall handler.
 *
 * Runs only when the plugin is deleted, and only removes data when the site
 * has explicitly opted in. The default is to keep everything: batch history is
 * an audit trail of files replaced on a live site, and deleting a plugin is
 * not a statement about wanting that history destroyed.
 *
 * Deletion is an allowlist built from includes/data-inventory.php. Nothing
 * outside that inventory is touched, so Media Library attachments, replacement
 * files and post meta survive regardless of the setting.
 *
 * Directory removal narrows that further: only folders inside wp-content are
 * removed. A staging or backups folder pinned elsewhere by WPBR_STAGING_DIR or
 * WPBR_BACKUPS_DIR is left intact and has to be cleared by hand. The settings
 * screen says so before the option can be switched on.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) exit;

// Both editions keep their data in the same place. While WP Bulk Replace is
// installed, or its code has already run in this request, that data is still
// its data: leave all of it, and leave the shared code unloaded, since the two
// cannot be declared side by side.
require_once plugin_dir_path(__FILE__) . 'includes/edition-guard.php';
if (wpbrdir_independent_installed() !== '' || defined('WPBR_PLUGIN_DIR') || function_exists('wpbr_owned_options')) {
    return;
}

define('WPBRDIR_UNINSTALL_FILE', __FILE__);
require plugin_dir_path(__FILE__) . 'includes/edition-uninstall.php';
