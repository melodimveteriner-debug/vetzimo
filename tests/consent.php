<?php
declare(strict_types=1);
// Dijital onam: klinik hazırlar, metin mühürlenir; hasta sahibi yalnız kendi formunu görür ve imzalar;
// imzalı form tekrar imzalanamaz/iptal edilemez; başka sahip erişemez; klinikte imza ve reddetme çalışır.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,ClinicConsent};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
function fails(callable $fn,string $message,?int $code=null): void { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($message.' (kod '.$e->getCode().': '.$e->getMessage().')'); return; } throw new LogicException($message); }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Consent Test','05551000076','consent@example.test','Consent-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('e',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000076','Consent-test-secret-42','192.0.2.70',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$data=$work->read($dealer,$now); $state=$data['state'];
$state->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Sahip','phone'=>'05551000077'],(object)['id'=>'c2','branch'=>'merkez','name'=>'Başka','phone'=>'05551000078']];
$state->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Minnoş','species'=>'Kedi','owner'=>'c1'],(object)['id'=>'p2','branch'=>'merkez','name'=>'Karabaş','species'=>'Köpek','owner'=>'c2']];
$api->save($dealer,$scope,$now,(object)['revision'=>$data['revision'],'state'=>$state]);
$owner=function(string $phone,string $customer,string $secret) use($identity,$actor,$scope,$now,$login,$cookies){
  $token=explode('/',$identity->invite($actor,$scope,(object)['phone'=>$phone,'name'=>'Sahip','role'=>'customer','branchId'=>'merkez','customerId'=>$customer,'method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)['vaccines'=>'read','appointments'=>'read','shares'=>'read']],$now)['link'])[2];
  $identity->redeem((object)['token'=>$token,'password'=>$secret],$now);
  return $identity->actor($cookies($login->signIn($phone,$secret,'192.0.2.71',$now)),$now);
};
$o1=$owner('05551000077','c1','Owner-secret-42'); $o2=$owner('05551000078','c2','Owner-secret-43');
$c=new ClinicConsent($db);
$png='data:image/png;base64,'.base64_encode((function(){ $i=imagecreatetruecolor(400,150); imagefill($i,0,0,0xffffff); imageline($i,10,100,380,40,0); ob_start(); imagepng($i); return ob_get_clean(); })());
$f=$c->create($actor,(object)['patient'=>'p1','recordType'=>'surgery','recordId'=>'s1','title'=>'Ameliyat ve anestezi onamı','body'=>"Minnoş için kısırlaştırma.\nRiskler anlatıldı."],$now);
ok($f['status']==='pending' && $f['customer']==='c1' && $f['intact']===true && strlen($f['hash'])===64,'Onam oluşturulamadı');
fails(fn()=>$c->create($actor,(object)['patient'=>'yok','title'=>'X','body'=>'Y'],$now),'Olmayan hasta için onam açıldı',404);
ok(count($c->list($actor,['patient'=>'p1'])['items'])===1 && !isset($c->list($actor,[])['items'][0]['signature']),'Klinik listesi hatalı');
// Sahip: yalnız kendi formu
ok(count($c->ownerList($o1))===1 && count($c->ownerList($o2))===0,'Sahip listesi başka sahibin formunu gösterdi');
fails(fn()=>$c->get($o2,$f['id']),'Başka sahip formu açtı',404);
fails(fn()=>$c->ownerDecide($o2,$f['id'],(object)['decision'=>'sign','signerName'=>'Kötü Niyet','agree'=>true,'signature'=>$png,'hash'=>$f['hash']],$now,[]),'Başka sahip imzaladı',404);
// Eksik imza / okumadım / sürüm uyuşmazlığı reddedilir
fails(fn()=>$c->ownerDecide($o1,$f['id'],(object)['decision'=>'sign','signerName'=>'Ayşe Sahip','agree'=>true,'signature'=>'','hash'=>$f['hash']],$now,[]),'İmzasız onay kabul edildi',422);
fails(fn()=>$c->ownerDecide($o1,$f['id'],(object)['decision'=>'sign','signerName'=>'Ayşe Sahip','agree'=>false,'signature'=>$png,'hash'=>$f['hash']],$now,[]),'Okudum onayı olmadan kabul edildi',422);
fails(fn()=>$c->ownerDecide($o1,$f['id'],(object)['decision'=>'sign','signerName'=>'Ayşe Sahip','agree'=>true,'signature'=>$png,'hash'=>str_repeat('0',64)],$now,[]),'Farklı sürüm imzalandı',409);
$s=$c->ownerDecide($o1,$f['id'],(object)['decision'=>'sign','signerName'=>'Ayşe Sahip','agree'=>true,'signature'=>$png,'hash'=>$f['hash']],$now,['REMOTE_ADDR'=>'192.0.2.71','HTTP_USER_AGENT'=>'Test']);
ok($s['status']==='signed' && $s['channel']==='portal' && $s['signerIp']==='192.0.2.71' && $s['signature']===$png,'İmza saklanmadı');
fails(fn()=>$c->ownerDecide($o1,$f['id'],(object)['decision'=>'decline','signerName'=>'Ayşe Sahip'],$now,[]),'İmzalı form yeniden yanıtlandı',409);
fails(fn()=>$c->cancel($actor,$f['id'],$now),'İmzalı form iptal edildi',409);
// Metin veritabanında değiştirilirse bütünlük bozuk görünür
$db->prepare('UPDATE clinic_consent SET body=CONCAT(body,"!") WHERE id=?')->execute([$f['id']]);
ok($c->get($actor,$f['id'])['intact']===false,'Değiştirilmiş metin fark edilmedi');
// Klinikte imza ve reddetme, iptal
$g=$c->create($actor,(object)['patient'=>'p2','recordType'=>'stay','title'=>'Yatış onamı','body'=>'Yatış koşulları.'],$now);
$g=$c->signInClinic($actor,$g['id'],(object)['decision'=>'sign','signerName'=>'Başka Sahip','agree'=>true,'signature'=>$png,'hash'=>$g['hash']],$now,[]);
ok($g['status']==='signed' && $g['channel']==='clinic','Klinikte imza çalışmadı');
$h=$c->create($actor,(object)['patient'=>'p1','title'=>'Genel tedavi onamı','body'=>'Tedavi.'],$now);
$h=$c->ownerDecide($o1,$h['id'],(object)['decision'=>'decline','signerName'=>'Ayşe Sahip','reason'=>'Ücreti düşünmek istiyorum'],$now,[]);
ok($h['status']==='declined' && $h['note']==='Ücreti düşünmek istiyorum','Reddetme saklanmadı');
$k=$c->create($actor,(object)['patient'=>'p1','title'=>'İptal edilecek','body'=>'X'],$now);
ok($c->cancel($actor,$k['id'],$now)['status']==='cancelled' && count($c->ownerList($o1))===2,'İptal edilen form sahibe görünüyor');
fails(fn()=>$c->get($o1,$k['id']),'İptal formu sahip açtı',404);
// SMS bağlantısı (hat yok → bağlantı elle paylaşılır), hesapsız imza, tek kullanım; yüz yüze imza
$c=new ClinicConsent($db,'https://klinik.example');
$m=$c->create($actor,(object)['patient'=>'p2','recordType'=>'surgery','title'=>'Ameliyat onamı','body'=>'Riskler.','method'=>'sms'],$now);
ok($m['delivery']['status']==='manual' && preg_match('~\Ahttps://klinik\.example/k/([A-Za-z0-9]{10})\z~',$m['delivery']['url'],$mm) && str_contains($m['delivery']['share'],'klinik.example/k/'),'SMS bağlantısı üretilmedi');
$open=$c->openLink($mm[1],$now);
ok($open['title']==='Ameliyat onamı' && $open['hash']===$m['hash'] && str_contains(ClinicConsent::linkPage($open),'pmForm'),'Bağlantı sayfası açılmadı');
fails(fn()=>$c->decideLink($mm[1],(object)['decision'=>'sign','signerName'=>'Başka Sahip','read'=>false,'signature'=>$png,'hash'=>$m['hash']],$now,[]),'Okumadan imza kabul edildi',422);
ok($c->decideLink($mm[1],(object)['decision'=>'sign','signerName'=>'Başka Sahip','read'=>true,'signature'=>$png,'hash'=>$m['hash']],$now,['REMOTE_ADDR'=>'192.0.2.9'])['status']==='signed','Bağlantıyla imza olmadı');
ok($c->get($actor,$m['id'])['channel']==='sms','İmza kanalı yanlış');
fails(fn()=>$c->openLink($mm[1],$now),'Kullanılmış bağlantı yeniden açıldı',410);
fails(fn()=>$c->create($actor,(object)['patient'=>'p2','title'=>'E','body'=>'E','method'=>'email'],$now)['delivery'],'E-postasız sahibe e-posta gönderildi',422);
$e=$c->create($actor,(object)['patient'=>'p2','title'=>'E-posta onamı','body'=>'Metin.'],$now);
$sent=$c->sendLink($actor,$e['id'],'email',(object)['email'=>'sahip@example.test'],$now);
ok(in_array($sent['status'],['email_sent','email_failed'],true),'E-posta yolu çalışmadı');
$c->openLink(substr($sent['url'],-10),$now+5);
fails(fn()=>$c->openLink(substr($sent['url'],-10),$now+ClinicConsent::LINK_TTL+1),'Süresi dolmuş bağlantı açıldı',410);
$y=$c->create($actor,(object)['patient'=>'p2','title'=>'Yüz yüze','body'=>'Metin.','method'=>'in-person'],$now);
fails(fn()=>$c->signInClinic($actor,$y['id'],(object)['decision'=>'sign','inPerson'=>true,'signerName'=>'Başka Sahip','agree'=>true,'signature'=>$png,'hash'=>$y['hash']],$now,[]),'Kimlik doğrulaması olmadan yüz yüze imza',422);
$y=$c->signInClinic($actor,$y['id'],(object)['decision'=>'sign','inPerson'=>true,'verifiedInPerson'=>true,'signerName'=>'Başka Sahip','agree'=>true,'signature'=>$png,'hash'=>$y['hash']],$now,[]);
ok($y['channel']==='in-person' && str_starts_with($y['note'],'Kimlik yüz yüze doğrulandı'),'Yüz yüze imza kaydı yanlış');
// Sahipsiz hayvan: hasta kaydı olmadan, getiren kişinin bilgileriyle; SMS bağlantısı getiren kişiye gider
$before=[count($c->ownerList($o1)),count($c->ownerList($o2))];
fails(fn()=>$c->create($actor,(object)['stray'=>true,'title'=>'S','body'=>'S','contact'=>(object)['name'=>'Ali','phone'=>'123']],$now),'Geçersiz telefonla sahipsiz form açıldı',422);
fails(fn()=>$c->create($actor,(object)['patient'=>'','title'=>'S','body'=>'S'],$now),'Hastasız sahipli form açıldı',422);
$st=$c->create($actor,(object)['stray'=>true,'patient'=>'','recordType'=>'general','title'=>'Sahipsiz hayvan teslim formu','body'=>"FORM BİLGİLERİ\nHayvan: SAHİPSİZ · Kedi\nT.C. kimlik no: 10000000146",
  'method'=>'sms','contact'=>(object)['name'=>'Deneme Getiren','phone'=>'0555 100 00 99']],$now);
ok($st['customer']==='' && $st['patient']==='' && ($st['stray'] ?? false) && $st['contact']['name']==='Deneme Getiren' && $st['delivery']['status']==='manual','Sahipsiz form oluşmadı');
ok(str_contains($st['delivery']['whatsappLink'] ?? '', '905551000099'),'Bağlantı getiren kişinin telefonuna hazırlanmadı');
$row=array_values(array_filter($c->list($actor,[])['items'],fn($i)=>$i['id']===$st['id']))[0] ?? null;
ok($row && $row['stray']===true && $row['contact']==='Deneme Getiren','Listede getiren kişi görünmüyor');
ok([count($c->ownerList($o1)),count($c->ownerList($o2))]===$before,'Sahipsiz form bir hasta sahibine göründü');
$again=$c->sendLink($actor,$st['id'],'whatsapp',(object)[],$now);
ok(str_contains($again['whatsappLink'],'905551000099'),'Yeniden gönderim getiren kişiye gitmedi');
$sid=substr($again['url'],-10);
ok($c->decideLink($sid,(object)['decision'=>'sign','signerName'=>'Deneme Getiren','read'=>true,'signature'=>$png,'hash'=>$st['hash']],$now,[])['status']==='signed','Sahipsiz form bağlantıyla imzalanmadı');
$sp=$c->create($actor,(object)['stray'=>true,'patient'=>'p1','title'=>'Kayıtlı sahipsiz','body'=>'X','method'=>'clinic','contact'=>(object)['name'=>'Gönüllü Kişi','phone'=>'05551000098']],$now);
ok($sp['patient']==='p1' && $sp['customer']==='' && $sp['contact']['phone']==='+905551000098','Hasta kaydıyla sahipsiz form hatalı');
// Antet: logo, klinik adı, adres ve telefon forma eklenir; imza sayfasında görünür
$legal=new VetNet\Cpanel\ClinicLegal($db,'https://klinik.example');
$logo='data:image/png;base64,'.base64_encode((function(){ $i=imagecreatetruecolor(64,64); imagefill($i,0,0,0x3355aa); ob_start(); imagepng($i); return ob_get_clean(); })());
$legal->saveProfile($actor,(object)['company'=>(object)['klinik'=>'Deneme Veteriner Kliniği','adres'=>'Deneme Cad. No:5, Odunpazarı / Eskişehir','telefon'=>'0222 111 22 33'],'logo'=>$logo],$now);
$lh=$c->get($actor,$st['id'])['letterhead'];
ok($lh['name']==='Deneme Veteriner Kliniği' && $lh['address']==='Deneme Cad. No:5, Odunpazarı / Eskişehir' && $lh['phone']==='0222 111 22 33' && preg_match('~\A/yasal/[a-z0-9]{12}/logo\?v=\d+\z~',(string)$lh['logo']),'Antet eksik');
$ln=$c->create($actor,(object)['patient'=>'p2','title'=>'Antetli','body'=>'Metin.','method'=>'sms'],$now);
$page=ClinicConsent::linkPage($c->openLink(substr($ln['delivery']['url'],-10),$now));
ok(str_contains($page,'Deneme Veteriner Kliniği') && str_contains($page,'Deneme Cad. No:5') && str_contains($page,'/yasal/') && str_contains($page,'0222 111 22 33'),'İmza sayfasında antet yok');
ok(($c->get($o2,$ln['id'])['letterhead']['name'] ?? '')==='Deneme Veteriner Kliniği','Hasta sahibi portalında antet yok');
// Eşzamanlı: 6 süreç aynı anda sahipsiz form açar (iletişim tablosu ilk kez kurulurken bile)
$db->exec('DROP TABLE IF EXISTS clinic_consent_contact');
$dsn=getenv('VETNET_TEST_DSN'); $procs=[];
$code='require "'.__DIR__.'/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $a=unserialize(base64_decode($argv[1])); $c=new VetNet\Cpanel\ClinicConsent($db);
  $r=$c->create($a,(object)["stray"=>true,"title"=>"Eşzamanlı","body"=>"X".$argv[2],"method"=>"clinic","contact"=>(object)["name"=>"Kişi ".$argv[2],"phone"=>"0555100010".$argv[2]]],time()); echo $r["contact"]["name"];';
for($i=0;$i<6;$i++) $procs[]=popen('VETNET_TEST_DSN='.escapeshellarg($dsn).' php -r '.escapeshellarg($code).' '.escapeshellarg(base64_encode(serialize($actor))).' '.$i.' 2>&1','r');
$outs=array_map(fn($h)=>stream_get_contents($h).(pclose($h)?'':''),$procs);
foreach($outs as $i=>$o) ok($o==='Kişi '.$i,'Eşzamanlı sahipsiz form hatası: '.$o);
ok(count(array_filter($c->list($actor,[])['items'],fn($i)=>($i['stray'] ?? false) && str_starts_with((string)$i['contact'],'Kişi ')))===6,'Eşzamanlı formların hepsi listelenmedi');
// Telefon hattı açıkken: SMS, WhatsApp ve e-posta bağlantılarının hepsi açılır; yeniden gönderim (10 dk sınırı) ilk bağlantıyı bozmaz;
// biri imzalayınca hepsi kapanır; aynı anda gönderim ve imza.
$gw=new VetNet\Cpanel\PhoneGateway($db);
$gw->saveSettings($actor,(object)['sms'=>true,'whatsapp'=>'assist','smsInterval'=>75,'smsPerDay'=>100,'waInterval'=>120,'waPerDay'=>100,'sendStart'=>'08:00','sendHours'=>12],$now);
$gw->agentPair($gw->pair($actor,$now)['code'],'Tel','1','',$now);
$c=new ClinicConsent($db,'https://klinik.example');
$q=$c->create($actor,(object)['patient'=>'p2','recordType'=>'surgery','title'=>'Kısırlaştırma onamı','body'=>'Kısırlaştırma operasyonu.','method'=>'sms'],$now);
ok($q['delivery']['status']==='queued','Onam SMS i kuyruğa alınmadı: '.json_encode($q['delivery']));
$smsBody=(string)$db->query("SELECT body FROM phone_outbox WHERE source_ref LIKE 'consent:".$q['id'].":sms:%'")->fetchColumn();
ok(preg_match('~klinik\.example/k/([A-Za-z0-9]{10}) \(72 saat~u',$smsBody,$sm)===1,'SMS metninde bağlantı yok: '.$smsBody);
ok($c->openLink($sm[1],$now)['title']==='Kısırlaştırma onamı','SMS bağlantısı ilk tıklamada açılmadı');
fails(fn()=>$c->sendLink($actor,$q['id'],'sms',(object)[],$now+30),'10 dakika içinde ikinci SMS kuyruğa alındı',429);
ok($c->openLink($sm[1],$now+31)['hash']===$q['hash'],'Kuyruğa alınamayan yeniden gönderim ilk SMS bağlantısını bozdu');
$wa=$c->sendLink($actor,$q['id'],'whatsapp',(object)[],$now+40);
ok($wa['status']==='assist','WhatsApp kuyruğa alınmadı: '.$wa['status']);
$waBody=(string)$db->query("SELECT body FROM phone_outbox WHERE source_ref LIKE 'consent:".$q['id'].":whatsapp:%'")->fetchColumn();
ok(str_contains($waBody,substr($wa['url'],8)),'WhatsApp metninde bağlantı yok');
$em=$c->sendLink($actor,$q['id'],'email',(object)['email'=>'sahip@example.test'],$now+50);
foreach (['SMS'=>$sm[1],'WhatsApp'=>substr($wa['url'],-10),'e-posta'=>substr($em['url'],-10)] as $k=>$t) {
  ok($c->openLink($t,$now+60)['hash']===$q['hash'],$k.' bağlantısı sonraki gönderimden sonra açılmadı');
  ok($c->openLink($t,$now+61)['hash']===$q['hash'],$k.' bağlantısı ikinci açılışta açılmadı');
}
ok($c->decideLink(substr($wa['url'],-10),(object)['decision'=>'sign','signerName'=>'Başka Sahip','read'=>true,'signature'=>$png,'hash'=>$q['hash']],$now+70,[])['status']==='signed','WhatsApp bağlantısıyla imza olmadı');
foreach ([$sm[1],substr($em['url'],-10)] as $t) fails(fn()=>$c->openLink($t,$now+71),'İmzadan sonra diğer bağlantı açık kaldı',410);
try { $c->openLink($sm[1],$now+72); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(),'zaten yanıtlandı'),'İmzalı form bağlantısı anlaşılır mesaj vermedi'); }
// İptal edilen formun bağlantısı kapanır
$x=$c->create($actor,(object)['patient'=>'p2','title'=>'İptal onamı','body'=>'X.','method'=>'email','email'=>'sahip@example.test'],$now);
$c->cancel($actor,$x['id'],$now+1);
fails(fn()=>$c->openLink(substr($x['delivery']['url'],-10),$now+2),'İptal edilen formun bağlantısı açıldı',410);
// Eşzamanlı: 6 süreç aynı forma aynı anda e-posta bağlantısı üretir → hepsi açılır; 6 süreç aynı anda imzalar → yalnız biri imzalar
$z=$c->create($actor,(object)['patient'=>'p2','title'=>'Eşzamanlı onam','body'=>'Z.'],$now);
$code='require "'.__DIR__.'/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $a=unserialize(base64_decode($argv[1])); $c=new VetNet\Cpanel\ClinicConsent($db,"https://klinik.example");
  echo substr($c->sendLink($a,$argv[2],"email",(object)["email"=>"sahip@example.test"],time())["url"],-10);';
$procs=[]; for($i=0;$i<6;$i++) $procs[]=popen('VETNET_TEST_DSN='.escapeshellarg($dsn).' php -r '.escapeshellarg($code).' '.escapeshellarg(base64_encode(serialize($actor))).' '.$z['id'].' 2>&1','r');
$toks=array_map(fn($h)=>trim(stream_get_contents($h).(pclose($h)?'':'')),$procs);
foreach ($toks as $t) ok(preg_match('/\A[A-Za-z0-9]{10}\z/',$t)===1 && $c->openLink($t,time())['hash']===$z['hash'],'Eşzamanlı üretilen bağlantı açılmadı: '.$t);
$sign='require "'.__DIR__.'/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $c=new VetNet\Cpanel\ClinicConsent($db);
  try { echo $c->decideLink($argv[1],(object)["decision"=>"sign","signerName"=>"Başka Sahip","read"=>true,"signature"=>file_get_contents($argv[2]),"hash"=>$argv[3]],time(),[])["status"]; } catch (RuntimeException $e) { echo "x"; }';
$pngFile=tempnam(sys_get_temp_dir(),'sig'); file_put_contents($pngFile,$png);
$procs=[]; foreach ($toks as $t) $procs[]=popen('VETNET_TEST_DSN='.escapeshellarg($dsn).' php -r '.escapeshellarg($sign).' '.$t.' '.escapeshellarg($pngFile).' '.$z['hash'].' 2>&1','r');
$res=array_map(fn($h)=>trim(stream_get_contents($h).(pclose($h)?'':'')),$procs); unlink($pngFile);
ok(count(array_filter($res,fn($r)=>$r==='signed'))===1 && count(array_filter($res,fn($r)=>$r==='x'))===5,'Eşzamanlı imzada tek imza kuralı bozuldu: '.json_encode($res));
echo "PASS Dijital onam: mühürlü metin, sahip yalıtımı, imza doğrulama, sürüm denetimi, değişmezlik, klinikte imza, red ve iptal, sahipsiz hayvan, antet, eşzamanlı, çok kanallı bağlantılar (SMS+WhatsApp+e-posta), yeniden gönderim, eşzamanlı gönderim ve imza\n";
