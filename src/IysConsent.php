<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * İYS (İleti Yönetim Sistemi) ticari ileti onayı entegrasyonu.
 *
 * - Klinik, İYS'de kendi adına kayıtlı "hizmet sağlayıcı / marka"dır; İYS kodu, marka kodu ve API kullanıcısını bayi yöneticisi girer.
 *   Şifre ve erişim anahtarı veritabanında şifreli saklanır, ekrana hiçbir zaman geri gönderilmez.
 * - İmzalı müşteri onay formlarında verilen "Kampanya, indirim ve tanıtım iletileri" tercihi kendiliğinden İYS'ye bildirilir
 *   (MESAJ türü, telefon numarası). Daha önce ONAY bildirilmiş numara yeni formda onayı kaldırırsa RET bildirilir.
 * - Kâğıt (ıslak imza), klinikte sözlü/çağrı merkezi gibi yollarla alınan onay ve retler elle kuyruğa eklenebilir.
 * - İYS'deki değişiklikler (vatandaşın e-Devlet / İYS uygulamasından verdiği RET dahil) düzenli olarak çekilir. İYS'de RET
 *   görünen numaraya ticari ileti gönderilmez: toplu mesajda "Ticari ileti onayı yok" olarak atlanır (yalnız güvenli yönde etki).
 * - Kanun gereği klinikte alınan onay 3 iş günü içinde İYS'ye yüklenmelidir; kalan süre ve gecikenler ekranda gösterilir.
 * - Kuyruk tek süreçte işlenir: satırlar talep anahtarıyla sahiplenilir; eşzamanlı çalışmalar aynı kaydı iki kez göndermez.
 * - İYS ile konuşma yalnız sabit iki adrese (canlı ve test ortamı) yapılır; kullanıcı adres giremez.
 */
final class IysConsent
{
    public const HOSTS = ['live' => 'https://api.iys.org.tr', 'test' => 'https://api.sandbox.iys.org.tr'];
    public const SOURCES = ['HS_FIZIKSEL_ORTAM', 'HS_ISLAK_IMZA', 'HS_WEB', 'HS_CAGRI_MERKEZI', 'HS_MESAJ', 'HS_EPOSTA', 'HS_SOSYAL_MEDYA', 'HS_ETKINLIK', 'HS_MOBIL', 'HS_EORTAM'];
    private const BATCH = 50;
    private const MAX_ATTEMPTS = 8;
    private const PULL_EVERY = 1800;
    private const QUERY_LIMIT = 20; // sorgu / 10 dk

    /** @var callable(string,string,array,?string):array{0:int,1:string} */
    private $http;

    public function __construct(private readonly PDO $db, private readonly string $key = '', ?callable $http = null)
    {
        $this->http = $http ?? [self::class, 'httpSend'];
    }

