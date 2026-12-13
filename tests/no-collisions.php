<?php
declare(strict_types=1);
// Çakışma kalkanı: bir modülün kaydı başka bir modülün kaydını EZMESİN, aynı kod iki kez tanımlanmasın.
// Eski hatalar: PayTR ↔ e-posta ayarı aynı satır (center-slots.php ayrıca korur); büyükbaş tür ayarı ↔ sürü hedefleri
// aynı JSON satırını kilitsiz okuyup geri yazıyordu; Evde Hizmet paket ayarının tamamını okuyup geri yazıyordu.
// 1) Kaynak taramaları  2) Büyükbaş ayarı: 12 paralel süreç  3) Paket bayrağı tek alan yazar.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,Livestock,HomeVisit};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) { echo "  ✗ $m\n"; exit(1); } echo "  ✓ $m\n"; }
$R=dirname(__DIR__);

if (($argv[1]??'')==='lv') { // paralel alt süreç: ayar kaydı (kilit beklemesinde yeniden dener)
  $db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
  $a=json_decode($argv[2],true); $i=(int)$argv[3]; $lv=new Livestock($db);
  $b=$i%2 ? ['op'=>'herd.settings.save','settings'=>['milkPrice'=>10+$i]] : ['op'=>'settings.save','settings'=>['sigir'=>['vwp'=>40+$i]]];
  for ($t=0;$t<20;$t++) { try { usleep(random_int(0,15000)); $lv->post($a,json_decode(json_encode($b))); echo 'ok'; exit(0); }
    catch (PDOException $e) { if ($db->inTransaction()) $db->rollBack(); usleep(random_int(20000,80000)); } }
  echo 'mesgul'; exit(0);
}

$php=array_merge(glob("$R/src/*.php"),glob("$R/src/*/*.php"),glob("$R/bin/*.php"),["$R/public/index.php"]);
$src=[]; foreach ($php as $f) $src[substr($f,strlen($R)+1)]=file_get_contents($f);

// 1a) Aynı tablo iki yerde CREATE edilmesin (biri diğerinin sütunlarını sessizce eksik bırakır).
$tables=[];
foreach ($src as $f=>$s) if (preg_match_all('~CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\(~i',$s,$m)) foreach (array_unique($m[1]) as $t) $tables[strtolower($t)][]=$f;
if (preg_match_all('~CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\(~i',(string)@file_get_contents("$R/database/schema.sql"),$m)) foreach (array_unique($m[1]) as $t) $tables[strtolower($t)][]='schema.sql';
$dup=array_filter($tables,fn($f)=>count($f)>1);
ok(!$dup,'her tablo tek yerde tanımlı'.($dup?' — '.json_encode($dup,JSON_UNESCAPED_UNICODE):''));

// 1b) Aynı adres + yöntem için iki ayrı rota olmasın (ikincisi hiç çalışmaz ya da ilkini gölgeler).
preg_match_all("~\\\$path\s*===?\s*'([^']+)'\s*&&\s*\\\$method\s*===?\s*'(\w+)'~",$src['public/index.php'],$m,PREG_SET_ORDER);
$c=array_count_values(array_map(fn($x)=>$x[2].' '.$x[1],$m)); $dup=array_keys(array_filter($c,fn($n)=>$n>1));
ok(count($m)>=40 && !$dup,'rotalar tekil ('.count($m).' rota)'.($dup?' — '.implode(', ',$dup):''));

// 1c) Sınıf adları tekil.
$cls=[]; foreach ($src as $f=>$s) if (preg_match_all('~^(?:final\s+|abstract\s+|readonly\s+)*(?:class|trait|interface|enum)\s+(\w+)~m',$s,$m)) foreach ($m[1] as $n) $cls[$n][]=$f;
$dup=array_filter($cls,fn($f)=>count($f)>1); ok(!$dup,'sınıf adları tekil'.($dup?' — '.json_encode($dup):''));

// 1d) Zamanlanmış görev adları tekil (PHP dizisinde aynı anahtar sessizce öncekini ezer).
preg_match('~\$jobs\s*=\s*\[(.*?)\];~s',$src['src/CronGuard.php'],$m); preg_match_all("~'([\w-]+)'\s*=>~",$m[1]??'',$j);
ok(count($j[1])>=3 && count($j[1])===count(array_unique($j[1])),'günlük görev adları tekil');
foreach ($j[1] as $job) ok(is_file("$R/bin/$job.php"),"görev dosyası var: $job");

