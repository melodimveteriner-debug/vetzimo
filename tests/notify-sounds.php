<?php
declare(strict_types=1);
// Bildirim sesleri: yeni sesler (kuş, kedi, köpek, damla, marimba, kristal, pati, melodi) seçilebilir; dosyaları web, Android ve iOS
// paketinde var ve geçerli WAV. Android 1.2.0+ sürüme seçilen ses kendi kanalıyla ("vzx_<ses>_<tür>") gider; eski sürüme yeni ses
// gönderilmez (sistem sesi, eski "vzs_<tür>" kanalı aynen), eski seslerde eski sürüm davranışı hiç değişmez. iPhone'a ses adı .wav ile gider,
// sessiz cihazda ses yoktur. 6 eşzamanlı işçi kuyruğu boşaltırken her cihaza tam bir bildirim, doğru kanal ve sesle gider.
use VetNet\Cpanel\{Database,Installer,DealerLogin,IdentityApi,AppHub,AppPush};
require __DIR__.'/bootstrap.php';
foreach (['AppPush','AppHub','DeliveryNotice','ClinicAlerts'] as $c) require_once dirname(__DIR__).'/src/'.$c.'.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$config=['encryptionKey'=>base64_encode(str_repeat('k',32))];
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');

// Alt süreç: kuyruğu işler, giden istekleri ortak dosyaya yazar.
if (($argv[1]??'')==='work') {
    $log=$argv[2]; $go=(float)$argv[3];
    $push=new AppPush($db,$config);
    $push->transport=function(string $u,array $h,string $b) use ($log){ if(!str_contains($u,'oauth2')) file_put_contents($log,json_encode([$u,$h,$b])."\n",FILE_APPEND|LOCK_EX);
        return str_contains($u,'oauth2')?[200,'{"access_token":"t","expires_in":3600}']:[200,'{}']; };
    while (microtime(true)<$go) usleep(2000);
    for ($i=0;$i<4;$i++) { $push->work(time()); usleep(20000); }
    exit(0);
}

$root=dirname(__DIR__);
$new=['vz_bird','vz_cat','vz_dog','vz_drop','vz_marimba','vz_crystal','vz_paw','vz_tune'];
ok(count(array_intersect($new,AppHub::SOUNDS))===8 && AppHub::SOUNDS_V12===$new,'Yeni sesler listede değil');
ok(array_slice(AppHub::SOUNDS,0,4)===['default','vz_chime','vz_soft','vz_alert'] && AppHub::SOUNDS[count(AppHub::SOUNDS)-1]==='silent','Eski seslerin sırası/varlığı bozuldu');
$pbx=file_get_contents($root.'/apps/mobile/ios/App/App.xcodeproj/project.pbxproj');
$hub=file_get_contents($root.'/public/settings-hub.js');
foreach (array_merge(['vz_chime','vz_soft','vz_alert'],$new) as $s) {
    foreach (['public/sounds','apps/mobile/android/app/src/main/res/raw','apps/mobile/ios/App/App'] as $dir) {
        $f="$root/$dir/$s.wav"; ok(is_file($f),"Ses dosyası yok: $dir/$s.wav");
        $h=file_get_contents($f,false,null,0,44); $u=unpack('a4riff/Vsize/a4wave/a4fmt/Vfl/vfmt/vch/Vrate/Vbyte/vblock/vbits',$h);
        ok($u['riff']==='RIFF' && $u['wave']==='WAVE' && $u['fmt']===1 && $u['ch']===1 && $u['rate']===44100 && $u['bits']===16,"Geçersiz WAV: $dir/$s.wav");
        $sec=(filesize($f)-44)/88200; ok($sec>0.2 && $sec<=1.6,"Ses kısa değil ($sec sn): $s");
    }
    ok(substr_count($pbx,"/* $s.wav in Resources */")===2 && substr_count($pbx,"path = $s.wav;")===1,"iOS paketine eklenmedi: $s");
    if ($s!=='vz_chime' && $s!=='vz_soft' && $s!=='vz_alert') ok(preg_match('/'.$s.': "[^"]+"/u',$hub)===1,"Ayarlarda ses adı yok: $s");
}
ok(is_file($root.'/public/sounds/vz_bird.wav') && md5_file($root.'/public/sounds/vz_cat.wav')===md5_file($root.'/apps/mobile/android/app/src/main/res/raw/vz_cat.wav'),'Web ve Android ses dosyaları farklı');

