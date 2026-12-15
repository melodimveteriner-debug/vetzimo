<?php
declare(strict_types=1);
// Büyükbaş çiftlik ekibi, yem-rasyon-hesap ve kayıt modülleri: davet + PIN, rol yetkileri, kendi işletmesi dışına erişememe,
// bildirim → hekim onayı → uygulama kaydı, fotoğraf sınırı, Excel aktarımı (önizleme, tekrar, mükerrer), rasyon optimizasyonu,
// yem deposu otomatik düşüm (tekrarsız), çiftlik hesabı, ziyaret fişi → cari (tek sefer), grafikler, resmî bildirim listesi,
// satış belgesi + doğrulama, soy ağacı, ağıl sayımı, düşen küpe, okuyucu/sensör dosyası, risk, sürü sorusu, mera planı,
// eşzamanlı süreçler (sayım okutma, düşüm, fotoğraf, fiş, bildirim, aktarım, sayım başlatma) ve bayi/şube/çiftçi ayrımı.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,Livestock,LivestockFarm,LivestockFeed,LivestockRecords,WorkspaceRepository};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$o=fn(array $x)=>json_decode(json_encode($x));

// ---- alt süreçler (ortak başlama anı)
if (in_array($argv[1]??'',['scan','deduct','photo','bill','report','import','cstart','lost'],true)) {
  $db=Database::connect($dsn,'root',''); $lv=new Livestock($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $a=json_decode((string)getenv('VZ_ACTOR'),true); $arg=json_decode((string)getenv('VZ_ARG')); $i=(int)$argv[2]; $out='';
  try {
    $f=new LivestockFarm($db,$lv);
    if ($argv[1]==='scan') { $m=$f->actor((string)$arg->token); $f->fieldPost($m,(object)['op'=>'rec.count.scan','id'=>$arg->id,'codes'=>[$arg->codes[$i%count($arg->codes)]]]); $out='S'; }
    if ($argv[1]==='deduct') $out='D'.$lv->post($a,(object)['op'=>'ext.feed.stock.deduct','farm'=>$arg->farm,'day'=>$arg->day])['added'];
    if ($argv[1]==='photo') { $m=$f->actor((string)$arg->token); $f->fieldPost($m,(object)['op'=>'photo.add','animal'=>$arg->animal,'image'=>$arg->image]); $out='P'; }
    if ($argv[1]==='bill') { $lv->post($a,(object)['op'=>'ext.feed.bill.create','visit'=>$arg->visit,'client'=>$arg->client,'lines'=>$arg->lines]); $out='B'; }
    if ($argv[1]==='report') { $m=$f->actor((string)$arg->token); $r=$f->fieldPost($m,(object)['op'=>'report','kind'=>'hastalik','animal'=>$arg->animal,'at'=>$arg->at,'text'=>'Eşzamanlı deneme','opKey'=>$arg->op]); $out=!empty($r['duplicate'])?'R':'N'; }
    if ($argv[1]==='import') { $r=$lv->post($a,(object)['op'=>'ext.farm.import.animals','farm'=>$arg->farm,'rows'=>$arg->rows,'allowBadTag'=>true]); $out='I'.$r['added']; }
    if ($argv[1]==='cstart') $out=!empty($lv->post($a,(object)['op'=>'ext.rec.count.start','farm'=>$arg->farm,'group'=>'Kuru'])['existing'])?'X':'C';
    if ($argv[1]==='lost') $out=!empty($lv->post($a,(object)['op'=>'ext.rec.lost.report','animal'=>$arg->animal,'side'=>'sol'])['existing'])?'X':'L';
  } catch (RuntimeException $e) { $out='E'.$e->getCode(); }
  echo $out; exit(0);
}
function par(string $mode,int $n,array $actor,array $arg): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  for ($i=0;$i<$n;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,$mode,(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_ARG'=>json_encode($arg),'VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException("alt süreç hatası ($mode): ".$err); }
  return $res;
}
$cnt=fn(array $r,string $v)=>count(array_filter($r,fn($x)=>$x===$v));

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Çiftlik Test','05551000260','ciftlik@example.test','Ciftlik-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('c',32)); $work=new DealerWorkspace($db);
$l=$login->signIn('05551000260','Ciftlik-test-secret-42','192.0.2.160',$now);
$actor=$work->actor([SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']],$now); $p=$actor['partner_id'];
$lv=new Livestock($db); $farmApi=new LivestockFarm($db,$lv);
$tz=new DateTimeZone('Europe/Istanbul'); $T=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d H:i'); $D=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d');
$today=$D('today');
$P=fn(array $b)=>$lv->post($actor,$o($b+['opKey'=>bin2hex(random_bytes(10))]));
$G=fn(array $q)=>$lv->get($actor,$q);
$X=fn(string $op,array $b)=>$P(['op'=>'ext.'.$op]+$b);
$XG=fn(string $v,array $q=[])=>$G(['view'=>'ext.'.$v]+$q);
$FP=fn(array $m,array $b)=>$farmApi->fieldPost($farmApi->actor($m['__t']),$o($b+['opKey'=>bin2hex(random_bytes(10))]));
$FG=fn(array $m,array $q)=>$farmApi->fieldGet($farmApi->actor($m['__t']),$q);
$jpeg=function(int $w=320,int $h=240): string { $im=imagecreatetruecolor($w,$h); imagefill($im,0,0,imagecolorallocate($im,30,140,90)); imagestring($im,5,10,10,'SENTETIK',imagecolorallocate($im,255,255,255)); ob_start(); imagejpeg($im,null,90); return 'data:image/jpeg;base64,'.base64_encode((string)ob_get_clean()); };

// --- İşletmeler ve hayvanlar (sentetik)
$farm=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Çiftlik Test Süt (sentetik)','kind'=>'sut','regNo'=>'TR-SENT-260','lat'=>'39.92','lng'=>'32.85'])['id'];
$farm2=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Komşu İşletme (sentetik)','kind'=>'besi'])['id'];
$cows=[]; for($i=0;$i<8;$i++) $cows[$i]=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>sprintf('TR%010d',3100000000+$i),'rfid'=>sprintf('792%012d',100000000000+$i),'birth'=>'2020-03-01','breed'=>'Holstein','group'=>$i<6?'Sağmal':'Kuru','sire'=>$i===0?'BOĞA-Z':''])['id'];
$other=$P(['op'=>'animal.save','farm'=>$farm2,'species'=>'sigir','sex'=>'E','tag'=>'TR4100000001','birth'=>'2024-01-01','group'=>'Besi'])['id'];
$E=fn(string $an,string $k,string $at,array $x=[])=>$P(['op'=>'event.add','animal'=>$an,'kind'=>$k,'at'=>$at]+$x);
for($i=0;$i<6;$i++){ $E($cows[$i],'calving',$T('-'.(40+$i*10).' days'),['ease'=>1,'calves'=>[['sex'=>'D','alive'=>true,'tag'=>sprintf('TR%010d',3200000000+$i),'weight'=>40]]]); }
foreach([0,1,2] as $i) foreach([5,15,25,35] as $d) if ($d<40+$i*10) $E($cows[$i],'milk',$T('-'.(40+$i*10-$d).' days'),['liters'=>28+$i+($d/10),'session'=>'gun']);

