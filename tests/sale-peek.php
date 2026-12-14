<?php
declare(strict_types=1);
// Satış formu bilgi kartları (Hasta / Müşteri / Personel): personel kartı uç noktası yalnız klinik ekibine açık, başka bayi ekibini
// asla görmez, tutarlar (ciro/kâr) yalnız bayi yöneticisine gider, doğum tarihi/hobi/uzun biyografi kartta yoktur, sıralama önbelleği
// paralel isteklerde bayi başına tek satır kalır ve 5 dakikada yenilenir. Ayrıca istemci kodu ve 13 dil çevirisi durağan olarak denetlenir.
use VetNet\Cpanel\{Database,Installer,StaffProfiles};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code; } }
$dsn=getenv('VETNET_TEST_DSN');
$root=dirname(__DIR__);
$now=(new DateTimeImmutable('2026-12-14 10:00:00',new DateTimeZone('Europe/Istanbul')))->getTimestamp();
$actor=fn(string $a,string $p,string $role)=>['partner_id'=>$p,'membership_id'=>'m-'.$a.'-'.$p,'account_id'=>$a,'role'=>$role,'branch_id'=>$role==='dealer'?'':'merkez','name'=>$a,'modules'=>'{}'];
if (($argv[1]??'')==='card') { // paralel işçi
  $db=Database::connect($dsn,'root',''); usleep(random_int(0,30000));
  $r=(new StaffProfiles($db))->cards($actor($argv[2],$argv[3],$argv[4]),(int)$argv[5]);
  echo json_encode(array_map(fn($m)=>[$m['name'],$m['place'],$m['sales']],$r['members']),JSON_UNESCAPED_UNICODE); exit(0);
}

// 1) İstemci kodu ve çeviriler
$app=file_get_contents("$root/public/app.js");
foreach (['function vzPkInit','function vzPkPatient','function vzPkClient','function vzPkStaffHtml','/api/staff-profiles/cards','vzPkInit();'] as $n) ok(str_contains($app,$n),"app.js içinde eksik: $n");
ok(substr_count($app,'function vzPkInit(')===1,'vzPkInit iki kez tanımlı (kod üst üste gelmiş)');
ok(preg_match('/function vzSaleLayout\(\)\{.*?vzPkInit\(\);/s',$app)===1,'satış düzeni kartları başlatmıyor');
preg_match_all('/We\("([^"]+)"\)|ae\("([^"]+)"\)/',substr($app,strpos($app,'function vzPkStaffLoad'),strpos($app,'function vzSaleLayout(')-strpos($app,'function vzPkStaffLoad')),$mm);
$keys=array_unique(array_filter(array_merge($mm[1],$mm[2])));
ok(count($keys)>=20,'kart çeviri anahtarları bulunamadı');
foreach (glob("$root/public/ui-copy/*.json") as $f) { $j=json_decode(file_get_contents($f),true,512,JSON_THROW_ON_ERROR); $flat=$j['strings']??$j;
  foreach ($keys as $k) ok(isset($flat[$k]),basename($f)." çevirisi eksik: $k"); }
ok(count(glob("$root/public/ui-copy/*.json"))>=13,'dil dosyaları eksik');
$css=file_get_contents("$root/public/style.css");
ok(str_contains($css,'.vz-peek') && str_contains($css,'.vz-peek.is-sheet'),'kart stilleri eksik');
$idx=file_get_contents("$root/public/index.php");
ok(str_contains($idx,"=== 'cards') reply(\$staffProfiles->cards(\$actor,\$now))") || str_contains($idx,"==='cards') reply(\$staffProfiles->cards(\$actor,\$now))"),'kart uç noktası bağlı değil');

// 2) Sunucu
$db=Database::connect($dsn,'root','');
(new Installer($db,$root))->install('Kart Test','05551000244','kart@example.test','Kart-test-secret-4242');
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH2','Diğer Klinik','oth2@example.test',1,NOW(),NOW())")->execute();
$mk=function(string $a,string $partner,string $role,string $name,string $phone) use ($db,$actor){
  $db->prepare("INSERT IGNORE INTO identity_account(id,kind,identifier,password_hash,verified_at) VALUES (?,'phone',?,'x',1)")->execute([$a,$phone]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,'{}','active')")->execute(['m-'.$a.'-'.$partner,$a,$partner,$role,$role==='dealer'?'':'merkez',$name]);
  return $actor($a,$partner,$role);
};
$boss=$mk('a-boss',$p,'dealer','Bayi Yönetici','+905558000001');
$ayse=$mk('a-ayse',$p,'staff','Ayşe Yılmaz','+905558000002');
$can=$mk('a-can',$p,'staff','Can Demir','+905558000003');
$other=$mk('a-oth','p-other','dealer','Başka Bayi','+905558000004');
$s=new StaffProfiles($db);
$s->save($ayse,(object)['account'=>'a-ayse','name'=>'Ayşe Yılmaz','title'=>'Veteriner Hekim','specialty'=>'Cerrahi','birthday'=>'1990-12-14','bioShort'=>'Cerrahi alanında 8 yıl.','bio'=>'Uzun gizli biyografi','hobbies'=>'Koşu'],$now);

