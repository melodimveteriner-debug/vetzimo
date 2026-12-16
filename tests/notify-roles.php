<?php
declare(strict_types=1);
// Bildirim denetimi (uçtan uca): randevu olayı → bayi yöneticisi, şube yöneticisi, randevunun atandığı personel ve hasta sahibi
// bildirim alır; başka personel ve başka şube almaz. Atanan personele e-posta da kuyruğa girer. Telefona giden yük: Android
// (FCM) bildirim + yüksek öncelik + sesli kanal + varsayılan ses, iPhone (APNs) alert + ses + anlık (priority 10, alert türü).
// "Sessiz" seçen cihaza ses gitmez. Aynı olay 6 eşzamanlı süreçte tek bildirim olur; başka bayinin üyesine hiçbir şey gitmez.
use VetNet\Cpanel\{Database,Installer,AppHub,AppPush,StaffMail,DeliveryNotice};
require __DIR__.'/bootstrap.php';
foreach (['AppPush','AppHub','StaffMail','DeliveryNotice','Commerce','ClinicAccess'] as $c) require_once dirname(__DIR__).'/src/'.$c.'.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$config=['encryptionKey'=>base64_encode(str_repeat('n',32))];
$tz=new DateTimeZone('Europe/Istanbul');
$now=time();
$tomorrow=(new DateTimeImmutable('@'.($now+86400)))->setTimezone($tz)->format('Y-m-d');
$state=function(string $id,string $who,string $branch,string $time) use ($tomorrow) {
    return (object)['appointments'=>[(object)['id'=>$id,'branch'=>$branch,'date'=>$tomorrow,'time'=>$time,'clinician'=>$who,'patient'=>'pt1','client'=>'cust-1','service'=>'Karma aşı','status'=>'Planlandı']],
        'patients'=>[(object)['id'=>'pt1','name'=>'Pamuk','species'=>'Kedi','owner'=>'cust-1','branch'=>'merkez']],
        'clients'=>[(object)['id'=>'cust-1','name'=>'Örnek Sahip','branch'=>'merkez']]];
};
$empty=(object)['appointments'=>[],'patients'=>[],'clients'=>[]];