// Kurulum: bir bayi; 4 cihaz
(new Installer($db,$root))->install('Ses Test','05551000188','ses@example.test','Ses-test-secret-4242');
$now=time();
$l=(new DealerLogin($db,str_repeat('u',32)))->signIn('05551000188','Ses-test-secret-4242','192.0.2.188',$now);
$cookies=[VetNet\Cpanel\SessionRepository::SESSION_COOKIE=>$l['token'],VetNet\Cpanel\SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new IdentityApi($db))->actor($cookies,$now);
$hub=new AppHub($db,$config);
$tok=['old'=>str_repeat('a',140),'new'=>str_repeat('b',140),'ios'=>str_repeat('c',64),'nw2'=>str_repeat('d',140),'b4'=>str_repeat('e',140),'b3'=>str_repeat('f',140)];
$hub->register($actor,'s-old',(object)['platform'=>'android','provider'=>'fcm','token'=>$tok['old']],$now);                         // eski uygulama: sürüm bildirmez
$hub->register($actor,'s-new',(object)['platform'=>'android','provider'=>'fcm','token'=>$tok['new'],'appVersion'=>'1.2.0'],$now);
$hub->register($actor,'s-ios',(object)['platform'=>'ios','provider'=>'apns','token'=>$tok['ios'],'appVersion'=>''],$now);
$hub->register($actor,'s-nw2',(object)['platform'=>'android','provider'=>'fcm','token'=>$tok['nw2'],'appVersion'=>'1.10.3'],$now);
// Görünen sürümü aynı kalan yeni derleme ("1.1.1 (4)") yeni sesleri alır; eski derleme (3) almaz.
$hub->register($actor,'s-b4',(object)['platform'=>'android','provider'=>'fcm','token'=>$tok['b4'],'appVersion'=>'1.1.1 (4)'],$now);
$hub->register($actor,'s-b3',(object)['platform'=>'android','provider'=>'fcm','token'=>$tok['b3'],'appVersion'=>'1.1.1 (3)'],$now);
$c=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($c,$pem);
$e=openssl_pkey_new(['curve_name'=>'prime256v1','private_key_type'=>OPENSSL_KEYTYPE_EC]); openssl_pkey_export($e,$p8);
(new AppPush($db,$config))->saveSettings((object)['fcmCredential'=>json_encode(['type'=>'service_account','project_id'=>'vz-test','private_key'=>$pem,'client_email'=>'x@vz-test.iam.gserviceaccount.com']),
    'apnsKey'=>$p8,'apnsKeyId'=>'KEY1234567','apnsTeamId'=>'TEAM123456','apnsTopic'=>'com.vetzimo.app']);
try { $hub->preferences($actor,'s-new',(object)['muted'=>[],'sound'=>'vz_hacker']); } catch (Throwable) {}
ok($db->query("SELECT COUNT(*) FROM app_device WHERE sound NOT IN ('default')")->fetchColumn()==0,'Listede olmayan ses kaydedildi');

$round=function(string $sound,string $cat,int $workers=1) use ($db,$hub,$actor,$config,&$now) {
    $hub->preferences($actor,'s-new',(object)['muted'=>[],'sound'=>$sound]);
    $now++;
    $hub->notify($actor['account_id'],$actor['membership_id'],'dealer',$cat,'Yeni bildirim','Klinik','/clinic','ses-'.$sound.'-'.$now,$now);
    $log=tempnam(sys_get_temp_dir(),'vzs'); $go=microtime(true)+0.6; $procs=[];
    $pipes=[];
    for ($i=0;$i<$workers;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'work',$log,(string)$go],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,getenv());
    foreach ($procs as $i=>$pr) { $err=stream_get_contents($pipes[$i][1]).stream_get_contents($pipes[$i][2]); $code=proc_close($pr); ok($code===0,'İşçi hata verdi: '.$err); }
    $out=array_map(fn($x)=>json_decode($x,true),array_filter(explode("\n",(string)file_get_contents($log))));
    unlink($log); return $out;
};
$by=function(array $calls,string $t){ return array_values(array_filter($calls,fn($c)=>str_contains($c[2],$t) || str_contains($c[0],rawurlencode($t)))); };
$android=function(array $c){ return json_decode($c[2],true)['message']['android']['notification']; };
$aps=function(array $c){ return json_decode($c[2],true)['aps']; };

// 1) Yeni ses (kedi), 6 eşzamanlı işçi
$calls=$round('vz_cat','appointments',6);
ok(count($calls)===count($tok),'6 işçide gönderim sayısı yanlış (çift ya da eksik): '.count($calls));
foreach ($tok as $k=>$t) ok(count($by($calls,$t))===1,"Cihaza tam bir bildirim gitmedi: $k");
$o=$android($by($calls,$tok['old'])[0]); $n=$android($by($calls,$tok['new'])[0]); $n2=$android($by($calls,$tok['nw2'])[0]); $i=$aps($by($calls,$tok['ios'])[0]);
ok($o['channel_id']==='vzs_appointments' && $o['default_sound']===true && !isset($o['sound']),'Eski Android sürümüne yeni ses gönderildi (sessiz kalma riski): '.json_encode($o));
ok($n['channel_id']==='vzx_vz_cat_appointments' && $n['sound']==='vz_cat' && $n['default_sound']===false,'1.2.0 Android cihaza kedi sesi/kanalı gitmedi: '.json_encode($n));
ok($n2['channel_id']==='vzx_vz_cat_appointments','1.10.3 sürümü 1.2.0\'dan eski sayıldı');
ok($android($by($calls,$tok['b4'])[0])['channel_id']==='vzx_vz_cat_appointments','1.1.1 (4) derlemesine kedi sesi/kanalı gitmedi');
ok($android($by($calls,$tok['b3'])[0])['channel_id']==='vzs_appointments','1.1.1 (3) eski derlemesine yeni ses gönderildi');
ok(($i['sound']??'')==='vz_cat.wav' && ($i['alert']['title']??'')!=='','iPhone\'a kedi sesi gitmedi: '.json_encode($i));

