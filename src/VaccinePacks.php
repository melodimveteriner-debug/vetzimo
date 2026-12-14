<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

require_once __DIR__.'/ClinicAccess.php';
require_once __DIR__.'/WorkspaceRepository.php';

use PDO;
use RuntimeException;

/**
 * Aşı paketleri: çok dozlu aşı/uygulama paketlerinin peşin satışı, her uygulamada paketten doz düşümü ve kalan doz takibi.
 *
 * - Paket şablonu (ör. "Yavru köpek karma paketi": 3 × Karma, 2 × Kuduz, 1 × İç parazit) bayi geneli veya tek şube için tanımlanır.
 * - Satışta şablonun o anki hali pakete kopyalanır; şablon sonradan değişse de satılmış paketin içeriği ve fiyatı değişmez.
 * - Doz düşümü satır kilidiyle yapılır (used < total koşullu UPDATE); aynı aşı kaydı iki kez düşülemez (benzersiz anahtar).
 * - Tutarlar kuruş cinsinden tamsayı tutulur; kullanılmamış dozların değeri "ertelenmiş gelir" olarak raporlanır.
 * - İptal/iade, süre uzatma ve şablon yönetimi yalnız bayi ve şube yöneticisine açıktır.
 */
final class VaccinePacks
{
    private const MAX_ITEMS = 12;
    private const MAX_DOSES = 24;
    private const METHODS = ['Kart', 'Nakit', 'Havale', 'Diğer'];
    private const ID = '/\A[A-Za-z0-9_.:-]{1,80}\z/';

    public function __construct(private readonly PDO $db) {}

