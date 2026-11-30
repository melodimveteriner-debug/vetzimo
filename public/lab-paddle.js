// Yerel metin tanıma motoru: PaddleOCR PP-OCRv4 (Apache-2.0) modelleri, ONNX Runtime Web (MIT) ile tarayıcıda çalışır.
// Modeller ve çalışma zamanı /vendor/paddle altında sunucuda barınır; görüntü hiçbir dış servise gönderilmez.
// Çıktı: [{ text, score, x0, y0, x1, y1 }] — kelime/öbek kutuları, girdi görüntüsünün piksel koordinatlarında.

const BASE = "/vendor/paddle/";
const REC_H = 48;
let enginePromise = null;

function canvasOf(w, h) {
  return typeof OffscreenCanvas !== "undefined" ? new OffscreenCanvas(w, h) : Object.assign(document.createElement("canvas"), { width: w, height: h });
}

async function loadEngine(progress = () => {}) {
  progress("Okuma modeli yükleniyor…");
  const ort = await import(BASE + "ort.wasm.min.js?v=1.20.1");
  ort.env.wasm.wasmPaths = { mjs: new URL(BASE + "ort-wasm-simd-threaded.js?v=1.20.1", location.href).href,
    wasm: new URL(BASE + "ort-wasm-simd-threaded.wasm?v=1.20.1", location.href).href };
  ort.env.wasm.numThreads = globalThis.crossOriginIsolated ? Math.min(4, navigator.hardwareConcurrency || 1) : 1;
  ort.env.wasm.proxy = false;
  const fetchBytes = async name => {
    const res = await fetch(BASE + name, { cache: "force-cache" });
    if (!res.ok) throw Error("Okuma modeli indirilemedi (" + res.status + ")");
    return new Uint8Array(await res.arrayBuffer());
  };
  const opts = { executionProviders: ["wasm"], graphOptimizationLevel: "all" };
  const [detBytes, recBytes, keys] = await Promise.all([fetchBytes("det-v4.onnx?v=1"), fetchBytes("rec-v4.onnx?v=1"),
    fetch(BASE + "keys-v1.txt?v=1", { cache: "force-cache" }).then(r => r.text())]);
  progress("Okuma modeli hazırlanıyor…");
  const det = await ort.InferenceSession.create(detBytes, opts);
  const rec = await ort.InferenceSession.create(recBytes, opts);
  const chars = ["", ...keys.split(/\r?\n/).filter((c, i, all) => c !== "" || i < all.length - 1), " "];
  // Lab fişleri Latin harf, rakam ve sembollerden oluşur: Çince benzer karakterler (二, （, 元…) elenir.
  const allowed = new Uint8Array(chars.length);
  chars.forEach((c, i) => { allowed[i] = i === 0 || /^[\x20-\x7E°µμ±×÷↑↓ÇĞİÖŞÜçğıöşü]$/.test(c) ? 1 : 0; });
  return { ort, det, rec, chars, allowed };
}
export function paddleEngine(progress) {
  if (!enginePromise) enginePromise = loadEngine(progress).catch(error => { enginePromise = null; throw error; });
  return enginePromise;
}

