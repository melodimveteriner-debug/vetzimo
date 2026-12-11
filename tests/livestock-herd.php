<?php
declare(strict_types=1);
// Sürü Zekâsı kabul testleri: iş listesi, protokol motoru (eşzamanlı kayıt/adım), üreme KPI hesapları (bilinen paydalarla),
// geçiş dönemi risk puanı, meme sağlığı sınıfları, tırnak, buzağı pasif bağışıklık, besi YDO, küçükbaş FAMACHA/FECRT,
// antimikrobiyal kullanım, aşı kapsamı, akrabalık, ekonomi, küpe/sevk uyumu, çok işletme, üretici paneli, şube erişimi, temizlik.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,Livestock,LivestockHerd};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Sürü Test','05551000150','herd@example.test','Herd-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('d',32)); $work=new DealerWorkspace($db);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000150','Herd-test-secret-42','192.0.2.150',$now));
$actor=$work->actor($dealer,$now); $p=$actor['partner_id'];
$lv=new Livestock($db); $herd=new LivestockHerd($db,$lv);
$tz=new DateTimeZone('Europe/Istanbul'); $T=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d H:i:s'); $D=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d');
$today=$D('today'); $op=fn()=>bin2hex(random_bytes(10));
$P=fn(array $b)=>$lv->post($actor,json_decode(json_encode($b+['opKey'=>bin2hex(random_bytes(10))])));
$G=fn(array $q)=>$lv->get($actor,$q);
$E=fn(string $animal,string $kind,string $at,array $x=[])=>$P(['op'=>'event.add','animal'=>$animal,'kind'=>$kind,'at'=>$at]+$x);

// --- Sentetik süt işletmesi: 10 inek
$farm=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Sürü Test Süt (sentetik)','kind'=>'sut','regNo'=>'TR-SENT-1','lat'=>'39.92','lng'=>'32.85'])['id'];
$cows=[]; for($i=0;$i<10;$i++) $cows[$i]=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>$i===9?'ABC-1':sprintf('TR%012d',900000000100+$i),'birth'=>'2020-01-01','breed'=>'Holstein','group'=>'Sağmal','sire'=>$i===8?'BOĞA-X':''])['id'];
for($i=0;$i<6;$i++){ $E($cows[$i],'calving',$T('-200 days'),['ease'=>1,'calves'=>[['sex'=>'E','alive'=>false]]]); $E($cows[$i],'insemination',$T('-140 days'),['bull'=>$i<3?'Boğa-A':'Boğa-B','method'=>'suni']); }
for($i=0;$i<3;$i++) $E($cows[$i],'pregcheck',$T('-105 days'),['result'=>'gebe']);
for($i=3;$i<6;$i++){ $E($cows[$i],'pregcheck',$T('-105 days'),['result'=>'bos']); $E($cows[$i],'insemination',$T('-100 days'),['bull'=>'Boğa-A']); }
$E($cows[3],'pregcheck',$T('-65 days'),['result'=>'gebe']);
$E($cows[0],'abort',$T('-20 days'),['confirmed'=>true]);
$k=$G(['view'=>'herd.kpi','farm'=>$farm]); $m=$k['metrics'];
ok($m['cr']['n']===7 && abs($m['cr']['value']-57.1)<0.01,'CR paydası/değeri hatalı: '.json_encode($m['cr']));
ok($m['fscr']['n']===6 && abs($m['fscr']['value']-50.0)<0.01,'İlk tohumlama CR hatalı: '.json_encode($m['fscr']));
ok(abs($m['spc']['value']-1.75)<0.001,'Gebelik başına tohumlama hatalı: '.$m['spc']['value']);
ok((int)$m['dimFirst']['value']===60 && (int)$m['daysOpen']['value']===70,'İlk tohumlama günü / boş gün hatalı: '.$m['dimFirst']['value'].' / '.$m['daysOpen']['value']);
ok($m['loss']['n']===4 && abs($m['loss']['value']-25.0)<0.01,'Gebelik kaybı hatalı: '.json_encode($m['loss']));
ok(count($k['cycles'])===12 && $m['pr']['value']!==null && $m['hdr']['value']!==null,'21 günlük döngüler hesaplanmadı');
ok(in_array($cows[0],array_column($k['problem'],'id'),true),'Abort sonrası boş inek sorunlu listede değil');
// Çıkış nedeni (ayıklama analizi)
$P(['op'=>'animal.status','id'=>$cows[9],'status'=>'oldu','at'=>$T('-1 hour'),'reason'=>'meme','note'=>'Test']);
$k=$G(['view'=>'herd.kpi','farm'=>$farm]); ok($k['exits']['total']===1 && $k['exits']['reasons'][0]['reason']==='meme','Çıkış nedeni sayılmadı');

