/**
 * The one ask (includes/advocacy.php), ported from Data Driven Maps'
 * assets/ddm-advocacy.js.
 *
 * ONE ASK, ALREADY CHOSEN. The server decides whether there is an ask on this
 * screen and which; this file draws it in the screen's corner, and tells the
 * server what the person did with it.
 *
 * - IT WAITS FOR A QUIET SCREEN. Nothing is drawn while the page shows an
 *   error or a warning, a dialog or a modal, a run or an upload in progress (or
 *   stopped partway), or the first-run screen -- the things only the page
 *   knows. An ask that is not drawn is not counted: the server records it as
 *   shown only when this file says it was.
 * - KEYBOARD FOCUS KEPT. The card never takes the focus; a polite live region
 *   says its title once. Esc inside it is "Maybe later", and × counts as later.
 * - DONE IS THE CLICK. Following "Leave a review" is done, sent so it survives
 *   the page being left.
 * - A CORNER CARD, AND A SHEET ON A NARROW SCREEN, with 44px answers there.
 */
(function (root) {
  'use strict';

  var doc = root.document;
  var config = root.wpbrAsk;
  if (!doc || !config || !config.ask || !doc.body) {
    return;
  }
  var ask = config.ask;
  var S = config.strings || {};
  var box = null;

  /**
   * What has a stronger claim than an ask. Several of WPBR's own dialogs and
   * progress bars sit in the page hidden until they are needed, so each must
   * also be drawn to count.
   */
  var HOLD = '.notice-error, .notice-warning, div.error, dialog[open], [aria-modal="true"], #TB_window, .media-modal, '
    + '.wpbr-first-run, #wpbr_toolbar_progress, #wpbr_upload_progress, #wpbr_download_modal, #wpbr_import_modal, #wpbr_combine_modal';

  function drawn(n) {
    return n.getClientRects().length > 0;
  }

  /** Something on the page has a stronger claim than an ask. */
  function busy() {
    return Array.prototype.some.call(doc.querySelectorAll(HOLD), drawn);
  }

  function send(op, keepalive) {
    if (!config.ajax || typeof root.fetch !== 'function') { return; }
    var body = new root.URLSearchParams();
    body.append('action', 'wpbr_advocacy');
    body.append('key', ask.key);
    body.append('op', op);
    body.append('_ajax_nonce', config.nonce || '');
    root.fetch(config.ajax, { method: 'POST', credentials: 'same-origin', body: body, keepalive: !!keepalive }).catch(function () {});
  }

  function close() {
    if (box && box.parentNode) { box.parentNode.removeChild(box); }
    box = null;
  }

  function answer(op) {
    send(op, false);
    close();
  }

  function el(tag, cls, text) {
    var n = doc.createElement(tag);
    if (cls) { n.className = cls; }
    if (text) { n.textContent = text; }
    return n;
  }

  function build() {
    var card = el('aside', 'wpbr-ask');
    card.setAttribute('aria-labelledby', 'wpbr-ask-title');
    var x = el('button', 'wpbr-ask__close');
    x.type = 'button';
    x.setAttribute('aria-label', S.close || 'Close');
    x.textContent = '×';
    x.addEventListener('click', function () { answer('dismiss'); });
    card.appendChild(x);
    var title = el('h2', 'wpbr-ask__title', ask.title);
    title.id = 'wpbr-ask-title';
    card.appendChild(title);
    card.appendChild(el('p', 'wpbr-ask__body', ask.body));
    var foot = el('p', 'wpbr-ask__actions');
    var go = el('a', 'button button-primary wpbr-ask__go', ask.go[0]);
    go.href = ask.go[1];
    go.addEventListener('click', function () { send('done', true); });
    foot.appendChild(go);
    var later = el('button', 'button wpbr-ask__later', ask.later);
    later.type = 'button';
    later.addEventListener('click', function () { answer('later'); });
    foot.appendChild(later);
    if (ask.already) {
      var already = el('button', 'button-link wpbr-ask__already', ask.already);
      already.type = 'button';
      already.addEventListener('click', function () { answer('already'); });
      foot.appendChild(already);
    }
    card.appendChild(foot);
    var live = el('span', 'screen-reader-text wpbr-ask__live');
    live.setAttribute('aria-live', 'polite');
    card.appendChild(live);
    card.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); answer('later'); }
    });
    return card;
  }

  function show() {
    if (box || !ask.go || !ask.go[1] || busy()) { return; }
    box = build();
    (doc.getElementById('wpbody-content') || doc.body).appendChild(box);
    send('shown', false);
    var live = box.querySelector('.wpbr-ask__live');
    root.setTimeout(function () { if (box) { live.textContent = ask.title; } }, 50);
  }

  root.WPBRAsk = { show: show, close: close };
  if (doc.readyState === 'loading') { doc.addEventListener('DOMContentLoaded', show); } else { show(); }
}(typeof window !== 'undefined' ? window : this));
