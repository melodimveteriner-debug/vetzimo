// VetZimo · Muayene Asistanı çözümleyicisi. Muayene odasındaki doğal konuşmayı (hekim + hasta sahibi) SOAP alanlarına,
// satış kalemlerine, sonraki adımlara ve hasta sahibine sade bir özete dönüştürür. Tamamen tarayıcıda, ücretsiz ve
// ağ bağlantısı olmadan çalışır; hiçbir metin sunucuya gönderilmez (hekim "Forma aktar" diyene kadar).
import {parseDictation, wordsToNumbers} from "./voice-clinical.js?v=3";

export const fold = s => String(s ?? "").toLocaleLowerCase("tr-TR").replaceAll("ı", "i").normalize("NFD").replace(/\p{M}/gu, "");
const cap = s => s ? s.charAt(0).toLocaleUpperCase("tr-TR") + s.slice(1) : s;
const uniq = a => [...new Set(a.filter(Boolean))];

// Cümle türü ipuçları (katlanmış metinde kelime başı eşleşmesi).
const CUE = {
  history: ["geldi", "sikayeti yok", "sikayet yok", "gundur", "haftadir", "saattir", "aydir", "beri", "dun ", "dunden", "sabahtan", "aksamdan", "geceden", "evde", "yemiyor", "icmiyor", "kusuyor", "kustu", "oksuruyor", "kasiniyor", "topalliyor", "yapamiyor", "hic ", "fark ettik", "fark ettim", "gordum", "gorduk", "oldu", "baslad", "geliyor", "gidiyor"],
  findings: ["genel durum", "dinledi", "dinliyorum", "oskultasyon", "palpasyon", "palpe", "muayenede", "muayene ettim", "bakiyorum", "baktim", "mukoza", "lenf", "kalp ses", "akciger", "solunum ses", "karin hassas", "karni hassas", "agrili", "hassasiyet", "dis tasi", "diseti", "kulak kanal", "kulagi kirli", "gozde", "deride", "derisi", "tuyleri", "kitle", "sislik var", "dehidrate", "ates yuksek", "atesi yuksek", "normal gorunuyor", "temiz", "refleks", "nabiz", "kapiller", "turgor", "ufurum", "raller", "kalp hizi"],
  assessment: ["tani", "teshis", "dusunuyorum", "dusunmekteyim", "muhtemelen", "buyuk ihtimalle", "buyuk olasilikla", "supheleniyorum", "suphe", "gibi gorunuyor", "uyumlu", "olabilir", "kaynakli", "bagli", "enfeksiyonu var", "hastaligi var", "sendromu"],
  tests: ["kan alalim", "kan alacagiz", "tahlil", "hemogram", "biyokimya", "rontgen", "rontgenini", "ultrason", "usg", "idrar tahlili", "idrar ornegi", "diski muayene", "diski ornegi", "test yapal", "testi yapal", "hizli test", "kit test", "sitoloji", "kultur", "antibiyogram", "ekg", "ekokardiyo", "tomografi", "mr cek"],
  plan: ["vereceg", "verecegim", "verelim", "veriyorum", "baslayal", "basliyoruz", "yapacag", "yapiyorum", "yapalim", "kullanacak", "kullanin", "kullansin", "verin", "versin", "icirin", "surun", "damlatin", "damla", "gunde", "sabah aksam", "tok karn", "ac karn", "kez", "serum", "enjeksiyon", "igne", "asi yap", "asisini", "mama", "diyet", "kisitla", "dinlendir", "yikamayin", "yalamasin", "yaka tak", "pansuman", "receteliyorum", "recete", "tablet", "surup", "merhem", "sampuan"],
  owner: ["beslen", "gunde", "sabah", "aksam", "tok karn", "ac karn", "kez", "damlat", "surun", "icirin", "verin", "versin", "kullanin", "kullansin", "mama", "diyet", "su ver", "yikamayin", "yalamasin", "yaka", "dinlen", "gezdirmeyin", "kisitla", "acil", "kotulesirse", "kotulesir", "artarsa", "ararsiniz", "arayin", "getirin"],
};

