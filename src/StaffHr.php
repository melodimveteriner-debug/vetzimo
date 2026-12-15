<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

require_once __DIR__.'/ClinicAccess.php';
require_once __DIR__.'/StaffPlan.php';
require_once __DIR__.'/WorkspaceRepository.php';

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

/**
 * İnsan kaynakları: izin talebi ve onayı (türlü izinler, yıllık izin hakkı/bakiyesi), haftalık vardiya planı (şablonlar,
 * haftayı doldurma, önceki haftayı kopyalama) ve mesai (giriş/çıkış, düzeltme, fazla mesai, geç kalma, devamsızlık).
 *
 * - Vardiya ve izinler mevcut clinic_staff_plan tablosuna yazılır; böylece randevu, web randevu ve ev ziyareti izin
 *   denetimleri (StaffPlan, WebBooking, HomeVisit) olduğu gibi çalışmaya devam eder. Ek bilgiler hr_plan_meta'dadır.
 * - Çakışma denetimi StaffPlan::available ile aynı kuraldır; izin onaylanınca o aralıktaki vardiyalar iptal edilir.
 * - Bayi yöneticisi tüm şubeleri, şube yöneticisi yalnız kendi şubesini yönetir; kimse kendi iznini onaylayamaz.
 * - Saatler Europe/Istanbul yerel saatiyle tutulur (clinic_staff_plan ile aynı); mesai kayıtları Unix zamanıdır.
 */
final class StaffHr
{
    public const LEAVE_TYPES = [
        'annual' => 'Yıllık izin', 'excuse' => 'Mazeret izni', 'sick' => 'Raporlu (hastalık)', 'unpaid' => 'Ücretsiz izin',
        'parental' => 'Doğum / babalık izni', 'legal' => 'Evlilik / vefat izni', 'admin' => 'İdari izin', 'comp' => 'Fazla mesai karşılığı izin',
    ];
    /** Sabit tarihli resmî tatiller (ay-gün). Dinî bayramlar her yıl değiştiği için yönetici "idari izin" veya plan dışı bırakır. */
    public const HOLIDAYS = ['01-01' => 'Yılbaşı', '04-23' => 'Ulusal Egemenlik ve Çocuk Bayramı', '05-01' => 'Emek ve Dayanışma Günü',
        '05-19' => 'Atatürk\'ü Anma, Gençlik ve Spor Bayramı', '07-15' => 'Demokrasi ve Millî Birlik Günü', '08-30' => 'Zafer Bayramı', '10-29' => 'Cumhuriyet Bayramı'];
    public const COLORS = ['#7c3aed', '#0891b2', '#16a34a', '#ea580c', '#db2777', '#2563eb', '#ca8a04', '#475569'];
    private const TZ = 'Europe/Istanbul';
    private const ID = '/\A[A-Za-z0-9_.:-]{1,80}\z/';
    private const HEX = '/\A[a-f0-9]{32}\z/';
    private const LATE_MIN = 10;
    private const YEAR_OT_CAP = 270;
    private const MAX_TEMPLATES = 24;

    public function __construct(private readonly PDO $db) {}

    public static function ensure(PDO $db): void
    {
        static $done = [];
        $k = spl_object_id($db);
        if (isset($done[$k])) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $db->exec("CREATE TABLE IF NOT EXISTS hr_profile (partner_id VARCHAR(80) NOT NULL, member_id VARCHAR(80) NOT NULL, hire_date CHAR(10) CHARACTER SET ascii NULL,
            weekly_hours TINYINT UNSIGNED NOT NULL DEFAULT 45, annual_days TINYINT UNSIGNED NULL, carry_days DECIMAL(5,1) NOT NULL DEFAULT 0,
            workdays VARCHAR(13) CHARACTER SET ascii NOT NULL DEFAULT '1,2,3,4,5,6', updated_at INT UNSIGNED NOT NULL, PRIMARY KEY (partner_id, member_id)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS hr_plan_meta (plan_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, leave_type VARCHAR(10) CHARACTER SET ascii NOT NULL DEFAULT '',
            days DECIMAL(5,1) NOT NULL DEFAULT 0, break_min SMALLINT UNSIGNED NOT NULL DEFAULT 0, template_id CHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '',
            note VARCHAR(240) NOT NULL DEFAULT '', decision VARCHAR(240) NOT NULL DEFAULT '', decided_by VARCHAR(160) NOT NULL DEFAULT '', req CHAR(32) CHARACTER SET ascii NULL,
            UNIQUE KEY hr_plan_meta_req (partner_id, req), KEY hr_plan_meta_partner (partner_id)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS hr_shift_template (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, name VARCHAR(40) NOT NULL,
            start_at CHAR(5) CHARACTER SET ascii NOT NULL, end_at CHAR(5) CHARACTER SET ascii NOT NULL, break_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            color CHAR(7) CHARACTER SET ascii NOT NULL DEFAULT '#7c3aed', active TINYINT(1) NOT NULL DEFAULT 1, sort SMALLINT NOT NULL DEFAULT 0, KEY hr_tpl_partner (partner_id, active)) $t");
        $db->exec("CREATE TABLE IF NOT EXISTS hr_clock (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, member_id VARCHAR(80) NOT NULL,
            branch_id VARCHAR(80) NOT NULL, day CHAR(10) CHARACTER SET ascii NOT NULL, in_at INT UNSIGNED NOT NULL, out_at INT UNSIGNED NULL, open_member VARCHAR(80) NULL,
            break_min SMALLINT UNSIGNED NOT NULL DEFAULT 0, source VARCHAR(8) CHARACTER SET ascii NOT NULL DEFAULT 'self', note VARCHAR(240) NOT NULL DEFAULT '', history TEXT NULL,
            UNIQUE KEY hr_clock_open (partner_id, open_member), KEY hr_clock_member (partner_id, member_id, day), KEY hr_clock_day (partner_id, day)) $t");
        $done[$k] = true;
    }

    /** Silinen personelin İK kayıtları (profil, mesai) ve sahipsiz kalan plan ekleri temizlenir. */
    /** Açık işlem (personel silme) içinde çağrılır: tablo OLUŞTURMAZ (DDL işlemi örtük olarak bitirir); tablo yoksa sessizce geçer. */
    public static function purgeMember(PDO $db, string $partner, string $member): void
    {
        $run = static function (string $sql, array $args) use ($db): void {
            try { $db->prepare($sql)->execute($args); }
            catch (\PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) !== 1146) throw $e; }
        };
        foreach (['hr_profile', 'hr_clock'] as $t) $run("DELETE FROM $t WHERE partner_id=? AND member_id=?", [$partner, $member]);
        $run('DELETE m FROM hr_plan_meta m LEFT JOIN clinic_staff_plan p ON p.id=m.plan_id WHERE m.partner_id=? AND p.id IS NULL', [$partner]);
    }

    // ------------------------------------------------------------------ yardımcılar
    private static function tz(): DateTimeZone { return new DateTimeZone(self::TZ); }

    public static function today(int $now): string
    {
        return (new DateTimeImmutable('@'.$now))->setTimezone(self::tz())->format('Y-m-d');
    }

    private static function addDays(string $day, int $n): string
    {
        return (new DateTimeImmutable($day.' 12:00:00', new DateTimeZone('UTC')))->modify(($n >= 0 ? '+' : '').$n.' day')->format('Y-m-d');
    }

