// Sürü Zekâsı arayüzü: günlük iş listesi, ahır başı hızlı tarama ve sürü göstergeleri.
// Bütün hesaplar sunucuda yapılır (/api/livestock?view=herd.*); bu modül yalnız ekran, grafik ve kısa yollardır.
// Sensör / cihaz gerektirmez; veriler elle girilen olaylardan gelir.

const still = () => matchMedia("(prefers-reduced-motion: reduce)").matches;
const SECTIONS = [
  ["kpi", "Üreme performansı", "heart"], ["gecis", "Geçiş dönemi", "alert"], ["meme", "Meme sağlığı", "drop"], ["tirnak", "Tırnak ve topallık", "herd"],
  ["genc", "Buzağı ve düve", "tag"], ["besi", "Besi ve yem", "chart"], ["kucukbas", "Koyun ve keçi", "herd"], ["amu", "Antibiyotik karnesi", "syringe"],
  ["biyo", "Biyogüvenlik ve aşı", "case"], ["genetik", "Genetik ve boğalar", "pulse"], ["ekonomi", "İşletme ekonomisi", "chart"], ["uyum", "Resmi uyum", "check"],
  ["portfoy", "İşletmeler panosu", "barn"], ["protokol", "Protokoller", "clock"], ["uretici", "Üretici paneli", "pin"], ["rapor", "Ziyaret raporu", "info"], ["hedef", "Hedefler ve maliyetler", "gear"]];
// Benzer bölümler ana başlıklar altında; başlığa dokununca alt bölümler açılır.
const GROUPS = [["ureme", "Üreme", "heart", ["kpi", "protokol", "genetik"]], ["saglik", "Sağlık", "case", ["gecis", "meme", "tirnak", "amu", "biyo"]],
  ["besleme", "Besleme", "chart", ["genc", "besi", "kucukbas"]], ["isletme", "Yönetim", "barn", ["ekonomi", "portfoy", "hedef"]],
  ["resmi", "Resmi kayıt", "check", ["uyum", "uretici", "rapor"]]];
function groupMenus(nav) {
  const close = except => nav.querySelectorAll(".hz-grp-btn[aria-expanded=true]").forEach(b => { if (b !== except) { b.setAttribute("aria-expanded", "false"); b.nextElementSibling.hidden = true; } });
  nav.addEventListener("click", e => {
    const b = e.target.closest(".hz-grp-btn"); if (!b) { if (e.target.closest(".hz-menu a")) close(); return; }
    const hov = matchMedia("(hover: hover) and (pointer: fine)").matches;
    const open = hov || b.getAttribute("aria-expanded") !== "true"; close(b);
    b.setAttribute("aria-expanded", String(open)); b.nextElementSibling.hidden = !open;
    if (open) b.nextElementSibling.querySelector("[aria-current]")?.focus({preventScroll: true});
  });
  // Fareli cihazda üstüne gelince açılır; dokunmatikte dokunarak açılır.
  if (matchMedia("(hover: hover) and (pointer: fine)").matches) {
    let timer = 0;
    const show = b => { clearTimeout(timer); close(b); b.setAttribute("aria-expanded", "true"); b.nextElementSibling.hidden = false; };
    nav.querySelectorAll(".hz-grp").forEach(g => {
      const b = g.querySelector(".hz-grp-btn");
      g.addEventListener("mouseenter", () => show(b));
      g.addEventListener("mouseleave", () => { clearTimeout(timer); timer = setTimeout(() => close(), 180); });
      g.addEventListener("focusin", () => show(b));
    });
    nav.addEventListener("focusout", e => { if (!nav.contains(e.relatedTarget)) close(); });
  }
  const outside = e => { if (!nav.isConnected) { document.removeEventListener("click", outside, true); document.removeEventListener("keydown", esc, true); return; } if (!nav.contains(e.target)) close(); };
  const esc = e => { if (!nav.isConnected) return; if (e.key === "Escape") { const b = nav.querySelector(".hz-grp-btn[aria-expanded=true]"); close(); b?.focus(); } };
  document.addEventListener("click", outside, true); document.addEventListener("keydown", esc, true);
}
const TYPE = {protocol: ["Protokol", "clock"], pregcheck: ["Gebelik muayenesi", "heart"], dryoff: ["Kuruya çıkış", "drop"], calving: ["Doğum", "herd"], sync: ["Sünger / CIDR", "clock"],
  heat: ["Kızgınlık", "heart"], anestrus: ["Anöstrus", "alert"], fresh: ["Taze inek", "alert"], dose: ["Tedavi dozu", "syringe"], hoof: ["Tırnak", "herd"], case: ["Acil vaka", "case"],
  quarantine: ["Karantina", "case"], message: ["Üretici bildirimi", "info"]};
const fmt = (v, d = 1) => v == null || Number.isNaN(+v) ? "—" : Number(v).toLocaleString(undefined, {maximumFractionDigits: d});

export async function herdView(kind, h) {
  const {T, esc, body} = h;
  if (kind === "isler") return worklist(h);
  if (kind === "tarama") return chute(h);
  const sec = SECTIONS.some(s => s[0] === h.id) ? h.id : "kpi";
  const lab = Object.fromEntries(SECTIONS.map(([k, l, ic]) => [k, [l, ic]]));
  body.innerHTML = `<nav class="hz-groups" aria-label="${T("Sürü zekâsı bölümleri")}">${GROUPS.map(([g, gl, gic, ks]) => {
      const on = ks.includes(sec);
      return `<div class="hz-grp${on ? " is-on" : ""}"><button type="button" class="hz-grp-btn" aria-haspopup="true" aria-expanded="false" data-hz-grp="${g}">${h.icon(gic, 18)}<span><b>${T(gl)}</b><small>${on ? T(lab[sec][0]) : T("{0} bölüm").replace("{0}", ks.length)}</small></span><svg class="hz-chev" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
        <div class="hz-menu" role="menu" hidden>${ks.map(k => `<a role="menuitem" href="#buyukbas/zeka/${k}" ${k === sec ? 'aria-current="page"' : ""}>${h.icon(lab[k][1], 16)}<span>${T(lab[k][0])}</span></a>`).join("")}</div></div>`;
    }).join("")}</nav>
    <div class="hz-filter" data-hz-filter></div><div class="hz-sec" data-hz-sec><div class="hz-skel"><i></i><i></i><i></i></div></div>`;
  groupMenus(body.querySelector(".hz-groups"));
  const box = body.querySelector("[data-hz-sec]");
  const noFarm = ["portfoy", "hedef", "protokol"].includes(sec);
  const fl = noFarm ? [] : await h.farms();
  const FKEY = "vz-hz-farm";
  let farm = ""; try { farm = sessionStorage.getItem(FKEY) || ""; } catch {}
  if (farm && !fl.some(f => f.id === farm)) farm = "";
  if (["uretici", "rapor"].includes(sec) && !farm && fl[0]) farm = fl[0].id;
  if (!noFarm) {
    const fbox = body.querySelector("[data-hz-filter]");
    fbox.innerHTML = `<label><span>${T("İşletme")}</span><select data-hz-farm>${["uretici", "rapor"].includes(sec) ? "" : `<option value="">${T("Tüm işletmeler")}</option>`}${fl.map(f => `<option value="${esc(f.id)}" ${f.id === farm ? "selected" : ""}>${esc(f.name)}</option>`).join("")}</select></label>`;
    fbox.querySelector("select").onchange = e => { try { sessionStorage.setItem(FKEY, e.target.value); } catch {} herdView(kind, h); };
  }
  const S = {kpi, gecis, meme, tirnak, genc, besi, kucukbas, amu, biyo, genetik, ekonomi, uyum, portfoy, protokol, uretici, rapor, hedef};
  try { await S[sec]({...h, box, farm, fl}); animate(box); }
  catch (e) { box.innerHTML = `<div class="lv-empty"><b>${T("Bu bölüm açılamadı.")}</b><p>${esc(e.message)}</p></div>`; }
}

/* ---------------- ortak çizim yardımcıları ---------------- */
function animate(el) {
  if (still()) return;
  el.querySelectorAll("[data-n]").forEach(b => {
    const to = +b.dataset.n, dec = +(b.dataset.d || 0); if (!Number.isFinite(to) || !to) return;
    const t0 = performance.now(), dur = 900;
    const step = t => { const k = Math.min(1, (t - t0) / dur); b.textContent = (to * (1 - Math.pow(1 - k, 3))).toLocaleString(undefined, {minimumFractionDigits: dec, maximumFractionDigits: dec}); if (k < 1) requestAnimationFrame(step); };
    requestAnimationFrame(step);
  });
}
const N = (v, d = 0) => v == null ? "—" : `<b data-n="${v}" data-d="${d}">${fmt(v, d)}</b>`;
const STATUS = {good: "ok", warn: "warn", bad: "danger", none: ""};

