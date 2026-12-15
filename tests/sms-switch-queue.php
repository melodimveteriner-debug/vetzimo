<?php
declare(strict_types=1);
// VetZimo SMS'e geçiş: telefon kuyruğundaki SMS'ler VetZimo'ya taşınır ve gider; otomatik hatırlatmalar (randevu, aşı)
// geçişten sonra Netgsm'den gider; kredi yetmediğinde hatırlatma kalıcı "reddedildi" olmaz, kredi gelince gider.
// Kapsam: hediye/satın alınan kredi gelince otomatik yol değişimi (ayar kaydedilmeden), açık seçim, kredi yetmezliği,
// süresi dolan kayıt, telefon hattının bozulmaması, bayi izolasyonu ve çoklu süreçle eşzamanlı onarım + gönderim
// (çift kredi düşümü ve çift gönderim olmaz). Ters yön: telefon hattı seçilince ya da VetZimo SMS kapanınca VetZimo'da bekleyenler
// telefona döner (kredi iade). Aynı kişiye aynı mesaj ikinci kez gitmez (iki yolda da). Kuyruk = gönderim geçmişi (personel dahil).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,PhoneGateway,OmniInbox,AppointmentReminders,Commerce,SmsProvider,AddonPackages,BulkClinicMessages,PermitCampaign};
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
// ── 9) Tekrar gönderim engeli: aynı kişiye aynı metin zaten gittiyse (VetZimo veya telefon) ikinci kayıt gönderilmez, kredi iade
$creditBefore=$credit();
$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via,status,done_at) VALUES (?,'sms','+905327770011','Aşı hatırlatması: Pamuk','reminder','dup:a',1,?,'','sent',?)")->execute([$partner,$now-600,$now-500]);
// Kuyruğa alırken zaten engellenir:
ok($gw->enqueue($partner,'sms','+905327770011','Aşı hatırlatması: Pamuk','reminder','dup:x',1,$now)===(int)$db->query("SELECT id FROM phone_outbox WHERE source_ref='dup:a'")->fetchColumn(),'Kuyruğa alırken kopya engellenmedi');
// Eşzamanlı/yol değişimi sırasında oluşmuş kopya (eski kayıt) gönderim anında yakalanır:
$addon->consumeUnits($partner,'vsms',1,'nsms:reminder:dup:b',$now);
$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via,units,charge) VALUES (?,'sms','+905327770011','Aşı hatırlatması: Pamuk','reminder','dup:b',1,?,'netgsm',1,'nsms:reminder:dup:b')")->execute([$partner,$now]);
$dupA=(int)$db->lastInsertId();
ok($credit()===$creditBefore-1,'Kopya kaydın kredisi ayrılmadı');
$sentNow=count($state()['sent']);
$sp->dispatch($now,50);
ok($row($dupA)['status']==='cancelled' && count($state()['sent'])===$sentNow,'Aynı kişiye aynı mesaj ikinci kez gönderildi (VetZimo)');
ok($credit()===$creditBefore,'Gönderilmeyen kopyanın kredisi iade edilmedi: '.$credit());
// farklı kişi / farklı metin engellenmez
$diff=$gw->enqueue($partner,'sms','+905327770012','Aşı hatırlatması: Pamuk','reminder','dup:c',1,$now);
$sp->dispatch($now,50); ok($row($diff)['status']==='sent','Farklı kişiye giden mesaj engellendi');

