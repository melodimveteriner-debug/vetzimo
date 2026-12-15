<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * KVKK ve iletişim onayı kampanyası: onayı olmayan tüm hasta sahiplerine, düzenlenebilir şablonla, günde en çok
 * belirlenen sayıda SMS ve/veya WhatsApp (kanallar birbirinden bağımsız) gönderir. Klinik önce alıcı listesini önizler,
 * istemediği kişileri çıkarır, sonra onaylayıp başlatır.
 *
 * Öncelik: mesajlar kuyruğa toplu öncelikle (2) ve küçük partiler halinde (en çok BUFFER kişi) girer; onam/onay formu,
 * şifre (0) ve aşı/randevu hatırlatmaları (1) her zaman önce gider. Telefonun günlük gönderim hakkından önce bu öncelikli
 * mesajlar düşülür; kalan hak varsa kampanya ilerler. Yalnız kampanyanın başlangıç-bitiş saatleri arasında gönderilir;
 * bitiş saatine kadar gidemeyen kişiler ertesi gün yeniden sıraya alınır.
 *
 * Veritabanı ve disk tasarrufu: gönderimde yalnız küçük bir kayıt (müşteri, telefon, bağlantı özeti) tutulur; 10-20 KB'lık
 * onay belgesi ancak hasta sahibi bağlantıyı açtığında oluşturulur (materialize). Tablolar ilk kullanımda kurulur.
 */
