/* Runya - log a run: live gun time + pace */
document.addEventListener('DOMContentLoaded', function () {
  var start = document.getElementById('startTime'), finish = document.getElementById('finishTime'), dist = document.getElementById('distance');
  var gun = document.getElementById('gunTime'), pace = document.getElementById('avgPace'), note = document.getElementById('gunNote');
  if (!start) return;
  var msg = document.createElement('small');
  msg.style.cssText = 'display:none;color:#b91c1c;font-weight:600;margin-top:6px';
  msg.setAttribute('role', 'alert');
  finish.closest('.f').appendChild(msg);
  var toSec = function (t) { var p = (t || '').split(':'); if (p.length < 2) return null; return (+p[0]) * 3600 + (+p[1]) * 60 + (+(p[2] || 0)); };
  var pad = function (n) { return (n < 10 ? '0' : '') + n; };
  var calc = function () {
    var s = toSec(start.value), f = toSec(finish.value), km = parseFloat(dist.value);
    finish.setCustomValidity('');
    if (msg) { msg.textContent = ''; msg.style.display = 'none'; }
    finish.closest('.f').classList.remove('bad');
    if (s === null || f === null) { gun.textContent = '--:--:--'; return; }
    var d = f - s;
    var err = f < s ? 'Finish time cannot be before the start time.' : (d < 60 ? 'Finish time must be at least 1 minute after the start time.' : '');
    if (err) {
      finish.setCustomValidity(err);
      finish.closest('.f').classList.add('bad');
      if (msg) { msg.textContent = err; msg.style.display = 'block'; }
      gun.textContent = '--:--:--'; note.textContent = 'Finish − start'; pace.innerHTML = '—';
      return;
    }
    gun.textContent = pad(Math.floor(d / 3600)) + ':' + pad(Math.floor(d % 3600 / 60)) + ':' + pad(d % 60);
    note.textContent = 'Finish − start';
    if (km > 0 && d > 0) { var p = Math.round(d / km); pace.innerHTML = Math.floor(p / 60) + ':' + pad(p % 60) + '<i> min/km</i>'; }
    else pace.innerHTML = '—';
  };
  [start, finish, dist].forEach(function (el) { el.addEventListener('input', calc); el.addEventListener('change', calc); });
  calc();

  document.getElementById('logForm').addEventListener('submit', function (ev) {
    calc();
    if (!finish.checkValidity()) { ev.preventDefault(); finish.reportValidity(); return; }
    var b = document.getElementById('saveBtn'); b.disabled = true; b.style.opacity = .7;
  });
});