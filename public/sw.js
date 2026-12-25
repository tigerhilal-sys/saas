'use strict';
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));
self.addEventListener('push', (event) => {
  const d = event.data ? event.data.json() : {};
  event.waitUntil(self.registration.showNotification(d.title || 'حاضر نداء', {
    body: d.body || '', tag: d.tag, renotify: !!d.tag, data: { url: d.url }, dir: 'rtl', lang: 'ar',
    icon: '/assets/icon-192.png', vibrate: [300, 150, 300], requireInteraction: true,
  }));
});
self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = new URL(event.notification.data?.url || '/', self.location.origin);
  if (url.origin !== self.location.origin) return;
  event.waitUntil(clients.matchAll({ type: 'window' }).then((list) => {
    const open = list.find((c) => c.url === url.href);
    return open ? open.focus() : clients.openWindow(url.href);
  }));
});
