<?php
/**
 * The document links WordPress builds from the Media Library, given a version
 * parameter without the theme having to ask - inside boundaries.
 *
 * WHAT THIS COVERS. When a visitor's page is being built by a GET or HEAD
 * request, and a PDF, a Word, Excel, PowerPoint or OpenDocument file, an RTF, a
 * plain-text or a CSV file that this plugin has replaced is linked through
 * `wp_get_attachment_url()` - which is what `wp_get_attachment_link()`, an ACF
 * file field returned as a URL or an array, and most themes' "download" buttons
 * call - the address comes back with `?updated_on=YYYYMMDD-HHMMSS`.
 *
 * WHAT IT DELIBERATELY DOES NOT COVER, and why each line is drawn where it is.
 *
 *   Stored text. A link typed into a post, a File block, a menu item, a widget, a
 *   page builder's saved layout, a URL held in post meta or an option: the
 *   address is a string somebody saved, and the only way to version it is to
 *   rewrite content as it is displayed. That is global content rewriting, which
 *   can break external links and other plugins, and it is not done. A theme that
 *   prints such a value asks for the version itself - wpbr_versioned_url().
 *
 *   Images. A version on an image's address reaches only the full-size file:
 *   WordPress builds every other size, and the responsive `srcset`, from the
 *   image's metadata, so a page would carry a marker on one candidate and none on
 *   the rest - coverage that looks complete and is not. An image is left exactly
 *   as WordPress makes it.
 *
 *   Audio and video. These are not "links" but media a player is built from, and
 *   WordPress's own players decide what they can play from the file extension at
 *   the end of the address: the [audio], [video] and [playlist] shortcodes and the
 *   media widgets run the address through wp_check_filetype(), whose pattern is
 *   anchored to the end of the string. `song.mp3?updated_on=...` is not an mp3 to
 *   it, and the player quietly becomes a text link. The plugin replaces PDF, DOC
 *   and DOCX files unless a site widens `wpbr_allowed_extensions`, so leaving
 *   media alone costs almost nothing and breaks nothing.
 *
 *   Anything that is not a visitor's page being rendered by a GET or HEAD
 *   request. The admin, admin-ajax, the REST API and any request that asks for
 *   JSON, cron, XML-RPC, WP-CLI, the Customizer, and a form being submitted (POST).
 *   Those are the places an address is READ BACK AND SAVED: the media picker hands
 *   it to the editor, which stores it in a post; a REST client does the same; a
 *   front-end form handler stores what it was given. A stored address carrying a
 *   version is a link pinned to that version, which would go on showing the
 *   previous file after the next replacement - the problem this exists to remove,
 *   made permanent in somebody's content. For the same reason nothing is added
 *   while a post is being saved. This plugin's own replacement, matching and
 *   rollback also run in those places, so they see addresses as they always did.
 *
 *   "Rendered" is drawn at `template_redirect`. Code that runs earlier, or hooked
 *   to that moment itself, is how a file is STREAMED to a visitor, or a redirect
 *   decided, or a path worked out from an address: it asks WordPress for an
 *   attachment's URL in order to do something with it, not to print it. A
 *   template, a shortcode, a widget, a block and everything after
 *   `template_redirect` is printing it. A request that never reaches
 *   `template_redirect` - a plain PHP script that loads WordPress, wp-login.php -
 *   is not a page, and gets the address as it always did.
 *
 *   Files this plugin did not replace. wpbr_versioned_url() answers with the
 *   address it was given for a file it has no record of.
 *
 * WHAT CANNOT BE REMOVED. A page-rendering plugin or theme that takes the address
 * it is handed and works the file's extension or its path out of the text (a
 * `pathinfo()`, a `basename()`, a `str_replace()` of the uploads URL for the
 * uploads directory) now sees `?updated_on=...` on the end for a replaced
 * document. No hook can tell why a caller asked. The guards above remove the
 * cases where the answer is saved; for the rest there are three ways out, in the
 * order to reach for them: `wpbr_unversioned_url( $url )` in the code that needs
 * the plain address, the `wpbr_auto_version_attachment_urls` filter to turn the
 * version off for an attachment or a context, and the setting.
 *
 * TWO FILTERS, AND NOTHING ELSE. `wp_get_attachment_url` adds the parameter;
 * `attachment_url_to_postid` takes it off again when core is asked which
 * attachment an address belongs to, because core cannot match an address that
 * carries a query string and a plugin that round-trips an attachment's own URL
 * through that function must keep getting an answer. Nothing is written to the
 * database, no post content is touched, and a unit test pins the two hooks.
 *
 * NO RECURSION. wpbr_versioned_url() reads this plugin's own record and the
 * uploads folder's location; it never asks WordPress for an attachment URL. The
 * guards below are for a third party's filter that does.
 */

