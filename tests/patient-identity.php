<?php
declare(strict_types=1);
// Hasta kimliği: mikroçip bayi içinde tekil (sunucu da denetler), mükerrer birleştirme ve geri alma (yan tablolar dahil),
// vefat → pasif + sahip portalında gizli + otomatik hatırlatma yok; eşzamanlı birleştirmede tek kayıt kazanır.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,ClinicConsent,AppointmentReminders,PatientIdentity};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Kimlik Test','05551000086','kimlik@example.test','Kimlik-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('e',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000086','Kimlik-test-secret-42','192.0.2.80',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$day=gmdate('Y-m-d',$now); $future=gmdate('Y-m-d',$now+5*86400);
$save(function($s) use($day,$future){
  $s->branches[]=(object)['id'=>'sube2','name'=>'Şube 2','city'=>'Eskişehir','status'=>'Aktif'];
  $s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Deneme Sahip','phone'=>'05551000087']];
  $s->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Pamuk','species'=>'Kedi','owner'=>'c1','chip'=>'900000000000001'],
                (object)['id'=>'p2','branch'=>'merkez','name'=>'Pamuk','species'=>'Kedi','owner'=>'c1','breed'=>'Tekir','allergies'=>'Penisilin']];
  $s->exams=[(object)['id'=>'e1','branch'=>'merkez','patient'=>'p2','date'=>$day,'title'=>'Muayene']];
  $s->appointments=[(object)['id'=>'a1','branch'=>'merkez','patient'=>'p1','client'=>'c1','date'=>$future,'time'=>'10:00','service'=>'Kontrol','status'=>'Planlandı']];
});
// 1) Aynı çip ikinci hastaya (başka şubede de olsa) girilemez
$msg=fails(fn()=>$save(function($s){ foreach($s->patients as $p) if($p->id==='p2') $p->chip='900 000 000 000 001'; }),'Aynı çip ikinci hastaya girildi',409);
ok(str_contains($msg,'Pamuk') && str_contains($msg,'birleştirin'),'Çip uyarısı açıklayıcı değil: '.$msg);
fails(fn()=>$save(function($s){ $s->patients[]=(object)['id'=>'p3','branch'=>'sube2','name'=>'Başka','species'=>'Köpek','owner'=>'','chip'=>'900000000000001']; }),'Başka şubede aynı çip girildi',409);
// 2) Onam (yan tablo) + muayene p2'de; p2 → p1 birleştir
$c=new ClinicConsent($db);
$f=$c->create($actor,(object)['patient'=>'p2','title'=>'Onam','body'=>'Metin'],$now);
$rev=$work->read($dealer,$now)['revision'];
fails(fn()=>$work->patientMerge($dealer,$scope,$now,(object)['action'=>'merge','keep'=>'p1','remove'=>'p2'],''),'Onaysız birleştirme yapıldı',422);
$m=$work->patientMerge($dealer,$scope,$now,(object)['action'=>'merge','keep'=>'p1','remove'=>'p2','confirm'=>true],'');
ok($m['revision']>$rev && $m['moved']>=2,'Birleştirme kayıt taşımadı');
$st=$work->read($dealer,$now)['state'];
$pt=array_column($st->patients,null,'id');
ok($pt['p2']->mergedInto==='p1' && $pt['p2']->status==='Pasif' && $pt['p1']->breed==='Tekir' && $pt['p1']->allergies==='Penisilin','Alanlar birleşmedi');
ok(array_column($st->exams,null,'id')['e1']->patient==='p1','Muayene taşınmadı');
ok($c->get($actor,$f['id'])['patient']==='p1','Onam (yan tablo) taşınmadı');
fails(fn()=>$save(function($s){ foreach($s->patients as $p) if($p->id==='p2') $p->name='Değişti'; }),'Birleştirilmiş kayıt değiştirildi',409);
$h=$work->patientMerge($dealer,$scope,$now,null,'p1');
ok(count($h['items'])===1 && $h['items'][0]['removeName']==='Pamuk','Geçmiş yok');
// 3) Geri al: kayıtlar ve alanlar eski hâline döner
$work->patientMerge($dealer,$scope,$now,(object)['action'=>'undo','id'=>$m['merge']],'');
$st=$work->read($dealer,$now)['state']; $pt=array_column($st->patients,null,'id');
ok(empty($pt['p2']->mergedInto) && ($pt['p1']->breed ?? '')==='' && ($pt['p1']->allergies ?? '')==='' && array_column($st->exams,null,'id')['e1']->patient==='p2','Geri alma eksik');
ok($c->get($actor,$f['id'])['patient']==='p2','Yan tablo geri alınmadı');
fails(fn()=>$work->patientMerge($dealer,$scope,$now,(object)['action'=>'undo','id'=>$m['merge']],''),'Aynı birleştirme iki kez geri alındı',409);
// 4) Eşzamanlı: 6 süreç aynı çifti birleştirmeye çalışır; yalnız biri başarılı olur
$code='require "'.__DIR__.'/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new VetNet\Cpanel\DealerWorkspace($db);
 try { $r=$w->patientMerge(unserialize(base64_decode($argv[1])),$argv[2],time(),(object)["action"=>"merge","keep"=>"p1","remove"=>"p2","confirm"=>true],""); echo "OK"; } catch (Throwable $e) { echo "NO"; }';