// --- Ekip: davet, PIN, giriş, rol yetkileri
$m1=$X('farm.team.save',['farm'=>$farm,'name'=>'Sentetik Sağımcı','phone'=>'05559990001','role'=>'sagimci','invite'=>true]);
ok(str_starts_with($m1['invite'],'/ciftlik#d='),'Davet bağlantısı oluşmadı');
$tok1=substr($m1['invite'],strlen('/ciftlik#d='));
$chk=$farmApi->auth($o(['op'=>'invite.check','invite'=>$tok1]),'192.0.2.1',$login,time());
ok($chk['farm']==='Çiftlik Test Süt (sentetik)' && !str_contains($chk['phone'],'9990001'),'Davet önizlemesi hatalı / telefon açık');
fails(fn()=>$farmApi->auth($o(['op'=>'invite.accept','invite'=>$tok1,'pin'=>'111111']),'192.0.2.1',$login,time()),'Zayıf PIN kabul edildi',422);
$s1=$farmApi->auth($o(['op'=>'invite.accept','invite'=>$tok1,'pin'=>'482915','device'=>'Test telefon']),'192.0.2.1',$login,time())['session'];
fails(fn()=>$farmApi->auth($o(['op'=>'invite.check','invite'=>$tok1]),'192.0.2.1',$login,time()),'Kullanılmış davet yeniden açıldı',410);
ok(!$db->query("SELECT COUNT(*) FROM lv_member_session WHERE token_hash=".$db->quote($s1))->fetchColumn(),'Oturum belirteci açık saklandı');
$M1=['__t'=>$s1];
fails(fn()=>$farmApi->auth($o(['op'=>'login','phone'=>'05559990001','pin'=>'000001']),'192.0.2.2',$login,time()),'Yanlış PIN ile giriş',401);
$s1b=$farmApi->auth($o(['op'=>'login','phone'=>'0555 999 00 01','pin'=>'482915']),'192.0.2.2',$login,time())['session'];
ok(strlen($s1b)>=40,'Telefon + PIN girişi yapılamadı');
$home=$FG($M1,['view'=>'home']);
ok($home['farm']['name']==='Çiftlik Test Süt (sentetik)' && $home['me']['role']==='sagimci' && isset($home['tasks']),'Çiftlik ana ekranı hatalı');
$FP($M1,['op'=>'event','kind'=>'milk','animal'=>$cows[3],'at'=>$T('-1 hour'),'liters'=>31,'session'=>'sabah']);
fails(fn()=>$FP($M1,['op'=>'event','kind'=>'insemination','animal'=>$cows[3],'at'=>$T('-1 hour'),'bull'=>'X']),'Sağımcı tohumlama girdi',403);
fails(fn()=>$FP($M1,['op'=>'event','kind'=>'milk','animal'=>$other,'at'=>$T('-1 hour'),'liters'=>5]),'Başka işletmenin hayvanına kayıt',404);
fails(fn()=>$FP($M1,['op'=>'animal.add','species'=>'sigir','sex'=>'D','tag'=>'TR3999999999']),'Sağımcı hayvan ekledi',403);
fails(fn()=>$FG($M1,['view'=>'fin.ledger']),'Sağımcı çiftlik hesabını gördü',403);
fails(fn()=>$FG($M1,['view'=>'animal','id'=>$other]),'Başka işletmenin hayvanı açıldı',404);
ok(count($FG($M1,['view'=>'animals'])['animals'])>=8,'Hayvan listesi boş');
// Sahip rolü: hesap, yem ve hayvan ekleme açık
$m2=$X('farm.team.save',['farm'=>$farm,'name'=>'Sentetik Sahip','phone'=>'05559990002','role'=>'sahip','invite'=>true]);
$s2=$farmApi->auth($o(['op'=>'invite.accept','invite'=>substr($m2['invite'],11),'pin'=>'739164']),'192.0.2.3',$login,time())['session']; $M2=['__t'=>$s2];
$newCalf=$FP($M2,['op'=>'animal.add','species'=>'sigir','sex'=>'E','tag'=>'TR3999999998','birth'=>$today,'group'=>'Buzağı','dam'=>$cows[7],'source'=>'dogum'])['id'];
ok(strlen($newCalf)===24,'Sahip hayvan ekleyemedi');
fails(fn()=>$FP($M2,['op'=>'animal.add','species'=>'sigir','sex'=>'E','tag'=>'TR3999999997','dam'=>$other]),'Başka işletmeden anne bağlandı',404);
// Yeni davet eski PIN ve oturumları kapatır
$X('farm.team.invite',['id'=>$m1['id']]);
fails(fn()=>$farmApi->actor($s1),'Yeni davetten sonra eski oturum açık',401);
$tok1=substr($X('farm.team.invite',['id'=>$m1['id']])['invite'],11);
$s1=$farmApi->auth($o(['op'=>'invite.accept','invite'=>$tok1,'pin'=>'482916']),'192.0.2.1',$login,time())['session']; $M1=['__t'=>$s1];
// Çiftçi aktörü klinik ek işlemlerine giremez
fails(fn()=>$lv->get($farmApi->actor($s2)['actor'],['view'=>'ext.farm.team','farm'=>$farm]),'Çiftçi klinik görünümüne girdi',403);

