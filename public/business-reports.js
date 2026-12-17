// İşletme analizi (veri havuzu): dönem seçimi, hareketli göstergeler ve grafikler, kâr/zarar tablosu, ürün/hizmet/
// müşteri/personel sıralamaları, tahsilat ve alacak, stok ve gider. Hesap sunucuda arşiv dahil yapılır
// (/api/clinic/business-report); bu modül yalnız gösterir. Satırlar tıklanınca ilgili kayda / filtreli listeye gider.
import {workbook} from "./xlsx.js";

const RM = typeof matchMedia === "function" && matchMedia("(prefers-reduced-motion: reduce)").matches;
const pad = n => String(n).padStart(2, "0");
const iso = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const esc = s => String(s ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));

function presets(now = new Date()) {
  const y = now.getFullYear(), m = now.getMonth(), d = now.getDate();
  const monday = new Date(y, m, d - ((now.getDay() + 6) % 7));
  return {
    today: [iso(now), iso(now)],
    week: [iso(monday), iso(now)],
    month: [iso(new Date(y, m, 1)), iso(now)],
    lastMonth: [iso(new Date(y, m - 1, 1)), iso(new Date(y, m, 0))],
    quarter: [iso(new Date(y, m - 2, 1)), iso(now)],
    year: [iso(new Date(y, 0, 1)), iso(now)],
    lastYear: [iso(new Date(y - 1, 0, 1)), iso(new Date(y - 1, 11, 31))],
  };
}