// ── 10) Telefon hattı açıkça seçilir: VetZimo'da bekleyenler telefona döner, kredileri iade edilir; telefon onları gönderir
$addon->add($partner,'vsms',50-$credit(),'Paket','grant:paket4',$now);
$closed=['sendStart'=>sprintf('%02d:00',($hourNow+12)%24),'sendHours'=>1];
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>200,'smsInterval'=>60,'smsAscii'=>false]+$closed),$now);
$q1=$gw->enqueue($partner,'sms','+905327770021','Pencere kapalı 1','reminder','back:1',1,$now);
$q2=$gw->enqueue($partner,'sms','+905327770022','Pencere kapalı 2','reminder','back:2',1,$now);
$sp->dispatch($now,50);
ok($row($q1)['status']==='queued' && $row($q1)['via']==='netgsm' && $credit()===48,'Pencere dışı mesaj VetZimo kuyruğunda beklemedi');
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'phone','smsPerDay'=>200,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
ok($row($q1)['via']==='' && $row($q2)['via']==='' && $row($q1)['charge']==='' && $credit()===50,'Telefon hattına dönüşte bekleyenler taşınmadı / kredi iade edilmedi: '.$credit());
$sp->heal($now); $sp->dispatch($now,50); ok($credit()===50 && $row($q1)['via']==='','Telefona dönen mesaj geri VetZimo\'ya taşındı');
// aynı metin telefonda da ikinci kez gitmez
$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via,status,done_at) VALUES (?,'sms','+905327770022','Pencere kapalı 2','manual','note:before',1,?,'netgsm','sent',?)")->execute([$partner,$now-300,$now-200]);
$ids=[];
for($t=0;$t<5;$t++){ // telefon aralıklı iş alır (smsInterval): birkaç eşitleme
  $jobs=$gw->sync($device,(object)['version'=>'1.6.0'],$now+10+$t*70,$inbox)['jobs'];
  $got=array_map(fn($j)=>(int)$j['id'],$jobs); $ids=[...$ids,...$got];
  if($got) $gw->sync($device,(object)['version'=>'1.6.0','results'=>array_map(fn($i)=>(object)['id'=>$i,'status'=>'sent'],$got)],$now+11+$t*70,$inbox);
}
ok(in_array($q1,$ids,true) && !in_array($q2,$ids,true),'Telefon kopya mesajı aldı veya asıl mesajı almadı: '.json_encode($ids));
ok($row($q2)['status']==='cancelled','Telefondaki kopya kapatılmadı: '.$row($q2)['status']);
ok($row($q1)['status']==='sent','Telefona dönen mesaj gönderilmedi');

