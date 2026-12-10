// Yatış ve Konaklama › Bölme planı: kliniğin pansiyon, hospitalizasyon ve yoğun bakım bölmeleri.
// Plan şube başına klinik tercihlerinde (preferences["wardPlan:<şube>"]) küçük bir JSON dizi olarak saklanır:
// [id, ad, tür (p/h/i), boyut (k/o/b), kat sayısı (1-4), kat başına bölme (1-24)].
// Doluluk, yatış kayıtlarının "Oda / kafes" alanının bölme etiketiyle eşleşmesinden hesaplanır; ayrı veri tutulmaz.

const TYPES = {p: "Pansiyon", h: "Hospitalizasyon", i: "Yoğun bakım"};
const SIZES = {k: "Küçük", o: "Orta", b: "Büyük"};
// Bölümün dış çerçeve rengi (plan içinde kısa anahtar olarak saklanır; "" = tema varsayılanı).
export const FRAMES = {"": ["Varsayılan", ""], mo: ["Mor", "#7c5cf5"], ma: ["Mavi", "#2f7de1"], tu: ["Turkuaz", "#0fa3a3"],
  ye: ["Yeşil", "#22a05a"], sa: ["Sarı", "#e0a800"], to: ["Turuncu", "#f0782a"], kr: ["Kırmızı", "#e0434f"],
  pe: ["Pembe", "#e0559b"], ka: ["Kahverengi", "#9a6a3a"], gr: ["Gri", "#7b8494"], si: ["Siyah", "#2a2d34"]};
const MAX_SECTIONS = 40;
const MAX_CELLS = 400;
const OPEN_KEY = "vz.wards.open";
const PRESETS = [
  ["Kedi pansiyonu", "p", "k", 3, 6],
  ["Köpek pansiyonu", "p", "b", 2, 4],
  ["Hospitalizasyon", "h", "o", 2, 5],
  ["Yoğun bakım", "i", "o", 1, 4],
];

const norm = value => String(value || "").toLocaleLowerCase("tr").replace(/\s+/g, " ").trim();
const uid = () => Math.random().toString(36).slice(2, 8);
const clamp = (value, min, max) => Math.min(max, Math.max(min, Math.round(Number(value) || min)));

function storageGet(key) {
  try { return localStorage.getItem(key); } catch { return null; }
}
function storageSet(key, value) {
  try { localStorage.setItem(key, value); } catch { /* özel pencere */ }
}

export function parsePlan(raw) {
  let rows;
  try { rows = JSON.parse(raw || "[]"); } catch { return []; }
  if (!Array.isArray(rows)) return [];
  const seen = new Set();
  return rows.filter(row => Array.isArray(row) && typeof row[0] === "string" && !seen.has(row[0]) && seen.add(row[0]))
    .slice(0, MAX_SECTIONS)
    .map(([id, name, type, size, floors, per, frame]) => ({
      id: String(id).slice(0, 12), name: String(name || "").trim().slice(0, 40) || "Bölüm",
      type: TYPES[type] ? type : "p", size: SIZES[size] ? size : "o",
      floors: clamp(floors, 1, 4), per: clamp(per, 1, 24),
      frame: typeof frame === "string" && FRAMES[frame] ? frame : "",
    }));
}

export function encodePlan(sections) {
  return JSON.stringify(sections.map(s => s.frame ? [s.id, s.name, s.type, s.size, s.floors, s.per, s.frame] : [s.id, s.name, s.type, s.size, s.floors, s.per]));
}

export function cellLabel(section, floor, n) {
  return section.floors > 1 ? `${section.name} ${floor}-${n}` : `${section.name} ${n}`;
}

function cellsOf(section) {
  const cells = [];
  for (let floor = 1; floor <= section.floors; floor++)
    for (let n = 1; n <= section.per; n++) cells.push({floor, n, label: cellLabel(section, floor, n)});
  return cells;
}

/** Bölme etiketi → o bölmedeki etkin (yatışta / planlanmış) kayıtlar. */
export function occupancy(sections, stays, now) {
  const byLabel = new Map();
  for (const s of sections) for (const c of cellsOf(s)) byLabel.set(norm(c.label), []);
  const loose = [];
  for (const stay of stays) {
    if (!["Yatışta", "Planlandı"].includes(stay.status)) continue;
    if (stay.status === "Planlandı" && stay.end && String(stay.end) < now) continue;
    const list = byLabel.get(norm(stay.room));
    if (list) list.push(stay); else loose.push(stay);
  }
  for (const list of byLabel.values())
    list.sort((a, b) => (a.status === "Yatışta" ? 0 : 1) - (b.status === "Yatışta" ? 0 : 1) || String(a.start).localeCompare(String(b.start)));
  return {byLabel, loose};
}

