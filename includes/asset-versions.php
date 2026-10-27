<?php
/**
 * Version parameters for links to files this plugin has replaced.
 *
 * THE PROBLEM. Replacing a file in place keeps its URL, which is the point: no
 * page that links to it breaks. It is also why a browser, a CDN or a proxy that
 * has already seen that URL can keep serving the old bytes for as long as the
 * response said it could. The file changed; the URL did not; the reader still
 * sees last year's prospectus.
 *
 * THE FIX, AND ITS LIMITS. A link that names the version is a different URL to
 * every cache, so `/uploads/2026/10/handbook.pdf` becomes
 * `/uploads/2026/10/handbook.pdf?updated_on=20261014-093015` once the file has
 * been replaced, and `?updated_on=20261014-093344` after it is replaced again.
 * Nothing is rewritten anywhere. The database keeps the plain URL; this file
 * only ever answers "what should a link to it look like right now?", and only
 * for a file this plugin changed.
 *
 *   - Never-replaced files get no parameter. Versioning every media URL on a
 *     site would be a global content rewrite nobody asked for.
 *   - The stored URL, the guid and the attachment record are never touched.
 *   - A query string or fragment already on a link is kept as written.
 *   - The version parameter is not part of any file path: every path lookup in
 *     this plugin reads the path component of a URL and nothing after it.
 *
 * WHAT COUNTS AS THE VERSION. Each time this plugin writes a live file (a
 * replacement, a repair of a missing file, a rollback restoring the original)
 * it records a time for that file, keyed by its path inside the uploads folder.
 * The link version is the later of that record and the file's own modification
 * time, so a file changed afterwards by something else still gets a new
 * version, and a file whose copy kept an old modification time still gets the
 * recorded one. Two writes inside one second would produce the same
 * `YYYYMMDD-HHMMSS`, so a record is never allowed to equal or precede the one
 * before it: the second replacement within a second is recorded one second
 * ahead. That is the only way two such versions can differ, and it is cheaper
 * than a counter in the URL.
 *
 * WHO CALLS IT. The "open the file now live" link on the Backup & Replace step always does.
 * A theme calls wpbr_versioned_url() (or wpbr_versioned_attachment_url()) where
 * it prints a link to a file that may have been replaced; that is documented in
 * docs/CACHE-BUSTING.md. includes/attachment-links.php calls it for the file
 * links WordPress itself builds from the Media Library on public pages, within
 * the boundaries written at the top of that file.
 *
 * ON UNLESS SWITCHED OFF. "Add a version to links to replaced files" is ticked
 * on a new install and stays ticked on a site whose settings were saved before
 * the setting existed: the default lives in code (wpbr_cache_busting_default())
 * and is applied wherever the stored value is ABSENT. A stored 0 is an explicit
 * choice and is honoured forever. Nothing is written to the database to make
 * the default true, and nothing stored - post meta, attachment URLs, GUIDs, file
 * contents - is ever changed by it.
 */

if (!defined('ABSPATH')) exit;

/** The option that records when each replaced file last changed. */
if (!defined('WPBR_ASSET_VERSIONS_OPTION')) define('WPBR_ASSET_VERSIONS_OPTION', 'wpbr_asset_versions');

/** The query parameter a link carries. Filterable per call and per site. */
if (!defined('WPBR_ASSET_VERSION_PARAM')) define('WPBR_ASSET_VERSION_PARAM', 'updated_on');

// ---------------------------------------------------------------------------
// URL handling
// ---------------------------------------------------------------------------

/**
 * A URL as [base, query, fragment].
 *
 * `query` and `fragment` are null when absent and exclude their delimiter, so
 * "a.pdf?" (an empty query) and "a.pdf" can be told apart and put back as they
 * were.
 */
function wpbr_split_url_decoration($url) {
    $url      = (string) $url;
    $fragment = null;
    $query    = null;

    $hash = strpos($url, '#');
    if ($hash !== false) {
        $fragment = substr($url, $hash + 1);
        $url      = substr($url, 0, $hash);
    }
    $mark = strpos($url, '?');
    if ($mark !== false) {
        $query = substr($url, $mark + 1);
        $url   = substr($url, 0, $mark);
    }
    return array($url, $query, $fragment);
}

