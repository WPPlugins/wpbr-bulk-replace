<?php
/**
 * Private backup storage: where the backups folder is, which folders have ever held backups, and the
 * properties a candidate location must have before it is trusted.
 *
 * WHAT THIS DECIDES. A folder is acceptable because of what it IS, never because of where it is: private from the web
 * roots this site can learn, writable by the real PHP user, persistent, with room for the file, isolated from other
 * installs, and recoverable by a person outside PHP. The home directory is one candidate among several. A marker
 * file, a constant or a filter NAMES a candidate; none of them establishes anything. Every property is checked.
 *
 * WHAT IT DOES NOT CLAIM. "Private" here means outside every document root this site can learn. It does not mean
 * unreachable over HTTP: another virtual host, an nginx alias or a symlink this code cannot see may still map the path.
 * Complete verification is claimed only after real-host acceptance of the stack.
 *
 * NOTHING MOVES AND NOTHING IS DELETED. Activating a location records the folder it leaves BEFORE the new one is used
 * (and refuses to switch if that record cannot be read back). Every folder that ever held backups stays in
 * wpbr_storage_roots(), so rollback, Retry restore, delete, the live-path hold and uninstall still find old backups
 * whatever the active location is. Roots are only ever added.
 *
 * NOTHING CHANGES UNTIL A LOCATION IS ACTIVATED. With no recorded location, wpbr_backups_dir() answers exactly as it did
 * before this file existed.
 *
 * Functions only; safe to load from uninstall.php.
 */

if (!defined('ABSPATH')) exit;

/** The option holding the active location and the roots ever used. One per site. */
const WPBR_STORAGE_REGISTRY_OPTION = 'wpbr_storage_registry';
/** The network-wide random id that names this install's folder inside a shared root. */
const WPBR_INSTALL_ID_OPTION = 'wpbr_install_id';
/** Names a candidate directory. Establishes nothing about its security. */
const WPBR_PRIVATE_ROOT_MARKER = '.wpbr-private-root';
/** Written inside an install's folder; its content is the install id. */
const WPBR_LOCATION_MARKER = '.wpbr-location';
/** A human-readable note left beside the backups: what this is, which site, how to restore without the plugin. */
const WPBR_LOCATION_NOTE = 'LOCATION.txt';

// -- the registry ----------------------------------------------------------------------------------------------------

/**
 * @return array{v:int,active:array|null,roots:array<int,array>}
 */
function wpbr_storage_registry() {
    $stored = get_option(WPBR_STORAGE_REGISTRY_OPTION, array());
    $stored = is_array($stored) ? $stored : array();
    $roots  = array();
    foreach ((isset($stored['roots']) && is_array($stored['roots']) ? $stored['roots'] : array()) as $root) {
        if (is_array($root) && !empty($root['dir']) && is_string($root['dir'])) $roots[] = $root;
    }
    $active = isset($stored['active']) && is_array($stored['active']) && !empty($stored['active']['dir']) ? $stored['active'] : null;
    return array('v' => 1, 'active' => $active, 'roots' => $roots);
}

/**
 * Write the registry and prove it by reading it back. Roots are merged, never dropped.
 *
 * @return bool True only when what was read back holds every root that was held before and the active record asked for.
 */
function wpbr_storage_registry_write(array $registry) {
    $before = wpbr_storage_registry();
    $merged = $before['roots'];
    $have   = array();
    foreach ($merged as $root) $have[wpbr_storage_norm($root['dir'])] = true;
    foreach ((array) $registry['roots'] as $root) {
        if (!is_array($root) || empty($root['dir'])) continue;
        $k = wpbr_storage_norm($root['dir']);
        if (!isset($have[$k])) {
            $have[$k] = true;
            $merged[] = $root;
        }
    }
    $new = array('v' => 1, 'active' => $registry['active'], 'roots' => array_values($merged));
    if ($new !== $before) {
        update_option(WPBR_STORAGE_REGISTRY_OPTION, $new, false);
    }
    $after = wpbr_storage_registry();
    $kept  = array();
    foreach ($after['roots'] as $root) $kept[wpbr_storage_norm($root['dir'])] = true;
    foreach ($new['roots'] as $root) {
        if (!isset($kept[wpbr_storage_norm($root['dir'])])) return false;
    }
    return ($after['active']['dir'] ?? null) === ($new['active']['dir'] ?? null);
}

/** Normalised path used only to compare two spellings of the same folder. */
function wpbr_storage_norm($path) {
    $path = rtrim(str_replace('\\', '/', (string) $path), '/');
    return $path === '' ? '/' : $path;
}

/**
 * Add a folder to the roots ever used. Idempotent; true when it is on record afterwards.
 */
function wpbr_storage_record_root($dir, $kind, $reason = '') {
    $dir = wpbr_storage_norm($dir);
    if ($dir === '' || $dir === '/') return false;
    $registry = wpbr_storage_registry();
    foreach ($registry['roots'] as $root) {
        if (wpbr_storage_norm($root['dir']) === $dir) return true;
    }
    $registry['roots'][] = array('dir' => $dir, 'kind' => (string) $kind, 'added_at' => time(), 'reason' => (string) $reason);
    if (!wpbr_storage_registry_write($registry)) return false;
    foreach (wpbr_storage_registry()['roots'] as $root) {
        if (wpbr_storage_norm($root['dir']) === $dir) return true;
    }
    return false;
}

// -- the active location --------------------------------------------------------------------------------------------

/**
 * The active private backups folder for THIS site, or '' when none is active.
 *
 * Cheap: reads the record only. Whether the folder is still good is decided by the privacy gate and
 * wpbr_storage_active_problem(), not here; this returns the recorded folder even when it has gone bad, so writes fail
 * loudly there instead of quietly moving to a folder the person did not choose.
 */
function wpbr_storage_active_dir() {
    $registry = wpbr_storage_registry();
    return $registry['active'] ? wpbr_storage_norm($registry['active']['dir']) : '';
}

/**
 * What is wrong with the active location right now, or '' when it is fine.
 *
 * @return string '' | 'missing' | 'moved' | 'marker_missing' | 'marker_mismatch' | 'not_writable'
 */
function wpbr_storage_active_problem() {
    $registry = wpbr_storage_registry();
    if (!$registry['active']) return '';
    $a   = $registry['active'];
    $dir = wpbr_storage_norm($a['dir']);
    if (!is_dir($dir)) return 'missing';
    $real = realpath($dir);
    if ($real === false || (!empty($a['real']) && wpbr_storage_norm($real) !== wpbr_storage_norm($a['real']))) return 'moved';
    $marker = wpbr_storage_marker_path($dir);
    if ($marker === '' || !is_file($marker)) return 'marker_missing';
    if (trim((string) @file_get_contents($marker)) !== (string) ($a['install_id'] ?? '')) return 'marker_mismatch';
    if (!wp_is_writable($dir)) return 'not_writable';
    return '';
}

