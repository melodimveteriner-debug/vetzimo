// Yıl Özeti: Genel Bakış'ta (kedi-köpek) ve Büyükbaş panosunda 1 Aralık – 31 Ocak arası hareketli afiş + tam ekrana yakın hikâye oynatıcı.
// Kedi-köpek verisi /api/clinic/year-review (rapor yetkisi yoksa tutarsız sınırlı özet), büyükbaş verisi ext.year.summary ile gelir.
// "Sesli izle": özgün Web Audio müziği + arayüz dilinde kadın sesiyle seslendirme; "Sessiz izle": yalnız görüntü. Her slaytta vektör
// çizim, başta ve sonda satış sitesine giden VetZimo logosu, sonda "Yenilikler hakkında bilgi" talebi (yönetim paneline düşer).
// Yenilikler slaydı yerleşik yıl listesi + yönetimin o yıl yayımladığı sürüm notlarından (/api/ops/releases?year=) oluşur.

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

// Kadın sesi: tarayıcı / işletim sisteminde kurulu seslerden dile göre bilinen kadın sesleri önce, doğal (Natural / Online / Neural) olanlar öne.
const FEMALE = {
  tr: ["emel", "seda", "yelda", "filiz", "aylin", "zeynep", "google türkçe"],
  en: ["aria", "jenny", "ava", "emma", "michelle", "samantha", "zira", "allison", "susan", "serena", "karen", "moira", "tessa", "sonia", "libby", "natasha", "google us english", "google uk english female"],
  de: ["katja", "amala", "seraphina", "hedda", "anna", "petra", "marlene", "vicki", "helena"],
  es: ["elvira", "helena", "laura", "monica", "mónica", "paulina", "lucia", "lucía", "dalia", "ximena", "google español"],
  fr: ["denise", "eloise", "vivienne", "julie", "amélie", "amelie", "audrey", "aurelie", "marie", "celine", "google français"],
  it: ["elsa", "isabella", "alice", "federica", "paola", "carla", "google italiano"],
  nl: ["colette", "fenna", "ellen", "claire", "lotte", "google nederlands"],
  pt: ["raquel", "fernanda", "francisca", "joana", "catarina", "luciana", "google português"],
  ru: ["svetlana", "dariya", "milena", "irina", "ekaterina", "katya", "google русский"],
  ja: ["nanami", "kyoko", "haruka", "ayumi", "mizuki", "sayaka", "google 日本語"],
  ko: ["sunhi", "sun-hi", "yuna", "heami", "seoyeon", "google 한국의"],
  zh: ["xiaoxiao", "xiaoyi", "huihui", "yaoyao", "tingting", "ting-ting", "meijia", "mei-jia", "lili", "google 普通话"],
  fa: ["dilara", "google فارسی"],
  id: ["gadis", "damayanti", "google bahasa indonesia"],
};
const MALE = /\b(tolga|cem|ahmet|emre|david|mark|guy|davis|tony|ryan|daniel|thomas|alex|fred|stefan|conrad|killian|alvaro|álvaro|jorge|henri|paul|diego|pablo|cosimo|diego|maarten|duarte|antonio|dmitry|pavel|keita|ichiro|injoon|yunxi|yunyang|kangkang|farid|ardi|andrew|brian|christopher|eric|roger|steffan|male|man)\b/i;
let voiceList = [];
function loadVoices() {
  if (!("speechSynthesis" in window)) return Promise.resolve([]);
  voiceList = speechSynthesis.getVoices() || [];
  if (voiceList.length) return Promise.resolve(voiceList);
  return new Promise(res => {
    const done = () => { voiceList = speechSynthesis.getVoices() || []; res(voiceList); };
    try { speechSynthesis.addEventListener("voiceschanged", done, {once: true}); } catch {}
    setTimeout(done, 1200);
  });
}
/** Dile uygun en iyi kadın sesi (yoksa dildeki ilk ses). */
export function pickVoice(lang, list = voiceList) {
  const code = (VOICE[lang] || lang).toLowerCase(), names = FEMALE[lang] || [];
  let best = null, top = -1e9;
  for (const v of list || []) {
    const vl = String(v.lang || "").toLowerCase().replace("_", "-");
    if (!vl.startsWith(lang)) continue;
    const nm = String(v.name || "").toLowerCase();
    let sc = vl === code ? 2 : 0;
    if (names.some(x => nm.includes(x))) sc += 12;
    if (/female|kadın|femme|weiblich|mujer|donna/.test(nm)) sc += 9;
    if (MALE.test(nm)) sc -= 25;
    if (/natural|online|neural|premium|enhanced/.test(nm)) sc += 4;
    if (/google/.test(nm)) sc += 1;
    if (sc > top) { top = sc; best = v; }
  }
  return best ? {voice: best, female: top >= 8} : null;
}

