<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/autoload.php';

use VetNet\Cpanel\AppointmentReminders;
use VetNet\Cpanel\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
$root = dirname(__DIR__);
foreach (['Database', 'WorkspaceRepository', 'DealerLogin', 'Totp', 'Notifications', 'AppointmentReminders', 'BulkClinicMessages', 'ClinicAccess', 'Commerce', 'ClinicRecords', 'OmniInbox', 'PhoneGateway', 'ClientPermit', 'SignDevice', 'PermitCampaign', 'SiteLegal', 'Pregnancy', 'AppHub', 'DailyNote'] as $class) {
    require_once $root . '/src/' . $class . '.php';
}
try {
    $config = require $root . '/config.php';
    $connections = $config['appointmentReminderConnections'] ?? [];
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    require_once dirname(__DIR__).'/src/CronGuard.php'; VetNet\Cpanel\CronGuard::begin($db,'appointment-reminders');
    // Günlük ekip notu: saati gelen kliniklerde personele anlık bildirim (sağlayıcı gerekmez).
    try { (new VetNet\Cpanel\DailyNote($db))->fanout(time()); } catch (Throwable $e) { fwrite(STDERR, 'Günlük ekip notu gönderilemedi.'.PHP_EOL); }
    // Abonelik hatırlatmaları, oturum temizliği, webhook ve İYS: ayrı cron satırı yoksa buradan başlar. Arka planda başlatılır ve
    // EN SONDA çağrılır: bu görevler ağda takılsa/uzasa bile randevu-aşı hatırlatmaları ve SMS kuyruğu her çalışmada önce işlenir.
    $daily = static function () use ($db, $root): void {
        try { VetNet\Cpanel\CronGuard::runDailyJobs($db, $root); } catch (Throwable $e) { fwrite(STDERR, 'Günlük görevler başlatılamadı ('.get_class($e).').'.PHP_EOL); }
    };
    // VetZimo SMS (Netgsm) ve merkez WhatsApp Business kuyruğu: pencereye giren hatırlatma/toplu mesajlar ve iletim raporları.
    VetNet\Cpanel\SmsProvider::configure($config);
    // Binlerce bayide kuyruk tek turda bitmeyebilir: her tur süre sınırlıdır (öncelik sırası 0 → 1 → 2 korunur), kalanı sonraki dakika.
    $sms = static function (float $seconds = 25) use ($db): void {
        try { $p = new VetNet\Cpanel\SmsProvider($db); $p->heal(time()); $p->dispatch(time(), 3000, $seconds); $p->reports(time()); }
        catch (Throwable $e) { fwrite(STDERR, 'VetZimo SMS kuyruğu gönderilemedi ('.get_class($e).').'.PHP_EOL); }
    };
    // KVKK onay kampanyası: SMS'i VetZimo'dan giden klinikte telefon eşitlemesi gelmez; açık kampanyalar burada ilerler.
    try { (new VetNet\Cpanel\PermitCampaign($db, (string)($config['origin'] ?? '')))->tickAll(time()); }
    catch (Throwable $e) { fwrite(STDERR, 'KVKK kampanyası ilerletilemedi ('.get_class($e).').'.PHP_EOL); }
    $sms();
    $pregnant = 0;
    try { $pregnant = (int)$db->query('SELECT COUNT(*) FROM clinic_pregnancy WHERE ended IS NULL')->fetchColumn(); } catch (PDOException) {}
    if ($connections === [] && $pregnant === 0 && (new VetNet\Cpanel\PhoneGateway($db))->routesAll() === []) { $daily(); exit(0); }
    $stats = (new AppointmentReminders($db))->run($connections, time(), new VetNet\Cpanel\Notifications($db,$config['encryptionKey'] ?? ''));
    (new VetNet\Cpanel\BulkClinicMessages($db,$config))->deliver();
    $sms(40);
    $daily();
    if ($stats['accepted'] || $stats['rejected'] || $stats['unknown']) {
        fwrite(STDOUT, json_encode($stats, JSON_THROW_ON_ERROR) . PHP_EOL);
    }
    exit($stats['rejected'] || $stats['unknown'] ? 1 : 0);
} catch (Throwable $error) {
    if (class_exists('VetNet\\Cpanel\\CronGuard')) VetNet\Cpanel\CronGuard::finish('error',isset($error)&&$error instanceof Throwable?mb_substr(get_class($error).': '.$error->getMessage(),0,240):null);
    fwrite(STDERR, 'VetZimo randevu hatırlatmaları çalıştırılamadı (' . get_class($error) . '). PHP cURL, bağlantı ayarları ve 019 numaralı SQL dosyasını kontrol edin.' . PHP_EOL);
    exit(1);
}