if (!defined('ABSPATH')) exit;

/**
 * Is a visitor's page being rendered right now?
 *
 * Asked by what the request IS rather than by who is logged in: an editor
 * looking at the public site gets the same links a visitor does, and a visitor's
 * request to admin-ajax.php (a "load more" button) is not treated as a page, which
 * costs it the marker and is the side to be wrong on.
 *
 * AFTER `template_redirect`: WordPress has chosen what to show and is showing it.
 * Not before, and not from a callback hooked to it - see the top of this file.
 * A GET or HEAD only: a request that submits something is a request that stores
 * something.
 */
function wpbr_is_public_page_request() {
    if (is_admin()) return false;                                   // wp-admin, admin-ajax.php, admin-post.php
    if (function_exists('wp_doing_ajax') && wp_doing_ajax()) return false;
    if (function_exists('wp_doing_cron') && wp_doing_cron()) return false;

    $rest = function_exists('wp_is_serving_rest_request')
        ? wp_is_serving_rest_request()
        : (defined('REST_REQUEST') && REST_REQUEST);
    if ($rest) return false;

    if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) return false;
    if (defined('WP_CLI') && WP_CLI) return false;
    if (defined('WP_INSTALLING') && WP_INSTALLING) return false;
    if (function_exists('is_customize_preview') && is_customize_preview()) return false;

    // A page is fetched, not submitted. A form handler that re-renders the page
    // it was posted from (a validation error, a thank-you screen) is also the
    // code that stores what it was given, and the side to be wrong on is no marker.
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtolower(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
    if ($method !== 'get' && $method !== 'head') return false;

    // A request that wants JSON is an API client, whatever its path looks like.
    if (function_exists('wp_is_json_request') && wp_is_json_request()) return false;

    // Rendering, not routing. did_action() counts a hook as soon as it starts to
    // fire, so a callback ON template_redirect has to be excluded by name.
    if (!did_action('template_redirect') || doing_action('template_redirect')) return false;

    // Never inside a save: whatever asks for an address there is about to keep it.
    foreach (array('save_post', 'wp_insert_post', 'wp_after_insert_post') as $saving) {
        if (doing_action($saving)) return false;
    }

    return true;
}

/**
 * Is this attachment a document - a file someone opens or downloads, as opposed
 * to an image or to audio and video that a player is built from?
 *
 * By MIME type as WordPress recorded it, so a renamed file is judged by what it
 * is. PDF, RTF, plain text and CSV, and the Word, Excel, PowerPoint and
 * OpenDocument families. Everything else - images, audio, video, archives, and
 * types this plugin does not know - keeps the address WordPress made.
 *
 * @param int $attachment_id An attachment.
 * @return bool
 */
function wpbr_attachment_is_document($attachment_id) {
    $mime = strtolower((string) get_post_mime_type((int) $attachment_id));
    if ($mime === '') return false;

    if (in_array($mime, array('application/pdf', 'application/rtf', 'text/rtf', 'text/plain', 'text/csv', 'application/msword'), true)) {
        return true;
    }
    return preg_match('#^application/vnd\.(ms-(word|excel|powerpoint)\b|openxmlformats-officedocument\.|oasis\.opendocument\.)#', $mime) === 1;
}

