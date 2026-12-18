// Büyükbaş üreme protokolleri: senkronizasyon (Ovsynch, G6G, CoSynch, CIDR, PRID), kulak implantı, melatonin implantı,
// sünger. Tek hayvana veya sürüye uygulanır; her adım gün + saatle takvime ve iş listesine düşer, zil/telefon bildirimi gelir.
// H: {get, post, ask, T, esc, fmtD, card, chip, empty, toast, canWrite, farms, render, animal?}

const ICON = {
  sync_in: "M12 3v12M7 10l5 5 5-5M5 21h14", sync_out: "M12 21V9M7 14l5-5 5 5M5 3h14", insemination: "M12 2c3 4 5 7 5 10a5 5 0 0 1-10 0c0-3 2-6 5-10z",
  pregcheck: "M3 12h4l3-8 4 16 3-8h4", heat: "M12 2s6 5 6 11a6 6 0 0 1-12 0c0-3 2-5 2-5s1 3 3 3c0-4 1-6 1-9z", ram: "M5 12a7 7 0 1 0 14 0 7 7 0 0 0-14 0zm7-3v6",
  note: "M5 4h14v16H5zM8 9h8M8 13h8M8 17h5", "": "M4 20l7-7M13 11l7-7M9 7l8 8M3 21l2-2"
};
const svg = k => `<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${ICON[k] ?? ICON[""]}"/></svg>`;
const add = (d, n) => { const x = new Date(d + "T12:00:00"); x.setDate(x.getDate() + n); return x.toISOString().slice(0, 10); };
const todayStr = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`; };
const GROUP = p => /sünger|melatonin/i.test(p.name) || (p.species || []).every(s => ["koyun", "keci"].includes(s)) ? "kucuk"
  : /implant|cidr|prid/i.test(p.name) ? "aygit" : /taze|buzağı|kuru/i.test(p.name) ? "bakim" : "hormon";
const GROUPS = [["hormon", "Hormon senkronizasyonu (Ovsynch ailesi)"], ["aygit", "Progesteron aygıtı ve kulak implantı"], ["kucuk", "Koyun – keçi (sünger, melatonin)"], ["bakim", "Bakım programları"]];

let cache = null;
async function load(H, animal) { const d = await H.get({view: "herd.protocols", ...(animal ? {animal} : {})}); if (!animal) cache = d; return d; }

function timeline(H, p, start) {
  const {T, esc, fmtD} = H, t = todayStr();
  return `<ol class="lr-tl">${p.steps.map((s, i) => {
    const due = start ? add(start, s.day) : "", st = s.done ? (s.done.skip ? "skip" : "done") : due && due < t ? "late" : due === t ? "now" : "";
    return `<li class="${st}" style="--i:${i}"><i>${svg(s.kind || "")}</i><div><b>${T("Gün")} ${s.day}${s.hour ? ` · ${esc(s.hour)}` : ""}</b>${due ? `<small>${fmtD(due)}</small>` : ""}<span>${T((s.title))}</span></div></li>`;
  }).join("")}</ol>`;
}

const DEVICE_OF = id => ({crestar: "implant", prid: "prid", cidr: "cidr", cosynch5: "cidr"})[id] || (/sunger|kisa/.test(id) ? "sunger" : "");
const plain = h => { const t = document.createElement("textarea"); t.innerHTML = String(h); return t.value; };
const key = () => `st-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
const nowStr = () => { const d = new Date(), z = n => String(n).padStart(2, "0"); return `${d.getFullYear()}-${z(d.getMonth() + 1)}-${z(d.getDate())} ${z(d.getHours())}:${z(d.getMinutes())}`; };

/**
 * Adımı tamamla: adımın türü bir hayvan kaydıysa (takma, çıkarma, kızgınlık, not) kayıt otomatik açılır;
 * tohumlama / katım / gebelik muayenesinde yalnız gerekli bilgi sorulur. Ardından adım işaretlenir, sıradaki adım takvime düşer.
 */
