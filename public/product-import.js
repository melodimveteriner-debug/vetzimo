// Ürün ve Hizmetler · Excel'den içe aktarma (yalnız bayi yöneticisi).
// Ürün listesinden indirilen Excel dosyası düzenlenip yüklenir: satırlar önce kayıt numarasıyla (id), sonra stok kodu,
// barkod ve adla eşleştirilir; değişen alanlar önizlenir, onaydan sonra tek kayıtta güncellenir. Kimliği olmayan yeni satırlar
// yeni ürün/hizmet olarak eklenebilir. Stok miktarı değişikliği "Sayım farkı" stok hareketi olarak işlenir (stok geçmişi korunur).
// Eşleştirme önce kayıt numarasıyla (id) yapılır; aynı ürün hiçbir durumda ikinci kez eklenmez (dosyada iki kez yazılan yeni ürün,
// aynı adlı/kodlu mevcut ürün ve kaydetme anında başka yerde eklenmiş aynı ürün reddedilir).
// Son kullanma tarihi ve seri/lot: tek partili (ya da partisiz) üründe dosyadan güncellenir; birden çok partili üründe
// partiler Stok kontrol ekranından yönetildiği için satıra not düşülür, diğer değişiklikler yine uygulanır.

const norm = v => String(v ?? "").toLocaleLowerCase("tr").normalize("NFKD").replace(/[\u0300-\u036f]/g, "").replace(/\s+/g, " ").trim();
export const parseNumber = v => {
  let s = String(v ?? "").replace(/[₺%\s\u00a0]/g, "");
  if (s === "") return null;
  if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(s)) s = s.replace(/\./g, "").replace(",", ".");
  else if (/^-?\d{1,3}(,\d{3})+(\.\d+)?$/.test(s)) s = s.replace(/,/g, "");
  else s = s.replace(",", ".");
  const n = Number(s);
  return Number.isFinite(n) ? n : NaN;
};
const money = n => String(Math.round(n * 100) / 100);

// Dosyadan güncellenebilen alanlar. "stock" özel: sayım farkı olarak işlenir.
export const IMPORT_KEYS = ["category", "name", "sku", "barcode", "price", "buy", "vat", "taxMode", "unit", "track", "stock", "min", "brand", "family", "pack", "registrySerial"];
// Excel tarihi: 2027-03-31, 31.03.2027, 31/03/2027 ya da Excel gün numarası (46477).
export const parseDate = v => {
  const s = String(v ?? "").trim();
  if (!s) return "";
  let m = /^(\d{4})-(\d{1,2})-(\d{1,2})/.exec(s), y, mo, d;
  if (m) [y, mo, d] = [+m[1], +m[2], +m[3]];
  else if ((m = /^(\d{1,2})[./-](\d{1,2})[./-](\d{4})$/.exec(s))) [y, mo, d] = [+m[3], +m[2], +m[1]];
  else if (/^\d{5}(\.\d+)?$/.test(s)) { const t = new Date(Date.UTC(1899, 11, 30) + Math.floor(Number(s)) * 86400000); [y, mo, d] = [t.getUTCFullYear(), t.getUTCMonth() + 1, t.getUTCDate()]; }
  else return null;
  const t = new Date(Date.UTC(y, mo - 1, d));
  if (t.getUTCFullYear() !== y || t.getUTCMonth() !== mo - 1 || t.getUTCDate() !== d || y < 2000 || y > 2100) return null;
  return `${y}-${String(mo).padStart(2, "0")}-${String(d).padStart(2, "0")}`;
};
const ALIASES = {
  id: ["id", "kayıt no", "kayit no", "kayıt numarası", "record id", "ürün id", "product id"],
  name: ["ad", "ürün adı", "hizmet adı", "ürün / hizmet adı", "ürün/hizmet adı", "name", "product name"],
  sku: ["stok kodu", "sku", "kod", "ürün kodu"],
  barcode: ["barkod", "barkod kodu", "barcode", "ean"],
  price: ["birim satış fiyatı (₺)", "satış fiyatı", "fiyat", "birim fiyat", "price"],
  buy: ["alış fiyatı (₺)", "alış fiyatı", "alış", "buy price", "cost"],
  vat: ["kdv oranı (%)", "kdv oranı", "kdv", "vat"],
  stock: ["başlangıç / mevcut stok", "mevcut stok", "stok", "stok miktarı", "stock"],
  min: ["kritik stok", "kritik stok seviyesi", "min", "minimum stok"],
  category: ["ürün türü", "tür", "category"],
  family: ["kategori", "ürün kategorisi", "family"],
  expiry: ["son kullanma", "son kullanma tarihi", "skt"],
  batch: ["seri / lot numarası", "seri / lot", "lot", "seri", "lot numarası"]
};