function kpiTile(T, m, key) {
  const lower = ["spc", "dimFirst", "daysOpen", "ci", "loss", "afc"].includes(key);
  const pct = m.value == null || !m.target ? 0 : Math.max(4, Math.min(100, lower ? m.target / Math.max(m.value, .0001) * 100 : m.value / m.target * 100));
  const dec = m.unit === "%" || m.unit === "ay" ? 1 : key === "spc" ? 2 : 0;
  return `<article class="hz-kpi ${STATUS[m.status] || ""}" title="${T(m.help || "")}">
    <span>${T(m.label)}</span><div class="hz-kpi-v">${N(m.value, dec)}<small>${m.unit ? T(m.unit) : ""}</small></div>
    <div class="hz-meter"><i style="--w:${pct.toFixed(0)}%"></i></div>
    <small>${T("Hedef")} ${lower ? "≤" : "≥"} ${fmt(m.target, 2)}${m.unit === "%" ? "%" : ""} · n=${m.n ?? 0}</small></article>`;
}
function bars(rows, {max, unit = "", cls = ""} = {}) {
  const top = max ?? Math.max(1, ...rows.map(r => +r.value || 0));
  return `<div class="hz-bars ${cls}">${rows.map((r, i) => `<div class="hz-bar ${r.cls || ""}" style="--i:${i}"><span>${r.label}</span><div><i style="--w:${Math.max(r.value ? 2 : 0, Math.min(100, (+r.value || 0) / top * 100)).toFixed(1)}%"></i></div><b>${r.text ?? fmt(r.value) + unit}</b></div>`).join("")}</div>`;
}
/** Sütun grafiği: aynı eksende bir veya iki seri; hedef çizgisi isteğe bağlı. */
function columns(T, rows, {series, target, max, unit = "%"} = {}) {
  const top = max ?? Math.max(1, target || 0, ...rows.flatMap(r => series.map(s => +r[s.key] || 0)));
  const tgt = target ? `<i class="hz-target" style="bottom:${(target / top * 100).toFixed(1)}%"><em>${T("Hedef")} ${fmt(target)}${unit}</em></i>` : "";
  return `<figure class="hz-cols"><div class="hz-cols-plot">${tgt}${rows.map((r, i) => `<div class="hz-col ${r.pending ? "pending" : ""}" style="--i:${i}" title="${esc0(r.title || "")}">${series.map(s => `<i class="${s.cls}" style="--h:${r[s.key] == null ? 0 : Math.max(1.5, r[s.key] / top * 100).toFixed(1)}%"><b>${r[s.key] == null ? "" : fmt(r[s.key], 0)}</b></i>`).join("")}<small>${r.label}</small></div>`).join("")}</div>
    <figcaption>${series.map(s => `<span><i class="${s.cls}"></i>${T(s.label)}</span>`).join("")}</figcaption></figure>`;
}
const esc0 = s => String(s).replace(/[&<>"]/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;"}[c]));
function donut(parts, center, sub) {
  const tot = parts.reduce((a, p) => a + p.value, 0) || 1; let acc = 0;
  return `<div class="hz-donut"><svg viewBox="0 0 42 42" aria-hidden="true"><circle cx="21" cy="21" r="15.915" class="bg"/>${parts.map((p, i) => { const d = p.value / tot * 100; const s = `<circle cx="21" cy="21" r="15.915" class="${p.cls}" style="--i:${i}" stroke-dasharray="${d.toFixed(2)} ${(100 - d).toFixed(2)}" stroke-dashoffset="${(25 - acc).toFixed(2)}"/>`; acc += d; return s; }).join("")}</svg>
    <div><b>${center}</b><small>${sub}</small></div></div><ul class="hz-legend">${parts.map(p => `<li><i class="${p.cls}"></i>${p.label} <b>${p.value}</b></li>`).join("")}</ul>`;
}
const note = (T, s) => s ? `<p class="hz-note">${T(s)}</p>` : "";
// Küpesi olmayan (yeni doğan) hayvan da karta açılabilsin: boş çizgi yerine "Küpesiz" yazılır.
const animalLink = (h, id, tag) => id ? `<a class="lv-link" href="#buyukbas/hayvan/${h.esc(id)}">${h.esc(tag && tag !== "—" ? tag : h.T("Küpesiz"))}</a>` : h.esc(tag || "—");
function table(h, cols, rows, emptyText = "Kayıt yok.") {
  if (!rows.length) return h.empty(emptyText);
  return `<div class="lv-table-wrap"><table class="lv-table hz-table"><thead><tr>${cols.map(c => `<th>${h.T(c[0])}</th>`).join("")}</tr></thead><tbody>${rows.map((r, i) => `<tr style="--i:${Math.min(i, 20)}">${cols.map(c => `<td>${c[1](r)}</td>`).join("")}</tr>`).join("")}</tbody></table></div>`;
}
async function recordFor(h, animalId, kind, onDone) {
  const c = await h.get({view: "animal", id: animalId});
  h.eventForm(c, kind, onDone);
}

/* ---------------- iş listesi ---------------- */
async function worklist(h) {
  const {T, esc, body, get, post, toast, fmtD} = h;
  const fl = await h.farms();
  let st = {farm: "", days: 0, type: ""};
  try { st = {...st, ...JSON.parse(sessionStorage.getItem("vz-hz-wl") || "{}")}; } catch {}
  const save = () => { try { sessionStorage.setItem("vz-hz-wl", JSON.stringify(st)); } catch {} };
  body.innerHTML = `<div class="hz-wl-head">
      <div class="lv-toolbar"><select data-f aria-label="${T("İşletme")}"><option value="">${T("Tüm işletmeler")}</option>${fl.map(f => `<option value="${esc(f.id)}" ${f.id === st.farm ? "selected" : ""}>${esc(f.name)}</option>`).join("")}</select>
      <div class="hz-seg" role="group" aria-label="${T("Dönem")}">${[[0, "Bugün"], [3, "3 gün"], [7, "7 gün"], [14, "14 gün"]].map(([d, l]) => `<button type="button" data-days="${d}" aria-pressed="${st.days === d}">${T(l)}</button>`).join("")}</div></div>
      <div class="lv-actions">${h.canWrite ? `<a class="button primary hz-cta" href="#buyukbas/tarama">${h.icon("bolt")}<span>${T("Hızlı tarama")}</span></a><button type="button" class="button" data-enroll>${h.icon("clock")}<span>${T("Protokole al")}</span></button>` : ""}
      <a class="button" href="#buyukbas/zeka/portfoy">${h.icon("barn")}<span>${T("İşletmeler panosu")}</span></a></div></div>
    <div data-wl><div class="hz-skel"><i></i><i></i><i></i></div></div>`;
  body.querySelector("[data-f]").onchange = e => { st.farm = e.target.value; save(); load(); };
  body.querySelectorAll("[data-days]").forEach(b => b.onclick = () => { st.days = +b.dataset.days; save(); body.querySelectorAll("[data-days]").forEach(x => x.setAttribute("aria-pressed", x === b)); load(); });
  body.querySelector("[data-enroll]")?.addEventListener("click", () => enrollForm(h, st.farm));
  const box = body.querySelector("[data-wl]");
  async function load() {
    box.innerHTML = `<div class="hz-skel"><i></i><i></i><i></i></div>`;
    const d = await get({view: "herd.worklist", farm: st.farm, days: st.days});
    const types = Object.entries(d.byType).sort((a, b) => b[1] - a[1]);
    if (st.type && !d.byType[st.type]) st.type = "";
    const items = d.items.filter(x => !st.type || x.type === st.type);
    shown = [];
    const groups = {};
    for (const x of items) (groups[x.farm] ??= []).push(x);
    box.innerHTML = `<div class="hz-tiles">
        <article class="hz-tile"><span>${T("Yapılacak iş")}</span>${N(d.count.total)}</article>
        <article class="hz-tile ${d.count.late ? "danger" : "ok"}"><span>${T("Geciken")}</span>${N(d.count.late)}</article>
        <article class="hz-tile ${d.count.urgent ? "warn" : ""}"><span>${T("Öncelikli")}</span>${N(d.count.urgent)}</article>
        <article class="hz-tile"><span>${T("İşletme")}</span>${N(Object.keys(groups).length)}</article></div>
      ${types.length ? `<div class="hz-chips" role="group" aria-label="${T("İş türü")}"><button type="button" data-type="" aria-pressed="${!st.type}">${T("Tümü")} <b>${d.count.total}</b></button>${types.map(([k, n]) => `<button type="button" data-type="${k}" aria-pressed="${st.type === k}">${h.icon(TYPE[k]?.[1] || "info", 14)}${T(TYPE[k]?.[0] || k)} <b>${n}</b></button>`).join("")}</div>` : ""}
      ${items.length ? Object.entries(groups).map(([farm, list]) => `<section class="lv-card hz-wl-card"><header><h2>${esc(farm)}</h2>${h.chip(list.length)}</header><div class="hz-wl">${list.map((x, i) => row(x, i)).join("")}</div></section>`).join("")
        : `<div class="hz-done">${h.icon("check", 40)}<b>${T("Bu dönem için bekleyen iş yok.")}</b><p class="lv-muted">${T("Yeni kayıtlar girildikçe liste kendiliğinden güncellenir.")}</p></div>`}`;
    animate(box);
    box.querySelectorAll("[data-type]").forEach(b => b.onclick = () => { st.type = b.dataset.type; save(); load(); });
    box.querySelectorAll("[data-act]").forEach(b => b.onclick = () => act(b));
  }
  const today = h.today();
  let shown = [];
  function row(x, i) {
    const late = x.due < today, actions = [];
    if (h.canWrite) {
      if (x.type === "protocol") { actions.push(["done", x.kind ? "Kaydet ve tamamla" : "Yapıldı", "primary"]); actions.push(["skip", "Atla", ""]); }
      else if (x.type === "message") actions.push(["seen", "Okundu", "primary"]);
      else if (x.kind && !["dose", "case"].includes(x.kind)) actions.push(["rec", "Kaydet", "primary"]);
    }
    if (x.animal) actions.push(["open", "Kart", ""]);
    const n = shown.push(x) - 1;
    return `<div class="hz-wl-row p${x.prio} ${late ? "late" : ""}" style="--i:${Math.min(i, 20)}" data-row>
      <span class="hz-wl-ic">${h.icon(TYPE[x.type]?.[1] || "info", 18)}</span>
      <div class="hz-wl-main"><b>${esc(x.tag || "—")}</b> <span>${T(x.title)}</span>${x.detail ? `<small>${T(x.detail)}</small>` : ""}</div>
      <span class="hz-wl-due">${late ? h.chip(T("Gecikti") + " · " + fmtD(x.due), "danger") : x.due === today ? h.chip(T("Bugün"), "warn") : h.chip(fmtD(x.due))}${x.hour ? h.chip("⏰ " + esc(x.hour)) : ""}</span>
      <div class="hz-wl-act">${actions.map(([k, l, c]) => `<button type="button" class="button ${c}" data-act="${k}" data-i="${n}">${T(l)}</button>`).join("")}</div></div>`;
  }
  async function act(btn) {
    const x = shown[+btn.dataset.i]; if (!x) return;
    const r = btn.closest("[data-row]");
    const gone = () => { r.classList.add("hz-gone"); setTimeout(load, still() ? 0 : 420); };
    try {
      if (btn.dataset.act === "open") return h.go("hayvan/" + x.animal);
      if (btn.dataset.act === "seen") { btn.disabled = true; await post({op: "herd.msg.seen", id: x.run}); toast(T("Okundu olarak işaretlendi.")); return gone(); }
      if (btn.dataset.act === "skip") { btn.disabled = true; await post({op: "herd.step", run: x.run, idx: x.idx, skip: true}); toast(T("Adım atlandı.")); return gone(); }
      if (btn.dataset.act === "done" && !x.kind) { btn.disabled = true; await post({op: "herd.step", run: x.run, idx: x.idx}); toast(T("Adım tamamlandı.")); return gone(); }
      if (!x.kind || x.kind === "dose" || !x.animal) return;
      await recordFor(h, x.animal, x.kind, x.type === "protocol" ? async res => { if (res?.id || res?.queued) await post({op: "herd.step", run: x.run, idx: x.idx, event: res.id || ""}); } : null);
    } catch (e) { toast(e.message, true); btn.disabled = false; }
  }
  await load();
}