/**
 * Where an install's marker lives for an active backups folder: the install's own folder (the parent of "backups").
 */
function wpbr_storage_marker_path($backups_dir) {
    $install = wpbr_storage_install_dir($backups_dir);
    return $install === '' ? '' : $install . '/' . WPBR_LOCATION_MARKER;
}

/** The `<root>/wpbr/<install-id>` folder that holds a backups folder, found from the backups folder's path. */
function wpbr_storage_install_dir($backups_dir) {
    $norm = wpbr_storage_norm($backups_dir);
    if (preg_match('#^(.*/wpbr/[0-9a-f]{24})/backups(/site-\d+)?$#', $norm, $m)) return $m[1];
    return '';
}

/** The network-wide install id; created on first need. */
function wpbr_storage_install_id($create = true) {
    $id = (string) get_site_option(WPBR_INSTALL_ID_OPTION, '');
    if (preg_match('/^[0-9a-f]{24}$/', $id)) return $id;
    if (!$create) return '';
    $id = strtolower(bin2hex(random_bytes(12)));
    add_site_option(WPBR_INSTALL_ID_OPTION, $id);
    $read = (string) get_site_option(WPBR_INSTALL_ID_OPTION, '');
    return preg_match('/^[0-9a-f]{24}$/', $read) ? $read : '';
}

/**
 * The backups folder for a site inside a root: `<root>/wpbr/<install-id>/backups`, and `site-<id>` below it for any site
 * but the main one (the convention pinned folders already use).
 */
function wpbr_storage_site_dir($root, $install_id, $blog_id, $is_main) {
    $dir = wpbr_storage_norm($root) . '/wpbr/' . $install_id . '/backups';
    return $is_main ? $dir : $dir . '/site-' . (int) $blog_id;
}

/**
 * The folder a deployer or an administrator fixed for a purpose, which is what lets the gate accept "outside the document
 * root" in place of an HTTP measurement: a wp-config pin, or this site's recorded private location while it is intact.
 *
 * @return string '' when none.
 */
function wpbr_storage_claim($which) {
    $pinned = wpbr_pinned_dir($which);
    if ($pinned !== '') return $pinned;
    if ($which === 'backups' && wpbr_storage_active_dir() !== '' && wpbr_storage_active_problem() === '') {
        return wpbr_storage_active_dir();
    }
    return '';
}

/**
 * Is this folder one uninstall must leave alone: the recorded private location, or any private root ever recorded?
 */
function wpbr_storage_dir_is_preserved($dir) {
    $real = realpath((string) $dir);
    if ($real === false) return false;
    $registry = wpbr_storage_registry();
    $private  = array();
    if ($registry['active']) {
        $private[] = $registry['active']['dir'];
        if (!empty($registry['active']['root'])) $private[] = $registry['active']['root'];
    }
    foreach ($registry['roots'] as $root) {
        if (isset($root['kind']) && $root['kind'] === 'private') $private[] = $root['dir'];
    }
    foreach ($private as $p) {
        $rp = realpath($p);
        if ($rp === false) continue;
        $rp = wpbr_storage_norm($rp);
        $r  = wpbr_storage_norm($real);
        if ($r === $rp || strpos($r . '/', $rp . '/') === 0 || strpos($rp . '/', $r . '/') === 0) return true;
    }
    return false;
}

// -- every folder that ever held backups --------------------------------------------------------------------------

/**
 * Every folder that holds, or ever held, this site's backups. The first is where new backups go.
 *
 * Always includes the folders this plugin has ever defaulted to (the uploads default, the admin setting, a wp-config pin)
 * even if nothing recorded them, so a site that never recorded a root still finds what it always found.
 *
 * @return string[] Normalised, de-duplicated paths. They need not exist.
 */
function wpbr_storage_roots() {
    $dirs   = array(wpbr_backups_dir());
    $upload = wp_upload_dir();
    $dirs[] = $upload['basedir'] . '/wpbr-backups';
    $pinned = wpbr_pinned_dir('backups');
    if ($pinned !== '') $dirs[] = $pinned;
    if (function_exists('wpbr_get_setting')) {
        $custom = wpbr_validate_custom_dir(wpbr_get_setting('backups_dir', ''));
        if ($custom) $dirs[] = $custom;
    }
    $registry = wpbr_storage_registry();
    foreach ($registry['roots'] as $root) $dirs[] = $root['dir'];
    if ($registry['active']) $dirs[] = $registry['active']['dir'];

    $out = array();
    foreach ($dirs as $dir) {
        // A backup is a LOCAL file by rule. A folder derived from a platform's own uploads location (vip://..., s3://...) is not a
        // root: asking a stream wrapper whether it is a directory is a network call, and its answer means nothing here.
        if (function_exists('wpbr_ref_is_stream_uri') && wpbr_ref_is_stream_uri($dir)) continue;
        $dir = wpbr_storage_norm($dir);
        if ($dir !== '' && $dir !== '/' && !in_array($dir, $out, true)) $out[] = $dir;
    }
    return $out;
}

/**
 * Is this path inside any folder that holds or held this site's backups?
 */
function wpbr_path_in_storage_roots($path) {
    foreach (wpbr_storage_roots() as $root) {
        if (is_dir($root) && wpbr_path_is_within($root, $path)) return true;
    }
    return false;
}

/**
 * Every protected backup in every root, as the markers describe them.
 *
 * @return array<string,array|null>
 */
function wpbr_protected_backups_in_roots() {
    $found = array();
    foreach (wpbr_storage_roots() as $root) {
        if (!is_dir($root)) continue;
        foreach (wpbr_protected_backups_in($root) as $path => $info) {
            if (!isset($found[$path])) $found[$path] = $info;
        }
    }
    return $found;
}

// -- the properties of a candidate ----------------------------------------------------------------------------------

/**
 * The document roots this site can learn, as real paths.
 *
 * DOCUMENT_ROOT exists only in a web request; ABSPATH, wp-content and the uploads folder are always known. A site may add
 * the roots of its other virtual hosts with the wpbr_known_document_roots filter. What is not listed here cannot be
 * excluded, which is a residual risk stated in the docs, not a gap this code papers over.
 *
 * @return array{roots:string[],has_document_root:bool}
 */
function wpbr_storage_document_roots() {
    $roots = array();
    $has   = false;
    $doc   = isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT']) ? sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT'])) : '';
    if ($doc !== '' && @realpath($doc) !== false) {
        $roots[] = @realpath($doc);
        $has     = true;
    }
    $upload = wp_upload_dir();
    foreach (array(ABSPATH, defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : '', $upload['basedir']) as $path) {
        if ($path !== '' && @realpath($path) !== false) $roots[] = @realpath($path);
    }
    foreach ((array) apply_filters('wpbr_known_document_roots', array()) as $path) {
        if (is_string($path) && $path !== '' && @realpath($path) !== false) $roots[] = @realpath($path);
    }
    $out = array();
    foreach ($roots as $r) {
        $r = wpbr_storage_norm($r);
        if (!in_array($r, $out, true)) $out[] = $r;
    }
    return array('roots' => $out, 'has_document_root' => $has);
}

