<?php
/**
 * What the person sees about private storage (SAF-8).
 *
 * The gate (privacy-gate.php) decides; this says so. Each notice names what was found, what is paused
 * because of it, and the one thing to do. An exposed backups folder also offers the one action that
 * empties it: delete the backups now. That action goes through wpbr_delete_backup(), so a protected
 * original - the only good copy of a file that could not be put back - is never deleted by it, and the
 * notice says how many were kept and why.
 *
 * There is no "acknowledge" or "continue anyway" here, and none to add: a confirmed exposure has no override.
 */

if (!defined('ABSPATH')) exit;

add_action('admin_notices', 'wpbr_render_privacy_notices');
function wpbr_render_privacy_notices() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading which screen this is and a result count to display; nothing is changed by it.
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if (strpos($page, 'wpbr-') !== 0 || !current_user_can('manage_options')) return;

    // The result of "delete them now", shown once on the screen the person is returned to.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a count to display on the screen the person is returned to; nothing is changed by it.
    if (isset($_GET['wpbr_deleted'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a count to display on the screen the person is returned to; nothing is changed by it.
        $deleted = intval($_GET['wpbr_deleted']);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a count to display on the screen the person is returned to; nothing is changed by it.
        $kept = isset($_GET['wpbr_kept']) ? intval($_GET['wpbr_kept']) : 0;
        $text = sprintf(
            /* translators: %s is a number of backup files. */
            _n('%s backup was deleted from the exposed folder.', '%s backups were deleted from the exposed folder.', $deleted, 'wpbr-bulk-replace'),
            number_format_i18n($deleted)
        );
        if ($kept) {
            $text .= ' ' . sprintf(
                /* translators: %s is a number of backup files. */
                _n('%s was kept: it is the only verified copy of a file that could not be put back. Move it out of the web root by hand.', '%s were kept: each is the only verified copy of a file that could not be put back. Move them out of the web root by hand.', $kept, 'wpbr-bulk-replace'),
                number_format_i18n($kept)
            );
        }
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($text) . '</p></div>';
    }

    foreach (wpbr_exposure_purposes() as $which) {
        $verdict = wpbr_check_dir_exposure($which);
        $status  = isset($verdict['status']) ? $verdict['status'] : 'unknown';

        if ($status === 'exposed') {
            // The backups folder's cause and advice are the long-standing notice in wp-bulk-replace.php; this
            // adds what is paused because of it and the action. Staging had no notice, so this one is whole.
            if ($which === 'staging') {
                echo '<div class="notice notice-error"><p><strong>' . esc_html__('The staging folder can be read from the web.', 'wpbr-bulk-replace') . '</strong> '
                    . esc_html__('New uploads are paused until it is private.', 'wpbr-bulk-replace') . '</p></div>';
            } else {
                echo '<div class="notice notice-error"><p><strong>' . esc_html__('New replacements are paused.', 'wpbr-bulk-replace') . '</strong> '
                    . esc_html__('A backup cannot be made until the backups folder is private, and a file is not replaced without one.', 'wpbr-bulk-replace') . '</p>';
                wpbr_render_delete_exposed_backups_form();
                echo '</div>';
            }
        } elseif ($status === 'unknown' && $which === 'staging') {
            // The backups folder's warning is the long-standing one in wp-bulk-replace.php; staging had none.
            echo '<div class="notice notice-warning"><p><strong>' . esc_html__('Could not verify that the staging folder is private.', 'wpbr-bulk-replace') . '</strong> '
                . esc_html(isset($verdict['detail']) ? $verdict['detail'] : '') . ' '
                . esc_html__('New uploads are paused until it is shown to be private or the deployer attests to it in wp-config.php.', 'wpbr-bulk-replace') . '</p></div>';
        }
    }
}

/**
 * Every backup file in this site's backups folder.
 *
 * The folder, not the rows: a file whose row was deleted (a batch removed without "also delete backups")
 * is as readable from the web as any other. The files that keep the folder private, the note left by an
 * uninstall, the protection markers and a write in progress are not backups.
 *
 * @return string[] Absolute paths.
 */
function wpbr_backups_on_disk() {
    $dir = wpbr_backups_dir();
    $out = array();
    foreach ((array) glob(rtrim($dir, '/') . '/*') as $path) {
        $name = basename($path);
        if (!is_file($path) || is_link($path)) continue;
        if (in_array($name, array('index.php', '.htaccess', 'web.config', WPBR_PROTECTED_MANIFEST), true)) continue;
        if (substr($name, -strlen(WPBR_PROTECTED_SUFFIX)) === WPBR_PROTECTED_SUFFIX || false !== strpos($name, '.wpbr-tmp-')) continue;
        $out[] = $path;
    }
    return $out;
}

function wpbr_render_delete_exposed_backups_form() {
    $files = wpbr_backups_on_disk();
    if (!$files) return;
    $protected = 0;
    foreach ($files as $path) {
        if (wpbr_backup_is_protected($path)) $protected++;
    }
    $removable = count($files) - $protected;
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php?action=wpbr_delete_exposed_backups')) . '" style="margin:0 0 8px;">';
    wp_nonce_field('wpbr_delete_exposed_backups');
    echo '<p>' . esc_html(sprintf(
        /* translators: %s is a number of backup files. */
        _n('%s backup is in it and could be downloaded by anyone who guesses its name.', '%s backups are in it and could be downloaded by anyone who guesses their names.', count($files), 'wpbr-bulk-replace'),
        number_format_i18n(count($files))
    )) . '</p>';
    if ($removable) {
        echo '<p><button type="submit" class="button button-primary">' . esc_html(sprintf(
            /* translators: %s is a number of backup files. */
            _n('Delete %s backup now', 'Delete %s backups now', $removable, 'wpbr-bulk-replace'),
            number_format_i18n($removable)
        )) . '</button> ' . esc_html__('The rows they belong to can then no longer be rolled back.', 'wpbr-bulk-replace') . '</p>';
    }
    if ($protected) {
        echo '<p>' . esc_html(sprintf(
            /* translators: %s is a number of backup files. */
            _n('%s is the only verified copy of a file that could not be put back, so it will not be deleted. Move it out of the web root by hand.', '%s are the only verified copies of files that could not be put back, so they will not be deleted. Move them out of the web root by hand.', $protected, 'wpbr-bulk-replace'),
            number_format_i18n($protected)
        )) . '</p>';
    }
    echo '</form>';
}

add_action('admin_post_wpbr_delete_exposed_backups', 'wpbr_handle_delete_exposed_backups');
function wpbr_handle_delete_exposed_backups() {
    check_admin_referer('wpbr_delete_exposed_backups');
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'wpbr-bulk-replace'), '', array('response' => 403));
    }
    $deleted = 0;
    $kept    = 0;
    // Only while the folder is, now, measurably exposed: this is the remedy for that, not a way to clear backups.
    $verdict = wpbr_check_dir_exposure('backups', true);
    if (isset($verdict['status']) && $verdict['status'] === 'exposed') {
        foreach (wpbr_backups_on_disk() as $path) {
            $result = wpbr_delete_backup($path);
            if ($result['deleted']) {
                $deleted++;
            } elseif ($result['reason'] === 'protected') {
                $kept++;
            }
        }
    }
    wp_safe_redirect(add_query_arg(array('wpbr_deleted' => $deleted, 'wpbr_kept' => $kept), admin_url('admin.php?page=wpbr-batches')));
    exit;
}
