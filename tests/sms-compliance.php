<?php
declare(strict_types=1);
// SMS uyumu (BTK / İYS / ticari ileti / operatör süzgeçleri) — sahte Netgsm sunucusuna karşı uçtan uca:
//  - Metin sadeleştirme: · • “ ” … emoji, görünmez karakter ve bölünmez boşluk kalkar; Türkçe harfler korunur; Unicode'a düşmez.
//  - Ticari ileti: işletme adı + ücretsiz ret satırı eklenir (iki kez eklenmez); bilgilendirme iletisine eklenmez.
//  - Mesaj başına İYS süzgeci: bilgilendirme her zaman NONE, ticari ileti merkezin seçtiği İYS kontrolüyle gider.
//  - Toplu önizleme uyarıları (temizlendi, kısaltılmış bağlantı, büyük harf, ünlem, ticari ifade, ticari ileti, telefon hattı)
//    ve "Metni tek tıkla düzelt" metni; önizleme ve gönderim aynı metni kullanır (kanıt bozulmaz).
//  - Doğum günü kutlaması ticaridir: ticari ileti onayı olmayan müşteriye SMS gitmez.
//  - 4 süreç aynı anda kuyruğa alır ve gönderir: her mesaj bir kez gider, hepsi temiz, İYS türü satır başına doğru, kredi doğru düşer.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,PhoneGateway,BulkClinicMessages,Commerce,SmsProvider,AddonPackages,SmsCompliance,AppointmentReminders};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$key=base64_encode(str_repeat('k',32));
$port=(int)(getenv('MOCK_PORT') ?: 18980);
$base='http://127.0.0.1:'.$port;
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');

// ── çoklu süreç işçileri
if (($argv[1] ?? '')==='enqueue') {
    $gw=new PhoneGateway($db); $w=(int)$argv[3];
    for ($i=0;$i<25;$i++) {
        $commercial=$i%3===0;
        $gw->enqueue($argv[2],'sms',sprintf('0532%07d',7000000+$w*100+$i),"Sayın Sahip $w-$i · “aşı” günü… 🐶\u{00A0}yarın",$commercial?'bulk':'reminder','cmp:'.$w.':'.$i,$commercial?2:1,time(),null,'',$commercial?'11':'');
    }
    echo 'ok'; exit(0);
}
if (($argv[1] ?? '')==='dispatch') { echo (new SmsProvider($db))->dispatch(time()+(int)($argv[2]??0),500); exit(0); }
$state=fn()=>json_decode((string)file_get_contents($base.'/__state'),true);
$parallel=function(array $args,int $n): array { $procs=[];$pipes=[];$out=[];
    for ($w=0;$w<$n;$w++) $procs[]=proc_open([PHP_BINARY,__FILE__,...array_map(fn($a)=>str_replace('{w}',(string)$w,$a),$args)],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$w],null,null);
    foreach ($procs as $w=>$p) { $out[]=stream_get_contents($pipes[$w][1]); $err=stream_get_contents($pipes[$w][2]); fclose($pipes[$w][1]); fclose($pipes[$w][2]); ok(proc_close($p)===0,'İşçi süreç hata verdi: '.$err); }
    return $out; };

// ── 1) Birim: sadeleştirme
$dirty="Sayın Ali · Melodim “Veteriner” — aşı 😀 hatırlatması…\u{00A0}\u{200B}Şükrü İğdır çğıöşü ÇĞİÖŞÜ âîû";
$clean=SmsCompliance::clean($dirty);
ok($clean==='Sayın Ali - Melodim "Veteriner" - aşı hatırlatması... Şükrü İğdır çğıöşü ÇĞİÖŞÜ aiu','Sadeleştirme yanlış: '.$clean);
ok(SmsProvider::plan($clean)['encoding']==='TURKISH' && SmsProvider::plan($dirty)['encoding']==='UNICODE','Temiz metin Unicode\'dan çıkmadı');
ok(SmsCompliance::clean("A  B\r\n\r\n\r\nC\t•D")==="A B\n\nC -D",'Boşluk/satır düzenlemesi yanlış');
ok(SmsCompliance::clean('Sayın {sahip}, {hasta} için aşı günü.')==='Sayın {sahip}, {hasta} için aşı günü.','Temiz metin değişti');
// KVKK onay şablonundaki eski "·" uyarısı artık oluşmaz
$old="Melodim · Tel: 0212\nSayın Ali, onayınız: https://vetzimo.com/o/abc";
ok(SmsProvider::plan(SmsCompliance::clean($old))['encoding']!=='UNICODE','KVKK metnindeki · Unicode\'a düşürmeye devam ediyor');

