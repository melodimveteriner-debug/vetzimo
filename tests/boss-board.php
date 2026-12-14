<?php
declare(strict_types=1);
// Patron ekranı: yetki (rol, paket anahtarı, özellik izni), şube yöneticisi kapsamı ve bayi ayrımı, tahsilat esaslı bugün/dün/
// geçen hafta/ay rakamları, ay sonu tahmini, ay hedefi (yalnız yönetici; geçmiş ay, negatif, aşırı tutar reddi; şube ayrı hedef),
// ekip (vardiya, geç kalma, izin, bekleyen talep), sıramatik, kasalar, aşı paketleri, sağlık puanı, uyarılar, önbellek (90 sn,
// yenile 15 sn) ve eşzamanlı istekler (6 süreç aynı özeti tek kez hesaplar, aynı sonucu görür; hedef yazımı tek satır), tablolar,
// uygulama bağlantıları ve 13 dil.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,BossBoard,StaffHr,WaitQueue};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code,string $like=''): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code && ($like==='' || str_contains($e->getMessage(),$like)); } }
$dsn=getenv('VETNET_TEST_DSN');
$tz=new DateTimeZone('Europe/Istanbul');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',$tz))->getTimestamp(); // Pazartesi
$at=fn(string $local)=>(new DateTimeImmutable($local,$tz))->getTimestamp();
$sig=fn(array $o)=>sha1(json_encode([$o['finance'],$o['hr'],$o['queue'],$o['score']]));

