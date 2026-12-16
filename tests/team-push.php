<?php
declare(strict_types=1);
// Personel bildirimleri: cihaz üyelik kümesi (çalışma alanı değişse de personel bildirimi gelir), boş üyelikle kayıt eski
// üyeliği silmez, müşteri bildirimi personel cihazına gitmez, iPhone ortam yedeği (BadDeviceToken → diğer ortam), Ekip bildirim
// durumu (kapsam: bayi tümü, şube kendi şubesi, personel yok), deneme bildirimi (yetki, 30 sn sınırı) ve eşzamanlı deneme/kayıt.
use VetNet\Cpanel\{Database,Installer,AppHub,AppPush};
require __DIR__.'/bootstrap.php';
foreach (['AppPush','AppHub','Commerce','ClinicAccess'] as $c) require_once dirname(__DIR__).'/src/'.$c.'.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function code(callable $f): int { try { $f(); return 0; } catch (RuntimeException $e) { return (int)$e->getCode(); } }
$dsn=getenv('VETNET_TEST_DSN');
$config=['encryptionKey'=>base64_encode(str_repeat('k',32))];
$apnsMock=function(array &$calls){ return function(string $url,array $h,string $body) use (&$calls){
    $calls[]=$url;
    if (str_contains($url,'api.push.apple.com')) return [400,'{"reason":"BadDeviceToken"}'];   // cihaz TestFlight dışı (sandbox) anahtarı
    if (str_contains($url,'api.sandbox.push.apple.com')) return [200,''];
    return [201,''];
}; };
// Çocuk süreç: aynı anda deneme bildirimi + cihaz yenileme
if (($argv[1]??'')==='child') {
    $db=Database::connect($dsn,'root','');
    $actor=json_decode($argv[2],true); $now=(int)$argv[3]+(int)$argv[4]*40;
    $hub=new AppHub($db,$config); $push=new AppPush($db,$config); $calls=[]; $push->transport=$apnsMock($calls);
    $hub->register($actor,'child-sess-'.$argv[4],(object)['platform'=>'ios','provider'=>'apns','token'=>str_repeat(dechex(10+(int)$argv[4]),64),'model'=>'iPhone '.$argv[4]],$now);
    $r=$hub->teamTest($actor,'',$push,$now);
    echo json_encode(['delivered'=>$r['delivered']]);
    exit(0);
}
if (($argv[1]??'')==='race') {
    $db=Database::connect($dsn,'root','');
    $d=$db->query("SELECT * FROM identity_membership WHERE role='dealer' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $a=['partner_id'=>$d['partner_id'],'role'=>'dealer','membership_id'=>$d['id'],'account_id'=>$d['account_id'],'branch_id'=>'','kind'=>'phone'];
    $push=new AppPush($db,$config); $c=[]; $push->transport=$apnsMock($c);
    try { (new AppHub($db,$config))->teamTest($a,'m-deniz',$push,(int)$argv[2]); echo 'ok'; } catch (RuntimeException $e) { echo $e->getCode(); }
    exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Ekip Bildirim','05551000399','ekip@example.test','Ekip-test-secret-4242');
$now=time();
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$dealer=$db->query("SELECT * FROM identity_membership WHERE role='dealer' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$hash=password_hash('Gecici-sifre-uzun-42',PASSWORD_ARGON2ID);
$add=function(string $acc,string $phone,array $ms) use ($db,$p,$hash,$now) {
    $db->prepare("INSERT INTO identity_account(id,kind,identifier,password_hash,verified_at) VALUES (?,'phone',?,?,?)")->execute([$acc,$phone,$hash,$now]);
    foreach ($ms as [$mid,$role,$branch,$name,$cust]) $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,customer_id,name,modules,status) VALUES (?,?,?,?,?,?,?,'{}','active')")->execute([$mid,$acc,$p,$role,$branch,$cust,$name]);
};
// Ayşe: personel + aynı klinikte hasta sahibi (kendi hayvanı); Bora: başka şube personeli; Cem: merkez şube yöneticisi; Deniz: telefonsuz
$add('acc-ayse','+905557200001',[['m-ayse','staff','merkez','Ayşe Hekim',''],['m-ayse-c','customer','merkez','Ayşe Hekim','cust-1']]);
$add('acc-bora','+905557200002',[['m-bora','staff','sube2','Bora Teknisyen','']]);
$add('acc-cem','+905557200003',[['m-cem','branch','merkez','Cem Sorumlu','']]);
$add('acc-deniz','+905557200004',[['m-deniz','staff','merkez','Deniz Asistan','']]);
$act=fn(string $acc,string $mid,string $role,string $branch)=>['partner_id'=>$p,'role'=>$role,'membership_id'=>$mid,'account_id'=>$acc,'branch_id'=>$branch,'kind'=>'phone'];
$dealerActor=$act($dealer['account_id'],$dealer['id'],'dealer',(string)$dealer['branch_id']);
$ayse=$act('acc-ayse','m-ayse','staff','merkez'); $ayseC=$act('acc-ayse','m-ayse-c','customer','merkez');
$bora=$act('acc-bora','m-bora','staff','sube2'); $cem=$act('acc-cem','m-cem','branch','merkez');
$hub=new AppHub($db,$config);
// APNs ayarı (yayın ortamı seçili, cihaz ise sandbox anahtarlı)
$k=openssl_pkey_new(['curve_name'=>'prime256v1','private_key_type'=>OPENSSL_KEYTYPE_EC]); openssl_pkey_export($k,$pem);
(new AppPush($db,$config))->saveSettings((object)['apnsKey'=>$pem,'apnsKeyId'=>'ABC123DEFG','apnsTeamId'=>'TEAM123456','apnsTopic'=>'com.vetzimo.app','apnsSandbox'=>false]);

// 1) Ayşe telefonu önce hasta sahibi çalışma alanındayken kaydeder, sonra personel alanına geçer (IdentityApi::select gibi).
$reg=$hub->register($ayseC,'sess-ayse',(object)['platform'=>'ios','provider'=>'apns','token'=>str_repeat('a',64),'model'=>'iPhone 15'],$now);
$dev=$reg['device'];
AppHub::rememberMembership($db,$dev,'m-ayse',$now);
// Boş üyelikle yeniden kayıt (uygulama açılışı, oturum çözülmeden) üyeliği silmez
$hub->register($act('acc-ayse','','staff',''),'sess-ayse',(object)['platform'=>'ios','provider'=>'apns','token'=>str_repeat('a',64)],$now);
ok($db->query("SELECT membership_id FROM app_device WHERE id='$dev'")->fetchColumn()==='m-ayse-c','Boş üyelikli kayıt eski üyeliği sildi');
$set=$db->query("SELECT membership_id FROM app_device_membership WHERE device_id='$dev' ORDER BY membership_id")->fetchAll(PDO::FETCH_COLUMN);
ok($set===['m-ayse','m-ayse-c'],'Üyelik kümesi yanlış: '.json_encode($set));
// 2) Personel bildirimi bu cihaza gider (cihaz kaydı müşteri üyeliğinde olsa bile) — iPhone ortam yedeği ile
$hub->notify('acc-ayse','m-ayse','staff','appointments','Yeni randevu','Pamuk · 14:00','/clinic#appointments','r1',$now);
$push=new AppPush($db,$config); $calls=[]; $push->transport=$apnsMock($calls);
$st=$push->work($now);
ok($st['sent']===1,'Personel bildirimi telefona gitmedi: '.json_encode($st));
ok(count($calls)===2 && str_contains($calls[1],'sandbox'),'Ortam yedeği denenmedi: '.json_encode($calls));
ok($db->query("SELECT apns_env FROM app_device_meta WHERE device_id='$dev'")->fetchColumn()==='sandbox','Cihaz ortamı kaydedilmedi');
ok($db->query("SELECT revoked_at FROM app_device WHERE id='$dev'")->fetchColumn()===null,'Ortam uyuşmazlığında cihaz kapatıldı');
// Sonraki gönderim doğrudan doğru ortama (tek istek)
$hub->notify('acc-ayse','m-ayse','staff','appointments','Randevu değişti','Pamuk · 15:00','/clinic#appointments','r2',$now);
$calls=[]; $push=new AppPush($db,$config); $push->transport=$apnsMock($calls); $push->work($now);
ok(count($calls)===1 && str_contains($calls[0],'sandbox'),'Kaydedilen ortam kullanılmadı: '.json_encode($calls));
// 3) Başka hesabın üyeliğine giden bildirim bu cihaza gitmez (gizlilik)
$hub->notify('acc-bora','m-bora','staff','appointments','Yeni randevu','Zeytin','/clinic#appointments','r3',$now);
$calls=[]; $push=new AppPush($db,$config); $push->transport=$apnsMock($calls); $push->work($now);
ok($calls===[],'Başka kişinin bildirimi bu telefona gitti');
// 4) Telefon başka hesaba geçerse önceki kişinin üyelikleri temizlenir
$hub->register($bora,'sess-bora',(object)['platform'=>'ios','provider'=>'apns','token'=>str_repeat('a',64)],$now);
$set=$db->query("SELECT membership_id FROM app_device_membership WHERE device_id='$dev'")->fetchAll(PDO::FETCH_COLUMN);
ok($set===['m-bora'],'Telefon el değiştirince eski üyelikler kaldı: '.json_encode($set));
$hub->register($ayse,'sess-ayse',(object)['platform'=>'ios','provider'=>'apns','token'=>str_repeat('a',64),'model'=>'iPhone 15'],$now);

// 5) Ekip bildirim durumu: kapsam ve teşhis
$st=(new AppPush($db,$config))->status();
$t=$hub->team($dealerActor,$st,$now);
$by=array_column($t['members'],null,'id');
ok(isset($by['m-ayse'],$by['m-bora'],$by['m-cem'],$by['m-deniz'],$by[$dealer['id']]) && !isset($by['m-ayse-c']),'Bayi ekibi eksik ya da hasta sahibi listede: '.implode(',',array_keys($by)));
ok($by['m-ayse']['state']==='ready' && $by['m-ayse']['devices'][0]['lastStatus']==='sent' && $by['m-ayse']['produced7']>=2,'Ayşe durumu yanlış: '.json_encode($by['m-ayse'],JSON_UNESCAPED_UNICODE));
ok($by['m-deniz']['state']==='none' && str_contains(implode(' ',array_column($by['m-deniz']['advice'],'t')),'telefonu kayıtlı değil'),'Telefonsuz kişi teşhisi yanlış');
ok($t['server']['ios']===true && $t['server']['android']===false,'Sunucu durumu yanlış');
$tc=$hub->team($cem,$st,$now);
ok(array_column($tc['members'],'id')==array_values(array_filter(['m-cem','m-ayse','m-deniz'],fn($x)=>in_array($x,array_column($tc['members'],'id'),true))) && !in_array('m-bora',array_column($tc['members'],'id'),true) && count($tc['members'])===3,'Şube yöneticisi başka şubeyi gördü: '.json_encode(array_column($tc['members'],'id')));
ok(code(fn()=>$hub->team($ayse,$st,$now))===403,'Personel ekip durumunu gördü');
ok(code(fn()=>$hub->team($ayseC,$st,$now))===403,'Hasta sahibi ekip durumunu gördü');
// Politika kapalıysa teşhiste görünür
// Yetkisi olmayan modülün bildirimi gelmez: teşhiste görünür; yetki verilince kalkar
ok(in_array('Randevular',$by['m-deniz']['moduleOff'],true),'Yetkisiz modül teşhiste yok: '.json_encode($by['m-deniz']['moduleOff'],JSON_UNESCAPED_UNICODE));
$db->exec("UPDATE identity_membership SET modules='{\"appointments\":\"write\",\"patients\":\"write\",\"followups\":\"write\",\"products\":\"read\"}' WHERE id='m-deniz'");
$dz=array_column($hub->team($dealerActor,$st,$now)['members'],null,'id')['m-deniz'];
ok($dz['moduleOff']===[],'Yetki verilince teşhis kalkmadı: '.json_encode($dz['moduleOff'],JSON_UNESCAPED_UNICODE));
$db->exec("INSERT INTO app_policy(category,role,enabled) VALUES ('stock','staff',0) ON DUPLICATE KEY UPDATE enabled=0");
$mm=array_column($hub->team($dealerActor,$st,$now)['members'],null,'id');
ok(in_array('Kritik stok ve son kullanma',$mm['m-ayse']['policyOff'],true) && str_contains(implode(' ',array_column($mm['m-ayse']['advice'],'t')),'politikasında'),'Kapalı politika teşhiste yok: '.json_encode($mm['m-ayse']['policyOff'],JSON_UNESCAPED_UNICODE));
$db->exec("DELETE FROM app_policy WHERE category='stock' AND role='staff'");

// 6) Deneme bildirimi: yetki, sonuç, 30 sn sınırı
$calls=[]; $push=new AppPush($db,$config); $push->transport=$apnsMock($calls);
$r=$hub->teamTest($dealerActor,'m-ayse',$push,$now+100);
ok($r['delivered']===1 && $r['devices'][0]['status']==='sent','Deneme bildirimi iletilmedi: '.json_encode($r,JSON_UNESCAPED_UNICODE));
ok(code(fn()=>$hub->teamTest($dealerActor,'m-ayse',$push,intdiv($now+100,30)*30+29))===429,'30 sn sınırı yok');
ok(code(fn()=>$hub->teamTest($cem,'m-bora',$push,$now+200))===403,'Şube yöneticisi başka şubeye deneme gönderdi');
ok(code(fn()=>$hub->teamTest($ayse,'m-deniz',$push,$now+200))===403,'Personel başkasına deneme gönderdi');
ok(code(fn()=>$hub->teamTest($ayse,'m-ayse-c',$push,$now+200))===403,'Hasta sahibi üyeliğine deneme gönderildi');
ok($hub->teamTest($cem,'m-deniz',$push,$now+200)['devices']===[],'Telefonsuz kişide cihaz listesi dolu');
ok($hub->teamTest($ayse,'',$push,$now+300)['delivered']===1,'Kendi deneme bildirimi iletilmedi');
// Başka bayinin üyesi denenemez
$row=$db->query("SELECT * FROM partner_account WHERE id=".$db->quote($p))->fetch(PDO::FETCH_ASSOC);
foreach ($row as $col=>$v) if (is_string($v) && $v!=='' && $v===(string)$row['id']) $row[$col]='p-diger';
$row['id']='p-diger'; if (isset($row['code'])) $row['code']='DIGER1'; if (isset($row['email'])) $row['email']='diger@example.test'; if (isset($row['phone'])) $row['phone']='05551000398';
$db->prepare('INSERT INTO partner_account('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
$db->prepare("INSERT INTO identity_account(id,kind,identifier,password_hash,verified_at) VALUES ('acc-x','phone','+905557200009',?,?)")->execute([$hash,$now]);
$db->exec("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,customer_id,name,modules,status) VALUES ('m-x','acc-x','p-diger','staff','merkez','','Diğer','{}','active')");
ok(code(fn()=>$hub->teamTest($dealerActor,'m-x',$push,$now+400))===403,'Başka bayinin personeline deneme gönderildi');
ok(!in_array('m-x',array_column($hub->team($dealerActor,$st,$now)['members'],'id'),true),'Başka bayinin personeli ekipte göründü');

// 7) Eşzamanlı: 6 süreç aynı anda telefon kaydı + kendi deneme bildirimi (farklı zaman dilimleri)
$procs=[];
for ($i=1;$i<=6;$i++) {
    $who=$i%2?$ayse:$cem;
    $procs[]=proc_open([PHP_BINARY,'-d','memory_limit=512M',__FILE__,'child',json_encode($who),(string)($now+1000),(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pp,null,['VETNET_TEST_DSN'=>$dsn,'VETNET_STORAGE'=>getenv('VETNET_STORAGE')?:sys_get_temp_dir()]);
    $pipes[]=$pp;
}
$okCount=0;
foreach ($procs as $i=>$pr) { $out=stream_get_contents($pipes[$i][1]); $err=stream_get_contents($pipes[$i][2]); $code=proc_close($pr); ok($code===0,'Eşzamanlı süreç hata verdi: '.$err.$out); $okCount+=json_decode($out,true)['delivered']>=1?1:0; }
ok($okCount===6,'Eşzamanlı deneme bildirimlerinden bazıları iletilmedi: '.$okCount);
ok((int)$db->query("SELECT COUNT(*) FROM (SELECT device_id,membership_id,COUNT(*) c FROM app_device_membership GROUP BY device_id,membership_id HAVING c>1) z")->fetchColumn()===0,'Üyelik kümesinde mükerrer kayıt');
// Aynı anda iki kez basılan deneme düğmesi tek bildirim üretir
$race=[]; $rp=[];
for ($i=0;$i<4;$i++) { $race[]=proc_open([PHP_BINARY,__FILE__,'race',(string)($now+5000)],[1=>['pipe','w'],2=>['pipe','w']],$x1,null,['VETNET_TEST_DSN'=>$dsn]); $rp[]=$x1; }
$wins=0; foreach ($race as $i=>$pr) { $wins+=trim(stream_get_contents($rp[$i][1]))==='ok'?1:0; stream_get_contents($rp[$i][2]); proc_close($pr); }
ok($wins===1,'Aynı anda basılan deneme düğmeleri birden çok bildirim üretti: '.$wins);
ok((int)$db->query("SELECT COUNT(*) FROM app_notification WHERE title='Deneme bildirimi'")->fetchColumn()===10,'Deneme bildirimi sayısı yanlış');
echo "team-push: TAMAM\n";
