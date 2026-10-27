<?php
/**
 * What this plugin can work with on this site.
 *
 * The workflow needs one thing to exist before any of it is useful: a meta
 * field, on some post type, whose value is the URL or path of a file. Without
 * one there is nothing to match against and nothing to replace.
 *
 * Until now a site with no such field found that out four screens in, at the
 * Match step, staring at a dropdown of forty meta keys with no way to tell which
 * - if any - held a file. That is a bad way to learn that a plugin is not for
 * you, and a worse way to learn it after uploading two hundred files.
 *
 * So the question is asked up front and answered with what is actually there.
 *
 * @since 1.0.0
 */

if (!defined('ABSPATH')) exit;

/** How long a scan is trusted before the site is looked at again. */
define('WPBR_SCAN_TTL', 15 * MINUTE_IN_SECONDS);

/**
 * How many published posts the scan is allowed to look at.
 *
 * This is the difference between a screen that opens and one that times out.
 * Finding values that *look like* filenames means `meta_value LIKE '%.pdf%'`,
 * and no index can answer a leading wildcard - so left to itself the query is a
 * full scan of wp_postmeta, which on a real site is millions of rows, with a
 * temporary table and a filesort on top.
 *
 * Bounding the *posts* rather than the meta fixes that: the subquery is answered
 * from the posts index, the join is driven by postmeta's post_id index, and the
 * LIKE only ever runs over one bounded set. The work is then the same on a site
 * with ten thousand posts as on one with ten million.
 *
 * The cost is that a larger site is sampled rather than surveyed. That is an
 * acceptable trade for something whose own screen calls it a guess - and the
 * screen says so when the site is bigger than this.
 */
define('WPBR_SCAN_POST_LIMIT', 5000);

/**
 * Post types worth offering.
 *
 * Public types only, and never attachments: an attachment's file is managed by
 * WordPress, and replacing it through post meta would fight the Media Library
 * rather than complement it.
 *
 * @return string[] Post type names.
 */
function wpbr_scannable_post_types() {
    $types = get_post_types(array('public' => true), 'names');
    unset($types['attachment']);

    /**
     * Filters the post types the site scan looks at.
     *
     * @since 1.0.0
     * @param string[] $types Post type names.
     */
    return array_values((array) apply_filters('wpbr_scannable_post_types', array_values($types)));
}

/**
 * Meta fields on this site whose values look like files this plugin can handle.
 *
 * Deliberately a heuristic, and named as one. It matches on the extension
 * appearing anywhere in the value, which over-offers rather than under-offers:
 * a field listed here that turns out to hold something else costs one glance at
 * the Match step, while a field missed here costs the user the belief that the
 * plugin does not work on their site.
 *
 * Values that are attachment IDs rather than URLs are not found, because Free
 * does not read them. That is stated on the screen rather than left as a silence.
 *
 * @param bool $force Skip the cached result.
 * @return array {
 *     @type array  $fields   Rows of post_type, label, meta_key, posts, sample.
 *     @type int    $posts    Published posts across every scanned type.
 *     @type int    $types    How many post types were looked at.
 *     @type bool   $sampled  True when the site is larger than the scan looks at.
 *     @type int    $limit    How many posts the scan looks at.
 *     @type string $scanned  MySQL datetime of the scan.
 * }
 */