async function enrollForm(h, farm) {
  const {T, esc, get, post, ask, toast} = h;
  const [pr, an] = await Promise.all([get({view: "herd.protocols"}), get({view: "animals", farm, limit: 200, status: "aktif"})]);
  const females = an.animals.filter(a => a.sex === "D");
  ask(T("Protokole al"), [
    ["protocol", "Protokol", "select", {required: true, items: pr.protocols.map(p => [p.id, `${T(p.name)}${p.builtin ? "" : " ★"}`])}],
    ["start", "Başlangıç günü", "date", {required: true, value: h.today()}],
    ["html", "", "html", {html: `<div class="hz-steps" data-steps></div><fieldset class="hz-pick"><legend>${T("Hayvanlar")} <button type="button" class="lv-link" data-all>${T("Tümünü seç")}</button></legend>
      <input type="search" data-q placeholder="${T("Küpe / ad / grup ile süz")}"><div data-list>${females.map(a => `<label class="lv-check" data-s="${esc(((a.tag || "") + " " + (a.name || "") + " " + (a.grp || "") + " " + (a.flags?.repro || "")).toLocaleLowerCase())}"><input type="checkbox" name="a_${esc(a.id)}"><span><b>${esc(a.tag || a.name || "—")}</b> <small>${T(a.speciesLabel)} · ${esc(a.grp || "")} · ${T(a.flags?.repro || "")}</small></span></label>`).join("") || `<p class="lv-muted">${T("Dişi hayvan bulunamadı.")}</p>`}</div></fieldset>`}]],
    d => {
      const animals = Object.keys(d).filter(k => k.startsWith("a_") && d[k]).map(k => k.slice(2));
      if (!animals.length) throw new Error(T("En az bir hayvan seçin."));
      return post({op: "herd.enroll", protocol: d.protocol, start: d.start, animals, opKey: h.opKey()}).then(r => { setTimeout(() => toast(`${T("Protokole alındı")}: ${r.enrolled}${r.skipped.length ? ` · ${T("Atlanan")}: ${r.skipped.map(s => `${s.tag} (${T(s.reason)})`).join(", ")}` : ""}`, !!r.skipped.length)); return false; });
    }, {label: "Protokole al", after: f => {
      const sel = f.querySelector("[name=protocol]"), box = f.querySelector("[data-steps]");
      const paint = () => { const p = pr.protocols.find(x => x.id === sel.value); box.innerHTML = p ? `<p class="lv-muted">${T(p.purpose || "")}</p><ol class="hz-timeline">${p.steps.map(s => `<li><b>${T("Gün")} ${s.day}</b><span>${T(s.title)}</span></li>`).join("")}</ol>` : ""; };
      sel.onchange = paint; paint();
      const q = f.querySelector("[data-q]"); q.oninput = () => { const v = q.value.toLocaleLowerCase(); f.querySelectorAll("[data-s]").forEach(l => l.hidden = v && !l.dataset.s.includes(v)); };
      f.querySelector("[data-all]").onclick = () => f.querySelectorAll("[data-s]:not([hidden]) input").forEach(c => c.checked = true);
    }});
}

/* ---------------- ahır başı hızlı tarama ---------------- */
const MODES = {
  pregcheck: {label: "Gebelik muayenesi", kind: "pregcheck", buttons: [["gebe", "Gebe", "ok"], ["bos", "Boş", "danger"], ["supheli", "Şüpheli", "warn"]], body: v => ({result: v, method: "ultrason"}), female: true},
  bcs: {label: "Vücut kondisyonu (BCS)", kind: "bcs", buttons: ["1.5", "2", "2.25", "2.5", "2.75", "3", "3.25", "3.5", "3.75", "4", "4.5", "5"].map(v => [v, v, ""]), body: v => ({score: v})},
  hoof: {label: "Lokomosyon skoru", kind: "hoof", buttons: [1, 2, 3, 4, 5].map(v => [v, String(v), v >= 4 ? "danger" : v === 3 ? "warn" : "ok"]), body: v => ({score: v, feet: {}})},
  famacha: {label: "FAMACHA", kind: "famacha", buttons: [[1, "1", "fam1"], [2, "2", "fam2"], [3, "3", "fam3"], [4, "4", "fam4"], [5, "5", "fam5"]], body: v => ({score: v}), small: true},
  weight: {label: "Tartım", kind: "weight", input: "kg", body: v => ({kg: v, source: "tarti"})},
  heat: {label: "Kızgınlık gözlemi", kind: "heat", buttons: [["gozlem", "Kızgın", "warn"]], body: v => ({source: v}), female: true},
};
async function chute(h) {
  const {T, esc, body, get, post, toast} = h;
  const fl = await h.farms();
  let st = {farm: "", mode: "pregcheck"};
  try { st = {...st, ...JSON.parse(localStorage.getItem("vz-hz-chute") || "{}")}; } catch {}
  if (st.farm && !fl.some(f => f.id === st.farm)) st.farm = "";
  if (!MODES[st.mode]) st.mode = "pregcheck";
  const save = () => { try { localStorage.setItem("vz-hz-chute", JSON.stringify(st)); } catch {} };
  if (!fl.length) { body.innerHTML = h.empty("Önce bir işletme ekleyin."); return; }
  body.innerHTML = `<section class="hz-chute">
    <div class="hz-chute-top"><label><span>${T("İşletme")}</span><select data-f><option value="">${T("Tüm işletmeler")}</option>${fl.map(f => `<option value="${esc(f.id)}" ${f.id === st.farm ? "selected" : ""}>${esc(f.name)}</option>`).join("")}</select></label>
      <div class="hz-seg hz-modes" role="group" aria-label="${T("Tarama türü")}">${Object.entries(MODES).map(([k, m]) => `<button type="button" data-mode="${k}" aria-pressed="${k === st.mode}">${T(m.label)}</button>`).join("")}</div></div>
    <div class="hz-chute-find"><label class="hz-big"><span>${T("Küpe no (son haneler yeterli)")}</span><input data-tag inputmode="search" autocomplete="off" enterkeyhint="go" placeholder="${T("Örn. 1234")}"></label><div class="hz-hits" data-hits></div></div>
    <div class="hz-chute-card" data-card hidden></div>
    <div class="hz-chute-log"><header><b>${T("Bu oturumda")}</b> <span data-cnt>0</span> <button type="button" class="lv-link" data-next hidden>${T("Sıradaki hayvan")} →</button></header><ol data-log></ol></div></section>`;
  let animals = [], cur = null, count = 0;
  const tagIn = body.querySelector("[data-tag]"), hits = body.querySelector("[data-hits]"), cardEl = body.querySelector("[data-card]");
  async function loadAnimals() {
    animals = []; let off = 0;
    do { const r = await get({view: "animals", farm: st.farm, limit: 200, offset: off}); animals.push(...r.animals); off += 200; if (off >= r.total || off >= 3000) break; } while (true);
  }
  body.querySelector("[data-f]").onchange = async e => { st.farm = e.target.value; save(); await loadAnimals(); pick(null); tagIn.focus(); };
  body.querySelectorAll("[data-mode]").forEach(b => b.onclick = () => { st.mode = b.dataset.mode; save(); body.querySelectorAll("[data-mode]").forEach(x => x.setAttribute("aria-pressed", x === b)); if (cur) pick(cur); tagIn.focus(); });
  const norm = s => String(s || "").toLocaleLowerCase().replace(/[\s.-]/g, "");
  tagIn.oninput = () => {
    const q = norm(tagIn.value); if (!q) { hits.innerHTML = ""; return; }
    const m = animals.filter(a => norm(a.tag).endsWith(q) || norm(a.tag).includes(q) || norm(a.name).includes(q)).slice(0, 8);
    hits.innerHTML = m.map(a => `<button type="button" data-pick="${esc(a.id)}"><b>${esc(a.tag || a.name)}</b><small>${T(a.speciesLabel)} · ${esc(a.farm_name || "")}${a.grp ? " · " + esc(a.grp) : ""}${a.flags?.repro ? " · " + T(a.flags.repro) : ""}</small></button>`).join("") || `<p class="lv-muted">${T("Eşleşen hayvan yok.")}</p>`;
    hits.querySelectorAll("[data-pick]").forEach(b => b.onclick = () => pick(animals.find(a => a.id === b.dataset.pick)));
  };
  tagIn.onkeydown = e => { if (e.key === "Enter") { e.preventDefault(); hits.querySelector("[data-pick]")?.click(); } };
  function pick(a) {
    cur = a; hits.innerHTML = "";
    if (!a) { cardEl.hidden = true; return; }
    const m = MODES[st.mode];
    tagIn.value = "";
    const bad = m.female && a.sex !== "D" ? T("Bu kayıt yalnız dişi hayvan için girilir.") : "";
    cardEl.hidden = false;
    cardEl.innerHTML = `<div class="hz-chute-id"><b>${esc(a.tag || a.name)}</b><span>${T(a.speciesLabel)} · ${esc(a.sex === "D" ? T("Dişi") : T("Erkek"))} · ${esc(a.farm_name || "")}${a.grp ? " · " + esc(a.grp) : ""}</span>
        <div class="lv-chips">${a.flags?.repro ? h.chip(T(a.flags.repro)) : ""}${a.flags?.milk ? h.chip(T("Süt arınması"), "warn") : ""}${a.flags?.meat ? h.chip(T("Et arınması"), "danger") : ""}${a.flags?.cases ? h.chip(T("Açık vaka") + ": " + a.flags.cases, "danger") : ""}</div></div>
      ${bad ? `<p class="lv-bad">${bad}</p>` : m.input ? `<form class="hz-chute-in" data-in><input name="v" inputmode="decimal" required placeholder="${T("kg")}" aria-label="${T(m.label)}"><button class="button primary hz-big-btn">${T("Kaydet")}</button></form>`
        : `<div class="hz-pad ${m.small ? "five" : ""}">${m.buttons.map(([v, l, c]) => `<button type="button" class="hz-big-btn ${c}" data-v="${esc(v)}">${T(l)}</button>`).join("")}</div>`}`;
    cardEl.querySelectorAll("[data-v]").forEach(b => b.onclick = () => rec(b.dataset.v, b));
    cardEl.querySelector("[data-in]")?.addEventListener("submit", e => { e.preventDefault(); rec(String(e.target.v.value).replace(",", "."), e.target.querySelector("button")); });
    cardEl.querySelector("[data-in] input")?.focus();
    if (st.mode === "hoof" && !bad) {
      const gb = document.createElement("button"); gb.type = "button"; gb.className = "lv-link"; gb.textContent = T("Videodan değerlendir");
      gb.onclick = () => import("./gait-scorer.js?v=1").then(m => m.openGaitScorer({animal: a.tag || a.name || "", onResult: v => { const b = cardEl.querySelector(`[data-v="${v}"]`); if (b && cur === a) rec(String(v), b); }})).catch(e => toast(e.message, true));
      cardEl.append(gb);
    }
  }
  async function rec(v, btn) {
    const a = cur, m = MODES[st.mode]; if (!a) return;
    btn.disabled = true;
    try {
      const r = await post({op: "event.add", animal: a.id, kind: m.kind, at: h.when(), ...m.body(v)}, {queue: true});
      count++; body.querySelector("[data-cnt]").textContent = count;
      const li = document.createElement("li");
      li.innerHTML = `<b>${esc(a.tag || a.name)}</b><span>${T(m.label)}: ${T(m.buttons?.find(x => String(x[0]) === String(v))?.[1] || v)}</span>${r.queued ? h.chip(T("Bekliyor"), "warn") : h.chip("✓", "ok")}${r.id ? `<button type="button" class="lv-link" data-undo="${esc(r.id)}">${T("Geri al")}</button>` : ""}`;
      body.querySelector("[data-log]").prepend(li);
      li.querySelector("[data-undo]")?.addEventListener("click", async ev => { try { await post({op: "event.void", id: ev.target.dataset.undo, reason: T("Hızlı taramada yanlış giriş")}); li.classList.add("void"); ev.target.remove(); } catch (e) { toast(e.message, true); } });
      cardEl.classList.remove("hz-flash"); void cardEl.offsetWidth; cardEl.classList.add("hz-flash");
      a.flags = a.flags || {};
      setTimeout(() => { pick(null); tagIn.focus(); }, still() ? 0 : 380);
    } catch (e) { toast(e.message, true); btn.disabled = false; }
  }
  await loadAnimals();
  tagIn.focus();
}

