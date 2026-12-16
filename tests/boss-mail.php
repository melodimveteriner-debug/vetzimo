<?php
declare(strict_types=1);
// Günlük patron raporu e-postası: saatinden önce gitmez, saatinde bir kez gider (aynı gün ikinci yok), tüm klinik + şube şube
// rakamlar (tahsilat esası, ekrandaki Patron Ekranı hesabıyla aynı), başka bayinin verisi yok, kapalıyken gitmez, saat değişimi,
// süresi biten bayiye gitmez, alıcı yoksa atlanır, gönderim hatasında en fazla 3 deneme, kota (429) deneme sayılmaz,
// 6 eşzamanlı görev aynı günde tek e-posta, ayar doğrulaması (422), zamanlanmış görev kaydı ve arayüz.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,BossMail,ClinicMailPrefs};
require __DIR__.'/bootstrap.php';
foreach (['BossMail','ClinicMailPrefs','BossBoard'] as $c) require_once dirname(__DIR__).'/src/'.$c.'.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function code(callable $f): int { try { $f(); return 0; } catch (RuntimeException $e) { return (int)$e->getCode(); } }
$dsn=getenv('VETNET_TEST_DSN');
$tz=new DateTimeZone('Europe/Istanbul');
$at=fn(string $local)=>(new DateTimeImmutable($local,$tz))->getTimestamp();
$fake=function(?string $log=null,int $fail=0){ return new class($log,$fail){ public array $mails=[]; public function __construct(private ?string $log,private int $fail){}
    public function send(string $ch,string $to,string $subject,string $body,bool $bg): void { if($this->fail) throw new RuntimeException('SMTP kapalı',$this->fail); $this->mails[]=[$to,$subject,$body]; if($this->log) file_put_contents($this->log,$to."\n",FILE_APPEND|LOCK_EX); } }; };

if (($argv[1]??'')==='run') {   // eşzamanlı görev: ortak başlama anı
    $db=Database::connect($dsn,'root',''); $db->query('SELECT 1');
    $go=(float)$argv[4]; while (microtime(true)<$go) usleep(100);
    $m=$fake($argv[3]);
    $r=(new BossMail($db))->run(fn($p)=>[$m,'patron@klinik.test','Klinik'],'https://ornek.test',(int)$argv[2]);
    echo $r['sent'];
    exit(0);
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Patron Posta','05551000611','patronposta@example.test','Patron-posta-secret-42');
$now=$at('2026-12-14 11:00');
$login=new DealerLogin($db,str_repeat('c',32)); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000611','Patron-posta-secret-42','192.0.2.61',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=(new IdentityApi($db))->actor($cookies,$now); $p=(string)$boss['partner_id'];
// İkinci bayi: kendi yöneticisi ve kendi satışı var; A'nın e-postasında görünmemeli.
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH6','Öteki Klinik','oth6@example.test',1,NOW(),NOW())")->execute();
$db->prepare("INSERT INTO identity_account(id,kind,identifier,blocked) VALUES ('a-oth','phone','05559990061',0)")->execute();
$db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES ('m-oth','a-oth','p-other','dealer','','Öteki Yönetici','{}','active')")->execute();
// Yöneticisi olmayan (yalnız kayıtlı) bayi sıraya girmez.
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-empty','EMP6','Yöneticisiz','emp6@example.test',1,NOW(),NOW())")->execute();

$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez Şube','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey Şube','status'=>'Aktif']];
$s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Örnek Müşteri','phone'=>'05550000611'],(object)['id'=>'c2','branch'=>'kuzey','name'=>'Örnek Borçlu','phone'=>'05550000612']];
$S=fn(string $id,string $br,string $d,string $amt,string $paid,string $m='Nakit',string $cl='c1')=>(object)['id'=>$id,'branch'=>$br,'client'=>$cl,'date'=>$d,'amount'=>$amt,'paid'=>$paid,'method'=>$m,'detail'=>'Muayene',
  'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>$amt,'vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'discount'=>'0','discountType'=>'GenelToplamTL'];
$s->sales=[$S('s1','merkez','2026-12-14','1000.00','1000.00'),$S('s2','kuzey','2026-12-14','400.00','400.00','Kredi Kartı','c2'),$S('s3','merkez','2026-12-13','600.00','600.00'),
  $S('s4','kuzey','2026-12-14','250.00','0','Nakit','c2')];
$s->appointments=[(object)['id'=>'a1','branch'=>'merkez','date'=>'2026-12-14','time'=>'09:00','status'=>'Tamamlandı','client'=>'c1','service'=>'Kontrol'],
  (object)['id'=>'a2','branch'=>'kuzey','date'=>'2026-12-14','time'=>'10:00','status'=>'Gelmedi','client'=>'c2','service'=>'Kontrol']];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);

