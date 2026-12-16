// Faturadan stok girişi — dosya kaynakları (tarayıcı): PDF metin katmanı, taranmış PDF sayfaları ve fotoğraflar.
// Fotoğraflar cihazda büyütülüp netleştirilir, yerel OCR kelimeleri konumlarıyla verir; ayrıştırma invoice-read.js'tedir.
// Hiçbir dosya sunucuya gönderilmez.
import {parseWords, parseText, quality, reconcile, wordsFromPdfItems} from "./invoice-read.js?v=2";

const MAX_PAGES = 12;
let pdfLib = null;
async function pdfjs() {
  if (!pdfLib) pdfLib = import("/vendor/pdfjs/pdf.min.mjs").then(m => { m.GlobalWorkerOptions.workerSrc = "/vendor/pdfjs/pdf.worker.min.mjs"; return m; }).catch(e => { pdfLib = null; throw e; });
  return pdfLib;
}

/** Yazı satırlarının eğikliği (derece): küçültülmüş görüntüde koyu piksellerin satır izdüşümü en keskin olan açı. */
export function estimateSkew(bmp) {
  const k = Math.min(1, 900 / Math.max(bmp.width, bmp.height));
  const w = Math.max(1, Math.round(bmp.width * k)), h = Math.max(1, Math.round(bmp.height * k));
  const c = document.createElement("canvas"); c.width = w; c.height = h;
  const g = c.getContext("2d", {willReadFrequently: true});
  g.fillStyle = "#fff"; g.fillRect(0, 0, w, h); g.drawImage(bmp, 0, 0, w, h);
  const d = g.getImageData(0, 0, w, h).data;
  let sum = 0;
  for (let i = 0; i < d.length; i += 4) sum += d[i] + d[i + 1] + d[i + 2];
  const cut = sum / (w * h) * 0.72;
  const xs = [], ys = [];
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) { const i = (y * w + x) * 4; if (d[i] + d[i + 1] + d[i + 2] < cut) { xs.push(x - w / 2); ys.push(y - h / 2); } }
  if (xs.length < 200) return 0;
  const step = Math.max(1, Math.floor(xs.length / 60000));
  const score = deg => {
    const r = deg * Math.PI / 180, sn = Math.sin(r), cs = Math.cos(r), off = h, bins = new Float64Array(h * 2 + 2);
    for (let i = 0; i < xs.length; i += step) { const b = Math.round(ys[i] * cs - xs[i] * sn + off); if (b >= 0 && b < bins.length) bins[b]++; }
    let s = 0; for (let i = 1; i < bins.length; i++) { const dd = bins[i] - bins[i - 1]; s += dd * dd; } return s;
  };
  let best = 0, bs = score(0);
  for (let a = -10; a <= 10; a += 0.5) { const s = score(a); if (s > bs * 1.0001) { bs = s; best = a; } }
  for (let a = best - 0.4; a <= best + 0.4; a += 0.1) { const s = score(a); if (s > bs * 1.0001) { bs = s; best = a; } }
  return Math.round(best * 10) / 10;
}

