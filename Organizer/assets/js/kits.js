/* Runya Organizer - kit claiming */
(function () {
  'use strict';
  var esc = Org.esc;

  /* Marks a kit claimed. The button then turns into "Mark as unclaimed" in the table row. */
  function doClaim(id, after) {
    return Org.post('ajax/kit.php', { do: 'claim', id: id }).then(function (res) {
      if (!res.success && window.Swal) Swal.fire({ icon: 'warning', title: 'Cannot claim', text: res.message });
      if (after) after(res);
    });
  }
  /* keep a table row in step with the kit's state without reloading the page */
  function updateRow(tr, row) {
    if (!tr || !row) return;
    var cells = tr.children, claimed = !!row.claimed;
    cells[5].innerHTML = '<span class="badge ' + (claimed ? 'badge-green' : 'badge-amber') + '">' + (claimed ? 'Claimed' : 'Unclaimed') + '</span>';
    cells[6].innerHTML = claimed ? esc(row.claimed_at || '') + '<span class="sub">by ' + esc(row.claimer || 'staff') + '</span>' : '—';
    var id = row.id, name = esc(row.name);
    cells[7].innerHTML = (claimed && row.claim_open === false)
      ? '<button type="button" class="btn btn-soft btn-xs" disabled title="Locked: kits can only be changed until the event date (' + esc(row.event_date || '') + ')">Mark as unclaimed</button>'
      : claimed
      ? '<button type="button" class="btn btn-soft btn-xs js-undo" data-id="' + id + '" data-name="' + name + '">Mark as unclaimed</button>'
      : (row.claim_open === false
        ? '<button type="button" class="btn btn-soft btn-xs" disabled title="Kits can only be marked as claimed until the event date (' + esc(row.event_date || '') + ')">Claiming closed</button>'
        : '<button type="button" class="btn btn-green btn-xs js-claim" data-id="' + id + '">Mark claimed</button>');
  }
  function undoDone(res, after) {
    if (!res.success) Swal.fire({ icon: 'error', title: 'Could not update', text: res.message });
    if (after) after(res);
  }
  /* one click, no reason asked for (the change is still written to the audit log) */
  function quickUndo(id, name, after) {
    Org.post('ajax/kit.php', { do: 'undo', id: id, quick: 1 }).then(function (res) { undoDone(res, after); });
  }
  function doUndo(id, name, after) {
    Org.confirm({ icon: 'question', title: 'Mark ' + name + ' as unclaimed?', text: 'The kit will go back to the unclaimed list.', confirm: 'Mark as unclaimed' })
      .then(function (ok) { if (ok) quickUndo(id, name, after); });
  }

  document.addEventListener('click', function (e) {
    var tc = e.target.closest('.js-claim'), tu = e.target.closest('.js-undo');
    if (tc) { tc.disabled = true; doClaim(tc.getAttribute('data-id'), function (res) { if (res.row) updateRow(tc.closest('tr'), res.row); else tc.disabled = false; }); }
    if (tu) doUndo(tu.getAttribute('data-id'), tu.getAttribute('data-name'), function (res) { if (res.row) updateRow(tu.closest('tr'), res.row); });
  });

  /* live list filter: results update while typing, no Apply button */
  var ff = document.querySelector('form.filters');
  if (ff && window.fetch && window.DOMParser) {
    var fTimer = null, fCtrl = null;
    var runFilter = function () {
      var url = location.pathname + '?' + new URLSearchParams(new FormData(ff)).toString();
      if (fCtrl) fCtrl.abort();
      fCtrl = new AbortController();
      fetch(url, { signal: fCtrl.signal, credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        ['kit-results', 'kit-tabs', 'kit-exports'].forEach(function (id) {
          var fresh = doc.getElementById(id), cur = document.getElementById(id);
          if (fresh && cur) cur.innerHTML = fresh.innerHTML;
        });
        history.replaceState(null, '', url);
      }).catch(function (err) { if (err.name !== 'AbortError') ff.submit(); });
    };
    ['q'].forEach(function (n) {
      var el = ff.elements[n];
      if (el) el.addEventListener('input', function () { clearTimeout(fTimer); fTimer = setTimeout(runFilter, 250); });
    });
    if (ff.elements.view) ff.elements.view.addEventListener('change', runFilter);
    ff.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(fTimer); runFilter(); });
  }
})();