<?php
declare(strict_types=1);
// KVKK onay kampanyası (Toplu SMS): onayı olmayanlara şablonlu, günlük sınırlı gönderim; aynı telefona tek mesaj;
// gönderimde belge saklanmaz (bağlantı açılınca oluşur); onam SMS'i toplu mesajların önünde gider;
// imzadan sonra şifre oluşturma (hesabı olmayan) / giriş (şifresi olan); imza cihazı kaydı; eşzamanlı çalıştırma.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,ClientPermit,PhoneGateway,Commerce,PermitCampaign,ClinicConsent,SignDevice};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
function fails(callable $fn,string $message,?int $code=null): void { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($message.' ('.$e->getCode().': '.$e->getMessage().')'); return; } throw new LogicException($message); }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Kampanya Test','05551000171','kampanya@example.test','Kampanya-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('q',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000171','Kampanya-test-secret-42','192.0.2.171',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $actor['name']='Dr. Deniz';
$data=$work->read($cookies,$now); $state=$data['state'];
$state->preferences=(object)array_merge((array)($state->preferences??[]),['clinic'=>'Pati Veteriner Kliniği','phone'=>'0222 111 22 33']);
$state->clients=[];
$phones=['05321110001','05321110002','05321110003','05321110004','05321110005','','05321110003','05321110008'];
foreach ($phones as $i=>$p) $state->clients[]=(object)['id'=>'c'.($i+1),'branch'=>'merkez','name'=>'Sahip '.($i+1),'phone'=>$p,'sms'=>'Yok','whatsapp'=>'Yok'];
$state->patients=[(object)['id'=>'p8','branch'=>'merkez','owner'=>'c8','name'=>'Duman','species'=>'Kedi']];
// c7, aynı telefona sahip eski (aktarım öncesi) mükerrer kayıt: API artık mükerrer telefonu reddettiği için kayıt sonrası veritabanında oluşturulur.
$state->clients[6]->phone='';
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$state]);
$db->exec("UPDATE clinic_record SET record_data=JSON_SET(record_data,'$.phone','05321110003') WHERE collection='clients' AND record_id='c7'");
$db->exec("UPDATE clinic_record SET content_hash=UNHEX(SHA2(record_data,256)) WHERE collection='clients' AND record_id='c7'");
$sign=static function(): string { $im=imagecreatetruecolor(900,300); imagefill($im,0,0,imagecolorallocate($im,255,255,255)); $k=imagecolorallocate($im,10,10,10);
  for($i=0;$i<40;$i++) imageline($im,50+$i*18,150+(int)(60*sin($i/2)),68+$i*18,150+(int)(60*sin(($i+1)/2)),$k); ob_start(); imagepng($im); return 'data:image/png;base64,'.base64_encode((string)ob_get_clean()); };
$permits=new ClientPermit($db,'https://klinik.example');
// c1 daha önce onay vermiş: kampanyaya girmez
$r=$permits->create($actor,(object)['client'=>'c1','method'=>'link'],$now);
$permits->decide(substr($r['url'],-10),(object)['decision'=>'sign','signerName'=>'Sahip Bir','read'=>true,'signature'=>$sign(),'hash'=>$permits->open(substr($r['url'],-10),$now)['hash']],$now,[]);

$campaign=new PermitCampaign($db,'https://klinik.example');
$W=['sendStart'=>'00:00','sendEnd'=>'23:59'];
$opt=fn(array $x)=>(object)($x+$W);
fails(fn()=>$campaign->save($actor,$opt(['active'=>true,'sms'=>true,'dailyLimit'=>2,'template'=>'Bağlantısız metin']),$now),'Bağlantısız şablon kabul edildi',422);
fails(fn()=>$campaign->save($actor,$opt(['active'=>true,'sms'=>true,'dailyLimit'=>2,'template'=>'{link} {hasta}']),$now),'Tanımsız alan kabul edildi',422);
fails(fn()=>$campaign->save($actor,$opt(['active'=>true,'sms'=>true,'dailyLimit'=>2]),$now),'Telefon Bağlantısı yokken kampanya başladı',422);
fails(fn()=>$campaign->save($actor,(object)['sms'=>true,'dailyLimit'=>2,'sendStart'=>'18:00','sendEnd'=>'18:10'],$now),'30 dakikadan kısa saat aralığı kabul edildi',422);
fails(fn()=>$campaign->save($actor,(object)['sms'=>true,'dailyLimit'=>2,'sendStart'=>'25:00','sendEnd'=>'18:00'],$now),'Geçersiz saat kabul edildi',422);
$staff=$actor; $staff['role']='staff';
fails(fn()=>$campaign->get($staff,$now),'Personel kampanyayı gördü',403);
fails(fn()=>$campaign->handle($staff,(object)['action'=>'preview'],$now),'Personel önizledi',403);
// Saat aralığı (İstanbul): içindeyse bugünkü bitiş anı, dışındaysa null
$win=new ReflectionMethod(PermitCampaign::class,'window');
$at=fn(string $t)=>(new DateTimeImmutable('2026-12-03 '.$t,new DateTimeZone('Europe/Istanbul')))->getTimestamp();
ok($win->invoke(null,['send_start'=>'10:00','send_end'=>'18:00'],$at('09:59'))===null && $win->invoke(null,['send_start'=>'10:00','send_end'=>'18:00'],$at('18:00'))===null
  && $win->invoke(null,['send_start'=>'10:00','send_end'=>'18:00'],$at('10:00'))===$at('18:00'),'Gönderim saat aralığı yanlış');