function el(tag, attrs = {}, ...children) {
  const node = document.createElement(tag);
  for (const [key, value] of Object.entries(attrs)) {
    if (value === undefined || value === null || value === false) continue;
    if (key === "class") node.className = value;
    else if (key === "text") node.textContent = value;
    else if (key.startsWith("on")) node.addEventListener(key.slice(2), value);
    else node.setAttribute(key, value === true ? "" : value);
  }
  for (const child of children.flat()) if (child !== null && child !== undefined && child !== false)
    node.append(child instanceof Node ? child : document.createTextNode(String(child)));
  return node;
}
const kept = (tag, text, cls = "") => el(tag, {class: cls, "data-ui-preserve": "", dir: "auto", text});

function ensureStyle() {
  if (document.querySelector("link[data-stay-wards]")) return;
  document.head.append(el("link", {rel: "stylesheet", href: new URL("./stay-wards.css?v=6", import.meta.url).href, "data-stay-wards": ""}));
}

const icon = {
  bed: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 18v-8m0 4h18v4M21 18v-3a3 3 0 0 0-3-3h-7v2M7 12.5a1.8 1.8 0 1 0 0-.1"/></svg>',
  pulse: '<svg viewBox="0 0 60 16" aria-hidden="true" preserveAspectRatio="none"><path d="M0 8h16l3-6 4 12 4-9 2 3h31"/></svg>',
  plus: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
  gear: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>',
  move: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v18M3 12h18M12 3l-3 3M12 3l3 3M12 21l-3-3M12 21l3-3M3 12l3-3M3 12l3 3M21 12l-3-3M21 12l-3 3"/></svg>',
  grip: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6h.01M15 6h.01M9 12h.01M15 12h.01M9 18h.01M15 18h.01"/></svg>',
  trash: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/></svg>',
};
const svg = markup => { const span = el("span", {class: "wd-ico"}); span.innerHTML = markup; return span; };

/**
 * ctx: tr, plan() (ham JSON), stays(), patient(id), owner(patient), canWrite, canEdit (planı düzenleme),
 * openStay(id), newStay(fill), savePlan(json, renames), placeStay(id, label, kind), cancelStay(id), today, nowLocal, fmtDate
 * Eski/aktarılmış yatışlar bölmeye yeni kayıt açılmadan, kaydın kendisi taşınarak yerleştirilir (sürükle-bırak ya da Yerleştir → boş bölmeye dokun).
 */
let current = null;
const rowStay = target => {
  const tr = target?.closest?.("tr");
  if (!current || !current.ctx.canWrite || !tr || tr.closest(".wd-panel")) return null;
  const id = tr.querySelector('[data-edit="stays"][data-id]')?.dataset.id;
  const stay = id && current.ctx.stays().find(row => row.id === id);
  return stay && ["Yatışta", "Planlandı"].includes(stay.status) ? {tr, stay} : null;
};
if (typeof document !== "undefined" && !globalThis.__vzWardRows) {
  globalThis.__vzWardRows = true;
  document.addEventListener("mouseover", e => { const r = rowStay(e.target); if (r && !r.tr.draggable) { r.tr.draggable = true; r.tr.classList.add("wd-row-drag"); r.tr.title = r.tr.title || current.ctx.tr?.("Bölme planına sürükleyin") || "Bölme planına sürükleyin"; } });
  document.addEventListener("dragstart", e => { if (!(e.target instanceof Element) || e.target.tagName !== "TR") return; const r = rowStay(e.target); if (r) current.dragStart(r.stay.id)(e); });
  document.addEventListener("dragend", e => { if (e.target instanceof Element && e.target.tagName === "TR") current?.dragEnd(); });
  document.addEventListener("touchstart", e => { const r = rowStay(e.target); if (r) current.touchBegin(e, r.tr, r.stay.id, current.name(r.stay)); }, {passive: true});
}

