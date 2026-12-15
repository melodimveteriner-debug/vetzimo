<?php
declare(strict_types=1);
// Öncelik sırası (kuyrukta binlerce toplu mesaj varken):
//   0 → şifre yenileme, yeni kayıt şifre/onay bağlantısı (hoş geldin), onam formu, onay formu, davet, ödeme bağlantısı
//   1 → aşı / randevu / kontrol hatırlatmaları
//   2 → toplu mesaj ve KVKK kampanyası
// Toplu mesajlar ÖNCE kuyruğa girse bile 0 ve 1 öncelikli mesajlar ilk gönderimde, toplu mesajlardan önce gider.
// İki yolda da denenir: VetZimo SMS (Netgsm) ve telefon hattı. VetZimo yolunda 4 süreç aynı anda gönderir:
// çift gönderim yok, öncelikli mesajların tamamı toplu mesajlardan önce gider.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,IdentityApi,PhoneGateway,Commerce,SmsProvider,AddonPackages};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
if (($argv[1] ?? '')==='work') { echo (new SmsProvider($db))->dispatch((int)$argv[2],25); exit(0); }
$now=time(); $zone=new DateTimeZone('Europe/Istanbul');
$hourNow=(int)(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('G');
$open=['sendStart'=>sprintf('%02d:00',($hourNow+23)%24),'sendHours'=>8];
$login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db);
$setup=function (string $name,string $phone,string $mail) use ($db,$login,$identity,$now): array {
    static $installed=false;
    if (!$installed) { (new Installer($db,dirname(__DIR__)))->install($name,$phone,$mail,'Oncelik-test-secret-42'); $installed=true; }
    $l=$login->signIn($phone,'Oncelik-test-secret-42','192.0.2.'.random_int(10,200),$now);
    $cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
    $actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $actor['name']='Dr. Öncelik';
    return $actor;
};
$actor=$setup('Öncelik Test','05551000552','oncelik@example.test');
$partner=$actor['partner_id'];
$sp=new SmsProvider($db); $gw=new PhoneGateway($db);
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
(new AddonPackages($db))->add($partner,'vsms',9000,'Paket','grant:oncelik',$now);
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
ok($gw->smsVia($partner)==='netgsm','Yol VetZimo SMS olmadı');

