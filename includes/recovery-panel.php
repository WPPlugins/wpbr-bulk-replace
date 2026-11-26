<?php
/**
 * The way to Retry restore from the batch screen (SAF-6, minimal).
 *
 * A row waiting for attention is shown above the batch screen, because it is the one thing on that
 * screen that must not be missed, and it is drawn here rather than inside the batch markup so the
 * UI series can restyle the rest without touching it. Each row offers one step: check the file, and
 * then, depending on what is found, restore, confirm, or choose. Nothing is written until the person
 * presses a button, and every request goes through the same engine functions as the tests.
 */

if (!defined('ABSPATH')) exit;

add_action('admin_notices', 'wpbr_render_recovery_panel');
function wpbr_render_recovery_panel() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading which screen this is; nothing is changed by it.
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if ($page !== 'wpbr-batch-detail' || !current_user_can('manage_options')) return;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading which batch is on screen; nothing is changed by it.
    $batch_id = isset($_GET['batch_id']) ? intval($_GET['batch_id']) : 0;
    if (!$batch_id) return;

    global $wpdb;
    wpbr_complete_interrupted_attention($batch_id);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; this read decides what the person is offered, so it is never cached.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id, staged_filename, backup_path FROM {$wpdb->prefix}wpbr_batch_items WHERE batch_id = %d AND status = %s ORDER BY id ASC", $batch_id, 'needs_attention'));
    if (!$rows) return;

    $nonce = wp_create_nonce('wpbr_process_chunk_' . $batch_id);
    echo '<div class="notice notice-error wpbr-recovery" id="wpbr-recovery">';
    echo '<p><strong>' . esc_html(_n('A file could not be put back after a failed replacement.', 'Files could not be put back after failed replacements.', count($rows), 'wpbr-bulk-replace')) . '</strong> ';
    echo esc_html__('Your originals are safe. Nothing else will run in this batch until each is dealt with.', 'wpbr-bulk-replace') . '</p>';
    foreach ($rows as $row) {
        echo '<div class="wpbr-recovery-row" data-item="' . esc_attr($row->id) . '" style="margin:0 0 12px;">';
        echo '<p><code>' . esc_html($row->staged_filename) . '</code> &mdash; ';
        /* translators: %s is the path of the backup. */
        echo esc_html(sprintf(__('original kept at %s', 'wpbr-bulk-replace'), (string) $row->backup_path)) . ' ';
        echo '<button type="button" class="button wpbr-recovery-check">' . esc_html__('Check and restore', 'wpbr-bulk-replace') . '</button></p>';
        echo '<div class="wpbr-recovery-out" role="status" aria-live="polite"></div>';
        echo '</div>';
    }
    echo '</div>';

    $labels = array(
        'working'     => __('Working…', 'wpbr-bulk-replace'),
        'failed'      => __('That did not work. Nothing was changed.', 'wpbr-bulk-replace'),
        'unexpected'  => __('The file now holds contents this plugin cannot account for. They will be kept as a copy, then replaced with the original.', 'wpbr-bulk-replace'),
        'confirm'     => __('Replace these contents with the original', 'wpbr-bulk-replace'),
        'keep'        => __('Keep the new file', 'wpbr-bulk-replace'),
        'restoreit'   => __('Put the original back now', 'wpbr-bulk-replace'),
        'replacement' => __('The new file is already in place.', 'wpbr-bulk-replace'),
        'size'        => __('Size in bytes', 'wpbr-bulk-replace'),
    );
    wp_enqueue_script('wpbr-recovery', WPBR_PLUGIN_URL . 'assets/wpbr-recovery.js', array(), wpbr_plugin_asset_ver('wpbr-recovery.js'), true);
    wp_add_inline_script('wpbr-recovery', sprintf('window.wpbrRecovery=%s;', wp_json_encode(array(
        'nonce'  => $nonce,
        'batch'  => (string) $batch_id,
        'ajax'   => admin_url('admin-ajax.php'),
        'labels' => $labels,
    ), JSON_HEX_TAG)), 'before');
}
