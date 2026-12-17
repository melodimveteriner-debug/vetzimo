<?php
declare(strict_types=1);
// SMS'ler varsayılan olarak Türkçe karakterle gider (demo, yeni ve mevcut tüm bayiler):
//  - Yeni bayi: "Türkçe karakterleri sadeleştir" kapalı.
//  - Eski kayıtta işaretli kalmış kutu (bayi bu sürümden sonra seçmedi) herkeste kapalı sayılır.
//  - Bayi kendisi açarsa açık kalır, başka ayar kaydı onu bozmaz; kapatırsa kapanır.
//  - Netgsm'e Türkçe karakterli metin TURKISH kodlamayla (155/150) gider; açıkken sadeleşmiş metin gider.
//  - 6 süreç aynı anda eski kayıtlı 6 bayinin ayarını okur: hepsi kapalı.
//  - Ekranda yanlış "70 karakter" bilgisi kalmadı.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,IdentityApi,PhoneGateway,Commerce,SmsProvider,AddonPackages};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');

if (($argv[1] ?? '')==='read') { echo (new PhoneGateway($db))->settings($argv[2])['smsAscii'] ? 'ascii' : 'tr'; exit(0); }

ok(PhoneGateway::DEFAULTS['smsAscii']===false,'Varsayılan hâlâ sadeleştirme');
(new Installer($db,dirname(__DIR__)))->install('Türkçe Klinik','05551000882','turkce@example.test','Turkce-test-secret-42');
// Gönderim saat penceresine (07:00–23:00 TR) bağlı kalmasın: test günün öğle saatinde çalışır.
$now=strtotime(gmdate('Y-m-d').' 09:00:00 UTC'); $login=new DealerLogin($db,str_repeat('q',32)); $identity=new IdentityApi($db);
$l=$login->signIn('05551000882','Turkce-test-secret-42','192.0.2.182',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $partner=$actor['partner_id'];
$gw=new PhoneGateway($db); $sp=new SmsProvider($db);
ok($gw->settings($partner)['smsAscii']===false,'Yeni bayide sadeleştirme açık');

// Eski kayıtlar: kutu işaretli kaydedilmiş (sürüm öncesi) → kapalı sayılır
$legacy=['sms'=>true,'smsVia'=>'vetzimo','smsViaSet'=>true,'smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>true,'sendStart'=>'07:00','sendHours'=>16];
$ins=$db->prepare('INSERT INTO phone_gateway (partner_id,settings,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE settings=VALUES(settings)');
$ins->execute([$partner,json_encode($legacy),$now]);
ok($gw->settings($partner)['smsAscii']===false,'Eski kayıtta işaretli kutu kapanmadı');
$others=[]; for ($i=0;$i<6;$i++) { $others[]=$p='eski-bayi-'.$i; $ins->execute([$p,json_encode($legacy),$now]); }
$procs=[]; foreach ($others as $i=>$p) $procs[]=proc_open([PHP_BINARY,__FILE__,'read',$p],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN'),'MOCK_PORT'=>(string)$port]);
foreach ($procs as $i=>$h) { $o=trim((string)stream_get_contents($pipes[$i][1])); $e=trim((string)stream_get_contents($pipes[$i][2])); proc_close($h); ok($o==='tr','Eşzamanlı okuma '.$i.': '.$o.' '.$e); }
$db->exec("DELETE FROM phone_gateway WHERE partner_id LIKE 'eski-bayi-%'");

// Gönderim: Türkçe karakter korunur, TURKISH kodlama
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'BRAND','optOut'=>'Ret: iys.org.tr']);
(new AddonPackages($db))->add($partner,'vsms',5000,'Paket','grant:tr',$now);
$sentNow=fn()=>json_decode((string)file_get_contents($base.'/__state'),true)['sent']??[];
$before=count($sentNow());
$gw->enqueue($partner,'sms','05321230101','Sayın Ayşe, Pamuk için aşı günü yarın. İyi günler.','reminder','tr:1',1,$now);
$sp->dispatch($now,50);
$s=array_slice($sentNow(),$before); ok(count($s)===1,'Mesaj gitmedi: '.count($s));
ok(str_contains($s[0]['text'],'Sayın Ayşe') && str_contains($s[0]['text'],'İyi günler') && $s[0]['encoding']==='TURKISH','Türkçe karakter korunmadı: '.json_encode($s[0],JSON_UNESCAPED_UNICODE));
$plan=SmsProvider::plan(str_repeat('a',153).'ş'); ok($plan['encoding']==='TURKISH' && $plan['segments']===1,'155 karakterlik Türkçe tek parça değil');

// Bayi kendisi açarsa açık kalır; başka kayıtta bozulmaz; kapatırsa kapanır
$open=['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>5000,'smsInterval'=>60,'sendStart'=>'07:00','sendHours'=>16,'whatsapp'=>'off'];
$gw->saveSettings($actor,(object)($open+['smsAscii'=>true]),$now);
ok($gw->settings($partner)['smsAscii']===true,'Bayinin açtığı sadeleştirme kaydedilmedi');
$gw->saveSettings($actor,(object)($open+['smsAscii'=>true,'smsPerDay'=>4000]),$now);
ok($gw->settings($partner)['smsAscii']===true,'Başka ayar kaydı bayi seçimini bozdu');
$before=count($sentNow());
$gw->enqueue($partner,'sms','05321230102','Sayın Ayşe, randevunuz yarın.','reminder','tr:2',1,$now);
$sp->dispatch($now+1,50);
$s=array_slice($sentNow(),$before); ok(count($s)===1 && str_contains($s[0]['text'],'Sayin Ayse'),'Açıkken sadeleşmedi: '.json_encode($s,JSON_UNESCAPED_UNICODE));
$gw->saveSettings($actor,(object)($open+['smsAscii'=>false]),$now);
ok($gw->settings($partner)['smsAscii']===false,'Bayi kapatınca kapanmadı');

// Arayüz: yanlış 70 karakter bilgisi kalmadı, yeni metin 13 dilde
$root=dirname(__DIR__).'/public/';
$ui=(string)file_get_contents($root.'phone-gateway-ui.js'); $app=(string)file_get_contents($root.'app.js');
ok(!str_contains($ui,'Türkçe karakterli SMS 70') && !str_contains($app,'Türkçe karakterli SMS 70'),'Ekranda yanlış 70 karakter bilgisi kaldı');
ok(str_contains($ui,'155 karakterlik tek SMS') && str_contains($app,'Türkçe karakterli SMS 155 karakterde'),'Yeni metin yok');
ok(str_contains($ui,'checked:s.smsAscii!==false') ,'Kutu sunucu ayarını göstermiyor');
preg_match('/text:" \(ş→s, ğ→g, ı→i\) · "\+tr\("([^"]+)"\)/u',$ui,$m); ok(isset($m[1]),'Arayüz metni bulunamadı');
foreach (['en','de','es','fa','fr','id','it','ja','ko','nl','pt','ru','zh'] as $lang) {
    $d=json_decode((string)file_get_contents($root."ui-copy/$lang.json"),true);
    ok(($d[$m[1]] ?? '')!=='' && $d[$m[1]]!==$m[1],"$lang çevirisi eksik");
}
echo "PASS Türkçe karakter: varsayılan kapalı sadeleştirme, eski kayıtlar (6 süreç), TURKISH kodlama, bayi seçimi korunur, 70 karakter metni düzeldi\n";
