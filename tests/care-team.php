<?php
declare(strict_types=1);
// Bakım ekibi: ortak sahip portalda hastayı görür, süresi dolunca görmez, kaldırılınca görmez; aynı şube dışı kişi eklenemez.
// Sevk/ikinci görüş: vaka özeti, hesapsız sayfa, yanıt, geri alma (410), 6 eşzamanlı yanıtta hiçbiri kaybolmaz.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,CareTeam};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Ekip Test','05551000126','ekip@example.test','Ekip-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('c',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000126','Ekip-test-secret-42','192.0.2.120',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$day=gmdate('Y-m-d',$now);
$save(function($s) use($day){
  $s->branches[]=(object)['id'=>'sube2','name'=>'Şube 2','city'=>'İzmir','status'=>'Aktif'];
  $s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Asıl Sahip','phone'=>'05551000127'],(object)['id'=>'c2','branch'=>'merkez','name'=>'Bakıcı Kişi','phone'=>'05551000128'],
               (object)['id'=>'c3','branch'=>'sube2','name'=>'Başka Şube','phone'=>'05551000129']];
  $s->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Zeytin','species'=>'Kedi','sex'=>'Dişi','owner'=>'c1','allergies'=>'Penisilin','chronic'=>'KBY']];
  $s->exams=[(object)['id'=>'e1','branch'=>'merkez','patient'=>'p1','date'=>$day,'title'=>'Kontrol','findings'=>'Dehidrasyon %5','assessment'=>'KBY evre 2','plan'=>'Renal mama']];
  $s->followups=[(object)['id'=>'f1','branch'=>'merkez','patient'=>'p1','kind'=>'Aşı','title'=>'Karma aşı','date'=>gmdate('Y-m-d',time()+5*86400),'status'=>'Planlandı']];
});
// Bakıcı hesabı (c2) portalı
$token=explode('/',$identity->invite($actor,$scope,(object)['phone'=>'05551000128','name'=>'Bakıcı','role'=>'customer','branchId'=>'merkez','customerId'=>'c2','method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)['vaccines'=>'read','appointments'=>'read','shares'=>'read']],$now)['link'])[2];
$identity->redeem((object)['token'=>$token,'password'=>'Bakici-secret-77'],$now);
$c2=$identity->actor($cookies($login->signIn('05551000128','Bakici-secret-77','192.0.2.121',$now)),$now);
$pets=fn()=>array_column($identity->portal($c2)['pets'],null,'id');
ok(!isset($pets()['p1']),'Erişim verilmeden hasta görünüyor');
fails(fn()=>$work->care($dealer,$now,(object)['action'=>'access-add','patient'=>'p1','client'=>'c3','role'=>'Bakım veren'],'','https://x'),'Başka şubenin kişisi eklendi',422);
fails(fn()=>$work->care($dealer,$now,(object)['action'=>'access-add','patient'=>'p1','client'=>'c1','role'=>'Ortak sahip'],'','https://x'),'Asıl sahip ikinci kez eklendi',409);
fails(fn()=>$work->care($dealer,$now,(object)['action'=>'access-add','patient'=>'p1','client'=>'c2','role'=>'Bakım veren','until'=>'2000-01-01'],'','https://x'),'Geçmiş bitiş tarihi kabul edildi',422);
$work->care($dealer,$now,(object)['action'=>'access-add','patient'=>'p1','client'=>'c2','role'=>'Bakım veren','until'=>gmdate('Y-m-d',$now+3*86400),'portal'=>true,'note'=>'Tatil süresince'],'','https://x');
$pp=$pets(); ok(isset($pp['p1']) && ($pp['p1']['accessRole'] ?? '')==='Bakım veren','Bakım veren portalda hastayı görmüyor');
ok(count($identity->portal($c2)['vaccines'])===1,'Bakım veren aşıyı görmüyor');
$list=$work->care($dealer,$now,null,'p1','https://x'); ok(count($list['access'])===1 && $list['access'][0]['active'],'Erişim listesi hatalı');
// Süre dolunca görünmez
$db->prepare("UPDATE clinic_patient_access SET until=? WHERE client_id='c2'")->execute([gmdate('Y-m-d',$now-2*86400)]);
ok(!isset($pets()['p1']),'Süresi dolan erişim hâlâ görünüyor');
$work->care($dealer,$now,(object)['action'=>'access-add','patient'=>'p1','client'=>'c2','role'=>'Ortak sahip'],'','https://x');
ok(isset($pets()['p1']),'Süresiz erişim çalışmıyor');
$work->care($dealer,$now,(object)['action'=>'access-remove','patient'=>'p1','client'=>'c2'],'','https://x');
ok(!isset($pets()['p1']),'Kaldırılan erişim hâlâ görünüyor');
// Sevk / ikinci görüş
$sum=$work->care($dealer,$now,(object)['action'=>'summary','patient'=>'p1'],'','https://x')['summary'];
ok($sum['patient']['allergies']==='Penisilin' && $sum['exams'][0]['assessment']==='KBY evre 2','Vaka özeti eksik');
$share=$work->care($dealer,$now,(object)['action'=>'share-create','patient'=>'p1','kind'=>'İkinci görüş','recipient'=>'Dr. Nefroloji','note'=>'SDMA yorumu?','days'=>7,'parts'=>['exams','labs']],'','https://vet.example');
ok(str_starts_with($share['url'],'https://vet.example/vaka/'),'Bağlantı adresi hatalı');
$tok=substr($share['url'],strlen('https://vet.example/vaka/'));
$html=CareTeam::page($db,$tok,$now);
ok(str_contains($html,'Zeytin') && str_contains($html,'KBY evre 2') && str_contains($html,'Penisilin') && !str_contains($html,'Karma aşı'),'Vaka sayfası içerik/kapsam hatalı');
ok(str_contains(CareTeam::page($db,'yanlis-token-1234567890',$now),'Bağlantı geçersiz'),'Yanlış token sayfa açtı');
fails(fn()=>CareTeam::reply($db,$tok,['name'=>'','text'=>'kısa'],$now),'Boş yanıt kabul edildi',422);
// 6 eşzamanlı yanıt
$script=__DIR__.'/care-team-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,CareTeam}; $db=Database::connect(getenv("VETNET_TEST_DSN"),"root","");
for($k=0;$k<20;$k++){ try{ CareTeam::reply($db,$argv[1],["name"=>"Dr. ".$argv[2],"clinic"=>"Klinik","text"=>"Görüş numarası ".$argv[2]],time()); echo "ok"; exit(0);} catch(Throwable $e){ usleep(random_int(10000,60000)); } } echo "busy";');
$procs=[]; $out=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$tok,(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res=[]; foreach($procs as $i=>$p){ $res[]=stream_get_contents($out[$i]); proc_close($p); }
unlink($script);
$list=$work->care($dealer,$now,null,'p1','https://x');
ok(count($list['shares'][0]['replies'])===6 && $list['shares'][0]['unread']===6,'Eşzamanlı yanıtlar kayboldu: '.implode(',',$res));
ok($work->care($dealer,$now,null,'p1','https://x')['shares'][0]['unread']===0,'Okundu işaretlenmedi');
$work->care($dealer,$now,(object)['action'=>'share-revoke','patient'=>'p1','id'=>$share['id']],'','https://x');
ok(str_contains(CareTeam::page($db,$tok,$now),'Bağlantı geçersiz'),'Geri alınan paylaşım açılıyor');
fails(fn()=>CareTeam::reply($db,$tok,['name'=>'X','text'=>'Geç yanıt'],$now),'Geri alınan paylaşıma yanıt yazıldı',410);
echo "bakım ekibi ve sevk: tamam\n";
