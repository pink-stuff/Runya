/* Runya - shared behaviour: dropdowns, mobile menu, search, logout confirm, home filter, save/like toggles */
(function () {
  'use strict';
  var csrf = document.body.getAttribute('data-csrf') || '';

  function post(url, data) {
    var body = new FormData();
    Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
    body.append('csrf', csrf);
    return fetch(url, { method: 'POST', body: body, headers: { 'X-CSRF-Token': csrf } })
      .then(function (r) { return r.json(); })
      .catch(function () { return { success: false, message: 'Network error. Please try again.' }; });
  }
  window.RunyaPost = post;

  function toast(icon, title, text) {
    if (window.Swal) Swal.fire({ icon: icon, title: title, text: text || '', timer: 1800, showConfirmButton: false, timerProgressBar: true });
  }
  window.RunyaToast = toast;

  document.addEventListener('DOMContentLoaded', function () {
    /* ---- dropdowns ---- */
    var dropdowns = document.querySelectorAll('.dropdown');
    dropdowns.forEach(function (dd) {
      var btn = dd.querySelector('.dropdown-toggle');
      if (!btn) return;
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        var open = !dd.classList.contains('open');
        dropdowns.forEach(function (d) { d.classList.remove('open'); var b = d.querySelector('.dropdown-toggle'); if (b) b.setAttribute('aria-expanded', 'false'); });
        dd.classList.toggle('open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    });
    document.addEventListener('click', function (e) {
      dropdowns.forEach(function (d) { if (!d.contains(e.target)) d.classList.remove('open'); });
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        dropdowns.forEach(function (d) { d.classList.remove('open'); });
        var s = document.getElementById('siteSearch'); if (s && !s.hidden) toggleSearch(false);
      }
    });

    /* ---- mobile menu ---- */
    var menuToggle = document.getElementById('menuToggle');
    var mainNav = document.getElementById('mainNav');
    if (menuToggle && mainNav) {
      menuToggle.addEventListener('click', function (e) {
        e.stopPropagation();
        var open = mainNav.classList.toggle('open');
        menuToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        menuToggle.classList.toggle('is-open', open);
      });
      document.addEventListener('click', function (e) {
        if (!mainNav.contains(e.target) && !menuToggle.contains(e.target)) {
          mainNav.classList.remove('open');
          menuToggle.setAttribute('aria-expanded', 'false');
          menuToggle.classList.remove('is-open');
        }
      });
    }

    /* ---- header search ---- */
    var searchToggle = document.getElementById('searchToggle');
    var siteSearch = document.getElementById('siteSearch');
    function toggleSearch(show) {
      if (!siteSearch) return;
      siteSearch.hidden = !show;
      searchToggle.setAttribute('aria-expanded', show ? 'true' : 'false');
      if (show) siteSearch.querySelector('input[type=search]').focus();
    }
    if (searchToggle && siteSearch) {
      searchToggle.addEventListener('click', function () { toggleSearch(siteSearch.hidden); });
    }

    /* ---- logout confirmation ---- */
    var logoutBtn = document.getElementById('logoutBtn');
    if (logoutBtn) {
      logoutBtn.addEventListener('click', function (e) {
        e.preventDefault();
        var href = this.getAttribute('href') || 'logout.php';
        if (!window.Swal) { window.location.href = href; return; }
        Swal.fire({
          icon: 'question', title: 'Log out?', text: 'Are you sure you want to log out of your account?',
          showCancelButton: true, confirmButtonText: 'Yes, log out', cancelButtonText: 'Cancel', reverseButtons: false
        }).then(function (r) { if (r.isConfirmed) window.location.href = href; });
      });
    }

    /* ---- home: featured runs quick filter ---- */
    var filterForm = document.getElementById('runFilter');
    var cards = document.querySelectorAll('#eventGrid .event-card');
    if (filterForm && cards.length) {
      var searchInput = document.getElementById('runSearch');
      var locationSelect = document.getElementById('runLocation');
      var pills = document.querySelectorAll('#distancePills .pill');
      var emptyMsg = document.getElementById('eventsEmpty');
      var activeDistance = 'all';

      var applyFilter = function () {
        var q = (searchInput.value || '').trim().toLowerCase();
        var loc = locationSelect.value;
        var shown = 0;
        cards.forEach(function (card) {
          var distances = (card.dataset.distances || '').split(',');
          var ok = true;
          if (q && card.dataset.name.indexOf(q) === -1) ok = false;
          if (loc && card.dataset.location !== loc) ok = false;
          if (activeDistance !== 'all' && distances.indexOf(activeDistance) === -1) ok = false;
          card.hidden = !ok;
          if (ok) shown++;
        });
        if (emptyMsg) emptyMsg.hidden = shown > 0;
      };
      pills.forEach(function (pill) {
        pill.addEventListener('click', function () {
          pills.forEach(function (p) { p.classList.remove('is-active'); });
          pill.classList.add('is-active');
          activeDistance = pill.dataset.distance;
          applyFilter();
        });
      });
      searchInput.addEventListener('input', applyFilter);
      locationSelect.addEventListener('change', applyFilter);
      filterForm.addEventListener('submit', function (e) {
        e.preventDefault(); applyFilter();
        var t = document.getElementById('events'); if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    }

    /* ---- save-event bookmark buttons (event details, saved list) ---- */
    document.querySelectorAll('[data-save-event]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        if (document.body.dataset.loggedIn !== '1') {
          window.location.href = 'login.php?next=' + encodeURIComponent(location.pathname.split('/').pop() + location.search);
          return;
        }
        post('ajax/toggle_save.php', { marathon_id: btn.dataset.saveEvent }).then(function (res) {
          if (!res.success) { toast('error', 'Could not save', res.message); return; }
          document.querySelectorAll('[data-save-event="' + btn.dataset.saveEvent + '"]').forEach(function (b) {
            b.classList.toggle('is-saved', res.saved);
            b.setAttribute('aria-pressed', res.saved ? 'true' : 'false');
            var ic = b.querySelector('.ms'); if (ic) ic.classList.toggle('fill', res.saved);
            var lab = b.querySelector('.save-label'); if (lab) lab.textContent = res.saved ? 'Saved' : (lab.dataset.off || 'Save Event');
          });
          if (btn.dataset.removeCard && !res.saved) {
            var card = btn.closest('[data-saved-card]');
            if (card) card.remove();
            var left = document.querySelectorAll('[data-saved-card]').length;
            var count = document.getElementById('savedCount'); if (count) count.textContent = left;
            document.querySelectorAll('[data-tab-count="saved"]').forEach(function (c) { c.textContent = left; c.hidden = left === 0; });
            var empty = document.getElementById('savedEmpty'); if (empty) empty.hidden = left > 0;
          }
          toast('success', res.saved ? 'Event saved' : 'Removed from saved');
        });
      });
    });
  });
})();

