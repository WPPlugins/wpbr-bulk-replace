<?php
/**
 * The Activity Log screen.
 *
 * The `action` and `result` columns hold machine values - 'replace_file',
 * 'failed' - which were previously printed raw with underscores swapped for
 * spaces. Those values are persisted and filtered on, so they must never be
 * translated; what the reader sees is now a translated label looked up from
 * them. Anything unrecognised falls back to the humanised machine value, so a
 * new action type shows up readably rather than not at all.
 */

if (!defined('ABSPATH')) exit;

/**
 * Display label for a logged action.
 *
 * @param string $action The stored machine value.
 */
function wpbr_log_action_label($action) {
    $labels = array(
        'match'          => __('Matching run', 'wpbr-bulk-replace'),
        'replace_file'   => __('Replace file', 'wpbr-bulk-replace'),
        'new_attachment' => __('New attachment', 'wpbr-bulk-replace'),
        'add_missing'    => __('Add missing file', 'wpbr-bulk-replace'),
        'rollback'       => __('Roll back', 'wpbr-bulk-replace'),
        'verify'         => __('Mark verified', 'wpbr-bulk-replace'),
        'delete_backup'  => __('Delete backup', 'wpbr-bulk-replace'),
        'combine'        => __('Combine files', 'wpbr-bulk-replace'),
        'save_review'    => __('Review saved', 'wpbr-bulk-replace'),
        'import'         => __('Reviewer import', 'wpbr-bulk-replace'),
        'undo_import'    => __('Undo import', 'wpbr-bulk-replace'),
        'upload'         => __('Upload', 'wpbr-bulk-replace'),
        'scan'           => __('Pick up files', 'wpbr-bulk-replace'),
    );
    if (isset($labels[$action])) return $labels[$action];

    // Unknown action: readable rather than absent.
    return ucfirst(str_replace('_', ' ', (string) $action));
}

/**
 * Display label for a logged result.
 */
function wpbr_log_result_label($result) {
    $labels = array(
        'success' => __('Succeeded', 'wpbr-bulk-replace'),
        'skipped' => __('Skipped', 'wpbr-bulk-replace'),
        'failed'  => __('Failed', 'wpbr-bulk-replace'),
        'info'    => __('Info', 'wpbr-bulk-replace'),
    );
    return isset($labels[$result]) ? $labels[$result] : ucfirst(str_replace('_', ' ', (string) $result));
}

/**
 * The other histories shown in this log (read-only views over a ledger another part of the plugin keeps; this file writes nothing for them).
 * An add-on registers one with the filter `wpbr_log_extra_sources`:
 *
 *   id => array(
 *     'label' => 'Document Explorer',
 *     'count' => function ( array $filters ): int,
 *     'rows'  => function ( array $filters, int $limit ): array,   // the newest $limit rows, newest first
 *   )
 *
 * `$filters` holds `result` (success|skipped|failed|info or ''), `who` (person|assistant|agent or '') and `search`. A row is
 * array( 'ts' => unix time, 'action' => text, 'subject' => text, 'detail' => text, 'result' => success|skipped|failed|info, 'result_label' => text,
 * 'who' => text, 'url' => details address, 'url_label' => text ). The source decides who may see its rows (it returns none for anyone else).
 *
 * @return array<string,array>
 */
function wpbr_log_extra_sources() {
    $out = array();
    foreach ((array) apply_filters('wpbr_log_extra_sources', array()) as $id => $src) {
        $id = sanitize_key((string) $id);
        if ($id !== '' && $id !== 'batches' && is_array($src) && isset($src['label'], $src['count'], $src['rows']) && is_callable($src['count']) && is_callable($src['rows'])) {
            $out[$id] = $src;
        }
    }
    return $out;
}

