// Faturadan stok girişi okuyucusu: konumlu kelimelerden (PDF metin katmanı veya OCR) kalem adı, adet, birim fiyat, iskonto,
// KDV, lot/SKT ve belge toplamları doğru çıkmalı; KDV dahil/hariç belge toplamından kendiliğinden bulunmalı; bedelsiz
// (mal fazlası) satırlar ücretli satıra katılmalı. OCR gürültüsü (yapışık "TL", kayan satırlar, çerçeve çizgisi "|",
// ad sonunda kırıntı harfler) sonucu bozmamalı. Rastgele faturalar 8 işlemde okunur. Tüm firma/ürün adları uydurmadır.
import assert from 'node:assert/strict';
import {readFileSync, existsSync} from 'node:fs';
import {fork} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import * as R from '../public/invoice-read.js';
import {LINES as FIX, totals as fixTotals} from './fixtures/efatura-ornek.mjs';

const r2 = n => Math.round(n * 100) / 100;
const trn = (n, d = 2) => n.toLocaleString('tr-TR', {minimumFractionDigits: d, maximumFractionDigits: d});

// Basit sözde rastgele üreteç (tekrarlanabilir)
function rng(seed) { let s = seed >>> 0 || 1; return () => (s = (s * 1103515245 + 12345) & 0x7fffffff) / 0x7fffffff; }

/** Bir satır metnini verilen x'ten başlayarak kelimelere böler. */
function put(out, text, x, y, {h = 10, cw = 5.4, p = 0, noise = null} = {}) {
  let cx = x;
  for (const t of String(text).split(/\s+/).filter(Boolean)) {
    const w = t.length * cw;
    const dy = noise ? (noise() - 0.5) * h * 0.25 : 0;
    out.push({t, x0: cx, x1: cx + w, y0: y - h + dy, y1: y + dy, p});
    cx += w + h * 0.35;
  }
}
const putR = (out, text, xr, y, o) => put(out, text, xr - String(text).length * (o?.cw || 5.4), y, o);

/** GİB e-Fatura görünümünde konumlu kelimeler (fiyatlar KDV hariç). */
function efaturaWords(lines, {ocr = false, seed = 1} = {}) {
  const n = ocr ? rng(seed) : null, o = {noise: n};
  const W = [];
  const money = v => trn(v) + (ocr && n() < 0.5 ? 'TL' : ' TL');
  put(W, 'Örnek Evcil Ürünleri San. ve Tic. A.Ş.', 40, 40, o);
  put(W, 'Deneme Mah. Test Sok. No:1 İSTANBUL', 40, 54, o);
  put(W, 'VKN: 1234567890', 40, 68, o);
  put(W, 'e-FATURA', 300, 90, o);
  put(W, 'SAYIN', 40, 110, o); put(W, 'DENEME VETERİNER KLİNİĞİ', 40, 124, o);
  put(W, 'Fatura No:', 420, 110, o); put(W, 'TST2026000000123', 500, 110, o);
  put(W, 'Fatura Tarihi:', 420, 124, o); put(W, '12-08-2026', 500, 124, o);
  put(W, 'ETTN: 0a1b2c3d-1111-4222-8333-944455566677', 40, 150, o);
  // Başlık (iki satırlı hücreler)
  const H = [['Sıra', 'No', 30], ['Satıcı Mal', 'Hizmet Kodu', 62], ['Mal Hizmet', '', 140], ['Barkod No', '', 330], ['Miktar', '', 410],
    ['Birim', 'Fiyat', 460], ['İskonto', 'Oranı', 525], ['İskonto', 'Tutarı', 575], ['KDV', 'Oranı', 640], ['KDV', 'Tutarı', 690], ['Mal Hizmet', 'Tutarı', 755]];
  for (const [a, b, x] of H) { put(W, a, x, 178, o); if (b) put(W, b, x, 190, o); }
  let y = 214;
  lines.forEach((l, i) => {
    const g = r2(l.q * l.p), da = r2(g * l.d / 100), va = r2((g - da) * l.v / 100);
    put(W, String(i + 1), 34, y, o);
    const [c1, c2] = l.code.split('-');
    put(W, c1 + '-', 62, y, o); put(W, c2, 62, y + 12, o);
    // Uzun adlar iki satıra kayar
    const words = l.name.split(' '), half = words.length > 4 ? Math.ceil(words.length / 2) : words.length;
    put(W, words.slice(0, half).join(' '), 140, y, o);
    if (half < words.length) put(W, words.slice(half).join(' '), 140, y + 12, o);
    put(W, (ocr && n() < 0.3 ? '|' : '') + l.barcode, 330, y, o);
    putR(W, l.q.toFixed(1).replace('.', ','), 440, y, o); putR(W, 'Adet', 440, y + 12, o);
    putR(W, money(l.p), 515, y, o);
    putR(W, '%' + trn(l.d), 565, y, o);
    putR(W, money(da), 630, y, o);
    putR(W, '%' + trn(l.v), 680, y, o);
    putR(W, money(va), 745, y, o);
    putR(W, money(g), 815, y, o);
    if (ocr && n() < 0.4) put(W, ['es', 'Re', 'o', 'n'][Math.floor(n() * 4)], 140 + 5.4 * 30, y + 6 + n() * 14, o); // satır içindeki kenarlık kırıntısı (gerçek fotoğraftaki gibi)
    y += 40;
  });
  const t = fixTotals(lines);
  const tot = [['Mal Hizmet Toplam Tutarı', t.goods], ['Toplam İskonto', t.disc], ['KDV Matrahı', t.base],
    ['Hesaplanan KDV(%20)', t.vat], ['Vergiler Dahil Toplam Tutar', t.payable], ['Ödenecek Tutar', t.payable]];
  y += 10;
  for (const [k, v] of tot) { put(W, k, 470, y, o); putR(W, money(v), 815, y, o); y += 14; }
  return W;
}