function wpbr_scan_site_for_file_fields($force = false) {
    if (!$force) {
        $cached = get_transient('wpbr_site_scan');
        if (is_array($cached) && isset($cached['fields'])) {
            return $cached;
        }
    }

    global $wpdb;

    $types = wpbr_scannable_post_types();
    $result = array(
        'fields'  => array(),
        'posts'   => 0,
        'types'   => count($types),
        'sampled' => false,
        'limit'   => WPBR_SCAN_POST_LIMIT,
        'scanned' => current_time('mysql'),
    );

    if (!$types) {
        set_transient('wpbr_site_scan', $result, WPBR_SCAN_TTL);
        return $result;
    }

    // The same extensions the uploader accepts, so the scan cannot offer a field
    // holding files the plugin would then refuse.
    $extensions = (array) apply_filters('wpbr_allowed_extensions', array('pdf', 'doc', 'docx'));
    $like_values = array();
    foreach ($extensions as $ext) {
        $ext = preg_replace('/[^a-z0-9]/i', '', (string) $ext);
        if ($ext === '') continue;
        $like_values[] = '%' . $wpdb->esc_like('.' . strtolower($ext)) . '%';
    }
    if (!$like_values) {
        set_transient('wpbr_site_scan', $result, WPBR_SCAN_TTL);
        return $result;
    }

    // WordPress's own count, per type, which it caches and keeps current as posts
    // change status. It is the same number the query this replaced produced.
    foreach ($types as $type) {
        $counts = wp_count_posts($type);
        $result['posts'] += isset($counts->publish) ? (int) $counts->publish : 0;
    }

    // Whether this is a survey or a sample, so the screen can say which.
    $result['sampled'] = $result['posts'] > WPBR_SCAN_POST_LIMIT;

    // The subquery is the point: it bounds the posts first, from the posts index,
    // so the LIKE never runs over the whole of wp_postmeta. See
    // WPBR_SCAN_POST_LIMIT. Newest first, because a field that stopped being
    // used two years ago is not one to suggest starting a batch from.
    //
    // NOT LIKE '_%' excludes WordPress' own private meta: the underscore is
    // escaped, so it means a literal underscore and not "any one character".
    // MIN() gives a sample value for free.
    //
    // The two lists below - the post types, and one LIKE per extension - are
    // as long as the site and the allowed-extensions filter make them. Each is
    // a run of placeholders and nothing else: the only thing interpolated is how
    // many, and every value, the types and the patterns alike, is bound.
    //
    // Neither WordPress.DB.PreparedSQL.InterpolatedNotPrepared nor
    // PreparedSQLPlaceholders.ReplacementsWrongNumber can see that. The first
    // reads "$type_placeholders" inside the string as unprepared SQL; the second
    // counts the placeholders it can read in the source (one) against an
    // argument list it cannot (a variable). Both are the same fact - the length
    // is decided at run time - and the same pattern WordPress core uses for an
    // IN() list. The region is this one statement and these two codes.
    $type_placeholders = implode(',', array_fill(0, count($types), '%s'));
    $like_placeholders = implode(' OR ', array_fill(0, count($like_values), 'pm.meta_value LIKE %s'));
    $args = array_merge($types, array(WPBR_SCAN_POST_LIMIT, $wpdb->esc_like('_') . '%'), $like_values);
    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The only interpolated text is a run of %s placeholders sized by count(); every value is bound.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core's tables have no API that lists meta keys by what their values look like; the result is cached for WPBR_SCAN_TTL by the transient set below, which the sniff does not recognize.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT p.post_type, pm.meta_key,
                COUNT(DISTINCT pm.post_id) AS posts,
                MIN(pm.meta_value) AS sample
         FROM (
                SELECT ID, post_type FROM {$wpdb->posts}
                WHERE post_status = 'publish'
                  AND post_type IN ($type_placeholders)
                ORDER BY ID DESC
                LIMIT %d
              ) p
         INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
         WHERE pm.meta_key NOT LIKE %s
           AND ($like_placeholders)
         GROUP BY p.post_type, pm.meta_key
         ORDER BY posts DESC, pm.meta_key ASC
         LIMIT 25",
        $args
    ));
    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

    foreach ((array) $rows as $row) {
        $result['fields'][] = array(
            'post_type' => $row->post_type,
            'label'     => wpbr_post_type_label_plural($row->post_type),
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A result row naming a field, not arguments to a query.
            'meta_key'  => $row->meta_key,
            'posts'     => (int) $row->posts,
            'sample'    => wpbr_scan_sample_filename($row->sample),
        );
    }

    set_transient('wpbr_site_scan', $result, WPBR_SCAN_TTL);
    return $result;
}

/**
 * The filename part of a sample value, for showing what a field holds.
 *
 * A full URL is too long for a table cell and says less than its last segment.
 * A value that is not a URL or path at all comes back empty rather than being
 * shown as though it were a filename.
 */
function wpbr_scan_sample_filename($value) {
    $value = (string) $value;
    if ($value === '' || strlen($value) > 2000) return '';

    $path = wp_parse_url($value, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        $path = $value;
    }
    $name = basename(rtrim($path, '/'));

    // Only a name that has an extension is worth showing; anything else is
    // likelier to be a slug than a file.
    return (strpos($name, '.') !== false) ? $name : '';
}

/** Forget the cached scan, so the next screen looks at the site again. */
function wpbr_forget_site_scan() {
    delete_transient('wpbr_site_scan');
}
