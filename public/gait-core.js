// Yandan çekilmiş yürüyüş videosundan lokomosyon skoru (1–5) önerisi. Saf sinyal işleme; eğitilmiş bir model
// değildir, ölçülen göstergelerle hekime yardımcı öneri üretir. Görüntü cihazdan çıkmaz.
// Girdi: [{t (sn), g: Uint8Array(w*h) gri ton}] — kamera sabit, hayvan kadraja yandan girip yürür.

const clamp = (x, a, b) => Math.max(a, Math.min(b, x));
const median = a => { if (!a.length) return 0; const s = Float64Array.from(a).sort(); const m = s.length >> 1; return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2; };

export function toGray(rgba, w, h) {
  const g = new Uint8Array(w * h);
  for (let i = 0, j = 0; j < g.length; i += 4, j++) g[j] = (rgba[i] * 77 + rgba[i + 1] * 150 + rgba[i + 2] * 29) >> 8;
  return g;
}

function background(frames, n) {
  const pick = [], step = Math.max(1, Math.floor(frames.length / 31));
  for (let i = 0; i < frames.length && pick.length < 31; i += step) pick.push(frames[i].g);
  const bg = new Uint8Array(n), col = new Uint8Array(pick.length);
  for (let p = 0; p < n; p++) { for (let k = 0; k < pick.length; k++) col[k] = pick[k][p]; col.sort(); bg[p] = col[col.length >> 1]; }
  return bg;
}

function linearDetrend(y) {
  const n = y.length; if (n < 3) return y.map(() => 0);
  let sx = 0, sy = 0, sxx = 0, sxy = 0;
  for (let i = 0; i < n; i++) { sx += i; sy += y[i]; sxx += i * i; sxy += i * y[i]; }
  const b = (n * sxy - sx * sy) / (n * sxx - sx * sx || 1), a = (sy - b * sx) / n;
  return y.map((v, i) => v - (a + b * i));
}
function autocorr(y, lag) {
  let s = 0, s0 = 0;
  for (let i = 0; i < y.length; i++) { s0 += y[i] * y[i]; if (i + lag < y.length) s += y[i] * y[i + lag]; }
  return s0 ? s / s0 * y.length / Math.max(1, y.length - lag) : 0;
}

/** Bir karedeki hayvanın silueti: sütun bazında üst sınır ve kapsayan kutu. */
function silhouette(g, bg, w, h, thr) {
  const top = new Int16Array(w).fill(-1), cnt = new Uint16Array(w);
  for (let x = 0; x < w; x++) {
    for (let y = 0; y < h; y++) {
      const d = Math.abs(g[y * w + x] - bg[y * w + x]);
      if (d > thr) { cnt[x]++; if (top[x] < 0) { // tek piksellik gürültüyü at: altındaki de ön plan olmalı
        const below = y + 1 < h ? Math.abs(g[(y + 1) * w + x] - bg[(y + 1) * w + x]) > thr : false;
        if (below) top[x] = y; else cnt[x]--; } }
    }
  }
  // en uzun ön plan sütun dizisi (2 sütunluk boşluğa izin ver)
  let best = null, s = -1, gap = 0;
  for (let x = 0; x <= w; x++) {
    const on = x < w && cnt[x] >= 3 && top[x] >= 0;
    if (on) { if (s < 0) s = x; gap = 0; }
    else if (s >= 0) { gap++; if (gap > 2 || x === w) { const e = x - gap; if (!best || e - s > best.e - best.s) best = {s, e}; s = -1; gap = 0; } }
  }
  if (!best) return null;
  let y0 = h, y1 = 0, area = 0, all = 0;
  for (let x = 0; x < w; x++) all += cnt[x];
  for (let x = best.s; x <= best.e; x++) {
    if (top[x] < 0) continue;
    y0 = Math.min(y0, top[x]);
    for (let y = h - 1; y >= top[x]; y--) if (Math.abs(g[y * w + x] - bg[y * w + x]) > thr) { y1 = Math.max(y1, y); break; }
    area += cnt[x];
  }
  return {x0: best.s, x1: best.e, y0, y1, top, area, stray: all ? 1 - area / all : 0};
}

/**
 * @returns {{score:number|null, quality:"good"|"fair"|"poor", confidence:number, reasons:string[], features:object, seconds:number, frames:number}}
 */
