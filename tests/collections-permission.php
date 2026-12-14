<?php
declare(strict_types=1);
// Tahsilat izni: yönetim panelinde "Tahsilat" satırı yokken kaydedilen paketlere "Kapalı" yazılıyordu; bu yüzden bayi
// yöneticisi dahil hiç kimse satış bakiyesine sonradan tahsilat giremiyordu ("muhasebe yazma yetkisi gerekir").
// Kural: Tahsilat açıkça seçilmediyse Satış/Muhasebe izninden yüksek olanı kadardır; açıkça "Kapalı" seçildiyse korunur.
// Paketler birbirini etkilemez; eşzamanlı süreçler (paket kaydı + oturum izni okuma) aynı sonucu verir.
use VetNet\Cpanel\{Database,Installer,DealerLogin,IdentityApi,ClinicAccess,Commerce};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$mods=static fn(string $c)=>(object)array_merge(array_fill_keys(array_keys(ClinicAccess::MODULES),'write'),$c===''?[]:['collections'=>$c]);
$noCollections=static function() use($mods){ $m=$mods(''); unset($m->collections); return $m; };
$caps=(object)array_fill_keys(array_keys(ClinicAccess::FEATURES),true);
$pkg=static fn(string $id,bool $create,object $modules)=>(object)['id'=>$id,'create'=>$create,'name'=>$id,'description'=>'Tahsilat testi','published'=>false,
    'features'=>'A','monthly'=>100000,'yearly'=>null,'terms'=>(object)[],'capabilities'=>$caps,'modules'=>$modules];

if (($argv[1] ?? '')==='--child') {
    $db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
    $commerce=new Commerce($db);
    $actor=json_decode((string)file_get_contents($argv[3]),true);
    $out=[];
    for ($i=0;$i<15;$i++) {
        if ($argv[2]==='save') $commerce->savePackage($pkg('tahsilat-kapali',false,$i%2?$mods('none'):$noCollections()));
        $dealer=$commerce->packageActor($actor);
        $staff=$dealer; $staff['role']='staff'; $staff['modules']=json_encode(['sales'=>'write']);
        $out[]=ClinicAccess::modules($dealer)->collections.'/'.(ClinicAccess::allowed($staff,'collections',true)?'w':'-');
    }
    echo implode(',',array_unique($out)),"\n";
    exit(0);
}

$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Tahsilat Test','05551000263','tahsilat@example.test','Tahsilat-test-secret-42');
$now=time();
$login=(new DealerLogin($db,str_repeat('t',32)))->signIn('05551000263','Tahsilat-test-secret-42','192.0.2.163',$now);
$actor=(new IdentityApi($db))->actor([VetNet\Cpanel\SessionRepository::SESSION_COOKIE=>$login['token'],VetNet\Cpanel\SessionRepository::DEVICE_COOKIE=>$login['device']],$now);
$partner=$actor['partner_id'];
$commerce=new Commerce($db);
$staffOf=static fn(array $d,array $m)=>array_replace($d,['role'=>'staff','modules'=>json_encode($m)]);

// 1) Eski hatalı kayıt: paket ayarında collections "none", collectionsSet yok (Tahsilat satırı olmayan formla kaydedilmiş).
$legacy=['name'=>'Eski','description'=>'x','published'=>false,'features'=>[],'terms'=>[],'modules'=>array_merge(array_fill_keys(array_keys(ClinicAccess::MODULES),'write'),['collections'=>'none'])];
$db->prepare('INSERT INTO clinic_package_settings(plan_id,settings) VALUES (?,?)')->execute(['tahsilat-eski',json_encode($legacy)]);
$db->beginTransaction();
$commerce->assign((object)['partnerId'=>$partner,'plan'=>'tahsilat-eski','kind'=>'assigned','starts_on'=>'2020-01-01','ends_on'=>'2099-01-01']);
$db->commit();
$dealer=$commerce->packageActor($actor);
ok(ClinicAccess::modules($dealer)->collections==='write','Eski kayıtlı pakette bayi yöneticisi tahsilat giremiyor');
ok(ClinicAccess::allowed($dealer,'collections',true),'Bayi yöneticisine tahsilat yazma izni verilmedi');
ok(ClinicAccess::allowed($staffOf($dealer,['sales'=>'write']),'collections',true),'Satış yetkili personel sonradan tahsilat giremiyor');
ok(ClinicAccess::allowed($staffOf($dealer,['expenses'=>'write']),'collections',true),'Muhasebe yetkili personel tahsilat giremiyor');
ok(!ClinicAccess::allowed($staffOf($dealer,['sales'=>'write','collections'=>'none']),'collections',true),'Personele açıkça kapatılan Tahsilat açıldı');
ok(!ClinicAccess::allowed($staffOf($dealer,['sales'=>'read']),'collections',true) && ClinicAccess::allowed($staffOf($dealer,['sales'=>'read']),'collections'),'Yalnız görüntüleme yetkili personel tahsilat yazabiliyor');
ok(!ClinicAccess::allowed($staffOf($dealer,['patients'=>'write']),'collections'),'Satış/muhasebe izni olmayan personel tahsilatı görüyor');
ok($commerce->catalog()['tahsilat-eski']['modules']['collections']==='write','Yönetim panelinde eski paketin Tahsilat düzeyi yanlış görünüyor');