    public static function ensure(PDO $db): void
    {
        static $done = [];
        $k = spl_object_id($db);
        if (isset($done[$k])) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $db->exec("CREATE TABLE IF NOT EXISTS vpack_plan (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL DEFAULT '',
            name VARCHAR(80) NOT NULL, species VARCHAR(20) NOT NULL DEFAULT 'Tümü', items TEXT NOT NULL, price INT UNSIGNED NOT NULL, valid_days SMALLINT UNSIGNED NOT NULL DEFAULT 365,
            note VARCHAR(240) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1, created_by VARCHAR(160) NOT NULL DEFAULT '', created_at INT UNSIGNED NOT NULL, updated_at INT UNSIGNED NOT NULL,
            KEY vpack_plan_partner (partner_id, active)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS vpack (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL,
            plan_id CHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '', req CHAR(32) CHARACTER SET ascii NOT NULL, patient_id VARCHAR(80) NOT NULL, patient_name VARCHAR(80) NOT NULL DEFAULT '',
            owner_id VARCHAR(80) NOT NULL DEFAULT '', owner_name VARCHAR(120) NOT NULL DEFAULT '', name VARCHAR(80) NOT NULL, price INT UNSIGNED NOT NULL, list_price INT UNSIGNED NOT NULL DEFAULT 0,
            paid INT UNSIGNED NOT NULL DEFAULT 0, method VARCHAR(10) NOT NULL DEFAULT 'Nakit', sale_id VARCHAR(80) NOT NULL DEFAULT '', sold_by VARCHAR(160) NOT NULL DEFAULT '', sold_at INT UNSIGNED NOT NULL,
            expires CHAR(10) CHARACTER SET ascii NOT NULL, status VARCHAR(10) CHARACTER SET ascii NOT NULL DEFAULT 'active', refund INT UNSIGNED NOT NULL DEFAULT 0, closed_by VARCHAR(160) NOT NULL DEFAULT '',
            closed_at INT UNSIGNED NULL, note VARCHAR(240) NOT NULL DEFAULT '', UNIQUE KEY vpack_req (partner_id, req), KEY vpack_patient (partner_id, patient_id, status),
            KEY vpack_branch (partner_id, branch_id, status, sold_at)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS vpack_item (pack_id CHAR(32) CHARACTER SET ascii NOT NULL, idx TINYINT UNSIGNED NOT NULL, partner_id VARCHAR(80) NOT NULL,
            vaccine_id VARCHAR(80) NOT NULL DEFAULT '', name VARCHAR(80) NOT NULL, norm VARCHAR(80) NOT NULL, total TINYINT UNSIGNED NOT NULL, used TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (pack_id, idx), KEY vpack_item_partner (partner_id)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS vpack_use (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL DEFAULT '',
            pack_id CHAR(32) CHARACTER SET ascii NOT NULL, idx TINYINT UNSIGNED NOT NULL, followup_id VARCHAR(80) NULL, ref VARCHAR(80) NOT NULL DEFAULT '', req CHAR(32) CHARACTER SET ascii NULL,
            day CHAR(10) CHARACTER SET ascii NOT NULL, by_id VARCHAR(80) NOT NULL DEFAULT '', by_name VARCHAR(160) NOT NULL DEFAULT '', source VARCHAR(6) CHARACTER SET ascii NOT NULL DEFAULT 'manual', at INT UNSIGNED NOT NULL,
            reversed_at INT UNSIGNED NULL, reversed_by VARCHAR(160) NOT NULL DEFAULT '', UNIQUE KEY vpack_use_followup (partner_id, followup_id), UNIQUE KEY vpack_use_req (partner_id, req),
            KEY vpack_use_pack (pack_id), KEY vpack_use_day (partner_id, at)) $t");
        $done[$k] = true;
    }

    // ------------------------------------------------------------------ yardımcılar
    public static function today(int $now): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
    }

    /** Aşı adlarını karşılaştırmak için: küçük harf (Türkçe), yalnız harf ve rakam. */
    public static function norm(string $s): string
    {
        $s = strtr($s, ['I' => 'ı', 'İ' => 'i']);
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, ['ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
        return mb_substr(preg_replace('/[^a-z0-9]+/u', '', $s) ?? '', 0, 80);
    }

    private static function text(mixed $v, int $max): string
    {
        return trim(mb_substr(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string)$v : '') ?? '', 0, $max));
    }

    /** "1.250,50" / "1250.5" / 1250.5 → kuruş. Negatif veya geçersiz tutar reddedilir. */
    public static function money(mixed $v): int
    {
        if (is_int($v) || is_float($v)) $f = (float)$v;
        else {
            $s = str_replace([' ', '₺', 'TL'], '', trim((string)$v));
            if ($s === '') return 0;
            if (str_contains($s, ',')) $s = str_replace(['.', ','], ['', '.'], $s);
            elseif (preg_match('/^\d{1,3}(\.\d{3})+$/D', $s)) $s = str_replace('.', '', $s); // "2.400" = iki bin dört yüz
            if (!is_numeric($s)) throw new RuntimeException('Tutar geçersiz.', 422);
            $f = (float)$s;
        }
        if (!is_finite($f) || $f < 0 || $f > 10_000_000) throw new RuntimeException('Tutar geçersiz.', 422);
        return (int)round($f * 100);
    }

    private static function who(array $actor): string
    {
        return mb_substr(trim((string)(($actor['name'] ?? '') ?: ($actor['identifier'] ?? ''))), 0, 160);
    }

    private static function access(array $actor, bool $write): void
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) || ($actor['partner_id'] ?? '') === '') throw new RuntimeException('Aşı paketleri yalnız klinik ekibine açıktır.', 403);
        if (!ClinicAccess::feature($actor, 'vaccinePacks', $write)) throw new RuntimeException($write ? 'Aşı paketleri için düzenleme yetkiniz yok.' : 'Aşı paketleri paketinizde veya yetkilerinizde kapalı.', 403);
    }

    private static function manager(array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['dealer', 'branch'], true);
    }

    private static function requireManager(array $actor): void
    {
        if (!self::manager($actor)) throw new RuntimeException('Bu işlem yalnız klinik yöneticisine açıktır.', 403);
    }

    /** @return list<array{id:string,name:string}> */
    private function activeBranches(string $partner): array
    {
        $out = [];
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) {
            if (is_object($b) && ($b->status ?? '') !== 'Pasif' && preg_match(self::ID, (string)($b->id ?? ''))) $out[] = ['id' => (string)$b->id, 'name' => mb_substr((string)($b->name ?? ''), 0, 80)];
        }
        return $out;
    }

    /** Personel ve şube yöneticisi yalnız kendi şubesinde; bayi yöneticisi boş şubeyle "tüm şubeler" görünümünü açabilir. */
    private function branch(array $actor, string $branch, bool $allowAll): string
    {
        $branch = trim($branch);
        if (($actor['role'] ?? '') !== 'dealer') {
            $own = (string)($actor['branch_id'] ?? '');
            if ($branch !== '' && $branch !== $own) throw new RuntimeException('Bu şubenin kayıtlarına erişiminiz yok.', 403);
            $branch = $own;
        }
        $active = $this->activeBranches((string)$actor['partner_id']);
        if ($branch === '') {
            if ($allowAll && ($actor['role'] ?? '') === 'dealer') return '';
            if (($actor['role'] ?? '') === 'dealer' && count($active) === 1) return $active[0]['id'];
            throw new RuntimeException('Şube seçin.', 422);
        }
        if (!preg_match(self::ID, $branch)) throw new RuntimeException('Şube seçin.', 422);
        foreach ($active as $b) if ($b['id'] === $branch) return $branch;
        throw new RuntimeException('Şube bulunamadı.', 404);
    }

    private static function retry(callable $f): mixed
    {
        for ($try = 1; ; $try++) {
            try { return $f(); }
            catch (\PDOException $e) {
                if ($try >= 4 || !in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205], true)) throw $e;
                usleep(random_int(5000, 40000) * $try);
            }
        }
    }

    private function tx(callable $f): mixed
    {
        return self::retry(function () use ($f) {
            $this->db->beginTransaction();
            try { $r = $f(); $this->db->commit(); return $r; }
            catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        });
    }

    // ------------------------------------------------------------------ okuma
    public function overview(array $actor, array $q, int $now): array
    {
        self::access($actor, false);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $branch = $this->branch($actor, (string)($q['branch'] ?? ''), true);
        $today = self::today($now);
        $patient = (string)($q['patient'] ?? '');
        if ($patient !== '' && !preg_match(self::ID, $patient)) $patient = '';
        $status = (string)($q['status'] ?? 'active');
        $search = self::text($q['q'] ?? '', 60);

        $plans = $this->plans($partner, $branch, false);
        $where = ['p.partner_id=?']; $args = [$partner];
        if ($branch !== '') { $where[] = 'p.branch_id=?'; $args[] = $branch; }
        if ($patient !== '') { $where[] = 'p.patient_id=?'; $args[] = $patient; }
        elseif ($status === 'active') { $where[] = "p.status='active' AND p.expires>=?"; $args[] = $today; }
        elseif ($status === 'expired') { $where[] = "p.status='active' AND p.expires<?"; $args[] = $today; }
        elseif (in_array($status, ['done', 'cancel'], true)) { $where[] = 'p.status=?'; $args[] = $status; }
        if ($search !== '') { $where[] = '(p.patient_name LIKE ? OR p.owner_name LIKE ? OR p.name LIKE ?)'; $like = '%'.addcslashes($search, '%_\\').'%'; array_push($args, $like, $like, $like); }
        $s = $this->db->prepare('SELECT p.* FROM vpack p WHERE '.implode(' AND ', $where).' ORDER BY p.sold_at DESC LIMIT 300');
        $s->execute($args);
        $packs = $this->hydrate($s->fetchAll(PDO::FETCH_ASSOC), $today);

        return ['branch' => $branch, 'today' => $today, 'now' => $now, 'plans' => $plans, 'packs' => $packs, 'stats' => $this->stats($partner, $branch, $now, $today),
            'canManage' => self::manager($actor), 'canWrite' => ClinicAccess::feature($actor, 'vaccinePacks', true),
            'branches' => ($actor['role'] ?? '') === 'dealer' ? $this->activeBranches($partner) : [], 'methods' => self::METHODS];
    }

    /** Hasta kartı ve aşı formu için: hastanın kullanılabilir paketleri (tüm şubelerde). */
    public function forPatient(array $actor, string $patient, int $now): array
    {
        self::access($actor, false);
        self::ensure($this->db);
        if (!preg_match(self::ID, $patient)) throw new RuntimeException('Hasta seçin.', 422);
        $s = $this->db->prepare("SELECT * FROM vpack WHERE partner_id=? AND patient_id=? ORDER BY status='active' DESC, sold_at DESC LIMIT 50");
        $s->execute([(string)$actor['partner_id'], $patient]);
        return ['packs' => $this->hydrate($s->fetchAll(PDO::FETCH_ASSOC), self::today($now))];
    }

    private function plans(string $partner, string $branch, bool $activeOnly): array
    {
        $s = $this->db->prepare('SELECT id,branch_id,name,species,items,price,valid_days,note,active,updated_at FROM vpack_plan WHERE partner_id=?'.($activeOnly ? ' AND active=1' : '').' ORDER BY active DESC, name LIMIT 200');
        $s->execute([$partner]);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($branch !== '' && $r['branch_id'] !== '' && $r['branch_id'] !== $branch) continue;
            $items = json_decode((string)$r['items'], true) ?: [];
            $out[] = ['id' => $r['id'], 'branch' => $r['branch_id'], 'name' => $r['name'], 'species' => $r['species'], 'items' => $items, 'price' => (int)$r['price'],
                'validDays' => (int)$r['valid_days'], 'note' => $r['note'], 'active' => (bool)$r['active'], 'doses' => array_sum(array_column($items, 'doses'))];
        }
        return $out;
    }

    private function hydrate(array $rows, string $today): array
    {
        if (!$rows) return [];
        $ids = array_column($rows, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $items = [];
        $s = $this->db->prepare("SELECT pack_id,idx,vaccine_id,name,total,used FROM vpack_item WHERE pack_id IN ($in) ORDER BY idx");
        $s->execute($ids);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $items[$r['pack_id']][] = ['idx' => (int)$r['idx'], 'vaccine' => $r['vaccine_id'], 'name' => $r['name'], 'total' => (int)$r['total'], 'used' => (int)$r['used']];
        $uses = [];
        $s = $this->db->prepare("SELECT id,pack_id,idx,followup_id,ref,day,by_name,source,at,reversed_at,reversed_by FROM vpack_use WHERE pack_id IN ($in) ORDER BY at DESC");
        $s->execute($ids);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $uses[$r['pack_id']][] = ['id' => $r['id'], 'idx' => (int)$r['idx'], 'followup' => (string)($r['followup_id'] ?: $r['ref']), 'day' => $r['day'],
            'by' => $r['by_name'], 'source' => $r['source'], 'at' => (int)$r['at'], 'reversed' => $r['reversed_at'] !== null, 'reversedBy' => $r['reversed_by']];
        $out = [];
        foreach ($rows as $r) {
            $it = $items[$r['id']] ?? [];
            $total = array_sum(array_column($it, 'total')); $used = array_sum(array_column($it, 'used'));
            $state = $r['status'] === 'active' && $r['expires'] < $today ? 'expired' : $r['status'];
            $out[] = ['id' => $r['id'], 'branch' => $r['branch_id'], 'plan' => $r['plan_id'], 'patient' => $r['patient_id'], 'patientName' => $r['patient_name'], 'owner' => $r['owner_id'],
                'ownerName' => $r['owner_name'], 'name' => $r['name'], 'price' => (int)$r['price'], 'listPrice' => (int)$r['list_price'], 'paid' => (int)$r['paid'], 'method' => $r['method'],
                'sale' => $r['sale_id'], 'soldBy' => $r['sold_by'], 'soldAt' => (int)$r['sold_at'], 'expires' => $r['expires'], 'status' => $state, 'refund' => (int)$r['refund'],
                'closedBy' => $r['closed_by'], 'closedAt' => $r['closed_at'] === null ? null : (int)$r['closed_at'], 'note' => $r['note'], 'items' => $it, 'total' => $total, 'used' => $used,
                'remainingValue' => $total > 0 && in_array($state, ['active', 'expired'], true) ? (int)round((int)$r['price'] * ($total - $used) / $total) : 0, 'uses' => $uses[$r['id']] ?? []];
        }
        return $out;
    }

    /** Paket özeti (Aşı paketleri sayfası ve Patron ekranı). */
    public function stats(string $partner, string $branch, int $now, string $today): array
    {
        $b = $branch !== '' ? ' AND branch_id=?' : '';
        $args = $branch !== '' ? [$partner, $branch] : [$partner];
        $month = strtotime(substr($today, 0, 7).'-01 00:00:00 Europe/Istanbul') ?: $now - 30 * 86400;
        $soon = (new \DateTimeImmutable($today))->modify('+30 day')->format('Y-m-d');
        $s = $this->db->prepare("SELECT
              SUM(status='active' AND expires>=?) active_n,
              SUM(status='active' AND expires>=? AND expires<=?) soon_n,
              SUM(status='active' AND expires<?) expired_n,
              SUM(CASE WHEN sold_at>=? AND status<>'cancel' THEN price ELSE 0 END) month_sales,
              SUM(sold_at>=? AND status<>'cancel') month_n
            FROM vpack WHERE partner_id=?$b");
        $s->execute(array_merge([$today, $today, $soon, $today, $month, $month], $args));
        $r = $s->fetch(PDO::FETCH_ASSOC) ?: [];
        // Ertelenmiş gelir: etkin paketlerde henüz uygulanmamış dozların değeri.
        $d = $this->db->prepare("SELECT COALESCE(SUM(ROUND(p.price*(t.tot-t.usd)/NULLIF(t.tot,0))),0) FROM vpack p
            JOIN (SELECT pack_id, SUM(total) tot, SUM(used) usd FROM vpack_item WHERE partner_id=? GROUP BY pack_id) t ON t.pack_id=p.id
            WHERE p.partner_id=? AND p.status='active'".($branch !== '' ? ' AND p.branch_id=?' : ''));
        $d->execute($branch !== '' ? [$partner, $partner, $branch] : [$partner, $partner]);
        $u = $this->db->prepare('SELECT COUNT(*) FROM vpack_use WHERE partner_id=? AND at>=? AND at<=? AND reversed_at IS NULL'.($branch !== '' ? ' AND branch_id=?' : ''));
        $u->execute($branch !== '' ? [$partner, $month, $now, $branch] : [$partner, $month, $now]);
        return ['active' => (int)($r['active_n'] ?? 0), 'expiringSoon' => (int)($r['soon_n'] ?? 0), 'expired' => (int)($r['expired_n'] ?? 0),
            'monthSales' => (int)($r['month_sales'] ?? 0), 'monthCount' => (int)($r['month_n'] ?? 0),
            'deferred' => (int)$d->fetchColumn(), 'monthDoses' => (int)$u->fetchColumn()];
    }

    // ------------------------------------------------------------------ yazma
    public function act(array $actor, string $action, object $body, int $now): array
    {
        self::access($actor, true);
        self::ensure($this->db);
        $res = match ($action) {
            'plan' => $this->savePlan($actor, $body, $now),
            'plan-toggle' => $this->togglePlan($actor, $body, $now),
            'sell' => $this->sell($actor, $body, $now),
            'link-sale' => $this->linkSale($actor, $body),
            'use' => $this->useDose($actor, $body, $now, 'manual'),
            'auto' => $this->auto($actor, $body, $now),
            'undo' => $this->undo($actor, $body, $now),
            'extend' => $this->extend($actor, $body, $now),
            'cancel' => $this->cancel($actor, $body, $now),
            default => throw new RuntimeException('İstenen işlem bulunamadı.', 404),
        };
        return $res + ['ok' => true];
    }

    private function savePlan(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $id = (string)($b->id ?? '');
        $branch = (string)($b->branch ?? '');
        if (($actor['role'] ?? '') !== 'dealer') $branch = (string)$actor['branch_id'];
        elseif ($branch !== '') $branch = $this->branch($actor, $branch, false);
        $name = self::text($b->name ?? '', 80);
        if (mb_strlen($name) < 2) throw new RuntimeException('Paket adı girin.', 422);
        $species = self::text($b->species ?? 'Tümü', 20) ?: 'Tümü';
        $items = [];
        $seen = [];
        foreach (array_slice(is_array($b->items ?? null) ? $b->items : [], 0, self::MAX_ITEMS + 1) as $it) {
            $it = (array)$it;
            $n = self::text($it['name'] ?? '', 80);
            if ($n === '') continue;
            $doses = (int)($it['doses'] ?? 0);
            if ($doses < 1 || $doses > self::MAX_DOSES) throw new RuntimeException('Doz sayısı 1 ile 24 arasında olmalı.', 422);
            $vid = (string)($it['vaccine'] ?? '');
            if ($vid !== '' && !preg_match(self::ID, $vid)) $vid = '';
            $key = self::norm($n);
            if ($key === '' || isset($seen[$key])) throw new RuntimeException('Pakette aynı aşı iki kez yer alamaz; doz sayısını artırın.', 422);
            $seen[$key] = true;
            $items[] = ['vaccine' => $vid, 'name' => $n, 'doses' => $doses];
        }
        if (!$items) throw new RuntimeException('Pakete en az bir aşı ekleyin.', 422);
        if (count($items) > self::MAX_ITEMS) throw new RuntimeException('Bir pakette en fazla 12 kalem olabilir.', 422);
        $price = self::money($b->price ?? 0);
        if ($price <= 0) throw new RuntimeException('Paket fiyatı girin.', 422);
        $days = (int)($b->validDays ?? 365);
        if ($days < 7 || $days > 1095) throw new RuntimeException('Geçerlilik süresi 7 ile 1095 gün arasında olmalı.', 422);
        $note = self::text($b->note ?? '', 240);
        $json = json_encode($items, JSON_UNESCAPED_UNICODE);
        if ($id !== '') {
            if (!$this->planOwned($actor, $id)) throw new RuntimeException('Paket şablonu bulunamadı.', 404);
            $this->db->prepare('UPDATE vpack_plan SET branch_id=?,name=?,species=?,items=?,price=?,valid_days=?,note=?,updated_at=? WHERE id=? AND partner_id=?')
                ->execute([$branch, $name, $species, $json, $price, $days, $note, $now, $id, $partner]);
        } else {
            $c = $this->db->prepare('SELECT COUNT(*) FROM vpack_plan WHERE partner_id=?');
            $c->execute([$partner]);
            if ((int)$c->fetchColumn() >= 200) throw new RuntimeException('En fazla 200 paket şablonu tanımlanabilir.', 422);
            $id = bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO vpack_plan(id,partner_id,branch_id,name,species,items,price,valid_days,note,active,created_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,1,?,?,?)')
                ->execute([$id, $partner, $branch, $name, $species, $json, $price, $days, $note, self::who($actor), $now, $now]);
        }
        return ['id' => $id];
    }

    /** Şablon bu kişinin yönetebileceği bir şablon mu? Şube yöneticisi yalnız kendi şubesinin şablonlarını yönetir. */
    private function planOwned(array $actor, string $id): bool
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) return false;
        $q = $this->db->prepare('SELECT branch_id FROM vpack_plan WHERE id=? AND partner_id=?');
        $q->execute([$id, (string)$actor['partner_id']]);
        $b = $q->fetchColumn();
        return $b !== false && (($actor['role'] ?? '') === 'dealer' || $b === (string)($actor['branch_id'] ?? ''));
    }

    private function togglePlan(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $id = (string)($b->id ?? '');
        if (!$this->planOwned($actor, $id)) throw new RuntimeException('Paket şablonu bulunamadı.', 404);
        $this->db->prepare('UPDATE vpack_plan SET active=?, updated_at=? WHERE id=? AND partner_id=?')->execute([!empty($b->active) ? 1 : 0, $now, $id, (string)$actor['partner_id']]);
        return [];
    }

    private function sell(array $actor, object $b, int $now): array
    {
        $partner = (string)$actor['partner_id'];
        $branch = $this->branch($actor, (string)($b->branch ?? ''), false);
        $req = (string)($b->req ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $req)) throw new RuntimeException('İstek kimliği geçersiz.', 422);
        $patient = (string)($b->patient ?? '');
        if (!preg_match(self::ID, $patient)) throw new RuntimeException('Hasta seçin.', 422);
        $owner = (string)($b->owner ?? '');
        if ($owner !== '' && !preg_match(self::ID, $owner)) $owner = '';
        $planId = (string)($b->plan ?? '');
        $q = $this->db->prepare('SELECT * FROM vpack_plan WHERE id=? AND partner_id=? AND active=1');
        $q->execute([$planId, $partner]);
        $plan = $q->fetch(PDO::FETCH_ASSOC);
        if (!$plan || ($plan['branch_id'] !== '' && $plan['branch_id'] !== $branch)) throw new RuntimeException('Paket şablonu bulunamadı veya kullanımdan kaldırılmış.', 404);
        $listPrice = (int)$plan['price'];
        $price = isset($b->price) && $b->price !== '' && $b->price !== null ? self::money($b->price) : $listPrice;
        // İndirim personelde liste fiyatının %20'siyle sınırlı; yönetici dilediği fiyatı verebilir. Liste fiyatı üstü satış engellenmez.
        if (!self::manager($actor) && $price < (int)floor($listPrice * 0.8)) throw new RuntimeException('Liste fiyatının %20 altına indirim için yönetici onayı gerekir.', 403);
        if ($price <= 0) throw new RuntimeException('Satış fiyatı girin.', 422);
        $paid = self::money($b->paid ?? 0);
        if ($paid > $price) throw new RuntimeException('Tahsilat, paket fiyatından büyük olamaz.', 422);
        $method = in_array($b->method ?? '', self::METHODS, true) ? (string)$b->method : 'Nakit';
        $items = json_decode((string)$plan['items'], true) ?: [];
        $expires = (new \DateTimeImmutable(self::today($now)))->modify('+'.(int)$plan['valid_days'].' day')->format('Y-m-d');
        $saleId = (string)($b->sale ?? '');
        if ($saleId !== '' && !preg_match(self::ID, $saleId)) $saleId = '';
        // Aynı hastaya eşzamanlı satışlar sıraya girer (çift satış denetimi yarışa düşmesin); kilit yalnız bu hasta için, en çok 5 sn beklenir.
        $lock = 'vpk:'.md5($partner.'|'.$patient);
        $g = $this->db->prepare('SELECT GET_LOCK(?, 5)');
        $g->execute([$lock]);
        if ((int)$g->fetchColumn() !== 1) throw new RuntimeException('Bu hasta için başka bir satış sürüyor. Lütfen tekrar deneyin.', 429);
        try { return $this->sellTx($partner, $branch, $req, $patient, $owner, $plan, $listPrice, $price, $paid, $method, $items, $expires, $saleId, $actor, $b, $now); }
        catch (\PDOException $e) {
            // Aynı istek (çift tıklama/yeniden deneme) aynı anda iki kez geldi: ilk satılan paket döner.
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            $q = $this->db->prepare('SELECT id FROM vpack WHERE partner_id=? AND req=?');
            $q->execute([$partner, $req]);
            $id = $q->fetchColumn();
            if (!$id) throw $e;
            return ['id' => $id, 'repeat' => true, 'branch' => $branch];
        }
        finally { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }

    private function sellTx(string $partner, string $branch, string $req, string $patient, string $owner, array $plan, int $listPrice, int $price, int $paid, string $method, array $items, string $expires, string $saleId, array $actor, object $b, int $now): array
    {
        return $this->tx(function () use ($partner, $branch, $req, $patient, $owner, $plan, $listPrice, $price, $paid, $method, $items, $expires, $saleId, $actor, $b, $now) {
            $e = $this->db->prepare('SELECT id FROM vpack WHERE partner_id=? AND req=?');
            $e->execute([$partner, $req]);
            if ($id = $e->fetchColumn()) return ['id' => $id, 'repeat' => true, 'branch' => $branch];
            // Aynı hastaya aynı şablondan, kalan dozu olan ikinci etkin paket satılmasın (yanlışlıkla çift satış).
            if (empty($b->allowDuplicate)) {
                $d = $this->db->prepare("SELECT COUNT(*) FROM vpack p WHERE p.partner_id=? AND p.patient_id=? AND p.plan_id=? AND p.status='active' AND p.expires>=?
                    AND EXISTS (SELECT 1 FROM vpack_item i WHERE i.pack_id=p.id AND i.used<i.total) FOR UPDATE");
                $d->execute([$partner, $patient, $plan['id'], self::today($now)]);
                if ((int)$d->fetchColumn() > 0) throw new RuntimeException('Bu hastanın aynı pakette kullanılmamış dozları var. Yine de satmak için onaylayın.', 409);
            }
            $id = bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO vpack(id,partner_id,branch_id,plan_id,req,patient_id,patient_name,owner_id,owner_name,name,price,list_price,paid,method,sale_id,sold_by,sold_at,expires,status,note)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'active\',?)')
                ->execute([$id, $partner, $branch, $plan['id'], $req, $patient, self::text($b->patientName ?? '', 80), $owner, self::text($b->ownerName ?? '', 120), $plan['name'],
                    $price, $listPrice, $paid, $method, $saleId, self::who($actor), $now, $expires, self::text($b->note ?? '', 240)]);
            $ins = $this->db->prepare('INSERT INTO vpack_item(pack_id,idx,partner_id,vaccine_id,name,norm,total,used) VALUES (?,?,?,?,?,?,?,0)');
            foreach (array_values($items) as $i => $it) $ins->execute([$id, $i, $partner, (string)($it['vaccine'] ?? ''), (string)$it['name'], self::norm((string)$it['name']), (int)$it['doses']]);
            return ['id' => $id, 'branch' => $branch, 'price' => $price, 'paid' => $paid];
        });
    }

    private function packFor(array $actor, string $id, bool $lock): array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new RuntimeException('Paket bulunamadı.', 404);
        $q = $this->db->prepare('SELECT * FROM vpack WHERE id=? AND partner_id=?'.($lock ? ' FOR UPDATE' : ''));
        $q->execute([$id, (string)$actor['partner_id']]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new RuntimeException('Paket bulunamadı.', 404);
        // Şube yöneticisi ve personel başka şubenin paketini yönetemez; doz düşümü (auto) bu kontrolü kendisi yapar.
        if (($actor['role'] ?? '') !== 'dealer' && $p['branch_id'] !== (string)($actor['branch_id'] ?? '')) throw new RuntimeException('Bu paket başka bir şubeye ait.', 403);
        return $p;
    }

    private function linkSale(array $actor, object $b): array
    {
        $p = $this->packFor($actor, (string)($b->id ?? ''), false);
        $sale = (string)($b->sale ?? '');
        if (!preg_match(self::ID, $sale)) throw new RuntimeException('Satış kaydı geçersiz.', 422);
        $this->db->prepare("UPDATE vpack SET sale_id=? WHERE id=? AND sale_id=''")->execute([$sale, $p['id']]);
        return [];
    }

    /** Pakette belirtilen kalemden bir doz düşer. $followup verilirse aynı aşı kaydı ikinci kez düşülemez. */
    private function deduct(array $actor, array $pack, int $idx, ?string $followup, ?string $req, string $source, int $now): array
    {
        $today = self::today($now);
        if ($pack['status'] !== 'active') throw new RuntimeException($pack['status'] === 'cancel' ? 'Bu paket iptal edilmiş.' : 'Bu paketin tüm dozları kullanılmış.', 409);
        if ($pack['expires'] < $today) throw new RuntimeException('Paketin süresi dolmuş. Yönetici süreyi uzatabilir.', 409);
        $u = $this->db->prepare('UPDATE vpack_item SET used=used+1 WHERE pack_id=? AND idx=? AND used<total');
        $u->execute([$pack['id'], $idx]);
        if (!$u->rowCount()) throw new RuntimeException('Bu aşı için pakette kalan doz yok.', 409);
        try {
            $this->db->prepare('INSERT INTO vpack_use(id,partner_id,branch_id,pack_id,idx,followup_id,ref,req,day,by_id,by_name,source,at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([bin2hex(random_bytes(16)), $pack['partner_id'], (string)($actor['branch_id'] ?? '') ?: $pack['branch_id'], $pack['id'], $idx, $followup, (string)$followup, $req, $today, mb_substr((string)($actor['membership_id'] ?? ''), 0, 80), self::who($actor), $source, $now]);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) throw new RuntimeException($followup ? 'Bu aşı kaydı paketten zaten düşülmüş.' : 'Bu işlem zaten kaydedildi.', 409);
            throw $e;
        }
        $left = $this->db->prepare('SELECT SUM(total-used) FROM vpack_item WHERE pack_id=?');
        $left->execute([$pack['id']]);
        $remaining = (int)$left->fetchColumn();
        if ($remaining === 0) $this->db->prepare("UPDATE vpack SET status='done', closed_at=?, closed_by=? WHERE id=?")->execute([$now, self::who($actor), $pack['id']]);
        $it = $this->db->prepare('SELECT name,total,used FROM vpack_item WHERE pack_id=? AND idx=?');
        $it->execute([$pack['id'], $idx]);
        $row = $it->fetch(PDO::FETCH_ASSOC);
        return ['pack' => $pack['id'], 'packName' => $pack['name'], 'item' => $row['name'], 'itemLeft' => (int)$row['total'] - (int)$row['used'], 'remaining' => $remaining];
    }

    private function useDose(array $actor, object $b, int $now, string $source): array
    {
        $req = (string)($b->req ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $req)) throw new RuntimeException('İstek kimliği geçersiz.', 422);
        $followup = (string)($b->followup ?? '');
        $followup = $followup !== '' && preg_match(self::ID, $followup) ? $followup : null;
        $idx = (int)($b->idx ?? -1);
        return ['used' => $this->tx(function () use ($actor, $b, $idx, $followup, $req, $source, $now) {
            $r = $this->db->prepare('SELECT 1 FROM vpack_use WHERE partner_id=? AND req=?');
            $r->execute([(string)$actor['partner_id'], $req]);
            if ($r->fetchColumn()) throw new RuntimeException('Bu işlem zaten kaydedildi.', 409);
            $pack = $this->packFor($actor, (string)($b->id ?? ''), true);
            return $this->deduct($actor, $pack, $idx, $followup, $req, $source, $now);
        })];
    }

    /**
     * Aşı kaydı "Tamamlandı" olunca çağrılır: hastanın etkin paketlerinden bu aşıyı içeren ve süresi en yakın dolan pakete düşer.
     * Eşleşme önce aşı listesi kimliğiyle, sonra aşı adıyla yapılır. Uygun paket yoksa hiçbir şey yapmaz.
     */
    private function auto(array $actor, object $b, int $now): array
    {
        $partner = (string)$actor['partner_id'];
        $patient = (string)($b->patient ?? '');
        $followup = (string)($b->followup ?? '');
        if (!preg_match(self::ID, $patient) || !preg_match(self::ID, $followup)) throw new RuntimeException('Aşı kaydı geçersiz.', 422);
        $vaccine = (string)($b->vaccine ?? '');
        $norm = self::norm((string)($b->title ?? ''));
        if ($vaccine === '' && $norm === '') return ['used' => null];
        return ['used' => $this->tx(function () use ($actor, $partner, $patient, $followup, $vaccine, $norm, $now) {
            $x = $this->db->prepare('SELECT 1 FROM vpack_use WHERE partner_id=? AND followup_id=?');
            $x->execute([$partner, $followup]);
            if ($x->fetchColumn()) return null;
            $today = self::today($now);
            $q = $this->db->prepare("SELECT p.id, i.idx, (i.vaccine_id<>'' AND i.vaccine_id=?) by_id FROM vpack p JOIN vpack_item i ON i.pack_id=p.id
                WHERE p.partner_id=? AND p.patient_id=? AND p.status='active' AND p.expires>=? AND i.used<i.total AND ((i.vaccine_id<>'' AND i.vaccine_id=?) OR (i.norm<>'' AND i.norm=?))
                ORDER BY by_id DESC, p.expires, p.sold_at LIMIT 1");
            $q->execute([$vaccine, $partner, $patient, $today, $vaccine, $norm]);
            $hit = $q->fetch(PDO::FETCH_ASSOC);
            if (!$hit) return null;
            $l = $this->db->prepare('SELECT * FROM vpack WHERE id=? FOR UPDATE');
            $l->execute([$hit['id']]);
            $pack = $l->fetch(PDO::FETCH_ASSOC);
            try { return $this->deduct($actor, $pack, (int)$hit['idx'], $followup, null, 'auto', $now); }
            catch (RuntimeException $e) { if ($e->getCode() === 409) return null; throw $e; }
        })];
    }

    /** Doz düşümünü geri alır: yönetici her zaman, düşen kişi aynı gün içinde. */
    private function undo(array $actor, object $b, int $now): array
    {
        $useId = (string)($b->use ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $useId)) throw new RuntimeException('Kayıt bulunamadı.', 404);
        return $this->tx(function () use ($actor, $useId, $now) {
            $q = $this->db->prepare('SELECT * FROM vpack_use WHERE id=? AND partner_id=? FOR UPDATE');
            $q->execute([$useId, (string)$actor['partner_id']]);
            $use = $q->fetch(PDO::FETCH_ASSOC);
            if (!$use || $use['reversed_at'] !== null) throw new RuntimeException('Kayıt bulunamadı veya zaten geri alınmış.', 404);
            $pack = $this->packFor($actor, (string)$use['pack_id'], true);
            if (!self::manager($actor) && ($use['by_id'] === '' || $use['by_id'] !== (string)($actor['membership_id'] ?? '') || $use['day'] !== self::today($now))) throw new RuntimeException('Yalnız kendi bugünkü kaydınızı geri alabilirsiniz; diğerleri için yöneticiye başvurun.', 403);
            if ($pack['status'] === 'cancel') throw new RuntimeException('İptal edilmiş paketin kaydı değiştirilemez.', 409);
            $this->db->prepare('UPDATE vpack_item SET used=used-1 WHERE pack_id=? AND idx=? AND used>0')->execute([$pack['id'], (int)$use['idx']]);
            // followup_id boşaltılır: aynı aşı kaydı düzeltilip yeniden "Tamamlandı" yapılırsa tekrar düşülebilsin; iz ref sütununda kalır.
            $this->db->prepare('UPDATE vpack_use SET reversed_at=?, reversed_by=?, followup_id=NULL, req=NULL WHERE id=?')->execute([$now, self::who($actor), $useId]);
            if ($pack['status'] === 'done') $this->db->prepare("UPDATE vpack SET status='active', closed_at=NULL, closed_by='' WHERE id=?")->execute([$pack['id']]);
            return [];
        });
    }

    private function extend(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $date = (string)($b->expires ?? '');
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) throw new RuntimeException('Tarih geçersiz.', 422);
        if ($date < self::today($now)) throw new RuntimeException('Yeni bitiş tarihi bugünden önce olamaz.', 422);
        if ($date > (new \DateTimeImmutable(self::today($now)))->modify('+3 year')->format('Y-m-d')) throw new RuntimeException('Süre en fazla 3 yıl uzatılabilir.', 422);
        return $this->tx(function () use ($actor, $b, $date) {
            $pack = $this->packFor($actor, (string)($b->id ?? ''), true);
            if ($pack['status'] === 'cancel') throw new RuntimeException('Bu paket iptal edilmiş.', 409);
            $this->db->prepare('UPDATE vpack SET expires=? WHERE id=?')->execute([$date, $pack['id']]);
            return [];
        });
    }

    /** İptal ve iade: önerilen iade = ödenen tutar − kullanılan dozların değeri (en az 0). Yönetici tutarı değiştirebilir. */
    private function cancel(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $reason = self::text($b->reason ?? '', 240);
        if (mb_strlen($reason) < 3) throw new RuntimeException('İptal nedenini yazın.', 422);
        return $this->tx(function () use ($actor, $b, $reason, $now) {
            $pack = $this->packFor($actor, (string)($b->id ?? ''), true);
            if ($pack['status'] === 'cancel') throw new RuntimeException('Bu paket zaten iptal edilmiş.', 409);
            $t = $this->db->prepare('SELECT SUM(total), SUM(used) FROM vpack_item WHERE pack_id=?');
            $t->execute([$pack['id']]);
            [$total, $used] = array_map('intval', $t->fetch(PDO::FETCH_NUM));
            $usedValue = $total > 0 ? (int)round((int)$pack['price'] * $used / $total) : 0;
            $suggest = max(0, (int)$pack['paid'] - $usedValue);
            $refund = isset($b->refund) && $b->refund !== '' && $b->refund !== null ? self::money($b->refund) : $suggest;
            if ($refund > (int)$pack['paid']) throw new RuntimeException('İade, tahsil edilen tutardan büyük olamaz.', 422);
            $this->db->prepare("UPDATE vpack SET status='cancel', refund=?, closed_at=?, closed_by=?, note=? WHERE id=?")
                ->execute([$refund, $now, self::who($actor), mb_substr(trim($pack['note'].' · İptal: '.$reason, ' ·'), 0, 240), $pack['id']]);
            return ['refund' => $refund, 'suggested' => $suggest, 'usedValue' => $usedValue];
        });
    }
}
