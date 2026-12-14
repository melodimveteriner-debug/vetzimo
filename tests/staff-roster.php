<?php
declare(strict_types=1);
// Ekip Profilleri ve Prim Raporu kadrosu: davet edilip henüz giriş yapmamış personel de listede, satışı olmayan üye 0 ile görünür,
// devre dışı bırakılan (işten çıkış) görünmez, silinen personelin profil/fotoğraf/puan geçmişi tamamen silinir.
// Satıştaki ad farklı yazılsa da (büyük/küçük harf, "Dr.", "(Şube)") doğru kişiye sayılır; eşleşmeyenler yöneticiye listelenir ve elle bağlanır.
// Tahsil edilmeyen satışlar sıralamaya girmez ama sayısı/tutarı ayrıca gösterilir (tutar yalnız yönetici ve kişinin kendisine).
// Paralel: 16 süreç aynı anda farklı ad eşleştirmesi kaydeder → hiçbiri kaybolmaz; kurallar kaydı eşleştirmeleri silmez.
use VetNet\Cpanel\{Database,Installer,StaffProfiles,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code; } }
$dsn=getenv('VETNET_TEST_DSN');
if (!getenv('VETNET_STORAGE')) putenv('VETNET_STORAGE='.sys_get_temp_dir().'/vz-roster-'.getmypid());
$now=(new DateTimeImmutable('2026-12-14 10:00:00',new DateTimeZone('Europe/Istanbul')))->getTimestamp();
$actor=fn(string $a,string $p,string $role)=>['partner_id'=>$p,'membership_id'=>'m-'.$a.'-'.$p,'account_id'=>$a,'role'=>$role,'branch_id'=>$role==='dealer'?'':'merkez','name'=>$a,'modules'=>'{}','reauth_at'=>$now];
if (($argv[1]??'')==='alias') {
  $db=Database::connect($dsn,'root',''); usleep(random_int(0,40000));
  (new StaffProfiles($db))->saveAlias($actor('a-boss',$argv[2],'dealer'),(object)['name'=>$argv[3],'account'=>$argv[4]],$now); echo 'ok'; exit(0);
}
// Ad sadeleştirme
foreach ([['Dr. AYŞE  Yılmaz (Merkez)','ayşe yılmaz'],['İrem IŞIK','irem ışık'],['vet. hek. Can Demir','can demir'],['  Merve   YÜCEL ','merve yücel']] as [$in,$out])
  ok(StaffProfiles::norm($in)===$out,"ad sadeleştirme yanlış: $in → ".StaffProfiles::norm($in));

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Kadro Test','05551000255','kadro@example.test','Kadro-test-secret-4242');
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$mk=function(string $a,string $role,string $name,string $phone,string $status='active') use ($db,$p,$actor){
  $db->prepare("INSERT IGNORE INTO identity_account(id,kind,identifier,password_hash,verified_at) VALUES (?,'phone',?,'x',1)")->execute([$a,$phone]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,'{}',?)")->execute(['m-'.$a.'-'.$p,$a,$p,$role,$role==='dealer'?'':'merkez',$name,$status]);
  return $actor($a,$p,$role);
};
$boss=$mk('a-boss','dealer','Bayi Yönetici','+905559000001');
$ayse=$mk('a-ayse','staff','Ayşe Yılmaz','+905559000002');
$can=$mk('a-can','staff','Can Demir','+905559000003');
$yeni=$mk('a-yeni','staff','Yeni Davetli','+905559000004','pending');
$eski=$mk('a-eski','staff','Eski Çalışan','+905559000005','revoked');
$sil=$mk('a-sil','staff','Silinecek Kişi','+905559000006');
$s=new StaffProfiles($db);

// Satışlar: farklı yazılmış adlar + tahsil edilmeyen satış + hiç eşleşmeyen ad
$login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000255','Kadro-test-secret-4242','192.0.2.61',time());
$ck=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$d=$work->read($ck,time()); $st=$d['state'];
$sale=fn($id,$who,$amt,$paid)=>(object)['id'=>$id,'branch'=>'merkez','client'=>'','date'=>'2026-12-05','amount'=>(string)$amt,'paid'=>(string)$paid,'detail'=>'Muayene','method'=>'Nakit','clinician'=>$who,
  'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>(string)$amt,'vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'stockAllocations'=>'[]'];
$st->sales[]=$sale('s1','Dr. AYŞE yılmaz (Merkez)',500,500);
$st->sales[]=$sale('s2','ayşe YILMAZ',300,300);
$st->sales[]=$sale('s3','Ayşe Yılmaz',700,0);            // tahsil edilmedi
$st->sales[]=$sale('s4','Silinecek Kişi',200,200);
$st->sales[]=$sale('s5','C. Demir',400,400);              // eşleşmeyen ad
$st->sales[]=$sale('s6','Eski Çalışan',900,900);          // devre dışı personel
$api->save($ck,$identity->actor($ck,time())['membership_id'],time(),(object)['revision'=>$d['revision'],'state'=>$st]);

