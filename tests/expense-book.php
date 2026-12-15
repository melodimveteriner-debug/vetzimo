<?php
declare(strict_types=1);
// Gider defteri (Muhasebe → Giderler) ve gelir-gider analizi:
// - personel (Kasa ve Muhasebe izni olmasa da) kategorili gider girer; satır sunucuda kendi şubesine, tek satır olarak eklenir;
//   mali deftere (finance_entry, eksi tutar) ve denetim izine yazılır; tutar "1.250,50" gibi Türkçe biçimde de girilebilir;
// - doğrulama: liste dışı kategori, ileri tarih, sıfır/aşırı tutar, gelir türüne gider kategorisi, personelin 31 günden eski gideri reddedilir;
// - aynı istek kimliği (çift tıklama / ağ tekrarı) ikinci satır açmaz; personel yalnız kendi girişlerini görür, toplamları göremez;
// - bayi yöneticisi şube seçmeden giremez (çok şubede), hasta sahibi ve başka klinik giremez;
// - paralel: 10 süreç aynı anda farklı gider, 5 süreç aynı istek kimliğiyle gönderir → tam 11 satır, revizyon ve defter tutarlı;
// - İşletme analizi giderleri kategori/grupla verir, zaman çizelgesinde net kâr, maliyet, diğer gelir ve grup kırılımı vardır;
// - kaynak denetimi: API yolu, sınıf yüklemesi, istemci sayfaları (Borçlular, Giderler, Gelir-Gider), Kasa'da gider, 13 dil.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,ExpenseBook,BusinessReport,WorkspaceRepository,ClinicRecords};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$tz=new DateTimeZone('Europe/Istanbul');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',$tz))->getTimestamp();

