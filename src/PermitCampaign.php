<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * KVKK ve iletişim onayı kampanyası: onayı olmayan tüm hasta sahiplerine, düzenlenebilir şablonla, günde en çok
 * belirlenen sayıda SMS (ve seçiliyse WhatsApp) gönderir. Mesajlar Telefon Bağlantısı kuyruğuna toplu öncelikle (2)
 * girer; cihaz onları ayarlanan aralıklarla tek tek gönderir, onam ve onay formu SMS'leri (öncelik 0) her zaman önce gider.
 *
 * Veritabanı ve disk tasarrufu: gönderimde yalnız küçük bir kayıt (müşteri, telefon, bağlantı özeti) tutulur; 10-20 KB'lık
 * onay belgesi ancak hasta sahibi bağlantıyı açtığında oluşturulur (materialize). Tablolar ilk kullanımda kurulur.
 */
final class PermitCampaign
{
    public const DEFAULT_TEMPLATE = "{klinik} · Tel: {klinik_telefon}\nSayın {sahip}, SMS ile bilgilendirme almak ve hasta bilgilerinizi (aşı, randevu, kayıtlar) görmek istiyorsanız KVKK ve iletişim onayınızı bu bağlantıdan verebilirsiniz: {link}";
    public const LINK_TTL = 30 * 86400;
    private const FIELDS = ['klinik', 'klinik_telefon', 'sahip', 'link'];

    public function __construct(private readonly PDO $db, private readonly string $origin = '') {}

