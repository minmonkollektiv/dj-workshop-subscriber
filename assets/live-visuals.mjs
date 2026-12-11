// Abstract background visuals for the live view.
// With a microphone they react to the music; otherwise they drift slowly at random.
// Microphone audio is only analysed in the browser (Web Audio AnalyserNode): it is never recorded,
// stored or sent anywhere.

const clamp01 = (v) => Math.min(1, Math.max(0, v));

/** Settings rendered by live.php as data attributes on #live-board (re-read after every refresh). */
export function readSettings(dataset) {
  return {
    enabled: dataset.visuals === '1',
    mic: dataset.mic === '1',
    gain: Number(dataset.micGain) > 0 ? Number(dataset.micGain) : 1,
    style: Object.hasOwn(SCENES, dataset.visualStyle ?? '') ? dataset.visualStyle : 'nebula',
    rotate: dataset.visualRotate === '1',
  };
}

/** Overall and bass loudness (0..1) from analyser frequency bytes, scaled by the admin's mic gain. */
export function spectrumLevels(bytes, gain) {
  const n = bytes.length;
  if (!n) return { level: 0, bass: 0 };
  const bassEnd = Math.max(1, Math.floor(n * 0.08));
  let all = 0;
  let bass = 0;
  for (let i = 0; i < n; i += 1) {
    all += bytes[i];
    if (i < bassEnd) bass += bytes[i];
  }
  return { level: clamp01((all / n / 255) * gain), bass: clamp01((bass / bassEnd / 255) * gain) };
}

/** Fast rise, slow fall: beats punch in, calm sections fade out gently. */
export function smooth(previous, next, attack = 0.45, release = 0.04) {
  return previous + (next - previous) * (next > previous ? attack : release);
}

/** Calm pseudo-random level between 0.05 and 0.4 from slow layered sines; used without a microphone. */
export function driftLevel(seconds, seeds) {
  let sum = 0;
  seeds.forEach((seed, i) => { sum += Math.sin(seconds * (0.05 + 0.03 * i) + seed * Math.PI * 2); });
  return 0.05 + 0.35 * ((sum / seeds.length + 1) / 2);
}

async function openMicrophone(mediaDevices, AudioContextCtor) {
  const stream = await mediaDevices.getUserMedia({
    audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false },
  });
  const context = new AudioContextCtor();
  const analyser = context.createAnalyser();
  analyser.fftSize = 256;
  analyser.smoothingTimeConstant = 0.6;
  context.createMediaStreamSource(stream).connect(analyser);
  const bytes = new Uint8Array(analyser.frequencyBinCount);
  return {
    context,
    read() { analyser.getByteFrequencyData(bytes); return bytes; },
    close() { stream.getTracks().forEach((track) => track.stop()); context.close(); },
  };
}

/**
 * Picks the level source: the microphone when enabled and allowed, random drift otherwise.
 * A refused or missing microphone is not asked for again until the admin turns it off and on.
 */
export function createLevelSource({ mediaDevices, AudioContext, random = Math.random }) {
  const seeds = [random(), random(), random()];
  let mic = null;
  let opening = false;
  let failed = false;

  return {
    update(settings) {
      const wanted = settings.enabled && settings.mic;
      if (!wanted) {
        if (mic) { mic.close(); mic = null; }
        if (!settings.mic) failed = false;
        return;
      }
      if (mic || opening || failed) return;
      if (!mediaDevices?.getUserMedia || !AudioContext) { failed = true; return; }
      opening = true;
      openMicrophone(mediaDevices, AudioContext)
        .then((opened) => { mic = opened; })
        .catch(() => { failed = true; })
        .finally(() => { opening = false; });
    },
    /** 'mic' when listening, 'mic-blocked' when the browser waits for a click, otherwise 'random'. */
    status() {
      if (!mic) return 'random';
      return mic.context.state === 'running' ? 'mic' : 'mic-blocked';
    },
    resume() { if (mic && mic.context.state !== 'running') mic.context.resume(); },
    sample(seconds, gain) {
      if (this.status() === 'mic') {
        const bytes = mic.read();
        return { ...spectrumLevels(bytes, gain), bytes };
      }
      const level = driftLevel(seconds, seeds);
      return { level, bass: level, bytes: null };
    },
  };
}

