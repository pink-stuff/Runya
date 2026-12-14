/* Runya Organizer - create / edit event form */
(function () {
  'use strict';
  /* Province > city/municipality > barangay: handled by assets/js/geo.js */

  /* schedule photo preview */
  var sf = document.getElementById('schedule_image');
  var sp = document.getElementById('schedPreview');
  var sph = document.getElementById('schedPh');
  if (sf && sp) sf.addEventListener('change', function () {
    var f = sf.files[0];
    if (!f) return;
    if (f.size > 3000000) { Org.toast('error', 'That image is over 3 MB'); sf.value = ''; return; }
    sp.src = URL.createObjectURL(f); sp.hidden = false; if (sph) sph.hidden = true;
  });

  /* course map photo preview */
  var rf = document.getElementById('route_image');
  var rp = document.getElementById('routePreview');
  var rph = document.getElementById('routePh');
  if (rf && rp) rf.addEventListener('change', function () {
    var f = rf.files[0];
    if (!f) return;
    if (f.size > 3000000) { Org.toast('error', 'That image is over 3 MB'); rf.value = ''; return; }
    rp.src = URL.createObjectURL(f); rp.hidden = false; if (rph) rph.hidden = true;
  });

  /* poster preview */
  var file = document.getElementById('poster');
  var prev = document.getElementById('posterPreview');
  var ph = document.getElementById('posterPh');
  if (file && prev) file.addEventListener('change', function () {
    var f = file.files[0];
    if (!f) return;
    if (f.size > 3000000) { Org.toast('error', 'That image is over 3 MB'); file.value = ''; return; }
    prev.src = URL.createObjectURL(f); prev.hidden = false; if (ph) ph.hidden = true;
  });

  /* official poster slots: live preview + X button to clear a wrong photo */
  document.querySelectorAll('.poster-slot').forEach(function (slot) {
    var inp = slot.querySelector('.slot-file'), img = slot.querySelector('.slot-img'), ph = slot.querySelector('.slot-ph'),
        x = slot.querySelector('.slot-x'), rm = slot.querySelector('.slot-rm');
    if (!inp || !img) return;
    function show(on) { img.hidden = !on; if (ph) ph.hidden = on; if (x) x.hidden = !on; }
    inp.addEventListener('change', function () {
      var f = inp.files[0];
      if (!f) return;
      if (f.size > 3000000) { Org.toast('error', 'That image is over 3 MB'); inp.value = ''; return; }
      img.src = URL.createObjectURL(f); show(true);
      if (rm) rm.checked = false;          // a new file replaces the saved poster
    });
    if (x) x.addEventListener('click', function () {
      inp.value = '';                      // drop a wrongly chosen file
      img.removeAttribute('src');
      if (rm) rm.checked = true;           // and, if a saved poster was there, delete it when the form is saved
      show(false);
    });
  });
})();

/* Add / remove buttons (categories + every repeatable list). Uses event delegation on the document, so it keeps
   working for rows added later and cannot be broken by anything else on the page. */
