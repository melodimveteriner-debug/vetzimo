<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Bayi yöneticisine giden klinik e-postalarının tercihleri (Ayarlar › Bildirimler › E-posta ayarları).
 *
 * - Her tür için: Anında · Günlük özet (belirlenen saatte tek e-posta) · Kapalı.
 * - İsteğe bağlı gönderim saatleri: "anında" e-postalar yalnız bu saatler arasında gider; dışında kalan bekler ve
 *   saat başlayınca gönderilir (hiçbiri kaybolmaz).
 * - Önemli e-postalar (hesap/şifre/güvenlik, abonelik ve ödeme, destek yanıtı, ACİL evden takip gözlemi) kapatılamaz,
 *   saat sınırına takılmaz, her zaman anında gider.
 * - Varsayılan: her tür "Anında" ve saat sınırı yok — ayarı hiç açmayan bayide davranış öncekiyle aynıdır.
 * - Uygulama (telefon) bildirimleri bu ayardan etkilenmez; yalnız e-posta kanalını yönetir.
 * - Günlük patron raporu (BossMail): o günün Patron Ekranı verisi şube şube, belirlenen saatte (varsayılan 20:00) tek
 *   e-posta. Aç/kapa ve saat burada tutulur; zamanlanmış görev sorgusu için boss_on/boss_at sütunlarına da yazılır.
 */
final class ClinicMailPrefs
{
    /** tür => [etiket, açıklama, günlük özet desteklenir mi] */
    public const CATEGORIES = [
        'appointmentsNew'      => ['Yeni randevu', 'Takvime yeni randevu eklendiğinde', true],
        'appointmentsChanged'  => ['Değişen randevu kayıtları', 'Randevu tarihi/saati değişti, onaylandı, iptal edildi, tamamlandı', true],
        'appointmentsUpcoming' => ['Yaklaşan randevular', 'Randevuya 24 saatten az kaldığında', true],
        'webBooking'           => ['Web sitesinden randevu', 'Klinik web sitesinden gelen randevu talebi, değişikliği ve iptali', true],
        'vaccines'             => ['Aşı, parazit ve kontrol uyarıları', 'Zamanı gelen aşı ve takip kayıtları', true],
        'stays'                => ['Konaklama ve yatış', 'Konaklama/yatış süresi dolmak üzere', true],
        'labs'                 => ['Tetkik ve cihaz sonuçları', 'Laboratuvar ve görüntüleme cihazından sonuç geldiğinde', true],
        'homecare'             => ['Evden takip', 'Hasta sahibinin evden takip gözlemleri ve aranma istekleri (ACİL gözlemler her zaman gelir)', true],
        'homeVisits'           => ['Evde hizmet talepleri', 'Evde hizmet başvurusu ve durum değişiklikleri', true],
        'stockCritical'        => ['Kritik stok', 'Ürün kritik stok seviyesine indiğinde', true],
        'stockExpiry'          => ['Son kullanma tarihi', 'Son kullanma tarihi 30 gün içinde dolacak ürünler', true],
        'dueDates'             => ['Vadesi gelen faturalar ve alacaklar', 'Tedarikçi faturasının vadesine 24 saat kala, senet / çek / ileri tarihli alacağın vadesi gelince ve vadesi geçince', false],
        'personal'             => ['Size atanan görev ve adınıza randevu', 'İş takibinde size görev atandığında, takvimde adınıza randevu açıldığında', false],
        'other'                => ['Diğer klinik bildirimleri', 'Yukarıdakilere girmeyen klinik bildirimleri', true],
    ];
    /** Kapatılamayan, her zaman anında giden e-postalar (ekranda kilitli gösterilir). */
    public const IMPORTANT = [
        ['Hesap, şifre ve güvenlik', 'Hesap etkinleştirme, şifre ve bildirim adresi doğrulama'],
        ['Abonelik ve ödeme', 'Abonelik bitiş hatırlatmaları ve ödeme bildirimleri'],
        ['Destek yanıtları', 'VetZimo destek ekibinin talebinize yanıtı'],
        ['ACİL evden takip gözlemi', 'Hasta sahibinin bildirdiği acil durum: gecikmemesi için her zaman anında'],
    ];
    public const MODES = ['instant', 'digest', 'off'];
    private const DEFAULT_DIGEST = '08:30';
    public const DEFAULT_BOSS = '20:00';

