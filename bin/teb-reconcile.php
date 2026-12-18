<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/autoload.php';

// TEB Sanal POS mutabakatı: bankaya gidip tarayıcısı geri dönmeyen (sekme kapandı, bağlantı koptu) ya da teyit bekleyen
// kart denemelerini bankanın API'sinden sorar. Ödeme alınmışsa paket/kredi açılır, reddedildiyse deneme kapanır,
// aynı sipariş ikinci kez ödenmişse ikinci tahsilat iptal edilir. Bayilerin hasta sahibi TEB ödemeleri de burada sorulur. Cron satırı olmasa da CronGuard 3 dakikada bir başlatır.
//   php bin/teb-reconcile.php
use VetNet\Cpanel\Database;
use VetNet\Cpanel\SaasPayment;
use VetNet\Cpanel\TebPos;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$root = dirname(__DIR__);
foreach (glob($root.'/src/*.php') as $file) require_once $file;
try {
    $config = require getenv('VETNET_CPANEL_CONFIG') ?: $root.'/config.php';
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    VetNet\Cpanel\CronGuard::begin($db, 'teb-reconcile');
    $key = (string)($config['encryptionKey'] ?? '');
    $stats = (new TebPos($db, $key, $config))->settings()['clientId'] === '' ? [] : (new SaasPayment($db, $key, $config))->tebReconcile(time());
    fwrite(STDOUT, 'TEB mutabakatı: '.($stats ? json_encode($stats, JSON_UNESCAPED_UNICODE) : 'bekleyen deneme yok').PHP_EOL);
    // Hasta sahibi ödemeleri: bayilerin kendi TEB üye işyerleri (abonelik mutabakatından bağımsız; biri hata verse de diğeri çalışır).
    try {
        $owner = (new VetNet\Cpanel\OwnerPayment($db, $key, $config))->tebReconcile(time());
        fwrite(STDOUT, 'Hasta sahibi TEB mutabakatı: '.($owner ? json_encode($owner, JSON_UNESCAPED_UNICODE) : 'bekleyen ödeme yok').PHP_EOL);
    } catch (Throwable $ownerError) { fwrite(STDERR, 'Hasta sahibi TEB mutabakatı: '.get_class($ownerError).PHP_EOL); }
    VetNet\Cpanel\CronGuard::finish();
    exit(0);
} catch (Throwable $error) {
    if (class_exists('VetNet\\Cpanel\\CronGuard')) VetNet\Cpanel\CronGuard::finish('error', mb_substr(get_class($error), 0, 240));
    fwrite(STDERR, 'VetZimo TEB mutabakat görevi çalıştırılamadı ('.get_class($error).').'.PHP_EOL);
    exit(1);
}