if (($argv[1]??'')==='event') {   // eşzamanlı aynı olay: kişisel bildirim + e-posta + olay kuyruğu + dağıtım
    $db=Database::connect($dsn,'root','');
    $p=$argv[2]; $go=(float)$argv[3]; while (microtime(true)<$go) usleep(100);
    $actor=['partner_id'=>$p,'name'=>'Patron Kişi','role'=>'dealer'];
    (new StaffMail($db))->recordEvents($actor,$empty,$state('apx','Ayşe Hekim','merkez','15:00'),'Örnek Klinik','https://ornek.test',$now);
    (new DeliveryNotice($db))->appointments($p,$empty,$state('apx','Ayşe Hekim','merkez','15:00'),77);
    (new AppHub($db,$config))->fanout($now);
    echo 'ok'; exit(0);
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Bildirim Denetim','05551000711','bildirim@example.test','Bildirim-test-secret-42');
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$dealer=$db->query("SELECT * FROM identity_membership WHERE role='dealer' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$db->prepare("UPDATE identity_membership SET name='Patron Kişi' WHERE id=?")->execute([$dealer['id']]);
$add=function(string $acc,string $phone,string $mid,string $role,string $branch,string $name,string $cust='',string $partner='') use ($db,$p,$now) {
    $db->prepare("INSERT INTO identity_account(id,kind,identifier,verified_at) VALUES (?,'phone',?,?)")->execute([$acc,$phone,$now]);
    $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,customer_id,name,modules,status) VALUES (?,?,?,?,?,?,?,'{}','active')")->execute([$mid,$acc,$partner?:$p,$role,$branch,$cust,$name]);
};
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-x','OTX7','Öteki Klinik','otx7@example.test',1,NOW(),NOW())")->execute();
$add('acc-ayse','+905557300001','m-ayse','staff','merkez','Ayşe Hekim');            // randevu ona atanacak
$add('acc-bora','+905557300002','m-bora','staff','merkez','Bora Teknisyen');        // aynı şube, randevusu yok
$add('acc-cem','+905557300003','m-cem','branch','merkez','Cem Sorumlu');            // şube yöneticisi
$add('acc-dila','+905557300004','m-dila','branch','kuzey','Dila Kuzey');            // başka şube yöneticisi
$add('acc-ece','+905557300005','m-ece','customer','merkez','Örnek Sahip','cust-1'); // hasta sahibi
$add('acc-yab','+905557300006','m-yab','staff','merkez','Ayşe Hekim','','p-x');     // başka bayide aynı adlı personel
$act=fn(string $acc,string $mid,string $role,string $branch,string $cust='')=>['partner_id'=>$p,'role'=>$role,'membership_id'=>$mid,'account_id'=>$acc,'branch_id'=>$branch,'customer_id'=>$cust,'kind'=>'phone'];
// Şube yöneticileri randevu modülü yetkili (yetkisiz yöneticiye randevu bildirimi gitmez — ClinicAccess::allowed)
$db->exec("UPDATE identity_membership SET modules='{\"appointments\":\"write\",\"patients\":\"write\"}' WHERE id IN ('m-cem','m-dila')");
$hub=new AppHub($db,$config);
$k=openssl_pkey_new(['curve_name'=>'prime256v1','private_key_type'=>OPENSSL_KEYTYPE_EC]); openssl_pkey_export($k,$ec);
$r=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($r,$rsa);
(new AppPush($db,$config))->saveSettings((object)['apnsKey'=>$ec,'apnsKeyId'=>'ABC123DEFG','apnsTeamId'=>'TEAM123456','apnsTopic'=>'com.vetzimo.app','apnsSandbox'=>false,
    'fcmCredential'=>json_encode(['type'=>'service_account','project_id'=>'vz-test','private_key'=>$rsa,'client_email'=>'x@vz-test.iam.gserviceaccount.com'])]);
// Cihazlar: Android (FCM) ve iPhone (APNs) karışık
$devices=[['acc-ayse','m-ayse','staff','merkez','','android','fcm','a'],['acc-bora','m-bora','staff','merkez','','ios','apns','b'],['acc-cem','m-cem','branch','merkez','','ios','apns','c'],
    ['acc-dila','m-dila','branch','kuzey','','android','fcm','d'],['acc-ece','m-ece','customer','merkez','cust-1','ios','apns','e'],[$dealer['account_id'],$dealer['id'],'dealer','','','android','fcm','f']];
$tokenOf=[];
foreach ($devices as [$acc,$mid,$role,$br,$cu,$plat,$prov,$ch]) {
    $tok=$prov==='fcm'?str_repeat($ch,140):str_repeat(dechex(ord($ch)%16),64);
    $hub->register($act($acc,$mid,$role,$br,$cu),'sess-'.$mid,(object)['platform'=>$plat,'provider'=>$prov,'token'=>$tok,'model'=>$plat],$now);
    $tokenOf[$mid]=$tok;
}
// Ayşe ve başka bayideki aynı adlı kişinin e-postası
$mail=new StaffMail($db); $mail->ensure();
$mail->setContact('m-ayse','ayse@klinik.test',true,$now); $mail->setContact('m-yab','yabanci@baska.test',true,$now); $mail->setContact('m-bora','bora@klinik.test',true,$now);
$hub->fanout($now); // ilk çalışma imleci başlatır

// 1) Randevu: bayi yöneticisi oluşturur, Ayşe'ye atar
$dealerActor=['partner_id'=>$p,'name'=>'Patron Kişi','role'=>'dealer'];
$mail->recordEvents($dealerActor,$empty,$state('ap1','Ayşe Hekim','merkez','10:00'),'Örnek Klinik','https://ornek.test',$now);
(new DeliveryNotice($db))->appointments($p,$empty,$state('ap1','Ayşe Hekim','merkez','10:00'),1);
$hub->fanout($now);
$notes=function(string $mid) use ($db) { $q=$db->prepare('SELECT category,title,href FROM app_notification WHERE membership_id=? ORDER BY id'); $q->execute([$mid]); return $q->fetchAll(PDO::FETCH_ASSOC); };
$ayse=$notes('m-ayse'); $bora=$notes('m-bora'); $cem=$notes('m-cem'); $dila=$notes('m-dila'); $ece=$notes('m-ece'); $boss=$notes($dealer['id']); $yab=$notes('m-yab');
ok(count($ayse)===1 && str_starts_with($ayse[0]['title'],'Size yeni randevu: '.$tomorrow.' 10:00') && $ayse[0]['category']==='appointments' && str_contains($ayse[0]['href'],'ap1'),'Atanan personel kendi randevu bildirimini almadı: '.json_encode($ayse,JSON_UNESCAPED_UNICODE));
ok($bora===[],'Randevusu olmayan personele başkasının randevusu gitti: '.json_encode($bora,JSON_UNESCAPED_UNICODE));
ok(count($cem)===1 && $cem[0]['title']==='Yeni randevu','Şube yöneticisi randevu bildirimini almadı ya da iki kez aldı: '.json_encode($cem,JSON_UNESCAPED_UNICODE));
ok(count($boss)===1 && $boss[0]['title']==='Yeni randevu','Bayi yöneticisi randevu bildirimini almadı: '.json_encode($boss,JSON_UNESCAPED_UNICODE));
ok($dila===[],'Başka şubenin yöneticisine bildirim gitti');
ok(count($ece)===1 && $ece[0]['category']==='appointments' && str_starts_with($ece[0]['href'],'/hasta-sahibi'),'Hasta sahibi randevu bildirimini almadı: '.json_encode($ece,JSON_UNESCAPED_UNICODE));
ok($yab===[],'Başka bayideki aynı adlı kişiye bildirim gitti');
$q=$db->query("SELECT membership_id,email FROM staff_mail_queue ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
ok(count($q)===1 && $q[0]['membership_id']==='m-ayse' && $q[0]['email']==='ayse@klinik.test','Randevu e-postası yalnız atanan personele gitmedi: '.json_encode($q));

// 2) Telefona giden yük: ses, kanal, öncelik
$calls=[];
$push=new AppPush($db,$config);
$push->transport=function(string $url,array $h,string $body) use (&$calls){ $calls[]=[$url,$h,$body]; return str_contains($url,'oauth2')?[200,'{"access_token":"t","expires_in":3600}']:(str_contains($url,'fcm')?[200,'{}']:[200,'']); };
$st=$push->work($now);
$sends=array_values(array_filter($calls,fn($c)=>!str_contains($c[0],'oauth2')));
$byToken=function(string $tok) use ($sends) { return array_values(array_filter($sends,fn($c)=>str_contains($c[0],rawurlencode($tok)) || str_contains($c[2],$tok))); };
ok($st['sent']===4 && count($sends)===4,'Gönderim sayısı yanlış: '.json_encode($st));
ok($byToken($tokenOf['m-bora'])===[] && $byToken($tokenOf['m-dila'])===[],'İlgisiz kişinin telefonuna bildirim gitti');
foreach (['m-ayse',$dealer['id']] as $mid) {   // Android
    $c=$byToken($tokenOf[$mid]); ok(count($c)===1,"Android cihaza gitmedi: $mid");
    $m=json_decode($c[0][2],true)['message'];
    ok(($m['notification']['title']??'')!=='' && $m['android']['priority']==='HIGH' && $m['android']['notification']['channel_id']==='vzs_appointments'
        && $m['android']['notification']['default_sound']===true,'Android bildirimi sesli/ekrana düşen biçimde değil: '.json_encode($m,JSON_UNESCAPED_UNICODE));
}
foreach (['m-cem','m-ece'] as $mid) {   // iPhone
    $c=$byToken($tokenOf[$mid]); ok(count($c)===1,"iPhone cihaza gitmedi: $mid");
    $aps=json_decode($c[0][2],true)['aps'];
    ok(($aps['alert']['title']??'')!=='' && ($aps['sound']??'')==='default' && in_array('apns-push-type: alert',$c[0][1],true) && in_array('apns-priority: 10',$c[0][1],true),
        'iPhone bildirimi sesli/ekrana düşen biçimde değil: '.json_encode([$aps,$c[0][1]],JSON_UNESCAPED_UNICODE));
}

// 3) Randevu güncellenir (saat değişir): yine yalnız Ayşe kişisel bildirim alır; Bora hâlâ almaz
$mail->recordEvents($dealerActor,$state('ap1','Ayşe Hekim','merkez','10:00'),$state('ap1','Ayşe Hekim','merkez','11:30'),'Örnek Klinik','https://ornek.test',$now);
(new DeliveryNotice($db))->appointments($p,$state('ap1','Ayşe Hekim','merkez','10:00'),$state('ap1','Ayşe Hekim','merkez','11:30'),2);
$hub->fanout($now);
ok(count($notes('m-ayse'))===2 && str_starts_with($notes('m-ayse')[1]['title'],'Randevunuz güncellendi'),'Güncellenen randevu bildirimi personele gitmedi');
ok($notes('m-bora')===[],'Güncellemede başka personele bildirim gitti');
// Personel kendi randevusunu kendisi açarsa kendine bildirim gitmez
$mail->recordEvents(['partner_id'=>$p,'name'=>'Bora Teknisyen','role'=>'staff'],$empty,$state('ap2','Bora Teknisyen','merkez','12:00'),'Örnek Klinik','https://ornek.test',$now);
ok($notes('m-bora')===[],'Kendi açtığı randevu için personele bildirim gitti');
// Şube yöneticisine atanan randevu: genel bildirimi zaten alır, kişisel ikinci bildirim gitmez
$mail->recordEvents($dealerActor,$empty,$state('ap3','Cem Sorumlu','merkez','13:00'),'Örnek Klinik','https://ornek.test',$now);
ok(!array_filter($notes('m-cem'),fn($n)=>str_starts_with($n['title'],'Size') || str_contains($n['href'],'ap3')),'Şube yöneticisine aynı randevu iki kez (kişisel kopya) bildirildi');
// Başka şubenin yöneticisine atanan randevu: genel bildirimi almadığı için kişisel bildirim gider
$mail->recordEvents($dealerActor,$empty,$state('ap4','Dila Kuzey','merkez','13:30'),'Örnek Klinik','https://ornek.test',$now);
ok(count($notes('m-dila'))===1 && str_starts_with($notes('m-dila')[0]['title'],'Size yeni randevu'),'Başka şube yöneticisine atanan randevu bildirilmedi');

// 4) Sessiz cihaz: ses gönderilmez (bildirim yine ekrana düşer)
$db->prepare("UPDATE app_device SET sound='silent' WHERE membership_id='m-cem'")->execute();
$hub->notify('acc-cem','m-cem','branch','appointments','Yaklaşan randevu','Örnek Klinik','/clinic#appointments','sessiz-1',$now);
$calls=[]; $push=new AppPush($db,$config); $push->transport=function(string $u,array $h,string $b) use (&$calls){ $calls[]=[$u,$h,$b]; return str_contains($u,'oauth2')?[200,'{"access_token":"t","expires_in":3600}']:[200,'{}']; };
$push->work($now);
$c=array_values(array_filter($calls,fn($x)=>str_contains($x[0],rawurlencode($tokenOf['m-cem'])) || str_contains($x[2],$tokenOf['m-cem'])));
ok(count($c)>=1 && !array_filter($c,fn($x)=>isset(json_decode($x[2],true)['aps']['sound'])) && isset(json_decode($c[0][2],true)['aps']['alert']),'Sessiz cihaza ses gitti ya da bildirim düşmedi');

// 5) Eşzamanlılık: aynı olay 6 süreçte aynı anda işlenir → her kişiye tek bildirim, tek e-posta
$go=sprintf('%.4f',microtime(true)+0.9); $procs=[]; $pipes=[];
for ($i=0;$i<6;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'event',$p,$go],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,getenv());
foreach ($procs as $i=>$pr) { $out=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($pr); ok($out==='ok' && $err==='','Alt süreç hatası: '.$err); }
$cnt=fn(string $mid,string $like)=>(int)$db->query("SELECT COUNT(*) FROM app_notification WHERE membership_id=".$db->quote($mid)." AND href LIKE ".$db->quote('%'.$like.'%'))->fetchColumn();
ok($cnt('m-ayse','apx')===1,'Eşzamanlı işlemde personele bildirim tekrarlandı: '.$cnt('m-ayse','apx'));
ok($cnt($dealer['id'],'apx')===1 && $cnt('m-cem','apx')===1,'Eşzamanlı işlemde yöneticiye bildirim tekrarlandı');
ok($cnt('m-ece','apx')===1,'Eşzamanlı işlemde hasta sahibine bildirim tekrarlandı');
ok($cnt('m-bora','apx')===0,'Eşzamanlı işlemde başka personele bildirim gitti');
ok((int)$db->query("SELECT COUNT(*) FROM staff_mail_queue WHERE membership_id='m-ayse' AND subject LIKE '%15:00%'")->fetchColumn()===1,'Eşzamanlı işlemde e-posta tekrarlandı');
echo "Bildirim denetimi: tamam\n";
