<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/autoload.php';

// Ekip profilleri günlük görevi: yarın doğum günü olan ekip üyeleri için bayi yöneticilerine kısa SMS ("Yarın Ayşe Yılmaz doğum günü.")
// ve biten ayın puan kapanışı. Cron satırı olmasa da CronGuard::runDailyJobs günde bir kez (09:00-20:00) başlatır.
//   php bin/staff-daily.php          -> gönderir
//   php bin/staff-daily.php --dry    -> yalnız yarın doğum günü olanları listeler
use VetNet\Cpanel\CenterContact;
use VetNet\Cpanel\Database;
use VetNet\Cpanel\StaffProfiles;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$root = dirname(__DIR__);
foreach (glob($root.'/src/*.php') as $file) require_once $file;
try {
    $config = require getenv('VETNET_CPANEL_CONFIG') ?: $root.'/config.php';
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    VetNet\Cpanel\CronGuard::begin($db, 'staff-daily');
    VetNet\Cpanel\SmsProvider::configure($config);
    $dry = in_array('--dry', $argv, true);
    $contact = new CenterContact($db, (string)($config['encryptionKey'] ?? ''));
    $staff = new StaffProfiles($db);
    if ($dry) {
        StaffProfiles::ensure($db);
        foreach ($db->query('SELECT DISTINCT partner_id FROM staff_profile')->fetchAll(PDO::FETCH_COLUMN) as $p)
            foreach ($staff->tomorrow((string)$p, time()) as $b) fwrite(STDOUT, $p.' · '.StaffProfiles::birthdayText($b['name']).PHP_EOL);
        VetNet\Cpanel\CronGuard::finish();
        exit(0);
    }
    $sent = $staff->daily(time(), static fn(string $phone, string $text, string $ref, int $now): array => $contact->send($phone, $text, $ref, $now, ['sms']));
    foreach ($sent as $s) fwrite(STDOUT, $s['text'].' · '.($s['channels'] ? implode(',', $s['channels']) : 'gönderim yok').PHP_EOL);
    try { (new VetNet\Cpanel\SmsProvider($db))->dispatch(time(), 300); } catch (Throwable) {}
    VetNet\Cpanel\CronGuard::finish();
    exit(0);
} catch (Throwable $error) {
    if (class_exists('VetNet\\Cpanel\\CronGuard')) VetNet\Cpanel\CronGuard::finish('error', mb_substr(get_class($error).': '.$error->getMessage(), 0, 240));
    fwrite(STDERR, 'VetZimo ekip profilleri günlük görevi çalıştırılamadı ('.get_class($error).').'.PHP_EOL);
    exit(1);
}
