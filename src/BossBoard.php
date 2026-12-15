<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

/**
 * Patron ekranı: klinik ve şube yöneticisinin tek bakışta günlük özeti.
 *
 * Yeni bir hesaplama motoru değildir; var olan kaynakları birleştirir:
 *  - Finans: BusinessReport::build (sürüm anahtarlı önbellekli, sunucu genelinde sınırlı eşzamanlı hesap)
 *  - Kasalar: CashBoxes::overview, İK: clinic_staff_plan + hr_clock, Sıramatik: queue_ticket, Aşı paketleri: VaccinePacks::stats
 * Sonuç bayi + şube + görünür bölümler anahtarıyla 90 saniye saklanır; aynı anda gelen istekler tek kez hesaplar
 * (GET_LOCK). Bayi silinince tablolar PartnerLifecycle::purge ile (partner_id sütunu) temizlenir. Ay hedefi yalnız yöneticinin yazabildiği tek yazma işlemidir.
 */
final class BossBoard
{
    private const TZ = 'Europe/Istanbul';
    private const ID = '/\A[A-Za-z0-9_.:-]{1,80}\z/';
    private const TTL = 90;
    private const LATE_MIN = 10;
    public const MAX_TARGET = 100_000_000_000; // 1 milyar ₺ (kuruş)

    public function __construct(private readonly PDO $db) {}

    public static function ensure(PDO $db): void
    {
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $db->exec("CREATE TABLE IF NOT EXISTS boss_cache (partner_id VARCHAR(80) NOT NULL, scope_key CHAR(40) CHARACTER SET ascii NOT NULL, at INT UNSIGNED NOT NULL,
            body MEDIUMTEXT NOT NULL, PRIMARY KEY (partner_id, scope_key), KEY boss_cache_at (at)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS boss_target (partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL DEFAULT '', month CHAR(7) CHARACTER SET ascii NOT NULL,
            amount BIGINT UNSIGNED NOT NULL, set_by VARCHAR(160) NOT NULL DEFAULT '', at INT UNSIGNED NOT NULL, PRIMARY KEY (partner_id, branch_id, month)) $t");
    }

    private static function tz(): DateTimeZone { return new DateTimeZone(self::TZ); }

    public static function today(int $now): string
    {
        return (new DateTimeImmutable('@'.$now))->setTimezone(self::tz())->format('Y-m-d');
    }

    private static function addDays(string $day, int $n): string
    {
        return (new DateTimeImmutable($day.' 12:00:00', new DateTimeZone('UTC')))->modify(($n >= 0 ? '+' : '').$n.' day')->format('Y-m-d');
    }

    private static function localTs(string $dt): int
    {
        return (new DateTimeImmutable($dt, self::tz()))->getTimestamp();
    }

    public static function access(array $actor): void
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch'], true) || ($actor['partner_id'] ?? '') === '')
            throw new RuntimeException('Patron ekranı yalnız klinik ve şube yöneticisine açıktır.', 403);
        if (!ClinicAccess::feature($actor, 'bossBoard')) throw new RuntimeException('Patron ekranı paketinizde veya yetkilerinizde kapalı.', 403);
    }

