/* Runya Organizer - bib generation page */
(function () {
  'use strict';
  var bar = document.getElementById('selBar'), n = document.getElementById('selN');
  function checked() { return Array.prototype.slice.call(document.querySelectorAll('.row-check:checked')); }
  function sync() { var c = checked().length; if (bar) { bar.hidden = c === 0; n.textContent = c; } }
  document.addEventListener('change', function (e) { if (e.target.classList.contains('row-check') || e.target.hasAttribute('data-all')) sync(); });
  document.addEventListener('rows-changed', sync);

  var ps = document.getElementById('printSel');
  if (ps) ps.addEventListener('click', function () {
    var ids = checked().map(function (c) { return c.value; });
    if (!ids.length) return;
    window.open('bib_print.php?event=' + ps.getAttribute('data-event') + '&ids=' + ids.join(','), '_blank', 'noopener');
  });

  var ds = document.getElementById('dlSel');
  if (ds) ds.addEventListener('click', function () {
    var ids = checked().map(function (c) { return c.value; });
    if (!ids.length) return;
    window.open('bib_print.php?event=' + ds.getAttribute('data-event') + '&ids=' + ids.join(',') + '&download=1', '_blank', 'noopener');
  });
})();

/* Bib preview: drag the bib number (all preview bibs follow); saved with "Save position". */
(function () {
  'use strict';
  var nums = Array.prototype.slice.call(document.querySelectorAll('.bib-grid.movable [data-bib-no]'));
  var save = document.getElementById('numSave'), fx = document.getElementById('numX'), fy = document.getElementById('numY'), reset = document.getElementById('numReset');
  if (!nums.length || !save) return;
  function put(x, y) {
    x = Math.max(5, Math.min(95, x)); y = Math.max(5, Math.min(95, y));
    nums.forEach(function (n) { n.style.left = x + '%'; n.style.top = y + '%'; });
    fx.value = x.toFixed(2); fy.value = y.toFixed(2); save.disabled = false;
  }
  nums.forEach(function (n) {
    n.addEventListener('pointerdown', function (e) {
      var box = n.parentNode.getBoundingClientRect();
      n.setPointerCapture(e.pointerId); n.classList.add('dragging'); e.preventDefault();
      function move(ev) { put((ev.clientX - box.left) / box.width * 100, (ev.clientY - box.top) / box.height * 100); }
      function up() { n.classList.remove('dragging'); n.removeEventListener('pointermove', move); n.removeEventListener('pointerup', up); n.removeEventListener('pointercancel', up); }
      n.addEventListener('pointermove', move); n.addEventListener('pointerup', up); n.addEventListener('pointercancel', up);
    });
  });
  if (reset) reset.addEventListener('click', function () { put(50, 50); });
})();