// --- Bildirim → hekim onayı
$r1=$FP($M2,['op'=>'report','kind'=>'ilac','animal'=>$cows[4],'at'=>$T('-2 hours'),'product'=>'Sentetik Antibiyotik','dose'=>'10 mL','route'=>'IM','opKey'=>'rep-fixed-1']);
ok($FP($M2,['op'=>'report','kind'=>'ilac','animal'=>$cows[4],'at'=>$T('-2 hours'),'product'=>'Sentetik Antibiyotik','opKey'=>'rep-fixed-1'])['duplicate']===true,'Aynı bildirim iki kez açıldı');
$inbox=$XG('farm.reports');
ok(count($inbox['reports'] ?? $inbox)>=1,'Bildirim hekim listesinde yok');
fails(fn()=>$X('farm.report.decide',['id'=>$r1['id'],'decision'=>'red']),'Gerekçesiz ret',422);
$dec=$X('farm.report.decide',['id'=>$r1['id'],'decision'=>'onay','milkH'=>96,'meatH'=>720,'wdSource'=>'Prospektüs (sentetik)','wdConfirmed'=>true]);
ok($dec['admin']!=='' && (int)$db->query("SELECT COUNT(*) FROM lv_admin WHERE partner_id=".$db->quote($p)." AND animal_id=".$db->quote($cows[4])." AND voided=0")->fetchColumn()===1,'Onaylanan bildirim uygulama kaydına dönmedi');
fails(fn()=>$X('farm.report.decide',['id'=>$r1['id'],'decision'=>'onay']),'Bildirim iki kez onaylandı',409);
fails(fn()=>$FP($M1,['op'=>'event','kind'=>'milk','animal'=>$cows[4],'at'=>$T('-10 minutes'),'liters'=>20,'session'=>'aksam']),'Arınmadaki inekten süt (atılmadan) kaydedildi',409);
$FP($M1,['op'=>'msg','text'=>'5 numara yemden kesildi (sentetik)','urgent'=>true]);

// --- Fotoğraf (sınır 3, yeniden kodlama, çiftçi yalnız kendi fotoğrafını siler)
$ph=[]; for($i=0;$i<3;$i++) $ph[]=$FP($M1,['op'=>'photo.add','animal'=>$cows[1],'image'=>$jpeg(2400,1600)])['id'];
fails(fn()=>$FP($M1,['op'=>'photo.add','animal'=>$cows[1],'image'=>$jpeg()]),'4. fotoğraf eklendi',409);
$pd=$FG($M1,['view'=>'photo','id'=>$ph[0]]);
$row=$db->query("SELECT width,height,mime FROM lv_photo WHERE id=".$db->quote($ph[0]))->fetch(PDO::FETCH_ASSOC);
ok((int)$row['width']===1280 && $row['mime']==='image/jpeg','Fotoğraf küçültülmedi');
fails(fn()=>$FP($M2,['op'=>'photo.del','id'=>$ph[0]]),'Başkasının fotoğrafı silindi',403);
$FP($M1,['op'=>'photo.del','id'=>$ph[0]]);
fails(fn()=>$FP($M1,['op'=>'photo.add','animal'=>$cows[1],'image'=>'data:image/jpeg;base64,'.base64_encode('<?php echo 1;')]),'Sahte görsel kabul edildi',422);
$X('farm.photo.add',['animal'=>$cows[1],'image'=>$jpeg()]);

