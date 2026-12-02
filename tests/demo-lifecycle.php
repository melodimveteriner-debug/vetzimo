<?php
declare(strict_types=1);
// Demo örnek verisinin yaşam döngüsü (zamanlanmış görev olmadan):
// - mevcut, örnek verisi olmayan demo: bayi uygulamayı açınca (ensureActive) eklenir; 8 eşzamanlı açılışta tek ekleme
// - ücretli/atanmış dönemi olan veya demosu bitmiş bayiye eklenmez
// - saatlik süpürme (sweepIfDue) eşzamanlı isteklerde yalnız bir kez çalışır; süresi biten demo kapanır, örnek veriler silinir
// - PayTR / havale ile pakete geçişte (SaasPayment) örnek veriler silinir, kullanıcının kendi kaydı kalır
use VetNet\Cpanel\{Database,Installer,DemoSeed,WorkspaceRepository,Commerce,PartnerLifecycle,SaasPayment};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
if (($argv[1] ?? '')==='open') { $db=Database::connect($dsn,'root',''); echo DemoSeed::ensureActive($db,$argv[2],time())?'1':'0'; exit; }
if (($argv[1] ?? '')==='sweep') { $db=Database::connect($dsn,'root',''); echo PartnerLifecycle::sweepIfDue($db,(int)$argv[2])?'1':'0'; exit; }
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Yaşam Test','05551000180','yasam@example.test','Yasam-test-secret-42');
$repo=new WorkspaceRepository($db); $commerce=new Commerce($db); $plan=array_key_first($commerce->catalog());
$tz=new DateTimeZone('Europe/Istanbul'); $today=new DateTimeImmutable('today',$tz); $d=fn(int $n)=>$today->modify(($n>=0?'+':'').$n.' days')->format('Y-m-d');
$now=time();
$mk=function(string $name) use ($db): string { $id=bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES (?,?,?,?,1,?,?)')->execute([$id,substr($id,0,8),$name,substr($id,0,8).'@example.test',gmdate('c'),gmdate('c')]); return $id; };
$term=fn(string $p,string $kind,string $s,string $e)=>$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute([$p,$plan,'Paket',$kind,$s,$e]);
$count=function(string $p) use ($repo): int { $st=$repo->load('partner:'.$p)['state']; $n=0; if (is_object($st)) foreach (get_object_vars($st) as $rows) if (is_array($rows)) foreach ($rows as $r) if (is_object($r) && ($r->demoSeed ?? '')==='1') $n++; return $n; };
$run=function(array $args,int $n): array { $procs=[];$pipes=[]; for($i=0;$i<$n;$i++){ $procs[$i]=proc_open([PHP_BINARY,__FILE__,...$args],[1=>['pipe','w'],2=>['pipe','w']],$pp); $pipes[$i]=$pp; }
    $out=[]; foreach($procs as $i=>$pr){ $out[]=trim(stream_get_contents($pipes[$i][1]).stream_get_contents($pipes[$i][2])); proc_close($pr); } return $out; };

// A) Örnek verisi eklenmemiş, etkin demo (güncellemeden önce açılmış demo gibi): bayinin çalışma alanı da önceden var
$a=$mk('Eski Demo Kliniği'); $term($a,'trial',$d(-5),$d(8));
$repo->save('partner:'.$a,0,(object)['version'=>1,'preferences'=>(object)['clinic'=>'Eski Demo'],'branches'=>[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif']],
    'clients'=>[(object)['id'=>'own-c1','branch'=>'merkez','name'=>'Kendi Müşterim','phone'=>'05551000181']],'patients'=>[]]);
ok($count($a)===0,'Başlangıçta örnek veri var');
$res=$run(['open',$a],8);
ok(count(array_filter($res,fn($x)=>$x==='1'))===1 && count(array_filter($res,fn($x)=>$x==='0'))===7,'Eşzamanlı açılışta sonuç hatalı: '.implode('|',$res));
$st=$repo->load('partner:'.$a)['state'];
ok(count($st->patients)===12 && DemoSeed::isSeeded($st) && $count($a)>200,'Açılışta örnek veri eklenmedi: '.count($st->patients));
ok((bool)array_filter($st->clients,fn($c)=>$c->id==='own-c1'),'Kullanıcının kendi kaydı silinmiş');
ok(!DemoSeed::ensureActive($db,$a,$now),'İkinci açılışta tekrar eklendi');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_pregnancy WHERE partner_id='$a'")->fetchColumn()===2,'Gebelik örnekleri yok');

// B) Eklenmemesi gerekenler: ücretli dönemli, atanmış dönemli, demosu bitmiş, henüz başlamamış, geçersiz kimlik
$paid=$mk('Ücretli'); $term($paid,'trial',$d(-3),$d(10)); $term($paid,'paid',$d(-3),$d(300));
$asg=$mk('Atanmış'); $term($asg,'assigned',$d(-3),$d(30));
$old=$mk('Bitmiş demo'); $term($old,'trial',$d(-20),$d(-1));
$fut=$mk('İleri tarihli'); $term($fut,'trial',$d(2),$d(15));
foreach ([$paid,$asg,$old,$fut] as $p) { ok(!DemoSeed::ensureActive($db,$p,$now),'Demo olmayan bayiye örnek eklendi'); ok($count($p)===0,'Örnek kayıt oluştu'); }
ok(!DemoSeed::ensureActive($db,"x' OR 1=1 --",$now),'Geçersiz kimlik kabul edildi');

// C) Saatlik süpürme: 8 eşzamanlı istekten yalnız biri çalıştırır; bir saat geçmeden tekrar çalışmaz
$exp=$mk('Süresi Biten Demo'); $term($exp,'trial',$d(-14),$d(2));
ok((new DemoSeed($db))->apply($repo,$exp,$now) && $count($exp)>200,'Süresi bitecek demoya örnek eklenmedi');
$db->prepare('UPDATE clinic_subscription SET ends_on=? WHERE partner_id=?')->execute([$d(-1),$exp]);  // demo dün bitti
$res=$run(['sweep',(string)$now],8);
ok(count(array_filter($res,fn($x)=>$x==='1'))===1,'Süpürme birden çok/hiç çalışmadı: '.implode('|',$res));
ok(!PartnerLifecycle::sweepIfDue($db,$now+600),'Bir saat dolmadan tekrar çalıştı');
ok((int)$db->query("SELECT active FROM partner_account WHERE id='$exp'")->fetchColumn()===0,'Süresi biten demo kapanmadı');
ok($count($exp)===0 && !DemoSeed::isSeeded($repo->load('partner:'.$exp)['state']),'Süresi biten demonun örnek verileri silinmedi');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_pregnancy WHERE partner_id='$exp'")->fetchColumn()===0 && (int)$db->query("SELECT COUNT(*) FROM clinic_consent WHERE partner_id='$exp'")->fetchColumn()===0,'Süresi biten demonun gebelik/onam örnekleri kaldı');
ok($count($a)>200,'Etkin demonun örnek verisi süpürmede silindi');
$sweptAt=(int)$db->query("SELECT UNIX_TIMESTAMP(updated_at) FROM center_management WHERE kind='lifecycle_sweep'")->fetchColumn();
ok(PartnerLifecycle::sweepIfDue($db,$sweptAt+3601),'Bir saat sonra tekrar çalışmadı');

// D) PayTR / havale ile pakete geçiş (SaasPayment): örnek veriler silinir, kendi kaydı kalır
$activate=new ReflectionMethod(SaasPayment::class,'activate');
$activate->invoke(new SaasPayment($db,str_repeat('k',32)),['id'=>0,'partner_id'=>$a,'plan_id'=>$plan,'plan_name'=>'Paket','period'=>'yearly','amount'=>100],$now);
$st=$repo->load('partner:'.$a)['state'];
ok($count($a)===0 && !DemoSeed::isSeeded($st),'Pakete geçişte örnek veriler silinmedi');
ok(count($st->clients)===1 && $st->clients[0]->id==='own-c1','Pakete geçişte kullanıcının kaydı silindi');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_pregnancy WHERE partner_id='$a'")->fetchColumn()===0,'Pakete geçişte gebelik örnekleri kaldı');
ok(!DemoSeed::ensureActive($db,$a,$now),'Ücretli bayiye örnek veri yeniden eklendi');
// E) Merkez tablosu ve elle ekle/kaldır: yönetici atamasıyla tanımlı eski demo, işareti olup kaydı silinmiş demo, ücretli bayi
$ov=array_column(DemoSeed::overview($db,$now),null,'id');
ok(isset($ov[$asg]) && !$ov[$asg]['auto'] && str_contains($ov[$asg]['reason'],'Yönetici ataması'),'Atanmış demo nedeni yazılmadı');
ok(!isset($ov[$paid]) && !isset($ov[$a]),'Ücretli bayi tabloda');
ok(isset($ov[$fut]) && str_contains($ov[$fut]['reason'],'geçerli dönemi yok'),'İleri tarihli neden yok');
$r=DemoSeed::force($db,$asg,'add',$now); ok($r['ok'] && $count($asg)>200,'Elle ekleme olmadı');
ok(array_column(DemoSeed::overview($db,$now),null,'id')[$asg]['patients']===12,'Tabloda hasta sayısı yanlış');
ok(str_contains(DemoSeed::force($db,$asg,'add',$now)['message'],'zaten'),'İkinci elle ekleme mesajı yanlış');
// İşaret var ama örnek kayıtlar silinmiş: otomatik eklenmez (kullanıcı silmiş olabilir), elle eklemede yeniden gelir
$st=$repo->load('partner:'.$asg); $s2=$st['state']; foreach (get_object_vars($s2) as $k=>$rows) if (is_array($rows)) $s2->$k=array_values(array_filter($rows,fn($x)=>!is_object($x)||($x->demoSeed??'')!=='1'));
$repo->save('partner:'.$asg,(int)$st['revision'],$s2); ok($count($asg)===0 && DemoSeed::isSeeded($repo->load('partner:'.$asg)['state']),'Silme hazırlığı olmadı');
ok(array_column(DemoSeed::overview($db,$now),null,'id')[$asg]['seeded']!=='','İşaret görünmüyor');
ok(DemoSeed::force($db,$asg,'add',$now)['ok'] && $count($asg)>200,'İşaretli ama boş demoya elle yeniden eklenmedi');
ok(str_contains(DemoSeed::force($db,$asg,'remove',$now)['message'],'kaldırıldı') && $count($asg)===0,'Elle kaldırma olmadı');
try { DemoSeed::force($db,$paid,'add',$now); ok(false,'Ücretli bayiye elle eklendi'); } catch (RuntimeException $e) { ok($e->getCode()===422,'Beklenmeyen hata'); }
try { DemoSeed::force($db,'../x','add',$now); ok(false,'Geçersiz kimlik kabul edildi'); } catch (RuntimeException $e) { ok($e->getCode()===422,'Beklenmeyen hata'); }
echo "demo yaşam döngüsü: tamam\n";