// 2) Her yeni ses ve tür için kanal kimliği
foreach (['vz_bird'=>'vaccines','vz_dog'=>'payments','vz_tune'=>'security'] as $s=>$cat) {
    $calls=$round($s,$cat,2);
    ok(count($calls)===count($tok),"Gönderim sayısı yanlış: $s");
    ok($android($by($calls,$tok['new'])[0])['channel_id']==="vzx_{$s}_$cat" && $android($by($calls,$tok['old'])[0])['channel_id']==="vzs_$cat","Kanal yanlış: $s");
    ok($aps($by($calls,$tok['ios'])[0])['sound']==="$s.wav","iPhone sesi yanlış: $s");
}
// 3) Eski ses: eski sürümde davranış değişmedi (ses adı + eski kanal); yeni sürüm kendi kanalıyla
$calls=$round('vz_chime','stock');
$o=$android($by($calls,$tok['old'])[0]); $n=$android($by($calls,$tok['new'])[0]);
ok($o['channel_id']==='vzs_stock' && $o['sound']==='vz_chime' && $o['default_sound']===false,'Eski sürümde çan sesi davranışı değişti: '.json_encode($o));
ok($n['channel_id']==='vzx_vz_chime_stock' && $n['sound']==='vz_chime','Yeni sürümde çan sesi kanalı yanlış');
// 4) Sistem sesi ve sessiz
$calls=$round('default','labs');
foreach (['old','new','nw2','b4','b3'] as $k) { $x=$android($by($calls,$tok[$k])[0]); ok($x['channel_id']==='vzs_labs' && $x['default_sound']===true && !isset($x['sound']),"Sistem sesi yanlış: $k"); }
ok($aps($by($calls,$tok['ios'])[0])['sound']==='default','iPhone sistem sesi yanlış');
$calls=$round('silent','messages');
ok(!isset($aps($by($calls,$tok['ios'])[0])['sound']) && isset($aps($by($calls,$tok['ios'])[0])['alert']),'Sessizde iPhone\'a ses gitti ya da bildirim düşmedi');
ok($android($by($calls,$tok['new'])[0])['channel_id']==='vzs_messages','Sessizde yeni sürüm kanalı yanlış');

// 5) İstemci: kanal/ses kodu yerinde (eski sürüm korunur)
$nb=file_get_contents($root.'/public/native-bridge.js');
ok(str_contains($nb,'"vzx_" + sound + "_"') && str_contains($nb,'window.VZAndroid?.hasSound?.(sound) === true') && str_contains($nb,'id: "vzs_" + id'),'Android kanal kodu eksik');
$ma=file_get_contents($root.'/apps/mobile/android/app/src/main/java/com/vetzimo/app/MainActivity.java');
ok(str_contains($ma,'public String appVersion()') && str_contains($ma,'public boolean hasSound(String name)'),'Android uygulama sürüm/ses köprüsü eksik');
$bg=file_get_contents($root.'/apps/mobile/android/app/build.gradle');
ok(preg_match('/versionName "1\.1\.1"/',$bg)===1 && preg_match('/versionCode (\d+)/',$bg,$vc) && (int)$vc[1]>=4,'Android görünen sürüm 1.1.1 / derleme 4+ değil');
ok(str_contains($ma,'versionName + " (" + code + ")"'),'Android sürüm köprüsü derleme numarasını bildirmiyor');
ok(str_contains($nb,'Number(f.build) > b') && str_contains($nb,'store.get("apk-skip") !== skip'),'Aynı sürümde derleme numarasıyla güncelleme uyarısı yok');
$mf=json_decode((string)@file_get_contents($root.'/public/download/manifest.json'),true)['files']['android']??null;
if ($mf) ok($mf['file']==='VetZimo-1.1.1.apk' && $mf['version']==='1.1.1' && (int)($mf['build']??0)===(int)$vc[1],'İndirme merkezi manifestinde Android derleme numarası yanlış');
echo "PASS notify-sounds: 11 ses × 3 paket geçerli, eski/yeni sürüm kanalları doğru, 6 eşzamanlı işçide çift/eksik yok\n";
