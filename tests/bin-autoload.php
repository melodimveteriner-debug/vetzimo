<?php
declare(strict_types=1);
// Arka plan görevleri (cron, ServerTick, CronGuard) web isteğinin sınıf listesini görmez. Elle yazılmış require
// listesinde unutulan sınıf "Class VetNet\Cpanel\DemoSeed not found" ile otomatik mesajları durduruyordu.
// Bu test: (1) her bin betiği ortak yükleyiciyi alır, (2) her src sınıfı yalnız yükleyiciyle bulunur,
// (3) hatırlatma görevinin sınıf listesiyle DemoSeed / SmsCompliance / AddonPackages erişilir — 8 eşzamanlı süreçte.
$root = dirname(__DIR__);
$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail): void { echo ($c ? 'TAMAM ' : 'HATA  ').$m.PHP_EOL; if (!$c) $fail++; };

foreach (glob($root.'/bin/*.php') as $f) {
    $s = (string)file_get_contents($f);
    $ok(str_contains($s, "/src/autoload.php'"), 'ortak yükleyici: bin/'.basename($f));
    $ok(!preg_match("/(?<![_\\w])require \\\$root ?\\. ?'\\/src\\//", $s), 'src tekrar yüklemesine dayanıklı: bin/'.basename($f));
}
$ok(str_contains((string)file_get_contents($root.'/public/index.php'), "/src/autoload.php'"), 'ortak yükleyici: public/index.php');

$classes = [];
foreach (glob($root.'/src/*.php') as $f) {
    if (preg_match('/^namespace VetNet\\\\Cpanel;.*?^(?:final |abstract )?(?:class|interface|trait|enum) (\w+)/ms', (string)file_get_contents($f), $m) && $m[1] === basename($f, '.php')) $classes[] = $m[1];
}
$ok(count($classes) > 100, 'src sınıf sayısı: '.count($classes));

$src = (string)file_get_contents($root.'/bin/appointment-reminders.php');
preg_match("/foreach \\(\\[([^\\]]+)\\] as \\\$class\\)/", $src, $m);
$cronList = array_map(static fn ($x) => trim($x, " '"), explode(',', $m[1] ?? ''));
$ok(count($cronList) > 5, 'hatırlatma görevinin sınıf listesi okundu');

$run = static function (string $code) use ($root): array {
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    return [$p, $pipes];
};
$req = static fn (array $list): string => implode('', array_map(static fn ($c) => "require_once 'src/$c.php';", $list));
$probe = "echo (VetNet\\Cpanel\\DemoSeed::fakePhone('05550000000') ? 'D1' : 'D0'), class_exists('VetNet\\\\Cpanel\\\\SmsCompliance') ? ' S' : ' -', class_exists('VetNet\\\\Cpanel\\\\AddonPackages') ? ' A' : ' -';";

// Önce: yükleyicisiz eski durum hatayı gerçekten üretir (testin ölçtüğü şey gerçek).
[$p, $pipes] = $run($req($cronList).$probe);
$out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]); proc_close($p);
$ok(str_contains($out, 'DemoSeed" not found'), 'yükleyicisiz eski durum hatayı üretir');

// Sonra: aynı liste + ortak yükleyici, 8 eşzamanlı süreç.
$procs = [];
for ($i = 0; $i < 8; $i++) $procs[] = $run("require_once 'src/autoload.php';".$req($cronList).$probe);
$good = 0;
foreach ($procs as [$p, $pipes]) { $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); proc_close($p); if (preg_match('/\AD[01] S A\z/', trim($o)) && trim($e) === '') $good++; else echo $o.$e.PHP_EOL; }
$ok($good === 8, "8 eşzamanlı cron sürecinde DemoSeed/SmsCompliance/AddonPackages bulundu ($good/8)");

// Her src sınıfı yalnız yükleyiciyle, 4 parçada eşzamanlı.
$procs = [];
foreach (array_chunk($classes, (int)ceil(count($classes) / 4)) as $chunk) {
    $list = var_export(array_values($chunk), true);
    $procs[] = $run("require_once 'src/autoload.php'; \$m=[]; foreach ($list as \$c) { \$f='VetNet\\\\Cpanel\\\\'.\$c; if (!class_exists(\$f) && !interface_exists(\$f) && !trait_exists(\$f) && !enum_exists(\$f)) \$m[]=\$c; } echo \$m ? implode(',', \$m) : 'OK';");
}
$all = true;
foreach ($procs as [$p, $pipes]) { $o = trim(stream_get_contents($pipes[1])); $e = trim(stream_get_contents($pipes[2])); proc_close($p); if ($o !== 'OK' || $e !== '') { $all = false; echo $o.' '.$e.PHP_EOL; } }
$ok($all, 'tüm src sınıfları yalnız ortak yükleyiciyle yüklenir');

// Bilinmeyen / kötü adlar dosya yüklemez.
[$p, $pipes] = $run("require_once 'src/autoload.php'; var_export([class_exists('VetNet\\\\Cpanel\\\\Yok'), class_exists('Baska\\\\DemoSeed'), class_exists('VetNet\\\\Cpanel\\\\..\\\\x')]);");
$o = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]); proc_close($p);
$ok(str_replace([' ', "\n"], '', $o) === 'array(0=>false,1=>false,2=>false,)', 'bilinmeyen sınıf adı güvenle reddedilir');

echo $fail ? "BAŞARISIZ: $fail".PHP_EOL : 'GEÇTİ'.PHP_EOL;
exit($fail ? 1 : 0);
