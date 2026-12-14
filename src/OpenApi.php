<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Açık API (1. aşama: salt okuma) ve giden webhook'lar.
 *
 * Güvenlik ilkeleri:
 *  - Yalnız GET. Hiçbir uç nokta veri yazmaz, silmez.
 *  - Anahtar yalnız bir kez gösterilir; sunucuda SHA-256 özeti saklanır (düz metin hiçbir yerde tutulmaz).
 *  - Anahtar oluşturmak: bayi yöneticisi + şifre + (açıksa) iki adımlı doğrulama kodu + API koşullarının onayı.
 *  - Kapsam (scope) ile yalnız seçilen veri; iletişim bilgisi (telefon/e-posta/adres) ve muayene ayrı, hassas kapsamdır.
 *    T.C. kimlik no, notlar, fotoğraflar ve serbest metinler API'den hiç verilmez.
 *  - IP izin listesi, şube kısıtı, son kullanma tarihi, dakikalık/günlük istek sınırı, her isteğin kaydı.
 *  - Ücretli ve aktif abonelik + paket özelliği (openApi) gerekir; demo/deneme hesaplarında kapalı.
 *  - Anahtarı oluşturan yöneticinin üyeliği kaldırılır/devre dışı bırakılırsa anahtar kendiliğinden iptal olur.
 *  - Webhook'lar yalnız olay türü ve kayıt kimliği taşır (kişisel veri göndermez), HMAC-SHA256 ile imzalanır,
 *    yalnız https ve herkese açık IP'lere gider (iç ağ/SSRF engeli, DNS sabitleme, yönlendirme izlenmez).
 */
final class OpenApi
{
    public const SCOPES = [
        'clinic:read' => 'Klinik ve şube bilgisi',
        'patients:read' => 'Hastalar (ad, tür, ırk, cinsiyet, doğum, çip)',
        'clients:read' => 'Hasta sahipleri (ad, ileti izni)',
        'clients:contact' => 'Hasta sahibi iletişim bilgisi (telefon, e-posta, adres)',
        'appointments:read' => 'Randevular',
        'vaccines:read' => 'Aşı ve takip planı',
        'exams:read' => 'Muayene özeti (tarih, başlık, ateş, kilo)',
        'sales:read' => 'Satışlar',
        'collections:read' => 'Tahsilatlar',
        'products:read' => 'Ürün, hizmet ve stok',
    ];
    /** KVKK açısından hassas: oluştururken ayrıca onaylatılır, ekranda uyarıyla gösterilir. */
    public const SENSITIVE = ['clients:contact', 'exams:read'];
    /** API kaynağı => klinik koleksiyonu */
    public const RESOURCES = [
        'patients' => 'patients', 'clients' => 'clients', 'appointments' => 'appointments', 'vaccines' => 'followups',
        'exams' => 'exams', 'sales' => 'sales', 'collections' => 'collections', 'products' => 'products',
    ];
    public const MAX_KEYS = 5;
    public const MAX_HOOKS = 5;
    public const PER_MINUTE = 60;
    public const PER_DAY = 10000;
    public const PAGE_MAX = 100;
    public const TERMS_VERSION = '2026-12';
    private const ATTEMPTS = 8;
    private const DISABLE_AFTER = 50;

    public function __construct(private readonly PDO $db, private readonly string $secretKey = '') {}

