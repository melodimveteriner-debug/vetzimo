<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;

/**
 * Sunucu saati: otomatik mesajların (aşı / randevu / doğum günü hatırlatmaları, toplu mesaj, KVKK kampanyası, VetZimo SMS
 * kuyruğu, iletim raporları) yürümesi HİÇBİR kliniğin bilgisayarına ya da açık tarayıcıya bağlı değildir.
 *
 * Sunucuya gelen herhangi bir istek (binlerce bayinin herhangi birinin uygulaması, telefon hattı uygulamalarının birkaç saniyelik
 * eşitlemesi, hasta sahibi paneli, klinik web siteleri, sağlayıcı geri bildirimleri) yanıtı gönderildikten sonra dakikada en çok
 * bir kez — tüm sunucuda tek bir istek kazanır — tüm bayilerin otomatik gönderim görevini (bin/appointment-reminders.php)
 * ayrı bir arka plan süreci olarak başlatır. Görevin veritabanı kilidi vardır: cPanel'e cron satırı da eklenmişse iki kez çalışmaz.
 *
 * Kendi kendini onarır: barındırma arka plan süreci başlatmaya izin vermiyorsa (proc_open kapalı, komut satırı PHP'si yok ya da
 * başlatılan süreç hiç çalışmadı) sunucu bunu bir sonraki dakikada fark eder ve aynı işi isteğin kendisinde, süre sınırıyla,
 * bayiler arasında sırayla (en uzun süredir işlenmeyen bayi önce) yapar; hiçbir bayi sırada unutulmaz.
 */
final class ServerTick
{
    public const EVERY = 60;          // tüm sunucuda en sık başlatma (sn)
    public const KEY = '__server';     // clinic_send_pump içindeki sunucu satırı
    public const INLINE_SECONDS = 40;  // yedek yolda isteğin ayırdığı en uzun süre
    private static bool $kicked = false;

    /** Her istekte çağrılır; işi yanıt gönderildikten sonra yapar (kullanıcı beklemez). */
    public static function kick(PDO $db, string $root, array $config, string $origin): void
    {
        if (self::$kicked || PHP_SAPI === 'cli') return;
        self::$kicked = true;
        register_shutdown_function(static function () use ($db, $root, $config, $origin): void {
            try {
                // Ucuz ön kapı: binlerce bayinin saniyede yüzlerce isteği aynı veritabanı satırına yazmasın. Bu sunucu son dakikada
                // denediyse veritabanına hiç gidilmez; kapıdan geçen birkaç istek arasında kazananı yine atomik veritabanı sırası belirler.
                $gate = sys_get_temp_dir().'/vetzimo-saat-'.substr(hash('sha256', $root), 0, 16);
                $seen = @filemtime($gate);
                if ($seen !== false && time() - $seen < self::EVERY) return;
                @touch($gate);
                if (!(new self($db, $root, $config, $origin))->claim(time())) return;
                if (function_exists('litespeed_finish_request')) litespeed_finish_request();
                elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                ignore_user_abort(true);
                @set_time_limit(self::INLINE_SECONDS + 30);
                (new self($db, $root, $config, $origin))->tick(time());
            } catch (\Throwable $e) { error_log('VetZimo sunucu saati: '.get_class($e)); }
        });
    }

    public function __construct(private readonly PDO $db, private readonly string $root, private readonly array $config = [], private readonly string $origin = '') {}

    /** Tüm sunucuda bu dakikanın sırası tek isteğe düşer (atomik güncelleme). */
    public function claim(int $now): bool
    {
        try {
            SmsPump::table($this->db);
            $this->db->prepare('INSERT IGNORE INTO clinic_send_pump (partner_id) VALUES (?)')->execute([self::KEY]);
            $u = $this->db->prepare('UPDATE clinic_send_pump SET last_run=? WHERE partner_id=? AND last_run<=?');
            $u->execute([$now, self::KEY, $now - self::EVERY]);
            return $u->rowCount() === 1;
        } catch (\PDOException) { return false; }
    }

    /** @return array{mode:string,partners:int,sent:int} */
    public function tick(int $now, ?bool $spawnAllowed = null): array
    {
        $state = $this->state();
        $job = $this->heartbeat();
        // Görev zaten çalışıyor ya da son dakika içinde çalıştı (cron satırı veya önceki başlatma): yapılacak iş yok.
        if ($job['status'] === 'running' && $now - $job['started'] < 15 * 60) return $this->note('running', 0, 0);
        if ($now - $job['started'] < self::EVERY) return $this->note('cron', 0, 0);
        // Önceki dakikada başlatılan süreç hiç çalışmadıysa (görevin kaydı başlatmadan eski) arka plan yolu bu sunucuda işlemiyor.
        $spawnWorks = !($state['spawned'] > 0 && $job['started'] < $state['spawned'] && $now - $state['spawned'] >= self::EVERY);
        if (($spawnAllowed ?? true) && ($spawnWorks || $now - $state['spawned'] >= 3600)) {
            if (CronGuard::startJob($this->root, 'appointment-reminders')) { $this->saveState(['spawned' => $now] + $state); return $this->note('spawn', 0, 0); }
        }
        return $this->inline($now);
    }