// ── 2) Birim: ticari ileti kimlik + ret satırı
$c=SmsCompliance::commercial('Kampanya: aşılarda %20 indirim!','Melodim Veteriner Kliniği');
ok($c==="Kampanya: aşılarda %20 indirim! - Melodim Veteriner Kliniği\nRet: iys.org.tr",'Ticari ek yanlış: '.$c);
ok(SmsCompliance::commercial($c,'Melodim Veteriner Kliniği')===$c,'Ticari ek iki kez eklendi');
ok(SmsCompliance::commercial('Melodim Veteriner Kliniği: yeni yıl indirimi. RET yazip 3434 e gonderin','Melodim Veteriner Kliniği')==='Melodim Veteriner Kliniği: yeni yıl indirimi. RET yazip 3434 e gonderin','Var olan kimlik/ret satırına ek yapıldı');
ok(SmsCompliance::isCommercial('11') && SmsCompliance::isCommercial('12') && !SmsCompliance::isCommercial('0') && SmsCompliance::isCommercial('','customerBirthday'),'Ticari sınıflandırma yanlış');
ok(SmsCompliance::hasShortener('Detay: bit.ly/abc') && !SmsCompliance::hasShortener('https://vetzimo.com/o/x'),'Kısaltılmış bağlantı tespiti yanlış');
$t=SmsCompliance::lint('BÜYÜK KAMPANYA BAŞLADI HEMEN GELİN!!! bit.ly/x · ','',false);
foreach (['cleaned','shortlink','caps','exclaim','promo','personal'] as $k) ok(in_array($k,$t,true),"Uyarı eksik: $k ".json_encode($t));
ok(SmsCompliance::lint('Sayın {sahip}, {hasta} için aşı günü yarın.','Sayın Ali, Pamuk için aşı günü yarın.',false)===[],'Temiz bilgilendirmede gereksiz uyarı');

// ── 3) Kurulum: VetZimo SMS (Netgsm) yolu, ticari iletilerde marka İYS kontrolü
(new Installer($db,dirname(__DIR__)))->install('Uyum Test','05551000771','uyum@example.test','Uyum-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000771','Uyum-test-secret-42','192.0.2.171',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $actor['name']='Dr. Ayşe';
$partner=$actor['partner_id'];
$zone=new DateTimeZone('Europe/Istanbul'); $hourNow=(int)(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('G');
$sp=new SmsProvider($db); $gw=new PhoneGateway($db); $addon=new AddonPackages($db);
try { $sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'BRAND','optOut'=>'Lütfen arayın']); $accepted=true; } catch (RuntimeException) { $accepted=false; }
ok(!$accepted,'Ret yolu yazmayan ret satırı kabul edildi');
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'BRAND','optOut'=>'Ret: iys.org.tr · 0850']);
ok($sp->settings()['optOut']==='Ret: iys.org.tr - 0850' && SmsCompliance::optOut($db)==='Ret: iys.org.tr - 0850','Ret satırı kaydedilmedi/sadeleştirilmedi');
$addon->add($partner,'vsms',5000,'Paket','grant:uyum',$now);
$gw->saveSettings($actor,(object)['sms'=>true,'smsVia'=>'vetzimo','smsPerDay'=>5000,'smsInterval'=>60,'smsAscii'=>false,'sendStart'=>sprintf('%02d:00',($hourNow+23)%24),'sendHours'=>8,'whatsapp'=>'off'],$now);
ok($gw->smsVia($partner)==='netgsm','VetZimo SMS yolu açılmadı');
ok((bool)$db->query("SHOW COLUMNS FROM phone_outbox LIKE 'iys'")->fetchColumn(),'phone_outbox.iys sütunu yok');

