// HBS / TARBİL eşitleme (Ürün ve Stok sayfasının üstünde açılır kapanır panel).
// 1) Bildirim listesi: Bakanlığa (HBS) düşülmesi gereken aşı ve reçeteler "Bekliyor / Gönderiliyor / Gönderildi / Kontrol edin"
//    durumlarıyla tek listede. Durum, Bakanlık köprüsü işinden ya da kullanıcının "Gönderildi" işaretinden gelir.
// 2) Stok eşitleme: HBS'deki stok miktarları (elle ya da HBS listesinden yapıştırarak) VetZimo stoğuyla karşılaştırılır;
//    farklar mevcut "Stok kontrol → Sayım" penceresine aktarılır, kullanıcı gözden geçirip işler.
// Dış servise hiçbir veri gönderilmez. Metinler Türkçe anahtardır; ui-copy.js seçili dile çevirir.

const STORE = "vz.hbs.open";
const ICON = {
  vaccine: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 2l5 5-2 2-1-1-7.5 7.5L9 16l-4 4-1-1 4-4-.5-2.5L15 5l-1-1zM12 9l3 3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  prescription: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
};
const JOB = {queued: ["sending", "Gönderiliyor"], claimed: ["sending", "Gönderiliyor"], done: ["sent", "Gönderildi"], uncertain: ["check", "Kontrol edin"], error: ["check", "Hata"]};
const norm = s => String(s || "").toLocaleLowerCase("tr").replace(/[^\p{L}\p{N}]+/gu, " ").trim();

function el(tag, props = {}, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (v == null || v === false) continue;
    if (k === "text") n.textContent = v; else if (k === "html") n.innerHTML = v;
    else if (k === "class") n.className = v; else if (k.startsWith("data-") || k.startsWith("aria-") || k === "role" || k === "title") n.setAttribute(k, v === true ? "" : v);
    else n[k] = v;
  }
  for (const c of kids) if (c != null && c !== false) n.append(c);
  return n;
}

// Bildirim satırları: aşılar (uygulanmış) ve reçeteler; bağlı Bakanlık köprüsü işi varsa onun durumu esas alınır.
export function reportItems({vaccines, prescriptions, jobs = [], since}) {
  const byRec = new Map();
  for (const j of jobs) if (j.status !== "cancelled") for (const r of j.records || []) {
    const k = j.kind + ":" + r, prev = byRec.get(k);
    if (!prev || (j.updated || j.created || 0) > (prev.updated || prev.created || 0)) byRec.set(k, j);
  }
  const out = [];
  const push = (kind, r, date, label, batch) => {
    if (!date || date < since) return;
    const job = byRec.get(kind + ":" + r.id), mark = r.hbsSent ? {at: r.hbsSent, no: r.hbsNo || "", by: r.hbsBy || ""} : null;
    let state = "wait", stateText = "Bekliyor";
    if (mark) { state = "sent"; stateText = "Gönderildi"; }
    else if (job && JOB[job.status]) [state, stateText] = JOB[job.status];
    out.push({kind, id: r.id, rec: r, date, label, batch, patient: r.patient, state, stateText, mark, job});
  };
  for (const v of vaccines) push("vaccine", v, String(v.done || v.date || "").slice(0, 10), v.title || v.vaccine || "Aşı", v.batch || "");
  for (const p of prescriptions) push("prescription", p, String(p.date || "").slice(0, 10), [p.drug, p.dose].filter(Boolean).join(" · ") || "Reçete", p.batch || "");
  return out.sort((a, b) => b.date.localeCompare(a.date) || a.kind.localeCompare(b.kind));
}

// HBS stok listesinden yapıştırılan metni ürünlerle eşleştirir: önce Tarbil seri no / lot / barkod, sonra ad.
export function matchPaste(text, products) {
  const found = new Map(), unknown = [];
  for (const raw of String(text || "").split(/\r?\n/)) {
    const line = raw.trim(); if (!line) continue;
    const nums = line.match(/\d+(?:[.,]\d+)?/g); if (!nums) continue;
    const qty = Number(nums[nums.length - 1].replace(",", ".")); if (!Number.isFinite(qty) || qty < 0) continue;
    const low = norm(line);
    let hit = products.find(p => [p.registrySerial, p.batch, p.barcode].some(c => c && String(c).length >= 4 && line.includes(String(c))));
    if (!hit) {
      const cand = products.filter(p => { const n = norm(p.name); return n.length >= 3 && low.includes(n); }).sort((a, b) => norm(b.name).length - norm(a.name).length);
      hit = cand[0];
    }
    if (hit) found.set(hit.id, (found.get(hit.id) || 0) + Math.round(qty)); else unknown.push(line.slice(0, 80));
  }
  return {found, unknown};
}

