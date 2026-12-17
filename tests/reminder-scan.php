<?php
declare(strict_types=1);
// Otomatik hatırlatma taraması büyük klinikte (KolayVET benzeri on binlerce kayıt):
//  1) Hafif tarama (reminderState) tam yüklemeyle BİREBİR aynı hatırlatmaları üretir (randevu, aşı, hasta ve müşteri doğum
//     günü, pasif şube, izinsiz müşteri, iki kanal) — 9 farklı gün ve saatte.
//  2) Düşük bellek sınırında (64 MB) çalışır; tam yükleme bu klinikte bunun birkaç katını ister (sessiz çökme bitti).
//  3) Çoklu işlem: 6 süreç aynı anda tarar, hepsi aynı sonucu bulur.
//  4) Gebelik takibindeki hasta (randevusu/aşısı olmasa da) ve sahibi yüklenir.
//  5) Bir bayideki bozuk kayıt diğer bayilerin hatırlatmasını durdurmaz; tarama sonucu bayi başına kaydedilir
//     (Telefon Bağlantısı ekranında görünür); ikinci çalışmada aynı hatırlatma ikinci kez kuyruğa girmez.
$root=dirname(__DIR__);
foreach (glob($root.'/src/*.php') as $f) require_once $f;
use VetNet\Cpanel\{Database,WorkspaceRepository,ClinicRecords,AppointmentReminders};
function ok(bool $c,string $m): void { if(!$c){fwrite(STDERR,"HATA: $m\n");exit(1);} }
$db=Database::connect((string)getenv('VETNET_TEST_DSN'),'root','');
$key=fn(array $j)=>$j['appointment'].'|'.$j['kind'].'|'.$j['channel'].'|'.$j['due'].'|'.$j['phone'].'|'.$j['message'];
$scan=function(string $ws,int $now) use ($db,$key): array {
    $jobs=AppointmentReminders::jobs((new ClinicRecords($db))->reminderState($ws,$now),'Klinik',$now);
    $k=array_map($key,$jobs); sort($k); return $k;
};
if (($argv[1] ?? '')==='work') {
    // Alt süreç: düşük bellek sınırında hafif tarama
    gc_collect_cycles();
    $k=$scan($argv[2],(int)$argv[3]);
    echo count($k).':'.md5(implode("\n",$k)).':'.(memory_get_peak_usage(true)>>20); exit(0);
}
$repo=new WorkspaceRepository($db);
$zone=new DateTimeZone('Europe/Istanbul');
$base=strtotime('2026-11-26 07:30:00 +03:00');
$insert=$db->prepare("INSERT INTO partner_account(id,code,name,email,phone,active,created_at,updated_at) VALUES (?,?,?,?,?,1,NOW(),NOW())");

