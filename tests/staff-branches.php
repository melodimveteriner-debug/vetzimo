<?php
declare(strict_types=1);
// Personel şube yetkileri (CC2): iki şubeli personel tek şubeye indirilir, geri alınır (restore), görev değişir (Şube yöneticisi ↔ Personel),
// izinler tüm şubelerine birlikte yazılır, kullanıcı sınırı geri açmada da korunur, başka bayinin üyeliğine dokunulamaz,
// yetkisiz roller reddedilir ve 8 eşzamanlı süreçte (kapat / geri aç / görev / izin / aynı şubeye ekleme) kayıtlar tutarlı kalır.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
$now=time(); $login=new DealerLogin($db,str_repeat('s',32)); $identity=new IdentityApi($db);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];

// ── Alt süreç: aynı kişinin üyelikleri üzerinde rastgele işlemler
if (($argv[1] ?? '')==='worker') {
    $actor=$identity->actor($cookies($login->signIn('05551000731','Sube-test-secret-42','192.0.2.'.(10+(int)$argv[2]),$now)),$now); $scope=$actor['membership_id'];
    $ids=json_decode($argv[3],true); $errors=[];
    mt_srand((int)$argv[2]*7919);
    for ($i=0;$i<14;$i++) {
        $id=$ids[mt_rand(0,count($ids)-1)];
        $op=['revoke','restore','role','permissions','add-branch'][mt_rand(0,4)];
        $body=match($op){
            'role'=>(object)['membershipId'=>$id,'role'=>mt_rand(0,1)?'branch':'staff'],
            'permissions'=>(object)['membershipId'=>$id,'modules'=>(object)['appointments'=>mt_rand(0,1)?'write':'read','clients'=>'read'],'allBranches'=>(bool)mt_rand(0,1)],
            'add-branch'=>(object)['membershipId'=>$id,'branchId'=>'sube3'],
            default=>(object)['membershipId'=>$id],
        };
        try { $identity->manage($actor,$scope,$op,$body,$now); }
        catch (RuntimeException $e) { if (!in_array($e->getCode(),[409,422],true)) $errors[]=$op.': '.$e->getCode().' '.$e->getMessage(); }
        catch (\PDOException $e) { if (!in_array((int)($e->errorInfo[1]??0),[1213,1205],true)) $errors[]=$op.': PDO '.$e->getMessage(); }
    }
    echo json_encode($errors); exit(0);
}

(new Installer($db,dirname(__DIR__)))->install('Şube Yetki Test','05551000731','sube@example.test','Sube-test-secret-42');
$work=new DealerWorkspace($db); $api=new ClinicApi($work);
$dealer=$cookies($login->signIn('05551000731','Sube-test-secret-42','192.0.2.150',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id']; $partner=$actor['partner_id'];
$d=$work->read($dealer,$now); $s=$d['state'];
$s->branches[]=(object)['id'=>'sube2','name'=>'Emek Şube','city'=>'Ankara','status'=>'Aktif'];
$s->branches[]=(object)['id'=>'sube3','name'=>'Kızılay Şube','city'=>'Ankara','status'=>'Aktif'];
$api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]);
$manage=fn(string $op,array $body)=>$identity->manage($actor,$scope,$op,(object)$body,$now);
$row=function(string $id) use($db){ $q=$db->prepare('SELECT * FROM identity_membership WHERE id=?'); $q->execute([$id]); return $q->fetch(); };
$rows=function(string $phone) use($db,$partner){ $q=$db->prepare("SELECT m.* FROM identity_membership m JOIN identity_account a ON a.id=m.account_id WHERE m.partner_id=? AND a.identifier=? AND m.role IN ('branch','staff') ORDER BY m.branch_id"); $q->execute([$partner,$phone]); return $q->fetchAll(); };
$phoneOf=fn(string $p)=>'+90'.substr($p,1);

// Ahmet: Merkez'de şube yöneticisi (şifre ile, hemen etkin) → Emek Şube'ye de eklenir (ekran görüntüsündeki durum)
$inv=$identity->invite($actor,$scope,(object)['phone'=>'05551000732','name'=>'Ahmet Test','role'=>'branch','branchId'=>'merkez','method'=>'staff-password','password'=>'Ahmet-secret-1234','modules'=>(object)[]],$now);
$ahmetMain=$inv['membershipId'] ?? $inv['id'] ?? null;
if (!$ahmetMain) { $q=$db->prepare("SELECT m.id FROM identity_membership m JOIN identity_account a ON a.id=m.account_id WHERE a.identifier=? AND m.partner_id=?"); $q->execute([$phoneOf('05551000732'),$partner]); $ahmetMain=$q->fetchColumn(); }
ok(is_string($ahmetMain) && $row($ahmetMain)['status']==='active','Şifreli şube yöneticisi etkin açılmadı');
$manage('add-branch',['membershipId'=>$ahmetMain,'branchId'=>'sube2']);
$ah=$rows($phoneOf('05551000732'));
ok(count($ah)===2 && $ah[0]['status']==='active' && $ah[1]['status']==='active','İki şubeli yetki oluşmadı: '.json_encode(array_column($ah,'status')));
$second=array_values(array_filter($ah,fn($r)=>$r['branch_id']==='sube2'))[0]['id'];

