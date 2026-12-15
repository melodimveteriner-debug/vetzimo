<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Büyükbaş / küçükbaş 3. ve 4. aşama:
 *  - Resmî bildirim bekleyenler listesi (doğum, ölüm, satış, kesim, alım, nakil, küpe yenileme) ve "bildirildi" işareti.
 *    Resmî sisteme otomatik gönderim YAPILMAZ; hekim / işletme kendi hesabıyla bildirip burada işaretler.
 *  - Damızlık satış belgesi: anlık görüntü (sonradan değişmez), herkese açık QR doğrulama, iptal.
 *  - 3 kuşak soy ağacı ve akrabalık uyarısı.
 *  - Ağıl / ahır sayımı: beklenen listeye karşı okutma, fark raporu; düşen küpe listesi.
 *  - RFID çubuk okuyucu / kantar dosyası ve sensör dosyası içe alma (tekrar yüklemede çift kayıt yok).
 *  - Kural tabanlı risk uyarıları (ketoz, güç doğum, düşük verim, uzun açık gün, ayıklama adayı ve sensör uyarıları).
 *  - Sürü soruları (VeBot): sade Türkçe soruya veritabanından yanıt.
 *  - Mera haritası ve otlatma planı.
 */
final class LivestockRecords
{
    public const OFFICIAL = ['dogum' => 'Doğum (yeni hayvan) bildirimi', 'olum' => 'Ölüm bildirimi', 'satis' => 'Satış / çıkış bildirimi', 'kesim' => 'Kesim bildirimi',
        'alim' => 'Alım / giriş bildirimi', 'nakil' => 'İşletmeler arası nakil', 'kupe' => 'Küpe yenileme / değişikliği'];
    public const OFFICIAL_DAYS = ['dogum' => 20, 'olum' => 7, 'satis' => 7, 'kesim' => 7, 'alim' => 7, 'nakil' => 7, 'kupe' => 7];
    public const METRICS = ['milk' => 'Süt (litre/gün)', 'weight' => 'Canlı ağırlık (kg)', 'activity' => 'Aktivite', 'rumination' => 'Geviş (dk/gün)', 'temp' => 'Vücut ısısı (°C)', 'conductivity' => 'Süt iletkenliği', 'steps' => 'Adım'];
    private static bool $ready = false;

    public function __construct(private readonly PDO $db, private readonly Livestock $lv) {}

