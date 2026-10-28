<?php
/**
 * The privacy gate (SAF-7): may this operation put a copy of a document in this folder?
 *
 * It governs the operations that CREATE a copy in the backups or staging folder - an upload to staging,
 * and the first backup before an overwrite. Recovery is never gated: rollback, Retry restore and
 * deleting backups create no new exposure, and blocking them would be harmful.
 *
 * The decision is a pure function of four facts (wpbr_privacy_decide()): what the exposure probe
 * measured, whether the folder is pinned by a wp-config constant, whether it is provably outside the
 * document root, and whether the deployer attested to it for this site, folder and purpose. It lives in
 * the engine, not on a screen, so the browser, a network job in-process, a delegated subsite request and
 * a WP-Cron step all reach the same answer, and no administrator click can change it.
 *
 * INVARIANT: a measured `exposed` result blocks regardless of any attestation, pin or doc-root proof.
 * Nothing in the decision is reachable after that check.
 */

if (!defined('ABSPATH')) exit;

// The recorded private location is one of the two things the gate accepts as "outside the document root".
require_once __DIR__ . '/private-storage.php';

require_once __DIR__ . '/test-seams.php';

/**
 * The decision.
 *
 * @param array $verdict The probe's result: status protected|exposed|unknown, reason when unknown.
 * @param array $facts {
 *     @type bool      $unsupported_storage The folder is on a stream wrapper (s3://, vip://).
 *     @type bool      $pinned              Pinned by a WPBR_*_DIR constant.
 *     @type bool|null $outside_docroot     True when provably outside the document root, null when that cannot be established.
 *     @type bool      $attested            A wp-config attestation covers exactly this site, folder and purpose.
 * }
 * @return array{allow:bool,code:string}
 */
function wpbr_privacy_decide(array $verdict, array $facts) {
    $facts  = $facts + array('unsupported_storage' => false, 'pinned' => false, 'outside_docroot' => null, 'attested' => false);
    $status = isset($verdict['status']) ? $verdict['status'] : 'unknown';
    $reason = isset($verdict['reason']) ? $verdict['reason'] : '';

    // First, and final: a folder that is measurably readable over HTTP is not a place to put a copy.
    if ($status === 'exposed') {
        return array('allow' => false, 'code' => 'blocked_exposed');
    }
    if (!empty($facts['unsupported_storage'])) {
        return array('allow' => false, 'code' => 'blocked_unsupported_storage');
    }
    if ($status === 'protected') {
        return array('allow' => true, 'code' => 'protected');
    }
    if ($status !== 'unknown') {
        return array('allow' => false, 'code' => 'blocked_unproven');
    }

    if ($reason === 'measurement_failed' || $reason === 'mapping_unverified') {
        return !empty($facts['attested'])
            ? array('allow' => true, 'code' => 'allowed_attested')
            : array('allow' => false, 'code' => 'blocked_unmeasured');
    }
    if ($reason === 'unmappable') {
        if (!empty($facts['pinned']) && $facts['outside_docroot'] === true) {
            return array('allow' => true, 'code' => 'allowed_outside_docroot');
        }
        if (!empty($facts['pinned']) && !empty($facts['attested'])) {
            return array('allow' => true, 'code' => 'allowed_attested');
        }
        return array('allow' => false, 'code' => 'blocked_unproven');
    }
    return array('allow' => false, 'code' => 'blocked_unproven');
}

/**
 * Is this folder on a stream wrapper rather than a local disk?
 */
function wpbr_dir_is_stream_wrapper($dir) {
    return (bool) preg_match('#^[a-z][a-z0-9+.\-]*://#i', (string) $dir);
}

/**
 * The identity a wp-config attestation names a site by: host and path, no scheme, no trailing slash.
 */
function wpbr_attestation_site_identity() {
    $parts = wp_parse_url(site_url());
    $host  = isset($parts['host']) ? strtolower($parts['host']) : '';
    $path  = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
    return $host . $path;
}

