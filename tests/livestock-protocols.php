<?php
declare(strict_types=1);
// Üreme protokolleri (CU5): hazır protokol kataloğu tutarlılığı (tür, kayıt türü, saat, gün sırası), kulak implantı / PRID /
// melatonin aygıtları, iş listesinde saat, hayvana göre süzme, zil/telefon hatırlatmaları (bugün, gecikmiş, saati yaklaşan),
// klinik protokolünde saat doğrulaması, şube ayrımı ve çoklu işlemle eşzamanlı kayıt + hatırlatma okuma.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,Livestock,LivestockHerd,ClinicAlerts};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Protokol Test','05551000170','proto@example.test','Proto-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('d',32)); $work=new DealerWorkspace($db);
$l=$login->signIn('05551000170','Proto-test-secret-42','192.0.2.170',$now);
$actor=$work->actor([SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']],$now);
$lv=new Livestock($db); $herd=new LivestockHerd($db,$lv);
$tz=new DateTimeZone(Livestock::TZ); $D=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d'); $today=$D('today');
$P=fn(array $b)=>$lv->post($actor,json_decode(json_encode($b+['opKey'=>bin2hex(random_bytes(10))])));
$G=fn(array $q)=>$lv->get($actor,$q);

// 1) Katalog tutarlılığı
$names=[];
foreach (LivestockHerd::BUILTIN as $id=>$x) {
    ok(!isset($names[$x['name']]),"Aynı adlı iki protokol: {$x['name']}"); $names[$x['name']]=true;
    ok($x['species'] && !array_diff($x['species'],array_keys(Livestock::SPECIES)),"$id: tür listesi geçersiz");
    $prev=-1; $hasIn=false;
    foreach ($x['steps'] as $s) {
        ok($s[0]>=$prev,"$id: adım günleri sıralı değil"); $prev=$s[0];
        ok($s[2]==='' || in_array($s[2],Livestock::EVENT_KINDS,true),"$id: geçersiz kayıt türü {$s[2]}");
        ok(!isset($s[3]) || preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/',$s[3]),"$id: saat biçimi hatalı");
        if ($s[2]==='sync_in') $hasIn=true;
        if ($s[2]==='sync_out') ok($hasIn,"$id: takmadan önce çıkarma adımı var");
    }
}
foreach (['ovsynch','cosynch48','cosynch5','g6g','resynch','pgf2x','prid','crestar','koyunkisa','melatonin','cidr'] as $k) ok(isset(LivestockHerd::BUILTIN[$k]),"Hazır protokol eksik: $k");
ok(count(LivestockHerd::BUILTIN)>=19,'Hazır protokol sayısı az: '.count(LivestockHerd::BUILTIN));

// 2) Sentetik işletmeler ve hayvanlar
$farm=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Protokol Süt (sentetik)','kind'=>'sut'])['id'];
$sheepFarm=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Protokol Ağıl (sentetik)','kind'=>'koyun'])['id'];
$cows=[]; for($i=0;$i<8;$i++) $cows[]=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>sprintf('TR%012d',900000070000+$i),'birth'=>'2021-01-01'])['id'];
$sheep=[]; for($i=0;$i<12;$i++) $sheep[]=$P(['op'=>'animal.save','farm'=>$sheepFarm,'species'=>'koyun','sex'=>'D','tag'=>sprintf('TR%012d',900000071000+$i),'birth'=>'2022-01-01'])['id'];

// 3) Kulak implantı: tür uyumu, iş listesinde saat, hayvana göre süzme
$en=$P(['op'=>'herd.enroll','protocol'=>'crestar','start'=>$today,'animals'=>[$cows[0],$cows[1],$sheep[0]]]);
ok($en['enrolled']===2 && $en['skipped'][0]['reason']==='Tür protokole uymuyor','Kulak implantı tür denetimi hatalı: '.json_encode($en));
$wl=$G(['view'=>'herd.worklist','farm'=>$farm]);
$it=array_values(array_filter($wl['items'],fn($x)=>$x['type']==='protocol'));
ok(count($it)===2 && $it[0]['hour']==='08:00' && $it[0]['kind']==='sync_in','İş listesinde saat / tür yok: '.json_encode($it[0] ?? null));
$one=$G(['view'=>'herd.protocols','animal'=>$cows[0]]);
ok(count($one['runs'])===1 && $one['runs'][0]['animal_id']===$cows[0] && $one['runs'][0]['next']['hour']==='08:00','Hayvana göre protokol süzmesi hatalı');
ok(count(array_filter($one['protocols'],fn($p)=>$p['id']==='crestar' && $p['steps'][0]['hour']==='08:00'))===1,'Katalogda saat bilgisi yok');

// 4) Adım kaydı: implant takma olayı aygıtla, durum etiketi, sonraki adım
$e=$P(['op'=>'event.add','animal'=>$cows[0],'kind'=>'sync_in','at'=>$today.' 08:05','aygit'=>'implant','days'=>10,'device'=>'istemci-cihaz-1']);
$P(['op'=>'herd.step','run'=>$one['runs'][0]['id'],'idx'=>0,'event'=>$e['id']]);
$card=$G(['view'=>'animal','id'=>$cows[0]]);
$repro=$card['repro'] ?? $card['animal']['repro'] ?? null;
ok($repro && ($repro['sync']['device'] ?? '')==='implant' && ($repro['label'] ?? '')==='Kulak implantı takılı','Kulak implantı durumu yanlış: '.json_encode($repro['sync'] ?? null));
$after=$G(['view'=>'herd.protocols','animal'=>$cows[0]])['runs'][0];
ok($after['doneCount']===1 && $after['next']['idx']===1 && $after['next']['due']===$D('+8 days'),'Sonraki adım (PGF2α, 8. gün) gelmedi');
foreach (['prid','melatonin'] as $dev) {
    $an=$dev==='prid'?$cows[2]:$sheep[1];
    $P(['op'=>'event.add','animal'=>$an,'kind'=>'sync_in','at'=>$today.' 09:00','aygit'=>$dev,'days'=>7]);
    $c=$G(['view'=>'animal','id'=>$an]); $r=$c['repro'] ?? $c['animal']['repro'];
    ok(($r['sync']['device'] ?? '')===$dev,"$dev aygıtı kaydedilmedi");
}

// 5) Hatırlatmalar: bugün, gecikmiş, saati yaklaşan; tamamlandı denince düşer
$P(['op'=>'herd.enroll','protocol'=>'ovsynch','start'=>$D('-1 day'),'animals'=>[$cows[3]]]);
$at7=(new DateTimeImmutable($today.' 07:00',$tz))->getTimestamp();
$al=$herd->alerts($actor,$at7);
$sum=array_values(array_filter($al,fn($x)=>str_starts_with($x['key'],'herd:2')));
ok(count($sum)===1 && str_contains($sum[0]['title'],'gecikmiş') && $sum[0]['tone']==='warn' && $sum[0]['href']==='#buyukbas/isler','Günlük protokol özeti yanlış: '.json_encode($sum));
$soon=array_values(array_filter($al,fn($x)=>str_starts_with($x['key'],'herd:h')));
ok(count($soon)===1 && str_contains($soon[0]['title'],'08:00') && str_contains($soon[0]['title'],'1 hayvan'),'Saati yaklaşan adım bildirimi yanlış: '.json_encode($soon));
ok(!array_filter($herd->alerts($actor,(new DateTimeImmutable($today.' 12:00',$tz))->getTimestamp()),fn($x)=>str_starts_with($x['key'],'herd:h')),'Saati geçmiş adım hâlâ "yaklaşıyor"');
$ca=(new ClinicAlerts($db))->list($actor,$at7);
ok(count(array_filter($ca['items'],fn($x)=>$x['kind']==='herd'))>=1,'Zil listesinde protokol uyarısı yok');
(new ClinicAlerts($db))->ack($actor,$sum[0]['key'],$at7);
ok(!array_filter((new ClinicAlerts($db))->list($actor,$at7)['items'],fn($x)=>$x['key']===$sum[0]['key']),'"Tamamlandı" denen uyarı tekrar çıktı');

// 6) Şube ayrımı: başka şubenin personeli bu işletmenin hatırlatmasını görmez
$other=$actor; $other['role']='staff'; $other['branch_id']='sube-yok-'.bin2hex(random_bytes(3));
ok($herd->alerts($other,$at7)===[],'Başka şubeye protokol hatırlatması sızdı');

// 7) Klinik protokolü: saat doğrulaması
$id=$P(['op'=>'herd.protocol.save','name'=>'Klinik saatli','species'=>['sigir'],'steps'=>[['day'=>0,'title'=>'GnRH','hour'=>'07:30'],['day'=>2,'title'=>'Kontrol','hour'=>'25:99']]])['id'];
$mine=array_values(array_filter($G(['view'=>'herd.protocols'])['protocols'],fn($p)=>$p['id']===$id))[0];
ok($mine['steps'][0]['hour']==='07:30' && $mine['steps'][1]['hour']==='','Klinik protokolünde saat doğrulanmadı: '.json_encode($mine['steps']));

// 8) Çoklu işlem: 6 süreç aynı anda farklı koyunları melatonin protokolüne alır, 4 süreç aynı anda hatırlatma okur
$w=__DIR__.'/proto-worker.php';
file_put_contents($w,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DealerWorkspace,SessionRepository,Livestock,LivestockHerd};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new DealerWorkspace($db); [$t,$d,$mode,$a1,$a2]=array_slice($argv,1);
$a=$w->actor([SessionRepository::SESSION_COOKIE=>$t,SessionRepository::DEVICE_COOKIE=>$d],time());
for($k=0;$k<30;$k++){ try{
  if($mode==="alerts"){ $n=0; for($j=0;$j<20;$j++) $n+=count((new LivestockHerd($db,new Livestock($db)))->alerts($a,time())); echo "ok:".$n; exit(0); }
  $r=(new Livestock($db))->post($a,(object)["op"=>"herd.enroll","opKey"=>bin2hex(random_bytes(10)),"protocol"=>"melatonin","start"=>$a2,"animals"=>explode(",",$a1)]);
  echo "yeni:".$r["enrolled"]; exit(0);} catch(Throwable $e){ if($db->inTransaction()) $db->rollBack(); usleep(random_int(20000,90000)); } } echo "mesgul";');
$l2=$login->signIn('05551000170','Proto-test-secret-42','192.0.2.171',$now);
$jobs=[]; for($i=0;$i<6;$i++) $jobs[]=['enroll',$sheep[2+$i].','.$sheep[2+(($i+1)%6)]]; for($i=0;$i<4;$i++) $jobs[]=['alerts',''];
$procs=[]; $out=[];
foreach($jobs as $i=>[$mode,$arg]){ $procs[$i]=proc_open([PHP_BINARY,$w,$l2['token'],$l2['device'],$mode,$arg,$today],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res=[]; foreach($procs as $i=>$pp){ $res[]=stream_get_contents($out[$i]); proc_close($pp); }
unlink($w);
$made=array_sum(array_map(fn($x)=>str_starts_with($x,'yeni:')?(int)substr($x,5):0,$res));
ok($made===6,'Eşzamanlı melatonin kaydında çift/eksik çalışma: '.implode(',',$res));
ok(count(array_filter($res,fn($x)=>str_starts_with($x,'ok:')))===4,'Eşzamanlı hatırlatma okuma başarısız: '.implode(',',$res));
$dup=(int)$db->query("SELECT COUNT(*) FROM (SELECT animal_id FROM lv_protocol_run WHERE protocol_id='melatonin' AND status='aktif' GROUP BY animal_id HAVING COUNT(*)>1) x")->fetchColumn();
ok($dup===0,'Aynı koyunda iki aktif melatonin protokolü');

echo "tamam (".count(LivestockHerd::BUILTIN)." hazır protokol, saatli iş listesi, implant/PRID/melatonin, hatırlatmalar, şube ayrımı, 10 eşzamanlı süreç)\n";