// 1e) Ortak satırlara yazma: REPLACE/upsert ile aynı tabloya birden çok dosya yazarsa biri diğerini ezebilir.
//     İzinliler: center_management (sabit kimlik başına tek sahip — center-slots.php denetler), clinic_record (kayıt başına satır).
$w=[];
foreach ($src as $f=>$s) if (preg_match_all('~(?:REPLACE\s+INTO\s+`?(\w+)|INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?[^;]{0,600}?ON\s+DUPLICATE\s+KEY\s+UPDATE)~is',$s,$m,PREG_SET_ORDER))
  foreach ($m as $x) $w[strtolower($x[1]?:$x[2])][basename($f)]=true;
$dup=array_diff_key(array_filter($w,fn($f)=>count($f)>1),array_flip(['center_management','clinic_record']));
ok(!$dup,'paylaşılan satırlara tek modül yazıyor'.($dup?' — '.json_encode(array_map('array_keys',$dup)):''));

// 1f) JSON ayar sütununun TAMAMI birden çok dosyadan yazılmasın (okuyup geri yazan, diğerinin anahtarını siler).
//     İzinliler: center_management.payload (center-slots.php), identity_membership.modules (seçilen yetki listesi bütün olarak kaydedilir).
$w=[];
foreach ($src as $f=>$s) if (preg_match_all('~UPDATE\s+`?(\w+)`?\s+SET\s+([^;]{0,400}?)\s+WHERE~is',$s,$m,PREG_SET_ORDER))
  foreach ($m as $x) if (preg_match_all('~(?:^|,)\s*`?(\w*(?:settings|payload|config|prefs|data|modules)\w*)`?\s*=\s*\?~i',$x[2],$cc)) foreach ($cc[1] as $col) $w[strtolower($x[1].'.'.$col)][basename($f)]=true;
$dup=array_diff_key(array_filter($w,fn($f)=>count($f)>1),array_flip(['center_management.payload','identity_membership.modules']));
ok(!$dup,'JSON ayar sütunlarının tamamını tek modül yazıyor'.($dup?' — '.json_encode(array_map('array_keys',$dup)):''));

// 1g) Büyükbaş ayar satırına yalnız Livestock::patchSettings yazar.
$lvw=[]; foreach ($src as $f=>$s) if (preg_match_all('~(?:INSERT|REPLACE|UPDATE)[^;]{0,40}\blv_settings\b~i',$s,$m)) $lvw[basename($f)]=count($m[0]);
ok($lvw===['Livestock.php'=>2] && preg_match('~function patchSettings.{0,700}?FOR UPDATE~s',$src['src/Livestock.php']),'lv_settings yalnız kilitli birleştirme ile yazılıyor'.($lvw!==['Livestock.php'=>2]?' — '.json_encode($lvw):''));

// 1h) Ön yüz: modül stil/kök kimlikleri, global değişkenler, sayfa kimlikleri ve çeviri anahtarları tekil.
$ids=[];$win=[];
foreach (glob("$R/public/*.js") as $f) { $s=file_get_contents($f); $b=basename($f);
  if (preg_match_all('~\.id\s*=\s*["\']([\w-]+)["\']~',$s,$m)) foreach (array_unique($m[1]) as $x) $ids[$x][]=$b;
  if (preg_match_all('~^\s*window\.(\w+)\s*=(?!=)~m',$s,$m)) foreach (array_unique($m[1]) as $x) $win[$x][]=$b; }
$d1=array_filter($ids,fn($f)=>count($f)>1); $d2=array_filter($win,fn($f)=>count($f)>1);
ok(!$d1 && !$d2,'JS modülleri birbirinin kimliğini/globalini ezmiyor'.($d1||$d2?' — '.json_encode($d1+$d2):''));
foreach (glob("$R/public/{,*/}*.html",GLOB_BRACE) as $f) { preg_match_all('~\bid="([^"{}$]+)"~',file_get_contents($f),$m); $d=array_keys(array_filter(array_count_values($m[1]),fn($n)=>$n>1));
  if ($d) ok(false,basename($f).' sayfasında tekrarlanan kimlik: '.implode(', ',$d)); }
