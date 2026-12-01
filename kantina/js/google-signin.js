/*
 * "Sign in with Google" for signin.html and signup.html.
 *
 * Needs, on the page:
 *   <div class="google-area" id="google-area" hidden></div>   (stays hidden if Google isn't set up)
 *   js/api.js loaded first
 *
 * Steps:
 *   1. GET /auth/google → is it turned on? which Client ID?
 *   2. Load Google's script and draw Google's button.
 *   3. Google gives us an ID token (response.credential) → POST /auth/google.
 *   4. Signed in → go on. New to Kantina → ask for the student ID once, then POST again.
 */
(function () {
  var area = document.getElementById('google-area');
  if (!area) return;

  var credential = null;   // Google's ID token, kept for the "student ID" step

  area.innerHTML =
    '<div class="or-divider"><span>or</span></div>' +
    '<div class="google-btn" id="google-btn"></div>' +
    '<p class="signin-error" id="google-error" role="alert" hidden></p>' +
    '<form class="google-finish" id="google-finish" novalidate hidden>' +
    '  <p class="google-finish-title">Almost done, <span id="google-name"></span>!</p>' +
    '  <p class="field-hint" id="google-email"></p>' +
    '  <div class="field">' +
    '    <label for="g-id">Student ID</label>' +
    '    <input id="g-id" type="text" placeholder="e.g. 24101234" inputmode="numeric" required>' +
    '    <p class="field-error" data-gerror="student_id"></p>' +
    '  </div>' +
    '  <div class="field">' +
    '    <label for="g-program">Program <span class="field-optional">(optional)</span></label>' +
    '    <input id="g-program" type="text" placeholder="e.g. BS IT" maxlength="60">' +
    '    <p class="field-error" data-gerror="program"></p>' +
    '  </div>' +
    '  <div class="signin-actions"><button class="btn btn-primary" type="submit" id="g-finish-btn">Finish and sign in</button></div>' +
    '</form>';

  var errorEl = document.getElementById('google-error');

  // Student ID box: digits only, at most 8 (same as the Create account page).
  area.addEventListener('input', function (e) {
    if (e.target.id !== 'g-id') return;
    var digits = e.target.value.replace(/\D/g, '').slice(0, 8);
    if (digits !== e.target.value) e.target.value = digits;
  });
  var finishForm = document.getElementById('google-finish');
  var finishBtn = document.getElementById('g-finish-btn');

  function showError(message) {
    errorEl.textContent = message || '';
    errorEl.hidden = !message;
  }

  function showFieldErrors(errors) {
    area.querySelectorAll('[data-gerror]').forEach(function (el) {
      el.textContent = (errors && errors[el.dataset.gerror]) || '';
    });
  }

  function signedIn(res) {
    Auth.save(res.token, res.user);
    location.replace(Auth.nextUrl('home.html'));
  }

  /** Google calls this after the student picks their Google account. */
  function onGoogleCredential(response) {
    credential = response.credential;
    showError('');
    Api.post('/auth/google', { credential: credential })
      .then(function (res) {
        if (res.token) return signedIn(res);
        if (res.needs_student_id) {
          // First time with Google: ask for the student ID (Google doesn't know it).
          document.getElementById('google-name').textContent = (res.profile.name || '').split(' ')[0] || 'there';
          document.getElementById('google-email').textContent = 'Signing up with ' + res.profile.email;
          finishForm.hidden = false;
          document.getElementById('g-id').focus();
        }
      })
      .catch(function (err) { showError(err.message); });
  }

  finishForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var studentId = document.getElementById('g-id').value.trim();
    var program = document.getElementById('g-program').value.trim();
    if (!/^\d{8}$/.test(studentId)) {
      showFieldErrors({ student_id: 'Your student ID is 8 digits, e.g. 24101234.' });
      return;
    }
    showFieldErrors(null);
    showError('');
    var body = { credential: credential, student_id: studentId };
    if (program) body.program = program;
    finishBtn.disabled = true;
    Api.post('/auth/google', body)
      .then(signedIn)
      .catch(function (err) {
        showFieldErrors(err.fields);
        if (!Object.keys(err.fields || {}).length) showError(err.message);
        // Google's token lasts about an hour; if it ran out, pick the account again.
        if (err.code === 'invalid_google_token') finishForm.hidden = true;
        finishBtn.disabled = false;
      });
  });

  function loadGoogleScript(callback) {
    var s = document.createElement('script');
    s.src = 'https://accounts.google.com/gsi/client';
    s.async = true;
    s.onload = callback;
    s.onerror = function () { showError("Couldn't load Google sign-in. Check your connection."); };
    document.head.appendChild(s);
  }

  // 1. Ask our API whether Google sign-in is set up. If not, the area stays hidden.
  Api.get('/auth/google').then(function (cfg) {
    if (!cfg.enabled) return;
    area.hidden = false;
    loadGoogleScript(function () {
      google.accounts.id.initialize({
        client_id: cfg.client_id,
        callback: onGoogleCredential,
        hd: cfg.allowed_domain || undefined   // hint: show only school accounts in Google's list
      });
      var btn = document.getElementById('google-btn');
      google.accounts.id.renderButton(btn, {
        theme: 'outline', size: 'large', shape: 'pill', text: 'continue_with',
        width: Math.min(360, btn.clientWidth || 320)
      });
    });
  }).catch(function () { /* the normal form still works */ });
})();