/** Metin bölgesi bulma (DB). image: tuval; scale: tespit için büyütme. */
async function detect(engine, canvas, { limit = 2600, upscale = 1 } = {}) {
  const { ort, det } = engine;
  const W = canvas.width, H = canvas.height;
  const r = Math.min(upscale, limit / Math.max(W, H));
  const w = Math.max(32, Math.round(W * r / 32) * 32), h = Math.max(32, Math.round(H * r / 32) * 32);
  const c = canvasOf(w, h), x = c.getContext("2d", { willReadFrequently: true });
  x.imageSmoothingQuality = "high"; x.drawImage(canvas, 0, 0, w, h);
  const px = x.getImageData(0, 0, w, h).data, n = w * h, input = new Float32Array(3 * n);
  const mean = [0.485, 0.456, 0.406], std = [0.229, 0.224, 0.225];
  for (let i = 0, j = 0; i < n; i++, j += 4) {           // BGR sırası (PaddleOCR/cv2)
    input[i] = (px[j + 2] / 255 - mean[0]) / std[0];
    input[n + i] = (px[j + 1] / 255 - mean[1]) / std[1];
    input[2 * n + i] = (px[j] / 255 - mean[2]) / std[2];
  }
  const out = await det.run({ [det.inputNames[0]]: new ort.Tensor("float32", input, [1, 3, h, w]) });
  const prob = out[det.outputNames[0]].data;
  // Eşik → bağlı bileşenler → kutu puanı → genişletme (unclip)
  const mask = new Uint8Array(n);
  for (let i = 0; i < n; i++) mask[i] = prob[i] > 0.3 ? 1 : 0;
  const label = new Int32Array(n), stack = new Int32Array(n), boxes = [];
  for (let i = 0; i < n; i++) {
    if (!mask[i] || label[i]) continue;
    let top = 0, x0 = w, y0 = h, x1 = 0, y1 = 0, sum = 0, count = 0;
    stack[top++] = i; label[i] = 1;
    while (top) {
      const p = stack[--top], px0 = p % w, py0 = (p / w) | 0;
      sum += prob[p]; count++;
      if (px0 < x0) x0 = px0; if (px0 > x1) x1 = px0; if (py0 < y0) y0 = py0; if (py0 > y1) y1 = py0;
      if (px0 > 0 && mask[p - 1] && !label[p - 1]) { label[p - 1] = 1; stack[top++] = p - 1; }
      if (px0 < w - 1 && mask[p + 1] && !label[p + 1]) { label[p + 1] = 1; stack[top++] = p + 1; }
      if (py0 > 0 && mask[p - w] && !label[p - w]) { label[p - w] = 1; stack[top++] = p - w; }
      if (py0 < h - 1 && mask[p + w] && !label[p + w]) { label[p + w] = 1; stack[top++] = p + w; }
    }
    const bw = x1 - x0 + 1, bh = y1 - y0 + 1;
    if (count < 6 || Math.min(bw, bh) < 3 || sum / count < 0.55) continue;
    const d = bw * bh * 1.6 / (2 * (bw + bh));
    boxes.push({ x0: Math.max(0, (x0 - d) / w * W), y0: Math.max(0, (y0 - d) / h * H),
      x1: Math.min(W, (x1 + 1 + d) / w * W), y1: Math.min(H, (y1 + 1 + d) / h * H), det: sum / count });
  }
  return boxes;
}

/** Tek satır tanıma (CRNN/SVTR + CTC). */
async function recognize(engine, canvas, box) {
  const { ort, rec, chars, allowed } = engine;
  const bw = box.x1 - box.x0, bh = box.y1 - box.y0;
  const w = Math.max(REC_H, Math.min(2400, Math.ceil(REC_H * bw / bh)));
  const c = canvasOf(w, REC_H), x = c.getContext("2d", { willReadFrequently: true });
  x.imageSmoothingQuality = "high";
  x.drawImage(canvas, box.x0, box.y0, bw, bh, 0, 0, w, REC_H);
  const px = x.getImageData(0, 0, w, REC_H).data, n = w * REC_H, input = new Float32Array(3 * n);
  for (let i = 0, j = 0; i < n; i++, j += 4) {
    input[i] = px[j + 2] / 127.5 - 1; input[n + i] = px[j + 1] / 127.5 - 1; input[2 * n + i] = px[j] / 127.5 - 1;
  }
  const out = await rec.run({ [rec.inputNames[0]]: new ort.Tensor("float32", input, [1, 3, REC_H, w]) });
  const t = out[rec.outputNames[0]], [, steps, classes] = t.dims, data = t.data;
  let text = "", conf = 0, count = 0, last = 0;
  const glyphs = [];
  for (let s = 0; s < steps; s++) {
    let best = 0, bv = -Infinity;
    for (let k = 0, o = s * classes; k < classes; k++) if (allowed[k] && data[o + k] > bv) { bv = data[o + k]; best = k; }
    if (best && best !== last) {
      const ch = chars[best] ?? "";
      text += ch; conf += bv; count++;
      glyphs.push({ ch, score: bv, pos: (s + 0.5) / steps });
    }
    last = best;
  }
  return { text, score: count ? conf / count : 0, glyphs };
}

/**
 * Görüntüdeki tüm metni okur.
 * @param {HTMLCanvasElement|OffscreenCanvas} canvas  hazırlanmış (kırpılmış, eğimi düzeltilmiş) görüntü
 */