    public static function ensure(PDO $db): void
    {
        static $done = [];
        $k = spl_object_id($db);
        if (isset($done[$k])) return;
        $db->exec("CREATE TABLE IF NOT EXISTS iys_settings (partner_id VARCHAR(80) NOT NULL PRIMARY KEY, enabled TINYINT NOT NULL DEFAULT 0,
            env VARCHAR(8) CHARACTER SET ascii NOT NULL DEFAULT 'live', iys_code VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT '', brand_code VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT '',
            username VARCHAR(120) NOT NULL DEFAULT '', secret TEXT NULL, token TEXT NULL, token_exp INT UNSIGNED NOT NULL DEFAULT 0, auto_send TINYINT NOT NULL DEFAULT 1,
            scan_at INT UNSIGNED NOT NULL DEFAULT 0, scan_id CHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '', pull_after VARCHAR(80) NOT NULL DEFAULT '',
            last_pull INT UNSIGNED NOT NULL DEFAULT 0, last_push INT UNSIGNED NOT NULL DEFAULT 0, last_ok INT UNSIGNED NOT NULL DEFAULT 0, last_error VARCHAR(255) NOT NULL DEFAULT '',
            q_window INT UNSIGNED NOT NULL DEFAULT 0, q_count INT UNSIGNED NOT NULL DEFAULT 0, updated_by VARCHAR(120) NOT NULL DEFAULT '', updated_at INT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS iys_outbox (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL DEFAULT '',
            recipient VARCHAR(80) NOT NULL, recipient_type VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'BIREYSEL', type VARCHAR(8) CHARACTER SET ascii NOT NULL DEFAULT 'MESAJ',
            status VARCHAR(4) CHARACTER SET ascii NOT NULL, source VARCHAR(24) CHARACTER SET ascii NOT NULL, consent_date CHAR(19) CHARACTER SET ascii NOT NULL,
            client_id VARCHAR(80) NOT NULL DEFAULT '', client_name VARCHAR(160) NOT NULL DEFAULT '', permit_id CHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '', origin VARCHAR(8) CHARACTER SET ascii NOT NULL DEFAULT 'permit',
            note VARCHAR(200) NOT NULL DEFAULT '', state VARCHAR(10) CHARACTER SET ascii NOT NULL DEFAULT 'pending', attempts TINYINT UNSIGNED NOT NULL DEFAULT 0, next_at INT UNSIGNED NOT NULL DEFAULT 0,
            claim CHAR(16) CHARACTER SET ascii NOT NULL DEFAULT '', transaction_id VARCHAR(80) NOT NULL DEFAULT '', error VARCHAR(255) NOT NULL DEFAULT '',
            created_by VARCHAR(120) NOT NULL DEFAULT '', created_at INT UNSIGNED NOT NULL, sent_at INT UNSIGNED NULL,
            UNIQUE KEY iys_once (partner_id, recipient, type, status, consent_date), KEY iys_queue (partner_id, state, next_at), KEY iys_claim (claim), KEY iys_recent (partner_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS iys_state (partner_id VARCHAR(80) NOT NULL, recipient VARCHAR(80) NOT NULL, type VARCHAR(8) CHARACTER SET ascii NOT NULL,
            status VARCHAR(4) CHARACTER SET ascii NOT NULL, consent_date CHAR(19) CHARACTER SET ascii NOT NULL, source VARCHAR(24) CHARACTER SET ascii NOT NULL DEFAULT '',
            origin VARCHAR(5) CHARACTER SET ascii NOT NULL DEFAULT 'local', updated_at INT UNSIGNED NOT NULL, PRIMARY KEY (partner_id, recipient, type), KEY iys_ret (partner_id, status, updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done[$k] = true;
    }

    // ───────────────────────────── yardımcılar ─────────────────────────────
    private static function tz(): \DateTimeZone { return new \DateTimeZone('Europe/Istanbul'); }
    public static function stamp(int $ts): string { return (new \DateTimeImmutable('@'.$ts))->setTimezone(self::tz())->format('Y-m-d H:i:s'); }
    private static function ts(string $stamp): int
    {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $stamp, self::tz());
        return $d ? $d->getTimestamp() : 0;
    }

    /** Onay tarihinden itibaren 3 iş günü (hafta sonu sayılmaz) sonrasının bitişi: İYS'ye yükleme son anı. */
    public static function deadline(string $consentDate): int
    {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $consentDate, self::tz());
        if (!$d) return 0;
        $d = $d->setTime(23, 59, 59);
        for ($n = 0; $n < 3;) { $d = $d->modify('+1 day'); if ((int)$d->format('N') <= 5) $n++; }
        return $d->getTimestamp();
    }

    private static function retry(callable $fn): mixed
    {
        for ($i = 0; ; $i++) {
            try { return $fn(); }
            catch (\PDOException $e) {
                if ($i >= 3 || !in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205], true)) throw $e;
                usleep(30000 * ($i + 1));
            }
        }
    }

    private function seal(string $v): string
    {
        if ($this->key === '') throw new RuntimeException('Sunucuda şifreleme anahtarı tanımlı değil; İYS bilgileri kaydedilemez.', 503);
        return Totp::encrypt($v, $this->key);
    }
    private function unseal(?string $v): string
    {
        if ($v === null || $v === '' || $this->key === '') return '';
        try { return Totp::decrypt($v, $this->key); } catch (\Throwable) { return ''; }
    }

    // ───────────────────────────── yetki ─────────────────────────────
    /** Ücretli abonelik (deneme değil) ve paket özelliği gerekir. */
    public function eligible(string $partner, int $now): array
    {
        $day = (new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->format('Y-m-d');
        $q = $this->db->prepare("SELECT s.kind, p.settings FROM clinic_subscription s LEFT JOIN clinic_package_settings p ON p.plan_id=s.plan_id
            WHERE s.partner_id=? AND s.starts_on<=? AND s.ends_on>=? ORDER BY (s.kind='upgrade') DESC, s.starts_on DESC, s.id DESC LIMIT 1");
        try { $q->execute([$partner, $day, $day]); $row = $q->fetch(PDO::FETCH_ASSOC); } catch (\PDOException) { $row = false; }
        if (!$row) return ['ok' => false, 'reason' => 'İYS entegrasyonu için aktif ücretli abonelik gerekir.'];
        if ($row['kind'] === 'trial') return ['ok' => false, 'reason' => 'İYS entegrasyonu ücretli versiyona entegre edilmiştir.'];
        $s = json_decode((string)$row['settings'], true);
        if (is_array($s) && (($s['capabilities']['iys'] ?? true) === false)) return ['ok' => false, 'reason' => 'İYS entegrasyonu paketinizde kapalı.'];
        return ['ok' => true, 'reason' => ''];
    }

    private static function access(array $actor, bool $write = false): void
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) || ($actor['partner_id'] ?? '') === '') throw new RuntimeException('Bu sayfa için yetkiniz yok.', 403);
        if (!ClinicAccess::feature($actor, 'iys', $write)) throw new RuntimeException('İYS onayları paketinizde ya da yetkilerinizde kapalı.', 403);
        if (!ClinicAccess::allowed($actor, 'clients', $write)) throw new RuntimeException($write ? 'Bu işlem için müşteri yazma yetkisi gerekir.' : 'Bu sayfa için müşteri yetkisi gerekir.', 403);
    }
    private static function manager(array $actor): void
    {
        if (($actor['role'] ?? '') !== 'dealer') throw new RuntimeException('İYS bağlantı ayarlarını yalnız bayi yöneticisi değiştirebilir.', 403);
    }

