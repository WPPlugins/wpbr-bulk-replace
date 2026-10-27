<?php
/**
 * One façade over everything that shapes matching.
 *
 * Three kinds of configuration steer the matcher, and they divide
 * cleanly by who owns them:
 *
 *   Variant groups  built in       structured, small, shipped with the plugin
 *   Ignore terms    built in       generic version and function words
 *   Aliases         nothing        Free has no vocabulary at all
 *
 * The first two are deterministic text mechanics and stay in Free. Anything a
 * site accumulates - the abbreviations its own documents use, the words that
 * appear on everything it publishes - is managed vocabulary, which belongs to
 * the Pro add-on. Free therefore ships the generic lists, reads no stored
 * vocabulary, and exposes a filter for each part so an add-on can supply one
 * without patching anything here.
 *
 * Fresh installs are deliberately neutral. Nothing in this file assumes a
 * subject area, an industry or a post type.
 */

if (!defined('ABSPATH')) exit;

/**
 * Words stripped from filenames and titles before they are compared.
 *
 * These are generic: the way people version and annotate files, plus English
 * function words. They carry no domain knowledge, which is the point - a term
 * that is noise in one library is the distinguishing word in another, so
 * anything subject-specific belongs in the setting, not here.
 *
 * @return string[]
 */
function wpbr_default_noise_words() {
    return array(
        // How people mark up revisions.
        'updated', 'update', 'final', 'revised', 'revision', 'draft', 'copy',
        'new', 'current', 'latest', 'rev', 'version', 'ver',
        // English function words.
        'a', 'and', 'in', 'of', 'the', 'with', 'without',
    );
}

/**
 * The configured ignore terms.
 *
 * Falls back to the generic defaults when the setting has never been saved.
 * A saved empty list is respected as an empty list - deliberately clearing it
 * is a legitimate choice.
 *
 * @return string[]
 */
function wpbr_noise_words() {
    // Free's list is the built-in one and nothing else. Managing a vocabulary -
    // adding the terms that appear on everything a particular site publishes -
    // is the Pro layer, and it arrives through the filter below rather
    // than through a setting Free stores and edits.
    $words = wpbr_default_noise_words();

    /**
     * Filter the words ignored when comparing filenames to titles.
     *
     * This is how a managed vocabulary reaches Free's deterministic matcher.
     * The legacy filter name is still honoured below for anything already
     * hooking it.
     */
    $words = apply_filters('wpbr_noise_words', $words);
    $words = apply_filters('wpbr_signature_noise_words', $words);

    $out = array();
    foreach ((array) $words as $word) {
        $word = wpbr_normalize_variant_token($word);
        if ($word !== '') $out[] = $word;
    }
    return array_values(array_unique($out));
}

/**
 * Parse a comma or newline separated word list from a settings textarea.
 *
 * @param string $raw
 * @return string[]
 */
function wpbr_parse_word_list($raw) {
    $parts = preg_split('/[\r\n,]+/', (string) $raw);
    $out = array();
    foreach ((array) $parts as $part) {
        $part = wpbr_normalize_variant_token($part);
        if ($part !== '') $out[] = $part;
    }
    return array_values(array_unique($out));
}

/**
 * Render a word list back into the textarea format.
 *
 * @param string[] $words
 * @return string
 */
function wpbr_format_word_list($words) {
    return implode(', ', (array) $words);
}

/**
 * The complete matching configuration for a post type.
 *
 * Provided as a single structure so an add-on can inspect or replace the whole
 * picture in one place - a saved matching profile is exactly this shape.
 *
 * @param string $post_type
 * @return array
 */
function wpbr_matching_config($post_type = '') {
    /**
     * Filter the abbreviation expansions used when comparing filenames.
     *
     * Free has no vocabulary of its own and always starts from an empty list:
     * managing abbreviations is the Pro layer. The expansions are a flat
     * map of token to replacement, e.g. array('ug' => 'undergraduate').
     *
     * @since 1.0.0
     * @param array  $aliases   Token to expansion. Empty in Free.
     * @param string $post_type The post type being matched against.
     */
    $aliases = apply_filters('wpbr_aliases', array(), $post_type);

    $config = array(
        'post_type'      => $post_type,
        'noise_words'    => wpbr_noise_words(),
        'variant_groups' => wpbr_variant_groups($post_type),
        'aliases'        => is_array($aliases) ? $aliases : array(),
    );

    /**
     * Filter the whole matching configuration.
     *
     * Applied after the per-part filters, so an add-on can either adjust one
     * part or swap the lot - which is what applying a saved profile does.
     */
    return apply_filters('wpbr_matching_config', $config, $post_type);
}