// ── Büyük klinik: 6.000 müşteri/hasta, 30.000 aşı/takip (yıllara yayılmış), 9.000 randevu, iki şube (biri pasif)
$big=md5('rem-big'); $insert->execute([$big,'RBIG','Büyük Hatırlatma Kliniği','rbig@rem.test','05000000901']);
$s=(object)['version'=>1,'demo'=>false,'branches'=>[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'eski','name'=>'Eski Şube','status'=>'Pasif']]];
$p=['clinic'=>'Büyük Hatırlatma Kliniği'];
foreach (['appointments'=>'24','followups'=>'168','patientBirthday'=>'10:00','customerBirthday'=>'10:00'] as $k=>$sch) {
    $p["customerReminder_{$k}_mode"]='auto'; $p["customerReminder_{$k}_sms"]='Evet'; $p["customerReminder_{$k}_whatsapp"]=$k==='followups'?'Evet':'Hayır'; $p["customerReminder_{$k}_schedule"]=$sch;
}
$s->preferences=(object)$p;
$s->templates=[(object)['id'=>'tp1','name'=>'Yaklaşan aşı hatırlatma','channel'=>'SMS','message'=>'Sayın {sahip}, {hasta} için {asi} aşısı {asi_tarihi}. {klinik}']];
$dayOf=fn(int $offset)=>(new DateTimeImmutable('@'.($base+$offset*86400)))->setTimezone($zone)->format('Y-m-d');
for ($k=0;$k<6000;$k++) {
    $br=$k%23===0?'eski':'merkez';
    $birth=$k%97===0 ? (2018+$k%5).substr($dayOf(intdiv($k,97)%9),4) : (2015+$k%8).'-0'.(1+$k%9).'-1'.($k%9);
    $s->clients[]=(object)['id'=>"c$k",'branch'=>$br,'name'=>"Sahip $k",'phone'=>sprintf('0532%07d',$k),'sms'=>$k%7===0?'Yok':'Var','whatsapp'=>'Var',
        'marketingConsent'=>$k%2?'Var':'Yok','birth'=>$k%89===0?$birth:''];
    $s->patients[]=(object)['id'=>"p$k",'branch'=>$br,'name'=>"Pati $k",'owner'=>"c$k",'species'=>$k%2?'Kedi':'Köpek','birth'=>$birth,'status'=>$k%211===0?'Pasif':''];
}
for ($k=0;$k<30000;$k++) {
    $off=($k%1500)-1400; $pi=$k%6000;
    $s->followups[]=(object)['id'=>"f$k",'branch'=>$pi%23===0?'eski':'merkez','patient'=>"p$pi",'title'=>'Karma aşı','kind'=>$k%11===0?'Kontrol':'Aşı','date'=>$dayOf($off),
        'status'=>$off<0&&$k%3?'Tamamlandı':'Planlandı','done'=>$off<0&&$k%3?$dayOf($off):'','notes'=>['date'=>$dayOf(-900)]];
}
for ($k=0;$k<9000;$k++) {
    $off=($k%400)-380; $pi=($k*7)%6000;
    $s->appointments[]=(object)['id'=>"a$k",'branch'=>$pi%23===0?'eski':'merkez','patient'=>"p$pi",'client'=>"c$pi",'date'=>$dayOf($off),'time'=>sprintf('%02d:%02d',8+$k%11,($k%4)*15),
        'status'=>['Planlandı','Onaylandı','Bekliyor','Tamamlandı','İptal'][$k%5],'service'=>'Muayene'];
}
ok($repo->save('partner:'.$big,0,$s)!==null,'büyük klinik kaydedilemedi');
unset($s);
$ws='partner:'.$big;

// ── 1) Eşdeğerlik: tam yükleme ile hafif tarama, 9 gün/saat
$records=new ClinicRecords($db); $total=0;
foreach ([0,1,2,5,9,15,22,28,29] as $i) {
    $now=$base+$i*86400+($i%4)*3*3600;
    $full=AppointmentReminders::jobs($records->collections($ws,['appointments','followups','patients','clients','templates']),'Klinik',$now);
    $a=array_map($key,$full); sort($a);
    $b=$scan($ws,$now);
    ok($a===$b,"Hafif tarama tam yüklemeden farklı ($i. gün): ".count($a).' / '.count($b).' '.json_encode(array_slice(array_values(array_diff($a,$b)),0,2),JSON_UNESCAPED_UNICODE));
    $total+=count($a);
}
ok($total>200,'Eşdeğerlik denemesi anlamlı sayıda hatırlatma üretmedi: '.$total);
$kinds=[]; foreach ([0,5,9] as $i) foreach (AppointmentReminders::jobs($records->reminderState($ws,$base+$i*86400+3*3600),'Klinik',$base+$i*86400+3*3600) as $j) $kinds[$j['kind']]=true;
ok(isset($kinds['appointments'],$kinds['followups']),'Randevu ve aşı hatırlatmaları birlikte denenmedi: '.json_encode(array_keys($kinds)));

// ── 2) Bellek: 64 MB sınırında hafif tarama tamamlanır
$t=$base+86400*2; $expect=$scan($ws,$t);
$out=shell_exec(escapeshellarg(PHP_BINARY).' -d memory_limit=64M '.escapeshellarg(__FILE__).' work '.escapeshellarg($ws).' '.$t.' 2>&1');
[$n,$hash,$mb]=array_pad(explode(':',trim((string)$out)),3,'');
ok($n===(string)count($expect) && $hash===md5(implode("\n",$expect)),'64 MB sınırında tarama tamamlanmadı: '.trim((string)$out));
gc_collect_cycles(); memory_reset_peak_usage(); $m0=memory_get_usage();
$records->collections($ws,['appointments','followups','patients','clients','templates']);
$fullMb=(memory_get_peak_usage()-$m0)>>20;
ok((int)$mb<40 && $fullMb>(int)$mb*2,"Bellek kazancı yok: hafif $mb MB, tam $fullMb MB");

