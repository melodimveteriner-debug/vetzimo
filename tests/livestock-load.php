<?php
declare(strict_types=1);
// Büyükbaş kabul testi 25: hosting/pilot büyüklüğünde arama, kayıt, eşitleme (tekrar gönderim dahil) ve rapor yükü.
// Ayrı PHP süreçleri aynı veritabanına AYNI ANDA yazar; sonunda süre (p50/p95), hata ve veri bütünlüğü denetlenir.
//   Varsayılan (kalkan): ~600 hayvan, 6 süreç.   LV_LOAD=pilot → 20 işletme, ~5.000 hayvan, 8 süreç, işlem başına daha çok tur.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,Livestock};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
$pilot=getenv('LV_LOAD')==='pilot';
$lv=new Livestock($db);
$tz=new DateTimeZone('Europe/Istanbul'); $T=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d H:i:s');

/* ---------------- işçi süreç ---------------- */
if (($argv[1] ?? '')==='worker') {
  $cfg=json_decode((string)file_get_contents($argv[2]),true); $w=(int)$argv[3];
  $actor=$cfg['actor']; $P=fn(array $b)=>$lv->post($actor,json_decode(json_encode($b)));
  $lat=['arama'=>[],'kayit'=>[],'esitleme'=>[],'rapor'=>[]]; $err=[];
  $time=function(string $k,callable $fn) use(&$lat,&$err){ $t=hrtime(true); try { $fn(); } catch (Throwable $e) { $err[]=$k.': '.$e->getMessage(); } $lat[$k][]=(hrtime(true)-$t)/1e6; };
  mt_srand(1000+$w);
  for($i=0;$i<$cfg['rounds'];$i++){
    $an=$cfg['animals'][mt_rand(0,count($cfg['animals'])-1)];
    $time('arama',fn()=>$lv->get($actor,['view'=>'animals','q'=>substr($an['tag'],-5)]));
    $time('arama',fn()=>$lv->get($actor,['view'=>'animal','id'=>$an['id']]));
    // Kayıt: olay + uygulama; aynı işlem anahtarı 3 kez gönderilir (zayıf bağlantıda tekrar), tek kayıt oluşmalı.
    $k='w'.$w.'-'.$i.'-'.bin2hex(random_bytes(4));
    $time('kayit',fn()=>$P(['op'=>'event.add','opKey'=>$k,'animal'=>$an['id'],'kind'=>'weight','at'=>$T('-'.mt_rand(1,600).' minutes'),'kg'=>mt_rand(300,700)]));
    $time('esitleme',fn()=>$P(['op'=>'event.add','opKey'=>$k,'animal'=>$an['id'],'kind'=>'weight','at'=>$T('-5 minutes'),'kg'=>500]));
    $ak='a'.$k;
    $time('kayit',fn()=>$P(['op'=>'admin.record','opKey'=>$ak,'animal'=>$an['id'],'product'=>'oksi','productName'=>'Oksitetrasiklin LA (yük)','route'=>'IM','qty'=>0,'at'=>$T('-'.mt_rand(1,600).' minutes'),'milkH'=>96,'meatH'=>28*24,'wdSource'=>'Prospektüs (yük testi)','device'=>'cihaz-'.$w]));
    $time('esitleme',fn()=>$P(['op'=>'admin.record','opKey'=>$ak,'animal'=>$an['id'],'product'=>'oksi','productName'=>'Oksitetrasiklin LA (yük)','route'=>'IM','qty'=>0,'at'=>$T('-1 minutes'),'milkH'=>96,'meatH'=>28*24,'device'=>'cihaz-'.$w]));
    // Eşitleme: aynı toplu sünger işlemi bütün süreçlerden aynı anahtarla gönderilir → her hayvana tek kayıt.
    if ($i%5===0) $time('esitleme',fn()=>$P(['op'=>'sync.bulk','opKey'=>'ortak-sunger-'.intdiv($i,5),'kind'=>'sync_in','animals'=>$cfg['ewes'][intdiv($i,5)%count($cfg['ewes'])],'at'=>$T('-2 days'),'aygit'=>'sunger','days'=>12]));
    if ($i%4===0) $time('rapor',fn()=>$lv->get($actor,['view'=>'reports','from'=>$T('-90 days'),'to'=>$T('now')]));
    if ($i%6===0) $time('rapor',fn()=>$lv->get($actor,['view'=>'summary']));
  }
  echo json_encode(['lat'=>$lat,'err'=>$err]);
  exit(0);
}

