<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Ek paketler: aylık paket sınırının üstüne satın alınan SMS / WhatsApp kredisi ve sınırlı diğer hakların artışı.
 * - Katalog yönetici panelinden düzenlenir (center_management, kind=addon_catalog).
 * - Satın alma abonelik siparişleriyle aynı akıştır (saas_order: plan_id "addon:<paket>", period "addon"; PayTR veya havale).
 * - Her hareket kredi defterine yazılır (clinic_addon_ledger): satın alma +adet, aylık sınırı aşan her mesaj −1, başarısız mesaj iadesi +1.
 * - SMS ve WhatsApp: önce paketin aylık hakkı kullanılır, bitince ek kredi düşülür; ikisi de bitince gönderim durur.
 * - Kullanıcı, şube, hasta, hasta sahibi kaydı ve depolama: satın alınan adet paket sınırına eklenir (sınırsız pakette gerekmez).
 * - "Diğer": yöneticinin tanımladığı serbest ek hizmetler; satın alma deftere ve siparişlere işlenir.
 */
final class AddonPackages
{
    // Benzersiz kayıt numarası (önceki sürümde 07 kullanılmıştı ve "otomatik demo" ayarıyla çakışıyordu; repair() düzeltir).
    private const CATALOG_ID = '0000000000000000000000000000a001';
    private static bool $repaired = false;

