<?php
declare(strict_types=1);
// Paket kartlarındaki yuvarlak özellik göstergesi (örn. 53/54):
//  - Toplam = satış sitesi karşılaştırma tablosundaki "Temel modüller" + "Özellikler" satır sayısı.
//  - Her kartın sayısı = o paketin tablodaki sütununda yeşil tik sayısı ("Ücretli sürümde" sayılmaz).
//  - Yönetim paneli (center-pro.js) ve bayi mağazası (index.php → score) aynı kuralı kullanır.
//  - Çoklu işlem: paketler ayrı süreçlerde aynı anda kaydedilirken sayfa ayrı süreçlerde çizilir; her çizim kendi içinde tutarlıdır.
use VetNet\Cpanel\{Database,Installer,ClinicAccess,Commerce};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }

/** Sayfadaki halkaları ve tablodaki modül+özellik tiklerini sütun sütun çıkarır. */
function measure(string $html): array {
    preg_match_all('~class="pk-ring" style="--p:(\d+)"[^>]*><b>(\d+)/(\d+)</b>~',$html,$r,PREG_SET_ORDER);
    preg_match('~<table.*?</table>~s',$html,$t);
    $table=$t[0] ?? '';
    $count=null;$rows=0;$section='';
    foreach (preg_split('~<tr~',$table) as $tr) {
        if (str_contains($tr,'Temel modüller')) { $section='m'; continue; }
        if (str_contains($tr,'>Özellikler<')) { $section='f'; continue; }
        if (str_contains($tr,'Kullanım sınırları')) { $section=''; continue; }
        if ($section==='' || !str_contains($tr,'scope="row"')) continue;
        preg_match_all('~<td>(.*?)</td>~s',$tr,$cells);
        $count??=array_fill(0,count($cells[1]),0);
        foreach ($cells[1] as $i=>$c) if (str_contains($c,'pk-yes')) $count[$i]++;
        $rows++;
    }
    return ['rings'=>array_map(static fn($m)=>[(int)$m[2],(int)$m[3],(int)$m[1]],$r),'ticks'=>$count ?? [],'rows'=>$rows];
}
function assertPage(string $html,string $where): array {
    $m=measure($html);
    ok($m['rows']===count(Commerce::MODULE_ROWS)+count(ClinicAccess::FEATURES),"$where: tablo satırı beklenenden farklı ({$m['rows']})");
    ok(count($m['rings'])===count($m['ticks']) && $m['rings'],"$where: her pakete bir halka düşmeli");
    foreach ($m['rings'] as $i=>[$on,$total,$p]) {
        ok($total===$m['rows'],"$where: halka toplamı $total, tablo {$m['rows']} satır");
        ok($on===$m['ticks'][$i],"$where: $i. paket halkası $on, tabloda {$m['ticks'][$i]} tik");
        ok($p===(int)round($on/$total*100),"$where: halka yüzdesi yanlış");
    }
    return $m;
}

if (($argv[1] ?? '')==='--child') {
    $db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
    $c=new Commerce($db);
    if ($argv[2]==='render') { for ($i=0;$i<6;$i++) assertPage($c->marketPackages(),'süreç'); echo "ok\n"; exit(0); }
    // Aynı anda farklı paketleri kaydet: biri modül/özellik kapatır, diğeri açar.
    $id=$argv[3];$off=(int)$argv[4];
    for ($i=0;$i<5;$i++) {
        $mods=array_fill_keys(array_keys(ClinicAccess::MODULES),'write');
        foreach (array_slice(array_keys(Commerce::MODULE_ROWS),0,$off) as $k) $mods[$k]='none';
        $caps=array_fill_keys(array_keys(ClinicAccess::FEATURES),true);
        foreach (array_slice(array_keys(ClinicAccess::FEATURES),0,$off*2) as $k) $caps[$k]=false;
        $c->savePackage((object)['id'=>$id,'name'=>'Skor '.$id,'description'=>'Halka testi','published'=>true,'rank'=>90+$off,
            'monthly'=>100000,'yearly'=>1000000,'terms'=>(object)[],'modules'=>(object)$mods,'capabilities'=>(object)$caps]);
    }
    echo "ok\n"; exit(0);
}

$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Skor Test','05551000139','skor@example.test','Skor-test-secret-42');
$c=new Commerce($db);
foreach (['skor-a'=>2,'skor-b'=>0] as $id=>$off)
    $c->savePackage((object)['id'=>$id,'create'=>true,'name'=>'Skor '.$id,'description'=>'Halka testi','published'=>true,'rank'=>90,
        'monthly'=>100000,'yearly'=>1000000,'terms'=>(object)[],'modules'=>(object)array_fill_keys(array_keys(ClinicAccess::MODULES),'write')]);