const TESTS = [
  ["Hemogram", "hemogram", "tam kan", "kan sayimi"], ["Biyokimya", "biyokimya", "karaciger deger", "bobrek deger"],
  ["Röntgen", "rontgen", "radyografi", "film cek"], ["Ultrason", "ultrason", "usg", "ultrasonografi"],
  ["İdrar tahlili", "idrar tahlil", "idrar ornegi", "idrar analiz"], ["Dışkı muayenesi", "diski muayene", "diski ornegi", "diski analiz", "parazit bak"],
  ["Hızlı test", "hizli test", "kit test", "snap test", "parvo test", "fiv", "felv", "giardia test"], ["Sitoloji", "sitoloji", "ince igne"],
  ["Kültür / antibiyogram", "kultur", "antibiyogram"], ["EKG", "ekg", "elektrokardiyo"], ["Ekokardiyografi", "ekokardiyo", "kalp ultrason"],
  ["Tomografi", "tomografi", "bt cek"], ["MR", "mr cek", "manyetik rezonans"], ["Kan gazı", "kan gazi"], ["Göz testi", "floresein", "schirmer"],
];

// Seçmeli alanlar: muayene formundaki değerlerle birebir.
const MUCOUS = [["Soluk", ["soluk", "anemik", "beyaz"]], ["Siyanotik", ["siyanotik", "morarmis", "mor "]], ["İkterik", ["ikterik", "sari", "sarilik"]], ["Hiperemik", ["hiperemik", "kirmizi", "kizarik", "konjesyon"]], ["Pembe", ["pembe", "normal"]]];
const HYD = [["Ağır (≥%10)", ["agir dehidr", "ciddi dehidr", "yuzde on", "%10", "% 10"]], ["Orta (%7-9)", ["orta dehidr", "orta derece dehidr", "yuzde yedi", "yuzde sekiz", "%7", "%8"]], ["Hafif (%5-6)", ["hafif dehidr", "yuzde bes", "yuzde alti", "%5", "%6"]], ["Yok (<%5)", ["dehidrasyon yok", "dehidrate degil", "hidrasyon normal", "hidrasyonu iyi"]]];
const BCS = ["", "1/9 Kaşektik", "2/9 Çok zayıf", "3/9 Zayıf", "4/9 İdeal", "5/9 İdeal", "6/9 Kilolu", "7/9 Kilolu", "8/9 Obez", "9/9 Morbid obez"];
const MCS = [["Ciddi kas kaybı", ["ciddi kas kaybi", "belirgin kas kaybi"]], ["Orta kas kaybı", ["orta kas kaybi"]], ["Hafif kas kaybı", ["hafif kas kaybi"]], ["Normal", ["kas kondisyonu normal", "kas kondisyonu iyi", "kas yapisi normal"]]];

const has = (f, pats) => pats.some(p => f.includes(p));
const cueScore = (f, key) => CUE[key].reduce((n, p) => n + (f.includes(p) ? 1 : 0), 0);

/** Konuşmayı cümlelere ayırır (noktalama, tanıyıcının kesin sonuç sınırları ve "tamam / evet" gibi dönüşler). */
export function sentences(text) {
  return String(text ?? "").replace(/\s+/g, " ").split(/(?<=[.!?…])\s+|\s*\n+\s*|\s*\|\s*/).map(s => s.trim()).filter(s => s.replace(/[^\p{L}\p{N}]/gu, "").length > 2);
}

function numberAfter(f, keys, min, max) {
  for (const k of keys) {
    const i = f.indexOf(k);
    if (i < 0) continue;
    const m = /^[^\d]{0,24}?(\d+(?:[.,]\d+)?)/.exec(f.slice(i + k.length));
    if (!m) continue;
    const v = Number(m[1].replace(",", "."));
    if (v >= min && v <= max) return v;
  }
  return null;
}

