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

export function clockFormatter(timeZone, locale = 'de-DE') {
  const format = new Intl.DateTimeFormat(locale, {
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZone,
  });
  return (ms) => format.format(new Date(ms));
}

/** Offset between the server time (rendered into the page) and the local monotonic clock. */
export function serverClock(serverNowMs, localNowMs) {
  const offset = serverNowMs - localNowMs;
  return (localMs) => localMs + offset;
}

/** The Lostopf "next" block of a board: its slot and DJ (empty while not drawn), or null outside the Lostopf. */
export function drawInfo(board) {
  const el = board.querySelector('[data-draw-slot]');
  return el ? { el, slot: el.dataset.drawSlot, dj: el.dataset.drawDj } : null;
}

/** Whether the next DJ was drawn since the previous board: a name that this slot did not show before. */
export function freshDraw(previous, next) {
  if (!next || !next.dj) return false;
  return !(previous && previous.slot === next.slot && previous.dj === next.dj);
}

const SHUFFLE_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

/** Frame $i of $frames of the name reveal: letters settle from left to right, the rest is random. */
export function shuffleFrame(name, i, frames, random = Math.random) {
  const settled = Math.floor((name.length * i) / frames);
  return [...name].map((ch, k) => (k < settled || ch === ' ' ? ch : SHUFFLE_CHARS[Math.floor(random() * SHUFFLE_CHARS.length)])).join('');
}

/** Shows a fresh Lostopf draw: highlight, "FRISCH GEZOGEN" and, unless reduced motion is wanted, a name shuffle. */
export function revealDraw(info, { setTimeout, reducedMotion = false, random = Math.random, frames = 24, frameMs = 60, label = '' }) {
  const name = info.dj;
  const heading = info.el.querySelector('h2');
  const eyebrow = info.el.querySelector('.eyebrow');
  info.el.classList.add('is-drawn');
  if (eyebrow) eyebrow.textContent = label;
  if (!heading || reducedMotion) return;
  for (let i = 0; i <= frames; i++) {
    setTimeout(() => { heading.textContent = i === frames ? name : shuffleFrame(name, i, frames, random); }, i * frameMs);
  }
}

export function startLiveBoard({ document, fetch, setInterval, setTimeout, now = () => performance.now(), parse, onDraw = () => {} }) {
  const clockEl = document.getElementById('live-clock');
  const formatClock = clockFormatter(clockEl.dataset.tz, document.documentElement?.lang || 'de-DE');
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
      const before = drawInfo(board);
      board.replaceWith(next);
      board = next;
      const after = drawInfo(board);
      if (freshDraw(before, after)) onDraw(after);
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
    onDraw: (info) => revealDraw(info, {
      setTimeout: window.setTimeout.bind(window),
      reducedMotion: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
      label: info.el.dataset.freshLabel,
    }),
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