/**
 * $url with one query parameter set, and everything else left exactly as it was.
 *
 * Other parameters are copied through as the bytes they were: nothing is parsed
 * and re-encoded, so a signature or a pre-encoded value on the link survives.
 * An existing parameter of the same name is replaced rather than repeated.
 */
function wpbr_url_with_query_param($url, $name, $value) {
    list($base, $query, $fragment) = wpbr_split_url_decoration($url);

    $kept = array();
    if ($query !== null && $query !== '') {
        foreach (explode('&', $query) as $segment) {
            if ($segment === '') continue;
            $key = rawurldecode(str_replace('+', ' ', explode('=', $segment, 2)[0]));
            if ($key === $name) continue;
            $kept[] = $segment;
        }
    }
    $kept[] = rawurlencode($name) . '=' . rawurlencode((string) $value);

    return $base . '?' . implode('&', $kept) . ($fragment !== null ? '#' . $fragment : '');
}

/**
 * The name of the version parameter for $url, after the site's filter.
 *
 * One definition for adding the parameter, recognizing it and taking it off
 * again, so a site that renames it with `wpbr_asset_version_param` is handled the
 * same way everywhere. Reduced to letters, digits, `_` and `-`; one with nothing
 * left falls back to `updated_on`.
 *
 * @param string $url A link, passed to the filter.
 * @return string
 */
function wpbr_asset_version_param($url = '') {
    $param = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) apply_filters('wpbr_asset_version_param', WPBR_ASSET_VERSION_PARAM, $url));
    return $param === '' ? WPBR_ASSET_VERSION_PARAM : $param;
}

/**
 * $url without this plugin's version parameter, and with everything else left
 * as written: its other parameters byte for byte, its fragment, its host.
 *
 * For code that gets a versioned link from WordPress and needs the plain file
 * address to work with - to read the extension, to turn it into a path, to save
 * it. An address with no version parameter comes back unchanged. See
 * `wpbr_auto_version_attachment_urls` for turning the version off for an
 * attachment instead.
 *
 * @param string $url A link, versioned or not.
 * @return string
 */
function wpbr_unversioned_url($url) {
    $url = (string) $url;
    list($base, $query, $fragment) = wpbr_split_url_decoration($url);
    if ($query === null || $query === '') return $url;

    $param = wpbr_asset_version_param($url);
    $kept  = array();
    $found = false;
    foreach (explode('&', $query) as $segment) {
        if ($segment === '') continue;
        if (rawurldecode(str_replace('+', ' ', explode('=', $segment, 2)[0])) === $param) {
            $found = true;
            continue;
        }
        $kept[] = $segment;
    }
    if (!$found) return $url;

    return $base . ($kept ? '?' . implode('&', $kept) : '') . ($fragment !== null ? '#' . $fragment : '');
}

// ---------------------------------------------------------------------------
// Which file is it
// ---------------------------------------------------------------------------

/**
 * The path of a file inside the uploads folder, relative to it, or ''.
 *
 * Accepts a URL (with or without a query string and fragment) or an absolute
 * path. Anything that does not resolve to a place inside uploads is '': a theme
 * asset, a URL with no uploads folder in it, a path that climbs out of the
 * folder. Such a link is told it has no version.
 *
 * THE HOST IS NOT COMPARED, deliberately. The same file is reached at http and
 * https, with and without www, at the old domain of a migrated site, and on the
 * CDN an offload plugin points `wp_get_attachment_url()` at - and a CDN is where
 * a stale copy is most likely to be living. That is also how
 * wpbr_url_to_upload_path() has always read a stored URL. What decides whether a
 * link gets a version is whether this plugin has a record for that file, not
 * where the link says the file is.
 */
function wpbr_asset_relative_path($url_or_path) {
    $given = trim((string) $url_or_path);
    if ($given === '') return '';

    $upload  = wp_upload_dir();
    $basedir = rtrim(str_replace('\\', '/', $upload['basedir']), '/');
    $normal  = str_replace('\\', '/', $given);

    if (strpos($normal, $basedir . '/') === 0) {
        $path = $normal;           // already a filesystem path inside uploads
    } else {
        // Only a URL that names the uploads folder (by its folder name or by the
        // site's uploads URL) is read as one. wpbr_url_to_upload_path() will turn
        // any string into something under uploads, which is right for its callers
        // and wrong for a question as pointed as "is this one of our files?".
        $bare = urldecode(wpbr_url_without_decoration($normal));
        if (strpos($bare, '/' . basename($basedir) . '/') === false && strpos($bare, (string) $upload['baseurl']) === false) return '';
        $path = str_replace('\\', '/', wpbr_url_to_upload_path($given));
    }
    if ($path === '' || strpos($path, $basedir . '/') !== 0) return '';

    $relative = substr($path, strlen($basedir) + 1);
    if ($relative === '' || $relative === false) return '';
    // A path that climbs out and back in again is not a path to trust.
    if (preg_match('#(^|/)\.\.(/|$)#', $relative)) return '';

    return $relative;
}