    private static bool $ready = false;
    private array $cache = [];

    public function __construct(private readonly PDO $db) {}

    public function ensure(): void
    {
        if (self::$ready) return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_mail_pref (
            partner_id VARCHAR(80) NOT NULL PRIMARY KEY,
            prefs TEXT NOT NULL,
            last_digest CHAR(10) NOT NULL DEFAULT '',
            updated_at INT UNSIGNED NOT NULL DEFAULT 0,
            boss_on TINYINT(1) NOT NULL DEFAULT 1,
            boss_at CHAR(5) NOT NULL DEFAULT '20:00',
            last_boss VARCHAR(16) NOT NULL DEFAULT ''
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        // Önceki sürümde oluşturulmuş tabloya patron raporu sütunları eklenir (bir kez; varsa dokunulmaz).
        $has = $this->db->query("SHOW COLUMNS FROM clinic_mail_pref LIKE 'last_boss'")->fetch();
        if (!$has) {
            try {
                $this->db->exec("ALTER TABLE clinic_mail_pref ADD COLUMN boss_on TINYINT(1) NOT NULL DEFAULT 1, ADD COLUMN boss_at CHAR(5) NOT NULL DEFAULT '20:00',
                    ADD COLUMN last_boss VARCHAR(16) NOT NULL DEFAULT ''");
            } catch (\PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) !== 1060) throw $e; } // aynı anda başka süreç ekledi
        }
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_mail_digest (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            partner_id VARCHAR(80) NOT NULL,
            dedupe CHAR(64) NOT NULL,
            category VARCHAR(40) NOT NULL,
            title VARCHAR(200) NOT NULL,
            target VARCHAR(500) NOT NULL DEFAULT '',
            created_at INT UNSIGNED NOT NULL,
            sent_at INT UNSIGNED NULL,
            UNIQUE KEY clinic_mail_digest_dedupe (partner_id, dedupe),
            KEY clinic_mail_digest_pending (sent_at, partner_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        self::$ready = true;
    }

    public static function defaults(): array
    {
        return ['cats' => array_fill_keys(array_keys(self::CATEGORIES), 'instant'), 'digestAt' => self::DEFAULT_DIGEST,
            'window' => ['on' => false, 'from' => '08:00', 'to' => '20:00'], 'boss' => ['on' => true, 'at' => self::DEFAULT_BOSS]];
    }

    public function load(string $partner): array
    {
        if (isset($this->cache[$partner])) return $this->cache[$partner];
        $out = self::defaults();
        try {
            $this->ensure();
            $q = $this->db->prepare('SELECT prefs FROM clinic_mail_pref WHERE partner_id=?');
            $q->execute([$partner]);
            $saved = json_decode((string)$q->fetchColumn(), true);
            if (is_array($saved)) $out = self::normalize($saved, $out);
        } catch (\PDOException) {}
        return $this->cache[$partner] = $out;
    }

    private static function time(mixed $v, string $fallback): string
    {
        return is_string($v) && preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $v) ? $v : $fallback;
    }

    /** Kayıtlı/girilen tercihleri bilinen alanlara indirger (bilinmeyen tür, kip ve saat kabul edilmez). */
    private static function normalize(array $in, array $base, bool $strict = false): array
    {
        foreach ((array)($in['cats'] ?? []) as $k => $m) {
            if (!isset(self::CATEGORIES[$k])) { if ($strict) throw new RuntimeException('Bilinmeyen e-posta türü.', 422); continue; }
            if (!in_array($m, self::MODES, true) || ($m === 'digest' && !self::CATEGORIES[$k][2])) { if ($strict) throw new RuntimeException('Gönderim seçimi geçersiz.', 422); continue; }
            $base['cats'][$k] = $m;
        }
        if ($strict && isset($in['digestAt']) && self::time($in['digestAt'], '') === '') throw new RuntimeException('Özet saati geçersiz.', 422);
        $base['digestAt'] = self::time($in['digestAt'] ?? null, $base['digestAt']);
        $w = (array)($in['window'] ?? []);
        if ($strict && !empty($w['on']) && (self::time($w['from'] ?? null, '') === '' || self::time($w['to'] ?? null, '') === '' || $w['from'] === $w['to']))
            throw new RuntimeException('Gönderim saatleri geçersiz.', 422);
        $base['window'] = ['on' => !empty($w['on']), 'from' => self::time($w['from'] ?? null, $base['window']['from']), 'to' => self::time($w['to'] ?? null, $base['window']['to'])];
        if (isset($in['boss'])) {
            $b = (array)$in['boss'];
            if ($strict && isset($b['at']) && self::time($b['at'], '') === '') throw new RuntimeException('Patron raporu saati geçersiz.', 422);
            $base['boss'] = ['on' => array_key_exists('on', $b) ? !empty($b['on']) : $base['boss']['on'], 'at' => self::time($b['at'] ?? null, $base['boss']['at'])];
        }
        return $base;
    }

    public function save(string $partner, object $body, int $now): array
    {
        $prefs = self::normalize(json_decode(json_encode($body, JSON_THROW_ON_ERROR), true) ?: [], self::defaults(), true);
        $this->ensure();
        $this->db->prepare('INSERT INTO clinic_mail_pref(partner_id,prefs,updated_at,boss_on,boss_at) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE prefs=VALUES(prefs),updated_at=VALUES(updated_at),boss_on=VALUES(boss_on),boss_at=VALUES(boss_at)')
            ->execute([$partner, json_encode($prefs, JSON_THROW_ON_ERROR), $now, $prefs['boss']['on'] ? 1 : 0, $prefs['boss']['at']]);
        unset($this->cache[$partner]);
        return $this->view($partner);
    }

    /** Ayar ekranı: türler, önemli (kilitli) e-postalar, bekleyen özet sayısı. */
    public function view(string $partner): array
    {
        $prefs = $this->load($partner);
        $pending = 0;
        try {
            $q = $this->db->prepare('SELECT COUNT(*) FROM clinic_mail_digest WHERE partner_id=? AND sent_at IS NULL');
            $q->execute([$partner]); $pending = (int)$q->fetchColumn();
        } catch (\PDOException) {}
        $cats = [];
        foreach (self::CATEGORIES as $k => [$label, $text, $digest]) $cats[] = ['key' => $k, 'label' => $label, 'text' => $text, 'digest' => $digest, 'mode' => $prefs['cats'][$k]];
        return ['categories' => $cats, 'important' => array_map(static fn($r) => ['label' => $r[0], 'text' => $r[1]], self::IMPORTANT),
            'digestAt' => $prefs['digestAt'], 'window' => $prefs['window'], 'pendingDigest' => $pending, 'boss' => $prefs['boss']];
    }

    /** Klinik bildirim kaydının e-posta türü; 'important' kapatılamaz. */
    public static function category(string $kind, string $title, string $target): string
    {
        $t = mb_strtolower($title, 'UTF-8');
        return match (true) {
            // "Evden Takip · ACİL gözlem": büyük İ küçültülünce "i̇" olur, bu yüzden özgün başlıkta aranır.
            str_starts_with($t, 'evden takip') && (str_contains($title, 'ACİL') || str_contains($title, 'ACIL') || str_contains($t, 'acil')) => 'important',
            str_starts_with($t, 'evden takip') => 'homecare',
            in_array($kind, ['visit_clinic', 'native_visit_clinic'], true) || str_starts_with($t, 'evde hizmet') => 'homeVisits',
            str_starts_with($t, 'web randevusu') || (str_contains($t, 'randevu') && str_contains($target, '/appointments/web-')) => 'webBooking',
            str_starts_with($t, 'yeni randevu') => 'appointmentsNew',
            str_starts_with($t, 'yaklaşan randevu') => 'appointmentsUpcoming',
            str_contains($t, 'randevu') => 'appointmentsChanged',
            str_contains($t, 'aşı') || str_contains($t, 'takip uyarısı') => 'vaccines',
            str_contains($t, 'konaklama') || str_contains($t, 'yatış') => 'stays',
            str_contains($t, 'kritik stok') => 'stockCritical',
            str_contains($t, 'son kullanma') => 'stockExpiry',
            str_contains($t, 'tetkik') || str_contains($t, 'sonuç') => 'labs',
            default => 'other',
        };
    }

    private static function local(int $now): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'));
    }

