<?php
declare(strict_types=1);
// VetZimo SMS'e geçiş: telefon kuyruğundaki SMS'ler VetZimo'ya taşınır ve gider; otomatik hatırlatmalar (randevu, aşı)
// geçişten sonra Netgsm'den gider; kredi yetmediğinde hatırlatma kalıcı "reddedildi" olmaz, kredi gelince gider.
// Kapsam: hediye/satın alınan kredi gelince otomatik yol değişimi (ayar kaydedilmeden), açık seçim, kredi yetmezliği,
// süresi dolan kayıt, telefon hattının bozulmaması, bayi izolasyonu ve çoklu süreçle eşzamanlı onarım + gönderim
// (çift kredi düşümü ve çift gönderim olmaz).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,PhoneGateway,OmniInbox,AppointmentReminders,Commerce,SmsProvider,AddonPackages};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
if (($argv[1] ?? '')==='work') {
    // Çoklu süreç: aynı anda kuyruk onarımı + gönderim + hatırlatma çalıştırma
    $sp=new SmsProvider($db); $n=0;
    for ($i=0;$i<4;$i++) { $sp->heal(time()); $n+=$sp->dispatch(time(),100); (new AppointmentReminders($db))->run([],time()); }
    echo $n; exit(0);
}
$state=fn()=>json_decode((string)file_get_contents($base.'/__state'),true);

(new Installer($db,dirname(__DIR__)))->install('Gecis Test','05551000336','gecis@example.test','Gecis-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000336','Gecis-test-secret-42','192.0.2.151',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $actor['name']='Dr. Ayşe';
$partner=$actor['partner_id'];
$zone=new DateTimeZone('Europe/Istanbul');
$appt=(new DateTimeImmutable('@'.($now+5*3600)))->setTimezone($zone);
$vacc=(new DateTimeImmutable('@'.($now+86400)))->setTimezone($zone);
$data=$work->read($cookies,$now); $st=$data['state'];
$st->preferences=(object)array_merge((array)($st->preferences??[]),['customerReminder_appointments_mode'=>'auto','customerReminder_appointments_schedule'=>'24','customerReminder_appointments_sms'=>'Evet','customerReminder_appointments_whatsapp'=>'Hayır',
  'customerReminder_followups_mode'=>'auto','customerReminder_followups_schedule'=>'48','customerReminder_followups_sms'=>'Evet','customerReminder_followups_whatsapp'=>'Hayır']);
$st->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Yılmaz','phone'=>'0532 111 22 33','sms'=>'Var','whatsapp'=>'Var'],
  (object)['id'=>'c2','branch'=>'merkez','name'=>'Cem Er','phone'=>'05443334455','sms'=>'Var','whatsapp'=>'Var']];