/* ---------------- hazırlık ---------------- */
(new Installer($db,dirname(__DIR__)))->install('Yük Test','05551000160','lvload@example.test','Lv-load-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('d',32)); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000160','Lv-load-secret-42','192.0.2.160',$now);
$dealer=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=$work->actor($dealer,$now);
$d=$work->read($dealer,$now); $s=$d['state'];
$s->products=[(object)['id'=>'oksi','branch'=>'merkez','name'=>'Oksitetrasiklin LA (yük)','sku'=>'OX','barcode'=>'','category'=>'İlaç','track'=>'Hayır','stock'=>'0','min'=>'0','price'=>'300','unit'=>'Şişe']];
$api->save($dealer,$actor['membership_id'],$now,(object)['revision'=>$d['revision'],'state'=>$s]);
$P=fn(array $b)=>$lv->post($actor,json_decode(json_encode($b)));
$farms=$pilot?20:4; $perFarm=$pilot?250:150; $workers=$pilot?8:6; $rounds=$pilot?60:15;
$t0=microtime(true);
$animals=[]; $ewes=[]; $n=0;
for($f=0;$f<$farms;$f++){
  $sheep=$f%4===3;
  $fid=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Yük işletmesi '.($f+1).' (sentetik)','kind'=>$sheep?'koyun':'sut'])['id'];
  $db->beginTransaction(); $grp=[];
  for($i=0;$i<$perFarm;$i++){ $n++;
    $a=$P(['op'=>'animal.save','farm'=>$fid,'species'=>$sheep?'koyun':'sigir','sex'=>$i%9===0?'E':'D','tag'=>$sheep?sprintf('TR77%07d',$n):sprintf('TR7700%08d',$n),'birth'=>'2022-0'.(1+$i%9).'-01','group'=>'G'.($i%5)]);
    $animals[]=['id'=>$a['id'],'tag'=>$sheep?sprintf('TR77%07d',$n):sprintf('TR7700%08d',$n)];
    if($sheep && $i%9!==0 && count($grp)<12) $grp[]=$a['id'];
    // Geçmiş: her hayvana birkaç olay (tartım, süt), rapor ve arama gerçekçi hacimde çalışsın.
    for($e=0;$e<($pilot?6:3);$e++) $P(['op'=>'event.add','opKey'=>bin2hex(random_bytes(8)),'animal'=>$a['id'],'kind'=>(!$sheep && $i%9!==0 && $e%2)?'milk':'weight','at'=>$T('-'.(10+$e*20).' days'),'kg'=>300+$e*10,'liters'=>20+$e]);
  }
  $db->commit(); if($grp) $ewes[]=$grp;
}
$seed=round(microtime(true)-$t0,1);
ok($ewes!==[],'Koyun grubu oluşmadı');
$cfgFile=tempnam(sys_get_temp_dir(),'lvload'); file_put_contents($cfgFile,json_encode(['actor'=>$actor,'animals'=>$animals,'ewes'=>$ewes,'rounds'=>$rounds]));
$events0=(int)$db->query('SELECT COUNT(*) FROM lv_event')->fetchColumn();

/* ---------------- eşzamanlı yük ---------------- */
$procs=[]; $t1=microtime(true);
for($w=0;$w<$workers;$w++){
  $pp=proc_open([PHP_BINARY,'-d','memory_limit=512M',__FILE__,'worker',$cfgFile,(string)$w],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
  $procs[]=[$pp,$pipes];
}
$lat=['arama'=>[],'kayit'=>[],'esitleme'=>[],'rapor'=>[]]; $errs=[];
foreach($procs as [$pp,$pipes]){
  $out=stream_get_contents($pipes[1]); $se=stream_get_contents($pipes[2]); $rc=proc_close($pp);
  $r=json_decode($out,true);
  ok($rc===0 && is_array($r),'İşçi süreç çöktü: '.substr($se.$out,0,600));
  foreach($r['lat'] as $k=>$v) $lat[$k]=array_merge($lat[$k],$v);
  $errs=array_merge($errs,$r['err']);
}
$wall=round(microtime(true)-$t1,1); @unlink($cfgFile);
ok($errs===[],'Yük altında hata: '.implode(' | ',array_slice($errs,0,5)));

/* ---------------- bütünlük ---------------- */
$q=fn(string $sql)=>(int)$db->query($sql)->fetchColumn();
$expectedEvents=$workers*$rounds;
ok($q("SELECT COUNT(*) FROM lv_event WHERE kind='weight' AND op_key LIKE 'w%'")===$expectedEvents,'Tekrar gönderilen olaylar çift kaydedildi veya kayboldu');
ok($q("SELECT COUNT(*) FROM lv_admin WHERE op_key LIKE 'aw%'")===$expectedEvents,'Tekrar gönderilen uygulamalar çift kaydedildi veya kayboldu');
ok($q("SELECT COUNT(*) FROM (SELECT animal_id FROM lv_event WHERE kind='sync_in' AND voided=0 GROUP BY animal_id HAVING COUNT(*)>1) x")===0,'Aynı hayvana iki sünger takıldı (eşzamanlı toplu işlem)');
ok($q("SELECT COUNT(*) FROM lv_admin WHERE milk_until IS NULL AND milk_h IS NOT NULL")===0,'Arınma bitişi hesaplanmadan kayıt');
$pct=function(array $v,float $p){ if(!$v) return 0; sort($v); return round($v[(int)floor((count($v)-1)*$p)],1); };
$line=[]; foreach($lat as $k=>$v) $line[]=sprintf('%s n=%d p50=%sms p95=%sms', $k, count($v), $pct($v,.5), $pct($v,.95));
// Kalkan eşiği cömerttir (paylaşımlı makine); asıl ölçüm pilot çalıştırmada raporlanır.
ok($pct($lat['arama'],.95)<($pilot?1500:3000) && $pct($lat['kayit'],.95)<($pilot?2000:4000) && $pct($lat['rapor'],.95)<($pilot?6000:10000),'Yük altında yanıt süresi sınırı aşıldı: '.implode('; ',$line));
printf("büyükbaş yük: tamam — %d işletme, %d hayvan, %d olay (hazırlık %ss), %d eşzamanlı süreç × %d tur, %ss\n  %s\n",
  $farms,count($animals),$events0,$seed,$workers,$rounds,$wall,implode("\n  ",$line));