// 1) Tek süreç: tablo ↔ halka ve featureScore ↔ tablo
$total=count(Commerce::MODULE_ROWS)+count(ClinicAccess::FEATURES);
$m=assertPage($c->marketPackages(),'ilk çizim');
$plans=array_values($c->publishedCatalog());
usort($plans,static fn($a,$b)=>[(int)($a['rank'] ?? 50),(int)($a['yearly'] ?? 0)]<=>[(int)($b['rank'] ?? 50),(int)($b['yearly'] ?? 0)]);
foreach ($plans as $i=>$pl) {
    $s=Commerce::featureScore($pl);
    ok($s===['on'=>$m['ticks'][$i],'total'=>$total],($pl['id'] ?? '?').': featureScore tabloyla aynı değil');
}
$free=array_values(array_filter($plans,static fn($p)=>($p['id'] ?? '')==='ucretsiz'))[0] ?? null;
if ($free) ok(Commerce::featureScore($free)['on']<=$total-count(array_filter(Commerce::PAID_ONLY,static fn($k)=>isset(ClinicAccess::FEATURES[$k]))),'Demo paketinde "Ücretli sürümde" özellikleri sayılmamalı');

// 2) Yönetim paneli (center-pro.js) aynı kuralı uygular: puan fonksiyonu Node'da çalıştırılıp PHP ile karşılaştırılır.
$src=(string)file_get_contents(dirname(__DIR__).'/public/center-pro.js');
ok((bool)preg_match('~ const score=pl=>(.*?);\n~',$src,$fn),'center-pro.js puan fonksiyonu bulunamadı');
ok(str_contains($src,"h('b','',on+'/'+scoreTotal)"),'Yönetim paneli halkası toplamı modül+özellik değil');
$case=[];
foreach ($c->catalog() as $pl) $case[]=['plan'=>$pl,'want'=>Commerce::featureScore($pl)['on']];
$case[]=['plan'=>['id'=>'eski','name'=>'Eski'],'want'=>Commerce::featureScore(['id'=>'eski'])['on']]; // modül/özellik kaydı olmayan paket
$js='const modKeys='.json_encode(array_keys(Commerce::MODULE_ROWS)).',capKeys='.json_encode(array_keys(ClinicAccess::FEATURES)).',paidOnly='.json_encode(Commerce::PAID_ONLY).';'
   .'const score=pl=>'.$fn[1].';const cases='.json_encode($case).';'
   .'const bad=cases.filter(x=>score(x.plan)!==x.want).map(x=>x.plan.id+":"+score(x.plan)+"≠"+x.want);console.log(bad.length?"FARK "+bad.join(","):"ok");';
$tmp=tempnam(sys_get_temp_dir(),'pkscore');file_put_contents($tmp,$js);
$out=trim((string)shell_exec('node '.escapeshellarg($tmp).' 2>&1'));unlink($tmp);
ok($out==='ok','Yönetim paneli halkası satış sitesinden farklı sayıyor: '.$out);

// 3) Bayi mağazası: index.php plans yanıtı score taşır, center-shop.js halkayı score'dan çizer.
$idx=(string)file_get_contents(dirname(__DIR__).'/public/index.php');
ok(str_contains($idx,"'score'=>VetNet\\Cpanel\\Commerce::featureScore(\$plan)"),'Mağaza paket listesi score göndermiyor');
ok(str_contains($idx,"'moduleFields'=>VetNet\\Cpanel\\Commerce::MODULE_ROWS"),'Yönetim paneli modül listesini almıyor');
$shop=(string)file_get_contents(dirname(__DIR__).'/public/center-shop.js');
ok(str_contains($shop,'scoreRing(row.score)') && str_contains($shop,'vzs-pk-ring'),'Mağaza kartında halka yok');

// 4) Çoklu işlem: 2 süreç aynı anda paket kaydeder, 4 süreç aynı anda sayfayı çizer.
$php=escapeshellarg(PHP_BINARY);$me=escapeshellarg(__FILE__);
$procs=[];
foreach ([['save','skor-a','3'],['save','skor-b','1'],['render'],['render'],['render'],['render']] as $a)
    $procs[]=proc_open($php.' '.$me.' --child '.implode(' ',array_map('escapeshellarg',$a)),[1=>['pipe','w'],2=>['pipe','w']],$pipes[]);
foreach ($procs as $i=>$p) {
    $o=stream_get_contents($pipes[$i][1]).stream_get_contents($pipes[$i][2]);
    ok(proc_close($p)===0 && trim($o)==='ok','Eşzamanlı süreç hata verdi: '.trim($o));
}
$m=assertPage($c->marketPackages(),'eşzamanlı kayıt sonrası');
$cat=$c->catalog();
ok(Commerce::featureScore($cat['skor-a'])['on']===$total-3-6,'skor-a: 3 modül + 6 özellik kapalı olmalı');
ok(Commerce::featureScore($cat['skor-b'])['on']===$total-1-2,'skor-b: 1 modül + 2 özellik kapalı olmalı');
echo "package-score: tamam\n";
