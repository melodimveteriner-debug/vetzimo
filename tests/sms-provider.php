<?php
declare(strict_types=1);
// VetZimo SMS (Netgsm v3) ve merkez WhatsApp Business: sahte Netgsm sunucusuna karşı uçtan uca.
// Kredi düşümü/iadesi, parça sayısı, belirteç yenileme (refresh token dönüşümü), telefonun SMS'i bırakması, onam/onay/davet
// bağlantıları, hatırlatma penceresi, toplu mesaj, yol değişiminde taşıma, merkez demo kodu ve uyarıları, WhatsApp Cloud şablonu,
// iletim raporu, 429/503 davranışı ve çoklu süreçle eşzamanlı kuyruğa alma + gönderim (fazla kredi düşmez, çift gönderim olmaz).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,PhoneGateway,OmniInbox,AppointmentReminders,BulkClinicMessages,Commerce,SmsProvider,AddonPackages,CenterContact,DemoAuto};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');

// ── çoklu süreç işçisi: aynı bayiye eşzamanlı kuyruğa alma veya gönderim
if (($argv[1] ?? '')==='enqueue') {
    $gw=new PhoneGateway($db); $ok=0; $no=0;
    for ($i=0;$i<20;$i++) { try { $gw->enqueue($argv[2],'sms','0555100'.sprintf('%04d',(int)$argv[3]*100+$i),'Paralel '.$argv[3].'-'.$i,'reminder','par:'.$argv[3].':'.$i,1,time()); $ok++; } catch (RuntimeException $e) { if ($e->getCode()!==429) throw $e; $no++; } }
    echo json_encode([$ok,$no]); exit(0);
}
if (($argv[1] ?? '')==='dispatch') { echo (new SmsProvider($db))->dispatch(time(),500); exit(0); }
if (($argv[1] ?? '')==='balance') { echo json_encode((new SmsProvider($db))->balance()); exit(0); }

$state=fn()=>json_decode((string)file_get_contents($base.'/__state'),true);
$mode=fn(string $m)=>file_get_contents($base.'/__mode?m='.$m);

(new Installer($db,dirname(__DIR__)))->install('Sms Test','05551000236','sms@example.test','Sms-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000236','Sms-test-secret-42','192.0.2.131',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $actor['name']='Dr. Ayşe';
$partner=$actor['partner_id'];
$zone=new DateTimeZone('Europe/Istanbul');
$appt=(new DateTimeImmutable('@'.($now+5*3600)))->setTimezone($zone);
$data=$work->read($cookies,$now); $st=$data['state'];
$st->preferences=(object)array_merge((array)($st->preferences??[]),['customerReminder_appointments_mode'=>'auto','customerReminder_appointments_schedule'=>'24','customerReminder_appointments_sms'=>'Evet','customerReminder_appointments_whatsapp'=>'Hayır']);
$st->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Yılmaz','phone'=>'0532 111 22 33','sms'=>'Var','whatsapp'=>'Var'],
  (object)['id'=>'c2','branch'=>'merkez','name'=>'Cem Er','phone'=>'05443334455','sms'=>'Var','whatsapp'=>'Var']];
