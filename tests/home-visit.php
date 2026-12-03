<?php
declare(strict_types=1);
// Evde Hizmet başvurusu: hasta sahibi kendi hayvanı için başvurabilir, başkasının hayvanı için başvuramaz;
// ziyaretçi başvurusu çalışır. Başvuru doğrulaması tüm kliniği yüklemeden yapılır (HomeVisit::accessState).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,HomeVisit};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
function rejected(string $text,callable $callback): void { try{$callback();}catch(RuntimeException $e){ if(str_contains($e->getMessage(),$text)) return; throw $e; } throw new RuntimeException('Reddedilmesi gerekirdi: '.$text); }
if (($argv[1] ?? '')==='child') {
    $db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
    $v=new HomeVisit($db,['rateSecret'=>str_repeat('r',32),'encryptionKey'=>base64_encode(str_repeat('k',32)),'origin'=>'https://example.test']);
    try { if (($argv[5] ?? '')==='settings') $v->saveSettings(json_decode($argv[3],true),json_decode($argv[4],true));
        elseif (($argv[5] ?? '')==='confirm') $v->change(['id'=>$argv[2],'partner_id'=>json_decode($argv[3],true)['partner_id']],json_decode($argv[3],true),json_decode($argv[4],true),false);
        else $v->staffRequest($argv[2],json_decode($argv[3],true),json_decode($argv[4],true)); echo 'S'; } catch (RuntimeException $e) { echo 'E'.$e->getCode(); }
    exit(0);
}
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
$root=dirname(__DIR__);
(new Installer($db,$root))->install('Visit Test','05551000036','visit@example.test','Visit-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('v',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l): array=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000036','Visit-test-secret-42','192.0.2.40',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id']; $partner=$actor['partner_id'];
$data=$work->read($dealer,$now); $state=$data['state'];
$state->clients=[(object)['id'=>'own1','branch'=>'merkez','name'=>'Sahip Bir','phone'=>'05551000037'],(object)['id'=>'own2','branch'=>'merkez','name'=>'Sahip İki','phone'=>'05551000038']];
$state->patients=[(object)['id'=>'pet1','branch'=>'merkez','name'=>'Pamuk','species'=>'Kedi','owner'=>'own1'],(object)['id'=>'pet2','branch'=>'merkez','name'=>'Duman','species'=>'Köpek','owner'=>'own2']];
$api->save($dealer,$scope,$now,(object)['revision'=>$data['revision'],'state'=>$state]);
$token=explode('/',$identity->invite($actor,$scope,(object)['phone'=>'05551000037','name'=>'Sahip Bir','role'=>'customer','branchId'=>'merkez','customerId'=>'own1','method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)['vaccines'=>'read','appointments'=>'read','shares'=>'none']],$now)['link'])[2];
$identity->redeem((object)['token'=>$token,'password'=>'Owner-secret-42'],$now);
$owner=$identity->actor($cookies($login->signIn('05551000037','Owner-secret-42','192.0.2.41',$now)),$now);
$db->prepare('UPDATE identity_account SET phone_verified_at=? WHERE id=?')->execute([$now,$owner['account_id']]);
$db->prepare('INSERT INTO clinic_visit_settings(partner_id,settings) VALUES (?,?)')->execute([$partner,json_encode(['enabled'=>true,'public'=>true,'privacy'=>'Aydınlatma metni','regions'=>[]],JSON_UNESCAPED_UNICODE)]);
$db->exec("INSERT INTO clinic_visit_package(plan_id,enabled) VALUES ('_default',1) ON DUPLICATE KEY UPDATE enabled=1");
$visits=new HomeVisit($db,['rateSecret'=>str_repeat('r',32),'encryptionKey'=>base64_encode(str_repeat('k',32)),'origin'=>'https://example.test']);
$location=new ReflectionMethod(HomeVisit::class,'location');
$province=$location->invoke(null,'provinces')[0][0];
$district=$location->invoke(null,'districts',$province)[0][0];
$neighborhood=$location->invoke(null,'neighborhoods',$district)[0][0];
$service=array_key_first($visits->settings($partner)['services']);
$day=(new DateTimeImmutable('+3 days'))->format('Y-m-d');
$post=static fn(array $extra)=>$extra+['consent'=>'yes','address_confirm'=>'yes','province'=>(string)$province,'district'=>(string)$district,'neighborhood'=>(string)$neighborhood,
    'street'=>'Çınar Sokak','building'=>'5','floor'=>'2','unit'=>'4','landmark'=>'Parkın yanı','address'=>'Çınar Sokak No 5','title'=>'Ev',
    'date'=>$day,'from'=>'10:00','to'=>'11:00','services'=>[$service],'notes'=>'Aşı için evde ziyaret','email'=>'sahip@example.test'];
$mine=$visits->request($partner,$owner,$post(['patient'=>'pet1']));
$row=$db->query("SELECT customer_id,patient_id,status FROM clinic_visit_request WHERE id='$mine'")->fetch();
ok($row['customer_id']==='own1' && $row['patient_id']==='pet1' && $row['status']==='new','Hasta sahibinin kendi hayvanı için başvurusu kaydedilmedi');
rejected('Hasta bu hesaba veya şubeye bağlı değil.',fn()=>$visits->request($partner,$owner,$post(['patient'=>'pet2','date'=>(new DateTimeImmutable('+4 days'))->format('Y-m-d')])));
rejected('Hasta bu hesaba veya şubeye bağlı değil.',fn()=>$visits->request($partner,$owner,$post(['patient'=>'yok','date'=>(new DateTimeImmutable('+5 days'))->format('Y-m-d')])));
$guest=$visits->request($partner,null,$post(['name'=>'Ziyaretçi','phone'=>'05551000039','animal'=>'Tekir','species'=>'Kedi','date'=>(new DateTimeImmutable('+6 days'))->format('Y-m-d')]));
ok((bool)$db->query("SELECT 1 FROM clinic_visit_request WHERE id='$guest' AND customer_id=''")->fetchColumn(),'Ziyaretçi başvurusu kaydedilmedi');
$state=$visits->accessState($partner,$owner,['pet1']);
ok(count($state->clients)===1 && count($state->patients)===1 && $state->branches,'Hafif durum yalnız gereken satırları içermeli');
// Telefonla gelen talep (klinik elle girer): kayıtlı hasta sahibi telefonla bulunur, dış hasta ad/telefonla; onaysız,
// bulunamayan, yetkisiz reddedilir; 5 eşzamanlı aynı kayıttan yalnız biri yazılır.
$staffPost=static fn(array $extra,string $d)=>$extra+$post([])+['phone_consent'=>'yes','date'=>$d];
$reg=$visits->staffRequest($partner,$actor,$staffPost(['mode'=>'registered','owner_phone'=>'0555 100 00 38'],(new DateTimeImmutable('+7 days'))->format('Y-m-d')));
$row=$db->query("SELECT customer_id,patient_id,status FROM clinic_visit_request WHERE id='$reg'")->fetch();
ok($row['customer_id']==='own2' && $row['patient_id']==='pet2' && $row['status']==='new','Telefonla bulunan kayıtlı hasta yanlış: '.json_encode($row));
ok(($visits->decode($db->query("SELECT snapshot FROM clinic_visit_request WHERE id='$reg'")->fetchColumn())['animal'] ?? '')==='Duman','Hayvan adı başvuruya yazılmadı');
rejected('bulunamadı',fn()=>$visits->staffRequest($partner,$actor,$staffPost(['mode'=>'registered','owner_phone'=>'05559998877'],(new DateTimeImmutable('+8 days'))->format('Y-m-d'))));
rejected('bu adla aktif hayvan',fn()=>$visits->staffRequest($partner,$actor,$staffPost(['mode'=>'registered','owner_phone'=>'05551000038','owner_animal'=>'Yok'],(new DateTimeImmutable('+8 days'))->format('Y-m-d'))));
rejected('telefonda bilgilendirildiğini',fn()=>$visits->staffRequest($partner,$actor,['phone_consent'=>'']+$staffPost(['mode'=>'external','name'=>'Dış Kişi','phone'=>'05551000090','animal'=>'Boncuk','species'=>'Köpek'],(new DateTimeImmutable('+8 days'))->format('Y-m-d'))));
$ext=$visits->staffRequest($partner,$actor,$staffPost(['mode'=>'external','name'=>'Dış Kişi','phone'=>'05551000090','animal'=>'Boncuk','species'=>'Köpek','latitude'=>'41.0151','longitude'=>'28.9795','pin_confirm'=>'yes'],(new DateTimeImmutable('+8 days'))->format('Y-m-d')));
$snap=$visits->decode($db->query("SELECT snapshot FROM clinic_visit_request WHERE id='$ext' AND customer_id=''")->fetchColumn());
ok(($snap['external'] ?? false)===true && ($snap['location']['latitude'] ?? 0)==41.0151,'Dış hasta / harita noktası kaydedilmedi');
$staff=$actor;$staff['role']='staff';$staff['branch_id']='merkez';$staff['modules']=json_encode(['appointments'=>'read']);
rejected('yetkiniz yok',fn()=>$visits->staffRequest($partner,$staff,$staffPost(['mode'=>'external','name'=>'X Y','phone'=>'05551000091','animal'=>'A','species'=>'Kedi'],(new DateTimeImmutable('+9 days'))->format('Y-m-d'))));
$same=$staffPost(['mode'=>'external','name'=>'Eş Zaman','phone'=>'05551000092','animal'=>'Minnoş','species'=>'Kedi'],(new DateTimeImmutable('+10 days'))->format('Y-m-d'));
$procs=[];$pp=[];for($k=0;$k<5;$k++)$procs[]=proc_open([PHP_BINARY,__FILE__,'child',$partner,json_encode($actor),json_encode($same)],[1=>['pipe','w'],2=>['pipe','w']],$pp[$k],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN')]);
$outs=[];foreach($procs as $k=>$pr){$outs[]=stream_get_contents($pp[$k][1]);$err=stream_get_contents($pp[$k][2]);proc_close($pr);ok($err==='','Alt süreç: '.$err);}
ok(count(array_filter($outs,fn($o)=>$o==='S'))===1,'Eşzamanlı aynı talep birden fazla kaydedildi: '.implode(',',$outs));
// "Görüşüldü, onaylandı": teklif beklemeden planlamaya; onaysız/yetkisiz reddedilir; 4 eşzamanlı onaydan yalnız biri işler.
$rev=fn($id)=>(int)$db->query("SELECT revision FROM clinic_visit_request WHERE id='$id'")->fetchColumn();
rejected('görüşüldüğünü',fn()=>$visits->change(['id'=>$reg,'partner_id'=>$partner],$actor,['action'=>'confirm','revision'=>$rev($reg),'amount'=>'750','method'=>'clinic'],false));
$cpost=['action'=>'confirm','revision'=>$rev($reg),'amount'=>'750,50','method'=>array_key_first(array_flip($visits->settings($partner)['methods'] ?: ['clinic'])) ?? 'clinic','phone_consent'=>'yes'];
$cpost['method']=($visits->settings($partner)['methods'] ?: ['clinic'])[0];
rejected('yetkiniz yok',fn()=>$visits->change(['id'=>$reg,'partner_id'=>$partner],$staff,$cpost,false));
$procs=[];$pp=[];for($k=0;$k<4;$k++)$procs[]=proc_open([PHP_BINARY,__FILE__,'child',$reg,json_encode($actor),json_encode($cpost),'confirm'],[1=>['pipe','w'],2=>['pipe','w']],$pp[$k],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN')]);
$outs=[];foreach($procs as $k=>$pr){$outs[]=stream_get_contents($pp[$k][1]);$err=stream_get_contents($pp[$k][2]);proc_close($pr);ok($err==='','Alt süreç: '.$err);}
ok(count(array_filter($outs,fn($o)=>$o==='S'))===1,'Eşzamanlı onay birden fazla işlendi: '.implode(',',$outs));
$st=$db->query("SELECT r.status,p.total,p.method FROM clinic_visit_request r JOIN clinic_visit_payment p ON p.visit_id=r.id WHERE r.id='$reg'")->fetch();
ok(in_array($st['status'],['planning','payment'],true) && (int)$st['total']===75050,'Onay sonrası durum/tutar yanlış: '.json_encode($st));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_visit_quote WHERE visit_id='$reg'")->fetchColumn()===1,'Onayda tek teklif kaydı oluşmalı');
// Uzun başvuru aydınlatma metni (KVKK gibi): ~24.000 Türkçe karakter kaydedilir; 4 eşzamanlı kayıt bozmadan biter.
$long=str_repeat("Kişisel verileriniz 6698 sayılı KVKK kapsamında işlenir; ğüşıöç İĞÜŞÖÇ.\n",320);
ok(strlen($long)>20000 && mb_strlen($long)<30000,'Test metni uzunluğu');
$spost=['action'=>'settings','enabled'=>'yes','public'=>'yes','privacy'=>$long,'outside'=>'','travel'=>'','methods'=>['clinic'],'vehicles'=>'','staff'=>[],'regions'=>''];
$procs=[];$pp=[];for($k=0;$k<4;$k++)$procs[]=proc_open([PHP_BINARY,__FILE__,'child','-',json_encode($actor),json_encode($spost,JSON_UNESCAPED_UNICODE),'settings'],[1=>['pipe','w'],2=>['pipe','w']],$pp[$k],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN')]);
$outs=[];foreach($procs as $k=>$pr){$outs[]=stream_get_contents($pp[$k][1]);$err=stream_get_contents($pp[$k][2]);proc_close($pr);ok($err==='','Alt süreç: '.$err);}
ok($outs===['S','S','S','S'],'Uzun aydınlatma metni kaydedilemedi: '.implode(',',$outs));
ok($visits->settings($partner)['privacy']===trim($long),'Uzun aydınlatma metni eksik kaydedildi');
rejected('çok uzun',fn()=>$visits->saveSettings($actor,['privacy'=>str_repeat('ş',30001)]+$spost));
echo "PASS Uzun başvuru aydınlatma metni: 24 bin karakter, eşzamanlı kayıt, üst sınır\n";
echo "PASS Görüşüldü, onaylandı: planlamaya geçiş, tutar, yetki, eşzamanlı tek onay\n";
echo "PASS Telefonla gelen evde hizmet talebi: kayıtlı/dış hasta, harita noktası, yetki, eşzamanlı tekil kayıt\n";
echo "PASS Evde Hizmet başvurusu: hasta sahibinin kendi hayvanı, başka sahibin hayvanı reddi, ziyaretçi başvurusu, hafif doğrulama durumu\n";
