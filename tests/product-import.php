<?php
declare(strict_types=1);
// Ürün ve Hizmetler · Excel'den içe aktarma.
// İndirilen listenin düzenlenip geri yüklenmesi: kayıt numarasıyla (id) eşleşme, fiyat/KDV/marka güncellemesi, yeni ürün/hizmet,
// stok farkının "Sayım farkı" olarak işlenmesi, başka şubenin ya da arşivdeki ürünün reddedilmesi, tekrar eden satır ve
// stok kodu/barkod çakışmaları, Türkçe sayı biçimi ve çevrilmiş başlıklar. Alan tanımları app.js içinden aynen alınır.
// Plan 6 eşzamanlı süreçte aynı sonucu vermeli. Yetki: sayfa, menü ve düğme yalnız bayi yöneticisinde.
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "HATA: $m\n"); exit(1); } }
$root = dirname(__DIR__);
$app = (string)file_get_contents($root.'/public/app.js');
$src = (string)file_get_contents($root.'/public/product-import.js');

ok((bool)preg_match('~products:\{label:"Ürün ve Stok".*?fields:(\[T\("category".*?\)\])\},sales:~s', $app, $fm), 'Ürün alanları app.js içinde bulunamadı');
$dir = sys_get_temp_dir().'/pi-'.bin2hex(random_bytes(4));
mkdir($dir);
copy($root.'/public/product-import.js', $dir.'/product-import.mjs');
$js = 'import {planImport, parseNumber, parseDate, pickSheet} from "./product-import.mjs";
const xe={required:!0};
const T=(key,label,type="text",o={})=>({key,label,type,...o});
const fields='.$fm[1].';
const tracked=p=>p.track!=="Hayır"&&p.category!=="Hizmet";
const P=(id,o)=>({id,branch:"b1",category:"İlaç",name:"Ürün "+id,sku:"SKU-"+id,barcode:"",price:"100",buy:"60",vat:"20",taxMode:"KDV Dahil",unit:"Adet",track:"Evet",stock:"10",min:"2",brand:"",family:"",pack:"",registrySerial:"",...o});
const products=[P("a1",{name:"Amoksisilin 250",barcode:"869001"}),P("a2",{name:"Kedi Maması 2kg",category:"Mama"}),P("a3",{name:"Muayene",category:"Hizmet",track:"Hayır",stock:"0",unit:"Seans",sku:"HZM-1"}),
 P("a4",{name:"Eski Ürün",archived:"Evet"}),P("a5",{name:"Aynı Ad"}),P("a6",{name:"Aynı Ad"})];