$mail=new BossMail($db); $prefs=new ClinicMailPrefs($db);
$m=$fake(); $to=fn($p)=>[$m,'patron@klinik.test','Klinik'];
VetNet\Cpanel\BossBoard::ensure($db);
$flush=fn()=>$db->exec('DELETE FROM boss_cache');

// 1) Ayar: varsayılan açık + 20:00; doğrulama
$v=$prefs->view($p); ok($v['boss']===['on'=>true,'at'=>'20:00'],'Varsayılan patron raporu ayarı yanlış: '.json_encode($v['boss']));
ok(code(fn()=>$prefs->save($p,(object)['boss'=>(object)['on'=>true,'at'=>'24:10']],time()))===422,'Geçersiz rapor saati kabul edildi');
ok(code(fn()=>$prefs->save($p,(object)['boss'=>(object)['on'=>true,'at'=>'8:00']],time()))===422,'Biçimsiz rapor saati kabul edildi');
// Diğer e-posta ayarlarını kaydetmek rapor ayarını bozmaz (eski ekrandan boss alanı gelmese de)
$prefs->save($p,(object)['cats'=>(object)['vaccines'=>'digest']],time());
ok($prefs->view($p)['boss']===['on'=>true,'at'=>'20:00'],'Başka ayar kaydı patron raporu ayarını değiştirdi');

// 2) Saatinden önce gitmez
ok($mail->due($at('2026-12-14 19:59'))===[],'20:00 öncesi rapor sıraya girdi');
$r=$mail->run($to,'https://ornek.test',$at('2026-12-14 19:59')); ok($r['sent']===0 && !$m->mails,'20:00 öncesi rapor gitti');

// 3) Saatinde: A ve öteki bayi sırada, yöneticisiz bayi yok
$due=$mail->due($at('2026-12-14 20:05')); sort($due);
ok(count($due)===2 && in_array($p,$due,true) && in_array('p-other',$due,true),'Sıra yanlış: '.json_encode($due));
ok(!in_array('p-empty',$due,true),'Yöneticisi olmayan bayi sıraya girdi');
$flush();
ok($mail->one($p,$to,'https://ornek.test',$at('2026-12-14 20:05'))==='sent','A bayisine rapor gitmedi');
[$rcpt,$subject,$body]=$m->mails[0];
if (getenv('VZ_DUMP')) file_put_contents(getenv('VZ_DUMP'),$subject."\n\n".$body);
ok($rcpt==='patron@klinik.test' && str_contains($subject,'Günlük patron raporu 14.12.2026') && str_contains($subject,'1.400,00 ₺'),'Konu yanlış: '.$subject);
ok(str_contains($body,'TÜM KLİNİK (2 şube)') && str_contains($body,'── Merkez Şube ──') && str_contains($body,'── Kuzey Şube ──'),'Şube bölümleri eksik:'."\n".$body);
$parts=preg_split('/── (Merkez Şube|Kuzey Şube) ──/u',$body);
ok(count($parts)===3,'Şube ayrımı okunamadı');
ok(str_contains($parts[0],'Bugünkü ciro (tahsilat): 1.400,00 ₺'),'Toplam ciro yanlış:'."\n".$parts[0]);
ok(str_contains($parts[0],'Satış sayısı: 2'),'Toplam satış sayısı yanlış (tahsil edilmeyen sayıldı):'."\n".$parts[0]);
ok(str_contains($parts[1],'Bugünkü ciro (tahsilat): 1.000,00 ₺') && str_contains($parts[2],'Bugünkü ciro (tahsilat): 400,00 ₺'),'Şube cirosu yanlış:'."\n".$body);
ok(str_contains($parts[1],'dünkü güne göre'),'Dün karşılaştırması yok');
ok(str_contains($parts[0],'Açık alacak: 250,00 ₺'),'Açık alacak yanlış');
ok(str_contains($parts[2],'gelmeyen 1') && str_contains($parts[1],'tamamlanan 1'),'Şube randevuları yanlış');
ok(str_contains($body,'Nakit 1.000,00 ₺') && str_contains($body,'Kredi Kartı 400,00 ₺'),'Ödeme yöntemleri yok');
ok(!str_contains($body,'Öteki') && !str_contains($body,'p-other'),'Başka bayinin verisi raporda');
ok(str_contains($body,'https://ornek.test/clinic#patron-ekrani') && str_contains($body,'E-posta ayarları'),'Bağlantılar eksik');