    private function settings(string $partner): array
    {
        $q = $this->db->prepare('SELECT * FROM iys_settings WHERE partner_id=?');
        $q->execute([$partner]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private static function publicSettings(array $s): array
    {
        return ['enabled' => !empty($s['enabled']), 'env' => $s['env'] ?? 'live', 'iysCode' => $s['iys_code'] ?? '', 'brandCode' => $s['brand_code'] ?? '',
            'username' => $s['username'] ?? '', 'hasSecret' => !empty($s['secret']), 'autoSend' => ($s['auto_send'] ?? 1) ? true : false,
            'lastPush' => (int)($s['last_push'] ?? 0), 'lastPull' => (int)($s['last_pull'] ?? 0), 'lastOk' => (int)($s['last_ok'] ?? 0),
            'lastError' => $s['last_error'] ?? '', 'updatedBy' => $s['updated_by'] ?? '', 'updatedAt' => (int)($s['updated_at'] ?? 0)];
    }

    private static function ready(array $s): bool
    {
        return !empty($s['enabled']) && ($s['iys_code'] ?? '') !== '' && ($s['brand_code'] ?? '') !== '' && ($s['username'] ?? '') !== '' && !empty($s['secret']);
    }

    // ───────────────────────────── ekran ─────────────────────────────
    public function overview(array $actor, array $query, int $now): array
    {
        self::access($actor);
        self::ensure($this->db);
        $partner = $actor['partner_id'];
        $dealer = ($actor['role'] ?? '') === 'dealer';
        $branch = $dealer ? '' : (string)($actor['branch_id'] ?? '');
        $s = $this->settings($partner);
        $where = 'partner_id=?'.($branch !== '' ? ' AND branch_id=?' : '');
        $args = $branch !== '' ? [$partner, $branch] : [$partner];

        $counts = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'rejected' => 0, 'cancelled' => 0];
        $c = $this->db->prepare("SELECT state, COUNT(*) FROM iys_outbox WHERE $where GROUP BY state");
        $c->execute($args);
        foreach ($c->fetchAll(PDO::FETCH_NUM) as [$st, $n]) $counts[$st] = (int)$n;

        $filter = in_array($query['state'] ?? '', ['pending', 'sent', 'failed', 'rejected', 'cancelled'], true) ? $query['state'] : '';
        $search = preg_replace('/[^0-9]/', '', (string)($query['q'] ?? '')) ?? '';
        $page = max(1, min(500, (int)($query['page'] ?? 1)));
        $sql = "SELECT * FROM iys_outbox WHERE $where";
        $a = $args;
        if ($filter === 'pending') $sql .= " AND state IN ('pending','sending')";
        elseif ($filter !== '') { $sql .= ' AND state=?'; $a[] = $filter; }
        if (strlen($search) >= 3) { $sql .= ' AND recipient LIKE ?'; $a[] = '%'.$search.'%'; }
        $tot = $this->db->prepare(str_replace('SELECT *', 'SELECT COUNT(*)', $sql));
        $tot->execute($a);
        $total = (int)$tot->fetchColumn();
        $list = $this->db->prepare($sql.' ORDER BY created_at DESC, id DESC LIMIT 25 OFFSET '.(($page - 1) * 25));
        $list->execute($a);
        $rows = array_map(fn($r) => $this->row($r, $now), $list->fetchAll(PDO::FETCH_ASSOC));

        // Süresi yaklaşan / geçen onaylar (bekleyen ONAY kayıtları).
        $due = $this->db->prepare("SELECT * FROM iys_outbox WHERE $where AND state IN ('pending','sending','failed') AND status='ONAY' ORDER BY consent_date LIMIT 200");
        $due->execute($args);
        $soon = 0; $late = 0; $dueRows = [];
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = self::deadline($r['consent_date']);
            if ($d < $now) $late++; elseif ($d - $now < 86400) $soon++;
            if (count($dueRows) < 8) $dueRows[] = $this->row($r, $now);
        }

        $ret = $this->db->prepare("SELECT recipient,type,status,consent_date,source,origin,updated_at FROM iys_state WHERE partner_id=? AND status='RET' ORDER BY updated_at DESC LIMIT 30");
        $ret->execute([$partner]);
        $retRows = array_map(static fn($r) => ['recipient' => self::mask($r['recipient'], $dealer), 'type' => $r['type'], 'consentDate' => $r['consent_date'],
            'source' => $r['source'], 'origin' => $r['origin'], 'at' => (int)$r['updated_at']], $ret->fetchAll(PDO::FETCH_ASSOC));
        $rc = $this->db->prepare("SELECT status, COUNT(*) FROM iys_state WHERE partner_id=? AND type='MESAJ' GROUP BY status");
        $rc->execute([$partner]);
        $stateCounts = ['ONAY' => 0, 'RET' => 0];
        foreach ($rc->fetchAll(PDO::FETCH_NUM) as [$st, $n]) $stateCounts[$st] = (int)$n;

        $eligible = $this->eligible($partner, $now);
        return ['ok' => true, 'eligible' => $eligible['ok'], 'reason' => $eligible['reason'], 'ready' => self::ready($s), 'settings' => self::publicSettings($s),
            'canManage' => $dealer, 'canWrite' => ClinicAccess::feature($actor, 'iys', true) && ClinicAccess::allowed($actor, 'clients', true),
            'counts' => $counts, 'stateCounts' => $stateCounts, 'late' => $late, 'soon' => $soon, 'due' => $dueRows,
            'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / 25)), 'retList' => $retRows,
            'sources' => self::SOURCES, 'now' => $now];
    }

    private static function mask(string $recipient, bool $full): string
    {
        if ($full || strlen($recipient) < 8) return $recipient;
        return substr($recipient, 0, 6).str_repeat('•', max(0, strlen($recipient) - 9)).substr($recipient, -3);
    }

    private function row(array $r, int $now): array
    {
        $d = self::deadline($r['consent_date']);
        return ['id' => $r['id'], 'recipient' => $r['recipient'], 'type' => $r['type'], 'status' => $r['status'], 'source' => $r['source'],
            'consentDate' => $r['consent_date'], 'client' => $r['client_id'], 'clientName' => $r['client_name'], 'origin' => $r['origin'], 'note' => $r['note'],
            'state' => $r['state'], 'attempts' => (int)$r['attempts'], 'error' => $r['error'], 'transactionId' => $r['transaction_id'],
            'createdBy' => $r['created_by'], 'createdAt' => (int)$r['created_at'], 'sentAt' => $r['sent_at'] === null ? null : (int)$r['sent_at'],
            'deadline' => $d, 'late' => $r['status'] === 'ONAY' && in_array($r['state'], ['pending', 'sending', 'failed'], true) && $d < $now];
    }

