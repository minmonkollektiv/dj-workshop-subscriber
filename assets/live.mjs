// Projector view: ticks the clock and countdown between refreshes and re-syncs both to the server time.
// The device clock is only used to measure elapsed time, never as the source of the current time.

import { readSettings, startVisuals } from './live-visuals.mjs';
import { hideIdleCursor, keepScreenAwake, setupFullscreen } from './live-screen.mjs';

export const REFRESH_MS = 15000;

export function formatRemaining(ms) {
  const total = Math.max(0, Math.floor(ms / 1000));
  const h = Math.floor(total / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  const pad = (n) => String(n).padStart(2, '0');
  return h > 0 ? `${h}:${pad(m)}:${pad(s)}` : `${pad(m)}:${pad(s)}`;
}

export function clockFormatter(timeZone) {
  const format = new Intl.DateTimeFormat('de-DE', {
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZone,
  });
  return (ms) => format.format(new Date(ms));
}

/** Offset between the server time (rendered into the page) and the local monotonic clock. */
export function serverClock(serverNowMs, localNowMs) {
  const offset = serverNowMs - localNowMs;
  return (localMs) => localMs + offset;
}

export function startLiveBoard({ document, fetch, setInterval, setTimeout, now = () => performance.now(), parse }) {
  const clockEl = document.getElementById('live-clock');
  const formatClock = clockFormatter(clockEl.dataset.tz);
  let board = document.getElementById('live-board');
  let clock = serverClock(Number(board.dataset.now), now());
  let refreshing = false;
  // The board whose countdown already triggered a refresh. If that refresh fails, the regular
  // interval retries instead of hammering the server every second.
  let expiredBoard = null;

  const tick = () => {
    const serverNow = clock(now());
    clockEl.textContent = formatClock(serverNow);
    const target = Number(board.dataset.countdownTo);
    if (!target) return;
    const remaining = target - serverNow;
    board.querySelectorAll('[data-countdown]').forEach((el) => { el.textContent = formatRemaining(remaining); });
    if (remaining <= 0 && expiredBoard !== board) {
      expiredBoard = board;
      setTimeout(refresh, 1000);
    }
  };

  async function refresh() {
    if (refreshing) return;
    refreshing = true;
    try {
      const response = await fetch(document.location.href, { cache: 'no-store', credentials: 'same-origin' });
      if (!response.ok) return;
      const next = parse(await response.text()).getElementById('live-board');
      if (!next) return;
      board.replaceWith(next);
      board = next;
      clock = serverClock(Number(board.dataset.now), now());
      tick();
    } catch {
      // Keep showing the last board; the next interval tries again.
    } finally {
      refreshing = false;
    }
  }

  tick();
  setInterval(tick, 1000);
  setInterval(refresh, REFRESH_MS);
  return { tick, refresh };
}

if (typeof document !== 'undefined' && document.getElementById('live-board')) {
  startLiveBoard({
    document,
    fetch: window.fetch.bind(window),
    setInterval: window.setInterval.bind(window),
    setTimeout: window.setTimeout.bind(window),
    parse: (html) => new DOMParser().parseFromString(html, 'text/html'),
  });
  startVisuals({
    window,
    document,
    canvas: document.getElementById('live-visuals'),
    hint: document.getElementById('live-visuals-hint'),
    getSettings: () => readSettings(document.getElementById('live-board').dataset),
  });
  keepScreenAwake({ navigator: window.navigator, document });
  setupFullscreen({ document, button: document.getElementById('live-fullscreen') });
  hideIdleCursor({ document, setTimeout: window.setTimeout.bind(window), clearTimeout: window.clearTimeout.bind(window) });
}