/** Kaynak görüntüyü OCR için hazırlar: eğikliği düzeltir, küçük ekran görüntülerini büyütür, griye çevirir, karşıtlığı açar; ayrıca eşiklenmiş kopya. */
export async function prepareImage(source) {
  const bmp = source instanceof HTMLCanvasElement ? source : await createImageBitmap(source, {imageOrientation: "from-image"});
  try {
    const w0 = bmp.width, h0 = bmp.height;
    let skew = 0;
    try { skew = estimateSkew(bmp); } catch {}
    if (Math.abs(skew) < 0.4) skew = 0;
    const rad = -skew * Math.PI / 180, cs = Math.abs(Math.cos(rad)), sn = Math.abs(Math.sin(rad));
    const rw = w0 * cs + h0 * sn, rh = w0 * sn + h0 * cs;
    let s = Math.min(2.4, Math.max(1, 2400 / rw));
    s = Math.min(s, Math.sqrt(16e6 / (rw * rh)));
    const w = Math.max(1, Math.round(rw * s)), h = Math.max(1, Math.round(rh * s));
    const c = document.createElement("canvas"); c.width = w; c.height = h;
    const g = c.getContext("2d", {willReadFrequently: true});
    g.fillStyle = "#fff"; g.fillRect(0, 0, w, h); g.imageSmoothingQuality = "high";
    if (skew) { g.translate(w / 2, h / 2); g.rotate(rad); g.drawImage(bmp, -w0 * s / 2, -h0 * s / 2, w0 * s, h0 * s); g.setTransform(1, 0, 0, 1, 0, 0); }
    else g.drawImage(bmp, 0, 0, w, h);
    const img = g.getImageData(0, 0, w, h), d = img.data, hist = new Uint32Array(256);
    for (let i = 0; i < d.length; i += 4) { const v = (d[i] * 299 + d[i + 1] * 587 + d[i + 2] * 114) / 1000 | 0; d[i] = d[i + 1] = d[i + 2] = v; hist[v]++; }
    const pct = q => { let a = 0; for (let v = 0; v < 256; v++) if ((a += hist[v]) >= w * h * q) return v; return 255; };
    const lo = pct(0.01), hi = pct(0.92);
    if (hi - lo > 18) for (let i = 0; i < d.length; i += 4) d[i] = d[i + 1] = d[i + 2] = Math.max(0, Math.min(255, (d[i] - lo) * 255 / (hi - lo)));
    g.putImageData(img, 0, 0);
    // Uyarlanır eşik: bulanık arka plana göre koyu olan pikseller mürekkep sayılır (gölge ve kâğıt rengi gider).
    const t = document.createElement("canvas"); t.width = w; t.height = h;
    const tg = t.getContext("2d", {willReadFrequently: true});
    tg.filter = `blur(${Math.max(6, Math.round(w / 160))}px)`; tg.drawImage(c, 0, 0); tg.filter = "none";
    const bg = tg.getImageData(0, 0, w, h).data, out = tg.createImageData(w, h), o = out.data;
    for (let i = 0; i < d.length; i += 4) { const v = bg[i] - d[i] > 14 ? 0 : 255; o[i] = o[i + 1] = o[i + 2] = v; o[i + 3] = 255; }
    tg.putImageData(out, 0, 0);
    return {gray: c, threshold: t, scale: s, skew};
  } finally { if (bmp.close) bmp.close(); }
}

/** Tesseract blok çıktısı → konumlu kelimeler. */
export function blocksToWords(blocks, page = 0, scale = 1) {
  const out = []; let line = 0;
  for (const b of blocks || []) for (const p of b.paragraphs || []) for (const l of p.lines || []) {
    line++;
    for (const w of l.words || []) {
      const t = String(w.text || "").trim();
      if (!t || (w.confidence < 15 && !/[\dA-Za-zÇĞİÖŞÜçğıöşü]{2}/.test(t))) continue;
      out.push({t, x0: w.bbox.x0 / scale, x1: w.bbox.x1 / scale, y0: w.bbox.y0 / scale, y1: w.bbox.y1 / scale, p: page, line: page * 1e5 + line, conf: w.confidence});
    }
  }
  return out;
}

/** Bir görüntüyü birkaç geçişle okur; belge toplamı tutan ya da en tutarlı sonucu verir. */
export async function readImage(source, {worker, page = 0, onStatus = () => {}, tr = s => s, label = ""} = {}) {
  onStatus(tr("Görüntü hazırlanıyor…") + label);
  const {gray, threshold, scale} = await prepareImage(source);
  const passes = [[gray, "6"], [threshold, "6"], [gray, "11"], [threshold, "4"]];
  let best = null, bestScore = -1, raw = "";
  for (let i = 0; i < passes.length; i++) {
    const [img, psm] = passes[i];
    onStatus(tr("Fatura okunuyor…") + label + " " + (i + 1) + "/" + passes.length);
    await worker.setParameters({tessedit_pageseg_mode: psm, preserve_interword_spaces: "1", user_defined_dpi: "300"});
    const data = (await worker.recognize(img, {}, {text: true, blocks: true})).data;
    const words = blocksToWords(data.blocks, page, scale);
    let inv = null;
    try { inv = parseWords(words, {source: "photo"}); } catch {}
    if (!inv?.lines.length) try { const t = parseText(data.text || ""); if (t.lines.length) inv = {...(inv || {}), ...t, source: "photo"}; } catch {}
    const sc = inv ? quality(inv) : 0;
    if (sc > bestScore) { bestScore = sc; best = inv; raw = data.text || ""; }
    if (best?.lines.length && reconcile(best).match && best.lines.every(l => l.confident)) break;
  }
  if (best) best.raw = raw;
  return best;
}