final class PermitCampaign
{
    // Kısa (tek SMS, Türkçe kodlama), kişiye özel ve süzgeç dostu: "·" gibi işaretler mesajı Unicode'a (4 kat kredi) çevirir.
    public const DEFAULT_TEMPLATE = "Sayın {sahip}, {klinik} aşı/randevu hatırlatmaları için onayınız: {link}";
    /** Eski varsayılan metin (4 SMS kredisi): kayıtlı kampanyada aynen duruyorsa yeni kısa metin kullanılır. */
    private const OLD_TEMPLATE = "{klinik} · Tel: {klinik_telefon}\nSayın {sahip}, SMS ile bilgilendirme almak ve hasta bilgilerinizi (aşı, randevu, kayıtlar) görmek istiyorsanız KVKK ve iletişim onayınızı bu bağlantıdan verebilirsiniz: {link}";
    public const LINK_TTL = 30 * 86400;
    private const FIELDS = ['klinik', 'klinik_telefon', 'sahip', 'link'];
    private const BUFFER = 4;      // kuyrukta aynı anda bekleyen en çok kampanya kişisi
    private const BUFFER_VZ = 200; // SMS VetZimo'dan (Netgsm) gidiyorsa: telefon sınırı yok, her turda büyük parti (kalan sonraki turda)
    private const THROTTLE = 120;  // cihaz eşitlemesinde en sık çalışma aralığı (sn)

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
            send_start char(5) CHARACTER SET ascii NOT NULL DEFAULT '10:00',
            send_end char(5) CHARACTER SET ascii NOT NULL DEFAULT '18:00',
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
        // Önizlemede çıkarılan hasta sahipleri (kampanya bu kişilere hiç göndermez).
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_permit_campaign_skip (
            partner_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            client_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            created_at int unsigned NOT NULL,
            PRIMARY KEY (partner_id,client_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** Önceki sürümde kurulmuş tabloya saat sütunlarını ekler (elle SQL gerekmez). */
    private function upgrade(): void
    {
        $this->tables();
        foreach (['send_start' => "'10:00' AFTER started_at", 'send_end' => "'18:00' AFTER send_start"] as $col => $def) {
            try { $this->db->exec("ALTER TABLE clinic_permit_campaign ADD COLUMN $col char(5) CHARACTER SET ascii NOT NULL DEFAULT $def"); }
            catch (\PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; } // başka süreç az önce ekledi
        }
    }

    private function run(callable $fn): mixed
    {
        try { return $fn(); }
        catch (\PDOException $e) {
            if ($e->getCode() === '42S02') { $this->tables(); return $fn(); }
            if ($e->getCode() === '42S22') { $this->upgrade(); return $fn(); }
            throw $e;
        }
    }

    private static function guard(array $actor, bool $write): void
    {
        if (($actor['role'] ?? '') !== 'dealer') throw new RuntimeException('KVKK onay kampanyasını yalnız klinik yöneticisi yönetebilir.', 403);
        if ($write && !ClinicAccess::allowed($actor, 'messages', true)) throw new RuntimeException('Mesaj gönderim yetkisi gerekli.', 403);
    }

    private function settings(string $partner): array
    {
        $row = $this->run(function () use ($partner) {
            $q = $this->db->prepare('SELECT *,send_start,send_end FROM clinic_permit_campaign WHERE partner_id=?');
            $q->execute([$partner]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
        if ($row && (string)$row['template'] === self::OLD_TEMPLATE) $row['template'] = self::DEFAULT_TEMPLATE;
        return $row ?: ['partner_id' => $partner, 'active' => 0, 'sms' => 1, 'whatsapp' => 0, 'daily_limit' => 100, 'template' => self::DEFAULT_TEMPLATE,
            'started_at' => null, 'send_start' => '10:00', 'send_end' => '18:00', 'updated_at' => 0, 'updated_by' => '', 'last_run' => 0, 'last_error' => ''];
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return $h * 60 + $m;
    }

    /** Kampanya saatleri içinde mi? İçindeyse bugünkü bitiş anını (unix), değilse null döndürür. */
    private static function window(array $s, int $now): ?int
    {
        $local = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        $t = (int)$local->format('G') * 60 + (int)$local->format('i');
        $start = self::minutes((string)$s['send_start']); $end = self::minutes((string)$s['send_end']);
        if ($t < $start || $t >= $end) return null;
        return $local->setTime(intdiv($end, 60), $end % 60)->getTimestamp();
    }

    private static function dayStart(int $now): int
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->setTime(0, 0)->getTimestamp();
    }

    /**
     * Onayı olmayan, telefonu geçerli, daha önce kampanyadan mesaj almamış müşteriler (aynı telefona tek mesaj).
     * Onaylayan / reddeden (ya da geçerli bağlantısı bekleyen) kişinin telefonu da dışarıda kalır: aynı numara başka
     * bir müşteri kaydında (mükerrer kayıt, aile üyesi) olsa bile o numaraya tekrar onay mesajı gitmez.
     */
    private function candidates(string $partner, object $state, int $now, int $limit): array
    {
        $done = $this->db->prepare("SELECT client_id,phone FROM clinic_client_permit WHERE partner_id=? AND (status IN ('signed','declined') OR (status='pending' AND expires_at>?))");
        $done->execute([$partner, $now]);
        $skip = []; $phones = [];
        foreach ($done->fetchAll(PDO::FETCH_NUM) as [$cid, $ph]) {
            $skip[$cid] = true;
            $ph = DealerLogin::normalizePhone((string)$ph);
            if ($ph !== '') $phones[$ph] = true;
        }
        $log = $this->run(function () use ($partner) {
            $q = $this->db->prepare('SELECT client_id,phone FROM clinic_permit_campaign_log WHERE partner_id=?');
            $q->execute([$partner]);
            return $q->fetchAll(PDO::FETCH_KEY_PAIR);
        });
        $skip += array_fill_keys(array_keys($log), true);
        $skip += array_fill_keys($this->skipped($partner), true);
        $phones += array_fill_keys(array_values($log), true);
        // Yanıt vermiş müşterinin kayıttaki güncel numarası da (form gönderildikten sonra değişmiş olabilir).
        foreach ($state->clients ?? [] as $c) {
            if (!is_object($c) || !is_string($c->id ?? null) || !isset($skip[$c->id])) continue;
            $ph = DealerLogin::normalizePhone((string)($c->phone ?? ''));
            if ($ph !== '') $phones[$ph] = true;
        }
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

    /** @return list<string> önizlemede çıkarılan müşteri kimlikleri */
    private function skipped(string $partner): array
    {
        return $this->run(function () use ($partner) {
            $q = $this->db->prepare('SELECT client_id FROM clinic_permit_campaign_skip WHERE partner_id=?');
            $q->execute([$partner]);
            return $q->fetchAll(PDO::FETCH_COLUMN);
        });
    }

    private static function state(PDO $db, string $partner): object
    {
        return (new WorkspaceRepository($db))->only('partner:'.$partner, ['clients']) ?? (object)[];
    }

    public function get(array $actor, int $now): array
    {
        self::guard($actor, false);
        $s = $this->settings($actor['partner_id']);
        if ((int)$s['active']) { try { $this->tick($actor['partner_id'], $now); } catch (\Throwable) {} } // 2 dakikada en çok bir kez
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
        [$real, $recent] = $this->outbox($actor['partner_id'], $now);
        $why = (int)$s['active'] ? $this->why($actor['partner_id'], $s, $gw, $gs, $now, (int)$today, (int)($stats['eligible'] ?? 0), $real) : null;
        return ['settings' => ['active' => (bool)$s['active'], 'sms' => (bool)$s['sms'], 'whatsapp' => (bool)$s['whatsapp'], 'dailyLimit' => (int)$s['daily_limit'],
                'template' => $s['template'], 'startedAt' => $s['started_at'] === null ? null : (int)$s['started_at'], 'updatedBy' => $s['updated_by'], 'lastError' => $s['last_error'],
                'sendStart' => (string)$s['send_start'], 'sendEnd' => (string)$s['send_end']],
            'defaultTemplate' => self::DEFAULT_TEMPLATE, 'fields' => self::FIELDS, 'clinic' => $this->clinicInfo($actor['partner_id'], $state),
            'sampleLink' => ClientPermit::shortUrl($this->origin, 'Ab3dE6gH9k'),
            'routes' => ['sms' => (bool)$gw->route($actor['partner_id'], 'sms'), 'whatsapp' => $gw->route($actor['partner_id'], 'whatsapp')],
            'gateway' => ['smsPerDay' => (int)($gs['smsPerDay'] ?? 0), 'smsInterval' => (int)($gs['smsInterval'] ?? 0), 'sendStart' => (string)($gs['sendStart'] ?? ''), 'sendHours' => (int)($gs['sendHours'] ?? 0), 'vetzimo' => $gw->smsVia($actor['partner_id']) === 'netgsm'],
            'recent' => $recent, 'why' => $why,
            'stats' => $stats + $real + ['queuedToday' => $today, 'queuedTotal' => $total, 'sentTotal' => $total, 'opened' => $signed, 'signed' => $answered, 'skipped' => count($this->skipped($actor['partner_id']))]];
    }

    /**
     * Kampanya mesajlarının gerçek durumu (Telefon Bağlantısı kuyruğu / gönderim geçmişiyle aynı kayıtlar):
     * kuyruğa alınmak gönderilmek değildir; "bugün gönderilen" yalnız telefondan/VetZimo'dan gerçekten çıkanlardır.
     */
    private function outbox(string $partner, int $now): array
    {
        $day = self::dayStart($now);
        $real = ['sentToday' => 0, 'waiting' => 0, 'sending' => 0, 'notSentToday' => 0];
        $recent = [];
        try {
            $q = $this->db->prepare("SELECT SUM(status IN ('sent','unknown') AND done_at>=?),SUM(status='queued'),SUM(status='claimed'),SUM(status IN ('failed','expired','cancelled') AND done_at>=?)
                FROM phone_outbox WHERE partner_id=? AND created_at>=? AND source='bulk' AND source_ref LIKE 'kvkk:%'");
            $q->execute([$day, $day, $partner, $now - 8 * 86400]);
            $real = array_combine(array_keys($real), array_map('intval', $q->fetch(PDO::FETCH_NUM) ?: [0, 0, 0, 0]));
            $r = $this->db->prepare("SELECT id,channel,phone,status,error,via,created_at,done_at FROM phone_outbox
                WHERE partner_id=? AND created_at>=? AND source='bulk' AND source_ref LIKE 'kvkk:%' ORDER BY id DESC LIMIT 10");
            $r->execute([$partner, $now - 8 * 86400]);
            foreach ($r->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $digits = preg_replace('/\D+/', '', (string)$row['phone']);
                $recent[] = ['id' => (int)$row['id'], 'channel' => $row['channel'], 'phone' => '+90 ••• ••• •• '.substr($digits, -2), 'status' => $row['status'],
                    'error' => (string)$row['error'], 'via' => $row['via'] === 'netgsm' ? 'vetzimo' : 'phone', 'createdAt' => (int)$row['created_at'], 'doneAt' => $row['done_at'] === null ? null : (int)$row['done_at']];
            }
        } catch (\PDOException) {}
        return [$real, $recent];
    }

    /**
     * Açık kampanya şu an neden göndermiyor / ne yapıyor: kampanya saati, Telefon Bağlantısı gönderim saati, günlük sınırlar,
     * kalan kişi. Kart bunu açıkça yazar ki "açık ama gitmiyor" durumu anlaşılsın. Dönüş: [kısa, açıklama, bekliyor mu].
     */
    private function why(string $partner, array $s, PhoneGateway $gw, array $gs, int $now, int $today, int $eligible, array $real): array
    {
        $local = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        $t = (int)$local->format('G') * 60 + (int)$local->format('i');
        $range = substr((string)$s['send_start'], 0, 5).'–'.substr((string)$s['send_end'], 0, 5);
        if (self::window($s, $now) === null) {
            $when = $t < self::minutes((string)$s['send_start']) ? 'bugün '.substr((string)$s['send_start'], 0, 5) : 'yarın '.substr((string)$s['send_start'], 0, 5);
            return ['Kampanya saati dışında', 'Kampanya yalnız '.$range.' arasında yeni kişi alır. Şu an bu saatlerin dışındasınız; gönderim '.$when.'\'de kendiliğinden devam eder. Saatleri aşağıdaki Başlangıç / Bitiş saatinden değiştirebilirsiniz.', true];
        }
        $wait = PhoneGateway::untilWindow($gs, $now);
        if ($s['sms'] && $wait > 0) {
            $end = sprintf('%02d:%02d', intdiv((self::minutes((string)$gs['sendStart']) + (int)$gs['sendHours'] * 60) % 1440, 60), (self::minutes((string)$gs['sendStart']) + (int)$gs['sendHours'] * 60) % 60);
            return ['Gönderim saati dışında', 'Telefon Bağlantısı › Ayarlar\'daki gönderim saati '.$gs['sendStart'].'–'.$end.'. Toplu mesajlar (VetZimo SMS dahil) bu saatlerde gider; '.$gs['sendStart'].'\'te devam eder.', true];
        }
        if ($today >= (int)$s['daily_limit']) return ['Günlük kampanya sınırı doldu', 'Bugün '.$today.' kişi sıraya alındı (sınır '.(int)$s['daily_limit'].'). Yarın kampanya saatinde devam eder.', true];
        if ($s['sms'] && $gw->smsVia($partner) !== 'netgsm') {
            $q = $this->db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=? AND channel='sms' AND priority>0 AND status IN ('claimed','sent','unknown') AND claimed_at>=?");
            $q->execute([$partner, self::dayStart($now)]);
            $used = (int)$q->fetchColumn(); $per = (int)($gs['smsPerDay'] ?? 0);
            if ($used >= $per) return ['Günlük SMS sınırı doldu', 'Telefon Bağlantısı › Ayarlar\'daki "günde en fazla SMS" ('.$per.') bugün doldu (hatırlatmalar dahil '.$used.' SMS). Yarın devam eder; daha fazlası için o sayıyı artırın.', true];
        }
        if ($eligible === 0 && $real['waiting'] + $real['sending'] === 0) return ['Bekleyen kişi kalmadı', 'Onay mesajı gönderilecek kişi kalmadı. Yeni onaysız müşteri eklendikçe kendiliğinden gönderilir.', false];
        if ($real['waiting'] + $real['sending'] > 0) {
            $via = $s['sms'] && $gw->smsVia($partner) === 'netgsm' ? 'VetZimo SMS' : 'telefon';
            return ['Gönderiliyor', ($real['waiting'] + $real['sending']).' mesaj sırada, '.$via.' ile tek tek gidiyor. Sıra boşaldıkça yeni kişiler birkaç dakika içinde eklenir.', false];
        }
        return ['Sıradaki kişiler ekleniyor', 'Yeni kişiler birkaç dakika içinde sıraya alınır (sayfa açıkken ya da zamanlanmış görev çalıştığında).', false];
    }

    /**
     * Kampanya durdurulunca henüz gönderilmemiş (kuyrukta bekleyen) kampanya mesajları iptal edilir ve geçmişte
     * "durduruldu" olarak görünür; kişiler yeniden başlatıldığında tekrar sıraya alınır. Gönderilmiş olanlara dokunulmaz.
     */
    private function cancelQueued(string $partner, int $now): int
    {
        $gw = new PhoneGateway($this->db);
        $n = 0;
        try {
            $q = $this->db->prepare("SELECT * FROM phone_outbox WHERE partner_id=? AND source='bulk' AND status='queued' AND source_ref LIKE 'kvkk:%' LIMIT 2000");
            $q->execute([$partner]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $u = $this->db->prepare("UPDATE phone_outbox SET status='claimed' WHERE id=? AND status='queued'");
                $u->execute([$row['id']]);
                if ($u->rowCount() !== 1) continue; // telefon tam şu an aldı: gönderilecek
                $gw->complete($row, 'cancelled', 'KVKK kampanyası durduruldu; mesaj gönderilmedi.', $now);
                $hash = explode(':', (string)$row['source_ref'])[1] ?? '';
                $left = $this->db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND source_ref LIKE ? AND status IN ('queued','claimed','sent','unknown')");
                $left->execute(['kvkk:'.$hash.':%']);
                if ((int)$left->fetchColumn() === 0) $this->db->prepare('DELETE FROM clinic_permit_campaign_log WHERE partner_id=? AND token_hash=? AND permit_id IS NULL')->execute([$partner, $hash]);
                $n++;
            }
        } catch (\PDOException) {}
        return $n;
    }

    /** Önizleme / çıkarma / durdurma; diğer istekler ayar kaydıdır (onayla ve gönder = active:true). */
    public function handle(array $actor, object $input, int $now): array
    {
        $action = $input->action ?? 'save';
        if ($action === 'preview') return $this->preview($actor, $now);
        if ($action === 'skip') return $this->skip($actor, $input, $now);
        if ($action === 'stop') {
            self::guard($actor, true);
            $this->run(fn() => $this->db->prepare('UPDATE clinic_permit_campaign SET active=0,updated_at=?,updated_by=? WHERE partner_id=?')
                ->execute([$now, mb_substr((string)($actor['name'] ?? ''), 0, 120), $actor['partner_id']]));
            try { $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES (?,?,?)')->execute([$actor['partner_id'], $actor['account_id'] ?? '', 'permit_campaign.stop']); } catch (\PDOException) {}
            $stopped = $this->cancelQueued($actor['partner_id'], $now);
            return $this->get($actor, $now) + ['stoppedQueued' => $stopped];
        }
        if ($action !== 'save') throw new RuntimeException('İşlem geçersiz.', 422);
        return $this->save($actor, $input, $now);
    }

    /** Gönderilecek herkes (sıra ile) ve çıkarılanlar. Mesaj metni istemcide şablondan kişiye göre oluşturulur. */
    private function preview(array $actor, int $now): array
    {
        self::guard($actor, true);
        $state = self::state($this->db, $actor['partner_id']);
        [$list, $stats] = $this->candidates($actor['partner_id'], $state, $now, 5000);
        $row = static fn(object $c, string $phone) => ['id' => (string)$c->id, 'name' => (string)($c->name ?? ''), 'phone' => $phone];
        $skip = array_fill_keys($this->skipped($actor['partner_id']), true);
        $skipped = [];
        foreach ($state->clients ?? [] as $c) {
            if (is_object($c) && isset($skip[(string)($c->id ?? '')])) $skipped[] = $row($c, DealerLogin::normalizePhone((string)($c->phone ?? '')));
        }
        return ['recipients' => array_map(fn($x) => $row($x[0], $x[1]), $list), 'skipped' => $skipped, 'total' => $stats['eligible']];
    }

    private function skip(array $actor, object $input, int $now): array
    {
        self::guard($actor, true);
        $ids = $input->clients ?? [$input->client ?? null];
        if (!is_array($ids) || !$ids || count($ids) > 500) throw new RuntimeException('Hasta sahibi seçin.', 422);
        foreach ($ids as $id) if (!is_string($id) || $id === '' || strlen($id) > 80) throw new RuntimeException('Hasta sahibi geçersiz.', 422);
        $on = ($input->skip ?? true) === true;
        $this->run(function () use ($actor, $ids, $on, $now) {
            $sql = $on ? 'INSERT IGNORE INTO clinic_permit_campaign_skip(partner_id,client_id,created_at) VALUES (?,?,?)' : 'DELETE FROM clinic_permit_campaign_skip WHERE partner_id=? AND client_id=?';
            $q = $this->db->prepare($sql);
            foreach ($ids as $id) $q->execute($on ? [$actor['partner_id'], $id, $now] : [$actor['partner_id'], $id]);
        });
        return ['ok' => true, 'skipped' => count($this->skipped($actor['partner_id']))];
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
        $old = $this->settings($actor['partner_id']);
        $start = $input->sendStart ?? $old['send_start']; $end = $input->sendEnd ?? $old['send_end'];
        foreach ([$start, $end] as $t) if (!is_string($t) || !preg_match('/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/', $t)) throw new RuntimeException('Başlangıç ve bitiş saatini SS:DD biçiminde girin.', 422);
        if (self::minutes($end) - self::minutes($start) < 30) throw new RuntimeException('Bitiş saati başlangıçtan en az 30 dakika sonra olmalı.', 422);
        // Kanallar bağımsızdır: yalnız seçilen kanalın bağlantısı aranır.
        $active = ($input->active ?? false) === true;
        if ($active) {
            $gw = new PhoneGateway($this->db);
            if ($sms && !$gw->route($actor['partner_id'], 'sms')) throw new RuntimeException('SMS için Telefon Bağlantısı bağlı değil. SMS\'i kaldırın veya Telefon Bağlantısı sayfasından telefonu bağlayın.', 422);
            if ($wa && !$gw->route($actor['partner_id'], 'whatsapp')) throw new RuntimeException('WhatsApp, Telefon Bağlantısı\'nda açık değil. WhatsApp\'ı kaldırın veya Telefon Bağlantısı\'ndan açın.', 422);
        }
        $this->run(fn() => $this->db->prepare('INSERT INTO clinic_permit_campaign(partner_id,active,sms,whatsapp,daily_limit,template,started_at,send_start,send_end,updated_at,updated_by,last_run,last_error) VALUES (?,?,?,?,?,?,?,?,?,?,?,0,\'\')
            ON DUPLICATE KEY UPDATE active=VALUES(active),sms=VALUES(sms),whatsapp=VALUES(whatsapp),daily_limit=VALUES(daily_limit),template=VALUES(template),send_start=VALUES(send_start),send_end=VALUES(send_end),
            started_at=COALESCE(started_at,VALUES(started_at)),updated_at=VALUES(updated_at),updated_by=VALUES(updated_by),last_run=0,last_error=\'\'')
            ->execute([$actor['partner_id'], (int)$active, (int)$sms, (int)$wa, $limit, $template, $active ? $now : null, $start, $end, $now, mb_substr((string)($actor['name'] ?? ''), 0, 120)]));
        try { $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES (?,?,?)')->execute([$actor['partner_id'], $actor['account_id'] ?? '', 'permit_campaign.'.($active ? 'start' : 'save')]); } catch (\PDOException) {}
        $stopped = !$active && (int)$old['active'] ? $this->cancelQueued($actor['partner_id'], $now) : 0;
        if ($active) $this->tick($actor['partner_id'], $now, true);
        return $this->get($actor, $now) + ['wasActive' => (bool)$old['active'], 'stoppedQueued' => $stopped];
    }

    /** Örnek mesaj (önizleme): ilk uygun müşteriyle doldurulur. */
    public static function fill(string $template, string $clinic, string $phone, string $owner, string $link): string
    {
        $text = strtr($template, ['{klinik}' => $clinic, '{klinik_telefon}' => $phone, '{sahip}' => $owner !== '' ? $owner : 'Hasta sahibimiz', '{link}' => $link]);
        if ($phone === '') $text = preg_replace('/\s*·?\s*Tel:\s*(?=\n|$)/u', '', $text) ?? $text;
        return trim($text);
    }

    /**
     * Günlük payı küçük partiler halinde kuyruğa ekler. Telefon cihazı her eşitlemede çağırır (2 dakikada en çok bir kez); kayıt sırasında da hemen çalışır.
     * @return int bu çalışmada kuyruğa eklenen kişi sayısı
     */
    public function tick(string $partner, int $now, bool $force = false): int
    {
        $s = $this->settings($partner);
        if (!(int)$s['active'] || (!$force && $now - (int)$s['last_run'] < self::THROTTLE)) return 0;
        $windowEnd = self::window($s, $now);
        if ($windowEnd === null) return 0; // kampanya saatleri dışında
        // Aynı anda iki eşitleme çalışırsa yalnız biri devam eder.
        $claim = $this->db->prepare('UPDATE clinic_permit_campaign SET last_run=? WHERE partner_id=? AND last_run=?');
        $claim->execute([$now, $partner, (int)$s['last_run']]);
        if ($claim->rowCount() !== 1) return 0;
        $this->prune($partner, $now);
        $gw = new PhoneGateway($this->db);
        $this->requeueMissed($partner, $gw, $now);
        $this->cancelAnswered($partner, $gw, $now);
        $q = $this->db->prepare('SELECT COUNT(*) FROM clinic_permit_campaign_log WHERE partner_id=? AND sent_at>=?');
        $q->execute([$partner, self::dayStart($now)]);
        $left = (int)$s['daily_limit'] - (int)$q->fetchColumn();
        if ($left <= 0) return 0;
        $channels = array_values(array_filter(['sms', 'whatsapp'], fn($ch) => (int)$s[$ch] && $gw->route($partner, $ch)));
        if (!$channels) { $this->error($partner, 'Seçilen kanal için Telefon Bağlantısı kapalı; mesajlar gönderilemiyor.'); return 0; }
        $room = $this->room($partner, $channels, $gw->settings($partner), $now);
        $take = min($left, $room, 300);
        if ($take <= 0) return 0;
        $state = self::state($this->db, $partner);
        [$list] = $this->candidates($partner, $state, $now, $take);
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
                    // Toplu öncelik (2): onam/onay formları, şifre (0) ve hatırlatmalar (1) her zaman önce gider.
                    // Bitiş saatine kadar gönderilemezse düşer; kişi ertesi gün yeniden sıraya alınır (requeueMissed).
                    $gw->enqueue($partner, $ch, $phone, $text, 'bulk', 'kvkk:'.$hash.':'.$ch, 2, $now, $windowEnd, 'KVKK onay kampanyası');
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

    /**
     * Kuyruğa yeni kampanya kişisi için yer: en çok BUFFER kişi aynı anda bekler ve telefonun bugünkü kalan hakkından
     * önce sıradaki öncelikli mesajlar (onam, şifre, aşı ve randevu hatırlatmaları) düşülür.
     */
    private function room(string $partner, array $channels, array $gs, int $now): int
    {
        $room = PHP_INT_MAX;
        $gw = new PhoneGateway($this->db);
        foreach ($channels as $ch) {
            // VetZimo SMS (Netgsm): telefon eşitlemesini beklemez, her turda daha büyük parti sıraya girer.
            $vz = $ch === 'sms' && $gw->smsVia($partner) === 'netgsm';
            $q = $this->db->prepare("SELECT SUM(source='bulk' AND source_ref LIKE 'kvkk:%' AND status='queued'),
                SUM(priority<2 AND status='queued'),
                SUM(status IN ('claimed','sent','unknown') AND COALESCE(claimed_at,done_at)>=?)
                FROM phone_outbox WHERE partner_id=? AND channel=? AND (status='queued' OR created_at>=?)");
            $q->execute([self::dayStart($now), $partner, $ch, self::dayStart($now) - 3 * 86400]);
            [$waiting, $priority, $used] = array_map('intval', $q->fetch(PDO::FETCH_NUM) ?: [0, 0, 0]);
            // Telefonun "günde en fazla SMS" sınırı yalnız telefon hattını korur; VetZimo SMS'te günlük üst sınır kampanyanın kendi
            // günlük sayısıdır (tick) ve kredi. Böylece 1000 kişilik kampanya telefonun 40/150 sınırında durmaz.
            $perDay = $vz ? PHP_INT_MAX : (int)($ch === 'sms' ? ($gs['smsPerDay'] ?? 0) : ($gs['waPerDay'] ?? 0));
            $room = min($room, ($vz ? self::BUFFER_VZ : self::BUFFER) - $waiting, $vz ? PHP_INT_MAX : $perDay - $used - $priority - $waiting);
        }
        return max(0, $room === PHP_INT_MAX ? 0 : $room);
    }

    /**
     * Açık kampanyaların hepsini ilerletir (zamanlanmış görev her çalışmada çağırır). Telefon eşitlemesi yalnız telefon hattı
     * kullanan klinikte gelir; SMS'i VetZimo'dan giden klinikte kampanya bu çağrıyla ilerler. Her klinik kendi kilidiyle (last_run) çalışır.
     * @return int kuyruğa eklenen kişi
     */
    public function tickAll(int $now, int $maxPartners = 500): int
    {
        try { $ids = $this->db->query('SELECT partner_id FROM clinic_permit_campaign WHERE active=1 LIMIT '.max(1, $maxPartners))->fetchAll(PDO::FETCH_COLUMN); }
        catch (\PDOException) { return 0; }
        $n = 0;
        foreach ($ids as $partner) {
            try { $n += $this->tick((string)$partner, $now); } catch (\Throwable $e) { error_log('KVKK kampanyası: '.get_class($e)); }
        }
        return $n;
    }

    /**
     * Kuyrukta bekleyen kampanya mesajının kişisi bu arada onay formunu başka yoldan (klinikte, elle gönderilen bağlantı,
     * hoş geldin mesajı) onayladı / reddettiyse ya da aynı numara yanıt verdiyse mesaj gönderilmeden kapanır.
     */
    private function cancelAnswered(string $partner, PhoneGateway $gw, int $now): void
    {
        try {
            $q = $this->db->prepare("SELECT * FROM phone_outbox WHERE partner_id=? AND source='bulk' AND status='queued' AND source_ref LIKE 'kvkk:%' LIMIT 200");
            $q->execute([$partner]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) return;
            $d = $this->db->prepare("SELECT client_id,phone FROM clinic_client_permit WHERE partner_id=? AND status IN ('signed','declined')");
            $d->execute([$partner]);
            $clients = []; $phones = [];
            foreach ($d->fetchAll(PDO::FETCH_NUM) as [$cid, $ph]) { $clients[$cid] = true; if (($ph = DealerLogin::normalizePhone((string)$ph)) !== '') $phones[$ph] = true; }
            if (!$clients) return;
            $log = $this->db->prepare('SELECT client_id FROM clinic_permit_campaign_log WHERE token_hash=?');
            foreach ($rows as $row) {
                $hash = explode(':', (string)$row['source_ref'])[1] ?? '';
                $log->execute([$hash]);
                $cid = (string)$log->fetchColumn();
                if (!isset($clients[$cid]) && !isset($phones[DealerLogin::normalizePhone((string)$row['phone'])])) continue;
                $u = $this->db->prepare("UPDATE phone_outbox SET status='claimed' WHERE id=? AND status='queued'");
                $u->execute([$row['id']]);
                if ($u->rowCount() === 1) $gw->complete($row, 'cancelled', 'Kişi onay formunu zaten yanıtladı; tekrar gönderilmedi.', $now);
            }
        } catch (\PDOException) {}
    }

    /** Bitiş saatine kadar gönderilemeyen (süresi dolan) kampanya mesajlarının kişileri yeniden sıraya alınır; hatalı numara veya elle iptal tekrar denenmez. */
    private function requeueMissed(string $partner, PhoneGateway $gw, int $now): void
    {
        try { $gw->expireStale($partner, $now); } catch (\Throwable) {}
        $q = $this->db->prepare("SELECT l.client_id,l.token_hash,l.channels FROM clinic_permit_campaign_log l WHERE l.partner_id=? AND l.permit_id IS NULL AND l.sent_at>=?
            AND EXISTS (SELECT 1 FROM phone_outbox o WHERE o.source='bulk' AND o.source_ref=CONCAT('kvkk:',l.token_hash,':',SUBSTRING_INDEX(l.channels,',',1)) AND o.status='expired')");
        $q->execute([$partner, $now - 7 * 86400]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $refs = array_map(fn($ch) => 'kvkk:'.$r['token_hash'].':'.$ch, explode(',', $r['channels']));
            $in = implode(',', array_fill(0, count($refs), '?'));
            $ok = $this->db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE source='bulk' AND source_ref IN ($in) AND status IN ('queued','claimed','sent','unknown')");
            $ok->execute($refs);
            if ((int)$ok->fetchColumn() > 0) continue; // diğer kanaldan gitti / gidiyor
            $this->db->prepare('DELETE FROM clinic_permit_campaign_log WHERE partner_id=? AND client_id=? AND token_hash=? AND permit_id IS NULL')->execute([$partner, $r['client_id'], $r['token_hash']]);
        }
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
