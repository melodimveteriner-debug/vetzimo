<?php
declare(strict_types=1);
// Büyükbaş satış akışı: satış formunda müşterinin işletmeleri ve hayvanları (müşteri bağı, telefon, ad, doğrudan işletme),
// şube ve bayi ayrımı, arşivli işletme gizli, satış kaydında hayvan alanlarının doğrulanması (geçersiz kimlik / uzun etiket 422),
// partisi açılmamış (Excel ile girilmiş) ilacın büyükbaş uygulamasında "Mevcut stok" partisiyle kullanılması ve
// 10 eşzamanlı uygulamada stoğun eksiye düşmemesi, tek parti açılması, ürün stoğu = parti bakiyesi kuralının korunması.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,Livestock};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN');

// ---- alt süreç: aynı anda "Mevcut stok" partisinden uygulama (kilit çakışmasında arayüz gibi yeniden dener)
if (($argv[1]??'')==='adm') {
  $db=Database::connect($dsn,'root',''); $lv=new Livestock($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $a=json_decode((string)getenv('VZ_ACTOR'),true); $arg=json_decode((string)getenv('VZ_ARG')); $i=(int)$argv[2]; $out='';
  for ($try=0;$try<20;$try++) {
    try {
      $lv->post($a,(object)['op'=>'admin.record','opKey'=>substr(md5('lv-sale-par-'.$i),0,20),'animal'=>$arg->animals[$i],'product'=>'enro','productName'=>'Enrofloksasin (sentetik)','route'=>'IM','qty'=>1,'lot'=>'initial-enro','at'=>$arg->at,'milkH'=>72,'meatH'=>240,'wdSource'=>'Prospektüs (test)']);
      $out='A'; break;
    } catch (RuntimeException $e) { if ($e->getCode()===409) { usleep(random_int(2000,20000)); continue; } $out='E'.$e->getCode(); break; }
  }
  echo $out===''?'T':$out; exit(0);
}
function par(int $n,array $actor,array $arg): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  for ($i=0;$i<$n;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'adm',(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_ARG'=>json_encode($arg),'VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException('alt süreç hatası: '.$err); }
  return $res;
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Büyükbaş Satış Test','05551000281','lvsale@example.test','Lv-sale-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('c',32)); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=[SessionRepository::SESSION_COOKIE=>($l=$login->signIn('05551000281','Lv-sale-secret-42','192.0.2.181',$now))['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=$work->actor($cookies,$now); $scope=$actor['membership_id']; $p=$actor['partner_id'];
$save=function(callable $edit) use($work,$api,$cookies,$scope,$now){ $d=$work->read($cookies,$now); $s=$d['state']; $edit($s); return $api->save($cookies,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$tz=new DateTimeZone('Europe/Istanbul'); $T=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d H:i:s');
$day=(new DateTimeImmutable('today',$tz))->format('Y-m-d'); $future=(new DateTimeImmutable('+300 days',$tz))->format('Y-m-d');
$iso=fn(int $t)=>gmdate('Y-m-d\TH:i:s.000\Z',$t);

// Müşteriler + Excel ile girilmiş (partisiz) ilaç
$save(function($s) use($future){
  $s->clients[]=(object)['id'=>'cf1','branch'=>'merkez','name'=>'Sentetik Çiftçi Bir','phone'=>'0532 111 22 33','email'=>'','address'=>''];
  $s->clients[]=(object)['id'=>'cf2','branch'=>'merkez','name'=>'Sentetik Çiftçi İki','phone'=>'05440000000','email'=>'','address'=>''];
  $s->products[]=(object)['id'=>'enro','branch'=>'merkez','name'=>'Enrofloksasin (sentetik)','sku'=>'EN','barcode'=>'','category'=>'İlaç','track'=>'Evet','stock'=>'6','min'=>'0','price'=>'150','unit'=>'Şişe','batch'=>'EXC-01','expiry'=>$future];
  $s->products[]=(object)['id'=>'serv','branch'=>'merkez','name'=>'Saha muayenesi','sku'=>'SM','barcode'=>'','category'=>'Hizmet','track'=>'Hayır','stock'=>'0','min'=>'0','price'=>'500','unit'=>'Adet'];
});
$lv=new Livestock($db);
$P=fn(array $b)=>$lv->post($actor,json_decode(json_encode($b+['opKey'=>bin2hex(random_bytes(10))])));
$G=fn(array $q)=>$lv->get($actor,$q);

// İşletmeler: müşteri bağlı, aynı telefon (farklı yazım), aynı ad, başka müşterinin, başka şubenin, arşivli
$fLink=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'A Bağlı Çiftlik (sentetik)','kind'=>'sut','clientId'=>'cf1','ownerName'=>'Başka Ad','phone'=>''])['id'];
$fPhone=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'B Telefon Çiftliği (sentetik)','kind'=>'besi','ownerName'=>'X Y','phone'=>'+90 (532) 111-22-33'])['id'];
$fName=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'C Ad Ağılı (sentetik)','kind'=>'koyun','ownerName'=>'Sentetik Çiftçi Bir','phone'=>''])['id'];
$fOther=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'D Komşu (sentetik)','kind'=>'sut','ownerName'=>'Sentetik Çiftçi İki','phone'=>'05440000000'])['id'];
$fBranch=$P(['op'=>'farm.save','branch'=>'sube2','name'=>'E Diğer Şube (sentetik)','kind'=>'sut','clientId'=>'cf1','ownerName'=>'Sentetik Çiftçi Bir'])['id'];
$fArch=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'F Arşiv (sentetik)','kind'=>'sut','clientId'=>'cf1'])['id'];
$P(['op'=>'farm.archive','id'=>$fArch]);
$cows=[]; for($i=0;$i<10;$i++) $cows[]=$P(['op'=>'animal.save','farm'=>$fLink,'species'=>'sigir','sex'=>'D','tag'=>sprintf('TR%010d',5810000000+$i),'birth'=>'2021-02-01','group'=>'Sağmal'])['id'];
$sheep=$P(['op'=>'animal.save','farm'=>$fName,'species'=>'koyun','sex'=>'D','tag'=>'TR5820000001','birth'=>'2022-02-01','group'=>'Sağmal'])['id'];
$sold=$P(['op'=>'animal.save','farm'=>$fPhone,'species'=>'sigir','sex'=>'E','tag'=>'TR5830000001','birth'=>'2023-02-01','group'=>'Besi'])['id'];
$P(['op'=>'animal.save','farm'=>$fOther,'species'=>'sigir','sex'=>'D','tag'=>'TR5840000001','birth'=>'2021-02-01']);
$db->prepare("UPDATE lv_animal SET status='satildi' WHERE partner_id=? AND id=?")->execute([$p,$sold]);
// Başka bayide aynı telefon ve aynı müşteri kimliği: asla görünmemeli
$db->prepare("INSERT INTO lv_farm(partner_id,id,branch,name,kind,reg_no,owner_name,phone,address,notes,client_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())")
   ->execute([str_repeat('f',32),bin2hex(random_bytes(12)),'merkez','Başka Bayi Çiftliği (sentetik)','sut','','Sentetik Çiftçi Bir','05321112233','','','cf1']);

