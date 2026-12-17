// Muhasebe sayfaları: Borçlular (toplu alacak takibi), Giderler (kategorili gider defteri) ve Gelir-Gider Analizi (ciro / kârlılık).
// - Borçlular ve gider listesi tarayıcıdaki güncel klinik verisinden hesaplanır (açık bakiyeli satışlar ve tüm kasa hareketleri
//   arşive taşınmaz, bu yüzden liste eksiksizdir). Gelir-Gider analizi sunucudaki İşletme analizinden (arşiv dahil) gelir.
// - Gider girişi her zaman sunucudan yapılır (/api/expense-book/entry): kayıt tek satır eklenir, kişinin şubesi sunucuda belirlenir,
//   aynı istek kimliği ikinci satır açmaz. Kasa ve Muhasebe izni olmayan personel yalnız formu ve kendi son girişlerini görür.
// - Tüm kullanıcı verisi esc() ile yazılır; tutarlar kuruş cinsinden hesaplanır.
import {workbook} from "./xlsx.js";

// Sunucudaki ExpenseBook::GROUPS ile birebir aynı (tests/expense-book.php denetler).
export const GROUPS = [
  ["Sabit giderler", ["Kira", "Aidat / site gideri", "İşyeri sigortası", "Kredi / leasing taksiti", "Yazılım ve abonelikler"]],
  ["Faturalar", ["Elektrik", "Su", "Doğalgaz", "İnternet", "Telefon / GSM", "Isınma yakıtı (kömür, odun, fuel-oil)"]],
  ["Personel", ["Maaş", "SGK primi", "Muhtasar ve stopaj", "Prim / ikramiye", "Yemek", "Servis / ulaşım", "Eğitim ve kongre", "İş kıyafeti"]],
  ["Araç", ["Yakıt (araç)", "Araç bakım / onarım", "Lastik", "Otopark / köprü / otoyol", "MTV ve muayene", "Araç sigortası (kasko / trafik)"]],
  ["Resmi ve mali", ["Muhasebe / mali müşavir", "Vergi (KDV, geçici vergi)", "Belediye / ruhsat harçları", "Meslek odası aidatı", "Noter ve harçlar", "Banka ve POS komisyonu"]],
  ["Klinik işletme", ["Tıbbi sarf malzeme", "Laboratuvar dış hizmet", "Tıbbi atık bertarafı", "Temizlik", "Cihaz bakım ve kalibrasyon", "Kırtasiye ve baskı", "Mutfak / çay-kahve", "Tedarikçi faturası ödemesi"]],
  ["Pazarlama", ["Reklam (internet / sosyal medya)", "Basılı reklam / tabela", "Web sitesi ve alan adı", "Sponsorluk / etkinlik"]],
  ["Bina ve demirbaş", ["Tadilat / onarım", "Demirbaş alımı", "Güvenlik / alarm"]],
  ["Diğer", ["Diğer gider"]],
];
export const INCOME = ["Diğer gelir", "Kira geliri", "Faiz / kur geliri", "Teşvik / hibe", "İade / tazminat"];
const METHODS = ["Nakit", "Kart", "Havale", "Diğer"];
const GKEY = {"Sabit giderler": "g1", "Faturalar": "g2", "Personel": "g3", "Araç": "g4", "Resmi ve mali": "g5", "Klinik işletme": "g6", "Pazarlama": "g7", "Bina ve demirbaş": "g8", "Diğer": "g9", "Sınıflandırılmamış": "g0", "Gelir": "gi"};
const GHINT = {"Sabit giderler": "Kira, aidat, sigorta, kredi", "Faturalar": "Elektrik, su, doğalgaz, internet", "Personel": "Maaş, SGK, yemek, servis", "Araç": "Yakıt, bakım, lastik, otoyol",
  "Resmi ve mali": "Muhasebe, vergi, harç, POS", "Klinik işletme": "Sarf, laboratuvar, atık, temizlik", "Pazarlama": "Reklam, tabela, web", "Bina ve demirbaş": "Tadilat, demirbaş, güvenlik", "Diğer": "Sınıfa girmeyen giderler"};