export function mountWards(root, ctx) {
  ensureStyle();
  const t = ctx.tr;
  let sections = parsePlan(ctx.plan());
  let filter = ctx.only || storageGet("vz.wards.filter") || "all";
  let editing = false;
  let draft = null;
  let pick = null;          // dokunarak yerleştirmede seçili yatış kimliği
  let confirmId = null;     // "Kaydı kaldır" onayı bekleyen yatış
  let trayQuery = "";
  let busyOp = false;
  const DT = "application/x-vz-stay";

  const openKey = OPEN_KEY + (ctx.only ? "." + ctx.only : "");
  const details = el("details", {class: "wd-panel" + (ctx.only ? " wd-only-" + ctx.only : "")});
  details.open = storageGet(openKey) !== "0";
  details.addEventListener("toggle", () => storageSet(openKey, details.open ? "1" : "0"));
  root.replaceChildren(details);

  function render() {
    const stays = ctx.stays();
    const shown = ctx.only ? sections.filter(s => s.type === ctx.only) : sections;
    if (ctx.only && !shown.length) { root.hidden = true; return; }
    root.hidden = false;
    const {byLabel, loose} = occupancy(shown, stays, ctx.nowLocal());
    let total = 0, busy = 0, held = 0;
    for (const list of byLabel.values()) {
      total++;
      if (list[0]?.status === "Yatışta") busy++; else if (list[0]) held++;
    }
    const pct = total ? Math.round(busy / total * 100) : 0;
    const byType = typeStats(shown, byLabel);
    const summary = el("summary", {class: "wd-summary"},
      el("span", {class: "wd-title"}, svg(icon.bed), el("b", {text: t(ctx.only === "i" ? "Yoğun bakım bölmeleri" : "Bölme planı")})),
      total ? el("span", {class: "wd-chips"},
        el("span", {class: "wd-chip busy"}, el("i"), `Dolu ${busy}`),
        el("span", {class: "wd-chip free"}, el("i"), `Boş ${total - busy - held}`),
        held ? el("span", {class: "wd-chip held"}, el("i"), `Rezerve ${held}`) : null,
        el("span", {class: "wd-meter", role: "img", "aria-label": t("Doluluk") + " %" + pct},
          el("span", {style: `--p:${pct}%`}), el("small", {text: "%" + pct})),
        ...(byType.length > 1 ? byType.map(k => el("span", {class: `wd-chip type t-${k.type}`, title: `${t(TYPES[k.type])}: ${k.busy}/${k.total}`},
          t(TYPES[k.type]) + " %" + k.pct)) : []))
        : el("span", {class: "wd-hint", text: t("Henüz bölme tanımlanmadı")}));

    const body = el("div", {class: "wd-body"});
    if (editing) body.append(editor());
    else body.append(kpis(byType), ...board(byLabel, loose));
    details.replaceChildren(summary, body);
  }

  function typeStats(list, byLabel) {
    const out = [];
    for (const type of Object.keys(TYPES)) {
      const secs = list.filter(s => s.type === type);
      if (!secs.length) continue;
      let total = 0, busy = 0, held = 0;
      for (const s of secs) for (const c of cellsOf(s)) {
        const l = byLabel.get(norm(c.label)) || [];
        total++;
        if (l[0]?.status === "Yatışta") busy++; else if (l[0]) held++;
      }
      out.push({type, total, busy, held, free: total - busy - held, pct: total ? Math.round(busy / total * 100) : 0, sections: secs.length});
    }
    return out;
  }

  // Üst doluluk göstergeleri: her bölüm türü için halka gösterge + dolu/boş/rezerve.
  function kpis(stats) {
    const wrap = el("div", {class: "wd-kpis", role: "list"});
    for (const k of stats) {
      const level = k.pct >= 90 ? "crit" : k.pct >= 70 ? "warn" : "ok";
      const onclick = !ctx.only && stats.length > 1 ? () => { filter = filter === k.type ? "all" : k.type; storageSet("vz.wards.filter", filter); render(); } : null;
      wrap.append(el(onclick ? "button" : "div", {type: onclick ? "button" : null, role: "listitem",
        class: `wd-kpi t-${k.type} lv-${level}${filter === k.type ? " on" : ""}`, onclick,
        "aria-label": `${t(TYPES[k.type])}: ${t("Doluluk")} %${k.pct}, ${t("Dolu")} ${k.busy}, ${t("Boş")} ${k.free}${k.held ? ", " + t("Rezerve") + " " + k.held : ""}`},
        el("span", {class: "wd-ring", style: `--p:${k.pct}`}, el("b", {text: "%" + k.pct})),
        el("span", {class: "wd-kpi-body"},
          el("span", {class: "wd-kpi-name"}, svg(k.type === "i" ? icon.pulse : icon.bed), t(TYPES[k.type])),
          el("span", {class: "wd-kpi-big"}, el("b", {text: String(k.busy)}), el("small", {text: ` / ${k.total} ${t("dolu")}`})),
          el("span", {class: "wd-kpi-bar"},
            el("i", {class: "busy", style: `width:${k.total ? k.busy / k.total * 100 : 0}%`}),
            el("i", {class: "held", style: `width:${k.total ? k.held / k.total * 100 : 0}%`})),
          el("span", {class: "wd-kpi-foot"},
            el("span", {class: "free"}, el("i"), `${t("Boş")} ${k.free}`),
            k.held ? el("span", {class: "held"}, el("i"), `${t("Rezerve")} ${k.held}`) : null,
            el("span", {}, `${k.sections} ${t("bölüm")}`)))));
    }
    return wrap;
  }

  function board(byLabel, loose) {
    const out = [];
    const bar = el("div", {class: "wd-bar"});
    const used = new Set(sections.map(s => s.type));
    if (used.size > 1 && !ctx.only) {
      const seg = el("div", {class: "wd-seg", role: "group", "aria-label": t("Bölüm türü")});
      for (const [key, label] of [["all", "Tümü"], ...Object.entries(TYPES).filter(([k]) => used.has(k))]) {
        seg.append(el("button", {type: "button", class: filter === key ? "on" : "", "aria-pressed": String(filter === key),
          onclick: () => { filter = key; storageSet("vz.wards.filter", key); render(); }, text: t(label)}));
      }
      bar.append(seg);
    }
    bar.append(el("span", {class: "wd-legend"},
      el("span", {class: "free"}, el("i"), t("Boş — tıklayıp yatış açın")),
      el("span", {class: "busy"}, el("i"), t("Dolu — hasta bilgisine gidin")),
      el("span", {class: "held"}, el("i"), t("Rezerve"))));
    if (ctx.canEdit && !ctx.only) bar.append(el("button", {type: "button", class: "button small wd-edit", onclick: startEdit},
      svg(icon.gear), t(sections.length ? "Bölmeleri düzenle" : "Bölme oluştur")));
    out.push(bar);
    if (pick) {
      const stay = ctx.stays().find(row => row.id === pick);
      if (stay) out.push(el("div", {class: "wd-pickbar", role: "status"}, svg(icon.move),
        el("span", {}, t("Yerleştirilecek:") + " ", kept("b", stayName(stay)), " — " + t("yeşil yanan boş bölmeye dokunun.")),
        el("button", {type: "button", class: "button small", text: t("Vazgeç"), onclick: () => { pick = null; render(); }})));
    }

    if (!sections.length) {
      out.push(el("div", {class: "wd-empty"},
        el("b", {text: t("Pansiyon ve yatış bölmelerinizi bir kez tanımlayın")}),
        el("p", {text: t("Küçük, orta ve büyük bölmeleri 1-4 kat olarak girin; doluluk ve yatan hasta burada görünür.")}),
        ctx.canEdit ? null : el("p", {class: "wd-muted", text: t("Bölme planını klinik yöneticisi oluşturur.")})));
      return out;
    }

    const grid = el("div", {class: "wd-grid"});
    for (const section of sections) {
      if (filter !== "all" && section.type !== filter) continue;
      grid.append(sectionCard(section, byLabel));
    }
    out.push(grid);
    if (loose.length && !ctx.only) out.splice(1, 0, tray(loose));
    if (pick && !loose.some(stay => stay.id === pick) && !ctx.stays().some(stay => stay.id === pick)) pick = null;
    return out;
  }

  function stayName(stay) {
    return ctx.patient(stay.patient)?.name || stay.strayName || t("Sahipsiz hayvan");
  }

  async function place(id, label, section) {
    if (busyOp || !ctx.canWrite) return;
    const stay = ctx.stays().find(row => row.id === id);
    if (!stay || norm(stay.room) === norm(label)) { pick = null; render(); return; }
    busyOp = true;
    try {
      await ctx.placeStay(id, label, section.type === "p" ? "Pansiyon" : "Hospitalizasyon");
      pick = null;
      ctx.toast(`${stayName(stay)} → ${label}`);
    } catch (err) {
      ctx.toast(err?.message || String(err));
    } finally { busyOp = false; render(); }
  }

  async function cancel(id) {
    if (busyOp || !ctx.canWrite) return;
    busyOp = true;
    try {
      await ctx.cancelStay(id);
      confirmId = null; if (pick === id) pick = null;
      ctx.toast(t("Konaklama kaydı kaldırıldı."));
    } catch (err) {
      ctx.toast(err?.message || String(err));
    } finally { busyOp = false; render(); }
  }

  const dragStart = id => e => {
    if (touchDrag) { e.preventDefault(); return; }
    e.dataTransfer.setData(DT, id);
    e.dataTransfer.setData("text/plain", id);
    e.dataTransfer.effectAllowed = "move";
    details.classList.add("wd-dragging");
  };
  const dragEnd = () => { details.classList.remove("wd-dragging"); details.querySelectorAll(".wd-over").forEach(n => n.classList.remove("wd-over")); };

  // Dokunmatik sürükle-bırak (tablet/telefon): HTML5 sürükleme parmakla çalışmaz. Basılı tut (0,35 sn) → sürükle → boş bölmeye bırak.
  // Basılı tutmadan kaydırılırsa sayfa normal kayar; bırakılan yer boş bölme değilse hiçbir şey değişmez.
  let touchDrag = null;
  function touchDraggable(node, id, label) {
    node.addEventListener("touchstart", e => touchBegin(e, node, id, label), {passive: true});
    // Basılı tutunca açılan sistem menüsünü engelle
    node.addEventListener("contextmenu", e => { if (touchDrag) e.preventDefault(); });
  }
  function touchBegin(e, node, id, label) {
    {
      if (e.touches.length !== 1 || busyOp || !details.isConnected) return;
      const t0 = e.touches[0];
      const st = {id, x: t0.clientX, y: t0.clientY, active: false, ghost: null, over: null, timer: 0};
      st.timer = setTimeout(() => {
        st.active = true; touchDrag = st;
        details.classList.add("wd-dragging");
        node.classList.add("wd-lifted");
        const g = el("div", {class: "wd-ghost", "aria-hidden": "true", text: label});
        g.style.left = st.x + "px"; g.style.top = st.y + "px";
        document.body.append(g); st.ghost = g;
        navigator.vibrate?.(15);
      }, 350);
      const move = ev => {
        const t = ev.touches[0]; if (!t) return;
        if (!st.active) { if (Math.abs(t.clientX - st.x) > 8 || Math.abs(t.clientY - st.y) > 8) finish(); return; }
        ev.preventDefault();
        st.ghost.style.left = t.clientX + "px"; st.ghost.style.top = t.clientY + "px";
        st.cx = t.clientX; st.cy = t.clientY; hitAt();
        // Kenara yaklaşınca sayfayı kaydır; parmak kenarda dursa da kaydırma sürer (alttaki tablodan yukarıdaki bölmelere ulaşmak için)
        if (!st.raf) st.raf = requestAnimationFrame(edge);
      };
      const hitAt = () => {
        const hit = document.elementFromPoint(st.cx, st.cy)?.closest(".wd-cell.free");
        const target = hit && details.contains(hit) && hit._wdDrop ? hit : null;
        if (target !== st.over) { st.over?.classList.remove("wd-over"); target?.classList.add("wd-over"); st.over = target; }
      };
      const edge = () => {
        st.raf = 0; if (!st.active) return;
        const dy = st.cy < 70 ? -Math.ceil((70 - st.cy) / 4) : st.cy > innerHeight - 70 ? Math.ceil((st.cy - innerHeight + 70) / 4) : 0;
        if (!dy) return;
        const y0 = scrollY; window.scrollBy(0, dy);
        if (scrollY !== y0) hitAt();
        st.raf = requestAnimationFrame(edge);
      };
      const finish = ev => {
        clearTimeout(st.timer); if (st.raf) cancelAnimationFrame(st.raf); st.raf = 0;
        removeEventListener("touchmove", move); removeEventListener("touchend", finish); removeEventListener("touchcancel", finish);
        if (!st.active) return;
        ev?.preventDefault?.();
        const drop = ev?.type === "touchend" ? st.over?._wdDrop : null;
        st.ghost?.remove(); node.classList.remove("wd-lifted"); dragEnd();
        // Bırakmanın ardından gelen tıklama hastayı açmasın
        const eat = c => { c.stopPropagation(); c.preventDefault(); };
        addEventListener("click", eat, {capture: true, once: true}); setTimeout(() => removeEventListener("click", eat, {capture: true}), 400);
        touchDrag = null;
        drop?.(st.id);
      };
      addEventListener("touchmove", move, {passive: false});
      addEventListener("touchend", finish); addEventListener("touchcancel", finish);
    }
  }
  // Sayfanın altındaki yatış tablosundaki etkin satırlar da plana sürüklenebilir (tablo ayrı çizildiği için belge düzeyinde dinlenir).
  current = {ctx, dragStart, dragEnd, touchBegin, name: stayName};

  function tray(loose) {
    const q = norm(trayQuery);
    const rows = loose.filter(stay => !q || norm(stayName(stay) + " " + (ctx.patient(stay.patient) ? ctx.owner(ctx.patient(stay.patient)) : "") + " " + (stay.room || "")).includes(q))
      .sort((a, b) => (a.status === "Yatışta" ? 0 : 1) - (b.status === "Yatışta" ? 0 : 1) || String(b.start).localeCompare(String(a.start)));
    const box = el("section", {class: "wd-tray", "aria-label": t("Bölmeye yerleştirilmemiş yatışlar")});
    const head = el("div", {class: "wd-tray-head"},
      el("div", {},
        el("b", {}, svg(icon.move), `${t("Bölmeye yerleştirilmemiş yatışlar")} `, el("span", {class: "wd-tray-n", text: String(loose.length)})),
        el("small", {text: ctx.canWrite ? t("Eski kayıtları yeniden açmanıza gerek yok: hastayı tutup boş bölmeye sürükleyin ya da Yerleştir'e basıp boş bölmeye dokunun.") : t("Bu yatışlar henüz bir bölmeye bağlı değil.")})));
    if (loose.length > 6) {
      const search = el("input", {type: "search", class: "wd-tray-search", placeholder: t("Hasta, sahip veya oda ara"), "aria-label": t("Hasta, sahip veya oda ara"), value: trayQuery});
      search.addEventListener("input", () => { trayQuery = search.value; const pos = search.selectionStart; render(); const again = details.querySelector(".wd-tray-search"); again?.focus(); again?.setSelectionRange(pos, pos); });
      head.append(search);
    }
    box.append(head);
    const list = el("div", {class: "wd-tray-list"});
    // Bölmedeki hasta buraya bırakılırsa bölmeden çıkmaz (kayıt oda alanı boş kalamaz); yalnız bölmeler arası taşınır.
    for (const stay of rows.slice(0, 60)) {
      const patient = ctx.patient(stay.patient);
      const owner = patient ? ctx.owner(patient) : "";
      const since = String(stay.start || "").slice(0, 10);
      const picked = pick === stay.id;
      const card = el("article", {class: "wd-chipcard" + (picked ? " picked" : "") + (stay.status === "Yatışta" ? " busy" : " held"),
        draggable: ctx.canWrite ? "true" : null, "data-stay": stay.id});
      if (ctx.canWrite) { card.addEventListener("dragstart", dragStart(stay.id)); card.addEventListener("dragend", dragEnd); touchDraggable(card, stay.id, stayName(stay)); }
      const info = el("div", {class: "wd-cc-info"},
        ctx.canWrite ? el("span", {class: "wd-grip", title: t("Sürükleyin")}, svg(icon.grip)) : null,
        el("div", {},
          kept("strong", stayName(stay)),
          el("small", {}, owner ? kept("span", owner) : null, owner ? " · " : null,
            el("span", {text: (stay.status === "Yatışta" ? t("Yatışta") : t("Planlandı")) + (since ? " · " + ctx.fmtDate(since) : "")})),
          stay.room ? el("small", {class: "wd-cc-room"}, t("Eski oda:") + " ", kept("span", stay.room)) : el("small", {class: "wd-cc-room", text: t("Oda girilmemiş")})));
      const actions = el("div", {class: "wd-cc-actions"});
      if (confirmId === stay.id) {
        actions.append(el("span", {class: "wd-cc-ask", text: t("Bu konaklama kaydı kaldırılsın mı?")}),
          el("button", {type: "button", class: "button small danger", text: t("Evet, kaldır"), onclick: () => cancel(stay.id)}),
          el("button", {type: "button", class: "button small", text: t("Vazgeç"), onclick: () => { confirmId = null; render(); }}));
      } else {
        if (ctx.canWrite) actions.append(el("button", {type: "button", class: "button small primary wd-cc-place", "aria-pressed": String(picked),
          onclick: () => { pick = picked ? null : stay.id; confirmId = null; render(); }, text: picked ? t("Seçildi — boş bölmeye dokunun") : t("Yerleştir")}));
        actions.append(el("button", {type: "button", class: "button small", text: t("Aç"), onclick: () => ctx.openStay(stay.id)}));
        if (ctx.canWrite) actions.append(el("button", {type: "button", class: "icon-button wd-cc-del", title: t("Kaydı kaldır"), "aria-label": t("Kaydı kaldır"),
          onclick: () => { confirmId = stay.id; render(); }}, svg(icon.trash)));
      }
      card.append(info, actions);
      list.append(card);
    }
    if (!rows.length) list.append(el("p", {class: "wd-muted", text: t("Aramaya uyan kayıt yok.")}));
    if (rows.length > 60) list.append(el("p", {class: "wd-muted", text: `+${rows.length - 60}`}));
    box.append(list);
    return box;
  }

  function sectionCard(section, byLabel) {
    const cells = cellsOf(section);
    const lists = cells.map(c => byLabel.get(norm(c.label)) || []);
    const busy = lists.filter(l => l[0]?.status === "Yatışta").length;
    const frame = FRAMES[section.frame]?.[1];
    const card = el("section", {class: `wd-card t-${section.type} s-${section.size}${frame ? " framed" : ""}`,
      style: `--per:${section.per}${frame ? `;--frame:${frame}` : ""}`, "aria-label": section.name});
    card.append(el("header", {class: "wd-card-head"},
      el("div", {},
        kept("h3", section.name),
        el("span", {class: "wd-tags"},
          el("span", {class: "wd-tag type", text: t(TYPES[section.type])}),
          el("span", {class: "wd-tag", text: t(SIZES[section.size])}),
          el("span", {class: "wd-tag", text: `${section.floors} kat × ${section.per}`}))),
      el("div", {class: "wd-count"}, el("b", {text: `${busy}/${cells.length}`}), el("small", {text: t("dolu")}),
        el("span", {class: `wd-pct lv-${cells.length && busy / cells.length >= .9 ? "crit" : cells.length && busy / cells.length >= .7 ? "warn" : "ok"}`,
          style: `--p:${cells.length ? Math.round(busy / cells.length * 100) : 0}`}, el("i"), "%" + (cells.length ? Math.round(busy / cells.length * 100) : 0))),
      section.type === "i" && !ctx.only ? el("a", {class: "wd-icu-link", href: "#yogun-bakim"}, svg(icon.pulse), t("Yoğun bakım panosu")) : null));
    const stack = el("div", {class: "wd-stack"});
    for (let floor = section.floors; floor >= 1; floor--) {
      const row = el("div", {class: "wd-floor"});
      if (section.floors > 1) row.append(el("span", {class: "wd-floor-no", text: `${floor}. kat`}));
      const shelf = el("div", {class: "wd-shelf", style: `--n:${section.per}`});
      for (let n = 1; n <= section.per; n++) {
        const label = cellLabel(section, floor, n);
        shelf.append(cellButton(section, label, `${section.floors > 1 ? floor + "-" : ""}${n}`, byLabel.get(norm(label)) || []));
      }
      row.append(shelf);
      stack.append(row);
    }
    card.append(stack);
    return card;
  }

  function cellButton(section, label, code, list) {
    const stay = list[0];
    if (!stay) {
      const cell = el("button", {type: "button", class: "wd-cell free" + (pick ? " target" : ""), disabled: !ctx.canWrite,
        title: `${label} · ${t("Boş")}`, "aria-label": `${label}, ${t("Boş")}${ctx.canWrite ? ", " + (pick ? t("seçili hastayı buraya yerleştir") : t("yeni yatış aç")) : ""}`,
        onclick: () => pick ? place(pick, label, section) : ctx.newStay({room: label, kind: section.type === "p" ? "Pansiyon" : "Hospitalizasyon"})},
      el("span", {class: "wd-code", text: code}), el("span", {class: "wd-state"}, svg(pick ? icon.move : icon.plus), t(pick ? "Buraya" : "Boş")));
      if (ctx.canWrite) {
        cell.addEventListener("dragover", e => { if ([...e.dataTransfer.types].includes(DT)) { e.preventDefault(); e.dataTransfer.dropEffect = "move"; cell.classList.add("wd-over"); } });
        cell.addEventListener("dragleave", () => cell.classList.remove("wd-over"));
        cell.addEventListener("drop", e => { e.preventDefault(); const id = e.dataTransfer.getData(DT); dragEnd(); if (id) place(id, label, section); });
        cell._wdDrop = id => place(id, label, section);
      }
      return cell;
    }
    const patient = ctx.patient(stay.patient);
    const name = patient?.name || stay.strayName || t("Sahipsiz hayvan");
    const owner = patient ? ctx.owner(patient) : "";
    const state = stay.status === "Yatışta" ? "busy" : "held";
    const since = String(stay.start || "").slice(0, 10);
    const days = since ? Math.max(1, Math.round((Date.parse(ctx.today()) - Date.parse(since)) / 864e5) + 1) : 0;
    const meta = state === "busy" ? (days ? `${days}. gün` : "") : (since ? ctx.fmtDate(since) : t("Rezerve"));
    const button = el("button", {type: "button", class: `wd-cell ${state}`, draggable: ctx.canWrite ? "true" : null,
      title: `${label} · ${name}${owner ? " · " + owner : ""}`,
      "aria-label": `${label}, ${state === "busy" ? t("Dolu") : t("Rezerve")}: ${name}`,
      onclick: () => stay.patient && patient ? ctx.openPatient(stay.patient) : ctx.openStay(stay.id)},
    el("span", {class: "wd-code", text: code}),
    kept("strong", name, "wd-name"),
    owner ? kept("small", owner, "wd-owner") : null,
    el("small", {class: "wd-meta", text: meta}),
    section.type === "i" && state === "busy" ? svg(icon.pulse) : null,
    list.length > 1 ? el("span", {class: "wd-dup", title: t("Bu bölmede birden fazla etkin kayıt var"), text: "+" + (list.length - 1)}) : null);
    if (ctx.canWrite) { button.addEventListener("dragstart", dragStart(stay.id)); button.addEventListener("dragend", dragEnd); touchDraggable(button, stay.id, name); }
    return button;
  }

  // ---- Düzenleyici ----
  function startEdit() {
    draft = sections.map(s => ({...s, was: s.name, wasFloors: s.floors}));
    editing = true;
    details.open = true;
    render();
  }

  function editor() {
    const box = el("div", {class: "wd-editor"});
    const error = el("p", {class: "wd-error", role: "alert"});
    const list = el("div", {class: "wd-rows"});
    const totalCells = () => draft.reduce((sum, s) => sum + s.floors * s.per, 0);
    const counter = el("span", {class: "wd-muted"});
    const refreshCount = () => { counter.textContent = `${draft.length} bölüm · ${totalCells()} bölme`; };

    const drawRows = () => {
      list.replaceChildren(...draft.map((s, index) => {
        const name = el("input", {type: "text", maxlength: "40", value: s.name, required: true, "aria-label": t("Bölüm adı"),
          oninput: e => { s.name = e.target.value; }});
        const select = (value, options, onchange, aria) => {
          const node = el("select", {"aria-label": aria, onchange: e => { onchange(e.target.value); refreshCount(); }});
          for (const [key, text] of Object.entries(options)) node.append(el("option", {value: key, selected: key === value, text: t(text)}));
          return node;
        };
        const num = (value, max, onchange, aria) => el("input", {type: "number", min: "1", max: String(max), value: String(value), inputmode: "numeric",
          "aria-label": aria, oninput: e => { onchange(clamp(e.target.value, 1, max)); refreshCount(); }});
        return el("div", {class: "wd-row"},
          el("label", {class: "wd-f-name"}, el("span", {text: t("Bölüm adı")}), name),
          el("label", {}, el("span", {text: t("Tür")}), select(s.type, TYPES, v => { s.type = v; }, t("Tür"))),
          el("label", {}, el("span", {text: t("Boyut")}), select(s.size, SIZES, v => { s.size = v; }, t("Boyut"))),
          el("label", {class: "wd-f-num"}, el("span", {text: t("Kat")}), select(String(s.floors), {1: "1", 2: "2", 3: "3", 4: "4"}, v => { s.floors = Number(v); }, t("Kat sayısı"))),
          el("label", {class: "wd-f-num"}, el("span", {text: t("Kat başına")}), num(s.per, 24, v => { s.per = v; }, t("Kat başına bölme"))),
          el("div", {class: "wd-f-frame", role: "radiogroup", "aria-label": t("Çerçeve rengi")},
            el("span", {text: t("Çerçeve rengi")}),
            el("div", {class: "wd-swatches"}, ...Object.entries(FRAMES).map(([key, [label, hex]]) =>
              el("button", {type: "button", role: "radio", class: `wd-sw${key ? "" : " none"}`, style: hex ? `--sw:${hex}` : "",
                "aria-checked": String((s.frame || "") === key), "aria-label": t(label), title: t(label),
                onclick: e => { s.frame = key; e.currentTarget.parentNode.querySelectorAll(".wd-sw").forEach(b => b.setAttribute("aria-checked", String(b === e.currentTarget))); }})))),
          el("button", {type: "button", class: "icon-button wd-del", "aria-label": t("Bölümü sil"), title: t("Bölümü sil"),
            onclick: () => { draft.splice(index, 1); drawRows(); refreshCount(); }}, svg(icon.trash)));
      }));
    };
    drawRows();
    refreshCount();

    const add = (preset) => {
      if (draft.length >= MAX_SECTIONS) return;
      const [name, type, size, floors, per] = preset || ["", "p", "o", 1, 4];
      draft.push({id: uid(), name: t(name) || "", type, size, floors, per});
      drawRows(); refreshCount();
      list.lastElementChild?.querySelector("input")?.focus();
    };
    const presets = el("div", {class: "wd-presets"}, el("span", {class: "wd-muted", text: t("Hazır ekle:")}),
      ...PRESETS.map(p => el("button", {type: "button", class: "button small", onclick: () => add(p)},
        `${t(p[0])} · ${t(SIZES[p[2]])} · ${p[3]}×${p[4]}`)));

    const save = el("button", {type: "button", class: "button primary", text: t("Planı kaydet")});
    save.addEventListener("click", async () => {
      error.textContent = "";
      const clean = draft.map(s => ({...s, name: s.name.replace(/\s+/g, " ").trim().slice(0, 40)}));
      if (clean.some(s => !s.name)) { error.textContent = t("Her bölüme bir ad verin."); return; }
      const names = clean.map(s => norm(s.name));
      if (new Set(names).size !== names.length) { error.textContent = t("Bölüm adları birbirinden farklı olmalı."); return; }
      if (totalCells() > MAX_CELLS) { error.textContent = t("En fazla 400 bölme tanımlanabilir."); return; }
      const encoded = encodePlan(clean);
      if (encoded.length > 3900) { error.textContent = t("Bölme planı çok uzun; bölüm adlarını kısaltın."); return; }
      // Ad veya kat sayısı değişen bölümlerde etkin yatışların oda adını yeni etikete taşı.
      const renames = new Map();
      for (const s of clean) {
        if (!s.was || (s.was === s.name && s.wasFloors === s.floors)) continue;
        const old = {...s, name: s.was, floors: s.wasFloors};
        for (let floor = 1; floor <= old.floors; floor++) for (let n = 1; n <= s.per; n++) {
          if (floor > s.floors) continue;
          renames.set(norm(cellLabel(old, floor, n)), cellLabel(s, floor, n));
        }
      }
      save.disabled = true;
      try {
        await ctx.savePlan(encoded, renames);
        sections = parsePlan(encoded);
        editing = false; draft = null;
        ctx.toast(t("Bölme planı kaydedildi."));
        render();
      } catch (err) {
        error.textContent = err?.message || String(err);
      } finally { save.disabled = false; }
    });

    box.append(
      el("div", {class: "wd-editor-head"}, el("b", {text: t("Bölme planını düzenle")}), counter),
      el("p", {class: "wd-muted", text: t("Her bölüm için tür, boyut, kat sayısı (1-4) ve kat başına bölme sayısını girin. Bölmeler otomatik numaralanır: Ad Kat-No.")}),
      list,
      el("div", {class: "wd-editor-tools"},
        el("button", {type: "button", class: "button small", onclick: () => add(null)}, svg(icon.plus), t("Bölüm ekle")), presets),
      error,
      el("div", {class: "wd-editor-actions"},
        el("button", {type: "button", class: "button", text: t("Vazgeç"), onclick: () => { editing = false; draft = null; render(); }}), save));
    return box;
  }

  details.addEventListener("keydown", e => { if (e.key === "Escape" && (pick || confirmId)) { pick = null; confirmId = null; render(); } });
  render();
  return {refresh: () => { if (!editing) { sections = parsePlan(ctx.plan()); render(); } }};
}
