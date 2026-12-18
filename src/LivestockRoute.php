<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Büyükbaş saha güzergahı: "Bugün yapılacaklar" ajandası, hekimin başlangıç konumu, işletme konumunun bir kez kaydı,
 * gerçek yol ağına göre (telefonda OpenStreetMap yol verisi) en yakından en uzağa sıralanan rota, yola çıktı / yaklaştı /
 * vardı takibi ve çiftçinin "Veteriner Hekim Çağır" talebi.
 *
 * Yol süreleri tarayıcıdaki yol ağı motorunda (visit-road-worker.js) hesaplanır; sunucu yalnız makul aralıktaki yol
 * mesafesini kabul eder, aksi hâlde kuş uçuşu mesafeden yol tahmini yapar (VisitTracker::eta ile aynı kural).
 * Çiftçiye giden SMS'ler tek seferliktir (yola çıktı, yaklaştı) ve kuyruğa aynı anahtarla bir kez girer.
 */
final class LivestockRoute
{
    private const APPROACH_M = 2500;   // bu mesafeye inince "yaklaştı"
    private const APPROACH_S = 360;    // ya da bu süreye inince
    private const CALL_DAILY = 5;      // kişi başına günlük çağrı sınırı
    private static bool $ready = false;

    public function __construct(private readonly PDO $db, private readonly Livestock $lv) {}