// --- Excel aktarımı
$rows=[['tag'=>'TR3300000001','species'=>'İnek','sex'=>'dişi','birth'=>'15.03.2022','group'=>'Düve'],['tag'=>'TR3300000002','species'=>'koyun','sex'=>'koç','birth'=>'44927'],
  ['tag'=>'TR3300000001','species'=>'inek'],['tag'=>sprintf('TR%010d',3100000000),'species'=>'inek'],['tag'=>'TR4100000001','species'=>'inek'],['tag'=>'TR3300000003','species'=>'zürafa'],['tag'=>'TR3300000004','species'=>'keçi','birth'=>'2099-01-01'],
  ['tag'=>'TR3300000005','species'=>'inek','dam'=>'TR3300000001']];
$dry=$X('farm.import.animals',['farm'=>$farm,'rows'=>$rows,'dry'=>true,'allowBadTag'=>true]);
ok($dry['added']===0 && $dry['existing']===1 && $dry['problemCount']===4,'Önizleme sonucu hatalı: '.json_encode($dry));
ok((int)$db->query("SELECT COUNT(*) FROM lv_animal WHERE tag='TR3300000001'")->fetchColumn()===0,'Önizleme kayıt yazdı');
$imp=$X('farm.import.animals',['farm'=>$farm,'rows'=>$rows,'allowBadTag'=>true]);
ok($imp['added']===3,'Aktarım sayısı hatalı: '.json_encode($imp));
$again=$X('farm.import.animals',['farm'=>$farm,'rows'=>$rows,'allowBadTag'=>true]);
ok($again['added']===0 && $again['existing']===4,'İkinci aktarım çift hayvan yazdı: '.json_encode($again));
$d5=$db->query("SELECT a.dam_id, d.tag FROM lv_animal a LEFT JOIN lv_animal d ON d.partner_id=a.partner_id AND d.id=a.dam_id WHERE a.tag='TR3300000005'")->fetch(PDO::FETCH_ASSOC);
ok(($d5['tag']??'')==='TR3300000001','Anne bağı kurulmadı');
ok($db->query("SELECT birth FROM lv_animal WHERE tag='TR3300000002'")->fetchColumn()==='2023-01-01','Excel seri tarihi okunmadı');

// --- Rasyon
$lib=$XG('feed.library')['feeds']; $byKey=[]; foreach($lib as $f) $byKey[$f['kind']][]=$f['id'];
ok(count($lib)>=20,'Yem kütüphanesi eksik');
$items=array_map(fn($id)=>['feed'=>$id,'price'=>str_contains($id,'saman')?3.5:(str_contains($id,'dcp')?40:(str_contains($id,'posa')?2:9))],array_merge(array_slice($byKey['kaba'],0,3),array_slice($byKey['kesif'],0,4),array_slice($byKey['mineral']??[],0,1),array_slice($byKey['yan']??[],0,1)));
$sol=$X('feed.ration.solve',['species'=>'sigir','stage'=>'sagmal','params'=>['bw'=>650,'milk'=>30,'fat'=>3.7],'items'=>$items]);
ok(isset($sol['lines'],$sol['got']) && $sol['got']['dmi']>15 && $sol['got']['cost']>0,'Rasyon çözümü hatalı: '.json_encode($sol['status']??$sol));
$sum=array_sum(array_column($sol['lines'],'dmKg'));
ok(abs($sum-$sol['got']['dmi'])<0.2,'Kuru madde toplamı tutarsız');
$cs=$X('feed.ration.save',['farm'=>$farm,'group'=>'Sağmal','species'=>'sigir','name'=>'Sağmal TMR (sentetik)','stage'=>'sagmal','params'=>['bw'=>650,'milk'=>30],'items'=>$items,'deduct'=>true]);
$X('feed.ration.status',['id'=>$cs['id'],'status'=>'aktif']);
$cs2=$X('feed.ration.save',['farm'=>$farm,'group'=>'Sağmal','species'=>'sigir','name'=>'Sağmal TMR v2 (sentetik)','stage'=>'sagmal','params'=>['bw'=>650,'milk'=>32],'items'=>$items,'deduct'=>true]);
$X('feed.ration.status',['id'=>$cs2['id'],'status'=>'aktif']);
ok((int)$db->query("SELECT COUNT(*) FROM lv_ration WHERE farm_id=".$db->quote($farm)." AND status='aktif'")->fetchColumn()===1,'Aynı gruba iki etkin rasyon');
$rv=$XG('feed.ration',['id'=>$cs2['id']]);
ok($rv['ration']['headNow']===6 && $rv['ration']['mixing']['total']>0,'Karma çizelgesi hatalı');
// Saha ekranında rasyon ayrıntısı: yalnız kendi işletmesi, fiyat yalnız hesap yetkisinde, yetkisiz rol giremez
$mZ=$X('farm.team.save',['farm'=>$farm,'name'=>'Sentetik Zooteknist','phone'=>'05559990009','role'=>'zootekni','invite'=>true]);
$MZ=['__t'=>$farmApi->auth($o(['op'=>'invite.accept','invite'=>substr($mZ['invite'],11),'pin'=>'615283']),'192.0.2.4',$login,time())['session']];
$zl=$FG($MZ,['view'=>'ration.list']);
ok(count($zl['rations'])>=1 && array_filter($zl['rations'],fn($r)=>$r['cost_head']!==null)===[],'Zooteknist rasyon fiyatını gördü');
$z1=$FG($MZ,['view'=>'ration.one','id'=>$cs2['id']]);
ok(count($z1['lines'])>=3 && $z1['ration']['cost_head']===null && ($z1['mixing']['total']??0)>0,'Saha rasyon ayrıntısı hatalı');
ok($FG($M2,['view'=>'ration.one','id'=>$cs2['id']])['ration']['cost_head']!==null,'İşletme sahibi rasyon maliyetini göremedi');
fails(fn()=>$FG($M1,['view'=>'ration.one','id'=>$cs2['id']]),'Sağımcı rasyon ayrıntısı açtı',403);
$csOther=$X('feed.ration.save',['farm'=>$farm2,'group'=>'Besi','species'=>'sigir','name'=>'Komşu rasyon (sentetik)','stage'=>'sagmal','params'=>['bw'=>650,'milk'=>30],'items'=>$items]);
fails(fn()=>$FG($M2,['view'=>'ration.one','id'=>$csOther['id']]),'Başka işletmenin rasyonu açıldı',404);
fails(fn()=>$FG($MZ,['view'=>'ration.one','id'=>'yok'.str_repeat('0',21)]),'Olmayan rasyon açıldı',404);
// "Son kayıtlarım": ekip üyesinin kendi kaydı görünür
ok(count(array_filter($FG($M1,['view'=>'home'])['mine'],fn($e)=>$e['kind']==='milk'))>=1,'Son kayıtlarım listesinde sağımcının süt kaydı yok');

