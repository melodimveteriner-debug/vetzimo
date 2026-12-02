// Görsel diş şeması: kedi 30 / köpek 42 diş, Modified Triadan numaraları eksiksiz, diş tipleri ve kuadranlar doğru,
// her dişin görsel üzerinde kapalı bir sınırı ve görsel içinde kalan merkezi var.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
const src = readFileSync(new URL('../public/dental-chart.js', import.meta.url), 'utf8');
const mod = await import('data:text/javascript;base64,' + Buffer.from(src).toString('base64'));
const GEO = JSON.parse(src.match(/const GEO = (\{.*?\});\n/s)[1]);
const expect = {
  cat: [101, 102, 103, 104, 106, 107, 108, 109, 301, 302, 303, 304, 307, 308, 309],
  dog: [101, 102, 103, 104, 105, 106, 107, 108, 109, 110, 301, 302, 303, 304, 305, 306, 307, 308, 309, 310, 311],
};
for (const [sp, base] of Object.entries(expect)) {
  const want = base.flatMap(n => [n, n + 100]).sort((a, b) => a - b);
  const have = Object.keys(GEO[sp].teeth).map(Number).sort((a, b) => a - b);
  assert.deepEqual(have, want, sp + ' diş numaraları');
  const count = {i: 0, c: 0, p: 0, m: 0};
  for (const k of have) count[mod.toothType(k, sp === 'cat')]++;
  assert.deepEqual(count, sp === 'cat' ? {i: 12, c: 4, p: 10, m: 4} : {i: 12, c: 4, p: 16, m: 10}, sp + ' diş tipleri');
  for (const [k, t] of Object.entries(GEO[sp].teeth)) {
    assert.match(t.d, /^M\d+ \d+( L\d+ \d+){3,}Z$/, k + ' sınır');
    assert.ok(t.c[0] > 0 && t.c[0] < GEO[sp].w && t.c[1] > 0 && t.c[1] < GEO[sp].h, k + ' merkez');
    // Görüntü yönü: 1xx/4xx sol yarıda (hastanın sağı), 2xx/3xx sağ yarıda; üst çene üstte
    const q = Math.floor(k / 100);
    assert.equal(t.c[0] < GEO[sp].w / 2, q === 1 || q === 4, k + ' taraf');
    assert.equal(t.c[1] < GEO[sp].h / 2, q < 3, k + ' çene');
  }
}
const t = s => s;
assert.equal(mod.toothInfo(108, false, t), 'Sağ üst · Küçük azı · Karnasiyel diş');
assert.equal(mod.toothInfo(309, true, t), 'Sol alt · Azı dişi · Karnasiyel diş');
assert.equal(mod.toothInfo(204, true, t), 'Sol üst · Köpek dişi');
console.log('PASS diş şeması: kedi 30 / köpek 42 diş, Triadan numaraları, diş tipleri, kuadran ve çene yerleşimi');
