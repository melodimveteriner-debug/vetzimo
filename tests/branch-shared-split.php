<?php
declare(strict_types=1);
// Ortak kayıt kullanan şubeler (sharedWith): işlemler veri şubesine yazılır, fiziksel şube "site" / "atBranch" alanındadır.
// Patron ekranı, iş raporu (şube ligi, şube süzgeci, satış listesi) ve kasalar her şubeyi ayrı göstermeli; hiçbir şube 0 kalmamalı,
// hiçbir işlem iki şubeye birden sayılmamalı. Hekimin kayıtlı şubesi yalnız işaretsiz (eski) kayıtlarda kullanılır.
// CF1: ciro ve kasa ise satışı yapan tek şubeli personelin BUGÜNKÜ şubesine yazılır (moneySite); klinik kayıtlar siteOf ile kalır.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,BossBoard,BusinessReport};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$tz=new DateTimeZone('Europe/Istanbul');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',$tz))->getTimestamp();
if (($argv[1]??'')==='view') {
  $db=Database::connect($dsn,'root',''); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $o=(new BossBoard($db))->overview(json_decode((string)getenv('VZ_ACTOR'),true),['branch'=>$argv[2],'fresh'=>'1'],$now);
  echo (int)$o['finance']['today']['revenue']; exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Şube Test','05551000771','sube@example.test','Sube-test-secret-42');
$login=new DealerLogin($db,str_repeat('s',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000771','Sube-test-secret-42','192.0.2.71',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($cookies,$now); $p=(string)$boss['partner_id'];
$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'guney','name'=>'Güney','status'=>'Aktif','sharedWith'=>'merkez'],
  (object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif']];
$s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Örnek Müşteri','phone'=>'05550000701'],(object)['id'=>'c2','branch'=>'kuzey','name'=>'Kuzey Müşteri','phone'=>'05550000702']];
$S=fn(string $id,string $br,string $amt,array $x=[],string $cl='c1')=>(object)(['id'=>$id,'branch'=>$br,'client'=>$cl,'date'=>'2026-12-14','amount'=>$amt,'paid'=>$amt,'method'=>'Nakit','detail'=>'Muayene',
  'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>$amt,'vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'discount'=>'0','discountType'=>'GenelToplamTL']+$x);
$s->sales=[
  $S('m1','merkez','1000.00',['site'=>'merkez']),
  $S('m2','merkez','200.00',['clinician'=>'Ayşe Test']),                        // işaretsiz eski kayıt, hekim Merkez'de → Merkez
  $S('g1','merkez','500.00',['site'=>'guney','clinician'=>'Ayşe Test']),        // Güney'de girildi ama hekim bugün Merkez personeli → ciro Merkez (CF1)
  $S('g2','merkez','300.00',['atBranch'=>'guney']),                              // istemci atBranch yazdı, site yok → Güney
  $S('g3','merkez','150.00',['clinician'=>'Güney Hekim']),                        // işaretsiz eski kayıt, hekim yalnız Güney'de → Güney
  $S('k1','kuzey','400.00',[],'c2'),
];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);
$mk=function(string $id,string $role,string $branch,string $name) use ($db,$p) {
  $db->prepare("INSERT INTO identity_account(id,kind,identifier,blocked) VALUES (?,'phone',?,0)")->execute(['a-'.$id,'0555'.random_int(1000000,9999999)]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,'{}','active')")->execute([$id,'a-'.$id,$p,$role,$branch,$name]);
};
$mk('m-ayse','staff','merkez','Ayşe Test'); $mk('m-ghek','staff','guney','Güney Hekim');
$mk('m-gbm','branch','guney','Güney Yönetici');
$gbm=['partner_id'=>$p,'membership_id'=>'m-gbm','account_id'=>'a-m-gbm','role'=>'branch','branch_id'=>'guney','name'=>'Güney Yönetici','identifier'=>'','modules'=>'{"reports":"read","sales":"read","overviewSales":"read"}'];
$bb=new BossBoard($db);
$today=fn(array $a,string $b)=>(int)$bb->overview($a,['branch'=>$b,'fresh'=>'1'],$now)['finance']['today']['revenue'];
// 1) Patron ekranı şube şube
ok($today($boss,'')===255000,'tüm şubeler toplamı yanlış: '.$today($boss,''));
ok($today($boss,'merkez')===170000,'Merkez yanlış: '.$today($boss,'merkez'));
ok($today($boss,'guney')===45000,'Güney (ortak kayıtlı şube) yanlış: '.$today($boss,'guney'));
ok($today($boss,'kuzey')===40000,'Kuzey yanlış: '.$today($boss,'kuzey'));
ok($today($gbm,'')===45000,'Güney şube yöneticisi kendi şubesini göremedi: '.$today($gbm,''));
$lg=array_column($bb->overview($boss,['branch'=>'','fresh'=>'1'],$now)['finance']['branchLeague'],'revenue','id');
ok(($lg['merkez']??0)===170000 && ($lg['guney']??0)===45000 && ($lg['kuzey']??0)===40000,'şube ligi yanlış: '.json_encode($lg));
// 2) İş raporu satış listesi şube süzgeci
$rep=new BusinessReport($db);
$ids=fn(string $b)=>array_column($rep->sales($boss,'2026-12-14','2026-12-14',$b,1,50)['rows'],'id');
$g=$ids('guney'); sort($g); ok($g===['g2','g3'],'Güney satış listesi yanlış: '.json_encode($g));
$m=$ids('merkez'); sort($m); ok($m===['g1','m1','m2'],'Merkez satış listesi yanlış: '.json_encode($m));
// 3) Eşzamanlı: 6 süreç dört şube görünümünü aynı anda ister; her biri doğru ve tutarlı
$procs=[];$pipes=[];$go=sprintf('%.4f',microtime(true)+0.8);$want=[''=>255000,'merkez'=>170000,'guney'=>45000,'kuzey'=>40000];$keys=array_keys($want);
for($i=0;$i<8;$i++){$b=$keys[$i%4];$procs[$i]=[$b,proc_open([PHP_BINARY,__FILE__,'view',$b],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($boss),'VZ_GO'=>$go]))];}
foreach($procs as $i=>[$b,$pr]){$out=trim((string)stream_get_contents($pipes[$i][1]));$err=trim((string)stream_get_contents($pipes[$i][2]));proc_close($pr);ok($err===''&&(int)$out===$want[$b],"eşzamanlı görünüm ($b): $out $err");}
// 4) Tek kural (sunucu): açık işaret personel eşlemesinden önce gelir; başka veri grubuna asla yazılmaz
$grp=['merkez'=>'merkez','guney'=>'merkez','kuzey'=>'kuzey'];$staff=['güney hekim'=>'guney','ayşe test'=>'merkez'];
ok(BusinessReport::siteOf(['branch'=>'merkez','atBranch'=>'guney','clinician'=>'Ayşe Test'],$grp,$staff)==='guney','atBranch önceliği yok');
ok(BusinessReport::siteOf(['branch'=>'merkez','site'=>'guney','clinician'=>'Ayşe Test'],$grp,$staff)==='guney','site önceliği yok');
ok(BusinessReport::siteOf(['branch'=>'merkez','clinician'=>'Güney Hekim'],$grp,$staff)==='guney','işaretsiz eski kayıtta personel şubesi yok');
ok(BusinessReport::siteOf(['branch'=>'kuzey','clinician'=>'Güney Hekim'],$grp,$staff)==='kuzey','başka veri grubundaki personel şubesine yazıldı');
ok(BusinessReport::siteOf(['branch'=>'kuzey','site'=>'guney'],$grp,$staff)==='kuzey','başka veri grubundaki site işaretine yazıldı');
ok(BusinessReport::siteOf(['branch'=>'merkez','site'=>'merkez','clinician'=>'Güney Hekim'],$grp,$staff)==='merkez','açık site işareti personel eşlemesiyle ezildi');
// Ciro/kasa şubesi (CF1): tek şubeli personelin bugünkü şubesi; personeli bilinmeyen kayıtta siteOf; bilinmeyen şubeye asla
ok(BusinessReport::moneySite(['branch'=>'merkez','site'=>'merkez','clinician'=>'Güney Hekim'],$grp,$staff)==='guney','ciro personelin şubesine geçmedi');
ok(BusinessReport::moneySite(['branch'=>'kuzey','clinician'=>'Güney Hekim'],$grp,$staff)==='guney','ciro başka veri grubundaki yeni şubeye geçmedi');
ok(BusinessReport::moneySite(['branch'=>'merkez','atBranch'=>'guney','clinician'=>'Bilinmeyen'],$grp,$staff)==='guney','personeli bilinmeyen satışta fiziksel şube kuralı bozuldu');
ok(BusinessReport::moneySite(['branch'=>'merkez','clinician'=>'Silinmiş'],$grp,['silinmiş'=>'yok'])==='merkez','bilinmeyen şubeye yazıldı');
// 5) Aynı kural istemcide (app.js): vzSiteOf + vzYP (Genel Bakış ciro, kasa listesi, raporlar, muhasebe giderleri)
$js=(string)file_get_contents(dirname(__DIR__).'/public/app.js');
$grab=function(string $name) use ($js): string { $i=strpos($js,'function '.$name.'('); ok($i!==false,"$name yok"); $e=strpos($js,"\n",$i); return substr($js,$i,$e-$i); };
foreach (['vzCashByDay','ln','lu','Hd'] as $f) ok(str_contains($grab($f),'vzYP('),"$f şubeye göre ayrılmıyor");
ok(str_contains($js,'Po=()=>Yl({sales:vzYP("sales"),collections:vzYP("collections")'),'raporlar şubeye göre ayrılmıyor');
$node=trim((string)shell_exec('command -v node'));
if ($node!=='') {
  $code=$grab('vzSiteOf')."\n".$grab('vzGroupMulti')."\n".'let De=x=>String(x||"").trim().toLocaleLowerCase("tr"),Ge="merkez",Se="guney",vzStaffAllC={info:new Map([["güney hekim",{branchIds:["guney"]}],["ayşe test",{branchIds:["merkez"]}]])},U={branches:[{id:"merkez"},{id:"guney",sharedWith:"merkez"},{id:"kuzey"}]};'
    .'const r=[vzSiteOf({branch:"merkez",atBranch:"guney",clinician:"Ayşe Test"}),vzSiteOf({branch:"merkez",site:"guney",clinician:"Ayşe Test"}),vzSiteOf({branch:"merkez",clinician:"Güney Hekim"}),vzSiteOf({branch:"kuzey",clinician:"Güney Hekim"}),vzSiteOf({branch:"kuzey",site:"guney"}),vzSiteOf({branch:"merkez",site:"merkez",clinician:"Güney Hekim"}),vzGroupMulti()];console.log(JSON.stringify(r));';
  $f=tempnam(sys_get_temp_dir(),'vzsite'); file_put_contents($f,$code);
  $out=trim((string)shell_exec(escapeshellarg($node).' '.escapeshellarg($f).' 2>&1')); @unlink($f);
  ok($out==='["guney","guney","guney","kuzey","kuzey","merkez",true]','istemci şube kuralı sunucuyla aynı değil: '.$out);
}
echo "branch-shared-split: tamam (ortak kayıtlı şube ayrımı: patron ekranı, şube ligi, şube yöneticisi, satış listesi, eşzamanlı)\n";
