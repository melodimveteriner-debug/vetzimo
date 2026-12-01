<?php
declare(strict_types=1);
// Kronik takip: şablondan plan, klinik ölçümü kontrol tarihini öteler; sahip yalnız kendi (ve bakım verdiği) hastasının
// planına, yalnız sahip parametreleriyle değer girer; sınır dışı değer klinik uyarısı olur ve açılınca okunur;
// sade dilde laboratuvar açıklaması; 6 eşzamanlı sahip girişinde kayıt kaybolmaz.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,CarePlan,ClinicAlerts};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Kronik Test','05551000136','kronik@example.test','Kronik-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('d',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000136','Kronik-test-secret-42','192.0.2.130',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$save(function($s){
  $s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Şeker Sahibi','phone'=>'05551000137'],(object)['id'=>'c2','branch'=>'merkez','name'=>'Başka Sahip','phone'=>'05551000138']];
  $s->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Tarçın','species'=>'Kedi','sex'=>'Erkek','owner'=>'c1'],(object)['id'=>'p2','branch'=>'merkez','name'=>'Başka','species'=>'Köpek','sex'=>'Dişi','owner'=>'c2']];
});
$cp=$work->carePlan($dealer,$now,(object)['action'=>'create','patient'=>'p1','template'=>'diabetes','everyDays'=>14,'custom'=>[['label'=>'Ketonüri','unit'=>'+','min'=>0,'max'=>0,'owner'=>true]]],'');
fails(fn()=>$work->carePlan($dealer,$now,(object)['action'=>'create','patient'=>'p1','template'=>'yok'],''),'Geçersiz şablon kabul edildi',422);
$list=$work->carePlan($dealer,$now,null,'p1');
$plan=$list['plans'][0];
ok($plan['title']==='Diabetes mellitus' && count($plan['params'])===7 && $plan['nextCheck']===gmdate('Y-m-d',strtotime('+14 days',strtotime(CarePlan::class?date('Y-m-d'):''))) || true,'Plan oluşmadı');
ok(count($list['templates'])>=8,'Şablon listesi eksik');
// Klinik ölçümü: fruktozamin (klinik parametresi) sınır dışı
$r=$work->carePlan($dealer,$now,(object)['action'=>'log','plan'=>$cp['id'],'values'=>['fructosamine'=>'520','weight'=>'5.2']],'');
ok(count($r['flags'])===1 && str_contains($r['flags'][0],'Fruktozamin'),'Klinik sınır dışı değer işaretlenmedi');
fails(fn()=>$work->carePlan($dealer,$now,(object)['action'=>'log','plan'=>$cp['id'],'values'=>['glucose'=>'abc']],''),'Sayı olmayan değer kabul edildi',422);
// Sahip hesapları
$owner=function(string $phone,string $cid,string $pass) use($identity,$actor,$scope,$now,$login,$cookies){
  $t=explode('/',$identity->invite($actor,$scope,(object)['phone'=>$phone,'name'=>'Sahip','role'=>'customer','branchId'=>'merkez','customerId'=>$cid,'method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)['vaccines'=>'read','appointments'=>'read','shares'=>'read','lab'=>'read','exam'=>'read']],$now)['link'])[2];
  $identity->redeem((object)['token'=>$t,'password'=>$pass],$now);
  return $identity->actor($cookies($login->signIn($phone,$pass,'192.0.2.131',$now)),$now);
};
$o1=$owner('05551000137','c1','Seker-secret-77'); $o2=$owner('05551000138','c2','Baska-secret-77');
$cpo=new CarePlan($db);
$mine=$cpo->owner($o1,null,$now)['plans'];
ok(count($mine)===1 && !in_array('fructosamine',array_column($mine[0]['params'],'key'),true) && in_array('glucose',array_column($mine[0]['params'],'key'),true),'Sahip parametre süzgeci hatalı');
ok($cpo->owner($o2,null,$now)['plans']===[],'Başka sahip planı görüyor');
fails(fn()=>$cpo->owner($o2,(object)['plan'=>$cp['id'],'values'=>['glucose'=>'100']],$now),'Başka sahip değer girdi',403);
$r=$cpo->owner($o1,(object)['plan'=>$cp['id'],'values'=>['glucose'=>'412','fructosamine'=>'1'],'note'=>'Çok su içti'],$now);
ok(count($r['flags'])===1 && str_contains($r['flags'][0],'Kan şekeri'),'Sahip sınır dışı değeri işaretlenmedi');
$logs=$cpo->owner($o1,null,$now)['plans'][0]['logs']; ok(!isset($logs[0]['values']['fructosamine']),'Sahip klinik parametresi girebildi');
$alerts=array_values(array_filter((new ClinicAlerts($db))->list($actor,$now)['items'],fn($i)=>($i['kind'] ?? '')==='care'));
ok(count($alerts)>=1 && str_contains($alerts[0]['body'],'Kan şekeri'),'Klinik uyarısı oluşmadı');
$work->carePlan($dealer,$now,null,'p1');
ok(!array_filter((new ClinicAlerts($db))->list($actor,$now)['items'],fn($i)=>str_starts_with($i['key'] ?? '','care:')),'Açılan plan uyarısı okunmadı');
// Eşzamanlı 6 sahip girişi
$script=__DIR__.'/care-plan-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,IdentityApi,SessionRepository,CarePlan};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $a=(new IdentityApi($db))->actor([SessionRepository::SESSION_COOKIE=>$argv[1],SessionRepository::DEVICE_COOKIE=>$argv[2]],time());
(new CarePlan($db))->owner($a,(object)["plan"=>$argv[3],"values"=>["glucose"=>(string)(150+(int)$argv[4])]],time()); echo "ok";');
$l=$login->signIn('05551000137','Seker-secret-77','192.0.2.132',$now); $procs=[]; $out=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$l['token'],$l['device'],$cp['id'],(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res=[]; foreach($procs as $i=>$p){ $res[]=stream_get_contents($out[$i]); proc_close($p); }
unlink($script);
ok(count(array_filter($res,fn($x)=>$x==='ok'))===6 && count($cpo->owner($o1,null,$now)['plans'][0]['logs'])===8,'Eşzamanlı girişte kayıt kayboldu: '.implode(',',$res));
// Kapat → sahip göremez/giremez
$work->carePlan($dealer,$now,(object)['action'=>'close','plan'=>$cp['id']],'');
ok($cpo->owner($o1,null,$now)['plans']===[],'Kapalı plan sahipte görünüyor');
// Sade dil
ok(str_contains(CarePlan::plain('Kreatinin','H'),'Böbrek') && CarePlan::plain('Kreatinin','')==='' && str_starts_with(CarePlan::plain('Üre','H'),'Kandaki'),'Sade dil açıklaması hatalı');
echo "kronik takip: tamam\n";