/** Katalogdan (ürün, hizmet, aşı) konuşmada geçen kalemleri bulur. Adın anlamlı sözcüklerinin tümü sırasıyla geçmelidir. */
export function matchCatalog(text, catalog, maxItems = 25) {
  const f = " " + fold(wordsToNumbers(fold(text))).replace(/[^a-z0-9%]+/g, " ") + " ";
  const STOP = new Set(["ve", "ile", "mg", "ml", "gr", "g", "kg", "adet", "tablet", "tb", "tab", "x", "li", "lu", "lik", "luk", "the", "for", "kedi", "kopek", "icin", "kutu", "flakon", "doz", "cc", "%"]);
  const found = [];
  for (const item of catalog) {
    if (!item?.name) continue;
    const words = fold(item.name).replace(/[^a-z0-9]+/g, " ").split(" ").filter(w => w.length > 1 && !STOP.has(w) && !/^\d+$/.test(w));
    if (!words.length) continue;
    // Ürün adının ilk 1–2 ayırt edici sözcüğü yeterlidir (ör. "Synulox 250 mg 10 tablet" → "synulox").
    const need = words.slice(0, words[0].length >= 5 ? 1 : 2);
    let pos = -1, ok = true;
    for (const w of need) {
      const re = new RegExp(" " + w.slice(0, Math.max(4, Math.min(w.length, w.length - 2))).replace(/[.*+?^${}()|[\]\\]/g, "\\$&"), "g");
      re.lastIndex = pos + 1;
      const m = re.exec(f);
      if (!m) { ok = false; break; }
      pos = m.index;
    }
    if (!ok) continue;
    // Miktar: "iki kutu synulox", "synulox 2 kutu" — adın geçtiği her yerde aranır, en büyüğü alınır.
    let qty = 1;
    const head = " " + need[0].slice(0, Math.max(4, Math.min(need[0].length, need[0].length - 2)));
    for (let k = f.indexOf(head); k >= 0; k = f.indexOf(head, k + 1)) {
      const q = /(\d{1,2})\s+(kutu|adet|sise|tup|paket|flakon|doz)\s*$/.exec(f.slice(Math.max(0, k - 18), k + 1)) || /^\s*\S+\s+(\d{1,2})\s+(kutu|adet|sise|tup|paket|flakon)/.exec(f.slice(k, k + 30));
      if (q) qty = Math.max(qty, Math.min(20, Number(q[1])));
    }
    const after = f.slice(pos, pos + 70), before = f.slice(Math.max(0, pos - 45), pos);
    const negated = /\b(vermeyelim|gerek yok|yapmayalim|istemiyor|vermeyecegiz|kullanmayin|yapmayacagiz|ertelen)/.test(after);
    // Gelecekte yapılacak ("bir ay sonra karma aşı için getirin") → bugünkü kalem değil, sonraki adım.
    const future = /\b(sonra|haftaya|gelecek|ileride|bir dahaki|tekrar getir|tekrar gel|iyilesince|ay icinde)/.test(before + " " + after.slice(0, 40)) && !/\b(bugun|simdi|su an|hemen)\b/.test(before + " " + after.slice(0, 30));
    found.push({id: item.id, name: item.name, kind: item.kind || "", qty, at: pos, checked: !negated && !future, future: future && !negated, price: item.price ?? ""});
  }
  // Aynı kalemi bir kez, konuşmadaki sıraya göre; kısa adların uzun adın parçası olarak eşleşmesini ele.
  const out = [];
  for (const x of found.sort((a, b) => a.at - b.at || b.name.length - a.name.length)) {
    if (out.some(o => o.id === x.id)) continue;
    if (out.some(o => o.at === x.at && fold(o.name).includes(fold(x.name)))) continue;
    out.push(x);
  }
  return out.slice(0, maxItems);
}

function controlDate(f, now) {
  const p = parseDictation(f.replace(/\b(tekrar gel\w*|tekrar getir\w*|getirin|bir daha bak\w*|tekrar bak\w*|kontrole gel\w*|kontrole getir\w*)\b/g, " "), now);
  if (p.fields.next) return p;
  // "3 gün sonra tekrar getirin", "haftaya kontrole gelin", "bir hafta sonra görelim"
  const g = /(\d+|bir|iki|uc|dort|bes|alti|yedi|on)\s+(gun|hafta|ay)\s+(sonra|icinde)[^.]{0,40}?(gel|getir|kontrol|gorel|bakal|gorus)/.exec(f);
  if (g) return parseDictation("kontrol " + g[1] + " " + g[2] + " sonra", now);
  if (/\bhaftaya\b[^.]{0,30}(gel|getir|kontrol|gorel|bakal)/.test(f)) return parseDictation("kontrol haftaya", now);
  if (/\byarin\b[^.]{0,30}(gel|getir|kontrol|gorel|bakal)/.test(f)) return parseDictation("kontrol yarin", now);
  return p;
}

/**
 * Konuşmanın tamamını çözümler.
 * ctx: {catalog: [{id,name,kind,price}], patient: {name, species}, owner: {name}, clinic: string, now: Date}
 * Dönüş: {fields, items, tests, next, ownerSummary, transcript, stats}
 */