/** Folder names that mean "a site's public root" on common hosts. */
function wpbr_storage_public_folder_names() {
    return array('public_html', 'htdocs', 'www', 'httpdocs', 'public', 'web', 'html', 'wwwroot');
}

/**
 * Property: is the folder outside every known document root?
 *
 * @param string $path  The folder (need not exist; its nearest existing ancestor is resolved).
 * @param array  $docs  wpbr_storage_document_roots().
 * @return array{status:string,detail:string} status: pass | fail | unverified
 */
function wpbr_storage_check_private($path, array $docs) {
    $real = wpbr_storage_resolve($path);
    if ($real === '') return array('status' => 'fail', 'detail' => __('The folder cannot be resolved to a real path.', 'wpbr-bulk-replace'));
    if (wpbr_dir_is_stream_wrapper($path)) return array('status' => 'fail', 'detail' => __('Remote stream storage is not supported.', 'wpbr-bulk-replace'));
    if (!$docs['has_document_root']) {
        return array('status' => 'unverified', 'detail' => __('No document root is known in this request (command line or background job), so this can only be verified in a web request.', 'wpbr-bulk-replace'));
    }
    foreach ($docs['roots'] as $root) {
        if ($real === $root || strpos($real . '/', $root . '/') === 0) {
            /* translators: %s is a path, a number or a name inserted into the sentence. */
            $detail = sprintf(__('The folder is inside a web root (%s).', 'wpbr-bulk-replace'), $root);
            return array('status' => 'fail', 'detail' => $detail);
        }
    }
    // Inside a folder that looks like another site's public root (an addon domain's parent is the primary site's root).
    $segments = explode('/', trim($real, '/'));
    array_pop($segments);   // the folder itself may carry any name
    foreach ($segments as $segment) {
        if (in_array(strtolower($segment), wpbr_storage_public_folder_names(), true)) {
            /* translators: %s is a path, a number or a name inserted into the sentence. */
            $detail = sprintf(__('The folder is under a directory named "%s", which is usually a site\'s public root.', 'wpbr-bulk-replace'), $segment);
            return array('status' => 'fail', 'detail' => $detail);
        }
    }
    return array('status' => 'pass', 'detail' => __('Outside the web roots this site can learn. Not a claim that no server maps it.', 'wpbr-bulk-replace'));
}

/** The real path of a folder that may not exist yet: the nearest existing ancestor resolved, the rest appended. */
function wpbr_storage_resolve($path) {
    $path = wpbr_storage_norm($path);
    $tail = array();
    $probe = $path;
    while ($probe !== '' && $probe !== '/' && !@file_exists($probe)) {
        $tail[] = basename($probe);
        $probe  = dirname($probe);
    }
    $real = @realpath($probe === '' ? '/' : $probe);
    if ($real === false) return '';
    $real = wpbr_storage_norm($real);
    return $tail ? rtrim($real, '/') . '/' . implode('/', array_reverse($tail)) : $real;
}

/**
 * Property: can the real PHP user create, read back and delete a file here? And is the folder safe to share a filesystem with?
 *
 * @return array{status:string,detail:string,mode:string,owner:string}
 */
function wpbr_storage_check_writable($dir) {
    $out = array('status' => 'fail', 'detail' => '', 'mode' => '', 'owner' => '');
    clearstatcache(true, $dir);   // a mode changed a moment ago must be read as it is now
    if (!@is_dir($dir)) {
        $out['detail'] = __('The folder does not exist.', 'wpbr-bulk-replace');
        return $out;
    }
    $perms = @fileperms($dir);
    if ($perms !== false) {
        $out['mode']  = substr(sprintf('%o', $perms), -4);
        $out['owner'] = (string) @fileowner($dir) . ':' . (string) @filegroup($dir);
        if (($perms & 0002) && !($perms & 01000)) {
            $out['detail'] = __('The folder is writable by every account on this machine and has no sticky bit; another account could replace files in it.', 'wpbr-bulk-replace');
            return $out;
        }
    }
    $probe = rtrim($dir, '/') . '/.wpbr-write-test-' . bin2hex(random_bytes(6));
    $bytes = 'wpbr-write-test:' . bin2hex(random_bytes(8));
    $ok    = false;
    if (@file_put_contents($probe, $bytes) === strlen($bytes) && @file_get_contents($probe) === $bytes) $ok = true;
    if (is_file($probe)) @unlink($probe); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removing the test file this check just made.
    if (!$ok) {
        $out['detail'] = __('A test file could not be written and read back by the web server\'s user.', 'wpbr-bulk-replace');
        return $out;
    }
    $out['status'] = 'pass';
    if ($perms !== false && ($perms & 0004)) {
        $out['status'] = 'warn';
        /* translators: %s is a file mode such as 0755. */
        $out['detail'] = sprintf(__('The folder is readable by every account on this machine (mode %s).', 'wpbr-bulk-replace'), $out['mode']);
    }
    return $out;
}

/**
 * The filesystem type of the mount that holds a path, from the text of /proc/mounts.
 *
 * @return string '' when it cannot be told.
 */
function wpbr_storage_mount_type($real_path, $mounts_text) {
    $real_path = wpbr_storage_norm($real_path);
    $best = '';
    $type = '';
    foreach (preg_split('/\R/', (string) $mounts_text) as $line) {
        $f = preg_split('/\s+/', trim($line));
        if (count($f) < 3) continue;
        $point = wpbr_storage_norm(preg_replace_callback('/\\\\([0-7]{3})/', function ($m) { return chr(octdec($m[1])); }, $f[1]));
        if (($point === '/' || $real_path === $point || strpos($real_path . '/', $point . '/') === 0) && strlen($point) >= strlen($best)) {
            $best = $point;
            $type = strtolower($f[2]);
        }
    }
    return $type;
}

/**
 * The device id (st_dev) of a path, or its nearest existing ancestor; -1 when it cannot be read.
 */
function wpbr_storage_device($path) {
    $probe = wpbr_storage_norm($path);
    while ($probe !== '' && $probe !== '/' && !@file_exists($probe)) $probe = dirname($probe);
    clearstatcache(true, $probe);
    $st = $probe === '' ? false : @stat($probe);
    return is_array($st) && isset($st['dev']) ? (int) $st['dev'] : -1;
}

/**
 * Does this PHP run inside a container (Docker, Podman, Kubernetes, LXC)? Best effort, and only ever used to withhold a pass.
 *
 * @param bool|null $seam Test seam: the answer.
 * @return bool True when a sign of a container was found. False means none was found, not that there is none: where the
 *              files that would show it are hidden (open_basedir), nothing can be concluded, and the callers do not rely on false.
 */