/* ---------------- bölümler ---------------- */
async function kpi(h) {
  const {T, esc, box, get, farm} = h;
  let sp = "buyuk"; try { sp = sessionStorage.getItem("vz-hz-sp") || "buyuk"; } catch {}
  const d = await get({view: "herd.kpi", farm, species: sp});
  const m = d.metrics, keys = ["pr", "hdr", "cr", "fscr", "spc", "dimFirst", "daysOpen", "ci", "loss", "afc"];
  const cyc = d.cycles.map(c => ({label: h.fmtD(c.start).slice(0, 5), hdr: c.hdr, pr: c.pr, pending: c.pending, title: `${h.fmtD(c.start)} – ${h.fmtD(c.end)} · ${T("Uygun")}: ${c.eligible} · ${T("Tohumlanan")}: ${c.bred} · ${T("Gebe")}: ${c.preg}`}));
  box.innerHTML = `<div class="hz-seg" role="group">${[["buyuk", "Sığır ve manda"], ["kucuk", "Koyun ve keçi"]].map(([k, l]) => `<button type="button" data-sp="${k}" aria-pressed="${k === sp}">${T(l)}</button>`).join("")}</div>
    <div class="hz-kpis">${keys.map(k => kpiTile(T, m[k], k)).join("")}</div>
    ${h.card("21 günlük döngüler", columns(T, cyc, {series: [{key: "hdr", label: "Tohumlama oranı", cls: "s2"}, {key: "pr", label: "Gebelik oranı", cls: "s1"}], target: m.pr.target}) + note(T, d.assumptions.note))}
    <div class="lv-cols">
      ${h.card("Tohumlama yöntemine göre başarı", d.byMethod.length ? bars(d.byMethod.map(x => ({label: `${T(x.label)} <small>n=${x.n}</small>`, value: x.cr, text: fmt(x.cr) + "%"})), {max: 100}) : h.empty("Sonucu bilinen tohumlama yok."))}
      ${h.card("Sürüden çıkışlar (12 ay)", d.exits.total ? `<div class="hz-mini"><span>${T("Toplam")} ${N(d.exits.total)}</span><span>${T("İlk 60 gün")} ${N(d.exits.earlyPct, 1)}%</span><span>${T("Yıllık oran")} ${N(d.exits.rate, 1)}%</span></div>` + bars(d.exits.reasons.map(r => ({label: T(r.label), value: r.n, text: String(r.n)}))) : h.empty("Son 12 ayda çıkış yok."))}
    </div>
    ${h.card(`${T("Dikkat isteyen inekler")} (${d.problemTotal})`, table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["İşletme", r => esc(r.farm)], ["Laktasyon günü", r => r.dim], ["Tohumlama", r => r.services], ["Neden", r => r.why.map(w => h.chip(T(w), "warn")).join(" ")]], d.problem, "Sorunlu inek yok."))}`;
  box.querySelectorAll("[data-sp]").forEach(b => b.onclick = () => { try { sessionStorage.setItem("vz-hz-sp", b.dataset.sp); } catch {} kpi(h).then(() => animate(box)); });
}

async function gecis(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.transition", farm});
  const lv = {yuksek: ["Yüksek", "danger"], orta: ["Orta", "warn"], dusuk: ["Düşük", "ok"]};
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile"><span>${T("Taze inek (0–30 gün)")}</span>${N(d.fresh.length)}</article>
      <article class="hz-tile danger"><span>${T("Yüksek risk")}</span>${N(d.fresh.filter(x => x.level === "yuksek").length)}</article>
      <article class="hz-tile"><span>${T("Doğuma ≤21 gün")}</span>${N(d.close.length)}</article>
      <article class="hz-tile ${d.checkedPct != null && d.checkedPct < 80 ? "warn" : "ok"}"><span>${T("Kontrol edilen doğum")}</span>${N(d.checkedPct, 1)}<small>%</small></article></div>
    ${h.card("Taze inekler (risk sırasıyla)", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["Gün", r => r.dim], ["Risk", r => h.chip(`${T(lv[r.level][0])} · ${r.score}`, lv[r.level][1])], ["Bulgular", r => r.why.map(w => T(w)).join(", ") || "—"], ["Son kontrol", r => r.lastCheck ? h.fmtD(r.lastCheck) : h.chip(T("Yok"), "warn")],
      ["", r => h.canWrite ? `<button type="button" class="button" data-fresh="${esc(r.id)}">${T("Kontrol kaydı")}</button>` : ""]], d.fresh, "Son 30 günde doğuran inek yok."))}
    <div class="lv-cols">${h.card("Geçiş dönemi hastalık sıklığı (12 ay)", d.calvings ? bars(d.incidence.map(x => ({label: `${T(x.label)} <small>${T("hedef")} ≤${x.target}%</small>`, value: x.pct || 0, text: `${fmt(x.pct)}% (${x.n})`, cls: STATUS[x.status]})), {max: Math.max(20, ...d.incidence.map(x => x.pct || 0))}) : h.empty("Doğum kaydı yok."))}
      ${h.card("Doğuma yaklaşanlar (yakın kuru)", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["Beklenen", r => h.fmtD(r.expected)], ["Gün", r => r.days], ["BCS", r => fmt(r.bcs, 2)], ["", r => r.risk === "dikkat" ? h.chip(T("Dikkat"), "warn") : ""]], d.close, "21 gün içinde beklenen doğum yok."))}</div>
    ${note(T, d.assumptions)}`;
  box.querySelectorAll("[data-fresh]").forEach(b => b.onclick = () => recordFor(h, b.dataset.fresh, "fresh"));
}

async function meme(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.udder", farm});
  const c = d.classes;
  const tank = d.tank.filter(t => t.scc != null).slice(-30);
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile ${d.highPct > 25 ? "danger" : d.highPct > 15 ? "warn" : "ok"}"><span>${T("Yüksek SHS'li inek")}</span>${N(d.highPct, 1)}<small>%</small></article>
      <article class="hz-tile ${d.newPct > 10 ? "warn" : "ok"}"><span>${T("Yeni enfeksiyon")}</span>${N(d.newPct, 1)}<small>%</small></article>
      <article class="hz-tile ${d.clinical.rate > d.clinical.target ? "danger" : "ok"}"><span>${T("Klinik mastitis / 100 inek-yıl")}</span>${N(d.clinical.rate, 1)}</article>
      <article class="hz-tile"><span>${T("Kuru dönem iyileşme")}</span>${N(d.dry.curePct, 1)}<small>%</small></article></div>
    <div class="lv-cols">${h.card("Somatik hücre sınıfları (son test)", d.tested ? donut([{label: T("Sağlıklı"), value: c.saglikli, cls: "c-ok"}, {label: T("İyileşti"), value: c.iyilesti, cls: "c-info"}, {label: T("Yeni enfeksiyon"), value: c.yeni, cls: "c-warn"}, {label: T("Kronik"), value: c.kronik, cls: "c-bad"}], d.tested, T("test edilen")) : h.empty("Son 60 günde somatik hücre testi yok."))}
      ${h.card("Klinik vakalarda meme lobu", d.clinical.cases ? `<div class="hz-udder">${Object.entries({SO: "Sol ön", RO: "Sağ ön", SA: "Sol arka", RA: "Sağ arka"}).map(([k, l]) => `<div style="--a:${Math.min(1, d.clinical.quarters[k] / Math.max(1, ...Object.values(d.clinical.quarters)))}"><b>${d.clinical.quarters[k]}</b><span>${T(l)}</span></div>`).join("")}</div><p class="lv-muted">${T("Tekrarlayan vaka")}: ${d.clinical.repeat}</p>` : h.empty("Son 12 ayda klinik mastitis yok."))}</div>
    ${h.card("Tank sütü somatik hücre (son 30 kayıt)", tank.length ? columns(T, tank.map(t => ({label: t.day.slice(8, 10), v: Math.round(t.scc / 1000), title: `${h.fmtD(t.day)} · ${fmt(t.liters, 0)} L`})), {series: [{key: "v", label: "Bin hücre / mL", cls: "s1"}], target: d.threshold / 1000, unit: ""}) : h.empty("Tank kaydı yok."))}
    ${h.card("En yüksek SHS'li inekler", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["SHS", r => fmt(r.scc / 1000, 0) + "k"], ["Önceki", r => r.prev == null ? "—" : fmt(r.prev / 1000, 0) + "k"], ["Lineer skor", r => fmt(r.ls)], ["Sınıf", r => h.chip(T({yeni: "Yeni", kronik: "Kronik", iyilesti: "İyileşti", saglikli: "Sağlıklı"}[r.class]), {yeni: "warn", kronik: "danger", iyilesti: "ok", saglikli: "ok"}[r.class])], ["Tank payı", r => r.share == null ? "—" : fmt(r.share) + "%"]], d.top))}
    ${note(T, d.assumptions)}`;
}