// Önce 1000 toplu mesaj kuyruğa girer, ARDINDAN öncelikli mesajlar eklenir.
$bulk=[]; for ($i=0;$i<1000;$i++) $bulk[]=$gw->enqueue($partner,'sms',sprintf('0532%07d',4000000+$i),'Kampanya mesajı '.$i,'bulk','b'.$i,2,$now,$now+86400);
$urgent=[
  'şifre yenileme'=>[0,'manual','reset:r1:'.$now],
  'yeni kayıt şifre bağlantısı'=>[0,'manual','welcome:c1:'.$now],
  'onam formu'=>[0,'manual','consent:o1:sms:'.$now],
  'onay formu'=>[0,'manual','permit:p1'],
  'aşı hatırlatması'=>[1,'reminder','vacc-1'],
  'randevu hatırlatması'=>[1,'reminder','appt-1'],
];
$ids=[]; $i=0;
foreach ($urgent as $label=>[$prio,$src,$ref]) $ids[$label]=$gw->enqueue($partner,'sms',sprintf('0543%07d',5000000+$i++),$label.' mesajı',$src,$ref,$prio,$now,$now+86400);
$order=function() use ($db,$partner): array {
    $q=$db->prepare("SELECT id,priority,status FROM phone_outbox WHERE partner_id=? AND channel='sms' ORDER BY id"); $q->execute([$partner]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
};
$byId=fn()=>array_column($order(),null,'id');

// 1) VetZimo SMS: tek gönderim turu 10 mesaj → ilk 10'un içinde öncelikli 6 mesajın hepsi olmalı, sırası 0 → 1 → 2.
$sent=$sp->dispatch($now,10);
ok($sent===10,"ilk turda 10 mesaj gitmedi: $sent");
$rows=$byId();
foreach ($ids as $label=>$id) ok(in_array($rows[$id]['status'],['sent','claimed'],true),"VetZimo SMS: '$label' toplu mesajlardan önce gitmedi (durum: {$rows[$id]['status']})");
$bulkSent=count(array_filter($bulk,fn($id)=>in_array($rows[$id]['status'],['sent','claimed'],true)));
ok($bulkSent===4,"VetZimo SMS: ilk turda yalnız kalan 4 hakta toplu mesaj gitmeliydi: $bulkSent");
// Gerçek gönderim sırası: Netgsm'e ulaşan isteklerin sırası (sahte Netgsm sunucusunun kaydı).
$wire=array_column(json_decode((string)file_get_contents($base.'/__state'),true)['sent']??[],'text');
$prio=function(string $t) use ($urgent): int { foreach ($urgent as $label=>[$p]) if (str_contains($t,$label.' mesajı')) return $p; return 2; };
$seq=array_map($prio,$wire);
ok($seq===array_merge(array_fill(0,4,0),array_fill(0,2,1),array_fill(0,4,2)),'VetZimo SMS gönderim sırası 0→1→2 değil: '.implode(',',$seq));

// 2) Kuyruk sürerken yeni öncelikli mesajlar gelir; 4 süreç aynı anda gönderir.
$late=[];
for ($k=0;$k<8;$k++) $late[]=$gw->enqueue($partner,'sms',sprintf('0544%07d',6000000+$k),'Geç gelen şifre '.$k,'manual','reset:late'.$k.':'.$now,0,$now,$now+86400);
for ($k=0;$k<8;$k++) $late[]=$gw->enqueue($partner,'sms',sprintf('0545%07d',7000000+$k),'Geç gelen aşı '.$k,'reminder','late-vacc-'.$k,1,$now,$now+86400);
$procs=[];
for ($w=0;$w<4;$w++) $procs[]=proc_open([PHP_BINARY,__FILE__,'work',(string)($now+1)],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$w],null,null);
$total=0; foreach ($procs as $w=>$p) { $total+=(int)stream_get_contents($pipes[$w][1]); fclose($pipes[$w][1]); fclose($pipes[$w][2]); proc_close($p); }
ok($total>=16,"4 süreç birlikte en az 16 mesaj göndermeliydi: $total");
$rows=$byId();
foreach ($late as $id) ok($rows[$id]['status']==='sent',"Sonradan gelen öncelikli mesaj toplu kuyruğun arkasında kaldı (id $id, {$rows[$id]['status']})");
$dup=(int)$db->query("SELECT COUNT(*) FROM (SELECT phone,body FROM phone_outbox WHERE status='sent' GROUP BY phone,body HAVING COUNT(*)>1) x")->fetchColumn();
ok($dup===0,"Çoklu süreçte çift gönderim: $dup");

// 3) Telefon hattı: aynı kuyruk düzeni; telefonun çektiği ilk işler öncelik sırasıyla gelir.
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'phone','smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
$db->prepare("UPDATE phone_outbox SET via='' WHERE partner_id=? AND status='queued'")->execute([$partner]);
$ph=[];
$ph[]=$gw->enqueue($partner,'sms','05460000001','Telefon onam','manual','consent:t1:sms:'.$now,0,$now,$now+86400);
$ph[]=$gw->enqueue($partner,'sms','05460000002','Telefon aşı','reminder','t-vacc',1,$now,$now+86400);
$claim=new ReflectionMethod(PhoneGateway::class,'claim');
$got=$claim->invoke($gw,$partner,'sms','dev-test',3,false,$now+2);
ok(count($got)===3,'Telefon üç iş çekmedi');
ok($got[0]['id']===$ph[0] && $got[1]['id']===$ph[1],'Telefon hattı: onam ve aşı mesajı toplu mesajdan önce verilmedi');
$q=$db->prepare("SELECT priority FROM phone_outbox WHERE id=?"); $q->execute([$got[2]['id']]);
ok((int)$q->fetchColumn()===2,'Telefon hattı: üçüncü iş toplu mesaj olmalıydı');
// Android'in 30 dakikalık sınırına yaklaşıldığında yalnız öncelikli işler çekilir.
$only=$claim->invoke($gw,$partner,'sms','dev-test',5,true,$now+3);
ok($only===[],'Telefon hattı: sınır kenarında toplu mesaj öncelikli hakkı kullandı');
echo "GEÇTİ sms-priority: kuyrukta 1000 toplu mesaj varken şifre, yeni kayıt bağlantısı, onam/onay formu, aşı ve randevu hatırlatması önce gitti (VetZimo SMS + telefon hattı, 4 süreç)\n";
