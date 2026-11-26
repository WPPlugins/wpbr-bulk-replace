<?php
/**
 * The advocacy arbiter: WP Bulk Replace earns an ask before it makes one, and
 * one arbiter decides whether this screen makes it.
 *
 * PORTED FROM DATA DRIVEN MAPS, NOT INVENTED HERE. DDM's
 * `includes/admin/advocacy.php` (DDM-DEMO-01 D6, D7; DDM-104 items 26-28 and
 * 42) proved the trigger, the memory and the card first. This file is that
 * arbiter with WPBR's names, text domain and capability. The rules are DDM's,
 * so a change to one should be weighed against the other.
 *
 * NO ASK, OR EXACTLY ONE. `wpbr_advocacy_now()` is asked once per screen. It
 * answers with the highest-priority ask this person has earned and not
 * answered, or with nothing. An ask is an invitation made once something has
 * gone well. It is never a gate, never a price, and never a nag.
 *
 * THE ARBITER DECIDES WHETHER AND WHICH, THE LADDER SAYS WHAT. The arbiter owns
 * the hard stops and the memory: no ask in the first sign-in; at most one a
 * sign-in; `gap_days` between any two; "Maybe later" waits `later_days` and a
 * new milestone; "I already did" and done are for good; "Never ask me" turns
 * everything off. The asks themselves -- their words, where they belong, and
 * whether the success that earns each one has happened -- come from
 * `wpbr_advocacy_asks`. WPBR fills it with one ask, the WordPress.org review
 * (`advocacy-review.php`), and only once there is a listing to review.
 *
 * WHAT WAS LEFT IN DDM. DDM's ladder also shares, showcases and invites to a
 * community, and its ask shape carries what those need: a share message, an
 * in-page slot, a dark "ink" plate, a kicker, an aside, and asks that last a
 * sign-in. WPBR has no approved use for any of them, so none was ported. Adding
 * a second ask is a decision to record, not a line to add to the filter.
 *
 * ON WPBR "NEVER ASK ME" IS THE SITE'S. A WordPress install is one site with
 * several administrators, which is DDM's install case: one administrator's
 * answer turns the asks off, or back on, for everyone on it, and Help, where
 * the preference lives, says so.
 *
 * EVERY THRESHOLD IS CONFIGURATION (`wpbr_advocacy_config`), with the approved
 * defaults, so changing one changes who is asked with no code change.
 */

if (!defined('ABSPATH')) exit;

/**
 * User meta: what this person has been asked and how they answered.
 * `first_session` (the first sign-in the arbiter saw), `sessions` and `seen`
 * (how many sign-ins it has seen, and the last one counted), `last_at` and
 * `last_session` (the last ask shown), and per ask `state` (shown, later, done,
 * already), `at`, `session`, `step` and `count` (how often it was put off).
 */
const WPBR_ADVOCACY_META = 'wpbr_advocacy';

/** Site option: `review` (done or already, for everyone) and `never` (everyone's "Never ask me"). */
const WPBR_ADVOCACY_SITE_OPTION = 'wpbr_advocacy_site';

/** The answers the card sends, and what each is remembered as. */
function wpbr_advocacy_answers() {
    return array('shown', 'later', 'dismiss', 'done', 'already');
}

/**
 * The thresholds, with the approved defaults. Unknown keys are dropped and
 * every value is a whole number of at least zero, so a filter cannot turn the
 * arbiter's arithmetic into something else.
 */
function wpbr_advocacy_config() {
    $defaults = array(
        'later_days'     => 60, // "Maybe later" waits this long, and a new milestone
        'gap_days'       => 14, // between any two asks
        'repeat_batches' => 2,  // this many batches whose replacements stand is repeat use on its own
    );
    $declared = function_exists('apply_filters') ? apply_filters('wpbr_advocacy_config', $defaults) : $defaults;
    $out = array();
    foreach ($defaults as $key => $default) {
        $value = is_array($declared) && array_key_exists($key, $declared) ? $declared[$key] : $default;
        $out[$key] = is_numeric($value) ? max(0, (int) $value) : $default;
    }
    return $out;
}

