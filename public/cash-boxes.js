// Kasalar ve gün sonu (klinik ekibi): çoklu kasa, bakiye, kasalar arası aktarım, para giriş/çıkışı, gün sonu sayımı ve Z raporu.
// Sunucudan gelen tüm metinler textContent ile yazılır. Tutarlar sunucuda kuruş cinsinden tutulur; bakiye sunucuda hesaplanır.

const rid = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, "0")).join("");
const KIND = { cash: "Nakit çekmecesi", pos: "POS / kart", bank: "Banka hesabı", other: "Diğer kasa" };
const SOURCE = { sales: "Satış tahsilatı", collections: "Ek tahsilat", payments: "Tedarikçi ödemesi" };

export function mountCashBoxes(root, { fetch: api, tr, toast, branch }) {
  if (!document.querySelector("link[data-cb-css]")) {
    const l = document.createElement("link"); l.rel = "stylesheet"; l.href = "/cash-boxes.css?v=2"; l.dataset.cbCss = "1"; document.head.append(l);
  }
  const t = (s, v = {}) => String(tr(s)).replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  const btn = (text, cls = "", on) => { const b = el("button", "cb-btn " + cls, text); b.type = "button"; if (on) b.onclick = on; return b; };
  const field = (label, input, cls = "") => { const w = el("label", "cb-field " + cls); w.append(el("span", "", label), input); return w; };
  const inp = (type = "text", value = "", extra = {}) => { const i = el("input"); i.type = type; i.value = value; Object.assign(i, extra); return i; };
  const sel = (opts, value) => { const s = el("select"); for (const [v, l] of opts) { const o = el("option", "", l); o.value = v; s.append(o); } s.value = value; return s; };
  const store = { get(k, d) { try { return JSON.parse(localStorage.getItem("vz-cb-" + k)) ?? d; } catch { return d; } }, set(k, v) { try { localStorage.setItem("vz-cb-" + k, JSON.stringify(v)); } catch {} } };
  const lang = () => document.documentElement.lang || "tr-TR";
  const fmt = new Intl.NumberFormat(lang(), { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const tl = k => fmt.format((k || 0) / 100) + " ₺";
  const NUM_HEAD = new Set(["Toplam bakiye", "Nakit", "Sayım farkı", "Giriş", "Çıkış", "Net", "Gün başı", "Gün sonu (beklenen)", "Sayılan", "Fark", "Tutar", "Beklenen"]);
  const signed = k => (k > 0 ? "+" : k < 0 ? "−" : "") + fmt.format(Math.abs(k || 0) / 100) + " ₺";
  // Sunucudaki CashBoxes::money ile birebir aynı: virgül varsa "1.250,50", yoksa "1250.50"; "2.400" binlik ayraçtır.
  const kurus = v => { let x = String(v ?? "").replace(/[\s₺]|TL/g, ""); if (!x) return 0; if (x.includes(",")) x = x.replace(/\./g, "").replace(",", "."); else if (/^\d{1,3}(\.\d{3})+$/.test(x)) x = x.replace(/\./g, ""); const f = Number(x); return Number.isFinite(f) && f >= 0 ? Math.round(f * 100) : 0; };
  const tsTime = sec => { try { return sec ? new Date(sec * 1000).toLocaleTimeString(lang(), { hour: "2-digit", minute: "2-digit" }) : "—"; } catch { return ""; } };
  const tsFull = sec => { try { return new Date(sec * 1000).toLocaleString(lang(), { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }); } catch { return ""; } };
  const dateTxt = d => { try { return new Date(d + "T12:00:00").toLocaleDateString(lang(), { day: "numeric", month: "long", year: "numeric", weekday: "long" }); } catch { return d; } };
  const shortDate = d => { try { return new Date(d + "T12:00:00").toLocaleDateString(lang(), { day: "numeric", month: "short", year: "numeric" }); } catch { return d; } };
  const denomTxt = k => k >= 100 ? fmt.format(k / 100).replace(/[.,]00$/, "") + " ₺" : t("{n} kuruş", { n: k });
  const addDays = (d, n) => { const x = new Date(d + "T12:00:00Z"); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); };

  let pickBranch = store.get("branch", null);
  const curBranch = () => pickBranch ?? (branch() || "");
  let data = null, tab = store.get("tab", "summary"), day = "", busy = false, panel = null, boxFilter = "", countBox = "", editBox = null, armed = "";

  const send = async (action, body = {}) => {
    if (busy) return null; busy = true;
    try {
      const r = await api("/api/cash-boxes/" + action, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ branch: data?.branch || curBranch(), ...body }) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) { const e = new Error(j.error || t("İşlem tamamlanamadı.")); e.status = r.status; throw e; }
      return j;
    } finally { busy = false; }
  };
  const load = async () => {
    const qs = new URLSearchParams({ branch: curBranch() });
    if (day) qs.set("day", day);
    try {
      const r = await api("/api/cash-boxes?" + qs);
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw Object.assign(new Error(j.error || t("Sayfa yüklenemedi.")), { status: r.status });
      data = j; if (!day) day = j.day || j.today; render();
    } catch (e) {
      if (pickBranch !== null && e.status && e.status !== 401) { pickBranch = null; store.set("branch", null); return load(); }
      root.replaceChildren(el("p", "cb-error", t(e.message)));
    }
  };
  const run = async (b, action, body, done) => {
    const err = b?.closest("form, .cb-card, .cb-empty, .cb-rev")?.querySelector(".cb-error");
    if (err) err.textContent = "";
    if (b) b.disabled = true;
    try { const j = await send(action, body); if (j) { done?.(j); await load(); } }
    catch (e) { if (err) err.textContent = e.message; else toast(e.message); }
    finally { if (b && b.isConnected) b.disabled = false; }
  };
  const boxName = id => data.boxes?.find(b => b.id === id)?.name || data.inactive?.find(b => b.id === id)?.name || t("Silinmiş kasa");
  const badge = (text, kind) => el("span", "cb-badge cb-" + kind, text);

  // ------------------------------------------------------------------ çerçeve
  function render() {
    const page = el("div", "cb-page");
    const hero = el("section", "cb-hero");
    const txt = el("div", "cb-hero-text");
    txt.append(el("h1", "", t("Kasalar ve gün sonu")), el("p", "", t("Nakit çekmecesi, POS ve banka hesaplarını ayrı kasalarda izleyin. Tahsilat ve giderler ödeme yöntemine göre ilgili kasaya kendiliğinden akar; gün sonunda sayın, farkı kayda geçirin.")));
    const ctl = el("div", "cb-hero-ctl");
    if (data.branches.length > 1 || data.role === "dealer") {
      const opts = data.role === "dealer" ? [["", t("Tüm şubeler")], ...data.branches.map(b => [b.id, b.name])] : data.branches.map(b => [b.id, b.name]);
      const s = sel(opts, data.branch);
      s.setAttribute("aria-label", t("Şube"));
      s.onchange = () => { pickBranch = s.value; store.set("branch", s.value); panel = null; load(); };
      ctl.append(field(t("Şube"), s, "cb-on-hero"));
    }
    if (data.branch) {
      const d = inp("date", day, { max: data.today });
      d.onchange = () => { if (/^\d{4}-\d{2}-\d{2}$/.test(d.value)) { day = d.value > data.today ? data.today : d.value; panel = null; load(); } };
      const nav = el("div", "cb-day");
      const prev = btn("‹", "cb-icon", () => { day = addDays(day, -1); load(); }); prev.setAttribute("aria-label", t("Önceki gün"));
      const next = btn("›", "cb-icon", () => { day = addDays(day, 1); load(); }); next.setAttribute("aria-label", t("Sonraki gün")); next.disabled = day >= data.today;
      nav.append(prev, d, next);
      if (day !== data.today) nav.append(btn(t("Bugün"), "cb-mini", () => { day = data.today; load(); }));
      ctl.append(field(t("Gün"), nav, "cb-on-hero"));
    }
    txt.append(ctl);
    hero.append(txt);
    if (data.branch) {
      const st = data.stats, stats = el("div", "cb-stats");
      for (const [v, l, cls] of [[tl(st.total), "Toplam bakiye", ""], [tl(st.cash), "Nakit kasalarda", ""], [tl(st.in), "Gün içi giriş", ""], [tl(st.out), "Gün içi çıkış", ""],
        [st.counted + " / " + st.boxes, "Sayılan kasa", ""], [signed(st.diff), "Sayım farkı", st.diff ? "is-diff" : ""]]) {
        const c = el("div", "cb-stat " + cls); c.append(el("b", "", v), el("span", "", t(l))); stats.append(c);
      }
      hero.append(stats);
    }
    page.append(hero);
    if (!data.branch) { page.append(summaryView()); root.replaceChildren(page); return; }
    if (!data.boxes.length) { page.append(emptyView()); root.replaceChildren(page); return; }
    const um = Object.entries(data.unmapped || {});
    if (um.length) {
      const w = el("div", "cb-alert");
      w.append(el("strong", "", t("Kasaya bağlı olmayan ödeme yöntemi")), el("span", "", t("Bu günün şu tahsilat/giderleri hiçbir kasaya akmadı: {list}. Kasalar sekmesinden yöntemi bir kasaya bağlayın.", { list: um.map(([m, v]) => t(m) + " " + signed(v)).join(" · ") })));
      page.append(w);
    }
    const tabs = el("div", "cb-tabs"); tabs.setAttribute("role", "tablist");
    const list = [["summary", "Özet ve Z raporu"], ["ledger", "Hareketler"], ["count", "Gün sonu sayımı"], ["history", "Sayım geçmişi"]];
    if (data.manager) list.push(["boxes", "Kasaları yönet"]);
    if (!list.some(([k]) => k === tab)) tab = "summary";
    for (const [k, l] of list) {
      const b = btn(t(l), "cb-tab" + (tab === k ? " is-on" : ""), () => { tab = k; store.set("tab", k); panel = null; render(); });
      b.setAttribute("role", "tab"); b.setAttribute("aria-selected", tab === k ? "true" : "false"); tabs.append(b);
    }
    page.append(tabs);
    page.append(tab === "ledger" ? ledgerView() : tab === "count" ? countView() : tab === "history" ? historyView() : tab === "boxes" ? boxesView() : summaryDay());
    root.replaceChildren(page);
  }

  // ------------------------------------------------------------------ tüm şubeler (bayi yöneticisi)
  function summaryView() {
    const card = el("section", "cb-card");
    card.append(el("h2", "", t("Şubelerin kasa durumu · {day}", { day: shortDate(data.today) })));
    if (!data.summary.length) { card.append(el("p", "cb-muted", t("Etkin şube bulunamadı."))); return card; }
    const wrap = el("div", "cb-table-wrap"), table = el("table", "cb-table");
    const head = el("tr"); for (const h of ["Şube", "Kasa", "Toplam bakiye", "Nakit", "Bugün sayılan", "Sayım farkı", ""]) head.append(el("th", NUM_HEAD.has(h) ? "cb-num" : "", t(h)));
    table.appendChild(el("thead")).append(head);
    const body = el("tbody");
    for (const r of data.summary) {
      const tr_ = el("tr");
      const open = btn(t("Aç"), "cb-mini", () => { pickBranch = r.branch; store.set("branch", r.branch); load(); });
      tr_.append(el("td", "cb-strong", r.name), el("td", "cb-num", String(r.boxes)), el("td", "cb-num", tl(r.total)), el("td", "cb-num", tl(r.cash)),
        el("td", "", r.boxes ? r.counted + " / " + r.boxes : "—"), el("td", "cb-num " + (r.diff ? "cb-neg" : ""), r.diff ? signed(r.diff) : "—"));
      const a = el("td"); a.append(open); tr_.append(a); body.append(tr_);
    }
    const foot = el("tr", "cb-total"); foot.append(el("td", "", t("Toplam")), el("td"), el("td", "cb-num", tl(data.total)), el("td"), el("td"), el("td"), el("td"));
    body.append(foot); table.append(body); wrap.append(table); card.append(wrap);
    return card;
  }

  function emptyView() {
    const box = el("section", "cb-empty");
    box.append(el("h2", "", t("Bu şubede henüz kasa yok")));
    if (data.manager) {
      box.append(el("p", "cb-muted", t("Önerilen kurulum: Nakit çekmecesi (Nakit), POS (Kart) ve Banka hesabı (Havale). İsterseniz kendiniz de kasa tanımlayabilirsiniz.")));
      const row = el("div", "cb-row");
      const b = btn(t("Önerilen kasaları oluştur"), "cb-primary", () => run(b, "defaults", {}, () => toast(t("Kasalar oluşturuldu."))));
      row.append(b, btn(t("Kendim tanımlayacağım"), "", () => { tab = "boxes"; store.set("tab", "boxes"); editBox = {}; data.boxes = []; renderBoxesOnly(); }));
      box.append(row, el("p", "cb-error"));
    } else box.append(el("p", "cb-muted", t("Kasaları klinik yöneticisi tanımlar.")));
    return box;
  }
  function renderBoxesOnly() {
    const page = el("div", "cb-page"); page.append(boxesView()); root.replaceChildren(page);
  }

  // ------------------------------------------------------------------ özet ve Z raporu
  function summaryDay() {
    const col = el("div", "cb-col");
    if (panel) col.append(panelView());
    const grid = el("div", "cb-grid");
    for (const b of data.boxes) {
      const c = el("article", "cb-box cb-kind-" + b.kind);
      const head = el("header", "cb-box-head");
      const ttl = el("div", ""); ttl.append(el("h3", "", b.name), el("span", "cb-muted", t(KIND[b.kind] || b.kind)));
      const cnt = b.count;
      head.append(ttl, cnt ? (cnt.status === "closed" ? badge(cnt.diff ? t("Sayıldı · fark {d}", { d: signed(cnt.diff) }) : t("Sayıldı · tam"), cnt.diff ? "warn" : "ok") : badge(t("Yeniden açıldı"), "info")) : badge(t("Sayılmadı"), "muted"));
      c.append(head);
      c.append(el("div", "cb-balance", tl(b.balance)));
      const meth = el("div", "cb-methods");
      if (b.methods.length) for (const m of b.methods) meth.append(el("span", "cb-chip-static", t(m)));
      else meth.append(el("span", "cb-muted", t("Ödeme yöntemi bağlı değil · yalnız aktarım ve düzeltme")));
      c.append(meth);
      const dl = el("dl", "cb-facts");
      for (const [l, v, cls] of [["Gün başı", b.dayStart === null ? "—" : tl(b.dayStart), ""], ["Giriş", b.in ? "+" + tl(b.in) : tl(0), b.in ? "cb-pos" : ""], ["Çıkış", b.out ? "−" + tl(b.out) : tl(0), b.out ? "cb-neg" : ""], ["Aktarım / düzeltme", signed(b.moves), b.moves < 0 ? "cb-neg" : b.moves > 0 ? "cb-pos" : ""]]) {
        const d = el("div"); d.append(el("dt", "", t(l)), el("dd", cls, v)); dl.append(d);
      }
      c.append(dl);
      const act = el("div", "cb-row");
      if (data.canWrite && !cnt) act.append(btn(t("Gün sonu say"), "cb-mini cb-primary", () => { countBox = b.id; tab = "count"; store.set("tab", "count"); render(); }));
      act.append(btn(t("Hareketler"), "cb-mini", () => { boxFilter = b.id; tab = "ledger"; store.set("tab", "ledger"); render(); }));
      if (data.manager && day === data.today) {
        if (data.boxes.length > 1) act.append(btn(t("Aktar"), "cb-mini", () => { panel = { type: "transfer", from: b.id }; render(); }));
        act.append(btn(t("Giriş / çıkış"), "cb-mini", () => { panel = { type: "adjust", box: b.id }; render(); }));
      }
      c.append(act);
      grid.append(c);
    }
    col.append(grid);
    // Z raporu: ödeme yöntemine göre gün toplamları ve kasaların gün sonu durumu.
    const z = el("section", "cb-card cb-z");
    const zh = el("div", "cb-bar"); zh.append(el("h2", "", t("Z raporu · {day}", { day: dateTxt(day) })));
    zh.append(btn(t("Yazdır"), "cb-mini cb-noprint", () => { document.body.classList.add("cb-printing"); window.print(); setTimeout(() => document.body.classList.remove("cb-printing"), 500); }));
    z.append(zh, el("p", "cb-muted cb-print-only", (data.branchName || "") + " · " + tsFull(Math.floor(Date.now() / 1000))));
    const wrap = el("div", "cb-table-wrap"), table = el("table", "cb-table");
    const head = el("tr"); for (const h of ["Ödeme yöntemi", "Kasa", "Giriş", "Çıkış", "Net"]) head.append(el("th", NUM_HEAD.has(h) ? "cb-num" : "", t(h)));
    table.appendChild(el("thead")).append(head);
    const body = el("tbody"); let ti = 0, to = 0;
    for (const [m, v] of Object.entries(data.methodTotals)) {
      if (!v.in && !v.out && !v.box) continue;
      ti += v.in; to += v.out;
      const r = el("tr"); r.append(el("td", "cb-strong", t(m)), el("td", v.box ? "" : "cb-neg", v.box ? boxName(v.box) : t("Bağlı değil")), el("td", "cb-num cb-pos", tl(v.in)), el("td", "cb-num cb-neg", tl(v.out)), el("td", "cb-num cb-strong", signed(v.in - v.out)));
      body.append(r);
    }
    const f = el("tr", "cb-total"); f.append(el("td", "", t("Toplam")), el("td"), el("td", "cb-num", tl(ti)), el("td", "cb-num", tl(to)), el("td", "cb-num", signed(ti - to)));
    body.append(f); table.append(body); wrap.append(table); z.append(wrap);
    const wrap2 = el("div", "cb-table-wrap"), t2 = el("table", "cb-table");
    const h2 = el("tr"); for (const h of ["Kasa", "Gün başı", "Gün sonu (beklenen)", "Sayılan", "Fark", "Sayan"]) h2.append(el("th", NUM_HEAD.has(h) ? "cb-num" : "", t(h)));
    t2.appendChild(el("thead")).append(h2);
    const b2 = el("tbody");
    for (const b of data.boxes) {
      const c = b.count?.status === "closed" ? b.count : null;
      const r = el("tr"); r.append(el("td", "cb-strong", b.name), el("td", "cb-num", b.dayStart === null ? "—" : tl(b.dayStart)), el("td", "cb-num", tl(c ? c.expected : b.balance)),
        el("td", "cb-num", c ? tl(c.counted) : "—"), el("td", "cb-num " + (c?.diff ? "cb-neg" : ""), c ? signed(c.diff) : "—"), el("td", "", c ? c.by + " · " + tsTime(c.at) : t("Sayılmadı")));
      b2.append(r);
    }
    t2.append(b2); wrap2.append(t2); z.append(el("h3", "cb-sub", t("Kasaların gün sonu durumu")), wrap2);
    col.append(z);
    return col;
  }

  function panelView() {
    const f = el("form", "cb-card cb-panel"); f.noValidate = true;
    const amount = inp("text", "", { inputMode: "decimal", placeholder: "0,00", autocomplete: "off" });
    const note = inp("text", "", { maxLength: 240 });
    const others = data.boxes;
    let submit;
    if (panel.type === "transfer") {
      f.append(el("h2", "", t("Kasalar arası aktarım")));
      const from = sel(others.map(b => [b.id, b.name + " · " + tl(b.balance)]), panel.from);
      const to = sel(others.map(b => [b.id, b.name]), others.find(b => b.id !== panel.from)?.id || "");
      const grid = el("div", "cb-form-grid");
      grid.append(field(t("Çıkan kasa"), from), field(t("Giren kasa"), to), field(t("Tutar (₺)"), amount), field(t("Açıklama (ör. bankaya yatırıldı)"), note, "cb-wide"));
      f.append(grid);
      submit = b => { if (from.value === to.value) { f.querySelector(".cb-error").textContent = t("Aynı kasaya aktarım yapılamaz."); return; } run(b, "transfer", { req: panel.req ||= rid(), from: from.value, to: to.value, amount: amount.value, note: note.value }, () => { panel = null; toast(t("Aktarım kaydedildi.")); }); };
    } else {
      f.append(el("h2", "", t("Para girişi / çıkışı (düzeltme)")));
      const box = sel(others.map(b => [b.id, b.name + " · " + tl(b.balance)]), panel.box);
      const dir = sel([["in", t("Kasaya para girişi")], ["out", t("Kasadan para çıkışı")]], panel.dir || "out");
      const grid = el("div", "cb-form-grid");
      grid.append(field(t("Kasa"), box), field(t("Yön"), dir), field(t("Tutar (₺)"), amount), field(t("Açıklama (zorunlu)"), note, "cb-wide"));
      f.append(grid, el("p", "cb-muted", t("Gelir veya gider niteliğindeki hareketleri Gelir ve gider kayıtlarına girin; burası kasa düzeltmesi, sermaye girişi veya patron çekimi içindir.")));
      submit = b => run(b, "adjust", { req: panel.req ||= rid(), box: box.value, direction: dir.value, amount: amount.value, note: note.value }, () => { panel = null; toast(t("Kasa hareketi kaydedildi.")); });
    }
    const preview = el("p", "cb-muted");
    amount.oninput = () => { preview.textContent = amount.value ? t("Tutar: {v}", { v: tl(kurus(amount.value)) }) : ""; };
    const row = el("div", "cb-row");
    const ok = btn(t("Kaydet"), "cb-primary"); ok.type = "submit";
    row.append(ok, btn(t("Vazgeç"), "cb-ghost", () => { panel = null; render(); }));
    f.append(preview, row, el("p", "cb-error"));
    f.onsubmit = e => { e.preventDefault(); submit(ok); };
    queueMicrotask(() => amount.focus());
    return f;
  }

  // ------------------------------------------------------------------ hareketler
  function ledgerView() {
    const card = el("section", "cb-card");
    const bar = el("div", "cb-bar"); bar.append(el("h2", "", t("Hareketler · {day}", { day: dateTxt(day) })));
    const chips = el("div", "cb-chips");
    for (const [id, name] of [["", t("Tüm kasalar")], ...data.boxes.map(b => [b.id, b.name])]) {
      const c = btn(name, "cb-chip" + (boxFilter === id ? " is-on" : ""), () => { boxFilter = id; render(); });
      c.setAttribute("aria-pressed", boxFilter === id ? "true" : "false"); chips.append(c);
    }
    bar.append(chips); card.append(bar);
    const rows = data.ledger.filter(l => !boxFilter || l.box === boxFilter);
    if (!rows.length) { card.append(el("p", "cb-muted", t("Bu gün için hareket yok."))); return card; }
    const wrap = el("div", "cb-table-wrap"), table = el("table", "cb-table cb-ledger");
    const head = el("tr"); for (const h of ["Saat", "Kasa", "Açıklama", "Yöntem", "Tutar", ""]) head.append(el("th", NUM_HEAD.has(h) ? "cb-num" : "", t(h)));
    table.appendChild(el("thead")).append(head);
    const body = el("tbody");
    for (const l of rows) {
      const r = el("tr", l.reversed ? "is-reversed" : "");
      let desc;
      if (l.kind === "record") desc = l.source === "expenses" ? l.label : t(SOURCE[l.source] || l.label);
      else if (l.kind === "transfer_out") desc = t("Aktarım → {box}", { box: boxName(l.peer) });
      else if (l.kind === "transfer_in") desc = t("Aktarım ← {box}", { box: boxName(l.peer) });
      else if (l.kind === "in") desc = t("Para girişi");
      else if (l.kind === "out") desc = t("Para çıkışı");
      else desc = t("Ters kayıt");
      const dcell = el("td", "cb-desc"); dcell.append(el("span", "cb-strong", desc));
      if (l.kind !== "record" && l.label) dcell.append(el("small", "cb-muted", l.label));
      if (l.by) dcell.append(el("small", "cb-muted", l.by));
      if (l.reversed) dcell.append(badge(t("Geri alındı"), "muted"));
      r.append(el("td", "cb-time", tsTime(l.at)), el("td", "", l.box ? boxName(l.box) : t("Bağlı değil")), dcell, el("td", "", l.kind === "record" ? t(l.method) : "—"),
        el("td", "cb-num " + (l.amount < 0 ? "cb-neg" : "cb-pos"), signed(l.amount)));
      const a = el("td", "cb-actions");
      if (data.manager && l.kind !== "record" && l.kind !== "reverse" && !l.reversed && l.kind !== "transfer_in") a.append(reverseBtn(l));
      r.append(a); body.append(r);
    }
    table.append(body); wrap.append(table); card.append(wrap);
    if (data.ledgerTotal > data.ledger.length) card.append(el("p", "cb-muted", t("İlk {n} hareket gösteriliyor.", { n: data.ledger.length })));
    return card;
  }
  function reverseBtn(l) {
    const w = el("div", "cb-rev");
    if (armed !== l.id) { w.append(btn(t("Geri al"), "cb-mini cb-bad", () => { armed = l.id; render(); })); return w; }
    const reason = inp("text", "", { maxLength: 240, placeholder: t("Geri alma nedeni") });
    reason.setAttribute("aria-label", t("Geri alma nedeni"));
    const ok = btn(t("Ters kaydı oluştur"), "cb-mini cb-bad is-armed", () => run(ok, "reverse", { req: rid(), id: l.id, note: reason.value }, () => { armed = ""; toast(t("Hareket ters kayıtla geri alındı.")); }));
    w.append(reason, ok, btn(t("Vazgeç"), "cb-mini cb-ghost", () => { armed = ""; render(); }), el("p", "cb-error"));
    queueMicrotask(() => reason.focus());
    return w;
  }

  // ------------------------------------------------------------------ gün sonu sayımı
  function countView() {
    const col = el("div", "cb-col");
    const chips = el("div", "cb-chips");
    if (!data.boxes.some(b => b.id === countBox)) countBox = (data.boxes.find(b => !b.count || b.count.status !== "closed") || data.boxes[0]).id;
    for (const b of data.boxes) {
      const done = b.count?.status === "closed";
      const c = btn((done ? "✓ " : "") + b.name, "cb-chip" + (countBox === b.id ? " is-on" : ""), () => { countBox = b.id; render(); });
      c.setAttribute("aria-pressed", countBox === b.id ? "true" : "false"); chips.append(c);
    }
    col.append(chips);
    const box = data.boxes.find(b => b.id === countBox);
    const card = el("section", "cb-card");
    card.append(el("h2", "", t("{box} · {day}", { box: box.name, day: dateTxt(day) })));
    const c = box.count;
    if (c && c.status === "closed") {
      const dl = el("dl", "cb-facts cb-facts-wide");
      for (const [l, v, cls] of [["Beklenen", tl(c.expected), ""], ["Sayılan", tl(c.counted), "cb-strong"], ["Fark", signed(c.diff), c.diff ? "cb-neg" : "cb-pos"], ["Sayan", c.by + " · " + tsTime(c.at), ""]]) {
        const d = el("div"); d.append(el("dt", "", t(l)), el("dd", cls, v)); dl.append(d);
      }
      card.append(dl);
      if (c.note) card.append(el("p", "cb-note", c.note));
      const den = Object.entries(c.denoms || {}).sort((a, b) => b[0] - a[0]);
      if (den.length) {
        const list = el("div", "cb-denom-done");
        for (const [k, n] of den) list.append(el("span", "cb-chip-static", denomTxt(+k) + " × " + n));
        card.append(list);
      }
      if (data.manager) {
        const reason = inp("text", "", { maxLength: 240, placeholder: t("Yeniden açma nedeni") });
        reason.setAttribute("aria-label", t("Yeniden açma nedeni"));
        const b = btn(t("Sayımı yeniden aç"), "cb-mini cb-bad", () => run(b, "reopen", { box: box.id, day, note: reason.value }, () => toast(t("Sayım yeniden açıldı; kasa tekrar sayılabilir."))));
        const row = el("div", "cb-row cb-reopen"); row.append(reason, b);
        card.append(row, el("p", "cb-error"));
      }
      col.append(card);
      return col;
    }
    const back = addDays(data.today, -3);
    if (day < back || day < box.start) { card.append(el("p", "cb-muted", day < box.start ? t("Kasa bu günden sonra açılmış.") : t("Gün sonu sayımı yalnız bugün ve son 3 gün için yapılabilir."))); col.append(card); return col; }
    if (!data.canWrite) { card.append(el("p", "cb-muted", t("Sayım için düzenleme yetkiniz yok."))); col.append(card); return col; }
    if (c?.status === "reopened") card.append(el("p", "cb-warn-inline", t("Bu sayım yönetici tarafından yeniden açıldı. Kasayı tekrar sayın.")));
    const f = el("form", "cb-count"); f.noValidate = true;
    const expected = box.balance;
    const sum = el("div", "cb-sum");
    const exp = el("div"); exp.append(el("span", "", t("Beklenen")), el("b", "", tl(expected)));
    const got = el("div"); const gotB = el("b", "", tl(0)); got.append(el("span", "", t("Sayılan")), gotB);
    const dif = el("div", "cb-dif"); const difB = el("b", "", signed(-expected)); dif.append(el("span", "", t("Fark")), difB);
    sum.append(exp, got, dif);
    const note = inp("text", "", { maxLength: 240 });
    const noteF = field(t("Açıklama (fark varsa zorunlu)"), note, "cb-wide");
    let counted = () => 0;
    const inputs = [];
    if (box.kind === "cash") {
      const grid = el("div", "cb-denoms");
      const saved = store.get("draft-" + box.id + "-" + day, {});
      for (const k of data.denoms) {
        const i = inp("number", saved[k] || "", { min: 0, max: 100000, step: 1, inputMode: "numeric", placeholder: "0" });
        i.setAttribute("aria-label", denomTxt(k));
        const sub = el("small", "cb-muted", "");
        const cell = el("label", "cb-denom " + (k >= 500 ? "is-note" : "is-coin"));
        cell.append(el("span", "cb-denom-face", denomTxt(k)), i, sub);
        inputs.push([k, i, sub]);
        grid.append(cell);
      }
      const extra = inp("text", saved.extra || "", { inputMode: "decimal", placeholder: "0,00" });
      grid.append(field(t("Diğer (yabancı para karşılığı vb.)"), extra, "cb-denom cb-denom-extra"));
      f.append(el("p", "cb-muted", t("Çekmecedeki banknot ve madeni paraların adedini girin; toplam kendiliğinden hesaplanır.")), grid);
      counted = () => inputs.reduce((s, [k, i]) => s + k * Math.max(0, Math.floor(+i.value || 0)), 0) + kurus(extra.value);
      const upd = () => {
        for (const [k, i, sub] of inputs) sub.textContent = +i.value > 0 ? tl(k * Math.floor(+i.value)) : "";
        const d = {}; for (const [k, i] of inputs) if (+i.value > 0) d[k] = Math.floor(+i.value); if (extra.value) d.extra = extra.value;
        store.set("draft-" + box.id + "-" + day, d);
        refresh();
      };
      for (const [, i] of inputs) i.oninput = upd;
      extra.oninput = upd;
      f._payload = () => { const d = {}; for (const [k, i] of inputs) if (+i.value > 0) d[k] = Math.floor(+i.value); return { denoms: d, extra: extra.value }; };
    } else {
      const amt = inp("text", "", { inputMode: "decimal", placeholder: "0,00" });
      f.append(el("p", "cb-muted", box.kind === "pos" ? t("POS cihazının gün sonu raporundaki toplamı girin.") : t("Hesap hareketlerindeki gerçek toplamı girin.")),
        el("div", "cb-form-grid").appendChild(field(t("Gerçek tutar (₺)"), amt)).parentNode);
      counted = () => kurus(amt.value);
      amt.oninput = () => refresh();
      f._payload = () => ({ counted: amt.value || "0" });
      queueMicrotask(() => amt.focus());
    }
    function refresh() {
      const v = counted(), d = v - expected;
      gotB.textContent = tl(v); difB.textContent = signed(d);
      dif.classList.toggle("is-diff", d !== 0); dif.classList.toggle("is-ok", d === 0 && v > 0);
      noteF.classList.toggle("is-required", d !== 0);
    }
    f.append(sum, noteF);
    const row = el("div", "cb-row");
    const ok = btn(t("Gün sonunu kaydet"), "cb-primary"); ok.type = "submit";
    row.append(ok);
    f.append(row, el("p", "cb-error"));
    f.onsubmit = e => {
      e.preventDefault();
      const d = counted() - expected;
      if (d !== 0 && note.value.trim().length < 3) { f.querySelector(".cb-error").textContent = t("Sayılan tutar beklenenden farklı. Farkın nedenini açıklamaya yazın."); note.focus(); return; }
      run(ok, "count", { box: box.id, day, note: note.value, ...f._payload() }, j => {
        store.set("draft-" + box.id + "-" + day, null);
        toast(j.diff ? t("Gün sonu kaydedildi · fark {d}", { d: signed(j.diff) }) : t("Gün sonu kaydedildi · kasa tam."));
      });
    };
    card.append(f);
    col.append(card);
    refresh();
    return col;
  }

  // ------------------------------------------------------------------ geçmiş
  function historyView() {
    const card = el("section", "cb-card");
    card.append(el("h2", "", t("Son gün sonu sayımları")));
    if (!data.history.length) { card.append(el("p", "cb-muted", t("Henüz gün sonu sayımı yapılmadı."))); return card; }
    const wrap = el("div", "cb-table-wrap"), table = el("table", "cb-table");
    const head = el("tr"); for (const h of ["Gün", "Kasa", "Beklenen", "Sayılan", "Fark", "Durum", "Sayan", "Açıklama"]) head.append(el("th", NUM_HEAD.has(h) ? "cb-num" : "", t(h)));
    table.appendChild(el("thead")).append(head);
    const body = el("tbody");
    for (const h of data.history) {
      const r = el("tr");
      const st = el("td"); st.append(h.status === "closed" ? badge(t("Kapalı"), "ok") : badge(t("Yeniden açıldı"), "info"));
      r.append(el("td", "", shortDate(h.day)), el("td", "cb-strong", boxName(h.box)), el("td", "cb-num", tl(h.expected)), el("td", "cb-num", tl(h.counted)),
        el("td", "cb-num " + (h.diff ? "cb-neg" : ""), signed(h.diff)), st, el("td", "", h.by), el("td", "cb-desc", h.note || "—"));
      r.style.cursor = "pointer"; r.title = t("Bu güne git");
      r.onclick = () => { day = h.day; tab = "summary"; store.set("tab", "summary"); load(); };
      body.append(r);
    }
    table.append(body); wrap.append(table); card.append(wrap);
    return card;
  }

  // ------------------------------------------------------------------ kasa yönetimi
  function boxesView() {
    const col = el("div", "cb-col");
    const all = [...(data.boxes || []), ...(data.inactive || [])];
    const bar = el("div", "cb-bar"); bar.append(el("h2", "", t("Kasalar")));
    if (all.length < 20) bar.append(btn(t("Yeni kasa"), "cb-primary", () => { editBox = {}; render(); }));
    const card = el("section", "cb-card"); card.append(bar);
    if (editBox) card.append(boxForm(editBox, all));
    const list = el("div", "cb-box-list");
    for (const b of all) {
      const r = el("div", "cb-box-row" + (b.active ? "" : " is-off"));
      const info = el("div", "");
      info.append(el("strong", "", b.name), el("span", "cb-muted", t(KIND[b.kind] || b.kind) + " · " + (b.methods.length ? b.methods.map(m => t(m)).join(", ") : t("Yöntem bağlı değil"))));
      if (b.note) info.append(el("small", "cb-muted", b.note));
      const act = el("div", "cb-row");
      act.append(btn(t("Düzenle"), "cb-mini", () => { editBox = b; render(); }));
      const tg = btn(b.active ? t("Kapat") : t("Etkinleştir"), "cb-mini " + (b.active ? "cb-bad" : ""), () => run(tg, "box-toggle", { id: b.id, active: !b.active }, () => toast(b.active ? t("Kasa kapatıldı.") : t("Kasa etkinleştirildi."))));
      act.append(tg);
      r.append(info, act, el("p", "cb-error"));
      list.append(r);
    }
    card.append(list);
    card.append(el("p", "cb-muted", t("Her ödeme yöntemi bir şubede yalnız bir kasaya bağlanabilir; böylece aynı tahsilat iki kasada sayılmaz. Bakiyesi olan kasa kapatılamaz.")));
    col.append(card);
    return col;
  }
  function boxForm(b, all) {
    const f = el("form", "cb-panel cb-inner"); f.noValidate = true;
    f.append(el("h3", "", b.id ? t("Kasayı düzenle") : t("Yeni kasa")));
    const name = inp("text", b.name || "", { maxLength: 60, required: true });
    const kind = sel(Object.entries(KIND).map(([k, l]) => [k, t(l)]), b.kind || "cash");
    const note = inp("text", b.note || "", { maxLength: 240 });
    const sort = inp("number", b.sort ?? 0, { min: -999, max: 999, step: 1 });
    const grid = el("div", "cb-form-grid");
    grid.append(field(t("Kasa adı"), name), field(t("Kasa türü"), kind), field(t("Sıra"), sort), field(t("Not"), note, "cb-wide"));
    let opening, start;
    if (!b.id) {
      opening = inp("text", "", { inputMode: "decimal", placeholder: "0,00" });
      start = inp("date", data.today, { max: data.today });
      grid.append(field(t("Açılış bakiyesi (₺)"), opening), field(t("Açılış günü"), start));
    }
    f.append(grid);
    const methods = el("fieldset", "cb-methods-pick");
    methods.append(el("legend", "", t("Bu kasaya akacak ödeme yöntemleri")));
    const taken = {}; for (const o of all) if (o.id !== b.id && o.active) for (const m of o.methods) taken[m] = o.name;
    const boxes = [];
    for (const m of data.methods) {
      const l = el("label", "cb-check");
      const c = inp("checkbox"); c.checked = (b.methods || []).includes(m); c.value = m;
      if (taken[m] && !c.checked) { c.disabled = true; l.title = t("Bu yöntem {box} kasasına bağlı.", { box: taken[m] }); }
      l.append(c, el("span", "", t(m) + (taken[m] && !c.checked ? " · " + taken[m] : "")));
      boxes.push(c); methods.append(l);
    }
    f.append(methods);
    const row = el("div", "cb-row");
    const ok = btn(t("Kaydet"), "cb-primary"); ok.type = "submit";
    row.append(ok, btn(t("Vazgeç"), "cb-ghost", () => { editBox = null; render(); }));
    f.append(row, el("p", "cb-error"));
    f.onsubmit = e => {
      e.preventDefault();
      const body = { name: name.value, kind: kind.value, note: note.value, sort: +sort.value || 0, methods: boxes.filter(c => c.checked).map(c => c.value) };
      if (b.id) body.id = b.id; else Object.assign(body, { opening: opening.value || "0", start: start.value });
      run(ok, "box", body, () => { editBox = null; toast(t("Kasa kaydedildi.")); });
    };
    queueMicrotask(() => name.focus());
    return f;
  }

  root.replaceChildren(el("p", "cb-muted", t("Yükleniyor…")));
  load();
}
