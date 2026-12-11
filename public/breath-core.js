// Uykuda solunum sayımı: kameradan gelen küçük gri karelerden göğüs/karın hareketini bulup dakikadaki nefes
// sayısını hesaplar. Tamamen cihazda çalışır; görüntü saklanmaz, yalnız blok ortalamaları (sayılar) tutulur.
// Yöntem: kare ızgaraya bölünür, her bloğun parlaklık serisinden genel ışık değişimi çıkarılır, gerçek zaman
// damgalarıyla nefes bandında (6–90/dk) spektrum hesaplanır; en ritmik bloklar birleştirilip tepe frekansı alınır.

export const GRID_W = 8, GRID_H = 6, BLOCKS = GRID_W * GRID_H;

/** Bir gri kareden (Uint8ClampedArray RGBA, w×h) blok ortalamalarını ve genel ortalamayı çıkarır. */
export function blockMeans(rgba, w, h) {
  const out = new Float32Array(BLOCKS), cnt = new Uint32Array(BLOCKS);
  let all = 0;
  for (let y = 0; y < h; y++) {
    const by = Math.min(GRID_H - 1, (y * GRID_H / h) | 0);
    for (let x = 0; x < w; x++) {
      const i = (y * w + x) * 4;
      const v = rgba[i] * 0.299 + rgba[i + 1] * 0.587 + rgba[i + 2] * 0.114;
      const b = by * GRID_W + Math.min(GRID_W - 1, (x * GRID_W / w) | 0);
      out[b] += v; cnt[b]++; all += v;
    }
  }
  for (let b = 0; b < BLOCKS; b++) out[b] /= cnt[b] || 1;
  return {blocks: out, mean: all / (w * h)};
}

function detrend(t, x) {
  const n = x.length; let st = 0, sx = 0, stt = 0, stx = 0;
  for (let i = 0; i < n; i++) { st += t[i]; sx += x[i]; stt += t[i] * t[i]; stx += t[i] * x[i]; }
  const d = n * stt - st * st, a = d ? (n * stx - st * sx) / d : 0, b = (sx - a * st) / n;
  const out = new Float64Array(n);
  for (let i = 0; i < n; i++) out[i] = x[i] - (a * t[i] + b);
  return out;
}

/** Düzensiz zaman damgalı seride, verilen frekanslardaki (Hz) Hann pencereli güç. */
function spectrum(t, x, freqs) {
  const n = x.length, t0 = t[0], span = t[n - 1] - t0 || 1, p = new Float64Array(freqs.length);
  const w = new Float64Array(n);
  for (let i = 0; i < n; i++) w[i] = x[i] * (0.5 - 0.5 * Math.cos(2 * Math.PI * (t[i] - t0) / span));
  for (let k = 0; k < freqs.length; k++) {
    const om = 2 * Math.PI * freqs[k]; let re = 0, im = 0;
    for (let i = 0; i < n; i++) { const a = om * (t[i] - t0); re += w[i] * Math.cos(a); im -= w[i] * Math.sin(a); }
    p[k] = re * re + im * im;
  }
  return p;
}

const median = a => { const s = Array.from(a).sort((x, y) => x - y); return s.length ? s[s.length >> 1] : 0; };

/**
 * frames: [{t: saniye, blocks: Float32Array(BLOCKS), mean: number}]
 * @returns {{bpm:number|null, quality:"good"|"fair"|"poor", confidence:number, moved:number, shaken:boolean, seconds:number, wave:number[]}}
 */
