/* Runya - cascading Province > City/Municipality > Barangay dropdowns.
 *
 * Markup: three <select>s that share a data-geo-url and carry data-geo-level="province|municipality|barangay"
 * (and, if a page has more than one set, the same data-geo-group on all three). The server renders the lists for
 * the saved selection; this script only fetches a list when its parent changes.
 * Copies of this file live in Runner/, Organizer/ and Admin/ assets/js - keep them identical.
 */
(function () {
  'use strict';

  function sel(level, group) {
    return document.querySelector('select[data-geo-level="' + level + '"][data-geo-group="' + group + '"]');
  }
  function reset(el, text, disabled) {
    el.innerHTML = '';
    el.appendChild(new Option(text, ''));
    el.disabled = !!disabled;
  }
  function fill(el, items, placeholder) {
    el.innerHTML = '';
    el.appendChild(new Option(placeholder, ''));
    var frag = document.createDocumentFragment();
    items.forEach(function (it) { frag.appendChild(new Option(it.name, it.id)); });
    el.appendChild(frag);
    el.disabled = false;
  }

  function bind(prov, muni, brgy) {
    var url = prov.getAttribute('data-geo-url');
    var tokens = { municipality: 0, barangay: 0 };
    var cache = {};

    function load(level, parent, target, placeholder, done) {
      var key = level + ':' + parent;
      var mine = ++tokens[target.getAttribute('data-geo-level')];
      function apply(items) {
        if (mine !== tokens[target.getAttribute('data-geo-level')]) return;      // a newer choice replaced this request
        fill(target, items, placeholder);
        if (items.length === 0) reset(target, 'Nothing listed', true);
        if (done) done();
      }
      if (cache[key]) { apply(cache[key]); return; }
      reset(target, 'Loading…', true);
      fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'level=' + level + '&parent=' + encodeURIComponent(parent), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.success) throw new Error(j.message || 'failed'); return j; }); })
        .then(function (j) { cache[key] = j.items; apply(j.items); })
        .catch(function () {
          if (mine !== tokens[target.getAttribute('data-geo-level')]) return;
          reset(target, 'Could not load. Pick the parent again.', true);
        });
    }

    prov.addEventListener('change', function () {
      tokens.barangay++;
      reset(brgy, 'Choose a city / municipality first', true);
      if (!prov.value) { tokens.municipality++; reset(muni, 'Choose a province first', true); return; }
      load('municipalities', prov.value, muni, 'Choose city / municipality…');
    });
    muni.addEventListener('change', function () {
      if (!muni.value) { tokens.barangay++; reset(brgy, 'Choose a city / municipality first', true); return; }
      load('barangays', muni.value, brgy, 'Choose barangay…');
    });
  }

  document.querySelectorAll('select[data-geo-level="province"]').forEach(function (prov) {
    var g = prov.getAttribute('data-geo-group') || '';
    var muni = sel('municipality', g), brgy = sel('barangay', g);
    if (muni && brgy) {
      [muni, brgy].forEach(function (s) { if (!s.getAttribute('data-geo-url')) s.setAttribute('data-geo-url', prov.getAttribute('data-geo-url')); });
      bind(prov, muni, brgy);
    }
  });
})();
