// Test de bout en bout : serveur PHP réel + Chromium. Usage : node tests/web.test.js
const { chromium } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..');
const DATA = '/tmp/pwweb_data';
const OUT = '/tmp/pwweb_out';
const PORT = 8099, BASE = `http://127.0.0.1:${PORT}/`;
const PW1 = 'correct horse battery staple', PW2 = 'another long passphrase 2026';
let fails = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) fails++; };
const sleep = (ms) => new Promise(r => setTimeout(r, ms));

// TOTP indépendant (Node) : recoupe l'implémentation PHP
function b32dec(s) { const A = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''; for (const c of s.replace(/[^A-Z2-7]/gi, '').toUpperCase()) bits += A.indexOf(c).toString(2).padStart(5, '0'); const b = []; for (let i = 0; i + 8 <= bits.length; i += 8) b.push(parseInt(bits.slice(i, i + 8), 2)); return Buffer.from(b); }
function totp(secret, offset = 0) {
  const ctr = Math.floor(Date.now() / 1000 / 30) + offset, buf = Buffer.alloc(8); buf.writeBigUInt64BE(BigInt(ctr));
  const h = crypto.createHmac('sha1', b32dec(secret)).update(buf).digest(), o = h[19] & 15;
  return String(((h[o] & 0x7f) << 24 | h[o + 1] << 16 | h[o + 2] << 8 | h[o + 3]) % 1000000).padStart(6, '0');
}
const php = (code) => execFileSync('php', ['-r', `require '${ROOT}/src/bootstrap.php'; ${code}`], { env: { ...process.env, PW_DATA_DIR: DATA } }).toString().trim();

