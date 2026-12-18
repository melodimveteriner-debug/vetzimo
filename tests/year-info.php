<?php
declare(strict_types=1);
// Yıl Özeti (CU1/CU2): "Yenilikler hakkında bilgi" talebi — eşzamanlı tıklamada tek kayıt + tek merkez bildirimi, farklı kullanıcıya ayrı kayıt,
// bayi adı / kullanıcı / bayi telefonu / IP / tarih, merkez listesi (süzgeç, arama), durum (Arandı/Kapandı), silme, rol reddi;
// ciro yetkisi olmayan kullanıcıya tutarsız özet; büyükbaş yıl özeti sayımları, şube ayrımı, bayi ayrımı ve tarih denetimi.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,Livestock,YearInfoRequest,BusinessReport};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN');

// ---- alt süreç: aynı anda "bilgi al" tıklaması
if (($argv[1]??'')==='ask') {
  $db=Database::connect($dsn,'root',''); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $a=json_decode((string)getenv('VZ_ACTOR'),true); $out='';
  for ($k=0;$k<25;$k++) { try { $r=(new YearInfoRequest($db))->request($a,2026,'pet','198.51.100.'.$argv[2],(int)getenv('VZ_NOW')); $out=$r['already']?'R':'N'; break; }
    catch (PDOException $e) { $out='P'; usleep(random_int(20000,80000)); } }
  echo $out; exit(0);
}
function par(int $n,array $actor,int $now): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  for ($i=0;$i<$n;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'ask',(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_GO'=>$go,'VZ_NOW'=>(string)$now]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException('alt süreç hatası: '.$err); }
  return $res;
}
$cnt=fn(array $r,string $v)=>count(array_filter($r,fn($x)=>$x===$v));

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Yıl Test','05551000292','yil@example.test','Yil-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('y',32)); $work=new DealerWorkspace($db);
$l=$login->signIn('05551000292','Yil-test-secret-42','192.0.2.192',$now);
$actor=$work->actor([SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']],$now); $p=$actor['partner_id'];
$db->prepare('UPDATE partner_account SET phone=? WHERE id=?')->execute(['05559990292',$p]);
// merkez sahibi + bayi departmanı + destek departmanı (destek bildirim almamalı)
foreach ([['m-own','own@example.test',1,''],['m-dealer','bayi@example.test',0,'dealer'],['m-support','destek@example.test',0,'support']] as [$id,$mail,$own,$dep]) {
  $db->prepare("INSERT INTO identity_account(id,kind,identifier) VALUES (?,'center',?)")->execute([$id,$mail]);
  $db->prepare("INSERT INTO identity_center(account_id,workspace_id,is_owner,department) VALUES (?,'merkez',?,?)")->execute([$id,$own,$dep]);
}
$yi=new YearInfoRequest($db);
$notes=fn(string $acc)=>(int)$db->query("SELECT COUNT(*) FROM app_notification WHERE account_id=".$db->quote($acc)." AND href='/yonetim?tab=bilgi-talepleri'")->fetchColumn();

// 1) Rol ve yıl denetimi
fails(fn()=>$yi->request(['role'=>'farmer']+$actor,2026,'pet','1.1.1.1',$now),'Çiftçi talep açtı',403);
fails(fn()=>$yi->request(['role'=>'customer']+$actor,2026,'pet','1.1.1.1',$now),'Hasta sahibi talep açtı',403);
fails(fn()=>$yi->request($actor,1999,'pet','1.1.1.1',$now),'Geçersiz yıl kabul edildi',422);
$yi->ensure();

// 2) Aynı kullanıcı 12 süreçte aynı anda tıklar → tek kayıt, tek bildirim
$r=par(12,$actor,$now);
ok($cnt($r,'N')===1 && $cnt($r,'R')===11,'Eşzamanlı tıklamada tekil kayıt yok: '.implode(',',$r));
ok((int)$db->query('SELECT COUNT(*) FROM year_info_request')->fetchColumn()===1,'Birden çok talep satırı');
ok($notes('m-own')===1 && $notes('m-dealer')===1 && $notes('m-support')===0,'Merkez bildirimi yanlış kişilere / birden çok kez gitti');
$row=$yi->list('new','',1)['items'][0];
ok($row['dealer_phone']==='05559990292' && $row['dealer_name']!=='' && str_starts_with($row['ip'],'198.51.100.') && (int)$row['created_at']===$now && $row['role']==='dealer','Talep satırında bayi bilgileri eksik: '.json_encode($row));
$body=(string)$db->query("SELECT body FROM app_notification WHERE account_id='m-own'")->fetchColumn();
ok(str_contains($body,'05559990292') && str_contains($body,$row['dealer_name']),'Bildirim metninde bayi adı / telefon yok');

// 3) Ertesi gün aynı kullanıcı yeniden isteyebilir; farklı kullanıcı aynı gün ayrı kayıt; büyükbaş bölümü
ok(!$yi->request($actor,2026,'lv','1.1.1.1',$now+86400)['already'],'Ertesi gün talep açılamadı');
$staff=['role'=>'staff','account_id'=>'acc-staff-1','name'=>'Personel Ayşe','identifier'=>'ayse@example.test']+$actor;
$s=$yi->request($staff,2026,'lv','203.0.113.5',$now);
ok(!$s['already'],'Farklı kullanıcının talebi reddedildi');
// 4) Bayi ayrımı: ikinci bayi kendi adı ve telefonuyla kaydedilir
$p2=substr(md5('ikinci-bayi'),0,32);
$copy=$db->query('SELECT * FROM partner_account WHERE id='.$db->quote($p))->fetch(PDO::FETCH_ASSOC);
$copy=['id'=>$p2,'name'=>'İkinci Bayi (sentetik)','code'=>$copy['code'].'B','phone'=>'05559990293']+$copy;
foreach (['email','slug','username'] as $k) if (isset($copy[$k]) && is_string($copy[$k]) && $copy[$k]!=='') $copy[$k]='b-'.$copy[$k];
$db->prepare('INSERT INTO partner_account('.implode(',',array_keys($copy)).') VALUES ('.implode(',',array_fill(0,count($copy),'?')).')')->execute(array_values($copy));
$b=$yi->request(['partner_id'=>$p2]+$actor,2026,'pet','203.0.113.9',$now);
ok(!$b['already'],'Aynı hesap kimliği diğer bayide engellendi (bayi çakışması)');
$L=$yi->list('','',1);
ok($L['total']===4 && ($L['counts']['new']??0)===4,'Liste sayısı yanlış: '.json_encode($L['counts']));
$byId=array_column($L['items'],null,'id');
ok($byId[$b['id']]['dealer_name']==='İkinci Bayi (sentetik)' && $byId[$b['id']]['dealer_phone']==='05559990293','İkinci bayi bilgileri karıştı');
ok($byId[$s['id']]['user_name']==='Personel Ayşe' && $byId[$s['id']]['segment']==='lv','Kullanıcı adı / bölüm kaydedilmedi');
ok($yi->list('','İkinci',1)['total']===1 && $yi->list('','0555999029',1)['total']===4 && $yi->list('','%',1)['total']===0,'Arama yanlış');

// 5) Durum: Arandı (zaman + kişi), Kapandı, süzgeç, bilinmeyen durum/kimlik
$yi->setStatus($s['id'],'called','Pazartesi demo','Merkez Yönetici',$now+60);
$c=array_column($yi->list('called','',1)['items'],null,'id')[$s['id']] ?? null;
ok($c && (int)$c['called_at']===$now+60 && $c['called_by']==='Merkez Yönetici' && $c['note']==='Pazartesi demo','Arandı işareti kaydedilmedi');
$yi->setStatus($s['id'],'closed','Bilgi verildi','Başka',$now+120);
$c=array_column($yi->list('closed','',1)['items'],null,'id')[$s['id']];
ok((int)$c['called_at']===$now+60 && $c['called_by']==='Merkez Yönetici','Kapatınca arama bilgisi ezildi');
fails(fn()=>$yi->setStatus($s['id'],'bogus','','x',$now),'Geçersiz durum kabul edildi',422);
fails(fn()=>$yi->setStatus(999999,'called','','x',$now),'Olmayan talep güncellendi',404);
ok($yi->openCount()===3,'Açık talep sayısı yanlış');
$yi->delete($b['id']);
ok($yi->list('','',1)['total']===3 && $yi->openCount()===2,'Silme çalışmadı');

// 6) Ciro yetkisi olmayan kullanıcıya yıl özeti tutarsız döner
$noRep=$actor; $noRep['role']='staff'; $noRep['branch_id']='merkez'; $noRep['modules']=json_encode(['reports'=>'none','sales'=>'none']);
$br=new BusinessReport($db);
if (!BusinessReport::allowed($noRep)) {
  $ys=$br->yearSummary($noRep,date('Y').'-01-01',date('Y-m-d'),null);
  $keys=[]; array_walk_recursive($ys,function($v,$k) use (&$keys){ $keys[]=(string)$k; });
  $flat=json_encode($ys);
  ok($ys['limited']===true && !preg_match('/"(revenue|profit|amount|cost|debt|paid|collected|avgTicket|cash|expense|margin)"/',$flat),'Kısıtlı özette tutar alanı var: '.$flat);
} else throw new RuntimeException('Yetkisiz personel ciro yetkisi aldı');
fails(fn()=>$br->yearSummary(['role'=>'farmer']+$actor,'2026-01-01','2026-12-31',null),'Çiftçi yıl özeti aldı',403);

// 7) Büyükbaş yıl özeti
$lv=new Livestock($db); $o=fn(array $x)=>json_decode(json_encode($x));
$P=fn(array $bb,array $a=null)=>$lv->post($a??$actor,$o($bb+['opKey'=>bin2hex(random_bytes(10))]));
$Y=fn(string $from,string $to,array $a=null,array $q=[])=>$lv->get($a??$actor,['view'=>'ext.year.summary','from'=>$from,'to'=>$to]+$q);
$tz=new DateTimeZone(Livestock::TZ); $today=(new DateTimeImmutable('today',$tz)); $yr=$today->format('Y'); $from=$yr.'-01-01'; $to=$today->format('Y-m-d');
$at=fn(string $m)=>$today->modify($m)->format('Y-m-d').' 09:00';
$e0=$Y($from,$to);
ok($e0['segment']==='lv' && $e0['farms']===0 && $e0['animals']['active']===0 && count($e0['timeline'])===(int)$today->format('n'),'Boş özet yanlış');
$fA=$P(['op'=>'farm.save','branch'=>'merkez','name'=>'Yıl Süt (sentetik)','kind'=>'sut'])['id'];
$fB=$P(['op'=>'farm.save','branch'=>'sube-2','name'=>'Yıl Besi (sentetik)','kind'=>'besi'])['id'];
$cows=[]; for ($i=0;$i<4;$i++) $cows[]=$P(['op'=>'animal.save','farm'=>$fA,'species'=>'sigir','sex'=>'D','tag'=>'TR92000000'.(10+$i),'birth'=>'2021-01-01'])['id'];
$P(['op'=>'animal.save','farm'=>$fB,'species'=>'sigir','sex'=>'E','tag'=>'TR9200000099','birth'=>'2023-01-01']);
$P(['op'=>'animal.save','farm'=>$fB,'species'=>'koyun','sex'=>'D','tag'=>'TR9200000098','birth'=>'2023-01-01']);
$P(['op'=>'event.add','animal'=>$cows[0],'kind'=>'insemination','bull'=>'Sentetik Boğa','at'=>$at('-0 days')]);
$P(['op'=>'event.add','animal'=>$cows[1],'kind'=>'insemination','bull'=>'Sentetik Boğa','at'=>$at('-0 days')]);
$P(['op'=>'event.add','animal'=>$cows[3],'kind'=>'pregcheck','result'=>'gebe','days'=>60,'at'=>$today->format('Y-m-d').' 08:00']);
$case=$P(['op'=>'case.open','animal'=>$cows[2],'complaint'=>'İştahsızlık','sys'=>'metabolik','opened'=>$at('-0 days')])['id'];
$P(['op'=>'case.close','id'=>$case,'outcome'=>'iyilesti','at'=>$today->format('Y-m-d').' 10:00']);
$P(['op'=>'case.open','animal'=>$cows[3],'complaint'=>'Topallık','sys'=>'ayak','opened'=>$at('-0 days')]);
$P(['op'=>'tank.save','farm'=>$fA,'day'=>$today->format('Y-m-d'),'session'=>'gun','liters'=>1200,'source'=>'mandira']);
$P(['op'=>'visit.save','farm'=>$fA,'day'=>$today->format('Y-m-d'),'time'=>'09:30','purpose'=>'Kontrol','status'=>'planli']);
$P(['op'=>'visit.save','farm'=>$fB,'day'=>$today->format('Y-m-d'),'time'=>'11:30','purpose'=>'Aşı','status'=>'planli']);
$P(['op'=>'visit.save','farm'=>$fB,'day'=>$today->format('Y-m-d'),'time'=>'15:30','purpose'=>'İptal edilen','status'=>'iptal']);
$s1=$Y($from,$to);
$sp=array_column($s1['animals']['species'],null,'key');
ok($s1['farms']===2 && $s1['animals']['active']===6 && $s1['animals']['new']===6 && $sp['sigir']['active']===5 && $sp['koyun']['active']===1,'Hayvan sayımları yanlış: '.json_encode($s1['animals']));
ok($s1['repro']['inseminations']===2 && $s1['repro']['pregnant']===1 && $s1['health']['cases']===2 && $s1['health']['healed']===1 && $s1['visits']===2 && (int)$s1['milkLiters']===1200,'Olay sayımları yanlış: '.json_encode([$s1['repro'],$s1['health'],$s1['visits'],$s1['milkLiters']]));
ok(array_sum(array_column($s1['timeline'],'count'))>=4 && ($s1['topFarms'][0]['count']??0)===1,'Aylık ritim / işletme sıralaması yanlış');
ok(!preg_match('/"(revenue|amount|price|cost)"/',json_encode($s1)),'Büyükbaş özetinde tutar var');
// şube ayrımı
$m=$Y($from,$to,null,['branch'=>'merkez']); $s2=$Y($from,$to,null,['branch'=>'sube-2']);
ok($m['farms']===1 && $m['animals']['active']===4 && $m['visits']===1 && (int)$m['milkLiters']===1200,'Şube süzgeci (merkez) yanlış: '.json_encode([$m['farms'],$m['animals']['active'],$m['visits']]));
ok($s2['farms']===1 && $s2['animals']['active']===2 && $s2['repro']['inseminations']===0 && (int)$s2['milkLiters']===0,'Şube süzgeci (şube-2) yanlış');
$br2=$actor; $br2['role']='branch'; $br2['branch_id']='sube-2';
ok($Y($from,$to,$br2)['farms']===1,'Şube yöneticisi diğer şubeyi gördü');
// bayi ayrımı
$other=['partner_id'=>$p2]+$actor;
ok($Y($from,$to,$other)['farms']===0 && $Y($from,$to,$other)['animals']['active']===0,'Başka bayinin verisi göründü');
// tarih denetimi + çiftçi reddi + yazma işlemi yok
fails(fn()=>$Y('2026-02-01','2026-01-01'),'Ters aralık kabul edildi',422);
fails(fn()=>$Y('2024-01-01','2026-01-01'),'İki yıllık aralık kabul edildi',422);
fails(fn()=>$Y('dün','2026-01-01'),'Bozuk tarih kabul edildi',422);
fails(fn()=>$lv->get(['role'=>'farmer']+$actor,['view'=>'ext.year.summary','from'=>$from,'to'=>$to]),'Çiftçi büyükbaş yıl özeti aldı');
fails(fn()=>$P(['op'=>'ext.year.summary']),'Yıl özeti yazma işlemi kabul etti',404);
echo "year-info: TAMAM\n";