// 4) Aynı gün ikinci kez gitmez; öteki bayi kendi raporunu alır (A'nın rakamlarıyla değil)
$m->mails=[];
$r=$mail->run($to,'https://ornek.test',$at('2026-12-14 21:00'));
ok($r['sent']===1 && count($m->mails)===1 && !str_contains($m->mails[0][2],'1.400,00') && !str_contains($m->mails[0][2],'Merkez Şube'),'Öteki bayinin raporu yanlış: '.json_encode($r));
$m->mails=[]; $r=$mail->run($to,'https://ornek.test',$at('2026-12-14 23:00'));
ok($r['sent']===0 && !$m->mails,'Aynı gün ikinci rapor gitti');
// Gece yarısından sonra dünün raporu ertesi güne taşınmaz; ertesi gün 20:00'yi bekler
ok($mail->due($at('2026-12-15 00:30'))===[],'Gece yarısı rapor sıraya girdi');

// 5) Saat değişimi: 18:30 → 18:31'de gider; kapalı bayiye hiç gitmez
$prefs->save($p,(object)['boss'=>(object)['on'=>true,'at'=>'18:30']],time());
$prefs->save('p-other',(object)['boss'=>(object)['on'=>false,'at'=>'20:00']],time());
ok($mail->due($at('2026-12-15 18:29'))===[],'Saatinden önce sıraya girdi');
ok($mail->due($at('2026-12-15 18:31'))===[$p],'Yeni saat uygulanmadı');
ok($mail->due($at('2026-12-15 22:00'))===[$p],'Kapalı bayi sıraya girdi');
$flush(); $m->mails=[];
$mail->run($to,'https://ornek.test',$at('2026-12-15 18:31')); ok(count($m->mails)===1 && str_contains($m->mails[0][1],'15.12.2026'),'Yeni saatte rapor gitmedi');

// 6) Alıcı yoksa atlanır (o gün için kapanır, döngüye girmez)
$r=$mail->run(fn($x)=>[$m,'','Klinik'],'https://ornek.test',$at('2026-12-16 19:00'));
ok($r['sent']===0 && $r['skipped']===1 && $mail->due($at('2026-12-16 19:05'))===[],'Alıcısız bayi tekrar sıraya girdi');

// 7) Gönderim hatası: en fazla 3 deneme; kota (429) deneme sayılmaz
$bad=$fake(null,502); $quota=$fake(null,429); $toBad=fn($x)=>[$bad,'patron@klinik.test','K']; $toQuota=fn($x)=>[$quota,'patron@klinik.test','K'];
$t=$at('2026-12-17 19:00');
for ($i=0;$i<5;$i++) $mail->run($toQuota,'https://ornek.test',$t+$i);
ok($mail->due($t+10)===[$p],'Kota hatası deneme hakkını tüketti');
$res=[]; for ($i=0;$i<5;$i++) $res[]=$mail->run($toBad,'https://ornek.test',$t+20+$i)['failed'];
ok($res===[1,1,1,0,0] && $mail->due($t+40)===[],'Hata denemesi 3 ile sınırlanmadı: '.json_encode($res));
$m->mails=[]; $mail->run($to,'https://ornek.test',$at('2026-12-18 19:00')); ok(count($m->mails)===1,'Hatalı günden sonra ertesi gün rapor gitmedi');

