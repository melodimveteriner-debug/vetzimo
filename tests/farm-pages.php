<?php
declare(strict_types=1);
// Çiftlik saha uygulaması (/ciftlik) ve satış belgesi doğrulama (/belge-dogrula): dosya bağları ve sürüm etiketleri, satır içi
// betik / olay özniteliği yasağı (CSP script-src 'self'), oturum belirtecinin adreste sorgu olarak taşınmaması, sunucu yolunda
// güvenlik başlıkları + çeviri katmanı, 13 dilde temel ekran metinleri.
$root = dirname(__DIR__);
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, $m."\n"); exit(1); } }
foreach (['ciftlik.html', 'belge-dogrula.html'] as $page) {
    $h = (string)file_get_contents("$root/public/$page");
    ok($h !== '', "$page yok");
    ok(!preg_match('~<script(?![^>]*\bsrc=)[^>]*>~i', $h), "$page: satır içi betik var");
    ok(!preg_match('~\son[a-z]+\s*=~i', $h), "$page: olay özniteliği var");
    preg_match_all('~(?:href|src)="(/[^"?#]+)(\?v=[A-Za-z0-9]+)?"~', $h, $mm, PREG_SET_ORDER);
    ok(count($mm) >= 2, "$page: dosya bağı bulunamadı");
    foreach ($mm as $m) {
        ok(is_file("$root/public".$m[1]), "$page: {$m[1]} dosyası yok");
        if (preg_match('~\.(js|css)$~', $m[1])) ok(!empty($m[2]), "$page: {$m[1]} sürüm etiketi yok");
    }
}
foreach (['ciftlik.js', 'belge-dogrula.js'] as $js) {
    $s = (string)file_get_contents("$root/public/$js");
    ok(!preg_match('~\beval\s*\(|new\s+Function\s*\(~', $s), "$js: eval / Function kullanılıyor");
    ok(!preg_match('~[?&](session|token|pin)=~i', $s), "$js: gizli değer adres sorgusunda");
}
$cf = (string)file_get_contents("$root/public/ciftlik.js");
ok(str_contains($cf, 'X-Farm-Session'), 'ciftlik.js: oturum başlıkla gönderilmiyor');
ok(str_contains($cf, 'location.hash') || str_contains($cf, '#d='), 'ciftlik.js: davet # kısmından okunmuyor');
$idx = (string)file_get_contents("$root/public/index.php");
ok((bool)preg_match("~/ciftlik' \|\| \\\$path==='/belge-dogrula'.{0,900}Content-Security-Policy: default-src 'self'.{0,300}script-src 'self'.{0,400}UiLocale::page~s", $idx), 'index.php: çiftlik sayfalarında CSP / çeviri katmanı yok');
ok((bool)preg_match("~/api/belge-dogrula'.{0,300}throttle\(~s", $idx), 'index.php: belge doğrulama hız sınırı yok');
ok((bool)preg_match("~/api/ciftlik'.{0,2000}lv-farm-miss.{0,800}feature\(\\\$farmPkg,'livestock'\)~s", $idx), 'index.php: çiftlik API paket / hatalı belirteç denetimi yok');
$keys = ['Çiftlik', 'Kantarda {0}', 'Karma makinesi sırası · {0} baş', 'Rolünüz: {0}', 'Tümünü göster ({0})', 'Son eşitleme: {0}',
    'Başlık satırında "Küpe" sütunu bulunamadı veya veri yok.', '{0} dişi', '{0} erkek', 'En çok {0} satır.', 'baş/gün {0}',
    '{0} tarihine kadar sütü tanka katmayın.', 'Bir hayvana en çok {0} fotoğraf eklenebilir. Önce birini silin.'];
foreach (['en', 'de', 'es', 'fr', 'it', 'nl', 'pt', 'id', 'ru', 'zh', 'ja', 'ko', 'fa'] as $l) {
    $d = json_decode((string)file_get_contents("$root/public/ui-copy/$l.json"), true);
    ok(is_array($d), "$l.json okunamadı");
    $map = $d['text'] ?? $d['strings'] ?? $d;
    foreach ($keys as $k) {
        ok(isset($map[$k]) && trim((string)$map[$k]) !== '', "$l: '$k' çevirisi yok");
        preg_match_all('~\{\d\}~', $k, $a); preg_match_all('~\{\d\}~', (string)$map[$k], $b); sort($a[0]); sort($b[0]);
        ok($a[0] === $b[0], "$l: '$k' yer tutucuları uyuşmuyor");
    }
}
echo "çiftlik sayfaları: tamam\n";
