// Faturadan stok girişi — belge okuyucu (DOM kullanmaz; tarayıcıda ve testte aynı kod çalışır).
// Girdi: konumlu kelimeler (PDF metin katmanı ya da OCR). Sütunlar başlık yazısına güvenilmeden sayıların hizasından
// bulunur; hangi sütunun adet, birim fiyat, iskonto, KDV ve tutar olduğu satırlardaki hesap tutarlılığından
// (adet × fiyat − iskonto + KDV) çıkarılır, başlık kelimeleri yalnız ipucudur. Çok satıra bölünmüş ürün adları,
// "8,0 / Adet" gibi alt alta yazılmış hücreler, lot / SKT satırları ve belge toplamları da okunur.

export const VAT_RATES = [0, 1, 8, 10, 18, 20];
export const norm = v => String(v ?? "").toLocaleLowerCase("tr").replace(/ı/g, "i").normalize("NFKD").replace(/[̀-ͯ]/g, "").replace(/[^a-z0-9]+/g, " ").trim();
const round2 = n => Math.round((Number(n) || 0) * 100) / 100;
const median = a => { if (!a.length) return 0; const s = [...a].sort((x, y) => x - y); return s[s.length >> 1]; };
const near = (a, b, rel = 0.012, abs = 0.06) => Number.isFinite(a) && Number.isFinite(b) && Math.abs(a - b) <= Math.max(abs, Math.abs(b) * rel);

/** Türkçe/İngilizce sayı yazımı: 1.203,01 · 1,203.01 · 9624.08 · 8,0 · %14,00 · 22.885,27TL */
export function money(text) {
  let s = String(text ?? "").replace(/(?:₺|TL|TRY)$/i, "").replace(/^(?:₺|TL)/i, "").replace(/[%\s]/g, "");
  if (!s || !/^-?[\d.,]+$/.test(s) || !/\d/.test(s)) return NaN;
  const neg = s.startsWith("-"); if (neg) s = s.slice(1);
  const lc = s.lastIndexOf(","), ld = s.lastIndexOf(".");
  if (lc >= 0 && ld >= 0) s = lc > ld ? s.replace(/\./g, "").replace(",", ".") : s.replace(/,/g, "");
  else if (lc >= 0) s = /^\d{1,3}(,\d{3}){2,}$/.test(s) ? s.replace(/,/g, "") : s.replace(/,(?=.*,)/g, "").replace(",", ".");
  else if (ld >= 0 && /^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, "");
  else if (ld >= 0) s = s.replace(/\.(?=.*\.)/g, "");
  const n = Number(s);
  return neg ? -n : n;
}

