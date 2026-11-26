<?php
/**
 * The admin stylesheet (Direction B), loaded on this plugin's own screens only.
 *
 * One file, scoped to `.wpbr-admin` (every screen's wrapper carries that class), so it cannot reach WordPress's admin or any other
 * plugin. Pro's Network Admin screens load the same file; see `wpbr_admin_style_url()`.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The version a plugin asset is requested with: the plugin version plus a short hash of the FILE'S CONTENT.
 *
 * WHY NOT JUST THE PLUGIN VERSION. The version is the cache key in `style.css?ver=`. An update that changes only an asset (a CSS or JS fix
 * deployed on its own, or a hotfix before a release) keeps the same version, so the URL stays identical and a browser, proxy or CDN that
 * already holds the old file keeps serving it: the fix is on disk and never reaches the reader. A content hash changes exactly when the
 * file does and never otherwise, so a new file always gets a new address and an unchanged file keeps its cached one. The plugin version stays
 * in front of it so a release still changes every address.
 *
 * Read-only and per-request cached (the files are small and only the admin asks). If the file cannot be read the plugin version alone is
 * returned, which is the old behaviour.
 *
 * @param string $relative Path under the plugin's `assets/` folder, e.g. `wpbr-admin.css`.
 * @param string $dir      The plugin directory (default: this plugin's; a test passes its own).
 * @return string
 */
function wpbr_plugin_asset_ver($relative, $dir = '') {
    static $memo = array();
    $version = defined('WPBR_VERSION') ? WPBR_VERSION : '0';
    $dir     = '' === $dir ? (defined('WPBR_PLUGIN_DIR') ? WPBR_PLUGIN_DIR : '') : $dir;
    $file    = rtrim($dir, '/\\') . '/assets/' . ltrim($relative, '/');
    $key     = $file;
    if (!isset($memo[$key]) || $memo[$key]['mtime'] !== @filemtime($file)) {
        $hash         = is_readable($file) ? substr((string) md5_file($file), 0, 8) : '';
        $memo[$key]   = array('mtime' => @filemtime($file), 'ver' => '' === $hash ? $version : $version . '-' . $hash);
    }
    return $memo[$key]['ver'];
}

/** The stylesheet's URL, for anything (Pro's network screens) that wants the same look. */
function wpbr_admin_style_url() {
    return WPBR_PLUGIN_URL . 'assets/wpbr-admin.css';
}

/** The logo mark, as an image URL, for the page header. */
function wpbr_admin_mark_url() {
    return WPBR_PLUGIN_URL . 'assets/wpbr-logo-mark.svg';
}

/**
 * Whether the request is one of this plugin's screens.
 *
 * By the `page` query argument rather than the hook suffix, so the hidden Batch Detail page (registered under no menu) and the
 * network screens are covered by one rule.
 *
 * @return bool
 */
function wpbr_is_admin_screen() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads which screen this is; changes nothing.
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    return $page !== '' && strpos($page, 'wpbr-') === 0;
}

/**
 * The page header: logo mark, eyebrow, the page's own h1, and optional meta chips.
 *
 * Returns HTML, every part escaped here. `<hr class="wp-header-end">` follows it so WordPress puts admin notices after the whole
 * header instead of inside it (it moves notices to just after the first heading unless it finds that marker).
 *
 * @param string   $title   The h1 text (already translated).
 * @param string   $eyebrow Text after "WP Bulk Replace", e.g. "Batch 11". Empty for none.
 * @param string[] $chips   Meta chips, each already-escaped HTML (the batch page passes labelled values with <code>).
 * @param string   $action  An already-escaped link to show at the header's right (the page's main action), or ''.
 * @return string
 */