async function tirnak(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.hoof", farm});
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile ${d.prevalence > d.target ? "danger" : "ok"}"><span>${T("Topallık yaygınlığı")}</span>${N(d.prevalence, 1)}<small>%</small></article>
      <article class="hz-tile"><span>${T("Skorlanan hayvan")}</span>${N(d.scored)}</article><article class="hz-tile danger"><span>${T("Ağır topal (≥4)")}</span>${N(d.severe)}</article>
      <article class="hz-tile warn"><span>${T("Kontrolü gelen")}</span>${N(d.recheck.length)}</article></div>
    <div class="lv-cols">${h.card("Lezyonlar", d.lesions.length ? bars(d.lesions.map(x => ({label: T(x.label), value: x.n, text: String(x.n)}))) : h.empty("Lezyon kaydı yok."))}
      ${h.card("Ayaklara göre", `<div class="hz-udder">${Object.entries({SO: "Sol ön", RO: "Sağ ön", SA: "Sol arka", RA: "Sağ arka"}).map(([k, l]) => `<div style="--a:${Math.min(1, d.legs[k] / Math.max(1, ...Object.values(d.legs)))}"><b>${d.legs[k]}</b><span>${T(l)}</span></div>`).join("")}</div>`)}</div>
    ${h.card("Aylık topallık oranı", d.monthly.length ? columns(T, d.monthly.map(m => ({label: m.month.slice(5), v: m.pct, title: `${m.month} · n=${m.n}`})), {series: [{key: "v", label: "Topal %", cls: "s1"}], target: d.target}) : h.empty("Skor kaydı yok."))}
    <div class="lv-cols">${h.card("Topal hayvanlar", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["Skor", r => h.chip(r.score, r.score >= 4 ? "danger" : "warn")], ["Lezyon", r => esc(r.lesion || "—")], ["Tarih", r => h.fmtD(r.at)]], d.lameList, "Topal hayvan yok."))}
      ${h.card("Kontrol listesi", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["Kontrol", r => h.fmtD(r.recheck)], ["Son skor", r => fmt(r.score)]], d.recheck, "Yaklaşan kontrol yok."))}</div>
    ${note(T, d.assumptions)}`;
}

async function genc(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.youngstock", farm});
  const st = {hazir: ["Tohumlamaya hazır", "ok"], geride: ["Büyümede geride", "danger"], buyuyor: ["Büyüyor", ""], tohumlandi: ["Tohumlandı", "ok"], "tartim-yok": ["Tartım yok", "warn"]};
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile"><span>${T("Doğan yavru (12 ay)")}</span>${N(d.born)}</article>
      <article class="hz-tile ${d.mortality.pct > d.mortality.target ? "danger" : "ok"}"><span>${T("Yavru ölümü (0–90 gün)")}</span>${N(d.mortality.pct, 1)}<small>%</small></article>
      <article class="hz-tile ${d.passive.fptPct > d.passive.target ? "danger" : "ok"}"><span>${T("Pasif transfer yetersizliği")}</span>${N(d.passive.fptPct, 1)}<small>%</small></article>
      <article class="hz-tile"><span>${T("Sütten kesim öncesi GCAA")}</span>${N(d.adg.avg, 2)}<small>kg</small></article></div>
    <div class="lv-cols">${h.card("Kolostrum yönetimi", `<div class="hz-mini"><span>${T("Brix ≥%22")} ${N(d.colostrum.brixGood, 1)}%</span><span>${T("İlk 2 saatte")} ${N(d.colostrum.within2h, 1)}%</span><span>${T("İlk 6 saatte")} ${N(d.colostrum.within6h, 1)}%</span><span>${T("Ort. Brix")} ${N(d.colostrum.brixAvg, 1)}</span></div>`)}
      ${h.card("Pasif bağışıklık (serum total protein)", d.passive.n ? donut([{label: T("Mükemmel"), value: d.passive.classes.mukemmel, cls: "c-ok"}, {label: T("İyi"), value: d.passive.classes.iyi, cls: "c-info"}, {label: T("Orta"), value: d.passive.classes.orta, cls: "c-warn"}, {label: T("Zayıf"), value: d.passive.classes.zayif, cls: "c-bad"}], d.passive.n, T("ölçülen")) : h.empty("Serum total protein ölçümü yok."))}</div>
    ${h.card("Düveler", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["Yaş (ay)", r => fmt(r.age)], ["Ağırlık", r => r.weight ? fmt(r.weight, 0) + " kg" : "—"], ["Hedef", r => r.target + " kg"], ["Ergin %", r => r.pctMature == null ? "—" : `<div class="hz-meter sm"><i style="--w:${Math.min(100, r.pctMature / .55)}%"></i></div>${r.pctMature}%`], ["Durum", r => h.chip(T(st[r.state][0]), st[r.state][1])]], d.heifers, "6–30 aylık düve yok."))}
    ${h.card("Yavrular", table(h, [["Yavru", r => animalLink(h, r.id, r.tag)], ["Yaş (gün)", r => r.age], ["Brix", r => fmt(r.brix)], ["Kolostrum saati", r => fmt(r.hours)], ["Serum TP", r => r.tp == null ? "—" : h.chip(fmt(r.tp), r.tpClass === "zayif" ? "danger" : r.tpClass === "orta" ? "warn" : "ok")], ["GCAA", r => fmt(r.adg, 2)], ["", r => r.died ? h.chip(T("Öldü"), "danger") : ""]], d.calves, "Son 12 ayda doğan yavru yok."))}
    <p class="hz-note"><span>${T("İlk buzağılama yaşı")}:</span> <b>${fmt(d.afc.avg)}</b> <span>${T("ay")}</span> <small>n=${d.afc.n} · ${T("hedef")} ≤${d.afc.target}</small> · <span>${T("Ölü doğum")}:</span> <b>${fmt(d.mortality.stillbornPct)}%</b></p>${note(T, d.assumptions)}`;
}

async function besi(h) {
  const {T, esc, box, get, post, farm, ask} = h;
  const d = await get({view: "herd.feedlot", farm, period: 30});
  box.innerHTML = `<div class="lv-actions">${h.canWrite ? `<button type="button" class="button primary" data-feed>${h.icon("chart")}<span>${T("Günlük yem kaydı")}</span></button>` : ""}</div>
    ${d.groups.length ? d.groups.map(g => `<section class="lv-card hz-group"><header><h2>${esc(g.farm)} · ${esc(g.grp)}</h2>${h.chip(g.head + " " + T("baş"))}</header>
      <div class="hz-mini"><span>${T("Ort. ağırlık")} ${N(g.avgWeight, 0)} kg</span><span>${T("GCAA")} ${N(g.adg, 2)} kg</span><span>${T("Yem dönüşüm oranı")} ${N(g.fcr, 2)}</span><span>${T("Kg artış maliyeti")} ${N(g.costPerKg, 2)}</span><span>${T("Hayvan başı KM/gün")} ${N(g.dmPerHead, 1)} kg</span>
      <span>${T("Satış ağırlığına")} ${g.readyDate ? h.fmtD(g.readyDate) : "—"}</span></div>
      ${g.slow.length ? `<p class="lv-warn">${T("Grup ortalamasının %70'inin altında büyüyen")}: ${g.slow.map(a => animalLink(h, a.id, a.tag)).join(", ")}</p>` : ""}
      ${g.feedDays ? "" : `<p class="lv-muted">${T("Bu grup için son 30 günde yem kaydı yok; yem dönüşüm oranı hesaplanamaz.")}</p>`}
      <details><summary>${T("Hayvanlar")}</summary>${table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["Son ağırlık", r => fmt(r.kg, 0) + " kg"], ["Tarih", r => h.fmtD(r.at)], ["GCAA", r => fmt(r.adg, 2)], ["Satışa hazır", r => r.ready ? h.fmtD(r.ready) : "—"]], g.animals)}</details></section>`).join("")
      : h.empty("Tartım kaydı olan grup yok. Hayvan kartından veya Hızlı taramadan tartım girin.")}${note(T, d.assumptions)}`;
  box.querySelector("[data-feed]")?.addEventListener("click", async () => {
    const fl = await h.farms();
    ask(T("Günlük yem kaydı"), [["farm", "İşletme", "select", {items: fl.map(f => [f.id, f.name]), value: farm || fl[0]?.id, required: true}], ["group", "Grup / padok", "text", {placeholder: T("Örn. Besi-1")}],
      ["day", "Gün", "date", {value: h.today(), max: h.today(), required: true}], ["head", "Hayvan sayısı", "number", {min: 0}], ["kgAsfed", "Verilen yem (kg, yaş)", "number", {step: "0.1", min: 0}],
      ["dmPct", "Kuru madde %", "number", {step: "1", min: 10, max: 100, value: 50}], ["kgDm", "Kuru madde (kg) — boşsa hesaplanır", "number", {step: "0.1", min: 0}], ["cost", "Yem maliyeti", "number", {step: "0.01", min: 0}], ["note", "Not", "text", {wide: true}]],
      dd => post({op: "herd.feed.save", ...dd}));
  });
}

async function kucukbas(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.smallrum", farm});
  const f = d.famacha, l = d.lambing;
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile ${f.anemicPct > 20 ? "danger" : "ok"}"><span>${T("FAMACHA 4–5")}</span>${N(f.anemicPct, 1)}<small>%</small></article>
      <article class="hz-tile"><span>${T("Kuzulama oranı")}</span>${N(l.rate, 1)}<small>%</small></article><article class="hz-tile"><span>${T("Doğuran başına yavru")}</span>${N(l.prolificacy, 2)}</article>
      <article class="hz-tile"><span>${T("Yavru yaşama")}</span>${N(l.survival, 1)}<small>%</small></article></div>
    <div class="lv-cols">${h.card("FAMACHA dağılımı (son 60 gün)", f.scored ? `<div class="hz-fam">${[1, 2, 3, 4, 5].map(k => `<div class="fam${k}" style="--h:${(f.dist[k] / Math.max(1, ...Object.values(f.dist)) * 100).toFixed(0)}%"><i></i><b>${f.dist[k]}</b><span>${k}</span></div>`).join("")}</div>` : h.empty("FAMACHA kaydı yok."))}
      ${h.card("İlaç etkinliği (FECRT)", table(h, [["Grup", r => esc(r.group)], ["Ürün", r => esc(r.product || "—")], ["Önce", r => fmt(r.preMean, 0)], ["Sonra", r => fmt(r.postMean, 0)], ["Azalma", r => r.reduction == null ? "—" : fmt(r.reduction) + "%"], ["Sonuç", r => h.chip(T({etkili: "Etkili", supheli: "Şüpheli", direnc: "Direnç kuşkusu", bekliyor: "Sonraki sayım bekleniyor"}[r.verdict]), {etkili: "ok", supheli: "warn", direnc: "danger", bekliyor: ""}[r.verdict])]], d.fecrt, "Dışkı yumurta sayımı kaydı yok."))}</div>
    ${h.card("Hedefli seçici tedavi listesi", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["İşletme", r => esc(r.farm)], ["FAMACHA", r => h.chip(r.score, r.score >= 4 ? "danger" : "warn")], ["Tarih", r => h.fmtD(r.at)], ["İlaçlandı", r => r.treated ? "✓" : ""]], f.treat, "İlaç gerektiren hayvan yok."))}
    <p class="hz-note">${[["Katıma alınan", l.joined], ["Doğuran", l.lambed], ["Doğan yavru", l.lambs], ["Doğurganlık", fmt(l.fertility) + "%"], ["Ort. yapağı", fmt(d.fleece.avg, 2) + " kg"], ["Ort. BCS", fmt(d.bcs.avg, 2)]].map(([k, v]) => `<span>${T(k)}:</span> <b>${v}</b>`).join(" · ")}</p>${note(T, d.assumptions)}`;
}

async function amu(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.amu", farm});
  const cat = {B: ["Kısıtlı (B)", "danger"], C: ["Dikkatli (C)", "warn"], D: ["İhtiyatlı (D)", "ok"]};
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile"><span>${T("Antimikrobiyal hayvan-gün")}</span>${N(d.treatmentDays)}</article>
      <article class="hz-tile"><span>${T("1000 hayvan-gün başına")}</span>${N(d.ti1000, 2)}</article>
      <article class="hz-tile ${d.criticalPct > 10 ? "danger" : d.criticalPct > 0 ? "warn" : "ok"}"><span>${T("Kritik önemli (B) payı")}</span>${N(d.criticalPct, 1)}<small>%</small></article>
      <article class="hz-tile"><span>${T("Meme içi uygulama")}</span>${N(d.routes.meme)}</article></div>
    <div class="lv-cols">${h.card("Sınıflara göre", d.classes.length ? bars(d.classes.map(c => ({label: `${T(c.class)} ${h.chip(T(cat[c.cat][0]), cat[c.cat][1])}`, value: c.n, text: String(c.n), cls: cat[c.cat][1]}))) : h.empty("Bu dönemde antimikrobiyal uygulama yok."))}
      ${h.card("İşletmelere göre", table(h, [["İşletme", r => esc(r.farm)], ["Hayvan-gün", r => r.n], ["Kritik (B)", r => r.critical], ["B payı", r => h.chip(fmt(r.criticalPct) + "%", r.criticalPct > 10 ? "danger" : r.criticalPct > 0 ? "warn" : "ok")]], d.farms))}</div>
    ${h.card("Aylık eğilim", d.monthly.length ? columns(T, d.monthly.map(m => ({label: m.month.slice(5), v: m.n, title: m.month})), {series: [{key: "v", label: "Hayvan-gün", cls: "s1"}], unit: ""}) : h.empty("Veri yok."))}
    ${h.card("En sık kullanılan ürünler", d.products.length ? bars(d.products.map(p => ({label: esc(p.name), value: p.n, text: String(p.n)}))) : h.empty("Veri yok."))}
    <p class="hz-note">${h.fmtD(d.from)} – ${h.fmtD(d.to)}</p>${note(T, d.assumptions)}`;
}

