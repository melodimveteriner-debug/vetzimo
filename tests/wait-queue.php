<?php
declare(strict_types=1);
// Sıramatik: yetki (personel/şube/bayi, paket anahtarı), şube ve bayi ayrımı, paralel numara verme (tekrar yok, sıra boşluksuz),
// paralel "sıradakini çağır" (her oda farklı hasta), paralel aktarma (tek yeni numara), aynı randevu tek bilet (paralel),
// öncelik sırası, geçersiz durum geçişleri, ayarlar (hat harfi korunur, bekleyenli hat silinmez), ekran bağlantısı (tek seferlik,
// özette görünmez, iptal, abonelik/paket kapanınca kapanır), TV verisi (sahip adı gizli, sürüm), kiosk sınırları (paralel),
// takip sayfası (yalnız bugün, önündeki kişi), tablo karşılaştırması (collation) ve index.php/app.js bağlantıları.
use VetNet\Cpanel\{Database,Installer,WaitQueue};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code,string $like=''): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code && ($like==='' || str_contains($e->getMessage(),$like)); } }
$dsn=getenv('VETNET_TEST_DSN');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',new DateTimeZone('Europe/Istanbul')))->getTimestamp();

// ---- alt süreçler (paralel denemeler)
if (in_array($argv[1]??'',['issue','next','xfer','appt','kiosk'],true)) {
  $db=Database::connect($dsn,'root',''); $wq=new WaitQueue($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100); // ortak başlama anı: gerçek yarış
  $actor=json_decode((string)getenv('VZ_ACTOR'),true); $t=(int)$argv[2]; $out=[];
  try {
    if ($argv[1]==='issue') for($i=0;$i<(int)$argv[3];$i++) $out[]=$wq->act($actor,'issue',(object)['branch'=>'merkez','line'=>'A','pet'=>'P'.getmypid().'-'.$i],$t)['ticket']['label'];
    if ($argv[1]==='next') $out[]=($wq->act($actor,'next',(object)['branch'=>'merkez','room'=>$argv[3]],$t)['called']['id'] ?? '-');
    if ($argv[1]==='xfer') $out[]=$wq->act($actor,'transfer',(object)['branch'=>'merkez','id'=>$argv[3],'line'=>'C'],$t)['ticket']['label'];
    if ($argv[1]==='appt') $out[]=$wq->act($actor,'issue',(object)['branch'=>'merkez','line'=>'A','pet'=>'Randevulu','appointment'=>'apt-1'],$t)['ticket']['label'];
    if ($argv[1]==='kiosk') { $s=$wq->screen($argv[3],'kiosk',$t); $out[]=$wq->kioskIssue($s,(object)['line'=>'B','pet'=>'K'],'198.51.100.'.$argv[4],$t)['label']; }
  } catch (RuntimeException $e) { $out[]='E'.$e->getCode(); }
  echo implode(',',$out); exit(0);
}
function par(string $mode,array $args,array $actor): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  foreach ($args as $i=>$a) {
    $cmd=array_merge([PHP_BINARY,__FILE__,$mode],array_map('strval',$a));
    $procs[$i]=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_GO'=>$go]));
  }
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException("alt süreç hatası ($mode): ".$err); }
  return $res;
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Sıra Test','05551000288','sira@example.test','Sira-test-secret-4242');
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH9','Diğer Klinik','oth9@example.test',1,NOW(),NOW())")->execute();
// Şubeler: merkez + kuzey etkin, eski pasif; diğer bayinin de "merkez" adlı şubesi var (aynı şube kimliği bayiler arasında karışmamalı).
$branches=json_encode([['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif'],['id'=>'eski','name'=>'Eski','status'=>'Pasif']],JSON_UNESCAPED_UNICODE);
$db->prepare("UPDATE clinic_workspace SET payload=JSON_SET(payload,'$.branches',JSON_EXTRACT(?,'$')) WHERE user_id=?")->execute([$branches,'partner:'.$p]);
ok((int)$db->query("SELECT branch_count FROM clinic_workspace WHERE user_id='partner:$p'")->fetchColumn()===3,'test şubeleri yazılamadı');
$db->prepare("INSERT INTO clinic_workspace(user_id,revision,payload) VALUES ('partner:p-other',1,?)")->execute([json_encode(['branches'=>[['id'=>'merkez','name'=>'Diğer Merkez','status'=>'Aktif']]])]);
$day=fn(int $d)=>date('Y-m-d',$now+$d*86400);
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute([$p,'pro','Pro','paid',$day(-10),$day(300)]);

