// Yıl Özeti: Genel Bakış'ta 1 Aralık – 31 Ocak arası hareketli afiş + tam ekran hikâye oynatıcı.
// Veri, bayinin kendi yılından sunucuda arşiv dahil hesaplanır (/api/clinic/business-report); bayi yöneticisinde tüm şubeler.
// "Sesli izle": özgün Web Audio müziği + arayüz dilinde seslendirme; "Sessiz izle": yalnız görüntü. Yenilikler slaydı yerleşik
// yıl listesi + yönetimin o yıl yayımladığı sürüm notlarından (/api/ops/releases?year=) oluşur; her yıl kendiliğinden yenilenir.

const RM = typeof matchMedia === "function" && matchMedia("(prefers-reduced-motion: reduce)").matches;
const esc = s => String(s ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));
const pad = n => String(n).padStart(2, "0");
const iso = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const DUR = 7000;
// api.tr çıktısı HTML için kaçışlıdır; seslendirme ve öznitelikler için düz metne çevrilir.
const un = s => String(s ?? "").replace(/&(amp|lt|gt|quot|#39);/g, (_, c) => ({amp: "&", lt: "<", gt: ">", quot: '"', "#39": "'"}[c]));

/** Gösterim dönemi: Aralık'ta bu yıl (bugüne kadar), Ocak'ta geçen yıl (tam yıl); diğer aylarda null. */
export function season(now = new Date()) {
  const m = now.getMonth(), y = now.getFullYear();
  if (m === 11) return {year: y, from: `${y}-01-01`, to: iso(now)};
  if (m === 0) return {year: y - 1, from: `${y - 1}-01-01`, to: `${y - 1}-12-31`};
  return null;
}

const P = {
  paw: '<circle cx="5.5" cy="10" r="2"/><circle cx="9" cy="5.5" r="2"/><circle cx="15" cy="5.5" r="2"/><circle cx="18.5" cy="10" r="2"/><path d="M12 11c-3 0-6 4.5-6 7a2.5 2.5 0 0 0 3.5 2.2c1.6-.6 3.4-.6 5 0A2.5 2.5 0 0 0 18 18c0-2.5-3-7-6-7z"/>',
  users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.8c1.8.7 3 2.4 3.5 5.2"/>',
  calendar: '<rect x="3" y="4.5" width="18" height="16" rx="2.5"/><path d="M3 9.5h18M8 2.5v4M16 2.5v4M8 14h2M14 14h2M8 17.5h2"/>',
  syringe: '<path d="m18 2 4 4M15 5l4 4M17 7l-9.5 9.5L4 18l1.5-3.5L15 5M10 10l2 2M7.5 12.5l2 2M2 22l2.5-2.5"/>',
  chart: '<path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 5-6"/>',
  trophy: '<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0V4zM7 6H4a3 3 0 0 0 3 4M17 6h3a3 3 0 0 1-3 4"/>',
  sparkle: '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>',
  heart: '<path d="M12 20s-7.5-4.6-9-9.2C1.8 7 4.2 4 7.3 4c2 0 3.6 1.1 4.7 2.8C13.1 5.1 14.7 4 16.7 4c3.1 0 5.5 3 4.3 6.8-1.5 4.6-9 9.2-9 9.2z"/>',
  stetho: '<path d="M5 3v6a5 5 0 0 0 10 0V3M5 3H3.5M15 3h1.5M10 14v2a5 5 0 0 0 10 0v-2"/><circle cx="20" cy="11" r="2"/>',
  cow: '<path d="M6 8c-2 0-3.5-1.5-3.5-3M18 8c2 0 3.5-1.5 3.5-3M7 8h10l1 5c.3 1.7-.3 3.4-1.6 4.5L15 19H9l-1.4-1.5C6.3 16.4 5.7 14.7 6 13z"/><path d="M9.5 11h.01M14.5 11h.01M10 15.5h.01M14 15.5h.01"/>',
  mic: '<rect x="9" y="2.5" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3.5"/>',
  box: '<path d="M3 7.5 12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5 12 12l9-4.5M12 12v9"/>',
  cash: '<rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.8"/><path d="M6 9.5v5M18 9.5v5"/>',
  globe: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.6 2.6 3.8 5.6 3.8 9s-1.2 6.4-3.8 9c-2.6-2.6-3.8-5.6-3.8-9S9.4 5.6 12 3z"/>',
  phone: '<rect x="6.5" y="2.5" width="11" height="19" rx="2.5"/><path d="M10.5 18.5h3"/>',
  shield: '<path d="M12 2.8 4.5 5.6v6c0 4.6 3.2 8 7.5 9.6 4.3-1.6 7.5-5 7.5-9.6v-6z"/><path d="m8.8 12 2.2 2.2 4.4-4.4"/>',
  scan: '<path d="M3 8V5a2 2 0 0 1 2-2h3M16 3h3a2 2 0 0 1 2 2v3M21 16v3a2 2 0 0 1-2 2h-3M8 21H5a2 2 0 0 1-2-2v-3M7 12h10"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
  star: '<path d="m12 3 2.7 5.6 6.1.8-4.5 4.2 1.1 6.1L12 16.8l-5.4 2.9 1.1-6.1-4.5-4.2 6.1-.8z"/>',
  play: '<path d="M8 5.5v13l10.5-6.5z" fill="currentColor"/>',
  pause: '<path d="M8 5v14M16 5v14"/>',
  x: '<path d="M6 6l12 12M18 6 6 18"/>',
  vol: '<path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4z"/><path d="M15.5 9a4 4 0 0 1 0 6M18 6.5a7.5 7.5 0 0 1 0 11"/>',
  mute: '<path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4z"/><path d="m16 9.5 5 5M21 9.5l-5 5"/>',
  replay: '<path d="M4 12a8 8 0 1 0 2.4-5.7L4 8.5"/><path d="M4 4v4.5h4.5"/>',
  left: '<path d="m15 5-7 7 7 7"/>',
  right: '<path d="m9 5 7 7-7 7"/>',
};
const ic = (n, s = 22) => `<svg viewBox="0 0 24 24" width="${s}" height="${s}" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${P[n] || ""}</svg>`;

// Yerleşik yıl yenilikleri. Yeni yıllar için ayrıca yönetim panelindeki sürüm notları kullanılır (kod değişmeden yenilenir).
const HIGHLIGHTS = {
  2026: [
    ["mic", "Muayene Asistanı", "Konuşmayı dinleyip SOAP notu, kalemler ve hasta sahibi özeti hazırlar."],
    ["cow", "Büyükbaş, koyun ve keçi modülü", "Sürü, üreme, süt, besi, mera haritası ve hedefli rasyon hazırlayıcı."],
    ["chart", "Yeni Raporlar merkezi", "Kâr / zarar, şube ayrımı ve hareketli grafiklerle işletme analizi."],
    ["scan", "Barkodlu satış ve faturadan stok", "Kamerayla barkod okuma; PDF veya fotoğraftan otomatik stok girişi."],
    ["cash", "Çoklu kasa ve vade defteri", "Şube kasaları, gün sonu sayımı, senet / çek ve vadesi yaklaşan uyarıları."],
    ["clock", "Sıramatik ve Patron ekranı", "Bekleme salonu sırası ve yöneticiye tek bakışta günlük özet."],
    ["phone", "Hasta sahibi uygulaması", "Aşı takvimi, randevu, anı fotoğrafları ve evde hizmet talebi."],
    ["globe", "Klinik web sitesi ve özel alan adı", "Hazır temalar, online randevu ve kendi alan adınızla yayın."],
    ["syringe", "Aşı paketleri ve akıllı aşı takibi", "Peşin paket satışı, dozdan düşme ve otomatik sonraki aşı."],
    ["shield", "Güvenlik ve uyum", "Ekip için iki adımlı doğrulama, İYS onayları, dijital onam ve imza kaydı."],
  ],
};

const VOICE = {tr: "tr-TR", en: "en-US", de: "de-DE", es: "es-ES", fa: "fa-IR", fr: "fr-FR", id: "id-ID", it: "it-IT", ja: "ja-JP", ko: "ko-KR", nl: "nl-NL", pt: "pt-PT", ru: "ru-RU", zh: "zh-CN"};

/** Özgün, telifsiz arka plan müziği: yumuşak akor dokusu + çan arpeji (Web Audio, dosya yok). */
function music() {
  const A = window.AudioContext || window.webkitAudioContext;
  if (!A) return null;
  let ac;
  try { ac = new A(); } catch { return null; }
  const master = ac.createGain(); master.gain.value = 0; master.connect(ac.destination);
  const lp = ac.createBiquadFilter(); lp.type = "lowpass"; lp.frequency.value = 2200; lp.connect(master);
  const dl = ac.createDelay(); dl.delayTime.value = .36;
  const fb = ac.createGain(); fb.gain.value = .3; dl.connect(fb); fb.connect(dl); dl.connect(lp);
  const chords = [[50, 57, 62, 66], [47, 54, 59, 62], [43, 50, 55, 59], [45, 52, 57, 61]];
  const hz = m => 440 * 2 ** ((m - 69) / 12);
  const bar = 2.8;
  let step = 0, timer = 0, level = .55;
  const tone = (f, t, d, type, vol, dest) => {
    const o = ac.createOscillator(), g = ac.createGain();
    o.type = type; o.frequency.value = f;
    g.gain.setValueAtTime(0, t); g.gain.linearRampToValueAtTime(vol, t + Math.min(.5, d / 3)); g.gain.exponentialRampToValueAtTime(.0001, t + d);
    o.connect(g); g.connect(dest); o.start(t); o.stop(t + d + .05);
  };
  const tick = () => {
    if (ac.state !== "running") return;
    const t = ac.currentTime + .05, c = chords[step % chords.length];
    c.forEach(m => tone(hz(m), t, bar * 1.15, "triangle", .035, lp));
    tone(hz(c[0] - 12), t, bar, "sine", .08, lp);
    [c[1] + 12, c[2] + 12, c[3] + 12, c[2] + 12, c[1] + 24, c[3] + 12, c[2] + 24, c[3] + 12].forEach((m, i) => {
      const at = t + i * bar / 8; tone(hz(m), at, .8, "sine", .03, lp); tone(hz(m), at, .8, "sine", .016, dl);
    });
    step++;
  };
  return {
    start() { ac.resume().catch(() => {}); tick(); timer = setInterval(tick, bar * 1000); master.gain.setTargetAtTime(level, ac.currentTime, .9); },
    duck(on) { level = on ? .2 : .55; master.gain.setTargetAtTime(level, ac.currentTime, .35); },
    pause() { ac.suspend().catch(() => {}); },
    resume() { ac.resume().catch(() => {}); },
    stop() { clearInterval(timer); try { master.gain.setTargetAtTime(0, ac.currentTime, .25); } catch {} setTimeout(() => ac.close().catch(() => {}), 900); },
  };
}

function storeKey(api, year) { return `vz-yr-hide:${api.key || ""}:${year}`; }
function hidden(api, year) { try { return localStorage.getItem(storeKey(api, year)) === "1"; } catch { return false; } }

/** Genel Bakış afişi. root = ana içerik; aynı afiş iki kez eklenmez. */
export function mountYearBanner(root, api, opts = {}) {
  const per = opts.season || season();
  if (!root || !per || root.querySelector(".yr-banner") || hidden(api, per.year)) return null;
  const T = api.tr;
  const el = document.createElement("section");
  el.className = "yr-banner";
  el.setAttribute("aria-label", un(T("Yıl Özeti")));
  const digits = String(per.year).split("").map((d, i) => `<span style="--i:${i}">${d}</span>`).join("");
  el.innerHTML = `<div class="yr-b-aurora" aria-hidden="true"><i></i><i></i><i></i></div>
    <div class="yr-b-spark" aria-hidden="true">${Array.from({length: 14}, (_, i) => `<b style="--i:${i}"></b>`).join("")}</div>
    <div class="yr-b-year" aria-hidden="true">${digits}</div>
    <div class="yr-b-body">
      <span class="yr-b-kicker">${ic("sparkle", 15)} ${esc(per.year)} · ${T("YIL ÖZETİ")}</span>
      <h2>${T("{year} hikâyeniz hazır.").replace("{year}", per.year)}</h2>
      <p>${T("Hastalarınız, ekibiniz ve başarılarınızla dolu bir yılı 2 dakikalık bir hikâyede izleyin.")}</p>
      <div class="yr-b-chips" aria-hidden="true"><span>${ic("paw", 15)}</span><span>${ic("calendar", 15)}</span><span>${ic("syringe", 15)}</span><span>${ic("trophy", 15)}</span><span>${ic("sparkle", 15)}</span></div>
      <div class="yr-b-actions">
        <button type="button" class="yr-b-play" data-yr="sound">${ic("play", 16)} ${T("Sesli izle")}</button>
        <button type="button" class="yr-b-ghost" data-yr="silent">${ic("mute", 16)} ${T("Sessiz izle")}</button>
      </div>
    </div>
    <button type="button" class="yr-b-hide" data-yr="hide" aria-label="${(T("Gizle"))}" title="${(T("Gizle"))}">${ic("x", 16)}<span>${T("Gizle")}</span></button>`;
  el.addEventListener("click", e => {
    const b = e.target.closest("[data-yr]");
    if (!b) return;
    if (b.dataset.yr === "hide") {
      try { localStorage.setItem(storeKey(api, per.year), "1"); } catch {}
      el.classList.add("yr-out");
      setTimeout(() => el.remove(), RM ? 0 : 380);
      return;
    }
    openYearStory(api, {season: per, sound: b.dataset.yr === "sound", opener: b});
  });
  const anchor = root.querySelector(".clinic-urgent");
  anchor ? anchor.after(el) : root.prepend(el);
  return el;
}

function numberFmt(lang) {
  try { return new Intl.NumberFormat(lang); } catch { return new Intl.NumberFormat("tr"); }
}
function monthName(key, lang) {
  const [y, m] = String(key || "").split("-").map(Number);
  if (!y || !m) return "";
  try { return new Intl.DateTimeFormat(lang, {month: "long"}).format(new Date(y, m - 1, 15)); } catch { return key; }
}

/** Veriden slaytlar: her slayt {tone, html, say}. Verisi olmayan slayt atlanır. */
export function buildSlides(d, rel, api, per) {
  const T = api.tr, lang = (document.documentElement.lang || "tr").slice(0, 2);
  const nf = numberFmt(lang), n = v => nf.format(Math.round(v || 0));
  const money = c => api.money((c || 0) / 100);
  const k = d.kpi || {}, pt = d.patients || {}, ap = k.appointments || {};
  const cnt = (v, fmt = "int") => `<b class="yr-count" data-count="${Math.round(v || 0)}" data-fmt="${fmt}">${fmt === "money" ? esc(money(v)) : esc(n(v))}</b>`;
  const fill = (s, map) => Object.entries(map).reduce((a, [x, y]) => a.split(`{${x}}`).join(y && y.h !== undefined ? y.h : esc(y)), T(s));
  const clinic = api.clinic || un(T("Kliniğiniz"));
  const S = [];

  S.push({tone: "dawn", say: fill("{clinic} için {year} yılı özeti. Hadi birlikte bakalım.", {clinic, year: per.year}),
    html: `<div class="yr-intro"><span class="yr-kicker">${ic("sparkle", 16)} ${T("YIL ÖZETİ")}</span>
      <div class="yr-bigyear">${String(per.year).split("").map((x, i) => `<span style="--i:${i}">${x}</span>`).join("")}</div>
      <h2>${esc(clinic)}</h2><p>${T("Bir yılın hikâyesi: emek, şifa ve birlikte büyümek.")}</p></div>`});

  const sp = (pt.species || []).filter(x => x.active > 0).sort((a, b) => b.active - a.active).slice(0, 5);
  if ((pt.active || 0) > 0) {
    const mx = Math.max(1, ...sp.map(x => x.active));
    S.push({tone: "ocean", say: fill("Bu yıl {n} can dostu kliniğinizden şifa buldu. Bunların {new} tanesi ilk kez geldi.", {n: n(pt.active), new: n(pt.new)}),
      html: `<span class="yr-kicker">${ic("paw", 16)} ${T("Can dostları")}</span>
        <div class="yr-hero">${cnt(pt.active)}<span>${T("can dostuna dokundunuz")}</span></div>
        <p class="yr-sub">${fill("{n} yeni kayıt", {n: {h: `<strong>${esc(n(pt.new))}</strong>`}})}</p>
        <div class="yr-bars">${sp.map((x, i) => `<div class="yr-bar" style="--i:${i};--w:${Math.max(6, x.active / mx * 100)}%"><span>${(T(x.name))}</span><i></i><b>${esc(n(x.active))}</b></div>`).join("")}</div>`});
  }

  const vx = pt.vaccines || {};
  const care = [["stetho", "Muayene", k.exams || pt.exams], ["syringe", "Aşı uygulaması", vx.done], ["heart", "Ameliyat", pt.surgeries], ["box", "Laboratuvar", pt.labs], ["calendar", "Yatış", pt.stays], ["shield", "Tedavi", pt.treatments]].filter(x => x[2] > 0);
  if (care.length) {
    const top = (pt.examTypes || [])[0], vtop = (vx.byName || [])[0];
    S.push({tone: "mint", say: fill("{exams} muayene ve {vax} aşı uygulamasıyla dolu bir yıl geçirdiniz.", {exams: n(k.exams || pt.exams), vax: n(vx.done)}),
      html: `<span class="yr-kicker">${ic("stetho", 16)} ${T("Şifa veren bir yıl")}</span><h3>${T("Klinikte neler yaptınız?")}</h3>
        <div class="yr-tiles">${care.map((x, i) => `<div class="yr-tile" style="--i:${i}">${ic(x[0], 22)}${cnt(x[2])}<span>${T(x[1])}</span></div>`).join("")}</div>
        ${top || vtop ? `<div class="yr-notes">${top ? `<p>${ic("star", 15)} ${T("En sık başvuru nedeni")}: <strong>${esc(top.name)}</strong></p>` : ""}${vtop ? `<p>${ic("syringe", 15)} ${T("En çok yapılan aşı")}: <strong>${esc(vtop.name)}</strong></p>` : ""}</div>` : ""}`});
  }

  if ((k.customers || 0) > 0) {
    const nw = k.newCustomers || 0, rt = k.returningCustomers || 0, tot = Math.max(1, nw + rt), pct = Math.round(nw / tot * 100);
    S.push({tone: "berry", say: fill("{n} hasta sahibi size güvendi; {new} tanesi sizi bu yıl tanıdı.", {n: n(k.customers), new: n(nw)}),
      html: `<span class="yr-kicker">${ic("users", 16)} ${T("Hasta sahipleri")}</span>
        <div class="yr-split"><div class="yr-ring" style="--p:${pct}"><div>${cnt(k.customers)}<span>${T("hasta sahibi")}</span></div></div>
        <ul class="yr-legend"><li><i class="a"></i><strong>${esc(n(nw))}</strong> ${T("yeni hasta sahibi")}</li><li><i class="b"></i><strong>${esc(n(rt))}</strong> ${T("geri dönen hasta sahibi")}</li></ul></div>
        <p class="yr-sub">${T("Her yeni yüz, kliniğinize duyulan güvenin bir işareti.")}</p>`});
  }

  const tl = (d.timeline || []).filter(x => /^\d{4}-\d{2}$/.test(x.key || ""));
  const busyM = tl.reduce((a, x) => (x.count || 0) > (a?.count || 0) ? x : a, null);
  const wd = (d.weekday || []).reduce((a, x) => (x.count || 0) > (a?.count || 0) ? x : a, null);
  if ((ap.total || 0) > 0 || busyM) {
    const mx = Math.max(1, ...tl.map(x => x.count || 0));
    S.push({tone: "violet", say: [busyM ? fill("En yoğun ayınız {m} oldu.", {m: monthName(busyM.key, lang)}) : "", wd ? fill("Haftanın en yoğun günü {d}.", {d: un(T(wd.name))}) : "", ap.total ? fill("Toplam {n} randevu planladınız.", {n: n(ap.total)}) : ""].filter(Boolean).join(" "),
      html: `<span class="yr-kicker">${ic("calendar", 16)} ${T("Takvim")}</span><h3>${T("Yılın ritmi")}</h3>
        <div class="yr-months">${tl.map((x, i) => `<div style="--i:${i};--h:${Math.max(4, (x.count || 0) / mx * 100)}%" class="${x === busyM ? "top" : ""}"><i></i><span>${esc(monthName(x.key, lang).slice(0, 3))}</span></div>`).join("")}</div>
        <div class="yr-facts">${busyM ? `<div><small>${T("En yoğun ay")}</small><strong>${esc(monthName(busyM.key, lang))}</strong></div>` : ""}${wd ? `<div><small>${T("En yoğun gün")}</small><strong>${(T(wd.name))}</strong></div>` : ""}${ap.total ? `<div><small>${T("Randevu")}</small>${cnt(ap.total)}</div>` : ""}${ap.online ? `<div><small>${T("Online randevu")}</small>${cnt(ap.online)}</div>` : ""}</div>`});
  }

  if ((k.revenue || 0) > 0) {
    const prev = d.previous?.kpi?.revenue ?? d.previous?.revenue ?? 0;
    const g = prev > 0 ? Math.round((k.revenue - prev) / prev * 100) : null;
    const mx = Math.max(1, ...tl.map(x => x.revenue || 0));
    S.push({tone: "gold", say: g !== null && g > 0 ? fill("Cironuz geçen yıla göre yüzde {g} büyüdü. Tebrikler!", {g: n(g)}) : fill("{n} satışla emeğinizin karşılığını aldığınız bir yıl oldu.", {n: n(k.count)}),
      html: `<span class="yr-kicker">${ic("chart", 16)} ${T("Yılın cirosu")}</span>
        <div class="yr-hero money">${cnt(k.revenue, "money")}<span>${T("tahsilat esasına göre ciro")}</span></div>
        ${g !== null ? `<p class="yr-growth ${g >= 0 ? "up" : "down"}">${g >= 0 ? "▲" : "▼"} %${esc(n(Math.abs(g)))} <span>${T("geçen yıla göre")}</span></p>` : ""}
        <div class="yr-spark">${tl.map((x, i) => `<i style="--i:${i};--h:${Math.max(3, (x.revenue || 0) / mx * 100)}%"></i>`).join("")}</div>
        <div class="yr-facts"><div><small>${T("Satış")}</small>${cnt(k.count)}</div><div><small>${T("Ortalama sepet")}</small>${cnt(k.avgTicket, "money")}</div></div>`});
  }

  const sv = (d.services?.byRevenue || [])[0], pr = (d.products?.byQty || d.products?.byRevenue || [])[0], br = (pt.breeds || [])[0];
  if (sv || pr || br) {
    const cards = [sv && ["stetho", "Yılın hizmeti", sv.name, fill("{n} kez", {n: n(sv.count)})], pr && ["box", "Yılın ürünü", pr.name, fill("{n} adet", {n: n(pr.qty)})], br && ["paw", "En sık gelen ırk", br.name, fill("{n} hasta", {n: n(br.count)})]].filter(Boolean);
    S.push({tone: "coral", say: sv ? fill("Yılın hizmeti: {s}.", {s: sv.name}) : "",
      html: `<span class="yr-kicker">${ic("trophy", 16)} ${T("Yılın yıldızları")}</span><h3>${T("En çok tercih edilenler")}</h3>
        <div class="yr-podium">${cards.map((c, i) => `<div style="--i:${i}">${ic(c[0], 26)}<small>${T(c[1])}</small><strong>${esc(c[2])}</strong><span>${c[3]}</span></div>`).join("")}</div>`});
  }

  const team = (d.staff || []).filter(x => x.name && ((x.exams || 0) + (x.appointments || 0) + (x.salesCount || x.count || 0)) > 0)
    .sort((a, b) => ((b.exams || 0) + (b.appointments || 0)) - ((a.exams || 0) + (a.appointments || 0))).slice(0, 3);
  if (team.length) {
    const ini = s => String(s).replace(/^(Vet\.?\s*Hek\.?|Dr\.?|Uzm\.?)\s*/i, "").split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join("").toUpperCase();
    S.push({tone: "ocean", say: fill("Bu başarının arkasında ekibiniz var. Teşekkürler {names}.", {names: team.map(x => x.name).join(", ")}),
      html: `<span class="yr-kicker">${ic("users", 16)} ${T("Ekibiniz")}</span><h3>${T("Yılın emekçileri")}</h3>
        <div class="yr-team">${team.map((x, i) => `<div style="--i:${i}"><span class="yr-av">${esc(ini(x.name))}</span><strong>${esc(x.name)}</strong>
          <small>${x.exams ? `${esc(n(x.exams))} ${T("muayene")}` : ""}${x.exams && x.appointments ? " · " : ""}${x.appointments ? `${esc(n(x.appointments))} ${T("randevu")}` : ""}</small></div>`).join("")}</div>`});
  }

  // Yönetimin o yıl yayımladığı notlar önce (en çok 6), kalan yer yerleşik öne çıkanlarla dolar; toplam 12 kart.
  const built = (HIGHLIGHTS[per.year] || []).map(h => ({icon: h[0], title: un(T(h[1])), text: un(T(h[2]))}));
  const seen = new Set(built.map(x => x.title.toLocaleLowerCase(lang))), admin = [];
  for (const r of rel || []) {
    const t = String(r.title || "").trim();
    if (!t || seen.has(t.toLocaleLowerCase(lang))) continue;
    seen.add(t.toLocaleLowerCase(lang));
    admin.push({icon: "sparkle", title: t, text: String(r.body || "").replace(/\s+/g, " ").trim().slice(0, 120)});
  }
  const items = [...admin, ...built];
  if (items.length) {
    const shown = [...admin.slice(0, 6), ...built, ...admin.slice(6)].slice(0, 12);
    S.push({tone: "night", long: true, say: fill("Bu yıl VetZimo'ya {n} yenilik geldi. Öne çıkanlar: {list}.", {n: n(items.length), list: shown.slice(0, 4).map(x => x.title).join(", ")}),
      html: `<span class="yr-kicker">${ic("sparkle", 16)} VetZimo · ${esc(per.year)}</span><h3>${(fill("{year} yılında gelen yenilikler", {year: per.year}))}</h3>
        <div class="yr-news">${shown.map((x, i) => `<div style="--i:${i}"><span>${ic(x.icon, 20)}</span><div><strong>${esc(x.title)}</strong>${x.text ? `<small>${esc(x.text)}</small>` : ""}</div></div>`).join("")}</div>
        ${items.length > shown.length ? `<p class="yr-sub">${(fill("ve {n} yenilik daha", {n: n(items.length - shown.length)}))}</p>` : ""}`});
  }

  S.push({tone: "dawn", outro: true, say: fill("Bu güzel yıl için teşekkürler. {next} yılında da yanınızdayız.", {next: per.year + 1}),
    html: `<div class="yr-intro"><span class="yr-kicker">${ic("heart", 16)} ${T("Teşekkürler")}</span>
      <h2>${(fill("{next}'de de yanınızdayız.", {next: per.year + 1}))}</h2>
      <p>${T("Can dostlarına iyi bakan herkese, harika bir yıl için teşekkür ederiz.")}</p>
      <div class="yr-end"><button type="button" data-act="replay">${ic("replay", 18)} ${T("Yeniden izle")}</button><button type="button" data-act="close" class="ghost">${T("Kapat")}</button></div></div>`});
  return S;
}

/** Tam ekran hikâye oynatıcı. */
export async function openYearStory(api, {season: per = season() || {year: new Date().getFullYear(), from: `${new Date().getFullYear()}-01-01`, to: iso(new Date())}, sound = false, opener = null} = {}) {
  if (document.querySelector(".yr-story")) return;
  const T = api.tr, lang = (document.documentElement.lang || "tr").slice(0, 2);
  const ov = document.createElement("div");
  ov.className = "yr-story";
  ov.setAttribute("role", "dialog");
  ov.setAttribute("aria-modal", "true");
  ov.setAttribute("aria-label", un(T("Yıl Özeti")));
  ov.tabIndex = -1;
  ov.innerHTML = `<div class="yr-bg" aria-hidden="true"><i></i><i></i><i></i></div><div class="yr-frame"><div class="yr-loading">${ic("sparkle", 30)}<p>${T("Yılınız hazırlanıyor…")}</p></div></div>`;
  const prevOverflow = document.documentElement.style.overflow;
  document.documentElement.style.overflow = "hidden";
  document.body.append(ov);
  ov.focus();

  // Müzik ve seslendirme yalnız kullanıcı tıklamasıyla başlar (tarayıcı kuralı).
  let mus = sound ? music() : null, voice = sound && "speechSynthesis" in window;
  mus?.start();
  let closed = false;
  const close = () => {
    if (closed) return; closed = true;
    cancelAnimationFrame(raf); mus?.stop(); try { voice && speechSynthesis.cancel(); } catch {}
    document.removeEventListener("keydown", onKey, true);
    ov.classList.add("yr-closing");
    setTimeout(() => { ov.remove(); document.documentElement.style.overflow = prevOverflow; opener?.isConnected && opener.focus(); }, RM ? 0 : 260);
  };
  const onKey = e => {
    if (e.key === "Escape") { e.preventDefault(); close(); }
    else if (e.key === "ArrowRight") { e.preventDefault(); go(idx + 1); }
    else if (e.key === "ArrowLeft") { e.preventDefault(); go(idx - 1); }
    else if (e.key === " " && !e.target.closest?.("button")) { e.preventDefault(); toggle(); }
    else if (e.key === "Tab") { // odak pencere içinde kalsın
      const f = [...ov.querySelectorAll("button")].filter(b => b.offsetParent);
      if (!f.length) return;
      if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f.at(-1).focus(); }
      else if (!e.shiftKey && document.activeElement === f.at(-1)) { e.preventDefault(); f[0].focus(); }
    }
  };
  document.addEventListener("keydown", onKey, true);
  let raf = 0, idx = -1, slides = [], paused = false, elapsed = 0, last = 0, spoken = true, held = false;

  let data, rel = [];
  try {
    const q = new URLSearchParams({from: per.from, to: per.to});
    if (api.branch != null) q.set("branch", api.branch);
    [data, rel] = await Promise.all([api.fetch("/api/clinic/business-report?" + q), api.fetch("/api/ops/releases?year=" + per.year).then(r => r.items || []).catch(() => [])]);
  } catch (e) {
    if (closed) return;
    ov.querySelector(".yr-frame").innerHTML = `<div class="yr-loading"><p>${e.message ? esc(e.message) : T("Rapor yüklenemedi.")}</p><button type="button" data-act="close">${T("Kapat")}</button></div>`;
    ov.addEventListener("click", ev => ev.target.closest("[data-act=close]") && close());
    return;
  }
  if (closed) return;
  slides = buildSlides(data, rel, api, per);

  const frame = ov.querySelector(".yr-frame");
  frame.innerHTML = `<div class="yr-progress">${slides.map(() => "<span><i></i></span>").join("")}</div>
    <div class="yr-top"><span class="yr-brand">${ic("sparkle", 14)} ${esc(api.clinic || "")} · ${esc(per.year)}</span>
      <div class="yr-ctl"><button type="button" data-act="pause" aria-label="${(T("Duraklat"))}">${ic("pause", 18)}</button>
      <button type="button" data-act="sound" aria-label="${(T(sound ? "Sesi kapat" : "Sesi aç"))}">${ic(sound ? "vol" : "mute", 18)}</button>
      <button type="button" data-act="close" aria-label="${(T("Kapat"))}">${ic("x", 18)}</button></div></div>
    <div class="yr-stage">${slides.map((s, i) => `<section class="yr-slide tone-${s.tone}" aria-hidden="true" data-i="${i}">${s.html}</section>`).join("")}</div>
    <button type="button" class="yr-nav prev" data-act="prev" aria-label="${(T("Önceki"))}">${ic("left", 22)}</button>
    <button type="button" class="yr-nav next" data-act="next" aria-label="${(T("Sonraki"))}">${ic("right", 22)}</button>
    <p class="yr-live" aria-live="polite"></p>`;
  const bars = [...frame.querySelectorAll(".yr-progress i")], secs = [...frame.querySelectorAll(".yr-slide")];
  const nf = numberFmt(lang);

  const countUp = sec => sec.querySelectorAll(".yr-count").forEach(el => {
    const to = Number(el.dataset.count) || 0, fmt = el.dataset.fmt;
    const show = v => { el.textContent = fmt === "money" ? api.money(v / 100) : nf.format(Math.round(v)); };
    if (RM || to === 0) return show(to);
    const t0 = performance.now(), d = 1400;
    const step = t => { if (closed) return; const p = Math.min(1, (t - t0) / d), e = 1 - (1 - p) ** 3; show(to * e); p < 1 && requestAnimationFrame(step); };
    show(0); requestAnimationFrame(step);
  });
  const say = text => {
    spoken = true;
    if (!voice || !text) return;
    try {
      speechSynthesis.cancel();
      const u = new SpeechSynthesisUtterance(un(text));
      u.lang = VOICE[lang] || lang; u.rate = 1; u.pitch = 1.02;
      const v = speechSynthesis.getVoices().find(x => x.lang?.toLowerCase().startsWith(lang));
      if (v) u.voice = v;
      spoken = false;
      const done = () => { spoken = true; mus?.duck(false); };
      u.onend = done; u.onerror = done;
      mus?.duck(true);
      speechSynthesis.speak(u);
      setTimeout(done, 16000); // ses motoru takılırsa hikâye durmasın
    } catch { spoken = true; }
  };
  const go = i => {
    if (i < 0) i = 0;
    if (i >= slides.length) { idx = slides.length - 1; paused = true; syncPause(); return; }
    idx = i; elapsed = 0; last = performance.now();
    secs.forEach((s, j) => { const on = j === i; s.classList.toggle("on", on); s.classList.toggle("past", j < i); s.setAttribute("aria-hidden", on ? "false" : "true"); });
    bars.forEach((b, j) => { b.style.transform = `scaleX(${j < i ? 1 : 0})`; });
    frame.querySelector(".yr-live").textContent = (secs[i].querySelector("h2,h3")?.textContent || "").trim();
    countUp(secs[i]);
    say(slides[i].say);
    if (slides[i].outro) frame.querySelector("[data-act=replay]")?.focus({preventScroll: true});
  };
  const syncPause = () => {
    const b = frame.querySelector("[data-act=pause]");
    b.innerHTML = ic(paused ? "play" : "pause", 18);
    b.setAttribute("aria-label", un(T(paused ? "Oynat" : "Duraklat")));
    ov.classList.toggle("yr-paused", paused);
    if (paused) { mus?.pause(); try { voice && speechSynthesis.pause(); } catch {} } else { mus?.resume(); try { voice && speechSynthesis.resume(); } catch {} }
  };
  const toggle = () => {
    if (paused && idx === slides.length - 1 && elapsed >= DUR) { go(0); paused = false; syncPause(); return; }
    paused = !paused; last = performance.now(); syncPause();
  };
  const loop = t => {
    if (closed) return;
    if (!paused && !held) elapsed += t - last;
    last = t;
    const dur = slides[idx]?.long ? DUR * 1.5 : DUR;
    if (bars[idx]) bars[idx].style.transform = `scaleX(${Math.min(1, elapsed / dur)})`;
    if (elapsed >= dur && spoken && !paused && !held) {
      if (idx < slides.length - 1) go(idx + 1); else { paused = true; syncPause(); }
    }
    raf = requestAnimationFrame(loop);
  };

  let downAt = 0, holdTimer = 0;
  frame.addEventListener("pointerdown", e => {
    if (e.target.closest("button")) return;
    downAt = performance.now();
    holdTimer = setTimeout(() => { held = true; ov.classList.add("yr-paused"); }, 260);
  });
  const release = () => { clearTimeout(holdTimer); if (held) { held = false; ov.classList.toggle("yr-paused", paused); } };
  frame.addEventListener("pointerup", e => {
    const wasHold = performance.now() - downAt > 260; release();
    if (e.target.closest("button") || wasHold || !downAt) return;
    downAt = 0;
    const r = frame.getBoundingClientRect();
    (e.clientX - r.left) < r.width * .3 ? go(idx - 1) : go(idx + 1);
  });
  frame.addEventListener("pointercancel", release);
  frame.addEventListener("pointerleave", release);
  frame.addEventListener("click", e => {
    const b = e.target.closest("[data-act]");
    if (!b) return;
    const a = b.dataset.act;
    if (a === "close") close();
    else if (a === "prev") go(idx - 1);
    else if (a === "next") go(idx + 1);
    else if (a === "pause") toggle();
    else if (a === "replay") { paused = false; syncPause(); go(0); }
    else if (a === "sound") {
      sound = !sound;
      if (sound) { if (!mus) { mus = music(); mus?.start(); } else mus.resume(); voice = "speechSynthesis" in window; say(slides[idx].say); }
      else { mus?.stop(); mus = null; try { voice && speechSynthesis.cancel(); } catch {} voice = false; spoken = true; }
      b.innerHTML = ic(sound ? "vol" : "mute", 18);
      b.setAttribute("aria-label", un(T(sound ? "Sesi kapat" : "Sesi aç")));
    }
  });
  go(0);
  last = performance.now();
  raf = requestAnimationFrame(loop);
}
