<?php
declare(strict_types=1);
// Ortak web sitesinden (Melodim) imzalı randevu / evde hizmet başvurusu: imza, tekrar oynatma, zaman penceresi, hız sınırı,
// IP izin listesi, idempotency, çifte rezervasyon, alan doğrulaması ve bayi kayıtlarına doğru yazma.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,IdentityApi,HomeVisit,PartnerIntake};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Intake Test','05551000060','intake@example.test','Intake-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('i',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db);
$l=$login->signIn('05551000060','Intake-test-secret-42','192.0.2.60',$now);
$dealer=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=$identity->actor($dealer,$now); $partner=$actor['partner_id'];

// Yayında web sitesi: randevu açık, pazartesi-pazar 09:00-12:00
$tz=new DateTimeZone('Europe/Istanbul'); $date=new DateTimeImmutable('+3 days',$tz); $day=$date->format('Y-m-d'); $n=$date->format('N');
$hours=[]; foreach (range(1,7) as $d) $hours[$d]=[['09:00','12:00']];
$draft=['identity'=>['name'=>'Melodim Veteriner Merkez'],'booking'=>['enabled'=>true,'branches'=>['merkez'],'duration'=>30,'hours'=>['merkez'=>$hours],'providers'=>['merkez'=>''],'staff'=>['merkez'=>[]],
    'privacy'=>'Aydınlatma metni','autoConfirm'=>false],'contact'=>[],'settings'=>[]];
$json=json_encode($draft,JSON_UNESCAPED_UNICODE);
$db->prepare("INSERT INTO clinic_web_site(partner_id,slug,domain_token,draft) VALUES (?,?,?,?)")->execute([$partner,'melodim-test',str_repeat('a',48),$json]);
$db->prepare("INSERT INTO clinic_web_release(partner_id,snapshot) VALUES (?,?)")->execute([$partner,$json]);
$db->prepare("UPDATE clinic_web_site SET published=? WHERE partner_id=?")->execute([$db->lastInsertId(),$partner]);
$db->prepare('INSERT INTO clinic_visit_settings(partner_id,settings) VALUES (?,?)')->execute([$partner,json_encode(['enabled'=>true,'public'=>true,'privacy'=>'Aydınlatma metni','regions'=>[]],JSON_UNESCAPED_UNICODE)]);
$db->exec("INSERT INTO clinic_visit_package(plan_id,enabled) VALUES ('_default',1) ON DUPLICATE KEY UPDATE enabled=1");

$secret=str_repeat('S',40);
$config=['rateSecret'=>str_repeat('r',32),'encryptionKey'=>base64_encode(str_repeat('k',32)),'origin'=>'https://example.test',
    'partnerIntake'=>['melodim'=>['secret'=>$secret,'site'=>'melodim-test','label'=>'Melodim Web Sitesi']]];
$svc=new PartnerIntake($db,$config);
$call=function(string $method,string $target,?array $payload=null,array $over=[]) use ($svc,$secret,&$now): array {
    $body=$payload===null?'':json_encode($payload,JSON_UNESCAPED_UNICODE);
    $time=(string)($over['time']??$now); $nonce=$over['nonce']??bin2hex(random_bytes(16));
    $sign=$over['sign']??PartnerIntake::sign($over['secret']??$secret,$method,$target,$time,$nonce,$body);
    $h=['key'=>$over['key']??'melodim','time'=>$time,'nonce'=>$nonce,'sign'=>$sign,'idem'=>$over['idem']??'','type'=>'application/json'];
    return $svc->dispatch($method,$target,$h,$body,$over['ip']??'198.51.100.7',(int)($over['now']??$now));
};

// 1) Bilgi ve boş saatler
[$st,$r]=$call('GET','/api/partner-intake/info');
ok($st===200 && $r['appointment']['enabled']===true && $r['homeVisit']['enabled']===true && $r['branches'][0]['id']==='merkez','info yanıtı yanlış: '.json_encode($r));
ok(count($r['homeVisit']['services'])>0,'Evde hizmet katalogu boş');
[$st,$r]=$call('GET',"/api/partner-intake/slots?branch=merkez&date=$day");
ok($st===200 && count($r['items'])>=4 && $r['items'][0]['time']==='09:00','Boş saatler yanlış: '.json_encode($r));
$time=$r['items'][1]['time'];

