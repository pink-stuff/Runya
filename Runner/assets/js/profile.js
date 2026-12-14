/* Runya - profile: bibs/certificates filters, activity filters, delete confirmations */
document.addEventListener('DOMContentLoaded', function () {
  /* season filter inside each headline stat card (each card filters on its own) */
  var pfStats = document.getElementById('pfStats');
  if (pfStats) {
    var statData = {};
    try { statData = JSON.parse(pfStats.dataset.stats || '{}'); } catch (e) {}
    pfStats.querySelectorAll('[data-season-card]').forEach(function (card) {
      var sel = card.querySelector('[data-season-sel]'), thisYear = sel.options[0].value;
      sel.addEventListener('change', function () {
        var v = sel.value, d = statData[v];
        if (!d) return;
        var lbl = card.querySelector('[data-lbl]'), isKm = card.dataset.seasonCard === 'km';
        if (isKm) {
          card.querySelector('[data-km]').textContent = d.km;
          card.querySelector('[data-pace]').textContent = d.pace;
          lbl.textContent = v === 'all' ? 'All season' : (v === thisYear ? 'Season' : v);
        } else {
          card.querySelector('[data-runs]').textContent = d.runs;
          lbl.textContent = v === 'all' ? 'all seasons' : (v === thisYear ? 'this season' : 'in ' + v);
        }
      });
    });
  }

  /* bibs & certificates */
  var filter = document.getElementById('bibFilter');
  if (filter) {
    var show = 'all';
    var search = document.getElementById('bibSearch'), year = document.getElementById('bibYear'), dist = document.getElementById('bibDist');
    var apply = function () {
      var q = search.value.trim().toLowerCase(), any = false;
      document.querySelectorAll('.shelf').forEach(function (shelf) {
        var group = shelf.dataset.group, visible = 0;
        shelf.querySelectorAll('.bib-card, .cert-card').forEach(function (c) {
          var ok = (!q || c.dataset.text.indexOf(q) !== -1) && (!year.value || c.dataset.year === year.value) && (!dist.value || c.dataset.dist === dist.value);
          c.hidden = !ok; if (ok) visible++;
        });
        var hide = (show !== 'all' && show !== group) || visible === 0;
        shelf.hidden = hide; if (!hide) any = true;
      });
      var empty = document.getElementById('bibEmpty'); if (empty) empty.hidden = any || !document.querySelector('.shelf');
    };
    filter.querySelectorAll('button').forEach(function (b) {
      b.addEventListener('click', function () {
        show = b.dataset.show;
        filter.querySelectorAll('button').forEach(function (x) { x.classList.toggle('is-active', x === b); });
        apply();
      });
    });
    [search, year, dist].forEach(function (el) { el.addEventListener('input', apply); el.addEventListener('change', apply); });
  }

  /* activity log */
  var aSearch = document.getElementById('actSearch');
  if (aSearch) {
    var aSeason = document.getElementById('actSeason'), count = document.getElementById('actCount'), aEmpty = document.getElementById('actEmpty');
    var runAct = function () {
      var q = aSearch.value.trim().toLowerCase(), total = 0;
      document.querySelectorAll('.season').forEach(function (s) {
        var seasonOk = !aSeason.value || s.dataset.season === aSeason.value, shown = 0;
        s.querySelectorAll('.act-row').forEach(function (r) {
          var ok = seasonOk && (!q || r.dataset.text.indexOf(q) !== -1);
          r.hidden = !ok; if (ok) shown++;
        });
        s.hidden = shown === 0; total += shown;
      });
      count.textContent = 'All activity (' + total + ')';
      if (aEmpty) aEmpty.hidden = total > 0 || !document.querySelector('.season');
    };
    aSearch.addEventListener('input', runAct); aSeason.addEventListener('change', runAct);
  }

  /* confirm destructive forms (SweetAlert "are you sure", falls back to the browser prompt) */
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || !f.matches || !f.matches('form[data-confirm]')) return;
    if (f.dataset.ok) return;
    e.preventDefault();
    var msg = f.dataset.confirm || 'Are you sure?', name = f.dataset.title || '';
    var go = function () { f.dataset.ok = 1; f.submit(); };
    if (!window.Swal) { if (window.confirm(msg)) go(); return; }
    Swal.fire({
      icon: 'warning',
      title: msg,
      text: (name ? '"' + name + '" will be permanently removed. ' : '') + 'This cannot be undone.',
      showCancelButton: true,
      confirmButtonText: 'Yes, delete it',
      cancelButtonText: 'Cancel',
      confirmButtonColor: '#e61b72',
      reverseButtons: false,
      focusCancel: true
    }).then(function (r) { if (r.isConfirmed) go(); });
  }, true);
});