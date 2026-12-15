<?php
declare(strict_types=1);
// Yeni açılan bayiler VetZimo SMS ile açılır: kredi bitse ve telefon eşleşmiş olsa bile SMS kendiliğinden telefon hattına geçmez.
// Telefon hattını isteyen bayi Telefon Bağlantısı › Ayarlar'dan kendisi seçer. Eski bayilerin (kayıtsız) davranışı değişmez.
// Çoklu süreç: aynı anda 6 süreç 5'er bayi açar; her yeni bayi tek bir ayar satırı alır, çakışma ve hata olmaz.
use VetNet\Cpanel\{Database,Installer,Center,Totp,SessionRepository,IdentityApi,DealerLogin,Commerce,PhoneGateway,SmsProvider,AddonPackages};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$secret='GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
$key=base64_encode(str_repeat('n',32));
$config=['rateSecret'=>str_repeat('r',32),'encryptionKey'=>$key];
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>'http://127.0.0.1:9','whatsappGraphBase'=>'http://127.0.0.1:9']);
$center=new Center($db,$config);
if (($argv[1] ?? '')==='work') {
    // Çoklu süreç: her süreç 5 bayi açar (denetim kaydı merkez hesabı yerine bayi hesabıyla yazılır).
    $w=(int)$argv[2]; $ids=[];
    for ($i=0;$i<5;$i++) $ids[]=$center->create([],(object)['name'=>'Eszaman '.$w.'-'.$i,'phone'=>sprintf('0555%07d',2100000+$w*10+$i),'email'=>"es$w-$i@example.test"],time(),false)['id'];
    echo implode(',',$ids); exit(0);
}
$now=time();
(new Installer($db,dirname(__DIR__)))->install('Ilk Bayi','05551000400','ilk@example.test','Ilk-bayi-sifre-42',['email'=>'admin@example.test','password'=>'Center-password-42','secret'=>$secret,'otp'=>Totp::code($secret,intdiv($now,30)),'key'=>$key]);
$sp=new SmsProvider($db); $sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
ok($sp->ready(),'VetZimo SMS hazır değil');
$gw=new PhoneGateway($db); $addon=new AddonPackages($db);
$device=function(string $partner) use ($db,$now): void {
    $db->prepare('INSERT INTO phone_device(id,partner_id,name,token_hash,created_at) VALUES (?,?,?,?,?)')->execute([bin2hex(random_bytes(16)),$partner,'Telefon',hash('sha256',random_bytes(16)),$now]);
};
$setPhoneSms=function(string $partner, array $extra=[]) use ($db,$now): void {
    $q=$db->prepare('SELECT settings FROM phone_gateway WHERE partner_id=?'); $q->execute([$partner]);
    $s=json_decode((string)$q->fetchColumn(),true) ?: [];
    $db->prepare('INSERT INTO phone_gateway(partner_id,settings,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE settings=VALUES(settings)')->execute([$partner,json_encode(array_replace($s,['sms'=>true],$extra)),$now]);
};

// ── 1) Eski bayi (kurulumdaki ilk bayi, ayar satırı yok): kredisiz + telefon eşleşmiş → eskisi gibi telefon hattı (bozulmaz)
$old=(string)$db->query('SELECT id FROM partner_account ORDER BY created_at LIMIT 1')->fetchColumn();
ok((int)$db->query('SELECT COUNT(*) FROM phone_gateway WHERE partner_id='.$db->quote($old))->fetchColumn()===0,'Kurulum bayisine ayar satırı yazıldı');
$device($old); $setPhoneSms($old);
ok($gw->smsVia($old)==='','Eski bayinin telefon hattına dönüşü bozuldu');