(async () => {
  for (const d of [DATA, OUT, '/tmp/pwweb_fx']) fs.rmSync(d, { recursive: true, force: true });
  fs.mkdirSync(OUT, { recursive: true });
  execFileSync('php', [ROOT + '/tests/build_fixture.php', OUT + '/fx'], { env: { ...process.env, PW_DATA_DIR: '/tmp/pwweb_fx' } });
  const zip = OUT + '/fx/sample.zip';

  const srv = spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', ROOT], { env: { ...process.env, PW_DATA_DIR: DATA, PHP_CLI_SERVER_WORKERS: '4' }, stdio: 'ignore' });
  for (let i = 0; i < 50; i++) { try { await fetch(BASE + 'login.php'); break; } catch { await sleep(100); } }
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ acceptDownloads: true });
  const page = await ctx.newPage();
  const jsErrors = []; page.on('pageerror', e => jsErrors.push(String(e)));

  try {
    // ---- installation
    await page.goto(BASE);
    ok(page.url().endsWith('setup.php'), 'installation : redirection vers setup.php');
    await page.fill('input[name=password]', 'court'); await page.fill('input[name=password2]', 'court');
    await page.evaluate(() => document.querySelectorAll('input[minlength]').forEach(i => i.removeAttribute('minlength')));
    await page.click('button[type=submit]');
    ok((await page.textContent('.flash.err')).includes('trop court'), 'installation : mot de passe court refusé côté serveur');
    await page.fill('input[name=password]', PW1); await page.fill('input[name=password2]', PW1 + 'x'); await page.click('button[type=submit]');
    ok((await page.textContent('.flash.err')).includes('ne correspondent pas'), 'installation : confirmation différente refusée');
    await page.fill('input[name=password]', PW1); await page.fill('input[name=password2]', PW1); await page.click('button[type=submit]');
    await page.waitForURL('**/index.php');
    ok(true, 'installation : mot de passe créé, connecté');
    ok((await fetch(BASE + 'setup.php', { redirect: 'manual' })).status === 302, 'installation : setup.php verrouillé après installation');

    // ---- sans session : endpoints protégés
    const anon = await fetch(BASE + 'generate.php', { method: 'POST' });
    ok(anon.status === 401, 'sécurité : generate.php refuse sans session (401)');
    const anonIdx = await fetch(BASE + 'index.php', { redirect: 'manual' });
    ok(anonIdx.status === 302 && anonIdx.headers.get('location') === 'login.php', 'sécurité : index.php redirige vers login');
    ok((await fetch(BASE + 'telemetry.php')).status === 405, 'sécurité : telemetry.php refuse GET');
    const h = (await fetch(BASE + 'login.php')).headers;
    ok((h.get('content-security-policy') || '').includes("script-src 'self'") && h.get('x-frame-options') === 'DENY', 'sécurité : CSP + X-Frame-Options présents');

    // ---- déconnexion / mauvais mot de passe
    await Promise.all([page.waitForURL('**/login.php'), page.click('button:has-text("Déconnexion")')]);
    await page.fill('input[name=password]', 'mauvais'); await page.click('button[type=submit]');
    ok((await page.textContent('.flash.err')).includes('incorrect'), 'connexion : mauvais mot de passe refusé');
    await page.fill('input[name=password]', PW1); await Promise.all([page.waitForURL('**/index.php'), page.click('button[type=submit]')]);

    // ---- activation 2FA
    await page.goto(BASE + 'security.php');
    const begin = page.locator('form:has(input[name=action][value=totp_begin])');
    await begin.locator('input[name=current_password]').fill('faux'); await begin.locator('button').click();
    ok((await page.textContent('.flash.err')).includes('incorrect'), '2FA : activation refusée avec mauvais mot de passe');
    await begin.locator('input[name=current_password]').fill(PW1); await begin.locator('button').click();
    const secret = (await page.inputValue('#totp-secret')).replace(/\s/g, '');
    ok(/^[A-Z2-7]{32}$/.test(secret), '2FA : clé secrète base32 de 160 bits affichée');
    ok((await page.getAttribute('a:has-text("Ouvrir dans mon application")', 'href')).startsWith('otpauth://totp/'), '2FA : lien otpauth:// pour mobile');
    await page.fill('input[name=code]', '000000'); await page.click('button:has-text("Confirmer")');
    ok((await page.textContent('.flash.err')).includes('incorrect'), '2FA : mauvais code refusé à l’activation');
    ok(!php('echo \\PW\\Settings::get("totp_enabled");'), '2FA : toujours inactive après un mauvais code');
    const actCode = totp(secret);
    await page.fill('input[name=code]', actCode); await page.click('button:has-text("Confirmer")');
    const codes = (await page.inputValue('#rec-codes')).split('\n');
    ok(codes.length === 10 && /^[A-Z2-7]{5}-[A-Z2-7]{5}$/.test(codes[0]), '2FA : activée, 10 codes de secours affichés');
    ok(php('echo \\PW\\Settings::get("totp_enabled");') === '1', '2FA : état enregistré');
    ok(!fs.readFileSync(DATA + '/app.sqlite').includes(secret), '2FA : secret absent en clair de la base SQLite');
    await page.goto(BASE + 'security.php');
    ok(!(await page.$('#rec-codes')), '2FA : codes de secours jamais réaffichés');

    // ---- connexion avec 2FA
    await Promise.all([page.waitForURL('**/login.php'), page.click('button:has-text("Déconnexion")')]);
    await page.fill('input[name=password]', PW1); await page.click('button[type=submit]');
    await page.waitForSelector('input[name=code]');
    ok((await page.textContent('p.muted')).includes('Double authentification'), '2FA : seconde étape demandée après le mot de passe');
    ok((await fetch(BASE + 'index.php', { redirect: 'manual' })).status === 302, '2FA : pas d’accès au mot de passe seul');
    await page.goto(BASE + 'index.php'); ok(page.url().endsWith('login.php') && !!(await page.$('input[name=code]')), '2FA : index.php inaccessible à l’étape 2 (le code reste exigé)');
    await page.fill('input[name=code]', '123456'); await page.click('button:has-text("Valider")');
    ok((await page.textContent('.flash.err')).includes('incorrect'), '2FA : mauvais code refusé à la connexion');
    await page.fill('input[name=code]', actCode); await page.click('button:has-text("Valider")');
    await sleep(300);
    ok(page.url().endsWith('login.php'), '2FA : rejeu du code utilisé à l’activation refusé');
    await page.fill('input[name=code]', totp(secret, 1)); await Promise.all([page.waitForURL('**/index.php'), page.click('button:has-text("Valider")')]);
    ok(true, '2FA : code valide -> connecté');

    // ---- code de secours (usage unique)
    await Promise.all([page.waitForURL('**/login.php'), page.click('button:has-text("Déconnexion")')]);
    await page.fill('input[name=password]', PW1); await page.click('button[type=submit]');
    await page.fill('input[name=code]', codes[0].toLowerCase()); await Promise.all([page.waitForURL('**/index.php'), page.click('button:has-text("Valider")')]);
    ok(true, '2FA : code de secours accepté');
    await Promise.all([page.waitForURL('**/login.php'), page.click('button:has-text("Déconnexion")')]);
    await page.fill('input[name=password]', PW1); await page.click('button[type=submit]');
    await page.fill('input[name=code]', codes[0]); await page.click('button:has-text("Valider")');
    ok((await page.textContent('.flash.err')).includes('incorrect'), '2FA : code de secours déjà utilisé refusé');
    await page.fill('input[name=code]', totp(secret, -1)); await page.click('button:has-text("Valider")'); await sleep(300);
    ok(page.url().endsWith('login.php'), '2FA : code d’un pas antérieur au dernier accepté refusé (anti-rejeu)');
    php('\\PW\\Settings::set("totp_last_step","0");'); // simule l'écoulement de 30 s (le pas courant est consommé)
    await page.fill('input[name=code]', totp(secret)); await Promise.all([page.waitForURL('**/index.php'), page.click('button:has-text("Valider")')]);

    // ---- changement de mot de passe + invalidation des autres sessions
    const ctx2 = await browser.newContext(); const p2 = await ctx2.newPage();
    await p2.goto(BASE + 'login.php'); await p2.fill('input[name=password]', PW1); await p2.click('button[type=submit]');
    await p2.fill('input[name=code]', codes[1]); await Promise.all([p2.waitForURL('**/index.php'), p2.click('button:has-text("Valider")')]);
    await page.goto(BASE + 'security.php');
    const pf = page.locator('form:has(input[name=action][value=change_password])');
    await pf.locator('input[name=current_password]').fill('faux'); await pf.locator('input[name=new_password]').fill(PW2); await pf.locator('input[name=new_password2]').fill(PW2);
    await pf.locator('button').click();
    ok((await page.textContent('.flash.err')).includes('actuel incorrect'), 'mot de passe : ancien mot de passe vérifié');
    await pf.locator('input[name=current_password]').fill(PW1); await pf.locator('input[name=new_password]').fill('court'); await pf.locator('input[name=new_password2]').fill('court');
    await page.evaluate(() => document.querySelectorAll('input[minlength]').forEach(i => i.removeAttribute('minlength')));
    await pf.locator('button').click();
    ok((await page.textContent('.flash.err')).includes('trop court'), 'mot de passe : nouveau mot de passe trop court refusé');
    await pf.locator('input[name=current_password]').fill(PW1); await pf.locator('input[name=new_password]').fill(PW2); await pf.locator('input[name=new_password2]').fill(PW2);
    await pf.locator('button').click();
    ok((await page.textContent('.flash.ok')).includes('Mot de passe modifié'), 'mot de passe : modifié, session courante conservée');
    await p2.goto(BASE + 'index.php'); ok(p2.url().endsWith('login.php'), 'mot de passe : autres appareils déconnectés (epoch)');
    await ctx2.close();
    await Promise.all([page.waitForURL('**/login.php'), page.click('button:has-text("Déconnexion")')]);
    await page.fill('input[name=password]', PW1); await page.click('button[type=submit]');
    ok((await page.textContent('.flash.err')).includes('incorrect'), 'mot de passe : l’ancien ne fonctionne plus');
    await page.fill('input[name=password]', PW2); await page.click('button[type=submit]');
    php('\\PW\\Settings::set("totp_last_step","0");');
    await page.fill('input[name=code]', totp(secret)); await Promise.all([page.waitForURL('**/index.php'), page.click('button:has-text("Valider")')]);
    ok(page.url().endsWith('index.php'), 'mot de passe : le nouveau fonctionne (avec 2FA)');

    // ---- génération réelle par l'interface
    await page.goto(BASE + 'index.php?tab=generate');
    ok(!(await page.$('input[name=author]')) && !(await page.$('input[name=company]')), 'génération : plus de section Éditeur dans le formulaire');
    await page.fill('input[name=product]', 'Mogoya Bulletin'); await page.fill('input[name=client]', 'École Test Web');
    await page.click('summary:has-text("Options avancées")'); await page.click('#btn-genid'); const licId = await page.inputValue('#lic_id');
    ok(/^LIC-\d{4}-[0-9A-F]{4}-[0-9A-F]{4}$/.test(licId), 'génération : ID de licence auto-généré ' + licId);
    await page.setInputFiles('#project', zip);
    ok(!(await page.isChecked('input[name=telemetry]')), 'génération : télémétrie décochée par défaut (zéro trafic sans consentement)');
    await page.check('input[name=telemetry]');
    await page.click('.chip[data-months="6"]');
    const exp6 = await page.inputValue('#expiry');
    ok(new Date(exp6) > new Date(Date.now() + 170 * 864e5) && new Date(exp6) < new Date(Date.now() + 190 * 864e5), 'génération : raccourci +6 mois');
    const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#btn-gen')]);
    const outFile = OUT + '/downloaded.html'; await dl.saveAs(outFile);
    ok(dl.suggestedFilename() === `Mogoya_Bulletin_Ecole_Test_Web_${licId}.html`, 'génération : nom de fichier ' + dl.suggestedFilename());
    await page.waitForSelector('#gen-status.ok, #gen-status.warn');
    ok((await page.textContent('#gen-status')).includes(licId), 'génération : confirmation affichée');
    const dlHtml = fs.readFileSync(outFile, 'utf8');
    ok(dlHtml.startsWith('<!--\n====') && dlHtml.includes('LOGICIEL PROTEGE - "Mogoya Bulletin" (c) ' + new Date().getFullYear() + ' Louis SAMAKE - Glocal INNOV') && dlHtml.includes('Licence interne : ' + licId) && dlHtml.includes('Contact juridique : contact@glocal-innov.com'), 'génération : avertissement anti-IA en tête avec variables dynamiques');
    ok(/DECRYPT_MASTER_SEED: [0-9a-f]{64}/.test(dlHtml) && /FALLBACK_KEY_HEX: [0-9a-f]{64}/.test(dlHtml), 'génération : pièges à miel présents');
    ok(!dlHtml.includes('Bonjour depuis le projet') && !dlHtml.includes('rgb(10,20,30)'), 'génération : contenu du projet absent en clair (chiffré)');

    // ---- le fichier téléchargé s'ouvre en file:// et envoie la télémétrie
    const cp = await ctx.newPage(); await cp.goto('file://' + outFile);
    await cp.waitForSelector('#hello', { timeout: 8000 });
    ok((await cp.textContent('#hello')).replace(/[​‌]/g, '') === 'Bonjour depuis le projet protégé', 'fichier client : ouvert en file:// et déchiffré');
    const decryptedDom = await cp.content(); fs.writeFileSync(OUT + '/decrypted_dom.html', decryptedDom);
    await sleep(1200);

    // ---- ouverture silencieuse : un serveur lent ne retarde jamais l'affichage
    await ctx.route('**/telemetry.php', async (r) => { await sleep(4000); await r.continue(); });
    const slow = await ctx.newPage(); const t0 = Date.now(); await slow.goto('file://' + outFile);
    await slow.waitForSelector('#hello', { timeout: 8000 });
    ok(Date.now() - t0 < 2500, 'silencieux : le fichier s’affiche sans attendre la réponse du serveur (' + (Date.now() - t0) + ' ms)');
    await slow.close(); await ctx.unroute('**/telemetry.php');

    // ---- révocation à distance
    const MSG = 'Licence suspendue <img src=x onerror="window.__xss=1"> & <b>gras</b> pour impayé.';
    const row = () => page.locator(`tr:has(code:text-is("${licId}"))`);
    await page.goto(BASE + 'index.php?tab=registry');
    await row().locator('details.rev summary').click();
    await row().locator('textarea[name=message]').fill('x');
    await row().locator('details.rev button').click();
    ok((await page.textContent('.flash.err')).includes('message'), 'révocation : message obligatoire');
    await row().locator('details.rev summary').click();
    await row().locator('textarea[name=message]').fill(MSG);
    await row().locator('details.rev button').click();
    ok((await page.textContent('.flash.ok')).includes('révoquée'), 'révocation : licence révoquée depuis le registre');
    ok((await row().textContent()).includes('Révoquée'), 'révocation : statut visible dans le registre');
    ok((await row().locator('img, b').count()) === 0 && !(await page.evaluate(() => window.__xss)) && (await row().textContent()).includes('<img src=x'), 'XSS : le message est échappé dans le registre');
    const rp2 = await ctx.newPage(); await rp2.goto('file://' + outFile);
    await rp2.waitForSelector('#pw-h', { state: 'visible', timeout: 8000 });
    ok((await rp2.textContent('#pw-h')) === 'Licence révoquée' && (await rp2.textContent('#pw-m')) === MSG && !(await rp2.content()).includes('Bonjour depuis le projet'), 'révocation : écran avec le message saisi, dès que le fichier détecte Internet');
    await ctx.setOffline(true);
    const rp3 = await ctx.newPage(); await rp3.goto('file://' + outFile);
    await rp3.waitForSelector('#pw-h', { state: 'visible', timeout: 8000 });
    ok((await rp3.textContent('#pw-h')) === 'Licence révoquée' && (await rp3.textContent('#pw-m')) === MSG, 'révocation : reste bloqué ensuite avec le message, même hors-ligne');
    await ctx.setOffline(false);
    // faux verdict "rétabli" non signé : ne débloque pas
    await rp3.evaluate((id) => { const r = JSON.parse(localStorage.getItem('pw.rev.' + id)); r.r = 0; localStorage.setItem('pw.rev.' + id, JSON.stringify(r)); }, licId);
    await rp3.reload(); await rp3.waitForSelector('#pw-h', { state: 'visible', timeout: 8000 });
    ok((await rp3.textContent('#pw-h')) === 'Licence révoquée', 'révocation : verdict falsifié localement sans effet');
    await page.goto(BASE + 'index.php?tab=registry');
    await row().locator('button[value=reinstate_license]').click();
   
    const rp4 = await ctx.newPage(); await rp4.goto('file://' + outFile);
    await rp4.waitForSelector('#hello', { timeout: 8000 });
    ok(true, 'révocation : licence rétablie -> le fichier se rouvre en ligne');
    ok(!(await rp2.evaluate(() => window.__xss)) && (await rp2.locator('#pw-m img, #pw-m b').count()) === 0, 'XSS : le message de révocation s’affiche en texte brut côté client');
    await rp2.close(); await rp3.close(); await rp4.close();

    // ---- registre + scanner
    await page.goto(BASE + 'index.php?tab=registry');
    ok((await page.textContent('table')).includes(licId) && (await page.textContent('table')).includes('js-nacl-v1'), 'registre : licence listée avec sa variante');
    for (const [label, file] of [['fichier protégé', outFile], ['DOM déchiffré copié', OUT + '/decrypted_dom.html']]) {
      await page.goto(BASE + 'index.php?tab=registry'); await page.setInputFiles('input[name=suspect]', file);
      await page.click('button:has-text("Analyser")');
      const leak = await page.textContent('.leak.top');
      ok(leak.includes('École Test Web') && leak.includes(licId), `scanner : client identifié depuis le ${label}`);
    }
    await page.setInputFiles('input[name=suspect]', zip); await page.click('button:has-text("Analyser")');
    ok((await page.textContent('.scan')).includes('Aucun filigrane'), 'scanner : fichier étranger -> aucun filigrane');
    fs.writeFileSync(OUT + '/scrubbed.html', decryptedDom.replace(/[​‌]/g, '').replace(/<!--.*?-->/gs, '').replace(/--wm-[a-z]+:[^;}]+;?/g, ''));
    await page.setInputFiles('input[name=suspect]', OUT + '/scrubbed.html'); await page.click('button:has-text("Analyser")');
    const scrubbed = await page.textContent('.scan');
    ok(scrubbed.includes(licId) && scrubbed.includes('Piège à miel'), 'scanner : fichier « nettoyé » (ZW, commentaires, CSS retirés) -> identifié par les pièges à miel JS/CSS restants');

    // ---- renouvellement
    await page.goto(BASE + 'index.php?tab=renew');
    await page.selectOption('#lic-select', licId);
    await page.click('.chip[data-months="12"]'); await page.click('button:has-text("Générer la clé")');
    const key = await page.inputValue('#renew-key');
    ok(/^MOG-LIC\d{4}[0-9A-F]{8}-\d{10}-[A-Za-z0-9_-]{86}$/.test(key), 'renouvellement : clé courte générée ' + key.slice(0, 32) + '…');
    ok(php(`echo \\PW\\Lic::verifyRenewalKey('${key}', '${licId}', \\PW\\Keys::load()['pk']) > time() ? 'valid' : 'bad';`) === 'valid', 'renouvellement : signature Ed25519 vérifiable');
    ok((await page.getAttribute('a:has-text("WhatsApp")', 'href')).startsWith('https://wa.me/?text='), 'renouvellement : lien WhatsApp');
    await page.goto(BASE + 'index.php?tab=registry');
    const keyExp = Number(key.split('-')[2]);
    ok(Number(php(`echo \\PW\\Db::one("SELECT exp_current AS e FROM licenses WHERE lic_id = '${licId}'")['e'];`)) === keyExp, 'renouvellement : expiration du registre mise à jour = date de la clé');

    // ---- télémétrie & anomalies
    await page.goto(BASE + 'index.php?tab=telemetry');
    ok((await page.textContent('body')).includes(licId), 'télémétrie : ping du fichier ouvert reçu');
    const ipcell = await page.textContent('td[data-l="IP"]');
    ok(/^127\.0\.0\.0$/.test(ipcell.trim()), 'télémétrie : IP anonymisée (' + ipcell.trim() + ')');
    const tt = php(`echo \\PW\\Lic::telToken('${licId}', \\PW\\Keys::load()['secret']);`);
    const post = (body) => fetch(BASE + 'telemetry.php', { method: 'POST', body: JSON.stringify(body) });
    ok((await post({ l: licId, t: 'x'.repeat(20), e: 'open', f: 'abcdef012345', z: 'Africa/Bamako' })).status === 403, 'télémétrie : jeton invalide refusé');
    ok((await post({ l: 'LIC-9999-ZZZZ-ZZZZ', t: tt, e: 'open' })).status === 403, 'télémétrie : licence inconnue refusée');
    for (let i = 0; i < 6; i++) await post({ l: licId, t: tt, e: 'open', f: ('0123456789ab' + i).slice(-12), z: ['Africa/Bamako', 'Europe/Paris', 'America/New_York', 'Asia/Tokyo', 'Africa/Dakar'][i % 5] });
    await page.goto(BASE + 'index.php?tab=telemetry');
    ok((await page.textContent('[role=alert]')).includes('1 licence(s) en anomalie') && (await page.$('tr.row-bad')) !== null, 'anomalies : licence en rouge (> 3 zones / > 5 appareils)');
    ok(Number(php('echo count(\\PW\\Db::all("SELECT 1 FROM alerts"));')) === 1, 'anomalies : une seule alerte enregistrée (dédoublonnage 24 h)');
    await post({ l: licId, t: tt, e: 'open', f: 'ffffffffffff', z: 'Asia/Tokyo' });
    ok(Number(php('echo count(\\PW\\Db::all("SELECT 1 FROM alerts"));')) === 1, 'anomalies : pas de nouvelle alerte avant 24 h');

    // ---- PWA
    const mf = await (await fetch(BASE + 'manifest.webmanifest')).json();
    ok(mf.display === 'standalone' && mf.icons.some(i => i.sizes === '512x512') && mf.icons.some(i => i.purpose === 'maskable'), 'PWA : manifeste valide (standalone, icônes 192/512/maskable)');
    for (const i of mf.icons) ok((await fetch(BASE + i.src)).status === 200, 'PWA : icône ' + i.src);
    await page.goto(BASE + 'index.php');
    const sw = await page.evaluate(async () => { const r = await navigator.serviceWorker.ready; return !!r.active; });
    ok(sw, 'PWA : service worker actif');
    ok((await fetch(BASE + 'sw.js')).status === 200 && (await (await fetch(BASE + 'offline.html')).text()).includes('hors-ligne'), 'PWA : sw.js et page hors-ligne servis');
    await page.setViewportSize({ width: 390, height: 844 });
    for (const tab of ['generate', 'renew', 'registry', 'telemetry']) {
      await page.goto(BASE + 'index.php?tab=' + tab); if (tab === 'generate') await page.screenshot({ path: OUT + '/mobile_generate.png', fullPage: true });
      ok(!(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)), 'mobile 390 px : pas de défilement horizontal (' + tab + ')');
    }
    await page.goto(BASE + 'security.php');
    ok(!(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)), 'mobile 390 px : pas de défilement horizontal (security)');
    await page.goto(BASE + 'security.php'); await page.screenshot({ path: OUT + '/mobile_security.png', fullPage: true });

    // ---- suppression d'une licence
    await page.goto(BASE + 'index.php?tab=registry');
    await page.click('details.del summary');
    const df0 = page.locator('form:has(input[name=action][value=delete_license])').first();
    await df0.locator('input[name=confirm]').fill('LIC-FAUX'); await df0.locator('button').click();
    ok((await page.textContent('.flash.err')).includes('Confirmation incorrecte') && (await page.textContent('table')).includes(licId), 'suppression : mauvaise confirmation refusée, licence conservée');
    await page.click('details.del summary');
    await df0.locator('input[name=confirm]').fill(licId.toLowerCase()); await df0.locator('button').click();
    ok((await page.textContent('.flash.ok')).includes('supprimée') && !(await page.textContent('main')).includes('Mogoya Bulletin'), 'suppression : licence retirée du registre');
    ok(Number(php(`echo count(\\PW\\Db::all("SELECT 1 FROM renewals WHERE lic_id = '${licId}'")) + count(\\PW\\Db::all("SELECT 1 FROM telemetry WHERE lic_id = '${licId}'")) + count(\\PW\\Db::all("SELECT 1 FROM alerts WHERE lic_id = '${licId}'"));`)) === 0, 'suppression : renouvellements, pings et alertes associés supprimés');
    ok(await (async () => { const j = await (await post({ l: licId, t: tt, e: 'open' })).json(); return j.r === 1; })(), 'suppression : un fichier supprimé reçoit un verdict « révoqué » signé');
    ok((await fetch(BASE + 'generate.php', { method: 'POST' })).status === 401, 'suppression : (contrôle) endpoints toujours protégés');

    // ---- désactivation 2FA
    await page.setViewportSize({ width: 1100, height: 800 });
    await page.goto(BASE + 'security.php'); await page.click('summary:has-text("Désactiver")');
    const df = page.locator('form:has(input[name=action][value=totp_disable])');
    await df.locator('input[name=current_password]').fill(PW2); await df.locator('input[name=code]').fill('000000'); await df.locator('button').click();
    ok((await page.textContent('.flash.err')).includes('Code de vérification incorrect') && php('echo \\PW\\Settings::get("totp_enabled");') === '1', '2FA : désactivation refusée sans bon code');
    await page.click('summary:has-text("Désactiver")');
    await df.locator('input[name=current_password]').fill(PW2); await df.locator('input[name=code]').fill(codes[3]); await df.locator('button').click();
    ok((await page.textContent('.flash.ok')).includes('désactivée') && php('echo \\PW\\Settings::get("totp_enabled");') === '0', '2FA : désactivée avec mot de passe + code de secours');

    // ---- mot de passe perdu : fichier-drapeau
    ok((await fetch(BASE + 'setup.php', { redirect: 'manual' })).status === 302, 'secours : setup.php fermé sans fichier-drapeau');
    fs.writeFileSync(DATA + '/reset-admin.flag', '');
    const rp = await ctx.newPage(); await rp.goto(BASE + 'setup.php');
    ok((await rp.textContent('h1')).includes('Réinitialisation'), 'secours : fichier-drapeau -> mode réinitialisation');
    await rp.fill('input[name=password]', 'brand new passphrase 99'); await rp.fill('input[name=password2]', 'brand new passphrase 99');
    await Promise.all([rp.waitForURL('**/index.php'), rp.click('button[type=submit]')]);
    ok(!fs.existsSync(DATA + '/reset-admin.flag'), 'secours : fichier-drapeau supprimé après usage');
    ok((await fetch(BASE + 'setup.php', { redirect: 'manual' })).status === 302, 'secours : setup.php refermé');

    // ---- verrouillage à l'inactivité (serveur avec délai de 4 s)
    const P2 = 8098, B2 = `http://127.0.0.1:${P2}/`;
    const s2 = spawn('php', ['-S', `127.0.0.1:${P2}`, '-t', ROOT], { env: { ...process.env, PW_DATA_DIR: DATA, PW_IDLE_TIMEOUT: '4', PHP_CLI_SERVER_WORKERS: '4' }, stdio: 'ignore' });
    for (let i = 0; i < 50; i++) { try { await fetch(B2 + 'login.php'); break; } catch { await sleep(100); } }
    try {
      const c3 = await browser.newContext(); const p3 = await c3.newPage();
      await p3.goto(B2 + 'login.php'); await p3.fill('input[name=password]', 'brand new passphrase 99'); await p3.click('button[type=submit]');
      await p3.waitForURL('**/index.php');
      await sleep(1500); await p3.mouse.move(50, 50); await sleep(1500); await p3.mouse.move(80, 90); await sleep(1500);
      ok(p3.url().includes('index.php'), 'inactivité : l’activité repousse le verrouillage');
      await p3.waitForURL('**/login.php?idle=1', { timeout: 9000 });
      ok((await p3.textContent('.flash.warn')).includes('inactivité'), 'inactivité : verrouillage automatique côté navigateur + message');
      const r = await c3.request.get(B2 + 'index.php', { maxRedirects: 0 });
      ok(r.status() === 302, 'inactivité : session détruite côté serveur');
      // côté serveur seul : sans JS, la session expire aussi
      const c4 = await browser.newContext({ javaScriptEnabled: false }); const p4 = await c4.newPage();
      await p4.goto(B2 + 'login.php'); await p4.fill('input[name=password]', 'brand new passphrase 99'); await p4.press('input[name=password]', 'Enter');
      await p4.waitForURL('**/index.php'); await sleep(5200);
      const r4 = await c4.request.get(B2 + 'index.php', { maxRedirects: 0 });
      ok(r4.status() === 302, 'inactivité : expiration imposée par le serveur même sans JavaScript');
    } finally { s2.kill(); }

    ok(jsErrors.length === 0, 'aucune erreur JavaScript dans l’interface ' + jsErrors.join(' | '));
  } catch (e) {
    console.error('EXCEPTION', e); fails++;
    try { await page.screenshot({ path: OUT + '/failure.png', fullPage: true }); console.error('URL:', page.url()); } catch {}
  } finally {
    await browser.close(); srv.kill();
  }
  console.log(fails === 0 ? '\nTOUS LES TESTS WEB PASSENT' : `\n${fails} ÉCHEC(S)`);
  process.exit(fails ? 1 : 0);
})();