export async function doStep(H, r, idx, {skip = false, done} = {}) {
  const {T, ask, post, toast} = H, s = r.steps?.[idx] || r.next || {}, kind = s.kind || "";
  const finish = async ev => { await post({op: "herd.step", run: r.id, idx: +idx, ...(skip ? {skip: true} : {}), ...(ev ? {event: ev} : {})}); toast(T(skip ? "Adım atlandı." : "Adım tamamlandı; sıradaki adım takvime alındı.")); done?.(); };
  const base = {op: "event.add", animal: r.animal_id, at: nowStr(), opKey: key()};
  if (skip || !kind) return finish(null);
  try {
    if (kind === "sync_in") {
      const out = (r.steps || []).find((x, i) => i > idx && x.kind === "sync_out"), days = out ? Math.min(21, Math.max(5, out.day - s.day)) : undefined;
      const e = await post({...base, kind, aygit: DEVICE_OF(r.protocol_id) || undefined, days, notes: `${r.name}: ${s.title}`});
      return finish(e.id);
    }
    if (kind === "sync_out") return finish((await post({...base, kind, outcome: "cikarildi", notes: `${r.name}: ${s.title}`})).id);
    if (kind === "heat") return finish((await post({...base, kind, source: "gozlem", signs: `${r.name}: ${s.title}`})).id);
    if (kind === "note" || kind === "fresh" || kind === "colostrum" || kind === "weaning" || kind === "dryoff" || kind === "bcs" || kind === "weight") {
      if (kind !== "note") return finish(null);
      return finish((await post({...base, kind, text: `${r.name}: ${s.title}`})).id);
    }
    const label = `${r.tag || r.aname || ""} · ${plain(T(s.title))}`;
    if (kind === "insemination") return ask(label, [["method", "Yöntem", "select", {items: [["suni", T("Suni tohumlama")], ["dogal", T("Doğal aşım")], ["et", T("Embriyo transferi")]]}],
      ["bull", "Boğa / sperma", "text", {required: true}], ["straw", "Payet / sperma partisi", "text"], ["tech", "Uygulayan", "text"]],
      async v => { const e = await post({...base, kind, ...v, protocol: r.name}); await finish(e.id); return false; }, {label: "Kaydet ve tamamla"});
    if (kind === "ram") return ask(label, [["ram", "Koç / teke", "text", {required: true}], ["until", "Katım bitişi", "date"], ["group", "Grup / koç katımı adı", "text"]],
      async v => { const e = await post({...base, kind, ...v}); await finish(e.id); return false; }, {label: "Kaydet ve tamamla"});
    if (kind === "pregcheck") return ask(label, [["result", "Sonuç", "select", {items: [["gebe", T("Gebe")], ["bos", T("Boş")], ["supheli", T("Şüpheli")]]}],
      ["method", "Yöntem", "select", {items: [["ultrason", T("Ultrason")], ["rektal", T("Rektal")], ["kan", T("Kan testi")], ["sut", T("Süt testi")]]}]],
      async v => { const e = await post({...base, kind, ...v}); await finish(e.id); return false; }, {label: "Kaydet ve tamamla"});
    return finish(null);
  } catch (e) { toast(e.message, true); throw e; }
}