/** PDF: metin katmanı varsa doğrudan konumlarıyla, yoksa (taranmış) sayfalar görüntüye çevrilip OCR ile okunur. */
export async function readPdf(file, {getWorker, onStatus = () => {}, tr = s => s} = {}) {
  onStatus(tr("PDF açılıyor…"));
  const lib = await pdfjs();
  const task = lib.getDocument({data: new Uint8Array(await file.arrayBuffer()), isEvalSupported: false, disableAutoFetch: true});
  const doc = await task.promise;
  try {
    const pages = Math.min(doc.numPages, MAX_PAGES), words = [];
    for (let i = 1; i <= pages; i++) {
      const pg = await doc.getPage(i), vp = pg.getViewport({scale: 1});
      words.push(...wordsFromPdfItems((await pg.getTextContent()).items, vp.height, i - 1));
    }
    if (words.filter(w => /[A-Za-zÇĞİÖŞÜçğıöşü]{2}/.test(w.t)).length >= 15) {
      const inv = parseWords(words, {source: "pdf"});
      if (inv.lines.length) return inv;
      const t = parseText(groupText(words));
      if (t.lines.length) return {...inv, ...t, source: "pdf"};
    }
    // Taranmış PDF: sayfa sayfa görüntüye çevir.
    const worker = await getWorker();
    const results = [];
    for (let i = 1; i <= pages; i++) {
      onStatus(tr("Taranmış sayfa hazırlanıyor…") + " " + i + "/" + pages);
      const pg = await doc.getPage(i), vp0 = pg.getViewport({scale: 1});
      const scale = Math.min(3, 2400 / vp0.width), vp = pg.getViewport({scale});
      const c = document.createElement("canvas"); c.width = Math.round(vp.width); c.height = Math.round(vp.height);
      const g = c.getContext("2d"); g.fillStyle = "#fff"; g.fillRect(0, 0, c.width, c.height);
      await pg.render({canvasContext: g, viewport: vp}).promise;
      const inv = await readImage(c, {worker, page: i - 1, onStatus, tr, label: " (" + i + "/" + pages + ")"});
      if (inv) results.push(inv);
    }
    return mergeInvoices(results, "scan");
  } finally { try { await task.destroy(); } catch {} }
}

function groupText(words) {
  const rows = new Map();
  for (const w of words) { const k = w.p * 1e5 + Math.round((w.y0 + w.y1) / 2 / 4); if (!rows.has(k)) rows.set(k, []); rows.get(k).push(w); }
  return [...rows.entries()].sort((a, b) => a[0] - b[0]).map(([, ws]) => ws.sort((a, b) => a.x0 - b.x0).map(w => w.t).join(" ")).join("\n");
}

/** Birden çok sayfa / fotoğraf: kalemler art arda eklenir, başlık bilgisi ilk dolu olandan, toplamlar son sayfadan. */
export function mergeInvoices(list, source) {
  const ok = list.filter(Boolean);
  if (!ok.length) return null;
  const out = {supplier: "", taxId: "", number: "", date: "", ettn: "", totals: {}, lines: [], unread: [], source, raw: ""};
  for (const inv of ok) {
    for (const k of ["supplier", "taxId", "number", "date", "ettn"]) out[k] ||= inv[k] || "";
    out.totals = {...out.totals, ...Object.fromEntries(Object.entries(inv.totals || {}).filter(([, v]) => v != null))};
    out.lines.push(...inv.lines);
    for (const u of inv.unread || []) if (!out.unread.some(x => x.text === u.text)) out.unread.push(u);
    if (inv.raw) out.raw += (out.raw ? "\n\n" : "") + inv.raw;
  }
  return out;
}
