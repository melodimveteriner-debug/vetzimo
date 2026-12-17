<?php
declare(strict_types=1);
// Demo başvurusu → otomatik demo: bayi + deneme dönemi açılır, aktivasyon bağlantısı (şifre + telefondan imzalı kabul formu)
// e-posta ve SMS ile aynı anda gider. Aynı başvuru paralel gelse de tek bayi; mevcut telefon/e-posta yönetici onayına kalır.
use VetNet\Cpanel\{Database,Installer,Commerce,DemoAuto,PhoneGateway,Center,CenterContact};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); echo "✓ $m\n"; }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
$secret=str_repeat('l',32);
$lead=static fn(int $i)=>sprintf('%08x-2222-4333-8444-%012x',0xdeed0000+$i,$i);
$submit=static function(PDO $db,string $id,string $phone,string $email,string $clinic) use ($secret): void {
    (new Commerce($db))->submit((object)['requestId'=>$id,'read'=>'on','notice'=>'basvuru-v1','kind'=>'demo','billing'=>'monthly','plan'=>'',
        'name'=>'Test Kişi','clinic'=>$clinic,'email'=>$email,'phone'=>$phone],$secret,null,true);
};
$run=static fn(PDO $db,string $id,int $now)=>(new DemoAuto($db,$secret))->startLink($id,new Center($db,[]),new Commerce($db),new CenterContact($db,$secret),new PhoneGateway($db),'https://vetzimo.test',$now);

if (($argv[1] ?? '')==='child') {
    try { echo json_encode($run($db,$argv[2],time())); } catch (\Throwable $e) { echo json_encode(['error'=>get_class($e).' '.$e->getMessage()]); }
    exit(0);
}
$par=static function(array $ids): array {
    $ps=[]; foreach ($ids as $id) $ps[]=popen('php '.escapeshellarg(__FILE__).' child '.escapeshellarg($id).' 2>&1','r');
    $out=[]; foreach ($ps as $p) { $out[]=json_decode((string)stream_get_contents($p),true) ?: ['error'=>'boş']; pclose($p); }
    return $out;
};

(new Installer($db,dirname(__DIR__)))->install('Hat Bayi','05551000700','hat@example.test','Hat-test-secret-42');
$line=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO center_management(id,kind,payload) VALUES ('00000000000000000000000000000007','demo_auto',?)")
    ->execute([json_encode(['enabled'=>true,'days'=>14,'plan'=>'','linePartner'=>$line])]);
$now=time();

// 1) Aynı başvuru 8 süreçte aynı anda → tek bayi, tek bağlantı SMS'i
$id=$lead(1); $submit($db,$id,'0555 100 0701','tek@example.test','Paralel Klinik');
$res=$par(array_fill(0,8,$id));
$wins=array_values(array_filter($res,fn($r)=>($r['auto'] ?? false)===true));
ok(count($wins)===1,'8 paralel istekten yalnız biri hesap açtı ('.json_encode(array_column($res,'reason')).')');
ok(!array_filter($res,fn($r)=>isset($r['error'])),'Paralel isteklerde hata yok');
ok((int)$db->query("SELECT COUNT(*) FROM partner_account WHERE email='tek@example.test'")->fetchColumn()===1,'Tek bayi kaydı');
$sms=$db->query("SELECT body,partner_id FROM phone_outbox WHERE source_ref LIKE '%demo-link:$id%'")->fetchAll(PDO::FETCH_ASSOC);
ok(count($sms)===1 && $sms[0]['partner_id']===$line,'Bağlantı SMS\'i bir kez, merkez hattından kuyrukta');
// Spam süzgeci: uzun rastgele bağlantı yerine kısa okunur bağlantı (vetzimo.test/k/…), Türkçe harfler korunur, kibar dil.
ok((bool)preg_match('~(?<![/\w])vetzimo\.test/k/([A-Za-z0-9]{10})\b~',$sms[0]['body'],$k) && !str_contains($sms[0]['body'],'#aktivasyon'),'SMS kısa bağlantı içeriyor (uzun belirteç yok): '.$sms[0]['body']);
$target=\VetNet\Cpanel\SmsCompliance::resolveLink($db,$k[1],$now);
ok(is_string($target) && (bool)preg_match('~^https://vetzimo\.test/app#aktivasyon/([0-9a-f]{64})$~',$target,$m),'Kısa bağlantı aktivasyon sayfasına çözülüyor');
ok(str_starts_with($sms[0]['body'],'VetZimo: Sayın Test Kişi, demo hesabınız hazır') && str_contains($sms[0]['body'],'3 gün geçerli') && !str_contains($sms[0]['body'],'hazir')
    && \VetNet\Cpanel\SmsProvider::plan($sms[0]['body'])['encoding']==='TURKISH' && \VetNet\Cpanel\SmsProvider::plan($sms[0]['body'])['segments']<=2,'SMS Türkçe, adla hitap, süreli ve en çok 2 parça: '.$sms[0]['body']);
