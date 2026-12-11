// Minimal service worker for the Lostopf notification on the manage page. Some mobile browsers show
// notifications only through a service worker. It caches nothing and makes no network requests; it only
// brings the open manage page to the front when the notification is tapped.
self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
    const page = windows.find((client) => new URL(client.url).pathname.endsWith('/manage.php'));
    return page ? page.focus() : undefined;
  }));
});
