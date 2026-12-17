// Rapor Merkezi: klinik verisinin tamamı (arşiv dahil) tek sayfada, sekmeli, hareketli ve etkileşimli grafiklerle.
// Hesap sunucuda yapılır (/api/clinic/business-report, /api/clinic/business-sales); bu modül yalnız gösterir.
// Tek hesap tanımı: Ciro = tahsilat esası (dönemde tahsil edilen); Satış = satış tarihi esası (KDV dahil).
// İkisi arasındaki fark "Ciro köprüsü" ile adım adım açıklanır; iptal satışlar hiçbir toplamda yer almaz.
import {workbook} from "./xlsx.js";
import {parseRules} from "./commission-report.js?v=5";

const RM = typeof matchMedia === "function" && matchMedia("(prefers-reduced-motion: reduce)").matches;
const pad = n => String(n).padStart(2, "0");
const iso = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const esc = s => String(s ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));
const sum = (a, f = x => x) => a.reduce((t, x) => t + (Number(f(x)) || 0), 0);
const clamp = (v, a, b) => Math.max(a, Math.min(b, v));

function presets(now = new Date()) {
  const y = now.getFullYear(), m = now.getMonth(), d = now.getDate();
  const monday = new Date(y, m, d - ((now.getDay() + 6) % 7));
  const yest = new Date(y, m, d - 1);
  return {
    today: [iso(now), iso(now)], yesterday: [iso(yest), iso(yest)], week: [iso(monday), iso(now)],
    month: [iso(new Date(y, m, 1)), iso(now)], lastMonth: [iso(new Date(y, m - 1, 1)), iso(new Date(y, m, 0))],
    quarter: [iso(new Date(y, m - 2, 1)), iso(now)], year: [iso(new Date(y, 0, 1)), iso(now)],
    lastYear: [iso(new Date(y - 1, 0, 1)), iso(new Date(y - 1, 11, 31))],
  };
}
const PRESETS = [["today", "Bugün"], ["yesterday", "Dün"], ["week", "Bu hafta"], ["month", "Bu ay"], ["lastMonth", "Geçen ay"], ["quarter", "Son 3 ay"], ["year", "Bu yıl"], ["lastYear", "Geçen yıl"]];
const TABS = [["summary", "Özet", "◎"], ["finance", "Finans ve kâr", "₺"], ["sales", "Satışlar", "▤"], ["cash", "Tahsilat ve kasa", "⇄"], ["items", "Hizmet ve ürünler", "✚"],
  ["clients", "Müşteriler", "☺"], ["clinic", "Hastalar ve klinik", "♥"], ["vaccines", "Aşı ve takip", "✓"], ["appointments", "Randevular", "◷"], ["staff", "Personel", "★"],
  ["branches", "Şubeler", "⌂"], ["expenses", "Giderler", "↘"]];
const WD = ["Pazartesi", "Salı", "Çarşamba", "Perşembe", "Cuma", "Cumartesi", "Pazar"];
const WDS = ["Pzt", "Sal", "Çar", "Per", "Cum", "Cmt", "Paz"];
const AGING = ["0–30 gün", "31–60 gün", "61–90 gün", "91–180 gün", "180+ gün"];

