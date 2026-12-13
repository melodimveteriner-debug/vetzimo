<?php
declare(strict_types=1);
// Bayi Merkezi (yönetim paneli tek bayi sayfası): bayiye özel ödemeler/ödeme bildirimleri/demo geçmişi, bayi ayrımı (başka bayinin
// kaydı görünmez, notu değiştirilemez), not doğrulama ve sınırı, hatırlatma listesi, paralel not ekleme/silme, bayi silinince notların
// da silinmesi ve arayüz bağlantıları (rota, departman izni, bölümler, doğrudan bağlantı).
use VetNet\Cpanel\{Database,Installer,PartnerHub,PartnerLifecycle};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code; } }
$dsn=getenv('VETNET_TEST_DSN');
$now=(new DateTimeImmutable('2026-12-13 10:00:00',new DateTimeZone('Europe/Istanbul')))->getTimestamp();
if (($argv[1]??'')==='add') {
  $db=Database::connect($dsn,'root',''); usleep(random_int(0,20000));
  try { (new PartnerHub($db))->note((object)['partnerId'=>$argv[2],'op'=>'add','body'=>'Paralel not '.$argv[3]],'test',$now); echo 'ok'; } catch (RuntimeException $e) { echo 'err'.$e->getCode(); }
  exit(0);
}
if (($argv[1]??'')==='del') {
  $db=Database::connect($dsn,'root',''); usleep(random_int(0,20000));
  try { (new PartnerHub($db))->note((object)['partnerId'=>$argv[2],'op'=>'delete','noteId'=>(int)$argv[3]],'test',$now); echo 'ok'; } catch (RuntimeException $e) { echo 'err'.$e->getCode(); }
  exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Hub Test','05551000244','hub@example.test','Hub-test-secret-4242');
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-other','OTH2','Diğer Klinik','oth@example.test',1,NOW(),NOW())")->execute();
$order=$db->prepare("INSERT INTO saas_order(id,partner_id,plan_id,plan_name,period,amount,method,status,reference,instruction,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
$order->execute([str_repeat('a',32),$p,'pro','Pro','yearly',1200000,'bank','paid','REF-1','Havale [ek:sms:1000]',$now-86400,$now-3600]);
$order->execute([str_repeat('b',32),$p,'addon-sms','SMS 1000','addon',45000,'bank','review','REF-2','',$now-600,null]);
$order->execute([str_repeat('c',32),'p-other','pro','Pro','monthly',99900,'card','paid','','',$now-100,$now-50]);
$db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?, 'payments', ?)")->execute([str_repeat('1',32),json_encode(['partner'=>$p,'reference'=>'DEKONT-9','amount'=>'500','note'=>'Elden'])]);
$db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?, 'payments', ?)")->execute([str_repeat('2',32),json_encode(['partner'=>'p-other','reference'=>'X','amount'=>'1'])]);
$db->prepare("INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)")->execute([$p,'pro','Pro','admin','2026-01-01','2026-12-23']);
$db->prepare("INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)")->execute([$p,'plus','Plus','admin','2026-12-24','2027-12-23']);
$lead='11111111-2222-3333-4444-555555555555';
$db->prepare("INSERT INTO clinic_lead(id,kind,name,clinic,email,phone,message,current_program,plan_id,billing,notice_version,stage,fingerprint) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
  ->execute([$lead,'demo','Deneme Kişi','Hub Klinik','lead@example.test','05551112233','Demo istiyorum','Diğer','pro','yearly','1','won',str_repeat('f',64)]);
$db->prepare("INSERT INTO clinic_lead_review(lead_id,actor,stage,note,trial_partner) VALUES (?,?,?,?,?)")->execute([$lead,'merkez','won','Demo açıldı',$p]);

$h=new PartnerHub($db);
$hub=$h->hub($p,$now);
ok($hub['partner']['id']===$p,'bayi bilgisi yok');
ok(count($hub['orders'])===2 && !in_array(str_repeat('c',32),array_column($hub['orders'],'id'),true),'başka bayinin siparişi göründü');
ok(!str_contains(implode('',array_column($hub['orders'],'instruction')),'[ek:'),'iç ek paket etiketi görünür kaldı');
ok($hub['paidTotal']===1200000 && $hub['openOrders']===1,'ödeme toplamı/bekleyen sayısı yanlış');
ok(count($hub['notices'])===1 && $hub['notices'][0]['reference']==='DEKONT-9','ödeme bildirimi bayiye göre süzülmedi');
ok(($hub['current']['plan_id']??'')==='pro' && $hub['daysLeft']===10,'geçerli dönem/kalan gün yanlış (ileri tarihli dönem seçilmemeli)');
ok(($hub['lead']['lead']['clinic']??'')==='Hub Klinik' && count($hub['lead']['history'])===1,'demo geçmişi yok');
ok($h->hub('p-other',$now)['lead']===null && count($h->hub('p-other',$now)['orders'])===1,'diğer bayi verisi karıştı');
ok(fails(fn()=>$h->hub('yok-boyle',$now),404),'olmayan bayi');
ok(fails(fn()=>$h->hub("x' OR 1=1 -- ",$now),422),'geçersiz kimlik kabul edildi');

// Notlar: doğrulama, bayi ayrımı, tamamla/geri al/sil, hatırlatma listesi
ok(fails(fn()=>$h->note((object)['partnerId'=>$p,'op'=>'add','body'=>'  '],'t',$now),422),'boş not kabul edildi');
ok(fails(fn()=>$h->note((object)['partnerId'=>$p,'op'=>'add','body'=>str_repeat('a',2001)],'t',$now),422),'uzun not kabul edildi');
ok(fails(fn()=>$h->note((object)['partnerId'=>$p,'op'=>'add','body'=>'x','remindOn'=>'2026-02-30'],'t',$now),422),'geçersiz tarih kabul edildi');
ok(fails(fn()=>$h->note((object)['partnerId'=>'yok','op'=>'add','body'=>'x'],'t',$now),404),'olmayan bayiye not eklendi');
ok(fails(fn()=>$h->note((object)['partnerId'=>$p,'op'=>'hack','body'=>'x'],'t',$now),422),'geçersiz işlem kabul edildi');
$r=$h->note((object)['partnerId'=>$p,'op'=>'add','body'=>"Aranacak <b>yarın</b>",'remindOn'=>'2026-12-13'],'Merkez Yönetici',$now);
$r=$h->note((object)['partnerId'=>$p,'op'=>'add','body'=>'İleri tarihli','remindOn'=>'2026-12-20'],'Merkez Yönetici',$now);
$o=$h->note((object)['partnerId'=>'p-other','op'=>'add','body'=>'Diğer bayi notu'],'Merkez',$now);
ok(count($r['notes'])===2 && $r['notes'][0]['body']!=='' && $r['notes'][1]['actor']==='Merkez Yönetici','not listesi yanlış');
ok(str_contains(implode('|',array_column($r['notes'],'body')),'<b>yarın</b>'),'not metni değişti (ham saklanmalı, arayüz metin olarak basar)');
$due=$h->dueNotes($now);
ok(count($due)===1 && $due[0]['partner_id']===$p && $due[0]['name']==='Hub Test','hatırlatma listesi yanlış');
$first=$r['notes'][array_search('2026-12-13',array_column($r['notes'],'remind_on'),true)]['id'];
$otherId=$o['notes'][0]['id'];
// Başka bayinin notu bu bayinin kimliğiyle silinemez / tamamlanamaz.
ok(fails(fn()=>$h->note((object)['partnerId'=>$p,'op'=>'delete','noteId'=>$otherId],'t',$now),404),'başka bayinin notu silindi');
$h->note((object)['partnerId'=>$p,'op'=>'done','noteId'=>$otherId],'t',$now);
ok($h->notes('p-other')[0]['done']===false,'başka bayinin notu tamamlandı');
ok(fails(fn()=>$h->note((object)['partnerId'=>$p,'op'=>'delete','noteId'=>'5'],'t',$now),422),'metin not kimliği kabul edildi');
$h->note((object)['partnerId'=>$p,'op'=>'done','noteId'=>$first],'t',$now);
ok(count($h->dueNotes($now))===0,'tamamlanan not hatırlatmada kaldı');
$h->note((object)['partnerId'=>$p,'op'=>'undo','noteId'=>$first],'t',$now);
ok(count($h->dueNotes($now))===1,'geri alınan not hatırlatmaya dönmedi');
ok($h->hub($p,$now)['notes'][0]['done']===false,'hub notları yok');

// Paralel: 24 süreç aynı anda not ekler; hepsi kaydolur. Sonra 8 süreç aynı notu siler; yalnız biri başarılı olur.
$spawn=function(array $argsList): array {
  $handles=[];
  foreach ($argsList as $a) { $pipes=[]; $proc=proc_open(array_merge([PHP_BINARY,__FILE__],$a),[1=>['pipe','w'],2=>['pipe','w']],$pipes); $handles[]=[$proc,$pipes]; }
  $out=[];
  foreach ($handles as [$proc,$pipes]) { $out[]=trim(stream_get_contents($pipes[1])).trim(stream_get_contents($pipes[2])); proc_close($proc); }
  return $out;
};
$res=$spawn(array_map(fn($i)=>['add',$p,(string)$i],range(1,24)));
ok(count(array_filter($res,fn($x)=>$x==='ok'))===24,'paralel not eklemede hata: '.implode(',',array_unique($res)));
ok(count($h->notes($p))===26,'paralel eklenen notlar eksik');
$target=$h->notes($p)[5]['id'];
$res=$spawn(array_map(fn($i)=>['del',$p,(string)$target],range(1,8)));
ok(count(array_filter($res,fn($x)=>$x==='ok'))===1 && count(array_filter($res,fn($x)=>$x==='err404'))===7,'paralel silme tutarsız: '.implode(',',$res));
ok(count($h->notes($p))===25,'silme sonrası sayı yanlış');

// Not sınırı
$db->exec("INSERT INTO partner_note(partner_id,body,actor,created_at) SELECT 'p-other','dolgu','t',1 FROM seq_1_to_".(PartnerHub::NOTE_LIMIT-1));
ok(fails(fn()=>$h->note((object)['partnerId'=>'p-other','op'=>'add','body'=>'fazla'],'t',$now),422),'not sınırı aşıldı');

// Bayi tamamen silinince notları da silinir (partner_id sütunu otomatik kapsanır).
(new PartnerLifecycle($db))->purge('p-other');
ok((int)$db->query("SELECT COUNT(*) FROM partner_note WHERE partner_id='p-other'")->fetchColumn()===0,'silinen bayinin notları kaldı');
ok(count($h->notes($p))===25,'başka bayinin silinmesi bu bayinin notlarını etkiledi');

// Arayüz ve rota bağlantıları
$index=file_get_contents(dirname(__DIR__).'/public/index.php');
ok(str_contains($index,"'partner','partner-hub','appearance'") && str_contains($index,"'addon-credit','partner-note','reauth'"),'bayi departmanı izni eksik');
ok(str_contains($index,"\$action==='partner-hub'") && str_contains($index,"\$action==='partner-note'") && str_contains($index,"'PartnerLifecycle','PartnerHub'"),'rota/yükleme eksik');
ok(preg_match("/action==='partner-note'\) \{\s*if\(!hash_equals\(\\\$actor\['account_id'\]/",$index)===1,'not yazma isteği oturum kapsamı denetimi yapmıyor');
$js=file_get_contents(dirname(__DIR__).'/public/center-ops.js');
foreach (["['ozet','Özet'","['paket','Paket ve süre'","['ek-paket','Ek paket ve SMS'","['odemeler','Ödemeler'","['ekip','Ekip ve yetkiler'","['demo','Demo geçmişi'","['notlar','Notlar'","['hesap','Hesap durumu'"] as $needle) ok(str_contains($js,$needle),'bölüm eksik: '.$needle);
ok(str_contains($js,"params.get('bayi')") && str_contains($js,"u.searchParams.set('bolum',section)"),'doğrudan bağlantı yok');
ok(str_contains($js,"call('partner-hub?due=1')"),'hatırlatma şeridi yok');
ok(str_contains($js,"m.mountAddonLoad(box,{call,el,status,partner:id})"),'ek paket bölümü bayiye bağlı değil');
ok(str_contains($js,"partner-purge") && str_contains($js,"Bayiyi ve tüm verilerini sil") && str_contains($js,"call('status',{partnerId:id,active:!active})"),'hesap durumu işlemleri kayboldu');
ok(str_contains($js,"call('saas-orders',{id:r.id,action:'approved',verified:true});await detail(id,'odemeler')"),'bayi içinden havale onayı yok');
ok(str_contains($js,"detail(id,'ekip');status.textContent='Üyelik yetkileri kaydedildi.'"),'yetki kaydı ekip bölümüne dönmüyor');
ok(str_contains(file_get_contents(dirname(__DIR__).'/public/center-ops-merkez-20261123-r65.js'),'center-ops.js?v=20261214-r50'),'sürüm güncellenmedi');
echo "Bayi Merkezi: TAMAM\n";