// 2) Randevu: imzalı istek kaydedilir; kaynak etiketi Melodim; aynı saat ikinci kez verilmez
$appt=['branch'=>'merkez','date'=>$day,'time'=>$time,'name'=>'Ayşe Demir','phone'=>'0555 100 00 61','email'=>'ayse@example.test','animal'=>'Pamuk','species'=>'Kedi','service'=>'Aşı / kontrol','notes'=>'İlk muayene','consent'=>'yes'];
[$st,$r]=$call('POST','/api/partner-intake/appointment',$appt,['idem'=>'idem-appointment-0001']);
ok($st===200 && ($r['ok']??false) && str_starts_with($r['id'],'web-'),'Randevu alınamadı: '.json_encode([$st,$r]));
$id=$r['id'];
$row=$db->query("SELECT visitor FROM clinic_web_appointment WHERE id='$id'")->fetch();
ok(str_contains($row['visitor'],'Pamuk'),'Ziyaretçi bilgisi yazılmadı');
$state=$work->read($dealer,$now)['state']; $found=null; foreach ($state->appointments as $a) if ($a->id===$id) $found=$a;
ok($found && $found->date===$day && $found->time===$time && $found->createdBy==='Melodim Web Sitesi' && str_contains($found->notes,'Kaynak: Melodim Web Sitesi') && $found->status==='Onay Bekliyor','Randevu bayi takvimine doğru yazılmadı: '.json_encode($found));
// Idempotency: aynı anahtar → aynı yanıt, çifte kayıt yok
[$st,$r2]=$call('POST','/api/partner-intake/appointment',$appt,['idem'=>'idem-appointment-0001']);
ok($st===200 && $r2['id']===$id && !empty($r2['replay']),'Idempotency tekrarı aynı kaydı döndürmeli');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_web_appointment WHERE partner_id='$partner'")->fetchColumn()===1,'Idempotency çifte kayıt oluşturdu');
// Aynı saat başka kişi → 409, kalıcı hata
[$st,$r]=$call('POST','/api/partner-intake/appointment',['name'=>'Başka Kişi','phone'=>'05551000062','animal'=>'Duman','species'=>'Köpek']+$appt,['idem'=>'idem-appointment-0002']);
ok($st===409 && ($r['permanent']??false)===true,'Dolu saat 409 vermeli: '.json_encode([$st,$r]));
// Eksik onay / geçersiz telefon / geçmiş saat → 422
[$st]=$call('POST','/api/partner-intake/appointment',['consent'=>'','time'=>'10:30']+$appt); ok($st===422,'Onaysız başvuru reddedilmeli');
[$st]=$call('POST','/api/partner-intake/appointment',['phone'=>'abc','time'=>'10:30']+$appt); ok($st===422,'Geçersiz telefon reddedilmeli');
[$st]=$call('POST','/api/partner-intake/appointment',['date'=>(new DateTimeImmutable('-2 days',$tz))->format('Y-m-d'),'time'=>'10:30']+$appt); ok($st===409,'Geçmiş tarih kabul edilmemeli');
[$st]=$call('POST','/api/partner-intake/appointment',['name'=>['x']]+$appt); ok($st===422,'Dizi alan reddedilmeli');

// 3) Evde hizmet
$loc=new ReflectionMethod(HomeVisit::class,'location');
$province=$loc->invoke(null,'provinces')[0][0]; $district=$loc->invoke(null,'districts',$province)[0][0]; $neighborhood=$loc->invoke(null,'neighborhoods',$district)[0][0];
[$st,$r]=$call('GET','/api/partner-intake/locations?kind=districts&parent='.$province);
ok($st===200 && count($r['items'])>0 && isset($r['items'][0]['id']),'İlçe listesi alınamadı');
[$st]=$call('GET','/api/partner-intake/locations?kind=evil'); ok($st===422,'Geçersiz konum türü reddedilmeli');
[$st,$info]=$call('GET','/api/partner-intake/info'); $service=$info['homeVisit']['services'][0]['id'];
$visit=['branch'=>$info['branches'][0]['id'],'name'=>'Mehmet Kaya','phone'=>'05551000063','email'=>'mehmet@example.test','animal'=>'Tekir','species'=>'Kedi','date'=>(new DateTimeImmutable('+4 days',$tz))->format('Y-m-d'),'from'=>'10:00','to'=>'11:00',
    'services'=>[$service],'notes'=>'Aşı için evde ziyaret','consent'=>'yes','address_confirm'=>'yes','province'=>(string)$province,'district'=>(string)$district,'neighborhood'=>(string)$neighborhood,
    'street'=>'Çınar Sokak','building'=>'5','floor'=>'2','unit'=>'4','landmark'=>'Parkın yanı','address'=>'Çınar Sokak No 5','title'=>'Ev'];
