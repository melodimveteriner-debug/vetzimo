<?php
declare(strict_types=1);
// Rasyon hedefleri (Dengeli / Üreme / Süt / Besi) ve sağlık karnesi: hedefe göre ek sınırlar, risk düzeyleri, beklenen süt ve
// günlük canlı ağırlık artışı. "Dengeli" seçimde eski hesap birebir aynı kalır (geriye uyum). Veritabanı gerektirmez.
use VetNet\Cpanel\LivestockFeed as F;
require __DIR__.'/bootstrap.php';
function ok(bool $v, string $m): void { if (!$v) throw new RuntimeException($m); }
$lib = [];
foreach (F::FEEDS as $k => [$name, $kind, $dm, $nel, $cp, $ndf, $ca, $ph, $forage, $max])
  $lib[$k] = ['id' => 'std_'.$k, 'name' => $name, 'kind' => $kind, 'dm' => $dm, 'nel' => $nel, 'cp' => $cp, 'ndf' => $ndf, 'ca' => $ca, 'p' => $ph, 'forage' => (bool)$forage, 'maxKg' => $max, 'price' => 0.0];
$price = ['misir_silaj' => 3, 'yonca_kuru' => 9, 'bugday_saman' => 4, 'arpa' => 11, 'misir' => 12, 'soya_kuspe' => 24, 'sut_yemi' => 14, 'besi_yemi' => 13, 'dcp' => 30, 'mermer_tozu' => 3, 'tuz' => 4];
$items = fn(array $ks) => array_map(fn($k) => ['feed' => ['price' => $price[$k] ?? 0] + $lib[$k], 'min' => 0, 'max' => $lib[$k]['maxKg']], $ks);
$dairy = $items(['misir_silaj', 'yonca_kuru', 'bugday_saman', 'arpa', 'misir', 'soya_kuspe', 'sut_yemi', 'dcp', 'mermer_tozu', 'tuz']);
$base = F::requirements('sagmal', 'sigir', ['bw' => 650, 'milk' => 32, 'fat' => 3.7, 'protein' => 3.2]);

// 1) Geriye uyum: denge hedefi ek sınır eklemez, sonuç hedefsiz hesapla aynı
$old = F::optimize($dairy, $base);
$dg = F::optimize($dairy, F::applyGoal($base, 'denge'));
ok(json_encode($old['lines']) === json_encode($dg['lines']), 'denge hedefi eski rasyonu değiştirmemeli');
ok(!isset(F::applyGoal($base, 'denge')['nfcMax']), 'denge: ek sınır olmamalı');

// 2) Süt hedefi: NFC ≤ 42, protein ≤ 18.5, süt karnesi
$sut = F::optimize($dairy, F::applyGoal($base, 'sut'));
ok($sut['health']['goal'] === 'sut', 'hedef karnede görünmeli');
ok($sut["got"]["nfc"] <= 40 * 1.03, 'süt hedefinde NFC sınırı: '.$sut['got']['nfc']);
ok(isset($sut['health']['perf']['milkExpected']) && $sut['health']['perf']['milkExpected'] > 20, 'beklenen süt hesaplanmalı');
$keys = array_column($sut['health']['risks'], 'key');
foreach (['asidoz', 'deplasman', 'ayak', 'dol', 'sutDusus', 'sutYag', 'sutProtein', 'ketozis'] as $k) ok(in_array($k, $keys, true), 'sağmalda risk eksik: '.$k);
$lvl = array_column($sut['health']['risks'], 'level', 'key');
ok($lvl['asidoz'] <= 1 && $lvl['sutYag'] <= 1, 'dengeli süt rasyonunda asidoz/süt yağı yüksek çıkmamalı');
ok($sut['health']['score'] >= 60, 'süt rasyonu puanı: '.$sut['health']['score']);

// 3) Üreme hedefi: protein üst sınırı (embriyo kaybı) uygulanır
$ur = F::optimize($dairy, F::applyGoal($base, 'ureme'));
ok($ur['got']['cp'] <= 17.0 * 1.03, 'üreme hedefinde HP üst sınırı: '.$ur['got']['cp']);
$yak = F::applyGoal(F::requirements('yakin', 'sigir', ['bw' => 680]), 'ureme');
ok(($yak['caMax'] ?? 0) == 0.5, 'doğuma yakın dönemde düşük Ca');

// 4) Kötü rasyon: yalnız kesif → asidoz, süt yağı, ayak yüksek risk
$bad = F::analyse($items(['misir_silaj', 'arpa', 'misir', 'soya_kuspe']), [10, 9, 6, 3], $base);
$bl = array_column($bad['health']['risks'], 'level', 'key');
ok($bl['asidoz'] === 2 && $bl['sutYag'] === 2 && $bl['ayak'] === 2, 'aşırı kesif rasyonda yüksek risk bekleniyor: '.json_encode($bl));
ok($bad['health']['score'] < $sut['health']['score'], 'kötü rasyonun puanı düşük olmalı');

// 5) Besi hedefi: GCAA, yem dönüşümü, hedefe gün
$bt = F::applyGoal(F::requirements('besi', 'sigir', ['bw' => 420, 'adg' => 1.5, 'targetBw' => 620]), 'besi');
$besi = F::optimize($items(['misir_silaj', 'bugday_saman', 'arpa', 'misir', 'soya_kuspe', 'besi_yemi', 'mermer_tozu', 'tuz']), $bt);
$pf = $besi['health']['perf'];
ok($pf['adgExpected'] > 1.2 && $pf['adgTarget'] == 1.5, 'beklenen GCAA: '.json_encode($pf));
ok(($pf['daysToTarget'] ?? 0) > 90 && ($pf['daysToTarget'] ?? 0) < 200 && ($pf['fcr'] ?? 0) > 4, 'hedef ağırlığa gün ve yem dönüşümü');
ok($besi['got']['forage'] >= 15 * 0.97, 'besi hedefinde kaba yem ≥ %15');
$bk = array_column($besi['health']['risks'], 'key');
foreach (['gelisim', 'asidoz', 'sisme', 'ayak', 'idrarTasi'] as $k) ok(in_array($k, $bk, true), 'besi riski eksik: '.$k);

// 6) Kuru dönemde aşırı enerji → yağlanma/ketozis
$kt = F::requirements('kuru', 'sigir', ['bw' => 650]);
$fat = F::analyse($items(['misir_silaj', 'arpa']), [30, 5], $kt);
$fl = array_column($fat['health']['risks'], 'level', 'key');
ok($fl['yaglanma'] >= 1 && $fl['ketozis'] >= 1, 'kuru dönemde fazla enerji uyarısı: '.json_encode($fl));
// 7) Besi hedefi Ca:P'yi korur (kireç taşı varken idrar taşı riski yükselmez)
$b2 = F::optimize($items(['misir_silaj', 'bugday_saman', 'arpa', 'misir', 'bugday_kepek', 'soya_kuspe', 'mermer_tozu', 'tuz']), F::applyGoal(F::requirements('besi', 'sigir', ['bw' => 420, 'adg' => 1.5]), 'besi'));
ok(($b2['got']['caP'] ?? 0) >= 1.45, 'besi hedefinde Ca:P: '.$b2['got']['caP']);
echo "ration-goals: TAMAM\n";