$ov=$s->overview($boss,$now);
$names=array_column($ov['members'],'memberName');
ok(in_array('Yeni Davetli',$names,true),'davet edilip henüz giriş yapmamış personel listede yok');
ok(!in_array('Eski Çalışan',$names,true),'devre dışı bırakılan personel listede görünüyor');
$live=[]; foreach ($ov['board']['live'] as $r) $live[$r['name']]=$r;
ok(isset($live['Yeni Davetli'],$live['Can Demir']) && $live['Yeni Davetli']['sales']===0,'satışı olmayan ekip üyesi canlı sıralamada yok');
ok(!isset($live['Eski Çalışan']),'devre dışı personel sıralamada');
ok($live['Ayşe Yılmaz']['sales']===2 && $live['Ayşe Yılmaz']['revenue']===80000,'farklı yazılmış ad doğru kişiye sayılmadı: '.json_encode($live['Ayşe Yılmaz']));
ok($live['Ayşe Yılmaz']['pendingCount']===1 && $live['Ayşe Yılmaz']['pending']===70000,'tahsil edilmeyen satış gösterilmedi');
ok($live['Ayşe Yılmaz']['rankSales']===1,'tahsil edilen satış sıralaması yanlış');
$um=array_column($ov['board']['unmatched'],'name');
ok(in_array('C. Demir',$um,true) && !in_array('Ayşe Yılmaz',$um,true),'eşleşmeyen ad listesi yanlış: '.json_encode($um,JSON_UNESCAPED_UNICODE));
// Personel kartı: tahsil bekleyen sayı herkese, tutar yalnız yönetici ve kişinin kendisine
$card=fn($who,$name)=>array_values(array_filter($s->cards($who,$now)['members'],fn($m)=>$m['name']===$name))[0];
ok($card($can,'Ayşe Yılmaz')['pendingCount']===1 && !array_key_exists('pending',$card($can,'Ayşe Yılmaz')),'tahsil bekleyen tutar başka personele gitti');
$db->exec("DELETE FROM staff_card_cache");
ok($card($ayse,'Ayşe Yılmaz')['pending']===70000,'kişi kendi tahsil bekleyen tutarını göremedi');
ok($card($boss,'Ayşe Yılmaz')['pending']===70000,'yönetici tahsil bekleyen tutarı göremedi');
ok(!array_filter($s->cards($boss,$now)['members'],fn($m)=>$m['name']==='Eski Çalışan'),'devre dışı personelin kartı var');

// Elle eşleştirme: yalnız yönetici, yalnız kendi ekibi
ok(fails(fn()=>$s->saveAlias($ayse,(object)['name'=>'C. Demir','account'=>'a-can'],$now),403),'personel ad eşleştirdi');
ok(fails(fn()=>$s->saveAlias($boss,(object)['name'=>'C. Demir','account'=>'a-eski'],$now),404),'devre dışı personele ad bağlandı');
ok(fails(fn()=>$s->saveAlias($boss,(object)['name'=>'','account'=>'a-can'],$now),422),'boş ad kabul edildi');
$ov=$s->saveAlias($boss,(object)['name'=>'C. Demir','account'=>'a-can'],$now);
$live=[]; foreach ($ov['board']['live'] as $r) $live[$r['name']]=$r;
ok($live['Can Demir']['sales']===1 && !in_array('C. Demir',array_column($ov['board']['unmatched'],'name'),true),'elle eşleştirme uygulanmadı');
$s->saveRules($boss,(object)['rules'=>['profit'=>[100,60,30],'sales'=>[100,60,30],'pointValue'=>1]],$now);
ok(($s->rules($p)['aliases']['c demir'] ?? '')==='a-can','kural kaydı ad eşleştirmesini sildi');

// Paralel: 16 süreç aynı anda farklı ad eşleştirmesi → hepsi kalır
$ps=[]; for($i=0;$i<16;$i++) $ps[]=popen('php '.escapeshellarg(__FILE__).' alias '.escapeshellarg($p).' '.escapeshellarg("Takma Ad $i").' '.($i%2?'a-ayse':'a-can').' 2>&1','r');
$out=array_map(function($h){ $o=trim((string)stream_get_contents($h)); pclose($h); return $o; },$ps);
ok(count(array_filter($out,fn($o)=>$o==='ok'))===16,'paralel eşleştirme hata verdi: '.implode('|',$out));
$al=$s->rules($p)['aliases'];
for($i=0;$i<16;$i++) ok(($al["takma ad $i"] ?? '')===($i%2?'a-ayse':'a-can'),"paralel eşleştirmede kayıp: takma ad $i");
ok(($al['c demir'] ?? '')==='a-can','paralel kayıtlar eski eşleştirmeyi ezdi');

