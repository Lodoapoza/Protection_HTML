/* Service worker : met en cache uniquement la coquille statique de l'app.
 * Les pages PHP (authentifiées, dynamiques), generate.php et telemetry.php ne sont JAMAIS mises en cache. */
const VERSION = 'pw-v3';
const SHELL = [
  'offline.html', 'assets/app.css', 'assets/app.js', 'assets/theme.js', 'assets/logo.png', 'assets/fonts/pjs-latin.woff2', 'assets/fonts/pjs-latin-ext.woff2', 'manifest.webmanifest',
  'assets/icons/icon-192.png', 'assets/icons/icon-512.png', 'assets/icons/apple-touch-icon.png',
];
const base = new URL('./', self.location).pathname;

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => caches.match('offline.html')));
    return;
  }
  const rel = url.pathname.startsWith(base) ? url.pathname.slice(base.length) : '';
  if (SHELL.includes(rel)) {
    e.respondWith(
      caches.match(req).then((hit) => {
        const net = fetch(req).then((res) => {
          if (res.ok) { const copy = res.clone(); caches.open(VERSION).then((c) => c.put(req, copy)); }
          return res;
        }).catch(() => hit);
        return hit || net;
      })
    );
  }
});
