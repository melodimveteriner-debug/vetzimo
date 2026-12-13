<?php
declare(strict_types=1);
// Büyükbaş kabul testleri (PDF bölüm 18): küpe geçmişi, ayrı durum boyutları, şube erişimi, plan stok düşürmez, tekrar gönderim tek kayıt
// (6 eşzamanlı işlemle), iki ürün ayrı süt/et arınması ve en geç bitiş, bilinmeyen arınma sıfır sayılmaz, iptal denetim izi, toplu işlem
// anlık listesi, ikiz doğum, ADG sıfıra bölme yok, tank ayrı, lab karantina, geri çağrılan/SKT geçen parti, protokol sürümü, rapor paydası.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,Livestock,ClinicAccess};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Büyükbaş Test','05551000140','lv@example.test','Lv-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('c',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000140','Lv-test-secret-42','192.0.2.140',$now));
$actor=$work->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$tz=new DateTimeZone('Europe/Istanbul'); $T=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d H:i:s');
$day=(new DateTimeImmutable('today',$tz))->format('Y-m-d'); $past=(new DateTimeImmutable('-10 days',$tz))->format('Y-m-d'); $future=(new DateTimeImmutable('+300 days',$tz))->format('Y-m-d');
$save(function($s) use($day,$past,$future){
  $s->products=[(object)['id'=>'oksi','branch'=>'merkez','name'=>'Oksitetrasiklin LA 100 ml','sku'=>'OX','barcode'=>'','category'=>'İlaç','track'=>'Evet','stock'=>'0','min'=>'0','price'=>'300','unit'=>'Şişe'],
                (object)['id'=>'peni','branch'=>'merkez','name'=>'Penisilin-Streptomisin','sku'=>'PS','barcode'=>'','category'=>'İlaç','track'=>'Evet','stock'=>'0','min'=>'0','price'=>'200','unit'=>'Şişe'],
                (object)['id'=>'asi','branch'=>'merkez','name'=>'Şap aşısı (sentetik test)','sku'=>'SA','barcode'=>'','category'=>'Aşı','track'=>'Evet','stock'=>'0','min'=>'0','price'=>'50','unit'=>'Doz']];
  $s->stockLots=[]; $s->stockMoves=[];
  foreach([['L-OX1','oksi',$future,10],['L-OXOLD','oksi',$past,5],['L-PS1','peni',$future,10],['L-ASI','asi',$future,40],['L-ASI-R','asi',$future,20]] as [$id,$p,$exp,$q]) {
    $s->stockLots[]=(object)['id'=>$id,'branch'=>'merkez','product'=>$p,'received'=>(string)$q,'remaining'=>(string)$q,'expiry'=>$exp,'serial'=>'S-'.$id,'supplier'=>'','supplierName'=>'Depo','buy'=>'10','sell'=>'20','date'=>$day,'reason'=>'Alış'];
    $s->stockMoves[]=(object)['id'=>'m-'.$id,'branch'=>'merkez','product'=>$p,'lot'=>$id,'date'=>$day,'delta'=>(string)$q,'reason'=>'Alış','source'=>'Manuel giriş','balance'=>(string)$q];
  }
  $s->products[0]->stock='15'; $s->products[1]->stock='10'; $s->products[2]->stock='60';
});
$lv=new Livestock($db);
$op=fn()=>bin2hex(random_bytes(10));
$lot=function(string $id) use($work,$dealer,$now){ foreach($work->read($dealer,$now)['state']->stockLots as $l) if($l->id===$id) return (int)$l->remaining; return -1; };
$stock=function(string $id) use($work,$dealer,$now){ foreach($work->read($dealer,$now)['state']->products as $p) if($p->id===$id) return (int)$p->stock; return -1; };
$P=fn(array $b)=>$lv->post($actor,json_decode(json_encode($b)));
$G=fn(array $q)=>$lv->get($actor,$q);

// Paket: büyükbaş yalnız açıkça satın alınmışsa açık; pet kapalı + büyükbaş açık paket mümkün
ok(ClinicAccess::feature(['role'=>'dealer'],'livestock'),'Paketsiz kurulumda büyükbaş kapalı');
ok(!ClinicAccess::feature(['role'=>'dealer','packageFeatures'=>['inbox'=>true]],'livestock'),'Eski pakette büyükbaş açık');
ok(ClinicAccess::feature(['role'=>'dealer','packageFeatures'=>['livestock'=>true,'petClinic'=>false]],'livestock') && !ClinicAccess::feature(['role'=>'dealer','packageFeatures'=>['livestock'=>true,'petClinic'=>false]],'petClinic'),'Yalnız büyükbaş paketi hatalı');
ok(ClinicAccess::feature(['role'=>'dealer','packageFeatures'=>['livestock'=>false,'petClinic'=>false]],'petClinic'),'İki alan birden kapandı (boş panel)');
$cat=(new VetNet\Cpanel\Commerce($db))->catalog();
ok(($cat['buyukbas']['capabilities']['petClinic'] ?? null)===false && ($cat['buyukbas']['capabilities']['livestock'] ?? null)===true,'Büyükbaş paketi kurulmadı');
ok(($cat['pet-buyukbas']['capabilities']['petClinic'] ?? null)===true && ($cat['pet-buyukbas']['capabilities']['livestock'] ?? null)===true,'Karma paket kurulmadı');