/** Protokole alma penceresi: işletme → protokol → başlangıç → takvim önizlemesi → uygun dişiler (tümü seçili). */
export async function enrollDialog(H, {protocol = "", animal = null} = {}) {
  const {T, esc, ask, get, post, toast, farms} = H;
  const d = cache || await load(H);
  const fl = animal ? [] : await farms();
  const protos = d.protocols.filter(p => !animal || !p.species.length || p.species.includes(animal.species));
  if (!protos.length) { toast(T("Bu türe uygun protokol yok."), true); return; }
  const fields = [
    ...(animal ? [] : [["farm", "İşletme", "select", {items: fl.map(f => [f.id, f.name]), required: true}]]),
    ["protocol", "Protokol", "select", {required: true, value: protocol || protos[0].id, items: protos.map(p => [p.id, `${T(p.name)}${p.builtin ? "" : " ★"}`])}],
    ["start", "Başlangıç günü (1. adım)", "date", {value: todayStr(), required: true}],
    ["html", "", "html", {html: `<div data-plan class="lr-plan"></div>`}],
    ...(animal ? [] : [["html", "", "html", {html: `<div data-pick class="lv-pick"></div>`}]])];
  ask(plain(animal ? `${T("Protokole al")} · ${animal.tag || animal.name || ""}` : T("Protokole al")), fields, async (v, f) => {
    const ids = animal ? [animal.id] : [...f.querySelectorAll("[data-id]:checked")].map(c => c.dataset.id);
    if (!ids.length) throw new Error(T("En az bir hayvan seçin."));
    const r = await post({op: "herd.enroll", protocol: v.protocol, start: v.start, animals: ids, opKey: `en-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`});
    cache = null;
    toast(`${T("Protokole alındı")}: ${r.enrolled}${r.skipped?.length ? ` · ${T("Atlanan")}: ${r.skipped.map(s => `${s.tag} (${T(s.reason)})`).join(", ")}` : ""} — ${T("Adımlar iş listesine ve bildirimlere eklendi.")}`, !!r.skipped?.length);
    return false;
  }, {label: "Protokolü başlat", after: f => {
    const sel = f.querySelector("[name=protocol]"), st = f.querySelector("[name=start]"), plan = f.querySelector("[data-plan]");
    const cur = () => protos.find(p => p.id === sel.value) || protos[0];
    const paint = () => { const p = cur(); plan.innerHTML = `<p class="lv-muted">${T((p.purpose || ""))} · ${p.species.map(s => T(({sigir: "Sığır", manda: "Manda", koyun: "Koyun", keci: "Keçi"}[s] || s))).join(", ")}</p>${timeline(H, p, st.value)}`; };
    const box = f.querySelector("[data-pick]");
    const pickPaint = rows => {
      box.innerHTML = rows.length ? `<label class="lv-check"><input type="checkbox" data-all checked><span>${T("Tümünü seç")} (${rows.length})</span></label>
        <div class="lv-pick-list">${rows.map(r => `<label class="lv-check"><input type="checkbox" data-id="${esc(r.id)}" checked><span>${esc(r.tag || r.name || "—")}${r.sub ? ` <small class="lv-muted">${esc(r.sub)}</small>` : ""}</span></label>`).join("")}</div>`
        : `<p class="lv-muted">${T("Bu işletmede protokole uygun dişi yok (gebe ve aktif protokolde olanlar hariç).")}</p>`;
      box.querySelector("[data-all]")?.addEventListener("change", e => box.querySelectorAll("[data-id]").forEach(c => c.checked = e.target.checked));
    };
    const loadAnimals = async () => {
      if (!box) return;
      const farm = f.querySelector("[name=farm]")?.value; if (!farm) { box.innerHTML = ""; return; }
      box.innerHTML = `<p class="lv-muted">${T("Yükleniyor…")}</p>`;
      const p = cur(), all = [];
      try {
        for (let off = 0; off < 3000; off += 200) { const r = await get({view: "animals", farm, status: "aktif", limit: 200, offset: off}); all.push(...r.animals); if (all.length >= r.total || !r.animals.length) break; }
      } catch (e) { box.innerHTML = `<p class="lv-err">${esc(e.message)}</p>`; return; }
      pickPaint(all.filter(x => x.sex === "D" && (!p.species.length || p.species.includes(x.species)) && !/Gebe/.test(x.flags?.repro || ""))
        .map(x => ({id: x.id, tag: x.tag, name: x.name, sub: [x.grp, T(x.flags?.repro || "")].filter(Boolean).join(" · ")})));
    };
    sel.addEventListener("change", () => { paint(); loadAnimals(); }); st.addEventListener("change", paint);
    f.querySelector("[name=farm]")?.addEventListener("change", loadAnimals);
    paint(); loadAnimals();
  }});
}

