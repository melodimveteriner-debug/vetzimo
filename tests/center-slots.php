<?php
declare(strict_types=1);
// center_management sabit kimlik çakışmaları: iki modül aynı kimliğe yazarsa biri diğerinin ayarını ezer
// (eski hata: PayTR ↔ bildirim/SMTP …0002, VetZimo SMS/WhatsApp ↔ grafik bulanıklığı …0009).
// 1) Kaynak taraması: her sabit kimliğe yalnız bir modül YAZAR. 2) Onarım senaryoları. 3) Paralel onarım. 4) Uçtan uca.
use VetNet\Cpanel\{Database,CenterSlots,Notifications,SaasPayment,Appearance};
require __DIR__.'/bootstrap.php';
foreach (['CenterSlots','Totp','OutboundLimit','Notifications','SaasPayment','Appearance'] as $c) require_once dirname(__DIR__)."/src/$c.php";
function ok(bool $v,string $m): void { if(!$v) { echo "  ✗ $m\n"; exit(1); } echo "  ✓ $m\n"; }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
if (($argv[1]??'')==='repair') { usleep(random_int(0,20000)); CenterSlots::repair($db); echo 'ok'; exit(0); }

// 1) Yazan modüller: sabit kimliği bir const ile tanımlayıp tabloya herhangi bir yazma yapan dosya o kimliğin sahibidir
//    (yazma sabit, yöntem ya da değişken üzerinden olabilir); yazma cümlesinde kimliği açıkça geçen dosya da yazar sayılır.
$writers=[];
foreach (glob(dirname(__DIR__).'/src/*.php') as $file) {
  $src=file_get_contents($file); $name=basename($file);
  if (!preg_match_all("~(INSERT|REPLACE|UPDATE)[^;]{0,200}center_management[^;]{0,400}~is",$src,$stmts)) continue;
  preg_match_all("~const\\s+\\w+\\s*=\\s*'(0{20,}[0-9a-f]{1,12})'~",$src,$m);
  foreach ($m[1] as $id) $writers[$id][$name]=true;
  foreach ($stmts[0] as $st) if (preg_match_all("~'(0{20,}[0-9a-f]{1,12})'~",$st,$lit)) foreach ($lit[1] as $id) $writers[$id][$name]=true;
}
// Bilinçli istisnalar: eski çakışmaları onaran kodlar o kimliğe yalnız onarım için yazar.
$repairs=['00000000000000000000000000000007'=>['AddonPackages.php'],'00000000000000000000000000000008'=>['Commerce.php']];
$shared=array_filter(array_map(fn($files,$id)=>array_diff(array_keys($files),$repairs[$id]??[]),$writers,array_keys($writers)),fn($f)=>count($f)>1);
ok(!$shared,'her sabit kimliğe tek modül yazıyor'.($shared?' — ÇAKIŞMA: '.json_encode(array_values($shared)):''));
ok(CenterSlots::PAYTR!==CenterSlots::SMS && !isset($writers[CenterSlots::PAYTR]['Notifications.php']),'yeni kimlikler ayrı');

$db->exec("CREATE TABLE IF NOT EXISTS center_management (id char(32) NOT NULL PRIMARY KEY, kind varchar(24) NOT NULL,
  payload longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(payload)),
  updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(), KEY center_management_kind (kind,updated_at))");
$reset=function(){ (new ReflectionProperty(CenterSlots::class,'done'))->setValue(null,false); };
$row=fn($id)=>$db->query("SELECT kind,payload FROM center_management WHERE id='$id'")->fetch(PDO::FETCH_ASSOC);
$put=fn($id,$kind,$p)=>$db->prepare("REPLACE INTO center_management(id,kind,payload) VALUES (?,?,?)")->execute([$id,$kind,json_encode($p)]);
$clear=fn()=>$db->exec("DELETE FROM center_management");
$N='00000000000000000000000000000002';$B='00000000000000000000000000000009';
$notif=['host'=>'smtp.ornek.test','port'=>'465','username'=>'u@ornek.test','sender'=>'u@ornek.test','admin'=>'a@ornek.test','smtpEnabled'=>true,'password'=>'ENC'];
$pay=['enabled'=>false,'merchantId'=>'123456','test'=>true,'key'=>'K','salt'=>'S'];
$sms=['enabled'=>true,'sender'=>'VETZIMO','centerSms'=>'netgsm','waEnabled'=>false];
$blur=['mobile'=>false,'tablet'=>true,'desktop'=>false];