export function mountHbs(root, ctx) {
  const tr = ctx.tr || (s => s);
  const ui = {tab: "list", filter: "wait", kind: "", days: 30, sel: new Set(), edit: null, hbs: new Map(), onlyDiff: false, q: "", note: "", jobs: [], busy: false};
  if (!document.querySelector("link[data-hbs-sync]")) document.head.append(el("link", {rel: "stylesheet", href: new URL("./hbs-sync.css?v=1", import.meta.url).href, "data-hbs-sync": true}));
  if (ctx.jobs) ctx.jobs().then(j => { ui.jobs = j || []; draw(); }).catch(() => {});

  const products = () => ctx.products().filter(p => p.track !== "Hayır" && p.category !== "Hizmet");
  const since = () => { const d = new Date(ctx.today() + "T12:00:00"); d.setDate(d.getDate() - ui.days); return d.toISOString().slice(0, 10); };
  const items = () => reportItems({vaccines: ctx.vaccines(), prescriptions: ctx.prescriptions(), jobs: ui.jobs, since: since()});
  const hbsQty = p => ui.hbs.has(p.id) ? ui.hbs.get(p.id) : (p.hbsStock !== undefined && p.hbsStock !== "" ? Number(p.hbsStock) : null);
  const ageDays = d => Math.max(0, Math.round((new Date(ctx.today() + "T12:00:00") - new Date(d + "T12:00:00")) / 864e5));

  function chip(cls, text) { return el("span", {class: "hb-chip " + cls, text}); }

  function summary(all, diffs) {
    const wait = all.filter(i => i.state === "wait" || i.state === "check").length, sent = all.filter(i => i.state === "sent").length;
    const s = el("summary", {class: "hb-sum"});
    s.append(el("span", {class: "hb-sum-ic", html: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h11M4 12h7M4 17h11M17 5l3 3-3 3M20 8h-6M17 13l3 3-3 3M20 16h-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>'}),
      el("span", {class: "hb-sum-t"}, el("strong", {text: "HBS / TARBİL eşitleme"}), el("small", {text: "Bakanlığa düşülecek aşı ve reçeteler, HBS stok karşılaştırması"})),
      el("span", {class: "hb-sum-chips"}, chip("wait", `Bekliyor ${wait}`), chip("sent", `Gönderildi ${sent}`), diffs ? chip("diff", `Stok farkı ${diffs}`) : null));
    return s;
  }

  function tabs() {
    const t = el("div", {class: "hb-tabs", role: "tablist"});
    for (const [k, l] of [["list", "Bildirim listesi"], ["stock", "Stok eşitleme"]]) {
      const b = el("button", {type: "button", role: "tab", text: l, "aria-selected": String(ui.tab === k)});
      b.addEventListener("click", () => { ui.tab = k; ui.edit = null; draw(); });
      t.append(b);
    }
    return t;
  }

  async function mark(list, sent, no) {
    if (ui.busy || !list.length) return;
    ui.busy = true;
    try {
      await ctx.saveMarks(list.map(i => ({coll: i.kind === "vaccine" ? "followups" : "prescriptions", id: i.id, hbs: sent ? {at: ctx.today(), no: String(no || "").trim().slice(0, 60), by: String(ctx.user() || "").slice(0, 80)} : null})),
        sent ? "HBS bildirimi gönderildi olarak işaretlendi" : "HBS bildirim işareti geri alındı");
      ui.sel.clear(); ui.edit = null;
      ctx.toast(tr(sent ? "Gönderildi olarak işaretlendi." : "Bekliyor durumuna alındı."));
    } catch (e) { ctx.toast(e.message || tr("Kaydedilemedi.")); }
    finally { ui.busy = false; draw(); }
  }

  function listView(all) {
    const box = el("div", {class: "hb-list"});
    const bar = el("div", {class: "hb-bar"});
    const seg = el("div", {class: "hb-seg", role: "group", "aria-label": "Durum"});
    for (const [k, l] of [["wait", "Bekliyor"], ["sent", "Gönderildi"], ["", "Tümü"]]) {
      const b = el("button", {type: "button", text: l, "aria-pressed": String(ui.filter === k)});
      b.addEventListener("click", () => { ui.filter = k; ui.sel.clear(); draw(); });
      seg.append(b);
    }
    const kind = el("select", {"aria-label": "Tür"});
    for (const [k, l] of [["", "Aşı ve reçete"], ["vaccine", "Aşılar"], ["prescription", "Reçeteler"]]) kind.append(el("option", {value: k, text: l, selected: ui.kind === k}));
    kind.addEventListener("change", () => { ui.kind = kind.value; draw(); });
    const days = el("select", {"aria-label": "Dönem"});
    for (const d of [7, 30, 90]) days.append(el("option", {value: d, text: `Son ${d} gün`, selected: ui.days === d}));
    days.addEventListener("change", () => { ui.days = Number(days.value); ui.sel.clear(); draw(); });
    bar.append(seg, kind, days);
    box.append(bar);

    const rows = all.filter(i => (!ui.kind || i.kind === ui.kind) && (!ui.filter || (ui.filter === "wait" ? i.state !== "sent" : i.state === "sent")));
    if (ctx.canWrite && ui.filter !== "sent" && rows.some(i => i.state === "wait" || i.state === "check")) {
      const bulk = el("div", {class: "hb-bulk"});
      const all2 = el("input", {type: "checkbox", "aria-label": "Tümünü seç"});
      const selectable = rows.filter(i => i.state !== "sending");
      all2.checked = selectable.length > 0 && selectable.every(i => ui.sel.has(i.kind + ":" + i.id));
      all2.addEventListener("change", () => { for (const i of selectable) all2.checked ? ui.sel.add(i.kind + ":" + i.id) : ui.sel.delete(i.kind + ":" + i.id); draw(); });
      const n = selectable.filter(i => ui.sel.has(i.kind + ":" + i.id)).length;
      const go = el("button", {type: "button", class: "button small primary", text: `Seçilenleri gönderildi işaretle (${n})`, disabled: !n || ui.busy});
      go.addEventListener("click", () => mark(selectable.filter(i => ui.sel.has(i.kind + ":" + i.id)), true, ""));
      bulk.append(el("label", {class: "hb-all"}, all2, el("span", {text: "Tümünü seç"})), go);
      box.append(bulk);
    }
    if (!rows.length) {
      box.append(el("p", {class: "hb-empty", text: ui.filter === "wait" ? "Bu dönemde Bakanlığa düşülmeyi bekleyen kayıt yok." : "Bu dönemde kayıt yok."}));
      return box;
    }
    const ul = el("ul", {class: "hb-rows"});
    for (const i of rows.slice(0, 200)) {
      const key = i.kind + ":" + i.id, pt = ctx.patient(i.patient) || {}, missing = !(pt.chip || pt.passport);
      const li = el("li", {class: "hb-row s-" + i.state});
      if (ctx.canWrite && i.state !== "sent" && i.state !== "sending") {
        const c = el("input", {type: "checkbox", checked: ui.sel.has(key), "aria-label": "Seç"});
        c.addEventListener("change", () => { c.checked ? ui.sel.add(key) : ui.sel.delete(key); draw(); });
        li.append(c);
      } else li.append(el("span", {class: "hb-nocheck"}));
      li.append(el("span", {class: "hb-kind k-" + i.kind, html: ICON[i.kind], title: i.kind === "vaccine" ? "Aşı" : "Reçete"}));
      const main = el("div", {class: "hb-main"});
      const who = el("button", {type: "button", class: "hb-who", "data-ui-preserve": true, text: pt.name || "—"});
      who.addEventListener("click", () => ctx.openPatient(i.patient));
      main.append(el("div", {class: "hb-l1"}, who, el("span", {class: "hb-what", "data-ui-preserve": true, text: i.label}), i.batch ? el("small", {class: "hb-lot", "data-ui-preserve": true, text: "Lot " + i.batch}) : null));
      const meta = el("div", {class: "hb-l2"}, el("time", {text: ctx.fmtDate(i.date)}));
      if (missing && i.state !== "sent") meta.append(el("span", {class: "hb-miss", text: "Mikroçip / pasaport eksik"}));
      if (i.mark) meta.append(el("span", {class: "hb-done", "data-ui-preserve": true, text: ["HBS ✓ " + ctx.fmtDate(i.mark.at), i.mark.no ? "#" + i.mark.no : "", i.mark.by].filter(Boolean).join(" · ")}));
      else if (i.job) meta.append(el("span", {text: "Bakanlık köprüsü"}));
      main.append(meta);
      li.append(main);
      const st = el("div", {class: "hb-state"});
      st.append(el("span", {class: "hb-pill p-" + i.state, text: i.stateText}));
      if (i.state === "wait") { const a = ageDays(i.date); if (a >= 1) st.append(el("small", {class: a > 3 ? "late" : "", text: `${a} gün`})); }
      li.append(st);
      const act = el("div", {class: "hb-act"});
      if (i.kind === "vaccine" && i.state !== "sent" && ctx.openVaccine && i.rec.status === "Tamamlandı") {
        const b = el("button", {type: "button", class: "button small", text: "HBS'de aç"});
        b.addEventListener("click", () => ctx.openVaccine(i.id));
        act.append(b);
      }
      if (ctx.canWrite && i.state !== "sending") {
        if (i.state === "sent" && i.mark) {
          const b = el("button", {type: "button", class: "button small ghost", text: "Geri al", disabled: ui.busy});
          b.addEventListener("click", () => mark([i], false));
          act.append(b);
        } else if (i.state !== "sent") {
          const b = el("button", {type: "button", class: "button small primary", text: "Gönderildi"});
          b.addEventListener("click", () => { ui.edit = ui.edit === key ? null : key; draw(); });
          act.append(b);
        }
      }
      li.append(act);
      if (ui.edit === key) {
        const f = el("form", {class: "hb-mark"});
        const no = el("input", {name: "no", maxLength: 60, placeholder: "HBS belge / reçete no (isteğe bağlı)", "aria-label": "HBS belge / reçete no (isteğe bağlı)"});
        f.append(no, el("button", {class: "button small primary", text: "Kaydet", disabled: ui.busy}), el("button", {type: "button", class: "button small ghost", text: "Vazgeç"}));
        f.lastChild.addEventListener("click", () => { ui.edit = null; draw(); });
        f.addEventListener("submit", e => { e.preventDefault(); mark([i], true, no.value); });
        li.append(f);
        queueMicrotask(() => no.focus());
      }
      ul.append(li);
    }
    box.append(ul);
    if (rows.length > 200) box.append(el("p", {class: "hb-empty", text: `İlk 200 kayıt gösteriliyor (${rows.length}).`}));
    return box;
  }

  function stockView(prods) {
    const box = el("div", {class: "hb-stock"});
    box.append(el("p", {class: "hb-hint", text: "HBS'deki stok miktarlarını yazın ya da HBS stok listesini kopyalayıp aşağıya yapıştırın. Satırlar Tarbil seri numarası, lot, barkod veya ürün adıyla eşleşir."}));
    if (ctx.canWrite) {
      const paste = el("textarea", {rows: 3, placeholder: "HBS stok listesini buraya yapıştırın (her satırda ürün ve miktar)", "aria-label": "HBS stok listesi"});
      const go = el("button", {type: "button", class: "button small", text: "Eşleştir"});
      go.addEventListener("click", () => {
        const {found, unknown} = matchPaste(paste.value, prods);
        for (const [id, q] of found) ui.hbs.set(id, q);
        ui.note = found.size ? `${found.size} ürün eşleşti` + (unknown.length ? ` · ${unknown.length} satır eşleşmedi` : "") : "Eşleşen satır bulunamadı.";
        draw();
      });
      box.append(el("div", {class: "hb-paste"}, paste, go));
      if (ui.note) box.append(el("p", {class: "hb-note", role: "status", text: ui.note}));
    }
    const bar = el("div", {class: "hb-bar"});
    const q = el("input", {type: "search", value: ui.q, placeholder: "Ürün ara…", "aria-label": "Ürün ara…"});
    q.addEventListener("input", () => { ui.q = q.value; const pos = q.selectionStart; draw(); const n = root.querySelector(".hb-stock input[type=search]"); if (n) { n.focus(); n.setSelectionRange(pos, pos); } });
    const only = el("input", {type: "checkbox", checked: ui.onlyDiff});
    only.addEventListener("change", () => { ui.onlyDiff = only.checked; draw(); });
    bar.append(q, el("label", {class: "hb-all"}, only, el("span", {text: "Yalnız farklılar"})));
    box.append(bar);
    const term = norm(ui.q);
    const rows = prods.filter(p => !term || norm([p.name, p.registrySerial, p.batch, p.barcode].join(" ")).includes(term))
      .map(p => { const h = hbsQty(p), v = Number(p.stock || 0); return {p, h, v, d: h == null ? null : v - h}; })
      .filter(r => !ui.onlyDiff || (r.d != null && r.d !== 0))
      .sort((a, b) => (b.d != null && b.d !== 0) - (a.d != null && a.d !== 0) || String(a.p.name).localeCompare(String(b.p.name), "tr"));
    const wrap = el("div", {class: "table-wrap hb-table", tabindex: 0});
    const t = el("table");
    t.append(el("thead", {}, el("tr", {}, ...["Ürün", "Tarbil seri no", "VetZimo", "HBS", "Fark", "Durum"].map(h => el("th", {scope: "col", text: h})))));
    const tb = el("tbody");
    for (const r of rows.slice(0, 300)) {
      const tr2 = el("tr", {class: r.d == null ? "" : r.d === 0 ? "ok" : "bad"});
      tr2.append(el("td", {"data-ui-preserve": true}, el("strong", {text: r.p.name}), r.p.batch ? el("small", {"data-ui-preserve": true, text: "Lot " + r.p.batch}) : null));
      tr2.append(el("td", {"data-ui-preserve": true, text: r.p.registrySerial || "—"}));
      tr2.append(el("td", {class: "num", text: String(r.v)}));
      const inp = el("input", {type: "number", min: 0, step: 1, inputMode: "numeric", value: r.h == null ? "" : String(r.h), disabled: !ctx.canWrite, "aria-label": "HBS · " + r.p.name});
      inp.addEventListener("change", () => { inp.value === "" ? ui.hbs.set(r.p.id, null) : ui.hbs.set(r.p.id, Math.max(0, Math.round(Number(inp.value)))); draw(); });
      tr2.append(el("td", {class: "num"}, inp));
      tr2.append(el("td", {class: "num diff", text: r.d == null ? "—" : (r.d > 0 ? "+" : "") + r.d}));
      tr2.append(el("td", {}, r.d == null ? el("span", {class: "hb-pill p-none", text: "Girilmedi"}) : r.d === 0 ? el("span", {class: "hb-pill p-sent", text: "Eşit"}) : el("span", {class: "hb-pill p-check", text: r.d > 0 ? "VetZimo fazla" : "HBS fazla"})));
      tb.append(tr2);
    }
    t.append(tb); wrap.append(t);
    if (!rows.length) box.append(el("p", {class: "hb-empty", text: prods.length ? "Eşleşen ürün yok." : "Stok takibi yapılan ürün yok."}));
    else box.append(wrap);
    const diffs = rows.filter(r => r.d != null && r.d !== 0);
    if (diffs.some(r => r.d > 0)) box.append(el("p", {class: "hb-hint warn", text: "VetZimo'da fazla görünen ürünler genellikle HBS'ye henüz düşülmemiş uygulamalardır. Önce Bildirim listesinde bekleyenleri kontrol edin."}));
    if (ctx.canWrite) {
      const acts = el("div", {class: "hb-foot"});
      const dirty = [...ui.hbs.keys()].length;
      const save = el("button", {type: "button", class: "button small", text: "HBS miktarlarını kaydet", disabled: !dirty || ui.busy});
      save.addEventListener("click", async () => {
        if (ui.busy) return; ui.busy = true;
        try { await ctx.saveStock(new Map(ui.hbs)); ui.hbs.clear(); ui.note = ""; ctx.toast(tr("HBS stok miktarları kaydedildi.")); }
        catch (e) { ctx.toast(e.message || tr("Kaydedilemedi.")); } finally { ui.busy = false; draw(); }
      });
      const apply = el("button", {type: "button", class: "button small primary", text: "Farkları VetZimo sayımına aktar", disabled: !diffs.length || !ctx.openCount});
      apply.addEventListener("click", () => ctx.openCount(new Map(diffs.map(r => [r.p.id, r.h]))));
      acts.append(save, apply);
      box.append(acts);
    }
    return box;
  }

  function draw() {
    const all = items(), prods = products();
    const diffs = prods.filter(p => { const h = hbsQty(p); return h != null && h !== Number(p.stock || 0); }).length;
    let open = false; try { open = localStorage.getItem(STORE) === "1"; } catch {}
    const prev = root.querySelector(":scope > details");
    if (prev) open = prev.open;
    const det = el("details", {class: "hb-panel", open});
    det.addEventListener("toggle", () => { try { localStorage.setItem(STORE, det.open ? "1" : "0"); } catch {} });
    det.append(summary(all, diffs));
    const body = el("div", {class: "hb-body"});
    body.append(tabs(), ui.tab === "list" ? listView(all) : stockView(prods));
    det.append(body);
    root.replaceChildren(det);
  }
  draw();
  return {redraw: draw};
}
