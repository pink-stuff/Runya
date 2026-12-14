/* Runya - event page: live search across ALL runs, jump-to-date */
document.addEventListener('DOMContentLoaded', function () {
  var listView = document.getElementById('calListView');
  var searchView = document.getElementById('calSearchView');
  var search = document.getElementById('calSearch');
  var empty = document.getElementById('calEmpty');
  var none = document.getElementById('calNone');
  var date = document.getElementById('calDate');
  var range = document.getElementById('calRange');
  var tba = document.querySelector('.tba-panel');
  var rangeHtml = range ? range.innerHTML : '';

  if (date) date.addEventListener('change', function () { if (date.value) date.form.submit(); });

  // open the date picker no matter which part of the "November 2026" box is clicked (browsers otherwise only open it from the icon)
  var picker = document.querySelector('.month-picker');
  var openPicker = function () {
    if (date && typeof date.showPicker === 'function') {
      try { date.showPicker(); } catch (err) { /* already open or not allowed */ }
    }
  };
  if (date) date.addEventListener('click', openPicker);
  if (picker) picker.addEventListener('click', function (e) { if (e.target !== date) openPicker(); });

  if (!search || !searchView) return;
  var run = function () {
    var q = search.value.trim().toLowerCase();
    if (!q) {
      // back to the normal day / week / month view
      searchView.hidden = true;
      if (listView) listView.hidden = false;
      if (none) none.hidden = false;
      if (empty) empty.hidden = true;
      if (tba) tba.hidden = false;
      if (range) range.innerHTML = rangeHtml;
      return;
    }
    // searching: look through every run, whatever day / week is on screen
    if (listView) listView.hidden = true;
    if (none) none.hidden = true;
    if (tba) tba.hidden = true;
    searchView.hidden = false;
    var shown = 0;
    searchView.querySelectorAll('.event-card').forEach(function (el) {
      var ok = (el.dataset.search || '').indexOf(q) !== -1;
      el.style.display = ok ? '' : 'none';
      if (ok) shown++;
    });
    if (empty) empty.hidden = shown > 0;
    if (range) {
      range.textContent = 'Results for “' + search.value.trim() + '” ';
      var c = document.createElement('span');
      c.className = 'cal-count';
      c.textContent = shown + ' event' + (shown === 1 ? '' : 's');
      range.appendChild(c);
    }
  };
  search.addEventListener('input', run);
  search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
  if (search.value) run();
});