// --- Geçiş dönemi: son atılmama + ateş + subklinik ketozis → yüksek risk
$calf=$E($cows[6],'calving',$T('-3 days'),['ease'=>3,'retained'=>true,'calves'=>[['sex'=>'D','alive'=>true,'weight'=>40]]])['calves'][0]['id'];
$E($cows[6],'fresh',$T('-1 day'),['temp'=>40.1,'bhb'=>1.5,'appetite'=>'azalmis','discharge'=>1]);
fails(fn()=>$E($cows[6],'fresh',$T('-1 day'),['temp'=>50]),'Geçersiz ateş kabul edildi',422);
$tr=$G(['view'=>'herd.transition','farm'=>$farm]);
$f6=array_values(array_filter($tr['fresh'],fn($x)=>$x['id']===$cows[6]))[0] ?? null;
ok($f6 && $f6['level']==='yuksek' && $f6['score']===8,'Taze inek risk puanı hatalı: '.json_encode($f6));
ok($tr['calvings']===7,'Geçiş dönemi doğum sayısı hatalı: '.$tr['calvings']);
// Buzağı: kolostrum + serum TP 5,0 → zayıf pasif transfer
$E($calf,'colostrum',$T('-3 days'),['liters'=>4,'hours'=>1,'brix'=>25,'serumTp'=>5.0]);
$y=$G(['view'=>'herd.youngstock','farm'=>$farm]);
ok($y['born']===1 && $y['passive']['classes']['zayif']===1 && $y['colostrum']['brixGood']==100.0 && $y['colostrum']['within2h']==100.0,'Buzağı göstergeleri hatalı: '.json_encode([$y['born'],$y['passive'],$y['colostrum']]));

// --- Meme sağlığı: yeni / kronik / iyileşti
foreach([[1,100000,400000],[2,300000,350000],[7,300000,100000]] as [$i,$a1,$a2]){ $E($cows[$i],'milk',$T('-40 days'),['liters'=>30,'scc'=>$a1]); $E($cows[$i],'milk',$T('-10 days'),['liters'=>28,'scc'=>$a2]); }
$E($cows[1],'mastitis',$T('-9 days'),['quarters'=>['SO'=>['grade'=>'2','milk'=>'pihti']]]);
$u=$G(['view'=>'herd.udder','farm'=>$farm]);
ok($u['classes']['yeni']===1 && $u['classes']['kronik']===1 && $u['classes']['iyilesti']===1 && $u['clinical']['cases']===1 && $u['clinical']['quarters']['SO']===1,'Meme sağlığı sınıfları hatalı: '.json_encode([$u['classes'],$u['clinical']['quarters']]));
ok($u['top'][0]['scc']==400000.0,'En yüksek SHS sıralaması hatalı');
// Tırnak: skor 4 + bugün kontrol → topallık ve iş listesi
$E($cows[2],'hoof',$T('-7 days'),['score'=>4,'recheck'=>$today,'feet'=>['SA'=>['lesion'=>'Taban ülseri','zone'=>'4']]]);
$h=$G(['view'=>'herd.hoof','farm'=>$farm]);
ok($h['lame']===1 && $h['severe']===1 && $h['lesions'][0]['label']==='Taban ülseri' && count($h['recheck'])===1,'Tırnak göstergeleri hatalı');

