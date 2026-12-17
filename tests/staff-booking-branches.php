<?php
declare(strict_types=1);
// Web sitesi randevusu: tüm şubelerin hekim/personeli seçilebilir (şube adıyla), eski seçimler bozulmaz,
// kapatılan kişi gizli kalır, başka şubedeki randevusu olan kişiye aynı saat verilmez, pasif şube personeli görünmez.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,WebBuilder,WebBooking};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Sube Test','05551000146','sube@example.test','Sube-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('b',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000146','Sube-test-secret-42','192.0.2.51',$now);
$dealer=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=$identity->actor($dealer,$now); $partner=$actor['partner_id'];
$save=function(callable $edit) use($work,$api,$dealer,$actor,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$actor['membership_id'],$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$save(function($s){ $s->branches[]=(object)['id'=>'kadikoy','name'=>'Kadıköy','status'=>'Aktif']; });
foreach ([['mem-a','Ayşe Yılmaz','staff','merkez'],['mem-m','Mehmet Kara','staff','merkez'],['mem-b','Buse Koyun','branch','kadikoy'],['mem-k','Kerem Uslu','staff','kadikoy']] as [$member,$name,$role,$branch]) {
    $db->prepare("INSERT INTO identity_account(id,kind,identifier) VALUES (?,'phone',?)")->execute(['acc-'.$member,'0555'.random_int(1000000,9999999)]);
    $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,'{}','active')")->execute([$member,'acc-'.$member,$partner,$role,$branch,$name]);
}
$dealerId=(string)$actor['membership_id'];
$web=new WebBuilder($db,['origin'=>'https://example.test']); $booking=new WebBooking($db,$web);
$roster=$web->roster($partner,'merkez');
ok(array_keys($roster)===[$dealerId,'mem-a','mem-m','mem-b','mem-k'],'Merkez listesinde önce bayi, sonra kendi ekibi, sonra diğer şube gelmeli: '.json_encode(array_keys($roster)));
ok(array_keys($web->roster($partner,'kadikoy'))===[$dealerId,'mem-b','mem-k','mem-a','mem-m'],'Kadıköy listesi kendi ekibiyle başlamalı');
ok(array_keys($web->roster($partner,'merkez',true))===[$dealerId,'mem-a','mem-m'],'Şubenin kendi ekibi (eski davranış) değişmemeli');
$where=$web->rosterBranches($partner);
ok(($where['mem-k']??'')==='Kadıköy' && !isset($where[$dealerId]),'Personelin şube adı gösterilmeli, bayi yöneticisinde şube adı olmamalı');
$tz=new DateTimeZone('Europe/Istanbul'); $date=new DateTimeImmutable('+2 days',$tz); $day=$date->format('Y-m-d'); $n=$date->format('N');
$draft=['booking'=>['enabled'=>true,'branches'=>['merkez','kadikoy'],'duration'=>30,'hours'=>['merkez'=>[$n=>[['09:00','10:00']]],'kadikoy'=>[$n=>[['09:00','10:00']]]],
    'providers'=>['merkez'=>'','kadikoy'=>''],'staff'=>['merkez'=>['mem-a','mem-m']]]];
$site=['partner_id'=>$partner];
// Eski kayıt (yalnız “staff”): şubenin işaretlenmemiş kendi ekibi (bayi) gizli kalır, diğer şubelerin personeli eklenir.
ok(array_keys($booking->staffOptions($site,$draft,'merkez'))===['mem-a','mem-m','mem-b','mem-k'],'Eski seçimde diğer şubenin personeli de görünmeli');
ok(count($booking->staffOptions($site,$draft,'kadikoy'))===5,'Seçim yapılmamış şubede herkes görünmeli');
// Yeni kayıt (“staffOff”): yalnız kapatılan kişi gizlenir.
$draft['booking']['staffOff']=['merkez'=>['mem-k']];
ok(array_keys($booking->staffOptions($site,$draft,'merkez'))===[$dealerId,'mem-a','mem-m','mem-b'],'Kapatılan kişi gizlenmeli, diğer herkes görünmeli');
unset($draft['booking']['staffOff']);
$state=$work->read($dealer,$now)['state'];
$names=fn(string $branch,string $staff='')=>array_map(static fn($s)=>$s->clinician,$booking->slots($site,$draft,$branch,$day,$state,$staff));
ok($names('merkez','mem-k')===['09:00'=>'Kerem Uslu','09:30'=>'Kerem Uslu'],'Başka şube personeli merkez randevusunda seçilebilmeli');
$state->appointments=[(object)['id'=>'k1','branch'=>'kadikoy','date'=>$day,'time'=>'09:00','endTime'=>'09:30','status'=>'Onaylandı','clinician'=>'kerem uslu']];
ok($names('merkez','mem-k')===['09:30'=>'Kerem Uslu'],'Kadıköy’deki randevusu olan kişiye merkezde aynı saat verilmemeli');
ok($names('kadikoy','mem-k')===['09:30'=>'Kerem Uslu'],'Kendi şubesinde de aynı saat dolu olmalı');
ok($names('merkez','mem-a')===['09:00'=>'Ayşe Yılmaz','09:30'=>'Ayşe Yılmaz'],'Başka kişinin diğer şubedeki randevusu kimseyi engellememeli');
ok(count($booking->slots($site,$draft,'merkez',$day,$state))===2,'Fark etmez seçeneğinde diğer şubedeki randevu ortak kapasiteyi düşürmemeli');
$state->appointments[0]->status='İptal';
ok($names('merkez','mem-k')===['09:00'=>'Kerem Uslu','09:30'=>'Kerem Uslu'],'İptal edilen randevu saati boşaltmalı');
$state->appointments[0]->status='Onaylandı';
// Tek görevli kipinde de diğer şubedeki randevu dikkate alınır.
$single=$draft; $single['booking']['providers']['merkez']='mem-k'; $single['booking']['providerHours']['merkez'][$n]=[['09:00','10:00']];
ok(array_keys($booking->slots($site,$single,'merkez',$day,$state))===['09:30'],'Tek görevli başka şubede doluysa o saat kapanmalı');
// Çoklu işlem: aynı anda 8 süreç listeyi ve saatleri okur; hepsi aynı sonucu görmeli.
$pids=[];$dir=sys_get_temp_dir().'/sbb-'.getmypid();@mkdir($dir);
for($i=0;$i<8;$i++){ $pid=pcntl_fork(); if($pid===0){ $c=Database::connect(getenv('VETNET_TEST_DSN'),'root',''); $w=new WebBuilder($c,['origin'=>'https://example.test']); $b=new WebBooking($c,$w);
    file_put_contents("$dir/$i",json_encode([array_keys($b->staffOptions($site,$draft,'merkez')),array_keys($b->slots($site,$draft,'merkez',$day,$state,'mem-k'))])); posix_kill(getmypid(),SIGKILL);} $pids[]=$pid; }
