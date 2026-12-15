<?php
declare(strict_types=1);
// İşletme analizi TAHSİLAT ESASI: ciro, kâr ve tüm kârlılık yalnız parası alınan satıştan, paranın alındığı gün yazılır.
// 0 tahsilatlı satış ciroda/kârda görünmez, yalnız açık alacakta durur; sonraki ay alınan tahsilat o aya yazılır;
// kısmi ödeme oranla; borç silme hiç kâra girmez; personel cirosu da aynı kurala uyar.
// 6 eşzamanlı süreç aynı sonucu üretir. Arayüz: rapor kartları, ana sayfa kartı ve Satış Geçmişi tahsilat esasına göre.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,BusinessReport};
require __DIR__.'/bootstrap.php';
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "HATA: $m\n"); exit(1); } }
$db = Database::connect(getenv('VETNET_TEST_DSN'), 'root', '');
$sig = static fn(array $r): string => sha1(json_encode([$r['kpi'], $r['previous'], $r['debt'], $r['staff'], $r['timeline']]));

if (($argv[1] ?? '') === '--child') {
    $c = json_decode((string)$argv[2], true);
    $actor = (new IdentityApi($db))->actor($c, time());
    echo $sig((new BusinessReport($db))->build($actor, '2026-11-01', '2026-11-30', '')), "\n";
    exit(0);
}

(new Installer($db, dirname(__DIR__)))->install('Tahsilat Esası Test', '05551000072', 'te@example.test', 'Te-test-secret-42');
$now = time(); $login = new DealerLogin($db, str_repeat('t', 32)); $identity = new IdentityApi($db); $work = new DealerWorkspace($db); $api = new ClinicApi($work);
$cookies = fn(array $l) => [SessionRepository::SESSION_COOKIE => $l['token'], SessionRepository::DEVICE_COOKIE => $l['device']];
$dealer = $cookies($login->signIn('05551000072', 'Te-test-secret-42', '192.0.2.72', $now));
$scope = $identity->actor($dealer, $now)['membership_id'];

// Sentetik veri (gerçek kişi yok). Tutarlar TL; rapor kuruş döndürür.
$data = $work->read($dealer, $now); $s = $data['state'];
$s->clients = [(object)['id' => 'c1', 'branch' => 'merkez', 'name' => 'Örnek Borçlu', 'phone' => '05550000201'],
               (object)['id' => 'c2', 'branch' => 'merkez', 'name' => 'Örnek Ödeyen', 'phone' => '05550000202']];
$S = fn(string $id, string $d, string $amt, string $paid, string $cl = 'c2', string $who = '') => (object)['id' => $id, 'branch' => 'merkez', 'client' => $cl, 'date' => $d, 'amount' => $amt, 'paid' => $paid, 'method' => 'Nakit', 'detail' => 'Muayene', 'clinician' => $who,
    'items' => json_encode([['name' => 'Muayene', 'quantity' => '1', 'price' => $amt, 'vat' => '0', 'taxMode' => 'KDV Dahil', 'stock' => 'Hayır']]), 'discount' => '0', 'discountType' => 'GenelToplamTL'];
$s->sales = [
    $S('s1', '2026-11-10', '4000.00', '0', 'c1', 'Personel A'),   // bayinin örneği: hiç tahsil edilmedi
    $S('s2', '2026-10-20', '1000.00', '0', 'c2', 'Personel B'),   // ekimde satıldı, kasımda tahsil edildi
    $S('s3', '2026-11-12', '2000.00', '500.00', 'c2', 'Personel B'), // kısmi: 500 peşin + 500 sonra, 1000 açık
    $S('s4', '2026-11-15', '300.00', '0', 'c1'),                  // borcu silindi
    $S('s5', '2026-11-18', '500.00', '500.00', 'c2'),             // peşin tam ödeme
];
$C = fn(string $id, string $sale, string $d, string $amt, string $m = 'Nakit') => (object)['id' => $id, 'branch' => 'merkez', 'sale' => $sale, 'client' => 'c2', 'date' => $d, 'amount' => $amt, 'method' => $m];
$s->collections = [$C('k1', 's2', '2026-11-05', '1000.00'), $C('k2', 's3', '2026-11-20', '500.00'), $C('k3', 's4', '2026-11-16', '300.00', 'Borç silme')];
$api->save($dealer, $scope, $now, (object)['revision' => $data['revision'], 'state' => $s]);

