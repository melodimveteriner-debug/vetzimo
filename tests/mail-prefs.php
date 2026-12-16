<?php
declare(strict_types=1);
// E-posta ayarları: varsayılan eski davranışı korur (her tür anında), Kapalı / Günlük özet / gönderim saatleri, önemli
// e-postalar her zaman gider, özet saati ve ertesi gün kesimi, aynı gün ikinci özet yok, gönderim hatasında kayıt kaybolmaz,
// bayi yalıtımı, 422 doğrulama, eşzamanlı özet (tek e-posta) ve eşzamanlı kayıt.
use VetNet\Cpanel\{Database,Installer,ClinicMailPrefs,DeliveryNotice,Notifications};
require __DIR__.'/bootstrap.php';
foreach (['ClinicMailPrefs','DeliveryNotice','Notifications'] as $c) require_once dirname(__DIR__).'/src/'.$c.'.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function code(callable $f): int { try { $f(); return 0; } catch (RuntimeException $e) { return (int)$e->getCode(); } }
$dsn=getenv('VETNET_TEST_DSN');
$at=fn(string $local)=>(new DateTimeImmutable($local,new DateTimeZone('Europe/Istanbul')))->getTimestamp();
$fake=function(?string $log=null,bool $fail=false){ return new class($log,$fail){ public array $mails=[]; public function __construct(private ?string $log,private bool $fail){}
    public function send(string $ch,string $to,string $subject,string $body,bool $bg): void { if($this->fail) throw new RuntimeException('SMTP kapalı',502); $this->mails[]=[$to,$subject,$body]; if($this->log) file_put_contents($this->log,$subject."\n",FILE_APPEND|LOCK_EX); } }; };