const LIME = '216,243,106';
const ORANGE = '255,135,94';

// Scenes. Each one is created with a random source and returns draw(ctx, frame), where frame holds
// t (seconds), width, height, unit (shorter side), level and bass (0..1), bytes (spectrum or null)
// and gain. All of them stay faint: the DJ names in front must remain easy to read.

/** Nebel: soft lime and orange clouds drifting, with a faint ring rippling in the middle. */
function nebula(random) {
  const blobs = Array.from({ length: 4 }, (_, i) => ({
    phaseX: random() * Math.PI * 2,
    phaseY: random() * Math.PI * 2,
    speedX: 0.025 + random() * 0.03,
    speedY: 0.02 + random() * 0.03,
    color: i % 2 ? ORANGE : LIME,
    size: 0.2 + i * 0.05,
  }));
  return (ctx, f) => {
    ctx.globalCompositeOperation = 'lighter';
    for (const blob of blobs) {
      const x = f.width * (0.5 + 0.4 * Math.sin(f.t * blob.speedX * 6 + blob.phaseX));
      const y = f.height * (0.5 + 0.35 * Math.sin(f.t * blob.speedY * 6 + blob.phaseY));
      const radius = f.unit * blob.size * (1 + f.bass * 0.7);
      const gradient = ctx.createRadialGradient(x, y, 0, x, y, radius);
      gradient.addColorStop(0, `rgba(${blob.color},${0.07 + f.level * 0.16})`);
      gradient.addColorStop(1, `rgba(${blob.color},0)`);
      ctx.fillStyle = gradient;
      ctx.fillRect(x - radius, y - radius, radius * 2, radius * 2);
    }
    ctx.globalCompositeOperation = 'source-over';
    const points = 96;
    const base = f.unit * 0.3 * (1 + f.bass * 0.2);
    ctx.beginPath();
    for (let i = 0; i <= points; i += 1) {
      const angle = (i / points) * Math.PI * 2;
      const r = base * (1 + 0.04 * Math.sin(angle * 5 + f.t * 0.4) + 0.18 * spectrumAt(f, (i % points) / points * 0.5));
      const x = f.width / 2 + r * Math.cos(angle + f.t * 0.05);
      const y = f.height / 2 + r * Math.sin(angle + f.t * 0.05);
      if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
    }
    ctx.strokeStyle = `rgba(${LIME},${0.05 + f.level * 0.14})`;
    ctx.lineWidth = Math.max(1, f.unit / 900);
    ctx.stroke();
  };
}

/** Wellen: a few long lines flowing across the lower half, swelling with the music. */
function waves(random) {
  const lines = Array.from({ length: 5 }, (_, i) => ({
    y: 0.5 + i * 0.09,
    phase: random() * Math.PI * 2,
    speed: 0.25 + random() * 0.3,
    freq: 2 + random() * 2,
    color: i % 2 ? ORANGE : LIME,
  }));
  return (ctx, f) => {
    const steps = 120;
    lines.forEach((line, n) => {
      const amp = f.unit * (0.025 + 0.06 * f.level) * (1 + n * 0.15);
      ctx.beginPath();
      for (let i = 0; i <= steps; i += 1) {
        const p = i / steps;
        const ripple = 0.5 * spectrumAt(f, p * 0.6);
        const y = f.height * line.y + amp * (Math.sin(p * Math.PI * line.freq + f.t * line.speed + line.phase) + ripple);
        if (i === 0) ctx.moveTo(0, y); else ctx.lineTo(p * f.width, y);
      }
      ctx.strokeStyle = `rgba(${line.color},${0.06 + f.level * 0.14})`;
      ctx.lineWidth = Math.max(1, f.unit / 700);
      ctx.stroke();
    });
  };
}