    /** Gönderim saatleri içinde mi? Değilse bir sonraki başlangıcın zaman damgası döner. */
    public static function windowWait(array $window, int $now): ?int
    {
        if (empty($window['on'])) return null;
        $local = self::local($now);
        $t = $local->format('H:i');
        $from = $window['from']; $to = $window['to'];
        $inside = $from <= $to ? ($t >= $from && $t < $to) : ($t >= $from || $t < $to);
        if ($inside) return null;
        [$h, $m] = array_map('intval', explode(':', $from));
        $start = $local->setTime($h, $m);
        if ($start->getTimestamp() <= $now) $start = $start->modify('+1 day');
        return $start->getTimestamp();
    }

    /**
     * Bir e-postanın ne olacağı: ['send'] · ['hold', zaman] · ['digest'] · ['off'].
     * Önemli tür her zaman 'send'.
     */
    public function decide(string $partner, string $category, int $now): array
    {
        if ($category === 'important') return ['send'];
        $prefs = $this->load($partner);
        $mode = $prefs['cats'][$category] ?? 'instant';
        if ($mode === 'off') return ['off'];
        if ($mode === 'digest') return ['digest'];
        $wait = self::windowWait($prefs['window'], $now);
        return $wait === null ? ['send'] : ['hold', $wait];
    }

