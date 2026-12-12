<?php
declare(strict_types=1);
// Merkez "Bayilere ek paket yükle" + bayilik bitince kredinin durması + ana sayfa düşük kredi uyarısı.
// Sentetik bayiler; eşzamanlı yükleme / tüketim süreçleri.
use VetNet\Cpanel\{Database,Installer,PhoneGateway,SmsProvider,AddonPackages};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) { echo "  ✗ $m\n"; exit(1); } echo "  ✓ $m\n"; }
$key=base64_encode(str_repeat('k',32)); $base='http://127.0.0.1:'.(getenv('MOCK_PORT') ?: '18980');
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
$cmd=$argv[1]??'';
if ($cmd==='load') { // aynı istek kimliğiyle ya da farklı kimlikle paralel yükleme
  $r=(new AddonPackages($db))->load($argv[2],$argv[3],(int)$argv[4],'Havale DK-'.$argv[5],$argv[5],time(),'Test');
  echo json_encode([$r['duplicate'],$r['quantity']]); exit(0); }
if ($cmd==='use') { $a=new AddonPackages($db); $ok=0; for($i=0;$i<40;$i++) if($a->consumeUnits($argv[2],'vsms',1,'t'.$argv[3].'-'.$i,time())) $ok++; echo $ok; exit(0); }
$par=function(array $args,int $n){ $ps=[]; foreach(range(1,$n) as $i){ $a=array_map(fn($x)=>str_replace('{i}',(string)$i,$x),$args);
  $ps[]=popen('php '.escapeshellarg(__FILE__).' '.implode(' ',array_map('escapeshellarg',$a)).' 2>&1','r'); }
  return array_map(function($p){ $o=stream_get_contents($p); pclose($p); return trim($o); },$ps); };

(new Installer($db,dirname(__DIR__)))->install('Ek Paket Test','05551000239','ekp@example.test','Ekp-test-secret-42');
$addon=new AddonPackages($db); $now=time();
$day=fn(int $d)=>(new DateTimeImmutable('now',new DateTimeZone('Europe/Istanbul')))->modify("$d day")->format('Y-m-d');
foreach (['pA'=>[1,30],'pB'=>[1,90],'pE'=>[1,-1],'pX'=>[0,30]] as $id=>[$active,$end]) {
  $db->prepare("INSERT INTO partner_account (id,code,name,email,active,created_at,updated_at) VALUES (?,?,?,?,?,NOW(),NOW())")->execute([$id,'C'.$id,'Bayi '.$id,$id.'@x.test',$active]);
  $db->prepare("INSERT INTO clinic_subscription (partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)")->execute([$id,'pro','Pro','paid',$day(-200),$day($end)]);
}
$addon->saveCatalog((object)['hidden'=>false,'packages'=>[
  (object)['id'=>'vsms-500','kind'=>'vsms','name'=>'VetZimo SMS 500','quantity'=>500,'price'=>10000,'vat'=>'included','active'=>true,'description'=>''],
  (object)['id'=>'wa-1000','kind'=>'whatsapp','name'=>'WhatsApp 1.000','quantity'=>1000,'price'=>5000,'vat'=>'included','active'=>false,'description'=>''],
  (object)['id'=>'users-2','kind'=>'users','name'=>'2 Kullanıcı','quantity'=>2,'price'=>20000,'vat'=>'included','active'=>true,'description'=>''],
]]);

echo "1) Elle paket yükleme (katalog, adet, tüm türler)\n";
$r=$addon->load('pA','vsms-500',2,'Havale DK-1','req-aaaaaaaa-0001',$now,'Merkez');
ok(!$r['duplicate'] && $r['quantity']===1000 && $r['balances']['vsms']===1000,'pA: VetZimo SMS 500 × 2 = 1.000 kredi yüklendi');
$r=$addon->load('pA','wa-1000',1,'','req-aaaaaaaa-0002',$now,'Merkez');
ok($r['balances']['whatsapp']===1000,'Satışta olmayan (gizli) paket de merkezden yüklenebilir: WhatsApp 1.000');
$r=$addon->load('pA','users-2',1,'','req-aaaaaaaa-0003',$now,'Merkez');
ok($r['balances']['users']===2 && $addon->raise('pA',['users'=>3])['users']===5,'Kullanıcı paketi: sınır 3 → 5');
$led=$addon->ledger('pA',10);
ok(count(array_filter($led,fn($l)=>str_contains($l['reason'],'Merkez yükledi: VetZimo SMS 500 × 2 · Havale DK-1')))===1,'Defterde açıklama + havale notu + yükleyen görünür');

