<?php
declare(strict_types=1);
// Satışta stok: adet stoğu aşınca satır altında "Stokta yalnız X var, Y isteniyor: Z eksik" uyarısı ve "Stoğa ekle" düğmesi çıkmalı;
// satıştan çıkmadan stok girilebilmeli (ürün yetkisi gerekir). Aynı ürün birden çok satırdaysa adetler toplanır, SKT'si geçmiş
// partiler satılabilir sayılmaz (kayıttaki kuralla aynı). Eksik stokla kayıt ödeme adımına geçmeden açık mesajla durdurulur.
// Hesap 6 eşzamanlı süreçte aynı sonucu vermeli.
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "HATA: $m\n"); exit(1); } }
$root = dirname(__DIR__);
$app = (string)file_get_contents($root.'/public/app.js');
$css = (string)file_get_contents($root.'/public/style.css');

// Hesap app.js içinden aynen alınır.
ok((bool)preg_match('~function ht\(e,t\)\{.*?\}\]\}~s', $app, $ht), 'ht bulunamadı');
ok((bool)preg_match('~function vzSellable\(P\)\{[^\n]+~', $app, $se), 'vzSellable bulunamadı');
ok((bool)preg_match('~function vzStockNeeds\(rows\)\{[^\n]+~', $app, $ne), 'vzStockNeeds bulunamadı');
$js = $ht[0]."\n".$se[0]."\n".$ne[0].'
const X=()=>"2026-12-14",vzSvc=l=>(l?.category||"")==="Hizmet",_e=e=>e&&e.track!=="Hayır"&&e.category!=="Hizmet",nn=d=>Number(d.quantity)>0;
const P={a:{id:"a",branch:"b",stock:"5",category:"Genel"},b:{id:"b",branch:"b",stock:"9",category:"Genel"},s:{id:"s",branch:"b",stock:"0",category:"Hizmet"},t:{id:"t",branch:"b",stock:"3",category:"Genel",track:"Hayır"}};
const W=(c,id)=>P[id];let U={stockLots:[{id:"1",branch:"b",product:"b",remaining:"4",expiry:"2026-12-01"},{id:"2",branch:"b",product:"b",remaining:"5",expiry:"2027-05-01"}]};
const out=[];const eq=(n,a,b)=>a!==b&&out.push(n+": "+a+" != "+b);
eq("eski bakiye satılabilir",vzSellable(P.a),5);
eq("SKT geçmiş parti sayılmaz",vzSellable(P.b),5);
const m=vzStockNeeds([{product:"a",quantity:"4"},{product:"a",quantity:"3"},{product:"s",quantity:"9"},{product:"t",quantity:"9"},{product:"b",quantity:"0"}]);
eq("aynı ürün satırları toplanır",m.get("a"),7);eq("hizmet stok istemez",m.has("s"),false);eq("takipsiz ürün stok istemez",m.has("t"),false);eq("geçersiz adet sayılmaz",m.has("b"),false);
console.log(JSON.stringify(out));';
$file = tempnam(sys_get_temp_dir(), 'ss').'.cjs';
file_put_contents($file, $js);
$procs = [];
for ($i = 0; $i < 6; $i++) $procs[] = popen('node '.escapeshellarg($file).' 2>&1', 'r');
foreach ($procs as $p) { $o = trim((string)stream_get_contents($p)); pclose($p); ok($o === '[]', 'Stok hesabı yanlış: '.$o); }
@unlink($file);

// Satır uyarısı ve düğme
ok(str_contains($app, 'low=!oe?.prior&&_e(P)&&(needs.get(P.id)||0)>vzSellable(P)'), 'Satır stok kontrolü toplam adet + satılabilir stokla yapılmıyor');
ok(str_contains($app, 'vzStockBox(r,P,needs,low)'), 'Satır altında stok kutusu çizilmiyor');
ok(str_contains($app, 'We("Stokta yalnız {have} var, {need} satılmak isteniyor: {miss} eksik.")'), 'Eksik stok uyarısı yok');
ok(str_contains($app, 'data-stock-add="${p(P.id)}"'), 'Stoğa ekle düğmesi yok');
ok(str_contains($app, 'function vzStockCanAdd(){return Ne!=="readonly"&&ne(S,"products",!0)}'), 'Stok ekleme yetki denetimi yok');
// Satıştan çıkmadan stok girişi: mevcut stok girişi kuralı (rl) + kayıt (Bt), sayfa değişmez
ok((bool)preg_match('~const c=rl\(U,Q\.branch\|\|Ge,id,\{reason:.*?incoming:!0,removals:\{\}\},X\(\)\);\s*await Bt\(c,\{module:"Ürün ve Stok",action:"Stok girişi yapıldı"\}\);d\.close\(\);vzSaleRows\(\)~s', $app), 'Satıştan çıkmadan stok girişi yok');
ok(!preg_match('~vzStockAddDialog[^\n]*Pe\("product/~', $app), 'Stok girişi satıştan çıkarmamalı');
ok(str_contains($app, 'We("Stok aynı anda başka bir yerde değişti; güncel stok yüklendi. Tekrar “Stoğa ekle”ye basın.")'), 'Eşzamanlı stok girişinde açık uyarı yok');
// Kayıttan önce açık mesaj + kayıt anındaki hata ürün adını ve eksik miktarı söyler
ok(str_contains($app, 'if(["sales","exams"].includes(t)&&!a){const sh=vzStockShort();if(sh.length){'), 'Eksik stokla kayıt önceden durdurulmuyor');
ok(str_contains($app, 'We("{name}: SKT’si geçmemiş yeterli stok yok, {miss} eksik. Ürüne stok girişi yapıp tekrar kaydedin.")'), 'Kayıt hatası ürün/eksik miktar söylemiyor');
ok(!str_contains($app, 'throw Error("İşlem için SKT’si geçmemiş yeterli stok yok.")'), 'Eski belirsiz stok hatası duruyor');
ok(substr_count($app, 'function vzStockBox(') === 1 && substr_count($app, 'function vzStockAddDialog(') === 1, 'Stok işlevleri tekrar tanımlanmış');
ok(str_contains($css, '.sl-stock-low{') && str_contains($css, '.vz-quick-stock{'), 'Stok kutusu/pencere stili yok');

$keys = ["Stokta yalnız {have} var, {need} satılmak isteniyor: {miss} eksik.","Mevcut stok: {n}","SKT'si geçmiş {n} satılamaz.","Stoğa ekle","Stok ekle",
 "Stok eklemek için ürün yetkisi gerekir.","Eklenecek miktar","Satış sırasında stok girişi","{name}: stokta {have} var, {need} isteniyor ({miss} eksik).",
 "Satır altındaki “Stoğa ekle” ile stok girin ya da adedi azaltın.","{name}: SKT’si geçmemiş yeterli stok yok, {miss} eksik. Ürüne stok girişi yapıp tekrar kaydedin.",
 "Stok aynı anda başka bir yerde değişti; güncel stok yüklendi. Tekrar “Stoğa ekle”ye basın."];
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $l) {
    $d = json_decode((string)file_get_contents($root."/public/ui-copy/$l.json"), true);
    foreach ($keys as $k) {
        ok(!empty($d[$k]), "Çeviri eksik ($l): $k");
        preg_match_all('~\{[a-z]+\}~', $k, $a); preg_match_all('~\{[a-z]+\}~', $d[$k], $b);
        sort($a[0]); sort($b[0]); ok($a[0] === $b[0], "Çeviride yer tutucu farklı ($l): $k");
    }
}
echo "satışta stok: tamam\n";
