<?php
declare(strict_types=1);
// Büyükbaş çıktı şablonları (resmî belgeler, sürü çizelgeleri, klinik formları): 24 formun kayıtlarla dolu ve boş çıktısı,
// içerik doğruluğu (arınma, ilaç defteri, doğum/çıkış listeleri, toplu aşı tutanağı, üreme, kimlik kartı, reçete, numune, saha ziyareti),
// zorunlu seçim (422) ve bilinmeyen form (404), şube ve bayi ayrımı, 4 eşzamanlı süreçle okuma, ön yüz bağlantısı ve 13 dil.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,Livestock,LivestockForms};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$ALL=['ilac-defteri','arinma','sevk','dogum-bildirim','cikis-bildirim','asi-tutanak','ihbar','kimlik-karti','ureme','dogum-takvim','asi-takvim','sut-meme','tartim','buzagi','sayim','kucukbas',
  'muayene','recete','tedavi-takip','meme-tirnak','numune','sevk-konsultasyon','nekropsi','saha-ziyaret'];

// ---- alt süreç: aynı anda tüm formları oku, satır sayılarının özetini yaz
if (($argv[1]??'')==='read') {
  $db=Database::connect($dsn,'root',''); $lv=new Livestock($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $a=json_decode((string)getenv('VZ_ACTOR'),true); $arg=json_decode((string)getenv('VZ_ARG'),true); $sig=[];
  try {
    foreach ($arg['forms'] as $f => $q) { $r=$lv->get($a,['view'=>'forms','form'=>$f]+$q); $sig[]=$f.':'.count($r['rows']).':'.count($r['extra']); }
    echo md5(implode('|',$sig));
  } catch (Throwable $e) { echo 'E'.$e->getCode().' '.$e->getMessage(); }
  exit(0);
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Form Test','05551000263','form@example.test','Form-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('c',32)); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$dealer=(fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']])($login->signIn('05551000263','Form-test-secret-42','192.0.2.163',$now));
$actor=$work->actor($dealer,$now); $scope=$actor['membership_id'];
$tz=new DateTimeZone('Europe/Istanbul'); $T=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d H:i:s'); $D=fn(string $m)=>(new DateTimeImmutable($m,$tz))->format('Y-m-d');
$future=$D('+300 days');
// Stok: ilaç ve aşı (sentetik)
$d=$work->read($dealer,$now); $s=$d['state'];
$s->products=[(object)['id'=>'oksi','branch'=>'merkez','name'=>'Oksitetrasiklin LA (sentetik)','sku'=>'OX','barcode'=>'','category'=>'İlaç','track'=>'Evet','stock'=>'20','min'=>'0','price'=>'300','unit'=>'Şişe'],
              (object)['id'=>'asi','branch'=>'merkez','name'=>'Şap aşısı (sentetik)','sku'=>'SA','barcode'=>'','category'=>'Aşı','track'=>'Evet','stock'=>'50','min'=>'0','price'=>'50','unit'=>'Doz']];
$s->stockLots=[]; $s->stockMoves=[];
foreach ([['L-OX','oksi',20],['L-ASI','asi',50]] as [$id,$pr,$q]) {
  $s->stockLots[]=(object)['id'=>$id,'branch'=>'merkez','product'=>$pr,'received'=>(string)$q,'remaining'=>(string)$q,'expiry'=>$future,'serial'=>'SER-'.$id,'supplier'=>'','supplierName'=>'Depo','buy'=>'10','sell'=>'20','date'=>$D('today'),'reason'=>'Alış'];
  $s->stockMoves[]=(object)['id'=>'m-'.$id,'branch'=>'merkez','product'=>$pr,'lot'=>$id,'date'=>$D('today'),'delta'=>(string)$q,'reason'=>'Alış','source'=>'Manuel giriş','balance'=>(string)$q];
}
$api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]);

$lv=new Livestock($db);
$P=fn(array $b)=>$lv->post($actor,json_decode(json_encode($b+['opKey'=>bin2hex(random_bytes(10))])));
$F=fn(string $f,array $q=[])=>$lv->get($actor,['view'=>'forms','form'=>$f]+$q);
$P(['op'=>'rule.save','product'=>'oksi','species'=>'sigir','route'=>'IM','milkH'=>96,'meatH'=>28*24,'source'=>'Sentetik test değeri']);

