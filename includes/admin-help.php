<?php
/**
 * The Help screen.
 *
 * Prose here is written before any batch exists, so there is no selected post
 * type to name and the generic wording is used throughout. Screens that do
 * know the post type use wpbr_post_type_label() instead.
 *
 * Long sentences carry inline markup - <strong>, <code>, <em> - and are
 * translated whole rather than assembled from fragments, so a translator sees
 * a sentence instead of a pile of clauses. Output goes through
 * wp_kses_post(), which permits that markup and nothing dangerous.
 */

if (!defined('ABSPATH')) exit;

function wpbr_render_help_page() {
    if (!current_user_can('manage_options')) return;

    echo "<div class=\"wrap wpbr-admin\">";
    wpbr_admin_header_print(__('Help', 'wpbr-bulk-replace'));
    echo '<div class="wpbr-help">';
    echo '<p class="wpbr-help-intro">' . esc_html__('Choose a topic below, or follow the steps in order. Expand a section for details.', 'wpbr-bulk-replace') . '</p>';
    echo '<nav class="wpbr-help-nav" aria-label="' . esc_attr__('Help topics', 'wpbr-bulk-replace') . '">';
    foreach (array(
        'wpbr-help-start' => __('Getting started', 'wpbr-bulk-replace'),
        'wpbr-help-upload' => __('Upload', 'wpbr-bulk-replace'),
        'wpbr-help-match' => __('Match', 'wpbr-bulk-replace'),
        'wpbr-help-review' => __('Review', 'wpbr-bulk-replace'),
        'wpbr-help-replace' => __('Replace & roll back', 'wpbr-bulk-replace'),
        'wpbr-help-activity' => __('Activity Log', 'wpbr-bulk-replace'),
        'wpbr-help-settings' => __('Settings & storage', 'wpbr-bulk-replace'),
        'wpbr-help-troubleshoot' => __('Troubleshooting', 'wpbr-bulk-replace'),
    ) as $id => $label) {
        echo '<a href="#' . esc_attr($id) . '">' . esc_html($label) . '</a>';
    }
    echo '</nav>';

    echo "<p>" . wp_kses_post(__('This tool takes a folder of new files, works out which existing post each one belongs to, lets you review and correct those decisions, then backs up and replaces the live files. Nothing touches the live site until you reach Backup &amp; Replace, and every replacement keeps a backup you delete on your own schedule.', 'wpbr-bulk-replace')) . "</p>";

    // ---------- Getting started ----------
    echo '<details id="wpbr-help-start" class="wpbr-help-topic" open><summary>' . esc_html__('Getting started', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<h2>" . esc_html__('Starting a batch', 'wpbr-bulk-replace') . "</h2>";
    echo "<p>" . wp_kses_post(__('<strong>Bulk Replace</strong> opens the list of batches, each with a progress bar showing how far through it is. Click <strong>Add New Batch</strong>, give it a label, and <strong>Start Batch</strong> drops you into the wizard.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('The trash icon on a batch deletes it, after a confirmation screen that lets you decide what goes with it &mdash; the staged copies of the uploaded files, the backups of the versions it replaced, and its Activity Log entries are each optional. Deleting a batch <strong>does not undo anything already done to the site</strong>: replaced files stay replaced. If a batch has processed files you might want to reverse, roll them back before deleting, because you lose that ability once the batch is gone.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('Each batch is four steps: <strong>Upload &rarr; Match &rarr; Review &amp; Resolve &rarr; Backup &amp; Replace</strong>. Click any step in the bar at the top to jump to it &mdash; nothing is locked. Completed steps show a checkmark; Review and Backup &amp; Replace show a red count when something needs you.', 'wpbr-bulk-replace')) . "</p>";

    // ---------- Steps ----------
    echo "</div></details>";
    echo '<details id="wpbr-help-upload" class="wpbr-help-topic"><summary>' . esc_html__('Step 1: Upload', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<h3>" . esc_html__('Step 1: Upload', 'wpbr-bulk-replace') . "</h3>";
    echo "<p>" . wp_kses_post(__('Drag files onto the drop zone or click it to browse. PDF, DOC and DOCX are accepted. Uploads run one file at a time in the background with a real progress bar, so a large batch won&rsquo;t hit PHP upload limits. Files already placed in the staging folder by FTP can be pulled in with the <strong>Pick Up Files</strong> button instead.', 'wpbr-bulk-replace')) . "</p>";

    echo "</div></details>";
    echo '<details id="wpbr-help-match" class="wpbr-help-topic"><summary>' . esc_html__('Step 2: Match', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<h3>" . esc_html__('Step 2: Match', 'wpbr-bulk-replace') . "</h3>";
    echo "<p>" . esc_html__('Two things to set:', 'wpbr-bulk-replace') . "</p>";
    echo "<ul style=\"list-style:disc;margin-left:20px;\">";
    echo "<li>" . wp_kses_post(__('<strong>Post type</strong> &mdash; what kind of content these files belong to. Every public post type on the site is offered, so this might be Pages, Products, Staff, Events or anything else you have.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Meta field(s)</strong> &mdash; the custom field holding the file&rsquo;s URL. Add more than one as chips and reorder them: the first field with a value on a given post wins. Useful when a site has a current field and a legacy fallback.', 'wpbr-bulk-replace')) . "</li>";
    echo "</ul>";
    echo "<p>" . wp_kses_post(__('Then click <strong>Run Matching</strong>. Each filename is compared against every published post of that type &mdash; against the post title, and against the filename already attached to it &mdash; and scored.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('If some of your files must never match certain posts however similar the wording, set up a <strong>variant group</strong> in Settings. A group names alternatives that are mutually exclusive &mdash; <code>desktop</code> / <code>mobile</code>, <code>english</code> / <code>spanish</code>, <code>2025</code> / <code>2026</code> &mdash; and a file showing one variant is never matched to a post showing another. Nothing is configured by default, and a group stays out of the way for any file it has no opinion about.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('<strong>Re-running is safe.</strong> Rows you set by hand are left alone, as are anything marked Skip, New Page Needed, Confirmed (New Attachment), or already combined, replaced or verified. Only rows still carrying an automatic match get re-matched. There&rsquo;s a <strong>Refresh Matching</strong> button on Review &amp; Resolve too, which saves your pending edits first and then re-matches.', 'wpbr-bulk-replace')) . "</p>";

    echo "</div></details>";
    echo '<details id="wpbr-help-review" class="wpbr-help-topic"><summary>' . esc_html__('Step 3: Review & Resolve', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<h3>" . esc_html__('Step 3: Review & Resolve', 'wpbr-bulk-replace') . "</h3>";
    echo "<p>" . esc_html__('The main working screen. Each row shows the staged file, the post it matched, a confidence score, the destination filename, a status and a notes field.', 'wpbr-bulk-replace') . "</p>";
    echo "<ul style=\"list-style:disc;margin-left:20px;\">";
    echo "<li>" . wp_kses_post(__('<strong>Change a match</strong> by typing in the post box &mdash; results filter as you type. Picking one updates the destination filename automatically and sets the row to Matched.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Preview</strong> the staged file with the eye icon next to its name; open the matched post&rsquo;s live page with the arrow icon next to the post box.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Filter</strong> by confidence, by status, or by conflicts. The two filter rows combine: picking Medium and Needs Review shows only rows that are both.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Custom Filter</strong> narrows by the matched post&rsquo;s own fields &mdash; tick a field, pick a value, and you can review just one category, or one supplier, or one region, on a single screen.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Bulk Rename</strong> applies a filename template across every matched row. Tags: <code>{title}</code>, <code>{id}</code>, <code>{original}</code>, <code>{ext}</code>, <code>{date}</code>, <code>{date:Ymd}</code>, <code>{date:Y}</code>, <code>{meta:field_name}</code>.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Save Changes</strong> saves only the rows you changed, a few dozen at a time, so a batch of any size saves without changing a server setting. Progress shows beside the button. If the connection drops part-way, what was saved stays saved, your other edits stay on the page, and <em>Retry</em> sends only the rest. Refresh Matching and Bulk Rename save your changes first.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Select rows</strong> to reveal bulk actions: Skip for Now, Confirm New Attachments, Delete, and Combine Files.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Combine Files</strong> merges two or more PDFs into one. Page order matters, so it opens a list first: reorder the files with the arrow buttons or by dragging, until they are in the order you want &mdash; top of the list is the first page. The originals stay in the batch marked as combined, and the final order is recorded in the merged row&rsquo;s notes. It is off until you switch it on in Settings, where you can also see which merge methods your server has &mdash; that decides whether the merged file keeps its selectable text, so it is worth a look before you rely on it.', 'wpbr-bulk-replace')) . "</li>";
    echo "</ul>";

    echo "<h4>" . esc_html__('Statuses', 'wpbr-bulk-replace') . "</h4>";
    echo "<table class=\"widefat striped\" style=\"max-width:700px;\">";
    echo "<thead><tr><th scope=\"col\">" . esc_html__('Status', 'wpbr-bulk-replace') . "</th><th scope=\"col\">" . esc_html__('What it means', 'wpbr-bulk-replace') . "</th></tr></thead>";
    echo "<tbody>";
    echo "<tr><th scope=\"row\">" . esc_html__('Matched', 'wpbr-bulk-replace') . "</th><td>" . esc_html__('Has a post assigned and is ready to process.', 'wpbr-bulk-replace') . "</td></tr>";
    echo "<tr><th scope=\"row\">" . esc_html__('Needs Review', 'wpbr-bulk-replace') . "</th><td>" . esc_html__('Low confidence or no match — wants a human decision.', 'wpbr-bulk-replace') . "</td></tr>";
    echo "<tr><th scope=\"row\">" . esc_html__('Confirmed (New Attachment)', 'wpbr-bulk-replace') . "</th><td>" . esc_html__('The post has no file yet and you have approved creating one. Set by its own button, not the dropdown.', 'wpbr-bulk-replace') . "</td></tr>";
    echo "<tr><th scope=\"row\">" . esc_html__('Skip', 'wpbr-bulk-replace') . "</th><td>" . esc_html__('Deliberately excluded. Hidden from the table unless you activate the Skip filter.', 'wpbr-bulk-replace') . "</td></tr>";
    echo "<tr><th scope=\"row\">" . esc_html__('New Page Needed', 'wpbr-bulk-replace') . "</th><td>" . esc_html__('No post exists for this file yet; parked for separate content work.', 'wpbr-bulk-replace') . "</td></tr>";
    echo "</tbody></table>";
    echo "<p class=\"description\">" . esc_html__('Staged, Combined, Replaced, Verified and Cleaned Up also appear on rows but are set by the tool rather than chosen.', 'wpbr-bulk-replace') . "</p>";

    echo "<h4>" . esc_html__('Posts with no file yet', 'wpbr-bulk-replace') . "</h4>";
    echo "<p>" . wp_kses_post(__('If a matched post has nothing in the configured meta field, the row shows <strong>No existing file</strong> with a Confirm button instead of a filename. Confirming it means the tool will create a brand-new attachment and point the post&rsquo;s field at it, rather than overwriting something. This is deliberately a separate approval because it is a bigger change than swapping a file.', 'wpbr-bulk-replace')) . "</p>";

    echo "<h4>" . esc_html__('Conflicts', 'wpbr-bulk-replace') . "</h4>";
    echo "<p>" . wp_kses_post(__('If two files end up matched to the same post, they would overwrite each other &mdash; so Backup &amp; Replace is blocked until you fix it. Conflicted rows are tinted, explain what they collide with, and have a <strong>Show them</strong> link that highlights the whole group. A Conflicts filter chip appears while any exist.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('Separately, if two <em>different</em> posts share one file on the site, what happens depends on whether both are in this batch. If they are, each gets its own new copy named after itself instead of fighting over the shared one, and you will see a notice about it on the Backup &amp; Replace step.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('<strong>If the other post is not in this batch, that row is refused.</strong> Replacing the file would change a page you did not select, and nothing here will do that quietly. The run continues with every other row; the refused one names the page it shares with, its ID and the field it points through, so you can add it to the batch and replace both together, or give one of them its own file first.', 'wpbr-bulk-replace')) . "</p>";

    echo "<h4>" . esc_html__('Sending it to a reviewer', 'wpbr-bulk-replace') . "</h4>";
    echo "<p>" . wp_kses_post(__('<strong>Download CSV</strong> opens a window with instructions and a copyable email before the download starts, so whoever you send it to knows exactly which columns to edit. <strong>Import File</strong> takes their CSV or XLSX back and matches rows by filename. Imports never overwrite work that is already combined, replaced or verified, and every import is listed in an <strong>Import history</strong> table with an Undo button &mdash; so a bad import is one click to reverse, however long ago you noticed.', 'wpbr-bulk-replace')) . "</p>";

    echo "</div></details>";
    echo '<details id="wpbr-help-replace" class="wpbr-help-topic"><summary>' . esc_html__('Step 4: Backup & Replace', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<h3>" . esc_html__('Step 4: Backup & Replace', 'wpbr-bulk-replace') . "</h3>";
    echo "<p>" . wp_kses_post(__('One table holding every resolved file, at whatever stage it has reached. The <strong>Stage</strong> chips at the top split it into not-yet-processed, processed, and verified.', 'wpbr-bulk-replace')) . "</p>";

    echo "<h4>" . esc_html__('The buttons enable based on what you select', 'wpbr-bulk-replace') . "</h4>";
    echo "<p>" . wp_kses_post(__('Each action applies to the rows in your selection it can actually act on, and ignores the rest. Select everything and hit <strong>Backup &amp; Replace</strong> and it processes the unprocessed ones, leaving anything already done untouched. The button shows how many it will affect when that differs from your selection, and the confirmation says how many are being left alone.', 'wpbr-bulk-replace')) . "</p>";
    echo "<ul style=\"list-style:disc;margin-left:20px;\">";
    echo "<li>" . wp_kses_post(__('<strong>Backup &amp; Replace</strong> &mdash; rows not yet processed.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Roll Back</strong> &mdash; processed rows that still have a backup.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Mark Verified</strong> &mdash; processed rows not already verified.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Delete Backups</strong> &mdash; rows already marked verified that still have a backup.', 'wpbr-bulk-replace')) . "</li>";
    echo "</ul>";
    echo "<p class=\"description\">" . esc_html__('A button grays out only when none of your selected rows qualify, and its tooltip says why.', 'wpbr-bulk-replace') . "</p>";
    echo "<p>" . esc_html__('Working through a long list: click the Staged file or matched-post heading to sort A to Z, click again for Z to A, and a third time to return to the original order. Tick one box, then hold Shift and tick another to select every shown row in between (it follows the filter and sort you have on).', 'wpbr-bulk-replace') . "</p>";

    echo "<h4>" . esc_html__('Processing a selection', 'wpbr-bulk-replace') . "</h4>";
    echo "<p>" . wp_kses_post(__('Tick the rows you want and click <strong>Backup &amp; Replace</strong>. You do not have to do the whole batch at once &mdash; run one file first, check it on the live site, then come back and do the rest. Running it repeatedly is fine; each pass only touches what you selected.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . esc_html__('Before you run anything, the table shows you exactly what will happen to each file:', 'wpbr-bulk-replace') . "</p>";
    echo "<ul style=\"list-style:disc;margin-left:20px;\">";
    echo "<li>" . wp_kses_post(__('<strong>Replace file</strong> &mdash; the post already has a file, and it will be overwritten at the same path so the URL does not change.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Replace &amp; rename</strong> &mdash; you entered a different filename in <em>Rename to</em>. The new file is written under that name, given its own Media Library entry, and the post is pointed at it. The old file stays on the server so anything already linking to it still works. This one <em>can</em> be rolled back: the post goes back to its original file and the renamed copy is removed.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>New attachment</strong> &mdash; the post has no file at all, so one is created and the post&rsquo;s field points at it.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Add missing file</strong> &mdash; the post links to a file that is not actually on the server. The new file is written to the path the page already uses, and a Media Library entry is created or refreshed for it. The link keeps working and the URL does not change. There is nothing to back up in this case, so these rows cannot be rolled back.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li class=\"description\">" . esc_html__('All of these are normal outcomes; none is a problem.', 'wpbr-bulk-replace') . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Rename to</strong> &mdash; the name of the file that gets written. Worth a glance: if a filename here looks unrelated to the post, that post&rsquo;s field is pointing somewhere odd and is worth checking before you overwrite it.', 'wpbr-bulk-replace')) . "</li>";
    echo "</ul>";
    echo "<p>" . wp_kses_post(__('Each row carries an eye icon to preview the staged file and an arrow icon to open the post&rsquo;s page in a new tab, so you can check what you are about to overwrite before committing. On the processed table there is also a document icon that opens the file <em>currently live</em> on that post &mdash; the quickest way to confirm a replacement actually took (clear your cache first, or open it in a private window).', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . esc_html__('For each file it backs up the current version, writes the new one, and refreshes the Media Library record.', 'wpbr-bulk-replace') . "</p>";

    echo "<h4>" . esc_html__('What a run looks like', 'wpbr-bulk-replace') . "</h4>";
    echo "<p>" . wp_kses_post(__('Files go through a few at a time in the background. While that happens the buttons in the toolbar are replaced by a progress bar, and because that toolbar sticks to the top of the screen it stays visible however far down the table you scroll. Alongside the bar you get a percentage, a count, a rough time remaining once it has enough to estimate from, and the name of the file being worked on. <strong>Show details</strong> opens the full running log underneath.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('The table updates as it goes rather than only at the end: each row&rsquo;s Action pill flips to <em>done</em>, <em>failed</em> or <em>skipped</em>, the row tints to match, and its checkbox clears. So you can watch it work down the list, and a failure stands out immediately instead of being buried in the log.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('Keep the tab open while it runs &mdash; the browser will warn you if you try to leave. If it does stop partway (closed tab, dropped connection, server hiccup), nothing is left half-done: every file either completed or was never touched. The outstanding ones simply show as not-yet-processed again, so you select them and run once more. The toolbar stays on <em>Stopped</em> with the log open rather than quietly going back to normal, so an interrupted run is obvious.', 'wpbr-bulk-replace')) . "</p>";

    echo "<h4>" . esc_html__('Rolling back', 'wpbr-bulk-replace') . "</h4>";
    echo "<p>" . wp_kses_post(__('Select processed rows and click <strong>Roll Back</strong>. This genuinely reverses the change rather than just resetting a status:', 'wpbr-bulk-replace')) . "</p>";
    echo "<ul style=\"list-style:disc;margin-left:20px;\">";
    echo "<li>" . wp_kses_post(__('A <em>replaced</em> file has its previous version copied back from the backup, and its Media Library record refreshed.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('A <em>newly created</em> attachment is deleted and the post&rsquo;s field cleared, putting it back to having no file.', 'wpbr-bulk-replace')) . "</li>";
    echo "</ul>";
    echo "<p>" . wp_kses_post(__('The filters are: by action type, by a text search on filename or post title, and a <strong>Custom Filter</strong> on the post&rsquo;s own fields &mdash; so you can process or roll back one category at a time. Filtering unticks anything that scrolls out of view, and Select All only takes what is currently shown, so you cannot act on rows you cannot see.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('Where a backup still exists, <strong>Backup kept</strong> is a link &mdash; it opens the previous version of the file, so you can compare old against new before deciding whether to keep the replacement or roll it back.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . esc_html__('The Backup column tells you per row whether it can be undone. A replaced file needs its backup to still exist — if you have already deleted its backup, that row says so and can no longer be rolled back. Newly created attachments can always be undone.', 'wpbr-bulk-replace') . "</p>";
    echo "<p class=\"description\">" . esc_html__('Rollback restores the file, not anything else. If you edited the post afterwards, those edits stay. And rolling back a newly created attachment leaves that post with an empty file field again, which is correct but worth expecting.', 'wpbr-bulk-replace') . "</p>";

    echo "<h4>" . esc_html__('Verifying and cleaning up', 'wpbr-bulk-replace') . "</h4>";
    echo "<p>" . wp_kses_post(__('Once you have checked a file on the live site, select it and click <strong>Mark Verified</strong>. That is just a record of your own check &mdash; it changes nothing on the site.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('<strong>Delete Backups</strong> then removes the backups for verified rows. This is the one irreversible action in the tool: after it, those rows can no longer be rolled back. Rows you have not marked verified are refused, so cleaning up is always two deliberate steps. Backups are never removed on a timer &mdash; leave them as long as you like.', 'wpbr-bulk-replace')) . "</p>";

    // ---------- Getting better over time ----------
    echo "</div></details>";
    echo '<details id="wpbr-help-improve" class="wpbr-help-topic"><summary>' . esc_html__('Getting better over time', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<hr><h2>" . esc_html__('Getting better over time', 'wpbr-bulk-replace') . "</h2>";
    echo "<p>" . esc_html__('Matching here is deterministic: the same files and the same posts produce the same scores, every run. It does not learn from your corrections, and it does not quietly change its mind between batches — which is what makes a re-run safe.', 'wpbr-bulk-replace') . "</p>";
    echo "<p>" . wp_kses_post(__('Your corrections are still not throwaway work within a batch: rows you set by hand are protected, so <strong>Refresh Matching</strong> never overwrites a decision you already made.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . wp_kses_post(__('Carrying that knowledge <em>between</em> batches &mdash; remembering a correction so next year&rsquo;s copy of the same file matches on its own, managing the shorthand your filenames use, and the terms to ignore &mdash; is what WP Bulk Replace Pro adds. There is a link to it on the Review &amp; Resolve step.', 'wpbr-bulk-replace')) . "</p>";

    // ---------- Activity log ----------
    echo "</div></details>";
    echo '<details id="wpbr-help-activity" class="wpbr-help-topic"><summary>' . esc_html__('Activity Log', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<hr><h2>" . esc_html__('Activity Log', 'wpbr-bulk-replace') . "</h2>";
    echo "<p>" . wp_kses_post(__('Every file processed, rolled back, verified or cleaned up is recorded under <strong>Activity Log</strong>, along with matching runs and reviewer imports. The on-screen log during a run is convenient but disappears; this one persists, so you can check what happened to a particular file days later.', 'wpbr-bulk-replace')) . "</p>";
    echo "<p>" . esc_html__('Filter by batch, action, result, or search a filename. Failed rows are tinted, and the counts at the top tell you at a glance whether a run was clean. If a file did not do what you expected, this is the first place to look — the message column carries the exact reason it was skipped or failed.', 'wpbr-bulk-replace') . "</p>";
    echo "<p class=\"description\">" . esc_html__('Entries are kept in full and cannot be cleared from this screen. Use the Who did it filter to see only what a person, the Assistant or a connected app did.', 'wpbr-bulk-replace') . "</p>";

    // ---------- Settings ----------
    echo "</div></details>";
    echo '<details id="wpbr-help-settings" class="wpbr-help-topic"><summary>' . esc_html__('Settings', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<hr><h2>" . esc_html__('Settings', 'wpbr-bulk-replace') . "</h2>";
    echo "<ul style=\"list-style:disc;margin-left:20px;\">";
    echo "<li>" . wp_kses_post(__('<strong>Filename when replacing</strong> &mdash; <em>Keep</em> overwrites each file in place so its URL never changes. <em>Rename</em> gives every file a consistent name from the template instead, which is the one you want when the existing filenames are a mess; the URL changes and the old file is left on the server. This only sets the default &mdash; any row can be overridden on the Review step.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Naming template</strong> &mdash; used when renaming, and for any post that has no file yet. Same tags as Bulk Rename.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Auto-accept threshold</strong> &mdash; at or above this a match is accepted; below it the row wants review. Default 0.65.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>High confidence threshold</strong> &mdash; cosmetic only; controls where the confidence indicator switches from medium to high. Default 0.85.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Rows per request</strong> &mdash; how much Backup &amp; Replace does per request. Lower it on a slow server. Default 5.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Variant groups</strong> &mdash; alternatives that must never match each other, however similar the wording. Nothing is configured by default.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Staging and backups folders</strong> &mdash; leave blank for the defaults. Both need to be writable by PHP and by whatever account you upload with. To put backups outside the web root, set <code>WPBR_BACKUPS_DIR</code> in <code>wp-config.php</code> instead.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Backups location</strong> &mdash; shows where backups are kept and whether that folder can be read from the web. <em>Check locations</em> lists private folders the plugin can verify; you pick one and confirm. Existing backups are not moved and stay available for rollback.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Add a version to links to replaced files</strong> &mdash; on by default. Adds <code>?updated_on=</code> and the date and time of the replacement to links to files this plugin replaced, so a browser or caching service fetches the new file instead of showing a saved copy. It reaches the links to documents (PDF, Word, Excel and similar files) that WordPress builds from your Media Library on public pages, and links your theme prints through the plugin. It does not change links typed into your content, images, audio or video, and nothing stored is changed. If a download or preview feature stops working for a file you replaced, turn it off.', 'wpbr-bulk-replace')) . "</li>";
    echo "<li>" . wp_kses_post(__('<strong>Combine Files</strong> &mdash; show the PDF merge action. Needs a working merge method on the server; FPDI ships with the plugin and covers most cases.', 'wpbr-bulk-replace')) . "</li>";
    echo "</ul>";

    echo "</div></details>";
    echo '<details id="wpbr-help-storage" class="wpbr-help-topic"><summary>' . esc_html__('Where files live', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<h2>" . esc_html__('Where files live', 'wpbr-bulk-replace') . "</h2>";
    echo "<p>";
    /* translators: %s is an absolute server path. */
    echo wp_kses_post(sprintf(__('Staging: <code>%s</code>', 'wpbr-bulk-replace'), esc_html(wpbr_staging_dir())));
    echo "<br>";
    /* translators: %s is an absolute server path. */
    echo wp_kses_post(sprintf(__('Backups: <code>%s</code>', 'wpbr-bulk-replace'), esc_html(wpbr_backups_dir())));
    echo "</p>";

    // ---------- Troubleshooting ----------
    echo "</div></details>";
    echo '<details id="wpbr-help-troubleshoot" class="wpbr-help-topic"><summary>' . esc_html__('Troubleshooting', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
    echo "<hr><h2>" . esc_html__('If something looks wrong', 'wpbr-bulk-replace') . "</h2>";
    echo "<table class=\"widefat striped\">";
    echo "<thead><tr><th scope=\"col\" style=\"width:34%;\">" . esc_html__('Symptom', 'wpbr-bulk-replace') . "</th><th scope=\"col\">" . esc_html__('What to check', 'wpbr-bulk-replace') . "</th></tr></thead>";
    echo "<tbody>";

    $wpbr_troubleshooting = array(
        array(
            __('Everything matched to obviously wrong posts', 'wpbr-bulk-replace'),
            __('Check the meta field name is exactly right (it is case-sensitive) and that the post type actually has published posts using it. If the filenames and the titles share no words at all, matching has nothing to go on — rename the files closer to the titles, or set those rows by hand.', 'wpbr-bulk-replace'),
        ),
        array(
            __('A row says it matched a post ID with no title', 'wpbr-bulk-replace'),
            __('That post is unpublished or deleted. Pick a different one.', 'wpbr-bulk-replace'),
        ),
        array(
            __('Lots of rows show “No existing file”', 'wpbr-bulk-replace'),
            __('Either those posts genuinely have no file yet, or the wrong meta field is configured. Check one post in the editor before confirming a batch of new attachments.', 'wpbr-bulk-replace'),
        ),
        array(
            __('I clicked an action and nothing seemed to happen', 'wpbr-bulk-replace'),
            __('Look at the toolbar — the buttons are replaced by a progress bar while a run is going. If it finished too fast to notice, check the Activity Log for what it did.', 'wpbr-bulk-replace'),
        ),
        array(
            __('A file did not do what I expected', 'wpbr-bulk-replace'),
            __('Open the Activity Log and search its filename. The message column states exactly why it was skipped or failed.', 'wpbr-bulk-replace'),
        ),
        array(
            __('The Backup & Replace button is grayed out', 'wpbr-bulk-replace'),
            __('Nothing is ticked. Select at least one row.', 'wpbr-bulk-replace'),
        ),
        array(
            __('Backup & Replace will not show at all', 'wpbr-bulk-replace'),
            __('There are unresolved conflicts — the step shows which. Fix or skip them and it unblocks.', 'wpbr-bulk-replace'),
        ),
        array(
            __('A row says it cannot be rolled back', 'wpbr-bulk-replace'),
            __('Its backup was deleted during cleanup. The replacement stands; recovering the old file means finding it elsewhere.', 'wpbr-bulk-replace'),
        ),
        array(
            __('Scanned 0 files', 'wpbr-bulk-replace'),
            __('Check the files are in the staging path shown above and end in .pdf, .doc or .docx.', 'wpbr-bulk-replace'),
        ),
        array(
            __('Cannot write to the staging folder from FTP', 'wpbr-bulk-replace'),
            __('Your upload account and the web server’s PHP user may differ. Ask whoever runs the server to confirm both can write there.', 'wpbr-bulk-replace'),
        ),
        array(
            __('Combine Files fails', 'wpbr-bulk-replace'),
            __('The error names every merge method it tried. Failing that, merge the files in another tool and upload the result as a single file.', 'wpbr-bulk-replace'),
        ),
        array(
            __('An import made a mess', 'wpbr-bulk-replace'),
            __('Use Undo in the Import history table on Review & Resolve.', 'wpbr-bulk-replace'),
        ),
        array(
            __('I replaced a file but the old one still shows', 'wpbr-bulk-replace'),
            __('Usually the replacement worked and a browser, a caching plugin or a CDN is showing a saved copy. On the Backup & Replace step, click the document icon beside the matched post: it always opens the newest file. If that is the new file, clear your page cache and CDN and reload. Links typed into your content, images, audio and video do not get a version marker.', 'wpbr-bulk-replace'),
        ),
        array(
            __('A replaced file looks wrong on the site', 'wpbr-bulk-replace'),
            __('Clear your page cache and check in a private window. If it is genuinely wrong, the backup is still in the backups folder as long as you have not cleaned it up.', 'wpbr-bulk-replace'),
        ),
    );

    foreach ($wpbr_troubleshooting as $wpbr_row) {
        echo "<tr><th scope=\"row\">" . esc_html($wpbr_row[0]) . "</th><td>" . esc_html($wpbr_row[1]) . "</td></tr>";
    }

    echo "</tbody></table>";
    echo "<p>";
    wpbr_help_link_echo('core.replace.old-file-showing', __('Why am I still seeing the old file after replacing it?', 'wpbr-bulk-replace'));
    echo "</p>";

    // ---------- Review requests ----------
    // Only once there is something to ask: before WP Bulk Replace has a
    // WordPress.org listing, this says nothing about reviews at all.
    $wpbr_preference = wpbr_advocacy_preference_html();
    if ($wpbr_preference !== '') {
    echo "</div></details>";
    echo '<details id="wpbr-help-reviews" class="wpbr-help-topic"><summary>' . esc_html__('Review requests', 'wpbr-bulk-replace') . '</summary><div class="wpbr-help-topic-body">';
        echo "<hr><h2>" . esc_html__('Review requests', 'wpbr-bulk-replace') . "</h2>";
        echo "<p>" . esc_html__('Once you have used WPBR Bulk Replace successfully and come back to it or run a second batch, it may ask on the Batches screen whether you would review it on WordPress.org. It never asks in your first session, more than once a session, or over an error, a dialog or a run in progress. This choice is for everyone on this site.', 'wpbr-bulk-replace') . "</p>";
        // Built from escaped parts by wpbr_advocacy_preference_html(), and held
        // to that shape again here.
        echo wp_kses($wpbr_preference, wpbr_advocacy_preference_allowed_html());
    }

    echo "</div></details>";
    // Progressive enhancement only: the summary controls remain fully usable without JS.
    // A topic-index link opens its target before the browser follows the fragment.
    wp_print_inline_script_tag("(function(){var n=document.querySelector('.wpbr-help-nav');if(!n)return;n.addEventListener('click',function(e){var a=e.target.closest('a');if(!a||!n.contains(a))return;var h=a.getAttribute('href')||'';if(h.indexOf('#wpbr-help-')!==0)return;var d=document.getElementById(h.slice(1));if(d&&d.tagName==='DETAILS')d.open=true;});})();");
    echo "</div></div>";
}
