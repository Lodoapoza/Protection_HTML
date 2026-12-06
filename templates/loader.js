(function () {
  'use strict';
  var nacl = window.nacl;
  function $(id) { return document.getElementById(id); }
  function b64d(s) {
    s = String(s).replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) s += '=';
    var b = atob(s), u = new Uint8Array(b.length);
    for (var i = 0; i < b.length; i++) u[i] = b.charCodeAt(i);
    return u;
  }
  function enc(s) { return new TextEncoder().encode(s); }
  function dec(u) { return new TextDecoder().decode(u); }
  function hex(u) { var o = ''; for (var i = 0; i < u.length; i++) o += (u[i] < 16 ? '0' : '') + u[i].toString(16); return o; }
  function store(k, v) {
    try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; }
    return null;
  }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function fmt(ts) {
    var d = new Date(ts * 1000);
    return pad(d.getDate()) + '/' + pad(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
  }
  function show(title, msg, extra) {
    var h = $('pw-h'), m = $('pw-m'), x = $('pw-x'), u = $('pw-ui');
    if (u) u.className = 'on';
    if (h) h.textContent = title;
    if (m) {
      m.textContent = '';
      var parts = String(msg).split('Glocal INNOV');
      for (var i = 0; i < parts.length; i++) {
        if (parts[i]) m.appendChild(document.createTextNode(parts[i]));
        if (i < parts.length - 1) {
          var lnk = document.createElement('a');
          lnk.href = 'https://glocal-innov.com';
          lnk.target = '_blank';
          lnk.rel = 'noopener noreferrer';
          lnk.textContent = 'Glocal INNOV';
          m.appendChild(lnk);
        }
      }
    }
    if (x) { x.innerHTML = ''; if (extra) x.appendChild(extra); }
  }

  var T, P, S, C;
  try {
    T = JSON.parse($('pw-tok').textContent);
    P = b64d(T.p); S = b64d(T.s);
    if (!nacl || !nacl.sign.detached.verify(P, S, b64d(T.pk))) {
      return show('Fichier invalide', 'La signature de la licence est invalide : le fichier a été modifié ou est corrompu.');
    }
    C = JSON.parse(dec(P));
  } catch (e) {
    return show('Fichier invalide', 'Le fichier est corrompu ou incomplet. Demandez une nouvelle copie à l’éditeur.');
  }

  /* ---- clés de renouvellement (signées Ed25519, vérifiées hors-ligne) ---- */
  function checkKey(txt) {
    try {
      var p = String(txt || '').replace(/\s+/g, '').split('-');
      if (p.length < 4) return 0;
      if (p[1].toUpperCase() !== C.lic.replace(/-/g, '')) return 0;
      if (!/^\d{9,11}$/.test(p[2])) return 0;
      var sig = b64d(p.slice(3).join('-'));
      var ok = nacl.sign.detached.verify(enc('RENEW|' + C.lic + '|' + p[2]), sig, b64d(T.pk));
      return ok ? Number(p[2]) : 0;
    } catch (e) { return 0; }
  }
  function effectiveExp() {
    var e = C.exp, k = store('pw.renew.' + C.lic);
    if (k) { var r = checkKey(k); if (r > e) e = r; }
    return e;
  }

  /* ---- horloge : anti-retour en arrière ---- */
  var now = Math.floor(Date.now() / 1000), last = Number(store('pw.last.' + C.lic) || 0), rolled = false;
  if (now + 300 < last) { rolled = true; now = last; } else { store('pw.last.' + C.lic, String(now)); }

  /* ---- télémétrie : non bloquante, silencieuse hors-ligne ---- */
  function ping(ev) {
    if (!C.tm) return;
    try {
      var s = window.screen || {};
      var raw = [navigator.userAgent, navigator.language, s.width + 'x' + s.height, s.colorDepth, navigator.hardwareConcurrency, navigator.platform, new Date().getTimezoneOffset()].join('|');
      var fp = hex(nacl.hash(enc(raw))).slice(0, 16);
      var tz = ''; try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
      fetch(C.tm, { method: 'POST', mode: 'no-cors', keepalive: true, cache: 'no-store',
        body: JSON.stringify({ l: C.lic, t: C.tt, e: ev, f: fp, z: tz, c: rolled ? 1 : 0 }) }).catch(function () {});
    } catch (e) {}
  }

  /* ---- révocation à distance : verdict signé par le serveur (Ed25519), contrôle silencieux en arrière-plan ---- */
  var CSS = ''; try { var st = document.querySelector('style'); CSS = st ? st.textContent : ''; } catch (e) {}
  var DEFAULT_REV = 'Cette licence a été désactivée par l’éditeur.';
  function verdict(r) {
    try {
      if (!r || typeof r.t !== 'number') return null;
      var m = (r.r === 1 ? 'REVOKE|' + C.lic + '|' + r.t + '|' + String(r.m || '') : 'OK|' + C.lic + '|' + r.t);
      return nacl.sign.detached.verify(enc(m), b64d(r.s), b64d(T.pk)) ? r : null;
    } catch (e) { return null; }
  }
  function storedRevoke() {
    try { var r = JSON.parse(store('pw.rev.' + C.lic) || 'null'); return r && r.r === 1 ? verdict(r) : null; } catch (e) { return null; }
  }
  function revoked(v) {
    v = v || storedRevoke() || {};
    var box = document.createElement('div');
    if (C.ct) { var ct = document.createElement('p'); ct.className = 'pw-small'; ct.textContent = 'Contact : ' + C.ct; box.appendChild(ct); }
    show('Licence révoquée', v.m || DEFAULT_REV, box);
  }
  /* Remplace une page déjà affichée par l'écran « révoquée » (verdict reçu après l'ouverture). */
  function hardRevoke(v) {
    try { if (storedRevoke()) { location.reload(); return; } } catch (e) {}
    document.open();
    document.write('<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Licence</title><style>' + CSS +
      '</style></head><body><div id="pw-ui" class="on"><div class="pw-card"><h1 id="pw-h"></h1><p id="pw-m"></p><div id="pw-x"></div></div></div></body></html>');
    document.close();
    revoked(v);
  }
  var revokedNow = null;
  /* Contrôle en ligne : jamais bloquant (max 2000 ms d'attente avant affichage), avec repli HTTP->HTTPS. */
  function postCheck(url) {
    var s = window.screen || {};
    var raw = [navigator.userAgent, navigator.language, s.width + 'x' + s.height, s.colorDepth, navigator.hardwareConcurrency, navigator.platform, new Date().getTimezoneOffset()].join('|');
    var fp = hex(nacl.hash(enc(raw))).slice(0, 16);
    var tz = ''; try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
    return fetch(url, {
      method: 'POST',
      cache: 'no-store',
      body: JSON.stringify({ l: C.lic, t: C.tt, e: 'open', f: fp, z: tz, c: rolled ? 1 : 0 })
    }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    });
  }
  function remoteCheck(onRevoked, onSettled) {
    var done = function () { if (onSettled) { var f = onSettled; onSettled = null; f(); } };
    if (!C.tm || typeof fetch !== 'function') { done(); return; }
    try {
      postCheck(C.tm).catch(function () {
        if (/^http:\/\//i.test(C.tm)) {
          return postCheck(C.tm.replace(/^http:\/\//i, 'https://'));
        }
        throw new Error('net');
      }).then(function (j) {
        var v = verdict(j), cur = storedRevoke();
        if (v && v.r === 1) { store('pw.rev.' + C.lic, JSON.stringify(v)); revokedNow = v; onRevoked(v); }
        else if (v && v.r === 0 && cur && v.t > cur.t) { store('pw.rev.' + C.lic, ''); if (onRevoked.reinstated) onRevoked.reinstated(); }
        done();
      }).catch(function () { done(); });
    } catch (e) { done(); }
  }

  function blocked(exp) {
    ping('blocked');
    var box = document.createElement('div');
    var info = document.createElement('p');
    info.className = 'pw-small';
    info.textContent = 'Licence ' + C.lic + ' — ' + C.cli + ' — expirée le ' + fmt(exp) + (rolled ? ' (horloge système incohérente détectée)' : '');
    box.appendChild(info);
    var inp = document.createElement('input');
    inp.type = 'text'; inp.placeholder = 'Clé de renouvellement'; inp.autocomplete = 'off'; inp.spellcheck = false;
    var btn = document.createElement('button');
    btn.textContent = 'Activer';
    var err = document.createElement('p');
    err.className = 'pw-err';
    btn.onclick = function () {
      var v = checkKey(inp.value);
      if (v && v > now) {
        store('pw.renew.' + C.lic, inp.value.replace(/\s+/g, ''));
        ping('renew');
        location.reload();
      } else {
        err.textContent = v ? 'Cette clé est elle-même expirée.' : 'Clé invalide pour cette licence.';
      }
    };
    box.appendChild(inp); box.appendChild(btn); box.appendChild(err);
    if (C.ct) {
      var ct = document.createElement('p');
      ct.className = 'pw-small';
      ct.textContent = 'Contact : ' + C.ct;
      box.appendChild(ct);
    }
    show('Licence expirée', C.blk || 'Votre licence a expiré.\nVeuillez contacter Glocal INNOV pour obtenir une clé de renouvellement.', box);
  }

  var unlocked = false;
  function unlock() {
    if (unlocked || revokedNow) return;
    unlocked = true;
    try {
      var mask = nacl.hash(new Uint8Array(Array.prototype.concat.call([].slice.call(P), [].slice.call(S)))).subarray(0, 32);
      var wk = b64d(T.k), key = new Uint8Array(32);
      for (var i = 0; i < 32; i++) key[i] = wk[i] ^ mask[i];
      var box = b64d($('pw-data').textContent.trim());
      var plain = nacl.secretbox.open(box.subarray(24), box.subarray(0, 24), key);
      if (!plain) return show('Fichier invalide', 'Échec de l’intégrité : le fichier a été altéré.');
      if (typeof DecompressionStream === 'undefined') return show('Navigateur trop ancien', 'Utilisez une version récente de Chrome, Edge, Firefox ou Safari.');
      var stream = new Blob([plain]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
      new Response(stream).text().then(function (html) {
        if (revokedNow) return;
        if (!html || !html.trim()) return show('Fichier invalide', 'Le contenu déchiffré est vide.');
        document.open(); document.write(html); document.close();
      }, function () { show('Fichier invalide', 'Décompression impossible.'); });
    } catch (e) {
      show('Erreur', 'Impossible d’ouvrir ce fichier (' + (e && e.message ? e.message : 'erreur') + ').');
    }
  }

  var exp = effectiveExp();
  var late = function (v) { if (unlocked) hardRevoke(v); else revoked(v); };
  if (storedRevoke()) {
    revoked();
    ping('blocked');
    remoteCheck(function () {}); // un rétablissement éventuel est lu en silence
    var chk = setInterval(function () { if (!storedRevoke()) { clearInterval(chk); location.reload(); } }, 1500);
  } else if (now > exp) {
    blocked(exp);
  } else if (!C.tm) {
    unlock();
  } else {
    // Attend au plus 2000 ms la réponse du serveur avant d'afficher (évite que document.open() annule fetch sur connexion froide, sans jamais bloquer hors-ligne).
    var tOut = setTimeout(unlock, 2000);
    remoteCheck(late, function () { clearTimeout(tOut); unlock(); });
  }
})();
