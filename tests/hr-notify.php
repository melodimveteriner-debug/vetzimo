<?php
declare(strict_types=1);
// İK izin talebi bildirimleri (sağ üst zil + telefon bildirimi):
// - personel talep gönderince bayi yöneticisine (tüm şubeler) ve yalnız aynı şubenin şube yöneticisine "Yeni izin talebi" düşer;
// - kişinin kendi talebi kendisine düşmez, başka şubenin yöneticisi ve başka klinik görmez, paketinde/izninde İK kapalıysa düşmez;
// - talep onaylanınca/reddedilince/iptal edilince yöneticideki uyarı kendiliğinden kalkar, personele sonuç bildirimi gider
//   (ret notu dahil), kendi iptali kendisine bildirim olmaz; "Okudum" (ack) kalıcıdır;
// - şube yöneticisinin kendi talebi bayi yöneticisine düşer; telefon bildirimi görevi (üyelik numarası taşımayan kişi) aynı sonucu verir;
// - paralel: aynı anda 8 personel talep gönderir, aynı anda 6 okuma yapılırken kararlar verilir; uyarı sayıları tutarlı kalır;
// - kaynak denetimi: ClinicAlerts türü ve kancası, AppHub kategori eşlemesi, uygulama bildirim görevinin sınıfı yüklemesi, 13 dil.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,StaffHr,ClinicAlerts};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$tz=new DateTimeZone('Europe/Istanbul');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',$tz))->getTimestamp(); // Pazartesi