const NUM_TOKEN = /^%?-?(?:\d{1,3}(?:[.,]\d{3})+|\d+)(?:[.,]\d{1,4})?%?(?:TL|₺)?$/i;
const DATE = /\b(\d{1,2})[./-](\d{1,2})[./-](\d{4})\b/;
const isoDate = m => { const d = +m[1], mo = +m[2], y = +m[3]; return d >= 1 && d <= 31 && mo >= 1 && mo <= 12 && y > 1990 && y < 2100 ? `${y}-${String(mo).padStart(2, "0")}-${String(d).padStart(2, "0")}` : ""; };
const UNIT = /^(adet|ad|ad\.|adt|kutu|kt|paket|pk|pkt|şişe|sise|flakon|fl|ampul|amp|tüp|tup|kg|gr|g|lt|l|ml|mt|m|çift|cift|takım|takim|koli|tablet|tb|blister|set|doz|c62|niu|kgm|ltr|mlt|grm|pa|bx)$/i;
const UNIT_NAME = {adet: "Adet", ad: "Adet", "ad.": "Adet", adt: "Adet", c62: "Adet", niu: "Adet", kutu: "Kutu", kt: "Kutu", bx: "Kutu", paket: "Paket", pk: "Paket", pkt: "Paket", pa: "Paket", "şişe": "Şişe", sise: "Şişe", flakon: "Flakon", fl: "Flakon", ampul: "Ampul", amp: "Ampul", "tüp": "Tüp", tup: "Tüp", kg: "Kg", kgm: "Kg", gr: "Gram", g: "Gram", grm: "Gram", lt: "Litre", l: "Litre", ltr: "Litre", ml: "mL", mlt: "mL", koli: "Koli", tablet: "Tablet", tb: "Tablet"};
const NOISE = /^(?:TL[İI]?|₺|TRY|[|.,;:()\[\]{}<>—–_*'"`~^=+-]+|[^A-Za-zÇĞİÖŞÜçğıöşü0-9]{1,3})$/i;
const LOT_LINE = /hareket\s*a[cç][ıi]klama|\blot\b|\bparti\b|seri\s*no|\bs\.?\s?k\.?\s?t\b|son\s*kul|miad|expir/i;
const STOP = /(mal\s*hizmet\s*toplam|ara\s*toplam|genel\s*toplam|toplam\s*[iı]skonto|kdv\s*matrah|hesaplanan\s*kdv|vergiler\s*dahil|[öo]denecek|yaln[ıi]z\b|^toplam\b|toplam[ıi]\s*:|banka\s*bilgi|iban\b)/i;

/** Satırlar: kelimeler y eksenine göre kümelenir (OCR'de hafif eğiklik giderilir). */
export function toLines(words) {
  const ws = words.filter(w => w && String(w.t ?? "").trim()).map(w => ({...w, t: String(w.t).trim(), p: w.p || 0, h: Math.max(1, w.y1 - w.y0), yc: (w.y0 + w.y1) / 2, xc: (w.x0 + w.x1) / 2}));
  // Eğiklik: OCR satır kimliği varsa satırdaki ilk/son kelimenin eğiminden ortanca açı alınıp düzeltilir.
  const byLine = new Map();
  for (const w of ws) if (w.line != null) { const k = w.p + ":" + w.line; if (!byLine.has(k)) byLine.set(k, []); byLine.get(k).push(w); }
  const slopes = [];
  for (const arr of byLine.values()) if (arr.length >= 3) { arr.sort((a, b) => a.x0 - b.x0); const a = arr[0], b = arr.at(-1); if (b.xc - a.xc > 50) slopes.push((b.yc - a.yc) / (b.xc - a.xc)); }
  const slope = slopes.length >= 3 ? median(slopes) : 0;
  if (Math.abs(slope) > 0.002 && Math.abs(slope) < 0.2) for (const w of ws) { const d = -slope * w.xc; w.yc += d; w.y0 += d; w.y1 += d; }
  const hMed = median(ws.map(w => w.h)) || 10;
  ws.sort((a, b) => a.p - b.p || a.yc - b.yc || a.x0 - b.x0);
  const lines = [];
  for (const w of ws) {
    const L = lines.at(-1);
    if (L && L.p === w.p && Math.abs(w.yc - L.yc) <= Math.min(L.h, w.h, hMed * 1.4) * 0.5) { L.words.push(w); L.yc = (L.yc * (L.words.length - 1) + w.yc) / L.words.length; L.h = Math.max(L.h, w.h); }
    else lines.push({p: w.p, yc: w.yc, h: w.h, words: [w]});
  }
  for (const L of lines) { L.words.sort((a, b) => a.x0 - b.x0); L.text = L.words.map(w => w.t).join(" "); L.y = L.p * 1e6 + L.yc; }
  return {lines, hMed};
}

/** Kelime "sayı" mı? Barkod (8+ rakam ayırıcısız) ve tarih sayı sayılmaz. */
function numInfo(t) {
  const s = t.replace(/^\(|\)$/g, "");
  if (!NUM_TOKEN.test(s) || /^\d{8,}$/.test(s) || DATE.test(s)) return null;
  const v = money(s);
  return Number.isFinite(v) ? {v, pct: /%/.test(s), int: /^\d+$/.test(s) || /[.,]0{1,4}$/.test(s)} : null;
}

const HEAD = [
  ["barcode", /barkod|gtin|\bean\b/], ["code", /\bkod/], ["discAmt", /(iskonto|indirim)\s*tutar/], ["discPct", /(iskonto|indirim|isk)\s*(oran|%|yuzde)|^isk\s*$/],
  ["vatAmt", /kdv\s*tutar|vergi\s*tutar/], ["vatPct", /kdv\s*(oran|%)|^kdv$|vergi\s*oran|^%?\s*kdv\s*%?$/], ["total", /mal\s*hizmet\s*tutar|tutar|toplam|bakiye|net\s*fiyat\s*toplam/],
  ["price", /birim\s*fiyat|b\s*fiyat|fiyat|liste/], ["qty", /miktar|adet|mik$|^ad$/], ["no", /^(sira|s\s*no|no|sira\s*no)$/],
  ["name", /mal\s*hizmet|urun|aciklama|malzeme|cinsi|stok\s*ad|hizmet|description|madde|izahat/],
];
const headKind = text => { const n = norm(text); for (const [k, re] of HEAD) if (re.test(n)) return k; return ""; };

/** Başlık bandı: anahtar kelime yoğun satır ve hemen üst/altındaki satırlar; kelimeler x örtüşmesiyle hücrelere toplanır. */
function findHeader(lines, hMed) {
  let best = null;
  lines.forEach((L, i) => {
    if (L.words.some(w => numInfo(w.t)) && L.words.filter(w => numInfo(w.t)).length > 1) return;
    const n = norm(L.text);
    const hits = ["miktar", "adet", "fiyat", "tutar", "kdv", "iskonto", "barkod", "mal hizmet", "urun", "aciklama", "birim"].filter(k => n.includes(k)).length;
    if (hits >= 2 && (!best || hits > best.hits)) best = {i, hits};
  });
  if (!best) return null;
  const anchor = lines[best.i];
  const band = lines.filter(L => L.p === anchor.p && Math.abs(L.yc - anchor.yc) <= hMed * 3.2 && L.words.filter(w => numInfo(w.t)).length <= 1 && !STOP.test(L.text) && !DATE.test(L.text) && !L.words.some(w => /:$/.test(w.t) || /\d{4}/.test(w.t) || w.t.length > 24));
  // Bant komşu satırlar arası boşlukla sınırlanır (başlık hücreleri sıkışık, üstteki adres bloğu ayrı).
  const ws = band.flatMap(L => L.words);
  const cells = [];
  for (const w of ws.sort((a, b) => a.x0 - b.x0)) {
    const c = cells.find(c => c.words.some(o => Math.abs(o.yc - w.yc) < hMed * 0.6) ? w.x0 - c.x1 < hMed * 0.6 && w.x1 > c.x0 : Math.min(w.x1, c.x1) - Math.max(w.x0, c.x0) > -hMed * 0.1);
    if (c) { c.words.push(w); c.x0 = Math.min(c.x0, w.x0); c.x1 = Math.max(c.x1, w.x1); }
    else cells.push({x0: w.x0, x1: w.x1, yc: w.yc, words: [w]});
  }
  for (const c of cells) { c.words.sort((a, b) => a.yc - b.yc || a.x0 - b.x0); c.text = c.words.map(w => w.t).join(" "); c.kind = headKind(c.text); }
  return {y: Math.max(...band.map(L => L.y)), top: Math.min(...band.map(L => L.y)), p: anchor.p, cells: cells.filter(c => c.kind)};
}

/** Okuma sırası: dikeyde yarım satırdan az kayan kelimeler (OCR eğimi) aynı satır sayılır, satır içinde soldan sağa. */
function readingOrder(words, hMed) {
  const lines = [];
  for (const w of [...words].sort((a, b) => a.yc - b.yc)) {
    let L = null, d = hMed * 0.5;
    for (const c of lines) { const dd = Math.abs(c.y - w.yc); if (dd <= d) { d = dd; L = c; } }
    if (L) { L.ws.push(w); L.y += (w.yc - L.y) / L.ws.length; } else lines.push({y: w.yc, ws: [w]});
  }
  // Yalnız 1-2 harflik küçük harfli kırıntılardan oluşan satır (tablo çizgisi / leke) atılır; birim kısaltmaları kalır.
  const crumb = w => /^[A-Za-zÇĞİÖŞÜçğıöşü.,'`]{1,2}$/.test(w.t) && /[a-zçğıöşü.,'`]/.test(w.t) && !UNIT_TAIL.test(w.t.replace(/[.,]$/, ""));
  const keep = lines.length > 1 ? lines.filter(L => !L.ws.every(crumb)) : lines;
  // Satır içinde komşusundan uzakta tek başına duran kırıntı da atılır (ör. ad sonundan uzaktaki "o").
  return keep.sort((a, b) => a.y - b.y).flatMap(L => {
    const ws = L.ws.sort((a, b) => a.x0 - b.x0);
    return ws.filter((w, i) => !crumb(w) || ws.length < 2 || !((i ? w.x0 - ws[i - 1].x1 : Infinity) > hMed * 1.5 && (i < ws.length - 1 ? ws[i + 1].x0 - w.x1 : Infinity) > hMed * 1.5));
  });
}

/** Sayı sütunları: sağ kenar hizasına göre kümeler (sayılar sağa yaslı; % ve adet sütunları için merkez de denenir). */
function numericColumns(rowsTokens, hMed, minSupport) {
  const toks = rowsTokens.flat();
  const cols = [];
  for (const t of [...toks].sort((a, b) => a.w.x1 - b.w.x1)) {
    const c = cols.find(c => Math.abs(c.x1 - t.w.x1) <= hMed * 1.6 || Math.abs(c.xc - t.w.xc) <= hMed * 0.9);
    if (c) { c.toks.push(t); c.x1 = median(c.toks.map(k => k.w.x1)); c.xc = median(c.toks.map(k => k.w.xc)); c.x0 = Math.min(c.x0, t.w.x0); }
    else cols.push({x1: t.w.x1, xc: t.w.xc, x0: t.w.x0, toks: [t]});
  }
  for (const c of cols) { c.rows = new Set(c.toks.map(t => t.row)); c.xMax = Math.max(...c.toks.map(t => t.w.x1)); }
  return cols.filter(c => c.rows.size >= minSupport).sort((a, b) => a.xc - b.xc);
}

/** Satırlardaki değerlerden sütun görevlerini bulur. */
function solveRoles(cols, groups, header) {
  const val = (c, g) => g.vals.get(c)?.v;
  const label = c => { if (!header) return ""; let best = "", ov = 0; for (const h of header.cells) { const o = Math.min(h.x1 + 4, c.xMax) - Math.max(h.x0 - 4, c.x0); if (o > ov) { ov = o; best = h.kind; } } return best; };
  cols.forEach((c, i) => { c.i = i; c.label = label(c); const vs = groups.map(g => val(c, g)).filter(Number.isFinite); c.vals = vs;
    c.pctLike = vs.length && vs.every(v => v >= 0 && v <= 100);
    c.vatLike = vs.length && vs.every(v => VAT_RATES.includes(Math.round(v * 100) / 100));
    c.pctFlag = c.toks.filter(t => t.pct).length >= c.toks.length / 2;
    c.intLike = vs.length && vs.filter(v => Math.abs(v - Math.round(v)) < 1e-9).length >= vs.length * 0.8;
    c.seq = vs.length >= 2 && vs.every((v, k) => v === k + 1);
  });
  const usable = cols.filter(c => !c.seq && !["no", "barcode", "code", "name"].includes(c.label));
  let best = null;
  const pctCols = usable.filter(c => c.pctLike), vatCols = usable.filter(c => c.vatLike || (c.pctFlag && c.pctLike));
  for (const q of usable) for (const p of usable) {
    if (q === p || q.pctFlag || p.pctFlag) continue;
    let score = (q.label === "qty" ? 3 : 0) + (p.label === "price" ? 3 : 0) + (q.intLike ? 1 : 0) + (q.i < p.i ? 0.5 : 0);
    const roles = {qty: q, price: p};
    const bases = groups.map(g => val(q, g) * val(p, g));
    // İskonto: oran + tutar sütun çiftleri adaydır; "iskonto yok" dahil her aday KDV ve tutar sütunlarıyla birlikte
    // puanlanır (çoğu satırda iskonto 0 iken KDV sütunlarının iskonto sanılmasını önler).
    const discCands = [null];
    for (const d of pctCols) { if (d === q || d === p) continue;
      for (const t of usable) { if ([q, p, d].includes(t)) continue;
        let s = 0, bad = 0;
        groups.forEach((g, k) => { if (!(val(d, g) > 0 && bases[k] > 0)) return;
          if (val(t, g) > 0 && near(val(t, g), bases[k] * val(d, g) / 100)) s++; else bad++; });
        // Az sayıda satırda iskonto olabilir; yeter ki oranı olan satırların çoğunda tutar uysun.
        if (s >= 1 && bad <= Math.floor(s * 0.34)) discCands.push({pct: d, amt: t, s}); } }
    let bestD = null;
    for (const disc of discCands) {
      const R = {...roles};
      let sc = score;
      const nets = groups.map((g, k) => {
        if (!disc) return bases[k];
        const a = val(disc.amt, g), d = val(disc.pct, g);
        return Number.isFinite(a) && near(a, bases[k] * (d || 0) / 100) ? bases[k] - a : bases[k] * (1 - (d || 0) / 100);
      });
      if (disc) {
        R.discPct = disc.pct; R.discAmt = disc.amt;
        sc += disc.s * 2 + (disc.pct.label === "discPct" ? 2 : 0) - (/^vat/.test(disc.pct.label) ? 4 : 0) - (/^vat/.test(disc.amt.label) ? 4 : 0);
      }
      // KDV oranı ve tutarı.
      let vat = null, vatScore = 0;
      for (const v of vatCols) { if (Object.values(R).includes(v)) continue;
        let s = v.label === "vatPct" ? 1 : 0, amt = null, amtS = 0;
        if (/^disc/.test(v.label)) s -= 3;
        for (const t of usable) { if (Object.values(R).includes(t) || t === v) continue;
          const m = groups.reduce((a, g, k) => a + (val(t, g) > 0 && nets[k] > 0 && val(v, g) > 0 && near(val(t, g), nets[k] * val(v, g) / 100, 0.02, 0.06) ? 1 : 0), 0);
          if (m > amtS) { amtS = m; amt = t; } }
        s += amtS * 2;
        if (s > vatScore || (!vat && (v.label === "vatPct" || v.vatLike))) { vatScore = s; vat = {pct: v, amt: amtS ? amt : null}; } }
      if (vat) { R.vatPct = vat.pct; if (vat.amt) R.vatAmt = vat.amt; sc += vatScore + 0.5; }
      // Tutar sütunları: iskontosuz (adet × fiyat), net ya da KDV dahil.
      let totalBest = null, tScore = 0;
      for (const t of usable) { if (Object.values(R).includes(t)) continue;
        const kinds = {gross: 0, net: 0, incl: 0};
        groups.forEach((g, k) => { const x = val(t, g); if (!Number.isFinite(x) || !(bases[k] > 0)) return; const vr = R.vatPct ? val(R.vatPct, g) || 0 : 0;
          if (near(x, bases[k])) kinds.gross++; if (disc && near(x, nets[k])) kinds.net++; if (vr && near(x, nets[k] * (1 + vr / 100), 0.015, 0.08)) kinds.incl++; });
        const kind = Object.entries(kinds).sort((a, b) => b[1] - a[1])[0];
        const s = kind[1] * 3 + (t.label === "total" ? 2 : 0);
        if (kind[1] && s > tScore) { tScore = s; totalBest = {col: t, kind: kind[0] === "gross" && !disc ? "net" : kind[0]}; } }
      if (totalBest) { R.total = totalBest.col; R.totalKind = totalBest.kind; sc += tScore; }
      if (!bestD || sc > bestD.sc) bestD = {sc, R};
    }
    Object.assign(roles, bestD.R); score = bestD.sc;
    if (!best || score > best.score) best = {score, roles};
  }
  // Fiyat sütunu bulunamazsa (yalnız adet + tutar): adet tam sayı sütunu, tutar en sağdaki sütun.
  if (!best || !best.roles.total && best.score < 4) {
    const qty = usable.find(c => c.label === "qty") || usable.find(c => c.intLike && !c.pctFlag);
    const total = [...usable].reverse().find(c => c !== qty && !c.pctFlag && !c.vatLike);
    const vat = usable.find(c => c !== qty && c !== total && (c.vatLike || c.pctFlag));
    if (qty && total) return {qty, total, totalKind: "net", ...(vat ? {vatPct: vat} : {})};
  }
  return best?.roles || null;
}

const COMPANY = /(a\.?\s?ş\.?|\bltd|şti|ştı|\bsan\.|\btic\.|ecza\s*depo|limited|anonim|pazarlama|ticaret|gıda|veteriner|medikal|ilaç|ilac|dağıtım|dagitim|kimya|tarım|tarim|hayvancılık)/i;
const CUSTOMER = /^(sayın|sayin|alıcı|alici|cari\s*ad|müşteri|musteri|teslim\s*alan|fatura\s*adresi)/i;

/** Belge başlığı: tedarikçi, VKN, fatura no, tarih, ETTN ve belge toplamları. */
export function readMeta(lines) {
  const meta = {supplier: "", taxId: "", number: "", date: "", ettn: "", totals: {}};
  const custIdx = lines.findIndex(L => CUSTOMER.test(L.text.trim()));
  const top = (custIdx > 0 ? lines.slice(0, custIdx) : lines.slice(0, 12)).filter(L => /[A-Za-zÇĞİÖŞÜçğıöşü]{3}/.test(L.text) && !/^(e-?fatura|e-?ar[sş]iv|fatura|cari\s*hesap|sayfa|tarih)/i.test(L.text.trim()));
  meta.supplier = (top.find(L => COMPANY.test(L.text)) || top.find(L => L.text.length > 5) || {text: ""}).text.replace(/\s{2,}/g, " ").replace(/\s*(tel|vkn|vergi).*$/i, "").trim();
  const suffix = meta.supplier.match(/^(.*?(?:\bA\.?\s?Ş\.?|\bLTD\.?\s*ŞT[İI]\.?|L[İI]M[İI]TED\s+Ş[İI]RKET[İI]|ANON[İI]M\s+Ş[İI]RKET[İI]|DEPOSU))(?=\s|$)/i);
  meta.supplier = (suffix ? suffix[1] : meta.supplier).slice(0, 160);
  const all = lines.map(L => L.text);
  const head = custIdx > 0 ? all.slice(0, custIdx).join("\n") : all.slice(0, 15).join("\n");
  meta.taxId = (head.match(/(?:VKN|V\.K\.N|Vergi\s*(?:Kimlik\s*)?No|TCKN)\s*[:.]?\s*(\d{10,11})/i) || [])[1] || "";
  const text = all.join("\n");
  meta.number = (text.match(/\b([A-Z0-9]{3}20\d{2}\d{9})\b/) || text.match(/(?:fatura|belge|evrak)\s*(?:no|numaras[ıi])\s*[:.]?\s*((?=[A-Z0-9-]*\d)[A-Z0-9][A-Z0-9-]{2,24})\b/i) || [])[1] || "";
  if (!meta.number) { const m = text.match(/\b([A-ZÇĞİÖŞÜ]{2,4}\d{6,12})\b/); if (m) meta.number = m[1]; }
  const fd = text.match(/fatura\s*tarihi\s*[:.]?\s*(\d{1,2})[./-](\d{1,2})[./-](\d{4})/i);
  if (fd) meta.date = isoDate([0, fd[1], fd[2], fd[3]]);
  if (!meta.date) for (const L of lines) { if (/vade|s\.?k\.?t|son\s*kul|hareket|yazd[ıi]r|bask[ıi]/i.test(L.text)) continue; const m = L.text.match(DATE); if (m && isoDate(m)) { meta.date = isoDate(m); break; } }
  meta.ettn = (text.match(/ETTN\s*[:.]?\s*([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i) || [])[1] || "";
  const LABELS = [["payable", /[öo]denecek\s*tutar|vergiler\s*dahil\s*toplam|genel\s*toplam|fatura\s*toplam|toplam\s*tutar\s*\(kdv\s*dahil\)/i], ["vat", /hesaplanan\s*kdv|toplam\s*kdv|kdv\s*toplam/i],
    ["discount", /toplam\s*[iı]skonto|toplam\s*indirim/i], ["goods", /mal\s*hizmet\s*toplam|ara\s*toplam/i], ["base", /kdv\s*matrah/i]];
  for (const L of lines) for (const [k, re] of LABELS) {
    if (meta.totals[k] != null || !re.test(L.text)) continue;
    const after = L.text.slice(L.text.search(re)).replace(re, "").replace(/\(%?\s*\d+\s*\)/, "");
    const toks = after.split(/\s+/).filter(t => !/%/.test(t));
    const tok = toks.find(t => /\d[.,]\d{2}(?:TL|₺)?$/i.test(t) && numInfo(t)) || toks.find(t => numInfo(t));
    if (tok) meta.totals[k] = numInfo(tok).v;
  }
  return meta;
}

/** Lot / SKT: "Hareket Açıklama : 250348¦14.04.2027", "Lot: A12 SKT: 03/2027", "Parti No 2103D033 S.K.T 31.01.2028" */
export function readLot(text) {
  const out = {lot: "", expiry: ""};
  const d = text.match(DATE);
  if (d) out.expiry = isoDate(d);
  else { const my = text.match(/(?:skt|s\.k\.t\.?|son\s*kul\w*(?:\s*tar\w*)?|miad|exp\w*)\s*[:.]?\s*(\d{1,2})[./-](\d{4})/i); if (my) out.expiry = `${my[2]}-${String(my[1]).padStart(2, "0")}-28`; }
  const named = text.match(/(?:lot|parti|seri)\s*(?:no|numaras[ıi])?\s*[:.]?\s*([A-Z0-9][A-Z0-9/-]{1,24})/i);
  if (named) out.lot = named[1];
  else { const m = text.match(/a[cç][ıi]klama\s*:?\s*([^¦|/\s]+)\s*[¦|/]/i); if (m && /[A-Z0-9]/i.test(m[1]) && m[1] !== ".") out.lot = m[1]; }
  return out;
}

/** Konumlu kelimelerden fatura. */
/** OCR düzeltmeleri: tablo çizgisinden gelen | ( ) artıkları, birbirine yapışmış "%20,00|1.655,34" hücreleri. */
// Ad içinde geçebilecek gerçek kısa küçük harfli sözcükler ve birimler; bunların dışındaki 1-2 harflik küçük kırıntılar atılır.
const SMALL_WORD = /^(?:ve|de|da|ya|ml|mg|gr|g|kg|lt|l|cc|mm|cm|cl|dl|iu|ad|tb|x)$/;
const UNIT_TAIL = /^(?:kg|gr|g|ml|lt|l|cc|mg|mm|cm|ad|tb|tab)$/i;
// OCR'nin ürün adının sonuna bıraktığı 1-2 harflik kırıntıları ("H es Re") ayıkla; birimleri ve rakamları koru.
export function trimTail(name) {
  const t = String(name || "").split(" ");
  // Yalnız küçük harf içeren 1-2 harflik kırıntılar atılır ("es", "Re", "o"); "A", "C" gibi büyük harfli varyant adları kalır.
  while (t.length > 2 && /^[A-Za-zÇĞİÖŞÜçğıöşü]{1,2}[.,]?$/.test(t.at(-1)) && /[a-zçğıöşü]/.test(t.at(-1)) && !UNIT_TAIL.test(t.at(-1).replace(/[.,]$/, ""))) t.pop();
  return t.join(" ");
}

export function cleanWords(words) {
  const out = [];
  for (const w of words || []) {
    let t = String(w?.t ?? "").trim();
    if (!t) continue;
    if (/\d/.test(t)) t = t.replace(/^[|(\[{!]+/, "").replace(/[|)\]}!]+$/, "") || t;
    const m = t.match(/^(?:[%9o][.,]?)?(\d{1,2}),(00)[1|lI!]?(\d{1,3}(?:\.\d{3})*,\d{2})(?:TL)?$/);
    if (m && VAT_RATES.includes(+m[1]) && w.x1 > w.x0) {
      const a = "%" + m[1] + "," + m[2], k = (w.x1 - w.x0) / t.length, cut = w.x0 + k * (t.length - m[3].length);
      out.push({...w, t: a, x1: cut - k * 0.5}, {...w, t: m[3], x0: cut});
      continue;
    }
    out.push(t === w.t ? w : {...w, t});
  }
  // Ayrı okunan para birimi ("204,53 TL") önündeki sayıya katılır; böylece "204,53TL" ile aynı sağ kenara hizalanır.
  const drop = new Set();
  for (const w of out) {
    if (!/^(?:TL|₺|TRY)$/i.test(w.t)) continue;
    const h = (w.y1 - w.y0) || 10, yc = (w.y0 + w.y1) / 2;
    let best = null, gap = h * 0.9;
    for (const o of out) {
      if (o === w || drop.has(o) || o.p !== w.p || !/\d[.,]\d{2}$/.test(o.t) || Math.abs((o.y0 + o.y1) / 2 - yc) > h * 0.5) continue;
      const g = w.x0 - o.x1;
      if (g >= -h * 0.2 && g < gap) { gap = g; best = o; }
    }
    if (best) { best.x1 = w.x1; drop.add(w); }
  }
  return drop.size ? out.filter(w => !drop.has(w)) : out;
}

export function parseWords(words, opts = {}) {
  const {lines, hMed} = toLines(cleanWords(words));
  if (!lines.length) throw new Error("Belgede okunabilir yazı bulunamadı.");
  const meta = readMeta(lines);
  const header = findHeader(lines, hMed);
  const stopIdx = lines.findIndex(L => (!header || L.y > header.y) && STOP.test(L.text) && L.words.filter(w => numInfo(w.t)).length <= 3);
  const body = lines.filter((L, i) => (!header || L.y > header.y) && (stopIdx < 0 || i < stopIdx));
  // Sayı adayları (satır başına), sütun kümeleri ve satır grupları.
  const cand = body.map((L, r) => L.words.map(w => ({w, r, ...(numInfo(w.t) || {})})).filter(t => Number.isFinite(t.v)));
  const multi = cand.filter(c => c.length >= 2);
  const support = Math.max(1, Math.min(3, Math.ceil(multi.length * 0.4)));
  let cols = numericColumns(cand.map((c, r) => c.map(t => ({...t, row: r}))), hMed, support);
  const group = () => {
    const toks = cols.flatMap(c => c.toks.map(t => ({...t, col: c}))).sort((a, b) => body[a.r].y - body[b.r].y || a.w.x0 - b.w.x0);
    const gs = [];
    for (const t of toks) {
      const y = body[t.r].y, g = gs.at(-1);
      if (g && g.vals.has(t.col) && g.ys.includes(y)) continue; // aynı satırda aynı sütuna ikinci sayı (ad içindeki ölçü)
      if (g && y - g.y0 <= hMed * 1.6 && !g.vals.has(t.col)) { g.vals.set(t.col, t); g.ys.push(y); }
      else gs.push({y0: y, ys: [y], vals: new Map([[t.col, t]])});
    }
    for (const g of gs) g.y = median(g.ys);
    return gs.filter(g => g.vals.size >= 2);
  };
  let groups = group();
  const roles = cols.length >= 2 && groups.length ? solveRoles(cols, groups, header) : null;
  if (opts.debug) opts.debug({cols, groups, roles, header, body});
  if (!roles) return {...meta, lines: [], header: !!header, source: opts.source || "pdf"};
  // Yalnız görevi olan sütunlarla satırlar yeniden kurulur (ad içindeki "100 ML" gibi sayılar ada kalır).
  const roleCols = new Set(Object.entries(roles).filter(([k]) => k !== "totalKind").map(([, c]) => c));
  const seqCol = cols.find(c => c.seq);
  cols = cols.filter(c => roleCols.has(c) || c === seqCol);
  groups = group().filter(g => [...g.vals.keys()].some(c => c === roles.qty || c === roles.price || c === roles.total));
  if (!groups.length) return {...meta, lines: [], header: !!header, source: opts.source || "pdf"};
  const used = new Set(groups.flatMap(g => [...g.vals.values()].map(t => t.w)));
  const nameCell = header?.cells.find(c => c.kind === "name");
  const headCells = nameCell && header.cells.length >= 3 ? [...header.cells].sort((x, y) => x.x0 - y.x0) : null;
  if (headCells) {
    // Sütun sınırları: komşu iki başlığın ortaları arasında, gövde yazılarının en az kapladığı boşluk (oluk).
    const bw = body.flatMap(L => L.words);
    for (let i = 0; i < headCells.length; i++) {
      const A = headCells[i], B = headCells[i + 1];
      A.left = i ? headCells[i - 1].right : -Infinity;
      if (!B) { A.right = Infinity; break; }
      const lo = Math.floor((A.x0 + A.x1) / 2), hi = Math.ceil((B.x0 + B.x1) / 2);
      // En az kaplanan x'ler içinde en geniş kesintisiz aralık: kelime arası dar boşluklar değil, gerçek sütun oluğu.
      const cnt = [];
      for (let x = lo; x <= hi; x++) cnt.push(bw.reduce((k, w) => k + (w.x0 < x && w.x1 > x ? 1 : 0), 0));
      const minN = cnt.length ? Math.min(...cnt) : 0;
      let best = (A.x1 + B.x0) / 2, bestLen = 0;
      for (let i = 0; i < cnt.length;) {
        if (cnt[i] !== minN) { i++; continue; }
        let j = i; while (j + 1 < cnt.length && cnt[j + 1] === minN) j++;
        if (j - i + 1 > bestLen) { bestLen = j - i + 1; best = lo + (i + j) / 2; }
        i = j + 1;
      }
      A.right = best;
    }
  }
  const pitch = groups.length > 1 ? median(groups.slice(1).map((g, i) => g.y - groups[i].y)) : hMed * 4;
  const rows = groups.map(g => ({g, words: [], lotText: []}));
  const firstY = groups[0].y, lastY = groups.at(-1).y;
  for (const L of body) {
    const free = L.words.filter(w => !used.has(w));
    if (!free.length) continue;
    const isLot = LOT_LINE.test(L.text) && !free.some(w => roles.qty && w.x0 < roles.qty.xMax && w.x1 > roles.qty.x0 && numInfo(w.t));
    if (!isLot && DATE.test(L.text) && !groups.some(g => Math.abs(g.y - L.y) < hMed * 0.6)) continue; // belge tarihi / numarası satırı
    let target = null;
    if (isLot) target = [...rows].reverse().find(r => r.g.y <= L.y + hMed * 0.3) || null;
    else {
      if (L.y < firstY - Math.max(hMed * 2.6, pitch * 0.62) || L.y > lastY + Math.max(hMed * 2.6, pitch * 0.62)) continue;
      let d = Infinity;
      for (const r of rows) { const dd = Math.abs(r.g.y - L.y) + (r.g.y < L.y ? 0 : 0.01); if (dd < d) { d = dd; target = r; } }
      if (d > Math.max(hMed * 2.6, pitch * 0.75)) target = null;
    }
    if (!target) continue;
    if (isLot) target.lotText.push(free.map(w => w.t).join(" ")); else target.words.push(...free);
  }
  const numCols = [roles.qty, roles.price, roles.discPct, roles.discAmt, roles.vatPct, roles.vatAmt, roles.total].filter(Boolean);
  // Başlık yoksa ad sütunu yazıların yerleşiminden bulunur: kelimelerin kapladığı x aralıkları boşluklarla (oluk)
  // alt sütunlara bölünür; en çok harf içeren alt sütun ürün adıdır (kod, barkod, birim ve para birimi sütunları elenir).
  let nameRange = null;
  if (!headCells) {
    const cand = rows.flatMap(r => r.words).filter(w => !NOISE.test(w.t) && !/^\d{8,14}$/.test(w.t) && !UNIT.test(w.t) && !numCols.some(c => w.xc > c.x0 - 1 && w.xc < c.xMax + 1));
    const segs = [];
    for (const w of [...cand].sort((a, b) => a.x0 - b.x0)) {
      const sg = segs.at(-1);
      if (sg && w.x0 <= sg.x1 + hMed * 0.9) { sg.x1 = Math.max(sg.x1, w.x1); sg.ws.push(w); }
      else segs.push({x0: w.x0, x1: w.x1, ws: [w]});
    }
    let best = 0;
    for (const sg of segs) { const letters = sg.ws.reduce((k, w) => k + (w.t.match(/[A-Za-zÇĞİÖŞÜçğıöşü]/g) || []).length, 0); if (letters > best) { best = letters; nameRange = [sg.x0 - hMed * 0.3, sg.x1 + hMed * 0.3]; } }
  }
  const out = rows.map(({g, words, lotText}) => {
    const v = c => (c && g.vals.get(c)?.v);
    let quantity = v(roles.qty), price = v(roles.price), total = v(roles.total), vat = v(roles.vatPct), discPct = v(roles.discPct) || 0, discAmt = v(roles.discAmt);
    // Ad: ad sütunu (başlık varsa) içindeki kelimeler; yoksa sayı sütunlarının dışında kalan yazılar.
    let unit = "", barcode = "", code = "";
    const nameWords = [];
    const codeParts = [];
    for (const w of readingOrder(words, hMed)) {
      const t = w.t.replace(/[|]/g, "");
      if (!t) continue;
      if (headCells) {
        // Başlık varsa her kelime, orta noktasının düştüğü başlık sütununa aittir.
        const cell = headCells.find(c => w.xc >= c.left && w.xc < c.right);
        const k = cell?.kind;
        if (k === "name") nameWords.push(t);
        else if (k === "barcode") { if (/^\d{8,14}$/.test(t)) barcode ||= t; }
        else if (k === "code") codeParts.push(t);
        else if (k === "qty" && UNIT.test(t)) unit ||= UNIT_NAME[t.toLocaleLowerCase("tr")] || t;
        else if (!k && /^\d{8,14}$/.test(t)) barcode ||= t;
        continue;
      }
      if (/^\d{8,14}$/.test(t)) { barcode ||= t; continue; }
      const inQty = roles.qty && w.x1 > roles.qty.x0 - hMed && w.x0 < roles.qty.xMax + hMed * 0.5;
      const inName = nameRange && w.xc >= nameRange[0] && w.xc <= nameRange[1];
      if (UNIT.test(t) && (inQty || !inName || !nameWords.length)) { unit ||= UNIT_NAME[t.toLocaleLowerCase("tr")] || t; continue; }
      if (NOISE.test(t)) continue;
      if (!inName) {
        if (/^[A-Z0-9]{2,}[-/]?[A-Z0-9-]*$/i.test(t) && /\d/.test(t) && nameRange && w.x1 < nameRange[0]) codeParts.push(t);
        continue;
      }
      if (seqCol && w.x1 > seqCol.x0 - 2 && w.x0 < seqCol.xMax + 2 && /^\d+$/.test(t)) continue;
      nameWords.push(t);
    }
    if (codeParts.length) code = codeParts.join("").replace(/-$/, "").slice(0, 40);
    let name = nameWords.filter((t, i) => !(i && /^[a-zçğıöşü]{1,2}$/.test(t) && !SMALL_WORD.test(t))).map(t => t.replace(/^[|İIl!](?=[A-ZÇĞİÖŞÜ][a-zçğıöşü]{2})/, "")).join(" ").replace(/(\S)- (?=\S)/g, "$1-").replace(/\s+([,.)])/g, "$1").replace(/\(\s+/g, "(").replace(/^[\d.)\s-]+(?=[A-Za-zÇĞİÖŞÜçğıöşü])/, "").replace(/\s{2,}/g, " ").trim();
    name = trimTail(name.replace(/[“”„«»]/g, "").replace(/^\S*"\S*\s+(?=\S{3})/, ""));
    const lot = readLot(lotText.join(" "));
    const fromName = /(?:lot|parti|skt|s\.k\.t)/i.test(name) ? readLot(name) : {lot: "", expiry: ""};
    return finishLine({name, code, barcode, unit: unit || "Adet", quantity, price, discPct, discAmt, vat, vatAmt: v(roles.vatAmt), total, totalKind: roles.totalKind || "net",
      lot: lot.lot || fromName.lot, expiry: lot.expiry || fromName.expiry});
  }).filter(l => l.name && (l.quantity > 0 || l.total > 0));
  fillVat(out, meta.totals);
  return {...meta, lines: out, header: !!header, source: opts.source || "pdf"};
}

/** Okunamayan KDV oranı: belgedeki "Hesaplanan KDV / KDV matrahı" tek bir orana denk geliyorsa ya da okunan
 *  tüm satırlar aynı orandaysa boş kalan satırlara o oran yazılır (vatGuess işaretiyle). */
export function fillVat(lines, totals = {}) {
  const known = lines.filter(l => l.vat != null);
  if (known.length === lines.length) return lines;
  const same = known.length && known.every(l => l.vat === known[0].vat);
  if (known.length && !same) return lines;
  let rate = null;
  if (totals.vat != null) {
    const base = totals.base ?? (totals.payable != null ? totals.payable - totals.vat : null);
    if (base > 0) { const r = totals.vat / base * 100; const v = VAT_RATES.find(x => Math.abs(x - r) < 0.35); if (v != null && (!known.length || v === known[0].vat)) rate = v; }
  }
  if (rate == null && same) rate = known[0].vat;
  if (rate != null) for (const l of lines) if (l.vat == null) { l.vat = rate; l.vatGuess = true; }
  return lines;
}

/** Satır hesabı: eksik değerleri tamamlar, net (iskonto sonrası, KDV hariç) tutarı ve tutarlılığı belirler. */
export function finishLine(l) {
  const r = {...l};
  r.quantity = Number.isFinite(r.quantity) && r.quantity > 0 ? r.quantity : (Number.isFinite(r.total) && Number.isFinite(r.price) && r.price > 0 ? Math.round(r.total / r.price) : 1);
  let vr = Number.isFinite(r.vat) && VAT_RATES.includes(Math.round(r.vat * 100) / 100) ? r.vat : null;
  if (vr == null && r.vatAmt > 0 && r.quantity > 0 && r.price > 0) {
    // KDV oranı okunamadıysa KDV tutarı / iskontolu tutar oranından (yalnız bilinen bir orana denk geliyorsa).
    const base = r.quantity * r.price * (1 - (r.discPct || 0) / 100), x = r.vatAmt / base * 100;
    vr = VAT_RATES.find(v => v > 0 && Math.abs(v - x) < 0.3) ?? null;
  }
  r.vat = vr;
  if (!Number.isFinite(r.price) || r.price < 0) {
    if (Number.isFinite(r.total)) { const net = r.totalKind === "incl" && r.vat ? r.total / (1 + r.vat / 100) : r.total; r.price = round2((net + (r.discAmt || 0)) / (1 - (r.discPct || 0) / 100 || 1) / r.quantity); }
    else r.price = 0;
  }
  const base = r.quantity * r.price;
  const disc = Number.isFinite(r.discAmt) && r.discAmt > 0 ? r.discAmt : base * (r.discPct || 0) / 100;
  r.discAmt = round2(disc);
  if (!r.discPct && disc && base) r.discPct = round2(disc / base * 100);
  let net = base - disc;
  let confident = false;
  if (Number.isFinite(r.total)) {
    if (r.totalKind === "incl" && r.vat != null) { if (near(r.total, net * (1 + r.vat / 100), 0.015, 0.08)) { confident = true; net = r.total / (1 + r.vat / 100); } }
    else if (near(r.total, net)) { confident = true; net = r.total; }
    else if (near(r.total, base)) confident = true;
  } else confident = r.price > 0 && Number.isInteger(r.quantity);
  r.net = round2(net);
  r.confident = confident && Number.isInteger(Math.round(r.quantity * 1000) / 1000);
  r.free = r.net === 0 && r.price === 0;
  return r;
}

/** Bedelsiz (mal fazlası) satırları aynı ürün + aynı SKT'li ücretli satıra katar; maliyet ortalaması düşer. */
export function mergeFree(lines) {
  const out = [];
  for (const l of lines) {
    // Önce aynı ad + SKT + lot; bedelsiz satırda SKT/lot yoksa (fotoğrafta okunamamış olabilir) aynı adlı ilk ücretli satır.
    const same = o => !o.free && norm(o.name) === norm(l.name);
    const paid = l.free && (out.find(o => same(o) && (o.expiry || "") === (l.expiry || "") && (o.lot || "") === (l.lot || ""))
      || (!l.expiry && !l.lot ? out.find(same) : null));
    if (paid) { paid.quantity += l.quantity; paid.freeQty = (paid.freeQty || 0) + l.quantity; }
    else out.push({...l});
  }
  return out;
}

/** Satırın maliyeti: fiyat modu "hariç" ise KDV eklenir, "dahil" ise fiyatlar olduğu gibi alınır. */
export function lineCost(l, vatIncluded) {
  const v = Number(l.vat) || 0, net = Number(l.net) || 0;
  const gross = vatIncluded ? net : net * (1 + v / 100);
  const q = Number(l.quantity) || 0;
  return {net: round2(vatIncluded ? net / (1 + v / 100) : net), vatAmount: round2(vatIncluded ? net - net / (1 + v / 100) : net * v / 100), gross: round2(gross), unitGross: q ? gross / q : 0, unitNet: q ? (vatIncluded ? net / (1 + v / 100) : net) / q : 0};
}

/** Belge toplamına göre fiyatların KDV dahil mi hariç mi olduğunu bulur ve özet çıkarır. */
export function reconcile(inv, vatIncludedOverride) {
  const lines = inv.lines;
  const sumNet = lines.reduce((a, l) => a + (Number(l.net) || 0), 0);
  const sumExcl = lines.reduce((a, l) => a + (Number(l.net) || 0) * (1 + (Number(l.vat) || 0) / 100), 0);
  const T = inv.totals || {};
  let vatIncluded = !!inv.vatIncluded, auto = "";
  if (T.payable != null) {
    // Hiçbir satırda KDV oranı yoksa (ekstre, KDV sütunu okunamamış fotoğraf) tutarlar ödenen tutardır: KDV dahil say.
    if (!lines.some(l => l.vat > 0) && near(T.payable, sumNet, 0.004, 0.6)) { vatIncluded = true; auto = "incl"; }
    else if (near(T.payable, sumExcl, 0.004, 0.6)) { vatIncluded = false; auto = "excl"; }
    else if (near(T.payable, sumNet, 0.004, 0.6)) { vatIncluded = !lines.some(l => l.vat == null) && lines.some(l => l.vat > 0) ? true : vatIncluded; auto = "incl"; }
  }
  if (vatIncludedOverride != null) vatIncluded = vatIncludedOverride;
  const sum = lines.reduce((a, l) => { const c = lineCost(l, vatIncluded); a.net += c.net; a.vat += c.vatAmount; a.gross += c.gross; a.disc += Number(l.discAmt) || 0; return a; }, {net: 0, vat: 0, gross: 0, disc: 0});
  for (const k in sum) sum[k] = round2(sum[k]);
  const target = T.payable;
  return {vatIncluded, auto, sum, target, match: target == null ? null : near(target, sum.gross, 0.004, 0.6), diff: target == null ? 0 : round2(target - sum.gross)};
}

/** Konumsuz düz metin (eski OCR / yapıştırılan metin) için satır okuyucu: "3,00 ADET KETOPET 5 MG %10 699,00 2.097,00" */
export function parseText(textIn) {
  const rows = String(textIn).split(/\r?\n/).map(r => r.replace(/[|]/g, " ").replace(/\s+/g, " ").trim()).filter(Boolean);
  const lines = rows.map((t, i) => ({p: 0, y: i * 20, yc: i * 20, h: 12, text: t, words: []}));
  const meta = readMeta(lines);
  const out = [];
  for (const r of rows) {
    if (LOT_LINE.test(r) && out.length) { const lot = readLot(r); const last = out.at(-1); last.lot ||= lot.lot; last.expiry ||= lot.expiry; continue; }
    if (STOP.test(r) || /iban|banka|vkn|tckn|tel\b|adres|sayfa|irsaliye/i.test(r)) continue;
    const toks = r.split(" ");
    let quantity = null, unit = "";
    const lead = toks[0] && numInfo(toks[0]);
    if (lead && !lead.pct && toks[1] && UNIT.test(toks[1])) { quantity = lead.v; unit = UNIT_NAME[toks[1].toLocaleLowerCase("tr")] || toks[1]; toks.splice(0, 2); }
    const tail = [];
    let vat = null;
    while (toks.length) {
      const t = toks.at(-1);
      if (/^(tl|₺|adet|ad)$/i.test(t)) { if (!quantity && /^ad/i.test(t)) unit = "Adet"; toks.pop(); continue; }
      const n = numInfo(t); if (!n) break;
      if (n.pct) { if (VAT_RATES.includes(n.v) && vat == null) vat = n.v; toks.pop(); continue; }
      tail.unshift(n.v); toks.pop();
    }
    // KDV oranı ad ile sayılar arasında olabilir: "… TB %10 699,00 2.097,00"
    while (toks.length && /^%\d{1,2}$/.test(toks.at(-1))) { const n = Number(toks.pop().slice(1)); if (vat == null && VAT_RATES.includes(n)) vat = n; }
    const name = toks.join(" ").replace(/^\d+[.)]?\s+/, "").trim();
    if (!/[A-Za-zÇĞİÖŞÜçğıöşü]{2}/.test(name) || name.length < 3 || (!tail.length)) continue;
    let price, total;
    if (quantity != null) { [price, total] = tail.length >= 2 ? tail.slice(-2) : [undefined, tail[0]]; }
    else if (tail.length >= 3) { for (let i = tail.length - 3; i >= 0; i--) { const [q, u, t] = tail.slice(i, i + 3); if (q > 0 && near(q * u, t)) { quantity = q; price = u; total = t; break; } } if (quantity == null) { quantity = tail[0]; total = tail.at(-1); } }
    else if (tail.length === 2) { quantity = Number.isInteger(tail[0]) && tail[0] < 1000 ? tail[0] : 1; total = tail[1]; }
    else continue;
    out.push(finishLine({name, code: "", barcode: (r.match(/\b\d{8,14}\b/) || [""])[0], unit: unit || "Adet", quantity, price, vat, total, totalKind: "net", discPct: 0}));
  }
  return {...meta, lines: out.filter(l => l.name), source: "text"};
}

/** Okuma kalitesi: tutarlı satırlar, belge toplamı eşleşmesi ve adı okunmuş satırlar. */
export function quality(inv) {
  if (!inv?.lines?.length) return 0;
  const rec = reconcile(inv);
  return inv.lines.filter(l => l.confident).length * 10 + inv.lines.length * 2 + (rec.match ? 40 : 0) + inv.lines.filter(l => l.name.length >= 4 && /[a-zçğıöşü]{3}|[A-ZÇĞİÖŞÜ]{3}/.test(l.name)).length;
}

/** PDF metin katmanı → konumlu kelimeler. items: pdf.js getTextContent().items, pageH: sayfa yüksekliği (pt). */
export function wordsFromPdfItems(items, pageH, page = 0) {
  const out = [];
  for (const it of items || []) {
    const str = String(it?.str ?? "");
    if (!str.trim() || !Array.isArray(it.transform)) continue;
    const [a, b, c, d, e, f] = it.transform;
    const fh = Math.hypot(c, d) || Math.abs(it.height) || 8;
    const w = Math.abs(it.width) || str.length * fh * 0.5;
    const y1 = pageH - f + fh * 0.22, y0 = y1 - fh;
    const per = w / Math.max(1, str.length);
    const re = /\S+/g; let m;
    while ((m = re.exec(str))) out.push({t: m[0], x0: e + m.index * per, x1: e + (m.index + m[0].length) * per, y0, y1, p: page});
  }
  return out;
}