/** Depo ekstresi görünümü: fiyatlar KDV dahil, alt satırda lot¦SKT, bedelsiz satırlar 0,00. */
function ekstreWords(rows, {ocr = false, seed = 1} = {}) {
  const n = ocr ? rng(seed) : null, o = {noise: n};
  const W = [];
  put(W, 'DENEME VETERİNER ECZA DEPOSU', 40, 40, o);
  put(W, 'Cari Hesap Ekstresi', 40, 56, o);
  put(W, 'Cari Adı: DENEME VETERİNER KLİNİĞİ', 40, 72, o);
  put(W, 'Belge No: TST000001234', 420, 72, o);
  const H = [['Miktar', 40], ['Birim', 90], ['Stok Adı', 140], ['KDV', 420], ['Fiyat', 470], ['Tutar', 560]];
  for (const [a, x] of H) put(W, a, x, 100, o);
  let y = 122, total = 0;
  for (const r of rows) {
    const t = r2(r.q * r.p); total += t;
    putR(W, trn(r.q), 80, y, o); put(W, 'ADET', 90, y, o);
    put(W, r.name, 140, y, o);
    put(W, '%' + r.v, 420, y, o);
    putR(W, trn(r.p), 520, y, o); putR(W, trn(t), 610, y, o);
    if (r.lot) { put(W, `Hareket Açıklama: ${r.lot}¦${r.skt}`, 140, y + 12, o); y += 12; }
    y += 18;
  }
  put(W, 'Genel Toplam', 420, y + 14, o); putR(W, trn(r2(total)), 610, y + 14, o);
  return {words: W, total: r2(total)};
}

function check(lines, inv, label) {
  assert.equal(inv.lines.length, lines.length, `${label}: satır sayısı ${inv.lines.length} ≠ ${lines.length}`);
  lines.forEach((l, i) => {
    const got = inv.lines[i];
    assert.equal(got.quantity, l.q, `${label} #${i + 1} adet`);
    assert.ok(Math.abs(got.price - l.p) < 0.006, `${label} #${i + 1} fiyat ${got.price} ≠ ${l.p}`);
    assert.ok(Math.abs((got.discPct || 0) - l.d) < 0.01, `${label} #${i + 1} iskonto ${got.discPct} ≠ ${l.d}`);
    assert.equal(got.vat, l.v, `${label} #${i + 1} KDV`);
    assert.equal(R.norm(got.name), R.norm(l.name), `${label} #${i + 1} ad "${got.name}"`);
    if (l.barcode) assert.equal(got.barcode, l.barcode, `${label} #${i + 1} barkod`);
  });
}

// 1) Sabit e-Fatura (temiz PDF metin katmanı)
{
  const inv = R.parseWords(efaturaWords(FIX));
  check(FIX, inv, 'e-Fatura');
  assert.equal(inv.number, 'TST2026000000123');
  assert.equal(inv.date, '2026-08-12');
  assert.match(inv.supplier, /^Örnek Evcil Ürünleri San\. ve Tic\. A\.Ş\.?$/);
  assert.equal(inv.lines[0].code, '710-100201');
  const t = fixTotals(FIX), rec = R.reconcile(inv);
  assert.equal(inv.totals.payable, t.payable); assert.equal(inv.totals.vat, t.vat);
  assert.equal(rec.auto, 'excl', 'e-Fatura KDV hariç olarak algılanmalı');
  assert.equal(rec.match, true); assert.equal(rec.sum.gross, t.payable);
}

