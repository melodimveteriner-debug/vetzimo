<?php
// Klinik kabuğu: tarayıcı ?v= etiketli dosyaları 1 yıl önbellekte tutar. Başlatıcı (clinic-start.js) app.js sürümünü
// kendi içinde taşıdığı için başlatıcının etiketi, app.js etiketiyle aynı olmalı; yoksa güncellemeler tarayıcıya ulaşmaz.
$root = dirname(__DIR__).'/public/';
$html = file_get_contents($root.'index.html');
$start = file_get_contents($root.'clinic-start.js');
preg_match('~clinic-start\.js\?v=([A-Za-z0-9_-]+)~', $html, $a) || exit("index.html: clinic-start.js etiketi yok\n".(fwrite(STDERR, '') ? '' : ''));
preg_match('~app\.js\?v=([A-Za-z0-9_-]+)~', $start, $b) || exit("clinic-start.js: app.js etiketi yok\n");
if ($a[1] !== $b[1]) { fwrite(STDERR, "Sürüm uyuşmazlığı: index.html clinic-start.js?v={$a[1]} ama clinic-start.js içinde app.js?v={$b[1]}\n"); exit(1); }
if (preg_match('~app\.js\?v=([A-Za-z0-9_-]+)~', $html, $c) && $c[1] !== $b[1]) { fwrite(STDERR, "index.html app.js?v={$c[1]} ≠ {$b[1]}\n"); exit(1); }
// app.js'in içe aktardığı modüllerin etiketleri değişince içeriği de değişmiş olmalı: aynı etiketle iki farklı içerik bilinemez,
// bu nedenle yalnız başlatıcı zinciri denetlenir.
// Çeviri: ui-copy.js çeviri dosyasının sürümünü içinde taşır; UiLocale'deki ui-copy.js etiketi ile JSON etiketi ve
// ui-copy.js içindeki JSON etiketi aynı olmalı, yoksa eski ui-copy.js önbellekte kalıp eski çevirileri ister.
$loc = file_get_contents(dirname(__DIR__).'/src/UiLocale.php');
$uc = file_get_contents($root.'ui-copy.js');
preg_match('~ui-copy\.js\?v=([A-Za-z0-9_-]+)~', $loc, $u1); preg_match("~\.json\?v=([A-Za-z0-9_-]+)~", $loc, $u2); preg_match('~\.json\?v=([A-Za-z0-9_-]+)~', $uc, $u3);
if (!$u1 || !$u2 || !$u3 || $u1[1] !== $u2[1] || $u2[1] !== $u3[1]) { fwrite(STDERR, "Çeviri sürümleri uyuşmuyor: ui-copy.js?v=".($u1[1] ?? '?')." json?v=".($u2[1] ?? '?')." ui-copy.js içi ".($u3[1] ?? '?')."\n"); exit(1); }
echo "tamam\n";
