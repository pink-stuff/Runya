/* Runya auth pages: login + sign-up.  Keeps the NotificationCenter (observer) pattern for login events. */
var NotificationCenter = (function () {
  var subscribers = {};
  function subscribe(eventName, callback) {
    if (!subscribers[eventName]) subscribers[eventName] = [];
    subscribers[eventName].push(callback);
  }
  function publish(eventName, payload) {
    (subscribers[eventName] || []).forEach(function (cb) { cb(payload); });
  }
  return { subscribe: subscribe, publish: publish };
})();

function handleLoginAuditLog(data) {
  console.log('Handler 1 (audit log): ' + data.fullName + ' (' + data.email + ') logged in at ' + data.loginTime);
}
function handleRoleWelcome(data) {
  console.log('Handler 2 (role greeting): Welcome, ' + (data.role === 'admin' ? 'Administrator' : 'Runner') + ' ' + data.name + '!');
  if (data.role === 'admin') document.body.classList.add('is-admin-session');
}
function handleSessionTracker(data) {
  console.log('Handler 3 (session tracker): user_id ' + data.userId + ' session started ' + data.loginTime);
  try { sessionStorage.setItem('lastLoginEmail', data.email); sessionStorage.setItem('lastLoginAt', data.loginTime); } catch (e) {}
}
function registerLoginEventHandlers() {
  NotificationCenter.subscribe('login:success', handleLoginAuditLog);
  NotificationCenter.subscribe('login:success', handleRoleWelcome);
  NotificationCenter.subscribe('login:success', handleSessionTracker);
  NotificationCenter.subscribe('login:success', function (data) {
    console.log('Lambda handler: New login detected! ' + data.fullName + ' just signed in.');
  });
}

document.addEventListener('DOMContentLoaded', function () {
  registerLoginEventHandlers();
  initPasswordToggles();
  initLoginPage();
  initRegisterPage();
});

function initPasswordToggles() {
  [['togglePassword', 'password'], ['togglePassword1', 'password'], ['togglePassword2', 'confirm_password']].forEach(function (pair) {
    var btn = document.getElementById(pair[0]);
    var input = document.getElementById(pair[1]);
    if (!btn || !input) return;
    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
      var ic = btn.querySelector('.ms');
      if (ic) ic.textContent = show ? 'visibility_off' : 'visibility';
    });
  });
}

function postForm(url, formData) {
  return fetch(url, { method: 'POST', body: formData })
    .then(function (res) { return res.json(); })
    .catch(function () { return { success: false, message: 'Network error. Please try again.' }; });
}

function setBusy(btn, busy) {
  btn.disabled = busy;
  btn.classList.toggle('loading', busy);
}

