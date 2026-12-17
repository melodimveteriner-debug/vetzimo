<?php
declare(strict_types=1);
// SMS spam koruması (operatör / Google Mesajlar süzgeçleri, İYS-BTK saatleri) — sahte Netgsm sunucusuna karşı uçtan uca:
//  - Kendi uzun belirteçli bağlantılarımız (#aktivasyon/64 karakter) kısa, okunur "alanadi/k/xxxxxxxxxx" olur; aynı bağlantı = aynı kod;
//    kod yalnız kayıtlı adrese çözülür; kısaltma servisleri (bit.ly) hiç kullanılmaz.
//  - Gönderen kimliği: klinik adı metinde yoksa başa eklenir, varsa ikinci kez eklenmez; "!!!" → "!".
//  - Toplu mesaj: bit.ly ve birden çok bağlantı reddedilir (yasal ret satırı sayılmaz); aynı kişiye 24 saatte 1, 30 günde 4;
//    KVKK onay kampanyası bu sınırdan muaf; 8 süreç aynı anda aynı kişiye toplu mesaj → yalnız 1 kabul.
//  - Yasal saat: hatırlatma 08:30-21:00, toplu 09:00-20:00 (Türkiye); klinik 07:00 seçse bile erken gitmez; şifre/kod her saatte gider.
//  - Küresel hız: tüm bayilerin toplamı dakikada GLOBAL_BULK_PER_MINUTE toplu mesajı aşmaz; hatırlatma/şifre bu sınıra takılmaz.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,IdentityApi,PhoneGateway,Commerce,SmsProvider,AddonPackages,SmsCompliance};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');

if (($argv[1] ?? '')==='bulk') { // çoklu süreç işçisi: aynı kişiye toplu mesaj
    try { (new PhoneGateway($db))->enqueue($argv[2],'sms','05329990001','Sayın Ali, kliniğimiz bayramda açıktır. Kampanya '.$argv[3].'.','bulk','par:'.$argv[3],2,time()); echo 'ok'; }
    catch (RuntimeException $e) { echo $e->getCode()===429 ? 'cap' : 'err:'.$e->getMessage(); }
    exit(0);
}
$state=fn()=>json_decode((string)file_get_contents($base.'/__state'),true);
$at=static fn(string $local)=>(new DateTimeImmutable($local,new DateTimeZone('Europe/Istanbul')))->getTimestamp();

// ── 1) Birim kuralları
ok(SmsCompliance::clean('Harika haber!!! Geliyor musunuz???')==='Harika haber! Geliyor musunuz?','Art arda ünlem/soru sadeleşmedi');
ok(SmsCompliance::brand('Sayın Ali, aşı günü yarın.','Melodim Veteriner')==='Melodim Veteriner: Sayın Ali, aşı günü yarın.','Kimlik eklenmedi');
ok(SmsCompliance::brand('Melodim Veteriner: aşı günü yarın.','Melodim Veteriner')==='Melodim Veteriner: aşı günü yarın.','Kimlik iki kez eklendi');
ok(SmsCompliance::brand('MELODİM kliniği: aşı günü yarın.','Melodim Veteriner')!=='' && SmsCompliance::brand('VetZimo: kodunuz 123','Melodim')==='VetZimo: kodunuz 123','VetZimo/ad içeren metne ek yapıldı');
ok(SmsCompliance::linkCount("Bilgi: klinik.com/a\nRet: iys.org.tr")===1,'Yasal ret satırı bağlantı sayıldı');
foreach (['Detay: bit.ly/x1'=>'kısaltma','Bak: a.com/x ve b.com/y'=>'iki bağlantı'] as $txt=>$why) {
    try { SmsCompliance::bulkGuard($txt); $acc=true; } catch (RuntimeException) { $acc=false; }
    ok(!$acc,"Toplu mesajda $why kabul edildi");
}
SmsCompliance::bulkGuard("Kampanya: klinik.com/k\nRet: iys.org.tr");