// --- Yem deposu, otomatik düşüm (paralel tekrarsız), çiftlik hesabı
foreach($sol['lines'] as $ln) if($ln['kg']>0) $X('feed.stock.move',['farm'=>$farm,'feed'=>$ln['feed'],'kind'=>'alim','day'=>$D('-3 days'),'kg'=>5000,'amount'=>25000,'supplier'=>'Sentetik Yem']);
$st=$XG('feed.stock',['farm'=>$farm]);
ok(count($st['stock'])>=3 && $st['value']>0,'Depo görünümü boş');
$yd=$D('-1 day');
$res=par('deduct',6,$actor,['farm'=>$farm,'day'=>$yd]);
$lines=count(array_filter($sol['lines'],fn($l)=>$l['kg']>0));
ok(array_sum(array_map(fn($x)=>(int)substr($x,1),$res))===$lines && (int)$db->query("SELECT COUNT(*) FROM lv_feedmove WHERE kind='tuketim' AND day='$yd' AND farm_id=".$db->quote($farm))->fetchColumn()===$lines,'Paralel düşüm çift yazdı: '.json_encode($res));
ok((int)$db->query("SELECT COUNT(*) FROM lv_feed WHERE day='$yd' AND farm_id=".$db->quote($farm))->fetchColumn()===1,'Günlük yem kaydı yazılmadı');
$X('feed.stock.move',['farm'=>$farm,'feed'=>$sol['lines'][0]['feed'],'kind'=>'sayim','day'=>$today,'kg'=>100]);
$bal=(float)$db->query("SELECT SUM(kg) FROM lv_feedmove WHERE voided=0 AND farm_id=".$db->quote($farm)." AND feed_id=".$db->quote($sol['lines'][0]['feed']))->fetchColumn();
ok(abs($bal-100)<0.01,'Sayım farkı bakiyeyi düzeltmedi: '.$bal);
$led=$XG('feed.ledger',['farm'=>$farm]);
ok($led['expense']>=25000 && count($led['cats'])>=1,'Yem alımı gidere yazılmadı');
$feedRow=$db->query("SELECT id FROM lv_ledger WHERE ref LIKE 'feedmove:%' LIMIT 1")->fetchColumn();
fails(fn()=>$X('feed.ledger.void',['id'=>$feedRow]),'Yem gideri doğrudan silindi',409);
$P(['op'=>'tank.save','farm'=>$farm,'day'=>$D('-2 days'),'liters'=>900,'session'=>'gun']);
$mk=$X('feed.ledger.milk',['farm'=>$farm,'month'=>substr($D('-2 days'),0,7),'price'=>18.5]);
ok(abs($mk['amount']-16650)<0.01,'Süt geliri hatalı');
fails(fn()=>$X('feed.ledger.milk',['farm'=>$farm,'month'=>substr($D('-2 days'),0,7),'price'=>18.5]),'Süt geliri iki kez',409);
ok($FG($M2,['view'=>'fin.ledger'])['income']>=16650,'Sahip çiftlik hesabını göremiyor');
$FP($M2,['op'=>'fin.save','kind'=>'gider','cat'=>'iscilik','amount'=>'12000','day'=>$today,'note'=>'Sentetik maaş']);