// ---- alt süreçler (eşzamanlı okuma ve hedef yazımı, ortak başlama anı)
if (in_array($argv[1]??'',['view','target'],true)) {
  $db=Database::connect($dsn,'root',''); $bb=new BossBoard($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $actor=json_decode((string)getenv('VZ_ACTOR'),true); $t=(int)$argv[2]; $out='';
  try {
    if ($argv[1]==='view') { $o=$bb->overview($actor,['branch'=>''],$t); $out=$sig($o).':'.($o['cached']?'C':'N'); }
    else { $bb->act($actor,'target',(object)['branch'=>'','month'=>'2026-12','amount'=>(string)$argv[3]],$t); $out='K'; }
  } catch (RuntimeException $e) { $out='E'.$e->getCode(); }
  echo $out; exit(0);
}
function par(int $n,string $mode,array $actor,int $t): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.9);
  for ($i=0;$i<$n;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,$mode,(string)$t,(string)(100000+$i*1000)],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,
    array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException("alt süreç hatası ($mode): ".$err); }
  return $res;
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Patron Test','05551000511','patron@example.test','Patron-test-secret-42');
$login=new DealerLogin($db,str_repeat('b',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000511','Patron-test-secret-42','192.0.2.51',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($cookies,$now); $p=(string)$boss['partner_id'];
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH5','Diğer Klinik','oth5@example.test',1,NOW(),NOW())")->execute();

// Sentetik kayıtlar (gerçek kişi yok). Tutarlar TL; özet kuruş döndürür.
$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif']];
$s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Örnek Müşteri','phone'=>'05550000301'],(object)['id'=>'c2','branch'=>'kuzey','name'=>'Örnek Borçlu','phone'=>'05550000302']];
$S=fn(string $id,string $br,string $d,string $amt,string $paid,string $m='Nakit',string $cl='c1')=>(object)['id'=>$id,'branch'=>$br,'client'=>$cl,'date'=>$d,'amount'=>$amt,'paid'=>$paid,'method'=>$m,'detail'=>'Muayene',
  'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>$amt,'vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'discount'=>'0','discountType'=>'GenelToplamTL'];
$s->sales=[
  $S('s1','merkez','2026-12-14','1000.00','1000.00'),                 // bugün merkez
  $S('s2','kuzey','2026-12-14','400.00','400.00','Kredi Kartı','c2'), // bugün kuzey
  $S('s3','merkez','2026-12-13','600.00','600.00'),                   // dün
  $S('s4','merkez','2026-12-07','300.00','300.00'),                   // geçen hafta aynı gün
  $S('s5','merkez','2026-12-02','200.00','200.00'),                   // ay içi
  $S('s6','merkez','2026-11-20','500.00','500.00'),                   // pencere içinde, ay dışında
  $S('s7','kuzey','2026-12-14','250.00','0','Nakit','c2'),            // tahsil edilmedi → ciroda yok, alacakta
];
$s->appointments=[
  (object)['id'=>'a1','branch'=>'merkez','date'=>'2026-12-14','time'=>'09:00','status'=>'Tamamlandı','client'=>'c1','service'=>'Kontrol'],
  (object)['id'=>'a2','branch'=>'merkez','date'=>'2026-12-14','time'=>'10:00','status'=>'Gelmedi','client'=>'c1','service'=>'Kontrol'],
  (object)['id'=>'a3','branch'=>'merkez','date'=>'2026-12-14','time'=>'15:00','status'=>'Planlandı','client'=>'c1','service'=>'Kontrol'],
];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);

$mk=function(string $id,string $role,string $branch,string $name,string $status='active',int $blocked=0,string $partner='') use ($db,$p) {
  $db->prepare("INSERT INTO identity_account(id,kind,identifier,blocked) VALUES (?,'phone',?,?)")->execute(['a-'.$id,'0555'.random_int(1000000,9999999),$blocked]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,'{}',?)")->execute([$id,'a-'.$id,$partner?:$p,$role,$branch,$name,$status]);
};
$mk('m-ayse','staff','merkez','Ayşe Test'); $mk('m-mehmet','staff','merkez','Mehmet Test'); $mk('m-bm','branch','merkez','Merkez Yönetici');
$mk('m-kuzey','staff','kuzey','Kuzey Personel'); $mk('m-kbm','branch','kuzey','Kuzey Yönetici'); $mk('m-pasif','staff','merkez','Kapatılmış Personel','revoked');
$mk('m-yabanci','staff','merkez','Diğer Klinik Personeli','active',0,'p-other');
$A=fn(string $id,string $role,string $branch,string $modules='{}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>$id,'account_id'=>'a-'.$id,'role'=>$role,'branch_id'=>$branch,'name'=>$id,'identifier'=>'','modules'=>$modules];
$ayse=$A('m-ayse','staff','merkez'); $mehmet=$A('m-mehmet','staff','merkez'); $rep='{"reports":"read","sales":"read","overviewSales":"read"}'; $bm=$A('m-bm','branch','merkez',$rep); $kuzey=$A('m-kuzey','staff','kuzey'); $kbm=$A('m-kbm','branch','kuzey',$rep);
$other=$A('m-odealer','dealer','','{}','p-other');
$bb=new BossBoard($db);
$ov=fn(array $a,array $q=[],int $t=0)=>$bb->overview($a,$q,$t?:$now);
$flush=fn()=>$db->exec('DELETE FROM boss_cache');

// Ekip: Ayşe 08:30 vardiyasına 09:00'da girdi (geç), Mehmet bugün onaylı izinde, Kuzey'den bekleyen izin, kapatılmış personelin planı sayılmaz.
$hr=new StaffHr($db);
$tpl=$hr->act($boss,'template',(object)['name'=>'Sabah','start'=>'08:30','end'=>'17:30','break'=>60],$now)['id'];
$hr->act($boss,'shift',(object)['member'=>'m-ayse','day'=>'2026-12-14','template'=>$tpl],$now);
$hr->act($boss,'shift',(object)['member'=>'m-kuzey','day'=>'2026-12-14','start'=>'13:00','end'=>'21:00'],$now);
$hr->act($ayse,'clock-in',(object)[],$at('2026-12-14 09:00'));
$lv=$hr->act($mehmet,'leave',(object)['type'=>'annual','from'=>'2026-12-14','to'=>'2026-12-15'],$now)['id'];
$hr->act($boss,'decide',(object)['id'=>$lv,'decision'=>'approve'],$now);
$hr->act($kuzey,'leave',(object)['type'=>'excuse','from'=>'2026-12-21','note'=>'Resmî işlem'],$now);
$db->prepare("INSERT INTO clinic_staff_plan(partner_id,account_id,member_id,branch_id,kind,status,starts,ends,created_by,changed_by) VALUES (?,?,?,?,'shift','approved','2026-12-14 08:00:00','2026-12-14 16:00:00','x','x')")
  ->execute([$p,'a-m-pasif','m-pasif','merkez']);
// Sıramatik: Merkez'de 2 bekleyen, 1 çağrılmış
$wq=new WaitQueue($db);
foreach (['Pamuk','Boncuk','Zeytin'] as $pet) $wq->act($boss,'issue',(object)['branch'=>'merkez','line'=>'A','pet'=>$pet],$at('2026-12-14 10:00'));
$wq->act($boss,'next',(object)['branch'=>'merkez','room'=>'Muayene 1'],$at('2026-12-14 10:12'));

// 1) Yetki
ok(fails(fn()=>$ov(['partner_id'=>$p,'role'=>'owner','membership_id'=>'x','branch_id'=>'']),403),'hasta sahibi patron ekranını gördü');
ok(fails(fn()=>$ov($ayse),403,'yöneticisine'),'personel patron ekranını gördü');
ok(fails(fn()=>$ov($boss+['packageFeatures'=>['bossBoard'=>false]]),403),'paketinde kapalı patron ekranı açıldı');
ok(fails(fn()=>$ov($A('m-bm','branch','merkez','{"bossBoard":"none"}')),403),'özelliği kapalı şube yöneticisi gördü');
ok(fails(fn()=>$ov($boss,['branch'=>'yok']),404),'olmayan şube açıldı');

// 2) Rakamlar (tahsilat esası, kuruş)
$o=$ov($boss); $f=$o['finance'];
ok($o['role']==='dealer' && $o['branch']==='' && count($o['branches'])===2 && $o['cached']===false,'bayi görünümü yanlış');
ok($f['today']['revenue']===140000 && $f['yesterday']['revenue']===60000 && $f['lastWeek']['revenue']===30000,'bugün/dün/geçen hafta: '.json_encode([$f['today']['revenue'],$f['yesterday']['revenue'],$f['lastWeek']['revenue']]));
ok($f['mtd']['revenue']===250000 && $f['mtd']['days']===14 && $f['mtd']['monthDays']===31,'ay toplamı yanlış: '.$f['mtd']['revenue']);
ok($f['mtd']['forecast']===(int)round(110000/13*31),'ay sonu tahmini yanlış: '.$f['mtd']['forecast']);
ok($f['week']['revenue']===200000 && $f['week']['prev']===50000,'7 gün karşılaştırması yanlış');
ok(count($f['trend'])===14 && end($f['trend'])['date']==='2026-12-14' && $f['trend'][0]['date']==='2026-12-01','14 günlük eğilim yanlış');
ok($f['window']['from']==='2026-11-15' && $f['window']['to']==='2026-12-14' && $f['kpi']['revenue']===300000,'pencere/toplam yanlış: '.json_encode($f['window']).' '.$f['kpi']['revenue']);
ok($f['today']['appointments']['total']===3 && $f['today']['appointments']['noshow']===1 && $f['today']['appointments']['done']===1,'bugünkü randevular yanlış');
ok($f['debt']['total']===25000 && $f['debt']['count']===1,'açık alacak yanlış');
$ms=array_column($f['methodsToday'],'amount','name'); ok(($ms['Nakit']??0)===100000 && ($ms['Kredi Kartı']??0)===40000,'bugünkü ödeme yöntemleri yanlış: '.json_encode($ms));
$lg=array_column($f['branchLeague'],'revenue','id'); ok(($lg['merkez']??0)===260000 && ($lg['kuzey']??0)===40000,'şube ligi yanlış: '.json_encode($lg));
ok(!str_contains(json_encode($o),'p-other') && !str_contains(json_encode($o),'Diğer Klinik'),'başka bayinin verisi göründü');

// 3) Şube kapsamı
$k=$ov($kbm); ok($k['branch']==='kuzey' && $k['branches']===[] && $k['finance']['today']['revenue']===40000 && $k['finance']['branchLeague']===[],'Kuzey yöneticisi kapsamı yanlış: '.json_encode([$k['branch'],$k['branches'],$k['finance']['today']??null,$k['finance']['branchLeague']??null]));
ok($ov($kbm,['branch'=>'merkez'])['finance']['today']['revenue']===40000,'şube yöneticisi başka şubeyi açtı');
ok($ov($boss,['branch'=>'merkez'])['finance']['today']['revenue']===100000 && $ov($boss,['branch'=>'merkez'])['branchName']==='Merkez','bayi şube süzgeci çalışmadı');
$x=$ov($other); ok(($x['finance']['today']['revenue']??0)===0 && ($x['hr']['members']??0)===1,'diğer klinik bizim rakamları/ekibi gördü');

// 4) Ekip, sıra, kasa, paketler
$h=$o['hr']; $st=array_column($h['onShift'],'status','name');
ok($h['members']===5 && ($st['Ayşe Test']??'')==='late' && isset($st['Kuzey Personel']) && !isset($st['Kapatılmış Personel']),'vardiya durumu yanlış: '.json_encode($st));
ok(count($h['onLeave'])===1 && $h['onLeave'][0]['name']==='Mehmet Test' && $h['onLeave'][0]['type']==='annual' && $h['pending']===1 && $h['late']===1 && $h['clockedIn']===1,'izin/bekleyen/içeride yanlış: '.json_encode($h));
ok(!isset(array_column($ov($bm)['hr']['onShift'],'status','name')['Kuzey Personel']),'şube yöneticisi başka şubenin ekibini gördü');
$q=array_column($o['queue']['rows'],null,'branch'); ok(($q['merkez']['waiting']??-1)===2 && $q['merkez']['active']===1 && $q['merkez']['avgWait']===12 && $q['merkez']['longest']===60,'sıramatik özeti yanlış: '.json_encode($q));
ok(is_array($o['cash']) && count($o['cash']['rows'])===2 && is_int($o['cash']['total']),'kasa özeti yok');
ok(is_array($o['packs']) && array_key_exists('deferred',$o['packs']),'aşı paketi özeti yok');
$z=$bb->overview($boss+['packageFeatures'=>['cashBoxes'=>false,'staffHr'=>false,'queue'=>false,'vaccinePacks'=>false]],['fresh'=>'1'],$now+100);
ok($z['cash']===null && $z['hr']===null && $z['queue']===null && $z['packs']===null && $z['finance']!==null,'kapalı özellik özette göründü');
$noSales=$ov($A('m-bm','branch','merkez','{"reports":"none"}'),[],$now+200); ok($noSales['finance']===null && $noSales['canTarget']===false,'rapor yetkisi olmayan ciro gördü');

// 5) Puan ve uyarılar
$keys=array_column($o['alerts'],'key');
ok(in_array('noshowToday',$keys,true) && in_array('leavePending',$keys,true) && in_array('staffLate',$keys,true) && in_array('queueLong',$keys,true),'uyarılar eksik: '.implode(',',$keys));
ok(is_int($o['score']['value']) && $o['score']['value']>=0 && $o['score']['value']<=100 && !array_diff(['collection','debtAge','attendance'],array_column($o['score']['parts'],'key')) && !in_array('growth',array_column($o['score']['parts'],'key'),true),'sağlık puanı yanlış: '.json_encode($o['score']));
$tones=array_column($o['alerts'],'tone'); $rank=['bad'=>0,'warn'=>1,'info'=>2]; $prev=-1; foreach ($tones as $tn) { ok($rank[$tn]>=$prev,'uyarılar önceliğe göre sıralı değil'); $prev=$rank[$tn]; }
$sc=BossBoard::score(['finance'=>null,'cash'=>null,'hr'=>null]); ok($sc['value']===null && $sc['parts']===[],'veri yokken puan üretildi');
$sc=BossBoard::score(['finance'=>['kpi'=>['revenue'=>100,'unpaidSales'=>0,'net'=>100,'margin'=>55],'previous'=>['revenue'=>100],'appointments'=>null,'debt'=>['total'=>0]],'cash'=>null,'hr'=>null]);
ok($sc['value']===90,'puan hesabı beklenenden farklı: '.$sc['value']);

// 6) Ay hedefi
ok(fails(fn()=>$bb->act($ayse,'target',(object)['month'=>'2026-12','amount'=>'1000'],$now),403),'personel hedef yazdı');
ok(fails(fn()=>$bb->act($boss,'target',(object)['month'=>'2026-11','amount'=>'1000'],$now),422),'geçmiş aya hedef yazıldı');
ok(fails(fn()=>$bb->act($boss,'target',(object)['month'=>'2026-13','amount'=>'1000'],$now),422),'geçersiz ay kabul edildi');
ok(fails(fn()=>$bb->act($boss,'target',(object)['month'=>'2026-12','amount'=>'-5'],$now),422),'negatif hedef kabul edildi');
ok(fails(fn()=>$bb->act($boss,'target',(object)['month'=>'2026-12','amount'=>'1e12'],$now),422),'aşırı hedef kabul edildi');
ok(fails(fn()=>$bb->act($boss,'target',(object)['month'=>'2026-12','amount'=>'abc'],$now),422),'sayı olmayan hedef kabul edildi');
ok(fails(fn()=>$bb->act($boss,'sil',(object)[],$now),404),'bilinmeyen işlem kabul edildi');
$bb->act($boss,'target',(object)['branch'=>'','month'=>'2026-12','amount'=>'5000'],$now);
$bb->act($kbm,'target',(object)['branch'=>'merkez','month'=>'2026-12','amount'=>'800'],$now); // şube yöneticisi her zaman kendi şubesine yazar
$t=$ov($boss)['target']; ok($t['amount']===500000 && $t['progress']===50.0 && $t['forecastPct']===round(262308*100/500000,1) && $t['perDay']===(int)ceil(250000/18),'hedef ilerlemesi yanlış: '.json_encode($t));
ok($ov($kbm)['target']['amount']===80000 && (int)$db->query("SELECT amount FROM boss_target WHERE partner_id='$p' AND branch_id='kuzey'")->fetchColumn()===80000,'şube hedefi ayrı tutulmuyor');
ok($ov($other)['target']['amount']===0,'başka bayi hedefimizi gördü');
$bb->act($boss,'target',(object)['branch'=>'','month'=>'2027-01','amount'=>'9000'],$now);
$bb->act($boss,'target',(object)['branch'=>'','month'=>'2027-01','amount'=>'0'],$now);
ok(!(int)$db->query("SELECT COUNT(*) FROM boss_target WHERE month='2027-01'")->fetchColumn(),'sıfır hedef silinmedi');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_audit WHERE action='boss.target'")->fetchColumn()===4,'hedef değişikliği denetim kaydına yazılmadı');

// 7) Önbellek: 90 sn içinde aynı sonuç; yeni satış önbellek süresi sonunda görünür; "Yenile" 15 sn'den eski özeti yeniler
$flush(); $a1=$ov($boss); ok($a1['cached']===false && $ov($boss,[],$now+30)['cached']===true,'önbellek kullanılmadı');
$data=$work->read($cookies,$now); $s=$data['state']; $s->sales[]=$S('s8','merkez','2026-12-14','100.00','100.00');
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);
ok($ov($boss,[],$now+30)['finance']['today']['revenue']===140000,'önbellek süresi dolmadan yeniden hesaplandı');
ok($ov($boss,['fresh'=>'1'],$now+30)['finance']['today']['revenue']===150000,'Yenile yeni satışı getirmedi');
ok($ov($boss,['fresh'=>'1'],$now+35)['cached']===true,'Yenile 15 sn sınırını aşıp yeniden hesapladı');
ok($ov($boss,[],$now+200)['cached']===false,'süresi dolan özet kullanıldı');
ok($ov($boss,['branch'=>'kuzey'],$now+200)['finance']['today']['revenue']===40000,'şube ve tüm şubeler önbelleği karıştı');

// 8) Eşzamanlı: 6 süreç boş önbellekle aynı anda açar → hepsi aynı sonucu görür, yalnız biri hesaplar
$flush(); $r=par(6,'view',$boss,$now+400);
$sigs=array_unique(array_map(fn($v)=>explode(':',$v)[0],$r)); $fresh=count(array_filter($r,fn($v)=>str_ends_with($v,':N')));
ok(count($sigs)===1 && $fresh===1 && !array_filter($r,fn($v)=>$v[0]==='E'),'eşzamanlı özet: '.implode(',',$r));
ok((int)$db->query("SELECT COUNT(*) FROM boss_cache WHERE partner_id='$p'")->fetchColumn()===1,'eşzamanlı istekler birden çok önbellek satırı yazdı');
$r=par(6,'target',$boss,$now+400);
ok(count(array_filter($r,fn($v)=>$v==='K'))===6,'eşzamanlı hedef yazımı hata verdi: '.implode(',',$r));
$amt=(int)$db->query("SELECT amount FROM boss_target WHERE partner_id='$p' AND branch_id='' AND month='2026-12'")->fetchColumn();
ok((int)$db->query("SELECT COUNT(*) FROM boss_target WHERE partner_id='$p' AND branch_id='' AND month='2026-12'")->fetchColumn()===1 && $amt>=10000000 && $amt<=10500000 && $amt%100000===0,'eşzamanlı hedef sonucu tutarsız: '.$amt);

// 9) Tablolar
foreach (['boss_cache','boss_target'] as $tb) {
  ok(in_array('partner_id',array_column($db->query("SHOW FULL COLUMNS FROM $tb")->fetchAll(PDO::FETCH_ASSOC),'Field'),true),"$tb partner_id içermiyor (bayi silmede temizlenmez)");
  ok(str_contains((string)$db->query("SHOW CREATE TABLE $tb")->fetch(PDO::FETCH_NUM)[1],'utf8mb4_unicode_ci'),"$tb karşılaştırması farklı");
}

// 10) Uygulama bağlantıları
$root=dirname(__DIR__); $idx=file_get_contents($root.'/public/index.php'); $app=file_get_contents($root.'/public/app.js'); $js=file_get_contents($root.'/public/boss-board.js'); $css=file_get_contents($root.'/public/boss-board.css');
ok((bool)preg_match("~'BossBoard'[,\\]]~",$idx) && str_contains($idx,"preg_match('~^/api/boss(?:/(target))?$~D'"),'index.php rotası eksik');
ok((bool)preg_match('~/api/boss.{0,900}HTTP_X_VETNET_SCOPE.{0,200}boss->act~s',$idx) && (bool)preg_match('~/api/boss.{0,300}packageActor~s',$idx),'patron ekranı yazımında oturum kapsamı veya paket denetimi yok');
ok(str_contains($app,'if(e==="patron-ekrani")return!!S.php&&!S.preview&&["dealer","branch"].includes(S.role)&&vzF("bossBoard");'),'app.js rota izni eksik');
ok(str_contains($app,'["patron-ekrani","spark","Patron ekranı"]') && str_contains($app,'"patron-ekrani":"reports"'),'app.js menü/grup eksik');
ok(substr_count($app,'id="bossMount"')===1 && preg_match('~import\("\./boss-board\.js\?v=\d+"\)~',$app),'app.js bağlantısı eksik veya tekrarlı');
ok(str_contains(file_get_contents($root.'/src/ClinicAccess.php'),"'bossBoard'=>"),'paket özelliği tanımsız');
ok(!preg_match('~\.append(Child)?\([^;]*?\)\)\.append~',$js),'append() dönüşü zincirlenmiş (undefined)');
ok(!str_contains($js,'innerHTML') && !str_contains($js,'insertAdjacentHTML'),'patron ekranı HTML enjeksiyonuna açık');
ok(!preg_match('/toLocale(Date|Time)?String\(\s*\)/',$js),'yerelsiz tarih biçimi');
ok(str_contains($js,'if (s.selectedIndex < 0) s.selectedIndex = 0;'),'şube listesi seçimsiz açılabilir');
ok(str_contains($css,'data-clinic-palette=nebula') && str_contains($css,':root[data-theme=dark]') && str_contains($css,'@media (max-width:640px)') && str_contains($css,'prefers-reduced-motion'),'tema/mobil uyumu eksik');

// 11) 13 dil
preg_match_all('/\bt\(\s*"((?:[^"\\\\]|\\\\.)*)"/u',$js,$mm);
$consts=implode("\n",array_filter(explode("\n",$js),fn($l)=>preg_match('/^(const (LEAVE|PART|HRST|AGING) =|  [a-zA-Z0-9]+: ")/',$l)));
preg_match_all('/:\s*"([^"]+)"|"([^"]+)"(?=[,\]])/u',$consts,$cm);
$extra=array_merge(array_filter($cm[1]),array_filter($cm[2]));
preg_match_all('/^\s+(?:[a-zA-Z0-9]+): "([^"]+)"/mu',substr($js,strpos($js,'const ALERT'),strpos($js,'const PART')-strpos($js,'const ALERT')),$am);
$keys=array_values(array_unique(array_merge(array_map('stripcslashes',$mm[1]),$extra,$am[1],['Patron ekranı','Patron ekranı yüklenemedi.','Günlük özet · ay hedefi ve tahmin · sağlık puanı · öncelikli uyarılar'])));
ok(count($keys)>120,'çeviri anahtarı toplanamadı: '.count($keys));
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lg) {
  $d=json_decode(file_get_contents($root."/public/ui-copy/$lg.json"),true);
  $miss=array_values(array_filter($keys,fn($k)=>!isset($d[$k])));
  ok(!$miss,"$lg çevirisi eksik (".count($miss)."): ".implode(' | ',array_slice($miss,0,5)));
}
echo "boss-board: TAMAM\n";