export function analyzeVisit(transcript, ctx = {}) {
  const now = ctx.now || new Date();
  const text = String(transcript ?? "").replace(/[ \t]+/g, " ").trim();
  const sents = sentences(text);
  // Soru cümleleri ve koşullu uyarılar ("kanlı ishal olursa arayın") semptom sayılmaz.
  const COND = /(olursa|artarsa|ederse|gorurseniz|kotulesirse|durumunda|baslarsa|yaparsa|olmazsa)/;
  const clinical = sents.filter(s => !/\?\s*$/.test(s) && !COND.test(fold(s))).join(". ");
  const base = parseDictation(clinical, now);
  const ftext = fold(text);
  // Hekim bölüm başlıklarıyla dikte ettiyse (en az iki başlık) dikte çözümleyicisinin bölümleri kullanılır.
  const headers = (ftext.match(/(^|[.:;|]\s*)(sikayet|anamnez|bulgular?|muayene bulgu|tani|teshis|tedavi|plan)\b/g) || []).length;
  const fields = {};
  for (const k of ["weight", "temperature", "pulse", "respiratory", "symptoms"]) if (base.fields[k]) fields[k] = base.fields[k];
  if (headers >= 2) for (const k of ["complaint", "findings", "assessment", "tests", "plan"]) if (base.fields[k]) fields[k] = base.fields[k];
  const bucket = {history: [], findings: [], assessment: [], tests: [], plan: []};
  const ownerLines = [];
  const FILL = /^(merhaba|hos geldiniz|buyrun|tamam|peki|evet|hayir|tesekkur|gecmis olsun|iyi gunler|kolay gelsin|simdi|bakalim|bir bakalim|gel bakalim|aferin)\b/;
  for (const s of sents) {
    if (/\?\s*$/.test(s)) continue;
    const f = " " + fold(wordsToNumbers(fold(s))) + " ";
    const words = f.trim().split(/\s+/).filter(w => !FILL.test(w) && w.length > 1);
    if (words.length < 2 || FILL.test(f.trim()) && words.length < 4) continue;
    const scores = Object.fromEntries(["history", "findings", "assessment", "tests", "plan"].map(k => [k, cueScore(f, k)]));
    const best = Object.entries(scores).sort((a, b) => b[1] - a[1])[0];
    if (best[1] > 0) bucket[best[0]].push(s.replace(/^(tamam|peki|evet|simdi|şimdi)[,\s]+/i, ""));
    if (cueScore(f, "owner") >= 2 || COND.test(f) && /(arayin|getirin|gelin)/.test(f)) ownerLines.push(s);
  }
  const join = a => uniq(a.map(x => cap(x.replace(/[.!?…]+$/, "").trim()))).join(". ");
  if (!fields.complaint && bucket.history.length) fields.complaint = join(bucket.history);
  if (!fields.findings && bucket.findings.length) fields.findings = join(bucket.findings);
  if (!fields.assessment && bucket.assessment.length) fields.assessment = join(bucket.assessment);
  if (!fields.plan && bucket.plan.length) fields.plan = join(bucket.plan);
  const ff = " " + fold(wordsToNumbers(fold(clinical))) + " ";
  // Seçmeli alanlar
  const mi = ff.search(/mukoza/);
  if (mi >= 0) { const w = ff.slice(mi, mi + 50); const hit = MUCOUS.find(([, p]) => has(w, p)); if (hit) fields.mucous = hit[0]; }
  const hyd = HYD.find(([, p]) => has(ff, p)); if (hyd) fields.hydration = hyd[0];
  const crt = numberAfter(ff, ["kapiller dolum", "kapiller geri dolum", "crt"], 0, 10); if (crt !== null) fields.crt = String(crt);
  const bcs = numberAfter(ff, ["vucut kondisyon skoru", "kondisyon skoru", "bcs", "beden kondisyon"], 1, 9); if (bcs !== null && Number.isInteger(bcs)) fields.bcs = BCS[bcs];
  const mcs = MCS.find(([, p]) => has(ff, p)); if (mcs) fields.mcs = mcs[0];
  const pain = numberAfter(ff, ["agri skoru", "agri puani", "agri derecesi"], 0, 10); if (pain !== null && Number.isInteger(pain)) fields.pain = String(pain);
  // Tetkikler
  const tests = TESTS.filter(([, ...p]) => has(ff, p)).map(([n]) => n);
  if (tests.length && !fields.tests) fields.tests = tests.join(", ");
  // Problem listesi: semptomlar + değerlendirme ilk cümlesi
  const probs = uniq([...(fields.symptoms ? fields.symptoms.split(/;\s*yok:/)[0].split(/,\s*/) : []).map(cap)]);
  if (probs.length) fields.problems = probs.join("\n");
  // Kontrol tarihi
  const nd = controlDate(ff, now);
  if (nd.fields.next) fields.next = nd.fields.next;
  const tm = /kontrol[^.]{0,40}?saat\s*(\d{1,2})(?:[:.\s](\d{2}))?/.exec(ff);
  if (tm && Number(tm[1]) < 24) fields.nextTime = String(tm[1]).padStart(2, "0") + ":" + (tm[2] && Number(tm[2]) < 60 ? tm[2] : "00");
  // Başlık
  const dx = diagnosis(fields.assessment || "");
  fields.title = dx && dx.length <= 60 ? dx : (probs[0] ? probs.slice(0, 2).join(", ") : "Genel muayene");
  for (const k of Object.keys(fields)) if (typeof fields[k] === "string") fields[k] = fields[k].slice(0, 4000);
  const items = matchCatalog(text, ctx.catalog || []);
  const summary = ownerSummary({fields, items, ownerLines, ctx});
  const nextSteps = [];
  if (fields.next) nextSteps.push({type: "control", date: fields.next, time: fields.nextTime || ""});
  for (const i of items) if (i.future) nextSteps.push({type: "planned", name: i.name, id: i.id});
  for (const t of tests) nextSteps.push({type: "test", name: t});
  return {fields, items, tests, nextSteps, next: fields.next || "", ownerSummary: summary, ownerLines, transcript: text,
    stats: {sentences: sents.length, words: text ? text.split(" ").length : 0, filled: Object.keys(fields).length, items: items.length}};
}