// --- Ziyaret fişi → cari (paralel tek sefer)
$repo=new WorkspaceRepository($db); $wsd=$repo->load('partner:'.$p); $s=$wsd['state'];
$s->clients=array_merge($s->clients??[],[(object)['id'=>'lvc1','branch'=>'merkez','name'=>'Sentetik Çiftçi','phone'=>'05559990009']]);
ok($repo->save('partner:'.$p,$wsd['revision'],$s)!==null,'Müşteri eklenemedi');
$visit=$P(['op'=>'visit.save','farm'=>$farm,'day'=>$today,'time'=>'10:00','status'=>'tamam','purpose'=>'Rutin (sentetik)'])['id'];
$bp=$XG('feed.bill',['visit'=>$visit]);
ok(count($bp['lines'])>=1 && $bp['billed']===null,'Fiş önerisi hatalı');
$blines=[['name'=>'Saha ziyareti','quantity'=>1,'price'=>'1500.00','vat'=>'20'],['name'=>'Sentetik Antibiyotik','quantity'=>2,'price'=>'250','vat'=>'10']];
$res=par('bill',5,$actor,['visit'=>$visit,'client'=>'lvc1','lines'=>$blines]);
ok($cnt($res,'B')===1,'Fiş paralel olarak birden çok yazıldı: '.json_encode($res));
$sales=array_values(array_filter($repo->load('partner:'.$p)['state']->sales??[],fn($x)=>($x->livestockVisit??'')===$visit));
ok(count($sales)===1 && $sales[0]->paid==='0' && $sales[0]->client==='lvc1' && (float)$sales[0]->amount===2000.0,'Cari satışı hatalı: '.json_encode($sales));
ok((int)$db->query("SELECT COUNT(*) FROM lv_ledger WHERE cat='veteriner' AND farm_id=".$db->quote($farm))->fetchColumn()===1,'Fiş çiftlik giderine yansımadı');
fails(fn()=>$lv->post(['role'=>'staff','permissions'=>[]]+$actor,$o(['op'=>'ext.feed.bill.create','visit'=>$visit,'client'=>'lvc1','lines'=>$blines])),'Yetkisiz fiş',403);

// --- Grafikler
$ch=$XG('feed.charts',['farm'=>$farm]);
ok(count($ch['curves'])===3 && count($ch['calvingMonths'])===12 && isset($ch['target']),'Grafik verisi eksik');
$cv=$XG('feed.curve',['animal'=>$cows[2]]);
ok(count($cv['lactations'])>=1,'Laktasyon eğrisi açılmadı');

// --- Resmî bildirim listesi
$P(['op'=>'animal.status','id'=>$cows[7],'status'=>'satildi','at'=>$T('-1 day'),'reason'=>'damizlik','note'=>'Sentetik satış']);
$off=$XG('rec.official');
$kinds=array_count_values(array_column($off['pending'],'kind'));
ok(($kinds['dogum']??0)>=6 && ($kinds['satis']??0)===1,'Resmî bildirim listesi eksik: '.json_encode($kinds));
$refs=array_slice(array_column(array_filter($off['pending'],fn($x)=>$x['kind']==='dogum'),'ref'),0,3);
$X('rec.official.mark',['refs'=>$refs,'status'=>'bildirildi','receipt'=>'SENT-1']);
fails(fn()=>$X('rec.official.mark',['refs'=>[$refs[0]],'status'=>'gerekmez']),'Gerekçesiz "gerekmez"',422);
$off2=$XG('rec.official');
ok(count($off2['pending'])===count($off['pending'])-3 && count($off2['done'])===3,'İşaretleme listeye yansımadı');
$X('rec.official.unmark',['ref'=>$refs[0]]);
ok(count($XG('rec.official')['pending'])===count($off['pending'])-2,'İşaret geri alınamadı');

// --- Satış belgesi + doğrulama
$rec=new LivestockRecords($db,$lv);
$ct=$X('rec.cert.issue',['animal'=>$cows[0],'buyer'=>'Sentetik Alıcı Ahmet','days'=>30]);
ok(strlen($ct['code'])===12 && !$db->query("SELECT COUNT(*) FROM lv_cert WHERE code_hash=".$db->quote($ct['code']))->fetchColumn(),'Belge kodu açık saklandı');
$vf=$rec->verify($ct['code']);
ok($vf['status']==='gecerli' && !str_contains(json_encode($vf,JSON_UNESCAPED_UNICODE),'Ahmet'),'Doğrulama hatalı / alıcı adı açık');
fails(fn()=>$rec->verify('YANLIS123456'),'Sahte kod doğrulandı',404);
$X('rec.cert.revoke',['id'=>$ct['id'],'reason'=>'Sentetik iptal']);
ok($rec->verify($ct['code'])['status']==='iptal','İptal edilen belge geçerli görünüyor');
fails(fn()=>$X('rec.cert.issue',['animal'=>$cows[7]]),'Satılmış hayvana belge',422);

// --- Soy ağacı
$calfId=$db->query("SELECT id FROM lv_animal WHERE dam_id=".$db->quote($cows[0])." LIMIT 1")->fetchColumn();
$pg=$XG('rec.pedigree',['animal'=>$calfId]);
ok(($pg['tree']['dam']['id']??'')===$cows[0] && ($pg['tree']['dam']['sire']['name']??'')==='BOĞA-Z','Soy ağacı hatalı: '.substr(json_encode($pg),0,300));