export function mountBusinessReports(root, api) {
  const {tr} = api;
  const money = c => api.money((c || 0) / 100);
  const short = c => {
    const v = (c || 0) / 100, a = Math.abs(v);
    const f = a >= 1e6 ? (v / 1e6).toFixed(a >= 1e7 ? 0 : 1) + " mn" : a >= 1e3 ? (v / 1e3).toFixed(a >= 1e4 ? 0 : 1) + " bin" : v.toFixed(0);
    return "₺" + f.replace(".", ",");
  };
  const num = n => Number(n || 0).toLocaleString("tr-TR", {maximumFractionDigits: 2});
  const pct = (a, b) => !b ? null : Math.round((a - b) * 1000 / Math.abs(b)) / 10;
  const P = presets();
  let st = {preset: "month", from: P.month[0], to: P.month[1], tab: "summary", branch: api.branch(), sort: {products: "revenue", services: "revenue", customers: "revenue"}, data: null, loading: false, error: ""};
  try { const saved = JSON.parse(sessionStorage.getItem("vz-br") || "null"); if (saved?.from) st = {...st, ...saved, data: null, loading: false, error: ""}; } catch {}
  const remember = () => { try { sessionStorage.setItem("vz-br", JSON.stringify({preset: st.preset, from: st.from, to: st.to, tab: st.tab, branch: st.branch, sort: st.sort})); } catch {} };

  root.innerHTML = "";
  root.classList.add("br-root");
  const shell = document.createElement("div");
  const salesBox = document.createElement("section");
  salesBox.className = "panel br-panel br-sales"; salesBox.setAttribute("aria-live", "polite");
  root.append(shell, salesBox);
  // Satış listesi (en altta): üstteki dönem ve şube süzgeçlerine göre, en yeni en üstte, sunucuda sayfalanır.
  let sp = {page: 1, size: 15, data: null, loading: false, error: "", seq: 0};
  try { const raw = sessionStorage.getItem("vz-br-size"); const z = Number(raw); if (raw !== null && raw !== "" && [15, 50, 100, 0].includes(z)) sp.size = z; } catch {}
  async function loadSales(page = 1) {
    const seq = ++sp.seq; sp.loading = true; sp.error = ""; sp.page = page; drawSales();
    try {
      const q = new URLSearchParams({from: st.from, to: st.to, page: String(page), size: String(sp.size || "all")});
      if (api.isDealer()) q.set("branch", st.branch || "");
      const d = await api.fetch("/api/clinic/business-sales?" + q);
      if (seq !== sp.seq) return;
      sp.data = d; sp.page = d.page;
    } catch (e) { if (seq !== sp.seq) return; sp.error = e.message || tr("Satışlar yüklenemedi."); sp.data = null; }
    sp.loading = false; drawSales();
  }
  const WD = ["Pazar", "Pazartesi", "Salı", "Çarşamba", "Perşembe", "Cuma", "Cumartesi"];
  function pagesHtml(cur, pages) {
    if (pages <= 1) return "";
    const set = new Set([1, pages, cur - 1, cur, cur + 1].filter(n => n >= 1 && n <= pages)), list = [...set].sort((a, b) => a - b);
    let html = `<button type="button" data-br-page="${cur - 1}" ${cur <= 1 ? "disabled" : ""} aria-label="${esc(tr("Önceki sayfa"))}">‹</button>`, last = 0;
    for (const n of list) { if (n - last > 1) html += `<span class="vz-pg-gap">…</span>`; html += `<button type="button" data-br-page="${n}" ${n === cur ? 'aria-current="page" disabled' : ""}>${n}</button>`; last = n; }
    return html + `<button type="button" data-br-page="${cur + 1}" ${cur >= pages ? "disabled" : ""} aria-label="${esc(tr("Sonraki sayfa"))}">›</button>`;
  }
  function drawSales() {
    const d = sp.data, multi = api.isDealer() && !st.branch && api.branches().length > 1;
    const time = r => { const m = /T(\d{2}:\d{2})/.exec(r.at || ""); if (!m) return ""; try { return new Date(r.at).toLocaleTimeString("tr-TR", {hour: "2-digit", minute: "2-digit"}); } catch { return m[1]; } };
    const head = `<header><h3>${esc(tr("Satışlar"))}${d ? ` <small class="br-sales-count">(${num(d.total)})</small>` : ""}</h3>
      <small class="br-period">${esc(api.date(st.from))} – ${esc(api.date(st.to))}${api.isDealer() ? " · " + esc(st.branch ? (api.branches().find(b => b.id === st.branch)?.name || st.branch) : tr("Tüm şubeler")) : ""}</small></header>`;
    if (sp.loading && !d) { salesBox.innerHTML = head + `<p class="br-empty">${tr("Satışlar yükleniyor…")}</p>`; return; }
    if (sp.error) { salesBox.innerHTML = head + `<p class="br-empty br-err">${esc(sp.error)}</p>`; return; }
    if (!d || !d.rows.length) { salesBox.innerHTML = head + `<p class="br-empty">${tr("Bu dönemde satış yok.")}</p>`; return; }
    const cols = 7 + (multi ? 1 : 0);
    let lastDay = "", body = "";
    for (const r of d.rows) {
      if (r.date !== lastDay) { lastDay = r.date; const dt = new Date(r.date + "T12:00:00"); body += `<tr class="br-day"><th colspan="${cols}" scope="rowgroup">${esc(api.date(r.date))} · ${esc(tr(WD[dt.getDay()]))}</th></tr>`; }
      body += `<tr data-br-go="record/sales/${esc(encodeURIComponent(r.id))}" tabindex="0" title="${esc(tr("Satışı aç"))}">
        <td>${esc(time(r)) || "—"}</td>
        <td><strong>${esc(r.clientName || tr("Perakende"))}</strong>${r.patientName ? `<small class="kv-cell-note">${esc(r.patientName)}</small>` : ""}</td>
        <td class="br-sales-detail">${esc(r.detail)}</td>
        ${multi ? `<td>${esc(r.siteName || "—")}</td>` : ""}
        <td>${esc(r.clinician || "—")}</td><td>${esc(r.method || "—")}</td>
        <td class="num"><b>${money(r.amount)}</b></td>
        <td class="num">${r.open ? `<b class="neg">${money(r.open)}</b>` : `<span class="br-tag good">${tr("Ödendi")}</span>`}</td></tr>`;
    }
    const from = d.size ? (d.page - 1) * d.size + 1 : 1, to = d.size ? Math.min(d.total, d.page * d.size) : d.rows.length;
    salesBox.innerHTML = head + `<div class="table-wrap br-table${sp.loading ? " br-busy" : ""}" tabindex="0"><table data-no-page data-paged="1"><thead><tr>
        <th scope="col">${tr("Saat")}</th><th scope="col">${tr("Müşteri / hasta")}</th><th scope="col">${tr("İşlem")}</th>${multi ? `<th scope="col">${tr("Şube")}</th>` : ""}
        <th scope="col">${tr("Personel")}</th><th scope="col">${tr("Ödeme")}</th><th scope="col" class="num">${tr("Tutar")}</th><th scope="col" class="num">${tr("Kalan")}</th></tr></thead>
        <tbody>${body}</tbody>
        <tfoot><tr><th colspan="${cols - 2}" scope="row">${tr("Dönem toplamı")} · ${num(d.total)} ${tr("satış")} · ${tr("tahsil edilen")} ${money(d.sum.paid)}</th><td class="num"><b>${money(d.sum.revenue)}</b></td><td class="num">${d.sum.open ? `<b class="neg">${money(d.sum.open)}</b>` : "—"}</td></tr></tfoot></table></div>
      ${d.capped ? `<p class="br-note">${tr("Tümü seçiminde ilk")} ${num(d.rows.length)} ${tr("satış gösterilir; daha eskileri için sayfalı görünümü kullanın.")}</p>` : ""}
      <nav class="vet-pages vz-pager" aria-label="${esc(tr("Sayfalar"))}"><span class="vz-pg-info">${num(from)}–${num(to)} / ${num(d.total)}</span>
        <div class="vz-pg-pages">${d.size ? pagesHtml(d.page, d.pages) : ""}</div>
        <label class="vz-pg-size">${tr("Sayfa başına")} <select data-br-size>${[[15, "15"], [50, "50"], [100, "100"], [0, tr("Tümü")]].map(([v, t]) => `<option value="${v}" ${sp.size === v ? "selected" : ""}>${t}</option>`).join("")}</select></label></nav>`;
  }
  salesBox.addEventListener("click", e => {
    const b = e.target.closest("[data-br-page]");
    if (b && !b.disabled) { loadSales(Number(b.dataset.brPage)); salesBox.scrollIntoView({block: "start", behavior: RM ? "auto" : "smooth"}); return; }
    const row = e.target.closest("[data-br-go]"); if (row) api.go(row.dataset.brGo);
  });
  salesBox.addEventListener("keydown", e => { if ((e.key === "Enter" || e.key === " ") && e.target.matches("tr[data-br-go]")) { e.preventDefault(); e.target.click(); } });
  salesBox.addEventListener("change", e => { if (e.target.matches("[data-br-size]")) { sp.size = Number(e.target.value); try { sessionStorage.setItem("vz-br-size", String(sp.size)); } catch {} loadSales(1); } });

  async function load() {
    st.loading = true; st.error = ""; draw();
    try {
      const q = new URLSearchParams({from: st.from, to: st.to});
      if (api.isDealer()) q.set("branch", st.branch || "");
      loadSales(1);
      st.data = await api.fetch("/api/clinic/business-report?" + q);
    } catch (e) { st.error = e.message || tr("Rapor yüklenemedi."); st.data = null; }
    st.loading = false; remember(); draw(true);
  }

  // ── çizim yardımcıları
  const delta = (cur, prev, inverse = false) => {
    if (!cur && !prev) return `<span class="br-delta">—</span>`;
    const p = pct(cur, prev);
    if (p === null) return `<span class="br-delta">${tr("önceki dönem yok")}</span>`;
    const good = inverse ? p <= 0 : p >= 0;
    return `<span class="br-delta ${good ? "up" : "down"}" title="${esc(tr("Önceki eşit dönem"))}: ${esc(money(prev))}">${p >= 0 ? "▲" : "▼"} %${Math.abs(p).toLocaleString("tr-TR")}</span>`;
  };
  const card = (label, value, cur, prev, opts = {}) => `<article class="br-kpi ${opts.tone || ""}"${opts.go ? ` data-br-tab="${opts.go}" role="button" tabindex="0"` : ""}>
    <span>${esc(tr(label))}</span><strong data-count="${opts.raw ?? value}" data-kind="${opts.kind || "money"}">${opts.kind === "count" ? num(value) : money(value)}</strong>
    ${prev === undefined ? (opts.note ? `<small>${esc(opts.note)}</small>` : "") : delta(cur, prev, opts.inverse)}${opts.sub ? `<small>${opts.sub}</small>` : ""}</article>`;

  function columnChart(rows) {
    if (!rows.length) return `<p class="br-empty">${tr("Bu dönemde kayıt yok.")}</p>`;
    const W = 720, H = 240, L = 54, B = 26, T = 12, max = Math.max(1, ...rows.map(r => Math.max(r.revenue, r.collected, r.expenses))), min = Math.min(0, ...rows.map(r => r.profit));
    const span = max - min || 1, y = v => T + (H - T - B) * (max - v) / span, bw = (W - L - 8) / rows.length;
    const lab = k => st.data.grain === "month" ? k.slice(5, 7) + "." + k.slice(2, 4) : k.slice(8, 10) + "." + k.slice(5, 7);
    const every = Math.ceil(rows.length / 12);
    const grid = [0, .25, .5, .75, 1].map(f => { const v = min + span * f; return `<line x1="${L}" x2="${W}" y1="${y(v)}" y2="${y(v)}" class="br-grid"/><text x="${L - 6}" y="${y(v) + 4}" text-anchor="end" class="br-axis">${esc(short(v))}</text>`; }).join("");
    const bars = rows.map((r, i) => {
      const x = L + i * bw + bw * .12, w = Math.max(2, bw * .76);
      return `<g class="br-col" style="--i:${i}"><title>${esc(r.key)}\n${esc(tr("Ciro"))}: ${esc(money(r.revenue))}\n${esc(tr("Brüt kâr"))}: ${esc(money(r.profit))}\n${esc(tr("Tahsilat"))}: ${esc(money(r.collected))}\n${esc(tr("Gider"))}: ${esc(money(r.expenses))}\n${esc(tr("Satış"))}: ${r.count}</title>
        <rect x="${x}" y="${y(Math.max(0, r.revenue))}" width="${w}" height="${Math.max(0, y(0) - y(r.revenue))}" rx="3" class="br-bar"/>
        ${r.expenses ? `<rect x="${x + w * .6}" y="${y(r.expenses)}" width="${w * .4}" height="${Math.max(0, y(0) - y(r.expenses))}" rx="2" class="br-bar exp"/>` : ""}
        ${i % every === 0 ? `<text x="${x + w / 2}" y="${H - 8}" text-anchor="middle" class="br-axis">${esc(lab(r.key))}</text>` : ""}</g>`;
    }).join("");
    const pts = rows.map((r, i) => `${L + i * bw + bw / 2},${y(r.profit)}`).join(" ");
    const cpts = rows.map((r, i) => `${L + i * bw + bw / 2},${y(r.collected)}`).join(" ");
    return `<svg viewBox="0 0 ${W} ${H}" class="br-chart" role="img" aria-label="${esc(tr("Dönem grafiği"))}">${grid}${bars}
      <polyline points="${cpts}" class="br-line col" pathLength="1"/><polyline points="${pts}" class="br-line" pathLength="1"/></svg>
      <div class="br-legend"><span class="k rev"></span>${tr("Ciro")}<span class="k pro"></span>${tr("Brüt kâr")}<span class="k col"></span>${tr("Tahsilat")}<span class="k exp"></span>${tr("Gider")}</div>`;
  }
  function hbars(rows, value, label, fmt, link) {
    if (!rows.length) return `<p class="br-empty">${tr("Bu dönemde kayıt yok.")}</p>`;
    const max = Math.max(1, ...rows.map(r => Math.abs(value(r))));
    return `<ol class="br-hbars">${rows.map((r, i) => `<li${link ? ` ${link(r)}` : ""} style="--i:${i}"><span class="n">${i + 1}</span><span class="t">${esc(label(r))}</span>
      <span class="b"><i class="${value(r) < 0 ? "neg" : ""}" style="--w:${Math.max(1.5, Math.abs(value(r)) * 100 / max)}%"></i></span><b>${esc(fmt(r))}</b></li>`).join("")}</ol>`;
  }
  function donut(rows, value, label, fmt = r => money(value(r))) {
    const total = rows.reduce((a, r) => a + Math.max(0, value(r)), 0);
    if (!total) return `<p class="br-empty">${tr("Bu dönemde kayıt yok.")}</p>`;
    let off = 0;
    const segs = rows.slice(0, 8).map((r, i) => { const f = Math.max(0, value(r)) / total, s = `<circle r="15.9" cx="18" cy="18" pathLength="100" class="br-seg s${i}" style="--d:${(f * 100).toFixed(2)};--o:${(-off * 100).toFixed(2)};--i:${i}"><title>${esc(label(r))}: ${esc(fmt(r))} (%${(f * 100).toFixed(1)})</title></circle>`; off += f; return s; }).join("");
    return `<div class="br-donut"><svg viewBox="0 0 36 36">${segs}</svg><ul>${rows.slice(0, 8).map((r, i) => `<li><span class="k s${i}"></span>${esc(label(r))}<b>${esc(fmt(r))}</b><small>%${(value(r) * 100 / total).toFixed(1)}</small></li>`).join("")}</ul></div>`;
  }
  const table = (cols, rows, link) => rows.length ? `<div class="table-wrap br-table" tabindex="0"><table><thead><tr>${cols.map(c => `<th scope="col"${c.num ? ' class="num"' : ""}>${esc(tr(c.t))}</th>`).join("")}</tr></thead><tbody>${rows.map(r => `<tr${link ? ` ${link(r)}` : ""}>${cols.map(c => `<td${c.num ? ' class="num"' : ""}>${c.f(r)}</td>`).join("")}</tr>`).join("")}</tbody></table></div>` : `<p class="br-empty">${tr("Bu dönemde kayıt yok.")}</p>`;
  const panel = (title, body, extra = "") => `<section class="panel br-panel"><header><h3>${esc(tr(title))}</h3>${extra}</header>${body}</section>`;
  const sorter = (group, opts) => `<div class="br-seg-tabs" role="group">${opts.map(([k, t]) => `<button type="button" data-br-sort="${group}:${k}" aria-pressed="${st.sort[group] === k}">${esc(tr(t))}</button>`).join("")}</div>`;
  const linkOwner = r => r.id ? `data-br-go="owner/${esc(encodeURIComponent(r.id))}" tabindex="0" title="${esc(tr("Hasta sahibi kartını aç"))}"` : "";
  const linkItem = r => r.id ? `data-br-go="record/products/${esc(encodeURIComponent(r.id))}" tabindex="0"` : `data-br-search="${esc(r.name)}" tabindex="0" title="${esc(tr("Bu kalemin satışlarını göster"))}"`;
  const linkStaff = r => r.name && r.name !== "Belirtilmemiş" ? `data-br-staff="${esc(r.name)}" tabindex="0" title="${esc(tr("Bu personelin satışlarını göster"))}"` : "";
  const marginTag = (m, known = true) => !known ? `<span class="br-tag warn" title="${esc(tr("Alış maliyeti girilmemiş; kâr gerçeğinden yüksek görünebilir."))}">${tr("maliyet yok")}</span>` : `<span class="br-tag ${m >= 40 ? "good" : m >= 15 ? "" : "bad"}">%${num(m)}</span>`;

  // ── sekmeler
  function summary(d) {
    const k = d.kpi, p = d.previous;
    return `<div class="br-grid2">${panel("Ciro, kâr, tahsilat ve gider", columnChart(d.timeline), `<small>${esc(tr({day: "Günlük", week: "Haftalık", month: "Aylık"}[d.grain]))}</small>`)}
      ${panel("Ödeme yöntemleri (tahsilat)", donut(d.methods, r => r.amount, r => r.name))}</div>
      <div class="br-grid3">${panel("En çok kazandıran hizmetler", hbars(d.services.byRevenue.slice(0, 6), r => r.revenue, r => r.name, r => short(r.revenue), linkItem), `<button class="button small" data-br-tab="services">${tr("Tümü")}</button>`)}
      ${panel("En çok satılan ürünler", hbars(d.products.byQty.slice(0, 6), r => r.qty, r => r.name, r => num(r.qty) + " " + tr("adet"), linkItem), `<button class="button small" data-br-tab="products">${tr("Tümü")}</button>`)}
      ${panel("En değerli müşteriler", hbars(d.customers.byRevenue.slice(0, 6), r => r.revenue, r => r.name, r => short(r.revenue), linkOwner), `<button class="button small" data-br-tab="customers">${tr("Tümü")}</button>`)}</div>
      <div class="br-grid3">${panel("Personel cirosu", hbars(d.staff.slice(0, 6), r => r.revenue, r => r.name, r => short(r.revenue), linkStaff), `<button class="button small" data-br-tab="staff">${tr("Tümü")}</button>`)}
      ${panel("Haftanın günlerine göre ciro", hbars(d.weekday, r => r.revenue, r => tr(r.name), r => short(r.revenue)))}
      ${panel("Türlere göre ciro", hbars(d.species.slice(0, 7), r => r.revenue, r => tr(r.name), r => short(r.revenue)))}</div>
      ${(d.branchBreakdown || []).length > 1 ? panel("Şubelere göre ciro ve net kâr", hbars(d.branchBreakdown, r => r.revenue, r => r.name, r => `${short(r.revenue)} · ${tr("net")} ${short(r.netProfit)}`), `<button class="button small" data-br-tab="branches">${tr("Şube karşılaştırması")}</button>`) : ""}
      ${panel("Önemli bulgular", insights(d))}`;
  }
  function insights(d) {
    const k = d.kpi, p = d.previous, out = [];
    const ch = pct(k.revenue, p.revenue);
    if (ch !== null) out.push([ch >= 0 ? "good" : "bad", `${tr("Ciro önceki döneme göre")} %${Math.abs(ch).toLocaleString("tr-TR")} ${ch >= 0 ? tr("arttı") : tr("azaldı")} (${money(p.revenue)} → ${money(k.revenue)}).`]);
    const best = d.services.byProfit[0] || d.products.byProfit[0];
    if (best) out.push(["good", `${tr("En çok kâr ettiren kalem")}: ${best.name} · ${money(best.profit)} (${tr("marj")} %${num(best.margin)}).`]);
    const low = [...d.products.byRevenue].filter(r => r.costKnown && r.revenue > 0).sort((a, b) => a.margin - b.margin)[0];
    if (low && low.margin < 15) out.push(["bad", `${tr("Düşük kârlı ürün")}: ${low.name} · ${tr("marj")} %${num(low.margin)}. ${tr("Satış fiyatını veya alış maliyetini gözden geçirin.")}`]);
    if (k.costUnknown) out.push(["warn", `${k.costUnknown} ${tr("satışta alış maliyeti bilinmeyen ürün var; stok partisi veya alış faturası girerseniz kâr kesinleşir.")}`]);
    if (d.debt.total) out.push(["warn", `${tr("Açık alacak")}: ${money(d.debt.total)} · ${d.debt.count} ${tr("müşteri")}. ${tr("90 günü geçen")}: ${money(d.debt.aging[3] + d.debt.aging[4])}.`]);
    if (k.customers) out.push(["", `${k.customers} ${tr("müşteri satın aldı")}: ${k.newCustomers} ${tr("yeni")}, ${k.returningCustomers} ${tr("tekrar gelen")} (%${Math.round(k.returningCustomers * 100 / k.customers)}).`]);
    if (k.appointments?.total) out.push([k.appointments.noshow / k.appointments.total > .1 ? "bad" : "", `${tr("Randevu")}: ${k.appointments.total} · ${tr("gelmedi")} ${k.appointments.noshow} · ${tr("iptal")} ${k.appointments.cancel}.`]);
    if (d.stock.idleCount) out.push(["warn", `${d.stock.idleCount} ${tr("stoklu ürün bu dönemde hiç satılmadı")} (${tr("bağlı stok değeri")} ${money(d.stock.idle.reduce((a, r) => a + r.value, 0))}).`]);
    const wd = [...d.weekday].sort((a, b) => b.revenue - a.revenue)[0];
    if (wd?.revenue) out.push(["", `${tr("En yoğun gün")}: ${tr(wd.name)} (${money(wd.revenue)}).`]);
    return `<ul class="br-insights">${out.map(([c, t]) => `<li class="${c}">${esc(t)}</li>`).join("") || `<li>${tr("Bu dönemde kayıt yok.")}</li>`}</ul>`;
  }
  function pnl(d) {
    const k = d.kpi, p = d.previous;
    const row = (t, a, b, o = {}) => `<tr class="${o.cls || ""}"><th scope="row">${esc(tr(t))}</th><td class="num">${o.sign && a > 0 ? "−" : ""}${money(a)}</td><td class="num">${o.sign && b > 0 ? "−" : ""}${money(b)}</td><td class="num">${delta(a, b, o.inverse)}</td></tr>`;
    return `<div class="br-grid2">${panel("Kâr / zarar tablosu", `<div class="table-wrap br-table"><table class="br-pnl"><thead><tr><th></th><th class="num">${tr("Bu dönem")}</th><th class="num">${tr("Önceki dönem")}</th><th class="num">${tr("Değişim")}</th></tr></thead><tbody>
      ${row("Tahsil edilen satış (KDV dahil)", k.revenue, p.revenue)}${row("KDV", k.vat, p.vat, {sign: true, inverse: true})}${row("Net satış", k.net, p.net, {cls: "sub"})}
      ${row("Satılan malın maliyeti", k.cost, p.cost, {sign: true, inverse: true})}${row("Brüt kâr", k.grossProfit, p.grossProfit, {cls: "sub"})}
      ${row("Giderler (kasa)", k.expenses, p.expenses, {sign: true, inverse: true})}${row("Diğer gelirler", k.otherIncome, p.otherIncome)}
      ${row(k.netProfit >= 0 ? "Net kâr" : "Net zarar", k.netProfit, p.netProfit, {cls: "total " + (k.netProfit >= 0 ? "pos" : "neg")})}</tbody></table></div>
      <p class="br-note">${tr("Brüt kâr marjı")}: <b>%${num(k.margin)}</b>. ${tr("Maliyet, ürünün stok partilerindeki ağırlıklı alış fiyatından; yoksa son alış faturasından hesaplanır. Hizmetlerin maliyeti 0 kabul edilir.")} ${tr("Kısmi ödemede satışın kârı, alınan para oranında tahsilat gününe yazılır.")}${k.unpaidSales > 0 ? ` ${tr("Dönemde yapılıp tahsil edilmeyen")}: <b>${money(k.unpaidSales)}</b> (${tr("açık alacakta")}).` : ""}</p>`)}
      ${panel("Nakit akışı", `<div class="br-flow">${[["Kasaya giren", k.cashIn, "in"], ["Kasadan çıkan", k.cashOut, "out"], ["Net nakit", k.cashIn - k.cashOut, k.cashIn >= k.cashOut ? "in" : "out"]].map(([t, v, c]) => `<div class="${c}"><span>${esc(tr(t))}</span><strong data-count="${v}" data-kind="money">${money(v)}</strong></div>`).join("")}</div>
        <dl class="br-dl">${[["Satış anında alınan ve sonraki tahsilatlar", k.cashIn - k.otherIncome], ["Diğer gelirler", k.otherIncome], ["Kasa giderleri", k.expenses], ["Tedarikçi ödemeleri", k.supplierPayments], ["Stok alışları (fatura toplamı)", k.purchases], ["Silinen borçlar (kasaya girmez)", k.writeOffs]].map(([t, v]) => `<div><dt>${esc(tr(t))}</dt><dd>${money(v)}</dd></div>`).join("")}</dl>`)}</div>
      ${panel("Dönemlere göre kâr", columnChart(d.timeline))}`;
  }
  function items(d, kind) {
    const g = d[kind], by = st.sort[kind], rows = by === "profit" ? g.byProfit : by === "qty" ? g.byQty : g.byRevenue;
    const val = by === "profit" ? r => r.profit : by === "qty" ? r => (kind === "services" ? r.count : r.qty) : r => r.revenue;
    const fmt = by === "qty" ? r => num(kind === "services" ? r.count : r.qty) + " " + tr(kind === "services" ? "işlem" : "adet") : r => short(val(r));
    return `${panel(kind === "products" ? "Ürün performansı" : "Hizmet performansı", hbars(rows.slice(0, 10), val, r => r.name, fmt, linkItem), sorter(kind, [["revenue", "Ciro"], ["profit", "Kâr"], ["qty", kind === "services" ? "İşlem sayısı" : "Satış adedi"]]))}
      ${panel(`${kind === "products" ? "Tüm ürünler" : "Tüm hizmetler"} (${g.total})`, table([
        {t: kind === "products" ? "Ürün" : "Hizmet", f: r => `<strong>${esc(r.name)}</strong>${r.category ? `<small class="kv-cell-note">${esc(r.category)}</small>` : ""}`},
        {t: "Adet", num: true, f: r => num(r.qty)}, {t: "İşlem", num: true, f: r => num(r.count)}, {t: "Müşteri", num: true, f: r => num(r.customers)},
        {t: "Ciro", num: true, f: r => money(r.revenue)}, {t: "Maliyet", num: true, f: r => r.costKnown ? money(r.cost) : "—"},
        {t: "Kâr", num: true, f: r => `<b class="${r.profit < 0 ? "neg" : ""}">${money(r.profit)}</b>`}, {t: "Marj", num: true, f: r => marginTag(r.margin, r.costKnown)}], rows, linkItem))}`;
  }
  function customers(d) {
    const by = st.sort.customers, g = d.customers, rows = by === "profit" ? g.byProfit : by === "visits" ? g.byVisits : g.byRevenue;
    const val = by === "profit" ? r => r.profit : by === "visits" ? r => r.visits : r => r.revenue;
    return `${panel("Müşteri sıralaması", hbars(rows.slice(0, 10), val, r => r.name, r => by === "visits" ? r.visits + " " + tr("ziyaret") : short(val(r)), linkOwner), sorter("customers", [["revenue", "En çok harcayan"], ["profit", "En çok kazandıran"], ["visits", "En çok ziyaret eden"]]))}
      ${panel(`${tr("Müşteriler")} (${g.total})`, table([{t: "Müşteri", f: r => `<strong>${esc(r.name)}</strong><small class="kv-cell-note">${esc(r.phone)}</small>`},
        {t: "Ziyaret", num: true, f: r => num(r.visits)}, {t: "İşlem", num: true, f: r => num(r.count)}, {t: "Ciro", num: true, f: r => money(r.revenue)},
        {t: "Kâr", num: true, f: r => money(r.profit)}, {t: "Ort. sepet", num: true, f: r => money(r.avgTicket)}, {t: "Son ziyaret", f: r => esc(api.date(r.last))},
        {t: "Borç", num: true, f: r => r.debt ? `<b class="neg">${money(r.debt)}</b>` : "—"}], rows, linkOwner))}`;
  }
  function staff(d) {
    const total = d.staff.reduce((a, r) => a + r.revenue, 0) || 1;
    return `<div class="br-grid2">${panel("Personele göre ciro", hbars(d.staff.slice(0, 12), r => r.revenue, r => r.name, r => short(r.revenue), linkStaff))}
      ${panel("Personele göre brüt kâr", hbars([...d.staff].sort((a, b) => b.profit - a.profit).slice(0, 12), r => r.profit, r => r.name, r => short(r.profit), linkStaff))}</div>
      ${panel("Personel performansı", table([{t: "Personel", f: r => `<strong>${esc(r.name)}</strong>`}, {t: "Satış", num: true, f: r => num(r.count)},
        {t: "Ciro", num: true, f: r => money(r.revenue)}, {t: "Pay", num: true, f: r => "%" + num(r.revenue * 100 / total)}, {t: "Brüt kâr", num: true, f: r => money(r.profit)},
        {t: "Ort. sepet", num: true, f: r => money(r.avgTicket)}, {t: "Müşteri", num: true, f: r => num(r.customers)}, {t: "Muayene", num: true, f: r => num(r.exams)}, {t: "Randevu", num: true, f: r => num(r.appointments)},
        ...((d.branchBreakdown || []).length > 1 ? [{t: "Şubeye göre", f: r => (r.branches || []).map(b => `<small class="kv-cell-note">${esc(b.name)} · ${money(b.revenue)}</small>`).join("") || "—"}] : [])], d.staff, linkStaff)
        + `<p class="br-note">${tr("Satışlar, satış kaydındaki Personel alanına göre gruplanır. Personeli boş satışlar \"Belirtilmemiş\" altında görünür.")}</p>`)}`;
  }
  // Şubeler: ortak kayıt/depo kullanılsa da işlemler girildiği şubeye göre ayrılır.
  function branchesTab(d) {
    const rows = d.branchBreakdown || [];
    if (!rows.length) return `<p class="br-empty">${tr("Bu dönemde kayıt yok.")}</p>`;
    const total = rows.reduce((a, r) => a + r.revenue, 0) || 1;
    const names = rows.map(r => r.name);
    const matrix = d.staff.filter(s => (s.branches || []).length).slice(0, 40);
    const cell = (s, id) => { const x = (s.branches || []).find(b => b.id === id); return x ? `${money(x.revenue)}<small class="kv-cell-note">${num(x.count)} ${tr("satış")}</small>` : "—"; };
    return `<div class="br-grid2">${panel("Şubelere göre ciro", hbars(rows, r => r.revenue, r => r.name, r => short(r.revenue)))}
      ${panel("Şubelere göre net kâr", hbars([...rows].sort((a, b) => b.netProfit - a.netProfit), r => Math.max(0, r.netProfit), r => r.name, r => money(r.netProfit)))}</div>
      ${panel("Şube karşılaştırması", table([{t: "Şube", f: r => `<strong>${esc(r.name)}</strong>`}, {t: "Satış", num: true, f: r => num(r.count)},
        {t: "Ciro", num: true, f: r => money(r.revenue)}, {t: "Pay", num: true, f: r => "%" + num(r.revenue * 100 / total)}, {t: "Brüt kâr", num: true, f: r => money(r.profit)},
        {t: "Tahsilat", num: true, f: r => money(r.cashIn)}, {t: "Gider", num: true, f: r => money(r.expenses)}, {t: "Diğer gelir", num: true, f: r => money(r.income)},
        {t: "Tedarikçi ödemesi", num: true, f: r => money(r.supplier)},
        {t: "Net kâr", num: true, f: r => `<b class="${r.netProfit < 0 ? "neg" : ""}">${money(r.netProfit)}</b>`}, {t: "Müşteri", num: true, f: r => num(r.customers)},
        {t: "Ort. sepet", num: true, f: r => money(r.avgTicket)}, {t: "Muayene", num: true, f: r => num(r.exams)},
        {t: "Randevu", num: true, f: r => `${num(r.apptDone)} / ${num(r.appointments)}`}], rows)
        + `<p class="br-note">${tr("Satış, muayene ve randevular, işlemi yapan personelin şubesine yazılır (iki şubede çalışan personelde ve personel seçilmeyen kayıtlarda kaydın girildiği şube). Tahsilat ve giderler girildiği şubeye yazılır. Şubeler hasta, müşteri ve stok kayıtlarını ortak kullansa da raporlar ayrı hesaplanır.")}</p>`)}
      ${matrix.length ? panel("Personel × şube cirosu", table([{t: "Personel", f: r => `<strong>${esc(r.name)}</strong>`}, ...rows.map(b => ({t: b.name, num: true, f: r => cell(r, b.id)})),
        {t: "Toplam", num: true, f: r => `<b>${money(r.revenue)}</b>`}], matrix, linkStaff)) : ""}`;
  }
  function debt(d) {
    const ag = ["0–30 gün", "31–60 gün", "61–90 gün", "91–180 gün", "180+ gün"].map((t, i) => ({name: t, v: d.debt.aging[i]}));
    return `<div class="br-grid2">${panel("Alacak yaşlandırması", hbars(ag, r => r.v, r => tr(r.name), r => money(r.v)) + `<p class="br-note">${tr("Toplam açık alacak")}: <b>${money(d.debt.total)}</b> · ${d.debt.count} ${tr("müşteri")}. ${tr("Bugün itibarıyla, seçilen dönemden bağımsızdır.")}</p>`)}
      ${panel("Tahsilat yöntemleri", donut(d.methods, r => r.amount, r => r.name) + `<p class="br-note">${tr("Dönemde silinen borç")}: <b>${money(d.kpi.writeOffs)}</b> (${tr("kasaya girmez")}).</p>`)}</div>
      ${panel("En yüksek borçlu müşteriler", table([{t: "Müşteri", f: r => `<strong>${esc(r.name)}</strong><small class="kv-cell-note">${esc(r.phone)}</small>`}, {t: "Borç", num: true, f: r => `<b class="neg">${money(r.debt)}</b>`}], d.debt.top, linkOwner),
        api.canDebt() ? `<button class="button small" data-br-go="borc-hatirlatma">${tr("Borç hatırlatma gönder")}</button>` : "")}`;
  }
  function stock(d) {
    return `${panel("Stok değeri", `<div class="br-flow"><div class="in"><span>${tr("Eldeki stok (alış değeriyle)")}</span><strong data-count="${d.stock.value}" data-kind="money">${money(d.stock.value)}</strong></div><div class="out"><span>${tr("Dönemde hiç satılmayan stoklu ürün")}</span><strong>${num(d.stock.idleCount)}</strong></div></div>`)}
      ${panel("Satılmayan stoklar (bağlı sermaye)", table([{t: "Ürün", f: r => `<strong>${esc(r.name)}</strong>`}, {t: "Stok", num: true, f: r => num(r.stock)}, {t: "Alış değeri", num: true, f: r => money(r.value)}, {t: "Satış fiyatı", num: true, f: r => money(r.price)}], d.stock.idle, linkItem))}`;
  }
  function expenses(d) {
    return `<div class="br-grid2">${panel("Gider dağılımı", hbars(d.expenseGroups.slice(0, 12), r => r.amount, r => r.name, r => money(r.amount)))}
      ${panel("Gider özeti", table([{t: "Kalem", f: r => esc(tr(r[0]))}, {t: "Bu dönem", num: true, f: r => money(r[1])}, {t: "Önceki", num: true, f: r => money(r[2])}, {t: "Değişim", num: true, f: r => delta(r[1], r[2], true)}],
        [["Kasa giderleri", d.kpi.expenses, d.previous.expenses], ["Tedarikçi ödemeleri", d.kpi.supplierPayments, d.previous.supplierPayments], ["Stok alışları", d.kpi.purchases, d.previous.purchases]]))}</div>
      ${panel("Gider kalemleri", table([{t: "Açıklama", f: r => esc(r.name)}, {t: "Adet", num: true, f: r => num(r.count)}, {t: "Tutar", num: true, f: r => money(r.amount)}], d.expenseGroups))}`;
  }

  // ── Hastalar: kedi-köpek ve diğer türler simgelerle (her simge = belirli sayıda hasta), yaş, cinsiyet, ırk, uygulamalar
  const ICON = {
    cat: `<path d="M5 9 4 2l5 4h6l5-4-1 7c1 1.3 1.5 2.8 1.5 4.3C20.5 18 16.7 21 12 21s-8.5-3-8.5-7.7C3.5 11.8 4 10.3 5 9Z"/><circle cx="9" cy="13" r="1.2" class="e"/><circle cx="15" cy="13" r="1.2" class="e"/><path d="m11 16 1 .8 1-.8" class="m"/>`,
    dog: `<path d="M7 5c1.6-1.3 3.2-2 5-2s3.4.7 5 2l3.3-.8c.9 2.6.6 5.6-1.3 7.6.4.9.5 1.8.5 2.7C19.5 18.6 16.2 21 12 21s-7.5-2.4-7.5-6.5c0-.9.1-1.8.5-2.7C3.1 9.8 2.8 6.8 3.7 4.2L7 5Z"/><circle cx="9.2" cy="12" r="1.2" class="e"/><circle cx="14.8" cy="12" r="1.2" class="e"/><ellipse cx="12" cy="15.6" rx="1.7" ry="1.2" class="e"/>`,
    bird: `<path d="M15 4a4 4 0 0 1 4 4l2.5 1.2L19 10.5V12c0 4.4-3.6 8-8 8H4l3-3.3C5.2 15 4.3 12.6 5 10.2 5.8 7.3 8.7 6 11.4 6.6 12 5 13.4 4 15 4Z"/><circle cx="15.5" cy="8" r="1" class="e"/>`,
    rabbit: `<path d="M9 2c1.4 0 2 2.6 2 6v1.2c.3-.1.7-.2 1-.2s.7.1 1 .2V8c0-3.4.6-6 2-6s2 3.4 1.2 7.4C18.5 10.8 19.5 13 19.5 15c0 3.6-3.4 6-7.5 6s-7.5-2.4-7.5-6c0-2 1-4.2 2.8-5.6C6.5 5.4 7.6 2 9 2Z"/><circle cx="9.6" cy="14" r="1.1" class="e"/><circle cx="14.4" cy="14" r="1.1" class="e"/>`,
    farm: `<path d="M4 7c-1.4-.2-2.2-1.4-2-2.6 1.5.1 2.6.6 3.4 1.5C6.6 5 8.2 4.5 10 4.5h4c1.8 0 3.4.5 4.6 1.4.8-.9 1.9-1.4 3.4-1.5.2 1.2-.6 2.4-2 2.6.6.9 1 2 1 3.3V16c0 2.8-2.9 5-6.5 5h-5C5.9 21 3 18.8 3 16v-5.7C3 9 3.4 7.9 4 7Z"/><circle cx="9" cy="11" r="1.1" class="e"/><circle cx="15" cy="11" r="1.1" class="e"/><ellipse cx="12" cy="16.5" rx="3.2" ry="2" class="e"/>`,
    paw: `<circle cx="6" cy="9" r="2.2"/><circle cx="10" cy="5.5" r="2.2"/><circle cx="14" cy="5.5" r="2.2"/><circle cx="18" cy="9" r="2.2"/><path d="M12 10.5c2.5 0 6 4 6 6.5 0 2.2-1.8 3-3.4 3-1 0-1.8-.5-2.6-.5s-1.6.5-2.6.5C7.8 20 6 19.2 6 17c0-2.5 3.5-6.5 6-6.5Z"/>`,
  };
  const kindOf = n => { const s = String(n || "").toLocaleLowerCase("tr-TR");
    return /kedi|cat/.test(s) ? "cat" : /köpek|kopek|dog/.test(s) ? "dog" : /kuş|kus|papağan|muhabbet|kanarya|bird/.test(s) ? "bird"
      : /tavşan|tavsan|hamster|gine|şinşilla|rabbit/.test(s) ? "rabbit" : /sığır|inek|buzağı|koyun|keçi|manda|at\b|sigir|keci/.test(s) ? "farm" : "paw"; };
  const icon = (n, cls = "") => `<svg viewBox="0 0 24 24" class="br-ico ${kindOf(n)} ${cls}" aria-hidden="true">${ICON[kindOf(n)]}</svg>`;
  function pictogram(rows, value) {
    rows = rows.filter(r => value(r) > 0).slice(0, 6);
    if (!rows.length) return `<p class="br-empty">${tr("Bu dönemde kayıt yok.")}</p>`;
    const max = Math.max(...rows.map(value)), unit = Math.max(1, Math.ceil(max / 20));
    let k = 0;
    return `<div class="br-picto">${rows.map(r => { const n = value(r), full = Math.floor(n / unit), part = (n % unit) / unit;
      const icons = Array.from({length: full}, () => `<i style="--k:${k++}">${icon(r.name)}</i>`).join("") + (part > 0 ? `<i class="part" style="--k:${k++};--p:${(part * 100).toFixed(0)}%">${icon(r.name)}</i>` : "");
      return `<div class="br-picto-row"><span class="br-picto-name">${icon(r.name, "big")}<b>${esc(tr(r.name))}</b></span><span class="br-picto-icons">${icons}</span><strong>${num(n)}</strong></div>`; }).join("")}
      <p class="br-note">${icon("Kedi", "tiny")} = ${num(unit)} ${tr("hasta")}</p></div>`;
  }
  function patientsTab(d) {
    const P = d.patients;
    if (!P) return `<p class="br-empty">${tr("Hasta raporu için Yenile düğmesine basın.")}</p>`;
    const tile = (t, v, cls = "", go = "") => `<article class="br-kpi ${cls}"${go ? ` data-br-go="${go}" role="button" tabindex="0"` : ""}><span>${esc(tr(t))}</span><strong data-count="${v}" data-kind="count">${num(v)}</strong></article>`;
    const cats = P.species.filter(r => kindOf(r.name) === "cat").reduce((a, r) => a + r.active, 0), dogs = P.species.filter(r => kindOf(r.name) === "dog").reduce((a, r) => a + r.active, 0);
    const duo = cats + dogs ? `<div class="br-duo" role="img" aria-label="${esc(tr("Kedi"))} ${cats}, ${esc(tr("Köpek"))} ${dogs}">
        <div class="cat" style="--w:${Math.max(8, cats * 100 / (cats + dogs)).toFixed(1)}%">${icon("Kedi", "big")}<b>${num(cats)}</b><small>${tr("Kedi")} · %${Math.round(cats * 100 / (cats + dogs))}</small></div>
        <div class="dog" style="--w:${Math.max(8, dogs * 100 / (cats + dogs)).toFixed(1)}%">${icon("Köpek", "big")}<b>${num(dogs)}</b><small>${tr("Köpek")} · %${Math.round(dogs * 100 / (cats + dogs))}</small></div></div>` : "";
    return `<div class="br-kpis">${tile("Dönemde görülen hasta", P.active, "accent")}${tile("Yeni kayıtlı hasta", P.new, "good")}${tile("Muayene", P.exams)}${tile("Tedavi işlemi", P.treatments)}
        ${tile("Aşı ve takip uygulaması", P.care.reduce((a, r) => a + r.count, 0))}${tile("Geciken planlı uygulama", P.overdue, P.overdue ? "bad" : "", P.overdue ? "followups" : "")}${tile("Kayıtlı hasta (toplam)", P.registered)}</div>
      ${duo ? panel("Kedi mi köpek mi?", duo) : ""}
      <div class="br-grid2">${panel("Türlere göre görülen hasta", pictogram(P.species, r => r.active))}
      ${panel("Türlere göre yeni hasta", pictogram([...P.species].sort((a, b) => b.new - a.new), r => r.new))}</div>
      <div class="br-grid3">${panel("Yaş grupları (görülen hasta)", hbars(P.ages, r => r.count, r => r.name === "?" ? tr("Doğum tarihi yok") : `${r.name} ${tr("yaş")}`, r => num(r.count)))}
      ${panel("Cinsiyet", donut(P.sexes, r => r.count, r => tr(r.name), r => num(r.count)))}
      ${panel("Uygulamalar", hbars(P.care, r => r.count, r => tr(r.name), r => num(r.count)))}</div>
      <div class="br-grid2">${panel("En sık görülen ırklar", hbars(P.breeds, r => r.count, r => r.name, r => num(r.count)))}
      ${panel("Türlere göre özet", table([{t: "Tür", f: r => `<span class="br-sp">${icon(r.name, "tiny")}<strong>${esc(tr(r.name))}</strong></span>`}, {t: "Görülen", num: true, f: r => num(r.active)}, {t: "Yeni", num: true, f: r => num(r.new)},
        {t: "Muayene", num: true, f: r => num(r.exams)}, {t: "Uygulama", num: true, f: r => num(r.care)}, {t: "Ciro", num: true, f: r => money(r.revenue)}], P.species))}</div>
      <p class="br-note">${tr("Görülen hasta: dönemde muayene, aşı/takip uygulaması veya tedavi kaydı olan hasta. Yeni hasta: kayıt tarihi dönem içinde olan hasta. Geciken uygulama: planlanan tarihi geçmiş, yapılmamış aşı ve takipler (vefat eden hastalar hariç).")}</p>`;
  }

  // ── Düzenle: sekmelerin sırası ve görünürlüğü (bu cihazda saklanır; Özet her zaman görünür)
  const LKEY = "vz-br-layout";
  let layout = {order: [], hidden: []};
  try { const l = JSON.parse(localStorage.getItem(LKEY) || "null"); if (l && Array.isArray(l.order) && Array.isArray(l.hidden)) layout = {order: l.order.map(String), hidden: l.hidden.map(String)}; } catch {}
  let editing = false;
  const saveLayout = () => { try { localStorage.setItem(LKEY, JSON.stringify(layout)); } catch {} };
  function orderedTabs(all) {
    const pos = k => { const i = layout.order.indexOf(k); return i < 0 ? 1000 + all.findIndex(([x]) => x === k) : i; };
    return [...all].sort((a, b) => a[0] === "summary" ? -1 : b[0] === "summary" ? 1 : pos(a[0]) - pos(b[0]));
  }
  function editor(all) {
    const list = orderedTabs(all);
    return panel("Raporları düzenle", `<p class="br-note">${tr("Sekmelerin sırasını değiştirin, kullanmadıklarınızı gizleyin. Ayar bu cihazda saklanır; Özet her zaman ilk sıradadır.")}</p>
      <ol class="br-edit">${list.map(([k, t], i) => `<li><label><input type="checkbox" data-br-vis="${k}" ${layout.hidden.includes(k) ? "" : "checked"} ${k === "summary" ? "disabled" : ""}> ${esc(tr(t))}</label>
        <span>${k === "summary" ? "" : `<button type="button" class="button small" data-br-move="${k}:-1" ${i <= 1 ? "disabled" : ""} aria-label="${esc(tr("Yukarı taşı"))}">↑</button><button type="button" class="button small" data-br-move="${k}:1" ${i >= list.length - 1 ? "disabled" : ""} aria-label="${esc(tr("Aşağı taşı"))}">↓</button>`}</span></li>`).join("")}</ol>
      <div class="br-actions"><button type="button" class="button small" data-br-reset>${tr("Varsayılana dön")}</button><button type="button" class="button primary small" data-br-edit>${tr("Bitti")}</button></div>`);
  }

  const TABS = [["summary", "Özet"], ["patients", "Hastalar"], ["pnl", "Kâr / Zarar"], ["services", "Hizmetler"], ["products", "Ürünler"], ["customers", "Müşteriler"], ["staff", "Personel"], ["branches", "Şubeler"], ["debt", "Tahsilat ve alacak"], ["stock", "Stok"], ["expenses", "Giderler"]];
  function draw(animate = false) {
    const d = st.data, k = d?.kpi, p = d?.previous;
    const pre = [["today", "Bugün"], ["week", "Bu hafta"], ["month", "Bu ay"], ["lastMonth", "Geçen ay"], ["quarter", "Son 3 ay"], ["year", "Bu yıl"], ["lastYear", "Geçen yıl"], ["custom", "Tarih aralığı"]];
    const branches = api.isDealer() ? api.branches() : [];
    shell.innerHTML = `<header class="br-head"><div><h2>${tr("İşletme Analizi")}</h2><p>${tr("Ciro, kâr-zarar, ürün, hizmet, müşteri ve personel performansı. Arşivdeki kayıtlar dahil hesaplanır.")}</p><p class="br-basis">${tr("Tahsilat esası: satış, parası alındığı gün ciro ve kâra yazılır. Alınmayan tutar yalnız açık alacakta görünür.")}</p></div>
      <div class="br-actions">${d && k ? `<button class="button small" data-br-edit aria-pressed="${editing}">${tr("Düzenle")}</button><button class="button small" data-br-xlsx>${tr("Excel'e aktar")}</button>` : ""}<button class="button small" data-br-reload>${tr("Yenile")}</button></div></header>
      <section class="panel br-filters"><div class="br-presets" role="group" aria-label="${esc(tr("Dönem"))}">${pre.map(([kk, t]) => `<button type="button" data-br-preset="${kk}" aria-pressed="${st.preset === kk}">${esc(tr(t))}</button>`).join("")}</div>
        <div class="br-range"><label>${tr("Başlangıç")}<input type="date" id="brFrom" value="${st.from}" max="${iso(new Date())}"></label><label>${tr("Bitiş")}<input type="date" id="brTo" value="${st.to}" max="${iso(new Date())}"></label>
        ${branches.length > 1 ? `<label>${tr("Şube")}<select id="brBranch"><option value="">${tr("Tüm şubeler")}</option>${branches.map(b => `<option value="${esc(b.id)}" ${st.branch === b.id ? "selected" : ""}>${esc(b.name)}</option>`).join("")}</select></label>` : ""}
        <button class="button primary small" data-br-apply>${tr("Uygula")}</button></div>
        ${d?.period ? `<small class="br-period">${esc(api.date(d.period.from))} – ${esc(api.date(d.period.to))} · ${d.period.days} ${tr("gün")} · ${tr("karşılaştırma")}: ${esc(api.date(d.period.prevFrom))} – ${esc(api.date(d.period.prevTo))}</small>` : ""}</section>
      ${st.loading ? `<div class="br-loading"><span></span>${tr("Rapor hazırlanıyor…")}</div>` : ""}
      ${st.error ? `<p class="callout warning">${esc(st.error)}</p>` : ""}
      ${k ? `<div class="br-kpis">
        ${card("Ciro", k.revenue, k.revenue, p.revenue, {sub: `${num(k.count)} ${tr("satış")} · ${tr("ort.")} ${money(k.avgTicket)}${k.unpaidSales > 0 ? `<br>${esc(tr("Tahsil edilmeyen"))}: ${money(k.unpaidSales)} (${esc(tr("açık alacakta"))})` : ""}`, go: "pnl"})}
        ${card("Brüt kâr", k.grossProfit, k.grossProfit, p.grossProfit, {tone: "accent", sub: `${tr("marj")} %${num(k.margin)}`, go: "pnl"})}
        ${card(k.netProfit >= 0 ? "Net kâr" : "Net zarar", k.netProfit, k.netProfit, p.netProfit, {tone: k.netProfit >= 0 ? "good" : "bad", go: "pnl"})}
        ${card("Tahsilat", k.cashIn, k.cashIn, p.cashIn, {go: "debt"})}
        ${card("Giderler", k.expenses + k.supplierPayments, k.expenses + k.supplierPayments, p.expenses + p.supplierPayments, {inverse: true, go: "expenses"})}
        ${card("Açık alacak", d.debt.total, undefined, undefined, {tone: d.debt.total ? "bad" : "", note: `${d.debt.count} ${tr("müşteri")}`, go: "debt"})}
        ${card("Müşteri", k.customers, k.customers, undefined, {kind: "count", sub: `${num(k.newCustomers)} ${tr("yeni")} · ${num(k.returningCustomers)} ${tr("tekrar")}`, go: "customers"})}
        ${card("Stok değeri", d.stock.value, undefined, undefined, {note: `${d.stock.idleCount} ${tr("satılmayan ürün")}`, go: "stock"})}
      </div>
      ${editing ? editor(TABS.filter(([kk]) => kk !== "branches" || (d.branchBreakdown || []).length > 1 || (api.isDealer() && api.branches().length > 1))) : ""}
      <nav class="br-tabs" role="tablist">${orderedTabs(TABS.filter(([kk]) => kk !== "branches" || (d.branchBreakdown || []).length > 1 || (api.isDealer() && api.branches().length > 1))).filter(([kk]) => kk === "summary" || kk === st.tab || !layout.hidden.includes(kk)).map(([kk, t]) => `<button role="tab" data-br-tab="${kk}" aria-selected="${st.tab === kk}">${esc(tr(t))}</button>`).join("")}</nav>
      <div class="br-body">${({summary, patients: patientsTab, pnl, services: x => items(x, "services"), products: x => items(x, "products"), customers, staff, branches: branchesTab, debt, stock, expenses}[st.tab] || summary)(d)}</div>` : ""}`;
    if (animate) countUp();
  }
  function countUp() {
    if (RM) return;
    shell.querySelectorAll("[data-count]").forEach(n => {
      const target = Number(n.dataset.count), kind = n.dataset.kind, t0 = performance.now(), dur = 750;
      if (!Number.isFinite(target) || !target) return;
      const step = t => { const f = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - f, 3), v = Math.round(target * e); n.textContent = kind === "count" ? num(v) : money(v); if (f < 1 && n.isConnected) requestAnimationFrame(step); };
      requestAnimationFrame(step);
    });
  }
  function exportXlsx() {
    const d = st.data; if (!d?.kpi) return;
    const c = v => Math.round(v || 0) / 100, k = d.kpi, p = d.previous;
    const itemSheet = (name, rows) => ({name: tr(name), headers: [tr("Ad"), tr("Kategori"), tr("Adet"), tr("İşlem"), tr("Müşteri"), tr("Ciro"), tr("Net (KDV hariç)"), tr("Maliyet"), tr("Kâr"), tr("Marj %")],
      rows: rows.map(r => [r.name, r.category, r.qty, r.count, r.customers, c(r.revenue), c(r.net), r.costKnown ? c(r.cost) : "", c(r.profit), r.margin])});
    const bytes = workbook([
      {name: tr("Özet"), headers: [tr("Gösterge"), tr("Bu dönem"), tr("Önceki dönem")], rows: [[tr("Dönem"), `${d.period.from} – ${d.period.to}`, `${d.period.prevFrom} – ${d.period.prevTo}`],
        [tr("Tahsil edilen satış (KDV dahil)"), c(k.revenue), c(p.revenue)], [tr("Tahsil edilmeyen satış (açık alacakta)"), c(k.unpaidSales), c(p.unpaidSales)], [tr("KDV"), c(k.vat), c(p.vat)], [tr("Net satış"), c(k.net), c(p.net)], [tr("Satılan malın maliyeti"), c(k.cost), c(p.cost)],
        [tr("Brüt kâr"), c(k.grossProfit), c(p.grossProfit)], [tr("Giderler"), c(k.expenses), c(p.expenses)], [tr("Diğer gelirler"), c(k.otherIncome), c(p.otherIncome)], [tr("Net kâr / zarar"), c(k.netProfit), c(p.netProfit)],
        [tr("Tahsilat"), c(k.cashIn), c(p.cashIn)], [tr("Tedarikçi ödemeleri"), c(k.supplierPayments), c(p.supplierPayments)], [tr("Satış adedi"), k.count, p.count], [tr("Açık alacak"), c(d.debt.total), ""], [tr("Stok değeri"), c(d.stock.value), ""]]},
      {name: tr("Dönemler"), headers: [tr("Dönem"), tr("Ciro"), tr("Brüt kâr"), tr("Tahsilat"), tr("Gider"), tr("Satış")], rows: d.timeline.map(r => [r.key, c(r.revenue), c(r.profit), c(r.collected), c(r.expenses), r.count])},
      itemSheet("Hizmetler", d.services.byRevenue), itemSheet("Ürünler", d.products.byRevenue),
      {name: tr("Müşteriler"), headers: [tr("Müşteri"), tr("Telefon"), tr("Ziyaret"), tr("İşlem"), tr("Ciro"), tr("Kâr"), tr("Ort. sepet"), tr("Son ziyaret"), tr("Borç")], rows: d.customers.byRevenue.map(r => [r.name, r.phone, r.visits, r.count, c(r.revenue), c(r.profit), c(r.avgTicket), r.last, c(r.debt)])},
      ...(d.patients ? [{name: tr("Hastalar"), headers: [tr("Tür"), tr("Görülen"), tr("Yeni"), tr("Muayene"), tr("Uygulama"), tr("Ciro")], rows: d.patients.species.map(r => [tr(r.name), r.active, r.new, r.exams, r.care, c(r.revenue)])}] : []),
      {name: tr("Personel"), headers: [tr("Personel"), tr("Satış"), tr("Ciro"), tr("Brüt kâr"), tr("Ort. sepet"), tr("Müşteri"), tr("Muayene"), tr("Randevu")], rows: d.staff.map(r => [r.name, r.count, c(r.revenue), c(r.profit), c(r.avgTicket), r.customers, r.exams, r.appointments])},
      ...((d.branchBreakdown || []).length ? [{name: tr("Şubeler"), headers: [tr("Şube"), tr("Satış"), tr("Ciro"), tr("Brüt kâr"), tr("Tahsilat"), tr("Gider"), tr("Diğer gelir"), tr("Tedarikçi ödemesi"), tr("Net kâr"), tr("Müşteri"), tr("Muayene"), tr("Randevu")],
        rows: d.branchBreakdown.map(r => [r.name, r.count, c(r.revenue), c(r.profit), c(r.cashIn), c(r.expenses), c(r.income), c(r.supplier), c(r.netProfit), r.customers, r.exams, r.appointments])}] : []),
      {name: tr("Alacaklar"), headers: [tr("Müşteri"), tr("Telefon"), tr("Borç")], rows: d.debt.top.map(r => [r.name, r.phone, c(r.debt)])},
      {name: tr("Giderler"), headers: [tr("Açıklama"), tr("Adet"), tr("Tutar")], rows: d.expenseGroups.map(r => [r.name, r.count, c(r.amount)])},
    ]);
    const url = URL.createObjectURL(new Blob([bytes], {type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"}));
    const a = document.createElement("a"); a.href = url; a.download = `isletme-analizi-${d.period.from}-${d.period.to}.xlsx`;
    document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 2000);
  }

  shell.addEventListener("click", e => {
    const t = e.target.closest("button,[data-br-go],[data-br-search],[data-br-staff],[data-br-tab]");
    if (!t || !shell.contains(t)) return;
    if (t.dataset.brPreset) {
      st.preset = t.dataset.brPreset;
      if (st.preset !== "custom") { [st.from, st.to] = presets()[st.preset]; load(); } else draw();
      return;
    }
    if (t.hasAttribute("data-br-apply")) {
      const f = shell.querySelector("#brFrom").value, to = shell.querySelector("#brTo").value;
      if (!f || !to) return;
      st.from = f <= to ? f : to; st.to = f <= to ? to : f; st.preset = "custom";
      const b = shell.querySelector("#brBranch"); if (b) st.branch = b.value;
      load(); return;
    }
    if (t.hasAttribute("data-br-reload")) return load();
    if (t.hasAttribute("data-br-xlsx")) return exportXlsx();
    if (t.hasAttribute("data-br-edit")) { editing = !editing; draw(); return; }
    if (t.hasAttribute("data-br-reset")) { layout = {order: [], hidden: []}; saveLayout(); draw(); return; }
    if (t.dataset.brMove) {
      const [key, dir] = t.dataset.brMove.split(":"), list = orderedTabs(TABS).map(([x]) => x).filter(x => x !== "summary"), i = list.indexOf(key), j = i + Number(dir);
      if (i >= 0 && j >= 0 && j < list.length) { [list[i], list[j]] = [list[j], list[i]]; layout.order = list; saveLayout(); draw(); shell.querySelector(`[data-br-move="${key}:${dir}"]`)?.focus(); }
      return;
    }
    if (t.dataset.brSort) { const [g, k] = t.dataset.brSort.split(":"); st.sort[g] = k; remember(); draw(); return; }
    if (t.dataset.brTab) { st.tab = t.dataset.brTab; remember(); draw(); shell.querySelector(".br-tabs")?.scrollIntoView({block: "nearest", behavior: RM ? "auto" : "smooth"}); return; }
    if (t.dataset.brGo) return api.go(t.dataset.brGo);
    if (t.dataset.brSearch) return api.salesSearch(t.dataset.brSearch, st.from, st.to);
    if (t.dataset.brStaff) return api.salesByStaff(t.dataset.brStaff, st.from, st.to);
  });
  shell.addEventListener("keydown", e => { if ((e.key === "Enter" || e.key === " ") && e.target.matches("[data-br-go],[data-br-search],[data-br-staff],.br-kpi[data-br-tab]")) { e.preventDefault(); e.target.click(); } });
  shell.addEventListener("change", e => {
    if (e.target.id === "brBranch") { st.branch = e.target.value; api.setBranch?.(st.branch); load(); return; }
    const v = e.target.dataset?.brVis;
    if (v && v !== "summary") { layout.hidden = layout.hidden.filter(x => x !== v); if (!e.target.checked) layout.hidden.push(v); if (!e.target.checked && st.tab === v) st.tab = "summary"; saveLayout(); draw(); }
  });
  load();
}
