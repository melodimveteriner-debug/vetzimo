// Faturadan stok girişi: PDF (e-Fatura, e-Arşiv, cari ekstre; taranmış PDF dahil), fotoğraf / ekran görüntüsü ve
// e-Fatura XML. Kalemlerin adı, adedi, birim fiyatı, iskontosu, KDV oranı, lot ve SKT bilgisi okunur; belge toplamıyla
// karşılaştırılır, fiyatların KDV dahil mi hariç mi olduğu toplamdan anlaşılır. Onaydan sonra tedarikçi, yeni ürünler,
// alış kayıtları (lot / SKT ile) ve ürünlerin alış fiyatı tek kayıtta işlenir. Dosyalar sunucuya gönderilmez.
import {norm, money, finishLine, mergeFree, lineCost, reconcile, parseText} from "./invoice-read.js?v=2";
export {norm, money};

const round2 = n => Math.round((Number(n) || 0) * 100) / 100;
function el(tag, text = "", props = {}) {
  const node = document.createElement(tag);
  if (text !== "") node.textContent = text;
  for (const [k, v] of Object.entries(props)) if (k === "dataset") Object.assign(node.dataset, v); else if (k === "ariaHidden") node.setAttribute("aria-hidden", v); else node[k] = v;
  return node;
}
const PRODUCT_UNITS = {Adet: "Adet", Paket: "Paket", Kutu: "Kutu", Koli: "Kutu", "Şişe": "Şişe", Flakon: "Şişe", Doz: "Doz", Kg: "Kg", mL: "ml", ml: "ml"};
const COUNT_UNITS = new Set(["Adet", "Paket", "Kutu", "Şişe", "Doz", "Flakon", "Ampul", "Tüp", "Koli", "Tablet"]);

/** UBL-TR e-Fatura/e-Arşiv XML: satıcı, belge no, tarih, kalemler (iskonto, lot/SKT) ve ödenecek tutar. */
export function parseUbl(xmlText) {
  if (/<!DOCTYPE|<!ENTITY/i.test(xmlText)) throw new Error("Güvenli olmayan XML içeriği.");
  const doc = new DOMParser().parseFromString(xmlText, "application/xml");
  if (doc.querySelector("parsererror")) throw new Error("XML dosyası okunamadı.");
  const kids = (root, name) => Array.from(root?.children || []).filter(c => c.localName === name);
  const first = (root, ...path) => { let n = root; for (const p of path) { n = kids(n, p)[0]; if (!n) return null; } return n; };
  const deep = (root, name) => root ? Array.from(root.getElementsByTagNameNS("*", name)) : [];
  const text = (root, ...path) => first(root, ...path)?.textContent.trim() || "";
  const num = v => { const n = Number(String(v).trim()); return Number.isFinite(n) ? n : NaN; };
  const invoice = doc.documentElement;
  if (!/Invoice$|DespatchAdvice$/.test(invoice.localName)) throw new Error("Bu dosya bir e-Fatura (UBL) belgesi değil.");
  const party = first(invoice, "AccountingSupplierParty", "Party") || first(invoice, "DespatchSupplierParty", "Party");
  const supplier = party ? (text(party, "PartyName", "Name") || [text(party, "Person", "FirstName"), text(party, "Person", "FamilyName")].filter(Boolean).join(" ")) : "";
  const taxId = party ? deep(party, "ID").find(n => /VKN|TCKN/i.test(n.getAttribute("schemeID") || ""))?.textContent.trim() || "" : "";
  const lines = [...kids(invoice, "InvoiceLine"), ...kids(invoice, "DespatchLine")].map(line => {
    const item = first(line, "Item");
    const qtyNode = first(line, "InvoicedQuantity") || first(line, "DeliveredQuantity");
    const quantity = num(qtyNode?.textContent) || 1;
    const unitCode = String(qtyNode?.getAttribute("unitCode") || "").toUpperCase();
    const price = num(text(line, "Price", "PriceAmount"));
    const net = num(text(line, "LineExtensionAmount"));
    let discAmt = 0, discPct = 0;
    for (const ac of kids(line, "AllowanceCharge")) {
      if (text(ac, "ChargeIndicator") === "true") continue;
      discAmt += num(text(ac, "Amount")) || 0;
      const f = num(text(ac, "MultiplierFactorNumeric")); if (f > 0) discPct = round2(f <= 1 ? f * 100 : f);
    }
    const vat = num(text(line, "TaxTotal", "TaxSubtotal", "Percent"));
    const lotNode = item && first(item, "ItemInstance", "LotIdentification");
    const barcode = item ? (text(item, "StandardItemIdentification", "ID").match(/^\d{8,14}$/)?.[0] || "") : "";
    return finishLine({
      name: item ? (text(item, "Name") || text(item, "Description")) : "",
      code: item ? (text(item, "SellersItemIdentification", "ID") || text(item, "ManufacturersItemIdentification", "ID")) : "",
      barcode, unit: ({C62: "Adet", NIU: "Adet", BX: "Kutu", PA: "Paket", KGM: "Kg", MLT: "mL", LTR: "Litre"})[unitCode] || "Adet",
      quantity, price: Number.isFinite(price) ? price : NaN, discPct, discAmt, vat: Number.isFinite(vat) ? vat : 0,
      total: Number.isFinite(net) ? net : undefined, totalKind: "net",
      lot: lotNode ? text(lotNode, "LotNumberID") : (item ? text(item, "ItemInstance", "SerialID") : ""),
      expiry: lotNode ? text(lotNode, "ExpiryDate").slice(0, 10) : "",
    });
  }).filter(l => l.name);
  if (!lines.length) throw new Error("Faturada ürün satırı bulunamadı.");
  const total = first(invoice, "LegalMonetaryTotal");
  const t = k => { const v = num(text(total, k)); return Number.isFinite(v) ? v : undefined; };
  return {supplier, taxId, number: text(invoice, "ID"), date: text(invoice, "IssueDate"), ettn: text(invoice, "UUID"), lines, source: "xml", vatIncluded: false,
    totals: total ? {payable: t("PayableAmount"), goods: t("LineExtensionAmount"), discount: t("AllowanceTotalAmount")} : {}};
}

