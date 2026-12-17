<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/autoload.php';

// Günlük patron raporu e-postası: saati gelen (varsayılan 20:00) bayilere o günün Patron Ekranı özeti, şube şube.
// Cron satırı olmasa da CronGuard::runDailyJobs birkaç dakikada bir başlatır; görevin kilidi tek çalışmayı garanti eder.
//   php bin/boss-mail.php          -> gönderir
//   php bin/boss-mail.php --dry    -> yalnız sırası gelen bayi sayısını yazar
use VetNet\Cpanel\BossMail;
use VetNet\Cpanel\Database;
use VetNet\Cpanel\DeliveryNotice;
use VetNet\Cpanel\Notifications;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$root = dirname(__DIR__);
foreach (glob($root.'/src/*.php') as $file) require_once $file;
try {
    $config = require getenv('VETNET_CPANEL_CONFIG') ?: $root.'/config.php';
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    VetNet\Cpanel\CronGuard::begin($db, 'boss-mail');
    $mail = new BossMail($db);
    if (in_array('--dry', $argv, true)) {
        fwrite(STDOUT, 'Sırası gelen bayi: '.count($mail->due(time(), 2000)).PHP_EOL);
        VetNet\Cpanel\CronGuard::finish();
        exit(0);
    }
    $smtp = new Notifications($db, (string)($config['encryptionKey'] ?? ''));
    $delivery = new DeliveryNotice($db);
    $stats = $mail->run(static fn(string $partner): array => $delivery->clinicRecipient($smtp, $partner, ''), (string)($config['origin'] ?? ''), time(), 200.0, 400);
    fwrite(STDOUT, 'Patron raporu: '.$stats['sent'].' gönderildi, '.$stats['skipped'].' atlandı, '.$stats['failed'].' yeniden denenecek, '.$stats['left'].' sonraki çalışmaya kaldı'.PHP_EOL);
    VetNet\Cpanel\CronGuard::finish();
    exit(0);
} catch (Throwable $error) {
    if (class_exists('VetNet\\Cpanel\\CronGuard')) VetNet\Cpanel\CronGuard::finish('error', mb_substr(get_class($error).': '.$error->getMessage(), 0, 240));
    fwrite(STDERR, 'VetZimo patron raporu görevi çalıştırılamadı ('.get_class($error).').'.PHP_EOL);
    exit(1);
}
