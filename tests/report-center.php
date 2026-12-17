<?php
declare(strict_types=1);
// Rapor Merkezi: aynı ay için her sayfa aynı tutarı vermeli.
// Köprü: dönem satışı − dönemde tahsil edilmeyen + önceki dönem satışından tahsilat + bağsız tahsilat = ciro;
// ciro + diğer gelir + eşleşmeyen = kasa girişi. Satış defteri (ledger) = satış listesi toplamı.
// İptal satış hiçbir toplamda yok, yalnız iptal sayısında. Şube kapsamı: kuzey seçilince yalnız kuzey.
// 6 eşzamanlı süreç aynı imzayı üretir. Arayüz: rapor merkezi dosyaları ve 13 dil.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,BusinessReport};
require __DIR__.'/bootstrap.php';
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "HATA: $m\n"); exit(1); } }
$db = Database::connect(getenv('VETNET_TEST_DSN'), 'root', '');
$sig = static fn(array $r): string => sha1(json_encode([$r['kpi'], $r['ledger'], $r['bridge'], $r['daily'], $r['heat']]));

if (($argv[1] ?? '') === '--child') {
    $c = json_decode((string)$argv[2], true);
    $actor = (new IdentityApi($db))->actor($c, time());
    echo $sig((new BusinessReport($db))->build($actor, '2026-11-01', '2026-11-30', (string)($argv[3] ?? ''))), "\n";
    exit(0);
}

(new Installer($db, dirname(__DIR__)))->install('Rapor Merkezi Test', '05551000073', 'rm@example.test', 'Rm-test-secret-43');
$now = time(); $login = new DealerLogin($db, str_repeat('r', 32)); $identity = new IdentityApi($db); $work = new DealerWorkspace($db); $api = new ClinicApi($work);
$cookies = fn(array $l) => [SessionRepository::SESSION_COOKIE => $l['token'], SessionRepository::DEVICE_COOKIE => $l['device']];
$dealer = $cookies($login->signIn('05551000073', 'Rm-test-secret-43', '192.0.2.73', $now));
$scope = $identity->actor($dealer, $now)['membership_id'];

// Sentetik veri (gerçek kişi yok).
$data = $work->read($dealer, $now); $s = $data['state'];
$s->branches = [(object)['id' => 'merkez', 'name' => 'Merkez', 'status' => 'Aktif'], (object)['id' => 'kuzey', 'name' => 'Kuzey', 'status' => 'Aktif']];
$s->clients = [(object)['id' => 'c1', 'branch' => 'merkez', 'name' => 'Örnek Bir', 'phone' => '05550000301'],
               (object)['id' => 'c2', 'branch' => 'kuzey', 'name' => 'Örnek İki', 'phone' => '05550000302']];
$S = fn(string $id, string $br, string $d, string $amt, string $paid, string $cl, string $st = '') => (object)['id' => $id, 'branch' => $br, 'client' => $cl, 'date' => $d, 'amount' => $amt, 'paid' => $paid, 'method' => 'Nakit', 'detail' => 'Muayene', 'status' => $st,
    'items' => json_encode([['name' => 'Muayene', 'quantity' => '1', 'price' => $amt, 'vat' => '0', 'taxMode' => 'KDV Dahil', 'stock' => 'Hayır']]), 'discount' => '0', 'discountType' => 'GenelToplamTL'];
$s->sales = [
    $S('m1', 'merkez', '2026-11-03', '1000.00', '1000.00', 'c1'),          // peşin
    $S('m2', 'merkez', '2026-11-09', '2000.00', '0', 'c1'),                // hiç tahsil edilmedi
    $S('m3', 'merkez', '2026-10-25', '800.00', '0', 'c1'),                 // ekim satışı, kasımda tahsil
    $S('m4', 'merkez', '2026-11-11', '5000.00', '5000.00', 'c1', 'İptal'), // iptal: hiçbir toplamda yok
    $S('k1', 'kuzey', '2026-11-14', '1500.00', '500.00', 'c2'),            // kısmi: 500 peşin, 1000 sonra
    $S('k2', 'kuzey', '2026-11-20', '700.00', '700.00', 'c2'),             // peşin
    $S('k3', 'kuzey', '2026-11-22', '9000.00', '0', 'c2', 'İptal'),        // iptal
];
$C = fn(string $id, string $br, string $sale, string $d, string $amt, string $cl) => (object)['id' => $id, 'branch' => $br, 'sale' => $sale, 'client' => $cl, 'date' => $d, 'amount' => $amt, 'method' => 'Nakit'];
$s->collections = [$C('t1', 'merkez', 'm3', '2026-11-06', '800.00', 'c1'), $C('t2', 'kuzey', 'k1', '2026-11-25', '1000.00', 'c2')];
$api->save($dealer, $scope, $now, (object)['revision' => $data['revision'], 'state' => $s]);