// ---------------------------------------------------------------------------
// Recording what changed
// ---------------------------------------------------------------------------

/** @return array relative path => unix time */
function wpbr_asset_versions_all() {
    $all = get_option(WPBR_ASSET_VERSIONS_OPTION, array());
    return is_array($all) ? $all : array();
}

/**
 * Record that the live file at $path_or_url has just changed.
 *
 * Called after every successful write to a live file. The recorded time is the
 * later of $at (default: now) and one second past the previous record for the
 * same file, so repeated changes within a second still produce different link
 * versions.
 *
 * Never allowed to disturb the replacement it follows: a database that will not
 * take the record costs the file its version parameter and nothing else.
 *
 * @param string   $path_or_url A live file's path or URL.
 * @param int|null $at          Unix time to record; null for now.
 * @return int The time recorded, or 0 if the file is not inside uploads or the record could not be kept.
 */
function wpbr_asset_version_register($path_or_url, $at = null) {
    $relative = wpbr_asset_relative_path($path_or_url);
    if ($relative === '') return 0;

    $want = $at === null ? time() : (int) $at;

    // Read, merge, write, and look again: two requests recording different
    // files at once can each read the same array and the second write loses the
    // first one's entry. Looking again and retrying makes that a retry rather
    // than a missing version.
    for ($attempt = 0; $attempt < 3; $attempt++) {
        if ($attempt > 0) wp_cache_delete(WPBR_ASSET_VERSIONS_OPTION, 'options');
        $all            = wpbr_asset_versions_all();
        $floor          = isset($all[$relative]) ? (int) $all[$relative] + 1 : 0;
        $time           = max($want, $floor);
        $all[$relative] = $time;
        update_option(WPBR_ASSET_VERSIONS_OPTION, $all, false);

        wp_cache_delete(WPBR_ASSET_VERSIONS_OPTION, 'options');
        $check = wpbr_asset_versions_all();
        if (isset($check[$relative]) && (int) $check[$relative] === $time) return $time;
    }
    return 0;
}

/**
 * When the file at $url_or_path last changed, if this plugin changed it.
 *
 * 0 means "this plugin never replaced it, as far as it knows": a file nobody
 * has recorded keeps its plain URL. For a recorded file the answer is the later
 * of the record and the file's modification time.
 *
 * @return int Unix time, or 0.
 */
function wpbr_asset_version($url_or_path) {
    $relative = wpbr_asset_relative_path($url_or_path);
    if ($relative === '') return 0;

    $all = wpbr_asset_versions_all();
    if (!isset($all[$relative])) return 0;

    $time = (int) $all[$relative];
    $file = rtrim(wp_upload_dir()['basedir'], '/') . '/' . $relative;
    if (is_file($file)) {
        $mtime = (int) filemtime($file);
        if ($mtime > $time) $time = $mtime;
    }
    return $time;
}

/**
 * A unix time as the text a link carries: UTC, `YYYYMMDD-HHMMSS`.
 *
 * UTC so the same file has the same version whichever time zone the server, the
 * site and the reader are in, and across a daylight-saving change.
 */
function wpbr_asset_version_string($time, $url = '') {
    return apply_filters('wpbr_asset_version_string', gmdate('Ymd-His', (int) $time), (int) $time, (string) $url);
}

// ---------------------------------------------------------------------------
// The public helpers
// ---------------------------------------------------------------------------

/**
 * What the "Add a version to links to replaced files" setting is when nobody has
 * ever saved it: ON.
 *
 * A function rather than a literal at each reader, because the Settings screen
 * and the helper must agree and "absent" has to mean the same thing in both. The
 * plugin has not launched, so there is no installed base whose links this
 * could surprise; it is applied at read time, so an install that predates the
 * setting gets it without a migration that would have to guess whether a stored
 * 0 was a decision.
 */
