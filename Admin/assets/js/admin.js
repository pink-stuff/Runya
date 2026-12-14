/* RUNYA-ALERT-CSS-INJECT */
/* Alert styles are injected here so the popups look right even if assets/css/admin-alerts.css is missing or misnamed. */
(function () {
  if (document.getElementById('runya-alert-css')) return;
  var st = document.createElement('style'); st.id = 'runya-alert-css';
  st.textContent = "/* ============================================================\n   Runya signature SweetAlert card for the Admin portal.\n   Copied from Runner/assets/css/runya.css (\".runya-alert ...\"): keep the two in step.\n   ============================================================ */\n.swal2-container { --line-2: #e2e8f0; }\n\n/* ============================================================\n   SweetAlert - Runya alert card (applied to every alert by runya.js)\n   ============================================================ */\n.swal2-container { backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px); }\n.swal2-container.swal2-backdrop-show, .swal2-container.swal2-noanimation { background: rgba(18, 14, 58, .5) !important; }\n\n.swal2-popup.runya-alert {\n  position: relative; width: min(92vw, 31rem); padding: 2.4rem 2rem 1.6rem; overflow: hidden;\n  border: 3px solid transparent; border-radius: 1.75rem !important;\n  font-family: var(--font-body); color: var(--ink);\n  background:\n    linear-gradient(#fff, #fff) padding-box,\n    linear-gradient(135deg, var(--pink) 0%, var(--cyan) 100%) border-box;\n  box-shadow: -14px -10px 38px -10px rgba(230, 27, 114, .38), 14px 14px 38px -10px rgba(44, 174, 226, .42);\n}\n.swal2-popup.runya-alert .swal2-icon { display: none !important; }\n\n/* title: small icon + two-tone, heavy italic */\n.swal2-popup.runya-alert .runya-alert-title {\n  margin: 0; padding: 0 1.8rem; text-align: center;\n  font-family: var(--font-display); font-style: italic; font-weight: 800; letter-spacing: -.005em;\n  font-size: clamp(1.7rem, 6.4vw, 2.3rem); line-height: 1.12; text-transform: uppercase; color: var(--navy);\n}\n.runya-alert-title .rt-row { display: inline-flex; align-items: center; justify-content: center; flex-wrap: wrap; gap: .6rem; }\n.runya-alert-title.is-long { font-size: clamp(1.3rem, 5vw, 1.6rem); }\n.runya-alert-title .rt-ico { flex: none; display: inline-flex; align-items: center; justify-content: center; min-width: 2.3rem; height: 2.3rem; }\n.runya-alert-title .rt-ico svg, .runya-alert-title .rt-ico img { display: block; width: auto; height: 100%; }\n.runya-alert-title .rt-ico svg { width: 82%; height: 82%; }\n.runya-alert-title .rt-txt { text-align: center; }\n.runya-alert-title .rt-a { color: var(--navy); }\n.runya-alert-title .rt-b {\n  padding-right: .14em;\n  background: linear-gradient(90deg, #f42c7c 0%, var(--pink) 55%, var(--pink-deep) 100%);\n  -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; color: transparent;\n}\n\n.swal2-popup.runya-alert .runya-alert-text { margin: 1.1rem 0 0; padding: 0 .4rem; font-size: 15px; font-weight: 500; line-height: 1.65; text-align: center; color: var(--ink); }\n\n/* buttons */\n.swal2-popup.runya-alert .runya-alert-actions { margin: 1.6rem 0 0; gap: .75rem; }\n.swal2-popup.runya-alert .runya-alert-btn {\n  margin: 0; padding: .95rem 2.6rem; border: 0; border-radius: var(--r-pill); cursor: pointer; text-align: center;\n  background: linear-gradient(90deg, #f42c7c 0%, var(--pink) 50%, #c7106a 100%); color: #fff;\n  font: 700 1.02rem/1 var(--font-display); letter-spacing: .09em; text-transform: uppercase;\n  box-shadow: var(--glow-pink); transition: transform .2s, box-shadow .2s, filter .2s;\n}\n.swal2-popup.runya-alert .runya-alert-btn.swal2-confirm::after { content: ''; display: inline-block; vertical-align: -.1em; width: .55rem; height: .9rem; margin-left: .7rem; background: url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 8 14' fill='none' stroke='%23fff' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M1.5 1.5L6.5 7l-5 5.5'/%3E%3C/svg%3E\") center / contain no-repeat; }\n.swal2-popup.runya-alert .runya-alert-btn:hover { transform: translateY(-1px); filter: brightness(1.06); box-shadow: 0 12px 28px -6px rgba(230, 27, 114, .5); }\n.swal2-popup.runya-alert .runya-alert-btn:active { transform: translateY(0); }\n.swal2-popup.runya-alert .runya-alert-btn:focus-visible { outline: 3px solid rgba(44, 174, 226, .55); outline-offset: 3px; }\n.swal2-popup.runya-alert .runya-alert-btn.is-ghost { background: #fff; color: var(--navy); box-shadow: inset 0 0 0 2px var(--line-2); }\n.swal2-popup.runya-alert .runya-alert-btn.is-ghost:hover { color: var(--pink); box-shadow: inset 0 0 0 2px var(--pink); filter: none; }\n\n/* footer (\"No account yet? Sign up\") */\n.swal2-popup.runya-alert .runya-alert-foot { justify-content: center; margin: 1.4rem 0 0; padding: 1.1rem 0 0; border-top: 1px solid var(--line); font-size: 14px; font-weight: 500; color: var(--ink); }\n.runya-alert-foot a { padding-bottom: 1px; border-bottom: 2px solid var(--pink); color: var(--cyan-deep); font-weight: 700; text-decoration: none; transition: color .2s; }\n.runya-alert-foot a:hover { color: var(--pink); }\n\n/* close (X): dark circle */\n.swal2-popup.runya-alert .runya-alert-x {\n  position: absolute; z-index: 5; top: .85rem; right: .85rem; width: 2.1rem; height: 2.1rem; margin: 0; border-radius: 50%;\n  background: var(--navy); color: #fff; font-family: var(--font-body); font-size: 1.4rem; font-weight: 400; line-height: 1;\n  transition: background .2s, transform .2s;\n}\n.swal2-popup.runya-alert .runya-alert-x:hover { background: var(--pink); color: #fff; transform: rotate(90deg); }\n.swal2-popup.runya-alert .runya-alert-x:focus-visible { outline: 3px solid rgba(44, 174, 226, .55); outline-offset: 2px; box-shadow: none; }\n\n/* auto-closing alerts: progress bar in the brand gradient */\n.swal2-popup.runya-alert .swal2-timer-progress-bar-container { height: 4px; background: transparent; }\n.runya-alert-timer { height: 4px; background: linear-gradient(90deg, var(--pink), var(--cyan)) !important; }\n\n@media (max-width: 420px) {\n  .swal2-popup.runya-alert { padding: 2.1rem 1.25rem 1.4rem; }\n  .runya-alert-btn { padding: .9rem 1.8rem; }\n}\n/* alert opened inside a modal <dialog> (e.g. the gallery upload form): cover the screen, in front of the form */\ndialog > .swal2-container { position: fixed !important; inset: 0; width: auto; z-index: 2; }\ndialog:has(> .swal2-container) > :not(.swal2-container) { filter: blur(3px); transition: filter .2s; pointer-events: none; }\ndialog > .swal2-container { backdrop-filter: none; -webkit-backdrop-filter: none; }\n\n/* ---- built-in card (used by admin.js when SweetAlert2 is not on the page): same look as the SweetAlert one ---- */\n.rfb-overlay { --line-2: #e2e8f0; position: fixed; inset: 0; z-index: 3000; display: grid; place-items: center; padding: 1rem; background: rgba(18, 14, 58, .5); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px); animation: rfb-in .18s ease-out; }\n.rfb-open body { overflow: hidden; }\n.swal2-popup.runya-alert.rfb-card { display: block; box-sizing: border-box; max-height: 92vh; overflow: auto; background-clip: padding-box, border-box; animation: rfb-pop .22s cubic-bezier(.2, .9, .3, 1.2); }\n.rfb-card .runya-alert-title { display: block; }\n.rfb-card .runya-alert-actions { display: flex; flex-wrap: wrap; justify-content: center; }\n.rfb-card .runya-alert-btn { font-family: var(--font-display); padding: .95rem 1.6rem; font-size: .95rem; }\n.rfb-card .runya-alert-x { display: grid; place-items: center; border: 0; cursor: pointer; }\n@keyframes rfb-in { from { opacity: 0; } to { opacity: 1; } }\n@keyframes rfb-pop { from { opacity: 0; transform: scale(.92); } to { opacity: 1; transform: scale(1); } }\n";
  (document.head || document.documentElement).appendChild(st);
})();
window.RUNYA_ADMIN_ALERTS = 'v3';
(function () {
  var side = document.getElementById('side'), scrim = document.getElementById('scrim'), btn = document.getElementById('menuBtn');
  function set(open) { side.classList.toggle('open', open); scrim.classList.toggle('on', open); btn.setAttribute('aria-expanded', open); }
  if (btn) { btn.addEventListener('click', function () { set(!side.classList.contains('open')); }); scrim.addEventListener('click', function () { set(false); }); }
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') set(false); });
  document.addEventListener('click', function (e) { document.querySelectorAll('details.me[open]').forEach(function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); }); });
  if (document.fonts && document.fonts.load) {
    document.documentElement.classList.add('no-icons');
    document.fonts.load('1em "Material Symbols Outlined"').then(function () { document.documentElement.classList.remove('no-icons'); }, function () {});
  }
})();