    private static function day(mixed $v, string $msg = 'Geçerli bir gün seçin.'): string
    {
        $d = is_string($v) ? trim($v) : '';
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 2000 || (int)$m[1] > 2200) throw new RuntimeException($msg, 422);
        return $d;
    }

    private static function monday(string $day): string
    {
        $n = (int)(new DateTimeImmutable($day.' 12:00:00', new DateTimeZone('UTC')))->format('N');
        return self::addDays($day, 1 - $n);
    }

    private static function hm(mixed $v): string
    {
        $s = is_string($v) ? trim($v) : '';
        if (!preg_match('/\A([01]\d|2[0-3]):([0-5]\d)\z/', $s)) throw new RuntimeException('Saat SS:DD biçiminde olmalı.', 422);
        return $s;
    }

    /** "2026-12-14T09:30" (yerel) → Unix zamanı. */
    private static function localTs(mixed $v): int
    {
        $s = is_string($v) ? trim($v) : '';
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $s, self::tz());
        if (!$d || $d->format('Y-m-d\TH:i') !== $s) throw new RuntimeException('Geçerli bir tarih ve saat seçin.', 422);
        return $d->getTimestamp();
    }

    private static function dbTime(string $local): int
    {
        return (new DateTimeImmutable($local, self::tz()))->getTimestamp();
    }

    private static function text(mixed $v, int $max): string
    {
        return trim(mb_substr(preg_replace('/\s+/u', ' ', is_scalar($v) ? (string)$v : '') ?? '', 0, $max));
    }

    private static function int(mixed $v, int $min, int $max, string $msg): int
    {
        if (is_string($v)) $v = trim($v);
        if ($v === '' || $v === null) $v = 0;
        if (!is_numeric($v) || (float)$v != (int)$v || (int)$v < $min || (int)$v > $max) throw new RuntimeException($msg, 422);
        return (int)$v;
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
        if (!self::manager($actor)) throw new RuntimeException('Bu işlem yalnız klinik veya şube yöneticisine açıktır.', 403);
    }

    public static function access(array $actor, bool $write): void
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) || ($actor['partner_id'] ?? '') === '') throw new RuntimeException('İnsan kaynakları yalnız klinik ekibine açıktır.', 403);
        if (!ClinicAccess::feature($actor, 'staffHr', $write)) throw new RuntimeException($write ? 'İzin ve vardiya için düzenleme yetkiniz yok.' : 'İzin, vardiya ve mesai paketinizde veya yetkilerinizde kapalı.', 403);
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

    /** Bayi başına tek yazıcı + ev ziyareti planlayıcısıyla aynı partner_account kilidi (StaffPlan ile uyumlu). */
    private function write(string $partner, callable $f): mixed
    {
        $lock = 'vzhr-'.substr(sha1($partner), 0, 40);
        $g = $this->db->prepare('SELECT GET_LOCK(?, 8)');
        $g->execute([$lock]);
        if ((int)$g->fetchColumn() !== 1) throw new RuntimeException('Plan şu anda başka bir işlemle güncelleniyor. Birkaç saniye sonra tekrar deneyin.', 409);
        try {
            return self::retry(function () use ($f, $partner) {
                $this->db->beginTransaction();
                try {
                    $p = $this->db->prepare('SELECT id FROM partner_account WHERE id=? AND active=1 FOR UPDATE');
                    $p->execute([$partner]);
                    if (!$p->fetchColumn()) throw new RuntimeException('Klinik bulunamadı.', 404);
                    $r = $f();
                    $this->db->commit();
                    return $r;
                } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
            });
        } finally { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }

    private function audit(array $actor, string $action): void
    {
        $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES(?,?,?)')->execute([$actor['partner_id'], $actor['account_id'] ?? '', 'hr.'.$action]);
    }

    /** @return array<string,string> etkin şubeler id → ad */
    private function branchNames(string $partner): array
    {
        $out = [];
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) {
            if (!is_object($b) || ($b->status ?? '') === 'Pasif' || !preg_match(self::ID, (string)($b->id ?? ''))) continue;
            $out[(string)$b->id] = mb_substr((string)($b->name ?? '') ?: (string)$b->id, 0, 80);
        }
        return $out;
    }

    /** @return array<string,array{id:string,account:string,branch:string,name:string,role:string}> etkin personel (silinmiş, kapatılmış, engelli hariç). */
    private function members(string $partner, string $branch = '', bool $lock = false): array
    {
        $sql = "SELECT m.id,m.account_id,m.branch_id,m.name,m.role FROM identity_membership m JOIN identity_account a ON a.id=m.account_id
            WHERE m.partner_id=? AND a.blocked=0 AND m.role IN ('staff','branch') AND m.status='active'".($branch !== '' ? ' AND m.branch_id=?' : '').' ORDER BY m.name,m.id'.($lock ? ' FOR UPDATE' : '');
        $q = $this->db->prepare($sql);
        $q->execute($branch !== '' ? [$partner, $branch] : [$partner]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['id']] = ['id' => $r['id'], 'account' => $r['account_id'], 'branch' => $r['branch_id'], 'name' => $r['name'], 'role' => $r['role']];
        return $out;
    }

    /** Yöneticinin işlem yapabileceği personel: bayi → hepsi, şube yöneticisi → kendi şubesi. */
    private function member(array $actor, mixed $id, bool $lock = true): array
    {
        $id = is_string($id) ? $id : '';
        if (!preg_match(self::ID, $id)) throw new RuntimeException('Personel seçin.', 422);
        $own = ($actor['membership_id'] ?? '') === $id;
        if (!$own) self::requireManager($actor);
        $list = $this->members((string)$actor['partner_id'], ($actor['role'] ?? '') === 'branch' && !$own ? (string)($actor['branch_id'] ?? '') : '', $lock);
        if (!isset($list[$id])) throw new RuntimeException('Personel bulunamadı veya bu şubeye bağlı değil.', 404);
        return $list[$id];
    }

    private function profiles(string $partner, array $ids): array
    {
        if (!$ids) return [];
        $q = $this->db->prepare('SELECT member_id,hire_date,weekly_hours,annual_days,carry_days,workdays FROM hr_profile WHERE partner_id=? AND member_id IN ('.implode(',', array_fill(0, count($ids), '?')).')');
        $q->execute([$partner, ...$ids]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['member_id']] = $r;
        return $out;
    }

    private static function profileOf(array $profiles, string $id): array
    {
        $p = $profiles[$id] ?? [];
        $wd = array_values(array_filter(array_map('intval', explode(',', (string)($p['workdays'] ?? '1,2,3,4,5,6'))), static fn($d) => $d >= 1 && $d <= 7));
        return ['hire' => $p['hire_date'] ?? null, 'weekly' => (int)($p['weekly_hours'] ?? 45), 'annual' => isset($p['annual_days']) ? (int)$p['annual_days'] : null,
            'carry' => (float)($p['carry_days'] ?? 0), 'workdays' => $wd ?: [1, 2, 3, 4, 5, 6]];
    }

    /** İş Kanunu md. 53: 1–5 yıl 14, 5–15 yıl 20, 15 yıl ve üstü 26 iş günü. */
    public static function entitlement(?string $hire, string $asOf): array
    {
        if (!$hire) return ['days' => 14, 'years' => null, 'basis' => 'default'];
        $years = (int)(new DateTimeImmutable($hire))->diff(new DateTimeImmutable($asOf))->format('%r%y');
        if ($years < 1) return ['days' => 0, 'years' => max(0, $years), 'basis' => 'seniority'];
        return ['days' => $years >= 15 ? 26 : ($years > 5 ? 20 : 14), 'years' => $years, 'basis' => 'seniority'];
    }

    public static function isHoliday(string $day): bool
    {
        return isset(self::HOLIDAYS[substr($day, 5)]);
    }

    /** İzin günü sayımı: personelin çalışma günleri, resmî tatiller hariç. */
    public static function workDays(string $from, string $to, array $workdays): int
    {
        $n = 0;
        for ($d = $from, $i = 0; $d <= $to && $i < 400; $d = self::addDays($d, 1), $i++) {
            $w = (int)(new DateTimeImmutable($d.' 12:00:00', new DateTimeZone('UTC')))->format('N');
            if (in_array($w, $workdays, true) && !self::isHoliday($d)) $n++;
        }
        return $n;
    }

    private function balance(string $partner, string $member, array $prof, string $year, string $today): array
    {
        $asOf = min($today, $year.'-12-31');
        $ent = self::entitlement($prof['hire'], $asOf);
        $days = $prof['annual'] ?? $ent['days'];
        $q = $this->db->prepare("SELECT p.status, COALESCE(SUM(m.days),0) d FROM clinic_staff_plan p JOIN hr_plan_meta m ON m.plan_id=p.id
            WHERE p.partner_id=? AND p.member_id=? AND p.kind='leave' AND m.leave_type='annual' AND p.status IN ('pending','approved') AND p.starts>=? AND p.starts<? GROUP BY p.status");
        $q->execute([$partner, $member, $year.'-01-01 00:00:00', ((int)$year + 1).'-01-01 00:00:00']);
        $used = 0.0; $pending = 0.0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { if ($r['status'] === 'approved') $used = (float)$r['d']; else $pending = (float)$r['d']; }
        return ['entitled' => (float)$days, 'carry' => $prof['carry'], 'used' => $used, 'pending' => $pending, 'remaining' => round($days + $prof['carry'] - $used - $pending, 1),
            'years' => $ent['years'], 'basis' => $prof['annual'] !== null ? 'manual' : $ent['basis']];
    }

    // ------------------------------------------------------------------ okuma
    public function overview(array $actor, array $q, int $now): array
    {
        self::access($actor, false);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $role = (string)$actor['role'];
        $manager = self::manager($actor);
        $today = self::today($now);
        $week = self::monday(isset($q['week']) && is_string($q['week']) && $q['week'] !== '' ? self::day($q['week']) : $today);
        $weekEnd = self::addDays($week, 7);
        $branches = $this->branchNames($partner);
        $branch = '';
        if ($role === 'dealer') {
            $b = is_string($q['branch'] ?? null) ? trim($q['branch']) : '';
            if ($b !== '' && isset($branches[$b])) $branch = $b;
        } else $branch = (string)($actor['branch_id'] ?? '');
        $me = (string)($actor['membership_id'] ?? '');
        $members = $this->members($partner, $branch);
        if ($role !== 'dealer' && !isset($members[$me])) {
            $self = $this->members($partner);
            if (isset($self[$me])) $members[$me] = $self[$me];
        }
        $ids = array_keys($members);
        $profiles = $this->profiles($partner, $ids);
        $canSee = static fn(string $id): bool => $manager || $id === $me;

        // Haftalık plan (vardiya + izin)
        $rows = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $s = $this->db->prepare("SELECT p.id,p.member_id,p.branch_id,p.kind,p.status,p.starts,p.ends,m.leave_type,m.days,m.break_min,m.template_id,m.note,m.decision,m.decided_by
                FROM clinic_staff_plan p LEFT JOIN hr_plan_meta m ON m.plan_id=p.id WHERE p.partner_id=? AND p.member_id IN ($in) AND p.status IN ('pending','approved') AND p.starts<? AND p.ends>? ORDER BY p.starts,p.id LIMIT 2000");
            $s->execute([$partner, ...$ids, $weekEnd.' 00:00:00', $week.' 00:00:00']);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $mine = $canSee($r['member_id']);
                if ($r['kind'] === 'leave' && $r['status'] === 'pending' && !$mine) continue;
                $rows[] = ['id' => (string)$r['id'], 'member' => $r['member_id'], 'kind' => $r['kind'], 'status' => $r['status'], 'starts' => $r['starts'], 'ends' => $r['ends'],
                    'type' => $r['kind'] === 'leave' ? ($mine ? ($r['leave_type'] ?: 'admin') : '') : '', 'days' => (float)($r['days'] ?? 0), 'break' => (int)($r['break_min'] ?? 0),
                    'template' => (string)($r['template_id'] ?? ''), 'note' => $mine ? (string)($r['note'] ?? '') : '', 'decision' => $mine ? (string)($r['decision'] ?? '') : ''];
            }
        }

        // Talepler: yönetici için bekleyenler, personel için kendi geçmişi
        $requests = [];
        $reqIds = $manager ? $ids : [$me];
        if ($reqIds) {
            $in = implode(',', array_fill(0, count($reqIds), '?'));
            $sql = "SELECT p.id,p.member_id,p.status,p.starts,p.ends,p.updated_at,m.leave_type,m.days,m.note,m.decision,m.decided_by FROM clinic_staff_plan p LEFT JOIN hr_plan_meta m ON m.plan_id=p.id
                WHERE p.partner_id=? AND p.kind='leave' AND p.member_id IN ($in) AND ".($manager ? "p.status='pending'" : "p.ends>=?").' ORDER BY p.starts DESC,p.id DESC LIMIT 60';
            $s = $this->db->prepare($sql);
            $s->execute($manager ? [$partner, ...$reqIds] : [$partner, ...$reqIds, self::addDays($today, -120).' 00:00:00']);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!isset($members[$r['member_id']])) continue;
                $requests[] = ['id' => (string)$r['id'], 'member' => $r['member_id'], 'status' => $r['status'], 'starts' => $r['starts'], 'ends' => $r['ends'], 'type' => $r['leave_type'] ?: 'admin',
                    'days' => (float)($r['days'] ?? 0), 'note' => (string)($r['note'] ?? ''), 'decision' => (string)($r['decision'] ?? ''), 'by' => (string)($r['decided_by'] ?? ''), 'updated' => (string)$r['updated_at']];
            }
        }

        // Mesai kayıtları
        $clocks = [];
        $clockIds = $manager ? $ids : [$me];
        if ($clockIds) {
            $in = implode(',', array_fill(0, count($clockIds), '?'));
            $s = $this->db->prepare("SELECT id,member_id,day,in_at,out_at,break_min,source,note FROM hr_clock WHERE partner_id=? AND member_id IN ($in) AND day>=? AND day<? ORDER BY in_at LIMIT 3000");
            $s->execute([$partner, ...$clockIds, $week, $weekEnd]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $clocks[] = ['id' => $r['id'], 'member' => $r['member_id'], 'day' => $r['day'], 'in' => (int)$r['in_at'],
                'out' => $r['out_at'] === null ? null : (int)$r['out_at'], 'break' => (int)$r['break_min'], 'source' => $r['source'], 'note' => $r['note']];
        }
        $open = null;
        if (isset($members[$me])) {
            $s = $this->db->prepare('SELECT id,in_at,day FROM hr_clock WHERE partner_id=? AND open_member=?');
            $s->execute([$partner, $me]);
            if ($r = $s->fetch(PDO::FETCH_ASSOC)) $open = ['id' => $r['id'], 'in' => (int)$r['in_at'], 'day' => $r['day']];
        }

        // Haftalık özet ve uyarılar
        $summary = [];
        $year = substr($week, 0, 4);
        foreach ($members as $id => $m) {
            if (!$canSee($id)) continue;
            $p = self::profileOf($profiles, $id);
            $planned = 0; $leaveDays = 0.0;
            foreach ($rows as $r) {
                if ($r['member'] !== $id || $r['status'] !== 'approved') continue;
                if ($r['kind'] === 'shift') $planned += max(0, (int)((self::dbTime($r['ends']) - self::dbTime($r['starts'])) / 60) - $r['break']);
                else $leaveDays += $r['days'];
            }
            $worked = 0; $late = 0;
            foreach ($clocks as $c) {
                if ($c['member'] !== $id) continue;
                $worked += max(0, (int)((($c['out'] ?? $now) - $c['in']) / 60) - $c['break']);
            }
            $absent = [];
            foreach ($rows as $r) {
                if ($r['member'] !== $id || $r['kind'] !== 'shift' || $r['status'] !== 'approved') continue;
                $d = substr($r['starts'], 0, 10);
                $first = null;
                foreach ($clocks as $c) if ($c['member'] === $id && $c['day'] === $d && ($first === null || $c['in'] < $first)) $first = $c['in'];
                $st = self::dbTime($r['starts']);
                if ($first === null) { if (self::dbTime($r['ends']) < $now) $absent[] = $d; }
                elseif ($first > $st + self::LATE_MIN * 60) $late++;
            }
            $limit = $p['weekly'] * 60;
            $summary[$id] = ['planned' => $planned, 'worked' => $worked, 'overtime' => max(0, $worked - $limit), 'limit' => $limit, 'planOver' => max(0, $planned - $limit),
                'leaveDays' => $leaveDays, 'late' => $late, 'absent' => array_values(array_unique($absent)),
                'balance' => $this->balance($partner, $id, $p, $year, $today), 'profile' => $p, 'yearOvertime' => $this->yearOvertime($partner, $id, $p['weekly'], $year, $now)];
        }

        $tq = $this->db->prepare('SELECT id,name,start_at,end_at,break_min,color,sort FROM hr_shift_template WHERE partner_id=? AND active=1 ORDER BY sort,name');
        $tq->execute([$partner]);
        $templates = array_map(static fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'start' => $r['start_at'], 'end' => $r['end_at'], 'break' => (int)$r['break_min'], 'color' => $r['color'], 'sort' => (int)$r['sort']],
            $tq->fetchAll(PDO::FETCH_ASSOC));

        $holidays = [];
        for ($i = 0; $i < 7; $i++) { $d = self::addDays($week, $i); if (self::isHoliday($d)) $holidays[$d] = self::HOLIDAYS[substr($d, 5)]; }

        return ['today' => $today, 'week' => $week, 'now' => $now, 'role' => $role, 'manager' => $manager, 'me' => $me, 'branch' => $branch,
            'branches' => $role === 'dealer' ? array_map(static fn($k, $v) => ['id' => $k, 'name' => $v], array_keys($branches), $branches) : [],
            'members' => array_values(array_map(static fn($m) => ['id' => $m['id'], 'name' => $m['name'], 'branch' => $m['branch'], 'branchName' => $branches[$m['branch']] ?? '', 'role' => $m['role']], $members)),
            'rows' => $rows, 'requests' => $requests, 'clocks' => $clocks, 'open' => $open, 'summary' => $summary, 'templates' => $templates, 'holidays' => $holidays,
            'leaveTypes' => self::LEAVE_TYPES, 'colors' => self::COLORS, 'lateMin' => self::LATE_MIN, 'yearCap' => self::YEAR_OT_CAP, 'canWrite' => ClinicAccess::feature($actor, 'staffHr', true)];
    }

    /** Yıl içinde haftalık sınırı aşan çalışma (dakika); yasal üst sınır 270 saattir. */
    private function yearOvertime(string $partner, string $member, int $weekly, string $year, int $now): int
    {
        $s = $this->db->prepare('SELECT day,in_at,out_at,break_min FROM hr_clock WHERE partner_id=? AND member_id=? AND day>=? AND day<=? LIMIT 2000');
        $s->execute([$partner, $member, self::monday($year.'-01-01'), $year.'-12-31']);
        $weeks = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $w = self::monday($r['day']);
            $weeks[$w] = ($weeks[$w] ?? 0) + max(0, (int)(((int)($r['out_at'] ?? $now) - (int)$r['in_at']) / 60) - (int)$r['break_min']);
        }
        $ot = 0;
        foreach ($weeks as $w => $min) if (substr(self::addDays($w, 6), 0, 4) === $year) $ot += max(0, $min - $weekly * 60);
        return $ot;
    }

    // ------------------------------------------------------------------ yazma
    public function act(array $actor, string $action, object $b, int $now): array
    {
        self::access($actor, true);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        return match ($action) {
            'leave' => $this->write($partner, fn() => $this->leave($actor, $b, $now)),
            'decide' => $this->write($partner, fn() => $this->decide($actor, $b, $now)),
            'cancel' => $this->write($partner, fn() => $this->cancel($actor, $b, $now)),
            'shift' => $this->write($partner, fn() => $this->shift($actor, $b, $now)),
            'shift-week' => $this->write($partner, fn() => $this->shiftWeek($actor, $b, $now)),
            'copy-week' => $this->write($partner, fn() => $this->copyWeek($actor, $b, $now)),
            'template' => $this->write($partner, fn() => $this->template($actor, $b)),
            'template-delete' => $this->write($partner, fn() => $this->templateDelete($actor, $b)),
            'profile' => $this->write($partner, fn() => $this->profile($actor, $b, $now)),
            'clock-in' => $this->write($partner, fn() => $this->clockIn($actor, $b, $now)),
            'clock-out' => $this->write($partner, fn() => $this->clockOut($actor, $b, $now)),
            'clock-edit' => $this->write($partner, fn() => $this->clockEdit($actor, $b, $now)),
            'clock-delete' => $this->write($partner, fn() => $this->clockDelete($actor, $b, $now)),
            default => throw new RuntimeException('İstenen işlem bulunamadı.', 404),
        };
    }

    private function insertPlan(array $actor, array $m, string $kind, string $status, string $s, string $e): string
    {
        $this->db->prepare('INSERT INTO clinic_staff_plan(partner_id,account_id,member_id,branch_id,kind,status,starts,ends,created_by,changed_by) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$actor['partner_id'], $m['account'], $m['id'], $m['branch'], $kind, $status, $s, $e, $actor['account_id'] ?? '', $actor['account_id'] ?? '']);
        return (string)$this->db->lastInsertId();
    }

    private function req(mixed $v): ?string
    {
        return is_string($v) && preg_match(self::HEX, $v) ? $v : null;
    }

    /** Onaylanan izin aralığındaki vardiyalar iptal edilir (izinli personel planda çalışıyor görünmez). */
    private function clearShifts(array $actor, string $account, string $s, string $e): int
    {
        $q = $this->db->prepare("UPDATE clinic_staff_plan SET status='cancelled',changed_by=? WHERE partner_id=? AND account_id=? AND kind='shift' AND status IN ('pending','approved') AND starts<? AND ends>?");
        $q->execute([$actor['account_id'] ?? '', $actor['partner_id'], $account, $e, $s]);
        return $q->rowCount();
    }

    private function annualCheck(string $partner, array $m, float $days, string $starts, string $today, bool $force, bool $manager, bool $countPending): void
    {
        $p = self::profileOf($this->profiles($partner, [$m['id']]), $m['id']);
        $bal = $this->balance($partner, $m['id'], $p, substr($starts, 0, 4), $today);
        $left = $bal['entitled'] + $bal['carry'] - $bal['used'] - ($countPending ? $bal['pending'] : 0);
        if ($days > $left + 0.001 && !($force && $manager)) {
            throw new RuntimeException(sprintf('Yıllık izin bakiyesi yetersiz: kalan %s gün, istenen %s gün.', rtrim(rtrim(number_format($left, 1, ',', ''), '0'), ','), rtrim(rtrim(number_format($days, 1, ',', ''), '0'), ',')), 409);
        }
    }

    private function leave(array $actor, object $b, int $now): array
    {
        $partner = (string)$actor['partner_id'];
        $req = $this->req($b->req ?? null);
        if ($req) {
            $r = $this->db->prepare('SELECT plan_id FROM hr_plan_meta WHERE partner_id=? AND req=?');
            $r->execute([$partner, $req]);
            if ($id = $r->fetchColumn()) return ['id' => (string)$id, 'replayed' => true];
        }
        $memberId = is_string($b->member ?? null) && $b->member !== '' ? $b->member : (string)($actor['membership_id'] ?? '');
        $m = $this->member($actor, $memberId);
        $own = $m['id'] === ($actor['membership_id'] ?? '');
        $type = is_string($b->type ?? null) && isset(self::LEAVE_TYPES[$b->type]) ? $b->type : throw new RuntimeException('İzin türünü seçin.', 422);
        $from = self::day($b->from ?? null, 'İzin başlangıç gününü seçin.');
        $to = self::day(($b->to ?? '') ?: $from, 'İzin bitiş gününü seçin.');
        if ($to < $from) throw new RuntimeException('Bitiş günü başlangıçtan önce olamaz.', 422);
        if ($to > self::addDays($from, 365)) throw new RuntimeException('Tek talepte en çok bir yıllık izin girilebilir.', 422);
        $today = self::today($now);
        if (!self::manager($actor) && $from < self::addDays($today, -30)) throw new RuntimeException('Geçmiş tarihli izni yöneticiniz girer.', 422);
        $half = in_array($b->half ?? '', ['am', 'pm'], true) ? (string)$b->half : '';
        if ($half && $from !== $to) throw new RuntimeException('Yarım gün izin yalnız tek gün için seçilebilir.', 422);
        $note = self::text($b->note ?? '', 240);
        if (in_array($type, ['excuse', 'unpaid', 'admin', 'legal'], true) && mb_strlen($note) < 3) throw new RuntimeException('Bu izin türü için açıklama yazın.', 422);
        $p = self::profileOf($this->profiles($partner, [$m['id']]), $m['id']);
        $days = (float)self::workDays($from, $to, $p['workdays']);
        if ($half) $days = $days > 0 ? 0.5 : 0.0;
        if ($days <= 0) throw new RuntimeException('Seçilen günler personelin çalışma günü değil veya resmî tatil.', 422);
        $s = $from.($half === 'pm' ? ' 13:00:00' : ' 00:00:00');
        $e = $half === 'am' ? $from.' 13:00:00' : self::addDays($to, 1).' 00:00:00';
        $decider = self::manager($actor) && !$own;
        $status = $decider ? 'approved' : 'pending';
        if ($type === 'annual') $this->annualCheck($partner, $m, $days, $s, $today, !empty($b->force), self::manager($actor), true);
        $dup = $this->db->prepare("SELECT 1 FROM clinic_staff_plan WHERE partner_id=? AND account_id=? AND kind='leave' AND status IN ('pending','approved') AND starts<? AND ends>? LIMIT 1 FOR UPDATE");
        $dup->execute([$partner, $m['account'], $e, $s]);
        if ($dup->fetchColumn()) throw new RuntimeException('Bu tarihlerde bekleyen veya onaylı bir izin kaydı var.', 409);
        $cleared = 0;
        if ($status === 'approved') {
            $cleared = $this->clearShifts($actor, $m['account'], $s, $e);
            (new StaffPlan($this->db))->available($partner, $m['account'], $s, $e, 'leave');
        }
        $id = $this->insertPlan($actor, $m, 'leave', $status, $s, $e);
        $this->db->prepare('INSERT INTO hr_plan_meta(plan_id,partner_id,leave_type,days,note,decision,decided_by,req) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$id, $partner, $type, $days, $note, '', $status === 'approved' ? self::who($actor) : '', $req]);
        $this->audit($actor, 'leave.'.$status);
        return ['id' => $id, 'status' => $status, 'days' => $days, 'cancelledShifts' => $cleared];
    }

    private function plan(array $actor, mixed $id): array
    {
        if ((!is_string($id) && !is_int($id)) || !ctype_digit((string)$id)) throw new RuntimeException('Kayıt seçin.', 422);
        $q = $this->db->prepare('SELECT p.*,m.leave_type,m.days FROM clinic_staff_plan p LEFT JOIN hr_plan_meta m ON m.plan_id=p.id WHERE p.id=? AND p.partner_id=? FOR UPDATE');
        $q->execute([(string)$id, $actor['partner_id']]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('Kayıt bulunamadı.', 404);
        return $r;
    }

    private function decide(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $r = $this->plan($actor, $b->id ?? null);
        if ($r['kind'] !== 'leave') throw new RuntimeException('Yalnız izin talepleri onaylanır.', 422);
        if ($r['member_id'] === ($actor['membership_id'] ?? '')) throw new RuntimeException('Kendi izninizi onaylayamazsınız; bayi yöneticisi onaylar.', 403);
        $m = $this->member($actor, $r['member_id']);
        if ($r['status'] !== 'pending') throw new RuntimeException('Bu talep zaten sonuçlandırılmış. Listeyi yenileyin.', 409);
        $decision = ($b->decision ?? '') === 'approve' ? 'approved' : (($b->decision ?? '') === 'decline' ? 'declined' : throw new RuntimeException('Kararı seçin.', 422));
        $note = self::text($b->note ?? '', 240);
        if ($decision === 'declined' && mb_strlen($note) < 3) throw new RuntimeException('Reddetme nedenini yazın.', 422);
        $cleared = 0;
        if ($decision === 'approved') {
            if (($r['leave_type'] ?? '') === 'annual') $this->annualCheck((string)$actor['partner_id'], $m, (float)$r['days'], $r['starts'], self::today($now), !empty($b->force), true, false);
            $cleared = $this->clearShifts($actor, $m['account'], $r['starts'], $r['ends']);
            (new StaffPlan($this->db))->available((string)$actor['partner_id'], $m['account'], $r['starts'], $r['ends'], 'leave');
        }
        $this->db->prepare('UPDATE clinic_staff_plan SET status=?,changed_by=? WHERE id=? AND partner_id=?')->execute([$decision, $actor['account_id'] ?? '', $r['id'], $actor['partner_id']]);
        $this->db->prepare("INSERT INTO hr_plan_meta(plan_id,partner_id,leave_type,decision,decided_by) VALUES(?,?,'admin',?,?) ON DUPLICATE KEY UPDATE decision=VALUES(decision),decided_by=VALUES(decided_by)")
            ->execute([$r['id'], $actor['partner_id'], $note, self::who($actor)]);
        $this->audit($actor, 'leave.'.$decision);
        return ['id' => (string)$r['id'], 'status' => $decision, 'cancelledShifts' => $cleared];
    }

    private function cancel(array $actor, object $b, int $now): array
    {
        $r = $this->plan($actor, $b->id ?? null);
        $own = $r['member_id'] === ($actor['membership_id'] ?? '');
        if (!in_array($r['status'], ['pending', 'approved'], true)) throw new RuntimeException('Bu kayıt zaten kapanmış. Listeyi yenileyin.', 409);
        if (!self::manager($actor) || $own) {
            if (!$own || $r['status'] !== 'pending') throw new RuntimeException('Onaylanmış kaydı yalnız yöneticiniz iptal edebilir.', 403);
        } else $this->member($actor, $r['member_id']);
        if ($r['status'] === 'approved' && self::dbTime($r['ends']) < $now - 86400 * 60) throw new RuntimeException('60 günden eski kayıtlar iptal edilemez.', 409);
        $this->db->prepare("UPDATE clinic_staff_plan SET status='cancelled',changed_by=? WHERE id=? AND partner_id=?")->execute([$actor['account_id'] ?? '', $r['id'], $actor['partner_id']]);
        $this->audit($actor, $r['kind'].'.cancel');
        return ['id' => (string)$r['id'], 'status' => 'cancelled'];
    }

    private function template(array $actor, object $b): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $name = self::text($b->name ?? '', 40);
        if (mb_strlen($name) < 2) throw new RuntimeException('Şablon adı en az 2 karakter olmalı.', 422);
        $start = self::hm($b->start ?? null);
        $end = self::hm($b->end ?? null);
        if ($start === $end) throw new RuntimeException('Başlangıç ve bitiş saati aynı olamaz.', 422);
        $break = self::int($b->break ?? 0, 0, 240, 'Mola 0–240 dakika olmalı.');
        $color = is_string($b->color ?? null) && in_array($b->color, self::COLORS, true) ? $b->color : self::COLORS[0];
        $sort = self::int($b->sort ?? 0, -99, 99, 'Sıra geçersiz.');
        $id = is_string($b->id ?? null) && preg_match(self::HEX, $b->id) ? $b->id : '';
        $dup = $this->db->prepare('SELECT id FROM hr_shift_template WHERE partner_id=? AND active=1 AND name=? AND id<>? LIMIT 1');
        $dup->execute([$partner, $name, $id]);
        if ($dup->fetchColumn()) throw new RuntimeException('Bu adla bir şablon zaten var.', 409);
        if ($id) {
            $u = $this->db->prepare('UPDATE hr_shift_template SET name=?,start_at=?,end_at=?,break_min=?,color=?,sort=? WHERE id=? AND partner_id=? AND active=1');
            $u->execute([$name, $start, $end, $break, $color, $sort, $id, $partner]);
            $c = $this->db->prepare('SELECT 1 FROM hr_shift_template WHERE id=? AND partner_id=? AND active=1');
            $c->execute([$id, $partner]);
            if (!$c->fetchColumn()) throw new RuntimeException('Şablon bulunamadı.', 404);
        } else {
            $n = $this->db->prepare('SELECT COUNT(*) FROM hr_shift_template WHERE partner_id=? AND active=1');
            $n->execute([$partner]);
            if ((int)$n->fetchColumn() >= self::MAX_TEMPLATES) throw new RuntimeException('En çok '.self::MAX_TEMPLATES.' vardiya şablonu tanımlanabilir.', 409);
            $id = bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO hr_shift_template(id,partner_id,name,start_at,end_at,break_min,color,sort) VALUES(?,?,?,?,?,?,?,?)')->execute([$id, $partner, $name, $start, $end, $break, $color, $sort]);
        }
        $this->audit($actor, 'template');
        return ['id' => $id];
    }

    private function templateDelete(array $actor, object $b): array
    {
        self::requireManager($actor);
        $id = is_string($b->id ?? null) && preg_match(self::HEX, $b->id) ? $b->id : throw new RuntimeException('Şablon seçin.', 422);
        $u = $this->db->prepare('UPDATE hr_shift_template SET active=0 WHERE id=? AND partner_id=? AND active=1');
        $u->execute([$id, $actor['partner_id']]);
        if (!$u->rowCount()) throw new RuntimeException('Şablon bulunamadı.', 404);
        $this->audit($actor, 'template.delete');
        return ['id' => $id];
    }

    private function tpl(string $partner, mixed $id): ?array
    {
        if (!is_string($id) || $id === '') return null;
        if (!preg_match(self::HEX, $id)) throw new RuntimeException('Şablon geçersiz.', 422);
        $q = $this->db->prepare('SELECT id,start_at,end_at,break_min FROM hr_shift_template WHERE id=? AND partner_id=? AND active=1');
        $q->execute([$id, $partner]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('Şablon bulunamadı.', 404);
        return $r;
    }

    /** Gün + saatler → yerel başlangıç/bitiş (bitiş başlangıçtan küçükse ertesi güne taşar). */
    private static function span(string $day, string $start, string $end): array
    {
        $s = $day.' '.$start.':00';
        $e = ($end <= $start ? self::addDays($day, 1) : $day).' '.$end.':00';
        $min = (int)((self::dbTime($e) - self::dbTime($s)) / 60);
        if ($min < 30 || $min > 16 * 60) throw new RuntimeException('Vardiya 30 dakika ile 16 saat arasında olmalı.', 422);
        return [$s, $e];
    }

    /** @return array{0:string,1:string,2:int,3:string} başlangıç, bitiş, mola, şablon */
    private function shiftSpec(string $partner, object $b, string $day): array
    {
        $tpl = $this->tpl($partner, $b->template ?? '');
        $start = $tpl ? $tpl['start_at'] : self::hm($b->start ?? null);
        $end = $tpl ? $tpl['end_at'] : self::hm($b->end ?? null);
        $break = $tpl && !isset($b->break) ? (int)$tpl['break_min'] : self::int($b->break ?? 0, 0, 240, 'Mola 0–240 dakika olmalı.');
        [$s, $e] = self::span($day, $start, $end);
        if ((int)((self::dbTime($e) - self::dbTime($s)) / 60) <= $break) throw new RuntimeException('Mola vardiya süresinden uzun olamaz.', 422);
        return [$s, $e, $break, $tpl ? $tpl['id'] : ''];
    }

    private function addShift(array $actor, array $m, string $s, string $e, int $break, string $tpl, string $note, ?string $req): string
    {
        (new StaffPlan($this->db))->available((string)$actor['partner_id'], $m['account'], $s, $e, 'shift');
        $id = $this->insertPlan($actor, $m, 'shift', 'approved', $s, $e);
        $this->db->prepare('INSERT INTO hr_plan_meta(plan_id,partner_id,break_min,template_id,note,decided_by,req) VALUES(?,?,?,?,?,?,?)')
            ->execute([$id, $actor['partner_id'], $break, $tpl, $note, self::who($actor), $req]);
        return $id;
    }

    private function shift(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $req = $this->req($b->req ?? null);
        if ($req) {
            $r = $this->db->prepare('SELECT plan_id FROM hr_plan_meta WHERE partner_id=? AND req=?');
            $r->execute([$partner, $req]);
            if ($id = $r->fetchColumn()) return ['id' => (string)$id, 'replayed' => true];
        }
        $m = $this->member($actor, $b->member ?? null);
        $day = self::day($b->day ?? null);
        if ($day < self::addDays(self::today($now), -60)) throw new RuntimeException('60 günden eski güne vardiya girilemez.', 422);
        [$s, $e, $break, $tpl] = $this->shiftSpec($partner, $b, $day);
        $id = $this->addShift($actor, $m, $s, $e, $break, $tpl, self::text($b->note ?? '', 240), $req);
        $this->audit($actor, 'shift.add');
        return ['id' => $id];
    }

    /** Bir personelin haftasını şablonla doldurur; izinli/çakışan/tatil günleri atlanır. */
    private function shiftWeek(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $m = $this->member($actor, $b->member ?? null);
        $week = self::monday(self::day($b->week ?? null));
        if ($week < self::monday(self::addDays(self::today($now), -7))) throw new RuntimeException('Geçmiş haftalar toplu doldurulamaz.', 422);
        $days = is_array($b->days ?? null) ? array_values(array_unique(array_filter(array_map('intval', $b->days), static fn($d) => $d >= 1 && $d <= 7))) : [];
        if (!$days) throw new RuntimeException('En az bir gün seçin.', 422);
        if (!is_string($b->template ?? null) || $b->template === '') throw new RuntimeException('Vardiya şablonu seçin.', 422);
        $made = 0; $skipped = [];
        foreach ($days as $d) {
            $day = self::addDays($week, $d - 1);
            if (self::isHoliday($day)) { $skipped[] = $day; continue; }
            [$s, $e, $break, $tpl] = $this->shiftSpec($partner, $b, $day);
            try { $this->addShift($actor, $m, $s, $e, $break, $tpl, '', null); $made++; }
            catch (RuntimeException $x) { if ($x->getCode() !== 409) throw $x; $skipped[] = $day; }
        }
        $this->audit($actor, 'shift.week');
        return ['created' => $made, 'skipped' => $skipped];
    }

    /** Önceki haftanın onaylı vardiyalarını bu haftaya kopyalar (yönetilen personel için); çakışanlar atlanır. */
    private function copyWeek(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $week = self::monday(self::day($b->week ?? null));
        if ($week < self::monday(self::today($now))) throw new RuntimeException('Yalnız bu hafta veya ileri haftalar için kopyalanabilir.', 422);
        $prev = self::addDays($week, -7);
        $scope = $this->members($partner, ($actor['role'] ?? '') === 'branch' ? (string)($actor['branch_id'] ?? '') : (is_string($b->branch ?? null) ? $b->branch : ''), true);
        if (!$scope) return ['created' => 0, 'skipped' => 0];
        $ids = array_keys($scope);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->db->prepare("SELECT p.member_id,p.starts,p.ends,m.break_min,m.template_id,m.note FROM clinic_staff_plan p LEFT JOIN hr_plan_meta m ON m.plan_id=p.id
            WHERE p.partner_id=? AND p.kind='shift' AND p.status='approved' AND p.starts>=? AND p.starts<? AND p.member_id IN ($in) ORDER BY p.starts LIMIT 1000");
        $q->execute([$partner, $prev.' 00:00:00', $week.' 00:00:00', ...$ids]);
        $made = 0; $skipped = 0;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $s = self::addDays(substr($r['starts'], 0, 10), 7).substr($r['starts'], 10);
            $e = self::addDays(substr($r['ends'], 0, 10), 7).substr($r['ends'], 10);
            if (self::isHoliday(substr($s, 0, 10))) { $skipped++; continue; }
            try { $this->addShift($actor, $scope[$r['member_id']], $s, $e, (int)($r['break_min'] ?? 0), (string)($r['template_id'] ?? ''), (string)($r['note'] ?? ''), null); $made++; }
            catch (RuntimeException $x) { if ($x->getCode() !== 409) throw $x; $skipped++; }
        }
        $this->audit($actor, 'shift.copy');
        return ['created' => $made, 'skipped' => $skipped];
    }

    private function profile(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $m = $this->member($actor, $b->member ?? null);
        if ($m['id'] === ($actor['membership_id'] ?? '') && ($actor['role'] ?? '') !== 'dealer') throw new RuntimeException('Kendi İK bilgilerinizi bayi yöneticisi düzenler.', 403);
        $hire = is_string($b->hire ?? null) && $b->hire !== '' ? self::day($b->hire, 'İşe başlama tarihi geçersiz.') : null;
        if ($hire && $hire > self::today($now)) throw new RuntimeException('İşe başlama tarihi ileri bir tarih olamaz.', 422);
        $weekly = self::int($b->weekly ?? 45, 1, 60, 'Haftalık çalışma süresi 1–60 saat olmalı.');
        $annual = ($b->annual ?? '') === '' || ($b->annual ?? null) === null ? null : self::int($b->annual, 0, 60, 'Yıllık izin günü 0–60 olmalı.');
        $carryRaw = is_scalar($b->carry ?? null) ? str_replace(',', '.', trim((string)$b->carry)) : '0';
        if ($carryRaw === '') $carryRaw = '0';
        if (!is_numeric($carryRaw) || (float)$carryRaw < 0 || (float)$carryRaw > 120 || fmod((float)$carryRaw * 2, 1) != 0) throw new RuntimeException('Devreden izin 0–120 gün (yarım gün adımlı) olmalı.', 422);
        $wd = is_array($b->workdays ?? null) ? array_values(array_unique(array_filter(array_map('intval', $b->workdays), static fn($d) => $d >= 1 && $d <= 7))) : [1, 2, 3, 4, 5, 6];
        sort($wd);
        if (!$wd) throw new RuntimeException('En az bir çalışma günü seçin.', 422);
        $this->db->prepare('INSERT INTO hr_profile(partner_id,member_id,hire_date,weekly_hours,annual_days,carry_days,workdays,updated_at) VALUES(?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE hire_date=VALUES(hire_date),weekly_hours=VALUES(weekly_hours),annual_days=VALUES(annual_days),carry_days=VALUES(carry_days),workdays=VALUES(workdays),updated_at=VALUES(updated_at)')
            ->execute([$actor['partner_id'], $m['id'], $hire, $weekly, $annual, (float)$carryRaw, implode(',', $wd), $now]);
        $this->audit($actor, 'profile');
        return ['member' => $m['id']];
    }

    private function clockIn(array $actor, object $b, int $now): array
    {
        $me = (string)($actor['membership_id'] ?? '');
        $all = $this->members((string)$actor['partner_id'], '', true);
        if (!isset($all[$me])) throw new RuntimeException('Mesai girişi yalnız personel ve şube yöneticileri içindir.', 403);
        $q = $this->db->prepare('SELECT id,in_at FROM hr_clock WHERE partner_id=? AND open_member=? FOR UPDATE');
        $q->execute([$actor['partner_id'], $me]);
        if ($r = $q->fetch(PDO::FETCH_ASSOC)) return ['id' => $r['id'], 'in' => (int)$r['in_at'], 'already' => true];
        $id = bin2hex(random_bytes(16));
        try {
            $this->db->prepare("INSERT INTO hr_clock(id,partner_id,member_id,branch_id,day,in_at,open_member,source,note) VALUES(?,?,?,?,?,?,?,'self',?)")
                ->execute([$id, $actor['partner_id'], $me, $all[$me]['branch'], self::today($now), $now, $me, self::text($b->note ?? '', 240)]);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) throw new RuntimeException('Mesainiz zaten başlamış. Sayfayı yenileyin.', 409);
            throw $e;
        }
        $this->audit($actor, 'clock.in');
        return ['id' => $id, 'in' => $now];
    }

    private function clockOut(array $actor, object $b, int $now): array
    {
        $me = (string)($actor['membership_id'] ?? '');
        $q = $this->db->prepare('SELECT id,in_at FROM hr_clock WHERE partner_id=? AND open_member=? FOR UPDATE');
        $q->execute([$actor['partner_id'], $me]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('Açık mesai kaydınız yok.', 409);
        $mins = (int)(($now - (int)$r['in_at']) / 60);
        $break = self::int($b->break ?? 0, 0, 240, 'Mola 0–240 dakika olmalı.');
        if ($break >= max(1, $mins)) $break = max(0, $mins - 1);
        $note = self::text($b->note ?? '', 240);
        if ($mins > 16 * 60 && mb_strlen($note) < 3) throw new RuntimeException('16 saatten uzun mesai için açıklama yazın (çıkış unutulduysa yöneticiniz düzeltir).', 422);
        $this->db->prepare('UPDATE hr_clock SET out_at=?,open_member=NULL,break_min=?,note=IF(?<>\'\',?,note) WHERE id=?')->execute([$now, $break, $note, $note, $r['id']]);
        $this->audit($actor, 'clock.out');
        return ['id' => $r['id'], 'minutes' => max(0, $mins - $break)];
    }

    private function clockEdit(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $partner = (string)$actor['partner_id'];
        $note = self::text($b->note ?? '', 240);
        if (mb_strlen($note) < 3) throw new RuntimeException('Düzeltme nedenini yazın.', 422);
        $id = is_string($b->id ?? null) && preg_match(self::HEX, $b->id) ? $b->id : '';
        $row = null;
        if ($id) {
            $q = $this->db->prepare('SELECT * FROM hr_clock WHERE id=? AND partner_id=? FOR UPDATE');
            $q->execute([$id, $partner]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Mesai kaydı bulunamadı.', 404);
            $b->member = $row['member_id'];
        }
        $m = $this->member($actor, $b->member ?? null);
        if ($m['id'] === ($actor['membership_id'] ?? '')) throw new RuntimeException('Kendi mesai kaydınızı düzeltemezsiniz.', 403);
        $in = self::localTs($b->in ?? null);
        $out = is_string($b->out ?? null) && $b->out !== '' ? self::localTs($b->out) : null;
        if ($in > $now + 300 || ($out !== null && $out > $now + 300)) throw new RuntimeException('İleri saatli mesai girilemez.', 422);
        if ($in < $now - 86400 * 62) throw new RuntimeException('62 günden eski mesai düzeltilemez.', 422);
        if ($out !== null && ($out <= $in || $out - $in > 20 * 3600)) throw new RuntimeException('Çıkış, girişten sonra ve en çok 20 saat içinde olmalı.', 422);
        $break = self::int($b->break ?? 0, 0, 240, 'Mola 0–240 dakika olmalı.');
        if ($out !== null && $break * 60 >= $out - $in) throw new RuntimeException('Mola mesai süresinden uzun olamaz.', 422);
        $ov = $this->db->prepare('SELECT 1 FROM hr_clock WHERE partner_id=? AND member_id=? AND id<>? AND in_at<? AND COALESCE(out_at,?)>? LIMIT 1 FOR UPDATE');
        $ov->execute([$partner, $m['id'], $id, $out ?? $now, $now, $in]);
        if ($ov->fetchColumn()) throw new RuntimeException('Bu aralık personelin başka bir mesai kaydıyla çakışıyor.', 409);
        $day = self::today($in);
        if ($row) {
            $hist = json_decode((string)($row['history'] ?? ''), true);
            $hist = is_array($hist) ? array_slice($hist, -9) : [];
            $hist[] = ['in' => (int)$row['in_at'], 'out' => $row['out_at'] === null ? null : (int)$row['out_at'], 'break' => (int)$row['break_min'], 'by' => self::who($actor), 'at' => $now, 'note' => $note];
            $this->db->prepare("UPDATE hr_clock SET day=?,in_at=?,out_at=?,open_member=?,break_min=?,source='manager',note=?,history=? WHERE id=?")
                ->execute([$day, $in, $out, $out === null ? $m['id'] : null, $break, $note, json_encode($hist, JSON_UNESCAPED_UNICODE), $id]);
        } else {
            if ($out === null) throw new RuntimeException('Yeni kayıt için çıkış saatini de girin.', 422);
            $id = bin2hex(random_bytes(16));
            $this->db->prepare("INSERT INTO hr_clock(id,partner_id,member_id,branch_id,day,in_at,out_at,break_min,source,note,history) VALUES(?,?,?,?,?,?,?,?,'manager',?,?)")
                ->execute([$id, $partner, $m['id'], $m['branch'], $day, $in, $out, $break, $note, json_encode([['by' => self::who($actor), 'at' => $now, 'note' => $note, 'created' => true]], JSON_UNESCAPED_UNICODE)]);
        }
        $this->audit($actor, 'clock.edit');
        return ['id' => $id];
    }

    private function clockDelete(array $actor, object $b, int $now): array
    {
        self::requireManager($actor);
        $id = is_string($b->id ?? null) && preg_match(self::HEX, $b->id) ? $b->id : throw new RuntimeException('Mesai kaydı seçin.', 422);
        if (mb_strlen(self::text($b->note ?? '', 240)) < 3) throw new RuntimeException('Silme nedenini yazın.', 422);
        $q = $this->db->prepare('SELECT member_id,in_at FROM hr_clock WHERE id=? AND partner_id=? FOR UPDATE');
        $q->execute([$id, $actor['partner_id']]);
        $r = $q->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Mesai kaydı bulunamadı.', 404);
        $this->member($actor, $r['member_id']);
        if ($r['member_id'] === ($actor['membership_id'] ?? '')) throw new RuntimeException('Kendi mesai kaydınızı silemezsiniz.', 403);
        if ((int)$r['in_at'] < $now - 86400 * 62) throw new RuntimeException('62 günden eski mesai silinemez.', 422);
        $this->db->prepare('DELETE FROM hr_clock WHERE id=?')->execute([$id]);
        $this->audit($actor, 'clock.delete');
        return ['id' => $id];
    }

    /** İzin aralığını okunur yazar: "12.01.2027 – 14.01.2027" veya yarım günde "12.01.2027 (yarım gün)". */
    private static function leaveRange(string $starts, string $ends): array
    {
        $from = substr($starts, 0, 10);
        $half = substr($starts, 11, 5) === '13:00' || substr($ends, 11, 5) === '13:00';
        $to = $half ? $from : (substr($ends, 11, 8) === '00:00:00' ? self::addDays(substr($ends, 0, 10), -1) : substr($ends, 0, 10));
        $f = static fn(string $d): string => substr($d, 8, 2).'.'.substr($d, 5, 2).'.'.substr($d, 0, 4);
        return [$from === $to || $to < $from ? $f($from) : $f($from).' – '.$f($to), $half];
    }

    /**
     * Sağ üst zil + telefon bildirimi (ClinicAlerts → AppHub):
     * - Bayi yöneticisi tüm şubelerin, şube yöneticisi yalnız kendi şubesinin onay bekleyen izin taleplerini görür; kişinin kendi
     *   talebi kendisine düşmez (kendi iznini onaylayamaz). Talep sonuçlanınca/iptal edilince uyarı kendiliğinden kalkar (auto).
     * - Personel (ve izin isteyen şube yöneticisi) talebi onaylanınca, reddedilince veya yöneticisi iptal edince bilgilendirilir.
     * Kimlik karşılaştırması hesap + bayi ile yapılır; telefon bildirimi görevinde üyelik numarası taşınmasa da doğru çalışır.
     */
    public function alerts(array $actor, int $now): array
    {
        $role = (string)($actor['role'] ?? '');
        $partner = (string)($actor['partner_id'] ?? '');
        $account = (string)($actor['account_id'] ?? '');
        if (!in_array($role, ['dealer', 'branch', 'staff'], true) || $partner === '' || $account === '' || !ClinicAccess::feature($actor, 'staffHr')) return [];
        $types = self::LEAVE_TYPES;
        $items = [];
        try {
            if (self::manager($actor)) {
                $team = $this->members($partner, $role === 'branch' ? (string)($actor['branch_id'] ?? '') : '');
                if ($role === 'branch' && (string)($actor['branch_id'] ?? '') === '') $team = [];
                $accounts = array_values(array_unique(array_filter(array_column($team, 'account'), static fn($a) => $a !== $account)));
                if ($accounts) {
                    // (partner_id, account_id, status, ends) dizini: yalnız ekibin bekleyen kayıtları okunur; vardiya geçmişi taranmaz.
                    $in = implode(',', array_fill(0, count($accounts), '?'));
                    $q = $this->db->prepare("SELECT p.id,p.member_id,p.starts,p.ends,UNIX_TIMESTAMP(p.updated_at) t,m.leave_type,m.days FROM clinic_staff_plan p
                        LEFT JOIN hr_plan_meta m ON m.plan_id=p.id WHERE p.partner_id=? AND p.account_id IN ($in) AND p.status='pending' AND p.kind='leave' AND p.ends>?
                        ORDER BY p.starts,p.id LIMIT 200");
                    $q->execute([$partner, ...$accounts, (new DateTimeImmutable('@'.($now - 30 * 86400)))->setTimezone(self::tz())->format('Y-m-d H:i:s')]);
                    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        if (!isset($team[$r['member_id']]) || count($items) >= 20) continue;
                        [$range, $half] = self::leaveRange((string)$r['starts'], (string)$r['ends']);
                        $type = $types[$r['leave_type'] ?? ''] ?? 'İzin talebi';
                        $days = rtrim(rtrim(number_format((float)$r['days'], 1, '.', ''), '0'), '.');
                        $items[] = ['key' => 'leave:'.$r['id'], 'kind' => 'leave', 'tone' => 'warn', 'title' => 'Yeni izin talebi',
                            'body' => $team[$r['member_id']]['name'].' · '.$type.' · '.$range.($half ? ' (yarım gün)' : '').' · '.$days.' gün',
                            'bodyParts' => [$team[$r['member_id']]['name'], $type, $range, $half ? 'yarım gün' : [$days, 'gün']],
                            'href' => '#insan-kaynaklari', 'time' => (int)$r['t'] ?: $now, 'auto' => true];
                    }
                }
            }
            if ($role !== 'dealer') {
                $q = $this->db->prepare("SELECT p.id,p.status,p.starts,p.ends,UNIX_TIMESTAMP(p.updated_at) t,m.leave_type,m.decision FROM clinic_staff_plan p
                    LEFT JOIN hr_plan_meta m ON m.plan_id=p.id WHERE p.partner_id=? AND p.account_id=? AND p.kind='leave' AND p.status IN ('approved','declined','cancelled')
                    AND p.changed_by<>? AND p.changed_by<>'' AND p.updated_at>FROM_UNIXTIME(?) ORDER BY p.updated_at DESC,p.id DESC LIMIT 10");
                $q->execute([$partner, $account, $account, $now - 14 * 86400]);
                $title = ['approved' => 'İzin talebiniz onaylandı', 'declined' => 'İzin talebiniz reddedildi', 'cancelled' => 'İzniniz yöneticiniz tarafından iptal edildi'];
                $tone = ['approved' => 'ok', 'declined' => 'danger', 'cancelled' => 'warn'];
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    [$range, $half] = self::leaveRange((string)$r['starts'], (string)$r['ends']);
                    $type = $types[$r['leave_type'] ?? ''] ?? 'İzin talebi';
                    $note = $r['status'] === 'cancelled' ? '' : trim((string)($r['decision'] ?? ''));
                    $items[] = ['key' => 'leave:res:'.$r['id'].':'.$r['status'], 'kind' => 'leave', 'tone' => $tone[$r['status']], 'title' => $title[$r['status']],
                        'body' => $type.' · '.$range.($half ? ' (yarım gün)' : '').($note !== '' ? ' · '.$note : ''),
                        'bodyParts' => array_values(array_filter([$type, $range, $half ? 'yarım gün' : '', $note], static fn($x) => $x !== '')),
                        'href' => '#insan-kaynaklari', 'time' => (int)$r['t'] ?: $now, 'auto' => false];
                }
            }
        } catch (\PDOException) { return $items; }
        return $items;
    }
}
