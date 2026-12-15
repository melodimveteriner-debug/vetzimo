<?php
declare(strict_types=1);
// Sunucu saati: otomatik mesajlar HİÇBİR kliniğin bilgisayarı / açık tarayıcısı olmadan yürür (binlerce bayi için sunucu tabanlı).
//  1) Aynı anda gelen 12 istekten yalnız biri o dakikanın sırasını alır (sunucu başına dakikada tek başlatma).
//  2) Arka plan yolu: görev ayrı süreç olarak başlar, istek beklemez; görev çalışırken / yeni çalışmışken tekrar başlatılmaz.
//  3) Kendi kendini onarma: başlatılan süreç hiç çalışmadıysa bir sonraki dakikada aynı iş istek içinde (yedek yol) yapılır.
//  4) Yedek yolda (klinik uygulaması hiç açılmadan) VetZimo SMS: randevu + aşı hatırlatması, hoş geldin, toplu mesaj ve
//     300 kişilik KVKK kampanyası gider; yol telefon hattına çevrilince bekleyenler telefona geçer, yeni hatırlatma telefon
//     kuyruğuna girer; VetZimo'ya geri dönülünce kalan her mesaj kaldığı yerden bir kez gider (çift gönderim yok).
//  5) Bayiler arasında sıra: en uzun süredir işlenmeyen bayi önce gelir (binlerce bayide kimse unutulmaz).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,PhoneGateway,Commerce,SmsProvider,AddonPackages,BulkClinicMessages,PermitCampaign,SmsPump,ServerTick,CronGuard};
require __DIR__.'/bootstrap.php';
foreach (['SmsPump','ServerTick','CronGuard','BulkClinicMessages','PermitCampaign','Notifications'] as $c) require_once dirname(__DIR__).'/src/'.$c.'.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
$config=['rateSecret'=>str_repeat('r',32),'encryptionKey'=>$key,'origin'=>'https://klinik.example','appointmentReminderConnections'=>[]];
if (($argv[1] ?? '')==='claim') { echo (new ServerTick($db,dirname(__DIR__),$config,'https://klinik.example'))->claim((int)$argv[2]) ? '1' : '0'; exit(0); }
$now=time(); $zone=new DateTimeZone('Europe/Istanbul');
$hourNow=(int)(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('G');
$open=['sendStart'=>sprintf('%02d:00',($hourNow+23)%24),'sendHours'=>8];
$login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
(new Installer($db,dirname(__DIR__)))->install('Saat Test','05551000663','saat@example.test','Saat-test-secret-42');
$db->exec('CREATE TABLE IF NOT EXISTS cron_heartbeat (job VARCHAR(60) NOT NULL PRIMARY KEY, started_at INT UNSIGNED NOT NULL, finished_at INT UNSIGNED NULL, seconds DECIMAL(10,2) NULL, status VARCHAR(12) NOT NULL, runs INT UNSIGNED NOT NULL DEFAULT 0, failures INT UNSIGNED NOT NULL DEFAULT 0, last_error VARCHAR(255) NULL) ENGINE=InnoDB');
$l=$login->signIn('05551000663','Saat-test-secret-42','192.0.2.'.random_int(10,200),$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $actor['name']='Dr. Saat';
$partner=$actor['partner_id'];
$appt=(new DateTimeImmutable('@'.($now+5*3600)))->setTimezone($zone);
$vacc=(new DateTimeImmutable('@'.($now+86400)))->setTimezone($zone);
$data=$work->read($cookies,$now); $st=$data['state'];
$st->preferences=(object)array_merge((array)($st->preferences??[]),['clinic'=>'Saat Veteriner','phone'=>'0222 333 44 55',
  'customerReminder_appointments_mode'=>'auto','customerReminder_appointments_schedule'=>'24','customerReminder_appointments_sms'=>'Evet','customerReminder_appointments_whatsapp'=>'Hayır',
  'customerReminder_followups_mode'=>'auto','customerReminder_followups_schedule'=>'48','customerReminder_followups_sms'=>'Evet','customerReminder_followups_whatsapp'=>'Hayır']);
$st->clients=[];
for ($i=0;$i<300;$i++) $st->clients[]=(object)['id'=>'k'.$i,'branch'=>'merkez','name'=>'Kampanya Sahibi '.$i,'phone'=>sprintf('0532%07d',2100000+$i),'sms'=>'Yok','whatsapp'=>'Yok'];
for ($i=0;$i<12;$i++) $st->clients[]=(object)['id'=>'v'.$i,'branch'=>'merkez','name'=>'İzinli Sahip '.$i,'phone'=>sprintf('0543%07d',3100000+$i),'sms'=>'Var','whatsapp'=>'Var'];
$st->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Pamuk','owner'=>'v0','species'=>'Kedi'],(object)['id'=>'p2','branch'=>'merkez','name'=>'Karabaş','owner'=>'v1','species'=>'Köpek']];
$st->appointments=[(object)['id'=>'a1','branch'=>'merkez','patient'=>'p1','client'=>'v0','date'=>$appt->format('Y-m-d'),'time'=>$appt->format('H:i'),'status'=>'Planlandı','service'=>'Muayene']];
$st->followups=[(object)['id'=>'f1','branch'=>'merkez','patient'=>'p2','client'=>'v1','date'=>$vacc->format('Y-m-d'),'kind'=>'Aşı','status'=>'Planlandı','title'=>'Kuduz']];
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$st]);
$sp=new SmsProvider($db); $gw=new PhoneGateway($db);
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
(new AddonPackages($db))->add($partner,'vsms',6000,'Paket','grant:saat',$now);
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
ok($gw->smsVia($partner)==='netgsm','Yol VetZimo SMS olmadı');
$tick=new ServerTick($db,dirname(__DIR__),$config,'https://klinik.example');
$count=fn(string $w)=>(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND $w")->fetchColumn();

// ── 1) 12 eşzamanlı istek: dakikanın sırasını yalnız biri alır
$T=$now+10; $procs=[]; $pipes=[];
for ($i=0;$i<12;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'claim',(string)$T],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,null);
$wins=0; foreach ($procs as $i=>$p) { $wins+=(int)stream_get_contents($pipes[$i][1]); fclose($pipes[$i][1]); fclose($pipes[$i][2]); proc_close($p); }
ok($wins===1,"Aynı dakikada sunucu saatini $wins istek aldı (1 olmalı)");
ok(!$tick->claim($T+30),'Dakika dolmadan ikinci başlatma oldu');
ok($tick->claim($T+61),'Dakika dolunca sıra alınamadı');