function wpbr_render_log_page() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;

    // THE LOG CAN NO LONGER BE CLEARED FROM THIS SCREEN: WP Bulk Replace changes files, and its history is how a change is checked and undone. An
    // old form or bookmark that still posts `clear_log` is verified like any other request (nonce, and the capability above) and then deletes nothing.
    // (Read through sanitize_key() on purpose: this is a handler with no form, which the form/handler pairing test would otherwise flag.)
    $legacy_action = isset($_POST['wpbr_action']) ? sanitize_key(wp_unslash($_POST['wpbr_action'])) : '';
    if ($legacy_action === 'clear_log' && check_admin_referer('wpbr_clear_log')) {
        echo "<div class=\"notice notice-info\"><p>" . esc_html__('The Activity Log is kept in full and cannot be cleared here. Nothing was removed.', 'wpbr-bulk-replace') . "</p></div>";
    }

    $f_batch  = isset($_GET['batch']) ? intval($_GET['batch']) : 0;
    $f_action = isset($_GET['act']) ? sanitize_text_field(wp_unslash($_GET['act'])) : '';
    $f_result = isset($_GET['res']) ? sanitize_text_field(wp_unslash($_GET['res'])) : '';
    $f_search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
    // Who did it: a person at the keyboard (every manual operation has no actor), the built-in Assistant, or a connected app.
    $f_who    = isset($_GET['who']) ? sanitize_key(wp_unslash($_GET['who'])) : '';
    $f_who    = in_array($f_who, array('person', 'assistant', 'agent'), true) ? $f_who : '';
    // Which history: everything, the file batches only, or one of the other sources (a Document Explorer change, for example). The choice only
    // appears when another source is registered; without one this screen is exactly what it was.
    $sources  = wpbr_log_extra_sources();
    $f_src    = isset($_GET['src']) ? sanitize_key(wp_unslash($_GET['src'])) : '';
    $f_src    = ($f_src === 'batches' || isset($sources[$f_src])) ? $f_src : '';
    $per_page = 200;
    $paged    = max(1, isset($_GET['paged']) ? intval($_GET['paged']) : 1);

    // One fixed statement with every filter bound. Each filter reads "unset, or
    // equal to", so an empty one matches every row and the SQL text never
    // changes with what the person typed: there is nothing to assemble, and so
    // nothing to get wrong.
    $like = '%' . $wpdb->esc_like($f_search) . '%';

    // The file batches are read when they are part of the view. A batch or an action only means something for them, so choosing either shows them alone.
    $use_core  = $f_src === '' || $f_src === 'batches' || $f_batch || $f_action;
    $use_extra = $sources && ! $f_batch && ! $f_action && $f_src !== 'batches';
    $offset    = ($paged - 1) * $per_page;
    $need      = $offset + $per_page; // To merge two newest-first lists, each is read as far as the page being shown reaches.
    $merged    = $use_extra && $use_core;
    $total     = 0;
    $rows      = array();
    if ($use_core) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; the screen shows live state, and a cache would show a state that has already passed.
        $total += (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}wpbr_log
             WHERE (%d = 0 OR batch_id = %d)
               AND (%s = '' OR action = %s)
               AND (%s = '' OR result = %s)
               AND (%s = '' OR filename LIKE %s OR message LIKE %s)
               AND (%s = '' OR (%s = 'person' AND (actor IS NULL OR actor = '')) OR actor = %s)",
            $f_batch, $f_batch, $f_action, $f_action, $f_result, $f_result, $f_search, $like, $like, $f_who, $f_who, $f_who
        ));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}wpbr_log
             WHERE (%d = 0 OR batch_id = %d)
               AND (%s = '' OR action = %s)
               AND (%s = '' OR result = %s)
               AND (%s = '' OR filename LIKE %s OR message LIKE %s)
               AND (%s = '' OR (%s = 'person' AND (actor IS NULL OR actor = '')) OR actor = %s)
             ORDER BY id DESC LIMIT %d OFFSET %d",
            $f_batch, $f_batch, $f_action, $f_action, $f_result, $f_result, $f_search, $like, $like, $f_who, $f_who, $f_who, $merged ? $need : $per_page, $merged ? 0 : $offset
        ));
    }
    $extra_rows = array();
    if ($use_extra) {
        $xf = array('result' => $f_result, 'who' => $f_who, 'search' => $f_search);
        foreach ($sources as $sid => $src) {
            if ($f_src !== '' && $f_src !== $sid) {
                continue;
            }
            $total += max(0, (int) call_user_func($src['count'], $xf));
            foreach ((array) call_user_func($src['rows'], $xf, $need) as $xr) {
                if (is_array($xr) && isset($xr['ts'])) {
                    $xr['source_id']    = $sid;
                    $xr['source_label'] = (string) $src['label'];
                    $extra_rows[]       = $xr;
                }
            }
        }
    }
    // One list, newest first. A file-batch row is stamped in the site's time, another source in UTC; both are compared as moments.
    $entries = array();
    foreach ((array) $rows as $r) {
        $entries[] = array('ts' => (int) strtotime(get_gmt_from_date($r->created_at) . ' +00:00'), 'core' => $r);
    }
    foreach ($extra_rows as $xr) {
        $entries[] = array('ts' => (int) $xr['ts'], 'extra' => $xr);
    }
    if ($use_extra) {
        usort($entries, function ($a, $b) {
            return $b['ts'] <=> $a['ts'];
        });
        $entries = array_slice($entries, $merged || ! $use_core ? $offset : 0, $per_page);
    }


    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; the screen shows live state, and a cached copy would lag the write the person just made.
    $batches = $wpdb->get_results("SELECT id, label FROM {$wpdb->prefix}wpbr_batches ORDER BY id DESC");
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; the screen shows live state, and a cached copy would lag the write the person just made.
    $actions = $wpdb->get_col("SELECT DISTINCT action FROM {$wpdb->prefix}wpbr_log ORDER BY action");
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; the screen shows live state, and a cached copy would lag the write the person just made.
    $counts  = $wpdb->get_results("SELECT result, COUNT(*) AS n FROM {$wpdb->prefix}wpbr_log GROUP BY result", OBJECT_K);

    echo "<div class=\"wrap wpbr-admin\">";
    wpbr_admin_header_print(__('Activity Log', 'wpbr-bulk-replace'));
    echo "<p class=\"description\" style=\"max-width:820px;\">" . esc_html__('Every file the tool has processed, rolled back, verified or cleaned up, plus matching runs and reviewer imports. Kept in full, so a run can be checked long after the on-screen log has gone.', 'wpbr-bulk-replace') . "</p>";

    $n_fail = isset($counts['failed']) ? $counts['failed']->n : 0;
    $n_skip = isset($counts['skipped']) ? $counts['skipped']->n : 0;
    $n_ok   = isset($counts['success']) ? $counts['success']->n : 0;

    // The counts are a summary of the table below, so they are announced as one.
    echo "<p style=\"margin:0 0 12px;\" role=\"status\">";
    // With another history in the list below (a Document Explorer change, for example), these three numbers are still the file batches' own results. Say so, so they are
    // never read as totals for everything in the table; the other history keeps its own statuses on its rows.
    if ($sources) {
        echo "<strong data-wpbr-log-summary=\"batches\">" . esc_html__('File batch results:', 'wpbr-bulk-replace') . "</strong> ";
    }
    // The same three counts, as the shared status badge: a glyph and the word, so colour is never the only signal.
    wpbr_status_badge_print('ok', sprintf(
        /* translators: %s is a count of log entries. */
        _n('%s succeeded', '%s succeeded', $n_ok, 'wpbr-bulk-replace'), number_format_i18n($n_ok)
    ));
    echo " ";
    wpbr_status_badge_print('warn', sprintf(
        /* translators: %s is a count of log entries. */
        _n('%s skipped', '%s skipped', $n_skip, 'wpbr-bulk-replace'), number_format_i18n($n_skip)
    ));
    echo " ";
    wpbr_status_badge_print('error', sprintf(
        /* translators: %s is a count of log entries. */
        _n('%s failed', '%s failed', $n_fail, 'wpbr-bulk-replace'), number_format_i18n($n_fail)
    ));
    echo "</p>";

    wpbr_inline_open('style');
    echo ".wpbr-log-pill{display:inline-block;padding:3px 10px;border-radius:12px;font-size:12px;font-weight:500;margin-right:6px;}";
    echo ".wpbr-log-row-failed td{background:#fdf4f4 !important;}";
    wpbr_inline_close();

    // Filters. Each select had no accessible name at all, so a screen reader
    // announced three unlabelled combo boxes in a row.
    echo "<form method=\"get\" style=\"margin:0 0 12px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;\">";
    echo "<input type=\"hidden\" name=\"page\" value=\"wpbr-log\">";

    if ($sources) {
        echo "<label for=\"wpbr_log_src\" class=\"screen-reader-text\">" . esc_html__('Filter by source', 'wpbr-bulk-replace') . "</label>";
        echo "<select name=\"src\" id=\"wpbr_log_src\"><option value=\"\">" . esc_html__('All activity', 'wpbr-bulk-replace') . "</option>";
        echo "<option value=\"batches\"".selected($f_src, 'batches', false).">" . esc_html__('File batches', 'wpbr-bulk-replace') . "</option>";
        foreach ($sources as $sid => $src) {
            echo "<option value=\"".esc_attr($sid)."\"".selected($f_src, $sid, false).">".esc_html((string) $src['label'])."</option>";
        }
        echo "</select>";
    }
    echo "<label for=\"wpbr_log_batch\" class=\"screen-reader-text\">" . esc_html__('Filter by batch', 'wpbr-bulk-replace') . "</label>";
    echo "<select name=\"batch\" id=\"wpbr_log_batch\"><option value=\"0\">" . esc_html__('All batches', 'wpbr-bulk-replace') . "</option>";
    foreach ($batches as $b) {
        echo "<option value=\"".esc_attr($b->id)."\"".selected($f_batch, $b->id, false).">".esc_html($b->label)."</option>";
    }
    echo "</select>";

    echo "<label for=\"wpbr_log_action\" class=\"screen-reader-text\">" . esc_html__('Filter by action', 'wpbr-bulk-replace') . "</label>";
    echo "<select name=\"act\" id=\"wpbr_log_action\"><option value=\"\">" . esc_html__('All actions', 'wpbr-bulk-replace') . "</option>";
    foreach ($actions as $a) {
        echo "<option value=\"".esc_attr($a)."\"".selected($f_action, $a, false).">".esc_html(wpbr_log_action_label($a))."</option>";
    }
    echo "</select>";

    echo "<label for=\"wpbr_log_result\" class=\"screen-reader-text\">" . esc_html__('Filter by result', 'wpbr-bulk-replace') . "</label>";
    echo "<select name=\"res\" id=\"wpbr_log_result\"><option value=\"\">" . esc_html__('All results', 'wpbr-bulk-replace') . "</option>";
    foreach (array('success','skipped','failed','info') as $r) {
        echo "<option value=\"".esc_attr($r)."\"".selected($f_result, $r, false).">".esc_html(wpbr_log_result_label($r))."</option>";
    }
    echo "</select>";

    echo "<label for=\"wpbr_log_who\" class=\"screen-reader-text\">" . esc_html__('Filter by who did it', 'wpbr-bulk-replace') . "</label>";
    echo "<select name=\"who\" id=\"wpbr_log_who\"><option value=\"\">" . esc_html__('Everyone', 'wpbr-bulk-replace') . "</option>";
    foreach (array('person' => __('By a person', 'wpbr-bulk-replace'), 'assistant' => __('By the Assistant', 'wpbr-bulk-replace'), 'agent' => __('By a connected app', 'wpbr-bulk-replace')) as $k => $label) {
        echo "<option value=\"".esc_attr($k)."\"".selected($f_who, $k, false).">".esc_html($label)."</option>";
    }
    echo "</select>";

    echo "<label for=\"wpbr_log_search\" class=\"screen-reader-text\">" . esc_html__('Search filename or message', 'wpbr-bulk-replace') . "</label>";
    echo "<input type=\"search\" name=\"s\" id=\"wpbr_log_search\" value=\"".esc_attr($f_search)."\" placeholder=\"" . esc_attr__('Search filename or message…', 'wpbr-bulk-replace') . "\" style=\"width:260px;\">";
    echo "<button type=\"submit\" class=\"button\">" . esc_html__('Filter', 'wpbr-bulk-replace') . "</button>";
    if ($f_batch || $f_action || $f_result || $f_search || $f_who || $f_src) {
        echo "<a href=\"".esc_url(admin_url('admin.php?page=wpbr-log'))."\" class=\"button\">" . esc_html__('Clear filters', 'wpbr-bulk-replace') . "</a>";
    }
    echo "<span class=\"description\" style=\"margin-left:auto;\">" . esc_html(sprintf(
        /* translators: %s is a count of log entries. */
        _n('%s entry', '%s entries', $total, 'wpbr-bulk-replace'), number_format_i18n($total)
    )) . "</span>";
    echo "</form>";

    if (!$entries) {
        echo "<p><em>" . esc_html__('Nothing logged yet.', 'wpbr-bulk-replace') . "</em></p></div>";
        return;
    }

    /**
     * The address of the Pro run report for each listed batch that has one the current user may open, so a log row can link to it. Pro supplies it;
     * with no listener nothing is drawn.
     *
     * @param array<int,string> $urls      batch id => URL. Start empty.
     * @param int[]             $batch_ids The batches listed on this page.
     */
    $run_urls = (array) apply_filters('wpbr_log_run_urls', array(), array_values(array_unique(array_map('intval', wp_list_pluck((array) $rows, 'batch_id')))));

    echo "<table class=\"widefat striped\"><thead><tr>";
    echo "<th scope=\"col\" style=\"width:140px;\">" . esc_html__('When', 'wpbr-bulk-replace') . "</th>";
    if ($sources) {
        echo "<th scope=\"col\" style=\"width:130px;\">" . esc_html__('Source', 'wpbr-bulk-replace') . "</th>";
    }
    echo "<th scope=\"col\" style=\"width:130px;\">" . esc_html__('Action', 'wpbr-bulk-replace') . "</th>";
    echo "<th scope=\"col\" style=\"width:90px;\">" . esc_html__('Result', 'wpbr-bulk-replace') . "</th>";
    echo "<th scope=\"col\">" . esc_html__('File', 'wpbr-bulk-replace') . "</th>";
    echo "<th scope=\"col\">" . esc_html__('Details', 'wpbr-bulk-replace') . "</th>";
    echo "<th scope=\"col\" style=\"width:110px;\">" . esc_html__('By', 'wpbr-bulk-replace') . "</th>";
    echo "</tr></thead><tbody>";

    $datetime_format = wpbr_datetime_format();

    foreach ($entries as $entry) {
        if (isset($entry['extra'])) {
            // A change recorded by another part of the plugin (read-only here): its own words, its own detail page.
            $x    = $entry['extra'];
            $kind = array('success' => 'ok', 'skipped' => 'warn', 'failed' => 'error', 'info' => 'info');
            $xr   = isset($x['result']) ? (string) $x['result'] : 'info';
            echo "<tr class=\"".esc_attr($xr === 'failed' ? 'wpbr-log-row-failed' : '')."\" data-wpbr-log-source=\"".esc_attr($x['source_id'])."\">";
            echo "<td style=\"font-size:12px;\">".esc_html(wp_date($datetime_format, (int) $x['ts']))."</td>";
            echo "<td style=\"font-size:12px;\">".esc_html($x['source_label'])."</td>";
            echo "<td style=\"font-size:12px;\">".esc_html(isset($x['action']) ? (string) $x['action'] : '')."</td>";
            echo "<td style=\"font-size:12px;\">";
            wpbr_status_badge_print(isset($kind[$xr]) ? $kind[$xr] : 'idle', isset($x['result_label']) ? (string) $x['result_label'] : wpbr_log_result_label($xr));
            echo "</td>";
            echo "<th scope=\"row\" style=\"font-size:12px;font-weight:400;\">".esc_html(isset($x['subject']) ? (string) $x['subject'] : '')."</th>";
            echo "<td style=\"font-size:12px;\">".esc_html(isset($x['detail']) ? (string) $x['detail'] : '');
            if (!empty($x['url'])) {
                echo " <a href=\"".esc_url($x['url'])."\">".esc_html(!empty($x['url_label']) ? (string) $x['url_label'] : __('Details', 'wpbr-bulk-replace'))."</a>";
            }
            echo "</td>";
            echo "<td style=\"font-size:12px;\">".(isset($x['who']) && $x['who'] !== '' ? esc_html((string) $x['who']) : '&mdash;')."</td>";
            echo "</tr>";
            continue;
        }
        $r = $entry['core'];
        $row_class = ($r->result === 'failed') ? 'wpbr-log-row-failed' : '';

        echo "<tr class=\"".esc_attr($row_class)."\">";
        echo "<td style=\"font-size:12px;\">".esc_html(mysql2date($datetime_format, $r->created_at))."</td>";
        if ($sources) {
            echo "<td style=\"font-size:12px;\">".esc_html__('File batches', 'wpbr-bulk-replace')."</td>";
        }
        echo "<td style=\"font-size:12px;\">".esc_html(wpbr_log_action_label($r->action))."</td>";
        $kinds = array('success' => 'ok', 'skipped' => 'warn', 'failed' => 'error', 'info' => 'info');
        echo "<td style=\"font-size:12px;\">";
        wpbr_status_badge_print(isset($kinds[$r->result]) ? $kinds[$r->result] : 'idle', wpbr_log_result_label($r->result));
        echo "</td>";
        echo "<th scope=\"row\" style=\"font-size:12px;font-weight:400;\">".esc_html($r->filename)."</th>";
        echo "<td style=\"font-size:12px;\">".esc_html($r->message);
        if (!empty($run_urls[(int) $r->batch_id])) {
            echo " <a href=\"".esc_url($run_urls[(int) $r->batch_id])."\">".esc_html__('Run report', 'wpbr-bulk-replace')."</a>";
        }
        echo "</td>";
        echo "<td style=\"font-size:12px;\">";
        if (!empty($r->actor) && wpbr_actor_label($r->actor) !== '') {
            echo "<span title=\"".esc_attr(wpbr_user_title($r->created_by))."\">".esc_html(wpbr_actor_label($r->actor))."</span>";
        } else {
            echo $r->created_by
                ? "<span title=\"".esc_attr(wpbr_user_title($r->created_by))."\">".esc_html(wpbr_user_label($r->created_by))."</span>"
                : '&mdash;';
        }
        echo "</td>";
        echo "</tr>";
    }
    echo "</tbody></table>";

    $pages = (int) ceil($total / $per_page);
    if ($pages > 1) {
        echo "<nav style=\"margin-top:12px;\" aria-label=\"" . esc_attr__('Activity log pages', 'wpbr-bulk-replace') . "\">";
        $base = admin_url('admin.php?page=wpbr-log&batch='.$f_batch.'&act='.rawurlencode($f_action).'&res='.rawurlencode($f_result).'&s='.rawurlencode($f_search).'&who='.rawurlencode($f_who).'&src='.rawurlencode($f_src));
        if ($paged > 1) {
            echo "<a class=\"button\" href=\"".esc_url($base.'&paged='.($paged-1))."\">&laquo; " . esc_html__('Newer', 'wpbr-bulk-replace') . "</a> ";
        }
        echo esc_html(sprintf(
            /* translators: 1: current page number, 2: total number of pages. */
            __('Page %1$s of %2$s', 'wpbr-bulk-replace'),
            number_format_i18n($paged), number_format_i18n($pages)
        )) . " ";
        if ($paged < $pages) {
            echo "<a class=\"button\" href=\"".esc_url($base.'&paged='.($paged+1))."\">" . esc_html__('Older', 'wpbr-bulk-replace') . " &raquo;</a>";
        }
        echo "</nav>";
    }

    echo "</div>";
}
