<?php
declare(strict_types=1);
// Büyükbaş 25 kabul testi raporu (docs/BUYUKBAS-KABUL-TESTLERI.md) kodla senkron mu:
// tabloda 1–25 eksiksiz, her satırdaki test dosyası var ve gösterilen hata iletisi o dosyada birebir geçiyor.
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$root=dirname(__DIR__);
$md=(string)file_get_contents($root.'/docs/BUYUKBAS-KABUL-TESTLERI.md');
preg_match_all('~^\|\s*(\d+)\s*\|[^|]+\|\s*(GEÇTİ|KISMİ)\s*\|\s*(tests/[a-z0-9-]+\.php)\s*\|\s*(.+?)\s*\|\s*$~mu',$md,$rows,PREG_SET_ORDER);
$nums=array_map(static fn($r)=>(int)$r[1],$rows);
ok($nums===range(1,25),'Kabul tablosu 1–25 eksiksiz değil: '.implode(',',$nums));
$cache=[];
foreach ($rows as [, $n, $st, $file, $msg]) {
  ok(is_file($root.'/'.$file),"#$n: test dosyası yok: $file");
  $cache[$file] ??= (string)file_get_contents($root.'/'.$file);
  ok(str_contains($cache[$file],"'".$msg."'") || str_contains($cache[$file],'"'.$msg.'"'),"#$n: ileti testte yok: $msg");
}
// Atıf yapılan testlerin kendisi regresyon kalkanında olmalı (yoksa rapor boşa doğrular).
$base=file($root.'/tests/regression-baseline.txt',FILE_IGNORE_NEW_LINES);
foreach (array_unique(array_map(static fn($r)=>basename($r[3],'.php'),$rows)) as $t) ok(in_array($t,$base,true),"Kalkanda değil: $t");
echo "livestock-acceptance: tamam (".count(array_filter($rows,fn($r)=>$r[2]==='GEÇTİ'))." geçti, ".count(array_filter($rows,fn($r)=>$r[2]==='KISMİ'))." kısmi)\n";
