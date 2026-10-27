<?php
/**
 * The Settings screen.
 *
 * Every form-table row previously had its label in one cell and its control in
 * the next, with no `for` attribute, so fourteen labels named nothing. Each
 * control now has an id and its label points at it.
 */

if (!defined('ABSPATH')) exit;

function wpbr_combine_enabled() {
    $default = defined('WPBR_ENABLE_COMBINE_FILES') ? WPBR_ENABLE_COMBINE_FILES : false;
    return (bool) wpbr_get_setting('enable_combine', $default ? 1 : 0);
}

/**
 * Render a directory row that is fixed by wp-config.php.
 *
 * No input, because the field genuinely has no effect while the constant is
 * set; an editable box that silently does nothing is worse than no box. The
 * stored setting is still shown when there is one, so it is clear what would
 * come back if the constant were removed.
 */
function wpbr_render_pinned_dir_field($which) {
    $status = wpbr_pinned_dir_status($which);
    $stored = wpbr_get_setting($which . '_dir', '');

    echo "<code>".esc_html($status['path'])."</code>";
    echo "<p class=\"description\">" . wp_kses_post(sprintf(
        /* translators: %s is a PHP constant name such as WPBR_BACKUPS_DIR. */
        __('Set by <code>%s</code> in <code>wp-config.php</code>, so this cannot be edited here.', 'wpbr-bulk-replace'),
        esc_html($status['constant'])
    )) . "</p>";

    if ($status['problem'] === 'not_writable') {
        echo "<p class=\"description\" style=\"color:#b32d2e;\">" . wp_kses_post(__('<strong>That folder is not writable.</strong> Until it is, nothing can be staged or backed up there.', 'wpbr-bulk-replace')) . "</p>";
    }
    if ($stored !== '') {
        echo "<p class=\"description\">" . wp_kses_post(sprintf(
            /* translators: %s is a filesystem path the admin saved earlier. */
            __('A saved setting of <code>%s</code> is being ignored. Removing the constant brings it back.', 'wpbr-bulk-replace'),
            esc_html($stored)
        )) . "</p>";
    }
}