/* ---------------- LOGIN ---------------- */
function initLoginPage() {
  var form = document.getElementById('loginForm');
  if (!form) return;

  var emailInput = document.getElementById('email');
  var passwordInput = document.getElementById('password');
  var loginBtn = document.getElementById('loginBtn');
  var notifyArea = document.getElementById('notifyArea');

  /* ---- account type (Runner / Event Organizer), same picker as sign-up ---- */
  var picker = document.getElementById('rolePicker'), chosen = document.getElementById('roleChosen'),
      chosenLabel = document.getElementById('roleChosenLabel'), loginBody = document.getElementById('loginBody'),
      loginSub = document.getElementById('loginSub'), stage = document.querySelector('.auth-stage');
  var role = '';
  var roleInfo = {
    user:      { name: 'Runner',          sub: 'Enter your credentials to access your athlete dashboard.', process: 'login_process.php',              google: 'google_login.php' },
    organizer: { name: 'Event Organizer', sub: 'Use the account you registered as an event organizer.',    process: '../Organizer/login_process.php', google: '../Organizer/google_login.php' }
  };
  function chooseRole(r) {
    role = r;
    chosenLabel.textContent = roleInfo[r].name;
    loginSub.textContent = roleInfo[r].sub;
    picker.hidden = true; chosen.hidden = false; loginBody.hidden = false;
    notifyArea.innerHTML = '';
    setTimeout(function () { emailInput.focus(); }, 30);
  }
  picker.querySelectorAll('.role-card').forEach(function (c) {
    c.addEventListener('click', function () { chooseRole(c.getAttribute('data-role')); });
  });
  document.getElementById('roleChange').addEventListener('click', function () {
    role = ''; picker.hidden = false; chosen.hidden = true; loginBody.hidden = true;
    loginSub.textContent = "First, tell us how you'll use Runya.";
  });
  if (stage && /^(organizer|user)$/.test(stage.getAttribute('data-preset-role') || '')) chooseRole(stage.getAttribute('data-preset-role'));

  function note(kind, text) {
    notifyArea.innerHTML = '';
    var d = document.createElement('div');
    d.className = 'notify-msg ' + kind;
    d.textContent = text;
    notifyArea.appendChild(d);
  }
  function shake() {
    form.classList.add('shake');
    setTimeout(function () { form.classList.remove('shake'); }, 300);
  }

  function handleLoginResult(data) {
    setBusy(loginBtn, false);
    if (data.success) {
      var name = (data.user && data.user.first_name) || 'there';
      note('success', 'Welcome back, ' + name + '! Redirecting…');
      NotificationCenter.publish('login:success', {
        name: name,
        fullName: name + ' ' + ((data.user && data.user.last_name) || ''),
        email: (data.user && data.user.email) || emailInput.value.trim(),
        role: (data.user && data.user.role) || 'user',
        userId: (data.user && data.user.user_id) || null,
        loginTime: new Date().toISOString()
      });
      /* go straight to the next page; its footer shows the "Welcome back" popup (session flag set by login_process.php) */
      window.location.replace(data.redirect || 'index.php');
    } else {
      var reason = data.message || 'Invalid username/email or password.';
      note('error', reason);
      if (data.unverified && data.resend_url) {
        var a = document.createElement('a');
        a.href = data.resend_url;
        a.className = 'link-pink';
        a.textContent = ' Resend the link';
        notifyArea.firstChild.appendChild(a);
      }
      if (data.link_url) {
        var b = document.createElement('a');
        b.href = data.link_url;
        b.className = 'link-pink';
        b.textContent = data.link_text || ' Continue';
        notifyArea.firstChild.appendChild(b);
      }
      NotificationCenter.publish('login:failed', { reason: reason });
      shake();
    }
  }

  function handleLogin() {
    var login = emailInput.value.trim();
    var password = passwordInput.value;
    NotificationCenter.publish('login:attempt', { email: login });
    if (!login || !password) {
      var why = 'Username/email and password are both required.';
      note('error', why);
      NotificationCenter.publish('login:failed', { reason: why });
      shake();
      return;
    }
    setBusy(loginBtn, true);
    var fd = new FormData(form);
    fd.set('email', login);
    fd.set('password', password);
    postForm(roleInfo[role || 'user'].process, fd).then(handleLoginResult);
  }

  form.addEventListener('submit', function (e) { e.preventDefault(); handleLogin(); });

  var forgot = document.getElementById('forgotLink');
  if (forgot) forgot.addEventListener('click', function (e) {
    e.preventDefault();
    if (!window.Swal) return;
    var typed = emailInput.value.trim();
    Swal.fire({
      icon: 'info', title: 'Forgot password?', text: 'Enter your account email and we will send you a link to set a new password.',
      input: 'email', inputValue: typed.indexOf('@') > -1 ? typed : '', inputPlaceholder: 'you@example.com',
      confirmButtonText: 'Send link', showCancelButton: true, cancelButtonText: 'Cancel', reverseButtons: false,
      inputValidator: function (v) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((v || '').trim()) ? null : 'Please enter a valid email address.'; },
      showLoaderOnConfirm: true,
      preConfirm: function (v) { return window.RunyaPost('forgot_password.php', { email: v.trim() }); }
    }).then(function (r) {
      if (!r.isConfirmed || !r.value) return;
      Swal.fire({ icon: r.value.success ? 'success' : 'error', title: r.value.success ? 'Check your email' : 'Could not send', text: r.value.message });
    });
  });
  var google = document.getElementById('googleBtn');
  if (google) google.addEventListener('click', function () {
    var nextEl = form.querySelector('[name="next"]');
    var next = nextEl ? nextEl.value : '';
    var base = roleInfo[role || 'user'].google;
    window.location.href = base + (next && role !== 'organizer' ? '?next=' + encodeURIComponent(next) : '');
  });
}