// Yetki: müşteri/boş rol giremez
foreach (['customer','owner','','admin'] as $role) ok(fails(fn()=>$s->cards($actor('a-x',$p,$role),$now),403),"'$role' rolü personel kartlarını gördü");
ok(fails(fn()=>$s->cards(['partner_id'=>'','account_id'=>'a-ayse','role'=>'staff'],$now),403),'bayisiz istek kabul edildi');

$c=$s->cards($ayse,$now);
$names=array_column($c['members'],'name');
ok(in_array('Ayşe Yılmaz',$names,true) && in_array('Can Demir',$names,true) && in_array('Bayi Yönetici',$names,true),'ekip üyeleri eksik');
ok(!in_array('Başka Bayi',$names,true),'başka bayinin personeli göründü');
$me=array_values(array_filter($c['members'],fn($m)=>$m['name']==='Ayşe Yılmaz'))[0];
ok($me['self'] && $me['title']==='Veteriner Hekim' && $me['bioShort']==='Cerrahi alanında 8 yıl.','kısa profil bilgisi gelmedi');
$flat=json_encode($c,JSON_UNESCAPED_UNICODE);
foreach (['1990','Koşu','Uzun gizli biyografi','birthday','hobbies','+90555'] as $secret) ok(!str_contains($flat,$secret),"kartta gizli bilgi sızdı: $secret");
foreach ($c['members'] as $m) ok(!array_key_exists('revenue',$m) && !array_key_exists('profit',$m),'personel tutarları gördü');
foreach ($s->cards($boss,$now)['members'] as $m) ok(array_key_exists('revenue',$m) && array_key_exists('profit',$m),'yönetici tutarları göremedi');
$o=$s->cards($other,$now);
ok(!array_intersect(['Ayşe Yılmaz','Can Demir','Bayi Yönetici'],array_column($o['members'],'name')),'başka bayi bu ekibi gördü');

// Önbellek: süresi içinde önbellek okunur, 5 dk sonra yenilenir, gelecekteki zaman damgası güvenilmez
$cnt=fn()=>(int)$db->query("SELECT COUNT(*) FROM staff_card_cache WHERE partner_id=".$db->quote($p))->fetchColumn();
ok($cnt()===1,'önbellek satırı yazılmadı');
$fake=json_encode(['a-ayse'=>['place'=>1,'points'=>30,'sales'=>12,'rankSales'=>1,'rankProfit'=>1,'revenue'=>1845000,'profit'=>500000]]);
$db->prepare("UPDATE staff_card_cache SET data=?,built_at=? WHERE partner_id=?")->execute([$fake,$now-60,$p]);
$m=fn($r,$n)=>array_values(array_filter($r['members'],fn($x)=>$x['name']===$n))[0];
$r=$s->cards($can,$now); ok($m($r,'Ayşe Yılmaz')['place']===1 && $m($r,'Ayşe Yılmaz')['sales']===12 && $r['ranked']===1,'önbellek kullanılmadı');
ok(!array_key_exists('revenue',$m($r,'Ayşe Yılmaz')),'önbellekten personele tutar sızdı');
ok($m($s->cards($boss,$now),'Ayşe Yılmaz')['revenue']===1845000,'yönetici önbellekteki ciroyu göremedi');
ok($m($s->cards($can,$now+301),'Ayşe Yılmaz')['place']===0,'süresi dolan önbellek yenilenmedi');
$db->prepare("UPDATE staff_card_cache SET data=?,built_at=? WHERE partner_id=?")->execute([$fake,$now+9999,$p]);
ok($m($s->cards($can,$now+400),'Ayşe Yılmaz')['place']===0,'gelecek tarihli önbellek güvenildi');
$db->prepare("UPDATE staff_card_cache SET data=?,built_at=?,period='2026-11' WHERE partner_id=?")->execute([$fake,$now-10,$p]);
ok($m($s->cards($can,$now),'Ayşe Yılmaz')['place']===0,'geçen ayın önbelleği kullanıldı');

// 3) Paralel: iki bayi aynı anda 24 istek → her bayide tek önbellek satırı, sonuçlar aynı, karışma yok
$db->exec("DELETE FROM staff_card_cache");
$procs=[];
for ($i=0;$i<24;$i++) { [$a,$pp,$role]=$i%3===2?['a-oth','p-other','dealer']:($i%2?['a-can',$p,'staff']:['a-boss',$p,'dealer']);
  $procs[]=[$pp,proc_open([PHP_BINARY,__FILE__,'card',$a,$pp,$role,(string)($now+1000)],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,['VETNET_TEST_DSN'=>$dsn]+getenv()),$pipes]; }
$res=[];
foreach ($procs as [$pp,$h,$pipes]) { $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]); $rc=proc_close($h); ok($rc===0,"paralel işçi hata verdi: $err"); $res[$pp][]=$out; }
foreach ($res as $pp=>$outs) ok(count(array_unique($outs))===1,"paralel sonuçlar farklı ($pp)");
ok(!str_contains($res['p-other'][0],'Ayşe') && !str_contains($res[$p][0],'Başka Bayi'),'paralelde bayiler karıştı');
ok((int)$db->query("SELECT COUNT(*) FROM staff_card_cache")->fetchColumn()===2,'paralelde önbellek satırı çoğaldı');
echo "sale-peek: TAMAM\n";