// ── 2) Yeni bayi: VetZimo SMS ile açılır
$fresh=$center->create(['account_id'=>'x'],(object)['name'=>'Yeni Klinik','phone'=>'05551000401','email'=>'yeni@example.test'],$now,false);
$p=$fresh['id'];
$q=$db->prepare('SELECT settings FROM phone_gateway WHERE partner_id=?'); $q->execute([$p]);
$saved=json_decode((string)$q->fetchColumn(),true);
ok(($saved['smsVia']??'')==='vetzimo' && ($saved['smsVzOnly']??false)===true,'Yeni bayi VetZimo SMS ile açılmadı: '.json_encode($saved));
$s=$gw->settings($p);
ok($s['smsVia']==='vetzimo' && $s['smsViaSet']===false && $s['smsVzOnly']===true && $s['sms']===false,'Yeni bayi ayarları yanlış');
ok($gw->smsVia($p)==='netgsm','Yeni bayi VetZimo SMS yolunda değil');
// Kredisiz: otomatik işler boşa harcanmaz (kredi gelince gider), telefon da eşleşse kendiliğinden telefona geçmez
ok($gw->route($p,'sms')===false,'Kredisiz yeni bayide otomatik SMS kuyruğa girdi');
$device($p); $setPhoneSms($p);
ok($gw->smsVia($p)==='netgsm','Telefon eşleşince yeni bayi kendiliğinden telefon hattına geçti');
try { $gw->enqueue($p,'sms','05321112233','Deneme','manual','note:yeni',1,$now); $ok=false; } catch (RuntimeException $e) { $ok=$e->getCode()===429; }
ok($ok,'Kredisiz yeni bayide mesaj telefon hattına düştü (kredi uyarısı verilmeli)');
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=".$db->quote($p)." AND via=''")->fetchColumn()===0,'Telefon kuyruğuna mesaj düştü');
// Kredi gelince VetZimo'dan gider
$addon->add($p,'vsms',5,'Hediye SMS','grant:yeni-bayi',$now);
ok($gw->route($p,'sms')===true,'Kredi gelince otomatik SMS açılmadı');
$id=$gw->enqueue($p,'sms','05321112233','Deneme','manual','note:yeni2',1,$now);
ok($db->query('SELECT via FROM phone_outbox WHERE id='.(int)$id)->fetchColumn()==='netgsm','Krediyle mesaj VetZimo yoluna girmedi');

// ── 3) Bayi telefon hattını kendisi seçer (Ayarlar'dan kaydetme ile aynı kayıt): telefon hattı geçerli olur
$setPhoneSms($p,['smsVia'=>'phone','smsViaSet'=>true]);
ok($gw->smsVia($p)==='','Telefon hattını seçen yeni bayi telefona geçmedi');
ok($gw->route($p,'sms')===true,'Telefon hattı seçilince otomatik SMS kapalı kaldı');
// Sonra yine VetZimo'yu seçerse VetZimo'ya döner
$setPhoneSms($p,['smsVia'=>'vetzimo','smsViaSet'=>true]);
ok($gw->smsVia($p)==='netgsm','VetZimo seçimi geri alınamadı');

// ── 4) Çoklu süreç: 6 süreç aynı anda 5'er bayi açar
$procs=[]; $pipes=[];
for($i=0;$i<6;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'work',(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
$ids=[]; $errs='';
foreach($procs as $i=>$pr){ $out=stream_get_contents($pipes[$i][1]); $errs.=stream_get_contents($pipes[$i][2]); $code=proc_close($pr); ok($code===0,'Eşzamanlı bayi açma süreci hata verdi: '.$errs.$out); $ids=array_merge($ids,array_filter(explode(',',trim($out)))); }
ok(count($ids)===30 && count(array_unique($ids))===30,'Eşzamanlı açılan bayi sayısı yanlış: '.count($ids));
$in=implode(',',array_map([$db,'quote'],$ids));
ok((int)$db->query("SELECT COUNT(*) FROM phone_gateway WHERE partner_id IN ($in) AND settings LIKE '%\"smsVzOnly\":true%'")->fetchColumn()===30,'Eşzamanlı açılan bayilerin SMS ayarı eksik');
foreach ($ids as $id) ok($gw->smsVia($id)==='netgsm','Eşzamanlı açılan bayi VetZimo SMS yolunda değil: '.$id);
// Bayi izolasyonu: yeni bayilerin kaydı eski bayinin ayarını değiştirmedi
ok($gw->smsVia($old)==='' && $gw->settings($old)['smsVzOnly']===false,'Yeni bayiler eski bayinin ayarını etkiledi');
echo "new-dealer-sms: TAMAM\n";
