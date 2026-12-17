<?php
declare(strict_types=1);
// Klinik Nabzı özel gün/hafta temaları: her dil × her gün tek tema, bilinen tarihler, görsel/efekt, bağlama noktası.
// Çoklu işlem: diller 4 ayrı node sürecinde aynı anda denetlenir.
$root = dirname(__DIR__);
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "HATA: $m\n"); exit(1); } }

$app = file_get_contents("$root/public/app.js");
ok(substr_count($app, 'function vzFest(') === 1, 'app.js: vzFest tek kez tanımlı olmalı');
ok(substr_count($app, 'import("./festive.js?v=') === 1, 'app.js: festive.js tek kez yüklenmeli');
$js = file_get_contents("$root/public/festive.js");
$css = file_get_contents("$root/public/festive.css");
ok(str_contains($js, 'data-ui-preserve'), 'tema metni ui-copy tarafından ezilmemeli');
ok(!preg_match('/kolay\s*vet/i', $js . $css), 'rakip adı geçmemeli');
ok(!preg_match('/\bajan/i', $js), '"ajan" kelimesi geçmemeli');
ok(str_contains($css, 'prefers-reduced-motion'), 'hareket azaltma desteği');
ok(str_contains($css, '@media print'), 'yazdırmada gizlenmeli');
$man = json_decode((string) file_get_contents("$root/public/festive/manifest.json"), true);
ok(is_array($man), 'festive/manifest.json geçerli JSON olmalı');
foreach ($man as $id => $file) ok(is_string($file) && preg_match('/^[a-z0-9-]+\.(png|webp|svg|jpg)$/', $file) && is_file("$root/public/festive/$file"), "manifest dosyası eksik: $id");

$groups = ['tr,fa,id', 'en,de,fr,es', 'it,pt,nl,ru', 'ja,ko,zh'];
$procs = [];
foreach ($groups as $g) {
    $cmd = ['node', "$root/tests/festive-check.mjs", $g, '2025', '2036'];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    ok(is_resource($p), "süreç başlatılamadı: $g");
    $procs[$g] = [$p, $pipes];
}
$themes = 0; $themed = 0;
foreach ($procs as $g => [$p, $pipes]) {
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($p);
    $r = json_decode(trim((string) $out), true);
    ok($code === 0 && is_array($r), "$g: denetim çalışmadı " . substr($err, 0, 400));
    ok($r['ok'] === true, "$g: " . implode(' | ', array_slice($r['err'], 0, 8)));
    $themes += $r['themes']; $themed += $r['themed'];
}
ok($themes >= 90, "beklenenden az tema: $themes");
echo "tamam ($themes tema, $themed temalı gün, 14 dil × 12 yıl)\n";
