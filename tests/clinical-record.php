<?php
declare(strict_types=1);
// İmzalı muayene: imzadan sonra kilitli alanlar değişmez, silinmez; düzeltme ekleri zincirli özetle eklenir;
// 6 eşzamanlı imza isteğinden yalnız biri kazanır; diş şeması ve SOAP alanları kaydedilir.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,ClinicalRecord};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Soap Test','05551000106','soap@example.test','Soap-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('a',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000106','Soap-test-secret-42','192.0.2.100',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$exam=fn()=>array_column($work->read($dealer,$now)['state']->exams,null,'id');
$day=gmdate('Y-m-d',$now);
$dental=json_encode(['104'=>'Kırık','108'=>'Diş taşı'],JSON_UNESCAPED_UNICODE);
$save(function($s) use($day,$dental){
  $s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Deneme Sahip','phone'=>'05551000107']];
  $s->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Duman','species'=>'Köpek','sex'=>'Erkek','owner'=>'c1']];
  $s->exams=[(object)['id'=>'e1','branch'=>'merkez','patient'=>'p1','date'=>$day,'title'=>'Diş kontrolü','findings'=>'Halitozis','assessment'=>'Periodontitis','bcs'=>'6/9 Kilolu','mcs'=>'Normal','pain'=>'3',
     'problems'=>"Halitozis\nDiş kırığı",'differentials'=>"Periodontitis\nOronazal fistül",'dental'=>$dental,'dentalNote'=>'Skaling önerildi','signedAt'=>'sahte','signHash'=>'sahte'],
     (object)['id'=>'e2','branch'=>'merkez','patient'=>'p1','date'=>$day,'title'=>'Boş muayene']];
});
$e=$exam()['e1'];
ok(empty($e->signedAt) && empty($e->signHash),'İstemciden gelen sahte imza kabul edildi');
ok($e->dental===$dental && $e->bcs==='6/9 Kilolu' && str_contains($e->differentials,'Oronazal'),'SOAP/diş alanları kaydedilmedi');
fails(fn()=>$work->examSign($dealer,$scope,$now,(object)['action'=>'sign','exam'=>'e1']),'Onaysız imza atıldı',422);
fails(fn()=>$work->examSign($dealer,$scope,$now,(object)['action'=>'sign','exam'=>'e2','confirm'=>true]),'Bulgusuz muayene imzalandı',422);
fails(fn()=>$work->examSign($dealer,$scope,$now,(object)['action'=>'addendum','exam'=>'e1','text'=>'Erken ek']),'İmzasız muayeneye ek eklendi',422);
// Eşzamanlı imza: 6 işlem
$script=__DIR__.'/clinical-record-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DealerWorkspace,SessionRepository};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new DealerWorkspace($db); [$t,$d,$scope]=array_slice($argv,1);
$c=[SessionRepository::SESSION_COOKIE=>$t,SessionRepository::DEVICE_COOKIE=>$d];
for($k=0;$k<10;$k++){ try{ $w->examSign($c,$scope,time(),(object)["action"=>"sign","exam"=>"e1","confirm"=>true]); echo "ok"; exit(0);} catch(Throwable $e){ if(str_contains($e->getMessage(),"zaten imzalı")){ echo "zaten"; exit(0);} usleep(random_int(20000,80000)); } } echo "busy";');
$l=$login->signIn('05551000106','Soap-test-secret-42','192.0.2.101',$now); $procs=[]; $out=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$l['token'],$l['device'],$scope],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res=[]; foreach($procs as $i=>$p){ $res[]=stream_get_contents($out[$i]); proc_close($p); }
unlink($script);
ok(count(array_filter($res,fn($r)=>$r==='ok'))===1,'Eşzamanlı imzada tek kazanan yok: '.implode(',',$res));
$e=$exam()['e1'];
ok($e->signedAt!=='' && $e->status==='Tamamlandı' && ClinicalRecord::verify($e),'İmza bütünlüğü doğrulanamadı');
// Kilit: bulgu, diş şeması, imza bilgisi değiştirilemez; silinemez
fails(fn()=>$save(function($s){ foreach($s->exams as $x) if($x->id==='e1') $x->assessment='Değişti'; }),'İmzalı muayene değiştirildi',409);
fails(fn()=>$save(function($s){ foreach($s->exams as $x) if($x->id==='e1') $x->dental='{}'; }),'İmzalı diş şeması değiştirildi',409);
$save(function($s){ foreach($s->exams as $x) if($x->id==='e1') { $x->signedBy='Başkası'; $x->addenda='[]'; } });
ok($exam()['e1']->signedBy===$e->signedBy,'İmzalayan bilgisi normal kayıtla değişti');
fails(fn()=>$save(function($s){ $s->exams=array_values(array_filter($s->exams,fn($x)=>$x->id!=='e1')); }),'İmzalı muayene silindi');
// Düzeltme ekleri zincirli
$work->examSign($dealer,$scope,$now,(object)['action'=>'addendum','exam'=>'e1','text'=>'Sağ alt 408 dişte de mobilite var.']);
$work->examSign($dealer,$scope,$now,(object)['action'=>'addendum','exam'=>'e1','text'=>'Sahip skaling için randevu aldı.']);
$e=$exam()['e1'];
ok(count(ClinicalRecord::addenda($e))===2 && ClinicalRecord::verify($e),'Düzeltme ekleri zinciri bozuk');
$tamper=ClinicalRecord::addenda($e); $tamper[0]->text='Oynandı'; $e->addenda=json_encode($tamper,JSON_UNESCAPED_UNICODE); ok(!ClinicalRecord::verify($e),'Değiştirilmiş ek doğrulamadan geçti');
fails(fn()=>$work->examSign($dealer,$scope,$now,(object)['action'=>'addendum','exam'=>'e1','text'=>'x']),'Çok kısa ek kabul edildi',422);
echo "imzalı muayene: tamam\n";
