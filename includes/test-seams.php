<?php
/**
 * The one gate in front of the test-only seams.
 *
 * Its own file so every file that has a seam (the engine, the privacy gate) and every test runner that loads one
 * of them without the other reads the same rule.
 */

if (!defined('ABSPATH')) exit;

/**
 * Whether the test-only seams (filesystem fault injection, the privacy probe's verdict override) may be read.
 *
 * Two conditions, both required: WPBR_RUNNING_TESTS is defined true - which only a test bootstrap does - and the
 * process is the command line. A web request can never satisfy the second, so a constant that leaked into
 * wp-config.php or a mu-plugin still cannot let a request make a verification lie or declare a folder private.
 * The seams are for tests; nothing on a live site's request path reads them.
 */
function wpbr_test_seams_active() {
    return defined('WPBR_RUNNING_TESTS') && WPBR_RUNNING_TESTS && PHP_SAPI === 'cli';
}
