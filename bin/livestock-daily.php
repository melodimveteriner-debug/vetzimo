<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/autoload.php';

// Büyükbaş günlük görevi (cron satırı olmasa da CronGuard::runDailyJobs günde bir kez 07:00-20:00 arasında başlatır):
//  1) Etkin rasyonu "depodan düş" işaretli grupların günlük yem tüketimi yem deposundan düşülür (dün + bugün; tekrar çalışırsa çift düşüm yok).
//  2) Çiftlik ekibine günde en çok bir kısa SMS: bugün biten arınmalar, tedavi dozları, 7 gün içindeki doğumlar, gebelik muayenesi.
//   php bin/livestock-daily.php          -> çalıştırır
//   php bin/livestock-daily.php --dry    -> yalnız yem düşümü yapılacak işletmeleri listeler
use VetNet\Cpanel\Database;
use VetNet\Cpanel\Livestock;
use VetNet\Cpanel\LivestockFarm;
use VetNet\Cpanel\LivestockFeed;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$root = dirname(__DIR__);
foreach (glob($root.'/src/*.php') as $file) require_once $file;
try {
    $config = require getenv('VETNET_CPANEL_CONFIG') ?: $root.'/config.php';
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    VetNet\Cpanel\CronGuard::begin($db, 'livestock-daily');
    VetNet\Cpanel\SmsProvider::configure($config);
    $lv = new Livestock($db);
    $lv->ensure();
    $feed = new LivestockFeed($db, $lv);
    $rows = $db->query("SELECT DISTINCT r.partner_id, r.farm_id FROM lv_ration r JOIN lv_farm f ON f.partner_id=r.partner_id AND f.id=r.farm_id WHERE r.status='aktif' AND r.deduct=1 AND f.archived=0 LIMIT 20000")->fetchAll(PDO::FETCH_ASSOC);
    $tz = new DateTimeZone(Livestock::TZ);
    $days = [(new DateTimeImmutable('yesterday', $tz))->format('Y-m-d'), (new DateTimeImmutable('today', $tz))->format('Y-m-d')];
    if (in_array('--dry', $argv, true)) {
        foreach ($rows as $r) fwrite(STDOUT, $r['partner_id'].' · '.$r['farm_id'].PHP_EOL);
        VetNet\Cpanel\CronGuard::finish();
        exit(0);
    }
    $moves = 0;
    foreach ($rows as $r) {
        foreach ($days as $d) {
            try { $db->beginTransaction(); $moves += $feed->autoDeduct((string)$r['partner_id'], (string)$r['farm_id'], $d); $db->commit(); }
            catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); error_log('VetZimo livestock-daily feed: '.$e->getMessage()); }
        }
    }
    $sms = (new LivestockFarm($db, $lv))->daily(time());
    fwrite(STDOUT, 'Yem düşümü: '.$moves.' hareket · Çiftlik bildirimi: '.($sms['sent'] ?? 0).' SMS'.PHP_EOL);
    try { (new VetNet\Cpanel\SmsProvider($db))->dispatch(time(), 300); } catch (Throwable) {}
    VetNet\Cpanel\CronGuard::finish();
    exit(0);
} catch (Throwable $error) {
    if (class_exists('VetNet\\Cpanel\\CronGuard')) VetNet\Cpanel\CronGuard::finish('error', mb_substr(get_class($error).': '.$error->getMessage(), 0, 240));
    fwrite(STDERR, 'VetZimo büyükbaş günlük görevi çalıştırılamadı ('.get_class($error).').'.PHP_EOL);
    exit(1);
}