$farm=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Form Çiftliği (sentetik)','kind'=>'sut','regNo'=>'TR-SENT-263','ownerName'=>'Test Yetiştirici','phone'=>'05550000263'])['id'];
$flock=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Form Ağılı (sentetik)','kind'=>'koyun','ownerName'=>'Test Çoban'])['id'];
$cows=[]; for ($i=0;$i<6;$i++) $cows[$i]=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'D','tag'=>sprintf('TR%010d',2630000000+$i),'rfid'=>sprintf('792%012d',263000000000+$i),'breed'=>'Holstein','birth'=>'2020-04-01','group'=>$i<4?'Sağmal':'Kuru'])['id'];
$bull=$P(['op'=>'animal.save','farm'=>$farm,'species'=>'sigir','sex'=>'E','tag'=>'TR2630000099','breed'=>'Simental','birth'=>'2024-02-01','group'=>'Besi'])['id'];
$ewes=[]; for ($i=0;$i<3;$i++) $ewes[]=$P(['op'=>'animal.save','farm'=>$flock,'species'=>'koyun','sex'=>'D','tag'=>sprintf('TR%010d',2631000000+$i),'birth'=>'2022-01-01','group'=>'Sürü'])['id'];
$E=fn(string $an,string $k,string $at,array $x=[])=>$P(['op'=>'event.add','animal'=>$an,'kind'=>$k,'at'=>$at]+$x);
// Doğum: biri küpeli yavru, biri küpesiz (bildirim listesinde işaretlenmeli)
$E($cows[0],'calving',$T('-50 days'),['ease'=>1,'calves'=>[['sex'=>'D','alive'=>true,'tag'=>'TR2632000001','weight'=>40]]]);
$E($cows[1],'calving',$T('-20 days'),['ease'=>2,'calves'=>[['sex'=>'E','alive'=>true,'weight'=>38]]]);
$E($cows[2],'insemination',$T('-90 days'),['bull'=>'Boğa-F (sentetik)','straw'=>'STR-263']);
$E($cows[2],'pregcheck',$T('-50 days'),['result'=>'gebe','method'=>'ultrason']);
foreach ([0,1] as $i) foreach ([3,10] as $d0) $E($cows[$i],'milk',$T("-$d0 days"),['liters'=>30+$i,'session'=>'gun']);
$E($bull,'weight',$T('-40 days'),['kg'=>300]); $E($bull,'weight',$T('-1 days'),['kg'=>340]);
// Vaka + tedavi planı + uygulama → ilaç defteri, arınma, reçete
$case=$P(['op'=>'case.open','animal'=>$cows[3],'complaint'=>'Klinik mastitis (sentetik)','sys'=>'meme'])['id'];
$plan=$P(['op'=>'plan.save','animal'=>$cows[3],'case'=>$case,'product'=>'oksi','productName'=>'Oksitetrasiklin LA (sentetik)','route'=>'IM','dose'=>'20 mg/kg','qtyEach'=>1,'doses'=>3,'everyH'=>48,'starts'=>$T('-1 hours')])['id'];
$P(['op'=>'admin.record','animal'=>$cows[3],'plan'=>$plan,'lot'=>'L-OX','at'=>$T('-30 minutes')]);
$P(['op'=>'lab.save','animal'=>$cows[3],'sample'=>'Süt','test'=>'Kültür + antibiyogram','taken'=>$T('-1 days')]);
// Toplu aşı tutanağı
$batch=$P(['op'=>'batch.create','farm'=>$farm,'title'=>'Şap aşısı – Sağmal','product'=>'asi','productName'=>'Şap aşısı (sentetik)','route'=>'SC','dose'=>'2 ml','qtyEach'=>1,'lot'=>'L-ASI','criteria'=>['group'=>'Sağmal','species'=>'sigir']]);
$snap=$lv->get($actor,['view'=>'batch','id'=>$batch['id']])['batch']['snapshot'];
$ap=$P(['op'=>'batch.apply','id'=>$batch['id'],'items'=>array_map(fn($x)=>['animal'=>$x['id'],'opKey'=>bin2hex(random_bytes(8)),'at'=>$T('-3 hours')],$snap)]);
// Çıkış (ölüm) bildirimi
$P(['op'=>'animal.status','id'=>$cows[5],'status'=>'oldu','at'=>$T('-2 days'),'note'=>'Ani ölüm (sentetik)']);

