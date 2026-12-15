<?php
declare(strict_types=1);
// Satışı yapan personel (prim/ödül bu alana göre hesaplanır): personel rolünde yeni satış her zaman giriş yapan kişinin
// adıyla kaydedilir (tarayıcı başka ad gönderse bile); kayıtlı satışta personel değiştiremez (403), diğer düzeltilebilir
// alanları (ödeme yöntemi vb.) yine düzeltebilir. Şube yöneticisi ve bayi yöneticisi (patron) değiştirebilir.
// 6 eşzamanlı süreç (4 personel sahte adla satış, 2 personel değiştirme denemesi) kayıtları bozmaz.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
$now=time(); $login=new DealerLogin($db,str_repeat('k',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$sale=static fn(string $id,string $who)=>(object)['id'=>$id,'branch'=>'merkez','client'=>'c1','date'=>'2026-12-15','amount'=>'100','paid'=>'100','detail'=>'Muayene','method'=>'Nakit','clinician'=>$who,
    'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>'100','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'stockAllocations'=>'[]'];
// Kayıt: revizyon çakışmasında (409) yeniden okuyup dener; dönen değer başarı ya da hata kodu.
$save=static function(array $c,callable $edit) use($work,$api,$identity,$now) {
    for ($try=0;$try<40;$try++) {
        $d=$work->read($c,$now); $st=$d['state']; $edit($st);
        try { $api->save($c,$identity->actor($c,$now)['membership_id'],$now,(object)['revision'=>$d['revision'],'state'=>$st]); return 'ok'; }
        catch (RuntimeException $e) { if ($e->getCode()!==409) return 'E'.$e->getCode(); usleep(mt_rand(5000,40000)); }
    }
    return 'E409';
};
$people=['05551000741'=>'Buse Test','05551000742'=>'Merve Test','05551000743'=>'Dilara Test','05551000744'=>'Can Test','05551000745'=>'Ece Test','05551000746'=>'Ali Test'];

if (($argv[1] ?? '')==='child') {
    [$phone,$mode,$k]=[$argv[2],$argv[3],(int)$argv[4]];
    $c=$cookies($login->signIn($phone,'Personel-secret-77','192.0.2.'.(60+$k),$now)); $out=[];
    for ($i=0;$i<5;$i++) {
        if ($mode==='sell') $out[]=$save($c,function($st) use($k,$i,$sale){ $st->sales[]=$sale("p$k-$i",'Patron Adı'); });
        else $out[]=$save($c,function($st){ foreach($st->sales as $s) if ($s->id==='s-base') $s->clinician='Merve Test'; });
    }
    echo json_encode($out); exit(0);
}

(new Installer($db,dirname(__DIR__)))->install('Satış Kilit Test','05551000740','kilit@example.test','Kilit-test-secret-42');
$dealer=$cookies($login->signIn('05551000740','Kilit-test-secret-42','192.0.2.50',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$mods=(object)['sales'=>'write','collections'=>'write','clients'=>'write','patients'=>'write'];
foreach ($people as $phone=>$name) $identity->invite($actor,$scope,(object)['phone'=>$phone,'name'=>$name,'role'=>'staff','branchId'=>'merkez','method'=>'staff-password','password'=>'Personel-secret-77','modules'=>$mods],$now);
$identity->invite($actor,$scope,(object)['phone'=>'05551000749','name'=>'Ahmet Yönetici','role'=>'branch','branchId'=>'merkez','method'=>'staff-password','password'=>'Personel-secret-77','modules'=>$mods],$now);
ok($save($dealer,function($st){ $st->clients[]=(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Kaya','phone'=>'05321112233']; })==='ok','Müşteri eklenemedi');
$find=function(string $id) use($work,$dealer,$now){ foreach($work->read($dealer,$now)['state']->sales as $s) if ($s->id===$id) return $s; return null; };

// 1) Personel yeni satışta başka ad gönderse de satış kendi adıyla kaydedilir
$buse=$cookies($login->signIn('05551000741','Personel-secret-77','192.0.2.51',$now));
ok($save($buse,function($st) use($sale){ $st->sales[]=$sale('s-base','Merve Test'); })==='ok','Personel satış yapamadı');
ok(($find('s-base')->clinician ?? '')==='Buse Test','Personelin satışı başka adla kaydedildi: '.($find('s-base')->clinician ?? '?'));
ok($save($buse,function($st) use($sale){ $st->sales[]=$sale('s-empty',''); })==='ok' && ($find('s-empty')->clinician ?? '')==='Buse Test','Boş personelli satış giriş yapan adıyla açılmadı');
// 2) Kayıtlı satışta personel değiştiremez; ödeme yöntemi gibi diğer düzeltmeleri yapabilir
ok($save($buse,function($st){ foreach($st->sales as $s) if ($s->id==='s-base') $s->clinician='Merve Test'; })==='E403','Personel satışı yapan kişiyi değiştirebildi');
ok($save($buse,function($st){ foreach($st->sales as $s) if ($s->id==='s-base') $s->clinician=''; })==='E403','Personel satışı yapan kişiyi boşaltabildi');
ok($save($buse,function($st){ foreach($st->sales as $s) if ($s->id==='s-base') $s->method='Kredi Kartı'; })==='ok','Personel ödeme yöntemini düzeltemedi');
ok(($find('s-base')->clinician ?? '')==='Buse Test' && ($find('s-base')->method ?? '')==='Kredi Kartı','Düzeltme sonrası satış yanlış');
// 3) Şube yöneticisi ve bayi yöneticisi değiştirebilir; yönetici yeni satışı başka personel adına da açabilir
$ahmet=$cookies($login->signIn('05551000749','Personel-secret-77','192.0.2.52',$now));
$rA=$save($ahmet,function($st){ foreach($st->sales as $s) if ($s->id==='s-base') $s->clinician='Merve Test'; });
ok($rA==='ok' && ($find('s-base')->clinician ?? '')==='Merve Test','Şube yöneticisi satışı yapan kişiyi değiştiremedi: '.$rA);
ok($save($dealer,function($st){ foreach($st->sales as $s) if ($s->id==='s-base') $s->clinician='Buse Test'; })==='ok' && ($find('s-base')->clinician ?? '')==='Buse Test','Bayi yöneticisi satışı yapan kişiyi değiştiremedi');
ok($save($dealer,function($st) use($sale){ $st->sales[]=$sale('s-boss','Dilara Test'); })==='ok' && ($find('s-boss')->clinician ?? '')==='Dilara Test','Bayi yöneticisi başka personel adına satış açamadı');

// 4) 6 eşzamanlı süreç: 4 personel sahte adla satış yapar, 2 personel kayıtlı satışın personelini değiştirmeye çalışır
$jobs=[['05551000742','sell'],['05551000743','sell'],['05551000744','sell'],['05551000745','sell'],['05551000746','change'],['05551000741','change']];
$procs=[];$pp=[];
foreach ($jobs as $k=>[$phone,$mode]) $procs[$k]=proc_open([PHP_BINARY,__FILE__,'child',$phone,$mode,(string)$k],[1=>['pipe','w'],2=>['pipe','w']],$pp[$k],null,['VETNET_TEST_DSN'=>$dsn]+getenv());
foreach ($procs as $k=>$p) {
    $o=(string)stream_get_contents($pp[$k][1]); $e=(string)stream_get_contents($pp[$k][2]); proc_close($p);
    $r=json_decode($o,true); ok(is_array($r),"süreç $k: $o $e");
    $want=$jobs[$k][1]==='sell'?'ok':'E403';
    ok(count(array_filter($r,fn($x)=>$x!==$want))===0,"süreç $k ({$jobs[$k][1]}) beklenmeyen sonuç: $o");
}
$all=$work->read($dealer,$now)['state']->sales;
foreach ([0,1,2,3] as $k) {
    $mine=array_values(array_filter($all,fn($s)=>str_starts_with($s->id,"p$k-")));
    ok(count($mine)===5,"süreç $k satışları eksik/çift: ".count($mine));
    foreach ($mine as $s) ok($s->clinician===$people[$jobs[$k][0]],"süreç $k satışı yanlış adla: ".$s->clinician);
}
ok(($find('s-base')->clinician ?? '')==='Buse Test','Eşzamanlı değiştirme denemesi satışı değiştirdi');

// 5) Arayüz: personelde alan kilitli, yöneticide liste açık; sürüm ve 13 dil
$app=file_get_contents(dirname(__DIR__).'/public/app.js');
ok(str_contains($app,'y.key==="clinician"&&e==="sales"&&S.role==="staff"') && str_contains($app,'function vzSaleStaffLock()') && str_contains($app,'e==="sales"&&S.role==="staff"&&vzSaleStaffLock()'),'Satış formunda personel kilidi yok');
ok(str_contains($app,'values:[...new Set([c.clinician,Pa(),...vzSurgStaff("")].filter(Boolean))]'),'Yönetici personel listesi değişti');
$html=file_get_contents(dirname(__DIR__).'/public/index.html');
ok(preg_match('~clinic-experience\.css\?v=20261215-r(\d+)~',$html,$m)===1 && (int)$m[1]>=129 && str_contains(file_get_contents(dirname(__DIR__).'/public/clinic-experience.css'),'select.vz-locked'),'Kilit stili veya sürümü eksik');
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lang) {
    $t=json_decode((string)file_get_contents(dirname(__DIR__)."/public/ui-copy/$lang.json"),true);
    foreach (['Kilitli · yalnız yönetici değiştirir','Satışı yapan personeli yalnız şube yöneticisi veya bayi yöneticisi değiştirebilir.'] as $key) ok(!empty($t[$key] ?? null) || !empty($t['strings'][$key] ?? null),"$lang çevirisi eksik: $key");
}
echo "sale-staff-lock: tamam (personel kendi adıyla satar, değiştiremez; yönetici ve patron değiştirir; 6 süreç eşzamanlı; 13 dil)\n";
