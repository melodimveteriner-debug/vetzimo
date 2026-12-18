<?php
declare(strict_types=1);
// Büyükbaş saha güzergahı (CU6): başlangıç konumu, işletme konumunun bir kez kaydı (yetki), "bugün yapılacaklar" önerisi,
// güzergaha ekleme (tekrarsız), rota sırası, yola çıktı → yaklaştı → vardı (konumu olmayan işletmede ilk konum kaydı),
// tamamla, çiftçinin "Veteriner Hekim Çağır" talebi (tekrar anahtarı, açık çağrı engeli, ajandaya düşer, zil uyarısı, ret → güzergahtan düşer),
// çiftlik ekranında "hekim yolda" bilgisi, bayi ve şube ayrımı, eşzamanlı süreçlerde tek SMS / tek çağrı.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,Livestock,LivestockFarm,LivestockRoute,ClinicAlerts};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$o=fn(array $x)=>json_decode(json_encode($x));

// ---- alt süreçler (ortak başlama anı)
if (in_array($argv[1]??'',['depart','update','call'],true)) {
  $db=Database::connect($dsn,'root',''); $lv=new Livestock($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $a=json_decode((string)getenv('VZ_ACTOR'),true); $arg=json_decode((string)getenv('VZ_ARG')); $i=(int)$argv[2]; $out='';
  for ($k=0;$k<25;$k++) { try {
    if ($argv[1]==='depart') { $lv->post($a,(object)['op'=>'ext.route.depart','visit'=>$arg->visit,'lat'=>39.80+$i/1000,'lng'=>32.70]); $out='D'; }
    if ($argv[1]==='update') { $r=$lv->post($a,(object)['op'=>'ext.route.update','visit'=>$arg->visit,'lat'=>39.9195,'lng'=>32.8495,'roadMeters'=>300,'roadSeconds'=>60]); $out=!empty($r['approach'])?'A':'U'; }
    if ($argv[1]==='call') { $f=new LivestockFarm($db,$lv); $m=$f->actor((string)$arg->token); $r=$f->fieldPost($m,(object)['op'=>'call','text'=>'Eşzamanlı çağrı','opKey'=>$arg->op]); $out=!empty($r['duplicate'])?'R':'N'; }
    break;
  } catch (RuntimeException $e) { $out='E'.$e->getCode(); break; }
    catch (PDOException $e) { if ($db->inTransaction()) $db->rollBack(); $out='P'; usleep(random_int(20000,80000)); } }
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
(new Installer($db,dirname(__DIR__)))->install('Rota Test','05551000280','rota@example.test','Rota-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('r',32)); $work=new DealerWorkspace($db);
$l=$login->signIn('05551000280','Rota-test-secret-42','192.0.2.180',$now);
$actor=$work->actor([SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']],$now); $p=$actor['partner_id'];
$lv=new Livestock($db); $farmApi=new LivestockFarm($db,$lv);
$tz=new DateTimeZone(Livestock::TZ); $D=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d'); $today=$D('today');
$P=fn(array $b)=>$lv->post($actor,$o($b+['opKey'=>bin2hex(random_bytes(10))]));
$G=fn(array $q)=>$lv->get($actor,$q);
$X=fn(string $op,array $b)=>$P(['op'=>'ext.'.$op]+$b);
$DAY=fn(string $d='')=>$G(['view'=>'ext.route.day','day'=>$d]);

// --- Sentetik işletmeler: biri konumlu (Ankara), biri konumsuz, biri başka şubede
$fA=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Rota Süt (sentetik)','kind'=>'sut','phone'=>'05559990281','lat'=>'39.92','lng'=>'32.85'])['id'];
$fB=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Rota Ağıl (sentetik)','kind'=>'koyun'])['id'];
$fC=$P(['op'=>'farm.save','branch'=>'sube-2','name'=>'Diğer Şube Çiftliği (sentetik)','kind'=>'besi','lat'=>'39.95','lng'=>'32.90'])['id'];
$cow=$P(['op'=>'animal.save','farm'=>$fA,'species'=>'sigir','sex'=>'D','tag'=>'TR9000000281','birth'=>'2021-01-01'])['id'];

// 1) Başlangıç konumu (Türkiye dışı reddedilir)
fails(fn()=>$X('route.base',['lat'=>48.85,'lng'=>2.35]),'Türkiye dışı başlangıç kabul edildi',422);
$X('route.base',['lat'=>39.90,'lng'=>32.80,'label'=>'Klinik']);
$d=$DAY(); ok($d['base'] && abs($d['base']['lat']-39.90)<1e-6 && $d['base']['label']==='Klinik','Başlangıç konumu okunamadı');

// 2) Güzergaha ekleme tekrarsız; konumsuz işletme işaretlenir
$v1=$X('route.add',['farm'=>$fA,'day'=>$today,'purpose'=>'Gebelik muayenesi'])['id'];
ok(!empty($X('route.add',['farm'=>$fA,'day'=>$today])['duplicate']),'Aynı gün aynı işletme iki kez eklendi');
$v2=$X('route.add',['farm'=>$fB,'day'=>$today,'purpose'=>'Aşı'])['id'];
$d=$DAY(); $by=array_column($d['stops'],null,'id');
ok(count($d['stops'])===2 && $by[$v1]['located'] && !$by[$v2]['located'] && $by[$v1]['state']==='planli','Ajanda durakları yanlış');

// 3) Rota sırası kaydı
$X('route.order',['visits'=>[$v2,$v1]]);
ok(array_column($DAY()['stops'],'id')===[$v2,$v1],'Rota sırası kaydedilmedi');
fails(fn()=>$X('route.order',['visits'=>[str_repeat('a',24)]]),'Var olmayan ziyaret sıralandı',404);

// 4) "Bugün yapılacaklar" önerisi: protokol adımı olan ama ajandada olmayan işletme önerilir
$P(['op'=>'visit.save','id'=>$v1,'farm'=>$fA,'day'=>$D('+1 day'),'purpose'=>'Ertelendi']);
$P(['op'=>'herd.enroll','protocol'=>'ovsynch','start'=>$today,'animals'=>[$cow]]);
$sg=$DAY()['suggest']; ok(count($sg)===1 && $sg[0]['farm_id']===$fA && $sg[0]['count']>=1,'Bugün işi olan işletme önerilmedi: '.json_encode($sg));
$P(['op'=>'visit.save','id'=>$v1,'farm'=>$fA,'day'=>$today,'purpose'=>'Gebelik muayenesi']);
ok($DAY()['suggest']===[],'Ajandadaki işletme hâlâ öneriliyor');

// 5) İşletme konumu bir kez; personel değiştiremez, yönetici "force" ile değiştirir
$staff=$actor; $staff['role']='staff'; $staff['branch_id']='merkez';
$r=$lv->post($staff,$o(['op'=>'ext.route.locate','farm'=>$fA,'lat'=>39.0,'lng'=>33.0]));
ok($r['saved']===false && abs($r['lat']-39.92)<1e-6,'Kayıtlı konum sessizce değişti');
fails(fn()=>$lv->post($staff,$o(['op'=>'ext.route.locate','farm'=>$fA,'lat'=>39.0,'lng'=>33.0,'force'=>true])),'Personel kayıtlı konumu değiştirdi',403);
fails(fn()=>$lv->post($staff,$o(['op'=>'ext.route.locate','farm'=>$fC,'lat'=>39.0,'lng'=>33.0])),'Başka şubenin işletmesine konum yazıldı',403);

// 6) Yola çıktı → yaklaştı (tek sefer) → vardı
$res=$X('route.depart',['visit'=>$v1,'lat'=>39.80,'lng'=>32.70,'roadMeters'=>21000,'roadSeconds'=>1500]);
ok($res['dist']===21000 && $res['eta']===1560,'Yol mesafesi/süresi kullanılmadı: '.json_encode($res));
$res=$X('route.depart',['visit'=>$v1,'lat'=>39.80,'lng'=>32.70,'roadMeters'=>500,'roadSeconds'=>10]);
ok($res['dist']!==500,'Kuş uçuşundan kısa yol mesafesi kabul edildi');
$st=array_column($DAY()['stops'],null,'id')[$v1]; ok($st['state']==='yolda' && $st['status']==='yolda','Durum "yolda" olmadı');
$db->prepare('UPDATE lv_route_track SET updated_at=DATE_SUB(updated_at,INTERVAL 10 SECOND) WHERE partner_id=?')->execute([$p]);
$u=$X('route.update',['visit'=>$v1,'lat'=>39.915,'lng'=>32.845,'roadMeters'=>900,'roadSeconds'=>120]); ok($u['approach']===true,'Yaklaştı bildirimi tetiklenmedi');
$db->prepare('UPDATE lv_route_track SET updated_at=DATE_SUB(updated_at,INTERVAL 10 SECOND) WHERE partner_id=?')->execute([$p]);
$u=$X('route.update',['visit'=>$v1,'lat'=>39.918,'lng'=>32.848,'roadMeters'=>400,'roadSeconds'=>60]); ok($u['approach']===false,'Yaklaştı bildirimi ikinci kez gönderildi');
$sms=(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source_ref LIKE 'lvroute:{$v1}:%'")->fetchColumn();
ok($sms<=2,'Aynı ziyaret için fazla SMS: '.$sms);
// Konumsuz işletmede "vardım": konum bir kez kaydedilir; düşük hassasiyette kaydedilmez
ok($X('route.arrive',['visit'=>$v2,'lat'=>39.70,'lng'=>32.60,'accuracy'=>500])['located']===false,'Düşük hassasiyetli konum kaydedildi');
ok($X('route.arrive',['visit'=>$v2,'lat'=>39.70,'lng'=>32.60,'accuracy'=>12])['located']===true,'Varışta işletme konumu kaydedilmedi');
ok($X('route.arrive',['visit'=>$v2,'lat'=>39.10,'lng'=>32.10,'accuracy'=>5])['located']===false,'Kayıtlı işletme konumu varışta değişti');
$st=array_column($DAY()['stops'],null,'id')[$v2]; ok($st['state']==='vardi' && $st['located'] && abs($st['lat']-39.70)<1e-6,'Varış durumu / konum yanlış');
$X('route.done',['visit'=>$v2,'summary'=>'Aşı yapıldı']);
ok(array_column($DAY()['stops'],null,'id')[$v2]['state']==='tamam','Ziyaret tamamlanmadı');
fails(fn()=>$X('route.depart',['visit'=>$v2,'lat'=>39.8,'lng'=>32.7]),'Tamamlanan ziyarete yola çıkıldı',409);

// 7) Çiftçi: Veteriner Hekim Çağır
$m=$X('farm.team.save',['farm'=>$fA,'name'=>'Sentetik Sahip','phone'=>'05559990282','role'=>'sahip','invite'=>true]);
$tok=$farmApi->auth($o(['op'=>'invite.accept','invite'=>substr($m['invite'],11),'pin'=>'739164']),'192.0.2.181',$login,time())['session'];
$FP=fn(array $b)=>$farmApi->fieldPost($farmApi->actor($tok),$o($b+['opKey'=>bin2hex(random_bytes(10))]));
$FG=fn(array $q)=>$farmApi->fieldGet($farmApi->actor($tok),$q);
$home=$FG(['view'=>'home']);
ok(!isset($home['reportKinds']['cagri']),'Çağrı türü normal bildirim listesinde');
ok($home['route']['road']['vet']!=='' && $home['route']['road']['arrived']===false && $home['route']['road']['approaching']===true,'Çiftlik ekranında "hekim yolda" görünmüyor: '.json_encode($home['route']));
fails(fn()=>$FP(['op'=>'report','kind'=>'cagri','at'=>date('Y-m-d H:i'),'text'=>'x']),'Çağrı normal bildirimle açıldı',422);
fails(fn()=>$FP(['op'=>'call','text'=>'']),'Boş çağrı kabul edildi',422);
$X('route.done',['visit'=>$v1]);
$c=$FP(['op'=>'call','text'=>'İki inekte ateş','urgent'=>true,'animal'=>$cow]);
ok(!empty($c['visit']) && $c['day']===$today,'Çağrı ajandaya düşmedi');
fails(fn()=>$FP(['op'=>'call','text'=>'Tekrar']),'Açık çağrı varken ikinci çağrı açıldı',409);
$st=array_column($DAY()['stops'],null,'id')[$c['visit']];
ok($st['source']==='cagri' && $st['urgent']===true && str_contains($st['purpose'],'ACİL') && str_contains($st['purpose'],'TR9000000281'),'Çağrı durağı yanlış: '.json_encode($st));
$al=array_values(array_filter((new ClinicAlerts($db))->list($actor,time())['items'],fn($x)=>$x['kind']==='lvcall'));
ok(count($al)===1 && $al[0]['tone']==='danger' && str_contains($al[0]['title'],'Rota Süt'),'Acil çağrı zil uyarısı yok');
ok(count(array_filter((new LivestockRoute($db,$lv))->alerts(['partner_id'=>$p,'role'=>'staff','branch_id'=>'sube-2'],time()),fn($x)=>$x['kind']==='lvcall'))===0,'Çağrı başka şubeye sızdı');
ok(($FG(['view'=>'home'])['route']['call']['urgent'] ?? false)===true,'Çiftlik ekranında açık çağrı görünmüyor');
// Ret: güzergahtan düşer
$rep=$db->query("SELECT id FROM lv_field_report WHERE partner_id='$p' AND kind='cagri'")->fetchColumn();
fails(fn()=>$X('farm.report.decide',['id'=>$rep,'decision'=>'red']),'Gerekçesiz ret kabul edildi',422);
$X('farm.report.decide',['id'=>$rep,'decision'=>'red','note'=>'Telefonda çözüldü']);
ok(!isset(array_column($DAY()['stops'],null,'id')[$c['visit']]),'Reddedilen çağrı güzergahta kaldı');
ok(array_filter((new ClinicAlerts($db))->list($actor,time())['items'],fn($x)=>$x['kind']==='lvcall')===[],'Reddedilen çağrı zilde kaldı');

// 8) Bayi ayrımı: başka bayi bu ziyarete erişemez
$actor2=['partner_id'=>'ab12cd34ef56ab12cd34ef56ab12cd34']+$actor;
fails(fn()=>$lv->post($actor2,$o(['op'=>'ext.route.depart','visit'=>$v1,'lat'=>39.8,'lng'=>32.7])),'Başka bayi ziyarete yola çıktı',404);
ok($lv->get($actor2,['view'=>'ext.route.day'])['stops']===[],'Başka bayinin ajandası sızdı');

// 9) Eşzamanlı: 8 süreç aynı ziyarete "yola çıktı" → tek "yola çıktı" SMS'i; 8 süreç güncelleme → tek "yaklaştı";
//    8 süreç aynı tekrar anahtarıyla çağrı → tek çağrı
$v3=$X('route.add',['farm'=>$fA,'day'=>$today,'purpose'=>'Eşzamanlı deneme'])['id'];
$r=par('depart',8,$actor,['visit'=>$v3]); ok($cnt($r,'D')===8,'Eşzamanlı yola çıkış başarısız: '.implode(',',$r));
$dep=(int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE source_ref LIKE 'lvroute:{$v3}:depart:%'")->fetchColumn();
$track=$db->query("SELECT depart_sent,approach_sent FROM lv_route_track WHERE partner_id='$p' AND visit_id='$v3'")->fetch();
ok((int)$track['depart_sent']===1 && $dep<=2,'Yola çıktı bildirimi tekrarlandı: '.$dep);
$db->prepare('UPDATE lv_route_track SET updated_at=DATE_SUB(updated_at,INTERVAL 10 SECOND) WHERE partner_id=?')->execute([$p]);
$r=par('update',8,$actor,['visit'=>$v3]); ok($cnt($r,'A')===1,'Yaklaştı bildirimi tekil değil: '.implode(',',$r));
$X('route.done',['visit'=>$v3]);
$op=bin2hex(random_bytes(10));
$r=par('call',8,$actor,['token'=>$tok,'op'=>$op]);
ok($cnt($r,'N')===1 && $cnt($r,'R')+$cnt($r,'E409')===7,'Eşzamanlı çağrıda çift kayıt: '.implode(',',$r));
ok((int)$db->query("SELECT COUNT(*) FROM lv_visit WHERE partner_id='$p' AND source='cagri' AND status='planli'")->fetchColumn()===1,'Eşzamanlı çağrı iki ziyaret açtı');

// 10) Bayi silinince güzergah kayıtları da silinir
$lv->purge($p);
ok((int)$db->query("SELECT COUNT(*) FROM lv_route_track WHERE partner_id='$p'")->fetchColumn()===0 && (int)$db->query("SELECT COUNT(*) FROM lv_vet_base WHERE partner_id='$p'")->fetchColumn()===0,'Bayi silinince güzergah kayıtları kaldı');

echo "tamam (başlangıç, ajanda, öneri, konum bir kez, yola çıktı/yaklaştı/vardı, hekim çağır, şube/bayi ayrımı, 24 eşzamanlı süreç)\n";
