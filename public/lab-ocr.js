// Laboratuvar fişi tarayıcı (hemogram, biyokimya, kan gazı…): tamamen tarayıcıda, ücretsiz ve açık kaynak
// PaddleOCR (PP-OCRv4) motoruyla; yedek olarak Tesseract.
// Fotoğraf sunucuya veya dış servise gönderilmez. Okumayı belirleyen adımlar:
//  1) Kağıdı arka plandan ayırıp kırpar (koyu masa, gölge, şırınga vb. atılır),
//  2) Eğimi ölçüp düzeltir,
//  3) Harf yüksekliğini ölçer ve görüntüyü OCR'ın en iyi okuduğu boyuta (~32 px harf) büyütür,
//  4) Gölge ve parlamayı arka plan bölmesiyle temizler, yerel (Sauvola) eşikleme yapar,
//  5) Birden çok sayfa düzeniyle okur; sonuçlar lab-report.js'te oylanır ve tutarlılık denetiminden geçer.

const TARGET_CHAR = 32;          // büyütme sonrası hedef harf yüksekliği (piksel)
const MAX_PIXELS = 14e6;         // tarayıcı belleği için üst sınır
const ANALYSIS_SIDE = 900;

function grayOf(data, n) {
  const g = new Uint8ClampedArray(n);
  for (let i = 0, j = 0; i < n; i++, j += 4) g[i] = (data[j] * 77 + data[j + 1] * 150 + data[j + 2] * 29) >> 8;
  return g;
}
function otsu(g) {
  const hist = new Float64Array(256);
  for (const v of g) hist[v]++;
  let sum = 0; for (let i = 0; i < 256; i++) sum += i * hist[i];
  let sumB = 0, wB = 0, best = 0, t = 128;
  for (let i = 0; i < 256; i++) {
    wB += hist[i]; if (!wB) continue;
    const wF = g.length - wB; if (!wF) break;
    sumB += i * hist[i];
    const between = wB * wF * ((sumB / wB) - ((sum - sumB) / wF)) ** 2;
    if (between > best) { best = between; t = i; }
  }
  return t;
}
function integral(g, w, h) {
  const s = new Float64Array((w + 1) * (h + 1)), q = new Float64Array((w + 1) * (h + 1));
  for (let y = 0; y < h; y++) {
    let rs = 0, rq = 0;
    for (let x = 0; x < w; x++) {
      const v = g[y * w + x]; rs += v; rq += v * v;
      s[(y + 1) * (w + 1) + x + 1] = s[y * (w + 1) + x + 1] + rs;
      q[(y + 1) * (w + 1) + x + 1] = q[y * (w + 1) + x + 1] + rq;
    }
  }
  return { s, q };
}
/** Bağlı bileşenler (4-komşu): {x0,y0,x1,y1,n} listesi. */
function components(mask, w, h, limit = 200000) {
  const label = new Int32Array(w * h), out = [], stack = new Int32Array(w * h);
  let id = 0;
  for (let i = 0; i < mask.length; i++) {
    if (!mask[i] || label[i]) continue;
    id++; let top = 0; stack[top++] = i; label[i] = id;
    let x0 = w, y0 = h, x1 = 0, y1 = 0, n = 0;
    while (top) {
      const p = stack[--top], x = p % w, y = (p / w) | 0; n++;
      if (x < x0) x0 = x; if (x > x1) x1 = x; if (y < y0) y0 = y; if (y > y1) y1 = y;
      if (x > 0 && mask[p - 1] && !label[p - 1]) { label[p - 1] = id; stack[top++] = p - 1; }
      if (x < w - 1 && mask[p + 1] && !label[p + 1]) { label[p + 1] = id; stack[top++] = p + 1; }
      if (y > 0 && mask[p - w] && !label[p - w]) { label[p - w] = id; stack[top++] = p - w; }
      if (y < h - 1 && mask[p + w] && !label[p + w]) { label[p + w] = id; stack[top++] = p + w; }
    }
    out.push({ x0, y0, x1, y1, n });
    if (out.length > limit) break;
  }
  return out;
}
const median = list => { if (!list.length) return 0; const s = [...list].sort((a, b) => a - b); return s[s.length >> 1]; };
function canvasOf(w, h) {
  const c = typeof OffscreenCanvas !== "undefined" ? new OffscreenCanvas(w, h) : Object.assign(document.createElement("canvas"), { width: w, height: h });
  return c;
}