/** Ürün eşleştirme: önce bu tedarikçide daha önce yapılan eşleştirme, sonra barkod / stok kodu, sonra ad benzerliği. */
export function matchProduct(line, products, memory = {}, supplierKey = "") {
  const remembered = memory[supplierKey + "|" + norm(line.name)];
  if (remembered) { const p = products.find(x => x.id === remembered); if (p) return {product: p, score: 1, how: "memory"}; }
  if (line.barcode) { const p = products.find(x => x.barcode && String(x.barcode).trim() === line.barcode); if (p) return {product: p, score: 1, how: "barcode"}; }
  if (line.code) { const p = products.find(x => x.sku && norm(x.sku) === norm(line.code)); if (p) return {product: p, score: 1, how: "code"}; }
  const words = new Set(norm(line.name).split(" ").filter(w => w.length > 1));
  let best = null, score = 0;
  for (const p of products) {
    const other = new Set(norm(p.name).split(" ").filter(w => w.length > 1));
    if (!other.size) continue;
    let common = 0;
    for (const w of words) if (other.has(w)) common++;
    const s = common / (words.size + other.size - common || 1);
    if (s > score) { score = s; best = p; }
  }
  return score >= 0.6 ? {product: best, score, how: "name"} : {product: null, score: 0, how: ""};
}

const MEMORY_KEY = "vz.invoice.match.v1";
const loadMemory = () => { try { return JSON.parse(localStorage.getItem(MEMORY_KEY)) || {}; } catch { return {}; } };
const saveMemory = m => { try { const e = Object.entries(m); localStorage.setItem(MEMORY_KEY, JSON.stringify(Object.fromEntries(e.slice(-800)))); } catch {} };

