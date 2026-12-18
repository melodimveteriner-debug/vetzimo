<?php
declare(strict_types=1);
// "Son eklenen özellikler" karşılaştırması (satış sitesi + bayi mağazası):
//  - Her satır var olan bir paket ayarına bağlıdır; yeni paket anahtarı açılmaz, yuvarlak gösterge sayısı değişmez.
//  - Büyükbaş satırları yalnız büyükbaşı açıkça seçili pakette tiklenir; modül kapalıysa ilgili satır ✗ olur.
//  - Çoklu işlem: paketler ayrı süreçlerde kaydedilirken sayfa ayrı süreçlerde çizilir; her çizim kendi içinde tutarlıdır.
use VetNet\Cpanel\{Database,Installer,ClinicAccess,Commerce};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }

/** İkinci (yeni özellikler) tablosunu satır satır okur: [etiket => [sütun => tik mi]]. */
function newTable(string $html): array {
    ok(preg_match_all('~<table.*?</table>~s',$html,$t)===2,'Sayfada iki karşılaştırma tablosu olmalı');
    preg_match_all('~<th scope="col">(.*?)</th>~',$t[0][1],$cols);
    $out=[];
    preg_match_all('~<tr[^>]*><th scope="row">(.*?)</th>(.*?)</tr>~s',$t[0][1],$rows,PREG_SET_ORDER);
    foreach ($rows as [, $label, $cells]) {
        preg_match_all('~<td>(.*?)</td>~s',$cells,$c);
        foreach ($c[1] as $i=>$cell) $out[html_entity_decode($label,ENT_QUOTES)][html_entity_decode($cols[1][$i+1],ENT_QUOTES)]=str_contains($cell,'pk-yes');
    }
    ok(count($out)===count(Commerce::HIGHLIGHT_ROWS),'Yeni özellik satır sayısı farklı ('.count($out).')');
    return $out;
}
function check(Commerce $c,string $where): void {
    // Tablo ve katalog ayrı okunur; arada başka süreç kaydederse tutarlı bir anı yakalayana kadar yeniden okunur.
    for ($try=0;;$try++) {
        $before=$c->publishedCatalog(); $tab=newTable($c->marketPackages()); $cat=$c->publishedCatalog();
        if ($before==$cat || $try>=50) break;
        usleep(20000);
    }
    foreach ($cat as $plan) foreach (Commerce::highlights($plan) as $label=>$on)
        ok(($tab[$label][$plan['name']] ?? null)===$on,"$where: {$plan['name']} / $label tabloda farklı");
}

if (($argv[1] ?? '')==='--child') {
    $db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
    $c=new Commerce($db);
    if ($argv[2]==='render') { for ($i=0;$i<6;$i++) check($c,'süreç'); echo "ok\n"; exit(0); }
    $id=$argv[3];$farm=$argv[4]==='1';
    for ($i=0;$i<5;$i++) {
        $mods=array_fill_keys(array_keys(ClinicAccess::MODULES),'write');
        if (!$farm) $mods['reports']='none';
        $caps=array_fill_keys(array_keys(ClinicAccess::FEATURES),true);
        $caps['livestock']=$farm; $caps['webSite']=$farm;
        $c->savePackage((object)['id'=>$id,'name'=>'Yeni '.$id,'description'=>'Yeni özellik testi','published'=>true,'rank'=>95,
            'monthly'=>100000,'yearly'=>1000000,'terms'=>(object)[],'modules'=>(object)$mods,'capabilities'=>(object)$caps]);
    }
    echo "ok\n"; exit(0);
}

$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Yeni Test','05551000141','yeni@example.test','Yeni-test-secret-42');
$c=new Commerce($db);
foreach (['yeni-a','yeni-b'] as $id)
    $c->savePackage((object)['id'=>$id,'create'=>true,'name'=>'Yeni '.$id,'description'=>'Yeni özellik testi','published'=>true,'rank'=>95,
        'monthly'=>100000,'yearly'=>1000000,'terms'=>(object)[],'modules'=>(object)array_fill_keys(array_keys(ClinicAccess::MODULES),'write')]);

