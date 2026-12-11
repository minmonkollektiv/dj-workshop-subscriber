import assert from 'node:assert/strict';
import { readSettings, spectrumLevels, smooth, driftLevel, createLevelSource, createStylePicker, ROTATE_MS, SCENES } from '../assets/live-visuals.mjs';

assert.deepEqual(readSettings({ visuals: '1', visualStyle: 'grooves', visualRotate: '1', mic: '1', micGain: '1.5' }), { enabled: true, mic: true, gain: 1.5, style: 'grooves', rotate: true }, 'settings are read from the board');
assert.deepEqual(readSettings({ visuals: '0', mic: '0', micGain: 'x' }), { enabled: false, mic: false, gain: 1, style: 'nebula', rotate: false }, 'invalid gain falls back to 100 %, missing style to Nebel, no rotation');

{
  // Rotation: starts with the selected style, switches to a different random style every 2 minutes.
  assert.equal(ROTATE_MS, 120000, 'styles rotate every two minutes');
  const randoms = [0, 0.99, 0.5];
  const pick = createStylePicker(() => randoms.shift() ?? 0.3);
  const rotating = { style: 'waves', rotate: true };
  assert.equal(pick(rotating, 1000), 'waves', 'rotation starts with the selected style');
  assert.equal(pick(rotating, 1000 + ROTATE_MS - 1), 'waves', 'the style is kept for two minutes');
  const first = pick(rotating, 1000 + ROTATE_MS);
  assert.ok(first !== 'waves' && Object.hasOwn(SCENES, first), 'after two minutes a different style is chosen');
  const second = pick(rotating, 1000 + 2 * ROTATE_MS);
  assert.ok(second !== first && Object.hasOwn(SCENES, second), 'each switch picks a style different from the current one');
  assert.equal(pick({ style: 'grid', rotate: false }, 1000 + 3 * ROTATE_MS), 'grid', 'without rotation the selected style is shown');
  assert.equal(pick({ style: 'pulse', rotate: true }, 1000 + 4 * ROTATE_MS), 'pulse', 'turning rotation back on starts with the selected style again');
  const seen = new Set();
  const always = createStylePicker();
  for (let i = 0; i < 400; i += 1) seen.add(always({ style: 'nebula', rotate: true }, i * ROTATE_MS));
  assert.equal(seen.size, Object.keys(SCENES).length, 'rotation reaches every style');
}
assert.equal(readSettings({ visualStyle: 'constructor' }).style, 'nebula', 'only own scene names are accepted');
assert.deepEqual(Object.keys(SCENES), ['nebula', 'waves', 'particles', 'grooves', 'bars', 'orbits', 'grid', 'aurora', 'lissajous', 'pulse'], 'scenes match LIVE_VISUAL_STYLES in lib.php');

// Every scene draws with and without a microphone spectrum, stays on screen and stays faint.
function recordingContext() {
  const alphas = [];
  const coords = [];
  const record = (k, args) => { if (['moveTo', 'lineTo', 'arc', 'fillRect'].includes(k)) coords.push(args[0], args[1]); };
  const target = {};
  const ctx = new Proxy(target, {
    get: (o, k) => (k in o ? o[k] : (...args) => { record(k, args); return k.startsWith('create') && k.endsWith('Gradient') ? { addColorStop: (_, c) => alphas.push(c) } : undefined; }),
    set: (o, k, v) => { o[k] = v; if ((k === 'strokeStyle' || k === 'fillStyle') && typeof v === 'string') alphas.push(v); return true; },
  });
  return { ctx, alphas, coords };
}
for (const [name, create] of Object.entries(SCENES)) {
  for (const bytes of [null, new Uint8Array(128).fill(255)]) {
    let seed = 0.37;
    const draw = create(() => { seed = (seed * 9301 + 49297) % 233280 / 233280; return seed; });
    const { ctx, alphas, coords } = recordingContext();
    for (let t = 0; t < 30; t += 0.5) draw(ctx, { t, width: 1600, height: 900, unit: 900, level: 1, bass: 1, bytes, gain: 4 });
    assert.ok(coords.length > 0, `${name} draws something`);
    assert.ok(coords.every(Number.isFinite), `${name} produces finite coordinates`);
    const maxAlpha = Math.max(...alphas.map((c) => Number(/,([\d.]+)\)$/.exec(c)?.[1] ?? 0)));
    assert.ok(maxAlpha > 0 && maxAlpha <= 0.45, `${name} stays faint even at full level (max alpha ${maxAlpha})`);
  }
}