export async function paddleRead(canvas, { progress = () => {}, onStep = () => {}, signal, detLimit, detUpscale } = {}) {
  const engine = await paddleEngine(progress);
  signal?.throwIfAborted();
  onStep(0, 1);
  const boxes = await detect(engine, canvas, { limit: detLimit, upscale: detUpscale });
  const words = [];
  for (const [i, box] of boxes.entries()) {
    signal?.throwIfAborted();
    if (i % 6 === 0) onStep(i + 1, boxes.length + 1);
    const r = await recognize(engine, canvas, box);
    if (r.text.trim()) words.push({ ...box, ...r, text: r.text.trim() });
  }
  // Soluk "<" / ">" işaretleri tespitte kaçabilir ya da tek harf (I, E, e) sanılabilir: sayının solundaki boşluk
  // sayıyla birlikte yeniden okunur; tek harflik çöp kutusu "=" yerine geçer.
  const sorted = words.slice().sort((a, b) => a.x0 - b.x0);
  for (const b of sorted) {
    if (!/^[\d.,]/.test(b.text)) continue;
    const h = b.y1 - b.y0, yc = (b.y0 + b.y1) / 2;
    const left = sorted.filter(w => w !== b && w.x1 <= b.x0 + h * 0.3 && Math.abs((w.y0 + w.y1) / 2 - yc) < h * 0.4).pop();
    if (!left || /[<>=≤≥]$/.test(left.text)) continue;
    const junk = /^[^\d\sPpKk]$/.test(left.text) && b.x0 - left.x1 < h * 4;
    if (!junk && (b.x0 - left.x1 < h * 0.6 || b.x0 - left.x1 > h * 5)) continue;
    signal?.throwIfAborted();
    const probe = { x0: junk ? left.x0 - h * 0.15 : left.x1 + h * 0.1, x1: b.x1, y0: Math.min(left.y0, b.y0), y1: Math.max(left.y1, b.y1) };
    const r = await recognize(engine, canvas, probe);
    const m = r.text.trim().match(/^([<>≤≥])\s*(.*)$/);
    const same = m && m[2].replace(/\s/g, "").slice(0, 2) === b.text.replace(/\s/g, "").slice(0, 2);
    if (same && r.glyphs[0]?.score > 0.4) {
      if (junk) Object.assign(left, { text: m[1], probe: true });
      else words.push({ x0: left.x1, x1: b.x0, y0: b.y0, y1: b.y1, text: m[1], score: r.glyphs[0].score, probe: true });
    }
  }
  return words;
}

/** Kutuları satırlara dizer; geniş boşluklar sütun ayracı (4 boşluk) olur. */
export function wordsToLines(words) {
  const list = words.map(w => ({ ...w, yc: (w.y0 + w.y1) / 2, h: w.y1 - w.y0 })).sort((a, b) => a.yc - b.yc);
  const hs = list.map(w => w.h).sort((a, b) => a - b), mh = hs[hs.length >> 1] || 10;
  // Satır: dikey örtüşmesi en büyük satır (kıvrık fişte komşu kutunun hizası referans alınır)
  const rows = [];
  for (const w of list) {
    let best = null, bestOv = 0;
    for (const r of rows) {
      const near = r.items.reduce((m, i) => Math.abs(i.x0 - w.x0) < Math.abs(m.x0 - w.x0) ? i : m, r.items[0]);
      const ov = Math.min(near.y1, w.y1) - Math.max(near.y0, w.y0), ov2 = Math.min(r.y1, w.y1) - Math.max(r.y0, w.y0);
      const score = Math.max(ov, ov2 * 0.8) / Math.min(w.h, near.y1 - near.y0);
      if (score > bestOv) { bestOv = score; best = r; }
    }
    if (best && bestOv > 0.5 && Math.abs(best.yc - w.yc) < mh * 0.9) {
      best.items.push(w); best.yc = best.items.reduce((s, i) => s + i.yc, 0) / best.items.length;
      best.y0 = best.items.reduce((s, i) => s + i.y0, 0) / best.items.length; best.y1 = best.items.reduce((s, i) => s + i.y1, 0) / best.items.length;
    } else rows.push({ yc: w.yc, y0: w.y0, y1: w.y1, items: [w] });
  }
  rows.sort((a, b) => a.yc - b.yc);
  return rows.map(r => {
    const items = r.items.sort((a, b) => a.x0 - b.x0);
    let line = "", last = null;
    for (const it of items) {
      if (last) line += it.x0 - last.x1 > mh * 0.9 ? "    " : " ";
      line += it.text; last = it;
    }
    return line;
  });
}