export function estimateRate(frames, {minBpm = 6, maxBpm = 90} = {}) {
  const n = frames.length;
  const seconds = n > 1 ? frames[n - 1].t - frames[0].t : 0;
  const empty = {bpm: null, quality: "poor", confidence: 0, moved: 0, shaken: false, seconds, wave: []};
  if (n < 30 || seconds < 12) return empty;
  const t = Float64Array.from(frames, f => f.t);
  // Hareket: ardışık karelerde blokların ortalama mutlak farkı, tipik değerin çok üstüne çıkıyorsa.
  const diffs = [];
  for (let i = 1; i < n; i++) { let d = 0; for (let b = 0; b < BLOCKS; b++) d += Math.abs((frames[i].blocks[b] - frames[i].mean) - (frames[i - 1].blocks[b] - frames[i - 1].mean)); diffs.push(d / BLOCKS); }
  const typical = median(diffs) || 0.01;
  const jumps = diffs.filter(d => d > Math.max(6 * typical, 2.5)).length;
  const moved = jumps / diffs.length;
  const freqs = []; for (let b = minBpm; b <= maxBpm; b += 0.25) freqs.push(b / 60);
  const per = [];
  for (let b = 0; b < BLOCKS; b++) {
    const x = Float64Array.from(frames, f => f.blocks[b] - f.mean);
    const d = detrend(t, x);
    const s = spectrum(t, d, freqs);
    let max = 0, at = 0, sum = 0;
    for (let k = 0; k < s.length; k++) { sum += s[k]; if (s[k] > max) { max = s[k]; at = k; } }
    const med = median(s) || 1e-12;
    per.push({b, s, snr: max / med, at, total: sum || 1e-12, d});
  }
  per.sort((a, c) => c.snr - a.snr);
  const top = per.slice(0, 6).filter((p, i) => i === 0 || p.snr >= per[0].snr * 0.35);
  const comb = new Float64Array(freqs.length);
  for (const p of top) for (let k = 0; k < comb.length; k++) comb[k] += p.s[k] / p.total;
  let at = 0; for (let k = 1; k < comb.length; k++) if (comb[k] > comb[at]) at = k;
  // Harmonik denetimi: nefes dalgası sinüs değildir; yarı frekansta güçlü tepe varsa asıl ritim odur.
  const half = freqs[at] / 2;
  if (half * 60 >= minBpm) {
    let hk = 0; for (let k = 0; k < freqs.length; k++) if (Math.abs(freqs[k] - half) < Math.abs(freqs[hk] - half)) hk = k;
    let lo = Math.max(0, hk - 3), best = hk;
    for (let k = lo; k <= Math.min(freqs.length - 1, hk + 3); k++) if (comb[k] > comb[best]) best = k;
    if (comb[best] >= comb[at] * 0.5) at = best;
  }
  // Tepe çevresinde parabolik inceltme.
  let f = freqs[at];
  if (at > 0 && at < comb.length - 1) {
    const a = comb[at - 1], b = comb[at], c = comb[at + 1], den = a - 2 * b + c;
    if (den) f += 0.5 * (a - c) / den * (freqs[1] - freqs[0]);
  }
  // Güven: birleşik tepe / medyan ve tepeye yakın gücün toplam içindeki payı.
  const med = median(comb) || 1e-12;
  const peak = comb[at] / med;
  let near = 0, total = 0;
  for (let k = 0; k < comb.length; k++) { total += comb[k]; if (Math.abs(freqs[k] - freqs[at]) <= 2 / 60) near += comb[k]; }
  const share = near / (total || 1);
  const confidence = Math.max(0, Math.min(1, (Math.log10(peak) - 0.6) / 1.2 * 0.6 + share * 0.8));
  // 60/dk üstü uykuda nadirdir (çoğu zaman telefon hareketi): en fazla "fair" verilir, dokunarak doğrulama önerilir.
  const shaken = f * 60 > 60;
  const quality = moved > 0.12 ? "poor" : confidence >= 0.62 && !shaken ? "good" : confidence >= 0.42 ? "fair" : "poor";
  // Ekranda gösterilecek dalga: en iyi bloğun normalize serisi (en fazla 120 nokta).
  const best = top[0].d, step = Math.max(1, Math.ceil(best.length / 120));
  let amp = 0; for (const v of best) amp = Math.max(amp, Math.abs(v));
  const wave = []; for (let i = 0; i < best.length; i += step) wave.push(amp ? best[i] / amp : 0);
  return {bpm: Math.round(f * 60), quality, confidence: Math.round(confidence * 100) / 100, moved: Math.round(moved * 100) / 100, shaken, seconds: Math.round(seconds), wave};
}

/** Kedi-köpek uykuda solunum yorumu (veteriner kardiyoloji pratiğindeki yaygın eşik: 30/dk). */
export function interpret(bpm) {
  if (!(bpm > 0)) return null;
  if (bpm >= 40) return {level: "urgent", text: "Çok yüksek. Kliniğinizi hemen arayın."};
  if (bpm > 30) return {level: "soon", text: "Normalden yüksek. Bugün kliniğinize bilgi verin."};
  if (bpm < 8) return {level: "soon", text: "Beklenenden düşük. Ölçümü tekrarlayın; devam ederse kliniğe bilgi verin."};
  return {level: "routine", text: "Uykuda beklenen aralıkta (30’un altında)."};
}
