// Ayarlar › Bildirimler › E-posta ayarları: bayi yöneticisine giden klinik e-postalarının tür tür izni.
// Her tür: Anında · Günlük özet · Kapalı. Önemli e-postalar kilitli (her zaman anında). Uygulama bildirimlerini etkilemez.
const GROUPS = [
  ["Randevular", ["appointmentsNew", "appointmentsChanged", "appointmentsUpcoming", "webBooking"]],
  ["Hasta takibi", ["vaccines", "stays", "labs", "homecare", "homeVisits"]],
  ["Stok", ["stockCritical", "stockExpiry"]],
  ["Size özel ve diğer", ["personal", "other"]],
];
const MODES = [["instant", "Anında"], ["digest", "Günlük özet"], ["off", "Kapalı"]];
const CSS = `.mp-page{display:grid;gap:14px;min-width:0;max-width:980px;--mp-ok:#15803d;--mp-ok-bg:#dcfce7;--mp-dig:#1d4ed8;--mp-dig-bg:#dbeafe;--mp-off:#6b7280;--mp-off-bg:rgba(107,114,128,.12);--mp-lock:#b45309;--mp-lock-bg:#fef3c7}
body[data-clinic-palette=nebula] .mp-page,:root[data-theme=dark] .mp-page{--mp-ok:#4ade80;--mp-ok-bg:rgba(74,222,128,.14);--mp-dig:#93c5fd;--mp-dig-bg:rgba(147,197,253,.14);--mp-off:#9ca3af;--mp-off-bg:rgba(156,163,175,.14);--mp-lock:#fbbf24;--mp-lock-bg:rgba(251,191,36,.14)}
.mp-card{border:1px solid var(--line,#d9e1ea);border-radius:16px;background:var(--paper,#fff);padding:16px 18px;min-width:0}
.mp-card h2{margin:0 0 4px;font-size:1.05rem}.mp-card>p{margin:0 0 12px;color:var(--muted,#64748b);font-size:.9rem}
.mp-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.mp-stat{border-radius:14px;padding:12px 14px;display:grid;gap:2px}.mp-stat b{font-size:1.5rem;line-height:1.1}.mp-stat span{font-size:.82rem}.mp-stat small{font-size:.78rem;font-weight:700;opacity:.85}
.mp-stat.ok{background:var(--mp-ok-bg);color:var(--mp-ok)}.mp-stat.dig{background:var(--mp-dig-bg);color:var(--mp-dig)}.mp-stat.off{background:var(--mp-off-bg);color:var(--mp-off)}.mp-stat.lock{background:var(--mp-lock-bg);color:var(--mp-lock)}
.mp-presets{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.mp-btn{font:inherit;cursor:pointer;border-radius:10px;border:1px solid var(--line,#d9e1ea);background:var(--paper,#fff);color:inherit;padding:8px 14px;min-height:38px;line-height:1.2}
.mp-btn:hover{border-color:var(--theme-primary,#0e7490)}.mp-btn.primary{background:var(--theme-primary,#0e7490);border-color:var(--theme-primary,#0e7490);color:#fff;font-weight:600}
.mp-btn:disabled{opacity:.55;cursor:not-allowed}
.mp-btn:focus-visible,.mp-seg input:focus-visible+span,.mp-page select:focus-visible,.mp-switch input:focus-visible+i{outline:2px solid var(--theme-primary,#0e7490);outline-offset:2px}
.mp-row{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px 16px;align-items:center;padding:12px 0;border-top:1px solid var(--line,#e5e7eb)}
.mp-row:first-of-type{border-top:0}.mp-row strong{display:block;font-weight:600}.mp-row small{display:block;color:var(--muted,#64748b);margin-top:2px}
.mp-seg{display:inline-flex;border:1px solid var(--line,#d9e1ea);border-radius:12px;padding:3px;gap:2px;background:var(--mp-off-bg)}
.mp-seg label{position:relative;cursor:pointer}.mp-seg input{position:absolute;opacity:0;pointer-events:none}
.mp-seg span{display:block;padding:7px 12px;border-radius:9px;font-size:.86rem;white-space:nowrap;color:var(--muted,#475569)}
.mp-seg input:checked+span{background:var(--paper,#fff);box-shadow:0 1px 3px rgba(15,23,42,.18);font-weight:600}
.mp-seg input[value=instant]:checked+span{color:var(--mp-ok)}.mp-seg input[value=digest]:checked+span{color:var(--mp-dig)}.mp-seg input[value=off]:checked+span{color:var(--mp-off)}
.mp-seg input:disabled+span{opacity:.4;cursor:not-allowed}
.mp-lock-list{display:grid;gap:8px;margin:0;padding:0;list-style:none}
.mp-lock-list li{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:10px;align-items:center;padding:10px 12px;border-radius:12px;background:var(--mp-lock-bg)}
.mp-lock-list li small{display:block;color:var(--muted,#64748b)}.mp-lock-list em{font-style:normal;font-size:.78rem;font-weight:700;color:var(--mp-lock);white-space:nowrap}
.mp-time{display:flex;flex-wrap:wrap;gap:12px 18px;align-items:center}.mp-time label{display:grid;gap:4px;font-size:.86rem}
.mp-time select,.mp-time input[type=time]{font:inherit;min-height:38px;border-radius:10px;border:1px solid var(--line,#d9e1ea);background:var(--paper,#fff);color:inherit;padding:6px 10px}
.mp-switch{display:flex!important;grid-auto-flow:column;align-items:center;gap:10px!important;cursor:pointer}.mp-switch input{position:absolute;opacity:0}
.mp-switch i{width:42px;height:24px;border-radius:99px;background:var(--mp-off-bg);border:1px solid var(--line,#d9e1ea);position:relative;flex:none;transition:background .2s}
.mp-switch i::after{content:"";position:absolute;top:2px;left:2px;width:18px;height:18px;border-radius:50%;background:var(--paper,#fff);box-shadow:0 1px 2px rgba(0,0,0,.3);transition:transform .2s}
.mp-switch input:checked+i{background:var(--theme-primary,#0e7490)}.mp-switch input:checked+i::after{transform:translateX(18px)}
.mp-bar{position:sticky;bottom:0;z-index:3;display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;padding:12px 16px;border-radius:14px;border:1px solid var(--line,#d9e1ea);background:var(--paper,#fff);box-shadow:0 -6px 18px rgba(15,23,42,.08)}
.mp-bar p{margin:0;font-size:.88rem;color:var(--muted,#64748b)}.mp-bar p.dirty{color:var(--mp-lock);font-weight:600}
.mp-note{font-size:.84rem;color:var(--muted,#64748b);margin:10px 0 0}
@media (max-width:640px){.mp-card{padding:14px}.mp-row{grid-template-columns:minmax(0,1fr)}.mp-seg{width:100%}.mp-seg label{flex:1}.mp-seg span{text-align:center;padding:8px 6px}}
@media (prefers-reduced-motion:reduce){.mp-switch i,.mp-switch i::after{transition:none}}`;

