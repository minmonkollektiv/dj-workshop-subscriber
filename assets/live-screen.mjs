// Projector helpers for the live view: keep the screen awake, toggle fullscreen and hide an idle pointer.

export const IDLE_MS = 3000;

/**
 * Holds a screen wake lock so the projector laptop does not dim or lock mid-set.
 * Browsers release the lock when the tab is hidden, so it is requested again when the page
 * becomes visible, and on the next click or key press if the browser refused it.
 */
export function keepScreenAwake({ navigator, document }) {
  if (!navigator.wakeLock) return { supported: false, held: () => false, ready: Promise.resolve() };
  let lock = null;
  let pending = null;
  const request = () => {
    if (lock || document.visibilityState !== 'visible') return Promise.resolve();
    pending ??= navigator.wakeLock.request('screen')
      .then((sentinel) => {
        lock = sentinel;
        sentinel.addEventListener('release', () => { lock = null; });
      })
      .catch(() => { /* Refused (battery saver, no HTTPS): retried on the next interaction. */ })
      .finally(() => { pending = null; });
    return pending;
  };
  document.addEventListener('visibilitychange', request);
  document.addEventListener('pointerdown', request);
  document.addEventListener('keydown', request);
  return { supported: true, held: () => lock !== null, ready: request() };
}

const isFullscreenKey = (event) => (event.key === 'f' || event.key === 'F') && !event.ctrlKey && !event.metaKey && !event.altKey;

/** Shows the fullscreen button where the browser allows it; the F key toggles as well. */
export function setupFullscreen({ document, button }) {
  const root = document.documentElement;
  if (!document.fullscreenEnabled || typeof root.requestFullscreen !== 'function') return false;
  const toggle = () => {
    const change = document.fullscreenElement ? document.exitFullscreen() : root.requestFullscreen();
    return Promise.resolve(change).catch(() => {});
  };
  const label = () => {
    const on = Boolean(document.fullscreenElement);
    button.textContent = on ? button.dataset.fullscreenExit : button.dataset.fullscreenEnter;
    button.setAttribute('aria-pressed', String(on));
  };
  button.addEventListener('click', toggle);
  document.addEventListener('keydown', (event) => { if (isFullscreenKey(event) && !event.repeat) toggle(); });
  document.addEventListener('fullscreenchange', label);
  label();
  button.hidden = false;
  return true;
}

/** Hides the pointer (and the fullscreen button) after a few seconds without mouse or keyboard input. */
export function hideIdleCursor({ document, setTimeout, clearTimeout, delay = IDLE_MS }) {
  const body = document.body;
  let timer = null;
  const wake = () => {
    body.classList.remove('live-idle');
    clearTimeout(timer);
    timer = setTimeout(() => body.classList.add('live-idle'), delay);
  };
  for (const type of ['pointermove', 'pointerdown', 'keydown']) document.addEventListener(type, wake);
  wake();
  return wake;
}
