<?php
declare(strict_types=1);
// İşletme analizi · Hastalar raporu: dönemde görülen hasta (muayene, tamamlanan aşı/takip, tedavi), yeni kayıtlı hasta,
// türe (kedi/köpek/diğer), yaşa, cinsiyete, ırka göre dağılım; geciken planlı uygulama (vefat eden hariç); şube süzgeci;
// eski önbellek sürümünün (v4) yeni alanı gizlememesi; 6 eşzamanlı süreçte aynı sonuç. Arayüzde Hastalar sekmesi ve Düzenle.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,BusinessReport};
require __DIR__.'/bootstrap.php';
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "HATA: $m\n"); exit(1); } }
$db = Database::connect(getenv('VETNET_TEST_DSN'), 'root', '');

if (($argv[1] ?? '') === '--child') {
    // Eşzamanlı süreç: aynı raporu ister, özet imzasını yazar.
    $c = json_decode((string)$argv[2], true);
    $actor = (new IdentityApi($db))->actor($c, time());
    $r = (new BusinessReport($db))->build($actor, '2026-11-01', '2026-11-30', '');
    unset($r['cached']);
    echo sha1(json_encode($r['patients'])), "\n";
    exit(0);
}

(new Installer($db, dirname(__DIR__)))->install('Hasta Rapor Test', '05551000071', 'hr@example.test', 'Hr-test-secret-42');
$now = time(); $login = new DealerLogin($db, str_repeat('h', 32)); $identity = new IdentityApi($db); $work = new DealerWorkspace($db); $api = new ClinicApi($work);
$cookies = fn(array $l) => [SessionRepository::SESSION_COOKIE => $l['token'], SessionRepository::DEVICE_COOKIE => $l['device']];
$dealer = $cookies($login->signIn('05551000071', 'Hr-test-secret-42', '192.0.2.71', $now));
$actor = $identity->actor($dealer, $now); $scope = $actor['membership_id'];

// Sentetik veri (gerçek kişi yok)
$data = $work->read($dealer, $now); $s = $data['state'];
$s->clients = [(object)['id' => 'c1', 'branch' => 'merkez', 'name' => 'Örnek Sahip', 'phone' => '05550000101']];
$P = fn(string $id, string $sp, string $sex, string $birth, string $reg, string $breed = '', array $x = []) => (object)(['id' => $id, 'branch' => 'merkez', 'name' => 'Hasta '.$id, 'owner' => 'c1', 'species' => $sp, 'sex' => $sex, 'birth' => $birth, 'registered' => $reg, 'breed' => $breed] + $x);
$s->patients = [
    $P('k1', 'Kedi', 'Dişi', '2025-06-01', '2026-11-05T10:00:00', 'Tekir'),     // yeni + muayene
    $P('k2', 'Kedi', 'Erkek', '2018-01-01', '2024-01-01', 'Tekir'),             // aşı yapıldı
    $P('k3', 'Kedi', 'Dişi', '', '2024-01-01', 'British Shorthair'),            // tedavi
    $P('d1', 'Köpek', 'Erkek', '2021-03-01', '2026-11-20', 'Golden Retriever', ['deceased' => 'Hayır']), // yeni + muayene
    $P('d2', 'Köpek', 'Dişi', '2012-02-01', '2023-05-05'),                      // dönem dışı muayene → görülmedi
    $P('b1', 'Muhabbet Kuşu', 'Belirtilmemiş', '2024-01-01', '2026-10-01'),     // muayene
    $P('x1', 'Kedi', 'Erkek', '2010-01-01', '2020-01-01', '', ['deceased' => 'Evet']), // vefat: geciken sayılmaz
];
$s->exams = [
    (object)['id' => 'e1', 'branch' => 'merkez', 'patient' => 'k1', 'date' => '2026-11-06', 'title' => 'Kontrol'],
    (object)['id' => 'e2', 'branch' => 'merkez', 'patient' => 'd1', 'date' => '2026-11-21', 'title' => 'Kontrol'],
    (object)['id' => 'e3', 'branch' => 'merkez', 'patient' => 'd1', 'date' => '2026-11-25', 'title' => 'Kontrol 2'],
    (object)['id' => 'e4', 'branch' => 'merkez', 'patient' => 'd2', 'date' => '2026-10-10', 'title' => 'Eski'],
    (object)['id' => 'e5', 'branch' => 'merkez', 'patient' => 'b1', 'date' => '2026-11-11', 'title' => 'Kuş muayenesi'],
];
$s->followups = [
    (object)['id' => 'f1', 'branch' => 'merkez', 'patient' => 'k2', 'kind' => 'Aşı', 'title' => 'Karma', 'date' => '2026-11-03', 'done' => '2026-11-03', 'status' => 'Tamamlandı'],
    (object)['id' => 'f2', 'branch' => 'merkez', 'patient' => 'k1', 'kind' => 'Parazit', 'title' => 'İç parazit', 'date' => '2026-11-06', 'done' => '2026-11-06', 'status' => 'Tamamlandı'],
    (object)['id' => 'f3', 'branch' => 'merkez', 'patient' => 'd2', 'kind' => 'Aşı', 'title' => 'Kuduz', 'date' => '2026-01-10', 'status' => 'Planlandı'],   // geciken
    (object)['id' => 'f4', 'branch' => 'merkez', 'patient' => 'x1', 'kind' => 'Aşı', 'title' => 'Karma', 'date' => '2026-01-10', 'status' => 'Planlandı'],   // vefat → sayılmaz
    (object)['id' => 'f5', 'branch' => 'merkez', 'patient' => 'k2', 'kind' => 'Aşı', 'title' => 'Lösemi', 'date' => '2099-01-01', 'status' => 'Planlandı'],   // ileri tarih
];
$s->treatments = [
    (object)['id' => 't1', 'branch' => 'merkez', 'patient' => 'k3', 'date' => '2026-11-15', 'title' => 'Serum', 'status' => 'Tamamlandı'],
    (object)['id' => 't2', 'branch' => 'merkez', 'patient' => 'k3', 'date' => '2026-11-16', 'title' => 'İptal', 'status' => 'İptal'],
];
$api->save($dealer, $scope, $now, (object)['revision' => $data['revision'], 'state' => $s]);

