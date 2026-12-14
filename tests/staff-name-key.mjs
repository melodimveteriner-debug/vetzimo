// Prim raporu (tarayıcı) ile Ekip Profilleri (sunucu) personel adını aynı biçimde sadeleştirir:
// aynı kişinin farklı yazılmış satışları iki ekranda da aynı kişiye sayılır, gizlenen adlar iki tarafta da aynı anahtarla eşleşir.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
const src = readFileSync(new URL('../public/commission-report.js', import.meta.url), 'utf8').replace(/^import .*$/m, 'const workbook = () => new Uint8Array();');
const {staffKey} = await import('data:text/javascript;base64,' + Buffer.from(src).toString('base64'));
const names = ['Dr. AYŞE  Yılmaz (Merkez)', 'İrem IŞIK', 'vet. hek. Can Demir', '  Merve   YÜCEL ', 'Uzm. Dr. Şükrü Öztürk', 'Veteriner Hekim Gül İNCE',
  'teknisyen ali', 'Prof. Dr. Ömer Çelik (Kuzey Şube)', 'C. Demir', 'IŞIL', 'ahmet,mehmet', 'Doç.Dr. Ece'];
const php = JSON.parse(execFileSync('php', ['-r', `require 'src/StaffProfiles.php'; echo json_encode(array_map(fn($n)=>VetNet\\Cpanel\\StaffProfiles::norm($n), json_decode($argv[1])), JSON_UNESCAPED_UNICODE);`, JSON.stringify(names)],
  {cwd: new URL('..', import.meta.url).pathname, encoding: 'utf8'}));
names.forEach((n, i) => assert.equal(staffKey(n), php[i], `ad anahtarı farklı: ${n} → js "${staffKey(n)}" / php "${php[i]}"`));
assert.equal(staffKey('Dr. AYŞE yılmaz (Merkez)'), staffKey('ayşe YILMAZ'));
assert.equal(staffKey(''), '');
console.log('Personel ad anahtarı: TAMAM');
