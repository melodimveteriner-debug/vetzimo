<?php
declare(strict_types=1);
// Satış sitesi SEO: her sayfanın başlık/açıklama uzunluğu, canonical, robots, Open Graph, geçerli JSON-LD, site haritası,
// takma adların (deneme) haritada olmaması, botların Türkçe sürümü görmesi ve yönetici metninin korunması.
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__).'/src/MarketSeo.php';
require_once dirname(__DIR__).'/src/UiLocale.php';
use VetNet\Cpanel\{MarketSeo,UiLocale};
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$root=dirname(__DIR__).'/public';
$pages=json_decode(file_get_contents($root.'/cpanel-market-pages.json'),true);
$listed=array_column($pages,0);
foreach (MarketSeo::PAGES as $path=>[$t,$d,$n]) {
  ok(in_array($path,$listed,true),"SEO haritasında olup sayfa listesinde olmayan yol: $path");
  ok(mb_strlen($t)<=60 && mb_strlen($d)>=90 && mb_strlen($d)<=160 && $n!=='',"Başlık/açıklama uzunluğu uygun değil: $path");
  ok(is_file($root.'/market-pages/'.hash('sha256',$path).'.html'),"Sayfa dosyası yok: $path");
}
foreach ($listed as $path) ok(isset(MarketSeo::PAGES[$path]) || isset(MarketSeo::ALIASES[$path]),"Anahtar kelime tanımı eksik sayfa: $path");
ok(count(array_unique(array_column(MarketSeo::PAGES,0)))===count(MarketSeo::PAGES),'Yinelenen başlık var');
ok(count(array_unique(array_column(MarketSeo::PAGES,1)))===count(MarketSeo::PAGES),'Yinelenen açıklama var');
$co=['marka'=>'Vetzimo.com','unvan'=>'Örnek A.Ş.','adres'=>'Eskişehir','destek_eposta'=>'destek@example.test','telefon'=>''];
$tpl='<!doctype html><html lang="tr"><head><title>Eski · VetZimo</title><meta name="description" content="eski"></head><body><a href="/platform">Ana</a><a href="/platform/deneme">Demo</a><h1>x</h1></body></html>';
$h=MarketSeo::apply($tpl,'/platform/ozellikler/asi','https://vetzimo.example',false,$co);
ok(str_contains($h,'<title>Veteriner Aşı Takip Programı ve Hatırlatma | VetZimo</title>') && substr_count($h,'<link rel="canonical"')===1 && str_contains($h,'href="https://vetzimo.example/platform/ozellikler/asi"'),'Başlık/canonical hatalı');
ok(str_contains($h,'og:image') && str_contains($h,'twitter:card') && str_contains($h,'index, follow'),'OG/robots eksik');
ok(str_contains($h,'href="/"') && str_contains($h,'href="/platform/demo"') && !str_contains($h,'href="/platform"'),'İç bağlantılar canonical adrese çevrilmedi');
preg_match('~<script type="application/ld\+json">(.*?)</script>~s',$h,$m); $ld=json_decode($m[1] ?? '',true);
$types=array_column($ld['@graph'] ?? [],'@type');
ok(in_array('Organization',$types,true) && in_array('BreadcrumbList',$types,true) && in_array('WebPage',$types,true),'JSON-LD eksik: '.implode(',',$types));
$home=MarketSeo::apply($tpl,'/platform','https://vetzimo.example',false,$co);
ok(str_contains($home,'href="https://vetzimo.example/"') && str_contains($home,'"SoftwareApplication"'),'Ana sayfa canonical/uygulama verisi hatalı');
$alias=MarketSeo::apply($tpl,'/platform/deneme','https://vetzimo.example',false,$co);
ok(str_contains($alias,'noindex, follow') && str_contains($alias,'href="https://vetzimo.example/platform/demo"'),'Takma ad noindex/canonical değil');
$admin=MarketSeo::apply($tpl,'/platform/ozellikler/asi','https://vetzimo.example',true,$co);
ok(str_contains($admin,'<title>Eski · VetZimo</title>'),'Yönetici başlığı ezildi');
$xss=MarketSeo::apply(str_replace('Eski','</script><script>alert(1)</script>',$tpl),'/platform/yok','https://vetzimo.example',true,$co);
preg_match('~<script type="application/ld\+json">(.*?)</script>~s',$xss,$m2); ok(!str_contains($m2[1],'<script'),'JSON-LD içinde etiket kaçışı yok');
$r=MarketSeo::robots('https://vetzimo.example');
ok(str_contains($r,'Disallow: /api/') && str_contains($r,'Sitemap: https://vetzimo.example/sitemap.xml') && !str_contains($r,'Disallow: /platform'),'robots.txt hatalı');
$sm=MarketSeo::sitemap('https://vetzimo.example',$pages,$root.'/market-pages',['kvkk-aydinlatma']);
$x=simplexml_load_string($sm); ok($x!==false,'Site haritası geçerli XML değil');
$locs=array_map('strval',iterator_to_array($x->url ? (function() use($x){ foreach($x->url as $u) yield (string)$u->loc; })() : [],false));
ok(in_array('https://vetzimo.example/',$locs,true) && !in_array('https://vetzimo.example/platform/deneme',$locs,true) && !in_array('https://vetzimo.example/platform',$locs,true) && count($locs)===count($locs=array_unique($locs)),'Site haritası içeriği hatalı');
ok(MarketSeo::isBot('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)') && MarketSeo::isBot('Mozilla/5.0 (compatible; bingbot/2.0)') && !MarketSeo::isBot('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Safari/604.1'),'Bot tanıma hatalı');
$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0 (compatible; Googlebot/2.1)'; $_SERVER['HTTP_CF_IPCOUNTRY']='US'; $_SERVER['HTTP_ACCEPT_LANGUAGE']='en-US';
ok(str_contains(@UiLocale::page('<html lang="tr"><head></head></html>',[]),'<html lang="tr"'),'Bot İngilizce sürümü görüyor');
$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0 Firefox/130';
ok(str_contains(@UiLocale::page('<html lang="tr"><head></head></html>',[]),'<html lang="en"'),'İnsan ziyaretçide otomatik dil bozuldu');
echo "satış sitesi SEO: tamam\n";