// Silinen personel: profil, fotoğraf, puan geçmişi, eşleştirme tamamen kalkar
$s->save($boss,(object)['account'=>'a-sil','name'=>'Silinecek Kişi','title'=>'Teknisyen','specialty'=>'','birthday'=>'1991-03-03','bioShort'=>'x','bio'=>'','hobbies'=>''],$now);
$im=imagecreatetruecolor(300,300); ob_start(); imagejpeg($im,null,80); $jpg='data:image/jpeg;base64,'.base64_encode((string)ob_get_clean());
$s->photo($boss,(object)['account'=>'a-sil','image'=>$jpg],$now);
$photo=(string)$db->query("SELECT photo FROM staff_profile WHERE account_id='a-sil'")->fetchColumn();
$db->prepare("INSERT INTO staff_points(partner_id,period,account_id,name,revenue,profit,sales,rank_profit,rank_sales,points,bonus) VALUES (?,?,?,?,0,0,1,0,1,100,0)")->execute([$p,'2026-11','a-sil','Silinecek Kişi']);
$s->saveAlias($boss,(object)['name'=>'S. Kişi','account'=>'a-sil'],$now);
$identity->manage($boss,$boss['membership_id'],'delete',(object)['membershipId'=>'m-a-sil-'.$p,'confirm'=>true],$now);
foreach (['staff_profile','staff_points','staff_points_branch'] as $t) ok((int)$db->query("SELECT COUNT(*) FROM $t WHERE account_id='a-sil'")->fetchColumn()===0,"silinen personel $t içinde kaldı");
ok($photo==='' || !is_file(rtrim((string)getenv('VETNET_STORAGE'),'/').'/staff-photos/'.$photo.'.jpg'),'silinen personelin fotoğraf dosyası kaldı');
ok(!in_array('a-sil',$s->rules($p)['aliases'],true),'silinen personelin ad eşleştirmesi kaldı');
$ov=$s->overview($boss,$now);
ok(!in_array('Silinecek Kişi',array_column($ov['members'],'memberName'),true) && !array_filter($ov['board']['live'],fn($r)=>$r['account']==='a-sil'),'silinen personel sayfada görünüyor');
ok(!array_filter($ov['board']['year']['rows'],fn($r)=>$r['account']==='a-sil') && !array_filter($ov['board']['last']['rows'],fn($r)=>$r['account']==='a-sil'),'silinen personel yıl/ay tablosunda');
// Daha önce silinmiş (eski sürümden kalan) personelin artığı da temizlenir
$db->prepare("INSERT INTO staff_points(partner_id,period,account_id,name,revenue,profit,sales,rank_profit,rank_sales,points,bonus) VALUES (?,?,?,?,0,0,1,0,1,100,0)")->execute([$p,'2026-10','a-hayalet','Hayalet']);
$s->overview($boss,$now);
ok((int)$db->query("SELECT COUNT(*) FROM staff_points WHERE account_id='a-hayalet'")->fetchColumn()===0,'eski silinmiş personel artığı temizlenmedi');
// Devre dışı personelin geçmişi silinmez (geri açılabilir), yalnız gizlenir
$db->prepare("INSERT INTO staff_points(partner_id,period,account_id,name,revenue,profit,sales,rank_profit,rank_sales,points,bonus) VALUES (?,?,?,?,0,0,1,0,1,100,0)")->execute([$p,'2026-11','a-eski','Eski Çalışan']);
$ov=$s->overview($boss,$now);
ok((int)$db->query("SELECT COUNT(*) FROM staff_points WHERE account_id='a-eski'")->fetchColumn()===1,'devre dışı personelin geçmişi silindi');
ok(!array_filter($ov['board']['year']['rows'],fn($r)=>$r['account']==='a-eski') && !array_filter($ov['board']['last']['rows'],fn($r)=>$r['account']==='a-eski'),'devre dışı personel yıl/ay tablosunda görünüyor');
// Prim raporu listesi: davetli personel gelir; devre dışı ve silinmiş personelin adı gizlenir (aynı adla yeni biri eklenirse gizlenmez)
$hn=StaffProfiles::hiddenNames($db,$p);
ok(in_array('Yeni Davetli',$hn['invited'],true),'davetli personel prim listesine gelmedi');
ok(in_array('eski çalışan',$hn['hidden'],true) && in_array('silinecek kişi',$hn['hidden'],true),'devre dışı/silinmiş ad gizlenmedi: '.json_encode($hn,JSON_UNESCAPED_UNICODE));
ok(!in_array('C. Demir',array_column($ov['board']['unmatched'],'name'),true) && !in_array('Eski Çalışan',array_column($ov['board']['unmatched'],'name'),true) && !in_array('Silinecek Kişi',array_column($ov['board']['unmatched'],'name'),true),'gizli personel eşleşmeyen adlarda görünüyor');
ok(!isset($ov['rules']['gone']),'silinmiş personel listesi ekrana gönderildi');
$s->saveRules($boss,(object)['rules'=>['profit'=>[100,60,30],'sales'=>[100,60,30],'pointValue'=>1]],$now);
ok(in_array('silinecek kişi',StaffProfiles::hiddenNames($db,$p)['hidden'],true),'kural kaydı silinmiş personel listesini sildi');
$mk('a-yeni2','staff','Silinecek Kişi','+905559000007');
ok(!in_array('silinecek kişi',StaffProfiles::hiddenNames($db,$p)['hidden'],true),'aynı adla eklenen yeni personel gizlendi');
echo "Ekip kadrosu: TAMAM\n";