/** Üreme sekmesi üst bölümü: bugünkü adımlar, aktif protokoller, protokol kataloğu. */
export async function mountProtocols(box, H) {
  const {T, esc, fmtD, chip, toast, post, canWrite} = H;
  box.innerHTML = `<section class="lv-card lr-card"><p class="lv-muted lv-pad">${T("Yükleniyor…")}</p></section>`;
  let d;
  try { d = await load(H); } catch (e) { box.innerHTML = `<section class="lv-card"><p class="lv-err">${esc(e.message)}</p></section>`; return; }
  const t = todayStr(), tomorrow = add(t, 1);
  const active = d.runs.filter(r => r.status === "aktif");
  const due = active.filter(r => r.next && r.next.due <= tomorrow).sort((a, b) => (a.next.due + (a.next.hour || "99")).localeCompare(b.next.due + (b.next.hour || "99")));
  const late = active.filter(r => r.next?.late).length, todayN = active.filter(r => r.next?.due === t).length;
  const byGroup = Object.fromEntries(GROUPS.map(([k]) => [k, []]));
  d.protocols.forEach(p => (byGroup[GROUP(p)] ||= []).push(p));
  box.innerHTML = `<section class="lv-card lr-card">
    <header><h2>${T("Senkronizasyon ve üreme protokolleri")}</h2>${canWrite ? `<button type="button" class="button primary" data-lr-enroll>${T("Protokole al")}</button>` : ""}</header>
    <div class="lr-kpis"><div><b>${active.length}</b><span>${T("Aktif protokol")}</span></div><div class="${todayN ? "now" : ""}"><b>${todayN}</b><span>${T("Bugün yapılacak")}</span></div>
      <div class="${late ? "late" : ""}"><b>${late}</b><span>${T("Geciken adım")}</span></div><div><b>${d.protocols.length}</b><span>${T("Hazır + klinik protokol")}</span></div></div>
    <p class="lv-muted lr-hint">${T("Her adım gün ve saatiyle İş listesine düşer; o gün sabah ve saatinden 2 saat önce zil ve telefon bildirimi gelir. Yapıldı dediğinizde sıradaki adım otomatik açılır.")}</p>
    <h3 class="lr-h">${T("Bugün ve yarın")}</h3>
    ${due.length ? `<div class="lr-due">${due.slice(0, 40).map(r => `<div class="lr-row ${r.next.late ? "late" : r.next.due === t ? "now" : ""}">
        <i>${svg(r.next.kind || "")}</i><div class="lr-main"><a href="#buyukbas/hayvan/${esc(r.animal_id)}"><b>${esc(r.tag || r.aname || "—")}</b></a> <small>${esc(r.farm)}</small>
        <span>${T((r.next.title))}</span><small>${T((r.name))} · ${r.doneCount + 1}/${r.total}</small></div>
        <div class="lr-when"><b>${r.next.due === t ? T("Bugün") : r.next.due === tomorrow ? T("Yarın") : fmtD(r.next.due)}</b>${r.next.hour ? `<span>${esc(r.next.hour)}</span>` : ""}${r.next.late ? chip(T("gecikti"), "danger") : ""}</div>
        ${canWrite ? `<div class="lr-act"><button type="button" class="button small primary" data-done="${esc(r.id)}:${r.next.idx}">${T("Yapıldı")}</button><button type="button" class="button small" data-skip="${esc(r.id)}:${r.next.idx}">${T("Atla")}</button></div>` : ""}</div>`).join("")}</div>`
      : `<p class="lv-muted lv-pad">${T("Bugün ve yarın için protokol adımı yok.")}</p>`}
    ${active.length ? `<details class="lr-more"><summary>${T("Aktif protokoller")} (${active.length})</summary><div class="lv-table-wrap"><table class="lv-table"><thead><tr><th>${T("Küpe")}</th><th>${T("İşletme")}</th><th>${T("Protokol")}</th><th>${T("İlerleme")}</th><th>${T("Sıradaki adım")}</th><th></th></tr></thead><tbody>
      ${active.map(r => `<tr><td><a href="#buyukbas/hayvan/${esc(r.animal_id)}">${esc(r.tag || r.aname || "—")}</a></td><td>${esc(r.farm)}</td><td>${T((r.name))}</td>
        <td><span class="lr-bar" style="--p:${Math.round(100 * r.doneCount / Math.max(1, r.total))}%"><i></i></span> ${r.doneCount}/${r.total}</td>
        <td>${r.next ? `${T((r.next.title))} · ${fmtD(r.next.due)}${r.next.hour ? " " + esc(r.next.hour) : ""} ${r.next.late ? chip(T("gecikti"), "danger") : ""}` : "—"}</td>
        <td>${canWrite ? `<button type="button" class="lv-link" data-cancel="${esc(r.id)}">${T("İptal")}</button>` : ""}</td></tr>`).join("")}</tbody></table></div></details>` : ""}
    <h3 class="lr-h">${T("Protokol kataloğu")}</h3>
    ${GROUPS.filter(([k]) => byGroup[k]?.length).map(([k, label]) => `<div class="lr-group"><h4>${T(label)}</h4><div class="lr-protos">${byGroup[k].map(p => `<article class="lr-proto">
      <header><b>${T((p.name))}</b>${p.builtin ? chip(T("Hazır")) : chip(T("Klinik"), "ok")}</header><p class="lv-muted">${T((p.purpose || ""))}</p>${timeline(H, p, "")}
      ${canWrite ? `<button type="button" class="button small" data-lr-start="${esc(p.id)}">${T("Bu protokolü başlat")}</button>` : ""}</article>`).join("")}</div></div>`).join("")}
    <p class="lv-muted lr-hint">${T("İlaç dozları ürün prospektüsüne göre hekim tarafından belirlenir; saatler önerilen uygulama saatleridir ve klinik ayarına göre değiştirilebilir.")}</p>
  </section>`;
  const again = () => mountProtocols(box, H);
  box.querySelector("[data-lr-enroll]")?.addEventListener("click", () => enrollDialog(H));
  box.querySelectorAll("[data-lr-start]").forEach(b => b.onclick = () => enrollDialog(H, {protocol: b.dataset.lrStart}));
  const step = async (b, val, skip) => {
    const [run, idx] = val.split(":"), r = d.runs.find(x => x.id === run);
    if (!r) return;
    b.disabled = true;
    try { await doStep(H, r, +idx, {skip, done: () => { cache = null; again(); }}); } catch { /* bildirildi */ } finally { b.disabled = false; }
  };
  box.querySelectorAll("[data-done]").forEach(b => b.onclick = () => step(b, b.dataset.done, false));
  box.querySelectorAll("[data-skip]").forEach(b => b.onclick = () => step(b, b.dataset.skip, true));
  box.querySelectorAll("[data-cancel]").forEach(b => b.onclick = async () => {
    if (b.dataset.sure !== "1") { b.dataset.sure = "1"; b.textContent = T("Emin misiniz?"); return; }
    try { await post({op: "herd.run.cancel", run: b.dataset.cancel, reason: "Üreme sekmesinden iptal"}); cache = null; toast(T("Protokol iptal edildi.")); again(); } catch (e) { toast(e.message, true); }
  });
}

