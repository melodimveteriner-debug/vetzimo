<?php
declare(strict_types=1);
// Otomatik gönderim pompası (zamanlanmış görev HİÇ çalışmadan): VetZimo SMS (Netgsm) yolunda
//  · 1000 kişilik KVKK onay kampanyası telefonun "günde en fazla SMS" (40) sınırında ya da 40'lık partide durmaz; kaldığı yerden
//    devam eder ve 1000 kişinin hepsine bir kez gider (çoklu süreçte çift gönderim ve çift kredi düşümü yok),
//  · randevu ve aşı hatırlatmaları, hoş geldin SMS'i ve toplu mesajlar zamanlanmış görev olmadan gider,
//  · diğer toplu mesajlar "günde en fazla SMS" ayarına uymaya devam eder (çalışan özellik bozulmaz), kalanlar bekler,
//  · telefon hattı yolundaki klinikte hatırlatmalar telefon kuyruğuna girer (iki yol da çalışır),
//  · zamanlanmış görevin alt görevleri arka planda başlar: uzun süren bir alt görev ana görevi bekletmez.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,PhoneGateway,Commerce,SmsProvider,AddonPackages,BulkClinicMessages,PermitCampaign,SmsPump,CronGuard};
require __DIR__.'/bootstrap.php';
foreach (['SmsPump','CronGuard','BulkClinicMessages','PermitCampaign','Notifications'] as $c) require_once dirname(__DIR__).'/src/'.$c.'.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
$config=['rateSecret'=>str_repeat('r',32),'encryptionKey'=>$key,'origin'=>'https://klinik.example','appointmentReminderConnections'=>[]];
if (($argv[1] ?? '')==='work') {
    // Çoklu süreç: aynı bayi için aynı anda pompa (kampanya + toplu + hatırlatma + gönderim)
    $n=0; $t=(int)$argv[3];
    for ($i=0;$i<4;$i++) { $r=(new SmsPump($db,$config,'https://klinik.example'))->run($argv[2],$t+$i*130,true); $n+=$r['sent']; }
    echo $n; exit(0);
}
$state=fn()=>json_decode((string)file_get_contents($base.'/__state'),true);
$now=time(); $zone=new DateTimeZone('Europe/Istanbul');
$hourNow=(int)(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('G');
$open=['sendStart'=>sprintf('%02d:00',($hourNow+23)%24),'sendHours'=>8];
$login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$setup=function (string $name,string $phone,string $mail) use ($db,$login,$identity,$now): array {
    (new Installer($db,dirname(__DIR__)))->install($name,$phone,$mail,'Pompa-test-secret-42');
    $l=$login->signIn($phone,'Pompa-test-secret-42','192.0.2.'.random_int(10,200),$now);
    $cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
    $actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $actor['name']='Dr. Pompa';
    return [$cookies,$actor];
};
[$cookies,$actor]=$setup('Pompa Test','05551000441','pompa@example.test');
$partner=$actor['partner_id'];
$appt=(new DateTimeImmutable('@'.($now+5*3600)))->setTimezone($zone);
$vacc=(new DateTimeImmutable('@'.($now+86400)))->setTimezone($zone);
$data=$work->read($cookies,$now); $st=$data['state'];
$st->preferences=(object)array_merge((array)($st->preferences??[]),['clinic'=>'Pompa Veteriner','phone'=>'0222 333 44 55',
  'customerReminder_appointments_mode'=>'auto','customerReminder_appointments_schedule'=>'24','customerReminder_appointments_sms'=>'Evet','customerReminder_appointments_whatsapp'=>'Hayır',
  'customerReminder_followups_mode'=>'auto','customerReminder_followups_schedule'=>'48','customerReminder_followups_sms'=>'Evet','customerReminder_followups_whatsapp'=>'Hayır']);
// 1000 onaysız müşteri (kampanya) + izinli 20 müşteri (hatırlatma, hoş geldin, toplu mesaj)
$st->clients=[];
for ($i=0;$i<1000;$i++) $st->clients[]=(object)['id'=>'k'.$i,'branch'=>'merkez','name'=>'Kampanya Sahibi '.$i,'phone'=>sprintf('0532%07d',2000000+$i),'sms'=>'Yok','whatsapp'=>'Yok'];
for ($i=0;$i<20;$i++) $st->clients[]=(object)['id'=>'v'.$i,'branch'=>'merkez','name'=>'İzinli Sahip '.$i,'phone'=>sprintf('0543%07d',3000000+$i),'sms'=>'Var','whatsapp'=>'Var'];
$st->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Pamuk','owner'=>'v0','species'=>'Kedi'],(object)['id'=>'p2','branch'=>'merkez','name'=>'Karabaş','owner'=>'v1','species'=>'Köpek']];
$st->appointments=[(object)['id'=>'a1','branch'=>'merkez','patient'=>'p1','client'=>'v0','date'=>$appt->format('Y-m-d'),'time'=>$appt->format('H:i'),'status'=>'Planlandı','service'=>'Muayene']];
$st->followups=[(object)['id'=>'f1','branch'=>'merkez','patient'=>'p2','client'=>'v1','date'=>$vacc->format('Y-m-d'),'kind'=>'Aşı','status'=>'Planlandı','title'=>'Kuduz']];
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$st]);
$sp=new SmsProvider($db); $addon=new AddonPackages($db); $gw=new PhoneGateway($db);
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
ok($sp->ready(),'Netgsm hazır değil');
$addon->add($partner,'vsms',6000,'Paket','grant:pompa',$now);
// Klinik daha önce telefonla çalışırken "günde en fazla SMS" 40 yapılmış; sonra VetZimo SMS'e geçilmiş.
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>40,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
ok($gw->smsVia($partner)==='netgsm','Yol VetZimo SMS olmadı');
$credit0=$addon->balance($partner,'vsms');

