<?php
declare(strict_types=1);
// Satış sitesi Özellikler: "Neden bizi tercih etmelisiniz?" karşılaştırması ve son eklenen özellik sayfaları.
//  - Karşılaştırma bölümü Türkçe sayfada var, ilk sütun VetZimo, diğer programlar çoktan aza sıralı, VetZimo tümüne sahip.
//  - Hiçbir satış sitesi sayfasında rakip program adı geçmez (yalnız "Program A…J").
//  - 9 yeni özellik sayfası dosya, site haritası ve SEO tanımıyla birlikte var; vitrinde bağlantıları bulunur.
//  - Karşılaştırma ve yeni sayfa metinlerinin tamamı 13 dil kataloğunda var; çeviri sayfaya gerçekten uygulanıyor.
//  - Çoklu işlem: 13 dil aynı anda ayrı süreçlerde çevrilir; her biri tutarlı ve hatasız sonuç verir.
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__).'/src/MarketI18n.php';
use VetNet\Cpanel\MarketI18n;
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$root=dirname(__DIR__);
$pub=$root.'/public';
$file=static fn(string $p): string => $pub.'/market-pages/'.hash('sha256',$p).'.html';
$LANGS=['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'];

// Çocuk süreç: verilen dilde Özellikler sayfasını çevirip özetini yazar.
if (($argv[1] ?? '')==='--render') {
  $lang=$argv[2];
  $html=(string)file_get_contents($file('/platform/ozellikler'));
  $out=MarketI18n::render($html,$lang,MarketI18n::catalog($pub,$lang));
  preg_match('~<section class="vc-compare".*?</section>~s',$out,$m);
  $sec=$m[0] ?? '';
  echo json_encode(['lang'=>$lang,'len'=>strlen($out),'sec'=>hash('sha256',$sec),
    'tr'=>str_contains($sec,'Neden bizi tercih etmelisiniz') || str_contains($sec,'Karşılaştırılan programlarda yok'),
    'vz'=>substr_count($sec,'VetZimo')>3,
    'top'=>($c=strpos($out,'data-ms-compare'))!==false && $c>strpos($out,'<header class="intro"') && $c<(int)strpos($out,'data-ms-showcase')]),"\n";
  exit(0);
}

// 1) Türkçe sayfada karşılaştırma
$tr=(string)file_get_contents($file('/platform/ozellikler'));
ok(substr_count($tr,'data-ms-compare')===1,'Karşılaştırma bölümü yok ya da birden fazla');
ok(str_contains($tr,'Neden bizi tercih etmelisiniz?') && str_contains($tr,'HER ZAMAN ON ADIM ÖNDE'),'Başlık veya kapanış yazısı eksik');
// Karşılaştırma Özellikler sayfasının EN ÜSTÜNDE: başlığın hemen ardından, "Yeni özellikler" vitrininden önce
ok((bool)preg_match('~<header class="intro">.*?</header><section class="vc-compare" data-ms-compare~s',$tr),'Karşılaştırma sayfanın en üstünde (başlığın hemen altında) değil');
ok(strpos($tr,'data-ms-compare')<strpos($tr,'data-ms-showcase'),'Karşılaştırma vitrinden sonra kalmış');
ok(str_contains((string)file_get_contents($root.'/bin/market-features.py'),"lambda m: m.group(1) + compare_html()"),'Üretici karşılaştırmayı en üste koymuyor');
// Toplam özellik sayısı her yerde aynı: karşılaştırmadaki "N özellik · tek sistemde" = paketlerdeki "N/N özellik" (tek kaynak)
$sysTotal=\VetNet\Cpanel\Commerce::featureScore([])['total'];
ok((bool)preg_match('~<div class="vc-stats"><div><b>(\d+)</b>~',$tr,$st) && (int)$st[1]===$sysTotal,'Karşılaştırmadaki toplam özellik ('.($st[1] ?? '?').') paketlerdeki toplamla ('.$sysTotal.') aynı değil');
ok(str_contains($tr,'Karşılaştırılan özellikler') && !str_contains($tr,'>Toplam özellik<'),'Puan başlığı karşılaştırılan özellik olduğunu belirtmiyor');
ok(str_contains($tr,'<h3>14 dilde arayüz</h3>') && !str_contains($tr,'<h3>13 dilde arayüz</h3>'),'Dil sayısı 14 değil');
preg_match('~<thead>(.*?)</thead>~s',$tr,$th);
$heads=array_values(array_filter(array_map('trim',preg_split('~<[^>]+>~',$th[1] ?? ''))));
ok(($heads[1] ?? '')==='VetZimo','İlk program sütunu VetZimo değil: '.json_encode($heads,JSON_UNESCAPED_UNICODE));
ok(array_slice($heads,2)===array_map(static fn($c)=>'Program '.$c,range('A','J')),'Program sütunları A…J değil');
preg_match('~<tfoot>(.*?)</tfoot>~s',$tr,$tf);
preg_match_all('~<td[^>]*>\s*(\d+)\s*</td>~',$tf[1] ?? '',$tot);
$n=array_map('intval',$tot[1]); $all=$n[0] ?? 0;
preg_match('~<tbody>(.*?)</tbody>~s',$tr,$tb0);
$rows=preg_match_all('~<tr(?![^>]*vc-group)[^>]*>\s*<th[^>]*scope="row"~',$tb0[1] ?? '');
ok(count($n)===11 && $all>=40 && $all===$rows,'Toplam satırı hatalı: '.json_encode($n).' satır='.$rows);
$rest=array_slice($n,1); $sorted=$rest; rsort($sorted);
ok($rest===$sorted && $rest[0]<$all,'Programlar çoktan aza sıralı değil: '.implode(',',$rest));
preg_match('~<tbody>(.*?)</tbody>~s',$tr,$tb);
ok(substr_count($tb[1] ?? '','<tr')>=$all,'Tablo satırları eksik');

