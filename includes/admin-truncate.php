<?php
/**
 * A way to read text that a line has cut short.
 *
 * A single line that ends in an ellipsis loses its tail with nothing to say so
 * to anyone who is not holding a mouse over it (`title` is hover-only), and the
 * tail is usually the part that mattered: the end of a filename, the reason a file
 * was skipped. An element marked `data-wpbr-truncate` gets a small "⋯" button
 * after it when, and only when, its text really is cut off. The button is a real
 * button (Tab, Enter, Space), says whether the rest is showing
 * (`aria-expanded`), carries the full text as its accessible name, and shows or
 * hides the rest by letting the line wrap. Narrow screens wrap the text anyway,
 * so there is nothing to disclose and the button is not shown.
 *
 * It re-checks when the text changes or the window is resized, so it works on a
 * line a script rewrites (the "current file" line of a run).
 */

if (!defined('ABSPATH')) exit;

/**
 * Print the script once per page (its two button names are translated here). Markup: `<div class="wpbr-trunc-row"><div id=... class="wpbr-trunc" data-wpbr-truncate></div></div>`.
 *
 */
function wpbr_truncate_support_print() {
    static $printed = false;
    if ($printed) return;
    $printed = true;

    $l10n = array(
        'show' => __('Show the rest', 'wpbr-bulk-replace'),
        'hide' => __('Show less', 'wpbr-bulk-replace'),
    );
    wpbr_inline_open('script');
    echo "var wpbrTruncateL10n = " . wp_json_encode($l10n, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ";";
    ?>
(function(){
  var L = wpbrTruncateL10n;
  function watch(el){
    var row = el.parentNode;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'wpbr-trunc-toggle';
    btn.textContent = '⋯';
    btn.hidden = true;
    btn.setAttribute('aria-expanded', 'false');
    if (el.id) { btn.setAttribute('aria-controls', el.id); }
    row.appendChild(btn);
    function open(){ return el.classList.contains('wpbr-trunc-open'); }
    function label(){ btn.setAttribute('aria-label', (open() ? L.hide : L.show) + ': ' + el.textContent); }
    function check(){
      var cut = !open() && el.scrollWidth > el.clientWidth + 1;
      btn.hidden = !(cut || open());
      label();
    }
    btn.addEventListener('click', function(){
      var on = !open();
      el.classList.toggle('wpbr-trunc-open', on);
      btn.setAttribute('aria-expanded', on ? 'true' : 'false');
      check();
    });
    new MutationObserver(check).observe(el, { childList: true, characterData: true, subtree: true });
    window.addEventListener('resize', check);
    check();
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-wpbr-truncate]'), watch);
})();
    <?php
    wpbr_inline_close();
}
