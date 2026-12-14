<?php
declare(strict_types=1);
// İnsan kaynakları: yetki (rol, paket anahtarı, özellik izni, salt okur), şube yöneticisi kapsamı ve bayi ayrımı, kapatılmış/
// engelli/silinmiş personelin görünmemesi, izin talebi → onay/ret, kendi iznini onaylayamama, yıllık izin bakiyesi (kıdem,
// zorla geçme yalnız yönetici), onaylanan iznin vardiyaları iptal etmesi, çakışan izin/vardiya, şablonlar, haftayı doldurma
// (resmî tatil atlanır), önceki haftayı kopyalama, İK profili, mesai giriş-çıkış, düzeltme/silme kuralları, özet hesapları,
// paralel denemeler (aynı istek tek kayıt, aynı vardiya tek kayıt, eşzamanlı girişte tek açık mesai), StaffPlan/ev ziyareti
// uyumu, personel silinince İK kayıtlarının temizlenmesi, tablo karşılaştırması, uygulama bağlantıları ve 13 dil.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,StaffHr,StaffPlan};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code,string $like=''): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code && ($like==='' || str_contains($e->getMessage(),$like)); } }
$dsn=getenv('VETNET_TEST_DSN');
$tz=new DateTimeZone('Europe/Istanbul');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',$tz))->getTimestamp(); // Pazartesi
$at=fn(string $local)=>(new DateTimeImmutable($local,$tz))->getTimestamp();
$rid=fn()=>bin2hex(random_bytes(16));