$names=fn(array $r)=>array_column($r['farms'],'name');
$t=$G(['view'=>'saleTargets','client'=>'cf1','phone'=>'05321112233','name'=>'Sentetik Çiftçi Bir','branch'=>'merkez']);
ok($names($t)===['A Bağlı Çiftlik (sentetik)','B Telefon Çiftliği (sentetik)','C Ad Ağılı (sentetik)'],'Müşterinin işletmeleri hatalı: '.implode(', ',$names($t)));
$byF=array_column($t['farms'],null,'id');
ok(count($byF[$fLink]['animals'])===10 && count($byF[$fName]['animals'])===1 && $byF[$fName]['animals'][0]['species']==='Koyun','Hayvan listesi/tür etiketi hatalı');
ok($byF[$fPhone]['animals']===[],'Satılmış hayvan satış listesinde');
ok(!$t['more'],'Kısaltma bayrağı yanlış');
$t2=$G(['view'=>'saleTargets','client'=>'cf1']);
ok(in_array('E Diğer Şube (sentetik)',$names($t2),true) && !in_array('F Arşiv (sentetik)',$names($t2),true),'Tüm şubeler / arşiv ayrımı hatalı');
ok(!in_array('Başka Bayi Çiftliği (sentetik)',$names($t2),true),'Başka bayinin işletmesi göründü');
ok($G(['view'=>'saleTargets','client'=>'','phone'=>'','name'=>'ab'])['farms']===[],'Boş/kısa ölçütle işletme döndü');
ok($names($G(['view'=>'saleTargets','farm'=>$fOther]))===['D Komşu (sentetik)'],'Doğrudan işletme seçimi çalışmadı');
ok($G(['view'=>'saleTargets','farm'=>"x' OR 1=1 -- "])['farms']===[],'Geçersiz işletme kimliği kabul edildi');
$q=$G(['view'=>'saleTargets','client'=>'cf1','branch'=>'merkez','q'=>'5810000003']);
ok(count(array_merge(...array_column($q['farms'],'animals')))===1,'Küpe araması hatalı');
// Şube personeli yalnız kendi şubesini görür
$staff=$actor; $staff['role']='staff'; $staff['branch']='sube2'; $staff['branches']=['sube2'];
try { $ts=$lv->get($staff,['view'=>'saleTargets','client'=>'cf1','branch'=>'merkez']); ok(!in_array('A Bağlı Çiftlik (sentetik)',$names($ts),true),'Şube dışı işletme personelde göründü'); } catch (RuntimeException $e) { ok(in_array($e->getCode(),[403,422],true),'Şube kısıtı beklenmedik hata: '.$e->getMessage()); }

