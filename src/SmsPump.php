<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;

/**
 * Otomatik gönderim pompası: zamanlanmış görev (cron) hiç çalışmasa, takılsa ya da gecikse de kliniğin otomatik mesajları
 * durmaz. Klinik uygulaması açık olduğu sürece (her oturum yaklaşık 45 sn'de bir sunucuya uğrar) yanıt gönderildikten sonra,
 * o bayi için dakikada en çok bir kez:
 *   1. KVKK onay kampanyasının sıradaki kişilerini kuyruğa alır (telefon eşitlemesi gelmeyen VetZimo SMS yolunda şarttır),
 *   2. toplu mesaj gönderimlerinde kuyruğa girmemiş kayıtları gönderim kuyruğuna taşır,
 *   3. randevu / aşı / doğum günü hatırlatmalarını (5 dakikada bir) kuyruğa alır,
 *   4. VetZimo SMS kuyruğunu gönderir.
 * Hepsi kaldığı yerden devam eder: her adımın kendi tekillik anahtarı (dispatch_key, source_ref, kampanya kaydı) olduğundan
 * aynı mesaj ikinci kez kuyruğa girmez; cron ile pompa aynı anda çalışsa da adımların veritabanı kilitleri tek süreç sağlar.
 * Telefon hattı ve VetZimo SMS yollarının ikisinde de çalışır (telefon yolunda mesaj telefona, VetZimo yolunda Netgsm'e gider).
 */
final class SmsPump
{
    public const EVERY = 60;            // bayi başına en sık çalışma (sn)
    public const REMINDERS_EVERY = 300; // hatırlatma taraması (büyük klinikte veri okur)
    private static bool $scheduled = false;
    private static bool $table = false;

    public function __construct(private readonly PDO $db, private readonly array $config = [], private readonly string $origin = '') {}

    /** İstek yanıtlandıktan sonra çalışacak işi kaydeder (kullanıcı beklemez). CLI'da çalışmaz (orada cron vardır). */
    public static function schedule(PDO $db, string $partner, array $config, string $origin): void
    {
        if (self::$scheduled || PHP_SAPI === 'cli' || $partner === '' || $partner === SmsProvider::CENTER_PARTNER) return;
        self::$scheduled = true;
        register_shutdown_function(static function () use ($db, $partner, $config, $origin): void {
            if (function_exists('litespeed_finish_request')) litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            ignore_user_abort(true);
            @set_time_limit(120);
            try { (new self($db, $config, $origin))->run($partner, time()); }
            catch (\Throwable $e) { error_log('VetZimo gönderim pompası: '.get_class($e)); }
        });
    }

    /** Tablonun tek tanımı (sunucu saati de bunu kullanır). */
    public static function table(PDO $db): void
    {
        if (self::$table) return;
        self::$table = true;
        $db->exec('CREATE TABLE IF NOT EXISTS clinic_send_pump (partner_id VARCHAR(80) NOT NULL PRIMARY KEY, last_run INT UNSIGNED NOT NULL DEFAULT 0,
            last_reminders INT UNSIGNED NOT NULL DEFAULT 0, last_result VARCHAR(255) NOT NULL DEFAULT \'\') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    /** Sırayı tek sürecin alması: son çalışma EVERY saniyeden eskiyse güncelleyen süreç kazanır. */
    private function claim(string $partner, int $now, string $col, int $every): bool
    {
        $this->db->prepare('INSERT IGNORE INTO clinic_send_pump (partner_id) VALUES (?)')->execute([$partner]);
        $u = $this->db->prepare("UPDATE clinic_send_pump SET $col=? WHERE partner_id=? AND $col<=?");
        $u->execute([$now, $partner, $now - $every]);
        return $u->rowCount() === 1;
    }

    /** @return array{ran:bool,campaign:int,bulk:bool,reminders:?array,sent:int} */
    public function run(string $partner, int $now, bool $force = false, bool $send = true): array
    {
        $out = ['ran' => false, 'campaign' => 0, 'bulk' => false, 'reminders' => null, 'sent' => 0];
        try { self::table($this->db); } catch (\PDOException) { return $out; }
        if (!$this->claim($partner, $now, 'last_run', $force ? 0 : self::EVERY)) return $out;
        $out['ran'] = true;
        $gw = new PhoneGateway($this->db);
        // Telefon/VetZimo yolu değiştiyse bekleyenler yeni yola geçer (iki yol seçilse de mesaj kaybolmaz).
        try { $gw->healQueue($partner, $now); } catch (\Throwable $e) { error_log('VetZimo pompa heal: '.get_class($e)); }
        try { $out['campaign'] = (new PermitCampaign($this->db, $this->origin))->tick($partner, $now); }
        catch (\Throwable $e) { error_log('VetZimo pompa kampanya: '.get_class($e)); }
        try {
            $q = $this->db->prepare("SELECT 1 FROM clinic_bulk_message WHERE partner_id=? AND status='queued' LIMIT 1");
            $q->execute([$partner]);
            if ($q->fetchColumn()) { (new BulkClinicMessages($this->db, $this->config))->deliver($partner); $out['bulk'] = true; }
        } catch (\Throwable $e) { if (!$e instanceof \PDOException) error_log('VetZimo pompa toplu: '.get_class($e)); }
        if ($this->claim($partner, $now, 'last_reminders', $force ? 0 : self::REMINDERS_EVERY)) {
            try {
                $connections = $this->config['appointmentReminderConnections'] ?? [];
                $notes = class_exists(Notifications::class) ? new Notifications($this->db, (string)($this->config['encryptionKey'] ?? '')) : null;
                $out['reminders'] = (new AppointmentReminders($this->db))->run($connections, $now, $notes, $partner);
            } catch (\Throwable $e) { error_log('VetZimo pompa hatırlatma: '.get_class($e)); }
        }
        try {
            $sp = new SmsProvider($this->db);
            // Sunucu taraması ($send=false) gönderimi tüm bayiler için bir kez, en sonda yapar.
            if ($send && $sp->ready()) $out['sent'] = $sp->dispatch($now, 150, 60);
        } catch (\Throwable $e) { error_log('VetZimo pompa gönderim: '.get_class($e)); }
        try {
            $this->db->prepare('UPDATE clinic_send_pump SET last_result=? WHERE partner_id=?')->execute([mb_substr(json_encode($out, JSON_UNESCAPED_UNICODE) ?: '', 0, 250), $partner]);
        } catch (\PDOException) {}
        return $out;
    }

    /** Durum ekranı: otomatik gönderimin en son ne zaman çalıştığı (pompa ve zamanlanmış görev). */
    public static function lastRun(PDO $db, string $partner): array
    {
        $pump = null; $cron = null;
        try { $q = $db->prepare('SELECT last_run FROM clinic_send_pump WHERE partner_id=?'); $q->execute([$partner]); $pump = ($v = (int)$q->fetchColumn()) ? $v : null; } catch (\PDOException) {}
        try { $cron = ($v = (int)$db->query("SELECT started_at FROM cron_heartbeat WHERE job='appointment-reminders'")->fetchColumn()) ? $v : null; } catch (\PDOException) {}
        return ['pump' => $pump, 'cron' => $cron];
    }
}