// --- Protokol motoru
$en=$P(['op'=>'herd.enroll','protocol'=>'ovsynch','start'=>$today,'animals'=>[$cows[4],$cows[5],$cows[9]]]);
ok($en['enrolled']===2 && count($en['skipped'])===1,'Protokole kayıt / atlama hatalı: '.json_encode($en));
$again=$P(['op'=>'herd.enroll','protocol'=>'ovsynch','start'=>$today,'animals'=>[$cows[4]]]);
ok($again['enrolled']===0 && $again['skipped'][0]['reason']==='Bu protokolde zaten aktif','Aynı protokole ikinci kayıt engellenmedi');
$sp=$P(['op'=>'herd.enroll','protocol'=>'koyunsunger','start'=>$today,'animals'=>[$cows[4]]]);
ok($sp['enrolled']===0 && $sp['skipped'][0]['reason']==='Tür protokole uymuyor','Tür uymayan protokol kabul edildi');
fails(fn()=>$P(['op'=>'herd.enroll','protocol'=>'ovsynch','start'=>$D('+90 days'),'animals'=>[$cows[4]]]),'60 günden ileri başlangıç kabul edildi',422);
$wl=$G(['view'=>'herd.worklist','farm'=>$farm]);
$proto=array_values(array_filter($wl['items'],fn($x)=>$x['type']==='protocol'));
ok(count($proto)===2 && $proto[0]['title']==='GnRH enjeksiyonu','İş listesinde protokol adımı yok: '.json_encode(array_column($wl['items'],'type')));
ok(count(array_filter($wl['items'],fn($x)=>$x['type']==='pregcheck'))>=2,'Gebelik muayenesi iş listesinde yok');
ok(count(array_filter($wl['items'],fn($x)=>$x['type']==='hoof'))===1,'Tırnak kontrolü iş listesinde yok');
ok(count(array_filter($wl['items'],fn($x)=>$x['type']==='fresh' && $x['animal']===$cows[6]))===0,'Bugün kontrol edilen taze inek tekrar listelendi');
$run=$proto[0]['run'];
// 6 eşzamanlı aynı adım: yalnız biri yeni, diğerleri tekrar
$w=__DIR__.'/herd-step-worker.php';
file_put_contents($w,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DealerWorkspace,SessionRepository,Livestock};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new DealerWorkspace($db); [$t,$d,$mode,$a1,$a2]=array_slice($argv,1);
$a=$w->actor([SessionRepository::SESSION_COOKIE=>$t,SessionRepository::DEVICE_COOKIE=>$d],time());
for($k=0;$k<30;$k++){ try{ $b=$mode==="step"?(object)["op"=>"herd.step","run"=>$a1,"idx"=>0]:(object)["op"=>"herd.enroll","opKey"=>bin2hex(random_bytes(10)),"protocol"=>"cosynch72","start"=>$a2,"animals"=>[$a1]];
  $r=(new Livestock($db))->post($a,$b); echo $mode==="step"?(empty($r["duplicate"])?"yeni":"tekrar"):($r["enrolled"]===1?"yeni":"atla"); exit(0);} catch(Throwable $e){ if($db->inTransaction()) $db->rollBack(); usleep(random_int(20000,90000)); } } echo "mesgul";');
