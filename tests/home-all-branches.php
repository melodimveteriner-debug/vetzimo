<?php
declare(strict_types=1);
// DB1: Ana sayfa (Klinik Nabzı) "Bugünkü ciro / Bu ay ciro" ve Muhasebe kartı "Bugün / Bu ay tahsilat"
// bayi yöneticisinde ayrı veri gruplarındaki TÜM şubelerin toplamını göstermeli (tarayıcıda yalnız açık şubenin
// verisi vardır; toplam sunucudaki iş raporundan gelir). Şube yöneticisi ve personel yalnız kendi şubesini görür.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,BusinessReport};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$day=date('Y-m-d'); $first=date('Y-m-01');
$col=function(array $r,string $d): int { foreach(($r['timeline']??[]) as $t) if(($t['key']??'')===$d) return (int)$t['collected']; return -1; };
if (($argv[1]??'')==='view') {
  $db=Database::connect($dsn,'root',''); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $r=(new BusinessReport($db))->build(json_decode((string)getenv('VZ_ACTOR'),true),$first<$day?$first:$day,$day,$argv[2]===''?'':$argv[2]);
  echo $col($r,$day); exit(0);
}
$now=time();
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Toplam Test','05551000881','toplam@example.test','Toplam-test-secret-42');
$login=new DealerLogin($db,str_repeat('t',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000881','Toplam-test-secret-42','192.0.2.81',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($cookies,$now); $p=(string)$boss['partner_id'];
$data=$work->read($cookies,$now); $s=$data['state'];
// İki ayrı veri grubu (sharedWith yok): tarayıcı Merkez açıkken Kuzey'in satışları yüklenmez.
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif'],(object)['id'=>'eski','name'=>'Eski','status'=>'Pasif']];
$s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Örnek Müşteri','phone'=>'05550000801'],(object)['id'=>'c2','branch'=>'kuzey','name'=>'Kuzey Müşteri','phone'=>'05550000802']];
$S=fn(string $id,string $br,string $amt,string $paid,string $cl)=>(object)['id'=>$id,'branch'=>$br,'client'=>$cl,'date'=>$day,'amount'=>$amt,'paid'=>$paid,'method'=>'Nakit','detail'=>'Muayene',
  'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>$amt,'vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'discount'=>'0','discountType'=>'GenelToplamTL'];
$s->sales=[$S('m1','merkez','600.00','600.00','c1'),$S('m2','merkez','400.00','0','c1'),$S('k1','kuzey','1650.00','1650.00','c2')];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);
$db->prepare("INSERT INTO identity_account(id,kind,identifier,blocked) VALUES ('a-kbm','phone','05559998811',0)")->execute();
$db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES ('m-kbm','a-kbm',?,'branch','kuzey','Kuzey Yönetici','{}','active')")->execute([$p]);
$kbm=['partner_id'=>$p,'membership_id'=>'m-kbm','account_id'=>'a-kbm','role'=>'branch','branch_id'=>'kuzey','name'=>'Kuzey Yönetici','identifier'=>'','modules'=>'{"reports":"read","sales":"read","overviewSales":"read"}'];
$rep=new BusinessReport($db); $from=$first<$day?$first:$day;
// 1) Bayi yöneticisi, şube boş (= tüm şubeler): bugün tahsil edilen 600 + 1650 (tahsil edilmeyen 400 sayılmaz)
ok($col($rep->build($boss,$from,$day,''),$day)===225000,'tüm şubeler bugünkü tahsilat yanlış: '.$col($rep->build($boss,$from,$day,''),$day));
ok($col($rep->build($boss,$from,$day,'merkez'),$day)===60000,'Merkez yanlış');
ok($col($rep->build($boss,$from,$day,'kuzey'),$day)===165000,'Kuzey yanlış');
// 2) Şube yöneticisi "tüm şubeler" isteyemez: yalnız kendi şubesi
ok($col($rep->build($kbm,$from,$day,''),$day)===165000,'şube yöneticisi başka şubenin tahsilatını gördü');
// 3) Eşzamanlı: 8 süreç aynı anda tüm şubeler / şube görünümlerini ister, hepsi doğru ve tutarlı
$want=[''=>225000,'merkez'=>60000,'kuzey'=>165000]; $keys=array_keys($want); $procs=[];$pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
for($i=0;$i<8;$i++){$b=$keys[$i%3];$procs[$i]=[$b,proc_open([PHP_BINARY,__FILE__,'view',$b],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($boss),'VZ_GO'=>$go]))];}
foreach($procs as $i=>[$b,$pr]){$out=trim((string)stream_get_contents($pipes[$i][1]));$err=trim((string)stream_get_contents($pipes[$i][2]));proc_close($pr);ok($err===''&&(int)$out===$want[$b],"eşzamanlı ($b): $out $err");}
// 4) İstemci: ana sayfa ve Muhasebe kartı bayi yöneticisinde sunucu toplamını kullanır; diğer rollerde yerel hesap
$js=(string)file_get_contents(dirname(__DIR__).'/public/app.js');
// Tarayıcı app.js'i modül (strict) olarak yükler: sözdizimi modül kipinde de geçerli olmalı.
$tmp=tempnam(sys_get_temp_dir(),'vzapp').'.mjs'; file_put_contents($tmp,$js); exec('node --check '.escapeshellarg($tmp).' 2>&1',$o2,$rc); @unlink($tmp);
ok($rc===0,'app.js modül kipinde sözdizimi hatası: '.implode(' ',array_slice($o2,0,4)));
foreach(['function vzHnAllOn(){return S.role==="dealer"','async function vzHnAllLoad(t)','/api/clinic/business-report?from=','&branch=','data-hn-money','data-hn-finsum','function vzHnMoney(today)','function vzHnFinSum(t,rec)','tiles.push(...vzHnMoney(today))','if(money)sum=vzHnFinSum(t,rec);'] as $n) ok(substr_count($js,$n)>=1,"app.js eksik: $n");
// İlk çizim bu tanımdan önce çalışır: let/const olursa TDZ hatası, başlatıcılı var olursa yüklenen değer sıfırlanır.
ok(preg_match('/^var vzHnAll;$/m',$js) && !preg_match('/\b(let|const) vzHnAll\b/',$js),'vzHnAll tembel başlatılmıyor (ana sayfa çöker)');
ok(substr_count($js,'function vzHnAllLoad(')===1 && substr_count($js,'function vzHnMoney(')===1 && substr_count($js,'function vzHnFinSum(')===1,'ana sayfa toplam işlevleri mükerrer');
ok(str_contains((string)file_get_contents(dirname(__DIR__).'/public/clinic-experience.css'),'.hn-fin-sum small.hn-scope'),'Tüm şubeler etiketi stili yok');
foreach(glob(dirname(__DIR__).'/public/ui-copy/*.json') as $f){$j=json_decode((string)file_get_contents($f),true); ok(!empty($j['Tüm şubeler']),basename($f).' çevirisi eksik: Tüm şubeler');}
echo "home-all-branches: tamam (bayi yöneticisi ana sayfa + Muhasebe kartı tüm şubeler toplamı, şube yöneticisi kendi şubesi, 8 eşzamanlı süreç)\n";