/**
 * The attestation that covers exactly this site, folder and purpose, or null.
 *
 * Every entry is compared exactly. There are no wildcards, an empty reason voids an entry, and the
 * constant is read on every call and never copied into the database, so removing the entry removes the
 * permission.
 *
 * @return array{reason:string}|null
 */
function wpbr_find_attestation($which, $dir_override = null) {
    if (!defined('WPBR_ATTEST_PRIVATE_DIRS') || !is_array(WPBR_ATTEST_PRIVATE_DIRS)) return null;
    $dir  = ($dir_override !== null && $dir_override !== '') ? (string) $dir_override : wpbr_exposure_dir($which);
    $real = realpath($dir);
    $real = $real === false ? '' : rtrim(str_replace('\\', '/', $real), '/');
    $site = wpbr_attestation_site_identity();
    foreach (WPBR_ATTEST_PRIVATE_DIRS as $entry) {
        if (!is_array($entry)) continue;
        $e_site = isset($entry['site']) ? strtolower(rtrim((string) $entry['site'], '/')) : '';
        $e_dir  = isset($entry['dir']) ? rtrim(str_replace('\\', '/', (string) $entry['dir']), '/') : '';
        $e_for  = isset($entry['which']) ? (string) $entry['which'] : '';
        $e_why  = isset($entry['reason']) ? trim((string) $entry['reason']) : '';
        if ($e_site === '' || $e_dir === '' || $e_why === '' || strpos($e_site, '*') !== false || strpos($e_dir, '*') !== false) continue;
        if ($e_site !== $site || $real === '' || $e_dir !== $real || $e_for !== $which) continue;
        return array('reason' => $e_why);
    }
    return null;
}

/**
 * Is the folder provably outside the document root? True/false when it can be established, null when it cannot.
 *
 * It cannot be established where DOCUMENT_ROOT is absent (WP-CLI, WP-Cron). The answer reached in a
 * request that has a document root is stored with the folder's real path; a background step accepts
 * that stored answer only while the folder and the pin are unchanged.
 */
function wpbr_dir_outside_docroot($which, $dir_override = null) {
    $dir  = ($dir_override !== null && $dir_override !== '') ? (string) $dir_override : wpbr_exposure_dir($which);
    $real = realpath($dir);
    $claim = wpbr_storage_claim($which);
    if ($real === false || $claim === '') return null;
    $real = rtrim(str_replace('\\', '/', $real), '/');
    $key  = sha1(strtolower(untrailingslashit(site_url())) . '|' . $which);
    $proofs = get_option('wpbr_privacy_proofs', array());
    $proofs = is_array($proofs) ? $proofs : array();

    // One reading of the server variable for the whole plugin: cleaned, resolved, and '' when it cannot be trusted.
    $root = wpbr_server_document_root();
    $root = $root !== '' ? $root : false;
    if ($root !== false) {
        $outside = !wpbr_path_is_within($root, $real);
        if ($outside) {
            $proofs[$key] = array('dir' => $real, 'pin' => $claim, 'at' => time());
        } else {
            unset($proofs[$key]);
        }
        update_option('wpbr_privacy_proofs', $proofs, false);
        return $outside;
    }
    if (isset($proofs[$key]) && $proofs[$key]['dir'] === $real && $proofs[$key]['pin'] === $claim) {
        return true;
    }
    return null;
}

/**
 * The folder whose privacy decides for $dir: the top-level staging folder that holds it, else $dir itself.
 *
 * A network job's files sit in a folder inside the MAIN site's staging folder. A rule that denies the staging
 * folder denies everything under it, so the subfolder is exactly as private as its root - and cannot be measured
 * on its own, because the control file the probe places beside a folder would land inside the denied root.
 * Returns '' when the plugin's own staging folder for the current site is the answer.
 *
 * @param string $dir
 * @return string
 */