if (($argv[1]??'')==='digest') {   // eşzamanlı özet çalışması
    $db=Database::connect($dsn,'root','');
    $m=$fake($argv[3]);
    echo (new ClinicMailPrefs($db))->sendDigests(fn($p)=>[$m,'yonetici@klinik.test','Klinik'],'https://ornek.test',(int)$argv[2]);
    exit(0);
}
if (($argv[1]??'')==='save') {     // eşzamanlı kayıt
    $db=Database::connect($dsn,'root','');
    $mode=['instant','digest','off'][(int)$argv[3]%3];
    (new ClinicMailPrefs($db))->save($argv[2],(object)['cats'=>(object)['vaccines'=>$mode],'digestAt'=>'0'.((int)$argv[3]%3+7).':00'],time());
    exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Posta Ayar','05551000477','ayar@example.test','Ayar-test-secret-4242');
$a=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$row=$db->query("SELECT * FROM partner_account WHERE id=".$db->quote($a))->fetch(PDO::FETCH_ASSOC);
foreach ($row as $col=>$v) if (is_string($v) && $v!=='' && $v===(string)$row['id']) $row[$col]='p-b';
$row['id']='p-b'; if (isset($row['code'])) $row['code']='BAYIB'; if (isset($row['email'])) $row['email']='b@example.test'; if (isset($row['phone'])) $row['phone']='05551000478';
$db->prepare('INSERT INTO partner_account('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
$b='p-b';
$prefs=new ClinicMailPrefs($db);

// 1) Varsayılan: ayar açılmamış bayide her tür anında (eski davranış)
foreach (array_keys(ClinicMailPrefs::CATEGORIES) as $k) ok($prefs->decide($a,$k,time())===['send'],"Varsayılan $k anında değil");
ok(count($prefs->view($a)['categories'])===count(ClinicMailPrefs::CATEGORIES) && $prefs->view($a)['pendingDigest']===0,'Ayar ekranı eksik');
ok(ClinicMailPrefs::category('clinic','Evden Takip · ACİL gözlem','')==='important' && ClinicMailPrefs::category('clinic','Evden Takip · Aranma isteği','')==='homecare' && ClinicMailPrefs::category('clinic','Yeni randevu · Pamuk','')==='appointmentsNew'
    && ClinicMailPrefs::category('clinic','Randevu iptal edildi','')==='appointmentsChanged' && ClinicMailPrefs::category('clinic','Web randevusu · Zeytin','')==='webBooking'
    && ClinicMailPrefs::category('clinic','Kritik stok uyarısı','')==='stockCritical' && ClinicMailPrefs::category('visit_clinic','Talep','')==='homeVisits','Tür eşlemesi yanlış');

// 2) Doğrulama (422) — kayıt değişmez
ok(code(fn()=>$prefs->save($a,(object)['cats'=>(object)['bilinmeyen'=>'off']],time()))===422,'Bilinmeyen tür kabul edildi');
ok(code(fn()=>$prefs->save($a,(object)['cats'=>(object)['personal'=>'digest']],time()))===422,'Kişisel görev için özet kabul edildi');
ok(code(fn()=>$prefs->save($a,(object)['cats'=>(object)['vaccines'=>'sometimes']],time()))===422,'Geçersiz kip kabul edildi');
ok(code(fn()=>$prefs->save($a,(object)['digestAt'=>'25:00'],time()))===422,'Geçersiz özet saati kabul edildi');
ok(code(fn()=>$prefs->save($a,(object)['window'=>(object)['on'=>true,'from'=>'09:00','to'=>'09:00']],time()))===422,'Eşit gönderim saatleri kabul edildi');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_mail_pref")->fetchColumn()===0,'Hatalı kayıt yazıldı');

// 3) A bayisi: yeni randevu kapalı, aşı özet, kişisel görev kapalı, 09:00-18:00 gönderim aralığı. B bayisi etkilenmez.
$v=$prefs->save($a,(object)['cats'=>(object)['appointmentsNew'=>'off','vaccines'=>'digest','personal'=>'off'],'digestAt'=>'08:30','window'=>(object)['on'=>true,'from'=>'09:00','to'=>'18:00']],time());
ok($v['digestAt']==='08:30' && $v['window']['on']===true && array_column($v['categories'],'mode','key')['vaccines']==='digest','Kayıt ekrana yansımadı');
$early=$at('2031-01-07 07:00');
ok($prefs->decide($a,'appointmentsNew',$early)===['off'] && $prefs->decide($a,'vaccines',$early)===['digest'] && $prefs->decide($a,'personal',$early)===['off'],'A kararları yanlış');
ok($prefs->decide($a,'appointmentsChanged',$early)===['hold',$at('2031-01-07 09:00')],'Saat dışı e-posta beklemeye alınmadı');
ok($prefs->decide($a,'appointmentsChanged',$at('2031-01-07 18:30'))===['hold',$at('2031-01-08 09:00')],'Akşam e-postası ertesi sabaha kalmadı');
ok($prefs->decide($a,'appointmentsChanged',$at('2031-01-07 10:00'))===['send'],'Saat içi e-posta gitmedi');
ok($prefs->decide($a,'important',$early)===['send'],'Önemli e-posta engellendi');
foreach (['appointmentsNew','vaccines','personal','appointmentsChanged'] as $k) ok($prefs->decide($b,$k,$early)===['send'],"B bayisi A ayarından etkilendi ($k)");
// Gece yarısını aşan aralık (22:00-06:00)
ok(ClinicMailPrefs::windowWait(['on'=>true,'from'=>'22:00','to'=>'06:00'],$at('2031-01-07 23:30'))===null && ClinicMailPrefs::windowWait(['on'=>true,'from'=>'22:00','to'=>'06:00'],$at('2031-01-07 12:00'))===$at('2031-01-07 22:00'),'Gece aralığı yanlış');

// 4) Kuyruk: kapalı → gönderilmiş sayılır, özet → özete eklenir, saat dışı → bekler, ACİL → hemen denenir; B bayisi aynen gider
$n=new DeliveryNotice($db);
$n->add($a,'merkez','','clinic','k1','Yeni randevu · Pamuk','/clinic#record/appointments/1');
$n->add($a,'merkez','','clinic','k2','Aşı ve takip uyarısı','/clinic#record/followups/2');
$n->add($a,'merkez','','clinic','k3','Randevu saati değişti · Pamuk','/clinic#record/appointments/3');
$n->add($a,'merkez','','clinic','k4','Evden Takip · ACİL gözlem','/clinic#homecare');
$n->add($b,'merkez','','clinic','k5','Yeni randevu · Zeytin','/clinic#record/appointments/5');
$n->send(new Notifications($db,str_repeat('n',32)),'https://ornek.test',$early);
$st=$db->query("SELECT title,sent_at,next_at,attempts,partner_id FROM clinic_delivery_notice ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$byT=array_column($st,null,'title');
ok($byT['Yeni randevu · Pamuk']['sent_at']!==null && (int)$byT['Yeni randevu · Pamuk']['attempts']===0,'Kapalı tür gönderilmiş sayılmadı');
ok($byT['Aşı ve takip uyarısı']['sent_at']!==null && (int)$db->query("SELECT COUNT(*) FROM clinic_mail_digest WHERE partner_id=".$db->quote($a)." AND sent_at IS NULL")->fetchColumn()===1,'Özet türü özete eklenmedi');
ok($byT['Randevu saati değişti · Pamuk']['sent_at']===null && (int)$byT['Randevu saati değişti · Pamuk']['next_at']===$at('2031-01-07 09:00') && (int)$byT['Randevu saati değişti · Pamuk']['attempts']===0,'Saat dışı e-posta beklemedi');
ok((int)$byT['Evden Takip · ACİL gözlem']['attempts']===1,'ACİL e-posta hemen denenmedi');
ok((int)$byT['Yeni randevu · Zeytin']['attempts']===1,'B bayisinin e-postası denenmedi (yalıtım)');
// İkinci çalışma özet kaydını çoğaltmaz
$n->send(new Notifications($db,str_repeat('n',32)),'https://ornek.test',$early+60);
ok((int)$db->query("SELECT COUNT(*) FROM clinic_mail_digest")->fetchColumn()===1,'Özet kaydı çoğaldı');

// 5) Özet saati, kesim ve aynı gün tekrar yok
$prefs->addDigest($a,'vaccines','Aşı · Boncuk','/clinic#record/followups/9','x9',$at('2031-01-07 08:40'));   // kesimden sonra
$m=$fake();
$rcpt=fn($p)=>[$m,'yonetici@klinik.test','Örnek Klinik'];
$p2=new ClinicMailPrefs($db);
ok($p2->sendDigests($rcpt,'https://ornek.test',$at('2031-01-07 08:29'))===0 && $m->mails===[],'Özet saatinden önce gönderildi');
ok($p2->sendDigests($rcpt,'https://ornek.test',$at('2031-01-07 08:45'))===1 && count($m->mails)===1,'Özet gönderilmedi');
ok(str_contains($m->mails[0][1],'(1 bildirim)') && str_contains($m->mails[0][2],'Aşı ve takip uyarısı') && !str_contains($m->mails[0][2],'Boncuk') && str_contains($m->mails[0][2],'https://ornek.test/clinic#bildirim-epostasi'),'Özet içeriği yanlış: '.$m->mails[0][2]);
ok($p2->sendDigests($rcpt,'https://ornek.test',$at('2031-01-07 20:00'))===0,'Aynı gün ikinci özet gitti');
// 6) Ertesi gün gönderim hatası: kayıt kaybolmaz, sonraki çalışmada gider
$bad=$fake(null,true);
ok($p2->sendDigests(fn($p)=>[$bad,'yonetici@klinik.test','Örnek Klinik'],'https://ornek.test',$at('2031-01-08 08:31'))===0,'Hatalı gönderim başarılı sayıldı');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_mail_digest WHERE sent_at IS NULL")->fetchColumn()===1,'Hata sonrası kayıt kayboldu');
ok($p2->sendDigests($rcpt,'https://ornek.test',$at('2031-01-08 08:35'))===1 && str_contains(end($m->mails)[2],'Boncuk'),'Hata sonrası özet yeniden denenmedi');
// Adres yoksa özet beklemede kalır
$prefs->addDigest($a,'vaccines','Aşı · Tarçın','/x','x10',$at('2031-01-09 07:00'));
ok($p2->sendDigests(fn($p)=>[$m,'','Örnek Klinik'],'https://ornek.test',$at('2031-01-09 09:00'))===0 && $p2->sendDigests($rcpt,'https://ornek.test',$at('2031-01-09 09:05'))===1,'Adres eklenince özet gitmedi');

// 7) Eşzamanlı: 6 süreç aynı anda özet çalıştırır → tek e-posta
for ($i=0;$i<25;$i++) $prefs->addDigest($a,'vaccines',"Aşı · Hasta $i",'/x',"c$i",$at('2031-01-10 07:00'));
$prefs->addDigest($b,'labs','Tetkik · B','/y','cb',$at('2031-01-10 07:00'));   // B bayisi varsayılan özet saati 08:30
$log=tempnam(sys_get_temp_dir(),'dg');
$run=function(array $args) use ($dsn) { $ps=[]; foreach ($args as $x) $ps[]=[proc_open([PHP_BINARY,__FILE__,...$x],[1=>['pipe','w'],2=>['pipe','w']],$pp,null,['VETNET_TEST_DSN'=>$dsn]),$pp];
    foreach ($ps as [$pr,$pp]) { stream_get_contents($pp[1]); $e=stream_get_contents($pp[2]); if (proc_close($pr)!==0) throw new RuntimeException('Süreç hata verdi: '.$e); } };
$run(array_fill(0,6,['digest',(string)$at('2031-01-10 09:00'),$log]));
$subjects=array_filter(explode("\n",(string)file_get_contents($log)));
ok(count($subjects)===2 && in_array('VetZimo — Günlük özet (25 bildirim)',$subjects,true) && in_array('VetZimo — Günlük özet (1 bildirim)',$subjects,true),'Eşzamanlı özet tek değil: '.json_encode($subjects,JSON_UNESCAPED_UNICODE));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_mail_digest WHERE sent_at IS NULL")->fetchColumn()===0,'Eşzamanlı özette kayıt kaldı');
unlink($log);
// 8) Eşzamanlı kayıt: tutarlı tek sonuç
$run(array_map(fn($i)=>['save',$b,(string)$i],range(0,5)));
$saved=json_decode((string)$db->query("SELECT prefs FROM clinic_mail_pref WHERE partner_id='p-b'")->fetchColumn(),true);
ok(in_array($saved['cats']['vaccines'],['instant','digest','off'],true) && count($saved['cats'])===count(ClinicMailPrefs::CATEGORIES) && in_array($saved['digestAt'],['07:00','08:00','09:00'],true),'Eşzamanlı kayıt bozuldu');
ok((new ClinicMailPrefs($db))->decide($a,'appointmentsNew',$early)===['off'],'B kaydı A ayarını değiştirdi');
echo "mail-prefs: TAMAM\n";