$A=fn(string $role,string $branch='',string $modules='{}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>'m-'.$role.$branch,'account_id'=>'a-'.$role,'role'=>$role,'branch_id'=>$branch,'name'=>ucfirst($role).' Kişi','modules'=>$modules];
$boss=$A('dealer'); $staff=$A('staff','merkez'); $kuzeyStaff=$A('staff','kuzey'); $branchMgr=$A('branch','merkez');
$other=$A('dealer','','{}','p-other'); $owner=['partner_id'=>$p,'role'=>'owner','membership_id'=>'m-own','branch_id'=>'','name'=>'Sahip'];
$wq=new WaitQueue($db);
$act=fn(array $a,string $x,array $b)=>$wq->act($a,$x,(object)($b+['branch'=>'merkez']),$now);

// 1) Yetki ve ayrım
ok(fails(fn()=>$wq->board($owner,'merkez',$now),403),'hasta sahibi sırayı gördü');
ok(fails(fn()=>$wq->board($staff+['packageFeatures'=>['queue'=>false]],'merkez',$now),403),'paketinde kapalı bayi sırayı gördü');
ok(fails(fn()=>$wq->board($A('staff','merkez','{"queue":"none"}'),'merkez',$now),403),'yetkisi kapalı personel sırayı gördü');
ok(fails(fn()=>$act($A('staff','merkez','{"queue":"read"}'),'issue',['line'=>'A','pet'=>'X']),403),'salt okur personel numara verdi');
ok(fails(fn()=>$wq->board($kuzeyStaff,'merkez',$now),403),'kuzey personeli merkez sırasını gördü');
ok($wq->board($kuzeyStaff,'',$now)['branch']==='kuzey','personel kendi şubesine düşmedi');
$bd=$wq->board($boss,'',$now);
ok($bd['branch']==='merkez' && array_column($bd['branches'],'id')===['merkez','kuzey'],'bayi yöneticisi şubesiz açınca ilk etkin şube/şube listesi gelmedi');
ok($wq->board($staff,'',$now)['branches']===[],'personele şube listesi gönderildi');
ok(fails(fn()=>$wq->board($boss,'eski',$now),404),'pasif şube sırası açıldı');
ok(fails(fn()=>$wq->board($boss,'yok',$now),404),'olmayan şube açıldı');
ok(fails(fn()=>$wq->board($boss,"merkez' OR 1=1 -- ",$now),422),'şube kimliği doğrulanmadı');
$b0=$wq->board($staff,'merkez',$now);
ok($b0['canWrite'] && !$b0['canManage'] && !isset($b0['screens']),'personel yönetici alanlarını gördü');
ok($wq->board($branchMgr,'merkez',$now)['canManage'] && isset($wq->board($branchMgr,'merkez',$now)['screens']),'şube yöneticisi yönetemiyor');
ok(fails(fn()=>$act($staff,'settings',['settings'=>WaitQueue::defaults()]),403),'personel ayar değiştirdi');
ok(fails(fn()=>$act($staff,'screen',['kind'=>'tv']),403),'personel ekran bağlantısı oluşturdu');
ok(fails(fn()=>$act($staff,'sil',[]),422),'bilinmeyen işlem kabul edildi');
ok(fails(fn()=>$act($staff,'issue',['line'=>'Z','pet'=>'X']),422),'tanımsız hat kabul edildi');
ok(fails(fn()=>$act($staff,'issue',['line'=>'A']),422),'adsız/hastasız numara verildi');

// 2) Numara, sahip adı maskesi, öncelik
$r1=$act($staff,'issue',['line'=>'A','pet'=>'Boncuk','owner'=>'Ayşe Nur Yılmaz','note'=>'kusma']);
ok($r1['ticket']['label']==='A001' && strlen($r1['ticket']['track'])===22,'ilk numara A001 değil');
$t1=array_values(array_filter($r1['board']['tickets'],fn($t)=>$t['label']==='A001'))[0];
ok($t1['owner']==='Ayşe Y.','sahip adı maskelenmedi: '.$t1['owner']);
ok(!str_contains(json_encode($db->query("SELECT * FROM queue_ticket")->fetchAll()),'Yılmaz'),'sahip tam adı veritabanına yazıldı');
$r2=$act($staff,'issue',['line'=>'A','pet'=>'Pamuk']);
$r3=$act($staff,'issue',['line'=>'A','pet'=>'Acil Kedi','urgent'=>true]);
$r4=$act($staff,'issue',['line'=>'B','pet'=>'Aşı Köpek']);
ok($r4['ticket']['label']==='B001','hatlar ayrı numaralanmıyor');
$n=$act($staff,'next',['room'=>'Muayene 1','lines'=>['A']]);
ok($n['called']['label']==='A003','acil hasta öne alınmadı: '.$n['called']['label']);
$n=$act($staff,'next',['room'=>'Muayene 1','lines'=>['A']]);
ok($n['called']['label']==='A001','sıradaki en eski hasta değil');
ok($db->query("SELECT status FROM queue_ticket WHERE line='A' AND num=3")->fetchColumn()==='done','odanın önceki hastası tamamlanmadı');
ok(fails(fn()=>$act($staff,'next',['room'=>'Yok Oda']),422),'tanımsız oda kabul edildi');
// Geçersiz geçişler
$id1=$n['called']['id'];
ok(fails(fn()=>$act($staff,'call',['id'=>$id1,'room'=>'Muayene 2']),409),'çağrılmış bilet yeniden çağrıldı');
$act($staff,'serve',['id'=>$id1]);
ok(fails(fn()=>$act($staff,'noshow',['id'=>$id1]),409),'hizmetteki hasta gelmedi sayıldı');
$act($staff,'recall',['id'=>$id1]);
ok((int)$db->query("SELECT recalls FROM queue_ticket WHERE id='$id1'")->fetchColumn()===1,'tekrar çağrı sayılmadı');
$act($staff,'done',['id'=>$id1]);
ok(fails(fn()=>$act($staff,'done',['id'=>$id1]),409),'tamamlanmış bilet ikinci kez tamamlandı');
ok(fails(fn()=>$act($staff,'cancel',['id'=>'zz']),422),'bozuk bilet kimliği kabul edildi');
// Bayi ayrımı: başka bayi aynı şube kimliğiyle bu bayinin biletine dokunamaz, görmez
ok(fails(fn()=>$wq->act($other,'done',(object)['branch'=>'merkez','id'=>$id1],$now),409),'başka bayi bu bayinin biletini değiştirdi');
ok(fails(fn()=>$wq->act($other,'cancel',(object)['branch'=>'merkez','id'=>$r2['ticket']['id']],$now),409),'başka bayi bekleyen bileti iptal etti');
ok($wq->board($other,'merkez',$now)['tickets']===[],'başka bayi bu bayinin sırasını gördü');
ok(($wq->act($other,'issue',(object)['branch'=>'merkez','line'=>'A','pet'=>'Diğer'],$now)['ticket']['label'])==='A001','bayiler aynı sayaç kullanıyor');
ok(fails(fn()=>$act($kuzeyStaff,'cancel',['id'=>$r2['ticket']['id']]),403),'kuzey personeli merkez biletini iptal etti');

// 3) Paralel numara verme: 8 süreç × 15 numara → 120 farklı, boşluksuz numara
$res=par('issue',array_fill(0,8,[$now,15]),$staff);
$labels=array_merge(...array_map(fn($x)=>explode(',',$x),$res));
ok(count($labels)===120 && count(array_unique($labels))===120,'paralel numara verilirken tekrar oluştu: '.json_encode(array_count_values($labels)));
ok(!array_filter($labels,fn($l)=>$l[0]==='E'),'paralel numara verirken hata: '.implode(',',array_filter($labels,fn($l)=>$l[0]==='E')));
$nums=array_map('intval',$db->query("SELECT num FROM queue_ticket WHERE partner_id='$p' AND branch_id='merkez' AND line='A' ORDER BY num")->fetchAll(PDO::FETCH_COLUMN));
ok($nums===range(1,123),'numaralar boşluksuz değil');

// 4) Paralel "sıradakini çağır": 8 oda aynı anda → 8 farklı hasta
$rooms=['Oda 1','Oda 2','Oda 3','Oda 4','Oda 5','Oda 6','Oda 7','Oda 8'];
$act($boss,'settings',['settings'=>['lines'=>[['k'=>'A','name'=>'Muayene','minutes'=>15],['k'=>'B','name'=>'Aşı','minutes'=>8],['k'=>'C','name'=>'Kasa','minutes'=>4]],'rooms'=>$rooms]]);
$called=par('next',array_map(fn($r)=>[$now,$r],$rooms),$staff);
ok(count(array_unique($called))===8 && !in_array('-',$called,true) && !array_filter($called,fn($c)=>$c[0]==='E'),'paralel çağrıda aynı hasta iki odaya gitti: '.json_encode($called));
ok((int)$db->query("SELECT COUNT(DISTINCT room) FROM queue_ticket WHERE partner_id='$p' AND status='called'")->fetchColumn()===8,'oda eşleşmesi bozuk');

// 5) Paralel aktarma: aynı bilet 6 süreç → tek yeni numara; takip bağlantısı yeni bilete geçer
$victim=$called[0];
$oldTrack=(string)$db->query("SELECT track FROM queue_ticket WHERE id='$victim'")->fetchColumn();
$xs=par('xfer',array_fill(0,6,[$now,$victim]),$staff);
ok(count(array_filter($xs,fn($x)=>$x[0]==='C'))===1 && count(array_filter($xs,fn($x)=>$x==='E409'))===5,'paralel aktarma birden çok numara üretti: '.json_encode($xs));
ok((int)$db->query("SELECT COUNT(*) FROM queue_ticket WHERE partner_id='$p' AND line='C'")->fetchColumn()===1,'C hattında birden çok bilet');
$tr=$wq->track($oldTrack,$now);
ok($tr && $tr['label']==='C001' && $tr['status']==='waiting','takip bağlantısı aktarılan bilete geçmedi');
ok(fails(fn()=>$act($staff,'transfer',['id'=>$victim,'line'=>'C']),409),'aktarılmış bilet tekrar aktarıldı');

// 6) Aynı randevu tek bilet (paralel 6 süreç)
$ap=par('appt',array_fill(0,6,[$now]),$staff);
ok(count(array_filter($ap,fn($x)=>$x[0]==='A'))===1 && count(array_filter($ap,fn($x)=>$x==='E409'))===5,'aynı randevu birden çok kez sıraya alındı: '.json_encode($ap));
ok((int)$db->query("SELECT priority FROM queue_ticket WHERE appointment_id='apt-1'")->fetchColumn()===1,'randevulu hasta öncelikli değil');

// 7) Ayarlar: hat harfi korunur, bekleyenli hat silinmez, sınırlar
$s=WaitQueue::cleanSettings(['lines'=>[['k'=>'B','name'=>'Aşı','minutes'=>8],['name'=>'Yeni','minutes'=>500],['k'=>'C','name'=>'Kasa']],'rooms'=>['Oda 1','Oda 1',' ','Oda 2'],'lang'=>'xx','ticker'=>str_repeat('a',500)]);
ok(array_column($s['lines'],'k')===['B','A','C'],'hat harfleri kaydı: '.json_encode(array_column($s['lines'],'k')));
ok($s['lines'][1]['minutes']===120 && $s['rooms']===['Oda 1','Oda 2'] && $s['lang']==='tr' && mb_strlen($s['ticker'])===160,'ayar sınırları uygulanmadı');
ok(fails(fn()=>WaitQueue::cleanSettings(['lines'=>[],'rooms'=>['x']]),422) && fails(fn()=>WaitQueue::cleanSettings(['rooms'=>[]]),422),'boş hat/oda kabul edildi');
ok(fails(fn()=>$act($boss,'settings',['settings'=>['lines'=>[['k'=>'B','name'=>'Aşı']],'rooms'=>$rooms]]),409,'Bekleyen'),'bekleyen hastası olan hat silindi');
ok(WaitQueue::maskName('  ayşe   nur  yılmaz ')==='ayşe Y.' && WaitQueue::maskName('Tek')==='Tek' && WaitQueue::maskName('')==='','ad maskesi yanlış');

// 8) Ekran bağlantıları
$sc=$act($branchMgr,'screen',['kind'=>'tv','name'=>'Salon TV'])['screen'];
ok(preg_match('~\A/sira/ekran/[A-Za-z0-9_-]{32}\z~',$sc['path'])===1,'TV bağlantısı biçimi yanlış');
$tvTok=substr($sc['path'],12);
$ks=$act($boss,'screen',['kind'=>'kiosk'])['screen']; $kTok=substr($ks["path"],12); ok(strlen($kTok)===32 && $wq->screen($kTok,"kiosk",$now)!==null,"kiosk bağlantısı açılmadı");
ok(!str_contains(json_encode($wq->board($boss,'merkez',$now)),$tvTok),'ekran anahtarı özette yeniden gösterildi');
ok(!str_contains(serialize($db->query('SELECT * FROM queue_screen')->fetchAll()),$tvTok),'ekran anahtarı düz metin saklandı');
$scr=$wq->screen($tvTok,'tv',$now);
ok($scr && $wq->screen($tvTok,'kiosk',$now)===null && $wq->screen($kTok,'tv',$now)===null,'ekran türü ayrılmıyor');
ok($wq->screen(str_repeat('A',32),'tv',$now)===null && $wq->screen('kısa','tv',$now)===null,'sahte ekran anahtarı kabul edildi');
$d1=$wq->display($scr,0,$now);
ok($d1['clinic']==='Sıra Test · Merkez' && count($d1['calls'])>=7 && isset($d1['lines'][0]['next']),'TV verisi eksik');
ok(!str_contains(json_encode($d1,JSON_UNESCAPED_UNICODE),'Ayşe'),'TV ekranında sahip adı göründü (varsayılan kapalı)');
ok(($wq->display($scr,$d1['rev'],$now)['same'] ?? false)===true,'değişmeyen sürümde tüm veri yeniden gönderildi');
$act($staff,'issue',['line'=>'B','pet'=>'Yeni']);
ok(!isset($wq->display($scr,$d1['rev'],$now)['same']),'yeni numara TV sürümünü değiştirmedi');
ok($wq->board($boss,'kuzey',$now)['screens']===[],'merkez ekranları kuzeyde göründü');
for($i=0;$i<8;$i++) $act($boss,'screen',['kind'=>'tv','name'=>"TV $i"]);
ok(fails(fn()=>$act($boss,'screen',['kind'=>'tv']),409),'10 ekran sınırı aşıldı');
ok(fails(fn()=>$wq->act($other,'screen-revoke',(object)['branch'=>'merkez','id'=>$wq->board($boss,'merkez',$now)['screens'][0]['id']],$now),404),'başka bayi ekranı kaldırdı');
// Paket anahtarı kapanınca / abonelik bitince ekranlar kapanır
$db->prepare('INSERT IGNORE INTO clinic_package_settings(plan_id,settings) VALUES (?,?)')->execute(['sira-kapali',json_encode(['capabilities'=>['queue'=>false]])]);
$db->exec("UPDATE clinic_subscription SET plan_id='sira-kapali' WHERE partner_id='$p'");
ok($wq->screen($tvTok,'tv',$now)===null && $wq->track($oldTrack,$now)===null,'paketinde kapalı bayinin ekranı açık kaldı');
$db->exec("UPDATE clinic_subscription SET plan_id='pro', ends_on='".$day(-1)."' WHERE partner_id='$p'");
ok($wq->screen($tvTok,'tv',$now)===null,'aboneliği biten bayinin ekranı açık kaldı');
$db->exec("UPDATE clinic_subscription SET ends_on='".$day(300)."' WHERE partner_id='$p'");
ok($wq->screen($tvTok,'tv',$now)!==null,'abonelik dönünce ekran açılmadı');
// Abonelik kaydı hiç olmayan (kurulum/eski) etkin bayi: uygulamadaki gibi açık; bayi pasifleşince kapanır. Tek şubede yalnız klinik adı görünür.
$oTok=substr($wq->act($other,'screen',(object)['branch'=>'merkez','kind'=>'tv'],$now)['screen']['path'],12);
$oScr=$wq->screen($oTok,'tv',$now);
ok($oScr!==null && $wq->display($oScr,0,$now)['clinic']==='Diğer Klinik','aboneliksiz etkin bayinin ekranı açılmadı veya ad yanlış');
$db->exec("UPDATE partner_account SET active=0 WHERE id='p-other'");
ok($wq->screen($oTok,'tv',$now)===null,'pasif bayinin ekranı açık kaldı');
$db->exec("UPDATE partner_account SET active=1 WHERE id='p-other'");

// 9) Kiosk: paralel 6 dokunuş aynı cihazdan → 1 numara; farklı cihaz → ayrı; kapalıyken numara yok; sahip adı/not alınmaz
$ksc=par('kiosk',array_fill(0,6,[$now,$kTok,7]),$staff);
ok(count(array_filter($ksc,fn($x)=>$x[0]==='B'))===1 && count(array_filter($ksc,fn($x)=>$x==='E429'))===5,'kiosk aynı cihazdan çoklu numara verdi: '.json_encode($ksc));
$kscr=$wq->screen($kTok,'kiosk',$now);
$k2=$wq->kioskIssue($kscr,(object)['line'=>'B','pet'=>'<b>Minnoş</b>','owner'=>'Gizli Ad','note'=>'x'],'198.51.100.8',$now);
ok(preg_match('/\AB\d{3}\z/',$k2['label'])===1 && $k2['ahead']>=1,'kiosk numarası/önündeki kişi yanlış');
ok((string)$db->query("SELECT owner FROM queue_ticket WHERE track='{$k2['track']}'")->fetchColumn()==='','kiosktan sahip adı yazıldı');
ok($wq->kioskInfo($kscr,$now)['open']===true && count($wq->kioskInfo($kscr,$now)['lines'])===3,'kiosk bilgisi yanlış');
ok(fails(fn()=>$wq->kioskIssue($kscr,(object)['line'=>'Q'],'198.51.100.9',$now),422),'kioskta tanımsız hat kabul edildi');
$cur=$wq->board($boss,'merkez',$now)['settings']; $cur['kiosk']=false;
$act($boss,'settings',['settings'=>$cur]);
ok(fails(fn()=>$wq->kioskIssue($kscr,(object)['line'=>'B'],'198.51.100.10',$now),403),'kapalı kiosktan numara alındı');

// 10) Takip: yalnız bugün; sırası ilerleyince önündeki kişi azalır
$tk=$wq->track($k2['track'],$now);
ok($tk && $tk['status']==='waiting' && $tk['est']>0 && $tk['clinic']==='Sıra Test · Merkez','takip bilgisi eksik');
ok(!isset($tk['pet']) && !isset($tk['owner']) && !isset($tk['note']),'takip sayfası hasta/sahip bilgisi sızdırdı');
$before=$tk['ahead'];
$act($staff,'next',['room'=>'Oda 1','lines'=>['B']]);
ok($wq->track($k2['track'],$now)['ahead']===$before-1,'önündeki kişi sayısı azalmadı');
ok($wq->track($k2['track'],$now+86400)===null,'dünkü takip bağlantısı açık kaldı');
ok($wq->track('../../etc/passwd',$now)===null,'bozuk takip anahtarı kabul edildi');

// 11) Temizlik ve tablolar
$db->exec("UPDATE queue_ticket SET day='2026-01-01' WHERE partner_id='p-other'");
$wq->cleanup($now);
ok((int)$db->query("SELECT COUNT(*) FROM queue_ticket WHERE partner_id='p-other'")->fetchColumn()===0,'120 günden eski biletler silinmedi');
ok((int)$db->query("SELECT COUNT(*) FROM queue_ticket WHERE partner_id='$p'")->fetchColumn()>100,'temizlik bugünün biletlerini sildi');
$coll=$db->query("SELECT DISTINCT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'queue\\_%'")->fetchAll(PDO::FETCH_COLUMN);
ok($coll===['utf8mb4_unicode_ci'],'sıra tabloları farklı karşılaştırma kullanıyor: '.implode(',',$coll));
$db->query("SELECT COUNT(*) FROM queue_ticket t JOIN queue_screen s ON s.partner_id=t.partner_id AND s.branch_id=t.branch_id")->fetchColumn();

// 12) Sayfa kabuğu ve bağlantılar
$html=WaitQueue::page('tv',$tvTok,'en',WaitQueue::PAGE_STRINGS);
ok(str_contains($html,'lang="en"') && str_contains($html,'Now calling') && !str_contains($html,'<script>') && str_contains($html,'/queue-screen.js'),'TV sayfası çevrilmedi veya satır içi betik içeriyor');
ok(str_contains(WaitQueue::page('track','x','fa',WaitQueue::PAGE_STRINGS),'dir="rtl"'),'Farsça sayfa sağdan sola değil');
ok(!str_contains(WaitQueue::page('kiosk','</script><script>alert(1)</script>','tr',[]),'<script>alert'),'sayfa kabuğunda kaçış yok');
$idx=(string)file_get_contents(dirname(__DIR__).'/public/index.php');
ok(str_contains($idx,"'WaitQueue'") && str_contains($idx,'/api/queue(?:/') && str_contains($idx,'~\A/sira/(ekran|kiosk|takip)/') && str_contains($idx,'HTTP_X_VETNET_SCOPE'),'index.php sıramatik bağlantısı eksik');
$app=(string)file_get_contents(dirname(__DIR__).'/public/app.js');
ok(substr_count($app,'["siramatik","list","Sıramatik"]')===1 && str_contains($app,'import("./wait-queue.js?v=1")') && str_contains($app,'if(e==="siramatik")return'),'app.js sıramatik bağlantısı eksik');
ok(isset(VetNet\Cpanel\ClinicAccess::FEATURES['queue']),'queue paket özelliği yok');
$en=json_decode((string)file_get_contents(dirname(__DIR__).'/public/ui-copy/en.json'),true);
foreach (WaitQueue::PAGE_STRINGS as $k) ok(isset($en[$k]),'çevirisi olmayan sayfa metni: '.$k);
echo "wait-queue OK\n";
