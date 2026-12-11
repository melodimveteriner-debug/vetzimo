// Cihazda çalışan iki ölçüm çekirdeğinin sentetik doğrulaması: uyku solunum sayımı ve yürüyüşten lokomosyon skoru.
import {blockMeans, estimateRate, interpret} from "../public/breath-core.js";
import {toGray, analyzeGait} from "../public/gait-core.js";

let fail = 0;
const ok = (c, m) => { if (!c) { fail++; console.log("HATA:", m); } };
const rng = seed => { let s = seed; return () => (s = (Math.imul(s, 1103515245) + 12345) & 0x7fffffff) / 0x7fffffff; };

// --- solunum: dokulu sahnede nefesle inip kalkan gövde
function breathFrame(w, h, t, bpm, {amp = 1.2, noise = 4}, r) {
  const a = new Uint8ClampedArray(w * h * 4), ph = Math.sin(2 * Math.PI * bpm / 60 * t);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    const cx = w / 2, cy = h * 0.6, rx = w * 0.32, ry = h * 0.22 + amp * ph * 0.5, top = cy - ry - amp * ph;
    const inside = ((x - cx) / rx) ** 2 + ((y - cy) / (cy - top)) ** 2 < 1;
    const v = (inside ? 170 + 10 * Math.sin(x * 0.9) : 60 + 25 * Math.sin(x * 0.35) * Math.cos(y * 0.4)) + (r() - 0.5) * noise;
    const i = (y * w + x) * 4; a[i] = a[i + 1] = a[i + 2] = v; a[i + 3] = 255;
  }
  return a;
}
for (const bpm of [12, 24, 36, 48]) {
  const r = rng(bpm), frames = [];
  for (let k = 0; k < 30 * 15; k++) { const t = k / 15; const {blocks, mean} = blockMeans(breathFrame(64, 48, t, bpm, {}, r), 64, 48); frames.push({t, blocks, mean}); }
  const res = estimateRate(frames);
  ok(Math.abs(res.bpm - bpm) <= 1 && res.quality !== "poor", `solunum ${bpm} → ${res.bpm} ${res.quality}`);
}
{ const r = rng(9), frames = [];
  for (let k = 0; k < 300; k++) { const t = k / 15; const {blocks, mean} = blockMeans(breathFrame(64, 48, t, 20, {amp: 0}, r), 64, 48); frames.push({t, blocks, mean}); }
  const z = estimateRate(frames); ok(z.quality === "poor", "hareketsiz görüntü düşük güvenilirlik vermeli " + JSON.stringify({bpm: z.bpm, q: z.quality, c: z.confidence})); }
ok(interpret(44).level === "urgent" && interpret(34).level === "soon" && interpret(22).level === "routine", "solunum yorum eşikleri");

// --- yürüyüş: yandan görünen siluet; kambur, baş sallama, asimetri ve hız profilleri
const c01 = x => Math.max(0, Math.min(1, x));
function gaitFrame(w, h, t, {arch = 0, bob = 0.01, headBob = 0.02, asym = 0, speed = 0.5, noise = 6, dir = 1}, r) {
  const a = new Uint8ClampedArray(w * h * 4), L = w * 0.42, H = h * 0.5, ground = h * 0.9, f = 1.7;
  const x0 = dir > 0 ? w * 0.02 + speed * L * t : w * 0.98 - L - speed * L * t;
  const step = Math.sin(2 * Math.PI * f * t), side = Math.sin(Math.PI * f * t) >= 0 ? 1 : -1;
  const vb = bob * H * step * (1 + asym * side) + (asym ? asym * 0.05 * H * Math.max(0, side * step) : 0);
  const top0 = ground - H, belly = ground - H * 0.45, hb = headBob * H * Math.sin(2 * Math.PI * f * t + 0.6) * (1 + asym * side);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    let q = (x - x0) / L; if (dir < 0) q = 1 - q;
    let inside = false;
    if (q >= 0 && q <= 0.74) { const ty = top0 + vb + (q < 0.05 ? (0.05 - q) * H * 1.2 : 0) - arch * H * Math.max(0, Math.sin(Math.PI * c01((q - 0.08) / 0.56))); inside = y >= ty && y <= belly + vb; }
    else if (q > 0.74 && q <= 1) { const ht = top0 + H * 0.05 + vb + hb + (q > 0.9 ? H * 0.05 : 0); inside = y >= ht && y <= ht + H * 0.32; }
    if (!inside && y > belly + vb && y <= ground) for (const [lq, ph] of [[0.1, 0], [0.18, Math.PI], [0.6, Math.PI], [0.68, 0]]) { const lx = lq + 0.05 * Math.sin(Math.PI * f * t + ph); if (q >= lx && q <= lx + 0.05) { inside = true; break; } }
    const v = (inside ? (Math.sin(x * 0.5) * Math.cos(y * 0.4) > 0.2 ? 225 : 35) : 110 + 35 * Math.sin(x * 0.31) * Math.cos(y * 0.27) + 15 * Math.sin((x + y) * 0.9)) + (r() - 0.5) * noise;
    const i = (y * w + x) * 4; a[i] = a[i + 1] = a[i + 2] = v; a[i + 3] = 255;
  }
  return a;
}
const runGait = (o, seed) => { const r = rng(seed), fr = []; for (let k = 0; k < 72; k++) { const t = k / 12; fr.push({t, g: toGray(gaitFrame(160, 120, t, o, r), 160, 120)}); } return analyzeGait(fr, 160, 120); };
const PROFILES = {1: {}, 2: {arch: 0.06, headBob: 0.05}, 3: {arch: 0.11, headBob: 0.08, asym: 0.3, speed: 0.4}, 4: {arch: 0.15, headBob: 0.12, asym: 0.6, speed: 0.3}, 5: {arch: 0.2, headBob: 0.16, asym: 0.9, speed: 0.18}};
let exact = 0, total = 0;
for (const [score, o] of Object.entries(PROFILES)) for (const dir of [1, -1]) for (const seed of [1, 2]) {
  const r = runGait({...o, dir}, seed * 31 + Number(score)); total++;
  ok(r.score != null && Math.abs(r.score - Number(score)) <= 1, `yürüyüş ${score} yön ${dir} → ${r.score}`);
  if (r.score === Number(score)) exact++;
}
ok(exact / total >= 0.8, `yürüyüş tam isabet oranı ${exact}/${total}`);
ok(runGait({}, 5).score === 1 && runGait({dir: -1}, 6).score === 1, "sağlam yürüyüş 1 olmalı");
ok(runGait({speed: 0}, 7).score === null, "yürümeyen hayvanda skor verilmemeli");
console.log(fail ? `BAŞARISIZ ${fail}` : `PASS solunum + yürüyüş (${exact}/${total} tam isabet)`);
process.exit(fail ? 1 : 0);
