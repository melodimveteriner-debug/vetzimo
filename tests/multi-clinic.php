<?php
declare(strict_types=1);
// Birden çok klinikte hesabı olan kişi: girişte klinik seçimi, varsayılan klinik (sormadan açılış), yetki yalıtımı, eşzamanlı kayıt.
use VetNet\Cpanel\{Database,Installer,DealerLogin,IdentityApi,SessionRepository};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code; } }
const PHONE='05551000188', PASS='Coklu-klinik-secret-42';
$dsn=getenv('VETNET_TEST_DSN');
if (($argv[1] ?? '')==='child') {
    $db=Database::connect($dsn,'root','');
    $login=new DealerLogin($db,str_repeat('m',32));
    $r=$login->signIn(PHONE,PASS,'192.0.2.'.(10+(int)$argv[2]),(int)$argv[3]);
    $cookies=[SessionRepository::SESSION_COOKIE=>$r['token'],SessionRepository::DEVICE_COOKIE=>$r['device']];
    $api=new IdentityApi($db);
    $actor=$api->actor($cookies,(int)$argv[3]);
    $api->select($cookies,$actor,$argv[4],(int)$argv[3],true);
    exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Birinci Klinik',PHONE,'coklu@example.test',PASS);
$now=time(); $login=new DealerLogin($db,str_repeat('m',32)); $api=new IdentityApi($db);
$account=(string)$db->query("SELECT id FROM identity_account WHERE identifier='+905551000188'")->fetchColumn();
$memberA=(string)$db->query("SELECT id FROM identity_membership WHERE account_id=".$db->quote($account))->fetchColumn();
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-ikinci','IKINCI','İkinci Klinik','ikinci@example.test',1,'2026-12-01','2026-12-01')")->execute();
$db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,modules,status) VALUES ('uye-ikinci',?,'p-ikinci','dealer','{}','active')")->execute([$account]);
// Başka bir kişinin üyeliği (seçilememeli)
$db->prepare("INSERT INTO identity_account(id,kind,identifier) VALUES ('baska-hesap','phone','+905551000177')")->execute();
$db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,modules,status) VALUES ('uye-baska','baska-hesap','p-ikinci','dealer','{}','active')")->execute();

$in=function(int $t) use ($login,$api): array {
    $r=$login->signIn(PHONE,PASS,'192.0.2.50',$t);
    ok(isset($r['token']),'Giriş olmadı');
    $c=[SessionRepository::SESSION_COOKIE=>$r['token'],SessionRepository::DEVICE_COOKIE=>$r['device']];
    return [$r,$c,$api->actor($c,$t)];
};
// 1) Varsayılan yok: girişten sonra klinik seçme ekranı, iki klinik listelenir
[$r,$c,$actor]=$in($now);
ok($r['destination']==='/app?kurum=1','İki klinikte klinik seçimi sorulmadı: '.$r['destination']);
$s=$api->session($actor,$now);
ok(count($s['members'])===2 && $s['defaultId']===null,'Klinikler listelenmedi');
ok(in_array('İkinci Klinik',array_column($s['members'],'partner'),true),'İkinci klinik listede yok');
ok(fails(fn()=>$api->select($c,$actor,'uye-baska',$now),403),'Başkasının üyeliği seçildi');
// 2) İkinci klinik varsayılan yapılır → sonraki girişte sormadan o klinik açılır
$api->select($c,$actor,'uye-ikinci',$now,true);
ok($api->session($api->actor($c,$now),$now)['defaultId']==='uye-ikinci','Varsayılan kaydedilmedi');
[$r,$c,$actor]=$in($now+10);
ok($r['destination']==='/clinic' && $actor['membership_id']==='uye-ikinci' && $actor['partner_id']==='p-ikinci','Varsayılan klinik açılmadı');
// Klinik değiştirince yetkiler o kliniğinkine geçer
$api->select($c,$actor,$memberA,$now+11);
$a2=$api->actor($c,$now+11);
ok($a2['membership_id']===$memberA && $a2['partner_id']!=='p-ikinci','Klinik değiştirilemedi');
ok($api->session($a2,$now+11)['defaultId']==='uye-ikinci','Tercih belirtmeden geçiş varsayılanı değiştirdi');
// 3) Varsayılan kaldırılır → tekrar sorulur
$api->select($c,$a2,$memberA,$now+12,false);
[$r]=$in($now+20);
ok($r['destination']==='/app?kurum=1','Varsayılan kaldırıldı ama sormadı');
// 4) Varsayılan klinikteki üyelik kapatılırsa: tek klinik kalır, doğrudan o açılır
[$r,$c,$actor]=$in($now+30);
$api->select($c,$actor,'uye-ikinci',$now+30,true);
$db->exec("UPDATE identity_membership SET status='revoked' WHERE id='uye-ikinci'");
[$r,$c,$actor]=$in($now+40);
ok($r['destination']==='/clinic' && $actor['membership_id']===$memberA,'Kapatılan varsayılan klinik açıldı');
ok($api->session($actor,$now+40)['defaultId']===null,'Geçersiz varsayılan gösterildi');
$db->exec("UPDATE identity_membership SET status='active' WHERE id='uye-ikinci'");
// 5) Eşzamanlı: 6 oturum aynı anda farklı klinikleri varsayılan yapar → tek satır, geçerli bir üyelik
$db->exec('DELETE FROM identity_login_window');
$procs=[];
foreach (range(1,6) as $i) $procs[]=proc_open([PHP_BINARY,__FILE__,'child',(string)$i,(string)($now+50),$i%2?'uye-ikinci':$memberA],[],$pipes,null,['VETNET_TEST_DSN'=>$dsn]);
foreach ($procs as $p) ok(proc_close($p)===0,'Eşzamanlı seçim hata verdi');
$rows=$db->query("SELECT membership_id FROM identity_default_membership WHERE account_id=".$db->quote($account))->fetchAll(PDO::FETCH_COLUMN);
ok(count($rows)===1 && in_array($rows[0],['uye-ikinci',$memberA],true),'Eşzamanlı kayıtta varsayılan bozuldu');
$db->exec('DELETE FROM identity_login_window');
[$r,,$actor]=$in($now+60);
ok($r['destination']==='/clinic' && $actor['membership_id']===$rows[0],'Eşzamanlı sonrası varsayılan açılmadı');
echo "PASS Çoklu klinik: girişte seçim, varsayılan klinik, geçiş, yetki yalıtımı, kapatılan üyelik, eşzamanlı kayıt\n";