/** Fotoğrafı OCR'a hazırlar. Dönen tuvaller doğrudan Tesseract'a verilir. */
export async function prepareLabImage(source, rotation = 0) {
  const blob = source instanceof Blob ? source : await (await fetch(source)).blob();
  const bitmap = await createImageBitmap(blob, { imageOrientation: "from-image" });
  try {
    // Kullanıcının döndürmesi önce uygulanır.
    const turned = rotation % 180 !== 0;
    const W = turned ? bitmap.height : bitmap.width, H = turned ? bitmap.width : bitmap.height;
    const base = canvasOf(W, H), bctx = base.getContext("2d", { willReadFrequently: true });
    bctx.translate(W / 2, H / 2); bctx.rotate(rotation * Math.PI / 180); bctx.drawImage(bitmap, -bitmap.width / 2, -bitmap.height / 2);

    // ── Çözümleme kopyası
    const a = Math.min(1, ANALYSIS_SIDE / Math.max(W, H)), aw = Math.max(1, Math.round(W * a)), ah = Math.max(1, Math.round(H * a));
    const ac = canvasOf(aw, ah), actx = ac.getContext("2d", { willReadFrequently: true });
    actx.drawImage(base, 0, 0, aw, ah);
    const ag = grayOf(actx.getImageData(0, 0, aw, ah).data, aw * ah);

    // 1) Kağıt: en büyük parlak bölge
    const t = otsu(ag), bright = new Uint8Array(ag.length);
    for (let i = 0; i < ag.length; i++) bright[i] = ag[i] > t ? 1 : 0;
    let crop = { x0: 0, y0: 0, x1: aw - 1, y1: ah - 1 };
    const paper = components(bright, aw, ah, 5000).sort((p, q) => q.n - p.n)[0];
    if (paper) {
      const area = (paper.x1 - paper.x0 + 1) * (paper.y1 - paper.y0 + 1) / (aw * ah);
      if (area > 0.04 && area < 0.97 && paper.n > aw * ah * 0.03) {
        const mx = Math.round((paper.x1 - paper.x0) * 0.015) + 2, my = Math.round((paper.y1 - paper.y0) * 0.015) + 2;
        crop = { x0: Math.max(0, paper.x0 - mx), y0: Math.max(0, paper.y0 - my), x1: Math.min(aw - 1, paper.x1 + mx), y1: Math.min(ah - 1, paper.y1 + my) };
      }
    }
    const cw = crop.x1 - crop.x0 + 1, ch = crop.y1 - crop.y0 + 1;
    const cg = new Uint8ClampedArray(cw * ch);
    for (let y = 0; y < ch; y++) for (let x = 0; x < cw; x++) cg[y * cw + x] = ag[(y + crop.y0) * aw + x + crop.x0];

    // 2) Yazı pikselleri (yerel ortalamadan belirgin koyu) → harf boyu ve eğim
    const { s } = integral(cg, cw, ch), r = Math.max(4, Math.round(Math.min(cw, ch) / 25));
    const text = new Uint8Array(cg.length), pts = [];
    for (let y = 0; y < ch; y++) for (let x = 0; x < cw; x++) {
      const xa = Math.max(0, x - r), xb = Math.min(cw, x + r + 1), ya = Math.max(0, y - r), yb = Math.min(ch, y + r + 1);
      const mean = (s[yb * (cw + 1) + xb] - s[ya * (cw + 1) + xb] - s[yb * (cw + 1) + xa] + s[ya * (cw + 1) + xa]) / ((xb - xa) * (yb - ya));
      if (cg[y * cw + x] < mean * 0.8 && cg[y * cw + x] < 200) { text[y * cw + x] = 1; if (pts.length < 60000) pts.push(x, y); }
    }
    const glyphs = components(text, cw, ch).filter(c => { const gh = c.y1 - c.y0 + 1, gw = c.x1 - c.x0 + 1; return gh >= 3 && gh <= ch / 6 && gw <= gh * 2.5 && c.n >= 4; });
    let charH = median(glyphs.map(c => c.y1 - c.y0 + 1)) || 10;  // çözümleme pikseli
    // Eğim: yatay izdüşüm keskinliği en yüksek açı
    let angle = 0, bestScore = -1;
    const score = deg => {
      const rad = deg * Math.PI / 180, sn = Math.sin(rad), cs = Math.cos(rad), rows = new Map();
      for (let i = 0; i < pts.length; i += 2) { const k = Math.round(-pts[i] * sn + pts[i + 1] * cs); rows.set(k, (rows.get(k) || 0) + 1); }
      let sum = 0; for (const v of rows.values()) sum += v * v; return sum;
    };
    for (let d = -8; d <= 8; d += 0.5) { const sc = score(d); if (sc > bestScore) { bestScore = sc; angle = d; } }
    for (let d = angle - 0.5; d <= angle + 0.5; d += 0.1) { const sc = score(d); if (sc > bestScore) { bestScore = sc; angle = d; } }
    if (Math.abs(angle) < 0.15) angle = 0;

    // 3) Ölçek: harfler ~TARGET_CHAR piksel olsun
    const charOrig = charH / a;
    let scale = Math.min(5, Math.max(1, TARGET_CHAR / Math.max(4, charOrig)));
    const ox = crop.x0 / a, oy = crop.y0 / a, ow = cw / a, oh = ch / a;
    if (ow * oh * scale * scale > MAX_PIXELS) scale = Math.sqrt(MAX_PIXELS / (ow * oh));
    const fw = Math.round(ow * scale), fh = Math.round(oh * scale);
    const out = canvasOf(fw, fh), octx = out.getContext("2d", { willReadFrequently: true });
    octx.fillStyle = "#fff"; octx.fillRect(0, 0, fw, fh);
    octx.imageSmoothingQuality = "high";
    octx.translate(fw / 2, fh / 2); octx.rotate(-angle * Math.PI / 180); octx.scale(scale, scale);
    octx.drawImage(base, -(ox + ow / 2), -(oy + oh / 2));
    octx.setTransform(1, 0, 0, 1, 0, 0);

    // 4) Aydınlatma düzeltme: gri / bulanık arka plan
    const img = octx.getImageData(0, 0, fw, fh), g = grayOf(img.data, fw * fh);
    const small = Math.max(1, Math.round(TARGET_CHAR / 4));
    const bw = Math.max(1, Math.round(fw / small)), bh = Math.max(1, Math.round(fh / small));
    const bc = canvasOf(bw, bh), bx = bc.getContext("2d", { willReadFrequently: true });
    bx.filter = `blur(${Math.max(2, Math.round(TARGET_CHAR * 1.6 / small))}px)`;
    bx.drawImage(out, 0, 0, bw, bh);
    const bg = grayOf(bx.getImageData(0, 0, bw, bh).data, bw * bh);
    const norm = new Uint8ClampedArray(fw * fh);
    for (let y = 0; y < fh; y++) {
      const by = Math.min(bh - 1, (y / small) | 0);
      for (let x = 0; x < fw; x++) {
        const back = Math.max(40, bg[by * bw + Math.min(bw - 1, (x / small) | 0)]);
        norm[y * fw + x] = Math.min(255, g[y * fw + x] * 245 / back);
      }
    }
    // kontrast germe (%1–%99)
    const hist = new Uint32Array(256); for (const v of norm) hist[v]++;
    const pct = p => { let c = 0; for (let i = 0; i < 256; i++) if ((c += hist[i]) >= norm.length * p) return i; return 255; };
    const lo = pct(0.01), hi = Math.max(lo + 20, pct(0.6));
    for (let i = 0; i < norm.length; i++) norm[i] = Math.max(0, Math.min(255, (norm[i] - lo) * 255 / (hi - lo)));
    const enhanced = canvasOf(fw, fh), ectx = enhanced.getContext("2d");
    for (let i = 0, j = 0; i < norm.length; i++, j += 4) { img.data[j] = img.data[j + 1] = img.data[j + 2] = norm[i]; img.data[j + 3] = 255; }
    ectx.putImageData(img, 0, 0);

    // 5) Sauvola eşikleme
    const { s: S, q: Q } = integral(norm, fw, fh), R = Math.max(8, Math.round(TARGET_CHAR * 0.9)), k = 0.22;
    const bin = new ImageData(fw, fh);
    for (let y = 0; y < fh; y++) {
      const ya = Math.max(0, y - R), yb = Math.min(fh, y + R + 1);
      for (let x = 0; x < fw; x++) {
        const xa = Math.max(0, x - R), xb = Math.min(fw, x + R + 1), area = (xb - xa) * (yb - ya);
        const i1 = yb * (fw + 1) + xb, i2 = ya * (fw + 1) + xb, i3 = yb * (fw + 1) + xa, i4 = ya * (fw + 1) + xa;
        const m = (S[i1] - S[i2] - S[i3] + S[i4]) / area, v = Math.max(0, (Q[i1] - Q[i2] - Q[i3] + Q[i4]) / area - m * m);
        const th = m * (1 + k * (Math.sqrt(v) / 128 - 1));
        const val = norm[y * fw + x] <= th && norm[y * fw + x] < 215 ? 0 : 255, j = (y * fw + x) * 4;
        bin.data[j] = bin.data[j + 1] = bin.data[j + 2] = val; bin.data[j + 3] = 255;
      }
    }
    const binary = canvasOf(fw, fh); binary.getContext("2d").putImageData(bin, 0, 0);
    return { color: out, enhanced, binary, angle, scale, charHeight: charOrig * scale, crop: { x: ox, y: oy, w: ow, h: oh } };
  } finally { bitmap.close?.(); }
}