/**
 * The asks on offer, in priority order, each normalised:
 *  key     -- stable, `sanitize_key()`d;
 *  title   -- the question;
 *  body    -- one or two sentences, naming the success that earned it;
 *  go      -- array(label, url): the one action;
 *  later   -- the label that puts it off ("Maybe later");
 *  already -- the label for "I already did", or '' for none;
 *  step    -- the milestone count this ask is measured against;
 *  earned  -- whether the success that earns it has happened;
 *  here    -- whether this screen is where it belongs.
 * An ask without a key, a title, words and an action is dropped rather than
 * drawn half.
 */
function wpbr_advocacy_asks(array $context) {
    $raw = function_exists('apply_filters') ? apply_filters('wpbr_advocacy_asks', array(), $context) : array();
    $out = array();
    foreach (is_array($raw) ? $raw : array() as $ask) {
        $ask = wpbr_advocacy_ask_shape((array) $ask);
        if ($ask !== null) {
            $out[] = $ask;
        }
    }
    return $out;
}

/** One ask, as the arbiter and the card read it, or null when it would be drawn half. */
function wpbr_advocacy_ask_shape(array $ask) {
    $key = sanitize_key((string) ($ask['key'] ?? ''));
    $go = array_values((array) ($ask['go'] ?? array()));
    if ($key === '' || (string) ($ask['title'] ?? '') === '' || (string) ($ask['body'] ?? '') === ''
        || (string) ($go[0] ?? '') === '' || (string) ($go[1] ?? '') === '') {
        return null;
    }
    return array(
        'key'     => $key,
        'title'   => (string) $ask['title'],
        'body'    => (string) $ask['body'],
        'go'      => array((string) $go[0], (string) $go[1]),
        'later'   => (string) ($ask['later'] ?? '') !== '' ? (string) $ask['later'] : __('Maybe later', 'wpbr-bulk-replace'),
        'already' => (string) ($ask['already'] ?? ''),
        'step'    => max(0, (int) ($ask['step'] ?? 0)),
        'earned'  => !empty($ask['earned']),
        'here'    => !empty($ask['here']),
    );
}

/** One person's memory, normalised: whatever was stored, the arbiter reads this shape. */
function wpbr_advocacy_memory($user_id = 0) {
    $user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
    $raw = $user_id > 0 ? get_user_meta($user_id, WPBR_ADVOCACY_META, true) : array();
    return wpbr_advocacy_memory_shape(is_array($raw) ? $raw : array());
}

function wpbr_advocacy_memory_shape(array $raw) {
    $asks = array();
    foreach ((array) ($raw['asks'] ?? array()) as $key => $row) {
        $row = (array) $row;
        $state = (string) ($row['state'] ?? '');
        if (!is_string($key) || sanitize_key($key) !== $key || !in_array($state, array('shown', 'later', 'done', 'already'), true)) {
            continue;
        }
        $asks[$key] = array(
            'state'   => $state,
            'at'      => (int) ($row['at'] ?? 0),
            'session' => (string) ($row['session'] ?? ''),
            'step'    => (int) ($row['step'] ?? 0),
            'count'   => (int) ($row['count'] ?? 0),
        );
    }
    return array(
        // Not stored per person on WPBR: the arbiter is handed the site's
        // (`wpbr_advocacy_now()`). Kept in the shape because `pick()` reads it.
        'never'         => !empty($raw['never']),
        'first_session' => (string) ($raw['first_session'] ?? ''),
        'sessions'      => max(0, (int) ($raw['sessions'] ?? 0)),
        'seen'          => (string) ($raw['seen'] ?? ''),
        'last_at'       => (int) ($raw['last_at'] ?? 0),
        'last_session'  => (string) ($raw['last_session'] ?? ''),
        'asks'          => $asks,
    );
}