assert.deepEqual(spectrumLevels(new Uint8Array(0), 1), { level: 0, bass: 0 }, 'empty spectrum is silent');
const loudBass = new Uint8Array(128);
loudBass.fill(255, 0, 10);
const quiet = spectrumLevels(loudBass, 1);
assert.equal(quiet.bass, 1, 'full bass bins give full bass level');
assert.ok(quiet.level < 0.1, 'overall level averages all bins');
assert.ok(spectrumLevels(loudBass, 4).level > quiet.level, 'a higher mic gain raises the level');
assert.equal(spectrumLevels(new Uint8Array(128).fill(200), 4).level, 1, 'levels are capped at 1');

assert.ok(smooth(0, 1) > 0 && smooth(0, 1) < 1 && smooth(1, 0) < 1 && smooth(1, 0) > 0, 'smoothing moves part of the way towards the target');
assert.ok(smooth(0, 1) - 0 > 1 - smooth(1, 0), 'rises faster than it falls');

for (let s = 0; s < 600; s += 7) {
  const v = driftLevel(s, [0.1, 0.5, 0.9]);
  assert.ok(v >= 0.05 && v <= 0.4, 'drift stays calm without a microphone');
}
assert.ok(Math.abs(driftLevel(10, [0.3, 0.6, 0.2]) - driftLevel(10.1, [0.3, 0.6, 0.2])) < 0.01, 'drift changes slowly');

// Fake browser audio.
function fakeAudio({ state = 'running', bytes = 180 } = {}) {
  const log = { getUserMedia: 0, stopped: 0, closed: 0, resumed: 0 };
  class FakeContext {
    constructor() { this.state = state; }
    createAnalyser() { return { frequencyBinCount: 64, getByteFrequencyData: (b) => b.fill(bytes) }; }
    createMediaStreamSource() { return { connect() {} }; }
    resume() { log.resumed += 1; this.state = 'running'; }
    close() { log.closed += 1; }
  }
  const mediaDevices = {
    getUserMedia: async () => { log.getUserMedia += 1; return { getTracks: () => [{ stop: () => { log.stopped += 1; } }] }; },
  };
  return { log, mediaDevices, AudioContext: FakeContext };
}
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
const on = { enabled: true, mic: true, gain: 1 };

{
  const { log, mediaDevices, AudioContext } = fakeAudio();
  const source = createLevelSource({ mediaDevices, AudioContext });
  assert.equal(source.status(), 'random', 'starts with random drift');
  source.update(on);
  source.update(on);
  await settle();
  assert.equal(log.getUserMedia, 1, 'the microphone is requested once');
  assert.equal(source.status(), 'mic', 'uses the microphone once it is open');
  const sample = source.sample(1, 1);
  assert.ok(sample.level > 0.6 && sample.bytes, 'microphone sample reflects the spectrum');
  source.update({ ...on, mic: false });
  assert.equal(log.stopped, 1, 'turning the microphone off stops the audio track');
  assert.equal(log.closed, 1, 'turning the microphone off closes the audio context');
  assert.equal(source.status(), 'random', 'falls back to random drift');
  source.update({ ...on, enabled: false, mic: true });
  assert.equal(log.getUserMedia, 1, 'disabled visuals do not request the microphone');
}

{
  const { log, mediaDevices, AudioContext } = fakeAudio({ state: 'suspended' });
  const source = createLevelSource({ mediaDevices, AudioContext });
  source.update(on);
  await settle();
  assert.equal(source.status(), 'mic-blocked', 'a suspended audio context waits for a click');
  assert.equal(source.sample(1, 1).bytes, null, 'drifts while the microphone is blocked');
  source.resume();
  assert.equal(log.resumed, 1, 'a click resumes the audio context');
  assert.equal(source.status(), 'mic', 'listens after the click');
}

{
  const denied = { getUserMedia: async () => { throw new Error('NotAllowedError'); } };
  let requests = 0;
  const counting = { getUserMedia: (...args) => { requests += 1; return denied.getUserMedia(...args); } };
  const source = createLevelSource({ mediaDevices: counting, AudioContext: fakeAudio().AudioContext });
  source.update(on);
  await settle();
  source.update(on);
  await settle();
  assert.equal(requests, 1, 'a refused microphone is not requested again');
  const sample = source.sample(5, 1);
  assert.ok(sample.level >= 0.05 && sample.level <= 0.4 && sample.bytes === null, 'refused microphone falls back to random drift');
  source.update({ ...on, mic: false });
  source.update(on);
  await settle();
  assert.equal(requests, 2, 'turning the microphone off and on asks again');
}

{
  const source = createLevelSource({ mediaDevices: undefined, AudioContext: undefined });
  source.update(on);
  assert.equal(source.status(), 'random', 'without microphone support the visuals drift at random');
}

console.log('Live visuals tests passed.');