// ── 11) VetZimo SMS hizmeti kapanır: telefon eşleşmiş klinikte bekleyenler telefona döner, kredi iade; açılınca kuyruk bozulmaz
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>200,'smsInterval'=>60,'smsAscii'=>false]+$closed),$now);
$q3=$gw->enqueue($partner,'sms','+905327770031','Hizmet kapanınca','reminder','off:1',1,$now);
ok($row($q3)['via']==='netgsm' && $credit()===49,'VetZimo kuyruğuna girmedi');
$sp->save((object)['enabled'=>false,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
ok(!$sp->ready(),'Hizmet kapanmadı');
$sentNow=count($state()['sent']);
$sp->dispatch($now,50); ok($row($q3)['status']==='queued','Hizmet kapalıyken mesaj başarısız sayıldı');
$sp->heal($now);
ok($row($q3)['via']==='' && $row($q3)['status']==='queued' && $credit()===50,'Hizmet kapanınca mesaj telefona dönmedi');
ok(count($state()['sent'])===$sentNow,'Hizmet kapalıyken Netgsm\'e gönderildi');
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);

// ── 12) Merkez mesajı (demo kodu vb.) hat bayisinin VetZimo kuyruğunda kliniğe kredi düşürmez
$creditBefore=$credit();
$c=$gw->enqueue($partner,'sms','+905327770041','Merkez bilgilendirme','center','center:test1',0,$now);
ok($row($c)['via']==='netgsm' && $row($c)['charge']==='' && $credit()===$creditBefore,'Merkez mesajı kliniğin kredisinden düştü');

// ── 13) Kuyruk = geçmiş: Telefon Bağlantısı kuyruğunu gören şube yöneticisi/personel aynı kayıtları Gönderim geçmişinde de görür
$bulk=new BulkClinicMessages($db,[]);
$staff=array_replace($actor,['role'=>'staff','branch_id'=>'merkez','modules'=>json_encode(['clients'=>'write','messages'=>'read','smsHistory'=>'read'])]);
$queue=array_column($gw->status($staff,$now)['outbox'] ?? [],'id');
$hist=array_map(fn($i)=>(int)substr((string)$i['id'],2),array_filter($bulk->history($staff,'sms')['items'],fn($i)=>str_starts_with((string)$i['id'],'gw')));
ok($queue!==[] && !array_diff(array_map('intval',$queue),$hist),'Kuyrukta görünen mesaj personelin gönderim geçmişinde yok: '.json_encode(array_values(array_diff(array_map('intval',$queue),$hist))));
ok(in_array($q3,$hist,true),'Bekleyen mesaj geçmişte görünmüyor');
// 14) KVKK onay kampanyası SMS'i VetZimo'dan gidince de ilerler: telefon eşitlemesi gelmez; zamanlanmış görev (tickAll)
// yeni kişileri sıraya alır, gönderilenler kampanya kartında "gönderildi" ve VetZimo SMS geçmişinde görünür.
// (13. adımda hizmet kapatılıp açıldı: sahte Netgsm'in güncel anahtarı yeniden girilir.)
$sp->save((object)['enabled'=>true,'apiKey'=>$state()['refresh'],'sender'=>'VETZIMO','iys'=>'NONE']);
$addon->add($partner,'vsms',200-$credit(),'Paket','grant:kvkk',$now);
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>200,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
ok($gw->smsVia($partner)==='netgsm','Kampanya testi için yol VetZimo değil');
$data=$work->read($cookies,$now); $st=$data['state'];
for ($i=1;$i<=12;$i++) $st->clients[]=(object)['id'=>'k'.$i,'branch'=>'merkez','name'=>'Kampanya '.$i,'phone'=>sprintf('0533 400 %02d %02d',$i,$i),'sms'=>'Var','whatsapp'=>'Var'];
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$st]);
$pc=new PermitCampaign($db,'https://klinik.example');
$opt=fn(array $o)=>(object)($o+['template'=>'','sendStart'=>'00:00','sendEnd'=>'23:59']);
$o=$pc->save($actor,$opt(['active'=>true,'sms'=>true,'whatsapp'=>false,'dailyLimit'=>100]),$now);
$kv=fn()=>$db->query("SELECT via,status,COUNT(*) n FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source='bulk' AND source_ref LIKE 'kvkk:%' GROUP BY via,status")->fetchAll(PDO::FETCH_ASSOC);
$first=(int)$o['stats']['queuedToday'];
// VetZimo yolunda parti büyüktür (telefon yolundaki 4 kişilik tampon değil): tüm uygun kişiler (≥12) ilk turda sıraya girer
ok($first>=12 && !array_filter($kv(),fn($r)=>$r['via']!=='netgsm'),'VetZimo yolunda kampanya telefon sınırına takıldı / telefona gitti: '.json_encode([$first,$kv()]));
for ($i=0;$i<3;$i++) $sp->dispatch($now+5+$i*61,300); // toplu mesaj dakikada en çok 12 (spam koruması)
$g=$pc->get($actor,$now+60);
ok($g['stats']['sentToday']===$first && $g['stats']['waiting']===0,'VetZimo ile giden kampanya mesajı "gönderildi" sayılmadı: '.json_encode([$g['stats'],$kv(),$db->query("SELECT error FROM phone_outbox WHERE source='bulk' AND status='failed' LIMIT 1")->fetchColumn()]));
$vh=array_filter($gw->history($partner,'sms',500,'vetzimo'),fn($h)=>$h['kind']==='bulk' && str_contains($h['body'],'klinik.example/o/'));
ok(count($vh)===$first,'Gönderilen kampanya mesajları VetZimo SMS geçmişinde yok');
// Yeni onaysız kişiler gelir; telefon eşitlemesi olmadan zamanlanmış görev ilerletir (çoklu çağrı → tek tur)
$data=$work->read($cookies,$now); $st=$data['state'];
for ($i=13;$i<=15;$i++) $st->clients[]=(object)['id'=>'k'.$i,'branch'=>'merkez','name'=>'Kampanya '.$i,'phone'=>sprintf('0533 400 %02d %02d',$i,$i),'sms'=>'Var','whatsapp'=>'Var'];
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$st]);
$added=$pc->tickAll($now+400)+$pc->tickAll($now+401)+(new PermitCampaign($db,'https://klinik.example'))->tickAll($now+402);
ok($added===3 && (int)$db->query("SELECT COUNT(*) FROM clinic_permit_campaign_log WHERE partner_id=".$db->quote($partner))->fetchColumn()===$first+3,'Zamanlanmış görev kampanyayı ilerletmedi / çift sıraya aldı: '.$added);
$sp->dispatch($now+410,300);
ok($pc->get($actor,$now+420)['stats']['sentToday']===$first+3,'Yeni kişilere gönderilmedi');
ok((int)$db->query("SELECT COUNT(*) FROM (SELECT phone FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source='bulk' AND source_ref LIKE 'kvkk:%' AND status IN ('sent','unknown') GROUP BY phone HAVING COUNT(*)>1) d")->fetchColumn()===0,'Aynı kişiye kampanya mesajı iki kez gitti');

