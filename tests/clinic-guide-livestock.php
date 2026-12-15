<?php
declare(strict_types=1);
// Klinik Rehberi büyükbaş/koyun/keçi bölümü: 11 konu (çiftlik ekibi + rasyon/resmî/sayım/mera dahil), her ana bölüm için görsel, iki video (+ kapak), metinlerin
// 13 dilde karşılığı, sayfa bağlantılarının uygulamadaki büyükbaş sekmelerine gitmesi ve eşzamanlı okumada aynı içerik.
use VetNet\Cpanel\{Database,Installer,ClinicGuide};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$root = dirname(__DIR__);

if (($argv[1] ?? '') === '--child') {
    $db = Database::connect(getenv('VETNET_TEST_DSN'), 'root', '');
    $t = (new ClinicGuide($db, $root.'/guide'))->topics(['role' => $argv[3] ?? 'dealer', 'partner_id' => (string)$argv[2]]);
    echo sha1(json_encode($t, JSON_UNESCAPED_UNICODE)), "\n";
    exit(0);
}

$db = Database::connect(getenv('VETNET_TEST_DSN'), 'root', '');
(new Installer($db, $root))->install('Rehber BB', '05551000178', 'rehber-bb@example.test', 'Rehber-bb-secret-42');
$partner = (string)$db->query('SELECT id FROM partner_account LIMIT 1')->fetchColumn();
$today = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')
   ->execute([$partner, 'pro', 'pro', 'paid', $today->modify('-5 days')->format('Y-m-d'), $today->modify('+30 days')->format('Y-m-d')]);
$g = new ClinicGuide($db, $root.'/guide');
$data = $g->topics(['role' => 'dealer', 'partner_id' => $partner]);

$cat = 'Büyükbaş, Koyun, Keçi';
$bb = array_values(array_filter($data['topics'], fn($t) => ($t['category'] ?? '') === $cat));
ok(count($bb) === 11, 'Büyükbaş rehberinde 11 konu beklenirdi: '.count($bb));
$ids = array_column($bb, 'id');
foreach (['bb-baslangic','bb-kayit','bb-tedavi','bb-toplu','bb-ureme','bb-meme-ayak','bb-zeka','bb-kucukbas','bb-saha','bb-ciftlik-ekip','bb-ciftlik-yem'] as $id) ok(in_array($id, $ids, true), 'Konu eksik: '.$id);
ok(count($data['topics']) >= 27 && in_array('ilk-bakis', array_column($data['topics'], 'id'), true), 'Eski rehber konuları kayboldu');

// Sayfa bağlantıları uygulamadaki gerçek büyükbaş sekmelerine gider.
$js = (string)file_get_contents($root.'/public/livestock.js').(string)file_get_contents($root.'/public/livestock-herd.js');
// Büyükbaş ekranında tanımsız düğme sınıfı kalmasın (ör. "Kamerayla okut" biçimsiz görünüyordu).
ok(!preg_match('/class="[^"]*\blv-btn\b/', $js), "Büyükbaş ekranında tanımsız lv-btn sınıfı var");
$media = array_flip(scandir($root.'/guide/media'));
$images = 0; $videos = 0;
foreach ($bb as $t) {
    ok(preg_match('~\Abuyukbas/(isler|hayvanlar|toplu|ureme|ziyaret|zeka/[a-z]+|ciftlik/(ekip|rasyon))\z~', (string)$t['route']) === 1, 'Geçersiz sayfa bağlantısı: '.$t['route']);
    if (str_starts_with($t['route'], 'buyukbas/zeka/')) ok(str_contains($js, '["'.substr($t['route'], 14).'", '), 'Sürü zekâsı bölümü yok: '.$t['route']);
    ok(($t['warn'] ?? '') !== '' && count($t['steps']) >= 2 && ($t['tips'] ?? []) !== [], 'Konu içeriği eksik: '.$t['id']);
    foreach ($t['steps'] as $s) {
        $m = $s['media'] ?? null; if (!$m) continue;
        ok(isset($media[$m['src']]) && filesize($root.'/guide/media/'.$m['src']) > 8000, 'Medya yok/boş: '.$m['src']);
        if ($m['type'] === 'video') { $videos++; ok(isset($media[$m['poster']]) && str_ends_with($m['src'], '.mp4'), 'Video kapağı yok: '.$m['src']); }
        else $images++;
    }
}
ok($images >= 26 && $videos === 2, "Görsel/video sayısı eksik ($images görsel, $videos video)");
// Dosya imzaları: webp ve mp4 (faststart: moov başta) gerçekten o biçimde.
foreach (['bb-uygulama.webp','v-bb-zeka-poster.webp'] as $f) ok(substr((string)file_get_contents($root.'/guide/media/'.$f, false, null, 0, 12), 8, 4) === 'WEBP', 'WEBP değil: '.$f);
foreach (['v-bb-uygulama.mp4','v-bb-zeka.mp4'] as $f) {
    $h = (string)file_get_contents($root.'/guide/media/'.$f, false, null, 0, 4096);
    ok(substr($h, 4, 4) === 'ftyp' && str_contains($h, 'moov'), 'MP4 değil ya da hızlı başlatma (moov başta) yok: '.$f);
}

// Tüm metinlerin 13 dilde karşılığı var ve Türkçe kaynakla aynı değil.
$strings = [$cat];
foreach ($bb as $t) {
    array_push($strings, $t['title'], $t['summary'], $t['warn'], ...$t['tips']);
    foreach ($t['steps'] as $s) { $strings[] = $s['title']; $strings[] = $s['text']; if (isset($s['media']['caption'])) $strings[] = $s['media']['caption']; }
}
$strings = array_unique($strings);
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $l) {
    $c = json_decode((string)file_get_contents($root."/public/ui-copy/$l.json"), true);
    ok(is_array($c), "Dil dosyası bozuk: $l");
    foreach ($strings as $s) ok(isset($c[$s]) && trim($c[$s]) !== '' && $c[$s] !== $s, "Çeviri eksik ($l): ".mb_substr($s, 0, 50));
}

// Eşzamanlı 6 süreç: hepsi aynı içeriği alır; personel ve şube rolleri de görür.
$want = sha1(json_encode($data, JSON_UNESCAPED_UNICODE));
$procs = [];
foreach (['dealer','staff','branch','dealer','staff','branch'] as $i => $role) {
    $procs[$i] = proc_open([PHP_BINARY, __FILE__, '--child', $partner, $role], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
foreach ($procs as $i => $p) {
    $out = trim((string)stream_get_contents($pipes[$i][1])); $err = trim((string)stream_get_contents($pipes[$i][2]));
    fclose($pipes[$i][1]); fclose($pipes[$i][2]); $rc = proc_close($p);
    ok($rc === 0 && $out === $want, "Eşzamanlı okuma farklı ($i): $out $err");
}
echo "clinic-guide-livestock: tamam\n";
