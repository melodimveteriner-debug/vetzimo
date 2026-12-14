<?php
declare(strict_types=1);
// İYS onayları: yetki (rol, paket anahtarı, müşteri izni, deneme hesabı), bağlantı ayarları (yalnız bayi yöneticisi, doğrulama,
// şifre şifreli ve ekrana dönmez), bağlantı testi, imzalı onay formlarından otomatik ONAY/RET kuyruğu (yalnız ticari ileti tercihi,
// başka bayinin formu taranmaz), İYS'ye gönderim (erişim anahtarı yeniden kullanılır, 401'de yenilenir), kalıcı/geçici hata,
// yeniden gönder/iptal, İYS değişikliklerinin çekilmesi ve imleç, ret görünen numaraya ticari ileti engeli (yalnız entegrasyon açıkken),
// elle kayıt (doğrulama, mükerrer), şube kapsamı, 3 iş günü son tarihi, sorgu sınırı, eşzamanlı eşitleme (6 süreç: her kayıt İYS'ye
// tek kez) ve eşzamanlı elle kayıt (tek satır), tablolar, zamanlanmış görev, uygulama bağlantıları ve 13 dil.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,IysConsent,ClientPermit};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code,string $like=''): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code && ($like==='' || str_contains($e->getMessage(),$like)); } }
$dsn=getenv('VETNET_TEST_DSN');
$tz=new DateTimeZone('Europe/Istanbul');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',$tz))->getTimestamp(); // Pazartesi
$KEY=base64_encode(str_repeat('k',32));

// Sahte İYS sunucusu: istekleri dosyaya yazar (eşzamanlı süreçler ortak görür), gerçek ağa çıkılmaz.
function fakeIys(string $log): callable {
  return function(string $method,string $url,array $headers,?string $body) use ($log): array {
    $host=parse_url($url,PHP_URL_HOST); $path=(string)parse_url($url,PHP_URL_PATH); parse_str((string)parse_url($url,PHP_URL_QUERY),$q);
    $j=$body===null?null:json_decode($body,true);
    $auth=''; foreach($headers as $h) if (stripos($h,'Authorization:')===0) $auth=trim(substr($h,14));
    file_put_contents($log,json_encode(['m'=>$method,'host'=>$host,'path'=>$path,'q'=>$q,'auth'=>$auth,'body'=>$j])."\n",FILE_APPEND|LOCK_EX);
    if ($path==='/oauth2/token') return ($j['password']??'')==='dogru-sifre' ? [200,json_encode(['access_token'=>'tok-'.substr(md5((string)microtime(true)),0,6),'expires_in'=>3600])] : [401,json_encode(['errors'=>[['code'=>'H001','message'=>'Kullanıcı adı veya şifre hatalı']]])];
    if (!str_starts_with($auth,'Bearer tok-')) return [401,'{}'];
    if (getenv('VZ_EXPIRE_ONCE') && !file_exists($log.'.exp')) { touch($log.'.exp'); return [401,'{}']; }
    if (!preg_match('~^/sps/(\d+)/brands/(\d+)(/.*)$~',$path,$m)) return [404,'{}'];
    $rest=$m[3];
    if ($method==='POST' && $rest==='/consents') {
      $r=(string)($j['recipient']??'');
      if (str_ends_with($r,'99')) return [422,json_encode(['errors'=>[['code'=>'H174','message'=>'Onay tarihi izin verilen süreyi aşmış']]])];
      if (str_ends_with($r,'98') && !file_exists($log.'.98')) { touch($log.'.98'); return [503,'{}']; }
      return [200,json_encode(['transactionId'=>'tx-'.substr(md5($r.($j['status']??'')),0,8),'creationDate'=>'2026-12-14 11:00:00'])];
    }
    if ($method==='GET' && $rest==='/consents/changes') {
      if (($q['after']??'')==='a1') return [200,json_encode(['after'=>'a1','list'=>[]])];
      return [200,json_encode(['after'=>'a1','list'=>[
        ['recipient'=>'+905550000303','recipientType'=>'BIREYSEL','type'=>'MESAJ','status'=>'RET','consentDate'=>'2026-12-13 10:00:00','source'=>'HS_WEB'],
        ['recipient'=>'+905550000301','recipientType'=>'BIREYSEL','type'=>'MESAJ','status'=>'ONAY','consentDate'=>'2026-12-01 10:00:00','source'=>'HS_WEB'], // eski: yerel daha yeni kalır
        ['recipient'=>'çöp','type'=>'MESAJ','status'=>'RET','consentDate'=>'x'],
      ]])];
    }
    if ($method==='POST' && $rest==='/consents/status') {
      if (($j['recipient']??'')==='+905550000777') return [404,'{}'];
      return [200,json_encode(['recipient'=>$j['recipient'],'type'=>'MESAJ','status'=>'ONAY','consentDate'=>'2026-12-10 09:00:00','source'=>'HS_ISLAK_IMZA'])];
    }
    return [404,'{}'];
  };
}
$calls=function(string $log,string $path=''): array { if(!is_file($log)) return []; $o=[]; foreach(file($log,FILE_IGNORE_NEW_LINES) as $l){ $x=json_decode($l,true); if($path===''||str_ends_with($x['path'],$path)) $o[]=$x; } return $o; };

