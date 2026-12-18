import assert from 'node:assert/strict';
import { drawMessage, setupNotifyButton, watchLotteryStatus, POLL_MS } from '../assets/manage-status.mjs';

const noticeCopy = { nextTitle: 'Du wurdest gezogen!', nextBody: 'Du bist als Nächstes dran · %s Uhr. Sei rechtzeitig an den Decks.', playingTitle: 'Du bist jetzt dran!', playingBody: 'Dein Slot läuft. Ab an die Decks.' };
assert.deepEqual(drawMessage('next', '10:40', noticeCopy), { title: 'Du wurdest gezogen!', body: 'Du bist als Nächstes dran · 10:40 Uhr. Sei rechtzeitig an den Decks.' }, 'a draw announces the slot time from the page catalog');
assert.equal(drawMessage('playing', '10:40', noticeCopy).title, 'Du bist jetzt dran!', 'the slot start is announced too');
assert.equal(drawMessage('pool', ''), null, 'no notification while still in the pool');
assert.equal(drawMessage('played', '10:40'), null, 'no notification after the slot');

// Minimal DOM stand-ins: a watched block with a state, a page that renders a block per state.
function block(status, time = '') {
  const el = {
    dataset: { state: `${status}|${time}`, status, time, ...noticeCopy },
    classes: new Set(),
    classList: { add: (c) => el.classes.add(c) },
    replaceWith(next) { doc.root = next; },
  };
  return el;
}
const listeners = {};
const doc = {
  root: block('pool'),
  visibilityState: 'visible',
  querySelector(sel) { return sel === '[data-lottery-watch]' ? this.root : null; },
  addEventListener(type, fn) { listeners[type] = fn; },
};
let served = block('pool');
const fetched = [];
const timers = [];
const notified = [];
let reloads = 0;
const watcher = watchLotteryStatus({
  document: doc,
  fetch: async (url, options) => { fetched.push({ url, options }); return { ok: true, text: async () => 'html' }; },
  parse: () => ({ querySelector: () => served }),
  setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
  notify: (message) => notified.push(message),
  reload: () => { reloads++; },
  url: '/manage.php',
});
assert.ok(watcher, 'the watcher starts when the page shows a Lostopf entry');
assert.equal(timers.length, 1, 'one poll is scheduled');
assert.equal(timers[0].ms, POLL_MS, 'polls every 30 seconds');

await watcher.poll();
assert.deepEqual(fetched[0], { url: '/manage.php', options: { cache: 'no-store', credentials: 'same-origin' } }, 'fetches the page itself, same origin, no token in the URL');
assert.equal(notified.length, 0, 'an unchanged state is not announced');

served = block('next', '10:40');
await watcher.poll();
assert.equal(doc.root, served, 'the new status block replaces the old one');
assert.ok(doc.root.classes.has('is-fresh'), 'the new block is highlighted');
assert.deepEqual(notified, [drawMessage('next', '10:40', served.dataset)], 'a draw triggers one notification');

await watcher.poll();
assert.equal(notified.length, 1, 'the same state is not announced twice');

served = null;
await watcher.poll();
assert.equal(reloads, 1, 'a removed entry reloads the page instead of showing a stale block');

const before = fetched.length;
listeners.visibilitychange();
await new Promise((resolve) => setImmediate(resolve));
assert.equal(fetched.length, before + 1, 'returning to the tab polls right away');

// A failed request keeps the current block.
served = block('playing', '10:40');
const failing = watchLotteryStatus({
  document: { ...doc, root: block('next', '10:40'), querySelector(sel) { return sel === '[data-lottery-watch]' ? this.root : null; }, addEventListener() {} },
  fetch: async () => { throw new Error('offline'); },
  parse: () => ({ querySelector: () => served }),
  setTimeout: () => 1,
  notify: () => assert.fail('nothing to announce when offline'),
  reload: () => assert.fail('no reload when offline'),
  url: '/manage.php',
});
await failing.poll();

assert.equal(watchLotteryStatus({ document: { querySelector: () => null } }), null, 'no watcher without a Lostopf entry');

// Notify button.
function notifyLine() {
  const handlers = {};
  const button = { disabled: false, textContent: 'Benachrichtigen', addEventListener: (t, fn) => { handlers[t] = fn; } };
  const hint = { textContent: 'x' };
  const line = { hidden: true, querySelector: (sel) => (sel === '[data-notify-button]' ? button : hint) };
  return { line, button, handlers, document: { querySelector: (sel) => (sel === '[data-notify]' ? line : null) } };
}
let ui = notifyLine();
assert.equal(setupNotifyButton({ document: ui.document, Notification: undefined, registerWorker() {} }), false, 'no button without notification support');
assert.equal(ui.line.hidden, true, 'the line stays hidden without support');
assert.equal(setupNotifyButton({ document: ui.document, Notification: { permission: 'denied' }, registerWorker() {} }), false, 'no button after the permission was denied');

ui = notifyLine();
let registered = 0;
assert.ok(setupNotifyButton({ document: ui.document, Notification: { permission: 'default', requestPermission: async () => 'granted' }, registerWorker: () => { registered++; }, activeLabel: 'Benachrichtigung aktiv' }));
assert.equal(ui.line.hidden, false, 'the button is shown where notifications work');
assert.equal(registered, 0, 'nothing is registered before the click');
await ui.handlers.click();
assert.equal(ui.button.disabled, true, 'after granting, the button shows the active state');
assert.equal(registered, 1, 'the notification worker is registered only after permission');

ui = notifyLine();
setupNotifyButton({ document: ui.document, Notification: { permission: 'default', requestPermission: async () => 'denied' }, registerWorker: () => assert.fail('no worker without permission') });
await ui.handlers.click();
assert.equal(ui.line.hidden, true, 'a refusal hides the offer');

console.log('Manage status tests passed.');