function wpbr_admin_header($title, $eyebrow = '', array $chips = array(), $action = '') {
    $eyebrow_text = __('WPBR Bulk Replace', 'wpbr-bulk-replace') . ($eyebrow !== '' ? ' · ' . $eyebrow : '');
    $html  = '<header class="wpbr-header">';
    $html .= '<img class="wpbr-mark" src="' . esc_url(wpbr_admin_mark_url()) . '" alt="" width="30" height="27">';
    $html .= '<p class="wpbr-eyebrow">' . esc_html($eyebrow_text) . '</p>';
    $html .= '<h1>' . esc_html($title) . '</h1>';
    if ($action !== '') {
        $html .= '<div class="wpbr-header-action">' . $action . '</div>';
    }
    /**
     * Tools for the header's right edge, after the page's own action: a button or two that belong to every WPBR screen (the Assistant launcher is
     * the first). Return already-escaped HTML; it is passed through wp_kses() with the list below, so only those tags and attributes survive.
     * Return '' for none. A tool that is missing must never leave a gap, so nothing is printed around an empty answer.
     *
     * @param string $tools HTML so far ('').
     * @param string $title The page's h1 text.
     */
    $tools = apply_filters('wpbr_admin_header_tools', '', $title);
    if (is_string($tools) && $tools !== '') {
        $html .= '<div class="wpbr-header-tools">' . $tools . '</div>';
    }
    if ($chips) {
        $html .= '<p class="wpbr-meta">';
        foreach ($chips as $chip) {
            $html .= '<span class="wpbr-chip">' . $chip . '</span>';
        }
        $html .= '</p>';
    }
    $html .= '</header><hr class="wp-header-end">';
    return $html;
}

/** What the header may contain: exactly the tags wpbr_admin_header() writes. */
function wpbr_admin_header_allowed_html() {
    return array(
        'header' => array('class' => true),
        'img'    => array('class' => true, 'src' => true, 'alt' => true, 'width' => true, 'height' => true),
        'p'      => array('class' => true),
        'h1'     => array(),
        'span'   => array('class' => true, 'aria-hidden' => true),
        'code'   => array(),
        'hr'     => array('class' => true),
        'div'    => array('class' => true),
        'a'      => array('class' => true, 'href' => true),
        // A header tool is a button that opens something on the same screen (see the `wpbr_admin_header_tools` filter).
        'button' => array('type' => true, 'id' => true, 'class' => true, 'aria-expanded' => true, 'aria-controls' => true, 'aria-haspopup' => true, 'data-placement' => true),
    );
}

/** Print the header, passed through wp_kses() with the allowed list above. */
function wpbr_admin_header_print($title, $eyebrow = '', array $chips = array(), $action = '') {
    echo wp_kses(wpbr_admin_header($title, $eyebrow, $chips, $action), wpbr_admin_header_allowed_html());
}

/**
 * The glyph for each kind of status. A status always has a glyph AND a word, so colour is never the only signal.
 *
 * @return array<string,string>
 */
function wpbr_status_glyphs() {
    return array(
        'ok'          => "\u{2713}",
        'warn'        => '!',
        'error'       => "\u{2715}",
        'processing'  => "\u{27F3}",
        'paused'      => "\u{2016}",
        'idle'        => "\u{25CB}",
        'off'         => "\u{2013}",
        'unavailable' => "\u{2205}",
        'conflict'    => "\u{21C4}",
        'info'        => 'i',
    );
}

/**
 * A status badge: a solid glyph block and the status word on a tint.
 *
 * Shared by every screen that shows a state (the Activity Log result, the licence state, a network job's status), so they read as
 * one thing. The glyph is decoration (`aria-hidden`); the label is what a screen reader hears.
 *
 * @param string $kind  One of the keys of wpbr_status_glyphs(). Unknown kinds fall back to 'idle'.
 * @param string $label The visible, translated status word.
 * @return string HTML, escaped here.
 */
function wpbr_status_badge($kind, $label) {
    $glyphs = wpbr_status_glyphs();
    $kind   = isset($glyphs[$kind]) ? $kind : 'idle';
    return '<span class="wpbr-badge wpbr-badge--' . esc_attr($kind) . '"><span class="wpbr-badge-glyph" aria-hidden="true">'
        . esc_html($glyphs[$kind]) . '</span><span class="wpbr-badge-label">' . esc_html($label) . '</span></span>';
}

/** What a status badge may contain, for wp_kses(). */
function wpbr_status_badge_allowed_html() {
    return array('span' => array('class' => true, 'aria-hidden' => true));
}

/** Print a status badge. */
function wpbr_status_badge_print($kind, $label) {
    echo wp_kses(wpbr_status_badge($kind, $label), wpbr_status_badge_allowed_html());
}

function wpbr_admin_enqueue_style() {
    if (!wpbr_is_admin_screen()) {
        return;
    }
    wp_enqueue_style('wpbr-admin', wpbr_admin_style_url(), array(), wpbr_plugin_asset_ver('wpbr-admin.css'));
}

if (function_exists('add_action')) {
    add_action('admin_enqueue_scripts', 'wpbr_admin_enqueue_style');
}