/** Tesseract bloklarını satır metnine çevirir; geniş boşluk sütun ayrımı olarak korunur. */
export function blocksToText(blocks) {
  return (blocks || []).flatMap(b => b.paragraphs.flatMap(p => p.lines.map(line => {
    let last = 0;
    return line.words.map(w => {
      const gap = w.bbox.x0 - last, h = w.bbox.y1 - w.bbox.y0, sep = last && gap > Math.max(20, h * 2.1) ? "    " : " ";
      last = w.bbox.x1; return sep + w.text;
    }).join("").trim();
  }))).join("\n");
}

/** Fotoğrafı EXIF yönü + kullanıcı döndürmesiyle tuvale çizer (en uzun kenar ≤ maxSide). */
export async function orientedCanvas(source, rotation = 0, maxSide = 3200) {
  const blob = source instanceof Blob ? source : await (await fetch(source)).blob();
  const bitmap = await createImageBitmap(blob, { imageOrientation: "from-image" });
  try {
    const k = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
    const w = Math.round(bitmap.width * k), h = Math.round(bitmap.height * k), turned = rotation % 180 !== 0;
    const c = canvasOf(turned ? h : w, turned ? w : h), x = c.getContext("2d", { willReadFrequently: true });
    x.fillStyle = "#fff"; x.fillRect(0, 0, c.width, c.height); x.imageSmoothingQuality = "high";
    x.translate(c.width / 2, c.height / 2); x.rotate(rotation * Math.PI / 180); x.drawImage(bitmap, -w / 2, -h / 2, w, h);
    return c;
  } finally { bitmap.close?.(); }
}

