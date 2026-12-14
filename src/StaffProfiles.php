<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Ekip profilleri ve ödüller (personel + şube yöneticisi + bayi yöneticisi).
 * - Profil: fotoğraf, unvan, uzmanlık, kısa biyografi (web sitesinde yayınlanır), detaylı biyografi ve hobiler (yalnız ekip içi),
 *   tam doğum tarihi (zorunlu). Profil kişi (hesap) başınadır; aynı kişi iki şubede çalışsa da tek profili vardır.
 * - Yalnız bayi yöneticisi: başkasının profilini düzeltir, fotoğraf ekler/kaldırır, profili siler, web sitesinde yayınlar.
 *   Herkes kendi profilini doldurabilir (yayın kararı bayi yöneticisinindir).
 * - Sıralama: İşletme Analizi'nin personel hesabı (satış ve kâr) kullanılır; ay kapanınca ilk üçe puan verilir, puan
 *   bayinin belirlediği TL değeriyle ekstra kazanca çevrilir ve yıl toplamı yıl sonu hediyelerinin temelidir.
 *   Bir ay yalnız bir kez kapanır (aynı anda iki istek gelse de): staff_period_close satırı kilit görevi görür.
 * - Doğum günü: bir gün önce bayi yöneticilerine kısa mesaj ("Yarın Ayşe Yılmaz doğum günü") ve panel bildirimi.
 */
final class StaffProfiles
{
    public const PHOTO_BYTES = 3_000_000;
    private const ROLES = ['dealer', 'branch', 'staff'];
    private const DEFAULT_RULES = ['profit' => [100, 60, 30], 'sales' => [100, 60, 30], 'pointValue' => 0, 'gifts' => [], 'scope' => 'all', 'exclude' => [], 'aliases' => [], 'gone' => []];
    public const SCOPES = ['all', 'branch', 'both'];

    /** Son genel sıralamada hiçbir ekip üyesiyle eşleşmeyen satış adları (yalnız yöneticiye gösterilir). */
    private array $unmatched = [];

    public function __construct(private readonly PDO $db) {}