$farm=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Yeşilova Süt Çiftliği (sentetik)','kind'=>'sut','ownerName'=>'Test Yetiştirici','phone'=>'05550000000'])['id'];
$cow=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>'TR 0000 1001','breed'=>'Holstein','birth'=>'2021-03-01','group'=>'Sağmal-1'])['id'];
// 1) Küpe değişimi geçmişi korur, eski küpeyle arama aynı hayvanı bulur
$case1=$P(['op'=>'case.open','animal'=>$cow,'complaint'=>'İştahsızlık, süt düşüşü','sys'=>'metabolik'])['id'];
$P(['op'=>'animal.tag','id'=>$cow,'kind'=>'tag','value'=>'TR00001999','reason'=>'Küpe düştü, yenisi takıldı']);
$hits=$G(['view'=>'animals','q'=>'TR00001001'])['animals'];
ok(count($hits)===1 && $hits[0]['id']===$cow && $hits[0]['tag']==='TR00001999','Eski küpe ile arama aynı hayvanı bulmadı');
$card=$G(['view'=>'animal','id'=>$cow]); ok(count($card['tags'])===1 && count($card['cases'])===1,'Küpe değişiminde geçmiş kayboldu');
fails(fn()=>$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','tag'=>'TR00001999']),'Aynı küpe iki hayvana verildi',409);
// 3) Başka şubenin kullanıcısı işletmeye/hayvana ID ile erişemez
$other=['role'=>'branch','branch_id'=>'baska-sube']+$actor;
fails(fn()=>$lv->get($other,['view'=>'animal','id'=>$cow]),'Başka şube hayvan kartını açtı',403);
fails(fn()=>$lv->post($other,json_decode(json_encode(['op'=>'case.open','animal'=>$cow,'complaint'=>'x']))),'Başka şube vakaya yazdı',403);
ok($lv->get($other,['view'=>'animals'])['total']===0,'Başka şube hayvan listesini gördü');
// 2) Gebe + sağmal + tedavide aynı anda
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$cow,'kind'=>'calving','at'=>$T('-120 days'),'ease'=>1,'calves'=>[['sex'=>'E','tag'=>'TR00002001']]]);
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$cow,'kind'=>'insemination','at'=>$T('-60 days'),'bull'=>'Boğa-X (sentetik)','straw'=>'STR-1']);
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$cow,'kind'=>'pregcheck','at'=>$T('-25 days'),'result'=>'gebe','method'=>'ultrason']);
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$cow,'kind'=>'milk','at'=>$T('-2 days'),'liters'=>28.5,'source'=>'manuel']);
// 4) Planlanan doz stok düşürmez
$s0=$lot('L-OX1');
$plan=$P(['op'=>'plan.save','animal'=>$cow,'case'=>$case1,'product'=>'oksi','productName'=>'Oksitetrasiklin LA 100 ml','route'=>'IM','dose'=>'20 mg/kg','qtyEach'=>1,'doses'=>3,'everyH'=>48,'starts'=>$T('-1 hours')])['id'];
ok($lot('L-OX1')===$s0,'Plan stok düşürdü');
$card=$G(['view'=>'animal','id'=>$cow]);
ok($card['repro']['pregnant'] && $card['health']['openCases']===1 && $card['repro']['lastCalving']!==null,'Gebe/sağmal/tedavi aynı anda görünmüyor');
// 8) Kuralsız ve süre girilmemiş uygulama: bilinmeyen arınma sıfır sayılmaz, süt ve kesim engellenir
$k=$op();
$r=$P(['op'=>'admin.record','opKey'=>$k,'animal'=>$cow,'plan'=>$plan,'lot'=>'L-OX1','at'=>$T('-30 minutes')]);
ok($r['withdrawal']['milk']['active'] && $r['withdrawal']['milk']['until']===null && $r['withdrawal']['milk']['unknown'],'Bilinmeyen arınma aktif kısıt değil');
fails(fn()=>$P(['op'=>'event.add','opKey'=>bin2hex(random_bytes(8)),'animal'=>$cow,'kind'=>'milk','at'=>$T('now'),'liters'=>20]),'Arınmadaki süt tanka eklendi',409);
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$cow,'kind'=>'milk','at'=>$T('now'),'liters'=>20,'discard'=>true]);
fails(fn()=>$P(['op'=>'animal.status','id'=>$cow,'status'=>'kesim','at'=>$T('now')]),'Arınmada kesime sevk edildi',409);
// 5) Aynı işlem 3 kez → tek uygulama, tek stok düşümü; ayrıca 6 eşzamanlı aynı anahtar
ok($lot('L-OX1')===$s0-1,'Uygulama stoktan düşmedi');
for($i=0;$i<2;$i++) ok(($P(['op'=>'admin.record','opKey'=>$k,'animal'=>$cow,'plan'=>$plan,'lot'=>'L-OX1','at'=>$T('-30 minutes')])['duplicate'] ?? false)===true,'Tekrar gönderim yeni kayıt açtı');
ok($lot('L-OX1')===$s0-1,'Tekrar gönderim stok düşürdü');
$P(['op'=>'admin.void','id'=>$r['id'],'reason'=>'Test: eşzamanlı deneme için geri alındı']);
ok($lot('L-OX1')===$s0,'İptal stoğu geri eklemedi');
$script=__DIR__.'/livestock-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DealerWorkspace,SessionRepository,Livestock};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new DealerWorkspace($db); [$t,$d,$key,$animal,$plan,$at]=array_slice($argv,1);
$a=$w->actor([SessionRepository::SESSION_COOKIE=>$t,SessionRepository::DEVICE_COOKIE=>$d],time());
for($k=0;$k<25;$k++){ try{ $r=(new Livestock($db))->post($a,(object)["op"=>"admin.record","opKey"=>$key,"animal"=>$animal,"plan"=>$plan,"lot"=>"L-OX1","at"=>$at,"device"=>"cihaz-".getmypid()]); echo empty($r["duplicate"])?"yeni":"tekrar"; exit(0);} catch(Throwable $e){ if($db->inTransaction()) $db->rollBack(); usleep(random_int(20000,90000)); } } echo "mesgul";');
$l=$login->signIn('05551000140','Lv-test-secret-42','192.0.2.141',$now); $k2=$op(); $procs=[]; $out=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$l['token'],$l['device'],$k2,$cow,$plan,$T('-20 minutes')],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res=[]; foreach($procs as $i=>$p){ $res[]=stream_get_contents($out[$i]); proc_close($p); }
// 6 farklı anahtar aynı anda farklı hayvanlara: stok tam 6 düşmeli
$herd=[]; for($i=0;$i<6;$i++) $herd[]=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>'TR0007700'.$i,'birth'=>'2022-01-01','group'=>'Sağmal-1'])['id'];
$before=$lot('L-OX1'); $procs=[]; $out=[];
foreach($herd as $i=>$h){ $pl=$P(['op'=>'plan.save','animal'=>$h,'productName'=>'Oksitetrasiklin LA 100 ml','product'=>'oksi','route'=>'IM','dose'=>'20 mg/kg','qtyEach'=>1,'doses'=>1,'everyH'=>24,'starts'=>$T('-2 hours')])['id'];
  $procs[$i]=proc_open([PHP_BINARY,$script,$l['token'],$l['device'],$op(),$h,$pl,$T('-10 minutes')],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res2=[]; foreach($procs as $i=>$p){ $res2[]=stream_get_contents($out[$i]); proc_close($p); }
unlink($script);
ok(count(array_filter($res,fn($x)=>$x==='yeni'))===1 && !in_array('mesgul',$res,true),'Eşzamanlı aynı işlemde tek kayıt yok: '.implode(',',$res));
ok(count(array_filter($res2,fn($x)=>$x==='yeni'))===6 && $lot('L-OX1')===$before-6,'Eşzamanlı 6 uygulamada stok tutarsız: '.implode(',',$res2).' '.$lot('L-OX1'));
ok((int)$db->query("SELECT COUNT(*) FROM lv_admin WHERE op_key=".$db->quote($k2))->fetchColumn()===1,'Aynı anahtar birden çok satır');
ok($stock('oksi')===array_sum([$lot('L-OX1'),$lot('L-OXOLD')]),'Ürün stoğu parti toplamıyla tutarsız');
// 6) İki ürün: ayrı süt/et, en geç bitiş (PDF örneği: A 72 sa, B 120 sa, bir gün arayla)
$c2=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>'TR00004001','birth'=>'2020-05-05'])['id'];
$P(['op'=>'rule.save','product'=>'oksi','species'=>'sigir','route'=>'IM','milkH'=>72,'meatH'=>28*24,'source'=>'Prospektüs (sentetik test değeri)']);
$P(['op'=>'rule.save','product'=>'peni','species'=>'sigir','route'=>'IM','milkH'=>120,'meatH'=>14*24,'source'=>'Prospektüs (sentetik test değeri)']);
$a1=$T('-1 days'); $a2=$T('now -5 minutes');
$P(['op'=>'admin.record','opKey'=>$op(),'animal'=>$c2,'product'=>'oksi','productName'=>'Oksitetrasiklin LA 100 ml','route'=>'IM','qty'=>1,'lot'=>'L-OX1','at'=>$a1]);
$w=$P(['op'=>'admin.record','opKey'=>$op(),'animal'=>$c2,'product'=>'peni','productName'=>'Penisilin-Streptomisin','route'=>'IM','qty'=>1,'lot'=>'L-PS1','at'=>$a2])['withdrawal'];
$exp=fn($at,$h)=>(new DateTimeImmutable($at,$tz))->modify("+$h hours")->format('Y-m-d H:i:s');
ok($w['milk']['until']===$exp($a2,120),'Süt arınması en geç bitiş değil');
ok($w['meat']['until']===$exp($a1,28*24),'Et arınması süt ile karıştı');
// 7) Ek doz arınmayı uzatır
$w7=$P(['op'=>'admin.record','opKey'=>$op(),'animal'=>$c2,'product'=>'oksi','productName'=>'Oksitetrasiklin LA 100 ml','route'=>'IM','qty'=>1,'lot'=>'L-OX1','at'=>$T('now')])['withdrawal'];
ok($w7['meat']['until']>$w['meat']['until'],'Ek doz et arınmasını güncellemedi');
// 9) Arınmayı değiştiren iptal: denetim izi
$last=$db->query("SELECT id FROM lv_admin WHERE animal_id=".$db->quote($c2)." AND voided=0 ORDER BY at DESC LIMIT 1")->fetchColumn();
$v=$P(['op'=>'admin.void','id'=>$last,'reason'=>'Yanlış hayvana girildi']);
ok($v['withdrawalChanged']===true,'İptalin arınmayı değiştirdiği algılanmadı');
ok((int)$db->query("SELECT COUNT(*) FROM lv_audit WHERE action='admin.void' AND detail LIKE '%arınma değişti%'")->fetchColumn()>=1,'İptal denetim izi yok');
fails(fn()=>$P(['op'=>'release','animal'=>$c2,'kind'=>'milk','reason'=>'Erken']),'Süre dolmadan testsiz serbest bırakıldı',422);
// 18) SKT geçen ve geri çağrılan parti seçilemez; geri çağırma hayvan listesi
fails(fn()=>$P(['op'=>'admin.record','opKey'=>bin2hex(random_bytes(8)),'animal'=>$c2,'product'=>'oksi','productName'=>'Oksitetrasiklin','route'=>'IM','qty'=>1,'lot'=>'L-OXOLD','at'=>$T('now')]),'SKT geçen parti kullanıldı',422);
// 10, 11) Toplu aşı: anlık liste, işaretli hayvan onaysız atlanır, sonradan gelen etkilenmez
$P(['op'=>'rule.save','product'=>'asi','species'=>'sigir','route'=>'SC','milkH'=>0,'meatH'=>21*24,'source'=>'Prospektüs (sentetik test değeri)']);
$b=$P(['op'=>'batch.create','farm'=>$farm,'title'=>'Şap aşısı – Sağmal-1','product'=>'asi','productName'=>'Şap aşısı (sentetik test)','route'=>'SC','dose'=>'2 ml','qtyEach'=>1,'lot'=>'L-ASI','criteria'=>['group'=>'Sağmal-1','species'=>'sigir'],'boosterDays'=>30]);
$late=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>'TR00005001','birth'=>'2022-02-02','group'=>'Sağmal-1'])['id'];
$snap=$G(['view'=>'batch','id'=>$b['id']])['batch']['snapshot'];
ok(!in_array($late,array_column($snap,'id'),true) && count($snap)===7,'Sonradan eklenen hayvan anlık listeye girdi');
$excluded=$herd[0]; $asi0=$lot('L-ASI');
$items=[]; foreach($snap as $x) if($x['id']!==$excluded) $items[]=['animal'=>$x['id'],'opKey'=>bin2hex(random_bytes(8)),'at'=>$T('now')];
$items[]=['animal'=>$late,'opKey'=>bin2hex(random_bytes(8)),'at'=>$T('now')];
$res=$P(['op'=>'batch.apply','id'=>$b['id'],'items'=>$items]);
$flagged=count(array_filter($snap,fn($x)=>$x['flags'] && $x['id']!==$excluded));
ok(count($res['done'])===6-$flagged && count($res['errors'])===$flagged+1,'Toplu uygulama sonucu yanlış: '.count($res['done']).'/'.count($res['errors']));
ok($lot('L-ASI')===$asi0-count($res['done']),'Toplu stok = bireysel toplam değil');
ok(!$db->query("SELECT 1 FROM lv_admin WHERE batch_id=".$db->quote($b['id'])." AND animal_id IN (".$db->quote($excluded).",".$db->quote($late).")")->fetchColumn(),'Hariç/sonradan gelen hayvana uygulama yazıldı');
$again=$P(['op'=>'batch.apply','id'=>$b['id'],'items'=>$items]);
ok($lot('L-ASI')===$asi0-count($res['done']) && count(array_filter($again['done'],fn($d)=>!empty($d['duplicate'])))===count($res['done']),'Toplu yeniden eşitleme stoğu iki kez düştü');
$P(['op'=>'lot.recall','lot'=>'L-ASI','reason'=>'Üretici geri çağırması (sentetik)']);
$rc=$G(['view'=>'recall','lot'=>'L-ASI']); ok(count($rc['animals'])===count($res['done']),'Geri çağırma hayvan listesi eksik');
fails(fn()=>$P(['op'=>'admin.record','opKey'=>bin2hex(random_bytes(8)),'animal'=>$herd[0],'product'=>'asi','productName'=>'Şap aşısı','route'=>'SC','qty'=>1,'lot'=>'L-ASI','at'=>$T('now')]),'Geri çağrılan parti seçildi',422);
$cl=$P(['op'=>'batch.close','id'=>$b['id']]); ok($cl['boosters']===count($res['done']),'Rapel yalnız uygulananlara açılmadı');
// 14) İkiz doğum: 2 ayrı hayvan, tek doğum olayı
$dam=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'keci','sex'=>'D','tag'=>'TR00006001','birth'=>'2021-01-01'])['id'];
$tw=$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$dam,'kind'=>'calving','at'=>$T('-1 hours'),'ease'=>2,'calves'=>[['sex'=>'D','weight'=>3.1],['sex'=>'E','weight'=>3.4]]]);
ok(count($tw['calves'])===2 && $tw['calves'][0]['id']!==$tw['calves'][1]['id'],'İkizler ayrı hayvan değil');
ok((int)$db->query("SELECT COUNT(*) FROM lv_event WHERE kind='calving' AND animal_id=".$db->quote($dam))->fetchColumn()===1,'İkiz doğum tek olay değil');
ok(count($G(['view'=>'animal','id'=>$dam])['calves'])===2,'Anne kartında yavrular yok');
// 15) ADG: aynı gün ve ters tarih bölme yapmaz
$st=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'E','tag'=>'TR00007001','birth'=>'2024-01-01','group'=>'Besi'])['id'];
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$st,'kind'=>'weight','at'=>$T('today -30 days 08:00'),'kg'=>300]);
$g=$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$st,'kind'=>'weight','at'=>$T('today 00:10'),'kg'=>345]); ok(abs($g['adg']-1.5)<0.001,'ADG hatalı: '.json_encode($g['adg']));
$g=$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$st,'kind'=>'weight','at'=>$T('today 00:20'),'kg'=>346]); ok($g['adg']===null,'Aynı gün tartımda bölme yapıldı');
$g=$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$st,'kind'=>'weight','at'=>$T('-40 days'),'kg'=>290]); ok(!isset($g['adg']) || $g['adg']===null,'Ters tarihli tartımda bölme yapıldı');
// 16) Tank toplamı bireysel verim olarak raporlanmaz; 20) rapor paydası
$P(['op'=>'tank.save','farm'=>$farm,'day'=>$day,'session'=>'gun','liters'=>1200]);
fails(fn()=>$P(['op'=>'tank.save','farm'=>$farm,'day'=>$day,'session'=>'gun','liters'=>1100]),'Aynı tank kaydı iki kez',409);
$rep=$G(['view'=>'reports','from'=>(new DateTimeImmutable('-200 days',$tz))->format('Y-m-d'),'to'=>$day]);
ok($rep['milk']['tankLiters']==1200.0 && $rep['milk']['liters']<100,'Tank sütü hayvan sütüne karıştı');
ok($rep['population']>0 && $rep['animalDays']>0 && isset($rep['incidence']['note'],$rep['prevalence']['population'],$rep['missing']['population']),'Raporda payda/eksik veri yok');
// 17) Lab uyuşmazlığı karantina
$lab=$P(['op'=>'lab.save','animal'=>$cow,'sample'=>'Süt','test'=>'Mikrobiyolojik kültür + antibiyogram','taken'=>$T('-1 days')])['id'];
$q=$P(['op'=>'lab.result','id'=>$lab,'reportedTag'=>'TR09999999','items'=>[['name'=>'Etken','value'=>'S. aureus','unit'=>'']]]);
ok($q['status']==='karantina','Küpe uyuşmazlığı karantinaya girmedi');
$lab2=$P(['op'=>'lab.save','animal'=>$cow,'sample'=>'Kan','test'=>'BHBA','taken'=>$T('-1 days')])['id'];
ok($P(['op'=>'lab.result','id'=>$lab2,'reportedTag'=>'TR00001001','items'=>[['name'=>'BHBA','value'=>'1.4','unit'=>'mmol/L']]])['status']==='dogrulandi','Eski küpeli doğru sonuç karantinaya girdi');
ok($P(['op'=>'lab.result','id'=>$lab2,'items'=>[['name'=>'BHBA','value'=>'1.4','unit'=>'']]])['status']==='karantina','Birimsiz sonuç karantinaya girmedi');
// 19) Protokol değişikliği geçmişi değiştirmez
$pv=$db->query("SELECT plan_version FROM lv_admin WHERE plan_id=".$db->quote($plan)." AND voided=0 LIMIT 1")->fetchColumn();
$P(['op'=>'plan.save','id'=>$plan,'animal'=>$cow,'product'=>'oksi','productName'=>'Oksitetrasiklin LA 100 ml','route'=>'IM','dose'=>'10 mg/kg','qtyEach'=>1,'doses'=>4,'everyH'=>24,'starts'=>$T('-1 hours')]);
ok((int)$db->query("SELECT plan_version FROM lv_admin WHERE plan_id=".$db->quote($plan)." AND voided=0 LIMIT 1")->fetchColumn()===(int)$pv && (int)$db->query("SELECT version FROM lv_plan WHERE id=".$db->quote($plan))->fetchColumn()===(int)$pv+1,'Protokol sürümü geçmişi değiştirdi');
// Vaka kapanınca arınma kalkmaz
$cc=$P(['op'=>'case.close','id'=>$case1,'outcome'=>'iyilesti','at'=>$T('now')]); ok($cc['withdrawal']['milk']['active'],'Vaka kapanınca arınma kalktı');
// Özet ekranı ve dışa aktarım
$sum=$G(['view'=>'summary']); ok(count($sum['withdrawals'])>=2 && isset($sum['alerts']),'Özet arınmadaki hayvanları göstermedi');
$ex=$G(['view'=>'export']); ok(count($ex['data']['animals'])>=10 && count($ex['data']['tagHistory'])===1,'Dışa aktarım eksik');
// Sahte işlem anahtarı ve geçersiz tarih
fails(fn()=>$P(['op'=>'event.add','opKey'=>'x','animal'=>$cow,'kind'=>'note','at'=>$T('now'),'text'=>'a']),'Kısa işlem anahtarı kabul edildi',422);
fails(fn()=>$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$cow,'kind'=>'note','at'=>'2099-01-01 10:00','text'=>'a']),'İleri tarih kabul edildi',422);
// Sünger / CIDR: takma → çıkarma günü, çift takma engeli, tekrarlanan işlem tek kayıt, gecikme, çıkarma → kızgınlık penceresi, toplu takma (gebe/erkek atlanır)
$flock=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Sentetik Ağıl','kind'=>'koyun','ownerName'=>'Test Çoban'])['id'];
$ewes=[]; for($i=0;$i<6;$i++) $ewes[]=$P(['op'=>'animal.save','farm'=>$flock,'species'=>'koyun','sex'=>$i===5?'E':'D','tag'=>'TR0008800'.$i,'birth'=>'2022-02-01'])['id'];
$sk=$op(); $s1=$P(['op'=>'event.add','opKey'=>$sk,'animal'=>$ewes[0],'kind'=>'sync_in','at'=>$T('-14 days'),'device'=>'sunger','days'=>12,'ecg'=>true]);
ok(($P(['op'=>'event.add','opKey'=>$sk,'animal'=>$ewes[0],'kind'=>'sync_in','at'=>$T('-14 days'),'device'=>'sunger','days'=>12])['duplicate'] ?? false)===true,'Tekrar gönderilen sünger kaydı çift oluştu');
fails(fn()=>$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ewes[0],'kind'=>'sync_in','at'=>$T('-1 days')]),'Takılı süngere ikinci sünger takıldı',409);
fails(fn()=>$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ewes[5],'kind'=>'sync_in','at'=>$T('-1 days')]),'Erkeğe sünger takıldı',422);
fails(fn()=>$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ewes[1],'kind'=>'sync_out','at'=>$T('-1 days')]),'Süngersiz hayvana çıkarma girildi',409);
$rs=$G(['view'=>'animal','id'=>$ewes[0]])['repro']; ok($rs['state']==='sungerli' && $rs['sync']['due']===(new DateTimeImmutable('-2 days',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d'),'Çıkarma günü hesaplanmadı: '.json_encode($rs['sync']));
$sm=$G(['view'=>'summary']); ok((bool)array_filter($sm['alerts'],fn($x)=>str_contains($x['text'],'sünger')) && count($sm['sync'])>=1 && $sm['sync'][0]['syncLate'],'Geciken sünger uyarısı yok');
fails(fn()=>$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ewes[0],'kind'=>'sync_out','at'=>$T('-20 days')]),'Takmadan önceki tarihle çıkarma kabul edildi',422);
$o=$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ewes[0],'kind'=>'sync_out','at'=>$T('-1 hours'),'outcome'=>'cikarildi','ecgIu'=>400]);
$rs=$G(['view'=>'animal','id'=>$ewes[0]])['repro']; ok($rs['sync']===null && $rs['state']==='kizginlik' && $rs['heatWindow']!==null,'Çıkarma sonrası kızgınlık penceresi yok');
$ev=$db->query("SELECT data FROM lv_event WHERE id=".$db->quote($o['id']))->fetchColumn(); ok((json_decode($ev,true)["lateDays"] ?? 0)>=1,"Gecikme günü kaydedilmedi: ".$ev);
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ewes[1],'kind'=>'insemination','at'=>$T('-60 days'),'method'=>'dogal','bull'=>'Koç-1']);
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ewes[1],'kind'=>'pregcheck','at'=>$T('-20 days'),'result'=>'gebe']);
$bk=$op(); $bulk=$P(['op'=>'sync.bulk','opKey'=>$bk,'kind'=>'sync_in','animals'=>[$ewes[2],$ewes[3],$ewes[4],$ewes[5]],'at'=>$T('-2 days'),'product'=>'Sünger (sentetik)']);
ok($bulk['done']===3 && count($bulk['skipped'])===1,'Toplu sünger sonucu hatalı: '.json_encode($bulk));
$again=$P(['op'=>'sync.bulk','opKey'=>$bk,'kind'=>'sync_in','animals'=>[$ewes[2],$ewes[3],$ewes[4],$ewes[5]],'at'=>$T('-2 days')]);
ok((int)$db->query("SELECT COUNT(*) FROM lv_event WHERE kind='sync_in' AND voided=0 AND animal_id IN (".implode(',',array_map([$db,'quote'],array_slice($ewes,2,3))).")")->fetchColumn()===3,'Toplu sünger tekrarında çift kayıt');
ok($G(['view'=>'repro'])['sync'] && count(array_filter($G(['view'=>'repro'])['sync'],fn($r)=>!empty($r['sync'])))===3,'Üreme panosunda takılı sünger listesi hatalı');
$out=$P(['op'=>'sync.bulk','opKey'=>$op(),'kind'=>'sync_out','animals'=>[$ewes[2],$ewes[3],$ewes[1]],'at'=>$T('-1 hours'),'outcome'=>'cikarildi']);
ok($out['done']===2 && count($out['skipped'])===1,'Toplu çıkarma hatalı');
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ewes[4],'kind'=>'sync_out','at'=>$T('-1 hours'),'outcome'=>'dustu']);
$rs=$G(['view'=>'animal','id'=>$ewes[4]])['repro']; ok($rs['sync']===null && $rs['heatWindow']===null,'Düşen süngerde kızgınlık penceresi açıldı');
// 8 eşzamanlı farklı anahtarla aynı koyuna sünger: yalnız biri kaydedilir, diğerleri "zaten takılı" alır
$spw=__DIR__.'/livestock-sync-worker.php';
file_put_contents($spw,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DealerWorkspace,SessionRepository,Livestock};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new DealerWorkspace($db); [$t,$d,$key,$animal,$at]=array_slice($argv,1);
$a=$w->actor([SessionRepository::SESSION_COOKIE=>$t,SessionRepository::DEVICE_COOKIE=>$d],time());
for($k=0;$k<25;$k++){ try{ (new Livestock($db))->post($a,(object)["op"=>"event.add","opKey"=>$key,"animal"=>$animal,"kind"=>"sync_in","at"=>$at,"device"=>"sunger","days"=>12]); echo "yeni"; exit(0);} catch(RuntimeException $e){ if($e->getCode()===409){ echo "dolu"; exit(0);} if($db->inTransaction()) $db->rollBack(); usleep(random_int(20000,90000)); } catch(Throwable $e){ if($db->inTransaction()) $db->rollBack(); usleep(random_int(20000,90000)); } } echo "mesgul";');
$target=$ewes[4]; $procs=[]; $out=[];
for($i=0;$i<8;$i++){ $procs[$i]=proc_open([PHP_BINARY,$spw,$l['token'],$l['device'],$op(),$target,$T('-5 minutes')],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res3=[]; foreach($procs as $i=>$p){ $res3[]=stream_get_contents($out[$i]); proc_close($p); }
unlink($spw);
ok(count(array_filter($res3,fn($x)=>$x==='yeni'))===1 && count(array_filter($res3,fn($x)=>$x==='dolu'))===7,'Eşzamanlı sünger takmada çift kayıt: '.implode(',',$res3));
ok($G(['view'=>'animal','id'=>$target])['repro']['state']==='sungerli','Eşzamanlı sünger sonrası durum hatalı');
// Demo örnek sürü: eklenir, ikinci kez eklenmez, temizlenince yalnız örnek işletmeler gider (kullanıcının işletmesi kalır)
$mine=(int)$db->query("SELECT COUNT(*) FROM lv_animal")->fetchColumn();
ok($lv->seedDemo($actor['partner_id'],'merkez',time()),'Demo sürü eklenmedi');
ok(!$lv->seedDemo($actor['partner_id'],'merkez',time()),'Demo sürü iki kez eklendi');
$withDemo=(int)$db->query("SELECT COUNT(*) FROM lv_animal")->fetchColumn(); ok($withDemo>$mine+20,'Demo hayvan sayısı az: '.($withDemo-$mine));
ok($lv->clearDemo($actor['partner_id'])===$withDemo-$mine && (int)$db->query("SELECT COUNT(*) FROM lv_animal")->fetchColumn()===$mine,'Demo temizliği hatalı');
// Demoda büyükbaş gösterilmez: önceki sürümden kalan örnek sürü, büyükbaş özeti açılınca silinir
$db->prepare('DELETE FROM lv_settings WHERE partner_id=?')->execute([$actor['partner_id']]);
ok($lv->seedDemo($actor['partner_id'],'merkez',time()),'Eski örnek sürü hazırlanamadı');
$G(['view'=>'summary']); ok((int)$db->query("SELECT COUNT(*) FROM lv_animal")->fetchColumn()===$mine,'Özet açılınca eski örnek sürü silinmedi');
ok((int)$db->query("SELECT COUNT(*) FROM lv_farm")->fetchColumn()===2,'Kullanıcı işletmesi silindi veya demo işletme kaldı');
$cat2=(new VetNet\Cpanel\Commerce($db))->catalog();

$order=array_keys(array_filter($cat2,fn($p)=>($p['published'] ?? true)!==false)); usort($order,fn($x,$y)=>(int)($cat2[$x]['rank'] ?? 50)<=>(int)($cat2[$y]['rank'] ?? 50));
ok(array_search('buyukbas',$order)===array_search('plus',$order)+1 && array_search('pet-buyukbas',$order)===array_search('plus',$order)+2,'Paket sırası Plus sonrası değil: '.implode(',',$order));

// Bakanlık ilaç kataloğu: yükleme, arama, ayrıntı, hekim onayı, ruhsat/sağmal uyarısı, çoklu yol, eşzamanlı yükleme
$di=$G(['view'=>'druginfo'])['info']; ok($di['count']===1751 && $di['withSpc']>=1390,'Katalog yüklenmedi: '.json_encode($di));
$sr=$G(['view'=>'drugs','q'=>'oksitetrasiklin','species'=>'sigir','limit'=>20])['drugs'];
ok(count($sr)>=5 && $sr[0]['forSpecies'] && !array_filter($sr,fn($x)=>stripos($x['name'].$x['actives'],'oksitetra')===false && stripos(VetNet\Cpanel\VetDrugCatalog::norm($x['name'].' '.$x['actives']),'oksitetra')===false),'Katalog araması hatalı');
ok(count($G(['view'=>'drugs','q'=>'İVERMEKTİN'])['drugs'])>=5,'Türkçe büyük harf araması çalışmadı');
$adv=$G(['view'=>'drug','id'=>'013567a4-e908-461e-97e0-8c49c2ec3949'])['drug'];
ok($adv['name']==='Advocine 180' && $adv['routes']===['SC','IV'] && $adv['wd']['sigir']['meat']===192 && !empty($adv['txt']['dosage']) && !empty($adv['dose']),'Katalog ayrıntısı eksik');
fails(fn()=>$G(['view'=>'drug','id'=>'yok-boyle-ilac']),'Olmayan ilaç bulundu',404);
$c3=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>'TR00009001','birth'=>'2023-04-04'])['id'];
$cb=['op'=>'admin.record','animal'=>$c3,'productName'=>'Advocine 180','catalog'=>'013567a4-e908-461e-97e0-8c49c2ec3949','route'=>['SC','IV'],'dose'=>'2 mg/kg · 1,1 mL (100 kg)','qty'=>0,'at'=>$T('-3 minutes'),'milkH'=>96,'meatH'=>192,'wdSource'=>'Bakanlık ÜÖÖ 4.11 · Advocine 180'];
fails(fn()=>$P($cb+['opKey'=>$op()]),'Katalog arınması hekim onayı olmadan kaydedildi',422);
$ra=$P($cb+['opKey'=>$op(),'wdConfirmed'=>true]);
$row=$db->query("SELECT route,catalog_id,milk_h,meat_h FROM lv_admin WHERE id=".$db->quote($ra['id']))->fetch(PDO::FETCH_ASSOC);
ok($row['route']==='SC, IV' && $row['catalog_id']==='013567a4-e908-461e-97e0-8c49c2ec3949' && (int)$row['milk_h']===96 && (int)$row['meat_h']===192,'Çoklu yol / katalog kaydı hatalı: '.json_encode($row));
// Ruhsat dışı tür (atlar için ruhsatlı, gıda hayvanında kullanılmaz) ve sağmal inekte "sütü tüketilen hayvanda kullanılmaz"
$ad=['op'=>'admin.record','animal'=>$c3,'productName'=>'Adokain','catalog'=>'c4b7f3d9-f1a2-438f-a750-dece3355411e','route'=>'SC','qty'=>0,'at'=>$T('-2 minutes')];
$m=fails(fn()=>$P($ad+['opKey'=>$op()]),'Ruhsat dışı türde gerekçesiz kaydedildi',409); ok(str_contains($m,'ruhsatlı değil'),'Ruhsat uyarısı metni yok: '.$m);
$P($ad+['opKey'=>$op(),'override'=>'Hekim kararı: test, kaskad kullanım']);
$al=['op'=>'admin.record','animal'=>$cow,'productName'=>'Allerfen','catalog'=>'8cc7c40f-12cb-481c-ad1a-7c164f38b79d','route'=>'IM','qty'=>0,'at'=>$T('-2 minutes')];
$m=fails(fn()=>$P($al+['opKey'=>$op()]),'Sağmal inekte süt yasağı gerekçesiz geçildi',409); ok(str_contains($m,'sağmal'),'Sağmal uyarısı metni yok: '.$m);
$ok=$P($al+['opKey'=>$op(),'override'=>'Kuru dönemine 2 gün kala; süt tanka verilmeyecek']);
ok(str_contains((string)$db->query("SELECT wd_source FROM lv_admin WHERE id=".$db->quote($ok['id']))->fetchColumn(),'Hekim gerekçesi'),'Gerekçe kayda yazılmadı');
// Çoklu yol: iki yolun kuralı varsa en uzunu; bir yolun kuralı yoksa süre bilinmiyor sayılır
$P(['op'=>'rule.save','product'=>'peni','species'=>'sigir','route'=>'SC','milkH'=>10,'meatH'=>100,'source'=>'Prospektüs (sentetik test değeri)']);
$c4=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'E','tag'=>'TR00009002','birth'=>'2023-04-04'])['id'];
$w2=$P(['op'=>'admin.record','opKey'=>$op(),'animal'=>$c4,'product'=>'peni','productName'=>'Penisilin-Streptomisin','route'=>'IM, SC','qty'=>1,'lot'=>'L-PS1','at'=>$T('-4 minutes')]);
$rw=$db->query("SELECT milk_h,meat_h,route FROM lv_admin WHERE id=".$db->quote($w2['id']))->fetch(PDO::FETCH_ASSOC);
ok((int)$rw['milk_h']===120 && (int)$rw['meat_h']===14*24 && $rw['route']==='IM, SC','Çoklu yolda en uzun arınma seçilmedi: '.json_encode($rw));
$c5=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'E','tag'=>'TR00009003','birth'=>'2023-04-04'])['id'];
$w3=$P(['op'=>'admin.record','opKey'=>$op(),'animal'=>$c5,'product'=>'peni','productName'=>'Penisilin-Streptomisin','route'=>['IM','IV'],'qty'=>1,'lot'=>'L-PS1','at'=>$T('-4 minutes')]);
ok($w3['withdrawal']['meat']['active'] && $w3['withdrawal']['meat']['until']===null,'Kuralı olmayan yol varken süre bilinir sayıldı');
fails(fn()=>$P(['op'=>'admin.record','opKey'=>$op(),'animal'=>$c5,'productName'=>'X','route'=>['IM','XYZ<script>'],'qty'=>0,'at'=>$T('-1 minutes')]),'Geçersiz yol kabul edildi',422);
// Toplu uygulama: türe göre arınma (wdBySpecies) + hekim onayı
$bb=$P(['op'=>'batch.create','farm'=>$farm,'title'=>'Katalog toplu','productName'=>'Advocine 180','catalog'=>'013567a4-e908-461e-97e0-8c49c2ec3949','route'=>['SC'],'dose'=>'1 mL/45 kg','qtyEach'=>0,'criteria'=>['species'=>'sigir','group'=>'Besi']]);
$bs=$G(['view'=>'batch','id'=>$bb['id']])['batch']; ok($bs['catalog_id']==='013567a4-e908-461e-97e0-8c49c2ec3949' && $bs['route']==='SC','Toplu işlem katalog/yol saklamadı');
$bi=array_map(fn($x)=>['animal'=>$x['id'],'opKey'=>bin2hex(random_bytes(8)),'at'=>$T('now'),'confirmFlags'=>true],$bs['snapshot']);
$br=$P(['op'=>'batch.apply','id'=>$bb['id'],'items'=>$bi,'wdBySpecies'=>['sigir'=>['milkH'=>96,'meatH'=>192]],'wdSource'=>'Bakanlık ÜÖÖ 4.11 · Advocine 180']);
ok(!$br['done'] && $br['errors'],'Toplu katalog arınması onaysız geçti');
$br=$P(['op'=>'batch.apply','id'=>$bb['id'],'items'=>$bi,'wdBySpecies'=>['sigir'=>['milkH'=>96,'meatH'=>192]],'wdSource'=>'Bakanlık ÜÖÖ 4.11 · Advocine 180','wdConfirmed'=>true]);
ok(count($br['done'])===count($bi) && (int)$db->query("SELECT MIN(meat_h) FROM lv_admin WHERE batch_id=".$db->quote($bb['id']))->fetchColumn()===192,'Toplu türe göre arınma yazılmadı: '.json_encode($br['errors']));
// Eşzamanlı ilk yükleme: 6 süreç aynı anda; tek yükleme, eksiksiz tablo
$db->exec('DELETE FROM vet_drug_meta'); $db->exec('DELETE FROM vet_drug');
$cw=__DIR__.'/livestock-catalog-worker.php';
file_put_contents($cw,'<?php require __DIR__."/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); try { $i=(new VetNet\Cpanel\VetDrugCatalog($db))->info(); $n=(new VetNet\Cpanel\VetDrugCatalog($db))->search("advocine","sigir",5)["drugs"]; echo $i["count"].":".count($n); } catch (Throwable $e) { echo "hata:".$e->getMessage(); }');
$procs=[]; $out=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$cw],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res4=[]; foreach($procs as $i=>$p){ $res4[]=stream_get_contents($out[$i]); proc_close($p); }
unlink($cw);
ok(count(array_filter($res4,fn($x)=>preg_match('/^1751:[1-9]/',$x)))===6,'Eşzamanlı katalog yüklemesi hatalı: '.implode(',',$res4));
ok((int)$db->query('SELECT COUNT(*) FROM vet_drug')->fetchColumn()===1751,'Katalog satır sayısı hatalı');
// Boş muayene reddedilir; tek ölçümlü muayene kabul edilir
$ex=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>'TR00094321','birth'=>'2022-02-01'])['id'];
fails(fn()=>$P(['op'=>'exam.save','animal'=>$ex,'findings'=>['meme'=>'  ']]),'Boş muayene kaydedildi',422);
ok(!empty($P(['op'=>'exam.save','animal'=>$ex,'temp'=>38.6])['id']),'Tek ölçümlü muayene reddedildi');
// Planın sonraki dozu ilk dozda girilen arınmayı devralır ("bilinmiyor"a düşmez)
$pl2=$P(['op'=>'plan.save','animal'=>$ex,'productName'=>'Sefapirin intramammer (test)','route'=>'IMM','dose'=>'1 enjektör','qtyEach'=>0,'doses'=>2,'everyH'=>24,'starts'=>$T('-26 hours')])['id'];
$P(['op'=>'admin.record','opKey'=>$op(),'animal'=>$ex,'plan'=>$pl2,'qty'=>0,'at'=>$T('-25 hours'),'milkH'=>96,'meatH'=>48,'wdSource'=>'Prospektüs (test)']);
$r2=$P(['op'=>'admin.record','opKey'=>$op(),'animal'=>$ex,'plan'=>$pl2,'qty'=>0,'at'=>$T('-1 hours')]);
ok(!$r2['withdrawal']['milk']['unknown'] && $r2['withdrawal']['milk']['until']!==null,'Planın ikinci dozu arınmayı devralmadı');
ok((int)$db->query("SELECT milk_h FROM lv_admin WHERE plan_id=".$db->quote($pl2)." ORDER BY at DESC LIMIT 1")->fetchColumn()===96,'İkinci doz süt arınması yanlış');
// Ortak katalog ucu (kedi-köpek ürün kartı): oturum + çalışma alanı doğrulaması zorunlu, yalnız GET
$ix=file_get_contents(dirname(__DIR__).'/public/index.php');
$dci=strpos($ix,"'/api/drug-catalog'"); $dcb=$dci===false?'':substr($ix,$dci,900);
ok($dcb!=='' && str_contains($dcb,"\$method==='GET'") && str_contains($dcb,'->actor($_COOKIE') && str_contains($dcb,'HTTP_X_VETNET_SCOPE'),'Katalog ucu oturum/çalışma alanı denetimi yok');
$dc=new VetNet\Cpanel\VetDrugCatalog($db); $hit=$dc->search('amoksisilin','',5)['drugs'];
ok($hit && $dc->get($hit[0]['id'])['name']===$hit[0]['name'],'Katalog arama/getir tutarsız');
// İstemci cihaz kimliği (device) sünger/CIDR seçimini (aygit) ezmemeli
$ew2=$P(['op'=>'animal.save','farm'=>$flock,'species'=>'koyun','sex'=>'D','tag'=>'TR00094322','birth'=>'2022-02-01'])['id'];
$P(['op'=>'event.add','opKey'=>$op(),'animal'=>$ew2,'kind'=>'sync_in','at'=>$T('-1 days'),'device'=>'web-abc123','aygit'=>'cidr','days'=>9]);
ok(json_decode((string)$db->query("SELECT data FROM lv_event WHERE kind='sync_in' AND animal_id=".$db->quote($ew2))->fetchColumn(),true)['device']==='cidr','Aygıt seçimi istemci cihaz kimliğiyle ezildi');
// 21) Dışa aktarım → başka klinikte geri yükleme: kimlikler ve bağlar korunur, ikinci yükleme çift kayıt yapmaz, personel yükleyemez
$dump=$G(['view'=>'export']);
$a2=$actor; $a2['partner_id']=str_repeat('e',32); $P2=fn(array $b)=>$lv->post($a2,json_decode(json_encode($b)));
$tot=0;
for($pass=0;$pass<2;$pass++) foreach(Livestock::RESTORE_SETS as $set=>$tb) {
  $rows=$dump['data'][$set] ?? [];
  foreach(array_chunk($rows,400) as $part) { $r=$P2(['op'=>'data.restore','set'=>$set,'rows'=>$part]);
    ok($r['problemCount']===0,"Geri yükleme sorunu ($set): ".json_encode($r['problems'],JSON_UNESCAPED_UNICODE));
    if($pass===1) ok($r['added']===0,"İkinci yüklemede çift kayıt ($set)"); else $tot+=$r['added']; }
}
foreach(Livestock::RESTORE_SETS as $set=>$tb) {
  $n1=(int)$db->query("SELECT COUNT(*) FROM $tb WHERE partner_id=".$db->quote($a2['partner_id']))->fetchColumn();
  ok($n1===count($dump['data'][$set] ?? []),"Geri yüklenen $set sayısı tutmuyor ($n1)");
}
ok($tot>50,'Geri yükleme çok az kayıt ekledi');
$q2=$db->quote($a2['partner_id']);
ok((int)$db->query("SELECT COUNT(*) FROM lv_admin x LEFT JOIN lv_animal a ON a.partner_id=x.partner_id AND a.id=x.animal_id WHERE x.partner_id=$q2 AND a.id IS NULL")->fetchColumn()===0,'Uygulama-hayvan bağı koptu');
ok((int)$db->query("SELECT COUNT(*) FROM lv_admin x LEFT JOIN lv_plan pl ON pl.partner_id=x.partner_id AND pl.id=x.plan_id WHERE x.partner_id=$q2 AND x.plan_id IS NOT NULL AND pl.id IS NULL")->fetchColumn()===0,'Uygulama-plan bağı koptu');
ok((int)$db->query("SELECT COUNT(*) FROM lv_admin x LEFT JOIN lv_batch bt ON bt.partner_id=x.partner_id AND bt.id=x.batch_id WHERE x.partner_id=$q2 AND x.batch_id IS NOT NULL AND bt.id IS NULL")->fetchColumn()===0,'Uygulama-toplu işlem bağı koptu');
ok((int)$db->query("SELECT COUNT(*) FROM lv_animal a LEFT JOIN lv_farm f ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=$q2 AND f.id IS NULL")->fetchColumn()===0,'Hayvan-işletme bağı koptu');
$w1=$G(['view'=>'animal','id'=>$cow])['withdrawal'] ?? null; $w2=$lv->get($a2,['view'=>'animal','id'=>$cow])['withdrawal'] ?? null;
ok($w1!==null && json_encode($w1)===json_encode($w2),'Geri yükleme sonrası arınma durumu farklı');
$orph=$P2(['op'=>'data.restore','set'=>'events','rows'=>[['id'=>'x'.bin2hex(random_bytes(11)),'op_key'=>'k1','animal_id'=>'yok'.bin2hex(random_bytes(10)),'farm_id'=>$farm,'kind'=>'weight','at'=>$T('now'),'created_at'=>$T('now')]]]);
ok($orph['added']===0 && $orph['problemCount']===1,'Yetim kayıt geri yüklendi');
$st=$a2; $st['role']='staff'; fails(fn()=>$lv->post($st,(object)['op'=>'data.restore','set'=>'farms','rows'=>[]]),'Personel geri yükleme yaptı',403);
fails(fn()=>$P2(['op'=>'data.restore','set'=>'lv_audit','rows'=>[]]),'Geçersiz bölüm kabul edildi',422);
// 12) İki çevrimdışı cihaz aynı hayvana aynı ürünü girer: ikisi de saklanır (kayıp yok), ikincisi sessizce tekrar sayılmaz → inceleme listesine düşer
$dv=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>'TR00094323','birth'=>'2021-01-01'])['id'];
$d1=$lv->post($actor,(object)['op'=>'admin.record','opKey'=>$op(),'animal'=>$dv,'product'=>'peni','productName'=>'Penisilin-Streptomisin','route'=>'IM','qty'=>1,'lot'=>'L-PS1','at'=>$T('-90 minutes'),'device'=>'tablet-A','milkH'=>72,'meatH'=>720,'wdSource'=>'Prospektüs (test)']);
$d2=$lv->post($actor,(object)['op'=>'admin.record','opKey'=>$op(),'animal'=>$dv,'product'=>'peni','productName'=>'Penisilin-Streptomisin','route'=>'IM','qty'=>1,'lot'=>'L-PS1','at'=>$T('-60 minutes'),'device'=>'telefon-B','milkH'=>72,'meatH'=>720,'wdSource'=>'Prospektüs (test)']);
ok($d1['id']!==$d2['id'] && (int)$db->query("SELECT COUNT(*) FROM lv_admin WHERE animal_id=".$db->quote($dv)." AND voided=0")->fetchColumn()===2,'Çevrimdışı iki cihazın kaydından biri kayboldu');
ok(in_array($d2['id'],array_column($G(['view'=>'reviews'])['reviews'],'id'),true),'İki cihaz çakışması inceleme listesine düşmedi');
// 13) Çevrimdışı kuyruk: son eşitleme zamanı, bekleyen sayısı ve çakışma ekranı arayüzde var
$ljs=file_get_contents(dirname(__DIR__).'/public/livestock.js');
ok(str_contains($ljs,'T("Son eşitleme")') && str_contains($ljs,'T("Gönderilmeyi bekleyen")') && str_contains($ljs,'data-lv-conflicts') && str_contains($ljs,'conflicts.push'),'Çevrimdışı eşitleme göstergesi eksik');
// 22) Veri akışı kesintisi: düzenli tank verisi 2 günden uzun gelmezse uyarı; yeni kayıt gelince kalkar
$tf=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Akış Testi Çiftliği (sentetik)','kind'=>'sut'])['id'];
for($i=12;$i>=6;$i--) $P(['op'=>'tank.save','farm'=>$tf,'day'=>(new DateTimeImmutable("-$i days",$tz))->format('Y-m-d'),'session'=>'gun','liters'=>800+$i]);
$gap=array_filter($G(['view'=>'summary'])['alerts'],fn($x)=>($x['feed']['farmId'] ?? '')===$tf);
ok(count($gap)===1 && str_contains(array_values($gap)[0]['text'],'gelmiyor'),'Kesilen tank verisi için uyarı yok');
$P(['op'=>'tank.save','farm'=>$tf,'day'=>$day,'session'=>'gun','liters'=>790]);
ok(!array_filter($G(['view'=>'summary'])['alerts'],fn($x)=>($x['feed']['farmId'] ?? '')===$tf),'Veri gelince akış uyarısı kalkmadı');
// Yük altında rapor hızı: tür+tarih dizini kurulu olmalı, işletme birleştirmesi birincil anahtarla yapılmalı.
ok((int)$db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lv_event' AND INDEX_NAME='lv_event_k'")->fetchColumn()===3,'lv_event_k dizini yok');
foreach(['Livestock.php','LivestockHerd.php'] as $sf) ok(!preg_match('/JOIN lv_farm f ON/', (string)file_get_contents(dirname(__DIR__).'/src/'.$sf)),$sf.': lv_farm birleştirmesi dizin zorlamasız');
echo "büyükbaş: tamam\n";