// ── 4) Kuyruk: SMS gövdesi temizlenir, ticari tür satıra yazılır; WhatsApp gövdesine dokunulmaz
$info=$gw->enqueue($partner,'sms','05321110001',"Sayın Ali · aşı günü yarın 😊",'reminder','uy:info',1,$now);
$com=$gw->enqueue($partner,'sms','05321110002',SmsCompliance::commercial('Aşı kampanyası başladı','Uyum Klinik','Ret: iys.org.tr'),'bulk','uy:com',2,$now,null,'','11');
$bad=$gw->enqueue($partner,'sms','05321110003','Geçersiz tür','reminder','uy:bad',1,$now,null,'','99');
$row=fn(int $id)=>$db->query('SELECT * FROM phone_outbox WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
// Gönderen kimliği (bayi adı) metinde yoksa başa eklenir (spam süzgeci: kimliksiz SMS şüphelidir).
ok($row($info)['body']==='Uyum Test: Sayın Ali - aşı günü yarın' && $row($info)['iys']==='','Bilgilendirme gövdesi/türü yanlış: '.json_encode($row($info),JSON_UNESCAPED_UNICODE));
ok($row($com)['iys']==='11' && str_ends_with($row($com)['body'],"Ret: iys.org.tr"),'Ticari tür kaydedilmedi');
ok($row($bad)['iys']==='','Geçersiz İYS türü kaydedildi');
ok((int)$row($info)['units']===1,'Temiz metin tek SMS kredisi olmalı');
$sp->dispatch($now+1,50);
$sent=array_column($state()['sent'],null,'ref');
ok(($sent['vz'.$info]['iys']??'')==='NONE' && ($sent['vz'.$info]['encoding']??'')==='TURKISH','Bilgilendirme İYS süzgecine takıldı ya da Unicode gitti: '.json_encode($sent['vz'.$info]??null));
ok(($sent['vz'.$com]['iys']??'')==='BRAND','Ticari ileti İYS kontrolüyle gitmedi');
ok(!preg_match('/[·“”…😊]/u',(string)($sent['vz'.$info]['text']??'x')),'Gönderilen metinde süzgeç işareti kaldı');

// ── 5) Toplu önizleme uyarıları + ticari ek + tek tıkla düzelt; önizleme ve gönderim aynı metin
$data=$work->read($cookies,$now); $st=$data['state'];
$st->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Yılmaz','phone'=>'0532 222 33 44','sms'=>'Var','whatsapp'=>'Var','marketingConsent'=>'Var','birth'=>'1990-'.(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('m-d')],
  (object)['id'=>'c2','branch'=>'merkez','name'=>'Cem Er','phone'=>'05443334466','sms'=>'Var','whatsapp'=>'Var','marketingConsent'=>'Yok','birth'=>'1985-'.(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('m-d')]];
$st->preferences=(object)array_merge((array)($st->preferences??[]),['customerReminder_customerBirthday_mode'=>'auto','customerReminder_customerBirthday_schedule'=>'00:00','customerReminder_customerBirthday_sms'=>'Evet']);
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$st]);
$bulk=new BulkClinicMessages($db,['rateSecret'=>str_repeat('h',32),'appointmentReminderConnections'=>[]]);
$targets=fn()=>[(object)['client'=>'c1','patient'=>'','vaccine'=>''],(object)['client'=>'c2','patient'=>'','vaccine'=>'']];
$pre=$bulk->bulk($actor,(object)['channel'=>'sms','branchId'=>'merkez','templateId'=>'','iysfilter'=>'0','message'=>'Sayın {sahip} · bayramda açığız… 🎉 indirim!','targets'=>$targets()],true);
ok(in_array('cleaned',$pre['tips'],true) && in_array('promo',$pre['tips'],true) && !in_array('unicode',$pre['tips'],true),'Bilgilendirme önizleme uyarıları yanlış: '.json_encode($pre['tips']));
ok(($pre['fixed']??'')==='Sayın {sahip} - bayramda açığız... indirim!','Düzeltilmiş şablon yanlış: '.($pre['fixed']??''));
ok($pre['results'][0]['body']==='Uyum Test: Sayın Ayşe Yılmaz - bayramda açığız... indirim!' && $pre['results'][0]['units']===1,'Önizleme gövdesi temizlenmedi');
$preC=$bulk->bulk($actor,(object)['channel'=>'sms','branchId'=>'merkez','templateId'=>'','iysfilter'=>'11','message'=>'Sayın {sahip}, aşı kampanyamız başladı.','targets'=>$targets()],true);
$byC=array_column($preC['results'],null,'client');
ok(($byC['c1']['status']??'')==='ready' && str_ends_with($byC['c1']['body'],"\nRet: iys.org.tr - 0850") && str_contains($byC['c1']['body'],' - '),'Ticari iletiye kimlik/ret eklenmedi: '.json_encode($byC['c1']??null,JSON_UNESCAPED_UNICODE));
ok(($byC['c2']['status']??'')!=='ready','Ticari onayı olmayan müşteriye ticari ileti hazırlandı');
ok(in_array('commercial',$preC['tips'],true) && !in_array('promo',$preC['tips'],true),'Ticari önizleme uyarıları yanlış');
$send=['channel'=>'sms','branchId'=>'merkez','templateId'=>'','iysfilter'=>'11','message'=>'Sayın {sahip}, aşı kampanyamız başladı.','requestId'=>'uyum-'.bin2hex(random_bytes(8)),'confirm'=>true,
  'targets'=>[(object)['client'=>'c1','patient'=>'','vaccine'=>'','proof'=>$byC['c1']['proof']]]];
