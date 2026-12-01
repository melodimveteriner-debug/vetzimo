<?php
declare(strict_types=1);
// Finans: çift tahsilat/satış engeli (onayla geçer, 2 dk sonra serbest), bölünmüş ödeme (tek kayıtta birden çok yöntem),
// POS gün sonu mutabakatı (kart toplamı, fark, komisyon), fiyat teklifi (sahip onayı; 6 eşzamanlı yanıttan yalnız biri).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,FinanceOps};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Finans Test','05551000146','finans@example.test','Finans-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('e',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000146','Finans-test-secret-42','192.0.2.140',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$day=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
$iso=fn(int $t)=>gmdate('Y-m-d\TH:i:s.000\Z',$t);
$save(function($s) use($day,$iso,$now){
  $s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ödeme Sahibi','phone'=>'05551000147']];
  $s->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Fındık','species'=>'Köpek','sex'=>'Erkek','owner'=>'c1']];
  $s->sales=[(object)['id'=>'s1','branch'=>'merkez','date'=>$day,'client'=>'c1','patient'=>'p1','detail'=>'Ameliyat','amount'=>'3000.00','paid'=>'500.00','method'=>'Kart','items'=>json_encode([['name'=>'Ameliyat','quantity'=>'1','price'=>'3000.00','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']],JSON_UNESCAPED_UNICODE),'createdAt'=>$iso($now-60)]];
});
$col=fn(string $id,string $amount,string $method,int $t,bool $dup=false)=>(object)array_filter(['id'=>$id,'branch'=>'merkez','sale'=>'s1','date'=>$day,'amount'=>$amount,'method'=>$method,'notes'=>'','createdAt'=>$iso($t),'duplicateOk'=>$dup?'1':null],fn($v)=>$v!==null);
// Bölünmüş ödeme: tek kayıtta 3 yöntem
$save(function($s) use($col,$now){ array_push($s->collections,$col('k1','400.00','Nakit',$now),$col('k2','600.00','Kart',$now),$col('k3','100.00','Havale',$now)); });
ok(count($work->read($dealer,$now)['state']->collections)===3,'Bölünmüş ödeme kaydedilmedi');
// Çift tahsilat: aynı satış+tutar+yöntem 2 dk içinde → 409, onayla geçer, onay alanı kayda yazılmaz
$msg=fails(fn()=>$save(function($s) use($col,$now){ $s->collections[]=$col('k4','400.00','Nakit',$now+30); }),'Çift tahsilat kabul edildi',409);
ok(str_contains($msg,'Çift tahsilat'),'Mesaj hatalı');
fails(fn()=>$save(function($s) use($col,$now){ array_push($s->collections,$col('k5','50.00','Nakit',$now),$col('k6','50.00','Nakit',$now)); }),'Aynı kayıtta iki özdeş tahsilat geçti',409);
$save(function($s) use($col,$now){ $s->collections[]=$col('k4','400.00','Nakit',$now+30,true); });
$k4=array_column($work->read($dealer,$now)['state']->collections,null,'id')['k4']; ok(!isset($k4->duplicateOk),'Onay alanı kayda yazıldı');
// Çift satış
fails(fn()=>$save(function($s) use($day,$iso,$now){ $s->sales[]=(object)['id'=>'s2','branch'=>'merkez','date'=>$day,'client'=>'c1','patient'=>'p1','detail'=>'Ameliyat','amount'=>'3000.00','paid'=>'0','method'=>'Nakit','items'=>json_encode([['name'=>'Ameliyat','quantity'=>'1','price'=>'3000.00','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']],JSON_UNESCAPED_UNICODE),'createdAt'=>$iso($now-500)]; }),'Çift satış kabul edildi',409);
// POS mutabakatı: kart = satış ilk tahsilatı 500 + k2 600 = 1100
$pos=$work->pos($dealer,$now,null,'merkez',$day);
ok($pos['system']['total']===110000 && count($pos['system']['rows'])===2,'Kart toplamı hatalı: '.$pos['system']['total']);
$pos=$work->pos($dealer,$now,(object)['branch'=>'merkez','day'=>$day,'pos'=>'1080.00','commission'=>'21.60','note'=>'Z raporu'],'','');
ok($pos['history'][0]['diff']===-2000 && $pos['history'][0]['net']===105840,'Fark/net hatalı');
fails(fn()=>$work->pos($dealer,$now,(object)['branch'=>'merkez','day'=>$day,'pos'=>'10','commission'=>'20'],'',''),'Komisyon POS tutarını aştı',422);
fails(fn()=>$work->pos($dealer,$now,null,'merkez','2999-01-01'),'Gelecek gün kabul edildi',422);
// Fiyat teklifi
$q=$work->quote($dealer,$now,(object)['action'=>'create','patient'=>'p1','title'=>'Diş tedavisi','days'=>7,'options'=>[
  ['name'=>'Temel','items'=>[['name'=>'Diş taşı temizliği','qty'=>1,'price'=>'1500']]],
  ['name'=>'Önerilen','discount'=>10,'items'=>[['name'=>'Diş taşı temizliği','qty'=>1,'price'=>'1500'],['name'=>'Diş çekimi','qty'=>2,'price'=>'750']]]]],'','https://vet.example');
fails(fn()=>$work->quote($dealer,$now,(object)['action'=>'create','patient'=>'p1','options'=>[['name'=>'Boş','items'=>[]]]],'','https://x'),'Kalemsiz teklif kabul edildi',422);
$tok=substr($q['url'],strlen('https://vet.example/teklif/'));
$html=FinanceOps::quotePage($db,$tok,$now); ok(str_contains($html,'2.700,00 ₺') && str_contains($html,'Diş çekimi'),'Teklif sayfası/indirimli toplam hatalı');
fails(fn()=>FinanceOps::decide($db,$tok,['signer'=>'Ali Veli','choice'=>'1'],$now),'Onay kutusu olmadan kabul edildi',422);
$script=__DIR__.'/finance-ops-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,FinanceOps}; $db=Database::connect(getenv("VETNET_TEST_DSN"),"root","");
try{ FinanceOps::decide($db,$argv[1],["signer"=>"Sahip ".$argv[2],"choice"=>(string)((int)$argv[2]%2),"consent"=>"1"],time()); echo "ok"; } catch(Throwable $e){ echo "no"; }');
$procs=[]; $out=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$tok,(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes); $out[$i]=$pipes[1]; }
$res=[]; foreach($procs as $i=>$p){ $res[]=stream_get_contents($out[$i]); proc_close($p); }
unlink($script);
ok(count(array_filter($res,fn($r)=>$r==='ok'))===1,'Eşzamanlı teklif onayında tek kazanan yok: '.implode(',',$res));
$list=$work->quote($dealer,$now,null,'p1','https://x')['quotes'];
ok($list[0]['status']==='Onaylandı' && $list[0]['chosen']!==null && str_starts_with($list[0]['signer'],'Sahip'),'Teklif durumu işlenmedi');
fails(fn()=>FinanceOps::decide($db,$tok,['signer'=>'Geç','decision'=>'reject'],$now),'Yanıtlanmış teklif değişti',410);
echo "finans: tamam\n";