/* ---------------- SIGN UP ---------------- */
function initRegisterPage() {
  var form = document.getElementById('registerForm');
  if (!form) return;

  var registerBtn = document.getElementById('registerBtn');
  var notifyArea = document.getElementById('notifyArea');
  var formBanner = document.getElementById('formBanner');
  var pw = document.getElementById('password');
  var confirmPw = document.getElementById('confirm_password');
  var confirmHint = document.getElementById('hint_confirm_password');
  var reqList = document.getElementById('passwordRequirements');
  var terms = document.getElementById('terms');

  var rules = {
    length: function (v) { return v.length >= 8; },
    number: function (v) { return /[0-9]/.test(v); },
    upper: function (v) { return /[A-Z]/.test(v); },
    lower: function (v) { return /[a-z]/.test(v); }
  };
  function allRules(v) { return Object.keys(rules).every(function (k) { return rules[k](v); }); }

  function refreshRequirements() {
    var v = pw.value;
    Object.keys(rules).forEach(function (k) {
      var li = reqList.querySelector('[data-rule="' + k + '"]');
      if (li) li.classList.toggle('met', rules[k](v));
    });
    var ok = allRules(v);
    if (!ok && !confirmPw.disabled) confirmPw.value = '';
    confirmPw.disabled = !ok;
    confirmHint.classList.toggle('show', !ok);
  }
  pw.addEventListener('input', refreshRequirements);
  refreshRequirements();

  function val(id) { var el = document.getElementById(id); return el ? el.value.trim() : ''; }
  var validators = {
    first_name: function () { return !!val('first_name'); },
    last_name: function () { return !!val('last_name'); },
    email: function () { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val('email')); },
    password: function () { return allRules(pw.value); },
    confirm_password: function () { return allRules(pw.value) && pw.value === confirmPw.value; }
  };

  function fieldOf(name) { var i = form.querySelector('[name="' + name + '"]'); return i ? i.closest('.field') : null; }
  function setError(name, msg) {
    var f = fieldOf(name); if (!f) return;
    f.classList.add('invalid');
    var el = document.getElementById('err_' + name);
    if (el && msg) el.textContent = msg;
  }
  function clearError(name) { var f = fieldOf(name); if (f) f.classList.remove('invalid'); }
  function check(name) {
    var ok = validators[name]();
    if (ok) clearError(name); else setError(name);
    return ok;
  }
  Object.keys(validators).forEach(function (name) {
    var input = form.querySelector('[name="' + name + '"]');
    if (!input) return;
    ['input', 'change'].forEach(function (evt) {
      input.addEventListener(evt, function () {
        var f = fieldOf(name);
        if (f && f.classList.contains('invalid')) check(name);
      });
    });
  });
  pw.addEventListener('input', function () {
    var f = fieldOf('confirm_password');
    if (f && f.classList.contains('invalid')) check('confirm_password');
  });
  terms.addEventListener('change', function () {
    if (terms.checked) { formBanner.classList.remove('show'); formBanner.textContent = ''; }
  });

  function note(kind, text) {
    notifyArea.innerHTML = '';
    var d = document.createElement('div');
    d.className = 'notify-msg ' + kind;
    d.textContent = text;
    notifyArea.appendChild(d);
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    notifyArea.innerHTML = '';
    formBanner.classList.remove('show');
    var ok = true, firstBad = null;
    Object.keys(validators).forEach(function (n) {
      if (!check(n)) { ok = false; if (!firstBad) firstBad = n; }
    });
    if (!ok) {
      var el = form.querySelector('[name="' + firstBad + '"]');
      if (el && !el.disabled) el.focus();
      return;
    }
    if (!terms.checked) {
      formBanner.textContent = 'Please agree to the Terms & Conditions to continue.';
      formBanner.classList.add('show');
      return;
    }

    setBusy(registerBtn, true);
    var fd = new FormData(form);
    fd.set('terms', 'on');
    postForm('register_process.php', fd).then(function (data) {
      setBusy(registerBtn, false);
      if (data.success) {
        note('success', 'Almost done! Check your email to confirm your account…');
        var go = function () { window.location.href = data.redirect || 'check_email.php'; };
        if (window.Swal) Swal.fire({ icon: 'success', title: 'Check your email', text: 'We sent a confirmation link to your email address. Open it to activate your account.', timer: 2400, showConfirmButton: false, timerProgressBar: true }).then(go);
        else setTimeout(go, 900);
        return;
      }
      if (data.errors) Object.keys(data.errors).forEach(function (k) { setError(k, data.errors[k]); });
      formBanner.textContent = data.message || 'Something went wrong. Please try again.';
      formBanner.classList.add('show');
    });
  });
}