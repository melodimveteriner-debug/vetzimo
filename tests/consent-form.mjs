// Onam formu: işlem/ürün eklerken ve alan doldururken sayfa çökmemeli ("Oops!" ekranı + Genel Bakış'a atma olmamalı),
// Enter tuşu formu (ve imza SMS'ini) erkenden göndermemeli. Saf hesap fonksiyonları çoklu işlemle rastgele girdilerle zorlanır.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {fork} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const src = readFileSync(new URL('../public/consent-ui.js', import.meta.url), 'utf8').replace(/^import .*$/m, 'const openSignDialog = () => {}, openConsentViewer = () => {}, consentStatus = () => "";');
const {exitTime, priceSummary, infoBlock, fillTemplate, CONSENT_TEMPLATES} = await import('data:text/javascript;base64,' + Buffer.from(src).toString('base64'));
const fmtL = x => new Intl.DateTimeFormat('tr-TR', {dateStyle: 'long'}).format(x);

const WEIRD = ['', '0', '1', '3', '2,5', '-4', 'abc', '1e3', '1e9', '99999999999', '1e400', 'Infinity', 'NaN', ' 7 ', null, undefined, 12, 3650, 3651, 87600, 87601];
const STARTS = ['', '2026-12-14T15:20', '2026-12-16', '16.12.2026', 'çöp', '2026-13-45', '275760-09-13', '-271821-04-20'];
function caseRun(seed, n) {
  let s = seed;
  const rnd = a => a[(s = (s * 1103515245 + 12345) & 0x7fffffff) % a.length];
  for (let i = 0; i < n; i++) {
    const unit = rnd(['gün', 'saat']), amount = rnd(WEIRD), start = rnd(STARTS);
    const out = exitTime(start, amount, unit);
    if (out !== null) { assert.ok(!Number.isNaN(out.getTime()), 'geçersiz çıkış tarihi'); fmtL(out); }
    const info = {stray: !!(i % 2), items: [{name: rnd(['Kısırlaştırma', '{hasta} $& işlem', 'Ürün "x"', '']), qty: rnd(WEIRD), price: rnd(WEIRD)}, {name: 'Serum', qty: '2', price: rnd(WEIRD)}],
      discount: rnd(WEIRD), discountType: rnd(['₺', '%']), deposit: rnd(WEIRD), stayAmount: amount, stayUnit: unit, payment: 'Nakit', paymentWhen: '', name: 'Ali Veli', phone: '05550000000', species: 'Kedi'};
    const t = priceSummary(info);
    for (const k of ['subtotal', 'discount', 'total', 'deposit']) assert.ok(Number.isFinite(t[k]) && t[k] >= 0, `fiyat özeti bozuk: ${k}=${t[k]}`);
    assert.ok(t.total <= t.subtotal && t.deposit <= t.total, 'indirim/ön ödeme toplamı aşıyor');
    const block = infoBlock(info, {klinik: 'Test', tarihSaat: 'bugün', cikis: ''});
    assert.ok(block.startsWith('FORM BİLGİLERİ'));
    const tpl = rnd(CONSENT_TEMPLATES);
    assert.equal(typeof fillTemplate(tpl.body, {hasta: '$& {islem}', islem: 'x'}), 'string');
  }
  return n;
}

if (process.argv[2] === 'isci') { process.send(caseRun(Number(process.argv[3]), 3000)); process.exit(0); }

// 1) Bilinen çökme: çok büyük kalış süresi geçersiz tarih üretip "Invalid time value" hatası veriyordu.
assert.equal(exitTime('2026-12-14T15:20', '99999999999', 'gün'), null);
assert.equal(exitTime('', '1e9', 'saat'), null);
assert.equal(exitTime('çöp', '3', 'gün'), null);
assert.equal(exitTime('2026-12-14T09:00', '2', 'gün').toISOString().slice(0, 10), new Date('2026-12-16T09:00').toISOString().slice(0, 10));
assert.equal(priceSummary({items: [{name: 'A', qty: '2', price: '150'}], discount: '10', discountType: '%'}).total, 270);

// 2) Kaynak korumaları: Enter yalnız satırı onaylar, form yalnız gönder düğmesiyle gider; alan hatası formu çökertmez.
assert.match(src, /form\.addEventListener\("keydown", e => \{[\s\S]{0,200}e\.key === "Enter"[\s\S]{0,200}e\.preventDefault\(\)/, 'Enter koruması yok');
assert.match(src, /if \(e\.submitter && e\.submitter !== send\) return;/, 'gönder düğmesi denetimi yok');
assert.match(src, /function changed\(\) \{\s*try \{/, 'changed() koruması yok');
assert.match(src, /try \{ base = api\.fillData\(p \|\| \{\}, r\); \} catch/, 'fillData koruması yok');
assert.match(src, /const fmtD = x => \{ try \{/, 'tarih biçimi koruması yok');
assert.match(src, /max: 3650, step: 1, value: info\.stayAmount/, 'kalış süresi üst sınırı yok');
const app = readFileSync(new URL('../public/app.js', import.meta.url), 'utf8');
const v = (app.match(/import\("\.\/consent-ui\.js\?v=(\d+)"\)/) || [])[1];
assert.ok(Number(v) >= 7, 'consent-ui.js önbellek sürümü yükseltilmemiş');

// 3) Çoklu işlem: 8 süreç aynı anda rastgele girdilerle zorlar.
const self = fileURLToPath(import.meta.url);
const done = await Promise.all(Array.from({length: 8}, (_, i) => new Promise((ok, no) => {
  const c = fork(self, ['isci', String(1000 + i * 7919)], {stdio: ['ignore', 'ignore', 'inherit', 'ipc']});
  let got = 0; c.on('message', m => { got = m; }); c.on('exit', code => code === 0 ? ok(got) : no(new Error('işçi ' + i + ' çöktü (' + code + ')')));
})));
assert.equal(done.reduce((a, b) => a + b, 0), 24000);
console.log('Onam formu: çökme yok, Enter koruması var, 8 süreç × 3000 rastgele durum TAMAM');