    /** Yedek yol: süre sınırlı, bayiler arasında sırayla (en uzun süredir işlenmeyen önce), sonunda tek bir gönderim turu. */
    public function inline(int $now, int $seconds = self::INLINE_SECONDS): array
    {
        $stop = microtime(true) + $seconds;
        $partners = 0; $sent = 0;
        $sp = new SmsProvider($this->db);
        try { $sp->heal($now); } catch (\Throwable $e) { error_log('VetZimo sunucu saati heal: '.get_class($e)); }
        foreach ($this->due($now) as $partner) {
            if (microtime(true) > $stop - 8) break;
            try { (new SmsPump($this->db, $this->config, $this->origin))->run($partner, $now, false, false); $partners++; }
            catch (\Throwable $e) { error_log('VetZimo sunucu saati bayi: '.get_class($e)); }
        }
        try {
            if ($sp->ready()) { $sent = $sp->dispatch($now, 1000, max(3.0, $stop - microtime(true))); $sp->reports($now); }
        } catch (\Throwable $e) { error_log('VetZimo sunucu saati gönderim: '.get_class($e)); }
        return $this->note('inline', $partners, $sent);
    }

    /** Otomatik gönderimi olabilecek bayiler; en uzun süredir işlenmeyen önce (sırada kimse unutulmaz). */
    public function due(int $now): array
    {
        $ids = [];
        $sql = [
            'SELECT partner_id FROM phone_gateway',
            "SELECT partner_id FROM clinic_addon_ledger WHERE kind='".AddonPackages::VSMS."' GROUP BY partner_id HAVING SUM(delta)>0",
            "SELECT DISTINCT partner_id FROM clinic_bulk_message WHERE status='queued'",
            "SELECT DISTINCT partner_id FROM phone_outbox WHERE status='queued' AND via<>''",
        ];
        foreach ($sql as $q) { try { array_push($ids, ...$this->db->query($q)->fetchAll(PDO::FETCH_COLUMN)); } catch (\PDOException) {} }
        $ids = array_values(array_diff(array_unique(array_map('strval', $ids)), [SmsProvider::CENTER_PARTNER, self::KEY, '']));
        if (!$ids) return [];
        $last = [];
        try { foreach ($this->db->query('SELECT partner_id,last_run FROM clinic_send_pump')->fetchAll(PDO::FETCH_KEY_PAIR) as $p => $t) $last[(string)$p] = (int)$t; }
        catch (\PDOException) {}
        // Dakika içinde zaten işlenen bayi (kendi uygulaması açık) atlanır; kalanlar en eski işlenme zamanına göre.
        $ids = array_values(array_filter($ids, static fn($p) => $now - ($last[$p] ?? 0) >= SmsPump::EVERY));
        usort($ids, static fn($a, $b) => ($last[$a] ?? 0) <=> ($last[$b] ?? 0) ?: strcmp($a, $b));
        return $ids;
    }

    /** @return array{status:string,started:int} */
    private function heartbeat(): array
    {
        try {
            $q = $this->db->prepare('SELECT status,started_at FROM cron_heartbeat WHERE job=?'); $q->execute(['appointment-reminders']);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            return ['status' => (string)($r['status'] ?? ''), 'started' => (int)($r['started_at'] ?? 0)];
        } catch (\PDOException) { return ['status' => '', 'started' => 0]; }
    }

    private function state(): array
    {
        try {
            $q = $this->db->prepare('SELECT last_result FROM clinic_send_pump WHERE partner_id=?'); $q->execute([self::KEY]);
            $s = json_decode((string)$q->fetchColumn(), true);
        } catch (\PDOException) { $s = null; }
        return ['spawned' => (int)($s['spawned'] ?? 0), 'mode' => (string)($s['mode'] ?? '')];
    }

    private function saveState(array $s): void
    {
        try { $this->db->prepare('UPDATE clinic_send_pump SET last_result=? WHERE partner_id=?')->execute([json_encode($s), self::KEY]); } catch (\PDOException) {}
    }

    private function note(string $mode, int $partners, int $sent): array
    {
        $this->saveState(['mode' => $mode] + $this->state());
        return ['mode' => $mode, 'partners' => $partners, 'sent' => $sent];
    }

    /** Merkez sistem sağlığı: sunucu saatinin son çalışması ve hangi yolla çalıştığı. */
    public static function status(PDO $db): array
    {
        try {
            $q = $db->prepare('SELECT last_run,last_result FROM clinic_send_pump WHERE partner_id=?'); $q->execute([self::KEY]);
            $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\PDOException) { $r = []; }
        $s = json_decode((string)($r['last_result'] ?? ''), true) ?: [];
        return ['lastRun' => (int)($r['last_run'] ?? 0), 'mode' => (string)($s['mode'] ?? ''), 'spawned' => (int)($s['spawned'] ?? 0)];
    }
}