$st->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Pamuk','owner'=>'c1','species'=>'Kedi'],(object)['id'=>'p2','branch'=>'merkez','name'=>'Karabaş','owner'=>'c2','species'=>'Köpek']];
$st->appointments=[(object)['id'=>'a1','branch'=>'merkez','patient'=>'p1','client'=>'c1','date'=>$appt->format('Y-m-d'),'time'=>$appt->format('H:i'),'status'=>'Planlandı','service'=>'Muayene']];
$st->followups=[(object)['id'=>'f1','branch'=>'merkez','patient'=>'p2','client'=>'c2','date'=>$vacc->format('Y-m-d'),'kind'=>'Aşı','status'=>'Planlandı','title'=>'Kuduz']];
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$st]);
$gw=new PhoneGateway($db); $inbox=new OmniInbox($db,$key,'https://klinik.example'); $sp=new SmsProvider($db); $addon=new AddonPackages($db);
$hourNow=(int)(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('G');
$open=['sendStart'=>sprintf('%02d:00',($hourNow+23)%24),'sendHours'=>3];
$credit=fn()=>$addon->balance($partner,'vsms');
$row=fn(int $id)=>$db->query('SELECT * FROM phone_outbox WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
$rems=fn()=>$db->query("SELECT * FROM phone_outbox WHERE source='reminder' AND channel='sms' AND partner_id=".$db->quote($partner)." ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
ok($sp->ready(),'Netgsm hazır değil');

// ── 1) Klinik telefon hattıyla çalışıyor (yolu kendisi seçmemiş, kredisi yok, telefon eşleşmiş): hatırlatmalar telefona
$code=$gw->pair($actor,$now)['code']; $token=$gw->agentPair($code,'Redmi','1.6.0','Termux',$now)['token']; $device=$gw->agentAuth('Bearer '.$token);
$db->prepare('INSERT INTO phone_gateway (partner_id,settings,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE settings=VALUES(settings)')
  ->execute([$partner,json_encode(['sms'=>true,'smsPerDay'=>200,'smsInterval'=>60,'smsAscii'=>false]+$open),$now]);
ok($gw->smsVia($partner)==='','Kredisiz telefonlu klinik telefon hattında değil');
$stats=(new AppointmentReminders($db))->run([],$now);
$r=$rems();
ok(count($r)===2 && !array_filter($r,fn($x)=>$x['via']!==''),'Hatırlatmalar telefon kuyruğuna girmedi: '.json_encode(array_column($r,'via')));
$manual=$gw->enqueue($partner,'sms','05321112244','Telefonda bekleyen mesaj','manual','note:wait',1,$now);
// Telefon hattı bozulmamalı: telefon işi alır
$job=$gw->sync($device,(object)['version'=>'1.6.0'],$now+1,$inbox)['jobs'];
ok(count($job)===1,'Telefon hattı işi vermedi');
$claimedId=(int)$job[0]['id'];
$gw->sync($device,(object)['version'=>'1.6.0','results'=>[(object)['id'=>$claimedId,'status'=>'sent']]],$now+2,$inbox);
ok($row($claimedId)['status']==='sent','Telefon sonucu kaydedilmedi');
$waiting=array_values(array_filter(array_merge($rems(),[$row($manual)]),fn($x)=>$x['status']==='queued'));
ok(count($waiting)===2,'Telefonda bekleyen 2 mesaj olmalıydı: '.count($waiting));

// ── 2) Hediye/satın alınan VetZimo SMS kredisi gelir (ayar kaydedilmeden yol VetZimo olur): bekleyenler taşınır ve gider
$addon->add($partner,'vsms',20,'Hediye SMS','grant:test-gecis',$now);
ok($gw->smsVia($partner)==='netgsm','Kredi gelince yol VetZimo olmadı');
$sp->heal($now);
foreach ($waiting as $w) ok($row((int)$w['id'])['via']==='netgsm','Telefonda bekleyen mesaj VetZimo\'ya taşınmadı: '.$w['id']);
ok($credit()===18,'Taşınan mesajların kredisi ayrılmadı: '.$credit());
$sp->heal($now); ok($credit()===18,'İkinci onarımda kredi tekrar düştü');
$sent0=count($state()['sent']??[]);
$sp->dispatch($now,50);
foreach ($waiting as $w) ok($row((int)$w['id'])['status']==='sent','Taşınan mesaj Netgsm\'den gitmedi: '.$w['id']);
ok(count($state()['sent'])===$sent0+2,'Netgsm\'e giden sayı yanlış');
// Telefon artık SMS almaz
ok($gw->sync($device,(object)['version'=>'1.6.0'],$now+3,$inbox)['jobs']===[],'VetZimo yolundayken telefona SMS verildi');

// ── 3) Ayarlardan VetZimo açıkça seçilir: önceki yol zaten VetZimo olsa da telefonda kalan mesaj taşınır
$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via) VALUES (?,'sms','+905321112288','Takılı kalan','manual','note:stuck',1,?,'')")->execute([$partner,$now]);
$stuck=(int)$db->lastInsertId();
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>200,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
ok($row($stuck)['via']==='netgsm' && $credit()===17,'Açık seçimde telefonda kalan mesaj taşınmadı');
$sp->dispatch($now,50); ok($row($stuck)['status']==='sent','Taşınan mesaj gitmedi');

// ── 4) Yeni hatırlatmalar (randevu + aşı) VetZimo'dan gider
$db->exec("DELETE FROM clinic_appointment_reminder"); $db->exec("DELETE FROM phone_outbox WHERE source='reminder'");
$stats=(new AppointmentReminders($db))->run([],$now);
$r=$rems();
ok(count($r)===2 && !array_filter($r,fn($x)=>$x['via']!=='netgsm'),'Yeni hatırlatmalar VetZimo kuyruğuna girmedi');
$sp->dispatch($now,50);
ok(!array_filter($rems(),fn($x)=>$x['status']!=='sent'),'Randevu/aşı hatırlatması Netgsm\'den gitmedi');

// ── 5) Kredi biter: hatırlatma kalıcı reddedilmez; kredi gelince bir sonraki çalışmada gider
// (aynı randevular yeniden kullanılır: önceki hatırlatmaların kuyruk, kayıt ve kredi izleri temizlenir)
$db->exec("DELETE FROM clinic_appointment_reminder"); $db->exec("DELETE FROM phone_outbox WHERE source='reminder'"); $db->exec("DELETE FROM clinic_addon_ledger WHERE ref LIKE 'use:nsms:reminder:%'");
$addon->add($partner,'vsms',-$credit(),'Sıfırla','grant:sifir',$now);
ok($credit()===0,'Kredi sıfırlanmadı');
$stats=(new AppointmentReminders($db))->run([],$now);
ok($rems()===[] && (int)$db->query("SELECT COUNT(*) FROM clinic_appointment_reminder WHERE status='rejected'")->fetchColumn()===0,'Kredisiz hatırlatma kalıcı reddedildi');
$addon->add($partner,'vsms',10,'Paket','grant:paket',$now);
$stats=(new AppointmentReminders($db))->run([],$now);
ok(count($rems())===2 && $credit()===8,'Kredi gelince hatırlatma kuyruğa girmedi');
$sp->dispatch($now,50);
ok(!array_filter($rems(),fn($x)=>$x['status']!=='sent'),'Kredi sonrası hatırlatma gitmedi');

// ── 6) Kredi yetmezken açık seçimli klinikte telefondaki mesaj iptal edilmez, beklemede kalır; kredi gelince taşınır
$addon->add($partner,'vsms',-$credit(),'Sıfırla','grant:sifir2',$now);
$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via,expires_at) VALUES (?,'sms','+905321112277','Kredi bekliyor','manual','note:nocredit',1,?,'',?)")->execute([$partner,$now,$now+86400]);
$nc=(int)$db->lastInsertId();
$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via,expires_at) VALUES (?,'sms','+905321112266','Süresi geçmiş','manual','note:old',1,?,'',?)")->execute([$partner,$now-7200,$now-60]);
$old=(int)$db->lastInsertId();
$sp->heal($now);
ok($row($nc)['status']==='queued' && $row($nc)['via']==='','Kredisiz bekleyen mesaj iptal edildi veya taşındı');
ok($row($old)['status']==='expired','Süresi geçmiş telefon mesajı kapatılmadı');
$addon->add($partner,'vsms',5,'Paket','grant:paket2',$now);
$sp->heal($now);
ok($row($nc)['via']==='netgsm' && $credit()===4,'Kredi gelince bekleyen mesaj taşınmadı');

