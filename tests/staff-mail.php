<?php
declare(strict_types=1);
// Personel e-postası: bayi yöneticisi personelin e-postasını ekler/düzeltir; kişiye atanan görev ve adına açılan randevu
// e-posta kuyruğuna bir kez yazılır (eşzamanlı kayıtta da çift gitmez); kendi işlemi, ekip görevi, bildirimi kapalı kişi ve
// geçmiş tarihli randevu e-posta üretmez; geçersiz e-posta reddedilir.
use VetNet\Cpanel\{Database,Installer,IdentityApi,StaffMail};
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__).'/src/StaffMail.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code; } }
$dsn=getenv('VETNET_TEST_DSN');
if (($argv[1] ?? '')==='child') {
    $db=Database::connect($dsn,'root','');
    $mail=new StaffMail($db);
    $orig=(object)['tasks'=>[],'appointments'=>[],'patients'=>[]];
    $next=(object)['tasks'=>[(object)['id'=>'t-race','title'=>'Eşzamanlı görev','assignee'=>'Ayşe Hekim','status'=>'Yapılacak']],'appointments'=>[],'patients'=>[]];
    $mail->recordEvents(['partner_id'=>$argv[2],'name'=>'Bayi Yönetici'],$orig,$next,'Test Kliniği','https://ornek.test',(int)$argv[3]);
    exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Posta Test','05551000288','mail@example.test','Mail-test-secret-4242');
$now=time();
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$dealer=$db->query("SELECT * FROM identity_membership WHERE role='dealer' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
foreach ([['acc-a','+905557100001','m-a','staff','Ayşe Hekim'],['acc-b','+905557100002','m-b','staff','Bora Teknisyen']] as [$acc,$phone,$mid,$role,$name]) {
    $db->prepare("INSERT INTO identity_account(id,kind,identifier,password_hash,verified_at) VALUES (?,'phone',?,?,?)")->execute([$acc,$phone,password_hash('Gecici-sifre-uzun-42',PASSWORD_ARGON2ID),$now]);
    $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,customer_id,name,modules,status) VALUES (?,?,?,?,'merkez','',?,'{}','active')")->execute([$mid,$acc,$p,$role,$name]);
}
$actor=['partner_id'=>$p,'role'=>'dealer','membership_id'=>$dealer['id'],'account_id'=>$dealer['account_id'],'reauth_at'=>$now,'name'=>'Bayi Yönetici'];
$api=new IdentityApi($db);
// Bayi yöneticisi e-posta ekler / düzeltir
$api->manage($actor,$dealer['id'],'edit',(object)['membershipId'=>'m-a','name'=>'Ayşe Hekim','branchId'=>'merkez','email'=>'Ayse@Klinik.test','notifyEmail'=>'1'],$now);
$api->manage($actor,$dealer['id'],'edit',(object)['membershipId'=>'m-b','name'=>'Bora Teknisyen','branchId'=>'merkez','email'=>'bora@klinik.test','notifyEmail'=>'0'],$now);
ok(fails(fn()=>$api->manage($actor,$dealer['id'],'edit',(object)['membershipId'=>'m-a','name'=>'Ayşe Hekim','branchId'=>'merkez','email'=>'gecersiz@'],$now),422),'Geçersiz e-posta kabul edildi');
$dir=$api->directory($actor);
$byId=array_column($dir['members'],null,'id');
ok(($byId['m-a']['email'] ?? '')==='ayse@klinik.test','E-posta listede yok / küçük harfe çevrilmedi');
ok(($byId['m-b']['notifyEmail'] ?? null)===false,'Bildirim kapatma kaydedilmedi');
$api->manage($actor,$dealer['id'],'edit',(object)['membershipId'=>'m-a','name'=>'Ayşe Hekim','branchId'=>'merkez','email'=>'ayse.yeni@klinik.test','notifyEmail'=>'1'],$now);
ok(($api->directory($actor)['members'][array_search('m-a',array_column($api->directory($actor)['members'],'id'))]['email'] ?? '')==='ayse.yeni@klinik.test','E-posta düzeltilmedi');
// Personel kendisi değiştiremez (yalnız bayi yöneticisi)
ok(fails(fn()=>$api->manage(['role'=>'staff']+$actor,$dealer['id'],'edit',(object)['membershipId'=>'m-a','name'=>'X','branchId'=>'merkez','email'=>'x@y.test'],$now),403),'Personel üyelik düzenleyebildi');

$mail=new StaffMail($db);
$today=date('Y-m-d',$now+86400);
$orig=(object)['tasks'=>[],'appointments'=>[],'patients'=>[]];
$next=(object)['patients'=>[(object)['id'=>'pt1','name'=>'Pamuk','species'=>'Kedi']],
  'tasks'=>[(object)['id'=>'t1','title'=>'Aşı kartını hazırla','assignee'=>'Ayşe Hekim','status'=>'Yapılacak','due'=>$today],
            (object)['id'=>'t2','title'=>'Ekip toplantısı','assignee'=>'@team','status'=>'Yapılacak'],
            (object)['id'=>'t3','title'=>'Kendime not','assignee'=>'Bayi Yönetici','status'=>'Yapılacak'],
            (object)['id'=>'t4','title'=>'Bora görevi','assignee'=>'Bora Teknisyen','status'=>'Yapılacak']],
  'appointments'=>[(object)['id'=>'a1','date'=>$today,'time'=>'10:00','clinician'=>'Ayşe Hekim','service'=>'Ameliyat: Kısırlaştırma','patient'=>'pt1','status'=>'Planlandı'],
                   (object)['id'=>'a2','date'=>'2020-01-01','time'=>'10:00','clinician'=>'Ayşe Hekim','service'=>'Eski','status'=>'Planlandı']]];
$mail->recordEvents(['partner_id'=>$p,'name'=>'Bayi Yönetici'],$orig,$next,'Test Kliniği','https://ornek.test',$now);
$rows=$db->query("SELECT email,subject,body FROM staff_mail_queue ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
ok(count($rows)===2,'Beklenen 2 e-posta (görev + randevu) yerine '.count($rows));
ok(str_contains($rows[0]['subject'],'Size görev atandı') && $rows[0]['email']==='ayse.yeni@klinik.test','Görev e-postası yanlış');
ok(str_contains($rows[1]['body'],'Pamuk') && str_contains($rows[1]['body'],'#appointments'),'Randevu e-postası hasta/bağlantı içermiyor');
// Aynı kayıt tekrar kaydedilince tekrar gitmez; değişmeyen randevu da gitmez
$mail->recordEvents(['partner_id'=>$p,'name'=>'Bayi Yönetici'],$next,$next,'Test Kliniği','https://ornek.test',$now+5);
$mail->recordEvents(['partner_id'=>$p,'name'=>'Bayi Yönetici'],$orig,$next,'Test Kliniği','https://ornek.test',$now+6);
ok((int)$db->query("SELECT COUNT(*) FROM staff_mail_queue")->fetchColumn()===2,'Aynı olay iki kez kuyruğa yazıldı');
// Randevu saati değişince güncelleme e-postası
$moved=clone $next; $moved->appointments=[(object)(['time'=>'11:30']+(array)$next->appointments[0])];
$mail->recordEvents(['partner_id'=>$p,'name'=>'Bayi Yönetici'],$next,$moved,'Test Kliniği','https://ornek.test',$now+7);
ok((int)$db->query("SELECT COUNT(*) FROM staff_mail_queue WHERE subject LIKE '%güncellendi%'")->fetchColumn()===1,'Saat değişikliği bildirilmedi');
// Eşzamanlı 6 kayıt: aynı görev tek e-posta
$procs=[];
for($i=0;$i<6;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'child',$p,(string)$now],[1=>['file','/dev/null','w'],2=>['pipe','w']],$pipes);
foreach($procs as $pr){ proc_close($pr); }
ok((int)$db->query("SELECT COUNT(*) FROM staff_mail_queue WHERE subject LIKE '%Eşzamanlı görev%'")->fetchColumn()===1,'Eşzamanlı kayıtta görev e-postası çoğaldı');
// SMTP kapalıyken gönderim kuyruğu bozmadan bekler
ok($mail->flush(str_repeat('k',32))===0,'SMTP kapalıyken gönderim denendi');
ok((int)$db->query("SELECT COUNT(*) FROM staff_mail_queue WHERE sent_at IS NULL AND attempts=0")->fetchColumn()===4,'Kuyruk durumu bozuldu');
echo "personel e-postası: tamam\n";