// 2) Aynı fatura OCR gürültüsüyle (yapışık TL, çerçeve |, kayan satırlar, ad sonu kırıntıları)
for (let s = 1; s <= 25; s++) {
  const inv = R.parseWords(efaturaWords(FIX, {ocr: true, seed: s}));
  check(FIX, inv, 'OCR tohum ' + s);
  assert.equal(R.reconcile(inv).match, true, 'OCR tohum ' + s + ' toplam');
}

// 3) Ekstre: KDV dahil, lot/SKT, bedelsiz satır birleşmesi
{
  const rows = [
    {q: 3, p: 699, v: 10, name: 'KETOPET PALATABLE 5 MG*50 TB', lot: '250348', skt: '14.04.2027'},
    {q: 20, p: 180, v: 10, name: 'AMİNOSOL 30 ML', lot: 'A12', skt: '31.07.2028'},
    {q: 2, p: 0, v: 10, name: 'AMİNOSOL 30 ML', lot: 'A12', skt: '31.07.2028'},
    {q: 4, p: 105, v: 20, name: 'STERİL GAZLI BEZ 7,5*7,5 SPANÇ'},
  ];
  for (const ocr of [false, true]) {
    const {words, total} = ekstreWords(rows, {ocr, seed: 7});
    const inv = R.parseWords(words);
    assert.equal(inv.lines.length, 4, 'ekstre satır sayısı (ocr=' + ocr + ')');
    assert.equal(inv.lines[0].lot, '250348'); assert.equal(inv.lines[0].expiry, '2027-04-14');
    assert.equal(inv.lines[2].free, true, 'fiyatı 0 olan satır bedelsiz sayılmalı');
    const rec = R.reconcile(inv);
    assert.equal(inv.totals.payable, total);
    assert.equal(rec.auto, 'incl', 'ekstre KDV dahil olarak algılanmalı');
    assert.equal(rec.match, true);
    const merged = R.mergeFree(inv.lines);
    assert.equal(merged.length, 3);
    assert.equal(merged[1].quantity, 22); assert.equal(merged[1].freeQty, 2);
    const c = R.lineCost(merged[1], true);
    assert.ok(Math.abs(c.unitGross - 3600 / 22) < 0.001, 'bedelsizle birim maliyet düşmeli');
  }
}

// 4) Küçük birim kontrolleri
assert.equal(R.money('1.204,53'), 1204.53); assert.equal(R.money('1.011,81TL'), 1011.81); assert.equal(R.money('8,0'), 8);
assert.equal(R.trimTail("Hill's PDL/D H es Re"), "Hill's PDL/D H");
assert.equal(R.trimTail('Örnek Sprey 50 ML A Re'), 'Örnek Sprey 50 ML A', 'büyük harfli varyant harfi kalmalı');
assert.equal(R.trimTail('Vitamin B12 C'), 'Vitamin B12 C', 'gerçek ad kırpılmamalı');
assert.equal(R.trimTail('Kedi Maması 1,5 KG'), 'Kedi Maması 1,5 KG');
{ const c = R.lineCost({quantity: 4, net: 1000, vat: 20}, false); assert.equal(c.gross, 1200); assert.equal(c.unitGross, 300); assert.equal(c.unitNet, 250); }
{ const c = R.lineCost({quantity: 4, net: 1200, vat: 20}, true); assert.equal(c.net, 1000); assert.equal(c.vatAmount, 200); assert.equal(c.unitGross, 300); }
// KDV oranı yoksa ekstre KDV dahil sayılır
assert.equal(R.reconcile({lines: [{net: 100, quantity: 1, vat: null}], totals: {payable: 100}}).vatIncluded, true);
// Bedelsiz satırda SKT okunamamışsa aynı adlı ücretli satıra katılır
{ const m = R.mergeFree([{name: 'X 10 ML', quantity: 5, expiry: '2028-01-01', lot: 'L1'}, {name: 'X 10 ML', quantity: 1, free: true}]);
  assert.equal(m.length, 1); assert.equal(m[0].quantity, 6); }
// Metin katmanı olmayan satır okuyucu
{ const inv = R.parseText('3,00 ADET KETOPET 5 MG %10 699,00 2.097,00\n2,00 ADET BİKARVİL 100 ML %10 290,00 580,00');
  assert.equal(inv.lines.length, 2); assert.equal(inv.lines[1].quantity, 2); assert.equal(inv.lines[1].price, 290); }
// pdf.js metin parçalarından kelime üretimi
{ const w = R.wordsFromPdfItems([{str: 'Birim Fiyat', transform: [10, 0, 0, 10, 100, 700], width: 55}], 800);
  assert.equal(w.length, 2); assert.equal(w[0].t, 'Birim'); assert.ok(w[0].y0 < w[0].y1 && w[1].x0 > w[0].x1); }

