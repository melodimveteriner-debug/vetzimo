<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

require_once __DIR__.'/ClinicAccess.php';
require_once __DIR__.'/WorkspaceRepository.php';

use PDO;
use RuntimeException;

/**
 * Çoklu kasa ve nakit yönetimi: her şubede birden çok kasa (nakit çekmecesi, POS, banka, diğer), kasalar arası aktarım,
 * para giriş/çıkış düzeltmesi, gün sonu sayımı (banknot/madeni para dökümüyle) ve Z raporu.
 *
 * - Ödeme yöntemleri (Nakit, Kart, Havale, Diğer) şube içinde en çok bir kasaya bağlanır; satış tahsilatı, ek tahsilat,
 *   tedarikçi ödemesi ve gelir/gider kayıtları yöntemlerine göre kendiliğinden ilgili kasaya akar (ikinci bir kayıt yazılmaz).
 * - Bakiye sunucuda hesaplanır: son gün sonu sayımı (yoksa açılış bakiyesi) çapa alınır; yalnız ondan sonraki kayıtlar okunur.
 * - Aktarım ve düzeltmeler değiştirilemez; yalnız ters kayıtla geri alınır. Nakit kasası eksiye düşürülemez.
 * - Ortak kayıt kullanan şubelerde hareket, işlemin yapıldığı şubeye (atBranch) yazılır.
 * - Tutarlar kuruş cinsinden tamsayıdır.
 */
final class CashBoxes
{
    public const KINDS = ['cash', 'pos', 'bank', 'other'];
    public const METHODS = ['Nakit', 'Kart', 'Havale', 'Diğer'];
    /** Banknot ve madeni paralar (kuruş). */
    public const DENOMS = [20000, 10000, 5000, 2000, 1000, 500, 100, 50, 25, 10, 5];
    private const MAX_BOXES = 20;
    private const ID = '/\A[A-Za-z0-9_.:-]{1,80}\z/';
    private const HEX = '/\A[a-f0-9]{32}\z/';
    private const NON_CASH = ['İndirim', 'Borç silme'];
    private const COUNT_BACK_DAYS = 3;

    public function __construct(private readonly PDO $db) {}