function wpbr_render_settings_page() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; the screen shows live state, and a cached copy would lag the write the person just made.
    $post_types_used = $wpdb->get_col("SELECT DISTINCT post_type FROM {$wpdb->prefix}wpbr_batches WHERE post_type IS NOT NULL AND post_type != ''");
    // No post type is special. Offer what the site actually has, starting
    // with the one most file-replacement work targets.
    if (empty($post_types_used)) $post_types_used = array('page');
    $active_pt = isset($_GET['pt']) ? sanitize_key(wp_unslash($_GET['pt'])) : $post_types_used[0];

    if (isset($_POST['wpbr_action']) && $_POST['wpbr_action'] === 'save_settings' && check_admin_referer('wpbr_settings')) {
        $opts = array(
            'match_threshold' => isset($_POST['match_threshold']) ? floatval(wp_unslash($_POST['match_threshold'])) : 0.65,
            'high_threshold' => isset($_POST['high_threshold']) ? floatval(wp_unslash($_POST['high_threshold'])) : 0.85,
            'chunk_size' => isset($_POST['chunk_size']) ? max(1, intval(wp_unslash($_POST['chunk_size']))) : 5,
            // A pinned folder renders as text, not as an input, so the field
            // is absent from the POST. Keep what is stored rather than
            // clearing it - unsetting the constant must bring it back.
            'staging_dir' => isset($_POST['staging_dir']) ? sanitize_text_field(wp_unslash($_POST['staging_dir'])) : wpbr_get_setting('staging_dir', ''),
            'backups_dir' => isset($_POST['backups_dir']) ? sanitize_text_field(wp_unslash($_POST['backups_dir'])) : wpbr_get_setting('backups_dir', ''),
            'enable_combine' => isset($_POST['enable_combine']) ? 1 : 0,
            'cache_bust_links' => isset($_POST['cache_bust_links']) ? 1 : 0,
            'rename_policy' => (isset($_POST['rename_policy']) && $_POST['rename_policy'] === 'template') ? 'template' : 'keep',
            'rename_template' => isset($_POST['rename_template']) ? sanitize_text_field(wp_unslash($_POST['rename_template'])) : '',
            'enable_diagnostics' => isset($_POST['enable_diagnostics']) ? 1 : 0,
            'delete_data_on_uninstall' => isset($_POST['delete_data_on_uninstall']) ? 1 : 0,
        );
        if (!$opts['rename_template']) $opts['rename_template'] = WPBR_DEFAULT_RENAME_TEMPLATE;
        if ($opts['match_threshold'] <= 0 || $opts['match_threshold'] >= 1) $opts['match_threshold'] = 0.65;
        if ($opts['high_threshold'] <= 0 || $opts['high_threshold'] >= 1) $opts['high_threshold'] = 0.85;
        if ($opts['high_threshold'] < $opts['match_threshold']) $opts['high_threshold'] = $opts['match_threshold'];
        update_option('wpbr_settings', $opts);

        if (isset($_POST['variant_groups'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON text, decoded below and rebuilt field by field by wpbr_normalize_variant_group(), which sanitizes every value; running a text sanitizer over the raw JSON first would only corrupt valid input.
            $raw = trim((string) wp_unslash($_POST['variant_groups']));
            if ($raw === '') {
                update_option('wpbr_variant_groups', array());
            } else {
                $decoded = json_decode($raw, true);
                // A LIST OF GROUPS, OR NOTHING. A single group pasted without its brackets decodes to an object whose
                // members are scalars; read as a list it would reject every "group" and save an empty set over the
                // rules that are in force. That is not what anybody meant, so it is refused like malformed JSON.
                $is_list = is_array($decoded) && (!$decoded || array_keys($decoded) === range(0, count($decoded) - 1));
                if (!$is_list) {
                    echo "<div class=\"notice notice-error\"><p>" . wp_kses_post(__('<strong>Variant groups not saved.</strong> That is not valid JSON, so the previous rules are still in force.', 'wpbr-bulk-replace')) . "</p></div>";
                } else {
                    $clean = array();
                    $rejected = 0;
                    foreach ($decoded as $group) {
                        $normalized = wpbr_normalize_variant_group($group);
                        if ($normalized) { $clean[] = $normalized; } else { $rejected++; }
                    }
                    if ($decoded && !$clean) {
                        // Every entry was refused: keep what is in force rather than replace it with nothing.
                        echo "<div class=\"notice notice-error\"><p>" . wp_kses_post(__('<strong>Variant groups not saved.</strong> None of the groups was valid, so the previous rules are still in force. A group needs an id and at least two variants, each with at least one token.', 'wpbr-bulk-replace')) . "</p></div>";
                        $rejected = 0;
                    } else {
                        update_option('wpbr_variant_groups', $clean);
                    }
                    if ($rejected) {
                        echo "<div class=\"notice notice-warning\"><p>" . esc_html(sprintf(
                            /* translators: %s is a number of variant groups. */
                            _n('%s group was ignored: a group needs an id and at least two variants, each with at least one token.',
                               '%s groups were ignored: a group needs an id and at least two variants, each with at least one token.',
                               $rejected, 'wpbr-bulk-replace'),
                            number_format_i18n($rejected)
                        )) . "</p></div>";
                    }
                }
            }
        }
        wpbr_ensure_folders();
        echo "<div class=\"notice notice-success\"><p>" . esc_html__('Settings saved.', 'wpbr-bulk-replace') . "</p></div>";
    }

    if (isset($_POST['wpbr_action']) && $_POST['wpbr_action'] === 'index_replacements' && check_admin_referer('wpbr_index_replacements')) {
        $indexed = wpbr_asset_versions_backfill(15);
        // Two sentences, each with its own count, because one sentence cannot agree
        // with two numbers in every language.
        echo "<div class=\"notice notice-success\"><p>" . esc_html(
            sprintf(
                /* translators: %s is a number of files. */
                _n('%s file was given a version.', '%s files were given a version.', (int) $indexed['indexed'], 'wpbr-bulk-replace'),
                number_format_i18n($indexed['indexed'])
            ) . ' ' . sprintf(
                /* translators: %s is a number of earlier replacements. */
                _n('%s earlier replacement was looked at.', '%s earlier replacements were looked at.', (int) $indexed['seen'], 'wpbr-bulk-replace'),
                number_format_i18n($indexed['seen'])
            )
        ) . "</p></div>";
        if ($indexed['remaining'] > 0) {
            echo "<div class=\"notice notice-warning\"><p>" . esc_html(sprintf(
                /* translators: %s is a number of replacement rows. */
                _n('%s earlier replacement is still to be looked at. Run this again to continue.', '%s earlier replacements are still to be looked at. Run this again to continue.', (int) $indexed['remaining'], 'wpbr-bulk-replace'),
                number_format_i18n($indexed['remaining'])
            )) . "</p></div>";
        }
    }

    echo "<div class=\"wrap wpbr-admin\">";
    wpbr_admin_header_print(__('Settings', 'wpbr-bulk-replace'));
    echo "<p>";
    wpbr_help_link_echo('core.settings.overview', __('What each setting changes', 'wpbr-bulk-replace'));
    echo "</p>";

    // ---- Tunables ----
    echo "<section class=\"wpbr-panel\">";
    echo "<h2>" . esc_html__('Matching & processing', 'wpbr-bulk-replace') . "</h2>";
    echo "<form method=\"post\">";
    wp_nonce_field('wpbr_settings');
    echo "<input type=\"hidden\" name=\"wpbr_action\" value=\"save_settings\">";
    echo "<table class=\"form-table\"><tbody>";

    echo "<tr><th scope=\"row\"><label for=\"wpbr_match_threshold\">" . esc_html__('Auto-accept threshold', 'wpbr-bulk-replace') . "</label></th><td>";
    echo "<input type=\"number\" id=\"wpbr_match_threshold\" step=\"0.01\" min=\"0.01\" max=\"0.99\" name=\"match_threshold\" value=\"".esc_attr(wpbr_confidence_threshold())."\" style=\"width:90px;\" aria-describedby=\"wpbr_match_threshold_help\">";
    echo "<p class=\"description\" id=\"wpbr_match_threshold_help\">" . wp_kses_post(__('Scores at or above this are marked <em>Matched</em>; below it, <em>Needs Review</em>. Default 0.65.', 'wpbr-bulk-replace')) . "</p>";
    echo "</td></tr>";

    echo "<tr><th scope=\"row\"><label for=\"wpbr_high_threshold\">" . esc_html__('High confidence threshold', 'wpbr-bulk-replace') . "</label></th><td>";
    echo "<input type=\"number\" id=\"wpbr_high_threshold\" step=\"0.01\" min=\"0.01\" max=\"0.99\" name=\"high_threshold\" value=\"".esc_attr(wpbr_high_threshold())."\" style=\"width:90px;\" aria-describedby=\"wpbr_high_threshold_help\">";
    echo "<p class=\"description\" id=\"wpbr_high_threshold_help\">" . esc_html__('Only affects where the confidence indicator switches from medium to high. Default 0.85.', 'wpbr-bulk-replace') . "</p>";
    echo "</td></tr>";

    echo "<tr><th scope=\"row\"><label for=\"wpbr_chunk_size\">" . esc_html__('Rows per request', 'wpbr-bulk-replace') . "</label></th><td>";
    echo "<input type=\"number\" id=\"wpbr_chunk_size\" min=\"1\" max=\"100\" name=\"chunk_size\" value=\"".esc_attr(wpbr_chunk_size())."\" style=\"width:90px;\" aria-describedby=\"wpbr_chunk_size_help\">";
    echo "<p class=\"description\" id=\"wpbr_chunk_size_help\">" . wp_kses_post(__('How many files Backup &amp; Replace processes per request. Lower is safer on slow servers. Default 5.', 'wpbr-bulk-replace')) . "</p>";
    echo "</td></tr>";

    echo "<tr><th scope=\"row\">";
    echo wpbr_dir_is_pinned('staging')
        ? esc_html__('Staging folder', 'wpbr-bulk-replace')
        : "<label for=\"wpbr_staging_dir\">" . esc_html__('Staging folder', 'wpbr-bulk-replace') . "</label>";
    echo "</th><td>";
    if (wpbr_dir_is_pinned('staging')) {
        wpbr_render_pinned_dir_field('staging');
    } else {
        echo "<input type=\"text\" id=\"wpbr_staging_dir\" name=\"staging_dir\" value=\"".esc_attr(wpbr_get_setting('staging_dir', ''))."\" style=\"width:480px;\" placeholder=\"".esc_attr(wpbr_staging_dir())."\" aria-describedby=\"wpbr_staging_dir_help\">";
        echo "<p class=\"description\" id=\"wpbr_staging_dir_help\">" . wp_kses_post(__('Leave blank for the default shown above. Must be inside <code>wp-content</code>, and writable by both PHP and whatever account you upload with.', 'wpbr-bulk-replace')) . "</p>";
    }
    echo "</td></tr>";

    echo "<tr><th scope=\"row\">";
    echo wpbr_dir_is_pinned('backups')
        ? esc_html__('Backups folder', 'wpbr-bulk-replace')
        : "<label for=\"wpbr_backups_dir\">" . esc_html__('Backups folder', 'wpbr-bulk-replace') . "</label>";
    echo "</th><td>";
    if (wpbr_dir_is_pinned('backups')) {
        wpbr_render_pinned_dir_field('backups');
    } else {
        echo "<input type=\"text\" id=\"wpbr_backups_dir\" name=\"backups_dir\" value=\"".esc_attr(wpbr_get_setting('backups_dir', ''))."\" style=\"width:480px;\" placeholder=\"".esc_attr(wpbr_backups_dir())."\" aria-describedby=\"wpbr_backups_dir_help\">";
        echo "<p class=\"description\" id=\"wpbr_backups_dir_help\">" . wp_kses_post(__('Leave blank for the default shown above. Must be inside <code>wp-content</code>.', 'wpbr-bulk-replace')) . "</p>";
    }
    echo "<div class=\"description\" style=\"max-width:640px;margin-top:8px;\">";
    echo "<p>" . wp_kses_post(__('<strong>Backups are better off outside the web root than behind a deny rule.</strong> This field cannot put them there, on purpose &mdash; a path typed into the admin should not be able to write anywhere on the server. To use a folder outside <code>wp-content</code>, set it in <code>wp-config.php</code> instead:', 'wpbr-bulk-replace')) . "</p>";
    echo "<p><code>define('WPBR_BACKUPS_DIR', '/path/outside/webroot/wpbr-backups');</code><br>";
    echo "<code>define('WPBR_STAGING_DIR', '/path/outside/webroot/wpbr-staging');</code></p>";
    echo "<p>" . wp_kses_post(__('A folder set that way overrides the fields above and is shown here as read-only. It is <strong>not</strong> removed when the plugin is deleted &mdash; see below.', 'wpbr-bulk-replace')) . "</p>";
    echo "</div>";
    echo "</td></tr>";

    echo "<tr><th scope=\"row\">" . esc_html__('Filename when replacing', 'wpbr-bulk-replace') . "</th><td>";
    $policy = wpbr_rename_policy();
    echo "<fieldset>";
    echo "<legend class=\"screen-reader-text\">" . esc_html__('Filename when replacing', 'wpbr-bulk-replace') . "</legend>";
    echo "<label style=\"display:block;margin-bottom:4px;\"><input type=\"radio\" name=\"rename_policy\" value=\"keep\"".($policy === 'keep' ? ' checked' : '')."> " . esc_html__('Keep the name the file already has', 'wpbr-bulk-replace') . "</label>";
    echo "<label style=\"display:block;\"><input type=\"radio\" name=\"rename_policy\" value=\"template\"".($policy === 'template' ? ' checked' : '')."> " . esc_html__('Rename to match the template below', 'wpbr-bulk-replace') . "</label>";
    echo "</fieldset>";
    echo "<p class=\"description\" style=\"max-width:640px;\">" . wp_kses_post(__('<strong>Keep</strong> overwrites the existing file in place, so the public URL never changes &mdash; nothing that links to it breaks. <strong>Rename</strong> gives every file a consistent name derived from the post, which is what you want if the existing names are inconsistent; the URL changes, and the old file is left on the server so old links still resolve. Either way you can still override any individual row on the Review step.', 'wpbr-bulk-replace')) . "</p>";
    echo "</td></tr>";

    echo "<tr><th scope=\"row\"><label for=\"wpbr_rename_template\">" . esc_html__('Naming template', 'wpbr-bulk-replace') . "</label></th><td>";
    echo "<input type=\"text\" id=\"wpbr_rename_template\" name=\"rename_template\" value=\"".esc_attr(wpbr_default_rename_template())."\" style=\"width:360px;\" aria-describedby=\"wpbr_rename_template_help\">";
    echo "<p class=\"description\" id=\"wpbr_rename_template_help\">" . wp_kses_post(__('Used when renaming, and whenever a post has no file yet. Tags: <code>{title}</code>, <code>{id}</code>, <code>{original}</code>, <code>{ext}</code>, <code>{date}</code>, <code>{date:Ymd}</code>, <code>{date:Y}</code>, <code>{meta:field_name}</code>.', 'wpbr-bulk-replace')) . "</p>";
    echo "</td></tr>";

    // THE EXPLANATION SITS DIRECTLY UNDER THE BOX and is written for the person
    // who replaced a PDF and still sees the old one, not for a developer. What it
    // says about coverage is what includes/attachment-links.php does and no more:
    // it must not read as "every link on the site".
    echo "<tr><th scope=\"row\">" . esc_html__('Prevent browsers from showing old files', 'wpbr-bulk-replace') . "</th><td>";
    echo "<label><input type=\"checkbox\" id=\"wpbr_cache_bust_links\" name=\"cache_bust_links\" value=\"1\"".(wpbr_cache_busting_setting() ? ' checked' : '')." aria-describedby=\"wpbr_cache_bust_links_help\"> " . esc_html__('Add a version to links to replaced files', 'wpbr-bulk-replace') . "</label>";
    echo "<div id=\"wpbr_cache_bust_links_help\" class=\"description\" style=\"max-width:640px;\">";
    echo "<p>" . esc_html__('When you replace a file, its web address usually stays the same. Some browsers and caching services may continue showing the previous version.', 'wpbr-bulk-replace') . "</p>";
    echo "<p>" . wp_kses_post(__('WPBR Bulk Replace can add a small version marker to supported file links so browsers know to download the updated file. It looks like <code>?updated_on=20261014-093015</code>.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . esc_html__('The original file address and stored WordPress data stay unchanged.', 'wpbr-bulk-replace') . "</p>";
    echo "<p><strong>" . esc_html__('Which links get the marker', 'wpbr-bulk-replace') . "</strong><br>" . esc_html__('On your public pages: links to documents (PDF, Word, Excel and similar files) from your Media Library that WordPress builds for your theme, and links your theme prints through the plugin. Only for files this plugin has replaced.', 'wpbr-bulk-replace') . "</p>";
    echo "<p><strong>" . esc_html__('Which links do not', 'wpbr-bulk-replace') . "</strong><br>" . esc_html__('Links typed or pasted into pages, posts, menus and widgets (including the File block), images, audio and video, and pages that your site or a caching service has saved a copy of until that copy is refreshed.', 'wpbr-bulk-replace') . "</p>";
    echo "<p>" . esc_html__('Enabled by default. Turn this off if your website handles file caching another way.', 'wpbr-bulk-replace') . " " . esc_html__('Also turn it off if a download or preview feature on your site stops working for a file you replaced.', 'wpbr-bulk-replace') . " ";
    wpbr_help_link_echo('core.replace.old-file-showing', __('Why am I still seeing the old file?', 'wpbr-bulk-replace'));
    echo "</p>";
    echo "</div>";
    echo "</td></tr>\n\n";

    echo "<tr><th scope=\"row\">" . esc_html__('Combine Files', 'wpbr-bulk-replace') . "</th><td>";
    echo "<label><input type=\"checkbox\" id=\"wpbr_enable_combine\" name=\"enable_combine\" value=\"1\"".(wpbr_combine_enabled() ? ' checked' : '')." aria-describedby=\"wpbr_enable_combine_help\"> " . esc_html__('Show the Combine Files action for merging PDFs', 'wpbr-bulk-replace') . "</label>";
    echo "<p class=\"description\" id=\"wpbr_enable_combine_help\">" . esc_html__('Merges several PDFs into one row. What the result is like depends entirely on what the server has, so it is listed below.', 'wpbr-bulk-replace') . "</p>";
    wpbr_render_pdf_merge_report();
    echo "<p class=\"description\">";
    wpbr_help_link_echo('core.pdf-combine.overview', __('What a merged file is like on each of these', 'wpbr-bulk-replace'));
    echo "</p>";
    echo "</td></tr>";

    $groups = wpbr_variant_groups();
    echo "<tr><th scope=\"row\"><label for=\"wpbr_variant_groups\">" . esc_html__('Variant groups', 'wpbr-bulk-replace') . "</label></th><td>";
    if ($groups) {
        echo "<p style=\"margin:0 0 6px;\"><strong>" . esc_html(sprintf(
            /* translators: %s is a number of variant groups. */
            _n('%s group in force:', '%s groups in force:', count($groups), 'wpbr-bulk-replace'),
            number_format_i18n(count($groups))
        )) . "</strong></p><ul style=\"margin:0 0 8px 18px;list-style:disc;\">";
        foreach ($groups as $g) {
            $names = array();
            foreach ($g['variants'] as $v) $names[] = $v['label'];
            echo "<li><strong>".esc_html($g['label'])."</strong> &mdash; " . esc_html(sprintf(
                /* translators: 1: number of variants, 2: comma-separated variant names. */
                _n('%1$s variant: %2$s', '%1$s variants: %2$s', count($g['variants']), 'wpbr-bulk-replace'),
                number_format_i18n(count($g['variants'])),
                implode(', ', array_slice($names, 0, 6))
            )) . (count($names) > 6 ? ', &hellip;' : '')
                .($g['source'] !== 'manual' ? " <em>(".esc_html($g['source']).")</em>" : "")."</li>";
        }
        echo "</ul>";
    } else {
        // Shipping empty is the decision, so the empty state states it rather
        // than reading like something failed to load.
        echo "<p style=\"margin:0 0 6px;\">" . wp_kses_post(__('<em>None configured</em>, which is the default &mdash; nothing is set up for you. Matching is by text similarity alone until you add a group.', 'wpbr-bulk-replace')) . "</p>";
    }
    echo "<textarea id=\"wpbr_variant_groups\" name=\"variant_groups\" rows=\"8\" style=\"width:640px;font-family:monospace;font-size:12px;\" aria-describedby=\"wpbr_variant_groups_help\">".esc_textarea(wp_json_encode(wpbr_variant_groups(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))."</textarea>";
    echo "<div class=\"description\" id=\"wpbr_variant_groups_help\" style=\"max-width:640px;\">";
    echo "<p>" . wp_kses_post(__('A variant group names alternatives that must never match each other, however similar the wording &mdash; <code>desktop / mobile</code>, <code>english / spanish</code>, <code>mens / womens</code>, <code>manual / warranty</code>. A file showing one variant is never matched to a post showing another.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . esc_html__('The rule stays out of the way when it has no opinion: if either the filename or the title shows no variant at all, the group ignores that pairing. So switching a group on cannot break matching for files it says nothing about.', 'wpbr-bulk-replace') . "</p>";
    echo "<p>" . esc_html__('Tokens are matched as whole words, longest first. Clear the box to remove every group.', 'wpbr-bulk-replace') . "</p>";
    echo "</div>";
    echo "</td></tr>";

    echo "<tr><th scope=\"row\">" . esc_html__('When the plugin is deleted', 'wpbr-bulk-replace') . "</th><td>";
    echo "<label><input type=\"checkbox\" id=\"wpbr_delete_data\" name=\"delete_data_on_uninstall\" value=\"1\"".(wpbr_get_setting('delete_data_on_uninstall', 0) ? ' checked' : '')." aria-describedby=\"wpbr_delete_data_help\"> " . esc_html__('Delete all WPBR Bulk Replace data when the plugin is deleted', 'wpbr-bulk-replace') . "</label>";
    echo "<p class=\"description\" style=\"max-width:640px;\">" . esc_html__('Off by default. While it is off, deleting the plugin leaves every batch, every history entry, your settings and all backups untouched, and reinstalling picks them straight back up.', 'wpbr-bulk-replace') . "</p>";
    echo "<div id=\"wpbr_delete_data_help\" style=\"max-width:640px;margin-top:8px;padding:10px 12px;border-left:4px solid #d63638;background:#fcf0f1;\">";
    echo "<p style=\"margin:0 0 6px;\"><strong>" . esc_html__('Switching this on destroys two things permanently, and they cannot be recovered:', 'wpbr-bulk-replace') . "</strong></p>";
    echo "<ul style=\"margin:0 0 6px 18px;list-style:disc;\">";
    echo "<li>" . wp_kses_post(__('<strong>Staged files</strong> &mdash; anything uploaded or dropped into the staging folder and not yet processed.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Backups</strong> &mdash; the copies taken before each replacement. These are the only way to roll a replacement back. Once they are gone, every processed row is permanent.', 'wpbr-bulk-replace')) . "</li>";
    echo "</ul>";
    echo "<p style=\"margin:0 0 6px;\">" . wp_kses_post(__('<strong>One exception.</strong> If a replacement fails and the original cannot be put back, that backup is the only good copy of the file. It is <em>kept</em> when the plugin is deleted, with a note beside it (<code>PROTECTED-BACKUPS.txt</code>) saying which file it belongs to, and the backups folder is left in place. Deleting data is allowed to be incomplete; it is never allowed to destroy the only original. Remove those files by hand once the live file is right.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p style=\"margin:0 0 6px;\">" . esc_html__('Also removed: the plugin’s six database tables, its settings, and its batch and activity history.', 'wpbr-bulk-replace') . "</p>";
    echo "<p style=\"margin:0 0 6px;\">" . wp_kses_post(__('<strong>Your site’s own content is never touched</strong>, with this on or off. Media Library attachments, the replacement files now live on your pages, and the meta values on matched posts all stay exactly where they are &mdash; they belong to your site, not to this plugin.', 'wpbr-bulk-replace')) . "</p>";

    $wpbr_external = wpbr_externally_pinned_dirs();
    echo "<p style=\"margin:0;\">" . esc_html__('Externally pinned staging or backup directories are not deleted automatically during uninstall and must be removed manually if desired.', 'wpbr-bulk-replace');
    if ($wpbr_external) {
        echo " " . esc_html__('On this site that means:', 'wpbr-bulk-replace');
    }
    echo "</p>";
    if ($wpbr_external) {
        echo "<ul style=\"margin:6px 0 0 18px;list-style:disc;\">";
        foreach ($wpbr_external as $wpbr_label => $wpbr_path) {
            echo "<li><code>".esc_html($wpbr_path)."</code> &mdash; ".esc_html($wpbr_label)."</li>";
        }
        echo "</ul>";
    }
    echo "</div>";
    echo "</td></tr>";

    echo "<tr><th scope=\"row\">" . esc_html__('Diagnostics', 'wpbr-bulk-replace') . "</th><td>";
    echo "<label><input type=\"checkbox\" id=\"wpbr_enable_diagnostics\" name=\"enable_diagnostics\" value=\"1\"".(wpbr_get_setting('enable_diagnostics', 0) ? ' checked' : '')." aria-describedby=\"wpbr_enable_diagnostics_help\"> " . esc_html__('Allow the diagnostic pages', 'wpbr-bulk-replace') . "</label>";
    echo "<p class=\"description\" id=\"wpbr_enable_diagnostics_help\" style=\"max-width:640px;\">" . esc_html__('These print raw batch rows, resolved server paths and which plugin files are loaded — useful when something has not behaved as expected. They are off by default because that is more detail than needs to be reachable day to day. Administrator access and a signed link are required either way.', 'wpbr-bulk-replace') . "</p>";
    echo "<p class=\"description\">";
    wpbr_help_link_echo('core.diagnostics.overview', __('Reading a support package before you share it', 'wpbr-bulk-replace'));
    echo "</p>";
    echo "</td></tr>";

    echo "</tbody></table>";
    echo "<p><button type=\"submit\" class=\"button button-primary\">" . esc_html__('Save Settings', 'wpbr-bulk-replace') . "</button></p>";
    echo "</form>";
    echo "</section>";

    echo "<section class=\"wpbr-panel\">";
    echo "<h2>" . esc_html__('Earlier replacements', 'wpbr-bulk-replace') . "</h2>";
    echo "<p class=\"description\" style=\"max-width:640px;\">" . esc_html__('Files replaced before this plugin started keeping versions have no version to put on a link. This looks at the replacements already on record and gives each of those files one, dated to when it was replaced. It changes nothing on your pages or in the Media Library, and it is safe to run again.', 'wpbr-bulk-replace') . "</p>";
    echo "<form method=\"post\">";
    wp_nonce_field('wpbr_index_replacements');
    echo "<input type=\"hidden\" name=\"wpbr_action\" value=\"index_replacements\">";
    echo "<p><button type=\"submit\" class=\"button\">" . esc_html__('Give earlier replacements a version', 'wpbr-bulk-replace') . "</button></p>";
    echo "</form>";
    echo "</section>";

    if (wpbr_diagnostics_enabled()) {
        echo "<section class=\"wpbr-panel\">";
        echo "<h2>" . esc_html__('Diagnostics', 'wpbr-bulk-replace') . "</h2>";
        echo "<form method=\"get\" action=\"".esc_url(admin_url('admin-post.php'))."\" style=\"display:flex;gap:8px;align-items:center;flex-wrap:wrap;\">";
        echo "<input type=\"hidden\" name=\"action\" value=\"wpbr_diagnose\">";
        echo "<input type=\"hidden\" name=\"wpbr_diag_nonce\" value=\"".esc_attr(wp_create_nonce('wpbr_diagnose'))."\">";
        echo "<label for=\"wpbr_diag_filename\">" . esc_html__('Check one file:', 'wpbr-bulk-replace') . "</label>";
        echo "<input type=\"text\" id=\"wpbr_diag_filename\" name=\"filename\" placeholder=\"" . esc_attr__('part of a filename', 'wpbr-bulk-replace') . "\" style=\"width:260px;\">";
        echo "<button type=\"submit\" class=\"button\">" . esc_html__('Run diagnostic', 'wpbr-bulk-replace') . "</button>";
        echo "</form>";
        echo "<p class=\"description\">" . esc_html__('Reports whether a file can be processed, how its URL resolves on disk, and whether every plugin file on the server is the current version.', 'wpbr-bulk-replace') . "</p>";
        echo "</section>";
    }

    wpbr_render_extension_settings();

    echo "</div>";
}

/**
 * Where an add-on's own settings go.
 *
 * This exists so that no add-on ever has to patch this screen to have somewhere
 * to put a field. It is the 'settings' slot, and it behaves three ways on
 * purpose:
 *
 * - No add-on installed: nothing is printed. Not a heading, not an empty panel,
 *   not a list of what the reader has not bought.
 * - Add-on installed and working: its fields render under this heading, inside
 *   their own container.
 * - Add-on installed but unable to draw - a lapsed licence, a version pair it
 *   will not serve: a placeholder that names it. That is the difference between
 *   a customer filing "where did my settings go" and one who can see what
 *   happened.
 */
function wpbr_render_extension_settings() {
    if (!wpbr_slot_features('settings')) return;

    echo "<section class=\"wpbr-panel\">";
    echo "<h2>" . esc_html__('Add-ons', 'wpbr-bulk-replace') . "</h2>";
    wpbr_render_slot('settings');
    echo "</section>";
}

/**
 * What this server can actually do about merging PDFs.
 *
 * On the Settings screen rather than in an error after a failed merge, because
 * the methods are not interchangeable: four of them combine the page objects
 * and one rebuilds the pages as images, and which one runs decides whether the
 * result has selectable text. A reader who can see that before switching the
 * feature on can do something about it.
 */
function wpbr_render_pdf_merge_report() {
    $backends = wpbr_pdf_merge_backends();
    $structural = wpbr_has_structural_pdf_merge();
    $any = false;
    foreach ($backends as $backend) {
        if ($backend['available']) { $any = true; break; }
    }

    echo "<div style=\"margin:10px 0 0;padding:12px 14px;border:1px solid #dcdcde;background:#fff;max-width:760px;\">";
    echo "<p style=\"margin:0 0 8px;font-weight:600;\">" . esc_html__('PDF merge methods on this server', 'wpbr-bulk-replace') . "</p>";

    if (!$any) {
        echo "<p style=\"margin:0 0 8px;\"><strong>" . esc_html__('None available.', 'wpbr-bulk-replace') . "</strong> "
            . esc_html__('Combining will refuse rather than produce anything. Everything below says what would fix it.', 'wpbr-bulk-replace') . "</p>";
    } elseif (!$structural) {
        echo "<p style=\"margin:0 0 8px;\"><strong>" . esc_html__('Only an image-based method is available.', 'wpbr-bulk-replace') . "</strong> "
            . esc_html__('Combining will work, but every page becomes a picture: no selectable text, no embedded fonts, no links, and a much larger file. Installing Ghostscript is the usual fix.', 'wpbr-bulk-replace') . "</p>";
    }

    echo "<table class=\"widefat striped\" style=\"margin:0;\"><thead><tr>";
    echo "<th scope=\"col\">" . esc_html__('Method', 'wpbr-bulk-replace') . "</th>";
    echo "<th scope=\"col\">" . esc_html__('On this server', 'wpbr-bulk-replace') . "</th>";
    echo "<th scope=\"col\">" . esc_html__('Keeps text', 'wpbr-bulk-replace') . "</th>";
    echo "<th scope=\"col\">" . esc_html__('Notes', 'wpbr-bulk-replace') . "</th>";
    echo "</tr></thead><tbody>";

    foreach ($backends as $backend) {
        echo "<tr>";
        echo "<td><strong>" . esc_html($backend['label']) . "</strong></td>";
        echo "<td>" . ($backend['available']
            ? '<span style="color:#008a20;">' . esc_html__('Available', 'wpbr-bulk-replace') . '</span>'
            : '<span style="color:#8c8f94;">' . esc_html__('Unavailable', 'wpbr-bulk-replace') . '</span>') . "</td>";
        echo "<td>" . ($backend['fidelity'] === 'structural'
            ? esc_html__('Yes', 'wpbr-bulk-replace')
            : '<strong>' . esc_html__('No', 'wpbr-bulk-replace') . '</strong>') . "</td>";
        echo "<td>" . esc_html($backend['detail']);
        if ($backend['remedy']) {
            echo "<br><em>" . esc_html($backend['remedy']) . "</em>";
        }
        echo "</td></tr>";
    }

    echo "</tbody></table>";
    echo "<p class=\"description\" style=\"margin:8px 0 0;\">" . esc_html__('They are tried in this order, and the first one that works is used.', 'wpbr-bulk-replace') . "</p>";
    echo "</div>";
}
