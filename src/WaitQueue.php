<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

require_once __DIR__.'/ClinicAccess.php';
require_once __DIR__.'/WorkspaceRepository.php';
require_once __DIR__.'/UiLocale.php';

use PDO;
use RuntimeException;

/**
 * Sıramatik: bekleme salonu sırası. Resepsiyon, randevudan "geldi" kaydı veya girişteki kiosk sıra numarası verir;
 * hekim odası "sıradakini çağır" der, TV ekranı numarayı sesli anonsla gösterir, hasta sahibi telefonundan sırasını izler.
 *
 * - Numaralar şube + gün + hizmet hattı (A, B, C…) başına atomik sayaçla verilir; aynı anda verilen biletler çakışmaz.
 * - "Sıradakini çağır" tek satırlık atomik UPDATE … ORDER BY … LIMIT 1 ile bileti sahiplenir; iki oda aynı bileti alamaz.
 * - TV ekranı ve kiosk oturum açmaz: şubeye bağlı, iptal edilebilir rastgele anahtarla çalışır (veritabanında özeti tutulur).
 * - Ekranda kişisel veri en aza indirilir: varsayılan yalnız numara ve hasta adı; sahip adı (ad + soyadın baş harfi) isteğe bağlı.
 * - Her değişiklik şubenin sürüm sayacını artırır; ekranlar yalnız sürüm değiştiğinde tam veriyi çeker (sunucuyu yormaz).
 */
final class WaitQueue
{
    public const LINES = 'ABCDEF';
    private const STATUSES = ['waiting', 'called', 'serving', 'done', 'noshow', 'cancel'];
    private const KEEP_DAYS = 120;
    /** Oturumsuz sayfalarda (TV, kiosk, takip) kullanılan sabit metinler; dil sözlüğünden çevrilip sayfaya gömülür. */
    public const PAGE_STRINGS = ['Sıramatik', 'Sıra numarası al', 'Sıra takibi', 'Şimdi çağrılan', 'Son çağrılanlar', 'Sırada bekleyen', 'Sıradakiler', 'Bekleyen yok',
        'Sesli anons için ekrana bir kez dokunun', 'Bağlantı kesildi, yeniden deneniyor…', 'Ekran bağlantısı geçersiz veya kaldırılmış.', '{num} numara, {room}',
        'Hizmet seçin', 'Hasta adı (isteğe bağlı)', 'Numaranız', 'Önünüzde {n} kişi var', 'Sıranızı telefonunuzdan izlemek için QR kodu okutun', 'Yeni numara al',
        'Sıranız', 'Tahmini bekleme: yaklaşık {m} dk', 'Sıra sizde!', 'Lütfen {room} bölümüne geçin', 'Hizmetiniz sürüyor', 'Tamamlandı. Geçmiş olsun!',
        'Çağrıldınız ama gelmediniz. Lütfen resepsiyona başvurun.', 'Bu numara iptal edildi.', 'Sıra bilgisi bulunamadı veya süresi doldu.',
        'Çağrıldığınızda ses ve titreşim için dokunun', 'Sayfa kendiliğinden yenilenir.', 'Tam ekran', 'Numara alınıyor…', 'Bir hata oluştu. Lütfen tekrar deneyin.', 'bekliyor',
        'Kiosktan numara alma şu an kapalı. Lütfen resepsiyona başvurun.', 'Numaranız az önce verildi. Lütfen birkaç saniye bekleyin.', 'Kiosk günlük sınırına ulaştı. Lütfen resepsiyona başvurun.', 'Hizmet hattı seçin.'];

    public function __construct(private readonly PDO $db) {}