    private function tables(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_permit_campaign (
            partner_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            active tinyint(1) NOT NULL DEFAULT 0,
            sms tinyint(1) NOT NULL DEFAULT 1,
            whatsapp tinyint(1) NOT NULL DEFAULT 0,
            daily_limit smallint unsigned NOT NULL DEFAULT 100,
            template varchar(1000) NOT NULL,
            started_at int unsigned NULL,
            updated_at int unsigned NOT NULL,
            updated_by varchar(120) NOT NULL DEFAULT '',
            last_run int unsigned NOT NULL DEFAULT 0,
            last_error varchar(255) NOT NULL DEFAULT '',
            PRIMARY KEY (partner_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_permit_campaign_log (
            partner_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            client_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            phone varchar(20) CHARACTER SET ascii NOT NULL,
            token_hash char(64) CHARACTER SET ascii NOT NULL,
            channels varchar(20) CHARACTER SET ascii NOT NULL DEFAULT '',
            permit_id char(32) CHARACTER SET ascii NULL,
            sent_at int unsigned NOT NULL,
            PRIMARY KEY (partner_id,client_id),
            UNIQUE KEY permit_campaign_token (token_hash),
            KEY permit_campaign_day (partner_id,sent_at),
            KEY permit_campaign_phone (partner_id,phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function run(callable $fn): mixed
    {
        try { return $fn(); }
        catch (\PDOException $e) { if ($e->getCode() !== '42S02') throw $e; $this->tables(); return $fn(); }
    }

    private static function guard(array $actor, bool $write): void
    {
        if (($actor['role'] ?? '') !== 'dealer') throw new RuntimeException('KVKK onay kampanyasını yalnız klinik yöneticisi yönetebilir.', 403);
        if ($write && !ClinicAccess::allowed($actor, 'messages', true)) throw new RuntimeException('Mesaj gönderim yetkisi gerekli.', 403);
    }

    private function settings(string $partner): array
    {
        $row = $this->run(function () use ($partner) {
            $q = $this->db->prepare('SELECT * FROM clinic_permit_campaign WHERE partner_id=?');
            $q->execute([$partner]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
        return $row ?: ['partner_id' => $partner, 'active' => 0, 'sms' => 1, 'whatsapp' => 0, 'daily_limit' => 100, 'template' => self::DEFAULT_TEMPLATE,
            'started_at' => null, 'updated_at' => 0, 'updated_by' => '', 'last_run' => 0, 'last_error' => ''];
    }

    private static function dayStart(int $now): int
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->setTime(0, 0)->getTimestamp();
    }

    /** Onayı olmayan, telefonu geçerli, daha önce kampanyadan mesaj almamış müşteriler (aynı telefona tek mesaj). */
    private function candidates(string $partner, object $state, int $now, int $limit): array
    {
        $done = $this->db->prepare("SELECT DISTINCT client_id FROM clinic_client_permit WHERE partner_id=? AND (status IN ('signed','declined') OR (status='pending' AND expires_at>?))");
        $done->execute([$partner, $now]);
        $skip = array_fill_keys($done->fetchAll(PDO::FETCH_COLUMN), true);
        $log = $this->run(function () use ($partner) {
            $q = $this->db->prepare('SELECT client_id,phone FROM clinic_permit_campaign_log WHERE partner_id=?');
            $q->execute([$partner]);
            return $q->fetchAll(PDO::FETCH_KEY_PAIR);
        });
        $skip += array_fill_keys(array_keys($log), true);
        $phones = array_fill_keys(array_values($log), true);
        $out = []; $stats = ['total' => 0, 'noPhone' => 0, 'eligible' => 0];
        foreach ($state->clients ?? [] as $c) {
            if (!is_object($c) || !is_string($c->id ?? null)) continue;
            $stats['total']++;
            $phone = DealerLogin::normalizePhone((string)($c->phone ?? ''));
            if ($phone === '') { $stats['noPhone']++; continue; }
            if (isset($skip[$c->id]) || isset($phones[$phone]) || !ClinicAccess::branch($state, (string)($c->branch ?? ''))) continue;
            $phones[$phone] = true;
            $stats['eligible']++;
            if (count($out) < $limit) $out[] = [$c, $phone];
        }
        return [$out, $stats];
    }

    private static function state(PDO $db, string $partner): object
    {
        return (new WorkspaceRepository($db))->only('partner:'.$partner, ['clients']) ?? (object)[];
    }

    public function get(array $actor, int $now): array
    {
        self::guard($actor, false);
        $s = $this->settings($actor['partner_id']);
        $state = self::state($this->db, $actor['partner_id']);
        [, $stats] = $this->candidates($actor['partner_id'], $state, $now, 0);
        [$today, $total, $signed] = $this->run(function () use ($actor, $now) {
            $q = $this->db->prepare('SELECT SUM(sent_at>=?),COUNT(*),SUM(permit_id IS NOT NULL) FROM clinic_permit_campaign_log WHERE partner_id=?');
            $q->execute([self::dayStart($now), $actor['partner_id']]);
            return array_map('intval', $q->fetch(PDO::FETCH_NUM) ?: [0, 0, 0]);
        });
        $a = $this->db->prepare("SELECT COUNT(DISTINCT p.client_id) FROM clinic_client_permit p JOIN clinic_permit_campaign_log l ON l.partner_id=p.partner_id AND l.permit_id=p.id WHERE p.partner_id=? AND p.status='signed'");
        try { $a->execute([$actor['partner_id']]); $answered = (int)$a->fetchColumn(); } catch (\PDOException) { $answered = 0; }
        $gw = new PhoneGateway($this->db);
        $gs = $gw->settings($actor['partner_id']);
        return ['settings' => ['active' => (bool)$s['active'], 'sms' => (bool)$s['sms'], 'whatsapp' => (bool)$s['whatsapp'], 'dailyLimit' => (int)$s['daily_limit'],
                'template' => $s['template'], 'startedAt' => $s['started_at'] === null ? null : (int)$s['started_at'], 'updatedBy' => $s['updated_by'], 'lastError' => $s['last_error']],
            'defaultTemplate' => self::DEFAULT_TEMPLATE, 'fields' => self::FIELDS, 'clinic' => $this->clinicInfo($actor['partner_id'], $state),
            'sampleLink' => ClientPermit::shortUrl($this->origin, 'Ab3dE6gH9k'),
            'routes' => ['sms' => (bool)$gw->route($actor['partner_id'], 'sms'), 'whatsapp' => $gw->route($actor['partner_id'], 'whatsapp')],
            'gateway' => ['smsPerDay' => (int)($gs['smsPerDay'] ?? 0), 'smsInterval' => (int)($gs['smsInterval'] ?? 0), 'sendStart' => (string)($gs['sendStart'] ?? ''), 'sendHours' => (int)($gs['sendHours'] ?? 0)],
            'stats' => $stats + ['sentToday' => $today, 'sentTotal' => $total, 'opened' => $signed, 'signed' => $answered]];
    }

    public function save(array $actor, object $input, int $now): array
    {
        self::guard($actor, true);
        $template = is_string($input->template ?? null) ? trim(str_replace("\r", '', $input->template)) : '';
        if ($template === '') $template = self::DEFAULT_TEMPLATE;
        if (mb_strlen($template) > 900) throw new RuntimeException('Şablon en çok 900 karakter olabilir.', 422);
        if (!str_contains($template, '{link}')) throw new RuntimeException('Şablonda onay bağlantısı için {link} alanı bulunmalı.', 422);
        preg_match_all('/\{([^{}]*)\}/u', $template, $m);
        foreach ($m[1] as $f) if (!in_array($f, self::FIELDS, true)) throw new RuntimeException('Şablonda tanımsız alan: {'.$f.'}. Kullanılabilir: {klinik}, {klinik_telefon}, {sahip}, {link}.', 422);
        $limit = (int)($input->dailyLimit ?? 0);
        if ($limit < 1 || $limit > 2000) throw new RuntimeException('Günlük gönderim sayısı 1 ile 2000 arasında olmalı.', 422);
        $sms = ($input->sms ?? false) === true; $wa = ($input->whatsapp ?? false) === true;
        if (!$sms && !$wa) throw new RuntimeException('En az bir kanal (SMS veya WhatsApp) seçin.', 422);
        $active = ($input->active ?? false) === true;
        if ($active) {
            $gw = new PhoneGateway($this->db);
            if (($sms && !$gw->route($actor['partner_id'], 'sms')) && (!$wa || !$gw->route($actor['partner_id'], 'whatsapp'))) {
                throw new RuntimeException('Gönderim için önce Telefon Bağlantısı sayfasından kliniğin telefonunu bağlayın.', 422);
            }
        }
        $old = $this->settings($actor['partner_id']);
        $this->run(fn() => $this->db->prepare('INSERT INTO clinic_permit_campaign(partner_id,active,sms,whatsapp,daily_limit,template,started_at,updated_at,updated_by,last_run,last_error) VALUES (?,?,?,?,?,?,?,?,?,0,\'\')
            ON DUPLICATE KEY UPDATE active=VALUES(active),sms=VALUES(sms),whatsapp=VALUES(whatsapp),daily_limit=VALUES(daily_limit),template=VALUES(template),
            started_at=COALESCE(started_at,VALUES(started_at)),updated_at=VALUES(updated_at),updated_by=VALUES(updated_by),last_run=0,last_error=\'\'')
            ->execute([$actor['partner_id'], (int)$active, (int)$sms, (int)$wa, $limit, $template, $active ? $now : null, $now, mb_substr((string)($actor['name'] ?? ''), 0, 120)]));
        try { $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES (?,?,?)')->execute([$actor['partner_id'], $actor['account_id'] ?? '', 'permit_campaign.'.($active ? 'start' : 'stop')]); } catch (\PDOException) {}
        if ($active) $this->tick($actor['partner_id'], $now, true);
        return $this->get($actor, $now) + ['wasActive' => (bool)$old['active']];
    }

    /** Örnek mesaj (önizleme): ilk uygun müşteriyle doldurulur. */
    public static function fill(string $template, string $clinic, string $phone, string $owner, string $link): string
    {
        $text = strtr($template, ['{klinik}' => $clinic, '{klinik_telefon}' => $phone, '{sahip}' => $owner !== '' ? $owner : 'Hasta sahibimiz', '{link}' => $link]);
        if ($phone === '') $text = preg_replace('/\s*·?\s*Tel:\s*(?=\n|$)/u', '', $text) ?? $text;
        return trim($text);
    }

    /**
     * Günlük payı kuyruğa ekler. Telefon cihazı her eşitlemede çağırır (5 dakikada en çok bir kez); kayıt sırasında da hemen çalışır.
     * @return int bu çalışmada kuyruğa eklenen kişi sayısı
     */
    public function tick(string $partner, int $now, bool $force = false): int
    {
        $s = $this->settings($partner);
        if (!(int)$s['active'] || (!$force && $now - (int)$s['last_run'] < 300)) return 0;
        // Aynı anda iki eşitleme çalışırsa yalnız biri devam eder.
        $claim = $this->db->prepare('UPDATE clinic_permit_campaign SET last_run=? WHERE partner_id=? AND last_run=?');
        $claim->execute([$now, $partner, (int)$s['last_run']]);
        if ($claim->rowCount() !== 1) return 0;
        $this->prune($partner, $now);
        $q = $this->db->prepare('SELECT COUNT(*) FROM clinic_permit_campaign_log WHERE partner_id=? AND sent_at>=?');
        $q->execute([$partner, self::dayStart($now)]);
        $left = (int)$s['daily_limit'] - (int)$q->fetchColumn();
        if ($left <= 0) return 0;
        $gw = new PhoneGateway($this->db);
        $channels = array_values(array_filter(['sms', 'whatsapp'], fn($ch) => (int)$s[$ch] && $gw->route($partner, $ch)));
        if (!$channels) { $this->error($partner, 'Telefon Bağlantısı kapalı; mesajlar gönderilemiyor.'); return 0; }
        $state = self::state($this->db, $partner);
        [$list] = $this->candidates($partner, $state, $now, min($left, 300));
        if (!$list) return 0;
        [$clinic, $clinicPhone] = $this->clinicInfo($partner, $state);
        $sent = 0;
        foreach ($list as [$client, $phone]) {
            $token = ClientPermit::shortToken();
            $hash = hash('sha256', $token);
            $text = self::fill($s['template'], $clinic, $clinicPhone, (string)($client->name ?? ''), ClientPermit::shortUrl($this->origin, $token));
            try {
                $this->db->prepare('INSERT INTO clinic_permit_campaign_log(partner_id,client_id,phone,token_hash,channels,sent_at) VALUES (?,?,?,?,?,?)')
                    ->execute([$partner, $client->id, $phone, $hash, implode(',', $channels), $now]);
            } catch (\PDOException) { continue; } // başka süreç aynı kişiyi az önce ekledi
            $ok = false;
            foreach ($channels as $ch) {
                try {
                    // Toplu öncelik (2): onam/onay formları (0) ve hatırlatmalar (1) her zaman önce gider. Bağlantı 30 gün geçerli; mesaj 3 gün içinde gönderilemezse düşer.
                    $gw->enqueue($partner, $ch, $phone, $text, 'bulk', 'kvkk:'.$hash.':'.$ch, 2, $now, $now + 3 * 86400, 'KVKK onay kampanyası');
                    $ok = true;
                } catch (\Throwable $e) {
                    $this->error($partner, $e->getMessage());
                    if (str_contains($e->getMessage(), 'hakkınız')) break 2; // aylık SMS/WhatsApp hakkı bitti: yarın/ek paketle devam
                }
            }
            if ($ok) $sent++;
            else $this->db->prepare('DELETE FROM clinic_permit_campaign_log WHERE partner_id=? AND client_id=?')->execute([$partner, $client->id]);
        }
        if ($sent > 0) $this->db->prepare("UPDATE clinic_permit_campaign SET last_error='' WHERE partner_id=?")->execute([$partner]);
        return $sent;
    }

    /** Mesajdaki {klinik} ve {klinik_telefon}: Klinik Yasal Metinler bilgileri, yoksa ayarlardaki klinik adı/telefonu. */
    private function clinicInfo(string $partner, object $state): array
    {
        $prefs = $state->preferences ?? (object)[];
        $fields = (new ClinicLegal($this->db, $this->origin))->fields($partner);
        // Onay formundaki gibi: Klinik Yasal Metinler doldurulmadıysa ayarlardaki klinik adı esas alınır.
        if (!(new ClientPermit($this->db, $this->origin))->profileFilled($partner)) $fields['klinik'] = '';
        $clinic = trim((string)($fields['klinik'] ?? '')) ?: trim((string)($prefs->clinic ?? '')) ?: (string)($this->db->query('SELECT name FROM partner_account WHERE id='.$this->db->quote($partner))->fetchColumn() ?: 'Kliniğimiz');
        return [$clinic, trim((string)($fields['telefon'] ?? '')) ?: trim((string)($prefs->phone ?? ''))];
    }

    private function error(string $partner, string $message): void
    {
        $this->db->prepare('UPDATE clinic_permit_campaign SET last_error=? WHERE partner_id=?')->execute([mb_substr($message, 0, 250), $partner]);
    }

    /** Disk koruması: imzasız (süresi dolmuş/iptal) eski formlar 90 günde, gönderilmiş toplu kuyruk kayıtları 1 yılda silinir. */
    private function prune(string $partner, int $now): void
    {
        try {
            $this->db->prepare("DELETE FROM clinic_client_permit WHERE partner_id=? AND status IN ('expired','cancelled') AND created_at<? LIMIT 500")->execute([$partner, $now - 90 * 86400]);
            $this->db->prepare("DELETE FROM phone_outbox WHERE partner_id=? AND source='bulk' AND status<>'queued' AND created_at<? LIMIT 1000")->execute([$partner, $now - 365 * 86400]);
        } catch (\PDOException) {}
    }

    /**
     * Kampanya bağlantısı ilk açıldığında onay formu oluşturulur (aynı bağlantı özetiyle). Formun süresi gönderimden itibaren 30 gündür.
     * Hasta sahibi bu arada başka bir bağlantıdan yanıt verdiyse "zaten yanıtlandı" denir.
     */
    public function materialize(string $token, int $now): bool
    {
        if (!preg_match('/\A[A-Za-z0-9]{10}\z/', $token)) return false;
        $hash = hash('sha256', $token);
        try {
            $q = $this->db->prepare('SELECT * FROM clinic_permit_campaign_log WHERE token_hash=?');
            $q->execute([$hash]);
            $log = $q->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) { return false; }
        if (!$log) return false;
        if ((int)$log['sent_at'] + self::LINK_TTL < $now) throw new RuntimeException('Bu bağlantının süresi dolmuş. Yeni bağlantı için kliniğe başvurun.', 410);
        if ($log['permit_id'] !== null) return true; // form oluşturulmuş; çağıran yeniden okur
        $a = $this->db->prepare("SELECT COUNT(*) FROM clinic_client_permit WHERE partner_id=? AND client_id=? AND status IN ('signed','declined') AND decided_at>=?");
        $a->execute([$log['partner_id'], $log['client_id'], (int)$log['sent_at']]);
        if ((int)$a->fetchColumn() > 0) throw new RuntimeException('Bu form zaten yanıtlandı; yanıtınız kliniğe iletildi. Teşekkür ederiz.', 410);
        $id = (new ClientPermit($this->db, $this->origin))->createFromCampaign($log['partner_id'], $log['client_id'], $hash, (int)$log['sent_at'] + self::LINK_TTL, $now);
        if ($id === null) throw new RuntimeException('Bu bağlantı artık kullanılamıyor. Yeni bağlantı için kliniğe başvurun.', 410);
        $this->db->prepare('UPDATE clinic_permit_campaign_log SET permit_id=? WHERE token_hash=? AND permit_id IS NULL')->execute([$id, $hash]);
        return true;
    }
}