// ── 3) Çoklu işlem: 6 süreç aynı anda
$procs=[]; $pipes=[];
for ($i=0;$i<6;$i++) $procs[$i]=proc_open([PHP_BINARY,'-d','memory_limit=96M',__FILE__,'work',$ws,(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
foreach ($procs as $i=>$pr) { $o=stream_get_contents($pipes[$i][1]); fclose($pipes[$i][1]); fclose($pipes[$i][2]); proc_close($pr);
    ok(str_starts_with($o,count($expect).':'.md5(implode("\n",$expect)).':'),"Eşzamanlı tarama $i farklı sonuç verdi: $o"); }

// ── 4) Gebelik takibindeki hasta ve sahibi yüklenir (randevusu/aşısı olmasa da)
$st=$records->reminderState($ws,$base,['p5999']);
ok(in_array('p5999',array_column($st->patients,'id'),true) && in_array('c5999',array_column($st->clients,'id'),true),'Gebelik takibindeki hasta/sahip yüklenmedi');
ok(count($st->patients)<6000 && count($st->followups)<30000,'Hafif tarama tüm kayıtları yükledi');

// ── 5) Bayi yalıtımı + uçtan uca (telefon hattı yolu): bozuk kayıtlı bayi diğerini durdurmaz, tarama sonucu kaydedilir
$now=time(); $tomorrow=(new DateTimeImmutable('@'.($now+86400)))->setTimezone($zone)->format('Y-m-d');
$mk=function(string $id,bool $broken) use ($db,$repo,$insert,$tomorrow,$now): void {
    $insert->execute([$id,substr($id,0,8),"Klinik $id","$id@rem.test",'05'.substr(preg_replace('/\D/','',md5($id).'1234567890'),0,9)]);
    $f=['id'=>'f1','branch'=>'merkez','patient'=>$broken?['bozuk']:'p1','title'=>'Kuduz','kind'=>'Aşı','date'=>$tomorrow,'status'=>'Planlandı'];
    $repo->save('partner:'.$id,0,(object)['version'=>1,'demo'=>false,'branches'=>[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif']],
        'preferences'=>(object)['clinic'=>"Klinik $id",'customerReminder_followups_mode'=>'auto','customerReminder_followups_sms'=>'Evet','customerReminder_followups_schedule'=>'48'],
        'clients'=>[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Örnek','phone'=>'05427770011','sms'=>'Var']],
        'patients'=>[(object)['id'=>'p1','branch'=>'merkez','name'=>'Minnoş','owner'=>'c1','species'=>'Kedi']],
        // Parazit ve kontrol (ultrason/röntgen) takipleri: kendi ayarı yokken aşı hatırlatıcısının ayarıyla gider, "aşısı" yazmaz.
        'followups'=>$broken?[(object)$f]:[(object)$f,
            (object)['id'=>'f2','branch'=>'merkez','patient'=>'p1','title'=>'Ultrason kontrolü','kind'=>'Kontrol','date'=>$tomorrow,'status'=>'Planlandı'],
            (object)['id'=>'f3','branch'=>'merkez','patient'=>'p1','title'=>'','kind'=>'Parazit','date'=>$tomorrow,'status'=>'Planlandı'],
            (object)['id'=>'f4','branch'=>'merkez','patient'=>'p1','title'=>'Röntgen kontrolü','kind'=>'Kontrol','date'=>$tomorrow,'status'=>'Tamamlandı']],
        'appointments'=>[],'templates'=>[]]);
    $db->prepare('INSERT INTO phone_gateway (partner_id,settings,updated_at) VALUES (?,?,?)')->execute([$id,json_encode(['sms'=>true,'smsVia'=>'phone','smsViaSet'=>true,'sendStart'=>'00:00','sendHours'=>16]),$now]);
    $db->prepare('INSERT INTO phone_device (id,partner_id,name,token_hash,created_at) VALUES (?,?,?,?,?)')->execute([md5('dev'.$id),$id,'Telefon',hash('sha256','t'.$id),$now]);
};
// Bozuk bayi sırada önce gelsin diye ikisi de sıraya girer; başlangıç kayması hangi sırada olursa olsun iyi bayi işlenmeli.
$bad=md5('rem-bad'); $good=md5('rem-good'); $mk($bad,true); $mk($good,false);
(new AppointmentReminders($db))->run([],$now);
$q=$db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=? AND source='reminder' AND status='queued'");
$q->execute([$good]); ok((int)$q->fetchColumn()===3,'Bozuk kayıtlı bayi yüzünden diğer bayinin aşı/kontrol/parazit hatırlatması kuyruğa girmedi');
$bodies=$db->prepare("SELECT body FROM phone_outbox WHERE partner_id=? AND source='reminder' ORDER BY id"); $bodies->execute([$good]); $bodies=$bodies->fetchAll(PDO::FETCH_COLUMN);
ok(count(array_filter($bodies,fn($t)=>str_contains($t,'Kuduz aşısı')))===1,'Aşı metni yanlış: '.json_encode($bodies,JSON_UNESCAPED_UNICODE));
ok(count(array_filter($bodies,fn($t)=>str_contains($t,'Ultrason kontrolü planlandı') && !str_contains($t,'aşısı')))===1,'Kontrol hatırlatması yanlış: '.json_encode($bodies,JSON_UNESCAPED_UNICODE));
ok(count(array_filter($bodies,fn($t)=>str_contains($t,'parazit uygulaması planlandı')))===1,'Adsız parazit takibi okunur adla gitmedi: '.json_encode($bodies,JSON_UNESCAPED_UNICODE));
ok(!array_filter($bodies,fn($t)=>str_contains($t,'Röntgen')),'Tamamlanmış kontrol için hatırlatma gitti');
$g=AppointmentReminders::lastScan($db,$good); $b=AppointmentReminders::lastScan($db,$bad);
ok($g && $g['queued']===3 && $g['due']===3 && $g['error']==='' && $g['lastQueued']>0,'İyi bayinin tarama sonucu yanlış: '.json_encode($g));
ok($b && $b['error']==='error','Bozuk bayinin tarama hatası kaydedilmedi: '.json_encode($b));
// İkinci çalışma (tek bayi pompası): aynı hatırlatma ikinci kez kuyruğa girmez, "zaten kuyrukta" sayılır
(new AppointmentReminders($db))->run([],$now+5,null,$good);
$q->execute([$good]); ok((int)$q->fetchColumn()===3,'Aynı hatırlatma ikinci kez kuyruğa girdi');
$g=AppointmentReminders::lastScan($db,$good);
ok($g['queued']===0 && $g['already']===3 && $g['waiting']===3 && $g['sent']===0 && $g['lastQueued']>0,'İkinci tarama sonucu yanlış: '.json_encode($g));
// Takılı kayıt onarımı: kuyruğa alınırken süreç kesilmiş ("sending", kuyrukta kaydı yok) hatırlatma 15 dk sonra yeniden kuyruğa girer
$ultra=$db->prepare("SELECT id,source_ref FROM phone_outbox WHERE partner_id=? AND source='reminder' AND body LIKE '%Ultrason%'"); $ultra->execute([$good]); [$uid,$ukey]=$ultra->fetch(PDO::FETCH_NUM);
$db->prepare('DELETE FROM phone_outbox WHERE id=?')->execute([$uid]);
$db->prepare("UPDATE clinic_appointment_reminder SET status='sending',provider_reference='',created_at=NOW()-INTERVAL 1 HOUR WHERE dispatch_key=?")->execute([$ukey]);
// Süresi dolan (gönderim penceresi kaçmış) aşı hatırlatması, aşı saati gelmediyse yeniden denenir
$kuduz=$db->prepare("SELECT id FROM phone_outbox WHERE partner_id=? AND source='reminder' AND body LIKE '%Kuduz%'"); $kuduz->execute([$good]); $kid=(int)$kuduz->fetchColumn();
$db->prepare("UPDATE phone_outbox SET status='expired',done_at=? WHERE id=?")->execute([$now,$kid]);
$db->prepare("UPDATE clinic_appointment_reminder SET status='rejected' WHERE provider_reference=?")->execute(['phone:'.$kid]);
(new AppointmentReminders($db))->run([],$now+10,null,$good);
$live=$db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=? AND source='reminder' AND status='queued' AND body LIKE ?");
$live->execute([$good,'%Ultrason%']); ok((int)$live->fetchColumn()===1,'Takılı kalan hatırlatma onarılmadı');
$live->execute([$good,'%Kuduz%']); ok((int)$live->fetchColumn()===1,'Süresi dolan hatırlatma yeniden denenmedi');
$g=AppointmentReminders::lastScan($db,$good);
ok($g['queued']===2 && $g['healed']===1 && $g['waiting']===1,'Onarım sonrası tarama sonucu yanlış: '.json_encode($g));
// Aynı onarım ikinci çalışmada tekrar kuyruğa almaz
(new AppointmentReminders($db))->run([],$now+15,null,$good);
$q->execute([$good]); ok((int)$q->fetchColumn()===3,'Onarılan hatırlatma iki kez kuyruğa girdi');
// ── 6) Teknik hata (veritabanı/sunucu, kod 0) hatırlatmayı kalıcı kapatmaz: nedeni ekranda görünür, sonraki taramada yeniden
//     denenir; kalıcı ret (422: geçersiz numara) yeniden denenmez; 6 eşzamanlı tarama mükerrer kuyruk açmaz.
$rt=md5('rem-retry'); $mk($rt,false);
$db->exec("DROP TRIGGER IF EXISTS vz_test_outbox_fail");
$db->exec("CREATE TRIGGER vz_test_outbox_fail BEFORE INSERT ON phone_outbox FOR EACH ROW BEGIN IF NEW.partner_id='$rt' THEN SIGNAL SQLSTATE 'HY000' SET MESSAGE_TEXT='test sunucu hatasi'; END IF; END");
try {
    (new AppointmentReminders($db))->run([],$now,null,$rt);
} finally { $db->exec("DROP TRIGGER IF EXISTS vz_test_outbox_fail"); }
$q->execute([$rt]); ok((int)$q->fetchColumn()===0,'Hata varken kuyruğa mesaj girdi');
$r=AppointmentReminders::lastScan($db,$rt);
ok(($r['failed'] ?? 0)===3 && str_contains($r['why'] ?? '','test sunucu hatasi') && $r['rejected']===0,'Teknik hata nedeni kaydedilmedi: '.json_encode($r,JSON_UNESCAPED_UNICODE));
// Biri kalıcı ret olarak işaretlenir (geçersiz numara): o yeniden denenmez, diğer ikisi denenir.
$keys=$db->query("SELECT dispatch_key FROM clinic_appointment_reminder WHERE provider_reference='err:0' ORDER BY dispatch_key")->fetchAll(PDO::FETCH_COLUMN);
ok(count($keys)>=3,'Teknik hata kayıtları bulunamadı');
$db->prepare("UPDATE clinic_appointment_reminder SET provider_reference='err:422' WHERE dispatch_key=?")->execute([$keys[0]]);
$kids=[];
for ($i=0;$i<6;$i++) $kids[]=proc_open([PHP_BINARY,'-r','foreach (glob('.var_export($root.'/src/*.php',true).') as $f) require_once $f; (new VetNet\Cpanel\AppointmentReminders(VetNet\Cpanel\Database::connect((string)getenv("VETNET_TEST_DSN"),"root","")))->run([],'.($now+20).',null,'.var_export($rt,true).');'],[1=>['pipe','w'],2=>['pipe','w']],$pp);
foreach ($kids as $k) proc_close($k);
(new AppointmentReminders($db))->run([],$now+25,null,$rt);
$q->execute([$rt]); $n=(int)$q->fetchColumn();
$all=$db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=? AND source='reminder'"); $all->execute([$rt]);
ok($n===2 && (int)$all->fetchColumn()===2,"Teknik hata sonrası yeniden deneme yanlış (beklenen 2 kuyruk, kalıcı ret hariç): $n");
$r=AppointmentReminders::lastScan($db,$rt);
ok(($r['failed'] ?? 0)===0 && $r['closed']===1,'Yeniden deneme sonrası tarama sonucu yanlış: '.json_encode($r,JSON_UNESCAPED_UNICODE));
echo "Hatırlatma taraması: eşdeğer ($total hatırlatma, 9 gün), 64 MB'de tamam (hafif {$mb} MB / tam {$fullMb} MB), 6 eşzamanlı süreç, bayi yalıtımı, parazit/kontrol hatırlatmaları, takılı kayıt onarımı, teknik hatada yeniden deneme ve tekillik tamam\n";