function wpbr_storage_in_container($seam = null) {
    if ($seam !== null) return (bool) $seam;
    foreach (array('/.dockerenv', '/run/.containerenv') as $marker) {
        if (@file_exists($marker)) return true;
    }
    $cgroup = @is_readable('/proc/1/cgroup') ? (string) @file_get_contents('/proc/1/cgroup') : '';
    return $cgroup !== '' && (bool) preg_match('#/(docker|kubepods|containerd|libpod|lxc)[/.\-]#i', $cgroup);
}

/**
 * Property: is there evidence the folder will still be there after a restart?
 *
 * WHAT COUNTS AS EVIDENCE. Only the mount table. It names the filesystem that holds the folder, and a real disk
 * filesystem (ext4, xfs, btrfs, zfs ...) on a machine that is not a container is evidence of storage that survives a
 * restart. Nothing else is: in particular NOT the folder sharing a disk with the site's uploads. Co-location shows the
 * folder is no less durable than the uploads, and says nothing about whether either survives - both can sit on a container's
 * own storage, which is discarded when the container is replaced. It is reported as information (`colocated`) and never
 * changes the result.
 *
 * Fail-closed. Refused: under the system temp folders; on a RAM-backed filesystem; on a container's own layer (overlay,
 * aufs); on a real disk inside a container, where a mounted volume and a throwaway one look the same from here. Flagged but
 * allowed: network and shared-from-host mounts, which last as long as the server does. Anything else - including an
 * unreadable mount table, which is common under open_basedir - is 'unverified', and unverified is a refusal.
 *
 * @param string|null $mounts_text Test seam: the content of /proc/mounts ('' = unreadable).
 * @param string[]|null $temp_dirs Test seam: the folders treated as system temporary space.
 * @param array|null $devices Test seam: device ids, keys candidate, anchors (list); used only for the `colocated` note.
 * @param bool|null $container Test seam: whether this is a container.
 * @return array{status:string,detail:string,basis:string,fstype:string,colocated:?bool} status: pass | warn | fail | unverified.
 *         basis is 'mount_table' when the mount table decided, else 'none'.
 */
function wpbr_storage_check_persistent($path, $mounts_text = null, $temp_dirs = null, $devices = null, $container = null) {
    $real = wpbr_storage_resolve($path);
    $out  = array('status' => 'unverified', 'detail' => '', 'basis' => 'none', 'fstype' => '', 'colocated' => null);

    $temp = $temp_dirs !== null ? (array) $temp_dirs : array(wpbr_storage_norm(sys_get_temp_dir()), '/tmp', '/var/tmp', '/run', '/dev/shm', '/var/run');
    foreach (array_unique(array_filter($temp)) as $tmp) {
        $t = @realpath($tmp) !== false ? wpbr_storage_norm(@realpath($tmp)) : $tmp;
        if ($real === $t || strpos($real . '/', $t . '/') === 0) {
            /* translators: %s is a path, a number or a name inserted into the sentence. */
            $out['detail'] = sprintf(__('The folder is under %s, which is cleared by the system.', 'wpbr-bulk-replace'), $t);
            $out['status'] = 'fail';
            return $out;
        }
    }

    // Information only: does the folder share a disk with the site's uploads? Never a reason to pass.
    if ($devices === null) {
        $upload  = wp_upload_dir();
        $devices = array('candidate' => wpbr_storage_device($real), 'anchors' => array(wpbr_storage_device($upload['basedir']), wpbr_storage_device(defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH)));
    }
    $cand = (int) $devices['candidate'];
    $out['colocated'] = $cand >= 0 ? in_array($cand, array_map('intval', (array) $devices['anchors']), true) : null;

    if ($mounts_text === null) {
        $mounts_text = @is_readable('/proc/mounts') ? @file_get_contents('/proc/mounts') : '';
    }
    $type = $mounts_text ? wpbr_storage_mount_type($real, $mounts_text) : '';
    $out['fstype'] = $type;

    if ($type === '') {
        $out['detail'] = $out['colocated']
            ? __('This host does not let the plugin read which kind of storage the folder is on. It is on the same disk as your uploads, which shows it is no less durable than your media but does not show that the disk survives a restart (a container\'s own storage does not), so it was not used.', 'wpbr-bulk-replace')
            : __('This host does not let the plugin read which kind of storage the folder is on, so it cannot be shown to survive a restart and was not used.', 'wpbr-bulk-replace');
        return $out;
    }
    $out['basis'] = 'mount_table';

    if (in_array($type, array('tmpfs', 'ramfs', 'devtmpfs'), true)) {
        /* translators: %s is a path, a number or a name inserted into the sentence. */
        $out['detail'] = sprintf(__('The folder is on a %s filesystem, which is lost at restart.', 'wpbr-bulk-replace'), $type);
        $out['status'] = 'fail';
        return $out;
    }
    if (in_array($type, array('overlay', 'overlayfs', 'aufs', 'unionfs'), true)) {
        /* translators: %s is a filesystem type such as overlay. */
        $out['detail'] = sprintf(__('The folder is on a container\'s own storage (%s), which is discarded when the container is replaced. Use a folder on a mounted volume.', 'wpbr-bulk-replace'), $type);
        $out['status'] = 'fail';
        return $out;
    }
    if (in_array($type, array('nfs', 'nfs4', 'cifs', 'smbfs', 'smb3', 'afs', 'ceph', '9p', 'virtiofs'), true) || strpos($type, 'fuse') === 0) {
        /* translators: %s is a filesystem type such as nfs4. */
        $out['detail'] = sprintf(__('The folder is on a network or shared mount (%s); it lasts as long as the server behind that mount does, and write ordering depends on it.', 'wpbr-bulk-replace'), $type);
        $out['status'] = 'warn';
        return $out;
    }
    $disks = array('ext2', 'ext3', 'ext4', 'xfs', 'btrfs', 'zfs', 'f2fs', 'jfs', 'reiserfs', 'nilfs2', 'ufs', 'hfs', 'hfsplus', 'apfs', 'ntfs', 'ntfs3', 'vfat', 'exfat');
    if (in_array($type, $disks, true)) {
        if (wpbr_storage_in_container($container)) {
            /* translators: %s is a filesystem type such as ext4. */
            $out['detail'] = sprintf(__('The folder is on a %s disk, but this site runs in a container, where a mounted volume and a throwaway one look the same from here. It cannot be shown to survive a restart, so it was not used.', 'wpbr-bulk-replace'), $type);
            return $out;
        }
        /* translators: %s is a filesystem type such as ext4. */
        $out['detail'] = sprintf(__('On a %s disk.', 'wpbr-bulk-replace'), $type);
        $out['status'] = 'pass';
        return $out;
    }
    /* translators: %s is a filesystem type. */
    $out['detail'] = sprintf(__('The folder is on a filesystem of an unrecognised kind (%s), so it cannot be shown to survive a restart and was not used.', 'wpbr-bulk-replace'), $type);
    return $out;
}

