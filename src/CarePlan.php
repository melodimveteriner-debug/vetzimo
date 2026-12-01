<?php
declare(strict_types=1);

namespace VetNet\Cpanel;
require_once __DIR__.'/CareTeam.php';
require_once __DIR__.'/DrugSafety.php';
require_once __DIR__.'/PatientIdentity.php';

use PDO;
use RuntimeException;

/**
 * Kronik hastalık takibi ve bakım koçu: hekim hastaya şablondan takip planı açar (izlenecek değerler, hedef aralık,
 * kontrol sıklığı, sahibe talimat). Hasta sahibi uygulamadan günlük değer girer; sınır dışı değer kliniğe uyarı olur.
 * Laboratuvar sonuçlarına sahip için sade dilde açıklama da burada üretilir.
 */
final class CarePlan
{
    /** key => [ad, kontrol (gün), sahibe ipucu, parametreler: [anahtar, etiket, birim, min, max, sahip girer mi]] */
    public const TEMPLATES = [
        'diabetes' => ['Diabetes mellitus', 30, 'İnsülini her gün aynı saatte ve öğünle birlikte uygulayın. Halsizlik, titreme, bayılma olursa ağzına bal sürüp kliniği hemen arayın.', [
            ['glucose', 'Kan şekeri', 'mg/dL', 80, 250, true], ['water', 'Günlük su tüketimi', 'ml', null, null, true], ['appetite', 'İştah (1 çok kötü – 5 çok iyi)', '1-5', 3, 5, true],
            ['weight', 'Kilo', 'kg', null, null, true], ['insulin', 'İnsülin dozu', 'IU', null, null, true], ['fructosamine', 'Fruktozamin', 'µmol/L', 200, 450, false]]],
        'ckd' => ['Kronik böbrek hastalığı', 60, 'Taze suyu her zaman açık tutun, böbrek diyetine bağlı kalın. Kusma, iştahsızlık veya su içmede ani değişiklikte kliniğe bilgi verin.', [
            ['water', 'Günlük su tüketimi', 'ml', null, null, true], ['appetite', 'İştah (1–5)', '1-5', 3, 5, true], ['vomit', 'Haftalık kusma sayısı', 'adet', 0, 1, true],
            ['weight', 'Kilo', 'kg', null, null, true], ['creatinine', 'Kreatinin', 'mg/dL', null, 2.0, false], ['sdma', 'SDMA', 'µg/dL', null, 18, false], ['sbp', 'Sistolik tansiyon', 'mmHg', null, 160, false]]],
        'heart' => ['Kalp yetmezliği', 30, 'Hayvan uyurken 1 dakikalık solunum sayısını sayın; 30’un üstündeyse veya öksürük artarsa kliniği arayın. İlaçları aksatmayın.', [
            ['rr', 'Uykuda solunum sayısı', 'nefes/dk', null, 30, true], ['cough', 'Öksürük (0 yok – 3 sık)', '0-3', 0, 1, true], ['energy', 'Enerji (1–5)', '1-5', 3, 5, true],
            ['weight', 'Kilo', 'kg', null, null, true], ['probnp', 'NT-proBNP', 'pmol/L', null, 900, false]]],
        'hyperthyroid' => ['Hipertiroidi', 30, 'İlaç veya diyeti aksatmayın. Kilo kaybı, aşırı iştah ya da kusma olursa not edin.', [
            ['weight', 'Kilo', 'kg', null, null, true], ['appetite', 'İştah (1–5)', '1-5', 2, 4, true], ['t4', 'Total T4', 'µg/dL', 1, 4, false]]],
        'epilepsy' => ['Epilepsi', 90, 'Nöbeti tarih, saat ve süresiyle kaydedin. 5 dakikadan uzun ya da art arda nöbette kliniği hemen arayın.', [
            ['seizures', 'Haftalık nöbet sayısı', 'adet', 0, 0, true], ['duration', 'En uzun nöbet süresi', 'sn', null, 120, true], ['phenobarbital', 'Fenobarbital düzeyi', 'µg/mL', 15, 40, false]]],
        'oa' => ['Osteoartrit / kronik ağrı', 45, 'Kısa ve sık yürüyüşler yaptırın, kayan zeminlere halı koyun. Topallama artarsa not edin.', [
            ['pain', 'Ağrı / hareket kısıtlılığı (0–10)', '0-10', 0, 4, true], ['walk', 'Günlük yürüyüş', 'dk', null, null, true], ['weight', 'Kilo', 'kg', null, null, true]]],
        'atopy' => ['Atopik dermatit', 30, 'Kaşıntı şiddetini her gün aynı saatte puanlayın; banyo ve ilaç takvimine uyun.', [
            ['itch', 'Kaşıntı (0 yok – 10 dayanılmaz)', '0-10', 0, 3, true], ['lesion', 'Deri lezyonu (0–3)', '0-3', 0, 1, true]]],
        'obesity' => ['Kilo yönetimi', 30, 'Mamayı tartarak verin, ödülleri günlük kalorinin %10’unu geçmeyecek şekilde sınırlayın.', [
            ['weight', 'Kilo', 'kg', null, null, true], ['food', 'Günlük mama', 'g', null, null, true], ['walk', 'Günlük yürüyüş', 'dk', null, null, true]]],
        'custom' => ['Kronik takip', 30, '', [['weight', 'Kilo', 'kg', null, null, true]]],
    ];

