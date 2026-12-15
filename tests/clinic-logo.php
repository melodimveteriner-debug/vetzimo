<?php
declare(strict_types=1);
// Klinik logosu (Ayarlar › İşletme bilgileri): yalnız bayi yöneticisi yükler/kaldırır, şirket bilgilerine dokunmaz,
// tek depo (Yasal Metinler ile aynı) kullanılır; KVKK onay sayfası, imzalı kayıt, onam anteti ve çıktı şablonlarında
// otomatik görünür; imza özeti (hash) değişmez; geçersiz görseller reddedilir; eşzamanlı yüklemelerde kayıt tutarlı kalır.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,ClientPermit,Commerce,ClinicLegal,PrintTemplates};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
function png(int $w,int $h,int $seed): string { $im=imagecreatetruecolor($w,$h); imagefill($im,0,0,imagecolorallocate($im,$seed%255,90,160)); imagestring($im,5,4,4,'VZ'.$seed,imagecolorallocate($im,255,255,255)); ob_start(); imagepng($im); return 'data:image/png;base64,'.base64_encode((string)ob_get_clean()); }
$dsn=getenv('VETNET_TEST_DSN');

if (($argv[1] ?? '')==='child') {
  // Eşzamanlı işlem: aynı klinikte sırayla logo yükle / kaldır / oku; ayrıca kendi (ayrı) kliniğine yükle.
  $db=Database::connect($dsn,'root',''); $legal=new ClinicLegal($db);
  $partner=$argv[2]; $n=(int)$argv[3];
  $dealer=['role'=>'dealer','partner_id'=>$partner,'name'=>'Yönetici '.$n];
  $own=['role'=>'dealer','partner_id'=>'logo-iz-'.$n,'name'=>'Ayrı '.$n];
  for ($i=0;$i<12;$i++) {
    $r=$legal->saveLogo($dealer,(object)['logo'=>($i+$n)%4===3 ? false : png(64+$n,48+$i,$n*20+$i)],2100000000+$i);
    if (($i+$n)%4!==3 && !preg_match('~\A/yasal/[a-z0-9]{12}/logo\?v=\d+\z~',(string)$r['logo'])) { fwrite(STDERR,"yükleme adresi yok\n"); exit(1); }
    $legal->letterhead($partner);
  }
  $legal->saveLogo($own,(object)['logo'=>png(40,40,$n)],2100000100);
  echo 'ok'; exit(0);
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Logo Test','05551000177','logo@example.test','Logo-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('q',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000177','Logo-test-secret-42','192.0.2.177',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=(new Commerce($db))->packageActor($identity->actor($cookies,$now)); $actor['name']='Dr. Ayşe';
$partner=(string)$actor['partner_id'];
$data=$work->read($cookies,$now); $state=$data['state'];
$state->preferences=(object)array_merge((array)($state->preferences??[]),['clinic'=>'Pati Veteriner Kliniği','phone'=>'0222 111 22 33','address'=>'Odunpazarı / Eskişehir']);
$state->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Yılmaz','phone'=>'0532 111 22 33','sms'=>'Yok','whatsapp'=>'Var','emailPermission'=>'Yok']];
$api->save($cookies,$actor['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$state]);
$legal=new ClinicLegal($db,'https://klinik.example');
$dealer=['role'=>'dealer','partner_id'=>$partner,'name'=>'Dr. Ayşe'];

// 1) Yetki: personel ve şube yöneticisi logo değiştiremez.
foreach (['staff','branch'] as $role) {
  try { $legal->saveLogo(['role'=>$role,'partner_id'=>$partner,'name'=>'X'],(object)['logo'=>png(64,64,1)],$now); $leak=true; } catch (RuntimeException $e) { $leak=$e->getCode()!==403; }
  ok(!$leak,$role.' logo değiştirebildi');
}
ok($legal->letterhead($partner)['logo']===null,'Yükleme öncesi logo görünüyor');

// 2) Geçersiz görseller reddedilir.
$gif='data:image/gif;base64,'.base64_encode((string)base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=='));
foreach ([$gif, png(10,10,2), 'data:image/png;base64,AAAA', 'javascript:alert(1)', str_repeat('A',10)] as $i=>$bad) {
  try { $legal->saveLogo($dealer,(object)['logo'=>$bad],$now); $accepted=true; } catch (RuntimeException $e) { $accepted=$e->getCode()!==422; }
  ok(!$accepted,'Geçersiz logo kabul edildi #'.$i);
}
try { $legal->saveLogo($dealer,(object)[],$now); $accepted=true; } catch (RuntimeException) { $accepted=false; }
ok(!$accepted,'Logo alanı olmadan istek kabul edildi');

// 3) Yükleme: şirket bilgilerine dokunmaz, tek depo; aynı saniyede tekrar yüklemede adres (sürüm) değişir.
$r1=$legal->saveLogo($dealer,(object)['logo'=>png(300,120,3)],$now);
$r2=$legal->saveLogo($dealer,(object)['logo'=>png(320,120,4)],$now);
ok(is_string($r1['logo']) && is_string($r2['logo']) && $r1['logo']!==$r2['logo'] && $r1['canEdit']===true,'Logo adresi tazelenmedi');
$o=$legal->overview(['role'=>'staff','partner_id'=>$partner,'name'=>'P']);
ok($o['logo']===$r2['logo'] && !$o['filled'],'Logo Yasal Metinler ile aynı depodan okunmuyor veya şirket bilgisi kendiliğinden doldu');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_legal_profile WHERE partner_id=".$db->quote($partner))->fetchColumn()===1,'Klinik için birden fazla profil satırı oluştu');
$legal->saveProfile($dealer,(object)['company'=>(object)['klinik'=>'Pati Veteriner Kliniği','adres'=>'Odunpazarı / Eskişehir','telefon'=>'0222 111 22 33']],$now+1);
ok($legal->letterhead($partner)['logo']!==null,'Şirket bilgisi kaydı logoyu sildi');
$row=$db->query("SELECT logo_type,LENGTH(logo) AS n FROM clinic_legal_profile WHERE partner_id=".$db->quote($partner))->fetch(PDO::FETCH_ASSOC);
ok($row['logo_type']==='image/png' && (int)$row['n']>50,'Logo baytları saklanmadı');
$head=$legal->letterhead($partner);
ok(preg_match('~\A/yasal/[a-z0-9]{12}/logo\?v=\d+\z~',(string)$head['logo'])===1,'Antet logo adresi yanlış');

// 4) KVKK onay formu: açılış sayfasında ve imzalı kayıtta logo; imza özeti değişmez.
$permits=new ClientPermit($db,'https://klinik.example');
$c=$permits->create($actor,(object)['client'=>'c1','method'=>'link'],$now);
$token=substr($c['url'],strlen('https://klinik.example/o/'));
$open=$permits->open($token,$now);
$stored=(string)$db->query('SELECT doc_hash FROM clinic_client_permit LIMIT 1')->fetchColumn();
ok(($open['doc']['logo'] ?? null)===$head['logo'] && $open['hash']===$stored,'Onay formuna logo gelmedi veya özet değişti');
$html=ClientPermit::html($open['doc'],$open['hash'],'sign');
ok(str_contains($html,'<img class="pm-logo" src="'.htmlspecialchars($head['logo'],ENT_QUOTES).'"') && str_contains($html,'permit-sign.css?v=6'),'Onay sayfasında logo görünmüyor');
ok(!str_contains((string)$db->query('SELECT doc FROM clinic_client_permit LIMIT 1')->fetchColumn(),'/logo?v='),'Logo imzalı belge içeriğine kaydedildi');
$evil=$open['doc']; $evil['logo']='javascript:alert(1)';
ok(!str_contains(ClientPermit::html($evil,$open['hash'],'sign'),'pm-logo'),'Güvenilmeyen logo adresi sayfaya basıldı');
$rec=$permits->signedDocument($actor,$c['permit']['id']);
ok(str_contains(ClientPermit::html($rec['doc'],$rec['hash'],'record',$rec),'class="pm-logo"'),'İmzalı kayıt görünümünde logo yok');

// 5) Çıktı şablonları logoyu otomatik alır.
$print=(new PrintTemplates($db))->listing($actor,$work->read($cookies,$now)['state']);
ok($print['clinic']['logo']===$head['logo'],'Çıktı şablonlarına logo gelmedi');

// 6) Kaldırma: tüm belgelerden düşer.
$r=$legal->saveLogo($dealer,(object)['logo'=>false],$now+2);
ok($r['logo']===null && $legal->letterhead($partner)['logo']===null,'Logo kaldırılmadı');
$open=$permits->open($token,$now);
ok(($open['doc']['logo'] ?? null)===null && !str_contains(ClientPermit::html($open['doc'],$open['hash'],'sign'),'pm-logo'),'Kaldırılan logo onay sayfasında kaldı');
ok((new PrintTemplates($db))->listing($actor,$work->read($cookies,$now)['state'])['clinic']['logo']==='','Kaldırılan logo çıktıda kaldı');
ok($legal->overview($dealer)['filled'],'Logo kaldırma şirket bilgilerini sildi');

// 7) Bayi izolasyonu: başka klinik bu kliniğin logosunu görmez.
$legal->saveLogo($dealer,(object)['logo'=>png(80,80,5)],$now+3);
ok($legal->letterhead('baska-bayi-yok')['logo']===null,'Başka bayiye logo sızdı');

// 8) 8 eşzamanlı işlem: aynı klinikte yükle/kaldır/oku + her işlem ayrı klinik.
$procs=[];$pipes=[];
for ($k=0;$k<8;$k++) $procs[$k]=proc_open([PHP_BINARY,__FILE__,'child',$partner,(string)$k],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$k],null,['VETNET_TEST_DSN'=>$dsn]+getenv());
foreach ($procs as $k=>$p) { $out=stream_get_contents($pipes[$k][1]); $err=stream_get_contents($pipes[$k][2]); $code=proc_close($p); ok($code===0 && $out==='ok','Eşzamanlı işlem #'.$k.' başarısız: '.trim($err)); }
$row=$db->query("SELECT logo IS NOT NULL AS has_logo,logo_type FROM clinic_legal_profile WHERE partner_id=".$db->quote($partner))->fetch(PDO::FETCH_ASSOC);
ok(((int)$row['has_logo']===1)===($row['logo_type']!==null),'Eşzamanlı yüklemede logo ile türü tutarsız kaldı');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_legal_profile WHERE partner_id=".$db->quote($partner))->fetchColumn()===1,'Eşzamanlı işlemde mükerrer profil oluştu');
$keys=$db->query("SELECT partner_id,public_key FROM clinic_legal_profile WHERE partner_id LIKE 'logo-iz-%'")->fetchAll(PDO::FETCH_KEY_PAIR);
ok(count($keys)===8 && count(array_unique($keys))===8,'Ayrı kliniklerin logo anahtarları çakıştı');
foreach (array_keys($keys) as $p) ok(str_contains((string)$legal->letterhead($p)['logo'],'/yasal/'.$keys[$p].'/'),'Ayrı kliniğin logosu karıştı: '.$p);
$db->exec("DELETE FROM clinic_legal_profile WHERE partner_id LIKE 'logo-iz-%'");

// 9) Arayüz ve sürümler.
$root=dirname(__DIR__);
$app=file_get_contents($root.'/public/app.js');
ok(str_contains($app,'u==="İşletme bilgileri"?vzLogoField():""') && str_contains($app,'action:"logo"') && str_contains($app,'function vzLogoShrink('),'Ayarlar › İşletme bilgileri logo alanı yok');
ok(str_contains(file_get_contents($root.'/public/index.php'),"\$legalAction==='logo'"),'Logo ucu yok');
ok(str_contains(file_get_contents($root.'/public/clinic-tools-ui.js'),'^\/yasal\/[a-z0-9]{6,40}\/logo\?v=\d+$') && str_contains(file_get_contents($root.'/public/clinic-suite-ui.js'),'clinic-tools-ui.js?v=3') && preg_match('~clinic-suite-ui\.js\?v=r(\d+)~',$app,$sv) && (int)$sv[1]>=95,'Çıktı önizlemesi logoyu kabul etmiyor veya sürüm yenilenmedi');
ok(str_contains(file_get_contents($root.'/public/permit-sign.css'),'.pm-logo{'),'Logo stili yok');
foreach (['src/ClientPermit.php','src/ClinicConsent.php','src/OwnerPayment.php','public/index.php'] as $f) ok(!str_contains(file_get_contents($root.'/'.$f),'permit-sign.css?v=4'),'Eski stil sürümü kaldı: '.$f);
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lang) {
  $t=json_decode(file_get_contents($root.'/public/ui-copy/'.$lang.'.json'),true);
  foreach (['Klinik logosu','Logo yok','Logo yükle','Logoyu değiştir','Logoyu kaldır','Logo kaydedildi. Tüm formlarda otomatik görünecek.','Logoyu yalnız bayi yöneticisi değiştirebilir.','Logo küçültülemedi; daha küçük bir görsel deneyin.'] as $k) ok(isset($t[$k]) && $t[$k]!=='','Çeviri eksik: '.$lang.' · '.$k);
}
echo "Klinik logosu: ayarlardan yükleme, onam/KVKK/çıktılarda otomatik logo ve eşzamanlı işlem doğru\n";