// Satış kaydı: hayvan alanları doğrulanır, geçerli kayıt saklanır
$sale=fn(string $id,array $x)=>(object)(['id'=>$id,'branch'=>'merkez','date'=>$day,'client'=>'cf1','patient'=>'','detail'=>'Saha muayenesi','amount'=>'500.00','paid'=>'0','method'=>'Nakit',
  'items'=>json_encode([['name'=>'Saha muayenesi','quantity'=>'1','price'=>'500.00','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']],JSON_UNESCAPED_UNICODE),'createdAt'=>$iso($now-60)]+$x);
fails(fn()=>$save(function($s) use($sale){ $s->sales[]=$sale('lvs-bad',['animal'=>"1' OR '1"]); }),'Geçersiz hayvan kimliği kabul edildi',422);
fails(fn()=>$save(function($s) use($sale){ $s->sales[]=$sale('lvs-bad2',['farm'=>['x']]); }),'Dizi işletme kabul edildi',422);
fails(fn()=>$save(function($s) use($sale,$cows){ $s->sales[]=$sale('lvs-bad3',['animal'=>$cows[0],'animalLabel'=>str_repeat('Ç',241)]); }),'Uzun etiket kabul edildi',422);
$save(function($s) use($sale,$cows,$fLink){ $s->sales[]=$sale('lvs-ok',['animal'=>$cows[0],'farm'=>$fLink,'animalLabel'=>'TR5810000000 · Sığır — A Bağlı Çiftlik (sentetik)']); });
$saved=null; foreach($work->read($cookies,$now)['state']->sales as $r) if($r->id==='lvs-ok') $saved=$r;
ok($saved && $saved->animal===$cows[0] && $saved->farm===$fLink && $saved->patient==='' && str_contains($saved->animalLabel,'TR5810000000'),'Hayvanlı satış saklanmadı');
// Aynı çiftçiye aynı kalem, farklı hayvan: çift satış sayılmaz; aynı hayvana tekrar: engellenir
$save(function($s) use($sale,$cows,$fLink){ $s->sales[]=$sale('lvs-ok2',['animal'=>$cows[1],'farm'=>$fLink,'animalLabel'=>'TR5810000001']); });
fails(fn()=>$save(function($s) use($sale,$cows,$fLink){ $s->sales[]=$sale('lvs-dup',['animal'=>$cows[0],'farm'=>$fLink,'animalLabel'=>'TR5810000000']); }),'Aynı hayvana çift satış geçti',409);
$save(function($s) use($sale,$fLink){ $s->sales[]=$sale('lvs-farm',['animal'=>'','farm'=>$fLink,'animalLabel'=>'A Bağlı Çiftlik (sentetik) · işletme geneli']); });