const HEDGE = new Set(["buyuk", "ihtimalle", "olasilikla", "muhtemelen", "dusunuyorum", "dusunmekteyim", "dusunuyoruz", "supheleniyorum", "supheleniyoruz", "gibi", "gorunuyor", "olabilir", "bence", "tanisi", "tani", "teshis", "on", "ile", "uyumlu", "bir", "var", "mevcut", "olarak"]);
/** Değerlendirme cümlesinden kısa tanı adı: "Büyük ihtimalle gastroenterit düşünüyorum" → "Gastroenterit". */
export function diagnosis(assessment) {
  const first = String(assessment || "").split(/[.;]/)[0];
  const kept = first.split(/\s+/).filter(w => w && !HEDGE.has(fold(w).replace(/[^a-z]/g, "")));
  return cap(kept.join(" ").replace(/[,\s]+$/, "").trim());
}

/** Hasta sahibine sade dilde özet (tıbbi kısaltma yok; kısa, SMS'e uygun). */
export function ownerSummary({fields, items, ownerLines, ctx = {}}) {
  const name = ctx.patient?.name || "";
  const L = [];
  L.push((ctx.owner?.name ? "Sayın " + ctx.owner.name + ", " : "") + (name ? name + " bugün muayene edildi." : "Bugünkü muayenenin özeti:"));
  const vit = [];
  if (fields.weight) vit.push("kilo " + String(fields.weight).replace(".", ",") + " kg");
  if (fields.temperature) vit.push("ateş " + String(fields.temperature).replace(".", ",") + " °C");
  if (vit.length) L.push("Ölçümler: " + vit.join(", ") + ".");
  const dx = diagnosis(fields.assessment);
  if (dx) L.push("Ön değerlendirme: " + dx + ".");
  const done = items.filter(i => i.checked).map(i => i.name);
  if (done.length) L.push("Yapılan / verilenler: " + done.join(", ") + ".");
  if (fields.tests) L.push("İstenen tetkikler: " + fields.tests + ".");
  const home = uniq(ownerLines.map(s => cap(s.replace(/^(tedavi|plan|öneri|oneri)\s*:\s*/i, "").replace(/^(evde|eve gidince|evde de)[,\s]+/i, "").replace(/[.!?…]+$/, "").trim()))).slice(0, 4);
  if (home.length) L.push("Evde: " + home.join(". ") + ".");
  if (fields.next) {
    const [y, m, d] = fields.next.split("-");
    L.push("Kontrol: " + d + "." + m + "." + y + (fields.nextTime ? " saat " + fields.nextTime : "") + ".");
  }
  L.push("Durumu kötüleşirse lütfen bizi arayın." + (ctx.clinic ? " " + ctx.clinic : ""));
  return L.join("\n");
}