const H=["id","Ad","Stok kodu","Barkod kodu","Ürün türü","Marka","Başlangıç / mevcut stok","Kritik Stok","Son kullanma","Birim satış fiyatı (₺)","Alış fiyatı (₺)","KDV oranı (%)","Fiyat tipi","Birim","Stok takibi","Kategori","Paket içeriği","Seri / lot numarası","Tarbil seri numarası"];
const row=(p,o={})=>{const v={id:p.id,Ad:p.name,"Stok kodu":p.sku,"Barkod kodu":p.barcode,"Ürün türü":p.category,Marka:p.brand,"Başlangıç / mevcut stok":p.stock,"Kritik Stok":p.min,"Son kullanma":lotInfo(p).expiry,"Birim satış fiyatı (₺)":p.price,"Alış fiyatı (₺)":p.buy,"KDV oranı (%)":p.vat,"Fiyat tipi":p.taxMode,Birim:p.unit,"Stok takibi":p.track,Kategori:p.family,"Paket içeriği":p.pack,"Seri / lot numarası":p.batch||"","Tarbil seri numarası":p.registrySerial,...o};return H.map(h=>v[h]??"")};
const LOTS={a1:{lots:1,live:1,expiry:"2027-05-31"},a2:{lots:3,live:2,expiry:"2027-01-15"}};
const lotInfo=p=>LOTS[p.id]||{lots:0,live:Number(p.stock)>0?1:0,expiry:p.expiry||""};
const ctx=(o={})=>({products,fields,tracked,lotInfo,options:{addNew:true,stock:true,clear:false,...o}});
const fails=[];const t=(c,m)=>{if(!c)fails.push(m)};
// 1) Değişmeyen liste: hiçbir şey güncellenmez
let r=planImport({headers:H,rows:products.slice(0,3).map(p=>row(p))},ctx());
t(r.stats.same===3&&r.stats.update===0&&r.stats.add===0&&r.stats.error===0,"değişmeyen liste "+JSON.stringify(r.stats));
t(r.ignored.length===0,"tüm sütunlar tanınmalı "+r.ignored);
// 2) Fiyat, KDV, marka, Türkçe sayı, sayım farkı
r=planImport({headers:H,rows:[row(products[0],{"Birim satış fiyatı (₺)":"1.250,50","KDV oranı (%)":"10",Marka:"Vetpharma","Başlangıç / mevcut stok":"14"}),row(products[1],{"Birim satış fiyatı (₺)":"100,00"})]},ctx());
let a=r.rows[0];t(a.kind==="update"&&a.next.price==="1250.5"&&a.next.vat==="10"&&a.next.brand==="Vetpharma","güncelleme "+JSON.stringify(a.next));
t(a.count&&a.count.from===10&&a.count.to===14,"sayım farkı "+JSON.stringify(a.count));
t(a.changes.map(x=>x.key).sort().join()==="brand,price,vat","değişen alanlar "+a.changes.map(x=>x.key));
t(r.rows[1].kind==="same","100,00 = 100 aynı sayılmalı");
t(planImport({headers:H,rows:[row(products[0],{"Başlangıç / mevcut stok":"14"})]},ctx({stock:false})).rows[0].kind==="same","stok seçeneği kapalıyken sayım yapılmamalı");
t(planImport({headers:H,rows:[row(products[2],{"Başlangıç / mevcut stok":"5"})]},ctx()).rows[0].count===null,"hizmette stok sayımı olmamalı");
// 3) Hatalar: başka şube id, arşiv, tekrar, geçersiz sayı/seçim, ondalık kritik stok, negatif/ondalık stok
const bad=[row(P("zz",{name:"Başka şube"})),row(products[3],{Marka:"Yeni marka"}),row(products[0]),row(products[0],{Marka:"X"}),row(products[1],{"Birim satış fiyatı (₺)":"abc"}),
 row(products[2],{"Ürün türü":"Uçak"}),row({...products[2],id:"a3"},{"Kritik Stok":"2,5"})];