// 1) Kurallar
$base=['modules'=>array_fill_keys(array_keys(ClinicAccess::MODULES),'write'),'capabilities'=>['livestock'=>false]+array_fill_keys(array_keys(ClinicAccess::FEATURES),true)];
$h=Commerce::highlights($base);
ok($h['Yıl Özeti: sesli ve görselli klinik yıl hikâyesi'] && $h['Özel gün ve hafta temaları (Klinik Nabzı)'],'Her pakette olan satırlar tikli değil');
ok(!$h['Senkronizasyon protokolleri ve kulak implantı'],'Büyükbaş seçilmemiş pakette büyükbaş satırı tikli');
$b=$base; $b['capabilities']['livestock']=true; $b['modules']['reports']='none'; $b['capabilities']['webSite']=false;
$h=Commerce::highlights($b);
ok($h['Rasyon hazırlayıcı ve yem deposu'] && !$h['Raporlar merkezi: satış, kasa ve şube ayrımlı raporlar'] && !$h['Kendi alan adınızla klinik web sitesi'],'Modül/özellik kapatma satıra yansımıyor');
ok(Commerce::featureScore($b)===Commerce::featureScore($b+['x'=>1]),'Gösterge değişmemeli');
foreach (Commerce::HIGHLIGHT_ROWS as $rule) if ($rule!=='all') {
    [$k,$key]=explode(':',$rule,2);
    ok($k==='mod' ? isset(ClinicAccess::MODULES[$key]) : isset(ClinicAccess::FEATURES[$key]),"Bağlı ayar yok: $rule");
}
check($c,'tek süreç');

// 2) Bayi mağazası aynı kuralı kullanır
$idx=(string)file_get_contents(dirname(__DIR__).'/public/index.php');
ok(str_contains($idx,"'highlights'=>VetNet\\Cpanel\\Commerce::highlights(\$plan)"),'Mağaza paket listesi highlights göndermiyor');
$shop=(string)file_get_contents(dirname(__DIR__).'/public/center-shop.js');
ok(str_contains($shop,'p.highlights?.[l]') && str_contains($shop,'Son eklenen özellikler'),'Mağazada yeni özellik karşılaştırması yok');

// 3) 13 dil
foreach (glob(dirname(__DIR__).'/public/ui-copy/*.json') as $f) {
    $d=json_decode((string)file_get_contents($f),true);
    foreach ([...array_keys(Commerce::HIGHLIGHT_ROWS),'Son eklenen özellikler'] as $k) ok(isset($d[$k]) && $d[$k]!==$k,basename($f).": çeviri eksik: $k");
}

// 4) Çoklu işlem: 2 süreç aynı anda paket kaydeder, 4 süreç aynı anda sayfayı çizer.
$php=escapeshellarg(PHP_BINARY);$me=escapeshellarg(__FILE__);
$procs=[];$pipes=[];
foreach ([['save','yeni-a','1'],['save','yeni-b','0'],['render'],['render'],['render'],['render']] as $a)
    $procs[]=proc_open($php.' '.$me.' --child '.implode(' ',array_map('escapeshellarg',$a)),[1=>['pipe','w'],2=>['pipe','w']],$pipes[]);
foreach ($procs as $i=>$p) {
    $o=stream_get_contents($pipes[$i][1]).stream_get_contents($pipes[$i][2]);
    ok(proc_close($p)===0 && trim($o)==='ok','Eşzamanlı süreç hata verdi: '.trim($o));
}
check($c,'eşzamanlı kayıt sonrası');
$cat=$c->catalog();
ok(Commerce::highlights($cat['yeni-a'])['Saha güzergahı, gerçek yol rotası ve Hekim Çağır']===true,'yeni-a büyükbaş satırı tikli olmalı');
ok(Commerce::highlights($cat['yeni-b'])['Raporlar merkezi: satış, kasa ve şube ayrımlı raporlar']===false,'yeni-b raporlar kapalı olmalı');
echo "package-highlights: tamam\n";
