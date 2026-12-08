self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) =>
    event.waitUntil(self.clients.claim()),
);

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch {
        data = { title: 'Gatekin', body: event.data ? event.data.text() : '' };
    }

    event.waitUntil(
        self.registration.showNotification(data.title || 'Gatekin', {
            body: data.body || '',
            tag: data.tag,
            renotify: Boolean(data.tag),
            icon: '/icon-192.png',
            badge: '/icon-192.png',
            data: { url: data.url || '/dashboard' },
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(
        event.notification.data?.url || '/dashboard',
        self.location.origin,
    ).href;

    event.waitUntil(
        self.clients
            .matchAll({ type: 'window', includeUncontrolled: true })
            .then((windows) => {
                const open = windows.find((w) =>
                    w.url.startsWith(self.location.origin),
                );
                if (open) {
                    return open.focus().then((w) => w.navigate(url));
                }
                return self.clients.openWindow(url);
            }),
    );
});
