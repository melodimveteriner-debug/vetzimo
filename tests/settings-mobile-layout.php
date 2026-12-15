<?php
declare(strict_types=1);
// CF2: Ayarlar sayfası telefonda (320-430px) yatay taşmasın. Kök neden: .settings-content ve .settings-secondary ızgaralarının
// örtük tek sütunu içeriğe göre (402px) genişliyordu; 320px'te üst çubuk da 14px taşıyordu. Kurallar ve sürüm bağlantısı korunmalı.
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$root=dirname(__DIR__);
$css=(string)file_get_contents("$root/public/clinic-experience.css");
$flat=preg_replace('/\s+/','',$css);
ok(str_contains($flat,'.settings-content{min-width:0;display:grid;gap:12px;grid-template-columns:minmax(0,1fr)}'),'Ayarlar içerik ızgarası tek esnek sütun değil');
ok(str_contains($flat,'.settings-content.settings-secondary{grid-template-columns:minmax(0,1fr)}'),'İkincil ayarlar ızgarası taşabilir');
ok(str_contains($flat,'.settings-content.settings-secondary>*,.settings-content.theme-swatch{min-width:0}'),'Tema kartları küçülemiyor');
ok((bool)preg_match('/@media\(max-width:340px\)\{\.topbar\.header-brand\{flex:01auto;min-width:0;overflow:hidden\}/',$flat),'320px üst çubuk kuralı yok');
// Kural, sonradan gelen bir kuralla ezilmemeli: aynı seçicinin başka bir grid-template-columns tanımı olmamalı
ok(substr_count($flat,'.settings-content{')===1,'.settings-content birden çok kez tanımlanmış (çakışma)');
// Tarayıcı önbelleği: klinik sayfası CSS'i sürüm ekiyle yükler
$html=(string)file_get_contents("$root/public/index.html");
ok((bool)preg_match('#/clinic-experience\.css\?v=\d{8}-r\d+#',$html),'clinic-experience.css sürüm eki yok');
// Ayarlar düzeni 760px altında tek sütuna iner
ok(str_contains($flat,'@media(max-width:760px){.settings-layout{grid-template-columns:minmax(0,1fr)}'),'Ayarlar düzeni telefonda tek sütuna inmiyor');
echo "settings-mobile-layout: tamam (ızgara, ikincil ayarlar, tema kartları, 320px üst çubuk, sürüm eki)\n";