export function analyzeGait(frames, w, h) {
  const out = (quality, extra = {}) => ({score: null, quality, confidence: 0, reasons: [], features: {}, seconds: 0, frames: frames.length, ...extra});
  if (!frames || frames.length < 15) return out("poor", {reason: "short"});
  const seconds = frames[frames.length - 1].t - frames[0].t;
  if (seconds < 2) return out("poor", {reason: "short", seconds});
  const n = w * h;
  let bg = background(frames, n);
  // eşik: arka plan farkının gürültü düzeyine göre
  const sample = [];
  for (let p = 0; p < n; p += 7) sample.push(Math.abs(frames[0].g[p] - bg[p]));
  const thr = clamp(median(sample) * 3 + 10, 12, 40);
  // yavaş yürüyen hayvan arka plan ortancasını kirletir: ilk bulunan kutuların dışında kalan karelerle arka planı yeniden kur
  for (let pass = 0; pass < 2; pass++) {
    const step = Math.max(1, Math.floor(frames.length / 41)), boxes = [];
    for (let i = 0; i < frames.length; i += step) { const b = silhouette(frames[i].g, bg, w, h, thr); boxes.push([frames[i].g, b ? b.x0 - Math.ceil(w * 0.04) : w, b ? b.x1 + Math.ceil(w * 0.04) : -1]); }
    const nb = new Uint8Array(n), col = [];
    for (let x = 0; x < w; x++) {
      const use = boxes.filter(([, a, b]) => x < a || x > b);
      for (let y = 0; y < h; y++) {
        const p = y * w + x;
        if (use.length < 3) { nb[p] = bg[p]; continue; }
        col.length = 0; for (const [g] of use) col.push(g[p]); col.sort((a, b) => a - b); nb[p] = col[col.length >> 1];
      }
    }
    bg = nb;
  }
  const rows = [];
  let crowded = 0;
  for (const f of frames) {
    const s = silhouette(f.g, bg, w, h, thr);
    if (!s) continue;
    const bw = s.x1 - s.x0 + 1, bh = s.y1 - s.y0 + 1;
    if ((bw > w * 0.92 && bh > h * 0.85) || s.stray > 0.35) { crowded++; continue; } // kamera oynadı: ön plan her yere dağıldı
    const inside = s.x0 > 1 && s.x1 < w - 2 && bw >= w * 0.18 && bh >= h * 0.12;
    rows.push({t: f.t, s, bw, bh, cx: (s.x0 + s.x1) / 2, inside});
  }
  if (crowded > frames.length * 0.3) return out("poor", {reason: "shake", seconds});
  const full = rows.filter(r => r.inside);
  if (full.length < 10) return out("poor", {reason: "notvisible", seconds});
  // yön ve hız (gövde boyu/sn): ardışık karelerdeki kayma; duraklama veya ikinci geçiş ortalamayı bozmaz
  const t0 = full[0].t, L = median(full.map(r => r.bw)), Hb = median(full.map(r => r.bh));
  const vel = []; let travel = 0;
  for (let i = 1; i < full.length; i++) {
    const dt = full[i].t - full[i - 1].t, dx = full[i].cx - full[i - 1].cx;
    if (dt > 0 && dt < 0.4 && Math.abs(dx) < L * 0.5) { vel.push(dx / dt); travel += Math.abs(dx); }
  }
  const v = median(vel), dir = v >= 0 ? 1 : -1;
  const moving = vel.filter(x => Math.sign(x) === dir && Math.abs(x) > L * 0.03);
  const speed = moving.length >= vel.length * 0.4 ? Math.abs(median(moving)) / (L || 1) : Math.abs(v) / (L || 1);
  if (travel < L * 0.25 || vel.length < 8) return out("poor", {reason: "static", seconds});
  // her kare: sırt kamburu, baş yüksekliği, kalça yüksekliği
  const arch = [], head = [], hip = [], wither = [];
  for (const r of full) {
    const {s} = r, bw = r.bw;
    const at = q => { // q: 0 arka uç → 1 baş ucu
      const x = Math.round(dir > 0 ? s.x0 + q * (bw - 1) : s.x1 - q * (bw - 1));
      return s.top[x] >= 0 ? s.top[x] : null;
    };
    const seg = (a, b) => { const v = []; for (let q = a; q <= b + 1e-9; q += 0.02) { const y = at(q); if (y != null) v.push(y); } return v; };
    const rear = seg(0.06, 0.16), front = seg(0.56, 0.66), mid = seg(0.28, 0.46), hd = seg(0.82, 1);
    if (rear.length < 2 || front.length < 2 || mid.length < 3) continue;
    const yr = median(rear), yf = median(front);
    // gövde üst hattının ortası, iki uç arasındaki çizgiden ne kadar yukarıda (y küçük = yukarı)
    let worst = -Infinity;
    for (let q = 0.24; q <= 0.5; q += 0.02) { const y = at(q); if (y == null) continue; const line = yr + (yf - yr) * (q - 0.11) / 0.5; worst = Math.max(worst, line - y); }
    arch.push(worst / r.bh);
    hip.push(yr); wither.push(yf);
    head.push(hd.length ? Math.min(...hd) : NaN);
  }
  if (arch.length < 10) return out("poor", {reason: "notvisible", seconds});
  const archMed = median(arch);
  // baş sallama: baş tepesi − cidago, trend çıkarılmış genliği
  const hw = head.map((y, i) => y - wither[i]).filter(Number.isFinite);
  const hwD = linearDetrend(hw), hipD = linearDetrend(hip);
  const amp = a => { const v = a.map(Math.abs); return 2 * median(v) * 1.4826; };
  const headBob = hw.length >= 10 ? amp(hwD) / Hb : 0;
  const hipBob = amp(hipD) / Hb;
  // adım düzeni: kalça+baş sinyalinde adım (k) ve çift adım (2k) gecikmesindeki öz-ilinti
  const dt = (full[full.length - 1].t - t0) / Math.max(1, full.length - 1);
  const sig = hipD.map((v, i) => v + (hwD[i] || 0) * 0.5);
  let bestLag = 0, bestAc = -1;
  for (let lag = Math.max(2, Math.round(0.35 / dt)); lag <= Math.round(0.9 / dt) && lag < sig.length / 2; lag++) {
    const a = autocorr(sig, lag); if (a > bestAc) { bestAc = a; bestLag = lag; }
  }
  let asym = 0;
  if (bestLag && bestLag * 2 < sig.length - 2) {
    const a2 = autocorr(sig, bestLag * 2), a1h = autocorr(sig, Math.round(bestLag / 2));
    // asimetrik yürüyüşte yarım adım gecikmesi de belirgin bir tepe verir ve çift adım tekrarı adımdan güçlüdür
    asym = clamp(Math.max(a2 - bestAc, a1h - 0.2) * 1.2, 0, 1);
    if (bestAc < 0.15 && a2 < 0.15) asym = Math.max(asym, 0.25); // düzensiz adım
  }
  // puanlama (öneri); eşikler sentetik ve yayımlanmış skor tanımlarına göre ayarlı yardımcı değerlerdir
  const reasons = [];
  let s = 1;
  if (archMed >= 0.12) { s += 2.2; reasons.push("Sırt yürürken belirgin kambur"); }
  else if (archMed >= 0.075) { s += 1.4; reasons.push("Sırt yürürken kamburlaşıyor"); }
  else if (archMed >= 0.04) { s += 0.7; reasons.push("Sırtta hafif kamburluk"); }
  if (headBob >= 0.15) { s += 1.2; reasons.push("Baş sallama belirgin"); }
  else if (headBob >= 0.1) { s += 0.6; reasons.push("Hafif baş sallama"); }
  if (asym >= 0.6) { s += 0.8; reasons.push("Adımlar düzensiz veya bir bacağı kayırıyor"); }
  else if (asym >= 0.3) { s += 0.4; reasons.push("Adım ritminde hafif düzensizlik"); }
  if (speed < 0.16) { s += 0.7; reasons.push("Çok yavaş yürüyüş"); }
  else if (speed < 0.22) { s += 0.4; reasons.push("Yavaş yürüyüş"); }
  if (!reasons.length) reasons.push("Sırt düz, adımlar düzenli");
  const score = clamp(Math.round(s), 1, 5);
  // güven: kare sayısı, görünür süre, adım periyodu bulunabildi mi, eşik sınırına uzaklık
  const visSec = full[full.length - 1].t - t0;
  let conf = clamp(arch.length / 40, 0, 1) * 0.35 + clamp(visSec / 4, 0, 1) * 0.35 + clamp(bestAc, 0, 1) * 0.15;
  conf += clamp(Math.abs(s - Math.round(s)) < 0.35 ? 0.15 : 0.05, 0, 0.15);
  const archSpread = median(arch.map(a => Math.abs(a - archMed))) / Hb;
  if (archSpread > 0.08) conf -= 0.15;
  conf = clamp(conf, 0, 1);
  if (headBob > 0.4 || archSpread > 0.2) conf = Math.min(conf, 0.3); // ölçülemeyecek kadar oynak
  const quality = conf >= 0.7 ? "good" : conf >= 0.45 ? "fair" : "poor";
  return {score, quality, confidence: Math.round(conf * 100) / 100, reasons, seconds: Math.round(seconds * 10) / 10, frames: frames.length,
    features: {arch: +archMed.toFixed(3), headBob: +headBob.toFixed(3), hipBob: +hipBob.toFixed(3), asym: +asym.toFixed(2), speed: +speed.toFixed(2), visible: +visSec.toFixed(1)}};
}

/** Lokomosyon skoru tanımları (yaygın kullanılan 1–5 ölçeği). */
export const LOCOMOTION = [
  [1, "Normal", "Durur ve yürürken sırt düz; adımlar uzun ve kendinden emin."],
  [2, "Hafif topal", "Dururken sırt düz, yürürken kamburlaşır; yürüyüş hafif bozuk."],
  [3, "Orta topal", "Durur ve yürürken sırt kambur; bir veya daha fazla bacakla kısa adım atar."],
  [4, "Topal", "Sırt sürekli kambur; bir bacağı belirgin kayırır ama az da olsa yük verir."],
  [5, "Ağır topal", "Sırt kambur; bir bacağa yük vermemeye çalışır, yürümekte zorlanır."],
];