function wpbr_privacy_root_for($dir) {
    if (wpbr_path_is_within(wpbr_staging_dir(), $dir)) {
        return '';
    }
    if (is_multisite() && (int) get_current_blog_id() !== (int) get_main_site_id()) {
        switch_to_blog(get_main_site_id());
        try {
            $main = wpbr_staging_dir();
        } finally {
            restore_current_blog();
        }
        if (wpbr_path_is_within($main, $dir)) {
            return $main;
        }
    }
    return (string) $dir;
}

/**
 * The gate. Measure (or accept a recent measurement), decide, and say so in words a person can act on.
 *
 * @param string $which   'backups' or 'staging'.
 * @param array  $options max_age: accept a measurement no older than this many seconds (0 = measure now). dir: judge this
 *                        folder instead of the plugin's own for $which (a network job's staging folder). files: the
 *                        names of the files about to be stored; a test file of each one's type must have been refused.
 * @return array{allow:bool,code:string,message:string,attested:bool,attestation_reason:string,verdict:array}
 */
function wpbr_privacy_gate($which, array $options = array()) {
    $max_age  = isset($options['max_age']) ? (int) $options['max_age'] : 600;
    $override = isset($options['dir']) && $options['dir'] !== '' ? (string) $options['dir'] : null;
    $dir      = $override !== null ? $override : wpbr_exposure_dir($which);

    $files   = isset($options['files']) ? array_values(array_map('strval', (array) $options['files'])) : array();

    $verdict = wpbr_privacy_verdict($which, $max_age, $override, $files);

    $attest = wpbr_find_attestation($which, $override);
    $facts  = array(
        'unsupported_storage' => wpbr_dir_is_stream_wrapper($dir),
        'pinned'              => wpbr_storage_claim($which) !== '',
        'outside_docroot'     => (isset($verdict['reason']) && $verdict['reason'] === 'unmappable') ? wpbr_dir_outside_docroot($which, $override) : null,
        'attested'            => $attest !== null,
    );
    $decision = wpbr_privacy_decide($verdict, $facts);

    if ($verdict['status'] === 'exposed' && $attest !== null) {
        $decision['contradicted'] = true;   // the deployer said private; the measurement says otherwise
    }
    $decision['message']            = $decision['allow'] ? '' : wpbr_privacy_message($which, $decision['code'], $verdict, $dir);
    $decision['attested']           = $decision['code'] === 'allowed_attested';
    $decision['attestation_reason'] = $decision['attested'] && $attest ? $attest['reason'] : '';
    $decision['verdict']            = $verdict;
    return $decision + array('contradicted' => false);
}

/**
 * The probe's verdict for a folder, honouring a test seam under WPBR_RUNNING_TESTS only.
 */
function wpbr_privacy_verdict($which, $max_age, $dir_override = null, array $files = array()) {
    if (wpbr_test_seams_active() && isset($GLOBALS['wpbr_test_exposure'])) {
        $v = $GLOBALS['wpbr_test_exposure'];
        if (is_callable($v)) $v = call_user_func($v, $which);
        if (is_string($v)) $v = array('status' => $v);
        if (is_array($v)) return $v + array('status' => 'unknown', 'which' => $which);
    }
    // Per-file-type verdicts, judged by the probe's own rules: array('codes' => ext => HTTP status (a type not
    // listed is refused with 403), 'controls' => ext => bool (a type not listed has its control verified)).
    // `array('codes' => array('txt' => 403, 'pdf' => 200))` is the nginx-in-front-of-Apache host.
    if (wpbr_test_seams_active() && isset($GLOBALS['wpbr_test_exposure_by_extension']) && is_array($GLOBALS['wpbr_test_exposure_by_extension'])) {
        return wpbr_exposure_verdict_from_codes($which, $GLOBALS['wpbr_test_exposure_by_extension'], $files);
    }
    // max_age 0 is "measure for this run": a verdict from the last half minute is this run's own (the first
    // row of a chunk measured it), anything older is measured again. Never a day-old answer, and never one
    // remembered for the life of the process.
    $accept = $max_age > 0 ? $max_age : 30;
    $cached = wpbr_check_dir_exposure($which, false, $dir_override, $files);
    if (!empty($cached['checked_at']) && (time() - (int) $cached['checked_at']) <= $accept) {
        return $cached;
    }
    return wpbr_check_dir_exposure($which, true, $dir_override, $files);
}