/**
 * How much free space a set of backups needs: every remaining backup copy, the temporary sibling copy a verified overwrite
 * writes (rows run one at a time, so the largest one), and ONE safety margin on the total - the larger of a fixed floor and
 * a percentage. A margin per file would demand gigabytes for a batch of thousands of small ones.
 *
 * @param int[] $file_sizes Sizes, in bytes, of the files whose backups are still to be made.
 * @return int Bytes.
 */
function wpbr_storage_bytes_needed_for(array $file_sizes) {
    $sizes  = array_map(function ($s) { return max(0, (int) $s); }, $file_sizes);
    $sum    = array_sum($sizes);
    $temp   = $sizes ? max($sizes) : 0;
    $base   = $sum + $temp;
    $margin = max(16 * 1024 * 1024, (int) ceil($base * 0.10));
    return $base + $margin;
}

/** The room one backup of a file of this size needs (see wpbr_storage_bytes_needed_for()). */
function wpbr_storage_bytes_needed($file_bytes) {
    return wpbr_storage_bytes_needed_for(array((int) $file_bytes));
}

/**
 * Property: is there room for these backups?
 *
 * @param int[]    $file_sizes Sizes, in bytes, of the files still to be backed up in this run.
 * @param int|null $free_bytes Test seam: free space, bytes.
 * @return array{status:string,detail:string,needed:int,free:int}
 */
function wpbr_storage_check_room($dir, array $file_sizes, $free_bytes = null) {
    $need = wpbr_storage_bytes_needed_for($file_sizes);
    $free = $free_bytes;
    if ($free === null && function_exists('wpbr_test_seams_active') && wpbr_test_seams_active() && isset($GLOBALS['wpbr_test_free_space'])) {
        $seam = $GLOBALS['wpbr_test_free_space'];   // test seam: a number, or a function returning one, honoured only while the tests run
        $free = (int) (is_callable($seam) ? call_user_func($seam) : $seam);
    }
    if ($free === null) {
        $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
    }
    if ($free === false || $free === null) {
        return array('status' => 'warn', 'detail' => __('Free space could not be read on this host.', 'wpbr-bulk-replace'), 'needed' => $need, 'free' => -1);
    }
    if ((float) $free < $need) {
        /* translators: 1: an amount of disk space needed, 2: an amount free. */
        $detail = sprintf(__('About %1$s is needed and %2$s is free.', 'wpbr-bulk-replace'), size_format($need), size_format((float) $free));
        return array('status' => 'fail', 'detail' => $detail, 'needed' => $need, 'free' => (int) $free);
    }
    return array('status' => 'pass', 'detail' => '', 'needed' => $need, 'free' => (int) $free);
}

/**
 * The sizes of the live files whose backups a batch has still to make: rows waiting to overwrite an existing file.
 * Conservative: a row that ends up not taking a backup is still counted.
 *
 * @param object   $batch
 * @param object[] $items The batch's rows.
 * @return array<int,int> row id => bytes
 */
function wpbr_storage_remaining_backup_sizes($batch, array $items) {
    $sizes = array();
    foreach ($items as $item) {
        if ($item->status !== 'matched' || !$item->matched_post_id) continue;
        $ref  = wpbr_reference_current($batch, $item->matched_post_id);
        $url  = is_array($ref) && !empty($ref['value']) ? $ref['value'] : '';
        $path = $url !== '' ? wpbr_url_to_upload_path($url) : '';
        $size = $path !== '' && $path !== false && is_file($path) ? @filesize($path) : false;
        $sizes[(int) $item->id] = $size === false ? 0 : (int) $size;
    }
    return $sizes;
}

/**
 * Before a row is processed: does the private location have room for every backup still to make in the batch?
 *
 * Only a recorded private location is checked here; a site without one behaves as it always did. Read live, so a disk
 * that fills during the run stops the next row before it writes anything.
 *
 * @param array<int,int> $remaining row id => bytes for the rows not yet processed
 * @return array|null null when there is nothing to refuse; otherwise the failed room result.
 */
function wpbr_storage_batch_space_refusal(array $remaining) {
    if (wpbr_storage_active_dir() === '') return null;
    $room = wpbr_storage_check_room(wpbr_backups_dir(), array_values($remaining));
    return $room['status'] === 'fail' ? $room : null;
}

// -- is the folder published by the web server? ---------------------------------------------------------------------

/** The most requests one alias check may make, and the longest it may take. */
const WPBR_ALIAS_PROBE_MAX_REQUESTS = 60;
const WPBR_ALIAS_PROBE_MAX_SECONDS  = 25;

/**
 * The hosts an alias check asks at: the site's own (as it is reached, with any port) and up to five more names the operator
 * has declared with the wpbr_alias_probe_hosts filter (a mapped domain, an addon domain). Declared names must be host names:
 * no addresses, no localhost, no paths, so a name cannot steer the request at an internal service.
 *
 * @param string[] $extra More names, for the host probe.
 * @return array<int,array{host:string,own:bool}>
 */
function wpbr_storage_probe_hosts(array $extra = array()) {
    $hosts = array();
    foreach (array(home_url(), site_url()) as $url) {
        $u = wp_parse_url($url);
        if (empty($u['host'])) continue;
        $host = $u['host'] . (empty($u['port']) ? '' : ':' . $u['port']);
        $hosts[strtolower($host)] = array('host' => $host, 'own' => true);
    }
    $declared = array_merge((array) apply_filters('wpbr_alias_probe_hosts', array()), $extra);
    $added = 0;
    foreach ($declared as $name) {
        $name = strtolower(trim((string) $name));
        if ($added >= 5 || isset($hosts[$name])) continue;
        if (!preg_match('/^(?=.{1,253}(?::\d{1,5})?$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}(:\d{1,5})?$/', $name)) continue;
        $hosts[$name] = array('host' => $name, 'own' => false);
        $added++;
    }
    return array_values($hosts);
}

/**
 * Ask the web server whether it publishes a folder, at a bounded set of addresses an alias or another site on the host would
 * use. Best effort, and never a proof of privacy.
 *
 * It places three small canary files (txt, pdf, zip) in the EXISTING, writable folder, asks for them at
 * `<scheme>://<host>/<the folder's last 1, 2 and 3 path segments>/<canary>` on each host from wpbr_storage_probe_hosts(),
 * and removes every file again whatever happens. It creates nothing else and makes at most
 * WPBR_ALIAS_PROBE_MAX_REQUESTS requests in WPBR_ALIAS_PROBE_MAX_SECONDS.
 *
 * Three results, kept apart on purpose:
 *   exposed                           a canary came back with its token at an address asked. Confirmed; the folder is refused.
 *   not_exposed_on_tested_addresses   every planned address answered and none served it. Says nothing about addresses not
 *                                     asked: an alias at an unusual path, or a virtual host this site does not know of.
 *   unverified                        it could not be asked properly (folder missing or not writable, a request failed, the
 *                                     time or request limit was reached first). Neither exposed nor cleared.
 *
 * @param string $dir  An existing folder.
 * @param array  $opts hosts: more host names (validated like the filter's).
 * @return array{result:string,detail:string,asked:int,answered:int,errors:int,served:string[],hosts:string[],leftover:string[],limited:bool}
 */