if (($argv[1]??'')==='entry') {
  $db=Database::connect($dsn,'root',''); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $actor=json_decode((string)getenv('VZ_ACTOR'),true);
  try { $r=(new ExpenseBook($db))->entry($actor,(object)json_decode((string)getenv('VZ_BODY'),true),(int)$argv[2]); echo !empty($r['duplicate'])?'D':'K'; }
  catch (Throwable $e) { echo 'E'.$e->getCode().':'.$e->getMessage(); }
  exit(0);
}
function par(array $jobs,int $t): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  foreach ($jobs as $i=>[$a,$b]) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'entry',(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,
    array_merge(getenv(),['VZ_ACTOR'=>json_encode($a),'VZ_BODY'=>json_encode($b),'VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException('alt süreç hatası: '.$err); }
  return $res;
}
function fails(callable $f,int $code,string $label): void {
  try { $f(); } catch (RuntimeException $e) { ok($e->getCode()===$code,"$label: beklenen $code, gelen ".$e->getCode().' '.$e->getMessage()); return; }
  throw new RuntimeException("$label: hata bekleniyordu");
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Gider Defteri Test','05551000521','gdt@example.test','Gdt-test-secret-5252');
$login=new DealerLogin($db,str_repeat('g',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000521','Gdt-test-secret-5252','192.0.2.52',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($cookies,$now); $p=(string)$boss['partner_id'];
$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif']];
$s->clients[]=(object)['id'=>'c1','branch'=>'merkez','name'=>'Test Sahibi','phone'=>'05551000522'];
$s->patients[]=(object)['id'=>'p1','branch'=>'merkez','name'=>'Pamuk','species'=>'Kedi','sex'=>'Dişi','owner'=>'c1'];
$s->sales[]=(object)['id'=>'sale-1','branch'=>'merkez','date'=>'2026-12-10','client'=>'c1','patient'=>'p1','detail'=>'Muayene','amount'=>'5000.00','paid'=>'5000.00','method'=>'Nakit','items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>'5000.00','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']],JSON_UNESCAPED_UNICODE),'createdAt'=>gmdate('c',$now-3600)];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-oth','OTH6','Diğer Klinik','oth6@example.test',1,NOW(),NOW())")->execute();

$mk=function(string $id,string $role,string $branch,string $modules='{}',string $partner='') use ($db,$p) {
  $db->prepare("INSERT INTO identity_account(id,kind,identifier,blocked) VALUES (?,'phone',?,0)")->execute(['a-'.$id,'0555'.random_int(1000000,9999999)]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,?,'active')")->execute([$id,'a-'.$id,$partner?:$p,$role,$branch,'Test '.$id,$modules]);
};
$A=fn(string $id,string $role,string $branch,string $modules='{}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>$id,'account_id'=>'a-'.$id,'role'=>$role,'branch_id'=>$branch,'name'=>'Test '.$id,'identifier'=>'','modules'=>$modules];
$mk('m-ayse','staff','merkez'); $mk('m-veli','staff','merkez'); $mk('m-kuzey','staff','kuzey'); $mk('m-kasa','staff','merkez','{"expenses":"read","reports":"read","sales":"read","overviewSales":"read"}');
$mk('m-odealer','dealer','','{}','p-oth');
for ($i=1;$i<=15;$i++) $mk('m-p'.$i,'staff',$i%2?'merkez':'kuzey');
$ayse=$A('m-ayse','staff','merkez'); $veli=$A('m-veli','staff','merkez'); $kuzey=$A('m-kuzey','staff','kuzey'); $kasa=$A('m-kasa','staff','merkez','{"expenses":"read","reports":"read","sales":"read","overviewSales":"read"}');
$book=new ExpenseBook($db);
$state=fn()=>(new WorkspaceRepository($db))->load('partner:'.$p)['state'];
$rows=fn()=>array_values(array_filter($state()->expenses??[],fn($r)=>isset($r->category)));
$today='2026-12-14';

// 1) Personel girişi: Türkçe tutar biçimi, kendi şubesi, mali defter
ok(!ExpenseBook::canView($ayse) && ExpenseBook::canView($kasa) && ExpenseBook::canView($boss),'görme yetkisi: personel hayır, Kasa ve Muhasebe izinli personel ve patron evet');
$r=$book->entry($ayse,(object)['category'=>'Kira','amount'=>'12.500,50','method'=>'Havale','date'=>'2026-12-01','detail'=>'Aralık kirası','vendor'=>'Mülk Sahibi','docNo'=>'DK-12','period'=>'2026-12','recurring'=>'Evet'],$now);
ok($r['ok'] && empty($r['duplicate']),'personel gideri kaydedilmeli');
$row=$rows()[0];
ok($row->branch==='merkez' && $row->type==='Gider' && $row->amount==='12500.50' && $row->group==='Sabit giderler' && $row->category==='Kira','satır alanları: '.json_encode($row,JSON_UNESCAPED_UNICODE));
ok($row->detail==='Kira · Aralık kirası' && $row->source==='Personel girişi' && $row->createdById==='m-ayse' && $row->recurring==='Evet' && $row->period==='2026-12' && $row->vendor==='Mülk Sahibi','açıklama/kaynak/tekrar alanları');
$fe=$db->prepare("SELECT amount_cents,branch_id FROM finance_entry WHERE partner_id=? AND source_type='expenses' AND source_id=?"); $fe->execute([$p,$row->id]); $f=$fe->fetch(PDO::FETCH_ASSOC);
ok($f && (int)$f['amount_cents']===-1250050 && $f['branch_id']==='merkez','mali defter satırı eksi tutarla yazılmalı');
$au=$db->prepare("SELECT COUNT(*) FROM clinic_audit WHERE partner_id=? AND action='expense.entered'"); $au->execute([$p]); ok((int)$au->fetchColumn()===1,'denetim izi');
// Araç yakıtı: plaka/litre/km
$book->entry($kuzey,(object)['category'=>'Yakıt (araç)','amount'=>'2400','method'=>'Kart','date'=>$today,'plate'=>'34 abc 123','liters'=>'52,5','km'=>'84210'],$now);
$fuel=array_values(array_filter($rows(),fn($r)=>$r->category==='Yakıt (araç)'))[0];
ok($fuel->branch==='kuzey' && $fuel->plate==='34 ABC 123' && $fuel->liters==='52.5' && $fuel->km==='84210' && $fuel->amount==='2400.00' && $fuel->group==='Araç','yakıt satırı: '.json_encode($fuel,JSON_UNESCAPED_UNICODE));

// 2) Doğrulama
fails(fn()=>$book->entry($ayse,(object)['category'=>'Uydurma','amount'=>'10'],$now),422,'liste dışı kategori');
fails(fn()=>$book->entry($ayse,(object)['category'=>'Su','amount'=>'10','date'=>'2026-12-20'],$now),422,'ileri tarih');
fails(fn()=>$book->entry($ayse,(object)['category'=>'Su','amount'=>'0'],$now),422,'sıfır tutar');
fails(fn()=>$book->entry($ayse,(object)['category'=>'Su','amount'=>'20000000'],$now),422,'aşırı tutar');
fails(fn()=>$book->entry($ayse,(object)['category'=>'Su','amount'=>'1,2,3'],$now),422,'bozuk tutar');
fails(fn()=>$book->entry($ayse,(object)['category'=>'Su','amount'=>'10','type'=>'Gelir'],$now),422,'gelir türüne gider kategorisi');
fails(fn()=>$book->entry($ayse,(object)['category'=>'Su','amount'=>'10','method'=>'Bitcoin'],$now),422,'yöntem');
fails(fn()=>$book->entry($ayse,(object)['category'=>'Su','amount'=>'10','vatRate'=>'18'],$now),422,'KDV oranı');
fails(fn()=>$book->entry($ayse,(object)['category'=>'Su','amount'=>'10','date'=>'2026-10-01'],$now),422,'personel 31 günden eski');
$book->entry($kasa,(object)['category'=>'Su','amount'=>'310,40','date'=>'2026-10-01','vatRate'=>'20'],$now); // yetkili personel eski tarihli girebilir
$book->entry($boss,(object)['category'=>'Kira geliri','type'=>'Gelir','amount'=>'1500','branch'=>'merkez','date'=>'2026-12-05'],$now);
fails(fn()=>$book->entry($boss,(object)['category'=>'Elektrik','amount'=>'10'],$now),422,'çok şubede bayi şube seçmeli');
fails(fn()=>$book->entry($boss,(object)['category'=>'Elektrik','amount'=>'10','branch'=>'yok'],$now),422,'olmayan şube');
fails(fn()=>$book->entry(['role'=>'customer','partner_id'=>$p,'account_id'=>'x','membership_id'=>'x'],(object)['category'=>'Elektrik','amount'=>'10'],$now),403,'hasta sahibi');
fails(fn()=>$book->entry($A('m-odealer','dealer','','{}','p-oth'),(object)['category'=>'Elektrik','amount'=>'10'],$now),404,'başka klinik (çalışma alanı yok)');
// Personel şube alanını değiştirerek başka şubeye yazamaz
$book->entry($ayse,(object)['category'=>'Elektrik','amount'=>'845,10','branch'=>'kuzey','date'=>$today],$now);
$el=array_values(array_filter($rows(),fn($r)=>$r->category==='Elektrik'))[0]; ok($el->branch==='merkez','personel yalnız kendi şubesine yazar');

// 3) Aynı istek kimliği
$req=bin2hex(random_bytes(16));
$a=$book->entry($veli,(object)['category'=>'Yemek','amount'=>'640','requestId'=>$req],$now); $b=$book->entry($veli,(object)['category'=>'Yemek','amount'=>'640','requestId'=>$req],$now);
ok(!empty($b['duplicate']) && $a['id']===$b['id'],'aynı istek kimliği ikinci satır açmamalı');
ok(count(array_filter($rows(),fn($r)=>$r->category==='Yemek'))===1,'tek yemek satırı');

// 4) Personel yalnız kendi girişlerini görür
$mine=$book->mine($ayse,$now);
ok(!$mine['canView'] && count($mine['own'])===2 && !array_filter($mine['own'],fn($o)=>($o['category']??'')==='Yemek'),'personel yalnız kendi 2 girişini görmeli');
ok(!isset($mine['total']) && !isset($mine['all']) && isset($mine['groups']['Araç']) && in_array('SGK primi',$mine['groups']['Personel'],true),'toplam/başkalarının kaydı dönmez, kategoriler döner');
ok(count($book->mine($boss,$now)['branches'])===2 && $book->mine($kasa,$now)['canView'],'bayi şube listesi, yetkili görme bayrağı');

// 5) Paralel: 10 farklı gider + 5 süreç aynı istek kimliği
$before=count($rows()); $rev0=(new WorkspaceRepository($db))->revision('partner:'.$p);
$cats=['Elektrik','Su','Doğalgaz','İnternet','SGK primi','Maaş','Muhasebe / mali müşavir','Tıbbi atık bertarafı','Lastik','Reklam (internet / sosyal medya)'];
$jobs=[]; for ($i=1;$i<=10;$i++) $jobs[]=[$A('m-p'.$i,'staff',$i%2?'merkez':'kuzey'),['category'=>$cats[$i-1],'amount'=>(string)(100*$i).',25','method'=>'Nakit','requestId'=>bin2hex(random_bytes(16))]];
$same=bin2hex(random_bytes(16)); for ($i=11;$i<=15;$i++) $jobs[]=[$A('m-p11','staff','merkez'),['category'=>'Temizlik','amount'=>'75','requestId'=>$same]];
$res=par($jobs,$now);
$k=count(array_filter($res,fn($x)=>$x==='K')); $d=count(array_filter($res,fn($x)=>$x==='D'));
ok($k===11 && $d===4,'paralel sonuç: '.implode(',',$res));
ok(count($rows())===$before+11,'paralel sonrası tam 11 yeni satır');
ok((new WorkspaceRepository($db))->revision('partner:'.$p)===$rev0+11,'revizyon satır sayısı kadar artmalı');
$ids=array_map(fn($r)=>$r->id,$rows()); ok(count($ids)===count(array_unique($ids)),'satır kimlikleri benzersiz');
$fc=$db->prepare("SELECT COUNT(*) FROM finance_entry WHERE partner_id=? AND source_type='expenses'"); $fc->execute([$p]); ok((int)$fc->fetchColumn()===count($rows()),'defter satırı = gider satırı');
// Tam kaydetme yolu hâlâ çalışır (istemci kaydı + eklenen satırlar birlikte)
$data=$work->read($cookies,$now); $s=$data['state']; ok(count(array_filter($s->expenses,fn($r)=>isset($r->category)))===count($rows()),'istemci okuması tüm gider satırlarını görmeli');
$s->expenses[]=(object)['id'=>'cli-1','branch'=>'merkez','date'=>$today,'method'=>'Nakit','type'=>'Gider','detail'=>'Kırtasiye ve baskı · toner','category'=>'Kırtasiye ve baskı','amount'=>'420.00'];
$api->save($cookies,$boss['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);
ok(count($rows())===$before+12,'istemciden kategorili gider kaydı');

// 6) İşletme analizi: kategori, grup, aylık kırılım
$rep=(new BusinessReport($db))->build($boss,'2026-01-01','2026-12-31','');
ok($rep['grain']==='month','yıllık görünüm aylık');
$cat=array_column($rep['expenseCategories'],null,'name');
ok(isset($cat['Kira']) && $cat['Kira']['group']==='Sabit giderler' && $cat['Kira']['amount']===1250050,'kira kategorisi');
ok(isset($cat['Kırtasiye ve baskı']) && $cat['Yakıt (araç)']['group']==='Araç','istemci ve şube kategorileri');
$dec=array_values(array_filter($rep['timeline'],fn($t)=>$t['key']==='2026-12'))[0];
ok(isset($dec['net'],$dec['cost'],$dec['income'],$dec['supplier'],$dec['netProfit']) && $dec['income']===150000 && $dec['revenue']>=500000,'aralık satırı: '.json_encode($dec));
$g=(array)$dec['groups']; ok(($g["Sabit giderler"]??0)===1250050 && ($g["Araç"]??0)===330025,"aralık grup kırılımı: ".json_encode($g,JSON_UNESCAPED_UNICODE));
ok($dec['netProfit']===$dec['profit']-$dec['expenses']+$dec['income'],"net kâr formülü: ".json_encode($dec));
ok($rep['staffExpenseEntries']>=12,'personel girişi sayısı');
$oct=array_values(array_filter($rep['timeline'],fn($t)=>$t['key']==='2026-10'))[0]; ok($oct['expenses']===31040,'ekim su gideri');
ok($rep['kpi']['otherIncome']===150000,'diğer gelir');

// 7) Kaynak denetimi
$root=dirname(__DIR__);
$idx=file_get_contents($root.'/public/index.php');
ok(str_contains($idx,"'ExpenseBook'") && str_contains($idx,'~^/api/expense-book(?:/(entry))?$~D') && str_contains($idx,'$expenseBook->entry($actor,(object)input(8_000),$now)'),'API yolu ve sınıf yüklemesi');
ok(preg_match('~/api/expense-book.{0,900}HTTP_X_VETNET_SCOPE~s',$idx)===1,'POST kapsam başlığı denetimi');
$app=file_get_contents($root.'/public/app.js');
foreach (['"borclular"','"giderler"','"gelir-gider"'] as $route) ok(substr_count($app,$route)>=6,"$route sayfası 6+ yerde kayıtlı olmalı");
ok(str_contains($app,'import("./accounting.js?v=') && str_contains($app,'mountAccounting('),'muhasebe modülü yüklenmeli');
$acc=file_get_contents($root.'/public/accounting.js');
foreach (ExpenseBook::GROUPS as $grp=>$list) { ok(str_contains($acc,'"'.$grp.'"'),"istemci grup $grp"); foreach ($list as $c) ok(str_contains($acc,'"'.$c.'"'),"istemci kategori $c"); }
foreach (ExpenseBook::INCOME as $c) ok(str_contains($acc,'"'.$c.'"'),"istemci gelir kategorisi $c");
ok(str_contains($acc,'/api/expense-book/entry') && str_contains($acc,'/api/clinic/business-report') && str_contains($acc,'requestId'),'istemci uçları ve istek kimliği');
ok(is_file($root.'/public/accounting.css'),'stil dosyası');
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lang) {
  $j=json_decode(file_get_contents($root."/public/ui-copy/$lang.json"),true);
  foreach (['Borçlular','Giderler','Gelir-Gider Analizi','Kârlılık','Ciro','Sabit giderler','Yakıt (araç)','SGK primi','Gider ekle','Personel girişi'] as $key) ok(isset($j[$key]) && $j[$key]!=='','çeviri eksik: '.$lang.' '.$key);
}
echo "expense-book: tamam\n";