// --- Ağıl sayımı: paralel başlatma tek sayım, paralel okutma kayıpsız
$res=par('cstart',5,$actor,['farm'=>$farm]);
ok($cnt($res,'C')===1 && $cnt($res,'X')===4,'Aynı gruba birden çok sayım: '.json_encode($res));
$cid=$db->query("SELECT id FROM lv_count WHERE status='acik' AND farm_id=".$db->quote($farm))->fetchColumn();
$m3=$X('farm.team.save',['farm'=>$farm,'name'=>'Sentetik Çoban','phone'=>'05559990003','role'=>'coban','invite'=>true]);
$s3=$farmApi->auth($o(['op'=>'invite.accept','invite'=>substr($m3['invite'],11),'pin'=>'360284']),'192.0.2.4',$login,time())['session']; $M3=['__t'=>$s3];
$codes=[sprintf('792%012d',100000000006),sprintf('TR%010d',3100000006),'TR4100000001','TR9999999999'];
$res=par('scan',8,$actor,['token'=>$s3,'id'=>$cid,'codes'=>$codes]);
ok($cnt($res,'S')===8,'Paralel okutma hatası: '.json_encode($res));
$cv=$FG($M3,['view'=>'rec.count','id'=>$cid]);
ok($cv['found']===1 && $cv['expected']===1 && count($cv['unknown'])===1 && count($cv['extra'])===1 && $cv['extra'][0]['otherFarm']===true,'Sayım sonucu hatalı: '.json_encode([$cv['found'],$cv['expected'],$cv['unknown'],$cv['extra']]));
ok(!str_contains(json_encode($cv),'TR4100000001'),'Başka işletmenin küpesi sayımda açık');
$fin=$FP($M3,['op'=>'rec.count.finish','id'=>$cid]);
fails(fn()=>$FP($M3,['op'=>'rec.count.scan','id'=>$cid,'code'=>'x']),'Kapanan sayıma okutma',409);
fails(fn()=>$FG($M1,['view'=>'rec.counts']),'Sağımcı sayım açtı',403);
// Düşen küpe: paralel tek kayıt
$res=par('lost',5,$actor,['animal'=>$cows[5]]);
ok($cnt($res,'L')===1,'Düşen küpe birden çok kaydedildi: '.json_encode($res));
$FP($M3,['op'=>'rec.lost.report','animal'=>$cows[4],'side'=>'sag']);
ok(count($XG('rec.lost',['farm'=>$farm])['lost'])===2,'Düşen küpe listesi hatalı');

// --- Okuyucu / kantar dosyası (tekrarsız) ve sensör dosyası
$file=[sprintf('792 %012d',100000000002).'  612,5 kg  '.$D('-1 day').' 08:15', sprintf('TR%010d',3100000003).';598', '999 000000000001 400', 'başlık satırı'];
$rd1=$X('rec.reader.import',['farm'=>$farm,'mode'=>'weight','lines'=>$file]);
ok($rd1['saved']===2 && $rd1['skipped']===1 && count($rd1['unknown'])===1,'Okuyucu dosyası hatalı: '.json_encode($rd1));
$rd2=$X('rec.reader.import',['farm'=>$farm,'mode'=>'weight','lines'=>$file]);
ok($rd2['saved']===0 && $rd2['duplicate']===2,'Aynı dosya çift tartım yazdı');
$sens=[];
for($d=10;$d>=1;$d--) foreach([0,2] as $i) { $sens[]=['id'=>sprintf('TR%010d',3100000000+$i),'day'=>$D("-$d days"),'metric'=>'activity','value'=>$d===1&&$i===0?900:300]; $sens[]=['id'=>sprintf('TR%010d',3100000000+$i),'day'=>$D("-$d days"),'metric'=>'rumination','value'=>480]; }
$sens[]=['id'=>'TR3100000000','day'=>$D('-1 day'),'metric'=>'temp','value'=>'39,9'];
$sens[]=['id'=>'TR3100000000','day'=>'2099-01-01','metric'=>'temp','value'=>'39'];
$si=$X('rec.sensor.import',['farm'=>$farm,'source'=>'Sentetik sensör','rows'=>$sens]);
ok($si['saved']===41 && $si['problemCount']===1,'Sensör aktarımı hatalı: '.json_encode($si));
ok($X('rec.sensor.import',['farm'=>$farm,'rows'=>$sens])['saved']===41 && (int)$db->query("SELECT COUNT(*) FROM lv_sensor WHERE partner_id=".$db->quote($p))->fetchColumn()===41,'Sensör tekrar aktarımı çift yazdı');

// --- Risk ve sürü sorusu
$rk=$XG('rec.risk',['farm'=>$farm]);
$rtypes=array_column($rk['alerts'],'type');
ok(in_array('kizginlik',$rtypes,true) && in_array('ates',$rtypes,true) && !empty($rk['alerts'][0]['reasons']),'Sensör uyarıları eksik: '.json_encode($rtypes));
foreach(['TR3100000004 nerede','arınmada hangi hayvanlar var','bu hafta doğuracaklar','süt en yüksek inekler','yem kaç gün yeter','bekleyen resmi bildirim'] as $q) {
  $ans=$XG('rec.ask',['q'=>$q]); ok(($ans['answer']??$ans['text']??'')!=='','Sürü sorusu yanıtsız: '.$q);
}
$ans=$XG('rec.ask',['q'=>'arınmada hangi hayvanlar var']);
ok(str_contains(json_encode($ans,JSON_UNESCAPED_UNICODE),'3100000004'),'Arınma yanıtında hayvan yok: '.json_encode($ans,JSON_UNESCAPED_UNICODE));

// --- Mera planı
$pa=$X('rec.pasture.save',['farm'=>$farm,'name'=>'Kuzey parsel (sentetik)','points'=>[[39.920,32.850],[39.920,32.860],[39.928,32.860],[39.928,32.850]],'capacity'=>40,'restDays'=>30]);
ok($pa['area']>60 && $pa['area']<80,'Alan hesabı hatalı: '.$pa['area']);
$X('rec.pasture.save',['farm'=>$farm,'name'=>'Güney parsel (sentetik)','area'=>12,'capacity'=>30]);
$g=$X('rec.graze.start',['farm'=>$farm,'pasture'=>$pa['id'],'group'=>'Sağmal']);
ok($g['plannedEnd']!==null,'Otlatma planı tarihi yok');
fails(fn()=>$X('rec.graze.start',['farm'=>$farm,'pasture'=>$pa['id'],'group'=>'Kuru']),'Aynı merada iki otlatma',409);
$pv=$XG('rec.pasture',['farm'=>$farm]);
ok(count($pv['pastures'])===2 && ($pv['next']['name']??'')==='Güney parsel (sentetik)','Sonraki mera önerisi hatalı');

