// Çiftlik yönetimi (klinik tarafı): ekip ve davetler, çiftlikten gelen bildirimler, Excel aktarımı, rasyon, yem deposu,
// çiftlik hesabı, ziyaret fişi → cari, grafikler, hayvan fotoğrafı / soy ağacı / satış belgesi, resmî bildirim listesi,
// ağıl sayımı, RFID / kantar okuyucu, sensör dosyası, risk uyarıları, sürü sorusu ve mera planı.
// Bütün hesaplar sunucuda yapılır (/api/livestock, view/op "ext.<modül>.<ad>"); bu modül yalnız ekran ve kısa yollardır.

const still = () => matchMedia("(prefers-reduced-motion: reduce)").matches;
const SECTIONS = [
  ["ekip", "Ekip ve davetler", "herd"], ["gelen", "Çiftlikten gelenler", "info"], ["aktar", "Excel ile hayvan aktarımı", "chart"],
  ["rasyon", "Rasyon hazırlayıcı", "chart"], ["depo", "Yem deposu", "barn"], ["kutuphane", "Yem kütüphanesi", "flask"],
  ["hesap", "Çiftlik hesabı", "case"], ["fis", "Ziyaret fişi → cari", "check"], ["grafik", "Grafikler", "pulse"],
  ["foto", "Hayvan fotoğrafları", "tag"], ["soy", "Soy ağacı ve verim", "heart"], ["belge", "Satış belgesi (QR)", "check"],
  ["resmi", "Resmî bildirim listesi", "alert"], ["sayim", "Ağıl sayımı ve düşen küpe", "tag"], ["okuyucu", "RFID / kantar okuyucu", "bolt"],
  ["risk", "Risk uyarıları", "alert"], ["sensor", "Sensör dosyası", "pulse"], ["sor", "Sürüye sor", "info"], ["mera", "Mera haritası ve plan", "pin"]];
const GROUPS = [["ekipg", "Ekip ve bildirim", "herd", ["ekip", "gelen", "aktar"]], ["yemg", "Yem ve rasyon", "chart", ["rasyon", "depo", "kutuphane"]],
  ["hesapg", "Hesap ve fiş", "case", ["hesap", "fis", "grafik"]], ["hayvang", "Hayvan dosyası", "tag", ["foto", "soy", "belge"]],
  ["resmig", "Resmî ve sayım", "check", ["resmi", "sayim", "okuyucu"]], ["akilg", "Risk ve mera", "alert", ["risk", "sensor", "sor", "mera"]]];
// İşletme seçimi gerektirmeyen bölümler (kendi seçicisi olanlar dahil).
const NO_FARM = ["gelen", "kutuphane", "fis", "foto", "soy", "belge", "resmi", "sor"];
const FKEY = "vz-cf-farm", AKEY = "vz-cf-animal";
const fmt = (v, d = 1) => v == null || v === "" || Number.isNaN(+v) ? "—" : Number(v).toLocaleString(undefined, {maximumFractionDigits: d});
const money = v => v == null || Number.isNaN(+v) ? "—" : Number(v).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) + " ₺";
const esc0 = s => String(s ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));
const ss = (k, v) => { try { if (v === undefined) return sessionStorage.getItem(k) || ""; sessionStorage.setItem(k, v); } catch {} return ""; };
const N = (v, d = 0) => v == null ? "—" : `<b data-n="${v}" data-d="${d}">${fmt(v, d)}</b>`;
const num = v => { const n = Number(String(v ?? "").replace(",", ".")); return v === "" || v == null || !Number.isFinite(n) ? null : n; };

