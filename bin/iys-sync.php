<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/autoload.php';

// İYS eşitlemesi: imzalı onay formlarındaki ticari ileti tercihlerini kuyruğa alır, İYS'ye bildirir, İYS'deki değişiklikleri
// (vatandaş retleri dahil) çeker. Cron satırı olmasa da CronGuard::runDailyJobs on dakikada bir başlatır; kilit tek süreç sağlar.
//   php bin/iys-sync.php
use VetNet\Cpanel\Database;
use VetNet\Cpanel\IysConsent;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$root = dirname(__DIR__);
foreach (glob($root.'/src/*.php') as $file) require_once $file;
try {
    $config = require getenv('VETNET_CPANEL_CONFIG') ?: $root.'/config.php';
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    VetNet\Cpanel\CronGuard::begin($db, 'iys-sync');
    $s = (new IysConsent($db, (string)($config['encryptionKey'] ?? '')))->pump(time());
    VetNet\Cpanel\CronGuard::finish('ok', $s['partners'].' bayi, '.$s['queued'].' kuyruğa, '.$s['sent'].' bildirildi, '.$s['rejected'].' reddedildi, '.$s['pulled'].' değişiklik');
} catch (Throwable $e) {
    VetNet\Cpanel\CronGuard::finish('error', mb_substr($e->getMessage(), 0, 200));
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