function el(tag, text = "", props = {}) {
  const n = document.createElement(tag);
  if (text) n.textContent = text;
  Object.assign(n, props);
  return n;
}

const HOURS = [];
for (let h = 0; h < 24; h++) for (const m of ["00", "30"]) HOURS.push(String(h).padStart(2, "0") + ":" + m);

export async function mountMailPrefs(target, opsFetch, scope) {
  if (!document.getElementById("mp-style")) document.head.append(el("style", CSS, {id: "mp-style"}));
  const page = el("section", "", {className: "mp-page"});
  target.append(page);
  let data;
  try {
    data = await opsFetch("/api/ops/mail-prefs");
  } catch (error) {
    page.append(el("p", error.message, {className: "suite-status"}));
    return;
  }
  const state = {cats: Object.fromEntries(data.categories.map(c => [c.key, c.mode])), digestAt: data.digestAt, window: {...data.window},
    boss: {...(data.boss || {on: true, at: "20:00"})}};
  let saved = JSON.stringify(state);
  let justSaved = false;
  const byKey = Object.fromEntries(data.categories.map(c => [c.key, c]));

  // Özet kartı
  const summary = el("div", "", {className: "mp-card"});
  summary.append(el("h2", "E-posta ayarları"),
    el("p", "Bayi yöneticisine giden klinik e-postalarını tür tür yönetin: anında gelsin, günde bir kez özet olarak gelsin veya hiç gelmesin. Önemli e-postalar her zaman anında gelir. Uygulama ve zil bildirimleri bu ayardan etkilenmez."));
  const stats = el("div", "", {className: "mp-stats"});
  const presets = el("div", "", {className: "mp-presets"});
  const preset = (text, fn) => {
    const b = el("button", text, {type: "button", className: "mp-btn"});
    b.addEventListener("click", () => { for (const c of data.categories) state.cats[c.key] = fn(c); render(); });
    presets.append(b);
  };
  preset("Hepsi anında", () => "instant");
  preset("Hepsi günlük özet", c => c.digest ? "digest" : "instant");
  preset("Randevular anında, kalanı özet", c => c.key.startsWith("appointments") || c.key === "webBooking" || c.key === "personal" ? "instant" : (c.digest ? "digest" : "instant"));
  preset("Yalnız önemliler", () => "off");
  summary.append(stats, presets);

  // Türler
  const cards = GROUPS.map(([title, keys]) => {
    const card = el("div", "", {className: "mp-card"});
    card.append(el("h2", title));
    for (const key of keys) {
      const c = byKey[key];
      if (!c) continue;
      const row = el("div", "", {className: "mp-row"});
      const text = el("div");
      text.append(el("strong", c.label), el("small", c.text));
      const seg = el("div", "", {className: "mp-seg", role: "radiogroup"});
      seg.setAttribute("aria-label", c.label);
      for (const [mode, label] of MODES) {
        const l = el("label");
        const input = el("input", "", {type: "radio", name: "mp-" + key, value: mode, disabled: mode === "digest" && !c.digest});
        input.addEventListener("change", () => { state.cats[key] = mode; render(); });
        l.append(input, el("span", label));
        if (mode === "digest" && !c.digest) l.title = "Bu tür günlük özete eklenemez";
        seg.append(l);
      }
      row.append(text, seg);
      card.append(row);
    }
    return card;
  });

  // Saatler
  const timing = el("div", "", {className: "mp-card"});
  timing.append(el("h2", "Saatler"), el("p", "Günlük özetin geleceği saat ve anında e-postaların gönderilebileceği saat aralığı (Türkiye saati)."));
  const timeRow = el("div", "", {className: "mp-time"});
  const digestLabel = el("label", "Günlük özet saati");
  const digestSel = el("select", "", {name: "digestAt"});
  digestSel.append(...HOURS.map(h => el("option", h, {value: h})));
  if (!HOURS.includes(state.digestAt)) digestSel.prepend(el("option", state.digestAt, {value: state.digestAt}));
  digestSel.addEventListener("change", () => { state.digestAt = digestSel.value; render(); });
  digestLabel.append(digestSel);
  const sw = el("label", "", {className: "mp-switch"});
  const swInput = el("input", "", {type: "checkbox"});
  swInput.addEventListener("change", () => { state.window.on = swInput.checked; render(); });
  sw.append(swInput, el("i"), el("span", "Anında e-postaları yalnız şu saatlerde gönder"));
  const from = el("input", "", {type: "time", step: 300});
  const to = el("input", "", {type: "time", step: 300});
  from.addEventListener("change", () => { state.window.from = from.value || state.window.from; render(); });
  to.addEventListener("change", () => { state.window.to = to.value || state.window.to; render(); });
  const fromL = el("label", "Başlangıç"); fromL.append(from);
  const toL = el("label", "Bitiş"); toL.append(to);
  timeRow.append(digestLabel, sw, fromL, toL);
  const windowNote = el("p", "", {className: "mp-note"});
  timing.append(timeRow, windowNote);

  // Günlük patron raporu: o günün Patron Ekranı verisi şube şube, seçilen saatte tek e-posta.
  const boss = el("div", "", {className: "mp-card"});
  boss.append(el("h2", "Günlük patron raporu"),
    el("p", "Her gün seçtiğiniz saatte o günün Patron Ekranı özeti e-postayla gelir: ciro ve tahsilat, ödeme yöntemleri, randevular, kasalar, ekip, sıramatik, aşı paketleri ve uyarılar. Önce tüm klinik toplamı, ardından her şube ayrı ayrı yazılır."));
  const bossRow = el("div", "", {className: "mp-time"});
  const bossSw = el("label", "", {className: "mp-switch"});
  const bossOn = el("input", "", {type: "checkbox", name: "bossOn"});
  bossOn.addEventListener("change", () => { state.boss.on = bossOn.checked; render(); });
  bossSw.append(bossOn, el("i"), el("span", "Günlük patron raporunu gönder"));
  const bossLabel = el("label", "Gönderim saati");
  const bossSel = el("select", "", {name: "bossAt"});
  bossSel.append(...HOURS.map(h => el("option", h, {value: h})));
  if (!HOURS.includes(state.boss.at)) bossSel.prepend(el("option", state.boss.at, {value: state.boss.at}));
  bossSel.addEventListener("change", () => { state.boss.at = bossSel.value; render(); });
  bossLabel.append(bossSel);
  bossRow.append(bossSw, bossLabel);
  const bossNote = el("p", "", {className: "mp-note"});
  boss.append(bossRow, bossNote);

  // Önemliler (kilitli)
  const important = el("div", "", {className: "mp-card"});
  important.append(el("h2", "Önemli e-postalar"), el("p", "Bunlar kapatılamaz, saat sınırına takılmaz ve her zaman anında gelir."));
  const list = el("ul", "", {className: "mp-lock-list"});
  for (const r of data.important) {
    const li = el("li");
    const t = el("div");
    t.append(el("strong", r.label), el("small", r.text));
    li.append(el("span", "🔒", {ariaHidden: "true"}), t, el("em", "Her zaman açık"));
    list.append(li);
  }
  important.append(list);

  // Kaydet çubuğu
  const bar = el("div", "", {className: "mp-bar"});
  const info = el("p", "", {role: "status"});
  const reset = el("button", "Değişiklikleri geri al", {type: "button", className: "mp-btn"});
  const save = el("button", "Kaydet", {type: "button", className: "mp-btn primary"});
  const actions = el("div", "", {className: "mp-presets"});
  actions.style.marginTop = "0";
  actions.append(reset, save);
  bar.append(info, actions);
  reset.addEventListener("click", () => { Object.assign(state, JSON.parse(saved)); render(); });
  save.addEventListener("click", async () => {
    if (state.window.on && state.window.from === state.window.to) { info.textContent = "Başlangıç ve bitiş saati aynı olamaz."; return; }
    save.disabled = true;
    info.textContent = "Kaydediliyor…";
    try {
      const result = await opsFetch("/api/ops/mail-prefs", state, scope);
      data.pendingDigest = result.pendingDigest;
      state.cats = Object.fromEntries(result.categories.map(c => [c.key, c.mode]));
      state.digestAt = result.digestAt; state.window = {...result.window};
      if (result.boss) state.boss = {...result.boss};
      if ("bossAvailable" in result) data.bossAvailable = result.bossAvailable;
      saved = JSON.stringify(state);
      justSaved = true;
      render();
      info.textContent = "E-posta ayarları kaydedildi.";
    } catch (error) {
      info.textContent = error.message;
      save.disabled = false;
    }
  });

  page.append(summary, ...cards, timing, boss, important, bar);

  function render() {
    for (const c of data.categories) {
      for (const input of page.querySelectorAll(`input[name="mp-${c.key}"]`)) input.checked = input.value === state.cats[c.key];
    }
    digestSel.value = state.digestAt;
    swInput.checked = !!state.window.on;
    from.value = state.window.from; to.value = state.window.to;
    from.disabled = to.disabled = !state.window.on;
    bossOn.checked = !!state.boss.on;
    bossSel.value = state.boss.at;
    bossSel.disabled = !state.boss.on;
    if (data.bossAvailable === false) bossNote.replaceChildren(el("span", "Patron Ekranı paketinizde kapalı olduğu için rapor gönderilmez."));
    else if (state.boss.on) bossNote.replaceChildren(el("span", "Rapor her gün şu saatte bayi yöneticisinin bildirim e-posta adresine gönderilir:"), el("b", " " + state.boss.at));
    else bossNote.replaceChildren(el("span", "Günlük patron raporu kapalı."));
    const count = mode => Object.values(state.cats).filter(m => m === mode).length;
    const digestOn = count("digest") > 0;
    digestSel.disabled = !digestOn;
    // Sözlükle çevrilebilmesi için sabit cümle ile saat değeri ayrı düğümlerde.
    if (state.window.on) windowNote.replaceChildren(el("span", "Anında e-postalar yalnız seçilen saatler arasında gönderilir; dışında oluşanlar kaybolmaz, başlangıç saatinde gönderilir."), el("b", " " + state.window.from + "–" + state.window.to));
    else windowNote.replaceChildren(el("span", "Anında e-postalar günün her saatinde gönderilir."));
    stats.replaceChildren(
      stat("ok", count("instant"), "Anında gelen tür"),
      stat("dig", count("digest"), "Günlük özette", digestOn ? state.digestAt : ""),
      stat("off", count("off"), "Kapalı tür"),
      stat("lock", data.important.length, "Önemli · her zaman açık"),
    );
    const dirty = JSON.stringify(state) !== saved;
    save.disabled = !dirty;
    reset.disabled = !dirty;
    if (dirty) { justSaved = false; info.textContent = "Kaydedilmemiş değişiklikler var."; info.className = "dirty"; }
    else {
      info.className = "";
      if (!justSaved) {
        if (data.pendingDigest > 0) info.replaceChildren(el("span", "Bir sonraki günlük özette bekleyen bildirim:"), el("b", " " + data.pendingDigest));
        else info.replaceChildren(el("span", "Ayarlar güncel."));
      }
    }
  }
  function stat(cls, value, label, extra = "") {
    const s = el("div", "", {className: "mp-stat " + cls});
    s.append(el("b", String(value)), el("span", label));
    if (extra) s.append(el("small", extra));
    return s;
  }
  render();
}