echo "2) Eşzamanlı yükleme: aynı istek 8 süreç → tek yükleme; farklı istekler 6 süreç → hepsi\n";
$o=array_map('json_decode',$par(['load','pB','vsms-500','1','req-bbbbbbbb-same'],8));
ok(count(array_filter($o,fn($x)=>$x[0]===false))===1 && $addon->balance('pB','vsms')===500,'Aynı istek kimliği: 1 yükleme, 7 tekrar engellendi, bakiye 500');
$par(['load','pB','vsms-500','1','req-bbbbbbbb-{i}0'],6);
ok($addon->balance('pB','vsms')===3500,'Farklı 6 istek: 500 + 6×500 = 3.500');

echo "3) Bayilik bitti / pasif bayi: yükleme reddedilir, kalan kredi kullanılamaz\n";
$addon->add('pE','vsms',300,'Eski bakiye','order:E1',$now);
$err=fn(callable $f)=>(function()use($f){ try{$f();return '';}catch(RuntimeException $e){return $e->getMessage();} })();
ok(str_contains($err(fn()=>$addon->load('pE','vsms-500',1,'','req-eeeeeeee-0001',$now,'M')),'bayilik süresi bitmiş'),'Süresi biten bayiye yükleme reddedildi');
ok(str_contains($err(fn()=>$addon->load('pX','vsms-500',1,'','req-xxxxxxxx-0001',$now,'M')),'bayilik süresi bitmiş'),'Pasif bayiye yükleme reddedildi');
ok(!$addon->consumeUnits('pE','vsms',1,'e1',$now) && $addon->balance('pE','vsms')===300,'Süresi biten bayinin 300 kredisi var ama gönderim düşümü yapılmaz (durur)');
ok(str_contains($err(fn()=>$addon->load('pA','yok',1,'','req-aaaaaaaa-0009',$now,'M')),'bulunamadı') && str_contains($err(fn()=>$addon->load('pA','vsms-500',101,'','req-aaaaaaaa-0010',$now,'M')),'1 ile 100'),'Geçersiz paket / adet reddedildi');
ok(str_contains($err(fn()=>$addon->load('yok','vsms-500',1,'','req-aaaaaaaa-0011',$now,'M')),'Bayi bulunamadı'),'Olmayan bayi reddedildi');

echo "4) Krediler süresiz: kullanılıp bitince durur (eşzamanlı 5 süreç × 40 deneme, pB 3.500 değil 150 kredi)\n";
$db->prepare("DELETE FROM clinic_addon_ledger WHERE partner_id='pB'")->execute(); $addon->add('pB','vsms',150,'Test','order:B9',$now);
$used=array_sum(array_map('intval',$par(['use','pB','{i}'],5)));
ok($used===150 && $addon->balance('pB','vsms')===0,"Tam 150 gönderim kabul ($used), bakiye 0 — eksiye düşmez");
ok(!$addon->consumeUnits('pB','vsms',1,'son',$now),'Kredi bitince gönderim durur');

echo "5) Ana sayfa uyarısı (≤200 / bitti)\n";
$gw=new PhoneGateway($db); $sp=new SmsProvider($db);
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
(new ReflectionProperty(SmsProvider::class,'cache'))->setValue(null,null);
$al=fn($p,$role='dealer')=>$gw->creditAlert(['partner_id'=>$p,'role'=>$role],$now);
$a=$al('pA');
ok($a['items']===[] ,'pA 1.000 VetZimo SMS: uyarı yok');
$addon->add('pA','vsms',-801,'Test düşüm','t:1',$now);
$a=$al('pA'); $i=$a['items'][0]??null;
ok($i && $i['kind']==='vsms' && $i['left']===199 && $i['level']==='low' && $i['shop']==='vetzimo-sms','199 kaldı: "azalıyor" uyarısı + VetZimo SMS mağaza bağlantısı');
$addon->add('pA','vsms',-199,'Test düşüm','t:2',$now);
$i=$al('pA')['items'][0]??null;
ok($i && $i['left']===0 && $i['level']==='empty','0 kaldı: "bitti" uyarısı');
$addon->add('pA','vsms',1,'Test','t:3',$now);
ok(($al('pA')['items'][0]['left']??-1)===1,'Sınır değeri: 1 kaldı → azalıyor');
$addon->add('pA','vsms',199,'Test','t:4',$now);
ok(($al('pA')['items'][0]['left']??-1)===200,'Sınır değeri: tam 200 → uyarı var');
$addon->add('pA','vsms',1,'Test','t:5',$now);
ok($al('pA')['items']===[],'201 → uyarı yok');
ok($al('pA','customer')['items']===[],'Hasta sahibi oturumu uyarı görmez');
ok($al('pA')['canBuy']===true && $al('pA','staff')['canBuy']===false,'Paket yükle düğmesi yalnız bayi yöneticisine');
ok($al('pE')['ended']===true,'Süresi biten bayi: "krediler kullanılamaz" bilgisi');
echo "addon-load: tamam\n";