(function () {
  'use strict';
  function toast(kind, msg) { if (window.Org && Org.toast) Org.toast(kind, msg); else window.alert(msg); }
  function syncAddon(card) {
    var adds = card.querySelectorAll('.addon');
    card.querySelectorAll('.mode').forEach(function (sel, i) {
      var add = adds[i];
      if (!add) return;
      var on = sel.value === 'optional';
      add.readOnly = !on;                       // readOnly (not disabled) keeps the row arrays aligned on submit
      add.classList.toggle('is-off', !on);
      add.tabIndex = on ? 0 : -1;
      if (!on) add.value = '';
    });
  }
  function renumber() {
    document.querySelectorAll('#catList .cat-card').forEach(function (c, i) { var n = c.querySelector('.cat-n'); if (n) n.textContent = i + 1; });
  }
  function fromTemplate(id) {
    var t = document.getElementById(id);
    if (!t) return null;
    if (t.content && t.content.firstElementChild) return t.content.firstElementChild.cloneNode(true);
    var d = document.createElement('div');       // fallback for very old browsers
    d.innerHTML = t.innerHTML;
    return d.firstElementChild;
  }
  document.querySelectorAll('#catList .cat-card').forEach(syncAddon);

  document.addEventListener('change', function (e) {
    if (e.target.classList && e.target.classList.contains('mode')) { var card = e.target.closest('.cat-card'); if (card) syncAddon(card); }
  });

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t.closest) return;
    var btn;
    try {
      if ((btn = t.closest('#addCat'))) {
        e.preventDefault();
        var list = document.getElementById('catList');
        var node = fromTemplate('catTpl');
        if (!list || !node) { toast('error', 'Could not add a category. Please reload the page.'); return; }
        list.appendChild(node); syncAddon(node); renumber();
        var first = node.querySelector('input[name="cat_label[]"]'); if (first) first.focus();
        return;
      }
      if ((btn = t.closest('.cat-card .rm'))) {
        e.preventDefault();
        if (btn.disabled) return;
        var l2 = document.getElementById('catList');
        if (l2.querySelectorAll('.cat-card').length < 2) { toast('info', 'Keep at least one category'); return; }
        btn.closest('.cat-card').remove(); renumber();
        return;
      }
      if ((btn = t.closest('.rep-add'))) {
        e.preventDefault();
        var box = btn.closest('[data-rep]');
        var rl = box.querySelector('.rep-list');
        if (rl.querySelectorAll('.rep-row').length >= 20) { toast('info', 'That is the maximum for this list'); return; }
        var row = fromTemplate('tpl-' + box.getAttribute('data-rep'));
        if (!row) { toast('error', 'Could not add a row. Please reload the page.'); return; }
        rl.appendChild(row);
        var f = row.querySelector('input,textarea'); if (f) f.focus();
        return;
      }
      if ((btn = t.closest('.rep-rm'))) {
        e.preventDefault();
        var r = btn.closest('.rep-row'); if (r) r.remove();
      }
    } catch (err) {
      if (window.console) console.error(err);
      toast('error', 'Something went wrong adding that. Please reload the page.');
    }
  });
  /* registration window: opens < deadline < event start (never equal, never reversed) */
  (function () {
    var ev = document.getElementById('event_datetime'), op = document.getElementById('reg_opens'),
        dl = document.getElementById('reg_deadline'), tba = document.getElementById('date_tba');
    if (!ev || !op || !dl) return;
    function ms(el) { return el.value ? new Date(el.value).getTime() : NaN; }   // datetime-local value, minute precision
    function show(el, msg) {
      var box = el.closest('.fld'), old = box.querySelector('.js-err');
      el.setCustomValidity(msg || '');
      if (old) old.remove();
      if (msg) {
        var d = document.createElement('div'); d.className = 'err js-err'; d.textContent = msg; el.insertAdjacentElement('afterend', d);
        box.classList.add('has-err');
      } else if (!box.querySelector('.err')) box.classList.remove('has-err');
      else { box.classList.remove('has-err'); box.querySelectorAll('.err:not(.js-err)').forEach(function (n) { n.remove(); }); }
    }
    var ttba = document.getElementById('time_tba');
    function check() {
      var e = tba && tba.checked ? NaN : ms(ev), o = ms(op), d = ms(dl), eo = '', ed = '', ee = '';
      /* a NEW event can be as early as tomorrow (not today or earlier) */
      if (ev.hasAttribute('data-new-event') && !isNaN(e)) {
        var n0 = new Date(), earliest = new Date(n0.getFullYear(), n0.getMonth(), n0.getDate() + 1).getTime();
        if (e < earliest) ee = 'The event must be tomorrow or later. Pick ' + new Date(earliest).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) + ' or later.';
      }
      show(ev, ee);
      if (!isNaN(e) && !isNaN(d)) { if (d === e) ed = 'The deadline cannot be the same as the event start date and time.'; else if (d > e) ed = 'The deadline must be before the event start date and time.'; }
      if (!isNaN(e) && !isNaN(o)) { if (o === e) eo = 'Registration cannot open at the same date and time the event starts.'; else if (o > e) eo = 'Registration must open before the event start date and time.'; }
      if (!isNaN(o) && !isNaN(d)) {
        if (o === d) { eo = eo || 'Registration opening and the deadline cannot be the same date and time.'; ed = ed || 'Registration opening and the deadline cannot be the same date and time.'; }
        else if (o > d) { eo = eo || 'Registration must open before the deadline.'; ed = ed || 'The deadline cannot be before registration opens.'; }
      }
      show(op, eo); show(dl, ed);
      /* the pickers also grey out impossible days */
      var top = !isNaN(e) ? ev.value : '';
      dl.max = top; op.max = !isNaN(d) && (isNaN(e) || d < e) ? dl.value : top;
      dl.min = op.value || '';
    }
    [ev, op, dl, tba, ttba].forEach(function (el) { if (el) { el.addEventListener('input', check); el.addEventListener('change', check); } });
    var form = ev.form;
    if (form) form.addEventListener('submit', function (evt) {
      check();
      var bad = [ev, op, dl].filter(function (x) { return !x.checkValidity(); })[0];
      if (bad) { evt.preventDefault(); bad.reportValidity(); }
    });
    check();
  })();

})();