/** Sütun eşleme: başlık → alan anahtarı (alan etiketi, çevirisi, anahtarın kendisi ve yaygın eş anlamlılar). */
export function mapHeaders(headers, fields, tr = s => s) {
  const want = new Map();
  const add = (key, label) => { const k = norm(label); if (k && !want.has(k)) want.set(k, key); };
  for (const [key, list] of Object.entries(ALIASES)) for (const l of list) add(key, l);
  for (const f of fields) { add(f.key, f.label); add(f.key, tr(f.label)); add(f.key, f.key); }
  for (const [key, list] of Object.entries(ALIASES)) for (const l of list) add(key, tr(l));
  const map = {}, unknown = [];
  headers.forEach((h, i) => {
    const key = want.get(norm(h));
    if (key && !(key in map)) map[key] = i; else if (String(h).trim()) unknown.push(String(h).trim());
  });
  return {map, unknown};
}

/** Birden çok sayfalı dosyada ürün sayfası: kayıt no + ad sütunu olan ilk sayfa, yoksa ad sütunu olan ilk sayfa. */
export function pickSheet(sheets, fields, tr) {
  let best = null, score = -1;
  for (const s of sheets || []) {
    const {map} = mapHeaders(s.headers || [], fields, tr);
    const sc = ("name" in map ? 2 : 0) + ("id" in map ? 2 : 0) + ("sku" in map ? 1 : 0) + ("price" in map ? 1 : 0);
    if ("name" in map && sc > score) { best = s; score = sc; }
  }
  return best;
}

/**
 * Saf içe aktarma planı (DOM yok, test edilebilir).
 * ctx: {products, fields, tr, tracked(p), lotInfo(p) → {lots, live, expiry}, options:{addNew, stock, clear}}
 * Dönüş: {rows, stats, ignored, skipped}
 */