    public function __construct(private PDO $db) {}

    public function ensure(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_care_plan (
            id char(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id char(32) NOT NULL, patient_id varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            template varchar(20) NOT NULL, title varchar(120) NOT NULL, params mediumtext NOT NULL, every_days smallint unsigned NOT NULL DEFAULT 30,
            next_check date NOT NULL, owner_note text NOT NULL, active tinyint(1) NOT NULL DEFAULT 1, created_by varchar(160) NOT NULL DEFAULT '',
            created_at int unsigned NOT NULL, KEY clinic_care_plan_patient (partner_id, patient_id), KEY clinic_care_plan_due (partner_id, active, next_check)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_care_log (
            id char(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, plan_id char(32) CHARACTER SET ascii NOT NULL, partner_id char(32) NOT NULL,
            at int unsigned NOT NULL, source varchar(10) NOT NULL, author varchar(160) NOT NULL DEFAULT '', vals mediumtext NOT NULL, note varchar(1000) NOT NULL DEFAULT '',
            flags varchar(400) NOT NULL DEFAULT '', seen tinyint(1) NOT NULL DEFAULT 0, KEY clinic_care_log_plan (plan_id, at), KEY clinic_care_log_flag (partner_id, seen, at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private static function today(int $now): string { return CareTeam::today($now); }
    private static function add(string $date, int $days): string { return (new \DateTimeImmutable($date))->modify('+'.$days.' days')->format('Y-m-d'); }
    private static function who(array $actor): string { return mb_substr((string)(($actor['name'] ?? '') !== '' ? $actor['name'] : ($actor['identifier'] ?? '')), 0, 160); }

    private static function params(array $tpl, ?array $custom): array
    {
        $out = [];
        foreach ($tpl[3] as [$key, $label, $unit, $min, $max, $owner]) $out[] = compact('key', 'label', 'unit', 'min', 'max', 'owner');
        foreach (array_slice($custom ?? [], 0, 8) as $c) {
            if (!is_array($c) || !is_string($c['label'] ?? null) || trim($c['label']) === '') continue;
            $num = static fn($v) => is_numeric($v) ? (float)$v : null;
            $out[] = ['key' => 'c'.substr(md5((string)$c['label']), 0, 6), 'label' => mb_substr(trim($c['label']), 0, 60), 'unit' => mb_substr(trim((string)($c['unit'] ?? '')), 0, 16),
                'min' => $num($c['min'] ?? null), 'max' => $num($c['max'] ?? null), 'owner' => (bool)($c['owner'] ?? true)];
        }
        return $out;
    }

    /** Sınır dışı değerler: "Etiket 312 mg/dL (üst sınır 250)". */
    public static function flags(array $params, array $values): array
    {
        $flags = [];
        foreach ($params as $p) {
            if (!isset($values[$p['key']])) continue;
            $v = (float)$values[$p['key']];
            if ($p['max'] !== null && $v > $p['max']) $flags[] = $p['label'].' '.$values[$p['key']].' '.$p['unit'].' (üst sınır '.$p['max'].')';
            elseif ($p['min'] !== null && $v < $p['min']) $flags[] = $p['label'].' '.$values[$p['key']].' '.$p['unit'].' (alt sınır '.$p['min'].')';
        }
        return $flags;
    }

    private function plan(string $partner, string $id): array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new RuntimeException('Takip planı bulunamadı.', 404);
        $q = $this->db->prepare('SELECT * FROM clinic_care_plan WHERE id=? AND partner_id=?');
        $q->execute([$id, $partner]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Takip planı bulunamadı.', 404);
        $row['params'] = json_decode($row['params'], true) ?: [];
        return $row;
    }

    private function logs(string $plan, int $limit): array
    {
        $q = $this->db->prepare('SELECT id, at, source, author, vals, note, flags FROM clinic_care_log WHERE plan_id=? ORDER BY at DESC LIMIT '.(int)$limit);
        $q->execute([$plan]);
        return array_map(static fn($r) => ['id' => $r['id'], 'at' => (int)$r['at'], 'source' => $r['source'], 'author' => $r['author'],
            'values' => json_decode($r['vals'], true) ?: [], 'note' => $r['note'], 'flags' => $r['flags'] === '' ? [] : explode(' · ', $r['flags'])], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function shape(array $row, array $logs, bool $owner): array
    {
        $params = $owner ? array_values(array_filter($row['params'], static fn($p) => $p['owner'])) : $row['params'];
        return ['id' => $row['id'], 'patient' => $row['patient_id'], 'template' => $row['template'], 'title' => $row['title'], 'params' => $params,
            'everyDays' => (int)$row['every_days'], 'nextCheck' => $row['next_check'], 'ownerNote' => $row['owner_note'], 'active' => (bool)$row['active'],
            'by' => $row['created_by'], 'createdAt' => (int)$row['created_at'], 'logs' => $logs];
    }

    private function insertLog(array $plan, array $in, string $source, string $author, int $now, bool $ownerOnly): array
    {
        $vals = [];
        $raw = is_array($in['values'] ?? null) ? $in['values'] : [];
        foreach ($plan['params'] as $p) {
            if ($ownerOnly && !$p['owner']) continue;
            $v = $raw[$p['key']] ?? '';
            if ($v === '' || $v === null) continue;
            if (!is_numeric($v) || abs((float)$v) > 1e7) throw new RuntimeException($p['label'].' sayı olmalı.', 422);
            $vals[$p['key']] = (string)(0 + $v);
        }
        $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 1000);
        if (!$vals && $note === '') throw new RuntimeException('En az bir değer veya not girin.', 422);
        $flags = self::flags($plan['params'], $vals);
        $id = bin2hex(random_bytes(16));
        $this->db->prepare('INSERT INTO clinic_care_log(id,plan_id,partner_id,at,source,author,vals,note,flags,seen) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $plan['id'], $plan['partner_id'], $now, $source, $author, json_encode($vals, JSON_UNESCAPED_UNICODE), $note, implode(' · ', $flags), $source === 'clinic' ? 1 : 0]);
        return ['id' => $id, 'flags' => $flags];
    }

    // ---- Klinik ----
    public function clinic(WorkspaceRepository $repo, array $actor, ?object $in, string $patient, int $now): array
    {
        if (!ClinicAccess::allowed($actor, 'patients', $in !== null) || !ClinicAccess::feature($actor, 'chronic', $in !== null)) throw new RuntimeException('Kronik takip için yetkiniz yok.', 403);
        $this->ensure();
        $partner = (string)$actor['partner_id'];
        if ($in === null) {
            if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $patient)) throw new RuntimeException('Hasta seçin.', 422);
            $q = $this->db->prepare('SELECT * FROM clinic_care_plan WHERE partner_id=? AND patient_id=? ORDER BY active DESC, created_at DESC');
            $q->execute([$partner, $patient]);
            $plans = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) { $row['params'] = json_decode($row['params'], true) ?: []; $plans[] = self::shape($row, $this->logs($row['id'], 60), false); }
            $this->db->prepare("UPDATE clinic_care_log l JOIN clinic_care_plan p ON p.id=l.plan_id SET l.seen=1 WHERE p.partner_id=? AND p.patient_id=? AND l.seen=0")->execute([$partner, $patient]);
            $templates = []; foreach (self::TEMPLATES as $k => $t) $templates[] = ['key' => $k, 'name' => $t[0], 'every' => $t[1], 'tip' => $t[2]];
            return ['plans' => $plans, 'templates' => $templates];
        }
        $action = (string)($in->action ?? '');
        if ($action === 'create') {
            $pid = (string)($in->patient ?? '');
            if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $pid)) throw new RuntimeException('Hasta seçin.', 422);
            $state = $repo->load('partner:'.$partner)['state'];
            $found = false; foreach ($state->patients ?? [] as $p) if ($p->id === $pid) $found = true;
            if (!$found) throw new RuntimeException('Hasta bulunamadı.', 404);
            $key = (string)($in->template ?? '');
            if (!isset(self::TEMPLATES[$key])) throw new RuntimeException('Şablon seçin.', 422);
            $tpl = self::TEMPLATES[$key];
            $every = (int)($in->everyDays ?? $tpl[1]);
            if ($every < 1 || $every > 365) throw new RuntimeException('Kontrol aralığı 1–365 gün olmalı.', 422);
            $title = mb_substr(trim((string)($in->title ?? '')) ?: $tpl[0], 0, 120);
            $custom = json_decode(json_encode($in->custom ?? []), true);
            $id = bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO clinic_care_plan(id,partner_id,patient_id,template,title,params,every_days,next_check,owner_note,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $partner, $pid, $key, $title, json_encode(self::params($tpl, is_array($custom) ? $custom : []), JSON_UNESCAPED_UNICODE), $every,
                    self::add(self::today($now), $every), mb_substr(trim((string)($in->ownerNote ?? '')) ?: $tpl[2], 0, 2000), self::who($actor), $now]);
            return ['id' => $id];
        }
        $plan = $this->plan($partner, (string)($in->plan ?? ''));
        if ($action === 'log') {
            $r = $this->insertLog($plan, json_decode(json_encode($in), true), 'clinic', self::who($actor), $now, false);
            $this->db->prepare('UPDATE clinic_care_plan SET next_check=? WHERE id=?')->execute([self::add(self::today($now), (int)$plan['every_days']), $plan['id']]);
            return $r;
        }
        if ($action === 'close' || $action === 'reopen') {
            $this->db->prepare('UPDATE clinic_care_plan SET active=? WHERE id=?')->execute([$action === 'reopen' ? 1 : 0, $plan['id']]);
            return ['ok' => true];
        }
        if ($action === 'note') {
            $this->db->prepare('UPDATE clinic_care_plan SET owner_note=?, every_days=? WHERE id=?')->execute([mb_substr(trim((string)($in->ownerNote ?? '')), 0, 2000),
                max(1, min(365, (int)($in->everyDays ?? $plan['every_days']))), $plan['id']]);
            return ['ok' => true];
        }
        throw new RuntimeException('İşlem geçersiz.', 422);
    }

    // ---- Hasta sahibi (bakım koçu) ----
    private function ownerPets(array $actor, int $now): array
    {
        $shared = CareTeam::portalPatients($this->db, (string)$actor['partner_id'], (string)$actor['customer_id'], $now);
        $state = (new ClinicRecords($this->db))->ownerSlice('partner:'.$actor['partner_id'], (string)$actor['customer_id'], array_keys($shared));
        if ($state === null) throw new RuntimeException('Hasta sahibi ilişkisi doğrulanamadı.', 403);
        $ids = [];
        foreach ($state->patients ?? [] as $p) if ((($p->owner ?? '') === $actor['customer_id'] || isset($shared[$p->id])) && !PatientIdentity::hiddenFromOwner($p)) $ids[$p->id] = $p->name ?? '';
        return $ids;
    }

    public function owner(array $actor, ?object $in, int $now): array
    {
        if (($actor['role'] ?? '') !== 'customer') throw new RuntimeException('Hasta sahibi hesabı gerekli.', 403);
        $this->ensure();
        $pets = $this->ownerPets($actor, $now);
        if ($in === null) {
            if (!$pets) return ['plans' => []];
            $in2 = implode(',', array_fill(0, count($pets), '?'));
            $q = $this->db->prepare("SELECT * FROM clinic_care_plan WHERE partner_id=? AND active=1 AND patient_id IN ($in2) ORDER BY created_at DESC");
            $q->execute([$actor['partner_id'], ...array_keys($pets)]);
            $plans = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $row['params'] = json_decode($row['params'], true) ?: [];
                $s = self::shape($row, $this->logs($row['id'], 30), true);
                $s['patientName'] = $pets[$row['patient_id']] ?? '';
                $keys = array_column($s['params'], 'key');
                foreach ($s['logs'] as &$l) { $l['values'] = array_intersect_key($l['values'], array_flip($keys)); unset($l['author']); }
                $plans[] = $s;
            }
            return ['plans' => $plans];
        }
        $plan = $this->plan((string)$actor['partner_id'], (string)($in->plan ?? ''));
        if (!isset($pets[$plan['patient_id']]) || !$plan['active']) throw new RuntimeException('Bu takip planına erişiminiz yok.', 403);
        $q = $this->db->prepare("SELECT COUNT(*) FROM clinic_care_log WHERE plan_id=? AND source='owner' AND at>?");
        $q->execute([$plan['id'], $now - 86400]);
        if ((int)$q->fetchColumn() >= 24) throw new RuntimeException('Bugün için en fazla 24 kayıt girilebilir.', 429);
        return $this->insertLog($plan, json_decode(json_encode($in), true), 'owner', (string)($actor['name'] ?? ''), $now, true);
    }

    /** Klinik uyarıları: sahibin girdiği sınır dışı değerler ve zamanı gelen kronik kontroller. */
    public static function alerts(PDO $db, string $partner, int $now): array
    {
        $items = [];
        try {
            $q = $db->prepare("SELECT l.id, l.at, l.flags, p.patient_id, p.title FROM clinic_care_log l JOIN clinic_care_plan p ON p.id=l.plan_id
                WHERE l.partner_id=? AND l.seen=0 AND l.flags<>'' AND l.at>=? ORDER BY l.at DESC LIMIT 20");
            $q->execute([$partner, $now - 14 * 86400]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $items[] = ['key' => 'care:'.$r['id'], 'kind' => 'care', 'tone' => 'warn', 'title' => 'Bakım günlüğü · sınır dışı değer',
                'body' => $r['title'].' · '.$r['flags'], 'href' => '#patient/'.rawurlencode($r['patient_id']), 'time' => (int)$r['at'], 'auto' => false];
            $q = $db->prepare("SELECT id, patient_id, title, next_check FROM clinic_care_plan WHERE partner_id=? AND active=1 AND next_check<=? ORDER BY next_check LIMIT 20");
            $q->execute([$partner, self::today($now)]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $items[] = ['key' => 'care-due:'.$r['id'].':'.$r['next_check'], 'kind' => 'care', 'tone' => 'info', 'title' => 'Kronik kontrol zamanı geldi',
                'body' => $r['title'].' · '.$r['next_check'], 'href' => '#patient/'.rawurlencode($r['patient_id']), 'time' => strtotime($r['next_check'].' 09:00:00') ?: $now, 'auto' => false];
        } catch (\PDOException) {}
        return $items;
    }

    // ---- Sade dilde sonuç ----
    private const PLAIN = [
        'kreatinin|creatinine|crea' => ['böbrek süzme değeri', 'Böbreklerin atık süzme işlevini gösterir; yüksekliği böbreklerin daha yakından izlenmesi gerektiğini düşündürebilir.', 'Genellikle önemsizdir; kas kitlesi düşük hayvanlarda görülebilir.'],
        'üre|bun|urea' => ['kandaki üre', 'Böbrek işlevi, susuzluk veya yüksek proteinli beslenmeyle yükselebilir.', 'Düşük proteinli beslenme veya karaciğer işleviyle ilişkili olabilir.'],
        'sdma' => ['erken böbrek değeri (SDMA)', 'Böbrek işlevindeki azalmayı erken gösterebilir; hekiminiz tekrar ölçüm isteyebilir.', ''],
        'alt|sgpt' => ['karaciğer enzimi (ALT)', 'Karaciğer hücrelerinde zorlanma olabileceğini gösterir; ilaçlar ve başka hastalıklar da etkileyebilir.', ''],
        'alp|alkalen' => ['karaciğer/kemik enzimi (ALP)', 'Karaciğer, safra yolları, hormonlar (kortizon) veya genç hayvanlarda kemik gelişimiyle yükselebilir.', ''],
        'ast|sgot' => ['kas/karaciğer enzimi (AST)', 'Kas veya karaciğer hasarında yükselebilir.', ''],
        'ggt' => ['safra yolu enzimi (GGT)', 'Safra akışında sorun olabileceğini düşündürebilir.', ''],
        'glukoz|glucose|glu' => ['kan şekeri', 'Stres, yemek sonrası ya da şeker hastalığında yükselebilir.', 'Açlık, enfeksiyon veya insülin fazlalığında düşebilir; halsizlik olursa kliniği arayın.'],
        'total protein|tp' => ['toplam protein', 'Susuzluk veya iltihabi durumlarda yükselebilir.', 'Beslenme, bağırsak veya böbrek kaybıyla düşebilir.'],
        'albumin|alb' => ['albümin (kan proteini)', 'Genellikle susuzlukla ilişkilidir.', 'Karaciğer, bağırsak veya böbrekten protein kaybında düşebilir.'],
        'kolesterol|chol' => ['kolesterol', 'Yemek sonrası, hormon hastalıkları veya karaciğer sorunlarında yükselebilir.', ''],
        'trigliserit|trig' => ['kan yağı (trigliserit)', 'Aç kalınmadan alınan örnekte veya pankreatitte yükselebilir.', ''],
        'lipaz|lipase|spec|pli' => ['pankreas enzimi', 'Pankreasta iltihap olabileceğini düşündürebilir.', ''],
        'amilaz|amylase' => ['pankreas enzimi (amilaz)', 'Pankreas veya böbrek sorunlarında yükselebilir.', ''],
        'fosfor|phos' => ['fosfor', 'Böbrek hastalığında veya genç hayvanlarda yükselebilir.', ''],
        'kalsiyum|calcium|ca' => ['kalsiyum', 'Bazı hormon ve tümör hastalıklarında yükselebilir; hekiminiz ayrıntılı değerlendirir.', 'Gebelik/emzirme veya böbrek sorunlarında düşebilir.'],
        'potasyum|kalium|k\b' => ['potasyum', 'Böbrek veya hormon sorunlarında yükselebilir; kalp ritmini etkileyebilir.', 'Kusma, ishal veya böbrek kaybında düşebilir; halsizlik yapabilir.'],
        'sodyum|natrium|na\b' => ['sodyum', 'Susuzlukta yükselebilir.', 'Kusma, ishal veya hormon sorunlarında düşebilir.'],
        'bilirubin|tbil' => ['bilirubin (sarılık değeri)', 'Karaciğer, safra yolu veya kan yıkımı sorunlarında yükselir.', ''],
        't4' => ['tiroit hormonu (T4)', 'Tiroit bezinin fazla çalıştığını gösterebilir (kedilerde sık).', 'Tiroit bezinin az çalıştığını veya başka bir hastalığın etkisini gösterebilir.'],
        'wbc|lökosit|leukocyte' => ['beyaz kan hücreleri', 'Enfeksiyon, iltihap veya stres yanıtı olabilir.', 'Bağışıklık sisteminin baskılandığını gösterebilir.'],
        'rbc|eritrosit' => ['kırmızı kan hücreleri', 'Genellikle susuzlukla ilişkilidir.', 'Kansızlık (anemi) olabileceğini gösterir.'],
        'hgb|hemoglobin' => ['hemoglobin', 'Genellikle susuzlukla ilişkilidir.', 'Kansızlık (anemi) olabileceğini gösterir.'],
        'hct|hematokrit|pcv' => ['kan hücre oranı (hematokrit)', 'Susuzlukta yükselebilir.', 'Kansızlık (anemi) olabileceğini gösterir.'],
        'plt|trombosit|platelet' => ['pıhtılaşma hücreleri (trombosit)', 'İltihabi durumlarda yükselebilir.', 'Kanama eğilimi yaratabilir; morluk veya kanama görürseniz kliniği arayın.'],
        'neu|nötrofil|neutrophil' => ['nötrofil (bakteriye karşı savunma hücresi)', 'Bakteriyel enfeksiyon, iltihap veya stres olabilir.', 'Bağışıklık zayıflığı olabileceğini gösterir.'],
        'lym|lenfosit|lymphocyte' => ['lenfosit (bağışıklık hücresi)', 'Bazı enfeksiyonlarda veya genç hayvanlarda yükselebilir.', 'Stres veya kortizon etkisiyle düşebilir.'],
        'eos|eozinofil|eosinophil' => ['eozinofil (alerji/parazit hücresi)', 'Alerji veya parazit olabileceğini düşündürebilir.', ''],
        'usg|dansite|specific gravity' => ['idrar yoğunluğu', 'İdrar yoğun; az su içme veya susuzluk olabilir.', 'İdrar seyreltik; çok su içme, böbrek veya hormon sorunlarıyla ilişkili olabilir.'],
    ];

    /** Hasta sahibine sade açıklama (yalnız sınır dışı değerler; teşhis koymaz). */
    public static function plain(string $name, string $flag): string
    {
        if (!in_array($flag, ['H', 'L'], true)) return '';
        $n = DrugSafety::fold($name);
        foreach (self::PLAIN as $pattern => [$label, $high, $low]) {
            if (preg_match('~(^|[^a-z0-9])('.DrugSafety::fold($pattern).')([^a-z0-9]|$)~u', $n)) {
                $text = $flag === 'H' ? $high : $low;
                if ($text === '') return '';
                return mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1).' '.($flag === 'H' ? 'yüksek' : 'düşük').': '.$text;
            }
        }
        return '';
    }
}