/**
 * `wp_get_attachment_url`: the address of an attachment's own file, versioned
 * when it is one this plugin replaced and the request is a public page.
 *
 * Runs late (priority 100) so an offload or CDN plugin has already decided where
 * the file lives, and the parameter goes on the address that is actually printed.
 * An address this plugin cannot map back to the attachment's own file in the
 * uploads folder is returned untouched.
 *
 * @param string $url           The attachment's address.
 * @param int    $attachment_id The attachment.
 * @return string
 */
function wpbr_auto_version_attachment_url($url, $attachment_id) {
    static $busy = false;
    if ($busy || !is_string($url) || $url === '') return $url;

    // Cheapest first: the setting is one option read, and every attachment
    // address on every page passes through here.
    if (!wpbr_cache_busting_enabled()) return $url;
    if (!wpbr_is_public_page_request()) return $url;

    $attachment_id = (int) $attachment_id;
    if ($attachment_id < 1 || !wpbr_attachment_is_document($attachment_id)) return $url;

    // The address must be this attachment's own file, not some other address a
    // filter put in its place. Compared as a path inside the uploads folder, so a
    // CDN host does not matter and an address that does not map is left alone.
    $relative = wpbr_asset_relative_path($url);
    if ($relative === '' || $relative !== wpbr_asset_relative_path(get_attached_file($attachment_id, true))) return $url;

    /**
     * Veto automatic versioning of one attachment's address.
     *
     * For the rare front-end context that SAVES what it reads - a page builder's
     * editor, a front-end form that stores an attachment's URL - where a version
     * pinned into saved content would defeat the point.
     *
     * @since 1.0.0
     * @param bool   $apply         True to add the version parameter.
     * @param string $url           The attachment's address.
     * @param int    $attachment_id The attachment.
     */
    if (!apply_filters('wpbr_auto_version_attachment_urls', true, $url, $attachment_id)) return $url;

    $busy = true;
    try {
        $url = wpbr_versioned_url($url);
    } finally {
        $busy = false;
    }
    return $url;
}

/**
 * Does this address carry the version parameter?
 *
 * By NAME and not by shape, so a site that changed the version text with
 * `wpbr_asset_version_string` is recognized too.
 */
function wpbr_url_has_version_param($url) {
    list(, $query) = wpbr_split_url_decoration($url);
    if ($query === null || $query === '') return false;

    $param = wpbr_asset_version_param($url);

    foreach (explode('&', $query) as $segment) {
        if (rawurldecode(str_replace('+', ' ', explode('=', $segment, 2)[0])) === $param) return true;
    }
    return false;
}

/**
 * `attachment_url_to_postid`: find the attachment for an address that carries
 * this plugin's version parameter.
 *
 * Core matches an address against `_wp_attached_file` as written, so an address
 * with a query string is "not an attachment" to it. Only an address that carries
 * THIS parameter, and only when core found nothing, is retried without its query
 * string and fragment; every other address gets exactly the answer core gave.
 *
 * @param int    $post_id What core found: 0 for nothing.
 * @param string $url     The address it was asked about.
 * @return int
 */
function wpbr_attachment_id_from_versioned_url($post_id, $url) {
    static $busy = false;
    if ($post_id || $busy || !is_string($url) || !wpbr_url_has_version_param($url)) return $post_id;

    $busy = true;
    try {
        $found = (int) attachment_url_to_postid(wpbr_url_without_decoration($url));
    } finally {
        $busy = false;
    }
    return $found ? $found : $post_id;
}

add_filter('wp_get_attachment_url', 'wpbr_auto_version_attachment_url', 100, 2);
add_filter('attachment_url_to_postid', 'wpbr_attachment_id_from_versioned_url', 10, 2);