/* Not logged in: actions that need an account show a "log in first" alert instead of jumping straight to the login page.
   - every link to register_event.php (home cards, event calendar, event details, profile)
   - any link marked data-login-alert="rating" (Rate Us page) */
(function () {
  var REASONS = {
    register: 'Please log in to your Runya account before registering for a fun run. It only takes a moment.',
    rating: 'Please log in to your Runya account before rating Runya. It only takes a moment.'
  };

  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    if (document.body.dataset.loggedIn === '1' || !window.Swal) return;   // no Swal: normal redirect to login
    var a = e.target.closest ? e.target.closest('a[href*="register_event.php"], a[data-login-alert]') : null;
    if (!a) return;

    var reason, next;
    if (a.dataset.loginAlert) {
      reason = a.dataset.loginAlert;
      next = new URL(a.href, location.href).searchParams.get('next') || '';
    } else if (/\/register_event\.php$/.test(a.pathname)) {   // not the alert's own Sign up link, whose ?next= contains that name
      reason = 'register';
      next = a.getAttribute('href').replace(/^.*\//, '');      // e.g. register_event.php?id=3
    } else {
      return;
    }
    next = encodeURIComponent(next);

    e.preventDefault();
    Swal.fire({
      runyaIcon: 'logo',
      title: 'LOGIN FIRST!',
      html: REASONS[reason] || REASONS.register,
      confirmButtonText: 'LOGIN NOW',
      footer: '<span>No account yet? <a href="register.php?next=' + next + '">Sign up</a></span>',
      allowOutsideClick: true
    }).then(function (r) {
      if (r.isConfirmed) window.location.href = 'login.php?next=' + next;
    });
  });
})();

/* Runya look for EVERY SweetAlert on the site: gradient-border card, two-tone italic title with a small icon,
   dark close (X) button and gradient pill buttons. Styles live in runya.css (".runya-alert ..."). */