/**
 * Fişi tarar: { text, values, passes, engine }. values: lab-report.js mergeLabPasses çıktısı
 * (Parametre | Sonuç | Birim | Alt | Üst | İşaret | Kod | ?).
 * Birincil motor PaddleOCR (PP-OCRv4, yerel ONNX); üç görüntü varyantı okunur, değerler alan alan oylanır,
 * hematoloji kimlikleriyle (MCV = HCT/RBC…) çapraz denetlenir. Model açılamazsa Tesseract'a düşer.
 * @param {object} opts Tesseract (yedek motor: window.Tesseract ya da onu yükleyen işlev), rotation, progress(msg), signal
 */
export async function scanLabPhoto(source, { Tesseract, rotation = 0, progress = () => {}, signal } = {}) {
  const { mergeLabPasses } = await import("./lab-report.js?v=3");
  try {
    const paddle = await import("./lab-paddle.js?v=1");
    progress("Fotoğraf hazırlanıyor (kağıt kırpma, eğim, büyütme)…");
    const [base, prepared] = await Promise.all([orientedCanvas(source, rotation), prepareLabImage(source, rotation)]);
    signal?.throwIfAborted();
    const plan = [[base, 2], [prepared.color, 1], [prepared.enhanced, 1]];
    const passes = [];
    for (const [i, [canvas, up]] of plan.entries()) {
      const words = await paddle.paddleRead(canvas, { detUpscale: up, signal, progress,
        onStep: (done, total) => progress(`Fotoğraf okunuyor · %${Math.min(99, Math.round((i + done / total) / plan.length * 100))}`) });
      passes.push(paddle.wordsToLines(words).join("\n"));
    }
    return { text: passes[0], values: mergeLabPasses(passes).slice(0, 18000), passes, prepared, engine: "paddle" };
  } catch (error) {
    if (signal?.aborted || !Tesseract) throw error;
    console.warn("PaddleOCR açılamadı, Tesseract kullanılıyor:", error);
  }
  // Tesseract nesnesi ya da onu yükleyen işlev verilebilir
  const engine = typeof Tesseract === "function" && !Tesseract.createWorker ? await Tesseract() : Tesseract;
  return scanWithTesseract(source, { Tesseract: engine, rotation, progress, signal, mergeLabPasses });
}

