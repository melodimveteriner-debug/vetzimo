<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use PDOException;

/**
 * Zamanlanmış görev koruması: aynı görev iki kez üst üste çalışmaz (veritabanı kilidi; birden çok sunucuda da geçerli),
 * her çalışma süresi ve sonucuyla kaydedilir. Merkez › Sistem sağlığı ekranı bu kayıtlardan "görev gecikti / hata verdi"
 * uyarısı üretir. Görev ölümcül hatayla dursa bile kapanış kaydı yazılır.
 */
final class CronGuard
{
    private static ?PDO $db = null;
    private static string $job = '';
    private static float $started = 0;
    private static bool $done = false;

    /** Kilit alınamazsa (önceki çalışma sürüyor) süreç sessizce çıkar. */
    public static function begin(PDO $db, string $job): void
    {
        $lock = $db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute(['vetzimo-cron-'.$job.'-'.substr(md5((string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 8)]);
        if ((int)$lock->fetchColumn() !== 1) exit(0);
        self::$db = $db; self::$job = $job; self::$started = microtime(true); self::$done = false;
        self::write('running', null);
        register_shutdown_function(static function (): void {
            if (self::$done || !self::$db) return;
            $error = error_get_last();
            $fatal = $error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true);
            self::finish($fatal ? 'error' : 'ok', $fatal ? 'Ölümcül hata: '.mb_substr((string)$error['message'], 0, 200) : null);
        });
    }

    /**
     * Günlük görevler cPanel'e ayrı cron satırı eklenmese de çalışsın: sık çalışan bir görev, son çalışması 22 saatten
     * eski olan günlük görevi (gönderim saatleri içindeyse) ayrı bir PHP süreci olarak bir kez başlatır. Görevin kendi
     * kilidi olduğundan cron satırı da eklenmişse iki kez çalışmaz.
     */
    public static function runDailyJobs(PDO $db, string $root, ?int $now = null): void
    {
        $now ??= time();
        $hour = (int)(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('G');
        $jobs = ['expire-access-records' => [0, 24], 'subscription-reminders' => [9, 20], 'staff-daily' => [9, 20], 'livestock-daily' => [7, 20]];
        if (!function_exists('proc_open')) return;
        $php = self::phpCli();
        foreach ($jobs as $job => [$from, $to]) {
            if ($hour < $from || $hour >= $to || !is_file($root.'/bin/'.$job.'.php')) continue;
            try {
                $q = $db->prepare('SELECT started_at FROM cron_heartbeat WHERE job=?'); $q->execute([$job]);
                if ($now - (int)$q->fetchColumn() < 22 * 3600) continue;
            } catch (PDOException) { continue; }
            self::spawn($php, $root, $job);
        }
        // Sık görevler (saat sınırı yok): API webhook kuyruğu birkaç dakikada bir; günlük patron raporu 5 dakikada bir sırası gelenleri gönderir; vade hatırlatmaları (fatura/alacak) 10 dakikada bir. Görevin kendi kilidi tek çalışmayı garanti eder.
        // TEB kart denemeleri: tarayıcısı bankadan dönmeyen ödemeler 3 dakikada bir bankadan sorulur (ödeme alındıysa paket açılır).
        foreach (['api-webhooks' => 240, 'iys-sync' => 600, 'boss-mail' => 300, 'due-reminders' => 600, 'teb-reconcile' => 180] as $job => $every) {
            if (!is_file($root.'/bin/'.$job.'.php')) continue;
            try {
                $q = $db->prepare('SELECT started_at FROM cron_heartbeat WHERE job=?'); $q->execute([$job]);
                if ($now - (int)$q->fetchColumn() < $every) continue;
            } catch (PDOException) { continue; }
            self::spawn($php, $root, $job);
        }
    }

    /**
     * Görevi arka planda başlatır ve BEKLEMEZ: çağıran görev (ör. hatırlatmalar) alt görev ağda takılsa ya da uzun sürse de
     * kendi işine devam eder ve kilidini bırakır. /bin/sh yoksa eski yöntemle (bitmesini bekleyerek) çalıştırır.
     */
    /**
     * Komut satırı PHP'si. Web sunucusunun PHP'si (php-fpm, lsphp, php-cgi) betik çalıştırmaya uygun değildir; cPanel'de aynı
     * sürümün komut satırı PHP'si PHP_BINDIR içindedir.
     */
    public static function phpCli(): string
    {
        $name = basename(PHP_BINARY);
        if (PHP_BINARY !== '' && preg_match('/\Aphp[0-9.]*\z/', $name)) return PHP_BINARY;
        foreach ([PHP_BINDIR.'/php', '/usr/local/bin/php', '/usr/bin/php'] as $cli) if (@is_executable($cli)) return $cli;
        return PHP_BINARY !== '' && !str_contains($name, 'cgi') && !str_contains($name, 'fpm') ? PHP_BINARY : 'php';
    }

    /** Görevi arka planda başlatır (beklemez). Başlatılamadıysa false (proc_open kapalı ya da süreç açılamadı). */
    public static function startJob(string $root, string $job): bool
    {
        if (!function_exists('proc_open') || !is_file($root.'/bin/'.$job.'.php')) return false;
        return self::spawn(self::phpCli(), $root, $job);
    }

    private static function spawn(string $php, string $root, string $job): bool
    {
        $script = $root.'/bin/'.$job.'.php';
        $io = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']];
        $cmd = is_executable('/bin/sh') ? ['/bin/sh', '-c', '"$0" "$1" </dev/null >/dev/null 2>&1 &', $php, $script] : [$php, $script];
        $p = @proc_open($cmd, $io, $pipes, $root);
        if (!is_resource($p)) return false;
        fclose($pipes[0]); proc_close($p);
        return true;
    }

    public static function finish(string $status = 'ok', ?string $detail = null): void
    {
        if (!self::$db || self::$done) return;
        self::$done = true;
        self::write($status, $detail);
    }

    /** @return list<array<string,mixed>> */
    public static function report(PDO $db): array
    {
        try {
            return $db->query('SELECT job, started_at, finished_at, seconds, status, runs, failures, last_error FROM cron_heartbeat ORDER BY job')->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) { return []; }
    }

    private static function write(string $status, ?string $detail): void
    {
        $db = self::$db; $now = time(); $seconds = round(microtime(true) - self::$started, 2);
        $sql = $status === 'running'
            ? 'INSERT INTO cron_heartbeat(job,started_at,status,runs) VALUES (?,?,?,1) ON DUPLICATE KEY UPDATE started_at=VALUES(started_at),status=VALUES(status),runs=runs+1'
            : 'UPDATE cron_heartbeat SET finished_at=?,seconds=?,status=?,failures=failures+?,last_error=COALESCE(?,last_error) WHERE job=?';
        $args = $status === 'running' ? [self::$job, $now, $status] : [$now, $seconds, $status, $status === 'ok' ? 0 : 1, $detail, self::$job];
        try {
            if ($db->inTransaction()) $db->rollBack();
            $db->prepare($sql)->execute($args);
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') return;
            try {
                $db->exec('CREATE TABLE IF NOT EXISTS cron_heartbeat (job VARCHAR(60) NOT NULL PRIMARY KEY, started_at INT UNSIGNED NOT NULL,
                    finished_at INT UNSIGNED NULL, seconds DECIMAL(10,2) NULL, status VARCHAR(12) NOT NULL, runs INT UNSIGNED NOT NULL DEFAULT 0,
                    failures INT UNSIGNED NOT NULL DEFAULT 0, last_error VARCHAR(255) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                $db->prepare($sql)->execute($args);
            } catch (PDOException) {}
        }
    }
}
