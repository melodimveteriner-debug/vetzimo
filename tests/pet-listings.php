<?php
declare(strict_types=1);
// Hayvan ilanları: doğrulama, yetki (hasta sahibi yalnız kendi ilanı, şube yalnız kendi şubesi), bayi izolasyonu,
// hasta sahibi 10 etkin ilan sınırı (eşzamanlı isteklerde de), fotoğraf yeniden kodlama + görünürlük, web yayın izni
// ve dış site akışı (yalnız izinli + etkin), kapatma/yenileme/silme, bakım.
use VetNet\Cpanel\{Database,Installer,PetListings,PartnerIntake};
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__).'/src/PetListings.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code; } }
$dsn=getenv('VETNET_TEST_DSN');
if (!getenv('VETNET_STORAGE')) { putenv('VETNET_STORAGE='.sys_get_temp_dir().'/vz-pl-'.getmypid()); }
function jpeg(int $seed,int $w=900,int $h=700): string { $im=imagecreatetruecolor($w,$h); imagefill($im,0,0,imagecolorallocate($im,$seed%255,120,200)); ob_start(); imagejpeg($im,null,90); return 'data:image/jpeg;base64,'.base64_encode((string)ob_get_clean()); }
$customer=fn(string $m,string $partner,string $client)=>['role'=>'customer','membership_id'=>$m,'partner_id'=>$partner,'branch_id'=>'merkez','customer_id'=>$client,'name'=>'Sahip'];
$base=fn(array $x=[])=>(object)($x+['kind'=>'adopt','species'=>'cat','sex'=>'female','petName'=>'Pamuk','breed'=>'Tekir','age'=>'2 yaş','body'=>'Çok uysal, aşıları tam, kısır. Sevgi dolu bir yuva arıyor.','city'=>'İstanbul','district'=>'Kadıköy','contactPhone'=>'0555 100 20 30','showPhone'=>true,'webPublish'=>true,'photos'=>[]]);
if (($argv[1] ?? '')==='child') {
    $db=Database::connect($dsn,'root','');
    try { (new PetListings($db))->save($customer('m-conc',$argv[2],'c9'),$base(['title'=>'Eş '.$argv[3]]),time()); echo 'ok'; }
    catch (RuntimeException $e) { echo $e->getCode(); }
    exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('İlan Test','05551000311','ilan@example.test','Ilan-test-secret-4242');
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$now=time(); $L=new PetListings($db);
$o1=$customer('m-1',$p,'c1'); $o2=$customer('m-2',$p,'c2');
$dealer=['role'=>'dealer','partner_id'=>$p,'membership_id'=>'d','branch_id'=>'','name'=>'Bayi'];
$staffRead=['role'=>'staff','partner_id'=>$p,'membership_id'=>'s','branch_id'=>'merkez','name'=>'Personel','modules'=>json_encode(['patients'=>'read'])];
$staffNone=['role'=>'staff','partner_id'=>$p,'membership_id'=>'s0','branch_id'=>'merkez','name'=>'Kasa','modules'=>json_encode(['reports'=>'read'])];
$branch2=['role'=>'branch','partner_id'=>$p,'membership_id'=>'b','branch_id'=>'sube2','name'=>'Şube 2','modules'=>json_encode(['patients'=>'write'])];
$foreign=$customer('m-x','baska-bayi','c1');

// Doğrulama
ok(fails(fn()=>$L->save($o1,$base(['kind'=>'sat']),$now),422),'Geçersiz ilan türü kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['species'=>'other']),$now),422),'"Diğer" tür açıklamasız kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['kind'=>'mate','sex'=>'unknown']),$now),422),'Cinsiyetsiz çiftleştirme ilanı kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['body'=>'kısa']),$now),422),'Kısa açıklama kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['contactPhone'=>'12']),$now),422),'Geçersiz telefon kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['webPublish'=>null]),$now),422),'Yayın izni sorusu yanıtsız kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['photos'=>['data:image/svg+xml;base64,PHN2Zz4=']]),$now),422),'SVG kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['photos'=>['data:image/jpeg;base64,'.base64_encode(str_repeat('x',5000))]]),$now),422),'Sahte JPEG kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['photos'=>array_fill(0,5,jpeg(1))]),$now),422),'5 fotoğraf kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['eventDate'=>'2099-01-01','kind'=>'lost']),$now),422),'Gelecek tarihli kayıp kabul edildi');
ok(fails(fn()=>$L->save($o1,$base(['patient'=>'olmayan-hasta']),$now),404),'Olmayan hasta bağlandı');
ok(fails(fn()=>$L->save($staffRead,$base(),$now),403),'Okuma yetkili personel ilan verdi');
ok(fails(fn()=>$L->list($staffNone,[],$now),403),'Yetkisiz personel ilanları gördü');