// ---- alt süreçler
if (in_array($argv[1]??'',['sync','add'],true)) {
  $db=Database::connect($dsn,'root',''); $db->query('SELECT 1');
  $iys=new IysConsent($db,$KEY,fakeIys((string)getenv('VZ_LOG')));
  $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $actor=json_decode((string)getenv('VZ_ACTOR'),true); $t=(int)$argv[2]; $out='';
  try {
    if ($argv[1]==='sync') { $r=$iys->syncPartner($actor['partner_id'],$t); $out='S'.($r['sent']??0).(!empty($r['busy'])?'B':''); }
    else { $iys->act($actor,'add',(object)['recipient'=>'05550000555','status'=>'ONAY','source'=>'HS_ISLAK_IMZA','consentDate'=>'2026-12-14 09:00'],$t); $out='K'; }
  } catch (RuntimeException $e) { $out='E'.$e->getCode(); }
  echo $out; exit(0);
}
function par(int $n,string $mode,array $actor,int $t,string $log): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.9);
  for ($i=0;$i<$n;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,$mode,(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,
    array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_GO'=>$go,'VZ_LOG'=>$log]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException("alt süreç hatası ($mode): ".$err); }
  return $res;
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('İYS Test','05551000611','iys@example.test','Iys-test-secret-42');
$login=new DealerLogin($db,str_repeat('b',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000611','Iys-test-secret-42','192.0.2.61',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$identity->actor($cookies,$now); $p=(string)$dealer['partner_id'];
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH6','Diğer Klinik','oth6@example.test',1,NOW(),NOW())")->execute();
$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif']];
$api->save($cookies,$dealer['membership_id'],$now,(object)['revision'=>$data['revision'],'state'=>$s]);
$A=fn(string $id,string $role,string $branch,string $modules='{"clients":"write"}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>$id,'account_id'=>'a-'.$id,'role'=>$role,'branch_id'=>$branch,'name'=>$id,'identifier'=>'','modules'=>$modules];
$staff=$A('m-st','staff','merkez'); $reader=$A('m-rd','staff','merkez','{"clients":"read"}'); $noclients=$A('m-nc','staff','merkez','{}');
$bm=$A('m-bm','branch','merkez'); $kuzey=$A('m-kz','staff','kuzey'); $other=$A('m-ot','dealer','','{}','p-other');
$log=tempnam(sys_get_temp_dir(),'iys'); unlink($log);
$iys=new IysConsent($db,$KEY,fakeIys($log));
$day=fn(int $d)=>(new DateTimeImmutable('@'.($now+$d*86400)))->setTimezone($tz)->format('Y-m-d');

// ---- 1) yetki ve abonelik
IysConsent::ensure($db);
$o=$iys->overview($dealer,[],$now);
ok($o['eligible']===false && $o['ready']===false && $o['canManage']===true,'aboneliksiz durum yanlış');
ok(fails(fn()=>$iys->overview($noclients,[],$now),403,'müşteri'),'müşteri izni olmayan sayfayı gördü');
ok(fails(fn()=>$iys->overview(['role'=>'customer','partner_id'=>$p],[],$now),403),'hasta sahibi sayfayı gördü');
ok(fails(fn()=>$iys->overview($dealer+['packageFeatures'=>['iys'=>false]],[],$now),403,'paket'),'paket anahtarı kapalıyken açıldı');
ok(fails(fn()=>$iys->overview($A('m-x','staff','merkez','{"clients":"write","iys":"none"}'),[],$now),403),'personel İYS izni kapalıyken açıldı');
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute([$p,'pro','Pro','trial',$day(-1),$day(10)]);
$set=(object)['enabled'=>true,'env'=>'test','iysCode'=>'123456','brandCode'=>'654321','username'=>'api-kullanici','password'=>'dogru-sifre'];
ok(fails(fn()=>$iys->act($dealer,'settings',$set,$now),403,'ücretli versiyona'),'deneme hesabında entegrasyon açıldı');
$db->exec("DELETE FROM clinic_subscription");
$db->prepare('INSERT IGNORE INTO clinic_package_settings(plan_id,settings) VALUES (?,?)')->execute(['iys-kapali',json_encode(['capabilities'=>['iys'=>false]])]);
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute([$p,'iys-kapali','Kapalı','paid',$day(-1),$day(10)]);
ok(fails(fn()=>$iys->act($dealer,'settings',$set,$now),403,'paketinizde kapalı'),'paket yeteneği kapalıyken açıldı');
$db->exec("DELETE FROM clinic_subscription");
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute([$p,'pro','Pro','paid',$day(-1),$day(300)]);

// ---- 2) ayarlar
ok(fails(fn()=>$iys->act($staff,'settings',$set,$now),403,'yalnız bayi yöneticisi'),'personel ayarları değiştirdi');
ok(fails(fn()=>$iys->act($bm,'settings',$set,$now),403),'şube yöneticisi ayarları değiştirdi');
ok(fails(fn()=>$iys->act($dealer,'settings',(object)(['iysCode'=>'12a']+(array)$set),$now),422),'harfli İYS kodu kabul edildi');
ok(fails(fn()=>$iys->act($dealer,'settings',(object)(['password'=>'']+(array)$set),$now),422,'şifresi gerekir'),'şifresiz açıldı');
ok(fails(fn()=>(new IysConsent($db,'',fakeIys($log)))->act($dealer,'settings',$set,$now),503,'şifreleme'),'şifreleme anahtarı yokken şifre saklandı');
$r=$iys->act($dealer,'settings',$set,$now);
ok($r['settings']['enabled'] && $r['settings']['hasSecret'] && !isset($r['settings']['password']),'ayar kaydı yanlış');
$raw=json_encode($db->query("SELECT * FROM iys_settings")->fetchAll(PDO::FETCH_ASSOC));
ok(!str_contains($raw,'dogru-sifre'),'şifre düz saklandı');
$o=$iys->overview($dealer,[],$now);
ok($o['eligible'] && $o['ready'] && !str_contains(json_encode($o),'dogru-sifre') && !str_contains(json_encode($o),'"secret"'),'şifre ekrana döndü');
ok($iys->overview($staff,[],$now)['canManage']===false,'personel yönetici görünümü aldı');
// boş şifreyle kaydetmek eski şifreyi korur
$iys->act($dealer,'settings',(object)(['password'=>'']+(array)$set),$now);
ok($iys->overview($dealer,[],$now)['settings']['hasSecret'],'boş şifre eski şifreyi sildi');

// ---- 3) bağlantı testi (yanlış/doğru şifre), erişim anahtarı şifreli
$iys->act($dealer,'settings',(object)(['password'=>'yanlis']+(array)$set),$now);
ok(fails(fn()=>$iys->act($dealer,'test',(object)[],$now),502,'kimlik doğrulaması'),'yanlış şifre başarılı sayıldı');
$iys->act($dealer,'settings',$set,$now);
ok($iys->act($dealer,'test',(object)[],$now)['ok'],'bağlantı testi başarısız');
$tok=$calls($log,'/oauth2/token');
ok(end($tok)['host']==='api.sandbox.iys.org.tr' && end($tok)['body']['username']==='api-kullanici','test ortamı adresi/kullanıcı yanlış');
ok(!str_contains((string)$db->query("SELECT token FROM iys_settings")->fetchColumn(),'tok-'),'erişim anahtarı düz saklandı');

// ---- 4) imzalı onay formlarından kuyruk
$perm=function(string $id,string $client,string $phone,string $status,array $choices,int $at,string $method='sms',string $partner='',string $branch='merkez') use ($db,$p) {
  $db->prepare("INSERT INTO clinic_client_permit(id,partner_id,branch_id,client_id,client_name,phone,expires_at,status,method,doc,doc_hash,choices,created_at,decided_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
    ->execute([str_pad($id,32,'0'),$partner?:$p,$branch,$client,'Müşteri '.$client,$phone,$at+86400,$status,$method,'{}',hash('sha256','{}'),json_encode($choices),$at-60,$at]);
};
$perm('p1','c1','05550000301','signed',['sms'=>true,'marketing'=>true],$now-3600);                 // ONAY (web)
$perm('p2','c2','05550000302','signed',['sms'=>true,'marketing'=>false],$now-3500);                // hiç onay yok → atlanır
$perm('p3','c3','05550000303','declined',[],$now-3400);                                           // ret, önce onay yok → atlanır
$perm('p4','c4','05550000304','signed',['marketing'=>true],$now-3300,'clinic');                     // ONAY (fiziksel ortam)
$perm('p5','c5','05550000305','signed',['marketing'=>true],$now-3200,'sms','p-other');             // başka bayi
$perm('p6','c6','geçersiz','signed',['marketing'=>true],$now-3100);                                // numara yok
$perm('pp','c7','05550000307','pending',[],$now-3000);                                             // yanıtlanmamış
$q=$iys->scanPermits($p,$now);
ok($q===2,'imzalı formlardan kuyruk sayısı yanlış: '.$q);
$rows=$db->query("SELECT recipient,status,source,origin,client_name,consent_date FROM iys_outbox ORDER BY recipient")->fetchAll(PDO::FETCH_ASSOC);
ok(array_column($rows,'recipient')===['+905550000301','+905550000304'] && $rows[0]['source']==='HS_WEB' && $rows[1]['source']==='HS_FIZIKSEL_ORTAM','kuyruk satırları yanlış');
ok($rows[0]['consent_date']===IysConsent::stamp($now-3600) && $rows[0]['origin']==='permit' && $rows[0]['client_name']==='Müşteri c1','onay tarihi/kaynağı yanlış');
ok($iys->scanPermits($p,$now)===0,'aynı formlar ikinci kez kuyruğa alındı');
ok((int)$db->query("SELECT COUNT(*) FROM iys_outbox WHERE partner_id='p-other'")->fetchColumn()===0,'başka bayinin formu tarandı');

// ---- 5) gönderim, erişim anahtarı yeniden kullanımı
$before=count($calls($log,'/oauth2/token'));
$r=$iys->push($p,$now);
ok($r['sent']===2 && $r['failed']===0,'gönderim sonucu yanlış: '.json_encode($r));
ok(count($calls($log,'/oauth2/token'))===$before,'erişim anahtarı her istekte yenilendi');
$posts=$calls($log,'/consents');
ok(count($posts)===2 && $posts[0]['path']==='/sps/123456/brands/654321/consents' && $posts[0]['body']['type']==='MESAJ' && $posts[0]['body']['recipientType']==='BIREYSEL' && $posts[0]['body']['status']==='ONAY','İYS isteği yanlış');
ok((int)$db->query("SELECT COUNT(*) FROM iys_outbox WHERE state='sent' AND transaction_id LIKE 'tx-%' AND sent_at IS NOT NULL")->fetchColumn()===2,'gönderilen kayıt işaretlenmedi');
ok($db->query("SELECT status FROM iys_state WHERE recipient='+905550000301'")->fetchColumn()==='ONAY','yerel durum yazılmadı');
ok($iys->push($p,$now)['sent']===0,'gönderilen kayıt yeniden gönderildi');

// ---- 6) önce onay veren müşteri yeni formda onayı kaldırırsa RET
$perm('p8','c1','05550000301','signed',['sms'=>true,'marketing'=>false],$now-600);
ok($iys->scanPermits($p,$now)===1,'onay kaldırma RET olarak alınmadı');
ok($db->query("SELECT status FROM iys_outbox WHERE permit_id='".str_pad('p8',32,'0')."'")->fetchColumn()==='RET','RET satırı yok');
$iys->push($p,$now);
ok($db->query("SELECT status FROM iys_state WHERE recipient='+905550000301'")->fetchColumn()==='RET','yeni RET durumu yazılmadı');

// ---- 7) İYS'den çekme, imleç, eski tarihli değişiklik yerel yeniyi ezmez
$n=$iys->pull($p,$now,true);
ok($n===2,'çekilen değişiklik sayısı yanlış: '.$n);
ok($db->query("SELECT pull_after FROM iys_settings")->fetchColumn()==='a1','çekme imleci saklanmadı');
ok($db->query("SELECT status FROM iys_state WHERE recipient='+905550000303'")->fetchColumn()==='RET','İYS retti yazılmadı');
ok($db->query("SELECT status FROM iys_state WHERE recipient='+905550000301'")->fetchColumn()==='RET','eski tarihli İYS kaydı yeni yerel durumu ezdi');
ok($iys->pull($p,$now+60)===0,'çekme aralığı beklenmedi');
ok($iys->pull($p,$now+60,true)===0,'imleçle ikinci çekme yanlış');
ok(($calls($log,'/consents/changes')[1]['q']['after']??'')==='a1','imleç gönderilmedi');

// ---- 8) ret görünen numaraya ticari ileti engeli
$clients=[(object)['id'=>'x1','phone'=>'0555 000 03 03','marketingConsent'=>'Var'],(object)['id'=>'x2','phone'=>'05550000304','marketingConsent'=>'Var'],(object)['id'=>'x3','phone'=>'','marketingConsent'=>'Var']];
(new ClientPermit($db))->overlay($p,$clients);
ok($clients[0]->marketingConsent==='Yok' && $clients[1]->marketingConsent==='Var' && $clients[2]->marketingConsent==='Var','İYS retti ticari onayı kaldırmadı');
$c2=[(object)['id'=>'y1','phone'=>'05550000303','marketingConsent'=>'Var']];
(new ClientPermit($db))->overlay('p-other',$c2);
ok($c2[0]->marketingConsent==='Var','başka bayinin retti uygulandı');
$db->exec("UPDATE iys_settings SET enabled=0"); $c3=[(object)['id'=>'z1','phone'=>'05550000303','marketingConsent'=>'Var']];
(new ClientPermit($db))->overlay($p,$c3);
ok($c3[0]->marketingConsent==='Var','entegrasyon kapalıyken ret uygulandı');
$db->exec("UPDATE iys_settings SET enabled=1");
$c4=[(object)['id'=>'c1','phone'=>'05550000999','marketingConsent'=>'Yok']]; // onay hiçbir zaman buradan verilmez
$db->exec("INSERT INTO iys_state(partner_id,recipient,type,status,consent_date,updated_at) VALUES ('$p','+905550000999','MESAJ','ONAY','2026-12-01 10:00:00',$now)");
(new ClientPermit($db))->overlay($p,$c4);
ok($c4[0]->marketingConsent==='Yok','İYS onayı müşteri kartına onay verdi');

// ---- 9) elle kayıt, doğrulama, şube kapsamı
$add=fn(array $a,array $o=[])=>$iys->act($a,'add',(object)($o+['recipient'=>'0555 000 04 10','status'=>'ONAY','source'=>'HS_ISLAK_IMZA','consentDate'=>'2026-12-14 09:30','clientName'=>'Kâğıt <b>Form</b>','note'=>'Dosya 12']),$now);
ok(fails(fn()=>$add($staff,['recipient'=>'123']),422,'cep telefonu'),'geçersiz numara kabul edildi');
ok(fails(fn()=>$add($staff,['consentDate'=>'2026-12-15 09:00']),422,'ileri'),'ileri tarih kabul edildi');
ok(fails(fn()=>$add($staff,['consentDate'=>'2026-02-30 09:00']),422),'geçersiz tarih kabul edildi');
ok(fails(fn()=>$add($staff,['source'=>'HS_UYDURMA']),422),'geçersiz kaynak kabul edildi');
ok(fails(fn()=>$add($staff,['status'=>'BELKI']),422),'geçersiz durum kabul edildi');
ok(fails(fn()=>$add($reader),403,'yazma'),'okuma izinli personel kayıt ekledi');
$id=$add($staff)['id'];
ok(fails(fn()=>$add($staff),409,'zaten'),'aynı elle kayıt iki kez eklendi');
$row=$db->query("SELECT * FROM iys_outbox WHERE id='$id'")->fetch(PDO::FETCH_ASSOC);
ok($row['branch_id']==='merkez' && $row['origin']==='manual' && $row['recipient']==='+905550000410' && $row['consent_date']==='2026-12-14 09:30:00' && !str_contains($row['client_name'],'<'),'elle kayıt alanları yanlış');
ok(count($iys->overview($kuzey,[],$now)['rows'])===0,'başka şube personeli kaydı gördü');
ok(fails(fn()=>$iys->act($kuzey,'cancel',(object)['id'=>$id],$now),404),'başka şube kaydı iptal etti');
ok(fails(fn()=>$iys->act($other,'cancel',(object)['id'=>$id],$now),404),'başka bayi kaydı iptal etti');
$cnt=count($iys->overview($dealer,[],$now)['rows']); ok($cnt===4,'bayi yöneticisi tüm kayıtları görmedi: '.$cnt);
ok($iys->overview($dealer,['q'=>'0410'],$now)['total']===1,'numara araması yanlış');
ok(str_contains($iys->overview($staff,[],$now)['retList'][0]['recipient'],'•'),'personel ret listesinde tam numara gördü');

// ---- 10) kalıcı ve geçici hata, yeniden gönder, iptal
$add($staff,['recipient'=>'05550000499']); $add($staff,['recipient'=>'05550000498']); $add($staff,['recipient'=>'05550000497','consentDate'=>'2026-12-14 08:00']);
$iys->act($staff,'cancel',(object)['id'=>$db->query("SELECT id FROM iys_outbox WHERE recipient='+905550000497'")->fetchColumn()],$now);
$r=$iys->push($p,$now);
$st=fn(string $r)=>$db->query("SELECT state,error,attempts,next_at FROM iys_outbox WHERE recipient='$r'")->fetch(PDO::FETCH_ASSOC);
ok($st('+905550000499')['state']==='rejected' && str_contains($st('+905550000499')['error'],'süreyi aşmış'),'kalıcı hata işaretlenmedi');
ok($st('+905550000498')['state']==='failed' && (int)$st('+905550000498')['next_at']>$now && str_contains($st('+905550000498')['error'],'geçici'),'geçici hata yeniden denemeye alınmadı');
ok($st('+905550000497')['state']==='cancelled' && $st('+905550000410')['state']==='sent','iptal/elle kayıt gönderimi yanlış');
ok($iys->push($p,$now+10)['sent']===0,'yeniden deneme zamanı beklenmedi');
ok($iys->push($p,$now+3600)['sent']===1 && $st('+905550000498')['state']==='sent','geçici hata sonrası gönderilmedi');
ok(fails(fn()=>$iys->act($staff,'cancel',(object)['id'=>$db->query("SELECT id FROM iys_outbox WHERE recipient='+905550000410'")->fetchColumn()],$now),409),'gönderilmiş kayıt iptal edildi');
$rid=$db->query("SELECT id FROM iys_outbox WHERE recipient='+905550000499'")->fetchColumn();
ok(fails(fn()=>$iys->act($reader,'retry',(object)['id'=>$rid],$now),403),'okuma izinli personel yeniden gönderdi');
$iys->act($staff,'retry',(object)['id'=>$rid],$now);
ok($st('+905550000499')['state']==='pending' && (int)$st('+905550000499')['attempts']===0,'yeniden gönder sıfırlamadı');
ok(fails(fn()=>$iys->act($staff,'retry',(object)['id'=>'zz'],$now),404),'geçersiz kimlik kabul edildi');

// ---- 11) erişim anahtarı süresi dolarsa (401) bir kez yenilenir
putenv('VZ_EXPIRE_ONCE=1'); $tc=count($calls($log,'/oauth2/token'));
$add($staff,['recipient'=>'05550000420']); $r=$iys->push($p,$now+3700);
ok($st('+905550000420')['state']==='sent' && count($calls($log,'/oauth2/token'))===$tc+1,'401 sonrası anahtar yenilenmedi');
putenv('VZ_EXPIRE_ONCE');

// ---- 12) 3 iş günü son tarihi ve geciken sayısı
ok(IysConsent::deadline('2026-12-11 10:00:00')===(new DateTimeImmutable('2026-12-16 23:59:59',$tz))->getTimestamp(),'Cuma onayının son günü yanlış');
ok(IysConsent::deadline('2026-12-14 10:00:00')===(new DateTimeImmutable('2026-12-17 23:59:59',$tz))->getTimestamp(),'Pazartesi onayının son günü yanlış');
$db->exec("UPDATE iys_outbox SET state='pending' WHERE recipient='+905550000499'");
$add($staff,['recipient'=>'05550000430','consentDate'=>'2026-12-08 10:00']); // geç kalmış
$o=$iys->overview($dealer,[],$now);
ok($o['late']>=1 && count(array_filter($o['due'],fn($r)=>$r['late']))>=1,'geciken onay gösterilmedi');

// ---- 13) numara sorgusu ve sınır
$q=$iys->act($staff,'query',(object)['recipient'=>'05550000888'],$now);
ok($q['found'] && $q['status']==='ONAY' && $q['source']==='HS_ISLAK_IMZA','sorgu sonucu yanlış');
ok($iys->act($staff,'query',(object)['recipient'=>'05550000777'],$now)['found']===false,'kayıtsız numara bulundu');
ok(fails(fn()=>$iys->act($staff,'query',(object)['recipient'=>'abc'],$now),422),'geçersiz numara sorgulandı');
for ($i=0;$i<18;$i++) $iys->act($staff,'query',(object)['recipient'=>'05550000888'],$now);
ok(fails(fn()=>$iys->act($staff,'query',(object)['recipient'=>'05550000888'],$now),429),'sorgu sınırı çalışmadı');
ok($iys->act($staff,'query',(object)['recipient'=>'05550000888'],$now+700)['found'],'sorgu sınırı yeni pencerede açılmadı');

// ---- 14) eşzamanlı eşitleme: 30 kayıt, 6 süreç → her kayıt İYS'ye tek kez
for ($i=0;$i<30;$i++) $add($staff,['recipient'=>sprintf('0555%07d',8100000+$i)]);
$db->exec("UPDATE iys_outbox SET next_at=0 WHERE state IN ('pending','failed')");
$plog=$log.'-par'; @unlink($plog);
$res=par(6,'sync',$dealer,$now+4000,$plog);
$sentPar=array_sum(array_map(fn($x)=>(int)substr($x,1),$res));
$pp=array_filter($calls($plog,'/consents'),fn($x)=>$x['m']==='POST');
$recips=array_map(fn($x)=>$x['body']['recipient'],$pp);
ok(count($recips)===count(array_unique($recips)),'eşzamanlı eşitlemede aynı kayıt iki kez gönderildi: '.implode(',',$res));
ok((int)$db->query("SELECT COUNT(*) FROM iys_outbox WHERE recipient LIKE '+9055581%' AND state='sent'")->fetchColumn()===30,'eşzamanlı eşitlemede kayıt eksik kaldı: '.implode(',',$res));
ok((int)$db->query("SELECT COUNT(*) FROM iys_outbox WHERE state='sending' OR claim<>''")->fetchColumn()===0,'sahiplenilmiş kayıt asılı kaldı');
// eşzamanlı elle kayıt: aynı kayıt 6 süreçte → tek satır
$res=par(6,'add',$staff,$now,$plog);
ok(count(array_filter($res,fn($x)=>$x==='K'))===1 && count(array_filter($res,fn($x)=>$x==='E409'))===5,'eşzamanlı elle kayıt yanlış: '.implode(',',$res));
ok((int)$db->query("SELECT COUNT(*) FROM iys_outbox WHERE recipient='+905550000555'")->fetchColumn()===1,'eşzamanlı elle kayıt çoğaldı');

// ---- 15) zamanlanmış görev turu ve şimdi eşitle
ok(fails(fn()=>$iys->act($staff,'sync',(object)[],$now),403),'personel şimdi eşitle yaptı');
$r=$iys->act($dealer,'sync',(object)[],$now+5000);
ok($r['ok'] && isset($r['sent'],$r['pulled']),'şimdi eşitle sonucu yanlış');
$t=$iys->pump($now+6000);
ok($t['partners']===1,'zamanlanmış tur bayiyi işlemedi: '.json_encode($t));
$db->exec("UPDATE clinic_subscription SET kind='trial'");
ok($iys->pump($now+7000)['partners']===0,'deneme hesabı zamanlanmış turda işlendi');
$db->exec("UPDATE clinic_subscription SET kind='paid'");

// ---- 16) tablolar, görev, bağlantılar, 13 dil
foreach (['iys_settings','iys_outbox','iys_state'] as $tb) {
  $c=$db->query("SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$tb'")->fetchColumn();
  ok($c==='utf8mb4_unicode_ci',"$tb harmanlaması yanlış: $c");
  ok((int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$tb' AND COLUMN_NAME='partner_id'")->fetchColumn()===1,"$tb bayi silmede temizlenmez");
}
$root=dirname(__DIR__);
ok(isset(VetNet\Cpanel\ClinicAccess::FEATURES['iys']),'paket özelliği yok');
ok(str_contains((string)file_get_contents($root.'/src/CronGuard.php'),"'iys-sync' => 600") && is_file($root.'/bin/iys-sync.php'),'zamanlanmış görev bağlı değil');
$idx=(string)file_get_contents($root.'/public/index.php');
ok(substr_count($idx,"'~^/api/iys(?:/(")===1 && (bool)preg_match("~'IysConsent'[,\\]]~",$idx),'index.php rotası/yüklemesi eksik');
$app=(string)file_get_contents($root.'/public/app.js');
foreach (['if(e==="iys-onaylari")','"iys-onaylari":"clients"','id="iysMount"','import("./iys-consent.js?v=1")','["iys-onaylari","check","İYS Onayları"]','{href:"iys-onaylari"'] as $needle) ok(substr_count($app,$needle)===1,'app.js bağlantısı eksik/mükerrer: '.$needle);
$js=(string)file_get_contents($root.'/public/iys-consent.js');
ok(!str_contains($js,'innerHTML') && str_contains($js,'/iys-consent.css?v=1') && is_file($root.'/public/iys-consent.css'),'arayüz güvenliği/stil');
preg_match_all('/\bt\(\s*"((?:[^"\\\\]|\\\\.)*)"/u',$js,$mm);
$consts='';
foreach (['STATE','SOURCE','ORIGIN','TABS'] as $cn) { $a=strpos($js,"const $cn ="); $b=strpos($js,";\n",$a); $consts.=substr($js,$a,$b-$a)."\n"; }
preg_match_all('/"([^"]*[A-Za-zÇĞİÖŞÜçğıöşü][^"]*)"/u',$consts,$cm);
$extra=array_values(array_filter($cm[1],fn($k)=>!preg_match('/\A(?:[a-z]+|HS_[A-Z_]+)\z/',$k)));
$keys=array_values(array_unique(array_merge(array_map('stripcslashes',$mm[1]),$extra,['İYS Onayları','İYS sayfası yüklenemedi.',"Ticari ileti onaylarını İYS'ye otomatik bildir · retleri takip et · 3 iş günü süresi"])));
ok(count($keys)>90,'çeviri anahtarı toplanamadı: '.count($keys));
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lg) {
  $d=json_decode(file_get_contents($root."/public/ui-copy/$lg.json"),true);
  $miss=array_values(array_filter($keys,fn($k)=>!isset($d[$k])));
  ok(!$miss,"$lg çevirisi eksik (".count($miss)."): ".implode(' | ',array_slice($miss,0,5)));
}
foreach (glob($log.'*') as $f) @unlink($f);
echo "iys-consent: TAMAM\n";