// 1) Tek şubeye indir: Emek Şube kapatılır, Merkez etkin kalır; oturum anında düşer
$sess=$login->signIn('05551000732','Ahmet-secret-1234','192.0.2.151',$now);
$manage('revoke',['membershipId'=>$second]);
ok($row($second)['status']==='revoked' && $row($ahmetMain)['status']==='active','Bu şubeden çıkar diğer şubeyi de etkiledi');
// 2) Geri al: kapatılan şube yeniden açılır (şifresi olduğu için doğrudan etkin)
$manage('restore',['membershipId'=>$second]);
ok($row($second)['status']==='active','Geri al yetkiyi açmadı');
ok(str_contains(fails(fn()=>$manage('restore',['membershipId'=>$second]),'Açık üyelik tekrar geri açıldı',409),'zaten açık'),'Açık üyelikte yanlış mesaj');
// 3) Görev değişikliği: Emek Şube'de Personel olur, Merkez'de yönetici kalır; boş izin (tam yetki) personelde açık yazılır
$before=$row($second)['modules'];
$manage('role',['membershipId'=>$second,'role'=>'staff']);
$r2=$row($second);
ok($r2['role']==='staff' && $row($ahmetMain)['role']==='branch','Görev değişikliği yanlış üyeliğe yazıldı');
ok(json_decode($r2['modules'],true)==json_decode($before,true),'Görev değişiminde izinler değişti');
// Eski kayıt: boş izin ({}) ile şube yöneticisi → personele geçince tam yetki açıkça yazılır (yetki kaybolmaz)
$manage('role',['membershipId'=>$second,'role'=>'branch']);
$db->prepare("UPDATE identity_membership SET modules='{}' WHERE id=?")->execute([$second]);
$manage('role',['membershipId'=>$second,'role'=>'staff']);
$mods=json_decode($row($second)['modules'],true);
ok(($mods['appointments']??'')==='write' && ($mods['patients']??'')==='write' && ($mods['esmm']??'')==='none','Eski boş izinli yönetici personele geçince yetkiler kayboldu: '.json_encode($mods));
$manage('role',['membershipId'=>$second,'role'=>'branch']);
ok($row($second)['role']==='branch','Personelden yöneticiye geçiş olmadı');
fails(fn()=>$manage('role',['membershipId'=>$second,'role'=>'dealer']),'Geçersiz görev kabul edildi',422);
fails(fn()=>$manage('role',['membershipId'=>$second,'role'=>'customer']),'Hasta sahibi görevine geçildi',422);
// 4) İzinler: yalnız seçilen şube / tüm şubeler
$manage('permissions',['membershipId'=>$ahmetMain,'modules'=>(object)['appointments'=>'read','clients'=>'none']]);
ok(json_decode($row($ahmetMain)['modules'],true)['appointments']==='read' && json_decode($row($second)['modules'],true)['appointments']!=='read','Tek şube izni diğer şubeye sızdı');
$manage('permissions',['membershipId'=>$ahmetMain,'modules'=>(object)['appointments'=>'write','clients'=>'read','sales'=>'none'],'allBranches'=>true]);
$m1=json_decode($row($ahmetMain)['modules'],true); $m2=json_decode($row($second)['modules'],true);
ok($m1==$m2 && $m2['appointments']==='write' && $m2['clients']==='read','Tüm şubelere izin yazılmadı');
// 5) Taşı: Emek → Kızılay, sonra geri; aynı şubeye ikinci üyelik açılamaz
$manage('edit',['membershipId'=>$second,'name'=>'Ahmet Test','branchId'=>'sube3']);
ok($row($second)['branch_id']==='sube3','Taşıma yapılmadı');
fails(fn()=>$manage('edit',['membershipId'=>$second,'name'=>'Ahmet Test','branchId'=>'merkez']),'Aynı şubede iki üyelik oluştu',409);
$manage('edit',['membershipId'=>$second,'name'=>'Ahmet Test','branchId'=>'sube2']);
// 5b) Bir kişi bir şubede tek görevde: aynı şubeye farklı görevle davet / ekleme reddedilir
fails(fn()=>$identity->invite($actor,$scope,(object)['phone'=>'05551000732','name'=>'Ahmet Test','role'=>'staff','branchId'=>'merkez','method'=>'staff-email','email'=>'ahmet@example.test','modules'=>(object)[]],$now),'Aynı şubeye ikinci görevle davet açıldı',409);
fails(fn()=>$manage('add-branch',['membershipId'=>$second,'branchId'=>'merkez']),'Aynı şubeye ikinci görev eklendi',409);
// 6) Son şubeyi de kapat → hiçbir yere giremez; tümünü geri aç
$manage('revoke',['membershipId'=>$ahmetMain]); $manage('revoke',['membershipId'=>$second]);
ok(!$login->signIn('05551000732','Ahmet-secret-1234','192.0.2.152',$now),'Tüm yetkisi kapalı kişi giriş yaptı');
$manage('restore',['membershipId'=>$ahmetMain]); $manage('restore',['membershipId'=>$second]);
ok(!empty($login->signIn('05551000732','Ahmet-secret-1234','192.0.2.153',$now)['token']),'Geri açılan kişi giriş yapamadı');
// 6b) Kapalı satırdan başka şubeye ekleme: şifreli hesap yeni şubede etkin olur (bekleyene düşmez)
$manage('revoke',['membershipId'=>$second]);
$manage('add-branch',['membershipId'=>$second,'branchId'=>'sube3']);
$s3=array_values(array_filter($rows($phoneOf('05551000732')),fn($r)=>$r['branch_id']==='sube3'));
ok(count($s3)===1 && $s3[0]['status']==='active','Kapalı satırdan eklenen şube etkin değil: '.json_encode($s3));
$db->prepare('DELETE FROM identity_membership WHERE id=?')->execute([$s3[0]['id']]); $manage('restore',['membershipId'=>$second]);
// 7) Aktivasyonu tamamlanmamış kişi geri açılınca "bekliyor" olur (şifresiz etkin olmaz)
$inv2=$identity->invite($actor,$scope,(object)['phone'=>'05551000733','name'=>'Bekleyen Personel','role'=>'staff','branchId'=>'merkez','method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)[]],$now);
$pend=$rows($phoneOf('05551000733'))[0]['id'];
$manage('revoke',['membershipId'=>$pend]); $manage('restore',['membershipId'=>$pend]);
ok($row($pend)['status']==='pending','Şifresi olmayan hesap geri açılınca etkin oldu');
// 8) Kullanıcı sınırı: kapalı kişiyi geri açmak sınırı aşamaz
$db->prepare('UPDATE identity_membership SET status=? WHERE id=?')->execute(['revoked',$pend]);
$limit=(new \VetNet\Cpanel\Commerce($db))->packageActor(['partner_id'=>$partner])['packageLimits']['users']??null;
if ($limit!==null) {
    $active=(int)$db->query("SELECT COUNT(DISTINCT account_id) FROM identity_membership WHERE partner_id=".$db->quote($partner)." AND role IN ('branch','staff') AND status<>'revoked'")->fetchColumn();
    for ($i=$active;$i<$limit;$i++) $identity->invite($actor,$scope,(object)['phone'=>sprintf('0555200%04d',$i),'name'=>'Dolgu '.$i,'role'=>'staff','branchId'=>'merkez','method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)[]],$now);
    ok(str_contains(fails(fn()=>$manage('restore',['membershipId'=>$pend]),'Sınır doluyken kapalı kişi geri açıldı',422),'Kullanıcı hakkınız'),'Sınır mesajı yanlış');
    $db->exec("DELETE m FROM identity_membership m JOIN identity_account a ON a.id=m.account_id WHERE m.partner_id=".$db->quote($partner)." AND m.name LIKE 'Dolgu %'");
}
$manage('restore',['membershipId'=>$pend]);
// 9) Yetki: personel/şube yöneticisi oturumu ve başka bayinin üyeliği
$ahmetActor=$identity->actor($cookies($login->signIn('05551000732','Ahmet-secret-1234','192.0.2.154',$now)),$now);
fails(fn()=>$identity->manage($ahmetActor,$ahmetActor['membership_id'],'restore',(object)['membershipId'=>$pend],$now),'Şube yöneticisi üyelik geri açtı',403);
fails(fn()=>$identity->manage($ahmetActor,$ahmetActor['membership_id'],'role',(object)['membershipId'=>$pend,'role'=>'branch'],$now),'Şube yöneticisi görev değiştirdi',403);
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-sb-other','SBOTH','Başka Klinik','sbother@example.test',1,NOW(),NOW())")->execute();
$other=['role'=>'dealer','partner_id'=>'p-sb-other','membership_id'=>'m-sb-other','account_id'=>$actor['account_id'],'reauth_at'=>$now];
foreach (['restore','role','revoke','permissions'] as $op) fails(fn()=>$identity->manage($other,$other['membership_id'],$op,(object)['membershipId'=>$second,'role'=>'staff','modules'=>(object)[]],$now),'Başka bayi '.$op.' yaptı',404);
ok($row($second)['status']==='active','Başka bayi denemesi üyeliği değiştirdi');
// Eski yeniden doğrulama süresi dolunca işlem reddedilir
fails(fn()=>$identity->manage($actor,$scope,'restore',(object)['membershipId'=>$pend],$now+3600),'Süresi dolan doğrulamayla işlem yapıldı',403);

// 10) 8 eşzamanlı süreç: aynı kişinin iki şube yetkisi üzerinde kapat / geri aç / görev / izin / aynı şubeye ekleme
$ids=[$ahmetMain,$second]; $procs=[]; $pipes=[];
for ($i=0;$i<8;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'worker',(string)$i,json_encode($ids)],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,['VETNET_TEST_DSN'=>$dsn]+getenv());
$errs=[];
foreach ($procs as $i=>$p) { $out=stream_get_contents($pipes[$i][1]); $err=stream_get_contents($pipes[$i][2]); fclose($pipes[$i][1]); fclose($pipes[$i][2]); $code=proc_close($p);
    $list=json_decode((string)$out,true); if ($code!==0 || !is_array($list)) $errs[]="süreç $i: $code ".trim($out.$err); else array_push($errs,...$list); }
ok(!$errs,'Eşzamanlı işlemlerde beklenmeyen hata: '.implode(' | ',array_slice($errs,0,5)));
$after=$rows($phoneOf('05551000732'));
$byBranch=[]; foreach ($after as $r) $byBranch[$r['branch_id']]=($byBranch[$r['branch_id']]??0)+1;
ok(max($byBranch)===1,'Eşzamanlı işlemde aynı şubede çift ekip üyeliği: '.json_encode($byBranch));
ok(count(array_filter($after,fn($r)=>$r['branch_id']==='sube3'))<=1,'Kızılay Şube\'ye birden fazla ekleme yapıldı');
foreach ($after as $r) { ok(in_array($r['status'],['active','pending','revoked'],true) && in_array($r['role'],['branch','staff'],true),'Geçersiz durum/görev: '.json_encode($r));
    ok(is_array(json_decode($r['modules'],true)),'İzin JSON bozuldu'); ok($r['status']!=='pending','Şifreli hesap bekleyene düştü'); }
$dupAcc=(int)$db->query("SELECT COUNT(*) FROM identity_account WHERE identifier=".$db->quote($phoneOf('05551000732')))->fetchColumn();
ok($dupAcc===1,'Hesap çoğaldı');
// Kapalı üyeliğin oturumu kalmamalı
$stale=(int)$db->query("SELECT COUNT(*) FROM identity_session s JOIN identity_membership m ON m.id=s.membership_id WHERE m.partner_id=".$db->quote($partner)." AND m.status='revoked'")->fetchColumn();
ok($stale===0,'Kapalı üyelikte açık oturum kaldı');

// 11) Arayüz: kişi bazlı liste + kişi kartı + yeni işlemler, sürümler ve 13 dil
$root=dirname(__DIR__); $ui=file_get_contents($root.'/public/clinic-accounts-ui.js');
foreach (['function personCard(','api("restore"','api("role"','allBranches:both','"Bu şubeden çıkar"','"Geri al"','"Geri aç"','"Başka şubeye taşı"','"+ Şube ekle"','"Tüm şubelerde erişimi kapat"','"Şubeler ve görevler"','reopenPhone','undoAction'] as $needle)
    ok(str_contains($ui,$needle),'Arayüzde eksik: '.$needle);
ok(str_contains(file_get_contents($root.'/public/clinic-suite-ui.js'),'clinic-accounts-ui.js?v=r82'),'Hesaplar arayüz sürümü yenilenmedi');
ok(str_contains(file_get_contents($root.'/public/index.php'),"'add-branch','restore','role'"),'Sunucu rotası yeni işlemleri kabul etmiyor');
ok(str_contains(file_get_contents($root.'/public/clinic-experience.css'),'.ca-person-head'),'Kişi kartı stili yok');
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $l) {
    $j=json_decode(file_get_contents($root."/public/ui-copy/$l.json"),true);
    foreach (['Şube yetkileri','Bu şubeden çıkar','Geri aç','Şubeler ve görevler','Tüm şubelerde erişimi kapat'] as $k) ok(!empty($j[$k]),"$l çevirisi eksik: $k");
}
echo "staff-branches: tamam (tek şubeye indir, geri al, görev değişimi, tüm şubelere izin, taşıma, sınır, yetki/izolasyon, 8 süreç eşzamanlı, 13 dil)\n";
