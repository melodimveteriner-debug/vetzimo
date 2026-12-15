<?php
declare(strict_types=1);
// Kasalar ve gün sonu: yetki (rol, paket anahtarı, özellik ve Kasa-Muhasebe izni, salt okur), şube ve bayi ayrımı,
// önerilen kasalar (paralel tek kurulum), yöntem çakışması, kayıtlardan bakiye (satış tahsilatı, ek tahsilat, borç silme hariç,
// gelir/gider, ortak kayıtlı şubenin atBranch ayrımı), aktarım (paralel: nakit eksiye düşmez, aynı istek tek kayıt),
// düzeltme, ters kayıt (paralel tek), gün sonu sayımı (banknot dökümü, fark açıklaması, paralel tek sayım, sayımdan sonra
// girilen kayıt), yeniden açma, geçmiş gün sınırı, bakiyeli kasayı kapatma, tablo karşılaştırması ve uygulama bağlantıları.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,CashBoxes};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code,string $like=''): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code && ($like==='' || str_contains($e->getMessage(),$like)); } }
$dsn=getenv('VETNET_TEST_DSN');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',new DateTimeZone('Europe/Istanbul')))->getTimestamp();
$rid=fn()=>bin2hex(random_bytes(16));

// ---- alt süreçler (paralel denemeler, ortak başlama anı)
if (in_array($argv[1]??'',['defaults','transfer','transfernew','reverse','count','adjustnew'],true)) {
  $db=Database::connect($dsn,'root',''); $cb=new CashBoxes($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $actor=json_decode((string)getenv('VZ_ACTOR'),true); $t=(int)$argv[2]; $a=json_decode((string)getenv('VZ_ARG'),true); $out='';
  try {
    if ($argv[1]==='defaults') $out=(string)$cb->act($actor,'defaults',(object)$a,$t)['created'];
    if ($argv[1]==='transfer') $out=(string)(($cb->act($actor,'transfer',(object)$a,$t)['replayed'] ?? false) ? 'R' : 'T');
    if ($argv[1]==='transfernew') { $cb->act($actor,'transfer',(object)($a+['req'=>bin2hex(random_bytes(16))]),$t); $out='T'; }
    if ($argv[1]==='adjustnew') { $cb->act($actor,'adjust',(object)($a+['req'=>bin2hex(random_bytes(16))]),$t); $out='A'; }
    if ($argv[1]==='reverse') { $cb->act($actor,'reverse',(object)($a+['req'=>bin2hex(random_bytes(16))]),$t); $out='V'; }
    if ($argv[1]==='count') { $cb->act($actor,'count',(object)$a,$t); $out='C'; }
  } catch (RuntimeException $e) { $out='E'.$e->getCode(); }
  echo $out; exit(0);
}
function par(string $mode,int $n,array $actor,array $arg,int $t): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  for ($i=0;$i<$n;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,$mode,(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_ARG'=>json_encode($arg),'VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException("alt süreç hatası ($mode): ".$err); }
  return $res;
}
$count=fn(array $r,string $v)=>count(array_filter($r,fn($x)=>$x===$v));

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Kasa Test','05551000311','kasa@example.test','Kasa-test-secret-4242');
$login=new DealerLogin($db,str_repeat('k',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000311','Kasa-test-secret-4242','192.0.2.31',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($cookies,$now); $p=(string)$boss['partner_id'];
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTK8','Diğer Klinik','otk8@example.test',1,NOW(),NOW())")->execute();
$db->prepare("INSERT INTO clinic_workspace(user_id,revision,payload) VALUES ('partner:p-other',1,?)")->execute([json_encode(['branches'=>[['id'=>'merkez','name'=>'Diğer Merkez','status'=>'Aktif']]])]);

// Sentetik kayıtlar (gerçek kişi yok). "ortak" şubesi Merkez'in kayıtlarını paylaşır; oradaki işlem atBranch ile ayrılır.
$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif'],(object)['id'=>'ortak','name'=>'Ortak','status'=>'Aktif','sharedWith'=>'merkez'],(object)['id'=>'eski','name'=>'Eski','status'=>'Pasif']];
$s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Örnek Sahip','phone'=>'05550000311'],(object)['id'=>'c2','branch'=>'kuzey','name'=>'Kuzey Sahip','phone'=>'05550000312']];
$day='2026-12-14'; $before='2026-12-14T07:00:00.000Z';
$S=fn(string $id,string $br,string $amt,string $paid,string $m,string $cl='c1',string $at='',?string $c=null)=>(object)array_filter(['id'=>$id,'branch'=>$br,'atBranch'=>$at,'client'=>$cl,'date'=>$day,'amount'=>$amt,'paid'=>$paid,'method'=>$m,'detail'=>'Muayene',
  'items'=>json_encode([['product'=>'','name'=>'Muayene','quantity'=>'1','price'=>$amt,'vat'=>'0','taxMode'=>'KDV Dahil','discount'=>'0','stock'=>'Hayır']]),'discount'=>'0','discountType'=>'Tutar','createdAt'=>$c??$before],fn($v)=>$v!=='');
$s->sales=[$S('s1','merkez','800.00','500.00','Nakit'),$S('s2','merkez','300.00','300.00','Kart'),$S('s3','merkez','1000.00','0','Nakit'),
  $S('s4','merkez','700.00','700.00','Nakit','c1','ortak'),$S('s5','kuzey','400.00','400.00','Nakit','c2'),
  $S('s6','merkez','900.00','900.00','Nakit')];
$s->sales[5]->date='2026-12-10'; // eski gün: kasa açılışından önce, sayılmaz
// Ortak şubede atBranch yazılmamış ama sunucunun "site" işaretiyle girilmiş satış (personel/şube yöneticisi oturumu): yalnız o şubenin kasası
$s8=$S('s8site','merkez','250.00','250.00','Nakit'); $s8->site='ortak'; $s->sales[]=$s8;
$s->collections=[(object)['id'=>'k1','branch'=>'merkez','sale'=>'s3','client'=>'c1','date'=>$day,'amount'=>'200.00','method'=>'Havale','createdAt'=>$before],
  (object)['id'=>'k2','branch'=>'merkez','sale'=>'s3','client'=>'c1','date'=>$day,'amount'=>'300.00','method'=>'Borç silme','createdAt'=>$before]];
$s->expenses=[(object)['id'=>'e1','branch'=>'merkez','date'=>$day,'type'=>'Gider','detail'=>'Temizlik malzemesi','amount'=>'100.00','method'=>'Nakit','createdAt'=>$before],
  (object)['id'=>'e2','branch'=>'merkez','date'=>$day,'type'=>'Gelir','detail'=>'Kira geliri','amount'=>'50.00','method'=>'Nakit','createdAt'=>$before]];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);
$saved=(int)$db->query("SELECT COUNT(*) FROM clinic_record WHERE collection IN ('sales','collections','expenses')")->fetchColumn();
ok($saved>=10,'sentetik kayıtlar yazılamadı: '.$saved);

$A=fn(string $role,string $branch='',string $modules='{"expenses":"write"}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>'m-'.$role.$branch,'account_id'=>'a-'.$role,'role'=>$role,'branch_id'=>$branch,'name'=>ucfirst($role).' '.$branch,'identifier'=>'','modules'=>$modules];
$mgr=$A('branch','merkez'); $staff=$A('staff','merkez'); $kuzey=$A('staff','kuzey'); $other=$A('dealer','','{"expenses":"write"}','p-other'); $kmgr=$A('branch','kuzey');
$cb=new CashBoxes($db);
$act=fn(array $a,string $x,array $b,int $t=0)=>$cb->act($a,$x,(object)($b+['branch'=>'merkez']),$t?:$now);
$ov=fn(array $a,string $b='merkez',string $d='')=>$cb->overview($a,['branch'=>$b,'day'=>$d],$now);

// 1) Yetki
ok(fails(fn()=>$ov(['partner_id'=>$p,'role'=>'owner','membership_id'=>'x','branch_id'=>'']),403),'hasta sahibi kasaları gördü');
ok(fails(fn()=>$ov($staff+['packageFeatures'=>['cashBoxes'=>false]]),403),'paketinde kapalı bayi gördü');
ok(fails(fn()=>$ov($A('staff','merkez','{"expenses":"write","cashBoxes":"none"}')),403),'özelliği kapalı personel gördü');
ok(fails(fn()=>$ov($A('staff','merkez','{"expenses":"none"}')),403,'Kasa ve Muhasebe'),'Kasa-Muhasebe izni olmayan personel gördü');
ok(fails(fn()=>$ov($kuzey,'merkez'),403),'Kuzey personeli Merkez kasasını gördü');
ok(fails(fn()=>$act($staff,'defaults',[]),403),'personel kasa kurdu');
ok(fails(fn()=>$act($staff,'box',['name'=>'Gizli','kind'=>'cash']),403),'personel kasa tanımladı');
ok(fails(fn()=>$ov($boss,'eski'),404),'pasif şube açıldı');

// 2) Önerilen kasalar: 6 paralel istek → yalnız bir kurulum (3 kasa)
$r=par('defaults',6,$mgr,['branch'=>'merkez'],$now);
ok($count($r,'3')===1 && $count($r,'0')===5,'paralel önerilen kasa kurulumu tek değil: '.implode(',',$r));
ok((int)$db->query("SELECT COUNT(*) FROM cash_box WHERE branch_id='merkez'")->fetchColumn()===3,'Merkez kasa sayısı 3 değil');
$o=$ov($mgr); $box=[]; foreach ($o['boxes'] as $b) $box[$b['kind']]=$b;
ok(isset($box['cash'],$box['pos'],$box['bank']) && $box['cash']['methods']===['Nakit'],'önerilen kasalar eksik');
// 3) Yöntem çakışması ve doğrulama
ok(fails(fn()=>$act($boss,'box',['name'=>'İkinci çekmece','kind'=>'cash','methods'=>['Nakit']]),409,'Nakit'),'aynı yöntem iki kasaya bağlandı');
ok(fails(fn()=>$act($boss,'box',['name'=>'Nakit çekmecesi','kind'=>'cash','methods'=>[]]),409),'aynı adlı kasa açıldı');
ok(fails(fn()=>$act($boss,'box',['name'=>'X','kind'=>'cash']),422),'kısa ad kabul edildi');
ok(fails(fn()=>$act($boss,'box',['name'=>'Kasa Y','kind'=>'safe']),422),'geçersiz tür kabul edildi');
ok(fails(fn()=>$act($boss,'box',['name'=>'Kasa Z','kind'=>'cash','opening'=>'-5']),422),'eksi açılış kabul edildi');
$extra=$act($boss,'box',['name'=>'Kasa yedek','kind'=>'other','methods'=>['Diğer'],'opening'=>'1.250,50'])['id'];
ok((int)$db->query("SELECT opening FROM cash_box WHERE id='$extra'")->fetchColumn()===125050,'açılış bakiyesi kuruşa çevrilmedi');

// 4) Kayıtlardan bakiye: Nakit 500 (s1) − 100 + 50 = 450 (s3 tahsil edilmedi, s4 ortak şubede, s5 Kuzey, s6 açılıştan önce);
//    Kart 300; Havale 200 (borç silme sayılmaz)
$o=$ov($mgr); $bal=[]; foreach ($o['boxes'] as $b) $bal[$b['kind']]=$b['balance'];
ok($bal['cash']===45000,'nakit bakiye yanlış: '.$bal['cash']);
ok($bal['pos']===30000 && $bal['bank']===20000,'POS/banka bakiyesi yanlış: '.$bal['pos'].'/'.$bal['bank']);
ok($o['stats']['in']===105000 && $o['stats']['out']===10000,'gün giriş/çıkış yanlış: '.$o['stats']['in'].'/'.$o['stats']['out']);
ok($o['methodTotals']['Nakit']['in']===55000 && $o['methodTotals']['Nakit']['out']===10000,'Z raporu Nakit satırı yanlış');
ok(count(array_filter($o['ledger'],fn($x)=>$x['kind']==='record'))===5,'hareket listesi kayıt sayısı yanlış');
// Ortak şube: s4 yalnız orada (kasası yokken eşleşmemiş yöntem olarak görünür)
$act($boss,'defaults',['branch'=>'ortak']);
$oo=$ov($boss,'ortak'); $ob=[]; foreach ($oo['boxes'] as $b) $ob[$b['kind']]=$b['balance'];
ok($ob['cash']===95000 && $ob['pos']===0,'ortak şube atBranch/site ayrımı yanlış (s4 700 + s7 250 beklenir): '.json_encode($ob));
ok(fails(fn()=>$ov($A('staff','ortak'),'merkez'),403),'ortak şube personeli Merkez kasasını gördü');
// Kuzey: kasası yok → boş liste, eşleşmemiş yöntem yok (kasa yokken okuma yapılmaz)
$ok=$ov($kmgr,'kuzey'); ok($ok['boxes']===[] && $ok['stats']['total']===0,'Kuzey kasası olmadan bakiye çıktı');

// 5) Aktarım: nakit → banka 400; tekrar 100 → yetersiz; aynı istek 6 paralel → tek kayıt
$cash=$box['cash']['id']; $bank=$box['bank']['id']; $pos=$box['pos']['id'];
ok(fails(fn()=>$act($staff,'transfer',['req'=>$rid(),'from'=>$cash,'to'=>$bank,'amount'=>'10']),403),'personel aktarım yaptı');
ok(fails(fn()=>$act($mgr,'transfer',['req'=>$rid(),'from'=>$cash,'to'=>$cash,'amount'=>'10']),422),'aynı kasaya aktarım');
ok(fails(fn()=>$act($mgr,'transfer',['req'=>'kisa','from'=>$cash,'to'=>$bank,'amount'=>'10']),422),'istek kimliksiz aktarım');
$req=$rid();
$r=par('transfer',6,$mgr,['branch'=>'merkez','req'=>$req,'from'=>$cash,'to'=>$bank,'amount'=>'400'],$now);
ok($count($r,'T')===1 && $count($r,'R')===5,'aynı aktarım isteği tek kayıt değil: '.implode(',',$r));
ok((int)$db->query("SELECT COUNT(*) FROM cash_move")->fetchColumn()===2,'aktarım iki ayak değil');
ok(fails(fn()=>$act($mgr,'transfer',['req'=>$rid(),'from'=>$cash,'to'=>$bank,'amount'=>'100']),409,'yetersiz'),'nakit eksiye düştü');
// Nakitte 50 TL kaldı: 8 paralel 30 TL aktarım → yalnız biri geçer, nakit asla eksiye düşmez
$r=par('transfernew',8,$mgr,['branch'=>'merkez','from'=>$cash,'to'=>$pos,'amount'=>'30'],$now);
ok($count($r,'T')===1 && $count($r,'E409')===7,'paralel aktarımda nakit eksiye düştü: '.implode(',',$r));
$o=$ov($mgr); $bal=[]; foreach ($o['boxes'] as $b) $bal[$b['kind']]=$b['balance'];
ok($bal['cash']===2000 && $bal['bank']===60000 && $bal['pos']===33000,'aktarım sonrası bakiyeler yanlış: '.json_encode($bal));
ok(array_sum($bal)===$o["stats"]["total"] && $bal["other"]===125050,'toplam bakiye kasaların toplamı değil');
// POS (nakit değil) eksiye düşebilir mi? POS'tan 1000 TL aktarım: POS kuralı yok, izin verilir (banka/POS mutabakatı ayrı)
$act($mgr,'transfer',['req'=>$rid(),'from'=>$pos,'to'=>$bank,'amount'=>'330']);

// 6) Düzeltme: açıklama zorunlu; paralel çıkışlar nakdi eksiye düşürmez
ok(fails(fn()=>$act($mgr,'adjust',['req'=>$rid(),'box'=>$cash,'direction'=>'in','amount'=>'500','note'=>'']),422),'açıklamasız düzeltme');
ok(fails(fn()=>$act($mgr,'adjust',['req'=>$rid(),'box'=>$cash,'direction'=>'yan','amount'=>'500','note'=>'Deneme']),422),'geçersiz yön');
$act($mgr,'adjust',['req'=>$rid(),'box'=>$cash,'direction'=>'in','amount'=>'1000','note'=>'Sermaye girişi']);
$r=par('adjustnew',6,$mgr,['branch'=>'merkez','box'=>$cash,'direction'=>'out','amount'=>'400','note'=>'Patron çekimi'],$now);
ok($count($r,'A')===2 && $count($r,'E409')===4,'paralel çıkış nakit kasayı eksiye düşürdü: '.implode(',',$r));
$o=$ov($mgr); $cashBal=0; foreach ($o['boxes'] as $b) if ($b['id']===$cash) $cashBal=$b['balance'];
ok($cashBal===22000,'düzeltme sonrası nakit yanlış: '.$cashBal);

// 7) Ters kayıt: ilk aktarım (400 TL nakit→banka) — 6 paralel geri alma → yalnız biri; nakde 400 döner
$first=(string)$db->query("SELECT id FROM cash_move WHERE req='$req'")->fetchColumn();
ok(fails(fn()=>$act($mgr,'reverse',['req'=>$rid(),'id'=>$first,'note'=>'']),422),'nedensiz geri alma');
ok(fails(fn()=>$act($staff,'reverse',['req'=>$rid(),'id'=>$first,'note'=>'Yanlış']),403),'personel geri aldı');
ok(fails(fn()=>$cb->act($other,'reverse',(object)['req'=>$rid(),'id'=>$first,'note'=>'Başka bayi'],$now),404),'başka bayi hareketi geri aldı');
$r=par('reverse',6,$mgr,['branch'=>'merkez','id'=>$first,'note'=>'Yanlış kasa'],$now);
ok($count($r,'V')===1 && $count($r,'E409')===5,'paralel geri alma tek değil: '.implode(',',$r));
$o=$ov($mgr); $b2=[]; foreach ($o['boxes'] as $b) $b2[$b['kind']]=$b['balance'];
ok($b2['cash']===62000 && $b2['bank']===53000,'ters kayıt bakiyesi yanlış: '.json_encode($b2));
$rev=array_values(array_filter($o['ledger'],fn($x)=>($x['id']??'')===$first));
ok($rev && $rev[0]['reversed']===true,'geri alınan hareket işaretlenmedi');

// 8) Gün sonu sayımı: beklenen sunucuda hesaplanır; fark varsa açıklama zorunlu; 6 paralel sayım → tek
ok(fails(fn()=>$act($A('staff','merkez','{"expenses":"write","cashBoxes":"read"}'),'count',['box'=>$cash,'denoms'=>['20000'=>3]]),403),'salt okur personel saydı');
ok(fails(fn()=>$act($staff,'count',['box'=>$cash,'day'=>'2026-12-09','denoms'=>['20000'=>3]]),422),'eski gün sayıldı');
ok(fails(fn()=>$act($staff,'count',['box'=>$cash,'denoms'=>['20000'=>3,'1000'=>1]]),422,'açıklama'),'farklı sayım açıklamasız kaydedildi');
ok(fails(fn()=>$act($staff,'count',['box'=>$cash,'denoms'=>['20000'=>-1]]),422),'eksi adet kabul edildi');
// 620 TL = 3×200 + 1×20
$r=par('count',6,$staff,['branch'=>'merkez','box'=>$cash,'denoms'=>['20000'=>3,'2000'=>1,'777'=>5]],$now);
ok($count($r,'C')===1 && $count($r,'E409')===5,'paralel gün sonu sayımı tek değil: '.implode(',',$r));
$c=$db->query("SELECT expected,counted,diff,denoms,status FROM cash_count WHERE box_id='$cash'")->fetch(PDO::FETCH_ASSOC);
ok((int)$c['expected']===62000 && (int)$c['counted']===62000 && (int)$c['diff']===0,'sayım değerleri yanlış: '.json_encode($c));
ok(!str_contains($c['denoms'],'777'),'geçersiz küpür kaydedildi');
// POS: gerçek toplam farklı → açıklamayla kaydedilir, fark eksi
$act($staff,'count',['box'=>$pos,'counted'=>'0','note'=>'POS raporu sıfır, ertesi gün kontrol']);
$o=$ov($staff); ok($o['stats']['counted']===2 && $o['stats']['diff']===0 - 0 + (int)$db->query("SELECT diff FROM cash_count WHERE box_id='$pos'")->fetchColumn(),'sayım istatistiği yanlış');
// Sayımdan SONRA aynı güne girilen nakit tahsilat: kasaya eklenir (sayım çapası saat bazlı)
$data=$work->read($cookies,$now+60); $s=$data['state'];
$s->sales[]=$S('s7','merkez','150.00','150.00','Nakit','c1','',gmdate('Y-m-d\TH:i:s.000\Z',$now+60));
$api->save($cookies,$boss['membership_id'],$now+60,(object)['revision'=>$data['revision'],'state'=>$s]);
$o=$ov($staff); foreach ($o['boxes'] as $b) if ($b['id']===$cash) $cashBal=$b['balance'];
ok($cashBal===77000,'sayımdan sonra girilen tahsilat kasaya eklenmedi: '.$cashBal);
// Ertesi gün: gün başı = önceki gün sonu
$next=$now+86400;
$o2=$cb->overview($staff,['branch'=>'merkez','day'=>'2026-12-15'],$next);
foreach ($o2['boxes'] as $b) if ($b['id']===$cash) ok($b['dayStart']===77000 && $b['balance']===77000,'ertesi gün başı yanlış: '.json_encode([$b['dayStart'],$b['balance']]));
// Yeniden açma: personel açamaz; yönetici açar, tekrar sayılır; geçmişe eski değer yazılır
ok(fails(fn()=>$act($staff,'reopen',['box'=>$cash,'day'=>$day,'note'=>'Tekrar']),403),'personel sayımı yeniden açtı');
ok(fails(fn()=>$act($mgr,'reopen',['box'=>$cash,'day'=>$day,'note'=>'']),422),'nedensiz yeniden açma');
$act($mgr,'reopen',['box'=>$cash,'day'=>$day,'note'=>'Sayım hatası']);
$act($staff,'count',['box'=>$cash,'denoms'=>['20000'=>3,'10000'=>1,'5000'=>1,'2000'=>1]]); // 770
$c=$db->query("SELECT counted,diff,status,history FROM cash_count WHERE box_id='$cash'")->fetch(PDO::FETCH_ASSOC);
ok((int)$c['counted']===77000 && (int)$c['diff']===0 && $c['status']==='closed' && str_contains((string)$c['history'],'Sayım hatası'),'yeniden sayım yanlış: '.json_encode($c));
ok((int)$db->query("SELECT COUNT(*) FROM cash_count WHERE box_id='$cash'")->fetchColumn()===1,'aynı gün iki sayım satırı');

// 9) Kasa kapatma: bakiyeli kasa kapanmaz; boş kasa kapanır, kapalıya aktarım yapılamaz; etkinleştirmede çakışma denetimi
ok(fails(fn()=>$act($mgr,'box-toggle',['id'=>$cash,'active'=>false]),409),'bakiyeli kasa kapatıldı');
$empty=$act($boss,'box',['name'=>'Boş kasa','kind'=>'bank','methods'=>[]])['id'];
$act($mgr,'box-toggle',['id'=>$empty,'active'=>false]);
ok(fails(fn()=>$act($mgr,'transfer',['req'=>$rid(),'from'=>$cash,'to'=>$empty,'amount'=>'10']),409),'kapalı kasaya aktarım');
ok(fails(fn()=>$act($mgr,'box',['id'=>$cash,'name'=>'Nakit çekmecesi','kind'=>'bank','methods'=>['Nakit']]),409),'kullanılmış kasanın türü değişti');
$act($mgr,'box',['id'=>$cash,'name'=>'Ön büro çekmecesi','kind'=>'cash','methods'=>['Nakit']]);
ok($db->query("SELECT name FROM cash_box WHERE id='$cash'")->fetchColumn()==='Ön büro çekmecesi','kasa adı güncellenmedi');

// 10) Bayi ayrımı ve tüm şubeler özeti
ok(fails(fn()=>$cb->act($other,'adjust',(object)['req'=>$rid(),'box'=>$cash,'direction'=>'in','amount'=>'5','note'=>'Başka bayi'],$now),404),'başka bayi kasaya yazdı');
ok(fails(fn()=>$act($kmgr,'count',['box'=>$cash,'denoms'=>['100'=>1]]),403),'Kuzey yöneticisi Merkez kasasını saydı');
$all=$cb->overview($boss,['branch'=>''],$now);
$names=array_column($all['summary'],'name');
ok(in_array('Merkez',$names,true) && in_array('Ortak',$names,true) && !in_array('Eski',$names,true),'tüm şubeler özeti yanlış');
ok(fails(fn()=>$cb->overview($mgr,['branch'=>''],$now),422) || $cb->overview($mgr,['branch'=>''],$now)['branch']==='merkez','şube yöneticisi tüm şubeleri gördü');

// 11) Tablolar: bayi silme için partner_id, karşılaştırma uyumu
foreach (['cash_box','cash_move','cash_count'] as $tb) {
  $cols=$db->query("SHOW FULL COLUMNS FROM $tb")->fetchAll(PDO::FETCH_ASSOC);
  ok(in_array('partner_id',array_column($cols,'Field'),true),"$tb partner_id içermiyor");
  ok(str_contains((string)$db->query("SHOW CREATE TABLE $tb")->fetch(PDO::FETCH_NUM)[1],'utf8mb4_unicode_ci'),"$tb karşılaştırması farklı");
}

// 12) Uygulama bağlantıları
$root=dirname(__DIR__); $idx=file_get_contents($root.'/public/index.php'); $app=file_get_contents($root.'/public/app.js'); $js=file_get_contents($root.'/public/cash-boxes.js');
ok((bool)preg_match("~'CashBoxes'[,\\]]~",$idx) && str_contains($idx,'/api/cash-boxes(?:/(box|box-toggle|defaults|transfer|adjust|reverse|count|reopen))?$'),'index.php rotası eksik');
ok(str_contains($idx,"hash_equals((string)\$actor['membership_id'],(string)(\$_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);\n        reply(\$cashBoxes"),'kasa yazımında oturum kapsamı denetimi yok');
ok(str_contains($app,'if(e==="kasalar")return!!S.php&&!S.preview&&H("expenses")&&vzF("cashBoxes");'),'app.js rota izni eksik');
ok(str_contains($app,'["kasalar","wallet","Kasalar ve gün sonu"]') && str_contains($app,'"kasalar":"expenses"'),'app.js alt sekme/grup eksik');
ok(substr_count($app,'id="cashMount"')===1 && preg_match('~import\("\./cash-boxes\.js\?v=\d+"\)~',$app),'app.js bağlantısı eksik veya tekrarlı');
ok(!preg_match('~\.append\(el\([^;]*?\)\)\.append\(~',$js),'append() dönüşü zincirlenmiş (undefined): tablo başlığı çöker');
ok(!str_contains($js,'innerHTML') && !str_contains($js,'insertAdjacentHTML'),'kasa ekranı HTML enjeksiyonuna açık');
ok(!preg_match('/toLocale(Date|Time)?String\(\s*\)/',$js) && !str_contains($js,'parseFloat('),'yerelsiz tarih veya gevşek tutar ayrıştırma');
ok(str_contains(file_get_contents($root.'/src/ClinicAccess.php'),"'cashBoxes'=>"),'paket özelliği tanımsız');
ok(is_file($root.'/public/cash-boxes.css') && str_contains(file_get_contents($root.'/public/cash-boxes.css'),'data-clinic-palette=nebula'),'Nebula tema uyumu eksik');
// İstemci ayrıştırıcı sunucuyla aynı: "2.400" binlik, "1.250,50" virgüllü
ok(CashBoxes::money('2.400')===240000 && CashBoxes::money('1.250,50')===125050 && CashBoxes::money('1250.5')===125050,'tutar ayrıştırma yanlış');
ok(str_contains($js,'/^\d{1,3}(\.\d{3})+$/'),'istemci binlik ayrıştırma kuralı sunucuyla aynı değil');

// 13 dil: ekrandaki tüm t("...") metinleri ve kasa türü/yöntem adları her dilde var
preg_match_all('/\bt\(\s*"((?:[^"\\\\]|\\\\.)*)"/u',$js,$mm); $keys=array_unique(array_merge($mm[1],['Nakit çekmecesi','POS / kart','Banka hesabı','Diğer kasa','Nakit','Kart','Havale','Diğer','Kasalar ve gün sonu','Kasalar yüklenemedi.']));
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lg) {
  $d=json_decode(file_get_contents($root."/public/ui-copy/$lg.json"),true);
  $miss=array_values(array_filter($keys,fn($k)=>!isset($d[$k])));
  ok(!$miss,"$lg çevirisi eksik: ".implode(' | ',array_slice($miss,0,5)));
}
echo "cash-boxes: TAMAM\n";