[$st,$r]=$call('POST','/api/partner-intake/home-visit',$visit,['idem'=>'idem-home-visit-00001']);
ok($st===200 && ($r['ok']??false) && $r['kind']==='home-visit','Evde hizmet başvurusu alınamadı: '.json_encode([$st,$r]));
$vid=$r['id'];
$req=$db->query("SELECT partner_id,status,snapshot FROM clinic_visit_request WHERE id='$vid'")->fetch();
$snap=(new HomeVisit($db,$config))->decode($req['snapshot']);
ok($req['partner_id']===$partner && $req['status']==='new' && $snap['animal']==='Tekir' && ($snap['source']??'')==='Melodim Web Sitesi' && $snap['location']['district']!=='','Evde hizmet kaydı bayiye doğru yazılmadı: '.json_encode($snap));
[$st,$r2]=$call('POST','/api/partner-intake/home-visit',$visit,['idem'=>'idem-home-visit-00001']); ok($st===200 && $r2['id']===$vid,'Evde hizmet idempotency');
[$st,$r2]=$call('POST','/api/partner-intake/home-visit',$visit,['idem'=>'idem-home-visit-00002']); ok($st===409 && ($r2['permanent']??false),'Aynı başvuru farklı anahtarla tekrar gelirse 409');
[$st]=$call('POST','/api/partner-intake/home-visit',['address_confirm'=>'']+$visit); ok($st===422,'Adres onayı olmadan reddedilmeli');
[$st]=$call('POST','/api/partner-intake/home-visit',['branch'=>'olmayan-sube']+$visit,['idem'=>'idem-home-visit-00009']); ok($st===422,'Geçersiz şube reddedilmeli');
[$st]=$call('POST','/api/partner-intake/home-visit',['services'=>['yok-hizmet'],'date'=>(new DateTimeImmutable('+9 days',$tz))->format('Y-m-d')]+$visit); ok($st===422,'Tanımsız hizmet reddedilmeli');
[$st]=$call('POST','/api/partner-intake/home-visit',['services'=>'x']+$visit); ok($st===422,'Hizmetler dizi olmalı');

