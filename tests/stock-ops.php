<?php
declare(strict_types=1);
// Stok: zayiat, sayım farkı (eksik/fazla), şubeler arası transfer sunucu doğrulamasından geçer; hareketsiz stok değişimi
// ve negatif bakiye reddedilir; 6 eşzamanlı çıkışta (stok 3) tam 3 işlem kazanır, stok hiçbir zaman eksiye düşmez.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m): string { try { $fn(); } catch (RuntimeException $e) { return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Stok Test','05551000116','stok@example.test','Stok-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('b',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000116','Stok-test-secret-42','192.0.2.110',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$day=gmdate('Y-m-d',$now); $past=gmdate('Y-m-d',$now-40*86400); $future=gmdate('Y-m-d',$now+200*86400);
$mv=fn($lot,int $d,string $reason,string $src)=>(object)['id'=>bin2hex(random_bytes(8)),'branch'=>$lot->branch,'product'=>$lot->product,'lot'=>$lot->id,'date'=>$GLOBALS['day'],'delta'=>(string)$d,'reason'=>$reason,'source'=>$src,'balance'=>$lot->remaining];
$sum=function($s,$pid){ $t=0; foreach($s->stockLots as $l) if($l->product===$pid) $t+=(int)$l->remaining; foreach($s->products as $p) if($p->id===$pid) $p->stock=(string)$t; };
$save(function($s) use($past,$future,$day){
  $s->branches[]=(object)['id'=>'sube2','name'=>'Şube 2','city'=>'Bursa','status'=>'Aktif'];
  $s->products=[(object)['id'=>'ilac','branch'=>'merkez','name'=>'Amoksisilin 250 mg','sku'=>'AMX-250','barcode'=>'8690000000250','category'=>'İlaç','track'=>'Evet','stock'=>'0','min'=>'2','price'=>'120','unit'=>'Kutu']];
  $s->stockLots=[]; $s->stockMoves=[];
  foreach([['eski',$past,4,'60'],['yeni',$future,6,'70']] as [$id,$exp,$q,$buy]) {
    $l=(object)['id'=>$id,'branch'=>'merkez','product'=>'ilac','received'=>(string)$q,'remaining'=>(string)$q,'expiry'=>$exp,'serial'=>'S-'.$id,'supplier'=>'','supplierName'=>'Depo','buy'=>$buy,'sell'=>'120','date'=>$day,'reason'=>'Alış'];
    $s->stockLots[]=$l; $s->stockMoves[]=(object)['id'=>'m-'.$id,'branch'=>'merkez','product'=>'ilac','lot'=>$id,'date'=>$day,'delta'=>(string)$q,'reason'=>'Alış','source'=>'Manuel giriş','balance'=>(string)$q];
  }
  $s->products[0]->stock='10';
});
// 1) SKT geçen parti zayiat
$save(function($s) use($mv,$sum){ foreach($s->stockLots as $l) if($l->id==='eski'){ $q=(int)$l->remaining; $l->remaining='0'; $s->stockMoves[]=$mv($l,-$q,'Zayiat – SKT geçti · Stok kontrol','Manuel çıkış'); } $sum($s,'ilac'); });
$st=$work->read($dealer,$now)['state']; ok($st->products[0]->stock==='6','Zayiat sonrası stok 6 değil');
// 2) Hareketsiz stok değişimi ve eksi bakiye reddedilir
fails(fn()=>$save(function($s){ $s->products[0]->stock='99'; }),'Hareketsiz stok değişimi kabul edildi');
fails(fn()=>$save(function($s) use($mv,$sum){ foreach($s->stockLots as $l) if($l->id==='yeni'){ $l->remaining='-1'; $s->stockMoves[]=$mv($l,-7,'x','Manuel çıkış'); } $sum($s,'ilac'); }),'Eksi parti bakiyesi kabul edildi');
// 3) Sayım: eksik 1, sonra fazla 2 (yeni parti)
$save(function($s) use($mv,$sum){ foreach($s->stockLots as $l) if($l->id==='yeni'){ $l->remaining='5'; $s->stockMoves[]=$mv($l,-1,'Sayım farkı · eksik','Sayım farkı'); } $sum($s,'ilac'); });
$save(function($s) use($mv,$sum,$day){ $l=(object)['id'=>'sayim1','branch'=>'merkez','product'=>'ilac','received'=>'2','remaining'=>'2','expiry'=>'','serial'=>'','supplier'=>'','supplierName'=>'','buy'=>'70','sell'=>'120','date'=>$day,'reason'=>'Sayım fazlası']; $s->stockLots[]=$l; $s->stockMoves[]=$mv($l,2,'Sayım farkı · fazla','Sayım farkı'); $sum($s,'ilac'); });
ok($work->read($dealer,$now)['state']->products[0]->stock==='7','Sayım sonrası stok 7 değil');
// 4) Şube transferi: 3 kutu, hedefte ürün kartı otomatik
$save(function($s) use($mv,$sum,$day){
  $src=$s->products[0]; $dst=clone $src; $dst->id='ilac2'; $dst->branch='sube2'; $dst->stock='0'; $s->products[]=$dst;
  foreach($s->stockLots as $l) if($l->id==='yeni'){ $l->remaining=(string)((int)$l->remaining-3); $s->stockMoves[]=$mv($l,-3,'Transfer → Şube 2','Transfer'); $exp=$l->expiry; }
  $n=(object)['id'=>'tr1','branch'=>'sube2','product'=>'ilac2','received'=>'3','remaining'=>'3','expiry'=>$exp,'serial'=>'S-yeni','supplier'=>'','supplierName'=>'Depo','buy'=>'70','sell'=>'120','date'=>$day,'reason'=>'Transfer ← Merkez'];
  $s->stockLots[]=$n; $s->stockMoves[]=$mv($n,3,'Transfer ← Merkez','Transfer'); $sum($s,'ilac'); $sum($s,'ilac2');
});
$st=$work->read($dealer,$now)['state']; $p=array_column($st->products,null,'id');
ok($p['ilac']->stock==='4' && $p['ilac2']->stock==='3' && $p['ilac2']->branch==='sube2','Transfer bakiyeleri hatalı');
// 5) Eşzamanlı çıkış: merkezde 'yeni' partide 2 + 'sayim1' 2 = 4; 'sayim1'i 1'e indir → toplam 3
$save(function($s) use($mv,$sum){ foreach($s->stockLots as $l) if($l->id==='sayim1'){ $l->remaining='1'; $s->stockMoves[]=$mv($l,-1,'Klinik içi kullanım · test','Manuel çıkış'); } $sum($s,'ilac'); });
ok(array_column($work->read($dealer,$now)['state']->products,null,'id')['ilac']->stock==='3','Eşzamanlı test öncesi stok 3 değil');
$script=__DIR__.'/stock-ops-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DealerWorkspace,ClinicApi,SessionRepository};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new DealerWorkspace($db); $api=new ClinicApi($w); [$t,$d,$scope]=array_slice($argv,1);
$c=[SessionRepository::SESSION_COOKIE=>$t,SessionRepository::DEVICE_COOKIE=>$d];
for($k=0;$k<40;$k++){ try{ $x=$w->read($c,time()); $s=$x["state"]; $lot=null; foreach($s->stockLots as $l) if($l->product==="ilac" && (int)$l->remaining>0 && $l->branch==="merkez"){ $lot=$l; break; }
  if(!$lot){ echo "yok"; exit(0);} $lot->remaining=(string)((int)$lot->remaining-1);
  $s->stockMoves[]=(object)["id"=>bin2hex(random_bytes(8)),"branch"=>"merkez","product"=>"ilac","lot"=>$lot->id,"date"=>date("Y-m-d"),"delta"=>"-1","reason"=>"Stok çıkışı","source"=>"Manuel çıkış","balance"=>$lot->remaining];
  $t2=0; foreach($s->stockLots as $l) if($l->product==="ilac") $t2+=(int)$l->remaining; foreach($s->products as $p) if($p->id==="ilac") $p->stock=(string)$t2;
  $api->save($c,$scope,time(),(object)["revision"=>$x["revision"],"state"=>$s]); echo "ok"; exit(0);} catch(Throwable $e){ usleep(random_int(20000,90000)); } } echo "busy";');
$l=$login->signIn('05551000116','Stok-test-secret-42','192.0.2.111',$now); $procs=[]; $out=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$l['token'],$l['device'],$scope],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res=[]; foreach($procs as $i=>$pp){ $res[]=stream_get_contents($out[$i]); proc_close($pp); }
unlink($script);
$st=$work->read($dealer,$now)['state']; $p=array_column($st->products,null,'id');
$oks=count(array_filter($res,fn($r)=>$r==='ok'));
ok($oks===3 && $p['ilac']->stock==='0','Eşzamanlı çıkışta '.$oks.' kazanan, stok '.$p['ilac']->stock.' ('.implode(',',$res).')');
foreach($st->stockLots as $lot) ok((int)$lot->remaining>=0,'Eksi parti oluştu');
echo "stok işlemleri: tamam\n";
