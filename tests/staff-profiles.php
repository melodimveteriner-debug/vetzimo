<?php
declare(strict_types=1);
// Ekip profilleri: yetki (personel yalnız kendi profilini düzeltir; fotoğraf/yayın/sil/kural yalnız bayi yöneticisi), bayi ayrımı,
// doğum tarihi zorunluluğu (gün-ay-yıl), 29 Şubat, web sitesi yayını (yalnız yayınlanmış + kısa biyografi), fotoğraf erişimi,
// kural sınırları, paralel ay kapanışı (tek kez) ve paralel doğum günü SMS'i (yılda tek kez, kişinin kendisine gitmez).
use VetNet\Cpanel\{Database,Installer,StaffProfiles,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code; } }
$dsn=getenv('VETNET_TEST_DSN');
if (!getenv('VETNET_STORAGE')) putenv('VETNET_STORAGE='.sys_get_temp_dir().'/vz-staff-'.getmypid());
function jpeg(int $seed): string { $im=imagecreatetruecolor(300,300); imagefill($im,0,0,imagecolorallocate($im,$seed%255,90,160)); ob_start(); imagejpeg($im,null,80); return 'data:image/jpeg;base64,'.base64_encode((string)ob_get_clean()); }
$now=(new DateTimeImmutable('2026-12-13 10:00:00',new DateTimeZone('Europe/Istanbul')))->getTimestamp();
if (($argv[1]??'')==='close') { $db=Database::connect($dsn,'root',''); usleep(random_int(0,20000)); echo (new StaffProfiles($db))->closeDue($argv[2],(int)$argv[3])??'-'; exit(0); }
if (($argv[1]??'')==='daily') {
  $db=Database::connect($dsn,'root',''); usleep(random_int(0,20000)); $n=0;
  (new StaffProfiles($db))->daily($now,function($phone,$text,$ref) use (&$n){ $n++; file_put_contents(sys_get_temp_dir().'/vz-staff-sms-'.getenv('VZ_RUN'),"$phone|$text\n",FILE_APPEND|LOCK_EX); return ['sms']; });
  echo $n; exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Ekip Test','05551000233','ekip@example.test','Ekip-test-secret-4242');
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH1','Diğer Klinik','oth@example.test',1,NOW(),NOW())")->execute();
$acc=function(string $a,string $partner,string $role,string $name,string $phone,string $branch='merkez') use ($db){
  $db->prepare("INSERT IGNORE INTO identity_account(id,kind,identifier,password_hash,verified_at) VALUES (?,'phone',?,'x',1)")->execute([$a,$phone]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,'{}','active')")->execute(['m-'.$a.'-'.$partner,$a,$partner,$role,$br=$role==='dealer'?'':$branch,$name]);
  return ['partner_id'=>$partner,'membership_id'=>'m-'.$a.'-'.$partner,'account_id'=>$a,'role'=>$role,'branch_id'=>$br,'name'=>$name,'modules'=>'{}'];
};
$boss=$acc('a-boss',$p,'dealer','Bayi Yönetici','+905557000001');
$boss2=$acc('a-boss2',$p,'dealer','İkinci Yönetici','+905557000002');
$ayse=$acc('a-ayse',$p,'staff','Ayşe Yılmaz','+905557000003');
$can=$acc('a-can',$p,'staff','Can Demir','+905557000004','kuzey');
$other=$acc('a-oth','p-other','dealer','Başka','+905557000005');
$s=new StaffProfiles($db);
$prof=fn(array $over=[])=>(object)($over+['account'=>'a-ayse','name'=>'Ayşe Yılmaz','title'=>'Veteriner Hekim','specialty'=>'Cerrahi','birthday'=>'1990-12-14','bioShort'=>'Cerrahi alanında 8 yıl.','bio'=>'','hobbies'=>'Koşu']);

// Doğum tarihi kuralları
ok(fails(fn()=>$s->save($ayse,$prof(['birthday'=>'']),$now),422),'boş doğum tarihi kabul edildi');
ok(fails(fn()=>$s->save($ayse,$prof(['birthday'=>'1990-12']),$now),422),'eksik doğum tarihi kabul edildi');
ok(fails(fn()=>$s->save($ayse,$prof(['birthday'=>'1990-02-30']),$now),422),'geçersiz gün kabul edildi');
ok(fails(fn()=>$s->save($ayse,$prof(['birthday'=>'2027-01-01']),$now),422),'gelecek tarih kabul edildi');
ok(fails(fn()=>$s->save($ayse,$prof(['birthday'=>'2020-01-01']),$now),422),'15 yaş altı kabul edildi');
ok(fails(fn()=>$s->save($ayse,$prof(['name'=>'<script>']),$now),422),'harf dışı ad kabul edildi');
$s->save($ayse,$prof(),$now);
// Yetki
ok(fails(fn()=>$s->save($can,$prof(),$now),403),'personel başkasının profilini düzeltti');
ok(fails(fn()=>$s->act($ayse,'publish',(object)['account'=>'a-ayse'],$now),403),'personel kendini yayınladı');
ok(fails(fn()=>$s->photo($ayse,(object)['account'=>'a-ayse','image'=>jpeg(1)],$now),403),'personel fotoğraf yükledi');
ok(fails(fn()=>$s->saveRules($ayse,(object)['rules'=>[]],$now),403),'personel kural değiştirdi');
ok(fails(fn()=>$s->act($ayse,'delete',(object)['account'=>'a-ayse'],$now),403),'personel profil sildi');
// Bayi ayrımı
ok(fails(fn()=>$s->save($other,$prof(),$now),404),'başka bayi yöneticisi bu ekibe yazdı');
ok(fails(fn()=>$s->act($other,'publish',(object)['account'=>'a-ayse'],$now),404),'başka bayi yayınladı');
ok(!array_filter($s->overview($other,$now)['members'],fn($m)=>$m['account']==='a-ayse'),'başka bayi ekibi gördü');
// Görünürlük: yıl yalnız kendisine ve yöneticiye
$row=fn($ov,$a)=>array_values(array_filter($ov['members'],fn($m)=>$m['account']===$a))[0];
// Ekip sayfası yalnız bayi yöneticisine: personel yalnız kendi profilini görür, sıralama/kurallar gelmez (sağ üst menü › Profili düzenle).
$canOv=$s->overview($can,$now);
ok(count($canOv['members'])===1 && $canOv['members'][0]['account']==='a-can' && $canOv['members'][0]['self'] && $canOv['board']===null && $canOv['rules']===null && !$canOv['canManage'],'personel ekip sayfasını/başkalarını gördü');
ok(!array_filter($s->overview($ayse,$now)['members'],fn($m)=>$m['account']!=='a-ayse'),'personel ekip arkadaşının profilini gördü');
ok($row($s->overview($boss,$now),'a-ayse')['birthday']==='1990-12-14' && $row($s->overview($boss,$now),'a-ayse')['birthdayTomorrow'],'yönetici tam tarihi/yarın işaretini görmedi');
// Fotoğraf + yayın
$s->photo($boss,(object)['account'=>'a-ayse','image'=>jpeg(2)],$now);
$photo=(string)$db->query("SELECT photo FROM staff_profile WHERE account_id='a-ayse'")->fetchColumn();
ok(strlen($photo)===32 && $s->image($photo,$can)!==null,'ekip içi fotoğraf görüntülenmedi');
ok($s->image($photo,null,$p)===null && $s->publicTeam($p)===[],'yayınlanmamış profil web sitesinde göründü');
ok($s->image($photo,$other)===null,'başka bayi fotoğrafı gördü');
$s->act($boss,'publish',(object)['account'=>'a-ayse'],$now);
$team=$s->publicTeam($p);
ok(count($team)===1 && $team[0]['display_name']==='Ayşe Yılmaz' && !isset($team[0]['birth_date']) && !isset($team[0]['hobbies']),'web sitesine yanlış alanlar çıktı');
ok($s->image($photo,null,$p)!==null && $s->image($photo,null,'p-other')===null,'site fotoğraf erişimi yanlış');
$old=$photo; $s->photo($boss,(object)['account'=>'a-ayse','image'=>jpeg(3)],$now);
ok($s->image($old,$boss)===null,'eski fotoğraf silinmedi');
$s->save($boss,$prof(['account'=>'a-can','name'=>'Can Demir','birthday'=>'1992-05-01','bioShort'=>'']),$now);
ok(fails(fn()=>$s->act($boss,'publish',(object)['account'=>'a-can'],$now),422),'kısa biyografisiz yayınlandı');
$db->exec("UPDATE identity_membership SET status='revoked' WHERE account_id='a-ayse'");
ok($s->publicTeam($p)===[],'ayrılan personel sitede kaldı');
$db->exec("UPDATE identity_membership SET status='active' WHERE account_id='a-ayse'");
$s->act($boss,'unpublish',(object)['account'=>'a-ayse'],$now);
ok($s->publicTeam($p)===[],'yayından kaldırılan sitede kaldı');
// Kurallar
$ov=$s->saveRules($boss,(object)['rules'=>['profit'=>[999999,-5,'x'],'sales'=>[10,5,1],'pointValue'=>-3,'gifts'=>array_fill(0,20,['points'=>10,'gift'=>'Hediye'])]],$now);
ok($ov['rules']['pointValue']>=0 && count($ov['rules']['gifts'])<=8 && min($ov['rules']['profit'])>=0,'kural sınırları uygulanmadı');
// 29 Şubat
$d=fn($s)=>new DateTimeImmutable($s);
ok(StaffProfiles::matchesDay('02-29',$d('2027-03-01')) && !StaffProfiles::matchesDay('02-29',$d('2028-03-01')) && StaffProfiles::matchesDay('02-29',$d('2028-02-29')),'29 Şubat kuralı yanlış');
// Bildirim: yönetici yarın doğum gününü görür; kendisininkini görmez; profili eksik olana hatırlatma
ok(count(array_filter($s->alerts($boss,$now),fn($i)=>$i['kind']==='birthday'))===1,'yöneticiye doğum günü bildirimi gelmedi');
ok(!array_filter($s->alerts($ayse,$now),fn($i)=>$i['kind']==='birthday'),'personele yönetici bildirimi gitti');
ok(array_values(array_filter($s->alerts($boss2,$now),fn($i)=>$i['kind']==='profile'))[0]['href']==='#profilim','profil hatırlatması Profilim sayfasına gitmiyor');
ok((bool)array_filter($s->alerts($boss2,$now),fn($i)=>$i['kind']==='profile'),'profili eksik olana hatırlatma yok');
// Şube sıralaması: Merkez (Ayşe 2 satış) ve Kuzey (Can 1 satış); genel + şube içi, üç puan kaynağı
$login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000233','Ekip-test-secret-4242','192.0.2.60',time());
$ck=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$d=$work->read($ck,time()); $st=$d['state'];
$st->branches=[(object)['id'=>'merkez','name'=>'Merkez','city'=>'','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','city'=>'','status'=>'Aktif'],
  (object)['id'=>'kopru','name'=>'Köprü','city'=>'','status'=>'Aktif','sharedWith'=>'merkez']];
$sale=fn($id,$br,$who,$day,$amt)=>(object)['id'=>$id,'branch'=>$br,'client'=>'','date'=>$day,'amount'=>(string)$amt,'paid'=>(string)$amt,'detail'=>'Muayene','method'=>'Nakit','clinician'=>$who,
  'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>(string)$amt,'vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'stockAllocations'=>'[]'];
foreach (['2026-11-05','2026-12-05'] as $k=>$day) { $st->sales[]=$sale("sa$k",'merkez','Ayşe Yılmaz',$day,500); $st->sales[]=$sale("sb$k",'merkez','Ayşe Yılmaz',$day,400); $st->sales[]=$sale("sc$k",'kuzey','Can Demir',$day,300); }
$api->save($ck,$identity->actor($ck,time())['membership_id'],time(),(object)['revision'=>$d['revision'],'state'=>$st]);
$pts=function(string $scope) use ($s,$boss,$now) {
  $s->saveRules($boss,(object)['rules'=>['profit'=>[100,60,30],'sales'=>[100,60,30],'pointValue'=>1,'scope'=>$scope]],$now);
  $b=$s->overview($boss,$now)['board']; $o=[]; foreach ($b['live'] as $r) $o[$r['name']]=$r['points'];
  return [$o,$b];
};
[$o,$b]=$pts('all');
ok(($o['Ayşe Yılmaz']??0)===200 && ($o['Can Demir']??0)===120,'genel puan yanlış: '.json_encode($o,JSON_UNESCAPED_UNICODE));
$names=array_column($b['groups'],'name');
ok(count($b['groups'])===2 && in_array('Merkez + Köprü',$names,true) && in_array('Kuzey',$names,true),'şube grupları yanlış (ortak veri tek grup olmalı): '.json_encode($names,JSON_UNESCAPED_UNICODE));
$kuzey=array_values(array_filter($b['groups'],fn($g)=>$g['id']==='kuzey'))[0];
ok(count($kuzey['rows'])===1 && $kuzey['rows'][0]['name']==='Can Demir' && $kuzey['rows'][0]['rankProfit']===1 && $kuzey['rows'][0]['points']===0,'şube sıralaması (genel kipte puansız) yanlış');
[$o]=$pts('branch'); ok(($o['Ayşe Yılmaz']??0)===200 && ($o['Can Demir']??0)===200,'şube kipi puanı yanlış: '.json_encode($o,JSON_UNESCAPED_UNICODE));
[$o,$b]=$pts('both'); ok(($o['Ayşe Yılmaz']??0)===400 && ($o['Can Demir']??0)===320 && $b['scope']==='both','ikisi birden puanı yanlış: '.json_encode($o,JSON_UNESCAPED_UNICODE));
$staffView=$s->overview($can,$now)['board'];
ok($staffView===null,'personel sıralama/tutarları gördü');
// Katılımcı seçimi: işareti kaldırılan kişi sıralamada yok, puan almaz; geçersiz kimlikler atılır
$s->saveRules($boss,(object)['rules'=>['profit'=>[100,60,30],'sales'=>[100,60,30],'pointValue'=>1,'scope'=>'both','exclude'=>['a-can','bad id!',str_repeat('x',90)]]],$now);
$ex=$s->overview($boss,$now);
ok($ex['rules']['exclude']===['a-can'],'hariç listesi temizlenmedi: '.json_encode($ex['rules']['exclude']));
ok(!array_filter($ex['board']['live'],fn($r)=>$r['account']==='a-can') && $row($ex,'a-can')['included']===false && $row($ex,'a-ayse')['included']===true,'hariç tutulan sıralamada kaldı');
ok(!array_filter($ex['board']['groups'],fn($g)=>array_filter($g['rows'],fn($r)=>$r['account']==='a-can')),'hariç tutulan şube sıralamasında kaldı');
[$o]=$pts('both'); ok(($o['Can Demir']??0)===320,'kurallar yeniden kaydedilince katılım geri gelmedi');
// Paralel ay kapanışı: 12 süreç, tek kapanış
// (Kasım, yönetici sayfayı açınca kapandı; Aralık Ocak'ta 12 süreçle aynı anda kapatılır.)
$jan=(new DateTimeImmutable('2027-01-13 10:00:00',new DateTimeZone('Europe/Istanbul')))->getTimestamp();
$ps=[]; for($i=0;$i<12;$i++) $ps[]=popen('php '.escapeshellarg(__FILE__).' close '.escapeshellarg($p).' '.$jan.' 2>&1','r');
$out=array_map(function($h){ $o=trim((string)stream_get_contents($h)); pclose($h); return $o; },$ps);
ok(count(array_filter($out,fn($o)=>$o==='2026-12'))===1 && count(array_filter($out,fn($o)=>$o==='-'))===11,'ay kapanışı tekrarlandı: '.implode(',',$out));
ok((int)$db->query("SELECT COUNT(*) FROM staff_period_close WHERE partner_id='$p' AND period='2026-12'")->fetchColumn()===1,'kapanış işareti çoğaldı');
ok((int)$db->query("SELECT SUM(points) FROM staff_points WHERE partner_id='$p' AND period='2026-12'")->fetchColumn()===720
  && (int)$db->query("SELECT COUNT(*) FROM staff_points_branch WHERE partner_id='$p' AND period='2026-12'")->fetchColumn()===2
  && (int)$db->query("SELECT bonus FROM staff_points WHERE partner_id='$p' AND period='2026-12' AND account_id='a-ayse'")->fetchColumn()===40000,'kapanan ay puanları yanlış');
$last=$s->overview($boss,$jan)['board']['last']; $dbg=json_encode(array_map(fn($r)=>[$r["name"],$r["points"]],$last["rows"]),JSON_UNESCAPED_UNICODE); ok(count($last["rows"])===count($s->overview($boss,$jan)["members"]) && count(array_filter($last['rows'],fn($r)=>$r['points']>0))===2 && count($last['groups'])===2,'kapanan ay şube görünümü yok (satışı olmayan ekip üyeleri de 0 ile listelenmeli) '.$dbg);
// Paralel günlük görev: Ayşe'nin doğum günü için 2 yöneticiye birer SMS, toplam 2; yönetici kendi doğum gününü almaz
$s->save($boss,$prof(['account'=>'a-boss','name'=>'Bayi Yönetici','birthday'=>'1980-12-14','bioShort'=>'x']),$now);
$run=(string)getmypid(); putenv('VZ_RUN='.$run); $log=sys_get_temp_dir().'/vz-staff-sms-'.$run; @unlink($log);
$ps=[]; for($i=0;$i<10;$i++) $ps[]=popen('php '.escapeshellarg(__FILE__).' daily 2>&1','r');
$out=array_map(function($h){ $o=trim((string)stream_get_contents($h)); pclose($h); return $o; },$ps);
$lines=array_filter(explode("\n",(string)@file_get_contents($log))); @unlink($log);
sort($lines);
$want=['+905557000001|Yarın Ayşe Yılmaz doğum günü.','+905557000002|Yarın Ayşe Yılmaz doğum günü.','+905557000002|Yarın Bayi Yönetici doğum günü.'];
foreach ($lines as $i=>$l) if (str_starts_with($l,'+90555100')) unset($lines[$i]); // kurulumdaki bayi yöneticisinin kendi profili yok
$lines=array_values($lines);
ok($lines===$want,'SMS listesi yanlış: '.json_encode($lines,JSON_UNESCAPED_UNICODE));
$byPhone=[]; foreach ($lines as $l) { [$ph,$t]=explode('|',$l); $byPhone[$ph][]=$t; }
ok(!in_array('Yarın Bayi Yönetici doğum günü.',$byPhone['+905557000001']??[],true),'yöneticiye kendi doğum günü SMS\'i gitti');
ok(count($lines)===count(array_unique($lines)),'çift SMS gitti');
ok(mb_strlen('Yarın Ayşe Yılmaz doğum günü.')<70,'SMS kısa değil');
// Sil
$s->act($boss,'delete',(object)['account'=>'a-ayse'],$now);
ok(!(int)$db->query("SELECT COUNT(*) FROM staff_profile WHERE account_id='a-ayse'")->fetchColumn(),'profil silinmedi');
// İstemci: Ekip, Ödüller ve Prim yalnız bayi yöneticisine; iki sekme tek sayfa; herkes için sağ üst menü › Profili düzenle (#profilim)
$app=(string)file_get_contents(dirname(__DIR__).'/public/app.js');
ok(str_contains($app,'if(e==="ekip-profilleri")return vzTeamMgr();') && str_contains($app,'if(e==="prim-raporu")return vzTeamMgr()&&'),'ekip/prim sayfası yalnız yöneticiye kısıtlı değil');
ok(str_contains($app,'function vzTeamMgr(){return!!S.php&&!S.preview&&S.role==="dealer"}'),'yönetici koşulu değişti');
ok(str_contains($app,'k("Profili düzenle"') && str_contains($app,'location.hash="profilim"') && str_contains($app,'if(e==="profilim")return!!S.php'),'sağ üst menüde Profili düzenle yok');
ok(str_contains($app,'vzTeamHub(v("teamHubMount"),e==="prim-raporu"?"prim":"ekip")') && preg_match_all('/staff-profiles\.js\?v=(\d+)/',$app,$spv)===1 && (int)$spv[1][0]>=2 && preg_match_all('/commission-report\.js\?v=(\d+)/',$app,$crv)===1 && (int)$crv[1][0]>=3,'tek sayfa iki sekme bağlantısı bozuk');
$cr=(string)file_get_contents(dirname(__DIR__).'/public/commission-report.js');
ok(str_contains($cr,'skip.has(assigned)') && str_contains($cr,'input[data-include]'),'prim raporu katılımcı seçimi yok');
$sp=(string)file_get_contents(dirname(__DIR__).'/public/staff-profiles.js');
ok(str_contains($sp,'exclude: [...pbox.querySelectorAll') && str_contains($sp,'mode === "self"'),'ekip profilleri katılımcı seçimi / profilim yok');
echo "Ekip profilleri: TAMAM\n";