$st->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Pamuk','owner'=>'c1','species'=>'Kedi']];
$st->appointments=[(object)['id'=>'a1','branch'=>'merkez','patient'=>'p1','client'=>'c1','date'=>$appt->format('Y-m-d'),'time'=>$appt->format('H:i'),'status'=>'Planlandı','service'=>'Aşı']];
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$st]);
$gw=new PhoneGateway($db); $inbox=new OmniInbox($db,$key,'https://klinik.example'); $sp=new SmsProvider($db); $addon=new AddonPackages($db);
$hourNow=(int)(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('G');
$open=['sendStart'=>sprintf('%02d:00',($hourNow+23)%24),'sendHours'=>3];
$closed=['sendStart'=>sprintf('%02d:00',($hourNow+3)%24),'sendHours'=>1];
$settings=static fn(array $x)=>(object)array_merge(['sms'=>true,'simSlot'=>'','smsInterval'=>75,'smsPerDay'=>200,'whatsapp'=>'off','waInterval'=>120,'waPerDay'=>150,'smsAscii'=>true],$open,$x);
$credit=fn()=>$addon->balance($partner,'vsms');
$row=fn(int $id)=>$db->query('SELECT * FROM phone_outbox WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);

// ── yönetim ayarları
try { $sp->save((object)['enabled'=>true,'sender'=>'VETZIMO']); $accepted=true; } catch (RuntimeException) { $accepted=false; }
ok(!$accepted,'API anahtarı olmadan Netgsm açıldı');
try { $gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']),$now); $accepted=true; } catch (RuntimeException) { $accepted=false; }
ok(!$accepted,'Netgsm kapalıyken bayi VetZimo SMS seçebildi');
$ov=$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE','demoGift'=>25]);
ok($ov['ready'] && $ov['settings']['hasKey'] && !isset($ov['settings']['apiKey']),'Netgsm hazır değil veya anahtar geri döndü');
ok(!str_contains((string)$db->query("SELECT payload FROM center_management WHERE kind='sms_provider'")->fetchColumn(),'test-api-key'),'API anahtarı düz saklandı');
ok(array_column($sp->senders(),'usable','name')===['VETZIMO'=>true,'ESKIBASLIK'=>false],'Başlıklar alınamadı');
ok($sp->balance()['value']==='5000','Bakiye alınamadı');
ok($state()['refreshes']===1,'Belirteç bir kez alınmalıydı');

// ── parça hesabı
ok(SmsProvider::plan(str_repeat('a',160))===['encoding'=>'DEFAULT','segments'=>1,'length'=>160],'GSM 160 tek parça olmalı');
ok(SmsProvider::plan(str_repeat('a',161))['segments']===2,'GSM 161 iki parça olmalı');
ok(SmsProvider::plan('Sayın Ayşe, aşı günü yarın.')['encoding']==='TURKISH','Türkçe kodlama seçilmedi');
ok(SmsProvider::plan(str_repeat('ş',78))['segments']===2 && SmsProvider::plan(str_repeat('ş',77))['segments']===1,'Türkçe tek kaydırma parça hesabı yanlış');
ok(SmsProvider::plan('Merhaba 😊')['encoding']==='UNICODE','Emoji Unicode olmalı');

// ── bayi VetZimo SMS'e geçer; telefon bağlı olsa da SMS almaz
$code=$gw->pair($actor,$now)['code']; $token=$gw->agentPair($code,'Redmi','1.6.0','Termux',$now)['token']; $device=$gw->agentAuth('Bearer '.$token);
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']),$now);
ok($gw->route($partner,'sms')===true && $gw->smsVia($partner)==='netgsm','VetZimo SMS yönlendirmesi açılmadı');
$s=$gw->status($actor,$now);
ok($s['vetzimo']['active'] && $s['vetzimo']['credits']===0,'Durum ekranında VetZimo SMS bilgisi yok');
try { $gw->act($actor,(object)['action'=>'test','channel'=>'sms','phone'=>'05551000237','text'=>'Deneme'],$now); $accepted=true; } catch (RuntimeException $e) { $accepted=false; ok($e->getCode()===429 && str_contains($e->getMessage(),'kredi'),'Kredi yokken hata mesajı yanlış'); }
ok(!$accepted,'Kredi yokken SMS kuyruğa girdi');
$addon->add($partner,'vsms',30,'Test paketi','grant:test',$now);
$gw->act($actor,(object)['action'=>'test','channel'=>'sms','phone'=>'05551000237','text'=>'Deneme'],$now);
ok($credit()===29,'Deneme SMS kredisi düşmedi');
$r=$gw->sync($device,(object)['version'=>'1.6.0'],$now+100,$inbox);
ok($r['jobs']===[],'VetZimo SMS seçiliyken telefona SMS işi verildi');
ok($sp->dispatch($now,10)===1,'Deneme SMS Netgsm\'e gönderilmedi');
$sent=$state()['sent'];
ok(count($sent)===1 && $sent[0]['to']==='905551000237' && $sent[0]['text']==='Deneme' && $sent[0]['iys']==='NONE','Netgsm isteği yanlış: '.json_encode($sent));
$t=$db->query("SELECT * FROM phone_outbox WHERE source='test' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok($t['status']==='sent' && $t['via']==='netgsm' && $t['ext_id']==='J1' && (int)$t['units']===1,'Gönderim sonucu kaydedilmedi');

// ── Türkçe sadeleştirme açıkken parça ve metin; kapalıyken Türkçe kodlama
$long='Sayın Ayşe Yılmaz, Pamuk için aşı günü yarın 10:00. Lütfen karnesini getirin. Değişiklik için arayın: 0212 555 44 33. Şimdiden teşekkür ederiz, sağlıklı günler!';
$id=$gw->enqueue($partner,'sms','05321112233',$long,'manual','note:1',0,$now);
ok((int)$row($id)['units']===SmsProvider::plan(PhoneGateway::gsm($row($id)['body']))['segments'] && $credit()===29-(int)$row($id)['units'],'Sadeleştirilmiş metnin parça kredisi yanlış');
$sp->dispatch($now,10);
$last=array_slice($state()['sent'],-1)[0];
ok($last['text']===PhoneGateway::gsm($row($id)['body']) && str_ends_with($last['text'],PhoneGateway::gsm($long)) && $last['encoding']==='DEFAULT','Sadeleştirilmiş metin gönderilmedi');
// Uzun mesaj: karakter sayısına göre parça kadar kredi düşer (400 GSM karakter = 3 parça = 3 kredi)
$before=$credit(); $id3=$gw->enqueue($partner,'sms','05321112233',str_repeat('Asi hatirlatma ',27),'manual','note:3p',0,$now);
ok((int)$row($id3)['units']===3 && $credit()===$before-3,'3 parçalı mesajdan 3 kredi düşmedi: '.$row($id3)['units'].' / '.($before-$credit()));
$sp->dispatch($now,10);
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo','smsAscii'=>false]),$now);
$id=$gw->enqueue($partner,'sms','05321112233','Aşı günü yarın, Ayşe Hanım.','manual','note:2',0,$now);
$sp->dispatch($now,10);
$last=array_slice($state()['sent'],-1)[0];
ok($last['encoding']==='TURKISH' && $last['text']===$row($id)['body'] && str_ends_with($last['text'],'Aşı günü yarın, Ayşe Hanım.'),'Türkçe kodlama gönderilmedi');
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']),$now);

// ── reddedilen numara: kredi iade
$before=$credit();
$id=$gw->enqueue($partner,'sms','05551000299','Geçersiz numara','manual','note:3',0,$now);
ok($credit()===$before-1,'Kredi ayrılmadı');
$sp->dispatch($now,10);
ok($row($id)['status']==='failed' && str_contains($row($id)['error'],'INVALID_NUMBER') && $credit()===$before,'Reddedilen SMS kredisi iade edilmedi');
// Yeniden deneme krediyi tekrar ayırır; iptal iade eder
$gw->act($actor,(object)['action'=>'retry','id'=>$id,'checked'=>true],$now);
ok($credit()===$before-1 && $row($id)['status']==='queued','Yeniden denemede kredi ayrılmadı');
$gw->act($actor,(object)['action'=>'cancel','id'=>$id],$now);
ok($credit()===$before && $row($id)['status']==='cancelled','İptalde kredi iade edilmedi');

// ── 429: sırada kalır; 503: belirsiz, yeniden gönderilmez
$mode('429');
$id=$gw->enqueue($partner,'sms','05551000240','Hız sınırı','manual','note:4',0,$now);
$sp->dispatch($now,10);
ok($row($id)['status']==='queued' && (int)$row($id)['not_before']>$now,'429 sonrası mesaj sırada kalmadı');
$sp->dispatch($now+200,10);
ok($row($id)['status']==='sent','429 sonrası mesaj daha sonra gönderilmedi');
$mode('503');
$before=$credit();
$id=$gw->enqueue($partner,'sms','05551000241','Geçici hata','manual','note:5',0,$now);
$sp->dispatch($now,10);
ok($row($id)['status']==='unknown' && $credit()===$before-1,'503 sonucu belirsiz sayılmadı');
$n=count($state()['sent']); $sp->dispatch($now+500,10);
ok(count($state()['sent'])===$n,'Belirsiz mesaj yeniden gönderildi');

// ── belirteç süresi dolunca yenilenir; dönen refresh token saklanır ve sonraki yenilemede kullanılır
$p=json_decode((string)$db->query("SELECT payload FROM center_management WHERE kind='sms_provider'")->fetchColumn(),true);
$p['accessExp']=time()-10; $db->prepare("UPDATE center_management SET payload=? WHERE kind='sms_provider'")->execute([json_encode($p)]);
$sp2=new SmsProvider($db);
$ref=new ReflectionProperty(SmsProvider::class,'cache'); $ref->setValue(null,null);
ok($sp2->balance()['type']==='AdetSMS' && $state()['refreshes']===2 && $state()['badRefresh']===0,'Belirteç yenilenmedi veya eski refresh token kullanıldı');
// Eşzamanlı 6 süreç belirteç süresi dolmuşken bakiyeyi sorar: tek yenileme, geçersiz refresh yok
$p=json_decode((string)$db->query("SELECT payload FROM center_management WHERE kind='sms_provider'")->fetchColumn(),true);
$p['accessExp']=time()-10; $db->prepare("UPDATE center_management SET payload=? WHERE kind='sms_provider'")->execute([json_encode($p)]);
$procs=[];
for ($i=0;$i<6;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'balance'],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN'),'MOCK_PORT'=>(string)$port]);
foreach ($procs as $i=>$pr) { $o=stream_get_contents($pipes[$i][1]); $e=stream_get_contents($pipes[$i][2]); proc_close($pr); ok(str_contains($o,'AdetSMS'),'Eşzamanlı bakiye sorgusu başarısız: '.$e); }
ok($state()['refreshes']===3 && $state()['badRefresh']===0,'Eşzamanlı yenilemede belirteç birden çok kez yenilendi: '.json_encode(['r'=>$state()['refreshes'],'b'=>$state()['badRefresh']]));

// ── onay formu, onam, davetler: bağlantılı SMS'ler VetZimo'dan gider
$count0=count($state()['sent']);
$permit=(new VetNet\Cpanel\ClientPermit($db,'https://klinik.example'))->create($actor,(object)['client'=>'c2','method'=>'sms'],$now);
ok($permit['sent']==='queued','Müşteri onay formu kuyruğa girmedi');
$cons=(new VetNet\Cpanel\ClinicConsent($db,'https://klinik.example'))->create($actor+['account_id'=>''],(object)['patient'=>'p1','title'=>'Ameliyat onamı','body'=>'Metin','method'=>'sms'],$now);
ok($cons['delivery']['status']==='queued','Onam kuyruğa girmedi: '.json_encode($cons['delivery']));
$db->prepare("UPDATE identity_session SET reauth_at=?")->execute([$now]); $actor['reauth_at']=$now;
$inv=$identity->invite($actor,$actor['membership_id'],(object)['role'=>'staff','method'=>'sms','name'=>'Deneme personel','phone'=>'05551000272','branchId'=>'merkez','modules'=>(object)[]],$now,['origin'=>'https://klinik.example']);
ok($inv['status']==='sms_queued','Personel daveti kuyruğa girmedi');
$sp->dispatch($now,20);
$new=array_slice($state()['sent'],$count0);
$bodies=implode("\n",array_column($new,'text'));
// Uzun belirteçli bağlantılar (davet/aktivasyon) kısa ve okunur biçimde gider: klinik.example/k/xxxxxxxxxx
ok(count($new)===3 && str_contains($bodies,'klinik.example/k/') && !str_contains($bodies,'#aktivasyon'),'Bağlantılı SMS\'ler Netgsm\'den gitmedi: '.json_encode($new,JSON_UNESCAPED_UNICODE));
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='manual' AND via='netgsm' AND status='sent'")->fetchColumn()>=3,'Bağlantı SMS kayıtları gönderildi işaretlenmedi');

// ── hatırlatmalar: pencere dışında beklemez değil, beklenir; pencere açılınca gider
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']+$closed),$now);
$stats=(new AppointmentReminders($db))->run([],$now);
$rem=$db->query("SELECT * FROM phone_outbox WHERE source='reminder' AND channel='sms'")->fetch(PDO::FETCH_ASSOC);
ok($stats['accepted']>=1 && $rem && $rem['via']==='netgsm' && str_contains($rem['body'],'Pamuk'),'Hatırlatma VetZimo SMS kuyruğuna girmedi');
$sp->dispatch($now,50);
ok($row((int)$rem['id'])['status']==='queued','Pencere dışında hatırlatma gönderildi');
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']),$now);
$sp->dispatch($now,50);
ok($row((int)$rem['id'])['status']==='sent','Pencere açılınca hatırlatma gitmedi');

// ── toplu mesaj: önizlemede parça sayısı; kredi yetmeyen alıcı atlanır
$bulk=new BulkClinicMessages($db,['rateSecret'=>str_repeat('h',32),'appointmentReminderConnections'=>[]]);
$req=['channel'=>'sms','branchId'=>'merkez','templateId'=>'','iysfilter'=>'0','message'=>'Sayın {sahip}, kliniğimiz bayramda açıktır.','targets'=>[(object)['client'=>'c1','patient'=>'','vaccine'=>''],(object)['client'=>'c2','patient'=>'','vaccine'=>'']]];
$pre=$bulk->bulk($actor,(object)$req,true);
ok($pre['results'][0]['status']==='ready' && $pre['results'][0]['units']===1,'Toplu önizlemede parça sayısı yok');
// Önizleme düşülecek toplam krediyi ve mevcut krediyi bildirir (ekranda "toplam X SMS krediniz düşülecektir")
ok($pre['route']==='netgsm' && array_sum(array_column($pre['results'],'cost'))===2 && $pre['available']===$credit(),'Toplu önizleme kredi özeti yanlış: '.json_encode(['route'=>$pre['route']??null,'cost'=>array_column($pre['results'],'cost'),'available'=>$pre['available']??null,'credit'=>$credit()]));
$ui=(string)file_get_contents(dirname(__DIR__).'/public/app.js');
ok(str_contains($ui,'function vzBulkCostNote(') && str_contains($ui,'Bu gönderimde toplam {0} SMS krediniz düşülecektir.') && str_contains($ui,'Onaylıyorsanız “{0}” düğmesine tıklayabilirsiniz.') && str_contains((string)file_get_contents(dirname(__DIR__).'/public/debt-reminders.js'),'api.costNote'),'Toplu önizlemede kredi/onay metni yok');
foreach (['en','de','fa','zh'] as $l) { $tr=json_decode((string)file_get_contents(dirname(__DIR__)."/public/ui-copy/$l.json"),true); ok(isset($tr['Bu gönderimde toplam {0} WhatsApp krediniz düşülecektir.'],$tr['Onaylıyorsanız “{0}” düğmesine tıklayabilirsiniz.']),"kredi metni çevirisi yok: $l"); }
$req['requestId']='req-'.bin2hex(random_bytes(8)); $req['confirm']=true; foreach ($req['targets'] as $i=>$tg) $tg->proof=$pre['results'][$i]['proof'];
$before=$credit();
$sentBulk=$bulk->bulk($actor,(object)$req,false);
// Toplu mesaj gönderim isteğinde hemen gönderim kuyruğuna girer (zamanlanmış görev beklenmez); kredi bir kez düşer
ok($sentBulk['results'][0]['status']==='accepted' && $sentBulk['results'][1]['status']==='accepted' && $credit()===$before-2,'Toplu mesaj gönderim isteğinde kuyruğa girmedi ya da kredi yanlış düştü: '.json_encode(array_column($sentBulk['results'],'status')).' '.($before-$credit()));
$bulk->deliver();
ok($credit()===$before-2,'Toplu gönderim sırasında kredi iki kez düştü');
$sp->dispatch($now,50);
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND via='netgsm' AND status='sent'")->fetchColumn()===2,'Toplu mesaj Netgsm\'den gitmedi');
ok($gw->usedSince($partner,$now-3600)['sms']===0,'VetZimo SMS paketteki aylık telefon hakkından düştü');

// ── telefona dönüş: sıradaki VetZimo SMS'leri iade edilip telefona taşınır; geri geçişte kredi yeniden ayrılır
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']+$closed),$now);
$q1=$gw->enqueue($partner,'sms','05551000250','Sırada bekleyen','reminder','move:1',1,$now);
$before=$credit();
$gw->saveSettings($actor,$settings(['smsVia'=>'phone']+$closed),$now);
ok($row($q1)['via']==='' && $credit()===$before+1,'Telefona dönüşte sıradaki mesaj taşınmadı veya kredi iade edilmedi');
$r=$gw->sync($device,(object)[],$now+400,$inbox);
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']+$closed),$now);
ok($row($q1)['via']==='netgsm' && $credit()===$before,'VetZimo\'ya geçişte sıradaki mesaj taşınmadı');
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']),$now);
$sp->dispatch($now,50);

// ── iletim raporu
$db->exec("UPDATE phone_outbox SET done_at=done_at-600 WHERE via='netgsm' AND status='sent'");
ok($sp->reports(time())>0,'İletim raporu alınmadı');
ok($db->query("SELECT dlr FROM phone_outbox WHERE ext_id='J1'")->fetchColumn()==='DELIVERED' && $db->query("SELECT dlr FROM phone_outbox WHERE ext_id='J3'")->fetchColumn()==='NOT_DELIVERED','İletim raporu işlenmedi');

// ── merkez: telefon hattı seçilmeden demo kodu ve uyarılar Netgsm'den, kredi düşmeden
$sp->save((object)['enabled'=>true,'sender'=>'VETZIMO','iys'=>'NONE','centerSms'=>'netgsm','demoGift'=>25]);
$cc=new CenterContact($db,$key);
$cc->save((object)['phone'=>'05551000260','email'=>'','linePartner'=>'','sms'=>true,'whatsapp'=>true,'mail'=>false]);
$done=$cc->send('05551000260','VetZimo · Deneme uyarısı','t1',$now,['sms','whatsapp']);
ok($done===['sms'],'Merkez SMS Netgsm\'e yönlenmedi (WhatsApp hattı yokken atlanmalıydı): '.json_encode($done));
$db->exec("INSERT INTO clinic_lead(id,kind,clinic,name,phone,email,message,current_program,plan_id,billing,notice_version,stage,fingerprint) VALUES ('11111111-2222-3333-4444-555555555555','demo','Yeni Klinik','Ali Demo','05551000261','ali@example.test','','','','','','new','')");
$demo=(new DemoAuto($db,str_repeat('s',32)))->start('11111111-2222-3333-4444-555555555555',$gw,$now);
ok($demo['verify']===true,'Telefon hattı yokken Netgsm ile demo kodu gönderilmedi: '.json_encode($demo));
$sp->dispatch($now,10);
$c=array_values(array_filter($state()['sent'],fn($x)=>$x['to']==='905551000261'));
ok(count($c)===1 && preg_match('/kodunuz: \d{6}/',$c[0]['text']),'Demo doğrulama kodu Netgsm\'den gitmedi');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_addon_ledger WHERE partner_id='".SmsProvider::CENTER_PARTNER."'")->fetchColumn()===0,'Merkez mesajından kredi düştü');
// VetZimo merkez SMS'i sınırsız: 150 farklı alıcıya uzun (çok parçalı) uyarı; kredi/aylık sınır yok. Türkçe harfler korunur
// (sade harfli yazım spam işaretidir), yalnız Unicode'a düşüren işaretler (·) sadeleşir.
$many=0; for ($i=0;$i<150;$i++) { if ($cc->send('0555300'.sprintf('%04d',$i*10+1),'VetZimo · Yeni demo başvurusu'."\n".'Çağrı Şükrü İğne · '.str_repeat('Ödeme bildirimi ',12),'bulk-'.$i,$now,['sms'])===['sms']) $many++; }
ok($many===150,'Merkez SMS\'i sınıra takıldı: '.$many.'/150');
$cq=$db->query("SELECT COUNT(*),MIN(units),SUM(charge<>''),SUM(body LIKE '%Çağrı Şükrü İğne%' COLLATE utf8mb4_bin),SUM(body LIKE '%·%') FROM phone_outbox WHERE partner_id='".SmsProvider::CENTER_PARTNER."' AND source_ref LIKE 'sms:bulk-%'")->fetch(PDO::FETCH_NUM);
ok((int)$cq[0]===150 && (int)$cq[1]>=2 && (int)$cq[2]===0 && (int)$cq[3]===150 && (int)$cq[4]===0,'Merkez toplu SMS kaydı yanlış: '.json_encode($cq));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_addon_ledger WHERE partner_id='".SmsProvider::CENTER_PARTNER."'")->fetchColumn()===0,'Merkez toplu mesajından kredi düştü');
$dn=$sp->dispatch($now,500); $got=count(array_filter($state()['sent'],fn($x)=>str_starts_with($x['to'],'9055530'))); ok($got===150,'Merkez toplu SMS\'lerin hepsi Netgsm\'e gitmedi: '.$dn.' / '.$got);

// ── WhatsApp Business (Cloud API) merkez mesajı: onaylı şablon, metin tek parametre
try { $sp->save((object)['enabled'=>true,'sender'=>'VETZIMO','centerSms'=>'netgsm','waEnabled'=>true]); $accepted=true; } catch (RuntimeException) { $accepted=false; }
ok(!$accepted,'Belirteçsiz WhatsApp Business açıldı');
$sp->save((object)['enabled'=>true,'sender'=>'VETZIMO','centerSms'=>'netgsm','demoGift'=>25,'waEnabled'=>true,'waToken'=>'wa-test-token-0123456789-abcdefghijklmnop','waPhoneId'=>'1234567890','waTemplate'=>'vetzimo_bildirim','waLanguage'=>'tr','centerWa'=>'cloud']);
$done=$cc->send('05551000260',"VetZimo · Ödeme bildirimi\nKlinik X havale yaptı.",'t2',$now,['sms','whatsapp']);
ok($done===['sms','whatsapp'],'Merkez WhatsApp Business\'a yönlenmedi');
$sp->dispatch($now,10);
$wa=$state()['wa'];
ok(count($wa)===1 && $wa[0]['to']==='905551000260' && $wa[0]['template']==='vetzimo_bildirim' && $wa[0]['param']==='VetZimo · Ödeme bildirimi · Klinik X havale yaptı.','WhatsApp Cloud isteği yanlış: '.json_encode($wa,JSON_UNESCAPED_UNICODE));
$ov=$sp->overview();
ok($ov['waReady'] && $ov['stats']['sent']>=10 && count($ov['log'])>=10 && !str_contains(json_encode($ov),'wa-test-token'),'Yönetim özeti eksik veya belirteç sızdı');

// ── çoklu süreç: 5 süreç × 20 mesaj, 37 kredi → tam 37 kabul, bakiye 0; 4 süreç eşzamanlı gönderim → her mesaj bir kez
$db->exec("DELETE FROM clinic_addon_ledger WHERE partner_id=".$db->quote($partner));
$addon->add($partner,'vsms',37,'Paralel test','grant:par',$now);
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']+$closed),$now); // pencere kapalı: önce hepsi sıraya
$procs=[];$pipes=[];
for ($i=0;$i<5;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'enqueue',$partner,(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN'),'MOCK_PORT'=>(string)$port]);
$acc=0;$rej=0;
foreach ($procs as $i=>$pr) { $o=stream_get_contents($pipes[$i][1]); $e=stream_get_contents($pipes[$i][2]); proc_close($pr); $j=json_decode($o,true); ok(is_array($j),'Paralel kuyruğa alma hata verdi: '.$e.$o); $acc+=$j[0]; $rej+=$j[1]; }
ok($acc===37 && $rej===63 && $credit()===0,"Eşzamanlı kuyruğa almada kredi aşıldı: kabul $acc, ret $rej, bakiye ".$credit());
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='reminder' AND source_ref LIKE 'par:%'")->fetchColumn()===37,'Kuyrukta kabul edilenden farklı sayıda mesaj var');
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']),$now);
$n0=count($state()['sent']);
$procs=[];$pipes=[];
for ($i=0;$i<4;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'dispatch'],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN'),'MOCK_PORT'=>(string)$port]);
foreach ($procs as $i=>$pr) { stream_get_contents($pipes[$i][1]); $e=stream_get_contents($pipes[$i][2]); proc_close($pr); ok($e==='','Paralel gönderim hata verdi: '.$e); }
$sp->dispatch(time(),500);
$par=array_values(array_filter(array_slice($state()['sent'],$n0),fn($x)=>str_contains($x['text'],'Paralel')));
ok(count($par)===37 && count(array_unique(array_column($par,'ref')))===37,'Eşzamanlı gönderimde eksik veya çift mesaj: '.count($par));
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source_ref LIKE 'par:%' AND status='sent'")->fetchColumn()===37,'Paralel mesajlar gönderildi işaretlenmedi');

// ── Gönderim geçmişi: Mobil SMS / VetZimo SMS / WhatsApp ayrı; kalan kredi özeti gerçek defterle aynı
$gw->saveSettings($actor,$settings(['smsVia'=>'phone']),$now);
$mob=$gw->enqueue($partner,'sms','05551000280','Telefondan giden','manual','note:mob',0,$now);
$db->exec("INSERT INTO phone_outbox(partner_id,channel,phone,body,status,source,source_ref,priority,not_before,expires_at,created_at,created_by,via) SELECT partner_id,'whatsapp',phone,'WhatsApp mesajı',status,source,'wa:1',priority,not_before,expires_at,created_at,created_by,'' FROM phone_outbox WHERE id=".$mob);
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo']),$now);
$bulkH=new BulkClinicMessages($db,['rateSecret'=>str_repeat('h',32),'appointmentReminderConnections'=>[]]);
$hv=$bulkH->history($actor,'sms','vetzimo',$now); $hp=$bulkH->history($actor,'sms','phone',$now); $hw=$bulkH->history($actor,'whatsapp','',$now); $ha=$bulkH->history($actor,'sms','',$now);
ok($hv['items'] && !array_filter($hv['items'],fn($x)=>$x['via']!=='vetzimo') && array_filter($hv['items'],fn($x)=>$x['dlr']==='DELIVERED'),'VetZimo SMS sekmesi telefon kaydı içeriyor veya iletim raporu yok');
ok(count($hp['items'])===1 && $hp['items'][0]['body']==='Sms Test: Telefondan giden' && $hp['items'][0]['via']==='phone','Mobil SMS sekmesi yanlış: '.count($hp['items']));
ok(count($hw['items'])===1 && $hw['items'][0]['channel']==='whatsapp' && !isset($hw['vetzimo']),'WhatsApp sekmesi yanlış');
ok(count($ha['items'])===count($hv['items'])+1,'Tüm SMS geçmişi iki sekmenin toplamı değil');
$sum=$hv['vetzimo'];
$usedDb=(int)$db->query("SELECT COALESCE(SUM(units),0) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND via='netgsm' AND charge<>'' AND status IN ('sent','unknown') AND dlr<>'NOT_DELIVERED'")->fetchColumn();
ok($sum['active'] && $sum['credits']===$credit() && $sum['credits']===0 && $sum['bought']===37 && $sum['used']===$usedDb && $sum['reserved']===0 && $sum['delivered']>0,'Kalan kredi özeti yanlış: '.json_encode($sum));
$addon->add($partner,'vsms',5,'Test paketi 2','grant:t2',$now);
$sum=$bulkH->history($actor,'sms','vetzimo',$now)['vetzimo'];
ok($sum['credits']===5 && $sum['bought']===42,'Paket alınca kalan kredi güncellenmedi');
$r1=$gw->enqueue($partner,'sms','05551000281','Ayrılan kredi','manual','note:res',0,$now+0);
$sum=$bulkH->history($actor,'sms','vetzimo',$now)['vetzimo'];
// Kalan kredi yalnız gönderilince düşer: sıradaki mesajın kredisi ayrılır ama kalanın içinde görünür.
ok($sum['credits']===5 && $sum['usable']===4 && $sum['reserved']===1,'Sıradaki mesaj kredisi ayrılmış görünmüyor: '.json_encode($sum));
try { $bulkH->history($actor,'whatsapp','vetzimo',$now); $accepted=true; } catch (RuntimeException) { $accepted=false; }
ok(!$accepted,'WhatsApp için VetZimo yolu kabul edildi');
$sp->dispatch($now,10);

// ── Telefon SMS ek kredisi ile VetZimo SMS kredisi ayrı havuzlardır
$vBefore=$credit(); $pBefore=$addon->balance($partner,'sms');
$addon->add($partner,'sms',10,'Telefon paketi','grant:phone1',$now);
ok($credit()===$vBefore && $addon->balance($partner,'sms')===$pBefore+10,'Telefon SMS paketi VetZimo SMS kredisine karıştı');
$sep=$gw->enqueue($partner,'sms','05551000290','Ayrı havuz','manual','note:sep',0,$now);
ok($credit()===$vBefore-1 && $addon->balance($partner,'sms')===$pBefore+10,'VetZimo SMS telefon kredisinden düştü');
$sp->dispatch($now,10);
$cat=$addon->catalog(true);
ok(count(array_filter($cat,fn($r)=>$r['kind']==='vsms'))>=4,'VetZimo SMS paketleri katalogda yok');
ok(count(array_filter($cat,fn($r)=>$r['kind']==='sms'))>=1,'Telefon SMS paketleri katalogdan kayboldu');
$saved=$addon->saveCatalog((object)['packages'=>[(object)['id'=>'sms-x','kind'=>'sms','name'=>'Telefon 100','quantity'=>100,'price'=>5000,'vat'=>'included','active'=>true,'description'=>'']]]);
$cat=$addon->catalog(true);
ok(count(array_filter($cat,fn($r)=>$r['kind']==='vsms'))===0 && count($cat)===1,'Kaydedilmiş katalogda yönetici silse de VetZimo SMS yeniden eklendi');

// ── VetZimo SMS günlük sınırı ve gönderim saatleri telefon ayarlarıyla ortak; öncelikli işler (deneme) sınırı beklemez
$addon->add($partner,'vsms',40,'Sınır testi','grant:limit',$now);
$sp->dispatch($now,1000);
$sentToday=fn()=>(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND via='netgsm' AND priority>0 AND status IN ('claimed','sent','unknown') AND claimed_at>=".PhoneGateway::dayStart($now))->fetchColumn();
$base=$sentToday();
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo','smsPerDay'=>$base+3]),$now);
// Günlük sınır toplu mesajı/kampanyayı keser; randevu/aşı hatırlatmaları sınıra takılmaz (hatırlatma toplu mesajdan ayrıdır).
for($i=0;$i<6;$i++) $gw->enqueue($partner,'sms','0532700'.sprintf('%04d',$i*10+1),'Toplu '.$i,'bulk','lim:'.$i,2,$now);
for($i=0;$i<4;$i++) $gw->enqueue($partner,'sms','0532710'.sprintf('%04d',$i*10+1),'Hatirlatma '.$i,'reminder','limr:'.$i,1,$now);
$sp->dispatch($now,100);
$lim=fn(string $st)=>(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source_ref LIKE 'lim:%' AND status='".$st."'")->fetchColumn();
$limr=(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source_ref LIKE 'limr:%' AND status='sent'")->fetchColumn();
ok($limr===4,'Hatırlatmalar günlük sınıra takıldı: '.$limr.'/4');
ok($lim('sent')===0 && $lim('queued')===6,'VetZimo SMS günlük sınırı toplu mesaja uygulanmadı: '.$lim('sent').' gönderildi');
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo','smsPerDay'=>$base+4+3]),$now);
$sp->dispatch($now,100);
ok($lim('sent')===3 && $lim('queued')===3,'VetZimo SMS günlük sınırı uygulanmadı: '.$lim('sent').' gönderildi');
$before=$credit();
$gw->act($actor,(object)['action'=>'test','channel'=>'sms','phone'=>'05327009991','text'=>'Deneme sinir'],$now);
ok($credit()===$before-1,'Deneme mesajı krediden düşmedi');
$sp->dispatch($now,100);
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source='test' AND body='Deneme sinir' AND status='sent'")->fetchColumn()===1,'Deneme mesajı günlük sınıra takıldı');
// Gönderim saatleri dışında hatırlatma bekler
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo','smsPerDay'=>$base+20]+$closed),$now);
$sp->dispatch($now,100);
ok($lim('queued')===3,'Gönderim saatleri dışında VetZimo SMS gönderildi');
$gw->saveSettings($actor,$settings(['smsVia'=>'vetzimo','smsPerDay'=>$base+20]),$now);
// Bayiler arası adalet: sınırı dolmuş başka bir bayinin yüzlerce bekleyen mesajı bu bayiyi sıradan atmaz
$other='p-fair-'.bin2hex(random_bytes(3));
$db->prepare('INSERT INTO phone_gateway (partner_id,settings,updated_at) VALUES (?,?,?)')->execute([$other,json_encode(array_merge(PhoneGateway::DEFAULTS,$open,['smsVia'=>'vetzimo','smsViaSet'=>true,'smsPerDay'=>1])),$now]);
$ins=$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via,units,charge) VALUES (?,'sms','+905327100001',?,'bulk',?,2,?,'netgsm',1,'')");
for($i=0;$i<120;$i++) $ins->execute([$other,'Diger '.$i,'fair:'.$other.':'.$i,$now-100]);
$sp->dispatch($now,100);
ok($lim('queued')===0,'Pencere açılınca bekleyen hatırlatmalar gitmedi');
$db->exec("UPDATE phone_outbox SET status='queued' WHERE partner_id=".$db->quote($other)); // diğer bayinin 120 mesajı önde (küçük id) bekliyor
for($i=0;$i<3;$i++) $gw->enqueue($partner,'sms','0532800'.sprintf('%04d',$i*10+1),'Sonra '.$i,'reminder','lim2:'.$i,1,$now);
$sp->dispatch($now,10);
$l2=(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($partner)." AND source_ref LIKE 'lim2:%' AND status='sent'")->fetchColumn();
ok($l2===3,'Başka bayinin bekleyen mesajları bu bayiyi sıradan attı: '.$l2.'/3');
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($other)." AND status='sent'")->fetchColumn()===1,'Diğer bayinin günlük sınırı uygulanmadı');
$db->prepare("DELETE FROM phone_outbox WHERE partner_id=?")->execute([$other]);$db->prepare("DELETE FROM phone_gateway WHERE partner_id=?")->execute([$other]);

// ── Netgsm kapatılınca bayi telefon hattına döner (telefon bağlıysa)
$sp->save((object)['enabled'=>false,'sender'=>'VETZIMO']);
ok($gw->smsVia($partner)==='' && $gw->route($partner,'sms')===true,'Netgsm kapanınca telefon hattına dönülmedi');
echo "sms-provider: tamam\n";
