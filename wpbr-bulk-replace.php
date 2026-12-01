<?php
/**
 * Plugin Name:       WPBR Bulk Replace
 * Plugin URI:        https://wpbulkreplace.com/
 * Description:       The WordPress.org edition of WP Bulk Replace: match files to your posts, review every pairing, then back up and replace attachments in bulk.
 * Version:           1.4.3
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Bohdan Smaha
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wpbr-bulk-replace
 * Domain Path:       /languages
 *
 * WPBR Bulk Replace is the WordPress.org edition of WP Bulk Replace, built from
 * the same source. It updates through WordPress.org; the two editions share
 * their data, so a site can move from one to the other without losing anything.
 */

if (!defined('ABSPATH')) exit;

/*
 * WPBR Bulk Replace and WP Bulk Replace are two editions of one plugin and share
 * their code and their data. includes/edition-guard.php decides whether this
 * edition loads in this request. Nothing is declared in this file, because PHP
 * declares a file's functions before running it: everything else is in
 * includes/edition-bootstrap.php, included only once the guard allows it.
 */
require_once plugin_dir_path(__FILE__) . 'includes/edition-guard.php';

if (wpbrdir_stands_aside(__FILE__)) {
    return;
}

define('WPBRDIR_PLUGIN_FILE', __FILE__);
require_once plugin_dir_path(__FILE__) . 'includes/edition-bootstrap.php';
