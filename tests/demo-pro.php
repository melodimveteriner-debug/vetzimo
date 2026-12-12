<?php
declare(strict_types=1);
// Demo = Pro (kedi-köpek): deneme dönemindeki bayi tüm kedi-köpek özelliklerini Pro sınırlarıyla kullanır, büyükbaş kapalı;
// ajan/indirme ücretli dönem ister. Demo örnek numaraları (0500 000 0xxx) hiçbir kanaldan kuyruğa alınmaz.
// Eski sürümde 0555… ile eklenmiş örnek numaralar açılışta bir kez sahte bloğa çevrilir (eşzamanlı açılışta tek kayıt).
// Yetkili ataması / ücretli döneme geçişte örnek veri silinir ve paket gerçek pakete döner.
use VetNet\Cpanel\{Database,Installer,DealerLogin,IdentityApi,DemoSeed,WorkspaceRepository,Commerce,PhoneGateway,ClinicAccess,AppDownloads};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Demo Pro','05551000170','demopro@example.test','Demo-pro-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('e',32)); $identity=new IdentityApi($db);
$l=$login->signIn('05551000170','Demo-pro-secret-42','192.0.2.170',$now);
$actor=$identity->actor([\VetNet\Cpanel\SessionRepository::SESSION_COOKIE=>$l['token'],\VetNet\Cpanel\SessionRepository::DEVICE_COOKIE=>$l['device']],$now);
$partner=(string)$actor['partner_id'];
$commerce=new Commerce($db); $catalog=$commerce->catalog();
ok(isset($catalog['pro'],$catalog['ucretsiz']),'Pro/Ücretsiz paketleri yok');
$start=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
$commerce->assign((object)['partnerId'=>$partner,'plan'=>'ucretsiz','kind'=>'trial','starts_on'=>$start->format('Y-m-d'),'ends_on'=>$start->modify('+13 days')->format('Y-m-d')]);

// 1) Deneme dönemi (Ücretsiz paketle açılmış olsa bile) = Pro: tüm kedi-köpek özellikleri, büyükbaş kapalı, Pro sınırları
$a=$commerce->packageActor($actor);
ok(($a['packageDemo'] ?? false)===true,'Demo işareti yok');
foreach (array_keys(ClinicAccess::FEATURES) as $k) if ($k!=='livestock') ok(($a['packageFeatures'][$k] ?? false)===true,"Demoda özellik kapalı: $k");
ok(($a['packageFeatures']['livestock'] ?? true)===false && !ClinicAccess::feature($a,'livestock') && ClinicAccess::feature($a,'petClinic'),'Demoda büyükbaş açık / kedi-köpek kapalı');
$pro=$catalog['pro']['terms'] ?? [];
ok($a['packageLimits']['patients']===(int)$pro['patients'] && $a['packageLimits']['clients']===(int)$pro['clients'] && $a['packageLimits']['users']===(int)$pro['users'],'Demo sınırları Pro değil: '.json_encode($a['packageLimits']));
foreach ($a['packageModules'] as $k=>$v) ok($v==='write',"Demoda modül kapalı: $k=$v");
// Ajan / indirme / ÖKC: yalnız ücretli dönem
$dl=new AppDownloads($db,dirname(__DIR__),str_repeat('a',32));
ok(!$dl->paid($partner) && ($dl->agents($a)['paid'] ?? true)===false,'Demoda ajan indirmesi açık');

