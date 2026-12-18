// Büyükbaş, koyun, keçi paneli: aynı VetZimo oturumu, müşteri, ürün/stok ve satış altyapısı.
// Sunucu iş kurallarını uygular (arınma, stok, yetki); bu modül yalnız ekran ve bağlantısız kayıt kuyruğudur.
// Bağlantı koptuğunda yalnız işlem anahtarlı (tekrar gönderimde çift kayıt oluşturmayan) kayıtlar kuyruğa alınır.

const SPECIES = {sigir: "Sığır", manda: "Manda", koyun: "Koyun", keci: "Keçi"};
const KINDS = {heat: "Kızgınlık", insemination: "Tohumlama", pregcheck: "Gebelik muayenesi", calving: "Doğum", abort: "Abort", dryoff: "Kuruya çıkış",
  milk: "Süt kaydı", weight: "Tartım", mastitis: "Meme muayenesi", hoof: "Ayak / topallık", vaccine: "Aşı", note: "Not", move: "Taşıma", bcs: "Vücut kondisyonu",
  colostrum: "Kolostrum ve göbek bakımı", weaning: "Sütten kesme", sync_in: "Sünger / CIDR takıldı", sync_out: "Sünger / CIDR çıkarıldı",
  fresh: "Taze inek kontrolü", famacha: "FAMACHA (anemi)", fec: "Dışkıda yumurta sayımı (EPG)", shearing: "Kırkım", ram: "Koç / teke katımı"};
const EXIT_REASONS = {ureme: "Üreme sorunu", meme: "Meme / mastitis", ayak: "Ayak / topallık", metabolik: "Metabolik", verim: "Düşük verim", yas: "Yaş", kaza: "Kaza / yaralanma", hastalik: "Diğer hastalık", satis: "Damızlık / canlı satış", besi: "Besi sonu kesim", diger: "Diğer"};
const DEVICES = {sunger: "Vajinal sünger", cidr: "CIDR", prid: "PRID (vajinal spiral)", implant: "Kulak implantı (norgestomet)", melatonin: "Melatonin implantı (kulak dibi)", diger: "Diğer progesteron aygıtı"};
const QUARTERS = {SO: "Sol ön", SA: "Sol arka", RO: "Sağ ön", RA: "Sağ arka"};
const TABS = [["", "Pano"], ["isler", "İş listesi"], ["zeka", "Sürü zekâsı"], ["hayvanlar", "Hayvanlar"], ["isletmeler", "İşletmeler"], ["ciftlik", "Çiftlik yönetimi"], ["toplu", "Toplu uygulama"], ["ureme", "Üreme"], ["lab", "Laboratuvar"], ["ziyaret", "Güzergah ve ziyaretler"], ["rapor", "Raporlar"], ["formlar", "Formlar ve çıktılar"], ["ayarlar", "Ayarlar"]];
const TAB_ICON = {"": "grid", isler: "check", zeka: "pulse", hayvanlar: "tag", isletmeler: "barn", ciftlik: "herd", toplu: "syringe", ureme: "heart", lab: "flask", ziyaret: "pin", rapor: "chart", formlar: "doc", ayarlar: "gear"};
const ICONS = {grid: "M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z", doc: "M6 2h9l5 5v15H6zM14 2v6h6M9 13h8M9 17h8M9 9h2", tag: "M3 12V4h8l9 9-8 8zM7.5 7.5h.01", barn: "M3 21V10l9-6 9 6v11M9 21v-6h6v6M3 10h18",
  syringe: "M18 2l4 4M17 7l-3-3M15 5L5 15l4 4L19 9M7 17l-3 3M10 10l2 2M13 7l2 2", heart: "M12 20s-7-4.4-9-9a5 5 0 0 1 9-4 5 5 0 0 1 9 4c-2 4.6-9 9-9 9z",
  flask: "M9 3h6M10 3v6l-5 9a2 2 0 0 0 2 3h10a2 2 0 0 0 2-3l-5-9V3M7.5 15h9", pin: "M12 21s7-6.2 7-12a7 7 0 0 0-14 0c0 5.8 7 12 7 12zM12 11.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5",
  chart: "M4 20V10M10 20V4M16 20v-7M22 20H2", gear: "M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z",
  case: "M4 8h16v12H4zM9 8V5h6v3M12 12v4M10 14h4", drop: "M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11z", clock: "M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2",
  check: "M9 11l3 3 8-8M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11", pulse: "M3 12h4l3-8 4 16 3-8h4", bolt: "M13 2L4 14h7l-1 8 9-12h-7z",
  herd: "M4 14c0-3 2-5 5-5h4c3 0 5 2 5 5v2H4zM18 11l3-2M6 16v4M16 16v4M8 9V7M14 9V7", alert: "M12 3l10 18H2zM12 10v5M12 18h.01", info: "M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 11v6M12 7.5h.01"};
const countUp = el => {
  const still = matchMedia("(prefers-reduced-motion: reduce)").matches;
  el.querySelectorAll("[data-count]").forEach(b => {
    const to = +b.dataset.count; if (still || !to) return;
    const t0 = performance.now(), d = 900;
    const step = t => { const k = Math.min(1, (t - t0) / d); b.textContent = Math.round(to * (1 - Math.pow(1 - k, 3))); if (k < 1) requestAnimationFrame(step); };
    b.textContent = "0"; requestAnimationFrame(step);
  });
};
const icon = (k, z = 18) => `<svg class="lv-ic" width="${z}" height="${z}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${ICONS[k] || ICONS.grid}"/></svg>`;
/* Uygulama yolları: kısa kod (kayıtta saklanır) → okunur ad. Bakanlık ÜÖÖ metninden okunan yollar aynı kodları kullanır. */
const ROUTE_LABEL = {IM: "Kas içi (IM)", SC: "Deri altı (SC)", IV: "Damar içi (IV)", PO: "Ağızdan (oral)", IMM: "Meme içi", Intrauterin: "Rahim içi",
  Intravajinal: "Vajina içi", "Pour-on": "Sırta dökme (pour-on)", "Spot-on": "Damla (spot-on)", ID: "Deri içi (ID)", IP: "Karın içi (IP)", "Intraartiküler": "Eklem içi",
  Intranazal: "Burun içi", "Göz": "Göze", Kulak: "Kulağa", Topikal: "Deri üzerine / haricen"};
const ROUTES = Object.keys(ROUTE_LABEL);
const SP_NAME = {sigir: "Sığır", manda: "Manda", koyun: "Koyun", keci: "Keçi", at: "At", kanatli: "Kanatlı", domuz: "Domuz", diger: "Diğer"};
const normTr = s => String(s || "").replace(/İ/g, "i").replace(/I/g, "ı").toLocaleLowerCase("tr").replace(/ç/g, "c").replace(/ğ/g, "g").replace(/ı/g, "i").replace(/ö/g, "o").replace(/ş/g, "s").replace(/ü/g, "u").replace(/[^a-z0-9%]+/g, " ").trim();
const fmtN = (n, d = 2) => Number(n).toLocaleString("tr-TR", {maximumFractionDigits: d});
const wdDays = h => h == null ? null : h % 24 === 0 ? `${fmtN(h / 24)} gün` : `${fmtN(h)} saat`;

/* Gebelik görsel cetveli: döllenmeden bugüne geçen gün, türün gebelik süresine göre 11 gelişim evresine (0–10) ve doğuma (11) yansıtılır. */
const GEST_IMG = {sigir: "sigir", manda: "sigir", koyun: "koyun", keci: "keci"};
function gestStrip(r, species, T) {
  if (!r.pregnant || !r.conceived || !r.gestation) return "";
  const total = r.gestation, day = Math.max(0, Math.round((Date.parse(today()) - Date.parse(r.conceived)) / 864e5));
  const now = day > total ? 11 : Math.min(10, Math.floor(day / total * 11)), pct = Math.min(100, day / total * 100);
  const img = i => `<img src="/pregnancy/${GEST_IMG[species] || "sigir"}-${i}.webp?v=1" width="56" height="56" alt="" loading="lazy" decoding="async" draggable="false">`;
  const left = total - day;
  return `<section class="lv-gest" aria-label="${T("Gebelik cetveli")}"><div class="lv-gest-head"><b>${T("Gebelik cetveli")}</b><span>${T("Gün")} ${day} / ${total} · ${left > 0 ? `${left} ${T("gün kaldı")}` : T("Doğum zamanı geldi")}</span></div>
    <div class="lv-gest-bar"><i style="width:${pct.toFixed(1)}%"></i></div>
    <ol class="lv-gest-steps">${Array.from({length: 12}, (_, i) => `<li class="${i < now ? "done" : i === now ? "now" : ""}" title="${i === 11 ? T("Doğum") : `${T("Gün")} ${Math.round(i * total / 11)}`}">${img(i)}<small>${i === 11 ? T("Doğum") : Math.round(i * total / 11)}</small></li>`).join("")}</ol></section>`;
}