function wpbr_advocacy_save($user_id, array $memory) {
    $memory = wpbr_advocacy_memory_shape($memory);
    unset($memory['never']);
    update_user_meta((int) $user_id, WPBR_ADVOCACY_META, $memory);
}

/** What the whole site has said: a review left (or "I already did"), and "Never ask me". */
function wpbr_advocacy_site() {
    $raw = get_option(WPBR_ADVOCACY_SITE_OPTION, array());
    $raw = is_array($raw) ? $raw : array();
    return array(
        'review' => in_array($raw['review'] ?? '', array('done', 'already'), true) ? (string) $raw['review'] : '',
        'never'  => !empty($raw['never']),
    );
}

/** "Never ask me" as it holds here: the site's, so one administrator's answer is everyone's. */
function wpbr_advocacy_never() {
    return wpbr_advocacy_site()['never'];
}

/** "Never ask me" and "Ask me again", for the whole site. */
function wpbr_advocacy_site_preference($op) {
    if (!in_array($op, array('never', 'again'), true)) {
        return;
    }
    $site = wpbr_advocacy_site();
    $site['never'] = $op === 'never';
    update_option(WPBR_ADVOCACY_SITE_OPTION, $site, false);
}

/**
 * The one ask to show, or null. Pure, so the rules are tested as rules.
 *
 *  - THE HARD STOPS FIRST: "Never ask me"; no sign-in to count by; the first
 *    sign-in (an ask is earned by coming back); an ask already shown in this
 *    sign-in; fewer than `gap_days` since the last one.
 *  - THEN THE LADDER, IN ORDER: the first ask that is earned and not answered.
 *    Done and "I already did" are for good. "Maybe later" (and ×) waits
 *    `later_days` AND a milestone the site had not reached when it was said.
 *  - AND IT WAITS FOR ITS SCREEN: the first ask left is the one, and it shows
 *    only where it belongs. A lower one never jumps the queue because the
 *    person is somewhere else.
 */
function wpbr_advocacy_pick(array $asks, array $memory, $session, $now, array $config) {
    $memory = wpbr_advocacy_memory_shape($memory);
    $session = (string) $session;
    if ($memory['never'] || $session === '' || $memory['first_session'] === '' || $memory['first_session'] === $session
        || $memory['last_session'] === $session) {
        return null;
    }
    if ($memory['last_at'] > 0 && ((int) $now - $memory['last_at']) < (int) $config['gap_days'] * DAY_IN_SECONDS) {
        return null;
    }
    foreach ($asks as $ask) {
        if (empty($ask['earned'])) {
            continue;
        }
        $seen = $memory['asks'][$ask['key']] ?? null;
        if ($seen && in_array($seen['state'], array('done', 'already'), true)) {
            continue;
        }
        if ($seen && $seen['state'] === 'later'
            && (((int) $now - $seen['at']) < (int) $config['later_days'] * DAY_IN_SECONDS || (int) $ask['step'] <= $seen['step'])) {
            continue;
        }
        return !empty($ask['here']) ? $ask : null;
    }
    return null;
}

/**
 * An answer, remembered. Pure: the memory before, the memory after.
 *  shown   -- the ask was drawn: it counts against the sign-in and the gap;
 *  later   -- "Maybe later", and × (`dismiss`), which counts as later;
 *  done    -- the person took the action;
 *  already -- "I already did".
 */