    public static function ensure(PDO $db): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $db->exec("CREATE TABLE IF NOT EXISTS staff_profile (partner_id VARCHAR(80) NOT NULL, account_id VARCHAR(80) NOT NULL,
            display_name VARCHAR(120) NOT NULL DEFAULT '', title VARCHAR(80) NOT NULL DEFAULT '', specialty VARCHAR(120) NOT NULL DEFAULT '',
            birth_date DATE NULL, birth_md CHAR(5) NOT NULL DEFAULT '', bio_short VARCHAR(400) NOT NULL DEFAULT '', bio TEXT NULL,
            hobbies VARCHAR(400) NOT NULL DEFAULT '', photo CHAR(32) NULL, photo_mime VARCHAR(20) NOT NULL DEFAULT '', photo_blob MEDIUMBLOB NULL,
            published TINYINT NOT NULL DEFAULT 0, position INT NOT NULL DEFAULT 0, updated_at INT UNSIGNED NOT NULL, updated_by VARCHAR(160) NOT NULL DEFAULT '',
            PRIMARY KEY (partner_id, account_id), UNIQUE KEY staff_photo (photo), KEY staff_birthday (partner_id, birth_md), KEY staff_published (partner_id, published, position)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS staff_reward_rule (partner_id VARCHAR(80) NOT NULL PRIMARY KEY, rules TEXT NOT NULL,
            updated_at INT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS staff_period_close (partner_id VARCHAR(80) NOT NULL, period CHAR(7) NOT NULL, closed_at INT UNSIGNED NOT NULL,
            rules TEXT NOT NULL, PRIMARY KEY (partner_id, period)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS staff_points (partner_id VARCHAR(80) NOT NULL, period CHAR(7) NOT NULL, account_id VARCHAR(80) NOT NULL,
            name VARCHAR(160) NOT NULL, revenue BIGINT NOT NULL DEFAULT 0, profit BIGINT NOT NULL DEFAULT 0, sales INT NOT NULL DEFAULT 0,
            rank_profit TINYINT NOT NULL DEFAULT 0, rank_sales TINYINT NOT NULL DEFAULT 0, points INT NOT NULL DEFAULT 0, bonus BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (partner_id, period, account_id), KEY staff_points_year (partner_id, account_id, period)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Şube içi sıralama (kapanan ay): şubeler ayrı ayrı; ortak veri kullanan şubeler tek grup (group_id = veri şubesi).
        $db->exec("CREATE TABLE IF NOT EXISTS staff_points_branch (partner_id VARCHAR(80) NOT NULL, period CHAR(7) NOT NULL, group_id VARCHAR(80) NOT NULL,
            account_id VARCHAR(80) NOT NULL, group_name VARCHAR(200) NOT NULL DEFAULT '', name VARCHAR(160) NOT NULL, revenue BIGINT NOT NULL DEFAULT 0,
            profit BIGINT NOT NULL DEFAULT 0, sales INT NOT NULL DEFAULT 0, rank_profit TINYINT NOT NULL DEFAULT 0, rank_sales TINYINT NOT NULL DEFAULT 0,
            points INT NOT NULL DEFAULT 0, PRIMARY KEY (partner_id, period, group_id, account_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Satış formundaki personel kartı için bu ayın sıralama önbelleği (bayi başına tek satır, 5 dk).
        $db->exec("CREATE TABLE IF NOT EXISTS staff_card_cache (partner_id VARCHAR(80) NOT NULL PRIMARY KEY, period CHAR(7) NOT NULL,
            data MEDIUMTEXT NOT NULL, built_at INT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS staff_birthday_notice (partner_id VARCHAR(80) NOT NULL, account_id VARCHAR(80) NOT NULL, year SMALLINT NOT NULL,
            sent_at INT UNSIGNED NOT NULL, channels VARCHAR(40) NOT NULL DEFAULT '', PRIMARY KEY (partner_id, account_id, year)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // ---------------------------------------------------------------- fotoğraf dosyaları (web'e kapalı storage/)
    public static function dir(): string
    {
        return rtrim((string)(getenv('VETNET_STORAGE') ?: dirname(__DIR__).'/storage'), '/').'/staff-photos';
    }
    private static function path(string $id): string { return self::dir().'/'.substr($id, 0, 2).'/'.$id.'.img'; }
    private static function writeFile(string $id, string $bytes): bool
    {
        $dir = dirname(self::path($id));
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
        if (!is_file(self::dir().'/.htaccess')) @file_put_contents(self::dir().'/.htaccess', "Require all denied\nDeny from all\n");
        $tmp = $dir.'/.'.$id.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes)) { @unlink($tmp); return false; }
        @chmod($tmp, 0640);
        if (!@rename($tmp, self::path($id))) { @unlink($tmp); return false; }
        return true;
    }
    private static function removeFile(?string $id): void
    {
        if ($id !== null && preg_match('/\A[a-f0-9]{32}\z/', $id)) @unlink(self::path($id));
    }

    // ---------------------------------------------------------------- yardımcılar
    private static function team(array $actor): bool
    {
        return in_array($actor['role'] ?? '', self::ROLES, true) && ($actor['partner_id'] ?? '') !== '' && ($actor['account_id'] ?? '') !== '';
    }
    private static function manager(array $actor): bool { return ($actor['role'] ?? '') === 'dealer'; }
    private static function clean(mixed $v, int $max, string $label, bool $multiline = false): string
    {
        if ($v !== null && !is_string($v)) throw new RuntimeException($label.' geçersiz.', 422);
        $v = trim((string)$v);
        $v = $multiline ? preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', $v)) : preg_replace('/\s+/u', ' ', $v);
        if (mb_strlen((string)$v) > $max) throw new RuntimeException($label.' en fazla '.$max.' karakter olabilir.', 422);
        return (string)$v;
    }
    public static function tz(): \DateTimeZone { return new \DateTimeZone('Europe/Istanbul'); }
    public static function period(int $now, int $shift = 0): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->modify('first day of this month')->modify(($shift >= 0 ? '+' : '').$shift.' month')->format('Y-m');
    }

    /** Bayinin etkin ekip üyeleri, kişi (hesap) başına tek satır. @return array<string,array{account:string,name:string,roles:list<string>,branches:list<string>}> */
    private function members(string $partner): array
    {
        $q = $this->db->prepare("SELECT account_id,name,role,branch_id FROM identity_membership WHERE partner_id=? AND status IN ('active','pending') AND role IN ('dealer','branch','staff') ORDER BY FIELD(role,'dealer','branch','staff'),name");
        $q->execute([$partner]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $a = (string)$m['account_id'];
            $out[$a] ??= ['account' => $a, 'name' => trim((string)$m['name']), 'roles' => [], 'branches' => []];
            if ($out[$a]['name'] === '' && trim((string)$m['name']) !== '') $out[$a]['name'] = trim((string)$m['name']);
            if (!in_array($m['role'], $out[$a]['roles'], true)) $out[$a]['roles'][] = $m['role'];
            if ($m['branch_id'] !== '' && !in_array($m['branch_id'], $out[$a]['branches'], true)) $out[$a]['branches'][] = $m['branch_id'];
        }
        return $out;
    }

    /**
     * Satıştaki "Personel / hekim" adı ile hesap adını eşleştirmek için sadeleştirme: Türkçe büyük/küçük harf (İ/I), fazla boşluk,
     * unvan ön ekleri (Dr., Vet. Hek., Uzm. ...) ve sondaki "(Şube)" eki yok sayılır.
     */
    public static function norm(string $name): string
    {
        $n = str_replace(['İ', 'I', "\u{0307}"], ['i', 'ı', ''], trim($name));
        $n = mb_strtolower($n, 'UTF-8');
        $n = preg_replace('/\s*\([^)]*\)\s*$/u', '', $n) ?? $n;
        $n = preg_replace('/[.,]/u', ' ', $n) ?? $n;
        $n = preg_replace('/\s+/u', ' ', trim($n)) ?? $n;
        $n = preg_replace('/^(?:(?:prof|doç|doc|dr|uzm|vet|hek|vhkr|vhk|veteriner hekim|hekim|teknisyen|sağlık teknikeri)\s+)+/u', '', $n) ?? $n;
        return trim($n);
    }

    /**
     * Silinen personelin ekip izini tamamen kaldırır: profil, fotoğraf, puan geçmişi, şube puanları ve kart önbelleği.
     * Hesabın bu bayide hâlâ bir üyeliği varsa (başka şube) hiçbir şey silinmez.
     */
    public static function purgeAccount(PDO $db, string $partner, string $account, string $name = ''): void
    {
        if ($partner === '' || $account === '') return;
        self::ensure($db);
        $left = $db->prepare("SELECT 1 FROM identity_membership WHERE partner_id=? AND account_id=? AND role IN ('dealer','branch','staff') LIMIT 1");
        $left->execute([$partner, $account]);
        if ($left->fetchColumn()) return;
        // Silinen kişinin bilinen adları: eski satışlarda yazan ad raporlarda "eşleşmeyen ad" ya da ayrı satır olarak da görünmesin.
        $names = [$name];
        $n = $db->prepare('SELECT display_name FROM staff_profile WHERE partner_id=? AND account_id=? UNION SELECT DISTINCT name FROM staff_points WHERE partner_id=? AND account_id=?');
        $n->execute([$partner, $account, $partner, $account]);
        foreach ($n->fetchAll(PDO::FETCH_COLUMN) as $x) $names[] = (string)$x;
        $ph = $db->prepare('SELECT photo FROM staff_profile WHERE partner_id=? AND account_id=?');
        $ph->execute([$partner, $account]);
        $photo = $ph->fetchColumn();
        foreach (['staff_profile', 'staff_points', 'staff_points_branch'] as $t) $db->prepare("DELETE FROM $t WHERE partner_id=? AND account_id=?")->execute([$partner, $account]);
        $db->prepare('DELETE FROM staff_card_cache WHERE partner_id=?')->execute([$partner]);
        if (is_string($photo) && $photo !== '') self::removeFile($photo);
        // Katılım dışı listesi ve elle eşleştirmelerden de çıkar.
        $r = $db->prepare('SELECT rules FROM staff_reward_rule WHERE partner_id=?');
        $r->execute([$partner]);
        $rules = json_decode((string)($r->fetchColumn() ?: ''), true);
        if (is_array($rules)) {
            $rules['exclude'] = array_values(array_filter((array)($rules['exclude'] ?? []), static fn($a) => $a !== $account));
            $rules['aliases'] = array_filter((array)($rules['aliases'] ?? []), static fn($a) => $a !== $account);
        } else $rules = [];
        $gone = array_values(array_filter((array)($rules['gone'] ?? []), 'is_string'));
        foreach ($names as $x) { $k = self::norm($x); if ($k !== '' && mb_strlen($k) <= 160 && !in_array($k, $gone, true)) $gone[] = $k; }
        $rules['gone'] = array_slice($gone, -500);
        $db->prepare('INSERT INTO staff_reward_rule(partner_id,rules,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE rules=VALUES(rules)')
            ->execute([$partner, json_encode($rules, JSON_UNESCAPED_UNICODE), time()]);
    }

    /**
     * Raporlarda gösterilmeyecek personel adları (sadeleştirilmiş): devre dışı bırakılmış (başka etkin/davetli üyeliği olmayan) ve silinmiş personel.
     * Bugün ekipte aynı adla etkin/davetli biri varsa o ad gizlenmez.
     * @return array{hidden:list<string>,invited:list<string>}
     */
    public static function hiddenNames(PDO $db, string $partner): array
    {
        self::ensure($db);
        $q = $db->prepare("SELECT m.name,m.status,p.display_name FROM identity_membership m LEFT JOIN staff_profile p ON p.partner_id=m.partner_id AND p.account_id=m.account_id
            WHERE m.partner_id=? AND m.role IN ('dealer','branch','staff')");
        $q->execute([$partner]);
        $live = []; $off = []; $invited = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $keys = array_filter([self::norm((string)$m['name']), self::norm((string)($m['display_name'] ?? ''))]);
            foreach ($keys as $k) { if ($m['status'] === 'revoked') $off[$k] = true; else $live[$k] = true; }
            if ($m['status'] === 'pending' && trim((string)$m['name']) !== '') $invited[trim((string)$m['name'])] = true;
        }
        $r = $db->prepare('SELECT rules FROM staff_reward_rule WHERE partner_id=?');
        $r->execute([$partner]);
        $rules = json_decode((string)($r->fetchColumn() ?: ''), true);
        foreach ((array)(is_array($rules) ? ($rules['gone'] ?? []) : []) as $k) if (is_string($k) && $k !== '') $off[$k] = true;
        return ['hidden' => array_values(array_diff(array_keys($off), array_keys($live))), 'invited' => array_keys($invited)];
    }

    /** Daha önce silinmiş (artık hiç üyeliği olmayan) personelden kalan profil/puan kayıtlarını temizler. */
    private function purgeOrphans(string $partner): void
    {
        $q = $this->db->prepare("SELECT DISTINCT x.account_id FROM (SELECT account_id FROM staff_profile WHERE partner_id=? UNION SELECT account_id FROM staff_points WHERE partner_id=?) x
            WHERE NOT EXISTS (SELECT 1 FROM identity_membership m WHERE m.partner_id=? AND m.account_id=x.account_id AND m.role IN ('dealer','branch','staff'))");
        $q->execute([$partner, $partner, $partner]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $a) self::purgeAccount($this->db, $partner, (string)$a);
    }

    public function rules(string $partner): array
    {
        self::ensure($this->db);
        $q = $this->db->prepare('SELECT rules FROM staff_reward_rule WHERE partner_id=?');
        $q->execute([$partner]);
        $r = json_decode((string)($q->fetchColumn() ?: '{}'), true);
        return self::normalizeRules(is_array($r) ? $r : []);
    }
    private static function normalizeRules(array $r): array
    {
        $out = self::DEFAULT_RULES;
        foreach (['profit', 'sales'] as $k) if (isset($r[$k]) && is_array($r[$k])) {
            $out[$k] = [];
            foreach (array_slice(array_values($r[$k]), 0, 3) as $p) $out[$k][] = max(0, min(100000, (int)$p));
            while (count($out[$k]) < 3) $out[$k][] = 0;
        }
        if (isset($r['pointValue'])) $out['pointValue'] = max(0, min(100000, round((float)$r['pointValue'], 2)));
        if (isset($r['gifts']) && is_array($r['gifts'])) {
            $gifts = [];
            foreach (array_slice($r['gifts'], 0, 8) as $g) {
                if (!is_array($g)) continue;
                $text = trim(preg_replace('/\s+/u', ' ', (string)($g['gift'] ?? '')));
                $pts = max(0, min(10000000, (int)($g['points'] ?? 0)));
                if ($text === '' || $pts <= 0) continue;
                $gifts[] = ['points' => $pts, 'gift' => mb_substr($text, 0, 120)];
            }
            usort($gifts, static fn($a, $b) => $a['points'] <=> $b['points']);
            $out['gifts'] = $gifts;
        }
        if (isset($r['scope']) && in_array($r['scope'], self::SCOPES, true)) $out['scope'] = $r['scope'];
        // Sıralama ve puana katılmayan ekip üyeleri (hesap kimliği). Yeni üyeler varsayılan olarak katılır.
        if (isset($r['exclude']) && is_array($r['exclude'])) {
            $ex = [];
            foreach (array_slice(array_values($r['exclude']), 0, 500) as $a) if (is_string($a) && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $a)) $ex[$a] = true;
            $out['exclude'] = array_keys($ex);
        }
        // Elle eşleştirme: satışta farklı yazılmış ad (sadeleştirilmiş) → ekip üyesi hesabı.
        if (isset($r['aliases']) && is_array($r['aliases'])) {
            $al = [];
            foreach (array_slice($r['aliases'], 0, 300, true) as $k => $a) {
                $k = self::norm((string)$k);
                if ($k !== '' && mb_strlen($k) <= 160 && is_string($a) && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $a)) $al[$k] = $a;
            }
            $out['aliases'] = $al;
        }
        // Silinmiş personelin adları (sadeleştirilmiş); raporlarda gizlenir.
        if (isset($r['gone']) && is_array($r['gone'])) {
            $g = [];
            foreach (array_slice(array_values($r['gone']), -500) as $k) if (is_string($k) && $k !== '' && mb_strlen($k) <= 160) $g[$k] = true;
            $out['gone'] = array_keys($g);
        }
        return $out;
    }

    // ---------------------------------------------------------------- liste / pano
    public function overview(array $actor, int $now): array
    {
        if (!self::team($actor)) throw new RuntimeException('Ekip profilleri yalnız klinik ekibine açıktır.', 403);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $manager = self::manager($actor);
        if ($manager) { $this->purgeOrphans($partner); $this->closeDue($partner, $now); }
        $members = $this->members($partner);
        $q = $this->db->prepare('SELECT account_id,display_name,title,specialty,birth_date,bio_short,bio,hobbies,photo,published,position,updated_at,updated_by FROM staff_profile WHERE partner_id=?');
        $q->execute([$partner]);
        $profiles = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) $profiles[(string)$p['account_id']] = $p;
        $me = (string)$actor['account_id'];
        $tomorrow = (new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->modify('+1 day');
        $list = [];
        $excluded = array_flip($this->rules($partner)['exclude']);
        foreach ($members as $a => $m) {
            // Ekip sayfası (profiller, sıralama, ödüller) yalnız bayi yöneticisine açıktır; diğer üyeler yalnız kendi profilini görür.
            if (!$manager && $a !== $me) continue;
            $p = $profiles[$a] ?? null;
            $self = $a === $me;
            $row = ['account' => $a, 'name' => ($p['display_name'] ?? '') ?: $m['name'], 'memberName' => $m['name'], 'roles' => $m['roles'],
                'branches' => $m['branches'], 'self' => $self, 'hasProfile' => (bool)$p,
                'title' => (string)($p['title'] ?? ''), 'specialty' => (string)($p['specialty'] ?? ''), 'bioShort' => (string)($p['bio_short'] ?? ''),
                'bio' => (string)($p['bio'] ?? ''), 'hobbies' => (string)($p['hobbies'] ?? ''),
                'photo' => $p && $p['photo'] ? (string)$p['photo'] : '', 'published' => (bool)($p['published'] ?? false),
                'position' => (int)($p['position'] ?? 0), 'updatedAt' => (int)($p['updated_at'] ?? 0), 'included' => !isset($excluded[$a])];
            // Doğum tarihinin yılı yalnız kişinin kendisine ve bayi yöneticisine görünür; ekip gün/ayı görür.
            $bd = (string)($p['birth_date'] ?? '');
            $row['birthday'] = $bd === '' ? '' : (($self || $manager) ? $bd : substr($bd, 5));
            $row['birthdayTomorrow'] = $bd !== '' && self::matchesDay(substr($bd, 5), $tomorrow);
            $list[] = $row;
        }
        usort($list, static fn($x, $y) => [$y['self'], $x['position'], $x['name']] <=> [$x['self'], $y['position'], $y['name']]);
        if (!$manager) return ['canManage' => false, 'me' => $me, 'members' => $list, 'rules' => null, 'board' => null];
        return ['canManage' => $manager, 'me' => $me, 'members' => $list, 'rules' => array_diff_key($this->rules($partner), ['gone' => true]), 'board' => $this->board($actor, $members, $now)];
    }

    /**
     * Satış formu personel kartı: ekip üyesinin adı, unvanı, kısa yazısı, fotoğrafı, bu ayki satış adedi ve ay sıralaması (1./2./3.).
     * Tüm ekibe açıktır (motivasyon); doğum tarihi, hobiler, uzun yazı ve para tutarları verilmez — tutarlar yalnız bayi yöneticisine.
     * Sıralama Prim Raporu ile aynı hesaptır; bayi başına 5 dakika önbelleklenir.
     */
    public function cards(array $actor, int $now): array
    {
        if (!self::team($actor)) throw new RuntimeException('Ekip kartları yalnız klinik ekibine açıktır.', 403);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $manager = self::manager($actor);
        $period = self::period($now);
        $q = $this->db->prepare('SELECT period,data,built_at FROM staff_card_cache WHERE partner_id=?');
        $q->execute([$partner]);
        $c = $q->fetch(PDO::FETCH_ASSOC);
        $rank = null;
        if ($c && $c['period'] === $period && (int)$c['built_at'] > $now - 300 && (int)$c['built_at'] <= $now) $rank = json_decode((string)$c['data'], true);
        $members = $this->members($partner);
        if (!is_array($rank)) {
            $rank = [];
            try {
                $calc = $this->compute($partner, $period, $members, $now, $this->rules($partner));
                $place = 0;
                foreach ($calc['all'] as $r) {
                    $p = ((int)$r['points'] > 0 || (int)$r['sales'] > 0) ? ++$place : 0;
                    $rank[(string)$r['account']] = ['place' => $p, 'points' => (int)$r['points'], 'sales' => (int)$r['sales'], 'pendingCount' => (int)($r['pendingCount'] ?? 0), 'pending' => (int)($r['pending'] ?? 0),
                        'rankSales' => (int)$r['rankSales'], 'rankProfit' => (int)$r['rankProfit'], 'revenue' => (int)$r['revenue'], 'profit' => (int)$r['profit']];
                }
                $this->db->prepare('INSERT INTO staff_card_cache(partner_id,period,data,built_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE period=VALUES(period),data=VALUES(data),built_at=VALUES(built_at)')
                    ->execute([$partner, $period, json_encode($rank, JSON_UNESCAPED_UNICODE), $now]);
            } catch (\Throwable $e) { error_log('VetZimo staff cards: '.get_class($e)); }
        }
        $q = $this->db->prepare('SELECT account_id,display_name,title,specialty,bio_short,photo FROM staff_profile WHERE partner_id=?');
        $q->execute([$partner]);
        $profiles = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) $profiles[(string)$p['account_id']] = $p;
        $out = [];
        foreach ($members as $a => $m) {
            $p = $profiles[$a] ?? [];
            $r = $rank[$a] ?? [];
            $row = ['name' => $m['name'], 'displayName' => (string)($p['display_name'] ?? ''), 'title' => (string)($p['title'] ?? ''),
                'specialty' => (string)($p['specialty'] ?? ''), 'bioShort' => (string)($p['bio_short'] ?? ''), 'photo' => (string)($p['photo'] ?? ''),
                'manager' => in_array('dealer', $m['roles'], true), 'self' => $a === (string)$actor['account_id'],
                'place' => (int)($r['place'] ?? 0), 'sales' => (int)($r['sales'] ?? 0), 'points' => (int)($r['points'] ?? 0),
                'rankSales' => (int)($r['rankSales'] ?? 0), 'rankProfit' => (int)($r['rankProfit'] ?? 0), 'pendingCount' => (int)($r['pendingCount'] ?? 0)];
            // Tahsil bekleyen tutar: yönetici ve kişinin kendisi görür.
            if ($manager || $row['self']) $row['pending'] = (int)($r['pending'] ?? 0);
            if ($manager) { $row['revenue'] = (int)($r['revenue'] ?? 0); $row['profit'] = (int)($r['profit'] ?? 0); }
            $out[] = $row;
        }
        return ['period' => $period, 'ranked' => count(array_filter($out, static fn($x) => $x['place'] > 0)), 'members' => $out];
    }

    /** Doğum günü eşleşmesi: 29 Şubat doğumlular artık yıl olmayan yıllarda 28 Şubat'ın ertesinde (1 Mart) kutlanır. */
    public static function matchesDay(string $md, \DateTimeImmutable $day): bool
    {
        if ($md === $day->format('m-d')) return true;
        return $md === '02-29' && $day->format('m-d') === '03-01' && !$day->format('L');
    }

    /** Bu ay canlı sıralama + son kapanan ay + yıl toplamları. Tutarlar yalnız bayi yöneticisine gösterilir. */
    private function board(array $actor, array $members, int $now): array
    {
        $partner = (string)$actor['partner_id'];
        $manager = self::manager($actor);
        $period = self::period($now);
        $rules = $this->rules($partner);
        $calc = ['all' => [], 'groups' => [], 'scope' => 'all'];
        try { $calc = $this->compute($partner, $period, $members, $now, $rules); } catch (\Throwable $e) { error_log('VetZimo staff ranking: '.get_class($e)); }
        $live = $calc['all'];
        $last = self::period($now, -1);
        $q = $this->db->prepare('SELECT account_id,name,revenue,profit,sales,rank_profit,rank_sales,points,bonus FROM staff_points WHERE partner_id=? AND period=? ORDER BY points DESC, profit DESC');
        $q->execute([$partner, $last]);
        // Devre dışı bırakılan / silinen personel kesinleşen tablolarda görünmez; katılan her üye 0 ile de olsa listelenir.
        $inc = array_diff_key($members, array_flip($rules['exclude'] ?? []));
        $fill = static function (array $rows) use ($inc): array {
            $rows = array_values(array_filter($rows, static fn($r) => isset($inc[(string)$r['account_id']])));
            $seen = array_flip(array_map(static fn($r) => (string)$r['account_id'], $rows));
            foreach ($inc as $a => $m) if (!isset($seen[$a])) $rows[] = ['account_id' => $a, 'name' => $m['name'], 'revenue' => 0, 'profit' => 0, 'sales' => 0, 'rank_profit' => 0, 'rank_sales' => 0, 'points' => 0, 'bonus' => 0, 'months' => 0];
            foreach ($rows as &$r) if (isset($inc[(string)$r['account_id']])) $r['name'] = $inc[(string)$r['account_id']]['name'];
            unset($r);
            return $rows;
        };
        $closed = $fill($q->fetchAll(PDO::FETCH_ASSOC));
        $c = $this->db->prepare('SELECT closed_at FROM staff_period_close WHERE partner_id=? AND period=?');
        $c->execute([$partner, $last]);
        $closedAt = (int)$c->fetchColumn();
        $year = substr($period, 0, 4);
        $y = $this->db->prepare("SELECT account_id,MAX(name) AS name,SUM(points) AS points,SUM(bonus) AS bonus,COUNT(*) AS months FROM staff_points WHERE partner_id=? AND period LIKE ? GROUP BY account_id ORDER BY points DESC");
        $y->execute([$partner, $year.'-%']);
        $yearRows = $fill($y->fetchAll(PDO::FETCH_ASSOC));
        $strip = static function (array $r) use ($manager): array {
            $out = ['account' => (string)($r['account_id'] ?? $r['account'] ?? ''), 'name' => (string)$r['name'], 'points' => (int)($r['points'] ?? 0),
                'rankProfit' => (int)($r['rank_profit'] ?? $r['rankProfit'] ?? 0), 'rankSales' => (int)($r['rank_sales'] ?? $r['rankSales'] ?? 0)];
            if (isset($r['months'])) $out['months'] = (int)$r['months'];
            if (isset($r['pendingCount'])) $out['pendingCount'] = (int)$r['pendingCount'];
            if ($manager && isset($r['pending'])) $out['pending'] = (int)$r['pending'];
            if (isset($r['pointsAll'])) { $out['pointsAll'] = (int)$r['pointsAll']; $out['pointsBranch'] = (int)$r['pointsBranch']; }
            if ($manager) foreach (['revenue', 'profit', 'sales', 'bonus'] as $k) if (isset($r[$k])) $out[$k] = (int)$r[$k];
            return $out;
        };
        $gifts = $rules['gifts'];
        $yearOut = array_map(static function ($r) use ($strip, $gifts) {
            $row = $strip($r); $row['gift'] = '';
            foreach ($gifts as $g) if ($row['points'] >= $g['points']) $row['gift'] = $g['gift'];
            return $row;
        }, $yearRows);
        $groupsOut = static fn(array $groups) => array_map(static fn($g) => ['id' => $g['id'], 'name' => $g['name'], 'rows' => array_map($strip, $g['rows'])], $groups);
        $b = $this->db->prepare('SELECT group_id,group_name,account_id,name,revenue,profit,sales,rank_profit,rank_sales,points FROM staff_points_branch WHERE partner_id=? AND period=? ORDER BY group_name, points DESC, profit DESC');
        $b->execute([$partner, $last]);
        $lastGroups = [];
        foreach ($b->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $lastGroups[$r['group_id']] ??= ['id' => (string)$r['group_id'], 'name' => (string)$r['group_name'], 'rows' => []];
            if (isset($members[(string)$r['account_id']])) $lastGroups[$r['group_id']]['rows'][] = $r;
        }
        return ['period' => $period, 'scope' => $calc['scope'], 'live' => array_map($strip, $live), 'groups' => $groupsOut($calc['groups']),
            'last' => ['period' => $last, 'closedAt' => $closedAt, 'rows' => array_map($strip, $closed), 'groups' => $groupsOut(array_values($lastGroups))],
            'year' => ['year' => $year, 'rows' => $yearOut],
            'unmatched' => $manager ? $this->unmatched : []];
    }

    /** Ayın personel satış/kâr toplamları (İşletme Analizi ile aynı hesap; tüm şubeler). @return list<array> */
    private function ranking(string $partner, string $period, array $members, int $now, string $branch = ''): array
    {
        $from = $period.'-01';
        $to = (new \DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
        $today = (new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->format('Y-m-d');
        if ($from > $today) return [];
        if ($to > $today) $to = $today;
        $system = ['partner_id' => $partner, 'role' => 'dealer', 'branch_id' => '', 'modules' => '{}', 'membership_id' => '', 'account_id' => '', 'name' => ''];
        $report = (new BusinessReport($this->db))->build($system, $from, $to, $branch);
        // Ad eşleştirme: hesap adı, profildeki görünen ad ve yöneticinin elle eşleştirdiği satış adları (sadeleştirilmiş).
        $byName = [];
        foreach ($members as $a => $m) { $k = self::norm($m['name']); if ($k !== '') $byName[$k] ??= $a; }
        if ($members) {
            $q = $this->db->prepare("SELECT account_id,display_name FROM staff_profile WHERE partner_id=? AND display_name<>''");
            $q->execute([$partner]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) { $k = self::norm((string)$p['display_name']); if ($k !== '' && isset($members[$p['account_id']])) $byName[$k] ??= (string)$p['account_id']; }
        }
        foreach ($this->rules($partner)['aliases'] ?? [] as $k => $a) if (isset($members[$a])) $byName[$k] = $a;
        // Satışı olmayan ekip üyeleri de listede görünür (0 satış); tahsil bekleyen satışlar ayrıca gösterilir.
        $rows = [];
        foreach ($members as $a => $m) $rows[$a] = ['account' => $a, 'name' => $m['name'], 'revenue' => 0, 'profit' => 0, 'sales' => 0, 'pendingCount' => 0, 'pending' => 0];
        $unmatched = [];
        foreach ($report['staff'] ?? [] as $s) {
            $raw = trim((string)($s['name'] ?? ''));
            $a = $byName[self::norm($raw)] ?? null;
            if ((int)($s['count'] ?? 0) <= 0 && (int)($s['revenue'] ?? 0) <= 0) continue;
            if ($a === null) { $unmatched[$raw] = ['name' => $raw, 'sales' => (int)($s['count'] ?? 0), 'revenue' => (int)round((float)($s['revenue'] ?? 0)), 'pendingCount' => 0]; continue; }
            $rows[$a]['revenue'] += (int)round((float)($s['revenue'] ?? 0));
            $rows[$a]['profit'] += (int)round((float)($s['profit'] ?? 0));
            $rows[$a]['sales'] += (int)($s['count'] ?? 0);
        }
        foreach ($report['staffPending'] ?? [] as $raw => $pd) {
            $a = $byName[self::norm((string)$raw)] ?? null;
            if ($a === null) { $unmatched[$raw] ??= ['name' => (string)$raw, 'sales' => 0, 'revenue' => 0, 'pendingCount' => 0]; $unmatched[$raw]['pendingCount'] += (int)$pd['count']; continue; }
            $rows[$a]['pendingCount'] += (int)$pd['count'];
            $rows[$a]['pending'] += (int)$pd['amount'];
        }
        // Devre dışı bırakılmış ya da silinmiş personelin adı "eşleşmeyen ad" olarak da çıkmaz.
        $hidden = array_flip(self::hiddenNames($this->db, $partner)['hidden']);
        $unmatched = array_filter($unmatched, static fn($u) => !isset($hidden[self::norm((string)$u['name'])]));
        if ($branch === '') $this->unmatched = array_values($unmatched);
        else $rows = array_filter($rows, static fn($r) => $r['sales'] > 0 || $r['revenue'] > 0 || $r['pendingCount'] > 0);
        return array_values($rows);
    }

    /** Kâra ve satış adedine göre ilk üçe kural puanı; puan × TL değeri = ekstra kazanç (kuruş). */
    private static function award(array $rows, array $rules, bool $give = true): array
    {
        foreach ($rows as &$r) { $r['points'] = 0; $r['rankProfit'] = 0; $r['rankSales'] = 0; }
        unset($r);
        foreach (['profit' => 'rankProfit', 'sales' => 'rankSales'] as $metric => $rankKey) {
            $idx = array_keys($rows);
            usort($idx, static fn($a, $b) => [$rows[$b][$metric], $rows[$b]['revenue'], $rows[$a]['name']] <=> [$rows[$a][$metric], $rows[$a]['revenue'], $rows[$b]['name']]);
            foreach (array_slice($idx, 0, 3) as $place => $i) {
                if ($rows[$i][$metric] <= 0) continue;
                $rows[$i][$rankKey] = $place + 1;
                if ($give) $rows[$i]['points'] += (int)$rules[$metric][$place];
            }
        }
        foreach ($rows as &$r) $r['bonus'] = (int)round($r['points'] * (float)$rules['pointValue'] * 100);
        unset($r);
        usort($rows, static fn($a, $b) => [$b['points'], $b['profit'], $a['name']] <=> [$a['points'], $a['profit'], $b['name']]);
        return $rows;
    }

    /**
     * Şube grupları: aynı veriyi paylaşan şubeler (sharedWith) tek grup sayılır; aksi halde aynı satışlar iki şubede sayılırdı.
     * @return list<array{id:string,name:string}>
     */
    private function groups(string $partner): array
    {
        $groups = [];
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) {
            if (($b->status ?? '') === 'Pasif' || !isset($b->id)) continue;
            $data = (string)(($b->sharedWith ?? '') ?: $b->id);
            $groups[$data] ??= ['id' => $data, 'names' => []];
            $name = trim((string)($b->name ?? $b->id));
            if ($data === (string)$b->id) array_unshift($groups[$data]['names'], $name); else $groups[$data]['names'][] = $name;
        }
        return array_slice(array_values(array_map(static fn($g) => ['id' => $g['id'], 'name' => implode(' + ', $g['names'])], $groups)), 0, 20);
    }

    /**
     * Genel (tüm şubeler) ve şube içi sıralama. Puan kaynağı kurala göre: genel, şube içi ya da ikisi birden.
     * Tek şube grubu varsa iki sıralama aynıdır; puan bir kez verilir.
     */
    private function compute(string $partner, string $period, array $members, int $now, array $rules): array
    {
        $members = array_diff_key($members, array_flip($rules['exclude'] ?? []));
        $groups = $this->groups($partner);
        $scope = count($groups) > 1 ? $rules['scope'] : 'all';
        $all = self::award($this->ranking($partner, $period, $members, $now), $rules, $scope !== 'branch');
        $byAcc = [];
        foreach ($all as $i => $r) { $all[$i]['pointsAll'] = $r['points']; $all[$i]['pointsBranch'] = 0; $byAcc[$r['account']] = $i; }
        $out = [];
        if (count($groups) > 1) foreach ($groups as $g) {
            $rows = self::award($this->ranking($partner, $period, $members, $now, $g['id']), $rules, $scope !== 'all');
            foreach ($rows as $r) {
                if (!isset($byAcc[$r['account']])) continue;
                $all[$byAcc[$r['account']]]['pointsBranch'] += $r['points'];
            }
            if ($rows) $out[] = ['id' => $g['id'], 'name' => $g['name'], 'rows' => $rows];
        }
        foreach ($all as &$r) { $r['points'] = $r['pointsAll'] + $r['pointsBranch']; $r['bonus'] = (int)round($r['points'] * (float)$rules['pointValue'] * 100); }
        unset($r);
        usort($all, static fn($a, $b) => [$b['points'], $b['profit'], $a['name']] <=> [$a['points'], $a['profit'], $b['name']]);
        return ['all' => $all, 'groups' => $out, 'scope' => $scope];
    }

    /** Biten ve henüz kapanmamış son ayı kapatır (yalnız bir kez; eşzamanlı çağrılar güvenli). */
    public function closeDue(string $partner, int $now): ?string
    {
        self::ensure($this->db);
        $period = self::period($now, -1);
        $c = $this->db->prepare('SELECT 1 FROM staff_period_close WHERE partner_id=? AND period=?');
        $c->execute([$partner, $period]);
        if ($c->fetchColumn()) return null;
        $members = $this->members($partner);
        $rules = $this->rules($partner);
        $calc = $this->compute($partner, $period, $members, $now, $rules);
        $rows = $calc['all'];
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $mark = $this->db->prepare('INSERT IGNORE INTO staff_period_close(partner_id,period,closed_at,rules) VALUES (?,?,?,?)');
            $mark->execute([$partner, $period, $now, json_encode($rules, JSON_UNESCAPED_UNICODE)]);
            if ($mark->rowCount() !== 1) { if ($own) $this->db->rollBack(); return null; }
            $ins = $this->db->prepare('INSERT INTO staff_points(partner_id,period,account_id,name,revenue,profit,sales,rank_profit,rank_sales,points,bonus) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($rows as $r) if ($r['sales'] > 0 || $r['revenue'] > 0 || $r['points'] > 0) $ins->execute([$partner, $period, $r['account'], mb_substr($r['name'], 0, 160), $r['revenue'], $r['profit'], $r['sales'], $r['rankProfit'], $r['rankSales'], $r['points'], $r['bonus']]);
            $insB = $this->db->prepare('INSERT INTO staff_points_branch(partner_id,period,group_id,account_id,group_name,name,revenue,profit,sales,rank_profit,rank_sales,points) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($calc['groups'] as $g) foreach ($g['rows'] as $r)
                $insB->execute([$partner, $period, $g['id'], $r['account'], mb_substr($g['name'], 0, 200), mb_substr($r['name'], 0, 160), $r['revenue'], $r['profit'], $r['sales'], $r['rankProfit'], $r['rankSales'], $r['points']]);
            if ($own) $this->db->commit();
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return $period;
    }

    // ---------------------------------------------------------------- yazma işlemleri
    private function target(array $actor, mixed $account, bool $managerOnly): string
    {
        if (!self::team($actor)) throw new RuntimeException('Ekip profilleri yalnız klinik ekibine açıktır.', 403);
        $account = is_string($account) && $account !== '' ? $account : (string)$actor['account_id'];
        if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $account)) throw new RuntimeException('Ekip üyesi geçersiz.', 422);
        $self = $account === (string)$actor['account_id'];
        if (($managerOnly || !$self) && !self::manager($actor)) throw new RuntimeException('Bu işlemi yalnız bayi yöneticisi yapabilir.', 403);
        if (!isset($this->members((string)$actor['partner_id'])[$account])) throw new RuntimeException('Ekip üyesi bulunamadı.', 404);
        return $account;
    }

    public function save(array $actor, object $b, int $now): array
    {
        self::ensure($this->db);
        $account = $this->target($actor, $b->account ?? null, false);
        $name = self::clean($b->name ?? '', 120, 'Ad soyad');
        if ($name === '' || !preg_match('/\A[\p{L}][\p{L}\p{M}\'’ .-]*\z/u', $name)) throw new RuntimeException('Ad soyadı yazın (yalnız harf).', 422);
        $title = self::clean($b->title ?? '', 80, 'Unvan');
        $specialty = self::clean($b->specialty ?? '', 120, 'Uzmanlık');
        $bioShort = self::clean($b->bioShort ?? '', 400, 'Kısa biyografi', true);
        $bio = self::clean($b->bio ?? '', 4000, 'Detaylı biyografi', true);
        $hobbies = self::clean($b->hobbies ?? '', 400, 'Hobiler');
        $birth = is_string($b->birthday ?? null) ? $b->birthday : '';
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $birth, $d) || !checkdate((int)$d[2], (int)$d[3], (int)$d[1])) throw new RuntimeException('Doğum tarihini gün, ay ve yıl olarak eksiksiz girin.', 422);
        $age = (int)(new \DateTimeImmutable($birth))->diff((new \DateTimeImmutable('@'.$now))->setTimezone(self::tz()))->y;
        if ($birth > (new \DateTimeImmutable('@'.$now))->format('Y-m-d') || $age < 15 || $age > 90) throw new RuntimeException('Doğum tarihi geçersiz görünüyor; yılı kontrol edin.', 422);
        $manager = self::manager($actor);
        $position = $manager && isset($b->position) ? max(0, min(999, (int)$b->position)) : null;
        $by = mb_substr((string)($actor['name'] ?? ''), 0, 160);
        $this->db->prepare('INSERT INTO staff_profile(partner_id,account_id,display_name,title,specialty,birth_date,birth_md,bio_short,bio,hobbies,position,updated_at,updated_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),title=VALUES(title),specialty=VALUES(specialty),
            birth_date=VALUES(birth_date),birth_md=VALUES(birth_md),bio_short=VALUES(bio_short),bio=VALUES(bio),hobbies=VALUES(hobbies),'.
            ($position !== null ? 'position=VALUES(position),' : '').'updated_at=VALUES(updated_at),updated_by=VALUES(updated_by)')
            ->execute([$actor['partner_id'], $account, $name, $title, $specialty, $birth, substr($birth, 5), $bioShort, $bio, $hobbies, $position ?? 0, $now, $by]);
        return $this->overview($actor, $now);
    }

    public function photo(array $actor, object $b, int $now): array
    {
        self::ensure($this->db);
        $account = $this->target($actor, $b->account ?? null, true);
        $image = (string)($b->image ?? '');
        if (!preg_match('~\Adata:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)\z~', $image, $m)) throw new RuntimeException('Fotoğraf okunamadı. JPG, PNG veya WEBP seçin.', 422);
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || strlen($bytes) < 200 || strlen($bytes) > self::PHOTO_BYTES) throw new RuntimeException('Fotoğraf çok büyük; daha küçük bir fotoğraf seçin.', 422);
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info['mime'] !== $m[1] || $info[0] < 120 || $info[1] < 120 || $info[0] > 4000 || $info[1] > 4000) throw new RuntimeException('Fotoğraf geçersiz veya çok küçük (en az 120×120).', 422);
        $id = bin2hex(random_bytes(16));
        $onDisk = self::writeFile($id, $bytes);
        $old = null;
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT photo FROM staff_profile WHERE partner_id=? AND account_id=? FOR UPDATE');
            $q->execute([$actor['partner_id'], $account]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new RuntimeException('Önce profil bilgilerini (doğum tarihi dahil) kaydedin, sonra fotoğraf ekleyin.', 422);
            $old = $row['photo'] ?: null;
            $this->db->prepare('UPDATE staff_profile SET photo=?,photo_mime=?,photo_blob=?,updated_at=?,updated_by=? WHERE partner_id=? AND account_id=?')
                ->execute([$id, $m[1], $onDisk ? null : $bytes, $now, mb_substr((string)($actor['name'] ?? ''), 0, 160), $actor['partner_id'], $account]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            self::removeFile($id);
            throw $e;
        }
        self::removeFile($old);
        return $this->overview($actor, $now);
    }

    /** remove-photo | publish | unpublish | delete — yalnız bayi yöneticisi. */
    public function act(array $actor, string $action, object $b, int $now): array
    {
        self::ensure($this->db);
        $account = $this->target($actor, $b->account ?? null, true);
        $partner = (string)$actor['partner_id'];
        $q = $this->db->prepare('SELECT photo,bio_short,birth_date FROM staff_profile WHERE partner_id=? AND account_id=?');
        $q->execute([$partner, $account]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Bu ekip üyesinin henüz profili yok.', 404);
        $by = mb_substr((string)($actor['name'] ?? ''), 0, 160);
        switch ($action) {
            case 'remove-photo':
                $u = $this->db->prepare('UPDATE staff_profile SET photo=NULL,photo_mime=\'\',photo_blob=NULL,updated_at=?,updated_by=? WHERE partner_id=? AND account_id=? AND photo<=>?');
                $u->execute([$now, $by, $partner, $account, $row['photo']]);
                if ($u->rowCount() === 1) self::removeFile($row['photo'] ?: null);
                break;
            case 'publish':
                if (trim((string)$row['bio_short']) === '') throw new RuntimeException('Yayınlamak için kısa biyografiyi (web sitesinde görünecek metin) yazın.', 422);
                $this->db->prepare('UPDATE staff_profile SET published=1,updated_at=?,updated_by=? WHERE partner_id=? AND account_id=?')->execute([$now, $by, $partner, $account]);
                break;
            case 'unpublish':
                $this->db->prepare('UPDATE staff_profile SET published=0,updated_at=?,updated_by=? WHERE partner_id=? AND account_id=?')->execute([$now, $by, $partner, $account]);
                break;
            case 'delete':
                $d = $this->db->prepare('DELETE FROM staff_profile WHERE partner_id=? AND account_id=?');
                $d->execute([$partner, $account]);
                if ($d->rowCount() === 1) self::removeFile($row['photo'] ?: null);
                break;
            default:
                throw new RuntimeException('İstenen işlem bulunamadı.', 404);
        }
        return $this->overview($actor, $now);
    }

    public function saveRules(array $actor, object $b, int $now): array
    {
        if (!self::team($actor) || !self::manager($actor)) throw new RuntimeException('Puan kurallarını yalnız bayi yöneticisi değiştirebilir.', 403);
        self::ensure($this->db);
        $raw = json_decode(json_encode($b->rules ?? new \stdClass()), true);
        $raw = is_array($raw) ? $raw : [];
        $partner = (string)$actor['partner_id'];
        $this->lockedRuleWrite($partner, function (array $cur) use ($raw): array {
            if (!array_key_exists('aliases', $raw)) $raw['aliases'] = is_array($cur['aliases'] ?? null) ? $cur['aliases'] : [];
            $raw['gone'] = is_array($cur['gone'] ?? null) ? $cur['gone'] : []; // silinmiş personel listesi kural ekranından değişmez
            return self::normalizeRules($raw);
        }, $now);
        return $this->overview($actor, $now);
    }

    /** Satışta farklı yazılmış personel adını bir ekip üyesine bağlar (account boşsa bağı kaldırır). Yalnız bayi yöneticisi. */
    public function saveAlias(array $actor, object $b, int $now): array
    {
        if (!self::team($actor) || !self::manager($actor)) throw new RuntimeException('Ad eşleştirmesini yalnız bayi yöneticisi yapabilir.', 403);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $key = self::norm(is_string($b->name ?? null) ? $b->name : '');
        $account = is_string($b->account ?? null) ? $b->account : '';
        if ($key === '' || mb_strlen($key) > 160) throw new RuntimeException('Satıştaki personel adını seçin.', 422);
        if ($account !== '' && !isset($this->members($partner)[$account])) throw new RuntimeException('Ekip üyesi bulunamadı.', 404);
        $this->lockedRuleWrite($partner, function (array $rules) use ($key, $account): array {
            $al = is_array($rules['aliases'] ?? null) ? $rules['aliases'] : [];
            if ($account === '') unset($al[$key]); else $al[$key] = $account;
            if (count($al) > 300) throw new RuntimeException('En fazla 300 ad eşleştirmesi yapılabilir.', 422);
            $rules['aliases'] = $al;
            return self::normalizeRules($rules);
        }, $now);
        return $this->overview($actor, $now);
    }

    /** Kural satırını bayi kilidi altında oku-değiştir-yaz: aynı anda yapılan kural/ad eşleştirme kayıtları birbirini ezmez, kilitlenmeye düşerse yeniden dener. */
    private function lockedRuleWrite(string $partner, callable $change, int $now): void
    {
        for ($try = 1; ; $try++) {
            $own = !$this->db->inTransaction();
            if ($own) $this->db->beginTransaction();
            try {
                $this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE')->execute([$partner]);
                $q = $this->db->prepare('SELECT rules FROM staff_reward_rule WHERE partner_id=? FOR UPDATE');
                $q->execute([$partner]);
                $cur = json_decode((string)($q->fetchColumn() ?: '{}'), true);
                $rules = $change(is_array($cur) ? $cur : []);
                $this->db->prepare('INSERT INTO staff_reward_rule(partner_id,rules,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE rules=VALUES(rules),updated_at=VALUES(updated_at)')
                    ->execute([$partner, json_encode($rules, JSON_UNESCAPED_UNICODE), $now]);
                $this->db->prepare('DELETE FROM staff_card_cache WHERE partner_id=?')->execute([$partner]);
                if ($own) $this->db->commit();
                return;
            } catch (\PDOException $e) {
                if ($own && $this->db->inTransaction()) $this->db->rollBack();
                if (!$own || $try >= 5 || !in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205], true)) throw $e;
                usleep(random_int(20000, 80000) * $try);
            } catch (\Throwable $e) { if ($own && $this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        }
    }

    // ---------------------------------------------------------------- fotoğraf okuma
    /** Ekip içi (oturum) veya web sitesi (yalnız yayınlanmış profil, ilgili bayi) için. @return ?array{0:string,1:string} [mime, bytes] */
    public function image(string $id, ?array $actor, ?string $sitePartner = null): ?array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) return null;
        try {
            $q = $this->db->prepare('SELECT partner_id,photo_mime,photo_blob,published FROM staff_profile WHERE photo=?');
            $q->execute([$id]);
        } catch (\PDOException) { return null; }
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        if ($sitePartner !== null) { if ($r['partner_id'] !== $sitePartner || !(int)$r['published']) return null; }
        elseif (!$actor || !self::team($actor) || $actor['partner_id'] !== $r['partner_id']) return null;
        $bytes = @file_get_contents(self::path($id));
        if (!is_string($bytes) || $bytes === '') $bytes = (string)($r['photo_blob'] ?? '');
        return $bytes === '' ? null : [(string)$r['photo_mime'], $bytes];
    }