const pad = n => String(n).padStart(2, "0");
const nowLocal = () => { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`; };
const today = () => nowLocal().slice(0, 10);
const opKey = () => (crypto.randomUUID?.() || Date.now().toString(36) + Math.random().toString(36).slice(2)).replace(/[^A-Za-z0-9_-]/g, "").slice(0, 48);
const num = v => { const n = Number(String(v ?? "").replace(",", ".")); return v === "" || v == null || !Number.isFinite(n) ? null : n; };
const deviceId = (() => { try { let d = localStorage.getItem("vz-lv-device"); if (!d) { d = "web-" + opKey().slice(0, 12); localStorage.setItem("vz-lv-device", d); } return d; } catch { return "web"; } })();

export function mountLivestock(root, ctx) {
  const {api, tr, esc, scope} = ctx;
  const T = s => tr(s);
  const canWrite = ctx.canWrite !== false;
  const sub = ctx.sub || "", id = ctx.id || "";
  const branch = ctx.branch || "";
  const qs = o => new URLSearchParams(Object.fromEntries(Object.entries({...o, ...(branch ? {branch} : {})}).filter(([, v]) => v !== "" && v != null))).toString();
  const go = h => { location.hash = "#buyukbas" + (h ? "/" + h : ""); };
  const fmtDT = s => s ? `${s.slice(8, 10)}.${s.slice(5, 7)}.${s.slice(0, 4)}${s.length > 10 && s.slice(11, 16) !== "00:00" ? " " + s.slice(11, 16) : ""}` : "—";
  const fmtD = s => s ? `${s.slice(8, 10)}.${s.slice(5, 7)}.${s.slice(0, 4)}` : "—";
  const toast = (m, bad) => ctx.toast ? ctx.toast(m, bad) : alert(m);

  /* ---------------- bağlantısız kuyruk ---------------- */
  const QKEY = "vz-lv-outbox:" + (scope || "x");
  const qRead = () => { try { return JSON.parse(localStorage.getItem(QKEY) || "[]"); } catch { return []; } };
  const qWrite = q => { try { localStorage.setItem(QKEY, JSON.stringify(q.slice(-500))); } catch {} };
  const setSync = () => { try { localStorage.setItem(QKEY + ":last", new Date().toISOString()); } catch {} paintSync(); };
  const lastSync = () => { try { return localStorage.getItem(QKEY + ":last") || ""; } catch { return ""; } };
  async function raw(method, body, query) {
    const r = await api("/api/livestock" + (query ? "?" + query : ""), method === "GET" ? {} : {method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify(body)});
    let data = {};
    try { data = await r.json(); } catch {}
    if (!r.ok) { const e = new Error(data.error || data.message || T("İşlem tamamlanamadı.")); e.status = r.status; throw e; }
    return data;
  }
  const get = async q => { const d = await raw("GET", null, qs(q)); setSync(); return d; };
  async function post(body, {queue = false} = {}) {
    if (queue && !body.opKey) body.opKey = opKey();
    body.device = deviceId;
    try { const d = await raw("POST", body); setSync(); return d; }
    catch (e) {
      if (queue && !e.status) {
        const q = qRead(); q.push({body, at: new Date().toISOString(), tries: 0}); qWrite(q); paintSync();
        return {queued: true};
      }
      throw e;
    }
  }
  let flushing = false;
  async function flush() {
    if (flushing || !navigator.onLine) return;
    const q = qRead(); if (!q.length) return;
    flushing = true;
    const keep = [], conflicts = [];
    for (const item of q) {
      try { await raw("POST", item.body); }
      catch (e) {
        if (!e.status) { keep.push(item); continue; }
        // Sunucu reddetti (ör. arınma, çıkış yapılmış hayvan): sessizce silinmez, gözden geçirme listesine düşer.
        conflicts.push({...item, error: e.message});
      }
    }
    qWrite(keep);
    if (conflicts.length) { try { const c = JSON.parse(localStorage.getItem(QKEY + ":conflicts") || "[]"); localStorage.setItem(QKEY + ":conflicts", JSON.stringify([...c, ...conflicts].slice(-200))); } catch {} }
    if (q.length !== keep.length) setSync();
    flushing = false; paintSync();
  }
  const conflicts = () => { try { return JSON.parse(localStorage.getItem(QKEY + ":conflicts") || "[]"); } catch { return []; } };
  function paintSync() {
    const el = root.querySelector("[data-lv-sync]"); if (!el) return;
    const n = qRead().length, c = conflicts().length, l = lastSync();
    el.className = "lv-sync" + (n ? " pending" : "") + (c ? " conflict" : "") + (!navigator.onLine ? " offline" : "");
    el.innerHTML = `<i></i><span>${!navigator.onLine ? T("Bağlantı yok") : n ? T("Gönderilmeyi bekleyen") + ": " + n : T("Eşitlendi")}</span>` +
      `<small>${T("Son eşitleme")}: ${l ? esc(new Date(l).toLocaleString(document.documentElement.lang || "tr")) : "—"}</small>` + (c ? `<button type="button" class="lv-link" data-lv-conflicts>${T("Çakışma")}: ${c}</button>` : "");
  }
  if (!window.__vzLvSync) { window.__vzLvSync = 1; addEventListener("online", () => window.__vzLvFlush?.()); setInterval(() => window.__vzLvFlush?.(), 30000); }
  window.__vzLvFlush = flush;

  /* ---------------- iskelet ---------------- */
  const tab = ["hayvan"].includes(sub) ? "hayvanlar" : sub === "isletme" ? "isletmeler" : sub === "parti" ? "toplu" : sub === "tarama" ? "isler" : sub;
  const now = new Date(), hr = now.getHours();
  const hello = T(hr < 5 ? "İyi geceler" : hr < 12 ? "Günaydın" : hr < 18 ? "İyi günler" : "İyi akşamlar");
  root.innerHTML = `<div class="lv${tab ? " lv-compact" : ""}">
    <header class="lv-hero" data-lv-hero>
      <div class="lv-scape" aria-hidden="true"><i class="lv-photo"></i><i class="lv-tint"></i><i class="lv-sweep"></i></div>
      <div class="lv-hero-txt">
        <span class="lv-eyebrow"><i class="lv-beat"></i>${T("Sürü nabzı")} · ${T("Büyükbaş, koyun, keçi")}</span>
        <h1>${sub === "tarama" ? T("Hızlı tarama") : tab ? T(TABS.find(t => t[0] === tab)?.[1] || "Pano") : `${hello}`}</h1>
        <p>${esc(now.toLocaleDateString(document.documentElement.lang || "tr", {weekday: "long", day: "numeric", month: "long", year: "numeric"}))}</p>
        <div class="lv-quick">${[["isler", "check", "İş listesi"], ["tarama", "bolt", "Hızlı tarama"], ["zeka", "pulse", "Sürü zekâsı"], ["hayvanlar", "tag", "Hayvanlar"]].map(([k, ic, l]) => `<a class="lv-qb" href="#buyukbas/${k}">${icon(ic)}<span>${T(l)}</span></a>`).join("")}</div>
      </div>
      <div class="lv-ring lv-ring-wait" data-lv-ring><svg viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="52" class="bg"/><circle cx="60" cy="60" r="52" class="fg" pathLength="100"/></svg>
        <div><b data-lv-ring-pct>—</b><span>${T("Satışa uygun")}</span><small data-lv-ring-sub></small></div></div>
      <div data-lv-sync class="lv-sync"></div>
    </header>
    <nav class="lv-tabs" aria-label="${T("Büyükbaş bölümleri")}">${TABS.map(([k, l]) => `<a href="#buyukbas${k ? "/" + k : ""}" ${k === tab ? 'aria-current="page"' : ""}>${icon(TAB_ICON[k] || "grid")}<span>${T(l)}</span></a>`).join("")}</nav>
    <div class="lv-body" data-lv-body><p class="lv-muted">${T("Yükleniyor…")}</p></div></div>
    <dialog class="lv-dialog" data-lv-dialog><form method="dialog" data-lv-form></form></dialog>`;
  const body = root.querySelector("[data-lv-body]");
  const dlg = root.querySelector("[data-lv-dialog]"), form = root.querySelector("[data-lv-form]");
  paintSync(); flush();
  root.addEventListener("click", e => {
    const b = e.target.closest("[data-lv-conflicts]");
    if (b) {
      const c = conflicts();
      modal(T("Sunucunun kabul etmediği bağlantısız kayıtlar"), `<div class="lv-list">${c.map(x => `<div class="lv-row"><b>${esc(KINDS[x.body.kind] || x.body.productName || x.body.op)}</b><span>${esc(fmtDT((x.body.at || "").replace("T", " ")))}</span><span class="lv-bad">${esc(x.error)}</span></div>`).join("")}</div><p class="lv-muted">${T("Bu kayıtlar sunucuya işlenmedi. Bilgileri kontrol edip yeniden girin.")}</p>`,
        [], {extra: `<button type="button" class="button" data-lv-clearc>${T("Listeyi temizle")}</button>`});
      form.querySelector("[data-lv-clearc]")?.addEventListener("click", () => { try { localStorage.removeItem(QKEY + ":conflicts"); } catch {} dlg.close(); paintSync(); });
    }
  });

  /* ---------------- form penceresi ---------------- */
  // Alan: [ad, etiket, tür, seçenekler]
  function field([name, label, type = "text", opt = {}]) {
    const req = opt.required ? " required" : "", val = opt.value ?? "", ph = opt.placeholder ? ` placeholder="${esc(opt.placeholder)}"` : "";
    const hint = opt.hint ? `<small>${opt.hint}</small>` : "";
    if (type === "select") return `<label class="lv-f ${opt.wide ? "wide" : ""}"><span>${T(label)}</span><select name="${name}"${req}>${opt.items.map(([v, l, dis]) => `<option value="${esc(v)}" ${String(v) === String(val) ? "selected" : ""} ${dis ? "disabled" : ""}>${esc(l)}</option>`).join("")}</select>${hint}</label>`;
    if (type === "textarea") return `<label class="lv-f wide"><span>${T(label)}</span><textarea name="${name}" rows="${opt.rows || 3}"${req}${ph}>${esc(val)}</textarea>${hint}</label>`;
    if (type === "check") return `<label class="lv-check ${opt.wide ? "wide" : ""}"><input type="checkbox" name="${name}" ${val ? "checked" : ""}><span>${T(label)}</span></label>`;
    if (type === "html") return `<div class="lv-f wide">${opt.html}</div>`;
    return `<label class="lv-f ${opt.wide ? "wide" : ""}"><span>${T(label)}</span><input name="${name}" type="${type}" value="${esc(val)}"${req}${ph}${opt.step ? ` step="${opt.step}"` : ""}${opt.min != null ? ` min="${opt.min}"` : ""}${opt.max != null ? ` max="${opt.max}"` : ""} ${type === "number" ? 'inputmode="decimal"' : ""}>${hint}</label>`;
  }
  function modal(title, inner, actions = [], {extra = ""} = {}) {
    form.innerHTML = `<header><h2>${esc(title)}</h2><button type="button" class="lv-x" aria-label="${T("Kapat")}" data-lv-close>×</button></header><div class="lv-grid">${inner}</div><p class="lv-err" data-lv-err hidden></p>
      <footer>${extra}<button type="button" class="button" data-lv-close>${T("Vazgeç")}</button>${actions.map(([l, k]) => `<button type="submit" class="button primary" value="${k}">${T(l)}</button>`).join("")}</footer>`;
    form.querySelectorAll("[data-lv-close]").forEach(b => b.onclick = () => dlg.close());
    if (!dlg.open) dlg.showModal();
    return form;
  }
  function ask(title, fields, onSubmit, {label = "Kaydet", extra = "", after} = {}) {
    modal(title, fields.map(field).join(""), [[label, "ok"]], {extra});
    after?.(form);
    form.onsubmit = async ev => {
      ev.preventDefault();
      const fd = new FormData(form), data = {};
      for (const [k, v] of fd.entries()) data[k] = typeof v === "string" ? v.trim() : v;
      form.querySelectorAll('input[type=checkbox]').forEach(c => data[c.name] = c.checked);
      const err = form.querySelector("[data-lv-err]"), btn = form.querySelector('button[type=submit]');
      err.hidden = true; btn.disabled = true;
      try { const r = await onSubmit(data, form); dlg.close(); if (r?.queued) toast(T("Bağlantı yok: kayıt bu cihazda bekliyor, bağlantı gelince gönderilecek.")); else if (r !== false) toast(T("Kaydedildi.")); render(); }
      catch (e) { err.textContent = e.message; err.hidden = false; }
      finally { btn.disabled = false; }
    };
  }
  const when = v => (v || nowLocal()).replace("T", " ");
  const fail = e => { body.innerHTML = `<div class="lv-empty"><b>${T("Bu bölüm açılamadı.")}</b><p>${esc(e.message)}</p><button type="button" class="button" data-lv-retry>${T("Tekrar dene")}</button></div>`; body.querySelector("[data-lv-retry]").onclick = render; };
  const chip = (t, cls = "") => `<span class="lv-chip ${cls}">${t}</span>`;
  const wdText = w => w.until ? `${T("bitiş")} ${fmtDT(w.until)}` : T("süre bilinmiyor – doğrulama bekliyor");
  const empty = t => `<p class="lv-muted lv-pad">${T(t)}</p>`;
  const card = (title, inner, tools = "") => `<section class="lv-card"><header><h2>${T(title)}</h2>${tools}</header>${inner}</section>`;
  // Satışlar ve sonradan tahsilat: kayıtlar klinik satış listesinden gelir; düğmeler uygulamanın satış/tahsilat formlarını açar.
  const salesCard = q => {
    const L = ctx.sales ? ctx.sales(q) || [] : [];
    if (!L.length) return "";
    const due = L.reduce((t, x) => t + (x.open > 0 ? x.open : 0), 0), openN = L.filter(x => x.open > 0).length;
    return `<section class="lv-card lv-sales" data-ui-preserve><header><h2>${T("Satışlar ve tahsilat")}</h2>${openN ? chip(`${openN} ${T("açık satış")} · ${esc(ctx.money ? ctx.money(due) : (due / 100).toFixed(2))}`, "warn") : chip(T("Tümü tahsil edildi"), "ok")}</header>
      <style>.lv-sales .vz-sr{display:flex;flex-wrap:wrap;gap:.35rem .9rem;align-items:center;justify-content:space-between;padding:.65rem 0;border-top:1px solid color-mix(in srgb,currentColor 12%,transparent)}.lv-sales .vz-sr:first-of-type{border-top:0}.lv-sales .vz-sr-main{flex:1 1 15rem;min-width:0}.lv-sales .vz-sr-main small{display:block;opacity:.75;overflow-wrap:anywhere}.lv-sales .vz-sr-sum{display:flex;flex-wrap:wrap;gap:.25rem .8rem;align-items:center;font-variant-numeric:tabular-nums}.lv-sales .vz-sr-acts{display:flex;gap:.4rem;flex-wrap:wrap}</style>
      <div class="vz-srs">${L.map(x => `<div class="vz-sr">
        <div class="vz-sr-main"><b>${esc(x.date)}</b> · ${esc(x.detail || "—")}${x.label ? `<small>🐄 ${esc(x.label)}</small>` : ""}${x.client ? `<small>${esc(x.client)}</small>` : ""}</div>
        <div class="vz-sr-sum"><span>${T("Tutar")}: <b>${esc(x.total)}</b></span><span>${T("Tahsil edilen")}: <b>${esc(x.paid)}</b></span>${x.open > 0 ? chip(`${T("Kalan")} ${esc(x.openText)}`, "warn") : chip(T("Ödendi"), "ok")}</div>
        <div class="vz-sr-acts">${x.open > 0 && ctx.collect ? `<button type="button" class="button small primary" data-edit="collections" data-link="${esc(x.id)}">${T("Tahsilat al")}</button><a class="button small" href="#alacaklar/yeni/${encodeURIComponent(x.id)}">${T("Ödeme planı")}</a>` : ""}<button type="button" class="button small" data-edit="sales" data-id="${esc(x.id)}">${T("Aç")}</button></div></div>`).join("")}</div></section>`;
  };

  let farmsCache = null, productsCache = null;
  const farms = async () => farmsCache ??= (await get({view: "farms"})).farms;
  const products = async () => productsCache ??= (await get({view: "products"})).products;
  const farmItems = list => list.map(f => [f.id, f.name]);

  /* ---------------- ortak formlar ---------------- */
  async function farmForm(f = {}) {
    const kinds = {sut: "Süt sığırcılığı", besi: "Besi", damizlik: "Damızlık", karma: "Karma işletme", manda: "Manda", koyun: "Koyunculuk", keci: "Keçicilik"};
    const branches = ctx.branches || [];
    ask(f.id ? T("İşletmeyi düzenle") : T("Yeni işletme"), [
      ["name", "İşletme adı", "text", {required: true, value: f.name, wide: true}],
      ["kind", "İşletme türü", "select", {items: Object.entries(kinds).map(([k, v]) => [k, T(v)]), value: f.kind || "sut"}],
      ["regNo", "İşletme tescil no", "text", {value: f.reg_no}],
      ...(ctx.role === "dealer" && !f.id && branches.length > 1 ? [["branch", "Şube", "select", {items: branches.map(b => [b.id, b.name]), value: branch}]] : []),
      ["ownerName", "Yetiştirici / sorumlu", "text", {value: f.owner_name}], ["phone", "Telefon", "tel", {value: f.phone}],
      ["address", "Adres / konum tarifi", "text", {value: f.address, wide: true}],
      ["lat", "Enlem", "text", {value: f.lat ?? ""}], ["lng", "Boylam", "text", {value: f.lng ?? ""}],
      ["notes", "Notlar", "textarea", {value: f.notes}]],
      d => post({op: "farm.save", id: f.id || "", branch: d.branch || branch, ...d}).then(r => { farmsCache = null; return r; }));
  }
  async function animalForm(a = {}, farmId = "") {
    const fl = await farms();
    if (!fl.length) { toast(T("Önce bir işletme ekleyin."), true); return farmForm(); }
    ask(a.id ? T("Hayvanı düzenle") : T("Yeni hayvan"), [
      ["farm", "İşletme", "select", {items: farmItems(fl), value: a.farm_id || farmId || fl[0].id, required: true}],
      ["species", "Tür", "select", {items: Object.entries(SPECIES).map(([k, v]) => [k, T(v)]), value: a.species || "sigir"}],
      ...(a.id ? [] : [["tag", "Resmî küpe numarası", "text", {placeholder: "TR…"}], ["rfid", "RFID / elektronik küpe", "text"]]),
      ["name", "Adı (isteğe bağlı)", "text", {value: a.name}], ["breed", "Irk", "text", {value: a.breed}],
      ["sex", "Cinsiyet", "select", {items: [["D", T("Dişi")], ["E", T("Erkek")]], value: a.sex || "D"}],
      ["birth", "Doğum tarihi", "date", {value: a.birth || "", max: today()}], ["birthEstimated", "Doğum tarihi tahmini", "check", {value: +a.birth_estimated}],
      ["group", "Grup / padok", "text", {value: a.grp}], ["sire", "Baba (boğa / koç / teke)", "text", {value: a.sire}],
      ["source", "Kaynak", "select", {items: [["kayit", T("Mevcut kayıt")], ["satinalma", T("Satın alma")], ["dogum", T("İşletmede doğum")]], value: a.source || "kayit"}],
      ["sourceFarm", "Geldiği işletme", "text", {value: a.source_farm}], ["arrived", "Geliş tarihi", "date", {value: a.arrived || "", max: today()}],
      ["color", "Renk / belirgin işaret", "text", {value: a.color}], ...(a.id ? [] : [["allowNoTag", "Küpe sonra takılacak (yeni doğan)", "check", {wide: true}]]),
      ["notes", "Notlar", "textarea", {value: a.notes}]],
      d => post({op: "animal.save", id: a.id || "", dam: a.dam_id || "", ...d}).then(r => { if (!a.id && r.id) setTimeout(() => go("hayvan/" + r.id)); return r; }));
  }

  /** Doz hesabı: mg/kg × kg = mg; mg ÷ (mg/mL) = mL. Prospektüste mL/kg varsa mL doğrudan hesaplanır. Ağırlığın kaynağı ve tarihi gösterilir, eski ağırlık uyarılır. */
  function doseHelper(weight) {
    const old = weight && (Date.now() - new Date(weight.at.replace(" ", "T")).getTime()) / 864e5 > 30;
    return `<div class="lv-dose"><b>${T("Doz hesabı (kg canlı ağırlığa göre)")}</b><div class="lv-dose-row">
      <label>${T("Canlı ağırlık (kg)")}<input data-d-kg inputmode="decimal" value="${weight ? weight.kg : ""}"></label>
      <label>${T("Doz")} (<span data-d-unit>mg</span>/kg)<input data-d-mgkg inputmode="decimal"></label>
      <label>${T("Konsantrasyon")} (<span data-d-unit2>mg</span>/mL)<input data-d-conc inputmode="decimal"></label>
      <label>${T("Hacim (mL/kg)")}<input data-d-mlkg inputmode="decimal"></label><output data-d-out>—</output></div>
      <small class="lv-muted" data-d-src></small>
      <small class="${old || !weight ? "lv-warn" : ""}">${weight ? `${T("Ağırlık kaynağı")}: ${weight.estimated ? T("tahmini") : T("kayıt")} · ${fmtDT(weight.at)}${old ? " · " + T("30 günden eski, yeniden tartın") : ""}` : T("Kayıtlı ağırlık yok; tartım veya şerit ölçümü girin.")}</small>
      <small class="lv-muted">${T("Hesap yalnız yardımcıdır; doz kararı hekimindir.")}</small></div>`;
  }
  function wireDose(f) {
    const kg = f.querySelector("[data-d-kg]"); if (!kg) return;
    const dose = f.querySelector("[name=dose]");
    if (dose) dose.addEventListener("input", () => { dose.dataset.auto = ""; });
    const calc = () => {
      const k = num(kg.value), m = num(f.querySelector("[data-d-mgkg]").value), c = num(f.querySelector("[data-d-conc]").value), mk = num(f.querySelector("[data-d-mlkg]").value);
      const unit = f.querySelector("[data-d-unit]")?.textContent || "mg";
      const u2 = f.querySelector("[data-d-unit2]"); if (u2) u2.textContent = unit;
      const total = k && m ? k * m : null;
      const ml = k && mk ? k * mk : total != null && c ? total / c : null;
      const out = [total != null ? `${fmtN(total, 1)} ${unit}` : "", ml != null ? `${fmtN(ml, 2)} mL` : ""].filter(Boolean).join(" = ");
      f.querySelector("[data-d-out]").textContent = out || "—";
      if (dose && out && (!dose.value || dose.dataset.auto === "1")) {
        dose.value = `${m ? fmtN(m, 3) + " " + unit + "/kg" : fmtN(mk, 4) + " mL/kg"} · ${out} (${fmtN(k, 1)} kg)`.slice(0, 80);
        dose.dataset.auto = "1";
      }
    };
    f.querySelectorAll("[data-d-kg],[data-d-mgkg],[data-d-conc],[data-d-mlkg]").forEach(i => i.oninput = calc);
  }
  async function productPicker(f, {productField = "product", lotField = "lot", nameField = "productName", species, route} = {}) {
    const sel = f.querySelector(`[name=${productField}]`), lot = f.querySelector(`[name=${lotField}]`), info = f.querySelector("[data-wd-info]");
    const list = await products();
    sel.innerHTML = `<option value="">${T("Stok dışı / elle yaz")}</option>` + list.map(p => `<option value="${esc(p.id)}">${esc(p.name)}${p.tracked ? ` · ${p.stock} ${esc(p.unit)}` : ""}</option>`).join("");
    const paint = () => {
      const p = list.find(x => x.id === sel.value);
      const nm = f.querySelector(`[name=${nameField}]`); if (p && nm) nm.value = p.name;
      lot.innerHTML = !p || !p.tracked ? `<option value="">${T("Parti gerekmez")}</option>` : p.lots.length ? p.lots.map((l, i) => `<option value="${esc(l.id)}" ${l.expired || l.recalled ? "disabled" : ""} ${i === p.lots.findIndex(x => !x.expired && !x.recalled) ? "selected" : ""}>${esc(l.serial || (String(l.id).startsWith("initial-") ? T("Mevcut stok") : l.id))} · SKT ${fmtD(l.expiry)} · ${l.remaining}${l.expired ? " · " + T("SKT geçti") : ""}${l.recalled ? " · " + T("geri çağrıldı") : ""}</option>`).join("") : `<option value="">${T("Stokta parti yok")}</option>`;
      if (info) {
        const sp = species || f.querySelector("[name=species]")?.value, rt = route || f.querySelector("[name=route]")?.value || "";
        const rts = rt.split(/\s*,\s*/).filter(Boolean), hits = (p?.rules || []).filter(r => r.species === sp && (r.route === "" || rts.includes(r.route)));
        const rule = !hits.length ? null : hits.reduce((a, r) => ({...a, milk_h: a.milk_h == null || r.milk_h == null ? a.milk_h ?? r.milk_h : Math.max(a.milk_h, r.milk_h), meat_h: a.meat_h == null || r.meat_h == null ? a.meat_h ?? r.meat_h : Math.max(a.meat_h, r.meat_h)}));
        info.innerHTML = !p ? T("Stok dışı ürün: arınma süresini ve kaynağını aşağıya yazın; boş bırakılırsa süre bilinmiyor sayılır ve kısıt doğrulanana kadar sürer.")
          : rule ? `${T("Kayıtlı arınma")}: ${T("süt")} ${rule.milk_h ?? "?"} ${T("saat")} · ${T("et")} ${rule.meat_h ?? "?"} ${T("saat")} <small>(${esc(rule.source)})</small>`
          : `<span class="lv-warn">${T("Bu ürün ve tür için arınma kuralı yok. Süreyi kaynağıyla yazın veya Ayarlar'dan kural ekleyin; boş bırakılırsa kısıt doğrulanana kadar sürer.")}</span>`;
      }
    };
    sel.onchange = paint; f.querySelector("[name=route]")?.addEventListener("change", paint); paint();
    // Barkod / ilaç karekodu: USB-Bluetooth okuyucu (kutuya okut + Enter) veya telefon-tablet kamerası ürünü seçer.
    if (!f.querySelector("[data-lv-scan]")) {
      const row = document.createElement("div");
      row.className = "lv-scan"; row.dataset.lvScan = "1";
      row.innerHTML = `<input type="text" autocomplete="off" enterkeyhint="done" placeholder="${esc(T("Barkod veya karekod okutun"))}" aria-label="${esc(T("Barkodla ürün seç"))}"><button type="button" class="button small">${esc(T("Kamerayla okut"))}</button><small role="status"></small>`;
      (sel.closest("label") || sel).before(row);
      const [inp, cam, msg] = row.children;
      const pick = async code => {
        const m = await import("./barcode-scan.js?v=4"), p = m.findProduct(list, code);
        m.feedback(!!p);
        if (!p) { msg.textContent = `${T("Tanımsız barkod")}: ${m.plainCode(code)}`; return {ok: false, text: msg.textContent}; }
        sel.value = p.id; paint(); sel.dispatchEvent(new Event("change", {bubbles: true}));
        msg.textContent = `${p.name} ${T("seçildi")}`; return {ok: true, text: p.name};
      };
      inp.addEventListener("keydown", e => { if (e.key !== "Enter") return; e.preventDefault(); const c = inp.value.trim(); inp.value = ""; if (c) pick(c); });
      cam.onclick = () => import("./barcode-scan.js?v=4").then(m => m.openCamera({title: T("Ürünü barkodla seç"), tr: T, continuous: false, onCode: pick})).catch(e => toast(e.message));
    }
  }
  /* ---------------- Bakanlık ilaç kataloğu ---------------- */
  // 1.751 ruhsatlı veteriner ilacı (Bakanlık listesi) ve Ürün Özellikleri Özeti'nden okunan yol, doz, arınma ve uyarılar.
  // Otomatik okunan sayılar yalnız öneridir: özgün prospektüs metni yanında gösterilir, arınma süresi hekim onayıyla kaydedilir.
  const drugCache = new Map();
  const drugGet = async id => { if (!drugCache.has(id)) drugCache.set(id, get({view: "drug", id}).then(r => r.drug).catch(e => { drugCache.delete(id); throw e; })); return drugCache.get(id); };
  const spNames = list => (list || []).filter(x => x !== "diger").map(x => T(SP_NAME[x] || x)).join(", ");
  const drugField = (label = "Bakanlık ilaç kataloğundan seç") => ["html", "", "html", {html: `<div class="lv-drug" data-drug>
      <label class="lv-f wide"><span>${T(label)}</span><input type="search" data-drug-q autocomplete="off" placeholder="${T("İlaç adı, etken madde veya ATCvet (örn. oksitetrasiklin)")}" aria-autocomplete="list"></label>
      <input type="hidden" name="catalog"><div class="lv-drug-res" data-drug-res hidden role="listbox"></div><div data-drug-card></div></div>`}];
  const routeField = (label = "Uygulama yolu") => ["html", "", "html", {html: `<fieldset class="lv-routes" data-routes><legend>${T(label)} <small>${T("(uygulananların hepsini işaretleyin)")}</small></legend>
      <div class="lv-route-list" data-route-list></div><button type="button" class="lv-link" data-route-more>${T("Diğer yollar")}</button><input type="hidden" name="route"></fieldset>`}];
  /** Yol seçimi: önce ilacın prospektüsteki yolları, istenirse tüm yollar. Seçilenler "IM, SC" olarak gizli alana yazılır. */
  function wireRoutes(f, list = [], selected = []) {
    const box = f.querySelector("[data-routes]"); if (!box) return;
    const hid = box.querySelector("[name=route]"), wrap = box.querySelector("[data-route-list]"), more = box.querySelector("[data-route-more]");
    const sel = new Set(selected.length ? selected : hid.value ? hid.value.split(/\s*,\s*/) : (list.length === 1 ? list : []));
    let all = !list.length;
    const paint = () => {
      const show = all ? ROUTES : [...new Set([...list, ...sel])];
      wrap.innerHTML = show.map(r => `<label class="lv-route ${list.includes(r) ? "rec" : ""}"><input type="checkbox" value="${esc(r)}" ${sel.has(r) ? "checked" : ""}><span>${T(ROUTE_LABEL[r] || r)}</span></label>`).join("")
        + (list.length ? `<small class="lv-muted">${T("Prospektüste geçen yollar vurgulanmıştır.")}</small>` : "");
      more.hidden = all;
      wrap.querySelectorAll("input").forEach(c => c.onchange = () => { c.checked ? sel.add(c.value) : sel.delete(c.value); sync(); });
    };
    const sync = () => { hid.value = [...sel].join(", "); hid.dispatchEvent(new Event("change", {bubbles: true})); };
    more.onclick = () => { all = true; paint(); };
    paint(); sync();
    return {set: (l, s) => { list = l; all = !l.length; sel.clear(); (s?.length ? s : l.length === 1 ? l : []).forEach(x => sel.add(x)); paint(); sync(); }};
  }
  /** mg/mL konsantrasyon: tek etkenli üründe ilk etken; çok etkenlide yalnız doz satırındaki etkenle eşleşen. Birimler uyuşmazsa boş. */
  function concFor(d, dose) {
    const c = d.comp; if (!c || !c.items?.length) return null;
    const per = String(c.per || "").toLowerCase();
    let div = per === "ml" ? 1 : per === "100 ml" ? 100 : per === "l" || per === "litre" ? 1000 : null;
    if (div == null) return null;
    let it = c.items.length === 1 ? c.items[0] : null;
    if (!it && dose?.active) { const a = normTr(dose.active).split(" ")[0]; it = c.items.find(x => normTr(x.name).includes(a)) || null; }
    if (!it) return null;
    const amt = Number(String(it.amount).replace(/\.(?=\d{3}\b)/g, "").replace(",", "."));
    if (!Number.isFinite(amt)) return null;
    const unit = String(it.unit).toLowerCase(), du = String(dose?.unit || "mg").toLowerCase();
    let v = amt / div;
    if (unit === "g" && du === "mg") v *= 1000; else if (unit === "mg" && du === "µg") v *= 1000; else if (unit !== du && !(unit.startsWith("i") && du === "iu")) return null;
    return {value: v, unit: du, name: it.name};
  }
  const doseText = e => [e.mgkg ? `${fmtN(e.mgkg[0], 3)}${e.mgkg[1] !== e.mgkg[0] ? "–" + fmtN(e.mgkg[1], 3) : ""} ${esc(e.unit)}/kg` : "",
    e.mlkg ? `${fmtN(e.mlkg[0] * 100, 2)}${e.mlkg[1] !== e.mlkg[0] ? "–" + fmtN(e.mlkg[1] * 100, 2) : ""} mL / 100 kg` : "",
    e.perkg ? `${fmtN(e.perkg[0] * 100, 2)} ${esc(e.perkg[2])} / 100 kg` : "", e.fixed ? `${T("hayvan başına")} ${fmtN(e.fixed[0])}${e.fixed[1] !== e.fixed[0] ? "–" + fmtN(e.fixed[1]) : ""} ${esc(e.fixed[2])}` : ""].filter(Boolean).join(" · ");
  /** mg/kg dozu, ürünün mL başına miktarıyla mL'ye çevrilir: "= 3 mL / 100 kg". */
  const mlHint = (d, e) => { if (!e.mgkg || e.mlkg) return ""; const c = concFor(d, e); if (!c || !c.value) return ""; const a = e.mgkg[0] * 100 / c.value, b = e.mgkg[1] * 100 / c.value; return ` = ${fmtN(a, 2)}${b !== a ? "–" + fmtN(b, 2) : ""} mL / 100 kg`; };
  const SECTIONS = [["indication", "Kullanım alanı"], ["dosage", "Dozaj ve kullanım yolu (tam metin)"], ["contra", "Kontrendikasyonlar"], ["warnSpecies", "Hedef türe özel uyarılar"],
    ["warnUse", "Kullanıma ilişkin uyarılar ve önlemler"], ["adverse", "İstenmeyen etkiler"], ["pregnancy", "Gebelik ve laktasyon"], ["interaction", "Etkileşimler"],
    ["overdose", "Doz aşımı ve antidot"], ["withdrawal", "Kalıntı arınma süresi (tam metin)"], ["incompat", "Geçimsizlikler"], ["storage", "Saklama"], ["shelf", "Raf ömrü"], ["comp", "Bileşim (tam metin)"], ["license", "Pazarlama izni no"]];
  /** İlaç kartı: Bakanlık kaydındaki adıyla ürün, bileşim (mL başına), ambalaj, hedef tür, kg'a göre doz satırları, türe göre arınma ve bütün uyarılar. */
  function drugCard(d, sp) {
    const lic = !d.sp?.length || d.sp.includes(sp);
    const w = sp ? d.wd?.[sp] : null;
    const doses = (d.dose || []).filter(e => !sp || e.sp?.includes(sp));
    const doseList = doses.length ? doses : (d.dose || []);
    const comp = d.comp?.items?.length ? d.comp.items.map(x => `${esc(x.name)} <b>${esc(x.amount)} ${esc(x.unit)}</b>`).join(" · ") + (d.comp.per ? ` <small>/ ${esc(d.comp.per)}</small>` : "") : esc(d.actives || "—");
    const wdBox = !sp ? "" : `<div class="lv-drug-wd ${w?.foodBanned || w?.milkBanned ? "bad" : ""}"><b>${T("Arınma")} · ${T(SP_NAME[sp] || sp)}</b>
      ${w?.foodBanned ? `<p class="lv-bad">${T("Prospektüse göre gıda değeri olan (eti/sütü tüketilen) hayvanlarda kullanılmaz.")}</p>` : ""}
      ${w && (w.meat != null || w.milk != null) ? `<p>${T("Et")}: <b>${w.meat != null ? wdDays(w.meat) : T("okunamadı")}</b> · ${T("Süt")}: <b>${w.milk != null ? wdDays(w.milk) : w.milkBanned ? T("sağmalda kullanılmaz") : T("okunamadı")}</b></p>` : !w?.foodBanned && !w?.milkBanned ? `<p class="lv-warn">${T("Bu tür için süre otomatik okunamadı; aşağıdaki prospektüs metninden okuyup girin.")}</p>` : ""}
      ${w?.milkBanned && w?.milk == null ? `<p class="lv-bad">${T("Sütü insan tüketimine sunulan (sağmal) hayvanlarda kullanılmaz.")}</p>` : ""}
      ${w?.pregnantBanned ? `<p class="lv-warn">${T("Gebelikte kullanım kısıtı var; prospektüsü okuyun.")}</p>` : ""}
      ${w?.meatAll || w?.milkAll ? `<p class="lv-warn">${T("Prospektüste yola veya tedavi süresine göre farklı süreler var")}: ${[w.meatAll ? T("et") + " " + w.meatAll.map(wdDays).join(" / ") : "", w.milkAll ? T("süt") + " " + w.milkAll.map(wdDays).join(" / ") : ""].filter(Boolean).join("; ")}. ${T("Güvenli taraf için en uzunu önerildi.")}</p>` : ""}
      ${d.txt?.withdrawal ? `<blockquote>${esc(d.txt.withdrawal)}</blockquote>` : ""}</div>`;
    return `<section class="lv-drug-card">
      <header><div><b>${esc(d.name)}</b><small>${esc(d.form || "")}${d.holder ? " · " + esc(d.holder) : ""}</small></div>
        <a href="${esc(d.sourceUrl || "https://hbs.tarbil.gov.tr/Receipt/SearchProduct")}" target="_blank" rel="noopener">${T("Bakanlık kaydı")}</a></header>
      <div class="lv-drug-tags">${d.atc ? chip("ATCvet " + esc(d.atc)) : ""}${d.group ? chip(esc(d.group)) : ""}${d.spc ? chip(T("Prospektüs özeti var"), "ok") : chip(T("Prospektüs özeti Bakanlıkta yok"), "warn")}${sp ? (lic ? chip(T(SP_NAME[sp]) + " " + T("için ruhsatlı"), "ok") : chip(T(SP_NAME[sp]) + " " + T("için ruhsatlı değil"), "danger")) : ""}</div>
      <dl class="lv-drug-facts"><dt>${T("Etken madde")}</dt><dd>${comp}</dd>
        ${d.pack?.length ? `<dt>${T("Ambalaj")}</dt><dd>${d.pack.map(esc).join(" · ")}</dd>` : ""}
        <dt>${T("Hedef türler")}</dt><dd>${esc(d.speciesSite || spNames(d.sp) || "—")}</dd>
        <dt>${T("Uygulama yolu")}</dt><dd>${(d.routes || []).map(r => T(ROUTE_LABEL[r] || r)).join(", ") || esc(d.routesSite || "—")}</dd></dl>
      ${doseList.length ? `<div class="lv-drug-doses"><b>${T("Doz (canlı ağırlığa göre)")}</b>${!doses.length && sp ? `<small class="lv-warn">${T("Bu tür için ayrı doz satırı bulunamadı; tüm satırlar gösteriliyor.")}</small>` : ""}
        ${doseList.map((e, i) => `<div class="lv-drug-dose"><span><b>${doseText(e)}${mlHint(d, e)}</b> <small>${spNames(e.sp)}${e.active ? " · " + esc(e.active) : ""}</small><small class="lv-muted">${esc(e.text)}</small></span>${e.mgkg || e.mlkg ? `<button type="button" class="button small" data-dose-use="${i}" data-dose-all="${doses.length ? 0 : 1}">${T("Hesaba aktar")}</button>` : ""}</div>`).join("")}</div>`
        : d.spc ? `<p class="lv-warn">${T("Doz otomatik okunamadı; aşağıdaki 'Dozaj ve kullanım yolu' metnini kullanın.")}</p>` : ""}
      ${wdBox}
      ${d.txt ? `<div class="lv-drug-secs">${SECTIONS.filter(([k]) => d.txt[k] && !(k === "withdrawal" && sp)).map(([k, l]) => `<details ${k === "contra" ? "open" : ""}><summary>${T(l)}</summary><p>${esc(d.txt[k])}</p></details>`).join("")}</div>`
        : `<p class="lv-muted">${T("Bu ürünün prospektüs özeti Bakanlık sisteminde yayımlanmamış. Yol, doz ve arınma süresini ürün prospektüsünden girin.")}</p>`}
      <p class="lv-muted lv-small">${T("Kaynak: T.C. Tarım ve Orman Bakanlığı ruhsatlı veteriner ilaçları ve ürün özellikleri özeti. Değerler metinden otomatik okunmuştur; kullanmadan önce prospektüsle karşılaştırın.")}</p></section>`;
  }
  /**
   * Katalog seçici. onPick(drug) seçimde çağrılır. Seçimde: ürün adı Bakanlık kaydındaki hâliyle yazılır, yollar işaretlenir,
   * stokta aynı adlı ürün varsa o seçilir, doz hesabına konsantrasyon aktarılır; arınma alanları varsa önerilen süreyle dolar.
   */
  function wireDrug(f, {species, onPick, initial} = {}) {
    const box = f.querySelector("[data-drug]"); if (!box) return;
    const q = box.querySelector("[data-drug-q]"), res = box.querySelector("[data-drug-res]"), cardEl = box.querySelector("[data-drug-card]"), hid = box.querySelector("[name=catalog]");
    const sp = () => species || f.querySelector("[name=species]")?.value || "";
    let timer = 0, seq = 0, list = [];
    const search = async () => {
      const my = ++seq, term = q.value.trim();
      if (term.length < 2) { res.hidden = true; return; }
      try {
        const r = await get({view: "drugs", q: term, species: sp(), limit: 25});
        if (my !== seq) return;
        list = r.drugs;
        res.innerHTML = list.length ? list.map((d, i) => `<button type="button" role="option" data-i="${i}" class="${d.forSpecies ? "" : "off"}"><b>${esc(d.name)}</b><span>${esc(d.form)} · ${esc(d.actives || "—")}</span>
          <small>${esc(d.holder)}${d.forSpecies ? "" : " · " + T("bu tür için ruhsatlı değil")}${d.spc ? "" : " · " + T("prospektüs özeti yok")}${d.wd && (d.wd.meat != null || d.wd.milk != null) ? ` · ${T("et")} ${d.wd.meat != null ? wdDays(d.wd.meat) : "?"} / ${T("süt")} ${d.wd.milk != null ? wdDays(d.wd.milk) : d.wd.milkBanned ? T("kullanılmaz") : "?"}` : ""}</small></button>`).join("")
          : `<p class="lv-muted">${T("Katalogda bulunamadı. Adı elle yazabilirsiniz.")}</p>`;
        res.hidden = false;
        res.querySelectorAll("[data-i]").forEach(b => b.onclick = () => pick(list[+b.dataset.i].id));
      } catch (e) { res.innerHTML = `<p class="lv-bad">${esc(e.message)}</p>`; res.hidden = false; }
    };
    q.oninput = () => { clearTimeout(timer); timer = setTimeout(search, 220); };
    q.onkeydown = e => { if (e.key === "Enter") { e.preventDefault(); if (list[0] && !res.hidden) pick(list[0].id); } if (e.key === "Escape") res.hidden = true; };
    async function pick(id) {
      res.hidden = true;
      cardEl.innerHTML = `<p class="lv-muted">${T("Yükleniyor…")}</p>`;
      try {
        const d = await drugGet(id);
        hid.value = d.id; q.value = d.name;
        const nm = f.querySelector("[name=productName]"); if (nm) nm.value = d.name;
        cardEl.innerHTML = drugCard(d, sp());
        f._routes?.set(d.routes || []);
        // Stokta aynı ilaç varsa seç (ad eşleşmesi)
        const ps = f.querySelector("[name=product]");
        if (ps && !ps.value) { const n = normTr(d.name), o = [...ps.options].find(o => o.value && (normTr(o.textContent).startsWith(n) || n.startsWith(normTr(o.textContent.split(" · ")[0])))); if (o) { ps.value = o.value; ps.dispatchEvent(new Event("change")); if (nm) nm.value = d.name; } }
        cardEl.querySelectorAll("[data-dose-use]").forEach(b => b.onclick = () => {
          const pool = b.dataset.doseAll === "1" ? d.dose : d.dose.filter(e => !sp() || e.sp?.includes(sp()));
          useDose(f, d, pool[+b.dataset.doseUse]);
        });
        const first = (d.dose || []).find(e => (!sp() || e.sp?.includes(sp())) && (e.mgkg || e.mlkg));
        if (first) useDose(f, d, first, true);
        onPick?.(d);
      } catch (e) { cardEl.innerHTML = `<p class="lv-bad">${esc(e.message)}</p>`; }
    }
    if (initial) pick(initial);
    return {pick, clear: () => { hid.value = ""; cardEl.innerHTML = ""; }};
  }
  function useDose(f, d, e, soft = false) {
    const set = (sel, v) => { const i = f.querySelector(sel); if (i && (!soft || !i.value)) { i.value = v == null ? "" : String(+(+v).toFixed(4)).replace(".", ","); } };
    const c = concFor(d, e);
    set("[data-d-mgkg]", e.mgkg ? e.mgkg[0] : "");
    set("[data-d-mlkg]", e.mlkg ? e.mlkg[0] : "");
    set("[data-d-conc]", c ? c.value : "");
    const u = f.querySelector("[data-d-unit]"); if (u) u.textContent = e.unit && e.unit !== "mg" ? e.unit : "mg";
    const note = f.querySelector("[data-d-src]"); if (note) note.textContent = `${T("Kaynak")}: ${d.name} · ${doseText(e).replace(/<[^>]+>/g, "")}${c ? ` · ${T("konsantrasyon")} ${fmtN(c.value, 3)} ${c.unit}/mL (${c.name})` : e.mgkg && !e.mlkg ? " · " + T("konsantrasyonu prospektüsten girin") : ""}`;
    f.querySelector("[data-d-kg]")?.dispatchEvent(new Event("input"));
  }

  /** Katalog seçilince: stokta kural yoksa arınmayı prospektüsten öner (en uzun değer), hekim onayı iste; sağmal/gebe/ruhsat uyarılarını göster. */
  function catalogWd(f, d, a) {
    const w = (d.wd || {})[a.species] || {}, conf = f.querySelector("[data-wd-confirm]"), flag = f.querySelector("[data-drug-flag]");
    const ps = f.querySelector("[name=product]"), hasRule = /Kayıtlı arınma/.test(f.querySelector("[data-wd-info]")?.textContent || "") && ps?.value;
    const mh = f.querySelector("[name=milkH]"), eh = f.querySelector("[name=meatH]"), src = f.querySelector("[name=wdSource]");
    if (!hasRule && (w.milk != null || w.meat != null)) {
      if (mh) mh.value = w.milk ?? ""; if (eh) eh.value = w.meat ?? "";
      if (src) src.value = `Bakanlık ÜÖÖ 4.11 · ${d.name}`.slice(0, 300);
      if (conf) { conf.hidden = false; conf.querySelector("input").checked = false; }
    } else if (conf) conf.hidden = true;
    const msgs = [];
    if ((d.sp || []).length && !(d.sp || []).includes(a.species)) msgs.push(T("Bu ilaç bu tür için ruhsatlı değil."));
    if (w.milkBanned && a.sex === "D") msgs.push(T("Prospektüse göre sütü insan tüketimine sunulan hayvanlarda kullanılmaz (hayvan sağmalsa)."));
    if (w.pregnantBanned && a.sex === "D") msgs.push(T("Prospektüse göre gebe hayvanlarda kullanılmaz (hayvan gebeyse)."));
    if (w.foodBanned) msgs.push(T("Prospektüse göre gıda değeri olan hayvanlarda kullanılmaz."));
    if (flag) { flag.hidden = !msgs.length; flag.textContent = msgs.length ? msgs.join(" ") + " " + T("Kullanılacaksa hekim gerekçesi yazın.") : ""; }
  }
  function adminForm(card, {plan = null, caseId = ""} = {}) {
    const a = card.animal;
    ask(plan ? `${T("Planlanan doz")} · ${plan.product}` : T("Fiili uygulama kaydı"), [
      ["at", "Uygulama zamanı", "datetime-local", {value: nowLocal(), required: true, max: nowLocal()}],
      ...(plan ? [] : [["product", "Ürün (stoktan)", "select", {items: []}], ["productName", "Ürün adı", "text", {required: true}],
        drugField(), routeField(), ["dose", "Doz", "text", {placeholder: "örn. 20 mg/kg"}]]),
      ["lot", "Parti (SKT'ye göre ilk çıkacak seçili)", "select", {items: []}], ["qty", "Stoktan düşülecek miktar", "number", {value: plan ? plan.qty ?? 1 : 1, min: 0, step: "1"}],
      ["site", "Uygulama yeri", "text", {placeholder: T("örn. sol boyun, sağ arka lob")}],
      ["html", "", "html", {html: `<p class="lv-info" data-wd-info></p>`}],
      ["milkH", "Süt arınması (saat) – kural yoksa", "number", {min: 0, step: "1"}], ["meatH", "Et arınması (saat) – kural yoksa", "number", {min: 0, step: "1"}],
      ["wdSource", "Arınma bilgisinin kaynağı", "text", {placeholder: T("prospektüs, onaylı ürün bilgisi"), wide: true}],
      ["html", "", "html", {html: `<label class="lv-check wide" data-wd-confirm hidden><input type="checkbox" name="wdConfirmed"><span>${T("Prospektüs metnini okudum; arınma sürelerini bu hayvan için doğruladım.")}</span></label><p class="lv-warn" data-drug-flag hidden></p>`}],
      ["override", "Uygun görünmeyen durum için hekim gerekçesi", "text", {wide: true}],
      ["html", "", "html", {html: doseHelper(card.lastWeight)}],
      ["skipped", "Bu doz uygulanmadı / ertelendi", "check", {wide: true}], ["skipReason", "Atlama / erteleme gerekçesi", "text", {wide: true}]],
      d => {
        const b = {op: "admin.record", animal: a.id, at: when(d.at), lot: d.lot, qty: Number(d.qty || 0), site: d.site, milkH: d.milkH, meatH: d.meatH, wdSource: d.wdSource, wdConfirmed: !!d.wdConfirmed, override: d.override, skipped: d.skipped, skipReason: d.skipReason};
        if (plan) b.plan = plan.plan; else Object.assign(b, {product: d.product, productName: d.productName, route: d.route, dose: d.dose, case: caseId, catalog: d.catalog});
        if (!plan && !d.skipped && !b.route) throw new Error(T("En az bir uygulama yolu işaretleyin."));
        if (/^Bakanlık ÜÖÖ/.test(d.wdSource || "") && !d.wdConfirmed && !d.skipped) throw new Error(T("Kataloktan gelen arınma sürelerini doğruladığınızı işaretleyin."));
        return post(b, {queue: true}).then(r => { productsCache = null; if (r.review) toast(T("Olası mükerrer uygulama: inceleme listesine eklendi.")); return r; });
      }, {label: "Uygulandı olarak kaydet", after: f => {
        wireDose(f);
        if (!plan) f._routes = wireRoutes(f);
        const pl0 = plan ? card.plans.find(x => x.id === plan.plan) : null;
        if (!plan || pl0?.catalog_id) {
          if (plan) f.insertAdjacentHTML("afterbegin", `<div class="lv-f wide">${drugField("Bakanlık ürün bilgisi")[3].html}</div>`);
          wireDrug(f, {species: a.species, initial: pl0?.catalog_id || "", onPick: d => catalogWd(f, d, a)});
          if (plan) f.querySelector("[data-drug-q]").readOnly = true;
        }
        if (plan) { const pl = card.plans.find(x => x.id === plan.plan); f.insertAdjacentHTML("afterbegin", `<input type="hidden" name="product" value="${esc(pl?.product_id || "")}"><input type="hidden" name="productName" value="${esc(pl?.product_name || "")}"><input type="hidden" name="route" value="${esc(pl?.route || "")}">`); }
        productPicker(f, {species: a.species, route: plan ? card.plans.find(x => x.id === plan.plan)?.route : undefined}).then(() => { if (plan) { const pl = card.plans.find(x => x.id === plan.plan); const s = f.querySelector("[name=product]"); s.value = pl?.product_id || ""; s.dispatchEvent(new Event("change")); } });
      }});
  }

  /* ---------------- olay formları ---------------- */
  function eventForm(card, kind, onDone) {
    const a = card.animal, base = [["at", "Tarih ve saat", "datetime-local", {value: nowLocal(), required: true, max: nowLocal()}]];
    const F = {
      heat: [["source", "Kaynak", "select", {items: [["gozlem", T("Gözlem")], ["sensor", T("Sensör")], ["pedometre", T("Pedometre")]]}], ["signs", "Belirtiler", "text", {wide: true}]],
      insemination: [["method", "Yöntem", "select", {items: [["suni", T("Suni tohumlama")], ["dogal", T("Doğal aşım")], ["et", T("Embriyo transferi")]]}], ["bull", "Boğa / koç / teke veya sperma", "text", {required: true}],
        ["straw", "Payet / sperma partisi", "text"], ["tech", "Uygulayan", "text"], ["protocol", "Senkronizasyon protokolü", "text"]],
      pregcheck: [["result", "Sonuç", "select", {items: [["gebe", T("Gebe")], ["bos", T("Boş")], ["supheli", T("Şüpheli – tekrar bakılacak")]], required: true}],
        ["method", "Yöntem", "select", {items: [["rektal", T("Rektal palpasyon")], ["ultrason", T("Ultrason")], ["kan", T("Kan testi")], ["sut", T("Süt testi")]]}],
        ["days", "Gebelik günü", "number", {min: 0, max: 320}], ["conception", "Tahmini döllenme tarihi", "date", {max: today()}], ["fetuses", "Fetüs sayısı", "number", {min: 0, max: 6}]],
      calving: [["ease", "Doğum güçlüğü (1 kolay – 5 sezaryen)", "select", {items: [1, 2, 3, 4, 5].map(n => [n, String(n)])}], ["count", "Yavru sayısı", "select", {items: [1, 2, 3, 4].map(n => [n, String(n)])}],
        ["html", "", "html", {html: `<div data-calves class="lv-calves"></div>`}], ["retained", "Son atılmadı (retensiyo)", "check"], ["notes", "Notlar", "textarea"]],
      abort: [["confirmed", "Abort doğrulandı (değilse şüpheli kaydedilir)", "check", {wide: true}], ["fetusDays", "Fetüs yaşı (gün)", "number"], ["sample", "Numune alındı", "check"], ["notes", "Notlar", "textarea"]],
      dryoff: [["product", "Kuruya çıkış ürünü", "text"], ["selective", "Seçici kuruya çıkış", "check"], ["notes", "Notlar", "textarea"]],
      milk: [["liters", "Süt (litre)", "number", {required: true, step: "0.1", min: 0}], ["session", "Sağım", "select", {items: [["gun", T("Günlük toplam")], ["sabah", T("Sabah")], ["oglen", T("Öğlen")], ["aksam", T("Akşam")]]}],
        ["source", "Veri kaynağı", "select", {items: [["manuel", T("Elle")], ["cihaz", T("Cihaz")], ["tahmini", T("Tahmini")]]}], ["discard", "İmha / ayrı sağıldı (tanka gitmedi)", "check", {value: card.withdrawal.milk.active, wide: true}],
        ["fat", "Yağ %", "number", {step: "0.01"}], ["protein", "Protein %", "number", {step: "0.01"}], ["scc", "Somatik hücre (/mL)", "number"], ["cond", "İletkenlik", "number", {step: "0.1"}]],
      weight: [["kg", "Canlı ağırlık (kg)", "number", {required: true, step: "0.1", min: 0.5}], ["source", "Yöntem", "select", {items: [["tarti", T("Kantar")], ["serit", T("Şerit metre")], ["tahmini", T("Göz kararı tahmin")]]}],
        ["scale", "Kantar / cihaz", "text"], ["condition", "Tartım koşulu (aç/tok, sağım öncesi)", "text"]],
      mastitis: [["html", "", "html", {html: `<div class="lv-udder">${Object.entries(QUARTERS).map(([k, l]) => `<fieldset><legend>${T(l)}</legend>
          <label>CMT<select name="q_${k}_cmt"><option value="">—</option>${["N", "T", "1", "2", "3"].map(x => `<option>${x}</option>`).join("")}</select></label>
          <label>${T("Süt görünümü")}<select name="q_${k}_milk"><option value="">—</option>${[["normal", "Normal"], ["pihti", "Pıhtılı"], ["sulu", "Sulu"], ["kanli", "Kanlı"], ["irin", "İrinli"]].map(([v, l]) => `<option value="${v}">${T(l)}</option>`).join("")}</select></label>
          <label>${T("Klinik derece")}<select name="q_${k}_grade"><option value="">—</option><option value="1">1 ${T("hafif")}</option><option value="2">2 ${T("orta")}</option><option value="3">3 ${T("ağır")}</option></select></label>
          <label class="lv-check"><input type="checkbox" name="q_${k}_blind"><span>${T("Kör meme")}</span></label></fieldset>`).join("")}</div>`}],
        ["scc", "Somatik hücre (/mL)", "number"], ["culture", "Kültür / antibiyogram notu", "text"], ["notes", "Notlar", "textarea"]],
      hoof: [["score", "Lokomosyon skoru (1–5)", "select", {items: [["", "—"], ...[1, 2, 3, 4, 5].map(n => [n, String(n)])]}],
        ["html", "", "html", {html: `<div class="lv-udder">${Object.entries(QUARTERS).map(([k, l]) => `<fieldset><legend>${T(l)}</legend>
          <label>${T("Tırnak")}<select name="h_${k}_claw"><option value="">—</option><option value="ic">${T("İç")}</option><option value="dis">${T("Dış")}</option><option value="ikisi">${T("İkisi")}</option></select></label>
          <label>${T("Lezyon")}<input name="h_${k}_lesion" list="lv-lesions"></label><label>${T("Bölge")}<input name="h_${k}_zone" maxlength="20"></label>
          <label>${T("Uygulama")}<input name="h_${k}_treatment"></label><div class="lv-checks"><label class="lv-check"><input type="checkbox" name="h_${k}_block"><span>${T("Blok")}</span></label>
          <label class="lv-check"><input type="checkbox" name="h_${k}_bandage"><span>${T("Bandaj")}</span></label></div></fieldset>`).join("")}</div>
          <datalist id="lv-lesions">${["Taban ülseri", "Beyaz çizgi hastalığı", "Dijital dermatit", "İnterdijital flegmon", "Sole hemorajisi", "Tırnak çatlağı", "Topuk erozyonu"].map(x => `<option>${T(x)}</option>`).join("")}</datalist>`}],
        ["trimmer", "Tırnak bakımı yapan", "text"], ["recheck", "Kontrol tarihi", "date"]],
      bcs: [["score", "BCS (1–5)", "number", {required: true, step: "0.25", min: 1, max: 5}]],
      colostrum: [["liters", "Kolostrum (litre)", "number", {step: "0.1"}], ["hours", "Doğumdan sonra kaçıncı saat", "number", {step: "0.5"}], ["brix", "Brix %", "number", {step: "0.1"}],
        ["method", "Veriliş şekli", "text"], ["serumTp", "Serum total protein (g/dL, 24 saat–7 gün)", "number", {step: "0.1", min: 2, max: 12}], ["navel", "Göbek bakımı yapıldı", "check"]],
      fresh: [["temp", "Ateş (°C)", "number", {step: "0.1", min: 35, max: 43}], ["bhb", "Kan BHB (mmol/L)", "number", {step: "0.1", min: 0, max: 10, hint: T("≥1,2 subklinik, ≥3,0 klinik ketozis")}],
        ["appetite", "İştah", "select", {items: [["normal", T("Normal")], ["azalmis", T("Azalmış")], ["yok", T("Yok")]]}], ["discharge", "Vajinal akıntı skoru (0–3)", "select", {items: [0, 1, 2, 3].map(n => [n, String(n)])}],
        ["rumen", "Rumen dolgunluğu (1–5)", "number", {step: "1", min: 1, max: 5}], ["bcs", "BCS (1–5)", "number", {step: "0.25", min: 1, max: 5}],
        ["milkFever", "Süt humması", "check"], ["rp", "Son atılmadı", "check"], ["da", "Abomazum deplasmanı", "check"], ["ketosis", "Ketozis (idrar / süt testi)", "check"], ["notes", "Notlar", "textarea"]],
      famacha: [["score", "FAMACHA skoru (1 kırmızı – 5 beyaz)", "select", {required: true, items: [1, 2, 3, 4, 5].map(n => [n, String(n)])}], ["dag", "Arka bölge kirlilik (0–5)", "number", {step: "1", min: 0, max: 5}], ["treated", "Paraziter ilaç verildi", "check"]],
      fec: [["epg", "Gram dışkıda yumurta (EPG)", "number", {required: true, min: 0, step: "1"}], ["stage", "Zaman", "select", {items: [["pre", T("İlaç öncesi")], ["post", T("İlaç sonrası (10–14 gün)")]]}],
        ["group", "Test grubu", "text", {placeholder: T("Örn. Toklu-1")}], ["product", "Antiparaziter ürün", "text"], ["parasite", "Parazit türü", "text"]],
      shearing: [["kg", "Yapağı ağırlığı (kg)", "number", {step: "0.1", min: 0, max: 30}], ["notes", "Notlar", "textarea"]],
      ram: [["ram", "Koç / teke", "text", {required: true}], ["until", "Katım bitişi", "date"], ["group", "Katım grubu", "text"]],
      weaning: [["kg", "Sütten kesim ağırlığı (kg)", "number", {step: "0.1"}], ["notes", "Notlar", "textarea"]],
      vaccine: [["product", "Aşı", "text", {required: true}], ["notes", "Not (stoktan düşmek için Uygulama kaydını kullanın)", "textarea"]],
      note: [["text", "Not", "textarea", {required: true}]],
      sync_in: [["aygit", "Aygıt", "select", {items: Object.entries(DEVICES).map(([k, l]) => [k, T(l)]), value: ["sigir", "manda"].includes(a.species) ? "cidr" : "sunger"}],
        ["days", "Kalış süresi (gün)", "number", {min: 5, max: 21, value: card.syncDays || "", hint: T("Boş bırakılırsa Ayarlar'daki tür süresi kullanılır.")}], ["product", "Ürün", "text"], ["lot", "Parti / seri", "text"],
        ["ecg", "Çıkarırken eCG (PMSG) planlandı", "check", {wide: true}], ["notes", "Notlar", "textarea"]],
      sync_out: [["outcome", "Sonuç", "select", {items: [["cikarildi", T("Çıkarıldı")], ["dustu", T("Düşmüş / kayıp bulundu")]]}], ["ecgIu", "eCG (PMSG) dozu (IU)", "number", {min: 0, max: 2000}],
        ["discharge", "Akıntı", "select", {items: [["", "—"], ["temiz", T("Temiz")], ["bulanik", T("Bulanık")], ["irinli", T("İrinli")]]}], ["notes", "Notlar", "textarea"]],
    }[kind];
    ask(`${T(KINDS[kind])} · ${a.tag || a.name || ""}`, [...base, ...F], d => {
      const b = {op: "event.add", animal: a.id, kind, at: when(d.at)};
      for (const [k, v] of Object.entries(d)) if (!/^(q|h)_/.test(k) && k !== "at" && k !== "html" && k !== "count") b[k] = v;
      if (kind === "mastitis") { b.quarters = {}; for (const k of Object.keys(QUARTERS)) b.quarters[k] = {cmt: d[`q_${k}_cmt`], milk: d[`q_${k}_milk`], grade: d[`q_${k}_grade`], blind: d[`q_${k}_blind`]}; }
      if (kind === "hoof") { b.feet = {}; for (const k of Object.keys(QUARTERS)) if (d[`h_${k}_lesion`] || d[`h_${k}_claw`] || d[`h_${k}_treatment`]) b.feet[k] = {claw: d[`h_${k}_claw`], lesion: d[`h_${k}_lesion`], zone: d[`h_${k}_zone`], treatment: d[`h_${k}_treatment`], block: d[`h_${k}_block`], bandage: d[`h_${k}_bandage`]}; }
      if (kind === "calving") { b.calves = []; for (let i = 0; i < Number(d.count || 1); i++) b.calves.push({sex: d[`c${i}_sex`], alive: d[`c${i}_alive`] !== false, tag: d[`c${i}_tag`], weight: d[`c${i}_weight`], name: d[`c${i}_name`]});
        for (const k of Object.keys(b)) if (/^c\d_/.test(k)) delete b[k]; }
      return post(b, {queue: kind !== "calving"}).then(async r => { await onDone?.(r); return r; });
    }, {after: f => {
      if (kind === "hoof") { const sel = f.querySelector("[name=score]"); import("./gait-scorer.js?v=1").then(m => m.attachGaitButton(sel, {animal: a.tag || a.name || ""})).catch(() => {}); return; }
      if (kind !== "calving") return;
      const box = f.querySelector("[data-calves]"), cnt = f.querySelector("[name=count]");
      const paint = () => { box.innerHTML = Array.from({length: Number(cnt.value)}, (_, i) => `<fieldset><legend>${T("Yavru")} ${i + 1}</legend>
        <label>${T("Cinsiyet")}<select name="c${i}_sex"><option value="D">${T("Dişi")}</option><option value="E">${T("Erkek")}</option></select></label>
        <label class="lv-check"><input type="checkbox" name="c${i}_alive" checked><span>${T("Canlı")}</span></label>
        <label>${T("Küpe (sonra da takılabilir)")}<input name="c${i}_tag"></label><label>${T("Doğum ağırlığı (kg)")}<input name="c${i}_weight" inputmode="decimal"></label></fieldset>`).join(""); };
      cnt.onchange = paint; paint();
    }});
  }

  /* ---------------- görünümler ---------------- */
  async function viewSummary() {
    const s = await get({view: "summary"});
    const sp = Object.fromEntries((s.animals || []).map(x => [x.species, +x.n]));
    const total = Object.values(sp).reduce((a, b) => a + b, 0);
    const late = s.doses.filter(d => d.late).length;
    body.innerHTML = `
      ${s.alerts.length ? `<div class="lv-alerts">${s.alerts.map(a => `<div class="lv-alert ${a.level}"><b>${icon(a.level === "danger" || a.level === "warn" ? "alert" : "info", 16)}</b><span>${esc(a.text)}<small>${T("Kaynak")}: ${esc(a.source)}</small></span></div>`).join("")}</div>` : ""}
      <div class="lv-kpis">
        ${[["barn", "İşletme", s.farms, "", "", "#buyukbas/isletmeler"],
          ["herd", "Aktif hayvan", total, "", Object.entries(SPECIES).map(([k, l]) => sp[k] ? `${T(l)} ${sp[k]}` : "").filter(Boolean).join(" · ") || "—", "#buyukbas/hayvanlar"],
          ["case", "Açık vaka", s.openCases.length, "", "", ""],
          ["drop", "Arınmadaki hayvan", s.withdrawals.length, s.withdrawals.length ? "warn" : "", "", ""],
          ["clock", "Bugünkü / geciken doz", s.doses.length, late ? "danger" : "", late ? `${late} ${T("gecikti")}` : "", "#buyukbas/toplu"],
          ["flask", "Bekleyen laboratuvar", s.labs.length, "", "", "#buyukbas/lab"]].map(([ic, l, n, lv, sub, href], i) =>
          `<${href ? `a href="${href}"` : "div"} class="lv-kpi k${i} ${lv}" style="--i:${i}"><i class="lv-kpi-ic">${icon(ic, 20)}</i><span>${T(l)}</span><b data-count="${+n || 0}">${+n || 0}</b>${sub ? `<small>${sub}</small>` : ""}</${href ? "a" : "div"}>`).join("")}
      </div>
      ${!s.farms ? `<div class="lv-empty"><b>${T("Henüz işletme yok")}</b><p>${T("İlk işletmeyi ekleyin, ardından hayvanları küpe numarasıyla kaydedin.")}</p>${canWrite ? `<button type="button" class="button primary" data-new-farm>${T("İşletme ekle")}</button>` : ""}</div>` : ""}
      <div class="lv-cols">
        ${card("Bugünkü saha ziyaretleri", s.visits.length ? `<div class="lv-list">${s.visits.map(v => `<a class="lv-row" href="#buyukbas/isletme/${esc(v.farm_id)}"><b>${esc(v.tm || "—")}</b><span>${esc(v.farm)}</span><span class="lv-muted">${esc(v.purpose)}</span>${chip(T({planli: "Planlı", yolda: "Yolda", tamam: "Tamamlandı", iptal: "İptal"}[v.status] || v.status))}</a>`).join("")}</div>` : empty("Bugün planlı ziyaret yok."), `<a class="lv-link" href="#buyukbas/ziyaret">${T("Tümü")}</a>`)}
        ${card("Zamanı gelen dozlar", s.doses.length ? `<div class="lv-list">${s.doses.map(d => `<div class="lv-row ${d.late ? "late" : ""}"><a href="#buyukbas/hayvan/${esc(d.animal)}"><b>${esc(d.tag || d.name || "—")}</b></a><span>${esc(d.product)} · ${esc(d.dose)} <small>(${d.n}/${d.of})</small></span><span>${fmtDT(d.at)}</span>${canWrite ? `<button type="button" class="button small" data-dose="${esc(d.animal)}|${esc(d.plan)}">${T("Uygula")}</button>` : ""}</div>`).join("")}</div>` : empty("Zamanı gelen doz yok."))}
      </div>
      ${card("Süt ve et arınmasındaki hayvanlar", s.withdrawals.length ? `<div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Küpe")}</th><th>${T("İşletme")}</th><th>${T("Süt")}</th><th>${T("Et")}</th></tr></thead><tbody>${s.withdrawals.map(w => `<tr><td><a href="#buyukbas/hayvan/${esc(w.id)}">${esc(w.tag || w.name || "—")}</a></td><td>${esc(w.farm)}</td>
        <td>${w.wd.milk.active ? chip(wdText(w.wd.milk), w.wd.milk.until ? "warn" : "danger") : chip(T("serbest"), "ok")}</td><td>${w.wd.meat.active ? chip(wdText(w.wd.meat), w.wd.meat.until ? "warn" : "danger") : chip(T("serbest"), "ok")}</td></tr>`).join("")}</tbody></table></div>` : empty("Arınmada hayvan yok."))}
      <div class="lv-cols">
        ${card("Açık vakalar", s.openCases.length ? `<div class="lv-list">${s.openCases.slice(0, 20).map(c => `<a class="lv-row" href="#buyukbas/hayvan/${esc(c.animal_id)}"><b>${esc(c.tag || c.name || "—")}</b><span>${esc(c.dx_final || c.dx_pre || c.complaint)}</span><span class="lv-muted">${esc(c.farm)} · ${fmtDT(c.opened)}</span>${c.triage === "acil" ? chip(T("Acil"), "danger") : c.status === "kontrol" ? chip(T("Kontrol bekliyor"), "warn") : ""}</a>`).join("")}</div>` : empty("Açık vaka yok."))}
        ${card("Laboratuvar bekleyen / karantina", s.labs.length ? `<div class="lv-list">${s.labs.map(l => `<a class="lv-row" href="#buyukbas/hayvan/${esc(l.animal_id)}"><b>${esc(l.tag || "—")}</b><span>${esc(l.test)} · ${esc(l.sample)}</span><span>${fmtDT(l.taken)}</span>${chip(l.status === "karantina" ? T("Karantina") : T("Bekliyor"), l.status === "karantina" ? "danger" : "")}</a>`).join("")}</div>` : empty("Bekleyen sonuç yok."))}
      </div>
      <div class="lv-cols three">
        ${(s.sync || []).length ? card("Sünger / CIDR takibi", `<div class="lv-list">${s.sync.slice(0, 12).map(r => `<a class="lv-row ${r.syncLate ? "late" : ""}" href="#buyukbas/hayvan/${esc(r.id)}"><b>${esc(r.tag || r.name || "—")}</b><span>${r.syncDue ? `${T("çıkarma")} ${fmtD(r.syncDue)}` : `${T("Kızgınlık bekleniyor")} ${fmtDT(r.heatWindow?.from)}`}</span>${r.syncLate ? chip(T("gecikti"), "danger") : ""}</a>`).join("")}</div>`, `<a class="lv-link" href="#buyukbas/ureme">${T("Tümü")}</a>`) : ""}
        ${card("Doğumu yaklaşanlar (21 gün)", s.calvingSoon.length ? `<div class="lv-list">${s.calvingSoon.map(r => `<a class="lv-row" href="#buyukbas/hayvan/${esc(r.id)}"><b>${esc(r.tag || r.name || "—")}</b><span>${fmtD(r.expected)}</span><span class="lv-muted">${esc(r.farm)}</span></a>`).join("")}</div>` : empty("Yaklaşan doğum yok."))}
        ${card("Gebelik muayenesi zamanı", s.pregCheck.length ? `<div class="lv-list">${s.pregCheck.map(r => `<a class="lv-row" href="#buyukbas/hayvan/${esc(r.id)}"><b>${esc(r.tag || r.name || "—")}</b><span>${fmtD(r.pregCheckDue)}</span><span class="lv-muted">${esc(r.farm)}</span></a>`).join("")}</div>` : empty("Bekleyen gebelik muayenesi yok."))}
        ${card("Doğum sonrası kontrol (ilk 21 gün)", s.postpartum.length ? `<div class="lv-list">${s.postpartum.map(r => `<a class="lv-row" href="#buyukbas/hayvan/${esc(r.id)}"><b>${esc(r.tag || r.name || "—")}</b><span>${T("Laktasyon günü")} ${r.dim}</span><span class="lv-muted">${esc(r.farm)}</span></a>`).join("")}</div>` : empty("Doğum sonrası takipte hayvan yok."))}
      </div>
      ${s.reviews ? card("İnceleme bekleyen uygulamalar", `<p class="lv-pad">${s.reviews} ${T("olası mükerrer uygulama kontrol bekliyor.")} <a class="lv-link" href="#buyukbas/ayarlar">${T("İncele")}</a></p>`) : ""}
      <p class="lv-muted lv-foot">${T("Uyarılar kural tabanlıdır ve kaynağıyla gösterilir; tanı, doz ve arınma kararı hekimindir.")}</p>`;
    countUp(body);
    const ring = root.querySelector("[data-lv-ring]");
    // Halka yeri baştan ayrılır (görünmez bekler); veri gelince belirir, pano kaymaz. Hayvan yoksa yer bırakmaz.
    if (ring) ring.hidden = !total;
    if (ring && total) {
      const ok = Math.max(0, total - s.withdrawals.length), pc = Math.round(ok / total * 100);
      ring.classList.remove("lv-ring-wait"); ring.style.setProperty("--p", pc);
      ring.classList.toggle("warn", pc < 90);
      ring.querySelector("[data-lv-ring-pct]").textContent = `%${pc}`;
      ring.querySelector("[data-lv-ring-sub]").textContent = `${ok} / ${total}`;
    }
    body.querySelector("[data-new-farm]")?.addEventListener("click", () => farmForm());
    body.querySelectorAll("[data-dose]").forEach(b => b.onclick = async () => {
      const [aid, plan] = b.dataset.dose.split("|"); const c = await get({view: "animal", id: aid});
      const due = c.due.find(x => x.plan === plan && (x.state === "gecikti" || x.state === "bekliyor"));
      adminForm(c, {plan: {plan, product: due?.product || "", qty: c.plans.find(p => p.id === plan)?.qty_each}});
    });
  }

  async function viewAnimals() {
    const state = viewAnimals.state ||= {q: "", farm: "", species: "", group: "", status: "aktif", offset: 0};
    const fl = await farms();
    const d = await get({view: "animals", limit: 50, ...state});
    body.innerHTML = `<div class="lv-toolbar">
        <input type="search" data-f="q" value="${esc(state.q)}" placeholder="${T("Küpe, eski küpe, RFID veya ad")}" aria-label="${T("Hayvan ara")}">
        <select data-f="farm"><option value="">${T("Tüm işletmeler")}</option>${fl.map(f => `<option value="${esc(f.id)}" ${f.id === state.farm ? "selected" : ""}>${esc(f.name)}</option>`).join("")}</select>
        <select data-f="species"><option value="">${T("Tüm türler")}</option>${Object.entries(SPECIES).map(([k, l]) => `<option value="${k}" ${k === state.species ? "selected" : ""}>${T(l)}</option>`).join("")}</select>
        <select data-f="group"><option value="">${T("Tüm gruplar")}</option>${d.groups.map(g => `<option ${g === state.group ? "selected" : ""}>${esc(g)}</option>`).join("")}</select>
        <select data-f="status">${[["aktif", "Aktif"], ["satildi", "Satıldı"], ["oldu", "Öldü"], ["kesim", "Kesime gitti"], ["tum", "Tümü"]].map(([k, l]) => `<option value="${k}" ${k === state.status ? "selected" : ""}>${T(l)}</option>`).join("")}</select>
        ${canWrite ? `<button type="button" class="button primary" data-new>${T("Yeni hayvan")}</button>` : ""}</div>
      <p class="lv-muted">${d.total} ${T("kayıt")}</p>
      ${d.animals.length ? `<div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Küpe")}</th><th>${T("Ad")}</th><th>${T("Tür / ırk")}</th><th>${T("İşletme / grup")}</th><th>${T("Durum")}</th></tr></thead><tbody>
        ${d.animals.map(a => `<tr data-open="${esc(a.id)}"><td><a href="#buyukbas/hayvan/${esc(a.id)}"><b>${esc(a.tag || T("Küpesiz"))}</b></a>${a.rfid ? `<small class="lv-muted"> ${esc(a.rfid)}</small>` : ""}</td><td>${esc(a.name || "—")}</td>
          <td>${T(SPECIES[a.species] || a.species)} · ${esc(a.breed || "—")} · ${a.sex === "D" ? T("Dişi") : T("Erkek")}</td><td>${esc(a.farm_name)}${a.grp ? ` · ${esc(a.grp)}` : ""}</td>
          <td class="lv-chips">${a.flags.cases ? chip(T("Tedavide"), "warn") : ""}${a.flags.milk ? chip(T("Süt arınması"), "danger") : ""}${a.flags.meat ? chip(T("Et arınması"), "danger") : ""}${a.flags.repro ? chip(T(a.flags.repro.split(" · ")[0])) : ""}${a.status !== "aktif" ? chip(T({satildi: "Satıldı", oldu: "Öldü", kesim: "Kesime gitti"}[a.status])) : ""}</td></tr>`).join("")}
      </tbody></table></div>
      <div class="lv-pager">${state.offset > 0 ? `<button type="button" class="button" data-page="-1">${T("Önceki")}</button>` : ""}<span>${state.offset + 1}–${state.offset + d.animals.length} / ${d.total}</span>${state.offset + 50 < d.total ? `<button type="button" class="button" data-page="1">${T("Sonraki")}</button>` : ""}</div>`
      : `<div class="lv-empty"><b>${T("Hayvan bulunamadı")}</b><p>${T("Aramayı değiştirin veya yeni hayvan ekleyin.")}</p></div>`}`;
    let t;
    body.querySelectorAll("[data-f]").forEach(el => el.addEventListener(el.tagName === "INPUT" ? "input" : "change", () => { clearTimeout(t); t = setTimeout(() => { state[el.dataset.f] = el.value; state.offset = 0; viewAnimals().then(() => { const i = body.querySelector('[data-f="q"]'); if (el.tagName === "INPUT") { i.focus(); i.setSelectionRange(i.value.length, i.value.length); } }); }, el.tagName === "INPUT" ? 300 : 0); }));
    body.querySelector("[data-new]")?.addEventListener("click", () => animalForm({}, state.farm));
    body.querySelectorAll("[data-page]").forEach(b => b.onclick = () => { state.offset = Math.max(0, state.offset + 50 * Number(b.dataset.page)); viewAnimals(); });
    body.querySelectorAll("tr[data-open]").forEach(r => r.onclick = e => { if (!e.target.closest("a")) go("hayvan/" + r.dataset.open); });
  }

  async function viewAnimal() {
    const c = await get({view: "animal", id});
    const a = c.animal, r = c.repro, w = c.withdrawal;
    const age = a.ageDays == null ? "—" : a.ageDays > 730 ? `${Math.floor(a.ageDays / 365)} ${T("yaş")}` : `${Math.floor(a.ageDays / 30)} ${T("ay")}`;
    const lact = a.sex === "D" && r.lastCalving && !r.dry;
    const active = a.status === "aktif" && canWrite;
    const sub2 = viewAnimal.tab ||= "zaman";
    const timeline = [
      ...c.events.map(e => ({at: e.at, t: KINDS[e.kind] || e.kind, d: evText(e), v: e.voided, id: e.id, k: "event"})),
      ...c.admins.map(x => ({at: x.at, t: x.skipped ? T("Atlanan doz") : T("Uygulama"), d: `${esc(x.product_name)} ${esc(x.dose)} ${esc(x.route)}${x.lot_serial ? ` · ${T("parti")} ${esc(x.lot_serial)}` : ""}${x.skipped ? ` · ${esc(x.skip_reason)}` : ""}${x.review ? ` · <span class="lv-warn">${esc(x.review_note)}</span>` : ""}`, v: +x.voided, id: x.id, k: "admin"})),
      ...c.cases.map(x => ({at: x.opened, t: T("Vaka"), d: `${esc(x.complaint)}${x.dx_pre ? ` · ${T("ön tanı")}: ${esc(x.dx_pre)}` : ""}${x.outcome ? ` · ${T(c.outcomes[x.outcome] || x.outcome)}` : ""}`, k: "case"})),
      ...c.exams.map(x => ({at: x.at, t: T("Muayene"), d: [x.temp && `${x.temp} °C`, x.pulse && `${T("nabız")} ${x.pulse}`, x.resp && `${T("solunum")} ${x.resp}`, x.rumen && `${T("rumen")} ${x.rumen}/2 dk`, x.bcs && `BCS ${x.bcs}`, x.weight && `${x.weight} kg`].filter(Boolean).join(" · "), k: "exam"})),
      ...c.labs.map(x => ({at: x.taken, t: T("Numune"), d: `${esc(x.test)} · ${esc(x.sample)} · ${T({bekliyor: "Bekliyor", karantina: "Karantina", dogrulandi: "Doğrulandı"}[x.status])}`, k: "lab"})),
    ].sort((x, y) => y.at.localeCompare(x.at));
    function evText(e) {
      const d = e.data || {};
      switch (e.kind) {
        case "milk": return `${e.num} L${d.discard ? " · " + T("imha / ayrı") : ""} · ${T({manuel: "Elle", cihaz: "Cihaz", tahmini: "Tahmini"}[d.source] || "")}`;
        case "weight": return `${e.num} kg${d.adg != null ? ` · ${T("GCAA")} ${d.adg} kg/${T("gün")} (${d.adgDays} ${T("gün")})` : d.adgDays === 0 ? " · " + T("aynı gün: artış hesaplanmaz") : ""}`;
        case "insemination": return `${esc(d.bull || "")}${d.straw ? " · " + esc(d.straw) : ""}${d.tech ? " · " + esc(d.tech) : ""}`;
        case "pregcheck": return `${T({gebe: "Gebe", bos: "Boş", supheli: "Şüpheli"}[d.result])} · ${T({rektal: "Rektal palpasyon", ultrason: "Ultrason", kan: "Kan testi", sut: "Süt testi"}[d.method] || "")}${d.days ? ` · ${d.days} ${T("gün")}` : ""}`;
        case "calving": return `${T("Güçlük")} ${d.ease} · ${(d.calves || []).length} ${T("yavru")} (${d.alive} ${T("canlı")})${d.retained ? " · " + T("Son atılmadı (retensiyo)") : ""}`;
        case "mastitis": return Object.entries(d.quarters || {}).map(([k, q]) => `${T(QUARTERS[k])}: ${[q.cmt && "CMT " + q.cmt, q.milk && T({normal: "Normal", pihti: "Pıhtılı", sulu: "Sulu", kanli: "Kanlı", irin: "İrinli"}[q.milk]), q.grade && T("derece") + " " + q.grade].filter(Boolean).join(", ") || "—"}`).join(" · ");
        case "hoof": return `${e.num ? T("Lokomosyon") + " " + e.num + " · " : ""}${Object.entries(d.feet || {}).map(([k, f]) => `${T(QUARTERS[k])}: ${esc(f.lesion || "—")}${f.claw ? ` (${T({ic: "İç", dis: "Dış", ikisi: "İkisi"}[f.claw])})` : ""}${f.block ? " · " + T("Blok") : ""}`).join(" · ")}`;
        case "move": return `${esc(d.fromFarm || "")} → ${esc(d.toFarm || "")}${d.toGroup ? " · " + esc(d.toGroup) : ""}`;
        case "abort": return `${d.suspected ? T("Şüpheli") : T("Doğrulandı")}${d.fetusDays ? ` · ${d.fetusDays} ${T("gün")}` : ""}`;
        case "bcs": return `BCS ${e.num}`;
        case "sync_in": return `${T(DEVICES[d.device] || "")}${d.product ? " · " + esc(d.product) : ""} · ${T("çıkarma")} ${fmtD(d.due)}${d.ecg ? " · eCG" : ""}`;
        case "sync_out": return `${T({cikarildi: "Çıkarıldı", dustu: "Düşmüş / kayıp bulundu"}[d.outcome] || "")}${d.lateDays ? ` · ${d.lateDays} ${T("gün gecikmeli")}` : ""}${d.ecgIu ? ` · eCG ${d.ecgIu} IU` : ""}${d.discharge ? " · " + T({temiz: "Temiz", bulanik: "Bulanık", irinli: "İrinli"}[d.discharge]) : ""}`;
        default: return esc(d.text || d.product || d.signs || d.notes || "");
      }
    }
    const weights = c.events.filter(e => e.kind === "weight" && !e.voided).sort((x, y) => x.at.localeCompare(y.at));
    const milks = c.events.filter(e => e.kind === "milk" && !e.voided).sort((x, y) => x.at.localeCompare(y.at)).slice(-30);
    const spark = (pts, unit) => { if (pts.length < 2) return ""; const max = Math.max(...pts.map(p => p.v)), min = Math.min(...pts.map(p => p.v)), W = 320, H = 70;
      const xy = pts.map((p, i) => [i * W / (pts.length - 1), H - 6 - (max === min ? 0.5 : (p.v - min) / (max - min)) * (H - 12)]);
      return `<svg class="lv-spark" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(unit)}"><polyline points="${xy.map(p => p.join(",")).join(" ")}" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>${xy.map(([x, y], i) => `<circle cx="${x}" cy="${y}" r="3"><title>${fmtDT(pts[i].at)} · ${pts[i].v} ${esc(unit)}</title></circle>`).join("")}</svg>`; };
    const subTabs = [["zaman", "Zaman çizelgesi"], ["tedavi", "Tedavi ve arınma"], ["vaka", "Vakalar ve muayene"], ["ureme", "Üreme"], ["sut", "Süt ve meme"], ["ayak", "Ayak"], ["tarti", "Tartım ve gelişim"], ["lab", "Laboratuvar"], ["kimlik", "Kimlik ve belgeler"]];
    const panel = {
      zaman: timeline.length ? `<ol class="lv-timeline">${timeline.map(x => `<li class="${x.v ? "void" : ""}"><time>${fmtDT(x.at)}</time><b>${T(x.t)}</b><span>${x.d}</span>${x.v ? chip(T("İptal")) : active && (x.k === "event" || x.k === "admin") ? `<button type="button" class="lv-link" data-void="${x.k}|${esc(x.id)}">${T("İptal et")}</button>` : ""}</li>`).join("")}</ol>` : empty("Henüz kayıt yok."),
      tedavi: `${c.due.length ? `<h3>${T("Doz takvimi")}</h3><div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Ürün")}</th><th>${T("Doz")}</th><th>${T("Zaman")}</th><th>${T("Durum")}</th><th></th></tr></thead><tbody>${c.due.map(x => `<tr><td>${esc(x.product)}</td><td>${esc(x.dose)} ${esc(x.route)} <small>(${x.n}/${x.of})</small></td><td>${fmtDT(x.at)}</td><td>${chip(T({yapildi: "Uygulandı", atlandi: "Atlandı", gecikti: "Gecikti", bekliyor: "Bekliyor"}[x.state]), {yapildi: "ok", gecikti: "danger", atlandi: "warn"}[x.state] || "")}</td><td>${active && (x.state === "gecikti" || x.state === "bekliyor") && c.due.find(y => y.plan === x.plan && (y.state === "gecikti" || y.state === "bekliyor")) === x ? `<button type="button" class="button small" data-due="${esc(x.plan)}">${T("Uygula")}</button>` : ""}</td></tr>`).join("")}</tbody></table></div>` : ""}
        <h3>${T("Tedavi planları")}</h3>${c.plans.length ? `<div class="lv-list">${c.plans.map(p => `<div class="lv-row"><b>${esc(p.product_name)}</b><span>${esc(p.dose)} · ${esc(p.route)} · ${p.doses} ${T("doz")} / ${p.every_h} ${T("saat")}</span><span class="lv-muted">${T("sürüm")} ${p.version} · ${esc(p.approved_by)}</span>${chip(T({onayli: "Onaylı", iptal: "İptal", durdu: "Durduruldu"}[p.status] || p.status))}${active && p.status === "onayli" ? `<button type="button" class="lv-link" data-plan-cancel="${esc(p.id)}">${T("Durdur")}</button>` : ""}</div>`).join("")}</div>` : empty("Plan yok.")}
        <h3>${T("Uygulamalar")}</h3>${c.admins.length ? `<div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Zaman")}</th><th>${T("Ürün / parti")}</th><th>${T("Süt arınma bitişi")}</th><th>${T("Et arınma bitişi")}</th><th>${T("Uygulayan")}</th></tr></thead><tbody>${c.admins.map(x => `<tr class="${+x.voided ? "void" : ""}"><td>${fmtDT(x.at)}</td><td>${esc(x.product_name)}${x.lot_serial ? `<small> · ${esc(x.lot_serial)}</small>` : ""}${x.skipped == 1 ? " · " + chip(T("Atlandı"), "warn") : ""}</td><td>${x.skipped == 1 ? "—" : x.milk_h === null ? chip(T("bilinmiyor"), "danger") : fmtDT(x.milk_until)}</td><td>${x.skipped == 1 ? "—" : x.meat_h === null ? chip(T("bilinmiyor"), "danger") : fmtDT(x.meat_until)}</td><td>${esc(x.author)}${+x.voided ? `<small> · ${T("İptal")}: ${esc(x.void_reason)}</small>` : ""}</td></tr>`).join("")}</tbody></table></div>` : empty("Uygulama yok.")}
        ${c.releases.length ? `<h3>${T("Serbest bırakmalar")}</h3><div class="lv-list">${c.releases.map(x => `<div class="lv-row"><b>${T(x.kind === "milk" ? "Süt" : "Et")}</b><span>${fmtDT(x.at)}</span><span>${esc(x.reason)} ${esc(x.test)}</span><span class="lv-muted">${esc(x.author)}</span></div>`).join("")}</div>` : ""}`,
      vaka: c.cases.length ? c.cases.map(x => `<article class="lv-case"><header><b>${esc(x.dx_final || x.dx_pre || x.complaint)}</b>${chip(T(c.systems[x.sys] || x.sys))}${chip(x.status === "kapandi" ? T(c.outcomes[x.outcome] || "Kapandı") : x.status === "kontrol" ? T("Kontrol bekliyor") : T("Açık"), x.status === "kapandi" ? "ok" : "warn")}</header>
          <p>${esc(x.complaint)}</p><p class="lv-muted">${T("Açılış")} ${fmtDT(x.opened)} · ${esc(x.author)}${x.relapse_of ? " · " + T("Nüks") : ""}${x.outcome_at ? ` · ${T("Sonuç")} ${fmtDT(x.outcome_at)} ${esc(x.outcome_note)}` : ""}</p>
          ${c.exams.filter(e => e.case_id === x.id).map(e => `<div class="lv-exam"><time>${fmtDT(e.at)}</time> ${[e.temp && `${e.temp} °C`, e.pulse && `${T("nabız")} ${e.pulse}/dk`, e.resp && `${T("solunum")} ${e.resp}/dk`, e.rumen && `${T("rumen")} ${e.rumen}`, e.bcs && `BCS ${e.bcs}`, e.weight && `${e.weight} kg (${T(e.weight_src || "kayıt")})`, e.appetite && `${T("iştah")}: ${esc(e.appetite)}`, e.hydration && `${T("hidrasyon")}: ${esc(e.hydration)}`, e.mucosa && `${T("mukoza")}: ${esc(e.mucosa)}`].filter(Boolean).join(" · ")}
            ${Object.entries(JSON.parse(e.findings || "{}")).map(([k, v]) => `<div><small>${esc(k)}</small> ${esc(v)}</div>`).join("")}<small class="lv-muted">${esc(e.author)}</small></div>`).join("")}
          ${active && x.status !== "kapandi" ? `<div class="lv-actions"><button type="button" class="button small" data-exam="${esc(x.id)}">${T("Muayene ekle")}</button><button type="button" class="button small" data-plan="${esc(x.id)}">${T("Tedavi planı")}</button><button type="button" class="button small" data-case-edit="${esc(x.id)}">${T("Tanı / durum")}</button><button type="button" class="button small" data-case-close="${esc(x.id)}">${T("Sonuçlandır")}</button></div>` : ""}
          ${active && x.status === "kapandi" ? `<div class="lv-actions"><button type="button" class="lv-link" data-relapse="${esc(x.id)}">${T("Nüks olarak yeni vaka aç")}</button></div>` : ""}</article>`).join("") : empty("Vaka yok."),
      ureme: a.sex !== "D" ? empty("Üreme kayıtları dişi hayvanlar içindir.") : `<div data-lr-animal></div>${gestStrip(r, a.species, T)}<div class="lv-kv">
          <div><span>${T("Durum")}</span><b>${esc(T(r.label || "—"))}</b></div><div><span>${T("Son doğum")}</span><b>${fmtD(r.lastCalving)}</b></div><div><span>${T("Laktasyon günü")}</span><b>${r.dim ?? "—"}</b></div>
          <div><span>${T("Son tohumlama")}</span><b>${fmtD(r.lastInsem)}</b></div><div><span>${T("Bu dönem tohumlama sayısı")}</span><b>${r.insemCount}</b></div><div><span>${T("Beklenen doğum")}</span><b>${fmtD(r.expected)}</b></div>
          <div><span>${T("Gebelik muayenesi")}</span><b>${fmtD(r.pregCheckDue)}</b></div><div><span>${T("Beklenen kızgınlık")}</span><b>${fmtD(r.nextHeat)}</b></div><div><span>${T("Kuruya çıkış")}</span><b>${fmtD(r.dryOffDue)}</b></div>
          <div><span>${T("Sünger / CIDR")}</span><b>${r.sync ? `${esc(T(DEVICES[r.sync.device] || ""))} · ${T("çıkarma")} ${fmtD(r.sync.due)}${r.sync.due && r.sync.due < today() ? " · " + T("gecikti") : ""}` : "—"}</b></div>
          <div><span>${T("Kızgınlık penceresi")}</span><b>${r.heatWindow ? `${fmtDT(r.heatWindow.from)} – ${fmtDT(r.heatWindow.to)}` : "—"}</b></div></div>
          ${c.calves.length ? `<h3>${T("Yavruları")}</h3><div class="lv-list">${c.calves.map(x => `<a class="lv-row" href="#buyukbas/hayvan/${esc(x.id)}"><b>${esc(x.tag || T("Küpesiz"))}</b><span>${x.sex === "D" ? T("Dişi") : T("Erkek")}</span><span>${fmtD(x.birth)}</span></a>`).join("")}</div>` : ""}
          <p class="lv-muted">${T("Tarihler tür ayarlarındaki sürelerle hesaplanır (Ayarlar). Tahmin, muayenenin yerine geçmez.")}</p>`,
      sut: `${milks.length ? `<div class="lv-chart">${spark(milks.map(m => ({at: m.at, v: Number(m.num)})), "L")}<small>${T("Son süt kayıtları (litre). Tank toplamı hayvanlara bölünmez.")}</small></div>` : ""}
          ${c.events.filter(e => e.kind === "mastitis").map(e => `<div class="lv-quarter-row"><time>${fmtDT(e.at)}</time>${Object.entries(QUARTERS).map(([k, l]) => { const q = e.data.quarters?.[k]; const bad = q && (q.grade || ["pihti", "sulu", "kanli", "irin"].includes(q.milk)); return `<span class="lv-q ${bad ? "bad" : q?.cmt && q.cmt !== "N" ? "warn" : q ? "ok" : ""}" title="${T(l)}">${k}<small>${q ? esc([q.cmt && "CMT " + q.cmt, q.grade && "D" + q.grade].filter(Boolean).join(" ")) || "—" : "·"}</small></span>`; }).join("")}</div>`).join("") || empty("Meme muayenesi yok.")}`,
      ayak: c.events.filter(e => e.kind === "hoof").map(e => `<div class="lv-row"><time>${fmtDT(e.at)}</time><span>${evText(e)}</span>${e.data.recheck ? chip(T("Kontrol") + " " + fmtD(e.data.recheck), "warn") : ""}</div>`).join("") || empty("Ayak kaydı yok."),
      tarti: `${weights.length ? `<div class="lv-chart">${spark(weights.map(x => ({at: x.at, v: Number(x.num)})), "kg")}</div>` : ""}<div class="lv-list">${weights.slice().reverse().map(x => `<div class="lv-row"><time>${fmtDT(x.at)}</time><b>${x.num} kg</b><span>${x.data.adg != null ? `${T("GCAA")} ${x.data.adg} kg/${T("gün")}` : x.data.adgDays === 0 ? T("aynı gün: artış hesaplanmaz") : "—"}</span><span class="lv-muted">${T({tarti: "Kantar", serit: "Şerit metre", tahmini: "Tahmin"}[x.data.source] || "")}</span></div>`).join("") || empty("Tartım yok.")}</div>`,
      lab: c.labs.length ? c.labs.map(l => `<article class="lv-case"><header><b>${esc(l.test)}</b>${chip(esc(l.sample))}${chip(T({bekliyor: "Bekliyor", karantina: "Karantina", dogrulandi: "Doğrulandı"}[l.status]), {karantina: "danger", dogrulandi: "ok"}[l.status] || "")}</header>
          <p class="lv-muted">${T("Numune")} ${fmtDT(l.taken)} · ID ${esc(l.id.slice(0, 10).toUpperCase())}${l.lab ? " · " + esc(l.lab) : ""}</p>${l.quarantine_reason ? `<p class="lv-bad">${esc(l.quarantine_reason)}</p>` : ""}
          ${(l.result.items || []).length ? `<table class="lv-table"><tbody>${l.result.items.map(i => `<tr><td>${esc(i.name)}</td><td><b>${esc(i.value)}</b> ${esc(i.unit)}</td><td class="lv-muted">${esc(i.ref)}</td><td>${esc(i.flag)}</td></tr>`).join("")}</tbody></table>` : ""}
          ${active && l.status !== "dogrulandi" ? `<button type="button" class="button small" data-lab-result="${esc(l.id)}">${T("Sonuç gir")}</button>` : ""}</article>`).join("") : empty("Numune yok."),
      kimlik: `<div class="lv-kv"><div><span>${T("Kurum içi kimlik (değişmez)")}</span><b class="lv-mono">${esc(a.id)}</b></div><div><span>${T("Resmî küpe")}</span><b>${esc(a.tag || "—")}</b></div><div><span>RFID</span><b>${esc(a.rfid || "—")}</b></div>
          <div><span>${T("Anne")}</span><b>${c.dam ? `<a href="#buyukbas/hayvan/${esc(c.dam.id)}">${esc(c.dam.tag || c.dam.name)}</a>` : "—"}</b></div><div><span>${T("Baba")}</span><b>${esc(a.sire || "—")}</b></div><div><span>${T("Kaynak")}</span><b>${esc(T({kayit: "Mevcut kayıt", satinalma: "Satın alma", dogum: "İşletmede doğum"}[a.source] || a.source))}${a.source_farm ? " · " + esc(a.source_farm) : ""}</b></div>
          <div><span>${T("Geliş tarihi")}</span><b>${fmtD(a.arrived)}</b></div><div><span>${T("Renk / işaret")}</span><b>${esc(a.color || "—")}</b></div><div><span>${T("Yetiştirici")}</span><b>${esc(c.farm.owner || "—")} ${esc(c.farm.phone || "")}</b></div></div>
          <h3>${T("Küpe / RFID geçmişi")}</h3>${c.tags.length ? `<div class="lv-list">${c.tags.map(t => `<div class="lv-row"><time>${fmtDT(t.at)}</time><b>${esc(t.kind.toUpperCase())}</b><span>${esc(t.old_value || "—")} → ${esc(t.new_value)}</span><span class="lv-muted">${esc(t.reason)} · ${esc(t.author)}</span></div>`).join("")}</div>` : empty("Değişiklik yok.")}
          ${a.notes ? `<h3>${T("Notlar")}</h3><p>${esc(a.notes)}</p>` : ""}`,
    };
    body.innerHTML = `<a class="lv-back" href="#buyukbas/hayvanlar">← ${T("Hayvanlar")}</a>
      <header class="lv-animal-head"><div class="lv-avatar" data-sp="${esc(a.species)}">${esc(T(SPECIES[a.species] || "").slice(0, 2))}</div>
        <div><h2>${esc(a.tag || T("Küpesiz"))}${a.name ? ` <small>${esc(a.name)}</small>` : ""}</h2><p class="lv-muted">${T(SPECIES[a.species])} · ${esc(a.breed || "—")} · ${a.sex === "D" ? T("Dişi") : T("Erkek")} · ${age}${a.birth_estimated == 1 ? " (" + T("tahmini") + ")" : ""} · <a href="#buyukbas/isletme/${esc(c.farm.id)}">${esc(c.farm.name)}</a>${a.grp ? " · " + esc(a.grp) : ""}${a.lactation ? ` · ${a.lactation}. ${T("laktasyon")}` : ""}</p></div>
        ${a.status !== "aktif" ? chip(T({satildi: "Satıldı", oldu: "Öldü", kesim: "Kesime gitti"}[a.status]) + " " + fmtD(a.status_at), "danger") : ""}</header>
      <div class="lv-dims">
        <div class="lv-dim ${c.health.openCases ? "warn" : "ok"}"><span>${T("Sağlık")}</span><b>${c.health.openCases ? `${c.health.openCases} ${T("açık vaka")}` : T("Açık vaka yok")}</b></div>
        <div class="lv-dim"><span>${T("Üreme")}</span><b>${esc(T((r.label || "—").split(" · ")[0]))}${r.expected ? ` · ${T("doğum")} ${fmtD(r.expected)}` : ""}</b></div>
        <div class="lv-dim"><span>${T("Üretim")}</span><b>${a.sex !== "D" ? T("Besi / damızlık") : r.dry ? T("Kuru") : lact ? `${T("Sağmal")} · ${r.dim} ${T("gün")}` : T("Sağılmıyor")}</b></div>
        <div class="lv-dim ${w.milk.active ? (w.milk.until ? "warn" : "danger") : "ok"}"><span>${T("Süt arınması")}</span><b>${w.milk.active ? wdText(w.milk) : T("serbest")}</b>${w.milk.unknown.length ? `<small>${T("Süresi bilinmeyen")}: ${esc(w.milk.unknown.join(", "))}</small>` : ""}</div>
        <div class="lv-dim ${w.meat.active ? (w.meat.until ? "warn" : "danger") : "ok"}"><span>${T("Et arınması")}</span><b>${w.meat.active ? wdText(w.meat) : T("serbest")}</b>${w.meat.unknown.length ? `<small>${T("Süresi bilinmeyen")}: ${esc(w.meat.unknown.join(", "))}</small>` : ""}</div>
        <div class="lv-dim"><span>${T("Son ağırlık")}</span><b>${c.lastWeight ? `${c.lastWeight.kg} kg · ${fmtD(c.lastWeight.at)}` : "—"}</b></div>
      </div>
      ${active ? `<div class="lv-actions main">
        <button type="button" class="button primary" data-act="case">${T("Vaka aç")}</button><button type="button" class="button" data-act="exam">${T("Muayene")}</button>
        <button type="button" class="button" data-act="plan">${T("Tedavi planı")}</button><button type="button" class="button" data-act="admin">${T("Uygulama kaydet")}</button>${ctx.sell ? `<button type="button" class="button" data-act="sell">${T("Satış yap")}</button>` : ""}
        <div class="lv-menu"><button type="button" class="button" data-act="events" aria-haspopup="true">${T("Kayıt ekle")} ▾</button><div class="lv-menu-list" hidden>${Object.entries(KINDS).filter(([k]) => k !== "move" && (a.sex === "D" || !["heat", "insemination", "pregcheck", "calving", "abort", "dryoff", "milk", "mastitis", "sync_in", "sync_out", "fresh", "ram"].includes(k))
          && (["sigir", "manda"].includes(a.species) ? !["famacha", "fec", "shearing", "ram"].includes(k) : k !== "fresh")).map(([k, l]) => `<button type="button" data-ev="${k}">${T(l)}</button>`).join("")}</div></div>
        <div class="lv-menu"><button type="button" class="button" data-act="more" aria-haspopup="true">${T("Diğer")} ▾</button><div class="lv-menu-list" hidden>
          <button type="button" data-more="lab">${T("Numune / tetkik")}</button><button type="button" data-more="tag">${T("Küpe / RFID değiştir")}</button><button type="button" data-more="move">${T("İşletme / grup değiştir")}</button>
          <button type="button" data-more="edit">${T("Bilgileri düzenle")}</button>${w.milk.active || w.meat.active ? `<button type="button" data-more="release">${T("Arınmayı serbest bırak")}</button>` : ""}<button type="button" data-more="exit">${T("Çıkış (satış, ölüm, kesim)")}</button></div></div>
      </div>` : ""}
      ${salesCard({animal: a.id})}
      <nav class="lv-subtabs">${subTabs.map(([k, l]) => `<button type="button" data-sub="${k}" ${k === sub2 ? 'aria-current="true"' : ""}>${T(l)}</button>`).join("")}</nav>
      <div class="lv-panel">${panel[sub2]}</div>`;
    body.querySelectorAll("[data-sub]").forEach(b => b.onclick = () => { viewAnimal.tab = b.dataset.sub; viewAnimal(); });
    const lra = body.querySelector("[data-lr-animal]");
    if (lra) import("./livestock-repro.js?v=1").then(m => m.mountAnimal(lra, reproH(), a)).catch(e => console.error(e));
    body.querySelectorAll(".lv-menu > button").forEach(b => b.onclick = e => { e.stopPropagation(); const l = b.nextElementSibling; const open = l.hidden; body.querySelectorAll(".lv-menu-list").forEach(x => x.hidden = true); l.hidden = !open; });
    document.addEventListener("click", () => body.querySelectorAll(".lv-menu-list").forEach(x => x.hidden = true), {once: true});
    body.querySelectorAll("[data-ev]").forEach(b => b.onclick = () => eventForm(c, b.dataset.ev));
    const openCases = c.cases.filter(x => x.status !== "kapandi");
    const caseField = () => ["case", "Vaka", "select", {items: [["", T("Vakasız")], ...openCases.map(x => [x.id, `${fmtD(x.opened)} · ${x.dx_pre || x.complaint}`])], value: openCases[0]?.id || ""}];
    const caseOpen = (relapse = "") => ask(relapse ? T("Nüks vakası") : T("Yeni vaka"), [
      ["opened", "Bildirim zamanı", "datetime-local", {value: nowLocal(), max: nowLocal()}], ["onset", "Belirtilerin başlangıcı", "datetime-local", {max: nowLocal()}],
      ["source", "Bildiren", "select", {items: [["hekim", T("Hekim")], ["yetistirici", T("Yetiştirici")], ["personel", T("Personel")], ["sensor", T("Sensör")]]}],
      ["triage", "Öncelik", "select", {items: [["normal", T("Normal")], ["oncelikli", T("Öncelikli")], ["acil", T("Acil")]]}],
      ["sys", "Sistem", "select", {items: Object.entries(c.systems).map(([k, l]) => [k, T(l)])}], ["quarter", "Meme lobu (mastitis için)", "select", {items: [["", "—"], ...Object.entries(QUARTERS).map(([k, l]) => [k, T(l)])]}],
      ["complaint", "Şikâyet ve anamnez", "textarea", {required: true}], ["dxPre", "Ön tanı", "text", {wide: true}]],
      d => post({op: "case.open", animal: a.id, relapseOf: relapse, ...d, opened: when(d.opened), onset: d.onset ? when(d.onset) : ""}));
    const examForm = (caseId = "") => ask(T("Muayene"), [
      ["at", "Zaman", "datetime-local", {value: nowLocal(), max: nowLocal()}], ...(caseId ? [] : [caseField()]),
      ["temp", "Vücut sıcaklığı (°C)", "number", {step: "0.1"}], ["pulse", "Nabız (/dk)", "number"], ["resp", "Solunum (/dk)", "number"], ["rumen", "Rumen hareketi (/2 dk)", "number", {step: "0.5"}],
      ["bcs", "BCS (1–5)", "number", {step: "0.25", min: 1, max: 5}], ["weight", "Canlı ağırlık (kg)", "number", {step: "0.1"}],
      ["weightSrc", "Ağırlık yöntemi", "select", {items: [["", "—"], ["tarti", T("Kantar")], ["serit", T("Şerit metre")], ["tahmini", T("Tahmin")]]}],
      ["appetite", "İştah", "select", {items: [["", "—"], ["normal", T("Normal")], ["azalmış", T("Azalmış")], ["yok", T("Yok")]]}],
      ["hydration", "Hidrasyon", "select", {items: [["", "—"], ["normal", T("Normal")], ["hafif", T("Hafif dehidrasyon")], ["orta", T("Orta dehidrasyon")], ["agir", T("Ağır dehidrasyon")]]}],
      ["mucosa", "Mukoza", "select", {items: [["", "—"], ["pembe", T("Pembe")], ["soluk", T("Soluk")], ["hiperemik", T("Hiperemik")], ["ikterik", T("İkterik")], ["siyanotik", T("Siyanotik")]]}],
      ["anamnez", "Anamnez", "textarea"], ["feces", "Dışkı / su tüketimi", "text", {wide: true}], ["sindirim", "Sindirim sistemi", "text", {wide: true}], ["solunum", "Solunum sistemi", "text", {wide: true}],
      ["meme", "Meme", "text", {wide: true}], ["hareket", "Hareket / ayak", "text", {wide: true}], ["ureme", "Üreme", "text", {wide: true}], ["diger", "Diğer bulgular", "textarea"], ["plan", "Plan / öneri", "textarea"]],
      d => { const f = {}; for (const k of ["anamnez", "feces", "sindirim", "solunum", "meme", "hareket", "ureme", "diger", "plan"]) if (d[k]) f[k] = d[k];
        return post({op: "exam.save", animal: a.id, case: caseId || d.case, at: when(d.at), temp: d.temp, pulse: d.pulse, resp: d.resp, rumen: d.rumen, bcs: d.bcs, weight: d.weight, weightSrc: d.weightSrc, appetite: d.appetite, hydration: d.hydration, mucosa: d.mucosa, findings: f}); });
    const planForm = (caseId = "") => ask(T("Tedavi planı (stok düşmez)"), [
      ...(caseId ? [] : [caseField()]), ["product", "Ürün (stoktan)", "select", {items: []}], ["productName", "Ürün adı", "text", {required: true}],
      drugField(), routeField(), ["dose", "Doz", "text", {required: true, placeholder: "örn. 10 mg/kg"}], ["qtyEach", "Her dozda stoktan düşecek miktar", "number", {value: 1, min: 0}],
      ["doses", "Doz sayısı", "number", {value: 1, min: 1, max: 60}], ["everyH", "Doz aralığı (saat)", "number", {value: 24, min: 1}], ["starts", "İlk doz", "datetime-local", {value: nowLocal(), required: true}],
      ["html", "", "html", {html: `<p class="lv-info" data-wd-info></p>`}], ["html", "", "html", {html: doseHelper(c.lastWeight)}], ["note", "Not", "text", {wide: true}]],
      d => { if (!d.route) throw new Error(T("En az bir uygulama yolu işaretleyin.")); return post({op: "plan.save", animal: a.id, case: caseId || d.case, ...d, starts: when(d.starts)}); },
      {after: f => { wireDose(f); f._routes = wireRoutes(f); f.querySelector("[name=lot]") || f.insertAdjacentHTML("beforeend", '<select name="lot" hidden></select>'); productPicker(f, {species: a.species}); wireDrug(f, {species: a.species}); }});
    const acts = {case: () => caseOpen(), exam: () => examForm(), plan: () => planForm(), admin: () => adminForm(c, {caseId: openCases[0]?.id || ""}),
      sell: () => ctx.sell && ctx.sell({animal: a.id, farm: c.farm?.id || "", owner: c.farm?.owner || "", phone: c.farm?.phone || "",
        label: [a.tag || T("Küpesiz"), a.name, T(SPECIES[a.species] || a.species)].filter(Boolean).join(" · ") + (c.farm?.name ? " — " + c.farm.name : "")})};
    body.querySelectorAll("[data-act]").forEach(b => acts[b.dataset.act] && (b.onclick = acts[b.dataset.act]));
    body.querySelectorAll("[data-exam]").forEach(b => b.onclick = () => examForm(b.dataset.exam));
    body.querySelectorAll("[data-plan]").forEach(b => b.onclick = () => planForm(b.dataset.plan));
    body.querySelectorAll("[data-relapse]").forEach(b => b.onclick = () => caseOpen(b.dataset.relapse));
    body.querySelectorAll("[data-due]").forEach(b => b.onclick = () => { const x = c.due.find(y => y.plan === b.dataset.due && (y.state === "gecikti" || y.state === "bekliyor")); adminForm(c, {plan: {plan: x.plan, product: x.product, qty: c.plans.find(p => p.id === x.plan)?.qty_each}}); });
    body.querySelectorAll("[data-plan-cancel]").forEach(b => b.onclick = () => ask(T("Planı durdur"), [["reason", "Gerekçe", "text", {required: true, wide: true}]], d => post({op: "plan.cancel", id: b.dataset.planCancel, reason: d.reason})));
    body.querySelectorAll("[data-case-edit]").forEach(b => { const x = c.cases.find(y => y.id === b.dataset.caseEdit); b.onclick = () => ask(T("Tanı ve durum"), [
      ["dxPre", "Ön tanı", "text", {value: x.dx_pre, wide: true}], ["dxFinal", "Kesin tanı", "text", {value: x.dx_final, wide: true}],
      ["dxKind", "Tanı dayanağı", "select", {items: [["on", T("Klinik ön tanı")], ["kesin", T("Laboratuvarla doğrulandı")], ["sensor", T("Sensör uyarısı")]], value: x.dx_kind}],
      ["status", "Durum", "select", {items: [["acik", T("Açık")], ["kontrol", T("Kontrol bekliyor")]], value: x.status}], ["sys", "Sistem", "select", {items: Object.entries(c.systems).map(([k, l]) => [k, T(l)]), value: x.sys}]],
      d => post({op: "case.update", id: x.id, ...d})); });
    body.querySelectorAll("[data-case-close]").forEach(b => b.onclick = () => ask(T("Vakayı sonuçlandır"), [
      ["outcome", "Sonuç", "select", {items: Object.entries(c.outcomes).map(([k, l]) => [k, T(l)]), required: true}], ["at", "Sonuç tarihi", "datetime-local", {value: nowLocal(), max: nowLocal()}],
      ["note", "Gerekçe / açıklama (iyileşti dışında zorunlu)", "textarea"],
      ["html", "", "html", {html: `<p class="lv-info">${T("Vaka kapansa da süt ve et arınması kendi süresi dolana kadar sürer.")}</p>`}]],
      d => post({op: "case.close", id: b.dataset.caseClose, outcome: d.outcome, at: when(d.at), note: d.note})));
    body.querySelectorAll("[data-void]").forEach(b => b.onclick = () => { const [k, vid] = b.dataset.void.split("|"); ask(T("Kaydı iptal et"), [["reason", "İptal gerekçesi (kayıt silinmez, iptal olarak kalır)", "text", {required: true, wide: true}]], d => post({op: k === "admin" ? "admin.void" : "event.void", id: vid, reason: d.reason}).then(r => { productsCache = null; if (r.withdrawalChanged) toast(T("Arınma süresi değişti; denetim kaydı oluşturuldu.")); return r; })); });
    body.querySelectorAll("[data-lab-result]").forEach(b => b.onclick = () => labResultForm(c.labs.find(l => l.id === b.dataset.labResult), a));
    const more = {
      lab: () => ask(T("Numune / tetkik"), [["taken", "Numune zamanı", "datetime-local", {value: nowLocal(), max: nowLocal(), required: true}], caseField(),
        ["sample", "Numune", "select", {items: ["Kan", "Serum", "Süt", "Dışkı", "İdrar", "Doku / nekropsi", "Svap", "Diğer"].map(x => [x, T(x)])}],
        ["test", "Tetkik", "text", {required: true, wide: true, placeholder: T("hemogram, biyokimya, BHBA, Ca, kültür-antibiyogram, parazit…")}], ["lab", "Laboratuvar", "text"], ["method", "Yöntem", "text"]],
        d => post({op: "lab.save", animal: a.id, ...d, taken: when(d.taken)}).then(r => { toast(T("Numune etiketi") + ": " + r.sampleId); return false; })),
      tag: () => ask(T("Küpe / RFID değiştir"), [["kind", "Kimlik", "select", {items: [["tag", T("Resmî küpe")], ["rfid", "RFID"]]}], ["value", "Yeni değer", "text", {required: true}], ["reason", "Neden", "text", {required: true, wide: true, placeholder: T("küpe düştü, okunmuyor, resmî değişiklik")}],
        ["html", "", "html", {html: `<p class="lv-info">${T("Hayvanın kurum içi kimliği ve tüm geçmişi aynı kalır; eski numara aramada bulunur.")}</p>`}]], d => post({op: "animal.tag", id: a.id, ...d})),
      move: async () => { const fl = await farms(); ask(T("İşletme / grup değiştir"), [["farm", "İşletme", "select", {items: farmItems(fl), value: a.farm_id}], ["group", "Grup / padok", "text", {value: a.grp}], ["at", "Tarih", "datetime-local", {value: nowLocal(), max: nowLocal()}]], d => post({op: "animal.move", id: a.id, ...d, at: when(d.at)}, {queue: true})); },
      edit: () => animalForm(a),
      release: () => ask(T("Arınmayı serbest bırak"), [["kind", "Kısıt", "select", {items: [...(w.milk.active ? [["milk", T("Süt")]] : []), ...(w.meat.active ? [["meat", T("Et")]] : [])]}],
        ["test", "Kalıntı testi sonucu (süre dolmadıysa zorunlu)", "text", {wide: true}], ["reason", "Gerekçe", "text", {required: true, wide: true}], ["verifiedZero", "Süresi bilinmeyen ürün için onaylı kaynakla sıfır doğrulandı", "check", {wide: true}]],
        d => post({op: "release", animal: a.id, ...d})),
      exit: () => ask(T("Çıkış kaydı"), [["status", "Çıkış türü", "select", {items: [["satildi", T("Satıldı")], ["oldu", T("Öldü")], ["kesim", T("Kesime gitti")]]}], ["at", "Tarih", "datetime-local", {value: nowLocal(), max: nowLocal(), required: true}],
        ["reason", "Sürüden çıkış nedeni", "select", {items: Object.entries(EXIT_REASONS).map(([k, v]) => [k, T(v)]), value: "hastalik"}],
        ["note", "Açıklama (alıcı, ölüm nedeni, nekropsi)", "textarea"], ...(ctx.role === "dealer" && w.meat.active ? [["override", "Arınma sürerken canlı (damızlık) satış gerekçesi", "text", {wide: true}]] : []),
        ["html", "", "html", {html: w.meat.active ? `<p class="lv-bad">${T("Et arınması sürüyor: kesime sevk engellenir.")}</p>` : ""}]], d => post({op: "animal.status", id: a.id, ...d, at: when(d.at)})),
    };
    body.querySelectorAll("[data-more]").forEach(b => b.onclick = () => more[b.dataset.more]());
  }

  function labResultForm(l, a) {
    ask(`${T("Sonuç")} · ${l.test}`, [
      ["reportedTag", "Rapordaki küpe / kimlik", "text", {value: a?.tag || "", hint: T("Rapordaki numarayı aynen yazın; uyuşmazlık sonucu karantinaya alır.")}], ["reportedTaken", "Rapordaki numune tarihi", "date", {value: l.taken.slice(0, 10)}],
      ["html", "", "html", {html: `<div class="lv-lab-rows" data-rows>${[0, 1, 2].map(i => `<div class="lv-lab-row"><input name="n${i}" placeholder="${T("Parametre")}"><input name="v${i}" placeholder="${T("Değer")}"><input name="u${i}" placeholder="${T("Birim")}"><input name="r${i}" placeholder="${T("Referans")}"><input name="f${i}" placeholder="H/L" maxlength="10"></div>`).join("")}</div><button type="button" class="lv-link" data-addrow>+ ${T("Satır ekle")}</button>`}],
      ["file", "Rapor dosya adı / not", "text", {wide: true}], ...(l.status === "karantina" ? [["confirm", "Uyuşmazlığı kontrol ettim, bu hayvana işlensin (yetkili onayı)", "check", {wide: true}]] : [])],
      d => { const items = []; for (let i = 0; d["n" + i] !== undefined; i++) if (d["n" + i]) items.push({name: d["n" + i], value: d["v" + i], unit: d["u" + i], ref: d["r" + i], flag: d["f" + i]});
        return post({op: "lab.result", id: l.id, items, reportedTag: d.reportedTag, reportedTaken: d.reportedTaken, file: d.file, confirm: d.confirm}).then(r => { if (r.status === "karantina") toast(T("Sonuç karantinaya alındı") + ": " + r.problems.join("; "), true); return r.status === "karantina" ? false : r; }); },
      {after: f => f.querySelector("[data-addrow]").onclick = () => { const box = f.querySelector("[data-rows]"), i = box.children.length; box.insertAdjacentHTML("beforeend", `<div class="lv-lab-row"><input name="n${i}" placeholder="${T("Parametre")}"><input name="v${i}" placeholder="${T("Değer")}"><input name="u${i}" placeholder="${T("Birim")}"><input name="r${i}" placeholder="${T("Referans")}"><input name="f${i}" placeholder="H/L" maxlength="10"></div>`); }});
  }

  async function viewFarms() {
    const fl = await farms();
    body.innerHTML = `<div class="lv-toolbar">${canWrite ? `<button type="button" class="button primary" data-new>${T("Yeni işletme")}</button>` : ""}</div>
      ${fl.length ? `<div class="lv-farm-grid">${fl.map(f => `<a class="lv-farm" href="#buyukbas/isletme/${esc(f.id)}"><b>${esc(f.name)}</b><span>${esc(T(f.kindLabel))}</span><span class="lv-muted">${esc(f.owner_name || "")} ${esc(f.phone || "")}</span>
        <div class="lv-farm-stats"><span><b>${f.animals}</b> ${T("hayvan")}</span><span class="${f.open_cases ? "lv-warn" : ""}"><b>${f.open_cases}</b> ${T("açık vaka")}</span></div></a>`).join("")}</div>` : `<div class="lv-empty"><b>${T("Henüz işletme yok")}</b></div>`}`;
    body.querySelector("[data-new]")?.addEventListener("click", () => farmForm());
  }

  async function viewFarm() {
    const d = await get({view: "farm", id}), f = d.farm;
    const sp = {}; d.counts.forEach(x => { sp[x.species] = (sp[x.species] || 0) + +x.n; });
    body.innerHTML = `<a class="lv-back" href="#buyukbas/isletmeler">← ${T("İşletmeler")}</a>
      <header class="lv-animal-head"><div><h2>${esc(f.name)}</h2><p class="lv-muted">${esc(T(f.kindLabel))}${f.reg_no ? " · " + esc(f.reg_no) : ""} · ${esc(f.owner_name || "")} ${esc(f.phone || "")}</p><p class="lv-muted">${esc(f.address || "")}${f.lat ? ` · <a href="https://www.openstreetmap.org/?mlat=${encodeURIComponent(f.lat)}&mlon=${encodeURIComponent(f.lng)}#map=15/${encodeURIComponent(f.lat)}/${encodeURIComponent(f.lng)}" target="_blank" rel="noopener">${T("Haritada aç")}</a>` : ""}</p></div></header>
      ${canWrite ? `<div class="lv-actions main"><button type="button" class="button primary" data-a="animal">${T("Hayvan ekle")}</button><button type="button" class="button" data-a="tank">${T("Tank sütü")}</button><button type="button" class="button" data-a="visit">${T("Ziyaret planla")}</button>${ctx.sell ? `<button type="button" class="button" data-a="sell">${T("Satış yap")}</button>` : ""}<button type="button" class="button" data-a="batch">${T("Toplu uygulama")}</button><button type="button" class="button" data-a="edit">${T("Düzenle")}</button><button type="button" class="button" data-a="export">${T("Dışa aktar")}</button><button type="button" class="button" data-a="archive">${T("Arşivle")}</button></div>` : ""}
      <div class="lv-kpis">${Object.entries(SPECIES).map(([k, l]) => sp[k] ? `<div class="lv-kpi"><span>${T(l)}</span><b>${sp[k]}</b></div>` : "").join("")}<div class="lv-kpi"><span>${T("Açık vaka")}</span><b>${d.cases.length}</b></div></div>
      ${salesCard({farm: f.id, client: f.client_id || ""})}
      <div class="lv-cols">
        ${card("Gruplar / padoklar", d.groups.length ? `<div class="lv-list">${d.groups.map(g => `<div class="lv-row"><b>${esc(g.grp || T("Grupsuz"))}</b><span>${g.n} ${T("hayvan")}</span></div>`).join("")}</div>` : empty("Grup yok."))}
        ${card("Açık vakalar", d.cases.length ? `<div class="lv-list">${d.cases.map(c => `<a class="lv-row" href="#buyukbas/hayvan/${esc(c.animal_id)}"><b>${esc(c.tag || "—")}</b><span>${esc(c.dx_pre || c.complaint)}</span><span>${fmtDT(c.opened)}</span></a>`).join("")}</div>` : empty("Açık vaka yok."))}
      </div>
      ${card("Tank sütü (çiftlik toplamı)", d.tank.length ? `<div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Gün")}</th><th>${T("Sağım")}</th><th>${T("Litre")}</th><th>${T("Yağ / protein")}</th><th>${T("Somatik hücre")}</th><th>${T("Kaynak")}</th></tr></thead><tbody>${d.tank.map(t => `<tr><td>${fmtD(t.day)}</td><td>${T({gun: "Günlük toplam", sabah: "Sabah", oglen: "Öğlen", aksam: "Akşam"}[t.session])}</td><td><b>${Number(t.liters).toLocaleString()}</b></td><td>${t.fat ?? "—"} / ${t.protein ?? "—"}</td><td>${t.scc ? Number(t.scc).toLocaleString() : "—"}</td><td>${T({manuel: "Elle", cihaz: "Cihaz", mandira: "Mandıra"}[t.source])}</td></tr>`).join("")}</tbody></table></div><p class="lv-muted lv-pad">${T("Tank toplamı hayvanlara bölünmez; bireysel verim yalnız hayvan süt kayıtlarından gelir.")}</p>` : empty("Tank kaydı yok."))}
      ${card("Ziyaretler", d.visits.length ? `<div class="lv-list">${d.visits.map(v => `<div class="lv-row"><b>${fmtD(v.day)} ${esc(v.tm)}</b><span>${esc(v.purpose)}</span>${chip(T({planli: "Planlı", yolda: "Yolda", tamam: "Tamamlandı", iptal: "İptal"}[v.status]))}</div>`).join("")}</div>` : empty("Ziyaret yok."))}`;
    const A = {
      animal: () => animalForm({}, f.id), edit: () => farmForm(f), batch: () => batchForm(f.id),
      tank: () => ask(T("Tank sütü"), [["day", "Gün", "date", {value: today(), max: today(), required: true}], ["session", "Sağım", "select", {items: [["gun", T("Günlük toplam")], ["sabah", T("Sabah")], ["oglen", T("Öğlen")], ["aksam", T("Akşam")]]}],
        ["liters", "Litre", "number", {required: true, step: "0.1"}], ["fat", "Yağ %", "number", {step: "0.01"}], ["protein", "Protein %", "number", {step: "0.01"}], ["scc", "Somatik hücre (/mL)", "number"],
        ["source", "Kaynak", "select", {items: [["manuel", T("Elle")], ["cihaz", T("Cihaz")], ["mandira", T("Mandıra")]]}]], dd => post({op: "tank.save", farm: f.id, ...dd})),
      visit: () => visitForm({farm_id: f.id}),
      sell: () => ctx.sell && ctx.sell({farm: f.id, client: f.client_id || "", owner: f.owner_name || "", phone: f.phone || "", label: f.name + " · " + T("işletme geneli")}),
      export: async () => { const x = await get({view: "export", farm: f.id}); const blob = new Blob([JSON.stringify(x, null, 1)], {type: "application/json"}); const u = URL.createObjectURL(blob); const l = Object.assign(document.createElement("a"), {href: u, download: `vetzimo-buyukbas-${f.name.replace(/[^\p{L}\p{N}]+/gu, "-")}-${today()}.json`}); document.body.append(l); l.click(); l.remove(); setTimeout(() => URL.revokeObjectURL(u), 5000); },
      archive: () => ask(T("İşletmeyi arşivle"), [["html", "", "html", {html: `<p>${T("Aktif hayvanı olan işletme arşivlenemez. Kayıtlar silinmez.")}</p>`}]], () => post({op: "farm.archive", id: f.id}).then(r => { farmsCache = null; setTimeout(() => go("isletmeler")); return r; }), {label: "Arşivle"}),
    };
    body.querySelectorAll("[data-a]").forEach(b => b.onclick = A[b.dataset.a]);
  }

  async function visitForm(v = {}) {
    const fl = await farms();
    ask(v.id ? T("Ziyaret") : T("Ziyaret planla"), [["farm", "İşletme", "select", {items: farmItems(fl), value: v.farm_id}], ["day", "Gün", "date", {value: v.day || today(), required: true}], ["time", "Saat", "time", {value: v.tm || ""}],
      ["vet", "Hekim", "text", {value: v.vet || ""}], ["purpose", "Amaç", "text", {value: v.purpose || "", wide: true}],
      ["status", "Durum", "select", {items: [["planli", T("Planlı")], ["yolda", T("Yolda")], ["tamam", T("Tamamlandı")], ["iptal", T("İptal")]], value: v.status || "planli"}], ["summary", "Ziyaret özeti", "textarea", {value: v.summary || ""}]],
      d => post({op: "visit.save", id: v.id || "", ...d}));
  }

  async function batchForm(farmId = "") {
    const fl = await farms();
    ask(T("Toplu uygulama oluştur"), [["farm", "İşletme", "select", {items: farmItems(fl), value: farmId}], ["title", "Başlık", "text", {required: true, wide: true, placeholder: T("örn. Şap aşısı – sağmal grup")}],
      ["product", "Ürün (stoktan)", "select", {items: []}], ["productName", "Ürün adı", "text", {required: true}], ["lot", "Parti", "select", {items: []}],
      drugField(), routeField(), ["dose", "Doz", "text", {required: true}], ["qtyEach", "Hayvan başına stoktan düşecek", "number", {value: 1, min: 0}],
      ["species", "Tür", "select", {items: [["", T("Tümü")], ...Object.entries(SPECIES).map(([k, l]) => [k, T(l)])]}], ["group", "Grup / padok", "text"], ["sex", "Cinsiyet", "select", {items: [["", T("Tümü")], ["D", T("Dişi")], ["E", T("Erkek")]]}],
      ["minAgeDays", "En küçük yaş (gün)", "number"], ["maxAgeDays", "En büyük yaş (gün)", "number"], ["excludePregnant", "Gebeleri ayır", "check"], ["needsWeight", "Güncel ağırlık gerektir (30 gün)", "check"],
      ["boosterDays", "Rapel (gün sonra, boş = yok)", "number"],
      ["html", "", "html", {html: `<p class="lv-info">${T("Aday listesi oluşturulduğu anki hâliyle saklanır; sonradan gruba giren hayvan bu uygulamaya girmez. Hasta, gebe, yaş dışı, arınmada veya ağırlığı bilinmeyen hayvanlar ayrı işaretlenir.")}</p>`}]],
      d => { if (!d.route) throw new Error(T("En az bir uygulama yolu işaretleyin.")); return post({op: "batch.create", farm: d.farm, title: d.title, product: d.product, productName: d.productName, lot: d.lot, route: d.route, dose: d.dose, catalog: d.catalog, qtyEach: Number(d.qtyEach || 0), boosterDays: d.boosterDays,
        criteria: {species: d.species, group: d.group, sex: d.sex, minAgeDays: d.minAgeDays, maxAgeDays: d.maxAgeDays, excludePregnant: d.excludePregnant, needsWeight: d.needsWeight}}).then(r => { setTimeout(() => go("parti/" + r.id)); return false; }); },
      {label: "Aday listesini oluştur", after: f => { f._routes = wireRoutes(f); productPicker(f); wireDrug(f); }});
  }

  async function viewBatches() {
    const d = await get({view: "batches"});
    body.innerHTML = `<div class="lv-toolbar">${canWrite ? `<button type="button" class="button primary" data-new>${T("Toplu uygulama oluştur")}</button>` : ""}</div>
      ${d.batches.length ? `<div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Başlık")}</th><th>${T("İşletme")}</th><th>${T("Ürün")}</th><th>${T("Uygulanan / aday")}</th><th>${T("Durum")}</th></tr></thead><tbody>${d.batches.map(b => `<tr><td><a href="#buyukbas/parti/${esc(b.id)}">${esc(b.title)}</a><small class="lv-muted"> ${fmtDT(b.created_at)}</small></td><td>${esc(b.farm)}</td><td>${esc(b.product_name)} · ${esc(b.dose)}</td><td>${b.applied} / ${b.candidates}</td><td>${chip(b.status === "acik" ? T("Açık") : T("Kapandı"), b.status === "acik" ? "warn" : "ok")}</td></tr>`).join("")}</tbody></table></div>` : `<div class="lv-empty"><b>${T("Toplu uygulama yok")}</b><p>${T("Aşı, parazit veya kuruya çıkış gibi sürü uygulamalarını buradan planlayın.")}</p></div>`}`;
    body.querySelector("[data-new]")?.addEventListener("click", () => batchForm());
  }

  async function viewBatch() {
    const {batch: b} = await get({view: "batch", id});
    const open = b.status === "acik" && canWrite;
    body.innerHTML = `<a class="lv-back" href="#buyukbas/toplu">← ${T("Toplu uygulama")}</a>
      <header class="lv-animal-head"><div><h2>${esc(b.title)}</h2><p class="lv-muted">${esc(b.product_name)} · ${esc(b.dose)} · ${esc(b.route)} · ${T("oluşturan")} ${esc(b.approved_by)} · ${fmtDT(b.created_at)}</p></div>${chip(b.status === "acik" ? T("Açık") : T("Kapandı"))}</header>
      <p class="lv-info">${T("Liste oluşturulduğu anki hâliyle saklandı. İşaretli hayvanlar ayrıca onay ister; uygulanmayan hayvana stok düşülmez.")}</p>
      <div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${open ? `<input type="checkbox" data-all aria-label="${T("Tümünü seç")}">` : ""}</th><th>${T("Küpe")}</th><th>${T("Grup")}</th><th>${T("Yaş")}</th><th>${T("Uyarı")}</th><th>${T("Uygulama")}</th></tr></thead><tbody>
      ${b.snapshot.map(s => `<tr class="${s.admin ? "done" : ""}"><td>${open && !s.admin ? `<input type="checkbox" data-pick="${esc(s.id)}" ${s.include ? "checked" : ""}>` : ""}</td><td><a href="#buyukbas/hayvan/${esc(s.id)}">${esc(s.tag || s.name || "—")}</a></td><td>${esc(s.group || "—")}</td><td>${s.ageDays == null ? "—" : Math.floor(s.ageDays / 30) + " " + T("ay")}</td>
        <td>${s.flags.map(f => chip(T(f), "warn")).join("")}${open && !s.admin && s.flags.length ? `<label class="lv-check"><input type="checkbox" data-confirm="${esc(s.id)}"><span>${T("Onaylıyorum")}</span></label>` : ""}</td>
        <td>${s.admin ? (+s.admin.skipped ? chip(T("Atlandı") + ": " + esc(s.admin.skip_reason), "warn") : chip(T("Uygulandı") + " " + fmtDT(s.admin.at), "ok")) : "—"}</td></tr>`).join("")}</tbody></table></div>
      ${open && b.catalog_id ? `<section class="lv-card lv-batch-wd" data-bwd><header><h2>${T("Arınma (türe göre) ve ürün bilgisi")}</h2></header><div data-bwd-card><p class="lv-muted">${T("Yükleniyor…")}</p></div></section>` : ""}
      ${open ? `<div class="lv-actions main"><label class="lv-f"><span>${T("Uygulama zamanı")}</span><input type="datetime-local" data-at value="${nowLocal()}" max="${nowLocal()}"></label>
        <button type="button" class="button primary" data-apply>${T("Seçilenlere uygulandı olarak kaydet")}</button><button type="button" class="button" data-close>${T("Toplu uygulamayı kapat")}</button></div><div data-result></div>` : ""}`;
    body.querySelector("[data-all]")?.addEventListener("change", e => body.querySelectorAll("[data-pick]").forEach(c => c.checked = e.target.checked));
    // Katalog ürünü: anlık listedeki her tür için prospektüs arınması önerilir; hekim doğrular. Stokta kural varsa sunucu kuralı kullanır.
    const bwd = body.querySelector("[data-bwd-card]");
    if (bwd) drugGet(b.catalog_id).then(d => {
      const sps = [...new Set((b.snapshot || []).map(s => s.species))].filter(Boolean);
      bwd.innerHTML = `<div class="lv-grid">${sps.map(sp => { const w = (d.wd || {})[sp] || {}; return `<fieldset class="lv-f wide lv-bwd-sp" data-bwd-sp="${esc(sp)}"><legend>${T(SP_NAME[sp] || sp)}${(d.sp || []).length && !(d.sp || []).includes(sp) ? " · " + chip(T("ruhsatlı değil"), "warn") : ""}${w.milkBanned ? " · " + chip(T("Sağmalda kullanılmaz"), "warn") : ""}${w.pregnantBanned ? " · " + chip(T("Gebede kullanılmaz"), "warn") : ""}</legend>
          <label class="lv-f"><span>${T("Süt arınması (saat)")}</span><input type="number" min="0" step="1" data-bwd-milk value="${w.milk ?? ""}"></label><label class="lv-f"><span>${T("Et arınması (saat)")}</span><input type="number" min="0" step="1" data-bwd-meat value="${w.meat ?? ""}"></label>
          <small class="lv-muted">${w.milk != null || w.meat != null ? `${T("Prospektüs")}: ${T("et")} ${w.meat != null ? wdDays(w.meat) : "—"} · ${T("süt")} ${w.milk != null ? wdDays(w.milk) : "—"}` : T("Prospektüste bu tür için süre okunamadı; metinden girin.")}</small></fieldset>`; }).join("")}
        <label class="lv-f wide"><span>${T("Arınma bilgisinin kaynağı")}</span><input data-bwd-src value="${esc(("Bakanlık ÜÖÖ 4.11 · " + d.name).slice(0, 300))}"></label>
        <label class="lv-f wide"><span>${T("Uygun görünmeyen durum için hekim gerekçesi")}</span><input data-bwd-why></label>
        <label class="lv-check wide"><input type="checkbox" data-bwd-ok><span>${T("Prospektüs metnini okudum; arınma sürelerini bu türler için doğruladım.")}</span></label></div>
        <details class="lv-drug-more"><summary>${T("Ürün bilgisini göster")}</summary>${drugCard(d, sps[0] || "")}</details>`;
    }).catch(e => { bwd.innerHTML = `<p class="lv-bad">${esc(e.message)}</p>`; });
    const bwdBody = () => {
      if (!bwd || !bwd.querySelector("[data-bwd-ok]")) return {};
      const by = {}; let any = false;
      bwd.querySelectorAll("[data-bwd-sp]").forEach(fs => { const m = fs.querySelector("[data-bwd-milk]").value, e = fs.querySelector("[data-bwd-meat]").value; by[fs.dataset.bwdSp] = {milkH: m, meatH: e}; if (m !== "" || e !== "") any = true; });
      if (!any) return {override: bwd.querySelector("[data-bwd-why]").value.trim()};
      if (!bwd.querySelector("[data-bwd-ok]").checked) throw new Error(T("Arınma sürelerini doğruladığınızı işaretleyin."));
      return {wdBySpecies: by, wdSource: bwd.querySelector("[data-bwd-src]").value.trim(), wdConfirmed: true, override: bwd.querySelector("[data-bwd-why]").value.trim()};
    };
    body.querySelector("[data-apply]")?.addEventListener("click", async ev => {
      const at = when(body.querySelector("[data-at]").value), items = [];
      body.querySelectorAll("[data-pick]:checked").forEach(c => items.push({animal: c.dataset.pick, at, opKey: `${b.id.slice(0, 12)}-${c.dataset.pick.slice(0, 12)}-${at.replace(/\D/g, "").slice(0, 12)}`, confirmFlags: !!body.querySelector(`[data-confirm="${c.dataset.pick}"]`)?.checked}));
      if (!items.length) return toast(T("Hayvan seçin."), true);
      let extra; try { extra = bwdBody(); } catch (e) { return toast(e.message, true); }
      ev.target.disabled = true;
      try {
        const out = [];
        for (let i = 0; i < items.length; i += 100) { const r = await post({op: "batch.apply", id: b.id, items: items.slice(i, i + 100), ...extra}, {queue: true}); if (r.queued) { toast(T("Bağlantı yok: kayıt bu cihazda bekliyor, bağlantı gelince gönderilecek.")); return; } out.push(r); }
        const done = out.flatMap(r => r.done), errs = out.flatMap(r => r.errors);
        productsCache = null; toast(`${done.length} ${T("hayvana uygulandı")}${errs.length ? ` · ${errs.length} ${T("hayvan atlandı")}` : ""}`, !!errs.length);
        await viewBatch();
        if (errs.length) body.querySelector("[data-result]").innerHTML = `<div class="lv-alerts">${errs.map(e => `<div class="lv-alert warn"><b>!</b><span>${esc(e.tag || e.animal)}: ${esc(e.error)}</span></div>`).join("")}</div>`;
      } catch (e) { toast(e.message, true); ev.target.disabled = false; }
    });
    body.querySelector("[data-close]")?.addEventListener("click", () => ask(T("Toplu uygulamayı kapat"), [["html", "", "html", {html: `<p>${T("Kapatıldıktan sonra bu listeye uygulama eklenemez. Rapel tanımlıysa yalnız uygulanan hayvanlara plan açılır.")}</p>`}]], () => post({op: "batch.close", id: b.id}), {label: "Kapat"}));
  }

  async function viewRepro() {
    const d = await get({view: "repro"});
    const rows = d.rows.slice().sort((x, y) => String(x.expected || x.pregCheckDue || "9").localeCompare(String(y.expected || y.pregCheckDue || "9")));
    body.innerHTML = `<div data-lr></div><div class="lv-cols three">
      ${card("Doğumu yaklaşanlar (21 gün)", d.calvingSoon.length ? `<div class="lv-list">${d.calvingSoon.map(r => `<a class="lv-row" href="#buyukbas/hayvan/${esc(r.id)}"><b>${esc(r.tag || r.name || "—")}</b><span>${fmtD(r.expected)}</span></a>`).join("")}</div>` : empty("Yok."))}
      ${card("Gebelik muayenesi zamanı", d.pregCheck.length ? `<div class="lv-list">${d.pregCheck.map(r => `<a class="lv-row" href="#buyukbas/hayvan/${esc(r.id)}"><b>${esc(r.tag || r.name || "—")}</b><span>${fmtD(r.pregCheckDue)}</span></a>`).join("")}</div>` : empty("Yok."))}
      ${card("Kuruya çıkış zamanı", d.dryOff.length ? `<div class="lv-list">${d.dryOff.map(r => `<a class="lv-row" href="#buyukbas/hayvan/${esc(r.id)}"><b>${esc(r.tag || r.name || "—")}</b><span>${fmtD(r.dryOffDue)}</span></a>`).join("")}</div>` : empty("Yok."))}</div>
      ${card("Sünger / CIDR takibi", (d.sync || []).length ? `<div class="lv-list">${d.sync.map(r => `<a class="lv-row ${r.syncLate ? "late" : ""}" href="#buyukbas/hayvan/${esc(r.id)}"><b>${esc(r.tag || r.name || "—")}</b><span>${r.syncDue ? `${T("çıkarma")} ${fmtD(r.syncDue)}` : `${T("Kızgınlık bekleniyor")} ${fmtDT(r.heatWindow?.from)}`}</span>${r.syncLate ? chip(T("gecikti"), "danger") : r.sync ? chip(T(r.label)) : chip(T("Kızgınlık bekleniyor"), "warn")}</a>`).join("")}</div>` : empty("Takılı sünger / CIDR yok."),
        canWrite ? `<span class="lv-actions"><button type="button" class="button small" data-sync="sync_in">${T("Toplu sünger tak")}</button><button type="button" class="button small" data-sync="sync_out">${T("Toplu çıkar")}</button></span>` : "")}
      ${card("Üreme takibi", rows.length ? `<div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Küpe")}</th><th>${T("Tür")}</th><th>${T("Durum")}</th><th>${T("Son doğum")}</th><th>${T("Laktasyon günü")}</th><th>${T("Son tohumlama")}</th><th>${T("Tohumlama sayısı")}</th><th>${T("Beklenen doğum")}</th></tr></thead><tbody>${rows.map(r => `<tr><td><a href="#buyukbas/hayvan/${esc(r.id)}">${esc(r.tag || r.name || "—")}</a></td><td>${T(SPECIES[r.species])}</td><td>${esc(T((r.label || "—").split(" · ")[0]))}${r.dry ? " · " + T("Kuru") : ""}</td><td>${fmtD(r.lastCalving)}</td><td>${r.dim ?? "—"}</td><td>${fmtD(r.lastInsem)}</td><td>${r.insemCount || "—"}</td><td>${fmtD(r.expected)}</td></tr>`).join("")}</tbody></table></div>` : empty("Üreme kaydı olan hayvan yok."))}`;
    body.querySelectorAll("[data-sync]").forEach(btn => btn.onclick = () => syncBulk(btn.dataset.sync, d));
    const lr = body.querySelector("[data-lr]");
    if (lr) import("./livestock-repro.js?v=1").then(m => m.mountProtocols(lr, reproH())).catch(e => console.error(e));
  }
  /** Üreme protokolleri modülüne verilen yardımcılar (livestock-repro.js). */
  const reproH = () => ({get, post, ask, T, esc, fmtD, card, chip, empty, toast, canWrite, farms, render});

  /* Toplu sünger / CIDR: takma için işletme + tür seçilir, dişiler listelenir; çıkarma için takılı olanlar gelir. */
  async function syncBulk(kind, d) {
    const fl = await farms();
    const active = (d.sync || []).filter(r => r.sync);
    const fields = kind === "sync_in" ? [
      ["farm", "İşletme", "select", {items: fl.map(f => [f.id, f.name]), required: true}],
      ["species", "Tür", "select", {items: [["koyun", T("Koyun")], ["keci", T("Keçi")], ["sigir", T("Sığır")], ["manda", T("Manda")]]}],
      ["at", "Tarih ve saat", "datetime-local", {value: nowLocal(), required: true, max: nowLocal()}],
      ["aygit", "Aygıt", "select", {items: Object.entries(DEVICES).map(([k, l]) => [k, T(l)])}], ["days", "Kalış süresi (gün)", "number", {min: 5, max: 21}],
      ["product", "Ürün", "text"], ["lot", "Parti / seri", "text"], ["group", "Grup / koç katımı adı", "text"], ["ecg", "Çıkarırken eCG (PMSG) planlandı", "check", {wide: true}],
      ["html", "", "html", {html: `<div data-pick class="lv-pick"></div>`}]]
      : [["at", "Tarih ve saat", "datetime-local", {value: nowLocal(), required: true, max: nowLocal()}],
      ["outcome", "Sonuç", "select", {items: [["cikarildi", T("Çıkarıldı")], ["dustu", T("Düşmüş / kayıp bulundu")]]}], ["ecgIu", "eCG (PMSG) dozu (IU)", "number", {min: 0, max: 2000}],
      ["html", "", "html", {html: `<div data-pick class="lv-pick"></div>`}]];
    const paint = (box, rows) => { box.innerHTML = rows.length ? `<label class="lv-check"><input type="checkbox" data-all checked><span>${T("Tümünü seç")} (${rows.length})</span></label>
      <div class="lv-pick-list">${rows.map(r => `<label class="lv-check"><input type="checkbox" data-id="${esc(r.id)}" checked><span>${esc(r.tag || r.name || "—")}${r.sub ? ` <small class="lv-muted">${esc(r.sub)}</small>` : ""}</span></label>`).join("")}</div>`
      : empty(kind === "sync_in" ? "Bu işletmede seçilen türde uygun dişi yok." : "Takılı sünger / CIDR yok.");
      box.querySelector("[data-all]")?.addEventListener("change", e => box.querySelectorAll("[data-id]").forEach(c => c.checked = e.target.checked)); };
    ask(T(kind === "sync_in" ? "Toplu sünger tak" : "Toplu çıkar"), fields, async (v, f) => {
      const ids = [...f.querySelectorAll("[data-id]:checked")].map(c => c.dataset.id);
      if (!ids.length) throw new Error(T("En az bir hayvan seçin."));
      const b = {op: "sync.bulk", kind, animals: ids, at: when(v.at)};
      for (const k of ["aygit", "days", "product", "lot", "group", "ecg", "outcome", "ecgIu"]) if (v[k] !== undefined && v[k] !== "") b[k] = v[k];
      const r = await post(b, {queue: true});
      if (r?.queued) return r;
      toast(`${r.done} ${T("hayvana kaydedildi")}${r.skipped.length ? ` · ${r.skipped.length} ${T("hayvan atlandı")}: ${r.skipped.slice(0, 5).map(x => `${x.tag} (${x.reason})`).join(", ")}` : ""}`, !!r.skipped.length);
      return false;
    }, {after: async f => {
      const box = f.querySelector("[data-pick]");
      if (kind === "sync_out") return paint(box, active.map(r => ({id: r.id, tag: r.tag, name: r.name, sub: `${T("çıkarma")} ${fmtD(r.syncDue)}`})));
      const load = async () => {
        box.innerHTML = `<p class="lv-muted">${T("Yükleniyor…")}</p>`;
        const farm = f.querySelector("[name=farm]").value, species = f.querySelector("[name=species]").value, all = [];
        for (let off = 0; off < 5000; off += 200) {
          const r = await get({view: "animals", farm, species, status: "aktif", limit: 200, offset: off});
          all.push(...r.animals); if (all.length >= r.total || !r.animals.length) break;
        }
        f.querySelector("[name=device]").value = ["sigir", "manda"].includes(species) ? "cidr" : "sunger";
        paint(box, all.filter(x => x.sex === "D" && !/Gebe|Süngerli|CIDR/.test(x.flags?.repro || "")).map(x => ({id: x.id, tag: x.tag, name: x.name, sub: [x.grp, T(x.flags?.repro || "")].filter(Boolean).join(" · ")})));
      };
      f.querySelector("[name=farm]").onchange = load; f.querySelector("[name=species]").onchange = load;
      if (fl.length) load(); else box.innerHTML = empty("Henüz işletme yok");
    }});
  }

  async function viewLabs() {
    const st = viewLabs.status ??= "";
    const d = await get({view: "labs", status: st});
    body.innerHTML = `<div class="lv-toolbar"><select data-st>${[["", "Tümü"], ["bekliyor", "Bekliyor"], ["karantina", "Karantina"], ["dogrulandi", "Doğrulandı"]].map(([k, l]) => `<option value="${k}" ${k === st ? "selected" : ""}>${T(l)}</option>`).join("")}</select></div>
      ${d.labs.length ? `<div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Numune")}</th><th>${T("Hayvan")}</th><th>${T("Tetkik")}</th><th>${T("Durum")}</th><th></th></tr></thead><tbody>${d.labs.map(l => `<tr><td>${fmtDT(l.taken)}<small class="lv-muted"> ${esc(l.id.slice(0, 10).toUpperCase())}</small></td><td><a href="#buyukbas/hayvan/${esc(l.animal_id)}">${esc(l.tag || l.name || "—")}</a> <small>${esc(l.farm)}</small></td><td>${esc(l.test)} · ${esc(l.sample)}</td>
        <td>${chip(T({bekliyor: "Bekliyor", karantina: "Karantina", dogrulandi: "Doğrulandı"}[l.status]), {karantina: "danger", dogrulandi: "ok"}[l.status] || "")}${l.quarantine_reason ? `<small class="lv-bad"> ${esc(l.quarantine_reason)}</small>` : ""}</td><td>${canWrite && l.status !== "dogrulandi" ? `<button type="button" class="button small" data-r="${esc(l.id)}">${T("Sonuç gir")}</button>` : ""}</td></tr>`).join("")}</tbody></table></div>` : empty("Kayıt yok.")}`;
    body.querySelector("[data-st]").onchange = e => { viewLabs.status = e.target.value; viewLabs(); };
    body.querySelectorAll("[data-r]").forEach(b => b.onclick = () => { const l = d.labs.find(x => x.id === b.dataset.r); labResultForm(l, {tag: l.tag}); });
  }

  async function viewVisits() {
    const d = await get({view: "visits"});
    const by = {}; d.visits.forEach(v => (by[v.day] ||= []).push(v));
    body.innerHTML = `<div data-route></div><h3 class="lro-all">${T("Planlı tüm ziyaretler")}</h3>
      ${Object.keys(by).length ? Object.entries(by).map(([day, vs]) => `<section class="lv-day ${day === today() ? "today" : ""}"><h3>${fmtD(day)}${day === today() ? " · " + T("Bugün") : ""}</h3>${vs.map(v => `<div class="lv-visit"><b>${esc(v.tm || "—")}</b><div><a href="#buyukbas/isletme/${esc(v.farm_id)}">${esc(v.farm)}</a><p class="lv-muted">${esc(v.purpose)} · ${esc(v.vet)}</p>${v.summary ? `<p>${esc(v.summary)}</p>` : ""}</div>
        <div class="lv-visit-acts">${chip(T({planli: "Planlı", yolda: "Yolda", tamam: "Tamamlandı", iptal: "İptal"}[v.status]), {tamam: "ok", yolda: "warn"}[v.status] || "")}${v.lat ? `<a class="lv-link" target="_blank" rel="noopener" href="https://www.openstreetmap.org/directions?to=${encodeURIComponent(v.lat + "," + v.lng)}">${T("Yol tarifi")}</a>` : ""}${canWrite ? `<button type="button" class="lv-link" data-edit="${esc(v.id)}">${T("Düzenle")}</button>` : ""}</div></div>`).join("")}</section>`).join("") : empty("Planlı ziyaret yok.")}
      <p class="lv-muted">${T("Sahada bağlantı koparsa uygulama ve olay kayıtları bu cihazda bekler, bağlantı gelince aynı işlem anahtarıyla bir kez gönderilir.")}</p>`;
    body.querySelectorAll(".lv-day [data-edit]").forEach(b => b.onclick = () => visitForm(d.visits.find(v => v.id === b.dataset.edit)));
    // Güzergah: bugünkü ajanda, gerçek yol rotası, yola çıktı / yaklaştı / vardı (ayrı modül; açılamazsa liste yine çalışır).
    const rb = body.querySelector("[data-route]");
    import("./livestock-route.js?v=1").then(m => m.mountRoute(rb, {...reproH(), visitForm})).catch(e => { rb.innerHTML = `<p class="lv-muted lv-pad">${esc(e.message)}</p>`; });
  }

  async function viewReports() {
    const st = viewReports.state ||= {from: today().slice(0, 8) + "01", to: today(), farm: ""};
    const fl = await farms(), r = await get({view: "reports", ...st});
    const pct = x => x == null ? "—" : `%${x}`;
    const bar = (rows, key, label) => { const max = Math.max(1, ...rows.map(x => +x.n)); return rows.length ? `<div class="lv-bars">${rows.map(x => `<div><span>${T(label(x[key]))}</span><i style="--w:${(+x.n / max * 100).toFixed(1)}%"></i><b>${x.n}</b></div>`).join("")}</div>` : empty("Kayıt yok."); };
    const SYS = {meme: "Meme", ayak: "Ayak / hareket", sindirim: "Sindirim", solunum: "Solunum", ureme: "Üreme", metabolik: "Metabolik / geçiş", buzagi: "Buzağı / genç", deri: "Deri / parazit", diger: "Diğer"};
    body.innerHTML = `<div class="lv-toolbar"><label>${T("Başlangıç")} <input type="date" data-r="from" value="${st.from}"></label><label>${T("Bitiş")} <input type="date" data-r="to" value="${st.to}"></label>
      <select data-r="farm"><option value="">${T("Tüm işletmeler")}</option>${fl.map(f => `<option value="${esc(f.id)}" ${f.id === st.farm ? "selected" : ""}>${esc(f.name)}</option>`).join("")}</select></div>
      <p class="lv-muted">${T("Dönem")}: ${fmtD(r.period.from)} – ${fmtD(r.period.to)} (${r.period.days} ${T("gün")}) · ${T("Aktif hayvan")}: ${r.population} · ${T("Risk altındaki hayvan-gün")}: ${Math.round(r.animalDays).toLocaleString()}</p>
      <div class="lv-kpis">
        <div class="lv-kpi"><span>${T("Yeni vaka insidansı")}</span><b>${r.incidence.per100AnimalMonths ?? "—"}</b><small>${r.incidence.cases} ${T("yeni vaka")} / ${(r.animalDays / 30.44).toFixed(1)} ${T("hayvan-ay")} ×100</small></div>
        <div class="lv-kpi"><span>${T("Bugünkü prevalans")}</span><b>${pct(r.prevalence.pct)}</b><small>${r.prevalence.animals} / ${r.prevalence.population}</small></div>
        <div class="lv-kpi"><span>${T("Nüks oranı")}</span><b>${pct(r.relapse.pct)}</b><small>${r.relapse.n} / ${r.relapse.of}</small></div>
        <div class="lv-kpi"><span>${T("Tedavi uyumu")}</span><b>${pct(r.adherence.pct)}</b><small>${r.adherence.done} / ${r.adherence.due} ${T("doz")}</small></div>
        <div class="lv-kpi"><span>${T("Klinik mastitis kaydı")}</span><b>${r.mastitis.clinicalQuarters}</b><small>${T("süt kaydı olan hayvan")}: ${r.mastitis.lactatingAnimals}</small></div>
        <div class="lv-kpi"><span>${T("Doğum")}</span><b>${r.reproduction.calvings}</b><small>${r.reproduction.calvesBorn} ${T("yavru")}</small></div>
      </div>
      <div class="lv-cols">${card("Sisteme göre yeni vakalar", bar(r.incidence.bySystem, "sys", k => SYS[k] || k) + `<p class="lv-muted lv-pad">${T(r.incidence.note)}</p>`)}
        ${card("Gebelik muayenesi sonuçları", bar(r.reproduction.pregchecks.map(x => ({...x, r: x.r || "—"})), "r", k => ({gebe: "Gebe", bos: "Boş", supheli: "Şüpheli"}[k] || k)))}</div>
      <div class="lv-cols">${card("Süt", `<div class="lv-kv"><div><span>${T("Hayvan süt kaydı")}</span><b>${r.milk.records}</b></div><div><span>${T("Hayvan kayıtlarında toplam")}</span><b>${r.milk.liters.toLocaleString()} L</b></div><div><span>${T("Arınma nedeniyle ayrılan")}</span><b>${r.milk.discarded.toLocaleString()} L</b></div><div><span>${T("Tahmini kayıt")}</span><b>${r.milk.estimatedRecords}</b></div><div><span>${T("Tank toplamı (ayrı)")}</span><b>${r.milk.tankLiters.toLocaleString()} L</b></div></div><p class="lv-muted lv-pad">${T(r.milk.note)}</p>`)}
        ${card("Çıkışlar ve eksik veri", `${bar(r.exits, "status", k => ({oldu: "Öldü", kesim: "Kesime gitti", satildi: "Satıldı"}[k] || k))}<div class="lv-kv"><div><span>${T("Doğum tarihi eksik")}</span><b>${r.missing.noBirth} (${pct(r.missing.pctNoBirth)})</b></div><div><span>${T("Küpesiz")}</span><b>${r.missing.noTag}</b></div><div><span>${T("Uygulama")}</span><b>${r.applications.n}</b></div><div><span>${T("Ayak kaydı")}</span><b>${r.hoof.records}</b></div><div><span>${T("Tartım")}</span><b>${r.weights.records}</b></div></div><p class="lv-muted lv-pad">${T(r.missing.note)}</p>`)}</div>
      <p class="lv-muted lv-foot">${T("Her oran pay, payda ve dönemle gösterilir; ham vaka sayısı hastalık oranı olarak sunulmaz.")}</p>`;
    body.querySelectorAll("[data-r]").forEach(el => el.onchange = () => { st[el.dataset.r] = el.value; viewReports(); });
  }

  async function viewSettings() {
    const [s, pr, rv, di] = await Promise.all([get({view: "settings"}), products(), get({view: "reviews"}), get({view: "druginfo"}).catch(() => null)]);
    const recallLots = pr.filter(p => ["İlaç", "Aşı"].includes(p.category) || p.lots.some(l => l.recalled)).flatMap(p => p.lots.map(l => [p, l]));
    const lim = {gestation: "Gebelik süresi", cycle: "Kızgınlık döngüsü", dryOff: "Doğumdan önce kuruya çıkış", pregCheck: "Tohumlamadan sonra gebelik muayenesi", vwp: "Doğum sonrası bekleme", sponge: "Sünger / CIDR kalış süresi"};
    body.innerHTML = `${rv.reviews.length ? card("İnceleme bekleyen uygulamalar", `<div class="lv-list">${rv.reviews.map(x => `<div class="lv-row"><a href="#buyukbas/hayvan/${esc(x.animal_id)}"><b>${esc(x.tag || "—")}</b></a><span>${esc(x.product_name)} · ${fmtDT(x.at)} · ${esc(x.author)}</span><span class="lv-warn">${esc(x.review_note)}</span>${canWrite ? `<button type="button" class="button small" data-keep="${esc(x.id)}">${T("Ayrı uygulama")}</button><button type="button" class="button small" data-drop="${esc(x.id)}">${T("Mükerrer – iptal et")}</button>` : ""}</div>`).join("")}</div>`) : ""}
      ${card("Tür ayarları (gün)", `<form data-sp class="lv-table-wrap"><table class="lv-table"><thead><tr><th></th>${Object.values(SPECIES).map(l => `<th>${T(l)}</th>`).join("")}</tr></thead><tbody>${Object.entries(lim).map(([k, l]) => `<tr><td>${T(l)}</td>${Object.keys(SPECIES).map(sp => `<td><input type="number" name="${sp}.${k}" value="${s.settings[sp][k]}" min="0" max="400" ${ctx.role === "staff" ? "disabled" : ""}></td>`).join("")}</tr>`).join("")}</tbody></table>${ctx.role !== "staff" ? `<button type="submit" class="button primary">${T("Kaydet")}</button>` : ""}</form><p class="lv-muted lv-pad">${T("Başlangıç değerleri genel kabul gören ortalamalardır; işletmenize göre düzenleyin.")}</p>`)}
      ${di ? card("İlaç kataloğu (Bakanlık)", `<p class="lv-muted lv-pad">${T("T.C. Tarım ve Orman Bakanlığı ruhsatlı veteriner ürün listesi")}: <b>${di.info.count.toLocaleString()}</b> ${T("ürün")} · <b>${di.info.withSpc.toLocaleString()}</b> ${T("ürünün Ürün Özellikleri Özeti okundu")} · ${T("sürüm")} ${esc(di.info.version)} · <a href="${esc(di.info.sourceUrl)}" target="_blank" rel="noopener">${T("Kaynak")}</a></p>
        <p class="lv-muted lv-pad">${T("Uygulama, tedavi planı ve toplu uygulama formlarında ilacı adından, etken maddesinden veya ATCvet kodundan arayıp seçebilirsiniz: uygulama yolları, kg başına doz (mg/kg, mL/kg), konsantrasyon, türe göre et-süt arınması, uyarılar ve prospektüs metni gelir. Otomatik okunan değerler öneridir; prospektüs metniyle doğrulayın.")}</p>
        <form data-cat class="lv-pad">${field(drugField("Katalogda ara"))}<label class="lv-f"><span>${T("Tür")}</span><select name="species"><option value="">${T("Tümü")}</option>${Object.entries(SP_NAME).filter(([k]) => k !== "diger").map(([k, l]) => `<option value="${k}">${T(l)}</option>`).join("")}</select></label></form>`) : ""}
      ${card("Ürün arınma kuralları", `<p class="lv-muted lv-pad">${T("Kural, ürün + tür + uygulama yolu için süt ve et arınmasını saat olarak tutar. Kaynak (prospektüs / onaylı ürün bilgisi) zorunludur. Kuralı olmayan ürün uygulamasında süre yazılmazsa kısıt doğrulanana kadar sürer.")}</p>
        ${canWrite ? `<button type="button" class="button primary" data-rule>${T("Kural ekle / değiştir")}</button>` : ""}
        <div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Ürün")}</th><th>${T("Tür")}</th><th>${T("Yol")}</th><th>${T("Süt (saat)")}</th><th>${T("Et (saat)")}</th><th>${T("Kaynak")}</th></tr></thead><tbody>${pr.flatMap(p => p.rules.map(r => `<tr><td>${esc(p.name)}</td><td>${T(SPECIES[r.species])}</td><td>${esc(r.route || T("Tümü"))}</td><td>${r.milk_h ?? T("bilinmiyor")}</td><td>${r.meat_h ?? T("bilinmiyor")}</td><td>${esc(r.source)}<small class="lv-muted"> · ${esc(r.author)}</small>${+r.lactating_ok ? "" : " · " + chip(T("Sağmalda kullanılmaz"), "warn")}${+r.pregnant_ok ? "" : " · " + chip(T("Gebede kullanılmaz"), "warn")}</td></tr>`)).join("") || `<tr><td colspan="6">${T("Kural yok.")}</td></tr>`}</tbody></table></div>`)}
      ${card("Parti geri çağırma", `<p class="lv-muted lv-pad">${T("Geri çağrılan parti rutin uygulamada seçilemez; bu partinin uygulandığı hayvan ve işletmeler listelenir.")}</p>
        ${recallLots.length ? `<div class="lv-toolbar"><select data-lot>${recallLots.map(([p, l]) => `<option value="${esc(l.id)}">${esc(p.name)} · ${T("Parti")} ${esc(l.serial || "—")} · SKT ${fmtD(l.expiry)}${l.recalled ? " · " + T("geri çağrıldı") : ""}</option>`).join("")}</select>${canWrite ? `<button type="button" class="button" data-recall>${T("Geri çağır")}</button>` : ""}<button type="button" class="button" data-recall-list>${T("Hayvan listesi")}</button></div><div data-recall-out></div>` : `<p class="lv-muted lv-pad">${T("Stokta partisi olan ilaç veya aşı yok.")}</p>`}`)}
      ${card("Veri dışa aktarma", `<p class="lv-muted lv-pad">${T("Tüm büyükbaş kayıtları (işletme, hayvan, küpe geçmişi, vaka, muayene, plan, uygulama, olay, laboratuvar, tank, ziyaret) bağlantılarıyla JSON olarak indirilir.")}</p><div class="lv-toolbar"><button type="button" class="button" data-export>${T("Dışa aktar")}</button>${canWrite && ctx.role === "dealer" ? `<label class="button">${T("Geri yükle")}<input type="file" accept="application/json,.json" data-restore hidden></label>` : ""}</div><p class="lv-muted lv-pad">${T("Geri yüklemede kimlikler korunur; var olan kayıtların üzerine yazılmaz, aynı dosya ikinci kez yüklenirse çift kayıt oluşmaz.")}</p><div data-restore-out></div>`)}`;
    body.querySelector("[data-sp]").onsubmit = async e => { e.preventDefault(); const o = {}; new FormData(e.target).forEach((v, k) => { const [sp, key] = k.split("."); (o[sp] ||= {})[key] = Number(v); }); try { await post({op: "settings.save", settings: o}); toast(T("Kaydedildi.")); } catch (x) { toast(x.message, true); } };
    body.querySelectorAll("[data-keep]").forEach(b => b.onclick = () => post({op: "admin.review", id: b.dataset.keep, decision: "keep"}).then(viewSettings).catch(e => toast(e.message, true)));
    body.querySelectorAll("[data-drop]").forEach(b => b.onclick = () => ask(T("Mükerrer kaydı iptal et"), [["note", "Not", "text", {wide: true}]], d => post({op: "admin.review", id: b.dataset.drop, decision: "void", note: d.note}).then(r => { productsCache = null; return r; })));
    const cf = body.querySelector("[data-cat]");
    if (cf) { cf.onsubmit = e => e.preventDefault(); wireDrug(cf); cf.querySelector("[name=species]").onchange = () => { const id = cf.querySelector("[name=catalog]").value; if (id) cf.querySelector("[data-drug-card]").innerHTML = ""; if (id) drugGet(id).then(d => { cf.querySelector("[data-drug-card]").innerHTML = drugCard(d, cf.querySelector("[name=species]").value); }); }; }
    body.querySelector("[data-rule]")?.addEventListener("click", () => ask(T("Ürün arınma kuralı"), [["product", "Ürün", "select", {items: pr.map(p => [p.id, p.name]), required: true}], drugField("Bakanlık kataloğundan doldur (isteğe bağlı)"),
      ["species", "Tür", "select", {items: Object.entries(SPECIES).map(([k, l]) => [k, T(l)])}], ["route", "Uygulama yolu (boş = tümü)", "select", {items: [["", T("Tümü")], ...ROUTES.map(r => [r, T(ROUTE_LABEL[r])])]}],
      ["milkH", "Süt arınması (saat)", "number", {min: 0}], ["meatH", "Et arınması (saat)", "number", {min: 0}], ["active", "Etken madde", "text"], ["conc", "Konsantrasyon", "text"],
      ["source", "Kaynak (prospektüs / onaylı ürün bilgisi)", "text", {required: true, wide: true}], ["lactatingBlocked", "Sağmal hayvanda kullanılmaz", "check"], ["pregnantBlocked", "Gebe hayvanda kullanılmaz", "check"],
      ["html", "", "html", {html: `<p class="lv-info">${T("Süre boş bırakılırsa bilinmiyor sayılır ve uygulama sonrası kısıt doğrulanana kadar sürer. Sıfır yazmak, onaylı kaynakta sıfır olduğu anlamına gelir.")}</p>`}]],
      d => post({op: "rule.save", ...d}).then(r => { productsCache = null; return r; }), {after: f => {
        let cur = null;
        const fill = () => {
          if (!cur) return; const sp = f.querySelector("[name=species]").value, w = (cur.wd || {})[sp] || {}, set = (n, v) => { const i = f.querySelector(`[name=${n}]`); if (i) i.value = v ?? ""; };
          set("milkH", w.milk); set("meatH", w.meat);
          const c0 = (cur.comp?.items || [])[0]; set("active", (cur.actives || "").slice(0, 160)); set("conc", c0 ? `${c0.amount} ${c0.unit}/${cur.comp.per || "mL"}`.slice(0, 60) : "");
          set("source", `Bakanlık ÜÖÖ 4.11 · ${cur.name}${cur.txt?.revised ? " · " + cur.txt.revised.split("\n")[0].slice(0, 20) : ""} – prospektüsle doğrulandı`.slice(0, 200));
          f.querySelector("[name=lactatingBlocked]").checked = !!w.milkBanned; f.querySelector("[name=pregnantBlocked]").checked = !!w.pregnantBanned;
          const r = f.querySelector("[name=route]"); if ((cur.routes || []).length === 1 && [...r.options].some(o => o.value === cur.routes[0])) r.value = cur.routes[0];
        };
        wireDrug(f, {species: undefined, onPick: d => { cur = d; fill(); }});
        f.querySelector("[name=species]").addEventListener("change", fill);
        const ps = f.querySelector("[name=product]"); const q = f.querySelector("[data-drug-q]"); if (ps && q && !q.value) q.value = (ps.options[ps.selectedIndex]?.text || "").split(" ")[0];
      }}));
    const out = body.querySelector("[data-recall-out]");
    const showRecall = r => out.innerHTML = `<p><b>${r.animals.length}</b> ${T("uygulama")}${r.recall ? ` · ${T("geri çağrıldı")} ${fmtDT(r.recall.at)}: ${esc(r.recall.reason)}` : ""}</p>${r.animals.length ? `<div class="lv-table-wrap"><table class="lv-table"><tbody>${r.animals.map(x => `<tr><td>${esc(x.farm)}</td><td><a href="#buyukbas/hayvan/${esc(x.animal_id)}">${esc(x.tag || x.name || "—")}</a></td><td>${fmtDT(x.at)}</td><td>${esc(x.product_name)}</td></tr>`).join("")}</tbody></table></div>` : ""}`;
    if (recallLots.length) body.querySelector("[data-recall-list]").onclick = () => get({view: "recall", lot: body.querySelector("[data-lot]").value}).then(showRecall).catch(e => toast(e.message, true));
    body.querySelector("[data-recall]")?.addEventListener("click", () => ask(T("Parti geri çağırma"), [["reason", "Neden", "text", {required: true, wide: true}]], d => post({op: "lot.recall", lot: body.querySelector("[data-lot]").value, reason: d.reason}).then(r => { productsCache = null; setTimeout(() => showRecall(r)); return r; })));
    body.querySelector("[data-restore]")?.addEventListener("change", async e => {
      const file = e.target.files?.[0]; e.target.value = ""; if (!file) return;
      const out = body.querySelector("[data-restore-out]");
      let dump; try { dump = JSON.parse(await file.text()); } catch { toast(T("Dosya okunamadı veya geçerli bir dışa aktarım değil."), true); return; }
      if (dump?.format !== "vetzimo-livestock-1" || typeof dump.data !== "object") { toast(T("Dosya okunamadı veya geçerli bir dışa aktarım değil."), true); return; }
      const order = ["farms", "animals", "tagHistory", "cases", "exams", "plans", "batches", "applications", "events", "labs", "releases", "tank", "visits"];
      const RL = {farms: "İşletmeler", animals: "Hayvanlar", tagHistory: "Küpe geçmişi", cases: "Vakalar", exams: "Muayeneler", plans: "Tedavi planları", batches: "Toplu uygulama", applications: "Uygulamalar", events: "Olaylar", labs: "Laboratuvar", releases: "Serbest bırakma", tank: "Tank sütü", visits: "Saha ziyareti"};
      const sum = {added: 0, existing: 0, problems: []};
      out.innerHTML = `<p class="lv-muted lv-pad">${T("Yükleniyor")}…</p>`;
      try {
        for (const set of order) {
          const rows = Array.isArray(dump.data[set]) ? dump.data[set] : [];
          // Parçalar 400 KB sınırının altında tutulur; sıra korunur (önce işletme, sonra hayvan, sonra bağlı kayıtlar).
          for (let i = 0; i < rows.length;) {
            let part = [], size = 0;
            while (i < rows.length && part.length < 500) { const n = JSON.stringify(rows[i]).length; if (part.length && size + n > 300000) break; part.push(rows[i]); size += n; i++; }
            const r = await post({op: "data.restore", set, rows: part});
            sum.added += r.added; sum.existing += r.existing; sum.problems.push(...r.problems.map(x => `${T(RL[set])} · ${T("Satır")} ${x.row}: ${T(x.msg.split(": ")[0])}${x.msg.includes(": ") ? ": " + x.msg.split(": ")[1] : ""}`));
            out.innerHTML = `<p class="lv-muted lv-pad">${T("Yükleniyor")}… ${T(RL[set])} ${i}/${rows.length}</p>`;
          }
        }
        out.innerHTML = `<p class="lv-pad"><b>${sum.added}</b> ${T("kayıt eklendi")} · <b>${sum.existing}</b> ${T("zaten vardı")} · <b>${sum.problems.length}</b> ${T("sorun")}</p>` +
          (sum.problems.length ? `<ul class="lv-pad">${sum.problems.slice(0, 50).map(x => `<li>${esc(x)}</li>`).join("")}</ul>` : "");
        toast(T("Geri yükleme tamamlandı."));
      } catch (x) { out.innerHTML = `<p class="lv-pad">${esc(x.message)}</p>`; toast(x.message, true); }
    });
    body.querySelector("[data-export]").onclick = async () => { const x = await get({view: "export"}); const u = URL.createObjectURL(new Blob([JSON.stringify(x, null, 1)], {type: "application/json"})); const l = Object.assign(document.createElement("a"), {href: u, download: `vetzimo-buyukbas-${today()}.json`}); document.body.append(l); l.click(); l.remove(); setTimeout(() => URL.revokeObjectURL(u), 5000); };
  }

  /* Sürü Zekâsı: ayrı modül, yalnız açıldığında yüklenir. */
  const herdView = kind => async () => {
    const m = await import("./livestock-herd.js?v=4");
    await m.herdView(kind, {ctx, get, post, body, T, esc, ask, modal, card, chip, empty, fmtD, fmtDT, go, toast, icon, countUp, render, canWrite, farms, eventForm, when, nowLocal, today, opKey, id, root, form, dlg, KINDS, SPECIES, EXIT_REASONS, qs, branch});
  };
  /* Çiftlik yönetimi: ekip, bildirim, rasyon, hesap, belge, sayım, risk, mera — ayrı modül, yalnız açıldığında yüklenir. */
  const farmView = async () => {
    const m = await import("./livestock-farm.js?v=4");
    await m.farmView({ctx, get, post, body, T, esc, ask, modal, card, chip, empty, fmtD, fmtDT, go, toast, icon, countUp, render, canWrite, farms, eventForm, when, nowLocal, today, opKey, id, root, form, dlg, KINDS, SPECIES, EXIT_REASONS, qs, branch});
  };
  /* Formlar ve çıktılar: resmî belgeler, sürü çizelgeleri, klinik formları — ayrı modül, yalnız açıldığında yüklenir. */
  const formsView = async () => {
    const m = await import("./livestock-forms.js?v=1");
    await m.formsView({ctx, get, post, body, T, esc, ask, modal, card, chip, empty, fmtD, fmtDT, go, toast, icon, countUp, render, canWrite, farms, eventForm, when, nowLocal, today, opKey, id, root, form, dlg, KINDS, SPECIES, EXIT_REASONS, qs, branch});
  };
  const views = {"": viewSummary, formlar: formsView, ciftlik: farmView, isler: herdView("isler"), tarama: herdView("tarama"), zeka: herdView("zeka"), hayvanlar: viewAnimals, hayvan: viewAnimal, isletmeler: viewFarms, isletme: viewFarm, toplu: viewBatches, parti: viewBatch, ureme: viewRepro, lab: viewLabs, ziyaret: viewVisits, rapor: viewReports, ayarlar: viewSettings};
  async function render() {
    if (!root.isConnected) return;
    try { await (views[sub] || viewSummary)(); } catch (e) { fail(e); }
  }
  render();
}