/** Partikel: small dots rising slowly like dust in a light beam; they glow on the bass. */
function particles(random) {
  const dots = Array.from({ length: 110 }, () => ({
    x: random(), y: random(), speed: 0.004 + random() * 0.01, sway: random() * Math.PI * 2, size: 0.6 + random() * 1.4,
    color: random() < 0.75 ? LIME : ORANGE,
  }));
  let last = null;
  return (ctx, f) => {
    const dt = last === null ? 0 : Math.min(0.1, Math.max(0, f.t - last));
    last = f.t;
    for (const dot of dots) {
      dot.y -= dot.speed * dt * (1 + f.level * 3);
      if (dot.y < -0.02) { dot.y = 1.02; dot.x = random(); }
      const x = (dot.x + 0.02 * Math.sin(f.t * 0.3 + dot.sway)) * f.width;
      const radius = dot.size * (f.unit / 600) * (1 + f.bass * 1.5);
      ctx.beginPath();
      ctx.arc(x, dot.y * f.height, radius, 0, Math.PI * 2);
      ctx.fillStyle = `rgba(${dot.color},${0.12 + f.level * 0.3})`;
      ctx.fill();
    }
  };
}

/** Rillen: record grooves; arcs turn at different speeds around the centre and lengthen with the spectrum. */
function grooves(random) {
  const rings = Array.from({ length: 16 }, (_, i) => ({
    radius: 0.1 + i * 0.024, phase: random() * Math.PI * 2, speed: (random() < 0.5 ? -1 : 1) * (0.03 + random() * 0.08),
  }));
  return (ctx, f) => {
    ctx.lineWidth = Math.max(1, f.unit / 800);
    rings.forEach((ring, i) => {
      const start = ring.phase + f.t * ring.speed;
      const length = Math.PI * (0.25 + 1.1 * spectrumAt(f, i / rings.length * 0.5));
      ctx.beginPath();
      ctx.arc(f.width / 2, f.height / 2, f.unit * ring.radius, start, start + length);
      ctx.strokeStyle = `rgba(${i % 5 === 4 ? ORANGE : LIME},${0.04 + f.level * 0.1})`;
      ctx.stroke();
    });
  };
}

/** Spektrum: thin equalizer bars along the bottom edge. */
function bars() {
  const count = 48;
  return (ctx, f) => {
    const gap = f.width / count;
    for (let i = 0; i < count; i += 1) {
      const value = f.bytes ? spectrumAt(f, (i / count) * 0.7) : f.level * (0.5 + 0.5 * Math.sin(i * 0.7 + f.t * 0.8));
      const barHeight = f.height * 0.04 + f.height * 0.22 * value;
      ctx.fillStyle = `rgba(${i % 6 === 5 ? ORANGE : LIME},${0.05 + f.level * 0.12})`;
      ctx.fillRect(i * gap + gap * 0.3, f.height - barHeight, gap * 0.4, barHeight);
    }
  };
}

/** Orbits: small dots circling the centre on tilted ellipses. */
function orbits(random) {
  const dots = Array.from({ length: 40 }, (_, i) => ({
    radius: 0.12 + random() * 0.36, tilt: 0.45 + random() * 0.4, phase: random() * Math.PI * 2,
    speed: (0.04 + random() * 0.08) * (i % 2 ? 1 : -1), size: 0.8 + random() * 1.6, color: random() < 0.8 ? LIME : ORANGE,
  }));
  let angle = 0;
  let last = null;
  return (ctx, f) => {
    const dt = last === null ? 0 : Math.min(0.1, Math.max(0, f.t - last));
    last = f.t;
    angle += dt * (1 + f.level * 2.5);
    for (const dot of dots) {
      const a = dot.phase + angle * dot.speed * 6;
      const x = f.width / 2 + Math.cos(a) * f.unit * dot.radius * 1.5;
      const y = f.height / 2 + Math.sin(a) * f.unit * dot.radius * dot.tilt;
      ctx.beginPath();
      ctx.arc(x, y, dot.size * (f.unit / 600) * (1 + f.bass), 0, Math.PI * 2);
      ctx.fillStyle = `rgba(${dot.color},${0.1 + f.level * 0.28})`;
      ctx.fill();
    }
  };
}