    /** Web sitesi "Ekibimiz" için yayınlanmış profiller (yalnız ad, unvan, uzmanlık, kısa biyografi, fotoğraf). */
    public function publicTeam(string $partner): array
    {
        try {
            $q = $this->db->prepare("SELECT p.display_name,p.title,p.specialty,p.bio_short,p.photo FROM staff_profile p
                WHERE p.partner_id=? AND p.published=1 AND p.bio_short<>'' AND EXISTS (SELECT 1 FROM identity_membership m WHERE m.partner_id=p.partner_id AND m.account_id=p.account_id AND m.status='active' AND m.role IN ('dealer','branch','staff'))
                ORDER BY p.position, p.display_name LIMIT 60");
            $q->execute([$partner]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) { return []; }
    }

    // ---------------------------------------------------------------- doğum günü
    /** Yarın doğum günü olan ekip üyeleri. @return list<array{account:string,name:string}> */
    public function tomorrow(string $partner, int $now): array
    {
        try {
            $day = (new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->modify('+1 day');
            $mds = [$day->format('m-d')];
            if ($day->format('m-d') === '03-01' && !$day->format('L')) $mds[] = '02-29';
            $q = $this->db->prepare('SELECT p.account_id,p.display_name FROM staff_profile p WHERE p.partner_id=? AND p.birth_md IN ('.implode(',', array_fill(0, count($mds), '?')).')
                AND EXISTS (SELECT 1 FROM identity_membership m WHERE m.partner_id=p.partner_id AND m.account_id=p.account_id AND m.status=\'active\' AND m.role IN (\'dealer\',\'branch\',\'staff\'))');
            $q->execute([$partner, ...$mds]);
            return array_map(static fn($r) => ['account' => (string)$r['account_id'], 'name' => (string)$r['display_name']], $q->fetchAll(PDO::FETCH_ASSOC));
        } catch (\PDOException) { return []; }
    }

    public static function birthdayText(string $name): string { return 'Yarın '.$name.' doğum günü.'; }

    /** Panel bildirimleri: bayi yöneticisine "yarın doğum günü"; doğum tarihi eksik olana "profilinizi tamamlayın". */
    public function alerts(array $actor, int $now): array
    {
        if (!self::team($actor)) return [];
        $items = [];
        $year = (new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->modify('+1 day')->format('Y');
        if (self::manager($actor)) foreach ($this->tomorrow((string)$actor['partner_id'], $now) as $b) {
            if ($b['account'] === (string)$actor['account_id']) continue;
            $items[] = ['key' => 'birthday:'.$b['account'].':'.$year, 'kind' => 'birthday', 'tone' => 'info', 'title' => self::birthdayText($b['name']),
                'body' => '', 'href' => '#ekip-profilleri', 'time' => $now, 'auto' => false];
        }
        try {
            $q = $this->db->prepare('SELECT birth_date FROM staff_profile WHERE partner_id=? AND account_id=?');
            $q->execute([$actor['partner_id'], $actor['account_id']]);
            $bd = $q->fetchColumn();
        } catch (\PDOException) { return $items; }
        if (!$bd) $items[] = ['key' => 'staff-profile:'.$actor['account_id'], 'kind' => 'profile', 'tone' => 'info', 'title' => 'Ekip profilinizi tamamlayın',
            'body' => 'Doğum tarihinizi (gün, ay, yıl) ve kısa biyografinizi girin.', 'href' => '#profilim', 'time' => $now, 'auto' => false];
        return $items;
    }

    /**
     * Günlük görev: yarın doğum günü olan ekip üyeleri için bayi yöneticilerine kısa SMS (merkez hattı; bayinin SMS kredisinden düşmez)
     * ve biten ayların kapanışı. Aynı kişi için yılda bir kez gider (INSERT IGNORE önce yazılır; eşzamanlı görevler çift göndermez).
     */
    public function daily(int $now, ?callable $send = null): array
    {
        self::ensure($this->db);
        $sent = [];
        $partners = $this->db->query('SELECT DISTINCT p.partner_id FROM staff_profile p JOIN partner_account a ON a.id=p.partner_id AND a.active=1')->fetchAll(PDO::FETCH_COLUMN);
        $year = (int)(new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->modify('+1 day')->format('Y');
        foreach ($partners as $partner) {
            try { $this->closeDue((string)$partner, $now); } catch (\Throwable $e) { error_log('VetZimo staff close: '.get_class($e)); }
            $people = $this->tomorrow((string)$partner, $now);
            if (!$people) continue;
            $ph = $this->db->prepare("SELECT DISTINCT m.account_id,a.identifier FROM identity_membership m JOIN identity_account a ON a.id=m.account_id AND a.kind='phone' AND a.blocked=0
                WHERE m.partner_id=? AND m.role='dealer' AND m.status='active'");
            $ph->execute([$partner]);
            $managers = $ph->fetchAll(PDO::FETCH_ASSOC);
            foreach ($people as $p) {
                $mark = $this->db->prepare('INSERT IGNORE INTO staff_birthday_notice(partner_id,account_id,year,sent_at) VALUES (?,?,?,?)');
                $mark->execute([$partner, $p['account'], $year, $now]);
                if ($mark->rowCount() !== 1) continue;
                $text = self::birthdayText($p['name']);
                $channels = [];
                foreach ($managers as $m) {
                    if ($m['account_id'] === $p['account']) continue; // kendi doğum gününü kendine bildirmez
                    if ($send) foreach ($send((string)$m['identifier'], $text, 'staff-birthday:'.$partner.':'.$p['account'].':'.$year.':'.$m['account_id'], $now) as $ch) $channels[$ch] = true;
                }
                $this->db->prepare('UPDATE staff_birthday_notice SET channels=? WHERE partner_id=? AND account_id=? AND year=?')
                    ->execute([implode(',', array_keys($channels)), $partner, $p['account'], $year]);
                $sent[] = ['partner' => $partner, 'account' => $p['account'], 'text' => $text, 'channels' => array_keys($channels)];
            }
        }
        return $sent;
    }
}
