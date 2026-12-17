// Klinik Nabzı özel gün temaları denetimi (tests/festive.php tarafından paralel süreçlerle çağrılır).
// Kullanım: node tests/festive-check.mjs <diller,virgüllü> <başlangıç-yılı> <bitiş-yılı>
import { pickTheme, yearPlan, _test } from '../public/festive.js';

const [langs, y0, y1] = process.argv[2] ? [process.argv[2].split(','), +process.argv[3], +process.argv[4]] : [['tr', 'en', 'de', 'fr', 'es', 'it', 'pt', 'nl', 'ru', 'ja', 'ko', 'zh', 'id', 'fa'], 2026, 2028];
const err = [];
const fail = m => { if (err.length < 40) err.push(m); };
const art = _test.art;
const TR_CHARS = /[ğışĞİŞ]/;
const iso = d => d.toISOString().slice(0, 10);
let days = 0, themed = 0;
const seen = new Set();

for (const lang of langs) {
  for (let y = y0; y <= y1; y++) {
    for (let d = new Date(Date.UTC(y, 0, 1)); d.getUTCFullYear() === y; d.setUTCDate(d.getUTCDate() + 1)) {
      const day = iso(d);
      days++;
      let a, b;
      try { a = pickTheme(day, lang); b = pickTheme(day, lang); } catch (e) { fail(`${lang} ${day}: istisna ${e.message}`); continue; }
      if (!a) continue;
      themed++;
      seen.add(a.id);
      if (!b || a.id !== b.id || a.title !== b.title) fail(`${lang} ${day}: kararsız seçim`);
      if (!a.rule.langs.includes(lang)) fail(`${lang} ${day}: başka ülkenin teması ${a.id}`);
      if (!a.title || !a.msg) fail(`${lang} ${day}: ${a.id} başlık/mesaj boş`);
      if (lang !== 'tr' && TR_CHARS.test(a.title + a.msg)) fail(`${lang} ${day}: ${a.id} Türkçe metin sızdı`);
      if (!art[a.art]) fail(`${lang} ${day}: ${a.id} görseli yok (${a.art})`);
      else if (!seen.has('art:' + a.id)) {
        seen.add('art:' + a.id);
        let svg = '';
        try { svg = art[a.art]({ rule: a.rule, ctx: a.ctx }); } catch (e) { fail(`${a.art}: çizim hatası ${e.message}`); }
        if (typeof svg !== 'string' || svg.length < 80 || /undefined|NaN/.test(svg)) fail(`${a.art}: çizim bozuk`);
      }
      if (String(a.tag).match(/undefined|NaN/)) fail(`${lang} ${day}: ${a.id} etiket bozuk`);
      try { const fx = _test.fxHTML(a.fx); if (/undefined|NaN/.test(fx)) fail(`${a.id}: efekt bozuk`); } catch (e) { fail(`${a.id}: efekt hatası ${e.message}`); }
    }
    // Aynı öncelikte iki farklı tema aynı güne denk geliyorsa seçim kimlik sırasına kalır: bunu yasakla (çakışma kuralı net olmalı)
    const plan = yearPlan(y, lang);
    for (let i = 0; i < plan.length; i++) for (let j = i + 1; j < plan.length; j++) {
      const p = plan[i], q = plan[j];
      if (p.id === q.id || p.pri !== q.pri) continue;
      if (p.s <= q.e && q.s <= p.e && p.s.slice(0, 4) === String(y) && diff(p) === diff(q)) fail(`${lang} ${y}: ${p.id} ve ${q.id} aynı öncelik ve sürede çakışıyor`);
    }
  }
}
function diff(p) { return (Date.parse(p.e) - Date.parse(p.s)) / 864e5; }

// Bilinen tarihler (yalnız ilgili dil sürecinde)
const KNOWN = [
  ['tr', '2026-03-20', 'tr-ramazan-bayrami'], ['tr', '2026-03-19', 'tr-ramazan-bayrami'], ['tr', '2026-05-27', 'tr-kurban-bayrami'],
  ['tr', '2026-03-01', 'tr-ramazan'], ['tr', '2026-11-10', 'tr-10-kasim'], ['tr', '2026-10-29', 'tr-29-ekim'], ['tr', '2026-04-23', 'tr-23-nisan'],
  ['tr', '2026-12-31', 'tr-newyear'], ['tr', '2027-01-01', 'tr-newyear'], ['tr', '2026-10-04', 'vet-animal'], ['tr', '2025-03-30', 'tr-ramazan-bayrami'],
  ['en', '2026-12-25', 'en-xmas'], ['de', '2026-12-06', 'de-advent'], ['ru', '2027-01-07', 'ru-rozhdestvo'], ['zh', '2027-02-06', 'zh-chunjie'],
  ['zh', '2026-02-17', 'zh-chunjie'], ['ko', '2026-09-25', 'ko-chuseok'], ['fa', '2026-03-21', 'fa-nowruz'], ['ja', '2026-04-05', 'ja-sakura'],
  ['id', '2026-08-17', 'id-kemerdekaan'], ['en', '2026-10-31', 'en-halloween'], ['fr', '2026-07-14', 'fr-14-juillet'],
];
for (const [l, d, id] of KNOWN) if (langs.includes(l)) { const t = pickTheme(d, l); if (!t || t.id !== id) fail(`${l} ${d}: beklenen ${id}, gelen ${t && t.id}`); }
// Türkçe bayi başka ülkenin bayramını asla görmez
if (langs.includes('tr')) for (const d of ['2026-12-25', '2026-07-14', '2026-10-31', '2027-02-06']) { const t = pickTheme(d, 'tr'); if (t && !t.id.startsWith('tr-') && !t.id.startsWith('vet-')) fail(`tr ${d}: yabancı tema ${t.id}`); }
// Hicri bayramlar her yıl bulunmalı
if (langs.includes('tr')) for (let y = y0; y <= y1; y++) for (const id of ['tr-ramazan-bayrami', 'tr-kurban-bayrami']) if (!yearPlan(y, 'tr').some(p => p.id === id)) fail(`tr ${y}: ${id} hesaplanamadı`);

console.log(JSON.stringify({ ok: err.length === 0, days, themed, themes: [...seen].filter(s => !s.startsWith('art:')).length, err }));
if (err.length) process.exitCode = 1;
