<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Personel e-postası ve kişisel bildirim e-postaları.
 * - Bayi yöneticisi personelin e-postasını ekler/düzeltir (üyelik başına; kişi istemezse bildirim kapatılabilir).
 * - Kişiye özel olaylar (görev atandı, adına randevu/ameliyat açıldı) kuyruğa yazılır; yanıt kullanıcıya gittikten
 *   sonra aynı istekte gönderilir. Gönderilemeyen e-posta sonraki isteklerde en çok 5 kez yeniden denenir.
 * - Tablolar ilk kullanımda kendiliğinden oluşur (elle SQL gerekmez). Gönderim merkezi SMTP ayarıyla yapılır;
 *   SMTP kapalıysa kuyruk bekler, hiçbir işlem engellenmez.
 */
final class StaffMail
{
    private static bool $ready = false;
    private static bool $flushRegistered = false;
    private static ?array $flushArgs = null;
    private static string $key = '';

    /** Uygulama başında bir kez: gönderim için merkezi SMTP şifre çözme anahtarı. */
    public static function configure(string $encryptionKey): void { self::$key = $encryptionKey; }

    public function __construct(private readonly PDO $db) {}

    public function ensure(): void
    {
        if (self::$ready) return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS identity_member_contact (
            membership_id VARCHAR(80) NOT NULL PRIMARY KEY,
            email VARCHAR(254) NOT NULL DEFAULT '',
            notify TINYINT(1) NOT NULL DEFAULT 1,
            updated_at INT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        $this->db->exec("CREATE TABLE IF NOT EXISTS staff_mail_queue (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            dedupe CHAR(40) NOT NULL,
            partner_id VARCHAR(80) NOT NULL,
            membership_id VARCHAR(80) NOT NULL,
            email VARCHAR(254) NOT NULL,
            subject VARCHAR(200) NOT NULL,
            body TEXT NOT NULL,
            created_at INT UNSIGNED NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            sent_at INT UNSIGNED NULL,
            last_error VARCHAR(255) NULL,
            UNIQUE KEY staff_mail_dedupe (dedupe),
            KEY staff_mail_pending (sent_at, attempts, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        self::$ready = true;
    }

    /** @return array<string,array{email:string,notify:bool}> üyelik kimliğine göre */
    public function contacts(string $partner): array
    {
        $this->ensure();
        $q = $this->db->prepare("SELECT c.membership_id,c.email,c.notify FROM identity_member_contact c JOIN identity_membership m ON m.id=c.membership_id WHERE m.partner_id=?");
        $q->execute([$partner]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['membership_id']] = ['email' => (string)$r['email'], 'notify' => (bool)$r['notify']];
        return $out;
    }

    public function setContact(string $membership, string $email, bool $notify, int $now): void
    {
        $email = trim($email);
        if ($email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new RuntimeException('Geçerli bir e-posta adresi girin.', 422);
        $this->ensure();
        $this->db->prepare("INSERT INTO identity_member_contact(membership_id,email,notify,updated_at) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE email=VALUES(email),notify=VALUES(notify),updated_at=VALUES(updated_at)")
            ->execute([$membership, mb_strtolower($email, 'UTF-8'), $notify ? 1 : 0, $now]);
    }

    /**
     * Ada göre kişisel bildirim: bayideki aynı adlı etkin personel üyeliklerinden e-postası olan ve bildirimi açık
     * olanlara (aynı e-posta bir kez) kuyruğa yazar. $dedupe aynı olayın iki kez gitmesini önler.
     */
    public function queueForName(string $partner, string $name, string $subject, string $body, string $dedupe, int $now): int
    {
        $name = trim($name);
        if ($name === '' || $name === '@team') return 0;
        $this->ensure();
        $q = $this->db->prepare("SELECT m.id,m.role,c.email FROM identity_membership m JOIN identity_member_contact c ON c.membership_id=m.id
            WHERE m.partner_id=? AND m.status='active' AND m.role IN ('dealer','branch','staff') AND m.name=? AND c.notify=1 AND c.email<>''");
        $q->execute([$partner, $name]);
        $done = []; $count = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($done[$r['email']])) continue;
            // Bayi yöneticisi E-posta ayarlarında "Size atanan görev ve adınıza randevu" türünü kapattıysa e-posta gitmez
            // (uygulama bildirimi ve zil sürer).
            if ($r['role'] === 'dealer' && class_exists(ClinicMailPrefs::class) && (new ClinicMailPrefs($this->db))->decide($partner, 'personal', $now)[0] === 'off') continue;
            $done[$r['email']] = true;
            $ins = $this->db->prepare("INSERT IGNORE INTO staff_mail_queue(dedupe,partner_id,membership_id,email,subject,body,created_at) VALUES (?,?,?,?,?,?,?)");
            $ins->execute([sha1($dedupe.'|'.$r['email']), $partner, $r['id'], $r['email'], mb_substr($subject, 0, 200, 'UTF-8'), $body, $now]);
            $count += $ins->rowCount();
        }
        if ($count && self::$key !== '') $this->flushAfterResponse(self::$key);
        return $count;
    }

    /**
     * Ada göre kişisel uygulama bildirimi (telefon + zil): randevu kime atandıysa yalnız o kişinin üyeliğine.
     * E-posta adresi olmasa da gider; politika (Uygulama Yönetimi) ve kişisel sessize alma AppHub::notify'da uygulanır.
     */
    public function pushForName(string $partner, string $name, string $category, string $title, string $body, string $href, string $key, int $now, string $branch = ''): int
    {
        $name = trim($name);
        if ($name === '' || $name === '@team' || !class_exists(AppHub::class)) return 0;
        $q = $this->db->prepare("SELECT m.id,m.account_id,m.role,m.branch_id FROM identity_membership m JOIN identity_account a ON a.id=m.account_id AND a.blocked=0
            WHERE m.partner_id=? AND m.status='active' AND m.role IN ('dealer','branch','staff') AND m.name=?");
        $q->execute([$partner, $name]);
        $hub = new AppHub($this->db);
        $count = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Bayi yöneticisi ve o şubenin yöneticisi şubedeki tüm randevuları zaten genel bildirimle alır: aynı randevu iki kez çalmaz.
            if ($r['role'] === 'dealer' || ($r['role'] === 'branch' && ($branch === '' || $r['branch_id'] === $branch))) continue;
            try { $count += (int)$hub->notify((string)$r['account_id'], (string)$r['id'], (string)$r['role'], $category, $title, $body, $href, $key, $now); }
            catch (\PDOException $e) { if ($e->getCode() !== '42S02') throw $e; } // bildirim tablosu henüz yok (uygulama hiç kurulmamış)
        }
        return $count;
    }

    /** Yanıt istemciye gönderildikten sonra kuyruğu boşalt (kullanıcı beklemez). */
    public function flushAfterResponse(?string $encryptionKey = null): void
    {
        if ($encryptionKey !== null) self::$flushArgs = [$encryptionKey];
        if (self::$flushRegistered) return;
        self::$flushRegistered = true;
        $db = $this->db;
        register_shutdown_function(static function () use ($db): void {
            if (self::$flushArgs === null) return;
            if (function_exists('litespeed_finish_request')) litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try { (new self($db))->flush(self::$flushArgs[0], 20); } catch (\Throwable $e) { error_log('VetZimo staff mail: '.get_class($e)); }
        });
    }

    /** @return int gönderilen e-posta sayısı */
    public function flush(string $encryptionKey, int $limit = 20): int
    {
        $this->ensure();
        $notifications = new Notifications($this->db, $encryptionKey);
        if (!($notifications->settings()['smtpEnabled'] ?? false)) return 0;
        $lock = $this->db->prepare('SELECT GET_LOCK(?,0)'); $lock->execute(['vetzimo-staff-mail']);
        if ((int)$lock->fetchColumn() !== 1) return 0;
        $sent = 0;
        try {
            $q = $this->db->prepare("SELECT id,email,subject,body FROM staff_mail_queue WHERE sent_at IS NULL AND attempts<5 ORDER BY id LIMIT ".max(1, min(100, $limit)));
            $q->execute();
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
                try {
                    $notifications->send('smtp', $m['email'], $m['subject'], $m['body'], true);
                    $this->db->prepare('UPDATE staff_mail_queue SET sent_at=?,attempts=attempts+1,last_error=NULL WHERE id=?')->execute([time(), $m['id']]);
                    $sent++;
                } catch (\Throwable $e) {
                    $this->db->prepare('UPDATE staff_mail_queue SET attempts=attempts+1,last_error=? WHERE id=?')->execute([mb_substr($e->getMessage(), 0, 250, 'UTF-8'), $m['id']]);
                }
            }
            // 30 günden eski gönderilmiş kayıtlar temizlenir.
            $this->db->prepare('DELETE FROM staff_mail_queue WHERE sent_at IS NOT NULL AND sent_at<? LIMIT 500')->execute([time() - 30 * 86400]);
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute(['vetzimo-staff-mail']);
        }
        return $sent;
    }

    /** Kayıt sonrası: kişiye atanan görev ve adına açılan randevular için kişisel bildirim e-postası. */
    public function recordEvents(array $actor, object $original, object $next, string $clinicName, string $origin, int $now): void
    {
        $partner = (string)$actor['partner_id'];
        $by = trim((string)($actor['name'] ?? ''));
        $index = static function (object $state, string $type): array { $o = []; foreach ($state->$type ?? [] as $r) if (is_object($r) && isset($r->id)) $o[$r->id] = $r; return $o; };
        $patients = $index($next, 'patients');
        $queued = 0;
        $oldTasks = $index($original, 'tasks');
        foreach ($next->tasks ?? [] as $t) {
            if (!is_object($t) || $queued > 50) continue;
            $who = trim((string)($t->assignee ?? ''));
            $prior = $oldTasks[$t->id ?? ''] ?? null;
            if ($who === '' || $who === '@team' || $who === $by || ($prior && trim((string)($prior->assignee ?? '')) === $who)) continue;
            if (in_array($t->status ?? '', ['Tamamlandı', 'Arşiv'], true)) continue;
            $title = trim((string)($t->title ?? 'Görev'));
            $body = "Merhaba {$who},\n\n".($by !== '' ? "{$by} size" : 'Size')." bir görev atadı.\n\nGörev: {$title}\n"
                .(!empty($t->due) ? "Son tarih: {$t->due}\n" : '').(!empty($t->priority) && $t->priority !== 'Normal' ? "Öncelik: {$t->priority}\n" : '')
                .(!empty($t->notes) ? "\n".mb_substr((string)$t->notes, 0, 600, 'UTF-8')."\n" : '')
                ."\nGörevi açın: {$origin}/clinic#is-takibi\n\n{$clinicName}\nBu e-posta VetZimo kişisel bildirimidir.";
            $queued += $this->queueForName($partner, $who, "{$clinicName} · Size görev atandı: ".mb_substr($title, 0, 80, 'UTF-8'), $body, 'task:'.($t->id ?? '').':'.$who, $now);
        }
        $today = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
        $oldAppts = $index($original, 'appointments');
        foreach ($next->appointments ?? [] as $a) {
            if (!is_object($a) || $queued > 50) continue;
            $who = trim((string)($a->clinician ?? ''));
            $prior = $oldAppts[$a->id ?? ''] ?? null;
            if ($who === '' || $who === $by || (string)($a->date ?? '') < $today) continue;
            if (in_array($a->status ?? '', ['İptal', 'İptal Edildi', 'Tamamlandı', 'Gelmedi', 'Reddedildi'], true)) continue;
            if ($prior && trim((string)($prior->clinician ?? '')) === $who && ($prior->date ?? '') === ($a->date ?? '') && ($prior->time ?? '') === ($a->time ?? '')) continue;
            $pet = $patients[$a->patient ?? ''] ?? null;
            $when = trim(($a->date ?? '').' '.($a->time ?? '').(!empty($a->endTime) ? '–'.$a->endTime : ''));
            $what = trim((string)($a->service ?? 'Randevu'));
            $body = "Merhaba {$who},\n\nAdınıza ".($prior ? 'randevu güncellendi' : 'yeni randevu açıldı').".\n\nTarih: {$when}\nİşlem: {$what}\n"
                .($pet ? 'Hasta: '.($pet->name ?? '').(!empty($pet->species) ? ' ('.$pet->species.')' : '')."\n" : '')
                .(!empty($a->notes) ? 'Not: '.mb_substr((string)$a->notes, 0, 300, 'UTF-8')."\n" : '')
                ."\nTakvimi açın: {$origin}/clinic#appointments\n\n{$clinicName}\nBu e-posta VetZimo kişisel bildirimidir.";
            $queued += $this->queueForName($partner, $who, "{$clinicName} · ".($prior ? 'Randevu güncellendi' : 'Yeni randevu').": {$when}", $body,
                'appt:'.($a->id ?? '').':'.$who.':'.($a->date ?? '').' '.($a->time ?? ''), $now);
            // Aynı anda telefona/zile: yalnız randevunun atandığı kişiye (diğer personele başkasının randevusu gitmez).
            $this->pushForName($partner, $who, 'appointments', ($prior ? 'Randevunuz güncellendi' : 'Size yeni randevu').': '.$when,
                $what.($pet ? ' · '.($pet->name ?? '') : ''), '/clinic#record/appointments/'.rawurlencode((string)($a->id ?? '')),
                'appt-own:'.($a->id ?? '').':'.$who.':'.($a->date ?? '').' '.($a->time ?? ''), $now, (string)($a->branch ?? ''));
        }
    }
}