// ── 7) Bayi izolasyonu: telefon hattındaki başka bayinin kuyruğu dokunulmaz
$other='bayi-diger-'.bin2hex(random_bytes(3));
$db->prepare('INSERT INTO phone_gateway (partner_id,settings,updated_at) VALUES (?,?,?)')->execute([$other,json_encode(['sms'=>true,'smsVia'=>'phone','smsViaSet'=>true]+$open),$now]);
$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via) VALUES (?,'sms','+905321112255','Diğer bayi','manual','note:other',1,?,'')")->execute([$other,$now]);
$oid=(int)$db->lastInsertId();
$sp->heal($now);
ok($row($oid)['via']==='' && $row($oid)['status']==='queued','Telefon hattındaki başka bayinin mesajı taşındı');

// ── 8) Çoklu süreç: telefonda bekleyen 30 mesaj; 6 süreç aynı anda onarım + gönderim. Her mesaj bir kez gider, kredi bir kez düşer.
$addon->add($partner,'vsms',100-$credit(),'Paket','grant:paket3',$now);
$ins=$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via) VALUES (?,'sms',?,?,'manual',?,1,?,'')");
for($i=0;$i<30;$i++) $ins->execute([$partner,'+90532600'.sprintf('%04d',$i),'Toplu bekleyen '.$i,'par:'.$i,$now]);
$sentBefore=count($state()['sent']);
$procs=[];
for($i=0;$i<6;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'work'],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
$errs='';
foreach($procs as $i=>$p){ stream_get_contents($pipes[$i][1]); $errs.=stream_get_contents($pipes[$i][2]); ok(proc_close($p)===0,'İşçi süreç hata verdi: '.$errs); }
$sp->dispatch(time(),100);
$par=$db->query("SELECT status,via,COUNT(*) c FROM phone_outbox WHERE source_ref LIKE 'par:%' GROUP BY status,via")->fetchAll(PDO::FETCH_ASSOC);
ok(count($par)===1 && $par[0]['status']==='sent' && $par[0]['via']==='netgsm' && (int)$par[0]['c']===30,'Çoklu süreçte mesajlar tam gitmedi: '.json_encode($par));
$texts=array_column(array_slice($state()['sent'],$sentBefore),'text');
$parTexts=array_filter($texts,fn($t)=>str_starts_with($t,'Toplu bekleyen'));
ok(count($parTexts)===30 && count(array_unique($parTexts))===30,'Çift gönderim veya eksik: '.count($parTexts));
ok($credit()===100-30,'Çoklu süreçte kredi yanlış düştü: '.$credit());
ok($row($oid)['via']==='' && $row($oid)['status']==='queued','Çoklu süreçte başka bayinin kuyruğu değişti');
echo "sms-switch-queue: tamam\n";