// Partisiz ilaç: ürün listesinde tek "Mevcut stok" partisi; hizmet partisiz kalır
$prods=$G(['view'=>'products','branch'=>'merkez'])['products'];
$en=null; foreach($prods as $x) if(($x['id']??'')==='enro') $en=$x;
ok($en && count($en['lots'])===1 && $en['lots'][0]['id']==='initial-enro' && $en['lots'][0]['remaining']===6 && $en['lots'][0]['serial']==='EXC-01','Partisiz ilaç için sanal parti yok: '.json_encode($en,JSON_UNESCAPED_UNICODE));
fails(fn()=>$P(['op'=>'admin.record','animal'=>$cows[0],'product'=>'enro','productName'=>'Enrofloksasin (sentetik)','route'=>'IM','qty'=>1,'lot'=>'initial-baska','at'=>$T('-5 minutes')]),'Başka ürünün sanal partisi kabul edildi',422);

// 10 eşzamanlı uygulama, stok 6: tam 6 başarılı, 4 "yetersiz stok"; tek parti; stok = parti bakiyesi = 0
$res=par(10,$actor,['animals'=>$cows,'at'=>$T('-10 minutes')]);
$cnt=fn(string $v)=>count(array_filter($res,fn($x)=>$x===$v));
ok($cnt('A')===6 && $cnt('E422')===4,'Eşzamanlı stok düşümü hatalı: '.implode(',',$res));
$st=$work->read($cookies,$now)['state'];
$lots=array_values(array_filter($st->stockLots,fn($x)=>$x->product==='enro'));
$prod=array_values(array_filter($st->products,fn($x)=>$x->id==='enro'))[0];
ok(count($lots)===1 && $lots[0]->id==='initial-enro' && (int)$lots[0]->received===6 && (int)$lots[0]->remaining===0 && (int)$prod->stock===0,'Parti/stok tutarsız: '.json_encode([$lots,$prod->stock],JSON_UNESCAPED_UNICODE));
ok(count(array_filter($st->stockMoves,fn($m)=>($m->product??'')==='enro' && ($m->source??'')==='Büyükbaş uygulaması'))===6,'Stok hareketi sayısı hatalı');
// Tekrar gönderim yeni düşüm yapmaz
$again=par(2,$actor,['animals'=>$cows,'at'=>$T('-10 minutes')]);
ok(count(array_filter($again,fn($x)=>$x==='A' || $x==='E422'))===2,'Tekrar gönderim hatalı: '.implode(',',$again));
$st2=$work->read($cookies,$now)['state'];
ok((int)array_values(array_filter($st2->products,fn($x)=>$x->id==='enro'))[0]->stock===0,'Tekrar gönderim stoğu bozdu');
// İptal stoğu partiye geri koyar, ürün stoğu ile eşit kalır
$adm=$db->prepare("SELECT id FROM lv_admin WHERE partner_id=? AND lot_id='initial-enro' AND voided_at IS NULL ORDER BY id LIMIT 1"); $adm->execute([$p]); $aid=(string)$adm->fetchColumn();
ok($aid!=='','Uygulama kaydı bulunamadı');
{
  $P(['op'=>'admin.void','id'=>$aid,'reason'=>'Test: yanlış hayvan']);
  $st3=$work->read($cookies,$now)['state'];
  $l3=array_values(array_filter($st3->stockLots,fn($x)=>$x->id==='initial-enro'))[0]; $p3=array_values(array_filter($st3->products,fn($x)=>$x->id==='enro'))[0];
  ok((int)$l3->remaining===1 && (int)$p3->stock===1,'İptal stoğu geri koymadı');
}
// Parti artık kalıcı: ürün listesinde ikinci sanal parti oluşmaz
$en2=null; foreach($G(['view'=>'products','branch'=>'merkez'])['products'] as $x) if(($x['id']??'')==='enro') $en2=$x;
ok(count(array_filter($en2['lots']??[],fn($x)=>str_starts_with($x['id'],'initial-')))<=1,'İkinci sanal parti oluştu');

echo "livestock-sale: GEÇTİ\n";
