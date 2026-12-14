// Patron ekranı (klinik ve şube yöneticisi): bugün, ay hedefi ve tahmini, 14 günlük eğilim, sağlık puanı, öncelikli uyarılar,
// kasalar, ekip, sıramatik, şube ligi, alacak yaşlandırması ve aşı paketleri. Sunucudan gelen metinler yalnız textContent ile yazılır;
// tutarlar kuruştur. Sayfa görünürken 2 dakikada bir sessizce yenilenir (sunucu 90 sn önbellekten verir).

const SVG = "http://www.w3.org/2000/svg";
const LEAVE = { annual: "Yıllık izin", excuse: "Mazeret izni", sick: "Raporlu (hastalık)", unpaid: "Ücretsiz izin", parental: "Doğum / babalık izni", legal: "Evlilik / vefat izni", admin: "İdari izin", comp: "Fazla mesai karşılığı izin" };
const ALERT = {
  debt90: "90 günü geçen alacak: {amount}", overdueVaccines: "Gecikmiş aşı: {n} hasta", idleStock: "Dönemde hiç satılmayan {n} ürün · stok değeri {amount}",
  loss: "Dönem net zararda: {amount}", noshowToday: "Bugün gelmeyen randevu: {n}", weekDrop: "Son 7 günün cirosu önceki haftaya göre %{n} düştü",
  cashDiff: "{branch}: kasa sayım farkı {amount}", cashUncounted: "{branch}: {n} kasada gün sonu sayımı yapılmadı", leavePending: "Onay bekleyen izin talebi: {n}",
  staffAbsent: "Vardiyasına gelmeyen personel: {n}", staffLate: "Geç kalan personel: {n}", queueLong: "{branch}: en uzun bekleme {n} dakika",
  packsExpiring: "30 gün içinde süresi dolacak aşı paketi: {n}",
};
const PART = { collection: "Tahsilat oranı", margin: "Brüt kâr marjı", growth: "Büyüme (önceki döneme göre)", noshow: "Randevuya gelmeme", debtAge: "90 günü geçen alacak payı", cashDiff: "Kasa sayım farkı", attendance: "Vardiya uyumu" };
const HRST = { in: "İçeride", done: "Çıktı", late: "Geç kaldı", absent: "Gelmedi", missing: "Henüz giriş yok", planned: "Vardiya bekliyor" };
const AGING = ["0–30 gün", "31–60 gün", "61–90 gün", "91–180 gün", "180+ gün"];