async function biyo(h) {
  const {T, esc, box, get, post, farm, ask} = h;
  const d = await get({view: "herd.biosec", farm});
  box.innerHTML = `<div class="hz-score"><div class="hz-ring ${d.score < 60 ? "bad" : d.score < 80 ? "warn" : ""}"><svg viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="52" class="bg"/><circle cx="60" cy="60" r="52" class="fg" pathLength="100" style="stroke-dasharray:${d.score} 100"/></svg><div>${N(d.score)}<span>${T("Biyogüvenlik puanı")}</span></div></div>
      <div class="lv-actions">${h.canWrite ? `<button type="button" class="button primary" data-visitor>${h.icon("pin")}<span>${T("Ziyaretçi kaydı")}</span></button>` : ""}</div></div>
    ${h.card("Aşı kapsamı", d.coverage.map(c => `<details class="hz-vax"><summary><span>${T(c.name)}</span><div class="hz-meter"><i class="${c.pct >= 90 ? "ok" : c.pct >= 70 ? "warn" : "bad"}" style="--w:${c.pct ?? 0}%"></i></div><b>${fmt(c.pct)}%</b><small>${c.covered}/${c.eligible}</small></summary>
      ${c.missing.length ? `<div class="lv-chips">${c.missing.map(m => `<a class="lv-chip" href="#buyukbas/hayvan/${esc(m.id)}">${esc(m.tag)}${m.last ? " · " + h.fmtD(m.last) : ""}</a>`).join("")}</div>` : `<p class="lv-muted">${T("Eksik yok.")}</p>`}</details>`).join(""))}
    <div class="lv-cols">${h.card(`${T("Karantina")} (${d.quarantineDays} ${T("gün")})`, table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["Geliş", r => h.fmtD(r.arrived)], ["Bitiş", r => h.fmtD(r.ends)], ["Kalan", r => r.left + " " + T("gün")]], d.quarantine, "Karantinada hayvan yok."))}
      ${h.card("Vaka kümelenmesi (14 gün)", d.clusters.length ? d.clusters.map(c => `<div class="lv-alert warn"><b>!</b><div>${esc(c.farm)}: ${c.n} ${T(c.sysLabel)}</div></div>`).join("") : h.empty("Kümelenme yok."))}</div>
    ${h.card("Ziyaretçi defteri (60 gün)", table(h, [["Tarih", r => h.fmtDT(r.at)], ["İşletme", r => esc(r.farm)], ["Ziyaretçi", r => esc(r.name) + (r.company ? ` <small>${esc(r.company)}</small>` : "")], ["Başka işletme", r => r.other_farm_h == null ? "—" : r.other_farm_h + " " + T("saat önce")], ["Dezenfeksiyon / galoş", r => `${+r.disinfected ? "✓" : "✗"} / ${+r.boots ? "✓" : "✗"}`], ["", r => r.risk ? h.chip(T("Riskli"), "danger") : h.chip(T("Uygun"), "ok")]], d.visitors, "Ziyaretçi kaydı yok."))}${note(T, d.assumptions)}`;
  box.querySelector("[data-visitor]")?.addEventListener("click", async () => {
    const fl = await h.farms();
    ask(T("Ziyaretçi kaydı"), [["farm", "İşletme", "select", {items: fl.map(f => [f.id, f.name]), value: farm || fl[0]?.id}], ["at", "Tarih ve saat", "datetime-local", {value: h.nowLocal(), max: h.nowLocal(), required: true}],
      ["name", "Ziyaretçi", "text", {required: true}], ["company", "Kurum / firma", "text"], ["purpose", "Amaç", "text"], ["vehicle", "Araç plakası", "text"],
      ["otherFarmHours", "Son başka işletme ziyareti (kaç saat önce)", "number", {min: 0}], ["disinfected", "Araç / ekipman dezenfekte edildi", "check"], ["boots", "Galoş / tulum giyildi", "check"]],
      dd => post({op: "herd.visitor.save", ...dd, at: h.when(dd.at)}));
  });
}

async function genetik(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.genetics", farm});
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile"><span>${T("Sürü gebe kalma oranı")}</span>${N(d.avgCr, 1)}<small>%</small></article><article class="hz-tile"><span>${T("Kullanılan boğa / koç")}</span>${N(d.bulls.length)}</article>
      <article class="hz-tile ${d.pedigree.sirePct < 70 ? "warn" : "ok"}"><span>${T("Babası kayıtlı")}</span>${N(d.pedigree.sirePct, 1)}<small>%</small></article></div>
    ${h.card("Akrabalık kontrolü", `<form class="hz-mate" data-mate><label><span>${T("Dişi (küpe)")}</span><input name="tag" required list="hz-f"></label><label><span>${T("Boğa / koç / sperma")}</span><input name="bull" required list="hz-b"></label><button class="button primary">${T("Kontrol et")}</button></form>
      <datalist id="hz-b">${d.bulls.map(b => `<option value="${esc(b.bull)}">`).join("")}</datalist><datalist id="hz-f"></datalist><div data-mres></div>`)}
    ${h.card("Boğalara göre gebe bırakma", table(h, [["Boğa", r => esc(r.bull)], ["Tohumlama", r => r.n], ["Sonuçlu", r => r.known], ["Gebe", r => r.preg], ["Oran", r => r.cr == null ? "—" : `<div class="hz-meter sm"><i class="${r.cr >= (d.avgCr || 0) ? "ok" : "warn"}" style="--w:${r.cr}%"></i></div>${fmt(r.cr)}%`], ["Son", r => h.fmtD(r.last)]], d.bulls, "Tohumlama kaydı yok."))}${note(T, d.assumptions)}`;
  const fm = box.querySelector("[data-mate]");
  const an = await get({view: "animals", farm, limit: 200}).catch(() => ({animals: []}));
  box.querySelector("#hz-f").innerHTML = an.animals.filter(a => a.sex === "D").map(a => `<option value="${esc(a.tag || a.name)}">`).join("");
  fm.onsubmit = async e => {
    e.preventDefault();
    const a = an.animals.find(x => (x.tag || x.name) === fm.tag.value.trim()), out = box.querySelector("[data-mres]");
    if (!a) { out.innerHTML = `<p class="lv-bad">${T("Hayvan bulunamadı.")}</p>`; return; }
    try { const r = await get({view: "herd.mating", animal: a.id, bull: fm.bull.value});
      out.innerHTML = r.ok ? `<div class="lv-alert"><b>✓</b><div>${T("Akrabalık bulunmadı.")} <small>${T(r.note)}</small></div></div>` : r.warnings.map(w => `<div class="lv-alert danger"><b>!</b><div>${T(w.relation)} · ${T("Tahmini akrabalık katsayısı")} %${fmt(w.inbreeding, 2)}<small>${T(r.note)}</small></div></div>`).join("");
    } catch (er) { out.innerHTML = `<p class="lv-bad">${esc(er.message)}</p>`; }
  };
}

async function ekonomi(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.economy", farm});
  const money = v => v == null ? "—" : Number(v).toLocaleString(undefined, {maximumFractionDigits: 0});
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile danger"><span>${T("Tahmini sağlık / verim kaybı (12 ay)")}</span>${N(d.total)}</article>
      <article class="hz-tile"><span>${T("İnek başına")}</span>${N(d.perCow)}</article><article class="hz-tile"><span>${T("Kayıtlı süt geliri")}</span>${N(d.milkRevenue)}</article>
      <article class="hz-tile"><span>${T("Yem maliyeti")}</span>${N(d.feedCost)}</article></div>
    ${h.card("Kayıp kalemleri", bars(d.lines.filter(x => x.total > 0).map(x => ({label: `${T(x.label)} <small>${fmt(x.n, 0)} × ${money(x.unit)}</small>`, value: x.total, text: money(x.total)}))) || h.empty("Kayıp kalemi yok."))}
    <p class="hz-note">${T("Birim maliyetleri işletmenize göre Hedefler ve maliyetler bölümünden değiştirin.")} <a class="lv-link" href="#buyukbas/zeka/hedef">${T("Düzenle")}</a></p>${note(T, d.assumptions)}`;
}