// ── 2) Klinik uygulaması HİÇ açılmadan (SmsPump::schedule çağrılmadan) yedek yolda her şey gider
$campaign=new PermitCampaign($db,'https://klinik.example');
$campaign->save($actor,(object)['active'=>true,'sms'=>true,'whatsapp'=>false,'dailyLimit'=>1000,'sendStart'=>'00:00','sendEnd'=>'23:59'],$now);
$w=$identity->customerPassword($actor,'v5',(object)['welcomeSms'=>true],$now+20,$config);
ok(($w['sms']??'')==='queued','Hoş geldin SMS\'i kuyruğa girmedi');
$bulk=new BulkClinicMessages($db,$config);
$in=['branchId'=>'merkez','channel'=>'sms','message'=>'Sayın {sahip}, klinik duyurusu.','iysfilter'=>'0'];
$pre=$bulk->bulk($actor,(object)($in+['targets'=>array_map(fn($c)=>(object)['client'=>$c,'patient'=>'','vaccine'=>''],['v6','v7','v8','v9'])]),true);
ok(count(array_filter($pre['results'],fn($x)=>$x['status']==='ready'))===4,'Toplu önizleme eksik: '.json_encode(array_column($pre['results'],'reason')));
$bulk->bulk($actor,(object)($in+['requestId'=>'saat-toplu-gonderim-0001','confirm'=>true,'targets'=>array_map(fn($x)=>(object)['client'=>$x['client'],'patient'=>'','vaccine'=>'','proof'=>$x['proof']],array_values(array_filter($pre['results'],fn($x)=>$x['status']==='ready')))]),false);
$r=$tick->tick($now+100,false);
ok($r['mode']==='inline' && $r['partners']===1 && $r['sent']>0,'Yedek yol çalışmadı: '.json_encode($r));
$rem=$db->query("SELECT via,status FROM phone_outbox WHERE source='reminder' AND partner_id=".$db->quote($partner))->fetchAll(PDO::FETCH_ASSOC);
ok(count($rem)===2 && !array_filter($rem,fn($x)=>$x['via']!=='netgsm'||$x['status']!=='sent'),'Randevu/aşı hatırlatması sunucu saatiyle gitmedi: '.json_encode($rem));
ok($count("source='manual' AND source_ref LIKE 'welcome:%' AND status='sent'")===1,'Hoş geldin SMS\'i gitmedi');
ok($count("source='bulk' AND source_ref NOT LIKE 'kvkk:%' AND status='sent'")===4,'Toplu mesaj gitmedi');
$kvSent=$count("source='bulk' AND source_ref LIKE 'kvkk:%' AND status='sent'");
ok($kvSent>0 && $kvSent<300,'Kampanya ilk turda beklenen kadar ilerlemedi: '.$kvSent);