function wpbr_advocacy_answer(array $memory, $key, $op, $session, $now, $step) {
    $memory = wpbr_advocacy_memory_shape($memory);
    $key = sanitize_key((string) $key);
    if ($key === '' || !in_array($op, wpbr_advocacy_answers(), true)) {
        return $memory;
    }
    $row = $memory['asks'][$key] ?? array('state' => 'shown', 'at' => 0, 'session' => '', 'step' => 0, 'count' => 0);
    if ($op === 'shown') {
        // A REDRAW IS NOT AN ANSWER: an ask put off before and earned again
        // keeps its count.
        $row['state'] = 'shown';
        $memory['last_at'] = (int) $now;
        $memory['last_session'] = (string) $session;
    } elseif ($op === 'later' || $op === 'dismiss') {
        $row['state'] = 'later';
        $row['count'] = (int) $row['count'] + 1;
    } else {
        $row['state'] = $op;
    }
    $row['at'] = (int) $now;
    $row['session'] = (string) $session;
    $row['step'] = (int) $step;
    $memory['asks'][$key] = $row;
    return $memory;
}

/**
 * A hard stop this screen declares: a migration that failed or is unfinished,
 * which tells the administrator not to process batches; a batch's deletion
 * being confirmed; or whatever an add-on adds (`wpbr_advocacy_hold`).
 * Something only the page knows -- an error or warning notice, a dialog, a run
 * in progress, the first-run screen -- the card checks for itself before it is
 * drawn (`assets/wpbr-advocacy.js`).
 */
function wpbr_advocacy_hold(array $context) {
    $failure = get_option('wpbr_migration_failure');
    if (is_array($failure) && !empty($failure['status'])) {
        return true;
    }
    if (!empty($context['confirming'])) {
        return true;
    }
    return function_exists('apply_filters') && (bool) apply_filters('wpbr_advocacy_hold', false, $context);
}

/** This request's answers, by person and screen. */
function &wpbr_advocacy_memo() {
    static $memo = array();
    return $memo;
}

/** Forget this request's answers, after the memory they were read from has changed. */
function wpbr_advocacy_memo_clear() {
    $memo = &wpbr_advocacy_memo();
    $memo = array();
}

/**
 * This sign-in, as the arbiter counts it: a hash of the WordPress session
 * token, never the token itself. '' when there is no session to count by, and
 * then nothing is ever asked.
 */
function wpbr_advocacy_session() {
    $token = function_exists('wp_get_session_token') ? (string) wp_get_session_token() : '';
    return $token === '' ? '' : substr(hash('sha256', $token), 0, 16);
}

/**
 * Which WPBR screen this is: `screen` is the page slug after `wpbr-`
 * (`batches`, `batch-detail`, `log` ...), and `confirming` is a batch's
 * deletion being confirmed. Only read to decide whether an ask belongs here.
 */
function wpbr_advocacy_context() {
    // Which screen: WordPress's own `$plugin_page`, set from the page the request named.
    global $plugin_page;
    $page = is_string($plugin_page) ? $plugin_page : '';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Whether a deletion is being confirmed, which only keeps the ask off that screen; nothing is changed or revealed.
    $confirming = isset($_GET['wpbr_delete']);
    return array(
        'screen'     => strpos($page, 'wpbr-') === 0 ? substr($page, 5) : '',
        'confirming' => $confirming,
    );
}

/**
 * The ask for this request, or null. Asked once: the card and its script read
 * the same answer.
 */