// ── 1) KVKK kampanyası 1000 kişi: kayıtta ilk parti, sonra zamanlanmış görev olmadan pompa ile devam
$campaign=new PermitCampaign($db,'https://klinik.example');
$campaign->save($actor,(object)['active'=>true,'sms'=>true,'whatsapp'=>false,'dailyLimit'=>1000,'sendStart'=>'00:00','sendEnd'=>'23:59'],$now);
$kv=fn(string $w)=>(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source='bulk' AND source_ref LIKE 'kvkk:%' AND $w")->fetchColumn();
$first=$kv("1=1");
ok($first>40,'Kampanya ilk partisi 40\'ta kaldı: '.$first);
$pump=new SmsPump($db,$config,'https://klinik.example');
$r=$pump->run($partner,$now+1);
// Spam koruması: toplu/kampanya mesajları dakikada en çok BULK_PER_MINUTE gider; hatırlatmalar sınırsız ve beklemeden gider.
ok($r['ran'] && $kv("status IN ('sent','unknown','claimed')")===SmsProvider::BULK_PER_MINUTE && $r['sent']>=SmsProvider::BULK_PER_MINUTE,'Pompa ilk çalışmada spam hızıyla göndermedi: '.json_encode($r).' / '.$kv("status IN ('sent','unknown','claimed')"));
ok($pump->run($partner,$now+2)['ran']===false,'Pompa dakikada birden fazla çalıştı');

// ── 2) Çoklu süreç: 4 süreç aynı anda pompa çalıştırır (kampanya + gönderim + hatırlatma)
$t=$now+200; $procs=[];
for ($i=0;$i<4;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'work',$partner,(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pp,null,null)?:null;
foreach ($procs as $p) if ($p) proc_close($p);
// Kalanlar: sırayla, kampanya bitene kadar (her tur kaldığı yerden)
// Geçersiz numaralar (failed) da işlenmiş sayılır; yoksa döngü gece yarısına göre 400 tur dönüp pompa saatini ileri taşır.
for ($i=0;$i<400 && ($kv("status IN ('sent','unknown','claimed','failed')")<1000 || $kv("status='queued'")>0);$i++) $pump->run($partner,$t+800+$i*61,true);
// Hız sınırı hiçbir dakikada/saatte aşılmadı (4 süreç aynı anda çalışırken de)
$cl=array_map('intval',$db->query("SELECT claimed_at FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND via='netgsm' AND priority>1 AND claimed_at>0 ORDER BY claimed_at")->fetchAll(PDO::FETCH_COLUMN));
$maxM=0;$maxH=0; foreach ($cl as $a0) { $maxM=max($maxM,count(array_filter($cl,fn($x)=>$x>=$a0&&$x<$a0+60))); $maxH=max($maxH,count(array_filter($cl,fn($x)=>$x>=$a0&&$x<$a0+3600))); }
ok($maxM<=SmsProvider::BULK_PER_MINUTE && $maxH<=SmsProvider::BULK_PER_HOUR,"Toplu gönderim hızı aşıldı: dakikada $maxM, saatte $maxH");
// Sahte Netgsm sonu 99 olan numarayı "geçersiz numara" sayar (1000 kişiden 10'u): onlar başarısız kapanır, kredisi iade edilir.
$sentK=$kv("status='sent'"); $failK=$kv("status='failed'");
// Yavaş (spam korumalı) gönderim gece yarısını geçebilir: ertesi gün yeni günlük hakla kalan izinsiz kişilere de gider.
$logged=(int)$db->query("SELECT COUNT(*) FROM clinic_permit_campaign_log WHERE partner_id=".$db->quote($partner))->fetchColumn();
$midnight=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Istanbul'))->setTime(0,0)->modify('+1 day')->getTimestamp();
$day1=(int)$db->query("SELECT COUNT(*) FROM clinic_permit_campaign_log WHERE partner_id=".$db->quote($partner)." AND sent_at<".$midnight)->fetchColumn();
ok($failK===10 && $sentK+$failK===$logged && $kv("status='queued'")===0 && $logged>=1000 && $logged<=1020 && $day1<=1000,'Kampanya 1000 kişiye tamamlanmadı: '.$sentK.' gönderildi, '.$failK.' geçersiz, '.$kv("status='queued'").' bekliyor, kayıt '.$logged.', ilk gün '.$day1);
$mock=$state()['sent']??[];
$kvTo=array_column(array_filter($mock,fn($m)=>str_contains((string)$m['text'],'/o/')),'to');
ok(count($kvTo)===$sentK && count(array_unique($kvTo))===$sentK,'Kampanya mesajı bir kişiye iki kez gitti ya da eksik: '.count($kvTo).'/'.count(array_unique($kvTo)));
// Kredi: gönderilenlerin parçaları kadar düşer, çift düşüm yok
$units=(int)$db->query("SELECT COALESCE(SUM(units),0) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND via='netgsm' AND status IN ('sent','queued','claimed','unknown')")->fetchColumn();
ok($credit0-$addon->balance($partner,'vsms')===$units,'Kredi düşümü gönderilen parçalarla eşleşmiyor: '.($credit0-$addon->balance($partner,'vsms')).' / '.$units);

// ── 3) Hatırlatmalar (randevu + aşı) zamanlanmış görev olmadan VetZimo'dan gitti
$rem=$db->query("SELECT via,status FROM phone_outbox WHERE source='reminder' AND partner_id=".$db->quote($partner))->fetchAll(PDO::FETCH_ASSOC);
ok(count($rem)===2 && !array_filter($rem,fn($x)=>$x['via']!=='netgsm' || $x['status']!=='sent'),'Randevu/aşı hatırlatması pompayla gitmedi: '.json_encode($rem));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_appointment_reminder")->fetchColumn()===2,'Hatırlatma çift kaydedildi');

// ── 4) Hoş geldin SMS'i (yeni kayıt): hemen kuyruğa girer, pompa gönderir
$w=$identity->customerPassword($actor,'v5',(object)['welcomeSms'=>true],$now+19000,$config);
ok(($w['sms']??'')==='queued','Hoş geldin SMS\'i kuyruğa girmedi: '.json_encode($w));
$pump->run($partner,$now+19100,true);
$wr=$db->query("SELECT status,error,via,not_before,expires_at,priority FROM phone_outbox WHERE source='manual' AND source_ref LIKE 'welcome:v5:%'")->fetch(PDO::FETCH_ASSOC);
ok(($wr['status']??'')==='sent','Hoş geldin SMS\'i gitmedi: '.json_encode($wr));

// ── 5) Toplu mesaj: gönderim isteğinde kuyruğa girer (zamanlanmış görev beklenmez); "günde en fazla SMS" sınırı korunur
$bulk=new BulkClinicMessages($db,$config);
$send=function (array $ids,string $req) use ($bulk,$actor,$now) {
    $in=['branchId'=>'merkez','channel'=>'sms','message'=>'Sayın {sahip}, klinik duyurusu.','iysfilter'=>'0'];
    $pre=$bulk->bulk($actor,(object)($in+['targets'=>array_map(fn($c)=>(object)['client'=>$c,'patient'=>'','vaccine'=>''],$ids)]),true);
    $ready=array_values(array_filter($pre['results'],fn($x)=>$x['status']==='ready'));
    ok(($pre['pace']['perMinute']??0)===SmsProvider::BULK_PER_MINUTE && ($pre['tips']??null)===[],'Önizlemede spam koruması bilgisi/uyarıları yanlış: '.json_encode([$pre['pace']??null,$pre['tips']??null]));
    $warn=$bulk->bulk($actor,(object)(['branchId'=>'merkez','channel'=>'sms','message'=>'Kampanya · indirim www.ornek.com','iysfilter'=>'0','targets'=>[(object)['client'=>$ids[0],'patient'=>'','vaccine'=>'']]]),true);
    ok(array_values(array_intersect(['cleaned','link','promo','personal'],$warn['tips']??[]))===['cleaned','link','promo','personal'] && !in_array('unicode',$warn['tips']??[],true),'Riskli metin uyarıları çıkmadı: '.json_encode($warn['tips']??null));
    ok(count($ready)===count($ids),'Toplu önizleme eksik: '.json_encode(array_column($pre['results'],'reason')));
    return $bulk->bulk($actor,(object)($in+['requestId'=>$req,'confirm'=>true,'targets'=>array_map(fn($x)=>(object)['client'=>$x['client'],'patient'=>'','vaccine'=>'','proof'=>$x['proof']],$ready)]),false)['results'];
};
$res=$send(['v6','v7','v8','v9','v10','v11','v12','v13'],'pompa-toplu-istek-0001');
ok(!array_filter($res,fn($x)=>$x['status']!=='accepted'),'Toplu mesaj gönderim isteğinde kuyruğa girmedi: '.json_encode(array_column($res,'status')));
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND source_ref NOT LIKE 'kvkk:%' AND partner_id=".$db->quote($partner))->fetchColumn()===8,'Toplu mesajlar gönderim kuyruğunda değil');
$pump->run($partner,$now+19300,true);
$nonK=fn(string $w)=>(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND source_ref NOT LIKE 'kvkk:%' AND partner_id=".$db->quote($partner)." AND $w")->fetchColumn();
ok($nonK("status='sent'")===8,'Toplu mesajlar gitmedi: '.$nonK("status='sent'"));
// Sınır, bugün gidenlerin 2 fazlasına indirilir (spam korumalı yavaş kampanya gece yarısını geçebildiği için "bugün" sayısı ölçülür):
// yeni 8 mesajdan yalnız 2'si gider, 6'sı yarına bekler
$dayS=(new DateTimeImmutable('@'.($now+19500)))->setTimezone($zone)->setTime(0,0)->getTimestamp();
$usedToday=(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND channel='sms' AND priority>0 AND NOT (source='bulk' AND source_ref LIKE 'kvkk:%') AND status IN ('claimed','sent','unknown') AND COALESCE(claimed_at,done_at)>=".$dayS)->fetchColumn();
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>$usedToday+2,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
$send(['v14','v15','v16','v17','v18','v19','v2','v3'],'pompa-toplu-istek-0002');
$pump->run($partner,$now+19500,true);
ok($nonK("status='sent'")===10 && $nonK("status='queued'")===6,'Toplu mesajda günlük SMS sınırı korunmadı: gönderilen '.$nonK("status='sent'").', bekleyen '.$nonK("status='queued'"));

// ── 6) Aynı klinik telefon hattına geçer: yeni randevunun hatırlatması pompayla telefon kuyruğuna girer (VetZimo'ya gitmez)
$t6=$now+19700; $appt2=(new DateTimeImmutable('@'.($t6+5*3600)))->setTimezone($zone);
$d2=$work->read($cookies,$t6); $s2=$d2['state'];
$s2->patients[]=(object)['id'=>'p3','branch'=>'merkez','name'=>'Boncuk','owner'=>'v4','species'=>'Kedi'];
$s2->appointments[]=(object)['id'=>'a2','branch'=>'merkez','patient'=>'p3','client'=>'v4','date'=>$appt2->format('Y-m-d'),'time'=>$appt2->format('H:i'),'status'=>'Planlandı','service'=>'Muayene'];
$api->save($cookies,$actor['membership_id'],$t6,(object)['revision'=>$d2['revision'],'state'=>$s2]);
$code=$gw->pair($actor,$t6)['code']; $gw->agentPair($code,'Redmi','1.6.0','Termux',$t6);
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'phone','smsPerDay'=>200,'smsInterval'=>60,'smsAscii'=>false]+$open),$t6);
ok($gw->smsVia($partner)==='','Telefon hattı seçimi geçerli değil');
$netBefore=(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND via='netgsm' AND status='sent'")->fetchColumn();
$pump->run($partner,$t6+10,true);
$h=$db->query("SELECT via,status FROM phone_outbox WHERE source='reminder' AND via='' AND partner_id=".$db->quote($partner))->fetchAll(PDO::FETCH_ASSOC);
$allR=$db->query("SELECT source_ref,via,status FROM phone_outbox WHERE source='reminder'")->fetchAll(PDO::FETCH_ASSOC);
ok(count($h)===1 && $h[0]['via']==='' && $h[0]['status']==='queued','Telefon hattı yolunda hatırlatma telefon kuyruğuna girmedi: '.json_encode($allR));
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND via='netgsm' AND status='sent'")->fetchColumn()===$netBefore,'Telefon hattına geçtikten sonra VetZimo SMS gönderildi');

// ── 7) Zamanlanmış görevin alt görevleri arka planda: 4 sn süren alt görev ana görevi bekletmez
$root=sys_get_temp_dir().'/vz-pump-'.bin2hex(random_bytes(4)); mkdir($root.'/bin',0700,true);
$mark=$root.'/ran.txt';
file_put_contents($root.'/bin/api-webhooks.php','<?php sleep(4); file_put_contents('.var_export($mark,true).',"ok");');
$db->exec('CREATE TABLE IF NOT EXISTS cron_heartbeat (job VARCHAR(60) NOT NULL PRIMARY KEY, started_at INT UNSIGNED NOT NULL, finished_at INT UNSIGNED NULL, seconds DECIMAL(10,2) NULL, status VARCHAR(12) NOT NULL, runs INT UNSIGNED NOT NULL DEFAULT 0, failures INT UNSIGNED NOT NULL DEFAULT 0, last_error VARCHAR(255) NULL)');
$t0=microtime(true); CronGuard::runDailyJobs($db,$root,$now); $took=microtime(true)-$t0;
ok($took<2,'Alt görev ana görevi bekletti: '.round($took,2).' sn');
for ($i=0;$i<80 && !is_file($mark);$i++) usleep(100000);
ok(is_file($mark),'Arka planda başlatılan alt görev çalışmadı');
@unlink($mark); @unlink($root.'/bin/api-webhooks.php'); @rmdir($root.'/bin'); @rmdir($root);

// ── 8) Durum ekranı: otomatik gönderimin son çalışması görünür
$last=SmsPump::lastRun($db,$partner);
ok(($last['pump']??0)>0,'Otomatik gönderim son çalışma zamanı yok');
echo "sms-pump: tamam (kampanya 1000 kişi: 990 gitti + 10 geçersiz numara, hatırlatma 2, hoş geldin 1, toplu 10+6 bekleyen, telefon hattı, arka plan görev)\n";