$r = (new BusinessReport($db))->build($identity->actor($dealer, $now), '2026-11-01', '2026-11-30', '');
$k = $r['kpi']; $p = $r['previous'];
ok(($k['basis'] ?? '') === 'cash', 'rapor tahsilat esası işaretini taşımıyor');
// Kasım cirosu: s2 1000 + s3 1000 + s5 500 = 2500 TL. s1 (0 tahsil) ve s4 (borç silme) yok.
ok($k['revenue'] === 250000, 'ciro tahsilat esası değil: '.$k['revenue'].' (beklenen 250000)');
ok($k['grossProfit'] === 250000 && $k['netProfit'] === 250000, 'kâr tahsil edilmeyen parayı içeriyor: '.$k['grossProfit'].'/'.$k['netProfit']);
ok($k['count'] === 3, 'satış adedi tahsilat esası değil: '.$k['count']);
ok($k['unpaidSales'] === 530000, 'dönemde tahsil edilmeyen tutar yanlış: '.$k['unpaidSales']);
ok($r['debt']['total'] === 500000, 'açık alacak yanlış: '.$r['debt']['total'].' (beklenen 500000: s1 4000 + s3 1000)');
ok($k['writeOffs'] === 30000, 'borç silme ayrı gösterilmiyor');
// Kasa girişi: s3 peşin 500 + s5 peşin 500 + k1 1000 + k2 500 = 2500 TL (borç silme kasaya girmez)
ok($k['cashIn'] === 250000, 'kasaya giren yanlış: '.$k['cashIn']);
// Ekim: s2 satıldı ama parası alınmadı → ekim cirosu 0, ekimde açık kalan 0 (kasımda ödendi)
ok($p['revenue'] === 0 && $p['grossProfit'] === 0, 'önceki dönemde tahsil edilmeyen satış ciroya yazılmış: '.$p['revenue']);
ok($p['unpaidSales'] === 0, 'önceki dönem tahsil edilmeyen yanlış: '.$p['unpaidSales']);
// Personel: A'nın satışı hiç tahsil edilmedi → ciro 0; B: s2 1000 + s3 1000 = 2000 TL
$st = []; foreach ($r['staff'] as $row) $st[$row['name']] = $row['revenue'];
ok(($st['Personel A'] ?? 0) === 0, 'tahsil edilmeyen satış personel cirosuna yazılmış');
ok(($st['Personel B'] ?? 0) === 200000, 'personel cirosu tahsilat esası değil: '.($st['Personel B'] ?? 'yok'));
// Zaman çizelgesi: kasım toplamı ciroya eşit
$tl = array_sum(array_column($r['timeline'], 'revenue'));
ok($tl === 250000, 'dönem grafiği tahsilat esası değil: '.$tl);
// Ekim raporu: s2 o dönemde ciroda yok, ama ekimde tahsil edilmeyen olarak görünür
$ro = (new BusinessReport($db))->build($identity->actor($dealer, $now), '2026-10-01', '2026-10-31', '');
ok($ro['kpi']['revenue'] === 0 && $ro['kpi']['unpaidSales'] === 0, 'ekim raporu: '.$ro['kpi']['revenue'].'/'.$ro['kpi']['unpaidSales']);

// Satış listesi (tarihe göre) değişmedi: tutar/ödenen/açık sütunları
$list = (new BusinessReport($db))->sales($identity->actor($dealer, $now), '2026-11-01', '2026-11-30', '', 1, 50);
ok($list['sum']['revenue'] === 680000 && $list['sum']['open'] === 530000 - 30000 + 0, 'satış listesi bozuldu: '.json_encode($list['sum']));

// Çoklu işlem: 6 süreç aynı anda aynı raporu üretir
$main = $sig($r); $procs = [];
for ($i = 0; $i < 6; $i++) $procs[] = popen(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --child '.escapeshellarg(json_encode($dealer)), 'r');
foreach ($procs as $h) { $o = trim((string)stream_get_contents($h)); pclose($h); ok($o === $main, 'eşzamanlı süreç farklı sonuç: '.$o); }

// Arayüz: rapor kartı ve P&L, ana sayfa kartı, Satış Geçmişi, çeviriler
$root = dirname(__DIR__).'/public/';
$br = (string)file_get_contents($root.'business-reports.js'); $app = (string)file_get_contents($root.'app.js');
ok(str_contains($br, 'k.unpaidSales') && str_contains($br, 'Tahsil edilen satış (KDV dahil)') && str_contains($br, 'Tahsilat esası:'), 'rapor ekranı tahsilat esasını göstermiyor');
ok(str_contains($app, 'function vzCashByDay(') && str_contains($app, '"Bu Ay Tahsil Edilen Satış"') && !str_contains($app, '"Bu Ayki Toplam Satış"'), 'ana sayfa satış kartı hâlâ satış tarihine göre');
ok(substr_count($app, 'vzCashByDay(') >= 3, 'Satış Geçmişi tahsil edilen tutarı göstermiyor');
ok(str_contains($app, '["Borç silme","İndirim"].includes(E.method)'), 'ana sayfa borç silmeyi tahsilat sayıyor');
foreach (['en','de','es','fa','fr','id','it','ja','ko','nl','pt','ru','zh'] as $l) {
    $d = json_decode((string)file_get_contents($root."ui-copy/$l.json"), true);
    foreach (['Tahsil edilmeyen','açık alacakta','Tahsil edilen satış (KDV dahil)','Bu Ay Tahsil Edilen Satış','Tahsilat gününe göre · KDV dahil','Ciro ve kâr tahsilat esasıdır: yalnız tahsil edilen para, alındığı ayda sayılır.'] as $key)
        ok(isset($d[$key]) && $d[$key] !== '' && $d[$key] !== $key, "$l çevirisi eksik: $key");
}
// Ana sayfa hesabını node ile çalıştır: aynı veriyle kasım günlük tahsilat toplamı 2500 TL
$fn = ''; if (preg_match('/function vzCashByDay\(from,to\)\{.*?return A\}/s', $app, $m)) $fn = $m[0];
ok($fn !== '', 'vzCashByDay bulunamadı');
$js = 'const se=v=>Math.round(parseFloat(String(v||0))*100)||0;const DB='.json_encode(['sales' => $s->sales, 'collections' => $s->collections]).';const Y=k=>DB[k],vzYP=Y;'.$fn.';const A=vzCashByDay("2026-11-01","2026-11-30");let t=0;for(const v of A.values())t+=v;console.log(t+"|"+(A.get("2026-11-10")||0)+"|"+(A.get("2026-11-16")||0));';
$out = trim((string)shell_exec('node -e '.escapeshellarg($js).' 2>&1'));
ok($out === '250000|0|0', 'ana sayfa tahsilat hesabı rapordan farklı: '.$out);
echo "TAMAM: tahsilat esası (ciro/kâr/personel/grafik/ana sayfa), açık alacak, borç silme, 6 eşzamanlı süreç\n";