// ---- alt süreçler (ortak başlama anı)
if (in_array($argv[1]??'',['leave','read'],true)) {
  $db=Database::connect($dsn,'root',''); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $actor=json_decode((string)getenv('VZ_ACTOR'),true); $t=(int)$argv[2];
  try {
    if ($argv[1]==='leave') { (new StaffHr($db))->act($actor,'leave',(object)['type'=>'annual','from'=>'2026-12-21','to'=>'2026-12-22','req'=>bin2hex(random_bytes(16))],$t); echo 'K'; }
    else { $n=0; for ($i=0;$i<15;$i++) { $l=(new ClinicAlerts($db))->list($actor,$t)['items']; $n=max($n,count(array_filter($l,fn($x)=>$x['kind']==='leave'))); usleep(20000); } echo 'N'.$n; }
  } catch (Throwable $e) { echo 'E'.get_class($e).':'.$e->getMessage(); }
  exit(0);
}
function par(string $mode,array $actors,int $t): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  foreach ($actors as $i=>$a) $procs[$i]=proc_open([PHP_BINARY,__FILE__,$mode,(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,
    array_merge(getenv(),['VZ_ACTOR'=>json_encode($a),'VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException("alt süreç hatası ($mode): ".$err); }
  return $res;
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('İK Bildirim Test','05551000431','ikb@example.test','Ikb-test-secret-4242');
$login=new DealerLogin($db,str_repeat('n',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000431','Ikb-test-secret-4242','192.0.2.43',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($cookies,$now); $p=(string)$boss['partner_id'];
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-oth','OTH5','Diğer Klinik','oth5@example.test',1,NOW(),NOW())")->execute();
$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif']];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);
StaffHr::ensure($db);

// Sentetik personel (gerçek kişi yok)
$mk=function(string $id,string $role,string $branch,string $name,string $partner='') use ($db,$p) {
  $db->prepare("INSERT INTO identity_account(id,kind,identifier,blocked) VALUES (?,'phone',?,0)")->execute(['a-'.$id,'0555'.random_int(1000000,9999999)]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,'{}','active')")->execute([$id,'a-'.$id,$partner?:$p,$role,$branch,$name]);
};
$mk('m-ayse','staff','merkez','Ayşe Test'); $mk('m-bm','branch','merkez','Merkez Yönetici'); $mk('m-kbm','branch','kuzey','Kuzey Yönetici'); $mk('m-kuzey','staff','kuzey','Kuzey Personel');
$mk('m-odealer','dealer','','Diğer Bayi','p-oth');
for ($i=1;$i<=8;$i++) $mk('m-p'.$i,'staff',$i%2?'merkez':'kuzey','Paralel Personel '.$i);
$A=fn(string $id,string $role,string $branch,string $modules='{}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>$id,'account_id'=>'a-'.$id,'role'=>$role,'branch_id'=>$branch,'name'=>$id,'identifier'=>'','modules'=>$modules];
$ayse=$A('m-ayse','staff','merkez'); $bm=$A('m-bm','branch','merkez'); $kbm=$A('m-kbm','branch','kuzey'); $kuzey=$A('m-kuzey','staff','kuzey');
$other=$A('m-odealer','dealer','','{}','p-oth');
$hr=new StaffHr($db); $alerts=new ClinicAlerts($db);
$leaves=fn(array $a,int $t=0)=>array_values(array_filter($alerts->list($a,$t?:$now)['items'],fn($x)=>$x['kind']==='leave'));
$keys=fn(array $a,int $t=0)=>array_column($leaves($a,$t),'key');

// 1) Talep → doğru yöneticilere
ok($leaves($boss)===[] && $leaves($bm)===[],'boş klinikte izin bildirimi çıktı');
$r=$hr->act($ayse,'leave',(object)['type'=>'annual','from'=>'2026-12-16','to'=>'2026-12-18'],$now);
ok(($r['status']??'')==='pending','personel talebi beklemede değil');
$id=$r['id'];
$b=$leaves($boss);
ok(count($b)===1 && $b[0]['key']==='leave:'.$id && $b[0]['tone']==='warn' && $b[0]['title']==='Yeni izin talebi' && $b[0]['href']==='#insan-kaynaklari' && $b[0]['auto']===true,'bayi yöneticisine izin talebi düşmedi: '.json_encode($b,JSON_UNESCAPED_UNICODE));
ok(str_contains($b[0]['body'],'Ayşe Test') && str_contains($b[0]['body'],'Yıllık izin') && str_contains($b[0]['body'],'16.12.2026 – 18.12.2026') && str_contains($b[0]['body'],'3 gün'),'talep özeti eksik: '.$b[0]['body']);
ok($b[0]['bodyParts']===['Ayşe Test','Yıllık izin','16.12.2026 – 18.12.2026',['3','gün']],'çok dilli gövde parçaları yanlış: '.json_encode($b[0]['bodyParts'],JSON_UNESCAPED_UNICODE));
ok($keys($bm)===['leave:'.$id],'aynı şubenin yöneticisine düşmedi');
ok($keys($kbm)===[],'başka şubenin yöneticisi talebi gördü');
ok($keys($ayse)===[],'kişinin kendi bekleyen talebi kendisine düştü');
ok($keys($kuzey)===[] && $keys($other)===[],'başka personel veya başka klinik talebi gördü');
ok($keys($boss+['packageFeatures'=>['staffHr'=>false]])===[],'paketinde İK kapalı klinikte bildirim çıktı');
ok($keys($A('m-bm','branch','merkez','{"staffHr":"none"}'))===[],'İK izni kapalı şube yöneticisine bildirim çıktı');
ok($keys($A('m-bm','branch','merkez','{"staffHr":"read"}'))===['leave:'.$id],'salt okur şube yöneticisi bildirimi görmedi');
// Telefon bildirimi görevi üyelik numarası taşımaz: hesap karşılaştırması yine doğru olmalı
$noMem=fn(array $a)=>array_diff_key($a,['membership_id'=>1]);
ok($keys($noMem($bm))===['leave:'.$id] && $keys($noMem($ayse))===[],'üyelik numarasız (telefon görevi) sonuç farklı');
// Yarım gün
$h=$hr->act($ayse,'leave',(object)['type'=>'excuse','from'=>'2026-12-28','half'=>'am','note'=>'Banka işi'],$now);
$hb=array_values(array_filter($leaves($boss),fn($x)=>$x['key']==='leave:'.$h['id']));
ok($hb && str_contains($hb[0]['body'],'28.12.2026 (yarım gün)') && in_array('yarım gün',$hb[0]['bodyParts'],true),'yarım gün izin özeti yanlış');

// 2) Karar → yöneticide kalkar, personele sonuç
$hr->act($bm,'decide',(object)['id'=>$id,'decision'=>'approve'],$now+60);
ok(!in_array('leave:'.$id,$keys($boss,$now+120),true) && !in_array('leave:'.$id,$keys($bm,$now+120),true),'onaylanan talep yöneticide kalmaya devam etti');
$res=array_values(array_filter($leaves($ayse,$now+120),fn($x)=>$x['key']==='leave:res:'.$id.':approved'));
ok(count($res)===1 && $res[0]['tone']==='ok' && $res[0]['title']==='İzin talebiniz onaylandı' && $res[0]['auto']===false,'personele onay bildirimi gitmedi');
$hr->act($boss,'decide',(object)['id'=>$h['id'],'decision'=>'decline','note'=>'Yoğun gün'],$now+60);
$dec=array_values(array_filter($leaves($ayse,$now+120),fn($x)=>$x['key']==='leave:res:'.$h['id'].':declined'));
ok(count($dec)===1 && $dec[0]['tone']==='danger' && str_contains($dec[0]['body'],'Yoğun gün') && in_array('Yoğun gün',$dec[0]['bodyParts'],true),'ret bildirimi/nedeni personele gitmedi');
ok($keys($bm,$now+120)===[] && $keys($boss,$now+120)===[],'sonuç bildirimi yöneticilere de düştü');
// Ack kalıcı
$alerts->ack($ayse,['leave:res:'.$id.':approved'],$now+130);
ok(!in_array('leave:res:'.$id.':approved',$keys($ayse,$now+140),true) && in_array('leave:res:'.$h['id'].':declined',$keys($ayse,$now+140),true),'Okudum kalıcı olmadı veya diğerini de sildi');
// Yönetici iptali → personele bildirim; kendi iptali → bildirim yok
$hr->act($boss,'cancel',(object)['id'=>$id],$now+200);
ok(in_array('leave:res:'.$id.':cancelled',$keys($ayse,$now+260),true),'yönetici iptali personele bildirilmedi');
$own=$hr->act($ayse,'leave',(object)['type'=>'annual','from'=>'2027-01-11','to'=>'2027-01-12'],$now+300);
ok(in_array('leave:'.$own['id'],$keys($boss,$now+310),true),'ikinci talep düşmedi');
$hr->act($ayse,'cancel',(object)['id'=>$own['id']],$now+320);
ok(!in_array('leave:'.$own['id'],$keys($boss,$now+330),true) && !in_array('leave:res:'.$own['id'].':cancelled',$keys($ayse,$now+330),true),'kendi iptali bildirim üretti veya yöneticide kaldı');
// Yöneticinin personel adına girdiği (doğrudan onaylı) izin personele bildirilir
$direct=$hr->act($boss,'leave',(object)['member'=>'m-kuzey','type'=>'sick','from'=>'2026-12-15'],$now+400);
ok(($direct['status']??'')==='approved' && in_array('leave:res:'.$direct['id'].':approved',$keys($kuzey,$now+410),true),'yöneticinin girdiği izin personele bildirilmedi');
// 14 günden eski sonuçlar düşmez
$db->prepare('UPDATE clinic_staff_plan SET updated_at=FROM_UNIXTIME(?) WHERE id=?')->execute([$now-15*86400,$direct['id']]);
ok(!in_array('leave:res:'.$direct['id'].':approved',$keys($kuzey,$now+410),true),'eski sonuç bildirimi düşmedi');

// 3) Şube yöneticisinin kendi talebi → yalnız bayi yöneticisi
$bmr=$hr->act($bm,'leave',(object)['type'=>'annual','from'=>'2027-01-04','to'=>'2027-01-05'],$now+500);
ok(($bmr['status']??'')==='pending' && in_array('leave:'.$bmr['id'],$keys($boss,$now+510),true),'şube yöneticisinin talebi bayi yöneticisine düşmedi');
ok(!in_array('leave:'.$bmr['id'],$keys($bm,$now+510),true),'şube yöneticisinin kendi talebi kendisine düştü');
$hr->act($boss,'decide',(object)['id'=>$bmr['id'],'decision'=>'approve'],$now+520);
ok(in_array('leave:res:'.$bmr['id'].':approved',$keys($bm,$now+530),true),'şube yöneticisine onay bildirimi gitmedi');

// 4) Paralel: 8 personel aynı anda talep gönderir, sonra kararlar verilirken 6 okuyucu aynı anda okur
$t=$now+1000;
$staff=[]; for ($i=1;$i<=8;$i++) $staff[]=$A('m-p'.$i,'staff',$i%2?'merkez':'kuzey');
$out=par('leave',$staff,$t);
ok(count(array_filter($out,fn($x)=>$x==='K'))===8,'paralel talepler kaydedilmedi: '.implode(',',$out));
$pend=array_values(array_filter($leaves($boss,$t+10),fn($x)=>str_starts_with($x['body'],'Paralel Personel')));
ok(count($pend)===8 && count(array_unique(array_column($pend,'key')))===8,'bayi yöneticisi 8 talebi görmedi: '.count($pend));
$mz=array_filter($leaves($bm,$t+10),fn($x)=>str_starts_with($x['body'],'Paralel Personel'));
$kz=array_filter($leaves($kbm,$t+10),fn($x)=>str_starts_with($x['body'],'Paralel Personel'));
ok(count($mz)===4 && count($kz)===4,'şube ayrımı paralelde bozuldu: '.count($mz).'/'.count($kz));
$readers=[$boss,$bm,$kbm,$boss,$bm,$kbm];
$procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
foreach ($readers as $i=>$a) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'read',(string)($t+20)],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($a),'VZ_GO'=>$go]));
while (microtime(true)<(float)$go) usleep(500);
foreach ($pend as $x) $hr->act($boss,'decide',(object)['id'=>substr($x['key'],6),'decision'=>'approve','force'=>true],$t+20);
foreach ($procs as $i=>$pr) { $o=trim((string)stream_get_contents($pipes[$i][1])); $e=trim((string)stream_get_contents($pipes[$i][2])); proc_close($pr); ok($e==='' && str_starts_with($o,'N'),'paralel okuma hatası: '.$o.$e); }
ok(array_filter($leaves($boss,$t+30),fn($x)=>str_starts_with($x['body'],'Paralel Personel'))===[],'kararlardan sonra bekleyen uyarı kaldı');
for ($i=1;$i<=8;$i++) { $k=$keys($A('m-p'.$i,'staff',$i%2?'merkez':'kuzey'),$t+30); ok(count(array_filter($k,fn($x)=>str_starts_with($x,'leave:res:')&&str_ends_with($x,':approved')))===1,'paralel personel '.$i.' tek onay bildirimi almadı'); }
ok($keys($other,$t+30)===[],'başka klinik paralel talepleri gördü');

// 5) Kaynak denetimi
$root=dirname(__DIR__);
$ca=file_get_contents($root.'/src/ClinicAlerts.php');
ok((bool)preg_match("~KINDS = \[[^\]]*'leave'~",$ca) && substr_count($ca,'(new StaffHr($this->db))->alerts(')===1,'ClinicAlerts türü/kancası eksik veya mükerrer');
ok((bool)preg_match("~KINDS = \[[^\]]*'birthday'[^\]]*'staff-profile'~",$ca),'doğum günü/profil bildirimi kapatılamıyor (ack türü yok)');
ok(str_contains(file_get_contents($root.'/src/AppHub.php'),"'leave' => 'announcements'"),'telefon bildirimi kategorisi eşlenmedi (kritik sayılıp sessiz saatleri delerdi)');
ok((bool)preg_match("~'ClinicAlerts', 'StaffHr'~",file_get_contents($root.'/bin/app-push.php')),'uygulama bildirim görevi StaffHr yüklemiyor (telefon bildirimi gitmez)');
$js=file_get_contents($root.'/public/clinic-alerts.js');
ok(str_contains($js,'leave: "🌴"') && substr_count($js,'bodyText(item)')===2,'zil penceresi çok dilli gövdeyi göstermiyor');
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lang) {
  $d=json_decode((string)file_get_contents($root.'/public/ui-copy/'.$lang.'.json'),true);
  foreach (['Yeni izin talebi','İzin talebiniz onaylandı','İzin talebiniz reddedildi','İzniniz yöneticiniz tarafından iptal edildi','yarım gün','gün','İzin talebi','Yıllık izin'] as $k) ok(isset($d[$k]) && $d[$k]!=='','çeviri eksik '.$lang.': '.$k);
}
echo "İK izin bildirimleri: tamam\n";
