import assert from 'node:assert/strict';
import { IDLE_MS, hideIdleCursor, keepScreenAwake, setupFullscreen } from '../assets/live-screen.mjs';

function fakeDocument(extra = {}) {
  const listeners = {};
  const classes = new Set();
  return {
    listeners,
    classes,
    visibilityState: 'visible',
    addEventListener: (type, fn) => { (listeners[type] ??= []).push(fn); },
    emit: (type, event = {}) => (listeners[type] ?? []).map((fn) => fn(event)),
    body: { classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c) } },
    ...extra,
  };
}

function fakeSentinel() {
  const listeners = {};
  return { addEventListener: (type, fn) => { listeners[type] = fn; }, release: () => listeners.release?.() };
}

// --- Wake lock ---
{
  const document = fakeDocument();
  const sentinels = [];
  let requests = 0;
  const navigator = { wakeLock: { request: async (type) => { assert.equal(type, 'screen'); requests++; const s = fakeSentinel(); sentinels.push(s); return s; } } };
  const awake = keepScreenAwake({ navigator, document });
  await awake.ready;
  assert.equal(awake.held(), true, 'the screen wake lock is taken on start');
  await Promise.all(document.emit('pointerdown'));
  assert.equal(requests, 1, 'no second lock is requested while one is held');

  sentinels[0].release();
  document.visibilityState = 'hidden';
  await Promise.all(document.emit('visibilitychange'));
  assert.equal(awake.held(), false, 'the lock is gone after the browser released it');
  assert.equal(requests, 1, 'no lock is requested while the tab is hidden');

  document.visibilityState = 'visible';
  await Promise.all(document.emit('visibilitychange'));
  assert.equal(awake.held(), true, 'the lock is taken again when the page is visible again');
  assert.equal(requests, 2);
}
{
  const document = fakeDocument();
  let fail = true;
  const navigator = { wakeLock: { request: async () => { if (fail) throw new Error('NotAllowedError'); return fakeSentinel(); } } };
  const awake = keepScreenAwake({ navigator, document });
  await awake.ready;
  assert.equal(awake.held(), false, 'a refused lock does not throw');
  fail = false;
  await Promise.all(document.emit('keydown'));
  assert.equal(awake.held(), true, 'a refused lock is retried on the next key press');
}
{
  const awake = keepScreenAwake({ navigator: {}, document: fakeDocument() });
  assert.equal(awake.supported, false, 'browsers without the Wake Lock API are left alone');
}

// --- Fullscreen ---
{
  const calls = [];
  const document = fakeDocument({ fullscreenEnabled: true, fullscreenElement: null });
  document.documentElement = { requestFullscreen: async () => { calls.push('enter'); document.fullscreenElement = document.documentElement; } };
  document.exitFullscreen = async () => { calls.push('exit'); document.fullscreenElement = null; };
  const attrs = {};
  let click;
  const button = { hidden: true, textContent: '', dataset: { fullscreenEnter: 'Vollbild', fullscreenExit: 'Vollbild beenden' }, setAttribute: (k, v) => { attrs[k] = v; }, addEventListener: (type, fn) => { if (type === 'click') click = fn; } };

  assert.equal(setupFullscreen({ document, button }), true);
  assert.equal(button.hidden, false, 'the button is shown when fullscreen is available');
  assert.equal(attrs['aria-pressed'], 'false');

  await click();
  document.emit('fullscreenchange');
  assert.deepEqual(calls, ['enter']);
  assert.equal(button.textContent, 'Vollbild beenden', 'the label follows the fullscreen state');
  assert.equal(attrs['aria-pressed'], 'true');

  await Promise.all(document.emit('keydown', { key: 'f' }));
  assert.deepEqual(calls, ['enter', 'exit'], 'the F key toggles fullscreen');
  await Promise.all(document.emit('keydown', { key: 'f', metaKey: true }));
  await Promise.all(document.emit('keydown', { key: 'f', repeat: true }));
  assert.deepEqual(calls, ['enter', 'exit'], 'shortcuts with modifiers and key repeats are ignored');
}
{
  const button = { hidden: true };
  const document = fakeDocument({ fullscreenEnabled: false, documentElement: {} });
  assert.equal(setupFullscreen({ document, button }), false);
  assert.equal(button.hidden, true, 'the button stays hidden without fullscreen support');
}
{
  const document = fakeDocument({ fullscreenEnabled: true, fullscreenElement: null });
  document.documentElement = { requestFullscreen: () => Promise.reject(new Error('denied')) };
  let click;
  setupFullscreen({ document, button: { dataset: { fullscreenEnter: 'Vollbild', fullscreenExit: 'Vollbild beenden' }, setAttribute() {}, addEventListener: (t, fn) => { click = fn; } } });
  await click(); // must not reject
}

// --- Idle pointer ---
{
  const document = fakeDocument();
  const timers = new Map();
  let nextId = 1;
  const setTimeout = (fn, ms) => { assert.equal(ms, IDLE_MS); const id = nextId++; timers.set(id, fn); return id; };
  const clearTimeout = (id) => { timers.delete(id); };
  const runTimers = () => { const fns = [...timers.values()]; timers.clear(); fns.forEach((fn) => fn()); };

  hideIdleCursor({ document, setTimeout, clearTimeout });
  assert.equal(document.classes.has('live-idle'), false);
  runTimers();
  assert.equal(document.classes.has('live-idle'), true, 'the pointer is hidden after the idle delay');

  document.emit('pointermove');
  assert.equal(document.classes.has('live-idle'), false, 'moving the mouse shows the pointer again');
  assert.equal(timers.size, 1, 'only one idle timer runs at a time');
  document.emit('keydown');
  assert.equal(timers.size, 1, 'activity restarts the timer instead of adding one');
}

console.log('Live screen tests passed.');
