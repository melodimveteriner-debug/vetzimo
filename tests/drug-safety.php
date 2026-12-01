<?php
declare(strict_types=1);
// İlaç güvenliği: tür, ırk (MDR1), yaş, gebelik, kronik hastalık, alerji, etkileşim; engelleyen uyarıda yazılı gerekçe zorunlu,
// gerekçe + yazan kişi kayda işlenir; anlık denetim ucu; eşzamanlı kayıtlarda gerekçesiz reçete hiçbir zaman geçmez.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,DrugSafety,Pregnancy};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$kinds=fn(array $w)=>array_column($w,'kind');
$lv=fn(array $w)=>array_column($w,'level');
$t='2026-12-01';
// --- Saf kurallar ---
$w=DrugSafety::check('Advantix 1 pipet',['species'=>'Kedi'],[],false,$t);
ok(in_array('block',$lv($w),true) && in_array('species',$kinds($w),true),'Permetrin kedide engellenmedi');
ok(DrugSafety::check('Advantix',['species'=>'Köpek'],[],false,$t)===[],'Permetrin köpekte gereksiz uyarı verdi');
ok(in_array('block',$lv(DrugSafety::check('Parol 500 mg',['species'=>'Kedi'],[],false,$t)),true),'Parasetamol kedide engellenmedi');
ok(in_array('block',$lv(DrugSafety::check('Klindamisin',['species'=>'Tavşan'],[],false,$t)),true),'Linkozamid tavşanda engellenmedi');
ok(in_array('breed',$kinds(DrugSafety::check('İvermektin',['species'=>'Köpek','breed'=>'Border Collie'],[],false,$t)),true),'MDR1 ırk uyarısı yok');
ok(!in_array('breed',$kinds(DrugSafety::check('İvermektin',['species'=>'Köpek','breed'=>'Golden'],[],false,$t)),true),'MDR1 uyarısı yanlış ırkta çıktı');
ok(in_array('age',$kinds(DrugSafety::check('Baytril',['species'=>'Köpek','birth'=>'2026-06-01'],[],false,$t)),true),'Genç köpekte florokinolon yaş uyarısı yok');
ok(!in_array('age',$kinds(DrugSafety::check('Baytril',['species'=>'Köpek','birth'=>'2020-06-01'],[],false,$t)),true),'Yetişkinde yaş uyarısı çıktı');
ok(in_array('pregnancy',$kinds(DrugSafety::check('Griseofulvin',['species'=>'Kedi'],[],true,$t)),true),'Gebelik uyarısı yok');
ok(in_array('chronic',$kinds(DrugSafety::check('Meloksikam',['species'=>'Kedi','chronic'=>'Kronik böbrek yetmezliği'],[],false,$t)),true),'Böbrek hastasında NSAİİ uyarısı yok');
$a=DrugSafety::check('Synulox',['species'=>'Köpek','allergies'=>'Penisilin, tavuk'],[],false,$t);
ok(in_array('allergy',$kinds($a),true) && in_array('block',$lv($a),true),'Penisilin alerjisinde amoksisilin engellenmedi');
ok(in_array('allergy',$kinds(DrugSafety::check('Sefaleksin',['species'=>'Köpek','allergies'=>'penisilin'],[],false,$t)),true),'Çapraz reaksiyon uyarısı yok');
ok(in_array('allergy',$kinds(DrugSafety::check('Rimadyl',['species'=>'Köpek','allergies'=>'Karprofen'],[],false,$t)),true),'Etken madde alerjisi yakalanmadı');
$i=DrugSafety::check('Prednizolon 5 mg',['species'=>'Köpek'],[['drug'=>'Meloksikam','date'=>'2026-11-28']],false,$t);
ok(in_array('interaction',$kinds($i),true) && in_array('block',$lv($i),true),'NSAİİ + steroid etkileşimi engellenmedi');
ok(in_array('interaction',$kinds(DrugSafety::check('Tramadol',['species'=>'Köpek'],[['drug'=>'Fluoksetin']],false,$t)),true),'Serotonin sendromu uyarısı yok');
ok(!in_array('interaction',$kinds(DrugSafety::check('Meloksikam',['species'=>'Köpek'],[['drug'=>'Meloksikam']],false,$t)),true),'Aynı ilacın tekrarı etkileşim sayıldı');
ok(DrugSafety::check('Fizyolojik serum',['species'=>'Kedi'],[],false,$t)===[],'Tanınmayan ilaçta uyarı çıktı');
ok(DrugSafety::fold('İVERMEKTİN')==='ivermektin','Türkçe harf katlama hatalı');
// --- Kayıt doğrulaması (sunucu) ---
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Ilac Test','05551000096','ilac@example.test','Ilac-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('f',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000096','Ilac-test-secret-42','192.0.2.90',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$day=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
$save(function($s) use($day){
  $s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Deneme Sahip','phone'=>'05551000097']];
  $s->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Minnoş','species'=>'Kedi','sex'=>'Dişi','owner'=>'c1','allergies'=>'Penisilin'],
                (object)['id'=>'p2','branch'=>'merkez','name'=>'Karabaş','species'=>'Köpek','sex'=>'Dişi','owner'=>'c1','breed'=>'Border Collie']];
  $s->prescriptions=[(object)['id'=>'old','branch'=>'merkez','patient'=>'p2','date'=>$day,'kind'=>'Ayaktan tedavi','drug'=>'Meloksikam','dose'=>'0,1 mg/kg','stockMode'=>'Hayır']];
});
$rx=fn(string $id,string $pid,string $drug,string $why='')=>(object)['id'=>$id,'branch'=>'merkez','patient'=>$pid,'date'=>$day,'kind'=>'Ayaktan tedavi','drug'=>$drug,'dose'=>'1 tablet','stockMode'=>'Hayır','safetyOverride'=>$why];
$msg=fails(fn()=>$save(fn($s)=>$s->prescriptions[]=$rx('r1','p1','Advantix')),'Kediye permetrin gerekçesiz kaydedildi',422);
ok(str_contains($msg,'gerekçe'),'Hata mesajı gerekçe istemiyor: '.$msg);
fails(fn()=>$save(fn($s)=>$s->prescriptions[]=$rx('r1','p1','Synulox','kısa')),'Kısa gerekçe kabul edildi',422);
fails(fn()=>$save(fn($s)=>$s->prescriptions[]=$rx('r2','p2','Prednizolon')),'Etkileşimli reçete gerekçesiz kaydedildi',422);
$save(fn($s)=>$s->prescriptions[]=$rx('r1','p1','Synulox','Kültür-antibiyogram sonucu tek duyarlı seçenek; sahip bilgilendirildi.'));
$r1=array_column($work->read($dealer,$now)['state']->prescriptions,null,'id')['r1'];
ok(str_contains($r1->safetyWarnings,'alerji') && $r1->safetyOverrideBy!=='','Uyarı/gerekçe sahibi kayda işlenmedi');
// Gerekçe değişmeden başka alan düzenlenirse yeniden sorulmaz; eski kayıtlar engellenmez
$save(function($s){ foreach($s->prescriptions as $p) if($p->id==='r1') $p->frequency='Günde 2'; });
$save(function($s){ foreach($s->prescriptions as $p) if($p->id==='old') $p->notes='Yemekle'; });
// Güvenli ilaç sorunsuz
$save(fn($s)=>$s->prescriptions[]=$rx('r3','p1','Maropitant'));
// Gebelik takibi sunucudan okunur
(new Pregnancy($db))->save($actor['partner_id'],'p2','Köpek',(object)['mating'=>(new DateTimeImmutable($day))->modify('-20 days')->format('Y-m-d')],'clinic','Test',$now);
$c=$work->drugCheck($dealer,$now,(object)['drug'=>'Griseofulvin','patient'=>(object)['id'=>'p2','species'=>'Köpek']]);
ok($c['pregnant'] && $c['needsReason'] && in_array('pregnancy',$kinds($c['warnings']),true),'Anlık denetim gebeliği görmedi');
fails(fn()=>$save(fn($s)=>$s->prescriptions[]=$rx('r4','p2','Griseofulvin')),'Gebe hastaya teratojen gerekçesiz kaydedildi',422);
// --- Eşzamanlı: 6 işlem; yarısı gerekçesiz → hiçbiri gerekçesiz kayıt bırakmamalı ---
$script=__DIR__.'/drug-safety-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DealerWorkspace,ClinicApi,SessionRepository};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new DealerWorkspace($db); $api=new ClinicApi($w); [$t,$d,$scope,$i]=array_slice($argv,1);
$c=[SessionRepository::SESSION_COOKIE=>$t,SessionRepository::DEVICE_COOKIE=>$d]; $now=time();
for($k=0;$k<8;$k++){ try{ $x=$w->read($c,$now); $s=$x["state"]; $s->prescriptions[]=(object)["id"=>"c$i","branch"=>"merkez","patient"=>"p1","date"=>date("Y-m-d"),"kind"=>"Ayaktan tedavi","drug"=>"Parol","dose"=>"1","stockMode"=>"Hayır","safetyOverride"=>$i%2?"Hekim kararı: kısa süreli, düşük doz ve izlem altında.":""];
 $api->save($c,$scope,$now,(object)["revision"=>$x["revision"],"state"=>$s]); echo "ok"; exit(0);} catch(Throwable $e){ if($e->getCode()===422){ echo "red"; exit(0);} usleep(random_int(20000,90000)); } } echo "busy";');
$l=$login->signIn('05551000096','Ilac-test-secret-42','192.0.2.91',$now);
$procs=[];
for($i=1;$i<=6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$l['token'],$l['device'],$scope,(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res=[]; foreach($procs as $i=>$p){ $res[$i]=stream_get_contents($out[$i]); proc_close($p); }
unlink($script);
$st=array_column($work->read($dealer,$now)['state']->prescriptions,null,'id');
for($i=1;$i<=6;$i++){
  if($i%2===0){ ok(!isset($st["c$i"]) && $res[$i]==='red','Gerekçesiz eşzamanlı reçete kaydedildi ('.$res[$i].')'); }
  else { ok($res[$i]==='busy' || (isset($st["c$i"]) && $st["c$i"]->safetyOverrideBy!==''),'Gerekçeli eşzamanlı reçete kayboldu ('.$res[$i].')'); }
}
echo "ilaç güvenliği: tamam\n";