function wpbr_storage_probe_aliases($dir, array $opts = array()) {
    $dir = wpbr_storage_norm($dir);
    $out = array('result' => 'unverified', 'detail' => '', 'asked' => 0, 'answered' => 0, 'errors' => 0, 'served' => array(), 'hosts' => array(), 'leftover' => array(), 'limited' => false);
    if (!@is_dir($dir) || !wp_is_writable($dir)) {
        $out['detail'] = __('The folder does not exist yet or cannot be written, so it could not be asked about. The check places three small files in an existing folder and removes them.', 'wpbr-bulk-replace');
        return $out;
    }

    $token = bin2hex(random_bytes(8));
    $made  = array();
    $urls  = array();
    try {
        foreach (array('txt', 'pdf', 'zip') as $ext) {
            $name = 'wpbr-alias-canary-' . $token . '.' . $ext;
            if (@file_put_contents($dir . '/' . $name, 'wpbr-alias-canary:' . $token) === strlen('wpbr-alias-canary:' . $token)) $made[$ext] = $name;
        }
        if (count($made) < 3) {
            $out['detail'] = __('The test files could not be written, so the folder could not be asked about.', 'wpbr-bulk-replace');
            return $out;
        }

        $scheme   = wp_parse_url(home_url(), PHP_URL_SCHEME) === 'https' ? 'https' : 'http';
        $segments = array_values(array_filter(explode('/', $dir), 'strlen'));
        foreach (wpbr_storage_probe_hosts(isset($opts['hosts']) ? (array) $opts['hosts'] : array()) as $h) {
            $out['hosts'][] = $h['host'];
            for ($k = 1; $k <= min(3, count($segments)); $k++) {
                $prefix = implode('/', array_slice($segments, -$k));
                foreach ($made as $name) {
                    $urls[] = array($scheme . '://' . $h['host'] . '/' . wpbr_storage_urlencode_path($prefix) . '/' . $name, $h['own']);
                }
            }
        }
        $planned = count($urls);
        if ($planned > WPBR_ALIAS_PROBE_MAX_REQUESTS) {
            $urls = array_slice($urls, 0, WPBR_ALIAS_PROBE_MAX_REQUESTS);
            $out['limited'] = true;
        }

        $started = microtime(true);
        foreach ($urls as $item) {
            if ((microtime(true) - $started) > WPBR_ALIAS_PROBE_MAX_SECONDS) {
                $out['limited'] = true;
                break;
            }
            $args = array('timeout' => 5, 'redirection' => 0, 'sslverify' => false, 'headers' => array('Cache-Control' => 'no-cache'));
            $response = $item[1] ? wp_remote_get($item[0], $args) : wp_safe_remote_get($item[0], $args);
            $out['asked']++;
            if (is_wp_error($response)) {
                $out['errors']++;
                continue;
            }
            $out['answered']++;
            if ((int) wp_remote_retrieve_response_code($response) === 200 && strpos((string) wp_remote_retrieve_body($response), $token) !== false) {
                $out['served'][] = $item[0];
                break;   // confirmed; no need to ask further
            }
        }
    } finally {
        foreach ($made as $name) {
            if (is_file($dir . '/' . $name)) @unlink($dir . '/' . $name); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removing the canary files this check just placed.
        }
        $out['leftover'] = array_values(array_filter((array) glob($dir . '/wpbr-alias-canary-' . $token . '.*')));
    }

    if ($out['served']) {
        $out['result'] = 'exposed';
        /* translators: %s is a web address. */
        $out['detail'] = sprintf(__('A test file in this folder was served by the web server at %s. The folder is published and cannot be used.', 'wpbr-bulk-replace'), $out['served'][0]);
    } elseif ($out['errors'] === 0 && !$out['limited'] && $out['asked'] > 0 && $out['asked'] === $out['answered']) {
        $out['result'] = 'not_exposed_on_tested_addresses';
        /* translators: 1: a number of requests, 2: a number of host names. */
        $out['detail'] = sprintf(__('A test file was not served at any of the %1$s addresses asked on %2$s host name(s). That covers the addresses an alias or another site on this host would usually use; it does not rule out others.', 'wpbr-bulk-replace'), number_format_i18n($out['asked']), number_format_i18n(count($out['hosts'])));
    } else {
        /* translators: 1: a number of requests that failed, 2: a number of requests made. */
        $out['detail'] = sprintf(__('The folder could not be asked about properly (%1$s of %2$s requests failed or a limit was reached), so it is neither shown to be published nor cleared.', 'wpbr-bulk-replace'), number_format_i18n($out['errors']), number_format_i18n($out['asked']));
    }
    if ($out['leftover']) {
        $out['detail'] .= ' ' . __('A test file could not be removed; delete the files named wpbr-alias-canary-* from the folder.', 'wpbr-bulk-replace');
    }
    return $out;
}

/** A path with each segment URL-encoded. */
function wpbr_storage_urlencode_path($path) {
    return implode('/', array_map('rawurlencode', explode('/', $path)));
}

/** The probe's result as a property of a candidate, in the shape the checks use. */
function wpbr_storage_published_property(array $probe) {
    $status = array('exposed' => 'exposed', 'not_exposed_on_tested_addresses' => 'tested')[$probe['result']] ?? 'unverified';
    return array('status' => $status, 'detail' => $probe['detail'], 'result' => $probe['result'], 'asked' => $probe['asked'], 'hosts' => $probe['hosts'], 'served' => $probe['served']);
}

/**
 * Verify a candidate ROOT (not yet a layout) against every property. Nothing here chooses or activates.
 *
 * @param string $root Absolute path of the root a layout would be made inside.
 * @param array  $args { Test seams and context.
 *     @type array|null  $docs   wpbr_storage_document_roots() result.
 *     @type string|null $mounts Content of /proc/mounts.
 *     @type int|null    $free   Free bytes.
 * }
 * @return array{ok:bool,properties:array<string,array>}
 */
