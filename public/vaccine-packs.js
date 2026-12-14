// Aşı paketleri (klinik ekibi): peşin satılan çok dozlu aşı paketleri, dozdan düşme, kalan doz, iptal/iade ve şablonlar.
// Sunucudan gelen tüm metinler textContent ile yazılır. Tutarlar sunucuda kuruş cinsinden tutulur.

const SPECIES = ["Tümü", "Kedi", "Köpek", "Kuş", "Tavşan", "Kemirgen", "Sürüngen", "Egzotik", "Diğer"];
const rid = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, "0")).join("");

/** Aşı kaydı "Tamamlandı" olunca app.js çağırır: hastanın etkin paketi varsa bir doz düşer ve bilgi verir. */
export async function autoUse({ fetch: api, tr, toast }, rec) {
  if (!rec?.id || !rec.patient || (!rec.vaccine && !rec.title)) return;
  try {
    const r = await api("/api/vaccine-packs/auto", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ patient: rec.patient, followup: rec.id, vaccine: rec.vaccine || "", title: rec.title || "" }) });
    const j = await r.json().catch(() => ({}));
    if (r.ok && j.used) toast(String(tr("Aşı paketinden 1 doz düşüldü: {item} (bu aşıdan kalan {left})")).replace("{item}", j.used.item).replace("{left}", j.used.itemLeft));
  } catch {}
}

