/* Runya - registration flow: live summary (step 2), payment method toggle + hold countdown (step 3) */
document.addEventListener('DOMContentLoaded', function () {
  var peso = function (n, force) {
    var dec = (force || Math.floor(n) !== n) ? 2 : 0;
    return '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: dec, maximumFractionDigits: dec });
  };
  var esc = function (s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; };

  /* ---- step 2: details & kit ---- */
  var cats = window.RUNYA_CATS, evCfg = window.RUNYA_EVENT || {}, form = document.getElementById('regForm');
  if (cats && form) {
    var $ = function (id) { return document.getElementById(id); };
    var checked = function (name) { return form.querySelector('input[name=' + name + ']:checked'); };
    var update = function () {
      var cat = checked('category_id'); if (!cat) return;
      var c = cats[cat.value]; if (!c) return;
      var res = checked('is_resident'), resident = !!(res && res.value === '1');
      var optS = form.querySelector('input[name=opt_singlet]'), optH = form.querySelector('input[name=opt_shirt]');
      var base = (resident && c.resfee !== null) ? c.resfee : c.fee;
      var singlet = c.singlet === 'included' || (c.singlet === 'optional' && optS && optS.checked);
      var shirt = c.shirt === 'included' || (c.shirt === 'optional' && optH && optH.checked);
      var sFee = (c.singlet === 'optional' && singlet) ? c.singletFee : 0;
      var hFee = (c.shirt === 'optional' && shirt) ? c.shirtFee : 0;

      // kit panel
      $('singletBox').hidden = c.singlet === 'none';
      $('singletAddon').hidden = c.singlet !== 'optional';
      $('singletSizes').hidden = !singlet;
      $('shirtBox').hidden = c.shirt === 'none';
      $('shirtAddon').hidden = c.shirt !== 'optional';
      $('shirtSizes').hidden = !shirt;
      var none = c.singlet === 'none' && c.shirt === 'none';
      $('noKitNote').hidden = !none;
      $('sizeChart').hidden = none;
      $('singletFeeText').textContent = '+' + peso(c.singletFee);
      $('shirtFeeText').textContent = '+' + peso(c.shirtFee);

      // summary
      $('sumCatName').textContent = c.title + ' entry';
      $('sumFee').textContent = peso(base);
      $('sumSingletRow').hidden = !(sFee > 0); $('sumSinglet').textContent = peso(sFee);
      $('sumShirtRow').hidden = !(hFee > 0);   $('sumShirt').textContent = peso(hFee);
      $('sumTotal').textContent = peso(base + sFee + hFee, true);
      $('sumIncl').innerHTML = c.incl.map(function (i) { return '<li><span class="ms fill" aria-hidden="true">check_circle</span> ' + esc(i) + '</li>'; }).join('');
      var kicker = $('summary').querySelector('.sum-kicker');
      if (kicker) kicker.textContent = kicker.textContent.split('•')[0] + '• ' + c.label;
    };
    form.addEventListener('change', update);
    update();
    form.addEventListener('submit', function () {
      var b = $('continueBtn'); if (b) { b.disabled = true; b.style.opacity = .7; }
    });
  }

  /* ---- step 3: payment ---- */
  var pay = document.getElementById('payForm');
  if (pay) {
    var walletBox = document.getElementById('walletBox'), cardBox = document.getElementById('cardBox');
    var payLabel = document.getElementById('payLabel'), walletLabel = document.getElementById('walletLabel');
    pay.addEventListener('change', function (e) {
      if (e.target.name !== 'method') return;
      var r = e.target, wallet = r.dataset.mobile === '1';
      if (walletBox) walletBox.hidden = !wallet; if (cardBox) cardBox.hidden = wallet;
      walletLabel.textContent = r.dataset.label + ' registered mobile number';
      payLabel.textContent = payLabel.textContent.replace(/via .*$/, 'via ' + r.dataset.label);
      pay.querySelectorAll('.pay-option').forEach(function (o) { o.classList.toggle('is-selected', o.contains(r)); });
    });
    pay.addEventListener('submit', function () {
      var b = document.getElementById('payBtn'); if (b) { b.disabled = true; b.style.opacity = .7; }
    });
  }

  var timer = document.getElementById('holdTimer');
  if (timer) {
    var left = parseInt(timer.dataset.seconds, 10) || 0, clock = document.getElementById('holdClock');
    var tick = function () {
      var m = Math.floor(left / 60), s = left % 60;
      clock.textContent = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s + ' min';
      timer.classList.toggle('is-low', left <= 60);
      if (left <= 0) {
        clearInterval(iv);
        if (window.Swal) Swal.fire({ icon: 'warning', title: 'Slot hold expired', text: 'Your 10-minute hold ended and the bib was released. Please start again.', confirmButtonText: 'Back to event' }).then(function () { window.location.href = 'event_calendar.php'; });
        else window.location.href = 'event_calendar.php';
      }
      left--;
    };
    var iv = setInterval(tick, 1000); tick();
  }
});