    // ───────────────────────────── işlemler ─────────────────────────────
    public function act(array $actor, string $action, object $in, int $now): array
    {
        self::ensure($this->db);
        return match ($action) {
            'settings' => $this->saveSettings($actor, $in, $now),
            'test' => $this->testConnection($actor, $now),
            'add' => $this->addManual($actor, $in, $now),
            'retry' => $this->retryRow($actor, $in, $now),
            'cancel' => $this->cancelRow($actor, $in, $now),
            'sync' => $this->syncNow($actor, $now),
            'query' => $this->queryStatus($actor, $in, $now),
            default => throw new RuntimeException('İşlem bulunamadı.', 404),
        };
    }

    private function audit(string $partner, array $actor, string $action): void
    {
        try { $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES (?,?,?)')->execute([$partner, $actor['account_id'] ?? '', $action]); } catch (\PDOException) {}
    }

    private function saveSettings(array $actor, object $in, int $now): array
    {
        self::access($actor, true); self::manager($actor);
        $partner = $actor['partner_id'];
        $enabled = ($in->enabled ?? false) === true;
        if ($enabled && !($e = $this->eligible($partner, $now))['ok']) throw new RuntimeException($e['reason'], 403);
        $env = in_array($in->env ?? 'live', ['live', 'test'], true) ? $in->env : 'live';
        $code = is_string($in->iysCode ?? null) ? trim($in->iysCode) : '';
        $brand = is_string($in->brandCode ?? null) ? trim($in->brandCode) : '';
        $user = is_string($in->username ?? null) ? trim($in->username) : '';
        $pass = is_string($in->password ?? null) ? $in->password : '';
        if ($code !== '' && !preg_match('/\A[0-9]{3,12}\z/', $code)) throw new RuntimeException('İYS kodu yalnız rakamlardan oluşmalıdır.', 422);
        if ($brand !== '' && !preg_match('/\A[0-9]{3,12}\z/', $brand)) throw new RuntimeException('Marka kodu yalnız rakamlardan oluşmalıdır.', 422);
        if (mb_strlen($user) > 120 || preg_match('/[\x00-\x1F<>]/', $user)) throw new RuntimeException('API kullanıcı adı geçersiz.', 422);
        if (strlen($pass) > 200 || preg_match('/[\x00-\x1F]/', $pass)) throw new RuntimeException('API şifresi geçersiz.', 422);
        $old = $this->settings($partner);
        if ($enabled && ($code === '' || $brand === '' || $user === '' || ($pass === '' && empty($old['secret'])))) {
            throw new RuntimeException('Entegrasyonu açmak için İYS kodu, marka kodu, API kullanıcısı ve şifresi gerekir.', 422);
        }
        $secret = $pass !== '' ? $this->seal($pass) : ($old['secret'] ?? null);
        // Bağlantı bilgisi değiştiyse eski erişim anahtarı ve çekme imleci geçersizdir.
        $changed = ($old['env'] ?? '') !== $env || ($old['iys_code'] ?? '') !== $code || ($old['brand_code'] ?? '') !== $brand || ($old['username'] ?? '') !== $user || $pass !== '';
        $who = mb_substr((string)($actor['name'] ?? ''), 0, 120);
        self::retry(fn() => $this->db->prepare('INSERT INTO iys_settings (partner_id,enabled,env,iys_code,brand_code,username,secret,auto_send,updated_by,updated_at,scan_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),env=VALUES(env),iys_code=VALUES(iys_code),brand_code=VALUES(brand_code),
            username=VALUES(username),secret=VALUES(secret),auto_send=VALUES(auto_send),updated_by=VALUES(updated_by),updated_at=VALUES(updated_at)'
            .($changed ? ",token=NULL,token_exp=0,pull_after=''" : ''))
            ->execute([$partner, $enabled ? 1 : 0, $env, $code, $brand, $user, $secret, ($in->autoSend ?? true) === false ? 0 : 1, $who, $now, 0]));
        $this->audit($partner, $actor, 'iys.settings');
        return ['ok' => true, 'settings' => self::publicSettings($this->settings($partner))];
    }

    private function testConnection(array $actor, int $now): array
    {
        self::access($actor, true); self::manager($actor);
        $s = $this->settings($actor['partner_id']);
        if (($s['iys_code'] ?? '') === '' || ($s['username'] ?? '') === '' || empty($s['secret'])) throw new RuntimeException('Önce İYS bilgilerini kaydedin.', 422);
        $this->token($s, $now, true);
        $this->db->prepare("UPDATE iys_settings SET last_ok=?, last_error='' WHERE partner_id=?")->execute([$now, $s['partner_id']]);
        return ['ok' => true];
    }

    /** Kâğıt / ıslak imza / çağrı merkezi gibi yollarla alınan onay ya da ret. */
    private function addManual(array $actor, object $in, int $now): array
    {
        self::access($actor, true);
        $partner = $actor['partner_id'];
        $phone = DealerLogin::normalizePhone(is_string($in->recipient ?? null) ? $in->recipient : '');
        if ($phone === '') throw new RuntimeException('Geçerli bir cep telefonu numarası girin.', 422);
        $status = in_array($in->status ?? '', ['ONAY', 'RET'], true) ? $in->status : throw new RuntimeException('Onay ya da ret seçin.', 422);
        $source = in_array($in->source ?? '', self::SOURCES, true) ? $in->source : throw new RuntimeException('Onayın alındığı yeri seçin.', 422);
        $date = is_string($in->consentDate ?? null) ? str_replace('T', ' ', trim($in->consentDate)) : '';
        if (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}\z/', $date)) $date .= ':00';
        $ts = self::ts($date);
        if (!$ts || self::stamp($ts) !== $date) throw new RuntimeException('Onay tarihi ve saati geçersiz.', 422);
        if ($ts > $now + 300) throw new RuntimeException('Onay tarihi ileri bir tarih olamaz.', 422);
        if ($ts < $now - 3 * 365 * 86400) throw new RuntimeException('Onay tarihi çok eski.', 422);
        $note = is_string($in->note ?? null) ? mb_substr(trim(preg_replace('/[\x00-\x1F<>]/u', ' ', $in->note) ?? ''), 0, 200) : '';
        $client = is_string($in->clientName ?? null) ? mb_substr(trim(preg_replace('/[\x00-\x1F<>]/u', ' ', $in->clientName) ?? ''), 0, 160) : '';
        $branch = ($actor['role'] ?? '') === 'dealer' ? '' : (string)($actor['branch_id'] ?? '');
        $id = $this->enqueue($partner, $branch, $phone, $status, $source, $date, '', $client, '', 'manual', $note, mb_substr((string)($actor['name'] ?? ''), 0, 120), $now);
        if ($id === null) throw new RuntimeException('Bu numara için aynı tarihli aynı kayıt zaten kuyrukta.', 409);
        $this->audit($partner, $actor, 'iys.add');
        return ['ok' => true, 'id' => $id];
    }

    private function own(array $actor, object $in): array
    {
        $id = is_string($in->id ?? null) && preg_match('/\A[a-f0-9]{32}\z/', $in->id) ? $in->id : throw new RuntimeException('Kayıt bulunamadı.', 404);
        $q = $this->db->prepare('SELECT * FROM iys_outbox WHERE id=? AND partner_id=?');
        $q->execute([$id, $actor['partner_id']]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r || (($actor['role'] ?? '') !== 'dealer' && $r['branch_id'] !== (string)($actor['branch_id'] ?? ''))) throw new RuntimeException('Kayıt bulunamadı.', 404);
        return $r;
    }

    private function retryRow(array $actor, object $in, int $now): array
    {
        self::access($actor, true);
        $r = $this->own($actor, $in);
        $u = $this->db->prepare("UPDATE iys_outbox SET state='pending', attempts=0, next_at=?, error='', claim='' WHERE id=? AND state IN ('failed','rejected','cancelled')");
        $u->execute([$now, $r['id']]);
        if (!$u->rowCount()) throw new RuntimeException('Bu kayıt yeniden gönderilemez.', 409);
        return ['ok' => true];
    }

    private function cancelRow(array $actor, object $in, int $now): array
    {
        self::access($actor, true);
        $r = $this->own($actor, $in);
        $u = $this->db->prepare("UPDATE iys_outbox SET state='cancelled', claim='' WHERE id=? AND state IN ('pending','failed')");
        $u->execute([$r['id']]);
        if (!$u->rowCount()) throw new RuntimeException('Gönderilmiş ya da gönderilmekte olan kayıt iptal edilemez.', 409);
        $this->audit($actor['partner_id'], $actor, 'iys.cancel');
        return ['ok' => true];
    }

    private function syncNow(array $actor, int $now): array
    {
        self::access($actor, true); self::manager($actor);
        $s = $this->settings($actor['partner_id']);
        if (!self::ready($s)) throw new RuntimeException('Önce İYS entegrasyonunu açın ve bilgileri kaydedin.', 422);
        if (!($e = $this->eligible($actor['partner_id'], $now))['ok']) throw new RuntimeException($e['reason'], 403);
        return ['ok' => true] + $this->syncPartner($actor['partner_id'], $now, true);
    }

    /** Tek numaranın İYS'deki güncel durumu (dakikada sınırlı). */
    private function queryStatus(array $actor, object $in, int $now): array
    {
        self::access($actor);
        $partner = $actor['partner_id'];
        $phone = DealerLogin::normalizePhone(is_string($in->recipient ?? null) ? $in->recipient : '');
        if ($phone === '') throw new RuntimeException('Geçerli bir cep telefonu numarası girin.', 422);
        $s = $this->settings($partner);
        if (!self::ready($s)) throw new RuntimeException('Önce İYS entegrasyonunu açın ve bilgileri kaydedin.', 422);
        if (!($e = $this->eligible($partner, $now))['ok']) throw new RuntimeException($e['reason'], 403);
        $window = intdiv($now, 600);
        $u = $this->db->prepare('UPDATE iys_settings SET q_count=IF(q_window=?,q_count+1,1), q_window=? WHERE partner_id=? AND (q_window<>? OR q_count<?)');
        $u->execute([$window, $window, $partner, $window, self::QUERY_LIMIT]);
        if (!$u->rowCount()) throw new RuntimeException('Çok sık sorgu yapıldı; birkaç dakika sonra yeniden deneyin.', 429);
        [$code, $body] = $this->call($s, 'POST', '/consents/status', ['recipient' => $phone, 'recipientType' => 'BIREYSEL', 'type' => 'MESAJ'], $now);
        $j = json_decode($body, true);
        if ($code === 404) return ['ok' => true, 'found' => false, 'recipient' => $phone];
        if ($code < 200 || $code >= 300 || !is_array($j)) throw new RuntimeException(self::errorText($code, $j), 502);
        $status = in_array($j['status'] ?? '', ['ONAY', 'RET'], true) ? $j['status'] : '';
        if ($status !== '' && is_string($j['consentDate'] ?? null)) $this->remember($partner, $phone, 'MESAJ', $status, substr($j['consentDate'], 0, 19), (string)($j['source'] ?? ''), 'iys', $now);
        return ['ok' => true, 'found' => $status !== '', 'recipient' => $phone, 'status' => $status, 'consentDate' => (string)($j['consentDate'] ?? ''), 'source' => (string)($j['source'] ?? '')];
    }

    // ───────────────────────────── kuyruk ─────────────────────────────
    /** Kuyruğa ekler; aynı numara/tür/durum/tarih zaten varsa null döner. */
    private function enqueue(string $partner, string $branch, string $recipient, string $status, string $source, string $date, string $clientId, string $clientName,
        string $permit, string $origin, string $note, string $by, int $now): ?string
    {
        $id = bin2hex(random_bytes(16));
        $q = $this->db->prepare('INSERT IGNORE INTO iys_outbox (id,partner_id,branch_id,recipient,type,status,source,consent_date,client_id,client_name,permit_id,origin,note,state,next_at,created_by,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        self::retry(fn() => $q->execute([$id, $partner, $branch, $recipient, 'MESAJ', $status, $source, $date, $clientId, mb_substr($clientName, 0, 160), $permit, $origin, $note, 'pending', $now, $by, $now]));
        return $q->rowCount() ? $id : null;
    }

    /** Son bilinen durum: yalnız daha yeni tarihli kayıt eskisinin yerine geçer. */
    private function remember(string $partner, string $recipient, string $type, string $status, string $date, string $source, string $origin, int $now): void
    {
        self::retry(fn() => $this->db->prepare('INSERT INTO iys_state (partner_id,recipient,type,status,consent_date,source,origin,updated_at) VALUES (?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE status=IF(VALUES(consent_date)>=consent_date,VALUES(status),status), source=IF(VALUES(consent_date)>=consent_date,VALUES(source),source),
            origin=IF(VALUES(consent_date)>=consent_date,VALUES(origin),origin), updated_at=IF(VALUES(consent_date)>=consent_date,VALUES(updated_at),updated_at),
            consent_date=GREATEST(consent_date,VALUES(consent_date))')->execute([$partner, $recipient, $type, $status, $date, mb_substr($source, 0, 24), $origin, $now]));
    }

    /** İmzalı onay formlarını tarar: ticari ileti onayı → ONAY; önce ONAY verilmiş numarada onay kalktıysa → RET. */
    public function scanPermits(string $partner, int $now): int
    {
        $s = $this->settings($partner);
        if (!self::ready($s) || empty($s['auto_send'])) return 0;
        $q = $this->db->prepare("SELECT id,branch_id,client_id,client_name,phone,status,method,choices,decided_at FROM clinic_client_permit
            WHERE partner_id=? AND status IN ('signed','declined') AND decided_at IS NOT NULL AND (decided_at>? OR (decided_at=? AND id>?)) ORDER BY decided_at, id LIMIT 500");
        $q->execute([$partner, (int)$s['scan_at'], (int)$s['scan_at'], (string)$s['scan_id']]);
        $added = 0; $last = null;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $last = $p;
            $phone = DealerLogin::normalizePhone((string)$p['phone']);
            if ($phone === '') continue;
            $choices = json_decode((string)$p['choices'], true) ?: [];
            $marketing = $p['status'] === 'signed' && !empty($choices['marketing']);
            $date = self::stamp((int)$p['decided_at']);
            $source = $p['method'] === 'clinic' ? 'HS_FIZIKSEL_ORTAM' : 'HS_WEB';
            if (!$marketing) {
                $k = $this->db->prepare("SELECT status FROM iys_state WHERE partner_id=? AND recipient=? AND type='MESAJ'");
                $k->execute([$partner, $phone]);
                $known = $k->fetchColumn();
                $o = $this->db->prepare("SELECT 1 FROM iys_outbox WHERE partner_id=? AND recipient=? AND status='ONAY' AND state IN ('pending','sending','sent','failed') LIMIT 1");
                $o->execute([$partner, $phone]);
                if ($known !== 'ONAY' && !$o->fetchColumn()) continue;
            }
            if ($this->enqueue($partner, (string)$p['branch_id'], $phone, $marketing ? 'ONAY' : 'RET', $source, $date, (string)$p['client_id'], (string)$p['client_name'], (string)$p['id'], 'permit', '', 'Onay formu', $now)) $added++;
        }
        if ($last) $this->db->prepare('UPDATE iys_settings SET scan_at=?, scan_id=? WHERE partner_id=? AND (scan_at<? OR (scan_at=? AND scan_id<?))')
            ->execute([(int)$last['decided_at'], $last['id'], $partner, (int)$last['decided_at'], (int)$last['decided_at'], $last['id']]);
        return $added;
    }

    /** Sırası gelen kayıtları sahiplenir ve İYS'ye gönderir. */
    public function push(string $partner, int $now, int $limit = self::BATCH): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'rejected' => 0];
        $s = $this->settings($partner);
        if (!self::ready($s)) return $out;
        $claim = bin2hex(random_bytes(8));
        $u = $this->db->prepare("UPDATE iys_outbox SET state='sending', claim=?, next_at=? WHERE partner_id=?
            AND ((state IN ('pending','failed') AND next_at<=?) OR (state='sending' AND next_at<=?)) ORDER BY created_at LIMIT ".max(1, min(200, $limit)));
        self::retry(fn() => $u->execute([$claim, $now + 300, $partner, $now, $now]));
        if (!$u->rowCount()) return $out;
        $q = $this->db->prepare('SELECT * FROM iys_outbox WHERE claim=? AND state=? ORDER BY created_at');
        $q->execute([$claim, 'sending']);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $payload = ['consentDate' => $r['consent_date'], 'source' => $r['source'], 'recipient' => $r['recipient'], 'recipientType' => $r['recipient_type'],
                'status' => $r['status'], 'type' => $r['type']];
            try { [$code, $body] = $this->call($s, 'POST', '/consents', $payload, $now); }
            catch (\Throwable $e) { $code = 0; $body = ''; }
            $j = json_decode($body, true);
            if ($code >= 200 && $code < 300) {
                $tx = is_array($j) ? mb_substr((string)($j['transactionId'] ?? $j['requestId'] ?? ''), 0, 80) : '';
                $this->db->prepare("UPDATE iys_outbox SET state='sent', sent_at=?, transaction_id=?, error='', claim='' WHERE id=? AND claim=?")->execute([$now, $tx, $r['id'], $claim]);
                $this->remember($partner, $r['recipient'], $r['type'], $r['status'], $r['consent_date'], $r['source'], 'local', $now);
                $out['sent']++;
            } elseif ($code === 0 || $code === 401 || $code === 408 || $code === 429 || $code >= 500) {
                $att = (int)$r['attempts'] + 1;
                $state = $att >= self::MAX_ATTEMPTS ? 'rejected' : 'failed';
                $this->db->prepare('UPDATE iys_outbox SET state=?, attempts=?, next_at=?, error=?, claim=\'\' WHERE id=? AND claim=?')
                    ->execute([$state, $att, $now + min(6 * 3600, 60 * (2 ** $att)), mb_substr(self::errorText($code, $j), 0, 255), $r['id'], $claim]);
                $out[$state === 'failed' ? 'failed' : 'rejected']++;
            } else {
                $this->db->prepare("UPDATE iys_outbox SET state='rejected', attempts=attempts+1, error=?, claim='' WHERE id=? AND claim=?")
                    ->execute([mb_substr(self::errorText($code, $j), 0, 255), $r['id'], $claim]);
                $out['rejected']++;
            }
        }
        $this->db->prepare('UPDATE iys_settings SET last_push=? WHERE partner_id=?')->execute([$now, $partner]);
        return $out;
    }

    /** İYS'deki değişiklikleri (vatandaş retleri dahil) çeker. */
    public function pull(string $partner, int $now, bool $force = false): int
    {
        $s = $this->settings($partner);
        if (!self::ready($s) || (!$force && $now - (int)$s['last_pull'] < self::PULL_EVERY)) return 0;
        $n = 0;
        for ($round = 0; $round < 5; $round++) {
            $path = '/consents/changes?limit=999'.(($s['pull_after'] ?? '') !== '' ? '&after='.rawurlencode((string)$s['pull_after']) : '');
            [$code, $body] = $this->call($s, 'GET', $path, null, $now);
            $j = json_decode($body, true);
            if ($code < 200 || $code >= 300 || !is_array($j)) throw new RuntimeException(self::errorText($code, $j), 502);
            $list = is_array($j['list'] ?? null) ? $j['list'] : [];
            foreach ($list as $c) {
                if (!is_array($c) || !in_array($c['status'] ?? '', ['ONAY', 'RET'], true) || !in_array($c['type'] ?? '', ['MESAJ', 'ARAMA', 'EPOSTA'], true)) continue;
                $rcp = (string)($c['recipient'] ?? '');
                if ($c['type'] !== 'EPOSTA') $rcp = DealerLogin::normalizePhone($rcp);
                $date = substr((string)($c['consentDate'] ?? ''), 0, 19);
                if ($rcp === '' || !preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $date)) continue;
                $this->remember($partner, mb_substr($rcp, 0, 80), $c['type'], $c['status'], $date, (string)($c['source'] ?? ''), 'iys', $now);
                $n++;
            }
            $after = is_scalar($j['after'] ?? null) ? mb_substr((string)$j['after'], 0, 80) : '';
            if ($after !== '') { $s['pull_after'] = $after; $this->db->prepare('UPDATE iys_settings SET pull_after=? WHERE partner_id=?')->execute([$after, $partner]); }
            if (count($list) < 999 || $after === '') break;
        }
        $this->db->prepare("UPDATE iys_settings SET last_pull=?, last_ok=?, last_error='' WHERE partner_id=?")->execute([$now, $now, $partner]);
        return $n;
    }

    /** Bir bayinin tarama + gönderim + çekme turu (bayi başına kilitli). */
    public function syncPartner(string $partner, int $now, bool $forcePull = false): array
    {
        self::ensure($this->db);
        $lock = $this->db->prepare('SELECT GET_LOCK(?,5)');
        $name = 'vziys-'.substr(sha1($partner), 0, 40);
        $lock->execute([$name]);
        if ((int)$lock->fetchColumn() !== 1) return ['queued' => 0, 'sent' => 0, 'failed' => 0, 'rejected' => 0, 'pulled' => 0, 'busy' => true];
        try {
            $queued = $this->scanPermits($partner, $now);
            $push = $this->push($partner, $now);
            $pulled = 0;
            try { $pulled = $this->pull($partner, $now, $forcePull); }
            catch (\Throwable $e) { $this->db->prepare('UPDATE iys_settings SET last_error=? WHERE partner_id=?')->execute([mb_substr($e->getMessage(), 0, 255), $partner]); }
            return ['queued' => $queued, 'pulled' => $pulled] + $push;
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    /** Zamanlanmış görev: entegrasyonu açık bayiler sırayla. */
    public function pump(int $now, float $budget = 45.0): array
    {
        self::ensure($this->db);
        $t0 = microtime(true);
        $tot = ['partners' => 0, 'queued' => 0, 'sent' => 0, 'failed' => 0, 'rejected' => 0, 'pulled' => 0];
        $ids = $this->db->query("SELECT partner_id FROM iys_settings WHERE enabled=1 AND iys_code<>'' AND brand_code<>'' ORDER BY last_push LIMIT 300")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $partner) {
            if (microtime(true) - $t0 > $budget) break;
            if (!$this->eligible((string)$partner, $now)['ok']) continue;
            try { $r = $this->syncPartner((string)$partner, $now); }
            catch (\Throwable $e) { $this->db->prepare('UPDATE iys_settings SET last_error=?, last_push=? WHERE partner_id=?')->execute([mb_substr($e->getMessage(), 0, 255), $now, $partner]); continue; }
            $tot['partners']++;
            foreach (['queued', 'sent', 'failed', 'rejected', 'pulled'] as $k) $tot[$k] += (int)($r[$k] ?? 0);
        }
        try { $this->db->prepare("DELETE FROM iys_outbox WHERE state IN ('sent','cancelled') AND created_at<? LIMIT 20000")->execute([$now - 400 * 86400]); } catch (\PDOException) {}
        return $tot;
    }

    // ───────────────────────────── gönderimde esas alınan durum ─────────────────────────────
    /**
     * Toplu/ticari mesajdan önce: İYS'de RET görünen numaralarda müşteri kopyasının ticari ileti onayı "Yok" yapılır.
     * Yalnız entegrasyon açık bayilerde ve yalnız güvenli yönde (onayı kaldırır, hiçbir zaman vermez). Kayıt değişmez.
     */
    public static function applyRefusals(PDO $db, string $partner, iterable $clients): void
    {
        try {
            $q = $db->prepare("SELECT s.recipient FROM iys_state s JOIN iys_settings c ON c.partner_id=s.partner_id AND c.enabled=1
                WHERE s.partner_id=? AND s.type='MESAJ' AND s.status='RET'");
            $q->execute([$partner]);
            $ret = array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN), true);
        } catch (\PDOException) { return; }
        if (!$ret) return;
        foreach ($clients as $client) {
            if (!is_object($client)) continue;
            $p = DealerLogin::normalizePhone((string)($client->phone ?? ''));
            if ($p !== '' && isset($ret[$p])) $client->marketingConsent = 'Yok';
        }
    }

    // ───────────────────────────── İYS bağlantısı ─────────────────────────────
    private static function errorText(int $code, mixed $j): string
    {
        $msg = '';
        if (is_array($j)) {
            $e = $j['errors'][0] ?? null;
            if (is_array($e)) $msg = trim((string)($e['message'] ?? '').(isset($e['code']) ? ' ('.$e['code'].')' : ''));
            if ($msg === '' && is_string($j['message'] ?? null)) $msg = $j['message'];
        }
        $msg = mb_substr(preg_replace('/[\x00-\x1F<>]/u', ' ', $msg) ?? '', 0, 200);
        return match (true) {
            $code === 0 => 'İYS sunucusuna ulaşılamadı.',
            $code === 401 || $code === 403 => 'İYS kimlik doğrulaması başarısız. API kullanıcı adı ve şifresini kontrol edin.'.($msg !== '' ? ' '.$msg : ''),
            $code === 429 => 'İYS istek sınırı aşıldı; daha sonra yeniden denenecek.',
            $code >= 500 => 'İYS geçici olarak yanıt vermiyor (HTTP '.$code.').',
            default => $msg !== '' ? $msg : 'İYS isteği reddetti (HTTP '.$code.').',
        };
    }

    private function token(array &$s, int $now, bool $fresh = false): string
    {
        if (!$fresh && (int)$s['token_exp'] > $now + 60 && ($t = $this->unseal($s['token'] ?? null)) !== '') return $t;
        $pass = $this->unseal($s['secret'] ?? null);
        if ($pass === '') throw new RuntimeException('İYS şifresi çözülemedi; ayarlardan şifreyi yeniden girin.', 422);
        $base = self::HOSTS[$s['env']] ?? self::HOSTS['live'];
        [$code, $body] = ($this->http)('POST', $base.'/oauth2/token', ['Content-Type: application/json', 'Accept: application/json'],
            json_encode(['username' => $s['username'], 'password' => $pass, 'grant_type' => 'password']));
        $j = json_decode($body, true);
        $tok = is_array($j) && is_string($j['access_token'] ?? null) ? $j['access_token'] : '';
        if ($code < 200 || $code >= 300 || $tok === '') {
            $err = self::errorText($code === 400 ? 401 : $code, $j);
            $this->db->prepare('UPDATE iys_settings SET last_error=? WHERE partner_id=?')->execute([mb_substr($err, 0, 255), $s['partner_id']]);
            throw new RuntimeException($err, 502);
        }
        $exp = $now + max(60, min(7200, (int)($j['expires_in'] ?? 3600)));
        $s['token'] = $this->key !== '' ? Totp::encrypt($tok, $this->key) : null; $s['token_exp'] = $exp;
        if ($s['token']) $this->db->prepare('UPDATE iys_settings SET token=?, token_exp=? WHERE partner_id=?')->execute([$s['token'], $exp, $s['partner_id']]);
        return $tok;
    }

    /** @return array{0:int,1:string} */
    private function call(array &$s, string $method, string $path, ?array $body, int $now): array
    {
        $base = (self::HOSTS[$s['env']] ?? self::HOSTS['live']).'/sps/'.rawurlencode((string)$s['iys_code']).'/brands/'.rawurlencode((string)$s['brand_code']);
        for ($i = 0; $i < 2; $i++) {
            $tok = $this->token($s, $now, $i > 0);
            [$code, $resp] = ($this->http)($method, $base.$path, ['Authorization: Bearer '.$tok, 'Content-Type: application/json', 'Accept: application/json'],
                $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE));
            if ($code !== 401) return [$code, $resp];
        }
        return [401, $resp ?? ''];
    }

    /** Gerçek HTTP: yalnız sabit İYS adresleri, yönlendirme izlenmez, 10 sn zaman aşımı, sertifika doğrulanır. */
    public static function httpSend(string $method, string $url, array $headers, ?string $body): array
    {
        $host = (string)parse_url($url, PHP_URL_HOST);
        $allowed = array_map(static fn($u) => (string)parse_url($u, PHP_URL_HOST), self::HOSTS);
        if (!in_array($host, $allowed, true) || !str_starts_with($url, 'https://') || !function_exists('curl_init')) return [0, ''];
        $c = curl_init($url);
        $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_MAXFILESIZE => 4 * 1024 * 1024];
        if ($body !== null) $opt[CURLOPT_POSTFIELDS] = $body;
        curl_setopt_array($c, $opt);
        $resp = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        return [$code, is_string($resp) ? $resp : ''];
    }
}