ok(true,'HTML sayfalarında tekrarlanan kimlik yok');
foreach (glob("$R/public/ui-copy/*.json") as $f) { // JSON çözümleyici aynı anahtarın ilkini sessizce atar; burada sayılır
  preg_match_all('~"((?:[^"\\\\]|\\\\.)*)"(\s*:)?~',file_get_contents($f),$m,PREG_SET_ORDER);
  $keys=[]; foreach ($m as $x) if (!empty($x[2])) $keys[]=$x[1];
  $d=array_keys(array_filter(array_count_values($keys),fn($n)=>$n>1));
  if ($d) ok(false,basename($f).' çeviri anahtarı iki kez: '.implode(' | ',array_slice($d,0,5))); }
ok(true,'çeviri dosyalarında tekrarlanan anahtar yok');

// 2) Büyükbaş: tür ayarı ve sürü hedefleri aynı satırda; 12 paralel kayıt × 3 tur, hiçbir anahtar kaybolmaz.
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,$R))->install('Çakışma Test','05551000170','cakisma@example.test','Cakisma-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('d',32));
$l=$login->signIn('05551000170','Cakisma-test-secret-42','192.0.2.170',$now);
$actor=(new DealerWorkspace($db))->actor([SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']],$now);
$p=$actor['partner_id']; $lv=new Livestock($db);
$lv->post($actor,json_decode(json_encode(['op'=>'settings.save','settings'=>['koyun'=>['sponge'=>12]]])));
$lv->patchSettings($p,fn(array $s)=>['demoCleared'=>true]+$s);
$set=fn()=>json_decode((string)$db->query("SELECT data FROM lv_settings WHERE partner_id=".$db->quote($p))->fetchColumn(),true);
ok(($set()['koyun']['sponge']??0)===12 && ($set()['demoCleared']??false)===true,'birleştirme mevcut anahtarları koruyor');
for ($t=1;$t<=3;$t++) {
  $ps=[]; for ($i=0;$i<12;$i++) $ps[]=popen('php '.escapeshellarg(__FILE__).' lv '.escapeshellarg(json_encode($actor)).' '.$i.' 2>&1','r');
  $out=array_map(function($h){ $o=trim(stream_get_contents($h)); pclose($h); return $o; },$ps);
  $s=$set();
  ok(count(array_filter($out,fn($o)=>$o==='ok'))===12,"tur $t: 12 kayıt tamamlandı".(array_diff($out,['ok'])?' — '.json_encode(array_values(array_diff($out,['ok'])),JSON_UNESCAPED_UNICODE):''));
  ok(isset($s['herd']['milkPrice'],$s['sigir']['vwp']) && ($s['koyun']['sponge']??0)===12 && ($s['demoCleared']??false)===true,"tur $t: tür ayarı, sürü hedefi ve demo işareti birlikte duruyor");
}
ok(count($db->query("SELECT partner_id FROM lv_settings")->fetchAll())===1,'tek ayar satırı');

// 3) Evde Hizmet paket bayrağı yalnız kendi alanını değiştirir; paketin adı, fiyatı ve diğer yetkileri kalır.
$hv=new HomeVisit($db,['rateSecret'=>str_repeat('r',32),'encryptionKey'=>base64_encode(str_repeat('k',32)),'origin'=>'https://example.test']);
$db->exec("CREATE TABLE IF NOT EXISTS clinic_package_settings (plan_id varchar(40) NOT NULL PRIMARY KEY, settings longtext NOT NULL)");
$db->prepare('REPLACE INTO clinic_package_settings(plan_id,settings) VALUES (?,?)')->execute(['cakisma-pro',json_encode(['name'=>'Pro Ç','price'=>1234,'capabilities'=>['reports'=>true,'homeVisit'=>true]])]);
$db->prepare('REPLACE INTO clinic_package_settings(plan_id,settings) VALUES (?,?)')->execute(['cakisma-eski',json_encode(['name'=>'Eski'])]);
$hv->syncPackageFlag('cakisma-pro',false); $hv->syncPackageFlag('cakisma-eski',true);
$pk=fn($id)=>json_decode((string)$db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='$id'")->fetchColumn(),true);
ok($pk('cakisma-pro')==['name'=>'Pro Ç','price'=>1234,'capabilities'=>['reports'=>true,'homeVisit'=>false]],'paket bayrağı tek alanı değiştirdi');
ok($pk('cakisma-eski')==['name'=>'Eski'],'özellik listesi olmayan pakete dokunulmadı');
$hv->syncPackageFlag('cakisma-pro',true); ok($pk('cakisma-pro')['capabilities']['homeVisit']===true,'bayrak geri açıldı');
$db->exec("DELETE FROM clinic_package_settings WHERE plan_id LIKE 'cakisma-%'");
echo "Çakışma kalkanı: TAMAM\n";
