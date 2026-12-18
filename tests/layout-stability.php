<?php
declare(strict_types=1);
// Sayfa açılırken kayma (CLS) olmasın: satış sitesi mobil başlık yeri, "Bir kliniğin günü" sahneleri, Farsça sayfaların
// sunucuda sağdan sola gelmesi, indirme sayfası kartları, yönetim paneli açılış kartı, klinik alt bilgisi ve büyükbaş halkası.
// Farsça/Türkçe dönüşüm aynı anda çalışan süreçlerde de aynı sonucu vermeli.
use VetNet\Cpanel\UiLocale;
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$root = dirname(__DIR__);
$sample = '<!doctype html><html lang="tr"><head><title>x</title></head><body><main class="lp home"><h1>VetZimo</h1></main></body></html>';

if (($argv[1] ?? '') === '--child') {
    ob_start();
    $out = UiLocale::page($sample, [], $argv[2]);
    ob_end_clean();
    echo sha1($out), ' ', (str_contains($out, 'dir="rtl"') ? 'rtl' : 'ltr'), "\n";
    exit(0);
}

// 1) Sunucu tarafı: Farsça <main class="lp"> baştan dir="rtl", Türkçe değil; ikinci kez eklenmez.
ob_start();
$fa = UiLocale::page($sample, [], 'fa');
$tr = UiLocale::page($sample, [], 'tr');
ob_end_clean();
ok(preg_match('~<main[^>]*class="lp home"[^>]*dir="rtl"~', $fa) === 1, 'Farsça açılış sayfası sunucuda dir="rtl" almalı');
ok(!str_contains($tr, 'dir="rtl"'), 'Türkçe sayfa sağdan sola olmamalı');
ok(substr_count($fa, 'dir="rtl"') === 1, 'dir="rtl" bir kez eklenmeli');

// 2) Eşzamanlı süreçler aynı çıktıyı versin.
$env = getenv();
$procs = []; $pipes = [];
foreach (['fa','tr','fa','tr','fa','tr'] as $i => $lang) $procs[$i] = [$lang, proc_open([PHP_BINARY, __FILE__, '--child', $lang], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes[$i], null, $env)];
foreach ($procs as $i => [$lang, $pr]) {
    $out = trim((string)stream_get_contents($pipes[$i][1])); $err = (string)stream_get_contents($pipes[$i][2]);
    ok(proc_close($pr) === 0, "süreç $i hata: $err");
    $want = sha1($lang === 'fa' ? $fa : $tr).' '.($lang === 'fa' ? 'rtl' : 'ltr');
    ok($out === $want, "süreç $i ($lang) farklı sonuç verdi: $out");
}

// 3) Satış sitesi başlığı ve açılış zaman çizelgesi (index.php içindeki başlık CSS'i).
$index = (string)file_get_contents($root.'/public/index.php');
ok(str_contains($index, '.header-inner .head-actions{min-width:6.6rem;min-height:44px'), 'Mobil başlıkta dil/tema düğmelerinin yeri ayrılmalı');
ok(str_contains($index, '.header-inner::after{content:"";order:1;flex-basis:100%'), 'Mobil başlık sabit iki satır olmalı');
ok(str_contains($index, '.lp-panel{grid-template-areas:"scene"}') && str_contains($index, '.lp-panel [data-scene].on{visibility:visible'), 'Zaman çizelgesi sahneleri aynı hücrede durmalı');
$locale = (string)file_get_contents($root.'/src/UiLocale.php');
ok(str_contains($locale, "if (\$locale==='fa')"), 'Farsça sağdan sola dönüşümü UiLocale::page içinde olmalı');

// 4) İndirme sayfası: QR kutusu yer tutar, kartlar öneri sıralaması bitince görünür (betik çalışmazsa da görünür).
$dlCss = (string)file_get_contents($root.'/public/market-downloads.css');
$dlJs = (string)file_get_contents($root.'/public/market-downloads.js');
ok(str_contains($dlCss, '.dl-qr>div{min-width:112px;min-height:112px}'), 'QR kutusu yer ayırmalı');
ok(str_contains($dlCss, '.dl-grid:not(.dl-ready){visibility:hidden;animation:dl-show 0s 1.2s forwards}'), 'İndirme kartları için yedek görünürlük olmalı');
ok(str_contains($dlJs, 'finally { $$(".dl-grid").forEach(grid => grid.classList.add("dl-ready")); }'), 'İndirme kartları her durumda görünür olmalı');
foreach (glob($root.'/public/market-pages/*.html') ?: [] as $f) {
    $h = (string)file_get_contents($f);
    if (str_contains($h, 'market-downloads.css')) ok(str_contains($h, 'market-downloads.css?v=5"') && str_contains($h, 'market-downloads.js?v=3"'), 'İndirme sayfası güncel sürümü yüklemeli: '.basename($f));
}

// 5) Yönetim paneli açılışı: "Yükleniyor" kartı görünmeden doğrudan son görünüm gelir.
$idHtml = (string)file_get_contents($root.'/public/identity-merkez-20261123-r65.html');
$idCss = (string)file_get_contents($root.'/public/identity-merkez-20261123-r65.css');
$idJs = (string)file_get_contents($root.'/public/identity-merkez-20261123-r65.js');
ok(str_contains($idCss, 'body:not(.id-ready)>main{visibility:hidden;animation:id-show 0s 1.5s forwards}'), 'Yönetim açılış kartı için yedekli gizleme olmalı');
ok(substr_count($idJs, 'document.body.classList.add("id-ready")') === 1, 'Yönetim açılışı hazır işaretini bir kez koymalı');
ok(str_contains($idCss, '@media(max-width:850px){.center-shell{align-content:start}}'), 'Telefonda yönetim menü satırı uzayıp kısalmamalı');
ok(preg_match('~identity-merkez-20261123-r65\.css\?v=(\d{8})-r(\d+)~', $idHtml, $icv)===1 && [(int)$icv[1],(int)$icv[2]]>=[20261214,82] && preg_match('~identity-merkez-20261123-r65\.js\?v=(\d{8})-r(\d+)~', $idHtml, $idv)===1 && [(int)$idv[1],(int)$idv[2]]>=[20261214,55], 'Yönetim sayfası güncel sürümleri yüklemeli');