export function planImport(sheet, ctx) {
  const {fields, tr = s => s, options = {}} = ctx;
  const products = ctx.products.filter(p => p && p.id);
  const tracked = ctx.tracked || (p => p.track !== "Hayır" && p.category !== "Hizmet");
  const lotInfo = ctx.lotInfo || (p => ({lots: 0, live: 0, expiry: p.expiry || ""}));
  const byKey = new Map(fields.map(f => [f.key, f]));
  const {map, unknown} = mapHeaders(sheet.headers || [], fields, tr);
  if (!("name" in map) && !("id" in map) && !("sku" in map) && !("barcode" in map))
    throw Error(tr("Dosyada 'id', 'Ürün / hizmet adı', 'Stok kodu' ya da 'Barkod kodu' sütunlarından en az biri olmalı. Ürün listesinden indirdiğiniz Excel dosyasını kullanın."));
  const byId = new Map(products.map(p => [String(p.id), p]));
  const bySku = new Map(), byBarcode = new Map(), byName = new Map(), twinNames = new Set();
  for (const p of products) {
    if (p.sku) bySku.set(norm(p.sku), p);
    if (p.barcode) byBarcode.set(norm(p.barcode), p);
    const n = norm(p.name); if (n) { if (byName.has(n)) twinNames.add(n); byName.set(n, byName.has(n) ? null : p); } // aynı adlı iki ürün varsa adla eşleşmez
  }
  const valuesOf = key => (byKey.get(key)?.values || []);
  // Seçenek alanları: dosyadaki değer kaydın mevcut değeriyle aynıysa olduğu gibi korunur (eski sistemden aktarılan
  // "PET MALZEME" gibi türler hata vermez); sonra listedeki seçenek, sonra bu şubedeki ürünlerde zaten kullanılan değer aranır.
  const used = new Map();
  const usedOf = key => {
    if (!used.has(key)) { const m = new Map(); for (const p of products) { const v = String(p[key] ?? "").trim(); if (v && !m.has(norm(v))) m.set(norm(v), v); } used.set(key, m); }
    return used.get(key);
  };
  const choose = (key, raw, cur) => {
    const n = norm(raw);
    if (cur !== undefined && cur !== null && String(cur).trim() !== "" && norm(cur) === n) return cur;
    return valuesOf(key).find(v => norm(v) === n || norm(tr(v)) === n) ?? usedOf(key).get(n) ?? null;
  };
  const rows = [], seen = new Map(), fileSku = new Map(), fileBarcode = new Map(), fileNewName = new Map();
  const stats = {update: 0, add: 0, same: 0, error: 0, count: 0};
  const cell = (r, key) => (key in map ? String(r[map[key]] ?? "").trim() : undefined);

  (sheet.rows || []).forEach((r, index) => {
    const line = index + 2; // 1. satır başlık
    if (!r || r.every(v => String(v ?? "").trim() === "")) return;
    const out = {line, kind: "same", product: null, next: null, changes: [], count: null, lot: null, notes: [], error: ""};
    const fail = msg => { out.kind = "error"; out.error = msg; out.product ||= p; out.rawName = cell(r, "name") || ""; stats.error++; rows.push(out); };
    let p = null;
    const id = cell(r, "id");
    if (id) {
      p = byId.get(id) || null;
      if (!p) return fail(tr("Bu kayıt numarası bu şubede yok (başka şubenin dosyası ya da silinmiş ürün)."));
    } else {
      const sku = cell(r, "sku"), bc = cell(r, "barcode"), nm = cell(r, "name");
      p = (sku && bySku.get(norm(sku))) || (bc && byBarcode.get(norm(bc))) || (nm && byName.get(norm(nm))) || null;
      if (!p && nm && twinNames.has(norm(nm))) return fail(tr("Bu adla birden çok ürün var; satırı ayırt etmek için 'id' veya stok kodu sütununu doldurun."));
    }
    if (p && seen.has(p.id)) return fail(tr("Aynı ürün dosyada birden çok kez var") + " (" + tr("satır") + " " + seen.get(p.id) + ").");
    const isNew = !p;
    if (isNew && !options.addNew) return fail(tr("Eşleşen ürün bulunamadı (yeni ürün ekleme kapalı)."));
    const base = isNew ? {} : p;
    const next = {...base};
    const errs = [];
    for (const key of IMPORT_KEYS) {
      if (key === "stock") continue;
      const raw = cell(r, key);
      if (raw === undefined) continue;
      const f = byKey.get(key); if (!f) continue;
      if (raw === "") {
        if (!isNew && options.clear && !f.required && !["category", "name", "sku", "price", "taxMode", "unit", "track", "min", "vat"].includes(key)) next[key] = "";
        continue;
      }
      if (f.type === "number") {
        const n = parseNumber(raw);
        if (n === null) continue;
        if (Number.isNaN(n) || n < 0 || n > 100_000_000 || (f.max !== undefined && n > f.max)) { errs.push(tr(f.label) + ": " + tr("geçersiz sayı") + " (" + raw + ")"); continue; }
        if (key === "min" && !Number.isInteger(n)) { errs.push(tr(f.label) + ": " + tr("tam sayı olmalı")); continue; }
        next[key] = key === "min" ? String(n) : money(n);
      } else if (f.type === "select") {
        const v = choose(key, raw, isNew ? undefined : p[key]);
        if (v === null) { errs.push(tr(f.label) + ": " + tr("listede olmayan değer") + " “" + raw + "” (" + valuesOf(key).map(tr).join(", ") + ")"); continue; }
        next[key] = v;
      } else {
        if (raw.length > 200) { errs.push(tr(f.label) + ": " + tr("en fazla 200 karakter")); continue; }
        next[key] = raw;
      }
    }
    if (!next.name) errs.push(tr("Ürün / hizmet adı boş olamaz."));
    if (isNew && (next.price === undefined || next.price === "")) errs.push(tr("Yeni ürün için birim satış fiyatı gerekli."));
    // Dosya içinde stok kodu / barkod tekrarı
    for (const [key, bag, label] of [["sku", fileSku, "Stok kodu"], ["barcode", fileBarcode, "Barkod kodu"]]) {
      const v = norm(next[key]); if (!v) continue;
      // Kayıtta zaten olan (değiştirilmemiş) kod denetlenmez: eski sistemden gelen ortak barkodlu ürünler satırı bozmaz.
      if (!isNew && norm(p[key]) === v) continue;
      if (bag.has(v) && bag.get(v).id !== (p?.id || "new" + line)) errs.push(tr(label) + " " + tr("dosyada başka satırda da var") + " (" + tr("satır") + " " + bag.get(v).line + ").");
      else bag.set(v, {id: p?.id || "new" + line, line});
      const other = (key === "sku" ? bySku : byBarcode).get(v);
      if (other && other.id !== p?.id) errs.push(tr(label) + " " + tr("başka bir üründe kullanılıyor") + ": " + other.name);
    }
    // Aynı yeni ürün dosyada iki kez yazılmışsa ikincisi eklenmez.
    if (isNew) {
      const nn = norm(next.name);
      if (nn && fileNewName.has(nn)) errs.push(tr("Bu yeni ürün dosyada zaten var; ikinci kez eklenmez") + " (" + tr("satır") + " " + fileNewName.get(nn) + ").");
      else if (nn) fileNewName.set(nn, line);
    }
    // Partisi (kalan stoğu) olan ürünün stok takibi kapatılamaz / hizmete çevrilemez.
    if (!isNew && tracked(p) && !tracked(next) && lotInfo(p).live > 0) errs.push(tr("Stokta partisi olan ürünün stok takibi kapatılamaz; önce stoğu sıfırlayın."));
    if (errs.length) return fail(errs.join(" · "));
    if (isNew) {
      next.category ||= "Ürün";
      if (next.category === "Hizmet") Object.assign(next, {track: "Hayır", stock: "0", min: next.min || "0", unit: next.unit || "Seans"});
      next.track ||= "Evet"; next.unit ||= "Adet"; next.taxMode ||= "KDV Dahil"; next.vat ||= "20"; next.min ||= "0";
    }
    // Son kullanma tarihi ve seri/lot
    const rawExp = cell(r, "expiry"), rawLot = cell(r, "batch");
    if (rawExp !== undefined || rawLot !== undefined) {
      const info = isNew ? {lots: 0, live: 0, expiry: ""} : lotInfo(p);
      const curExp = String(isNew ? "" : info.expiry || ""), curLot = String(isNew ? "" : p.batch || "");
      let exp = curExp, lot = curLot;
      if (rawExp !== undefined && (rawExp !== "" || options.clear)) {
        const d = parseDate(rawExp);
        if (d === null) return fail(tr("Son kullanma tarihi okunamadı") + " (" + rawExp + "). " + tr("Örnek") + ": 31.12.2027");
        exp = d;
      }
      if (rawLot !== undefined && (rawLot !== "" || options.clear)) {
        if (rawLot.length > 80) return fail(tr("Seri / lot numarası") + ": " + tr("en fazla 80 karakter"));
        lot = rawLot;
      }
      if (exp !== curExp || lot !== curLot) {
        if (!isNew && info.lots > 1) out.notes.push(tr("Bu üründe birden çok stok partisi var; son kullanma tarihi ve lot numarası Stok kontrol ekranından değiştirilir."));
        else if (isNew) { if (exp) next.expiry = exp; if (lot) next.batch = lot; }
        else {
          out.lot = {expiry: exp, batch: lot, fromExpiry: curExp, fromBatch: curLot};
          if (exp !== curExp) out.changes.push({key: "expiry", label: byKey.get("expiry")?.label || "expiry", from: curExp, to: exp});
          if (lot !== curLot) out.changes.push({key: "batch", label: byKey.get("batch")?.label || "batch", from: curLot, to: lot});
        }
      }
    }
    // Stok
    const rawStock = cell(r, "stock");
    if (rawStock !== undefined && rawStock !== "") {
      const n = parseNumber(rawStock);
      if (n === null || Number.isNaN(n) || n < 0 || !Number.isInteger(n) || n > 10_000_000) return fail(tr("Stok miktarı sıfır veya pozitif tam sayı olmalı") + " (" + rawStock + ").");
      if (isNew) { if (tracked(next)) next.stock = String(n); else next.stock = "0"; }
      else if (options.stock && tracked(next) && n !== Number(p.stock || 0)) out.count = {from: Number(p.stock || 0), to: n};
    }
    if (isNew) next.stock ||= "0";
    if (!isNew) {
      for (const key of IMPORT_KEYS) {
        if (key === "stock") continue;
        const a = String(p[key] ?? ""), b = String(next[key] ?? "");
        const same = byKey.get(key)?.type === "number" && a !== "" && b !== "" ? Number(a) === Number(b) : a === b;
        if (!same) out.changes.push({key, label: byKey.get(key)?.label || key, from: a, to: b});
        else next[key] = p[key];
      }
      const order = IMPORT_KEYS.concat(["expiry", "batch"]);
      out.changes.sort((x, y) => order.indexOf(x.key) - order.indexOf(y.key));
    }
    seen.set(p?.id || "new" + line, line);
    // Arşivdeki ürün: değiştirilmeden geri yüklenirse "Değişmeyen" sayılır; değişiklik varsa uygulanmaz.
    if (p?.archived === "Evet" && (out.changes.length || out.count)) { out.product = p; out.changes = []; out.count = null; out.lot = null; return fail(tr("Ürün arşivde; önce arşivden çıkarın.")); }
    out.product = p; out.next = next;
    if (isNew) { out.kind = "new"; stats.add++; }
    else if (out.changes.length || out.count) { out.kind = "update"; stats.update++; if (out.count) stats.count++; }
    else stats.same++;
    rows.push(out);
  });
  const ignored = [...unknown];
  return {rows, stats, ignored, columns: Object.keys(map)};
}