// ── 15) Yarım kalan hatırlatmalar devam eder + hatırlatma ile toplu mesaj ayrıdır + onay/şifre SMS'i her saatte gider.
// Eski sürümde VetZimo SMS'e geçişte (kredi yetmeyince) telefon kuyruğundaki hatırlatma "iptal", kuyruğa alınamayan hatırlatma
// kalıcı "reddedildi" yazılıyordu ve bir daha denenmiyordu. Randevu/aşı saati geçmediyse yeniden kuyruğa alınıp gönderilmeli;
// kişinin elle iptal ettiği hatırlatma yeniden gönderilmez. Günlük SMS sınırı (toplu/kampanya) dolmuş olsa da hatırlatma gider.
$pc->save($actor,$opt(['active'=>false,'sms'=>true,'whatsapp'=>false,'dailyLimit'=>100]),$now);
$data=$work->read($cookies,$now); $st=$data['state'];
$appt2=(new DateTimeImmutable('@'.($now+6*3600)))->setTimezone($zone);
$st->appointments[]=(object)['id'=>'a2','branch'=>'merkez','patient'=>'p2','client'=>'c2','date'=>$appt2->format('Y-m-d'),'time'=>$appt2->format('H:i'),'status'=>'Planlandı','service'=>'Kontrol'];
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$st]);
$db->exec("DELETE FROM clinic_appointment_reminder"); $db->exec("DELETE FROM phone_outbox WHERE source='reminder'");
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>3,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
(new AppointmentReminders($db))->run([],$now);
$byBody=function(string $needle) use ($db,$partner){ $q=$db->prepare("SELECT * FROM phone_outbox WHERE partner_id=? AND source='reminder' AND body LIKE ?"); $q->execute([$partner,'%'.$needle.'%']); return $q->fetch(PDO::FETCH_ASSOC); };
$ra=$byBody('Pamuk için randevunuz'); $rf=$byBody('Kuduz'); $r2=$byBody('Karabaş için randevunuz');
ok($ra && $rf && $r2,'Hatırlatmalar oluşmadı: '.json_encode(array_column($rems(),'body')));
// Eski sürümün izleri: (a) kuyruğa alınamadan "reddedildi", (b) geçişte kredi yetmediği için iptal, (c) kişi elle iptal etti
$db->prepare('DELETE FROM phone_outbox WHERE id=?')->execute([$ra['id']]);
$db->prepare("UPDATE clinic_appointment_reminder SET status='rejected',provider_reference='' WHERE dispatch_key=?")->execute([$ra['source_ref']]);
$db->prepare("UPDATE phone_outbox SET status='cancelled',via='',charge='',units=0,error=?,done_at=? WHERE id=?")->execute(["VetZimo SMS'e geçildi; SMS krediniz yetmediği için gönderilmedi.",$now,$rf['id']]);
$db->prepare("UPDATE clinic_appointment_reminder SET status='rejected' WHERE dispatch_key=?")->execute([$rf['source_ref']]);
$db->prepare("UPDATE phone_outbox SET status='cancelled',error='İptal eden: Dr. Ayşe',done_at=? WHERE id=?")->execute([$now,$r2['id']]);
$db->prepare("UPDATE clinic_appointment_reminder SET status='rejected' WHERE dispatch_key=?")->execute([$r2['source_ref']]);
// Günlük SMS sınırı (3) bugün toplu/kampanya mesajlarıyla zaten dolu; sırada bir toplu mesaj da var
$usedToday=(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND via='netgsm' AND priority>0 AND status IN ('claimed','sent','unknown') AND claimed_at>=".PhoneGateway::dayStart($now))->fetchColumn();
ok($usedToday>=3,'Test hazırlığı: günlük sınır dolu değil: '.$usedToday);
$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via) VALUES (?,'sms','+905327770051','Toplu duyuru','bulk','bulk:limit',2,?,'netgsm')")->execute([$partner,$now]);
$bulkId=(int)$db->lastInsertId();
$sentBefore=count($state()['sent']);
// Çoklu süreç: 4 süreç aynı anda hatırlatma + onarım + gönderim çalıştırır
$procs=[]; $pipes=[];
for($i=0;$i<4;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'work'],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
$errs='';
foreach($procs as $i=>$p){ stream_get_contents($pipes[$i][1]); $errs.=stream_get_contents($pipes[$i][2]); ok(proc_close($p)===0,'İşçi süreç hata verdi: '.$errs); }
(new AppointmentReminders($db))->run([],time()); $sp->dispatch(time(),100);
$texts=array_column(array_slice($state()['sent'],$sentBefore),'text');
$cnt=fn(string $n)=>count(array_filter($texts,fn($t)=>str_contains($t,$n)));
ok($cnt('Pamuk için randevunuz')===1,'Reddedilmiş kalan randevu hatırlatması devam etmedi / çift gitti: '.$cnt('Pamuk için randevunuz').' '.json_encode([$rems(),$texts]));
ok($cnt('Kuduz')===1,'Geçişte iptal edilen aşı hatırlatması devam etmedi / çift gitti: '.$cnt('Kuduz').' '.json_encode($texts));
ok($cnt('Karabaş için randevunuz')===0,'Elle iptal edilen hatırlatma yeniden gönderildi');
ok($row($bulkId)['status']==='queued','Günlük sınır dolduğu hâlde toplu mesaj gönderildi');
$st2=$db->query("SELECT dispatch_key,status FROM clinic_appointment_reminder")->fetchAll(PDO::FETCH_KEY_PAIR);
ok(($st2[$ra['source_ref']] ?? '')==='accepted' && ($st2[$rf['source_ref']] ?? '')==='accepted' && ($st2[$r2['source_ref']] ?? '')==='rejected','Hatırlatma kayıt durumları yanlış: '.json_encode($st2));
// Kalıcı ret (geçersiz numara) sonsuza dek yeniden denenmez
$db->prepare("UPDATE clinic_appointment_reminder SET status='rejected',provider_reference='err:422' WHERE dispatch_key=?")->execute([$r2['source_ref']]);
$n0=count($rems()); (new AppointmentReminders($db))->run([],time()); ok(count($rems())===$n0,'Kalıcı reddedilen hatırlatma yeniden kuyruğa alındı');
// Gönderim penceresi kapalı + günlük sınır dolu: onay formu ve şifre SMS'i yine hemen gider; hatırlatma pencereyi bekler
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>3,'smsInterval'=>60,'smsAscii'=>false]+$closed),$now);
$pm=$gw->enqueue($partner,'sms','+905327770061','Onay formu: https://klinik.example/o/abc','manual','permit:t15',0,$now,$now+86400);
$pw=$gw->enqueue($partner,'sms','+905327770062','Şifre yenileme: https://klinik.example/s/abc','manual','reset:t15:1',0,$now,$now+3600);
$rm=$gw->enqueue($partner,'sms','+905327770063','Gece hatırlatması','reminder','night:1',1,$now,$now+86400);
$sp->dispatch($now,50);
ok($row($pm)['status']==='sent' && $row($pw)['status']==='sent','Pencere dışında onay formu / şifre SMS\'i hemen gitmedi: '.json_encode([$row($pm)['status'],$row($pw)['status']]));
ok($row($rm)['status']==='queued' && $row($bulkId)['status']==='queued','Pencere dışında hatırlatma/toplu mesaj gönderildi');
$gw->saveSettings($actor,(object)(['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>3,'smsInterval'=>60,'smsAscii'=>false]+$open),$now);
$sp->dispatch($now,50);
ok($row($rm)['status']==='sent' && $row($bulkId)['status']==='queued','Pencere açılınca hatırlatma gitmedi ya da sınır dolu toplu mesaj gitti');
echo "sms-switch-queue: tamam\n";
