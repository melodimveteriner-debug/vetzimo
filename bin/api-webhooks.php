<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/autoload.php';

// Açık API webhook kuyruğu: klinik değişikliklerinden olay üretir (yalnız tür + kayıt kimliği), imzalı olarak gönderir,
// başarısızları artan aralıklarla yeniden dener, eski kayıtları temizler. Cron satırı olmasa da CronGuard::runDailyJobs
// birkaç dakikada bir başlatır; kilit sayesinde aynı anda tek süreç çalışır.
//   php bin/api-webhooks.php
use VetNet\Cpanel\Database;
use VetNet\Cpanel\OpenApi;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$root = dirname(__DIR__);
foreach (glob($root.'/src/*.php') as $file) require_once $file;
try {
    $config = require getenv('VETNET_CPANEL_CONFIG') ?: $root.'/config.php';
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    VetNet\Cpanel\CronGuard::begin($db, 'api-webhooks');
    $stat = (new OpenApi($db, (string)($config['encryptionKey'] ?? '')))->pump(time());
    VetNet\Cpanel\CronGuard::finish('ok', $stat['queued'].' olay, '.$stat['sent'].' gönderildi, '.$stat['failed'].' başarısız');
} catch (Throwable $e) {
    VetNet\Cpanel\CronGuard::finish('error', mb_substr($e->getMessage(), 0, 200));
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