function wpbr_storage_verify_candidate($root, array $args = array()) {
    if (function_exists('wpbr_test_seams_active') && wpbr_test_seams_active() && isset($GLOBALS['wpbr_test_storage_verify_args']) && is_array($GLOBALS['wpbr_test_storage_verify_args'])) {
        $args = $GLOBALS['wpbr_test_storage_verify_args'] + $args;   // test seam: lets a test stand in for what the host's mounts and temp folders look like
    }
    $docs  = isset($args['docs']) ? $args['docs'] : wpbr_storage_document_roots();
    $props = array();
    $props['private'] = wpbr_storage_check_private($root, $docs);

    // Verifying creates nothing. A folder that does not exist yet is judged by the folder it would be created in (the
    // nearest existing ancestor, which PHP must be able to write); activation creates it and reads a marker back.
    $exists = is_dir($root);
    $basis  = $root;
    if (!$exists) {
        $basis = wpbr_storage_norm($root);
        while ($basis !== '' && $basis !== '/' && !is_dir($basis)) $basis = dirname($basis);
    }
    if ($exists || ($props['private']['status'] === 'pass' && $basis !== '' && $basis !== '/' && wp_is_writable($basis))) {
        $props['writable'] = wpbr_storage_check_writable($basis);
        if (!$exists && $props['writable']['status'] !== 'fail') {
            $props['writable']['created_in'] = $basis;
        }
    } else {
        $props['writable'] = array('status' => 'fail', 'detail' => __('The folder does not exist and cannot be created here.', 'wpbr-bulk-replace'), 'mode' => '', 'owner' => '');
    }
    $props['persistent'] = wpbr_storage_check_persistent($root, isset($args['mounts']) ? $args['mounts'] : null, isset($args['temp_dirs']) ? $args['temp_dirs'] : null, isset($args['devices']) ? $args['devices'] : null, array_key_exists('container', $args) ? $args['container'] : null);
    $props['room']       = wpbr_storage_check_room($basis, array(), isset($args['free']) ? $args['free'] : null);   // the floor; batch-wide room is re-checked before every row

    // Is the folder published by the web server? Asked only of a folder that exists and passed the path checks. Production always
    // asks (an explicit 'probe' => false is for callers that must not make requests); the test suite asks only when a test says so.
    $probe_on = array_key_exists('probe', $args) ? (bool) $args['probe'] : !(function_exists('wpbr_test_seams_active') && wpbr_test_seams_active());
    if ($probe_on && $exists && $props['private']['status'] === 'pass' && in_array($props['writable']['status'], array('pass', 'warn'), true)) {
        $props['published'] = wpbr_storage_published_property(wpbr_storage_probe_aliases($root, array('hosts' => isset($args['probe_hosts']) ? $args['probe_hosts'] : array())));
    }

    // Fail closed: only a positive 'pass' (or a flagged 'warn') is acceptable. 'unverified' is a refusal for private and
    // persistent; a room that cannot be read is a warning because it is re-checked before every row.
    $ok = $props['private']['status'] === 'pass'
        && in_array($props['writable']['status'], array('pass', 'warn'), true)
        && in_array($props['persistent']['status'], array('pass', 'warn'), true)
        && in_array($props['room']['status'], array('pass', 'warn'), true)
        && (!isset($props['published']) || $props['published']['status'] !== 'exposed');   // confirmed exposure refuses; an unverified check does not clear and does not refuse
    return array('ok' => $ok, 'properties' => $props);
}

// -- finding candidates -----------------------------------------------------------------------------------------------

/**
 * Where a root could be, and who named it. Naming a place is all this does.
 *
 * Sources, in the order they rank: 'constant' (WPBR_PRIVATE_ROOT, the operator's explicit choice), 'filter'
 * (wpbr_private_root_candidates), 'marked' (an existing directory carrying a .wpbr-private-root marker in a small set of
 * conventional parents; scanned read-only), 'created' (a folder the plugin could make where PHP can already write).
 *
 * @return array<int,array{path:string,source:string}>
 */
function wpbr_storage_candidates() {
    $out  = array();
    $seen = array();
    $add  = function ($path, $source) use (&$out, &$seen) {
        $path = wpbr_validate_pinned_dir($path);
        if ($path === '' || isset($seen[$path])) return;
        $seen[$path] = true;
        $out[] = array('path' => $path, 'source' => $source);
    };

    if (defined('WPBR_PRIVATE_ROOT')) $add(constant('WPBR_PRIVATE_ROOT'), 'constant');
    foreach ((array) apply_filters('wpbr_private_root_candidates', array()) as $path) {
        if (is_string($path)) $add($path, 'filter');
    }

    $docs    = wpbr_storage_document_roots();
    $parents = array('/srv', '/var/lib', '/var/backups');
    foreach ($docs['roots'] as $root) $parents[] = dirname($root);
    $home = wpbr_storage_home_dir();
    if ($home !== '') $parents[] = $home;
    foreach (array_unique($parents) as $parent) {
        if (!@is_dir($parent) || !@is_readable($parent)) continue;
        $children = (array) @glob(rtrim($parent, '/') . '/*', GLOB_ONLYDIR);
        foreach (array_slice($children, 0, 50) as $child) {
            if (is_file($child . '/' . WPBR_PRIVATE_ROOT_MARKER)) $add($child, 'marked');
        }
    }

    foreach (array_unique(array_filter(array_merge(array_map('dirname', $docs['roots']), array($home)))) as $parent) {
        if ($parent !== '' && $parent !== '/' && @is_dir($parent) && wp_is_writable($parent)) $add(rtrim($parent, '/') . '/wpbr-private', 'created');
    }
    return $out;
}

/** The account's home directory, or '' when it cannot be told. */
function wpbr_storage_home_dir() {
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $info = @posix_getpwuid(posix_geteuid());
        if (is_array($info) && !empty($info['dir']) && is_dir($info['dir'])) return wpbr_storage_norm(realpath($info['dir']) ?: $info['dir']);
    }
    return '';
}

/** Rank value for a candidate: lower is better. The path never enters into it. */
function wpbr_storage_rank(array $candidate, array $result) {
    $source = array('constant' => 0, 'filter' => 1, 'marked' => 2, 'created' => 3);
    $rank   = (isset($source[$candidate['source']]) ? $source[$candidate['source']] : 9) * 10;
    $mode   = isset($result['properties']['writable']['mode']) ? (string) $result['properties']['writable']['mode'] : '';
    if ($mode !== '' && ctype_digit($mode)) {
        $rank += (octdec($mode) & 0007) ? 1 : 0;   // a folder closed to other accounts beats one that is not
    }
    return $rank;
}

/**
 * Verify every candidate and rank the ones that pass. Chooses nothing.
 *
 * @return array{eligible:array,rejected:array}
 */
function wpbr_storage_discover(array $args = array()) {
    $eligible = array();
    $rejected = array();
    foreach (wpbr_storage_candidates() as $candidate) {
        $result = wpbr_storage_verify_candidate($candidate['path'], $args);
        $entry  = $candidate + array('result' => $result, 'rank' => wpbr_storage_rank($candidate, $result));
        if ($result['ok']) $eligible[] = $entry; else $rejected[] = $entry;
    }
    usort($eligible, function ($a, $b) { return $a['rank'] <=> $b['rank']; });
    return array('eligible' => $eligible, 'rejected' => $rejected);
}

// -- activating a location --------------------------------------------------------------------------------------------

/**
 * Does this site hold anything a change of location could strand? A site with no batches and no backups is fresh.
 */