    public function ensure(): void
    {
        if (self::$ready) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_official (
            partner_id CHAR(32) NOT NULL, ref VARCHAR(80) NOT NULL, farm_id CHAR(24) NOT NULL, animal_id CHAR(24) NULL, kind VARCHAR(8) NOT NULL, status VARCHAR(10) NOT NULL,
            receipt VARCHAR(60) NOT NULL DEFAULT '', note VARCHAR(300) NOT NULL DEFAULT '', done_by VARCHAR(120) NOT NULL DEFAULT '', done_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,ref), KEY lv_off_f(partner_id,farm_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_cert (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, animal_id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, code_hash CHAR(64) NOT NULL, code_tail CHAR(4) NOT NULL,
            snapshot MEDIUMTEXT NOT NULL, buyer VARCHAR(160) NOT NULL DEFAULT '', valid_until DATE NOT NULL, status VARCHAR(8) NOT NULL DEFAULT 'gecerli', revoke_reason VARCHAR(300) NOT NULL DEFAULT '',
            views INT NOT NULL DEFAULT 0, author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_cert_code(code_hash), KEY lv_cert_a(partner_id,animal_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_count (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, grp VARCHAR(80) NOT NULL DEFAULT '', status VARCHAR(6) NOT NULL DEFAULT 'acik',
            expected MEDIUMTEXT NOT NULL, seen MEDIUMTEXT NOT NULL, unknown TEXT NOT NULL, started_at DATETIME NOT NULL, finished_at DATETIME NULL, author VARCHAR(120) NOT NULL DEFAULT '',
            PRIMARY KEY(partner_id,id), KEY lv_count_f(partner_id,farm_id,status)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_tag_lost (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, animal_id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, side VARCHAR(8) NOT NULL DEFAULT '', note VARCHAR(300) NOT NULL DEFAULT '',
            reported_at DATETIME NOT NULL, reporter VARCHAR(120) NOT NULL DEFAULT '', resolved_at DATETIME NULL, resolved_by VARCHAR(120) NOT NULL DEFAULT '',
            PRIMARY KEY(partner_id,id), KEY lv_tl_f(partner_id,farm_id,resolved_at), KEY lv_tl_a(partner_id,animal_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_sensor (
            partner_id CHAR(32) NOT NULL, animal_id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, day DATE NOT NULL, metric VARCHAR(14) NOT NULL, value DECIMAL(12,3) NOT NULL,
            source VARCHAR(40) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, PRIMARY KEY(partner_id,animal_id,day,metric), KEY lv_sensor_f(partner_id,farm_id,day)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_pasture (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, name VARCHAR(120) NOT NULL, area_ha DECIMAL(10,3) NOT NULL DEFAULT 0, points TEXT NOT NULL,
            grass VARCHAR(120) NOT NULL DEFAULT '', capacity DECIMAL(10,1) NOT NULL DEFAULT 0, rest_days INT NOT NULL DEFAULT 30, water TINYINT(1) NOT NULL DEFAULT 0, notes VARCHAR(600) NOT NULL DEFAULT '',
            archived TINYINT(1) NOT NULL DEFAULT 0, author VARCHAR(120) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL, PRIMARY KEY(partner_id,id), KEY lv_pas_f(partner_id,farm_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_graze (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, pasture_id CHAR(24) NOT NULL, grp VARCHAR(80) NOT NULL DEFAULT '', head INT NOT NULL,
            start DATE NOT NULL, end DATE NULL, planned_end DATE NULL, note VARCHAR(300) NOT NULL DEFAULT '', author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), KEY lv_gr_p(partner_id,pasture_id,start)) $t");
        self::$ready = true;
    }

    private static function today(): string { return (new \DateTimeImmutable('today', new \DateTimeZone(Livestock::TZ)))->format('Y-m-d'); }
    private static function addDays(string $d, int $n): string { return (new \DateTimeImmutable(substr($d, 0, 10)))->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d'); }
    private static function days(string $a, string $b): int { return (int)(new \DateTimeImmutable(substr($a, 0, 10)))->diff(new \DateTimeImmutable(substr($b, 0, 10)))->format('%r%a'); }
    private static function in(array $x): string { return implode(',', array_fill(0, count($x), '?')); }
    private static function norm(string $s): string { return strtoupper(preg_replace('/[\s\-.]+/u', '', trim($s)) ?? ''); }

    /* ------------------------------------------------------------------ yönlendirme */

    public function clinicGet(string $p, array $a, ?string $branch, string $view, array $q): array
    {
        $this->ensure();
        return match ($view) {
            'official' => $this->official($p, $a, $branch, $q),
            'certs' => ['certs' => $this->certs($p, $a, $branch, (string)($q['animal'] ?? ''))],
            'cert' => $this->certPreview($p, $a, (string)($q['animal'] ?? '')),
            'pedigree' => $this->pedigree($p, $this->lv->animal($p, $a, (string)($q['animal'] ?? ''))),
            'counts' => $this->counts($p, $this->lv->farm($p, $a, (string)($q['farm'] ?? ''))),
            'count' => $this->countView($p, $a, (string)($q['id'] ?? '')),
            'lost' => ['lost' => $this->lostList($p, $this->lv->farm($p, $a, (string)($q['farm'] ?? ''))['id'])],
            'risk' => $this->risk($p, $this->lv->farm($p, $a, (string)($q['farm'] ?? ''))),
            'sensor' => $this->sensorView($p, $this->lv->animal($p, $a, (string)($q['animal'] ?? ''))),
            'ask' => $this->ask($p, $a, $branch, mb_substr((string)($q['q'] ?? ''), 0, 300)),
            'pasture' => $this->pastures($p, $this->lv->farm($p, $a, (string)($q['farm'] ?? ''))),
            default => throw new RuntimeException('Görünüm bulunamadı.', 404),
        };
    }

    public function clinicPost(string $p, array $a, string $op, object $b): array
    {
        $this->ensure();
        return match ($op) {
            'official.mark' => $this->officialMark($p, $a, $b),
            'official.unmark' => $this->officialUnmark($p, $a, $b),
            'official.days' => $this->officialDays($p, $a, $b),
            'cert.issue' => $this->certIssue($p, $a, $b),
            'cert.revoke' => $this->certRevoke($p, $a, $b),
            'count.start' => $this->countStart($p, $a, $b, null),
            'count.scan' => $this->countScan($p, $a, $b, null),
            'count.finish' => $this->countFinish($p, $a, $b, null),
            'lost.report' => $this->lostReport($p, $a, $b, null),
            'lost.resolve' => $this->lostResolve($p, $a, $b, null),
            'reader.import' => $this->readerImport($p, $a, $b, null),
            'sensor.import' => $this->sensorImport($p, $a, $b, null),
            'pasture.save' => $this->pastureSave($p, $a, $b, null),
            'graze.start' => $this->grazeStart($p, $a, $b, null),
            'graze.end' => $this->grazeEnd($p, $a, $b, null),
            default => throw new RuntimeException('İşlem bulunamadı.', 404),
        };
    }

    /** Çiftlik uygulaması: sayım, düşen küpe, okuyucu dosyası, mera. Yetki rol izinlerinden gelir. */
    public function fieldGet(array $m, string $view, array $q): array
    {
        $this->ensure();
        $p = $m['partner_id']; $farm = ['id' => $m['farm_id'], 'name' => $m['farm']];
        return match ($view) {
            'counts' => self::needF($m, 'count') ?? $this->counts($p, $farm),
            'count' => self::needF($m, 'count') ?? $this->countView($p, $m['actor'], (string)($q['id'] ?? ''), $m['farm_id']),
            'lost' => ['lost' => $this->lostList($p, $m['farm_id'])],
            'pasture' => $this->pastures($p, $farm),
            default => throw new RuntimeException('Görünüm bulunamadı.', 404),
        };
    }

    public function fieldPost(array $m, string $op, object $b): array
    {
        $this->ensure();
        $p = $m['partner_id']; $a = $m['actor'];
        $b->farm = $m['farm_id'];
        return match ($op) {
            'count.start' => self::needF($m, 'count') ?? $this->countStart($p, $a, $b, $m),
            'count.scan' => self::needF($m, 'count') ?? $this->countScan($p, $a, $b, $m),
            'count.finish' => self::needF($m, 'count') ?? $this->countFinish($p, $a, $b, $m),
            'lost.report' => $this->lostReport($p, $a, $b, $m),
            'reader.import' => self::needF($m, 'count') ?? $this->readerImport($p, $a, $b, $m),
            'graze.start' => self::needF($m, 'feed') ?? $this->grazeStart($p, $a, $b, $m),
            'graze.end' => self::needF($m, 'feed') ?? $this->grazeEnd($p, $a, $b, $m),
            default => throw new RuntimeException('İşlem bulunamadı.', 404),
        };
    }

    private static function needF(array $m, string $perm): ?array
    {
        if (empty($m['perms'][$perm])) throw new RuntimeException('Bu işlem için yetkiniz yok.', 403);
        return null;
    }

    /* ------------------------------------------------------------------ resmî bildirim listesi */

    private function officialSettings(string $p): array
    {
        $raw = $this->lv->one('SELECT data FROM lv_settings WHERE partner_id=?', [$p]);
        $set = $raw ? (json_decode($raw['data'], true) ?: []) : [];
        $days = self::OFFICIAL_DAYS;
        foreach ((array)($set['officialDays'] ?? []) as $k => $v) if (isset($days[$k]) && is_numeric($v)) $days[$k] = max(1, min(90, (int)$v));
        return ['days' => $days, 'since' => (string)($set['officialSince'] ?? '')];
    }

    private function officialDays(string $p, array $a, object $b): array
    {
        if (!in_array($a['role'] ?? '', ['dealer', 'branch'], true)) throw new RuntimeException('Bu ayarı yalnız yönetici değiştirir.', 403);
        $days = [];
        foreach (self::OFFICIAL_DAYS as $k => $def) $days[$k] = max(1, min(90, (int)($b->days->$k ?? $def)));
        $since = Livestock::day($b, 'since', false, 'Başlangıç');
        $this->lv->patchSettings($p, static function (array $s) use ($days, $since): array { $s['officialDays'] = $days; if ($since) $s['officialSince'] = $since; return $s; });
        return ['ok' => true];
    }

    /**
     * Bekleyen bildirimler kayıtlardan türetilir (ayrı bir kuyruk tutulmaz, kaçan olmaz): doğumla gelen hayvan, ölüm/satış/kesim
     * çıkışı, satın alma girişi, işletmeler arası nakil ve küpe değişikliği. Yapılanlar "bildirildi" ya da "gerekmez" işaretlenir.
     */
    private function official(string $p, array $a, ?string $branch, array $q): array
    {
        $cfg = $this->officialSettings($p);
        $today = self::today();
        $since = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string)($q['since'] ?? '')) ? $q['since'] : ($cfg['since'] ?: self::addDays($today, -120));
        [$w, $args] = $this->lv->branchSql($branch);
        $fw = ''; $fargs = [];
        if (($q['farm'] ?? '') !== '') { $f = $this->lv->farm($p, $a, (string)$q['farm']); $fw = ' AND f.id=?'; $fargs = [$f['id']]; }
        $items = [];
        $add = function (string $kind, string $ref, array $r, string $at, string $detail) use (&$items, $cfg, $today) {
            $due = self::addDays($at, $cfg['days'][$kind]);
            $items[$ref] = ['ref' => $ref, 'kind' => $kind, 'label' => self::OFFICIAL[$kind], 'at' => substr($at, 0, 10), 'due' => $due, 'late' => $due < $today, 'daysLeft' => self::days($today, $due),
                'animal' => $r['aid'] ?? null, 'tag' => $r['tag'] ?? '', 'name' => $r['aname'] ?? '', 'species' => $r['species'] ?? '', 'farm' => $r['farm'], 'farmId' => $r['fid'], 'regNo' => $r['reg_no'] ?? '', 'detail' => $detail];
        };
        $base = "FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=?$w$fw";
        $cols = 'a.id aid,a.tag,a.name aname,a.species,a.sex,a.birth,a.breed,a.dam_id,a.rfid,f.id fid,f.name farm,f.reg_no';
        foreach ($this->lv->all("SELECT $cols $base AND a.source='dogum' AND a.birth>=? LIMIT 5000", [$p, ...$args, ...$fargs, $since]) as $r)
            $add('dogum', 'dogum:'.$r['aid'], $r, $r['birth'], trim(($r['sex'] === 'E' ? 'Erkek' : 'Dişi').' · '.($r['breed'] ?: '').($r['tag'] ? '' : ' · küpe numarası girilmemiş')));
        foreach ($this->lv->all("SELECT $cols,a.status,a.status_at,a.status_note $base AND a.status IN ('oldu','satildi','kesim') AND a.status_at>=? LIMIT 5000", [$p, ...$args, ...$fargs, $since]) as $r)
            $add(['oldu' => 'olum', 'satildi' => 'satis', 'kesim' => 'kesim'][$r['status']], $r['status'].':'.$r['aid'], $r, $r['status_at'], mb_substr((string)$r['status_note'], 0, 120));
        foreach ($this->lv->all("SELECT $cols,a.arrived,a.source_farm $base AND a.source='satinalma' AND COALESCE(a.arrived,a.created_at)>=? LIMIT 5000", [$p, ...$args, ...$fargs, $since]) as $r)
            $add('alim', 'alim:'.$r['aid'], $r, $r['arrived'] ?: $since, $r['source_farm'] ? 'Geldiği işletme: '.$r['source_farm'] : '');
        foreach ($this->lv->all("SELECT e.id eid,e.at,e.data,$cols FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id
            WHERE e.partner_id=? AND e.kind='move' AND e.voided=0 AND e.at>=? AND JSON_EXTRACT(e.data,'$.toFarm') IS NOT NULL$w$fw LIMIT 3000", [$p, $since, ...$args, ...$fargs]) as $r) {
            $d = json_decode((string)$r['data'], true) ?: [];
            if (($d['fromFarm'] ?? '') === ($d['toFarm'] ?? '')) continue;
            $add('nakil', 'nakil:'.$r['eid'], $r, $r['at'], ($d['fromFarm'] ?? '').' → '.($d['toFarm'] ?? ''));
        }
        foreach ($this->lv->all("SELECT h.at,h.kind hk,h.old_value,h.new_value,h.reason,$cols FROM lv_tag_history h JOIN lv_animal a ON a.partner_id=h.partner_id AND a.id=h.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id
            WHERE h.partner_id=? AND h.at>=? AND h.old_value<>''$w$fw LIMIT 3000", [$p, $since, ...$args, ...$fargs]) as $r)
            $add('kupe', 'kupe:'.substr(hash('sha256', $r['aid'].'|'.$r['at'].'|'.$r['new_value'].'|'.$r['hk']), 0, 32), $r, $r['at'], ($r['hk'] === 'rfid' ? 'RFID ' : 'Küpe ').$r['old_value'].' → '.$r['new_value'].' · '.$r['reason']);
        $done = [];
        foreach (array_chunk(array_keys($items), 500) as $ch) foreach ($this->lv->all('SELECT ref,status,receipt,note,done_by,done_at FROM lv_official WHERE partner_id=? AND ref IN ('.self::in($ch).')', [$p, ...$ch]) as $r) $done[$r['ref']] = $r;
        $pending = []; $finished = [];
        foreach ($items as $ref => $it) {
            if (isset($done[$ref])) $finished[] = $it + ['status' => $done[$ref]['status'], 'receipt' => $done[$ref]['receipt'], 'note' => $done[$ref]['note'], 'doneBy' => $done[$ref]['done_by'], 'doneAt' => $done[$ref]['done_at']];
            else $pending[] = $it;
        }
        usort($pending, static fn($x, $y) => [$x['due'], $x['farm']] <=> [$y['due'], $y['farm']]);
        usort($finished, static fn($x, $y) => strcmp($y['doneAt'], $x['doneAt']));
        $byKind = [];
        foreach ($pending as $it) $byKind[$it['kind']] = ($byKind[$it['kind']] ?? 0) + 1;
        return ['pending' => $pending, 'done' => array_slice($finished, 0, 300), 'byKind' => $byKind, 'late' => count(array_filter($pending, static fn($x) => $x['late'])), 'kinds' => self::OFFICIAL,
            'days' => $cfg['days'], 'since' => $since, 'note' => 'VetZimo resmî sisteme otomatik bildirim göndermez. Bildirimi resmî sistemde kendi hesabınızla yapın, sonra burada “bildirildi” olarak işaretleyin.'];
    }

    private function officialMark(string $p, array $a, object $b): array
    {
        $refs = $b->refs ?? [];
        if (!is_array($refs) || !$refs || count($refs) > 500) throw new RuntimeException('İşaretlenecek kayıtları seçin (en çok 500).', 422);
        $status = in_array($b->status ?? '', ['bildirildi', 'gerekmez'], true) ? $b->status : 'bildirildi';
        $receipt = Livestock::str($b, 'receipt', 60); $note = Livestock::str($b, 'note', 300);
        if ($status === 'gerekmez' && $note === '') throw new RuntimeException('"Gerekmez" için kısa bir gerekçe yazın.', 422);
        $n = 0;
        foreach ($refs as $ref) {
            $ref = (string)$ref;
            if (!preg_match('/\A(dogum|oldu|satildi|kesim|alim|nakil|kupe):[a-f0-9]{24,32}\z/', $ref)) throw new RuntimeException('Kayıt geçersiz.', 422);
            [$kind, $id] = explode(':', $ref);
            $farm = null; $animal = null;
            if ($kind === 'nakil') { $e = $this->lv->one("SELECT animal_id,farm_id FROM lv_event WHERE partner_id=? AND id=? AND kind='move'", [$p, $id]); if ($e) { $animal = $e['animal_id']; $farm = $e['farm_id']; } }
            elseif ($kind === 'kupe') {
                $hit = null;
                foreach ($this->lv->all("SELECT h.animal_id,h.at,h.new_value,h.kind FROM lv_tag_history h WHERE h.partner_id=? AND h.old_value<>'' AND h.at>=?", [$p, self::addDays(self::today(), -400)]) as $h)
                    if (substr(hash('sha256', $h['animal_id'].'|'.$h['at'].'|'.$h['new_value'].'|'.$h['kind']), 0, 32) === $id) { $hit = $h; break; }
                if ($hit) { $animal = $hit['animal_id']; $farm = $this->lv->one('SELECT farm_id FROM lv_animal WHERE partner_id=? AND id=?', [$p, $animal])['farm_id'] ?? null; }
            } else { $r = $this->lv->one('SELECT id,farm_id FROM lv_animal WHERE partner_id=? AND id=?', [$p, $id]); if ($r) { $animal = $r['id']; $farm = $r['farm_id']; } }
            if (!$farm) throw new RuntimeException('Kayıt bulunamadı.', 404);
            $this->lv->farm($p, $a, $farm);
            $k = ['oldu' => 'olum', 'satildi' => 'satis'][$kind] ?? $kind;
            $q = $this->db->prepare('INSERT INTO lv_official(partner_id,ref,farm_id,animal_id,kind,status,receipt,note,done_by,done_at) VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),receipt=VALUES(receipt),note=VALUES(note),done_by=VALUES(done_by),done_at=VALUES(done_at)');
            $q->execute([$p, $ref, $farm, $animal, $k, $status, $receipt, $note, Livestock::who($a), Livestock::now()]);
            $n++;
        }
        $this->lv->audit($p, $a, 'official.mark', (string)$n, $status.($receipt ? ' · '.$receipt : ''));
        return ['marked' => $n];
    }

    private function officialUnmark(string $p, array $a, object $b): array
    {
        $r = $this->lv->one('SELECT * FROM lv_official WHERE partner_id=? AND ref=?', [$p, (string)($b->ref ?? '')]);
        if (!$r) throw new RuntimeException('Kayıt bulunamadı.', 404);
        $this->lv->farm($p, $a, $r['farm_id']);
        $this->db->prepare('DELETE FROM lv_official WHERE partner_id=? AND ref=?')->execute([$p, $r['ref']]);
        $this->lv->audit($p, $a, 'official.unmark', $r['ref']);
        return ['ok' => true];
    }

    /* ------------------------------------------------------------------ damızlık satış belgesi */

    private function snapshot(string $p, array $an): array
    {
        $now = Livestock::now(); $today = self::today();
        $wd = $this->lv->withdrawal($p, $an['id'], $now);
        $vac = $this->lv->all("SELECT at,data FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='vaccine' AND voided=0 AND at>=? ORDER BY at DESC LIMIT 20", [$p, $an['id'], self::addDays($today, -400)]);
        $vacs = array_map(static function ($e) { $d = json_decode((string)$e['data'], true) ?: []; return ['at' => substr($e['at'], 0, 10), 'name' => (string)($d['product'] ?? $d['name'] ?? $d['vaccine'] ?? 'Aşı')]; }, $vac);
        foreach ($this->lv->all("SELECT at,product_name FROM lv_admin WHERE partner_id=? AND animal_id=? AND voided=0 AND skipped=0 AND at>=? AND (LOWER(product_name) LIKE '%aşı%' OR LOWER(product_name) LIKE '%vaccine%' OR LOWER(product_name) LIKE '%şap%') ORDER BY at DESC LIMIT 20", [$p, $an['id'], self::addDays($today, -400)]) as $r)
            $vacs[] = ['at' => substr($r['at'], 0, 10), 'name' => $r['product_name']];
        usort($vacs, static fn($x, $y) => strcmp($y['at'], $x['at']));
        $treat = $this->lv->all("SELECT DATE(at) at,product_name name,milk_until,meat_until FROM lv_admin WHERE partner_id=? AND animal_id=? AND voided=0 AND skipped=0 AND at>=? ORDER BY at DESC LIMIT 20", [$p, $an['id'], self::addDays($today, -60)]);
        $repro = $an['sex'] === 'D' ? $this->lv->reproState($p, $an['id'], $an) : null;
        $w = $this->lv->one("SELECT at,num FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='weight' AND voided=0 ORDER BY at DESC LIMIT 1", [$p, $an['id']]);
        $dam = $an['dam_id'] ? $this->lv->one('SELECT tag,name,breed FROM lv_animal WHERE partner_id=? AND id=?', [$p, $an['dam_id']]) : null;
        $open = (int)$this->lv->one("SELECT COUNT(*) n FROM lv_case WHERE partner_id=? AND animal_id=? AND status<>'kapandi'", [$p, $an['id']])['n'];
        $labs = $this->lv->all("SELECT test,taken,status,result FROM lv_lab WHERE partner_id=? AND animal_id=? AND taken>=? ORDER BY taken DESC LIMIT 10", [$p, $an['id'], self::addDays($today, -365)]);
        $clinic = $this->lv->one('SELECT name,phone,city FROM partner_account WHERE id=?', [$p]);
        return [
            'animal' => ['tag' => $an['tag'], 'rfid' => $an['rfid'], 'name' => $an['name'], 'species' => Livestock::SPECIES[$an['species']] ?? $an['species'], 'breed' => $an['breed'], 'sex' => $an['sex'] === 'E' ? 'Erkek' : 'Dişi',
                'birth' => $an['birth'], 'color' => $an['color'], 'lactation' => (int)$an['lactation'], 'sire' => $an['sire'], 'dam' => $dam ? trim(($dam['tag'] ?: $dam['name']).' '.$dam['breed']) : ''],
            'farm' => ['name' => $an['farm']['name'] ?? '', 'regNo' => $an['farm']['reg_no'] ?? ''],
            'vaccines' => array_slice($vacs, 0, 12), 'treatments' => $treat, 'labs' => array_map(static fn($l) => ['test' => $l['test'], 'taken' => substr($l['taken'], 0, 10), 'status' => $l['status'], 'result' => mb_substr((string)$l['result'], 0, 200)], $labs),
            'withdrawal' => ['milk' => $wd['milk']['active'] ? ($wd['milk']['until'] ?: 'bilinmiyor') : null, 'meat' => $wd['meat']['active'] ? ($wd['meat']['until'] ?: 'bilinmiyor') : null],
            'repro' => $repro ? ['label' => $repro['label'], 'pregnant' => (bool)$repro['pregnant'], 'expected' => $repro['expected'], 'lastCalving' => $repro['lastCalving'] ? substr($repro['lastCalving'], 0, 10) : null, 'lastInsem' => $repro['lastInsem'] ? substr($repro['lastInsem'], 0, 10) : null] : null,
            'weight' => $w ? ['kg' => (float)$w['num'], 'at' => substr($w['at'], 0, 10)] : null, 'openCases' => $open,
            'clinic' => ['name' => $clinic['name'] ?? '', 'phone' => $clinic['phone'] ?? '', 'city' => $clinic['city'] ?? ''], 'issued' => $now,
        ];
    }

    private function certPreview(string $p, array $a, string $animal): array
    {
        $an = $this->lv->animal($p, $a, $animal);
        $s = $this->snapshot($p, $an);
        $warn = [];
        if ($s['withdrawal']['meat']) $warn[] = 'Et arınması sürüyor ('.$s['withdrawal']['meat'].'): belgede açıkça yazılır; kesime sevk edilemez.';
        if ($s['withdrawal']['milk']) $warn[] = 'Süt arınması sürüyor ('.$s['withdrawal']['milk'].').';
        if ($s['openCases']) $warn[] = 'Açık vaka var ('.$s['openCases'].').';
        if (!LivestockHerd::tagValid($an['species'], $an['tag'])) $warn[] = 'Küpe numarası resmî biçime uymuyor.';
        return ['snapshot' => $s, 'warnings' => $warn, 'certs' => $this->certs($p, $a, null, $an['id'])];
    }

    private function certs(string $p, array $a, ?string $branch, string $animal): array
    {
        if ($animal !== '') { $this->lv->animal($p, $a, $animal); $rows = $this->lv->all('SELECT c.id,c.animal_id,c.code_tail,c.buyer,c.valid_until,c.status,c.revoke_reason,c.views,c.author,c.created_at,a.tag FROM lv_cert c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id WHERE c.partner_id=? AND c.animal_id=? ORDER BY c.created_at DESC', [$p, $animal]); }
        else {
            [$w, $args] = $this->lv->branchSql($branch);
            $rows = $this->lv->all("SELECT c.id,c.animal_id,c.code_tail,c.buyer,c.valid_until,c.status,c.revoke_reason,c.views,c.author,c.created_at,a.tag,f.name farm FROM lv_cert c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=?$w ORDER BY c.created_at DESC LIMIT 300", [$p, ...$args]);
        }
        return $rows;
    }

    /** Doğrulama kodu yalnız bir kez gösterilir (veritabanında özeti saklanır); belgede ve QR'da yer alır. */
    private function certIssue(string $p, array $a, object $b): array
    {
        $an = $this->lv->animal($p, $a, (string)($b->animal ?? ''));
        if ($an['status'] !== 'aktif') throw new RuntimeException('Çıkışı yapılmış hayvana satış belgesi düzenlenemez.', 422);
        $s = $this->snapshot($p, $an);
        $s['statement'] = Livestock::str($b, 'statement', 1500) ?: 'Muayenemde klinik olarak sağlıklı bulunmuştur.';
        $s['vet'] = Livestock::who($a);
        $s['buyer'] = Livestock::str($b, 'buyer', 160);
        $days = max(1, min(90, (int)($b->days ?? 30)));
        $code = strtoupper(substr(strtr(base64_encode(random_bytes(12)), ['+' => '', '/' => '', '=' => '', 'O' => '', '0' => '', 'I' => '', 'l' => '', '1' => '']), 0, 12));
        if (strlen($code) < 12) $code = strtoupper(bin2hex(random_bytes(6)));
        $id = Livestock::id();
        $until = self::addDays(self::today(), $days);
        $s['validUntil'] = $until; $s['id'] = $id;
        $this->db->prepare('INSERT INTO lv_cert(partner_id,id,animal_id,farm_id,code_hash,code_tail,snapshot,buyer,valid_until,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $an['id'], $an['farm_id'], hash('sha256', $code), substr($code, -4), json_encode($s, JSON_UNESCAPED_UNICODE), $s['buyer'], $until, Livestock::who($a), Livestock::now()]);
        $this->lv->audit($p, $a, 'cert.issue', $id, (string)$an['tag']);
        return ['id' => $id, 'code' => $code, 'url' => '/belge-dogrula#k='.$code, 'snapshot' => $s];
    }

    private function certRevoke(string $p, array $a, object $b): array
    {
        $c = $this->lv->one('SELECT * FROM lv_cert WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$c) throw new RuntimeException('Belge bulunamadı.', 404);
        $this->lv->farm($p, $a, $c['farm_id']);
        $this->db->prepare("UPDATE lv_cert SET status='iptal',revoke_reason=? WHERE partner_id=? AND id=?")->execute([Livestock::str($b, 'reason', 300, true, 'İptal gerekçesi'), $p, $c['id']]);
        $this->lv->audit($p, $a, 'cert.revoke', $c['id']);
        return ['ok' => true];
    }

    /** Herkese açık doğrulama (oturumsuz): yalnız belge anlık görüntüsü ve geçerlilik durumu döner. */
    public function verify(string $code): array
    {
        $this->lv->ensure(); $this->ensure();
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if (strlen($code) < 10 || strlen($code) > 24) throw new RuntimeException('Doğrulama kodu geçersiz.', 404);
        $c = $this->lv->one('SELECT * FROM lv_cert WHERE code_hash=?', [hash('sha256', $code)]);
        if (!$c) throw new RuntimeException('Bu kodla kayıtlı belge bulunamadı. Kodu kontrol edin.', 404);
        $this->db->prepare('UPDATE lv_cert SET views=views+1 WHERE partner_id=? AND id=?')->execute([$c['partner_id'], $c['id']]);
        $s = json_decode($c['snapshot'], true) ?: [];
        $buyer = (string)($s['buyer'] ?? '');
        if ($buyer !== '') $s['buyer'] = mb_substr($buyer, 0, 1).str_repeat('*', max(2, mb_strlen($buyer) - 2)).mb_substr($buyer, -1);
        $state = $c['status'] === 'iptal' ? 'iptal' : ($c['valid_until'] < self::today() ? 'suresi_doldu' : 'gecerli');
        return ['status' => $state, 'statusLabel' => ['gecerli' => 'Geçerli belge', 'iptal' => 'İptal edilmiş belge', 'suresi_doldu' => 'Geçerlilik süresi dolmuş belge'][$state],
            'revokeReason' => $state === 'iptal' ? $c['revoke_reason'] : '', 'validUntil' => $c['valid_until'], 'issued' => $c['created_at'], 'snapshot' => $s, 'tail' => $c['code_tail']];
    }

    /* ------------------------------------------------------------------ soy ağacı */

    /**
     * 3 kuşak geriye: anne çizgisi kayıtlı hayvanlardan; baba, küpe/ad eşleşirse kayıtlı erkek hayvandan (eşleşmezse yalnız ad/sperma kodu).
     * Ortak ata varsa akrabalık uyarısı ve yaklaşık akrabalık katsayısı (Wright yol yöntemi, ortak atanın kendi F'si 0 sayılır).
     */
    public function pedigree(string $p, array $an): array
    {
        $cache = [];
        $byKey = [];
        $load = function (?string $id) use ($p, &$cache): ?array {
            if (!$id) return null;
            if (!array_key_exists($id, $cache)) $cache[$id] = $this->lv->one('SELECT id,tag,name,breed,sex,birth,sire,dam_id,farm_id,status FROM lv_animal WHERE partner_id=? AND id=?', [$p, $id]);
            return $cache[$id];
        };
        $sireOf = function (string $sire) use ($p, &$byKey): ?array {
            $k = self::norm($sire);
            if ($k === '') return null;
            if (!array_key_exists($k, $byKey)) {
                $r = $this->lv->one("SELECT id,tag,name,breed,sex,birth,sire,dam_id,farm_id,status FROM lv_animal WHERE partner_id=? AND sex='E' AND (tag=? OR rfid=?) LIMIT 1", [$p, $k, $k]);
                if (!$r) $r = $this->lv->one("SELECT id,tag,name,breed,sex,birth,sire,dam_id,farm_id,status FROM lv_animal WHERE partner_id=? AND sex='E' AND name=? LIMIT 1", [$p, trim($sire)]);
                $byKey[$k] = $r;
            }
            return $byKey[$k];
        };
        $node = function (?array $r, int $depth, string $label, string $path) use (&$node, $load, $sireOf): ?array {
            if (!$r) return null;
            $n = ['id' => $r['id'] ?? null, 'tag' => $r['tag'] ?? '', 'name' => $r['name'] ?? '', 'breed' => $r['breed'] ?? '', 'birth' => $r['birth'] ?? null, 'sex' => $r['sex'] ?? '', 'label' => $label, 'path' => $path, 'registered' => isset($r['id']), 'status' => $r['status'] ?? ''];
            if ($depth >= 3) return $n;
            $dam = $load($r['dam_id'] ?? null);
            $sireName = trim((string)($r['sire'] ?? ''));
            $sire = $sireName !== '' ? ($sireOf($sireName) ?? ['tag' => '', 'name' => $sireName, 'sex' => 'E']) : null;
            $n['dam'] = $node($dam, $depth + 1, $depth === 0 ? 'Anne' : ($depth === 1 ? 'Büyükanne' : 'Büyük büyükanne'), $path.'D');
            $n['sire'] = $node($sire, $depth + 1, $depth === 0 ? 'Baba' : ($depth === 1 ? 'Büyükbaba' : 'Büyük büyükbaba'), $path.'S');
            return $n;
        };
        $tree = $node($an, 0, 'Hayvan', '');
        // Ortak atalar: babanın ve annenin taraflarında aynı kimlik (kayıtlı) ya da aynı baba adı.
        $collect = static function (?array $n, int $gen, array &$out) use (&$collect) {
            if (!$n) return;
            $key = $n['id'] ?? ('ad:'.self::norm($n['name'] ?: $n['tag']));
            if ($gen > 0 && $key !== 'ad:') $out[$key][] = ['gen' => $gen, 'label' => $n['tag'] ?: $n['name']];
            $collect($n['dam'] ?? null, $gen + 1, $out); $collect($n['sire'] ?? null, $gen + 1, $out);
        };
        $sideD = []; $sideS = [];
        $collect($tree['dam'] ?? null, 1, $sideD); $collect($tree['sire'] ?? null, 1, $sideS);
        $common = []; $f = 0.0;
        foreach ($sideD as $k => $dl) if (isset($sideS[$k])) foreach ($dl as $d) foreach ($sideS[$k] as $s) {
            $f += 0.5 ** ($d['gen'] + $s['gen'] - 1);
            $common[$k] = ['label' => $d['label'], 'damGen' => $d['gen'], 'sireGen' => $s['gen']];
        }
        $young = $this->lv->all('SELECT id,tag,name,sex,birth,status FROM lv_animal WHERE partner_id=? AND dam_id=? ORDER BY birth DESC LIMIT 30', [$p, $an['id']]);
        $sibs = $an['dam_id'] ? $this->lv->all('SELECT id,tag,name,sex,birth,status FROM lv_animal WHERE partner_id=? AND dam_id=? AND id<>? ORDER BY birth DESC LIMIT 30', [$p, $an['dam_id'], $an['id']]) : [];
        if ($an['sex'] === 'E' && ($an['tag'] || $an['name'])) {
            $keys = array_filter([self::norm((string)$an['tag']), trim((string)$an['name'])]);
            $young = array_merge($young, $this->lv->all('SELECT id,tag,name,sex,birth,status FROM lv_animal WHERE partner_id=? AND sire IN ('.self::in($keys).') ORDER BY birth DESC LIMIT 60', [$p, ...array_values($keys)]));
        }
        return ['tree' => $tree, 'common' => array_values($common), 'inbreeding' => round($f * 100, 2), 'offspring' => $young, 'siblings' => $sibs,
            'note' => $common ? 'Anne ve baba tarafında ortak ata var: akrabalık yetiştirmesi. Eşleştirmede farklı boğa/koç seçin.' : ''];
    }

    /* ------------------------------------------------------------------ ağıl / ahır sayımı ve düşen küpe */

    private function counts(string $p, array $farm): array
    {
        $rows = $this->lv->all('SELECT id,grp,status,started_at,finished_at,author,JSON_LENGTH(expected) expected,JSON_LENGTH(seen) seen,JSON_LENGTH(unknown) unknown FROM lv_count WHERE partner_id=? AND farm_id=? ORDER BY started_at DESC LIMIT 50', [$p, $farm['id']]);
        $groups = array_column($this->lv->all("SELECT grp, COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' GROUP BY grp ORDER BY grp", [$p, $farm['id']]), 'n', 'grp');
        return ['counts' => $rows, 'groups' => $groups, 'lost' => $this->lostList($p, $farm['id'])];
    }

    private function countRow(string $p, array $a, string $id, ?string $farmLock = null, bool $lock = false): array
    {
        $c = $this->lv->one('SELECT * FROM lv_count WHERE partner_id=? AND id=?'.($lock ? ' FOR UPDATE' : ''), [$p, $id]);
        if (!$c || ($farmLock !== null && $c['farm_id'] !== $farmLock)) throw new RuntimeException('Sayım bulunamadı.', 404);
        if ($farmLock === null) $this->lv->farm($p, $a, $c['farm_id']);
        return $c;
    }

    private function countStart(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $m ? ['id' => $m['farm_id']] : $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $grp = Livestock::str($b, 'group', 80);
        // İşletme satırı kilidi: aynı grup için aynı anda iki açık sayım başlatılmaz.
        $this->lv->one('SELECT id FROM lv_farm WHERE partner_id=? AND id=? FOR UPDATE', [$p, $farm['id']]);
        $open = $this->lv->one("SELECT id FROM lv_count WHERE partner_id=? AND farm_id=? AND grp=? AND status='acik' FOR UPDATE", [$p, $farm['id'], $grp]);
        if ($open) return ['id' => $open['id'], 'existing' => true];
        $ids = array_column($this->lv->all("SELECT id FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif'".($grp !== '' ? ' AND grp=?' : '').' LIMIT 20000', [$p, $farm['id'], ...($grp !== '' ? [$grp] : [])]), 'id');
        if (!$ids) throw new RuntimeException('Bu grupta aktif hayvan yok.', 422);
        $id = Livestock::id();
        $this->db->prepare("INSERT INTO lv_count(partner_id,id,farm_id,grp,expected,seen,unknown,started_at,author) VALUES (?,?,?,?,?,'{}','[]',?,?)")->execute([$p, $id, $farm['id'], $grp, json_encode($ids), Livestock::now(), Livestock::who($a)]);
        return ['id' => $id, 'expected' => count($ids)];
    }

    /** Okutulan küpe / RFID: önce bu işletme, sonra bayinin diğer işletmeleri; bulunamazsa "tanınmayan" listesine. Aynı küpe ikinci kez sayılmaz. */
    private function countScan(string $p, array $a, object $b, ?array $m): array
    {
        $c = $this->countRow($p, $a, (string)($b->id ?? ''), $m['farm_id'] ?? null, true);
        if ($c['status'] !== 'acik') throw new RuntimeException('Sayım kapanmış.', 409);
        $codes = is_array($b->codes ?? null) ? $b->codes : [(string)($b->code ?? '')];
        if (count($codes) > 2000) throw new RuntimeException('Tek seferde en çok 2000 okuma gönderilebilir.', 422);
        $seen = json_decode($c['seen'], true) ?: []; $unknown = json_decode($c['unknown'], true) ?: [];
        $expected = array_flip(json_decode($c['expected'], true) ?: []);
        $out = [];
        foreach ($codes as $raw) {
            $code = self::norm((string)$raw);
            if ($code === '' || strlen($code) > 40) continue;
            $an = $this->lv->one('SELECT id,tag,name,farm_id,grp,status FROM lv_animal WHERE partner_id=? AND (tag=? OR rfid=?) LIMIT 1', [$p, $code, $code]);
            if (!$an) { if (!in_array($code, $unknown, true) && count($unknown) < 2000) $unknown[] = $code; $out[] = ['code' => $code, 'result' => 'tanınmadı']; continue; }
            $res = isset($seen[$an['id']]) ? 'tekrar' : (isset($expected[$an['id']]) ? 'tamam' : ($an['farm_id'] === $c['farm_id'] ? ($an['status'] !== 'aktif' ? 'cikisli' : 'baska_grup') : 'baska_isletme'));
            if (!isset($seen[$an['id']])) $seen[$an['id']] = Livestock::now();
            $out[] = ['code' => $code, 'result' => $res, 'tag' => $an['farm_id'] === $c['farm_id'] ? ($an['tag'] ?: $an['name']) : $code, 'group' => $an['farm_id'] === $c['farm_id'] ? $an['grp'] : ''];
        }
        $this->db->prepare('UPDATE lv_count SET seen=?,unknown=? WHERE partner_id=? AND id=?')->execute([json_encode($seen), json_encode(array_values($unknown)), $p, $c['id']]);
        return ['results' => $out, 'seen' => count(array_intersect_key($seen, $expected)), 'expected' => count($expected)];
    }

    private function countView(string $p, array $a, string $id, ?string $farm = null): array
    {
        $c = $this->countRow($p, $a, $id, $farm);
        $exp = json_decode($c['expected'], true) ?: []; $seen = json_decode($c['seen'], true) ?: [];
        $missing = array_values(array_diff($exp, array_keys($seen)));
        $extra = array_values(array_diff(array_keys($seen), $exp));
        $rows = static fn(array $ids, $self) => $ids ? $self->lv->all('SELECT id,tag,rfid,name,grp,farm_id,status FROM lv_animal WHERE partner_id=? AND id IN ('.self::in(array_slice($ids, 0, 3000)).')', [$p, ...array_slice($ids, 0, 3000)]) : [];
        $lost = array_column($this->lostList($p, $c['farm_id']), null, 'animal_id');
        $miss = array_map(static fn($r) => $r + ['tagLost' => isset($lost[$r['id']])], $rows($missing, $this));
        $ex = array_map(static fn($r) => ['id' => $r['id'], 'tag' => $r['farm_id'] === $c['farm_id'] ? ($r['tag'] ?: $r['name']) : '(başka işletme)', 'grp' => $r['farm_id'] === $c['farm_id'] ? $r['grp'] : '', 'otherFarm' => $r['farm_id'] !== $c['farm_id'], 'status' => $r['status']], $rows($extra, $this));
        return ['count' => ['id' => $c['id'], 'grp' => $c['grp'], 'status' => $c['status'], 'started' => $c['started_at'], 'finished' => $c['finished_at'], 'author' => $c['author']],
            'expected' => count($exp), 'found' => count($exp) - count($missing), 'missing' => $miss, 'extra' => $ex, 'unknown' => json_decode($c['unknown'], true) ?: []];
    }

    private function countFinish(string $p, array $a, object $b, ?array $m): array
    {
        $c = $this->countRow($p, $a, (string)($b->id ?? ''), $m['farm_id'] ?? null, true);
        if ($c['status'] !== 'acik') return $this->countView($p, $a, $c['id'], $m['farm_id'] ?? null);
        $this->db->prepare("UPDATE lv_count SET status='bitti',finished_at=? WHERE partner_id=? AND id=?")->execute([Livestock::now(), $p, $c['id']]);
        $this->lv->audit($p, $a, 'count.finish', $c['id']);
        return $this->countView($p, $a, $c['id'], $m['farm_id'] ?? null);
    }

    private function lostList(string $p, string $farm): array
    {
        $rows = $this->lv->all('SELECT l.id,l.animal_id,l.side,l.note,l.reported_at,l.reporter,a.tag,a.rfid,a.name,a.grp,a.species,
            (SELECT MAX(h.at) FROM lv_tag_history h WHERE h.partner_id=l.partner_id AND h.animal_id=l.animal_id) changed FROM lv_tag_lost l JOIN lv_animal a ON a.partner_id=l.partner_id AND a.id=l.animal_id
            WHERE l.partner_id=? AND l.farm_id=? AND l.resolved_at IS NULL ORDER BY l.reported_at DESC LIMIT 500', [$p, $farm]);
        foreach ($rows as &$r) $r['replaced'] = $r['changed'] !== null && $r['changed'] >= $r['reported_at'];
        return $rows;
    }

    private function lostReport(string $p, array $a, object $b, ?array $m): array
    {
        $id = (string)($b->animal ?? '');
        $an = $m ? $this->lv->one('SELECT id,farm_id FROM lv_animal WHERE partner_id=? AND id=? AND farm_id=?', [$p, $id, $m['farm_id']]) : $this->lv->animal($p, $a, $id);
        if (!$an) throw new RuntimeException('Hayvan bulunamadı.', 404);
        $this->lv->one('SELECT id FROM lv_animal WHERE partner_id=? AND id=? FOR UPDATE', [$p, $an['id']]);
        if ($this->lv->one('SELECT id FROM lv_tag_lost WHERE partner_id=? AND animal_id=? AND resolved_at IS NULL FOR UPDATE', [$p, $an['id']])) return ['ok' => true, 'existing' => true];
        $rid = Livestock::id();
        $this->db->prepare('INSERT INTO lv_tag_lost(partner_id,id,animal_id,farm_id,side,note,reported_at,reporter) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$p, $rid, $an['id'], $an['farm_id'], in_array($b->side ?? '', ['sol', 'sag', 'ikisi', 'rfid'], true) ? $b->side : '', Livestock::str($b, 'note', 300), Livestock::now(), Livestock::who($a)]);
        $this->lv->audit($p, $a, 'tag.lost', $an['id']);
        return ['id' => $rid];
    }

    private function lostResolve(string $p, array $a, object $b, ?array $m): array
    {
        $r = $this->lv->one('SELECT * FROM lv_tag_lost WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$r) throw new RuntimeException('Kayıt bulunamadı.', 404);
        $this->lv->farm($p, $a, $r['farm_id']);
        $this->db->prepare('UPDATE lv_tag_lost SET resolved_at=?,resolved_by=? WHERE partner_id=? AND id=?')->execute([Livestock::now(), Livestock::who($a), $p, $r['id']]);
        return ['ok' => true];
    }

    /* ------------------------------------------------------------------ okuyucu / kantar / sensör dosyaları */

    /** Satırdan RFID (15 hane ya da 3+12) ve isteğe bağlı ağırlık çıkarır. */
    public static function parseReaderLine(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || strlen($line) > 300) return null;
        $id = null;
        if (preg_match('/(?<!\d)(\d{3})[\s_]?(\d{12})(?!\d)/', $line, $m)) $id = $m[1].$m[2];
        elseif (preg_match('/\b(TR|tr)[\s\-]?(\d{6,14})\b/', $line, $m)) $id = 'TR'.$m[2];
        if (!$id) return null;
        $rest = str_replace($m[0], ' ', $line);
        $kg = null;
        if (preg_match_all('/(?<![\d:\/.\-])(\d{1,4}(?:[.,]\d{1,2})?)(?![\d:\/\-])\s*(kg)?/i', $rest, $mm, PREG_SET_ORDER)) {
            $cand = [];
            foreach ($mm as $x) {
                $v = (float)str_replace(',', '.', $x[1]);
                if ($v < 1 || $v > 2500) continue;
                $rank = !empty($x[2]) ? 0 : (preg_match('/[.,]/', $x[1]) ? 1 : ($v >= 5 ? 2 : 9));
                if ($rank < 9) $cand[] = [$rank, $v];
            }
            if ($cand) { usort($cand, static fn($p, $q) => $p[0] <=> $q[0]); $kg = $cand[0][1]; }
        }
        $at = null;
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', $line, $d)) $at = "$d[1]-$d[2]-$d[3] $d[4]:$d[5]";
        elseif (preg_match('/(\d{2})[.\/](\d{2})[.\/](\d{4})\s+(\d{2}):(\d{2})/', $line, $d)) $at = "$d[3]-$d[2]-$d[1] $d[4]:$d[5]";
        return ['id' => $id, 'kg' => $kg, 'at' => $at];
    }

    private function findAnimal(string $p, string $code, ?string $farm): ?array
    {
        $code = self::norm($code);
        if ($code === '') return null;
        return $this->lv->one('SELECT id,tag,rfid,name,farm_id,status,sex,species FROM lv_animal WHERE partner_id=? AND (rfid=? OR tag=?)'.($farm ? ' AND farm_id=?' : '').' LIMIT 1', [$p, $code, $code, ...($farm ? [$farm] : [])]);
    }

    /**
     * Çubuk okuyucu / kantar dışa aktarım dosyası (metin satırları). mode=weight: ağırlıkları tartım olarak kaydeder; mode=check: yalnız eşleştirir.
     * Her satır için işlem anahtarı dosya satırından türetilir: aynı dosya ikinci kez yüklenirse çift tartım oluşmaz.
     */
    private function readerImport(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $m ? $m['farm_id'] : $this->lv->farm($p, $a, (string)($b->farm ?? ''))['id'];
        $lines = $b->lines ?? [];
        if (!is_array($lines) || !$lines) throw new RuntimeException('Dosyada okunacak satır yok.', 422);
        if (count($lines) > 5000) throw new RuntimeException('Tek seferde en çok 5000 satır.', 422);
        $mode = ($b->mode ?? 'check') === 'weight' ? 'weight' : 'check';
        $day = Livestock::day($b, 'day', false) ?? self::today();
        $ok = 0; $dup = 0; $unknown = []; $rows = []; $skipped = 0;
        foreach ($lines as $i => $ln) {
            $r = self::parseReaderLine((string)$ln);
            if (!$r) { $skipped++; continue; }
            $an = $this->findAnimal($p, $r['id'], $farm);
            if (!$an) { if (count($unknown) < 500) $unknown[] = $r['id']; continue; }
            $rows[] = ['tag' => $an['tag'] ?: $an['name'], 'rfid' => $an['rfid'], 'kg' => $r['kg'], 'animal' => $an['id']];
            if ($mode === 'weight' && $r['kg'] !== null && $an['status'] === 'aktif') {
                $at = $r['at'] && $r['at'] <= Livestock::now() ? $r['at'] : $day.' 12:00';
                $op = 'rd'.substr(hash('sha256', $p.'|'.$an['id'].'|'.$at.'|'.$r['kg']), 0, 40);
                $res = $this->lv->post($a, (object)['op' => 'event.add', 'kind' => 'weight', 'animal' => $an['id'], 'at' => $at, 'kg' => $r['kg'], 'source' => 'tarti', 'scale' => 'Okuyucu dosyası', 'opKey' => $op, 'device' => 'okuyucu']);
                if (!empty($res['duplicate'])) $dup++; else $ok++;
            }
        }
        if ($mode === 'weight') $this->lv->audit($p, $a, 'reader.import', $farm, "$ok tartım, $dup tekrar");
        return ['mode' => $mode, 'matched' => count($rows), 'saved' => $ok, 'duplicate' => $dup, 'unknown' => array_values(array_unique($unknown)), 'skipped' => $skipped, 'rows' => array_slice($rows, 0, 1000)];
    }

    /**
     * Sensör / sürü yönetim yazılımı dışa aktarımı. Satırlar istemcide sütun eşleştirmesiyle gelir: {id, day, metric, value}.
     * Süt ve ağırlık olay olarak (arınma kuralıyla) yazılır; diğer ölçümler günlük sensör tablosuna (aynı gün + ölçüm tekrarı güncellenir).
     */
    private function sensorImport(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $m ? $m['farm_id'] : $this->lv->farm($p, $a, (string)($b->farm ?? ''))['id'];
        $rows = $b->rows ?? [];
        if (!is_array($rows) || !$rows) throw new RuntimeException('Aktarılacak satır yok.', 422);
        if (count($rows) > 10000) throw new RuntimeException('Tek seferde en çok 10.000 satır.', 422);
        $src = mb_substr(Livestock::str($b, 'source', 40) ?: 'Dosya', 0, 40);
        $saved = 0; $events = 0; $dup = 0; $problems = []; $cache = [];
        $ins = $this->db->prepare('INSERT INTO lv_sensor(partner_id,animal_id,farm_id,day,metric,value,source,created_at) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value),source=VALUES(source)');
        $today = self::today();
        foreach ($rows as $i => $r) {
            $n = $i + 2;
            if (!is_object($r)) { $problems[] = ['row' => $n, 'msg' => 'Satır okunamadı.']; continue; }
            $code = self::norm((string)($r->id ?? ''));
            $an = $cache[$code] ??= $this->findAnimal($p, $code, $farm);
            if (!$an) { $problems[] = ['row' => $n, 'msg' => 'Hayvan bulunamadı: '.$code]; continue; }
            $metric = (string)($r->metric ?? '');
            if (!isset(self::METRICS[$metric])) { $problems[] = ['row' => $n, 'msg' => 'Ölçüm türü tanınmadı.']; continue; }
            $val = str_replace(',', '.', trim((string)($r->value ?? '')));
            if (!is_numeric($val)) { $problems[] = ['row' => $n, 'msg' => 'Değer sayı değil.']; continue; }
            $v = (float)$val;
            $d = (string)($r->day ?? '');
            if (preg_match('/\A(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})/', $d, $mm)) $d = sprintf('%04d-%02d-%02d', $mm[3], $mm[2], $mm[1]);
            $d = substr($d, 0, 10);
            if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)) || $d > $today || $d < self::addDays($today, -730)) { $problems[] = ['row' => $n, 'msg' => 'Tarih geçersiz.']; continue; }
            $lim = ['milk' => [0, 120], 'weight' => [1, 2500], 'activity' => [0, 100000], 'rumination' => [0, 1440], 'temp' => [30, 45], 'conductivity' => [0, 50], 'steps' => [0, 200000]][$metric];
            if ($v < $lim[0] || $v > $lim[1]) { $problems[] = ['row' => $n, 'msg' => self::METRICS[$metric].' aralık dışı: '.$v]; continue; }
            if ($an['status'] !== 'aktif') { $problems[] = ['row' => $n, 'msg' => 'Çıkışlı hayvan: '.$code]; continue; }
            if ($metric === 'milk' || $metric === 'weight') {
                try {
                    $res = $this->lv->post($a, (object)['op' => 'event.add', 'kind' => $metric, 'animal' => $an['id'], 'at' => $d.' 12:00', 'liters' => $v, 'kg' => $v, 'session' => 'gun', 'source' => $metric === 'milk' ? 'cihaz' : 'tarti', 'scale' => $src,
                        'opKey' => 'sn'.substr(hash('sha256', $p.'|'.$an['id'].'|'.$d.'|'.$metric), 0, 40), 'device' => 'sensor']);
                    if (!empty($res['duplicate'])) $dup++; else $events++;
                } catch (RuntimeException $e) { $problems[] = ['row' => $n, 'msg' => $e->getMessage()]; }
                continue;
            }
            $ins->execute([$p, $an['id'], $farm, $d, $metric, $v, $src, Livestock::now()]);
            $saved++;
        }
        $this->lv->audit($p, $a, 'sensor.import', $farm, "$saved ölçüm, $events olay");
        return ['saved' => $saved, 'events' => $events, 'duplicate' => $dup, 'problems' => array_slice($problems, 0, 300), 'problemCount' => count($problems)];
    }

    private function sensorView(string $p, array $an): array
    {
        $rows = $this->lv->all('SELECT day,metric,value FROM lv_sensor WHERE partner_id=? AND animal_id=? AND day>=? ORDER BY day', [$p, $an['id'], self::addDays(self::today(), -90)]);
        $out = [];
        foreach ($rows as $r) $out[$r['metric']][] = [$r['day'], (float)$r['value']];
        return ['series' => $out, 'metrics' => self::METRICS];
    }

    /* ------------------------------------------------------------------ risk uyarıları */

    /**
     * Kural tabanlı uyarılar; her uyarı gerekçeleriyle döner (kara kutu yok). Eşikler literatürdeki genel kabul görmüş değerlerdir:
     * ketoz (süt düşüşü ≥%20, BCS kaybı ≥0,75, geviş düşüşü ≥%20, yağ/protein >1,4), güç doğum (erken düve doğumu <22 ay, BCS ≥4, ikiz, önceki güç doğum),
     * düşük verim (aynı laktasyon grubunun ortalamasının %60'ı altı), uzun açık gün (>150 gün), tekrar eden tohumlama (≥3), ayıklama puanı (≥3),
     * sensör (aktivite ≥1,5 kat → kızgınlık; ısı ≥39,5 °C; iletkenlik artışı ≥%15 → mastitis), FAMACHA ≥4 (küçükbaş).
     */
    public function risk(string $p, array $farm): array
    {
        $today = self::today(); $now = Livestock::now();
        $animals = $this->lv->all("SELECT id,tag,name,species,sex,birth,lactation,grp FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' LIMIT 5000", [$p, $farm['id']]);
        if (!$animals) return ['alerts' => [], 'byType' => [], 'checked' => 0];
        $ids = array_column($animals, 'id');
        $fem = array_values(array_filter($animals, static fn($x) => $x['sex'] === 'D'));
        $evs = $fem ? $this->lv->reproEventsMany($p, array_column($fem, 'id')) : [];
        $set = $this->lv->settings($p);
        $milk = []; $bcs = []; $milkMeta = []; $mast = []; $hoof = []; $fam = []; $calvEase = []; $sensor = [];
        foreach (array_chunk($ids, 500) as $ch) {
            $in = self::in($ch);
            foreach ($this->lv->all("SELECT animal_id, DATE(at) d, SUM(num) l, MAX(JSON_EXTRACT(data,'$.fat')) fat, MAX(JSON_EXTRACT(data,'$.protein')) prot, MAX(JSON_EXTRACT(data,'$.scc')) scc FROM lv_event WHERE partner_id=? AND animal_id IN ($in) AND kind='milk' AND voided=0 AND at>=? GROUP BY animal_id, DATE(at)", [$p, ...$ch, self::addDays($today, -30)]) as $r) {
                $milk[$r['animal_id']][$r['d']] = (float)$r['l'];
                if ($r['fat'] !== null && $r['prot'] !== null && (float)$r['prot'] > 0) $milkMeta[$r['animal_id']]['fp'] = (float)$r['fat'] / (float)$r['prot'];
                if ($r['scc'] !== null) $milkMeta[$r['animal_id']]['scc'] = max($milkMeta[$r['animal_id']]['scc'] ?? 0, (float)$r['scc']);
            }
            foreach ($this->lv->all("SELECT animal_id, at, num FROM lv_event WHERE partner_id=? AND animal_id IN ($in) AND kind='bcs' AND voided=0 AND at>=? ORDER BY at", [$p, ...$ch, self::addDays($today, -400)]) as $r) $bcs[$r['animal_id']][] = [$r['at'], (float)$r['num']];
            foreach ($this->lv->all("SELECT animal_id, kind, COUNT(*) n FROM lv_event WHERE partner_id=? AND animal_id IN ($in) AND kind IN ('mastitis','hoof') AND voided=0 AND at>=? GROUP BY animal_id, kind", [$p, ...$ch, self::addDays($today, -365)]) as $r) { if ($r['kind'] === 'mastitis') $mast[$r['animal_id']] = (int)$r['n']; else $hoof[$r['animal_id']] = (int)$r['n']; }
            foreach ($this->lv->all("SELECT animal_id, MAX(num) n FROM lv_event WHERE partner_id=? AND animal_id IN ($in) AND kind='famacha' AND voided=0 AND at>=? GROUP BY animal_id", [$p, ...$ch, self::addDays($today, -30)]) as $r) $fam[$r['animal_id']] = (float)$r['n'];
            foreach ($this->lv->all("SELECT animal_id, MAX(JSON_EXTRACT(data,'$.ease')) e FROM lv_event WHERE partner_id=? AND animal_id IN ($in) AND kind='calving' AND voided=0 GROUP BY animal_id", [$p, ...$ch]) as $r) $calvEase[$r['animal_id']] = (int)$r['e'];
            foreach ($this->lv->all("SELECT animal_id, day, metric, value FROM lv_sensor WHERE partner_id=? AND animal_id IN ($in) AND day>=? ORDER BY day", [$p, ...$ch, self::addDays($today, -14)]) as $r) $sensor[$r['animal_id']][$r['metric']][$r['day']] = (float)$r['value'];
        }
        $avg = static function (array $byDay, string $from, string $to): ?float { $v = []; foreach ($byDay as $d => $x) if ($d >= $from && $d <= $to) $v[] = $x; return $v ? array_sum($v) / count($v) : null; };
        $alerts = [];
        $add = function (array $an, string $type, string $label, string $sev, array $why, string $do) use (&$alerts) {
            $alerts[] = ['animal' => $an['id'], 'tag' => $an['tag'] ?: $an['name'], 'grp' => $an['grp'], 'species' => $an['species'], 'type' => $type, 'label' => $label, 'severity' => $sev, 'reasons' => $why, 'suggest' => $do];
        };
        // Laktasyon grubuna göre son 7 gün süt ortalaması (düşük verim karşılaştırması)
        $recent = []; $states = [];
        foreach ($fem as $an) {
            $st = !empty($evs[$an['id']]) ? $this->lv->reproState($p, $an['id'], $an, false, $evs[$an['id']], $set) : null;
            $states[$an['id']] = $st;
            $m7 = isset($milk[$an['id']]) ? $avg($milk[$an['id']], self::addDays($today, -6), $today) : null;
            if ($m7 !== null && $st && $st['dim'] !== null && $st['dim'] >= 30 && $st['dim'] <= 250 && !$st['dry']) $recent[min(3, max(1, (int)$an['lactation']))][$an['id']] = $m7;
        }
        $grpAvg = [];
        foreach ($recent as $g => $v) if (count($v) >= 5) $grpAvg[$g] = array_sum($v) / count($v);
        foreach ($animals as $an) {
            $big = in_array($an['species'], ['sigir', 'manda'], true);
            $st = $states[$an['id']] ?? null;
            $dim = $st['dim'] ?? null;
            $ms = $milk[$an['id']] ?? [];
            // Ketoz / negatif enerji dengesi
            if ($an['sex'] === 'D' && $big && $dim !== null && $dim >= 3 && $dim <= 60) {
                $why = [];
                $a3 = $avg($ms, self::addDays($today, -2), $today); $p7 = $avg($ms, self::addDays($today, -9), self::addDays($today, -3));
                if ($a3 !== null && $p7 && $a3 < $p7 * 0.8) $why[] = 'Süt son 3 günde %'.round((1 - $a3 / $p7) * 100).' düştü';
                $b = $bcs[$an['id']] ?? [];
                if ($b && $st['lastCalving']) {
                    $before = null; $after = null;
                    foreach ($b as [$at, $v]) { if ($at <= $st['lastCalving']) $before = $v; else $after = $v; }
                    if ($before !== null && $after !== null && $before - $after >= 0.75) $why[] = 'Doğumdan sonra BCS '.$before.' → '.$after;
                }
                $ru = $sensor[$an['id']]['rumination'] ?? [];
                $r3 = $avg($ru, self::addDays($today, -2), $today); $r7 = $avg($ru, self::addDays($today, -9), self::addDays($today, -3));
                if ($r3 !== null && $r7 && $r3 < $r7 * 0.8) $why[] = 'Geviş süresi %'.round((1 - $r3 / $r7) * 100).' azaldı';
                if (($milkMeta[$an['id']]['fp'] ?? 0) > 1.4) $why[] = 'Süt yağı/protein oranı '.round($milkMeta[$an['id']]['fp'], 2).' (>1,4)';
                if ($why) $add($an, 'ketoz', 'Ketoz / enerji açığı riski', count($why) >= 2 ? 'yuksek' : 'orta', $why, 'İdrar/süt/kan keton testi yapın; iştah, işkembe hareketi ve ateş kontrolü. Gerekirse propilen glikol (hekim kararıyla).');
            }
            // Güç doğum
            if ($st && $st['expected'] && $st['expected'] <= self::addDays($today, 21) && $st['expected'] >= self::addDays($today, -3)) {
                $why = [];
                if ((int)$an['lactation'] === 0 && $an['birth'] && $big && self::days($an['birth'], $st['expected']) < 22 * 30.4) $why[] = 'İlk doğum ve doğumda yaşı '.round(self::days($an['birth'], $st['expected']) / 30.4).' ay (<22 ay)';
                $b = $bcs[$an['id']] ?? [];
                if ($b && end($b)[1] >= 4.0 && end($b)[0] >= self::addDays($today, -60)) $why[] = 'Yüksek kondisyon (BCS '.end($b)[1].')';
                foreach (array_reverse($evs[$an['id']] ?? []) as $e) if ($e['kind'] === 'pregcheck') { $d = json_decode((string)$e['data'], true) ?: []; if (($d['fetuses'] ?? 0) >= 2) $why[] = 'İkiz / çoğul gebelik'; break; }
                if (($calvEase[$an['id']] ?? 0) >= 3) $why[] = 'Önceki doğumda güç doğum (derece '.$calvEase[$an['id']].')';
                if ($why) $add($an, 'guc_dogum', 'Güç doğum riski', count($why) >= 2 ? 'yuksek' : 'orta', array_merge(['Beklenen doğum: '.$st['expected']], $why), 'Doğum bölmesine erken alın, gece gözetimi ve doğum kiti hazır olsun; hekime haber verin.');
            }
            // Düşük verim
            $g = min(3, max(1, (int)$an['lactation']));
            if (isset($recent[$g][$an['id']], $grpAvg[$g]) && $recent[$g][$an['id']] < $grpAvg[$g] * 0.6)
                $add($an, 'dusuk_verim', 'Düşük süt verimi', 'orta', ['Son 7 gün ortalaması '.round($recent[$g][$an['id']], 1).' L', 'Aynı laktasyon grubu ortalaması '.round($grpAvg[$g], 1).' L', 'Laktasyon günü '.$dim], 'Meme (CMT), ayak, BCS ve rasyon kontrolü; mastitis ve topallık taraması.');
            // Uzun açık gün ve tekrar eden tohumlama
            if ($an['sex'] === 'D' && $big && $st && !$st['pregnant'] && !$st['dry'] && $dim !== null && $dim > 150)
                $add($an, 'acik_gun', 'Uzun açık gün', $dim > 200 ? 'yuksek' : 'orta', ['Doğumdan bu yana '.$dim.' gün, gebe değil', 'Tohumlama sayısı '.(int)$st['insemCount']], 'Jinekolojik muayene (ovaryum kisti, endometritis), senkronizasyon protokolü değerlendirmesi.');
            if ($an['sex'] === 'D' && $st && !$st['pregnant'] && (int)$st['insemCount'] >= 3)
                $add($an, 'tekrar_tohum', 'Tekrar eden tohumlama', 'orta', [(int)$st['insemCount'].' tohumlamada gebelik yok'], 'Rahim enfeksiyonu, tohumlama zamanlaması ve sperma kalitesini kontrol edin.');
            // Ayıklama adayı puanı
            $score = 0; $why = [];
            if (($mast[$an['id']] ?? 0) >= 3) { $score += 2; $why[] = 'Son 1 yılda '.$mast[$an['id']].' mastitis'; }
            if (($hoof[$an['id']] ?? 0) >= 3) { $score += 1; $why[] = 'Son 1 yılda '.$hoof[$an['id']].' tırnak sorunu'; }
            if ($st && (int)$st['insemCount'] >= 4 && !$st['pregnant']) { $score += 2; $why[] = (int)$st['insemCount'].' tohumlama, gebe değil'; }
            if ($dim !== null && $dim > 200 && $st && !$st['pregnant']) { $score += 2; $why[] = 'Açık gün '.$dim; }
            if ($an['birth'] && self::days($an['birth'], $today) > ($big ? 3650 : 2555)) { $score += 1; $why[] = 'İleri yaş'; }
            if (isset($recent[$g][$an['id']], $grpAvg[$g]) && $recent[$g][$an['id']] < $grpAvg[$g] * 0.6) { $score += 1; $why[] = 'Düşük verim'; }
            if ($score >= 3) $add($an, 'ayiklama', 'Ayıklama adayı', $score >= 5 ? 'yuksek' : 'orta', array_merge(['Puan '.$score], $why), 'Ekonomik değerlendirme yapın; kesime sevkte arınma sürelerini kontrol edin.');
            // Sensör uyarıları
            $s = $sensor[$an['id']] ?? [];
            if (!empty($s['activity']) || !empty($s['steps'])) {
                $act = $s['activity'] ?? $s['steps'];
                $t = $act[$today] ?? $act[self::addDays($today, -1)] ?? null; $p7 = $avg($act, self::addDays($today, -8), self::addDays($today, -2));
                if ($t !== null && $p7 && $t >= $p7 * 1.5 && $an['sex'] === 'D' && !($st['pregnant'] ?? false)) $add($an, 'kizginlik', 'Kızgınlık belirtisi (sensör)', 'orta', ['Aktivite ortalamanın '.round($t / $p7, 1).' katı'], 'Gözlemle doğrulayın; uygunsa 12 saat içinde tohumlama.');
            }
            if (!empty($s['temp'])) { $last = max(array_keys($s['temp'])); if ($last >= self::addDays($today, -2) && $s['temp'][$last] >= ($big ? 39.5 : 40.0)) $add($an, 'ates', 'Yüksek vücut ısısı (sensör)', 'yuksek', [$s['temp'][$last].' °C ('.$last.')'], 'Klinik muayene: metritis, mastitis, pnömoni.'); }
            if (!empty($s['conductivity'])) {
                $t = $s['conductivity'][$today] ?? $s['conductivity'][self::addDays($today, -1)] ?? null; $p7 = $avg($s['conductivity'], self::addDays($today, -8), self::addDays($today, -2));
                if ($t !== null && $p7 && $t >= $p7 * 1.15) $add($an, 'mastitis', 'Mastitis şüphesi (iletkenlik)', 'orta', ['İletkenlik %'.round(($t / $p7 - 1) * 100).' arttı'], 'CMT ve meme muayenesi; gerekirse süt kültürü.');
            }
            if (($milkMeta[$an['id']]['scc'] ?? 0) >= 400000) $add($an, 'mastitis', 'Yüksek somatik hücre', 'orta', ['SHS '.number_format($milkMeta[$an['id']]['scc'], 0, ',', '.')], 'Subklinik mastitis: CMT, kültür; kuruya çıkışta antibiyotik planı.');
            if (($fam[$an['id']] ?? 0) >= 4) $add($an, 'anemi', 'Anemi / iç parazit riski (FAMACHA)', 'yuksek', ['FAMACHA '.$fam[$an['id']]], 'Hedefli antiparaziter tedavi (hekim kararıyla) ve dışkı muayenesi.');
        }
        $rank = ['yuksek' => 0, 'orta' => 1];
        usort($alerts, static fn($x, $y) => [$rank[$x['severity']], $x['type'], $x['tag']] <=> [$rank[$y['severity']], $y['type'], $y['tag']]);
        $by = [];
        foreach ($alerts as $x) $by[$x['type']] = ['label' => $x['label'], 'n' => ($by[$x['type']]['n'] ?? 0) + 1];
        return ['alerts' => $alerts, 'byType' => $by, 'checked' => count($animals), 'generated' => $now,
            'note' => 'Uyarılar kayıtlardaki eğilimlere dayanır, tanı değildir. Her uyarının gerekçesi yanında yazar; karar hekimindir.'];
    }

    /* ------------------------------------------------------------------ sürü soruları (VeBot) */

    private static function fold(string $s): string
    {
        return strtr(mb_strtolower($s, 'UTF-8'), ['ı' => 'i', 'ğ' => 'g', 'ü' => 'u', 'ş' => 's', 'ö' => 'o', 'ç' => 'c', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
    }

    /** Basit niyet eşleştirme: soru kalıpları → hazır sorgular. Yanıt tablo + kısa metin; uydurma yapılmaz, veri yoksa "kayıt yok" denir. */
    public function ask(string $p, array $a, ?string $branch, string $q): array
    {
        $f = self::fold(trim($q));
        if ($f === '') throw new RuntimeException('Sorunuzu yazın.', 422);
        [$w, $args] = $this->lv->branchSql($branch);
        // İşletme adı geçiyorsa ona daralt
        $farm = null;
        foreach ($this->lv->all("SELECT f.id,f.name FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w ORDER BY CHAR_LENGTH(f.name) DESC LIMIT 500", [$p, ...$args]) as $r) {
            $n = self::fold($r['name']);
            if (mb_strlen($n) >= 3 && str_contains($f, $n)) { $farm = $r; break; }
        }
        $fw = $farm ? ' AND f.id=?' : ''; $fa = $farm ? [$farm['id']] : [];
        $where = $farm ? ' ('.$farm['name'].')' : '';
        $sp = null;
        foreach (['inek' => 'sigir', 'sigir' => 'sigir', 'dana' => 'sigir', 'duve' => 'sigir', 'manda' => 'manda', 'koyun' => 'koyun', 'kuzu' => 'koyun', 'keci' => 'keci', 'oglak' => 'keci'] as $k => $v) if (preg_match('/\b'.$k.'/u', $f)) { $sp = $v; break; }
        $spw = $sp ? ' AND a.species=?' : ''; $spa = $sp ? [$sp] : [];
        $base = "FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.status='aktif' AND f.archived=0$w$fw$spw";
        $bargs = [$p, ...$args, ...$fa, ...$spa];
        $link = static fn(array $r) => ['id' => $r['id'], 'tag' => $r['tag'] ?: $r['name'], 'farm' => $r['farm'] ?? ''];
        $today = self::today();
        // Küpe sorgusu: "TR... nerede / durumu"
        if (preg_match('/\b(tr\s?\d{6,14}|\d{12,15})\b/u', $f, $m)) {
            $code = self::norm($m[1]);
            $r = $this->lv->one("SELECT a.id,a.tag,a.name,a.species,a.sex,a.grp,a.birth,a.status,a.lactation,f.name farm $base AND (a.tag=? OR a.rfid=?) LIMIT 1", [...$bargs, $code, $code]);
            if (!$r) return ['answer' => $code.' numaralı aktif hayvan bulunamadı.', 'rows' => []];
            $st = $r['sex'] === 'D' ? $this->lv->reproState($p, $r['id'], $r) : null;
            $wd = $this->lv->withdrawal($p, $r['id']);
            $txt = ($r['tag'] ?: $r['name']).': '.$r['farm'].($r['grp'] ? ', grup '.$r['grp'] : '').'. '.($st ? 'Üreme: '.($st['label'] ?: $st['state']).($st['expected'] ? ', beklenen doğum '.$st['expected'] : '').'. ' : '')
                .($wd['milk']['active'] ? 'Süt arınmasında. ' : '').($wd['meat']['active'] ? 'Et arınmasında. ' : '');
            return ['answer' => trim($txt), 'rows' => [$link($r)]];
        }
        $has = static fn(array $words) => (bool)array_filter($words, static fn($x) => str_contains($f, $x));
        if ($has(['arinma', 'arınma', 'ilacli', 'kalinti', 'sut verilemez', 'sagilamaz', 'tanka'])) {
            $rows = [];
            foreach ($this->lv->all("SELECT DISTINCT a.id,a.tag,a.name,f.name farm $base AND EXISTS (SELECT 1 FROM lv_admin d WHERE d.partner_id=a.partner_id AND d.animal_id=a.id AND d.voided=0 AND d.skipped=0 AND (d.milk_h IS NULL OR d.meat_h IS NULL OR d.milk_until>? OR d.meat_until>?)) LIMIT 500", [...$bargs, Livestock::now(), Livestock::now()]) as $r) {
                $wd = $this->lv->withdrawal($p, $r['id']);
                if ($wd['milk']['active'] || $wd['meat']['active']) $rows[] = $link($r) + ['detail' => trim(($wd['milk']['active'] ? 'Süt: '.($wd['milk']['until'] ? substr($wd['milk']['until'], 0, 16) : 'bilinmiyor').' ' : '').($wd['meat']['active'] ? 'Et: '.($wd['meat']['until'] ? substr($wd['meat']['until'], 0, 16) : 'bilinmiyor') : ''))];
            }
            return ['answer' => $rows ? count($rows).' hayvan arınma süresinde'.$where.'. Sütleri tanka katılmamalı / kesime sevk edilmemeli.' : 'Arınma süresinde hayvan yok'.$where.'.', 'rows' => $rows];
        }
        $needRepro = $has(['gebe', 'dogum', 'doguracak', 'dogurdu', 'bos', 'acik gun', 'tohum', 'kuruya', 'kizgin', 'gebelik']);
        $states = [];
        if ($needRepro) {
            $fem = $this->lv->all("SELECT a.id,a.tag,a.name,a.species,a.sex,a.birth,f.name farm $base AND a.sex='D' LIMIT 5000", $bargs);
            $evs = $fem ? $this->lv->reproEventsMany($p, array_column($fem, 'id')) : [];
            $set = $this->lv->settings($p);
            foreach ($fem as $r) if (!empty($evs[$r['id']])) $states[] = [$r, $this->lv->reproState($p, $r['id'], $r, false, $evs[$r['id']], $set)];
        }
        if ($has(['doguracak', 'dogum yaklas', 'yaklasan dogum', 'dogumu yakin', 'dogum ne zaman', 'dogum yapacak'])) {
            $days = preg_match('/(\d{1,3})\s*gun/u', $f, $m) ? min(120, (int)$m[1]) : 30;
            $rows = [];
            foreach ($states as [$r, $st]) if ($st['expected'] && $st['expected'] <= self::addDays($today, $days) && $st['expected'] >= self::addDays($today, -7)) $rows[] = $link($r) + ['detail' => ($st['expected'] < $today ? 'Gecikmiş · ' : '').'Beklenen: '.$st['expected'], 'sort' => $st['expected']];
            usort($rows, static fn($x, $y) => strcmp($x['sort'], $y['sort']));
            return ['answer' => $rows ? $days.' gün içinde '.count($rows).' doğum bekleniyor'.$where.'.' : $days.' gün içinde beklenen doğum yok'.$where.'.', 'rows' => $rows];
        }
        if ($has(['kuruya'])) {
            $rows = [];
            foreach ($states as [$r, $st]) if ($st['dryOffDue'] && !$st['dry'] && $st['dryOffDue'] <= self::addDays($today, 21)) $rows[] = $link($r) + ['detail' => 'Kuruya çıkış: '.$st['dryOffDue']];
            return ['answer' => $rows ? count($rows).' hayvan 21 gün içinde kuruya çıkacak'.$where.'.' : '21 gün içinde kuruya çıkacak hayvan yok'.$where.'.', 'rows' => $rows];
        }
        if ($has(['acik gun', 'bos kalan', 'gebe kalmayan', 'tohumlanmamis', 'bos inek'])) {
            $rows = [];
            foreach ($states as [$r, $st]) if (!$st['pregnant'] && !$st['dry'] && $st['dim'] !== null && $st['dim'] > 90) $rows[] = $link($r) + ['detail' => 'Doğumdan '.$st['dim'].' gün · '.(int)$st['insemCount'].' tohumlama', 'sort' => -$st['dim']];
            usort($rows, static fn($x, $y) => $x['sort'] <=> $y['sort']);
            return ['answer' => $rows ? count($rows).' hayvan doğumdan 90 günü geçtiği hâlde gebe değil'.$where.'.' : 'Uzun açık günde hayvan yok'.$where.'.', 'rows' => $rows];
        }
        if ($has(['kizgin'])) {
            $rows = [];
            foreach ($states as [$r, $st]) if ($st['state'] === 'kizginlik' || ($st['nextHeat'] && $st['nextHeat'] >= self::addDays($today, -1) && $st['nextHeat'] <= self::addDays($today, 3))) $rows[] = $link($r) + ['detail' => $st['state'] === 'kizginlik' ? 'Kızgınlıkta' : 'Beklenen kızgınlık: '.$st['nextHeat']];
            return ['answer' => $rows ? count($rows).' hayvan kızgınlıkta ya da 3 gün içinde bekleniyor'.$where.'.' : 'Yakın kızgınlık beklenen hayvan yok'.$where.'.', 'rows' => $rows];
        }
        if ($has(['gebe'])) {
            $rows = [];
            foreach ($states as [$r, $st]) if ($st['pregnant']) $rows[] = $link($r) + ['detail' => $st['expected'] ? 'Beklenen: '.$st['expected'] : ''];
            return ['answer' => count($rows).' gebe hayvan var'.$where.'.', 'rows' => $rows];
        }
        if ($has(['en cok sut', 'en fazla sut', 'en iyi sut', 'en az sut', 'en dusuk sut', 'ortalama sut', 'sut ortalama', 'gunluk sut', 'toplam sut'])) {
            $rows = $this->lv->all("SELECT a.id,a.tag,a.name,f.name farm, AVG(x.l) l FROM (SELECT e.animal_id, DATE(e.at) d, SUM(e.num) l FROM lv_event e WHERE e.partner_id=? AND e.kind='milk' AND e.voided=0 AND e.at>=? GROUP BY e.animal_id, DATE(e.at)) x JOIN lv_animal a ON a.partner_id=? AND a.id=x.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.status='aktif' AND f.archived=0$w$fw$spw GROUP BY a.id,a.tag,a.name,f.name", [$p, self::addDays($today, -6), $p, ...$args, ...$fa, ...$spa]);
            if (!$rows) return ['answer' => 'Son 7 günde süt kaydı yok'.$where.'.', 'rows' => []];
            $low = $has(['en az', 'en dusuk']);
            usort($rows, static fn($x, $y) => $low ? $x['l'] <=> $y['l'] : $y['l'] <=> $x['l']);
            $avgL = array_sum(array_column($rows, 'l')) / count($rows);
            if ($has(['ortalama', 'toplam', 'gunluk'])) return ['answer' => 'Son 7 gün: '.count($rows).' hayvan, hayvan başı ortalama '.round($avgL, 1).' L/gün, sürü toplamı yaklaşık '.round($avgL * count($rows)).' L/gün'.$where.'.', 'rows' => []];
            return ['answer' => ($low ? 'En az' : 'En çok').' süt veren 10 hayvan (son 7 gün ortalaması)'.$where.'. Sürü ortalaması '.round($avgL, 1).' L.', 'rows' => array_map(static fn($r) => $link($r) + ['detail' => round((float)$r['l'], 1).' L/gün'], array_slice($rows, 0, 10))];
        }
        if ($has(['risk', 'hasta olabilir', 'dikkat', 'ketoz', 'ayiklama', 'uyari'])) {
            if (!$farm) {
                $farms = $this->lv->all("SELECT f.id,f.name FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w ORDER BY f.name LIMIT 30", [$p, ...$args]);
                $rows = []; $total = 0;
                foreach ($farms as $fr) { $r = $this->risk($p, $fr); $n = count(array_filter($r['alerts'], static fn($x) => $x['severity'] === 'yuksek')); $total += count($r['alerts']); if ($r['alerts']) $rows[] = ['id' => null, 'tag' => $fr['name'], 'farm' => $fr['name'], 'detail' => count($r['alerts']).' uyarı ('.$n.' yüksek)']; }
                return ['answer' => $total ? 'Toplam '.$total.' risk uyarısı var. Ayrıntı için işletme adıyla sorun ya da Risk uyarıları ekranını açın.' : 'Risk uyarısı yok.', 'rows' => $rows];
            }
            $r = $this->risk($p, $farm);
            return ['answer' => $r['alerts'] ? count($r['alerts']).' risk uyarısı'.$where.'.' : 'Risk uyarısı yok'.$where.'.', 'rows' => array_map(static fn($x) => ['id' => $x['animal'], 'tag' => $x['tag'], 'farm' => $farm['name'], 'detail' => $x['label'].': '.implode('; ', array_slice($x['reasons'], 0, 2))], array_slice($r['alerts'], 0, 30))];
        }
        if ($has(['yem', 'stok', 'kac gun yeter', 'yeter mi'])) {
            $rows = [];
            foreach ($this->lv->all("SELECT f.id,f.name FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w$fw ORDER BY f.name LIMIT 30", [$p, ...$args, ...$fa]) as $fr) {
                $s = (new LivestockFeed($this->db, $this->lv));
                $s->ensure();
                foreach ($this->stockQuick($p, $fr['id']) as $x) if ($x['daysLeft'] !== null) $rows[] = ['id' => null, 'tag' => $x['name'], 'farm' => $fr['name'], 'detail' => $x['balance'].' kg · '.$x['daysLeft'].' gün yeter', 'sort' => $x['daysLeft']];
            }
            usort($rows, static fn($x, $y) => $x['sort'] <=> $y['sort']);
            return ['answer' => $rows ? 'Yem deposu (en az kalan önce)'.$where.'.' : 'Yem deposunda tüketim kaydı yok'.$where.'.', 'rows' => array_slice($rows, 0, 20)];
        }
        if ($has(['bildirim', 'bildirilmemis', 'turkvet', 'kkks', 'resmi'])) {
            $o = $this->official($p, $a, $branch, $farm ? ['farm' => $farm['id']] : []);
            return ['answer' => count($o['pending']).' resmî bildirim bekliyor ('.$o['late'].' gecikmiş)'.$where.'. Otomatik gönderim yapılmaz; bildirip "bildirildi" işaretleyin.',
                'rows' => array_map(static fn($x) => ['id' => $x['animal'], 'tag' => $x['tag'] ?: $x['name'], 'farm' => $x['farm'], 'detail' => $x['label'].' · son gün '.$x['due']], array_slice($o['pending'], 0, 20))];
        }
        if ($has(['kac', 'sayi', 'toplam', 'hayvan var', 'mevcut'])) {
            $rows = $this->lv->all("SELECT a.species, a.sex, COUNT(*) n $base GROUP BY a.species, a.sex", $bargs);
            if (!$rows) return ['answer' => 'Aktif hayvan kaydı yok'.$where.'.', 'rows' => []];
            $parts = []; $tot = 0;
            foreach ($rows as $r) { $tot += (int)$r['n']; $parts[] = (Livestock::SPECIES[$r['species']] ?? $r['species']).' '.($r['sex'] === 'E' ? 'erkek' : 'dişi').': '.$r['n']; }
            return ['answer' => 'Toplam '.$tot.' aktif hayvan'.$where.'. '.implode(', ', $parts).'.', 'rows' => []];
        }
        return ['answer' => 'Bu soruyu anlayamadım. Örnek: "30 gün içinde doğuracaklar", "arınmadaki hayvanlar", "açık günü uzun inekler", "en çok süt veren", "kaç gebe var", "risk uyarıları", "yem kaç gün yeter", "bekleyen resmî bildirimler", "TR... durumu". İşletme adını yazarsanız o işletmeye daraltırım.', 'rows' => [], 'unknown' => true];
    }

    private function stockQuick(string $p, string $farm): array
    {
        $out = [];
        $since = self::addDays(self::today(), -14);
        $names = [];
        foreach ((new LivestockFeed($this->db, $this->lv))->library($p, true) as $x) $names[$x['id']] = $x['name'];
        foreach ($this->lv->all("SELECT feed_id, SUM(kg) bal, SUM(CASE WHEN kg<0 AND kind IN ('tuketim','zayi') AND day>=? THEN -kg ELSE 0 END) used FROM lv_feedmove WHERE partner_id=? AND farm_id=? AND voided=0 GROUP BY feed_id", [$since, $p, $farm]) as $r) {
            $d = (float)$r['used'] / 14;
            $out[] = ['name' => $names[$r['feed_id']] ?? $r['feed_id'], 'balance' => round((float)$r['bal']), 'daysLeft' => $d > 0 ? (int)floor(max(0, (float)$r['bal']) / $d) : null];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ mera ve otlatma planı */

    /** Köşe noktalarından alan (hektar): eş dikdörtgen izdüşüm + ayakkabı bağı formülü (küçük alanlarda hata <%0,5). */
    public static function area(array $pts): float
    {
        $n = count($pts);
        if ($n < 3) return 0.0;
        $lat0 = deg2rad(array_sum(array_column($pts, 0)) / $n); $R = 6371008.8;
        $xy = array_map(static fn($q) => [deg2rad($q[1]) * $R * cos($lat0), deg2rad($q[0]) * $R], $pts);
        $s = 0.0;
        for ($i = 0; $i < $n; $i++) { $j = ($i + 1) % $n; $s += $xy[$i][0] * $xy[$j][1] - $xy[$j][0] * $xy[$i][1]; }
        return round(abs($s) / 2 / 10000, 3);
    }

    private function pastures(string $p, array $farm): array
    {
        $rows = $this->lv->all('SELECT * FROM lv_pasture WHERE partner_id=? AND farm_id=? AND archived=0 ORDER BY name', [$p, $farm['id']]);
        $today = self::today();
        $graze = $this->lv->all('SELECT * FROM lv_graze WHERE partner_id=? AND farm_id=? AND start>=? ORDER BY start DESC LIMIT 500', [$p, $farm['id'], self::addDays($today, -400)]);
        $by = [];
        foreach ($graze as $g) $by[$g['pasture_id']][] = $g;
        $f = $this->lv->one('SELECT lat,lng FROM lv_farm WHERE partner_id=? AND id=?', [$p, $farm['id']]);
        $best = null;
        foreach ($rows as &$r) {
            $r['points'] = json_decode($r['points'], true) ?: [];
            $hist = $by[$r['id']] ?? [];
            $active = null; $lastEnd = null; $used = 0;
            foreach ($hist as $g) {
                if ($g['end'] === null) $active = $g;
                elseif ($lastEnd === null || $g['end'] > $lastEnd) $lastEnd = $g['end'];
                $used += (int)$g['head'] * max(1, self::days($g['start'], $g['end'] ?? $today) + 1);
            }
            $r['active'] = $active ? $active + ['days' => self::days($active['start'], $today) + 1, 'density' => (float)$r['area_ha'] > 0 ? round($active['head'] / (float)$r['area_ha'], 1) : null,
                'maxDays' => (float)$r['capacity'] > 0 && $active['head'] > 0 ? (int)floor((float)$r['capacity'] * (float)$r['area_ha'] / $active['head']) : null] : null;
            if ($r['active'] && $r['active']['maxDays'] !== null && $r['active']['days'] > $r['active']['maxDays']) $r['active']['over'] = true;
            $r['rested'] = $active ? 0 : ($lastEnd ? self::days($lastEnd, $today) : null);
            $r['ready'] = !$active && ($r['rested'] === null || $r['rested'] >= (int)$r['rest_days']);
            $r['history'] = array_slice($hist, 0, 10);
            $r['headDays'] = $used;
            if ($r['ready'] && ($best === null || ($r['rested'] ?? 9999) > ($best['rested'] ?? 9999))) $best = $r;
        }
        unset($r);
        $groups = array_column($this->lv->all("SELECT grp, COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' GROUP BY grp ORDER BY grp", [$p, $farm['id']]), 'n', 'grp');
        return ['pastures' => $rows, 'farm' => ['lat' => $f['lat'] ?? null, 'lng' => $f['lng'] ?? null], 'next' => $best ? ['id' => $best['id'], 'name' => $best['name'], 'rested' => $best['rested']] : null, 'groups' => $groups];
    }

    private function pastureSave(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $id = (string)($b->id ?? '');
        $pts = [];
        foreach (is_array($b->points ?? null) ? $b->points : [] as $q) {
            if (!is_array($q) || count($q) !== 2 || !is_numeric($q[0]) || !is_numeric($q[1])) throw new RuntimeException('Köşe noktası geçersiz.', 422);
            $lat = (float)$q[0]; $lng = (float)$q[1];
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) throw new RuntimeException('Köşe noktası geçersiz.', 422);
            $pts[] = [round($lat, 7), round($lng, 7)];
        }
        if (count($pts) > 200) throw new RuntimeException('En çok 200 köşe noktası.', 422);
        $area = count($pts) >= 3 ? self::area($pts) : (Livestock::num($b, 'area', 0, 100000, 'Alan') ?? 0.0);
        if ($area <= 0) throw new RuntimeException('Alanı hektar olarak girin ya da en az 3 köşe noktası ekleyin.', 422);
        $vals = [Livestock::str($b, 'name', 120, true, 'Mera / parsel adı'), $area, json_encode($pts), Livestock::str($b, 'grass', 120), Livestock::num($b, 'capacity', 0, 100000, 'Kapasite') ?? 0,
            max(7, min(180, (int)($b->restDays ?? 30))), !empty($b->water) ? 1 : 0, Livestock::str($b, 'notes', 600), !empty($b->archived) ? 1 : 0, Livestock::who($a), Livestock::now()];
        if ($id === '') {
            $id = Livestock::id();
            $this->db->prepare('INSERT INTO lv_pasture(partner_id,id,farm_id,name,area_ha,points,grass,capacity,rest_days,water,notes,archived,author,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$p, $id, $farm['id'], ...$vals]);
        } else {
            $old = $this->lv->one('SELECT farm_id FROM lv_pasture WHERE partner_id=? AND id=?', [$p, $id]);
            if (!$old || $old['farm_id'] !== $farm['id']) throw new RuntimeException('Mera bulunamadı.', 404);
            $this->db->prepare('UPDATE lv_pasture SET name=?,area_ha=?,points=?,grass=?,capacity=?,rest_days=?,water=?,notes=?,archived=?,author=?,updated_at=? WHERE partner_id=? AND id=?')->execute([...$vals, $p, $id]);
        }
        $this->lv->audit($p, $a, 'pasture.save', $id, $vals[0]);
        return ['id' => $id, 'area' => $area];
    }

    private function grazeStart(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $m ? $m['farm_id'] : $this->lv->farm($p, $a, (string)($b->farm ?? ''))['id'];
        $pa = $this->lv->one('SELECT * FROM lv_pasture WHERE partner_id=? AND id=? AND farm_id=? FOR UPDATE', [$p, (string)($b->pasture ?? ''), $farm]);
        if (!$pa) throw new RuntimeException('Mera bulunamadı.', 404);
        $grp = Livestock::str($b, 'group', 80);
        if ($this->lv->one('SELECT id FROM lv_graze WHERE partner_id=? AND pasture_id=? AND end IS NULL FOR UPDATE', [$p, $pa['id']])) throw new RuntimeException('Bu merada otlatma sürüyor; önce bitirin.', 409);
        $head = (int)($b->head ?? 0);
        if ($head <= 0) $head = (int)$this->lv->one("SELECT COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif'".($grp !== '' ? ' AND grp=?' : ''), [$p, $farm, ...($grp !== '' ? [$grp] : [])])['n'];
        if ($head <= 0 || $head > 100000) throw new RuntimeException('Hayvan sayısını girin.', 422);
        $start = Livestock::day($b, 'start', false) ?? self::today();
        $planned = (float)$pa['capacity'] > 0 ? self::addDays($start, max(1, (int)floor((float)$pa['capacity'] * (float)$pa['area_ha'] / $head))) : null;
        $id = Livestock::id();
        $this->db->prepare('INSERT INTO lv_graze(partner_id,id,farm_id,pasture_id,grp,head,start,planned_end,note,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $farm, $pa['id'], $grp, $head, $start, $planned, Livestock::str($b, 'note', 300), Livestock::who($a), Livestock::now()]);
        return ['id' => $id, 'plannedEnd' => $planned];
    }

    private function grazeEnd(string $p, array $a, object $b, ?array $m): array
    {
        $g = $this->lv->one('SELECT * FROM lv_graze WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$g || ($m && $g['farm_id'] !== $m['farm_id'])) throw new RuntimeException('Otlatma kaydı bulunamadı.', 404);
        if (!$m) $this->lv->farm($p, $a, $g['farm_id']);
        if ($g['end'] !== null) return ['ok' => true];
        $end = Livestock::day($b, 'end', false) ?? self::today();
        if ($end < $g['start']) throw new RuntimeException('Bitiş başlangıçtan önce olamaz.', 422);
        $this->db->prepare('UPDATE lv_graze SET end=? WHERE partner_id=? AND id=?')->execute([$end, $p, $g['id']]);
        return ['ok' => true];
    }

    /* ------------------------------------------------------------------ temizlik */

    public static function clearFarms(PDO $db, string $p, array $farms): void
    {
        if (!$farms) return;
        $in = implode(',', array_fill(0, count($farms), '?'));
        foreach (['lv_official', 'lv_cert', 'lv_count', 'lv_tag_lost', 'lv_sensor', 'lv_pasture', 'lv_graze'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=? AND farm_id IN ($in)")->execute([$p, ...$farms]); } catch (\PDOException) {} }
    }

    public static function purge(PDO $db, string $p): void
    {
        foreach (['lv_official', 'lv_cert', 'lv_count', 'lv_tag_lost', 'lv_sensor', 'lv_pasture', 'lv_graze'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=?")->execute([$p]); } catch (\PDOException) {} }
    }
}
