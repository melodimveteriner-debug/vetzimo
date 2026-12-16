// Mera haritası: tek noktalı veya iki noktalı mera kaydedilince harita boş kutu olarak görünmemeli (işaret + hektar + uyarı),
// etiketler çerçeve dışına taşmamalı, çizimde NaN/Infinity oluşmamalı. "Sınırı yürüyerek kaydet" geçici GPS hatasında
// kaydı durdurmamalı. Çizim fonksiyonu çoklu işlemle rastgele mera listeleriyle zorlanır.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {fork} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const src = readFileSync(new URL('../public/livestock-farm.js', import.meta.url), 'utf8');
const pick = (re, what) => { const m = src.match(re); assert.ok(m, `${what} bulunamadı`); return m[0]; };
const helpers = ['fmt', 'esc0'].map(n => pick(new RegExp(`^const ${n} = .*$`, 'm'), n)).join('\n');
const fnSrc = pick(/function pastureSvg\(h, ps, sel\) \{[\s\S]*?\n\}\n/, 'pastureSvg');
const linkSrc = pick(/^const mapLink = .*$/m, 'mapLink');
const {pastureSvg, mapLink} = new Function(`${helpers}\n${fnSrc}\n${linkSrc}\nreturn {pastureSvg, mapLink};`)();
const h = {T: s => s};