export function mountInvoiceImport(root, api) {
  const {tr} = api;
  const fmt = v => api.money(v);
  const state = {invoice: null, rows: [], supplierId: "new", vatIncluded: false, autoMode: "", mergeFree: true, markup: "30", busy: false, status: "", error: "", files: "", seq: 0};
  let worker = null;

  async function getWorker() {
    if (!worker) worker = await api.ocrWorker(m => { state.status = m; draw(); });
    return worker;
  }
  async function closeWorker() { const w = worker; worker = null; if (w) try { await w.terminate(); } catch {} }

  function supplierKey() {
    const s = api.suppliers().find(x => x.id === state.supplierId);
    return norm(s ? s.name : state.invoice?.supplier || "");
  }

  function buildRows() {
    const products = api.products(), memory = loadMemory(), key = supplierKey();
    const base = state.mergeFree ? mergeFree(state.invoice.lines) : state.invoice.lines.map(l => ({...l}));
    state.rows = base.map((line, i) => {
      const m = matchProduct(line, products, memory, key);
      return {...line, key: i, include: true, target: m.product ? m.product.id : "new", score: m.score, how: m.how, salePrice: "", updatePrice: false, edited: false};
    });
  }

  // Elle ya da okunamayan satırdan kalem ekleme: hem belgeye hem tabloya eklenir (bedelsiz birleştirme yeniden kurarsa da kaybolmaz).
  function addLine(line) {
    // KDV okunamadıysa belgedeki en yaygın oran önerilir (kullanıcı değiştirebilir).
    const rates = state.rows.map(r => Number(r.vat)).filter(v => Number.isFinite(v) && v > 0);
    const common = rates.sort((a, b) => rates.filter(v => v === b).length - rates.filter(v => v === a).length)[0];
    if (line.vat == null && common != null) line = {...line, vat: common, vatGuess: true};
    const l = finishLine({unit: "Adet", discPct: 0, totalKind: "net", ...line});
    l.confident = false; l.free = false; l.manual = true;
    state.invoice.lines.push(l);
    const m = matchProduct(l, api.products(), loadMemory(), supplierKey());
    state.rows.push({...l, key: "m" + (++state.seq), include: true, target: m.product ? m.product.id : "new", score: m.score, how: m.how, salePrice: "", updatePrice: false, edited: true});
    draw();
    const rows = root.querySelectorAll(".ii-table tbody tr");
    rows[rows.length - 1]?.querySelector(".ii-name input")?.focus();
  }
  function addUnread(u) {
    let line = null;
    try { line = parseText(u.text).lines[0] || null; } catch {}
    const name = String(u.text).replace(/\s*-?\d[\d.,\s]*(?:TL|₺)?\s*$/i, "").replace(/(?:\s+-?\d[\d.,]*(?:TL|₺|%)?)+\s*$/i, "").trim().slice(0, 160);
    state.invoice.unread = (state.invoice.unread || []).filter(x => x !== u);
    addLine(line ? {...line} : {name: name || u.text.slice(0, 160), quantity: 1, price: 0});
  }

  function prepare(invoice) {
    state.invoice = invoice;
    const sups = api.suppliers();
    // Tedarikçi: VKN notu, birebir ad ya da şirket eklerinden arındırılmış kelimelerin büyük kısmı ortaksa eşleşir.
    const GENERIC = /^(san|sanayi|tic|ticaret|ltd|sti|as|a|s|ve|ltd\.|limited|sirketi|anonim|ith|ihr|pazarlama|dis|ic|ecza|deposu|depo)$/;
    const keyWords = name => new Set(norm(name).split(" ").filter(w => w.length > 1 && !GENERIC.test(w)));
    const iw = keyWords(invoice.supplier);
    const jac = s => { const o = keyWords(s.name); let c = 0; for (const w of iw) if (o.has(w)) c++; return c / (iw.size + o.size - c || 1); };
    const sup = (invoice.taxId && sups.find(s => String(s.notes || "").includes(invoice.taxId))) || sups.find(s => norm(s.name) === norm(invoice.supplier))
      || (iw.size ? sups.map(s => [s, jac(s)]).filter(([, v]) => v >= 0.6).sort((a, b) => b[1] - a[1])[0]?.[0] : null);
    state.supplierId = sup ? sup.id : "new";
    const rec = reconcile(invoice);
    state.vatIncluded = invoice.source === "xml" ? false : rec.vatIncluded;
    state.autoMode = invoice.source === "xml" ? "xml" : rec.auto;
    buildRows();
    state.error = ""; state.status = "";
    draw();
    root.querySelector(".ii-card")?.scrollIntoView({behavior: "smooth", block: "start"});
  }

  async function readFiles(fileList) {
    const files = Array.from(fileList || []).filter(f => f && f.size);
    if (!files.length || state.busy) return;
    state.error = ""; state.status = ""; state.busy = true; state.files = files.map(f => f.name).join(", "); draw();
    const {readPdf, readImage, mergeInvoices} = await import("./invoice-source.js?v=2");
    const onStatus = m => { state.status = m; draw(); };
    try {
      const results = [];
      for (const [i, file] of files.entries()) {
        if (file.size > 25e6) throw new Error(tr("Dosya çok büyük.") + " " + file.name);
        const name = file.name || "", type = file.type || "";
        if (/\.xml$/i.test(name) || /xml/.test(type)) results.push(parseUbl(await file.text()));
        else if (/\.pdf$/i.test(name) || type === "application/pdf") results.push(await readPdf(file, {getWorker, onStatus, tr}));
        else if (type.startsWith("image/") || /\.(jpe?g|png|webp|heic|heif|bmp|gif)$/i.test(name)) {
          const label = files.length > 1 ? " (" + (i + 1) + "/" + files.length + ")" : "";
          results.push(await readImage(file, {worker: await getWorker(), page: i, onStatus, tr, label}));
        } else throw new Error(tr("PDF, fotoğraf veya e-Fatura XML dosyası seçin."));
      }
      const inv = results.length === 1 ? results[0] : mergeInvoices(results, results.every(r => r?.source === "xml") ? "xml" : "photo");
      if (!inv?.lines?.length) throw new Error(tr("Belgede kalem satırı bulunamadı. Sayfanın tamamı görünecek şekilde, düz ve net bir fotoğraf deneyin ya da faturanın PDF veya XML dosyasını yükleyin."));
      state.busy = false;
      prepare(inv);
    } catch (e) {
      state.busy = false; state.status = "";
      state.error = /pdf|PDF/.test(String(e?.name)) || /Invalid PDF|password/i.test(String(e?.message)) ? tr("PDF açılamadı. Dosya bozuk ya da şifreli olabilir.") : (e?.message || tr("Belge okunamadı."));
      draw();
    } finally { await closeWorker(); }
  }

  const costOf = r => lineCost(r, state.vatIncluded);
  const autoSale = r => round2(costOf(r).unitGross * (1 + (Number(String(state.markup).replace(",", ".")) || 0) / 100));
  function recalc(r) {
    const q = Number(r.quantity) || 0, p = Number(r.price) || 0, d = Math.min(100, Math.max(0, Number(r.discPct) || 0));
    r.discAmt = round2(q * p * d / 100); r.net = round2(q * p - r.discAmt); r.free = r.net === 0; r.edited = true; r.confident = true;
  }

  function duplicateOf(number) {
    if (!number || !api.purchases) return null;
    const n = norm(number);
    return api.purchases().find(p => p.invoice && norm(p.invoice) === n && (state.supplierId === "new" || p.supplier === state.supplierId)) || null;
  }

  async function apply() {
    const chosen = state.rows.filter(r => r.include && r.target !== "skip");
    if (!chosen.length || state.busy) return;
    for (const r of chosen) {
      const q = Number(r.quantity);
      if (!(q > 0) || !Number.isInteger(q)) { state.error = tr("Adet pozitif tam sayı olmalı (gerekirse birimi değiştirip adedi düzeltin)") + ": " + r.name; draw(); return; }
      if (!(Number(r.price) >= 0)) { state.error = tr("Birim fiyatı kontrol edin") + ": " + r.name; draw(); return; }
      if (!String(r.name || "").trim()) { state.error = tr("Kalem adı boş olamaz."); draw(); return; }
      if (r.expiry && !/^\d{4}-\d{2}-\d{2}$/.test(r.expiry)) { state.error = tr("SKT tarihini kontrol edin") + ": " + r.name; draw(); return; }
    }
    state.busy = true; state.error = ""; draw();
    try {
      const products = api.products();
      const inv = state.invoice;
      const notes = [inv.ettn ? "ETTN: " + inv.ettn : ""].filter(Boolean).join(" ");
      const result = await api.commit({
        supplier: state.supplierId === "new" ? {name: inv.supplier || tr("Faturadan eklenen tedarikçi"), notes: inv.taxId ? "VKN/TCKN: " + inv.taxId : ""} : {id: state.supplierId},
        invoice: inv.number, date: /^\d{4}-\d{2}-\d{2}$/.test(inv.date) ? inv.date : "", notes,
        lines: chosen.map(r => {
          const c = costOf(r), product = r.target === "new" ? null : products.find(p => p.id === r.target);
          const sale = r.salePrice !== "" ? money(r.salePrice) : NaN;
          return {
            product: product ? product.id : null, newKey: product ? "" : norm(r.name), name: String(r.name).trim().slice(0, 160),
            barcode: r.barcode || "", code: r.code || "", unit: PRODUCT_UNITS[r.unit] || "Adet", quantity: Number(r.quantity),
            amount: Math.max(0.01, round2(c.gross)), unitGross: round2(c.unitGross), unitNet: round2(c.unitNet), vat: Number(r.vat) || 0,
            salePrice: product ? (r.updatePrice && Number.isFinite(sale) ? sale : null) : (Number.isFinite(sale) ? sale : autoSale(r)),
            expiry: r.expiry || "", lot: String(r.lot || "").slice(0, 60), freeQty: r.freeQty || 0, free: c.gross === 0,
          };
        }),
      });
      const memory = loadMemory(), key = supplierKey();
      for (const r of chosen) if (r.target !== "new") memory[key + "|" + norm(r.name)] = r.target;
      saveMemory(memory);
      api.toast(tr("Stoğa işlendi") + ": " + result.lines + " " + tr("kalem") + (result.created ? ", " + result.created + " " + tr("yeni ürün") : "") + (result.priced ? ", " + result.priced + " " + tr("fiyat güncellendi") : ""));
      state.invoice = null; state.rows = [];
    } catch (e) { state.error = e.message; }
    state.busy = false; draw();
  }

  function numInput(r, key, label, {integer = false} = {}) {
    const i = el("input", "", {value: r[key] === "" || r[key] == null ? "" : String(r[key]).replace(".", ","), inputMode: integer ? "numeric" : "decimal", className: "num", disabled: state.busy});
    i.setAttribute("aria-label", label);
    i.addEventListener("change", () => {
      const v = money(i.value);
      if (!Number.isFinite(v) || v < 0) { i.value = String(r[key]).replace(".", ","); return; }
      r[key] = key === "vat" || key === "discPct" ? Math.min(100, v) : v;
      recalc(r); draw();
    });
    return i;
  }

  function cell(label, ...children) {
    const td = el("td", "", {dataset: {label}});
    td.append(...children.filter(Boolean));
    return td;
  }

  function draw() {
    const scrollY = root.querySelector(".ii-table")?.scrollLeft || 0;
    const head = el("div", "", {className: "ii-head"});
    const t = el("div");
    t.append(el("h1", tr("Faturadan Stok Girişi")), el("p", tr("Faturanın PDF'ini, fotoğrafını / ekran görüntüsünü ya da e-Fatura XML dosyasını yükleyin. Kalemlerin adı, adedi, fiyatı, iskontosu, KDV'si, lot ve SKT bilgisi okunur; belge toplamıyla karşılaştırıp onayınızla stoğa işlenir.")));
    head.append(t);
    const drop = el("label", "", {className: "ii-drop" + (state.busy ? " busy" : "")});
    const input = el("input", "", {type: "file", multiple: true, accept: ".pdf,application/pdf,.xml,application/xml,text/xml,image/*", disabled: state.busy});
    input.setAttribute("aria-label", tr("Fatura dosyası seçin"));
    input.addEventListener("change", () => readFiles(input.files));
    const icon = el("span", "", {className: "ii-drop-icon", ariaHidden: "true"});
    icon.innerHTML = '<svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg>';
    const chips = el("span", "", {className: "ii-chips"});
    for (const c of ["PDF · e-Fatura, e-Arşiv, ekstre", tr("Fotoğraf / ekran görüntüsü"), "e-Fatura XML"]) chips.append(el("em", c));
    drop.append(icon, el("strong", state.busy ? tr("Belge okunuyor…") : tr("Dosya seçin veya buraya bırakın")), el("span", tr("Birden çok sayfa / fotoğraf seçebilirsiniz.")), chips, input);
    drop.addEventListener("dragover", e => { e.preventDefault(); drop.classList.add("over"); });
    drop.addEventListener("dragleave", () => drop.classList.remove("over"));
    drop.addEventListener("drop", e => { e.preventDefault(); drop.classList.remove("over"); readFiles(e.dataTransfer.files); });
    const tools = el("div", "", {className: "ii-tools"});
    const cam = el("label", "", {className: "button ii-cam" + (state.busy ? " disabled" : "")});
    const camInput = el("input", "", {type: "file", accept: "image/*", capture: "environment", className: "visually-hidden", disabled: state.busy});
    camInput.addEventListener("change", () => readFiles(camInput.files));
    cam.append(el("span", "📷 " + tr("Kamerayla çek")), camInput);
    tools.append(cam, el("small", tr("İpucu: e-Faturalarda PDF veya XML en kesin sonucu verir. Fotoğrafı düz, gölgesiz ve sayfanın tamamı görünecek şekilde çekin.")));
    const parts = [head, drop, tools];
    if (state.status) {
      const st = el("div", "", {className: "ii-status", role: "status"});
      st.append(el("span", "", {className: "ii-spin", ariaHidden: "true"}), el("span", state.status));
      parts.push(st);
    }
    if (state.error) parts.push(el("p", state.error, {className: "form-error", role: "alert"}));
    if (state.invoice) parts.push(drawInvoice());
    root.replaceChildren(...parts);
    const tw = root.querySelector(".ii-table"); if (tw) tw.scrollLeft = scrollY;
  }

  function drawInvoice() {
    const inv = state.invoice, products = api.products();
    const card = el("section", "", {className: "ii-card"});
    const srcName = {xml: "e-Fatura XML", pdf: "PDF", scan: tr("Taranmış PDF"), photo: tr("Fotoğraf"), text: tr("Metin")}[inv.source] || "";
    const title = el("div", "", {className: "ii-card-head"});
    title.append(el("h2", tr("Okunan belge") + " · " + state.rows.length + " " + tr("kalem")), el("span", srcName, {className: "ii-badge"}));
    card.append(title);

    const meta = el("div", "", {className: "ii-meta"});
    const lab = (text, control, hint) => { const l = el("label"); l.append(el("span", text), control); if (hint) l.append(el("small", hint)); return l; };
    const sel = el("select", "", {disabled: state.busy});
    sel.append(el("option", tr("Yeni tedarikçi oluştur") + (inv.supplier ? ": " + inv.supplier : ""), {value: "new"}));
    for (const s of api.suppliers()) sel.append(el("option", s.name, {value: s.id}));
    sel.value = state.supplierId;
    sel.addEventListener("change", () => { state.supplierId = sel.value; draw(); });
    const n = el("input", "", {value: inv.number || "", maxLength: 40}); n.addEventListener("input", () => { inv.number = n.value; }); n.addEventListener("change", draw);
    const d = el("input", "", {type: "date", value: inv.date || ""}); d.addEventListener("input", () => { inv.date = d.value; });
    const mode = el("select");
    mode.append(el("option", tr("KDV hariç (e-Fatura birim fiyatı)"), {value: "excl"}), el("option", tr("KDV dahil (ekstre, fiş, perakende)"), {value: "incl"}));
    mode.value = state.vatIncluded ? "incl" : "excl";
    mode.addEventListener("change", () => { state.vatIncluded = mode.value === "incl"; state.autoMode = "manual"; draw(); });
    const modeHint = state.autoMode === "incl" || state.autoMode === "excl" ? tr("Belge toplamına göre otomatik seçildi") : state.autoMode === "xml" ? tr("e-Fatura birim fiyatları KDV hariçtir") : "";
    const mk = el("input", "", {value: state.markup, inputMode: "decimal", className: "num"}); mk.addEventListener("change", () => { state.markup = mk.value; draw(); });
    meta.append(lab(tr("Tedarikçi"), sel, inv.taxId ? "VKN/TCKN " + inv.taxId : ""), lab(tr("Fatura numarası"), n), lab(tr("Fatura tarihi"), d), lab(tr("Belgedeki fiyatlar"), mode, modeHint), lab(tr("Yeni ürünlerde kâr oranı (%)"), mk));
    card.append(meta);

    const opts = el("div", "", {className: "ii-opts"});
    if (inv.lines.some(l => l.free)) {
      const fl = el("label", "", {className: "ii-check"});
      const fc = el("input", "", {type: "checkbox", checked: state.mergeFree});
      fc.addEventListener("change", () => { state.mergeFree = fc.checked; buildRows(); draw(); });
      fl.append(fc, el("span", tr("Bedelsiz (mal fazlası) kalemleri aynı ürün ve lottaki ücretli satıra kat; birim maliyet buna göre düşer")));
      opts.append(fl);
    }
    if (opts.childNodes.length) card.append(opts);

    // Belge kontrolleri: toplam, mükerrer fatura, okunamayan satırlar.
    const rec = reconcile({...inv, lines: state.rows}, state.vatIncluded);
    if (rec.target != null) {
      const ok = rec.match;
      card.append(el("p", ok ? "✓ " + tr("Belge toplamı tuttu") + ": " + fmt(rec.target) : "⚠ " + tr("Belgedeki ödenecek tutar") + " " + fmt(rec.target) + ", " + tr("okunan kalemlerin toplamı") + " " + fmt(rec.sum.gross) + " (" + tr("fark") + " " + fmt(rec.diff) + "). " + tr("Eksik veya hatalı okunan satırları düzeltin ya da fiyat tipini değiştirin."), {className: "ii-note " + (ok ? "ok" : "warn")}));
    } else card.append(el("p", tr("Belgede toplam tutar okunamadı; kalemleri faturayla karşılaştırarak kontrol edin."), {className: "ii-note"}));
    const dup = duplicateOf(inv.number);
    if (dup) card.append(el("p", "⚠ " + tr("Bu fatura numarasıyla daha önce alış kaydedilmiş. Aynı faturayı ikinci kez eklemediğinizden emin olun.") + " (" + (dup.date || "") + ")", {className: "ii-note warn"}));
    if (state.rows.some(r => !r.confident)) card.append(el("p", tr("Sarı satırlarda adet × fiyat ile satır tutarı uyuşmadı; değerleri faturayla karşılaştırın."), {className: "ii-note"}));
    if (inv.unread?.length) {
      // Okunamayan satırlar: kaleme bağlanamayan, tutar taşıyan satırlar kullanıcıya gösterilir; tek dokunuşla kalem olarak eklenir.
      const box = el("div", "", {className: "ii-unread", role: "group"});
      box.setAttribute("aria-label", tr("Okunamayan satırlar"));
      box.append(el("p", "⚠ " + tr("Okunamayan satırlar — kontrol edin") + " (" + inv.unread.length + ")", {className: "ii-unread-title"}),
        el("small", tr("Bu satırlarda tutar var ama kaleme dönüştürülemedi. Faturada bir kalemse ekleyip adet ve fiyatı düzeltin.")));
      const ul = el("ul");
      for (const u of inv.unread.slice(0, 30)) {
        const li = el("li");
        const add = el("button", "＋ " + tr("Kalem olarak ekle"), {type: "button", className: "button small", disabled: state.busy});
        add.addEventListener("click", () => addUnread(u));
        const ign = el("button", tr("Yok say"), {type: "button", className: "button small ghost", disabled: state.busy});
        ign.addEventListener("click", () => { inv.unread = inv.unread.filter(x => x !== u); draw(); });
        li.append(el("code", u.text), add, ign);
        ul.append(li);
      }
      box.append(ul);
      card.append(box);
    }

    const wrap = el("div", "", {className: "ii-table"});
    const table = el("table");
    const h = el("tr");
    const H = ["", "Kalem", "Adet", "Birim fiyat", "İsk. %", "KDV %", "Tutar (KDV dahil)", "Birim maliyet", "Stok ürünü", "Satış fiyatı"];
    for (const l of H) h.append(el("th", l ? tr(l) : ""));
    const thead = el("thead"); thead.append(h);
    const tbody = el("tbody");
    const newGroups = new Map();
    for (const r of state.rows) if (r.include && r.target === "new") newGroups.set(norm(r.name), (newGroups.get(norm(r.name)) || 0) + 1);
    for (const r of state.rows) {
      const row = el("tr", "", {className: (r.confident ? "" : "ii-check-row ") + (r.include ? "" : "off")});
      const cb = el("input", "", {type: "checkbox", checked: r.include, disabled: state.busy});
      cb.setAttribute("aria-label", tr("Bu kalemi ekle"));
      cb.addEventListener("change", () => { r.include = cb.checked; draw(); });
      const nameBox = el("div", "", {className: "ii-name"});
      const nameInput = el("input", "", {value: r.name, maxLength: 160, disabled: state.busy});
      nameInput.setAttribute("aria-label", tr("Kalem adı"));
      nameInput.addEventListener("input", () => { r.name = nameInput.value; });
      nameInput.addEventListener("change", draw);
      nameBox.append(nameInput);
      const tags = el("small");
      const tagText = [r.barcode && tr("Barkod") + " " + r.barcode, r.code && tr("Kod") + " " + r.code].filter(Boolean).join(" · ");
      if (tagText) tags.append(tagText + " ");
      if (r.freeQty) tags.append(el("b", "+" + r.freeQty + " " + tr("bedelsiz"), {className: "ii-pill"}));
      else if (r.free) tags.append(el("b", tr("Bedelsiz"), {className: "ii-pill"}));
      if (tags.childNodes.length) nameBox.append(tags);
      const lot = el("div", "", {className: "ii-lot"});
      const lotIn = el("input", "", {value: r.lot || "", placeholder: tr("Lot / seri"), maxLength: 60, disabled: state.busy});
      lotIn.setAttribute("aria-label", tr("Seri / lot numarası"));
      lotIn.addEventListener("input", () => { r.lot = lotIn.value.trim(); });
      const skt = el("input", "", {type: "date", value: r.expiry || "", disabled: state.busy});
      skt.setAttribute("aria-label", tr("Son kullanma tarihi"));
      skt.addEventListener("input", () => { r.expiry = skt.value; });
      lot.append(lotIn, skt);
      nameBox.append(lot);

      const qtyBox = el("div", "", {className: "ii-qty"});
      qtyBox.append(numInput(r, "quantity", tr("Adet"), {integer: true}), el("small", tr(r.unit || "Adet")));
      const c = costOf(r);
      const target = el("div", "", {className: "ii-target"});
      const s = el("select", "", {disabled: state.busy});
      s.setAttribute("aria-label", tr("Stok ürünü"));
      s.append(el("option", "＋ " + tr("Yeni ürün oluştur"), {value: "new"}), el("option", tr("Bu satırı atla"), {value: "skip"}));
      const suggestions = new Map();
      const cur = r.target !== "new" && r.target !== "skip" ? products.find(x => x.id === r.target) : null;
      if (cur) suggestions.set(cur.id, cur);
      const words = norm(r.name).split(" ").filter(w => w.length > 2);
      for (const p of products) { if (suggestions.size >= 15) break; const n2 = norm(p.name); if (words.some(w => n2.includes(w)) || (r.barcode && p.barcode === r.barcode)) suggestions.set(p.id, p); }
      const grp = el("optgroup", "", {label: tr("Benzer ürünler")});
      for (const p of suggestions.values()) grp.append(el("option", p.name + (p.stock !== undefined ? " (" + tr("stok") + ": " + p.stock + ")" : ""), {value: p.id}));
      if (grp.childNodes.length) s.append(grp);
      const all = el("optgroup", "", {label: tr("Tüm ürünler")});
      for (const p of products.slice(0, 600)) if (!suggestions.has(p.id)) all.append(el("option", p.name, {value: p.id}));
      if (all.childNodes.length) s.append(all);
      s.value = r.target;
      s.addEventListener("change", () => { r.target = s.value; r.how = "manual"; r.updatePrice = false; r.salePrice = ""; draw(); });
      target.append(s);
      const priceBox = el("div", "", {className: "ii-sale"});
      if (cur) {
        const how = {barcode: tr("Barkodla eşleşti"), code: tr("Stok koduyla eşleşti"), memory: tr("Önceki eşleştirme"), name: tr("Ad benzerliği") + " %" + Math.round(r.score * 100), manual: tr("Elle seçildi")}[r.how] || "";
        const price = Number(cur.price) || 0;
        const margin = c.unitGross > 0 ? (price - c.unitGross) / c.unitGross * 100 : 0;
        const info = el("small", [how, tr("Satış") + " " + fmt(price), tr("Önceki alış") + " " + (cur.buy ? fmt(Number(cur.buy)) : "—")].filter(Boolean).join(" · "));
        target.append(info);
        if (c.unitGross > 0) target.append(el("small", (margin < 0 ? "⚠ " + tr("Zararına satış") : tr("Kâr marjı")) + " %" + Math.round(margin), {className: margin < 0 ? "ii-loss" : margin < 10 ? "ii-thin" : "ii-good"}));
        const ul = el("label", "", {className: "ii-check"});
        const uc = el("input", "", {type: "checkbox", checked: r.updatePrice, disabled: state.busy});
        uc.addEventListener("change", () => { r.updatePrice = uc.checked; if (uc.checked && r.salePrice === "") r.salePrice = String(autoSale(r) > price ? autoSale(r) : price).replace(".", ","); draw(); });
        ul.append(uc, el("span", tr("Satış fiyatını güncelle")));
        priceBox.append(ul);
        if (r.updatePrice) { const pi = el("input", "", {value: r.salePrice, inputMode: "decimal", className: "num"}); pi.setAttribute("aria-label", tr("Satış fiyatı")); pi.addEventListener("input", () => { r.salePrice = pi.value; }); priceBox.append(pi); }
      } else if (r.target === "new") {
        const pi = el("input", "", {value: r.salePrice, placeholder: String(autoSale(r)).replace(".", ","), inputMode: "decimal", className: "num", disabled: state.busy});
        pi.setAttribute("aria-label", tr("Satış fiyatı"));
        pi.addEventListener("input", () => { r.salePrice = pi.value; });
        priceBox.append(pi, el("small", tr("KDV dahil") + " · %" + (Number(String(state.markup).replace(",", ".")) || 0) + " " + tr("kâr")));
        if ((newGroups.get(norm(r.name)) || 0) > 1) target.append(el("small", tr("Aynı adlı satırlar tek ürün olarak açılır")));
      } else priceBox.append(el("span", "—"));
      row.append(
        cell("", cb), cell(tr("Kalem"), nameBox), cell(tr("Adet"), qtyBox), cell(tr("Birim fiyat"), numInput(r, "price", tr("Birim fiyat"))),
        cell(tr("İsk. %"), numInput(r, "discPct", tr("İskonto oranı"))), cell(tr("KDV %"), numInput(r, "vat", tr("KDV oranı"))),
        cell(tr("Tutar (KDV dahil)"), el("strong", fmt(c.gross)), el("small", tr("KDV") + " " + fmt(c.vatAmount))),
        cell(tr("Birim maliyet"), el("strong", fmt(c.unitGross)), el("small", tr("KDV hariç") + " " + fmt(c.unitNet))),
        cell(tr("Stok ürünü"), target), cell(tr("Satış fiyatı"), priceBox));
      row.children[6].className = row.children[7].className = "num";
      tbody.append(row);
    }
    table.append(thead, tbody);
    wrap.append(table);
    const chosen = state.rows.filter(r => r.include && r.target !== "skip");
    const sum = chosen.reduce((a, r) => { const c = costOf(r); a.net += c.net; a.vat += c.vatAmount; a.gross += c.gross; a.disc += Number(r.discAmt) || 0; return a; }, {net: 0, vat: 0, gross: 0, disc: 0});
    const totals = el("dl", "", {className: "ii-totals"});
    const tot = (k, v, strong) => { const dd = el("dd", fmt(v)); if (strong) dd.className = "strong"; totals.append(el("dt", k), dd); };
    if (sum.disc > 0) tot(tr("İskonto"), sum.disc);
    tot(tr("KDV hariç"), sum.net); tot(tr("KDV"), sum.vat); tot(tr("Genel toplam (KDV dahil)"), sum.gross, true);
    const foot = el("div", "", {className: "ii-foot"});
    const newCount = new Set(chosen.filter(r => r.target === "new").map(r => norm(r.name))).size;
    foot.append(el("span", chosen.length + " " + tr("kalem stoğa girecek") + (newCount ? ", " + newCount + " " + tr("yeni ürün açılacak") : "")));
    const cancel = el("button", tr("Vazgeç"), {type: "button", className: "button", disabled: state.busy});
    cancel.addEventListener("click", () => { state.invoice = null; state.rows = []; draw(); });
    const go = el("button", tr("Stoğa işle") + " (" + chosen.length + ")", {type: "button", className: "button primary", disabled: state.busy || !chosen.length || !api.canWrite});
    go.addEventListener("click", apply);
    foot.append(cancel, go);
    const addBar = el("div", "", {className: "ii-addbar"});
    const addBtn = el("button", "＋ " + tr("Kalem ekle"), {type: "button", className: "button", disabled: state.busy});
    addBtn.addEventListener("click", () => addLine({name: "", quantity: 1, price: 0}));
    addBar.append(addBtn, el("small", tr("Faturada olup okunmayan bir kalemi elle ekleyin.")));
    card.append(wrap, addBar, totals, foot);
    if (!api.canWrite) card.append(el("p", tr("Stok ve alış kaydı yetkiniz olmadığı için yalnız önizleme yapabilirsiniz."), {className: "ii-note"}));
    if (inv.raw) { const raw = el("details"); raw.append(el("summary", tr("Okunan metni göster")), el("pre", inv.raw)); card.append(raw); }
    return card;
  }

  draw();
}
