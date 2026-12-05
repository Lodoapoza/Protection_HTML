(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  /* ---- PWA : service worker + barre hors-ligne ---- */
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () { navigator.serviceWorker.register('sw.js').catch(function () {}); });
  }
  var bar = $('#offline-bar');
  function net() { if (bar) bar.hidden = navigator.onLine; }
  window.addEventListener('online', net); window.addEventListener('offline', net); net();

  /* ---- verrouillage automatique après inactivité ---- */
  var lf = $('form[action="logout.php"]'), limit = Number(document.body.getAttribute('data-idle')) * 1000;
  if (lf && limit) {
    var last = Date.now(), locked = false;
    var touch = function () { if (!locked) last = Date.now(); };
    ['pointerdown', 'pointermove', 'keydown', 'scroll', 'touchstart', 'wheel'].forEach(function (ev) {
      window.addEventListener(ev, touch, { passive: true, capture: true });
    });
    var lock = function () {
      if (locked) return; locked = true;
      document.documentElement.style.visibility = 'hidden';
      var go = function () { location.replace('login.php?idle=1'); };
      try {
        fetch('logout.php', { method: 'POST', body: new FormData(lf), credentials: 'same-origin', keepalive: true }).then(go, go);
        setTimeout(go, 2500);
      } catch (e) { go(); }
    };
    var tick = function () { if (Date.now() - last >= limit) lock(); };
    setInterval(tick, 1000);
    document.addEventListener('visibilitychange', tick);
    window.addEventListener('pageshow', function (e) { if (e.persisted) tick(); });
  }

  /* ---- chronomètre de verrouillage IP ---- */
  var lockEl = $('#lock-timer'), lockClock = $('#lock-clock');
  if (lockEl && lockClock) {
    var leftSec = Number(lockEl.getAttribute('data-lock-left')) || 0;
    var fmtLock = function (s) {
      var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
      return (h > 0 ? pad(h) + ':' : '') + pad(m) + ':' + pad(sec);
    };
    var lockTick = setInterval(function () {
      leftSec = Math.max(0, leftSec - 1);
      lockClock.textContent = fmtLock(leftSec);
      if (leftSec <= 0) {
        clearInterval(lockTick);
        lockEl.className = 'flash warn';
        lockEl.textContent = 'Délai d’attente écoulé. Vous pouvez réessayer.';
        $$('body.auth input[disabled], body.auth button[disabled]').forEach(function (el) { el.disabled = false; });
      }
    }, 1000);
  }

  /* ---- thème clair / sombre ---- */
  var tt = $('#theme-toggle');
  function isDark() {
    var t = document.documentElement.getAttribute('data-theme');
    return t ? t === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
  }
  function paint() { var u = tt && $('use', tt); if (u) u.setAttribute('href', isDark() ? '#i-sun' : '#i-moon'); }
  if (tt) {
    paint();
    tt.addEventListener('click', function () {
      var n = isDark() ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', n);
      try { localStorage.setItem('pw.theme', n); } catch (e) {}
      paint();
    });
  }

  /* ---- raccourcis de durée (+1 mois / +6 mois / +1 an) ---- */
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function toInput(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()); }
  function addMonths(base, m) {
    var d = new Date(base.getTime()), day = d.getDate();
    d.setDate(1); d.setMonth(d.getMonth() + m);
    var last = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate();
    d.setDate(Math.min(day, last));
    return d;
  }
  var expiryPill = $('#expiry-pill');
  function syncExpiryPill(input) {
    if (!expiryPill || !input || !input.value) return;
    var dt = new Date(input.value);
    if (isNaN(dt.getTime())) return;
    var days = Math.ceil((dt.getTime() - Date.now()) / 86400000);
    expiryPill.textContent = days > 0 ? ('dans ' + days + ' j') : (days === 0 ? 'aujourd’hui' : 'expirée');
  }
  $$('.chip[data-months]').forEach(function (b) {
    b.addEventListener('click', function () {
      var input = $(b.getAttribute('data-target') || '#expiry');
      if (!input) return;
      var base = new Date();
      var cur = input.value ? new Date(input.value) : null;
      if (input.id === 'new_exp') {
        var sel = $('#lic-select');
        var opt = sel && sel.selectedOptions[0];
        var ex = opt && opt.getAttribute('data-exp') ? new Date(opt.getAttribute('data-exp')) : null;
        if (ex && ex > base) base = ex;
      } else if (cur && cur > base && b.hasAttribute('data-chain')) { base = cur; }
      input.value = toInput(addMonths(base, Number(b.getAttribute('data-months'))));
      $$('.chip', b.parentElement).forEach(function (c) { c.classList.remove('active'); });
      b.classList.add('active');
      if (input.id === 'expiry') syncExpiryPill(input);
    });
  });
  var expiry = $('#expiry');
  if (expiry) {
    if (!expiry.value) expiry.value = toInput(addMonths(new Date(), 12));
    syncExpiryPill(expiry);
    expiry.addEventListener('input', function () {
      $$('.chip').forEach(function (c) { c.classList.remove('active'); });
      syncExpiryPill(expiry);
    });
  }
  var sel = $('#lic-select'), newExp = $('#new_exp');
  if (sel && newExp) {
    sel.addEventListener('change', function () {
      var o = sel.selectedOptions[0], ex = o && o.getAttribute('data-exp');
      if (ex) { var base = new Date(ex); if (base < new Date()) base = new Date(); newExp.value = toInput(addMonths(base, 12)); }
    });
    if (!newExp.value) newExp.value = toInput(addMonths(new Date(), 12));
  }

  /* ---- générateur d'ID de licence ---- */
  var gid = $('#btn-genid');
  if (gid) gid.addEventListener('click', function () {
    var a = new Uint8Array(4); crypto.getRandomValues(a);
    var h = Array.prototype.map.call(a, function (x) { return (x < 16 ? '0' : '') + x.toString(16); }).join('').toUpperCase();
    $('#lic_id').value = 'LIC-' + new Date().getFullYear() + '-' + h.slice(0, 4) + '-' + h.slice(4);
  });

  /* ---- filtre instantané du registre ---- */
  var regFilter = $('#reg-filter'), regTable = $('#reg-table');
  if (regFilter && regTable) {
    regFilter.addEventListener('input', function () {
      var q = regFilter.value.trim().toLowerCase();
      $$('tbody tr', regTable).forEach(function (tr) {
        tr.hidden = q !== '' && tr.textContent.toLowerCase().indexOf(q) === -1;
      });
    });
  }

  /* ---- sélection de fichier (zones de dépôt) ---- */
  $$('.drop').forEach(function (drop) {
    var input = $('input[type=file]', drop), label = $('#file-name', drop) || $('span.muted', drop);
    if (!input || !label) return;
    function show(f) { if (f) { label.textContent = f.name + ' — ' + (f.size / 1048576).toFixed(2) + ' Mo'; drop.classList.add('has-file'); } }
    input.addEventListener('change', function () { show(input.files[0]); });
    ['dragover', 'dragenter'].forEach(function (e) { drop.addEventListener(e, function () { drop.classList.add('over'); }); });
    ['dragleave', 'drop'].forEach(function (e) { drop.addEventListener(e, function () { drop.classList.remove('over'); }); });
  });

  /* ---- génération : fetch + téléchargement du blob ---- */
  var form = $('#gen-form'), status = $('#gen-status'), btn = $('#btn-gen');
  function say(kind, nodes) {
    status.hidden = false; status.className = 'flash ' + kind; status.textContent = '';
    (Array.isArray(nodes) ? nodes : [nodes]).forEach(function (n) { status.appendChild(typeof n === 'string' ? document.createTextNode(n) : n); });
    status.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
  if (form) form.addEventListener('submit', function (ev) {
    if (!window.fetch || !window.FormData) return;
    ev.preventDefault();
    if (!form.reportValidity()) return;
    btn.classList.add('loading'); btn.disabled = true; var label = btn.textContent; btn.textContent = 'Génération en cours…';
    say('warn', 'Fusion du projet, tatouage et chiffrement en cours…');
    fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin' }).then(function (res) {
      if (!res.ok) {
        return res.json().catch(function () { return { error: 'Erreur serveur (' + res.status + ').' }; }).then(function (j) { throw new Error(j.error || 'Erreur'); });
      }
      var raw = res.headers.get('X-PW-Info') || '';
      var info = {};
      try { info = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(raw), function (c) { return c.charCodeAt(0); }))); } catch (e) {}
      return res.blob().then(function (blob) {
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob); a.download = info.filename || 'protege.html';
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
        var out = ['Fichier généré et enregistré dans le registre.\nLicence : ' + (info.lic || '?') + ' · ' + (blob.size / 1024).toFixed(0) + ' Ko'];
        if (info.warnings && info.warnings.length) {
          var ul = document.createElement('ul');
          info.warnings.forEach(function (w) { var li = document.createElement('li'); li.textContent = w; ul.appendChild(li); });
          out.push(ul);
        }
        say(info.warnings && info.warnings.length ? 'warn' : 'ok', out);
        var lic = $('#lic_id'); if (lic) lic.value = '';
      });
    }).catch(function (e) {
      say('err', e.message || 'Échec de la génération.');
    }).then(function () { btn.classList.remove('loading'); btn.disabled = false; btn.textContent = label; });
  });

  /* ---- copier ---- */
  $$('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = $(b.getAttribute('data-copy')); if (!t) return;
      var done = function () { var o = b.textContent; b.textContent = 'Copié ✔'; setTimeout(function () { b.textContent = o; }, 1800); };
      if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(t.value).then(done, function () { t.select(); document.execCommand('copy'); done(); });
      else { t.select(); document.execCommand('copy'); done(); }
    });
  });

  /* ---- contrôle d'exposition des fichiers sensibles ---- */
  var ex = $('#btn-exposure');
  if (ex) ex.addEventListener('click', function () {
    var out = $('#exposure-out'); out.textContent = '';
    ex.getAttribute('data-paths').split(',').forEach(function (p) {
      var li = document.createElement('li'); li.textContent = p + ' … '; out.appendChild(li);
      fetch(p, { cache: 'no-store', credentials: 'omit' }).then(function (r) {
        return (r.status === 200 ? r.text() : Promise.resolve(null)).then(function (body) {
          if (r.status === 200 && body !== null && body.length > 0) { li.textContent += '✘ EXPOSÉ (contenu lisible) — déplacez DATA_DIR hors de public_html'; li.className = 'bad'; li.style.color = 'var(--bad)'; }
          else li.textContent += '✔ protégé (HTTP ' + r.status + (r.status === 200 ? ', réponse vide' : '') + ')';
        });
      }).catch(function () { li.textContent += '? contrôle impossible'; });
    });
  });
})();