$rep = (new BusinessReport($db))->build($identity->actor($dealer, $now), '2026-11-01', '2026-11-30', '');
$p = $rep['patients'] ?? null;
ok(is_array($p), 'rapor hasta bölümü içermeli');
ok($p['active'] === 5, 'görülen hasta 5 olmalı (k1,k2,k3,d1,b1): '.$p['active']);
ok($p['new'] === 2, 'yeni hasta 2 olmalı (k1,d1): '.$p['new']);
ok($p['exams'] === 4 && $p['treatments'] === 1, 'muayene 4, tedavi 1 (iptal sayılmaz): '.json_encode([$p['exams'], $p['treatments']]));
ok($p['overdue'] === 1, 'geciken uygulama 1 olmalı (vefat ve ileri tarih hariç): '.$p['overdue']);
ok($p['registered'] === 6, 'kayıtlı (yaşayan) hasta 6: '.$p['registered']);
$sp = array_column($p['species'], null, 'name');
ok(($sp['Kedi']['active'] ?? 0) === 3 && ($sp['Kedi']['new'] ?? 0) === 1 && ($sp['Köpek']['active'] ?? 0) === 1 && ($sp['Köpek']['exams'] ?? 0) === 2 && ($sp['Muhabbet Kuşu']['active'] ?? 0) === 1, 'tür dağılımı: '.json_encode($p['species'], JSON_UNESCAPED_UNICODE));
ok($p['species'][0]['name'] === 'Kedi', 'en çok görülen tür ilk sırada olmalı');
$care = array_column($p['care'], 'count', 'name');
ok(($care['Aşı'] ?? 0) === 1 && ($care['Parazit'] ?? 0) === 1, 'uygulamalar: '.json_encode($care, JSON_UNESCAPED_UNICODE));
$ages = array_column($p['ages'], 'count', 'name');
ok(array_sum($ages) === 5 && ($ages['0–1'] ?? 0) === 0 && ($ages['1–3'] ?? 0) === 2 && ($ages['3–7'] ?? 0) === 1 && ($ages['7–10'] ?? 0) === 1 && ($ages['?'] ?? 0) === 1, 'yaş grupları: '.json_encode($ages, JSON_UNESCAPED_UNICODE));
$sx = array_column($p['sexes'], 'count', 'name');
ok(($sx['Dişi'] ?? 0) === 2 && ($sx['Erkek'] ?? 0) === 2 && ($sx['Belirtilmemiş'] ?? 0) === 1, 'cinsiyet: '.json_encode($sx, JSON_UNESCAPED_UNICODE));
ok(($p['breeds'][0]['name'] ?? '') === 'Kedi · Tekir' && $p['breeds'][0]['count'] === 2, 'en sık ırk Tekir (2): '.json_encode($p['breeds'], JSON_UNESCAPED_UNICODE));
// Eski raporlar bozulmamalı
ok(isset($rep['kpi'], $rep['species'], $rep['staff'], $rep['debt']) && $rep['kpi']['exams'] === 4, 'mevcut rapor alanları korunmalı');
// Dönem dışı: kimse görülmez
$r2 = (new BusinessReport($db))->build($identity->actor($dealer, $now), '2025-01-01', '2025-01-31', '');
ok($r2['patients']['active'] === 0 && $r2['patients']['new'] === 0, 'dönem dışında görülen/yeni hasta olmamalı');
// Önbellek: ikinci istek önbellekten gelir ve hasta bölümünü taşır
$r3 = (new BusinessReport($db))->build($identity->actor($dealer, $now), '2026-11-01', '2026-11-30', '');
ok(!empty($r3['cached']) && $r3['patients'] === $p, 'önbellekten gelen rapor aynı hasta bölümünü taşımalı');
ok(preg_match("~\\['v(\\d+)[a-z-]*', \\\$staffSite~", (string)file_get_contents(dirname(__DIR__).'/src/BusinessReport.php'), $ck) && (int)$ck[1] >= 5, 'önbellek anahtar sürümü v5 ya da daha yenisi olmalı (eski önbellek yeni alanı gizlemesin)');

