<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/autoload.php';

// Vade hatırlatmaları: tedarikçi faturasının vadesine 24 saat kala ve vadesi geçince; senet / çek / ileri tarihli alacağın
// vadesi gelince ve geçince patrona (bayi yöneticisi) ve yetkili personele e-posta. Zil ve telefon bildirimi ClinicAlerts'ten gelir.
// Cron satırı olmasa da CronGuard::runDailyJobs 10 dakikada bir başlatır; görevin kilidi tek çalışmayı garanti eder.
//   php bin/due-reminders.php          -> gönderir
//   php bin/due-reminders.php --dry    -> yalnız sırası gelen kayıt sayısını yazar
use VetNet\Cpanel\Database;
use VetNet\Cpanel\DeliveryNotice;
use VetNet\Cpanel\DueBook;
use VetNet\Cpanel\Notifications;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$root = dirname(__DIR__);
foreach (glob($root.'/src/*.php') as $file) require_once $file;
try {
    $config = require getenv('VETNET_CPANEL_CONFIG') ?: $root.'/config.php';
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    VetNet\Cpanel\CronGuard::begin($db, 'due-reminders');
    $book = new DueBook($db);
    $book->ensure();
    $now = time();
    if (in_array('--dry', $argv, true)) {
        $q = $db->prepare("SELECT COUNT(*) FROM clinic_due WHERE status='open' AND ((notified_at=0 AND remind_at<=?) OR (overdue_notified_at=0 AND overdue_at<=?))");
        $q->execute([$now, $now]);
        fwrite(STDOUT, 'Sırası gelen vade kaydı: '.(int)$q->fetchColumn().PHP_EOL);
        VetNet\Cpanel\CronGuard::finish();
        exit(0);
    }
    $smtp = new Notifications($db, (string)($config['encryptionKey'] ?? ''));
    $delivery = new DeliveryNotice($db);
    $stats = $book->remind(static fn(string $partner): array => $delivery->clinicRecipient($smtp, $partner, ''), (string)($config['origin'] ?? ''), $now, 200.0);
    fwrite(STDOUT, 'Vade hatırlatması: '.$stats['items'].' kayıt, '.$stats['mails'].' e-posta, '.$stats['partners'].' bayi, '.$stats['skipped'].' saat dışında bekliyor'.PHP_EOL);
    VetNet\Cpanel\CronGuard::finish();
    exit(0);
} catch (Throwable $error) {
    if (class_exists('VetNet\\Cpanel\\CronGuard')) VetNet\Cpanel\CronGuard::finish('error', mb_substr(get_class($error).': '.$error->getMessage(), 0, 240));
    fwrite(STDERR, 'VetZimo vade hatırlatma görevi çalıştırılamadı ('.get_class($error).').'.PHP_EOL);
    exit(1);
}