function check(ps, sel = '') {
  const out = pastureSvg(h, ps, sel);
  const drawn = ps.filter(p => (p.points || []).length);
  if (!drawn.length) { assert.equal(out, '', 'noktasız mera listesinde boş harita çizilmemeli'); return; }
  { const bad = out.match(/.{0,120}(NaN|Infinity|undefined).{0,40}/); assert.ok(!bad, 'çizimde geçersiz sayı: ' + bad?.[0]); }
  const vb = out.match(/viewBox="0 0 (\d+) (\d+)"/); assert.ok(vb, 'viewBox yok');
  const W = +vb[1], H = +vb[2]; assert.ok(W === 600 && H >= 260 && H <= 600, 'viewBox ölçüsü ' + W + 'x' + H);
  assert.equal((out.match(/<g class="cf-pa /g) || []).length, drawn.length, 'her konumlu mera haritada görünmeli');
  for (const m of out.matchAll(/<text x="([-\d.]+)" y="([-\d.]+)" text-anchor="middle"(?: class="sub")?>/g))
    assert.ok(+m[1] >= 0 && +m[1] <= W && +m[2] >= 0 && +m[2] <= H, `etiket çerçeve dışında (${m[1]},${m[2]}) ${W}x${H}`);
  const part = drawn.filter(p => p.points.length < 3);
  assert.equal(out.includes('cf-map-note'), part.length > 0, 'eksik noktalı merada uyarı notu olmalı');
  assert.ok(!/<script|onerror=/i.test(out), 'ad kaçışı bozuk');
  assert.ok(out.includes('cf-scale') && out.includes('cf-north'), 'ölçek çubuğu ve kuzey oku olmalı');
  for (const p of drawn) { const u = mapLink(p); assert.match(u, /^https:\/\/www\.google\.com\/maps\/search\/\?api=1&query=-?\d+\.\d{6},-?\d+\.\d{6}$/); }
}

function caseRun(seed, n) {
  let s = seed;
  const r = () => (s = (s * 1103515245 + 12345) & 0x7fffffff) / 0x7fffffff;
  const rnd = a => a[Math.floor(r() * a.length)];
  for (let i = 0; i < n; i++) {
    const lat = 36 + r() * 6, lng = 26 + r() * 19, spread = rnd([0, 0.00001, 0.001, 0.01, 0.2]);
    const ps = Array.from({length: Math.floor(r() * 6)}, (_, j) => ({
      id: 'p' + j, name: rnd(['Kuzey', '<script>x</script>', 'A"b\'c', '', 'Çok uzun bir mera adı olan parsel']),
      area_ha: rnd([0, '', null, '2.5', 1e6, -3, 'abc']), ready: r() > .5,
      active: r() > .7 ? {over: r() > .5} : null,
      points: Array.from({length: rnd([0, 1, 1, 2, 3, 5, 12])}, () => [+(lat + (r() - .5) * spread).toFixed(6), +(lng + (r() - .5) * spread).toFixed(6)])}));
    check(ps, rnd(['', 'p0', 'p3']));
  }
  return n;
}

if (process.argv[2] === 'isci') { process.send(caseRun(Number(process.argv[3]), 1500)); process.exit(0); }

// 1) Kullanıcının durumu: tek nokta + elle girilen hektar → boş kutu değil, işaret + hektar + uyarı notu.
const one = pastureSvg(h, [{id: 'a', name: 'Tek nokta', area_ha: '2.5', ready: true, points: [[39.92077, 32.85411]]}], '');
assert.ok(one.includes('class="pin"') && one.includes('class="halo"') && /2[.,]5 ha/.test(one), 'tek nokta işaret/hektar göstermiyor');
assert.ok(one.includes('cf-map-note') && one.includes('en az 3 köşe noktası'), 'tek noktada uyarı notu yok');
const two = pastureSvg(h, [{id: 'b', name: 'İki', area_ha: 1, points: [[39.92, 32.85], [39.921, 32.851]]}], '');
assert.ok(two.includes('<line ') && two.includes('cf-map-note'), 'iki noktada çizgi/uyarı yok');
const poly = pastureSvg(h, [{id: 'c', name: 'Tam', area_ha: 5, points: [[39.92, 32.85], [39.921, 32.851], [39.919, 32.852]]}], '');
assert.ok(poly.includes('<polygon') && !poly.includes('cf-map-note'), 'üç noktalı mera çokgen olmalı, uyarı olmamalı');
assert.equal(pastureSvg(h, [{id: 'd', name: 'x', points: []}], ''), '');
check([{id: 'z', name: 'Aynı nokta', area_ha: 0, points: [[40, 30], [40, 30], [40, 30]]}]);

// 2) Kaynak korumaları: yürüyerek kayıt geçici GPS hatasında durmaz, yalnız izin reddinde durur; pencere kapanınca durur.
assert.match(src, /e => \{ if \(e\?\.code === 1\) \{ stop\(\); fail\(e\); \} else info\(T\("GPS sinyali bekleniyor…"\)\); \}/, 'yürüyüş kaydı geçici hatada durmamalı');
assert.match(src, /if \(!t\.isConnected \|\| !f\.closest\("dialog"\)\?\.open\) stop\(\);/, 'pencere kapanınca konum izleme durmalı');
assert.match(src, /\{after: f => geoTools\(f, T, toast\)\}/, 'mera formunda konum araçları bağlı olmalı');
assert.match(src, /data-walk/, 'Sınırı yürüyerek kaydet düğmesi olmalı');
assert.match(src, /Haritada aç/, 'Haritada aç bağlantısı olmalı');
const lv = readFileSync(new URL('../public/livestock.js', import.meta.url), 'utf8');
assert.match(lv, /livestock-farm\.js\?v=(\d+)/); assert.ok(+lv.match(/livestock-farm\.js\?v=(\d+)/)[1] >= 3, 'livestock-farm.js sürümü yükseltilmeli');
assert.match(lv, /after\?\.\(form\)/, 'ask() after kancası olmalı');

// 3) Çoklu işlem: 8 işçi × 1500 rastgele mera listesi.
const file = fileURLToPath(import.meta.url);
const done = await Promise.all(Array.from({length: 8}, (_, i) => new Promise((ok, no) => {
  const c = fork(file, ['isci', String(1000 + i * 7919)], {stdio: ['ignore', 'inherit', 'inherit', 'ipc']});
  let got = 0; c.on('message', m => { got = m; }); c.on('exit', code => code === 0 && got ? ok(got) : no(new Error('işçi ' + i + ' başarısız')));
})));
assert.equal(done.reduce((a, b) => a + b, 0), 12000);
console.log('pasture-map: TAMAM (tek/iki/çok noktalı çizim, kaynak korumaları, 12000 rastgele çizim 8 işlemde)');