// ---- Katalog
$cat=$lv->get($actor,['view'=>'forms']);
ok(count($cat['forms'])===24 && array_column($cat['forms'],'id')===$ALL,'Form kataloğu 24 şablonu döndürmedi');
ok(count(array_filter($cat['forms'],fn($f)=>$f['group']==='resmi'))===8 && count(array_filter($cat['forms'],fn($f)=>$f['group']==='suru'))===8 && count(array_filter($cat['forms'],fn($f)=>$f['group']==='klinik'))===8,'Form grupları 8/8/8 değil');
$fm=array_column($cat['farms'],null,'id'); // 6 inek + 1 boğa − 1 ölen + doğumla kaydolan 2 yavru = 8
ok(($fm[$farm]['animals']??0)===8 && ($fm[$flock]['animals']??0)===3,'Katalogda aktif hayvan sayısı yanlış');
ok(($cat['head']['name']??'')!=='','Antet boş');

// ---- Seçim kuralları
fails(fn()=>$F('ilac-defteri'),'İşletmesiz resmî form üretildi',422);
fails(fn()=>$F('kimlik-karti'),'Hayvansız kimlik kartı üretildi',422);
fails(fn()=>$F('yok-boyle-form',['farm'=>$farm]),'Bilinmeyen form kabul edildi',404);

// ---- 24 formun boş çıktısı (sahada elle doldurmak için)
foreach ($ALL as $f) { $r=$F($f,['blank'=>'1']); ok($r['blank']===true && $r['rows']===[] && str_starts_with($r['docNo'],'BB-') && isset($r['head']['name']),"Boş form çıktısı hatalı: $f"); }

