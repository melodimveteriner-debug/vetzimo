<?php
// Ciro tahsilat esasıdır: Genel Bakış, satış geçmişi, satış raporu ve VeBot tahsil edilmeyen satışı ciro saymaz.
// Satışın parası hangi gün alınırsa o günün cirosuna girer; borç silme / indirim ve iptal edilen satış ciro değildir.
$fail = 0; $ok = function (bool $c, string $m) use (&$fail) { if (!$c) { $fail++; echo "KALDI: $m\n"; } };
$app = file_get_contents(__DIR__.'/../public/app.js');
$bot = file_get_contents(__DIR__.'/../public/vebot.js');
$ok(substr_count($app, 'function vzCashByDay(') === 1, 'vzCashByDay yok veya mükerrer');
$ok(str_contains($app, 'cx=new Set(vzYP("sales").filter(E=>E.status==="İptal")') && str_contains($app, 'if(E.status==="İptal")continue;'), 'iptal satış ciroda sayılıyor');
$ok(str_contains($app, '["Borç silme","İndirim"].includes(E.method)'), 'borç silme/indirim ciroya giriyor');
$ok(preg_match('/<div class="hn-tile t-blue"( data-hn-money)?><span>\$\{ae\("Bu ay ciro"\)\}<\/span>/', $app) && !str_contains($app, '<span>${ae("Bu ay satış")}</span>'), 'Genel Bakış hâlâ "Bu ay satış" (tahsil edilmemiş dahil) gösteriyor');
$ok(str_contains($app, '"Bugün henüz tahsilat yok"'), 'bugün kutusu tahsilat diliyle değil');
$ok(str_contains($app, '["Ciro (tahsil edilen)",Ht(a.cash)'), 'satış raporu ilk kartı tahsil edilen ciro değil');
$ok(!str_contains($bot, 'Toplam satış (ciro)'), 'VeBot satış tutarını ciro diye gösteriyor');
$ok(str_contains($bot, 'fill("Ciro (tahsil edilen) · {0}", p.label)') && str_contains($bot, 'row.method !== "Borç silme" && row.method !== "İndirim"') && str_contains($bot, '["Tahsil edilmedi", money(open)]'), 'VeBot ciro tahsilat esaslı değil');
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $l) {
    $j = json_decode(file_get_contents(__DIR__."/../public/ui-copy/$l.json"), true);
    foreach (['Bu ay ciro','Tahsil edilen tutar','Bugün henüz tahsilat yok','Ciro (tahsil edilen)','Ciro (tahsil edilen) · {0}','Tahsil edilmedi','Kapat'] as $k) $ok(!empty($j[$k]), "$l çevirisi eksik: $k");
}
echo $fail ? "KALDI ($fail)\n" : "GEÇTİ ciro-collected\n"; exit($fail ? 1 : 0);