$out=$bulk->bulk($actor,(object)$send,false);
ok(in_array($out['results'][0]['status'],['accepted','queued'],true),'Ticari toplu gönderim kuyruğa girmedi: '.json_encode($out['results'][0]));
$bulk->deliver();
$q=$db->query("SELECT body,iys FROM phone_outbox WHERE source='bulk' AND phone LIKE '%5322223344'")->fetch(PDO::FETCH_ASSOC);
ok($q && $q['iys']==='11' && $q['body']===$byC['c1']['body'],'Toplu ticari ileti türü/metni kuyruğa doğru geçmedi: '.json_encode($q,JSON_UNESCAPED_UNICODE));

// ── 6) Doğum günü (ticari): yalnız ticari onaylı müşteriye, ret satırıyla, İYS 11 ile
(new AppointmentReminders($db))->run([],$now);
$bd=$db->query("SELECT phone,body,iys FROM phone_outbox WHERE source='reminder' AND body LIKE '%Ret:%'")->fetchAll(PDO::FETCH_ASSOC);
$bdAll=$db->query("SELECT phone FROM phone_outbox WHERE source='reminder' AND phone LIKE '%5443334466'")->fetchAll(PDO::FETCH_COLUMN);
ok(count($bd)===1 && str_ends_with($bd[0]['phone'],'5322223344') && $bd[0]['iys']==='11','Doğum günü ticari ileti kuralı uygulanmadı: '.json_encode($bd,JSON_UNESCAPED_UNICODE));
ok($bdAll===[],'Ticari onayı olmayan müşteriye doğum günü SMS\'i kuyruğa girdi');

// ── 7) 4 süreç aynı anda kuyruğa alır (100 mesaj), 4 süreç aynı anda gönderir
$creditBefore=$addon->balance($partner,'vsms'); $sentBefore=count($state()['sent']);
$parallel(['enqueue',$partner,'{w}'],4);
$rows=$db->query("SELECT id,body,iys,units,source FROM phone_outbox WHERE source_ref LIKE 'cmp:%'")->fetchAll(PDO::FETCH_ASSOC);
ok(count($rows)===100,'Eşzamanlı kuyruğa almada mesaj sayısı yanlış: '.count($rows));
foreach ($rows as $r) {
    ok(!preg_match('/[·“”…🐶\x{00A0}]/u',$r['body']),'Kuyrukta temizlenmemiş metin: '.$r['body']);
    ok($r['iys']===($r['source']==='bulk'?'11':''),'Satırın İYS türü yanlış: '.json_encode($r));
}
ok($creditBefore-$addon->balance($partner,'vsms')===array_sum(array_map('intval',array_column($rows,'units'))),'Eşzamanlı kredi düşümü tutarsız');
for ($round=0;$round<12 && (int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source_ref LIKE 'cmp:%' AND status='queued'")->fetchColumn()>0;$round++) $parallel(['dispatch',(string)(61*$round+2)],4);
$all=array_slice($state()['sent'],$sentBefore);
$refs=array_count_values(array_column($all,'ref'));
ok(max($refs)===1,'Aynı mesaj iki kez gönderildi');
$ids=array_column($rows,'source','id');
$gone=0;
foreach ($all as $m) { $id=(int)substr($m['ref'],2); if (!isset($ids[$id])) continue; $gone++;
    ok($m['iys']===($ids[$id]==='bulk'?'BRAND':'NONE'),'Gönderimde İYS süzgeci satır türüne uymadı: '.json_encode($m,JSON_UNESCAPED_UNICODE));
    ok($m['encoding']!=='UNICODE','Temiz metin Unicode gönderildi'); }
ok($gone===100,"Eşzamanlı gönderimde eksik mesaj: $gone/100");

// ── 8) Arayüz: uyarı metinleri ve 13 dil
$ui=(string)file_get_contents(dirname(__DIR__).'/public/app.js');
foreach (['cleaned:','shortlink:','caps:','exclaim:','promo:','commercial:','phoneline:','data-sms-fix','Metni tek tıkla düzelt'] as $needle) ok(str_contains($ui,$needle),"app.js'te yok: $needle");
ok(!str_contains($ui,'(ör. · • veya emoji)'),'Eski "·" uyarısı hâlâ duruyor');
preg_match('/promo:"([^"]+)"/u',$ui,$pm);
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lang) {
    $tr=json_decode((string)file_get_contents(dirname(__DIR__)."/public/ui-copy/$lang.json"),true);
    ok(isset($tr[$pm[1]],$tr['Metni tek tıkla düzelt'],$tr['Metin düzeltildi. Yeniden önizleyin.']),"Çeviri eksik: $lang");
}
echo "PASS SMS uyumu: sadeleştirme, ticari kimlik+ret, mesaj başına İYS, önizleme uyarıları, doğum günü onayı, 4 süreç eşzamanlı\n";