// ---- Dolu çıktılar ve içerik doğruluğu
$q=fn(string $f)=>in_array($f,['kimlik-karti','muayene','recete','tedavi-takip','meme-tirnak','sevk-konsultasyon','nekropsi'],true)?['animal'=>$cows[3]]:['farm'=>in_array($f,['kucukbas'],true)?$flock:$farm];
$out=[]; foreach ($ALL as $f) { $out[$f]=$F($f,$q($f)); ok($out[$f]['form']===$f && $out[$f]['blank']===false && $out[$f]['farm']!==null,"Dolu form üretilmedi: $f"); }
$drug=$out['ilac-defteri']['rows']; $ox=array_values(array_filter($drug,fn($r)=>str_contains((string)$r['product'],'Oksitetrasiklin')));
ok(count($ox)===1 && $ox[0]['lot']!=='' && $ox[0]['milkUntil']!==null && $ox[0]['meatUntil']!==null && str_contains((string)$ox[0]['reason'],'mastitis'),'İlaç defterinde ürün/seri/arınma/neden eksik');
ok(count($ap['done'])===3 && count($ap['errors'])===1 && $ap['errors'][0]['tag']==='TR2630000003','Tedavideki inek onaysız toplu aşıya girdi');
ok(count(array_filter($drug,fn($r)=>str_contains((string)$r['product'],'Şap')))===3,'Toplu aşı uygulamaları ilaç defterine 3 satır olarak düşmedi');
$wd=$out['arinma']['rows']; ok(count($wd)>=1 && in_array('TR2630000003',array_column($wd,'tag'),true) && $wd[array_search('TR2630000003',array_column($wd,'tag'))]['milk']['active'],'Arınma listesinde tedavideki inek yok');
$mv=array_column($out['sevk']['rows'],null,'tag'); ok(count($mv)===8 && $mv['TR2630000003']['withdrawal']===true && $mv['TR2630000099']['withdrawal']===false,'Sevk ön listesi: arınma işareti hatalı');
ok(!isset($mv['TR2630000005']),'Ölen hayvan sevk listesinde');
ok(count($mv['TR2630000000']['vaccines'])>=1,'Sevk listesinde son aşı yok');
$bi=$out['dogum-bildirim']['rows']; ok(count($bi)===2,'Doğum bildiriminde 2 yavru yok');
ok(count(array_filter($bi,fn($r)=>$r['needsTag']))===1 && in_array('TR2632000001',array_column($bi,'calfTag'),true),'Küpesiz yavru işaretlenmedi');
$ex=$out['cikis-bildirim']['rows']; ok(count($ex)===1 && $ex[0]['tag']==='TR2630000005' && $ex[0]['status']==='oldu','Çıkış bildirim listesi hatalı');
$vt=$F('asi-tutanak',['farm'=>$farm,'batch'=>$batch['id']]); ok(count($vt['rows'])===3 && ($vt['extra']['batch']['title']??'')==='Şap aşısı – Sağmal','Toplu aşı tutanağı 3 hayvanı listelemedi');
ok(count($F('asi-tutanak',['farm'=>$flock])['rows'])===0,'Başka işletmenin aşısı tutanağa girdi');
ok(($out['ihbar']['extra']['census']??[])!==[],'İhbar formunda mevcut sayısı yok');
$kk=$out['kimlik-karti']['extra']; ok(count($kk['admins'])>=1 && count($kk['cases'])===1 && count($kk['labs'])===1,'Kimlik kartında tedavi/vaka/lab geçmişi eksik');
ok($out['kimlik-karti']['animal']['tag']==='TR2630000003','Kimlik kartı yanlış hayvan');
$ur=array_column($out['ureme']['rows'],null,'tag'); ok(isset($ur['TR2630000002']) && !isset($ur['TR2630000099']),'Üreme çizelgesi dişileri listelemedi / erkek girdi');
ok(in_array('TR2630000002',array_column($out['dogum-takvim']['rows'],'tag'),true),'Gebe inek doğum takviminde yok');
ok(count($out['sut-meme']['rows'])>=2,'Süt-meme çizelgesi sağmalları listelemedi');
$tw=array_column($out['tartim']['rows'],null,'tag'); ok(isset($tw['TR2630000099']) && (float)$tw['TR2630000099']['adg']>0.9 && (float)$tw['TR2630000099']['adg']<1.1,'Tartım çizelgesinde günlük artış yanlış');
ok(in_array('TR2632000001',array_column($out['buzagi']['rows'],'tag'),true) || count($out['buzagi']['rows'])>=1,'Buzağı çizelgesi boş');
ok(count($out['sayim']['rows'])===8,'Sayım listesi aktif hayvan sayısıyla uyuşmuyor');
ok(count($out['kucukbas']['rows'])===3,'Küçükbaş çizelgesi koyunları listelemedi');
ok(count($out['recete']['rows'])===1 && count($out['tedavi-takip']['rows'])===1,'Reçete / tedavi takip planı göstermedi');
ok(count($out['numune']['rows'])===1,'Numune formu bekleyen numuneyi göstermedi');
$sv=$out['saha-ziyaret']['extra']; ok(isset($sv['census'],$sv['withdrawals'],$sv['tasks']) && count($sv['withdrawals'])>=1,'Saha ziyaret formunda özet eksik');
// Tarih aralığı: 3 yıldan uzun aralık sınırlanır, gelecek dönemde kayıt çıkmaz
$r=$F('ilac-defteri',['farm'=>$farm,'from'=>'2010-01-01','to'=>$D('today')]); ok($r['from']>=$D('-3 years -1 day'),'Tarih aralığı 3 yılla sınırlanmadı');
ok(count($F('ilac-defteri',['farm'=>$farm,'from'=>$D('+10 days'),'to'=>$D('+20 days')])['rows'])===0,'Gelecek dönem ilaç defteri dolu');

// ---- Şube ve bayi ayrımı
$other=['role'=>'branch','branch_id'=>'baska-sube']+$actor;
fails(fn()=>$lv->get($other,['view'=>'forms','form'=>'ilac-defteri','farm'=>$farm]),'Başka şube işletmenin ilaç defterini aldı',403);
fails(fn()=>$lv->get($other,['view'=>'forms','form'=>'kimlik-karti','animal'=>$cows[3]]),'Başka şube hayvan kimlik kartını aldı',403);
ok($lv->get($other,['view'=>'forms'])['farms']===[],'Başka şube katalogda işletme gördü');
$foreign=['partner_id'=>'baska-bayi-'.bin2hex(random_bytes(3))]+$actor;
fails(fn()=>$lv->get($foreign,['view'=>'forms','form'=>'arinma','farm'=>$farm]),'Başka bayi işletmenin arınma listesini aldı');
fails(fn()=>$lv->get($foreign,['view'=>'forms','form'=>'muayene','animal'=>$cows[0]]),'Başka bayi hayvanın muayene formunu aldı');