// 2) Rakip adı hiçbir satış sayfasında ve üretici betikte geçmez
$names='~\b(fuge|kolay ?vet|evetsmart|e-?vet ?smart|vet\.tc|bivet|bulut ?vet|doldurkab[ıi]|homesoft|cetasoft|asistan[ıi]m ?vet)\b~iu';
foreach (glob($pub.'/market-pages/*.html') as $f) ok(!preg_match($names,(string)file_get_contents($f),$mm),'Rakip adı satış sayfasında: '.basename($f).' → '.($mm[0] ?? ''));
foreach (['bin/market_extra.py','bin/market-features.py','public/market-showcase.css'] as $f) ok(!preg_match($names,(string)file_get_contents($root.'/'.$f)),"Rakip adı kaynakta: $f");

// 3) Yeni sayfalar: dosya, site haritası, SEO, vitrin bağlantısı
$NEW=['muayene-asistani','tahlil-fotograf-okuma','uyku-solunum-sayimi','videodan-topallik','barkodlu-satis','ilanlar','ekip-odul-prim','aile-fotograflari','hediye-sms','ciftlik-uygulamasi'];
$pages=array_column(json_decode((string)file_get_contents($pub.'/cpanel-market-pages.json'),true),0);
ok(count($pages)===count(array_unique($pages)),'Site haritasında yinelenen yol var');
$seo=(string)file_get_contents($root.'/src/MarketSeo.php');
foreach ($NEW as $s) {
  $p='/platform/ozellikler/'.$s;
  ok(is_file($file($p)),"Sayfa dosyası yok: $p");
  ok(in_array($p,$pages,true),"Site haritasında yok: $p");
  ok(substr_count($seo,"'$p' =>")===1,"SEO tanımı yok ya da yinelenmiş: $p");
  ok(str_contains($tr,'href="'.$p.'"'),"Özellikler vitrininde bağlantı yok: $p");
  $h=(string)file_get_contents($file($p));
  ok(str_contains($h,'class="ms-art"') && str_contains($h,'market-showcase.css?v=5'),"Görsel ya da stil eksik: $p");
}

// 4) Çeviri kapsamı: üretici betiğin tüm metinleri 13 dilde
$py=trim((string)shell_exec('cd '.escapeshellarg($root).' && python3 -I -c '.escapeshellarg(
  "import sys,json,re; sys.path.insert(0,'bin'); import market_extra as m\n".
  "s=set(m.strings())\n".
  "for f in m.FEATURES_NEW: s|={f[2],f[3],f[4],f[5],*f[6]}\n".
  "for a in m.ART_NEW.values(): s|=set(re.findall(r'aria-label=\"([^\"]+)\"',a))\n".
  "print(json.dumps(sorted(x for x in s if re.search('[a-zçğıöşü]{3}',x))))").' 2>/dev/null'));
$strings=json_decode($py,true);
ok(is_array($strings) && count($strings)>100,'Metin listesi alınamadı');
foreach ($LANGS as $l) {
  $cat=MarketI18n::catalog($pub,$l);
  $miss=array_values(array_filter($strings,static fn($s)=>!isset($cat[$s]) || trim((string)$cat[$s])==='' || ($cat[$s]===$s && mb_strlen($s)>20)));
  ok(!$miss,"$l kataloğunda eksik çeviri (".count($miss)."): ".($miss[0] ?? ''));
}

// 5) Çoklu işlem: 13 dil aynı anda ayrı süreçlerde, ikişer kez
$handles=[];
foreach (array_merge($LANGS,$LANGS) as $l) { $pp=[]; $proc=proc_open([PHP_BINARY,__FILE__,'--render',$l],[1=>['pipe','w'],2=>['pipe','w']],$pp); $handles[]=[$proc,$pp,$l]; }
$res=[];
foreach ($handles as [$proc,$pp,$l]) {
  $o=stream_get_contents($pp[1]); $e=stream_get_contents($pp[2]); fclose($pp[1]); fclose($pp[2]);
  ok(proc_close($proc)===0 && $e==='','Süreç hatası ('.$l.'): '.$e);
  $j=json_decode(trim($o),true); ok(is_array($j),'Süreç çıktısı okunamadı: '.$l);
  ok(!$j['tr'] && $j['vz'] && $j['len']>20000,"$l: karşılaştırma çevrilmedi ya da eksik");
  ok(!empty($j['top']),"$l: karşılaştırma sayfanın en üstünde değil");
  $res[$l][]=$j['sec'];
}
foreach ($res as $l=>$h) ok(count($h)===2 && $h[0]===$h[1],"$l: eşzamanlı çeviri sonuçları farklı");
ok(count(array_unique(array_map(static fn($h)=>$h[0],$res)))===count($LANGS),'Diller birbirinin aynısı çıktı');

echo "market-compare: tamam\n";