foreach($pids as $pid) pcntl_waitpid($pid,$st);
$seen=array_unique(array_map(static fn($f)=>file_get_contents($f),glob("$dir/*")));
ok(count(glob("$dir/*"))===8 && $seen===[json_encode([['mem-a','mem-m','mem-b','mem-k'],['09:30']])],'Eşzamanlı okumalar aynı sonucu vermeli: '.json_encode($seen));
array_map('unlink',glob("$dir/*")); rmdir($dir);
// Pasif şubenin personeli randevu listesinden çıkar.
$l=$login->signIn('05551000146','Sube-test-secret-42','192.0.2.51',$now); $dealer=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$save=function(callable $edit) use($work,$api,&$dealer,$actor,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$actor['membership_id'],$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$save(function($s){ foreach($s->branches as $b) if($b->id==='kadikoy') $b->status='Pasif'; });
$fresh=new WebBuilder($db,['origin'=>'https://example.test']);
ok(array_keys($fresh->roster($partner,'merkez'))===[$dealerId,'mem-a','mem-m'],'Pasif şubenin personeli listede olmamalı');
ok($fresh->rosterBranches($partner)===[],'Tek aktif şubede şube adı eklenmemeli');
// Başka bayinin personeli asla görünmez.
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('baska-bayi','BSK1','Başka Klinik','bsk@example.test',1,NOW(),NOW())")->execute();
$db->prepare("INSERT INTO identity_account(id,kind,identifier) VALUES ('acc-x','phone','05559998877')")->execute();
$db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES ('mem-x','acc-x','baska-bayi','staff','merkez','Yabancı','{}','active')")->execute();
ok(!isset((new WebBuilder($db,['origin'=>'https://example.test']))->roster($partner,'merkez')['mem-x']),'Başka bayinin personeli listede olmamalı');
$admin=file_get_contents(dirname(__DIR__).'/src/WebBuilderAdmin.php');
ok(str_contains($admin,"\$booking['staffOff'][\$branch]=array_values(array_diff(\$ids,\$booking['staff'][\$branch]));") && str_contains($admin,'WebBooking::picked('),'Oluşturucu kapatılanları ayrı kaydetmeli');
// Web Sitem (klinik içi çerçeve): yükseklik içerikten ölçülür ve kısa bölümde çerçeve küçülür; boş sayfa kalmaz.
$frame=file_get_contents(dirname(__DIR__).'/public/web-builder-admin.js'); $app=file_get_contents(dirname(__DIR__).'/public/app.js');
ok(str_contains($frame,'height: contentHeight()') && !str_contains($frame,'height: document.documentElement.scrollHeight'),'Web Sitem çerçeve yüksekliği içerikten ölçülmeli');
ok(str_contains($app,'t.getBoundingClientRect().bottom<80&&scrollTo('),'Çerçeve küçülünce görünür alana kaydırılmalı');
ok(preg_match('~web-builder-admin\.js\?v=(\d+)~',file_get_contents(dirname(__DIR__).'/src/WebBuilderAdmin.php'),$vm) && (int)$vm[1]>=40,'Web Sitem betik sürümü yenilenmeli');
echo "PASS Web randevusu: tüm şubelerin personeli, şube adı, eski seçim uyumu, şubeler arası çakışma engeli, çoklu işlem\n";