// ---- 4 eşzamanlı süreç: tüm formlar aynı anda okunur, sonuçlar ana süreçle birebir
$forms=[]; foreach ($ALL as $f) $forms[$f]=$q($f);
$sig=md5(implode('|',array_map(fn($f)=>$f.':'.count($out[$f]['rows']).':'.count($out[$f]['extra']),$ALL)));
$procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
for ($i=0;$i<4;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'read',(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_ARG'=>json_encode(['forms'=>$forms]),'VZ_GO'=>$go]));
foreach ($procs as $i=>$p) { $res=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); ok($err==='','Alt süreç hatası: '.$err); ok($res===$sig,"Eşzamanlı okuma farklı sonuç verdi ($i): $res"); }

// ---- Ön yüz bağlantısı, yazdırma ve 13 dil
$root=dirname(__DIR__);
$js=(string)file_get_contents($root.'/public/livestock-forms.js'); $css=(string)file_get_contents($root.'/public/livestock-forms.css');
$lvjs=(string)file_get_contents($root.'/public/livestock.js'); $app=(string)file_get_contents($root.'/public/app.js');
ok(!preg_match('/Object\.assign\([^;]*dataset\s*:/',$js),'Object.assign ile dataset atanamaz (tarayıcıda salt okunur): sekme açılmaz');
ok(str_contains($lvjs,'["formlar", "Formlar ve çıktılar"]') && str_contains($lvjs,'formlar: formsView') && str_contains($lvjs,'import("./livestock-forms.js?v=1")'),'Formlar sekmesi büyükbaş modülüne bağlı değil');
ok(preg_match('/import\("\.\/livestock\.js\?v=(\d+)"\)/',$app,$lvv)===1 && (int)$lvv[1]>=21,'app.js büyükbaş sürüm eki güncellenmedi');
foreach ($ALL as $f) ok(substr_count($js,'"'.$f.'"')+substr_count($js,"'".$f."'")+substr_count($js,$f.':')>=2,"Ön yüzde form tanımı / çizimi eksik: $f");
ok(str_contains($js,'window.print') && str_contains($js,'@page') && str_contains($js,'text/csv'),'Yazdırma / PDF / CSV eksik');
ok(str_contains($css,'@media print') && str_contains($css,'lvf-print'),'Yazdırma stili eksik');
ok(preg_match('~@media\s*\(max-width:\s*640px\)~',$css)===1,'Telefon kırılımı eksik');
preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/u',$js,$m);
$keys=array_values(array_unique(array_filter(array_map(fn($s)=>stripcslashes($s),$m[1]),fn($s)=>preg_match('/^[A-ZÇĞİÖŞÜ]/u',$s) && str_contains($s,' ') && !preg_match('/[$<]|var\(/',$s) && !preg_match('/^[A-ZÇĞİÖŞÜ0-9 \-\/()]+$/u',$s))));
ok(count($keys)>250,'Çeviri anahtarı çıkarımı beklenenden az: '.count($keys));
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $l) {
  $tr=json_decode((string)file_get_contents("$root/public/ui-copy/$l.json"),true);
  $miss=array_values(array_filter($keys,fn($k)=>!isset($tr[$k]) || trim((string)$tr[$k])===''));
  ok($miss===[],"$l çevirisi eksik: ".implode(' | ',array_slice($miss,0,5)));
  ok(isset($tr['{n} günde bir']) && str_contains($tr['{n} günde bir'],'{n}'),"$l: {n} günde bir yer tutucusu yok");
}
echo "livestock-forms: tamam (24 form dolu+boş, şube/bayi ayrımı, 4 eşzamanlı süreç, ".count($keys)." metin × 13 dil)\n";