    // ------------------------------------------------------------------ şema
    public static function ensure(PDO $db): void
    {
        static $done = [];
        $k = spl_object_id($db);
        if (isset($done[$k])) return;
        $db->exec("CREATE TABLE IF NOT EXISTS api_key (id CHAR(32) NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, name VARCHAR(80) NOT NULL,
            prefix CHAR(12) CHARACTER SET ascii NOT NULL, secret_hash BINARY(32) NOT NULL, scopes TEXT NOT NULL, ip_allow TEXT NOT NULL, branch_id VARCHAR(80) NOT NULL DEFAULT '',
            created_by VARCHAR(80) NOT NULL, created_name VARCHAR(160) NOT NULL DEFAULT '', created_at INT UNSIGNED NOT NULL, terms_at INT UNSIGNED NOT NULL, terms_ip VARCHAR(45) NOT NULL DEFAULT '',
            expires_at INT UNSIGNED NULL, last_used_at INT UNSIGNED NULL, last_ip VARCHAR(45) NOT NULL DEFAULT '', revoked_at INT UNSIGNED NULL, revoked_reason VARCHAR(40) NOT NULL DEFAULT '',
            UNIQUE KEY api_key_prefix (prefix), KEY api_key_partner (partner_id, revoked_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS api_rate (key_id CHAR(32) NOT NULL, bucket VARCHAR(16) CHARACTER SET ascii NOT NULL, hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (key_id, bucket)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS api_request_log (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, key_id CHAR(32) NOT NULL DEFAULT '',
            at INT UNSIGNED NOT NULL, method VARCHAR(8) NOT NULL, path VARCHAR(160) NOT NULL, status SMALLINT UNSIGNED NOT NULL, ip VARCHAR(45) NOT NULL DEFAULT '', rows_out INT UNSIGNED NOT NULL DEFAULT 0,
            ms INT UNSIGNED NOT NULL DEFAULT 0, KEY api_log_partner (partner_id, at), KEY api_log_at (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS api_webhook (id CHAR(32) NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, url VARCHAR(500) NOT NULL, events TEXT NOT NULL,
            branch_id VARCHAR(80) NOT NULL DEFAULT '', secret_box TEXT NOT NULL, created_by VARCHAR(80) NOT NULL, created_at INT UNSIGNED NOT NULL, cursor_rev INT UNSIGNED NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1, failures INT UNSIGNED NOT NULL DEFAULT 0, disabled_reason VARCHAR(160) NOT NULL DEFAULT '', last_status SMALLINT NOT NULL DEFAULT 0,
            last_at INT UNSIGNED NULL, KEY api_hook_partner (partner_id), KEY api_hook_active (active)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS api_webhook_delivery (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, hook_id CHAR(32) NOT NULL, partner_id VARCHAR(80) NOT NULL,
            event_id CHAR(32) CHARACTER SET ascii NOT NULL, type VARCHAR(60) NOT NULL, payload TEXT NOT NULL, attempts TINYINT UNSIGNED NOT NULL DEFAULT 0, next_at INT UNSIGNED NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'pending', last_code SMALLINT NOT NULL DEFAULT 0, created_at INT UNSIGNED NOT NULL, sent_at INT UNSIGNED NULL,
            UNIQUE KEY api_delivery_event (hook_id, event_id), KEY api_delivery_due (status, next_at), KEY api_delivery_hook (hook_id, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done[$k] = true;
    }

    // ------------------------------------------------------------------ uygunluk
    /**
     * API bu bayi için açık mı? Ücretli, bugün geçerli abonelik (deneme değil) ve paket özelliği.
     * @return array{ok:bool,reason:string}
     */
    public function eligible(string $partner, ?int $now = null): array
    {
        $day = (new \DateTimeImmutable('@'.($now ?? time())))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
        $q = $this->db->prepare("SELECT s.kind, p.settings FROM clinic_subscription s LEFT JOIN clinic_package_settings p ON p.plan_id=s.plan_id
            WHERE s.partner_id=? AND s.starts_on<=? AND s.ends_on>=? ORDER BY (s.kind='upgrade') DESC, s.starts_on DESC, s.id DESC LIMIT 1");
        try { $q->execute([$partner, $day, $day]); $row = $q->fetch(PDO::FETCH_ASSOC); }
        catch (\PDOException) { $row = false; }
        if (!$row) return ['ok' => false, 'reason' => 'Aktif ücretli abonelik gerekli.'];
        if ($row['kind'] === 'trial') return ['ok' => false, 'reason' => 'API erişimi ücretli versiyona entegre edilmiştir.'];
        $settings = json_decode((string)$row['settings'], true);
        if (is_array($settings) && (($settings['capabilities']['openApi'] ?? true) === false)) return ['ok' => false, 'reason' => 'API erişimi paketinizde kapalı.'];
        return ['ok' => true, 'reason' => ''];
    }

    private static function manager(array $actor): void
    {
        if (($actor['role'] ?? '') !== 'dealer' || ($actor['partner_id'] ?? '') === '') throw new RuntimeException('API erişimini yalnız bayi yöneticisi yönetebilir.', 403);
    }

    private function lockPartner(string $partner): void
    {
        $q = $this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE');
        $q->execute([$partner]);
        $q->fetch();
    }

    // ------------------------------------------------------------------ yönetim ekranı
    public function overview(array $actor, int $now): array
    {
        self::manager($actor);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $keys = $this->db->prepare('SELECT id,name,prefix,scopes,ip_allow,branch_id,created_name,created_at,expires_at,last_used_at,last_ip,revoked_at,revoked_reason FROM api_key WHERE partner_id=? ORDER BY revoked_at IS NOT NULL, created_at DESC LIMIT 50');
        $keys->execute([$partner]);
        $outKeys = [];
        foreach ($keys->fetchAll(PDO::FETCH_ASSOC) as $k) {
            $state = $k['revoked_at'] !== null ? 'revoked' : (($k['expires_at'] !== null && (int)$k['expires_at'] <= $now) ? 'expired' : 'active');
            $outKeys[] = ['id' => $k['id'], 'name' => $k['name'], 'hint' => 'vz_live_'.$k['prefix'].'_••••', 'scopes' => json_decode($k['scopes'], true) ?: [],
                'ips' => json_decode($k['ip_allow'], true) ?: [], 'branch' => $k['branch_id'], 'createdBy' => $k['created_name'], 'createdAt' => (int)$k['created_at'],
                'expiresAt' => $k['expires_at'] === null ? null : (int)$k['expires_at'], 'lastUsedAt' => $k['last_used_at'] === null ? null : (int)$k['last_used_at'],
                'lastIp' => $k['last_ip'], 'state' => $state, 'revokedReason' => $k['revoked_reason']];
        }
        $hooks = $this->db->prepare('SELECT id,url,events,branch_id,created_at,active,failures,disabled_reason,last_status,last_at FROM api_webhook WHERE partner_id=? ORDER BY created_at DESC');
        $hooks->execute([$partner]);
        $outHooks = [];
        foreach ($hooks->fetchAll(PDO::FETCH_ASSOC) as $h) {
            $c = $this->db->prepare("SELECT status, COUNT(*) FROM api_webhook_delivery WHERE hook_id=? AND created_at>? GROUP BY status");
            $c->execute([$h['id'], $now - 7 * 86400]);
            $outHooks[] = ['id' => $h['id'], 'url' => $h['url'], 'events' => json_decode($h['events'], true) ?: [], 'branch' => $h['branch_id'], 'createdAt' => (int)$h['created_at'],
                'active' => (bool)$h['active'], 'failures' => (int)$h['failures'], 'disabledReason' => $h['disabled_reason'], 'lastStatus' => (int)$h['last_status'],
                'lastAt' => $h['last_at'] === null ? null : (int)$h['last_at'], 'week' => array_map('intval', $c->fetchAll(PDO::FETCH_KEY_PAIR))];
        }
        // Son 14 gün istek grafiği + son 50 istek
        $from = $now - 14 * 86400;
        $d = $this->db->prepare("SELECT FLOOR((at+10800)/86400) AS d, COUNT(*) AS n, SUM(status>=400) AS e FROM api_request_log WHERE partner_id=? AND at>? GROUP BY d ORDER BY d");
        $d->execute([$partner, $from]);
        $days = [];
        foreach ($d->fetchAll(PDO::FETCH_ASSOC) as $r) $days[] = ['day' => gmdate('Y-m-d', (int)$r['d'] * 86400), 'requests' => (int)$r['n'], 'errors' => (int)$r['e']];
        $l = $this->db->prepare('SELECT l.at,l.method,l.path,l.status,l.ip,l.rows_out,l.ms,k.name FROM api_request_log l LEFT JOIN api_key k ON k.id=l.key_id WHERE l.partner_id=? ORDER BY l.at DESC, l.id DESC LIMIT 50');
        $l->execute([$partner]);
        $log = array_map(static fn($r) => ['at' => (int)$r['at'], 'method' => $r['method'], 'path' => $r['path'], 'status' => (int)$r['status'], 'ip' => $r['ip'],
            'rows' => (int)$r['rows_out'], 'ms' => (int)$r['ms'], 'key' => (string)($r['name'] ?? '')], $l->fetchAll(PDO::FETCH_ASSOC));
        $branches = [];
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) if (is_object($b) && isset($b->id)) $branches[] = ['id' => (string)$b->id, 'name' => (string)($b->name ?? $b->id)];
        $el = $this->eligible($partner, $now);
        return ['eligible' => $el['ok'], 'reason' => $el['reason'], 'keys' => $outKeys, 'hooks' => $outHooks, 'usage' => $days, 'log' => $log,
            'scopes' => self::SCOPES, 'sensitive' => self::SENSITIVE, 'events' => array_keys(self::RESOURCES), 'branches' => $branches,
            'limits' => ['perMinute' => self::PER_MINUTE, 'perDay' => self::PER_DAY, 'page' => self::PAGE_MAX, 'keys' => self::MAX_KEYS, 'hooks' => self::MAX_HOOKS],
            'terms' => self::TERMS_VERSION, 'twoFactor' => $this->secretKey !== '' && (new TeamTotp($this->db, $this->secretKey))->enabled((string)$actor['account_id'])];
    }

    /** Şifre ve (açıksa) iki adımlı doğrulama kodu ile kimliği bu istekte doğrular. */
    private function verify(array $actor, array $cookies, object $b, int $now): void
    {
        $password = is_string($b->password ?? null) ? $b->password : '';
        if ($password === '') throw new RuntimeException('Şifrenizi girin.', 422);
        (new IdentityApi($this->db))->reauth($cookies, $actor, $password, $now);
        if ($this->secretKey !== '') {
            $totp = new TeamTotp($this->db, $this->secretKey);
            if ($totp->enabled((string)$actor['account_id'])) {
                $code = preg_replace('/\D/', '', (string)($b->code ?? '')) ?? '';
                if ($code === '' || !$totp->pass((string)$actor['account_id'], $code, $now)) throw new RuntimeException('İki adımlı doğrulama kodu hatalı.', 403);
            }
        }
    }

    /** @return list<string> */
    private static function ips(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach ((array)$list as $ip) {
            $ip = trim((string)$ip);
            if ($ip === '') continue;
            [$addr, $bits] = array_pad(explode('/', $ip, 2), 2, null);
            $v4 = filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $v6 = !$v4 && filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            if (!$v4 && !$v6) throw new RuntimeException('IP adresi geçersiz: '.mb_substr($ip, 0, 60), 422);
            if ($bits !== null && (!ctype_digit($bits) || (int)$bits > ($v4 ? 32 : 128) || (int)$bits < ($v4 ? 8 : 16))) throw new RuntimeException('IP aralığı geçersiz: '.mb_substr($ip, 0, 60), 422);
            $out[strtolower($ip)] = true;
        }
        if (count($out) > 20) throw new RuntimeException('En fazla 20 IP adresi eklenebilir.', 422);
        return array_keys($out);
    }

    private function branchOk(string $partner, string $branch): bool
    {
        if ($branch === '') return true;
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) if (is_object($b) && (string)($b->id ?? '') === $branch) return true;
        return false;
    }

    public function createKey(array $actor, array $cookies, object $b, string $ip, int $now): array
    {
        self::manager($actor);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $el = $this->eligible($partner, $now);
        if (!$el['ok']) throw new RuntimeException($el['reason'], 403);
        $name = trim(preg_replace('/\s+/u', ' ', (string)($b->name ?? '')) ?? '');
        if ($name === '' || mb_strlen($name) > 80) throw new RuntimeException('Anahtara 1-80 karakterlik bir ad verin (ör. Muhasebe yazılımı).', 422);
        $scopes = array_values(array_unique(array_filter((array)($b->scopes ?? []), static fn($s) => is_string($s) && isset(self::SCOPES[$s]))));
        if (!$scopes) throw new RuntimeException('En az bir izin (kapsam) seçin.', 422);
        if (in_array('clients:contact', $scopes, true) && !in_array('clients:read', $scopes, true)) $scopes[] = 'clients:read';
        if (array_intersect($scopes, self::SENSITIVE) && ($b->sensitiveOk ?? false) !== true) throw new RuntimeException('Hassas veri izinleri için ayrıca onay verin.', 422);
        if (($b->terms ?? false) !== true) throw new RuntimeException('API kullanım ve veri sorumluluğu koşullarını onaylayın.', 422);
        $ips = self::ips($b->ips ?? []);
        $branch = is_string($b->branch ?? null) ? $b->branch : '';
        if (!$this->branchOk($partner, $branch)) throw new RuntimeException('Şube bulunamadı.', 422);
        $days = (int)($b->days ?? 365);
        if (!in_array($days, [0, 30, 90, 180, 365], true)) throw new RuntimeException('Geçerlilik süresini seçin.', 422);
        $this->verify($actor, $cookies, $b, $now);
        $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $rand = static function (int $n) use ($alphabet): string { $s = ''; for ($i = 0; $i < $n; $i++) $s .= $alphabet[random_int(0, strlen($alphabet) - 1)]; return $s; };
        $this->db->beginTransaction();
        try {
            $this->lockPartner($partner);
            $c = $this->db->prepare('SELECT COUNT(*) FROM api_key WHERE partner_id=? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at>?)');
            $c->execute([$partner, $now]);
            if ((int)$c->fetchColumn() >= self::MAX_KEYS) throw new RuntimeException('En fazla '.self::MAX_KEYS.' etkin anahtar olabilir. Kullanmadığınızı iptal edin.', 409);
            $id = bin2hex(random_bytes(16));
            $prefix = strtolower($rand(12));
            $secret = $rand(40);
            $this->db->prepare('INSERT INTO api_key(id,partner_id,name,prefix,secret_hash,scopes,ip_allow,branch_id,created_by,created_name,created_at,terms_at,terms_ip,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $partner, $name, $prefix, hash('sha256', $secret, true), json_encode($scopes), json_encode($ips), $branch, (string)$actor['membership_id'],
                    mb_substr((string)($actor['name'] ?? ''), 0, 160), $now, $now, mb_substr($ip, 0, 45), $days ? $now + $days * 86400 : null]);
            $this->audit($actor, 'api.key.create');
            $this->db->commit();
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        return ['token' => 'vz_live_'.$prefix.'_'.$secret, 'id' => $id, 'overview' => $this->overview($actor, $now)];
    }

    public function revokeKey(array $actor, object $b, int $now): array
    {
        self::manager($actor);
        self::ensure($this->db);
        $q = $this->db->prepare("UPDATE api_key SET revoked_at=?, revoked_reason='manual' WHERE id=? AND partner_id=? AND revoked_at IS NULL");
        $q->execute([$now, (string)($b->id ?? ''), (string)$actor['partner_id']]);
        if (!$q->rowCount()) throw new RuntimeException('Anahtar bulunamadı.', 404);
        $this->audit($actor, 'api.key.revoke');
        return $this->overview($actor, $now);
    }

    /** Webhook adresi: yalnız https, standart port, kullanıcı adı/şifre yok, IP değil alan adı, herkese açık adrese çözülmeli. */
    public static function safeUrl(string $url, ?callable $resolve = null): ?array
    {
        if (strlen($url) > 500 || !preg_match('~\Ahttps://~i', $url)) return null;
        $p = parse_url($url);
        if (!is_array($p) || isset($p['user']) || isset($p['pass']) || empty($p['host'])) return null;
        if (isset($p['port']) && (int)$p['port'] !== 443) return null;
        $host = strtolower($p['host']);
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) return null;
        if (!preg_match('/\A(?=.{4,253}\z)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $host)) return null;
        if (preg_match('/(\.local|\.internal|\.localhost|\.lan|\.home|\.corp)\z/', $host)) return null;
        $ips = $resolve ? $resolve($host) : (gethostbynamel($host) ?: []);
        if (!$ips) return null;
        foreach ($ips as $ip) if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return null;
        return ['host' => $host, 'ip' => $ips[0]];
    }

    public function createHook(array $actor, array $cookies, object $b, int $now, ?callable $resolve = null): array
    {
        self::manager($actor);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $el = $this->eligible($partner, $now);
        if (!$el['ok']) throw new RuntimeException($el['reason'], 403);
        $url = trim((string)($b->url ?? ''));
        if (!self::safeUrl($url, $resolve)) throw new RuntimeException('Webhook adresi https:// ile başlayan, herkese açık bir alan adı olmalı (iç ağ ve IP adresi kabul edilmez).', 422);
        $events = array_values(array_unique(array_filter((array)($b->events ?? []), static fn($e) => is_string($e) && isset(self::RESOURCES[$e]))));
        if (!$events) throw new RuntimeException('En az bir olay seçin.', 422);
        $branch = is_string($b->branch ?? null) ? $b->branch : '';
        if (!$this->branchOk($partner, $branch)) throw new RuntimeException('Şube bulunamadı.', 422);
        if ($this->secretKey === '') throw new RuntimeException('Sunucu şifreleme anahtarı tanımlı değil.', 503);
        $this->verify($actor, $cookies, $b, $now);
        $secret = 'whsec_'.rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
        $rev = (new WorkspaceRepository($this->db))->revision('partner:'.$partner);
        $this->db->beginTransaction();
        try {
            $this->lockPartner($partner);
            $c = $this->db->prepare('SELECT COUNT(*) FROM api_webhook WHERE partner_id=?');
            $c->execute([$partner]);
            if ((int)$c->fetchColumn() >= self::MAX_HOOKS) throw new RuntimeException('En fazla '.self::MAX_HOOKS.' webhook eklenebilir.', 409);
            $id = bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO api_webhook(id,partner_id,url,events,branch_id,secret_box,created_by,created_at,cursor_rev) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $partner, $url, json_encode($events), $branch, Totp::encrypt($secret, $this->secretKey), (string)$actor['membership_id'], $now, $rev]);
            $this->audit($actor, 'api.webhook.create');
            $this->db->commit();
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        return ['secret' => $secret, 'id' => $id, 'overview' => $this->overview($actor, $now)];
    }

    public function hookAction(array $actor, string $action, object $b, int $now): array
    {
        self::manager($actor);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $id = (string)($b->id ?? '');
        $q = $this->db->prepare('SELECT id,cursor_rev FROM api_webhook WHERE id=? AND partner_id=?');
        $q->execute([$id, $partner]);
        if (!$q->fetch()) throw new RuntimeException('Webhook bulunamadı.', 404);
        if ($action === 'delete') {
            $this->db->prepare('DELETE FROM api_webhook_delivery WHERE hook_id=?')->execute([$id]);
            $this->db->prepare('DELETE FROM api_webhook WHERE id=?')->execute([$id]);
            $this->audit($actor, 'api.webhook.delete');
        } elseif ($action === 'pause') {
            $this->db->prepare("UPDATE api_webhook SET active=0, disabled_reason='Yönetici durdurdu.' WHERE id=?")->execute([$id]);
        } elseif ($action === 'resume') {
            // Yeniden açılınca kaçırılan eski olaylar toplu gönderilmez; güncel revizyondan devam eder.
            $rev = (new WorkspaceRepository($this->db))->revision('partner:'.$partner);
            $this->db->prepare("UPDATE api_webhook SET active=1, failures=0, disabled_reason='', cursor_rev=GREATEST(cursor_rev,?) WHERE id=?")->execute([$rev, $id]);
        } elseif ($action === 'test') {
            $eid = bin2hex(random_bytes(16));
            $payload = json_encode(['id' => $eid, 'type' => 'ping', 'created' => $now, 'data' => ['message' => 'VetZimo webhook testi']], JSON_UNESCAPED_UNICODE);
            $this->db->prepare('INSERT INTO api_webhook_delivery(hook_id,partner_id,event_id,type,payload,next_at,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$id, $partner, $eid, 'ping', $payload, $now, $now]);
        } else throw new RuntimeException('İstenen işlem bulunamadı.', 404);
        return $this->overview($actor, $now);
    }

    private function audit(array $actor, string $action): void
    {
        try { $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES (?,?,?)')->execute([$actor['partner_id'], $actor['account_id'] ?? '', $action]); }
        catch (\PDOException) {}
    }

    // ------------------------------------------------------------------ API istekleri
    /**
     * @param array<string,string> $headers küçük harfli başlıklar
     * @return array{0:int,1:array<string,string>,2:array<string,mixed>}
     */
    public function serve(string $method, string $path, array $query, array $headers, string $ip, int $now): array
    {
        $t0 = microtime(true);
        self::ensure($this->db);
        $hdr = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        $fail = function (int $code, string $msg, string $partner = '', string $key = '') use (&$hdr, $method, $path, $ip, $now, $t0): array {
            if ($partner !== '') $this->log($partner, $key, $method, $path, $code, $ip, 0, $t0, $now);
            return [$code, $hdr, ['error' => ['status' => $code, 'message' => $msg]]];
        };
        if (!in_array($method, ['GET', 'HEAD'], true)) { $hdr['Allow'] = 'GET'; return $fail(405, 'API yalnız okuma içindir (GET).'); }
        $auth = $headers['authorization'] ?? '';
        $token = preg_match('/\ABearer\s+(\S+)\z/i', $auth, $m) ? $m[1] : (string)($headers['x-api-key'] ?? '');
        if (!preg_match('/\Avz_live_([a-z0-9]{12})_([A-Za-z0-9]{40})\z/', $token, $tm)) {
            $hdr['WWW-Authenticate'] = 'Bearer realm="VetZimo API"';
            return $fail(401, 'Geçerli bir API anahtarı gönderin (Authorization: Bearer vz_live_…).');
        }
        $q = $this->db->prepare('SELECT * FROM api_key WHERE prefix=?');
        $q->execute([$tm[1]]);
        $key = $q->fetch(PDO::FETCH_ASSOC);
        if (!$key || !hash_equals((string)$key['secret_hash'], hash('sha256', $tm[2], true))) {
            $hdr['WWW-Authenticate'] = 'Bearer realm="VetZimo API", error="invalid_token"';
            return $fail(401, 'API anahtarı geçersiz.');
        }
        $partner = (string)$key['partner_id']; $kid = (string)$key['id'];
        if ($key['revoked_at'] !== null) return $fail(401, 'API anahtarı iptal edilmiş.', $partner, $kid);
        if ($key['expires_at'] !== null && (int)$key['expires_at'] <= $now) return $fail(401, 'API anahtarının süresi dolmuş.', $partner, $kid);
        // Oluşturan yönetici ekipten çıkarıldıysa anahtar kendiliğinden kapanır.
        $mem = $this->db->prepare("SELECT 1 FROM identity_membership WHERE id=? AND partner_id=? AND role='dealer' AND status='active'");
        $mem->execute([$key['created_by'], $partner]);
        if (!$mem->fetchColumn()) {
            $this->db->prepare("UPDATE api_key SET revoked_at=?, revoked_reason='creator_removed' WHERE id=? AND revoked_at IS NULL")->execute([$now, $kid]);
            return $fail(401, 'API anahtarı iptal edilmiş.', $partner, $kid);
        }
        $allow = json_decode((string)$key['ip_allow'], true) ?: [];
        if ($allow && !self::ipAllowed($ip, $allow)) return $fail(403, 'Bu IP adresinden erişim izni yok.', $partner, $kid);
        $el = $this->eligible($partner, $now);
        if (!$el['ok']) return $fail(403, $el['reason'], $partner, $kid);
        // İstek sınırı: dakikalık ve günlük
        $tz = new \DateTimeZone('Europe/Istanbul');
        $t = (new \DateTimeImmutable('@'.$now))->setTimezone($tz);
        $mb = 'm'.$t->format('ymdHi'); $dk = 'd'.$t->format('ymd');
        // Her istek kendi sıra numarasını atomik alır (eşzamanlı isteklerde sınır birebir uygulanır).
        $inc = $this->db->prepare('INSERT INTO api_rate(key_id,bucket,hits) VALUES (?,?,1) ON DUPLICATE KEY UPDATE hits=LAST_INSERT_ID(hits+1)');
        $hits = [];
        foreach ([$mb, $dk] as $bk) { $inc->execute([$kid, $bk]); $hits[$bk] = $inc->rowCount() === 1 ? 1 : (int)$this->db->lastInsertId(); }
        $hdr['X-RateLimit-Limit'] = (string)self::PER_MINUTE;
        $hdr['X-RateLimit-Remaining'] = (string)max(0, self::PER_MINUTE - ($hits[$mb] ?? 0));
        $hdr['X-RateLimit-Daily-Remaining'] = (string)max(0, self::PER_DAY - ($hits[$dk] ?? 0));
        if (($hits[$mb] ?? 0) > self::PER_MINUTE) { $hdr['Retry-After'] = (string)(60 - (int)$t->format('s')); return $fail(429, 'Dakikalık istek sınırı aşıldı ('.self::PER_MINUTE.'/dk).', $partner, $kid); }
        if (($hits[$dk] ?? 0) > self::PER_DAY) { $hdr['Retry-After'] = '3600'; return $fail(429, 'Günlük istek sınırı aşıldı ('.self::PER_DAY.'/gün).', $partner, $kid); }
        if ((int)($key['last_used_at'] ?? 0) < $now - 60 || $key['last_ip'] !== $ip) {
            $this->db->prepare('UPDATE api_key SET last_used_at=?, last_ip=? WHERE id=?')->execute([$now, mb_substr($ip, 0, 45), $kid]);
        }
        $scopes = json_decode((string)$key['scopes'], true) ?: [];
        try {
            [$code, $body, $rows] = $this->route($partner, (string)$key['branch_id'], $scopes, $path, $query);
        } catch (RuntimeException $e) {
            $code = $e->getCode() >= 400 && $e->getCode() < 500 ? $e->getCode() : 400;
            return $fail($code, $e->getMessage(), $partner, $kid);
        }
        $this->log($partner, $kid, $method, $path, $code, $ip, $rows, $t0, $now);
        return [$code, $hdr, $body];
    }

    private function log(string $partner, string $key, string $method, string $path, int $code, string $ip, int $rows, float $t0, int $now): void
    {
        try {
            $this->db->prepare('INSERT INTO api_request_log(partner_id,key_id,at,method,path,status,ip,rows_out,ms) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$partner, $key, $now, $method, mb_substr($path, 0, 160), $code, mb_substr($ip, 0, 45), $rows, (int)round((microtime(true) - $t0) * 1000)]);
        } catch (\PDOException) {}
    }

    public static function ipAllowed(string $ip, array $allow): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) return false;
        foreach ($allow as $rule) {
            [$addr, $bits] = array_pad(explode('/', (string)$rule, 2), 2, null);
            $net = @inet_pton($addr);
            if ($net === false || strlen($net) !== strlen($bin)) continue;
            $bits = $bits === null ? strlen($bin) * 8 : (int)$bits;
            $bytes = intdiv($bits, 8); $rest = $bits % 8;
            if (substr($bin, 0, $bytes) !== substr($net, 0, $bytes)) continue;
            if ($rest && ((ord($bin[$bytes]) ^ ord($net[$bytes])) & (0xFF << (8 - $rest)) & 0xFF)) continue;
            return true;
        }
        return false;
    }

    /** @return array{0:int,1:array<string,mixed>,2:int} */
    private function route(string $partner, string $keyBranch, array $scopes, string $path, array $query): array
    {
        $parts = array_values(array_filter(explode('/', substr($path, strlen('/api/v1'))), static fn($s) => $s !== ''));
        if (!$parts) {
            return [200, ['name' => 'VetZimo API', 'version' => 'v1', 'readOnly' => true, 'scopes' => $scopes,
                'resources' => array_values(array_filter(array_keys(self::RESOURCES), static fn($r) => in_array(self::scopeOf($r), $scopes, true))),
                'limits' => ['perMinute' => self::PER_MINUTE, 'perDay' => self::PER_DAY, 'pageMax' => self::PAGE_MAX]], 0];
        }
        $res = $parts[0];
        if ($res === 'clinic' && count($parts) === 1) {
            if (!in_array('clinic:read', $scopes, true)) throw new RuntimeException('Bu anahtarın "clinic:read" izni yok.', 403);
            $n = $this->db->prepare('SELECT name FROM partner_account WHERE id=?'); $n->execute([$partner]);
            $branches = [];
            foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) {
                if (!is_object($b) || !isset($b->id) || ($keyBranch !== '' && (string)$b->id !== $keyBranch)) continue;
                $branches[] = ['id' => (string)$b->id, 'name' => (string)($b->name ?? ''), 'status' => (string)($b->status ?? 'Aktif'), 'city' => (string)($b->city ?? '')];
            }
            return [200, ['data' => ['name' => (string)$n->fetchColumn(), 'branches' => $branches]], count($branches)];
        }
        if (!isset(self::RESOURCES[$res]) || count($parts) > 2) throw new RuntimeException('Uç nokta bulunamadı.', 404);
        $scope = self::scopeOf($res);
        if (!in_array($scope, $scopes, true)) throw new RuntimeException('Bu anahtarın "'.$scope.'" izni yok.', 403);
        $collection = self::RESOURCES[$res];
        $contact = in_array('clients:contact', $scopes, true);
        $set = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $set->execute(['partner:'.$partner]);
        $setId = $set->fetchColumn();
        if ($setId === false) {
            if (count($parts) === 2) throw new RuntimeException('Kayıt bulunamadı.', 404);
            return [200, ['data' => [], 'next' => null], 0];
        }
        $branch = $keyBranch;
        if (isset($query['branch']) && is_string($query['branch']) && $query['branch'] !== '') {
            if ($keyBranch !== '' && $query['branch'] !== $keyBranch) throw new RuntimeException('Bu anahtar yalnız kendi şubesini okuyabilir.', 403);
            $branch = mb_substr($query['branch'], 0, 80);
        }
        if (count($parts) === 2) {
            $id = $parts[1];
            if (!preg_match('/\A[A-Za-z0-9._:-]{1,80}\z/', $id)) throw new RuntimeException('Kayıt bulunamadı.', 404);
            $q = $this->db->prepare('SELECT record_data, branch_id FROM clinic_record WHERE set_id=? AND collection=? AND record_id=? LIMIT 1');
            $q->execute([$setId, $collection, $id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || ($branch !== '' && (string)$row['branch_id'] !== $branch)) throw new RuntimeException('Kayıt bulunamadı.', 404);
            return [200, ['data' => self::project($res, json_decode((string)$row['record_data'], true) ?: [], $contact)], 1];
        }
        $limit = isset($query['limit']) ? (int)$query['limit'] : 50;
        $limit = max(1, min(self::PAGE_MAX, $limit));
        $after = -PHP_INT_MAX;
        if (isset($query['cursor']) && is_string($query['cursor']) && $query['cursor'] !== '') {
            $raw = base64_decode(strtr($query['cursor'], '-_', '+/'), true);
            if ($raw === false || !preg_match('/\Ao(-?\d{1,19})\z/', $raw, $cm)) throw new RuntimeException('Sayfa imleci (cursor) geçersiz.', 400);
            $after = (int)$cm[1];
        }
        $sql = 'SELECT ordinal, record_data FROM clinic_record WHERE set_id=? AND collection=?'.($branch !== '' ? ' AND branch_id=?' : '').' AND ordinal>? ORDER BY ordinal LIMIT '.($limit + 1);
        $q = $this->db->prepare($sql);
        $q->execute($branch !== '' ? [$setId, $collection, $branch, $after] : [$setId, $collection, $after]);
        $rows = $q->fetchAll(PDO::FETCH_NUM);
        $more = count($rows) > $limit;
        if ($more) array_pop($rows);
        $data = [];
        foreach ($rows as [, $json]) $data[] = self::project($res, json_decode((string)$json, true) ?: [], $contact);
        $next = $more ? rtrim(strtr(base64_encode('o'.$rows[count($rows) - 1][0]), '+/', '-_'), '=') : null;
        return [200, ['data' => $data, 'next' => $next], count($data)];
    }

    private static function scopeOf(string $res): string { return $res.':read'; }

    /** Yalnız izin verilen alanlar (beyaz liste); serbest metin, not, fotoğraf ve kimlik numarası verilmez. */
    public static function project(string $res, array $r, bool $contact): array
    {
        $s = static fn($k) => isset($r[$k]) && is_scalar($r[$k]) ? (string)$r[$k] : null;
        $n = static fn($k) => isset($r[$k]) && is_numeric($r[$k]) ? (float)$r[$k] : null;
        $b = static fn($k) => isset($r[$k]) ? in_array($r[$k], [true, 1, '1', 'Var', 'Evet', 'evet', 'yes', 'true'], true) : null;
        $out = ['id' => $s('id'), 'branch' => $s('branch')];
        switch ($res) {
            case 'patients':
                $out += ['name' => $s('name'), 'client' => $s('owner'), 'species' => $s('species'), 'breed' => $s('breed'), 'sex' => $s('sex'), 'birth' => $s('birth'),
                    'chip' => $s('chip'), 'color' => $s('color'), 'neutered' => $b('neutered'), 'protocol' => $s('protocol'), 'deceased' => (bool)($r['deceased'] ?? false)];
                break;
            case 'clients':
                $out += ['name' => $s('name'), 'protocol' => $s('protocol'), 'registered' => $s('registered'), 'smsConsent' => $b('sms'), 'whatsappConsent' => $b('whatsapp')];
                if ($contact) $out += ['phone' => $s('phone'), 'email' => $s('email'), 'address' => $s('address'), 'city' => $s('city')];
                break;
            case 'appointments':
                $out += ['date' => $s('date'), 'time' => $s('time'), 'client' => $s('client'), 'patient' => $s('patient'), 'service' => $s('service'), 'status' => $s('status'), 'staff' => $s('clinician')];
                break;
            case 'vaccines':
                $out += ['patient' => $s('patient'), 'title' => $s('title'), 'vaccine' => $s('vaccine'), 'kind' => $s('kind'), 'date' => $s('date'), 'done' => $b('done'), 'status' => $s('status')];
                break;
            case 'exams':
                $out += ['patient' => $s('patient'), 'date' => $s('date'), 'title' => $s('title'), 'status' => $s('status'), 'temperature' => $n('temperature'), 'weight' => $n('weight'), 'staff' => $s('clinician')];
                break;
            case 'sales':
                $items = [];
                $raw = $r['items'] ?? [];
                if (is_string($raw)) $raw = json_decode($raw, true) ?: [];
                foreach (array_slice(is_array($raw) ? $raw : [], 0, 200) as $it) if (is_array($it)) {
                    $items[] = ['name' => isset($it['name']) ? (string)$it['name'] : null, 'product' => isset($it['product']) ? (string)$it['product'] : null,
                        'quantity' => is_numeric($it['quantity'] ?? null) ? (float)$it['quantity'] : null, 'price' => is_numeric($it['price'] ?? null) ? (float)$it['price'] : null,
                        'vat' => is_numeric($it['vat'] ?? null) ? (float)$it['vat'] : null];
                }
                $out += ['date' => $s('date'), 'client' => $s('client'), 'patient' => $s('patient'), 'amount' => $n('amount'), 'paid' => $n('paid'), 'method' => $s('method'), 'staff' => $s('clinician'), 'items' => $items];
                break;
            case 'collections':
                $out += ['sale' => $s('sale'), 'client' => $s('client'), 'date' => $s('date'), 'amount' => $n('amount'), 'method' => $s('method')];
                break;
            case 'products':
                $out += ['name' => $s('name'), 'category' => $s('category'), 'price' => $n('price'), 'stock' => $n('stock'), 'unit' => $s('unit'), 'barcode' => $s('barcode'), 'vat' => $n('vat')];
                break;
        }
        return $out;
    }

    // ------------------------------------------------------------------ webhook kuyruğu
    /**
     * Değişiklik günlüğünden olay üretir ve bekleyen teslimleri gönderir. Tek süreçte çalışır (kilit).
     * @param callable(string $url,string $ip,string $body,array $headers):int $send
     * @return array{queued:int,sent:int,failed:int}
     */
    public function pump(int $now, ?callable $send = null, ?callable $resolve = null): array
    {
        self::ensure($this->db);
        $stat = ['queued' => 0, 'sent' => 0, 'failed' => 0];
        $lock = $this->db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute(['vz-api-webhooks-'.substr(md5((string)$this->db->query('SELECT DATABASE()')->fetchColumn()), 0, 8)]);
        if ((int)$lock->fetchColumn() !== 1) return $stat;
        try {
            $this->cleanup($now);
            $hooks = $this->db->query('SELECT * FROM api_webhook WHERE active=1 ORDER BY partner_id LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC);
            $eligible = [];
            foreach ($hooks as $h) {
                $partner = (string)$h['partner_id'];
                $eligible[$partner] ??= $this->eligible($partner, $now)['ok'];
                if (!$eligible[$partner]) continue;
                $stat['queued'] += $this->collect($h, $now);
            }
            $send ??= [self::class, 'httpSend'];
            $due = $this->db->prepare("SELECT d.id,d.hook_id,d.payload,d.attempts,d.event_id,d.type,w.url,w.secret_box,w.partner_id FROM api_webhook_delivery d JOIN api_webhook w ON w.id=d.hook_id
                WHERE d.status='pending' AND d.next_at<=? AND w.active=1 ORDER BY d.next_at, d.id LIMIT 300");
            $due->execute([$now]);
            foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $d) {
                if (!($eligible[$d['partner_id']] ??= $this->eligible((string)$d['partner_id'], $now)['ok'])) continue;
                $target = self::safeUrl((string)$d['url'], $resolve);
                $code = 0;
                if ($target) {
                    $secret = Totp::decrypt((string)$d['secret_box'], $this->secretKey);
                    $sig = hash_hmac('sha256', $now.'.'.$d['payload'], $secret);
                    try {
                        $code = (int)$send((string)$d['url'], $target['ip'], (string)$d['payload'], ['Content-Type: application/json', 'User-Agent: VetZimo-Webhook/1',
                            'X-VetZimo-Event: '.$d['type'], 'X-VetZimo-Delivery: '.$d['event_id'], 'X-VetZimo-Signature: t='.$now.',v1='.$sig]);
                    } catch (\Throwable) { $code = 0; }
                }
                $ok = $code >= 200 && $code < 300;
                $attempts = (int)$d['attempts'] + 1;
                if ($ok) {
                    $this->db->prepare("UPDATE api_webhook_delivery SET status='sent', attempts=?, last_code=?, sent_at=? WHERE id=?")->execute([$attempts, $code, $now, $d['id']]);
                    $this->db->prepare('UPDATE api_webhook SET failures=0, last_status=?, last_at=? WHERE id=?')->execute([$code, $now, $d['hook_id']]);
                    $stat['sent']++;
                } else {
                    $final = $attempts >= self::ATTEMPTS;
                    $this->db->prepare('UPDATE api_webhook_delivery SET status=?, attempts=?, last_code=?, next_at=? WHERE id=?')
                        ->execute([$final ? 'failed' : 'pending', $attempts, $code, $now + min(21600, 60 * (2 ** $attempts)), $d['id']]);
                    $this->db->prepare("UPDATE api_webhook SET failures=failures+1, last_status=?, last_at=?,
                        active=IF(failures+1>=?,0,active), disabled_reason=IF(failures+1>=?,'Art arda başarısız teslim nedeniyle durduruldu.',disabled_reason) WHERE id=?")
                        ->execute([$code, $now, self::DISABLE_AFTER, self::DISABLE_AFTER, $d['hook_id']]);
                    if ($final) $stat['failed']++;
                }
            }
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute(['vz-api-webhooks-'.substr(md5((string)$this->db->query('SELECT DATABASE()')->fetchColumn()), 0, 8)]);
        }
        return $stat;
    }

    /** Bir webhook için yeni revizyonlardaki değişikliklerden olay üretir (yalnız tür + kimlik). */
    private function collect(array $h, int $now): int
    {
        $workspace = 'partner:'.$h['partner_id'];
        $events = json_decode((string)$h['events'], true) ?: [];
        $wanted = [];
        foreach ($events as $e) if (isset(self::RESOURCES[$e])) $wanted[self::RESOURCES[$e]] = $e;
        if (!$wanted) return 0;
        try {
            $q = $this->db->prepare('SELECT revision, collection, record_id FROM clinic_change_log WHERE workspace_id=? AND revision>? ORDER BY revision LIMIT 3000');
            $q->execute([$workspace, (int)$h['cursor_rev']]);
            $rows = $q->fetchAll(PDO::FETCH_NUM);
        } catch (\PDOException) { return 0; }
        if (!$rows) return 0;
        $maxRev = (int)$rows[count($rows) - 1][0];
        // Son revizyonun bir kısmı sınırda kesildiyse o revizyonu bir sonraki tura bırak.
        if (count($rows) === 3000) { $rows = array_values(array_filter($rows, static fn($r) => (int)$r[0] < $maxRev)); $maxRev = $rows ? (int)$rows[count($rows) - 1][0] : (int)$h['cursor_rev']; }
        $setId = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $setId->execute([$workspace]);
        $set = $setId->fetchColumn();
        $byColl = [];
        foreach ($rows as [$rev, $coll, $rid]) {
            if (!isset($wanted[$coll]) || $rid === '') continue;
            $byColl[$coll][$rid] = (int)$rev;
        }
        $ins = $this->db->prepare('INSERT IGNORE INTO api_webhook_delivery(hook_id,partner_id,event_id,type,payload,next_at,created_at) VALUES (?,?,?,?,?,?,?)');
        $n = 0;
        foreach ($byColl as $coll => $ids) {
            $res = $wanted[$coll];
            if (isset($ids[ClinicChanges::ALL])) {
                $rev = $ids[ClinicChanges::ALL];
                $eid = substr(hash('sha256', $h['id'].'|'.$rev.'|'.$coll.'|*'), 0, 32);
                $ins->execute([$h['id'], $h['partner_id'], $eid, $res.'.bulk_changed', json_encode(['id' => $eid, 'type' => $res.'.bulk_changed', 'created' => $now, 'revision' => $rev,
                    'data' => ['message' => 'Çok sayıda kayıt değişti; listeyi API üzerinden yeniden okuyun.']], JSON_UNESCAPED_UNICODE), $now, $now]);
                $n += $ins->rowCount();
                continue;
            }
            $exists = [];
            if ($set !== false) foreach (array_chunk(array_keys($ids), 400) as $chunk) {
                $e = $this->db->prepare('SELECT record_id, branch_id FROM clinic_record WHERE set_id=? AND collection=? AND record_id IN ('.implode(',', array_fill(0, count($chunk), '?')).')');
                $e->execute([$set, $coll, ...array_map('strval', $chunk)]);
                foreach ($e->fetchAll(PDO::FETCH_NUM) as [$rid, $br]) $exists[(string)$rid] = (string)$br;
            }
            foreach ($ids as $rid => $rev) {
                $rid = (string)$rid;
                $deleted = !isset($exists[$rid]);
                if ($h['branch_id'] !== '' && !$deleted && $exists[$rid] !== $h['branch_id']) continue;
                $type = $res.($deleted ? '.deleted' : '.changed');
                $eid = substr(hash('sha256', $h['id'].'|'.$rev.'|'.$coll.'|'.$rid), 0, 32);
                $ins->execute([$h['id'], $h['partner_id'], $eid, $type, json_encode(['id' => $eid, 'type' => $type, 'created' => $now, 'revision' => $rev,
                    'data' => ['id' => $rid, 'branch' => $deleted ? null : $exists[$rid], 'url' => $deleted ? null : '/api/v1/'.$res.'/'.rawurlencode($rid)]], JSON_UNESCAPED_UNICODE), $now, $now]);
                $n += $ins->rowCount();
            }
        }
        $this->db->prepare('UPDATE api_webhook SET cursor_rev=? WHERE id=? AND cursor_rev<?')->execute([$maxRev, $h['id'], $maxRev]);
        return $n;
    }

    private function cleanup(int $now): void
    {
        try {
            $this->db->prepare('DELETE FROM api_request_log WHERE at<? LIMIT 20000')->execute([$now - 90 * 86400]);
            $this->db->prepare("DELETE FROM api_webhook_delivery WHERE created_at<? AND status<>'pending' LIMIT 20000")->execute([$now - 30 * 86400]);
            $old = (new \DateTimeImmutable('@'.($now - 2 * 86400)))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('ymd');
            $this->db->prepare("DELETE FROM api_rate WHERE (bucket LIKE 'd%' AND SUBSTRING(bucket,2,6)<?) OR (bucket LIKE 'm%' AND SUBSTRING(bucket,2,6)<?) LIMIT 50000")->execute([$old, $old]);
        } catch (\PDOException) {}
    }

    /** Gerçek gönderim: çözülen IP'ye sabitlenir (DNS değişimiyle iç ağa yönlendirme yapılamaz), yönlendirme izlenmez, 5 sn zaman aşımı. */
    public static function httpSend(string $url, string $ip, string $body, array $headers): int
    {
        if (!function_exists('curl_init')) return 0;
        $host = (string)parse_url($url, PHP_URL_HOST);
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$host.':443:'.$ip], CURLOPT_MAXFILESIZE => 65536, CURLOPT_SSL_VERIFYPEER => true]);
        curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        return $code;
    }
}
