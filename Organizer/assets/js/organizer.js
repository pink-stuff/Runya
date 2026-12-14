/* Runya Organizer - shared behaviour */

/* Runya signature SweetAlert look for every Organizer alert and confirmation: gradient-border card, small icon + two-tone
   italic title, dark close (X) button and gradient pill buttons. Styles are in Runner/assets/css/runya.css (".runya-alert ...").
   Same behaviour as the patch in Runner/assets/js/runya.js; the __runyaStyled flag stops it from being applied twice. */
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
  'use strict';
  var csrf = document.body.getAttribute('data-csrf') || '';

  var Org = window.Org = {
    csrf: csrf,
    post: function (url, data) {
      var body = new FormData();
      Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
      body.append('csrf', csrf);
      return fetch(url, { method: 'POST', body: body, headers: { 'X-CSRF-Token': csrf } })
        .then(function (r) { return r.json(); })
        .catch(function () { return { success: false, message: 'Network error. Please try again.' }; });
    },
    toast: function (icon, title, text) {
      if (window.Swal) Swal.fire({ icon: icon, title: title, text: text || '', timer: 1700, showConfirmButton: false, timerProgressBar: true });
    },
    confirm: function (opts) {
      if (!window.Swal) return Promise.resolve(window.confirm(opts.title || 'Are you sure?'));
      return Swal.fire({
        icon: opts.icon || 'question', title: opts.title, text: opts.text || '', input: opts.input || undefined, inputPlaceholder: opts.placeholder || '',
        inputValidator: opts.required ? function (v) { return v && v.trim() ? undefined : 'This is required.'; } : undefined,
        showCancelButton: true, confirmButtonText: opts.confirm || 'Confirm', cancelButtonText: 'Cancel', reverseButtons: false
      }).then(function (r) { return opts.input ? (r.isConfirmed ? r.value : null) : r.isConfirmed; });
    },
    esc: function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  };

  document.addEventListener('DOMContentLoaded', function () {
    /* dropdowns */
    var dds = document.querySelectorAll('.dropdown');
    dds.forEach(function (dd) {
      var btn = dd.querySelector('.dropdown-toggle');
      if (!btn) return;
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var open = !dd.classList.contains('open');
        dds.forEach(function (d) { d.classList.remove('open'); });
        dd.classList.toggle('open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    });
    document.addEventListener('click', function (e) { dds.forEach(function (d) { if (!d.contains(e.target)) d.classList.remove('open'); }); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { dds.forEach(function (d) { d.classList.remove('open'); }); closeSide(); } });

    /* sidebar (mobile) */
    var toggle = document.getElementById('sideToggle');
    function closeSide() { document.body.classList.remove('side-open'); if (toggle) { toggle.setAttribute('aria-expanded', 'false'); toggle.classList.remove('is-open'); } }
    if (toggle) {
      toggle.addEventListener('click', function (e) {
        e.stopPropagation();
        var open = document.body.classList.toggle('side-open');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.classList.toggle('is-open', open);
      });
      var scrim = document.getElementById('sideScrim');
      if (scrim) scrim.addEventListener('click', closeSide);
    }

    /* logout confirmation */
    var lo = document.getElementById('logoutBtn');
    if (lo) lo.addEventListener('click', function (e) {
      e.preventDefault();
      Org.confirm({ icon: 'question', title: 'Log out?', text: 'Are you sure you want to log out of your account?', confirm: 'Yes, log out' }).then(function (ok) { if (ok) location.href = lo.href; });
    });

    /* [data-confirm] on forms: ask first, then submit. Optional data-confirm-input asks for a reason. */
    /* delegated, so forms that a page swaps in later (live search results, etc.) still ask first */
    (function () {
      document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f || !f.matches || !f.matches('form[data-confirm]')) return;
        if (f.dataset.confirmed === '1') return;
        e.preventDefault();
        var asks = f.getAttribute('data-confirm-input');
        Org.confirm({
          icon: f.getAttribute('data-confirm-icon') || 'warning', title: f.getAttribute('data-confirm'), text: f.getAttribute('data-confirm-text') || '',
          confirm: f.getAttribute('data-confirm-btn') || 'Yes, continue', input: asks ? 'textarea' : null, placeholder: asks || '', required: !!asks
        }).then(function (res) {
          if (res === null || res === false) return;
          if (asks) { var h = f.querySelector('[name=reason]'); if (h) h.value = res; }
          f.dataset.confirmed = '1';
          f.submit();
        });
      }, true);
    })();

    /* modals */
    document.querySelectorAll('[data-open]').forEach(function (b) {
      b.addEventListener('click', function () {
        var d = document.getElementById(b.getAttribute('data-open'));
        if (!d) return;
        if (b.hasAttribute('data-reset')) { var fm = d.querySelector('form'); if (fm) fm.reset(); d.querySelectorAll('input[type=hidden][data-fill]').forEach(function (h) { h.value = ''; }); }
        var fill = b.dataset;
        Object.keys(fill).forEach(function (k) {
          if (k === 'open' || k === 'reset') return;
          d.querySelectorAll('[data-fill="' + k + '"]').forEach(function (el) {
            if ('value' in el && el.tagName !== 'LI') el.value = fill[k]; else el.textContent = fill[k];
          });
        });
        if (d.showModal) d.showModal(); else d.setAttribute('open', '');
      });
    });
    document.querySelectorAll('dialog [data-close]').forEach(function (b) { b.addEventListener('click', function () { b.closest('dialog').close(); }); });
    document.querySelectorAll('dialog.modal').forEach(function (d) { d.addEventListener('click', function (e) { if (e.target === d) d.close(); }); });

    /* show / hide password */
    document.querySelectorAll('.pw-wrap button').forEach(function (b) {
      b.addEventListener('click', function () {
        var i = b.parentNode.querySelector('input');
        var show = i.type === 'password';
        i.type = show ? 'text' : 'password';
        b.setAttribute('aria-pressed', show ? 'true' : 'false');
        b.querySelector('.ms').textContent = show ? 'visibility_off' : 'visibility';
      });
    });

    /* password requirement chips: <input data-pwrules="#listId"> with <li data-rule="length|number|upper|lower"> */
    var pwRules = {
      length: function (v) { return v.length >= 8; },
      number: function (v) { return /[0-9]/.test(v); },
      upper: function (v) { return /[A-Z]/.test(v); },
      lower: function (v) { return /[a-z]/.test(v); }
    };
    document.querySelectorAll('input[data-pwrules]').forEach(function (inp) {
      var list = document.querySelector(inp.getAttribute('data-pwrules'));
      if (!list) return;
      function refresh() {
        list.querySelectorAll('li[data-rule]').forEach(function (li) {
          var fn = pwRules[li.getAttribute('data-rule')];
          li.classList.toggle('met', !!fn && fn(inp.value));
        });
      }
      inp.addEventListener('input', refresh);
      refresh();
    });

    /* auto-submit selects marked data-auto */
    document.querySelectorAll('select[data-auto]').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });

    /* select-all checkbox: <input type=checkbox data-all=".row-check"> */
    document.querySelectorAll('input[data-all]').forEach(function (all) {
      all.addEventListener('change', function () {
        document.querySelectorAll(all.getAttribute('data-all')).forEach(function (c) { if (!c.disabled) c.checked = all.checked; });
        all.dispatchEvent(new Event('rows-changed', { bubbles: true }));
      });
    });
  });
})();