export function mountBossBoard(root, { fetch: api, tr, toast, go }) {
  if (!document.querySelector("link[data-boss-css]")) {
    const l = document.createElement("link"); l.rel = "stylesheet"; l.href = "/boss-board.css?v=1"; l.dataset.bossCss = "1"; document.head.appendChild(l);
  }
  const t = (s, v = {}) => String(tr(s)).replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  const sv = (tag, attrs = {}) => { const n = document.createElementNS(SVG, tag); for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v); return n; };
  const btn = (text, cls = "", on) => { const b = el("button", "bb-btn " + cls, text); b.type = "button"; if (on) b.onclick = on; return b; };
  const store = { get(k, d) { try { return JSON.parse(localStorage.getItem("vz-bb-" + k)) ?? d; } catch { return d; } }, set(k, v) { try { localStorage.setItem("vz-bb-" + k, JSON.stringify(v)); } catch {} } };
  const lang = () => document.documentElement.lang || "tr-TR";
  const nf = new Intl.NumberFormat(lang(), { maximumFractionDigits: 0 });
  const tl = k => nf.format(Math.round((k || 0) / 100) || 0) + " ₺";
  const tlShort = k => { const v = (k || 0) / 100; try { return new Intl.NumberFormat(lang(), { notation: "compact", maximumFractionDigits: 1 }).format(v) + " ₺"; } catch { return nf.format(v) + " ₺"; } };
  const pct = (a, b) => (b > 0 ? Math.round((a - b) * 1000 / b) / 10 : null);
  const dateTxt = d => { try { return new Date(d + "T12:00:00").toLocaleDateString(lang(), { weekday: "long", day: "numeric", month: "long", year: "numeric" }); } catch { return d; } };
  const dShort = d => { try { return new Date(d + "T12:00:00").toLocaleDateString(lang(), { day: "numeric", month: "short" }); } catch { return d; } };
  const dDay = d => { try { return new Date(d + "T12:00:00").toLocaleDateString(lang(), { weekday: "short" }); } catch { return ""; } };
  const hhmm = sec => { try { return new Date(sec * 1000).toLocaleTimeString(lang(), { hour: "2-digit", minute: "2-digit" }); } catch { return ""; } };
  const monthTxt = m => { try { return new Date(m + "-15T12:00:00").toLocaleDateString(lang(), { month: "long", year: "numeric" }); } catch { return m; } };

  let data = null, busy = false, pickBranch = store.get("branch", null), timer = 0, tip = null;

  const load = async (fresh = false, quiet = false) => {
    if (busy) return; busy = true;
    const qs = new URLSearchParams({ branch: pickBranch ?? "" }); if (fresh) qs.set("fresh", "1");
    try {
      const r = await api("/api/boss?" + qs);
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw Object.assign(new Error(j.error || t("Sayfa yüklenemedi.")), { status: r.status });
      data = j; render();
    } catch (e) {
      if (pickBranch && e.status === 404) { pickBranch = null; store.set("branch", null); busy = false; return load(fresh, quiet); }
      if (!quiet || !data) root.replaceChildren(el("p", "bb-error", t(e.message)));
    } finally { busy = false; }
  };
  const send = async (action, body) => {
    const r = await api("/api/boss/" + action, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.error || t("İşlem tamamlanamadı."));
    return j;
  };
  const schedule = () => {
    clearInterval(timer);
    timer = setInterval(() => { if (!root.isConnected) { clearInterval(timer); return; } if (document.visibilityState === "visible") load(false, true); }, 120000);
  };

  // ------------------------------------------------------------------ yardımcı bileşenler
  const card = (title, sub, cls = "") => {
    const c = el("section", "bb-card " + cls);
    const h = el("header", "bb-card-h"); const tx = el("div"); tx.appendChild(el("h2", "", title)); if (sub) tx.appendChild(el("small", "", sub));
    h.appendChild(tx); c.appendChild(h); return c;
  };
  const delta = (cur, prev, label, invert = false) => {
    const p = pct(cur, prev); const s = el("span", "bb-delta");
    if (p === null) { s.textContent = label ? t(label) + ": —" : "—"; s.classList.add("is-flat"); return s; }
    const up = p >= 0; s.classList.add((up !== invert) ? "is-up" : "is-down");
    s.textContent = (up ? "▲ " : "▼ ") + "%" + nf.format(Math.abs(p)) + (label ? " " + t(label) : ""); return s;
  };
  const link = (text, href) => { const a = el("a", "bb-link", text); a.href = "#" + href; a.onclick = e => { e.preventDefault(); go(href); }; return a; };
  const empty = text => el("p", "bb-empty", text);
  const table = (heads, rows, numeric = []) => {
    const w = el("div", "bb-tbl"); const tb = el("table"); const th = el("thead"); const hr = el("tr");
    heads.forEach((h, i) => { const c = el("th", numeric.includes(i) ? "r" : "", h); c.scope = "col"; hr.appendChild(c); });
    th.appendChild(hr); tb.appendChild(th); const body = el("tbody");
    for (const r of rows) { const tr2 = el("tr"); r.forEach((v, i) => { const c = el("td", numeric.includes(i) ? "r" : ""); if (v instanceof Node) c.appendChild(v); else c.textContent = v ?? "—"; tr2.appendChild(c); }); body.appendChild(tr2); }
    tb.appendChild(body); w.appendChild(tb); return w;
  };
  const meter = (value, max, cls = "") => { const m = el("span", "bb-meter " + cls); const f = el("i"); f.style.width = Math.max(0, Math.min(100, max > 0 ? value * 100 / max : 0)) + "%"; m.appendChild(f); return m; };
  const showTip = (e, lines) => {
    if (!tip) { tip = el("div", "bb-tip"); tip.setAttribute("role", "tooltip"); document.body.appendChild(tip); }
    tip.replaceChildren(...lines.map((l, i) => el(i ? "span" : "b", "", l)));
    tip.hidden = false;
    const x = Math.min(window.innerWidth - tip.offsetWidth - 8, e.clientX + 12), y = Math.max(8, e.clientY - tip.offsetHeight - 12);
    tip.style.left = Math.max(8, x) + "px"; tip.style.top = y + "px";
  };
  const hideTip = () => { if (tip) tip.hidden = true; };

  // ------------------------------------------------------------------ bölümler
  function hero() {
    const h = el("section", "bb-hero");
    const tx = el("div", "bb-hero-text");
    tx.appendChild(el("span", "bb-eyebrow", data.branchName ? data.branchName : (data.role === "dealer" ? t("Tüm şubeler") : "")));
    tx.appendChild(el("h1", "", t("Patron ekranı")));
    tx.appendChild(el("p", "", dateTxt(data.today)));
    const ctl = el("div", "bb-hero-ctl");
    if (data.role === "dealer" && data.branches.length > 0) {
      const s = el("select"); s.setAttribute("aria-label", t("Şube"));
      for (const [v, l] of [["", t("Tüm şubeler")], ...data.branches.map(b => [b.id, b.name])]) { const o = el("option", "", l); o.value = v; s.appendChild(o); }
      s.value = data.branch || ""; if (s.selectedIndex < 0) s.selectedIndex = 0;
      s.onchange = () => { pickBranch = s.value; store.set("branch", pickBranch); load(); };
      ctl.appendChild(s);
    }
    const rf = btn(t("Yenile"), "bb-on-hero", async () => { rf.disabled = true; await load(true); });
    ctl.appendChild(rf);
    ctl.appendChild(el("small", "bb-stamp", t("Güncellendi: {time}", { time: hhmm(data.generatedAt) })));
    tx.appendChild(ctl);
    h.appendChild(tx);
    h.appendChild(ring());
    return h;
  }
  function ring() {
    const sc = data.score?.value;
    const w = el("div", "bb-ring"); w.setAttribute("role", "img");
    const label = sc == null ? t("Veri yok") : sc >= 80 ? t("Çok iyi") : sc >= 60 ? t("İyi") : sc >= 40 ? t("Dikkat") : t("Riskli");
    w.setAttribute("aria-label", t("Klinik sağlık puanı") + ": " + (sc ?? "—") + " · " + label);
    w.dataset.tone = sc == null ? "none" : sc >= 80 ? "ok" : sc >= 60 ? "good" : sc >= 40 ? "warn" : "bad";
    const g = sv("svg", { viewBox: "0 0 120 120", "aria-hidden": "true" });
    g.appendChild(sv("circle", { cx: 60, cy: 60, r: 52, class: "bg", pathLength: 100 }));
    const fg = sv("circle", { cx: 60, cy: 60, r: 52, class: "fg", pathLength: 100 }); fg.style.strokeDasharray = `${sc ?? 0} 100`; g.appendChild(fg);
    w.appendChild(g);
    const tx = el("div"); tx.appendChild(el("b", "", sc == null ? "—" : String(sc))); tx.appendChild(el("span", "", t("Sağlık puanı"))); tx.appendChild(el("small", "", label));
    w.appendChild(tx); return w;
  }
  function briefing() {
    const f = data.finance, lines = [];
    if (f) {
      lines.push(t("Bugünkü ciro {a}; dün gün toplamı {b}, geçen hafta aynı gün {c}.", { a: tl(f.today.revenue), b: tl(f.yesterday.revenue), c: tl(f.lastWeek.revenue) }));
      const tg = data.target;
      if (tg?.amount > 0) lines.push(t("{m} hedefinin %{p} kadarı tamamlandı; bu hızla ay sonu tahmini {f} (hedefin %{q}).", { m: monthTxt(tg.month), p: nf.format(tg.progress), f: tl(f.mtd.forecast), q: nf.format(tg.forecastPct) }));
      else lines.push(t("Bu ay {a} ciro yapıldı; bu hızla ay sonu tahmini {f}.", { a: tl(f.mtd.revenue), f: tl(f.mtd.forecast) }));
      const ap = f.today.appointments || {};
      if (ap.total) lines.push(t("Bugün {n} randevunun {d} tanesi tamamlandı, {x} tanesine gelinmedi.", { n: ap.total, d: ap.done, x: ap.noshow }));
    }
    const h = data.hr;
    if (h && h.members) lines.push(t("Ekipte bugün {n} kişi vardiyada, {l} kişi izinde; {i} kişi şu an içeride.", { n: h.onShift.length, l: h.onLeave.length, i: h.clockedIn }));
    const q = data.queue;
    if (q && q.rows.length) { const w = q.rows.reduce((a, r) => a + r.waiting, 0); lines.push(t("Bekleme salonunda şu an {n} kişi sırada.", { n: w })); }
    if (!lines.length) return null;
    const c = el("section", "bb-brief"); c.appendChild(el("span", "bb-eyebrow", t("Günün brifingi")));
    const ul = el("ul"); for (const l of lines) ul.appendChild(el("li", "", l)); c.appendChild(ul); return c;
  }
  function tiles() {
    const f = data.finance; if (!f) return null;
    const w = el("section", "bb-tiles"); w.setAttribute("aria-label", t("Bugün"));
    const tile = (label, value, extra, tone) => {
      const d = el("div", "bb-tile" + (tone ? " t-" + tone : "")); d.appendChild(el("span", "", label)); d.appendChild(el("b", "", value));
      for (const x of extra) if (x) d.appendChild(x); w.appendChild(d);
    };
    tile(t("Bugünkü ciro"), tl(f.today.revenue), [delta(f.today.revenue, f.yesterday.revenue, "düne göre"), delta(f.today.revenue, f.lastWeek.revenue, "geçen hafta aynı güne göre")], "a");
    tile(t("Bugün tahsilat"), tl(f.today.collected), [el("small", "", t("{n} satış", { n: f.today.count }))], "b");
    const ap = f.today.appointments || { total: 0, done: 0, noshow: 0 };
    tile(t("Randevular"), `${ap.done}/${ap.total}`, [el("small", "", t("Tamamlanan / toplam")), ap.noshow ? el("small", "bb-warn", t("{n} gelmedi", { n: ap.noshow })) : null], "c");
    tile(t("Muayene"), nf.format(f.today.exams), [el("small", "", t("{n} müşteri · {m} yeni", { n: f.today.customers, m: f.today.newCustomers }))], "d");
    tile(t("Ortalama sepet"), tl(f.today.avgTicket), [el("small", "", t("Bugün"))], "e");
    tile(t("Son 7 gün"), tl(f.week.revenue), [delta(f.week.revenue, f.week.prev, "önceki 7 güne göre")], "f");
    return w;
  }
  function month() {
    const f = data.finance; if (!f) return null;
    const tg = data.target || {}, m = f.mtd;
    const c = card(t("Bu ay"), monthTxt(tg.month || data.today.slice(0, 7)) + " · " + t("{d}/{n}. gün", { d: m.days, n: m.monthDays }), "bb-month");
    const grid = el("div", "bb-kv");
    const kv = (k, v, cls) => { const d = el("div", cls || ""); d.appendChild(el("span", "", k)); d.appendChild(el("b", "", v)); grid.appendChild(d); };
    kv(t("Ciro"), tl(m.revenue)); kv(t("Tahsilat"), tl(m.collected)); kv(t("Brüt kâr"), tl(m.profit)); kv(t("Giderler"), tl(m.expenses));
    kv(t("Ay sonu tahmini"), tl(m.forecast), "is-strong");
    c.appendChild(grid);
    const bar = el("div", "bb-goal");
    if (tg.amount > 0) {
      const max = Math.max(tg.amount, m.forecast, m.revenue);
      const track = el("div", "bb-goal-track"); track.setAttribute("role", "progressbar"); track.setAttribute("aria-valuemin", "0"); track.setAttribute("aria-valuemax", "100"); track.setAttribute("aria-valuenow", String(Math.min(100, Math.round(tg.progress))));
      track.setAttribute("aria-label", t("Hedefe ilerleme"));
      const done = el("i", "done"); done.style.width = Math.min(100, m.revenue * 100 / max) + "%";
      const fc = el("i", "fc"); fc.style.width = Math.min(100, m.forecast * 100 / max) + "%";
      const goal = el("em"); goal.style.left = Math.min(100, tg.amount * 100 / max) + "%"; goal.title = t("Hedef") + ": " + tl(tg.amount);
      track.appendChild(fc); track.appendChild(done); track.appendChild(goal); bar.appendChild(track);
      const leg = el("div", "bb-goal-leg");
      leg.appendChild(el("span", "k-done", t("Gerçekleşen %{p}", { p: nf.format(tg.progress) })));
      leg.appendChild(el("span", "k-fc", t("Tahmin %{p}", { p: nf.format(tg.forecastPct) })));
      leg.appendChild(el("span", "k-goal", t("Hedef {a}", { a: tl(tg.amount) })));
      bar.appendChild(leg);
      if (tg.perDay > 0) bar.appendChild(el("p", "bb-note", t("Hedefe ulaşmak için kalan günlerde günde ortalama {a} ciro gerekiyor.", { a: tl(tg.perDay) })));
      else bar.appendChild(el("p", "bb-note is-ok", t("Ay hedefine ulaşıldı. Tebrikler!")));
    } else bar.appendChild(el("p", "bb-note", t("Bu ay için ciro hedefi belirlenmedi. Hedef girerseniz ilerleme ve günlük gereken ciro burada görünür.")));
    c.appendChild(bar);
    if (data.canTarget) {
      const form = el("form", "bb-target");
      const lab = el("label"); lab.appendChild(el("span", "", t("Aylık ciro hedefi (₺)")));
      const inp = el("input"); inp.type = "number"; inp.min = "0"; inp.step = "100"; inp.inputMode = "numeric"; inp.value = tg.amount ? String(Math.round(tg.amount / 100)) : "";
      inp.placeholder = t("Örn. 250000"); lab.appendChild(inp); form.appendChild(lab);
      const ok = el("button", "bb-btn bb-primary", t("Hedefi kaydet")); ok.type = "submit"; form.appendChild(ok);
      const err = el("p", "bb-error"); err.setAttribute("aria-live", "polite"); form.appendChild(err);
      form.onsubmit = async e => {
        e.preventDefault(); ok.disabled = true; err.textContent = "";
        try { await send("target", { branch: data.branch, month: tg.month, amount: inp.value || "0" }); toast(t("Hedef kaydedildi.")); await load(false); }
        catch (x) { err.textContent = x.message; } finally { if (ok.isConnected) ok.disabled = false; }
      };
      c.appendChild(form);
      if (tg.by) c.appendChild(el("small", "bb-muted", t("Son değişiklik: {who}", { who: tg.by })));
    }
    return c;
  }
  function trend() {
    const f = data.finance; if (!f) return null;
    const c = card(t("Son 14 gün"), t("Günlük ciro ve tahsilat"), "bb-trend");
    const rows = f.trend, W = 700, H = 220, P = { l: 56, r: 10, t: 12, b: 34 };
    const max = Math.max(1, ...rows.map(r => Math.max(r.revenue, r.collected)));
    const nice = (() => { const e = Math.pow(10, Math.floor(Math.log10(max))); const m = max / e; return (m <= 1 ? 1 : m <= 2 ? 2 : m <= 5 ? 5 : 10) * e; })();
    const iw = W - P.l - P.r, ih = H - P.t - P.b, bw = iw / rows.length;
    const y = v => P.t + ih - v / nice * ih;
    const g = sv("svg", { viewBox: `0 0 ${W} ${H}`, class: "bb-chart", role: "img", "aria-label": t("Son 14 günün günlük cirosu ve tahsilatı") });
    for (let i = 0; i <= 4; i++) {
      const v = nice * i / 4; const yy = y(v);
      g.appendChild(sv("line", { x1: P.l, x2: W - P.r, y1: yy, y2: yy, class: "grid" }));
      const lb = sv("text", { x: P.l - 8, y: yy + 4, class: "ax", "text-anchor": "end" }); lb.textContent = tlShort(v).replace(" ₺", ""); g.appendChild(lb);
    }
    rows.forEach((r, i) => {
      const x = P.l + i * bw + bw * 0.18, w = bw * 0.64, top = y(r.revenue);
      const h = Math.max(0, P.t + ih - top);
      const b = sv("rect", { x, y: top, width: w, height: h, rx: Math.min(4, w / 2), class: "bar" + (i === rows.length - 1 ? " is-today" : "") });
      g.appendChild(b);
      if (i % 2 === (rows.length - 1) % 2) { const lb = sv("text", { x: x + w / 2, y: H - 12, class: "ax", "text-anchor": "middle" }); lb.textContent = dShort(r.date); g.appendChild(lb); }
      const hit = sv("rect", { x: P.l + i * bw, y: P.t, width: bw, height: ih, class: "hit", tabindex: "0" });
      const lines = [dDay(r.date) + " · " + dShort(r.date), t("Ciro") + ": " + tl(r.revenue), t("Tahsilat") + ": " + tl(r.collected), t("Satış") + ": " + r.count];
      hit.setAttribute("aria-label", lines.join(" · "));
      hit.addEventListener("pointermove", e => showTip(e, lines)); hit.addEventListener("pointerleave", hideTip);
      hit.addEventListener("focus", () => { const bx = hit.getBoundingClientRect(); showTip({ clientX: bx.left + bx.width / 2, clientY: bx.top + 30 }, lines); }); hit.addEventListener("blur", hideTip);
      g.appendChild(hit);
    });
    const pts = rows.map((r, i) => `${(P.l + i * bw + bw / 2).toFixed(1)},${y(r.collected).toFixed(1)}`).join(" ");
    g.insertBefore(sv("polyline", { points: pts, class: "line" }), g.querySelector(".hit"));
    rows.forEach((r, i) => g.insertBefore(sv("circle", { cx: (P.l + i * bw + bw / 2).toFixed(1), cy: y(r.collected).toFixed(1), r: 4, class: "dot" }), g.querySelector(".hit")));
    const wrap = el("div", "bb-chart-wrap"); wrap.appendChild(g); c.appendChild(wrap);
    const leg = el("div", "bb-legend"); leg.appendChild(el("span", "k-bar", t("Ciro"))); leg.appendChild(el("span", "k-line", t("Tahsilat"))); c.appendChild(leg);
    return c;
  }
  function alerts() {
    const list = data.alerts || [];
    const c = card(t("Dikkat gerektirenler"), list.length ? t("{n} uyarı", { n: list.length }) : "", "bb-alerts");
    if (!list.length) { c.appendChild(empty(t("Şu an dikkat gerektiren bir durum yok."))); return c; }
    const ol = el("ol", "bb-alist");
    for (const a of list) {
      const li = el("li", "tone-" + a.tone);
      const txt = t(ALERT[a.key] || a.key, { n: a.n != null ? nf.format(a.n) : "", amount: a.amount != null ? tl(Math.abs(a.amount)) : "", branch: a.branch || "" });
      li.appendChild(el("span", "bb-adot")); li.appendChild(el("span", "bb-atxt", txt));
      if (a.href) li.appendChild(link(t("Aç") + " →", a.href));
      ol.appendChild(li);
    }
    c.appendChild(ol); return c;
  }
  function score() {
    const parts = data.score?.parts || [];
    const c = card(t("Sağlık puanı nasıl hesaplandı?"), t("Son {n} günün verisiyle", { n: data.finance?.window?.days ?? 30 }), "bb-score");
    if (!parts.length) { c.appendChild(empty(t("Puan için yeterli veri yok."))); return c; }
    const ul = el("ul", "bb-parts");
    for (const p of parts) {
      const li = el("li"); const top = el("div");
      top.appendChild(el("span", "", t(PART[p.key] || p.key)));
      const val = p.key === "cashDiff" ? tl(p.value) : p.key === "attendance" ? t("{n} sorun", { n: p.value }) : "%" + nf.format(p.value);
      top.appendChild(el("b", "", val)); li.appendChild(top);
      li.appendChild(meter(p.score, 100, p.score >= 70 ? "ok" : p.score >= 40 ? "warn" : "bad"));
      ul.appendChild(li);
    }
    c.appendChild(ul); return c;
  }
  function cash() {
    const cs = data.cash; if (!cs) return null;
    const c = card(t("Kasalar"), t("Toplam bakiye {a}", { a: tl(cs.total) }), "bb-cash");
    if (!cs.rows.length || !cs.rows.some(r => r.boxes)) { c.appendChild(empty(t("Henüz kasa tanımlanmadı."))); c.appendChild(link(t("Kasaları aç") + " →", "kasalar")); return c; }
    c.appendChild(table([t("Şube"), t("Nakit"), t("Toplam"), t("Sayım"), t("Fark")], cs.rows.map(r => {
      const cnt = el("span", "bb-chip " + (r.counted >= r.boxes && r.boxes ? "ok" : "warn"), `${r.counted}/${r.boxes}`);
      const diff = el("span", r.diff ? "bb-bad" : "", r.diff ? tl(r.diff) : "—");
      return [r.name, tl(r.cash), tl(r.total), cnt, diff];
    }), [1, 2, 3, 4]));
    c.appendChild(link(t("Kasalar ve gün sonu") + " →", "kasalar"));
    return c;
  }
  function team() {
    const h = data.hr; if (!h) return null;
    const c = card(t("Ekip bugün"), t("{n} vardiyada · {l} izinde · {i} içeride", { n: h.onShift.length, l: h.onLeave.length, i: h.clockedIn }), "bb-team");
    if (h.pending) { const p = el("p", "bb-pill-row"); p.appendChild(el("span", "bb-chip info", t("Onay bekleyen izin: {n}", { n: h.pending }))); c.appendChild(p); }
    if (!h.onShift.length && !h.onLeave.length) c.appendChild(empty(h.members ? t("Bugün için vardiya planı yok.") : t("Ekipte etkin personel yok.")));
    if (h.onShift.length) {
      const ul = el("ul", "bb-people");
      for (const s of h.onShift) {
        const li = el("li"); const who = el("div"); who.appendChild(el("b", "", s.name));
        who.appendChild(el("small", "", `${s.starts}–${s.ends}${s.branch && data.branch === "" ? " · " + s.branch : ""}`));
        li.appendChild(who); li.appendChild(el("span", "bb-chip " + ({ in: "ok", done: "mute", late: "warn", absent: "bad", missing: "bad", planned: "info" }[s.status] || "info"), t(HRST[s.status] || s.status)));
        ul.appendChild(li);
      }
      c.appendChild(ul);
    }
    if (h.onLeave.length) {
      c.appendChild(el("h3", "bb-sub", t("İzinde")));
      const ul = el("ul", "bb-people");
      for (const s of h.onLeave) { const li = el("li"); const who = el("div"); who.appendChild(el("b", "", s.name)); who.appendChild(el("small", "", t(LEAVE[s.type] || LEAVE.admin) + " · " + t("{d} tarihine kadar", { d: dShort(s.until) }))); li.appendChild(who); ul.appendChild(li); }
      c.appendChild(ul);
    }
    c.appendChild(link(t("İzin, vardiya ve mesai") + " →", "insan-kaynaklari"));
    return c;
  }
  function queue() {
    const q = data.queue; if (!q) return null;
    const c = card(t("Bekleme salonu"), t("Bugünkü sıra"), "bb-queue");
    if (!q.rows.length) { c.appendChild(empty(t("Bugün sıra numarası alınmadı."))); return c; }
    c.appendChild(table([t("Şube"), t("Sırada"), t("Hizmette"), t("Tamamlanan"), t("Ort. bekleme")], q.rows.map(r => [r.name, nf.format(r.waiting), nf.format(r.active), nf.format(r.done),
      r.avgWait == null ? "—" : t("{n} dk", { n: r.avgWait })]), [1, 2, 3, 4]));
    c.appendChild(link(t("Sıramatik") + " →", "siramatik"));
    return c;
  }
  function league() {
    const rows = data.finance?.branchLeague || []; if (rows.length < 2) return null;
    const c = card(t("Şube ligi"), t("Son {n} gün", { n: data.finance.window.days }), "bb-league");
    const max = Math.max(1, ...rows.map(r => r.revenue));
    c.appendChild(table([t("Şube"), t("Ciro"), t("Net kâr"), t("Satış"), t("Randevu")], rows.map((r, i) => {
      const n = el("div", "bb-rank"); n.appendChild(el("span", "bb-no", String(i + 1))); n.appendChild(el("span", "", r.name)); n.appendChild(meter(r.revenue, max));
      return [n, tl(r.revenue), tl(r.netProfit), nf.format(r.count), `${nf.format(r.apptDone)}/${nf.format(r.appointments)}`];
    }), [1, 2, 3, 4]));
    return c;
  }
  function tops() {
    const f = data.finance; if (!f) return null;
    const w = el("div", "bb-grid3");
    const list = (title, rows, val, sub) => {
      const c = card(title, t("Son {n} gün", { n: f.window.days }));
      if (!rows.length) { c.appendChild(empty(t("Bu dönemde kayıt yok."))); return c; }
      const max = Math.max(1, ...rows.map(val)); const ol = el("ol", "bb-top");
      for (const r of rows) { const li = el("li"); const top = el("div"); top.appendChild(el("span", "", r.name || "—")); top.appendChild(el("b", "", tl(val(r)))); li.appendChild(top); li.appendChild(meter(val(r), max)); if (sub) li.appendChild(el("small", "", sub(r))); ol.appendChild(li); }
      c.appendChild(ol); return c;
    };
    w.appendChild(list(t("En çok satan ekip"), f.staff, r => r.revenue, r => t("{n} satış", { n: r.count })));
    w.appendChild(list(t("En çok kazandıran hizmetler"), f.services, r => r.revenue, r => t("{n} kez", { n: nf.format(r.count) })));
    w.appendChild(list(t("En kârlı ürünler"), f.products, r => r.profit, r => t("Ciro {a}", { a: tl(r.revenue) })));
    return w;
  }
  function money() {
    const f = data.finance; if (!f) return null;
    const w = el("div", "bb-grid2");
    const d = card(t("Alacaklar"), t("{n} müşteri · toplam {a}", { n: nf.format(f.debt.count), a: tl(f.debt.total) }), "bb-debt");
    if (!f.debt.total) d.appendChild(empty(t("Açık alacak yok.")));
    else {
      const stack = el("div", "bb-stack"); stack.setAttribute("role", "img");
      stack.setAttribute("aria-label", f.debt.aging.map((v, i) => t(AGING[i]) + ": " + tl(v)).join(" · "));
      f.debt.aging.forEach((v, i) => { if (!v) return; const s = el("i", "a" + i); s.style.flexGrow = String(v); s.title = t(AGING[i]) + ": " + tl(v); stack.appendChild(s); });
      d.appendChild(stack);
      const leg = el("div", "bb-legend"); f.debt.aging.forEach((v, i) => leg.appendChild(el("span", "k-a" + i, t(AGING[i]) + " · " + tl(v)))); d.appendChild(leg);
      if (f.debt.top.length) d.appendChild(table([t("Müşteri"), t("Borç")], f.debt.top.map(r => [r.name, tl(r.debt)]), [1]));
      d.appendChild(link(t("Müşteri bakiyeleri") + " →", "reports/customerBalance"));
    }
    w.appendChild(d);
    const m = card(t("Bugünkü ödeme yöntemleri"), t("Tahsilat {a}", { a: tl(f.today.cashIn) }), "bb-methods");
    const ms = f.methodsToday.filter(x => x.amount > 0);
    if (!ms.length) m.appendChild(empty(t("Bugün henüz tahsilat yok.")));
    else { const total = ms.reduce((a, x) => a + x.amount, 0); const ol = el("ol", "bb-top"); for (const x of ms) { const li = el("li"); const top = el("div"); top.appendChild(el("span", "", t(x.name))); top.appendChild(el("b", "", tl(x.amount) + " · %" + nf.format(Math.round(x.amount * 100 / total)))); li.appendChild(top); li.appendChild(meter(x.amount, total)); ol.appendChild(li); } m.appendChild(ol); }
    const p = data.packs;
    if (p) {
      m.appendChild(el("h3", "bb-sub", t("Aşı paketleri")));
      const kv = el("div", "bb-kv small");
      for (const [k, v] of [[t("Etkin paket"), nf.format(p.active)], [t("Bu ay satılan"), `${nf.format(p.monthCount)} · ${tl(p.monthSales)}`], [t("Bu ay uygulanan doz"), nf.format(p.monthDoses)], [t("Kullanılmamış doz değeri"), tl(p.deferred)]]) { const d2 = el("div"); d2.appendChild(el("span", "", k)); d2.appendChild(el("b", "", v)); kv.appendChild(d2); }
      m.appendChild(kv);
    }
    w.appendChild(m);
    return w;
  }
  function period() {
    const f = data.finance; if (!f) return null;
    const c = card(t("Son {n} gün ve önceki dönem", { n: f.window.days }), `${dShort(f.window.from)} – ${dShort(f.window.to)} · ${t("önceki")}: ${dShort(f.window.prevFrom)} – ${dShort(f.window.prevTo)}`, "bb-period");
    const k = f.kpi, p = f.previous || {};
    const grid = el("div", "bb-cmp");
    const row = (label, a, b, fmt, invert) => { const d = el("div"); d.appendChild(el("span", "", label)); d.appendChild(el("b", "", fmt(a))); d.appendChild(el("small", "", t("önceki") + ": " + fmt(b))); d.appendChild(delta(a, b, "", invert)); grid.appendChild(d); };
    row(t("Ciro"), k.revenue, p.revenue, tl); row(t("Net kâr"), k.netProfit, p.netProfit, tl); row(t("Giderler"), k.expenses, p.expenses, tl, true);
    row(t("Satış adedi"), k.count, p.count, v => nf.format(v || 0)); row(t("Müşteri"), k.customers, p.customers, v => nf.format(v || 0)); row(t("Ortalama sepet"), k.avgTicket, p.avgTicket, tl);
    c.appendChild(grid);
    c.appendChild(link(t("İşletme Analizi") + " →", "isletme-analizi"));
    return c;
  }

  function render() {
    hideTip();
    const page = el("div", "bb-page");
    page.appendChild(hero());
    const br = briefing(); if (br) page.appendChild(br);
    const tl1 = tiles(); if (tl1) page.appendChild(tl1);
    if (!data.finance && !data.cash && !data.hr && !data.queue && !data.packs) page.appendChild(el("p", "bb-note", t("Bu ekranda gösterilecek bölümler için yetkiniz yok. Raporlar ve \"Ciro ve satış toplamları\" yetkisi gerekir.")));
    const a = el("div", "bb-grid2 bb-top-row");
    for (const x of [month(), trend()]) if (x) a.appendChild(x);
    if (a.childElementCount) page.appendChild(a);
    const b = el("div", "bb-grid2");
    b.appendChild(alerts()); if (data.score?.parts?.length) b.appendChild(score());
    page.appendChild(b);
    const ops = el("div", "bb-grid3");
    for (const x of [cash(), team(), queue()]) if (x) ops.appendChild(x);
    if (ops.childElementCount) page.appendChild(ops);
    for (const x of [league(), tops(), money(), period()]) if (x) page.appendChild(x);
    page.appendChild(el("p", "bb-foot", t("Veriler en çok 90 saniye gecikmeli olabilir. Ayrıntılı inceleme için İşletme Analizi'ni kullanın.")));
    root.replaceChildren(page);
    schedule();
  }

  root.replaceChildren(el("p", "bb-loading", t("Patron ekranı hazırlanıyor…")));
  load();
}