ok($wins[0]['sms']==='sent' && $wins[0]['mail']==='off' && str_ends_with($wins[0]['phone'],'01'),'Durum: SMS gönderildi, SMTP kapalı → e-posta yok');
$pid=(string)$db->query("SELECT trial_partner FROM clinic_lead_review WHERE lead_id='$id' AND trial_partner IS NOT NULL")->fetchColumn();
ok($pid!=='' && (int)$db->query("SELECT COUNT(*) FROM clinic_subscription WHERE partner_id='$pid' AND kind='trial'")->fetchColumn()===1,'Bayiye deneme dönemi atandı');
ok((string)$db->query("SELECT stage FROM clinic_lead WHERE id='$id'")->fetchColumn()==='won','Başvuru kazanıldı olarak işaretlendi');
ok((string)$db->query("SELECT code_hash FROM demo_verification WHERE lead_id='$id'")->fetchColumn()==='link','Otomatik demo kaydı (bağlantı) tutuldu');
// Bağlantı geçerli: aktivasyon belirteci kayıtlı, sözleşme imzası bekliyor
$tok=$db->query("SHOW TABLES LIKE '%activation%'")->fetchAll(PDO::FETCH_COLUMN);
$found=false; foreach ($tok as $t) { foreach ($db->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN) as $c) if (str_contains($c,'hash')||$c==='token') {
    $q=$db->prepare("SELECT COUNT(*) FROM `$t` WHERE `$c` IN (?,?)"); $q->execute([$m[1],hash('sha256',$m[1])]); if ($q->fetchColumn()) $found=true; } }
ok($found,'Aktivasyon belirteci veritabanında kayıtlı');
// Tekrar çağrı ikinci hesap açmaz
ok(($run($db,$id,$now)['auto'] ?? true)===false,'Aynı başvuru ikinci kez hesap açmıyor');

// 2) 6 farklı başvuru aynı anda → hepsi ayrı bayi, karışma yok
$ids=[]; for ($i=0;$i<12;$i++) { $ids[]=$lead(10+$i); $submit($db,$lead(10+$i),'0555 100 07'.(20+$i),'cok'.$i.'@example.test','Çoklu '.$i); }
$res=$par($ids);
ok(count(array_filter($res,fn($r)=>($r['auto'] ?? false)===true && $r['sms']==='sent'))===12,'12 farklı başvurunun hepsi açıldı, SMS gitti');
ok((int)$db->query("SELECT COUNT(DISTINCT trial_partner) FROM clinic_lead_review WHERE lead_id IN ('".implode("','",$ids)."') AND trial_partner IS NOT NULL")->fetchColumn()===12,'12 ayrı bayi');
foreach ($ids as $i=>$x) {
    $b=(string)$db->query("SELECT o.phone FROM phone_outbox o WHERE o.source_ref LIKE '%demo-link:$x%'")->fetchColumn();
    if (!str_ends_with(preg_replace('/\D/','',$b),'07'.(20+$i))) throw new RuntimeException('SMS yanlış telefona: '.$x);
}
ok(true,'Her bağlantı kendi başvuranının telefonuna');

