const CACHE = 'vetzimo-public-offline-r84';
// Bağlantısız çalışma: klinik uygulama kabuğu (kullanıcı verisi içermeyen HTML) ve sürümlü statik dosyalar önbelleğe alınır;
// kayıtlar tarayıcıdaki şifreli önbellekten gösterilir. API yanıtları asla önbelleğe alınmaz.
const APP = 'vetzimo-app-shell-r2';
const SHELL = new Set(['/clinic', '/klinik']);
const ASSET = /\.(?:js|css|svg|png|webp|woff2|json|onnx|txt)$/;
const OFFLINE = '/vetzimo-offline.html';
const PANELS = new Set(['/app', '/giris', '/clinic', '/klinik', '/hasta-sahibi', '/yonetim', '/uygulama']);

self.addEventListener('install', event => {
  // Yeni sürüm beklemeden devreye girer; eski önbellekler activate'te silinir.
  self.skipWaiting();
  event.waitUntil(caches.open(CACHE).then(cache => cache.add(new Request(OFFLINE, {cache: 'reload'}))));
});
self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    for (const key of await caches.keys()) {
      if ((key.startsWith('vetzimo-public-offline-') && key !== CACHE) || (key.startsWith('vetzimo-app-shell-') && key !== APP)) await caches.delete(key);
    }
    await self.clients.claim();
  })());
});
self.addEventListener('fetch', event => {
  const request = event.request;
  const url = new URL(request.url);
  if (request.method !== 'GET' || url.origin !== self.location.origin) return;
  // Sürümlü statik dosyalar (?v=): önce ağ (tarayıcının HTTP önbelleği zaten hızlı yanıtlar), bağlantı yoksa bu önbellek.
  // Önbellek-önce kullanılmaz: etiketi değişmeden güncellenen bir dosya yüklü uygulamalarda eski kalıp beyaz ekrana yol açıyordu.
  if (request.mode !== 'navigate') {
    if (url.pathname.startsWith('/api/') || !ASSET.test(url.pathname) || !url.search.includes('v=') && !url.pathname.startsWith('/ui-copy/')) return;
    event.respondWith((async () => {
      const cache = await caches.open(APP);
      try {
        const r = await fetch(request);
        if (r.ok && r.type === 'basic') cache.put(request, r.clone()).catch(() => {});
        return r;
      } catch {
        return (await cache.match(request)) || Response.error();
      }
    })());
    return;
  }
  if (!PANELS.has(url.pathname)) return;
  event.respondWith((async () => {
    try {
      const response = await fetch(request, {cache: 'no-store'});
      if (SHELL.has(url.pathname) && response.ok && response.type === 'basic' && (response.headers.get('content-type') || '').includes('text/html')) {
        (await caches.open(APP)).put('/clinic', response.clone()).catch(() => {});
      }
      return response;
    } catch {
      if (SHELL.has(url.pathname)) { const shell = await (await caches.open(APP)).match('/clinic'); if (shell) return shell; }
      return (await caches.open(CACHE)).match(OFFLINE).then(page => page || Response.error());
    }
  })());
});

// ── Web Push (VAPID): bildirim gösterimi, simge rozeti, dokununca ilgili sayfa.
self.addEventListener('push', event => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch { data = {title: 'VetZimo', body: event.data ? event.data.text() : ''}; }
  const title = data.title || 'VetZimo';
  event.waitUntil((async () => {
    if (typeof data.badge === 'number' && self.navigator?.setAppBadge) { try { data.badge ? await self.navigator.setAppBadge(data.badge) : await self.navigator.clearAppBadge(); } catch {} }
    await self.registration.showNotification(title, {
      body: data.body || '', tag: 'vz' + (data.id || Date.now()), renotify: true, silent: !!data.silent, vibrate: data.silent ? undefined : [180, 90, 180],
      icon: '/vetzimo-pwa-192.png', badge: '/vetzimo-pwa-192.png', timestamp: Date.now(),
      data: {href: typeof data.href === 'string' && data.href.startsWith('/') ? data.href : '/app', id: data.id, membership: data.membership || ''},
    });
  })());
});
self.addEventListener('notificationclick', event => {
  event.notification.close();
  const d = event.notification.data || {};
  const target = new URL(d.href || '/app', self.location.origin);
  if (d.id) target.searchParams.set('vzn', String(d.id));
  if (d.membership) target.searchParams.set('vzm', d.membership);
  event.waitUntil((async () => {
    const all = await self.clients.matchAll({type: 'window', includeUncontrolled: true});
    const same = all.find(c => new URL(c.url).origin === self.location.origin);
    if (same) { await same.focus(); same.postMessage({type: 'vz-open', href: target.pathname + target.search + target.hash, id: d.id, membership: d.membership}); return; }
    await self.clients.openWindow(target.href);
  })());
});
self.addEventListener('pushsubscriptionchange', event => {
  event.waitUntil(self.clients.matchAll({type: 'window'}).then(cs => cs.forEach(c => c.postMessage({type: 'vz-resubscribe'}))));
});