// 2) Sahte örnek numaralar: hiçbir yoldan kuyruğa alınmaz; gerçek numara alınır
foreach (['05000000101','0500 000 01 30','+90 500 000 0199','905000000150'] as $p) ok(DemoSeed::fakePhone($p),"Sahte numara tanınmadı: $p");
foreach (['05551000170','05000001000','05001234567',''] as $p) ok(!DemoSeed::fakePhone($p),"Gerçek numara sahte sayıldı: $p");
$gw=new PhoneGateway($db);
foreach (['sms','whatsapp'] as $ch) foreach (['manual'=>'consent:x1','bulk'=>'b1','reminder'=>'r1'] as $src=>$ref) {
  try { $gw->enqueue($partner,$ch,'0500 000 01 01','Deneme',$src,$ref.$ch,0,$now); ok(false,"Sahte numaraya $ch/$src kuyruğa alındı"); }
  catch (RuntimeException $e) { ok($e->getCode()===422 && str_contains($e->getMessage(),'demo örnek'),'Beklenmeyen hata: '.$e->getMessage()); }
}
ok((int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE phone LIKE '+90500000%'")->fetchColumn()===0,'Sahte numara kuyrukta');
// Şablondaki tüm telefonlar sahte blokta
$t=json_decode((string)file_get_contents(dirname(__DIR__).'/src/data/demo-seed.json'),true);
foreach ($t['state']['clients'] as $c) ok(DemoSeed::fakePhone($c['phone']),'Şablonda gerçek olabilecek numara: '.$c['phone']);
ok(count($t['state']['clients'])>=30 && count($t['state']['patients'])>=40 && count($t['state']['sales'])>=50,'Örnek veri zenginleştirilmemiş');

// 3) Eski sürüm örnek verisi (0555…): eşzamanlı 6 açılışta numaralar bir kez sahte bloğa çevrilir, kullanıcı kaydı korunur
(new DemoSeed($db))->apply(new WorkspaceRepository($db),$partner,$now); // deneme ataması zaten ekler
ok(DemoSeed::isSeeded((new WorkspaceRepository($db))->load('partner:'.$partner)['state']),'Örnek veri eklenmedi');
$repo=new WorkspaceRepository($db); $w=$repo->load('partner:'.$partner); $st=$w['state'];
foreach ($st->clients as $c) if (($c->demoSeed ?? '')==='1') $c->phone='0555010'.substr($c->phone,-4);
$st->clients[]=(object)['id'=>'my-c1','branch'=>'merkez','name'=>'Gerçek Müşteri','phone'=>'05551000199'];
unset($st->preferences->demoPhones);
ok($repo->save('partner:'.$partner,(int)$w['revision'],$st)!==null,'Eski durum yazılamadı');
$script=tempnam(sys_get_temp_dir(),'dp').'.php';
file_put_contents($script,'<?php require "'.__DIR__.'/bootstrap.php"; use VetNet\Cpanel\{Database,DemoSeed,Commerce};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); DemoSeed::ensureActive($db,$argv[1],time());
$a=(new Commerce($db))->packageActor(["partner_id"=>$argv[1]]); echo ($a["packageDemo"] ?? false)?"P":"x";');
$procs=[];$outs=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$partner],[1=>['pipe','w'],2=>['pipe','w']],$pp); $outs[$i]=[$pp[1],$pp[2]]; }
$res=[]; foreach($procs as $i=>$pr){ $res[]=stream_get_contents($outs[$i][0]).stream_get_contents($outs[$i][1]); proc_close($pr); }
unlink($script);
ok(count(array_filter($res,fn($x)=>$x==='P'))===6,'Eşzamanlı açılışta hata: '.implode('|',$res));
$st=(new WorkspaceRepository($db))->load('partner:'.$partner)['state'];
$seeded=array_filter($st->clients,fn($c)=>($c->demoSeed ?? '')==='1');
ok(count($seeded)===30 && !array_filter($seeded,fn($c)=>!DemoSeed::fakePhone($c->phone)),'Eski örnek numaralar düzeltilmedi');
ok(count($st->clients)===31 && ($st->preferences->demoPhones ?? '')==='1','Kullanıcı kaydı kayboldu / işaret yok');
ok((bool)array_filter($st->clients,fn($c)=>$c->id==='my-c1' && $c->phone==='05551000199'),'Kullanıcının numarası değişti');
ok(count($st->patients)===40,'Hasta sayısı değişti: '.count($st->patients));

// 4) Yetkili ataması → örnek veri silinir, paket gerçek pakete döner (demo özellikleri kalkar)
$commerce->assign((object)['partnerId'=>$partner,'plan'=>'ucretsiz','kind'=>'assigned','starts_on'=>$start->format('Y-m-d'),'ends_on'=>$start->modify('+364 days')->format('Y-m-d')],true);
$st=(new WorkspaceRepository($db))->load('partner:'.$partner)['state'];
ok(!DemoSeed::isSeeded($st) && count($st->clients)===1 && count($st->patients)===0,'Atamada örnek veri silinmedi: '.count($st->clients).'/'.count($st->patients));
$a=$commerce->packageActor($actor);
ok(!isset($a['packageDemo']) && $a['packageLimits']['patients']===(int)$catalog['ucretsiz']['terms']['patients'],'Atamadan sonra demo paketi sürüyor');
ok($dl->paid($partner),'Atanmış dönem ücretli sayılmadı (ajan açılmalı)');
// Yeniden açılışta örnek veri geri gelmez
ok(!DemoSeed::ensureActive($db,$partner,$now) && !DemoSeed::isSeeded((new WorkspaceRepository($db))->load('partner:'.$partner)['state']),'Geçiş sonrası örnek veri geri geldi');

// 5) Deneme paketi Pro'dan üstse (ör. Plus) onun sınırları kullanılır, yine büyükbaş kapalı
if (isset($catalog['plus'])) {
  $p2=bin2hex(random_bytes(16));
  $row=$db->query("SELECT * FROM partner_account WHERE id='$partner'")->fetch(PDO::FETCH_ASSOC); $row['id']=$p2;
  foreach ($row as $k=>$v) if (in_array($k,['email','phone','slug','code'],true) && is_string($v) && $v!=='') $row[$k]='x'.substr($p2,0,6).$v;
  $db->prepare('INSERT INTO partner_account(`'.implode('`,`',array_keys($row)).'`) VALUES ('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
  $db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')
    ->execute([$p2,'plus','Plus','trial',$start->format('Y-m-d'),$start->modify('+13 days')->format('Y-m-d')]);
  $b=$commerce->packageActor(['partner_id'=>$p2]);
  ok(($b['packageDemo'] ?? false) && $b['packageLimits']['users']===(int)$catalog['plus']['terms']['users'] && $b['packageFeatures']['livestock']===false,'Plus denemesi Pro\'ya düşürüldü');
}
echo "demo = Pro: tamam\n";