/* ------------------------------------------------------------------------------------------------
   Runya signature alert for the whole Admin portal. No browser popups, ever.
   Put data-confirm="Title?" on a <form> or a submit <button>; optional: data-confirm-text, data-confirm-btn,
   data-cancel-btn, data-confirm-icon (warning | question | info | error).
   Uses SweetAlert2 when it is on the page; if it is missing or fails, the same Runya-styled card is built in the page.
   ------------------------------------------------------------------------------------------------ */
(function () {
  var CLASSES = {
    popup: 'runya-alert', title: 'runya-alert-title', htmlContainer: 'runya-alert-text', actions: 'runya-alert-actions',
    confirmButton: 'runya-alert-btn', denyButton: 'runya-alert-btn is-ghost', cancelButton: 'runya-alert-btn is-ghost',
    closeButton: 'runya-alert-x', footer: 'runya-alert-foot', timerProgressBar: 'runya-alert-timer'
  };
  var disc = function (color, glyph) { return '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="' + color + '"/>' + glyph + '</svg>'; };
  var stroke = 'stroke="#fff" stroke-width="2.6" fill="none" stroke-linecap="round" stroke-linejoin="round"';
  var ICONS = {
    success: disc('#10b981', '<path d="M7 12.5l3.2 3.2L17 8.8" ' + stroke + '/>'),
    error:   disc('#dc2626', '<path d="M8 8l8 8M16 8l-8 8" ' + stroke + '/>'),
    warning: disc('#e59700', '<path d="M12 6.5v7" ' + stroke + '/><circle cx="12" cy="17.3" r="1.5" fill="#fff"/>'),
    info:    disc('#2caee2', '<path d="M12 11v6" ' + stroke + '/><circle cx="12" cy="7.6" r="1.5" fill="#fff"/>')
  };
  ICONS.question = ICONS.info;
  function esc(t) { return String(t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function decorate(popup, kind) {
    var title = popup.querySelector('.swal2-title');
    var text = title ? (title.textContent || '').trim() : '';
    if (!text) return;
    var words = text.split(/\s+/);
    var first = words.length > 1 ? words.shift() : '';
    title.innerHTML = '<span class="rt-row">' + (ICONS[kind] ? '<span class="rt-ico" aria-hidden="true">' + ICONS[kind] + '</span>' : '') +
      '<span class="rt-txt">' + (first ? '<span class="rt-a">' + esc(first) + '</span> ' : '') + '<span class="rt-b">' + esc(words.join(' ')) + '</span></span></span>';
    if (text.length > 20) title.classList.add('is-long');
  }
  function patch() {
    if (!window.Swal || Swal.__runyaStyled) return;
    var fire = Swal.fire;
    Swal.fire = function (opts) {
      if (!opts || typeof opts !== 'object' || opts.toast) return fire.apply(Swal, arguments);
      var o = Object.assign({ showCloseButton: true, buttonsStyling: false }, opts);
      var openDlg = document.querySelector('dialog[open]');
      if (openDlg && !o.target) o.target = openDlg;
      var kind = o.runyaIcon || o.icon;
      delete o.runyaIcon;
      o.customClass = Object.assign({}, CLASSES, o.customClass || {});
      var will = o.willOpen;
      o.willOpen = function (popup) { decorate(popup, kind); if (typeof will === 'function') will(popup); };
      return fire.call(Swal, o);
    };
    Swal.__runyaStyled = true;
  }
  patch();
  document.addEventListener('DOMContentLoaded', patch);   // SweetAlert loads with "defer", so it exists by now
  window.addEventListener('load', patch);
})();
(function () {
  var disc = function (c, g) { return '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="' + c + '"/>' + g + '</svg>'; };
  var st = 'stroke="#fff" stroke-width="2.6" fill="none" stroke-linecap="round" stroke-linejoin="round"';
  var ICONS = {
    error:   disc('#dc2626', '<path d="M8 8l8 8M16 8l-8 8" ' + st + '/>'),
    warning: disc('#e59700', '<path d="M12 6.5v7" ' + st + '/><circle cx="12" cy="17.3" r="1.5" fill="#fff"/>'),
    info:    disc('#2caee2', '<path d="M12 11v6" ' + st + '/><circle cx="12" cy="7.6" r="1.5" fill="#fff"/>')
  };
  ICONS.question = ICONS.info;
  function esc(t) { return String(t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function titleHtml(text, kind) {
    var w = String(text).trim().split(/\s+/), first = w.length > 1 ? w.shift() : '';
    return '<span class="rt-row">' + (ICONS[kind] ? '<span class="rt-ico" aria-hidden="true">' + ICONS[kind] + '</span>' : '') +
      '<span class="rt-txt">' + (first ? '<span class="rt-a">' + esc(first) + '</span> ' : '') + '<span class="rt-b">' + esc(w.join(' ')) + '</span></span></span>';
  }

  /* the built-in card (same look as the SweetAlert one) */
  function modal(o) {
    return new Promise(function (resolve) {
      var prev = document.activeElement;
      var ov = document.createElement('div');
      ov.className = 'rfb-overlay';
      ov.innerHTML =
        '<div class="swal2-popup runya-alert rfb-card" role="alertdialog" aria-modal="true" aria-labelledby="rfbTitle">' +
        '<button type="button" class="runya-alert-x" aria-label="Close">&times;</button>' +
        '<h2 class="runya-alert-title' + (o.title.length > 20 ? ' is-long' : '') + '" id="rfbTitle">' + titleHtml(o.title, o.icon) + '</h2>' +
        (o.text ? '<div class="runya-alert-text">' + esc(o.text) + '</div>' : '') +
        (o.last
          ? '<div class="runya-alert-actions"><button type="button" class="runya-alert-btn is-ghost" data-r="0">' + esc(o.cancel) + '</button>' +
            '<button type="button" class="runya-alert-btn swal2-confirm" data-r="1">' + esc(o.confirm) + '</button></div></div>'
          : '<div class="runya-alert-actions"><button type="button" class="runya-alert-btn swal2-confirm" data-r="1">' + esc(o.confirm) + '</button>' +
            '<button type="button" class="runya-alert-btn is-ghost" data-r="0">' + esc(o.cancel) + '</button></div></div>');
      document.body.appendChild(ov);
      document.documentElement.classList.add('rfb-open');
      var done = false;
      function close(v) {
        if (done) return; done = true;
        document.removeEventListener('keydown', onKey, true);
        ov.remove(); document.documentElement.classList.remove('rfb-open');
        if (prev && prev.focus) prev.focus();
        resolve(v);
      }
      function onKey(e) { if (e.key === 'Escape') { e.preventDefault(); close(false); } }
      document.addEventListener('keydown', onKey, true);
      ov.addEventListener('mousedown', function (e) { if (e.target === ov) close(false); });
      ov.querySelector('.runya-alert-x').addEventListener('click', function () { close(false); });
      ov.querySelectorAll('[data-r]').forEach(function (b) { b.addEventListener('click', function () { close(b.getAttribute('data-r') === '1'); }); });
      ov.querySelector('[data-r="1"]').focus();
    });
  }

  function ask(src) {
    var o = {
      icon: src.getAttribute('data-confirm-icon') || 'warning', title: src.getAttribute('data-confirm') || 'Are you sure?', text: src.getAttribute('data-confirm-text') || '',
      confirm: src.getAttribute('data-confirm-btn') || 'Yes, continue', cancel: src.getAttribute('data-cancel-btn') || 'Cancel',
      last: src.hasAttribute('data-confirm-last')
    };
    return new Promise(function (resolve) {
      var settled = false;
      function finish(v) { if (!settled) { settled = true; resolve(v); } }
      function fallback() { if (!settled) { settled = true; modal(o).then(resolve); } }
      if (!window.Swal || typeof Swal.fire !== 'function') return fallback();
      try {
        Swal.fire({ icon: o.icon, title: o.title, text: o.text, showCancelButton: true, reverseButtons: !!o.last, confirmButtonText: o.confirm, cancelButtonText: o.cancel })
          .then(function (r) { finish(!!r.isConfirmed); }, fallback);
      } catch (err) { return fallback(); }
      // SweetAlert loaded but nothing appeared: show the built-in card instead
      setTimeout(function () { if (!settled && !document.querySelector('.swal2-popup')) fallback(); }, 600);
    });
  }
  window.RunyaAsk = ask;

  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('button, input[type="submit"]') : null;
    if (!b || b.__confirmed || (b.getAttribute('type') || 'submit').toLowerCase() !== 'submit') return;
    var src = b.hasAttribute('data-confirm') ? b : (b.form && b.form.hasAttribute('data-confirm') ? b.form : null);
    if (!src) return;
    e.preventDefault();
    ask(src).then(function (ok) { if (ok) { b.__confirmed = true; b.click(); b.__confirmed = false; } });
  });
})();
/* password requirement chips: <input data-pwrules="#listId"> with <li data-rule="length|number|upper|lower"> */
(function () {
  var rules = { length: function (v) { return v.length >= 8; }, number: function (v) { return /[0-9]/.test(v); }, upper: function (v) { return /[A-Z]/.test(v); }, lower: function (v) { return /[a-z]/.test(v); } };
  document.querySelectorAll('input[data-pwrules]').forEach(function (inp) {
    var list = document.querySelector(inp.getAttribute('data-pwrules'));
    if (!list) return;
    function refresh() { list.querySelectorAll('li[data-rule]').forEach(function (li) { var fn = rules[li.getAttribute('data-rule')]; li.classList.toggle('met', !!fn && fn(inp.value)); }); }
    inp.addEventListener('input', refresh); refresh();
  });
})();
