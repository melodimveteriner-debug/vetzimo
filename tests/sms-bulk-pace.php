<?php
declare(strict_types=1);
// Toplu SMS spam koruması (VetZimo SMS / Netgsm):
//  - Toplu ve KVKK kampanya mesajları bayi başına dakikada en çok BULK_PER_MINUTE, saatte en çok BULK_PER_HOUR gider.
//  - Şifre/onam (öncelik 0) ve aşı/randevu hatırlatmaları (öncelik 1) bu sınırdan etkilenmez, hemen gider.
//  - 4 süreç aynı anda gönderirken de sınır aşılmaz, kimseye iki kez gitmez.
//  - Bir bayinin sınırı dolunca başka bayinin toplu mesajı beklemez.
//  - KVKK onay şablonu tek SMS (Türkçe karakter, Unicode değil); eski uzun varsayılan şablon kendiliğinden yenisine geçer.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,IdentityApi,PhoneGateway,Commerce,SmsProvider,AddonPackages,PermitCampaign};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
if (($argv[1] ?? '')==='work') { echo (new SmsProvider($db))->dispatch((int)$argv[2],300); exit(0); }
$now=time(); $zone=new DateTimeZone('Europe/Istanbul');
$hourNow=(int)(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('G');
$open=['sendStart'=>sprintf('%02d:00',($hourNow+23)%24),'sendHours'=>8];
$login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db);
(new Installer($db,dirname(__DIR__)))->install('Hız Test','05551000561','hiz@example.test','Hiz-test-secret-42');
$commerce=new Commerce($db);
$l=$login->signIn('05551000561','Hiz-test-secret-42','192.0.2.'.random_int(10,200),$now);
$actor=$commerce->packageActor($identity->actor([SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']],$now));
$partner=$actor['partner_id'];
$sp=new SmsProvider($db); $gw=new PhoneGateway($db);
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
(new AddonPackages($db))->add($partner,'vsms',9000,'Paket','grant:hiz',$now);
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
ok($gw->smsVia($partner)==='netgsm','Yol VetZimo SMS olmadı');
// İkinci bayi: aynı veritabanında kendi kuyruğu (sınır bayi başına)
$other='hiz-diger-bayi';

$bulk=[]; for ($i=0;$i<400;$i++) $bulk[]=$gw->enqueue($partner,'sms',sprintf('0532%07d',8000000+$i),'Sayın sahip '.$i.', klinik duyurusu.','bulk','hb'.$i,2,$now,$now+3*86400);
$urgent=[]; for ($i=0;$i<10;$i++) $urgent[]=$gw->enqueue($partner,'sms',sprintf('0543%07d',8100000+$i),'Şifre '.$i,'manual','reset:h'.$i.':'.$now,0,$now,$now+86400);
for ($i=0;$i<20;$i++) $urgent[]=$gw->enqueue($partner,'sms',sprintf('0544%07d',8200000+$i),'Aşı hatırlatma '.$i,'reminder','hv'.$i,1,$now,$now+86400);
$status=function(array $ids) use ($db): array { $q=$db->query('SELECT id,status FROM phone_outbox WHERE id IN ('.implode(',',array_map('intval',$ids)).')'); return array_column($q->fetchAll(PDO::FETCH_ASSOC),'status','id'); };
$bulkGone=fn()=>(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND priority>1 AND status IN ('claimed','sent','unknown','failed')")->fetchColumn();

// 1) 4 süreç aynı anda: öncelikli 30 mesajın hepsi gider, toplu mesajdan yalnız dakikalık hak kadar
$run=function(int $t,int $n) use (&$pipes): int { $procs=[]; $pipes=[];
    for ($w=0;$w<$n;$w++) $procs[]=proc_open([PHP_BINARY,__FILE__,'work',(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$w],null,null);
    $total=0; foreach ($procs as $w=>$p) { $total+=(int)stream_get_contents($pipes[$w][1]); fclose($pipes[$w][1]); fclose($pipes[$w][2]); proc_close($p); } return $total; };
$run($now+1,4);
foreach ($status($urgent) as $id=>$st) ok($st==='sent',"Şifre/hatırlatma hız sınırına takıldı (id $id: $st)");
ok($bulkGone()===SmsProvider::BULK_PER_MINUTE,'İlk dakikada toplu mesaj sayısı sınırda değil: '.$bulkGone());
// Aynı dakika içinde tekrar denense de yeni toplu mesaj gitmez; yeni gelen şifre yine hemen gider
$late=$gw->enqueue($partner,'sms','05450000001','Geç şifre','manual','reset:late:'.$now,0,$now,$now+86400);
$run($now+30,4);
ok($bulkGone()===SmsProvider::BULK_PER_MINUTE,'Aynı dakikada sınır aşıldı: '.$bulkGone());
ok($status([$late])[$late]==='sent','Sınır doluyken gelen şifre mesajı bekledi');

// 2) 70 dakika boyunca her dakika 2 süreç: dakikada ≤12, saatte ≤300
for ($m=1;$m<=70;$m++) $run($now+1+$m*60,2);
$cl=array_map('intval',$db->query("SELECT claimed_at FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND priority>1 AND claimed_at>0 ORDER BY claimed_at")->fetchAll(PDO::FETCH_COLUMN));
$maxM=0;$maxH=0; foreach ($cl as $a) { $maxM=max($maxM,count(array_filter($cl,fn($x)=>$x>=$a&&$x<$a+60))); $maxH=max($maxH,count(array_filter($cl,fn($x)=>$x>=$a&&$x<$a+3600))); }
ok($maxM<=SmsProvider::BULK_PER_MINUTE,"Dakikalık sınır aşıldı: $maxM");
ok($maxH===SmsProvider::BULK_PER_HOUR,"Saatlik sınır uygulanmadı / dolmadı: $maxH");
ok(count($cl)>SmsProvider::BULK_PER_HOUR && count($cl)<400,'Saat dolunca gönderim devam etmedi ya da kuyruk erken bitti: '.count($cl));
$dup=(int)$db->query("SELECT COUNT(*) FROM (SELECT phone FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND status='sent' GROUP BY phone,body HAVING COUNT(*)>1) x")->fetchColumn();
ok($dup===0,"Çift gönderim: $dup");
$wire=json_decode((string)file_get_contents($base.'/__state'),true)['sent']??[];
$to=array_column($wire,'to'); ok(count($to)===count(array_unique($to)),'Netgsm\'e aynı numaraya iki kez gitti');

// 3) Bayi başına sınır: ilk bayinin hakkı doluyken ikinci bayinin toplu mesajı bekletilmez
$pre=$sp->bulkRoom($partner,$now+1+70*60);
(new AddonPackages($db))->add($other,'vsms',50,'Paket','grant:hiz2',$now);
$o=[]; for ($i=0;$i<5;$i++) $o[]=$gw->enqueue($other,'sms',sprintf('0546%07d',8300000+$i),'Diğer bayi duyuru '.$i,'bulk','ob'.$i,2,$now,$now+86400);
$db->prepare("UPDATE phone_outbox SET via='netgsm' WHERE partner_id=?")->execute([$other]);
$roomOther=$sp->bulkRoom($other,$now+1+70*60);
ok($roomOther===SmsProvider::BULK_PER_MINUTE,'Diğer bayinin hakkı ilk bayiden etkilendi: '.$roomOther.' (ilk bayi '.$pre.')');

// 4) KVKK onay şablonu: tek SMS, Unicode değil; eski varsayılan şablon kendiliğinden yenisine geçer
$sample=strtr(PermitCampaign::DEFAULT_TEMPLATE,['{sahip}'=>'Ayşegül Çağlayan Öztürkoğlu','{klinik}'=>'Melodim Veteriner Kliniği','{link}'=>'https://vetzimo.com/o/AbCdEfGh12','{klinik_telefon}'=>'0850 000 00 00']);
$plan=SmsProvider::plan($sample);
ok($plan['segments']===1 && $plan['encoding']!=='UNICODE','Yeni KVKK şablonu tek SMS değil: '.json_encode($plan));
$old=(new ReflectionClassConstant(PermitCampaign::class,'OLD_TEMPLATE'))->getValue();
ok(SmsProvider::plan(strtr($old,['{sahip}'=>'Ali','{klinik}'=>'K','{link}'=>'https://vetzimo.com/o/x','{klinik_telefon}'=>'0'])) ['encoding']==='UNICODE','Eski şablon ölçümü beklenenden farklı');
$pc=new PermitCampaign($db,'https://klinik.example');
$pc->save($actor,(object)['active'=>false,'sms'=>true,'whatsapp'=>false,'dailyLimit'=>100,'sendStart'=>'10:00','sendEnd'=>'18:00','template'=>''],$now);
$db->prepare('UPDATE clinic_permit_campaign SET template=? WHERE partner_id=?')->execute([$old,$partner]);
ok($pc->get($actor,$now)['settings']['template']===PermitCampaign::DEFAULT_TEMPLATE,'Eski uzun şablon yeni kısa şablona geçmedi');
// Bayinin kendi yazdığı şablona dokunulmaz
$db->prepare('UPDATE clinic_permit_campaign SET template=? WHERE partner_id=?')->execute(['Sayın {sahip}, onay: {link}',$partner]);
ok($pc->get($actor,$now)['settings']['template']==='Sayın {sahip}, onay: {link}','Bayinin kendi şablonu değiştirildi');
echo "GEÇTİ sms-bulk-pace: toplu SMS dakikada ".SmsProvider::BULK_PER_MINUTE.", saatte ".SmsProvider::BULK_PER_HOUR." (4 süreç), şifre/hatırlatma beklemedi, çift gönderim yok, KVKK şablonu tek SMS\n";