/* Slayt çizimleri: telifsiz, dosyasız vektör sahneler (renkler CSS'ten). */
const A = {
  pets: () => `<circle class="f2" cx="190" cy="190" r="150"/><ellipse class="f2" cx="190" cy="336" rx="150" ry="12"/>
    <path class="f3 fl" d="M312 92c-8-12-28-6-24 10 3 10 24 22 24 22s21-12 24-22c4-16-16-22-24-10z"/><path class="f1 fl" style="--d:-2s" d="M70 70c-5-8-18-4-15 6 2 7 15 14 15 14s13-7 15-14c3-10-10-14-15-6z" opacity=".8"/>
    <path d="M182 288c24-6 36-28 30-50" fill="none" class="sdg2" stroke-width="13" stroke-linecap="round"/>
    <ellipse class="dg" cx="132" cy="266" rx="54" ry="60"/><ellipse class="f1" cx="132" cy="276" rx="26" ry="38" opacity=".55"/>
    <rect class="dg" x="98" y="296" width="24" height="38" rx="12"/><rect class="dg" x="142" y="296" width="24" height="38" rx="12"/>
    <circle class="dg" cx="132" cy="176" r="46"/><path class="dg2" d="M92 146c-18 6-24 44-10 62 11-4 19-24 21-44z"/><path class="dg2" d="M172 146c18 6 24 44 10 62-11-4-19-24-21-44z"/>
    <ellipse class="f1" cx="132" cy="198" rx="25" ry="19"/><ellipse class="ink" cx="132" cy="187" rx="9" ry="6.5"/>
    <path d="M132 193v8m-11 2c4 5 18 5 22 0" class="sink" fill="none" stroke-width="3" stroke-linecap="round"/><path class="pk" d="M127 204h10v9a5 5 0 0 1-10 0z"/>
    <circle class="ink" cx="115" cy="166" r="5.5"/><circle class="ink" cx="149" cy="166" r="5.5"/><circle class="f1" cx="117" cy="164" r="1.8"/><circle class="f1" cx="151" cy="164" r="1.8"/>
    <rect class="f3" x="100" y="214" width="64" height="11" rx="5.5"/><circle class="gd" cx="132" cy="232" r="8"/>
    <path d="M292 322c36-6 44-56 18-74" fill="none" class="sct2" stroke-width="12" stroke-linecap="round"/>
    <path class="ct" d="M212 334c-4-54 10-92 42-98 32 6 46 46 42 98z"/><rect class="ct2" x="232" y="300" width="17" height="34" rx="8.5"/><rect class="ct2" x="259" y="300" width="17" height="34" rx="8.5"/>
    <path class="ct" d="M222 186l-5-44 32 24z"/><path class="ct" d="M286 186l5-44-32 24z"/><path class="pk" d="M227 174l-2-21 15 12z"/><path class="pk" d="M281 174l2-21-15 12z"/>
    <circle class="ct" cx="254" cy="200" r="38"/><ellipse class="gd" cx="240" cy="197" rx="6" ry="7.5"/><ellipse class="gd" cx="268" cy="197" rx="6" ry="7.5"/>
    <ellipse class="ink" cx="240" cy="198" rx="2.4" ry="6"/><ellipse class="ink" cx="268" cy="198" rx="2.4" ry="6"/><path class="pk" d="M249 211h10l-5 6z"/>
    <path d="M230 214h-24M230 220l-22 6M278 214h24M278 220l22 6" class="sf1" stroke-width="2" opacity=".85" stroke-linecap="round"/>`,
  care: () => `<circle class="f2" cx="190" cy="190" r="150"/>
    <rect class="f1" x="96" y="78" width="178" height="226" rx="20"/><rect class="f3" x="146" y="62" width="78" height="32" rx="11"/><circle class="f1" cx="185" cy="78" r="6"/>
    <path d="M116 178h30l12-32 18 64 15-44 11 12h42" fill="none" class="sacc" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"/>
    <rect class="f4" x="118" y="232" width="128" height="11" rx="5.5"/><rect class="f4" x="118" y="254" width="92" height="11" rx="5.5"/><rect class="f4" x="118" y="114" width="70" height="11" rx="5.5"/>
    <path d="M262 214c0 56 70 66 76 18v-38" fill="none" class="sink" stroke-width="8" stroke-linecap="round"/><circle class="f3" cx="338" cy="186" r="15"/><circle class="f1" cx="338" cy="186" r="6"/>
    <g transform="rotate(-38 92 292)" class="fl" style="--d:-1s"><rect class="f1" x="40" y="280" width="84" height="24" rx="5"/><rect class="f3" x="48" y="285" width="46" height="14" rx="3"/><rect class="f1" x="124" y="287" width="32" height="10" rx="2"/><rect class="f1" x="26" y="276" width="10" height="32" rx="3"/><path d="M156 292h26" class="sf1" stroke-width="3"/></g>
    <g class="fl" style="--d:-3s"><rect class="f1" x="292" y="92" width="58" height="26" rx="13" transform="rotate(30 321 105)"/><path class="f3" d="M308 84a13 13 0 0 0-13 22.5l13-22.5z" transform="rotate(30 321 105)"/></g>`,
  owners: () => `<circle class="f2" cx="190" cy="190" r="150"/><path class="f3 fl" d="M190 74c-9-14-32-7-28 11 3 12 28 26 28 26s25-14 28-26c4-18-19-25-28-11z"/>
    <path class="f1" d="M62 334c0-82 30-124 64-124s64 42 64 124z"/><circle class="sk" cx="126" cy="164" r="36"/><path class="hr" d="M90 160c0-30 18-44 38-44 24 0 38 18 34 42-12-14-34-20-72 2z"/>
    <path class="f3" d="M176 334c0-90 32-134 68-134s68 44 68 134z"/><circle class="sk2" cx="244" cy="150" r="38"/><path class="hr2" d="M204 150c-4-34 16-52 42-52 30 0 46 26 36 58-6-22-30-34-56-30-10 2-18 10-22 24z"/>
    <path class="hr2" d="M208 152c-6 28-2 52 10 68l8-50z"/><circle class="ink" cx="114" cy="166" r="3.5"/><circle class="ink" cx="138" cy="166" r="3.5"/><path d="M118 182c5 4 11 4 16 0" class="sink" fill="none" stroke-width="2.6" stroke-linecap="round"/>
    <circle class="ink" cx="232" cy="154" r="3.6"/><circle class="ink" cx="256" cy="154" r="3.6"/><path d="M236 170c5 4 11 4 16 0" class="sink" fill="none" stroke-width="2.6" stroke-linecap="round"/>
    <ellipse class="dg" cx="190" cy="314" rx="34" ry="24"/><circle class="dg" cx="214" cy="290" r="22"/><path class="dg2" d="M196 278c-10 2-14 20-6 30 6-2 10-12 10-24z"/><path class="dg2" d="M232 278c10 2 14 20 6 30-6-2-10-12-10-24z"/><circle class="ink" cx="214" cy="294" r="4.5"/><circle class="ink" cx="207" cy="285" r="2.6"/><circle class="ink" cx="221" cy="285" r="2.6"/>`,
  calendar: () => { let g = ""; for (let r = 0; r < 4; r++) for (let c = 0; c < 5; c++) { const x = 92 + c * 38, y = 160 + r * 30, on = (r * 5 + c) % 3 === 1; g += `<rect class="${on ? "f3" : "f4"}" x="${x}" y="${y}" width="28" height="22" rx="6"/>${on ? `<path d="M${x + 8} ${y + 11}l5 5 9-10" class="sf1" fill="none" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>` : ""}`; }
    return `<circle class="f2" cx="190" cy="190" r="150"/><rect class="f1" x="72" y="92" width="226" height="210" rx="24"/><path class="f3" d="M72 116a24 24 0 0 1 24-24h178a24 24 0 0 1 24 24v26H72z"/>
      <rect class="f1" x="118" y="74" width="12" height="36" rx="6"/><rect class="f1" x="240" y="74" width="12" height="36" rx="6"/>${g}
      <g class="fl" style="--d:-2s"><circle class="gd" cx="292" cy="284" r="46"/><circle class="f1" cx="292" cy="284" r="36"/><path d="M292 260v26l16 10" class="sink" fill="none" stroke-width="6" stroke-linecap="round"/></g>`; },
  revenue: () => `<circle class="f2" cx="190" cy="190" r="150"/><path d="M70 312h240" class="sf1" stroke-width="4" stroke-linecap="round" opacity=".5"/>
    ${[[86, 220, 70], [134, 190, 100], [182, 150, 140], [230, 108, 182]].map(([x, y, h], i) => `<rect class="${i === 3 ? "f3" : "f1"} bar" style="--i:${i}" x="${x}" y="${y}" width="36" height="${310 - y}" rx="9"/>`).join("")}
    <path d="M86 200l48-34 48-34 70-52" fill="none" class="sgd" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/><path class="gd" d="M262 70l16 2-4 16z"/>
    <g class="fl" style="--d:-1.5s">${[0, 1, 2, 3].map(i => `<ellipse class="gd" cx="306" cy="${302 - i * 14}" rx="30" ry="10"/><ellipse class="gd2" cx="306" cy="${298 - i * 14}" rx="22" ry="5"/>`).join("")}</g>`,
  stars: () => `<circle class="f2" cx="190" cy="190" r="150"/>
    <rect class="f6" x="62" y="262" width="84" height="64" rx="8"/><rect class="f1" x="146" y="226" width="88" height="100" rx="8"/><rect class="f6" x="234" y="280" width="84" height="46" rx="8"/>
    <text x="190" y="290" text-anchor="middle" class="tnum">1</text>
    <path class="gd" d="M154 96h72v44a36 36 0 0 1-72 0z"/><path d="M154 108h-18a22 22 0 0 0 22 30M226 108h18a22 22 0 0 1-22 30" fill="none" class="sgd" stroke-width="8"/>
    <rect class="gd" x="182" y="174" width="16" height="26"/><rect class="gd2" x="164" y="198" width="52" height="16" rx="5"/><path class="f1" d="M190 114l5 10 11 2-8 8 2 11-10-5-10 5 2-11-8-8 11-2z" opacity=".9"/>
    ${[[70, 110, 14], [310, 96, 18], [92, 200, 10], [300, 200, 12]].map(([x, y, r], i) => `<path class="f3 fl" style="--d:${-i * .8}s" d="M${x} ${y - r}l${r * .3} ${r * .7} ${r * .7} ${r * .3}-${r * .7} ${r * .3}-${r * .3} ${r * .7}-${r * .3}-${r * .7}-${r * .7}-${r * .3} ${r * .7}-${r * .3}z"/>`).join("")}`,
  team: () => `<circle class="f2" cx="190" cy="190" r="150"/>${[[110, .86, "sk"], [270, .86, "sk2"], [190, 1, "sk"]].map(([x, k, sk]) => `<g transform="translate(${x} 0) scale(${k}) translate(${-x} 0)" style="transform-origin:${x}px 330px">
      <path class="f1" d="M${x - 58} 334c0-78 26-118 58-118s58 40 58 118z"/><path class="f3" d="M${x - 16} 218l16 34 16-34z"/><path d="M${x - 22} 230c-6 40 8 56 22 56s28-16 22-56" fill="none" class="sink" stroke-width="5" stroke-linecap="round"/><circle class="ink" cx="${x}" cy="288" r="7"/>
      <circle class="${sk}" cx="${x}" cy="176" r="38"/><path class="${sk === "sk" ? "hr" : "hr2"}" d="M${x - 38} 172c-2-30 16-48 40-48s40 18 36 46c-14-16-40-22-76 2z"/>
      <circle class="ink" cx="${x - 12}" cy="180" r="3.6"/><circle class="ink" cx="${x + 12}" cy="180" r="3.6"/><path d="M${x - 9} 196c6 5 12 5 18 0" class="sink" fill="none" stroke-width="2.6" stroke-linecap="round"/>
      <rect class="f3" x="${x + 22}" y="248" width="20" height="20" rx="4"/><path d="M${x + 32} 252v12M${x + 26} 258h12" class="sf1" stroke-width="3"/></g>`).join("")}`,
  news: () => `<circle class="f2" cx="190" cy="190" r="150"/>
    <rect class="f1" x="96" y="70" width="140" height="250" rx="24"/><rect class="f5" x="108" y="94" width="116" height="196" rx="10"/><rect class="f1" x="148" y="80" width="36" height="6" rx="3" opacity=".6"/>
    <rect class="f3" x="118" y="108" width="96" height="44" rx="9"/><rect class="f2" x="118" y="162" width="96" height="12" rx="6"/><rect class="f2" x="118" y="182" width="70" height="12" rx="6"/>
    <rect class="f2" x="118" y="208" width="44" height="60" rx="9"/><rect class="f3" x="170" y="208" width="44" height="60" rx="9" opacity=".8"/>
    <g class="fl" style="--d:-1s" transform="rotate(35 286 150)"><path class="f1" d="M286 70c22 22 26 70 14 110h-28c-12-40-8-88 14-110z"/><circle class="f3" cx="286" cy="124" r="11"/><path class="f3" d="M272 160l-18 26 20-4zM300 160l18 26-20-4z"/><path class="gd" d="M276 182h20l-10 34z"/></g>
    ${[[70, 92], [320, 260], [60, 250]].map(([x, y], i) => `<path class="gd fl" style="--d:${-i}s" d="M${x} ${y - 12}l3 9 9 3-9 3-3 9-3-9-9-3 9-3z"/>`).join("")}`,
  party: () => `${Array.from({length: 26}, (_, i) => { const x = 30 + (i * 53) % 320, y = 30 + (i * 37) % 300, c = ["f3", "gd", "f1", "pk"][i % 4]; return i % 3 ? `<rect class="${c} cf" style="--d:${-i * .37}s" x="${x}" y="${y}" width="10" height="5" rx="2" transform="rotate(${i * 29} ${x} ${y})"/>` : `<circle class="${c} cf" style="--d:${-i * .37}s" cx="${x}" cy="${y}" r="4"/>`; }).join("")}
    <g transform="translate(130 150)"><rect class="f3" x="0" y="70" width="120" height="96" rx="10"/><rect class="f1" x="-8" y="46" width="136" height="32" rx="8"/><rect class="gd" x="50" y="46" width="20" height="120"/>
    <path d="M60 46c-30-30-56-8-40 4 10 8 40-4 40-4zM60 46c30-30 56-8 40 4-10 8-40-4-40-4z" class="gd"/></g>
    ${[[64, 300], [300, 300], [312, 92], [70, 96]].map(([x, y], i) => `<g class="f1 fl" style="--d:${-i}s" opacity=".75" transform="translate(${x - 12} ${y - 12})"><circle cx="5.5" cy="10" r="2.6"/><circle cx="9" cy="5" r="2.6"/><circle cx="15" cy="5" r="2.6"/><circle cx="18.5" cy="10" r="2.6"/><path d="M12 11c-3 0-6 4.5-6 7a2.5 2.5 0 0 0 3.5 2.2c1.6-.6 3.4-.6 5 0A2.5 2.5 0 0 0 18 18c0-2.5-3-7-6-7z"/></g>`).join("")}`,
  cow: () => `<circle class="f2" cx="180" cy="190" r="150"/><ellipse class="f2" cx="180" cy="340" rx="140" ry="10"/>
    <path class="f3 fl" d="M318 84c-8-12-28-6-24 10 3 10 24 22 24 22s21-12 24-22c4-16-16-22-24-10z"/>
    <ellipse class="f1" cx="100" cy="150" rx="38" ry="17" transform="rotate(-22 100 150)"/><ellipse class="pk2" cx="98" cy="151" rx="22" ry="8" transform="rotate(-22 100 150)"/>
    <ellipse class="f1" cx="260" cy="150" rx="38" ry="17" transform="rotate(22 260 150)"/><ellipse class="pk2" cx="262" cy="151" rx="22" ry="8" transform="rotate(22 260 150)"/>
    <path class="hn" d="M134 114c-12-22-6-42 8-50-2 18 2 32 14 42z"/><path class="hn" d="M226 114c12-22 6-42-8-50 2 18-2 32-14 42z"/>
    <path class="f1" d="M128 116c12-20 92-20 104 0 13 24 11 74 0 112-9 32-27 54-52 54s-43-22-52-54c-11-38-13-88 0-112z"/>
    <path class="ink2" d="M146 122c16-8 30 4 26 20-4 14-22 16-31 5-7-9-3-20 5-25z"/><path class="ink2" d="M214 170c12-4 22 6 18 18-4 9-16 10-22 2-5-7-3-17 4-20z"/>
    <ellipse class="pk2" cx="180" cy="252" rx="48" ry="34"/><ellipse class="ink" cx="163" cy="252" rx="6.5" ry="9"/><ellipse class="ink" cx="197" cy="252" rx="6.5" ry="9"/>
    <circle class="ink" cx="150" cy="182" r="8"/><circle class="ink" cx="210" cy="182" r="8"/><circle class="f1" cx="153" cy="179" r="2.6"/><circle class="f1" cx="213" cy="179" r="2.6"/>
    <rect class="gd" x="268" y="156" width="24" height="28" rx="6"/><rect class="f1" x="274" y="164" width="12" height="3" rx="1.5"/><rect class="f1" x="274" y="171" width="12" height="3" rx="1.5"/>`,
  barn: () => `<circle class="gd fl" style="--d:-2s" cx="300" cy="86" r="30"/><circle class="f2" cx="190" cy="190" r="150"/>
    <path class="gr" d="M30 300c60-42 120-42 170-12s110 28 150-8v60H30z"/>
    <path class="br" d="M108 302V192l72-52 72 52v110z"/><path class="rf" d="M94 200l86-66 86 66-10 10-76-58-76 58z"/>
    <rect class="f1" x="152" y="236" width="56" height="66" rx="2"/><path d="M152 236l56 66M208 236l-56 66" class="sbr" stroke-width="5"/><rect class="f1" x="166" y="176" width="28" height="22" rx="3"/>
    <rect class="f1" x="264" y="204" width="36" height="98" rx="5"/><path class="rf" d="M264 208a18 18 0 0 1 36 0z"/><path d="M264 236h36M264 266h36" class="sf4" stroke-width="3"/>
    <path d="M40 300v-26M64 300v-26M88 300v-26M40 282h56" class="sf1" stroke-width="5" stroke-linecap="round"/>`,
  milk: () => `<circle class="f2" cx="190" cy="190" r="150"/>
    <path class="f1" d="M128 132h104l-8 24 14 30v120a16 16 0 0 1-16 16H138a16 16 0 0 1-16-16V186l14-30z"/><rect class="f4" x="122" y="120" width="116" height="16" rx="8"/>
    <rect class="f3" x="138" y="214" width="84" height="54" rx="10"/><path d="M164 230c4-10 28-10 32 0v12c0 8-32 8-32 0z" class="f1"/>
    <path class="f1 fl" d="M286 112c14 20 22 32 22 44a22 22 0 0 1-44 0c0-12 8-24 22-44z"/><path class="f1 fl" style="--d:-2s" d="M82 186c9 13 14 21 14 29a14 14 0 0 1-28 0c0-8 5-16 14-29z" opacity=".8"/>`,
  route: () => `<circle class="f2" cx="190" cy="190" r="150"/>
    <path d="M70 320c40-60 120-30 150-90s-40-90 10-140" fill="none" class="sf1" stroke-width="22" stroke-linecap="round" opacity=".9"/>
    <path d="M70 320c40-60 120-30 150-90s-40-90 10-140" fill="none" class="sacc" stroke-width="4" stroke-dasharray="12 12" stroke-linecap="round"/>
    ${[[96, 284, "f3"], [214, 214, "gd"], [232, 104, "pk"]].map(([x, y, c], i) => `<g class="fl" style="--d:${-i}s"><path class="${c}" d="M${x} ${y + 30}c-16-20-26-32-26-46a26 26 0 0 1 52 0c0 14-10 26-26 46z"/><circle class="f1" cx="${x}" cy="${y - 16}" r="10"/></g>`).join("")}
    <g transform="translate(270 250)"><rect class="f1" x="0" y="16" width="70" height="30" rx="8"/><path class="f1" d="M10 16l10-16h30l12 16z"/><circle class="ink" cx="16" cy="48" r="9"/><circle class="ink" cx="54" cy="48" r="9"/></g>`,
};
const art = (name, extra = "") => A[name] ? `<div class="yr-art${extra}" aria-hidden="true"><svg viewBox="0 0 380 360" focusable="false">${A[name]()}</svg></div>` : "";
const logo = (T, cls = "") => `<a class="yr-logo${cls}" href="/" target="_blank" rel="noopener" title="${T("VetZimo satış sitesini aç")}"><img src="/vetzimo-logo.webp" alt="VetZimo" width="220" height="57" decoding="async"></a>`;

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