/** Hayvan kartı › Üreme: bu hayvanın protokolleri (zaman çizelgesi) + Protokole al. */
export async function mountAnimal(box, H, animal) {
  const {T, esc, chip, canWrite, post, toast} = H;
  let d;
  try { d = await load(H, animal.id); } catch (e) { box.innerHTML = ""; return; }
  const runs = d.runs;
  box.innerHTML = `<section class="lv-card lr-card"><header><h2>${T("Senkronizasyon / protokol")}</h2>${canWrite && animal.sex === "D" && animal.status === "aktif" ? `<button type="button" class="button small primary" data-lr-one>${T("Protokole al")}</button>` : ""}</header>
    ${runs.length ? runs.map(r => `<div class="lr-run"><div class="lr-run-h"><b>${T((r.name))}</b>${r.status === "aktif" ? chip(`${r.doneCount}/${r.total}`, r.next?.late ? "danger" : "") : chip(T(r.status === "tamam" ? "Tamamlandı" : "İptal"), r.status === "tamam" ? "ok" : "")}</div>
      ${timeline(H, {steps: r.steps}, r.start)}
      ${canWrite && r.status === "aktif" && r.next ? `<div class="lr-act"><button type="button" class="button small primary" data-done="${esc(r.id)}:${r.next.idx}">${T("Yapıldı")}: ${T((r.next.title))}</button></div>` : ""}</div>`).join("")
      : `<p class="lv-muted lv-pad">${T("Bu hayvan için protokol yok. Ovsynch, CIDR, PRID, kulak implantı veya sünger başlatabilirsiniz.")}</p>`}</section>`;
  box.querySelector("[data-lr-one]")?.addEventListener("click", () => enrollDialog(H, {animal}));
  box.querySelectorAll("[data-done]").forEach(b => b.onclick = async () => {
    const [run, idx] = b.dataset.done.split(":"), r = runs.find(x => x.id === run);
    if (!r) return; b.disabled = true;
    try { await doStep(H, {...r, aname: animal.name, tag: animal.tag}, +idx, {done: () => { cache = null; H.render(); }}); } catch { /* bildirildi */ } finally { b.disabled = false; }
  });
}