    /**
     * Önceki sürümün kayıt çakışmasını bir kez onarır: 07 numaralı "otomatik demo" kaydının içine yazılmış ek paket kataloğu
     * kendi kaydına taşınır, demo ayarı varsayılana döner (Yönetici › Demo ayarlarından yeniden kaydedilebilir).
     */
    private function repair(): void
    {
        if (self::$repaired) return;
        self::$repaired = true;
        try {
            $row = $this->db->query("SELECT kind,payload FROM center_management WHERE id='00000000000000000000000000000007'")->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['kind'] !== 'addon_catalog' && isset(json_decode((string)$row['payload'], true)['packages'])) {
                $this->db->prepare("INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,'addon_catalog',?)")->execute([self::CATALOG_ID, $row['payload']]);
                $this->db->exec("UPDATE center_management SET payload='{}' WHERE id='00000000000000000000000000000007'");
            } elseif ($row && $row['kind'] === 'addon_catalog') {
                $this->db->prepare("INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,'addon_catalog',?)")->execute([self::CATALOG_ID, $row['payload']]);
                $this->db->exec("DELETE FROM center_management WHERE id='00000000000000000000000000000007' AND kind='addon_catalog'");
            }
        } catch (\PDOException) { self::$repaired = false; }
    }
    /** VetZimo SMS (Netgsm) kredisi: kliniğin telefonundan bağımsız, VetZimo'nun kurumsal başlığıyla giden SMS. 1 kredi = 1 SMS parçası. */
    public const VSMS = 'vsms';
    public const KINDS = [
        'sms' => ['SMS (kendi telefonunuz)', 'adet SMS'], 'vsms' => ['VetZimo SMS', 'adet VetZimo SMS'], 'whatsapp' => ['WhatsApp', 'adet WhatsApp mesajı'], 'users' => ['Kullanıcı', 'ek kullanıcı'],
        'branches' => ['Şube', 'ek şube'], 'patients' => ['Hasta kaydı', 'ek hasta kaydı'], 'clients' => ['Hasta sahibi kaydı', 'ek hasta sahibi kaydı'],
        'storage' => ['Depolama', 'GB ek depolama'], 'other' => ['Diğer', ''],
    ];
    /** Paket sınırına eklenen (aylık olmayan) haklar. */
    public const RAISE = ['users', 'branches', 'patients', 'clients', 'storage'];

    public function __construct(private readonly PDO $db) {}

    public static function defaults(): array
    {
        $p = static fn(string $id, string $kind, string $name, int $qty, int $price, string $desc = '') => ['id' => $id, 'kind' => $kind, 'name' => $name, 'quantity' => $qty, 'price' => $price, 'vat' => 'included', 'active' => true, 'description' => $desc];
        return [
            $p('sms-1000', 'sms', 'SMS 1.000', 1000, 25000, 'Aylık hakkınız bittiğinde kullanılır; süresiz geçerlidir.'),
            $p('sms-2500', 'sms', 'SMS 2.500', 2500, 55000, 'Aylık hakkınız bittiğinde kullanılır; süresiz geçerlidir.'),
            $p('sms-5000', 'sms', 'SMS 5.000', 5000, 100000, 'Aylık hakkınız bittiğinde kullanılır; süresiz geçerlidir.'),
            $p('vsms-1000', 'vsms', 'VetZimo SMS 1.000', 1000, 45000, 'Telefon gerekmez; kurumsal başlıkla gider. Süresizdir.'),
            $p('vsms-5000', 'vsms', 'VetZimo SMS 5.000', 5000, 200000, 'Telefon gerekmez; kurumsal başlıkla gider. Süresizdir.'),
            $p('vsms-10000', 'vsms', 'VetZimo SMS 10.000', 10000, 375000, 'Telefon gerekmez; kurumsal başlıkla gider. Süresizdir.'),
            $p('vsms-25000', 'vsms', 'VetZimo SMS 25.000', 25000, 875000, 'Telefon gerekmez; kurumsal başlıkla gider. Süresizdir.'),
            $p('wa-1000', 'whatsapp', 'WhatsApp 1.000', 1000, 25000, 'Aylık hakkınız bittiğinde kullanılır; süresiz geçerlidir.'),
            $p('wa-2500', 'whatsapp', 'WhatsApp 2.500', 2500, 55000, 'Aylık hakkınız bittiğinde kullanılır; süresiz geçerlidir.'),
            $p('wa-5000', 'whatsapp', 'WhatsApp 5.000', 5000, 100000, 'Aylık hakkınız bittiğinde kullanılır; süresiz geçerlidir.'),
            $p('user-1', 'users', '+1 Kullanıcı', 1, 30000, 'Ekibinize bir kullanıcı daha ekleyin.'),
            $p('branch-1', 'branches', '+1 Şube', 1, 75000, 'Bir şube daha tanımlayın.'),
            $p('patients-1000', 'patients', '+1.000 Hasta kaydı', 1000, 20000),
            $p('clients-1000', 'clients', '+1.000 Hasta sahibi kaydı', 1000, 20000),
            $p('storage-10', 'storage', '+10 GB Depolama', 10, 15000, 'Röntgen, belge ve görüntüler için.'),
            $p('other-support', 'other', 'Uzaktan kurulum ve eğitim (1 saat)', 1, 50000, 'Ekibinize uzaktan kurulum ve kullanım eğitimi.'),
        ];
    }

    // ---------------- Katalog ----------------
    public function catalog(bool $onlyActive = false): array
    {
        $this->repair();
        $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='addon_catalog'");
        $q->execute([self::CATALOG_ID]);
        $raw = $q->fetchColumn();
        $saved = $raw === false ? null : json_decode((string)$raw, true);
        $rows = $saved === null ? self::defaults() : ($saved['packages'] ?? []);
        // Önceden kaydedilmiş katalogda VetZimo SMS paketleri yoksa varsayılanları bir kez eklenir (yönetici sonra silebilir/düzenler).
        if ($saved !== null && empty($saved['vsmsSeeded'])) $rows = [...$rows, ...array_values(array_filter(self::defaults(), static fn($r) => $r['kind'] === self::VSMS))];
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r) || !isset(self::KINDS[$r['kind'] ?? ''])) continue;
            if ($onlyActive && empty($r['active'])) continue;
            $r['kindLabel'] = self::KINDS[$r['kind']][0];
            $r['amount'] = self::amount($r);
            $out[] = $r;
        }
        return $out;
    }

    /** Yönetici "Ek paketleri gizle" anahtarı: açıkken hiçbir bayiye ek paket gösterilmez/satılmaz. */
    public function hidden(): bool
    {
        $this->repair();
        $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='addon_catalog'");
        $q->execute([self::CATALOG_ID]);
        $raw = $q->fetchColumn();
        return $raw !== false && (json_decode((string)$raw, true)['hidden'] ?? false) === true;
    }

    /** Ek paketler yalnız ücretli aktif aboneliği olan bayiye görünür (deneme/demo ve Ücretsiz pakette görünmez). */
    public function eligible(string $partner): bool
    {
        if ($this->hidden()) return false;
        $day = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $q = $this->db->prepare("SELECT plan_id FROM clinic_subscription WHERE partner_id=? AND starts_on<=? AND ends_on>=? AND kind NOT IN ('trial','upgrade')");
        $q->execute([$partner, $day, $day]);
        $catalog = (new Commerce($this->db))->catalog();
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $plan) {
            if ($plan === 'ucretsiz') continue;
            $p = $catalog[$plan] ?? null;
            if ($p && (($p['rank'] ?? null) === 0 || ($p['monthly'] ?? null) === 0 && ($p['yearly'] ?? null) === 0)) continue;
            return true;
        }
        return false;
    }

    public static function amount(array $r): ?int
    {
        $price = $r['price'] ?? null;
        if (!is_int($price) || $price <= 0) return null;
        return ($r['vat'] ?? 'included') === 'excluded' ? (int)round($price * 1.2) : $price;
    }

    public function saveCatalog(object $input): array
    {
        $this->repair();
        $rows = $input->packages ?? null;
        if (!is_array($rows) || count($rows) > 200) throw new RuntimeException('Ek paket listesi geçersiz.', 422);
        $clean = [];
        $ids = [];
        foreach ($rows as $r) {
            if (!is_object($r)) throw new RuntimeException('Ek paket satırı geçersiz.', 422);
            $id = trim((string)($r->id ?? ''));
            if ($id === '') $id = 'p'.bin2hex(random_bytes(5));
            if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,24}\z/', $id) || isset($ids[$id])) throw new RuntimeException('Paket kodu geçersiz veya tekrar ediyor: '.$id, 422);
            $ids[$id] = true;
            $kind = (string)($r->kind ?? '');
            if (!isset(self::KINDS[$kind])) throw new RuntimeException('Paket türü geçersiz.', 422);
            $name = trim((string)($r->name ?? ''));
            if ($name === '' || mb_strlen($name) > 80 || preg_match('/[\x00-\x1F<>]/', $name)) throw new RuntimeException('Paket adını yazın (en çok 80 karakter).', 422);
            $qty = $r->quantity ?? null;
            if (!is_int($qty) || $qty < 1 || $qty > 10000000) throw new RuntimeException($name.': adet 1 ile 10.000.000 arasında olmalı.', 422);
            $price = $r->price ?? null;
            if ($price !== null && (!is_int($price) || $price < 0 || $price > 100000000)) throw new RuntimeException($name.': fiyat geçersiz.', 422);
            $desc = trim((string)($r->description ?? ''));
            if (mb_strlen($desc) > 240 || preg_match('/[\x00-\x1F<>]/', $desc)) throw new RuntimeException($name.': açıklama en çok 240 karakter.', 422);
            $clean[] = ['id' => $id, 'kind' => $kind, 'name' => $name, 'quantity' => $qty, 'price' => $price ?: null,
                'vat' => ($r->vat ?? 'included') === 'excluded' ? 'excluded' : 'included', 'active' => ($r->active ?? true) === true, 'description' => $desc];
        }
        $this->db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'addon_catalog',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
            ->execute([self::CATALOG_ID, json_encode(['packages' => $clean, 'hidden' => ($input->hidden ?? false) === true, 'vsmsSeeded' => true], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        return $this->catalog();
    }

    public function find(string $id): ?array
    {
        foreach ($this->catalog(true) as $r) if ($r['id'] === $id) return $r;
        return null;
    }

    // ---------------- Kredi defteri ----------------
    private function table(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_addon_ledger (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            partner_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            kind varchar(12) CHARACTER SET ascii NOT NULL,
            delta int NOT NULL,
            reason varchar(240) NOT NULL DEFAULT '',
            ref varchar(200) NOT NULL DEFAULT '',
            actor varchar(120) NOT NULL DEFAULT '',
            created_at int unsigned NOT NULL,
            PRIMARY KEY (id),
            KEY clinic_addon_ledger_partner (partner_id, kind, created_at),
            KEY clinic_addon_ledger_ref (partner_id, ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** Tablo yoksa kurup sorguyu bir kez daha dener. */
    private function run(callable $fn): mixed
    {
        try { return $fn(); }
        catch (\PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
            $this->table();
            return $fn();
        }
    }

    public function add(string $partner, string $kind, int $delta, string $reason, string $ref, int $now, string $actor = ''): void
    {
        $this->run(fn() => $this->db->prepare('INSERT INTO clinic_addon_ledger(partner_id,kind,delta,reason,ref,actor,created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$partner, $kind, $delta, mb_substr($reason, 0, 240), mb_substr($ref, 0, 200), mb_substr($actor, 0, 120), $now]));
    }

    /** Kalan ek kredi / satın alınan toplam artış. */
    public function balance(string $partner, string $kind): int
    {
        return (int)$this->run(function () use ($partner, $kind) {
            $q = $this->db->prepare('SELECT COALESCE(SUM(delta),0) FROM clinic_addon_ledger WHERE partner_id=? AND kind=?');
            $q->execute([$partner, $kind]);
            return $q->fetchColumn();
        });
    }

    /** @return array<string,int> tür → bakiye */
    public function balances(string $partner): array
    {
        $rows = $this->run(function () use ($partner) {
            $q = $this->db->prepare('SELECT kind,COALESCE(SUM(delta),0) FROM clinic_addon_ledger WHERE partner_id=? GROUP BY kind');
            $q->execute([$partner]);
            return $q->fetchAll(PDO::FETCH_KEY_PAIR);
        });
        $out = [];
        foreach (array_keys(self::KINDS) as $k) $out[$k] = (int)($rows[$k] ?? 0);
        return $out;
    }

    public function ledger(string $partner, int $limit = 50): array
    {
        return $this->run(function () use ($partner, $limit) {
            // Tek tek mesaj düşümleri günlük olarak birleştirilir; satın alma ve iadeler ayrı satırdır.
            $q = $this->db->prepare("SELECT kind,delta,reason,actor,created_at FROM clinic_addon_ledger WHERE partner_id=? AND ref NOT LIKE 'use:%'
                UNION ALL SELECT kind,SUM(delta),CONCAT(IF(ref LIKE 'use:nsms:%','VetZimo SMS (Netgsm) gönderimleri (','Aylık hak bittikten sonra gönderilen mesajlar ('),COUNT(*),' mesaj)'),'',MAX(created_at)
                FROM clinic_addon_ledger WHERE partner_id=? AND ref LIKE 'use:%' GROUP BY kind,FROM_UNIXTIME(created_at,'%Y-%m-%d'),ref LIKE 'use:nsms:%'
                ORDER BY created_at DESC LIMIT ".max(1, min(200, $limit)));
            $q->execute([$partner, $partner]);
            return array_map(static fn($r) => ['channel' => $r['kind'], 'kind' => $r['kind'], 'label' => self::KINDS[$r['kind']][0] ?? $r['kind'], 'delta' => (int)$r['delta'],
                'reason' => $r['reason'], 'actor' => $r['actor'], 'created_at' => gmdate('c', (int)$r['created_at'])], $q->fetchAll(PDO::FETCH_ASSOC));
        });
    }

    /** Aylık hak bitmiş mesaj için bir ek kredi düşer. Kredi yoksa false. Aynı mesaj ikinci kez düşülmez. */
    public function consume(string $partner, string $kind, string $ref, int $now): bool
    {
        $lock = "CONCAT('vz-addon-',MD5(".$this->db->quote($partner.':'.$kind)."))";
        $this->db->query("SELECT GET_LOCK($lock,5)");
        try {
            $exists = $this->run(function () use ($partner, $ref) {
                $q = $this->db->prepare('SELECT 1 FROM clinic_addon_ledger WHERE partner_id=? AND ref=?');
                $q->execute([$partner, 'use:'.$ref]);
                return (bool)$q->fetchColumn();
            });
            if ($exists) return true;
            if ($this->ended($partner) || $this->balance($partner, $kind) < 1) return false;
            $this->add($partner, $kind, -1, 'Mesaj gönderimi', 'use:'.$ref, $now);
            return true;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK($lock)");
        }
    }

    /**
     * Birden çok birim (VetZimo SMS'inde mesajın parça sayısı) tek kayıtla düşer. Kredi yetmezse hiçbiri düşmez (false).
     * Aynı referans ikinci kez düşülmez (eşzamanlı aynı kayıt için de: kilit altında).
     */
    public function consumeUnits(string $partner, string $kind, int $units, string $ref, int $now, string $reason = 'VetZimo SMS gönderimi'): bool
    {
        if ($units < 1) return true;
        $lock = "CONCAT('vz-addon-',MD5(".$this->db->quote($partner.':'.$kind)."))";
        $this->db->query("SELECT GET_LOCK($lock,5)");
        try {
            $exists = $this->run(function () use ($partner, $ref) {
                $q = $this->db->prepare('SELECT 1 FROM clinic_addon_ledger WHERE partner_id=? AND ref=?');
                $q->execute([$partner, 'use:'.$ref]);
                return (bool)$q->fetchColumn();
            });
            if ($exists) return true;
            if ($this->ended($partner) || $this->balance($partner, $kind) < $units) return false;
            $this->add($partner, $kind, -$units, $reason, 'use:'.$ref, $now);
            return true;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK($lock)");
        }
    }

    /** consumeUnits ile düşülen birimlerin tamamı bir kez iade edilir. */
    public function refundUnits(string $partner, string $kind, string $ref, int $now): void
    {
        // Düşümle aynı kilit: aynı mesajın iadesi eşzamanlı iki süreçten (iptal + iletim raporu gibi) iki kez yazılmaz.
        $lock = "CONCAT('vz-addon-',MD5(".$this->db->quote($partner.':'.$kind)."))";
        $this->db->query("SELECT GET_LOCK($lock,5)");
        try {
            $q = $this->db->prepare('SELECT ref,delta FROM clinic_addon_ledger WHERE partner_id=? AND ref IN (?,?)');
            $q->execute([$partner, 'use:'.$ref, 'refund:'.$ref]);
            $rows = $q->fetchAll(PDO::FETCH_KEY_PAIR);
            if (isset($rows['use:'.$ref]) && !isset($rows['refund:'.$ref])) $this->add($partner, $kind, -(int)$rows['use:'.$ref], 'Gönderilemeyen VetZimo SMS\'inin kredisi iade edildi', 'refund:'.$ref, $now);
        } catch (\PDOException) { /* defter yoksa iade edilecek kredi de yoktur */ }
        finally { $this->db->query("SELECT RELEASE_LOCK($lock)"); }
    }

    /** Ek krediden düşülen mesaj gönderilemediyse kredi iade edilir (bir kez). */
    public function refund(string $partner, string $kind, string $ref, int $now): void
    {
        try {
            $q = $this->db->prepare('SELECT ref FROM clinic_addon_ledger WHERE partner_id=? AND ref IN (?,?)');
            $q->execute([$partner, 'use:'.$ref, 'refund:'.$ref]);
            $refs = $q->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('use:'.$ref, $refs, true) && !in_array('refund:'.$ref, $refs, true)) $this->add($partner, $kind, 1, 'Gönderilemeyen mesajın kredisi iade edildi', 'refund:'.$ref, $now);
        } catch (\PDOException) { /* defter yoksa iade edilecek kredi de yoktur */ }
    }

    /** @var array<string,bool> */
    private array $endedCache = [];

    /**
     * Ek krediler süresizdir: kullanılıp bitene ya da bayilik sona erene kadar geçerlidir.
     * Bayilik bitti = hesap pasif ya da (abonelik kaydı varken) hiçbir dönemin bitişi bugüne ulaşmıyor.
     */
    public function ended(string $partner): bool
    {
        if (isset($this->endedCache[$partner])) return $this->endedCache[$partner];
        $day = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        try {
            $q = $this->db->prepare('SELECT p.active,(SELECT MAX(s.ends_on) FROM clinic_subscription s WHERE s.partner_id=p.id) FROM partner_account p WHERE p.id=?');
            $q->execute([$partner]);
            $row = $q->fetch(PDO::FETCH_NUM);
        } catch (\PDOException) { $row = false; }
        // Bayi kaydı olmayan kapsam (ör. merkez) bu kurala girmez.
        $ended = $row !== false && ((int)$row[0] !== 1 || ($row[1] !== null && (string)$row[1] < $day));
        return $this->endedCache[$partner] = $ended;
    }

    /**
     * Merkez: havale vb. ile ödenen ek paketi bayiye elle yükler. Aynı istek (requestId) iki kez yüklenmez.
     * @return array{balances:array<string,int>,kind:string,quantity:int,duplicate:bool}
     */
    public function load(string $partner, string $packageId, int $count, string $note, string $requestId, int $now, string $actor): array
    {
        $pkg = null;
        foreach ($this->catalog() as $r) if ($r['id'] === $packageId) $pkg = $r;
        if (!$pkg || !isset(self::KINDS[$pkg['kind']])) throw new RuntimeException('Ek paket bulunamadı.', 404);
        if ($count < 1 || $count > 100) throw new RuntimeException('Paket adedi 1 ile 100 arasında olmalı.', 422);
        if (!preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $requestId)) throw new RuntimeException('İstek kimliği geçersiz.', 422);
        $q = $this->db->prepare('SELECT 1 FROM partner_account WHERE id=?');
        $q->execute([$partner]);
        if (!$q->fetchColumn()) throw new RuntimeException('Bayi bulunamadı.', 404);
        if ($this->ended($partner)) throw new RuntimeException('Bu bayinin bayilik süresi bitmiş; ek paket yüklenemez. Önce aboneliği yenileyin.', 409);
        $qty = (int)$pkg['quantity'] * $count;
        $ref = 'manual:'.$requestId;
        $lock = "CONCAT('vz-addon-',MD5(".$this->db->quote($partner.':'.$pkg['kind'])."))";
        $this->db->query("SELECT GET_LOCK($lock,5)");
        try {
            $dup = (bool)$this->run(function () use ($partner, $ref) {
                $q = $this->db->prepare('SELECT 1 FROM clinic_addon_ledger WHERE partner_id=? AND ref=?');
                $q->execute([$partner, $ref]);
                return $q->fetchColumn();
            });
            $note = trim(preg_replace('/\s+/u', ' ', $note));
            if (!$dup) $this->add($partner, $pkg['kind'], $qty, 'Merkez yükledi: '.$pkg['name'].($count > 1 ? ' × '.$count : '').($note !== '' ? ' · '.$note : ''), $ref, $now, $actor);
        } finally {
            $this->db->query("SELECT RELEASE_LOCK($lock)");
        }
        return ['balances' => $this->balances($partner), 'kind' => $pkg['kind'], 'quantity' => $qty, 'duplicate' => $dup];
    }

    /** Merkez ekranı için bayinin ek kredi durumu. */
    public function status(string $partner): array
    {
        $q = $this->db->prepare('SELECT id,code,name,phone,active FROM partner_account WHERE id=?');
        $q->execute([$partner]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new RuntimeException('Bayi bulunamadı.', 404);
        $q = $this->db->prepare('SELECT plan_name,kind,ends_on FROM clinic_subscription WHERE partner_id=? ORDER BY ends_on DESC,id DESC LIMIT 1');
        $q->execute([$partner]);
        $sub = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        return ['partner' => $p + ['subscription' => $sub], 'ended' => $this->ended($partner), 'eligible' => $this->eligible($partner),
            'balances' => $this->balances($partner), 'ledger' => $this->ledger($partner, 30)];
    }

    // ---------------- Satın alma teslimi ----------------
    /** Ödenen ek paket siparişini krediye çevirir (SaasPayment::activate içinden, aynı işlem içinde). */
    public function grant(array $order, int $now): void
    {
        // Sipariş anındaki tür ve adet talimatın sonunda saklanır: [ek:sms:1000] (katalog sonradan değişse de esas alınır).
        $kind = null; $qty = null;
        if (preg_match('/\[ek:([a-z]+):(\d{1,8})\]\z/', (string)($order['instruction'] ?? ''), $m)) { $kind = $m[1]; $qty = (int)$m[2]; }
        else foreach ($this->catalog() as $r) if ($r['id'] === substr((string)$order['plan_id'], 6)) { $kind = $r['kind']; $qty = $r['quantity']; }
        if (!isset(self::KINDS[$kind]) || !is_int($qty) || $qty < 1) throw new RuntimeException('Ek paket bulunamadı; siparişi destekle kontrol edin.', 409);
        $this->add((string)$order['partner_id'], $kind, $qty, 'Ek paket satın alındı: '.$order['plan_name'], 'order:'.$order['id'], $now, (string)($order['created_by'] ?? ''));
    }

    /** Paket sınırlarına satın alınan artışları ekler (sınırsız olanlar değişmez). */
    public function raise(string $partner, array $limits): array
    {
        try { $b = $this->balances($partner); } catch (\Throwable) { return $limits; }
        foreach (self::RAISE as $k) if (array_key_exists($k, $limits) && $limits[$k] !== null && $b[$k] > 0) $limits[$k] += $b[$k];
        return $limits;
    }
}