async function uyum(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "herd.compliance", farm});
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile"><span>${T("Aktif hayvan")}</span>${N(d.animals)}</article><article class="hz-tile ${d.badTagCount ? "danger" : "ok"}"><span>${T("Küpe sorunu")}</span>${N(d.badTagCount)}</article>
      <article class="hz-tile ok"><span>${T("Sevke uygun")}</span>${N(d.eligible)}</article><article class="hz-tile ${d.blockedCount ? "warn" : ""}"><span>${T("Sevk engeli")}</span>${N(d.blockedCount)}</article></div>
    ${d.farmsNoReg.length ? `<div class="lv-alert warn"><b>!</b><div><span>${T("Tescil numarası eksik işletme")}:</span> ${d.farmsNoReg.map(f => `<a class="lv-link" href="#buyukbas/isletme/${esc(f.id)}">${esc(f.name)}</a>`).join(", ")}</div></div>` : ""}
    <div class="lv-cols">${h.card("Küpe biçimi hatalı / eksik", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag || r.name)], ["Küpe", r => esc(r.tag || "—")], ["Tür", r => T(h.SPECIES[r.species] || r.species)], ["İşletme", r => esc(r.farm)]], d.badTags, "Tüm küpeler uygun."))}
      ${h.card("Sevk engeli olan hayvanlar", table(h, [["Hayvan", r => animalLink(h, r.id, r.tag)], ["Neden", r => r.why.map(w => h.chip(T(w), "warn")).join(" ")]], d.blocked.slice(0, 200), "Engel yok."))}</div>
    ${h.card("Destek başvurusu hazırlık listesi", `<div class="lv-toolbar"><select data-year>${Array.from({length: 4}, (_, i) => new Date().getFullYear() - i).map(y => `<option>${y}</option>`).join("")}</select><button type="button" class="button primary" data-csv>${h.icon("chart")}<span>${T("CSV indir")}</span></button></div><p class="lv-muted">${T("Tohumlama ve doğum kayıtları; il/ilçe müdürlüğü destek başvurularına hazırlık içindir.")}</p>`)}
    ${note(T, d.assumptions)}`;
  box.querySelector("[data-csv]").onclick = async () => {
    const r = await get({view: "herd.compliance", farm, support: 1, year: box.querySelector("[data-year]").value});
    const cols = [["farm", "İşletme"], ["regNo", "Tescil no"], ["kind", "Kayıt"], ["date", "Tarih"], ["tag", "Küpe"], ["species", "Tür"], ["breed", "Irk"], ["bull", "Boğa / sperma"], ["straw", "Payet"], ["method", "Yöntem"], ["tech", "Uygulayan"], ["calves", "Yavrular"], ["alive", "Canlı"]];
    const q = v => `"${String(v ?? "").replace(/"/g, '""')}"`;
    const csv = "﻿" + [cols.map(c => q(T(c[1]))).join(";"), ...r.support.map(x => cols.map(c => q(c[0] === "kind" ? T(x[c[0]]) : x[c[0]])).join(";"))].join("\r\n");
    const u = URL.createObjectURL(new Blob([csv], {type: "text/csv;charset=utf-8"}));
    const l = Object.assign(document.createElement("a"), {href: u, download: `vetzimo-destek-${r.year}.csv`}); document.body.append(l); l.click(); l.remove(); setTimeout(() => URL.revokeObjectURL(u), 5000);
    h.toast(`${r.support.length} ${T("kayıt indirildi.")}`);
  };
}

async function portfoy(h) {
  const {T, esc, box, get} = h;
  const d = await get({view: "herd.portfolio"});
  const lv = {yuksek: ["Yüksek", "danger"], orta: ["Orta", "warn"], dusuk: ["Düşük", "ok"]};
  box.innerHTML = `<div class="hz-tiles"><article class="hz-tile"><span>${T("İşletme")}</span>${N(d.totals.farms)}</article><article class="hz-tile danger"><span>${T("Yüksek riskli")}</span>${N(d.totals.high)}</article>
      <article class="hz-tile"><span>${T("Bugünkü iş")}</span>${N(d.totals.due)}</article><article class="hz-tile ${d.totals.late ? "warn" : "ok"}"><span>${T("Geciken iş")}</span>${N(d.totals.late)}</article></div>
    ${h.card("Bugünkü rota", d.route.length ? `<ol class="hz-route">${d.route.map((r, i) => `<li style="--i:${i}"><b>${i + 1}</b><div><a class="lv-link" href="#buyukbas/isletme/${esc(r.id)}">${esc(r.name)}</a><small>${esc(r.tm || "")} ${esc(r.address || "")}</small></div>${h.chip(T(lv[r.level][0]), lv[r.level][1])}${r.due ? h.chip(r.due + " " + T("iş")) : ""}</li>`).join("")}</ol>
      ${d.mapsUrl ? `<a class="button" href="${esc(d.mapsUrl)}" target="_blank" rel="noopener">${h.icon("pin")}<span>${T("Haritada rota")}${d.routeKm ? ` · ~${fmt(d.routeKm)} km` : ""}</span></a>` : ""}` : h.empty("Bugün planlı ziyaret veya yüksek riskli işletme yok."))}
    <div class="hz-farms">${d.farms.map((f, i) => `<a class="hz-farm ${lv[f.level][1]}" style="--i:${Math.min(i, 20)}" href="#buyukbas/isletme/${esc(f.id)}"><header><b>${esc(f.name)}</b>${h.chip(T(lv[f.level][0]) + " · " + f.score, lv[f.level][1])}</header>
      <small>${T(f.kindLabel)} · ${f.animals} ${T("hayvan")}</small><ul><li>${T("Açık vaka")}<b>${f.open_cases}${f.acute ? ` (${f.acute} ${T("acil")})` : ""}</b></li><li>${T("Arınmada")}<b>${f.wd}</b></li><li>${T("Bugünkü iş")}<b>${f.due}${f.late ? ` / ${f.late} ${T("geciken")}` : ""}</b></li>
      <li>${T("Son ziyaret")}<b>${f.sinceVisit == null ? "—" : f.sinceVisit + " " + T("gün önce")}</b></li><li>${T("Tank SHS")}<b>${f.tank_scc == null ? "—" : fmt(f.tank_scc / 1000, 0) + "k"}</b></li>${f.msgs ? `<li>${T("Üretici bildirimi")}<b>${f.msgs}</b></li>` : ""}</ul></a>`).join("")}</div>`;
}

async function protokol(h) {
  const {T, esc, box, get, post, ask, toast} = h;
  const d = await get({view: "herd.protocols"});
  const active = d.runs.filter(r => r.status === "aktif");
  box.innerHTML = `<div class="lv-actions">${h.canWrite ? `<button type="button" class="button primary" data-enroll>${h.icon("clock")}<span>${T("Protokole al")}</span></button><button type="button" class="button" data-new>${T("Yeni protokol")}</button>` : ""}</div>
    ${h.card(`${T("Aktif uygulamalar")} (${active.length})`, table(h, [["Hayvan", r => animalLink(h, r.animal_id, r.tag || r.aname)], ["İşletme", r => esc(r.farm)], ["Protokol", r => T(r.name)], ["İlerleme", r => `<div class="hz-meter sm"><i style="--w:${(r.doneCount / r.total * 100).toFixed(0)}%"></i></div>${r.doneCount}/${r.total}`],
      ["Sıradaki", r => r.next ? `${T(r.next.title)} · ${r.next.late ? h.chip(h.fmtD(r.next.due), "danger") : h.fmtD(r.next.due)}` : "—"], ["", r => h.canWrite ? `<button type="button" class="lv-link" data-cancel="${esc(r.id)}">${T("İptal")}</button>` : ""]], active, "Aktif protokol yok."))}
    <div class="hz-protos">${d.protocols.map((p, i) => `<article class="lv-card hz-proto" style="--i:${i}"><header><h2>${T(p.name)}</h2>${p.builtin ? h.chip(T("Hazır")) : h.chip(T("Klinik"), "ok")}</header><p class="lv-muted">${T(p.purpose || "")} · ${p.species.map(s => T(h.SPECIES[s] || s)).join(", ")}</p>
      <ol class="hz-timeline">${p.steps.map(s => `<li><b>${T("Gün")} ${s.day}</b><span>${T(s.title)}</span></li>`).join("")}</ol>${!p.builtin && h.canWrite ? `<button type="button" class="lv-link" data-arch="${esc(p.id)}">${T("Arşivle")}</button>` : ""}</article>`).join("")}</div>`;
  box.querySelector("[data-enroll]")?.addEventListener("click", () => enrollForm(h, ""));
  box.querySelectorAll("[data-cancel]").forEach(b => b.onclick = () => ask(T("Protokolü iptal et"), [["reason", "Neden", "text", {required: true, wide: true}]], dd => post({op: "herd.run.cancel", run: b.dataset.cancel, reason: dd.reason})));
  box.querySelectorAll("[data-arch]").forEach(b => b.onclick = async () => { await post({op: "herd.protocol.archive", id: b.dataset.arch}); toast(T("Arşivlendi.")); h.render(); });
  box.querySelector("[data-new]")?.addEventListener("click", () => {
    const kinds = [["", T("Yalnız hatırlatma")], ...Object.entries(h.KINDS).map(([k, l]) => [k, T(l)])];
    ask(T("Yeni protokol"), [["name", "Protokol adı", "text", {required: true, wide: true}], ["purpose", "Amaç", "text", {wide: true}],
      ["html", "", "html", {html: `<fieldset class="hz-pick"><legend>${T("Türler")}</legend>${Object.entries(h.SPECIES).map(([k, l]) => `<label class="lv-check"><input type="checkbox" name="sp_${k}" ${k === "sigir" ? "checked" : ""}><span>${T(l)}</span></label>`).join("")}</fieldset>
        <div class="hz-steps-edit" data-rows>${[0, 1, 2].map(i => stepRow(i)).join("")}</div><button type="button" class="lv-link" data-add>+ ${T("Adım ekle")}</button>`}]],
      dd => {
        const steps = []; for (let i = 0; dd["d" + i] !== undefined; i++) if (dd["t" + i]) steps.push({day: dd["d" + i], title: dd["t" + i], kind: dd["k" + i]});
        return post({op: "herd.protocol.save", name: dd.name, purpose: dd.purpose, species: Object.keys(h.SPECIES).filter(k => dd["sp_" + k]), steps});
      }, {after: f => f.querySelector("[data-add]").onclick = () => { const box2 = f.querySelector("[data-rows]"); box2.insertAdjacentHTML("beforeend", stepRow(box2.children.length)); }});
    function stepRow(i) { return `<div class="hz-step-row"><input name="d${i}" type="number" min="0" max="400" inputmode="numeric" placeholder="${T("Gün")}" aria-label="${T("Gün")}"><input name="t${i}" placeholder="${T("Adım (ör. GnRH)")}" aria-label="${T("Adım")}"><select name="k${i}" aria-label="${T("Kayıt türü")}">${kinds.map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join("")}</select></div>`; }
  });
}