    public static function ensure(PDO $db): void
    {
        static $done = [];
        $k = spl_object_id($db);
        if (isset($done[$k])) return;
        $db->exec("CREATE TABLE IF NOT EXISTS queue_ticket (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL,
            day CHAR(10) CHARACTER SET ascii NOT NULL, line CHAR(1) CHARACTER SET ascii NOT NULL, num SMALLINT UNSIGNED NOT NULL, status VARCHAR(8) CHARACTER SET ascii NOT NULL DEFAULT 'waiting',
            priority TINYINT UNSIGNED NOT NULL DEFAULT 0, source VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'desk', patient_id VARCHAR(80) NOT NULL DEFAULT '', pet VARCHAR(60) NOT NULL DEFAULT '',
            owner VARCHAR(60) NOT NULL DEFAULT '', note VARCHAR(160) NOT NULL DEFAULT '', appointment_id VARCHAR(80) NULL, room VARCHAR(40) NOT NULL DEFAULT '', staff VARCHAR(160) NOT NULL DEFAULT '',
            issued_by VARCHAR(160) NOT NULL DEFAULT '', track CHAR(22) CHARACTER SET ascii NOT NULL, kiosk_ip CHAR(16) CHARACTER SET ascii NOT NULL DEFAULT '', claim CHAR(16) CHARACTER SET ascii NOT NULL DEFAULT '',
            recalls TINYINT UNSIGNED NOT NULL DEFAULT 0, created_at INT UNSIGNED NOT NULL, called_at INT UNSIGNED NULL, serving_at INT UNSIGNED NULL, done_at INT UNSIGNED NULL,
            UNIQUE KEY queue_num (partner_id, branch_id, day, line, num), UNIQUE KEY queue_track (track), UNIQUE KEY queue_appt (partner_id, branch_id, appointment_id),
            KEY queue_day (partner_id, branch_id, day, status), KEY queue_claim (claim), KEY queue_old (day)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS queue_counter (partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL, day CHAR(10) CHARACTER SET ascii NOT NULL,
            line CHAR(1) CHARACTER SET ascii NOT NULL, n SMALLINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (partner_id, branch_id, day, line)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS queue_state (partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL, settings TEXT NOT NULL, rev INT UNSIGNED NOT NULL DEFAULT 1,
            updated_at INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (partner_id, branch_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS queue_screen (id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL, branch_id VARCHAR(80) NOT NULL,
            kind VARCHAR(6) CHARACTER SET ascii NOT NULL, name VARCHAR(60) NOT NULL, token_hash BINARY(32) NOT NULL, created_by VARCHAR(160) NOT NULL DEFAULT '', created_at INT UNSIGNED NOT NULL,
            last_seen INT UNSIGNED NULL, revoked_at INT UNSIGNED NULL, UNIQUE KEY queue_screen_token (token_hash), KEY queue_screen_branch (partner_id, branch_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done[$k] = true;
    }

    public static function today(int $now): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
    }

    public static function label(string $line, int $num): string { return $line.str_pad((string)$num, 3, '0', STR_PAD_LEFT); }

    /** Varsayılan ayarlar: üç hizmet hattı, iki muayene odası, ekranda yalnız numara ve hasta adı. */
    public static function defaults(): array
    {
        return ['lines' => [['k' => 'A', 'name' => 'Muayene', 'minutes' => 15], ['k' => 'B', 'name' => 'Aşı ve kontrol', 'minutes' => 8], ['k' => 'C', 'name' => 'Ödeme ve teslim', 'minutes' => 4]],
            'rooms' => ['Muayene 1', 'Muayene 2', 'Aşı odası', 'Kasa'], 'showPet' => true, 'showOwner' => false, 'voice' => true, 'chime' => true, 'lang' => 'tr', 'ticker' => '', 'kiosk' => true];
    }

    /** Gelen ayarı doğrular ve normalleştirir (bilinmeyen alanlar atılır). */
    public static function cleanSettings(object|array $in): array
    {
        $in = (array)json_decode((string)json_encode($in), true);
        $d = self::defaults();
        $lines = [];
        foreach (array_slice((array)($in['lines'] ?? $d['lines']), 0, 6) as $i => $l) {
            $name = trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($l['name'] ?? '')) ?? '', 0, 40));
            if ($name === '') continue;
            // Hat harfi korunur: bir hat silinince diğerlerinin harfi kaymaz (bekleyen biletler yanlış hatta düşmez).
            $used = array_column($lines, 'k');
            $key = strtoupper((string)($l['k'] ?? ''));
            if (strlen($key) !== 1 || !str_contains(self::LINES, $key) || in_array($key, $used, true)) {
                $key = '';
                foreach (str_split(self::LINES) as $c) if (!in_array($c, $used, true) && !in_array($c, array_map(static fn($x) => strtoupper((string)($x['k'] ?? '')), (array)($in['lines'] ?? [])), true)) { $key = $c; break; }
                if ($key === '') foreach (str_split(self::LINES) as $c) if (!in_array($c, $used, true)) { $key = $c; break; }
            }
            $lines[] = ['k' => $key, 'name' => $name, 'minutes' => max(1, min(120, (int)($l['minutes'] ?? 10)))];
        }
        if (!$lines) throw new RuntimeException('En az bir hizmet hattı tanımlayın.', 422);
        $rooms = [];
        foreach (array_slice((array)($in['rooms'] ?? $d['rooms']), 0, 16) as $r) {
            $r = trim(mb_substr(preg_replace('/\s+/u', ' ', (string)$r) ?? '', 0, 40));
            if ($r !== '' && !in_array($r, $rooms, true)) $rooms[] = $r;
        }
        if (!$rooms) throw new RuntimeException('En az bir oda veya masa tanımlayın.', 422);
        $lang = (string)($in['lang'] ?? 'tr');
        return ['lines' => $lines, 'rooms' => $rooms, 'showPet' => (bool)($in['showPet'] ?? true), 'showOwner' => (bool)($in['showOwner'] ?? false),
            'voice' => (bool)($in['voice'] ?? true), 'chime' => (bool)($in['chime'] ?? true), 'lang' => in_array($lang, UiLocale::LANGUAGES, true) ? $lang : 'tr',
            'ticker' => trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($in['ticker'] ?? '')) ?? '', 0, 160)), 'kiosk' => (bool)($in['kiosk'] ?? true)];
    }

    // ------------------------------------------------------------------ yetki ve şube
    /** Sıramatik açık mı (paket özelliği + kişi izni)? Şube yöneticisi ve bayi yöneticisi ayarları yönetir. */
    private static function access(array $actor, bool $write): void
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) || ($actor['partner_id'] ?? '') === '') throw new RuntimeException('Sıramatik yalnız klinik ekibine açıktır.', 403);
        if (!ClinicAccess::feature($actor, 'queue', $write)) throw new RuntimeException($write ? 'Sıramatik için düzenleme yetkiniz yok.' : 'Sıramatik paketinizde veya yetkilerinizde kapalı.', 403);
    }

    private static function manager(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'dealer' || ($actor['role'] ?? '') === 'branch';
    }

    /** İstenen şube bu kişinin erişebileceği, etkin bir şube mi? Personel ve şube yöneticisi yalnız kendi şubesini görür. */
    private function branch(array $actor, string $branch): string
    {
        $branch = trim($branch);
        if (($actor['role'] ?? '') !== 'dealer') {
            $own = (string)($actor['branch_id'] ?? '');
            if ($branch !== '' && $branch !== $own) throw new RuntimeException('Bu şubenin sırasına erişiminiz yok.', 403);
            $branch = $own;
        }
        // Bayi yöneticisi "tüm şubeler" görünümündeyse ilk etkin şube açılır (sayfada şube değiştirilebilir).
        if ($branch === '' && ($actor['role'] ?? '') === 'dealer') { $first = $this->activeBranches((string)$actor['partner_id'])[0] ?? null; if ($first) return $first['id']; }
        if (!preg_match('/\A[A-Za-z0-9_.:-]{1,80}\z/', $branch)) throw new RuntimeException('Şube seçin.', 422);
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$actor['partner_id']) as $b) {
            if (is_object($b) && (string)($b->id ?? '') === $branch && ($b->status ?? '') !== 'Pasif') return $branch;
        }
        throw new RuntimeException('Şube bulunamadı.', 404);
    }

    /** @return list<array{id:string,name:string}> */
    private function activeBranches(string $partner): array
    {
        $out = [];
        foreach ((new WorkspaceRepository($this->db))->branches('partner:'.$partner) as $b) {
            if (is_object($b) && ($b->status ?? '') !== 'Pasif' && preg_match('/\A[A-Za-z0-9_.:-]{1,80}\z/', (string)($b->id ?? ''))) $out[] = ['id' => (string)$b->id, 'name' => mb_substr((string)($b->name ?? ''), 0, 80)];
        }
        return $out;
    }

    private function settings(string $partner, string $branch): array
    {
        $q = $this->db->prepare('SELECT settings, rev FROM queue_state WHERE partner_id=? AND branch_id=?');
        $q->execute([$partner, $branch]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [self::defaults(), 0];
        $s = json_decode((string)$row['settings'], true);
        try { $s = is_array($s) ? self::cleanSettings($s) : self::defaults(); } catch (RuntimeException) { $s = self::defaults(); }
        return [$s, (int)$row['rev']];
    }

    private function bump(string $partner, string $branch, int $now): void
    {
        $this->db->prepare("INSERT INTO queue_state(partner_id,branch_id,settings,rev,updated_at) VALUES (?,?,?,2,?) ON DUPLICATE KEY UPDATE rev=rev+1, updated_at=VALUES(updated_at)")
            ->execute([$partner, $branch, json_encode(self::defaults(), JSON_UNESCAPED_UNICODE), $now]);
    }

    private static function who(array $actor): string
    {
        return mb_substr(trim((string)(($actor['name'] ?? '') ?: ($actor['identifier'] ?? ''))), 0, 160);
    }

    /** Ekranda görünen sahip adı: ad + soyadın baş harfi ("Ayşe Y."). Tam ad hiç saklanmaz. */
    public static function maskName(string $full): string
    {
        $parts = preg_split('/\s+/u', trim($full), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$parts) return '';
        $first = mb_substr($parts[0], 0, 20);
        return count($parts) > 1 ? $first.' '.mb_strtoupper(mb_substr((string)end($parts), 0, 1)).'.' : $first;
    }

    // ------------------------------------------------------------------ klinik ekranı
    public function board(array $actor, string $branch, int $now): array
    {
        self::access($actor, false);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $branch = $this->branch($actor, $branch);
        if (random_int(1, 400) === 1) $this->cleanup($now);
        [$settings, $rev] = $this->settings($partner, $branch);
        $day = self::today($now);
        $q = $this->db->prepare('SELECT id,line,num,status,priority,source,patient_id,pet,owner,note,appointment_id,room,staff,issued_by,recalls,created_at,called_at,serving_at,done_at,track
            FROM queue_ticket WHERE partner_id=? AND branch_id=? AND day=? ORDER BY created_at, num LIMIT 2000');
        $q->execute([$partner, $branch, $day]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $tickets = array_map(fn($r) => $this->publicRow($r), $rows);
        $out = ['branch' => $branch, 'day' => $day, 'now' => $now, 'rev' => $rev, 'settings' => $settings, 'tickets' => $tickets,
            'stats' => self::stats($rows, $settings, $now), 'canManage' => self::manager($actor), 'canWrite' => ClinicAccess::feature($actor, 'queue', true),
            'branches' => ($actor['role'] ?? '') === 'dealer' ? $this->activeBranches($partner) : []];
        if (self::manager($actor)) {
            $s = $this->db->prepare('SELECT id,kind,name,created_by,created_at,last_seen FROM queue_screen WHERE partner_id=? AND branch_id=? AND revoked_at IS NULL ORDER BY created_at');
            $s->execute([$partner, $branch]);
            $out['screens'] = array_map(static fn($r) => ['id' => $r['id'], 'kind' => $r['kind'], 'name' => $r['name'], 'createdBy' => $r['created_by'], 'createdAt' => (int)$r['created_at'],
                'lastSeen' => $r['last_seen'] === null ? null : (int)$r['last_seen'], 'online' => $r['last_seen'] !== null && (int)$r['last_seen'] > $now - 60], $s->fetchAll(PDO::FETCH_ASSOC));
        }
        return $out;
    }

    private function publicRow(array $r): array
    {
        return ['id' => $r['id'], 'label' => self::label($r['line'], (int)$r['num']), 'line' => $r['line'], 'num' => (int)$r['num'], 'status' => $r['status'], 'priority' => (int)$r['priority'],
            'source' => $r['source'], 'patient' => $r['patient_id'], 'pet' => $r['pet'], 'owner' => $r['owner'], 'note' => $r['note'], 'appointment' => (string)($r['appointment_id'] ?? ''),
            'room' => $r['room'], 'staff' => $r['staff'], 'issuedBy' => $r['issued_by'], 'recalls' => (int)$r['recalls'], 'createdAt' => (int)$r['created_at'],
            'calledAt' => $r['called_at'] === null ? null : (int)$r['called_at'], 'servingAt' => $r['serving_at'] === null ? null : (int)$r['serving_at'],
            'doneAt' => $r['done_at'] === null ? null : (int)$r['done_at'], 'track' => $r['track']];
    }

    /** Günün özeti: verilen, bekleyen, ortalama bekleme ve hizmet süresi, gelmeyen; hat başına bekleyen ve tahmini süre. */
    private static function stats(array $rows, array $settings, int $now): array
    {
        $wait = []; $svc = []; $count = ['total' => 0, 'waiting' => 0, 'active' => 0, 'done' => 0, 'noshow' => 0, 'cancel' => 0];
        $perLine = [];
        foreach ($settings['lines'] as $l) $perLine[$l['k']] = ['waiting' => 0, 'avgService' => (int)$l['minutes'], 'svc' => []];
        foreach ($rows as $r) {
            $count['total']++;
            $s = $r['status'];
            if ($s === 'waiting') { $count['waiting']++; if (isset($perLine[$r['line']])) $perLine[$r['line']]['waiting']++; }
            elseif ($s === 'called' || $s === 'serving') $count['active']++;
            elseif (isset($count[$s])) $count[$s]++;
            if ($r['called_at'] !== null) $wait[] = max(0, (int)$r['called_at'] - (int)$r['created_at']);
            if ($s === 'done' && $r['serving_at'] !== null && $r['done_at'] !== null) {
                $d = max(0, (int)$r['done_at'] - (int)$r['serving_at']);
                $svc[] = $d;
                if (isset($perLine[$r['line']])) $perLine[$r['line']]['svc'][] = $d;
            }
        }
        foreach ($perLine as $k => $p) {
            $recent = array_slice($p['svc'], -10);
            if (count($recent) >= 3) $perLine[$k]['avgService'] = max(2, min(90, (int)round(array_sum($recent) / count($recent) / 60)));
            unset($perLine[$k]['svc']);
        }
        $avg = static fn(array $a) => $a ? (int)round(array_sum($a) / count($a) / 60) : null;
        return $count + ['avgWait' => $avg($wait), 'avgService' => $avg($svc), 'lines' => $perLine];
    }

    // ------------------------------------------------------------------ işlemler
    public function act(array $actor, string $action, object $b, int $now): array
    {
        self::access($actor, true);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $branch = $this->branch($actor, (string)($b->branch ?? ''));
        // Yoğun saatte birçok oda aynı anda bastığında veritabanı kilitlenmesi (deadlock) olabilir: işlem geri alınır ve kısa bekleyip yeniden denenir.
        $result = self::retry(fn() => $this->dispatch($actor, $action, $partner, $branch, $b, $now));
        return ['ok' => true] + $result + ['board' => $this->board($actor, $branch, $now)];
    }

    private static function retry(callable $f): array
    {
        for ($try = 1; ; $try++) {
            try { return $f(); }
            catch (\PDOException $e) {
                if ($try >= 4 || !in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205], true)) throw $e;
                usleep(random_int(5000, 40000) * $try);
            }
        }
    }

    private function dispatch(array $actor, string $action, string $partner, string $branch, object $b, int $now): array
    {
        return match ($action) {
            'issue' => $this->issue($partner, $branch, $b, 'desk', self::who($actor), '', $now),
            'next' => $this->next($partner, $branch, $b, self::who($actor), $now),
            'call', 'recall', 'serve', 'done', 'noshow', 'cancel', 'requeue', 'urgent', 'transfer' => $this->move($partner, $branch, $action, $b, self::who($actor), $now),
            'settings' => $this->saveSettings($actor, $partner, $branch, $b, $now),
            'screen' => $this->createScreen($actor, $partner, $branch, $b, $now),
            'screen-revoke' => $this->revokeScreen($actor, $partner, $branch, $b),
            default => throw new RuntimeException('İşlem geçersiz.', 422),
        };
    }

    private static function line(array $settings, mixed $k): string
    {
        $k = strtoupper(trim((string)$k));
        foreach ($settings['lines'] as $l) if ($l['k'] === $k) return $k;
        throw new RuntimeException('Hizmet hattı seçin.', 422);
    }

    /** Bilet ver: hat sayacı atomik artar; randevudan gelişte aynı randevuya ikinci bilet verilmez. */
    private function issue(string $partner, string $branch, object $b, string $source, string $by, string $ipKey, int $now): array
    {
        [$settings] = $this->settings($partner, $branch);
        $line = self::line($settings, $b->line ?? '');
        $day = self::today($now);
        $clip = static fn($v, int $n) => trim(mb_substr(preg_replace('/[\x00-\x1F\x7F]+|\s+/u', ' ', (string)$v) ?? '', 0, $n));
        $pet = $clip($b->pet ?? '', 60);
        $owner = $source === 'kiosk' ? '' : self::maskName($clip($b->owner ?? '', 80));
        $note = $source === 'kiosk' ? '' : $clip($b->note ?? '', 160);
        $patient = preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', (string)($b->patient ?? '')) ? (string)$b->patient : '';
        $appt = $source === 'desk' && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', (string)($b->appointment ?? '')) ? (string)$b->appointment : null;
        $priority = $appt !== null ? 1 : 0;
        if ($source === 'desk' && !empty($b->urgent)) $priority = 2;
        if ($pet === '' && $patient === '' && $source === 'desk') throw new RuntimeException('Hasta adını yazın veya kayıtlı hastayı seçin.', 422);
        if ($appt !== null) {
            $dup = $this->db->prepare('SELECT line,num FROM queue_ticket WHERE partner_id=? AND branch_id=? AND appointment_id=?');
            $dup->execute([$partner, $branch, $appt]);
            if ($d = $dup->fetch(PDO::FETCH_ASSOC)) throw new RuntimeException('Bu randevu zaten sırada.', 409);
        }
        $this->db->beginTransaction();
        try {
            $inc = $this->db->prepare('INSERT INTO queue_counter(partner_id,branch_id,day,line,n) VALUES (?,?,?,?,1) ON DUPLICATE KEY UPDATE n=LAST_INSERT_ID(n+1)');
            $inc->execute([$partner, $branch, $day, $line]);
            $num = $inc->rowCount() === 1 ? 1 : (int)$this->db->lastInsertId();
            if ($num > 999) throw new RuntimeException('Bu hat için günlük 999 numara sınırına ulaşıldı.', 409);
            $id = bin2hex(random_bytes(16));
            $track = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
            $this->db->prepare('INSERT INTO queue_ticket(id,partner_id,branch_id,day,line,num,status,priority,source,patient_id,pet,owner,note,appointment_id,issued_by,track,kiosk_ip,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $partner, $branch, $day, $line, $num, 'waiting', $priority, $source, $patient, $pet, $owner, $note, $appt, $by, substr($track, 0, 22), $ipKey, $now]);
            $this->bump($partner, $branch, $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($e instanceof \PDOException && $appt !== null && str_contains($e->getMessage(), 'queue_appt')) throw new RuntimeException('Bu randevu zaten sırada.', 409);
            throw $e;
        }
        return ['ticket' => ['id' => $id, 'label' => self::label($line, $num), 'line' => $line, 'track' => substr($track, 0, 22)]];
    }

    /**
     * Sıradakini çağır: odanın elindeki bilet tamamlanır, seçili hatlardaki en öncelikli/en eski bekleyen bilet atomik olarak
     * bu odaya alınır. Aynı anda iki oda basarsa her biri farklı bilet alır.
     */
    private function next(string $partner, string $branch, object $b, string $by, int $now): array
    {
        [$settings] = $this->settings($partner, $branch);
        $room = self::room($settings, $b->room ?? '');
        $lines = [];
        foreach ((array)($b->lines ?? []) as $l) { try { $lines[] = self::line($settings, $l); } catch (RuntimeException) {} }
        if (!$lines) $lines = array_column($settings['lines'], 'k');
        $day = self::today($now);
        $this->db->prepare("UPDATE queue_ticket SET status='done', done_at=?, serving_at=COALESCE(serving_at,called_at) WHERE partner_id=? AND branch_id=? AND day=? AND room=? AND status IN ('called','serving')")
            ->execute([$now, $partner, $branch, $day, $room]);
        $claim = bin2hex(random_bytes(8));
        $in = implode(',', array_fill(0, count($lines), '?'));
        $u = $this->db->prepare("UPDATE queue_ticket SET status='called', room=?, staff=?, called_at=?, claim=? WHERE partner_id=? AND branch_id=? AND day=? AND status='waiting' AND line IN ($in)
            ORDER BY priority DESC, created_at, num LIMIT 1");
        $u->execute([$room, $by, $now, $claim, $partner, $branch, $day, ...$lines]);
        $this->bump($partner, $branch, $now);
        if ($u->rowCount() === 0) return ['called' => null, 'message' => 'Bekleyen hasta yok.'];
        $q = $this->db->prepare('SELECT line,num,id FROM queue_ticket WHERE claim=? AND partner_id=?');
        $q->execute([$claim, $partner]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return ['called' => ['id' => $r['id'], 'label' => self::label($r['line'], (int)$r['num']), 'room' => $room]];
    }

    private static function room(array $settings, mixed $room): string
    {
        $room = trim((string)$room);
        if (!in_array($room, $settings['rooms'], true)) throw new RuntimeException('Oda veya masa seçin.', 422);
        return $room;
    }

    /** Tek bilet üzerinde durum değişikliği; geçersiz geçişler (ör. tamamlanmış bileti çağırma) reddedilir. */
    private function move(string $partner, string $branch, string $action, object $b, string $by, int $now): array
    {
        $id = (string)($b->id ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new RuntimeException('Bilet seçin.', 422);
        [$settings] = $this->settings($partner, $branch);
        $from = match ($action) {
            'call' => ['waiting'], 'recall' => ['called', 'serving'], 'serve' => ['called'], 'done' => ['called', 'serving'],
            'noshow' => ['called'], 'cancel' => ['waiting', 'called'], 'requeue' => ['noshow', 'cancel', 'called'], 'urgent' => ['waiting'], 'transfer' => ['waiting', 'called', 'serving', 'done'],
        };
        $in = implode(',', array_fill(0, count($from), '?'));
        $where = " WHERE id=? AND partner_id=? AND branch_id=? AND day=? AND status IN ($in)";
        $args = [$id, $partner, $branch, self::today($now), ...$from];
        if ($action === 'transfer') {
            // Başka hatta aktar (ör. muayene bitti → ödeme): yeni hatta yeni numara alır, eski bilet tamamlanır; sahibi aynı takip bağlantısıyla izler.
            $to = self::line($settings, $b->line ?? '');
            $this->db->beginTransaction();
            try {
                // Satır kilidi: aynı bileti aynı anda iki kişi aktarırsa yalnız biri yeni numara üretir; aktarılmış bilet (claim=moved) tekrar aktarılamaz.
                $old = $this->db->prepare('SELECT * FROM queue_ticket'.$where." AND claim<>'moved' FOR UPDATE");
                $old->execute($args);
                $o = $old->fetch(PDO::FETCH_ASSOC);
                if (!$o) throw new RuntimeException('Bilet bu işlem için uygun değil (durumu değişmiş olabilir).', 409);
                $this->db->prepare("UPDATE queue_ticket SET status='done', claim='moved', done_at=COALESCE(done_at,?), serving_at=COALESCE(serving_at,called_at) WHERE id=? AND partner_id=?")->execute([$now, $id, $partner]);
                $inc = $this->db->prepare('INSERT INTO queue_counter(partner_id,branch_id,day,line,n) VALUES (?,?,?,?,1) ON DUPLICATE KEY UPDATE n=LAST_INSERT_ID(n+1)');
                $inc->execute([$partner, $branch, $o['day'], $to]);
                $num = $inc->rowCount() === 1 ? 1 : (int)$this->db->lastInsertId();
                $nid = bin2hex(random_bytes(16));
                // Takip bağlantısı yeni bilete geçer: eski bilet rastgele yeni anahtarla kapanır, sahibi sayfayı yenilemeden yeni numarayı görür.
                $this->db->prepare('UPDATE queue_ticket SET track=? WHERE id=? AND partner_id=?')->execute([substr(bin2hex(random_bytes(11)), 0, 22), $id, $partner]);
                $this->db->prepare('INSERT INTO queue_ticket(id,partner_id,branch_id,day,line,num,status,priority,source,patient_id,pet,owner,note,issued_by,track,created_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$nid, $partner, $branch, $o['day'], $to, $num, 'waiting', 1, 'transfer', $o['patient_id'], $o['pet'], $o['owner'], $o['note'], $by, $o['track'], $now]);
                $this->bump($partner, $branch, $now);
                $this->db->commit();
            } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
            return ['ticket' => ['id' => $nid, 'label' => self::label($to, $num), 'line' => $to]];
        }
        [$sql, $pre] = match ($action) {
            'call' => ["status='called', room=?, staff=?, called_at=?, recalls=0", [self::room($settings, $b->room ?? ''), $by, $now]],
            'recall' => ['recalls=LEAST(recalls+1,250), called_at=?', [$now]],
            'serve' => ["status='serving', serving_at=?", [$now]],
            'done' => ["status='done', done_at=?, serving_at=COALESCE(serving_at,called_at)", [$now]],
            'noshow' => ["status='noshow', done_at=?", [$now]],
            'cancel' => ["status='cancel', done_at=?", [$now]],
            'requeue' => ["status='waiting', room='', staff='', called_at=NULL, serving_at=NULL, done_at=NULL, recalls=0, priority=GREATEST(priority,1)", []],
            'urgent' => ['priority=2', []],
        };
        $u = $this->db->prepare('UPDATE queue_ticket SET '.$sql.$where);
        $u->execute([...$pre, ...$args]);
        if ($u->rowCount() === 0) throw new RuntimeException('Bilet bu işlem için uygun değil (durumu değişmiş olabilir).', 409);
        $this->bump($partner, $branch, $now);
        return [];
    }

    private function saveSettings(array $actor, string $partner, string $branch, object $b, int $now): array
    {
        if (!self::manager($actor)) throw new RuntimeException('Sıramatik ayarlarını yalnız yöneticiler değiştirebilir.', 403);
        $s = self::cleanSettings($b->settings ?? []);
        // Bugün bekleyen veya odada olan hastası bulunan hat kaldırılamaz (o hastalar sırada kaybolurdu).
        $q = $this->db->prepare("SELECT DISTINCT line FROM queue_ticket WHERE partner_id=? AND branch_id=? AND day=? AND status IN ('waiting','called','serving')");
        $q->execute([$partner, $branch, self::today($now)]);
        $keep = array_column($s['lines'], 'k');
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $l) if (!in_array($l, $keep, true)) throw new RuntimeException('Bekleyen hastası olan hat kaldırılamaz. Önce bu hattaki hastaları tamamlayın veya aktarın.', 409);
        $this->db->prepare('INSERT INTO queue_state(partner_id,branch_id,settings,rev,updated_at) VALUES (?,?,?,2,?) ON DUPLICATE KEY UPDATE settings=VALUES(settings), rev=rev+1, updated_at=VALUES(updated_at)')
            ->execute([$partner, $branch, json_encode($s, JSON_UNESCAPED_UNICODE), $now]);
        return ['settings' => $s];
    }

    private function createScreen(array $actor, string $partner, string $branch, object $b, int $now): array
    {
        if (!self::manager($actor)) throw new RuntimeException('Ekran bağlantılarını yalnız yöneticiler oluşturabilir.', 403);
        $kind = ($b->kind ?? '') === 'kiosk' ? 'kiosk' : 'tv';
        $name = trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($b->name ?? '')) ?? '', 0, 60)) ?: ($kind === 'tv' ? 'Bekleme salonu ekranı' : 'Giriş kiosku');
        $c = $this->db->prepare('SELECT COUNT(*) FROM queue_screen WHERE partner_id=? AND branch_id=? AND revoked_at IS NULL');
        $c->execute([$partner, $branch]);
        if ((int)$c->fetchColumn() >= 10) throw new RuntimeException('Bir şubede en fazla 10 etkin ekran olabilir. Kullanmadığınızı kaldırın.', 409);
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $this->db->prepare('INSERT INTO queue_screen(id,partner_id,branch_id,kind,name,token_hash,created_by,created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([bin2hex(random_bytes(16)), $partner, $branch, $kind, $name, hash('sha256', $token, true), self::who($actor), $now]);
        return ['screen' => ['kind' => $kind, 'name' => $name, 'path' => ($kind === 'tv' ? '/sira/ekran/' : '/sira/kiosk/').$token]];
    }

    private function revokeScreen(array $actor, string $partner, string $branch, object $b): array
    {
        if (!self::manager($actor)) throw new RuntimeException('Ekran bağlantılarını yalnız yöneticiler kaldırabilir.', 403);
        $u = $this->db->prepare('UPDATE queue_screen SET revoked_at=UNIX_TIMESTAMP() WHERE id=? AND partner_id=? AND branch_id=? AND revoked_at IS NULL');
        $u->execute([(string)($b->id ?? ''), $partner, $branch]);
        if ($u->rowCount() === 0) throw new RuntimeException('Ekran bulunamadı.', 404);
        return [];
    }

    // ------------------------------------------------------------------ oturumsuz ekranlar (TV, kiosk, takip)
    /** Paket ve abonelik hâlâ geçerli mi? Abonelik biter veya özellik kapanırsa ekranlar kendiliğinden kapanır. */
    public function live(string $partner, int $now): bool
    {
        $day = self::today($now);
        $q = $this->db->prepare("SELECT s.kind, p.settings FROM clinic_subscription s LEFT JOIN clinic_package_settings p ON p.plan_id=s.plan_id
            WHERE s.partner_id=? AND s.starts_on<=? AND s.ends_on>=? ORDER BY (s.kind='upgrade') DESC, s.starts_on DESC, s.id DESC LIMIT 1");
        try {
            $a = $this->db->prepare('SELECT active FROM partner_account WHERE id=?');
            $a->execute([$partner]);
            if ((int)$a->fetchColumn() !== 1) return false;
            $q->execute([$partner, $day, $day]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                // Uygulamanın geri kalanıyla aynı kural: hiç abonelik kaydı olmayan (kurulum/eski) etkin bayi açıktır; kaydı olup süresi biten kapalıdır.
                $any = $this->db->prepare('SELECT 1 FROM clinic_subscription WHERE partner_id=? LIMIT 1');
                $any->execute([$partner]);
                return $any->fetchColumn() === false;
            }
        } catch (\PDOException) { return false; }
        $s = json_decode((string)$row['settings'], true);
        return !(is_array($s) && (($s['capabilities']['queue'] ?? true) === false));
    }

    /** @return array{0:array,1:string}|null [ekran satırı, durum] */
    public function screen(string $token, string $kind, int $now): ?array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{32}\z/', $token)) return null;
        self::ensure($this->db);
        $q = $this->db->prepare('SELECT id,partner_id,branch_id,kind,name,last_seen FROM queue_screen WHERE token_hash=? AND revoked_at IS NULL');
        $q->execute([hash('sha256', $token, true)]);
        $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!$s || $s['kind'] !== $kind || !$this->live((string)$s['partner_id'], $now)) return null;
        if ($s['last_seen'] === null || (int)$s['last_seen'] < $now - 30) $this->db->prepare('UPDATE queue_screen SET last_seen=? WHERE id=?')->execute([$now, $s['id']]);
        return $s;
    }

    /** TV ekranı verisi. Sürüm değişmediyse yalnız {same:true} döner. */
    public function display(array $screen, int $rev, int $now): array
    {
        $partner = (string)$screen['partner_id']; $branch = (string)$screen['branch_id'];
        [$settings, $cur] = $this->settings($partner, $branch);
        if ($rev > 0 && $rev === $cur) return ['same' => true, 'rev' => $cur, 'now' => $now];
        $day = self::today($now);
        $q = $this->db->prepare('SELECT id,line,num,status,priority,pet,owner,room,recalls,created_at,called_at FROM queue_ticket WHERE partner_id=? AND branch_id=? AND day=? AND status IN (\'waiting\',\'called\',\'serving\') ORDER BY created_at LIMIT 600');
        $q->execute([$partner, $branch, $day]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $show = static fn(array $r) => ['id' => $r['id'], 'label' => self::label($r['line'], (int)$r['num']), 'line' => $r['line'], 'room' => $r['room'],
            'pet' => $settings['showPet'] ? $r['pet'] : '', 'owner' => $settings['showOwner'] ? $r['owner'] : '', 'recalls' => (int)$r['recalls'], 'calledAt' => $r['called_at'] === null ? null : (int)$r['called_at']];
        $active = array_values(array_filter($rows, static fn($r) => $r['status'] !== 'waiting'));
        usort($active, static fn($a, $b) => ((int)$b['called_at']) <=> ((int)$a['called_at']));
        $waiting = array_values(array_filter($rows, static fn($r) => $r['status'] === 'waiting'));
        usort($waiting, static fn($a, $b) => [(int)$b['priority'], (int)$a['created_at'], (int)$a['num']] <=> [(int)$a['priority'], (int)$b['created_at'], (int)$b['num']]);
        $lines = [];
        foreach ($settings['lines'] as $l) {
            $w = array_values(array_filter($waiting, static fn($r) => $r['line'] === $l['k']));
            $lines[] = ['k' => $l['k'], 'name' => $l['name'], 'waiting' => count($w), 'next' => array_map(static fn($r) => self::label($r['line'], (int)$r['num']), array_slice($w, 0, 5))];
        }
        return ['rev' => $cur, 'now' => $now, 'clinic' => $this->clinicName($partner, $branch), 'settings' => ['voice' => $settings['voice'], 'chime' => $settings['chime'], 'lang' => $settings['lang'], 'ticker' => $settings['ticker']],
            'calls' => array_map($show, array_slice($active, 0, 8)), 'lines' => $lines];
    }

    /** Ekranda klinik adı; birden çok etkin şube varsa şube adı da eklenir ("Pati Klinik · Kuzey"). */
    private function clinicName(string $partner, string $branch): string
    {
        $q = $this->db->prepare('SELECT name FROM partner_account WHERE id=?');
        $q->execute([$partner]);
        $name = trim((string)$q->fetchColumn());
        $branches = $this->activeBranches($partner);
        $bn = '';
        foreach ($branches as $b) if ($b['id'] === $branch) $bn = trim($b['name']);
        if ($name === '') $name = $bn;
        elseif (count($branches) > 1 && $bn !== '' && $bn !== $name) $name .= ' · '.$bn;
        return mb_substr($name, 0, 80);
    }

    /** Kiosk: hasta sahibi hat seçer, numara alır. Aynı cihazdan dakikada 1, kiosk başına günde 400 bilet sınırı. */
    public function kioskIssue(array $screen, object $b, string $ip, int $now): array
    {
        $partner = (string)$screen['partner_id']; $branch = (string)$screen['branch_id'];
        [$settings] = $this->settings($partner, $branch);
        if (!$settings['kiosk']) throw new RuntimeException('Kiosktan numara alma şu an kapalı. Lütfen resepsiyona başvurun.', 403);
        $ipKey = substr(hash('sha256', $ip.'|'.$screen['id']), 0, 16);
        // Kiosk başına kısa kilit: aynı anda basılan iki dokunuş sınır denetimini birlikte geçemez.
        $lock = 'vzq:'.substr((string)$screen['id'], 0, 32);
        $got = $this->db->prepare('SELECT GET_LOCK(?, 3)');
        $got->execute([$lock]);
        if ((int)$got->fetchColumn() !== 1) throw new RuntimeException('Numaranız az önce verildi. Lütfen birkaç saniye bekleyin.', 429);
        try { return $this->kioskIssueLocked($screen, $b, $ipKey, $settings, $now); }
        finally { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }

    private function kioskIssueLocked(array $screen, object $b, string $ipKey, array $settings, int $now): array
    {
        $partner = (string)$screen['partner_id']; $branch = (string)$screen['branch_id'];
        $c = $this->db->prepare("SELECT SUM(kiosk_ip=? AND created_at>?), COUNT(*) FROM queue_ticket WHERE partner_id=? AND branch_id=? AND day=? AND source='kiosk'");
        $c->execute([$ipKey, $now - 20, $partner, $branch, self::today($now)]);
        [$recent, $total] = array_map('intval', $c->fetch(PDO::FETCH_NUM));
        if ($recent > 0) throw new RuntimeException('Numaranız az önce verildi. Lütfen birkaç saniye bekleyin.', 429);
        if ($total >= 400) throw new RuntimeException('Kiosk günlük sınırına ulaştı. Lütfen resepsiyona başvurun.', 429);
        $r = self::retry(fn() => $this->issue($partner, $branch, (object)['line' => $b->line ?? '', 'pet' => $b->pet ?? ''], 'kiosk', 'Kiosk', $ipKey, $now));
        $w = $this->db->prepare("SELECT COUNT(*) FROM queue_ticket WHERE partner_id=? AND branch_id=? AND day=? AND status='waiting' AND line=? AND id<>?");
        $w->execute([$partner, $branch, self::today($now), $r['ticket']['line'], $r['ticket']['id']]);
        return ['label' => $r['ticket']['label'], 'track' => $r['ticket']['track'], 'ahead' => (int)$w->fetchColumn()];
    }

    public function kioskInfo(array $screen, int $now): array
    {
        [$settings] = $this->settings((string)$screen['partner_id'], (string)$screen['branch_id']);
        return ['clinic' => $this->clinicName((string)$screen['partner_id'], (string)$screen['branch_id']), 'open' => $settings['kiosk'],
            'lines' => array_map(static fn($l) => ['k' => $l['k'], 'name' => $l['name']], $settings['lines'])];
    }

    /** Hasta sahibinin takip sayfası: yalnız kendi numarası, önündeki kişi sayısı, tahmini süre ve çağrıldığı oda. */
    public function track(string $track, int $now): ?array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{22}\z/', $track)) return null;
        self::ensure($this->db);
        $q = $this->db->prepare('SELECT id,partner_id,branch_id,day,line,num,status,priority,room,created_at FROM queue_ticket WHERE track=?');
        $q->execute([$track]);
        $t = $q->fetch(PDO::FETCH_ASSOC);
        if (!$t || $t['day'] !== self::today($now) || !$this->live((string)$t['partner_id'], $now)) return null;
        [$settings] = $this->settings((string)$t['partner_id'], (string)$t['branch_id']);
        $ahead = 0; $est = null; $lineName = '';
        foreach ($settings['lines'] as $l) if ($l['k'] === $t['line']) $lineName = $l['name'];
        if ($t['status'] === 'waiting') {
            $a = $this->db->prepare("SELECT COUNT(*) FROM queue_ticket WHERE partner_id=? AND branch_id=? AND day=? AND line=? AND status='waiting'
                AND (priority>? OR (priority=? AND (created_at<? OR (created_at=? AND num<?))))");
            $a->execute([$t['partner_id'], $t['branch_id'], $t['day'], $t['line'], $t['priority'], $t['priority'], $t['created_at'], $t['created_at'], $t['num']]);
            $ahead = (int)$a->fetchColumn();
            $per = 10;
            foreach ($settings['lines'] as $l) if ($l['k'] === $t['line']) $per = (int)$l['minutes'];
            $d = $this->db->prepare("SELECT done_at-serving_at FROM queue_ticket WHERE partner_id=? AND branch_id=? AND day=? AND line=? AND status='done' AND serving_at IS NOT NULL ORDER BY done_at DESC LIMIT 10");
            $d->execute([$t['partner_id'], $t['branch_id'], $t['day'], $t['line']]);
            $recent = array_map('intval', $d->fetchAll(PDO::FETCH_COLUMN));
            if (count($recent) >= 3) $per = max(2, min(90, (int)round(array_sum($recent) / count($recent) / 60)));
            $rooms = max(1, min(count($settings['rooms']), 4));
            $est = (int)ceil(($ahead + 1) * $per / $rooms);
        }
        return ['label' => self::label($t['line'], (int)$t['num']), 'line' => $lineName, 'status' => $t['status'], 'room' => $t['room'], 'ahead' => $ahead, 'est' => $est,
            'clinic' => $this->clinicName((string)$t['partner_id'], (string)$t['branch_id']), 'now' => $now];
    }

    /** 120 günden eski biletleri ve sayaçları siler (istatistik raporu son 120 güne bakar). */
    public function cleanup(int $now): void
    {
        $old = self::today($now - self::KEEP_DAYS * 86400);
        try {
            $this->db->prepare('DELETE FROM queue_ticket WHERE day<? LIMIT 20000')->execute([$old]);
            $this->db->prepare('DELETE FROM queue_counter WHERE day<? LIMIT 20000')->execute([$old]);
        } catch (\PDOException) {}
    }

    /** Hasta sahibi sayfaları için ui-copy sözlüğü (sabit etiketler çevrilir, kayıt içeriği olduğu gibi kalır). */
    public static function dict(string $lang): array
    {
        if ($lang === 'tr' || !in_array($lang, UiLocale::LANGUAGES, true)) return [];
        $f = dirname(__DIR__).'/public/ui-copy/'.$lang.'.json';
        return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    }

    /** Oturumsuz sayfa kabuğu (TV, kiosk, takip). İçerik /queue-screen.js ile çizilir; çeviriler sayfaya gömülür. */
    public static function page(string $mode, string $token, string $lang, array $strings): string
    {
        $dict = self::dict($lang);
        if (!$dict) $lang = 'tr';
        $tr = [];
        foreach ($strings as $s) $tr[$s] = $dict[$s] ?? $s;
        $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $title = ['tv' => 'Sıramatik', 'kiosk' => 'Sıra numarası al', 'track' => 'Sıra takibi'][$mode] ?? 'Sıramatik';
        $boot = json_encode(['mode' => $mode, 'token' => $token, 'lang' => $lang, 'tr' => $tr], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<!doctype html><html lang="'.$h($lang).'" dir="'.($lang === 'fa' ? 'rtl' : 'ltr').'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
            .'<meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#0f172a"><title>'.$h($tr[$title] ?? $title).'</title><link rel="stylesheet" href="/queue-screen.css?v=1"></head>'
            .'<body class="qs qs-'.$h($mode).'"><main id="qs" aria-live="polite"></main><script type="application/json" id="qs-boot">'.$boot.'</script><script type="module" src="/queue-screen.js?v=1"></script></body></html>';
    }
}
