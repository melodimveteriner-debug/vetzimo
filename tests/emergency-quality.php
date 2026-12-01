<?php
declare(strict_types=1);
// Acil QR kartı: klinik ve sahip oluşturur/iptal eder, başka sahip erişemez, sayfa güncel kaydı gösterir, iptal/vefatta kapanır,
// 6 eşzamanlı oluşturma tek kart bırakır, 6 eşzamanlı görüntüleme sayacı kaybetmez.
// Kalite ağı: yalnız yönetici katılır, 0–100 dışı değer reddedilir, 5 klinikten azsa ağ değeri gizli, ayrılınca silinir.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,EmergencyCard,WorkspaceRepository};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Acil Test','05551000236','acil@example.test','Acil-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('d',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000236','Acil-test-secret-42','192.0.2.140',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$today=gmdate('Y-m-d',$now);
$save(function($s) use($today){
  $s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Acil Sahibi','phone'=>'05551000237'],(object)['id'=>'c2','branch'=>'merkez','name'=>'Başka Sahip','phone'=>'05551000238']];
  $s->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Boncuk','species'=>'Köpek','sex'=>'Dişi','owner'=>'c1','allergies'=>'Penisilin','chronic'=>'Epilepsi','warning'=>'Isırabilir <b>dikkat</b>'],
    (object)['id'=>'p2','branch'=>'merkez','name'=>'Başka','species'=>'Kedi','sex'=>'Erkek','owner'=>'c2']];
  $s->prescriptions=[(object)['id'=>'r1','branch'=>'merkez','patient'=>'p1','date'=>$today,'drug'=>'Fenobarbital','dose'=>'15 mg','frequency'=>'2x1']];
});
$origin='https://vetzimo.test';
ok($work->emergencyCard($dealer,$now,null,'p1',$origin)['active']===false,'Kart baştan aktif');
fails(fn()=>$work->emergencyCard($dealer,$now,(object)['action'=>'create'],'yok',$origin),'Olmayan hasta kabul edildi',404);
fails(fn()=>$work->emergencyCard($dealer,$now,(object)['action'=>'sil','patient'=>'p1'],'',$origin),'Geçersiz işlem kabul edildi',422);
$c=$work->emergencyCard($dealer,$now,(object)['action'=>'create','patient'=>'p1','showOwner'=>true],'',$origin);
ok($c['active'] && preg_match('~\Ahttps://vetzimo\.test/acil/[A-Za-z0-9_-]{24}\z~',$c['url'])===1,'Kart bağlantısı hatalı');
$token=substr($c['url'],strrpos($c['url'],'/')+1);
$repo=new WorkspaceRepository($db);
$html=EmergencyCard::page($db,$repo,$token,$now);
ok(str_contains($html,'Boncuk') && str_contains($html,'Penisilin') && str_contains($html,'Epilepsi') && str_contains($html,'Fenobarbital') && str_contains($html,'05551000237'),'Kart sayfası eksik bilgi gösteriyor');
ok(!str_contains($html,'<b>dikkat</b>') && str_contains($html,'&lt;b&gt;'),'Kart sayfası HTML kaçışı yapmıyor');
ok(str_contains(EmergencyCard::page($db,$repo,'kisa',$now),'bulunamadı') && str_contains(EmergencyCard::page($db,$repo,str_repeat('x',24),$now),'geçersiz'),'Geçersiz belirteç kontrolü hatalı');
// Sahip iletişimi gizli
$c=$work->emergencyCard($dealer,$now,(object)['action'=>'create','patient'=>'p1','showOwner'=>false],'',$origin);
$old=$token; $token=substr($c['url'],strrpos($c['url'],'/')+1);
ok($token!==$old && str_contains(EmergencyCard::page($db,$repo,$old,$now),'geçersiz'),'Yenilenen kartta eski bağlantı açık kaldı');
ok(!str_contains(EmergencyCard::page($db,$repo,$token,$now),'05551000237'),'Gizli sahip telefonu görünüyor');
// Sahip hesapları
$owner=function(string $phone,string $cid,string $pass) use($identity,$actor,$scope,$now,$login,$cookies){
  $t=explode('/',$identity->invite($actor,$scope,(object)['phone'=>$phone,'name'=>'Sahip','role'=>'customer','branchId'=>'merkez','customerId'=>$cid,'method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)['vaccines'=>'read','appointments'=>'read','shares'=>'read','lab'=>'read','exam'=>'read']],$now)['link'])[2];
  $identity->redeem((object)['token'=>$t,'password'=>$pass],$now);
  return $identity->actor($cookies($login->signIn($phone,$pass,'192.0.2.141',$now)),$now);
};
$o1=$owner('05551000237','c1','Acil-sahip-77'); $o2=$owner('05551000238','c2','Baska-sahip-77');
$ec=new EmergencyCard($db); $state=$repo->load('partner:'.$actor['partner_id'])['state'];
ok($ec->act($state,$o1,'p1',null,$now,$origin)['active']===true,'Sahip kendi kartını göremiyor');
fails(fn()=>$ec->act($state,$o2,'p1',null,$now,$origin),'Başka sahip karta erişti',403);
fails(fn()=>$ec->act($state,$o2,'p1',(object)['action'=>'revoke'],$now,$origin),'Başka sahip kartı iptal etti',403);
ok($ec->act($state,$o1,'p1',(object)['action'=>'revoke'],$now,$origin)['active']===false,'Sahip kartı iptal edemedi');
ok(str_contains(EmergencyCard::page($db,$repo,$token,$now),'geçersiz'),'İptal edilen kart açılıyor');
// 6 eşzamanlı oluşturma → tek kart
$script=__DIR__.'/emergency-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DealerWorkspace,SessionRepository,EmergencyCard,WorkspaceRepository};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root","");
if($argv[1]==="view"){ EmergencyCard::page($db,new WorkspaceRepository($db),$argv[2],time()); echo "ok"; exit; }
(new DealerWorkspace($db))->emergencyCard([SessionRepository::SESSION_COOKIE=>$argv[1],SessionRepository::DEVICE_COOKIE=>$argv[2]],time(),(object)["action"=>"create","patient"=>"p1"],"","https://vetzimo.test"); echo "ok";');
$par=function(array $argsList) use($script){ $procs=[]; $out=[]; foreach($argsList as $i=>$a){ $procs[$i]=proc_open(array_merge([PHP_BINARY,$script],$a),[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; $err[$i]=$pipes[2]; }
  $res=[]; foreach($procs as $i=>$p){ $res[]=stream_get_contents($out[$i]).stream_get_contents($err[$i]); proc_close($p); } return $res; };
$l=$login->signIn('05551000236','Acil-test-secret-42','192.0.2.142',$now);
$res=$par(array_fill(0,6,[$l['token'],$l['device']]));
ok(count(array_filter($res,fn($x)=>$x==='ok'))===6,'Eşzamanlı oluşturma hata verdi: '.implode('|',$res));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_emergency_card WHERE patient_id='p1'")->fetchColumn()===1,'Eşzamanlı oluşturmada birden çok kart kaldı');
$token=$db->query("SELECT token FROM clinic_emergency_card WHERE patient_id='p1'")->fetchColumn();
$res=$par(array_fill(0,6,['view',$token]));
unlink($script);
ok(count(array_filter($res,fn($x)=>$x==='ok'))===6 && (int)$db->query("SELECT views FROM clinic_emergency_card WHERE patient_id='p1'")->fetchColumn()===6,'Eşzamanlı görüntülemede sayaç kayboldu');
// Vefat → kart kapanır, yeni kart oluşturulamaz, sahip göremez
$save(function($s){ foreach($s->patients as $p) if($p->id==='p1'){ $p->deceased='Evet'; $p->deceasedAt=gmdate('Y-m-d'); } });
ok(str_contains(EmergencyCard::page($db,$repo,$token,$now),'kullanılamıyor'),'Vefat eden hastanın kartı açık');
fails(fn()=>$work->emergencyCard($dealer,$now,(object)['action'=>'create','patient'=>'p1'],'',$origin),'Vefat eden hastaya kart oluşturuldu',422);
$state=$repo->load('partner:'.$actor['partner_id'])['state'];
fails(fn()=>$ec->act($state,$o1,'p1',null,$now,$origin),'Sahip vefat eden hastanın kartını görüyor',404);

// Kalite ağı
$qn=$work->qualityNet($dealer,$now,null);
ok($qn['optedIn']===false && $qn['peers']===0 && !isset($qn['network']['diag']['median']),'Kalite ağı başlangıç durumu hatalı');
fails(fn()=>$work->qualityNet($dealer,$now,(object)['optIn'=>true,'metrics'=>(object)['diag'=>140]]),'100 üstü değer kabul edildi',422);
fails(fn()=>$work->qualityNet($dealer,$now,(object)['optIn'=>true,'metrics'=>(object)[]]),'Boş gösterge kabul edildi',422);
$qn=$work->qualityNet($dealer,$now,(object)['optIn'=>true,'metrics'=>(object)['diag'=>80,'noshow'=>5,'bilinmeyen'=>50]]);
ok($qn['optedIn'] && $qn['mine']===['diag'=>80.0,'noshow'=>5.0] && !isset($qn['network']['diag']['median']),'Katılım veya az katılımcı gizliliği hatalı');
$ins=$db->prepare('INSERT INTO clinic_quality_net(partner_id,metrics,updated_at) VALUES (?,?,?)');
foreach([60,70,90,100] as $i=>$v) $ins->execute([str_repeat((string)$i,32),json_encode(['diag'=>$v]),$now]);
$ins->execute([str_repeat('9',32),json_encode(['diag'=>10]),$now-200*86400]); // eski kayıt sayılmaz
$qn=$work->qualityNet($dealer,$now,null);
ok($qn['peers']===5 && $qn['network']['diag']['median']===80.0 && $qn['network']['diag']['p25']===70.0 && $qn['network']['diag']['p75']===90.0 && $qn['network']['diag']['n']===5,'Ağ çeyrekleri hatalı: '.json_encode($qn['network']['diag']));
ok(!isset($qn['network']['noshow']['median']) && $qn['network']['noshow']['n']===1,'Az katılımlı gösterge gizlenmedi');
// Personel katılımı değiştiremez
$t=explode('/',$identity->invite($actor,$scope,(object)['phone'=>'05551000239','name'=>'Hekim','role'=>'staff','branchId'=>'merkez','method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)['patients'=>'write','exam'=>'write']],$now)['link'])[2];
$identity->redeem((object)['token'=>$t,'password'=>'Hekim-secret-77'],$now);
$staff=$cookies($login->signIn('05551000239','Hekim-secret-77','192.0.2.143',$now));
ok($work->qualityNet($staff,$now,null)['optedIn']===true,'Personel kalite ağını göremiyor');
fails(fn()=>$work->qualityNet($staff,$now,(object)['optIn'=>false]),'Personel ağdan ayrılabildi',403);
$qn=$work->qualityNet($dealer,$now,(object)['optIn'=>false]);
ok($qn['optedIn']===false && $qn['peers']===4,'Ağdan ayrılınca veri silinmedi');
echo "acil kart + kalite ağı: tamam\n";
// Kart sayfası dili: İngilizce etiketler, kayıt içeriği değişmez
$save(function($s){ foreach($s->patients as $p) if($p->id==='p2'){ $p->allergies='Penisilin'; } });
$c=$work->emergencyCard($dealer,$now,(object)['action'=>'create','patient'=>'p2'],'',$origin);
$en=EmergencyCard::page($db,$repo,substr($c['url'],strrpos($c['url'],'/')+1),$now,'en');
ok(str_contains($en,'lang="en"') && str_contains($en,'Allergies') && str_contains($en,'Penisilin') && str_contains(EmergencyCard::page($db,$repo,substr($c['url'],strrpos($c['url'],'/')+1),$now,'fa'),'dir="rtl"'),'Kart sayfası çevirisi hatalı');
echo "kart dili: tamam\n";