// Giriş (/app) ve hasta sahibi portalı kabuğu da aynı korumaya sahip.
$ownHtml = (string)file_get_contents($root.'/public/identity.html');
$ownCss = (string)file_get_contents($root.'/public/identity.css');
$ownJs = (string)file_get_contents($root.'/public/identity.js');
ok(str_contains($ownCss, 'body:not(.id-ready)>main{visibility:hidden;animation:id-show 0s 1.5s forwards}'), 'Giriş/portal açılış kartı için yedekli gizleme olmalı');
ok(substr_count($ownJs, 'document.body.classList.add("id-ready")') === 1, 'Giriş/portal hazır işaretini bir kez koymalı');
ok(str_contains($ownHtml, 'identity.css?v=20261214-r71') && preg_match('~identity\.js\?v=(\d{8})-r(\d+)~', $ownHtml, $ojv)===1 && [(int)$ojv[1],(int)$ojv[2]]>=[20261214,136], 'Giriş sayfası güncel sürümleri yüklemeli');

// 6) Klinik uygulaması: alt bilgi zıplamaz; büyükbaş "Satışa uygun" halkası yerini baştan tutar.
$style = (string)file_get_contents($root.'/public/style.css');
$app = (string)file_get_contents($root.'/public/index.html');
ok(str_contains($style, '.workspace>#main{min-height:calc(100vh - 52px)}'), 'Klinik ana alanı en az bir ekran boyu yer tutmalı');
ok(preg_match('~style\.css\?v=\d{8}-r(\d+)~', $app, $sv)===1 && (int)$sv[1]>=111 && preg_match('~livestock\.css\?v=(\d+)~', $app, $lsv)===1 && (int)$lsv[1]>=23, 'Klinik sayfası güncel stil sürümlerini yüklemeli');
$lv = (string)file_get_contents($root.'/public/livestock.js');
$lvCss = (string)file_get_contents($root.'/public/livestock.css');
ok(str_contains($lv, 'class="lv-ring lv-ring-wait" data-lv-ring>') && !str_contains($lv, 'data-lv-ring hidden>'), 'Halka gizli değil, görünmez yer tutucu olarak başlamalı');
ok(str_contains($lv, 'ring.hidden = !total;') && str_contains($lv, 'ring.classList.remove("lv-ring-wait")'), 'Halka veri gelince görünmeli, hayvan yoksa yer bırakmamalı');
ok(str_contains($lvCss, '.lv-ring.lv-ring-wait,.lv-ring.lv-ring-wait .fg{visibility:hidden;animation:none}'), 'Halka yer tutucu stili olmalı');
ok(preg_match('/import\("\.\/livestock\.js\?v=(\d+)"\)/', (string)file_get_contents($root.'/public/app.js'), $lvv) === 1 && (int)$lvv[1] >= 21, 'Uygulama güncel büyükbaş betiğini yüklemeli');

// Üst menü alt listeleri (Ayarlar, Raporlar, Hastalar…) fareyle açıldığında da ekrana sığdırılmalı: sağdan taşmasın, altta kesilmesin.
$app = (string)file_get_contents($root.'/public/app.js');
ok(str_contains($app, '.top-menu .nav-group:hover>.subnav,.top-menu .nav-group:focus-within>.subnav'), 'Fareyle açılan üst menü ekrana sığdırılmıyor (Ayarlar menüsü sağdan taşar)');
ok(str_contains($app, 'document.addEventListener("mouseover",e=>{let g=e.target.closest&&e.target.closest(".top-menu .nav-group")'), 'Üst menü fareyle açılınca sığdırma çalışmıyor');
ok(str_contains($app, 'm.style.maxHeight=Math.floor(h-8-r.top)+"px";m.style.overflowY="auto"'), 'Uzun üst menü ekran altında kesiliyor (kaydırma yok)');
ok(substr_count($app, 'function vzClampMenus(') === 1, 'vzClampMenus birden fazla tanımlı');
// Çiftlik/sürü grup menüleri: açık menü sonraki kartların altında kalmasın; fareyle açılan menüyü tıklama kapatmasın.
ok(str_contains($lvCss, '.hz-menu{z-index:40}') && str_contains($lvCss, '.hz-grp:has(.hz-grp-btn[aria-expanded=true]){z-index:41}'), 'Büyükbaş grup menüsü alttaki kartların altında kalıyor (üst üste binme)');
foreach (['livestock-farm.js','livestock-herd.js'] as $gf) { $g = (string)file_get_contents($root.'/public/'.$gf); ok(str_contains($g, 'const open = hov || b.getAttribute("aria-expanded") !== "true"'), $gf.': fareyle açılan menü tıklayınca kapanıyor'); }
ok(str_contains($lvCss, '.hz-groups.cf-g6 .hz-grp .hz-menu,.hz-groups.cf-g6 .hz-grp:nth-child(3n) .hz-menu{left:0;right:0}'), 'Telefonda/tablette 3. ve 6. çiftlik menüsü sağa yaslanıp ekrandan taşıyor');
ok(str_contains($lv, 'import("./livestock-farm.js?v=4")'), 'Büyükbaş güncel çiftlik betiğini yüklemeli');
echo "yerleşim kararlılığı: tamam\n";