// 8) Süresi biten bayi (abonelik kaydı var ama bugünü kapsamıyor) rapor almaz
$hasSub=(bool)$db->query("SHOW TABLES LIKE 'clinic_subscription'")->fetchColumn();
if ($hasSub) {
    $cols=array_column($db->query('SHOW COLUMNS FROM clinic_subscription')->fetchAll(PDO::FETCH_ASSOC),'Field');
    $saved=$db->query("SELECT * FROM clinic_subscription WHERE partner_id=".$db->quote($p))->fetchAll(PDO::FETCH_ASSOC);
    $db->prepare('DELETE FROM clinic_subscription WHERE partner_id=?')->execute([$p]);
    $row=['partner_id'=>$p,'starts_on'=>'2020-01-01','ends_on'=>'2020-12-31','plan_id'=>'pro','plan_name'=>'Pro','kind'=>'assigned'];
    $ins=function(array $row) use ($db,$cols) { $row=array_intersect_key($row,array_flip($cols)); try { $db->prepare('INSERT INTO clinic_subscription('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row)); return true; } catch (PDOException) { return false; } };
    ok($ins($row),'Abonelik kaydı eklenemedi');
    {
        $m->mails=[]; $r=$mail->run($to,'https://ornek.test',$at('2026-12-19 19:00'));
        ok($r['sent']===0 && !$m->mails && $r['skipped']===1,'Süresi biten bayiye rapor gitti');
        if (getenv('VZ_DUMP')) file_put_contents(getenv('VZ_DUMP'),"\n[abonelik denetimi çalıştı]\n",FILE_APPEND);
    }
    $db->prepare('DELETE FROM clinic_subscription WHERE partner_id=?')->execute([$p]);
    foreach ($saved as $sv) { unset($sv['id']); $ins($sv); }
}

// 9) Eşzamanlılık: 6 görev aynı anda, aynı gün → tek e-posta
$prefs->save($p,(object)['boss'=>(object)['on'=>true,'at'=>'20:00']],time());
$prefs->save('p-other',(object)['boss'=>(object)['on'=>true,'at'=>'20:00']],time());
$log=tempnam(sys_get_temp_dir(),'bossmail'); $go=sprintf('%.4f',microtime(true)+0.9); $procs=[]; $pipes=[];
for ($i=0;$i<6;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'run',(string)$at('2026-12-20 20:10'),$log,$go],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,getenv());
$sum=0; foreach ($procs as $i=>$pr) { $sum+=(int)trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($pr); ok($err==='','Alt süreç hatası: '.$err); }
$lines=array_filter(explode("\n",(string)file_get_contents($log))); unlink($log);
ok($sum===2 && count($lines)===2,'Eşzamanlı görevler raporu tekrarladı: toplam '.$sum.', e-posta '.count($lines));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_mail_pref WHERE last_boss='2026-12-20'")->fetchColumn()===2,'Gün kaydı yanlış');

// 10) Zamanlanmış görev ve arayüz bağlantıları
$root=dirname(__DIR__);
ok(str_contains(file_get_contents($root.'/src/CronGuard.php'),"'boss-mail' => 300") && is_file($root.'/bin/boss-mail.php'),'Zamanlanmış görev kaydı yok');
ok(str_contains(file_get_contents($root.'/bin/boss-mail.php'),"CronGuard::begin(\$db, 'boss-mail')"),'Görev kilidi yok');
$ui=file_get_contents($root.'/public/mail-prefs-ui.js');
ok(str_contains($ui,'Günlük patron raporu') && str_contains($ui,'name: "bossAt"') && str_contains($ui,'name: "bossOn"'),'Ayar ekranında patron raporu yok');
ok(str_contains(file_get_contents($root.'/public/clinic-suite-ui.js'),'mail-prefs-ui.js?v=2'),'Ayar ekranı sürümü yenilenmedi');
ok((bool)preg_match("~/api/ops/mail-prefs.{0,900}bossAvailable.{0,200}packageActor~s",file_get_contents($root.'/public/index.php')),'Paket denetimi rotada yok');
echo "Günlük patron raporu e-postası doğru\n";