$l=$login->signIn('05551000150','Herd-test-secret-42','192.0.2.151',$now);
$par=function(string $mode,string $a1,string $a2,int $n) use($w,$l){ $procs=[]; $out=[]; for($i=0;$i<$n;$i++){ $procs[$i]=proc_open([PHP_BINARY,$w,$l['token'],$l['device'],$mode,$a1,$a2],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
  $r=[]; foreach($procs as $i=>$pp){ $r[]=stream_get_contents($out[$i]); proc_close($pp); } return $r; };
$r1=$par('step',$run,'',6);
ok(count(array_filter($r1,fn($x)=>$x==='yeni'))===1 && count(array_filter($r1,fn($x)=>$x==='tekrar'))===5,'Eşzamanlı adım işaretlemede çift kayıt: '.implode(',',$r1));
$r2=$par('enroll',$cows[7],$today,8);
ok(count(array_filter($r2,fn($x)=>$x==='yeni'))===1 && count(array_filter($r2,fn($x)=>$x==='atla'))===7,'Eşzamanlı protokol kaydında çift çalışma: '.implode(',',$r2));
unlink($w);
ok((int)$db->query("SELECT COUNT(*) FROM lv_protocol_run WHERE animal_id=".$db->quote($cows[7])." AND status='aktif'")->fetchColumn()===1,'Aynı hayvanda iki aktif CoSynch');
$pr=$G(['view'=>'herd.protocols','farm'=>$farm]);
$rr=array_values(array_filter($pr['runs'],fn($x)=>$x['id']===$run))[0];
ok($rr['doneCount']===1 && $rr['next']['idx']===1 && $rr['next']['due']===$D('+7 days'),'Protokol sonraki adım hatalı: '.json_encode($rr['next']));
foreach([1,2,3] as $i) $P(['op'=>'herd.step','run'=>$run,'idx'=>$i,'skip'=>$i===2]);
ok($db->query("SELECT status FROM lv_protocol_run WHERE id=".$db->quote($run))->fetchColumn()==='tamam','Tüm adımlar bitince protokol kapanmadı');
fails(fn()=>$P(['op'=>'herd.step','run'=>$run,'idx'=>0]),'Kapalı protokole adım yazıldı',409);
$own=$P(['op'=>'herd.protocol.save','name'=>'Klinik özel protokol','species'=>['sigir'],'steps'=>[['day'=>3,'title'=>'PGF2α'],['day'=>0,'title'=>'GnRH']]]);
ok(($pr2=array_values(array_filter($G(['view'=>'herd.protocols'])['protocols'],fn($x)=>$x['id']===$own['id']))[0] ?? null) && $pr2['steps'][0]['title']==='GnRH','Özel protokol adımları sıralanmadı');
fails(fn()=>$P(['op'=>'herd.protocol.save','name'=>'Boş','steps'=>[]]),'Adımsız protokol kaydedildi',422);

// --- Antimikrobiyal kullanım: aynı gün aynı sınıf bir kez sayılır, florokinolon kritik
$ins=$db->prepare("INSERT INTO lv_admin(partner_id,id,op_key,animal_id,farm_id,product_name,route,at,author,created_at,synced_at,milk_h,meat_h) VALUES (?,?,?,?,?,?,?,?,?,NOW(),NOW(),0,0)");
foreach([['Enrofloksasin %10 enjeksiyonluk','IM','-5 days 09:00'],['Enrofloksasin %10 enjeksiyonluk','IM','-5 days 18:00'],['Oksitetrasiklin LA','IM','-4 days'],['Meloksikam','SC','-4 days'],['Sefkinom meme içi','İntramammer','-3 days']] as $j=>[$n,$r,$at])
  $ins->execute([$p,bin2hex(random_bytes(12)),'amu'.$j.$op(),$cows[1],$farm,$n,$r,$T($at),'test']);
$am=$G(['view'=>'herd.amu','farm'=>$farm]);
ok($am['treatmentDays']===3 && $am['criticalDays']===2 && abs($am['criticalPct']-66.7)<0.01 && $am['routes']['meme']===1,'AMU karnesi hatalı: '.json_encode([$am['treatmentDays'],$am['criticalDays'],$am['routes']]));
ok(LivestockHerd::amClass('Kolistin sülfat')['cat']==='B' && LivestockHerd::amClass('Tulatromisin')['class']==='Makrolid' && LivestockHerd::amClass('Meloksikam')===null,'Antimikrobiyal sınıflaması hatalı');

// --- Biyogüvenlik: şap aşısı kapsamı + ziyaretçi riski
$E($cows[0],'vaccine',$T('-30 days'),['product'=>'Şap aşısı (sentetik)']);
$P(['op'=>'herd.visitor.save','farm'=>$farm,'at'=>$T('-2 hours'),'name'=>'Yem firması (sentetik)','otherFarmHours'=>12,'disinfected'=>true,'boots'=>false]);
$bs=$G(['view'=>'herd.biosec','farm'=>$farm]);
$sap=array_values(array_filter($bs['coverage'],fn($x)=>$x['id']==='sap'))[0];
ok($sap['covered']===1 && $sap['eligible']>=9 && $bs['visitors'][0]['risk']===true && $bs['score']<100,'Biyogüvenlik hesapları hatalı: '.json_encode([$sap['covered'],$sap['eligible'],$bs['score']]));

// --- Genetik ve akrabalık
$g=$G(['view'=>'herd.genetics','farm'=>$farm]);
$ba=array_values(array_filter($g['bulls'],fn($x)=>$x['bull']==='Boğa-A'))[0];
ok($ba['n']===6 && $ba['known']===4 && $ba['preg']===4,'Boğa gebe bırakma oranı hatalı: '.json_encode($ba));
$mt=$G(['view'=>'herd.mating','animal'=>$cows[8],'bull'=>'boğa-x']);
ok(!$mt['ok'] && $mt['warnings'][0]['inbreeding']==25.0,'Baba-kız akrabalığı yakalanmadı');
ok($G(['view'=>'herd.mating','animal'=>$cows[8],'bull'=>'Boğa-Y'])['ok'],'Akraba olmayan boğa uyarı aldı');

// --- Uyum: küpe biçimi, sevk engeli
$c=$G(['view'=>'herd.compliance','farm'=>$farm,'support'=>1,'year'=>date('Y')]);
ok($c['badTagCount']===1 && $c['animals']===10,'Aktif hayvan / küpe sayısı hatalı: '.json_encode([$c['animals'],$c['badTagCount']]));
ok(LivestockHerd::tagValid('sigir','TR 123456789012') && !LivestockHerd::tagValid('sigir','TR12345') && LivestockHerd::tagValid('koyun','TR123456789'),'Küpe doğrulaması hatalı');
$why=array_column($c['blocked'],'why','id');
ok(in_array('Şap aşısı son 6 ayda yok',$why[$cows[1]] ?? [],true) && !in_array('Şap aşısı son 6 ayda yok',$why[$cows[0]] ?? [],true),'Sevk uygunluğu şap kontrolü hatalı');
ok(count($c['support'])>=1,'Destek listesi boş');

// --- Besi: yem dönüşümü
$bfarm=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Sürü Test Besi (sentetik)','kind'=>'besi'])['id'];
$bulls=[]; for($i=0;$i<3;$i++){ $bulls[$i]=$P(['op'=>'animal.save','farm'=>$bfarm,'species'=>'sigir','sex'=>'E','tag'=>sprintf('TR%012d',900000000200+$i),'birth'=>'2025-01-01','group'=>'Besi-1'])['id'];
  $E($bulls[$i],'weight',$T('-30 days'),['kg'=>400]); $E($bulls[$i],'weight',$T('-1 hour'),['kg'=>436]); }
for($d=0;$d<30;$d++) $P(['op'=>'herd.feed.save','farm'=>$bfarm,'group'=>'Besi-1','day'=>$D("-$d days"),'head'=>3,'kgDm'=>30,'cost'=>300]);
$P(['op'=>'herd.feed.save','farm'=>$bfarm,'group'=>'Besi-1','day'=>$D('-1 days'),'head'=>3,'kgDm'=>30,'cost'=>300]);
$fl=$G(['view'=>'herd.feedlot','farm'=>$bfarm,'period'=>30]); $g1=$fl['groups'][0];
ok($g1['head']===3 && (abs($g1['adg']-1.2)<0.001 || abs($g1['adg']-36/29)<0.002) && abs($g1['gain']-108)<0.5 && abs($g1['fcr']-8.33)<0.02 && abs($g1['costPerKg']-83.33)<0.02 && $g1['feedDays']===30,'Besi YDO / maliyet hatalı: '.json_encode(array_diff_key($g1,['animals'=>1,'slow'=>1])));

// --- Küçükbaş: FAMACHA ve FECRT
$sfarm=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Sürü Test Koyun (sentetik)','kind'=>'koyun'])['id'];
$ewes=[]; foreach([4,2,5,1] as $i=>$s){ $ewes[$i]=$P(['op'=>'animal.save','farm'=>$sfarm,'species'=>'koyun','sex'=>'D','tag'=>sprintf('TR%09d',700000000+$i),'birth'=>'2022-01-01'])['id']; $E($ewes[$i],'famacha',$T('-2 days'),['score'=>$s]); }
foreach($ewes as $e){ $E($e,'fec',$T('-14 days'),['epg'=>1000,'stage'=>'pre','group'=>'G1']); $E($e,'fec',$T('-2 days'),['epg'=>30,'stage'=>'post','group'=>'G1','product'=>'Albendazol']); }
$E($ewes[0],'ram',$T('-200 days'),['ram'=>'Koç-1']); $E($ewes[1],'ram',$T('-200 days'),['ram'=>'Koç-1']);
$E($ewes[0],'calving',$T('-50 days'),['calves'=>[['sex'=>'D'],['sex'=>'E']]]);
$sr=$G(['view'=>'herd.smallrum','farm'=>$sfarm]);
ok($sr['famacha']['scored']===4 && count($sr['famacha']['treat'])===2 && $sr['fecrt'][0]['reduction']==97.0 && $sr['fecrt'][0]['verdict']==='etkili','FAMACHA/FECRT hatalı: '.json_encode([$sr['famacha']['treat'],$sr['fecrt']]));
ok($sr['lambing']['joined']===2 && $sr['lambing']['lambs']===2 && $sr['lambing']['prolificacy']==2.0 && $sr['lambing']['rate']==100.0,'Kuzulama göstergeleri hatalı: '.json_encode($sr['lambing']));

// --- Ekonomi, çok işletme, ziyaret raporu, ayarlar
$ec=$G(['view'=>'herd.economy','farm'=>$farm]);
ok($ec['total']>0 && in_array('mastitis',array_column(array_filter($ec['lines'],fn($x)=>$x['n']>0),'key'),true),'Ekonomi kalemleri boş');
$P(['op'=>'herd.settings.save','settings'=>['costs'=>['mastitis'=>10000],'milkPrice'=>20,'targets'=>['pr'=>25]]]);
ok($G(['view'=>'herd.settings'])['settings']['costs']['mastitis']==10000.0 && $G(['view'=>'herd.kpi','farm'=>$farm])['metrics']['pr']['target']==25.0,'Sürü ayarları kaydedilmedi');
ok(isset($G(['view'=>'settings'])['settings']['sigir']['gestation']),'Tür ayarları sürü ayarıyla bozuldu');
fails(fn()=>$P(['op'=>'herd.settings.save','settings'=>['costs'=>['mastitis'=>-5]]]),'Negatif maliyet kabul edildi',422);
$pf=$G(['view'=>'herd.portfolio']);
ok($pf['totals']['farms']===3 && $pf['farms'][0]['score']>=$pf['farms'][2]['score'],'Çok işletme sıralaması hatalı');
$vr=$G(['view'=>'herd.visitreport','farm'=>$farm,'day'=>$today]);
ok($vr['farm']['name']==='Sürü Test Süt (sentetik)' && isset($vr['kpi']['pr']),'Ziyaret raporu oluşmadı');

// --- Şube erişimi: başka şube kullanıcısı hiçbir sürü görünümünü göremez
$other=['role'=>'branch','branch_id'=>'baska-sube']+$actor;
fails(fn()=>$lv->get($other,['view'=>'herd.kpi','farm'=>$farm]),'Başka şube KPI açtı',403);
fails(fn()=>$lv->post($other,(object)['op'=>'herd.enroll','opKey'=>$op(),'protocol'=>'ovsynch','start'=>$today,'animals'=>[$cows[1]]]),'Başka şube protokol kaydı yaptı',403);
ok($lv->get($other,['view'=>'herd.worklist'])['count']['total']===0 && $lv->get($other,['view'=>'herd.portfolio'])['totals']['farms']===0,'Başka şube iş listesi/portföy gördü');
fails(fn()=>$lv->post(['role'=>'staff']+$actor,(object)['op'=>'herd.settings.save','settings'=>(object)[]]),'Personel sürü ayarını değiştirdi',403);

// --- Üretici paneli: belirteç özeti saklanır, kısıt listesi, mesaj sınırı, kapatma
$sh=$P(['op'=>'herd.share.create','farm'=>$farm,'days'=>30]);
ok(strlen($sh['token'])>=32 && !$db->query("SELECT COUNT(*) FROM lv_share WHERE token_hash=".$db->quote($sh['token']))->fetchColumn(),'Belirteç açık saklandı');
$pn=$herd->panel($sh['token']);
ok($pn['farm']['name']==='Sürü Test Süt (sentetik)' && !isset($pn['farm']['phone']),'Üretici paneli hatalı');
$herd->panelMessage($sh['token'],(object)['text'=>'12 numaralı inek topallıyor (sentetik)','tag'=>'TR...','urgent'=>true]);
ok(count(array_filter($G(['view'=>'herd.worklist','farm'=>$farm])['items'],fn($x)=>$x['type']==='message' && $x['prio']===1))===1,'Üretici mesajı iş listesine düşmedi');
fails(fn()=>$herd->panel('kisa'),'Geçersiz belirteç kabul edildi',404);
$P(['op'=>'herd.share.revoke','id'=>$sh['id']]);
fails(fn()=>$herd->panel($sh['token']),'Kapatılan bağlantı açıldı',410);

// --- Temizlik: bayi silinince sürü tabloları da boşalır
$lv->purge($p);
foreach(['lv_protocol_run','lv_feed','lv_visitor','lv_share','lv_farmer_msg','lv_protocol'] as $t) ok((int)$db->query("SELECT COUNT(*) FROM $t WHERE partner_id=".$db->quote($p))->fetchColumn()===0,$t.' silinmedi');
echo "sürü zekâsı: tamam\n";