$procs=[]; for($i=0;$i<6;$i++) $procs[]=popen('VETNET_TEST_DSN='.escapeshellarg($dsn).' php -r '.escapeshellarg($code).' '.escapeshellarg(base64_encode(serialize($dealer))).' '.escapeshellarg($scope).' 2>&1','r');
$outs=array_map(function($h){ $o=stream_get_contents($h); pclose($h); return trim($o); },$procs);
ok(count(array_filter($outs,fn($o)=>$o==='OK'))===1 && count(array_filter($outs,fn($o)=>$o==='NO'))===5,'Eşzamanlı birleştirme: '.implode(',',$outs));
$open=$db->query("SELECT COUNT(*) FROM clinic_patient_merge WHERE undone_at IS NULL")->fetchColumn();
ok((int)$open===1,'Eşzamanlı birleştirme günlüğü tutarsız');
// 5) Vefat: pasif, sahip portalında görünmez, hatırlatma/doğum günü üretilmez
$save(function($s) use($day){ foreach($s->patients as $p) if($p->id==='p1'){ $p->deceased='Evet'; $p->status='Aktif'; $p->birth=substr($day,0,4)-3 .substr($day,4); } });
$st=$work->read($dealer,$now)['state']; $p1=array_column($st->patients,null,'id')['p1'];
ok($p1->status==='Pasif' && $p1->deathDate!=='','Vefat pasife almadı');
ok(PatientIdentity::inactive($p1) && PatientIdentity::hiddenFromOwner($p1),'Vefat durumu tanınmadı');
$jobs=AppointmentReminders::jobs($st,'Klinik',$now);
ok(!array_filter($jobs,fn($j)=>($j['patient'] ?? '')==='p1' || str_contains(json_encode($j,JSON_UNESCAPED_UNICODE),'Pamuk')),'Vefat eden hastaya hatırlatma üretildi');
$token=explode('/',$identity->invite($actor,$scope,(object)['phone'=>'05551000087','name'=>'Sahip','role'=>'customer','branchId'=>'merkez','customerId'=>'c1','method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)['vaccines'=>'read','appointments'=>'read','shares'=>'read']],$now)['link'])[2];
$identity->redeem((object)['token'=>$token,'password'=>'Owner-secret-77'],$now);
$owner=$identity->actor($cookies($login->signIn('05551000087','Owner-secret-77','192.0.2.81',$now)),$now);
$portal=$identity->portal($owner);
$names=array_column($portal['pets'] ?? $portal['patients'] ?? [],'id');
ok(!in_array('p1',$names,true),'Vefat eden hasta sahip portalında görünüyor');
echo "PASS Hasta kimliği: çip tekilliği, birleştirme/geri alma (yan tablolar), eşzamanlı birleştirme, vefat (pasif, portal, hatırlatma)\n";