r=planImport({headers:H,rows:bad},ctx());
const k=r.rows.map(x=>x.kind).join();t(k==="error,error,same,error,error,error,error"||k==="error,error,same,error,error,error,error","hata türleri "+k);
t(/bu şubede yok/.test(r.rows[0].error),"başka şube "+r.rows[0].error);t(/arşiv/.test(r.rows[1].error),"arşiv");
{const ar=planImport({headers:H,rows:[row(products[3])]},ctx()).rows[0];t(ar.kind==="same","arşivdeki ürün değiştirilmeden geri yüklenince Değişmeyen sayılmalı: "+ar.kind+" "+ar.error);}t(/birden çok kez/.test(r.rows[3].error),"tekrar satır");
t(/geçersiz sayı/.test(r.rows[4].error),"geçersiz sayı");t(/listede olmayan/.test(r.rows[5].error),"geçersiz seçim");
t(planImport({headers:H,rows:[row(products[0],{"Başlangıç / mevcut stok":"-3"})]},ctx()).rows[0].kind==="error","negatif stok");
t(planImport({headers:H,rows:[row(products[0],{"KDV oranı (%)":"150"})]},ctx()).rows[0].kind==="error","KDV 100 üstü");
// 4) Stok kodu / barkod çakışması (başka ürün + dosya içi)
r=planImport({headers:H,rows:[row(products[1],{"Stok kodu":"SKU-a1"}),row(products[1],{id:"","Stok kodu":"YENI-1",Ad:"Yeni A"}),row(products[0],{id:"","Stok kodu":"YENI-1",Ad:"Yeni B","Barkod kodu":""})]},ctx());
t(r.rows[0].kind==="error"&&/başka bir üründe/.test(r.rows[0].error),"başka ürünün stok kodu "+r.rows[0].error);
t(r.rows[2].kind==="error"&&/dosyada başka satırda/.test(r.rows[2].error),"dosya içi tekrar "+r.rows.map(x=>x.error));
// 5) Yeni ürün ve hizmet (id boş), varsayılanlar
r=planImport({headers:H,rows:[row(P("",{name:"Yeni Aşı",sku:"",category:"Aşı",price:"350",stock:"20",vat:"",taxMode:"",unit:"",track:"",min:""})),row(P("",{name:"Tırnak Kesimi",sku:"",category:"Hizmet",price:"150",stock:"7",track:"",unit:""}))]},ctx());
let n1=r.rows[0].next,n2=r.rows[1].next;
t(r.stats.add===2&&n1.stock==="20"&&n1.vat==="20"&&n1.taxMode==="KDV Dahil"&&n1.unit==="Adet"&&n1.track==="Evet","yeni ürün "+JSON.stringify(n1));
t(n2.track==="Hayır"&&n2.stock==="0"&&n2.unit==="Seans","yeni hizmet "+JSON.stringify(n2));
t(planImport({headers:H,rows:[row(P("",{name:"Yeni",sku:""}))]},ctx({addNew:false})).rows[0].kind==="error","ekleme kapalıyken yeni satır");
t(planImport({headers:H,rows:[row(P("",{name:"Fiyatsız",sku:"",price:""}))]},ctx()).rows[0].kind==="error","fiyatsız yeni ürün");
// 6) id sütunu olmadan: stok kodu, barkod, ad ile eşleşme; aynı adlı iki ürün ayırt edilemez
const H2=["Ad","Stok kodu","Barkod kodu","Birim satış fiyatı (₺)"];
r=planImport({headers:H2,rows:[["x","SKU-a2","","120"],["y","","869001","90"],["Muayene","","","300"],["Aynı Ad","","","5"]]},ctx());
t(r.rows[0].product?.id==="a2"&&r.rows[1].product?.id==="a1"&&r.rows[2].product?.id==="a3","sku/barkod/ad eşleşmesi "+r.rows.map(x=>x.product?.id));
t(r.rows[3].kind==="error"&&/birden çok ürün/.test(r.rows[3].error),"aynı adlı iki ürün "+r.rows[3].kind);
// 7) Boş hücre: varsayılan korur, seçenekle siler (zorunlu alanlar asla)
const pb={...products[1],brand:"Royal",family:"Kuru"};const ctxB=o=>({...ctx(o),products:[pb]});
t(planImport({headers:H,rows:[row(pb,{Marka:"","Birim satış fiyatı (₺)":""})]},ctxB()).rows[0].kind==="same","boş hücre korunmalı");
r=planImport({headers:H,rows:[row(pb,{Marka:"","Birim satış fiyatı (₺)":""})]},ctxB({clear:true}));
t(r.rows[0].next.brand===""&&r.rows[0].next.price==="100","silme seçeneği "+JSON.stringify(r.rows[0].changes));
// 8) Çevrilmiş başlıklar (İngilizce indirilen dosya) ve çevrilmiş seçim değerleri
const EN={"Ürün / hizmet adı":"Product / service name","Birim satış fiyatı (₺)":"Unit sale price (₺)","Ürün türü":"Product type","Mama":"Food","Stok kodu":"Stock code"};const tr=s=>EN[s]||s;
r=planImport({headers:["id","Product / service name","Stock code","Product type","Unit sale price (₺)"],rows:[["a2","Kedi Maması 2kg","SKU-a2","Food","130"]]},{...ctx(),tr});
t(r.rows[0].kind==="update"&&r.rows[0].next.price==="130"&&r.rows[0].next.category==="Mama","İngilizce başlık "+JSON.stringify(r.rows[0]));
// 9) Sütunsuz dosya reddedilir; sayfa seçimi
let threw=false;try{planImport({headers:["Foo","Bar"],rows:[["1","2"]]},ctx())}catch{threw=true}t(threw,"anlamsız dosya reddedilmeli");
t(pickSheet([{name:"Özet",headers:["Toplam"],rows:[]},{name:"Ürün ve Stok",headers:H,rows:[]}],fields)?.name==="Ürün ve Stok","sayfa seçimi");
t(parseNumber("1.250,50")===1250.5&&parseNumber("1,250.50")===1250.5&&parseNumber("₺ 7,5")===7.5&&parseNumber("")===null&&Number.isNaN(parseNumber("abc")),"sayı okuma");
// 10) Aynı ürün ikinci kez eklenmez: dosyada iki kez yazılan yeni ürün; eklendikten sonra aynı dosya tekrar yüklenirse güncelleme sayılır
r=planImport({headers:H,rows:[row(P("",{name:"Yeni Tasma",sku:""})),row(P("",{name:"yeni  tasma",sku:""}))]},ctx());
t(r.stats.add===1&&r.rows[1].kind==="error"&&/ikinci kez eklenmez/.test(r.rows[1].error),"dosyada çift yeni ürün "+JSON.stringify(r.stats));
const after=[...products,P("n1",{name:"Yeni Tasma",sku:"STK-N1"})];
r=planImport({headers:H,rows:[row(P("",{name:"Yeni Tasma",sku:""}))]},{...ctx(),products:after});
t(r.stats.add===0&&r.rows[0].product?.id==="n1","aynı dosya ikinci yüklemede yeniden eklememeli "+JSON.stringify(r.stats));
// 11) Son kullanma tarihi ve lot: tek partide güncellenir, çok partide not düşülür, tarih biçimleri
r=planImport({headers:H,rows:[row(products[0],{"Son kullanma":"30.06.2028","Seri / lot numarası":"LT-9"}),row(products[1],{"Son kullanma":"2029-01-01","Birim satış fiyatı (₺)":"111"})]},ctx());
t(r.rows[0].kind==="update"&&r.rows[0].lot?.expiry==="2028-06-30"&&r.rows[0].lot.batch==="LT-9"&&r.rows[0].lot.fromExpiry==="2027-05-31","tek parti SKT/lot "+JSON.stringify(r.rows[0].lot));
t(r.rows[1].kind==="update"&&!r.rows[1].lot&&r.rows[1].notes.length===1&&r.rows[1].next.price==="111","çok partili üründe not + diğer alan "+JSON.stringify(r.rows[1]));
t(planImport({headers:H,rows:[row(products[0],{"Son kullanma":"31.02.2028"})]},ctx()).rows[0].kind==="error","geçersiz tarih");
{// Eski sistemden gelen liste dışı türler ve ortak barkodlar (uydurma ürünler)
const ex=[P("k1",{name:"Deneme Tarak",category:"PET AKSESUAR",barcode:"111"}),P("k2",{name:"Deneme Top",category:"PET MALZEME",barcode:"111"}),P("k3",{name:"Deneme Şırınga",category:"SARF"})];
const c2={...ctx(),products:ex};
let q=planImport({headers:H,rows:ex.map(p=>row(p))},c2);
t(q.stats.same===3&&q.stats.error===0,"değişmeyen liste dışı tür ve ortak barkod hata vermemeli "+JSON.stringify(q.stats)+" "+q.rows.map(x=>x.error).join("|"));
q=planImport({headers:H,rows:[row(ex[0],{"Ürün türü":"PET MALZEME"}),row(ex[1],{"Ürün türü":"Uydurma Tür"}),row(ex[2],{"Ürün türü":"sarf","KDV oranı (%)":"10"})]},c2);
t(q.rows[0].kind==="update"&&q.rows[0].next.category==="PET MALZEME","şubede kullanılan türe geçiş");
t(q.rows[1].kind==="error"&&q.rows[1].product?.name==="Deneme Top","bilinmeyen tür hata + ad gösterimi");
t(q.rows[2].kind==="update"&&q.rows[2].next.category==="SARF"&&q.rows[2].changes.length===1,"büyük/küçük harf farkı değişiklik sayılmamalı "+JSON.stringify(q.rows[2].changes));
q=planImport({headers:H,rows:[row(ex[2],{"Barkod kodu":"111"})]},c2);
t(q.rows[0].kind==="error","başka ürünün barkoduna geçiş engellenmeli");
q=planImport({headers:H,rows:[["","Adsız Satır","","","Uydurma","","","","","5"]]},c2);
t(q.rows[0].kind==="error"&&q.rows[0].rawName==="Adsız Satır","yeni satır hatasında dosyadaki ad");}
t(parseDate("46477")==="2027-03-31"&&parseDate("1/2/2027")==="2027-02-01"&&parseDate("2027-3-5")==="2027-03-05"&&parseDate("")===""&&parseDate("abc")===null,"tarih okuma");
// 12) Stokta partisi olan ürünün takibi kapatılamaz
t(planImport({headers:H,rows:[row(products[0],{"Stok takibi":"Hayır"})]},ctx()).rows[0].kind==="error","partili ürün takibi kapatma");
t(planImport({headers:H,rows:[row(products[1],{"Stok takibi":"Hayır","Başlangıç / mevcut stok":"0"})]},{...ctx(),lotInfo:()=>({lots:1,live:0,expiry:""})}).rows[0].kind==="update","stoğu biten ürünün takibi kapatılabilmeli");
// 13) Büyük dosya: 5.000 ürün planı hızlı
const big=Array.from({length:5000},(_,i)=>P("b"+i,{name:"Toplu "+i,sku:"T-"+i}));const t0=Date.now();
r=planImport({headers:H,rows:big.map((p,i)=>row(p,{"Birim satış fiyatı (₺)":String(100+i%7)}))},{...ctx(),products:big});
t(r.stats.update+r.stats.same===5000&&r.stats.error===0&&Date.now()-t0<4000,"5000 satır "+JSON.stringify(r.stats)+" "+(Date.now()-t0)+"ms");
console.log(JSON.stringify({fails,u:r.stats.update}));';
file_put_contents($dir.'/t.mjs', $js);
$procs = [];
for ($i = 0; $i < 6; $i++) $procs[] = popen('node '.escapeshellarg($dir.'/t.mjs').' 2>&1', 'r');
$outs = [];
foreach ($procs as $p) { $outs[] = trim((string)stream_get_contents($p)); pclose($p); }
@unlink($dir.'/t.mjs'); @unlink($dir.'/product-import.mjs'); @rmdir($dir);
ok(count(array_unique($outs)) === 1, 'Eşzamanlı süreçler farklı sonuç verdi: '.implode(' || ', $outs));
$r = json_decode($outs[0], true);
ok(is_array($r), 'Plan çalışmadı: '.$outs[0]);
ok($r['fails'] === [], 'İçe aktarma planı hatalı: '.implode(' | ', $r['fails']));