// 5) Kaynak korumaları
const pub = f => readFileSync(new URL('../public/' + f, import.meta.url), 'utf8');
const imp = pub('invoice-import.js'), srcJs = pub('invoice-source.js'), app = pub('app.js'), css = pub('style.css');
assert.match(app, /import\("\.\/invoice-import\.js\?v=\d+"\)/);
assert.ok(app.includes('ocrWorker(progress)') && app.includes('purchases:()=>'), 'app.js fatura köprüsü eksik');
assert.ok(/taxMode:"KDV Dahil"/.test(app), 'yeni ürün KDV dahil maliyetle açılmalı');
assert.ok(srcJs.includes('/vendor/pdfjs/pdf.worker.min.mjs') && !/https?:\/\/(cdn|unpkg)/.test(srcJs), 'pdf.js yerel olmalı');
for (const f of ['pdf.min.mjs', 'pdf.worker.min.mjs', 'LICENSE.txt']) assert.ok(existsSync(new URL('../public/vendor/pdfjs/' + f, import.meta.url)), f + ' yok');
assert.ok(/<!DOCTYPE|ENTITY/.test(imp) && /DOCTYPE/.test(imp.match(/function parseUbl[\s\S]{0,600}/)?.[0] || ''), 'XML DOCTYPE/ENTITY reddi olmalı');
assert.ok(!/innerHTML\s*=\s*(?!['"])\S/.test(imp), 'invoice-import.js değişkenle innerHTML yazmamalı');
for (const c of ['ii-drop-icon', 'ii-spin', 'ii-check-row', 'ii-totals', 'ii-pill', 'ii-loss', 'td[data-label]::before']) assert.ok(css.includes(c), 'CSS eksik: ' + c);
const keys = [...imp.matchAll(/\btr\("((?:[^"\\]|\\.)+)"\)/g)].map(m => m[1]).filter(k => /[A-Za-zÇĞİÖŞÜçğıöşü]/.test(k));
for (const lang of ['de', 'en', 'es', 'fa', 'fr', 'id', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'zh']) {
  const d = JSON.parse(readFileSync(new URL(`../public/ui-copy/${lang}.json`, import.meta.url), 'utf8'));
  const miss = keys.filter(k => !(k in d)); assert.deepEqual(miss, [], lang + ' çevirisi eksik');
}

// 6) Çoklu işlem: rastgele faturalar
const NAMES = ['Örnek Kedi Maması Somonlu 2KG', 'Deneme Köpek Şampuanı 250 ML', 'Test Antiparaziter Damla 3 Pipet', 'Örnek Vitamin Macunu 100 GR',
  'Deneme Mama Kabı Paslanmaz', 'Test Kulak Temizleme Solüsyonu 120 ML', 'Örnek Yara Spreyi 50 ML', 'Deneme Probiyotik Toz 30 Saşe'];
function randomLines(r) {
  const k = 1 + Math.floor(r() * 7);
  return Array.from({length: k}, (_, i) => ({
    code: '710-' + (100300 + i), name: NAMES[(i + Math.floor(r() * 8)) % 8] + ' ' + String.fromCharCode(65 + i), barcode: '869' + String(1e9 + Math.floor(r() * 9e9)).slice(0, 10),
    q: 1 + Math.floor(r() * 40), p: r2(5 + r() * 2500), d: [0, 0, 5, 10, 14, 25][Math.floor(r() * 6)], v: [1, 10, 20, 20][Math.floor(r() * 4)]}));
}
function worker(seed, n) {
  const r = rng(seed);
  for (let i = 0; i < n; i++) {
    const lines = randomLines(r), ocr = r() < 0.5;
    const inv = R.parseWords(efaturaWords(lines, {ocr, seed: seed + i}));
    check(lines, inv, `rastgele ${seed}/${i}`);
    const rec = R.reconcile(inv), t = fixTotals(lines);
    assert.equal(rec.match, true, `rastgele ${seed}/${i} toplam`); assert.ok(Math.abs(rec.sum.gross - t.payable) < 0.6);
  }
  return n;
}
if (process.argv[2] === 'isci') { process.send(worker(+process.argv[3], 150)); process.exit(0); }
const file = fileURLToPath(import.meta.url);
const done = await Promise.all(Array.from({length: 8}, (_, i) => new Promise((ok, no) => {
  const c = fork(file, ['isci', String(2000 + i * 7919)], {stdio: ['ignore', 'inherit', 'inherit', 'ipc']});
  let got = 0; c.on('message', m => { got = m; }); c.on('exit', code => code === 0 && got ? ok(got) : no(new Error('işçi ' + i + ' başarısız')));
})));
console.log(`invoice-read: TAMAM (e-Fatura + OCR gürültüsü 25 tohum, ekstre KDV dahil/lot/bedelsiz, birim ve kaynak korumaları, 13 dil, ${done.reduce((a, b) => a + b, 0)} rastgele fatura 8 işlemde)`);