// 3) Kayıtlı telefon / e-posta → otomatik açılmaz (yönetici onayına kalır)
$submit($db,$lead(30),'0555 100 0701','baska@example.test','Tekrar Klinik');
ok(($run($db,$lead(30),$now)['reason'] ?? '')==='existing','Kayıtlı telefonla ikinci demo açılmadı');
$submit($db,$lead(31),'0555 100 0799','tek@example.test','Tekrar Klinik 2');
ok(($run($db,$lead(31),$now)['reason'] ?? '')==='existing','Kayıtlı e-postayla ikinci demo açılmadı');
// Kayıtlı hesap: başvurana yine de SMS gider (giriş bilgisi), sessiz kalmaz
$n=(new DemoAuto($db,$secret))->notifyApplicant($lead(30),'existing',new CenterContact($db,$secret),new PhoneGateway($db),'https://vetzimo.test',$now);
$b=(string)$db->query("SELECT body FROM phone_outbox WHERE source_ref LIKE '%demo-note:".$lead(30)."%'")->fetchColumn();
ok($n['notice']==='existing' && $n['sms']==='sent' && str_contains($b,'kayıtlı bir hesabınız') && str_contains($b,'vetzimo.test/app') && !str_contains($b,'https://'),'Kayıtlı hesapta başvurana giriş bilgisi SMS ile gitti');
// Yönetici uyarılarının merkez hattı (Merkez Bildirimleri) varsa başvuran SMS'i de o hattan gider
$db->prepare("INSERT INTO center_management(id,kind,payload) VALUES ('00000000000000000000000000000008','center_contact',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
  ->execute([json_encode(['phone'=>'905550009000','email'=>'','linePartner'=>$line,'sms'=>true,'whatsapp'=>false,'mail'=>false])]);
$submit($db,$lead(32),'0555 100 0732','merkezhat@example.test','Merkez Hat Klinik');
$r=$run($db,$lead(32),$now);
$src=(string)$db->query("SELECT source_ref FROM phone_outbox WHERE source_ref LIKE '%demo-link:".$lead(32)."%'")->fetchColumn();
ok($r['auto']===true && $r['sms']==='sent' && str_starts_with($src,'sms:demo-link:'),'Bağlantı SMS\'i yönetici uyarılarıyla aynı merkez hattından');

// Yönetici uyarısı: başvurana bağlantı SMS ile ulaştıysa (yalnız e-posta eksik) telefona SMS gitmez, panel notu kalır;
// demo açılmadıysa kısa (tek parça) SMS gider.
$cc=new CenterContact($db,$secret);
$cc->alert('Demo açıldı · başvurana e-posta gönderilemedi (SMS ulaştı)','başvurana e-posta gitmedi','/yonetim?tab=basvurular','demo-link:T1',$now,['dealer','support'],'support','');
$cc->alert('Demo başvurusu yönetici onayı bekliyor','Otomatik demo açılmadı','/yonetim?tab=basvurular','demo-link:T2',$now,['dealer','support'],'support','VetZimo - Demo basvurusu onay bekliyor: kayitli hesap. Yonetim > Basvurular');
$t1=(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source_ref LIKE '%alert:demo-link:T1%'")->fetchColumn();
$t2=$db->query("SELECT body FROM phone_outbox WHERE source_ref LIKE '%alert:demo-link:T2%'")->fetchAll(PDO::FETCH_COLUMN);
ok($t1===0,'SMS ulaşmışken yöneticiye "bağlantı eksik" SMS\'i gitti');
ok(count($t2)===1 && mb_strlen($t2[0])<=160 && str_contains($t2[0],'onay bekliyor'),'Onay bekleyen başvuru için kısa yönetici SMS\'i yok: '.json_encode($t2));

// 4) Merkez SMS yolu / hattı yoksa SMS 'off' (yönetici uyarısı için), hesap yine açılır
$db->prepare("UPDATE center_management SET payload=? WHERE id='00000000000000000000000000000007'")->execute([json_encode(['enabled'=>true,'days'=>14,'plan'=>'','linePartner'=>''])]);
$db->exec("DELETE FROM center_management WHERE kind='center_contact'");
$submit($db,$lead(40),'0555 100 0740','hatsiz@example.test','Hatsız Klinik');
$r=$run($db,$lead(40),$now);
ok($r['auto']===true && $r['sms']==='off','SMS yolu yokken durum "off" bildiriliyor (sessiz kayıp yok)');

// 5) Otomatik demo kapalı → hiçbir şey açılmaz
$db->prepare("UPDATE center_management SET payload=? WHERE id='00000000000000000000000000000007'")->execute([json_encode(['enabled'=>false])]);
$submit($db,$lead(50),'0555 100 0750','kapali@example.test','Kapalı Klinik');
ok($run($db,$lead(50),$now)===['auto'=>false],'Otomatik demo kapalıyken hesap açılmadı');
// Kapalıyken de başvurana "başvurunuz alındı" gider (bu kez hat yok → kanal kapalı bildirilir)
$n=(new DemoAuto($db,$secret))->notifyApplicant($lead(50),'off',new CenterContact($db,$secret),new PhoneGateway($db),'https://vetzimo.test',$now);
ok($n['notice']==='review' && $n['sms']==='off' && $n['mail']==='off','Kapalı + hat yok: durum açıkça "off" (yönetici uyarısına düşer)');
echo "tamam\n";
