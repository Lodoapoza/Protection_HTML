// Test navigateur : ouvre les fichiers protégés en file:// avec Chromium (Playwright).
// Usage : node tests/browser.test.js /tmp/pwout
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
const meta = JSON.parse(fs.readFileSync(dir + '/meta.json', 'utf8'));
let fails = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) fails++; };
const sleep = (ms) => new Promise(r => setTimeout(r, ms));

(async () => {
  const browser = await chromium.launch();
  const open = async (name, opts = {}) => {
    const ctx = opts.ctx || await browser.newContext();
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(String(e)));
    await page.goto('file://' + dir + '/' + name + '.html');
    return { page, ctx, errors };
  };

  // 1. fichier valide : déchiffre et rend le projet complet
  {
    const { page, errors } = await open('valid');
    await page.waitForSelector('#hello', { timeout: 8000 });
    ok((await page.textContent('#hello')).replace(/[​‌]/g, '') === 'Bonjour depuis le projet protégé', 'valide : contenu déchiffré affiché');
    ok(await page.evaluate(() => document.getElementById('hello').dataset.js) === 'ok', 'valide : JS différé exécuté après le DOM');
    ok(await page.evaluate(() => window.inlineRan === true), 'valide : script inline exécuté');
    ok(await page.evaluate(() => getComputedStyle(document.getElementById('hello')).color) === 'rgb(1, 2, 3)', 'valide : CSS (avec @import) appliqué');
    ok(await page.evaluate(() => getComputedStyle(document.body).backgroundColor) === 'rgb(10, 20, 30)', 'valide : CSS importé appliqué');
    ok(await page.evaluate(() => document.getElementById('logo').naturalWidth) === 40, 'valide : image PNG inlinée chargée');
    ok(await page.evaluate(() => /^data:image\/png;base64,/.test(document.getElementById('logo').src)), 'valide : image en data URI');
    ok(await page.evaluate(() => /^url\("?data:image\/png/.test(getComputedStyle(document.getElementById('bgbox')).backgroundImage)), 'valide : url() du style="" inliné');
    ok((await page.title()).startsWith('Mogoya Bulletin'), 'valide : titre du projet');
    const html = await page.content();
    ok(/[​‌]{24,}/.test(html), 'valide : filigrane invisible présent dans le DOM');
    ok(await page.evaluate(() => window.tplOK === true && window.reOK === true), 'valide : JS avec gabarits </option></span> et regex <!-- intact (aucune marque dans le code)');
    const g = await page.evaluate(() => {
      const r = {}; const ce = new MouseEvent('contextmenu', { bubbles: true, cancelable: true }); document.body.dispatchEvent(ce); r.ctx = ce.defaultPrevented;
      for (const [n, init] of [['f12', { key: 'F12', keyCode: 123 }], ['ctrlu', { key: 'u', ctrlKey: true }], ['ctrls', { key: 's', ctrlKey: true }], ['inspect', { key: 'I', ctrlKey: true, shiftKey: true }], ['ctrlp', { key: 'p', ctrlKey: true }], ['ctrlc', { key: 'c', ctrlKey: true }]]) {
        const ke = new KeyboardEvent('keydown', { ...init, bubbles: true, cancelable: true }); document.dispatchEvent(ke); r[n] = ke.defaultPrevented; }
      return r; });
    ok(g.ctx, 'anti-copie : clic droit bloqué');
    ok(g.f12 && g.ctrlu && g.ctrls && g.inspect, 'anti-copie : F12, Ctrl+U, Ctrl+S, Ctrl+Maj+I bloqués');
    ok(!g.ctrlp && !g.ctrlc, 'anti-copie : impression (Ctrl+P) et copie (Ctrl+C) restent possibles');
    ok(errors.length === 0, 'valide : aucune erreur JS ' + errors.join(';'));
    await page.close();
  }

  // 2. expiré : bloqué, message, mauvaise clé refusée, bonne clé accepte
  {
    await sleep(4500); // le jeton "expired" expire 3 s après génération
    const { page, ctx } = await open('expired');
    await page.waitForSelector('#pw-x input', { timeout: 8000 });
    const msg = await page.textContent('#pw-m');
    ok(msg.includes('Licence expirée.') && msg.includes('Glocal INNOV'), 'expiré : message de blocage personnalisé');
    ok(!(await page.$('#hello')), 'expiré : contenu non déchiffré');
    await page.fill('#pw-x input', meta.renewal_wrong_licence); await page.click('#pw-x button');
    ok((await page.textContent('.pw-err')).includes('invalide'), 'expiré : clé d’une AUTRE licence refusée');
    await page.fill('#pw-x input', meta.renewal_past); await page.click('#pw-x button');
    ok((await page.textContent('.pw-err')).includes('expirée'), 'expiré : clé déjà expirée refusée');
    await page.fill('#pw-x input', meta.renewal_for_expired.slice(0, -4) + 'AAAA'); await page.click('#pw-x button');
    ok((await page.textContent('.pw-err')).includes('invalide'), 'expiré : signature altérée refusée');
    await page.fill('#pw-x input', ' ' + meta.renewal_for_expired.replace('-', '- ') + ' '); // espaces WhatsApp
    await Promise.all([page.waitForNavigation(), page.click('#pw-x button')]);
    await page.waitForSelector('#hello', { timeout: 8000 });
    ok(true, 'expiré : bonne clé de renouvellement -> contenu déverrouillé (espaces tolérés)');
    // le renouvellement persiste à la réouverture
    const p2 = await ctx.newPage(); await p2.goto('file://' + dir + '/expired.html');
    await p2.waitForSelector('#hello', { timeout: 8000 });
    ok(true, 'expiré : renouvellement mémorisé à la réouverture');
    await ctx.close();
  }

  // 3. falsifié : date modifiée -> signature invalide
  {
    const { page } = await open('tampered');
    await page.waitForSelector('#pw-h', { timeout: 5000 });
    await sleep(300);
    ok((await page.textContent('#pw-m')).includes('signature'), 'falsifié : modification de la date détectée (signature Ed25519)');
    ok(!(await page.$('#hello')), 'falsifié : contenu non déchiffré');
  }

  // 4. horloge reculée après expiration : blocage maintenu
  {
    const ctx = await browser.newContext();
    const { page } = await open('valid', { ctx });
    await page.waitForSelector('#hello');
    await page.close();
    const future = Date.now() + 200 * 86400 * 1000; // dans 200 j : licence (90 j) expirée
    const p2 = await ctx.newPage();
    await p2.addInitScript(`(() => { const R = Date.now; const off = ${future} - R(); Date.now = () => R() + off; })()`);
    await p2.goto('file://' + dir + '/valid.html');
    await p2.waitForSelector('#pw-x input', { timeout: 8000 });
    ok(true, 'horloge : licence expirée bloquée à date future');
    const p3 = await ctx.newPage(); // retour à l'heure réelle : le dernier horodatage vu (futur) s'applique
    await p3.goto('file://' + dir + '/valid.html');
    await p3.waitForSelector('#pw-x input', { timeout: 8000 });
    ok((await p3.textContent('.pw-small')).includes('incohérente'), 'horloge : retour en arrière détecté et blocage maintenu');
    await ctx.close();
  }

  await browser.close();
  console.log(fails === 0 ? '\nTOUS LES TESTS NAVIGATEUR PASSENT' : `\n${fails} ÉCHEC(S)`);
  process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