// 4) Güvenlik: imza, anahtar, saat, tekrar oynatma, IP, içerik türü, boyut, hız sınırı
[$st]=$call('GET','/api/partner-intake/info',null,['secret'=>str_repeat('X',40),'ip'=>'203.0.113.1']); ok($st===401,'Yanlış sırla imzalı istek reddedilmeli');
[$st]=$call('GET','/api/partner-intake/info',null,['sign'=>str_repeat('0',64),'ip'=>'203.0.113.2']); ok($st===401,'Sahte imza reddedilmeli');
[$st]=$call('GET','/api/partner-intake/info',null,['key'=>'bilinmeyen','ip'=>'203.0.113.3']); ok($st===404,'Bilinmeyen anahtar 404 vermeli (varlık sızdırılmamalı)');
[$st]=$call('GET','/api/partner-intake/info',null,['time'=>$now-1000,'ip'=>'203.0.113.4']); ok($st===401,'Eski zaman damgası reddedilmeli');
[$st]=$call('GET','/api/partner-intake/info',null,['nonce'=>'zz','ip'=>'203.0.113.5']); ok($st===401,'Geçersiz nonce reddedilmeli');
$nonce=bin2hex(random_bytes(16));
[$st]=$call('GET','/api/partner-intake/info',null,['nonce'=>$nonce]); ok($st===200,'İlk istek geçmeli');
[$st,$r]=$call('GET','/api/partner-intake/info',null,['nonce'=>$nonce]); ok($st===409,'Aynı imzalı istek tekrar oynatılamamalı: '.$st);
// Gövde değişirse imza tutmaz
$body=json_encode($visit); $t=(string)$now; $nn=bin2hex(random_bytes(16)); $sig=PartnerIntake::sign($secret,'POST','/api/partner-intake/home-visit',$t,$nn,$body);
[$st]=$svc->dispatch('POST','/api/partner-intake/home-visit',['key'=>'melodim','time'=>$t,'nonce'=>$nn,'sign'=>$sig,'idem'=>'','type'=>'application/json'],$body.' ','198.51.100.9',$now); ok($st===401,'Değiştirilmiş gövde reddedilmeli');
// Yol değişirse imza tutmaz (slots imzası ile appointment'a gönderilemez)
$sig=PartnerIntake::sign($secret,'GET','/api/partner-intake/info',$t,$nn,''); [$st]=$svc->dispatch('GET','/api/partner-intake/slots?branch=merkez&date='.$day,['key'=>'melodim','time'=>$t,'nonce'=>$nn,'sign'=>$sig,'idem'=>'','type'=>''],'','198.51.100.9',$now); ok($st===401,'Başka yola taşınan imza reddedilmeli');
// İçerik türü ve boyut
$body=json_encode($appt); $nn=bin2hex(random_bytes(16)); $sig=PartnerIntake::sign($secret,'POST','/api/partner-intake/appointment',$t,$nn,$body);
[$st]=$svc->dispatch('POST','/api/partner-intake/appointment',['key'=>'melodim','time'=>$t,'nonce'=>$nn,'sign'=>$sig,'idem'=>'','type'=>'text/plain'],$body,'198.51.100.9',$now); ok($st===422,'JSON olmayan içerik türü reddedilmeli');
$big=str_repeat('a',40000); $nn=bin2hex(random_bytes(16)); $sig=PartnerIntake::sign($secret,'POST','/api/partner-intake/appointment',$t,$nn,$big);
[$st]=$svc->dispatch('POST','/api/partner-intake/appointment',['key'=>'melodim','time'=>$t,'nonce'=>$nn,'sign'=>$sig,'idem'=>'','type'=>'application/json'],$big,'198.51.100.9',$now); ok($st===413,'Büyük gövde reddedilmeli');
[$st]=$call('GET','/api/partner-intake/bilinmeyen'); ok($st===404,'Bilinmeyen uç nokta 404');
// IP izin listesi
$svcIp=new PartnerIntake($db,['partnerIntake'=>['melodim'=>['secret'=>$secret,'site'=>'melodim-test','ips'=>['198.51.100.7']]]]+$config);
$bodyI=''; $nn=bin2hex(random_bytes(16)); $sig=PartnerIntake::sign($secret,'GET','/api/partner-intake/info',$t,$nn,'');
[$st]=$svcIp->dispatch('GET','/api/partner-intake/info',['key'=>'melodim','time'=>$t,'nonce'=>$nn,'sign'=>$sig,'idem'=>'','type'=>''],'','203.0.113.50',$now); ok($st===403,'İzin listesi dışı IP reddedilmeli');
// Hatalı denemeler IP başına sınırlanır
$blocked=false; for ($i=0;$i<14;$i++) { [$st,$r,$hd]=$call('GET','/api/partner-intake/info',null,['sign'=>str_repeat('1',64),'ip'=>'203.0.113.99']); if ($st===429) { $blocked=true; break; } }
ok($blocked,'Çok sayıda hatalı imza IP başına 429 ile durdurulmalı');
// Geçerli istek aynı IP'de hatalı denemelerden etkilenmez; dakikalık sınır
$over=false; for ($i=0;$i<70;$i++) { [$st]=$call('GET','/api/partner-intake/info',null,['ip'=>'198.51.100.77']); if ($st===429) { $over=true; break; } }
ok($over,'Dakikalık istek sınırı çalışmalı');
// Web sitesi Genel Ayarlar › "Evde hizmet başvurusunu aç": kapatınca bağlı sitede evde hizmet kapanır, açınca geri gelir (randevu etkilenmez)
$web=new VetNet\Cpanel\WebBuilder($db,$config); $admin=new VetNet\Cpanel\WebBuilderAdmin($web);
$html=(new ReflectionMethod($admin,'panel'))->invoke($admin,$actor,$web->site($partner),$web->site($partner)?VetNet\Cpanel\WebBuilder::decode((string)$web->site($partner)['draft']):[],'ayarlar',[],'',[]);
ok(str_contains($html,'name="homeVisit" value="yes" checked'),'Genel Ayarlar evde hizmet kutusu işaretli görünmeli');
$t2=$now+400;
$admin->save($actor,$web->site($partner),['tab'=>'ayarlar','action'=>'save','index'=>'yes','revision'=>(string)$web->site($partner)['revision']],[]);
[$st,$r]=$call('GET','/api/partner-intake/info',null,['now'=>$t2,'time'=>$t2]); ok($st===200 && $r['homeVisit']['enabled']===false && $r['appointment']['enabled']===true,'Kutu kapatılınca evde hizmet kapanmalı: '.json_encode([$st,$r['homeVisit']??null]));
$admin->save($actor,$web->site($partner),['tab'=>'ayarlar','action'=>'save','index'=>'yes','homeVisit'=>'yes','revision'=>(string)$web->site($partner)['revision']],[]);
[$st,$r]=$call('GET','/api/partner-intake/info',null,['now'=>$t2+1,'time'=>$t2+1]); ok($st===200 && $r['homeVisit']['enabled']===true,'Kutu açılınca evde hizmet geri gelmeli');
$s=(new HomeVisit($db,$config))->settings($partner); ok($s['privacy']==='Aydınlatma metni' && $s['enabled'] && $s['public'],'Diğer evde hizmet ayarları korunmalı');
$now=$t2+2;
// Paket yetkisi: Yazılım Paketleri'ndeki "Eve hizmet" özelliği tek kaynak; özellik listesi olmayan eski pakette Evde Hizmet Paket Yetkileri kaydı
$hv=new HomeVisit($db,$config); $db->exec("UPDATE clinic_visit_package SET enabled=0 WHERE plan_id='_default'");
$db->prepare('INSERT INTO clinic_package_settings(plan_id,settings) VALUES (?,?),(?,?)')->execute(['pkt-acik','{"capabilities":{"homeVisit":true}}','pkt-kapali','{"capabilities":{"homeVisit":false}}']);
ok($hv->planEntitled('pkt-acik') && !$hv->planEntitled('pkt-kapali') && !$hv->planEntitled('pkt-yok'),'Paket özelliğine göre yetki yanlış');
$db->exec("INSERT INTO clinic_visit_package(plan_id,enabled) VALUES ('pkt-acik',0),('pkt-kapali',1)");
ok($hv->planEntitled('pkt-acik') && !$hv->planEntitled('pkt-kapali'),'Paket özelliği (Yazılım Paketleri) tek kaynak olmalı');
$db->exec("INSERT INTO clinic_visit_package(plan_id,enabled) VALUES ('pkt-yok',1)"); ok($hv->planEntitled('pkt-yok'),'Özellik listesi olmayan pakette eski kayıt geçerli olmalı');
$db->exec("UPDATE clinic_visit_package SET enabled=1 WHERE plan_id='_default'");

// Bayi sitesi yayından kalkarsa 503 (başvuru kaybolmaz; Melodim yeniden dener)
$db->prepare("INSERT INTO clinic_web_site_control(partner_id,status) VALUES (?,'paused')")->execute([$partner]);
[$st,$r]=$call('GET','/api/partner-intake/info',null,['now'=>$now+120,'time'=>$now+120]); ok($st===503 && ($r['permanent']??true)===false,'Yayında olmayan site 503 (geçici) vermeli: '.json_encode([$st,$r]));
echo "PASS Ortak site başvurusu: imzalı randevu ve evde hizmet kaydı, tekrar oynatma/zaman/IP/hız sınırı, idempotency, çifte rezervasyon, doğrulama\n";