/** Raster: a dot grid with waves rippling outward from the centre. */
function grid() {
  return (ctx, f) => {
    const step = f.unit / 14;
    const cx = f.width / 2;
    const cy = f.height / 2;
    for (let y = step / 2; y < f.height; y += step) {
      for (let x = step / 2; x < f.width; x += step) {
        const distance = Math.hypot(x - cx, y - cy) / f.unit;
        const wave = 0.5 + 0.5 * Math.sin(distance * 9 - f.t * 0.9);
        ctx.beginPath();
        ctx.arc(x, y, (f.unit / 700) * (0.6 + 2.2 * wave * (0.4 + f.bass)), 0, Math.PI * 2);
        ctx.fillStyle = `rgba(${LIME},${0.05 + wave * (0.07 + f.level * 0.15)})`;
        ctx.fill();
      }
    }
  };
}

/** Polarlicht: soft light curtains swaying along the top edge. */
function aurora(random) {
  const curtains = Array.from({ length: 3 }, (_, i) => ({
    phase: random() * Math.PI * 2, freq: 1.5 + random() * 2, speed: 0.15 + random() * 0.2, depth: 0.22 + i * 0.07, color: i === 1 ? ORANGE : LIME,
  }));
  return (ctx, f) => {
    const steps = 60;
    for (const curtain of curtains) {
      const gradient = ctx.createLinearGradient(0, 0, 0, f.height * (curtain.depth + 0.15));
      gradient.addColorStop(0, `rgba(${curtain.color},${0.05 + f.level * 0.12})`);
      gradient.addColorStop(1, `rgba(${curtain.color},0)`);
      ctx.beginPath();
      ctx.moveTo(0, 0);
      for (let i = 0; i <= steps; i += 1) {
        const p = i / steps;
        const sway = Math.sin(p * Math.PI * curtain.freq + f.t * curtain.speed + curtain.phase);
        ctx.lineTo(p * f.width, f.height * (curtain.depth + 0.06 * sway) * (1 + f.bass * 0.4));
      }
      ctx.lineTo(f.width, 0);
      ctx.closePath();
      ctx.fillStyle = gradient;
      ctx.fill();
    }
  };
}

/** Lissajous: a slowly morphing loop figure in the middle. */
function lissajous(random) {
  const phase = random() * Math.PI * 2;
  return (ctx, f) => {
    const points = 360;
    const a = 3;
    const b = 2 + 0.5 * Math.sin(f.t * 0.03 + phase);
    const size = f.unit * 0.32 * (1 + f.bass * 0.15);
    ctx.beginPath();
    for (let i = 0; i <= points; i += 1) {
      const s = (i / points) * Math.PI * 2;
      const x = f.width / 2 + size * 1.4 * Math.sin(a * s + f.t * 0.1);
      const y = f.height / 2 + size * Math.sin(b * s);
      if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
    }
    ctx.strokeStyle = `rgba(${LIME},${0.05 + f.level * 0.13})`;
    ctx.lineWidth = Math.max(1, f.unit / 900);
    ctx.stroke();
  };
}

