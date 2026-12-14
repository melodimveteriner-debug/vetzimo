<?php
declare(strict_types=1);
// Aşı paketleri: yetki (personel/şube/bayi, paket anahtarı, salt okur), bayi ve şube ayrımı, şablon doğrulaması, satış
// (şablon kopyası, indirim sınırı, çift satış uyarısı, aynı istek tek paket), paralel doz düşümü (fazla doz düşülmez),
// aşı takviminden otomatik düşüm (aynı kayıt bir kez, paralel), geri alma (paralel tek), süre dolumu/uzatma,
// iptal/iade hesabı, istatistikler (ertelenmiş gelir), tablo karşılaştırması (collation) ve index.php/app.js bağlantıları.
use VetNet\Cpanel\{Database,Installer,VaccinePacks};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code,string $like=''): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code && ($like==='' || str_contains($e->getMessage(),$like)); } }
$dsn=getenv('VETNET_TEST_DSN');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',new DateTimeZone('Europe/Istanbul')))->getTimestamp();
$rid=fn()=>bin2hex(random_bytes(16));

// ---- alt süreçler (paralel denemeler, ortak başlama anı)
if (in_array($argv[1]??'',['use','auto','sell','sellnew','undo'],true)) {
  $db=Database::connect($dsn,'root',''); $vp=new VaccinePacks($db); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $actor=json_decode((string)getenv('VZ_ACTOR'),true); $t=(int)$argv[2]; $a=json_decode((string)getenv('VZ_ARG'),true); $out='';
  try {
    if ($argv[1]==='use') $out=(string)$vp->act($actor,'use',(object)['id'=>$a['id'],'idx'=>0,'req'=>bin2hex(random_bytes(16))],$t)['used']['itemLeft'];
    if ($argv[1]==='auto') { $u=$vp->act($actor,'auto',(object)$a,$t)['used']; $out=$u ? 'U'.$u['itemLeft'] : 'N'; }
    if ($argv[1]==='sell') $out=$vp->act($actor,'sell',(object)$a,$t)['id'];
    if ($argv[1]==='sellnew') $out=$vp->act($actor,'sell',(object)($a+['req'=>bin2hex(random_bytes(16))]),$t)['id'];
    if ($argv[1]==='undo') { $vp->act($actor,'undo',(object)$a,$t); $out='ok'; }
  } catch (RuntimeException $e) { $out='E'.$e->getCode(); }
  echo $out; exit(0);
}
function par(string $mode,int $n,array $actor,array $arg,int $t): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  for ($i=0;$i<$n;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,$mode,(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge(getenv(),['VZ_ACTOR'=>json_encode($actor),'VZ_ARG'=>json_encode($arg),'VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException("alt süreç hatası ($mode): ".$err); }
  return $res;
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Paket Test','05551000299','paket@example.test','Paket-test-secret-4242');
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH8','Diğer Klinik','oth8@example.test',1,NOW(),NOW())")->execute();
$branches=json_encode([['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif'],['id'=>'eski','name'=>'Eski','status'=>'Pasif']],JSON_UNESCAPED_UNICODE);
$db->prepare("UPDATE clinic_workspace SET payload=JSON_SET(payload,'$.branches',JSON_EXTRACT(?,'$')) WHERE user_id=?")->execute([$branches,'partner:'.$p]);
$db->prepare("INSERT INTO clinic_workspace(user_id,revision,payload) VALUES ('partner:p-other',1,?)")->execute([json_encode(['branches'=>[['id'=>'merkez','name'=>'Diğer Merkez','status'=>'Aktif']]])]);

$A=fn(string $role,string $branch='',string $modules='{}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>'m-'.$role.$branch,'account_id'=>'a-'.$role,'role'=>$role,'branch_id'=>$branch,'name'=>ucfirst($role).' '.$branch,'modules'=>$modules];
$boss=$A('dealer'); $staff=$A('staff','merkez'); $kuzey=$A('staff','kuzey'); $mgr=$A('branch','merkez'); $other=$A('dealer','','{}','p-other');
$owner=['partner_id'=>$p,'role'=>'owner','membership_id'=>'m-own','branch_id'=>'','name'=>'Sahip'];
$vp=new VaccinePacks($db);
$act=fn(array $a,string $x,array $b,int $t=0)=>$vp->act($a,$x,(object)($b+['branch'=>'merkez']),$t?:$now);

// 1) Yetki
ok(fails(fn()=>$vp->overview($owner,['branch'=>'merkez'],$now),403),'hasta sahibi paketleri gördü');
ok(fails(fn()=>$vp->overview($staff+['packageFeatures'=>['vaccinePacks'=>false]],[],$now),403),'paketinde kapalı bayi gördü');
ok(fails(fn()=>$vp->overview($A('staff','merkez','{"vaccinePacks":"none"}'),[],$now),403),'yetkisi kapalı personel gördü');
ok(fails(fn()=>$act($A('staff','merkez','{"vaccinePacks":"read"}'),'sell',['req'=>$rid()]),403),'salt okur personel satış yaptı');
ok(fails(fn()=>$vp->overview($kuzey,['branch'=>'merkez'],$now),403),'kuzey personeli merkezi gördü');
ok($vp->overview($kuzey,[],$now)['branch']==='kuzey','personel kendi şubesine düşmedi');
ok($vp->overview($boss,[],$now)['branch']==='' && count($vp->overview($boss,[],$now)['branches'])===2,'bayi yöneticisi tüm şubeler görünümü/şube listesi yok');
ok(fails(fn()=>$vp->overview($boss,['branch'=>'eski'],$now),404),'pasif şube açıldı');
ok(fails(fn()=>$vp->overview($boss,['branch'=>"merkez' OR 1=1"],$now),422),'şube kimliği doğrulanmadı');
ok(!$vp->overview($staff,[],$now)['canManage'] && $vp->overview($mgr,[],$now)['canManage'],'yönetici bayrağı yanlış');
ok(fails(fn()=>$act($staff,'plan',['name'=>'X','items'=>[['name'=>'Karma','doses'=>1]],'price'=>'100']),403),'personel şablon oluşturdu');
ok(fails(fn()=>$act($staff,'sil',[]),404),'bilinmeyen işlem kabul edildi');

// 2) Şablon doğrulaması
$plan=fn(array $b)=>$act($boss,'plan',$b+['name'=>'Yavru köpek karma paketi','species'=>'Köpek','price'=>'2.400,50','validDays'=>365,'branch'=>'',
  'items'=>[['vaccine'=>'vc-karma','name'=>'Karma (DHPPi+L)','doses'=>3],['vaccine'=>'vc-kuduz','name'=>'Kuduz','doses'=>1],['vaccine'=>'','name'=>'İç parazit','doses'=>2]]]);
ok(fails(fn()=>$plan(['items'=>[]]),422,'en az bir'),'boş paket kabul edildi');
ok(fails(fn()=>$plan(['items'=>[['name'=>'Kuduz','doses'=>1],['name'=>'KUDUZ ','doses'=>2]]]),422,'iki kez'),'aynı aşı iki satır kabul edildi');
ok(fails(fn()=>$plan(['items'=>[['name'=>'Kuduz','doses'=>0]]]),422),'0 doz kabul edildi');
ok(fails(fn()=>$plan(['items'=>[['name'=>'Kuduz','doses'=>99]]]),422),'99 doz kabul edildi');
ok(fails(fn()=>$plan(['price'=>'-5']),422),'negatif fiyat kabul edildi');
ok(fails(fn()=>$plan(['price'=>'abc']),422),'geçersiz fiyat kabul edildi');
ok(fails(fn()=>$plan(['validDays'=>2]),422),'2 günlük geçerlilik kabul edildi');
ok(fails(fn()=>$plan(['name'=>' ']),422),'adsız paket kabul edildi');
$planId=$plan([])['id'];
$pl=$vp->overview($staff,[],$now)['plans'][0];
ok($pl['price']===240050 && $pl['doses']===6 && $pl['items'][2]['name']==='İç parazit','şablon yanlış kaydedildi: '.json_encode($pl,JSON_UNESCAPED_UNICODE));
$kuzeyPlan=$act($mgr,'plan',['name'=>'Kedi paketi','species'=>'Kedi','price'=>'900','validDays'=>180,'items'=>[['name'=>'Kedi karma','doses'=>2]],'branch'=>'kuzey'])['id'];
ok($db->query("SELECT branch_id FROM vpack_plan WHERE id='$kuzeyPlan'")->fetchColumn()==='merkez','şube yöneticisi başka şubeye şablon yazdı');
ok(count($vp->overview($kuzey,[],$now)['plans'])===1,'kuzey personeli merkez şablonunu gördü');
ok(fails(fn()=>$act($A('branch','kuzey'),'plan-toggle',['id'=>$kuzeyPlan,'active'=>false]),404),'başka şube yöneticisi şablonu kapattı');
ok(fails(fn()=>$vp->act($other,'plan-toggle',(object)['id'=>$planId,'active'=>false],$now),404),'diğer bayi şablonu kapattı');
ok($vp->overview($other,[],$now)['plans']===[],'diğer bayi şablonları gördü');

// 3) Satış
$sale=fn(array $b=[])=>$act($staff,'sell',$b+['req'=>$rid(),'plan'=>$planId,'patient'=>'pat-1','patientName'=>'Karabaş','owner'=>'cl-1','ownerName'=>'Ali Veli','paid'=>'1000','method'=>'Kart']);
ok(fails(fn()=>$sale(['price'=>'1500']),403,'%20'),'personel %20 üstü indirim yaptı');
ok(fails(fn()=>$sale(['paid'=>'5000']),422),'fiyattan fazla tahsilat kabul edildi');
ok(fails(fn()=>$sale(['patient'=>'']),422),'hastasız satış yapıldı');
ok(fails(fn()=>$sale(['plan'=>$kuzeyPlan.'x']),404),'olmayan şablonla satış yapıldı');
ok(fails(fn()=>$sale(['req'=>'kısa']),422),'geçersiz istek kimliği kabul edildi');
$s1=$sale(['price'=>'2000']);
ok($s1['branch']==='merkez','satış şubesi dönmedi');
$pk=$vp->overview($staff,['patient'=>'pat-1'],$now)['packs'][0];
ok($pk['price']===200000 && $pk['listPrice']===240050 && $pk['paid']===100000 && $pk['total']===6 && $pk['used']===0 && $pk['status']==='active' && $pk['expires']==='2027-12-14','paket yanlış: '.json_encode($pk,JSON_UNESCAPED_UNICODE));
ok(fails(fn()=>$sale([]),409,'kullanılmamış'),'aynı hastaya aynı paket uyarısız ikinci kez satıldı');
// Şablon sonradan değişse de satılmış paket değişmez.
$act($boss,'plan',['id'=>$planId,'name'=>'Yeni ad','species'=>'Köpek','price'=>'9999','validDays'=>30,'items'=>[['name'=>'Başka','doses'=>1]],'branch'=>'']);
$pk=$vp->overview($staff,['patient'=>'pat-1'],$now)['packs'][0];
ok($pk['name']==='Yavru köpek karma paketi' && $pk['total']===6 && $pk['price']===200000,'şablon değişikliği satılmış paketi değiştirdi');
$act($boss,'plan',['id'=>$planId,'name'=>'Yavru köpek karma paketi','species'=>'Köpek','price'=>'2400','validDays'=>365,'branch'=>'',
  'items'=>[['vaccine'=>'vc-karma','name'=>'Karma (DHPPi+L)','doses'=>3],['vaccine'=>'vc-kuduz','name'=>'Kuduz','doses'=>1],['vaccine'=>'','name'=>'İç parazit','doses'=>2]]]);
// Pasif şablonla satış yapılamaz.
$act($boss,'plan-toggle',['id'=>$planId,'active'=>false]);
ok(fails(fn()=>$sale(['patient'=>'pat-x']),404),'satıştan kaldırılmış şablonla satış yapıldı');
$act($boss,'plan-toggle',['id'=>$planId,'active'=>true]);
// Kuzey personeli merkez şablonu dışındaki (kuzey/tümü) şablonları satabilir; merkez şablonuyla satamaz.
$mPlan=$act($mgr,'plan',['name'=>'Merkez özel','species'=>'Tümü','price'=>'500','validDays'=>90,'items'=>[['name'=>'Kuduz','doses'=>1]]])['id'];
ok(fails(fn()=>$vp->act($kuzey,'sell',(object)['branch'=>'kuzey','req'=>$rid(),'plan'=>$mPlan,'patient'=>'pat-k','paid'=>'0'],$now),404),'kuzey merkez şablonunu sattı');

// 4) Paralel: aynı istek (çift tıklama) tek paket; aynı hasta+şablon farklı istekler tek paket
$req=$rid();
$r=par('sell',6,$staff,['branch'=>'merkez','req'=>$req,'plan'=>$planId,'patient'=>'pat-2','patientName'=>'Pamuk','paid'=>'0'],$now);
ok(count(array_unique($r))===1 && preg_match('/^[a-f0-9]{32}$/',$r[0]),'aynı istek farklı paketler üretti: '.implode(',',$r));
$r=par('sellnew',6,$staff,['branch'=>'merkez','plan'=>$planId,'patient'=>'pat-3','patientName'=>'Tarçın','paid'=>'0'],$now);
$okIds=array_filter($r,fn($x)=>strlen($x)===32);
ok(count($okIds)===1 && count(array_filter($r,fn($x)=>$x==='E409'))===5,'paralel çift satış engellenmedi: '.implode(',',$r));
ok((int)$db->query("SELECT COUNT(*) FROM vpack WHERE patient_id='pat-3'")->fetchColumn()===1,'pat-3 için birden çok paket');
$dup=$sale(['patient'=>'pat-3','allowDuplicate'=>true]);
ok(strlen($dup['id'])===32,'onaylı ikinci satış yapılamadı');

// 5) Paralel doz düşümü: 3 dozluk kaleme 8 süreç → tam 3 başarı
$pack1=$pk['id'];
$r=par('use',8,$staff,['id'=>$pack1],$now);
sort($r);
ok(count(array_filter($r,fn($x)=>$x==='E409'))===5 && array_values(array_filter($r,fn($x)=>$x!=='E409'))===['0','1','2'],'paralel doz düşümü yanlış: '.implode(',',$r));
ok((int)$db->query("SELECT used FROM vpack_item WHERE pack_id='$pack1' AND idx=0")->fetchColumn()===3,'kullanılan doz 3 değil');
ok((int)$db->query("SELECT COUNT(*) FROM vpack_use WHERE pack_id='$pack1'")->fetchColumn()===3,'kullanım kaydı 3 değil');
ok(fails(fn()=>$act($staff,'use',['id'=>$pack1,'idx'=>0,'req'=>$rid()]),409),'biten kaleme doz düşüldü');
ok(fails(fn()=>$act($staff,'use',['id'=>$pack1,'idx'=>7,'req'=>$rid()]),409),'olmayan kaleme doz düşüldü');
ok(fails(fn()=>$vp->act($kuzey,'use',(object)['id'=>$pack1,'idx'=>1,'req'=>$rid()],$now),403),'kuzey personeli merkez paketine elle doz düştü');
ok(fails(fn()=>$vp->act($other,'use',(object)['id'=>$pack1,'idx'=>1,'req'=>$rid()],$now),404),'diğer bayi pakete doz düştü');
$sameReq=$rid();
$act($staff,'use',['id'=>$pack1,'idx'=>2,'req'=>$sameReq]);
ok(fails(fn()=>$act($staff,'use',['id'=>$pack1,'idx'=>2,'req'=>$sameReq]),409),'aynı istek iki kez düşüldü');

// 6) Aşı takviminden otomatik düşüm: kimlikle, adla; aynı aşı kaydı paralelde bir kez; kuzey şubesinde uygulama da düşer (hasta bayi genelinde)
$r=par('auto',6,$kuzey,['patient'=>'pat-1','followup'=>'fu-kuduz-1','vaccine'=>'vc-kuduz','title'=>'Kuduz aşısı'],$now);
ok(count(array_filter($r,fn($x)=>$x==='U0'))===1 && count(array_filter($r,fn($x)=>$x==='N'))===5,'paralel otomatik düşüm yanlış: '.implode(',',$r));
$u=$act($staff,'auto',['patient'=>'pat-1','followup'=>'fu-parazit-2','vaccine'=>'','title'=>'İÇ PARAZİT']);
ok(($u['used']['item'] ?? '')==='İç parazit' && $u['used']['remaining']===0,'adla eşleşme/paket bitişi çalışmadı: '.json_encode($u,JSON_UNESCAPED_UNICODE));
ok($db->query("SELECT status FROM vpack WHERE id='$pack1'")->fetchColumn()==='done','tüm dozlar bitince paket tamamlanmadı');
ok($act($staff,'auto',['patient'=>'pat-1','followup'=>'fu-baska','vaccine'=>'vc-kuduz','title'=>'Kuduz'])['used']===null,'biten pakete otomatik düşüldü');
ok($act($staff,'auto',['patient'=>'pat-yok','followup'=>'fu-z','vaccine'=>'vc-kuduz','title'=>'Kuduz'])['used']===null,'paketi olmayan hastaya düşüldü');
ok($vp->act($other,'auto',(object)['patient'=>'pat-2','followup'=>'fu-o','vaccine'=>'vc-kuduz','title'=>'Kuduz'],$now)['used']===null,'diğer bayi bu bayinin paketinden düştü');
// En yakın süresi dolan paket önce kullanılır (pat-3'te iki paket var).
$db->prepare("UPDATE vpack SET expires='2027-01-10' WHERE id=?")->execute([$dup['id']]);
$u=$act($staff,'auto',['patient'=>'pat-3','followup'=>'fu-p3','vaccine'=>'vc-karma','title'=>'Karma']);
ok($u['used']['pack']===$dup['id'],'süresi en yakın dolan paket seçilmedi');

// 7) Geri alma: paralel tek; personel yalnız kendi bugünkü kaydını; yönetici her zaman; tamamlanmış paket yeniden etkin
$useId=(string)$db->query("SELECT id FROM vpack_use WHERE followup_id='fu-parazit-2'")->fetchColumn();
ok(fails(fn()=>$act(array_merge($staff,['membership_id'=>'m-baska','name'=>'Başka Kişi']),'undo',['use'=>$useId]),403),'başkasının kaydını personel geri aldı');
$r=par('undo',5,$mgr,['use'=>$useId],$now);
ok(count(array_filter($r,fn($x)=>$x==='ok'))===1 && count(array_filter($r,fn($x)=>$x==='E404'))===4,'paralel geri alma yanlış: '.implode(',',$r));
ok($db->query("SELECT status FROM vpack WHERE id='$pack1'")->fetchColumn()==='active','geri almadan sonra paket etkin olmadı');
ok((int)$db->query("SELECT used FROM vpack_item WHERE pack_id='$pack1' AND idx=2")->fetchColumn()===1,'geri alma dozu iade etmedi');
$u=$act($staff,'auto',['patient'=>'pat-1','followup'=>'fu-parazit-2','vaccine'=>'','title'=>'İç parazit']);
ok($u['used']!==null,'geri alınan aşı kaydı yeniden düşülemedi');

// 8) Süre dolumu ve uzatma
$later=$now+400*86400;
ok($vp->overview($staff,['patient'=>'pat-2'],$later)['packs'][0]['status']==='expired','süresi dolan paket "expired" görünmedi');
$pack2=$vp->overview($staff,['patient'=>'pat-2'],$now)['packs'][0]['id'];
ok(fails(fn()=>$act($staff,'use',['id'=>$pack2,'idx'=>0,'req'=>$rid()],$later),409,'süresi'),'süresi dolan pakete doz düşüldü');
ok($act($staff,'auto',['patient'=>'pat-2','followup'=>'fu-late','vaccine'=>'vc-karma','title'=>'Karma'],$later)['used']===null,'süresi dolan pakete otomatik düşüldü');
ok(fails(fn()=>$act($staff,'extend',['id'=>$pack2,'expires'=>'2028-06-01'],$later),403),'personel süre uzattı');
ok(fails(fn()=>$act($mgr,'extend',['id'=>$pack2,'expires'=>'2026-01-01'],$later),422),'geçmiş tarihe uzatıldı');
ok(fails(fn()=>$act($mgr,'extend',['id'=>$pack2,'expires'=>'2028-02-30'],$later),422),'geçersiz tarih kabul edildi');
$act($mgr,'extend',['id'=>$pack2,'expires'=>'2028-06-01'],$later);
ok($act($staff,'use',['id'=>$pack2,'idx'=>0,'req'=>$rid()],$later)['used']['itemLeft']===2,'uzatılan pakete doz düşülemedi');

// 9) İptal ve iade
ok(fails(fn()=>$act($staff,'undo',['use'=>(string)$db->query("SELECT id FROM vpack_use WHERE reversed_at IS NULL AND by_id='m-staffmerkez' LIMIT 1")->fetchColumn()],$now+86400),403),'personel dünkü kaydını geri aldı');
ok(fails(fn()=>$act($staff,'cancel',['id'=>$pack1,'reason'=>'deneme']),403),'personel iptal etti');
ok(fails(fn()=>$act($mgr,'cancel',['id'=>$pack1,'reason'=>'']),422),'nedensiz iptal');
ok(fails(fn()=>$act($mgr,'cancel',['id'=>$pack1,'reason'=>'taşındı','refund'=>'5000']),422),'tahsilattan büyük iade kabul edildi');
$c=$act($mgr,'cancel',['id'=>$pack1,'reason'=>'Sahibi taşındı']);
// pack1: 200000 kuruş, 6 doz, 6 kullanıldı → kullanılan değer 200000, ödenen 100000 → önerilen iade 0
ok($c['refund']===0 && $c['usedValue']===200000,'iade hesabı yanlış: '.json_encode($c));
ok(fails(fn()=>$act($mgr,'cancel',['id'=>$pack1,'reason'=>'tekrar']),409),'iki kez iptal edildi');
ok(fails(fn()=>$act($staff,'use',['id'=>$pack1,'idx'=>0,'req'=>$rid()]),409,'iptal'),'iptal pakete doz düşüldü');
$p3=$vp->overview($staff,['patient'=>'pat-3'],$now)['packs'];
$full=array_values(array_filter($p3,fn($x)=>$x['id']!==$dup['id']))[0];
$c=$act($mgr,'cancel',['id'=>$dup['id'],'reason'=>'Yanlışlıkla satıldı']);
ok($c['suggested']===max(0,100000-(int)round(240000*1/6)),'önerilen iade yanlış: '.json_encode($c));

// 10) İstatistik, ertelenmiş gelir ve şube süzgeci
$o=$vp->overview($boss,['branch'=>'merkez'],$now);
$def=0; foreach ($db->query("SELECT p.price,SUM(i.total) t,SUM(i.used) u FROM vpack p JOIN vpack_item i ON i.pack_id=p.id WHERE p.status='active' AND p.partner_id='$p' GROUP BY p.id")->fetchAll() as $x) $def+=(int)round($x['price']*($x['t']-$x['u'])/$x['t']);
ok($o['stats']['deferred']===$def && $def>0,'ertelenmiş gelir yanlış: '.$o['stats']['deferred'].' / '.$def);
ok($o['stats']['monthDoses']===(int)$db->query("SELECT COUNT(*) FROM vpack_use WHERE reversed_at IS NULL AND branch_id='merkez' AND at<=$now")->fetchColumn() && $o['stats']['monthDoses']>0,'bu ay doz sayısı yanlış');
ok($vp->overview($boss,['branch'=>'kuzey'],$now)['packs']===[],'kuzey görünümünde merkez paketleri çıktı');
ok(count($vp->overview($boss,['status'=>'cancel'],$now)['packs'])===2,'iptal süzgeci yanlış');
ok(count($vp->overview($boss,['q'=>'Tarç'],$now)['packs'])===1,'arama çalışmadı');
ok(count($vp->overview($boss,['q'=>'%'],$now)['packs'])===0,'arama joker karakteri kaçırılmadı');
ok($vp->forPatient($kuzey,'pat-1',$now)['packs'][0]['patientName']==='Karabaş','hasta paketleri başka şubeden görünmedi');
ok(fails(fn()=>$vp->forPatient($other,'pat-1',$now)['packs'][0] ?? throw new RuntimeException('yok',404),404),'diğer bayi hasta paketlerini gördü');

// 11) Tutar ayrıştırma ve ad eşleştirme
ok(VaccinePacks::money('1.250,50')===125050 && VaccinePacks::money('1250.5')===125050 && VaccinePacks::money(12)===1200 && VaccinePacks::money('')===0,'tutar ayrıştırma yanlış');
ok(VaccinePacks::money('2.400')===240000 && VaccinePacks::money('1.234.567')===123456700 && VaccinePacks::money('12.5')===1250,'binlik nokta ayrıştırma yanlış');
// İstemci ayrıştırıcısı sunucuyla aynı kuralı taşımalı ve satış kaydı sunucunun onayladığı tutarı kullanmalı.
$vpjs=file_get_contents(__DIR__.'/../public/vaccine-packs.js');
ok(str_contains($vpjs,'(\\.\\d{3})+$/.test(x)') && str_contains($vpjs,'j.price ?? kurus(') && !str_contains($vpjs,'parseFloat('),'istemci tutar ayrıştırması sunucudan farklı');
// Otomatik satış kaydı, Satış ve tahsilat modülünün kalemli biçiminde olmalı; yoksa sunucu "Satış kalemleri geçersiz" diye reddeder.
ok(str_contains($vpjs,'taxMode: "KDV Dahil"') && str_contains($vpjs,'discountType: "Tutar"') && str_contains($vpjs,'searchPatients(s.value, data.branch)'),'paket satış kaydı kalemli biçimde değil veya hasta araması şubeye bağlı değil');
ok(!str_contains($vpjs,'toLocaleDateString()') && !str_contains($vpjs,'toLocaleString([]'),'tarihler uygulama dilinde biçimlenmeli');
$line=(object)['name'=>'Aşı paketi: X · Y','quantity'=>'1','price'=>'2400.00','vat'=>'0','taxMode'=>'KDV Dahil','discount'=>'0','stock'=>'Hayır'];
ok(VetNet\Cpanel\Finance::saleTotal((object)['items'=>json_encode([$line]),'discount'=>'0','discountType'=>'Tutar','branch'=>'b'],[])===240000,'paket satış kalemi sunucu toplamıyla eşleşmiyor');
ok(VaccinePacks::norm('KUDUZ Aşısı')===VaccinePacks::norm('kuduz aşısı') && VaccinePacks::norm('İç Parazit')==='icparazit','ad normalleştirme yanlış: '.VaccinePacks::norm('İç Parazit'));

// 12) Tablo karşılaştırması ve bağlantılar
foreach (['vpack_plan','vpack','vpack_item','vpack_use'] as $tb) {
  $c=$db->query("SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$tb'")->fetchColumn();
  ok($c==='utf8mb4_unicode_ci',"$tb karşılaştırması $c");
  ok((int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$tb' AND COLUMN_NAME='partner_id'")->fetchColumn()===1,"$tb bayi silinince temizlenmez (partner_id yok)");
}
$idx=file_get_contents(dirname(__DIR__).'/public/index.php'); $app=file_get_contents(dirname(__DIR__).'/public/app.js'); $js=file_get_contents(dirname(__DIR__).'/public/vaccine-packs.js');
ok(substr_count($idx,'/api/vaccine-packs(?:/(')===1 && (bool)preg_match("~'VaccinePacks'[,\\]][^;]*as \\\$class~",$idx),'index.php rotası/yüklemesi eksik');
ok(str_contains($idx,'HTTP_X_VETNET_SCOPE') && preg_match('~vaccine-packs.{0,900}HTTP_X_VETNET_SCOPE~s',$idx),'yazma isteğinde oturum kapsamı denetlenmiyor');
ok(substr_count($app,'if(e==="asi-paketleri")return')===1 && substr_count($app,'vzPackAuto(s)')===1 && substr_count($app,'function vzPackAuto(')===1 && substr_count($app,'["asi-paketleri","syringe","Aşı Paketleri"]')===1,'app.js bağlantıları eksik veya tekrarlı');
ok(str_contains($app,'["vaccineCatalog","syringe","Aşı Listesi"],["asi-paketleri","syringe","Aşı Paketleri"]]') && !str_contains($app,'["siramatik","list","Sıramatik"],["asi-paketleri"'),'Aşı Paketleri, Aşı Takvimi alt sekmesi olmalı (üst menüde ikinci kez seçili görünmesin)');
ok(!str_contains($js,'innerHTML'),'vaccine-packs.js innerHTML kullanıyor');
ok(str_contains(file_get_contents(dirname(__DIR__).'/src/ClinicAccess.php'),"'vaccinePacks'=>"),'paket özelliği tanımsız');
$en=json_decode(file_get_contents(dirname(__DIR__).'/public/ui-copy/en.json'),true);
foreach (['Aşı Paketleri','Paket sat','Doz uygula','Paket şablonları','Kullanılmamış doz değeri','Aşı paketinden 1 doz düşüldü: {item} (bu aşıdan kalan {left})','Bu hastanın aynı pakette kullanılmamış dozları var. Yine de satmak için onaylayın.'] as $k) ok(isset($en[$k]) && $en[$k]!=='','en çevirisi eksik: '.$k);
echo "vaccine-packs OK\n";
