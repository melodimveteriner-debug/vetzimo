<?php
declare(strict_types=1);
// Satış sitesi arama motoru doğrulama kodları: kod veya tam meta etiketi kabul edilir, HTML/başka etiket reddedilir,
// satış sayfası <head> bölümüne kaçışlı tek set eklenir, silinince kalkar; 8 eşzamanlı kayıt tutarlı tek satır bırakır.
use VetNet\Cpanel\{Database,MarketVerification,Installer};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
if (($argv[1] ?? '')==='child') {
    $db=Database::connect($dsn,'root','');
    $i=(int)$argv[2];
    for($n=0;$n<20;$n++) (new MarketVerification($db))->save((object)['google'=>'g-code-'.$i.'-'.str_repeat('a',20),'yandex'=>'1a2b3c4d5e'.$i],time());
    exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Doğrulama Test','05551000170','dogrulama@example.test','Dogrulama-secret-42');
$v=new MarketVerification($db);
// Diğer merkez ayarlarıyla kimlik çakışması olmamalı (ör. grafik bulanıklığı)
(new VetNet\Cpanel\Appearance($db))->saveChartBlur((object)['mobile'=>true,'tablet'=>false,'desktop'=>true]);
$page='<html><head><title>VetZimo</title><meta name="google-site-verification" content="eski"></head><body></body></html>';
// Boş ayar: etiket yok, sayfadaki eski etiket de kalkar
ok($v->settings()['google']==='' && $v->settings()['yandex']==='','Başlangıç boş değil');
ok(!str_contains($v->apply($page),'verification'),'Boş ayarda etiket kaldı');
// Bare kod + tam meta etiketi
$s=$v->save((object)['google'=>' <meta name="google-site-verification" content="AbC_dEf-123456xyz" /> ','yandex'=>'9f8e7d6c5b4a3210'],1700000000);
ok($s['google']==='AbC_dEf-123456xyz' && $s['yandex']==='9f8e7d6c5b4a3210' && $s['updated_at']===1700000000,'Kayıt/ayıklama hatalı');
$out=$v->apply($page);
ok(substr_count($out,'google-site-verification')===1 && str_contains($out,'<meta name="google-site-verification" content="AbC_dEf-123456xyz">'),'Google etiketi yok');
ok(str_contains($out,'<meta name="yandex-verification" content="9f8e7d6c5b4a3210"></head>'),'Yandex etiketi head içinde değil');
ok(!str_contains($out,'content="eski"'),'Eski etiket kaldırılmadı');
// Geçersiz girişler reddedilir ve önceki kayıt korunur
foreach ([['google'=>'"><script>alert(1)</script>'],['google'=>'<meta name="yandex-verification" content="AbCdEf123456">'],['yandex'=>'<script src=x>'],
          ['yandex'=>'kısa'],['google'=>str_repeat('a',101)],['google'=>['dizi']],['yandex'=>'<meta name="yandex-verification" content="x" onload="y">']] as $bad) {
    try { $v->save((object)($bad+['google'=>'AbC_dEf-123456xyz','yandex'=>'9f8e7d6c5b4a3210']),1); ok(false,'Geçersiz kabul edildi: '.json_encode($bad)); }
    catch (RuntimeException $e) { ok($e->getCode()===422,'Beklenmeyen hata: '.$e->getMessage()); }
}
ok($v->settings()['updated_at']===1700000000,'Reddedilen kayıt eski ayarı bozdu');
// Bozuk depodaki değer sayfaya basılmaz
$db->prepare("UPDATE center_management SET payload=? WHERE kind='market_verification'")->execute([json_encode(['google'=>'"><b>x','yandex'=>'9f8e7d6c5b4a3210'])]);
ok(!str_contains($v->apply($page),'<b>') && $v->settings()['google']==='','Bozuk değer basıldı');
// HTML dosyası yöntemi: Yandex dosya adı/içeriği kabul edilir, dosya yalnız kayıtlı kod için sunulur
foreach (['yandex_7bd41126c032a404.html','https://vetzimo.example/yandex_7bd41126c032a404.html','<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"></head><body>Doğrulama: 7bd41126c032a404</body></html>'] as $in)
    ok(MarketVerification::extract($in,'yandex-verification')==='7bd41126c032a404','Yandex dosya girdisi ayıklanmadı: '.$in);
ok(MarketVerification::extract('yandex_7bd41126c032a404.html','google-site-verification')===null,'Yandex dosyası Google alanında kabul edildi');
$s=$v->save((object)['google'=>'AbC_dEf-123456xyz','yandex'=>'yandex_7bd41126c032a404.html','googleFile'=>'google-site-verification: google1a2b3c4d5e6f7a8b.html'],3);
ok($s['yandex']==='7bd41126c032a404' && $s['googleFile']==='google1a2b3c4d5e6f7a8b','Dosya ayarı kaydedilmedi: '.json_encode($s));
ok(str_contains((string)$v->file('/yandex_7bd41126c032a404.html'),'Verification: 7bd41126c032a404'),'Yandex dosyası sunulmadı');
ok($v->file('/google1a2b3c4d5e6f7a8b.html')==='google-site-verification: google1a2b3c4d5e6f7a8b.html','Google dosyası sunulmadı');
ok($v->file('/yandex_0000000000000000.html')===null && $v->file('/google0000000000.html')===null && $v->file('/yandex_7bd41126c032a404.htm')===null,'Kayıtsız dosya sunuldu');
foreach (['google1a2b<script>.html','../google1a2b3c4d.html','googleXYZ.html'] as $bad) {
    try { $v->save((object)['googleFile'=>$bad],4); ok(false,'Geçersiz Google dosyası kabul edildi: '.$bad); } catch (RuntimeException $e) { ok($e->getCode()===422,'Beklenmeyen hata'); }
}
// Silme: boş kayıt etiketi kaldırır
$v->save((object)['google'=>'','yandex'=>''],2);
ok(!str_contains($v->apply($page),'verification'),'Silinen etiket kaldı');
ok($v->file('/yandex_7bd41126c032a404.html')===null && $v->file('/google1a2b3c4d5e6f7a8b.html')===null,'Silinen dosya hâlâ sunuluyor');
// Eşzamanlı: 8 süreç × 20 kayıt
$procs=[];
for($i=0;$i<8;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'child',(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pp,null,['VETNET_TEST_DSN'=>$dsn]+getenv());
foreach ($procs as $i=>$p) { $code=proc_close($p); ok($code===0,"Eşzamanlı süreç $i başarısız"); }
ok((int)$db->query("SELECT COUNT(*) FROM center_management WHERE kind='market_verification'")->fetchColumn()===1,'Tek satır değil');
$s=$v->settings();
ok(preg_match('/\Ag-code-(\d)-a{20}\z/',$s['google'],$g)===1 && $s['yandex']==='1a2b3c4d5e'.$g[1],'Eşzamanlı kayıt karışık: '.json_encode($s));
ok((new VetNet\Cpanel\Appearance($db))->chartBlur()===['mobile'=>true,'tablet'=>false,'desktop'=>true],'Başka merkez ayarı bozuldu');
$ids=$db->query("SELECT id FROM center_management")->fetchAll(PDO::FETCH_COLUMN);
ok(count($ids)===count(array_unique($ids)),'Kimlik tekrarı');
echo "market-verification: tamam\n";