export function mountReportCenter(root, api) {
  // Uygulamanın çeviri işlevi HTML'e hazır (kodlanmış) metin döndürür; burada her metin esc() ile bir kez kodlandığı için önce çözülür.
  const ENT = {"&amp;": "&", "&lt;": "<", "&gt;": ">", "&quot;": '"', "&#39;": "'", "&#039;": "'"};
  const tr = s => String(api.tr(s) ?? s).replace(/&(?:amp|lt|gt|quot|#0?39);/g, m => ENT[m]);
  const lang = document.documentElement.lang || "tr";
  const money = c => api.money((c || 0) / 100);
  const short = c => {
    const v = (c || 0) / 100;
    try { return new Intl.NumberFormat(lang, {style: "currency", currency: "TRY", notation: "compact", maximumFractionDigits: Math.abs(v) >= 1e4 ? 0 : 1}).format(v); }
    catch { return "₺" + Math.round(v).toLocaleString("tr-TR"); }
  };
  const num = n => Number(n || 0).toLocaleString(lang, {maximumFractionDigits: 1});
  const pctTxt = v => v === null || !isFinite(v) ? "—" : "%" + (Math.round(v * 10) / 10).toLocaleString(lang);
  const ratio = (a, b) => b ? a * 100 / b : null;
  const change = (cur, prev) => !prev ? null : Math.round((cur - prev) * 1000 / Math.abs(prev)) / 10;
  const dShort = s => { try { return new Date(s + "T12:00:00").toLocaleDateString(lang, {day: "numeric", month: "short"}); } catch { return s; } };
  const P = presets();
  let st = {preset: "month", from: P.month[0], to: P.month[1], tab: "summary", branch: api.branch(), data: null, loading: false, error: "",
    itemKind: "services", itemSort: "revenue", clientSort: "revenue", staffSort: "sales", tables: {}, salesPage: 1, salesSize: 15, sales: null, salesErr: "", seq: 0, sseq: 0};
  try { const s = JSON.parse(sessionStorage.getItem("vz-rc") || "null"); if (s?.from) st = {...st, ...s, data: null, loading: false, error: "", sales: null}; } catch {}
  // Şube kapsamı tüm raporlarda ortak seçimdir: "Tüm şubeler" (varsayılan) veya tek şube; Satış ve Kasa raporları da aynı seçimi kullanır.
  st.branch = api.branch();
  const remember = () => { try { sessionStorage.setItem("vz-rc", JSON.stringify({preset: st.preset, from: st.from, to: st.to, tab: st.tab, itemKind: st.itemKind, itemSort: st.itemSort, clientSort: st.clientSort, staffSort: st.staffSort, salesSize: st.salesSize})); } catch {} };
  const branchName = id => id ? (api.branches().find(b => b.id === id)?.name || id) : tr("Tüm şubeler");

  root.innerHTML = "";
  root.classList.add("rc-root");
  const tip = document.createElement("div"); tip.className = "rc-tip"; tip.hidden = true; tip.setAttribute("role", "status");
  const shell = document.createElement("div"); shell.className = "rc-shell";
  root.append(shell, tip);
  const charts = new Map(); let chartSeq = 0;

  async function load() {
    const seq = ++st.seq; st.loading = true; st.error = ""; draw();
    try {
      const q = new URLSearchParams({from: st.from, to: st.to});
      if (api.isDealer()) q.set("branch", st.branch || "");
      const d = await api.fetch("/api/clinic/business-report?" + q);
      if (seq !== st.seq || !root.isConnected) return;
      st.data = d;
    } catch (e) { if (seq !== st.seq) return; st.error = e.message || tr("Rapor yüklenemedi."); st.data = null; }
    st.loading = false; st.sales = null; remember(); draw(true);
    if (st.tab === "sales") loadSales(1);
  }
  async function loadSales(page) {
    const seq = ++st.sseq; st.salesPage = page; st.salesErr = "";
    try {
      const q = new URLSearchParams({from: st.from, to: st.to, page: String(page), size: String(st.salesSize || "all")});
      if (api.isDealer()) q.set("branch", st.branch || "");
      const d = await api.fetch("/api/clinic/business-sales?" + q);
      if (seq !== st.sseq || !root.isConnected) return;
      st.sales = d; st.salesPage = d.page;
    } catch (e) { if (seq !== st.sseq) return; st.salesErr = e.message || tr("Satışlar yüklenemedi."); }
    const box = shell.querySelector("#rcSalesList"); if (box) box.innerHTML = salesList();
  }

  // ───────────────────────── grafik yardımcıları (SVG, tema renkleri, hareketli, imleçli ipucu)
  const SER = ["var(--rc-c1)", "var(--rc-c2)", "var(--rc-c3)", "var(--rc-c4)", "var(--rc-c5)", "var(--rc-c6)", "var(--rc-c7)", "var(--rc-c8)"];
  const nice = max => { if (max <= 0) return 1; const e = Math.pow(10, Math.floor(Math.log10(max))), f = max / e; return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * e; };
  const reg = meta => { const id = "rc" + (++chartSeq); charts.set(id, meta); return id; };
  const empty = t => `<div class="rc-empty"><span aria-hidden="true">◌</span>${esc(tr(t || "Bu dönemde kayıt yok."))}</div>`;
  const legend = items => `<div class="rc-legend">${items.map(([l, c, dash]) => `<span><i style="--k:${c}"${dash ? ' class="dash"' : ""}></i>${esc(l)}</span>`).join("")}</div>`;

  // Çizgi/alan grafiği: aynı birimdeki en fazla 3 seri, tek eksen; artı imleç + ipucu.
  function lineChart(labels, series, {fmt = short, h = 240, area = true, tipLabels = labels} = {}) {
    if (!labels.length || !series.some(s => s.values.some(v => v))) return empty();
    const W = 760, H = h, L = 58, R = 14, T = 14, B = 30, w = W - L - R, hh = H - T - B;
    const max = nice(Math.max(1, ...series.flatMap(s => s.values)) * 1.08), n = labels.length;
    const x = i => L + (n === 1 ? w / 2 : i * w / (n - 1)), y = v => T + hh - (v / max) * hh;
    let g = "";
    for (let k = 0; k <= 4; k++) { const v = max * k / 4, yy = y(v); g += `<line class="rc-grid" x1="${L}" x2="${W - R}" y1="${yy}" y2="${yy}"/><text class="rc-ax" x="${L - 8}" y="${yy + 4}" text-anchor="end">${esc(fmt(v))}</text>`; }
    const step = Math.max(1, Math.ceil(n / 8));
    labels.forEach((l, i) => { if (i % step === 0 || i === n - 1) g += `<text class="rc-ax" x="${x(i)}" y="${H - 9}" text-anchor="middle">${esc(l)}</text>`; });
    let paths = "";
    series.forEach((s, si) => {
      const pts = s.values.map((v, i) => [x(i), y(v || 0)]);
      const d = pts.map((p, i) => (i ? "L" : "M") + p[0].toFixed(1) + " " + p[1].toFixed(1)).join("");
      if (area && si === 0) paths += `<path class="rc-area" d="${d}L${x(n - 1)} ${T + hh}L${x(0)} ${T + hh}Z" style="--k:${s.color}"/>`;
      paths += `<path class="rc-line${s.dash ? " dash" : ""}" d="${d}" style="--k:${s.color};--dl:${si * 0.15}s" pathLength="1"/>`;
      if (n <= 31) paths += pts.map(p => `<circle class="rc-dot" cx="${p[0]}" cy="${p[1]}" r="3" style="--k:${s.color}"/>`).join("");
    });
    const id = reg({type: "line", n, x0: L, w, labels: tipLabels, series, fmt, H, T, hh, max, W});
    return `<div class="rc-chart" data-rc-chart="${id}">${series.length > 1 ? legend(series.map(s => [s.name, s.color, s.dash])) : ""}<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(series.map(s => s.name).join(", "))}">${g}${paths}<line class="rc-cross" x1="0" x2="0" y1="${T}" y2="${T + hh}" hidden/><rect class="rc-hit" x="${L}" y="${T}" width="${w}" height="${hh}"/></svg></div>`;
  }
  // Sütun grafiği (gruplu veya yığılı), tek eksen.
  function columns(labels, series, {fmt = short, h = 230, stacked = false, tipLabels = labels} = {}) {
    if (!labels.length || !series.some(s => s.values.some(v => v))) return empty();
    const W = 760, H = h, L = 58, R = 10, T = 14, B = 30, w = W - L - R, hh = H - T - B, n = labels.length;
    const tops = labels.map((_, i) => stacked ? sum(series, s => s.values[i]) : Math.max(...series.map(s => s.values[i] || 0)));
    const max = nice(Math.max(1, ...tops) * 1.08), y = v => T + hh - (v / max) * hh;
    const band = w / n, gap = 2, bw = stacked ? Math.min(46, band * .62) : Math.min(26, band * .78 / series.length);
    let g = "";
    for (let k = 0; k <= 4; k++) { const v = max * k / 4, yy = y(v); g += `<line class="rc-grid" x1="${L}" x2="${W - R}" y1="${yy}" y2="${yy}"/><text class="rc-ax" x="${L - 8}" y="${yy + 4}" text-anchor="end">${esc(fmt(v))}</text>`; }
    const step = Math.max(1, Math.ceil(n / 12));
    let bars = "";
    labels.forEach((l, i) => {
      const cx = L + band * i + band / 2;
      if (i % step === 0 || i === n - 1) g += `<text class="rc-ax" x="${cx}" y="${H - 9}" text-anchor="middle">${esc(l)}</text>`;
      let acc = 0;
      series.forEach((s, si) => {
        const v = s.values[i] || 0; if (v <= 0) return;
        const x0 = stacked ? cx - bw / 2 : cx - (bw * series.length + gap * (series.length - 1)) / 2 + si * (bw + gap);
        const y1 = y(acc + v), y0 = y(acc), hgt = Math.max(1, y0 - y1 - (stacked && acc ? gap : 0));
        bars += `<rect class="rc-col" x="${x0.toFixed(1)}" y="${y1.toFixed(1)}" width="${bw.toFixed(1)}" height="${hgt.toFixed(1)}" rx="${Math.min(4, bw / 2)}" style="--k:${s.color};--dl:${(i * 0.025).toFixed(3)}s"/>`;
        if (stacked) acc += v;
      });
    });
    const id = reg({type: "band", n, x0: L, w, labels: tipLabels, series, fmt});
    return `<div class="rc-chart" data-rc-chart="${id}">${series.length > 1 ? legend(series.map(s => [s.name, s.color])) : ""}<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(series.map(s => s.name).join(", "))}">${g}${bars}<rect class="rc-band" x="0" y="${T}" width="${band}" height="${hh}" hidden/><rect class="rc-hit" x="${L}" y="${T}" width="${w}" height="${hh}"/></svg></div>`;
  }
  // Sıralı yatay çubuklar: ad, çubuk, değer, alt bilgi; satır tıklanınca ilgili kayda gider.
  function bars(rows, {value, label, note = () => "", color = "var(--rc-c1)", fmt = money, link = () => "", max: mx, limit = 12, stack} = {}) {
    rows = rows.filter(r => (stack ? sum(stack, s => s.v(r)) : value(r)) > 0).slice(0, limit);
    if (!rows.length) return empty();
    const max = mx || Math.max(...rows.map(r => stack ? sum(stack, s => s.v(r)) : value(r)), 1);
    return `${stack ? legend(stack.map(s => [s.name, s.color])) : ""}<ol class="rc-bars">${rows.map((r, i) => {
      const lk = link(r), tot = stack ? sum(stack, s => s.v(r)) : value(r);
      const fill = stack ? stack.map(s => `<i style="--w:${(s.v(r) / max * 100).toFixed(2)}%;--k:${s.color}" title="${esc(s.name)}: ${esc(fmt(s.v(r)))}"></i>`).join("") : `<i style="--w:${(tot / max * 100).toFixed(2)}%;--k:${color}"></i>`;
      return `<li ${lk} style="--dl:${(i * 0.04).toFixed(2)}s"><span class="rc-rank">${i + 1}</span><div class="rc-bar-main"><div class="rc-bar-head"><b>${esc(label(r))}</b><strong>${esc(fmt(tot))}</strong></div><div class="rc-bar-track">${fill}</div>${note(r) ? `<small>${note(r)}</small>` : ""}</div></li>`;
    }).join("")}</ol>`;
  }
  // Halka: ortada toplam, dilimler sabit renk sırasıyla; 7'den fazlası "Diğer".
  function donut(rows, {value = r => r.amount, label = r => r.name, fmt = money, center = "Toplam"} = {}) {
    rows = rows.filter(r => value(r) > 0).sort((a, b) => value(b) - value(a));
    if (!rows.length) return empty();
    if (rows.length > 7) { const rest = rows.slice(6); rows = [...rows.slice(0, 6), {__o: true, name: tr("Diğer"), v: sum(rest, value)}]; }
    const V = r => r.__o ? r.v : value(r), L = r => r.__o ? r.name : label(r);
    const total = sum(rows, V); let off = 0;
    const segs = rows.map((r, i) => { const p = V(r) / total * 100, gapP = rows.length > 1 ? .6 : 0; const s = `<circle class="rc-seg" cx="60" cy="60" r="46" pathLength="100" style="--k:${SER[i]};--p:${Math.max(0, p - gapP).toFixed(3)};--o:${(-off).toFixed(3)};--dl:${(i * .07).toFixed(2)}s" data-tip="${esc(L(r))}: ${esc(fmt(V(r)))} · ${esc(pctTxt(V(r) / total * 100))}"/>`; off += p; return s; }).join("");
    return `<div class="rc-donut"><svg viewBox="0 0 120 120" role="img" aria-label="${esc(tr(center))}"><circle class="rc-seg-bg" cx="60" cy="60" r="46"/>${segs}<text x="60" y="56" text-anchor="middle" class="rc-dn-l">${esc(tr(center))}</text><text x="60" y="72" text-anchor="middle" class="rc-dn-v">${esc(fmt === money ? short(total) : fmt(total))}</text></svg>
      <ul>${rows.map((r, i) => `<li><i style="--k:${SER[i]}"></i><span>${esc(L(r))}</span><b>${esc(fmt(V(r)))}</b><small>${esc(pctTxt(V(r) / total * 100))}</small></li>`).join("")}</ul></div>`;
  }
  // Şelale (köprü): başlangıç, artı/eksi adımlar, ara ve son toplamlar.
  function waterfall(steps, {h = 260} = {}) {
    if (!steps.length) return empty();
    const W = 760, H = h, L = 10, R = 10, T = 26, B = 46, w = W - L - R, hh = H - T - B, n = steps.length;
    let run = 0; const geo = steps.map(s => { let a, b; if (s.total) { a = 0; b = s.v; run = s.v; } else { a = run; b = run + s.v; run = b; } return {...s, a, b}; });
    const hi = Math.max(1, ...geo.map(g => Math.max(g.a, g.b))), lo = Math.min(0, ...geo.map(g => Math.min(g.a, g.b)));
    const span = nice(hi - lo), y = v => T + hh - ((v - lo) / span) * hh;
    const band = w / n, bw = Math.min(70, band * .64);
    let out = `<line class="rc-base" x1="${L}" x2="${W - R}" y1="${y(0)}" y2="${y(0)}"/>`;
    geo.forEach((g, i) => {
      const cx = L + band * i + band / 2, top = y(Math.max(g.a, g.b)), hgt = Math.max(2, Math.abs(y(g.a) - y(g.b)));
      const cls = g.total ? "tot" : g.v >= 0 ? "up" : "down";
      out += `<rect class="rc-wf ${cls}" x="${cx - bw / 2}" y="${top}" width="${bw}" height="${hgt}" rx="4" style="--dl:${(i * .09).toFixed(2)}s" data-tip="${esc(g.label)}: ${esc(money(g.v))}${g.hint ? " — " + esc(g.hint) : ""}"/>`;
      out += `<text class="rc-wf-v" x="${cx}" y="${top - 7}" text-anchor="middle">${g.total ? "" : g.v >= 0 ? "+" : "−"}${esc(short(Math.abs(g.v)))}</text>`;
      if (i < n - 1) { const nx = L + band * (i + 1) + band / 2 - bw / 2; out += `<line class="rc-wf-link" x1="${cx + bw / 2}" x2="${nx}" y1="${y(g.b)}" y2="${y(g.b)}"/>`; }
      const words = String(g.label).split(" "); const half = Math.ceil(words.length / 2);
      out += `<text class="rc-ax" x="${cx}" y="${H - 26}" text-anchor="middle">${esc(words.slice(0, half).join(" "))}</text><text class="rc-ax" x="${cx}" y="${H - 12}" text-anchor="middle">${esc(words.slice(half).join(" "))}</text>`;
    });
    return `<div class="rc-chart rc-wf-box"><svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(tr("Köprü grafiği"))}">${out}</svg></div>`;
  }
  // Gün × saat ısı haritası (tek renk tonu, açık → koyu).
  function heatmap(cells, {fmt = v => num(v), unit = "satış"} = {}) {
    if (!cells.length) return empty("Saat bilgisi olan kayıt yok.");
    const hours = cells.map(c => c[1]); let h0 = Math.min(...hours, 9), h1 = Math.max(...hours, 18);
    const m = new Map(cells.map(c => [c[0] + ":" + c[1], c])); const max = Math.max(...cells.map(c => c[2]), 1);
    let head = `<span></span>`; for (let hr = h0; hr <= h1; hr++) head += `<span class="rc-hm-h">${pad(hr)}</span>`;
    let body = "";
    for (let wd = 0; wd < 7; wd++) {
      body += `<span class="rc-hm-d">${esc(tr(WDS[wd]))}</span>`;
      for (let hr = h0; hr <= h1; hr++) { const c = m.get(wd + ":" + hr), v = c ? c[2] : 0, lvl = v ? Math.ceil(v / max * 5) : 0;
        body += `<span class="rc-hm-c" data-l="${lvl}" style="--dl:${((wd * 24 + hr) * .004).toFixed(3)}s" data-tip="${esc(tr(WD[wd]))} ${pad(hr)}:00 — ${esc(num(v))} ${esc(tr(unit))}${c && c[3] ? " · " + esc(money(c[3])) : ""}"></span>`; }
    }
    return `<div class="rc-hm-wrap"><div class="rc-hm" style="--cols:${h1 - h0 + 1}">${head}${body}</div><div class="rc-hm-scale"><span>${esc(tr("Az"))}</span>${[1, 2, 3, 4, 5].map(l => `<i data-l="${l}"></i>`).join("")}<span>${esc(tr("Yoğun"))}</span></div></div>`;
  }
  // Takvim ısı haritası: günlük satış.
  function calendar(daily, from, to) {
    const a = new Date(from + "T12:00:00"), b = new Date(to + "T12:00:00");
    const days = Math.round((b - a) / 864e5) + 1; if (days > 120 || days < 1) return "";
    const vals = Object.values(daily).map(x => x.sales || 0), max = Math.max(1, ...vals);
    let cells = ""; const lead = (a.getDay() + 6) % 7; for (let i = 0; i < lead; i++) cells += `<span class="rc-cal-x"></span>`;
    for (let i = 0; i < days; i++) { const d = new Date(a.getFullYear(), a.getMonth(), a.getDate() + i), k = iso(d), x = daily[k] || {sales: 0, count: 0, revenue: 0}, lvl = x.sales ? Math.ceil(x.sales / max * 5) : 0;
      cells += `<span class="rc-cal-c" data-l="${lvl}" style="--dl:${(i * .012).toFixed(3)}s" data-tip="${esc(dShort(k))} — ${esc(tr("Satış"))}: ${esc(money(x.sales))} (${x.count}) · ${esc(tr("Ciro"))}: ${esc(money(x.revenue))}"><b>${d.getDate()}</b></span>`; }
    return `<div class="rc-cal"><div class="rc-cal-head">${WDS.map(w => `<span>${esc(tr(w))}</span>`).join("")}</div><div class="rc-cal-grid">${cells}</div></div>`;
  }
  // Oran halkası (0–100).
  const ring = (p, label, sub = "", tone = "var(--rc-c1)") => `<div class="rc-ring"><svg viewBox="0 0 80 80"><circle cx="40" cy="40" r="32" class="rc-ring-bg"/><circle cx="40" cy="40" r="32" class="rc-ring-fg" pathLength="100" style="--p:${clamp(p ?? 0, 0, 100).toFixed(1)};--k:${tone}"/></svg><div><strong>${esc(pctTxt(p))}</strong><span>${esc(tr(label))}</span>${sub ? `<small>${sub}</small>` : ""}</div></div>`;
  // Pareto (ABC): pay ve birikimli pay aynı 0–100 ekseninde.
  function pareto(rows, value, label) {
    rows = rows.filter(r => value(r) > 0).sort((a, b) => value(b) - value(a)).slice(0, 20);
    if (rows.length < 3) return empty("ABC analizi için en az 3 kalem gerekir.");
    const total = sum(rows, value); let acc = 0;
    const share = rows.map(r => value(r) * 100 / total), cum = share.map(s => (acc += s));
    const labels = rows.map(r => { const s = label(r); return s.length > 10 ? s.slice(0, 9) + "…" : s; });
    const tl = rows.map(label);
    const W = 760, H = 250, L = 44, R = 10, T = 14, B = 30, w = W - L - R, hh = H - T - B, n = rows.length, band = w / n, bw = Math.min(30, band * .7);
    const y = v => T + hh - v / 100 * hh; let g = "";
    for (const v of [0, 25, 50, 80, 100]) g += `<line class="rc-grid${v === 80 ? " rc-80" : ""}" x1="${L}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}"/><text class="rc-ax" x="${L - 6}" y="${y(v) + 4}" text-anchor="end">%${v}</text>`;
    let b = "", line = "";
    rows.forEach((r, i) => { const cx = L + band * i + band / 2, cls = cum[i] - share[i] < 80 ? "a" : cum[i] - share[i] < 95 ? "b" : "c";
      b += `<rect class="rc-col rc-abc-${cls}" x="${cx - bw / 2}" y="${y(share[i])}" width="${bw}" height="${Math.max(1, y(0) - y(share[i]))}" rx="3" style="--dl:${(i * .03).toFixed(2)}s"/>`;
      line += (i ? "L" : "M") + cx.toFixed(1) + " " + y(cum[i]).toFixed(1);
      if (n <= 12 || i % 2 === 0) g += `<text class="rc-ax" x="${cx}" y="${H - 9}" text-anchor="middle">${esc(labels[i])}</text>`; });
    const id = reg({type: "band", n, x0: L, w, labels: tl, series: [{name: tr("Pay"), values: share, color: "var(--rc-c1)"}, {name: tr("Birikimli pay"), values: cum, color: "var(--rc-c2)"}], fmt: v => pctTxt(v)});
    return `<div class="rc-chart" data-rc-chart="${id}">${legend([[tr("A sınıfı (cironun ilk %80'i)"), "var(--rc-c1)"], [tr("B sınıfı"), "var(--rc-c3)"], [tr("C sınıfı"), "var(--rc-muted)"], [tr("Birikimli pay"), "var(--rc-c2)"]])}<svg viewBox="0 0 ${W} ${H}">${g}${b}<path class="rc-line" d="${line}" style="--k:var(--rc-c2)" pathLength="1"/><rect class="rc-band" x="0" y="${T}" width="${band}" height="${hh}" hidden/><rect class="rc-hit" x="${L}" y="${T}" width="${w}" height="${hh}"/></svg></div>`;
  }
  // Huni.
  function funnel(steps) {
    const max = Math.max(1, steps[0]?.v || 0);
    return `<ol class="rc-funnel">${steps.map((s, i) => `<li style="--w:${(s.v / max * 100).toFixed(1)}%;--k:${SER[i]};--dl:${(i * .08).toFixed(2)}s"><div><i></i></div><b>${esc(tr(s.label))}</b><strong>${esc(num(s.v))}</strong><small>${i ? esc(pctTxt(ratio(s.v, steps[0].v))) : ""}</small></li>`).join("")}</ol>`;
  }
  // Küçük çizgi (KPI kutusu içinde).
  function spark(values, color = "currentColor") {
    if (!values || values.length < 2 || !values.some(v => v)) return "";
    const max = Math.max(...values, 1), n = values.length;
    const d = values.map((v, i) => (i ? "L" : "M") + (i * 100 / (n - 1)).toFixed(1) + " " + (28 - v / max * 26).toFixed(1)).join("");
    return `<svg class="rc-spark" viewBox="0 0 100 30" preserveAspectRatio="none"><path d="${d}" style="--k:${color}" pathLength="1"/></svg>`;
  }
  const deltaHtml = (cur, prev, inverse = false) => {
    const p = change(cur, prev);
    if (p === null) return cur ? `<span class="rc-delta">${esc(tr("önceki dönem yok"))}</span>` : `<span class="rc-delta">—</span>`;
    const good = inverse ? p <= 0 : p >= 0;
    return `<span class="rc-delta ${good ? "up" : "down"}" title="${esc(tr("Önceki eşit dönem"))}">${p >= 0 ? "▲" : "▼"} %${Math.abs(p).toLocaleString(lang)}</span>`;
  };
  // KPI kutusu: sayaç animasyonu, önceki döneme göre fark, küçük çizgi, açıklama.
  const kpi = ({label, v, kind = "money", prev, inverse, spark: sp, note, tab, tone}) => `<article class="rc-kpi${tone ? " " + tone : ""}"${tab ? ` data-rc-tab="${tab}" role="button" tabindex="0"` : ""}>
    <span class="rc-kpi-l">${esc(tr(label))}</span>
    <strong data-rc-count="${Number(v) || 0}" data-kind="${kind}">${esc(kind === "money" ? money(v) : kind === "pct" ? pctTxt(v) : num(v))}</strong>
    <div class="rc-kpi-f">${prev !== undefined ? deltaHtml(v, prev, inverse) : ""}${note ? `<small>${note}</small>` : ""}</div>${sp || ""}</article>`;
  const panel = (title, body, {sub = "", actions = "", cls = ""} = {}) => `<section class="rc-panel ${cls}"><header><div><h3>${esc(tr(title))}</h3>${sub ? `<p>${sub}</p>` : ""}</div>${actions ? `<div class="rc-p-act">${actions}</div>` : ""}</header>${body}</section>`;
  const seg = (name, cur, opts) => `<div class="rc-seg" role="group">${opts.map(([k, l]) => `<button type="button" data-rc-set="${name}" data-v="${k}" aria-pressed="${cur === k}">${esc(tr(l))}</button>`).join("")}</div>`;
  // Sıralanabilir, aranabilir tablo.
  function table(key, cols, rows, {link = () => "", limit = 50, search = true, foot} = {}) {
    const t = st.tables[key] ||= {sort: null, dir: -1, q: ""};
    let list = rows;
    if (t.q) { const q = t.q.toLocaleLowerCase(lang); list = list.filter(r => cols.some(c => String(c.s ? c.s(r) : c.f(r)).toLocaleLowerCase(lang).includes(q))); }
    if (t.sort !== null && cols[t.sort]) { const c = cols[t.sort], g = c.s || c.f; list = [...list].sort((a, b) => { const x = g(a), y2 = g(b); return (typeof x === "number" && typeof y2 === "number" ? x - y2 : String(x).localeCompare(String(y2), lang)) * t.dir; }); }
    const shown = list.slice(0, limit);
    return `<div class="rc-table" data-rc-table="${key}">${search && rows.length > 8 ? `<input type="search" class="rc-tsearch" data-rc-q="${key}" value="${esc(t.q)}" placeholder="${esc(tr("Tabloda ara…"))}" aria-label="${esc(tr("Tabloda ara"))}">` : ""}
      <div class="rc-tscroll"><table><thead><tr>${cols.map((c, i) => `<th${c.n ? ' class="n"' : ""}><button type="button" data-rc-sort="${key}" data-i="${i}" aria-sort="${t.sort === i ? (t.dir > 0 ? "ascending" : "descending") : "none"}">${esc(tr(c.t))}${t.sort === i ? (t.dir > 0 ? " ▲" : " ▼") : ""}</button></th>`).join("")}</tr></thead>
      <tbody>${shown.length ? shown.map(r => `<tr ${link(r)}>${cols.map(c => c.n ? `<td class="n">${c.h ? c.h(r) : esc(c.f(r))}</td>` : c.h ? `<td class="rc-tx">${c.h(r)}</td>` : `<td class="rc-tx"><span class="rc-clamp" title="${esc(c.f(r))}">${esc(c.f(r))}</span></td>`).join("")}</tr>`).join("") : `<tr><td colspan="${cols.length}" class="rc-none">${esc(tr("Kayıt yok."))}</td></tr>`}</tbody>${foot ? `<tfoot><tr>${foot.map((f, i) => `<td${cols[i]?.n ? ' class="n"' : ""}>${esc(f)}</td>`).join("")}</tr></tfoot>` : ""}</table></div>
      ${list.length > limit ? `<p class="rc-more">${esc(tr("İlk"))} ${limit} / ${list.length} ${esc(tr("satır gösteriliyor; tamamı Excel dosyasında."))}</p>` : ""}</div>`;
  }
  const go = path => `data-rc-go="${esc(path)}" tabindex="0"`;
  const owner = r => r.id ? go("owner/" + encodeURIComponent(r.id)) : "";
  const item = r => r.id ? go("record/products/" + encodeURIComponent(r.id)) : "";

  // ───────────────────────── türetilmiş değerler
  const labelsOf = d => d.timeline.map(t => d.grain === "month" ? t.key.slice(5, 7) + "." + t.key.slice(0, 4) : dShort(t.key.slice(0, 10)));
  function commissionOf(d) {
    const rules = parseRules(api.rules ? api.rules() : "");
    const skip = new Set(rules.exclude || []);
    return d.staff.map(s => {
      const rate = rules.staff[s.name] || {}, sr = rate.service !== undefined && rate.service !== "" ? Number(rate.service) || 0 : rules.service, pr = rate.product !== undefined && rate.product !== "" ? Number(rate.product) || 0 : rules.product;
      const f = rules.basis === "collected" ? (s.sales ? (s.collectedSales || 0) / s.sales : 0) : 1;
      return skip.has(s.name) ? null : ((s.serviceSales || 0) * sr + (s.productSales || 0) * pr) * f / 100;
    });
  }
  function insights(d) {
    const k = d.kpi, lg = d.ledger.cur, out = [];
    const best = Object.entries(d.daily || {}).sort((a, b) => b[1].sales - a[1].sales)[0];
    if (best && best[1].sales) out.push(["up", `${esc(tr("En yüksek satış günü"))}: <b>${esc(dShort(best[0]))}</b> — ${esc(money(best[1].sales))} (${best[1].count} ${esc(tr("satış"))})`, "sales"]);
    const ts = d.services.byRevenue[0]; if (ts) out.push(["info", `${esc(tr("En çok kazandıran hizmet"))}: <b>${esc(ts.name)}</b> — ${esc(money(ts.revenue))}, ${num(ts.count)} ${esc(tr("kez"))}`, "items"]);
    const tp = d.products.byProfit[0]; if (tp && tp.profit > 0) out.push(["info", `${esc(tr("En kârlı ürün"))}: <b>${esc(tp.name)}</b> — ${esc(tr("kâr"))} ${esc(money(tp.profit))} (${esc(pctTxt(tp.margin))})`, "items"]);
    const top = [...d.staff].sort((a, b) => (b.sales || 0) - (a.sales || 0))[0]; if (top && top.sales) out.push(["info", `${esc(tr("En yüksek satış yapan personel"))}: <b>${esc(top.name)}</b> — ${esc(money(top.sales))}`, "staff"]);
    if (lg.open) out.push(["warn", `${esc(tr("Bu dönemin satışlarından tahsil edilmeyen"))}: <b>${esc(money(lg.open))}</b>`, "cash"]);
    if (d.debt.aging && (d.debt.aging[3] + d.debt.aging[4]) > 0) out.push(["bad", `${esc(tr("90 günü geçen alacak"))}: <b>${esc(money(d.debt.aging[3] + d.debt.aging[4]))}</b>`, "cash"]);
    const ap = k.appointments; if (ap.total && ap.noshow / ap.total >= .1) out.push(["warn", `${esc(tr("Randevuya gelmeme oranı"))}: <b>${esc(pctTxt(ap.noshow * 100 / ap.total))}</b> (${ap.noshow} ${esc(tr("randevu"))})`, "appointments"]);
    if (d.patients.vaccines?.overdue) out.push(["bad", `${esc(tr("Gecikmiş aşı"))}: <b>${num(d.patients.vaccines.overdue)}</b> · ${esc(tr("30 gün içinde yapılacak"))}: <b>${num(d.patients.vaccines.due30)}</b>`, "vaccines"]);
    if (d.clientsExtra?.lapsedCount) out.push(["warn", `${esc(tr("90–365 gündür gelmeyen müşteri"))}: <b>${num(d.clientsExtra.lapsedCount)}</b>`, "clients"]);
    if (d.stock.idleCount) out.push(["warn", `${esc(tr("Bu dönemde hiç satılmayan stok"))}: <b>${num(d.stock.idleCount)}</b> ${esc(tr("kalem"))} · ${esc(money(sum(d.stock.idle, x => x.value)))}`, "items"]);
    if (lg.cancelled) out.push(["info", `${esc(tr("İptal edilen satış"))}: <b>${num(lg.cancelled)}</b> — ${esc(money(lg.cancelledAmount))} (${esc(tr("hiçbir toplamda yok"))})`, "sales"]);
    if (k.costUnknown) out.push(["warn", `${num(k.costUnknown)} ${esc(tr("ürün kaleminin alış fiyatı girilmemiş; kâr bu kalemlerde maliyetsiz hesaplandı."))}`, "items"]);
    return out;
  }

  // ───────────────────────── sekmeler
  function summary(d) {
    const k = d.kpi, p = d.previous, lg = d.ledger.cur, lp = d.ledger.prev, tl = d.timeline;
    const sp = f => spark(tl.map(f));
    return `<div class="rc-kpis">
      ${kpi({label: "Ciro (tahsil edilen)", v: k.revenue, prev: p.revenue, spark: sp(t => t.revenue), note: esc(tr("Dönemde tahsil edilen satış bedeli")), tab: "cash", tone: "lead"})}
      ${kpi({label: "Satış (KDV dahil)", v: lg.gross, prev: lp.gross, spark: sp(t => t.sales), note: `${num(lg.count)} ${esc(tr("satış"))} · ${esc(tr("satış tarihine göre"))}`, tab: "sales"})}
      ${kpi({label: "Brüt kâr", v: k.grossProfit, prev: p.grossProfit, spark: sp(t => t.profit), note: `${esc(tr("Marj"))} ${esc(pctTxt(k.margin))}`, tab: "finance"})}
      ${kpi({label: "Net kâr", v: k.netProfit, prev: p.netProfit, spark: sp(t => t.netProfit), note: esc(tr("Brüt kâr − gider + diğer gelir")), tab: "finance", tone: k.netProfit < 0 ? "neg" : ""})}
      ${kpi({label: "Tahsil edilen pay", v: ratio(lg.collected, lg.gross) ?? 0, kind: "pct", note: `${esc(tr("Açık"))}: ${esc(money(lg.open))}`, tab: "cash"})}
      ${kpi({label: "Ortalama satış", v: lg.avg, prev: lp.avg, note: `${num(lg.qty)} ${esc(tr("kalem"))}`, tab: "sales"})}
      ${kpi({label: "Müşteri", v: k.customers, kind: "count", note: `${num(k.newCustomers)} ${esc(tr("yeni"))} · ${num(k.returningCustomers)} ${esc(tr("geri gelen"))}`, tab: "clients"})}
      ${kpi({label: "Muayene", v: k.exams, kind: "count", note: `${num(d.patients.active)} ${esc(tr("aktif hasta"))}`, tab: "clinic"})}
      ${kpi({label: "Randevu gerçekleşme", v: ratio(k.appointments.done, k.appointments.total - k.appointments.cancel) ?? 0, kind: "pct", note: `${num(k.appointments.total)} ${esc(tr("randevu"))} · ${num(k.appointments.noshow)} ${esc(tr("gelmedi"))}`, tab: "appointments"})}
      ${kpi({label: "Gecikmiş aşı", v: d.patients.vaccines?.overdue || 0, kind: "count", inverse: true, note: `${num(d.patients.vaccines?.done || 0)} ${esc(tr("yapıldı"))} · ${num(d.patients.vaccines?.due30 || 0)} ${esc(tr("yaklaşan"))}`, tab: "vaccines", tone: d.patients.vaccines?.overdue ? "warn" : ""})}
    </div>
    <div class="rc-main">
      ${panel("Ciro ve satış eğrisi", lineChart(labelsOf(d), [{name: tr("Ciro (tahsil edilen)"), values: tl.map(t => t.revenue), color: "var(--rc-c1)"}, {name: tr("Satış (KDV dahil)"), values: tl.map(t => t.sales), color: "var(--rc-c2)", dash: true}, {name: tr("Gider"), values: tl.map(t => t.expenses), color: "var(--rc-c8)"}]), {sub: esc(tr(d.grain === "day" ? "Günlük" : d.grain === "week" ? "Haftalık" : "Aylık")), cls: "rc-wide"})}
      ${panel("Öne çıkanlar", `<ul class="rc-ins">${insights(d).map(([t, h, tab]) => `<li class="${t}" data-rc-tab="${tab}" role="button" tabindex="0"><i aria-hidden="true"></i><span>${h}</span></li>`).join("") || `<li>${esc(tr("Bu dönem için öne çıkan bir durum yok."))}</li>`}</ul>`)}
    </div>
    ${bridgePanel(d)}
    <div class="rc-grid3">
      ${panel("Hizmet / ürün dağılımı", donut([{name: tr("Hizmet"), amount: lg.service}, {name: tr("Ürün"), amount: lg.product}], {center: "Satış"}))}
      ${panel("Ödeme yöntemleri", donut(d.methods, {center: "Tahsilat"}))}
      ${panel("Türlere göre ciro", donut(d.species, {value: r => r.revenue, center: "Ciro"}))}
    </div>`;
  }
  function bridgePanel(d) {
    const b = d.bridge;
    const steps = [{label: tr("Dönem satışları"), v: b.sales, total: true, hint: tr("KDV dahil, satış tarihine göre")},
      {label: tr("Tahsil edilmeyen"), v: -b.unpaidOfPeriod, hint: tr("Bu dönemin satışlarında kalan açık bakiye")},
      {label: tr("Önceki satışların tahsilatı"), v: b.fromOlder, hint: tr("Daha önce yapılan satışlara bu dönemde gelen ödeme")},
      {label: tr("Satışa bağlı olmayan tahsilat"), v: b.loose, hint: tr("Müşteri hesabına alınan genel ödeme")},
      {label: tr("Ciro (tahsil edilen)"), v: b.revenue, total: true},
      {label: tr("Diğer gelir"), v: b.otherIncome, hint: tr("Gelir olarak girilen kasa kayıtları")},
      ...(b.unmatched ? [{label: tr("Fazla ödeme"), v: b.unmatched, hint: tr("Satış tutarını aşan tahsilat")}] : []),
      {label: tr("Kasaya giren toplam"), v: b.cashIn, total: true}];
    const rows = [["Dönem satışları (KDV dahil)", b.sales, "Satış raporu ve Prim raporu bu tutardan başlar."], ["− Tahsil edilmeyen kısım", -b.unpaidOfPeriod, "Bu dönemin satışlarında açık kalan bakiye."],
      ["+ Önceki dönem satışlarının tahsilatı", b.fromOlder, "Eski borçlardan bu dönemde alınan ödemeler."], ["+ Satışa bağlı olmayan tahsilat", b.loose, "Belirli bir satışa bağlanmamış hesap ödemeleri."],
      ["= Ciro (tahsil edilen)", b.revenue, "Genel Bakış, Patron ekranı ve İşletme Analizi bu tanımı kullanır."], ["+ Diğer gelir", b.otherIncome, "Kasa raporunda gelir olarak görünür."],
      ...(b.unmatched ? [["+ Fazla ödeme", b.unmatched, "Satış tutarını aşan tahsilatlar."]] : []), ["= Kasaya giren toplam", b.cashIn, "Kasa hareketleri raporundaki gelir toplamı."]];
    return panel("Ciro köprüsü: satıştan kasaya", `${waterfall(steps)}<div class="rc-bridge-t">${rows.map(([l, v, h]) => `<div class="${l.startsWith("=") ? "tot" : ""}"><span>${esc(tr(l))}</span><b>${esc(money(v))}</b><small>${esc(tr(h))}</small></div>`).join("")}</div>`,
      {sub: esc(tr("Raporlar arasındaki her fark burada adım adım açıklanır. Tüm raporlar aynı şube ve tarih aralığında bu rakamları verir; iptal satışlar hiçbirinde yoktur.")), cls: "rc-bridge"});
  }
  function finance(d) {
    const k = d.kpi, p = d.previous, lg = d.ledger.cur, tl = d.timeline;
    const line = (l, a, b, c, cls = "") => `<tr class="${cls}"><th>${esc(tr(l))}</th><td class="n">${esc(money(a))}</td><td class="n">${esc(money(b))}</td><td class="n">${esc(money(c))}</td><td class="n">${deltaHtml(a, c, l.includes("Gider") || l.includes("Maliyet") || l.includes("KDV"))}</td></tr>`;
    const pl = `<div class="rc-tscroll"><table class="rc-pl"><thead><tr><th></th><th class="n">${esc(tr("Tahsilat esası"))}</th><th class="n">${esc(tr("Satış esası"))}</th><th class="n">${esc(tr("Önceki dönem"))}</th><th class="n">${esc(tr("Değişim"))}</th></tr></thead><tbody>
      ${line("Ciro / satış (KDV dahil)", k.revenue, lg.gross, p.revenue, "head")}${line("KDV", k.vat, lg.vat, p.vat)}${line("Net satış (KDV hariç)", k.net, lg.net, p.net)}
      ${line("Maliyet (satılan malın)", k.cost, lg.cost, p.cost)}${line("Brüt kâr", k.grossProfit, lg.profit, p.grossProfit, "sub")}${line("Giderler", k.expenses, k.expenses, p.expenses)}
      ${line("Diğer gelir", k.otherIncome, k.otherIncome, p.otherIncome)}${line("Net kâr", k.netProfit, lg.profit - k.expenses + k.otherIncome, p.netProfit, "tot")}</tbody></table></div>
      <p class="rc-note">${esc(tr("Tahsilat esası: dönemde tahsil edilen tutar (vergi ve muhasebe için). Satış esası: dönemde yapılan satışlar (ödenip ödenmediğine bakılmaz). Tedarikçi ödemeleri kâra değil nakit akışına yansır; mal alışı satıldıkça maliyet olur."))}</p>`;
    const wf = waterfall([{label: tr("Ciro"), v: k.revenue, total: true}, {label: tr("KDV"), v: -k.vat}, {label: tr("Maliyet"), v: -k.cost}, {label: tr("Brüt kâr"), v: k.grossProfit, total: true}, {label: tr("Giderler"), v: -k.expenses}, {label: tr("Diğer gelir"), v: k.otherIncome}, {label: tr("Net kâr"), v: k.netProfit, total: true}]);
    return `<div class="rc-kpis">${kpi({label: "Ciro (tahsil edilen)", v: k.revenue, prev: p.revenue, tone: "lead"})}${kpi({label: "Brüt kâr", v: k.grossProfit, prev: p.grossProfit, note: `${esc(tr("Marj"))} ${esc(pctTxt(k.margin))}`})}${kpi({label: "Giderler", v: k.expenses, prev: p.expenses, inverse: true, tab: "expenses"})}${kpi({label: "Net kâr", v: k.netProfit, prev: p.netProfit, tone: k.netProfit < 0 ? "neg" : ""})}${kpi({label: "Kasaya giren", v: k.cashIn, prev: p.cashIn})}${kpi({label: "Kasadan çıkan", v: k.cashOut, prev: p.cashOut, inverse: true})}</div>
      <div class="rc-grid2">${panel("Kâr şelalesi", wf, {sub: esc(tr("Cirodan net kâra"))})}<div class="rc-rings">${ring(k.margin, "Brüt kâr marjı", "", "var(--rc-c3)")}${ring(ratio(k.netProfit, k.revenue), "Net kâr marjı", "", k.netProfit < 0 ? "var(--rc-bad)" : "var(--rc-good)")}${ring(ratio(k.expenses, k.revenue), "Giderin ciroya oranı", "", "var(--rc-c8)")}${ring(ratio(k.cost, k.net), "Maliyetin net satışa oranı", "", "var(--rc-c4)")}</div></div>
      ${panel("Kâr / zarar tablosu", pl)}
      ${panel("Dönemlere göre ciro, gider ve net kâr", columns(labelsOf(d), [{name: tr("Ciro"), values: tl.map(t => t.revenue), color: "var(--rc-c1)"}, {name: tr("Gider"), values: tl.map(t => t.expenses), color: "var(--rc-c8)"}, {name: tr("Net kâr"), values: tl.map(t => Math.max(0, t.netProfit)), color: "var(--rc-c3)"}]))}`;
  }
  function salesTab(d) {
    const lg = d.ledger.cur, lp = d.ledger.prev;
    return `<div class="rc-kpis">${kpi({label: "Satış (KDV dahil)", v: lg.gross, prev: lp.gross, tone: "lead"})}${kpi({label: "Satış adedi", v: lg.count, kind: "count", prev: lp.count})}${kpi({label: "Ortalama satış", v: lg.avg, prev: lp.avg})}${kpi({label: "Satılan kalem", v: lg.qty, kind: "count", prev: lp.qty})}${kpi({label: "İndirim", v: lg.discount, prev: lp.discount, inverse: true})}${kpi({label: "Satış kârı", v: lg.profit, prev: lp.profit})}${kpi({label: "İptal edilen", v: lg.cancelledAmount, inverse: true, note: `${num(lg.cancelled)} ${esc(tr("satış · toplamlara girmez"))}`})}</div>
      <div class="rc-grid2">${panel("Satış takvimi", calendar(d.daily || {}, d.period.from, d.period.to) || empty("Takvim görünümü 120 güne kadar olan aralıklarda gösterilir."), {sub: esc(tr("Koyu gün = yüksek satış; üzerine gelince ayrıntı"))})}
      ${panel("Haftanın günlerine göre satış", columns(d.weekday.map(w => tr(w.name).slice(0, 3)), [{name: tr("Ciro"), values: d.weekday.map(w => w.revenue), color: "var(--rc-c1)"}], {tipLabels: d.weekday.map(w => tr(w.name))}))}</div>
      ${panel("Gün ve saate göre satış yoğunluğu", heatmap(d.heat || [], {unit: "satış"}), {sub: esc(tr("Kaydın girildiği saate göre"))})}
      <div class="rc-grid2">${panel("Hizmet ve ürün satışı", columns(labelsOf(d), [{name: tr("Satış"), values: d.timeline.map(t => t.sales), color: "var(--rc-c2)"}, {name: tr("Satış kârı"), values: d.timeline.map(t => Math.max(0, t.salesProfit || 0)), color: "var(--rc-c3)"}]))}
      ${panel("Türlere göre satış", bars(d.species, {value: r => r.revenue, label: r => r.name, note: r => `${num(r.count)} ${esc(tr("satış"))}`, color: "var(--rc-c5)"}))}</div>
      ${panel("Satış listesi", `<div id="rcSalesList">${salesList()}</div>`, {sub: esc(tr("En yeni en üstte; satırı tıklayınca satış açılır."))})}`;
  }
  function salesList() {
    const s = st.sales;
    if (st.salesErr) return `<p class="rc-err">${esc(st.salesErr)}</p>`;
    if (!s) return `<div class="rc-loading"><span></span>${esc(tr("Satışlar yükleniyor…"))}</div>`;
    const pages = s.pages || 1, cur = s.page || 1;
    const set = [...new Set([1, pages, cur - 1, cur, cur + 1].filter(n => n >= 1 && n <= pages))].sort((a, b) => a - b);
    let pg = `<button type="button" data-rc-page="${cur - 1}" ${cur <= 1 ? "disabled" : ""}>‹</button>`, last = 0;
    for (const n of set) { if (n - last > 1) pg += `<span>…</span>`; pg += `<button type="button" data-rc-page="${n}" ${n === cur ? 'aria-current="page" disabled' : ""}>${n}</button>`; last = n; }
    pg += `<button type="button" data-rc-page="${cur + 1}" ${cur >= pages ? "disabled" : ""}>›</button>`;
    return `<div class="rc-sl-sum"><span>${esc(tr("Toplam"))} <b>${num(s.total)}</b> ${esc(tr("satış"))}</span><span>${esc(tr("Tutar"))} <b>${esc(money(s.sum.revenue))}</b></span><span>${esc(tr("Tahsil edilen"))} <b>${esc(money(s.sum.paid))}</b></span><span>${esc(tr("Açık"))} <b>${esc(money(s.sum.open))}</b></span></div>
      <div class="rc-tscroll"><table><thead><tr><th>${esc(tr("Tarih"))}</th><th>${esc(tr("Müşteri / hasta"))}</th><th>${esc(tr("İçerik"))}</th><th>${esc(tr("Personel"))}</th>${api.isDealer() && !st.branch ? `<th>${esc(tr("Şube"))}</th>` : ""}<th>${esc(tr("Ödeme"))}</th><th class="n">${esc(tr("Tutar"))}</th><th class="n">${esc(tr("Açık"))}</th></tr></thead>
      <tbody>${s.rows.length ? s.rows.map(r => `<tr ${go("record/sales/" + encodeURIComponent(r.id))}><td>${esc(dShort(r.date))}</td><td>${esc(r.clientName || "—")}${r.patientName ? `<small class="rc-sub">${esc(r.patientName)}</small>` : ""}</td><td class="rc-wrap">${esc(r.detail)}</td><td>${esc(r.clinician || "—")}</td>${api.isDealer() && !st.branch ? `<td>${esc(r.siteName || "—")}</td>` : ""}<td>${esc(r.method || "—")}</td><td class="n">${esc(money(r.amount))}</td><td class="n${r.open ? " rc-open" : ""}">${r.open ? esc(money(r.open)) : "—"}</td></tr>`).join("") : `<tr><td colspan="8" class="rc-none">${esc(tr("Bu dönemde satış yok."))}</td></tr>`}</tbody></table></div>
      <div class="rc-pager"><label>${esc(tr("Sayfa başına"))} <select data-rc-size>${[[15, "15"], [50, "50"], [100, "100"], [0, tr("Tümü")]].map(([v, l]) => `<option value="${v}" ${st.salesSize === v ? "selected" : ""}>${esc(l)}</option>`).join("")}</select></label><nav>${pages > 1 ? pg : ""}</nav></div>`;
  }
  function cashTab(d) {
    const k = d.kpi, lg = d.ledger.cur, b = d.bridge;
    const ag = AGING.map((t, i) => ({name: tr(t), amount: d.debt.aging?.[i] || 0}));
    return `<div class="rc-kpis">${kpi({label: "Ciro (tahsil edilen)", v: k.revenue, prev: d.previous.revenue, tone: "lead"})}${kpi({label: "Kasaya giren", v: k.cashIn, prev: d.previous.cashIn})}${kpi({label: "Kasadan çıkan", v: k.cashOut, prev: d.previous.cashOut, inverse: true})}${kpi({label: "Tedarikçi ödemesi", v: k.supplierPayments, prev: d.previous.supplierPayments, inverse: true})}${kpi({label: "Silinen borç", v: k.writeOffs, inverse: true})}${kpi({label: "Toplam açık alacak", v: d.debt.total, inverse: true, note: `${num(d.debt.count)} ${esc(tr("müşteri"))}`, tone: d.debt.total ? "warn" : ""})}</div>
      ${bridgePanel(d)}
      <div class="rc-grid2">${panel("Ödeme yöntemleri", donut(d.methods, {center: "Tahsilat"}))}
      <div class="rc-rings">${ring(ratio(lg.collected, lg.gross), "Dönem satışlarının tahsil edilen payı", esc(money(lg.collected)), "var(--rc-good)")}${ring(ratio(b.fromOlder, b.revenue), "Cironun eski satışlardan gelen payı", esc(money(b.fromOlder)), "var(--rc-c1)")}${ring(ratio(d.debt.aging ? d.debt.aging[3] + d.debt.aging[4] : 0, d.debt.total), "Alacağın 90 günü geçen payı", "", "var(--rc-bad)")}</div></div>
      <div class="rc-grid2">${panel("Alacak yaşlandırma", columns(ag.map(a => a.name), [{name: tr("Alacak"), values: ag.map(a => a.amount), color: "var(--rc-c4)"}]), {sub: esc(tr("Satış tarihinden bugüne geçen süreye göre"))})}
      ${panel("En yüksek borçlu müşteriler", bars(d.debt.top || [], {value: r => r.debt, label: r => r.name, note: r => esc(r.phone || ""), color: "var(--rc-c4)", link: owner, limit: 10}), {actions: api.canDebt() ? `<button type="button" class="button small" data-rc-go="borc-hatirlatma">${esc(tr("Borç hatırlatma gönder"))}</button>` : ""})}</div>
      ${panel("Dönemlere göre tahsilat", columns(labelsOf(d), [{name: tr("Bu dönemin satışlarından"), values: d.timeline.map(t => t.collected || 0), color: "var(--rc-c1)"}, {name: tr("Diğer tahsilat"), values: d.timeline.map(t => Math.max(0, (t.revenue || 0) - (t.collected || 0))), color: "var(--rc-c2)"}], {stacked: true}))}`;
  }
  function itemsTab(d) {
    const src = st.itemKind === "products" ? d.products : d.services;
    const by = {revenue: src.byRevenue, profit: src.byProfit, qty: src.byQty}[st.itemSort] || src.byRevenue;
    const all = [...d.services.byRevenue, ...d.products.byRevenue];
    const val = {revenue: r => r.revenue, profit: r => r.profit, qty: r => r.qty}[st.itemSort];
    const cols = [{t: "Kalem", f: r => r.name}, {t: "Kategori", f: r => r.category || "—"}, {t: "Adet", f: r => num(r.qty), s: r => r.qty, n: 1}, {t: "Satış", f: r => num(r.count), s: r => r.count, n: 1},
      {t: "Ciro", f: r => money(r.revenue), s: r => r.revenue, n: 1}, {t: "Maliyet", f: r => r.costKnown ? money(r.cost) : tr("girilmemiş"), s: r => r.cost, n: 1}, {t: "Kâr", f: r => money(r.profit), s: r => r.profit, n: 1},
      {t: "Marj", f: r => pctTxt(r.margin), s: r => r.margin, n: 1}, {t: "Müşteri", f: r => num(r.customers), s: r => r.customers, n: 1}];
    return `<div class="rc-kpis">${kpi({label: "Hizmet satışı", v: d.ledger.cur.service, prev: d.ledger.prev.service, tone: "lead"})}${kpi({label: "Ürün satışı", v: d.ledger.cur.product, prev: d.ledger.prev.product})}${kpi({label: "Satılan hizmet çeşidi", v: d.services.total, kind: "count"})}${kpi({label: "Satılan ürün çeşidi", v: d.products.total, kind: "count"})}${kpi({label: "Stok değeri", v: d.stock.value, note: esc(tr("Alış fiyatıyla"))})}${kpi({label: "Satılmayan stok", v: sum(d.stock.idle, x => x.value), inverse: true, note: `${num(d.stock.idleCount)} ${esc(tr("kalem"))}`, tone: d.stock.idleCount ? "warn" : ""})}</div>
      <div class="rc-toolbar">${seg("itemKind", st.itemKind, [["services", "Hizmetler"], ["products", "Ürünler"]])}${seg("itemSort", st.itemSort, [["revenue", "Ciroya göre"], ["profit", "Kâra göre"], ["qty", "Adede göre"]])}</div>
      <div class="rc-grid2">${panel(st.itemKind === "products" ? "En çok satan ürünler" : "En çok satan hizmetler", bars(by, {value: val, label: r => r.name, fmt: st.itemSort === "qty" ? v => num(v) : money, note: r => `${esc(money(r.revenue))} · ${esc(tr("kâr"))} ${esc(money(r.profit))} · ${esc(tr("marj"))} ${esc(pctTxt(r.margin))} · ${num(r.count)} ${esc(tr("satış"))}`, color: st.itemKind === "products" ? "var(--rc-c2)" : "var(--rc-c1)", link: item}))}
      ${panel("Kâr ve maliyet", bars(by, {label: r => r.name, stack: [{name: tr("Maliyet + KDV"), v: r => Math.max(0, r.revenue - r.profit), color: "var(--rc-c8)"}, {name: tr("Kâr"), v: r => Math.max(0, r.profit), color: "var(--rc-good)"}], link: item}))}</div>
      ${panel("ABC analizi (Pareto)", pareto(all, r => r.revenue, r => r.name), {sub: esc(tr("Cironun %80'ini getiren kalemler A sınıfıdır; stok ve fiyat kararlarında önceliklidir."))})}
      ${panel(st.itemKind === "products" ? "Ürün ayrıntı tablosu" : "Hizmet ayrıntı tablosu", table("items-" + st.itemKind, cols, src.byRevenue, {link: item, foot: [tr("Toplam"), "", num(sum(src.byRevenue, r => r.qty)), num(sum(src.byRevenue, r => r.count)), money(sum(src.byRevenue, r => r.revenue)), money(sum(src.byRevenue, r => r.cost)), money(sum(src.byRevenue, r => r.profit)), "", ""]}))}
      ${panel("Bu dönemde hiç satılmayan stok", table("idle", [{t: "Ürün", f: r => r.name}, {t: "Stok", f: r => num(r.stock), s: r => r.stock, n: 1}, {t: "Satış fiyatı", f: r => money(r.price), s: r => r.price, n: 1}, {t: "Bağlı değer", f: r => money(r.value), s: r => r.value, n: 1}], d.stock.idle || [], {link: item}), {sub: esc(tr("Elde bekleyen ve dönen sermaye"))})}`;
  }
  function clientsTab(d) {
    const k = d.kpi, by = {revenue: d.customers.byRevenue, profit: d.customers.byProfit, visits: d.customers.byVisits}[st.clientSort] || d.customers.byRevenue, f = d.clientsExtra?.frequency || {};
    const val = {revenue: r => r.revenue, profit: r => r.profit, visits: r => r.visits}[st.clientSort];
    return `<div class="rc-kpis">${kpi({label: "İşlem yapan müşteri", v: k.customers, kind: "count", tone: "lead"})}${kpi({label: "Yeni müşteri", v: k.newCustomers, kind: "count", note: esc(tr("İlk satışı bu dönemde"))})}${kpi({label: "Geri gelen müşteri", v: k.returningCustomers, kind: "count"})}${kpi({label: "Yeni kayıt", v: d.clientsExtra?.registered || 0, kind: "count", note: esc(tr("Bu dönemde kaydedilen"))})}${kpi({label: "Müşteri başına ciro", v: k.customers ? Math.round(k.revenue / k.customers) : 0})}${kpi({label: "Kaybedilme riski", v: d.clientsExtra?.lapsedCount || 0, kind: "count", inverse: true, note: esc(tr("90–365 gündür gelmeyen")), tone: d.clientsExtra?.lapsedCount ? "warn" : ""})}</div>
      <div class="rc-grid2">${panel("Yeni ve geri gelen", donut([{name: tr("Yeni"), amount: k.newCustomers}, {name: tr("Geri gelen"), amount: k.returningCustomers}], {fmt: v => num(v), center: "Müşteri"}))}
      ${panel("Ziyaret sıklığı", columns(Object.keys(f).map(x => x + " " + tr("ziyaret")), [{name: tr("Müşteri"), values: Object.values(f), color: "var(--rc-c5)"}], {fmt: v => num(v)}), {sub: esc(tr("Dönem içinde kaç kez gelindiği"))})}</div>
      <div class="rc-toolbar">${seg("clientSort", st.clientSort, [["revenue", "Ciroya göre"], ["profit", "Kâra göre"], ["visits", "Ziyarete göre"]])}</div>
      <div class="rc-grid2">${panel("En değerli müşteriler", bars(by, {value: val, label: r => r.name, fmt: st.clientSort === "visits" ? v => num(v) + " " + tr("ziyaret") : money, note: r => `${num(r.visits)} ${esc(tr("ziyaret"))} · ${esc(tr("son"))} ${esc(r.last ? dShort(r.last) : "—")}${r.debt ? ` · <em class="rc-open">${esc(tr("borç"))} ${esc(money(r.debt))}</em>` : ""}`, color: "var(--rc-c1)", link: owner}))}
      ${panel("Geri kazanılması gereken müşteriler", table("lapsed", [{t: "Müşteri", f: r => r.name}, {t: "Telefon", f: r => r.phone || "—"}, {t: "Son satış", f: r => r.last ? dShort(r.last) : "—", s: r => r.last}, {t: "Toplam harcama", f: r => money(r.life), s: r => r.life, n: 1}, {t: "Borç", f: r => r.debt ? money(r.debt) : "—", s: r => r.debt, n: 1}], d.clientsExtra?.lapsed || [], {link: owner, limit: 30}), {sub: esc(tr("Son satışı 90–365 gün önce olan, harcamasına göre sıralı. Hatırlatma veya kampanya için."))})}</div>
      ${panel("Müşteri ayrıntı tablosu", table("clients", [{t: "Müşteri", f: r => r.name}, {t: "Telefon", f: r => r.phone || "—"}, {t: "Satış", f: r => num(r.count), s: r => r.count, n: 1}, {t: "Ziyaret", f: r => num(r.visits), s: r => r.visits, n: 1}, {t: "Ciro", f: r => money(r.revenue), s: r => r.revenue, n: 1}, {t: "Kâr", f: r => money(r.profit), s: r => r.profit, n: 1}, {t: "Ortalama", f: r => money(r.avgTicket), s: r => r.avgTicket, n: 1}, {t: "Borç", f: r => r.debt ? money(r.debt) : "—", s: r => r.debt, n: 1}, {t: "Son geliş", f: r => r.last ? dShort(r.last) : "—", s: r => r.last}], d.customers.byRevenue, {link: owner}))}`;
  }
  function clinicTab(d) {
    const pt = d.patients;
    return `<div class="rc-kpis">${kpi({label: "Aktif hasta", v: pt.active, kind: "count", tone: "lead", note: esc(tr("Dönemde işlem gören"))})}${kpi({label: "Yeni hasta", v: pt.new, kind: "count"})}${kpi({label: "Kayıtlı hasta", v: pt.registered, kind: "count"})}${kpi({label: "Muayene", v: pt.exams, kind: "count"})}${kpi({label: "Tedavi / bakım", v: pt.treatments, kind: "count"})}${kpi({label: "Ameliyat", v: pt.surgeries || 0, kind: "count"})}${kpi({label: "Yatış", v: pt.stays || 0, kind: "count"})}${kpi({label: "Laboratuvar", v: pt.labs || 0, kind: "count"})}</div>
      <div class="rc-grid3">${panel("Türlere göre aktif hasta", donut(pt.species, {value: r => r.active, fmt: v => num(v), center: "Hasta"}))}${panel("Yaş dağılımı", columns(pt.ages.map(a => a.name), [{name: tr("Hasta"), values: pt.ages.map(a => a.count), color: "var(--rc-c2)"}], {fmt: v => num(v), h: 200}))}${panel("Cinsiyet", donut(pt.sexes, {value: r => r.count, fmt: v => num(v), center: "Hasta"}))}</div>
      <div class="rc-grid2">${panel("Muayene türleri", bars(pt.examTypes || [], {value: r => r.count, label: r => r.name, fmt: v => num(v), color: "var(--rc-c1)", limit: 15}))}${panel("Irklar", bars(pt.breeds, {value: r => r.count, label: r => r.name, fmt: v => num(v), color: "var(--rc-c5)", limit: 12}))}</div>
      ${panel("Türlere göre klinik özet", table("species", [{t: "Tür", f: r => r.name}, {t: "Aktif hasta", f: r => num(r.active), s: r => r.active, n: 1}, {t: "Yeni", f: r => num(r.new), s: r => r.new, n: 1}, {t: "Muayene", f: r => num(r.exams), s: r => r.exams, n: 1}, {t: "Bakım", f: r => num(r.care), s: r => r.care, n: 1}, {t: "Ciro", f: r => money(r.revenue), s: r => r.revenue, n: 1}, {t: "Hasta başına ciro", f: r => r.active ? money(Math.round(r.revenue / r.active)) : "—", s: r => r.active ? r.revenue / r.active : 0, n: 1}], pt.species, {search: false}))}
      ${(pt.care || []).length ? panel("Bakım ve tedavi türleri", bars(pt.care, {value: r => r.count, label: r => r.name, fmt: v => num(v), color: "var(--rc-c3)"})) : ""}`;
  }
  function vaccinesTab(d) {
    const v = d.patients.vaccines || {done: 0, overdue: 0, due30: 0, byName: [], bySpecies: []};
    return `<div class="rc-kpis">${kpi({label: "Yapılan aşı", v: v.done, kind: "count", tone: "lead"})}${kpi({label: "Gecikmiş aşı", v: v.overdue, kind: "count", inverse: true, tone: v.overdue ? "neg" : "", tab: "", note: esc(tr("Tarihi geçmiş, yapılmamış"))})}${kpi({label: "30 gün içinde", v: v.due30, kind: "count", note: esc(tr("Yaklaşan aşı"))})}${kpi({label: "Gecikmiş takip (tümü)", v: d.patients.overdue || 0, kind: "count", inverse: true})}</div>
      <div class="rc-grid2"><div class="rc-rings">${ring(ratio(v.done, v.done + v.overdue), "Aşı uyum oranı", esc(tr("Yapılan / (yapılan + geciken)")), "var(--rc-good)")}</div>
      ${panel("Gecikmiş takip türleri", bars(d.patients.overdueKinds || [], {value: r => r.count, label: r => r.name, fmt: x => num(x), color: "var(--rc-bad)"}), {actions: `<button type="button" class="button small" data-rc-go="reports/overdue">${esc(tr("Gecikmiş aşı listesi"))}</button>`})}</div>
      <div class="rc-grid2">${panel("Yapılan aşılar", bars(v.byName || [], {value: r => r.count, label: r => r.name, fmt: x => num(x), color: "var(--rc-c3)", limit: 15}))}${panel("Türlere göre aşı", donut(v.bySpecies || [], {value: r => r.count, fmt: x => num(x), center: "Aşı"}))}</div>
      <p class="rc-links"><button type="button" class="button small" data-rc-go="reports/followups">${esc(tr("Aşı ve takip raporu"))}</button><button type="button" class="button small" data-rc-go="reports/vaccinations">${esc(tr("Aşı uygulama istatistikleri"))}</button></p>`;
  }
  function appointmentsTab(d) {
    const a = d.kpi.appointments, x = d.appointments || {byStaff: [], byWeekday: [], reasons: [], heat: []};
    return `<div class="rc-kpis">${kpi({label: "Randevu", v: a.total, kind: "count", tone: "lead"})}${kpi({label: "Gerçekleşen", v: a.done, kind: "count"})}${kpi({label: "Gelmedi", v: a.noshow, kind: "count", inverse: true, tone: a.noshow ? "warn" : ""})}${kpi({label: "İptal", v: a.cancel, kind: "count", inverse: true})}${kpi({label: "Bekleyen", v: a.waiting, kind: "count"})}${kpi({label: "Web / online", v: a.online, kind: "count"})}</div>
      <div class="rc-grid2">${panel("Randevu hunisi", funnel([{label: "Oluşturulan", v: a.total}, {label: "İptal edilmeyen", v: a.total - a.cancel}, {label: "Gerçekleşen", v: a.done}]))}
      <div class="rc-rings">${ring(ratio(a.done, a.total - a.cancel), "Gerçekleşme oranı", "", "var(--rc-good)")}${ring(ratio(a.noshow, a.total - a.cancel), "Gelmeme oranı", "", "var(--rc-bad)")}${ring(ratio(a.online, a.total), "Online randevu payı", "", "var(--rc-c1)")}</div></div>
      ${panel("Personele göre randevu sonucu", bars(x.byStaff, {label: r => r.name, fmt: v => num(v), stack: [{name: tr("Gerçekleşen"), v: r => r.done, color: "var(--rc-good)"}, {name: tr("Bekleyen"), v: r => r.waiting, color: "var(--rc-c1)"}, {name: tr("Gelmedi"), v: r => r.noshow, color: "var(--rc-c3)"}, {name: tr("İptal"), v: r => r.cancel, color: "var(--rc-bad)"}], note: r => `${esc(tr("gerçekleşme"))} ${esc(pctTxt(ratio(r.done, r.total - r.cancel)))}`}))}
      <div class="rc-grid2">${panel("Haftanın günlerine göre", columns(x.byWeekday.map(w => tr(w.name).slice(0, 3)), [{name: tr("Gerçekleşen"), values: x.byWeekday.map(w => w.done), color: "var(--rc-good)"}, {name: tr("Gelmedi"), values: x.byWeekday.map(w => w.noshow), color: "var(--rc-c3)"}, {name: tr("Diğer"), values: x.byWeekday.map(w => Math.max(0, w.total - w.done - w.noshow)), color: "var(--rc-c1)"}], {stacked: true, fmt: v => num(v), tipLabels: x.byWeekday.map(w => tr(w.name))}))}
      ${panel("Randevu nedenleri", bars(x.reasons, {value: r => r.count, label: r => r.name, fmt: v => num(v), color: "var(--rc-c5)"}))}</div>
      ${panel("Gün ve saate göre randevu yoğunluğu", heatmap((x.heat || []).map(c => [c[0], c[1], c[2], 0]), {unit: "randevu"}), {sub: esc(tr("Personel planlaması için en yoğun saatler"))})}`;
  }
  function staffTab(d) {
    const com = commissionOf(d), rows = d.staff.map((s, i) => ({...s, com: com[i]}));
    const sorter = {sales: r => r.sales || 0, profit: r => r.salesProfit || 0, exams: r => r.exams, appointments: r => r.appointments}[st.staffSort];
    const sorted = [...rows].sort((a, b) => sorter(b) - sorter(a));
    const link = r => `data-rc-staff="${esc(r.name)}" tabindex="0"`;
    return `<div class="rc-kpis">${kpi({label: "Personel satışı", v: sum(rows, r => r.sales), tone: "lead", note: esc(tr("Satış tarihine göre, KDV dahil"))})}${kpi({label: "Tahsil edilen", v: sum(rows, r => r.collectedSales)})}${kpi({label: "Açık kalan", v: sum(rows, r => r.openSales), inverse: true})}${kpi({label: "Tahmini prim", v: sum(com, c => c || 0), note: esc(tr("Prim oranlarına göre"))})}</div>
      <div class="rc-toolbar">${seg("staffSort", st.staffSort, [["sales", "Satışa göre"], ["profit", "Kâra göre"], ["exams", "Muayeneye göre"], ["appointments", "Randevuya göre"]])}</div>
      ${panel("Personel performansı", bars(sorted, {label: r => r.name, link, stack: st.staffSort === "sales" || st.staffSort === "profit" ? [{name: tr("Hizmet"), v: r => r.serviceSales || 0, color: "var(--rc-c1)"}, {name: tr("Ürün"), v: r => r.productSales || 0, color: "var(--rc-c2)"}] : undefined, value: st.staffSort === "exams" ? r => r.exams : r => r.appointments, fmt: st.staffSort === "exams" || st.staffSort === "appointments" ? v => num(v) : money, color: "var(--rc-c5)", note: r => `${num(r.salesCount || 0)} ${esc(tr("satış"))} · ${esc(tr("tahsil"))} ${esc(money(r.collectedSales || 0))}${r.openSales ? ` · <em class="rc-open">${esc(tr("açık"))} ${esc(money(r.openSales))}</em>` : ""} · ${num(r.exams)} ${esc(tr("muayene"))} · ${num(r.appointments)} ${esc(tr("randevu"))}`, limit: 30}))}
      ${panel("Personel ayrıntı tablosu", table("staff", [{t: "Personel", f: r => r.name}, {t: "Satış", f: r => money(r.sales || 0), s: r => r.sales || 0, n: 1}, {t: "Adet", f: r => num(r.salesCount || 0), s: r => r.salesCount || 0, n: 1}, {t: "Hizmet", f: r => money(r.serviceSales || 0), s: r => r.serviceSales || 0, n: 1}, {t: "Ürün", f: r => money(r.productSales || 0), s: r => r.productSales || 0, n: 1}, {t: "Tahsil edilen", f: r => money(r.collectedSales || 0), s: r => r.collectedSales || 0, n: 1}, {t: "Açık", f: r => money(r.openSales || 0), s: r => r.openSales || 0, n: 1}, {t: "Kâr", f: r => money(r.salesProfit || 0), s: r => r.salesProfit || 0, n: 1}, {t: "Müşteri", f: r => num(r.customers), s: r => r.customers, n: 1}, {t: "Muayene", f: r => num(r.exams), s: r => r.exams, n: 1}, {t: "Randevu", f: r => num(r.appointments), s: r => r.appointments, n: 1}, {t: "Tahmini prim", f: r => r.com === null ? tr("prim dışı") : money(r.com), s: r => r.com || 0, n: 1}], rows, {link}),
        {sub: esc(tr("Satır tıklanınca o personelin satışları açılır. Prim tutarının kesin hesabı Personel Prim Raporu'ndadır.")), actions: api.canPrim?.() ? `<button type="button" class="button small" data-rc-go="prim-raporu">${esc(tr("Personel Prim Raporu"))}</button>` : ""})}`;
  }
  function branchesTab(d) {
    const rows = d.branchBreakdown || [];
    if (rows.length < 2) return empty("Şube karşılaştırması için şube seçimini 'Tüm şubeler' yapın.");
    return `${panel("Şubelere göre ciro ve net kâr", columns(rows.map(r => r.name), [{name: tr("Ciro"), values: rows.map(r => r.revenue), color: "var(--rc-c1)"}, {name: tr("Brüt kâr"), values: rows.map(r => r.profit), color: "var(--rc-c3)"}, {name: tr("Net kâr"), values: rows.map(r => Math.max(0, r.netProfit)), color: "var(--rc-good)"}]))}
      <div class="rc-grid2">${panel("Ciro payı", donut(rows, {value: r => r.revenue, center: "Ciro"}))}${panel("Randevu ve muayene", columns(rows.map(r => r.name), [{name: tr("Randevu"), values: rows.map(r => r.appointments), color: "var(--rc-c5)"}, {name: tr("Muayene"), values: rows.map(r => r.exams), color: "var(--rc-c2)"}], {fmt: v => num(v)}))}</div>
      ${panel("Şube karşılaştırma tablosu", table("branches", [{t: "Şube", f: r => r.name}, {t: "Ciro", f: r => money(r.revenue), s: r => r.revenue, n: 1}, {t: "Brüt kâr", f: r => money(r.profit), s: r => r.profit, n: 1}, {t: "Gider", f: r => money(r.expenses), s: r => r.expenses, n: 1}, {t: "Diğer gelir", f: r => money(r.income), s: r => r.income, n: 1}, {t: "Net kâr", f: r => money(r.netProfit), s: r => r.netProfit, n: 1}, {t: "Satış", f: r => num(r.count), s: r => r.count, n: 1}, {t: "Ortalama", f: r => money(r.avgTicket), s: r => r.avgTicket, n: 1}, {t: "Müşteri", f: r => num(r.customers), s: r => r.customers, n: 1}, {t: "Muayene", f: r => num(r.exams), s: r => r.exams, n: 1}, {t: "Randevu", f: r => num(r.appointments), s: r => r.appointments, n: 1}], rows, {search: false}))}`;
  }
  function expensesTab(d) {
    const k = d.kpi, p = d.previous;
    return `<div class="rc-kpis">${kpi({label: "Giderler", v: k.expenses, prev: p.expenses, inverse: true, tone: "lead"})}${kpi({label: "Tedarikçi ödemesi", v: k.supplierPayments, prev: p.supplierPayments, inverse: true})}${kpi({label: "Mal alışı", v: k.purchases, prev: p.purchases, inverse: true})}${kpi({label: "Diğer gelir", v: k.otherIncome, prev: p.otherIncome})}${kpi({label: "Giderin ciroya oranı", v: ratio(k.expenses, k.revenue) ?? 0, kind: "pct", inverse: true})}</div>
      <div class="rc-grid2">${panel("Gider grupları", donut(d.expenseGroups, {center: "Gider"}))}${panel("Dönemlere göre gider", columns(labelsOf(d), [{name: tr("Gider"), values: d.timeline.map(t => t.expenses), color: "var(--rc-c8)"}, {name: tr("Tedarikçi ödemesi"), values: d.timeline.map(t => t.supplier || 0), color: "var(--rc-c4)"}], {stacked: true}))}</div>
      ${panel("Gider kategorileri", table("expcat", [{t: "Kategori", f: r => r.name}, {t: "Grup", f: r => r.group}, {t: "Kayıt", f: r => num(r.count), s: r => r.count, n: 1}, {t: "Tutar", f: r => money(r.amount), s: r => r.amount, n: 1}, {t: "Pay", f: r => pctTxt(ratio(r.amount, k.expenses)), s: r => r.amount, n: 1}], d.expenseCategories, {foot: [tr("Toplam"), "", num(sum(d.expenseCategories, r => r.count)), money(k.expenses), ""]}), {actions: `<button type="button" class="button small" data-rc-go="giderler">${esc(tr("Giderler sayfası"))}</button>`})}`;
  }

  // ───────────────────────── Excel
  function exportXlsx() {
    const d = st.data; if (!d) return;
    const c = v => Math.round(v || 0) / 100, k = d.kpi, b = d.bridge, lg = d.ledger.cur;
    const sheets = [
      {name: tr("Özet"), headers: [tr("Gösterge"), tr("Değer"), tr("Önceki dönem")], rows: [[tr("Dönem"), `${d.period.from} – ${d.period.to}`, `${d.period.prevFrom} – ${d.period.prevTo}`], [tr("Şube"), branchName(st.branch), ""],
        [tr("Ciro (tahsil edilen)"), c(k.revenue), c(d.previous.revenue)], [tr("Satış (KDV dahil)"), c(lg.gross), c(d.ledger.prev.gross)], [tr("Satış adedi"), lg.count, d.ledger.prev.count], [tr("KDV"), c(k.vat), c(d.previous.vat)], [tr("Maliyet"), c(k.cost), c(d.previous.cost)],
        [tr("Brüt kâr"), c(k.grossProfit), c(d.previous.grossProfit)], [tr("Giderler"), c(k.expenses), c(d.previous.expenses)], [tr("Diğer gelir"), c(k.otherIncome), c(d.previous.otherIncome)], [tr("Net kâr"), c(k.netProfit), c(d.previous.netProfit)],
        [tr("Kasaya giren"), c(k.cashIn), c(d.previous.cashIn)], [tr("Kasadan çıkan"), c(k.cashOut), c(d.previous.cashOut)], [tr("Açık alacak"), c(d.debt.total), ""], [tr("İptal edilen satış"), lg.cancelled, d.ledger.prev.cancelled]]},
      {name: tr("Ciro köprüsü"), headers: [tr("Adım"), tr("Tutar")], rows: [[tr("Dönem satışları"), c(b.sales)], [tr("Tahsil edilmeyen"), -c(b.unpaidOfPeriod)], [tr("Önceki satışların tahsilatı"), c(b.fromOlder)], [tr("Satışa bağlı olmayan tahsilat"), c(b.loose)], [tr("Ciro (tahsil edilen)"), c(b.revenue)], [tr("Diğer gelir"), c(b.otherIncome)], [tr("Fazla ödeme"), c(b.unmatched)], [tr("Kasaya giren toplam"), c(b.cashIn)]]},
      {name: tr("Zaman serisi"), headers: [tr("Dönem"), tr("Ciro"), tr("Satış"), tr("Satış adedi"), tr("Brüt kâr"), tr("Gider"), tr("Net kâr")], rows: d.timeline.map(t => [t.key, c(t.revenue), c(t.sales), t.salesCount || 0, c(t.profit), c(t.expenses), c(t.netProfit)])},
      ...[["Hizmetler", d.services], ["Ürünler", d.products]].map(([n, s]) => ({name: tr(n), headers: [tr("Kalem"), tr("Kategori"), tr("Adet"), tr("Satış"), tr("Ciro"), tr("Maliyet"), tr("Kâr"), tr("Marj %"), tr("Müşteri")], rows: s.byRevenue.map(r => [r.name, r.category || "", r.qty, r.count, c(r.revenue), c(r.cost), c(r.profit), r.margin, r.customers])})),
      {name: tr("Müşteriler"), headers: [tr("Müşteri"), tr("Telefon"), tr("Satış"), tr("Ziyaret"), tr("Ciro"), tr("Kâr"), tr("Borç"), tr("Son geliş")], rows: d.customers.byRevenue.map(r => [r.name, r.phone || "", r.count, r.visits, c(r.revenue), c(r.profit), c(r.debt), r.last || ""])},
      {name: tr("Gelmeyen müşteriler"), headers: [tr("Müşteri"), tr("Telefon"), tr("Son satış"), tr("Toplam harcama"), tr("Borç")], rows: (d.clientsExtra?.lapsed || []).map(r => [r.name, r.phone, r.last, c(r.life), c(r.debt)])},
      {name: tr("Personel"), headers: [tr("Personel"), tr("Satış"), tr("Adet"), tr("Hizmet"), tr("Ürün"), tr("Tahsil edilen"), tr("Açık"), tr("Kâr"), tr("Muayene"), tr("Randevu")], rows: d.staff.map(r => [r.name, c(r.sales), r.salesCount || 0, c(r.serviceSales), c(r.productSales), c(r.collectedSales), c(r.openSales), c(r.salesProfit), r.exams, r.appointments])},
      {name: tr("Randevular"), headers: [tr("Personel"), tr("Toplam"), tr("Gerçekleşen"), tr("Gelmedi"), tr("İptal"), tr("Bekleyen")], rows: (d.appointments?.byStaff || []).map(r => [r.name, r.total, r.done, r.noshow, r.cancel, r.waiting])},
      {name: tr("Aşılar"), headers: [tr("Aşı"), tr("Adet")], rows: (d.patients.vaccines?.byName || []).map(r => [r.name, r.count])},
      {name: tr("Borçlular"), headers: [tr("Müşteri"), tr("Telefon"), tr("Borç")], rows: (d.debt.top || []).map(r => [r.name, r.phone || "", c(r.debt)])},
      {name: tr("Giderler"), headers: [tr("Kategori"), tr("Grup"), tr("Kayıt"), tr("Tutar")], rows: d.expenseCategories.map(r => [r.name, r.group, r.count, c(r.amount)])},
      ...((d.branchBreakdown || []).length > 1 ? [{name: tr("Şubeler"), headers: [tr("Şube"), tr("Ciro"), tr("Brüt kâr"), tr("Gider"), tr("Net kâr"), tr("Satış"), tr("Müşteri")], rows: d.branchBreakdown.map(r => [r.name, c(r.revenue), c(r.profit), c(r.expenses), c(r.netProfit), r.count, r.customers])}] : [])];
    const url = URL.createObjectURL(new Blob([workbook(sheets)], {type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"}));
    const a = document.createElement("a"); a.href = url; a.download = `rapor-merkezi-${d.period.from}-${d.period.to}.xlsx`; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 4000);
  }

  // ───────────────────────── çizim
  function draw(animate = false) {
    charts.clear(); chartSeq = 0; tip.hidden = true;
    const d = st.data, branches = api.isDealer() ? api.branches() : [];
    const tabs = TABS.filter(([k]) => k !== "branches" || (branches.length > 1 && (d?.branchBreakdown || []).length > 1));
    if (!tabs.some(([k]) => k === st.tab)) st.tab = "summary";
    const scope = d ? `${esc(api.date(d.period.from))} – ${esc(api.date(d.period.to))}${branches.length > 1 ? " · " + esc(branchName(st.branch)) : ""}` : "";
    const body = st.loading && !d ? `<div class="rc-loading"><span></span>${esc(tr("Rapor hazırlanıyor…"))}</div>` : st.error ? `<p class="rc-err">${esc(st.error)}</p>` : d ? ({summary, finance, sales: salesTab, cash: cashTab, items: itemsTab, clients: clientsTab, clinic: clinicTab, vaccines: vaccinesTab, appointments: appointmentsTab, staff: staffTab, branches: branchesTab, expenses: expensesTab}[st.tab] || summary)(d) : "";
    shell.innerHTML = `<header class="rc-hero"><div><span class="rc-eyebrow">${esc(tr("Rapor Merkezi"))}</span><h2>${esc(tr("Kliniğinizin tüm rakamları, tek yerde"))}</h2><p>${scope}${d ? ` · ${esc(tr("Önceki dönem"))}: ${esc(api.date(d.period.prevFrom))} – ${esc(api.date(d.period.prevTo))}` : ""}</p></div>
      <div class="rc-hero-act"><button type="button" class="button" data-rc-act="excel" ${d ? "" : "disabled"}>${esc(tr("Excel'e aktar"))}</button><button type="button" class="button" data-rc-act="reload" aria-label="${esc(tr("Yenile"))}">↻</button></div></header>
      <section class="rc-filters" aria-label="${esc(tr("Dönem ve şube"))}"><div class="rc-presets">${PRESETS.map(([k, l]) => `<button type="button" data-rc-preset="${k}" aria-pressed="${st.preset === k}">${esc(tr(l))}</button>`).join("")}</div>
      <div class="rc-range"><label>${esc(tr("Başlangıç"))}<input type="date" id="rcFrom" value="${st.from}" max="${st.to}"></label><label>${esc(tr("Bitiş"))}<input type="date" id="rcTo" value="${st.to}" min="${st.from}"></label>
      ${branches.length > 1 ? `<label>${esc(tr("Şube"))}<select id="rcBranch"><option value="">${esc(tr("Tüm şubeler"))}</option>${branches.map(b => `<option value="${esc(b.id)}" ${st.branch === b.id ? "selected" : ""}>${esc(b.name)}</option>`).join("")}</select></label>` : ""}
      ${st.loading && d ? `<span class="rc-mini-load" aria-label="${esc(tr("Yükleniyor…"))}"></span>` : ""}</div></section>
      ${d ? `<nav class="rc-tabs" role="tablist">${tabs.map(([k, l, ic]) => `<button type="button" role="tab" data-rc-tab="${k}" aria-selected="${st.tab === k}"><i aria-hidden="true">${ic}</i>${esc(tr(l))}</button>`).join("")}</nav>` : ""}
      <div class="rc-body${animate || !RM ? " rc-anim" : ""}" role="tabpanel">${body}</div>
      ${d ? `<footer class="rc-foot"><span>${esc(tr("Ciro"))} = ${esc(tr("dönemde tahsil edilen satış bedeli"))}</span><span>${esc(tr("Satış"))} = ${esc(tr("dönemde yapılan satışlar (KDV dahil)"))}</span><span>${esc(tr("İptal satışlar hiçbir toplamda yoktur"))}</span>${d.cached ? `<span>${esc(tr("Hızlı önbellekten"))}</span>` : ""}</footer>` : ""}`;
    countUp();
  }
  function countUp() {
    const els = shell.querySelectorAll("[data-rc-count]");
    if (RM) return;
    const t0 = performance.now(), dur = 900;
    const fmt = (el, v) => { const k = el.dataset.kind; el.textContent = k === "money" ? money(v) : k === "pct" ? pctTxt(v) : num(Math.round(v)); };
    const tick = now => { const p = Math.min(1, (now - t0) / dur), e = 1 - Math.pow(1 - p, 3); els.forEach(el => fmt(el, Number(el.dataset.rcCount) * e)); if (p < 1 && root.isConnected) requestAnimationFrame(tick); };
    requestAnimationFrame(tick);
  }

  // ───────────────────────── etkileşim
  function showTip(html, ev) {
    tip.innerHTML = html; tip.hidden = false;
    const r = tip.getBoundingClientRect(), vw = innerWidth, vh = innerHeight;
    let x = ev.clientX + 14, y = ev.clientY + 14;
    if (x + r.width > vw - 8) x = ev.clientX - r.width - 14; if (y + r.height > vh - 8) y = ev.clientY - r.height - 14;
    tip.style.left = Math.max(8, x) + "px"; tip.style.top = Math.max(8, y) + "px";
  }
  shell.addEventListener("pointermove", e => {
    const hit = e.target.closest(".rc-hit");
    if (hit) {
      const box = hit.closest("[data-rc-chart]"), m = charts.get(box?.dataset.rcChart); if (!m) return;
      const svg = hit.ownerSVGElement, pt = svg.createSVGPoint(); pt.x = e.clientX; pt.y = e.clientY;
      const loc = pt.matrixTransform(svg.getScreenCTM().inverse());
      let i;
      if (m.type === "line") { i = m.n === 1 ? 0 : Math.round((loc.x - m.x0) / (m.w / (m.n - 1))); i = clamp(i, 0, m.n - 1); const cx = m.n === 1 ? m.x0 + m.w / 2 : m.x0 + i * m.w / (m.n - 1); const cr = svg.querySelector(".rc-cross"); cr.setAttribute("x1", cx); cr.setAttribute("x2", cx); cr.removeAttribute("hidden"); }
      else { const band = m.w / m.n; i = clamp(Math.floor((loc.x - m.x0) / band), 0, m.n - 1); const bd = svg.querySelector(".rc-band"); bd.setAttribute("x", m.x0 + i * band); bd.removeAttribute("hidden"); }
      showTip(`<b>${esc(m.labels[i])}</b>${m.series.map(s => `<span><i style="--k:${s.color}"></i>${esc(s.name)}<em>${esc(m.fmt(s.values[i] || 0))}</em></span>`).join("")}`, e);
      return;
    }
    const t = e.target.closest("[data-tip]");
    if (t) { showTip(esc(t.dataset.tip).replace(/ — /, "<br>"), e); return; }
    if (!tip.hidden) { tip.hidden = true; shell.querySelectorAll(".rc-cross,.rc-band").forEach(x => x.setAttribute("hidden", "")); }
  });
  shell.addEventListener("pointerleave", () => { tip.hidden = true; shell.querySelectorAll(".rc-cross,.rc-band").forEach(x => x.setAttribute("hidden", "")); });
  shell.addEventListener("click", e => {
    const t = e.target.closest("button,[data-rc-go],[data-rc-tab],[data-rc-staff]"); if (!t || t.disabled) return;
    if (t.dataset.rcPreset) { const r = presets()[t.dataset.rcPreset]; st.preset = t.dataset.rcPreset; st.from = r[0]; st.to = r[1]; return load(); }
    if (t.dataset.rcTab !== undefined && t.dataset.rcTab !== "") { st.tab = t.dataset.rcTab; remember(); draw(true); if (st.tab === "sales" && !st.sales) loadSales(1); root.scrollIntoView?.({block: "start", behavior: RM ? "auto" : "smooth"}); return; }
    if (t.dataset.rcSet) { st[t.dataset.rcSet] = t.dataset.v; remember(); draw(true); return; }
    if (t.dataset.rcSort) { const tb = st.tables[t.dataset.rcSort] ||= {sort: null, dir: -1, q: ""}, i = Number(t.dataset.i); if (tb.sort === i) tb.dir = -tb.dir; else { tb.sort = i; tb.dir = -1; } draw(); return; }
    if (t.dataset.rcPage) { loadSales(Number(t.dataset.rcPage)); return; }
    if (t.dataset.rcAct === "excel") return exportXlsx();
    if (t.dataset.rcAct === "reload") return load();
    if (t.dataset.rcStaff) return api.salesByStaff(t.dataset.rcStaff, st.from, st.to);
    if (t.dataset.rcGo) return api.go(t.dataset.rcGo);
  });
  shell.addEventListener("keydown", e => { if ((e.key === "Enter" || e.key === " ") && e.target.matches("[data-rc-go],[data-rc-tab],[data-rc-staff]") && e.target.tagName !== "BUTTON") { e.preventDefault(); e.target.click(); } });
  shell.addEventListener("change", e => {
    const id = e.target.id;
    if (id === "rcFrom" || id === "rcTo") { const f = shell.querySelector("#rcFrom").value, t = shell.querySelector("#rcTo").value; if (!f || !t) return; st.from = f <= t ? f : t; st.to = f <= t ? t : f; st.preset = ""; return load(); }
    if (id === "rcBranch") { st.branch = e.target.value; api.setBranch?.(st.branch); return load(); }
    if (e.target.matches("[data-rc-size]")) { st.salesSize = Number(e.target.value); remember(); loadSales(1); }
  });
  let qTimer = 0;
  shell.addEventListener("input", e => {
    if (!e.target.matches("[data-rc-q]")) return;
    const key = e.target.dataset.rcQ, val = e.target.value; (st.tables[key] ||= {sort: null, dir: -1, q: ""}).q = val;
    clearTimeout(qTimer); qTimer = setTimeout(() => { draw(); const inp = shell.querySelector(`[data-rc-q="${key}"]`); if (inp) { inp.focus(); inp.setSelectionRange(val.length, val.length); } }, 220);
  });
  load();
}