// --- Paralel: aynı bildirim anahtarı, fotoğraf sınırı, aynı dosyanın aktarımı
$res=par('report',6,$actor,['token'=>$s2,'animal'=>$cows[2],'at'=>$T('-30 minutes'),'op'=>'par-rep-1']);
ok($cnt($res,'N')===1 && $cnt($res,'R')===5 && (int)$db->query("SELECT COUNT(*) FROM lv_field_report WHERE op_key='par-rep-1'")->fetchColumn()===1,'Paralel bildirim çift açıldı: '.json_encode($res));
$res=par('photo',6,$actor,['token'=>$s1,'animal'=>$cows[3],'image'=>$jpeg()]);
ok($cnt($res,'P')===3 && (int)$db->query("SELECT COUNT(*) FROM lv_photo WHERE animal_id=".$db->quote($cows[3]))->fetchColumn()===3,'Paralel fotoğraf sınırı aşıldı: '.json_encode($res));
$prow=[]; for($i=0;$i<40;$i++) $prow[]=['tag'=>sprintf('TR%010d',3400000000+$i),'species'=>'koyun','sex'=>'dişi'];
$res=par('import',4,$actor,['farm'=>$farm2,'rows'=>$prow]);
ok((int)$db->query("SELECT COUNT(*) FROM lv_animal WHERE tag LIKE 'TR34000000%'")->fetchColumn()===40,'Paralel aktarım çift hayvan: '.json_encode($res));

// --- Şube ve bayi ayrımı
$br=['role'=>'branch','branch_id'=>'baska-sube']+$actor;
fails(fn()=>$lv->get($br,['view'=>'ext.farm.team','farm'=>$farm]),'Başka şube ekibi gördü',403);
fails(fn()=>$lv->get($br,['view'=>'ext.feed.ledger','farm'=>$farm]),'Başka şube çiftlik hesabını gördü',403);
fails(fn()=>$lv->post($br,$o(['op'=>'ext.rec.cert.issue','animal'=>$cows[1]])),'Başka şube belge düzenledi',403);
ok(count($lv->get($br,['view'=>'ext.rec.official'])['pending'])===0,'Başka şube resmî listeyi gördü');
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('ab12cd34ef56ab12cd34ef56ab12cd34','OLV2','Diğer Klinik','olv2@example.test',1,NOW(),NOW())")->execute();
$db->prepare("INSERT INTO clinic_workspace(user_id,revision,payload) VALUES ('partner:ab12cd34ef56ab12cd34ef56ab12cd34',1,?)")->execute([json_encode(['branches'=>[['id'=>'merkez','name'=>'Diğer Merkez','status'=>'Aktif']]])]);
$actor2=['partner_id'=>'ab12cd34ef56ab12cd34ef56ab12cd34']+$actor;
ok($actor2['partner_id']!==$p,'İkinci bayi oluşmadı');
fails(fn()=>$lv->get($actor2,['view'=>'ext.farm.team','farm'=>$farm]),'Başka bayi ekibi gördü',404);
fails(fn()=>$lv->get($actor2,['view'=>'ext.farm.photo','id'=>$ph[1]]),'Başka bayi fotoğraf açtı',404);
fails(fn()=>$lv->post($actor2,$o(['op'=>'ext.farm.report.decide','id'=>$r1['id'],'decision'=>'onay'])),'Başka bayi bildirime karar verdi',404);
ok(count($lv->get($actor2,['view'=>'ext.rec.official'])['pending'])===0 && count($lv->get($actor2,['view'=>'ext.farm.reports'])['reports']??[])===0,'Başka bayi listeleri dolu');

// --- Günlük bildirim: tek SMS, saat dışı gönderilmez
$noon=(new DateTimeImmutable('today 12:00',$tz))->getTimestamp(); $night=(new DateTimeImmutable('today 23:00',$tz))->getTimestamp();
ok(($farmApi->daily($night)['skipped']??'')==='saat','Gece bildirim gönderildi');
$d1=$farmApi->daily($noon); $d2=$farmApi->daily($noon);
ok(($d2['sent']??0)===0,'Günlük bildirim ikinci kez gönderildi');

// --- Pasif üye girişi kapanır; temizlik
$X('farm.team.status',['id'=>$m1['id'],'status'=>'pasif']);
fails(fn()=>$farmApi->actor($s1),'Pasif üye oturumu açık',401);
$lv->purge($p);
foreach(['lv_member','lv_member_session','lv_field_report','lv_photo','lv_feedlib','lv_ration','lv_feedmove','lv_ledger','lv_bill','lv_official','lv_cert','lv_count','lv_tag_lost','lv_sensor','lv_pasture','lv_graze'] as $t)
  ok((int)$db->query("SELECT COUNT(*) FROM $t WHERE partner_id=".$db->quote($p))->fetchColumn()===0,$t.' silinmedi');
ok(count(glob(LivestockFarm::photoDir().'/*/'.$p.'/*.img')?:[])===0,'Fotoğraf dosyaları silinmedi');
echo "çiftlik modülleri: tamam\n";