$rep = new BusinessReport($db); $actor = $identity->actor($dealer, $now);
$check = function (string $br, int $sales, int $revenue, int $count) use ($rep, $actor): array {
    $r = $rep->build($actor, '2026-11-01', '2026-11-30', $br); $b = $r['bridge']; $L = $r['ledger']['cur'];
    $tag = $br ?: 'tümü';
    ok($L['gross'] === $sales, "$tag: satış defteri yanlış: {$L['gross']} (beklenen $sales)");
    ok($r['kpi']['revenue'] === $revenue, "$tag: ciro yanlış: {$r['kpi']['revenue']} (beklenen $revenue)");
    ok($b['sales'] === $L['gross'] && $b['revenue'] === $r['kpi']['revenue'], "$tag: köprü uçları sayfalarla aynı değil");
    ok($b['sales'] - $b['unpaidOfPeriod'] + $b['fromOlder'] + $b['loose'] === $b['revenue'], "$tag: köprü ciroyu tutturmuyor: ".json_encode($b));
    ok($b['revenue'] + $b['otherIncome'] + $b['unmatched'] === $b['cashIn'], "$tag: köprü kasa girişini tutturmuyor: ".json_encode($b));
    ok($b['cashIn'] === $r['kpi']['cashIn'], "$tag: köprü kasa girişi KPI'dan farklı");
    $list = $rep->sales($actor, '2026-11-01', '2026-11-30', $br, 1, 200);
    ok($list['sum']['revenue'] === $L['gross'], "$tag: satış listesi defterden farklı: {$list['sum']['revenue']} / {$L['gross']}");
    ok($L['count'] === $count, "$tag: satış adedi yanlış: {$L['count']}");
    $dailySales = array_sum(array_map(fn($d) => (int)($d['sales'] ?? 0), $r['daily']));
    $dailyRev = array_sum(array_map(fn($d) => (int)($d['revenue'] ?? 0), $r['daily']));
    ok($dailySales === $L['gross'], "$tag: günlük satış grafiği defterden farklı: $dailySales");
    ok($dailyRev === $r['kpi']['revenue'], "$tag: günlük ciro grafiği KPI'dan farklı: $dailyRev");
    return $r;
};
// Tümü: satış m1 1000 + m2 2000 + k1 1500 + k2 700 = 5200; ciro m1 1000 + m3 800 + k1 500+1000 + k2 700 = 4000
$all = $check('', 520000, 400000, 4);
ok($all['ledger']['cur']['cancelled'] === 2 && $all['ledger']['cur']['cancelledAmount'] === 1400000, 'iptal sayımı yanlış: '.json_encode([$all['ledger']['cur']['cancelled'], $all['ledger']['cur']['cancelledAmount']]));
ok($all['bridge']['fromOlder'] === 80000, 'önceki dönem satışından tahsilat köprüde yok: '.$all['bridge']['fromOlder']);
ok($all['bridge']['unpaidOfPeriod'] === 200000, 'dönemde tahsil edilmeyen yanlış: '.$all['bridge']['unpaidOfPeriod']);
// Kuzey: satış 2200, ciro 2200; merkez: satış 3000, ciro 1800
$check('kuzey', 220000, 220000, 2);
$check('merkez', 300000, 180000, 2);
// İptal satış satış listesinde toplamda yok
$list = $rep->sales($actor, '2026-11-01', '2026-11-30', '', 1, 200);
ok($list['sum']['paid'] < 500000 + 900000, 'iptal satış ödenen toplamına girmiş');

// Çoklu işlem: 6 süreç (3 tümü + 3 kuzey) aynı anda aynı imza
$main = ['' => $sig($all), 'kuzey' => $sig($rep->build($actor, '2026-11-01', '2026-11-30', 'kuzey'))]; $procs = [];
for ($i = 0; $i < 6; $i++) { $br = $i % 2 ? 'kuzey' : ''; $procs[] = [$br, popen(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --child '.escapeshellarg(json_encode($dealer)).' '.escapeshellarg($br), 'r')]; }
foreach ($procs as [$br, $h]) { $o = trim((string)stream_get_contents($h)); pclose($h); ok($o === $main[$br], 'eşzamanlı süreç farklı sonuç ('.($br ?: 'tümü').'): '.$o); }

// Arayüz
$root = dirname(__DIR__).'/public/';
$rc = (string)file_get_contents($root.'report-center.js'); $css = (string)file_get_contents($root.'report-center.css'); $app = (string)file_get_contents($root.'app.js');
ok($rc !== '' && $css !== '', 'rapor merkezi dosyaları yok');
ok(str_contains($app, 'report-center.js?v=') && str_contains($app, 'report-center.css?v=') && str_contains($app, '"Rapor Merkezi"'), 'uygulama rapor merkezini yüklemiyor');
ok(!preg_match('/\$\{tr\(/', $rc), 'rapor merkezinde kaçışsız çeviri var');
ok(!str_contains($rc, 'tone: "hero"') && !str_contains($css, '.rc-kpi.hero'), 'tema .hero sınıfıyla çakışma geri geldi');
ok(!preg_match('/cls: "wide"/', $rc), 'genel .wide sınıfı çakışması geri geldi');
// Uzun ad (aktarılmış toplu satış içeriği) yan sütuna binmesin: metin 2 satır + tam metin ipucu; genel td{max-width} ile tek satır çakışması kapalı
ok(str_contains($rc, 'class="rc-clamp" title=') && str_contains($css, '.rc-root td{overflow:hidden;text-overflow:ellipsis}') && str_contains($css, '-webkit-line-clamp:2'), 'rapor tablosunda uzun yazı yan sütuna taşabilir');
$style = (string)file_get_contents($root.'style.css'); $start = (string)file_get_contents($root.'clinic-start.js');
ok(str_contains($style, ':is(.mk-table,.vzp-matrix,.clinic-note-table,.owner-lab-table,.oa-table,.icu-history,.bp-table,.dr-table,.cr-table) td:not(:has(') && str_contains($start, 'td.scrollWidth>td.clientWidth+1'), 'tek satırlık tablolarda taşma koruması yok');
foreach (['en','de','es','fa','fr','id','it','ja','ko','nl','pt','ru','zh'] as $l) {
    $d = json_decode((string)file_get_contents($root."ui-copy/$l.json"), true);
    ok(isset($d['Rapor Merkezi']) && $d['Rapor Merkezi'] !== 'Rapor Merkezi', "$l çevirisi eksik: Rapor Merkezi");
}
echo "TAMAM: köprü = ciro = kasa, defter = satış listesi = günlük grafik, iptal hariç, şube kapsamı, 6 eşzamanlı süreç, arayüz\n";