// ---- alt süreçler (paralel denemeler, ortak başlama anı)
if (in_array($argv[1]??'',['act'],true)) {
  $db=Database::connect($dsn,'root',''); $hr=new StaffHr($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $actor=json_decode((string)getenv('VZ_ACTOR'),true); $t=(int)$argv[2]; $a=json_decode((string)getenv('VZ_ARG'),true); $out='';
  try {
    $b=$a['body']; if (!empty($a['fresh'])) $b['req']=bin2hex(random_bytes(16));
    $r=$hr->act($actor,$a['action'],(object)$b,$t);
    $out=!empty($r['replayed']) ? 'R' : (!empty($r['already']) ? 'A' : 'K');
  } catch (RuntimeException $e) { $out='E'.$e->getCode(); }
  echo $out; exit(0);
}
function par(int $n,array $actor,string $action,array $body,int $t,bool $fresh=false): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  for ($i=0;$i<$n;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'act',(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,
    array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_ARG'=>json_encode(['action'=>$action,'body'=>$body,'fresh'=>$fresh]),'VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException("alt süreç hatası ($action): ".$err); }
  return $res;
}
$count=fn(array $r,string $v)=>count(array_filter($r,fn($x)=>$x===$v));

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('İK Test','05551000411','ik@example.test','Ik-test-secret-4242');
$login=new DealerLogin($db,str_repeat('h',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000411','Ik-test-secret-4242','192.0.2.41',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($cookies,$now); $p=(string)$boss['partner_id'];
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH4','Diğer Klinik','oth4@example.test',1,NOW(),NOW())")->execute();
$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif']];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);

// Sentetik personel (gerçek kişi yok)
$mk=function(string $id,string $role,string $branch,string $name,string $status='active',int $blocked=0,string $partner='') use ($db,$p) {
  $db->prepare("INSERT INTO identity_account(id,kind,identifier,blocked) VALUES (?,'phone',?,?)")->execute(['a-'.$id,'0555'.random_int(1000000,9999999),$blocked]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,'{}',?)")->execute([$id,'a-'.$id,$partner?:$p,$role,$branch,$name,$status]);
};
$mk('m-ayse','staff','merkez','Ayşe Test'); $mk('m-mehmet','staff','merkez','Mehmet Test'); $mk('m-bm','branch','merkez','Merkez Yönetici');
$mk('m-kuzey','staff','kuzey','Kuzey Personel'); $mk('m-kbm','branch','kuzey','Kuzey Yönetici');
$mk('m-pasif','staff','merkez','Kapatılmış Personel','revoked'); $mk('m-engel','staff','merkez','Engelli Personel','active',1); $mk('m-bekle','staff','merkez','Bekleyen Personel','pending');
$mk('m-yabanci','staff','merkez','Diğer Klinik Personeli','active',0,'p-other');
$A=fn(string $id,string $role,string $branch,string $modules='{}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>$id,'account_id'=>'a-'.$id,'role'=>$role,'branch_id'=>$branch,'name'=>$id,'identifier'=>'','modules'=>$modules];
$ayse=$A('m-ayse','staff','merkez'); $mehmet=$A('m-mehmet','staff','merkez'); $bm=$A('m-bm','branch','merkez'); $kuzey=$A('m-kuzey','staff','kuzey'); $kbm=$A('m-kbm','branch','kuzey');
$other=$A('m-yabanci','dealer','','{}','p-other'); $other['membership_id']='m-odealer';
$hr=new StaffHr($db);
$act=fn(array $a,string $x,array $b,int $t=0)=>$hr->act($a,$x,(object)$b,$t?:$now);
$ov=fn(array $a,array $q=[])=>$hr->overview($a,$q,$now);
$ids=fn(array $o)=>array_column($o['members'],'id');

// 1) Yetki ve görünürlük
ok(fails(fn()=>$ov(['partner_id'=>$p,'role'=>'owner','membership_id'=>'x','branch_id'=>'']),403),'hasta sahibi İK ekranını gördü');
ok(fails(fn()=>$ov($ayse+['packageFeatures'=>['staffHr'=>false]]),403),'paketinde kapalı İK açıldı');
ok(fails(fn()=>$ov($A('m-ayse','staff','merkez','{"staffHr":"none"}')),403),'özelliği kapalı personel gördü');
$ro=$A('m-ayse','staff','merkez','{"staffHr":"read"}');
ok($ov($ro)['canWrite']===false && fails(fn()=>$act($ro,'leave',['type'=>'sick','from'=>'2026-12-15']),403),'salt okur personel yazdı');
$o=$ov($boss);
ok(!array_diff(['m-ayse','m-mehmet','m-bm','m-kuzey','m-kbm'],$ids($o)),'etkin personel listede yok');
ok(!array_intersect(['m-pasif','m-engel','m-bekle','m-yabanci'],$ids($o)),'kapatılmış/engelli/bekleyen/başka klinik personeli listelendi');
ok(count($o['branches'])===2 && $o['manager']===true,'bayi yöneticisi şube listesi yanlış');
ok($ids($ov($boss,['branch'=>'kuzey']))===['m-kuzey','m-kbm'] || !array_diff($ids($ov($boss,['branch'=>'kuzey'])),['m-kuzey','m-kbm']),'şube süzgeci çalışmadı');
ok(!array_diff($ids($ov($bm)),['m-ayse','m-mehmet','m-bm']) && $ov($bm,['branch'=>'kuzey'])['branch']==='merkez','şube yöneticisi başka şubeyi gördü');
$so=$ov($ayse); ok(array_keys($so['summary'])===['m-ayse'] && $so['manager']===false,'personel başkalarının özetini gördü');
ok(fails(fn()=>$ov($other+['branch_id'=>''],[]),403)===false,'diğer klinik kendi ekranını açamadı');
ok(!array_intersect(['m-ayse','m-bm'],$ids($ov($other))),'diğer klinik bizim personeli gördü');

// 2) Şablonlar
ok(fails(fn()=>$act($ayse,'template',['name'=>'Sabah','start'=>'08:30','end'=>'17:30']),403),'personel şablon tanımladı');
$sabah=$act($boss,'template',['name'=>'Sabah','start'=>'08:30','end'=>'17:30','break'=>60,'color'=>'#0891b2'])['id'];
$gece=$act($bm,'template',['name'=>'Gece nöbeti','start'=>'22:00','end'=>'08:00','break'=>60])['id'];
ok(fails(fn()=>$act($boss,'template',['name'=>'Sabah','start'=>'09:00','end'=>'18:00']),409),'aynı adlı şablon girildi');
ok(fails(fn()=>$act($boss,'template',['name'=>'X','start'=>'09:00','end'=>'18:00']),422),'kısa şablon adı geçti');
ok(fails(fn()=>$act($boss,'template',['name'=>'Aynı','start'=>'09:00','end'=>'09:00']),422),'başlangıç=bitiş şablonu geçti');
ok(fails(fn()=>$act($boss,'template',['name'=>'Uzun mola','start'=>'09:00','end'=>'18:00','break'=>500]),422),'mola sınırı aşıldı');
$tmp=$act($boss,'template',['name'=>'Geçici','start'=>'09:00','end'=>'13:00','color'=>'#bad'])['id'];
$tl=array_column($ov($boss)['templates'],null,'id');
ok($tl[$tmp]['color']==='#7c3aed' && $tl[$sabah]['break']===60,'şablon rengi/molası yanlış (listede olmayan renk varsayılana dönmeli)');
$act($boss,'template-delete',['id'=>$tmp]);
ok(!isset(array_column($ov($boss)['templates'],null,'id')[$tmp]) && fails(fn()=>$act($boss,'template-delete',['id'=>$tmp]),404),'silinen şablon duruyor');
ok(fails(fn()=>$act($other,'template-delete',['id'=>$sabah]),404),'başka klinik şablonumuzu sildi');

// 3) Vardiya
ok(fails(fn()=>$act($ayse,'shift',['member'=>'m-ayse','day'=>'2026-12-15','template'=>$sabah]),403),'personel kendine vardiya yazdı');
ok(fails(fn()=>$act($kbm,'shift',['member'=>'m-ayse','day'=>'2026-12-15','template'=>$sabah]),404),'Kuzey yöneticisi Merkez personeline vardiya yazdı');
ok(fails(fn()=>$act($boss,'shift',['member'=>'m-pasif','day'=>'2026-12-15','template'=>$sabah]),404),'kapatılmış personele vardiya yazıldı');
ok(fails(fn()=>$act($other,'shift',['member'=>'m-ayse','day'=>'2026-12-15','start'=>'09:00','end'=>'17:00']),404),'başka klinik personelimize vardiya yazdı');
ok(fails(fn()=>$act($boss,'shift',['member'=>'m-ayse','day'=>'2026-12-15','start'=>'09:00','end'=>'09:10']),422),'30 dakikadan kısa vardiya geçti');
ok(fails(fn()=>$act($boss,'shift',['member'=>'m-ayse','day'=>'2026-09-01','start'=>'09:00','end'=>'17:00']),422),'60 günden eski vardiya geçti');
ok(fails(fn()=>$act($boss,'shift',['member'=>'m-ayse','day'=>'2026-12-15','start'=>'09:00','end'=>'10:00','break'=>90]),422),'mola vardiyadan uzun');
$sh1=$act($bm,'shift',['member'=>'m-ayse','day'=>'2026-12-14','template'=>$sabah])['id'];
// Paralel: aynı vardiyayı 6 süreç farklı istek kimliğiyle yazar → yalnız biri, diğerleri çakışma
$r=par(6,$bm,'shift',['member'=>'m-ayse','day'=>'2026-12-15','template'=>$sabah],$now,true);
ok($count($r,'K')===1 && $count($r,'E409')===5,'paralel aynı vardiya: '.implode(',',$r));
// Paralel: aynı istek kimliği 6 kez → tek kayıt, 5 tekrar
$rq=$rid(); $r=par(6,$bm,'shift',['member'=>'m-mehmet','day'=>'2026-12-16','start'=>'09:00','end'=>'17:00','req'=>$rq],$now);
ok($count($r,'K')===1 && $count($r,'R')===5,'paralel aynı istek: '.implode(',',$r));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_staff_plan WHERE member_id='m-mehmet' AND kind='shift'")->fetchColumn()===1,'aynı istek iki vardiya yazdı');
// Gece vardiyası ertesi güne taşar
$act($boss,'shift',['member'=>'m-kuzey','day'=>'2026-12-16','template'=>$gece]);
ok((string)$db->query("SELECT ends FROM clinic_staff_plan WHERE member_id='m-kuzey' AND kind='shift'")->fetchColumn()==='2026-12-17 08:00:00','gece vardiyası ertesi güne taşmadı');

// 4) İzin talebi ve onayı
ok(fails(fn()=>$act($ayse,'leave',['from'=>'2026-12-21']),422),'türsüz izin geçti');
ok(fails(fn()=>$act($ayse,'leave',['type'=>'excuse','from'=>'2026-12-21']),422,'açıklama'),'açıklamasız mazeret izni geçti');
ok(fails(fn()=>$act($ayse,'leave',['type'=>'annual','from'=>'2026-12-22','to'=>'2026-12-21']),422),'ters tarihli izin geçti');
ok(fails(fn()=>$act($ayse,'leave',['type'=>'annual','from'=>'2026-12-21','to'=>'2026-12-22','half'=>'am']),422),'çok günlü yarım izin geçti');
ok(fails(fn()=>$act($ayse,'leave',['type'=>'annual','from'=>'2026-12-27']),422),'pazar (çalışma dışı) gününe izin sayıldı');
ok(fails(fn()=>$act($ayse,'leave',['type'=>'sick','from'=>'2026-10-01']),422),'personel 30 günden eski izin girdi');
ok(fails(fn()=>$act($ayse,'leave',['type'=>'annual','from'=>'2026-12-21','member'=>'m-mehmet']),403),'personel başkası adına izin girdi');
// Paralel aynı talep: tek kayıt
$rq=$rid(); $r=par(6,$ayse,'leave',['type'=>'annual','from'=>'2026-12-21','to'=>'2026-12-26','req'=>$rq],$now);
ok($count($r,'K')===1 && $count($r,'R')===5,'paralel izin talebi: '.implode(',',$r));
$lv=(string)$db->query("SELECT plan_id FROM hr_plan_meta WHERE req='$rq'")->fetchColumn();
$row=$db->query("SELECT p.status,p.starts,p.ends,m.days FROM clinic_staff_plan p JOIN hr_plan_meta m ON m.plan_id=p.id WHERE p.id=$lv")->fetch(PDO::FETCH_ASSOC);
ok($row['status']==='pending' && (float)$row['days']===6.0 && $row['starts']==='2026-12-21 00:00:00' && $row['ends']==='2026-12-27 00:00:00','izin talebi gün sayısı/aralığı yanlış: '.json_encode($row));
ok(fails(fn()=>$act($ayse,'leave',['type'=>'sick','from'=>'2026-12-23']),409),'çakışan ikinci izin girildi');
// Bekleyen izin başkalarına görünmez, yöneticiye görünür
ok(!array_filter($ov($mehmet)['rows'],fn($x)=>$x['id']===$lv) && array_filter($ov($bm)['requests'],fn($x)=>$x['id']===$lv),'bekleyen izin görünürlüğü yanlış');
ok(fails(fn()=>$act($mehmet,'decide',['id'=>$lv,'decision'=>'approve']),403),'personel izin onayladı');
ok(fails(fn()=>$act($kbm,'decide',['id'=>$lv,'decision'=>'approve']),404),'Kuzey yöneticisi Merkez iznini onayladı');
ok(fails(fn()=>$act($other,'decide',['id'=>$lv,'decision'=>'approve']),404),'başka klinik iznimizi onayladı');
ok(fails(fn()=>$act($bm,'decide',['id'=>$lv,'decision'=>'decline','note'=>'']),422),'nedensiz ret geçti');
// Onaylanınca aralıktaki vardiya iptal edilir
$sh2=$act($bm,'shift',['member'=>'m-ayse','day'=>'2026-12-22','template'=>$sabah])['id'];
$d=$act($bm,'decide',['id'=>$lv,'decision'=>'approve']);
ok($d['status']==='approved' && $d['cancelledShifts']===1 && (string)$db->query("SELECT status FROM clinic_staff_plan WHERE id=$sh2")->fetchColumn()==='cancelled','onaylanan izin vardiyayı iptal etmedi');
ok(fails(fn()=>$act($bm,'decide',['id'=>$lv,'decision'=>'approve']),409),'sonuçlanmış talep yeniden karara bağlandı');
ok(fails(fn()=>$act($boss,'shift',['member'=>'m-ayse','day'=>'2026-12-23','start'=>'09:00','end'=>'17:00']),409),'izinli güne vardiya yazıldı');
// Eski sistemle uyum: onaylı izin ev ziyareti/randevu denetimini engeller
ok(fails(fn()=>(new StaffPlan($db))->checkVisit($p,['a-m-ayse'],'2026-12-23 10:00:00','2026-12-23 11:00:00'),409),'StaffPlan onaylı izni görmedi');
ok(fails(fn()=>$act($ayse,'cancel',['id'=>$lv]),403),'personel onaylı iznini kendi iptal etti');
// Kendi iznini onaylayamaz
$own=$act($bm,'leave',['type'=>'sick','from'=>'2026-12-17'])['id'];
ok((string)$db->query("SELECT status FROM clinic_staff_plan WHERE id=$own")->fetchColumn()==='pending','yöneticinin kendi izni beklemeye düşmedi');
ok(fails(fn()=>$act($bm,'decide',['id'=>$own,'decision'=>'approve']),403),'yönetici kendi iznini onayladı');
ok($act($boss,'decide',['id'=>$own,'decision'=>'decline','note'=>'Yoğun gün'])['status']==='declined','bayi yöneticisi şube yöneticisinin iznini reddedemedi');
// Yönetici başkası adına girerse doğrudan onaylı
$mx=$act($bm,'leave',['type'=>'excuse','from'=>'2026-12-18','member'=>'m-mehmet','note'=>'Aile ziyareti','half'=>'pm']);
ok($mx['status']==='approved' && $mx['days']===0.5,'yöneticinin girdiği yarım gün izin yanlış');
// Personel bekleyen talebini geri çeker
$pend=$act($mehmet,'leave',['type'=>'sick','from'=>'2026-12-29'])['id'];
$act($mehmet,'cancel',['id'=>$pend]);
ok((string)$db->query("SELECT status FROM clinic_staff_plan WHERE id=$pend")->fetchColumn()==='cancelled' && fails(fn()=>$act($mehmet,'cancel',['id'=>$pend]),409),'talep geri çekilemedi');

// 5) Yıllık izin bakiyesi ve İK profili
ok(fails(fn()=>$act($ayse,'profile',['member'=>'m-ayse','weekly'=>40]),403),'personel kendi İK bilgisini değiştirdi');
ok(fails(fn()=>$act($bm,'profile',['member'=>'m-bm','weekly'=>40]),403),'şube yöneticisi kendi İK bilgisini değiştirdi');
ok(fails(fn()=>$act($boss,'profile',['member'=>'m-mehmet','hire'=>'2027-05-01']),422),'ileri tarihli işe giriş geçti');
ok(fails(fn()=>$act($boss,'profile',['member'=>'m-mehmet','carry'=>'1,3']),422),'yarım gün adımı dışında devreden izin geçti');
ok(fails(fn()=>$act($boss,'profile',['member'=>'m-mehmet','workdays'=>[9]]),422),'geçersiz çalışma günü geçti');
$act($boss,'profile',['member'=>'m-mehmet','hire'=>'2026-03-01','weekly'=>45,'carry'=>'2,5','workdays'=>[1,2,3,4,5]]);
$bal=$ov($boss)['summary']['m-mehmet']['balance'];
ok($bal['entitled']===0.0 && $bal['carry']===2.5 && $bal['basis']==='seniority','kıdemsiz personelin izin hakkı yanlış: '.json_encode($bal));
ok(fails(fn()=>$act($mehmet,'leave',['type'=>'annual','from'=>'2026-12-28','to'=>'2026-12-30','force'=>true]),409,'bakiyesi yetersiz'),'personel bakiyeyi zorla aştı');
ok($act($mehmet,'leave',['type'=>'annual','from'=>'2026-12-28','to'=>'2026-12-29'])['days']===2.0,'devreden izinle talep alınmadı');
$x=$act($bm,'leave',['type'=>'annual','from'=>'2026-12-31','member'=>'m-mehmet','force'=>true]);
ok($x['status']==='approved','yönetici bakiyeyi bilerek aşamadı');
ok(StaffHr::entitlement('2020-01-10','2026-12-14')['days']===20 && StaffHr::entitlement('2010-01-10','2026-12-14')['days']===26 && StaffHr::entitlement('2024-01-10','2026-12-14')['days']===14 && StaffHr::entitlement(null,'2026-12-14')['basis']==='default','kıdem hesabı yanlış');
ok(StaffHr::workDays('2026-12-28','2027-01-03',[1,2,3,4,5,6])===5,'resmî tatil (1 Ocak) izin gününden düşülmedi');
$act($boss,'profile',['member'=>'m-ayse','hire'=>'2020-06-01','annual'=>'']);
$ab=$ov($bm)['summary']['m-ayse']['balance'];
ok($ab['entitled']===20.0 && $ab['used']===6.0 && $ab['remaining']===14.0,'kıdemli bakiye yanlış: '.json_encode($ab));

// 6) Haftayı doldurma ve kopyalama
ok(fails(fn()=>$act($boss,'shift-week',['member'=>'m-kuzey','week'=>'2026-12-28','days'=>[1,2,3,4,5]]),422),'şablonsuz hafta dolduruldu');
$w=$act($boss,'shift-week',['member'=>'m-kuzey','week'=>'2026-12-28','days'=>[1,2,3,4,5,6],'template'=>$sabah]);
ok($w['created']===5 && $w['skipped']===['2027-01-01'],'hafta doldurmada resmî tatil atlanmadı: '.json_encode($w));
$w2=$act($boss,'shift-week',['member'=>'m-kuzey','week'=>'2026-12-28','days'=>[1,2],'template'=>$sabah]);
ok($w2['created']===0 && count($w2['skipped'])===2,'dolu günler yeniden dolduruldu');
ok(fails(fn()=>$act($boss,'copy-week',['week'=>'2026-12-07']),422),'geçmiş haftaya kopyalandı');
$c=$act($bm,'copy-week',['week'=>'2026-12-21']);
// Merkez'de 14 (Ayşe), 15 (Ayşe), 16 (Mehmet) vardiyaları var; Ayşe 21-26 izinli → yalnız Mehmet kopyalanır
ok($c['created']===1 && $c['skipped']===2,'önceki hafta kopyalama yanlış: '.json_encode($c));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_staff_plan WHERE member_id='m-kuzey' AND starts>='2026-12-23' AND starts<'2026-12-24'")->fetchColumn()===0,'şube yöneticisi başka şubenin haftasını kopyaladı');

// 7) Mesai giriş-çıkış
ok(fails(fn()=>$act($boss,'clock-in',[]),403),'bayi yöneticisi personel gibi mesai başlattı');
$t1=$at('2026-12-14 08:52:00');
$r=par(6,$ayse,'clock-in',[],$t1);
ok($count($r,'K')===1 && $count($r,'A')+$count($r,'E409')===5,'paralel mesai girişi: '.implode(',',$r));
ok((int)$db->query("SELECT COUNT(*) FROM hr_clock WHERE member_id='m-ayse' AND open_member IS NOT NULL")->fetchColumn()===1,'iki açık mesai oluştu');
ok($ov($ayse)['open']!==null,'açık mesai görünmüyor');
$out=$act($ayse,'clock-out',['break'=>60],$at('2026-12-14 18:02:00'));
ok($out['minutes']===490 && fails(fn()=>$act($ayse,'clock-out',[],$at('2026-12-14 18:05:00')),409),'mesai çıkışı yanlış: '.json_encode($out));
$act($mehmet,'clock-in',[],$at('2026-12-14 09:30:00'));
ok(fails(fn()=>$act($mehmet,'clock-out',[],$at('2026-12-15 03:00:00')),422,'16 saat'),'açıklamasız 16+ saatlik mesai kapandı');
$act($mehmet,'clock-out',['note'=>'Acil hasta'],$at('2026-12-15 03:00:00'));
$cid=(string)$db->query("SELECT id FROM hr_clock WHERE member_id='m-ayse'")->fetchColumn();
ok(fails(fn()=>$act($ayse,'clock-edit',['id'=>$cid,'in'=>'2026-12-14T08:30','out'=>'2026-12-14T18:00','note'=>'Düzelt']),403),'personel mesaisini düzeltti');
ok(fails(fn()=>$act($bm,'clock-edit',['id'=>$cid,'in'=>'2026-12-14T08:30','out'=>'2026-12-14T18:00']),422),'nedensiz mesai düzeltildi');
ok(fails(fn()=>$act($bm,'clock-edit',['id'=>$cid,'in'=>'2026-12-14T08:30','out'=>'2026-12-14T23:00','note'=>'İleri']),422),'ileri saatli mesai girildi');
ok(fails(fn()=>$act($bm,'clock-edit',['id'=>$cid,'in'=>'2026-12-14T09:00','out'=>'2026-12-14T08:00','note'=>'Ters']),422),'ters mesai girildi');
ok(fails(fn()=>$act($kbm,'clock-edit',['id'=>$cid,'in'=>'2026-12-14T08:30','out'=>'2026-12-14T10:00','note'=>'Şube']),404),'başka şube yöneticisi mesai düzeltti');
$act($bm,'clock-edit',['id'=>$cid,'in'=>'2026-12-14T08:38','out'=>'2026-12-14T10:30','break'=>0,'note'=>'Kart unutuldu']);
$h=json_decode((string)$db->query("SELECT history FROM hr_clock WHERE id='$cid'")->fetchColumn(),true);
ok(count($h)===1 && $h[0]['in']===$t1,'düzeltme geçmişi tutulmadı');
ok(fails(fn()=>$act($bm,'clock-edit',['member'=>'m-ayse','in'=>'2026-12-14T09:00','out'=>'2026-12-14T10:00','note'=>'Çakışan']),409),'çakışan mesai eklendi');
ok(fails(fn()=>$act($bm,'clock-edit',['member'=>'m-ayse','in'=>'2026-12-14T10:30']),422),'çıkışsız yeni mesai eklendi');
$nid=$act($bm,'clock-edit',['member'=>'m-ayse','in'=>'2026-12-14T10:30','out'=>'2026-12-14T10:50','note'=>'Ek giriş'])['id'];
ok(fails(fn()=>$act($bm,'clock-delete',['id'=>$nid]),422),'nedensiz mesai silindi');
$act($bm,'clock-delete',['id'=>$nid,'note'=>'Yanlış kayıt']);
ok(!(int)$db->query("SELECT COUNT(*) FROM hr_clock WHERE id='$nid'")->fetchColumn(),'mesai silinmedi');
ok(fails(fn()=>$act($other,'clock-delete',['id'=>$cid,'note'=>'Yabancı']),404),'başka klinik mesaimizi sildi');
// Özet: Ayşe pazartesi 08:30-17:30 (60 dk mola = 480), Mehmet çarşamba 09-17; Ayşe 08:38'de girdi (10 dk tolerans içinde, geç değil), 112 dk çalıştı
$sum=$ov($bm)['summary'];
ok($sum['m-ayse']['planned']===960 && $sum['m-ayse']['worked']===112 && $sum['m-ayse']['late']===0,'özet planlanan/çalışılan yanlış: '.json_encode($sum['m-ayse']));
ok($sum['m-mehmet']['worked']===1050 && $sum['m-mehmet']['planned']===480,'gece süren mesai özete yanlış yazıldı: '.json_encode($sum['m-mehmet']));
$late=$hr->overview($bm,[],$at('2026-12-16 20:00:00'))['summary'];
ok($late['m-ayse']['absent']===['2026-12-15'] && $late['m-mehmet']['absent']===['2026-12-16'],'devamsızlık hesabı yanlış: '.json_encode([$late['m-ayse']['absent'],$late['m-mehmet']['absent']]));

// 8) Yönetici iptali, eski kayıt sınırı
$act($bm,'cancel',['id'=>$sh1]);
ok((string)$db->query("SELECT status FROM clinic_staff_plan WHERE id=$sh1")->fetchColumn()==='cancelled','vardiya iptal edilmedi');
ok(fails(fn()=>$act($ayse,'cancel',['id'=>$sh1]),409),'iptal edilen kayıt yeniden iptal edildi');

// 9) Personel silinince İK kayıtları temizlenir (bayi ayrımı korunur)
$db->prepare("INSERT INTO hr_profile(partner_id,member_id,updated_at) VALUES('p-other','m-ayse',1)")->execute();
$db->beginTransaction(); StaffHr::purgeMember($db,$p,'m-yok'); ok($db->inTransaction(),'İK temizliği açık işlemi bitirdi (personel silme yarıda kalır)'); $db->rollBack();
ok(!str_contains((string)preg_replace('~^.*?function purgeMember(.*?)\n    }\n.*$~s','$1',file_get_contents(dirname(__DIR__).'/src/StaffHr.php')),'ensure('),'İK temizliği işlem içinde tablo oluşturuyor');
StaffHr::purgeMember($db,$p,'m-ayse');
ok(!(int)$db->query("SELECT COUNT(*) FROM hr_clock WHERE partner_id='$p' AND member_id='m-ayse'")->fetchColumn() && !(int)$db->query("SELECT COUNT(*) FROM hr_profile WHERE partner_id='$p' AND member_id='m-ayse'")->fetchColumn(),'silinen personelin İK kayıtları kaldı');
ok((int)$db->query("SELECT COUNT(*) FROM hr_profile WHERE partner_id='p-other'")->fetchColumn()===1,'başka bayinin kaydı silindi');
$db->prepare("DELETE FROM clinic_staff_plan WHERE member_id='m-ayse'")->execute(); StaffHr::purgeMember($db,$p,'m-ayse');
ok(!(int)$db->query("SELECT COUNT(*) FROM hr_plan_meta m LEFT JOIN clinic_staff_plan p ON p.id=m.plan_id WHERE p.id IS NULL")->fetchColumn(),'sahipsiz plan ekleri kaldı');
// Denetim kaydı
ok((int)$db->query("SELECT COUNT(*) FROM clinic_audit WHERE action LIKE 'hr.%'")->fetchColumn()>=20,'İK işlemleri denetim kaydına yazılmadı');

// 10) Tablolar
foreach (['hr_profile','hr_plan_meta','hr_shift_template','hr_clock'] as $tb) {
  $cols=array_column($db->query("SHOW FULL COLUMNS FROM $tb")->fetchAll(PDO::FETCH_ASSOC),'Field');
  ok(in_array('partner_id',$cols,true),"$tb partner_id içermiyor");
  ok(str_contains((string)$db->query("SHOW CREATE TABLE $tb")->fetch(PDO::FETCH_NUM)[1],'utf8mb4_unicode_ci'),"$tb karşılaştırması farklı");
}

// 11) Uygulama bağlantıları
$root=dirname(__DIR__); $idx=file_get_contents($root.'/public/index.php'); $app=file_get_contents($root.'/public/app.js'); $js=file_get_contents($root.'/public/staff-hr.js');
ok((bool)preg_match("~'StaffHr'[,\\]]~",$idx) && str_contains($idx,'/api/hr(?:/(leave|decide|cancel|shift|shift-week|copy-week|template|template-delete|profile|clock-in|clock-out|clock-edit|clock-delete))?$'),'index.php rotası eksik');
ok((bool)preg_match('~/api/hr.{0,900}HTTP_X_VETNET_SCOPE.{0,200}staffHr->act~s',$idx),'İK yazımında oturum kapsamı denetimi yok');
ok(str_contains($app,'if(e==="insan-kaynaklari")return!!S.php&&!S.preview&&["dealer","branch","staff"].includes(S.role)&&vzF("staffHr");'),'app.js rota izni eksik');
ok(str_contains($app,'["insan-kaynaklari","calendar","İzin, vardiya ve mesai"]') && str_contains($app,'"insan-kaynaklari":"settings"'),'app.js alt sekme/grup eksik');
ok(substr_count($app,'id="hrMount"')===1 && preg_match('~import\("\./staff-hr\.js\?v=\d+"\)~',$app),'app.js bağlantısı eksik veya tekrarlı');
ok(str_contains(file_get_contents($root.'/src/IdentityApi.php'),'StaffHr::purgeMember('),'personel silmede İK temizliği yok');
ok(str_contains(file_get_contents($root.'/src/ClinicAccess.php'),"'staffHr'=>"),'paket özelliği tanımsız');
ok(!preg_match('~\.append\(el\([^;]*?\)\)\.append\(~',$js),'append() dönüşü zincirlenmiş (undefined)');
ok(!str_contains($js,'innerHTML') && !str_contains($js,'insertAdjacentHTML'),'İK ekranı HTML enjeksiyonuna açık');
ok(!preg_match('/toLocale(Date|Time)?String\(\s*\)/',$js),'yerelsiz tarih biçimi');
ok(str_contains($js,'if (s.selectedIndex < 0 && s.options.length) s.selectedIndex = 0;'),'seçim listesi boş değerle seçimsiz açılıyor ("Personel seçin." hatası)');
ok(is_file($root.'/public/staff-hr.css') && str_contains(file_get_contents($root.'/public/staff-hr.css'),'data-clinic-palette=nebula'),'Nebula tema uyumu eksik');

// 12) 13 dil: ekrandaki t("...") metinleri, gün/durum adları, izin türleri ve resmî tatiller
preg_match_all('/\bt\(\s*"((?:[^"\\\\]|\\\\.)*)"/u',$js,$mm);
preg_match_all('/"([^"]+)"/u',implode("\n",array_filter(explode("\n",$js),fn($l)=>preg_match('/^const (DAYS|DAY_LONG|STATUS)\b/',$l))),$cm);
$keys=array_unique(array_merge(array_map('stripcslashes',$mm[1]),array_filter($cm[1],fn($k)=>!in_array($k,['pending','approved','declined','cancelled'],true)),array_values(StaffHr::LEAVE_TYPES),array_values(StaffHr::HOLIDAYS),['Sabah','Akşam','Gece nöbeti','Yarım gün','İzin, vardiya ve mesai']));
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lg) {
  $d=json_decode(file_get_contents($root."/public/ui-copy/$lg.json"),true);
  $miss=array_values(array_filter($keys,fn($k)=>!isset($d[$k])));
  ok(!$miss,"$lg çevirisi eksik (".count($miss)."): ".implode(' | ',array_slice($miss,0,5)));
}
echo "staff-hr: TAMAM\n";