/**
 * A verdict built from per-file-type answers through the probe's own judging functions (test seam only).
 */
function wpbr_exposure_verdict_from_codes($which, array $spec, array $files = array()) {
    $codes    = isset($spec['codes']) ? (array) $spec['codes'] : array();
    $controls = isset($spec['controls']) ? (array) $spec['controls'] : array();
    $msg      = wpbr_exposure_messages($which);
    $answers  = array();
    foreach (wpbr_exposure_canary_extensions(array_map('wpbr_exposure_ext_of', $files)) as $ext) {
        $answers[$ext] = isset($codes[$ext]) ? (int) $codes[$ext] : 403;
        if ($answers[$ext] === 200 || !in_array($answers[$ext], array(401, 403, 404), true)) break;
    }
    $base   = array('which' => $which, 'dir' => (string) wpbr_exposure_dir($which), 'checked_at' => time(), 'probed' => array_map('strval', array_keys($answers)));
    $judged = wpbr_exposure_judge_answers($answers, $msg);
    if ($judged !== null) {
        return array_merge($base, $judged);
    }
    $verified = array();
    foreach (array_keys($answers) as $ext) {
        $ok = !isset($controls[$ext]) || $controls[$ext];
        $verified[$ext] = $ok ? array('verified' => true) : array('verified' => false, 'reason' => 'mapping_unverified', 'detail' => $msg['control_unwritable']);
        if (!$ok) break;
    }
    return array_merge($base, wpbr_exposure_judge_controls($verified, (int) reset($answers), $msg));
}

/**
 * What to tell the person: what was found, that nothing was written, and the one thing to do.
 */
function wpbr_privacy_message($which, $code, array $verdict, $dir) {
    $folder = $which === 'staging' ? __('staging folder', 'wpbr-bulk-replace') : __('backups folder', 'wpbr-bulk-replace');
    switch ($code) {
        case 'blocked_exposed':
            return sprintf(
                /* translators: 1: the name of a folder ("backups folder"), 2: its path. */
                __('Blocked: the %1$s (%2$s) can be read from the web. Copies of your documents would be public. Nothing was written. Move the folder out of the web root or ask your host to deny access to it, then try again.', 'wpbr-bulk-replace'),
                $folder, $dir
            );
        case 'blocked_unmeasured':
            return sprintf(
                /* translators: 1: the name of a folder, 2: its path. */
                __('Blocked: the %1$s (%2$s) could not be checked from here, so it cannot be shown to be private. Nothing was written. Allow this site to reach itself over HTTP, or have the deployer attest to the folder in wp-config.php.', 'wpbr-bulk-replace'),
                $folder, $dir
            );
        case 'blocked_unsupported_storage':
            return sprintf(
                /* translators: 1: the name of a folder, 2: its path. */
                __('Blocked: the %1$s (%2$s) is on remote storage, where this plugin cannot guarantee a copy stays private. Nothing was written. Use a local folder.', 'wpbr-bulk-replace'),
                $folder, $dir
            );
        case 'blocked_unproven':
        default:
            return sprintf(
                /* translators: 1: the name of a folder, 2: its path. */
                __('Blocked: the %1$s (%2$s) is not shown to be private. Nothing was written. Point it at a folder outside the web root with WPBR_BACKUPS_DIR or WPBR_STAGING_DIR in wp-config.php.', 'wpbr-bulk-replace'),
                $folder, $dir
            );
    }
}