async function scanWithTesseract(source, { Tesseract, rotation, progress, signal, mergeLabPasses }) {
  progress("Fotoğraf hazırlanıyor (kağıt kırpma, eğim, büyütme)…");
  const prepared = await prepareLabImage(source, rotation);
  signal?.throwIfAborted();
  const worker = await Tesseract.createWorker("eng", 1, { workerPath: "/vendor/ocr-worker.js", corePath: "/vendor/tesseract-core-lstm.wasm.js",
    langPath: location.origin + "/vendor/lang", workerBlobURL: false, cacheMethod: "none" });
  try {
    await worker.setParameters({ preserve_interword_spaces: "1", user_defined_dpi: "300" });
    const plan = [[prepared.enhanced, "6"], [prepared.binary, "6"], [prepared.enhanced, "4"]];
    const passes = [];
    for (const [i, [image, psm]] of plan.entries()) {
      signal?.throwIfAborted();
      progress(`Fotoğraf taranıyor · ${i + 1}/${plan.length}`);
      await worker.setParameters({ tessedit_pageseg_mode: psm });
      const input = typeof OffscreenCanvas !== "undefined" && image instanceof OffscreenCanvas ? await image.convertToBlob({ type: "image/png" }) : image;
      passes.push((await worker.recognize(input, {}, { text: true, blocks: true })).data);
    }
    const texts = passes.map(p => blocksToText(p.blocks) || p.text);
    return { text: texts[0], values: mergeLabPasses(texts).slice(0, 18000), passes: texts, prepared, engine: "tesseract" };
  } finally { await worker.terminate(); }
}