// ───────────────────────────── Arayüz ─────────────────────────────
function el(tag, cls = "", text = "", props = {}) {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (text !== "") n.textContent = text;
  Object.assign(n, props);
  return n;
}
let lastBatch = null; // Oturumdaki son içe aktarma (geri alma için).

export function mountProductImport(root, api) {
  const tr = api.tr;
  const st = {file: "", plan: null, filter: "all", excluded: new Set(), confirm: false, busy: false, error: "", options: {addNew: true, stock: true, clear: true}, sheet: null, result: ""};
  if (!document.getElementById("pi-css")) {
    const l = el("link", "", "", {id: "pi-css", rel: "stylesheet", href: "/product-import.css?v=1"});
    document.head.append(l);
  }
  const fmt = (key, v) => {
    if (v === "" || v === undefined || v === null) return "—";
    if (["price", "buy"].includes(key)) return api.money(Number(v));
    if (key === "vat") return "%" + v;
    if (key === "expiry") return String(v).split("-").reverse().join(".");
    return tr(String(v));
  };
  const rebuild = () => {
    if (!st.sheet) return;
    try { st.plan = planImport(st.sheet, {products: api.products(), fields: api.fields, tr, tracked: api.tracked, lotInfo: api.lotInfo, options: st.options}); st.error = ""; }
    catch (e) { st.plan = null; st.error = e.message; }
    st.excluded.clear(); st.confirm = false;
  };
  async function read(file) {
    st.error = ""; st.result = ""; st.file = file.name; st.busy = true; draw();
    try {
      const {readMigrationFile} = await import("./migration-file.js");
      const sheets = await readMigrationFile(file);
      const sheet = pickSheet(sheets, api.fields, tr);
      if (!sheet) throw Error(tr("Dosyada ürün listesi bulunamadı. Ürün ve Hizmetler sayfasındaki Excel düğmesiyle indirdiğiniz dosyayı kullanın."));
      st.sheet = sheet; rebuild();
    } catch (e) { st.sheet = null; st.plan = null; st.error = e.message; }
    st.busy = false; draw();
  }
  async function errorsToExcel() {
    const bad = st.plan.rows.filter(r => r.kind === "error");
    const {workbook} = await import("./xlsx.js");
    const bytes = workbook([{name: tr("Hatalı satırlar"), headers: [tr("Satır"), tr("Ürün / hizmet adı"), tr("Hata")], rows: bad.map(r => [r.line, r.product?.name || r.rawName || "", r.error])}]);
    const url = URL.createObjectURL(new Blob([bytes], {type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"}));
    const a = el("a", "", "", {href: url, download: "ice-aktarma-hatalari.xlsx"}); document.body.append(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 2000);
  }
  async function apply() {
    const chosen = st.plan.rows.filter(r => (r.kind === "update" || r.kind === "new") && !st.excluded.has(r.line));
    if (!chosen.length) return;
    st.busy = true; draw();
    try {
      const res = await api.save(chosen.map(r => ({prior: r.product, next: r.next, count: r.count ? r.count.to : null, lot: r.lot})),
        tr("Excel'den ürün içe aktarıldı") + " (" + chosen.length + ")");
      lastBatch = res?.undo?.length ? res.undo : null;
      st.result = tr("İçe aktarma tamamlandı") + ": " + [res.updated ? res.updated + " " + tr("güncellendi") : "", res.added ? res.added + " " + tr("eklendi") : "", res.counted ? res.counted + " " + tr("stok sayım farkı işlendi") : ""].filter(Boolean).join(" · ");
      api.toast(st.result);
      st.sheet = null; st.plan = null; st.file = ""; st.confirm = false;
    } catch (e) {
      const conflict = e?.status === 409 || /güncellendi|başka bir yerde değişti/.test(String(e?.message || ""));
      const msg = conflict ? tr("Bu ürünlerden biri aynı anda başka bir yerde değiştirildi; hiçbir değişiklik kaydedilmedi. Önizleme güncel kayıtlarla yenilendi, lütfen tekrar onaylayın.") : (e?.message || tr("Kayıt kaydedilemedi."));
      rebuild(); // önizleme güncel kayıtlarla yeniden hesaplanır; hata mesajı silinmeden gösterilir
      st.error = msg;
    }
    st.busy = false; draw();
  }
  async function undo() {
    if (!lastBatch || st.busy) return;
    st.busy = true; draw();
    try { const n = await api.undo(lastBatch, tr("Excel içe aktarması geri alındı")); lastBatch = null; st.result = tr("Geri alındı") + ": " + n; api.toast(st.result); }
    catch (e) { st.error = e.message; }
    st.busy = false; draw();
  }

  function stepCard() {
    const c = el("section", "pi-card pi-steps");
    const steps = [["1", "Listeyi indirin", "Ürün ve Hizmetler sayfasındaki Excel düğmesiyle güncel listeyi indirin."],
      ["2", "Excel'de düzenleyin", "Fiyat, KDV, marka, kategori, kritik stok gibi alanları değiştirin; yeni satır ekleyebilirsiniz. 'id' sütununa dokunmayın."],
      ["3", "Yükleyin ve onaylayın", "Dosyayı buraya bırakın; değişiklikleri görün, onaylayınca kayıtlar otomatik güncellenir."]];
    for (const [n, t, d] of steps) { const s = el("div", "pi-step"); s.append(el("b", "pi-num", n), el("strong", "", tr(t)), el("span", "", tr(d))); c.append(s); }
    return c;
  }
  function drop() {
    const c = el("section", "pi-card");
    const zone = el("label", "pi-drop" + (st.busy ? " busy" : ""));
    const input = el("input", "", "", {type: "file", accept: ".xlsx,.csv,.tsv"});
    input.addEventListener("change", () => input.files[0] && read(input.files[0]));
    zone.append(el("span", "pi-drop-icon", "⇪"), el("strong", "", st.file ? st.file : tr("Excel dosyasını buraya bırakın ya da seçin")),
      el("small", "", tr("XLSX veya CSV · en fazla 8 MB · yalnız bu şubenin ürünleri güncellenir")), input);
    zone.addEventListener("dragover", e => { e.preventDefault(); zone.classList.add("over"); });
    zone.addEventListener("dragleave", () => zone.classList.remove("over"));
    zone.addEventListener("drop", e => { e.preventDefault(); zone.classList.remove("over"); const f = e.dataTransfer?.files?.[0]; f && read(f); });
    const opts = el("div", "pi-options");
    for (const [k, l] of [["addNew", "Kayıt numarası olmayan ve eşleşmeyen satırları yeni ürün/hizmet olarak ekle"],
      ["stock", "Stok miktarı değişikliklerini 'Sayım farkı' stok hareketi olarak işle"],
      ["clear", "Excel'de silinen hücreler kayıttan da silinsin (marka, kategori, barkod, paket içeriği, lot…; ad ve fiyat gibi zorunlu alanlar korunur)"]]) {
      const lab = el("label", "pi-check"), cb = el("input", "", "", {type: "checkbox", checked: st.options[k]});
      cb.addEventListener("change", () => { st.options[k] = cb.checked; rebuild(); draw(); });
      lab.append(cb, el("span", "", tr(l))); opts.append(lab);
    }
    c.append(zone, opts);
    if (st.error) c.append(el("p", "pi-error", st.error, {role: "alert"}));
    if (st.result) c.append(el("p", "pi-ok", st.result, {role: "status"}));
    return c;
  }
  function preview() {
    const plan = st.plan, c = el("section", "pi-card");
    const s = plan.stats;
    const tiles = el("div", "pi-tiles");
    for (const [k, l, v, cls] of [["update", "Güncellenecek", s.update, "up"], ["new", "Yeni eklenecek", s.add, "new"], ["count", "Stok sayım farkı", s.count, "cnt"], ["same", "Değişmeyen", s.same, "same"], ["error", "Hatalı / atlanan", s.error, "err"]]) {
      const b = el("button", "pi-tile " + cls + (st.filter === k ? " on" : ""), "", {type: "button"});
      b.append(el("strong", "", String(v)), el("span", "", tr(l)));
      b.addEventListener("click", () => { st.filter = st.filter === k ? "all" : k; draw(); });
      tiles.append(b);
    }
    c.append(el("h2", "", tr("Önizleme")), tiles);
    if (plan.ignored.length) c.append(el("p", "pi-muted", tr("Dikkate alınmayan sütunlar") + ": " + plan.ignored.map(tr).join(", ")));
    c.append(el("p", "pi-muted", tr("Satırlar önce kayıt numarasıyla (id) eşleştirilir; aynı ürün ikinci kez eklenmez. Dosyada değiştirdiğiniz tüm alanlar güncellenir.")));
    const list = plan.rows.filter(r => st.filter === "all" ? r.kind !== "same" : st.filter === "count" ? !!r.count : r.kind === st.filter);
    if (!list.length) c.append(el("p", "pi-muted", tr(s.update + s.add ? "Bu filtrede satır yok." : "Dosyada değişiklik bulunamadı; kayıtlar zaten güncel.")));
    else {
      const wrap = el("div", "pi-table"), t = el("table"), head = el("tr");
      head.append(el("th", "", ""), el("th", "", tr("Satır")), el("th", "", tr("Ürün / hizmet")), el("th", "", tr("Değişiklikler")), el("th", "", tr("Durum")));
      const tb = el("tbody");
      for (const r of list.slice(0, 400)) {
        const row = el("tr", r.kind + (st.excluded.has(r.line) ? " off" : ""));
        const c0 = el("td");
        if (r.kind === "update" || r.kind === "new") {
          const cb = el("input", "", "", {type: "checkbox", checked: !st.excluded.has(r.line)});
          cb.setAttribute("aria-label", tr("Bu satırı uygula"));
          cb.addEventListener("change", () => { cb.checked ? st.excluded.delete(r.line) : st.excluded.add(r.line); st.confirm = false; draw(); });
          c0.append(cb);
        }
        const name = el("td", "pi-name"); name.setAttribute("data-ui-preserve", ""); name.dir = "auto";
        name.append(el("strong", "", r.next?.name || r.product?.name || r.rawName || "—"), el("small", "", [r.next?.sku || r.product?.sku, r.next?.barcode || r.product?.barcode].filter(Boolean).join(" · ")));
        const ch = el("td", "pi-changes");
        if (r.kind === "error") ch.append(el("span", "pi-err", r.error));
        else if (r.kind === "new") ch.append(el("span", "pi-chip new", tr("Yeni") + " · " + tr(r.next.category) + " · " + fmt("price", r.next.price) + (Number(r.next.stock) ? " · " + tr("Stok") + " " + r.next.stock : "")));
        for (const x of r.changes) { const chip = el("span", "pi-chip"); chip.append(el("em", "", tr(x.label)), el("s", "", fmt(x.key, x.from)), el("b", "", "→ " + fmt(x.key, x.to))); ch.append(chip); }
        for (const n of r.notes || []) ch.append(el("span", "pi-chip note", n));
        if (r.count) { const chip = el("span", "pi-chip cnt"); chip.append(el("em", "", tr("Stok")), el("s", "", String(r.count.from)), el("b", "", "→ " + r.count.to + " (" + (r.count.to > r.count.from ? "+" : "") + (r.count.to - r.count.from) + ")")); ch.append(chip); }
        const status = el("td", "", "");
        status.append(el("span", "pi-badge " + r.kind, tr({update: "Güncellenecek", new: "Eklenecek", error: "Hatalı", same: "Aynı"}[r.kind])));
        row.append(c0, el("td", "pi-line", String(r.line)), name, ch, status);
        tb.append(row);
      }
      t.append(el("thead"), tb); t.tHead.append(head); wrap.append(t); c.append(wrap);
      if (list.length > 400) c.append(el("p", "pi-muted", tr("İlk 400 satır gösteriliyor; onaylayınca tümü uygulanır.")));
    }
    const acts = el("div", "pi-actions");
    if (s.error) { const b = el("button", "button small", tr("Hatalı satırları Excel olarak indir"), {type: "button"}); b.addEventListener("click", errorsToExcel); acts.append(b); }
    const chosen = plan.rows.filter(r => (r.kind === "update" || r.kind === "new") && !st.excluded.has(r.line)).length;
    if (api.canWrite && chosen) {
      const go = el("button", "button " + (st.confirm ? "danger" : "primary"), tr(st.confirm ? "Onaylıyorum, kayıtları güncelle" : "Değişiklikleri uygula") + " (" + chosen + ")", {type: "button", disabled: st.busy});
      go.addEventListener("click", () => { if (!st.confirm) { st.confirm = true; draw(); return; } apply(); });
      acts.append(go);
    }
    const reset = el("button", "button small", tr("Dosyayı kaldır"), {type: "button"});
    reset.addEventListener("click", () => { st.sheet = null; st.plan = null; st.file = ""; st.error = ""; draw(); });
    acts.append(reset);
    c.append(acts);
    if (st.confirm) c.append(el("p", "pi-note", tr("Seçili satırlar tek seferde kaydedilir. Hatalı satırlar atlanır. Fiyat ve bilgi değişikliklerini 'Son içe aktarmayı geri al' ile geri alabilirsiniz; stok sayım farkları stok geçmişinde kalır.")))
    if (st.confirm) c.append(el("p", "pi-note", tr("Geri alındığında içe aktarmayla eklenen ve sonradan değiştirilmemiş ürünler silinmez, arşive alınır.")));
    return c;
  }
  function draw() {
    const head = el("header", "pi-head");
    const t = el("div");
    t.append(el("h1", "", tr("Ürün ve Hizmetleri Excel'den Güncelle")), el("p", "", tr("Ürün ve Hizmetler listesini Excel'de düzenleyip geri yükleyin; değişiklikler önizlenir ve onayınızla otomatik güncellenir.")));
    const tools = el("div", "pi-tools");
    const ex = el("button", "button", tr("Güncel listeyi Excel olarak indir"), {type: "button"}); ex.addEventListener("click", () => api.exportList());
    tools.append(ex);
    if (lastBatch) { const u = el("button", "button", tr("Son içe aktarmayı geri al"), {type: "button", disabled: st.busy}); u.addEventListener("click", undo); tools.append(u); }
    head.append(t, tools);
    const info = el("p", "pi-branch", tr("Şube") + ": " + (api.branchName() || "—") + " · " + tr("Kayıtlı ürün/hizmet") + ": " + api.products().length);
    const parts = [head, info, stepCard(), drop()];
    if (st.plan) parts.push(preview());
    root.replaceChildren(...parts);
  }
  if (!api.canWrite) { root.replaceChildren(el("p", "pi-error", tr("Bu sayfayı yalnız bayi yöneticisi kullanabilir."))); return; }
  draw();
}