// Yasal saat penceresi (sabit zamanlarla; kural açık)
SmsCompliance::$enforceHours=true;
$wide=['sendStart'=>'07:00','sendHours'=>15]; // klinik 07:00-22:00 seçti
ok(PhoneGateway::untilWindow($wide,$at('2026-03-10 07:30'),1)===60*60,'07:30 hatırlatma 08:30\'a ertelenmedi');
ok(PhoneGateway::untilWindow($wide,$at('2026-03-10 07:30'),2)===90*60,'07:30 toplu 09:00\'a ertelenmedi');
ok(PhoneGateway::untilWindow($wide,$at('2026-03-10 08:45'),1)===0 && PhoneGateway::untilWindow($wide,$at('2026-03-10 08:45'),2)===15*60,'08:45 hatırlatma/toplu ayrımı yanlış');
ok(PhoneGateway::untilWindow($wide,$at('2026-03-10 20:30'),1)===0 && PhoneGateway::untilWindow($wide,$at('2026-03-10 20:30'),2)>0,'20:30 toplu kapanmadı veya hatırlatma kapandı');
ok(PhoneGateway::untilWindow($wide,$at('2026-03-10 21:10'),1)===(11*60+20)*60,'21:10 hatırlatma ertesi 08:30\'a ertelenmedi');
ok(PhoneGateway::untilWindow(['sendStart'=>'10:00','sendHours'=>9],$at('2026-03-10 09:30'),2)===30*60,'Kliniğin 10:00 başlangıcı uygulanmadı');
ok(PhoneGateway::untilWindow(['sendStart'=>'22:00','sendHours'=>2],$at('2026-03-10 12:00'),2)===0,'Kesişim yokken yasal pencere uygulanmadı');
ok(PhoneGateway::untilWindow(['sendStart'=>'22:00','sendHours'=>2],$at('2026-03-10 23:00'),2)>0,'Kesişim yokken gece gönderime izin verildi');
ok(SmsCompliance::legalWait(0,$at('2026-03-10 03:00'))===0,'Şifre/kod gece bekletildi');