(function () {
  var CLASSES = {
    popup: 'runya-alert',
    title: 'runya-alert-title',
    htmlContainer: 'runya-alert-text',
    actions: 'runya-alert-actions',
    confirmButton: 'runya-alert-btn',
    denyButton: 'runya-alert-btn is-ghost',
    cancelButton: 'runya-alert-btn is-ghost',
    closeButton: 'runya-alert-x',
    footer: 'runya-alert-foot',
    timerProgressBar: 'runya-alert-timer'
  };
  var disc = function (color, glyph) {
    return '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="' + color + '"/>' + glyph + '</svg>';
  };
  var stroke = 'stroke="#fff" stroke-width="2.6" fill="none" stroke-linecap="round" stroke-linejoin="round"';
  var ICONS = {
    success:  disc('#10b981', '<path d="M7 12.5l3.2 3.2L17 8.8" ' + stroke + '/>'),
    error:    disc('#dc2626', '<path d="M8 8l8 8M16 8l-8 8" ' + stroke + '/>'),
    warning:  disc('#e59700', '<path d="M12 6.5v7" ' + stroke + '/><circle cx="12" cy="17.3" r="1.5" fill="#fff"/>'),
    info:     disc('#2caee2', '<path d="M12 11v6" ' + stroke + '/><circle cx="12" cy="7.6" r="1.5" fill="#fff"/>'),
    logo:     '<img src="assets/img/runya-r.png" alt="">'
  };
  ICONS.question = ICONS.info;

  function esc(t) {
    return String(t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }

  /* first word dark, rest in the pink gradient, small icon in front */
  function decorate(popup, kind) {
    var title = popup.querySelector('.swal2-title');
    var text = title ? (title.textContent || '').trim() : '';
    if (!text) return;
    var words = text.split(/\s+/);
    var first = words.length > 1 ? words.shift() : '';
    title.innerHTML =
      '<span class="rt-row">' +
      (ICONS[kind] ? '<span class="rt-ico" aria-hidden="true">' + ICONS[kind] + '</span>' : '') +
      '<span class="rt-txt">' + (first ? '<span class="rt-a">' + esc(first) + '</span> ' : '') +
      '<span class="rt-b">' + esc(words.join(' ')) + '</span></span></span>';
    if (text.length > 20) title.classList.add('is-long');
  }

  function patch() {
    if (!window.Swal || Swal.__runyaStyled) return;
    var fire = Swal.fire;
    Swal.fire = function (opts) {
      if (!opts || typeof opts !== 'object' || opts.toast) return fire.apply(Swal, arguments);
      var o = Object.assign({ showCloseButton: true, buttonsStyling: false }, opts);
      // a modal <dialog> sits in the browser's top layer, above everything else; open the alert inside it so it shows in front
      var openDlg = document.querySelector('dialog[open]');
      if (openDlg && !o.target) o.target = openDlg;
      var kind = o.runyaIcon || o.icon;
      delete o.runyaIcon;
      o.customClass = Object.assign({}, CLASSES, o.customClass || {});
      var will = o.willOpen;
      o.willOpen = function (popup) {
        decorate(popup, kind);
        if (typeof will === 'function') will(popup);
      };
      return fire.call(Swal, o);
    };
    Swal.__runyaStyled = true;
  }
  patch();
  document.addEventListener('DOMContentLoaded', patch);   // the library loads with "defer", so it exists by now
  window.addEventListener('load', patch);
})();

/* data-confirm on a submit BUTTON (title, optional data-confirm-text / data-confirm-btn / data-cancel-btn / data-confirm-icon)
   asks with the Runya SweetAlert before the form is sent. (Whole-form data-confirm is handled in profile.js.) */
(function () {
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('button[data-confirm]') : null;
    if (!b || b.__confirmed || (b.getAttribute('type') || 'submit').toLowerCase() !== 'submit') return;
    e.preventDefault();
    var title = b.getAttribute('data-confirm') || 'Are you sure?';
    if (!window.Swal) { if (window.confirm(title)) { b.__confirmed = true; b.click(); b.__confirmed = false; } return; }
    Swal.fire({
      icon: b.getAttribute('data-confirm-icon') || 'warning', title: title, text: b.getAttribute('data-confirm-text') || '',
      showCancelButton: true, reverseButtons: false,
      confirmButtonText: b.getAttribute('data-confirm-btn') || 'Yes, continue', cancelButtonText: b.getAttribute('data-cancel-btn') || 'Cancel'
    }).then(function (r) { if (r.isConfirmed) { b.__confirmed = true; b.click(); b.__confirmed = false; } });
  });
})();