export function mountVaccinePacks(root, { fetch: api, tr, toast, branch, searchPatients, vaccines, createSale, createExpense, go }) {
  if (!document.querySelector('link[data-vp-css]')) {
    const l = document.createElement("link"); l.rel = "stylesheet"; l.href = "/vaccine-packs.css?v=1"; l.dataset.vpCss = "1"; document.head.append(l);
  }
  const t = (s, v = {}) => String(tr(s)).replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  const btn = (text, cls = "", on) => { const b = el("button", "vp-btn " + cls, text); b.type = "button"; if (on) b.onclick = on; return b; };
  const field = (label, input, cls = "") => { const w = el("label", "vp-field " + cls); w.append(el("span", "", label), input); return w; };
  const inp = (type = "text", value = "", extra = {}) => { const i = el("input"); i.type = type; i.value = value; Object.assign(i, extra); return i; };
  const sel = (opts, value) => { const s = el("select"); for (const [v, l] of opts) { const o = el("option", "", l); o.value = v; s.append(o); } s.value = value; return s; };
  const store = { get(k, d) { try { return JSON.parse(localStorage.getItem("vz-vp-" + k)) ?? d; } catch { return d; } }, set(k, v) { try { localStorage.setItem("vz-vp-" + k, JSON.stringify(v)); } catch {} } };
  const fmt = new Intl.NumberFormat(document.documentElement.lang || "tr-TR", { minimumFractionDigits: 0, maximumFractionDigits: 2 });
  const tl = k => fmt.format((k || 0) / 100) + " ₺";
  // Sunucudaki VaccinePacks::money ile birebir aynı: virgül varsa "1.250,50", yoksa "1250.50" biçimi.
  const kurus = v => { let x = String(v ?? "").replace(/[\s₺]|TL/g, ""); if (!x) return 0; if (x.includes(",")) x = x.replace(/\./g, "").replace(",", "."); else if (/^\d{1,3}(\.\d{3})+$/.test(x)) x = x.replace(/\./g, ""); const f = Number(x); return Number.isFinite(f) && f >= 0 ? Math.round(f * 100) : 0; };
  const toInput = k => (k / 100).toFixed(2).replace(/\.00$/, "").replace(".", ",");
  const tsDate = sec => { try { return new Date(sec * 1000).toLocaleDateString(document.documentElement.lang || "tr-TR", { day: "numeric", month: "short", year: "numeric" }); } catch { return ""; } };
  const tsTime = sec => { try { return new Date(sec * 1000).toLocaleString(document.documentElement.lang || "tr-TR", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }); } catch { return ""; } };
  const dateTxt = d => { try { return new Date(d + "T12:00:00").toLocaleDateString(document.documentElement.lang || "tr-TR", { day: "numeric", month: "short", year: "numeric" }); } catch { return d; } };
  const STATUS = { active: ["Etkin", "ok"], expired: ["Süresi doldu", "warn"], done: ["Tamamlandı", "info"], cancel: ["İptal edildi", "bad"] };

  const hashPatient = () => { const p = location.hash.slice(1).split("?")[0].split("/"); return p[0] === "asi-paketleri" && p[1] ? decodeURIComponent(p[1]) : ""; };
  let pickBranch = store.get("branch", null);
  const curBranch = () => pickBranch ?? (branch() || "");
  let data = null, tab = store.get("tab", "packs"), status = "active", q = "", patient = hashPatient(), busy = false, open = new Set(), sellState = null, planEdit = null, searchTimer = 0;
  if (patient) tab = "packs";

  const send = async (action, body = {}) => {
    if (busy) return null; busy = true;
    try {
      const r = await api("/api/vaccine-packs/" + action, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ branch: data?.branch || curBranch(), ...body }) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) { const e = new Error(j.error || t("İşlem tamamlanamadı.")); e.status = r.status; throw e; }
      return j;
    } finally { busy = false; }
  };
  const load = async () => {
    const qs = new URLSearchParams({ branch: curBranch(), status, q });
    if (patient) qs.set("patient", patient);
    try {
      const r = await api("/api/vaccine-packs?" + qs);
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw Object.assign(new Error(j.error || t("Sayfa yüklenemedi.")), { status: r.status });
      data = j; render();
    } catch (e) {
      if (pickBranch !== null && e.status && e.status !== 401) { pickBranch = null; store.set("branch", null); return load(); }
      root.replaceChildren(el("p", "vp-error", t(e.message)));
    }
  };

  // ------------------------------------------------------------------ çerçeve
  function render() {
    const page = el("div", "vp-page");
    const hero = el("section", "vp-hero");
    const txt = el("div", "vp-hero-text");
    txt.append(el("h1", "", t("Aşı Paketleri")), el("p", "", t("Çok dozlu aşı paketlerini peşin satın; her aşı uygulandığında doz paketten otomatik düşer, kalan doz ve kullanılmamış değer anlık görünür.")));
    if (data.branches.length > 1) {
      const s = sel([["", t("Tüm şubeler")], ...data.branches.map(b => [b.id, b.name])], data.branch);
      s.setAttribute("aria-label", t("Şube"));
      s.onchange = () => { pickBranch = s.value; store.set("branch", s.value); load(); };
      const w = el("label", "vp-branch"); w.append(el("span", "", t("Şube")), s); txt.append(w);
    }
    const st = data.stats, stats = el("div", "vp-stats");
    for (const [v, l] of [[st.active, "Etkin paket"], [tl(st.monthSales), "Bu ay satış"], [st.monthDoses, "Bu ay uygulanan doz"], [tl(st.deferred), "Kullanılmamış doz değeri"], [st.expiringSoon, "30 gün içinde bitecek"], [st.expired, "Süresi dolan"]]) {
      const c = el("div", "vp-stat"); c.append(el("b", "", String(v)), el("span", "", t(l))); stats.append(c);
    }
    hero.append(txt, stats);
    const tabs = el("div", "vp-tabs"); tabs.setAttribute("role", "tablist");
    const defs = [["packs", "Satılan paketler"], ...(data.canWrite ? [["sell", "Paket sat"]] : []), ["plans", "Paket şablonları"]];
    if (!defs.some(d => d[0] === tab)) tab = "packs";
    for (const [k, l] of defs) {
      const b = btn(t(l), "vp-tab" + (tab === k ? " is-on" : ""), () => { tab = k; store.set("tab", k); render(); });
      b.setAttribute("role", "tab"); b.setAttribute("aria-selected", String(tab === k)); tabs.append(b);
    }
    const body = el("div", "vp-body");
    if (tab === "packs") body.append(packsView());
    else if (tab === "sell") body.append(sellView());
    else body.append(plansView());
    page.append(hero, tabs, body);
    root.replaceChildren(page);
  }

  // ------------------------------------------------------------------ satılan paketler
  function packsView() {
    const wrap = el("div", "vp-col");
    const bar = el("div", "vp-bar");
    if (patient) {
      const name = data.packs[0]?.patientName || "";
      const chip = el("span", "vp-chip is-on", t("Hasta: {name}", { name: name || "…" }));
      const x = btn("×", "vp-x", () => { patient = ""; if (location.hash.startsWith("#asi-paketleri/")) history.replaceState(null, "", "#asi-paketleri"); load(); });
      x.setAttribute("aria-label", t("Hasta filtresini kaldır")); chip.append(x); bar.append(chip);
    } else {
      const chips = el("div", "vp-chips");
      for (const [k, l] of [["active", "Etkin"], ["expired", "Süresi dolan"], ["done", "Tamamlanan"], ["cancel", "İptal edilen"]]) {
        const b = btn(t(l), "vp-chip" + (status === k ? " is-on" : ""), () => { status = k; load(); }); b.setAttribute("aria-pressed", String(status === k)); chips.append(b);
      }
      const s = inp("search", q, { placeholder: t("Hasta, sahip veya paket ara"), maxLength: 60 });
      s.setAttribute("aria-label", t("Hasta, sahip veya paket ara"));
      s.oninput = () => { clearTimeout(searchTimer); searchTimer = setTimeout(() => { q = s.value.trim(); load().then(() => { const n = root.querySelector(".vp-bar input[type=search]"); if (n) { n.focus(); n.setSelectionRange(n.value.length, n.value.length); } }); }, 350); };
      bar.append(chips, s);
    }
    wrap.append(bar);
    if (!data.packs.length) {
      const empty = el("div", "vp-empty");
      empty.append(el("b", "", t(patient ? "Bu hastanın aşı paketi yok." : "Bu görünümde paket yok.")));
      if (data.canWrite && data.plans.some(p => p.active)) empty.append(btn(t("Paket sat"), "vp-primary", () => { tab = "sell"; if (patient) sellState = null; render(); }));
      else if (!data.plans.length) empty.append(el("p", "vp-muted", t(data.canManage ? "Önce Paket şablonları sekmesinden bir paket tanımlayın." : "Klinik yöneticisi henüz paket tanımlamamış.")));
      wrap.append(empty);
      return wrap;
    }
    const grid = el("div", "vp-grid");
    for (const p of data.packs) grid.append(packCard(p));
    wrap.append(grid);
    if (data.packs.length >= 300) wrap.append(el("p", "vp-muted", t("İlk 300 paket gösteriliyor; aramayı daraltın.")));
    return wrap;
  }

  function packCard(p) {
    const card = el("article", "vp-card vp-pack is-" + p.status);
    const head = el("header", "vp-pack-head");
    const who = el("div", "vp-who");
    who.append(el("b", "", p.patientName || "—"), el("span", "vp-muted", p.ownerName || ""));
    const [sl, sc] = STATUS[p.status] || [p.status, "info"];
    const badge = el("span", "vp-badge is-" + sc, t(sl));
    head.append(who, badge);
    const title = el("div", "vp-pack-title");
    title.append(el("span", "", p.name), el("span", "vp-muted", p.status === "cancel" ? t("İptal: {d}", { d: p.closedAt ? tsDate(p.closedAt) : "" }) : t("Son kullanım: {d}", { d: dateTxt(p.expires) })));
    card.append(head, title);
    const items = el("ul", "vp-items");
    for (const it of p.items) {
      const li = el("li", "vp-item" + (it.used >= it.total ? " is-full" : ""));
      const row = el("div", "vp-item-row");
      row.append(el("span", "vp-item-name", it.name), el("span", "vp-item-n", t("{used}/{total} doz", { used: it.used, total: it.total })));
      const bar = el("div", "vp-meter"); bar.setAttribute("role", "progressbar"); bar.setAttribute("aria-valuemin", "0"); bar.setAttribute("aria-valuemax", String(it.total)); bar.setAttribute("aria-valuenow", String(it.used));
      bar.setAttribute("aria-label", it.name);
      const fill = el("i"); fill.style.width = Math.round(100 * it.used / Math.max(1, it.total)) + "%"; bar.append(fill);
      li.append(row, bar); items.append(li);
    }
    card.append(items);
    const money = el("dl", "vp-money");
    const add = (k, v, cls = "") => { const d = el("div", cls); d.append(el("dt", "", t(k)), el("dd", "", v)); money.append(d); };
    add("Paket fiyatı", tl(p.price) + (p.listPrice && p.listPrice !== p.price ? " (" + t("liste {v}", { v: tl(p.listPrice) }) + ")" : ""));
    add("Satışta tahsil edilen", tl(p.paid), p.paid < p.price && p.status !== "cancel" ? "is-warn" : "");
    if (p.status === "cancel") add("İade", tl(p.refund));
    else add("Kalan doz", t("{n} doz · {v}", { n: p.total - p.used, v: tl(p.remainingValue) }));
    card.append(money);
    if (p.note) card.append(el("p", "vp-note", p.note));
    const meta = el("p", "vp-meta", t("{who} sattı · {d}", { who: p.soldBy || "—", d: tsDate(p.soldAt) }));
    card.append(meta);

    const acts = el("div", "vp-acts");
    const panel = el("div", "vp-panel");
    const showPanel = node => { panel.replaceChildren(node); panel.hidden = false; node.querySelector("select,input,button")?.focus(); };
    panel.hidden = true;
    if (data.canWrite && p.status === "active") acts.append(btn(t("Doz uygula"), "vp-primary vp-mini", () => showPanel(doseForm(p))));
    acts.append(btn(t(open.has(p.id) ? "Geçmişi gizle" : "Kullanım geçmişi") + " (" + p.uses.length + ")", "vp-mini", () => { open.has(p.id) ? open.delete(p.id) : open.add(p.id); render(); }));
    if (!patient) acts.append(btn(t("Hastanın paketleri"), "vp-mini vp-ghost", () => { patient = p.patient; load(); }));
    if (data.canManage && (p.status === "active" || p.status === "expired")) acts.append(btn(t("Süre uzat"), "vp-mini vp-ghost", () => showPanel(extendForm(p))));
    if (data.canManage && p.status !== "cancel") acts.append(btn(t("İptal / iade"), "vp-mini vp-bad", () => showPanel(cancelForm(p))));
    card.append(acts, panel);
    if (open.has(p.id)) card.append(history(p));
    return card;
  }

  function doseForm(p) {
    const f = el("form", "vp-inline");
    const left = p.items.filter(i => i.used < i.total);
    const s = sel(left.map(i => [String(i.idx), `${i.name} — ${t("kalan {n}", { n: i.total - i.used })}`]), String(left[0]?.idx ?? ""));
    f.append(field(t("Uygulanan aşı"), s), el("p", "vp-muted", t("Aşı takvimindeki kayıt 'Tamamlandı' yapıldığında doz kendiliğinden düşer; burayı yalnız takvim dışı uygulamalar için kullanın.")));
    const ok = btn(t("1 doz düş"), "vp-primary"); ok.type = "submit";
    f.append(ok, btn(t("Vazgeç"), "vp-ghost", () => { f.parentElement.hidden = true; }));
    f.onsubmit = async e => {
      e.preventDefault(); ok.disabled = true;
      try { const j = await send("use", { id: p.id, idx: Number(s.value), req: rid() }); if (j) { toast(t("Doz düşüldü: {item} (bu aşıdan kalan {left})", { item: j.used.item, left: j.used.itemLeft })); await load(); } }
      catch (er) { toast(t(er.message)); ok.disabled = false; }
    };
    return f;
  }

  function extendForm(p) {
    const f = el("form", "vp-inline");
    const d = inp("date", p.expires > data.today ? p.expires : data.today, { min: data.today, required: true });
    const ok = btn(t("Kaydet"), "vp-primary"); ok.type = "submit";
    f.append(field(t("Yeni son kullanım tarihi"), d), ok, btn(t("Vazgeç"), "vp-ghost", () => { f.parentElement.hidden = true; }));
    f.onsubmit = async e => { e.preventDefault(); ok.disabled = true; try { if (await send("extend", { id: p.id, expires: d.value })) { toast(t("Paket süresi uzatıldı.")); await load(); } } catch (er) { toast(t(er.message)); ok.disabled = false; } };
    return f;
  }

  function cancelForm(p) {
    const f = el("form", "vp-inline vp-danger");
    const usedValue = p.total ? Math.round(p.price * p.used / p.total) : 0;
    const suggest = Math.max(0, p.paid - usedValue);
    const reason = inp("text", "", { maxLength: 200, required: true, placeholder: t("ör. hasta sahibi taşındı") });
    const refund = inp("text", toInput(suggest), { inputMode: "decimal" });
    const method = sel(data.methods.map(m => [m, t(m)]), p.method || "Nakit");
    f.append(el("p", "vp-muted", t("Kullanılan {n} dozun değeri {v}. Önerilen iade: tahsil edilen − kullanılan = {s}.", { n: p.used, v: tl(usedValue), s: tl(suggest) })),
      field(t("İptal nedeni"), reason), field(t("İade tutarı (₺)"), refund), field(t("İade yöntemi"), method));
    const ok = btn(t("Paketi iptal et"), "vp-bad"); ok.type = "submit";
    f.append(ok, btn(t("Vazgeç"), "vp-ghost", () => { f.parentElement.hidden = true; }));
    let armed = false;
    f.onsubmit = async e => {
      e.preventDefault();
      if (!armed) { armed = true; ok.textContent = t("Onaylamak için tekrar basın"); ok.classList.add("is-armed"); return; }
      ok.disabled = true;
      try {
        const j = await send("cancel", { id: p.id, reason: reason.value, refund: refund.value });
        if (!j) return;
        if (j.refund > 0) {
          try { await createExpense({ branch: p.branch, type: "Gider", method: method.value, amount: (j.refund / 100).toFixed(2), detail: t("Aşı paketi iadesi: {name} · {pet}", { name: p.name, pet: p.patientName }) }); }
          catch (er) { toast(t("Paket iptal edildi; iade kasa hareketi eklenemedi: {m}", { m: er.message })); await load(); return; }
        }
        toast(j.refund > 0 ? t("Paket iptal edildi, {v} iade kasaya gider olarak işlendi.", { v: tl(j.refund) }) : t("Paket iptal edildi."));
        await load();
      } catch (er) { toast(t(er.message)); ok.disabled = false; }
    };
    return f;
  }

  function history(p) {
    const box = el("div", "vp-history");
    if (!p.uses.length) { box.append(el("p", "vp-muted", t("Henüz doz kullanılmadı."))); return box; }
    const ul = el("ul");
    for (const u of p.uses) {
      const it = p.items.find(i => i.idx === u.idx);
      const li = el("li", u.reversed ? "is-reversed" : "");
      const txt = el("span", "", `${tsTime(u.at)} · ${it?.name || "?"} · ${u.by || "—"}`);
      li.append(txt, el("span", "vp-tag", t(u.source === "auto" ? "Aşı takviminden" : "Elle")));
      if (u.reversed) li.append(el("span", "vp-tag is-bad", t("Geri alındı")));
      else if (data.canWrite && p.status !== "cancel") li.append(btn(t("Geri al"), "vp-mini vp-ghost", async () => { try { if (await send("undo", { use: u.id })) { toast(t("Doz düşümü geri alındı.")); await load(); } } catch (er) { toast(t(er.message)); } }));
      ul.append(li);
    }
    box.append(ul);
    return box;
  }

  // ------------------------------------------------------------------ paket sat
  function sellView() {
    sellState ||= { patient: null, plan: null, results: [] };
    const S = sellState;
    const wrap = el("div", "vp-sell");
    const left = el("section", "vp-card");
    left.append(el("h2", "", t("1. Hasta")));
    if (S.patient) {
      const c = el("div", "vp-picked");
      c.append(el("b", "", S.patient.name), el("span", "vp-muted", [S.patient.species, S.patient.owner].filter(Boolean).join(" · ")));
      c.append(btn(t("Değiştir"), "vp-mini vp-ghost", () => { S.patient = null; S.plan = null; render(); }));
      left.append(c);
    } else {
      const s = inp("search", "", { placeholder: t("Hasta adı yazın"), maxLength: 60, autocomplete: "off" });
      s.setAttribute("aria-label", t("Hasta adı yazın"));
      const list = el("ul", "vp-results");
      const draw = () => {
        list.replaceChildren();
        for (const r of S.results) {
          const li = el("li"); const b = btn(r.label, "vp-result", () => { S.patient = r; S.plan = null; render(); }); li.append(b); list.append(li);
        }
        if (s.value.trim().length >= 2 && !S.results.length) list.append(el("li", "vp-muted", t("Hasta bulunamadı.")));
      };
      s.oninput = () => { S.results = searchPatients(s.value, data.branch); draw(); };
      left.append(s, list);
      setTimeout(() => s.focus(), 0);
    }
    const mid = el("section", "vp-card");
    mid.append(el("h2", "", t("2. Paket")));
    const plans = data.plans.filter(p => p.active && (!S.patient || p.species === "Tümü" || !S.patient.species || p.species === S.patient.species));
    if (!plans.length) mid.append(el("p", "vp-muted", t(data.plans.length ? "Bu tür için etkin paket yok." : "Önce Paket şablonları sekmesinden bir paket tanımlayın.")));
    const pl = el("div", "vp-plan-pick");
    for (const p of plans) {
      const b = el("button", "vp-plan-opt" + (S.plan?.id === p.id ? " is-on" : "")); b.type = "button"; b.disabled = !S.patient;
      b.setAttribute("aria-pressed", String(S.plan?.id === p.id));
      b.append(el("b", "", p.name), el("span", "vp-plan-price", tl(p.price)), el("span", "vp-muted", p.items.map(i => `${i.doses}× ${i.name}`).join(" · ")),
        el("span", "vp-muted", t("{n} doz · {d} gün geçerli · {s}", { n: p.doses, d: p.validDays, s: t(p.species) })));
      b.onclick = () => { S.plan = p; S.price = toInput(p.price); S.paid = toInput(p.price); render(); };
      pl.append(b);
    }
    mid.append(pl);
    const right = el("section", "vp-card");
    right.append(el("h2", "", t("3. Ödeme")));
    if (!data.branch && data.branches.length > 1) { right.append(el("p", "vp-muted", t("Satış için yukarıdan şube seçin."))); }
    else if (!S.patient || !S.plan) { right.append(el("p", "vp-muted", t("Hasta ve paket seçin."))); }
    else {
      const f = el("form", "vp-form");
      const price = inp("text", S.price, { inputMode: "decimal", required: true });
      const paid = inp("text", S.paid, { inputMode: "decimal" });
      const method = sel(data.methods.map(m => [m, t(m)]), S.method || "Kart");
      const note = inp("text", "", { maxLength: 200, placeholder: t("isteğe bağlı") });
      const sum = el("p", "vp-sum");
      const calc = () => {
        S.price = price.value; S.paid = paid.value; S.method = method.value;
        const pr = kurus(price.value);
        const pd = kurus(paid.value);
        sum.textContent = t("Doz başı {v} · Kalan borç {b}", { v: tl(Math.round(pr / Math.max(1, S.plan.doses))), b: tl(Math.max(0, pr - pd)) });
        price.setAttribute("aria-invalid", String(pr <= 0)); paid.setAttribute("aria-invalid", String(pd > pr));
      };
      price.oninput = paid.oninput = method.onchange = calc;
      f.append(field(t("Satış fiyatı (₺)"), price), field(t("Şimdi tahsil edilen (₺)"), paid), field(t("Ödeme yöntemi"), method), field(t("Not"), note, "wide"), sum);
      if (!data.canManage) f.append(el("p", "vp-muted wide", t("Liste fiyatının %20 altına indirim yönetici onayı gerektirir.")));
      const ok = btn(t("Paketi sat"), "vp-primary wide"); ok.type = "submit";
      const err = el("p", "vp-error wide"); err.setAttribute("role", "alert");
      f.append(ok, err);
      calc();
      let dup = false;
      f.onsubmit = async e => {
        e.preventDefault(); err.textContent = ""; ok.disabled = true;
        S.req ||= rid();
        const saleId = crypto.randomUUID();
        try {
          const j = await send("sell", { req: S.req, plan: S.plan.id, patient: S.patient.id, patientName: S.patient.name, owner: S.patient.ownerId || "", ownerName: S.patient.owner || "",
            price: price.value, paid: paid.value, method: method.value, note: note.value, sale: saleId, allowDuplicate: dup });
          if (!j) { ok.disabled = false; return; }
          if (!j.repeat) {
            try {
              // Satış ve tahsilat modülünün kalemli biçimi: tek hizmet kalemi, KDV fiyata dahil, stok düşümü yok.
              const detail = t("Aşı paketi: {name} · {pet}", { name: S.plan.name, pet: S.patient.name });
              const total = ((j.price ?? kurus(price.value)) / 100).toFixed(2);
              await createSale({ id: saleId, branch: j.branch, client: S.patient.ownerId || "", patient: S.patient.id, detail,
                items: JSON.stringify([{ product: "", name: detail.slice(0, 180), quantity: "1", price: total, vat: "0", taxMode: "KDV Dahil", discount: "0", stock: "Hayır" }]),
                discount: "0", discountType: "Tutar", amount: total, paid: ((j.paid ?? kurus(paid.value)) / 100).toFixed(2), method: method.value });
            } catch (er) { toast(t("Paket satıldı; satış kaydı eklenemedi, lütfen Satış ve tahsilat sayfasından ekleyin: {m}", { m: er.message })); }
          }
          toast(t("Paket satıldı: {name}", { name: S.plan.name }));
          patient = S.patient.id; sellState = null; tab = "packs"; store.set("tab", "packs");
          await load();
        } catch (er) {
          ok.disabled = false;
          if (er.status === 409 && !dup) { dup = true; S.req = null; err.textContent = t(er.message); ok.textContent = t("Yine de sat"); return; }
          err.textContent = t(er.message);
        }
      };
      right.append(f);
    }
    wrap.append(left, mid, right);
    return wrap;
  }

  // ------------------------------------------------------------------ şablonlar
  function plansView() {
    const wrap = el("div", "vp-col");
    if (data.canManage) {
      if (planEdit) wrap.append(planForm(planEdit));
      else wrap.append(btn(t("Yeni paket şablonu"), "vp-primary vp-self", () => { planEdit = { name: "", species: "Köpek", items: [{ vaccine: "", name: "", doses: 1 }], price: "", validDays: 365, note: "", branch: data.branch }; render(); }));
    } else wrap.append(el("p", "vp-muted", t("Paket şablonlarını klinik yöneticisi düzenler.")));
    if (!data.plans.length && !planEdit) {
      const e = el("div", "vp-empty");
      e.append(el("b", "", t("Henüz paket şablonu yok.")), el("p", "vp-muted", t("Örnek: Yavru köpek karma paketi — 3 doz karma, 2 doz kuduz, 2 doz iç parazit; 365 gün geçerli.")));
      wrap.append(e);
    }
    const grid = el("div", "vp-grid");
    for (const p of data.plans) {
      const c = el("article", "vp-card vp-plan" + (p.active ? "" : " is-off"));
      const h = el("header", "vp-pack-head");
      h.append(el("b", "", p.name), el("span", "vp-badge is-" + (p.active ? "ok" : "bad"), t(p.active ? "Satışta" : "Kullanımdan kaldırıldı")));
      c.append(h, el("p", "vp-plan-price", tl(p.price)));
      const ul = el("ul", "vp-plan-items");
      for (const i of p.items) ul.append(el("li", "", `${i.doses}× ${i.name}`));
      c.append(ul, el("p", "vp-muted", t("{n} doz · {d} gün geçerli · {s}", { n: p.doses, d: p.validDays, s: t(p.species) }) + (p.branch && data.branches.length > 1 ? " · " + (data.branches.find(b => b.id === p.branch)?.name || "") : "")));
      if (p.note) c.append(el("p", "vp-note", p.note));
      if (data.canManage) {
        const a = el("div", "vp-acts");
        a.append(btn(t("Düzenle"), "vp-mini", () => { planEdit = { ...p, price: toInput(p.price), items: p.items.map(i => ({ ...i })) }; render(); root.querySelector(".vp-plan-form input")?.focus(); }));
        a.append(btn(t(p.active ? "Satıştan kaldır" : "Yeniden satışa aç"), "vp-mini vp-ghost", async () => { try { if (await send("plan-toggle", { id: p.id, active: !p.active })) await load(); } catch (er) { toast(t(er.message)); } }));
        c.append(a);
      }
      grid.append(c);
    }
    wrap.append(grid);
    return wrap;
  }

  function planForm(P) {
    const f = el("form", "vp-card vp-form vp-plan-form");
    f.append(el("h2", "wide", t(P.id ? "Paket şablonunu düzenle" : "Yeni paket şablonu")));
    const name = inp("text", P.name, { maxLength: 80, required: true, placeholder: t("ör. Yavru köpek karma paketi") });
    const species = sel(SPECIES.map(s => [s, t(s)]), P.species || "Tümü");
    const price = inp("text", P.price, { inputMode: "decimal", required: true });
    const days = inp("number", String(P.validDays || 365), { min: 7, max: 1095, step: 1, required: true });
    const note = inp("text", P.note || "", { maxLength: 240, placeholder: t("isteğe bağlı, ör. 8. haftadan itibaren") });
    f.append(field(t("Paket adı"), name, "wide"), field(t("Hasta türü"), species), field(t("Paket fiyatı (₺)"), price), field(t("Geçerlilik (gün)"), days));
    let branchSel = null;
    if (data.branches.length > 1) { branchSel = sel([["", t("Tüm şubeler")], ...data.branches.map(b => [b.id, b.name])], P.branch || ""); f.append(field(t("Şube"), branchSel)); }
    const box = el("div", "vp-plan-rows wide");
    const cat = () => vaccines().filter(v => species.value === "Tümü" || !v.species || v.species === "Tümü" || v.species === species.value);
    const drawRows = () => {
      box.replaceChildren(el("span", "vp-label", t("Paketteki aşılar")));
      P.items.forEach((it, i) => {
        const row = el("div", "vp-plan-row");
        const list = cat();
        const s = sel([["", t("Aşı listesinden seçin")], ...list.map(v => [v.id, v.name]), ["__other", t("Listede yok, adını yazacağım")]], it.vaccine && list.some(v => v.id === it.vaccine) ? it.vaccine : (it.name ? "__other" : ""));
        s.setAttribute("aria-label", t("Aşı"));
        const nm = inp("text", it.name, { maxLength: 80, placeholder: t("Aşı adı") }); nm.setAttribute("aria-label", t("Aşı adı")); nm.hidden = s.value !== "__other";
        const n = inp("number", String(it.doses || 1), { min: 1, max: 24, step: 1 }); n.setAttribute("aria-label", t("Doz sayısı"));
        s.onchange = () => { const v = list.find(x => x.id === s.value); it.vaccine = v?.id || ""; if (v) it.name = v.name; nm.hidden = s.value !== "__other"; if (!nm.hidden) { it.name = nm.value; nm.focus(); } };
        nm.oninput = () => { it.name = nm.value; it.vaccine = ""; };
        n.oninput = () => { it.doses = Number(n.value); };
        const x = btn("×", "vp-x", () => { P.items.splice(i, 1); if (!P.items.length) P.items.push({ vaccine: "", name: "", doses: 1 }); drawRows(); }); x.setAttribute("aria-label", t("Satırı kaldır"));
        const dz = el("span", "vp-dz"); dz.append(n, el("span", "vp-muted", t("doz")));
        row.append(s, nm, dz, x); box.append(row);
      });
      if (P.items.length < 12) box.append(btn(t("+ Aşı ekle"), "vp-mini vp-ghost vp-self", () => { P.items.push({ vaccine: "", name: "", doses: 1 }); drawRows(); }));
      if (!vaccines().length) box.append(el("p", "vp-muted", t("Aşı Listesi boş; aşı adlarını elle yazabilirsiniz.")));
    };
    species.onchange = drawRows;
    drawRows();
    f.append(box, field(t("Not"), note, "wide"));
    const err = el("p", "vp-error wide"); err.setAttribute("role", "alert");
    const ok = btn(t("Kaydet"), "vp-primary"); ok.type = "submit";
    const act = el("div", "vp-acts wide"); act.append(ok, btn(t("Vazgeç"), "vp-ghost", () => { planEdit = null; render(); }));
    f.append(err, act);
    f.onsubmit = async e => {
      e.preventDefault(); err.textContent = ""; ok.disabled = true;
      try {
        const j = await send("plan", { id: P.id || "", name: name.value, species: species.value, price: price.value, validDays: Number(days.value), note: note.value, branch: branchSel ? branchSel.value : (P.branch || ""),
          items: P.items.filter(i => String(i.name || "").trim()).map(i => ({ vaccine: i.vaccine || "", name: i.name, doses: Number(i.doses) || 0 })) });
        if (j) { toast(t("Paket şablonu kaydedildi.")); planEdit = null; await load(); }
      } catch (er) { err.textContent = t(er.message); ok.disabled = false; }
    };
    return f;
  }

  root.replaceChildren(el("p", "vp-muted", "…"));
  load();
}