const seg = api => api.segment === "lv" ? "lv" : "pet";
function storeKey(api, year) { return `vz-yr-hide:${api.key || ""}:${year}${seg(api) === "lv" ? ":lv" : ""}`; }
function hidden(api, year) { try { return localStorage.getItem(storeKey(api, year)) === "1"; } catch { return false; } }

/** Genel Bakış afişi. root = ana içerik; aynı afiş iki kez eklenmez. */
export function mountYearBanner(root, api, opts = {}) {
  const per = opts.season || season();
  if (!root || !per || root.querySelector(".yr-banner")) return null;
  if (hidden(api, per.year)) return mountYearMini(root, api, opts, per);
  root.querySelector(".yr-mini")?.remove();
  const T = api.tr;
  const el = document.createElement("section");
  el.className = "yr-banner" + (seg(api) === "lv" ? " yr-banner-lv" : "");
  el.setAttribute("aria-label", un(T("Yıl Özeti")));
  const digits = String(per.year).split("").map((d, i) => `<span style="--i:${i}">${d}</span>`).join("");
  el.innerHTML = `<div class="yr-b-aurora" aria-hidden="true"><i></i><i></i><i></i></div>
    <div class="yr-b-spark" aria-hidden="true">${Array.from({length: 14}, (_, i) => `<b style="--i:${i}"></b>`).join("")}</div>
    <div class="yr-b-year" aria-hidden="true">${digits}</div>
    <div class="yr-b-body">
      <span class="yr-b-kicker">${ic("sparkle", 15)} ${esc(per.year)} · ${T("YIL ÖZETİ")}</span>
      <h2>${T("{year} hikâyeniz hazır.").replace("{year}", per.year)}</h2>
      <p>${seg(api) === "lv" ? T("İşletmeleriniz, sürüleriniz ve saha emeğinizle dolu bir yılı 2 dakikalık bir hikâyede izleyin.") : T("Hastalarınız, ekibiniz ve başarılarınızla dolu bir yılı 2 dakikalık bir hikâyede izleyin.")}</p>
      <div class="yr-b-chips" aria-hidden="true"><span>${ic(seg(api) === "lv" ? "cow" : "paw", 15)}</span><span>${ic("calendar", 15)}</span><span>${ic("syringe", 15)}</span><span>${ic("trophy", 15)}</span><span>${ic("sparkle", 15)}</span></div>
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
      setTimeout(() => { el.remove(); mountYearMini(root, api, opts, per); }, RM ? 0 : 380);
      return;
    }
    openYearStory(api, {season: per, sound: b.dataset.yr === "sound", opener: b});
  });
  const anchor = opts.after || root.querySelector(".clinic-urgent");
  anchor ? anchor.after(el) : root.prepend(el);
  return el;
}

/** Gizlenen afişin yerine Klinik Nabzı'nın hemen üstünde küçük "Yıl özetiniz" bağlantısı; tıklanınca afiş geri gelir. */
const PULSE = "[data-hn], .lv-hero";
function mountYearMini(root, api, opts, per) {
  if (root.querySelector(".yr-mini")) return root.querySelector(".yr-mini");
  const T = api.tr;
  const el = document.createElement("div");
  el.className = "yr-mini" + (seg(api) === "lv" ? " yr-mini-lv" : "");
  el.innerHTML = `<button type="button" data-yr-mini aria-label="${esc(un(T("Yıl özetiniz")))} ${esc(per.year)}">${ic("sparkle", 14)}<span>${T("Yıl özetiniz")}</span><b>${esc(per.year)}</b>${ic("play", 12)}</button>`;
  const place = () => {
    const pulse = root.querySelector(PULSE);
    if (pulse) { pulse.before(el); return true; }
    if (!el.isConnected) { const a = opts.after || root.querySelector(".clinic-urgent"); a ? a.after(el) : root.prepend(el); }
    return false;
  };
  if (!place()) {
    // Klinik Nabzı sonradan çizilirse bağlantı onun üstüne taşınır (en çok 15 sn izlenir).
    const mo = new MutationObserver(() => { if (!el.isConnected || place()) mo.disconnect(); });
    mo.observe(root, {childList: true, subtree: true});
    setTimeout(() => mo.disconnect(), 15000);
  }
  el.querySelector("[data-yr-mini]").addEventListener("click", () => {
    try { localStorage.removeItem(storeKey(api, per.year)); } catch {}
    const at = el.previousElementSibling, parent = el.parentNode;
    el.remove();
    const banner = mountYearBanner(root, api, {...opts, season: per, after: at || opts.after});
    if (banner && parent && !at) parent.prepend(banner);
    banner?.scrollIntoView({behavior: RM ? "auto" : "smooth", block: "nearest"});
    banner?.querySelector(".yr-b-play")?.focus({preventScroll: true});
  });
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
  if (d && d.segment === "lv") return buildLvSlides(d, rel, api, per);
  const T = api.tr, lang = (document.documentElement.lang || "tr").slice(0, 2);
  const nf = numberFmt(lang), n = v => nf.format(Math.round(v || 0));
  const money = c => api.money((c || 0) / 100);
  const k = d.kpi || {}, pt = d.patients || {}, ap = k.appointments || {};
  const cnt = (v, fmt = "int") => `<b class="yr-count" data-count="${Math.round(v || 0)}" data-fmt="${fmt}">${fmt === "money" ? esc(money(v)) : esc(n(v))}</b>`;
  const fill = (s, map) => Object.entries(map).reduce((a, [x, y]) => a.split(`{${x}}`).join(y && y.h !== undefined ? y.h : esc(y)), T(s));
  const clinic = api.clinic || un(T("Kliniğiniz"));
  const S = [];

  S.push(introSlide(api, per, clinic, fill, "party", T("Bir yılın hikâyesi: emek, şifa ve birlikte büyümek.")));

  const sp = (pt.species || []).filter(x => x.active > 0).sort((a, b) => b.active - a.active).slice(0, 5);
  if ((pt.active || 0) > 0) {
    const mx = Math.max(1, ...sp.map(x => x.active));
    S.push({tone: "ocean", art: "pets", say: fill("Bu yıl {n} can dostu kliniğinizden şifa buldu. Bunların {new} tanesi ilk kez geldi.", {n: n(pt.active), new: n(pt.new)}),
      html: `<span class="yr-kicker">${ic("paw", 16)} ${T("Can dostları")}</span>
        <div class="yr-hero">${cnt(pt.active)}<span>${T("can dostuna dokundunuz")}</span></div>
        <p class="yr-sub">${fill("{n} yeni kayıt", {n: {h: `<strong>${esc(n(pt.new))}</strong>`}})}</p>
        <div class="yr-bars">${sp.map((x, i) => `<div class="yr-bar" style="--i:${i};--w:${Math.max(6, x.active / mx * 100)}%"><span>${(T(x.name))}</span><i></i><b>${esc(n(x.active))}</b></div>`).join("")}</div>`});
  }

  const vx = pt.vaccines || {};
  const care = [["stetho", "Muayene", k.exams || pt.exams], ["syringe", "Aşı uygulaması", vx.done], ["heart", "Ameliyat", pt.surgeries], ["box", "Laboratuvar", pt.labs], ["calendar", "Yatış", pt.stays], ["shield", "Tedavi", pt.treatments]].filter(x => x[2] > 0);
  if (care.length) {
    const top = (pt.examTypes || [])[0], vtop = (vx.byName || [])[0];
    S.push({tone: "mint", art: "care", say: fill("{exams} muayene ve {vax} aşı uygulamasıyla dolu bir yıl geçirdiniz.", {exams: n(k.exams || pt.exams), vax: n(vx.done)}),
      html: `<span class="yr-kicker">${ic("stetho", 16)} ${T("Şifa veren bir yıl")}</span><h3>${T("Klinikte neler yaptınız?")}</h3>
        <div class="yr-tiles">${care.map((x, i) => `<div class="yr-tile" style="--i:${i}">${ic(x[0], 22)}${cnt(x[2])}<span>${T(x[1])}</span></div>`).join("")}</div>
        ${top || vtop ? `<div class="yr-notes">${top ? `<p>${ic("star", 15)} ${T("En sık başvuru nedeni")}: <strong>${esc(top.name)}</strong></p>` : ""}${vtop ? `<p>${ic("syringe", 15)} ${T("En çok yapılan aşı")}: <strong>${esc(vtop.name)}</strong></p>` : ""}</div>` : ""}`});
  }

  if ((k.customers || 0) > 0) {
    const nw = k.newCustomers || 0, rt = k.returningCustomers || 0, tot = Math.max(1, nw + rt), pct = Math.round(nw / tot * 100);
    S.push({tone: "berry", art: "owners", say: fill("{n} hasta sahibi size güvendi; {new} tanesi sizi bu yıl tanıdı.", {n: n(k.customers), new: n(nw)}),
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
    S.push({tone: "violet", art: "calendar", say: [busyM ? fill("En yoğun ayınız {m} oldu.", {m: monthName(busyM.key, lang)}) : "", wd ? fill("Haftanın en yoğun günü {d}.", {d: un(T(wd.name))}) : "", ap.total ? fill("Toplam {n} randevu planladınız.", {n: n(ap.total)}) : ""].filter(Boolean).join(" "),
      html: `<span class="yr-kicker">${ic("calendar", 16)} ${T("Takvim")}</span><h3>${T("Yılın ritmi")}</h3>
        <div class="yr-months">${tl.map((x, i) => `<div style="--i:${i};--h:${Math.max(4, (x.count || 0) / mx * 100)}%" class="${x === busyM ? "top" : ""}"><i></i><span>${esc(monthName(x.key, lang).slice(0, 3))}</span></div>`).join("")}</div>
        <div class="yr-facts">${busyM ? `<div><small>${T("En yoğun ay")}</small><strong>${esc(monthName(busyM.key, lang))}</strong></div>` : ""}${wd ? `<div><small>${T("En yoğun gün")}</small><strong>${(T(wd.name))}</strong></div>` : ""}${ap.total ? `<div><small>${T("Randevu")}</small>${cnt(ap.total)}</div>` : ""}${ap.online ? `<div><small>${T("Online randevu")}</small>${cnt(ap.online)}</div>` : ""}</div>`});
  }

  if ((k.revenue || 0) > 0) {
    const prev = d.previous?.kpi?.revenue ?? d.previous?.revenue ?? 0;
    const g = prev > 0 ? Math.round((k.revenue - prev) / prev * 100) : null;
    const mx = Math.max(1, ...tl.map(x => x.revenue || 0));
    S.push({tone: "gold", art: "revenue", say: g !== null && g > 0 ? fill("Cironuz geçen yıla göre yüzde {g} büyüdü. Tebrikler!", {g: n(g)}) : fill("{n} satışla emeğinizin karşılığını aldığınız bir yıl oldu.", {n: n(k.count)}),
      html: `<span class="yr-kicker">${ic("chart", 16)} ${T("Yılın cirosu")}</span>
        <div class="yr-hero money">${cnt(k.revenue, "money")}<span>${T("tahsilat esasına göre ciro")}</span></div>
        ${g !== null ? `<p class="yr-growth ${g >= 0 ? "up" : "down"}">${g >= 0 ? "▲" : "▼"} %${esc(n(Math.abs(g)))} <span>${T("geçen yıla göre")}</span></p>` : ""}
        <div class="yr-spark">${tl.map((x, i) => `<i style="--i:${i};--h:${Math.max(3, (x.revenue || 0) / mx * 100)}%"></i>`).join("")}</div>
        <div class="yr-facts"><div><small>${T("Satış")}</small>${cnt(k.count)}</div><div><small>${T("Ortalama sepet")}</small>${cnt(k.avgTicket, "money")}</div></div>`});
  }

  const sv = (d.services?.byRevenue || [])[0], pr = (d.products?.byQty || d.products?.byRevenue || [])[0], br = (pt.breeds || [])[0];
  if (sv || pr || br) {
    const cards = [sv && ["stetho", "Yılın hizmeti", sv.name, fill("{n} kez", {n: n(sv.count)})], pr && ["box", "Yılın ürünü", pr.name, fill("{n} adet", {n: n(pr.qty)})], br && ["paw", "En sık gelen ırk", br.name, fill("{n} hasta", {n: n(br.count)})]].filter(Boolean);
    S.push({tone: "coral", art: "stars", say: sv ? fill("Yılın hizmeti: {s}.", {s: sv.name}) : "",
      html: `<span class="yr-kicker">${ic("trophy", 16)} ${T("Yılın yıldızları")}</span><h3>${T("En çok tercih edilenler")}</h3>
        <div class="yr-podium">${cards.map((c, i) => `<div style="--i:${i}">${ic(c[0], 26)}<small>${T(c[1])}</small><strong>${esc(c[2])}</strong><span>${c[3]}</span></div>`).join("")}</div>`});
  }

  const team = (d.staff || []).filter(x => x.name && ((x.exams || 0) + (x.appointments || 0) + (x.salesCount || x.count || 0)) > 0)
    .sort((a, b) => ((b.exams || 0) + (b.appointments || 0)) - ((a.exams || 0) + (a.appointments || 0))).slice(0, 3);
  if (team.length) {
    const ini = s => String(s).replace(/^(Vet\.?\s*Hek\.?|Dr\.?|Uzm\.?)\s*/i, "").split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join("").toUpperCase();
    S.push({tone: "ocean", art: "team", say: fill("Bu başarının arkasında ekibiniz var. Teşekkürler {names}.", {names: team.map(x => x.name).join(", ")}),
      html: `<span class="yr-kicker">${ic("users", 16)} ${T("Ekibiniz")}</span><h3>${T("Yılın emekçileri")}</h3>
        <div class="yr-team">${team.map((x, i) => `<div style="--i:${i}"><span class="yr-av">${esc(ini(x.name))}</span><strong>${esc(x.name)}</strong>
          <small>${x.exams ? `${esc(n(x.exams))} ${T("muayene")}` : ""}${x.exams && x.appointments ? " · " : ""}${x.appointments ? `${esc(n(x.appointments))} ${T("randevu")}` : ""}</small></div>`).join("")}</div>`});
  }

  const news = newsSlide(rel, api, per, lang, n, fill);
  if (news) S.push(news);
  S.push(outroSlide(api, per, fill, "pets"));
  return S;
}

function introSlide(api, per, clinic, fill, scene, line) {
  const T = api.tr;
  return {tone: "dawn", art: scene, intro: true, say: fill("{clinic} için {year} yılı özeti. Hadi birlikte bakalım.", {clinic, year: per.year}),
    html: `<div class="yr-intro">${logo(T)}<span class="yr-kicker">${ic("sparkle", 16)} ${T("YIL ÖZETİ")}</span>
      <div class="yr-bigyear">${String(per.year).split("").map((x, i) => `<span style="--i:${i}">${x}</span>`).join("")}</div>
      <h2>${esc(clinic)}</h2><p>${line}</p></div>`};
}

// Yönetimin o yıl yayımladığı notlar önce (en çok 6), kalan yer yerleşik öne çıkanlarla dolar; toplam 12 kart.
function newsSlide(rel, api, per, lang, n, fill) {
  const T = api.tr;
  const built = (HIGHLIGHTS[per.year] || []).map(h => ({icon: h[0], title: un(T(h[1])), text: un(T(h[2]))}));
  const seen = new Set(built.map(x => x.title.toLocaleLowerCase(lang))), admin = [];
  for (const r of rel || []) {
    const t = String(r.title || "").trim();
    if (!t || seen.has(t.toLocaleLowerCase(lang))) continue;
    seen.add(t.toLocaleLowerCase(lang));
    admin.push({icon: "sparkle", title: t, text: String(r.body || "").replace(/\s+/g, " ").trim().slice(0, 120)});
  }
  const items = [...admin, ...built];
  if (!items.length) return null;
  const shown = [...admin.slice(0, 6), ...built, ...admin.slice(6)].slice(0, 12);
  return {tone: "night", art: "news", long: true, say: fill("Bu yıl VetZimo'ya {n} yenilik geldi. Öne çıkanlar: {list}.", {n: n(items.length), list: shown.slice(0, 4).map(x => x.title).join(", ")}),
    html: `<span class="yr-kicker">${ic("sparkle", 16)} VetZimo · ${esc(per.year)}</span><h3>${(fill("{year} yılında gelen yenilikler", {year: per.year}))}</h3>
      <div class="yr-news">${shown.map((x, i) => `<div style="--i:${i}"><span>${ic(x.icon, 20)}</span><div><strong>${esc(x.title)}</strong>${x.text ? `<small>${esc(x.text)}</small>` : ""}</div></div>`).join("")}</div>
      ${items.length > shown.length ? `<p class="yr-sub">${(fill("ve {n} yenilik daha", {n: n(items.length - shown.length)}))}</p>` : ""}`};
}

function outroSlide(api, per, fill, scene, line) {
  const T = api.tr;
  return {tone: "dawn", art: scene, outro: true, say: fill("Bu güzel yıl için teşekkürler. {next} yılında da yanınızdayız. Yenilikler hakkında bilgi almak isterseniz aşağıdaki düğmeye dokunun, sizi arayalım.", {next: per.year + 1}),
    html: `<div class="yr-intro">${logo(T)}<span class="yr-kicker">${ic("heart", 16)} ${T("Teşekkürler")}</span>
      <h2>${(fill("{next}'de de yanınızdayız.", {next: per.year + 1}))}</h2>
      <p>${line || T("Can dostlarına iyi bakan herkese, harika bir yıl için teşekkür ederiz.")}</p>
      <div class="yr-info-box"><button type="button" class="yr-info" data-act="info">${ic("phone", 20)}<span>${T("Yenilikler hakkında bilgi almak için tıklayın")}</span></button>
        <p class="yr-info-msg" data-info-msg role="status" aria-live="polite"></p></div>
      <div class="yr-end"><button type="button" data-act="replay">${ic("replay", 18)} ${T("Yeniden izle")}</button><button type="button" data-act="close" class="ghost">${T("Kapat")}</button></div></div>`};
}

/** Büyükbaş yıl özeti slaytları (tutar yok; yalnız sayım ve adlar). */
export function buildLvSlides(d, rel, api, per) {
  const T = api.tr, lang = (document.documentElement.lang || "tr").slice(0, 2);
  const nf = numberFmt(lang), n = v => nf.format(Math.round(v || 0));
  const cnt = v => `<b class="yr-count" data-count="${Math.round(v || 0)}" data-fmt="int">${esc(n(v))}</b>`;
  const fill = (s, map) => Object.entries(map).reduce((a, [x, y]) => a.split(`{${x}}`).join(y && y.h !== undefined ? y.h : esc(y)), T(s));
  const clinic = api.clinic || un(T("Kliniğiniz"));
  const an = d.animals || {}, rp = d.repro || {}, hl = d.health || {};
  const S = [introSlide(api, per, clinic, fill, "barn", T("Sürülerin sağlığı, saha emeği ve verimli bir yılın hikâyesi."))];

  if ((an.active || 0) > 0 || (d.farms || 0) > 0) {
    const sp = (an.species || []).filter(x => x.active > 0).slice(0, 4), mx = Math.max(1, ...sp.map(x => x.active));
    S.push({tone: "mint", art: "cow", say: fill("{farms} işletmede {n} hayvanın sağlığını takip ettiniz. Bu yıl {new} yeni hayvan kaydedildi.", {farms: n(d.farms), n: n(an.active), new: n(an.new)}),
      html: `<span class="yr-kicker">${ic("cow", 16)} ${T("Sürüleriniz")}</span>
        <div class="yr-hero">${cnt(an.active)}<span>${T("hayvan takipte")}</span></div>
        <p class="yr-sub">${fill("{farms} işletme · {new} yeni kayıt", {farms: {h: `<strong>${esc(n(d.farms))}</strong>`}, new: {h: `<strong>${esc(n(an.new))}</strong>`}})}</p>
        <div class="yr-bars">${sp.map((x, i) => `<div class="yr-bar" style="--i:${i};--w:${Math.max(6, x.active / mx * 100)}%"><span>${T(x.name)}</span><i></i><b>${esc(n(x.active))}</b></div>`).join("")}</div>`});
  }
  const repro = [["heart", "Tohumlama", rp.inseminations], ["star", "Gebe sonucu", rp.pregnant], ["paw", "Doğum", rp.calvings], ["clock", "Senkronizasyon", rp.protocols || rp.syncs]].filter(x => x[2] > 0);
  if (repro.length) S.push({tone: "berry", art: "cow", say: fill("Üremede verimli bir yıl: {ins} tohumlama, {preg} gebe sonucu ve {calv} doğum.", {ins: n(rp.inseminations), preg: n(rp.pregnant), calv: n(rp.calvings)}),
    html: `<span class="yr-kicker">${ic("heart", 16)} ${T("Üreme ve doğum")}</span><h3>${T("Yeni hayatlar, yeni umutlar")}</h3>
      <div class="yr-tiles">${repro.map((x, i) => `<div class="yr-tile" style="--i:${i}">${ic(x[0], 22)}${cnt(x[2])}<span>${T(x[1])}</span></div>`).join("")}</div>`});
  const health = [["stetho", "Vaka", hl.cases], ["shield", "İyileşen vaka", hl.healed], ["syringe", "İlaç uygulaması", hl.treatments], ["shield", "Aşı", hl.vaccines], ["paw", "Tırnak bakımı", hl.hoof], ["heart", "Meme sağlığı kaydı", hl.mastitis]].filter(x => x[2] > 0).slice(0, 6);
  if (health.length) S.push({tone: "ocean", art: "care", say: fill("{cases} vakaya baktınız ve {tr} uygulama yaptınız.", {cases: n(hl.cases), tr: n(hl.treatments)}),
    html: `<span class="yr-kicker">${ic("stetho", 16)} ${T("Sürü sağlığı")}</span><h3>${T("Sahada şifa")}</h3>
      <div class="yr-tiles">${health.map((x, i) => `<div class="yr-tile" style="--i:${i}">${ic(x[0], 22)}${cnt(x[2])}<span>${T(x[1])}</span></div>`).join("")}</div>`});
  const tf = (d.topFarms || [])[0];
  if ((d.visits || 0) > 0 || (d.milkLiters || 0) > 0) S.push({tone: "violet", art: "route", say: fill("Yıl boyunca {v} saha ziyareti yaptınız.", {v: n(d.visits)}) + (tf ? " " + fill("En sık gittiğiniz işletme {f}.", {f: tf.name}) : ""),
    html: `<span class="yr-kicker">${ic("globe", 16)} ${T("Saha")}</span><h3>${T("Yollarda geçen bir yıl")}</h3>
      <div class="yr-facts">${d.visits ? `<div><small>${T("Saha ziyareti")}</small>${cnt(d.visits)}</div>` : ""}${d.milkLiters ? `<div><small>${T("Kayıtlı süt (litre)")}</small>${cnt(d.milkLiters)}</div>` : ""}${tf ? `<div><small>${T("En sık ziyaret")}</small><strong>${esc(tf.name)}</strong></div>` : ""}</div>`});
  const tl = (d.timeline || []).filter(x => /^\d{4}-\d{2}$/.test(x.key || ""));
  const busyM = tl.reduce((a, x) => (x.count || 0) > (a?.count || 0) ? x : a, null);
  if (busyM) {
    const mx = Math.max(1, ...tl.map(x => x.count || 0));
    S.push({tone: "gold", art: "calendar", say: fill("En yoğun ayınız {m} oldu.", {m: monthName(busyM.key, lang)}),
      html: `<span class="yr-kicker">${ic("calendar", 16)} ${T("Takvim")}</span><h3>${T("Yılın ritmi")}</h3>
        <div class="yr-months">${tl.map((x, i) => `<div style="--i:${i};--h:${Math.max(4, (x.count || 0) / mx * 100)}%" class="${x === busyM ? "top" : ""}"><i></i><span>${esc(monthName(x.key, lang).slice(0, 3))}</span></div>`).join("")}</div>
        <div class="yr-facts"><div><small>${T("En yoğun ay")}</small><strong>${esc(monthName(busyM.key, lang))}</strong></div></div>`});
  }
  const pr = (d.products || [])[0];
  if (pr || tf) S.push({tone: "coral", art: "stars", say: pr ? fill("Yılın en çok kullanılan ürünü: {p}.", {p: pr.name}) : "",
    html: `<span class="yr-kicker">${ic("trophy", 16)} ${T("Yılın yıldızları")}</span><h3>${T("En çok tercih edilenler")}</h3>
      <div class="yr-podium">${[pr && ["box", "Yılın ürünü", pr.name, fill("{n} uygulama", {n: n(pr.count)})], tf && ["cow", "En sık ziyaret edilen işletme", tf.name, fill("{n} ziyaret", {n: n(tf.count)})]].filter(Boolean).map((c, i) => `<div style="--i:${i}">${ic(c[0], 26)}<small>${T(c[1])}</small><strong>${esc(c[2])}</strong><span>${c[3]}</span></div>`).join("")}</div>`});
  const vets = (d.vets || []).filter(x => x.name);
  if (vets.length) {
    const ini = s => String(s).replace(/^(Vet\.?\s*Hek\.?|Dr\.?|Uzm\.?)\s*/i, "").split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join("").toUpperCase();
    S.push({tone: "ocean", art: "team", say: fill("Bu başarının arkasında ekibiniz var. Teşekkürler {names}.", {names: vets.map(x => x.name).join(", ")}),
      html: `<span class="yr-kicker">${ic("users", 16)} ${T("Ekibiniz")}</span><h3>${T("Yılın emekçileri")}</h3>
        <div class="yr-team">${vets.map((x, i) => `<div style="--i:${i}"><span class="yr-av">${esc(ini(x.name))}</span><strong>${esc(x.name)}</strong><small>${esc(n(x.visits))} ${T("saha ziyareti")}</small></div>`).join("")}</div>`});
  }
  const news = newsSlide(rel, api, per, lang, n, fill);
  if (news) S.push(news);
  S.push(outroSlide(api, per, fill, "milk", T("Sürülere emek veren tüm ekibe, verimli bir yıl için teşekkür ederiz.")));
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
  const voicesReady = loadVoices();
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
      const f = [...ov.querySelectorAll("button,a[href]")].filter(b => b.offsetParent);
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
    const url = api.summaryUrl ? api.summaryUrl(per) : "/api/clinic/year-review?" + q;
    [data, rel] = await Promise.all([api.fetch(url), api.fetch("/api/ops/releases?year=" + per.year).then(r => r.items || []).catch(() => [])]);
    if (seg(api) === "lv") data = {...data, segment: "lv"};
  } catch (e) {
    if (closed) return;
    ov.querySelector(".yr-frame").innerHTML = `<div class="yr-loading"><p>${e.message ? esc(e.message) : T("Rapor yüklenemedi.")}</p><button type="button" data-act="close">${T("Kapat")}</button></div>`;
    ov.addEventListener("click", ev => ev.target.closest("[data-act=close]") && close());
    return;
  }
  if (closed) return;
  slides = buildSlides(data, rel, api, per);

  const frame = ov.querySelector(".yr-frame");
  frame.classList.add("yr-ready");
  frame.innerHTML = `<div class="yr-progress">${slides.map(() => "<span><i></i></span>").join("")}</div>
    <div class="yr-top"><span class="yr-brand">${ic("sparkle", 14)} ${esc(api.clinic || "")} · ${esc(per.year)}</span>
      <div class="yr-ctl"><button type="button" data-act="pause" aria-label="${(T("Duraklat"))}">${ic("pause", 18)}</button>
      <button type="button" data-act="sound" aria-label="${(T(sound ? "Sesi kapat" : "Sesi aç"))}">${ic(sound ? "vol" : "mute", 18)}</button>
      <button type="button" data-act="close" aria-label="${(T("Kapat"))}">${ic("x", 18)}</button></div></div>
    <div class="yr-stage">${slides.map((s, i) => `<section class="yr-slide tone-${s.tone}${s.art ? " has-art" : ""}${s.intro || s.outro ? " is-cover" : ""}" aria-hidden="true" data-i="${i}"><div class="yr-copy">${s.html}</div>${art(s.art)}</section>`).join("")}</div>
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
      u.lang = VOICE[lang] || lang;
      const pick = pickVoice(lang, speechSynthesis.getVoices());
      if (pick) u.voice = pick.voice;
      // Akıcı ve anlaşılır: hafif canlı tempo; kadın sesi bulunamazsa ton biraz yükseltilir.
      u.rate = lang === "tr" ? 1.02 : 1; u.pitch = pick?.female ? 1.06 : 1.18; u.volume = 1;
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
    if (e.target.closest("button,a")) return;
    downAt = performance.now();
    holdTimer = setTimeout(() => { held = true; ov.classList.add("yr-paused"); }, 260);
  });
  const release = () => { clearTimeout(holdTimer); if (held) { held = false; ov.classList.toggle("yr-paused", paused); } };
  frame.addEventListener("pointerup", e => {
    const wasHold = performance.now() - downAt > 260; release();
    if (e.target.closest("button,a") || wasHold || !downAt) return;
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
    else if (a === "info") askInfo(b);
    else if (a === "sound") {
      sound = !sound;
      if (sound) { if (!mus) { mus = music(); mus?.start(); } else mus.resume(); voice = "speechSynthesis" in window; say(slides[idx].say); }
      else { mus?.stop(); mus = null; try { voice && speechSynthesis.cancel(); } catch {} voice = false; spoken = true; }
      b.innerHTML = ic(sound ? "vol" : "mute", 18);
      b.setAttribute("aria-label", un(T(sound ? "Sesi kapat" : "Sesi aç")));
    }
  });
  // "Yenilikler hakkında bilgi": yönetim paneline düşer, ekip arar. Günde bir talep; tekrarında bilgi verilir.
  let infoSent = false;
  async function askInfo(btn) {
    const msg = btn.closest(".yr-info-box")?.querySelector("[data-info-msg]");
    if (infoSent || !api.post) return;
    btn.disabled = true; btn.classList.add("busy");
    try {
      const r = await api.post("/api/clinic/year-review/info", {year: per.year, segment: seg(api)});
      infoSent = true; btn.classList.add("done");
      btn.querySelector("span").textContent = un(T("Talebiniz alındı"));
      if (msg) msg.textContent = un(T(r && r.already ? "Talebiniz bugün zaten bize ulaştı; ekibimiz sizi arayacak." : "Teşekkürler! Ekibimiz en kısa sürede sizi arayarak yenilikleri anlatacak."));
    } catch (e) {
      btn.disabled = false;
      if (msg) msg.textContent = e?.message || un(T("Talep gönderilemedi. Lütfen tekrar deneyin."));
    } finally { btn.classList.remove("busy"); }
  }

  if (voice) await Promise.race([voicesReady, new Promise(r => setTimeout(r, 900))]);
  if (closed) return;
  go(0);
  last = performance.now();
  raf = requestAnimationFrame(loop);
}