const groupOf = c => { for (const [g, l] of GROUPS) if (l.includes(c)) return g; return INCOME.includes(c) ? "Gelir" : ""; };
const BUCKETS = [["0-30", "0–30 gün"], ["31-60", "31–60 gün"], ["61-90", "61–90 gün"], ["90+", "90+ gün"]];
const bucketOf = d => d <= 30 ? "0-30" : d <= 60 ? "31-60" : d <= 90 ? "61-90" : "90+";
const rid = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, "0")).join("");
const esc = s => String(s ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"})[c]);
const store = {get(k, d) { try { return JSON.parse(sessionStorage.getItem("vz-acc-" + k)) ?? d; } catch { return d; } }, set(k, v) { try { sessionStorage.setItem("vz-acc-" + k, JSON.stringify(v)); } catch {} }};

export function mountAccounting(root, ctx) {
  if (!document.querySelector("link[data-acc-css]")) {
    const l = document.createElement("link"); l.rel = "stylesheet"; l.href = "/accounting.css?v=2"; l.dataset.accCss = "1"; document.head.append(l);
  }
  const t = (s, v = {}) => String(ctx.tr(s)).replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
  const lang = document.documentElement.lang || "tr-TR";
  const nf = new Intl.NumberFormat(lang, {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const nf0 = new Intl.NumberFormat(lang, {maximumFractionDigits: 0});
  const tl = k => nf.format((k || 0) / 100) + " ₺";
  const tlShort = k => { const v = (k || 0) / 100, a = Math.abs(v); return a >= 1e6 ? nf.format(v / 1e6).replace(/[.,]00$/, "") + " " + t("mn") + " ₺" : a >= 1e4 ? nf0.format(v / 1e3) + " " + t("bin") + " ₺" : nf0.format(v) + " ₺"; };
  const pct = (a, b) => b ? Math.round(a * 1000 / b) / 10 : 0;
  const dfmt = d => { if (!d) return "—"; try { return new Date(d + "T12:00:00").toLocaleDateString(lang, {day: "numeric", month: "short", year: "numeric"}); } catch { return d; } };
  const mname = (m, style = "long") => { try { return new Date(m + "-15T12:00:00").toLocaleDateString(lang, {month: style, year: style === "long" ? "numeric" : undefined}); } catch { return m; } };
  const days = (a, b) => Math.max(0, Math.round((Date.parse(b + "T12:00:00") - Date.parse(a + "T12:00:00")) / 864e5));
  const today = ctx.today();
  const cents = x => ctx.cents(x);
  const page = ctx.page;
  root.classList.add("acc-page");
  root.dataset.accPage = page;

  const kpi = (label, value, sub = "", cls = "") => `<div class="acc-kpi ${cls}"><span>${esc(t(label))}</span><b>${esc(value)}</b>${sub ? `<small>${esc(sub)}</small>` : ""}</div>`;
  const hero = (title, sub, actions = "", stats = "") => `<header class="acc-hero"><div class="acc-hero-text"><span class="acc-eyebrow">${esc(t("MUHASEBE"))}</span><h1>${esc(t(title))}</h1><p>${esc(sub)}</p>${actions ? `<div class="acc-hero-actions">${actions}</div>` : ""}</div>${stats ? `<div class="acc-hero-stats">${stats}</div>` : ""}</header>`;
  const button = (text, attrs = "", cls = "") => `<button type="button" class="acc-btn ${cls}" ${attrs}>${esc(t(text))}</button>`;
  const download = (name, sheets) => {
    const url = URL.createObjectURL(new Blob([workbook(sheets)], {type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"}));
    const a = document.createElement("a"); a.href = url; a.download = name + "-" + today + ".xlsx"; document.body.append(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 2000);
  };
  const pager = (total, pageNo, size, attr) => {
    const pages = Math.max(1, Math.ceil(total / size)); if (pages < 2) return "";
    const nums = new Set([1, pages, pageNo - 1, pageNo, pageNo + 1].filter(n => n >= 1 && n <= pages));
    let last = 0, out = "";
    for (const n of [...nums].sort((a, b) => a - b)) { if (n - last > 1) out += `<span class="acc-gap">…</span>`; out += `<button type="button" class="acc-pg ${n === pageNo ? "on" : ""}" ${attr}="${n}" ${n === pageNo ? 'aria-current="page"' : ""}>${n}</button>`; last = n; }
    return `<nav class="acc-pager" aria-label="${esc(t("Sayfalar"))}">${out}</nav>`;
  };

  if (page === "borclular") return debtors();
  if (page === "giderler") return expenses();
  if (page === "gelir-gider") return analysis();
  if (page === "alacaklar") return receivables();

  // ───────────────────────── Borçlular ─────────────────────────
  function debtorRows() {
    const D = ctx.data, col = new Map(), lastPay = new Map(), saleClient = new Map();
    for (const s of D.sales()) saleClient.set(s.id, s.client);
    for (const c of D.collections()) {
      if (c.sale) col.set(c.sale, (col.get(c.sale) || 0) + cents(c.amount));
      const cl = saleClient.get(c.sale); if (cl && (!lastPay.get(cl) || String(c.date) > lastPay.get(cl))) lastPay.set(cl, String(c.date || ""));
    }
    const by = new Map();
    for (const s of D.sales()) {
      if (!s.client || s.status === "İptal") continue;
      if (cents(s.paid) > 0 && (!lastPay.get(s.client) || String(s.date) > lastPay.get(s.client))) lastPay.set(s.client, String(s.date || ""));
      const rem = cents(s.amount) - cents(s.paid) - (col.get(s.id) || 0);
      const d = by.get(s.client) || {client: s.client, cents: 0, open: [], credit: 0};
      d.cents += rem; if (rem > 0) d.open.push({id: s.id, date: String(s.date || ""), detail: s.detail || "", patient: s.patient || "", amount: cents(s.amount), paid: cents(s.amount) - rem, rem});
      by.set(s.client, d);
    }
    const out = [];
    for (const d of by.values()) {
      if (d.cents <= 0) continue;
      // Fazla ödenmiş satışların alacağı en eski açık satıştan düşülür (ilk giren ilk kapanır); yaş dilimleri buna göre.
      d.open.sort((a, b) => a.date.localeCompare(b.date));
      let credit = d.open.reduce((x, o) => x + o.rem, 0) - d.cents;
      const aging = {"0-30": 0, "31-60": 0, "61-90": 0, "90+": 0};
      for (const o of d.open) { const use = Math.min(credit, o.rem); credit -= use; o.left = o.rem - use; o.age = days(o.date || today, today); if (o.left > 0) aging[bucketOf(o.age)] += o.left; }
      const live = d.open.filter(o => o.left > 0), c = ctx.client(d.client);
      const oldest = live[0]?.date || "";
      out.push({client: d.client, name: c?.name || d.client, phone: c?.phone || "", cents: d.cents, open: live, count: live.length, oldest, age: oldest ? days(oldest, today) : 0,
        bucket: oldest ? bucketOf(days(oldest, today)) : "0-30", aging, last: lastPay.get(d.client) || ""});
    }
    return out;
  }
  function debtors() {
    const st = store.get("debt", {q: "", bucket: "", min: "", sort: "amount", size: 25, page: 1});
    const open = new Set();
    let rows = debtorRows();
    const draw = () => {
      const total = rows.reduce((a, r) => a + r.cents, 0), aging = {"0-30": 0, "31-60": 0, "61-90": 0, "90+": 0};
      for (const r of rows) for (const k in aging) aging[k] += r.aging[k];
      const openSales = rows.reduce((a, r) => a + r.count, 0), maxAge = rows.reduce((a, r) => Math.max(a, r.age), 0);
      const top10 = [...rows].sort((a, b) => b.cents - a.cents).slice(0, 10).reduce((a, r) => a + r.cents, 0);
      const q = st.q.trim().toLocaleLowerCase(lang), min = Math.round(parseFloat(String(st.min).replace(",", ".")) * 100) || 0;
      let list = rows.filter(r => (!q || r.name.toLocaleLowerCase(lang).includes(q) || r.phone.replace(/\D/g, "").includes(q.replace(/\D/g, "") || "§")) && (!st.bucket || r.bucket === st.bucket) && r.cents >= min);
      const sorters = {amount: (a, b) => b.cents - a.cents, age: (a, b) => b.age - a.age || b.cents - a.cents, name: (a, b) => a.name.localeCompare(b.name, lang), last: (a, b) => (a.last || "0").localeCompare(b.last || "0")};
      list.sort(sorters[st.sort] || sorters.amount);
      const filteredTotal = list.reduce((a, r) => a + r.cents, 0);
      const pages = Math.max(1, Math.ceil(list.length / st.size)); st.page = Math.min(st.page, pages);
      const view = list.slice((st.page - 1) * st.size, st.page * st.size);
      const stats = kpi("Toplam alacak", tl(total), t("{n} müşteri", {n: rows.length})) + kpi("Ortalama borç", tl(rows.length ? Math.round(total / rows.length) : 0)) +
        kpi("90 günü geçen", tl(aging["90+"]), "%" + pct(aging["90+"], total), aging["90+"] ? "is-bad" : "") + kpi("Açık satış", nf0.format(openSales), t("En eski {n} gün", {n: maxAge}));
      const actions = (ctx.canDebt() ? button("Borç Hatırlatma", 'data-acc-go="borc-hatirlatma"', "on-hero") : "") + button("Excel'e aktar", "data-acc-xlsx", "on-hero");
      const bar = BUCKETS.map(([k, l]) => aging[k] ? `<span class="acc-age a${k.replace(/\W/g, "")}" style="flex:${aging[k]}" title="${esc(t(l))}: ${esc(tl(aging[k]))}"></span>` : "").join("");
      root.innerHTML = hero("Borçlular", t("Açık bakiyesi olan tüm müşteriler · {b}", {b: ctx.branchName()}), actions, stats) +
        `<section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Borç yaşlandırma"))}</h2><small>${esc(t("İlk 10 borçlu toplam alacağın %{p}'ini oluşturuyor.", {p: pct(top10, total)}))}</small></div>
        ${total ? `<div class="acc-agebar" role="img" aria-label="${esc(t("Borç yaşlandırma"))}">${bar}</div>` : ""}
        <div class="acc-legend">${BUCKETS.map(([k, l]) => `<button type="button" class="acc-leg ${st.bucket === k ? "on" : ""}" data-acc-bucket="${k}"><i class="acc-dot a${k.replace(/\W/g, "")}"></i><span>${esc(t(l))}</span><b>${esc(tl(aging[k]))}</b><small>%${pct(aging[k], total)}</small></button>`).join("")}</div></section>
        <section class="acc-card"><div class="acc-filters">
          <label class="acc-f grow"><span>${esc(t("Ara"))}</span><input type="search" data-acc-q value="${esc(st.q)}" placeholder="${esc(t("Müşteri adı veya telefon"))}"></label>
          <label class="acc-f"><span>${esc(t("Yaş dilimi"))}</span><select data-acc-bucket-sel><option value="">${esc(t("Tümü"))}</option>${BUCKETS.map(([k, l]) => `<option value="${k}" ${st.bucket === k ? "selected" : ""}>${esc(t(l))}</option>`).join("")}</select></label>
          <label class="acc-f"><span>${esc(t("En az borç (₺)"))}</span><input inputmode="decimal" data-acc-min value="${esc(st.min)}" placeholder="0"></label>
          <label class="acc-f"><span>${esc(t("Sırala"))}</span><select data-acc-sort>${[["amount", "Borç (büyükten küçüğe)"], ["age", "En eski borç"], ["last", "En uzun süredir ödeme yapmayan"], ["name", "Ada göre"]].map(([v, l]) => `<option value="${v}" ${st.sort === v ? "selected" : ""}>${esc(t(l))}</option>`).join("")}</select></label>
        </div>
        <p class="acc-sum">${esc(t("{n} borçlu · toplam {s}", {n: list.length, s: tl(filteredTotal)}))}</p>
        ${list.length ? `<div class="acc-table-wrap"><table data-paged="1" class="acc-table acc-debt"><thead><tr><th>${esc(t("Müşteri"))}</th><th class="num">${esc(t("Bakiye"))}</th><th class="num">${esc(t("Açık satış"))}</th><th>${esc(t("En eski borç"))}</th><th>${esc(t("Son ödeme"))}</th><th><span class="sr">${esc(t("İşlemler"))}</span></th></tr></thead><tbody>
        ${view.map(r => `<tr class="${open.has(r.client) ? "is-open" : ""}"><td data-l="${esc(t("Müşteri"))}"><button type="button" class="acc-link" data-go="owner/${esc(r.client)}">${esc(r.name)}</button>${r.phone ? `<small>${esc(r.phone)}</small>` : ""}</td>
          <td class="num strong" data-l="${esc(t("Bakiye"))}">${esc(tl(r.cents))}</td><td class="num" data-l="${esc(t("Açık satış"))}">${r.count}</td>
          <td data-l="${esc(t("En eski borç"))}">${esc(dfmt(r.oldest))} <span class="acc-badge a${r.bucket.replace(/\W/g, "")}">${esc(t("{n} gün", {n: r.age}))}</span></td>
          <td data-l="${esc(t("Son ödeme"))}">${r.last ? esc(dfmt(r.last)) + `<small>${esc(t("{n} gün önce", {n: days(r.last, today)}))}</small>` : `<span class="acc-muted">${esc(t("Ödeme yok"))}</span>`}</td>
          <td class="acc-act"><button type="button" class="acc-btn small" data-acc-toggle="${esc(r.client)}" aria-expanded="${open.has(r.client)}">${esc(t(open.has(r.client) ? "Gizle" : "Satışlar"))}</button></td></tr>
          ${open.has(r.client) ? `<tr class="acc-sub"><td colspan="6"><div class="acc-sales">${r.open.map(o => `<div class="acc-sale"><div><b>${esc(o.detail || t("Satış"))}</b><small>${esc(dfmt(o.date))}${o.patient && ctx.patient(o.patient) ? " · " + esc(ctx.patient(o.patient).name) : ""} · ${esc(t("{n} gün", {n: o.age}))}</small></div>
            <div class="acc-sale-n"><span>${esc(t("Tutar"))} <b>${esc(tl(o.amount))}</b></span><span>${esc(t("Ödenen"))} <b>${esc(tl(o.paid))}</b></span><span class="due">${esc(t("Kalan"))} <b>${esc(tl(o.left))}</b></span></div>
            ${ctx.canCollect() ? `<button type="button" class="acc-btn small primary" data-edit="collections" data-link="${esc(o.id)}">${esc(t("Tahsilat al"))}</button>` : ""}</div>`).join("")}</div></td></tr>` : ""}`).join("")}
        </tbody></table></div>${pager(list.length, st.page, st.size, "data-acc-page")}` : `<div class="acc-empty"><b>${esc(t(rows.length ? "Filtreye uyan borçlu yok." : "Açık bakiyesi olan müşteri yok."))}</b><span>${esc(t(rows.length ? "Filtreleri temizleyip tekrar deneyin." : "Tüm satışların tahsilatı tamamlanmış görünüyor."))}</span></div>`}
        </section>`;
      store.set("debt", st);
      root._accList = list;
    };
    root.addEventListener("input", e => {
      if (e.target.matches("[data-acc-q]")) { st.q = e.target.value; st.page = 1; const pos = e.target.selectionStart; draw(); const n = root.querySelector("[data-acc-q]"); n.focus(); try { n.setSelectionRange(pos, pos); } catch {} }
    });
    root.addEventListener("change", e => {
      if (e.target.matches("[data-acc-bucket-sel]")) { st.bucket = e.target.value; st.page = 1; draw(); }
      if (e.target.matches("[data-acc-min]")) { st.min = e.target.value; st.page = 1; draw(); }
      if (e.target.matches("[data-acc-sort]")) { st.sort = e.target.value; st.page = 1; draw(); }
    });
    root.addEventListener("click", e => {
      const b = e.target.closest("button"); if (!b) return;
      if (b.dataset.accToggle) { open.has(b.dataset.accToggle) ? open.delete(b.dataset.accToggle) : open.add(b.dataset.accToggle); draw(); }
      else if (b.dataset.accBucket) { st.bucket = st.bucket === b.dataset.accBucket ? "" : b.dataset.accBucket; st.page = 1; draw(); }
      else if (b.dataset.accPage) { st.page = Number(b.dataset.accPage); draw(); root.scrollIntoView({block: "start"}); }
      else if (b.dataset.accGo) ctx.go(b.dataset.accGo);
      else if (b.hasAttribute("data-acc-xlsx")) download("borclular", [{name: t("Borçlular"), headers: [t("Müşteri"), t("Telefon"), t("Bakiye (TL)"), t("Açık satış"), t("En eski borç"), t("Gün"), "0–30", "31–60", "61–90", "90+", t("Son ödeme")],
        rows: (root._accList || []).map(r => [r.name, r.phone, r.cents / 100, r.count, r.oldest, r.age, r.aging["0-30"] / 100, r.aging["31-60"] / 100, r.aging["61-90"] / 100, r.aging["90+"] / 100, r.last])},
        {name: t("Açık satışlar"), headers: [t("Müşteri"), t("Tarih"), t("Açıklama"), t("Tutar (TL)"), t("Ödenen (TL)"), t("Kalan (TL)"), t("Gün")],
        rows: (root._accList || []).flatMap(r => r.open.map(o => [r.name, o.date, o.detail, o.amount / 100, o.paid / 100, o.left / 100, o.age]))}]);
    });
    draw();
  }

  // ───────────────────────── Giderler ─────────────────────────
  function expenses() {
    const canView = ctx.canView();
    const st = store.get("exp", {tab: "entry", month: today.slice(0, 7), group: "", cat: "", method: "", q: "", source: "", page: 1});
    // Bildirim / e-posta bağlantıları: #giderler/fatura/<id> ve #giderler/vadesi-yaklasanlar
    const hp = location.hash.replace(/^#/, "").split("/");
    let focus = "";
    if (hp[0] === "giderler" && hp[1] === "fatura") { st.tab = "invoices"; focus = hp[2] || ""; }
    else if (hp[0] === "giderler" && hp[1] === "vadesi-yaklasanlar") st.tab = "due";
    else if (hp[0] === "giderler" && hp[1] === "tedarikci-faturalari") st.tab = "invoices";
    if (!canView) st.tab = "entry";
    const form = {group: "", category: "", recur: null};
    let mine = {own: [], branches: []}, busy = false, pendingReq = rid();
    const load = async () => {
      try { const r = await ctx.fetch("/api/expense-book"); const d = await r.json(); if (r.ok) mine = d; } catch {}
      if (st.tab === "entry") draw();
    };
    const allRows = () => ctx.data.expenses().map(r => ({...r, cat: r.category || "", grp: r.type === "Gelir" ? "Gelir" : (r.category ? groupOf(r.category) || "Diğer" : "Sınıflandırılmamış"), c: cents(r.amount)}));
    const monthAdd = (m, n) => { const d = new Date(m + "-15T12:00:00"); d.setMonth(d.getMonth() + n); return d.toISOString().slice(0, 7); };
    const draw = () => {
      const rows = canView ? allRows() : [];
      const inMonth = m => rows.filter(r => r.type !== "Gelir" && String(r.date).startsWith(m));
      const cur = inMonth(st.month), prev = inMonth(monthAdd(st.month, -1));
      const sum = a => a.reduce((x, r) => x + r.c, 0);
      const total = sum(cur), prevTotal = sum(prev);
      const byGroup = new Map(); for (const r of cur) byGroup.set(r.grp, (byGroup.get(r.grp) || 0) + r.c);
      const topGroup = [...byGroup.entries()].sort((a, b) => b[1] - a[1])[0];
      const staff = cur.filter(r => r.source === "Personel girişi").length;
      const dayCount = st.month === today.slice(0, 7) ? Number(today.slice(8, 10)) : new Date(Number(st.month.slice(0, 4)), Number(st.month.slice(5, 7)), 0).getDate();
      const change = prevTotal ? Math.round((total - prevTotal) * 1000 / prevTotal) / 10 : null;
      const stats = canView ? kpi("Bu dönem gider", tl(total), mname(st.month)) + kpi("Önceki aya göre", change == null ? "—" : (change > 0 ? "+" : "") + change + "%", tl(prevTotal), change > 0 ? "is-bad" : change < 0 ? "is-ok" : "") +
        kpi("Günlük ortalama", tl(dayCount ? Math.round(total / dayCount) : 0)) + kpi("En büyük grup", topGroup ? t(topGroup[0]) : "—", topGroup ? "%" + pct(topGroup[1], total) : "") : "";
      const tabs = canView ? [["entry", "Gider gir"], ["list", "Gider listesi"], ["invoices", "Tedarikçi faturaları"], ["due", "Vadesi yaklaşanlar"], ["summary", "Kategori özeti"], ["recurring", "Tekrarlayan giderler"]] : [["entry", "Gider gir"]];
      const monthPicker = canView && !["entry", "invoices", "due"].includes(st.tab) ? `<label class="acc-f on-hero"><span>${esc(t("Dönem"))}</span><input type="month" data-acc-month value="${esc(st.month)}" max="${today.slice(0, 7)}"></label>` : "";
      root.innerHTML = hero("Giderler", canView ? t("Kira, fatura, personel, araç ve tüm işletme giderleri · {b}", {b: ctx.branchName()}) : t("Yaptığınız harcamayı kategorisiyle girin; yöneticiniz onaylı kayıtlarda görür."), monthPicker, stats) +
        `<nav class="acc-tabs" role="tablist">${tabs.map(([k, l]) => `<button type="button" role="tab" class="acc-tab ${st.tab === k ? "on" : ""}" aria-selected="${st.tab === k}" data-acc-tab="${k}">${esc(t(l))}</button>`).join("")}</nav>
        <div class="acc-panel">${st.tab === "list" ? listView(rows) : st.tab === "summary" ? summaryView(rows) : st.tab === "recurring" ? recurringView(rows) : st.tab === "invoices" || st.tab === "due" ? `<div data-acc-due></div>` : entryView()}</div>`;
      store.set("exp", st);
      if (st.tab === "entry") wireForm();
      if (st.tab === "invoices" || st.tab === "due") { dueBook(root.querySelector("[data-acc-due]"), st.tab === "due" ? "upcoming" : "payable", focus); focus = ""; }
    };
    function entryView() {
      const g = form.group, cats = g ? (GROUPS.find(x => x[0] === g)?.[1] || []) : [];
      const dealer = ctx.isDealer() && (mine.branches || []).length > 1;
      const minDate = canView ? "" : new Date(Date.parse(today + "T12:00:00") - 31 * 864e5).toISOString().slice(0, 10);
      const own = (mine.own || []).slice(0, 12);
      const brs = mine.branches || [], ownBranch = o => { if (brs.length < 2) return ""; const b = brs.find(x => x.id === (o.site || o.branch)); return b ? " · " + esc(b.name) : ""; };
      const r = form.recur || {};
      return `<div class="acc-entry"><section class="acc-card"><div class="acc-card-head"><h2>${esc(t("1. Gider grubunu seçin"))}</h2></div>
        <div class="acc-groups">${GROUPS.map(([name]) => `<button type="button" class="acc-group ${GKEY[name]} ${g === name ? "on" : ""}" data-acc-group="${esc(name)}" aria-pressed="${g === name}"><b>${esc(t(name))}</b><small>${esc(t(GHINT[name]))}</small></button>`).join("")}</div>
        ${g ? `<div class="acc-card-head"><h2>${esc(t("2. Kategori"))}</h2></div><div class="acc-cats">${cats.map(c => `<button type="button" class="acc-chip ${form.category === c ? "on" : ""}" data-acc-cat="${esc(c)}" aria-pressed="${form.category === c}">${esc(t(c))}</button>`).join("")}</div>` : ""}
        </section>
        <form class="acc-card acc-form" data-acc-form ${form.category ? "" : "hidden"} novalidate>
          <div class="acc-card-head"><h2>${esc(t("3. Tutar ve ayrıntılar"))}</h2><span class="acc-pill ${GKEY[g] || ""}">${esc(t(form.category || ""))}</span></div>
          <div class="acc-grid">
            <label class="acc-f"><span>${esc(t("Tutar (₺)"))} *</span><input name="amount" inputmode="decimal" required placeholder="0,00" autocomplete="off" value="${esc(r.amount || "")}"></label>
            <label class="acc-f"><span>${esc(t("Ödeme tarihi"))} *</span><input name="date" type="date" required value="${today}" max="${today}" ${minDate ? `min="${minDate}"` : ""}></label>
            <label class="acc-f"><span>${esc(t("Ödeme yöntemi"))}</span><select name="method">${METHODS.map(m => `<option value="${m}" ${(r.method || "Nakit") === m ? "selected" : ""}>${esc(t(m))}</option>`).join("")}</select></label>
            ${dealer ? `<label class="acc-f"><span>${esc(t("Şube"))} *</span><select name="branch" required>${mine.branches.map(b => `<option value="${esc(b.id)}" ${b.id === ctx.branch() ? "selected" : ""}>${esc(b.name || b.id)}</option>`).join("")}</select></label>` : ""}
            <label class="acc-f wide"><span>${esc(t("Açıklama"))}</span><input name="detail" maxlength="160" placeholder="${esc(t("Örn. Aralık ayı kirası"))}" value="${esc(r.detail || "")}"></label>
            <label class="acc-f"><span>${esc(t("Firma / kişi"))}</span><input name="vendor" maxlength="80" placeholder="${esc(t("Ödeme yapılan"))}" value="${esc(r.vendor || "")}"></label>
            <label class="acc-f"><span>${esc(t("Fatura / belge no"))}</span><input name="docNo" maxlength="40"></label>
            <label class="acc-f"><span>${esc(t("KDV oranı"))}</span><select name="vatRate"><option value="">${esc(t("Belirtilmedi"))}</option>${["0", "1", "10", "20"].map(v => `<option value="${v}" ${r.vatRate === v ? "selected" : ""}>%${v}</option>`).join("")}</select></label>
            <label class="acc-f"><span>${esc(t("Ait olduğu dönem"))}</span><input name="period" type="month" max="${today.slice(0, 7)}" value="${esc(r.period || "")}"></label>
            ${form.category === "Yakıt (araç)" || g === "Araç" ? `<label class="acc-f"><span>${esc(t("Plaka"))}</span><input name="plate" maxlength="12" autocapitalize="characters" value="${esc(r.plate || "")}"></label>` : ""}
            ${form.category === "Yakıt (araç)" ? `<label class="acc-f"><span>${esc(t("Litre"))}</span><input name="liters" inputmode="decimal"></label><label class="acc-f"><span>${esc(t("Kilometre"))}</span><input name="km" inputmode="numeric"></label>` : ""}
            ${g === "Personel" ? `<label class="acc-f"><span>${esc(t("Personel"))}</span><input name="person" maxlength="80" placeholder="${esc(t("İlgili personel (isteğe bağlı)"))}" value="${esc(r.person || "")}"></label>` : ""}
          </div>
          <label class="acc-check"><input type="checkbox" name="recurring" ${r.recurring ? "checked" : ""}> <span>${esc(t("Her ay tekrarlanan gider (hatırlatma listesine eklenir)"))}</span></label>
          <p class="acc-error" data-acc-err role="alert" hidden></p>
          <div class="acc-form-foot"><button type="button" class="acc-btn" data-acc-reset>${esc(t("Temizle"))}</button><button type="submit" class="acc-btn primary" ${busy ? "disabled" : ""}>${esc(t(busy ? "Kaydediliyor…" : "Gideri kaydet"))}</button></div>
        </form>
        <section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Son girişlerim"))}</h2><small>${esc(t("Son {n} gün", {n: mine.ownDays || 60}))}</small></div>
        ${own.length ? `<ul class="acc-own">${own.map(o => `<li><span class="acc-dot ${GKEY[o.group] || "g0"}"></span><div><b>${esc(t(o.category || ""))}</b><small>${esc(dfmt(o.date))} · ${esc(t(o.method || ""))}${o.vendor ? " · " + esc(o.vendor) : ""}${ownBranch(o)}</small></div><strong>${esc(tl(cents(o.amount)))}</strong></li>`).join("")}</ul>` : `<div class="acc-empty small"><span>${esc(t("Henüz gider girmediniz."))}</span></div>`}
        </section></div>`;
    }
    function wireForm() {
      const f = root.querySelector("[data-acc-form]"); if (!f) return;
      f.addEventListener("submit", async e => {
        e.preventDefault(); if (busy) return;
        const err = root.querySelector("[data-acc-err]"), fd = new FormData(f), body = {requestId: pendingReq, category: form.category, type: "Gider"};
        for (const k of ["amount", "date", "method", "branch", "detail", "vendor", "docNo", "vatRate", "period", "plate", "liters", "km", "person"]) if (fd.get(k) != null) body[k] = String(fd.get(k)).trim();
        if (fd.get("recurring")) body.recurring = "Evet";
        if (!body.amount) { err.textContent = t("Tutarı girin."); err.hidden = false; f.amount.focus(); return; }
        busy = true; f.querySelector("[type=submit]").disabled = true; f.querySelector("[type=submit]").textContent = t("Kaydediliyor…");
        try {
          const r = await ctx.fetch("/api/expense-book/entry", {method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify(body)});
          const d = await r.json().catch(() => ({}));
          if (!r.ok) throw Error(d.error ? t(d.error) : t("Gider kaydedilemedi."));
          pendingReq = rid(); form.recur = null;
          ctx.toast(t(d.duplicate ? "Bu gider zaten kaydedilmişti." : "Gider kaydedildi: {c} · {a}", {c: t(form.category), a: tl(cents(body.amount.includes(",") ? body.amount.replace(/\./g, "").replace(",", ".") : body.amount))}));
          if (canView && d.revision) await ctx.refresh(d.revision).catch(() => {});
          busy = false; form.category = ""; await load(); draw();
        } catch (x) {
          busy = false; err.textContent = x.message || t("Gider kaydedilemedi."); err.hidden = false;
          const s = f.querySelector("[type=submit]"); s.disabled = false; s.textContent = t("Gideri kaydet");
        }
      });
      f.addEventListener("input", () => { const err = root.querySelector("[data-acc-err]"); if (err) err.hidden = true; });
      setTimeout(() => f.amount?.focus(), 30);
    }
    function filtered(rows) {
      const q = st.q.trim().toLocaleLowerCase(lang);
      return rows.filter(r => String(r.date).startsWith(st.month) && (!st.group || r.grp === st.group) && (!st.cat || r.cat === st.cat) && (!st.method || r.method === st.method) &&
        (!st.source || (st.source === "staff" ? r.source === "Personel girişi" : r.source !== "Personel girişi")) &&
        (!q || [r.detail, r.vendor, r.docNo, r.createdBy, r.plate, r.person].some(x => String(x || "").toLocaleLowerCase(lang).includes(q))))
        .sort((a, b) => String(b.date).localeCompare(String(a.date)) || String(b.createdAt || "").localeCompare(String(a.createdAt || "")));
    }
    function listView(rows) {
      const list = filtered(rows), size = 25, pages = Math.max(1, Math.ceil(list.length / size)); st.page = Math.min(st.page, pages);
      const view = list.slice((st.page - 1) * size, st.page * size);
      const out = list.filter(r => r.type !== "Gelir").reduce((a, r) => a + r.c, 0), inc = list.filter(r => r.type === "Gelir").reduce((a, r) => a + r.c, 0);
      const catOpts = (st.group ? (GROUPS.find(x => x[0] === st.group)?.[1] || []) : GROUPS.flatMap(x => x[1]));
      return `<section class="acc-card"><div class="acc-filters">
        <label class="acc-f grow"><span>${esc(t("Ara"))}</span><input type="search" data-acc-eq value="${esc(st.q)}" placeholder="${esc(t("Açıklama, firma, belge, giren kişi"))}"></label>
        <label class="acc-f"><span>${esc(t("Grup"))}</span><select data-acc-fgroup><option value="">${esc(t("Tümü"))}</option>${[...GROUPS.map(x => x[0]), "Sınıflandırılmamış", "Gelir"].map(g => `<option value="${esc(g)}" ${st.group === g ? "selected" : ""}>${esc(t(g))}</option>`).join("")}</select></label>
        <label class="acc-f"><span>${esc(t("Kategori"))}</span><select data-acc-fcat><option value="">${esc(t("Tümü"))}</option>${catOpts.map(c => `<option value="${esc(c)}" ${st.cat === c ? "selected" : ""}>${esc(t(c))}</option>`).join("")}</select></label>
        <label class="acc-f"><span>${esc(t("Yöntem"))}</span><select data-acc-fmethod><option value="">${esc(t("Tümü"))}</option>${METHODS.map(m => `<option value="${m}" ${st.method === m ? "selected" : ""}>${esc(t(m))}</option>`).join("")}</select></label>
        <label class="acc-f"><span>${esc(t("Giriş"))}</span><select data-acc-fsource><option value="">${esc(t("Tümü"))}</option><option value="staff" ${st.source === "staff" ? "selected" : ""}>${esc(t("Personel girişi"))}</option><option value="mgr" ${st.source === "mgr" ? "selected" : ""}>${esc(t("Yönetici / kasa"))}</option></select></label>
        </div>
        <div class="acc-sumline"><span>${esc(t("{n} kayıt", {n: list.length}))}</span><span class="bad">${esc(t("Gider"))} <b>${esc(tl(out))}</b></span>${inc ? `<span class="ok">${esc(t("Diğer gelir"))} <b>${esc(tl(inc))}</b></span>` : ""}<button type="button" class="acc-btn small" data-acc-exp-xlsx>${esc(t("Excel'e aktar"))}</button></div>
        ${list.length ? `<div class="acc-table-wrap"><table data-paged="1" class="acc-table"><thead><tr><th>${esc(t("Tarih"))}</th><th>${esc(t("Kategori"))}</th><th>${esc(t("Açıklama"))}</th><th>${esc(t("Firma / kişi"))}</th><th>${esc(t("Yöntem"))}</th><th>${esc(t("Giren"))}</th><th class="num">${esc(t("Tutar"))}</th></tr></thead><tbody>
        ${view.map(r => `<tr><td data-l="${esc(t("Tarih"))}">${esc(dfmt(r.date))}</td><td data-l="${esc(t("Kategori"))}"><span class="acc-pill ${GKEY[r.grp] || "g0"}">${esc(t(r.cat || r.grp))}</span></td>
          <td data-l="${esc(t("Açıklama"))}">${esc(r.cat && String(r.detail || "").startsWith(r.cat + " · ") ? r.detail.slice(r.cat.length + 3) : r.cat === r.detail ? "" : r.detail || "")}${r.plate ? `<small>${esc(r.plate)}${r.liters ? " · " + esc(r.liters) + " L" : ""}${r.km ? " · " + esc(r.km) + " km" : ""}</small>` : ""}${r.docNo ? `<small>${esc(t("Belge"))}: ${esc(r.docNo)}</small>` : ""}</td>
          <td data-l="${esc(t("Firma / kişi"))}">${esc(r.vendor || r.person || "—")}</td><td data-l="${esc(t("Yöntem"))}">${esc(t(r.method || "—"))}</td>
          <td data-l="${esc(t("Giren"))}">${esc(r.createdBy || "—")}${r.source === "Personel girişi" ? `<small class="acc-tag">${esc(t("Personel girişi"))}</small>` : ""}</td>
          <td class="num strong ${r.type === "Gelir" ? "ok" : ""}" data-l="${esc(t("Tutar"))}">${r.type === "Gelir" ? "+" : "−"}${esc(tl(r.c))}</td></tr>`).join("")}
        </tbody></table></div>${pager(list.length, st.page, size, "data-acc-epage")}` : `<div class="acc-empty"><b>${esc(t("Bu dönemde kayıt yok."))}</b><span>${esc(t("Dönemi değiştirin veya Gider gir sekmesinden yeni gider ekleyin."))}</span></div>`}</section>`;
    }
    function summaryView(rows) {
      const months = [...Array(6)].map((_, i) => monthAdd(st.month, i - 5));
      const exp = rows.filter(r => r.type !== "Gelir");
      const cell = new Map(), gsum = new Map(); let total = 0;
      for (const r of exp) {
        const m = String(r.date).slice(0, 7); if (!months.includes(m)) continue;
        const k = r.cat || r.grp; cell.set(k + "|" + m, (cell.get(k + "|" + m) || 0) + r.c);
        if (m === st.month) { gsum.set(r.grp, (gsum.get(r.grp) || 0) + r.c); total += r.c; }
      }
      const prevM = months[4];
      const cats = [...new Set(exp.filter(r => months.includes(String(r.date).slice(0, 7))).map(r => r.cat || r.grp))];
      cats.sort((a, b) => (cell.get(b + "|" + st.month) || 0) - (cell.get(a + "|" + st.month) || 0));
      const groups = [...gsum.entries()].sort((a, b) => b[1] - a[1]), max = groups[0]?.[1] || 1;
      return `<div class="acc-two"><section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Gruplara göre dağılım"))}</h2><small>${esc(mname(st.month))}</small></div>
        ${groups.length ? `<ul class="acc-bars">${groups.map(([g, v]) => `<li><span class="acc-bar-l">${esc(t(g))}</span><span class="acc-bar"><i class="${GKEY[g] || "g0"}" style="width:${Math.max(2, v * 100 / max)}%"></i></span><b>${esc(tl(v))}</b><small>%${pct(v, total)}</small></li>`).join("")}</ul>` : `<div class="acc-empty small"><span>${esc(t("Bu dönemde gider yok."))}</span></div>`}
        </section><section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Öne çıkanlar"))}</h2></div><ul class="acc-insights">${insights(exp, cell, cats, prevM, total)}</ul></section></div>
        <section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Kategori bazında son 6 ay"))}</h2></div>
        ${cats.length ? `<div class="acc-table-wrap"><table data-paged="1" class="acc-table acc-matrix"><thead><tr><th>${esc(t("Kategori"))}</th>${months.map(m => `<th class="num">${esc(mname(m, "short"))}</th>`).join("")}<th class="num">${esc(t("Değişim"))}</th></tr></thead><tbody>
        ${cats.map(c => { const now = cell.get(c + "|" + st.month) || 0, was = cell.get(c + "|" + prevM) || 0, ch = was ? Math.round((now - was) * 100 / was) : null;
          return `<tr><td data-l="${esc(t("Kategori"))}"><span class="acc-dot ${GKEY[groupOf(c) || c] || "g0"}"></span>${esc(t(c))}</td>${months.map(m => `<td class="num" data-l="${esc(mname(m, "short"))}">${cell.get(c + "|" + m) ? esc(tlShort(cell.get(c + "|" + m))) : "<span class=acc-muted>—</span>"}</td>`).join("")}<td class="num ${ch > 0 ? "bad" : ch < 0 ? "ok" : ""}" data-l="${esc(t("Değişim"))}">${ch == null ? "—" : (ch > 0 ? "+" : "") + ch + "%"}</td></tr>`; }).join("")}
        </tbody></table></div>` : `<div class="acc-empty small"><span>${esc(t("Son 6 ayda gider yok."))}</span></div>`}</section>`;
    }
    function insights(exp, cell, cats, prevM, total) {
      const out = [];
      const jumps = cats.map(c => [c, cell.get(c + "|" + st.month) || 0, cell.get(c + "|" + prevM) || 0]).filter(([, n, w]) => w > 0 && n > w * 1.25 && n - w > 50000).sort((a, b) => (b[1] - b[2]) - (a[1] - a[2]));
      for (const [c, n, w] of jumps.slice(0, 3)) out.push(["bad", t("{c} geçen aya göre %{p} arttı ({a} fark).", {c: t(c), p: Math.round((n - w) * 100 / w), a: tl(n - w)})]);
      const fixed = exp.filter(r => String(r.date).startsWith(st.month) && (r.grp === "Sabit giderler" || r.grp === "Personel")).reduce((a, r) => a + r.c, 0);
      if (total) out.push(["info", t("Sabit ve personel giderleri bu dönemin %{p}'i ({a}).", {p: pct(fixed, total), a: tl(fixed)})]);
      const fuel = exp.filter(r => String(r.date).startsWith(st.month) && r.cat === "Yakıt (araç)");
      const liters = fuel.reduce((a, r) => a + (parseFloat(r.liters) || 0), 0);
      if (liters > 0) out.push(["info", t("Araç yakıtı: {l} litre, litre başı ortalama {p}.", {l: nf.format(liters), p: tl(Math.round(fuel.reduce((a, r) => a + r.c, 0) / liters))})]);
      const missing = recurringList(exp).filter(x => !x.done);
      if (missing.length) out.push(["warn", t("{n} tekrarlayan gider bu ay henüz girilmedi.", {n: missing.length})]);
      if (!out.length) out.push(["ok", t("Olağan dışı bir değişim görünmüyor.")]);
      return out.map(([k, s]) => `<li class="${k}">${esc(s)}</li>`).join("");
    }
    function recurringList(exp) {
      const latest = new Map();
      for (const r of exp) if (r.recurring === "Evet" && r.cat) { const k = r.cat + "|" + (r.vendor || ""); const o = latest.get(k); if (!o || String(r.date) > String(o.date)) latest.set(k, r); }
      const month = today.slice(0, 7);
      return [...latest.values()].map(r => ({r, done: exp.some(x => x.cat === r.cat && (x.vendor || "") === (r.vendor || "") && String(x.date).startsWith(month))})).sort((a, b) => Number(a.done) - Number(b.done) || a.r.cat.localeCompare(b.r.cat, lang));
    }
    function recurringView(rows) {
      const list = recurringList(rows.filter(r => r.type !== "Gelir"));
      return `<section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Tekrarlayan giderler"))}</h2><small>${esc(t("Girişte \"Her ay tekrarlanan gider\" işaretlenen kalemler. Bu ay girilmeyenler üstte."))}</small></div>
        ${list.length ? `<ul class="acc-recur">${list.map(({r, done}) => `<li class="${done ? "done" : "due"}"><span class="acc-dot ${GKEY[r.grp] || "g0"}"></span><div><b>${esc(t(r.cat))}${r.vendor ? " · " + esc(r.vendor) : ""}</b><small>${esc(t("Son giriş"))}: ${esc(dfmt(r.date))} · ${esc(tl(r.c))}</small></div>
          <span class="acc-state">${esc(t(done ? "Bu ay girildi" : "Bu ay bekliyor"))}</span>${done ? "" : `<button type="button" class="acc-btn small primary" data-acc-repeat="${esc(r.id)}">${esc(t("Aynısını gir"))}</button>`}</li>`).join("")}</ul>`
        : `<div class="acc-empty"><b>${esc(t("Henüz tekrarlayan gider yok."))}</b><span>${esc(t("Kira, maaş, SGK gibi her ay ödenen kalemleri girerken işaretleyin; burada hatırlatılır."))}</span></div>`}</section>`;
    }
    root.addEventListener("click", e => {
      const b = e.target.closest("button"); if (!b) return;
      if (b.dataset.accTab) { st.tab = b.dataset.accTab; st.page = 1; draw(); }
      else if (b.dataset.accGroup) { form.group = form.group === b.dataset.accGroup ? "" : b.dataset.accGroup; form.category = ""; draw(); }
      else if (b.dataset.accCat) { form.category = b.dataset.accCat; draw(); }
      else if (b.hasAttribute("data-acc-reset")) { form.category = ""; form.recur = null; draw(); }
      else if (b.dataset.accEpage) { st.page = Number(b.dataset.accEpage); draw(); }
      else if (b.dataset.accRepeat) {
        const r = allRows().find(x => x.id === b.dataset.accRepeat); if (!r) return;
        const note = r.cat && String(r.detail || "").startsWith(r.cat + " · ") ? r.detail.slice(r.cat.length + 3) : "";
        form.group = r.grp; form.category = r.cat; form.recur = {amount: nf.format(r.c / 100), method: r.method, vendor: r.vendor, detail: note, vatRate: r.vatRate, plate: r.plate, person: r.person, period: today.slice(0, 7), recurring: true};
        st.tab = "entry"; draw();
      }
      else if (b.hasAttribute("data-acc-exp-xlsx")) {
        const list = filtered(allRows());
        download("giderler-" + st.month, [{name: t("Giderler"), headers: [t("Tarih"), t("Tür"), t("Grup"), t("Kategori"), t("Açıklama"), t("Firma / kişi"), t("Belge no"), t("KDV %"), t("Yöntem"), t("Plaka"), t("Litre"), t("Kilometre"), t("Giren"), t("Kaynak"), t("Tutar (TL)")],
          rows: list.map(r => [r.date, t(r.type), t(r.grp), t(r.cat), r.detail || "", r.vendor || r.person || "", r.docNo || "", r.vatRate || "", t(r.method || ""), r.plate || "", r.liters ? Number(r.liters) : "", r.km ? Number(r.km) : "", r.createdBy || "", t(r.source || ""), (r.type === "Gelir" ? 1 : -1) * r.c / 100])}]);
      }
    });
    root.addEventListener("change", e => {
      const n = e.target;
      if (n.matches("[data-acc-month]")) { st.month = n.value || today.slice(0, 7); st.page = 1; draw(); }
      else if (n.matches("[data-acc-fgroup]")) { st.group = n.value; st.cat = ""; st.page = 1; draw(); }
      else if (n.matches("[data-acc-fcat]")) { st.cat = n.value; st.page = 1; draw(); }
      else if (n.matches("[data-acc-fmethod]")) { st.method = n.value; st.page = 1; draw(); }
      else if (n.matches("[data-acc-fsource]")) { st.source = n.value; st.page = 1; draw(); }
    });
    root.addEventListener("input", e => {
      if (!e.target.matches("[data-acc-eq]")) return;
      st.q = e.target.value; st.page = 1; const pos = e.target.selectionStart; draw(); const n = root.querySelector("[data-acc-eq]"); n.focus(); try { n.setSelectionRange(pos, pos); } catch {}
    });
    draw(); load();
  }

  // ───────────────────────── Vade defteri (Tedarikçi faturaları · Vadesi yaklaşanlar · Alacaklar) ─────────────────────────
  // Ödeme / tahsilat sunucuda tek işlemde kasaya yazılır (tedarikçi ödemesi, gider ya da satış tahsilatı); burada yalnız takip ve işlem ekranı vardır.
  function receivables() {
    const hp = location.hash.replace(/^#/, "").split("/");
    const focus = hp[0] === "alacaklar" && hp[1] && hp[1] !== "yeni" ? hp[1] : "";
    root.innerHTML = hero("Alacaklar", t("Senet, çek, ileri tarihli ödeme ve açık hesap alacakları tek yerde · {b}", {b: ctx.branchName()}), button("Borçlular", 'data-acc-rgo="borclular"', "on-hero") + button("Tahsilatlar", 'data-acc-rgo="collections"', "on-hero")) + `<div data-acc-due></div>`;
    root.addEventListener("click", e => { const b = e.target.closest("[data-acc-rgo]"); if (b) ctx.go(b.dataset.accRgo); });
    dueBook(root.querySelector("[data-acc-due]"), "receivable", focus, hp[1] === "yeni" ? hp[2] || "" : "");
  }

  function dueBook(host, mode, focus = "", newSale = "") {
    if (!host) return;
    const sides = mode === "upcoming" ? ["payable", "receivable"] : [mode];
    const key = "due-" + mode;
    const st = Object.assign({q: "", status: "open", branch: "", kind: "", size: 25, page: 1}, store.get(key, {}));
    if (focus) st.status = "all";
    const open = new Set(focus ? [focus] : []), act = new Map();
    const data = {}, err = {};
    let form = newSale ? {side: "receivable", sale: newSale} : null, busy = false, loaded = false, flash = focus;
    const KINDS = {payable: ["Fatura"], receivable: ["Açık hesap", "İleri tarihli ödeme", "Senet", "Çek"]};
    const METH = ["Nakit", "Kart", "Havale", "Çek", "Diğer"];
    const nowHM = () => { const d = new Date(); return String(d.getHours()).padStart(2, "0") + ":" + String(d.getMinutes()).padStart(2, "0"); };
    const addDays = (d, n) => { const x = new Date(d + "T12:00:00"); x.setDate(x.getDate() + n); return x.toISOString().slice(0, 10); };
    const money = v => { const s = String(v ?? "").trim().replace(/\s|₺/g, ""); if (!s) return 0; const n = s.includes(",") ? s.replace(/\./g, "").replace(",", ".") : s; return Math.round(parseFloat(n) * 100) || 0; };
    const dayLabel = d => d < -1 ? t("{n} gün geçti", {n: -d}) : d === -1 ? t("Dün doldu") : d === 0 ? t("Bugün") : d === 1 ? t("Yarın") : t("{n} gün kaldı", {n: d});
    const statusLabel = {open: "Açık", paid: "Kapandı", bounced: "Karşılıksız", cancelled: "İptal"};
    const items = () => sides.flatMap(s => (data[s]?.items || []).map(i => ({...i, side: s})));
    const meta = () => data[sides[0]] || data[sides[1]] || {};
    const canWrite = s => !!data[s]?.canWrite;
    const branchName = id => { const b = (meta().branches || []).find(x => x.id === id); return b ? b.name : ""; };
    const multi = () => ctx.isDealer() && (meta().branches || []).length > 1;

    async function load() {
      await Promise.all(sides.map(async s => {
        try {
          const r = await ctx.fetch("/api/due-book?side=" + s); const d = await r.json().catch(() => ({}));
          if (r.ok) { data[s] = d; err[s] = ""; } else err[s] = d.error ? t(d.error) : t("Liste yüklenemedi.");
        } catch { err[s] = t("Liste yüklenemedi."); }
      }));
      loaded = true; draw();
      if (flash) { const n = host.querySelector(`[data-due-id="${CSS.escape(flash)}"]`); if (n) { n.scrollIntoView({block: "center"}); n.classList.add("is-flash"); setTimeout(() => n.classList.remove("is-flash"), 2400); } flash = ""; }
    }
    async function post(action, body) {
      const r = await ctx.fetch("/api/due-book/" + action, {method: "POST", headers: {"Content-Type": "application/json"}, body: JSON.stringify(body)});
      const d = await r.json().catch(() => ({}));
      if (!r.ok) throw Error(d.error ? t(d.error) : t("İşlem tamamlanamadı."));
      if (d.revision) await ctx.refresh(d.revision).catch(() => {});
      return d;
    }

    // Planlanabilir satışlar: açık bakiyesi olan, henüz tamamı alacak planına alınmamış satışlar (yalnız alacak formu için).
    function openSales() {
      const col = new Map();
      for (const c of ctx.data.collections()) if (c.sale) col.set(c.sale, (col.get(c.sale) || 0) + cents(c.amount));
      const planned = new Map();
      for (const i of data.receivable?.items || []) if (i.status === "open" && i.sale) planned.set(i.sale, (planned.get(i.sale) || 0) + i.open);
      const out = [];
      for (const s of ctx.data.sales()) {
        if (s.status === "İptal") continue;
        const rem = cents(s.amount) - cents(s.paid) - (col.get(s.id) || 0), free = rem - (planned.get(s.id) || 0);
        if (free > 0) out.push({id: s.id, date: String(s.date || ""), client: s.client || "", name: ctx.client(s.client)?.name || t("Müşterisiz satış"), detail: s.detail || "", amount: cents(s.amount), rem, free, branch: s.branch});
      }
      return out.sort((a, b) => b.date.localeCompare(a.date));
    }
    // Takibe alınabilecek alış faturaları: tedarikçi + fatura no + şube gruplanır; açık bakiyesi olan ve henüz takipte olmayanlar.
    function openInvoices() {
      const paid = new Map();
      for (const p of ctx.data.payments()) if (p.purchase) paid.set(p.purchase, (paid.get(p.purchase) || 0) + cents(p.amount));
      const tracked = new Set((data.payable?.items || []).filter(i => i.status !== "cancelled").map(i => i.party + "|" + i.docNo + "|" + i.branch));
      const g = new Map();
      for (const p of ctx.data.purchases()) {
        const inv = String(p.invoice || "").trim(); if (!inv || !p.supplier) continue;
        const k = p.supplier + "|" + inv + "|" + p.branch; if (tracked.has(k)) continue;
        const o = g.get(k) || {key: k, supplier: p.supplier, invoice: inv, branch: p.branch, date: String(p.date || ""), ids: [], total: 0, open: 0, lines: 0};
        o.ids.push(p.id); o.lines++; o.total += cents(p.amount); o.open += cents(p.amount) - cents(p.paid) - (paid.get(p.id) || 0);
        if (String(p.date || "") < o.date) o.date = String(p.date || "");
        g.set(k, o);
      }
      const sup = new Map(ctx.data.suppliers().map(x => [x.id, x.name || x.id]));
      return [...g.values()].filter(o => o.open > 0).map(o => ({...o, name: sup.get(o.supplier) || o.supplier})).sort((a, b) => b.date.localeCompare(a.date));
    }

    function bucket(i) {
      if (i.status !== "open") return "closed";
      return i.days < 0 ? "late" : i.days <= 1 ? "soon" : i.days <= 7 ? "week" : i.days <= 31 ? "month" : "later";
    }
    const BUCKET = [["late", "Vadesi geçenler"], ["soon", "Bugün ve yarın"], ["week", "Bu hafta"], ["month", "30 gün içinde"], ["later", "İleri tarihli"], ["closed", "Kapanan / iptal"]];

    function filtered() {
      const q = st.q.trim().toLocaleLowerCase(lang);
      return items().filter(i => {
        if (mode === "upcoming" && (i.status !== "open" || i.days > 31)) return false;
        if (st.status === "open" && i.status !== "open") return false;
        if (st.status === "late" && !(i.status === "open" && i.days < 0)) return false;
        if (st.status === "soon" && !(i.status === "open" && i.days >= 0 && i.days <= 7)) return false;
        if (st.status === "closed" && i.status === "open") return false;
        if (st.branch && i.branch !== st.branch && i.site !== st.branch) return false;
        if (st.kind && i.kind !== st.kind) return false;
        return !q || [i.partyName, i.docNo, i.bank, i.drawer, i.note, i.kind].some(x => String(x || "").toLocaleLowerCase(lang).includes(q));
      }).sort((a, b) => (a.status === "open" ? 0 : 1) - (b.status === "open" ? 0 : 1) || (a.status === "open" ? a.dueDate.localeCompare(b.dueDate) || a.dueTime.localeCompare(b.dueTime) : b.dueDate.localeCompare(a.dueDate)) || a.seq - b.seq);
    }

    function draw() {
      if (form) keep(host.querySelector("[data-due-form]"));
      if (!loaded) { host.innerHTML = `<section class="acc-card"><div class="acc-empty small"><span>${esc(t("Yükleniyor…"))}</span></div></section>`; return; }
      const errs = sides.map(s => err[s]).filter(Boolean);
      if (errs.length === sides.length) { host.innerHTML = `<section class="acc-card"><div class="acc-empty"><b>${esc(errs[0])}</b></div></section>`; return; }
      const all = items().filter(i => i.status === "open");
      const sum = (a, side) => a.filter(i => !side || i.side === side).reduce((x, i) => x + i.open, 0);
      const late = all.filter(i => i.days < 0), soon = all.filter(i => i.days >= 0 && i.days <= 1), week = all.filter(i => i.days >= 0 && i.days <= 7);
      const word = mode === "payable" ? "Ödenecek" : mode === "receivable" ? "Tahsil edilecek" : "";
      const kp = mode === "upcoming"
        ? kpi("30 gün içinde ödenecek", tl(sum(all.filter(i => i.days <= 31), "payable")), t("{n} fatura", {n: all.filter(i => i.side === "payable" && i.days <= 31).length}), "is-bad") +
          kpi("30 gün içinde tahsil edilecek", tl(sum(all.filter(i => i.days <= 31), "receivable")), t("{n} alacak", {n: all.filter(i => i.side === "receivable" && i.days <= 31).length}), "is-ok") +
          kpi("Vadesi geçen", tl(sum(late)), t("{n} kayıt", {n: late.length}), late.length ? "is-bad" : "") + kpi("Bugün ve yarın", tl(sum(soon)), t("{n} kayıt", {n: soon.length}))
        : kpi("Toplam " + word.toLocaleLowerCase("tr"), tl(sum(all)), t("{n} açık kayıt", {n: all.length})) + kpi("Vadesi geçen", tl(sum(late)), t("{n} kayıt", {n: late.length}), late.length ? "is-bad" : "") +
          kpi("Bugün ve yarın", tl(sum(soon)), t("{n} kayıt", {n: soon.length}), soon.length ? "is-warn" : "") + kpi("7 gün içinde", tl(sum(week)), t("{n} kayıt", {n: week.length}));
      const list = filtered(), pages = Math.max(1, Math.ceil(list.length / st.size)); st.page = Math.min(st.page, pages);
      const view = list.slice((st.page - 1) * st.size, st.page * st.size);
      const groups = BUCKET.map(([k, l]) => [k, l, view.filter(i => bucket(i) === k)]).filter(g => g[2].length);
      const newBtn = mode === "payable" && canWrite("payable") ? button("Yeni fatura", 'data-due-new="payable"', "primary") : mode === "receivable" && data.receivable?.canPlan ? button("Yeni alacak", 'data-due-new="receivable"', "primary") : "";
      const kinds = mode === "upcoming" ? [] : KINDS[mode];
      host.innerHTML = `${errs.length ? `<p class="acc-error">${esc(errs[0])}</p>` : ""}
        <section class="acc-due-kpis">${kp}</section>
        ${mode === "upcoming" ? `<p class="acc-note">${esc(t("Vadesine 24 saat kala ve vadesi geçince bayi yöneticisine ve yetkili personele bildirim ve e-posta gönderilir. Bildirim veya e-postadaki bağlantı kaydı doğrudan açar."))}</p>` : ""}
        ${form ? formView() : ""}
        <section class="acc-card"><div class="acc-filters">
          <label class="acc-f grow"><span>${esc(t("Ara"))}</span><input type="search" data-due-q value="${esc(st.q)}" placeholder="${esc(t(mode === "receivable" ? "Müşteri, belge no, banka" : mode === "payable" ? "Tedarikçi, fatura no" : "Ad, belge no"))}"></label>
          ${mode === "upcoming" ? "" : `<label class="acc-f"><span>${esc(t("Durum"))}</span><select data-due-status>${[["open", "Açık"], ["late", "Vadesi geçen"], ["soon", "7 gün içinde"], ["closed", "Kapanan / iptal"], ["all", "Tümü"]].map(([v, l]) => `<option value="${v}" ${st.status === v ? "selected" : ""}>${esc(t(l))}</option>`).join("")}</select></label>`}
          ${kinds.length > 1 ? `<label class="acc-f"><span>${esc(t("Tür"))}</span><select data-due-kind><option value="">${esc(t("Tümü"))}</option>${kinds.map(k => `<option value="${esc(k)}" ${st.kind === k ? "selected" : ""}>${esc(t(k))}</option>`).join("")}</select></label>` : ""}
          ${multi() ? `<label class="acc-f"><span>${esc(t("Şube"))}</span><select data-due-branch><option value="">${esc(t("Tüm şubeler"))}</option>${meta().branches.map(b => `<option value="${esc(b.id)}" ${st.branch === b.id ? "selected" : ""}>${esc(b.name || b.id)}</option>`).join("")}</select></label>` : ""}
          <div class="acc-f-actions">${newBtn}${button("Excel'e aktar", "data-due-xlsx")}</div>
        </div>
        <p class="acc-sum">${esc(t("{n} kayıt · kalan {s}", {n: list.length, s: tl(list.filter(i => i.status === "open").reduce((a, i) => a + i.open, 0))}))}</p>
        ${groups.length ? groups.map(([k, l, g]) => `<div class="due-group due-${k}"><h3><span>${esc(t(l))}</span><small>${esc(tl(g.filter(i => i.status === "open").reduce((a, i) => a + i.open, 0)))}</small></h3>${g.map(row).join("")}</div>`).join("") + pager(list.length, st.page, st.size, "data-due-page")
          : `<div class="acc-empty"><b>${esc(t(items().length ? "Filtreye uyan kayıt yok." : mode === "receivable" ? "Henüz alacak kaydı yok." : mode === "payable" ? "Vade takibinde fatura yok." : "Yaklaşan vade yok."))}</b><span>${esc(t(mode === "receivable" ? "Satış formundaki Ödeme planı bölümünden ya da Yeni alacak ile senet, çek veya ileri tarihli ödeme ekleyin." : mode === "payable" ? "Alış faturasını vadesiyle ekleyin; vadesine 24 saat kala hatırlatılır." : "30 gün içinde vadesi gelen fatura veya alacak bulunmuyor."))}</span></div>`}
        </section>
        ${mode === "payable" ? paymentsView() : ""}`;
      store.set(key, {q: st.q, status: focus ? "open" : st.status, branch: st.branch, kind: st.kind, size: st.size});
      const f = host.querySelector("[data-due-form]"); if (f && !f.dataset.wired) wireNew(f);
    }

    function row(i) {
      const tone = i.status !== "open" ? "closed" : i.days < 0 ? "late" : i.days <= 1 ? "soon" : "";
      const isOpen = open.has(i.id), a = act.get(i.id) || "";
      const d = new Date(i.dueDate + "T12:00:00");
      const pctPaid = i.amount ? Math.min(100, Math.round(i.paid * 100 / i.amount)) : 0;
      const sub = [mode === "upcoming" ? t(i.side === "payable" ? "Ödenecek fatura" : "Alacak") : "", i.side === "payable" ? t("Fatura") + (i.docNo ? " " + i.docNo : "") : t(i.kind) + (i.docNo ? " · " + i.docNo : ""),
        i.seqTotal > 1 ? t("{a}/{b}. taksit", {a: i.seq, b: i.seqTotal}) : "", i.bank, multi() ? branchName(i.site || i.branch) : ""].filter(Boolean).join(" · ");
      const w = canWrite(i.side) && i.status === "open";
      return `<article class="due-item ${tone ? "is-" + tone : ""} ${isOpen ? "is-open" : ""}" data-due-id="${esc(i.id)}">
        <button type="button" class="due-head" data-due-toggle="${esc(i.id)}" aria-expanded="${isOpen}">
          <span class="due-cal"><b>${d.getDate()}</b><span>${esc(d.toLocaleDateString(lang, {month: "short"}))}</span><small>${esc(i.dueTime)}</small></span>
          <span class="due-main"><b>${esc(i.partyName || "—")}</b><small>${esc(sub)}</small>${i.paid > 0 ? `<span class="due-bar" title="${esc(t("Ödenen"))}: ${esc(tl(i.paid))}"><i style="width:${pctPaid}%"></i></span>` : ""}</span>
          <span class="due-amt"><b>${esc(tl(i.status === "open" ? i.open : i.amount))}</b>${i.paid > 0 && i.status === "open" ? `<small>${esc(t("Toplam"))} ${esc(tl(i.amount))}</small>` : ""}
            <span class="due-badge ${tone}">${esc(i.status === "open" ? dayLabel(i.days) : t(statusLabel[i.status] || i.status))}</span></span>
        </button>
        ${w ? `<div class="due-quick">${button(i.side === "payable" ? "Öde" : "Tahsil et", `data-due-act="settle" data-due-for="${esc(i.id)}"`, "small primary")}${button("Ertele", `data-due-act="defer" data-due-for="${esc(i.id)}"`, "small")}</div>` : ""}
        ${isOpen ? detail(i, a) : ""}
      </article>`;
    }

    function detail(i, a) {
      const w = canWrite(i.side);
      const facts = [[i.side === "payable" ? "Fatura tarihi" : "Satış tarihi", dfmt(i.docDate)], ["Vade", dfmt(i.dueDate) + " " + i.dueTime], ["Tutar", tl(i.amount)], ["Ödenen", tl(i.paid)], ["Kalan", tl(i.open)],
        i.bank ? ["Banka / şube", i.bank] : null, i.drawer ? ["Keşideci / borçlu", i.drawer] : null, i.note ? ["Not", i.note] : null, multi() ? ["Şube", branchName(i.site || i.branch)] : null, ["Oluşturan", (i.createdBy || "—") + " · " + new Date(i.createdAt * 1000).toLocaleString(lang, {dateStyle: "short", timeStyle: "short"})]].filter(Boolean);
      const links = [];
      if (i.side === "receivable" && i.sale) links.push(`<button type="button" class="acc-btn small" data-edit="sales" data-id="${esc(i.sale)}">${esc(t("Satışı aç"))}</button>`);
      if (i.side === "receivable" && i.party) links.push(`<button type="button" class="acc-btn small" data-go="owner/${esc(i.party)}">${esc(t("Müşteri kartı"))}</button>`);
      if (i.side === "payable" && i.refs?.length) links.push(`<button type="button" class="acc-btn small" data-edit="purchases" data-id="${esc(i.refs[0])}">${esc(t("Alış kaydını aç"))}</button>`);
      const opts = [];
      if (w && i.status === "open") {
        if (i.side === "receivable" && (i.kind === "Çek" || i.kind === "Senet")) opts.push(button("Karşılıksız", `data-due-act="bounced" data-due-for="${esc(i.id)}"`, "small warn"));
        opts.push(button("İptal et", `data-due-act="cancelled" data-due-for="${esc(i.id)}"`, "small danger"));
      }
      if (w && (i.status === "bounced" || i.status === "cancelled")) opts.push(button("Yeniden aç", `data-due-act="reopen" data-due-for="${esc(i.id)}"`, "small"));
      const panel = a === "settle" ? settleForm(i) : a === "defer" ? deferForm(i) : a === "bounced" || a === "cancelled" ? statusForm(i, a) : "";
      return `<div class="due-detail">
        <dl class="due-facts">${facts.map(([k, v]) => `<div><dt>${esc(t(k))}</dt><dd>${esc(v)}</dd></div>`).join("")}</dl>
        ${panel}
        <div class="due-links">${links.join("")}${opts.join("")}</div>
        ${i.history?.length ? `<details class="due-hist"><summary>${esc(t("İşlem geçmişi"))} (${i.history.length})</summary><ol>${[...i.history].reverse().map(h => `<li><time>${esc(new Date(h.at * 1000).toLocaleString(lang, {dateStyle: "short", timeStyle: "short"}))}</time><span>${esc(t(h.text))}</span>${h.by ? `<small>${esc(h.by)}</small>` : ""}</li>`).join("")}</ol></details>` : ""}
      </div>`;
    }
    function settleForm(i) {
      return `<form class="due-form" data-due-settle="${esc(i.id)}" novalidate><h4>${esc(t(i.side === "payable" ? "Fatura ödemesi" : "Tahsilat"))}</h4><div class="acc-grid">
        <label class="acc-f"><span>${esc(t("Tutar (₺)"))} *</span><input name="amount" inputmode="decimal" value="${esc(nf.format(i.open / 100))}" required></label>
        <label class="acc-f"><span>${esc(t("Yöntem"))}</span><select name="method">${METH.map(m => `<option value="${m}" ${(i.kind === "Çek" && m === "Çek") || (i.kind !== "Çek" && m === "Nakit") ? "selected" : ""}>${esc(t(m))}</option>`).join("")}</select></label>
        <label class="acc-f"><span>${esc(t("Tarih"))}</span><input name="date" type="date" value="${today}" max="${today}" ${i.docDate ? `min="${esc(i.docDate)}"` : ""}></label>
        <label class="acc-f"><span>${esc(t("Saat"))}</span><input name="time" type="time" value="${nowHM()}"></label>
      </div><p class="acc-hint">${esc(t(i.side === "payable" ? (i.refs?.length ? "Ödeme alış kaydına tedarikçi ödemesi olarak ve kasaya gider olarak yazılır." : "Ödeme kasaya “Tedarikçi faturası ödemesi” gideri olarak yazılır.") : "Tahsilat satışa bağlanır ve kasaya yazılır; müşterinin borcu düşer."))}</p>
      <p class="acc-error" data-due-err role="alert" hidden></p>
      <div class="acc-form-foot"><button type="button" class="acc-btn" data-due-act="" data-due-for="${esc(i.id)}">${esc(t("Vazgeç"))}</button><button type="submit" class="acc-btn primary">${esc(t(i.side === "payable" ? "Ödemeyi kaydet" : "Tahsilatı kaydet"))}</button></div></form>`;
    }
    function deferForm(i) {
      return `<form class="due-form" data-due-defer="${esc(i.id)}" novalidate><h4>${esc(t("Vadeyi değiştir"))}</h4><div class="acc-grid">
        <label class="acc-f"><span>${esc(t("Yeni vade"))} *</span><input name="dueDate" type="date" value="${esc(i.dueDate)}" ${i.docDate ? `min="${esc(i.docDate)}"` : ""} required></label>
        <label class="acc-f"><span>${esc(t("Saat"))}</span><input name="dueTime" type="time" value="${esc(i.dueTime)}"></label>
        ${i.side === "receivable" ? `<label class="acc-f"><span>${esc(t("Banka / şube"))}</span><input name="bank" maxlength="120" value="${esc(i.bank)}"></label>` : ""}
        <label class="acc-f wide"><span>${esc(t("Not"))}</span><input name="note" maxlength="240" value="${esc(i.note)}"></label>
      </div><p class="acc-hint">${esc(t("Vade değişince hatırlatma yeni tarihe göre yeniden kurulur."))}</p><p class="acc-error" data-due-err role="alert" hidden></p>
      <div class="acc-form-foot"><button type="button" class="acc-btn" data-due-act="" data-due-for="${esc(i.id)}">${esc(t("Vazgeç"))}</button><button type="submit" class="acc-btn primary">${esc(t("Kaydet"))}</button></div></form>`;
    }
    function statusForm(i, a) {
      return `<form class="due-form is-${a === "bounced" ? "warn" : "danger"}" data-due-status-form="${esc(i.id)}" data-to="${a}" novalidate><h4>${esc(t(a === "bounced" ? "Karşılıksız olarak işaretle" : "Kaydı iptal et"))}</h4>
        <p class="acc-hint">${esc(t(a === "bounced" ? "Çek / senet karşılıksız listesine alınır; kasaya kayıt yazılmaz. Müşterinin borcu açık kalır." : i.side === "payable" ? "Fatura vade takibinden çıkar; alış ve ödeme kayıtları değişmez." : "Alacak takipten çıkar; satışın açık bakiyesi değişmez."))}</p>
        <label class="acc-f wide"><span>${esc(t("Açıklama"))}</span><input name="note" maxlength="200" placeholder="${esc(t(a === "bounced" ? "Örn. Bankadan iade edildi" : "İsteğe bağlı"))}"></label>
        <p class="acc-error" data-due-err role="alert" hidden></p>
        <div class="acc-form-foot"><button type="button" class="acc-btn" data-due-act="" data-due-for="${esc(i.id)}">${esc(t("Vazgeç"))}</button><button type="submit" class="acc-btn ${a === "bounced" ? "warn" : "danger"}">${esc(t(a === "bounced" ? "Karşılıksız işaretle" : "İptal et"))}</button></div></form>`;
    }

    function formView() {
      if (form.side === "payable") {
        const inv = openInvoices(), src = form.src || (inv.length ? "purchase" : "manual"), sel = inv.find(o => o.key === form.key);
        return `<form class="acc-card acc-form due-new" data-due-form="payable" novalidate><div class="acc-card-head"><h2>${esc(t("Yeni tedarikçi faturası"))}</h2><button type="button" class="acc-btn small" data-due-close>${esc(t("Kapat"))}</button></div>
          <div class="acc-seg" role="tablist"><button type="button" class="${src === "purchase" ? "on" : ""}" data-due-src="purchase" ${inv.length ? "" : "disabled"}>${esc(t("Alış faturasından"))} <small>${inv.length}</small></button><button type="button" class="${src === "manual" ? "on" : ""}" data-due-src="manual">${esc(t("Elle gir"))}</button></div>
          ${src === "purchase" ? `<label class="acc-f wide"><span>${esc(t("Alış faturası"))} *</span><select name="key" data-due-key required><option value="">${esc(t("Seçin"))}</option>${inv.map(o => `<option value="${esc(o.key)}" ${form.key === o.key ? "selected" : ""}>${esc(o.name)} · ${esc(o.invoice)} · ${esc(dfmt(o.date))} · ${esc(t("Kalan"))} ${esc(tl(o.open))}</option>`).join("")}</select></label>
            ${sel ? `<div class="due-pick"><div><span>${esc(t("Tedarikçi"))}</span><b>${esc(sel.name)}</b></div><div><span>${esc(t("Fatura no"))}</span><b>${esc(sel.invoice)}</b></div><div><span>${esc(t("Alış tarihi"))}</span><b>${esc(dfmt(sel.date))}</b></div><div><span>${esc(t("Toplam"))}</span><b>${esc(tl(sel.total))}</b></div><div><span>${esc(t("Ödenecek"))}</span><b>${esc(tl(sel.open))}</b></div>${multi() ? `<div><span>${esc(t("Şube"))}</span><b>${esc(branchName(sel.branch))}</b></div>` : ""}</div>` : ""}`
          : `<div class="acc-grid">
            <label class="acc-f"><span>${esc(t("Tedarikçi"))} *</span><input name="supplierName" list="due-sup" maxlength="160" required value="${esc(form.supplierName || "")}"><datalist id="due-sup">${ctx.data.suppliers().map(x => `<option value="${esc(x.name || "")}">`).join("")}</datalist></label>
            <label class="acc-f"><span>${esc(t("Fatura no"))} *</span><input name="invoiceNo" maxlength="60" required value="${esc(form.invoiceNo || "")}"></label>
            <label class="acc-f"><span>${esc(t("Alış tarihi"))} *</span><input name="invoiceDate" type="date" max="${today}" value="${esc(form.invoiceDate || today)}" required></label>
            <label class="acc-f"><span>${esc(t("Toplam ödenecek (₺)"))} *</span><input name="total" inputmode="decimal" placeholder="0,00" required value="${esc(form.total || "")}"></label>
            ${multi() ? `<label class="acc-f"><span>${esc(t("Şube"))} *</span><select name="branch" required>${meta().branches.map(b => `<option value="${esc(b.id)}" ${b.id === ctx.branch() ? "selected" : ""}>${esc(b.name || b.id)}</option>`).join("")}</select></label>` : ""}
          </div>`}
          <div class="acc-grid">
            <label class="acc-f"><span>${esc(t("Vade tarihi"))} *</span><input name="dueDate" type="date" required value="${esc(form.dueDate || addDays(sel?.date || today, 30))}"></label>
            <label class="acc-f"><span>${esc(t("Vade saati"))}</span><input name="dueTime" type="time" value="${esc(form.dueTime || "09:00")}"></label>
            <label class="acc-f wide"><span>${esc(t("Not"))}</span><input name="note" maxlength="240" value="${esc(form.note || "")}"></label>
          </div>
          <div class="acc-quick">${[15, 30, 45, 60, 90].map(n => `<button type="button" class="acc-chip" data-due-plus="${n}">+${n} ${esc(t("gün"))}</button>`).join("")}</div>
          <p class="acc-hint">${esc(t("Vadesine 24 saat kala bayi yöneticisine ve yetkili personele bildirim ve e-posta gider."))}</p>
          <p class="acc-error" data-due-err role="alert" hidden></p>
          <div class="acc-form-foot"><button type="button" class="acc-btn" data-due-close>${esc(t("Vazgeç"))}</button><button type="submit" class="acc-btn primary" ${busy ? "disabled" : ""}>${esc(t(busy ? "Kaydediliyor…" : "Vade takibine al"))}</button></div></form>`;
      }
      const sales = openSales(), q = (form.sq || "").toLocaleLowerCase(lang), sel = sales.find(x => x.id === form.sale);
      const shown = sales.filter(x => !q || x.name.toLocaleLowerCase(lang).includes(q) || x.detail.toLocaleLowerCase(lang).includes(q)).slice(0, 60);
      const kind = form.kind || "Senet";
      return `<form class="acc-card acc-form due-new" data-due-form="receivable" novalidate><div class="acc-card-head"><h2>${esc(t("Yeni alacak"))}</h2><button type="button" class="acc-btn small" data-due-close>${esc(t("Kapat"))}</button></div>
        ${sel ? `<div class="due-pick"><div><span>${esc(t("Müşteri"))}</span><b>${esc(sel.name)}</b></div><div><span>${esc(t("Satış"))}</span><b>${esc(dfmt(sel.date))} · ${esc(sel.detail || t("Satış"))}</b></div><div><span>${esc(t("Açık bakiye"))}</span><b>${esc(tl(sel.rem))}</b></div><div><span>${esc(t("Planlanabilir"))}</span><b>${esc(tl(sel.free))}</b></div><button type="button" class="acc-btn small" data-due-unsale>${esc(t("Değiştir"))}</button></div>`
        : `<label class="acc-f wide"><span>${esc(t("Açık bakiyeli satış"))} *</span><input type="search" data-due-sq value="${esc(form.sq || "")}" placeholder="${esc(t("Müşteri adı veya satış açıklaması"))}"></label>
          ${shown.length ? `<ul class="due-sales">${shown.map(x => `<li><button type="button" data-due-sale="${esc(x.id)}"><b>${esc(x.name)}</b><small>${esc(dfmt(x.date))} · ${esc(x.detail || t("Satış"))}</small><span>${esc(tl(x.free))}</span></button></li>`).join("")}</ul>` : `<div class="acc-empty small"><span>${esc(t("Planlanabilir açık bakiyeli satış yok."))}</span></div>`}`}
        ${sel ? `<div class="acc-seg">${KINDS.receivable.map(k => `<button type="button" class="${kind === k ? "on" : ""}" data-due-kind-pick="${esc(k)}">${esc(t(k))}</button>`).join("")}</div>
        <div class="acc-grid">
          <label class="acc-f"><span>${esc(t("Tutar (₺)"))}</span><input name="amount" inputmode="decimal" placeholder="${esc(nf.format(sel.free / 100))}" value="${esc(form.amount || "")}"></label>
          <label class="acc-f"><span>${esc(t("Taksit sayısı"))}</span><input name="count" type="number" min="1" max="36" value="${esc(form.count || 1)}"></label>
          <label class="acc-f"><span>${esc(t("Taksit aralığı"))}</span><select name="every">${[[1, "Her ay"], [2, "2 ayda bir"], [3, "3 ayda bir"], [6, "6 ayda bir"], [0, "Aynı gün"]].map(([v, l]) => `<option value="${v}" ${String(form.every ?? 1) === String(v) ? "selected" : ""}>${esc(t(l))}</option>`).join("")}</select></label>
          <label class="acc-f"><span>${esc(t("İlk vade"))} *</span><input name="dueDate" type="date" min="${esc(sel.date)}" required value="${esc(form.dueDate || addDays(today, 30))}"></label>
          <label class="acc-f"><span>${esc(t("Vade saati"))}</span><input name="dueTime" type="time" value="${esc(form.dueTime || "09:00")}"></label>
          <label class="acc-f"><span>${esc(t(kind === "Çek" ? "Çek no" : kind === "Senet" ? "Senet no" : "Belge no"))}</span><input name="docNo" maxlength="60" value="${esc(form.docNo || "")}"></label>
          ${kind === "Çek" || kind === "Senet" ? `<label class="acc-f"><span>${esc(t("Banka / şube"))}${kind === "Çek" ? " *" : ""}</span><input name="bank" maxlength="120" value="${esc(form.bank || "")}"></label>
          <label class="acc-f"><span>${esc(t("Keşideci / borçlu"))}</span><input name="drawer" maxlength="120" value="${esc(form.drawer ?? sel.name)}"></label>` : ""}
          <label class="acc-f wide"><span>${esc(t("Not"))}</span><input name="note" maxlength="240" value="${esc(form.note || "")}"></label>
        </div><div class="due-preview" data-due-preview></div>` : ""}
        <p class="acc-error" data-due-err role="alert" hidden></p>
        <div class="acc-form-foot"><button type="button" class="acc-btn" data-due-close>${esc(t("Vazgeç"))}</button>${sel ? `<button type="submit" class="acc-btn primary" ${busy ? "disabled" : ""}>${esc(t(busy ? "Kaydediliyor…" : "Alacağı kaydet"))}</button>` : ""}</div></form>`;
    }
    // Taksit önizlemesi: sunucudaki bölme ile birebir (eşit taksit, son taksit kalanı alır, ay sonu taşmaz).
    function preview(f) {
      const box = f.querySelector("[data-due-preview]"); if (!box) return;
      const sel = openSales().find(x => x.id === form.sale); if (!sel) return;
      const fd = new FormData(f), total = money(fd.get("amount")) || sel.free, n = Math.min(36, Math.max(1, parseInt(fd.get("count"), 10) || 1)), every = parseInt(fd.get("every"), 10) || 0, first = String(fd.get("dueDate") || "");
      if (!first) { box.innerHTML = ""; return; }
      const addM = (d, k) => { const [y, m, dd] = d.split("-").map(Number), x = new Date(Date.UTC(y, m - 1 + k, 1)), last = new Date(Date.UTC(x.getUTCFullYear(), x.getUTCMonth() + 1, 0)).getUTCDate(); x.setUTCDate(Math.min(dd, last)); return x.toISOString().slice(0, 10); };
      const part = Math.floor(total / n), rows = [...Array(n)].map((_, i) => [every ? addM(first, i * every) : first, i === n - 1 ? total - part * (n - 1) : part]);
      box.innerHTML = `${total > sel.free ? `<p class="acc-error">${esc(t("Plan tutarı planlanmamış açık bakiyeyi aşamaz ({s}).", {s: tl(sel.free)}))}</p>` : ""}<ol>${rows.slice(0, 12).map(([d, c], i) => `<li><span>${n > 1 ? esc(t("{a}/{b}. taksit", {a: i + 1, b: n})) : esc(t("Vade"))}</span><time>${esc(dfmt(d))}</time><b>${esc(tl(c))}</b></li>`).join("")}${n > 12 ? `<li class="more">… ${esc(t("{n} taksit daha", {n: n - 12}))}</li>` : ""}</ol>`;
    }
    function keep(f) { if (!f || !form) return; for (const [k, v] of new FormData(f)) form[k] = String(v); }
    function wireNew(f) {
      f.dataset.wired = "1";
      preview(f);
      f.addEventListener("input", e => { const er = f.querySelector("[data-due-err]"); if (er) er.hidden = true; if (e.target.matches("[data-due-sq]")) { form.sq = e.target.value; const pos = e.target.selectionStart; draw(); const n = host.querySelector("[data-due-sq]"); n?.focus(); try { n.setSelectionRange(pos, pos); } catch {} } else preview(f); });
      f.addEventListener("change", e => { if (e.target.matches("[data-due-key]")) { keep(f); form.key = e.target.value; form.dueDate = ""; draw(); } else preview(f); });
      f.addEventListener("submit", async e => {
        e.preventDefault(); if (busy) return;
        const er = f.querySelector("[data-due-err]"), fd = new FormData(f), body = {requestId: form.req || (form.req = rid())};
        const fail = m => { er.textContent = m; er.hidden = false; };
        if (form.side === "payable") {
          const src = form.src || (openInvoices().length ? "purchase" : "manual");
          if (src === "purchase") { const o = openInvoices().find(x => x.key === fd.get("key")); if (!o) return fail(t("Alış faturasını seçin.")); body.purchases = o.ids; body.supplierName = o.name; }
          else { for (const k of ["supplierName", "invoiceNo", "invoiceDate", "total", "branch"]) if (fd.get(k) != null) body[k] = String(fd.get(k)).trim();
            const sup = ctx.data.suppliers().find(x => (x.name || "").trim().toLocaleLowerCase(lang) === String(body.supplierName || "").toLocaleLowerCase(lang)); if (sup) body.supplier = sup.id;
            if (!body.supplierName) return fail(t("Tedarikçi adını girin.")); if (!body.invoiceNo) return fail(t("Fatura numarasını girin.")); if (!money(body.total)) return fail(t("Tutarı girin.")); }
        } else {
          body.sale = form.sale; body.kind = form.kind || "Senet";
          for (const k of ["amount", "count", "every", "docNo", "bank", "drawer"]) if (fd.get(k) != null) body[k] = String(fd.get(k)).trim();
          body.count = parseInt(body.count, 10) || 1; body.every = parseInt(body.every, 10) || 0;
          if (body.kind === "Çek" && !body.bank) return fail(t("Çekin bankasını / şubesini girin."));
        }
        body.dueDate = String(fd.get("dueDate") || ""); body.dueTime = String(fd.get("dueTime") || "09:00"); body.note = String(fd.get("note") || "").trim();
        if (!body.dueDate) return fail(t("Vade tarihini girin."));
        busy = true; const btn = f.querySelector("[type=submit]"); btn.disabled = true; btn.textContent = t("Kaydediliyor…");
        try {
          const d = await post(form.side, body);
          ctx.toast(t(d.duplicate ? "Bu kayıt zaten eklenmişti." : form.side === "payable" ? "Fatura vade takibine alındı." : "Alacak kaydedildi."));
          busy = false; flash = d.id || ""; form = null; if (flash) { open.clear(); open.add(flash); } await load();
        } catch (x) { busy = false; btn.disabled = false; btn.textContent = t(form.side === "payable" ? "Vade takibine al" : "Alacağı kaydet"); fail(x.message); }
      });
    }

    function paymentsView() {
      const sup = new Map(ctx.data.suppliers().map(x => [x.id, x.name || x.id])), pur = new Map(ctx.data.purchases().map(x => [x.id, x]));
      const rows = [...ctx.data.payments().map(p => ({date: String(p.date || ""), time: p.time || "", name: sup.get(pur.get(p.purchase)?.supplier) || "—", doc: pur.get(p.purchase)?.invoice || "", method: p.method || "", c: cents(p.amount), at: p.createdAt || "", src: "Alış ödemesi"})),
        ...ctx.data.expenses().filter(x => x.category === "Tedarikçi faturası ödemesi").map(x => ({date: String(x.date || ""), time: x.time || "", name: x.vendor || "—", doc: x.docNo || "", method: x.method || "", c: cents(x.amount), at: x.createdAt || "", src: "Elle fatura"}))]
        .sort((a, b) => (b.date + b.time + b.at).localeCompare(a.date + a.time + a.at));
      const month = rows.filter(r => r.date.startsWith(today.slice(0, 7))).reduce((a, r) => a + r.c, 0);
      return `<section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Tedarikçi ödemeleri"))}</h2><small>${esc(t("Bu ay {s}", {s: tl(month)}))}</small>
        <div class="acc-f-actions">${button("Alış ekle", 'data-edit="purchases"', "small")}${button("Tüm tedarikçi ödemeleri", 'data-go="payments"', "small")}</div></div>
        ${rows.length ? `<div class="acc-table-wrap"><table class="acc-table"><thead><tr><th>${esc(t("Tarih"))}</th><th>${esc(t("Tedarikçi"))}</th><th>${esc(t("Fatura no"))}</th><th>${esc(t("Yöntem"))}</th><th>${esc(t("Kaynak"))}</th><th class="num">${esc(t("Tutar"))}</th></tr></thead><tbody>
        ${rows.slice(0, 15).map(r => `<tr><td data-l="${esc(t("Tarih"))}">${esc(dfmt(r.date))}${r.time ? `<small>${esc(r.time)}</small>` : ""}</td><td data-l="${esc(t("Tedarikçi"))}">${esc(r.name)}</td><td data-l="${esc(t("Fatura no"))}">${esc(r.doc || "—")}</td><td data-l="${esc(t("Yöntem"))}">${esc(t(r.method || "—"))}</td><td data-l="${esc(t("Kaynak"))}">${esc(t(r.src))}</td><td class="num strong" data-l="${esc(t("Tutar"))}">−${esc(tl(r.c))}</td></tr>`).join("")}
        </tbody></table></div>` : `<div class="acc-empty small"><span>${esc(t("Henüz tedarikçi ödemesi yok."))}</span></div>`}</section>`;
    }

    host.addEventListener("click", async e => {
      const b = e.target.closest("button"); if (!b || !host.contains(b)) return;
      const dd = b.dataset;
      if (dd.dueToggle) { const id = dd.dueToggle; open.has(id) ? (open.delete(id), act.delete(id)) : open.add(id); draw(); }
      else if (dd.dueAct !== undefined && dd.dueFor) {
        const id = dd.dueFor, i = items().find(x => x.id === id); if (!i) return;
        if (dd.dueAct === "reopen") {
          try { await post("status", {side: i.side, id, status: "open"}); ctx.toast(t("Kayıt yeniden açıldı.")); await load(); } catch (x) { ctx.toast(x.message); }
          return;
        }
        if (dd.dueAct) { act.set(id, dd.dueAct); open.add(id); } else act.delete(id);
        draw(); host.querySelector(`[data-due-id="${CSS.escape(id)}"] .due-form input`)?.focus();
      }
      else if (dd.dueNew) { form = {side: dd.dueNew, req: rid()}; draw(); host.querySelector("[data-due-form]")?.scrollIntoView({block: "start"}); }
      else if (b.hasAttribute("data-due-close")) { form = null; draw(); }
      else if (dd.dueSrc) { keep(host.querySelector("[data-due-form]")); form.src = dd.dueSrc; draw(); }
      else if (dd.dueSale) { form.sale = dd.dueSale; form.drawer = undefined; draw(); }
      else if (b.hasAttribute("data-due-unsale")) { form.sale = ""; draw(); }
      else if (dd.dueKindPick) { keep(host.querySelector("[data-due-form]")); form.kind = dd.dueKindPick; draw(); }
      else if (dd.duePlus) { const f = host.querySelector("[data-due-form]"); const base = f.invoiceDate?.value || openInvoices().find(x => x.key === form.key)?.date || today; f.dueDate.value = addDays(base, Number(dd.duePlus)); }
      else if (dd.duePage) { st.page = Number(dd.duePage); draw(); host.scrollIntoView({block: "start"}); }
      else if (b.hasAttribute("data-due-xlsx")) {
        const list = filtered();
        download(mode === "receivable" ? "alacaklar" : mode === "payable" ? "tedarikci-faturalari" : "vadesi-yaklasanlar", [{name: t(mode === "receivable" ? "Alacaklar" : mode === "payable" ? "Tedarikçi faturaları" : "Vadesi yaklaşanlar"),
          headers: [t("Tür"), t("Ad"), t("Belge no"), t("Taksit"), t("Belge tarihi"), t("Vade"), t("Saat"), t("Banka / şube"), t("Tutar (TL)"), t("Ödenen (TL)"), t("Kalan (TL)"), t("Durum"), t("Şube"), t("Not")],
          rows: list.map(i => [t(i.side === "payable" ? "Fatura" : i.kind), i.partyName, i.docNo, i.seqTotal > 1 ? i.seq + "/" + i.seqTotal : "", i.docDate, i.dueDate, i.dueTime, i.bank, i.amount / 100, i.paid / 100, i.open / 100, t(statusLabel[i.status] || i.status), branchName(i.site || i.branch), i.note])}]);
      }
    });
    host.addEventListener("submit", async e => {
      const f = e.target; if (f.matches("[data-due-form]")) return;
      e.preventDefault();
      const id = f.dataset.dueSettle || f.dataset.dueDefer || f.dataset.dueStatusForm, i = items().find(x => x.id === id); if (!i) return;
      const fd = new FormData(f), er = f.querySelector("[data-due-err]"), btn = f.querySelector("[type=submit]");
      if (btn.disabled) return;
      const body = {id, side: i.side};
      let action, ok;
      if (f.dataset.dueSettle) {
        action = i.side === "payable" ? "pay" : "collect";
        const c = money(fd.get("amount")); if (c <= 0) { er.textContent = t("Tutarı girin."); er.hidden = false; return; }
        if (c > i.open) { er.textContent = t("Tutar kalan bakiyeyi aşamaz ({s}).", {s: tl(i.open)}); er.hidden = false; return; }
        Object.assign(body, {amount: (c / 100).toFixed(2), method: fd.get("method"), date: fd.get("date"), time: fd.get("time"), requestId: f.dataset.req || (f.dataset.req = rid())});
        ok = t(i.side === "payable" ? "Ödeme kaydedildi: {s}" : "Tahsilat kaydedildi: {s}", {s: tl(c)});
      } else if (f.dataset.dueDefer) {
        action = "update"; for (const k of ["dueDate", "dueTime", "note", "bank"]) if (fd.get(k) != null) body[k] = String(fd.get(k)).trim(); ok = t("Vade güncellendi.");
      } else { action = "status"; body.status = f.dataset.to; body.note = String(fd.get("note") || "").trim(); ok = t(f.dataset.to === "bounced" ? "Karşılıksız olarak işaretlendi." : "Kayıt iptal edildi."); }
      btn.disabled = true; const label = btn.textContent; btn.textContent = t("Kaydediliyor…");
      try { await post(action, body); ctx.toast(ok); act.delete(id); await load(); }
      catch (x) { btn.disabled = false; btn.textContent = label; er.textContent = x.message; er.hidden = false; }
    });
    host.addEventListener("input", e => {
      if (!e.target.matches("[data-due-q]")) return;
      st.q = e.target.value; st.page = 1; const pos = e.target.selectionStart; draw(); const n = host.querySelector("[data-due-q]"); n?.focus(); try { n.setSelectionRange(pos, pos); } catch {}
    });
    host.addEventListener("change", e => {
      const n = e.target;
      if (n.matches("[data-due-status]")) { st.status = n.value; st.page = 1; draw(); }
      else if (n.matches("[data-due-kind]")) { st.kind = n.value; st.page = 1; draw(); }
      else if (n.matches("[data-due-branch]")) { st.branch = n.value; st.page = 1; draw(); }
    });
    draw(); load();
  }

  // ───────────────────────── Gelir-Gider Analizi ─────────────────────────
  function analysis() {
    const st = store.get("an", {year: today.slice(0, 4), branch: "", tab: "ciro", month: ""});
    let data = null, error = "", loading = false;
    const years = [...Array(6)].map((_, i) => String(Number(today.slice(0, 4)) - i));
    const load = async () => {
      loading = true; error = ""; draw();
      try {
        const from = st.year + "-01-01", to = st.year === today.slice(0, 4) ? today : st.year + "-12-31";
        const q = new URLSearchParams({from, to}); if (ctx.isDealer()) q.set("branch", st.branch || "");
        const r = await ctx.fetch("/api/clinic/business-report?" + q); const d = await r.json().catch(() => ({}));
        if (!r.ok) throw Error(d.error ? t(d.error) : t("Rapor yüklenemedi."));
        data = d;
      } catch (x) { error = x.message || t("Rapor yüklenemedi."); data = null; }
      loading = false; draw();
    };
    const months = () => {
      const tl0 = (data?.timeline || []).filter(m => /^\d{4}-\d{2}$/.test(m.key));
      return tl0.map(m => ({...m, gross: (m.net || 0) - (m.cost || 0), netProfit: (m.net || 0) - (m.cost || 0) - (m.expenses || 0) + (m.income || 0), cashIn: (m.collected || 0) + (m.income || 0), cashOut: (m.expenses || 0) + (m.supplier || 0)}));
    };
    // Grafik: tek eksen, ince çubuklar, sıfır çizgisi; değerler tabloda da var (erişilebilirlik).
    const chart = (rows, series, {stacked = false, line = null} = {}) => {
      if (!rows.length) return "";
      const W = Math.round(Math.max(520, Math.min(1400, (root.clientWidth || 760) - 40))), H = 240, P = {l: 84, r: 12, t: 14, b: 26}, n = rows.length, bw = (W - P.l - P.r) / n;
      const vals = rows.flatMap(r => stacked ? [series.reduce((a, s) => a + Math.max(0, r[s.key] || 0), 0)] : series.map(s => r[s.key] || 0)).concat(line ? rows.map(r => r[line.key] || 0) : []);
      let max = Math.max(0, ...vals), min = Math.min(0, ...vals); if (max === min) max = min + 100;
      const nice = v => { const e = Math.pow(10, Math.floor(Math.log10(Math.abs(v) || 1))); return Math.ceil(v / e) * e; };
      max = max > 0 ? nice(max) : 0; min = min < 0 ? -nice(-min) : 0;
      const y = v => P.t + (max - v) * (H - P.t - P.b) / (max - min);
      const ticks = [max, (max + min) / 2, min].filter((v, i, a) => a.indexOf(v) === i);
      let g = ticks.map(v => `<line x1="${P.l}" x2="${W - P.r}" y1="${y(v)}" y2="${y(v)}" class="acc-gl${v === 0 ? " zero" : ""}"/><text x="${P.l - 6}" y="${y(v) + 4}" class="acc-axis" text-anchor="end">${esc(tlShort(v))}</text>`).join("");
      if (min < 0 && !ticks.includes(0)) g += `<line x1="${P.l}" x2="${W - P.r}" y1="${y(0)}" y2="${y(0)}" class="acc-gl zero"/>`;
      rows.forEach((r, i) => {
        const x0 = P.l + i * bw, inner = bw * 0.72, gap = 2;
        if (stacked) {
          let acc = 0;
          for (const s of series) { const v = Math.max(0, r[s.key] || 0); if (!v) continue; const top = y(acc + v), bot = y(acc); g += `<rect x="${x0 + (bw - inner) / 2}" y="${top}" width="${inner}" height="${Math.max(0, bot - top - gap)}" rx="3" class="acc-s ${s.cls}"><title>${esc(mname(r.key))} · ${esc(t(s.label))}: ${esc(tl(v))}</title></rect>`; acc += v; }
        } else {
          const w = (inner - gap * (series.length - 1)) / series.length;
          series.forEach((s, k) => { const v = r[s.key] || 0, top = y(Math.max(0, v)), bot = y(Math.min(0, v)); g += `<rect x="${x0 + (bw - inner) / 2 + k * (w + gap)}" y="${top}" width="${w}" height="${Math.max(1, bot - top)}" rx="3" class="acc-s ${s.cls}${v < 0 ? " neg" : ""}"><title>${esc(mname(r.key))} · ${esc(t(s.label))}: ${esc(tl(v))}</title></rect>`; });
        }
        g += `<text x="${x0 + bw / 2}" y="${H - 8}" class="acc-axis" text-anchor="middle">${esc(mname(r.key, "short"))}</text>`;
      });
      if (line) {
        const pts = rows.map((r, i) => `${P.l + i * bw + bw / 2},${y(r[line.key] || 0)}`).join(" ");
        g += `<polyline points="${pts}" class="acc-line ${line.cls}" fill="none"/>` + rows.map((r, i) => `<circle cx="${P.l + i * bw + bw / 2}" cy="${y(r[line.key] || 0)}" r="4" class="acc-pt ${line.cls}"><title>${esc(mname(r.key))} · ${esc(t(line.label))}: ${esc(tl(r[line.key] || 0))}</title></circle>`).join("");
      }
      const legend = [...series, ...(line ? [line] : [])].map(s => `<span><i class="acc-dot ${s.cls}"></i>${esc(t(s.label))}</span>`).join("");
      return `<figure class="acc-chart"><div class="acc-chart-scroll"><svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(series.map(s => t(s.label)).join(", "))}" preserveAspectRatio="xMidYMid meet">${g}</svg></div><figcaption class="acc-chart-legend">${legend}</figcaption></figure>`;
    };
    const chg = (a, b) => b ? (a - b) * 100 / Math.abs(b) : null;
    const delta = (a, b, fmt = tl) => { const c = chg(a, b); if (c == null) return ""; const r = Math.round(c * 10) / 10; return t("Önceki yıl: {v} ({c})", {v: fmt(b), c: (r > 0 ? "+" : "") + r + "%"}); };
    function draw() {
      const k = data?.kpi || {}, p = data?.previous || {}, M = months();
      const branchSel = ctx.isDealer() && ctx.branches().length > 1 ? `<label class="acc-f on-hero"><span>${esc(t("Şube"))}</span><select data-an-branch><option value="">${esc(t("Tüm şubeler"))}</option>${ctx.branches().map(b => `<option value="${esc(b.id)}" ${st.branch === b.id ? "selected" : ""}>${esc(b.name)}</option>`).join("")}</select></label>` : "";
      const ctl = `<label class="acc-f on-hero"><span>${esc(t("Yıl"))}</span><select data-an-year>${years.map(y => `<option ${st.year === y ? "selected" : ""}>${y}</option>`).join("")}</select></label>${branchSel}<button type="button" class="acc-btn on-hero" data-an-xlsx ${data ? "" : "disabled"}>${esc(t("Excel'e aktar"))}</button>`;
      const net = (k.grossProfit || 0) - (k.expenses || 0) + (k.otherIncome || 0);
      const stats = data ? kpi("Ciro", tl(k.revenue), delta(k.revenue, p.revenue)) + kpi("Toplam gider", tl((k.expenses || 0)), delta(k.expenses, p.expenses)) +
        kpi("Net kâr", tl(net), t("Net marj %{m}", {m: pct(net, k.net || 0)}), net < 0 ? "is-bad" : "is-ok") : "";
      const tabs = [["ciro", "Ciro"], ["kar", "Kârlılık"], ["gider", "Gider dağılımı"], ["nakit", "Nakit akışı"]];
      root.innerHTML = hero("Gelir-Gider Analizi", t("{y} yılı aylık gelir ve giderler · tahsilat esası · {b}", {y: st.year, b: st.branch ? (ctx.branches().find(b => b.id === st.branch)?.name || "") : (ctx.isDealer() ? t("Tüm şubeler") : ctx.branchName())}), ctl, stats) +
        `<nav class="acc-tabs" role="tablist">${tabs.map(([key, l]) => `<button type="button" role="tab" class="acc-tab ${st.tab === key ? "on" : ""}" aria-selected="${st.tab === key}" data-an-tab="${key}">${esc(t(l))}</button>`).join("")}</nav>
        <div class="acc-panel" aria-busy="${loading}">${loading && !data ? `<div class="acc-empty"><span>${esc(t("Yükleniyor…"))}</span></div>` : error ? `<div class="acc-empty bad"><b>${esc(error)}</b><button type="button" class="acc-btn" data-an-retry>${esc(t("Tekrar dene"))}</button></div>` : !data ? "" :
          st.tab === "kar" ? profitView(k, p, M) : st.tab === "gider" ? costView(k, M) : st.tab === "nakit" ? cashView(k, p, M) : revenueView(k, p, M)}</div>`;
      store.set("an", st);
    }
    const tableWrap = (head, body, foot = "") => `<div class="acc-table-wrap"><table data-paged="1" class="acc-table acc-months"><thead><tr>${head.map(([h, c]) => `<th class="${c || ""}">${esc(t(h))}</th>`).join("")}</tr></thead><tbody>${body}</tbody>${foot ? `<tfoot>${foot}</tfoot>` : ""}</table></div>`;
    const td = (label, v, cls = "") => `<td class="num ${cls}" data-l="${esc(t(label))}">${v}</td>`;
    function revenueView(k, p, M) {
      const best = [...M].sort((a, b) => b.revenue - a.revenue)[0], active = M.filter(m => m.revenue > 0).length || 1;
      return `<section class="acc-kpis">${kpi("KDV hariç satış", tl(k.net), t("KDV {v}", {v: tl(k.vat)}))}${kpi("İşlem sayısı", nf0.format(k.count || 0), delta(k.count || 0, p.count || 0, v => nf0.format(v)))}${kpi("Ortalama sepet", tl(k.avgTicket), delta(k.avgTicket, p.avgTicket))}${kpi("Aylık ortalama ciro", tl(Math.round((k.revenue || 0) / active)))}${kpi("En yüksek ay", best && best.revenue ? mname(best.key) : "—", best ? tl(best.revenue) : "")}${kpi("Tahsil edilmemiş satış", tl(k.unpaidSales), t("Ciroya dahil değil"))}</section>
        <section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Aylık ciro"))}</h2><small>${esc(t("Kasaya giren satış tutarı (tahsilat esası)."))}</small></div>${chart(M, [{key: "revenue", label: "Ciro", cls: "s-rev"}, {key: "collected", label: "Tahsilat", cls: "s-col"}])}</section>
        <section class="acc-card">${tableWrap([["Ay"], ["Ciro", "num"], ["KDV hariç", "num"], ["İşlem", "num"], ["Ortalama sepet", "num"], ["Tahsilat", "num"], ["Önceki aya göre", "num"]],
          M.map((m, i) => { const c = i ? chg(m.revenue, M[i - 1].revenue) : null; return `<tr><td data-l="${esc(t("Ay"))}">${esc(mname(m.key))}</td>${td("Ciro", esc(tl(m.revenue)), "strong")}${td("KDV hariç", esc(tl(m.net)))}${td("İşlem", nf0.format(m.count || 0))}${td("Ortalama sepet", esc(tl(m.count ? Math.round(m.revenue / m.count) : 0)))}${td("Tahsilat", esc(tl(m.collected)))}${td("Önceki aya göre", c == null ? "—" : (c > 0 ? "+" : "") + Math.round(c) + "%", c > 0 ? "ok" : c < 0 ? "bad" : "")}</tr>`; }).join(""),
          `<tr><th>${esc(t("Toplam"))}</th>${td("Ciro", esc(tl(k.revenue)), "strong")}${td("KDV hariç", esc(tl(k.net)))}${td("İşlem", nf0.format(k.count || 0))}${td("Ortalama sepet", esc(tl(k.avgTicket)))}${td("Tahsilat", esc(tl(M.reduce((a, m) => a + (m.collected || 0), 0))))}<td></td></tr>`)}</section>`;
    }
    function profitView(k, p, M) {
      const net = (k.grossProfit || 0) - (k.expenses || 0) + (k.otherIncome || 0), active = M.filter(m => m.revenue > 0 || m.expenses > 0);
      const avgExp = active.length ? (k.expenses || 0) / active.length : 0, gm = (k.net || 0) ? (k.grossProfit || 0) / k.net : 0;
      const breakEven = gm > 0 ? Math.round(avgExp / gm) : 0;
      const loss = M.filter(m => m.netProfit < 0 && (m.revenue || m.expenses)).length;
      return `<section class="acc-kpis">${kpi("Brüt kâr", tl(k.grossProfit), t("Brüt marj %{m}", {m: k.margin || 0}))}${kpi("Satılan malın maliyeti", tl(k.cost), k.costUnknown ? t("{n} satışta maliyet bilinmiyor", {n: k.costUnknown}) : "")}${kpi("İşletme giderleri", tl(k.expenses), delta(k.expenses, p.expenses))}${kpi("Diğer gelir", tl(k.otherIncome))}${kpi("Net kâr", tl(net), t("Net marj %{m}", {m: pct(net, k.net || 0)}), net < 0 ? "is-bad" : "is-ok")}${kpi("Aylık başabaş cirosu", breakEven ? tl(breakEven) : "—", t("Ortalama aylık gideri karşılayan KDV hariç satış"))}</section>
        <section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Aylık kâr / zarar"))}</h2><small>${esc(loss ? t("{n} ay zararla kapandı.", {n: loss}) : t("Tüm aylar kârla kapandı."))}</small></div>${chart(M, [{key: "gross", label: "Brüt kâr", cls: "s-gross"}, {key: "expenses", label: "Gider", cls: "s-exp"}], {line: {key: "netProfit", label: "Net kâr", cls: "s-net"}})}</section>
        <section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Kâr ve zarar tablosu"))}</h2><small>${esc(t("KDV hariç satış − maliyet = brüt kâr; brüt kâr − giderler + diğer gelir = net kâr."))}</small></div>
        ${tableWrap([["Ay"], ["KDV hariç satış", "num"], ["Maliyet", "num"], ["Brüt kâr", "num"], ["Gider", "num"], ["Diğer gelir", "num"], ["Net kâr", "num"], ["Net marj", "num"]],
          M.map(m => `<tr><td data-l="${esc(t("Ay"))}">${esc(mname(m.key))}</td>${td("KDV hariç satış", esc(tl(m.net)))}${td("Maliyet", esc(tl(m.cost)))}${td("Brüt kâr", esc(tl(m.gross)))}${td("Gider", esc(tl(m.expenses)), "bad")}${td("Diğer gelir", esc(tl(m.income)))}${td("Net kâr", esc(tl(m.netProfit)), "strong " + (m.netProfit < 0 ? "bad" : "ok"))}${td("Net marj", m.net ? "%" + pct(m.netProfit, m.net) : "—")}</tr>`).join(""),
          `<tr><th>${esc(t("Toplam"))}</th>${td("KDV hariç satış", esc(tl(k.net)))}${td("Maliyet", esc(tl(k.cost)))}${td("Brüt kâr", esc(tl(k.grossProfit)))}${td("Gider", esc(tl(k.expenses)), "bad")}${td("Diğer gelir", esc(tl(k.otherIncome)))}${td("Net kâr", esc(tl(net)), "strong " + (net < 0 ? "bad" : "ok"))}${td("Net marj", k.net ? "%" + pct(net, k.net) : "—")}</tr>`)}</section>`;
    }
    function costView(k, M) {
      const cats = data.expenseCategories || [], total = cats.reduce((a, c) => a + c.amount, 0) || 1;
      const groups = new Map(); for (const c of cats) groups.set(c.group, (groups.get(c.group) || 0) + c.amount);
      const glist = [...groups.entries()].sort((a, b) => b[1] - a[1]);
      const gkeys = glist.map(g => g[0]);
      const stackRows = M.map(m => { const o = {key: m.key}; for (const g of gkeys) o["g:" + g] = (m.groups || {})[g] || 0; return o; });
      const rev = k.revenue || 0;
      return `<div class="acc-two"><section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Gruplara göre yıllık gider"))}</h2><small>${esc(tl(k.expenses))}</small></div>
        ${glist.length ? `<ul class="acc-bars">${glist.map(([g, v]) => `<li><span class="acc-bar-l">${esc(t(g))}</span><span class="acc-bar"><i class="${GKEY[g] || "g0"}" style="width:${Math.max(2, v * 100 / glist[0][1])}%"></i></span><b>${esc(tl(v))}</b><small>%${pct(v, total)}${rev ? " · " + t("cironun %{p}'i", {p: pct(v, rev)}) : ""}</small></li>`).join("")}</ul>` : `<div class="acc-empty small"><span>${esc(t("Bu yıl gider kaydı yok."))}</span></div>`}</section>
        <section class="acc-card"><div class="acc-card-head"><h2>${esc(t("En büyük gider kalemleri"))}</h2></div>
        ${cats.length ? `<ol class="acc-rank">${cats.slice(0, 12).map(c => `<li><span class="acc-dot ${GKEY[c.group] || "g0"}"></span><span>${esc(t(c.name))}<small>${esc(t(c.group))} · ${esc(t("{n} kayıt", {n: c.count}))}</small></span><b>${esc(tl(c.amount))}</b></li>`).join("")}</ol>` : ""}</section></div>
        <section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Aylık gider dağılımı"))}</h2></div>${glist.length ? chart(stackRows, gkeys.map(g => ({key: "g:" + g, label: g, cls: GKEY[g] || "g0"})), {stacked: true}) : ""}
        ${glist.length ? tableWrap([["Ay"], ...gkeys.map(g => [g, "num"]), ["Toplam", "num"]], M.map(m => `<tr><td data-l="${esc(t("Ay"))}">${esc(mname(m.key))}</td>${gkeys.map(g => td(g, (m.groups || {})[g] ? esc(tlShort(m.groups[g])) : "—")).join("")}${td("Toplam", esc(tl(m.expenses)), "strong")}</tr>`).join("")) : ""}</section>`;
    }
    function cashView(k, p, M) {
      let run = 0; const rows = M.map(m => { run += m.cashIn - m.cashOut; return {...m, net: m.cashIn - m.cashOut, cum: run}; });
      return `<section class="acc-kpis">${kpi("Kasaya giren", tl(k.cashIn), t("Satış tahsilatı + diğer gelir"))}${kpi("Kasadan çıkan", tl(k.cashOut), t("Giderler + tedarikçi ödemeleri"))}${kpi("Tedarikçi ödemeleri", tl(k.supplierPayments))}${kpi("Net nakit", tl((k.cashIn || 0) - (k.cashOut || 0)), delta((k.cashIn || 0) - (k.cashOut || 0), (p.cashIn || 0) - (p.cashOut || 0)), (k.cashIn || 0) < (k.cashOut || 0) ? "is-bad" : "is-ok")}</section>
        <section class="acc-card"><div class="acc-card-head"><h2>${esc(t("Aylık nakit akışı"))}</h2></div>${chart(rows, [{key: "cashIn", label: "Giren", cls: "s-in"}, {key: "cashOut", label: "Çıkan", cls: "s-out"}], {line: {key: "cum", label: "Birikimli net", cls: "s-net"}})}</section>
        <section class="acc-card">${tableWrap([["Ay"], ["Tahsilat", "num"], ["Diğer gelir", "num"], ["Gider", "num"], ["Tedarikçi ödemesi", "num"], ["Net", "num"], ["Birikimli", "num"]],
          rows.map(m => `<tr><td data-l="${esc(t("Ay"))}">${esc(mname(m.key))}</td>${td("Tahsilat", esc(tl(m.collected)))}${td("Diğer gelir", esc(tl(m.income)))}${td("Gider", esc(tl(m.expenses)), "bad")}${td("Tedarikçi ödemesi", esc(tl(m.supplier)), "bad")}${td("Net", esc(tl(m.net)), "strong " + (m.net < 0 ? "bad" : "ok"))}${td("Birikimli", esc(tl(m.cum)), m.cum < 0 ? "bad" : "")}</tr>`).join(""))}</section>`;
    }
    root.addEventListener("click", e => {
      const b = e.target.closest("button"); if (!b) return;
      if (b.dataset.anTab) { st.tab = b.dataset.anTab; draw(); }
      else if (b.hasAttribute("data-an-retry")) load();
      else if (b.hasAttribute("data-an-xlsx") && data) {
        const M = months();
        download("gelir-gider-" + st.year, [
          {name: t("Kâr ve zarar"), headers: [t("Ay"), t("Ciro"), t("KDV hariç satış"), t("Maliyet"), t("Brüt kâr"), t("Gider"), t("Diğer gelir"), t("Net kâr"), t("Tahsilat"), t("Tedarikçi ödemesi")],
            rows: M.map(m => [m.key, m.revenue / 100, m.net / 100, m.cost / 100, m.gross / 100, m.expenses / 100, m.income / 100, m.netProfit / 100, m.collected / 100, m.supplier / 100])},
          {name: t("Gider kategorileri"), headers: [t("Grup"), t("Kategori"), t("Kayıt"), t("Tutar (TL)")], rows: (data.expenseCategories || []).map(c => [t(c.group), t(c.name), c.count, c.amount / 100])}]);
      }
    });
    root.addEventListener("change", e => {
      if (e.target.matches("[data-an-year]")) { st.year = e.target.value; load(); }
      else if (e.target.matches("[data-an-branch]")) { st.branch = e.target.value; load(); }
    });
    load();
  }
}