    public function addDigest(string $partner, string $category, string $title, string $target, string $key, int $now): void
    {
        $this->ensure();
        $this->db->prepare('INSERT IGNORE INTO clinic_mail_digest(partner_id,dedupe,category,title,target,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$partner, hash('sha256', $key), $category, mb_substr($title, 0, 200, 'UTF-8'), mb_substr($target, 0, 500, 'UTF-8'), $now]);
    }

    /**
     * Özet saati gelen bayilerin bekleyen kayıtlarını tek e-postada toplar. $recipient(partner) => [Notifications, e-posta] .
     * Aynı gün ikinci özet gitmez; gönderilemezse kayıtlar bekler ve sonraki çalışmada yeniden denenir.
     * @return int gönderilen özet e-postası sayısı
     */
    public function sendDigests(callable $recipient, string $origin, int $now, int $limit = 100): int
    {
        try {
            $this->ensure();
            $local = self::local($now);
            $today = $local->format('Y-m-d');
            // Bugün özeti gitmiş bayiler sırayı tutmaz: binlerce bayide bekleyenler her çalışmada ilerler.
            $q = $this->db->prepare('SELECT DISTINCT d.partner_id FROM clinic_mail_digest d LEFT JOIN clinic_mail_pref p ON p.partner_id=d.partner_id
                WHERE d.sent_at IS NULL AND (p.last_digest IS NULL OR p.last_digest<>?) LIMIT '.max(1, min(1000, $limit)));
            $q->execute([$today]);
            $partners = $q->fetchAll(PDO::FETCH_COLUMN);
        } catch (\PDOException) { return 0; }
        $sent = 0;
        foreach ($partners as $partner) {
            $prefs = $this->load($partner);
            if ($local->format('H:i') < $prefs['digestAt']) continue;
            $q = $this->db->prepare('SELECT last_digest FROM clinic_mail_pref WHERE partner_id=?');
            $q->execute([$partner]);
            $previous = $q->fetchColumn();
            if ((string)$previous === $today) continue;
            // Özet saatine kadar biriken kayıtlar gider; saatten sonra gelenler ertesi günün özetine kalır.
            [$h, $m] = array_map('intval', explode(':', $prefs['digestAt']));
            $cutoff = $local->setTime($h, $m)->getTimestamp();
            $rows = $this->db->prepare('SELECT id,category,title,target FROM clinic_mail_digest WHERE partner_id=? AND sent_at IS NULL AND created_at<=? ORDER BY id LIMIT 2000');
            $rows->execute([$partner, $cutoff]);
            $rows = $rows->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) continue;
            // Aynı anda çalışan iki zamanlanmış görev aynı özeti iki kez göndermesin: günü önce atomik olarak sahiplen.
            $this->db->prepare('INSERT IGNORE INTO clinic_mail_pref(partner_id,prefs,updated_at,boss_on,boss_at) VALUES (?,?,?,?,?)')
                ->execute([$partner, json_encode($prefs), $now, $prefs['boss']['on'] ? 1 : 0, $prefs['boss']['at']]);
            $claim = $this->db->prepare('UPDATE clinic_mail_pref SET last_digest=? WHERE partner_id=? AND last_digest<>?');
            $claim->execute([$today, $partner, $today]);
            if ($claim->rowCount() !== 1) continue;
            $release = fn() => $this->db->prepare('UPDATE clinic_mail_pref SET last_digest=? WHERE partner_id=? AND last_digest=?')->execute([(string)($previous ?: ''), $partner, $today]);
            try {
                [$mailer, $email, $clinic] = $recipient($partner);
                if (!$mailer || !$email) { $release(); continue; }
                $groups = [];
                foreach ($rows as $r) $groups[$r['category']][] = $r;
                $base = rtrim($origin, '/');
                $lines = [($clinic !== '' ? $clinic.' · ' : '').'Günlük e-posta özeti · '.$local->format('d.m.Y'), '', count($rows).' bildirim bu özette toplandı.', ''];
                foreach (array_keys(self::CATEGORIES) as $cat) {
                    if (empty($groups[$cat])) continue;
                    $lines[] = self::CATEGORIES[$cat][0].' ('.count($groups[$cat]).')';
                    foreach (array_slice($groups[$cat], 0, 15) as $r) $lines[] = '• '.$r['title'].($r['target'] !== '' ? ' — '.(str_starts_with($r['target'], 'http') ? $r['target'] : $base.$r['target']) : '');
                    if (count($groups[$cat]) > 15) $lines[] = '… ve '.(count($groups[$cat]) - 15).' kayıt daha.';
                    $lines[] = '';
                }
                $lines[] = 'Hangi e-postaların anında, özet olarak geleceğini veya hiç gelmeyeceğini Ayarlar › Bildirimler › E-posta ayarları bölümünden değiştirebilirsiniz: '.$base.'/clinic#bildirim-epostasi';
                $mailer->send('smtp', $email, 'VetZimo — Günlük özet ('.count($rows).' bildirim)', implode("\n", $lines), true);
            } catch (\Throwable $e) {
                $release();
                if ($e->getCode() !== 429) error_log('VetZimo günlük e-posta özeti yeniden denenecek: '.get_class($e));
                continue;
            }
            $ids = array_column($rows, 'id');
            $this->db->prepare('UPDATE clinic_mail_digest SET sent_at=? WHERE id IN ('.implode(',', array_fill(0, count($ids), '?')).')')->execute([$now, ...$ids]);
            $sent++;
        }
        if (random_int(1, 40) === 1) $this->db->prepare('DELETE FROM clinic_mail_digest WHERE sent_at IS NOT NULL AND sent_at<? LIMIT 2000')->execute([$now - 30 * 86400]);
        return $sent;
    }
}
