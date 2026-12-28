const CACHE_NAME = 'weight-project-shell-v14';
const STATIC_ASSETS = [
    '/offline.html',
    '/favicon.svg',
    '/manifest.webmanifest',
    '/css/style.css?v=20261228-2'
];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS)));
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((cacheNames) => Promise.all(cacheNames.filter((cacheName) => cacheName !== CACHE_NAME).map((cacheName) => caches.delete(cacheName))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    if (event.request.method !== 'GET') {
        return;
    }

    const requestUrl = new URL(event.request.url);
    const isNavigationAvatar = requestUrl.origin === self.location.origin && requestUrl.pathname === '/account/avatar';
    const isCommunityRequest = requestUrl.origin === self.location.origin
        && /^\/(?:community|notifications|admin\/community)(?:\/|$)/.test(requestUrl.pathname);

    if (event.request.mode === 'navigate') {
        event.respondWith(fetch(event.request, {cache: 'no-store'}).catch(async () => {
            const offlinePage = await caches.match('/offline.html');
            if (isCommunityRequest && offlinePage) {
                return new Response((await offlinePage.text()).replace(
                    'Les données personnelles ne sont pas conservées hors ligne. Reconnecte-toi pour retrouver ton suivi.',
                    'La communauté est indisponible hors ligne. Reconnecte-toi pour retrouver les publications.',
                ), {headers: {'Content-Type': 'text/html; charset=UTF-8', 'Cache-Control': 'no-store'}});
            }
            return offlinePage;
        }));
        return;
    }

    if (isCommunityRequest || isNavigationAvatar) {
        event.respondWith(fetch(event.request, {cache: 'no-store'}));
        return;
    }
    if (requestUrl.origin === self.location.origin && ['style', 'script', 'image', 'font'].includes(event.request.destination)) {
        event.respondWith(caches.open(CACHE_NAME).then((cache) => cache.match(event.request)).then((cachedResponse) => cachedResponse || fetch(event.request)));
    }
});

self.addEventListener('push', (event) => {
    const payload = event.data ? event.data.json() : {};
    event.waitUntil(self.registration.showNotification(payload.title || 'Mon suivi bien-être', {
        body: payload.body || 'Pense à compléter ton suivi lorsque tu en as envie.',
        icon: '/favicon.svg',
        badge: '/favicon.svg',
        data: { url: payload.url || '/dashboard' },
        tag: 'tracking-reminder',
        renotify: false
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const destination = new URL(event.notification.data?.url || '/dashboard', self.location.origin).href;
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            const existingClient = clients.find((client) => client.url.startsWith(self.location.origin));
            return existingClient ? existingClient.focus().then(() => existingClient.navigate(destination)) : self.clients.openWindow(destination);
        })
    );
});