function wpbr_storage_site_has_history() {
    global $wpdb;
    $quiet = $wpdb->suppress_errors(true);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; this decides whether a confirmation is needed, so it is never cached.
    $any = $wpdb->get_var("SELECT id FROM {$wpdb->prefix}wpbr_batch_items LIMIT 1");
    $wpdb->suppress_errors($quiet);
    if ($any) return true;
    $upload = wp_upload_dir();
    foreach (array(wpbr_backups_dir(), $upload['basedir'] . '/wpbr-backups') as $dir) {
        if (is_dir($dir) && (array) glob(rtrim($dir, '/') . '/*', GLOB_NOSORT)) {
            foreach ((array) glob(rtrim($dir, '/') . '/*', GLOB_NOSORT) as $f) {
                $b = basename($f);
                if (is_file($f) && !in_array($b, array('index.php', '.htaccess', 'web.config'), true)) return true;
            }
        }
    }
    return false;
}

/**
 * Make a verified root this site's active backups location.
 *
 * Refuses unless the root passes every property NOW, whoever is asking and whatever they confirmed: confirmation never
 * overrides a failed verification. A site that has history also needs $args['confirmed'].
 *
 * Order matters: the folder being left is recorded and read back FIRST; the new folder's marker and note are written
 * and read back next; only then is the active record changed. A failure at any step leaves the previous location active.
 *
 * @param string $root
 * @param array  $args confirmed (bool), source (string), plus the verification seams.
 * @return array{ok:bool,code:string,dir:string,message:string,verification:array}
 */
function wpbr_storage_activate($root, array $args = array()) {
    $fail = function ($code, $message, $verification = array()) {
        return array('ok' => false, 'code' => $code, 'dir' => '', 'message' => $message, 'verification' => $verification);
    };
    $root = wpbr_validate_pinned_dir($root);
    if ($root === '') return $fail('invalid_path', __('That is not a usable absolute path.', 'wpbr-bulk-replace'));
    if (wpbr_pinned_dir('backups') !== '') return $fail('pinned', __('A WPBR_BACKUPS_DIR constant in wp-config.php decides the backups folder; remove it to use a recorded location.', 'wpbr-bulk-replace'));

    $verification = wpbr_storage_verify_candidate($root, $args);
    if (!$verification['ok']) return $fail('verification_failed', __('The folder did not pass verification, so it was not used.', 'wpbr-bulk-replace'), $verification);

    if (wpbr_storage_site_has_history() && empty($args['confirmed'])) {
        return $fail('confirmation_required', __('This site already has batches or backups; an administrator must confirm the change of location.', 'wpbr-bulk-replace'), $verification);
    }

    $install_id = wpbr_storage_install_id(true);
    if ($install_id === '') return $fail('no_install_id', __('The install id could not be stored.', 'wpbr-bulk-replace'), $verification);
    $dir = wpbr_storage_site_dir($root, $install_id, get_current_blog_id(), is_main_site());
    if (!wp_mkdir_p($dir)) return $fail('not_creatable', __('The backups folder could not be created inside the root.', 'wpbr-bulk-replace'), $verification);

    // Isolation: an existing marker must be ours.
    $install_dir = wpbr_storage_install_dir($dir);
    $marker      = $install_dir . '/' . WPBR_LOCATION_MARKER;
    if (is_file($marker) && trim((string) @file_get_contents($marker)) !== $install_id) {
        return $fail('belongs_to_another_install', __('That folder already belongs to a different install of this plugin.', 'wpbr-bulk-replace'), $verification);
    }

    // 1. Record the folder being left, before anything else changes.
    $leaving = wpbr_backups_dir();
    if (wpbr_storage_norm($leaving) !== wpbr_storage_norm($dir) && !wpbr_storage_record_root($leaving, 'legacy', 'left_when_private_location_activated')) {
        return $fail('registry_unwritable', __('The folder being left could not be recorded, so the location was not changed.', 'wpbr-bulk-replace'), $verification);
    }
    // 2. Record the new folder as a root too, so it stays discoverable if the active record is ever cleared.
    if (!wpbr_storage_record_root($dir, 'private', 'private_location')) {
        return $fail('registry_unwritable', __('The new folder could not be recorded, so the location was not changed.', 'wpbr-bulk-replace'), $verification);
    }
    // 3. Marker and note, read back.
    if (@file_put_contents($marker, $install_id . "\n") === false || trim((string) @file_get_contents($marker)) !== $install_id) {
        return $fail('marker_unwritable', __('The location marker could not be written, so the location was not changed.', 'wpbr-bulk-replace'), $verification);
    }
    $note = __('WPBR Bulk Replace private backups', 'wpbr-bulk-replace') . "\n"
        /* translators: %s is the site address. */
        . sprintf(__('Site: %s', 'wpbr-bulk-replace'), home_url()) . "\n"
        /* translators: %s is a random install id. */
        . sprintf(__('Install id: %s', 'wpbr-bulk-replace'), $install_id) . "\n\n"
        /* translators: %s is a file suffix, such as .wpbr-protected. */
        . sprintf(__('Every file here is a plain copy of a file the plugin replaced; a file ending in %s beside it records its sha256 and the live path it came from.', 'wpbr-bulk-replace'), WPBR_PROTECTED_SUFFIX) . "\n"
        . __('To restore without the plugin: check the sha256 of the copy against the marker, then copy it over the live file.', 'wpbr-bulk-replace') . "\n";
    @file_put_contents($install_dir . '/' . WPBR_LOCATION_NOTE, $note);
    wpbr_protect_dir($dir);

    // 4. Only now does the active record change.
    $registry           = wpbr_storage_registry();
    $registry['active'] = array(
        'dir' => wpbr_storage_norm($dir), 'root' => $root, 'real' => wpbr_storage_norm((string) realpath($dir)),
        'install_id' => $install_id, 'source' => isset($args['source']) ? (string) $args['source'] : 'manual',
        'activated_at' => time(), 'previous' => wpbr_storage_norm($leaving),
    );
    if (!wpbr_storage_registry_write($registry) || wpbr_storage_active_dir() !== wpbr_storage_norm($dir)) {
        return $fail('registry_unwritable', __('The location could not be recorded, so it was not changed.', 'wpbr-bulk-replace'), $verification);
    }
    return array('ok' => true, 'code' => 'activated', 'dir' => wpbr_storage_norm($dir), 'message' => '', 'verification' => $verification);
}

/**
 * Automatic choice for a site with no history. Off in this release: nothing calls it unless a site opts in, until
 * the administration screen exists (Phase 2).
 *
 * @return array|null The activation result, or null when nothing was attempted.
 */
function wpbr_storage_maybe_auto_activate() {
    if (!apply_filters('wpbr_storage_auto_select', false)) return null;
    if (wpbr_storage_active_dir() !== '' || wpbr_pinned_dir('backups') !== '' || wpbr_storage_site_has_history()) return null;
    $found = wpbr_storage_discover();
    if (!$found['eligible']) return null;
    $best = $found['eligible'][0];
    return wpbr_storage_activate($best['path'], array('source' => $best['source']));
}