async function uretici(h) {
  const {T, esc, box, get, post, farm, ask, toast} = h;
  if (!farm) { box.innerHTML = h.empty("Önce bir işletme ekleyin."); return; }
  const d = await get({view: "herd.shares", farm});
  box.innerHTML = `<div class="lv-cols">${h.card("Üreticiyle paylaşılan bağlantılar", `<p class="lv-muted">${T("Yetiştirici bu bağlantıyla giriş yapmadan yalnız kendi işletmesinin arınma (süt/kesim) kısıtlarını, yaklaşan işleri ve ziyaret özetlerini görür; hasta hayvan bildirebilir. Fiyat, stok ve diğer işletmeler görünmez.")}</p>
      ${h.canWrite ? `<button type="button" class="button primary" data-share>${h.icon("pin")}<span>${T("Yeni bağlantı oluştur")}</span></button>` : ""}
      ${table(h, [["Oluşturma", r => h.fmtDT(r.created_at)], ["Geçerlilik", r => h.fmtD(r.expires)], ["Görüntülenme", r => r.views], ["Durum", r => +r.revoked ? h.chip(T("Kapalı")) : r.expires < h.today() ? h.chip(T("Süresi doldu"), "warn") : h.chip(T("Açık"), "ok")], ["", r => !+r.revoked && h.canWrite ? `<button type="button" class="lv-link" data-revoke="${esc(r.id)}">${T("Kapat")}</button>` : ""]], d.shares, "Henüz bağlantı yok.")}`)}
      ${h.card("Üreticiden gelen bildirimler", d.messages.length ? `<div class="lv-list">${d.messages.map(m => `<div class="lv-row ${+m.urgent ? "late" : ""}"><b>${esc(m.tag || "—")}</b><span>${esc(m.text)}<small class="lv-muted"> · ${h.fmtDT(m.created_at)}</small></span>${+m.seen ? h.chip(T("Okundu")) : `<button type="button" class="button" data-seen="${esc(m.id)}">${T("Okundu")}</button>`}</div>`).join("")}</div>` : h.empty("Bildirim yok."))}</div>`;
  box.querySelector("[data-share]")?.addEventListener("click", () => ask(T("Yeni bağlantı oluştur"), [["days", "Geçerlilik (gün)", "number", {value: 90, min: 1, max: 366, required: true}]], async dd => {
    const r = await post({op: "herd.share.create", farm, days: dd.days});
    const url = location.origin + r.path;
    setTimeout(() => h.modal(T("Bağlantı hazır"), `<p>${T("Bu bağlantı yalnız şimdi gösterilir. Kopyalayıp yetiştiriciye gönderin.")}</p><input class="hz-url" readonly value="${esc(url)}"><p class="lv-muted">${T("Geçerlilik")}: ${h.fmtD(r.expires)}</p>`, [], {extra: `<button type="button" class="button primary" data-copy>${T("Kopyala")}</button>`}));
    setTimeout(() => { const b = h.form.querySelector("[data-copy]"); if (b) b.onclick = async () => { const i = h.form.querySelector(".hz-url"); try { await navigator.clipboard.writeText(i.value); toast(T("Kopyalandı.")); } catch { i.select(); } }; }, 50);
    return false;
  }));
  box.querySelectorAll("[data-revoke]").forEach(b => b.onclick = async () => { await post({op: "herd.share.revoke", id: b.dataset.revoke}); toast(T("Bağlantı kapatıldı.")); h.render(); });
  box.querySelectorAll("[data-seen]").forEach(b => b.onclick = async () => { await post({op: "herd.msg.seen", id: b.dataset.seen}); h.render(); });
}

async function rapor(h) {
  const {T, esc, box, get, farm} = h;
  if (!farm) { box.innerHTML = h.empty("Önce bir işletme ekleyin."); return; }
  let day = h.today(); try { day = sessionStorage.getItem("vz-hz-rday") || day; } catch {}
  const d = await get({view: "herd.visitreport", farm, day});
  const kc = Object.entries(d.counts);
  box.innerHTML = `<div class="lv-toolbar hz-noprint"><input type="date" data-day value="${esc(day)}" max="${h.today()}"><button type="button" class="button primary" data-print>${T("Yazdır / PDF")}</button></div>
    <article class="hz-report"><header><div><h2>${T("Saha ziyaret raporu")}</h2><p>${esc(d.farm.name)} · ${esc(d.farm.owner || "")} · ${esc(d.farm.regNo || "")}</p></div><div><b>${h.fmtD(d.day)}</b><small>${esc(d.vet)}</small></div></header>
      ${d.visit?.purpose ? `<p><b>${T("Amaç")}:</b> ${esc(d.visit.purpose)}</p>` : ""}
      <div class="hz-mini"><span>${T("Gebelik muayenesi")} <b>${d.preg.checked}</b></span><span>${T("Gebe")} <b>${d.preg.pregnant}</b></span><span>${T("Boş")} <b>${d.preg.open}</b></span>${kc.filter(([k]) => k !== "pregcheck").map(([k, n]) => `<span>${T(h.KINDS[k] || k)} <b>${n}</b></span>`).join("")}</div>
      ${d.admins.length ? `<h3>${T("Uygulanan tedaviler ve arınma")}</h3>${table(h, [["Hayvan", r => esc(r.tag || r.name)], ["Ürün", r => esc(r.product_name)], ["Doz / yol", r => esc([r.dose, r.route].filter(Boolean).join(" · "))], ["Süt", r => r.milk_h == null ? T("Bilinmiyor") : r.milk_until ? h.fmtDT(r.milk_until) : "—"], ["Et", r => r.meat_h == null ? T("Bilinmiyor") : r.meat_until ? h.fmtDT(r.meat_until) : "—"]], d.admins)}` : ""}
      ${d.cases.length ? `<h3>${T("Vakalar")}</h3><ul>${d.cases.map(c => `<li><b>${esc(c.tag || c.name)}</b> — ${esc(c.dx_final || c.dx_pre || c.complaint)}</li>`).join("")}</ul>` : ""}
      <h3>${T("Sürü göstergeleri")}</h3><div class="hz-mini"><span>${T(d.kpi.pr.label)} <b>${fmt(d.kpi.pr.value)}%</b></span><span>${T(d.kpi.cr.label)} <b>${fmt(d.kpi.cr.value)}%</b></span><span>${T(d.kpi.daysOpen.label)} <b>${fmt(d.kpi.daysOpen.value, 0)}</b></span></div>
      ${d.visit?.summary ? `<h3>${T("Değerlendirme ve öneriler")}</h3><p class="hz-pre">${esc(d.visit.summary)}</p>` : ""}
      <h3>${T("Önümüzdeki 14 gün")}</h3>${d.next.length ? `<ul class="hz-next">${d.next.map(x => `<li><b>${h.fmtD(x.due)}</b> ${esc(x.tag)} — ${T(x.title)}</li>`).join("")}</ul>` : h.empty("Planlı iş yok.")}
      <footer><span>${T("Hekim imzası")}</span><span>${T("İşletme sorumlusu")}</span></footer></article>`;
  box.querySelector("[data-day]").onchange = e => { try { sessionStorage.setItem("vz-hz-rday", e.target.value); } catch {} rapor(h); };
  box.querySelector("[data-print]").onclick = () => { document.body.classList.add("hz-printing"); window.print(); setTimeout(() => document.body.classList.remove("hz-printing"), 500); };
}

async function hedef(h) {
  const {T, esc, box, get, post, toast} = h;
  const d = await get({view: "herd.settings"});
  const s = d.settings;
  const TL = {pr: "21 günlük gebelik oranı (%)", hdr: "Tohumlama oranı (%)", cr: "Gebe kalma oranı (%)", fscr: "İlk tohumlama CR (%)", spc: "Gebelik başına tohumlama", dimFirst: "İlk tohumlama günü", daysOpen: "Boş gün", ci: "Buzağılama aralığı (ay)", loss: "Gebelik kaybı (%)", afc: "İlk buzağılama yaşı (ay)", scc: "SHS eşiği (bin/mL)", clinMast: "Klinik mastitis / 100 inek-yıl", lame: "Topallık (%)", fpt: "Pasif transfer yetersizliği (%)", calfMort: "Yavru ölümü (%)"};
  const CL = {mastitis: "Klinik mastitis", lameness: "Topallık (hayvan-ay)", metritis: "Metritis", ketosis: "Ketozis", da: "Abomazum deplasmanı", rp: "Son atılmaması", milkFever: "Süt humması", abort: "Abort", dayOpen: "Hedefi aşan boş gün (1 gün)", calfDeath: "Yavru ölümü"};
  const inp = (n, v, step = "0.1") => `<input name="${n}" type="number" step="${step}" min="0" value="${esc(v)}" inputmode="decimal" ${h.ctx.role === "staff" ? "disabled" : ""}>`;
  box.innerHTML = `<form class="hz-settings" data-set>
    ${h.card("Hedefler", `<div class="hz-form">${Object.entries(TL).map(([k, l]) => `<label><span>${T(l)}</span>${inp("t_" + k, s.targets[k])}</label>`).join("")}</div>`)}
    ${h.card("Birim maliyetler", `<div class="hz-form">${Object.entries(CL).map(([k, l]) => `<label><span>${T(l)}</span>${inp("c_" + k, s.costs[k], "1")}</label>`).join("")}<label><span>${T("Süt fiyatı (litre)")}</span>${inp("milkPrice", s.milkPrice, "0.01")}</label></div>`)}
    ${h.card("Ağırlıklar ve karantina", `<div class="hz-form">${Object.entries(h.SPECIES).map(([k, l]) => `<label><span>${T(l)} · ${T("ergin ağırlık (kg)")}</span>${inp("m_" + k, s.matureWeight[k], "1")}</label><label><span>${T(l)} · ${T("satış ağırlığı (kg)")}</span>${inp("s_" + k, s.saleWeight[k], "1")}</label>`).join("")}<label><span>${T("Karantina süresi (gün)")}</span>${inp("quarantineDays", s.quarantineDays, "1")}</label></div>`)}
    ${h.card("İzlenen aşılar", `<div class="hz-checks">${d.vaccines.map(v => `<label class="lv-check"><input type="checkbox" name="v_${v.id}" ${s.vaccines.includes(v.id) ? "checked" : ""}><span>${T(v.name)} <small>${v.months ? `${v.months} ${T("ayda bir")}` : T("bir kez")}</small></span></label>`).join("")}</div>`)}
    ${h.ctx.role === "staff" ? `<p class="lv-muted">${T("Bu ayarları yalnız yönetici değiştirir.")}</p>` : `<div class="lv-actions"><button class="button primary">${T("Kaydet")}</button></div>`}</form>`;
  box.querySelector("[data-set]").onsubmit = async e => {
    e.preventDefault();
    const f = new FormData(e.target), g = k => f.get(k);
    const out = {targets: {}, costs: {}, matureWeight: {}, saleWeight: {}, milkPrice: g("milkPrice"), quarantineDays: g("quarantineDays"), vaccines: d.vaccines.filter(v => f.get("v_" + v.id)).map(v => v.id)};
    for (const k of Object.keys(TL)) out.targets[k] = g("t_" + k);
    for (const k of Object.keys(CL)) out.costs[k] = g("c_" + k);
    for (const k of Object.keys(h.SPECIES)) { out.matureWeight[k] = g("m_" + k); out.saleWeight[k] = g("s_" + k); }
    try { await post({op: "herd.settings.save", settings: out}); toast(T("Kaydedildi.")); } catch (er) { toast(er.message, true); }
  };
}