function wpbr_cache_busting_default() {
    return 1;
}

/**
 * The setting as stored, or its default when it was never stored.
 *
 * ABSENT IS NOT OFF. wpbr_get_setting() answers its default for a missing key,
 * and for an empty string; it answers the stored value - 0, '0', false - for
 * anything else, so an explicit OFF is returned as OFF whatever the default is.
 */
function wpbr_cache_busting_setting() {
    return (bool) wpbr_get_setting('cache_bust_links', wpbr_cache_busting_default());
}

/**
 * Are version parameters switched on for public links?
 *
 * On unless the site owner turned it off in Settings. Filterable for a site that
 * wants the decision in code.
 */
function wpbr_cache_busting_enabled() {
    return (bool) apply_filters('wpbr_cache_busting_enabled', wpbr_cache_busting_setting());
}

/**
 * $url, with a version parameter if it names a file this plugin replaced.
 *
 * ```php
 * <a href="<?php echo esc_url( wpbr_versioned_url( $handbook_url ) ); ?>">Handbook</a>
 * ```
 *
 * where `$handbook_url` is the address of a file in the Media Library, however
 * the theme came by it. docs/CACHE-BUSTING.md has the full set of examples.
 *
 * Returns $url untouched (never an error, never an empty string for non-empty
 * input) when any of these is true: the "Add a version to links to replaced
 * files" setting is off and `force` was not passed; the URL is not inside the
 * uploads folder; this plugin has no record of replacing the file. A query
 * string and fragment on $url are kept; a parameter of the same name is
 * replaced, not repeated.
 *
 * Arguments:
 *   - force (bool, false): apply even if the setting is off. WP Bulk Replace's
 *     own admin links pass true; a theme should not.
 *   - param (string, `updated_on`): the parameter name.
 *   - scope (string, `replaced`): `replaced` versions only files this plugin
 *     changed; `any` also versions a file it never touched, from the file's
 *     modification time. Use `any` deliberately: it is a decision about every
 *     link you pass in.
 *
 * Filter `wpbr_versioned_url( $result, $url, $args, $time )` has the last word.
 *
 * @param string $url  A link to a file.
 * @param array  $args See above.
 * @return string
 */
function wpbr_versioned_url($url, $args = array()) {
    $args = wp_parse_args($args, array(
        'force' => false,
        'param' => WPBR_ASSET_VERSION_PARAM,
        'scope' => 'replaced',
    ));
    $param = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) apply_filters('wpbr_asset_version_param', $args['param'], $url));
    if ($param === '') $param = WPBR_ASSET_VERSION_PARAM;

    $original = (string) $url;
    $result   = $original;
    $time     = 0;

    if ($original !== '' && ($args['force'] || wpbr_cache_busting_enabled())) {
        $time = wpbr_asset_version($original);
        if (!$time && $args['scope'] === 'any') {
            $relative = wpbr_asset_relative_path($original);
            $file     = $relative === '' ? '' : rtrim(wp_upload_dir()['basedir'], '/') . '/' . $relative;
            if ($file !== '' && is_file($file)) $time = (int) filemtime($file);
        }
        if ($time) {
            $result = wpbr_url_with_query_param($original, $param, wpbr_asset_version_string($time, $original));
        }
    }

    return apply_filters('wpbr_versioned_url', $result, $original, $args, $time);
}

/**
 * The URL of a Media Library file, versioned the way wpbr_versioned_url() does.
 *
 * @param int   $attachment_id An attachment.
 * @param array $args          As for wpbr_versioned_url().
 * @return string|false The URL, or false if the attachment has none.
 */
function wpbr_versioned_attachment_url($attachment_id, $args = array()) {
    $url = wp_get_attachment_url((int) $attachment_id);
    return $url ? wpbr_versioned_url($url, $args) : $url;
}

// ---------------------------------------------------------------------------
// Earlier replacements
// ---------------------------------------------------------------------------