// 2) Onarım senaryoları
$clear();$put($N,'notifications',$notif+$pay);$reset();CenterSlots::repair($db);
ok(json_decode($row($N)['payload'],true)==$notif && json_decode($row(CenterSlots::PAYTR)['payload'],true)==$pay,'karışık satır ikiye ayrıldı');
$clear();$put($N,'notifications',$pay);$reset();CenterSlots::repair($db);
ok(!$row($N) && $row(CenterSlots::PAYTR)['kind']==='paytr','PayTR içeriği taşıyan bildirim satırı taşındı');
$clear();$put($N,'paytr',$notif);$reset();CenterSlots::repair($db);
ok($row($N)['kind']==='notifications' && !$row(CenterSlots::PAYTR),'tür etiketi düzeltildi, sahte kayıt yok');
$clear();$put($N,'notifications',$notif);$b=$row($N);$reset();CenterSlots::repair($db);ok($row($N)==$b,'temiz satıra dokunulmadı');
$clear();$put(CenterSlots::PAYTR,'paytr',['merchantId'=>'999999']);$put($N,'notifications',$notif+$pay);$reset();CenterSlots::repair($db);
ok(json_decode($row(CenterSlots::PAYTR)['payload'],true)['merchantId']==='999999','yeni kimlikteki güncel kayıt ezilmedi');
$clear();$put($B,'chart_blur',$blur+$sms);$reset();CenterSlots::repair($db);
ok(json_decode($row($B)['payload'],true)==$blur && json_decode($row(CenterSlots::SMS)['payload'],true)==$sms,'SMS ↔ grafik ayrıldı');

// 3) Paralel onarım: 12 süreç, 3 tur
for ($t=1;$t<=3;$t++) {
  $clear();$put($N,'notifications',$notif+$pay);$put($B,'chart_blur',$blur+$sms);
  $ps=[]; for($i=0;$i<12;$i++) $ps[]=popen('php '.escapeshellarg(__FILE__).' repair 2>&1','r');
  $out=array_map(function($p){ $o=stream_get_contents($p); pclose($p); return trim($o); },$ps);
  ok(count(array_filter($out,fn($o)=>$o==='ok'))===12 && json_decode($row($N)['payload'],true)==$notif && json_decode($row(CenterSlots::PAYTR)['payload'],true)==$pay
     && json_decode($row($B)['payload'],true)==$blur && json_decode($row(CenterSlots::SMS)['payload'],true)==$sms,"paralel onarım tur $t tutarlı");
}

// 4) Uçtan uca: artık birbirlerini ezmiyorlar
$clear();$reset(); $key=base64_encode(str_repeat('k',32));
$n=new Notifications($db,$key);
$n->save((object)['host'=>'smtp.ornek.test','port'=>'465','username'=>'u@ornek.test','sender'=>'u@ornek.test','admin'=>'a@ornek.test','smtpEnabled'=>true,'password'=>'gizli-1']);
$saas=new SaasPayment($db,$key);$saas->saveSettings((object)['merchantId'=>'123456','key'=>'abcdefgh12','salt'=>'ijklmnop34','enabled'=>true]);
$s=$n->settings();ok($s['smtpEnabled'] && $s['host']==='smtp.ornek.test' && $s['hasPassword'],'PayTR kaydı SMTP ayarlarını silmedi');
$n->save((object)['host'=>'smtp.ornek.test','port'=>'465','username'=>'u@ornek.test','sender'=>'u@ornek.test','admin'=>'a@ornek.test','smtpEnabled'=>true,'password'=>'']);
ok($saas->settings(true)['key']==='abcdefgh12','bildirim kaydı PayTR ayarlarını silmedi');
$ap=new Appearance($db);$ap->saveChartBlur((object)['mobile'=>true,'tablet'=>false,'desktop'=>true]);
ok($ap->chartBlur()==['mobile'=>true,'tablet'=>false,'desktop'=>true] && !$row(CenterSlots::SMS),'grafik ayarı SMS kaydına yazmadı');
echo "TAMAM\n";
