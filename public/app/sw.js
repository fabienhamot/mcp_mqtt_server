// Service worker : met en cache la coque de l'app (hors ligne = l'interface s'ouvre).
// Les appels /api/ ne sont jamais mis en cache : l'état doit rester réel.
const CACHE = 'commande-v2';
const SHELL = [
  './index.html', './styles.css', './app.js', './api.js', './manifest.webmanifest',
  './icons/icon-192.png', './icons/icon-512.png', './icons/apple-touch-icon.png',
];
const INDEX = new URL('./index.html', self.registration.scope).href;

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim()),
  );
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin || url.pathname.includes('/api/')) return;

  // Navigation (ouverture de l'app, y compris /app/ sans index.html) : toujours servir index.html,
  // sans dépendre de la directive "index" du serveur web.
  if (req.mode === 'navigate') {
    e.respondWith(
      fetch(INDEX)
        .then((res) => {
          if (!res.ok) throw new Error(res.status);
          const copy = res.clone();
          caches.open(CACHE).then((c) => c.put(INDEX, copy));
          return res;
        })
        .catch(() => caches.match(INDEX)),
    );
    return;
  }

  // Ressources : réseau d'abord, cache en secours. On ne met en cache que les réponses valides.
  e.respondWith(
    fetch(req)
      .then((res) => {
        if (!res.ok) return caches.match(req).then((r) => r || res);
        const copy = res.clone();
        caches.open(CACHE).then((c) => c.put(req, copy));
        return res;
      })
      .catch(() => caches.match(req)),
  );
});