// Oluşturma + fotoğraf yeniden kodlama (EXIF yok, ≤1280 px, JPEG)
$a=$L->save($o1,$base(['photos'=>[jpeg(1,3000,2000),jpeg(2)],'title'=>'']),$now)['item'];
ok($a['mine'] && $a['canManage'] && count($a['photos'])===2,'İlan/fotoğraf kaydı yanlış');
ok(str_starts_with($a['title'],'Yuva arıyor:'),'Otomatik başlık yok: '.$a['title']);
$img=$L->photo($a['photos'][0]['id'],null,$now); $info=getimagesizefromstring($img[0]);
ok($img[1]===true && $info['mime']==='image/jpeg' && max($info[0],$info[1])<=1280 && strlen($img[0])<=360000,'Fotoğraf yeniden kodlanmadı');
$lost=$L->save($o1,$base(['kind'=>'lost','species'=>'dog','sex'=>'male','webPublish'=>false,'showPhone'=>false,'reward'=>'Ödül var','place'=>'Moda sahili','eventDate'=>date('Y-m-d',$now-86400),'photos'=>[jpeg(3)]]),$now)['item'];
$mate=$L->save($dealer,$base(['kind'=>'mate','species'=>'dog','sex'=>'male','branch'=>'merkez','petName'=>'Zeus']),$now)['item'];
ok($mate['byClinic'] && !$mate['mine'] && $mate['canManage'],'Klinik ilanı işaretleri yanlış');

// Görünürlük: hasta sahipleri tüm etkin ilanları görür; telefon yalnız izinliyse; başka bayi hiçbir şey görmez
$v=$L->list($o2,[],$now);
ok($v['total']===3 && $v['counts']['all']===3 && $v['counts']['lost']===1,'Diğer hasta sahibinin panosu yanlış');
$lv=array_values(array_filter($v['items'],fn($i)=>$i['id']===$lost['id']))[0];
ok($lv['contactPhone']==='' && !$lv['canManage'] && !$lv['mine'] && $lv['patient']==='','Gizli telefon/yetki sızdı');
ok($L->list($foreign,[],$now)['total']===0,'Başka bayi ilanları gördü');
ok($L->list($o1,['mine'=>'1'],$now)['total']===2 && $L->list($o2,['mine'=>'1'],$now)['total']===0,'Benim ilanlarım süzgeci yanlış');
ok($L->list($o2,['kind'=>'mate','sex'=>'male'],$now)['total']===1 && $L->list($o2,['q'=>'Zeus'],$now)['total']===1 && $L->list($o2,['q'=>'%'],$now)['total']===0,'Süzgeç/arama yanlış');
ok($L->list($staffRead,[],$now)['items'][0]['contactPhone']!=='','Ekip iletişim telefonunu göremiyor');

// Fotoğraf: yayın izni kapalı ilanın fotoğrafı herkese kapalı; aynı bayinin oturumuna açık; başka bayiye kapalı
$lp=$lost['photos'][0]['id'];
ok($L->photo($lp,null,$now)===null && $L->photo($lp,null,$now,$p)===null,'İzinsiz ilan fotoğrafı herkese açık');
ok($L->photo($lp,$o2,$now)!==null && $L->photo($lp,$foreign,$now)===null,'Fotoğraf erişimi yanlış');
ok($L->photo($a['photos'][0]['id'],null,$now,'baska-bayi')===null,'Başka bayinin sitesinden fotoğraf açıldı');