$gw=new PhoneGateway($db);
// Kanallar bağımsız: WhatsApp kapalıyken yalnız SMS seçilirse kampanya başlar, WhatsApp seçilirse uyarı verir
$gw->saveSettings($actor,(object)['sms'=>true,'whatsapp'=>'off','smsInterval'=>60,'smsPerDay'=>100,'sendStart'=>'00:00','sendHours'=>16],$now);
$token=$gw->agentPair($gw->pair($actor,$now)['code'],'Tel','1','',$now)['token'];
$device=$gw->agentAuth('Bearer '.$token);
$g=$campaign->get($actor,$now);
ok($g['routes']['sms']===true && $g['routes']['whatsapp']===false,'Kanal durumu yanlış');
fails(fn()=>$campaign->save($actor,$opt(['active'=>true,'sms'=>true,'whatsapp'=>true,'dailyLimit'=>2]),$now),'WhatsApp kapalıyken WhatsApp seçimi kabul edildi',422);
$o=$campaign->save($actor,$opt(['active'=>true,'sms'=>true,'whatsapp'=>false,'dailyLimit'=>2]),$now);
ok($o['settings']['active'] && $o['stats']['queuedToday']===2 && (int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND channel='whatsapp'")->fetchColumn()===0,'Yalnız SMS kampanyası başlamadı');
// Kuyruğa alınan "gönderildi" sayılmaz: gerçek durum kuyruk/geçmişle aynı kayıtlardan gelir
ok($o['stats']['sentToday']===0 && $o['stats']['waiting']===2 && count($o['recent'])===2 && $o['recent'][0]['status']==='queued' && !str_contains(json_encode($o['recent']),'53211100'),'Kampanya sayaçları kuyruktakini gönderildi gösteriyor / son mesajlar yok: '.json_encode($o['stats']));
$hist=$gw->history($actor['partner_id'],'');
ok(count(array_filter($hist,fn($h)=>$h['kind']==='bulk' && $h['status']==='queued'))===2,'Kampanya mesajı gönderim geçmişinde yok');
// Durdur: kuyrukta bekleyenler iptal edilir (geçmişte görünür), yeniden başlatınca aynı kişiler yeniden sıraya girer
$o=$campaign->handle($actor,(object)['action'=>'stop'],$now);
ok(!$o['settings']['active'] && $o['stoppedQueued']===2 && $o['stats']['waiting']===0 && (int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND status='queued'")->fetchColumn()===0,'Durdurulan kampanyanın kuyruktaki mesajları gitmeye devam ediyor');
ok(count(array_filter($gw->history($actor['partner_id'],''),fn($h)=>$h['kind']==='bulk' && $h['status']==='cancelled' && str_contains($h['error'],'durduruldu')))===2 && (int)$db->query("SELECT COUNT(*) FROM clinic_permit_campaign_log")->fetchColumn()===0,'Durdurulan mesajlar geçmişte görünmüyor / kişiler serbest kalmadı');
$o=$campaign->save($actor,$opt(['active'=>true,'sms'=>true,'whatsapp'=>false,'dailyLimit'=>2]),$now+60);
ok($o['stats']['queuedToday']===2 && $o['stats']['waiting']===2 && (int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND status='queued'")->fetchColumn()===2,'Yeniden başlatılan kampanya kişileri sıraya almadı: '.json_encode($o['stats']));
// Telefonun o an aldığı mesaj iptal edilmez (gönderilecek); yalnız bekleyen iptal olur
$db->exec("UPDATE phone_outbox SET status='claimed',claimed_at=".($now+70)." WHERE source='bulk' AND status='queued' ORDER BY id LIMIT 1");
$o=$campaign->handle($actor,(object)['action'=>'stop'],$now+80);
ok($o['stoppedQueued']===1 && $o['stats']['sending']===1 && (int)$db->query("SELECT COUNT(*) FROM clinic_permit_campaign_log")->fetchColumn()===1,'Telefonun aldığı mesaj iptal edildi / kişi serbest kaldı');
ok(!$o['settings']['active'] && $campaign->tick($actor['partner_id'],$now+86400,true)===0,'Gönderim durdurulamadı');
$db->exec("DELETE FROM clinic_permit_campaign_log"); $db->exec("DELETE FROM phone_outbox WHERE source='bulk'");
$gw->saveSettings($actor,(object)['sms'=>true,'whatsapp'=>'assist','smsInterval'=>60,'smsPerDay'=>100,'waInterval'=>120,'waPerDay'=>100,'sendStart'=>'00:00','sendHours'=>16],$now);
$g=$campaign->get($actor,$now);
ok($g['stats']['eligible']===5 && $g['stats']['noPhone']===1 && $g['stats']['total']===8,'Uygun kişi sayısı yanlış: '.json_encode($g['stats']));
ok(str_contains($g['settings']['template'],'{link}') && $g['clinic'][0]==='Pati Veteriner Kliniği' && $g['clinic'][1]==='0222 111 22 33','Varsayılan şablon / klinik bilgisi yok');
// Önizleme: gönderilecek herkes; × ile çıkarılan listeden düşer, geri eklenebilir
$pv=$campaign->handle($actor,(object)['action'=>'preview'],$now);
$ids=array_column($pv['recipients'],'id');
ok(count($ids)===5 && !in_array('c1',$ids,true) && !in_array('c6',$ids,true) && $pv['recipients'][0]['phone']!=='','Önizleme listesi yanlış: '.json_encode($ids));
$campaign->handle($actor,(object)['action'=>'skip','client'=>'c2','skip'=>true],$now);
$campaign->handle($actor,(object)['action'=>'skip','client'=>'c2','skip'=>true],$now);
$pv=$campaign->handle($actor,(object)['action'=>'preview'],$now);
ok(count($pv['recipients'])===4 && !in_array('c2',array_column($pv['recipients'],'id'),true) && array_column($pv['skipped'],'id')===['c2'] && $campaign->get($actor,$now)['stats']['skipped']===1,'Çıkarılan kişi listede kaldı');
$campaign->handle($actor,(object)['action'=>'skip','clients'=>['c2'],'skip'=>false],$now);
ok(count($campaign->handle($actor,(object)['action'=>'preview'],$now)['recipients'])===5,'Geri eklenen kişi listeye dönmedi');
fails(fn()=>$campaign->handle($actor,(object)['action'=>'skip','clients'=>[]],$now),'Boş çıkarma kabul edildi',422);
fails(fn()=>$campaign->handle($actor,(object)['action'=>'yok'],$now),'Tanımsız işlem kabul edildi',422);
// c2 çıkarılır: hiç mesaj almaz
$campaign->handle($actor,(object)['action'=>'skip','client'=>'c2','skip'=>true],$now);

$tpl="{klinik} Tel: {klinik_telefon}\nSayın {sahip}, SMS ile bilgilendirme ve hasta bilgilerinizi görmek için KVKK ve iletişim onayı: {link}";
$out=$campaign->save($actor,$opt(['active'=>true,'sms'=>true,'whatsapp'=>true,'dailyLimit'=>2,'template'=>$tpl]),$now);
ok($out['settings']['active'] && $out['stats']['queuedToday']===2 && $out['stats']['sentToday']===0 && $out['stats']['waiting']===4 && $out['settings']['sendEnd']==='23:59','Günlük pay kuyruğa alınmadı: '.json_encode($out['stats']));
$rows=$db->query("SELECT * FROM phone_outbox WHERE source='bulk' AND source_ref LIKE 'kvkk:%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
ok(count($rows)===4 && count(array_filter($rows,fn($x)=>$x['channel']==='whatsapp'))===2,'SMS + WhatsApp kuyruğa alınmadı: '.count($rows));
ok(!array_filter($rows,fn($x)=>(int)$x['priority']!==2 || (int)$x['expires_at']<=$now),'Kampanya mesajları toplu öncelikte / bitiş saatli değil');
$body=$rows[0]['body'];
ok(str_contains($body,'Pati Veteriner Kliniği Tel: 0222 111 22 33') && str_contains($body,'Sayın Sahip ') && preg_match('~klinik\.example/o/([A-Za-z0-9]{10})\z~',$body,$m)===1,'Şablon doldurulmadı: '.$body);
ok((int)$db->query("SELECT COUNT(*) FROM clinic_client_permit WHERE created_by='KVKK onay kampanyası'")->fetchColumn()===0,'Gönderimde belge saklandı (disk)');
ok($campaign->tick($actor['partner_id'],$now+400)===0,'Günlük sınır aşıldı');
$sent=function(int $t) use ($db) { $db->exec("UPDATE phone_outbox SET status='sent',claimed_at=$t,done_at=$t WHERE source='bulk' AND status='queued'"); };
$sent($now+500);
$g=$campaign->get($actor,$now+600);
ok($g['stats']['sentToday']===4 && $g['stats']['waiting']===0 && $g['recent'][0]['status']==='sent','Gerçekten gönderilen mesajlar sayılmadı: '.json_encode($g['stats']));
// 2. gün: kuyrukta 2 aşı/randevu hatırlatması bekliyor, telefonun günlük SMS hakkı 3 → kampanyaya yalnız 1 kişilik yer kalır
$tomorrow=$now+86400;
$gw->saveSettings($actor,(object)['sms'=>true,'whatsapp'=>'assist','smsInterval'=>60,'smsPerDay'=>3,'waInterval'=>120,'waPerDay'=>100,'sendStart'=>'00:00','sendHours'=>16],$now);
foreach (['r1','r2'] as $i=>$ref) $gw->enqueue($actor['partner_id'],'sms','0532111000'.($i+1),'Aşı hatırlatması','reminder','test-'.$ref,1,$tomorrow);
ok($campaign->tick($actor['partner_id'],$tomorrow,true)===1,'Hatırlatmalar için gün payı ayrılmadı');
$missed=$db->query("SELECT client_id FROM clinic_permit_campaign_log WHERE sent_at>=$tomorrow")->fetchColumn();
$db->exec("UPDATE phone_outbox SET status='sent',claimed_at=$tomorrow,done_at=$tomorrow WHERE source='reminder'");
$gw->saveSettings($actor,(object)['sms'=>true,'whatsapp'=>'assist','smsInterval'=>60,'smsPerDay'=>100,'waInterval'=>120,'waPerDay'=>100,'sendStart'=>'00:00','sendHours'=>16],$now);
// 3. gün: 2. günün mesajı bitiş saatine kadar gitmedi (süresi doldu) → kişi yeniden sıraya alınır; tek seferde en çok 4 kişi beklemez
$db->exec("UPDATE clinic_permit_campaign SET daily_limit=10");
$d3=$tomorrow+86400;
ok($campaign->tick($actor['partner_id'],$d3,true)===2,'Kalan kişiler kuyruğa alınmadı');
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND status='expired'")->fetchColumn()===2
  && (int)$db->query("SELECT COUNT(*) FROM clinic_permit_campaign_log WHERE client_id=".$db->quote((string)$missed)." AND sent_at>=$d3")->fetchColumn()===1,'Gönderilemeyen kişi yeniden sıraya alınmadı');
$sentClients=$db->query("SELECT client_id FROM clinic_permit_campaign_log ORDER BY client_id")->fetchAll(PDO::FETCH_COLUMN);
ok(count($sentClients)===4 && !array_intersect(['c1','c2','c6'],$sentClients) && !(in_array('c3',$sentClients,true) && in_array('c7',$sentClients,true)),'Alıcı seçimi yanlış: '.implode(',',$sentClients));
$sent($d3+10);
ok($campaign->tick($actor['partner_id'],$d3+86400,true)===0,'Herkese gittikten / çıkarılan kişiye yeniden gönderildi');
// Kuyrukta bekleyen tampon: 4 kişiden fazlası aynı anda kuyruğa girmez
$campaign->handle($actor,(object)['action'=>'skip','client'=>'c2','skip'=>false],$now);
$db->exec("DELETE FROM clinic_permit_campaign_log WHERE client_id<>'c8'"); $db->exec("DELETE FROM phone_outbox WHERE source='bulk' AND body NOT LIKE '%Sahip 8%'");
$d5=$d3+2*86400;
ok($campaign->tick($actor['partner_id'],$d5,true)===4 && $campaign->tick($actor['partner_id'],$d5+1,true)===0,'Kuyruk tamponu aşıldı');
$sent($d5+10);
ok($campaign->tick($actor['partner_id'],$d5+20,true)===0,'Herkese gittikten sonra yeniden gönderildi');
$db->exec("UPDATE phone_outbox SET claimed_at=".($now-3*86400).",done_at=".($now-3*86400)." WHERE status='sent'"); // ileri tarihli test gönderimleri cihaz aralığını etkilemesin

// Onam SMS'i (öncelik 0) toplu mesajlardan önce cihaza verilir
$state2=$work->read($cookies,$now);
$cc=new ClinicConsent($db,'https://klinik.example');
$q=$cc->create($actor,(object)['patient'=>'p8','title'=>'Kısırlaştırma onamı','body'=>'Kısırlaştırma operasyonu.','method'=>'sms'],$now+5);
$r=$gw->sync($device,(object)['version'=>'1.0.0'],$now+10,null);
ok(count($r['jobs'])===1 && str_contains($r['jobs'][0]['body'],'/k/'),'Onam SMS i sırada bekledi: '.json_encode($r['jobs']));
// Günlük toplu sınırı dolu olsa da onam SMS'i gider
$db->exec("UPDATE phone_outbox SET status='sent',claimed_at=".($now+20)." WHERE source='bulk' AND channel='sms'");
$gw->saveSettings($actor,(object)['sms'=>true,'whatsapp'=>'assist','smsInterval'=>60,'smsPerDay'=>1,'waInterval'=>120,'waPerDay'=>100,'sendStart'=>'00:00','sendHours'=>16],$now);
$db->exec("UPDATE phone_outbox SET status='sent' WHERE source='manual'");
$q2=$cc->create($actor,(object)['patient'=>'p8','title'=>'Anestezi onamı','body'=>'Anestezi.','method'=>'sms'],$now+700);
$r=$gw->sync($device,(object)[],$now+720,null);
ok(count($r['jobs'])===1 && str_contains($r['jobs'][0]['body'],'Anestezi onamı'),'Günlük toplu sınırı onam SMS ini durdurdu');

// Kampanya bağlantısı açılınca form oluşur; iPhone'dan imzalanır → cihaz kaydı + şifre oluşturma (hesabı yok)
$c8=$db->query("SELECT token_hash FROM clinic_permit_campaign_log WHERE client_id='c8'")->fetchColumn();
ok($c8!==false,'c8 kampanyaya girmedi');
$body8=(string)$db->query("SELECT body FROM phone_outbox WHERE source_ref='kvkk:".$c8.":sms'")->fetchColumn();
preg_match('~/o/([A-Za-z0-9]{10})\z~',$body8,$m8);
$open=$permits->open($m8[1],$now+800);
ok(str_contains($open['doc']['notice'],'Pati Veteriner Kliniği'),'Kampanya formu oluşmadı');
ok($permits->open($m8[1],$now+801)['hash']===$open['hash'] && (int)$db->query("SELECT COUNT(*) FROM clinic_client_permit WHERE client_id='c8'")->fetchColumn()===1,'İkinci açılışta form çoğaldı');
$ua='Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';
$res=$permits->decide($m8[1],(object)['decision'=>'sign','signerName'=>'Sahip Sekiz','read'=>true,'signature'=>$sign(),'hash'=>$open['hash'],'choices'=>(object)['sms'=>true],
  'device'=>(object)['screenW'=>390,'screenH'=>844,'ratio'=>3,'tz'=>'Europe/Istanbul','lang'=>'tr-TR','touch'=>5]],$now+900,['REMOTE_ADDR'=>'198.51.100.8','HTTP_USER_AGENT'=>$ua]);
ok($res['status']==='signed' && preg_match('/\A[a-f0-9]{64}\z/',(string)($res['setup'] ?? ''))===1,'İmzadan sonra şifre oluşturma anahtarı gelmedi: '.json_encode($res));
$setup=$permits->setupPassword((object)['setup'=>$res['setup'],'password'=>'Duman2026x','password2'=>'Duman2026x'],$now+910);
ok(str_starts_with($setup['login'],'/app?telefon=05321110008'),'Şifre oluşturulmadı');
ok($db->query("SELECT m.status FROM identity_membership m WHERE m.customer_id='c8' AND m.role='customer'")->fetchColumn()==='active','Üyelik etkinleşmedi');
fails(fn()=>$permits->setupPassword((object)['setup'=>$res['setup'],'password'=>'Baska2026x','password2'=>'Baska2026x'],$now+920),'Şifre anahtarı ikinci kez kullanıldı',410);
$pid=(string)$db->query("SELECT id FROM clinic_client_permit WHERE client_id='c8'")->fetchColumn();
$doc=$permits->signedDocument($actor,$pid);
ok(($doc['device']['summary'] ?? '')==='Telefon · Apple iPhone · iOS 17.4 · Safari 17' && $doc['device']['screen']==='390×844 @3x' && $doc['device']['ip']==='198.51.100.8','Cihaz bilgisi kaydedilmedi: '.json_encode($doc['device'] ?? null));
ok(str_contains(ClientPermit::html($doc['doc'],$doc['hash'],'record',$doc),'Apple iPhone'),'Kayıt görünümünde cihaz yok');
ok($campaign->get($actor,$now+930)['stats']['signed']===1,'Onaylayan sayısı yanlış');

// Onam: SMS bağlantısıyla imzalanır → şifresi olan sahip giriş sayfasına, cihaz bilgisi onam kaydında
$link=(string)$db->query("SELECT body FROM phone_outbox WHERE source_ref LIKE 'consent:".$q2['id'].":sms:%'")->fetchColumn();
preg_match('~/k/([A-Za-z0-9]{10})~',$link,$k);
$android='Mozilla/5.0 (Linux; Android 14; SM-S911B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
$d=$cc->decideLink($k[1],(object)['decision'=>'sign','signerName'=>'Sahip Sekiz','read'=>true,'signature'=>$sign(),'hash'=>$q2['hash'],'device'=>(object)['screenW'=>412,'screenH'=>915,'ratio'=>2.625]],$now+1000,['REMOTE_ADDR'=>'203.0.113.9','HTTP_USER_AGENT'=>$android]);
ok($d['status']==='signed' && str_starts_with((string)($d['login'] ?? ''),'/app?telefon=') && !isset($d['setup']),'Şifresi olan sahip giriş adresine yönlenmedi: '.json_encode($d));
$got=$cc->get($actor,$q2['id']);
ok(($got['device']['summary'] ?? '')==='Telefon · Samsung SM-S911B · Android 14 · Chrome 131' && $got['device']['ip']==='203.0.113.9','Onam cihaz bilgisi yok: '.json_encode($got['device'] ?? null));
// Klinikte (aynı cihazda) imzada şifre adımı çıkmaz
$q3=$cc->create($actor,(object)['patient'=>'p8','title'=>'Klinikte onam','body'=>'X.'],$now+1100);
$in=$cc->signInClinic($actor,$q3['id'],(object)['decision'=>'sign','signerName'=>'Sahip Sekiz','agree'=>true,'signature'=>$sign(),'hash'=>$q3['hash']],$now+1110,['HTTP_USER_AGENT'=>'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) Safari/604.1']);
ok(!isset($in['setup']) && !isset($in['login']) && ($cc->get($actor,$q3['id'])['device']['type'] ?? '')==='Tablet','Klinikte imza cihazı / şifre adımı yanlış');
// Başka klinikte şifreli hesabı olan sahip SMS bağlantısıyla imzalar → hesabı bu kliniğe bağlanır, giriş adresine yönlenir
$data=$work->read($cookies,$now+1200); $st=$data['state']; $st->patients[]=(object)['id'=>'p4','branch'=>'merkez','owner'=>'c4','name'=>'Pamuk','species'=>'Köpek'];
$api->save($cookies,$actor['membership_id'],$now+1200,(object)['revision'=>$data['revision'],'state'=>$st]);
$db->prepare("INSERT INTO identity_account(id,kind,identifier,password_hash) VALUES (?,'phone','+905321110004',?)")->execute([bin2hex(random_bytes(16)),password_hash('baska-klinik-sifre',PASSWORD_DEFAULT)]);
$q4=$cc->create($actor,(object)['patient'=>'p4','title'=>'Aşı onamı','body'=>'Aşı.','method'=>'sms'],$now+1210);
preg_match('~/k/([A-Za-z0-9]{10})~',(string)$db->query("SELECT body FROM phone_outbox WHERE source_ref LIKE 'consent:".$q4['id'].":sms:%'")->fetchColumn(),$k4);
$d4=$cc->decideLink($k4[1],(object)['decision'=>'sign','signerName'=>'Sahip Dört','read'=>true,'signature'=>$sign(),'hash'=>$q4['hash']],$now+1220,['REMOTE_ADDR'=>'203.0.113.4','HTTP_USER_AGENT'=>$android]);
ok(($d4['login'] ?? '')==='/app?telefon=05321110004' && !isset($d4['setup']),'Başka klinikteki hesap bağlanmadı: '.json_encode($d4));
ok((int)$db->query("SELECT COUNT(*) FROM identity_membership m JOIN identity_account a ON a.id=m.account_id WHERE a.identifier='+905321110004' AND m.customer_id='c4' AND m.status='active'")->fetchColumn()===1,'Bağlanan üyelik etkin değil');
// Kullanıcı aracısı ayrıştırma
foreach ([
  ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0','Bilgisayar · Windows 10/11 · Edge 131'],
  ['Mozilla/5.0 (Linux; Android 13; Redmi Note 12 Build/TKQ1) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36','Telefon · Xiaomi Redmi Note 12 · Android 13 · Chrome 120'],
  ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36','Telefon · Android cihaz · Android 10 · Chrome 131'],
] as [$u,$want]) { $s=SignDevice::summary(SignDevice::parse($u)); ok($s===$want,'UA ayrıştırma: '.$s.' ≠ '.$want); }
$hint=SignDevice::capture(['HTTP_USER_AGENT'=>'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'],(object)['model'=>'SM-A546E','platformVersion'=>'14.0.0'],$now);
ok($hint['brand']==='Samsung' && $hint['model']==='SM-A546E' && $hint['osVersion']==='10','İstemci ipucu modeli alınmadı: '.json_encode($hint));

// Eşzamanlı: 6 süreç aynı anda kampanyayı çalıştırır → günlük sınır aşılmaz; aynı bağlantı aynı anda 6 kez açılır → tek form
$db->exec("DELETE FROM clinic_permit_campaign_log"); $db->exec("DELETE FROM phone_outbox WHERE source='bulk'");
$db->exec("UPDATE clinic_permit_campaign SET daily_limit=3,last_run=0");
$gw->saveSettings($actor,(object)['sms'=>true,'whatsapp'=>'assist','smsInterval'=>60,'smsPerDay'=>100,'waInterval'=>120,'waPerDay'=>100,'sendStart'=>'00:00','sendHours'=>16],$now);
$dsn=getenv('VETNET_TEST_DSN');
$code='require "'.__DIR__.'/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); echo (new VetNet\Cpanel\PermitCampaign($db,"https://klinik.example"))->tick($argv[1],time()+5*86400);';
$procs=[]; for($i=0;$i<6;$i++) $procs[]=popen('VETNET_TEST_DSN='.escapeshellarg($dsn).' php -r '.escapeshellarg($code).' '.escapeshellarg($actor['partner_id']).' 2>&1','r');
$outs=array_map(fn($h)=>trim(stream_get_contents($h).(pclose($h)?'':'')),$procs);
ok(array_sum(array_map('intval',$outs))===3 && (int)$db->query('SELECT COUNT(*) FROM clinic_permit_campaign_log')->fetchColumn()===3,'Eşzamanlı çalıştırmada sınır aşıldı: '.json_encode($outs));
$one=(string)$db->query("SELECT body FROM phone_outbox WHERE source='bulk' AND channel='sms' LIMIT 1")->fetchColumn();
preg_match('~/o/([A-Za-z0-9]{10})\z~',$one,$mo);
$code='require "'.__DIR__.'/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); try { echo (new VetNet\Cpanel\ClientPermit($db,"https://klinik.example"))->open($argv[1],time())["hash"]; } catch (Throwable $e) { echo "ERR ".$e->getMessage(); }';
$procs=[]; for($i=0;$i<6;$i++) $procs[]=popen('VETNET_TEST_DSN='.escapeshellarg($dsn).' php -r '.escapeshellarg($code).' '.$mo[1].' 2>&1','r');
$outs=array_map(fn($h)=>trim(stream_get_contents($h).(pclose($h)?'':'')),$procs);
ok(count(array_unique($outs))===1 && preg_match('/\A[a-f0-9]{64}\z/',$outs[0])===1,'Eşzamanlı açılışta hata: '.json_encode($outs));
$cid=$db->query("SELECT client_id FROM clinic_permit_campaign_log WHERE token_hash='".hash('sha256',$mo[1])."'")->fetchColumn();
ok((int)$db->query("SELECT COUNT(*) FROM clinic_client_permit WHERE client_id=".$db->quote((string)$cid)." AND status='pending'")->fetchColumn()===1,'Eşzamanlı açılışta form çoğaldı');
// Süresi geçen kampanya bağlantısı
$db->exec("UPDATE clinic_permit_campaign_log SET sent_at=sent_at-".(40*86400)." WHERE permit_id IS NULL");
$old=$db->query("SELECT body FROM phone_outbox WHERE source='bulk' AND channel='sms' AND body NOT LIKE '%".$mo[1]."' LIMIT 1")->fetchColumn();
preg_match('~/o/([A-Za-z0-9]{10})\z~',(string)$old,$mx);
fails(fn()=>$permits->open($mx[1],time()),'Süresi geçen kampanya bağlantısı açıldı',410);
// Onaylayan / reddeden kişiye tekrar mesaj gitmez: aynı numara başka müşteri kaydında olsa da; kuyruktayken başka yoldan yanıt verirse mesaj kapanır
$db->exec("DELETE FROM clinic_permit_campaign_log"); $db->exec("DELETE FROM phone_outbox WHERE source='bulk'"); $db->exec("DELETE FROM clinic_permit_campaign_skip");
$db->exec("UPDATE clinic_permit_campaign SET daily_limit=100,last_run=0");
$rd=$permits->create($actor,(object)['client'=>'c5','method'=>'link'],$now);
$permits->decide(substr($rd['url'],-10),(object)['decision'=>'decline','signerName'=>'Sahip Beş','read'=>true,'signature'=>$sign(),'hash'=>$permits->open(substr($rd['url'],-10),$now)['hash']],$now,[]);
ok($db->query("SELECT status FROM clinic_client_permit WHERE client_id='c5' ORDER BY created_at DESC LIMIT 1")->fetchColumn()==='declined','c5 reddi kaydedilmedi');
// c6: onay veren c1 ile aynı numara (mükerrer kayıt / aile)
$db->exec("UPDATE clinic_record SET record_data=JSON_SET(record_data,'$.phone','05321110001') WHERE collection='clients' AND record_id='c6'");
$db->exec("UPDATE clinic_record SET content_hash=UNHEX(SHA2(record_data,256)) WHERE collection='clients' AND record_id='c6'");
$answered=$db->query("SELECT DISTINCT client_id FROM clinic_client_permit WHERE status IN ('signed','declined')")->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('c1',$answered,true) && in_array('c5',$answered,true),'Yanıtlayan kişiler hazırlanamadı');
// Sabit gündüz saati: gerçek saat gece yarısına yakınsa +1 saatlik adım sessiz saate düşüp sonucu değiştirmesin
$tA=(new DateTimeImmutable('today 10:00',new DateTimeZone('Europe/Istanbul')))->modify('+6 days')->getTimestamp(); $total=0;
for($i=0;$i<6;$i++){ $total+=$campaign->tick($actor['partner_id'],$tA+$i*300,true); $db->exec("UPDATE phone_outbox SET status='sent',done_at=".($tA+$i*300)." WHERE source='bulk' AND status='queued' AND source_ref NOT LIKE 'kvkk:%'"); }
$logged=$db->query("SELECT client_id,phone FROM clinic_permit_campaign_log")->fetchAll(PDO::FETCH_KEY_PAIR);
ok(!array_intersect(array_keys($logged),$answered) && !isset($logged['c6']),'Onaylayan/reddeden kişiye ya da aynı numaralı kayda tekrar mesaj sıralandı: '.json_encode($logged));
$answeredPhones=$db->query("SELECT DISTINCT phone FROM clinic_client_permit WHERE status IN ('signed','declined') AND phone<>''")->fetchAll(PDO::FETCH_COLUMN);
$kv=$db->query("SELECT phone FROM phone_outbox WHERE source='bulk' AND source_ref LIKE 'kvkk:%'")->fetchAll(PDO::FETCH_COLUMN);
ok(!array_intersect($kv,$answeredPhones),'Yanıt vermiş numaraya kampanya mesajı kuyruğa girdi');
// Kuyrukta bekleyen kişi bu arada klinikteki bağlantıdan onaylar → mesajı gönderilmeden kapanır, tekrar sıraya alınmaz
$q=$db->query("SELECT o.id,l.client_id FROM phone_outbox o JOIN clinic_permit_campaign_log l ON o.source_ref=CONCAT('kvkk:',l.token_hash,':sms') WHERE o.status='queued' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok($q!==false,'Kuyrukta bekleyen kampanya mesajı yok');
$rx=$permits->create($actor,(object)['client'=>$q['client_id'],'method'=>'link'],$tA);
$permits->decide(substr($rx['url'],-10),(object)['decision'=>'sign','signerName'=>'Sahip','read'=>true,'signature'=>$sign(),'hash'=>$permits->open(substr($rx['url'],-10),$tA)['hash']],$tA,[]);
$campaign->tick($actor['partner_id'],$tA+3600,true);
$st=$db->query("SELECT status,error FROM phone_outbox WHERE id=".(int)$q['id'])->fetch(PDO::FETCH_ASSOC);
ok($st['status']==='cancelled' && str_contains($st['error'],'yanıtladı'),'Yanıt veren kişinin bekleyen kampanya mesajı kapanmadı: '.json_encode($st));
$campaign->tick($actor['partner_id'],$tA+86400*2,true);
ok((int)$db->query("SELECT COUNT(*) FROM clinic_permit_campaign_log WHERE client_id=".$db->quote($q['client_id']))->fetchColumn()===1,'Yanıt veren kişi yeniden sıraya alındı');
// Açık kampanya neden göndermiyor: kampanya saati dışındaysa kart bunu ve ne zaman devam edeceğini yazar
$h=(int)(new DateTimeImmutable('now',new DateTimeZone('Europe/Istanbul')))->format('G');
$db->prepare("UPDATE clinic_permit_campaign SET active=1,send_start=?,send_end=? WHERE partner_id=?")->execute([sprintf('%02d:00',($h+2)%22),sprintf('%02d:59',($h+2)%22),$actor['partner_id']]);
$w=$campaign->get($actor,time())['why'];
ok(is_array($w) && $w[0]==='Kampanya saati dışında' && $w[2]===true && str_contains($w[1],'kendiliğinden devam eder'),'Kampanya saati dışında olduğu kartta yazmıyor: '.json_encode($w));
$db->prepare("UPDATE clinic_permit_campaign SET send_start='00:00',send_end='23:59' WHERE partner_id=?")->execute([$actor['partner_id']]);
$w=$campaign->get($actor,time())['why'];
ok(is_array($w) && $w[0]!=='Kampanya saati dışında','Kampanya saati içindeyken dışında yazıyor: '.json_encode($w));
echo "PASS KVKK onay kampanyası: bağımsız kanal, önizleme/çıkarma, saat aralığı, öncelik payı, yeniden deneme, tampon, şablon, günlük sınır, tek telefon tek mesaj, belge açılışta, onam önceliği, şifre oluşturma/giriş, cihaz kaydı, eşzamanlı, yanıtlayana/aynı numaraya tekrar yok\n";