    /** @return array<string,array{id:string,name:string}> etkin şubeler */
    private function branches(string $partner): array
    {
        $out = [];
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) {
            if (!is_object($b) || ($b->status ?? '') === 'Pasif' || !preg_match(self::ID, (string)($b->id ?? ''))) continue;
            $out[(string)$b->id] = ['id' => (string)$b->id, 'name' => mb_substr((string)($b->name ?? '') ?: (string)$b->id, 0, 80)];
        }
        return $out;
    }

    /** Bayi: '' (tüm şubeler) veya etkin bir şube; şube yöneticisi: her zaman kendi şubesi. */
    private function scope(array $actor, mixed $want, array $sites): string
    {
        if (($actor['role'] ?? '') !== 'dealer') {
            $own = (string)($actor['branch_id'] ?? '');
            if (!isset($sites[$own])) throw new RuntimeException('Şube erişimi doğrulanamadı.', 403);
            return $own;
        }
        $b = is_string($want) ? trim($want) : '';
        if ($b === '') return '';
        if (!isset($sites[$b])) throw new RuntimeException('Şube bulunamadı.', 404);
        return $b;
    }

    /** Görünür bölümler: her biri kendi özellik ve modül iznine bağlıdır. */
    private static function sections(array $actor): array
    {
        return [
            'finance' => BusinessReport::allowed($actor),
            'cash' => ClinicAccess::feature($actor, 'cashBoxes') && ClinicAccess::allowed($actor, 'expenses'),
            'hr' => ClinicAccess::feature($actor, 'staffHr'),
            'queue' => ClinicAccess::feature($actor, 'queue'),
            'packs' => ClinicAccess::feature($actor, 'vaccinePacks'),
        ];
    }

    // ------------------------------------------------------------------ okuma
    public function overview(array $actor, array $q, int $now): array
    {
        self::access($actor);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $sites = $this->branches($partner);
        $branch = $this->scope($actor, $q['branch'] ?? '', $sites);
        $sections = self::sections($actor);
        $today = self::today($now);
        $key = sha1(json_encode(['v2-fiziksel-sube', $branch, $sections, $actor['role'], $today]));
        $fresh = ($q['fresh'] ?? '') === '1';

        if (random_int(1, 300) === 1) $this->db->prepare('DELETE FROM boss_cache WHERE at<?')->execute([$now - 86400]);
        $hit = $this->cacheGet($partner, $key, $now, $fresh ? 15 : self::TTL);
        if ($hit !== null) return $this->decorate($hit, $actor, $branch, $sites, $now, true);

        $lock = 'vzboss-'.substr(sha1($partner.'|'.$key), 0, 40);
        $g = $this->db->prepare('SELECT GET_LOCK(?, 20)');
        $g->execute([$lock]);
        if ((int)$g->fetchColumn() !== 1) throw new RuntimeException('Özet şu anda hazırlanıyor. Birkaç saniye sonra tekrar deneyin.', 409);
        try {
            $hit = $this->cacheGet($partner, $key, $now, $fresh ? 15 : self::TTL);
            if ($hit !== null) return $this->decorate($hit, $actor, $branch, $sites, $now, true);
            $body = $this->compute($actor, $partner, $branch, $sites, $sections, $today, $now);
            $this->db->prepare('INSERT INTO boss_cache(partner_id,scope_key,at,body) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE at=VALUES(at), body=VALUES(body)')
                ->execute([$partner, $key, $now, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
            return $this->decorate($body, $actor, $branch, $sites, $now, false);
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    private function cacheGet(string $partner, string $key, int $now, int $ttl): ?array
    {
        $s = $this->db->prepare('SELECT at, body FROM boss_cache WHERE partner_id=? AND scope_key=?');
        $s->execute([$partner, $key]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if (!$r || (int)$r['at'] < $now - $ttl) return null;
        $b = json_decode((string)$r['body'], true);
        return is_array($b) ? $b : null;
    }

    /** Önbellekten bağımsız, her istekte güncel olan alanlar (hedef, şube listesi, yetki). */
    private function decorate(array $body, array $actor, string $branch, array $sites, int $now, bool $cached): array
    {
        $partner = (string)$actor['partner_id'];
        $month = substr(self::today($now), 0, 7);
        $t = $this->db->prepare('SELECT amount, set_by, at FROM boss_target WHERE partner_id=? AND branch_id=? AND month=?');
        $t->execute([$partner, $branch, $month]);
        $tr = $t->fetch(PDO::FETCH_ASSOC);
        $body['target'] = $tr ? ['month' => $month, 'amount' => (int)$tr['amount'], 'by' => (string)$tr['set_by'], 'at' => (int)$tr['at']] : ['month' => $month, 'amount' => 0];
        if (($body['finance'] ?? null) && $body['target']['amount'] > 0) {
            $fc = (int)($body['finance']['mtd']['forecast'] ?? 0);
            $body['target']['progress'] = round(($body['finance']['mtd']['revenue'] ?? 0) * 100 / $body['target']['amount'], 1);
            $body['target']['forecastPct'] = round($fc * 100 / $body['target']['amount'], 1);
            $left = max(0, (int)($body['finance']['mtd']['monthDays'] ?? 30) - (int)($body['finance']['mtd']['days'] ?? 0) + 1);
            $body['target']['perDay'] = $left > 0 ? (int)ceil(max(0, $body['target']['amount'] - ($body['finance']['mtd']['revenue'] ?? 0)) / $left) : 0;
        }
        $body['role'] = (string)$actor['role'];
        $body['branch'] = $branch;
        $body['branchName'] = $branch !== '' ? ($sites[$branch]['name'] ?? '') : '';
        $body['branches'] = ($actor['role'] ?? '') === 'dealer' ? array_values($sites) : [];
        $body['canTarget'] = ClinicAccess::feature($actor, 'bossBoard', true) && ($body['finance'] ?? null) !== null;
        $body['cached'] = $cached;
        $body['now'] = $now;
        return $body;
    }

    private function compute(array $actor, string $partner, string $branch, array $sites, array $sections, string $today, int $now): array
    {
        $out = ['today' => $today, 'generatedAt' => $now, 'finance' => null, 'cash' => null, 'hr' => null, 'queue' => null, 'packs' => null];
        $safe = static function (callable $f) { try { return $f(); } catch (\PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) === 1146) return null; throw $e; } catch (RuntimeException $e) { if (in_array((int)$e->getCode(), [403, 404], true)) return null; throw $e; } };
        if ($sections['finance']) $out['finance'] = $safe(fn() => $this->finance($actor, $branch, $today));
        if ($sections['cash']) $out['cash'] = $safe(fn() => $this->cash($actor, $branch, $sites, $today, $now));
        if ($sections['hr']) $out['hr'] = $safe(fn() => $this->hr($partner, $branch, $sites, $today, $now));
        if ($sections['queue']) $out['queue'] = $safe(fn() => $this->queue($partner, $branch, $sites, $today, $now));
        if ($sections['packs']) $out['packs'] = $safe(function () use ($partner, $branch, $now, $today) {
            VaccinePacks::ensure($this->db);
            return (new VaccinePacks($this->db))->stats($partner, $branch, $now, $today);
        });
        $out['score'] = self::score($out);
        $out['alerts'] = self::alerts($out, $now);
        return $out;
    }

    // ------------------------------------------------------------------ finans
    private function finance(array $actor, string $branch, string $today): ?array
    {
        $monthStart = substr($today, 0, 7).'-01';
        $from = min($monthStart, self::addDays($today, -29));
        $rep = new BusinessReport($this->db);
        $win = $rep->build($actor, $from, $today, $branch);
        if (($win['kpi'] ?? null) === null) return null;
        $day = $rep->build($actor, $today, $today, $branch);
        $line = [];
        foreach ($win['timeline'] ?? [] as $r) $line[(string)$r['key']] = $r;
        $pick = static fn(string $d) => ['date' => $d, 'revenue' => (int)($line[$d]['revenue'] ?? 0), 'profit' => (int)($line[$d]['profit'] ?? 0),
            'count' => (int)($line[$d]['count'] ?? 0), 'collected' => (int)($line[$d]['collected'] ?? 0), 'expenses' => (int)($line[$d]['expenses'] ?? 0)];
        $sum = static function (string $a, string $b, string $k) use ($line): int { $s = 0; foreach ($line as $d => $r) if ($d >= $a && $d <= $b) $s += (int)($r[$k] ?? 0); return $s; };
        $dom = (int)substr($today, 8, 2);
        $monthDays = (int)(new DateTimeImmutable($monthStart))->format('t');
        $mtd = ['revenue' => $sum($monthStart, $today, 'revenue'), 'profit' => $sum($monthStart, $today, 'profit'), 'collected' => $sum($monthStart, $today, 'collected'),
            'expenses' => $sum($monthStart, $today, 'expenses'), 'count' => $sum($monthStart, $today, 'count'), 'days' => $dom, 'monthDays' => $monthDays];
        // Ay sonu tahmini: bugüne kadarki günlük ortalama (bugün yarım gün sayılmaz; ilk gün yalnız bugünle).
        $done = max(1, $dom - 1);
        $base = $dom > 1 ? $sum($monthStart, self::addDays($today, -1), 'revenue') : $mtd['revenue'];
        $mtd['forecast'] = (int)round($base / $done * $monthDays);
        $trend = [];
        for ($i = 13; $i >= 0; $i--) $trend[] = $pick(self::addDays($today, -$i));
        $k = $win['kpi']; $p = $win['previous'] ?? [];
        $dk = $day['kpi'] ?? [];
        $keep = static fn(array $x) => array_intersect_key($x, array_flip(['revenue', 'net', 'grossProfit', 'margin', 'netProfit', 'expenses', 'cashIn', 'cashOut', 'count', 'avgTicket', 'unpaidSales', 'customers', 'newCustomers', 'exams', 'writeOffs']));
        $top = static fn(array $rows, int $n, array $f) => array_map(static fn($r) => array_intersect_key($r, array_flip($f)), array_slice($rows, 0, $n));
        return [
            'window' => ['from' => $from, 'to' => $today, 'days' => (int)($win['period']['days'] ?? 30), 'prevFrom' => $win['period']['prevFrom'] ?? '', 'prevTo' => $win['period']['prevTo'] ?? ''],
            'today' => $pick($today) + ['appointments' => $dk['appointments'] ?? ['total' => 0, 'done' => 0, 'noshow' => 0, 'cancel' => 0],
                'exams' => (int)($dk['exams'] ?? 0), 'customers' => (int)($dk['customers'] ?? 0), 'newCustomers' => (int)($dk['newCustomers'] ?? 0), 'avgTicket' => (int)($dk['avgTicket'] ?? 0),
                'cashIn' => (int)($dk['cashIn'] ?? 0)],
            'yesterday' => $pick(self::addDays($today, -1)),
            'lastWeek' => $pick(self::addDays($today, -7)),
            'week' => ['revenue' => $sum(self::addDays($today, -6), $today, 'revenue'), 'prev' => $sum(self::addDays($today, -13), self::addDays($today, -7), 'revenue'),
                'collected' => $sum(self::addDays($today, -6), $today, 'collected'), 'prevCollected' => $sum(self::addDays($today, -13), self::addDays($today, -7), 'collected')],
            'mtd' => $mtd,
            'kpi' => $keep($k), 'previous' => $keep($p),
            'appointments' => $k['appointments'] ?? null,
            'trend' => $trend,
            'methodsToday' => $top($day['methods'] ?? [], 8, ['name', 'amount']),
            'debt' => ['total' => (int)($win['debt']['total'] ?? 0), 'aging' => array_map('intval', $win['debt']['aging'] ?? [0, 0, 0, 0, 0]), 'count' => (int)($win['debt']['count'] ?? 0),
                'top' => $top($win['debt']['top'] ?? [], 5, ['id', 'name', 'debt'])],
            'stock' => ['value' => (int)($win['stock']['value'] ?? 0), 'idleValue' => array_sum(array_map(static fn($r) => (int)($r['value'] ?? 0), $win['stock']['idle'] ?? [])), 'idleCount' => (int)($win['stock']['idleCount'] ?? 0)],
            'overdueVaccines' => (int)($win['patients']['overdue'] ?? 0),
            'branchLeague' => $branch === '' && ($actor['role'] ?? '') === 'dealer' ? $top($win['branchBreakdown'] ?? [], 12, ['id', 'name', 'revenue', 'netProfit', 'count', 'cashIn', 'appointments', 'apptDone', 'avgTicket']) : [],
            'staff' => $top($win['staff'] ?? [], 6, ['name', 'revenue', 'profit', 'count']),
            'services' => $top($win['services']['byRevenue'] ?? [], 6, ['name', 'revenue', 'count']),
            'products' => $top($win['products']['byProfit'] ?? [], 6, ['name', 'revenue', 'profit', 'qty']),
        ];
    }

    // ------------------------------------------------------------------ kasalar
    private function cash(array $actor, string $branch, array $sites, string $today, int $now): ?array
    {
        $cb = new CashBoxes($this->db);
        $ov = $cb->overview($actor, ['branch' => $branch], $now);
        if (isset($ov['summary'])) {
            $rows = array_map(static fn($r) => ['branch' => $r['branch'], 'name' => $r['name'], 'boxes' => (int)$r['boxes'], 'total' => (int)$r['total'], 'cash' => (int)$r['cash'],
                'counted' => (int)$r['counted'], 'diff' => (int)$r['diff']], $ov['summary']);
            return ['rows' => $rows, 'total' => (int)$ov['total'], 'day' => $today];
        }
        $st = $ov['stats'] ?? [];
        return ['rows' => [['branch' => $ov['branch'] ?? $branch, 'name' => $ov['branchName'] ?? ($sites[$branch]['name'] ?? ''), 'boxes' => (int)($st['boxes'] ?? 0), 'total' => (int)($st['total'] ?? 0),
            'cash' => (int)($st['cash'] ?? 0), 'counted' => (int)($st['counted'] ?? 0), 'diff' => (int)($st['diff'] ?? 0), 'in' => (int)($st['in'] ?? 0), 'out' => (int)($st['out'] ?? 0)]],
            'total' => (int)($st['total'] ?? 0), 'day' => $today];
    }

    // ------------------------------------------------------------------ ekip (bugün)
    private function hr(string $partner, string $branch, array $sites, string $today, int $now): array
    {
        $sql = "SELECT m.id,m.name,m.branch_id FROM identity_membership m JOIN identity_account a ON a.id=m.account_id
            WHERE m.partner_id=? AND a.blocked=0 AND m.role IN ('staff','branch') AND m.status='active'".($branch !== '' ? ' AND m.branch_id=?' : '').' ORDER BY m.name,m.id LIMIT 2000';
        $q = $this->db->prepare($sql);
        $q->execute($branch !== '' ? [$partner, $branch] : [$partner]);
        $members = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $members[$r['id']] = ['name' => (string)$r['name'], 'branch' => (string)$r['branch_id']];
        $base = ['members' => count($members), 'onShift' => [], 'onLeave' => [], 'pending' => 0, 'clockedIn' => 0, 'late' => 0, 'absent' => 0, 'unplanned' => 0];
        if (!$members) return $base;
        $ids = array_keys($members);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $dayStart = $today.' 00:00:00'; $dayEnd = self::addDays($today, 1).' 00:00:00';
        $s = $this->db->prepare("SELECT p.member_id,p.kind,p.status,p.starts,p.ends,m.leave_type FROM clinic_staff_plan p LEFT JOIN hr_plan_meta m ON m.plan_id=p.id
            WHERE p.partner_id=? AND p.member_id IN ($in) AND p.status IN ('pending','approved') AND p.starts<? AND p.ends>? ORDER BY p.starts LIMIT 3000");
        $s->execute([$partner, ...$ids, $dayEnd, $dayStart]);
        $plans = $s->fetchAll(PDO::FETCH_ASSOC);
        $clocks = [];
        try {
            $c = $this->db->prepare("SELECT member_id,in_at,out_at FROM hr_clock WHERE partner_id=? AND member_id IN ($in) AND day=? ORDER BY in_at LIMIT 3000");
            $c->execute([$partner, ...$ids, $today]);
            foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $r) { $m = $r['member_id']; $clocks[$m] ??= ['first' => (int)$r['in_at'], 'open' => false]; if ($r['out_at'] === null) $clocks[$m]['open'] = true; }
        } catch (\PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) !== 1146) throw $e; }
        $leaveOf = [];
        foreach ($plans as $p) if ($p['kind'] === 'leave' && $p['status'] === 'approved') $leaveOf[$p['member_id']] = $p;
        $shiftOf = [];
        foreach ($plans as $p) if ($p['kind'] === 'shift' && $p['status'] === 'approved' && !isset($shiftOf[$p['member_id']])) $shiftOf[$p['member_id']] = $p;
        foreach ($leaveOf as $id => $p) $base['onLeave'][] = ['name' => $members[$id]['name'], 'branch' => $sites[$members[$id]['branch']]['name'] ?? '', 'type' => (string)($p['leave_type'] ?: 'admin'), 'until' => substr((string)$p['ends'], 0, 10)];
        foreach ($shiftOf as $id => $p) {
            if (isset($leaveOf[$id])) continue;
            $st = self::localTs((string)$p['starts']); $en = self::localTs((string)$p['ends']);
            $ck = $clocks[$id] ?? null;
            $status = $ck ? ($ck['first'] > $st + self::LATE_MIN * 60 ? 'late' : ($ck['open'] ? 'in' : 'done')) : ($en < $now ? 'absent' : ($st + self::LATE_MIN * 60 < $now ? 'missing' : 'planned'));
            if ($status === 'late') $base['late']++;
            if ($status === 'absent' || $status === 'missing') $base['absent']++;
            $base['onShift'][] = ['name' => $members[$id]['name'], 'branch' => $sites[$members[$id]['branch']]['name'] ?? '', 'starts' => substr((string)$p['starts'], 11, 5),
                'ends' => substr((string)$p['ends'], 11, 5), 'status' => $status, 'open' => (bool)($ck['open'] ?? false)];
        }
        foreach ($clocks as $id => $ck) { if ($ck['open']) $base['clockedIn']++; if (!isset($shiftOf[$id])) $base['unplanned']++; }
        $pq = $this->db->prepare("SELECT COUNT(*) FROM clinic_staff_plan WHERE partner_id=? AND member_id IN ($in) AND kind='leave' AND status='pending'");
        $pq->execute([$partner, ...$ids]);
        $base['pending'] = (int)$pq->fetchColumn();
        usort($base['onShift'], static fn($a, $b) => [$a['starts'], $a['name']] <=> [$b['starts'], $b['name']]);
        $base['onShift'] = array_slice($base['onShift'], 0, 40);
        $base['onLeave'] = array_slice($base['onLeave'], 0, 20);
        return $base;
    }

    // ------------------------------------------------------------------ sıramatik (bugün)
    private function queue(string $partner, string $branch, array $sites, string $today, int $now): array
    {
        $s = $this->db->prepare("SELECT branch_id, COUNT(*) total, SUM(status='waiting') waiting, SUM(status IN ('called','serving')) active, SUM(status='done') done, SUM(status='noshow') noshow,
                AVG(CASE WHEN called_at IS NOT NULL THEN called_at-created_at END) avg_wait, MIN(CASE WHEN status='waiting' THEN created_at END) oldest
            FROM queue_ticket WHERE partner_id=? AND day=?".($branch !== '' ? ' AND branch_id=?' : '').' GROUP BY branch_id');
        $s->execute($branch !== '' ? [$partner, $today, $branch] : [$partner, $today]);
        $rows = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($sites[$r['branch_id']])) continue;
            $rows[] = ['branch' => $r['branch_id'], 'name' => $sites[$r['branch_id']]['name'], 'total' => (int)$r['total'], 'waiting' => (int)$r['waiting'], 'active' => (int)$r['active'],
                'done' => (int)$r['done'], 'noshow' => (int)$r['noshow'], 'avgWait' => $r['avg_wait'] === null ? null : (int)round((float)$r['avg_wait'] / 60),
                'longest' => $r['oldest'] === null ? null : max(0, (int)floor(($now - (int)$r['oldest']) / 60))];
        }
        usort($rows, static fn($a, $b) => $b['waiting'] <=> $a['waiting']);
        return ['rows' => $rows];
    }

    // ------------------------------------------------------------------ sağlık puanı ve uyarılar
    /** 0–100 klinik sağlık puanı: yalnız verisi olan bileşenlerin ağırlıklı ortalaması. */
    public static function score(array $o): array
    {
        $parts = [];
        $f = $o['finance'] ?? null;
        $clamp = static fn(float $v) => (int)max(0, min(100, round($v)));
        if ($f) {
            $rev = (int)($f['kpi']['revenue'] ?? 0); $unpaid = (int)($f['kpi']['unpaidSales'] ?? 0);
            if ($rev + $unpaid > 0) $parts[] = ['key' => 'collection', 'weight' => 25, 'score' => $clamp($rev * 100 / ($rev + $unpaid)), 'value' => round($rev * 100 / ($rev + $unpaid), 1)];
            if ((int)($f['kpi']['net'] ?? 0) > 0) { $m = (float)($f['kpi']['margin'] ?? 0); $parts[] = ['key' => 'margin', 'weight' => 20, 'score' => $clamp($m / 55 * 100), 'value' => $m]; }
            $prev = (int)($f['previous']['revenue'] ?? 0);
            if ($prev > 0) { $g = ($rev - $prev) * 100 / $prev; $parts[] = ['key' => 'growth', 'weight' => 15, 'score' => $clamp(60 + $g * 2), 'value' => round($g, 1)]; }
            $ap = $f['appointments'] ?? null;
            if ($ap && (int)$ap['total'] >= 5) { $ns = (int)$ap['noshow'] * 100 / (int)$ap['total']; $parts[] = ['key' => 'noshow', 'weight' => 15, 'score' => $clamp(100 - $ns * 4), 'value' => round($ns, 1)]; }
            $debt = (int)($f['debt']['total'] ?? 0);
            if ($debt > 0) { $old = array_sum(array_slice($f['debt']['aging'] ?? [], 3)); $sh = $old * 100 / $debt; $parts[] = ['key' => 'debtAge', 'weight' => 15, 'score' => $clamp(100 - $sh * 1.5), 'value' => round($sh, 1)]; }
        }
        $c = $o['cash'] ?? null;
        if ($c && $c['rows']) {
            $boxes = array_sum(array_column($c['rows'], 'boxes'));
            if ($boxes > 0) { $diff = array_sum(array_map(static fn($r) => abs((int)$r['diff']), $c['rows'])); $parts[] = ['key' => 'cashDiff', 'weight' => 10, 'score' => $diff === 0 ? 100 : ($diff < 5000 ? 70 : 30), 'value' => $diff]; }
        }
        $h = $o['hr'] ?? null;
        if ($h && count($h['onShift']) > 0) { $bad = (int)$h['late'] + (int)$h['absent']; $parts[] = ['key' => 'attendance', 'weight' => 10, 'score' => $clamp(100 - $bad * 100 / count($h['onShift'])), 'value' => $bad]; }
        $w = array_sum(array_column($parts, 'weight'));
        $val = $w > 0 ? (int)round(array_sum(array_map(static fn($p) => $p['score'] * $p['weight'], $parts)) / $w) : null;
        return ['value' => $val, 'parts' => $parts];
    }

    /** Öncelikli uyarılar (anahtar + sayı/tutar; metinler arayüzde 13 dile çevrilir). */
    public static function alerts(array $o, int $now): array
    {
        $a = [];
        $f = $o['finance'] ?? null;
        if ($f) {
            $old = (int)(($f['debt']['aging'][3] ?? 0) + ($f['debt']['aging'][4] ?? 0));
            if ($old > 0) $a[] = ['key' => 'debt90', 'tone' => 'bad', 'amount' => $old, 'href' => 'reports/customerBalance'];
            if ((int)$f['overdueVaccines'] > 0) $a[] = ['key' => 'overdueVaccines', 'tone' => 'warn', 'n' => (int)$f['overdueVaccines'], 'href' => 'vaccine-calendar'];
            if ((int)$f['stock']['idleValue'] > 0) $a[] = ['key' => 'idleStock', 'tone' => 'info', 'n' => (int)$f['stock']['idleCount'], 'amount' => (int)$f['stock']['idleValue'], 'href' => 'isletme-analizi'];
            if ((int)($f['kpi']['netProfit'] ?? 0) < 0) $a[] = ['key' => 'loss', 'tone' => 'bad', 'amount' => -(int)$f['kpi']['netProfit'], 'href' => 'isletme-analizi'];
            $ap = $f['today']['appointments'] ?? [];
            if ((int)($ap['noshow'] ?? 0) > 0) $a[] = ['key' => 'noshowToday', 'tone' => 'warn', 'n' => (int)$ap['noshow'], 'href' => 'gelmeyen-musteriler'];
            $wk = $f['week'];
            if ((int)$wk['prev'] > 0 && $wk['revenue'] < $wk['prev'] * 0.8) $a[] = ['key' => 'weekDrop', 'tone' => 'warn', 'n' => (int)round(($wk['prev'] - $wk['revenue']) * 100 / $wk['prev']), 'href' => 'isletme-analizi'];
        }
        $c = $o['cash'] ?? null;
        if ($c) foreach ($c['rows'] as $r) {
            if ((int)$r['diff'] !== 0) $a[] = ['key' => 'cashDiff', 'tone' => 'bad', 'amount' => (int)$r['diff'], 'branch' => $r['name'], 'href' => 'kasalar'];
            if ((int)$r['boxes'] > 0 && (int)$r['counted'] < (int)$r['boxes'] && (int)(new DateTimeImmutable('@'.$now))->setTimezone(self::tz())->format('G') >= 18) $a[] = ['key' => 'cashUncounted', 'tone' => 'warn', 'n' => (int)$r['boxes'] - (int)$r['counted'], 'branch' => $r['name'], 'href' => 'kasalar'];
        }
        $h = $o['hr'] ?? null;
        if ($h) {
            if ($h['pending'] > 0) $a[] = ['key' => 'leavePending', 'tone' => 'info', 'n' => (int)$h['pending'], 'href' => 'insan-kaynaklari'];
            if ($h['absent'] > 0) $a[] = ['key' => 'staffAbsent', 'tone' => 'bad', 'n' => (int)$h['absent'], 'href' => 'insan-kaynaklari'];
            if ($h['late'] > 0) $a[] = ['key' => 'staffLate', 'tone' => 'warn', 'n' => (int)$h['late'], 'href' => 'insan-kaynaklari'];
        }
        $q = $o['queue'] ?? null;
        if ($q) foreach ($q['rows'] as $r) if (($r['longest'] ?? 0) >= 30) $a[] = ['key' => 'queueLong', 'tone' => 'warn', 'n' => (int)$r['longest'], 'branch' => $r['name'], 'href' => 'siramatik'];
        $p = $o['packs'] ?? null;
        if ($p && (int)$p['expiringSoon'] > 0) $a[] = ['key' => 'packsExpiring', 'tone' => 'info', 'n' => (int)$p['expiringSoon'], 'href' => 'asi-paketleri'];
        $rank = ['bad' => 0, 'warn' => 1, 'info' => 2];
        usort($a, static fn($x, $y) => $rank[$x['tone']] <=> $rank[$y['tone']]);
        return array_slice($a, 0, 20);
    }

    // ------------------------------------------------------------------ yazma: ay hedefi
    public function act(array $actor, string $action, object $b, int $now): array
    {
        self::access($actor);
        if ($action !== 'target') throw new RuntimeException('İstenen işlem bulunamadı.', 404);
        if (!ClinicAccess::feature($actor, 'bossBoard', true)) throw new RuntimeException('Hedef belirleme yetkiniz yok.', 403);
        if (!BusinessReport::allowed($actor)) throw new RuntimeException('Ciro hedefi için Raporlar ve "Ciro ve satış toplamları" yetkisi gerekir.', 403);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $branch = $this->scope($actor, $b->branch ?? '', $this->branches($partner));
        $month = is_string($b->month ?? null) ? trim($b->month) : '';
        $cur = substr(self::today($now), 0, 7);
        if (!preg_match('/\A(\d{4})-(0[1-9]|1[0-2])\z/', $month)) throw new RuntimeException('Ay seçin.', 422);
        if ($month < $cur || $month > substr(self::addDays($cur.'-01', 400), 0, 7)) throw new RuntimeException('Hedef bu ay veya gelecek aylar için belirlenebilir.', 422);
        $raw = $b->amount ?? 0;
        if (is_string($raw)) $raw = str_replace([' ', '₺'], '', $raw);
        if (!is_numeric($raw) || (float)$raw < 0) throw new RuntimeException('Geçerli bir hedef tutarı girin.', 422);
        $amount = (int)round((float)$raw * 100);
        if ($amount > self::MAX_TARGET) throw new RuntimeException('Hedef tutarı çok yüksek.', 422);
        $who = mb_substr(trim((string)(($actor['name'] ?? '') ?: ($actor['identifier'] ?? ''))), 0, 160);
        if ($amount === 0) $this->db->prepare('DELETE FROM boss_target WHERE partner_id=? AND branch_id=? AND month=?')->execute([$partner, $branch, $month]);
        else $this->db->prepare('INSERT INTO boss_target(partner_id,branch_id,month,amount,set_by,at) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE amount=VALUES(amount), set_by=VALUES(set_by), at=VALUES(at)')
            ->execute([$partner, $branch, $month, $amount, $who, $now]);
        $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES(?,?,?)')->execute([$partner, $actor['account_id'] ?? '', 'boss.target']);
        return ['month' => $month, 'branch' => $branch, 'amount' => $amount];
    }
}