/**
 * Record the files replaced before versions were being kept.
 *
 * Every replacement made by an earlier build left a row saying so but no record
 * of the file, so those files would keep their plain URL until they were next
 * replaced. This reads those rows once and records each file at the time its row
 * was processed. A file that already has a record, one that no longer exists,
 * and a row that renamed the file (which moved the post to a new URL, so there
 * is no stale copy of it to get past) are left alone. Safe to run again.
 *
 * @param int $seconds Stop after this long and say how much is left.
 * @return array {indexed, skipped, seen, remaining}
 */
function wpbr_asset_versions_backfill($seconds = 15) {
    global $wpdb;

    $deadline = microtime(true) + max(1, (int) $seconds);
    $out      = array('indexed' => 0, 'skipped' => 0, 'seen' => 0, 'remaining' => 0);

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table with no WordPress API; a one-time backfill of version records, which must read the rows as they are now.
    $rows = $wpdb->get_results(
        "SELECT * FROM {$wpdb->prefix}wpbr_batch_items WHERE status IN ('replaced','verified') AND processed_at IS NOT NULL AND matched_post_id IS NOT NULL ORDER BY processed_at ASC, id ASC"
    );
    if (!$rows) return $out;

    $batches = array();
    $known   = wpbr_asset_versions_all();
    $now     = time();

    foreach ($rows as $index => $item) {
        if (microtime(true) > $deadline) {
            $out['remaining'] = count($rows) - $index;
            break;
        }
        $out['seen']++;

        if ($item->created_attachment_id) { $out['skipped']++; continue; }

        if (!isset($batches[$item->batch_id])) {
            $batches[$item->batch_id] = wpbr_get_batch($item->batch_id);
        }
        $batch = $batches[$item->batch_id];
        if (!$batch) { $out['skipped']++; continue; }

        $current = wpbr_reference_current($batch, $item->matched_post_id);
        $url     = isset($current['value']) ? (string) $current['value'] : '';
        $path    = $url === '' ? '' : wpbr_url_to_upload_path($url);
        if ($path === '' || !is_file($path)) { $out['skipped']++; continue; }

        $relative = wpbr_asset_relative_path($path);
        if ($relative === '' || isset($known[$relative])) { $out['skipped']++; continue; }

        // processed_at is stored in the site's time zone; 'U' is the Unix time.
        $when = (int) get_gmt_from_date($item->processed_at, 'U');
        if ($when <= 0 || $when > $now) $when = $now;

        if (wpbr_asset_version_register($path, $when)) {
            $known[$relative] = $when;
            $out['indexed']++;
        } else {
            $out['skipped']++;
        }
    }
    return $out;
}

/**
 * Print an inline script or style block through the WordPress asset APIs.
 *
 * WHY NOT A BARE TAG. WordPress.org asks that scripts and styles go through
 * wp_add_inline_script() / wp_add_inline_style() so a site's CSP nonce,
 * script-loading filters and caching plugins can see them. These pages build
 * their JavaScript and CSS from PHP at the moment they render (a nonce, a batch
 * id, translated labels), and each block must run exactly where it is printed,
 * after the markup it uses and in the order it was written. So a block is
 * collected between wpbr_inline_open() and wpbr_inline_close(), registered as a
 * source-less handle, given its code with the inline API, and printed in place
 * with wp_print_scripts() / wp_print_styles(). Nothing about when it appears,
 * its order, or its content changes.
 *
 * Every echo between open and close is part of the block, including output of
 * helper functions called in between. Blocks do not nest and none returns early.
 *
 * @param string $type 'script' or 'style'.
 */
function wpbr_inline_stack($push = null) {
    static $stack = array();
    if ($push !== null) {
        $stack[] = $push;
        return null;
    }
    return array_pop($stack);
}

function wpbr_inline_open($type) {
    wpbr_inline_stack($type === 'style' ? 'style' : 'script');
    ob_start();
}

function wpbr_inline_close() {
    static $n = 0;
    $type = wpbr_inline_stack();
    $code = trim((string) ob_get_clean());
    if ($type === null || $code === '') return;
    $handle = 'wpbr-inline-' . $type . '-' . (++$n);
    if ($type === 'style') {
        wp_register_style($handle, false, array(), WPBR_VERSION);
        wp_add_inline_style($handle, $code);
        wp_print_styles($handle);
        return;
    }
    wp_register_script($handle, false, array(), WPBR_VERSION, true);
    wp_add_inline_script($handle, $code);
    wp_print_scripts($handle);
}