// ── 3) Kampanya sürerken telefon hattına geçiş: bekleyenler telefona geçer, yeni hatırlatma telefon kuyruğuna girer
$t3=$now+400;
$code=$gw->pair($actor,$t3)['code']; $gw->agentPair($code,'Redmi','1.6.0','Termux',$t3);
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'phone','smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>false]+$open),$t3);
ok($gw->smsVia($partner)==='','Telefon hattı seçimi geçerli değil');
$d2=$work->read($cookies,$t3); $s2=$d2['state'];
$s2->appointments[]=(object)['id'=>'a2','branch'=>'merkez','patient'=>'p1','client'=>'v0','date'=>$appt->modify('+1 hour')->format('Y-m-d'),'time'=>$appt->modify('+1 hour')->format('H:i'),'status'=>'Planlandı','service'=>'Kontrol'];
$api->save($cookies,$actor['membership_id'],$t3,(object)['revision'=>$d2['revision'],'state'=>$s2]);
$netBefore=$count("via='netgsm' AND status='sent'");
$tick->tick($t3+100,false);
ok($count("via='netgsm' AND status='queued'")===0,'Telefon hattına geçişte VetZimo kuyruğunda mesaj kaldı');
ok($count("via='netgsm' AND status='sent'")===$netBefore,'Telefon hattına geçtikten sonra VetZimo\'dan mesaj gitti');
ok($count("source='reminder' AND via='' AND status='queued'")===1,'Telefon hattında yeni hatırlatma telefon kuyruğuna girmedi');
ok($count("source='bulk' AND source_ref LIKE 'kvkk:%' AND via='' AND status='queued'")>0,'Kampanyanın bekleyenleri telefon kuyruğuna geçmedi');

// ── 4) VetZimo SMS'e geri dönüş: kalan her mesaj kaldığı yerden bir kez gider
$t4=$now+900;
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>false]+$open),$t4);
for ($i=0;$i<40 && ($count("status='queued'")>0 || $count("source='bulk' AND source_ref LIKE 'kvkk:%'")<300);$i++) $tick->tick($t4+$i*400,false);
ok($count("status='queued'")===0,'Geri dönüşte bekleyen mesaj kaldı: '.$count("status='queued'"));
$kvAll=$count("source='bulk' AND source_ref LIKE 'kvkk:%'");
$kvTo=(int)$db->query("SELECT COUNT(DISTINCT phone) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source='bulk' AND source_ref LIKE 'kvkk:%'")->fetchColumn();
// Süresi dolan (hiç gönderilmemiş) kayıt yeniden kuyruğa alınabilir; ölçüt: her kişiye tam bir kez gerçekten gitti (çift gönderim yok).
$kvDone=(int)$db->query("SELECT COUNT(DISTINCT phone) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source='bulk' AND source_ref LIKE 'kvkk:%' AND status IN ('sent','failed')")->fetchColumn();
$kvTwice=(int)$db->query("SELECT COUNT(*) FROM (SELECT phone FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source='bulk' AND source_ref LIKE 'kvkk:%' AND status IN ('sent','failed','unknown','claimed') GROUP BY phone HAVING COUNT(*)>1) x")->fetchColumn();
$kvOther=$count("source='bulk' AND source_ref LIKE 'kvkk:%' AND status NOT IN ('sent','failed','expired')");
ok($kvTo>=300 && $kvDone===$kvTo && $kvTwice===0 && $kvOther===0,'Kampanya kişi başına bir kez tamamlanmadı: '.$kvAll.' kayıt, '.$kvTo.' kişi, '.$kvDone.' giden, '.$kvTwice.' çift');
ok($count("source='reminder' AND status='sent'")===3,'Hatırlatmaların hepsi gitmedi');
$mock=json_decode((string)file_get_contents($base.'/__state'),true)['sent']??[];
$pairs=array_map(fn($m)=>$m['to'].'|'.$m['text'],$mock);
ok(count($pairs)===count(array_unique($pairs)),'Aynı mesaj aynı kişiye iki kez gitti');

// ── 5) Bayiler arasında sıra: en uzun süredir işlenmeyen önce
$db->prepare('INSERT INTO clinic_send_pump (partner_id,last_run) VALUES (?,?),(?,?) ON DUPLICATE KEY UPDATE last_run=VALUES(last_run)')->execute(['bayi-yeni',$t4-120,'bayi-eski',$t4-90000]);
$db->prepare('INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via,status) VALUES (?,?,?,?,?,?,?,?,?,?),(?,?,?,?,?,?,?,?,?,?)')
   ->execute(['bayi-yeni','sms','+905320000001','x','bulk','sira-1',2,$t4,'netgsm','queued','bayi-eski','sms','+905320000002','y','bulk','sira-2',2,$t4,'netgsm','queued']);
