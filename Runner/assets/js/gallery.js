/* Runya - gallery: category pills, search, show-more, likes, upload dialog */
document.addEventListener('DOMContentLoaded', function () {
  var cards = Array.prototype.slice.call(document.querySelectorAll('.gal-card'));
  var feature = document.getElementById('galFeature');
  var more = document.getElementById('galMore'), shownEl = document.getElementById('galShown'), empty = document.getElementById('galEmpty');
  var search = document.getElementById('galSearch'), cat = 'all', limit = 6;

  var render = function () {
    var q = search.value.trim().toLowerCase(), matches = 0, shown = 0;
    cards.forEach(function (c) {
      var ok = (cat === 'all' || c.dataset.cat === cat) && (!q || c.dataset.text.indexOf(q) !== -1);
      if (ok) matches++;
      var visible = ok && matches <= limit;
      c.hidden = !visible; if (visible) shown++;
    });
    if (feature) feature.hidden = !((cat === 'all' || feature.dataset.cat === cat) && (!q || feature.dataset.text.indexOf(q) !== -1));
    shownEl.textContent = shown;
    more.hidden = matches <= limit;
    empty.hidden = matches > 0;
  };
  document.querySelectorAll('#galPills .gpill').forEach(function (b) {
    b.addEventListener('click', function () {
      cat = b.dataset.cat; limit = 6;
      document.querySelectorAll('#galPills .gpill').forEach(function (x) { x.classList.toggle('is-active', x === b); });
      render();
    });
  });
  search.addEventListener('input', function () { limit = 6; render(); });
  more.addEventListener('click', function () { limit += 6; render(); });
  render();

  document.querySelectorAll('[data-like]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (document.body.dataset.loggedIn !== '1') { window.location.href = 'login.php?next=gallery.php'; return; }
      window.RunyaPost('ajax/toggle_like.php', { photo_id: btn.dataset.like }).then(function (res) {
        if (!res.success) { window.RunyaToast('error', 'Could not like', res.message); return; }
        btn.classList.toggle('is-liked', res.liked);
        btn.setAttribute('aria-pressed', res.liked ? 'true' : 'false');
        btn.querySelector('.ms').classList.toggle('fill', res.liked);
        var n = btn.closest('.gal-card').querySelector('[data-like-count]');
        n.textContent = res.count >= 1000 ? (Math.round(res.count / 100) / 10) + 'k' : res.count;
      });
    });
  });

  var dlg = document.getElementById('uploadDialog'), open = document.getElementById('uploadOpen'), close = document.getElementById('uploadClose');
  if (dlg && open) {
    open.addEventListener('click', function () {
      // no completed fun run yet: show an alert instead of the upload modal
      if (open.getAttribute('data-can-upload') !== '1') {
        var notYet = open.getAttribute('data-reason') === 'notyet';
        var msg = notYet ? 'You can upload race photos only after your fun run is done and moved to Completed Fun Runs.'
                         : 'Register for a fun run and finish it first. Race photos can be uploaded only for completed fun runs.';
        var ttl = notYet ? 'Not available yet' : 'No completed fun run';
        if (window.Swal) Swal.fire({ icon: 'info', title: ttl, text: msg, confirmButtonText: 'OK' });
        else alert(msg);
        return;
      }
      if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', ''); });
    close.addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });

    // three photo slots (the first is required), each up to 5MB, each with an X to clear it
    var slots = Array.prototype.slice.call(dlg.querySelectorAll('.up-slot')), hint = document.getElementById('upHint');
    var hintText = hint ? hint.textContent : '';
    var warn = function (msg) {
      if (window.Swal) Swal.fire({ icon: 'warning', title: 'Photo limit', text: msg });
      else alert(msg);
    };
    var refresh = function () {
      var n = 0;
      slots.forEach(function (s) {
        var has = s.querySelector('input').files.length > 0;
        s.querySelector('.up-clear').hidden = !has;
        s.classList.toggle('has-file', has);
        if (has) n++;
      });
      if (hint) hint.textContent = n ? n + ' of 3 photos selected' : hintText;
    };
    slots.forEach(function (s) {
      var input = s.querySelector('input'), clear = s.querySelector('.up-clear');
      input.addEventListener('change', function () {
        var f = input.files[0];
        if (f && f.size > 5 * 1024 * 1024) { input.value = ''; warn('Each photo must be 5MB or smaller.'); }
        else if (f) {
          var dup = slots.some(function (o) {
            var oi = o.querySelector('input');
            return oi !== input && oi.files.length && oi.files[0].name.toLowerCase() === f.name.toLowerCase();
          });
          if (dup) { input.value = ''; warn('"' + f.name + '" is already selected. Please choose a different photo.'); }
        }
        refresh();
      });
      clear.addEventListener('click', function () { input.value = ''; refresh(); input.focus(); });
    });
    dlg.addEventListener('close', function () { slots.forEach(function (s) { s.querySelector('input').value = ''; }); refresh(); });
  }
});