// Yetki: başkasının ilanı düzenlenemez/silinemez; başka şube klinik ilanına dokunamaz
ok(fails(fn()=>$L->save($o2,$base(['id'=>$a['id']]),$now),404),'Başkasının ilanı düzenlendi');
ok(fails(fn()=>$L->act($o2,'delete',$a['id'],$now),404),'Başkasının ilanı silindi');
ok(fails(fn()=>$L->act($o1,'delete',$mate['id'],$now),404),'Hasta sahibi klinik ilanını sildi');
ok(fails(fn()=>$L->act($branch2,'close',$mate['id'],$now),403),'Başka şube ilanı kapattı');
ok(fails(fn()=>$L->act($foreign,'close',$a['id'],$now),404),'Başka bayi ilanı kapattı');
ok(fails(fn()=>$L->act($o1,'hide',$a['id'],$now),403),'Hasta sahibi moderasyon yaptı');

// Düzenleme: fotoğraf sırası/kaldırma; kaldırılan dosya silinir; başkasının fotoğraf id'si eklenemez
$keep=$a['photos'][1]['id']; $drop=$a['photos'][0]['id'];
$e=$L->save($o1,$base(['id'=>$a['id'],'photos'=>[$keep,$lp,jpeg(5)]]),$now)['item'];
ok(count($e['photos'])===2 && $e['photos'][0]['id']===$keep,'Fotoğraf düzenleme yanlış');
ok($L->photo($drop,$dealer,$now)===null && !is_file(PetListings::dir().'/'.substr($drop,0,2).'/'.$drop.'.jpg'),'Kaldırılan fotoğraf kaldı');

// Dış site akışı: yalnız etkin + izinli; telefon yalnız "göster" ise
$feed=$L->feed($p,$now);
$ids=array_column($feed['items'],'id');
ok(in_array($a['id'],$ids,true) && in_array($mate['id'],$ids,true) && !in_array($lost['id'],$ids,true),'Akışta izinsiz ilan var veya izinli ilan yok');
ok($L->feed('baska-bayi',$now)['total']===0,'Başka bayinin akışında ilan var');

// İmzalı ortak site (Melodim) akışı: imza zorunlu; yalnız bu bayinin izinli ilanları ve fotoğrafları; özet doğrulanabilir
$snap=json_encode(['identity'=>['name'=>'İlan Test'],'contact'=>[],'settings'=>[]],JSON_UNESCAPED_UNICODE);
$db->prepare("INSERT INTO clinic_web_site(partner_id,slug,domain_token,draft) VALUES (?,?,?,?)")->execute([$p,'ilan-test',str_repeat('a',48),$snap]);
$db->prepare("INSERT INTO clinic_web_release(partner_id,snapshot) VALUES (?,?)")->execute([$p,$snap]);
$db->prepare("UPDATE clinic_web_site SET published=? WHERE partner_id=?")->execute([$db->lastInsertId(),$p]);
$secret=str_repeat('Q',40);
$svc=new PartnerIntake($db,['rateSecret'=>str_repeat('r',32),'origin'=>'https://example.test','partnerIntake'=>['melodim'=>['secret'=>$secret,'site'=>'ilan-test']]]);
$call=function(string $target,?string $sec=null) use ($svc,$secret) { $t=(string)time(); $n=bin2hex(random_bytes(16));
    $h=['key'=>'melodim','time'=>$t,'nonce'=>$n,'sign'=>PartnerIntake::sign($sec??$secret,'GET',$target,$t,$n,''),'idem'=>'','type'=>''];
    return $svc->dispatch('GET',$target,$h,'','192.0.2.9',time()); };
