import assert from 'node:assert/strict';
import { formatRemaining, clockFormatter, serverClock, startLiveBoard } from '../assets/live.mjs';

assert.equal(formatRemaining(754000), '12:34', 'minutes and seconds');
assert.equal(formatRemaining(3723000), '1:02:03', 'hours when needed');
assert.equal(formatRemaining(-1000), '00:00', 'never negative');

const serverNow = Date.UTC(2027, 0, 3, 9, 15, 0); // 10:15:00 in Berlin
assert.equal(clockFormatter('Europe/Berlin')(serverNow), '10:15:00', 'clock is shown in the workshop timezone');

const clock = serverClock(serverNow, 500);
assert.equal(clock(2500), serverNow + 2000, 'server clock advances with elapsed local time, not the device time');

// Minimal DOM stand-ins.
function makeBoard(nowMs, countdownTo) {
  const countdown = { textContent: '' };
  return {
    countdown,
    dataset: { now: String(nowMs), ...(countdownTo ? { countdownTo: String(countdownTo) } : {}) },
    querySelectorAll: () => [countdown],
    replaceWith(next) { doc.board = next; },
  };
}
const clockEl = { textContent: '', dataset: { tz: 'Europe/Berlin' } };
const doc = {
  board: makeBoard(serverNow, serverNow + 754000),
  location: { href: 'https://workshop.example.test/live.php' },
  getElementById(id) { return id === 'live-clock' ? clockEl : this.board; },
};

let local = 1000;
const timeouts = [];
const fetches = [];
const newServerNow = serverNow + 60000;
const replacement = makeBoard(newServerNow, newServerNow + 30000);
const live = startLiveBoard({
  document: doc,
  now: () => local,
  setInterval: () => {},
  setTimeout: (fn) => timeouts.push(fn),
  fetch: async (url, options) => { fetches.push({ url, options }); return { ok: true, text: async () => '<html></html>' }; },
  parse: () => ({ getElementById: () => replacement }),
});

assert.equal(clockEl.textContent, '10:15:00', 'clock starts at the server time');
assert.equal(doc.board.countdown.textContent, '12:34', 'countdown starts from the server time');

local += 4000;
live.tick();
assert.equal(clockEl.textContent, '10:15:04', 'clock ticks with elapsed time');
assert.equal(doc.board.countdown.textContent, '12:30', 'countdown ticks with elapsed time');

local += 754000;
live.tick();
live.tick();
assert.equal(timeouts.length, 1, 'reaching the end of the countdown queues exactly one refresh');
timeouts[0]();
await new Promise((resolve) => setTimeout(resolve, 0));
assert.equal(fetches.length, 1, 'refresh fetches the page once');
assert.equal(fetches[0].url, 'https://workshop.example.test/live.php', 'refresh stays on the same page');
assert.equal(fetches[0].options.cache, 'no-store', 'refresh bypasses the cache');
assert.equal(doc.board, replacement, 'refresh swaps in the new board');
assert.equal(clockEl.textContent, '10:16:00', 'refresh re-syncs the clock to the new server time');
assert.equal(replacement.countdown.textContent, '00:30', 'refresh re-syncs the countdown');

// A failed refresh keeps the current board and is not retried every second.
const before = doc.board;
const failedTimeouts = [];
let failedFetches = 0;
const failing = startLiveBoard({
  document: doc, now: () => local, setInterval: () => {}, setTimeout: (fn) => failedTimeouts.push(fn),
  fetch: async () => { failedFetches += 1; throw new Error('offline'); }, parse: () => null,
});
local += 31000;
failing.tick();
assert.equal(failedTimeouts.length, 1, 'expired countdown queues a refresh');
await failedTimeouts[0]();
assert.equal(failedFetches, 1, 'the refresh is attempted once');
assert.equal(doc.board, before, 'board is kept when the refresh fails');
failing.tick();
failing.tick();
assert.equal(failedTimeouts.length, 1, 'a failed refresh is left to the regular interval, not retried every tick');

console.log('Live board tests passed.');