    public function ensure(): void
    {
        if (self::$ready) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_route_track (
            partner_id CHAR(32) NOT NULL, visit_id CHAR(24) NOT NULL, vet VARCHAR(120) NOT NULL DEFAULT '', lat DECIMAL(9,6) NULL, lng DECIMAL(9,6) NULL,
            dist_m INT NULL, eta_s INT NULL, started_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, arrived_at DATETIME NULL,
            depart_sent TINYINT NOT NULL DEFAULT 0, approach_sent TINYINT NOT NULL DEFAULT 0, PRIMARY KEY(partner_id,visit_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_vet_base (
            partner_id CHAR(32) NOT NULL, owner VARCHAR(64) NOT NULL, label VARCHAR(80) NOT NULL DEFAULT '', lat DECIMAL(9,6) NOT NULL, lng DECIMAL(9,6) NOT NULL,
            updated_at DATETIME NOT NULL, PRIMARY KEY(partner_id,owner)) $t");
        // Ziyarete kaynak (plan / çağrı), acil işareti, çiftlik bildirimi bağlantısı ve rota sırası eklenir; mevcut kayıtlar değişmez.
        // Sürüm işareti ortak lv_meta tablosuna yazılmaz (o tablo Livestock.php'ye aittir); sütunlar doğrudan denetlenir.
        $cols = array_flip($this->db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lv_visit'")->fetchAll(PDO::FETCH_COLUMN));
        $add = [];
        if (!isset($cols['source'])) $add[] = "ADD COLUMN source VARCHAR(8) NOT NULL DEFAULT 'plan'";
        if (!isset($cols['urgent'])) $add[] = 'ADD COLUMN urgent TINYINT NOT NULL DEFAULT 0';
        if (!isset($cols['report_id'])) $add[] = 'ADD COLUMN report_id CHAR(24) NULL';
        if (!isset($cols['seq'])) $add[] = 'ADD COLUMN seq SMALLINT NULL';
        if ($add) {
            try { $this->db->exec('ALTER TABLE lv_visit '.implode(', ', $add)); }
            catch (\PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) !== 1060) throw $e; } // eşzamanlı ikinci kurulum: sütun zaten eklendi
        }
        self::$ready = true;
    }

    private static function today(): string { return (new \DateTimeImmutable('today', new \DateTimeZone(Livestock::TZ)))->format('Y-m-d'); }
    private static function owner(array $a): string { return mb_substr((string)($a['account_id'] ?? $a['membership_id'] ?? $a['identifier'] ?? 'x'), 0, 64); }

    private static function coord(mixed $v, float $min, float $max, string $label = 'Konum'): float
    {
        if (!is_numeric($v) || (float)$v < $min || (float)$v > $max) throw new RuntimeException($label.' geçersiz.', 422);
        return round((float)$v, 6);
    }
    private static function lat(object $b): float { return self::coord($b->lat ?? null, 35.5, 42.5, 'Enlem'); }
    private static function lng(object $b): float { return self::coord($b->lng ?? null, 25.0, 45.5, 'Boylam'); }

    /* ------------------------------------------------------------------ okuma */

    public function clinicGet(string $p, array $a, ?string $branch, string $view, array $q): array
    {
        $this->ensure();
        return match ($view) {
            'day' => $this->day($p, $a, $branch, (string)($q['day'] ?? '')),
            default => throw new RuntimeException('Görünüm bulunamadı.', 404),
        };
    }

    private function day(string $p, array $a, ?string $branch, string $day): array
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day)) $day = self::today();
        [$w, $args] = $this->lv->branchSql($branch);
        $stops = $this->lv->all("SELECT v.id,v.farm_id,v.day,v.tm,v.vet,v.purpose,v.status,v.summary,v.source,v.urgent,v.seq,f.name farm,f.address,f.lat,f.lng,f.phone,f.owner_name,f.branch,
                t.dist_m,t.eta_s,t.started_at,t.updated_at track_at,t.arrived_at,t.approach_sent
            FROM lv_visit v JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=v.partner_id AND f.id=v.farm_id
            LEFT JOIN lv_route_track t ON t.partner_id=v.partner_id AND t.visit_id=v.id
            WHERE v.partner_id=? AND v.day=? AND v.status<>'iptal'$w ORDER BY v.seq IS NULL, v.seq, v.urgent DESC, v.tm='', v.tm LIMIT 60", [$p, $day, ...$args]);
        foreach ($stops as &$s) {
            $s['urgent'] = (bool)$s['urgent']; $s['located'] = $s['lat'] !== null && $s['lng'] !== null;
            $s['lat'] = $s['lat'] !== null ? (float)$s['lat'] : null; $s['lng'] = $s['lng'] !== null ? (float)$s['lng'] : null;
            $s['state'] = $s['status'] === 'tamam' ? 'tamam' : ($s['arrived_at'] ? 'vardi' : ($s['status'] === 'yolda' ? 'yolda' : 'planli'));
        }
        unset($s);
        $base = $this->lv->one('SELECT label,lat,lng,updated_at FROM lv_vet_base WHERE partner_id=? AND owner=?', [$p, self::owner($a)]);
        if ($base) { $base['lat'] = (float)$base['lat']; $base['lng'] = (float)$base['lng']; }
        // Ajandaya eklenmemiş ama bugün işi olan işletmeler (protokol adımı, doz, vaka, tırnak…): tek dokunuşla güzergaha eklenir.
        $suggest = [];
        if ($day === self::today()) {
            try {
                $wl = (new LivestockHerd($this->db, $this->lv))->get($p, $a, $branch, 'worklist', ['days' => 0]);
                $in = array_flip(array_column($stops, 'farm_id'));
                foreach ($wl['items'] ?? [] as $x) {
                    $fid = (string)($x['farmId'] ?? '');
                    if ($fid === '' || isset($in[$fid]) || ($x['due'] ?? $day) > $day) continue;
                    $suggest[$fid] ??= ['farm_id' => $fid, 'farm' => $x['farm'] ?? '', 'count' => 0, 'late' => 0, 'titles' => []];
                    $suggest[$fid]['count']++;
                    if (($x['prio'] ?? 2) === 1) $suggest[$fid]['late']++;
                    if (count($suggest[$fid]['titles']) < 3 && !in_array($x['title'] ?? '', $suggest[$fid]['titles'], true)) $suggest[$fid]['titles'][] = (string)($x['title'] ?? '');
                }
                usort($suggest, static fn($x, $y) => $y['late'] <=> $x['late'] ?: $y['count'] <=> $x['count']);
            } catch (\Throwable $e) { error_log('VetZimo route suggest: '.$e->getMessage()); $suggest = []; }
        }
        $farms = $this->lv->all("SELECT f.id,f.name,f.lat,f.lng,f.address FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w ORDER BY f.name LIMIT 500", [$p, ...$args]);
        foreach ($farms as &$f) { $f['located'] = $f['lat'] !== null; $f['lat'] = $f['lat'] !== null ? (float)$f['lat'] : null; $f['lng'] = $f['lng'] !== null ? (float)$f['lng'] : null; }
        return ['day' => $day, 'today' => self::today(), 'stops' => $stops, 'base' => $base, 'suggest' => array_slice(array_values($suggest), 0, 12), 'farms' => $farms,
            'calls' => count(array_filter($stops, static fn($s) => $s['source'] === 'cagri' && $s['state'] === 'planli'))];
    }

    /* ----------------------------------------------------------------- yazma */

    public function clinicPost(string $p, array $a, string $op, object $b): array
    {
        $this->ensure();
        if (($a['role'] ?? '') === 'farmer') throw new RuntimeException('Bu işlem için yetkiniz yok.', 403);
        return match ($op) {
            'base' => $this->baseSave($p, $a, $b),
            'locate' => $this->locate($p, $a, $b),
            'add' => $this->add($p, $a, $b),
            'order' => $this->order($p, $a, $b),
            'depart' => $this->depart($p, $a, $b),
            'update' => $this->update($p, $a, $b),
            'arrive' => $this->arrive($p, $a, $b),
            'done' => $this->done($p, $a, $b),
            default => throw new RuntimeException('İşlem bulunamadı.', 404),
        };
    }

    private function baseSave(string $p, array $a, object $b): array
    {
        $lat = self::lat($b); $lng = self::lng($b);
        $this->db->prepare('REPLACE INTO lv_vet_base(partner_id,owner,label,lat,lng,updated_at) VALUES (?,?,?,?,?,?)')
            ->execute([$p, self::owner($a), Livestock::str($b, 'label', 80) ?: 'Başlangıç', $lat, $lng, Livestock::now()]);
        return ['ok' => true, 'base' => ['lat' => $lat, 'lng' => $lng]];
    }

    /** İşletme konumu bir kez kaydedilir; kayıtlı konumu değiştirmek için "force" ve yönetici/şube yöneticisi gerekir. */
    private function locate(string $p, array $a, object $b): array
    {
        $f = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $f = $this->lv->one('SELECT id,lat,lng FROM lv_farm WHERE partner_id=? AND id=? FOR UPDATE', [$p, $f['id']]);
        $lat = self::lat($b); $lng = self::lng($b);
        if ($f['lat'] !== null && empty($b->force)) return ['ok' => true, 'saved' => false, 'lat' => (float)$f['lat'], 'lng' => (float)$f['lng']];
        if ($f['lat'] !== null && !in_array($a['role'] ?? '', ['dealer', 'branch'], true)) throw new RuntimeException('Kayıtlı işletme konumunu yalnız yönetici değiştirebilir.', 403);
        $this->db->prepare('UPDATE lv_farm SET lat=?,lng=?,updated_at=? WHERE partner_id=? AND id=?')->execute([$lat, $lng, Livestock::now(), $p, $f['id']]);
        $this->lv->audit($p, $a, 'farm.locate', $f['id'], "$lat,$lng");
        return ['ok' => true, 'saved' => true, 'lat' => $lat, 'lng' => $lng];
    }

    private function add(string $p, array $a, object $b): array
    {
        $f = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $day = Livestock::day($b, 'day') ?? self::today();
        $prev = $this->lv->one("SELECT id FROM lv_visit WHERE partner_id=? AND farm_id=? AND day=? AND status IN ('planli','yolda') LIMIT 1", [$p, $f['id'], $day]);
        if ($prev) return ['id' => $prev['id'], 'duplicate' => true];
        return $this->lv->post($a, (object)['op' => 'visit.save', 'farm' => $f['id'], 'day' => $day, 'time' => (string)($b->time ?? ''), 'purpose' => Livestock::str($b, 'purpose', 300) ?: 'Bugün yapılacak işler']);
    }

    private function order(string $p, array $a, object $b): array
    {
        $ids = is_array($b->visits ?? null) ? array_slice(array_values($b->visits), 0, 60) : [];
        $n = 0;
        $q = $this->db->prepare('UPDATE lv_visit SET seq=?,updated_at=? WHERE partner_id=? AND id=?');
        foreach ($ids as $i => $id) {
            if (!is_string($id) || !preg_match('/\A[a-f0-9]{24}\z/', $id)) continue;
            $v = $this->visit($p, $a, $id);
            $q->execute([$i + 1, Livestock::now(), $p, $v['id']]);
            $n++;
        }
        return ['ok' => true, 'ordered' => $n];
    }

    private function visit(string $p, array $a, string $id, bool $lock = false): array
    {
        if (!preg_match('/\A[a-f0-9]{24}\z/', $id)) throw new RuntimeException('Ziyaret bulunamadı.', 404);
        $v = $this->lv->one('SELECT * FROM lv_visit WHERE partner_id=? AND id=?'.($lock ? ' FOR UPDATE' : ''), [$p, $id]);
        if (!$v) throw new RuntimeException('Ziyaret bulunamadı.', 404);
        $v['farm'] = $this->lv->farm($p, $a, $v['farm_id']);
        return $v;
    }

    /** @return array{0:?int,1:?int} */
    private static function road(array $farm, float $lat, float $lng, object $b): array
    {
        if ($farm['lat'] === null || $farm['lng'] === null) return [null, null];
        $straight = VisitTracker::distance($lat, $lng, (float)$farm['lat'], (float)$farm['lng']);
        $speed = is_numeric($b->speed ?? null) ? (float)$b->speed : null;
        return VisitTracker::eta($straight, $speed, $b->roadMeters ?? null, $b->roadSeconds ?? null);
    }

    private function depart(string $p, array $a, object $b): array
    {
        $v = $this->visit($p, $a, (string)($b->visit ?? ''), true);
        if (in_array($v['status'], ['tamam', 'iptal'], true)) throw new RuntimeException('Bu ziyaret kapanmış.', 409);
        $lat = self::lat($b); $lng = self::lng($b);
        [$dist, $eta] = self::road($v['farm'], $lat, $lng, $b);
        $now = Livestock::now();
        $this->db->prepare("INSERT INTO lv_route_track(partner_id,visit_id,vet,lat,lng,dist_m,eta_s,started_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE vet=VALUES(vet),lat=VALUES(lat),lng=VALUES(lng),dist_m=VALUES(dist_m),eta_s=VALUES(eta_s),updated_at=VALUES(updated_at),arrived_at=NULL")
            ->execute([$p, $v['id'], Livestock::who($a), $lat, $lng, $dist, $eta, $now, $now]);
        $this->db->prepare("UPDATE lv_visit SET status='yolda',updated_at=? WHERE partner_id=? AND id=?")->execute([$now, $p, $v['id']]);
        $t = $this->lv->one('SELECT * FROM lv_route_track WHERE partner_id=? AND visit_id=? FOR UPDATE', [$p, $v['id']]);
        $sent = [];
        if (!(int)$t['depart_sent']) {
            $vet = self::first((string)($a['name'] ?? ''));
            $at = $eta !== null ? (new \DateTimeImmutable('@'.(time() + $eta)))->setTimezone(new \DateTimeZone(Livestock::TZ))->format('H:i') : null;
            $mins = $eta !== null ? max(1, (int)round($eta / 60)) : null;
            $sent = $this->tell($p, $v, $this->clinic($p).': Veteriner hekim '.$vet.' işletmenize gelmek üzere yola çıktı.'.($at ? ' Tahmini varış '.$at.' (yaklaşık '.$mins.' dk).' : ''), 'depart');
            $this->db->prepare('UPDATE lv_route_track SET depart_sent=1 WHERE partner_id=? AND visit_id=?')->execute([$p, $v['id']]);
        }
        $this->lv->audit($p, $a, 'route.depart', $v['id'], $v['farm']['name']);
        return ['ok' => true, 'dist' => $dist, 'eta' => $eta, 'notified' => $sent];
    }

    private function update(string $p, array $a, object $b): array
    {
        $v = $this->visit($p, $a, (string)($b->visit ?? ''));
        $t = $this->lv->one('SELECT * FROM lv_route_track WHERE partner_id=? AND visit_id=? FOR UPDATE', [$p, $v['id']]);
        if (!$t || $t['arrived_at'] !== null) throw new RuntimeException('Bu ziyaret için yol takibi başlatılmadı.', 409);
        $lat = self::lat($b); $lng = self::lng($b);
        if (strtotime(Livestock::now()) - strtotime((string)$t['updated_at']) < 3) return ['ok' => true, 'dist' => $t['dist_m'] !== null ? (int)$t['dist_m'] : null, 'eta' => $t['eta_s'] !== null ? (int)$t['eta_s'] : null, 'throttled' => true];
        [$dist, $eta] = self::road($v['farm'], $lat, $lng, $b);
        $this->db->prepare('UPDATE lv_route_track SET lat=?,lng=?,dist_m=?,eta_s=?,updated_at=? WHERE partner_id=? AND visit_id=?')->execute([$lat, $lng, $dist, $eta, Livestock::now(), $p, $v['id']]);
        $approach = false;
        if (!(int)$t['approach_sent'] && $dist !== null && ($dist <= self::APPROACH_M || $eta <= self::APPROACH_S)) {
            $mins = max(1, (int)round($eta / 60));
            $this->tell($p, $v, $this->clinic($p).': Veteriner hekim işletmenize yaklaştı, yaklaşık '.$mins.' dk içinde orada olacak. Lütfen hayvanları hazırlayın.', 'approach');
            $this->db->prepare('UPDATE lv_route_track SET approach_sent=1 WHERE partner_id=? AND visit_id=?')->execute([$p, $v['id']]);
            $approach = true;
        }
        return ['ok' => true, 'dist' => $dist, 'eta' => $eta, 'approach' => $approach];
    }

    /** Varış: işletmenin konumu hiç kaydedilmemişse buradaki konum bir kez işletme konumu olarak kaydedilir. */
    private function arrive(string $p, array $a, object $b): array
    {
        $v = $this->visit($p, $a, (string)($b->visit ?? ''), true);
        $now = Livestock::now();
        $this->db->prepare("INSERT INTO lv_route_track(partner_id,visit_id,vet,started_at,updated_at,arrived_at) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE arrived_at=VALUES(arrived_at),updated_at=VALUES(updated_at),dist_m=0,eta_s=0")->execute([$p, $v['id'], Livestock::who($a), $now, $now, $now]);
        if ($v['status'] === 'planli') $this->db->prepare("UPDATE lv_visit SET status='yolda',updated_at=? WHERE partner_id=? AND id=?")->execute([$now, $p, $v['id']]);
        $located = false;
        if (isset($b->lat, $b->lng) && $v['farm']['lat'] === null && (!is_numeric($b->accuracy ?? null) || (float)$b->accuracy <= 150)) {
            $located = (bool)$this->locate($p, $a, (object)['farm' => $v['farm']['id'], 'lat' => $b->lat, 'lng' => $b->lng])['saved'];
        }
        return ['ok' => true, 'located' => $located];
    }

    private function done(string $p, array $a, object $b): array
    {
        $v = $this->visit($p, $a, (string)($b->visit ?? ''), true);
        $summary = Livestock::str($b, 'summary', 4000);
        $this->db->prepare("UPDATE lv_visit SET status='tamam',summary=IF(?='',summary,?),updated_at=? WHERE partner_id=? AND id=?")->execute([$summary, $summary, Livestock::now(), $p, $v['id']]);
        $this->db->prepare('UPDATE lv_route_track SET arrived_at=COALESCE(arrived_at,?) WHERE partner_id=? AND visit_id=?')->execute([Livestock::now(), $p, $v['id']]);
        if ($v['report_id']) $this->db->prepare("UPDATE lv_field_report SET status='onaylandi',decided_by=?,decided_at=?,decision_note=IF(decision_note='','Ziyaret tamamlandı.',decision_note) WHERE partner_id=? AND id=? AND status='bekliyor'")
            ->execute([Livestock::who($a), Livestock::now(), $p, $v['report_id']]);
        return ['ok' => true];
    }

    private static function first(string $name): string { return explode(' ', trim($name))[0] ?: 'Ekibimiz'; }

    private function clinic(string $p): string
    {
        $c = $this->lv->one('SELECT name FROM partner_account WHERE id=?', [$p]);
        return mb_substr((string)($c['name'] ?? 'Veteriner kliniği'), 0, 60);
    }

    /** Çiftliğe SMS: işletme telefonu + bildirimi açık işletme sahibi (en çok 2 numara, tek kanal, aynı anahtarla bir kez). */
    private function tell(string $p, array $v, string $text, string $kind): array
    {
        $phones = [];
        if (($v['farm']['phone'] ?? '') !== '') $phones[] = (string)$v['farm']['phone'];
        foreach ($this->lv->all("SELECT phone FROM lv_member WHERE partner_id=? AND farm_id=? AND status='aktif' AND notify=1 AND role='sahip' AND phone<>'' LIMIT 3", [$p, $v['farm_id']]) as $m) $phones[] = $m['phone'];
        $phones = array_slice(array_values(array_unique(array_filter(array_map(static fn($x) => DealerLogin::normalizePhone((string)$x), $phones)))), 0, 2);
        if (!$phones) return [];
        $gw = new PhoneGateway($this->db);
        try { if (!$gw->route($p, 'sms')) return []; } catch (\Throwable) { return []; }
        $now = time(); $sent = [];
        foreach ($phones as $ph) {
            try { $gw->enqueue($p, 'sms', $ph, $text, 'reminder', 'lvroute:'.$v['id'].':'.$kind.':'.substr(hash('sha256', $ph), 0, 8), 1, $now, $now + 3600, 'Büyükbaş'); $sent[] = $kind; }
            catch (\Throwable $e) { error_log('VetZimo route sms: '.$e->getMessage()); }
        }
        return $sent;
    }

    /* ------------------------------------------------- çiftlik: hekim çağır */

    /** Çiftçi (saha uygulaması) "Veteriner Hekim Çağır": bildirim kaydı + hekimin o günkü ajandasına çağrı olarak düşer. */
    public function call(array $m, object $b): array
    {
        $this->ensure();
        $p = $m['partner_id'];
        $op = Livestock::opKey($b);
        $this->lv->one('SELECT id FROM lv_member WHERE partner_id=? AND id=? FOR UPDATE', [$p, $m['id']]);
        if ($prev = $this->lv->one('SELECT id FROM lv_field_report WHERE partner_id=? AND op_key=?', [$p, $op])) {
            $vis = $this->lv->one('SELECT id FROM lv_visit WHERE partner_id=? AND report_id=?', [$p, $prev['id']]);
            return ['id' => $prev['id'], 'visit' => $vis['id'] ?? null, 'duplicate' => true];
        }
        $text = Livestock::str($b, 'text', 600, true, 'Neden çağırıyorsunuz');
        $when = (string)($b->when ?? 'bugun');
        $day = match ($when) { 'yarin' => (new \DateTimeImmutable(self::today()))->modify('+1 day')->format('Y-m-d'), default => self::today() };
        $urgent = !empty($b->urgent) ? 1 : 0;
        $open = $this->lv->one("SELECT v.id,v.day FROM lv_visit v WHERE v.partner_id=? AND v.farm_id=? AND v.source='cagri' AND v.status IN ('planli','yolda') AND v.day>=? LIMIT 1", [$p, $m['farm_id'], self::today()]);
        if ($open) throw new RuntimeException('Hekime iletilmiş açık bir çağrınız var ('.date('d.m.Y', strtotime($open['day'])).'). Acil durumda kliniği arayın.', 409);
        $n = (int)$this->lv->one("SELECT COUNT(*) n FROM lv_field_report WHERE partner_id=? AND member_id=? AND kind='cagri' AND created_at>=?", [$p, $m['id'], self::today().' 00:00:00'])['n'];
        if ($n >= self::CALL_DAILY) throw new RuntimeException('Bugünkü çağrı sınırına ulaşıldı. Acil durumda kliniği arayın.', 429);
        $animal = (string)($b->animal ?? '');
        $tag = '';
        if ($animal !== '') {
            $an = $this->lv->one('SELECT id,tag,name FROM lv_animal WHERE partner_id=? AND id=? AND farm_id=?', [$p, $animal, $m['farm_id']]);
            if (!$an) throw new RuntimeException('Hayvan bulunamadı.', 404);
            $tag = (string)($an['tag'] ?: $an['name']); $animal = $an['id'];
        } else $animal = null;
        $now = Livestock::now(); $rid = Livestock::id(); $vid = Livestock::id();
        try {
            $this->db->prepare('INSERT INTO lv_field_report(partner_id,id,op_key,farm_id,animal_id,member_id,kind,at,data,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$p, $rid, $op, $m['farm_id'], $animal, $m['id'], 'cagri', $now, json_encode(['text' => $text, 'urgent' => (bool)$urgent, 'day' => $day], JSON_UNESCAPED_UNICODE), $now]);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            $prev = $this->lv->one('SELECT id FROM lv_field_report WHERE partner_id=? AND op_key=?', [$p, $op]);
            return ['id' => $prev['id'] ?? '', 'duplicate' => true];
        }
        $purpose = mb_substr(($urgent ? 'ACİL · ' : '').'Çiftlik çağrısı ('.$m['name'].'): '.$text.($tag !== '' ? ' · '.$tag : ''), 0, 300);
        $this->db->prepare("INSERT INTO lv_visit(partner_id,id,farm_id,day,tm,vet,purpose,status,summary,created_at,updated_at,source,urgent,report_id) VALUES (?,?,?,?,'','',?,'planli',NULL,?,?,'cagri',?,?)")
            ->execute([$p, $vid, $m['farm_id'], $day, $purpose, $now, $now, $urgent, $rid]);
        $this->lv->audit($p, $m['actor'], 'farm.call', $vid, $urgent ? 'acil' : '');
        return ['id' => $rid, 'visit' => $vid, 'day' => $day];
    }

    /** Çiftlik ana ekranı için: hekim yolda mı, tahmini varış, açık çağrı. */
    public function farmState(string $p, string $farm): array
    {
        $this->ensure();
        $t = $this->lv->one("SELECT v.id,v.day,v.source,t.eta_s,t.dist_m,t.updated_at,t.arrived_at,t.approach_sent,t.vet FROM lv_visit v JOIN lv_route_track t ON t.partner_id=v.partner_id AND t.visit_id=v.id
            WHERE v.partner_id=? AND v.farm_id=? AND v.status='yolda' AND v.day>=? ORDER BY t.updated_at DESC LIMIT 1", [$p, $farm, (new \DateTimeImmutable(self::today()))->modify('-1 day')->format('Y-m-d')]);
        $call = $this->lv->one("SELECT id,day,urgent,status FROM lv_visit WHERE partner_id=? AND farm_id=? AND source='cagri' AND status IN ('planli','yolda') AND day>=? ORDER BY day LIMIT 1", [$p, $farm, self::today()]);
        $road = null;
        if ($t) {
            $etaAt = $t['eta_s'] !== null && !$t['arrived_at'] ? (new \DateTimeImmutable($t['updated_at'], new \DateTimeZone(Livestock::TZ)))->modify('+'.(int)$t['eta_s'].' seconds')->format('H:i') : null;
            $road = ['arrived' => $t['arrived_at'] !== null, 'approaching' => (bool)$t['approach_sent'], 'etaAt' => $etaAt, 'dist' => $t['dist_m'] !== null ? (int)$t['dist_m'] : null, 'vet' => self::first((string)$t['vet'])];
        }
        return ['road' => $road, 'call' => $call ? ['day' => $call['day'], 'urgent' => (bool)$call['urgent']] : null];
    }

    /* ------------------------------------------------------------ hatırlatma */

    /** Klinik zili: bekleyen çiftlik çağrıları (acil olan kırmızı); ziyaret yola çıkınca / tamamlanınca kendiliğinden kalkar. */
    public function alerts(array $a, int $now): array
    {
        $this->ensure();
        $p = (string)($a['partner_id'] ?? '');
        if ($p === '') return [];
        $branch = ($a['role'] ?? '') === 'dealer' ? null : (string)($a['branch_id'] ?? '');
        [$w, $args] = $this->lv->branchSql($branch);
        $rows = $this->lv->all("SELECT v.id,v.day,v.urgent,v.purpose,v.created_at,f.name farm FROM lv_visit v JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=v.partner_id AND f.id=v.farm_id
            WHERE v.partner_id=? AND v.source='cagri' AND v.status='planli' AND v.day<=?$w ORDER BY v.urgent DESC, v.created_at LIMIT 20",
            [$p, (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone(Livestock::TZ))->modify('+1 day')->format('Y-m-d'), ...$args]);
        $out = [];
        foreach ($rows as $r) $out[] = ['key' => 'lvcall:'.$r['id'], 'kind' => 'lvcall', 'tone' => $r['urgent'] ? 'danger' : 'warn',
            'title' => ($r['urgent'] ? 'Acil hekim çağrısı: ' : 'Hekim çağrısı: ').$r['farm'], 'body' => mb_substr((string)$r['purpose'], 0, 160),
            'href' => '#buyukbas/ziyaret', 'time' => strtotime((string)$r['created_at']) ?: $now, 'auto' => true];
        return $out;
    }

    public static function clearFarms(PDO $db, string $p, array $farms): void
    {
        if (!$farms) return;
        $in = implode(',', array_fill(0, count($farms), '?'));
        try { $db->prepare("DELETE t FROM lv_route_track t JOIN lv_visit v ON v.partner_id=t.partner_id AND v.id=t.visit_id WHERE t.partner_id=? AND v.farm_id IN ($in)")->execute([$p, ...$farms]); } catch (\PDOException) {}
    }

    public static function purge(PDO $db, string $p): void
    {
        foreach (['lv_route_track', 'lv_vet_base'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=?")->execute([$p]); } catch (\PDOException) {} }
    }
}
