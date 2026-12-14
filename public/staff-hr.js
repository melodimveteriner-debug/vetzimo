// İzin, vardiya ve mesai (klinik ekibi): haftalık vardiya planı, izin talebi/onayı, mesai giriş-çıkış, özet ve izin bakiyesi.
// Sunucudan gelen tüm metinler textContent ile yazılır. Saatler Türkiye saatiyle gösterilir (plan kayıtları yerel saattir).

const rid = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, "0")).join("");
const TZ = "Europe/Istanbul";
const DAYS = ["Pzt", "Sal", "Çar", "Per", "Cum", "Cmt", "Paz"];
const DAY_LONG = ["Pazartesi", "Salı", "Çarşamba", "Perşembe", "Cuma", "Cumartesi", "Pazar"];
const STATUS = { pending: "Onay bekliyor", approved: "Onaylandı", declined: "Reddedildi", cancelled: "İptal edildi" };
const SUGGESTED = [["Sabah", "08:30", "17:30", 60, "#0891b2"], ["Akşam", "13:00", "22:00", 60, "#7c3aed"], ["Gece nöbeti", "22:00", "08:00", 60, "#475569"], ["Yarım gün", "09:00", "13:00", 0, "#16a34a"]];

export function mountStaffHr(root, { fetch: api, tr, toast, branch }) {
  if (!document.querySelector("link[data-hr-css]")) {
    const l = document.createElement("link"); l.rel = "stylesheet"; l.href = "/staff-hr.css?v=2"; l.dataset.hrCss = "1"; document.head.append(l);
  }
  const t = (s, v = {}) => String(tr(s)).replace(/\{(\w+)\}/g, (_, k) => v[k] ?? "");
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  const btn = (text, cls = "", on) => { const b = el("button", "hr-btn " + cls, text); b.type = "button"; if (on) b.onclick = on; return b; };
  const field = (label, input, cls = "") => { const w = el("label", "hr-field " + cls); w.append(el("span", "", label), input); return w; };
  const inp = (type = "text", value = "", extra = {}) => { const i = el("input"); i.type = type; i.value = value; Object.assign(i, extra); return i; };
  const sel = (opts, value) => { const s = el("select"); for (const [v, l] of opts) { const o = el("option", "", l); o.value = v; s.append(o); } s.value = value ?? ""; if (s.selectedIndex < 0 && s.options.length) s.selectedIndex = 0; return s; };
  const store = { get(k, d) { try { return JSON.parse(localStorage.getItem("vz-hr-" + k)) ?? d; } catch { return d; } }, set(k, v) { try { localStorage.setItem("vz-hr-" + k, JSON.stringify(v)); } catch {} } };
  const lang = () => document.documentElement.lang || "tr-TR";
  const addDays = (d, n) => { const x = new Date(d + "T12:00:00Z"); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); };
  const dayTxt = (d, o = { day: "numeric", month: "short" }) => { try { return new Date(d + "T12:00:00Z").toLocaleDateString(lang(), { ...o, timeZone: "UTC" }); } catch { return d; } };
  const clock = sec => { try { return new Date(sec * 1000).toLocaleTimeString(lang(), { hour: "2-digit", minute: "2-digit", timeZone: TZ }); } catch { return ""; } };
  const localInput = sec => { const p = new Intl.DateTimeFormat("sv-SE", { timeZone: TZ, year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", hour12: false }).format(new Date(sec * 1000)); return p.replace(" ", "T").slice(0, 16); };
  const hhmm = s => String(s || "").slice(11, 16);
  const dur = min => { min = Math.max(0, Math.round(min || 0)); const h = Math.floor(min / 60), m = min % 60; return h ? (m ? t("{h} sa {m} dk", { h, m }) : t("{h} sa", { h })) : t("{m} dk", { m }); };
  const num = v => new Intl.NumberFormat(lang(), { maximumFractionDigits: 1 }).format(v || 0);

  let pickBranch = store.get("branch", null);
  const curBranch = () => pickBranch ?? (branch() || "");
  let data = null, tab = store.get("tab", "plan"), week = "", busy = false, panel = null, armed = "", editClock = null, editTpl = null, editProfile = "", tick = null;

  const send = async (action, body = {}) => {
    if (busy) return null; busy = true;
    try {
      const r = await api("/api/hr/" + action, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || t("İşlem tamamlanamadı."));
      return j;
    } finally { busy = false; }
  };
  const load = async () => {
    const qs = new URLSearchParams({ branch: curBranch() });
    if (week) qs.set("week", week);
    try {
      const r = await api("/api/hr?" + qs);
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw Object.assign(new Error(j.error || t("Sayfa yüklenemedi.")), { status: r.status });
      data = j; week = j.week; render();
    } catch (e) { root.replaceChildren(el("p", "hr-error", t(e.message))); }
  };
  const run = async (b, action, body, done) => {
    const err = b?.closest("form, .hr-card, .hr-rev, .hr-clockcard")?.querySelector(".hr-error");
    if (err) err.textContent = "";
    if (b) b.disabled = true;
    try { const j = await send(action, body); if (j) { done?.(j); await load(); } }
    catch (e) { if (err) err.textContent = e.message; else toast(e.message); }
    finally { if (b && b.isConnected) b.disabled = false; }
  };
  const member = id => data.members.find(m => m.id === id);
  const mName = id => member(id)?.name || t("Ayrılmış personel");
  const tpl = id => data.templates.find(x => x.id === id);
  const badge = (text, kind) => el("span", "hr-badge hr-" + kind, text);
  const managed = id => data.manager && id !== data.me;

  // ------------------------------------------------------------------ çerçeve
  function render() {
    clearInterval(tick);
    const page = el("div", "hr-page");
    const hero = el("section", "hr-hero");
    const txt = el("div", "hr-hero-text");
    txt.append(el("h1", "", t("İzin, vardiya ve mesai")), el("p", "", t("Haftalık vardiya planı, izin talepleri ve onayları, mesai giriş-çıkışı ile fazla mesai ve izin bakiyesi tek ekranda. Onaylı izinler randevu ve ev ziyareti planında otomatik dikkate alınır.")));
    const ctl = el("div", "hr-hero-ctl");
    if (data.role === "dealer" && data.branches.length > 1) {
      const s = sel([["", t("Tüm şubeler")], ...data.branches.map(b => [b.id, b.name])], data.branch);
      s.setAttribute("aria-label", t("Şube"));
      s.onchange = () => { pickBranch = s.value; store.set("branch", s.value); panel = null; load(); };
      ctl.append(field(t("Şube"), s, "hr-on-hero"));
    }
    const nav = el("div", "hr-week");
    const prev = btn("‹", "hr-icon", () => { week = addDays(week, -7); panel = null; load(); }); prev.setAttribute("aria-label", t("Önceki hafta"));
    const next = btn("›", "hr-icon", () => { week = addDays(week, 7); panel = null; load(); }); next.setAttribute("aria-label", t("Sonraki hafta"));
    const d = inp("date", week); d.setAttribute("aria-label", t("Hafta seçin"));
    d.onchange = () => { if (/^\d{4}-\d{2}-\d{2}$/.test(d.value)) { week = d.value; panel = null; load(); } };
    nav.append(prev, d, next);
    const thisWeek = addDays(data.today, -((new Date(data.today + "T12:00:00Z").getUTCDay() + 6) % 7));
    if (week !== thisWeek) nav.append(btn(t("Bu hafta"), "hr-mini", () => { week = data.today; load(); }));
    ctl.append(field(t("Hafta · {a} – {b}", { a: dayTxt(week), b: dayTxt(addDays(week, 6), { day: "numeric", month: "short", year: "numeric" }) }), nav, "hr-on-hero"));
    txt.append(ctl);
    hero.append(txt, statsView());
    page.append(hero);
    if (data.members.some(m => m.id === data.me)) page.append(clockCard());
    const tabs = el("div", "hr-tabs"); tabs.setAttribute("role", "tablist");
    const pend = data.manager ? data.requests.filter(r => r.status === "pending" && r.member !== data.me).length : 0;
    const list = [["plan", "Haftalık plan"], ["leave", pend ? t("İzin talepleri ({n})", { n: pend }) : "İzin talepleri"], ["clock", "Mesai kayıtları"], ["summary", "Özet ve izin bakiyesi"]];
    if (data.manager) list.push(["templates", "Vardiya şablonları"]);
    if (!list.some(([k]) => k === tab)) tab = "plan";
    for (const [k, l] of list) {
      const b = btn(t(l), "hr-tab" + (tab === k ? " is-on" : ""), () => { tab = k; store.set("tab", k); panel = null; render(); });
      b.setAttribute("role", "tab"); b.setAttribute("aria-selected", tab === k ? "true" : "false"); tabs.append(b);
    }
    page.append(tabs, tab === "leave" ? leaveView() : tab === "clock" ? clockView() : tab === "summary" ? summaryView() : tab === "templates" ? templatesView() : planView());
    root.replaceChildren(page);
  }

  function statsView() {
    const ids = Object.keys(data.summary);
    const sum = k => ids.reduce((a, id) => a + (data.summary[id][k] || 0), 0);
    const onLeaveToday = new Set(data.rows.filter(r => r.kind === "leave" && r.status === "approved" && r.starts.slice(0, 10) <= data.today && r.ends > data.today + " 00:00:00").map(r => r.member)).size;
    const pend = data.requests.filter(r => r.status === "pending").length;
    const own = data.summary[data.me];
    const stats = el("div", "hr-stats");
    const items = [[dur(sum("planned")), "Planlanan (hafta)"], [dur(sum("worked")), "Çalışılan (hafta)"], [dur(sum("overtime")), "Fazla mesai"],
      [String(pend), data.manager ? "Bekleyen talep" : "Bekleyen talebim"], [String(onLeaveToday), "Bugün izinli"]];
    if (own) items.push([t("{n} gün", { n: num(own.balance.remaining) }), "Yıllık izin kalanım"]);
    for (const [v, l] of items) { const c = el("div", "hr-stat"); c.append(el("b", "", v), el("span", "", t(l))); stats.append(c); }
    return stats;
  }

  function clockCard() {
    const card = el("section", "hr-clockcard" + (data.open ? " is-open" : ""));
    const info = el("div", "hr-clock-info");
    const live = el("strong", "hr-clock-live");
    if (data.open) {
      const upd = () => { live.textContent = dur((Date.now() / 1000 - data.open.in) / 60); };
      upd(); tick = setInterval(() => { if (!card.isConnected) clearInterval(tick); else upd(); }, 30000);
      info.append(el("span", "hr-dot"), el("span", "", t("Mesaidesiniz · giriş {time}", { time: clock(data.open.in) })), live);
      const brk = inp("number", "", { min: 0, max: 240, step: 5, placeholder: "0", inputMode: "numeric" });
      brk.setAttribute("aria-label", t("Mola (dakika)"));
      const out = btn(t("Mesaiyi bitir"), "hr-primary hr-out", () => run(out, "clock-out", { break: brk.value || 0 }, j => toast(t("Mesai kaydedildi: {d}", { d: dur(j.minutes) }))));
      const act = el("div", "hr-row"); act.append(field(t("Mola (dk)"), brk, "hr-break"), out);
      card.append(info, act, el("p", "hr-error"));
    } else {
      info.append(el("span", "hr-dot is-off"), el("span", "", t("Mesai dışındasınız")));
      const shift = data.rows.find(r => r.member === data.me && r.kind === "shift" && r.status === "approved" && r.starts.slice(0, 10) === data.today);
      if (shift) info.append(el("small", "hr-muted", t("Bugünkü vardiyanız {a}–{b}", { a: hhmm(shift.starts), b: hhmm(shift.ends) })));
      const go = btn(t("Mesaiye başla"), "hr-primary", () => run(go, "clock-in", {}, () => toast(t("Mesai başladı."))));
      card.append(info, go, el("p", "hr-error"));
    }
    return card;
  }

  // ------------------------------------------------------------------ haftalık plan
  function planView() {
    const col = el("div", "hr-col");
    if (data.manager && data.canWrite) {
      const bar = el("div", "hr-toolbar");
      bar.append(btn(t("Vardiya ekle"), "hr-primary", () => { panel = { type: "shift", member: data.members.find(m => managed(m.id))?.id || "", day: data.today >= week && data.today < addDays(week, 7) ? data.today : week }; render(); }),
        btn(t("Haftayı şablonla doldur"), "", () => { panel = { type: "fill" }; render(); }));
      const cp = btn(t("Önceki haftayı kopyala"), "", () => run(cp, "copy-week", { week, branch: data.branch }, j => toast(t("{a} vardiya kopyalandı, {b} çakışma atlandı.", { a: j.created, b: j.skipped }))));
      bar.append(cp, el("p", "hr-error"));
      const wrapBar = el("div", "hr-card hr-bar-card"); wrapBar.append(bar); col.append(wrapBar);
      if (panel) col.append(panel.type === "fill" ? fillPanel() : shiftPanel());
    }
    const card = el("section", "hr-card");
    card.append(el("h2", "", t("Haftalık plan")));
    if (!data.members.length) { card.append(el("p", "hr-muted", t("Etkin personel bulunamadı. Personeli Ayarlar › Ekip ve yetkiler bölümünden ekleyin."))); col.append(card); return col; }
    const wrap = el("div", "hr-grid-wrap");
    const grid = el("div", "hr-grid");
    grid.style.setProperty("--hr-cols", "7");
    grid.append(el("div", "hr-gh hr-gh-name", t("Personel")));
    for (let i = 0; i < 7; i++) {
      const d = addDays(week, i), h = el("div", "hr-gh" + (d === data.today ? " is-today" : "") + (data.holidays[d] ? " is-holiday" : ""));
      h.append(el("b", "", t(DAYS[i])), el("span", "", dayTxt(d)));
      if (data.holidays[d]) { const x = el("small", "", t(data.holidays[d])); h.title = t(data.holidays[d]); h.append(x); }
      grid.append(h);
    }
    for (const m of data.members) {
      const s = data.summary[m.id];
      const head = el("div", "hr-gn");
      head.append(el("strong", "", m.name));
      const sub = [m.branchName, s ? t("{a} / {b} sa", { a: num(s.planned / 60), b: num(s.limit / 60) }) : ""].filter(Boolean).join(" · ");
      head.append(el("small", s && s.planOver ? "hr-neg" : "hr-muted", sub));
      grid.append(head);
      for (let i = 0; i < 7; i++) {
        const d = addDays(week, i);
        const cell = el("div", "hr-gc" + (d === data.today ? " is-today" : "") + (data.holidays[d] ? " is-holiday" : ""));
        const items = data.rows.filter(r => r.member === m.id && r.starts.slice(0, 10) <= d && (r.ends > d + " 00:00:00") && (r.kind === "leave" || r.starts.slice(0, 10) === d));
        for (const r of items) cell.append(chip(r, d));
        if (managed(m.id) && data.canWrite && !items.some(r => r.kind === "leave" && r.status === "approved")) {
          const add = btn("+", "hr-add", () => { panel = { type: "shift", member: m.id, day: d }; render(); window.scrollTo({ top: 0, behavior: "smooth" }); });
          add.setAttribute("aria-label", t("{name} · {day} vardiya ekle", { name: m.name, day: dayTxt(d) })); cell.append(add);
        }
        grid.append(cell);
      }
    }
    wrap.append(grid); card.append(wrap);
    const legend = el("div", "hr-legend");
    for (const x of data.templates) { const s = el("span", "hr-leg"); const sw = el("i"); sw.style.background = x.color; s.append(sw, el("span", "", x.name + " " + x.start + "–" + x.end)); legend.append(s); }
    const lv = el("span", "hr-leg"); lv.append(el("i", "is-leave"), el("span", "", t("İzin"))); legend.append(lv);
    const pd = el("span", "hr-leg"); pd.append(el("i", "is-pending"), el("span", "", t("Onay bekleyen izin"))); legend.append(pd);
    card.append(legend);
    col.append(card);
    return col;
  }

  function chip(r, d) {
    const c = el("div", "hr-chip hr-chip-" + r.kind + (r.status === "pending" ? " is-pending" : ""));
    if (r.kind === "shift") {
      const x = tpl(r.template); if (x) c.style.setProperty("--hr-c", x.color);
      c.append(el("b", "", hhmm(r.starts) + "–" + hhmm(r.ends)));
      if (x) c.append(el("span", "", x.name));
      if (r.break) c.append(el("small", "", t("Mola {m} dk", { m: r.break })));
    } else {
      c.append(el("b", "", r.type ? t(data.leaveTypes[r.type] || "İzin") : t("İzinli")));
      if (r.status === "pending") c.append(el("small", "", t("Onay bekliyor")));
      else if (r.starts.slice(11, 16) === "13:00" || r.ends.slice(11, 16) === "13:00") c.append(el("small", "", t("Yarım gün")));
    }
    if (r.note) c.title = r.note;
    const canCancel = data.canWrite && ((managed(r.member) && (r.kind === "shift" || r.status === "approved")) || (r.member === data.me && r.status === "pending"));
    if (canCancel && (r.kind === "shift" || r.starts.slice(0, 10) === d)) {
      if (armed === "p" + r.id) {
        const box = el("div", "hr-rev");
        box.append(btn(t("İptal et"), "hr-mini hr-bad", e => run(e.currentTarget, "cancel", { id: r.id }, () => { armed = ""; toast(t("Kayıt iptal edildi.")); })), btn(t("Vazgeç"), "hr-mini hr-ghost", () => { armed = ""; render(); }), el("p", "hr-error"));
        c.append(box);
      } else {
        const x = btn("×", "hr-x", () => { armed = "p" + r.id; render(); }); x.setAttribute("aria-label", t("Kaydı iptal et")); c.append(x);
      }
    }
    return c;
  }

  function shiftPanel() {
    const f = el("form", "hr-card hr-panel"); f.noValidate = true;
    f.append(el("h2", "", t("Vardiya ekle")));
    const people = data.members.filter(m => managed(m.id));
    const who = sel(people.map(m => [m.id, m.name + (m.branchName ? " · " + m.branchName : "")]), panel.member);
    const day = inp("date", panel.day);
    const tp = sel([["", t("Özel saat")], ...data.templates.map(x => [x.id, x.name + " · " + x.start + "–" + x.end])], panel.template ?? (data.templates[0]?.id || ""));
    const st = inp("time", "09:00"), en = inp("time", "18:00"), br = inp("number", "60", { min: 0, max: 240, step: 5 });
    const note = inp("text", "", { maxLength: 240 });
    const custom = el("div", "hr-form-grid hr-custom");
    custom.append(field(t("Başlangıç"), st), field(t("Bitiş"), en), field(t("Mola (dk)"), br));
    const sync = () => { custom.hidden = !!tp.value; };
    tp.onchange = () => { panel.template = tp.value; sync(); }; sync();
    const grid = el("div", "hr-form-grid");
    grid.append(field(t("Personel"), who), field(t("Gün"), day), field(t("Vardiya"), tp), field(t("Not"), note, "hr-wide"));
    f.append(grid, custom, el("p", "hr-muted", t("Gece vardiyasında bitiş saati başlangıçtan küçükse ertesi güne geçer. Onaylı izin veya çakışan vardiya varsa kayıt yapılmaz.")));
    const ok = btn(t("Kaydet"), "hr-primary"); ok.type = "submit";
    const row = el("div", "hr-row"); row.append(ok, btn(t("Vazgeç"), "hr-ghost", () => { panel = null; render(); }));
    f.append(row, el("p", "hr-error"));
    f.onsubmit = e => { e.preventDefault(); const body = { req: panel.req ||= rid(), member: who.value, day: day.value, template: tp.value, note: note.value }; if (!tp.value) Object.assign(body, { start: st.value, end: en.value, break: br.value || 0 }); run(ok, "shift", body, () => { panel = null; toast(t("Vardiya eklendi.")); }); };
    return f;
  }

  function fillPanel() {
    const f = el("form", "hr-card hr-panel"); f.noValidate = true;
    f.append(el("h2", "", t("Haftayı şablonla doldur")));
    if (!data.templates.length) {
      f.append(el("p", "hr-muted", t("Önce bir vardiya şablonu tanımlayın.")), btn(t("Vardiya şablonlarına git"), "hr-primary", () => { tab = "templates"; panel = null; render(); }));
      return f;
    }
    const who = sel(data.members.filter(m => managed(m.id)).map(m => [m.id, m.name]), "");
    const tp = sel(data.templates.map(x => [x.id, x.name + " · " + x.start + "–" + x.end]), data.templates[0].id);
    const days = el("fieldset", "hr-days"); days.append(el("legend", "", t("Günler")));
    const boxes = [];
    for (let i = 0; i < 7; i++) {
      const c = inp("checkbox"); c.value = String(i + 1); c.checked = i < 5; boxes.push(c);
      const l = el("label", "hr-check"); l.append(c, el("span", "", t(DAY_LONG[i]) + " " + dayTxt(addDays(week, i)))); days.append(l);
    }
    const grid = el("div", "hr-form-grid"); grid.append(field(t("Personel"), who), field(t("Vardiya"), tp));
    f.append(grid, days, el("p", "hr-muted", t("Resmî tatiller, izinli günler ve çakışan vardiyalar atlanır.")));
    const ok = btn(t("Uygula"), "hr-primary"); ok.type = "submit";
    const row = el("div", "hr-row"); row.append(ok, btn(t("Vazgeç"), "hr-ghost", () => { panel = null; render(); }));
    f.append(row, el("p", "hr-error"));
    f.onsubmit = e => { e.preventDefault(); run(ok, "shift-week", { member: who.value, week, template: tp.value, days: boxes.filter(b => b.checked).map(b => +b.value) }, j => { panel = null; toast(t("{a} vardiya eklendi, {b} gün atlandı.", { a: j.created, b: j.skipped.length })); }); };
    return f;
  }

  // ------------------------------------------------------------------ izin talepleri
  function leaveView() {
    const col = el("div", "hr-col");
    if (data.canWrite && (data.members.some(m => m.id === data.me) || data.manager)) col.append(leaveForm());
    if (data.manager) {
      const card = el("section", "hr-card");
      card.append(el("h2", "", t("Onay bekleyen talepler")));
      const list = data.requests.filter(r => r.status === "pending" && r.member !== data.me);
      if (!list.length) card.append(el("p", "hr-muted", t("Bekleyen izin talebi yok.")));
      for (const r of list) card.append(requestRow(r, true));
      col.append(card);
    }
    const mine = data.requests.filter(r => r.member === data.me);
    if (data.members.some(m => m.id === data.me)) {
      const card = el("section", "hr-card");
      card.append(el("h2", "", t("Taleplerim")));
      if (!mine.length) card.append(el("p", "hr-muted", t("Henüz izin talebiniz yok.")));
      for (const r of mine) card.append(requestRow(r, false));
      col.append(card);
    }
    return col;
  }

  function leaveForm() {
    const f = el("form", "hr-card hr-panel"); f.noValidate = true;
    f.append(el("h2", "", data.manager ? t("İzin gir veya talep et") : t("İzin talebi")));
    const people = [...(data.members.some(m => m.id === data.me) ? [[data.me, t("Kendim")]] : []), ...data.members.filter(m => managed(m.id)).map(m => [m.id, m.name + (m.branchName ? " · " + m.branchName : "")])];
    const who = sel(people, people[0]?.[0] || "");
    const type = sel(Object.entries(data.leaveTypes).map(([k, v]) => [k, t(v)]), "annual");
    const from = inp("date", data.today), to = inp("date", data.today);
    const half = sel([["", t("Tam gün")], ["am", t("Öğleden önce (yarım gün)")], ["pm", t("Öğleden sonra (yarım gün)")]], "");
    const note = inp("text", "", { maxLength: 240 });
    const force = inp("checkbox"); const forceL = el("label", "hr-check"); forceL.append(force, el("span", "", t("Bakiye yetersiz olsa da kaydet (yönetici)")));
    const info = el("p", "hr-muted");
    const upd = () => {
      if (to.value < from.value) to.value = from.value;
      half.disabled = from.value !== to.value; if (half.disabled) half.value = "";
      const s = data.summary[who.value];
      forceL.hidden = !(data.manager && who.value !== data.me && type.value === "annual");
      info.textContent = s && type.value === "annual" ? t("Yıllık izin: hak {a} + devreden {c} gün · kullanılan {u} · bekleyen {p} · kalan {r} gün", { a: num(s.balance.entitled), c: num(s.balance.carry), u: num(s.balance.used), p: num(s.balance.pending), r: num(s.balance.remaining) }) : "";
    };
    for (const x of [who, type, from, to]) x.onchange = upd;
    const grid = el("div", "hr-form-grid");
    grid.append(field(t("Personel"), who), field(t("İzin türü"), type), field(t("Başlangıç"), from), field(t("Bitiş (dahil)"), to), field(t("Süre"), half), field(t("Açıklama"), note, "hr-wide"));
    if (people.length < 2 && people[0]?.[0] === data.me) grid.firstChild.hidden = true;
    f.append(grid, info, forceL, el("p", "hr-muted", t("İzin günleri personelin çalışma günlerine göre sayılır; Pazar ve resmî tatiller düşülür. Yönetici başkası için girdiğinde izin doğrudan onaylanır, o aralıktaki vardiyalar iptal edilir.")));
    const ok = btn(t("Gönder"), "hr-primary"); ok.type = "submit";
    const row = el("div", "hr-row"); row.append(ok);
    f.append(row, el("p", "hr-error"));
    let req = rid();
    f.onsubmit = e => { e.preventDefault(); run(ok, "leave", { req, member: who.value, type: type.value, from: from.value, to: to.value, half: half.value, note: note.value, force: force.checked }, j => { req = rid(); toast(j.status === "approved" ? t("İzin kaydedildi ({d} gün).", { d: num(j.days) }) : t("İzin talebiniz yöneticinize iletildi ({d} gün).", { d: num(j.days) })); }); };
    upd();
    return f;
  }

  function requestRow(r, deciding) {
    const row = el("article", "hr-req");
    const head = el("div", "hr-req-head");
    head.append(el("strong", "", deciding ? mName(r.member) : t(data.leaveTypes[r.type] || "İzin")), badge(t(STATUS[r.status] || r.status), r.status));
    const d1 = r.starts.slice(0, 10), d2 = r.ends.slice(11, 16) === "00:00" ? addDays(r.ends.slice(0, 10), -1) : r.ends.slice(0, 10);
    const range = d1 >= d2 ? dayTxt(d1, { day: "numeric", month: "long", year: "numeric" }) : dayTxt(d1, { day: "numeric", month: "short" }) + " – " + dayTxt(d2, { day: "numeric", month: "short", year: "numeric" });
    const meta = [deciding ? t(data.leaveTypes[r.type] || "İzin") : "", range, t("{n} iş günü", { n: num(r.days) })].filter(Boolean).join(" · ");
    row.append(head, el("p", "", meta));
    if (r.note) row.append(el("p", "hr-muted", t("Açıklama: {n}", { n: r.note })));
    if (r.decision) row.append(el("p", r.status === "declined" ? "hr-neg" : "hr-muted", t("Yönetici notu: {n}", { n: r.decision }) + (r.by ? " — " + r.by : "")));
    if (deciding && data.summary[r.member] && r.type === "annual") { const b = data.summary[r.member].balance; row.append(el("p", "hr-muted", t("Yıllık izin kalan {r} gün (bekleyenler dahil)", { r: num(b.remaining) }))); }
    const act = el("div", "hr-row");
    if (deciding && data.canWrite) {
      if (armed === "d" + r.id) {
        const note = inp("text", "", { maxLength: 240, placeholder: t("Reddetme nedeni") }); note.setAttribute("aria-label", t("Reddetme nedeni"));
        const box = el("div", "hr-rev");
        box.append(note, btn(t("Reddet"), "hr-mini hr-bad", e => run(e.currentTarget, "decide", { id: r.id, decision: "decline", note: note.value }, () => { armed = ""; toast(t("Talep reddedildi.")); })), btn(t("Vazgeç"), "hr-mini hr-ghost", () => { armed = ""; render(); }), el("p", "hr-error"));
        act.append(box);
      } else {
        const ok = btn(t("Onayla"), "hr-mini hr-primary", () => run(ok, "decide", { id: r.id, decision: "approve" }, j => toast(j.cancelledShifts ? t("İzin onaylandı; {n} vardiya iptal edildi.", { n: j.cancelledShifts }) : t("İzin onaylandı."))));
        act.append(ok, btn(t("Reddet"), "hr-mini hr-bad", () => { armed = "d" + r.id; render(); }));
      }
    } else if (r.status === "pending" && data.canWrite) {
      act.append(btn(t("Talebi geri çek"), "hr-mini hr-bad", e => run(e.currentTarget, "cancel", { id: r.id }, () => toast(t("Talep geri çekildi.")))));
    }
    row.append(act, el("p", "hr-error"));
    return row;
  }

  // ------------------------------------------------------------------ mesai kayıtları
  function clockView() {
    const col = el("div", "hr-col");
    if (data.manager && data.canWrite && editClock) col.append(clockForm());
    const card = el("section", "hr-card");
    const head = el("div", "hr-card-head");
    head.append(el("h2", "", t("Mesai kayıtları · {a} – {b}", { a: dayTxt(week), b: dayTxt(addDays(week, 6)) })));
    if (data.manager && data.canWrite && data.members.some(m => managed(m.id))) head.append(btn(t("Elle mesai ekle"), "hr-primary", () => { editClock = {}; render(); }));
    card.append(head);
    const rows = [...data.clocks].sort((a, b) => b.in - a.in);
    if (!rows.length) card.append(el("p", "hr-muted", t("Bu hafta mesai kaydı yok.")));
    else {
      const wrap = el("div", "hr-table-wrap"), table = el("table", "hr-table");
      const head2 = el("tr"); for (const h of ["Personel", "Gün", "Giriş", "Çıkış", "Mola", "Net süre", "Kaynak", ""]) head2.append(el("th", ["Mola", "Net süre"].includes(h) ? "hr-num" : "", t(h)));
      table.appendChild(el("thead")).append(head2);
      const body = el("tbody");
      for (const c of rows) {
        const tr_ = el("tr");
        const net = Math.max(0, ((c.out ?? data.now) - c.in) / 60 - c.break);
        tr_.append(el("td", "hr-strong", mName(c.member)), el("td", "", dayTxt(c.day, { weekday: "short", day: "numeric", month: "short" })), el("td", "", clock(c.in)),
          el("td", "", c.out ? clock(c.out) : t("Devam ediyor")), el("td", "hr-num", c.break ? t("{m} dk", { m: c.break }) : "—"), el("td", "hr-num", dur(net)));
        const src = el("td"); src.append(badge(c.source === "manager" ? t("Düzeltildi") : t("Personel"), c.source === "manager" ? "pending" : "approved")); if (c.note) src.title = c.note; tr_.append(src);
        const a = el("td", "hr-actions");
        if (data.manager && data.canWrite && managed(c.member)) {
          a.append(btn(t("Düzelt"), "hr-mini", () => { editClock = c; render(); window.scrollTo({ top: 0, behavior: "smooth" }); }));
          if (armed === "c" + c.id) {
            const reason = inp("text", "", { maxLength: 240, placeholder: t("Silme nedeni") }); reason.setAttribute("aria-label", t("Silme nedeni"));
            const box = el("div", "hr-rev");
            box.append(reason, btn(t("Sil"), "hr-mini hr-bad", e => run(e.currentTarget, "clock-delete", { id: c.id, note: reason.value }, () => { armed = ""; toast(t("Mesai kaydı silindi.")); })), btn(t("Vazgeç"), "hr-mini hr-ghost", () => { armed = ""; render(); }), el("p", "hr-error"));
            a.append(box);
          } else a.append(btn(t("Sil"), "hr-mini hr-bad", () => { armed = "c" + c.id; render(); }));
        }
        tr_.append(a); body.append(tr_);
      }
      table.append(body); wrap.append(table); card.append(wrap);
    }
    card.append(el("p", "hr-muted", t("Personel mesaiye giriş ve çıkışı bu sayfanın üstündeki düğmeyle yapar. Unutulan çıkış veya hatalı kayıtları yönetici nedeniyle birlikte düzeltir; her düzeltme geçmişte saklanır.")));
    col.append(card);
    return col;
  }

  function clockForm() {
    const c = editClock;
    const f = el("form", "hr-card hr-panel"); f.noValidate = true;
    f.append(el("h2", "", c.id ? t("Mesai kaydını düzelt") : t("Elle mesai ekle")));
    const who = sel(data.members.filter(m => managed(m.id)).map(m => [m.id, m.name]), c.member || "");
    who.disabled = !!c.id;
    const nowLocal = localInput(data.now);
    const ins = inp("datetime-local", c.in ? localInput(c.in) : nowLocal.slice(0, 11) + "09:00");
    const outs = inp("datetime-local", c.out ? localInput(c.out) : (c.id ? "" : nowLocal.slice(0, 11) + "18:00"));
    const br = inp("number", String(c.break ?? 60), { min: 0, max: 240, step: 5 });
    const note = inp("text", "", { maxLength: 240, placeholder: t("ör. Çıkış unutulmuş, kamera kaydına göre düzeltildi") });
    const grid = el("div", "hr-form-grid");
    grid.append(field(t("Personel"), who), field(t("Giriş"), ins), field(t("Çıkış"), outs), field(t("Mola (dk)"), br), field(t("Düzeltme nedeni (zorunlu)"), note, "hr-wide"));
    f.append(grid);
    const ok = btn(t("Kaydet"), "hr-primary"); ok.type = "submit";
    const row = el("div", "hr-row"); row.append(ok, btn(t("Vazgeç"), "hr-ghost", () => { editClock = null; render(); }));
    f.append(row, el("p", "hr-error"));
    f.onsubmit = e => { e.preventDefault(); run(ok, "clock-edit", { id: c.id || "", member: who.value, in: ins.value, out: outs.value, break: br.value || 0, note: note.value }, () => { editClock = null; toast(t("Mesai kaydı güncellendi.")); }); };
    return f;
  }

  // ------------------------------------------------------------------ özet ve bakiye
  function summaryView() {
    const col = el("div", "hr-col");
    if (editProfile && data.manager) col.append(profileForm(editProfile));
    const card = el("section", "hr-card");
    card.append(el("h2", "", t("Haftalık özet ve izin bakiyesi")));
    const ids = Object.keys(data.summary);
    if (!ids.length) { card.append(el("p", "hr-muted", t("Gösterilecek personel yok."))); col.append(card); return col; }
    const wrap = el("div", "hr-table-wrap"), table = el("table", "hr-table");
    const H = ["Personel", "Planlanan", "Çalışılan", "Fazla mesai", "Yıllık fazla mesai", "Geç kalma", "Devamsızlık", "İzin (hafta)", "Yıllık izin hakkı", "Kullanılan", "Bekleyen", "Kalan", ""];
    const NUMS = new Set(H.slice(1, 12));
    const hr_ = el("tr"); for (const h of H) hr_.append(el("th", NUMS.has(h) ? "hr-num" : "", t(h)));
    table.appendChild(el("thead")).append(hr_);
    const body = el("tbody");
    for (const id of ids) {
      const s = data.summary[id], b = s.balance, tr_ = el("tr");
      const name = el("td", "hr-strong"); name.append(el("span", "", mName(id)));
      if (s.profile.hire) name.append(el("small", "hr-muted hr-block", t("İşe giriş {d} · {y} yıl", { d: dayTxt(s.profile.hire, { day: "numeric", month: "short", year: "numeric" }), y: b.years ?? 0 })));
      tr_.append(name, el("td", "hr-num" + (s.planOver ? " hr-neg" : ""), dur(s.planned)), el("td", "hr-num", dur(s.worked)), el("td", "hr-num" + (s.overtime ? " hr-warn-txt" : ""), s.overtime ? dur(s.overtime) : "—"));
      const yo = el("td", "hr-num"); const pct = Math.min(100, Math.round(s.yearOvertime / 60 / data.yearCap * 100));
      yo.append(el("span", pct >= 90 ? "hr-neg" : "", t("{h} / {c} sa", { h: num(s.yearOvertime / 60), c: data.yearCap })));
      const bar = el("span", "hr-meter"); const fill = el("i"); fill.style.width = pct + "%"; if (pct >= 90) fill.className = "is-high"; bar.append(fill); yo.append(bar); tr_.append(yo);
      tr_.append(el("td", "hr-num" + (s.late ? " hr-warn-txt" : ""), s.late ? String(s.late) : "—"));
      const ab = el("td", "hr-num" + (s.absent.length ? " hr-neg" : ""), s.absent.length ? String(s.absent.length) : "—"); if (s.absent.length) ab.title = s.absent.map(d => dayTxt(d)).join(", "); tr_.append(ab);
      tr_.append(el("td", "hr-num", s.leaveDays ? num(s.leaveDays) : "—"), el("td", "hr-num", num(b.entitled + b.carry) + (b.basis === "manual" ? " *" : "")), el("td", "hr-num", num(b.used)),
        el("td", "hr-num", b.pending ? num(b.pending) : "—"), el("td", "hr-num hr-strong" + (b.remaining < 0 ? " hr-neg" : ""), num(b.remaining)));
      const a = el("td", "hr-actions");
      if (data.manager && data.canWrite && (managed(id) || data.role === "dealer")) a.append(btn(t("İK bilgileri"), "hr-mini", () => { editProfile = id; render(); window.scrollTo({ top: 0, behavior: "smooth" }); }));
      tr_.append(a); body.append(tr_);
    }
    table.append(body); wrap.append(table); card.append(wrap);
    card.append(el("p", "hr-muted", t("Yıllık izin hakkı İş Kanunu'na göre kıdemden hesaplanır: 1–5 yıl 14, 5–15 yıl 20, 15 yıl ve üzeri 26 iş günü (* elle belirlenmiş). Fazla mesai, haftalık çalışma süresini aşan kısımdır; yıllık yasal üst sınır {c} saattir. Geç kalma: vardiya başlangıcından {m} dakikadan sonra giriş.", { c: data.yearCap, m: data.lateMin })));
    col.append(card);
    return col;
  }

  function profileForm(id) {
    const s = data.summary[id], p = s.profile;
    const f = el("form", "hr-card hr-panel"); f.noValidate = true;
    f.append(el("h2", "", t("İK bilgileri · {name}", { name: mName(id) })));
    const hire = inp("date", p.hire || "", { max: data.today });
    const weekly = inp("number", String(p.weekly), { min: 1, max: 60, step: 1 });
    const annual = inp("number", p.annual ?? "", { min: 0, max: 60, step: 1, placeholder: t("Kıdemden otomatik") });
    const carry = inp("number", String(p.carry || 0), { min: 0, max: 120, step: 0.5 });
    const days = el("fieldset", "hr-days"); days.append(el("legend", "", t("Çalışma günleri")));
    const boxes = [];
    for (let i = 0; i < 7; i++) { const c = inp("checkbox"); c.value = String(i + 1); c.checked = p.workdays.includes(i + 1); boxes.push(c); const l = el("label", "hr-check"); l.append(c, el("span", "", t(DAY_LONG[i]))); days.append(l); }
    const grid = el("div", "hr-form-grid");
    grid.append(field(t("İşe başlama tarihi"), hire), field(t("Haftalık çalışma (saat)"), weekly), field(t("Yıllık izin günü (boşsa kıdemden)"), annual), field(t("Önceki yıldan devreden (gün)"), carry));
    f.append(grid, days);
    const ok = btn(t("Kaydet"), "hr-primary"); ok.type = "submit";
    const row = el("div", "hr-row"); row.append(ok, btn(t("Vazgeç"), "hr-ghost", () => { editProfile = ""; render(); }));
    f.append(row, el("p", "hr-error"));
    f.onsubmit = e => { e.preventDefault(); run(ok, "profile", { member: id, hire: hire.value, weekly: weekly.value, annual: annual.value, carry: carry.value, workdays: boxes.filter(b => b.checked).map(b => +b.value) }, () => { editProfile = ""; toast(t("İK bilgileri kaydedildi.")); }); };
    return f;
  }

  // ------------------------------------------------------------------ vardiya şablonları
  function templatesView() {
    const col = el("div", "hr-col");
    const card = el("section", "hr-card");
    const head = el("div", "hr-card-head");
    head.append(el("h2", "", t("Vardiya şablonları")));
    if (data.canWrite) head.append(btn(t("Yeni şablon"), "hr-primary", () => { editTpl = {}; render(); }));
    card.append(head);
    if (editTpl) card.append(tplForm());
    if (!data.templates.length && !editTpl) {
      card.append(el("p", "hr-muted", t("Sık kullandığınız vardiyaları şablon olarak tanımlayın; planı tek tıkla doldurun.")));
      if (data.canWrite) {
        const b = btn(t("Önerilen şablonları ekle"), "hr-primary", async () => {
          b.disabled = true;
          try { for (const [name, start, end, br, color] of SUGGESTED) await send("template", { name: t(name), start, end, break: br, color }); toast(t("Şablonlar eklendi.")); }
          catch (e) { toast(e.message); }
          await load();
        });
        card.append(b);
      }
    }
    for (const x of data.templates) {
      const row = el("div", "hr-tpl");
      const sw = el("i", "hr-sw"); sw.style.background = x.color;
      const info = el("div", "hr-tpl-info");
      const [sh, sm] = x.start.split(":").map(Number), [eh, em] = x.end.split(":").map(Number);
      let len = (eh * 60 + em) - (sh * 60 + sm); if (len <= 0) len += 1440;
      info.append(el("strong", "", x.name), el("small", "hr-muted", x.start + "–" + x.end + " · " + t("Mola {m} dk", { m: x.break }) + " · " + t("Net {d}", { d: dur(len - x.break) })));
      const act = el("div", "hr-row");
      if (data.canWrite) {
        act.append(btn(t("Düzenle"), "hr-mini", () => { editTpl = x; render(); }));
        if (armed === "t" + x.id) {
          act.append(btn(t("Kaldır"), "hr-mini hr-bad", e => run(e.currentTarget, "template-delete", { id: x.id }, () => { armed = ""; toast(t("Şablon kaldırıldı.")); })), btn(t("Vazgeç"), "hr-mini hr-ghost", () => { armed = ""; render(); }));
        } else act.append(btn(t("Kaldır"), "hr-mini hr-bad", () => { armed = "t" + x.id; render(); }));
      }
      row.append(sw, info, act, el("p", "hr-error"));
      card.append(row);
    }
    card.append(el("p", "hr-muted", t("Şablonu kaldırmak geçmiş vardiyaları değiştirmez.")));
    col.append(card);
    return col;
  }

  function tplForm() {
    const x = editTpl;
    const f = el("form", "hr-panel hr-inner"); f.noValidate = true;
    const name = inp("text", x.name || "", { maxLength: 40, required: true });
    const st = inp("time", x.start || "09:00"), en = inp("time", x.end || "18:00");
    const br = inp("number", String(x.break ?? 60), { min: 0, max: 240, step: 5 });
    const sort = inp("number", String(x.sort ?? 0), { min: -99, max: 99, step: 1 });
    let color = x.color || data.colors[0];
    const sws = el("div", "hr-swatches"); sws.setAttribute("role", "radiogroup"); sws.setAttribute("aria-label", t("Renk"));
    const paint = () => { for (const b of sws.children) b.setAttribute("aria-checked", b.dataset.c === color ? "true" : "false"); };
    for (const c of data.colors) { const b = btn("", "hr-swatch", () => { color = c; paint(); }); b.dataset.c = c; b.style.background = c; b.setAttribute("role", "radio"); b.setAttribute("aria-label", c); sws.append(b); }
    paint();
    const grid = el("div", "hr-form-grid");
    grid.append(field(t("Şablon adı"), name), field(t("Başlangıç"), st), field(t("Bitiş"), en), field(t("Mola (dk)"), br), field(t("Sıra"), sort));
    const cf = el("div", "hr-field"); cf.append(el("span", "", t("Renk")), sws);
    f.append(grid, cf);
    const ok = btn(t("Kaydet"), "hr-primary"); ok.type = "submit";
    const row = el("div", "hr-row"); row.append(ok, btn(t("Vazgeç"), "hr-ghost", () => { editTpl = null; render(); }));
    f.append(row, el("p", "hr-error"));
    f.onsubmit = e => { e.preventDefault(); run(ok, "template", { id: x.id || "", name: name.value, start: st.value, end: en.value, break: br.value || 0, sort: sort.value || 0, color }, () => { editTpl = null; toast(t("Şablon kaydedildi.")); }); };
    return f;
  }

  root.replaceChildren(el("p", "hr-muted", t("Yükleniyor…")));
  load();
}