// Yetki ve bağlantılar: yalnız bayi yöneticisi (vzTeamMgr), salt okunur / kısıtlı abonelikte kapalı.
ok(str_contains($app, 'function vzImportOk(){try{return vzTeamMgr()&&Ne!=="readonly"&&!S.subscriptionRestricted&&H("products")&&ne(S,Fe("products"),!0)}catch{return!1}}'), 'Yetki denetimi (yalnız bayi yöneticisi) yok');
ok(str_contains($app, 'if(e==="urun-ice-aktar")return vzImportOk();'), 'Sayfa yetkisi yok');
ok(str_contains($app, 'e==="products"&&vzImportOk()?R("Excel\'den içe aktar"'), 'Ürün listesinde içe aktar düğmesi yok');
ok(str_contains($app, 'if(t==="products"&&(De(a.sku)!==De(i?.sku||"")&&c("products","sku",a.sku)||De(a.barcode)!==De(i?.barcode||"")&&c("products","barcode",a.barcode)))throw Error("Bu stok veya barkod kodu şubede zaten kullanılıyor.")'), 'Ürün kaydında kod tekilliği: yeni/değişen kod denetlenmeli, kayıtta zaten olan ortak kod kaydı engellememeli');
ok(str_contains($app, 'async save(changes,action){if(!vzImportOk())throw Error('), 'Kayıtta yetki yeniden denetlenmiyor');
ok(str_contains($app, 'throw Error(We("Ürün başka bir yerde değişti; sayfayı yenileyip tekrar deneyin."))'), 'Kayıt öncesi çakışma denetimi yok');
ok(str_contains($app, 'import("./product-import.js?v=') && is_file($root.'/public/product-import.css'), 'İçe aktarma dosyaları bağlı değil');
// Stok sayımı ekranı ile aynı fonksiyon (vzCountOne) kullanılır: iki ayrı stok düzeltme kodu yok.
// Geri alma: içe aktarmayla eklenen ürün silinmez, yalnız sonradan değişmediyse arşive alınır.
ok(str_contains($app, 'undo.push({id,from:{},to:{},added:vzPiPick(rec)})') && str_contains($app, 'if(u.added){if(cur.archived!=="Evet"&&JSON.stringify(now)===JSON.stringify(u.added))'), 'Geri almada yeni eklenen ürünler arşive alınmıyor');
ok(substr_count($app, 'function vzCountOne(') === 1 && substr_count($app, 'vzCountOne(st,prod,') >= 2, 'Sayım farkı ortak fonksiyonla işlenmiyor');
// Kaydetme anında da kontrol: aynı ad/stok kodu/barkod başka yerde eklendiyse yeni ürün yazılmaz (ikinci kopya oluşmaz).
ok(str_contains($app, 'Y("products").some(x=>vzPiNorm(x[k])===v)||newKeys.has(k+":"+v)'), 'Kayıt anında mükerrer ürün denetimi yok');
ok(str_contains($app, 'if(li.lots>1||String(li.expiry||"")!==String(c.lot.fromExpiry||"")'), 'SKT/lot güncellemesinde çakışma denetimi yok');
ok(!str_contains($src, 'innerHTML'), 'Dosyadaki metin HTML olarak basılmamalı (XSS)');
ok((bool)preg_match('/rebuild\(\);[^\n]*\n\s*st\.error = msg;/', $src), 'Kayıt reddedilince hata mesajı önizleme yenilendikten sonra gösterilmeli (silinmemeli)');
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $l) {
    $d = json_decode((string)file_get_contents($root."/public/ui-copy/$l.json"), true);
    foreach (["Ürün ve Hizmetleri Excel'den Güncelle", "Excel'den içe aktar", 'Onaylıyorum, kayıtları güncelle', 'Bu sayfayı yalnız bayi yöneticisi kullanabilir.', 'Geri alındığında içe aktarmayla eklenen ve sonradan değiştirilmemiş ürünler silinmez, arşive alınır.'] as $k)
        ok(!empty($d[$k]), "Çeviri eksik ($l): $k");
}
echo "Excel içe aktarma: tamam ({$r['u']} satırlık toplu plan, 6 eşzamanlı süreç)\n";