$due=$tick->due($t4+30000);
ok(array_search('bayi-eski',$due,true) < array_search('bayi-yeni',$due,true),'Sıra en eski işlenen bayiden başlamıyor: '.implode(',',$due));
$db->exec("DELETE FROM phone_outbox WHERE source_ref IN ('sira-1','sira-2')");

// ── 6) Arka plan yolu: görev ayrı süreçte başlar, istek beklemez; yeni çalışmışken tekrar başlatılmaz
$root=sys_get_temp_dir().'/vz-tick-'.bin2hex(random_bytes(4)); mkdir($root.'/bin',0700,true);
$mark=$root.'/ran.txt';
file_put_contents($root.'/bin/appointment-reminders.php','<?php sleep(2); $db=new PDO(getenv("VETNET_TEST_DSN"),"root","");'
  .' $db->prepare("REPLACE INTO cron_heartbeat (job,started_at,status) VALUES (\'appointment-reminders\',?,\'ok\')")->execute([time()]); file_put_contents('.var_export($mark,true).',"ok");');
$bg=new ServerTick($db,$root,$config,'https://klinik.example');
$T6=time(); $db->exec("DELETE FROM cron_heartbeat WHERE job='appointment-reminders'");
$t0=microtime(true); $r=$bg->tick($T6); $took=microtime(true)-$t0;
ok($r['mode']==='spawn' && $took<1.5,'Arka plan görevi başlatılmadı ya da istek bekledi: '.json_encode($r).' '.round($took,2).' sn');
for ($i=0;$i<80 && !is_file($mark);$i++) usleep(100000);
ok(is_file($mark),'Arka planda başlatılan görev çalışmadı');
ok($bg->tick(time()+5)['mode']==='cron','Görev yeni çalışmışken tekrar başlatıldı');
$db->exec("UPDATE cron_heartbeat SET status='running',started_at=".(time()-30)." WHERE job='appointment-reminders'");
ok($bg->tick(time()+65)['mode']==='running','Görev çalışırken ikinci kez başlatıldı');

// ── 7) Kendi kendini onarma: başlatılan süreç hiç çalışmıyorsa sonraki dakika yedek yol devreye girer
file_put_contents($root.'/bin/appointment-reminders.php','<?php exit(0);');
$T7=time()+2000;
// Önceki başlatma çalışmıştı (kalp atışı başlatmadan sonra); şimdi görev bozuluyor
$db->exec("UPDATE cron_heartbeat SET status='ok',started_at=".($T7-1000)." WHERE job='appointment-reminders'");
ok($bg->tick($T7)['mode']==='spawn','Bozuk yolda ilk deneme başlatma olmalıydı');
ok($bg->tick($T7+61)['mode']==='inline','Başlatılan görev çalışmadığı halde yedek yola geçilmedi');
ok($bg->tick($T7+122)['mode']==='inline','Bozuk arka plan yolu her dakika yeniden denenmemeli (yedek yol sürmeli)');
ok($bg->tick($T7+122+3600)['mode']==='spawn','Bir saat sonra arka plan yolu yeniden denenmedi');
ok(ServerTick::status($db)['lastRun']>0,'Sunucu saati durumu okunamıyor');
@unlink($mark); @unlink($root.'/bin/appointment-reminders.php'); @rmdir($root.'/bin'); @rmdir($root);

// ── 8) Bağlantı: her istek sunucu saatini çağırır (tek yer, tek kez)
$index=file_get_contents(dirname(__DIR__).'/public/index.php');
ok(substr_count($index,'VetNet\\Cpanel\\ServerTick::kick($db,dirname(__DIR__),$config,(string)$origin);')===1,'index.php sunucu saatini çağırmıyor ya da iki kez çağırıyor');
ok(str_contains(file_get_contents(dirname(__DIR__).'/bin/appointment-reminders.php'),'$p->dispatch(time(), 3000, $seconds)'),'Görevin gönderim turu süre sınırlı değil');
ok(str_contains(file_get_contents(dirname(__DIR__).'/src/ServerTick.php'),"'/vetzimo-saat-'"),'Her istekte veritabanına yazmayı önleyen ön kapı yok');
ok(str_contains(file_get_contents(dirname(__DIR__).'/src/SystemHealth.php'),'Otomatik mesaj sunucu saati'),'Sistem sağlığında sunucu saati satırı yok');
echo "server-tick: tamam (tek istek kazanır, arka plan + yedek yol, klinik açık olmadan hatırlatma/hoş geldin/toplu/kampanya 300, telefon ↔ VetZimo geçişi, sıra)\n";
