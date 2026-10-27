<?php
/**
 * WPBR's one ask, for the arbiter in `advocacy.php`: a WordPress.org review,
 * earned by replacements that worked and a reason to think they mattered.
 *
 * DDM's install ladder (`includes/admin/advocacy-install.php`) is the model,
 * and its thresholds are not. A map being live on a published page for two
 * weeks means nothing here. What WP Bulk Replace does is replace files, so its
 * success facts are read from the batches themselves:
 *
 *  - A SUCCESSFUL BATCH is one with at least one file replaced that is still
 *    in place: an item Replaced, Verified or Cleaned Up. Rolling a file back
 *    returns its row to Matched (or Confirmed), so a batch rolled back entirely
 *    is not a success, and nothing has to be remembered for that to be true.
 *  - REPEAT USE is either a second successful batch (`repeat_batches`), or a
 *    RETURN: this sign-in began after the first standing replacement was made.
 *    "This sign-in began" is WordPress's own record of the session's login
 *    time, so "came back after it worked" is a fact, not a guess from days.
 *
 * The review is earned by a successful batch AND repeat use. Never by how long
 * the plugin has been installed, which is not a fact this file reads at all.
 *
 * AND ONLY WITH A LISTING TO REVIEW. Until `wpbr_wporg_listed()` is true this
 * ladder offers nothing, so nothing is drawn, enqueued or stored, and Help says
 * nothing about reviews.
 *
 * THE REVIEW IS THE SITE'S. Once any administrator leaves one, or says they
 * already did, nobody on the site is asked again (`wpbr_advocacy_site_answered()`).
 *
 * IT ASKS ON THE BATCHES LIST, the screen an administrator lands on, and never
 * mid-workflow: not on a batch, where a run, a dialog or a conflict may be
 * waiting, and not while a deletion is being confirmed.
 */

if (!defined('ABSPATH')) exit;

/**
 * A stored `processed_at` as a Unix time. Rows are written with
 * `current_time('mysql')`, the site's local time, so WordPress converts it.
 */
function wpbr_advocacy_utc($local) {
    $local = (string) $local;
    if ($local === '' || strpos($local, '0000-00-00') === 0) {
        return 0;
    }
    if (function_exists('get_gmt_from_date')) {
        return (int) get_gmt_from_date($local, 'U');
    }
    // Outside WordPress, read as UTC: WordPress keeps PHP's own zone at UTC too.
    $time = strtotime($local);
    return $time === false ? 0 : (int) $time;
}

/**
 * Batches with replacements still in place, oldest success first: `batch`,
 * `label`, `files` (how many of its rows stand) and `at` (when the first of
 * them was made, UTC). "In place" is what the Batches list counts as done:
 * Replaced, Verified or Cleaned Up.
 */
function wpbr_advocacy_success_rows() {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; read once a request and held by wpbr_advocacy_facts(), and a longer-lived copy would delay the review ask after a replacement.
    $rows = $wpdb->get_results(
        "SELECT i.batch_id AS batch, b.label AS label, COUNT(*) AS files, MIN(i.processed_at) AS first_at
         FROM {$wpdb->prefix}wpbr_batch_items i
         INNER JOIN {$wpdb->prefix}wpbr_batches b ON b.id = i.batch_id
         WHERE i.status IN ('replaced','verified','cleaned_up')
         GROUP BY i.batch_id, b.label
         ORDER BY first_at ASC, i.batch_id ASC
         LIMIT 100"
    );
    $out = array();
    foreach (is_array($rows) ? $rows : array() as $row) {
        $out[] = array(
            'batch' => (int) $row->batch,
            'label' => (string) $row->label,
            'files' => (int) $row->files,
            'at'    => wpbr_advocacy_utc($row->first_at),
        );
    }
    return $out;
}

/**
 * When this sign-in began, as WordPress recorded it, or 0 when it cannot say.
 * Read from the session WordPress already keeps; the token is never stored.
 */
function wpbr_advocacy_session_began($user_id = 0) {
    $user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
    $token = function_exists('wp_get_session_token') ? (string) wp_get_session_token() : '';
    if ($user_id <= 0 || $token === '' || !class_exists('WP_Session_Tokens')) {
        return 0;
    }
    $session = WP_Session_Tokens::get_instance($user_id)->get($token);
    return is_array($session) ? max(0, (int) ($session['login'] ?? 0)) : 0;
}