function groupMenus(nav) {
  const close = except => nav.querySelectorAll(".hz-grp-btn[aria-expanded=true]").forEach(b => { if (b !== except) { b.setAttribute("aria-expanded", "false"); b.nextElementSibling.hidden = true; } });
  nav.addEventListener("click", e => {
    const b = e.target.closest(".hz-grp-btn"); if (!b) { if (e.target.closest(".hz-menu a")) close(); return; }
    // Fareli cihazda üzerine gelince zaten açıktır; tıklama menüyü kapatmasın (sürü menüsüyle aynı davranış).
    const hov = matchMedia("(hover: hover) and (pointer: fine)").matches;
    const open = hov || b.getAttribute("aria-expanded") !== "true"; close(b);
    b.setAttribute("aria-expanded", String(open)); b.nextElementSibling.hidden = !open;
  });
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
  const outside = e => { if (!nav.isConnected) { document.removeEventListener("click", outside, true); document.removeEventListener("keydown", key, true); return; } if (!nav.contains(e.target)) close(); };
  const key = e => { if (nav.isConnected && e.key === "Escape") close(); };
  document.addEventListener("click", outside, true); document.addEventListener("keydown", key, true);
}
function animate(el) {
  if (still()) return;
  el.querySelectorAll("[data-n]").forEach(b => {
    const to = +b.dataset.n, dec = +(b.dataset.d || 0); if (!Number.isFinite(to) || !to) return;
    const t0 = performance.now();
    const step = t => { const k = Math.min(1, (t - t0) / 800); b.textContent = (to * (1 - Math.pow(1 - k, 3))).toLocaleString(undefined, {minimumFractionDigits: dec, maximumFractionDigits: dec}); if (k < 1) requestAnimationFrame(step); };
    requestAnimationFrame(step);
  });
}
function table(h, cols, rows, emptyText = "Kayıt yok.") {
  if (!rows.length) return h.empty(emptyText);
  return `<div class="lv-table-wrap"><table class="lv-table"><thead><tr>${cols.map(c => `<th>${h.T(c[0])}</th>`).join("")}</tr></thead><tbody>${rows.map((r, i) => `<tr>${cols.map(c => `<td>${c[1](r, i)}</td>`).join("")}</tr>`).join("")}</tbody></table></div>`;
}
const tile = (label, value, cls = "", sub = "") => `<div class="hz-tile ${cls}"><span>${label}</span>${value}${sub ? `<small>${sub}</small>` : ""}</div>`;
function bars(rows, {unit = ""} = {}) {
  const top = Math.max(1, ...rows.map(r => +r.value || 0));
  return `<div class="hz-bars">${rows.map((r, i) => `<div class="hz-bar ${r.cls || ""}" style="--i:${i}"><span>${r.label}</span><div><i style="--w:${Math.max(r.value ? 2 : 0, Math.min(100, (+r.value || 0) / top * 100)).toFixed(1)}%"></i></div><b>${r.text ?? fmt(r.value) + unit}</b></div>`).join("")}</div>`;
}
function csv(name, head, rows) {
  const q = v => { const s = String(v ?? ""); return /[;"\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; };
  const blob = new Blob(["﻿" + [head, ...rows].map(r => r.map(q).join(";")).join("\r\n")], {type: "text/csv;charset=utf-8"});
  const u = URL.createObjectURL(blob), a = Object.assign(document.createElement("a"), {href: u, download: name});
  document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(u), 4000);
}
function printBox(el) { el.classList.add("hz-report"); document.body.classList.add("hz-printing"); window.print(); setTimeout(() => document.body.classList.remove("hz-printing"), 500); }
async function copy(text, h) {
  try { await navigator.clipboard.writeText(text); h.toast(h.T("Kopyalandı.")); }
  catch { const t = Object.assign(document.createElement("textarea"), {value: text}); document.body.append(t); t.select(); try { document.execCommand("copy"); h.toast(h.T("Kopyalandı.")); } catch {} t.remove(); }
}
/** Basit SVG çizgi / nokta grafiği. series: [{label, cls, points:[[x,y]], dots}] */
function lineChart(h, series, {xLabel = "", yLabel = "", height = 220} = {}) {
  const pts = series.flatMap(s => s.points);
  if (!pts.length) return h.empty("Grafik için yeterli kayıt yok.");
  const W = 640, H = height, L = 46, B = 30, R = 12, TP = 12;
  const xMax = Math.max(1, ...pts.map(p => +p[0])), yMax = Math.max(1, ...pts.map(p => +p[1])) * 1.08;
  const X = x => L + (x / xMax) * (W - L - R), Y = y => H - B - (y / yMax) * (H - B - TP);
  const ticks = n => Array.from({length: n + 1}, (_, i) => i / n);
  const grid = ticks(4).map(t => `<line x1="${L}" x2="${W - R}" y1="${Y(t * yMax).toFixed(1)}" y2="${Y(t * yMax).toFixed(1)}" class="cf-grid"/><text x="${L - 6}" y="${(Y(t * yMax) + 4).toFixed(1)}" class="cf-ax" text-anchor="end">${fmt(t * yMax, 0)}</text>`).join("") +
    ticks(5).map(t => `<text x="${X(t * xMax).toFixed(1)}" y="${H - 10}" class="cf-ax" text-anchor="middle">${fmt(t * xMax, 0)}</text>`).join("");
  const body = series.map(s => {
    const p = [...s.points].sort((a, b) => a[0] - b[0]);
    const line = s.dots ? "" : `<path class="cf-line ${s.cls}" d="${p.map((q, i) => (i ? "L" : "M") + X(q[0]).toFixed(1) + " " + Y(q[1]).toFixed(1)).join(" ")}"/>`;
    const dots = p.map(q => `<circle class="cf-dot ${s.cls}" cx="${X(q[0]).toFixed(1)}" cy="${Y(q[1]).toFixed(1)}" r="${s.dots ? 3.2 : 4}"><title>${esc0(s.label)} · ${fmt(q[0], 0)} → ${fmt(q[1], 1)}</title></circle>`).join("");
    return line + dots;
  }).join("");
  return `<figure class="cf-chart"><svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc0(yLabel)}">${grid}${body}<text x="${W - R}" y="${H - 22}" class="cf-ax" text-anchor="end">${esc0(xLabel)}</text><text x="${L}" y="10" class="cf-ax">${esc0(yLabel)}</text></svg>
    <figcaption>${series.map(s => `<span><i class="${s.cls}"></i>${esc0(s.label)}</span>`).join("")}</figcaption></figure>`;
}
function colChart(h, rows, none = "Bu dönemde kayıt yok.") {
  if (!rows.some(r => r.vals.some(v => +v.v))) return h.empty(none);
  const top = Math.max(1, ...rows.flatMap(r => r.vals.map(v => +v.v || 0)));
  return `<figure class="cf-cols">${rows.map((r, i) => `<div class="cf-col" style="--i:${i}" title="${esc0(r.title || r.label)}">${r.vals.map(v => `<i class="${v.cls}" style="--h:${Math.max(v.v ? 2 : 0, (+v.v || 0) / top * 100).toFixed(1)}%"></i>`).join("")}<small>${esc0(r.label)}</small></div>`).join("")}</figure>`;
}

export async function farmView(h) {
  const {T, esc, body} = h;
  const sec = SECTIONS.some(s => s[0] === h.id) ? h.id : "ekip";
  const lab = Object.fromEntries(SECTIONS.map(([k, l, ic]) => [k, [l, ic]]));
  body.innerHTML = `<nav class="hz-groups cf-g6" aria-label="${T("Çiftlik yönetimi bölümleri")}">${GROUPS.map(([g, gl, gic, ks]) => {
      const on = ks.includes(sec);
      return `<div class="hz-grp${on ? " is-on" : ""}"><button type="button" class="hz-grp-btn" aria-haspopup="true" aria-expanded="false">${h.icon(gic, 18)}<span><b>${T(gl)}</b><small>${on ? T(lab[sec][0]) : T("{0} bölüm").replace("{0}", ks.length)}</small></span><svg class="hz-chev" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
        <div class="hz-menu" role="menu" hidden>${ks.map(k => `<a role="menuitem" href="#buyukbas/ciftlik/${k}" ${k === sec ? 'aria-current="page"' : ""}>${h.icon(lab[k][1], 16)}<span>${T(lab[k][0])}</span></a>`).join("")}</div></div>`;
    }).join("")}</nav>
    <div class="hz-filter" data-cf-filter></div><div class="hz-sec" data-cf-sec><div class="hz-skel"><i></i><i></i><i></i></div></div>`;
  groupMenus(body.querySelector(".hz-groups"));
  const box = body.querySelector("[data-cf-sec]");
  const fl = await h.farms();
  let farm = ss(FKEY);
  if (!fl.some(f => f.id === farm)) farm = fl[0]?.id || "";
  if (!NO_FARM.includes(sec)) {
    const fbox = body.querySelector("[data-cf-filter]");
    if (!fl.length) { box.innerHTML = `<div class="lv-empty"><b>${T("Önce bir işletme ekleyin.")}</b><p><a class="button primary" href="#buyukbas/isletmeler">${T("İşletmeler")}</a></p></div>`; return; }
    fbox.innerHTML = `<label><span>${T("İşletme")}</span><select data-cf-farm>${fl.map(f => `<option value="${esc(f.id)}" ${f.id === farm ? "selected" : ""}>${esc(f.name)}</option>`).join("")}</select></label>`;
    fbox.querySelector("select").onchange = e => { ss(FKEY, e.target.value); farmView(h); };
  }
  const S = {ekip, gelen, aktar, rasyon, depo, kutuphane, hesap, fis, grafik, foto, soy, belge, resmi, sayim, okuyucu, risk, sensor, sor, mera};
  const x = {...h, box, farm, fl, again: () => farmView(h), farmName: id => fl.find(f => f.id === id)?.name || ""};
  try { await S[sec](x); animate(box); }
  catch (e) { box.innerHTML = `<div class="lv-empty"><b>${T("Bu bölüm açılamadı.")}</b><p>${esc(e.message)}</p></div>`; }
}

/* ---------------- ortak: hayvan seçici ---------------- */
async function animalPicker(h, onPick) {
  const {T, esc, box, get} = h;
  const wrap = document.createElement("div");
  wrap.className = "lv-toolbar cf-pick";
  wrap.innerHTML = `<input type="search" data-q placeholder="${T("Küpe, RFID veya ad ile arayın")}" autocomplete="off" aria-label="${T("Hayvan ara")}"><div class="cf-hits" data-hits role="listbox"></div>`;
  box.prepend(wrap);
  const q = wrap.querySelector("[data-q]"), hits = wrap.querySelector("[data-hits]");
  let timer = 0, seq = 0;
  const search = async () => {
    const s = q.value.trim(), my = ++seq;
    if (s.length < 2) { hits.innerHTML = ""; return; }
    const d = await get({view: "animals", q: s, limit: 12, status: "tum"}).catch(() => ({animals: []}));
    if (my !== seq) return;
    hits.innerHTML = d.animals.length ? d.animals.map(a => `<button type="button" role="option" data-id="${esc(a.id)}"><b>${esc(a.tag || a.name || "—")}</b><span>${esc(a.farm_name)} · ${esc(a.speciesLabel || a.species)} · ${esc(a.grp || "")}${a.status !== "aktif" ? " · " + T("çıkışlı") : ""}</span></button>`).join("") : `<p class="lv-muted">${T("Hayvan bulunamadı.")}</p>`;
  };
  q.oninput = () => { clearTimeout(timer); timer = setTimeout(search, 220); };
  hits.onclick = e => { const b = e.target.closest("[data-id]"); if (!b) return; ss(AKEY, b.dataset.id); hits.innerHTML = ""; q.value = ""; onPick(b.dataset.id); };
  const cur = ss(AKEY);
  if (cur) onPick(cur);
  else { const out = box.querySelector("[data-cf-out]"); if (out) out.innerHTML = `<div class="lv-empty"><b>${T("Hayvan seçin")}</b><p>${T("Küpe numarasının birkaç hanesini yazmanız yeterli.")}</p></div>`; }
}

/* ================= EKİP VE DAVETLER ================= */
async function ekip(h) {
  const {T, esc, box, get, post, ask, modal, toast, farm, canWrite} = h;
  const d = await get({view: "ext.farm.team", farm});
  const roleItems = Object.entries(d.roles).map(([k, l]) => [k, T(l)]);
  const permText = r => { const p = d.perms[r] || {}; return [["animal", "Hayvan ekler"], ["exit", "Çıkış"], ["report", "İlaç/hastalık bildirimi"], ["photo", "Fotoğraf"], ["count", "Sayım"], ["feed", "Yem"], ["ration", "Rasyon"], ["finance", "Hesap"], ["tank", "Tank"], ["import", "Excel"]].filter(([k]) => p[k]).map(([, l]) => T(l)).join(" · "); };
  const act = d.members.filter(m => m.status === "aktif");
  box.innerHTML = `<div class="hz-tiles">${tile(T("Etkin ekip"), N(act.length))}${tile(T("Uygulamayı kullanan"), N(act.filter(m => m.active).length), "ok")}${tile(T("Davet bekleyen"), N(act.filter(m => m.invitePending && !m.active).length), act.some(m => m.invitePending && !m.active) ? "warn" : "")}${tile(T("En çok"), "<b>30</b>", "", T("kişi / işletme"))}</div>
    <div class="lv-card"><header><h2>${T("Çiftlik ekibi")} · ${esc(d.farm.name)}</h2>${canWrite ? `<button type="button" class="button primary" data-add>${T("Ekip üyesi ekle")}</button>` : ""}</header>
    <p class="lv-muted">${T("Çiftçi, çoban ve sağımcı telefonundaki büyük düğmeli Çiftlik uygulamasıyla yalnız bu işletmenin hayvanlarını görür. Her rol yalnız izin verilen kayıtları girer; ilaç bildirimi hekim onayından sonra kayda dönüşür.")}</p>
    ${table(h, [["Ad", m => `<b>${esc(m.name)}</b><small class="lv-muted cf-perm" dir="ltr">${esc(m.phone)}</small>`], ["Rol", m => h.chip(esc(T(m.roleLabel))) + `<small class="lv-muted cf-perm">${esc(permText(m.role))}</small>`],
      ["Durum", m => m.status !== "aktif" ? h.chip(T("Pasif"), "danger") : m.active ? h.chip(T("Uygulamada"), "ok") : m.invitePending ? h.chip(T("Davet gönderildi"), "warn") : h.chip(T("Davet yok"))],
      ["Son giriş", m => esc(h.fmtDT(m.last_seen))], ["SMS", m => m.notify ? T("Açık") : T("Kapalı")],
      ["", m => canWrite ? `<div class="lv-actions"><button type="button" class="button" data-edit="${esc(m.id)}">${T("Düzenle")}</button>${m.status === "aktif" ? `<button type="button" class="button" data-inv="${esc(m.id)}">${T("Yeni davet bağlantısı")}</button><button type="button" class="button" data-off="${esc(m.id)}">${T("Pasife al")}</button>` : `<button type="button" class="button" data-on="${esc(m.id)}">${T("Etkinleştir")}</button>`}</div>` : ""]], d.members, "Henüz ekip üyesi yok.")}</div>
    <div class="lv-card"><header><h2>${T("Roller ve yetkiler")}</h2></header>${table(h, [["Rol", r => `<b>${esc(T(r[1]))}</b>`], ["Girebildiği kayıtlar", r => esc((d.perms[r[0]].events || []).map(k => T(h.KINDS[k] || k)).join(", "))], ["Bölümler", r => esc(permText(r[0]))]], Object.entries(d.roles))}</div>`;
  const showInvite = (r, name) => {
    const url = location.origin + r.invite;
    modal(T("Davet bağlantısı"), `<div class="lv-f wide cf-invite"><p>${esc(name)} · ${T("Bağlantı 14 gün geçerlidir ve tek kullanımlıktır. Açan kişi 6 haneli PIN belirler.")}</p>
      <div class="cf-qr" data-qr></div><code class="cf-link">${esc(url)}</code>
      <p class="lv-muted">${r.sent === true ? T("Bağlantı SMS ile gönderildi.") : r.sent ? T("SMS gönderilemedi") + ": " + esc(r.sent) : T("Bağlantıyı kopyalayıp WhatsApp veya SMS ile iletebilirsiniz.")}</p></div>`, [], {extra: `<button type="button" class="button primary" data-copy>${T("Bağlantıyı kopyala")}</button>`});
    const f = document.querySelector("[data-lv-form]") || box.ownerDocument.querySelector("[data-lv-form]");
    import("./qr.js?v=1").then(m => { const q = f?.querySelector("[data-qr]"); if (q) q.innerHTML = m.qrSvg(url, {size: 168, margin: 2, label: T("Davet bağlantısı")}); }).catch(() => {});
    f?.querySelector("[data-copy]")?.addEventListener("click", () => copy(url, h));
  };
  const form = (m = {}) => ask(m.id ? T("Ekip üyesini düzenle") : T("Ekip üyesi ekle"), [
    ["name", "Ad soyad", "text", {value: m.name || "", required: true}], ["phone", "Cep telefonu", "tel", {value: m.phone || "", required: true, placeholder: "05xx xxx xx xx"}],
    ["role", "Rol", "select", {items: roleItems, value: m.role || "coban"}], ["notify", "Günlük iş SMS'i gönder (07:00–20:00, günde en çok bir)", "check", {value: m.id ? m.notify : true, wide: true}],
    ...(m.id ? [] : [["invite", "Kaydettikten sonra davet bağlantısı oluştur", "check", {value: true, wide: true}], ["send", "Davet bağlantısını SMS ile gönder", "check", {value: false, wide: true}]])],
    async v => { const r = await post({op: "ext.farm.team.save", farm, id: m.id || "", ...v}); if (r.invite) setTimeout(() => showInvite(r, v.name), 50); return r; });
  box.querySelector("[data-add]")?.addEventListener("click", () => form());
  box.onclick = async e => {
    const b = e.target.closest("button"); if (!b) return;
    const mem = id => d.members.find(m => m.id === id);
    try {
      if (b.dataset.edit) form(mem(b.dataset.edit));
      if (b.dataset.inv) { b.disabled = true; const r = await post({op: "ext.farm.team.invite", id: b.dataset.inv}); showInvite(r, mem(b.dataset.inv).name); }
      if (b.dataset.off || b.dataset.on) { b.disabled = true; await post({op: "ext.farm.team.status", id: b.dataset.off || b.dataset.on, status: b.dataset.off ? "pasif" : "aktif"}); toast(T("Kaydedildi.")); h.again(); }
    } catch (x) { toast(x.message, true); b.disabled = false; }
  };
}

/* ================= ÇİFTLİKTEN GELENLER ================= */
async function gelen(h) {
  const {T, esc, box, get, post, ask, toast, canWrite} = h;
  const st = ["bekliyor", "onaylandi", "reddedildi"].includes(ss("vz-cf-rs")) ? ss("vz-cf-rs") : "bekliyor";
  const d = await get({view: "ext.farm.reports", status: st});
  box.innerHTML = `<div class="lv-toolbar">${[["bekliyor", "Onay bekleyen"], ["onaylandi", "Onaylanan"], ["reddedildi", "Reddedilen"]].map(([k, l]) => `<button type="button" class="button ${k === st ? "primary" : ""}" data-st="${k}">${T(l)}</button>`).join("")}</div>
    <p class="lv-muted">${T("İlaç bildirimini onayladığınızda uygulama kaydı oluşur; arınma süresini siz girersiniz (çiftçinin yazdığı süre kullanılmaz). Ret için gerekçe zorunludur ve çiftçi gerekçeyi görür.")}</p>
    ${d.reports.length ? `<div class="cf-reports">${d.reports.map(r => `<article class="lv-card cf-rep ${r.data.urgent ? "urgent" : ""}"><header><h2>${esc(T(r.kindLabel))}${r.data.urgent ? " " + h.chip(T("Acil"), "danger") : ""}</h2><span class="lv-muted">${esc(h.fmtDT(r.at))}</span></header>
      <p><b>${esc(r.tag || r.animal || T("Hayvan belirtilmedi"))}</b> · ${esc(r.farm)} · ${esc(r.member || "")} (${esc(T(r.roleLabel || ""))})</p>
      ${r.data.product ? `<p>${T("Ürün")}: <b>${esc(r.data.product)}</b>${r.data.dose ? " · " + esc(r.data.dose) : ""}${r.data.route ? " · " + esc(r.data.route) : ""}${r.data.lot ? " · " + T("Seri") + " " + esc(r.data.lot) : ""}${r.data.by ? " · " + esc(r.data.by) : ""}</p>` : ""}
      ${r.data.text ? `<p class="hz-pre">${esc(r.data.text)}</p>` : ""}
      ${r.status !== "bekliyor" ? `<p class="lv-muted">${esc(r.decided_by)} · ${esc(h.fmtDT(r.decided_at))}${r.decision_note ? " · " + esc(r.decision_note) : ""}</p>` : canWrite ? `<div class="lv-actions"><button type="button" class="button primary" data-ok="${esc(r.id)}">${T("Onayla")}</button><button type="button" class="button danger" data-no="${esc(r.id)}">${T("Reddet")}</button></div>` : ""}</article>`).join("")}</div>` : h.empty("Bu listede bildirim yok.")}`;
  box.querySelectorAll("[data-st]").forEach(b => b.onclick = () => { ss("vz-cf-rs", b.dataset.st); h.again(); });
  box.onclick = e => {
    const ok = e.target.closest("[data-ok]"), no = e.target.closest("[data-no]");
    const r = d.reports.find(x => x.id === (ok || no)?.dataset[ok ? "ok" : "no"]); if (!r) return;
    if (no) return ask(T("Bildirimi reddet"), [["note", "Gerekçe (çiftçi görür)", "textarea", {required: true}]], v => post({op: "ext.farm.report.decide", id: r.id, decision: "red", note: v.note}), {label: "Reddet", after: () => {}});
    if (r.kind === "ilac") return ask(T("İlaç bildirimini onayla"), [
      ["productName", "Ürün adı", "text", {value: r.data.product || "", required: true, wide: true}], ["dose", "Doz", "text", {value: r.data.dose || ""}], ["route", "Uygulama yolu", "text", {value: r.data.route || ""}],
      ["milkH", "Süt arınması (saat)", "number", {min: 0, step: 1, hint: T("Bilinmiyorsa boş bırakın: hayvan doğrulanana kadar arınmada sayılır.")}], ["meatH", "Et arınması (saat)", "number", {min: 0, step: 1}],
      ["wdSource", "Arınma kaynağı (prospektüs / katalog)", "text", {wide: true}], ["wdConfirmed", "Arınma süresini kaynağından doğruladım", "check", {wide: true}], ["note", "Not", "textarea", {rows: 2}]],
      v => post({op: "ext.farm.report.decide", id: r.id, decision: "onay", ...v, milkH: num(v.milkH), meatH: num(v.meatH)}), {label: "Onayla ve kaydet"});
    if (["hastalik", "dogum_sorun"].includes(r.kind)) return ask(T("Bildirimi onayla"), [["openCase", "Bu hayvan için vaka aç", "check", {value: true, wide: true}], ["note", "Not", "textarea", {rows: 2}]], v => post({op: "ext.farm.report.decide", id: r.id, decision: "onay", ...v}), {label: "Onayla"});
    if (r.kind === "olum") return ask(T("Ölüm bildirimini onayla"), [["html", "", "html", {html: `<p>${T("Onaylanınca hayvan 'öldü' olarak çıkışa alınır ve resmî bildirim listesine düşer.")}</p>`}], ["note", "Not", "textarea", {rows: 2}]], v => post({op: "ext.farm.report.decide", id: r.id, decision: "onay", note: v.note}), {label: "Onayla"});
    ask(T("Bildirimi onayla"), [["note", "Not", "textarea", {rows: 2}]], v => post({op: "ext.farm.report.decide", id: r.id, decision: "onay", note: v.note}), {label: "Onayla"});
  };
}

/* ================= EXCEL İLE HAYVAN AKTARIMI ================= */
const IMPORT_FIELDS = [["tag", "Küpe no", ["küpe", "kupe", "kulak", "tag", "ear", "küpe no", "kupe no"]], ["rfid", "RFID / elektronik", ["rfid", "elektronik", "çip", "cip", "transponder", "eid"]],
  ["name", "Ad", ["ad", "isim", "name", "adı"]], ["species", "Tür", ["tür", "tur", "species", "cins"]], ["sex", "Cinsiyet", ["cinsiyet", "sex", "gender"]], ["breed", "Irk", ["ırk", "irk", "breed"]],
  ["birth", "Doğum tarihi", ["doğum", "dogum", "birth", "d.tarihi", "doğum tarihi"]], ["group", "Grup", ["grup", "group", "padok", "bölme"]], ["dam", "Anne küpe", ["anne", "dam", "ana"]],
  ["sire", "Baba / boğa", ["baba", "boğa", "boga", "sire", "koç", "koc", "teke"]], ["color", "Renk", ["renk", "color", "don"]], ["notes", "Not", ["not", "açıklama", "aciklama", "notes"]]];
async function aktar(h) {
  const {T, esc, box, post, toast, farm, canWrite} = h;
  box.innerHTML = `<div class="lv-card"><header><h2>${T("Excel / CSV dosyasından hayvan aktarımı")}</h2></header>
    <p class="lv-muted">${T("Dosyanın ilk satırı başlık olmalıdır. Sütunlar otomatik eşleşir; gerekirse değiştirin. Önce önizleme yapılır, hiçbir kayıt yazılmaz. Aynı küpe ikinci kez eklenmez; anne küpesi dosyada ya da kayıtlarda varsa bağlanır.")}</p>
    <div class="lv-toolbar"><input type="file" accept=".xlsx,.csv,.tsv" data-file ${canWrite ? "" : "disabled"}><label class="lv-check"><input type="checkbox" data-bad><span>${T("Resmî biçime uymayan küpeleri de kabul et")}</span></label></div>
    <div data-map></div><div data-res></div></div>`;
  const out = box.querySelector("[data-map]"), res = box.querySelector("[data-res]");
  box.querySelector("[data-file]").onchange = async e => {
    const f = e.target.files[0]; if (!f) return;
    out.innerHTML = `<p class="lv-muted">${T("Dosya okunuyor…")}</p>`; res.innerHTML = "";
    let groups;
    try { groups = await (await import("./migration-file.js")).readMigrationFile(f); } catch (x) { out.innerHTML = `<p class="lv-bad">${esc(x.message)}</p>`; return; }
    groups = groups.filter(g => g.headers?.length && g.rows?.length);
    if (!groups.length) { out.innerHTML = `<p class="lv-bad">${T("Dosyada okunacak tablo bulunamadı.")}</p>`; return; }
    const draw = gi => {
      const g = groups[gi], low = g.headers.map(x => String(x).toLocaleLowerCase("tr").trim());
      const guess = Object.fromEntries(IMPORT_FIELDS.map(([k, , keys]) => [k, low.findIndex(x => keys.some(kw => x === kw || x.includes(kw)))]));
      out.innerHTML = `${groups.length > 1 ? `<label class="lv-f"><span>${T("Sayfa")}</span><select data-sheet>${groups.map((x, i) => `<option value="${i}" ${i === gi ? "selected" : ""}>${esc(x.name)} (${x.rows.length})</option>`).join("")}</select></label>` : ""}
        <div class="lv-grid cf-map">${IMPORT_FIELDS.map(([k, l]) => `<label class="lv-f"><span>${T(l)}</span><select data-col="${k}"><option value="-1">—</option>${g.headers.map((x, i) => `<option value="${i}" ${guess[k] === i ? "selected" : ""}>${esc(x)}</option>`).join("")}</select></label>`).join("")}
        <label class="lv-f"><span>${T("Tür sütunu yoksa")}</span><select data-sp>${Object.entries(h.SPECIES).map(([k, l]) => `<option value="${k}">${esc(T(l))}</option>`).join("")}</select></label></div>
        <p class="lv-muted">${g.rows.length} ${T("satır")} · ${T("İlk satırlar")}:</p>${table(h, g.headers.slice(0, 8).map((x, i) => [esc(x), r => esc(r[i] ?? "")]), g.rows.slice(0, 5))}
        <div class="lv-actions"><button type="button" class="button" data-dry>${T("Önizle (yazmadan kontrol et)")}</button><button type="button" class="button primary" data-go disabled>${T("Aktar")}</button></div>`;
      out.querySelector("[data-sheet]")?.addEventListener("change", ev => draw(+ev.target.value));
      const rows = () => {
        const map = {}; out.querySelectorAll("[data-col]").forEach(s => { if (+s.value >= 0) map[s.dataset.col] = +s.value; });
        return g.rows.map(r => Object.fromEntries(Object.entries(map).map(([k, i]) => [k, String(r[i] ?? "").trim()])));
      };
      const run = async dry => {
        const all = rows(), sum = {added: 0, existing: 0, linked: 0, ready: 0, problems: [], problemCount: 0};
        const btns = out.querySelectorAll("button"); btns.forEach(b => b.disabled = true);
        try {
          for (let i = 0; i < all.length; i += 2000) {
            const r = await post({op: "ext.farm.import.animals", farm, rows: all.slice(i, i + 2000), start: i, dry, species: out.querySelector("[data-sp]").value, allowBadTag: box.querySelector("[data-bad]").checked});
            for (const k of ["added", "existing", "linked", "ready", "problemCount"]) sum[k] += r[k] || 0;
            sum.problems.push(...(r.problems || []));
            res.innerHTML = `<p class="lv-muted">${T("İşleniyor")}… ${Math.min(all.length, i + 2000)}/${all.length}</p>`;
          }
          res.innerHTML = `<div class="hz-tiles">${dry ? tile(T("Eklenecek"), N(sum.ready), "ok") : tile(T("Eklendi"), N(sum.added), "ok")}${tile(T("Zaten kayıtlı"), N(sum.existing))}${tile(T("Anne bağı"), N(sum.linked))}${tile(T("Sorunlu satır"), N(sum.problemCount), sum.problemCount ? "warn" : "")}</div>
            ${sum.problems.length ? table(h, [["Satır", p => esc(p.row)], ["Sorun", p => esc(T(p.msg.split(": ")[0]) + (p.msg.includes(": ") ? ": " + p.msg.split(": ").slice(1).join(": ") : ""))]], sum.problems.slice(0, 200)) : ""}`;
          if (!dry) toast(T("Aktarım tamamlandı."));
          out.querySelector("[data-go]").disabled = !dry || !sum.ready;
        } catch (x) { res.innerHTML = `<p class="lv-bad">${esc(x.message)}</p>`; }
        finally { out.querySelector("[data-dry]").disabled = false; if (!dry) out.querySelector("[data-go]").disabled = true; }
      };
      out.querySelector("[data-dry]").onclick = () => run(true);
      out.querySelector("[data-go]").onclick = () => run(false);
    };
    draw(0);
  };
}

/* ================= RASYON ================= */
async function rasyon(h) {
  const {T, esc, box, get, post, toast, farm, canWrite} = h;
  const d = await get({view: "ext.feed.rations", farm});
  const sel = ss("vz-cf-ration");
  if (sel === "yeni" || sel.startsWith("edit:")) return builder(h, d, sel.startsWith("edit:") ? sel.slice(5) : "");
  if (sel && d.rations.some(r => r.id === sel)) return rationDetail(h, sel);
  const stLab = {aktif: ["Etkin", "ok"], taslak: ["Taslak", ""], arsiv: ["Arşiv", "danger"]};
  box.innerHTML = `<div class="lv-alert warn"><b>!</b><div>${esc(T(d.note))}</div></div>
    <div class="lv-card"><header><h2>${T("Rasyonlar")}</h2>${canWrite ? `<button type="button" class="button primary" data-new>${T("Yeni rasyon hazırla")}</button>` : ""}</header>
    ${table(h, [["Ad", r => `<button type="button" class="lv-link" data-open="${esc(r.id)}"><b>${esc(r.name)}</b></button>`], ["Grup", r => esc(r.grp || T("Tüm hayvanlar"))], ["Dönem", r => esc(T(d.stages[r.stage] || r.stage))],
      ["Baş", r => esc(r.head || "—")], ["Maliyet / baş / gün", r => money(r.cost_head)], ["Depodan düş", r => r.deduct == 1 ? T("Evet") : T("Hayır")], ["Durum", r => h.chip(T(stLab[r.status]?.[0] || r.status), stLab[r.status]?.[1] || "")], ["Güncelleme", r => esc(h.fmtDT(r.updated_at))]], d.rations, "Henüz rasyon yok. 'Yeni rasyon hazırla' ile başlayın.")}</div>
    <div class="lv-card"><header><h2>${T("İşletmedeki gruplar")}</h2></header>${bars(d.groups.map(g => ({label: esc((g.grp || T("Grupsuz")) + " · " + T(h.SPECIES[g.species] || g.species)), value: +g.n})), {unit: " " + T("baş")})}</div>`;
  box.querySelector("[data-new]")?.addEventListener("click", () => { ss("vz-cf-ration", "yeni"); h.again(); });
  box.querySelectorAll("[data-open]").forEach(b => b.onclick = () => { ss("vz-cf-ration", b.dataset.open); h.again(); });
}
async function rationDetail(h, id) {
  const {T, esc, box, get, post, toast, canWrite} = h;
  const d = await get({view: "ext.feed.ration", id}), r = d.ration, res = r.result || {};
  box.innerHTML = `<div class="lv-toolbar hz-noprint"><button type="button" class="button" data-back>← ${T("Rasyonlar")}</button>${canWrite ? `<button type="button" class="button" data-edit>${T("Düzenle / yeniden hesapla")}</button>
      ${r.status !== "aktif" ? `<button type="button" class="button primary" data-st="aktif">${T("Etkinleştir")}</button>` : `<button type="button" class="button" data-st="taslak">${T("Taslağa al")}</button>`}<button type="button" class="button" data-st="arsiv">${T("Arşivle")}</button>` : ""}
      <button type="button" class="button" data-print>${T("Karma çizelgesini yazdır")}</button></div>
    <div class="lv-alert warn hz-noprint"><b>!</b><div>${esc(T(d.note))}</div></div>
    <div class="hz-tiles hz-noprint">${tile(T("Maliyet / baş / gün"), `<b>${money(r.cost_head)}</b>`)}${tile(T("Kuru madde"), N(res.got?.dmi, 1), "", "kg/" + T("gün"))}${tile(T("Enerji (NEL)"), N(res.got?.nel, 1), "", "Mcal")}${tile(T("Şimdiki baş sayısı"), N(r.headNow))}</div>
    <div class="hz-noprint">${healthPanel({...h, stageName: d.stages[r.stage]}, res.health)}</div>
    <div class="lv-cols hz-noprint"><div class="lv-card"><header><h2>${T("Yemler (baş / gün)")}</h2></header>${lines(h, res.lines || [])}</div><div class="lv-card"><header><h2>${T("Hedef kontrolü")}</h2></header>${checks(h, res)}</div></div>
    <article class="lv-card" data-mix><header><div><h2>${T("Karma (TMR) yükleme çizelgesi")}</h2><p>${esc(r.farm)} · ${esc(r.name)} · ${esc(r.grp || T("Tüm hayvanlar"))} · ${r.mixing.head} ${T("baş")}</p></div><b>${h.fmtD(h.today())}</b></header>
      ${table(h, [["Sıra", (x, i) => i + 1], ["Yem", x => esc(x.name)], ["Baş başına kg", x => fmt(x.perHead, 2)], ["Grup toplamı kg", x => `<b>${fmt(x.total, 1)}</b>`], ["Kümülatif kg (kantar)", x => fmt(x.cumulative, 1)]], r.mixing.rows)}
      <p><b>${T("Toplam")}: ${fmt(r.mixing.total, 1)} kg</b> · ${T("Sıra: kuru kaba yem → yaş kaba / silaj → kesif → mineral. Karıştırma süresini aşırı uzatmayın.")}</p><p class="lv-muted">${esc(T(d.note))}</p>
      <footer><span>${T("Hazırlayan")}: ${esc(r.author || "")}</span><span>${T("Hekim / zooteknist onayı")}</span></footer></article>`;
  box.querySelector("[data-back]").onclick = () => { ss("vz-cf-ration", ""); h.again(); };
  box.querySelector("[data-edit]")?.addEventListener("click", () => { ss("vz-cf-ration", "edit:" + id); h.again(); });
  box.querySelector("[data-print]").onclick = () => printBox(box.querySelector("[data-mix]"));
  box.querySelectorAll("[data-st]").forEach(b => b.onclick = async () => { b.disabled = true; try { await post({op: "ext.feed.ration.status", id, status: b.dataset.st}); toast(T("Kaydedildi.")); if (b.dataset.st === "arsiv") ss("vz-cf-ration", ""); h.again(); } catch (x) { toast(x.message, true); b.disabled = false; } });
}
function lines(h, ls) {
  const {T, esc} = h;
  return table(h, [["Yem", l => esc(l.name)], ["kg (yaş)", l => `<b>${fmt(l.kg, 2)}</b>`], ["kg KM", l => fmt(l.dmKg, 2)], ["Maliyet", l => money(l.cost)]], ls.filter(l => l.kg > 0), "Yem yok.");
}
function checks(h, res) {
  const {T, esc} = h;
  if (!res.checks) return "";
  return `<div class="cf-checks">${res.checks.map(c => `<div class="cf-check ${c.ok ? "ok" : "bad"}"><span>${c.ok ? "✓" : "!"}</span><b>${esc(T(c.label))}</b><em>${fmt(c.value, 2)} ${esc(T(c.unit))}</em><small>${c.min != null ? "≥ " + fmt(c.min, 2) : ""}${c.min != null && c.max != null ? " · " : ""}${c.max != null ? "≤ " + fmt(c.max, 2) : ""}</small></div>`).join("")}</div>
    ${(res.warnings || []).map(w => `<div class="lv-alert warn"><b>!</b><div>${esc(T(w))}</div></div>`).join("")}
    <p class="lv-muted">${T("Ca:P")} ${fmt(res.got?.caP, 2)} · ${T("Enerji yoğunluğu")} ${fmt(res.got?.nelDensity, 2)} Mcal/kg KM · ${T("Kaba yem")} %${fmt(res.got?.forage, 1)}</p>`;
}
/* ---------------- rasyon hedefleri ve sağlık karnesi ---------------- */
const GOALS = [
  ["denge", "Dengeli", "Hedefleri karşılayan en ucuz rasyon", "M4 19h16M12 5v14M6 9l-3 6h6zM18 9l-3 6h6zM6 9h12"],
  ["ureme", "Üreme ve döl verimi", "Negatif enerji dengesi ve fazla proteinden korur; kızgınlığı ve gebe kalmayı destekler", "M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z"],
  ["sut", "Süt verimi", "Daha çok süt; süt yağı ve proteini korunur", "M12 3s6 6.5 6 11a6 6 0 0 1-12 0c0-4.5 6-11 6-11zM9 14a3 3 0 0 0 3 3"],
  ["besi", "Besi: günlük kilo artışı", "Hedef günlük canlı ağırlık artışı, yem dönüşümü ve kesime kalan gün", "M3 17l6-6 4 4 8-8M15 7h6v6"],
];
const RX = {
  asidoz: ["Asidoz (rumen asidozu)", "Rumen pH'sı dengede kalır: ishal, yem seçme, tüketimde dalgalanma ve rumen asidozu beklenmez.", "Kaba yemi artırın, kesif yemi öğünlere bölün veya karma (TMR) olarak verin; tampon (sodyum bikarbonat) ekleyin ve rasyon değişikliğini 2–3 haftaya yayın."],
  deplasman: ["Şirden kayması (abomazum deplasmanı)", "Rumen dolgunluğu ve fiziksel lif yeterli: doğum sonrası şirden kayması riski düşüktür.", "Uzun saplı kuru ot ile fiziksel lifi artırın, doğum sonrası yem tüketimini günlük izleyin ve ani rasyon değişikliğinden kaçının."],
  ayak: ["Ayak sorunları (laminitis, taban ülseri)", "Asidoza bağlı laminitis, taban ülseri ve topallık riski düşüktür.", "Asidoz riskini azaltın; biyotin ve çinko takviyesi, düzenli tırnak bakımı ve ayak banyosu uygulayın."],
  dol: ["Döl problemleri (kızgınlık, gebe kalma, embriyo kaybı)", "Enerji ve protein dengeli: sessiz kızgınlık, tekrar tohumlama ve erken embriyo kaybı riski düşüktür.", "Enerji açığını kapatın, ham proteini %17'nin üzerine çıkarmayın (yüksek süt üresi), fosforu ve Ca:P oranını düzeltin; vücut kondisyonunu izleyin."],
  sutDusus: ["Süt verimi düşüşü", "Enerji, protein ve yem tüketimi hedefi karşılıyor: hedeflenen süt verimi korunur.", "Enerji ve proteini hedefe getirin; yemliğin boş kalmamasını ve temiz suya sürekli erişimi sağlayın."],
  sutYag: ["Süt yağı düşüşü", "Kaba yem ve fiziksel lif yeterli: süt yağı oranı korunur.", "Kaba yem payını %45'in, kaba yemden gelen NDF'yi %20'nin üzerine çıkarın; nişasta ve şeker yükünü azaltın."],
  sutProtein: ["Süt proteini düşüşü", "Rumen enerjisi ve protein yeterli: süt proteini oranı korunur.", "Enerjiyi ve kaliteli proteini artırın; nişasta + şeker (NFC) %30'un altına düşmesin."],
  ketozis: ["Ketozis / gebelik toksemisi", "Enerji dengesi uygun: ketozis ve karaciğer yağlanması riski düşüktür.", "Enerji açığını kapatın (kuru dönemde ise fazla enerjiyi azaltın); doğum sonrası ilk 3 haftada keton testi yapın, destek tedavisini hekiminizle planlayın."],
  sutHummasi: ["Süt humması (doğum felci)", "Doğum öncesi kalsiyum ve fosfor uygun: süt humması ve buna bağlı son atamama (retensiyo) riski düşüktür.", "Doğum öncesi kalsiyumu %0,5'in, fosforu %0,4'ün altına indirin; anyonik tuz (DCAD) programını hekiminizle planlayın."],
  yaglanma: ["Aşırı kondisyon (yağlanma)", "Enerji ihtiyaç kadar: aşırı yağlanma ve doğum güçlüğü riski düşüktür.", "Enerji yoğunluğunu azaltın (saman gibi düşük enerjili kaba yem ekleyin); vücut kondisyon puanını 3,0–3,5 arasında tutun."],
  gelisim: ["Gelişme ve günlük kilo artışı", "Enerji ve protein hedef büyümeyi karşılıyor: hedeflenen günlük kilo artışı beklenir.", "Enerji ve proteini hedefe getirin; iki haftada bir tartımla gerçek artışı kontrol edin."],
  sisme: ["Şişkinlik ve karaciğer apsesi", "Kaba yem ve nişasta dengeli: şişkinlik ve karaciğer apsesi riski düşüktür.", "Kaba yemi en az %12–15 tutun, tahılı çok ince öğütmeyin ve kesif yemi kademeli artırın."],
  idrarTasi: ["İdrar taşı (ürolitiyazis)", "Ca:P oranı uygun: erkek besi hayvanlarında idrar taşı riski düşüktür.", "Ca:P oranını en az 2:1'e getirin (kireç taşı ekleyin), tuz ve temiz su erişimini artırın; idrar asitleştirici için hekime danışın."],
};
const WHY = {forage: ["Kaba yem payı %{v} (öneri ≥ %{t})", 1], nfc: ["Nişasta + şeker (NFC) %{v} (öneri ≤ %{t})", -1], nfcLow: ["Nişasta + şeker (NFC) %{v} (öneri ≥ %{t})", 1],
  fndf: ["Kaba yemden gelen NDF %{v} (öneri ≥ %{t})", 1], ndf: ["Toplam NDF %{v} (öneri ≥ %{t})", 1], dmi: ["Kuru madde karşılama %{v} (öneri ≥ %{t})", 1],
  dens: ["Enerji yoğunluğu {v} Mcal/kg KM (öneri ≤ {t})", -1], energy: ["Enerji karşılama %{v} (öneri ≥ %{t})", 1], energyHigh: ["Enerji karşılama %{v} (öneri ≤ %{t})", -1],
  protein: ["Protein karşılama %{v} (öneri ≥ %{t})", 1], cpHigh: ["Ham protein %{v} (öneri ≤ %{t})", -1], p: ["Fosfor %{v} (öneri ≥ %{t})", 1], pHigh: ["Fosfor %{v} (öneri ≤ %{t})", -1],
  caHigh: ["Kalsiyum %{v} (öneri ≤ %{t})", -1], caP: ["Ca:P oranı {v}:1 (öneri ≥ {t}:1)", 1], milk: ["Beklenen süt {v} L/gün (hedef {t} L)", 1], adg: ["Beklenen artış {v} kg/gün (hedef {t} kg)", 1]};
const LEVEL = [["Düşük risk", "ok"], ["Orta risk", "warn"], ["Yüksek risk", "bad"]];
function healthPanel(h, hl) {
  const {T, esc} = h;
  if (!hl || !Array.isArray(hl.risks)) return "";
  const g = GOALS.find(x => x[0] === hl.goal) || GOALS[0], pf = hl.perf || {};
  const cnt = [0, 1, 2].map(l => hl.risks.filter(r => r.level === l).length);
  const sc = Math.max(0, Math.min(100, +hl.score || 0)), tone = cnt[2] > 1 || sc < 55 ? "bad" : cnt[2] || sc < 80 ? "warn" : "ok";
  const fill = (s, v, t, d) => T(s).replace("{v}", fmt(v, d)).replace("{t}", fmt(t, d));
  const kpi = (label, val, unit = "", sub = "") => `<div class="rx-kpi"><span>${T(label)}</span><b>${val}<small>${unit ? " " + esc(T(unit)) : ""}</small></b>${sub ? `<em>${sub}</em>` : ""}</div>`;
  const kp = [];
  if (pf.milkExpected != null) {
    const pct = pf.milkTarget > 0 ? Math.min(130, pf.milkExpected / pf.milkTarget * 100) : 100;
    kp.push(`<div class="rx-kpi rx-wide"><span>${T("Beklenen süt")}</span><b>${N(pf.milkExpected, 1)}<small> L/${T("gün")}</small></b>
      <div class="rx-meter"><i style="--w:${Math.round(Math.min(100, pct / 1.3))}%"></i>${pf.milkTarget > 0 ? `<u style="--w:${Math.round(100 / 1.3)}%" title="${T("Hedef")}"></u>` : ""}</div>
      <em>${T("Enerjiye göre")} ${fmt(pf.milkEnergy, 1)} L · ${T("Proteine göre")} ${fmt(pf.milkProtein, 1)} L · ${T("Sınırlayan")}: <b>${T(pf.milkLimit === "protein" ? "Protein" : "Enerji")}</b>${pf.milkTarget > 0 ? ` · ${T("Hedef")} ${fmt(pf.milkTarget, 1)} L` : ""}</em></div>`);
  }
  if (pf.adgExpected != null) {
    kp.push(kpi("Beklenen günlük kilo artışı", N(pf.adgExpected, 2), "kg/gün", pf.adgTarget > 0 ? `${T("Hedef")} ${fmt(pf.adgTarget, 2)} kg` : ""));
    if (pf.fcr != null) kp.push(kpi("Yem dönüşümü", N(pf.fcr, 1), "kg KM / kg artış"));
    if (pf.costPerKg != null) kp.push(kpi("1 kg artışın yem maliyeti", `<b>${money(pf.costPerKg)}</b>`));
    if (pf.daysToTarget != null) kp.push(kpi("Hedef ağırlığa kalan", N(pf.daysToTarget), "gün", `${T("Hedef")} ${fmt(pf.targetBw, 0)} kg`));
  }
  kp.push(kpi("Enerji dengesi", `<b class="${pf.energyBalance < -0.3 ? "rx-neg" : ""}">${pf.energyBalance > 0 ? "+" : ""}${fmt(pf.energyBalance, 1)}</b>`, "Mcal/gün", `${T("Enerji karşılama")} %${fmt(pf.energyPct, 0)} · ${T("Protein karşılama")} %${fmt(pf.proteinPct, 0)}`));
  const cards = hl.risks.slice().sort((a, b) => b.level - a.level).map(r => {
    const d = RX[r.key]; if (!d) return "";
    const why = (r.why || []).filter(([c, v, t]) => WHY[c] && v != null && !(["milk", "adg"].includes(c) && !(t > 0)))
      .map(([c, v, t]) => { const ok = WHY[c][1] > 0 ? v >= t * 0.999 : v <= t * 1.001; return `<li class="${ok ? "is-ok" : "is-bad"}">${esc(fill(WHY[c][0], v, t, ["dens", "caP", "p", "pHigh", "caHigh", "adg"].includes(c) ? 2 : 1))}</li>`; }).join("");
    const [lab, cls] = LEVEL[r.level] || LEVEL[0];
    return `<article class="rx-risk rx-${cls}"><header><span class="rx-dot" aria-hidden="true"></span><h3>${T(d[0])}</h3><em>${T(lab)}</em></header>
      ${why ? `<ul>${why}</ul>` : ""}<p>${r.level === 0 ? `<b>${T("Bu rasyonla")}:</b> ${T(d[1])}` : `<b>${T("Ne yapmalı")}:</b> ${T(d[2])}`}</p></article>`;
  }).join("");
  const safe = hl.risks.filter(r => r.level === 0 && RX[r.key]).map(r => T(RX[r.key][0]));
  return `<section class="lv-card rx-health" data-rx-health>
    <header><div><h2>${T("Rasyon sağlık ve verim karnesi")}</h2><p class="lv-muted">${T("Hedef")}: <b>${T(g[1])}</b> · ${T(h.stageName || "")}</p></div></header>
    <div class="rx-top"><div class="rx-ring rx-${tone}" style="--p:${sc}" role="img" aria-label="${T("Rasyon sağlık puanı")} ${sc}/100"><b>${sc}</b><small>/100</small></div>
      <div class="rx-sum"><b>${T(tone === "ok" ? "Güvenli ve dengeli rasyon" : tone === "warn" ? "Dikkat gerektiren noktalar var" : "Bu rasyon sağlık sorunlarına yol açabilir")}</b>
        <div class="rx-pills"><span class="rx-pill ok">${cnt[0]} ${T("düşük")}</span><span class="rx-pill warn">${cnt[1]} ${T("orta")}</span><span class="rx-pill bad">${cnt[2]} ${T("yüksek")}</span></div>
        ${safe.length ? `<p class="rx-safe"><b>${T("Bu rasyonla şu sorunları yaşamazsınız")}:</b> ${safe.join(" · ")}</p>` : ""}</div>
      <div class="rx-kpis">${kp.join("")}</div></div>
    <div class="rx-grid">${cards}</div>
    <p class="lv-muted rx-note">${T("Risk değerlendirmesi NRC yaklaşımı ve yaygın saha eşiklerine dayanır; yem analizi, vücut kondisyonu ve sürü gözlemiyle birlikte hekim / zooteknist tarafından yorumlanmalıdır.")}</p></section>`;
}
async function builder(h, d, editId) {
  const {T, esc, box, get, post, toast, farm} = h;
  const lib = (await get({view: "ext.feed.library"})).feeds.filter(f => !f.archived);
  let base = {species: "sigir", stage: "sagmal", group: "", params: {bw: 650, milk: 30, fat: 3.7}, items: [], name: "", head: "", deduct: true, goal: "denge"};
  if (editId) {
    const r = (await get({view: "ext.feed.ration", id: editId})).ration;
    base = {species: r.species, stage: r.stage, group: r.grp, params: r.params || {}, items: (r.items || []).map(i => ({feed: i.feed, min: i.min, max: i.max, price: i.price})), name: r.name, head: r.head || "", deduct: r.deduct == 1, goal: r.targets?.goal || "denge"};
  } else {
    const pick = k => lib.filter(f => f.kind === k);
    base.items = [...pick("kaba").slice(0, 3), ...pick("kesif").slice(0, 3), ...pick("mineral").slice(0, 1)].map(f => ({feed: f.id, price: f.price || "", min: "", max: ""}));
  }
  const small = sp => ["koyun", "keci"].includes(sp);
  const PARAMS = [["bw", "Canlı ağırlık (kg)"], ["milk", "Süt (L/gün)"], ["fat", "Süt yağı (%)"], ["protein", "Süt proteini (%)"], ["adg", "Günlük canlı ağırlık artışı (kg)"], ["targetBw", "Hedef kesim ağırlığı (kg)"], ["pregDays", "Gebelik günü"]];
  const SHOW = {milk: ["sagmal", "kucuk_sagmal"], fat: ["sagmal", "kucuk_sagmal"], protein: ["sagmal", "kucuk_sagmal"], adg: ["besi", "kuzu_besi", "duve", "buzagi"], targetBw: ["besi", "kuzu_besi"], pregDays: ["sagmal", "kuru", "yakin", "duve", "kucuk_bakim"]};
  let goal = GOALS.some(g => g[0] === base.goal) ? base.goal : "denge";
  const feedOpt = sel => `<option value="">—</option>${["kaba", "kesif", "yan", "mineral"].map(k => `<optgroup label="${T({kaba: "Kaba yem", kesif: "Kesif yem", yan: "Yan ürün", mineral: "Mineral / katkı"}[k])}">${lib.filter(f => f.kind === k).map(f => `<option value="${esc(f.id)}" ${f.id === sel ? "selected" : ""}>${esc(f.name)}</option>`).join("")}</optgroup>`).join("")}`;
  const row = it => `<tr><td><select data-feed>${feedOpt(it.feed)}</select></td><td><input type="number" step="0.01" min="0" inputmode="decimal" data-price value="${esc(it.price ?? "")}" placeholder="₺/kg"></td>
    <td><input type="number" step="0.1" min="0" inputmode="decimal" data-min value="${esc(it.min ?? "")}"></td><td><input type="number" step="0.1" min="0" inputmode="decimal" data-max value="${esc(it.max ?? "")}"></td><td><button type="button" class="lv-x" data-del aria-label="${T("Sil")}">×</button></td></tr>`;
  box.innerHTML = `<div class="lv-toolbar"><button type="button" class="button" data-back>← ${T("Rasyonlar")}</button></div>
    <div class="lv-alert warn"><b>!</b><div>${esc(T(d.note))}</div></div>
    <div class="lv-card"><header><h2>${editId ? T("Rasyonu düzenle") : T("Yeni rasyon")}</h2></header>
      <div class="rx-goals" role="radiogroup" aria-label="${T("Rasyon hedefi")}">${GOALS.map(([k, l, dsc, ic]) => `<button type="button" role="radio" class="rx-goal rx-g-${k}" data-goal="${k}" aria-checked="${k === goal}"><svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${ic}"/></svg><b>${T(l)}</b><small>${T(dsc)}</small></button>`).join("")}</div>
      <div class="lv-grid"><label class="lv-f"><span>${T("Tür")}</span><select data-sp>${Object.entries(h.SPECIES).map(([k, l]) => `<option value="${k}" ${k === base.species ? "selected" : ""}>${esc(T(l))}</option>`).join("")}</select></label>
        <label class="lv-f"><span>${T("Dönem")}</span><select data-stage>${Object.entries(d.stages).map(([k, l]) => `<option value="${k}" ${k === base.stage ? "selected" : ""}>${esc(T(l))}</option>`).join("")}</select></label>
        <label class="lv-f"><span>${T("Grup")}</span><select data-grp><option value="">${T("Tüm hayvanlar")}</option>${[...new Set(d.groups.map(g => g.grp).filter(Boolean))].map(g => `<option ${g === base.group ? "selected" : ""}>${esc(g)}</option>`).join("")}</select></label>
        ${PARAMS.map(([k, l]) => `<label class="lv-f" data-pw="${k}"><span>${T(l)}</span><input type="number" step="0.01" min="0" inputmode="decimal" data-p="${k}" value="${esc(base.params[k] ?? "")}"></label>`).join("")}</div>
      <div class="lv-toolbar"><button type="button" class="button" data-needs>${T("Hedefleri göster")}</button><span class="lv-muted" data-needs-out></span></div></div>
    <div class="lv-card"><header><h2>${T("Kullanılacak yemler")}</h2><button type="button" class="button" data-add>${T("Yem ekle")}</button></header>
      <p class="lv-muted">${T("Fiyatı yaş ağırlık kilogramı başına girin (₺/kg). Fiyat girilmeyen yemin maliyeti 0 sayılır ve program onu ucuz sanıp fazla kullanabilir. En az / en çok sınırları kg (yaş) / baş / gündür; boş bırakılabilir.")}</p>
      <div class="lv-table-wrap"><table class="lv-table cf-items"><thead><tr><th>${T("Yem")}</th><th>${T("Fiyat ₺/kg")}</th><th>${T("En az kg")}</th><th>${T("En çok kg")}</th><th></th></tr></thead><tbody data-items>${base.items.map(row).join("")}</tbody></table></div>
      <div class="lv-actions"><button type="button" class="button primary" data-solve>${T("En ucuz rasyonu hesapla")}</button></div><p class="lv-bad" data-err hidden></p></div>
    <div data-result></div>`;
  const q = s => box.querySelector(s), tb = q("[data-items]");
  q("[data-back]").onclick = () => { ss("vz-cf-ration", editId || ""); h.again(); };
  q("[data-add]").onclick = () => tb.insertAdjacentHTML("beforeend", row({}));
  tb.onclick = e => { if (e.target.closest("[data-del]")) e.target.closest("tr").remove(); };
  tb.onchange = e => { const s = e.target.closest("[data-feed]"); if (!s) return; const f = lib.find(x => x.id === s.value); const p = s.closest("tr").querySelector("[data-price]"); if (f && !p.value && f.price) p.value = f.price; };
  const vis = () => { const st = q("[data-stage]").value; box.querySelectorAll("[data-pw]").forEach(l => { const w = SHOW[l.dataset.pw]; l.hidden = !!w && !w.includes(st) && !l.querySelector("input").value; }); };
  q("[data-sp]").onchange = e => { const st = q("[data-stage]"); if (small(e.target.value) && !["kucuk_sagmal", "kucuk_bakim", "kuzu_besi"].includes(st.value)) st.value = "kucuk_sagmal"; if (!small(e.target.value) && (st.value.startsWith("kucuk") || st.value === "kuzu_besi")) st.value = "sagmal"; vis(); };
  q("[data-stage]").addEventListener("change", vis);
  box.querySelectorAll("[data-goal]").forEach(b => b.onclick = () => {
    goal = b.dataset.goal; box.querySelectorAll("[data-goal]").forEach(x => x.setAttribute("aria-checked", String(x === b)));
    const st = q("[data-stage]"), sm = small(q("[data-sp]").value);
    if (goal === "sut" && !["sagmal", "kucuk_sagmal"].includes(st.value)) st.value = sm ? "kucuk_sagmal" : "sagmal";
    if (goal === "besi" && !["besi", "kuzu_besi", "duve", "buzagi"].includes(st.value)) st.value = sm ? "kuzu_besi" : "besi";
    if (goal === "ureme" && ["besi", "kuzu_besi", "buzagi"].includes(st.value)) st.value = sm ? "kucuk_bakim" : "sagmal";
    vis();
  });
  vis();
  const params = () => Object.fromEntries([...box.querySelectorAll("[data-p]")].map(i => [i.dataset.p, num(i.value)]).filter(([, v]) => v != null));
  const items = () => [...tb.querySelectorAll("tr")].map(tr => ({feed: tr.querySelector("[data-feed]").value, price: num(tr.querySelector("[data-price]").value), min: num(tr.querySelector("[data-min]").value), max: num(tr.querySelector("[data-max]").value)})).filter(i => i.feed)
    .map(i => Object.fromEntries(Object.entries(i).filter(([, v]) => v != null)));
  const req = () => ({species: q("[data-sp]").value, stage: q("[data-stage]").value, goal, params: params(), items: items()});
  q("[data-needs]").onclick = async () => {
    try { const t = (await get({view: "ext.feed.needs", stage: q("[data-stage]").value, species: q("[data-sp]").value, goal, ...params()})).targets;
      q("[data-needs-out]").textContent = `${T("Kuru madde")} ${fmt(t.dmi, 1)} kg · NEL ${fmt(t.nel, 1)} Mcal · ${T("Ham protein")} %${fmt(t.cp, 1)} · NDF %${fmt(t.ndfMin, 0)}–${fmt(t.ndfMax, 0)} · Ca %${fmt(t.ca, 2)} · P %${fmt(t.p, 2)} · ${T("Kaba yem")} ≥ %${fmt(t.forageMin, 0)}`;
    } catch (x) { toast(x.message, true); }
  };
  q("[data-solve]").onclick = async () => {
    const err = q("[data-err]"), out = q("[data-result]"), b = q("[data-solve]"); err.hidden = true; b.disabled = true;
    const r = req();
    try {
      const s = await post({op: "ext.feed.ration.solve", ...r});
      const noPrice = r.items.filter(i => !i.price).map(i => lib.find(f => f.id === i.feed)?.name).filter(Boolean);
      out.innerHTML = `${noPrice.length ? `<div class="lv-alert warn"><b>!</b><div>${T("Fiyatı girilmemiş yemler (maliyet 0 sayıldı)")}: ${esc(noPrice.join(", "))}</div></div>` : ""}
        <div class="hz-tiles">${tile(T("Maliyet / baş / gün"), `<b>${money(s.got.cost)}</b>`)}${tile(T("Yaş yem"), N(s.got.asfed, 1), "", "kg")}${tile(T("Kuru madde"), N(s.got.dmi, 1), "", "kg")}${tile(T("Hedef uyumu"), `<b>${s.checks.filter(c => c.ok).length}/${s.checks.length}</b>`, s.checks.every(c => c.ok) ? "ok" : "warn")}</div>
        ${healthPanel({...h, stageName: d.stages[r.stage]}, s.health)}
        <div class="lv-cols"><div class="lv-card"><header><h2>${T("Önerilen miktarlar")}</h2></header>${lines(h, s.lines)}</div><div class="lv-card"><header><h2>${T("Hedef kontrolü")}</h2></header>${checks(h, s)}</div></div>
        <div class="lv-card"><header><h2>${T("Rasyonu kaydet")}</h2></header><div class="lv-grid"><label class="lv-f wide"><span>${T("Rasyon adı")}</span><input data-name value="${esc(base.name || (T(d.stages[r.stage] || "") + " " + h.today()))}" required></label>
          <label class="lv-f"><span>${T("Baş sayısı (boşsa gruptaki hayvan sayısı)")}</span><input type="number" min="0" step="1" data-head value="${esc(base.head)}"></label>
          <label class="lv-check wide"><input type="checkbox" data-deduct ${base.deduct ? "checked" : ""}><span>${T("Etkinken her gün yem deposundan otomatik düş")}</span></label>
          <label class="lv-check wide"><input type="checkbox" data-act><span>${T("Kaydedince etkinleştir (aynı gruptaki önceki rasyon arşive alınır)")}</span></label></div>
          <div class="lv-actions"><button type="button" class="button primary" data-save>${T("Kaydet")}</button></div></div>`;
      out.querySelector("[data-save]").onclick = async ev => {
        ev.target.disabled = true;
        try {
          const sv = await post({op: "ext.feed.ration.save", farm, id: editId || "", group: q("[data-grp]").value, name: out.querySelector("[data-name]").value.trim(), head: num(out.querySelector("[data-head]").value) || 0, deduct: out.querySelector("[data-deduct]").checked, ...r});
          if (out.querySelector("[data-act]").checked) await post({op: "ext.feed.ration.status", id: sv.id, status: "aktif"});
          toast(T("Kaydedildi.")); ss("vz-cf-ration", sv.id); h.again();
        } catch (x) { toast(x.message, true); ev.target.disabled = false; }
      };
      out.scrollIntoView({behavior: still() ? "auto" : "smooth", block: "start"});
    } catch (x) { err.textContent = x.message; err.hidden = false; }
    finally { b.disabled = false; }
  };
}

/* ================= YEM KÜTÜPHANESİ ================= */
async function kutuphane(h) {
  const {T, esc, box, get, post, ask, canWrite} = h;
  const d = await get({view: "ext.feed.library"});
  const KIND = {kaba: "Kaba yem", kesif: "Kesif yem", yan: "Yan ürün", mineral: "Mineral / katkı"};
  const noPrice = d.feeds.filter(f => !f.archived && !(f.price > 0)).length;
  box.innerHTML = `${noPrice ? `<div class="lv-alert warn"><b>!</b><div>${noPrice} ${T("yemin fiyatı girilmemiş. Rasyon maliyeti için güncel ₺/kg fiyatını girin.")}</div></div>` : ""}
    <div class="lv-card"><header><h2>${T("Yem kütüphanesi")}</h2>${canWrite ? `<button type="button" class="button primary" data-new>${T("Yeni yem")}</button>` : ""}</header>
    <p class="lv-muted">${T("Standart değerler yaklaşık tablolardır; yem analiziniz varsa düzenleyin. Değerler kuru madde (KM) bazındadır.")}</p>
    ${table(h, [["Yem", f => `<b>${esc(f.name)}</b><small class="lv-muted">${esc(T(f.source || ""))}</small>`], ["Tür", f => esc(T(KIND[f.kind] || f.kind))], ["KM %", f => fmt(f.dm)], ["NEL", f => fmt(f.nel, 2)], ["HP %", f => fmt(f.cp)], ["NDF %", f => fmt(f.ndf)], ["Ca %", f => fmt(f.ca, 2)], ["P %", f => fmt(f.p, 2)], ["En çok kg", f => fmt(f.maxKg)],
      ["Fiyat ₺/kg", f => f.price > 0 ? money(f.price) : h.chip(T("Girilmedi"), "warn")], ["", f => (f.archived ? h.chip(T("Arşiv"), "danger") : "") + (canWrite ? `<button type="button" class="button" data-edit="${esc(f.id)}">${T("Düzenle")}</button>` : "")]], d.feeds)}</div>`;
  const form = (f = {}) => ask(f.id ? T("Yemi düzenle") : T("Yeni yem"), [
    ["name", "Yem adı", "text", {value: f.name || "", required: true, wide: true}], ["kind", "Tür", "select", {items: Object.entries(KIND).map(([k, l]) => [k, T(l)]), value: f.kind || "kesif"}],
    ["price", "Fiyat (₺ / kg yaş)", "number", {value: f.price || "", step: "0.01", min: 0}], ["dm", "Kuru madde %", "number", {value: f.dm ?? "", step: "0.1", required: true}], ["nel", "NEL (Mcal/kg KM)", "number", {value: f.nel ?? "", step: "0.01"}],
    ["cp", "Ham protein % KM", "number", {value: f.cp ?? "", step: "0.1"}], ["ndf", "NDF % KM", "number", {value: f.ndf ?? "", step: "0.1"}], ["ca", "Kalsiyum % KM", "number", {value: f.ca ?? "", step: "0.01"}], ["p", "Fosfor % KM", "number", {value: f.p ?? "", step: "0.01"}],
    ["maxKg", "Baş başına en çok kg", "number", {value: f.maxKg ?? "", step: "0.1"}], ["source", "Kaynak (analiz / tablo)", "text", {value: f.source || ""}], ["forage", "Kaba yem sayılır (lif kaynağı)", "check", {value: f.forage}], ["archived", "Arşivle (listelerde görünmez)", "check", {value: f.archived}]],
    v => post({op: "ext.feed.feed.save", id: f.id || "", ...v}));
  box.querySelector("[data-new]")?.addEventListener("click", () => form());
  box.querySelectorAll("[data-edit]").forEach(b => b.onclick = () => form(d.feeds.find(f => f.id === b.dataset.edit)));
}

/* ================= YEM DEPOSU ================= */
async function depo(h) {
  const {T, esc, box, get, post, ask, toast, farm, canWrite, opKey} = h;
  const d = await get({view: "ext.feed.stock", farm});
  const lib = (await get({view: "ext.feed.library"})).feeds.filter(f => !f.archived);
  const LV = {eksik: ["Eksi bakiye", "danger"], kritik: ["7 günden az", "danger"], az: ["14 günden az", "warn"], iyi: ["Yeterli", "ok"]};
  const MK = {alim: "Alım", tuketim: "Tüketim", zayi: "Zayi", sayim: "Sayım farkı"};
  box.innerHTML = `<div class="hz-tiles">${tile(T("Depo değeri"), `<b>${money(d.value)}</b>`)}${tile(T("Günlük yem maliyeti"), `<b>${money(d.dailyFeedCost)}</b>`, "", T("etkin rasyonlardan"))}${tile(T("Baş başına günlük"), `<b>${money(d.costPerHead)}</b>`)}${tile(T("Kritik yem"), N(d.stock.filter(s => ["eksik", "kritik"].includes(s.level)).length), d.stock.some(s => ["eksik", "kritik"].includes(s.level)) ? "danger" : "ok")}</div>
    ${canWrite ? `<div class="lv-actions main"><button type="button" class="button primary" data-mv="alim">${T("Yem alımı")}</button><button type="button" class="button" data-mv="tuketim">${T("Tüketim")}</button><button type="button" class="button" data-mv="zayi">${T("Zayi")}</button><button type="button" class="button" data-mv="sayim">${T("Depo sayımı")}</button><button type="button" class="button" data-deduct>${T("Dünün otomatik düşümünü yaz")}</button></div>` : ""}
    <div class="lv-card"><header><h2>${T("Stok durumu")}</h2></header>${table(h, [["Yem", s => `<b>${esc(s.name)}</b>`], ["Bakiye kg", s => fmt(s.balance, 0)], ["Günlük kullanım", s => fmt(s.daily, 1) + " kg"], ["Kaç gün yeter", s => s.daysLeft == null ? "—" : `<b>${s.daysLeft}</b>`], ["Birim fiyat", s => money(s.unitPrice)], ["Son alım", s => esc(h.fmtD(s.lastBuy))], ["Durum", s => h.chip(T(LV[s.level][0]), LV[s.level][1])]], d.stock, "Depoda hareket yok. İlk yem alımını girin.")}</div>
    <div class="lv-card"><header><h2>${T("Etkin rasyonlar")}</h2></header>${table(h, [["Rasyon", r => esc(r.name)], ["Grup", r => esc(r.grp || T("Tüm hayvanlar"))], ["Baş", r => r.headNow], ["Maliyet / baş", r => money(r.cost_head)], ["Depodan düş", r => r.deduct == 1 ? T("Evet") : T("Hayır")]], d.rations, "Etkin rasyon yok.")}</div>
    <div class="lv-card"><header><h2>${T("Son hareketler")}</h2></header>${table(h, [["Tarih", m => esc(h.fmtD(m.day))], ["Yem", m => esc(m.name)], ["Hareket", m => esc(T(MK[m.kind] || m.kind))], ["kg", m => fmt(m.kg, 1)], ["Tutar", m => +m.amount ? money(m.amount) : "—"], ["Not", m => esc([m.supplier, m.note].filter(Boolean).join(" · "))], ["Kaydeden", m => esc(m.author)],
      ["", m => m.voided == 1 ? h.chip(T("İptal"), "danger") : canWrite && !m.ration_id ? `<button type="button" class="button" data-void="${esc(m.id)}">${T("İptal et")}</button>` : ""]], d.moves)}</div>`;
  const feedItems = [["", "—"], ...lib.map(f => [f.id, f.name])];
  box.querySelectorAll("[data-mv]").forEach(b => b.onclick = () => {
    const k = b.dataset.mv;
    ask(T(k === "sayim" ? "Depo sayımı (fiili miktar)" : MK[k]), [["feed", "Yem", "select", {items: feedItems, required: true, wide: true}], ["day", "Tarih", "date", {value: h.today(), max: h.today(), required: true}],
      ["kg", k === "sayim" ? "Depoda sayılan miktar (kg)" : "Miktar (kg)", "number", {step: "0.1", min: 0, required: true}], ...(k === "alim" ? [["amount", "Toplam tutar (₺)", "number", {step: "0.01", min: 0, hint: T("Alım çiftlik hesabına gider olarak otomatik yazılır.")}], ["supplier", "Tedarikçi", "text"]] : []), ["note", "Not", "text", {wide: true}]],
      v => post({op: "ext.feed.stock.move", farm, kind: k, opKey: opKey(), ...v, kg: num(v.kg), amount: num(v.amount)}));
  });
  box.querySelector("[data-deduct]")?.addEventListener("click", async e => {
    e.target.disabled = true;
    const y = new Date(Date.now() - 864e5), day = `${y.getFullYear()}-${String(y.getMonth() + 1).padStart(2, "0")}-${String(y.getDate()).padStart(2, "0")}`;
    try { const r = await post({op: "ext.feed.stock.deduct", farm, day}); toast(r.added ? T("{0} düşüm satırı yazıldı.").replace("{0}", r.added) : T("Yazılacak yeni düşüm yok (zaten yazılmış ya da depodan düşen etkin rasyon yok).")); h.again(); }
    catch (x) { toast(x.message, true); e.target.disabled = false; }
  });
  box.querySelectorAll("[data-void]").forEach(b => b.onclick = async () => { b.disabled = true; try { await post({op: "ext.feed.stock.void", id: b.dataset.void}); toast(T("İptal edildi.")); h.again(); } catch (x) { toast(x.message, true); b.disabled = false; } });
}

/* ================= ÇİFTLİK HESABI ================= */
async function hesap(h) {
  const {T, esc, box, get, post, ask, toast, farm, canWrite, opKey} = h;
  const from = ss("vz-cf-lf"), to = ss("vz-cf-lt");
  const d = await get({view: "ext.feed.ledger", farm, from, to});
  const k = d.kpi;
  box.innerHTML = `<div class="lv-alert"><b>i</b><div>${esc(T(d.separate))}</div></div>
    <div class="lv-toolbar"><label class="lv-f"><span>${T("Başlangıç")}</span><input type="date" data-f value="${esc(d.from)}"></label><label class="lv-f"><span>${T("Bitiş")}</span><input type="date" data-t value="${esc(d.to)}"></label>
      ${canWrite ? `<button type="button" class="button primary" data-add="gelir">${T("Gelir ekle")}</button><button type="button" class="button" data-add="gider">${T("Gider ekle")}</button><button type="button" class="button" data-milk>${T("Tank sütünden gelir yaz")}</button>` : ""}<button type="button" class="button" data-csv>${T("CSV indir")}</button></div>
    <div class="hz-tiles">${tile(T("Gelir"), `<b>${money(d.income)}</b>`, "ok")}${tile(T("Gider"), `<b>${money(d.expense)}</b>`, "warn")}${tile(T("Net"), `<b>${money(d.net)}</b>`, d.net >= 0 ? "ok" : "danger")}${tile(T("Litre başına maliyet"), `<b>${money(k.costPerLiter)}</b>`, "", fmt(k.liters, 0) + " L")}
      ${tile(T("Yem payı"), k.feedShare == null ? "—" : `<b>%${fmt(k.feedShare, 1)}</b>`)}${tile(T("Baş / gün maliyet"), `<b>${money(k.costPerHeadDay)}</b>`, "", k.head + " " + T("baş"))}${tile(T("Yem sonrası süt geliri (IOFC)"), `<b>${money(k.iofc)}</b>`, k.iofc != null && k.iofc < 0 ? "danger" : "", T("baş / gün"))}</div>
    <div class="lv-cols"><div class="lv-card"><header><h2>${T("Aylık gelir – gider")}</h2></header>${d.months.length ? colChart(h, d.months.map(m => ({label: m.month.slice(5) + "/" + m.month.slice(2, 4), title: `${m.month}: +${fmt(m.gelir, 0)} / −${fmt(m.gider, 0)}`, vals: [{cls: "inc", v: m.gelir}, {cls: "exp", v: m.gider}]}))) + `<p class="cf-legend"><span><i class="inc"></i>${T("Gelir")}</span><span><i class="exp"></i>${T("Gider")}</span></p>` : h.empty("Kayıt yok.")}</div>
      <div class="lv-card"><header><h2>${T("Kalemler")}</h2></header>${d.cats.length ? bars(d.cats.map(c => ({label: esc(T(c.label)), value: c.amount, text: money(c.amount), cls: c.kind === "gelir" ? "ok" : "warn"}))) : h.empty("Kayıt yok.")}</div></div>
    <div class="lv-card"><header><h2>${T("Hareketler")}</h2></header>${table(h, [["Tarih", r => esc(h.fmtD(r.day))], ["Tür", r => h.chip(T(r.kind === "gelir" ? "Gelir" : "Gider"), r.kind === "gelir" ? "ok" : "warn")], ["Kalem", r => esc(T((r.kind === "gelir" ? d.income_cats : d.expense_cats)[r.cat] || r.cat))], ["Tutar", r => `<b>${money(r.amount)}</b>`], ["Miktar", r => r.qty != null ? fmt(r.qty) + " " + esc(r.unit || "") : ""], ["Not", r => esc(r.note)], ["Kaydeden", r => esc(r.author)],
      ["", r => r.voided == 1 ? h.chip(T("İptal"), "danger") : canWrite && !r.ref ? `<button type="button" class="button" data-void="${esc(r.id)}">${T("İptal et")}</button>` : r.ref ? `<small class="lv-muted">${T("Otomatik")}</small>` : ""]], d.rows)}</div>`;
  const q = s => box.querySelector(s);
  const range = () => { ss("vz-cf-lf", q("[data-f]").value); ss("vz-cf-lt", q("[data-t]").value); h.again(); };
  q("[data-f]").onchange = range; q("[data-t]").onchange = range;
  box.querySelectorAll("[data-add]").forEach(b => b.onclick = () => {
    const kind = b.dataset.add, cats = kind === "gelir" ? d.income_cats : d.expense_cats;
    ask(T(kind === "gelir" ? "Gelir ekle" : "Gider ekle"), [["cat", "Kalem", "select", {items: Object.entries(cats).map(([c, l]) => [c, T(l)])}], ["amount", "Tutar (₺)", "number", {step: "0.01", min: 0, required: true}], ["day", "Tarih", "date", {value: h.today(), required: true}],
      ["qty", "Miktar (isteğe bağlı)", "number", {step: "0.01", min: 0}], ["unit", "Birim", "text", {placeholder: "kg, litre, baş"}], ["note", "Not", "text", {wide: true}]],
      v => post({op: "ext.feed.ledger.save", farm, kind, opKey: opKey(), ...v, amount: num(v.amount), qty: num(v.qty)}));
  });
  q("[data-milk]")?.addEventListener("click", () => {
    const m = new Date(); m.setDate(0);
    ask(T("Tank sütünden gelir yaz"), [["month", "Ay", "month", {value: `${m.getFullYear()}-${String(m.getMonth() + 1).padStart(2, "0")}`, required: true}], ["price", "Süt litre fiyatı (₺)", "number", {step: "0.01", min: 0, required: true}]],
      async v => { const r = await post({op: "ext.feed.ledger.milk", farm, month: v.month, price: num(v.price)}); toast(`${fmt(r.liters, 0)} L · ${money(r.amount)}`); return false; });
  });
  box.querySelectorAll("[data-void]").forEach(b => b.onclick = async () => { b.disabled = true; try { await post({op: "ext.feed.ledger.void", id: b.dataset.void}); toast(T("İptal edildi.")); h.again(); } catch (x) { toast(x.message, true); b.disabled = false; } });
  q("[data-csv]").onclick = () => csv(`ciftlik-hesap-${d.from}-${d.to}.csv`, [T("Tarih"), T("Tür"), T("Kalem"), T("Tutar"), T("Miktar"), T("Birim"), T("Not"), T("Durum")],
    d.rows.map(r => [r.day, r.kind, (r.kind === "gelir" ? d.income_cats : d.expense_cats)[r.cat] || r.cat, r.amount, r.qty ?? "", r.unit, r.note, r.voided == 1 ? T("İptal") : ""]));
}

/* ================= ZİYARET FİŞİ → CARİ ================= */
async function fis(h) {
  const {T, esc, box, get, post, toast, canWrite} = h;
  const vsel = ss("vz-cf-visit");
  if (vsel) return billView(h, vsel);
  const back = new Date(Date.now() - 60 * 864e5), from = `${back.getFullYear()}-${String(back.getMonth() + 1).padStart(2, "0")}-${String(back.getDate()).padStart(2, "0")}`;
  const vs = (await get({view: "visits", from, to: h.today()})).visits.filter(v => v.day <= h.today()).reverse();
  box.innerHTML = `<div class="lv-card"><header><h2>${T("Son 60 günün saha ziyaretleri")}</h2></header><p class="lv-muted">${T("Ziyareti seçin: o gün işletmede kaydedilen uygulamalar ve ziyaret ücreti fişe önerilir. Fiş, müşterinin carisine açık satış olarak yazılır; aynı ziyarete ikinci fiş kesilmez.")}</p>
    ${table(h, [["Tarih", v => esc(h.fmtD(v.day)) + " " + esc((v.tm || "").slice(0, 5))], ["İşletme", v => `<b>${esc(v.farm)}</b>`], ["Amaç", v => esc(v.purpose || "")], ["Durum", v => esc(T({planli: "Planlı", yolda: "Yolda", tamam: "Tamamlandı", iptal: "İptal"}[v.status] || v.status || ""))], ["", v => `<button type="button" class="button" data-v="${esc(v.id)}">${T("Fiş hazırla")}</button>`]], vs, "Bu dönemde saha ziyareti yok.")}</div>`;
  box.querySelectorAll("[data-v]").forEach(b => b.onclick = () => { ss("vz-cf-visit", b.dataset.v); h.again(); });
}
async function billView(h, visit) {
  const {T, esc, box, get, post, toast, canWrite} = h;
  let d;
  try { d = await get({view: "ext.feed.bill", visit}); } catch (x) { ss("vz-cf-visit", ""); throw x; }
  let client = d.client;
  const row = l => `<tr><td><input data-n value="${esc(l.name)}" maxlength="200"></td><td><input type="number" min="0" step="0.01" data-q value="${esc(l.quantity)}"></td><td><input type="number" min="0" step="0.01" data-p value="${esc(l.price)}" placeholder="₺"></td>
    <td><select data-vat>${["0", "1", "10", "20"].map(v => `<option ${String(l.vat) === v ? "selected" : ""}>${v}</option>`).join("")}</select></td><td data-t>—</td><td><button type="button" class="lv-x" data-del aria-label="${T("Sil")}">×</button></td></tr>`;
  box.innerHTML = `<div class="lv-toolbar"><button type="button" class="button" data-back>← ${T("Ziyaretler")}</button></div>
    <div class="lv-card"><header><h2>${T("Ziyaret fişi")} · ${esc(d.farm.name)}</h2><span class="lv-muted">${esc(h.fmtD(d.visit.day))}</span></header>
    ${d.billed ? `<div class="lv-alert"><b>✓</b><div>${T("Bu ziyaretin fişi carisine yazılmış")}: <b>${money(d.billed.amount)}</b> · ${esc(d.billed.author)} · ${esc(h.fmtDT(d.billed.created_at))}</div></div>` : `
    <p class="lv-muted">${esc(T(d.hint))}</p>
    <div class="lv-grid"><div class="lv-f wide"><span>${T("Müşteri (cari)")}</span><div class="cf-client" data-client>${client ? `<b>${esc(client.name)}</b> <small>${esc(client.phone)}</small>` : `<em class="lv-muted">${T("Seçilmedi")}</em>`}</div>
      <input type="search" data-cq placeholder="${T("Müşteri adı veya telefon ile arayın")}"><div class="cf-hits" data-chits></div>
      <label class="lv-check"><input type="checkbox" data-remember ${d.client ? "" : "checked"}><span>${T("Bu müşteriyi işletmenin carisi olarak hatırla")}</span></label></div></div>
    <div class="lv-table-wrap"><table class="lv-table cf-items"><thead><tr><th>${T("Kalem")}</th><th>${T("Miktar")}</th><th>${T("Birim fiyat")}</th><th>${T("KDV %")}</th><th>${T("Tutar")}</th><th></th></tr></thead><tbody data-lines>${d.lines.map(row).join("")}</tbody></table></div>
    <div class="lv-actions"><button type="button" class="button" data-add>${T("Satır ekle")}</button><b data-total></b></div>
    <div class="lv-actions">${canWrite ? `<button type="button" class="button primary" data-create>${T("Fişi müşterinin carisine yaz")}</button>` : ""}</div><p class="lv-bad" data-err hidden></p>`}</div>`;
  const q = s => box.querySelector(s);
  q("[data-back]").onclick = () => { ss("vz-cf-visit", ""); h.again(); };
  if (d.billed) return;
  const tb = q("[data-lines]");
  const calc = () => { let tot = 0; tb.querySelectorAll("tr").forEach(tr => { const v = (num(tr.querySelector("[data-q]").value) || 0) * (num(tr.querySelector("[data-p]").value) || 0); tot += v; tr.querySelector("[data-t]").textContent = money(v); }); q("[data-total]").textContent = T("Toplam") + ": " + money(tot); };
  tb.oninput = calc; tb.onchange = calc; calc();
  tb.onclick = e => { if (e.target.closest("[data-del]")) { e.target.closest("tr").remove(); calc(); } };
  q("[data-add]").onclick = () => { tb.insertAdjacentHTML("beforeend", row({name: "", quantity: 1, price: "", vat: "20"})); calc(); };
  let timer = 0;
  q("[data-cq]").oninput = e => { clearTimeout(timer); timer = setTimeout(async () => {
    const s = e.target.value.trim(); if (s.length < 2) { q("[data-chits]").innerHTML = ""; return; }
    try { const r = await get({view: "ext.feed.clients", q: s}); q("[data-chits]").innerHTML = r.clients.map(c => `<button type="button" data-c="${esc(c.id)}"><b>${esc(c.name)}</b><span>${esc(c.phone)}</span></button>`).join("") || `<p class="lv-muted">${T("Müşteri bulunamadı.")}</p>`;
      q("[data-chits]").querySelectorAll("[data-c]").forEach(b => b.onclick = () => { client = r.clients.find(c => c.id === b.dataset.c); q("[data-client]").innerHTML = `<b>${esc(client.name)}</b> <small>${esc(client.phone)}</small>`; q("[data-chits]").innerHTML = ""; e.target.value = ""; });
    } catch (x) { toast(x.message, true); }
  }, 220); };
  q("[data-create]")?.addEventListener("click", async ev => {
    const err = q("[data-err]"); err.hidden = true;
    if (!client) { err.textContent = T("Müşteri seçin."); err.hidden = false; return; }
    const lines = [...tb.querySelectorAll("tr")].map(tr => ({name: tr.querySelector("[data-n]").value.trim(), quantity: num(tr.querySelector("[data-q]").value) || 0, price: tr.querySelector("[data-p]").value.trim() || "0", vat: tr.querySelector("[data-vat]").value})).filter(l => l.name && l.quantity > 0);
    if (!lines.length) { err.textContent = T("En az bir satır girin."); err.hidden = false; return; }
    ev.target.disabled = true;
    try {
      if (q("[data-remember]").checked) await post({op: "ext.feed.farm.client", farm: d.farm.id, client: client.id});
      const r = await post({op: "ext.feed.bill.create", visit, client: client.id, lines});
      toast(T("Fiş carisine yazıldı") + ": " + money(r.amount)); h.again();
    } catch (x) { err.textContent = x.message; err.hidden = false; ev.target.disabled = false; }
  });
}

/* ================= GRAFİKLER ================= */
async function grafik(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "ext.feed.charts", farm});
  const lc = ["l1", "l2", "l3"];
  const growth = {};
  for (const g of d.growth) if (g.age >= 0) (growth[g.sex === "E" ? "E" : "D"] ??= []).push([+g.age, +g.kg]);
  box.innerHTML = `<div class="lv-cols"><div class="lv-card"><header><h2>${T("Sürü laktasyon eğrisi")}</h2></header>${lineChart(h, d.curves.map((c, i) => ({label: T("Laktasyon") + " " + c.lactation, cls: lc[i], points: c.points.map(p => [p[0], p[1]])})), {xLabel: T("Doğumdan sonraki gün"), yLabel: T("L/gün")})}</div>
      <div class="lv-card"><header><h2>${T("Büyüme ve hedef")}</h2></header>${lineChart(h, [{label: T("Hedef"), cls: "tgt", points: d.target}, ...(growth.D ? [{label: T("Dişi"), cls: "l1", points: growth.D, dots: true}] : []), ...(growth.E ? [{label: T("Erkek"), cls: "l2", points: growth.E, dots: true}] : [])], {xLabel: T("Yaş (gün)"), yLabel: "kg"})}</div></div>
    <div class="lv-cols"><div class="lv-card"><header><h2>${T("Beklenen doğumlar (12 ay)")}</h2></header>${colChart(h, d.calvingMonths.map(m => ({label: m.month.slice(5) + "/" + m.month.slice(2, 4), title: `${m.month}: ${m.n}`, vals: [{cls: "inc", v: m.n}]})), "Önümüzdeki 12 ayda beklenen doğum yok.")}</div>
      <div class="lv-card"><header><h2>${T("Üreme durumu")}</h2></header>${d.pregStates.length ? bars(d.pregStates.map(s => ({label: esc(T(s.label)), value: s.n}))) : h.empty("Üreme kaydı yok.")}</div></div>
    <div class="lv-card"><header><h2>${T("305 gün süt tahmini")}</h2></header><p class="lv-muted">${T("Wood eğrisiyle tahmin; en az 3 süt kaydı gerekir. 'Eğri' yoksa son kayıtlardan doğrusal tahmin yapılmıştır.")}</p>
      ${table(h, [["Hayvan", r => `<a href="#buyukbas/hayvan/${esc(r.id)}">${esc(r.tag)}</a>`], ["Laktasyon", r => r.lactation], ["Gün", r => r.dim], ["305 gün tahmini (L)", r => `<b>${fmt(r.est305, 0)}</b>`], ["Yöntem", r => r.fit ? T("Eğri") : T("Doğrusal")]], d.est305.slice(0, 60), "Süt kaydı yok.")}</div>`;
}

/* ================= HAYVAN DOSYASI: FOTOĞRAF ================= */
function resizeImage(file, max = 1280, q = .82) {
  return new Promise((res, rej) => {
    const img = new Image(), u = URL.createObjectURL(file);
    img.onload = () => { const k = Math.min(1, max / Math.max(img.width, img.height)), c = document.createElement("canvas"); c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
      c.getContext("2d").drawImage(img, 0, 0, c.width, c.height); URL.revokeObjectURL(u); res(c.toDataURL("image/jpeg", q)); };
    img.onerror = () => { URL.revokeObjectURL(u); rej(new Error("Fotoğraf okunamadı.")); };
    img.src = u;
  });
}
async function foto(h) {
  const {T, esc, box, get, post, toast, canWrite} = h;
  box.innerHTML = `<div data-cf-out></div>`;
  const out = box.querySelector("[data-cf-out]");
  await animalPicker(h, async id => {
    out.innerHTML = `<div class="hz-skel"><i></i><i></i></div>`;
    try {
      const a = (await get({view: "animal", id})).animal;
      const ph = (await get({view: "ext.farm.photos", animal: id})).photos;
      out.innerHTML = `<div class="lv-card"><header><h2>${esc(a.tag || a.name)} · ${T("Fotoğraflar")} (${ph.length}/3)</h2>${canWrite && ph.length < 3 ? `<label class="button primary">${T("Fotoğraf ekle")}<input type="file" accept="image/*" capture="environment" hidden data-add></label>` : ""}</header>
        <p class="lv-muted">${T("Fotoğraflar küçültülür, konum ve cihaz bilgileri silinir. Hayvan başına en çok 3 fotoğraf.")}</p>
        <div class="cf-photos">${ph.map(p => `<figure data-ph="${esc(p.id)}"><div class="cf-ph-img"><span class="lv-muted">${T("Yükleniyor…")}</span></div><figcaption>${esc(p.author)} · ${esc(h.fmtDT(p.created_at))}${canWrite ? ` <button type="button" class="lv-link" data-del="${esc(p.id)}">${T("Sil")}</button>` : ""}</figcaption></figure>`).join("") || h.empty("Fotoğraf yok.")}</div></div>`;
      for (const p of ph) get({view: "ext.farm.photo", id: p.id}).then(r => { const f = out.querySelector(`[data-ph="${p.id}"] .cf-ph-img`); if (f) f.innerHTML = `<img src="${r.image}" alt="${esc(a.tag || "")}" loading="lazy">`; }).catch(() => {});
      out.querySelector("[data-add]")?.addEventListener("change", async e => {
        const f = e.target.files[0]; if (!f) return;
        try { const img = await resizeImage(f); await post({op: "ext.farm.photo.add", animal: id, image: img}); toast(T("Kaydedildi.")); h.again(); } catch (x) { toast(x.message, true); }
      });
      out.querySelectorAll("[data-del]").forEach(b => b.onclick = async () => { b.disabled = true; try { await post({op: "ext.farm.photo.del", id: b.dataset.del}); toast(T("Silindi.")); h.again(); } catch (x) { toast(x.message, true); b.disabled = false; } });
    } catch (x) { ss(AKEY, ""); out.innerHTML = `<p class="lv-bad">${esc(x.message)}</p>`; }
  });
}

/* ================= SOY AĞACI VE VERİM ================= */
async function soy(h) {
  const {T, esc, box, get} = h;
  box.innerHTML = `<div data-cf-out></div>`;
  const out = box.querySelector("[data-cf-out]");
  await animalPicker(h, async id => {
    out.innerHTML = `<div class="hz-skel"><i></i><i></i></div>`;
    try {
      const [pg, cv, sn] = await Promise.all([get({view: "ext.rec.pedigree", animal: id}), get({view: "ext.feed.curve", animal: id}), get({view: "ext.rec.sensor", animal: id}).catch(() => ({series: {}, metrics: {}}))]);
      const node = (n, cls = "") => n ? `<div class="cf-node ${cls}">${n.id ? `<a href="#buyukbas/hayvan/${esc(n.id)}"><b>${esc(n.tag || n.name || "—")}</b></a>` : `<b>${esc(n.tag || n.name || "—")}</b>`}<small>${esc(T(n.label || ""))}${n.breed ? " · " + esc(n.breed) : ""}${n.birth ? " · " + esc(h.fmtD(n.birth)) : ""}</small></div>` : `<div class="cf-node none"><small>${T("Bilinmiyor")}</small></div>`;
      const t = pg.tree;
      const gen = (n, d) => d === 0 ? node(n) : `<div class="cf-gen">${gen(n?.sire, d - 1)}${gen(n?.dam, d - 1)}</div>`;
      out.innerHTML = `<div class="lv-card"><header><h2>${T("3 kuşak soy ağacı")}</h2>${pg.inbreeding ? h.chip(T("Akrabalık katsayısı") + " %" + fmt(pg.inbreeding, 2), pg.inbreeding >= 6.25 ? "danger" : "warn") : ""}</header>
          ${pg.note ? `<div class="lv-alert warn"><b>!</b><div>${esc(T(pg.note))}</div></div>` : ""}
          <div class="cf-tree"><div class="cf-col0">${node(t, "me")}</div><div class="cf-col1">${node(t.sire, "s")}${node(t.dam, "d")}</div><div class="cf-col2">${[t.sire?.sire, t.sire?.dam, t.dam?.sire, t.dam?.dam].map(n => node(n)).join("")}</div>
            <div class="cf-col3">${[t.sire?.sire?.sire, t.sire?.sire?.dam, t.sire?.dam?.sire, t.sire?.dam?.dam, t.dam?.sire?.sire, t.dam?.sire?.dam, t.dam?.dam?.sire, t.dam?.dam?.dam].map(n => node(n)).join("")}</div></div>
          ${pg.common.length ? `<p>${T("Ortak atalar")}: ${pg.common.map(c => `<b>${esc(c.label)}</b> (${c.sireGen}/${c.damGen})`).join(", ")}</p>` : ""}</div>
        <div class="lv-cols"><div class="lv-card"><header><h2>${T("Yavruları")} (${pg.offspring.length})</h2></header>${table(h, [["Hayvan", r => `<a href="#buyukbas/hayvan/${esc(r.id)}">${esc(r.tag || r.name)}</a>`], ["Cinsiyet", r => r.sex === "E" ? T("Erkek") : T("Dişi")], ["Doğum", r => esc(h.fmtD(r.birth))], ["Durum", r => esc(T(r.status))]], pg.offspring)}</div>
          <div class="lv-card"><header><h2>${T("Kardeşleri (aynı anne)")}</h2></header>${table(h, [["Hayvan", r => `<a href="#buyukbas/hayvan/${esc(r.id)}">${esc(r.tag || r.name)}</a>`], ["Cinsiyet", r => r.sex === "E" ? T("Erkek") : T("Dişi")], ["Doğum", r => esc(h.fmtD(r.birth))]], pg.siblings)}</div></div>
        <div class="lv-cols"><div class="lv-card"><header><h2>${T("Laktasyon eğrileri")}</h2></header>${lineChart(h, cv.lactations.map((l, i) => ({label: `${T("Laktasyon")} ${l.lactation} · ${h.fmtD(l.calving)}${l.est305 ? " · 305: " + fmt(l.est305, 0) + " L" : ""}`, cls: ["l1", "l2", "l3", "l4"][i], points: l.points})), {xLabel: T("Doğumdan sonraki gün"), yLabel: T("L/gün")})}</div>
          <div class="lv-card"><header><h2>${T("Ağırlık")}</h2></header>${lineChart(h, cv.birth ? [{label: T("Tartım"), cls: "l1", points: cv.weights.map(w => [Math.max(0, (new Date(w.d) - new Date(cv.birth)) / 864e5), +w.kg])}] : [], {xLabel: T("Yaş (gün)"), yLabel: "kg"})}</div></div>
        ${Object.keys(sn.series).length ? `<div class="lv-card"><header><h2>${T("Sensör ölçümleri (90 gün)")}</h2></header><div class="lv-cols">${Object.entries(sn.series).map(([m, pts]) => `<div><h3>${esc(T(sn.metrics[m] || m))}</h3>${lineChart(h, [{label: T(sn.metrics[m] || m), cls: "l2", points: pts.map(p => [Math.round((new Date(p[0]) - new Date(pts[0][0])) / 864e5), p[1]])}], {xLabel: T("Gün"), height: 160})}</div>`).join("")}</div></div>` : ""}`;
    } catch (x) { ss(AKEY, ""); out.innerHTML = `<p class="lv-bad">${esc(x.message)}</p>`; }
  });
}

/* ================= SATIŞ BELGESİ ================= */
async function belge(h) {
  const {T, esc, box, get, post, ask, toast, canWrite} = h;
  box.innerHTML = `<div data-cf-out></div>`;
  const out = box.querySelector("[data-cf-out]");
  const print = (s, code) => {
    const url = location.origin + "/belge-dogrula#k=" + code;
    out.insertAdjacentHTML("beforeend", `<article class="lv-card cf-cert" data-cert><header><div><h2>${T("Damızlık / satış sağlık belgesi")}</h2><p>${esc(s.clinic.name)} · ${esc(s.clinic.city || "")} · ${esc(s.clinic.phone || "")}</p></div><div class="cf-qr" data-qr></div></header>
      <div class="hz-mini"><span>${T("Küpe")} <b>${esc(s.animal.tag || "—")}</b></span><span>RFID <b>${esc(s.animal.rfid || "—")}</b></span><span>${T("Tür / ırk")} <b>${esc(T(s.animal.species))} ${esc(s.animal.breed || "")}</b></span><span>${T("Cinsiyet")} <b>${esc(T(s.animal.sex))}</b></span><span>${T("Doğum")} <b>${esc(h.fmtD(s.animal.birth))}</b></span>
        <span>${T("Anne")} <b>${esc(s.animal.dam || "—")}</b></span><span>${T("Baba")} <b>${esc(s.animal.sire || "—")}</b></span><span>${T("İşletme")} <b>${esc(s.farm.name)} ${esc(s.farm.regNo || "")}</b></span>${s.weight ? `<span>${T("Ağırlık")} <b>${fmt(s.weight.kg)} kg</b> (${esc(h.fmtD(s.weight.at))})</span>` : ""}${s.repro ? `<span>${T("Üreme")} <b>${esc(T(s.repro.label))}</b>${s.repro.expected ? " · " + T("beklenen doğum") + " " + esc(h.fmtD(s.repro.expected)) : ""}</span>` : ""}</div>
      <h3>${T("Aşılar (son 12 ay)")}</h3>${s.vaccines.length ? `<ul>${s.vaccines.map(v => `<li>${esc(h.fmtD(v.at))} — ${esc(v.name)}</li>`).join("")}</ul>` : `<p>${T("Kayıt yok.")}</p>`}
      <h3>${T("Son 60 gün tedaviler")}</h3>${s.treatments.length ? `<ul>${s.treatments.map(v => `<li>${esc(h.fmtD(v.at))} — ${esc(v.name)}</li>`).join("")}</ul>` : `<p>${T("Kayıt yok.")}</p>`}
      ${s.labs.length ? `<h3>${T("Laboratuvar (12 ay)")}</h3><ul>${s.labs.map(l => `<li>${esc(h.fmtD(l.taken))} — ${esc(l.test)}: ${esc(l.result || T(l.status))}</li>`).join("")}</ul>` : ""}
      <p><b>${T("Arınma")}:</b> ${s.withdrawal.milk || s.withdrawal.meat ? [s.withdrawal.milk ? T("Süt") + " " + esc(h.fmtDT(s.withdrawal.milk)) : "", s.withdrawal.meat ? T("Et") + " " + esc(h.fmtDT(s.withdrawal.meat)) : ""].filter(Boolean).join(" · ") : T("Arınma süresinde değil")}</p>
      ${s.statement ? `<p class="hz-pre">${esc(s.statement)}</p>` : ""}${s.buyer ? `<p>${T("Alıcı")}: <b>${esc(s.buyer)}</b></p>` : ""}
      <p class="lv-muted">${T("Doğrulama kodu")}: <b>${esc(code)}</b> · ${T("Geçerlilik")}: ${esc(h.fmtD(s.validUntil))} · ${esc(url)}</p>
      <footer><span>${T("Veteriner hekim")}: ${esc(s.vet || "")}</span><span>${T("İmza / kaşe")}</span></footer></article>`);
    import("./qr.js?v=1").then(m => { const qd = out.querySelector("[data-cert] [data-qr]"); if (qd) qd.innerHTML = m.qrSvg(url, {size: 120, margin: 2, label: T("Belge doğrulama")}); }).catch(() => {});
  };
  await animalPicker(h, async id => {
    out.innerHTML = `<div class="hz-skel"><i></i><i></i></div>`;
    try {
      const d = await get({view: "ext.rec.cert", animal: id}), s = d.snapshot;
      out.innerHTML = `<div class="lv-card"><header><h2>${esc(s.animal.tag || s.animal.name)} · ${T("Satış belgesi")}</h2>${canWrite ? `<button type="button" class="button primary" data-issue>${T("Belge düzenle")}</button>` : ""}</header>
        ${d.warnings.map(w => `<div class="lv-alert warn"><b>!</b><div>${esc(T(w))}</div></div>`).join("")}
        <p class="lv-muted">${T("Belge, düzenlendiği andaki kayıtların değişmez bir kopyasıdır. Alıcı QR kodu okutarak belgenin geçerliliğini görür; alıcı adı doğrulama sayfasında gizlenir. Doğrulama kodu yalnız bir kez gösterilir.")}</p>
        ${table(h, [["Kod sonu", c => "…" + esc(c.code_tail)], ["Alıcı", c => esc(c.buyer || "—")], ["Geçerlilik", c => esc(h.fmtD(c.valid_until))], ["Durum", c => c.status === "iptal" ? h.chip(T("İptal"), "danger") + `<small class="lv-muted">${esc(c.revoke_reason || "")}</small>` : c.valid_until < h.today() ? h.chip(T("Süresi doldu"), "warn") : h.chip(T("Geçerli"), "ok")],
          ["Görüntülenme", c => c.views], ["Düzenleyen", c => esc(c.author) + " · " + esc(h.fmtDT(c.created_at))], ["", c => canWrite && c.status !== "iptal" ? `<button type="button" class="button" data-rev="${esc(c.id)}">${T("İptal et")}</button>` : ""]], d.certs, "Bu hayvan için belge yok.")}</div>`;
      out.querySelector("[data-issue]")?.addEventListener("click", () => ask(T("Satış belgesi düzenle"), [["buyer", "Alıcı adı (isteğe bağlı)", "text", {wide: true}], ["days", "Geçerlilik (gün)", "number", {value: 30, min: 1, max: 90}],
        ["statement", "Hekim beyanı", "textarea", {value: T("Muayenemde klinik olarak sağlıklı bulunmuştur."), rows: 3}]], async v => {
          const r = await post({op: "ext.rec.cert.issue", animal: id, buyer: v.buyer, days: num(v.days) || 30, statement: v.statement});
          setTimeout(() => { print(r.snapshot, r.code); out.insertAdjacentHTML("beforeend", `<div class="lv-actions hz-noprint"><button type="button" class="button primary" data-print>${T("Yazdır / PDF")}</button><button type="button" class="button" data-copy>${T("Doğrulama bağlantısını kopyala")}</button></div>`);
            out.querySelector("[data-print]").onclick = () => printBox(out.querySelector("[data-cert]"));
            out.querySelector("[data-copy]").onclick = () => copy(location.origin + r.url, h);
            out.querySelector("[data-cert]").scrollIntoView({behavior: still() ? "auto" : "smooth"}); }, 400);
          return r;
        }, {label: "Belgeyi düzenle"}));
      out.querySelectorAll("[data-rev]").forEach(b => b.onclick = () => ask(T("Belgeyi iptal et"), [["reason", "İptal gerekçesi", "text", {required: true, wide: true}]], v => post({op: "ext.rec.cert.revoke", id: b.dataset.rev, reason: v.reason}), {label: "İptal et"}));
    } catch (x) { ss(AKEY, ""); out.innerHTML = `<p class="lv-bad">${esc(x.message)}</p>`; }
  });
}

/* ================= RESMÎ BİLDİRİM LİSTESİ ================= */
async function resmi(h) {
  const {T, esc, box, get, post, ask, toast, fl, canWrite, ctx} = h;
  const f = ss("vz-cf-of");
  const d = await get({view: "ext.rec.official", farm: fl.some(x => x.id === f) ? f : ""});
  const tab = ss("vz-cf-ot") === "done" ? "done" : "pending";
  const rows = tab === "done" ? d.done : d.pending;
  box.innerHTML = `<div class="lv-alert warn"><b>!</b><div>${esc(T(d.note))}</div></div>
    <div class="lv-toolbar"><label class="lv-f"><span>${T("İşletme")}</span><select data-farm><option value="">${T("Tüm işletmeler")}</option>${fl.map(x => `<option value="${esc(x.id)}" ${x.id === f ? "selected" : ""}>${esc(x.name)}</option>`).join("")}</select></label>
      <button type="button" class="button ${tab === "pending" ? "primary" : ""}" data-tab="pending">${T("Bekleyen")} (${d.pending.length})</button><button type="button" class="button ${tab === "done" ? "primary" : ""}" data-tab="done">${T("Bildirilen")} (${d.done.length})</button>
      <button type="button" class="button" data-csv>${T("CSV indir")}</button>${["dealer", "branch"].includes(ctx.role) ? `<button type="button" class="button" data-days>${T("Süreler")}</button>` : ""}</div>
    <div class="hz-tiles">${tile(T("Bekleyen"), N(d.pending.length), d.pending.length ? "warn" : "ok")}${tile(T("Gecikmiş"), N(d.late), d.late ? "danger" : "ok")}${Object.entries(d.byKind).map(([k, n]) => tile(esc(T(d.kinds[k])), N(n))).join("")}</div>
    ${tab === "pending" && canWrite && d.pending.length ? `<div class="lv-actions"><label class="lv-check"><input type="checkbox" data-all><span>${T("Tümünü seç")}</span></label><button type="button" class="button primary" data-mark="bildirildi">${T("Seçilenleri 'bildirildi' işaretle")}</button><button type="button" class="button" data-mark="gerekmez">${T("Bildirim gerekmez")}</button></div>` : ""}
    ${table(h, [...(tab === "pending" && canWrite ? [["", r => `<input type="checkbox" data-ref="${esc(r.ref)}" aria-label="${T("Seç")}">`]] : []), ["Bildirim", r => `<b>${esc(T(r.label))}</b>`], ["Hayvan", r => r.animal ? `<a href="#buyukbas/hayvan/${esc(r.animal)}">${esc(r.tag || r.name || "—")}</a>` : esc(r.tag || "—")], ["İşletme", r => esc(r.farm) + (r.regNo ? `<small class="lv-muted">${esc(r.regNo)}</small>` : "")],
      ["Olay tarihi", r => esc(h.fmtD(r.at))], ...(tab === "pending" ? [["Son gün", r => `${esc(h.fmtD(r.due))} ${r.late ? h.chip(T("Gecikti"), "danger") : r.daysLeft <= 2 ? h.chip(r.daysLeft + " " + T("gün"), "warn") : `<small class="lv-muted">${r.daysLeft} ${T("gün")}</small>`}`]] : [["Durum", r => h.chip(T(r.status === "gerekmez" ? "Gerekmez" : "Bildirildi"), r.status === "gerekmez" ? "" : "ok") + `<small class="lv-muted">${esc(r.receipt || "")} ${esc(r.note || "")}</small>`], ["İşaretleyen", r => esc(r.doneBy) + " · " + esc(h.fmtDT(r.doneAt))], ["", r => canWrite ? `<button type="button" class="button" data-un="${esc(r.ref)}">${T("Geri al")}</button>` : ""]]),
      ["Ayrıntı", r => esc(r.detail)]], rows, tab === "pending" ? "Bekleyen resmî bildirim yok." : "Kayıt yok.")}`;
  const q = s => box.querySelector(s);
  q("[data-farm]").onchange = e => { ss("vz-cf-of", e.target.value); h.again(); };
  box.querySelectorAll("[data-tab]").forEach(b => b.onclick = () => { ss("vz-cf-ot", b.dataset.tab); h.again(); });
  q("[data-all]")?.addEventListener("change", e => box.querySelectorAll("[data-ref]").forEach(c => c.checked = e.target.checked));
  box.querySelectorAll("[data-mark]").forEach(b => b.onclick = () => {
    const refs = [...box.querySelectorAll("[data-ref]:checked")].map(c => c.dataset.ref);
    if (!refs.length) return toast(T("Önce kayıt seçin."), true);
    const st = b.dataset.mark;
    ask(T(st === "gerekmez" ? "Bildirim gerekmez" : "Bildirildi olarak işaretle") + ` (${refs.length})`, [...(st === "bildirildi" ? [["receipt", "Resmî sistemdeki işlem / belge no", "text"]] : []), ["note", st === "gerekmez" ? "Gerekçe" : "Not", "text", {required: st === "gerekmez", wide: true}]],
      async v => { const r = await post({op: "ext.rec.official.mark", refs, status: st, ...v}); toast(r.marked + " " + T("kayıt işaretlendi.")); return false; });
  });
  box.querySelectorAll("[data-un]").forEach(b => b.onclick = async () => { b.disabled = true; try { await post({op: "ext.rec.official.unmark", ref: b.dataset.un}); toast(T("Geri alındı.")); h.again(); } catch (x) { toast(x.message, true); b.disabled = false; } });
  q("[data-days]")?.addEventListener("click", () => ask(T("Bildirim süreleri (gün)"), [...Object.entries(d.days).map(([k, v]) => ["d_" + k, d.kinds[k], "number", {value: v, min: 1, max: 90}]), ["since", "Bu tarihten önceki olayları listeleme", "date", {value: d.since}]],
    v => post({op: "ext.rec.official.days", since: v.since, days: Object.fromEntries(Object.keys(d.days).map(k => [k, num(v["d_" + k])]))})));
  q("[data-csv]").onclick = () => csv(`resmi-bildirim-${h.today()}.csv`, [T("Bildirim"), T("Küpe"), T("İşletme"), T("İşletme no"), T("Olay tarihi"), T("Son gün"), T("Durum"), T("Ayrıntı")],
    rows.map(r => [T(r.label), r.tag, r.farm, r.regNo, r.at, r.due, r.status ? T(r.status) : r.late ? T("Gecikti") : T("Bekliyor"), r.detail]));
}

/* ================= AĞIL SAYIMI VE DÜŞEN KÜPE ================= */
async function sayim(h) {
  const {T, esc, box, get, post, ask, toast, farm, canWrite} = h;
  const open = ss("vz-cf-count");
  if (open) return countRun(h, open);
  const d = await get({view: "ext.rec.counts", farm});
  box.innerHTML = `<div class="lv-cols"><div class="lv-card"><header><h2>${T("Sayım başlat")}</h2></header><p class="lv-muted">${T("Grubu seçin; küpe veya RFID okutuldukça liste güncellenir. Sonunda eksikler, fazlalar ve tanınmayan küpeler listelenir. Aynı gruba aynı anda tek sayım açılır.")}</p>
      ${canWrite ? `<div class="lv-toolbar"><select data-grp><option value="">${T("Tüm hayvanlar")} (${Object.values(d.groups).reduce((a, b) => a + +b, 0)})</option>${Object.entries(d.groups).map(([g, n]) => `<option value="${esc(g)}">${esc(g || T("Grupsuz"))} (${n})</option>`).join("")}</select><button type="button" class="button primary" data-start>${T("Sayımı başlat")}</button></div>` : ""}</div>
      <div class="lv-card"><header><h2>${T("Düşen / kayıp küpeler")} (${d.lost.length})</h2>${canWrite ? `<button type="button" class="button" data-lost>${T("Düşen küpe bildir")}</button>` : ""}</header>
      ${table(h, [["Hayvan", r => `<a href="#buyukbas/hayvan/${esc(r.animal_id)}">${esc(r.tag || r.name)}</a><small class="lv-muted">${esc(r.grp || "")}</small>`], ["Taraf", r => esc(T({sol: "Sol kulak", sag: "Sağ kulak", ikisi: "İki kulak", rfid: "RFID"}[r.side] || "—"))], ["Bildirim", r => esc(h.fmtDT(r.reported_at)) + `<small class="lv-muted">${esc(r.reporter)}</small>`],
        ["Durum", r => r.replaced ? h.chip(T("Yeni küpe girildi"), "ok") : h.chip(T("Küpe bekliyor"), "warn")], ["", r => canWrite ? `<button type="button" class="button" data-res="${esc(r.id)}">${T("Kapat")}</button>` : ""]], d.lost, "Düşen küpe yok.")}</div></div>
    <div class="lv-card"><header><h2>${T("Son sayımlar")}</h2></header>${table(h, [["Başlangıç", c => esc(h.fmtDT(c.started_at))], ["Grup", c => esc(c.grp || T("Tüm hayvanlar"))], ["Beklenen", c => c.expected], ["Okutulan", c => c.seen], ["Tanınmayan", c => c.unknown], ["Durum", c => c.status === "acik" ? h.chip(T("Açık"), "warn") : h.chip(T("Bitti"), "ok")], ["Sayan", c => esc(c.author)], ["", c => `<button type="button" class="button" data-open="${esc(c.id)}">${c.status === "acik" ? T("Devam et") : T("Sonuç")}</button>`]], d.counts, "Henüz sayım yok.")}</div>`;
  const q = s => box.querySelector(s);
  q("[data-start]")?.addEventListener("click", async e => { e.target.disabled = true; try { const r = await post({op: "ext.rec.count.start", farm, group: q("[data-grp]").value}); if (r.existing) toast(T("Bu grup için açık sayım vardı; ona devam ediliyor.")); ss("vz-cf-count", r.id); h.again(); } catch (x) { toast(x.message, true); e.target.disabled = false; } });
  box.querySelectorAll("[data-open]").forEach(b => b.onclick = () => { ss("vz-cf-count", b.dataset.open); h.again(); });
  box.querySelectorAll("[data-res]").forEach(b => b.onclick = async () => { b.disabled = true; try { await post({op: "ext.rec.lost.resolve", id: b.dataset.res}); toast(T("Kaydedildi.")); h.again(); } catch (x) { toast(x.message, true); b.disabled = false; } });
  q("[data-lost]")?.addEventListener("click", async () => {
    const an = (await get({view: "animals", farm, limit: 200})).animals;
    ask(T("Düşen küpe bildir"), [["animal", "Hayvan", "select", {items: an.map(a => [a.id, (a.tag || a.name || "—") + (a.grp ? " · " + a.grp : "")]), wide: true}], ["side", "Hangi küpe", "select", {items: [["sol", T("Sol kulak")], ["sag", T("Sağ kulak")], ["ikisi", T("İki kulak")], ["rfid", "RFID"]]}], ["note", "Not", "text", {wide: true}]],
      v => post({op: "ext.rec.lost.report", ...v}));
  });
}
async function countRun(h, id) {
  const {T, esc, box, get, post, toast, canWrite} = h;
  let d;
  try { d = await get({view: "ext.rec.count", id}); } catch (x) { ss("vz-cf-count", ""); throw x; }
  const openC = d.count.status === "acik";
  const RES = {tamam: ["Sayıldı", "ok"], tekrar: ["Zaten sayıldı", ""], baska_grup: ["Başka gruptan", "warn"], baska_isletme: ["Başka işletmeden", "bad"], cikisli: ["Çıkışı yapılmış", "bad"], "tanınmadı": ["Tanınmadı", "bad"]};
  box.innerHTML = `<div class="lv-toolbar"><button type="button" class="button" data-back>← ${T("Sayımlar")}</button>${openC && canWrite ? `<button type="button" class="button primary" data-fin>${T("Sayımı bitir")}</button>` : ""}<button type="button" class="button" data-csv>${T("Eksikleri CSV indir")}</button></div>
    <div class="hz-tiles">${tile(T("Beklenen"), N(d.expected))}${tile(T("Bulunan"), N(d.found), d.found === d.expected ? "ok" : "")}${tile(T("Eksik"), N(d.missing.length), d.missing.length ? "danger" : "ok")}${tile(T("Fazla"), N(d.extra.length), d.extra.length ? "warn" : "")}${tile(T("Tanınmayan"), N(d.unknown.length), d.unknown.length ? "warn" : "")}</div>
    ${openC && canWrite ? `<div class="lv-card"><header><h2>${T("Okut")}</h2></header><p class="lv-muted">${T("USB / Bluetooth klavye okuyucu bu kutuya yazar ve Enter gönderir. Elle de yazabilirsiniz. Bluetooth (BLE) okuyucuyu bağlamak için düğmeyi kullanın (Android ve bilgisayarda Chrome / Edge).")}</p>
      <div class="lv-toolbar"><input data-code inputmode="text" autocomplete="off" placeholder="${T("Küpe veya RFID")}" aria-label="${T("Küpe veya RFID")}"><button type="button" class="button primary" data-scan>${T("Ekle")}</button>${navigator.bluetooth ? `<button type="button" class="button" data-ble>${T("Bluetooth okuyucu bağla")}</button>` : ""}</div><div class="cf-log" data-log aria-live="polite"></div></div>` : ""}
    <div class="lv-cols"><div class="lv-card"><header><h2>${T("Eksik hayvanlar")}</h2></header>${table(h, [["Hayvan", r => `<a href="#buyukbas/hayvan/${esc(r.id)}">${esc(r.tag || r.name)}</a>`], ["RFID", r => esc(r.rfid || "")], ["Grup", r => esc(r.grp || "")], ["", r => r.tagLost ? h.chip(T("Küpesi düşmüş"), "warn") : ""]], d.missing, "Eksik yok.")}</div>
      <div class="lv-card"><header><h2>${T("Fazla / tanınmayan")}</h2></header>${table(h, [["Küpe", r => esc(r.tag)], ["Durum", r => r.otherFarm ? h.chip(T("Başka işletmede kayıtlı"), "danger") : r.status !== "aktif" ? h.chip(T("Çıkışı yapılmış"), "danger") : h.chip(T("Başka grupta") + " · " + esc(r.grp || "—"), "warn")]], d.extra, "Fazla hayvan yok.")}
        ${d.unknown.length ? `<p>${T("Tanınmayan")}: ${d.unknown.map(u => `<code>${esc(u)}</code>`).join(" ")}</p>` : ""}</div></div>`;
  const q = s => box.querySelector(s);
  q("[data-back]").onclick = () => { ss("vz-cf-count", ""); h.again(); };
  q("[data-csv]").onclick = () => csv(`sayim-eksik-${h.today()}.csv`, [T("Küpe"), "RFID", T("Grup"), T("Not")], d.missing.map(r => [r.tag || r.name, r.rfid, r.grp, r.tagLost ? T("Küpesi düşmüş") : ""]));
  q("[data-fin]")?.addEventListener("click", async e => { e.target.disabled = true; try { await post({op: "ext.rec.count.finish", id}); toast(T("Sayım bitti.")); h.again(); } catch (x) { toast(x.message, true); e.target.disabled = false; } });
  if (!openC || !canWrite) return;
  const log = q("[data-log]"), inp = q("[data-code]");
  let queue = [], busy = false, refresh = 0;
  const send = async () => {
    if (busy || !queue.length) return;
    busy = true; const codes = queue.splice(0, 200);
    try {
      const r = await post({op: "ext.rec.count.scan", id, codes});
      for (const x of r.results) log.insertAdjacentHTML("afterbegin", `<div class="cf-scan ${RES[x.result]?.[1] || ""}"><b>${esc(x.tag || x.code)}</b><span>${esc(T(RES[x.result]?.[0] || x.result))}</span>${x.group ? `<small>${esc(x.group)}</small>` : ""}</div>`);
      log.querySelectorAll(".cf-scan:nth-child(n+40)").forEach(n => n.remove());
      box.querySelector(".hz-tiles .hz-tile:nth-child(2) b").textContent = r.seen;
      clearTimeout(refresh); refresh = setTimeout(() => { if (!queue.length && document.activeElement !== inp) h.again(); }, 15000);
      if (navigator.vibrate) navigator.vibrate(r.results.some(x => x.result !== "tamam") ? [60, 40, 60] : 30);
    } catch (x) { toast(x.message, true); queue.unshift(...codes); }
    busy = false; if (queue.length) send();
  };
  const add = c => { c = String(c || "").trim(); if (c) { queue.push(c); send(); } };
  inp.focus();
  inp.onkeydown = e => { if (e.key === "Enter") { e.preventDefault(); add(inp.value); inp.value = ""; } };
  q("[data-scan]").onclick = () => { add(inp.value); inp.value = ""; inp.focus(); };
  q("[data-ble]")?.addEventListener("click", () => bleConnect(h, add));
}

/** Bluetooth (BLE) okuyucu: Nordic UART / seri benzeri karakteristikten gelen satırları okur. Cihaz desteklemezse açık uyarı verir. */
async function bleConnect(h, onLine) {
  const {T, toast} = h;
  const UART = "6e400001-b5a3-f393-e0a9-e50e24dcca9e", FFE0 = 0xffe0;
  try {
    const dev = await navigator.bluetooth.requestDevice({acceptAllDevices: true, optionalServices: [UART, FFE0, "0000fff0-0000-1000-8000-00805f9b34fb"]});
    const gatt = await dev.gatt.connect();
    let ch = null;
    for (const s of await gatt.getPrimaryServices()) {
      for (const c of await s.getCharacteristics()) if (c.properties.notify || c.properties.indicate) { ch = c; break; }
      if (ch) break;
    }
    if (!ch) throw new Error(T("Bu cihazdan okuma alınamadı. Okuyucuyu klavye (HID) kipine alın veya dosyasını içe aktarın."));
    let buf = "";
    const dec = new TextDecoder();
    ch.addEventListener("characteristicvaluechanged", e => {
      buf += dec.decode(e.target.value);
      const parts = buf.split(/[\r\n]+/); buf = parts.pop();
      parts.forEach(p => onLine(p.replace(/[^\x20-\x7e]/g, "").trim()));
      if (buf.length > 64) { onLine(buf.trim()); buf = ""; }
    });
    await ch.startNotifications();
    toast(T("Okuyucu bağlandı") + ": " + (dev.name || "BLE"));
    dev.addEventListener("gattserverdisconnected", () => toast(T("Okuyucu bağlantısı kesildi."), true));
  } catch (x) { if (x.name !== "NotFoundError") toast(x.message || T("Bluetooth bağlantısı kurulamadı."), true); }
}

/* ================= RFID / KANTAR OKUYUCU DOSYASI ================= */
async function okuyucu(h) {
  const {T, esc, box, post, toast, farm, canWrite} = h;
  box.innerHTML = `<div class="lv-card"><header><h2>${T("Okuyucu veya kantar dosyası")}</h2></header>
    <p class="lv-muted">${T("Okuyucunun / kantar göstergesinin dışa aktardığı TXT, CSV veya Excel dosyasını seçin ya da satırları yapıştırın. Her satırda küpe veya RFID numarası ve (tartımda) kilogram olmalıdır; tarih-saat varsa kullanılır. Aynı dosya iki kez yüklense de tartım iki kez yazılmaz.")}</p>
    <div class="lv-grid"><label class="lv-f"><span>${T("Amaç")}</span><select data-mode><option value="weight">${T("Tartımları kaydet")}</option><option value="check">${T("Yalnız eşleştir (kontrol)")}</option></select></label>
      <label class="lv-f"><span>${T("Tarih (dosyada yoksa)")}</span><input type="date" data-day value="${h.today()}" max="${h.today()}"></label>
      <label class="lv-f wide"><span>${T("Dosya")}</span><input type="file" accept=".txt,.csv,.tsv,.xlsx" data-file></label>
      <label class="lv-f wide"><span>${T("veya satırları yapıştırın")}</span><textarea rows="6" data-text placeholder="792 000100000002  612,5 kg\nTR3100000003;598"></textarea></label></div>
    <div class="lv-actions">${canWrite ? `<button type="button" class="button primary" data-go>${T("İçe aktar")}</button>` : ""}${navigator.bluetooth ? `<button type="button" class="button" data-ble>${T("Bluetooth okuyucudan topla")}</button>` : `<small class="lv-muted">${T("Bu tarayıcıda Bluetooth yok (iPhone / iPad). Okuyucuyu klavye kipinde kullanın veya dosyasını yükleyin.")}</small>`}</div><div data-res></div></div>`;
  const q = s => box.querySelector(s);
  q("[data-file]").onchange = async e => {
    const f = e.target.files[0]; if (!f) return;
    try {
      if (/\.xlsx$/i.test(f.name)) { const g = (await (await import("./migration-file.js")).readMigrationFile(f))[0]; q("[data-text]").value = [g.headers.join(";"), ...g.rows.map(r => r.join(";"))].join("\n"); }
      else q("[data-text]").value = await f.text();
    } catch (x) { toast(x.message, true); }
  };
  q("[data-ble]")?.addEventListener("click", () => bleConnect(h, line => { const t = q("[data-text]"); t.value += (t.value && !t.value.endsWith("\n") ? "\n" : "") + line + "\n"; }));
  q("[data-go]")?.addEventListener("click", async e => {
    const lines = q("[data-text]").value.split(/\r?\n/).map(s => s.trim()).filter(Boolean);
    if (!lines.length) return toast(T("Dosyada okunacak satır yok."), true);
    e.target.disabled = true;
    const out = q("[data-res]"), sum = {matched: 0, saved: 0, duplicate: 0, skipped: 0, unknown: [], rows: []};
    try {
      for (let i = 0; i < lines.length; i += 5000) {
        const r = await post({op: "ext.rec.reader.import", farm, mode: q("[data-mode]").value, day: q("[data-day]").value, lines: lines.slice(i, i + 5000)});
        for (const k of ["matched", "saved", "duplicate", "skipped"]) sum[k] += r[k]; sum.unknown.push(...r.unknown); sum.rows.push(...r.rows);
      }
      out.innerHTML = `<div class="hz-tiles">${tile(T("Eşleşen"), N(sum.matched), "ok")}${tile(T("Kaydedilen tartım"), N(sum.saved), "ok")}${tile(T("Zaten kayıtlı"), N(sum.duplicate))}${tile(T("Tanınmayan"), N(sum.unknown.length), sum.unknown.length ? "warn" : "")}${tile(T("Okunamayan satır"), N(sum.skipped))}</div>
        ${table(h, [["Küpe", r => `<a href="#buyukbas/hayvan/${esc(r.animal)}">${esc(r.tag)}</a>`], ["RFID", r => esc(r.rfid || "")], ["kg", r => r.kg == null ? "—" : fmt(r.kg)]], sum.rows.slice(0, 300))}
        ${sum.unknown.length ? `<p>${T("Tanınmayan")}: ${sum.unknown.slice(0, 100).map(u => `<code>${esc(u)}</code>`).join(" ")}</p>` : ""}`;
      animate(out);
    } catch (x) { out.innerHTML = `<p class="lv-bad">${esc(x.message)}</p>`; }
    e.target.disabled = false;
  });
}

/* ================= SENSÖR DOSYASI ================= */
const METRIC_KEYS = {milk: ["süt", "sut", "milk", "yield", "verim"], weight: ["ağırlık", "agirlik", "kg", "weight", "canlı"], activity: ["aktivite", "activity", "hareket"], rumination: ["geviş", "gevis", "rumination", "rum"],
  temp: ["ısı", "isi", "sıcaklık", "sicaklik", "temp"], conductivity: ["iletkenlik", "conductivity", "cond"], steps: ["adım", "adim", "steps", "step"]};
async function sensor(h) {
  const {T, esc, box, post, toast, farm, canWrite} = h;
  box.innerHTML = `<div class="lv-card"><header><h2>${T("Sensör / sağım sistemi dosyası")}</h2></header>
    <p class="lv-muted">${T("Sürü yönetim yazılımının, pedometre veya boyunluk sisteminin günlük dışa aktarımını (Excel / CSV) seçin. Hayvan ve tarih sütununu, sonra her ölçümün sütununu eşleştirin. Aynı gün ve ölçüm tekrar yüklenirse güncellenir, çift kayıt oluşmaz. Süt ve ağırlık normal kayıt olarak yazılır (arınma kuralı geçerlidir).")}</p>
    <div class="lv-toolbar"><input type="file" accept=".xlsx,.csv,.tsv" data-file ${canWrite ? "" : "disabled"}><input data-src placeholder="${T("Kaynak adı (ör. sağım sistemi)")}" maxlength="40"></div><div data-map></div><div data-res></div></div>`;
  const out = box.querySelector("[data-map]"), res = box.querySelector("[data-res]");
  box.querySelector("[data-file]").onchange = async e => {
    const f = e.target.files[0]; if (!f) return;
    let g;
    try { g = (await (await import("./migration-file.js")).readMigrationFile(f)).find(x => x.rows?.length); } catch (x) { out.innerHTML = `<p class="lv-bad">${esc(x.message)}</p>`; return; }
    if (!g) { out.innerHTML = `<p class="lv-bad">${T("Dosyada okunacak tablo bulunamadı.")}</p>`; return; }
    const low = g.headers.map(x => String(x).toLocaleLowerCase("tr"));
    const find = keys => low.findIndex(x => keys.some(k => x.includes(k)));
    const opt = sel => `<option value="-1">—</option>${g.headers.map((x, i) => `<option value="${i}" ${i === sel ? "selected" : ""}>${esc(x)}</option>`).join("")}`;
    const metrics = {milk: "Süt (litre/gün)", weight: "Canlı ağırlık (kg)", activity: "Aktivite", rumination: "Geviş (dk/gün)", temp: "Vücut ısısı (°C)", conductivity: "Süt iletkenliği", steps: "Adım"};
    out.innerHTML = `<div class="lv-grid cf-map"><label class="lv-f"><span>${T("Hayvan (küpe / RFID)")}</span><select data-id>${opt(find(["küpe", "kupe", "rfid", "id", "hayvan", "animal", "tag", "no"]))}</select></label>
      <label class="lv-f"><span>${T("Tarih")}</span><select data-day>${opt(find(["tarih", "date", "gün", "gun", "day"]))}</select></label>
      ${Object.entries(metrics).map(([k, l]) => `<label class="lv-f"><span>${T(l)}</span><select data-m="${k}">${opt(find(METRIC_KEYS[k]))}</select></label>`).join("")}</div>
      <p class="lv-muted">${g.rows.length} ${T("satır")}</p><div class="lv-actions"><button type="button" class="button primary" data-go>${T("İçe aktar")}</button></div>`;
    out.querySelector("[data-go]").onclick = async ev => {
      const iId = +out.querySelector("[data-id]").value, iDay = +out.querySelector("[data-day]").value;
      if (iId < 0 || iDay < 0) return toast(T("Hayvan ve tarih sütununu seçin."), true);
      const ms = [...out.querySelectorAll("[data-m]")].filter(s => +s.value >= 0).map(s => [s.dataset.m, +s.value]);
      if (!ms.length) return toast(T("En az bir ölçüm sütunu seçin."), true);
      const rows = [];
      for (const r of g.rows) for (const [m, i] of ms) if (String(r[i] ?? "").trim() !== "") rows.push({id: r[iId], day: r[iDay], metric: m, value: r[i]});
      ev.target.disabled = true;
      const sum = {saved: 0, events: 0, duplicate: 0, problems: [], problemCount: 0};
      try {
        for (let i = 0; i < rows.length; i += 10000) {
          const r = await post({op: "ext.rec.sensor.import", farm, source: box.querySelector("[data-src]").value.trim(), rows: rows.slice(i, i + 10000)});
          for (const k of ["saved", "events", "duplicate", "problemCount"]) sum[k] += r[k]; sum.problems.push(...r.problems.map(p => ({...p, row: p.row + i})));
          res.innerHTML = `<p class="lv-muted">${T("İşleniyor")}… ${Math.min(rows.length, i + 10000)}/${rows.length}</p>`;
        }
        res.innerHTML = `<div class="hz-tiles">${tile(T("Sensör ölçümü"), N(sum.saved), "ok")}${tile(T("Süt / tartım kaydı"), N(sum.events), "ok")}${tile(T("Zaten kayıtlı"), N(sum.duplicate))}${tile(T("Sorunlu"), N(sum.problemCount), sum.problemCount ? "warn" : "")}</div>
          ${sum.problems.length ? table(h, [["Satır", p => esc(p.row)], ["Sorun", p => esc(T(p.msg.split(": ")[0]) + (p.msg.includes(": ") ? ": " + p.msg.split(": ").slice(1).join(": ") : ""))]], sum.problems.slice(0, 200)) : ""}
          <p><a class="button" href="#buyukbas/ciftlik/risk">${T("Risk uyarılarını aç")}</a></p>`;
        animate(res);
      } catch (x) { res.innerHTML = `<p class="lv-bad">${esc(x.message)}</p>`; }
      ev.target.disabled = false;
    };
  };
}

/* ================= RİSK UYARILARI ================= */
async function risk(h) {
  const {T, esc, box, get, farm} = h;
  const d = await get({view: "ext.rec.risk", farm});
  const ft = ss("vz-cf-rt");
  const list = ft ? d.alerts.filter(a => a.type === ft) : d.alerts;
  box.innerHTML = `<div class="lv-alert"><b>i</b><div>${esc(T(d.note))}</div></div>
    <div class="hz-tiles">${tile(T("İncelenen hayvan"), N(d.checked))}${tile(T("Uyarı"), N(d.alerts.length), d.alerts.length ? "warn" : "ok")}${tile(T("Yüksek öncelik"), N(d.alerts.filter(a => a.severity === "yuksek").length), d.alerts.some(a => a.severity === "yuksek") ? "danger" : "ok")}</div>
    <div class="lv-toolbar"><button type="button" class="button ${!ft ? "primary" : ""}" data-t="">${T("Tümü")}</button>${Object.entries(d.byType).map(([k, v]) => `<button type="button" class="button ${ft === k ? "primary" : ""}" data-t="${esc(k)}">${esc(T(v.label))} (${v.n})</button>`).join("")}</div>
    ${list.length ? `<div class="lv-alerts">${list.map(a => `<div class="lv-alert ${a.severity === "yuksek" ? "danger" : "warn"}"><b>!</b><div><a href="#buyukbas/hayvan/${esc(a.animal)}"><b>${esc(a.tag)}</b></a> · ${esc(T(a.label))}${a.grp ? ` · <span class="lv-muted">${esc(a.grp)}</span>` : ""}
      <small>${a.reasons.map(r => esc(T(r))).join(" · ")}</small><small><b>${T("Öneri")}:</b> ${esc(T(a.suggest))}</small></div></div>`).join("")}</div>` : h.empty("Uyarı yok.")}
    <p class="lv-muted">${T("Oluşturulma")}: ${esc(h.fmtDT(d.generated))}</p>`;
  box.querySelectorAll("[data-t]").forEach(b => b.onclick = () => { ss("vz-cf-rt", b.dataset.t); h.again(); });
}

/* ================= SÜRÜYE SOR ================= */
async function sor(h) {
  const {T, esc, box, get} = h;
  const EX = ["arınmadaki hayvanlar", "30 gün içinde doğuracaklar", "açık günü uzun inekler", "en çok süt veren", "kaç gebe var", "risk uyarıları", "yem kaç gün yeter", "bekleyen resmî bildirimler", "kızgınlık beklenenler", "kuruya çıkacaklar"];
  box.innerHTML = `<div class="lv-card cf-ask"><header><h2>${T("Sürüye sor")}</h2></header><p class="lv-muted">${T("Sorunuzu günlük dille yazın. İşletme adını eklerseniz yanıt o işletmeye daralır. Yanıtlar kayıtlardan hesaplanır.")}</p>
    <form class="lv-toolbar" data-f><input data-q placeholder="${T("Örn: Yayla çiftliğinde 30 gün içinde doğuracaklar")}" maxlength="300" aria-label="${T("Soru")}">${"webkitSpeechRecognition" in window || "SpeechRecognition" in window ? `<button type="button" class="button" data-mic aria-label="${T("Sesle sor")}">🎤</button>` : ""}<button class="button primary">${T("Sor")}</button></form>
    <div class="cf-chips">${EX.map(e => `<button type="button" class="lv-chip" data-ex="${esc(e)}">${esc(T(e))}</button>`).join("")}</div><div class="cf-answers" data-out aria-live="polite"></div></div>`;
  const q = box.querySelector("[data-q]"), out = box.querySelector("[data-out]");
  const askQ = async s => {
    s = s.trim(); if (!s) return;
    out.insertAdjacentHTML("afterbegin", `<div class="cf-qa" data-wait><p class="cf-q">${esc(s)}</p><p class="lv-muted">${T("Hesaplanıyor…")}</p></div>`);
    const w = out.querySelector("[data-wait]");
    try {
      const r = await get({view: "ext.rec.ask", q: s});
      w.innerHTML = `<p class="cf-q">${esc(s)}</p><p class="cf-a ${r.unknown ? "lv-muted" : ""}">${esc(T(r.answer))}</p>${r.rows?.length ? `<ul class="cf-rows">${r.rows.slice(0, 40).map(x => `<li>${x.id ? `<a href="#buyukbas/hayvan/${esc(x.id)}">${esc(x.tag || x.name || "—")}</a>` : `<b>${esc(x.tag || x.name || x.label || "")}</b>`}${x.farm ? ` · <span class="lv-muted">${esc(x.farm)}</span>` : ""}${x.detail ? ` — ${esc(T(x.detail))}` : ""}</li>`).join("")}</ul>` : ""}`;
    } catch (x) { w.innerHTML = `<p class="cf-q">${esc(s)}</p><p class="lv-bad">${esc(x.message)}</p>`; }
    w.removeAttribute("data-wait");
  };
  box.querySelector("[data-f]").onsubmit = e => { e.preventDefault(); askQ(q.value); q.value = ""; };
  box.querySelectorAll("[data-ex]").forEach(b => b.onclick = () => askQ(b.dataset.ex));
  box.querySelector("[data-mic]")?.addEventListener("click", e => {
    const R = window.SpeechRecognition || window.webkitSpeechRecognition, r = new R();
    r.lang = document.documentElement.lang || "tr-TR"; r.interimResults = false;
    e.target.classList.add("on"); r.onresult = ev => { q.value = ev.results[0][0].transcript; askQ(q.value); q.value = ""; }; r.onend = () => e.target.classList.remove("on"); r.onerror = () => e.target.classList.remove("on");
    try { r.start(); } catch {}
  });
  q.focus();
}

/* ================= MERA HARİTASI VE PLAN ================= */
function pastureSvg(h, ps, sel) {
  const all = ps.flatMap(p => p.points || []);
  if (!all.length) return "";
  // Yerel düzlem (metre): tek nokta veya çok küçük alan da okunur boyutta çizilir (en az ~300 m çerçeve).
  const lat0 = all.reduce((a, p) => a + p[0], 0) / all.length, k = Math.cos(lat0 * Math.PI / 180), M = 111320;
  const xy = p => [p[1] * k * M, -p[0] * M];
  const xs = all.map(p => xy(p)[0]), ys = all.map(p => xy(p)[1]);
  let minX = Math.min(...xs), maxX = Math.max(...xs), minY = Math.min(...ys), maxY = Math.max(...ys);
  const span = Math.max(300, (maxX - minX) * 1.15, (maxY - minY) * 1.15), cx0 = (minX + maxX) / 2, cy0 = (minY + maxY) / 2;
  const sc = 520 / span, W = 600, H = Math.max(260, Math.min(600, 40 + Math.max(maxY - minY, span * .45) * sc));
  const P = p => { const [x, y] = xy(p); return [(W / 2 + (x - cx0) * sc).toFixed(1), (H / 2 + (y - cy0) * sc).toFixed(1)]; };
  const cls = p => `cf-pa ${p.active ? (p.active.over ? "over" : "busy") : p.ready ? "ready" : "rest"} ${p.id === sel ? "sel" : ""}`;
  const label = (x, y, p) => { x = Math.min(W - 70, Math.max(70, +x)).toFixed(1); y = Math.min(H - 40, Math.max(18, +y)).toFixed(1); return `<text x="${x}" y="${y}" text-anchor="middle">${esc0(p.name)}</text><text x="${x}" y="${+y + 16}" text-anchor="middle" class="sub">${fmt(p.area_ha, 1)} ha</text>`; };
  const shapes = ps.filter(p => (p.points || []).length).map(p => {
    const pts = p.points;
    if (pts.length >= 3) {
      const c = pts.reduce((a, q) => [a[0] + q[0] / pts.length, a[1] + q[1] / pts.length], [0, 0]); const [x, y] = P(c);
      return `<g class="${cls(p)}" data-pa="${esc0(p.id)}" tabindex="0"><polygon points="${pts.map(q => P(q).join(",")).join(" ")}"/>${pts.map(q => { const [qx, qy] = P(q); return `<circle class="v" cx="${qx}" cy="${qy}" r="3"/>`; }).join("")}${label(x, y, p)}</g>`;
    }
    if (pts.length === 2) { const [x1, y1] = P(pts[0]), [x2, y2] = P(pts[1]);
      return `<g class="${cls(p)} part" data-pa="${esc0(p.id)}" tabindex="0"><line x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}"/><circle cx="${x1}" cy="${y1}" r="6"/><circle cx="${x2}" cy="${y2}" r="6"/>${label((+x1 + +x2) / 2, Math.min(+y1, +y2) - 22, p)}</g>`; }
    const [x, y] = P(pts[0]), hr = Math.min(120, Math.max(18, Math.sqrt(Math.max(0, +p.area_ha || 0) * 1e4 / Math.PI) * sc));
    return `<g class="${cls(p)} part" data-pa="${esc0(p.id)}" tabindex="0"><circle class="halo" cx="${x}" cy="${y}" r="${hr.toFixed(1)}"/><path class="pin" d="M${x} ${y}c-9-12-14-19-14-26a14 14 0 1 1 28 0c0 7-5 14-14 26z"/><circle class="dot" cx="${x}" cy="${+y - 26}" r="5"/>${label(x, +y + hr + 16, p)}</g>`;
  }).join("");
  // Ölçek çubuğu: 50/100/200/500/1000/2000 m arasından genişliği ~120 px olan
  const sm = [50, 100, 200, 500, 1000, 2000, 5000].find(m => m * sc >= 90) || 5000, sw = sm * sc;
  const bar = `<g class="cf-scale"><line x1="20" y1="${H - 18}" x2="${(20 + sw).toFixed(1)}" y2="${H - 18}"/><line x1="20" y1="${H - 23}" x2="20" y2="${H - 13}"/><line x1="${(20 + sw).toFixed(1)}" y1="${H - 23}" x2="${(20 + sw).toFixed(1)}" y2="${H - 13}"/><text x="${(20 + sw / 2).toFixed(1)}" y="${H - 26}" text-anchor="middle">${sm >= 1000 ? sm / 1000 + " km" : sm + " m"}</text></g><g class="cf-north"><path d="M${W - 26} ${H - 14}l8-24 8 24-8-6z"/><text x="${W - 18}" y="${H - 42}" text-anchor="middle">K</text></g>`;
  const part = ps.filter(p => (p.points || []).length && p.points.length < 3);
  const note = part.length ? `<p class="cf-map-note">ℹ️ ${part.map(p => `<b>${esc0(p.name)}</b> (${p.points.length} ${h.T("nokta")})`).join(", ")}: ${h.T("Sınırın haritada alan olarak çizilmesi için en az 3 köşe noktası gerekir. Şimdilik konum işareti ve girdiğiniz hektar gösteriliyor. Düzenle › 'Sınırı yürüyerek kaydet' ile tarlanın çevresini dolaşın ya da her köşede 'Konumumu ekle'ye dokunun.")}</p>` : "";
  return `<figure class="cf-map-svg"><svg viewBox="0 0 ${W} ${H.toFixed(0)}" role="img" aria-label="${h.T("Mera haritası")}"><defs><pattern id="cfGrid" width="40" height="40" patternUnits="userSpaceOnUse"><path d="M40 0H0V40" fill="none"/></pattern></defs><rect class="cf-grid" width="${W}" height="${H.toFixed(0)}" fill="url(#cfGrid)"/>${shapes}${bar}</svg>${note}<figcaption><span><i class="ready"></i>${h.T("Hazır")}</span><span><i class="busy"></i>${h.T("Otlatılıyor")}</span><span><i class="over"></i>${h.T("Süre aşıldı")}</span><span><i class="rest"></i>${h.T("Dinlenmede")}</span></figcaption></figure>`;
}
const mapLink = p => { const pts = p.points || []; if (!pts.length) return ""; const c = pts.reduce((a, q) => [a[0] + q[0] / pts.length, a[1] + q[1] / pts.length], [0, 0]); return `https://www.google.com/maps/search/?api=1&query=${c[0].toFixed(6)},${c[1].toFixed(6)}`; };
// Konum araçları: tek nokta ekleme ve sınırı yürüyerek kaydetme (her ~10 m'de bir nokta, zayıf GPS okumaları atlanır).
function geoTools(f, T, toast) {
  const t = f.querySelector("[name=points]"), st = f.querySelector("[data-geo-st]"), walkB = f.querySelector("[data-walk]");
  if (!t || !st) return;
  const pts = () => t.value.split(/\n+/).map(l => l.split(/[,;\s]+/).map(Number).filter(Number.isFinite)).filter(x => x.length === 2);
  const dist = (a, b) => { const R = 6371000, r = Math.PI / 180, dl = (b[0] - a[0]) * r, dg = (b[1] - a[1]) * r; const x = Math.sin(dl / 2) ** 2 + Math.cos(a[0] * r) * Math.cos(b[0] * r) * Math.sin(dg / 2) ** 2; return 2 * R * Math.asin(Math.sqrt(x)); };
  const info = (extra = "") => { const n = pts().length; st.textContent = `${n} ${T("nokta")}${n && n < 3 ? " · " + T("alan için en az 3 nokta gerekir") : n >= 3 ? " · " + T("alan otomatik hesaplanacak") : ""}${extra ? " · " + extra : ""}`; };
  const push = (pos, force) => { const q = [+pos.coords.latitude.toFixed(6), +pos.coords.longitude.toFixed(6)], all = pts(), last = all[all.length - 1];
    if (!force && last && dist(last, q) < 10) return false;
    if (all.length >= 200) { stop(); toast(T("En çok 200 köşe noktası."), true); return false; }
    t.value += (t.value && !t.value.endsWith("\n") ? "\n" : "") + q[0] + ", " + q[1]; t.dispatchEvent(new Event("input", {bubbles: true})); return true; };
  const acc = pos => "±" + Math.round(pos.coords.accuracy || 0) + " m";
  const fail = e => toast(e?.code === 1 ? T("Konum izni verilmedi. Tarayıcı ayarlarından bu siteye konum izni verin.") : T("Konum alınamadı. Açık alanda tekrar deneyin."), true);
  f.querySelector("[data-geo]")?.addEventListener("click", e => { const b = e.currentTarget; b.disabled = true; st.textContent = T("Konum alınıyor…");
    navigator.geolocation.getCurrentPosition(pos => { b.disabled = false; push(pos, true); info(acc(pos)); if ((pos.coords.accuracy || 0) > 30) toast(T("Konum hassasiyeti düşük") + " (" + acc(pos) + "). " + T("Açık alanda birkaç saniye bekleyip tekrar deneyin."), true); },
      e2 => { b.disabled = false; info(); fail(e2); }, {enableHighAccuracy: true, timeout: 20000, maximumAge: 0}); });
  let watch = null, timer = null;
  const stop = () => { if (watch != null) navigator.geolocation.clearWatch(watch); watch = null; clearInterval(timer); if (walkB) { walkB.classList.remove("on"); walkB.textContent = "🚶 " + T("Sınırı yürüyerek kaydet"); } info(); };
  walkB?.addEventListener("click", () => {
    if (watch != null) { stop(); toast(T("Sınır kaydı durduruldu.")); return; }
    walkB.classList.add("on"); walkB.textContent = "⏹ " + T("Kaydı durdur"); st.textContent = T("Konum bekleniyor… Tarlanın çevresinde yürüyün.");
    watch = navigator.geolocation.watchPosition(pos => { if ((pos.coords.accuracy || 99) > 25) { info(T("zayıf GPS") + " " + acc(pos)); return; } push(pos, !pts().length); info(acc(pos)); }, e => { if (e?.code === 1) { stop(); fail(e); } else info(T("GPS sinyali bekleniyor…")); }, {enableHighAccuracy: true, maximumAge: 0, timeout: 30000});
    timer = setInterval(() => { if (!t.isConnected || !f.closest("dialog")?.open) stop(); }, 1000);
  });
  t.addEventListener("input", () => info());
  info();
}
async function mera(h) {
  const {T, esc, box, get, post, ask, toast, farm, canWrite} = h;
  const d = await get({view: "ext.rec.pasture", farm});
  const st = p => p.active ? (p.active.over ? [T("Süre aşıldı"), "danger"] : [T("Otlatılıyor"), "warn"]) : p.ready ? [T("Hazır"), "ok"] : [T("Dinlenmede"), ""];
  box.innerHTML = `${d.next ? `<div class="lv-alert"><b>→</b><div>${T("Sıradaki önerilen mera")}: <b>${esc(d.next.name)}</b>${d.next.rested != null ? ` · ${d.next.rested} ${T("gündür dinleniyor")}` : ` · ${T("hiç otlatılmadı")}`}</div></div>` : ""}
    <div class="lv-toolbar">${canWrite ? `<button type="button" class="button primary" data-new>${T("Mera / parsel ekle")}</button>` : ""}</div>
    ${pastureSvg(h, d.pastures, ss("vz-cf-pa"))}
    <div class="lv-card"><header><h2>${T("Meralar")}</h2></header>${table(h, [["Mera", p => `<b>${esc(p.name)}</b>${p.grass ? `<small class="lv-muted">${esc(p.grass)}</small>` : ""}`], ["Alan", p => fmt(p.area_ha, 2) + " ha"], ["Kapasite", p => +p.capacity ? fmt(p.capacity) + " " + T("baş·gün/ha") : "—"], ["Dinlenme", p => p.rest_days + " " + T("gün")],
      ["Durum", p => h.chip(...st(p)) + (p.active ? `<small class="lv-muted">${esc(p.active.grp || T("Tüm hayvanlar"))} · ${p.active.head} ${T("baş")} · ${p.active.days}${p.active.maxDays != null ? "/" + p.active.maxDays : ""} ${T("gün")}${p.active.planned_end ? " · " + T("plan") + " " + esc(h.fmtD(p.active.planned_end)) : ""}</small>` : p.rested != null ? `<small class="lv-muted">${p.rested} ${T("gündür boş")}</small>` : "")],
      ["", p => canWrite ? `<div class="lv-actions">${p.active ? `<button type="button" class="button" data-end="${esc(p.active.id)}">${T("Otlatmayı bitir")}</button>` : `<button type="button" class="button primary" data-start="${esc(p.id)}">${T("Otlatma başlat")}</button>`}<button type="button" class="button" data-edit="${esc(p.id)}">${T("Düzenle")}</button>${mapLink(p) ? `<a class="button" href="${esc(mapLink(p))}" target="_blank" rel="noopener">${T("Haritada aç")}</a>` : ""}</div>` : (mapLink(p) ? `<a class="button" href="${esc(mapLink(p))}" target="_blank" rel="noopener">${T("Haritada aç")}</a>` : "")]], d.pastures, "Henüz mera yok.")}</div>`;
  const groups = [["", T("Tüm hayvanlar")], ...Object.entries(d.groups).filter(([g]) => g).map(([g, n]) => [g, `${g} (${n})`])];
  const form = (p = {}) => ask(p.id ? T("Merayı düzenle") : T("Mera / parsel ekle"), [
    ["name", "Mera / parsel adı", "text", {value: p.name || "", required: true, wide: true}], ["area", "Alan (hektar) — köşe noktası yoksa", "number", {value: p.area_ha || "", step: "0.01", min: 0}],
    ["points", "Köşe noktaları (her satır: enlem, boylam)", "textarea", {value: (p.points || []).map(q => q.join(", ")).join("\n"), rows: 5, hint: T("Sahada köşelerde 'Konumumu ekle'ye dokunun ya da haritadan kopyaladığınız noktaları yapıştırın. En az 3 nokta ile alan otomatik hesaplanır.")}],
    ["html", "", "html", {html: navigator.geolocation ? `<div class="cf-geo"><button type="button" class="button" data-geo>📍 ${T("Konumumu ekle")}</button><button type="button" class="button" data-walk>🚶 ${T("Sınırı yürüyerek kaydet")}</button><span class="lv-muted" data-geo-st aria-live="polite"></span></div>` : ""}],
    ["capacity", "Taşıma kapasitesi (baş·gün / ha)", "number", {value: p.capacity || "", step: "1", min: 0, hint: T("Planlanan otlatma süresi = kapasite × alan ÷ baş sayısı.")}], ["restDays", "En az dinlenme (gün)", "number", {value: p.rest_days || 30, min: 7, max: 180}],
    ["grass", "Bitki örtüsü", "text", {value: p.grass || ""}], ["water", "Su kaynağı var", "check", {value: p.water == 1}], ["notes", "Not", "textarea", {value: p.notes || "", rows: 2}], ...(p.id ? [["archived", "Arşivle", "check", {value: false}]] : [])],
    v => post({op: "ext.rec.pasture.save", farm, id: p.id || "", name: v.name, area: num(v.area), capacity: num(v.capacity), restDays: num(v.restDays), grass: v.grass, water: v.water, notes: v.notes, archived: v.archived,
      points: v.points.split(/\n+/).map(l => l.split(/[,;\s]+/).map(Number).filter(Number.isFinite)).filter(x => x.length === 2)}),
    {after: f => geoTools(f, T, toast)});
  box.querySelector("[data-new]")?.addEventListener("click", () => form());
  box.querySelectorAll("[data-edit]").forEach(b => b.onclick = () => form(d.pastures.find(p => p.id === b.dataset.edit)));
  box.querySelectorAll("[data-start]").forEach(b => b.onclick = () => ask(T("Otlatma başlat"), [["group", "Grup", "select", {items: groups}], ["head", "Baş sayısı (boşsa gruptaki hayvan sayısı)", "number", {min: 0, step: 1}], ["start", "Başlangıç", "date", {value: h.today()}], ["note", "Not", "text", {wide: true}]],
    async v => { const r = await post({op: "ext.rec.graze.start", farm, pasture: b.dataset.start, group: v.group, head: num(v.head) || 0, start: v.start, note: v.note}); if (r.plannedEnd) setTimeout(() => toast(T("Planlanan bitiş") + ": " + h.fmtD(r.plannedEnd)), 600); return r; }));
  box.querySelectorAll("[data-end]").forEach(b => b.onclick = () => ask(T("Otlatmayı bitir"), [["end", "Bitiş", "date", {value: h.today(), max: h.today()}]], v => post({op: "ext.rec.graze.end", id: b.dataset.end, end: v.end})));
  box.querySelectorAll("[data-pa]").forEach(g => g.addEventListener("click", () => { ss("vz-cf-pa", g.dataset.pa); box.querySelector(`[data-edit="${g.dataset.pa}"], [data-start="${g.dataset.pa}"]`)?.focus(); }));
}