ok($call('/api/partner-intake/listings?page=1',str_repeat('X',40))[0]===401,'İmzasız ilan akışı açıldı');
[$st,$body]=$call('/api/partner-intake/listings?page=1');
$fids=array_column($body['items']??[],'id');
ok($st===200 && in_array($a['id'],$fids,true) && !in_array($lost['id'],$fids,true) && !array_key_exists('clientId',$body['items'][0]) && !array_key_exists('patient',$body['items'][0]),'İmzalı ilan akışı yanlış ya da iç alan sızdı');
[$st,$ph]=$call('/api/partner-intake/listing-photo?id='.$keep);
ok($st===200 && hash('sha256',base64_decode($ph['data']))===$ph['sha256'] && $ph['mime']==='image/jpeg','İmzalı fotoğraf alınamadı');
ok($call('/api/partner-intake/listing-photo?id='.$lp)[0]===404 && $call('/api/partner-intake/listing-photo?id=../../etc')[0]===404,'İzinsiz/geçersiz fotoğraf imzalı uçtan verildi');
$L->save($o1,$base(['id'=>$a['id'],'photos'=>[$keep],'webPublish'=>false]),$now);
ok(!in_array($a['id'],array_column($L->feed($p,$now)['items'],'id'),true),'İzin kaldırılınca akıştan düşmedi');
ok($L->photo($keep,null,$now)===null,'İzin kaldırılınca fotoğraf herkese açık kaldı');
$L->act($dealer,'hide',$mate['id'],$now);
ok(!in_array($mate['id'],array_column($L->feed($p,$now)['items'],'id'),true) && $L->list($o2,[],$now)["total"]===2,"Gizlenen ilan görünüyor");
$L->act($dealer,'unhide',$mate['id'],$now);

// Kapatma/süre/yenileme
$L->act($o1,'close',$lost['id'],$now);
ok($L->list($o2,['kind'=>'lost'],$now)['total']===0 && $L->list($o1,['mine'=>'1','status'=>'all'],$now)['total']===2,'Kapatılan ilan görünürlüğü yanlış');
$L->act($o1,'renew',$lost['id'],$now);
$db->prepare('UPDATE pet_listing SET expires_at=? WHERE id=?')->execute([$now-10,$mate['id']]);
ok(!in_array($mate['id'],array_column($L->feed($p,$now)['items'],'id'),true),'Süresi dolan ilan akışta');
ok(fails(fn()=>$L->act($o1,'renew',$lost['id'],$now),422),'Yeni ilan gereksiz yenilendi');

// Sınır: hasta sahibi en fazla 10 etkin ilan; 14 süreç aynı anda → 10
$procs=[];$pipes=[];
for ($k=0;$k<14;$k++) $procs[]=proc_open([PHP_BINARY,__FILE__,'child',$p,(string)$k],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$k],null,['VETNET_TEST_DSN'=>$dsn,'VETNET_STORAGE'=>getenv('VETNET_STORAGE')]);
$out=[];foreach ($procs as $k=>$pr) { $out[]=stream_get_contents($pipes[$k][1]).stream_get_contents($pipes[$k][2]); proc_close($pr); }
$n=(int)$db->query("SELECT COUNT(*) FROM pet_listing WHERE client_id='c9' AND status='active'")->fetchColumn();
ok($n===10,"Eşzamanlı ilanlarda sınır aşıldı: $n (".implode(',',$out).')');

// Silme dosyaları da kaldırır; bakım sahipsiz dosyaları temizler
$L->act($o1,'delete',$lost['id'],$now);
ok(!is_file(PetListings::dir().'/'.substr($lp,0,2).'/'.$lp.'.jpg') && $L->photo($lp,$dealer,$now)===null,'Silinen ilan fotoğrafı kaldı');
$orphan=str_repeat('ab',16); @mkdir(PetListings::dir().'/ab',0750,true); file_put_contents(PetListings::dir().'/ab/'.$orphan.'.jpg','x'); touch(PetListings::dir().'/ab/'.$orphan.'.jpg',$now-7200);
$L->maintain($now);
ok(!is_file(PetListings::dir().'/ab/'.$orphan.'.jpg') && is_file(PetListings::dir().'/'.substr($keep,0,2).'/'.$keep.'.jpg'),'Bakım yanlış');
ok(is_file(PetListings::dir().'/.htaccess'),'Depolama erişim engeli yok');
echo "pet-listings tamam\n";