// 2) Yeni kayıt: form Tahsilat göndermezse türetilir; açıkça seçilen her düzey (Kapalı dahil) korunur.
$commerce->savePackage($pkg('tahsilat-acik',true,$noCollections()));
$s=json_decode((string)$db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='tahsilat-acik'")->fetchColumn(),true);
ok($s['modules']['collections']==='write' && $s['collectionsSet']===false,'Tahsilat gönderilmeyen paket kaydı Kapalı yazdı');
$commerce->savePackage($pkg('tahsilat-kapali',true,$mods('none')));
$s=json_decode((string)$db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='tahsilat-kapali'")->fetchColumn(),true);
ok($s['modules']['collections']==='none' && $s['collectionsSet']===true,'Açıkça kapatılan Tahsilat kaydedilmedi');
ok($commerce->catalog()['tahsilat-kapali']['modules']['collections']==='none','Açıkça kapatılan Tahsilat yönetimde açık görünüyor');
$commerce->savePackage($pkg('tahsilat-okuma',true,$mods('read')));
ok($commerce->catalog()['tahsilat-okuma']['modules']['collections']==='read','Tahsilat okuma düzeyi korunmadı');

// 3) Paket ataması değişince yalnız o paketin kuralı uygulanır (paketler/bayiler birbirini etkilemez).
$switch=static function(string $plan) use($db,$commerce,$partner): void {
    $db->exec('DELETE FROM clinic_subscription WHERE partner_id='.$db->quote($partner));
    $db->beginTransaction();
    $commerce->assign((object)['partnerId'=>$partner,'plan'=>$plan,'kind'=>'assigned','starts_on'=>'2020-01-01','ends_on'=>'2099-01-01']);
    $db->commit();
};
$switch('tahsilat-kapali');
$closed=$commerce->packageActor($actor);
ok(ClinicAccess::modules($closed)->collections==='none' && !ClinicAccess::allowed($staffOf($closed,['sales'=>'write']),'collections'),'Paketin kapattığı Tahsilat açık kaldı');
$switch('tahsilat-eski');
ok(ClinicAccess::modules($commerce->packageActor($actor))->collections==='write','Önceki paketin kuralı geri gelmedi');

// 4) Üye izinleri (yönetim paneli ve bayi ekranı): Tahsilat gönderilmezse Satış/Muhasebe düzeyinden türetilir.
$g=static fn(string $r,array $in)=>json_decode(IdentityApi::grants($r,(object)$in),true);
ok($g('staff',['sales'=>'write'])['collections']==='write','Satış yetkili personele Tahsilat Kapalı yazıldı');
ok($g('branch',['expenses'=>'read'])['collections']==='read','Muhasebe görüntüleme yetkilisine Tahsilat düzeyi yanlış');
ok($g('staff',['sales'=>'write','collections'=>'none'])['collections']==='none','Açıkça kapatılan personel Tahsilatı açıldı');
ok($g('staff',['patients'=>'write'])['collections']==='none' && $g('staff',['patients'=>'write'])['patients']==='write','Satışsız personele Tahsilat verildi');
ok(!isset($g('customer',['vaccines'=>'read'])['collections']),'Hasta sahibi izinlerine Tahsilat eklendi');
try { IdentityApi::grants('staff',(object)['collections'=>'admin']); throw new LogicException('Geçersiz Tahsilat izni kabul edildi'); } catch (RuntimeException) {}

// 5) Eşzamanlı süreçler: 3 süreç başka paketi (tahsilat-kapali) sürekli kaydederken 3 süreç bayinin iznini okur.
$file=tempnam(sys_get_temp_dir(),'col'); file_put_contents($file,json_encode($actor));
$procs=[]; $pipes=[];
foreach (['save','read','save','read','save','read'] as $i=>$mode) $procs[$i]=[$mode,proc_open([PHP_BINARY,__FILE__,'--child',$mode,$file],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,getenv())];
foreach ($procs as $i=>[$mode,$pr]) {
    $out=trim((string)stream_get_contents($pipes[$i][1])); $err=(string)stream_get_contents($pipes[$i][2]);
    ok(proc_close($pr)===0,"süreç $i hata: $err");
    ok($out==='write/w',"süreç $i ($mode) bayinin tahsilat iznini yanlış gördü: $out");
}
@unlink($file);
ok(in_array($commerce->catalog()['tahsilat-kapali']['modules']['collections'],['none','write'],true),'Eşzamanlı paket kaydı bozuk kaldı');

// 6) Arayüz: yönetim panelinde Tahsilat satırı var; klinik ekranı tahsilatı Tahsilat iznine bağlar.
$ops=file_get_contents(dirname(__DIR__).'/public/center-ops.js');
ok(str_contains($ops,"collections:'Tahsilat") && str_contains($ops,'collectionsLevel(grants)'),'Yönetim panelinde Tahsilat izni satırı yok');
ok(preg_match('~center-ops\.js\?v=(\d{8})-r(\d+)~',(string)file_get_contents(dirname(__DIR__).'/public/center-ops-merkez-20261123-r65.js'),$ver)===1 && [(int)$ver[1],(int)$ver[2]]>=[20261214,52],'Yönetim paneli dosya sürümü güncellenmedi');
$app=file_get_contents(dirname(__DIR__).'/public/app.js');
ok(substr_count($app,'ne(S,Fe("collections"),!0)')>=2,'Klinik tahsilat kontrolü değişti');
echo "Tahsilat izni testi geçti\n";
