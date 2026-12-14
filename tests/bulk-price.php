<?php
declare(strict_types=1);
// Toplu Fiyat Güncelleme: girilen yüzde/tutar/sabit fiyat ve yuvarlama, kaydedilen fiyatı kuruşu kuruşuna doğru üretmeli.
// Türkçe sayı biçimleri (7,5 · 1.250,50) doğru okunmalı. Aynı anda başka yerde değişen ürün sessizce ezilmemeli:
// kayıt reddedilir, kullanıcıya "fiyatlar kaydedilmedi" denir ve önizleme güncel fiyatlarla yenilenir.
// Hesap 6 eşzamanlı süreçte aynı sonucu vermeli.
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "HATA: $m\n"); exit(1); } }
$root = dirname(__DIR__);
$src = (string)file_get_contents($root.'/public/bulk-price.js');
$app = (string)file_get_contents($root.'/public/app.js');

// Fiyat hesabı bulk-price.js içinden aynen alınır (kopya değil; kaynak değişirse test de onu sınar).
ok((bool)preg_match('~const parseMoney = v => \{.*?\n\};~s', $src, $pm), 'parseMoney bulunamadı');
ok((bool)preg_match('~function round\(value, mode\) \{.*?\n\}~s', $src, $rd), 'round bulunamadı');
ok((bool)preg_match('~const store = v => [^\n]+~', $src, $st), 'store bulunamadı');
$js = $pm[0]."\n".$rd[0]."\n".$st[0].'
const calc=(old,mode,amount,r)=>{const a=parseMoney(amount);let n=mode==="percent"?old*(1+a/100):mode==="add"?old+a:a;return store(round(Math.max(0,n),r));};
const cases=[[425,"percent","10","none","467.5"],[875,"add","-25","none","850"],[506,"set","350","none","350"],[265,"percent","7,5","1","285"],
 [423,"percent","10","90","465.9"],[841,"percent","12,5","none","946.13"],[491,"set","1.250,50","none","1250.5"],[234,"add","15","5","250"],
 [100,"percent","-100","none","0"],[50,"add","-80","none","0"],[99.99,"percent","0,5","0.5","100.5"],[1000,"percent","15","10","1150"],
 [333.33,"percent","3","none","343.33"],[10,"set","₺ 1.000","none","1000"]];
const bad=cases.filter(c=>calc(c[0],c[1],c[2],c[3])!==c[4]).map(c=>c.join(" ")+" => "+calc(c[0],c[1],c[2],c[3]));
const pr=[["1.250,50",1250.5],["7,5",7.5],["12.5",12.5],["1.000",1000],["abc",null],["",null],["-5",-5]].filter(([a,b])=>parseMoney(a)!==b).map(x=>x[0]);
console.log(JSON.stringify({bad,pr}));';
$file = tempnam(sys_get_temp_dir(), 'bp').'.cjs';
file_put_contents($file, $js);
$procs = [];
for ($i = 0; $i < 6; $i++) $procs[] = popen('node '.escapeshellarg($file).' 2>&1', 'r');
$outs = [];
foreach ($procs as $p) { $outs[] = trim((string)stream_get_contents($p)); pclose($p); }
@unlink($file);
ok(count(array_unique($outs)) === 1, 'Eşzamanlı süreçler farklı sonuç verdi: '.implode(' || ', $outs));
$r = json_decode($outs[0], true);
ok(is_array($r), 'Hesap çalışmadı: '.$outs[0]);
ok($r['bad'] === [], 'Yanlış fiyat hesabı: '.implode(' | ', $r['bad']));
ok($r['pr'] === [], 'Türkçe sayı okunamadı: '.implode(', ', $r['pr']));

// Kayıt yolu: her ürün kaydedilmeden önce başka yerde değişmiş mi diye bakılır; tümü tek kayıtta saklanır.
ok(str_contains($app, 'if(!prior||prior.price!==c.prior.price)throw Error(We("Ürün başka bir yerde değişti; sayfayı yenileyip tekrar deneyin."))'), 'Kaydetmeden önce değişiklik denetimi yok');
ok(str_contains($app, 'import("./bulk-price.js?v=2")'), 'Uygulama güncel toplu fiyat betiğini yüklemiyor');
ok(str_contains($app, 'if(/güncellendi|başka bir yerde değişti/.test(err?.message||"")){try{let q={since:Ja,revision:Ja};U=await vzAfterDelete(q);Ja=q.revision}catch{}}throw err}'), 'Çakışmadan sonra güncel kayıtlar çekilmiyor (önizleme eski fiyatta kalır)');
// Çakışmada açık uyarı + önizleme yenilenir, düğme kilitli kalmaz.
ok(str_contains($src, 'const conflict = e?.status === 409 || /Kayıt alanı güncellendi|başka bir yerde değişti/.test('), 'Eşzamanlı değişiklik ayırt edilmiyor');
ok(str_contains($src, '"Bu ürünlerden biri aynı anda başka bir yerde değiştirildi; fiyatlar kaydedilmedi. Önizleme güncel fiyatlarla yenilendi, lütfen tekrar onaylayın."'), 'Çakışma uyarısı yok');
ok((bool)preg_match('~api\.toast\(conflict \?.*?\);\s*state\.confirm = false;\s*draw\(\);~s', $src), 'Çakışmadan sonra önizleme yenilenmiyor');
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $l) {
    $d = json_decode((string)file_get_contents($root."/public/ui-copy/$l.json"), true);
    ok(!empty($d['Bu ürünlerden biri aynı anda başka bir yerde değiştirildi; fiyatlar kaydedilmedi. Önizleme güncel fiyatlarla yenilendi, lütfen tekrar onaylayın.']), "Çakışma uyarısı çevirisi eksik: $l");
}
echo "toplu fiyat: tamam\n";