/**
 * The review's facts, from the successful batches and when this sign-in began.
 * Pure, so what earns the ask is tested as a rule:
 *  batches  -- how many batches have replacements in place;
 *  first    -- the first of them (`batch`, `label`, `files`, `at`), or null;
 *  repeat   -- `repeat_batches` of them;
 *  returned -- this sign-in began after the first standing replacement;
 *  proven   -- a successful batch, and repeat use: `repeat` or `returned`;
 *  step     -- the milestone count "Maybe later" is measured against: one for
 *              each successful batch, so only another one is a new milestone.
 */
function wpbr_advocacy_review_facts(array $rows, $began, array $config) {
    $batches = count($rows);
    $first = $batches > 0 ? (array) $rows[0] : null;
    $first_at = $first !== null ? (int) ($first['at'] ?? 0) : 0;
    $repeat = $batches > 0 && $batches >= (int) $config['repeat_batches'];
    $returned = $first_at > 0 && (int) $began > $first_at;
    return array(
        'batches'  => $batches,
        'first'    => $first,
        'repeat'   => $repeat,
        'returned' => $returned,
        'proven'   => $batches > 0 && ($repeat || $returned),
        'step'     => $batches,
    );
}

/**
 * This site's and this person's facts, read once a request (the card, the
 * answer and Help each ask). The arbiter's request memo holds them, and a test
 * clears it between cases.
 */
function wpbr_advocacy_facts($user_id = 0) {
    $user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
    $memo = &wpbr_advocacy_memo();
    $key = 'review-facts:' . $user_id;
    if (!array_key_exists($key, $memo)) {
        $memo[$key] = wpbr_advocacy_review_facts(
            wpbr_advocacy_success_rows(), wpbr_advocacy_session_began($user_id), wpbr_advocacy_config()
        ) + array('reviewed' => wpbr_advocacy_site()['review'] !== '');
    }
    return $memo[$key];
}

/** The sentence naming the success that earned the ask. */
function wpbr_advocacy_review_body(array $facts) {
    if ($facts['batches'] >= 2) {
        $did = sprintf(
            /* translators: %s: a number of successful replacement batches, two or more. */
            _n('You’ve successfully used WPBR Bulk Replace across %s batch.',
               'You’ve successfully used WPBR Bulk Replace across %s batches.',
               $facts['batches'], 'wpbr-bulk-replace'),
            number_format_i18n($facts['batches'])
        );
    } else {
        $first = (array) $facts['first'];
        $label = trim((string) ($first['label'] ?? ''));
        if ($label === '') {
            /* translators: %s: a batch's number. */
            $label = sprintf(__('Batch %s', 'wpbr-bulk-replace'), number_format_i18n((int) ($first['batch'] ?? 0)));
        }
        $did = sprintf(
            /* translators: %s: a batch's label. */
            __('You’ve successfully used WPBR Bulk Replace on “%s”.', 'wpbr-bulk-replace'),
            $label
        );
    }
    return $did . ' ' . __('If it’s been useful, a short review on WordPress.org helps other people find it.', 'wpbr-bulk-replace');
}

/** `wpbr_advocacy_asks`: WPBR's ladder, which is the review and nothing else. */
function wpbr_advocacy_review_asks($asks, $context) {
    $asks = is_array($asks) ? $asks : array();
    // NO LISTING, NO ASK: not drawn, not counted, not mentioned.
    if (!wpbr_wporg_listed()) {
        return $asks;
    }
    $context = (array) $context + array('screen' => '');
    $f = wpbr_advocacy_facts();
    $asks[] = array(
        'key'     => 'review',
        'title'   => __('Is WPBR Bulk Replace working well for you?', 'wpbr-bulk-replace'),
        'body'    => $f['first'] !== null ? wpbr_advocacy_review_body($f) : __('A short review on WordPress.org helps other people find WPBR Bulk Replace.', 'wpbr-bulk-replace'),
        'go'      => array(__('Leave a review', 'wpbr-bulk-replace'), wpbr_wporg_review_url()),
        'later'   => __('Maybe later', 'wpbr-bulk-replace'),
        'already' => __('I already did', 'wpbr-bulk-replace'),
        'step'    => $f['step'],
        'earned'  => $f['proven'] && !$f['reviewed'],
        'here'    => $context['screen'] === 'batches',
    );
    return $asks;
}

/**
 * An answer, as the site remembers it: a review left, or "I already did", is
 * the site's, so nobody else on it is asked.
 */
function wpbr_advocacy_site_answered($key, $op) {
    if ($key !== 'review' || !in_array($op, array('done', 'already'), true)) {
        return;
    }
    $site = wpbr_advocacy_site();
    $site['review'] = (string) $op;
    update_option(WPBR_ADVOCACY_SITE_OPTION, $site, false);
}

if (function_exists('add_filter')) {
    add_filter('wpbr_advocacy_asks', 'wpbr_advocacy_review_asks', 5, 2);
}