function wpbr_advocacy_now(?array $context = null) {
    $memo = &wpbr_advocacy_memo();
    $user_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
    if ($user_id <= 0) {
        return null;
    }
    // NOTHING TO ASK WHERE NOTHING FILLS THE LIST.
    if (function_exists('has_filter') && !has_filter('wpbr_advocacy_asks')) {
        return null;
    }
    $context = $context === null ? wpbr_advocacy_context() : $context;
    $id = $user_id . ':' . md5((string) wp_json_encode($context));
    if (array_key_exists($id, $memo)) {
        return $memo[$id];
    }
    // NOTHING OFFERED, NOTHING STORED: before WPBR has a listing the ladder is
    // empty, and no sign-in is remembered for an ask that cannot be made.
    $asks = wpbr_advocacy_asks($context);
    if (!$asks) {
        return $memo[$id] = null;
    }
    $session = wpbr_advocacy_session();
    $memory = wpbr_advocacy_memory($user_id);
    // THE FIRST SIGN-IN IS REMEMBERED THE FIRST TIME IT IS SEEN, which is the
    // only way "not in the first session" can be told apart from "not yet".
    if ($memory['first_session'] === '' && $session !== '') {
        $memory['first_session'] = $session;
    }
    // EACH SIGN-IN COUNTED ONCE, the first time the arbiter sees it.
    if ($session !== '' && $memory['seen'] !== $session) {
        $memory['seen'] = $session;
        $memory['sessions']++;
        wpbr_advocacy_save($user_id, $memory);
    }
    $ask = null;
    if (!wpbr_advocacy_hold($context)) {
        $ask = wpbr_advocacy_pick($asks, array('never' => wpbr_advocacy_never()) + $memory, $session, time(), wpbr_advocacy_config());
    }
    return $memo[$id] = $ask;
}

// ---------- Destinations an ask may name ----------

/**
 * Whether WP Bulk Replace has a WordPress.org listing to review. False until
 * the listing exists; the release that ships with it says so through
 * `wpbr_wporg_listed`. Until then nothing asks for a review, and nothing says
 * WP Bulk Replace is on WordPress.org.
 */
function wpbr_wporg_listed() {
    return function_exists('apply_filters') && (bool) apply_filters('wpbr_wporg_listed', false);
}

/** The canonical place to leave a review: no incentive, no stars chosen for anyone. */
function wpbr_wporg_review_url() {
    return 'https://wordpress.org/support/plugin/wpbr-bulk-replace/reviews/#new-post';
}

// ---------- The card, and the answers it sends ----------

/** What the script needs: the ask, and the words around it. */
function wpbr_advocacy_script_config(array $ask) {
    return array(
        'ask'     => array(
            'key'     => $ask['key'],
            'title'   => $ask['title'],
            'body'    => $ask['body'],
            'go'      => array($ask['go'][0], esc_url_raw($ask['go'][1])),
            'later'   => $ask['later'],
            'already' => $ask['already'],
        ),
        'ajax'    => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('wpbr_advocacy'),
        'strings' => array(
            'close' => __('Close', 'wpbr-bulk-replace'),
        ),
    );
}

/** Is this one of WPBR's own admin screens? Every one of them is a `page=wpbr-*` page. */
function wpbr_advocacy_screen($hook_suffix) {
    return strpos((string) $hook_suffix, 'page_wpbr-') !== false;
}

/** On a WPBR screen with an ask for this person: the card, and that ask. */
function wpbr_advocacy_enqueue($hook_suffix) {
    if (!wpbr_advocacy_screen($hook_suffix) || !current_user_can('manage_options')) {
        return;
    }
    $ask = wpbr_advocacy_now();
    if ($ask === null) {
        return;
    }
    wp_enqueue_style('wpbr-advocacy', WPBR_PLUGIN_URL . 'assets/wpbr-advocacy.css', array(), wpbr_plugin_asset_ver('wpbr-advocacy.css'));
    wp_enqueue_script('wpbr-advocacy', WPBR_PLUGIN_URL . 'assets/wpbr-advocacy.js', array(), wpbr_plugin_asset_ver('wpbr-advocacy.js'), true);
    wp_add_inline_script('wpbr-advocacy', sprintf('window.wpbrAsk=%s;', wp_json_encode(wpbr_advocacy_script_config($ask), JSON_HEX_TAG)), 'before');
}

/**
 * An answer from the card: `shown` when it is drawn, then later, dismiss (×),
 * done or already. The step is read again here rather than taken from the
 * page, so a page cannot claim a milestone.
 */
