<?php
declare(strict_types=1);
// Kayıtlı satış düzeltmesi: müşteri sonradan eklenir, ödeme yöntemi (kart→nakit), fatura no ve notlar düzeltilir;
// tutar, kalem, tarih değişmez; kasaya girmeyen yöntemlere geçilemez; tahsilatın yöntemi düzeltilir; denetim kaydı
// yazılır; aynı sürümden 5 eşzamanlı düzeltmeden yalnız biri kaydolur (diğerleri çakışma alır, veri bozulmaz).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,Commerce};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$boot=function() use ($dsn) {
    $db=Database::connect($dsn,'root','');$now=time();
    $l=(new DealerLogin($db,str_repeat('e',32)))->signIn('05551000611','Duzeltme-test-4242','192.0.2.171',$now);
    $cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
    $actor=(new Commerce($db))->packageActor((new IdentityApi($db))->actor($cookies,$now));
    return [$db,$cookies,$actor,new DealerWorkspace($db),$now];
};
if (($argv[1] ?? '')==='child') {
    [$db,$cookies,$actor,$work,$now]=$boot();
    $d=json_decode($argv[2]);
    try { $r=(new ClinicApi($work))->save($cookies,$actor['membership_id'],$now,$d); echo $r===null?'C':'S'; } catch (RuntimeException $e) { echo 'E'.$e->getMessage(); }
    exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Düzeltme Test','05551000611','duz@example.test','Duzeltme-test-4242');
[$db,$cookies,$actor,$work,$now]=$boot();$api=new ClinicApi($work);
$save=function(callable $edit) use ($work,$api,$cookies,$actor,$now) { $d=$work->read($cookies,$now);$st=$d['state'];$edit($st);return $api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$d['revision'],'state'=>$st]); };
$err=function(callable $edit) use ($save) { try { $save($edit); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };
$save(function($st){
    $st->clients[]=(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Kaya','phone'=>'05321112233'];
    $st->patients[]=(object)['id'=>'p1','branch'=>'merkez','name'=>'Mırnav','owner'=>'c1','species'=>'Kedi'];
    $st->sales[]=(object)['id'=>'s1','branch'=>'merkez','client'=>'','date'=>'2026-11-01','amount'=>'500','paid'=>'300','detail'=>'Muayene','method'=>'Kart',
        'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>'500','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'stockAllocations'=>'[]'];
    $st->collections[]=(object)['id'=>'k1','branch'=>'merkez','sale'=>'s1','date'=>'2026-11-02','amount'=>'100','method'=>'Kart'];
});
$sale=fn($st)=>array_values(array_filter($st->sales,fn($s)=>$s->id==='s1'))[0];
// İzinli düzeltme: müşteri + hasta sonradan, kart → nakit, fatura no, not; tahsilat yöntemi kart → havale
$save(function($st) use ($sale){ $s=$sale($st);$s->client='c1';$s->patient='p1';$s->method='Nakit';$s->invoice='F-12';$s->publicNotes='Teşekkürler';$s->correctedBy='Test';
    foreach($st->collections as $c) if($c->id==='k1') $c->method='Havale'; });
$st=$work->read($cookies,$now)['state'];$s=$sale($st);
ok($s->client==='c1' && $s->method==='Nakit' && $s->invoice==='F-12' && $s->amount==='500' && $s->paid==='300','Düzeltme kaydedilmedi');
ok(array_column($st->collections,'method','id')['k1']==='Havale','Tahsilat yöntemi düzeltilmedi');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_audit WHERE action IN ('sales.corrected','collections.corrected')")->fetchColumn()===2,'Denetim kaydı yazılmadı');
// Yasak: tutar, ilk tahsilat, tarih, kalem, kasaya girmeyen yönteme geçiş
foreach ([['amount','600'],['paid','400'],['date','2026-11-05'],['items',json_encode([['name'=>'Aşı','quantity'=>'1','price'=>'500','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']])],['method','İndirim']] as [$f,$v])
    ok(str_contains($err(function($st) use ($sale,$f,$v){ $sale($st)->$f=$v; }),'değiştirilemez'),"$f değiştirilebildi");
ok(str_contains($err(function($st){ foreach($st->collections as $c) if($c->id==='k1') $c->amount='150'; }),'değiştirilemez'),'Tahsilat tutarı değiştirilebildi');
ok(str_contains($err(function($st){ foreach($st->collections as $c) if($c->id==='k1') $c->method='Borç silme'; }),'değiştirilemez'),'Tahsilat kasaya girmeyen yönteme çevrildi');
// Başka müşterinin hastası seçilemez
$save(function($st){ $st->clients[]=(object)['id'=>'c2','branch'=>'merkez','name'=>'Ali Can','phone'=>'05321112244']; });
ok($err(function($st) use ($sale){ $sale($st)->client='c2'; })!=='','Hasta başka müşteriye bağlıyken kaydedildi');
// 5 eşzamanlı düzeltme (aynı sürüm): yalnız biri kaydolur
$d=$work->read($cookies,$now);$procs=[];$pp=[];
for($k=0;$k<5;$k++){ $st=unserialize(serialize($d['state']));$sale($st)->invoice='EŞ-'.$k;
    $procs[]=proc_open([PHP_BINARY,__FILE__,'child',json_encode(['revision'=>$d['revision'],'state'=>$st])],[1=>['pipe','w'],2=>['pipe','w']],$pp[$k],null,['VETNET_TEST_DSN'=>$dsn]); }
$outs=[];foreach($procs as $k=>$p){$outs[]=stream_get_contents($pp[$k][1]);$e=stream_get_contents($pp[$k][2]);proc_close($p);ok($e==='','Alt süreç: '.$e);}
ok(count(array_filter($outs,fn($o)=>$o==='S'))===1,'Eşzamanlı düzeltmede birden fazla kayıt: '.implode(',',$outs));
$s=$sale($work->read($cookies,$now)['state']);
ok(str_starts_with($s->invoice,'EŞ-') && $s->amount==='500','Eşzamanlı düzeltme sonucu bozuk');
echo "Satış düzeltme testleri geçti\n";