// Çoklu süreç: 6 eşzamanlı istek aynı sonucu verir
$procs = []; $env = ['VETNET_TEST_DSN' => getenv('VETNET_TEST_DSN'), 'VETNET_STORAGE' => getenv('VETNET_STORAGE'), 'PATH' => getenv('PATH')];
$db->exec('DELETE FROM business_report_cache');
for ($i = 0; $i < 6; $i++) $procs[] = proc_open([PHP_BINARY, __FILE__, '--child', json_encode($dealer)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], null, $env);
$sigs = [];
foreach ($procs as $i => $pr) { $out = trim(stream_get_contents($pipes[$i][1])); $err = stream_get_contents($pipes[$i][2]); $code = proc_close($pr); ok($code === 0 && $out !== '', "süreç $i hata: $err"); $sigs[] = $out; }
ok(count(array_unique($sigs)) === 1 && $sigs[0] === sha1(json_encode($p)), 'eşzamanlı süreçler aynı hasta raporunu vermeli');

// Arayüz: Hastalar sekmesi, kedi/köpek simgeleri, Düzenle, sürüm
$js = (string)file_get_contents(dirname(__DIR__).'/public/business-reports.js');
$css = (string)file_get_contents(dirname(__DIR__).'/public/business-reports.css');
$app = (string)file_get_contents(dirname(__DIR__).'/public/app.js');
ok(str_contains($js, '["patients", "Hastalar"]') && str_contains($js, 'patients: patientsTab') && str_contains($js, 'function pictogram('), 'Hastalar sekmesi ve simge grafiği');
ok(str_contains($js, 'data-br-edit') && str_contains($js, 'data-br-move') && str_contains($js, 'data-br-vis') && str_contains($js, '"vz-br-layout"'), 'Düzenle: sıra ve görünürlük');
ok(str_contains($css, '.br-picto-icons i{') && str_contains($css, '@keyframes brPop') && str_contains($css, 'prefers-reduced-motion:reduce){.br-picto'), 'hareketli simgeler ve hareket azaltma');
ok(preg_match('/business-reports\.js\?v=(\d+)/', $app, $bv) && (int)$bv[1] >= 7 && str_contains($app, 'business-reports.css?v=3'), 'önbellek kırıcı sürüm (bu sürüm ya da daha yenisi)');
echo "business-report-patients: tamam\n";