function wpbr_advocacy_handle_ajax() {
    check_ajax_referer('wpbr_advocacy');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(null, 403);
    }
    $key = isset($_POST['key']) ? sanitize_key(wp_unslash($_POST['key'])) : '';
    $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
    $session = wpbr_advocacy_session();
    if ($key === '' || !in_array($op, wpbr_advocacy_answers(), true) || $session === '') {
        wp_send_json_error(null, 400);
    }
    $step = 0;
    $known = false;
    // ANY SCREEN WILL DO: a milestone is the site's, not the page's.
    foreach (wpbr_advocacy_asks(array('screen' => '', 'confirming' => false)) as $ask) {
        if ($ask['key'] === $key) {
            $step = $ask['step'];
            $known = true;
        }
    }
    if (!$known) {
        wp_send_json_error(null, 400);
    }
    $user_id = (int) get_current_user_id();
    wpbr_advocacy_save($user_id, wpbr_advocacy_answer(wpbr_advocacy_memory($user_id), $key, $op, $session, time(), $step));
    // A review is the site's: once anyone has left one, nobody is asked.
    if (function_exists('wpbr_advocacy_site_answered')) {
        wpbr_advocacy_site_answered($key, $op);
    }
    wpbr_advocacy_memo_clear();
    wp_send_json_success(array('key' => $key, 'op' => $op));
}

/** "Never ask me" and "Ask me again": the site's one preference, posted from Help. */
function wpbr_advocacy_handle_preference() {
    check_admin_referer('wpbr_advocacy_preference');
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do that.', 'wpbr-bulk-replace'));
    }
    $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
    if (!in_array($op, array('never', 'again'), true)) {
        wp_die(esc_html__('You do not have permission to do that.', 'wpbr-bulk-replace'));
    }
    wpbr_advocacy_site_preference($op);
    wpbr_advocacy_memo_clear();
    $back = wp_get_referer();
    wp_safe_redirect($back ? $back : admin_url('admin.php?page=wpbr-help'));
    exit;
}

/**
 * The preference as one button, for Help: "Never ask me" while asks are on,
 * "Ask me again" once they are off. '' while nothing could be asked, so Help
 * says nothing about reviews before there is a listing to review.
 */
/**
 * What the preference button may contain: its form, the nonce fields
 * wp_nonce_field() prints, the operation, and the button - nothing else. The
 * printer holds the markup to this with wp_kses() at the point of output.
 *
 * @return array wp_kses() allowed-HTML list.
 */
function wpbr_advocacy_preference_allowed_html() {
    return array(
        'form'   => array('method' => true, 'action' => true, 'class' => true),
        'input'  => array('type' => true, 'id' => true, 'name' => true, 'value' => true),
        'button' => array('type' => true, 'class' => true),
    );
}

function wpbr_advocacy_preference_html() {
    if ((function_exists('has_filter') && !has_filter('wpbr_advocacy_asks'))
        || !wpbr_advocacy_asks(array('screen' => 'help', 'confirming' => false))) {
        return '';
    }
    $never = wpbr_advocacy_never();
    return sprintf('<form method="post" action="%s" class="wpbr-ask-pref">%s'
        . '<input type="hidden" name="op" value="%s">'
        . '<button type="submit" class="button">%s</button></form>',
        esc_url(admin_url('admin-post.php?action=wpbr_advocacy')),
        wp_nonce_field('wpbr_advocacy_preference', '_wpnonce', true, false),
        $never ? 'again' : 'never',
        esc_html($never ? __('Ask me again', 'wpbr-bulk-replace') : __('Never ask me', 'wpbr-bulk-replace')));
}

if (function_exists('add_action')) {
    add_action('admin_enqueue_scripts', 'wpbr_advocacy_enqueue');
    add_action('wp_ajax_wpbr_advocacy', 'wpbr_advocacy_handle_ajax');
    add_action('admin_post_wpbr_advocacy', 'wpbr_advocacy_handle_preference');
}