// ── 2) Kurulum
SmsCompliance::$enforceHours=false;
(new Installer($db,dirname(__DIR__)))->install('Kuyruk Klinik','05551000881','kuyruk@example.test','Kuyruk-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db);
$l=$login->signIn('05551000881','Kuyruk-test-secret-42','192.0.2.181',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $partner=$actor['partner_id'];
$sp=new SmsProvider($db); $gw=new PhoneGateway($db);
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'BRAND','optOut'=>'Ret: iys.org.tr']);
(new AddonPackages($db))->add($partner,'vsms',5000,'Paket','grant:spam',$now);
$gw->saveSettings($actor,(object)['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>false,'sendStart'=>'07:00','sendHours'=>15,'whatsapp'=>'off'],$now);
$row=fn(int $id)=>$db->query('SELECT * FROM phone_outbox WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);

// ── 3) Kısa bağlantı + kimlik
$long='https://vetzimo.test/app#aktivasyon/'.str_repeat('ab12',16);
$id=$gw->enqueue($partner,'sms','05321230001','Ekibimize davet edildiniz. Hesabınızı açmak için: '.$long.' (24 saat geçerli).','manual','invite:t1',0,$now);
$b=$row($id)['body'];
ok(preg_match('~^Kuyruk Klinik: Ekibimize davet edildiniz\. Hesabınızı açmak için: vetzimo\.test/k/([A-Za-z0-9]{10}) \(24 saat geçerli\)\.$~u',$b,$m)===1,'Kısa bağlantı/kimlik yanlış: '.$b);
ok(SmsCompliance::resolveLink($db,$m[1],$now)===$long,'Kısa bağlantı hedefe çözülmedi');
ok(SmsCompliance::shortLinks($db,'x '.$long,$now)==='x vetzimo.test/k/'.$m[1],'Aynı bağlantıya farklı kod verildi');
ok(SmsCompliance::resolveLink($db,'zzzzzzzzzz',$now)===null && SmsCompliance::resolveLink($db,'../etc',$now)===null,'Geçersiz kod çözüldü');
ok(SmsCompliance::resolveLink($db,$m[1],$now+31*86400)===null,'Süresi dolan kısa bağlantı çözüldü');
ok(SmsCompliance::shortLinks($db,'Onay: vetzimo.test/o/AbCdEf1234',$now)==='Onay: vetzimo.test/o/AbCdEf1234','Zaten kısa olan bağlantı değişti');
ok(SmsProvider::plan($b)['encoding']==='TURKISH','Türkçe harfler korunmadı');

// ── 4) Toplu mesaj alıcı sınırı
$gw->enqueue($partner,'sms','05321230002','Sayın Ali, bayramda açığız.','bulk','b:1',2,$now);
try { $gw->enqueue($partner,'sms','05321230002','Sayın Ali, yeni hizmetimiz başladı.','bulk','b:2',2,$now); $acc=true; } catch (RuntimeException $e) { $acc=$e->getCode()!==429; }
ok(!$acc,'Aynı gün ikinci toplu mesaj kabul edildi');
ok($gw->enqueue($partner,'sms','05321230002','Sayın Ali, KVKK onayınız: vetzimo.test/o/AbCdEf1234','bulk','kvkk:c1:1',2,$now)>0,'KVKK kampanyası alıcı sınırına takıldı');
ok($gw->enqueue($partner,'sms','05321230002','Sayın Ali, aşı günü yarın.','reminder','r:1',1,$now)>0,'Hatırlatma toplu sınırına takıldı');
for ($d=1;$d<=3;$d++) $db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,via,status) VALUES (?,'sms','+905321230003',?,'bulk',?,2,?,'netgsm','sent')")->execute([$partner,"Eski $d",'old:'.$d,$now-$d*5*86400]);
ok($gw->enqueue($partner,'sms','05321230003','Sayın Veli, bayramda açığız.','bulk','b:3',2,$now)>0,'30 günde 4. toplu mesaj reddedildi');
$db->prepare("UPDATE phone_outbox SET created_at=? WHERE source_ref='b:3'")->execute([$now-2*86400]);
try { $gw->enqueue($partner,'sms','05321230003','Sayın Veli, yeni hizmet.','bulk','b:4',2,$now); $acc=true; } catch (RuntimeException $e) { $acc=$e->getCode()!==429; }
ok(!$acc,'30 günde 5. toplu mesaj kabul edildi');
try { $gw->enqueue($partner,'sms','05321230004','Kampanya bit.ly/abc','bulk','b:5',2,$now); $acc=true; } catch (RuntimeException $e) { $acc=$e->getCode()!==422; }
ok(!$acc,'Kısaltma bağlantılı toplu mesaj kuyruğa girdi');

// ── 5) 8 süreç aynı anda aynı kişiye toplu mesaj → tek kabul
$procs=[];$pipes=[];
for ($w=0;$w<8;$w++) $procs[]=proc_open([PHP_BINARY,__FILE__,'bulk',$partner,(string)$w],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$w],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN'),'MOCK_PORT'=>(string)$port]);
$res=[]; foreach ($procs as $w=>$p) { $res[]=trim((string)stream_get_contents($pipes[$w][1])); $e=stream_get_contents($pipes[$w][2]); proc_close($p); ok($e==='','Paralel işçi hata verdi: '.$e); }
ok(count(array_keys($res,'ok'))===1 && count(array_keys($res,'cap'))===7,'Eşzamanlı toplu mesaj sınırı aşıldı: '.json_encode($res));
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE phone='+905329990001' AND source='bulk'")->fetchColumn()===1,'Kuyrukta birden çok toplu mesaj var');

// ── 6) Yasal saat + küresel hız: gönderim (dispatch) davranışı
SmsCompliance::$enforceHours=true;
$db->exec("UPDATE phone_outbox SET status='cancelled' WHERE status='queued'");
$night=$at(date('Y-m-d',$now).' 03:00'); $early=$at(date('Y-m-d',$now).' 08:45'); $day=$at(date('Y-m-d',$now).' 10:00');
$code=$gw->enqueue($partner,'sms','05321230010','Doğrulama kodunuz: 123456','manual','code:1',0,$now);
$rem=$gw->enqueue($partner,'sms','05321230011','Sayın Ayşe, Pamuk için aşı günü yarın.','reminder','r:2',1,$now);
$blk=$gw->enqueue($partner,'sms','05321230012','Sayın Can, bayramda açığız.','bulk','b:6',2,$now);
$db->exec("UPDATE phone_outbox SET created_at=0 WHERE id IN ($code,$rem,$blk)");
$sp->dispatch($night,50);
ok($row($code)['status']==='sent' && $row($rem)['status']==='queued' && $row($blk)['status']==='queued','03:00: kod gitmeli, hatırlatma/toplu beklemeli');
$sp->dispatch($early,50);
ok($row($rem)['status']==='sent' && $row($blk)['status']==='queued','08:45: hatırlatma gitmeli, toplu beklemeli');
// küresel sınır dolu: başka bayilerin son dakikada çıkan toplu mesajları
$ins=$db->prepare("INSERT INTO phone_outbox (partner_id,channel,phone,body,source,source_ref,priority,created_at,claimed_at,via,status) VALUES (?,'sms',?,'x','bulk',?,2,?,?,'netgsm','sent')");
for ($i=0;$i<SmsProvider::GLOBAL_BULK_PER_MINUTE;$i++) $ins->execute(['p'.($i%40),sprintf('+90532%07d',8000000+$i),'g:'.$i,$day-30,$day-30]);
ok($sp->globalBulkRoom($day)===0,'Küresel hak hesaplanmadı');
$sp->dispatch($day,50);
ok($row($blk)['status']==='queued','Küresel sınır doluyken toplu mesaj gitti');
ok($sp->globalBulkRoom($day+61)===SmsProvider::GLOBAL_BULK_PER_MINUTE,'Küresel hak bir dakika sonra açılmadı');
$sp->dispatch($day+61,50);
ok($row($blk)['status']==='sent','10:01: toplu mesaj gitmedi');
$sent=array_column($state()['sent'],'text');
ok((bool)array_filter($sent,fn($t)=>str_starts_with($t,'Kuyruk Klinik: Sayın Can')),'Toplu mesaj kimlikle gitmedi');
SmsCompliance::$enforceHours=false;
echo "PASS SMS spam koruması: kısa bağlantı, kimlik, toplu içerik kuralları, alıcı sınırı (8 süreç), yasal saatler, küresel hız\n";