/** Puls: rings expanding from the centre, on the beat with a microphone or calmly every few seconds. */
function pulse() {
  const rings = [];
  let last = null;
  let lastSpawn = -Infinity;
  return (ctx, f) => {
    const dt = last === null ? 0 : Math.min(0.1, Math.max(0, f.t - last));
    last = f.t;
    if (f.t - lastSpawn > 3.5 - 2.5 * f.bass) {
      lastSpawn = f.t;
      rings.push({ radius: 0, color: rings.length % 4 === 3 ? ORANGE : LIME });
    }
    for (const ring of rings) ring.radius += dt * 0.08 * (1 + f.level);
    while (rings.length && rings[0].radius > 0.75) rings.shift();
    ctx.lineWidth = Math.max(1, f.unit / 800);
    for (const ring of rings) {
      ctx.beginPath();
      ctx.arc(f.width / 2, f.height / 2, ring.radius * f.unit, 0, Math.PI * 2);
      ctx.strokeStyle = `rgba(${ring.color},${(0.05 + f.level * 0.15) * (1 - ring.radius / 0.75)})`;
      ctx.stroke();
    }
  };
}

/** Spectrum value (0..1) at a relative position, or the overall level without a microphone. */
function spectrumAt(f, position) {
  if (!f.bytes) return f.level;
  return f.bytes[Math.min(f.bytes.length - 1, Math.floor(position * f.bytes.length))] / 255 * Math.min(1, f.gain);
}

export const ROTATE_MS = 2 * 60 * 1000;

/**
 * Chooses the scene to draw. With rotation on, it starts with the selected style and switches to a
 * random different style every ROTATE_MS; with rotation off it always returns the selected style.
 */
export function createStylePicker(random = Math.random) {
  let current = null;
  let since = 0;
  return (settings, nowMs) => {
    if (!settings.rotate) { current = null; return settings.style; }
    if (current === null) {
      current = settings.style;
      since = nowMs;
    } else if (nowMs - since >= ROTATE_MS) {
      const others = Object.keys(SCENES).filter((name) => name !== current);
      current = others[Math.floor(random() * others.length)];
      since = nowMs;
    }
    return current;
  };
}

export const SCENES = { nebula, waves, particles, grooves, bars, orbits, grid, aurora, lissajous, pulse };

export function startVisuals({ window, document, canvas, hint, getSettings }) {
  const ctx = canvas.getContext('2d');
  const source = createLevelSource({ mediaDevices: window.navigator.mediaDevices, AudioContext: window.AudioContext });
  const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  const speed = reduceMotion ? 0.3 : 1;
  let scene = null;
  let style = null;
  const pickStyle = createStylePicker();
  let level = 0;
  let bass = 0;
  let width = 0;
  let height = 0;

  const resize = () => {
    const dpr = Math.min(window.devicePixelRatio || 1, 1.5);
    width = canvas.width = Math.round(window.innerWidth * dpr);
    height = canvas.height = Math.round(window.innerHeight * dpr);
  };
  resize();
  window.addEventListener('resize', resize);
  const resume = () => source.resume();
  document.addEventListener('pointerdown', resume);
  document.addEventListener('keydown', resume);

  const frame = (ms) => {
    window.requestAnimationFrame(frame);
    const settings = getSettings();
    source.update(settings);
    canvas.hidden = !settings.enabled;
    hint.hidden = !settings.enabled || source.status() !== 'mic-blocked';
    if (!settings.enabled) { style = null; return; }
    const nextStyle = pickStyle(settings, ms);
    if (nextStyle !== style) {
      // No clearRect: the motion trails below fade the previous scene out smoothly.
      style = nextStyle;
      scene = SCENES[style](Math.random);
    }
    const t = (ms / 1000) * speed;
    const sample = source.sample(t, settings.gain);
    level = smooth(level, sample.level);
    bass = smooth(bass, sample.bass);
    // Motion trails: fade the previous frame instead of clearing it.
    ctx.globalCompositeOperation = 'source-over';
    ctx.fillStyle = 'rgba(16,18,16,0.16)';
    ctx.fillRect(0, 0, width, height);
    scene(ctx, { t, width, height, unit: Math.min(width, height), level, bass, bytes: sample.bytes, gain: settings.gain });
  };
  window.requestAnimationFrame(frame);
  return source;
}
