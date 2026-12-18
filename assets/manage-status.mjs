// Lostopf status on the manage page: while the page is open it re-fetches itself (same origin, session
// cookie only, no token in any URL) and swaps in the status block when the DJ's state changes. On a fresh
// draw it can show a system notification. No push service is involved: this works only while a tab is open.

export const POLL_MS = 30000;
// States after which nothing changes any more for this DJ.
const FINAL = new Set(['played']);

/** Notification text for a new status, or null if the change is not worth a notification. */
export function drawMessage(status, time, copy = {}) {
  if (status === 'next') return { title: copy.nextTitle, body: (copy.nextBody || '').replace('%s', time) };
  if (status === 'playing') return { title: copy.playingTitle, body: copy.playingBody };
  return null;
}

/**
 * Polls the page and replaces the [data-lottery-watch] block when its data-state changes.
 * All browser APIs are injected so the logic can be tested without a browser.
 */
export function watchLotteryStatus({ document, fetch, parse, setTimeout, notify, reload, url, pollMs = POLL_MS }) {
  let root = document.querySelector('[data-lottery-watch]');
  if (!root) return null;
  let timer = null;
  let busy = false;

  const schedule = () => {
    if (timer !== null || FINAL.has(root.dataset.status)) return;
    timer = setTimeout(() => { timer = null; poll(); }, pollMs);
  };

  async function poll() {
    if (busy) return;
    busy = true;
    try {
      const response = await fetch(url, { cache: 'no-store', credentials: 'same-origin' });
      if (!response.ok) return;
      const next = parse(await response.text()).querySelector('[data-lottery-watch]');
      // No block any more (entry removed, session ended): show the page as the server renders it now.
      if (!next) { reload(); return; }
      if (next.dataset.state === root.dataset.state) return;
      root.replaceWith(next);
      root = next;
      root.classList.add('is-fresh');
      const message = drawMessage(root.dataset.status, root.dataset.time, root.dataset);
      if (message) notify(message);
    } catch {
      // Offline or server busy: keep the last state and try again on the next round.
    } finally {
      busy = false;
      schedule();
    }
  }

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') poll();
  });
  schedule();
  return { poll };
}

/** "Benachrichtigen" button: asks for permission on click; hidden where notifications are unavailable. */
export function setupNotifyButton({ document, Notification, registerWorker, activeLabel = '' }) {
  const line = document.querySelector('[data-notify]');
  if (!line || !Notification || Notification.permission === 'denied') return false;
  const button = line.querySelector('[data-notify-button]');
  const hint = line.querySelector('[data-notify-hint]');
  const showActive = () => {
    button.disabled = true;
    button.textContent = activeLabel;
    registerWorker();
  };
  line.hidden = false;
  if (Notification.permission === 'granted') { showActive(); return true; }
  button.addEventListener('click', async () => {
    const permission = await Notification.requestPermission();
    if (permission === 'granted') showActive();
    else { line.hidden = true; hint.textContent = ''; }
  });
  return true;
}

if (typeof window !== 'undefined' && document.querySelector('[data-lottery-watch]')) {
  const originalTitle = document.title;
  let worker = null;
  const registerWorker = () => {
    // Android Chrome shows notifications only through a service worker. This one only handles clicks on
    // them; it caches nothing and makes no requests.
    if (worker || !('serviceWorker' in navigator)) return;
    worker = navigator.serviceWorker.register(new URL('notify-sw.js', import.meta.url), { scope: new URL('./', import.meta.url).pathname }).catch(() => null);
  };
  const notify = async ({ title, body }) => {
    document.title = `● ${title} · ${originalTitle}`;
    navigator.vibrate?.([200, 100, 200]);
    if (!('Notification' in window) || Notification.permission !== 'granted') return;
    const registration = worker ? await worker : null;
    try {
      if (registration) await registration.showNotification(title, { body, tag: 'lostopf' });
      else new Notification(title, { body, tag: 'lostopf' });
    } catch {
      // The page itself already shows the new status; the title and vibration are the fallback.
    }
  };
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') document.title = originalTitle;
  });
  const watch = document.querySelector('[data-lottery-watch]');
  setupNotifyButton({ document, Notification: window.Notification, registerWorker, activeLabel: watch?.dataset.notifyActive });
  watchLotteryStatus({
    document,
    fetch: window.fetch.bind(window),
    parse: (html) => new DOMParser().parseFromString(html, 'text/html'),
    setTimeout: window.setTimeout.bind(window),
    notify,
    reload: () => window.location.reload(),
    url: window.location.pathname,
  });
}