    public static function ensure(PDO $db): void
    {
        static $done = [];
        $k = spl_object_id($db);
        if (isset($done[$k])) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $db->exec("CREATE TABLE IF NOT EXISTS cash_box (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL,
            name VARCHAR(60) NOT NULL, kind VARCHAR(8) CHARACTER SET ascii NOT NULL DEFAULT 'cash', methods VARCHAR(60) NOT NULL DEFAULT '', opening BIGINT NOT NULL DEFAULT 0,
            start_day CHAR(10) CHARACTER SET ascii NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, sort SMALLINT NOT NULL DEFAULT 0, note VARCHAR(240) NOT NULL DEFAULT '',
            created_by VARCHAR(160) NOT NULL DEFAULT '', created_at INT UNSIGNED NOT NULL, updated_at INT UNSIGNED NOT NULL, KEY cash_box_branch (partner_id, branch_id, active)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS cash_move (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL,
            box_id CHAR(32) CHARACTER SET ascii NOT NULL, kind VARCHAR(12) CHARACTER SET ascii NOT NULL, amount BIGINT NOT NULL, peer_box CHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '',
            grp CHAR(32) CHARACTER SET ascii NOT NULL, req CHAR(32) CHARACTER SET ascii NULL, reverses CHAR(32) CHARACTER SET ascii NULL, day CHAR(10) CHARACTER SET ascii NOT NULL,
            note VARCHAR(240) NOT NULL DEFAULT '', by_name VARCHAR(160) NOT NULL DEFAULT '', at INT UNSIGNED NOT NULL,
            UNIQUE KEY cash_move_req (partner_id, req), UNIQUE KEY cash_move_rev (reverses), KEY cash_move_box (box_id, day), KEY cash_move_grp (grp), KEY cash_move_partner (partner_id, branch_id, day)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS cash_count (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL,
            box_id CHAR(32) CHARACTER SET ascii NOT NULL, day CHAR(10) CHARACTER SET ascii NOT NULL, expected BIGINT NOT NULL, counted BIGINT NOT NULL, diff BIGINT NOT NULL,
            denoms VARCHAR(400) NOT NULL DEFAULT '', note VARCHAR(240) NOT NULL DEFAULT '', status VARCHAR(9) CHARACTER SET ascii NOT NULL DEFAULT 'closed', history TEXT NULL,
            by_name VARCHAR(160) NOT NULL DEFAULT '', at INT UNSIGNED NOT NULL, UNIQUE KEY cash_count_day (box_id, day), KEY cash_count_partner (partner_id, branch_id, day)) $t");
        $done[$k] = true;
    }

    // ------------------------------------------------------------------ yardımcılar
    public static function today(int $now): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
    }

    private static function shift(string $day, int $days): string
    {
        return (new \DateTimeImmutable($day.' 12:00:00', new \DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '').$days.' day')->format('Y-m-d');
    }

    private static function day(mixed $v): string
    {
        $d = is_string($v) ? trim($v) : '';
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new RuntimeException('Geçerli bir gün seçin.', 422);
        return $d;
    }

    private static function text(mixed $v, int $max): string
    {
        return trim(mb_substr(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string)$v : '') ?? '', 0, $max));
    }

    /** "1.250,50" / "1250.5" / "2.400" → kuruş. Negatif veya geçersiz tutar reddedilir. */
    public static function money(mixed $v, bool $allowZero = false): int
    {
        if (is_int($v) || is_float($v)) $f = (float)$v;
        else {
            $s = str_replace([' ', '₺', 'TL'], '', trim((string)$v));
            if ($s === '') $s = '0';
            if (str_contains($s, ',')) $s = str_replace(['.', ','], ['', '.'], $s);
            elseif (preg_match('/^\d{1,3}(\.\d{3})+$/D', $s)) $s = str_replace('.', '', $s);
            if (!is_numeric($s)) throw new RuntimeException('Tutar geçersiz.', 422);
            $f = (float)$s;
        }
        if (!is_finite($f) || $f < 0 || $f > 100_000_000) throw new RuntimeException('Tutar geçersiz.', 422);
        $c = (int)round($f * 100);
        if ($c === 0 && !$allowZero) throw new RuntimeException('Tutar sıfırdan büyük olmalı.', 422);
        return $c;
    }

    /** Kayıtlardaki "1250.50" biçimli tutar → kuruş (hatalı değer 0 sayılır; kayıt doğrulaması uygulamada yapılmıştır). */
    private static function cents(mixed $v): int
    {
        $s = is_scalar($v) ? trim((string)$v) : '';
        if (!preg_match('/\A-?\d{1,10}(?:\.\d{1,2})?\z/', $s)) return 0;
        return (int)round((float)$s * 100);
    }

    private static function who(array $actor): string
    {
        return mb_substr(trim((string)(($actor['name'] ?? '') ?: ($actor['identifier'] ?? ''))), 0, 160);
    }

    private static function manager(array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['dealer', 'branch'], true);
    }

    private static function requireManager(array $actor): void
    {
        if (!self::manager($actor)) throw new RuntimeException('Bu işlem yalnız klinik yöneticisine açıktır.', 403);
    }

    public static function access(array $actor, bool $write): void
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) || ($actor['partner_id'] ?? '') === '') throw new RuntimeException('Kasalar yalnız klinik ekibine açıktır.', 403);
        if (!ClinicAccess::feature($actor, 'cashBoxes', $write)) throw new RuntimeException($write ? 'Kasalar için düzenleme yetkiniz yok.' : 'Kasalar paketinizde veya yetkilerinizde kapalı.', 403);
        if (!ClinicAccess::allowed($actor, 'expenses', $write)) throw new RuntimeException('Kasalar için Kasa ve Muhasebe yetkisi gerekir.', 403);
    }

    /** @return array<string,array{id:string,name:string,data:string}> etkin şubeler (fiziksel şube → veri şubesi). */
    private function branches(string $partner): array
    {
        $out = [];
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) {
            if (!is_object($b) || ($b->status ?? '') === 'Pasif' || !preg_match(self::ID, (string)($b->id ?? ''))) continue;
            $id = (string)$b->id;
            $out[$id] = ['id' => $id, 'name' => mb_substr((string)($b->name ?? '') ?: $id, 0, 80), 'data' => (string)(($b->sharedWith ?? '') ?: $id)];
        }
        return $out;
    }

    /** Personel ve şube yöneticisi yalnız kendi şubesinde; bayi yöneticisi boş şubeyle "tüm şubeler" özetini açabilir. */
    private function branch(array $actor, string $branch, bool $allowAll): string
    {
        $branch = trim($branch);
        if (($actor['role'] ?? '') !== 'dealer') {
            $own = (string)($actor['branch_id'] ?? '');
            if ($branch !== '' && $branch !== $own) throw new RuntimeException('Bu şubenin kayıtlarına erişiminiz yok.', 403);
            $branch = $own;
        }
        $active = $this->branches((string)$actor['partner_id']);
        if ($branch === '') {
            if ($allowAll && ($actor['role'] ?? '') === 'dealer') return '';
            if (($actor['role'] ?? '') === 'dealer' && count($active) === 1) return (string)array_key_first($active);
            throw new RuntimeException('Şube seçin.', 422);
        }
        if (!preg_match(self::ID, $branch) || !isset($active[$branch])) throw new RuntimeException('Şube bulunamadı.', 404);
        return $branch;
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

    /** Bayi başına tek yazıcı: bakiye denetimi ile hareket yazımı arasında başka bir işlem araya giremez. */
    private function locked(string $partner, callable $f): mixed
    {
        $lock = 'vzcash-'.substr(sha1($partner), 0, 40);
        $g = $this->db->prepare('SELECT GET_LOCK(?, 8)');
        $g->execute([$lock]);
        if ((int)$g->fetchColumn() !== 1) throw new RuntimeException('Kasa şu anda başka bir işlemle güncelleniyor. Birkaç saniye sonra tekrar deneyin.', 409);
        try { return $f(); }
        finally { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }

    // ------------------------------------------------------------------ kasa listesi ve bakiye
    /** @return list<array<string,mixed>> */
    private function boxes(string $partner, string $branch, bool $activeOnly): array
    {
        $q = $this->db->prepare('SELECT id, branch_id, name, kind, methods, opening, start_day, active, sort, note, created_by, created_at FROM cash_box WHERE partner_id=? AND branch_id=?'
            .($activeOnly ? ' AND active=1' : '').' ORDER BY active DESC, sort, created_at, id');
        $q->execute([$partner, $branch]);
        return array_map(static fn($r) => ['id' => $r['id'], 'branch' => $r['branch_id'], 'name' => $r['name'], 'kind' => $r['kind'],
            'methods' => array_values(array_filter(explode(',', (string)$r['methods']), static fn($m) => in_array($m, self::METHODS, true))),
            'opening' => (int)$r['opening'], 'start' => $r['start_day'], 'active' => (bool)$r['active'], 'sort' => (int)$r['sort'], 'note' => $r['note'],
            'createdBy' => $r['created_by'], 'createdAt' => (int)$r['created_at']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Sayılan en son kapalı gün sonu (verilen günden önce, $inclusive ise o gün dahil). */
    private function anchor(string $boxId, string $day, bool $inclusive): ?array
    {
        $q = $this->db->prepare("SELECT day, counted, at FROM cash_count WHERE box_id=? AND status='closed' AND day ".($inclusive ? '<=' : '<').' ? ORDER BY day DESC LIMIT 1');
        $q->execute([$boxId, $day]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ? ['day' => $r['day'], 'counted' => (int)$r['counted'], 'at' => (int)$r['at']] : null;
    }

    /**
     * Şubenin $from gününden (dahil) $to gününe (dahil) kadarki kayıt hareketleri, yöntemine göre.
     * @return list<array{day:string,at:int,method:string,amount:int,source:string,label:string,ref:string}>
     */
    private function recordFlows(string $partner, array $site, string $from, string $to): array
    {
        $q = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $q->execute(['partner:'.$partner]);
        $set = $q->fetchColumn();
        if ($set === false || $from > $to) return [];
        WorkspaceRepository::headroom(256);
        $data = $site['data'];
        // Fiziksel şube: atBranch; yoksa sunucunun her yeni kayda yazdığı "site" (aynı veri grubundaki bir şubeyse); o da yoksa veri şubesi.
        $group = array_map(static fn($s) => $s['data'], $this->branches($partner));
        $out = [];
        $r = $this->db->prepare("SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? AND branch_id=? AND JSON_VALUE(record_data,'$.date') BETWEEN ? AND ?");
        foreach (['sales', 'collections', 'payments', 'expenses'] as $coll) {
            $r->execute([(int)$set, $coll, $data, $from, $to.'~']);
            while (($raw = $r->fetchColumn()) !== false) {
                $x = json_decode((string)$raw);
                if (!is_object($x)) continue;
                $mark = self::physical($x, $data, $group);
                if ($site['id'] === $data ? ($mark !== '' && $mark !== $data) : $mark !== $site['id']) continue;
                $day = substr((string)($x->date ?? ''), 0, 10);
                if ($day < $from || $day > $to) continue;
                $method = (string)($x->method ?? '');
                if ($method === '' || in_array($method, self::NON_CASH, true)) continue;
                $at = ($t = strtotime((string)($x->createdAt ?? ''))) !== false ? $t : 0;
                [$amount, $label] = match ($coll) {
                    'sales' => [self::cents($x->paid ?? 0), 'Satış tahsilatı'],
                    'collections' => [self::cents($x->amount ?? 0), 'Ek tahsilat'],
                    'payments' => [-self::cents($x->amount ?? 0), 'Tedarikçi ödemesi'],
                    default => [(($x->type ?? '') === 'Gelir' ? 1 : -1) * self::cents($x->amount ?? 0), self::text($x->detail ?? '', 80) ?: (($x->type ?? '') === 'Gelir' ? 'Gelir' : 'Gider')],
                };
                if ($amount === 0) continue;
                $out[] = ['day' => $day, 'at' => $at, 'method' => $method, 'amount' => $amount, 'source' => $coll, 'label' => $label, 'ref' => mb_substr((string)($x->id ?? ''), 0, 80)];
            }
            $r->closeCursor();
        }
        return $out;
    }

    /**
     * Kaydın fiilen yapıldığı şube işareti ('' = veri şubesinin kendisi). Ortak kayıt kullanan şubelerde istemci atBranch yazar;
     * yazılmayan yollarda (personel/şube yöneticisi oturumu, bayi yöneticisinin seçili şubesi) sunucunun yazdığı "site" kullanılır.
     * @param array<string,string> $group şube → veri şubesi
     */
    public static function physical(object $row, string $data, array $group): string
    {
        $mark = (string)($row->atBranch ?? '');
        if ($mark !== '') return $mark;
        $site = (string)($row->site ?? '');
        return $site !== '' && $site !== $data && ($group[$site] ?? null) === $data ? $site : '';
    }

    /** @return list<array<string,mixed>> kasa hareketleri (aktarım/düzeltme/ters kayıt) */
    private function moves(string $partner, string $branch, string $from, string $to): array
    {
        $q = $this->db->prepare('SELECT m.id, m.box_id, m.kind, m.amount, m.peer_box, m.grp, m.reverses, m.day, m.note, m.by_name, m.at,
            (SELECT r.id FROM cash_move r WHERE r.reverses=m.id LIMIT 1) reversed_by FROM cash_move m WHERE m.partner_id=? AND m.branch_id=? AND m.day BETWEEN ? AND ? ORDER BY m.at, m.id');
        $q->execute([$partner, $branch, $from, $to]);
        return array_map(static fn($r) => ['id' => $r['id'], 'box' => $r['box_id'], 'kind' => $r['kind'], 'amount' => (int)$r['amount'], 'peer' => $r['peer_box'], 'grp' => $r['grp'],
            'reverses' => $r['reverses'], 'reversed' => $r['reversed_by'] !== null, 'day' => $r['day'], 'note' => $r['note'], 'by' => $r['by_name'], 'at' => (int)$r['at']], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Bir akışın, kasanın çapasından sonra olup olmadığı (sayım anından sonra girilen aynı gün kayıtları da sayılır). */
    private static function after(array $flow, ?array $anchor, string $start): bool
    {
        if ($anchor === null) return $flow['day'] >= $start;
        return $flow['day'] > $anchor['day'] || ($flow['day'] === $anchor['day'] && $flow['at'] > $anchor['at']);
    }

    /**
     * Şubedeki kasaların $upto günü sonundaki (dahil) bakiyesi; $exclusiveDay verilirse o günün sayımı çapa alınmaz
     * (gün sonu sayımında "beklenen" tutar için).
     * @return array{balances:array<string,int>,unmapped:array<string,int>}
     */
    private function balances(string $partner, array $site, array $boxes, string $upto, bool $includeCountOfDay = true): array
    {
        $anchors = []; $from = $upto;
        foreach ($boxes as $b) {
            $a = $this->anchor($b['id'], $upto, $includeCountOfDay);
            $anchors[$b['id']] = $a;
            $from = min($from, $a['day'] ?? $b['start']);
        }
        if ($boxes === []) $from = $upto;
        $flows = $boxes === [] ? [] : $this->recordFlows($partner, $site, $from, $upto);
        $moves = $boxes === [] ? [] : $this->moves($partner, $site['id'], $from, $upto);
        $byMethod = [];
        foreach ($boxes as $b) foreach ($b['methods'] as $m) $byMethod[$m] = $b['id'];
        $bal = []; $unmapped = [];
        foreach ($boxes as $b) $bal[$b['id']] = $anchors[$b['id']] ? $anchors[$b['id']]['counted'] : $b['opening'];
        foreach ($flows as $f) {
            $box = $byMethod[$f['method']] ?? null;
            if ($box === null || !isset($bal[$box])) { if ($f['day'] === $upto) $unmapped[$f['method']] = ($unmapped[$f['method']] ?? 0) + $f['amount']; continue; }
            $b = self::find($boxes, $box);
            if (self::after($f, $anchors[$box], $b['start'])) $bal[$box] += $f['amount'];
        }
        foreach ($moves as $m) {
            if (!isset($bal[$m['box']])) continue;
            $b = self::find($boxes, $m['box']);
            if (self::after(['day' => $m['day'], 'at' => $m['at']], $anchors[$m['box']], $b['start'])) $bal[$m['box']] += $m['amount'];
        }
        return ['balances' => $bal, 'unmapped' => $unmapped];
    }

    private static function find(array $boxes, string $id): ?array
    {
        foreach ($boxes as $b) if ($b['id'] === $id) return $b;
        return null;
    }

    // ------------------------------------------------------------------ okuma
    public function overview(array $actor, array $q, int $now): array
    {
        self::access($actor, false);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $branch = $this->branch($actor, (string)($q['branch'] ?? ''), true);
        $today = self::today($now);
        $sites = $this->branches($partner);
        $base = ['today' => $today, 'manager' => self::manager($actor), 'role' => (string)$actor['role'], 'kinds' => self::KINDS, 'methods' => self::METHODS, 'denoms' => self::DENOMS,
            'branches' => array_values(array_map(static fn($s) => ['id' => $s['id'], 'name' => $s['name']], $sites)),
            'canWrite' => ClinicAccess::feature($actor, 'cashBoxes', true) && ClinicAccess::allowed($actor, 'expenses', true)];
        if ($branch === '') {
            // Bayi yöneticisi: tüm şubelerin kasa toplamları ve bugünkü sayım durumu.
            $rows = []; $total = 0;
            foreach ($sites as $site) {
                $boxes = $this->boxes($partner, $site['id'], true);
                $bal = $this->balances($partner, $site, $boxes, $today)['balances'];
                $counted = $this->countsOn($site['id'], $partner, $today);
                $cash = 0; foreach ($boxes as $b) if ($b['kind'] === 'cash') $cash += $bal[$b['id']] ?? 0;
                $rows[] = ['branch' => $site['id'], 'name' => $site['name'], 'boxes' => count($boxes), 'total' => array_sum($bal), 'cash' => $cash,
                    'counted' => count(array_filter($boxes, static fn($b) => isset($counted[$b['id']]))), 'diff' => array_sum(array_map(static fn($c) => $c['diff'], $counted))];
                $total += array_sum($bal);
            }
            return $base + ['branch' => '', 'summary' => $rows, 'total' => $total];
        }
        $site = $sites[$branch];
        $day = isset($q['day']) && $q['day'] !== '' ? self::day($q['day']) : $today;
        if ($day > $today) $day = $today;
        $all = $this->boxes($partner, $branch, false);
        $boxes = array_values(array_filter($all, static fn($b) => $b['active']));
        $endBal = $this->balances($partner, $site, $boxes, $day);
        $prevDay = self::shift($day, -1);
        $startBal = $this->balances($partner, $site, $boxes, $prevDay)['balances'];
        $flows = $boxes === [] ? [] : $this->recordFlows($partner, $site, $day, $day);
        $moves = $this->moves($partner, $branch, $day, $day);
        $counts = $this->countsOn($branch, $partner, $day);
        $byMethod = []; foreach ($boxes as $b) foreach ($b['methods'] as $m) $byMethod[$m] = $b['id'];
        $methods = []; foreach (self::METHODS as $m) $methods[$m] = ['in' => 0, 'out' => 0, 'box' => $byMethod[$m] ?? ''];
        $ledger = [];
        foreach ($flows as $f) {
            if (!isset($methods[$f['method']])) $methods[$f['method']] = ['in' => 0, 'out' => 0, 'box' => ''];
            $methods[$f['method']][$f['amount'] > 0 ? 'in' : 'out'] += abs($f['amount']);
            $ledger[] = ['box' => $byMethod[$f['method']] ?? '', 'kind' => 'record', 'source' => $f['source'], 'label' => $f['label'], 'method' => $f['method'], 'amount' => $f['amount'], 'at' => $f['at'], 'ref' => $f['ref']];
        }
        foreach ($moves as $m) $ledger[] = ['box' => $m['box'], 'kind' => $m['kind'], 'id' => $m['id'], 'label' => $m['note'], 'amount' => $m['amount'], 'at' => $m['at'], 'peer' => $m['peer'],
            'by' => $m['by'], 'reversed' => $m['reversed'], 'reverses' => $m['reverses'], 'grp' => $m['grp']];
        usort($ledger, static fn($a, $b) => $b['at'] <=> $a['at']);
        $perBox = [];
        foreach ($boxes as $b) {
            $in = 0; $out = 0; $mv = 0;
            foreach ($ledger as $l) if ($l['box'] === $b['id']) { if ($l['kind'] === 'record') { if ($l['amount'] > 0) $in += $l['amount']; else $out -= $l['amount']; } else $mv += $l['amount']; }
            $c = $counts[$b['id']] ?? null;
            $perBox[] = $b + ['start' => $b['start'], 'balance' => $endBal['balances'][$b['id']] ?? 0, 'dayStart' => $b['start'] > $day ? null : ($b['start'] === $day ? $b['opening'] : ($startBal[$b['id']] ?? 0)),
                'in' => $in, 'out' => $out, 'moves' => $mv, 'count' => $c];
        }
        $recent = $this->db->prepare('SELECT c.box_id, c.day, c.expected, c.counted, c.diff, c.status, c.note, c.by_name, c.at FROM cash_count c WHERE c.partner_id=? AND c.branch_id=? ORDER BY c.day DESC, c.at DESC LIMIT 30');
        $recent->execute([$partner, $branch]);
        $history = array_map(static fn($r) => ['box' => $r['box_id'], 'day' => $r['day'], 'expected' => (int)$r['expected'], 'counted' => (int)$r['counted'], 'diff' => (int)$r['diff'],
            'status' => $r['status'], 'note' => $r['note'], 'by' => $r['by_name'], 'at' => (int)$r['at']], $recent->fetchAll(PDO::FETCH_ASSOC));
        $cashTotal = 0; foreach ($perBox as $b) if ($b['kind'] === 'cash') $cashTotal += $b['balance'];
        return $base + ['branch' => $branch, 'branchName' => $site['name'], 'day' => $day, 'boxes' => $perBox, 'inactive' => array_values(array_filter($all, static fn($b) => !$b['active'])),
            'methodTotals' => $methods, 'unmapped' => $endBal['unmapped'], 'ledger' => array_slice($ledger, 0, 400), 'ledgerTotal' => count($ledger), 'history' => $history,
            'stats' => ['total' => array_sum($endBal['balances']), 'cash' => $cashTotal, 'in' => array_sum(array_column($perBox, 'in')), 'out' => array_sum(array_column($perBox, 'out')),
                'counted' => count($counts), 'boxes' => count($boxes), 'diff' => array_sum(array_map(static fn($c) => $c['status'] === 'closed' ? $c['diff'] : 0, $counts))]];
    }

    /** @return array<string,array<string,mixed>> kasa → o günün sayımı */
    private function countsOn(string $branch, string $partner, string $day): array
    {
        $q = $this->db->prepare('SELECT id, box_id, expected, counted, diff, denoms, note, status, by_name, at FROM cash_count WHERE partner_id=? AND branch_id=? AND day=?');
        $q->execute([$partner, $branch, $day]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['box_id']] = ['id' => $r['id'], 'expected' => (int)$r['expected'], 'counted' => (int)$r['counted'], 'diff' => (int)$r['diff'],
            'denoms' => json_decode((string)$r['denoms'], true) ?: (object)[], 'note' => $r['note'], 'status' => $r['status'], 'by' => $r['by_name'], 'at' => (int)$r['at']];
        return $out;
    }

    // ------------------------------------------------------------------ yazma
    public function act(array $actor, string $action, object $body, int $now): array
    {
        self::access($actor, true);
        self::ensure($this->db);
        $res = match ($action) {
            'box' => $this->saveBox($actor, $body, $now),
            'box-toggle' => $this->toggleBox($actor, $body, $now),
            'defaults' => $this->defaults($actor, $body, $now),
            'transfer' => $this->transfer($actor, $body, $now),
            'adjust' => $this->adjust($actor, $body, $now),
            'reverse' => $this->reverse($actor, $body, $now),
            'count' => $this->count($actor, $body, $now),
            'reopen' => $this->reopen($actor, $body, $now),
            default => throw new RuntimeException('İstenen işlem bulunamadı.', 404),
        };
        return $res + ['ok' => true];
    }

    private function boxOf(array $actor, mixed $id, bool $forUpdate = false): array
    {
        $id = is_string($id) ? $id : '';
        if (!preg_match(self::HEX, $id)) throw new RuntimeException('Kasa bulunamadı.', 404);
        $q = $this->db->prepare('SELECT id, branch_id, name, kind, methods, opening, start_day, active FROM cash_box WHERE id=? AND partner_id=?'.($forUpdate ? ' FOR UPDATE' : ''));
        $q->execute([$id, (string)$actor['partner_id']]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('Kasa bulunamadı.', 404);
        $this->branch($actor, (string)$r['branch_id'], false);
        return ['id' => $r['id'], 'branch' => $r['branch_id'], 'name' => $r['name'], 'kind' => $r['kind'], 'methods' => array_values(array_filter(explode(',', (string)$r['methods']))),
            'opening' => (int)$r['opening'], 'start' => $r['start_day'], 'active' => (bool)$r['active']];
    }

    private function saveBox(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $id = is_string($b->id ?? null) ? $b->id : '';
        $name = self::text($b->name ?? '', 60);
        if (mb_strlen($name) < 2) throw new RuntimeException('Kasa adı en az 2 karakter olmalı.', 422);
        $kind = in_array($b->kind ?? '', self::KINDS, true) ? (string)$b->kind : throw new RuntimeException('Kasa türünü seçin.', 422);
        $methods = [];
        foreach (is_array($b->methods ?? null) ? $b->methods : [] as $m) if (in_array($m, self::METHODS, true)) $methods[$m] = true;
        $methods = array_keys($methods);
        $note = self::text($b->note ?? '', 240);
        $sort = max(-999, min(999, (int)($b->sort ?? 0)));
        return $this->locked($partner, function () use ($actor, $partner, $id, $name, $kind, $methods, $note, $sort, $b, $now) {
            return $this->tx(function () use ($actor, $partner, $id, $name, $kind, $methods, $note, $sort, $b, $now) {
                if ($id !== '') {
                    $box = $this->boxOf($actor, $id, true);
                    $branch = $box['branch'];
                } else {
                    $branch = $this->branch($actor, (string)($b->branch ?? ''), false);
                    $n = $this->db->prepare('SELECT COUNT(*) FROM cash_box WHERE partner_id=? AND branch_id=?');
                    $n->execute([$partner, $branch]);
                    if ((int)$n->fetchColumn() >= self::MAX_BOXES) throw new RuntimeException('Bir şubede en çok '.self::MAX_BOXES.' kasa tanımlanabilir.', 422);
                }
                // Aynı ödeme yöntemi şube içinde yalnız bir etkin kasaya bağlanabilir (aynı tahsilat iki kasada sayılmaz).
                $q = $this->db->prepare('SELECT id, name, methods FROM cash_box WHERE partner_id=? AND branch_id=? AND active=1 AND id<>? FOR UPDATE');
                $q->execute([$partner, $branch, $id]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) {
                    $clash = array_intersect($methods, explode(',', (string)$o['methods']));
                    if ($clash) throw new RuntimeException('"'.implode(', ', $clash).'" yöntemi zaten "'.$o['name'].'" kasasına bağlı. Bir yöntem yalnız bir kasaya bağlanabilir.', 409);
                }
                $d = $this->db->prepare('SELECT COUNT(*) FROM cash_box WHERE partner_id=? AND branch_id=? AND id<>? AND name=?');
                $d->execute([$partner, $branch, $id, $name]);
                if ((int)$d->fetchColumn() > 0) throw new RuntimeException('Bu şubede aynı adlı bir kasa var.', 409);
                if ($id !== '') {
                    $hasCount = $this->db->prepare('SELECT COUNT(*) FROM cash_count WHERE box_id=?');
                    $hasCount->execute([$id]);
                    $hasMoves = $this->db->prepare('SELECT COUNT(*) FROM cash_move WHERE box_id=?');
                    $hasMoves->execute([$id]);
                    $used = (int)$hasCount->fetchColumn() > 0 || (int)$hasMoves->fetchColumn() > 0;
                    // Kullanılmış kasanın türü değişmez (nakit sayımı ve eksi bakiye kuralı türüne bağlıdır).
                    if ($used && $kind !== $box['kind']) throw new RuntimeException('Hareket veya sayım görmüş kasanın türü değiştirilemez.', 409);
                    $this->db->prepare('UPDATE cash_box SET name=?, kind=?, methods=?, note=?, sort=?, updated_at=? WHERE id=? AND partner_id=?')
                        ->execute([$name, $kind, implode(',', $methods), $note, $sort, $now, $id, $partner]);
                    return ['id' => $id];
                }
                $opening = self::money($b->opening ?? 0, true);
                $today = self::today($now);
                $start = isset($b->start) && $b->start !== '' ? self::day($b->start) : $today;
                if ($start > $today || $start < self::shift($today, -366)) throw new RuntimeException('Açılış günü bugünden ileri veya bir yıldan eski olamaz.', 422);
                $newId = bin2hex(random_bytes(16));
                $this->db->prepare('INSERT INTO cash_box (id, partner_id, branch_id, name, kind, methods, opening, start_day, active, sort, note, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,1,?,?,?,?,?)')
                    ->execute([$newId, $partner, $branch, $name, $kind, implode(',', $methods), $opening, $start, $sort, $note, self::who($actor), $now, $now]);
                return ['id' => $newId];
            });
        });
    }

    /** İlk kurulum: Nakit çekmecesi (Nakit), POS (Kart), Banka (Havale). Şubede kasa varsa hiçbir şey yapmaz. */
    private function defaults(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $branch = $this->branch($actor, (string)($b->branch ?? ''), false);
        return $this->locked($partner, fn() => $this->tx(function () use ($actor, $partner, $branch, $now) {
            $n = $this->db->prepare('SELECT COUNT(*) FROM cash_box WHERE partner_id=? AND branch_id=? FOR UPDATE');
            $n->execute([$partner, $branch]);
            if ((int)$n->fetchColumn() > 0) return ['created' => 0];
            $today = self::today($now);
            $ins = $this->db->prepare('INSERT INTO cash_box (id, partner_id, branch_id, name, kind, methods, opening, start_day, active, sort, note, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,0,?,1,?,\'\',?,?,?)');
            foreach ([['Nakit çekmecesi', 'cash', 'Nakit', 1], ['POS', 'pos', 'Kart', 2], ['Banka hesabı', 'bank', 'Havale', 3]] as [$name, $kind, $m, $sort])
                $ins->execute([bin2hex(random_bytes(16)), $partner, $branch, $name, $kind, $m, $today, $sort, self::who($actor), $now, $now]);
            return ['created' => 3];
        }));
    }

    private function toggleBox(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $on = (bool)($b->active ?? false);
        return $this->locked($partner, fn() => $this->tx(function () use ($actor, $partner, $b, $on, $now) {
            $box = $this->boxOf($actor, $b->id ?? '', true);
            if ($on) {
                $q = $this->db->prepare('SELECT name, methods FROM cash_box WHERE partner_id=? AND branch_id=? AND active=1 AND id<>?');
                $q->execute([$partner, $box['branch'], $box['id']]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) if ($clash = array_intersect($box['methods'], explode(',', (string)$o['methods'])))
                    throw new RuntimeException('"'.implode(', ', $clash).'" yöntemi zaten "'.$o['name'].'" kasasına bağlı.', 409);
            } else {
                // Bakiyesi olan kasa kapatılamaz: önce başka kasaya aktarılmalı (para kaybolmaz).
                $site = $this->branches($partner)[$box['branch']] ?? null;
                if ($site) {
                    $bal = $this->balances($partner, $site, [$box], self::today($now))['balances'][$box['id']] ?? 0;
                    if ($bal !== 0) throw new RuntimeException('Bakiyesi olan kasa kapatılamaz. Önce bakiyeyi başka bir kasaya aktarın.', 409);
                }
            }
            $this->db->prepare('UPDATE cash_box SET active=?, updated_at=? WHERE id=? AND partner_id=?')->execute([$on ? 1 : 0, $now, $box['id'], $partner]);
            return ['id' => $box['id'], 'active' => $on];
        }));
    }

    private static function req(object $b): string
    {
        $r = is_string($b->req ?? null) ? $b->req : '';
        if (!preg_match(self::HEX, $r)) throw new RuntimeException('İstek kimliği eksik. Sayfayı yenileyip tekrar deneyin.', 422);
        return $r;
    }

    private function replay(string $partner, string $req): ?array
    {
        $q = $this->db->prepare('SELECT id, grp FROM cash_move WHERE partner_id=? AND req=?');
        $q->execute([$partner, $req]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => $r['id'], 'grp' => $r['grp'], 'replayed' => true] : null;
    }

    private function balanceOf(string $partner, array $box, int $now): int
    {
        $site = $this->branches($partner)[$box['branch']] ?? throw new RuntimeException('Şube bulunamadı.', 404);
        return $this->balances($partner, $site, [$box], self::today($now))['balances'][$box['id']] ?? 0;
    }

    private function insertMove(string $partner, array $box, string $kind, int $amount, string $peer, string $grp, ?string $req, ?string $reverses, string $day, string $note, string $by, int $now): string
    {
        $id = bin2hex(random_bytes(16));
        $this->db->prepare('INSERT INTO cash_move (id, partner_id, branch_id, box_id, kind, amount, peer_box, grp, req, reverses, day, note, by_name, at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $partner, $box['branch'], $box['id'], $kind, $amount, $peer, $grp, $req, $reverses, $day, $note, $by, $now]);
        return $id;
    }

    private function transfer(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $req = self::req($b);
        $amount = self::money($b->amount ?? '');
        $note = self::text($b->note ?? '', 240);
        if (($b->from ?? '') === ($b->to ?? '')) throw new RuntimeException('Aynı kasaya aktarım yapılamaz.', 422);
        return $this->locked($partner, function () use ($actor, $partner, $req, $amount, $note, $b, $now) {
            if ($done = $this->replay($partner, $req)) return $done;
            $from = $this->boxOf($actor, $b->from ?? ''); $to = $this->boxOf($actor, $b->to ?? '');
            if (!$from['active'] || !$to['active']) throw new RuntimeException('Kapalı kasaya veya kapalı kasadan aktarım yapılamaz.', 409);
            if ($from['branch'] !== $to['branch']) throw new RuntimeException('Aktarım yalnız aynı şubenin kasaları arasında yapılabilir.', 422);
            if ($from['kind'] === 'cash' && $this->balanceOf($partner, $from, $now) < $amount) throw new RuntimeException('Nakit kasasındaki bakiye bu aktarım için yetersiz.', 409);
            return $this->tx(function () use ($actor, $partner, $req, $amount, $note, $from, $to, $now) {
                $grp = bin2hex(random_bytes(16)); $day = self::today($now); $by = self::who($actor);
                $out = $this->insertMove($partner, $from, 'transfer_out', -$amount, $to['id'], $grp, $req, null, $day, $note, $by, $now);
                $this->insertMove($partner, $to, 'transfer_in', $amount, $from['id'], $grp, null, null, $day, $note, $by, $now);
                return ['id' => $out, 'grp' => $grp];
            });
        });
    }

    private function adjust(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $req = self::req($b);
        $amount = self::money($b->amount ?? '');
        $dir = ($b->direction ?? '') === 'out' ? -1 : (($b->direction ?? '') === 'in' ? 1 : throw new RuntimeException('Giriş veya çıkış seçin.', 422));
        $note = self::text($b->note ?? '', 240);
        if (mb_strlen($note) < 3) throw new RuntimeException('Düzeltme için açıklama yazın.', 422);
        return $this->locked($partner, function () use ($actor, $partner, $req, $amount, $dir, $note, $b, $now) {
            if ($done = $this->replay($partner, $req)) return $done;
            $box = $this->boxOf($actor, $b->box ?? '');
            if (!$box['active']) throw new RuntimeException('Kapalı kasada işlem yapılamaz.', 409);
            if ($dir < 0 && $box['kind'] === 'cash' && $this->balanceOf($partner, $box, $now) < $amount) throw new RuntimeException('Nakit kasasındaki bakiye bu çıkış için yetersiz.', 409);
            return $this->tx(fn() => ['id' => $this->insertMove($partner, $box, $dir > 0 ? 'in' : 'out', $dir * $amount, '', bin2hex(random_bytes(16)), $req, null, self::today($now), $note, self::who($actor), $now)]);
        });
    }

    /** Aktarım veya düzeltmeyi ters kayıtla geri alır (aktarımın iki ayağı birlikte). Bir hareket yalnız bir kez geri alınır. */
    private function reverse(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $req = self::req($b);
        $id = is_string($b->id ?? null) && preg_match(self::HEX, $b->id) ? $b->id : throw new RuntimeException('Hareket bulunamadı.', 404);
        $reason = self::text($b->note ?? '', 240);
        if (mb_strlen($reason) < 3) throw new RuntimeException('Geri alma nedenini yazın.', 422);
        return $this->locked($partner, function () use ($actor, $partner, $req, $id, $reason, $now) {
            if ($done = $this->replay($partner, $req)) return $done;
            $q = $this->db->prepare('SELECT grp FROM cash_move WHERE id=? AND partner_id=? AND reverses IS NULL');
            $q->execute([$id, $partner]);
            $grp = $q->fetchColumn();
            if ($grp === false) throw new RuntimeException('Hareket bulunamadı.', 404);
            $legs = $this->db->prepare('SELECT id, box_id, kind, amount, peer_box FROM cash_move WHERE grp=? AND partner_id=? AND reverses IS NULL');
            $legs->execute([$grp, $partner]);
            $rows = $legs->fetchAll(PDO::FETCH_ASSOC);
            $boxes = [];
            foreach ($rows as $r) $boxes[$r['box_id']] = $this->boxOf($actor, $r['box_id']);
            foreach ($rows as $r) {
                $box = $boxes[$r['box_id']];
                // Geri almak kasadan para çıkaracaksa (ör. aktarımın alıcı kasası) nakit kasası eksiye düşmemeli.
                if ((int)$r['amount'] > 0 && $box['kind'] === 'cash' && $this->balanceOf($partner, $box, $now) < (int)$r['amount']) throw new RuntimeException('"'.$box['name'].'" kasasında geri alma için yeterli nakit yok.', 409);
            }
            try {
                return $this->tx(function () use ($actor, $partner, $req, $rows, $boxes, $reason, $now) {
                    $grp = bin2hex(random_bytes(16)); $first = null; $day = self::today($now); $by = self::who($actor);
                    foreach ($rows as $i => $r) {
                        $rid = $this->insertMove($partner, $boxes[$r['box_id']], 'reverse', -(int)$r['amount'], (string)$r['peer_box'], $grp, $i === 0 ? $req : null, $r['id'], $day, $reason, $by, $now);
                        $first ??= $rid;
                    }
                    return ['id' => $first, 'grp' => $grp];
                });
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) throw new RuntimeException('Bu hareket zaten geri alınmış.', 409);
                throw $e;
            }
        });
    }

    /** Gün sonu sayımı: nakit kasasında banknot/madeni para dökümü, diğerlerinde gerçek toplam. Fark varsa açıklama zorunlu. */
    private function count(array $actor, object $b, int $now): array
    {
        $partner = (string)$actor['partner_id'];
        $today = self::today($now);
        $day = isset($b->day) && $b->day !== '' ? self::day($b->day) : $today;
        if ($day > $today || $day < self::shift($today, -self::COUNT_BACK_DAYS)) throw new RuntimeException('Gün sonu sayımı yalnız bugün ve son '.self::COUNT_BACK_DAYS.' gün için yapılabilir.', 422);
        $note = self::text($b->note ?? '', 240);
        return $this->locked($partner, function () use ($actor, $partner, $day, $note, $b, $now) {
            $box = $this->boxOf($actor, $b->box ?? '');
            if (!$box['active']) throw new RuntimeException('Kapalı kasa sayılamaz.', 409);
            if ($day < $box['start']) throw new RuntimeException('Kasa bu günden sonra açılmış.', 422);
            $denoms = [];
            if ($box['kind'] === 'cash' && isset($b->denoms) && (is_object($b->denoms) || is_array($b->denoms))) {
                $counted = 0;
                foreach ((array)$b->denoms as $k => $n) {
                    if (!in_array((int)$k, self::DENOMS, true) || (string)(int)$k !== (string)$k) continue;
                    $n = is_numeric($n) ? (int)$n : -1;
                    if ($n < 0 || $n > 100000) throw new RuntimeException('Adet geçersiz.', 422);
                    if ($n > 0) { $denoms[(string)(int)$k] = $n; $counted += (int)$k * $n; }
                }
                if (isset($b->extra) && $b->extra !== '' && $b->extra !== null) $counted += self::money($b->extra, true);
            } else $counted = self::money($b->counted ?? '', true);
            $later = $this->db->prepare("SELECT COUNT(*) FROM cash_count WHERE box_id=? AND day>? AND status='closed'");
            $later->execute([$box['id'], $day]);
            if ((int)$later->fetchColumn() > 0) throw new RuntimeException('Bu kasanın daha sonraki bir günü kapatılmış; geçmiş gün sayılamaz.', 409);
            $site = $this->branches($partner)[$box['branch']] ?? throw new RuntimeException('Şube bulunamadı.', 404);
            $expected = $this->balances($partner, $site, [$box], $day, false)['balances'][$box['id']] ?? 0;
            $diff = $counted - $expected;
            if ($diff !== 0 && mb_strlen($note) < 3) throw new RuntimeException('Sayılan tutar beklenenden farklı. Farkın nedenini açıklamaya yazın.', 422);
            return $this->tx(function () use ($actor, $partner, $box, $day, $expected, $counted, $diff, $denoms, $note, $now) {
                $cur = $this->db->prepare('SELECT id, status, expected, counted, diff, note, by_name, at, history FROM cash_count WHERE box_id=? AND day=? FOR UPDATE');
                $cur->execute([$box['id'], $day]);
                $row = $cur->fetch(PDO::FETCH_ASSOC);
                $by = self::who($actor);
                $dj = json_encode((object)$denoms, JSON_UNESCAPED_UNICODE);
                if ($row) {
                    if ($row['status'] === 'closed') throw new RuntimeException('Bu kasanın bu günkü sayımı zaten yapıldı. Yönetici yeniden açarsa tekrar sayılabilir.', 409);
                    $this->db->prepare("UPDATE cash_count SET expected=?, counted=?, diff=?, denoms=?, note=?, status='closed', by_name=?, at=? WHERE id=?")
                        ->execute([$expected, $counted, $diff, $dj, $note, $by, $now, $row['id']]);
                    return ['id' => $row['id'], 'expected' => $expected, 'counted' => $counted, 'diff' => $diff];
                }
                $id = bin2hex(random_bytes(16));
                try {
                    $this->db->prepare('INSERT INTO cash_count (id, partner_id, branch_id, box_id, day, expected, counted, diff, denoms, note, status, by_name, at) VALUES (?,?,?,?,?,?,?,?,?,?,\'closed\',?,?)')
                        ->execute([$id, $partner, $box['branch'], $box['id'], $day, $expected, $counted, $diff, $dj, $note, $by, $now]);
                } catch (\PDOException $e) {
                    if ((int)($e->errorInfo[1] ?? 0) === 1062) throw new RuntimeException('Bu kasanın bu günkü sayımı zaten yapıldı.', 409);
                    throw $e;
                }
                return ['id' => $id, 'expected' => $expected, 'counted' => $counted, 'diff' => $diff];
            });
        });
    }

    /** Yönetici bir gün sonu sayımını yeniden açar; eski değerler geçmişte saklanır. Sonraki günler kapalıysa açılamaz. */
    private function reopen(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $reason = self::text($b->note ?? '', 240);
        if (mb_strlen($reason) < 3) throw new RuntimeException('Yeniden açma nedenini yazın.', 422);
        $day = self::day($b->day ?? '');
        return $this->locked($partner, fn() => $this->tx(function () use ($actor, $partner, $reason, $day, $b, $now) {
            $box = $this->boxOf($actor, $b->box ?? '');
            $cur = $this->db->prepare('SELECT id, status, expected, counted, diff, note, by_name, at, history FROM cash_count WHERE box_id=? AND day=? FOR UPDATE');
            $cur->execute([$box['id'], $day]);
            $row = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['status'] !== 'closed') throw new RuntimeException('Açılacak sayım bulunamadı.', 404);
            $later = $this->db->prepare("SELECT COUNT(*) FROM cash_count WHERE box_id=? AND day>? AND status='closed'");
            $later->execute([$box['id'], $day]);
            if ((int)$later->fetchColumn() > 0) throw new RuntimeException('Sonraki günler kapatılmış. Önce en son sayımı yeniden açın.', 409);
            $hist = json_decode((string)($row['history'] ?? ''), true) ?: [];
            $hist[] = ['expected' => (int)$row['expected'], 'counted' => (int)$row['counted'], 'diff' => (int)$row['diff'], 'note' => $row['note'], 'by' => $row['by_name'], 'at' => (int)$row['at'],
                'reopenedBy' => self::who($actor), 'reopenedAt' => $now, 'reason' => $reason];
            $hist = array_slice($hist, -10);
            $this->db->prepare("UPDATE cash_count SET status='reopened', history=? WHERE id=?")->execute([json_encode($hist, JSON_UNESCAPED_UNICODE), $row['id']]);
            return ['id' => $row['id']];
        }));
    }
}
