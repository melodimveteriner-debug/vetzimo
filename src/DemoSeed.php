<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;

/**
 * Demo hesaplarına örnek klinik: her demoda aynı kurgusal veriler (hasta sahibi, hasta, ürün/hizmet, alış, satış, tahsilat,
 * randevular, muayene, tetkikler, reçete, ameliyat, yoğun bakım, aşılar, gebe kedi ve köpek, onam formları). Şablon
 * src/data/demo-seed.json (tools/demo-seed-build.mjs, uygulamanın kayıt modeliyle üretilir); tarihler bugüne kaydırılır.
 * Her kayıt demoSeed="1" taşır. Üst pakete geçişte ve demo süresi bittiğinde örnek kayıtlar ve onlara bağlı kayıtlar
 * kaldırılır; hesap boş bir veritabanıyla devam eder. Silme süresi dolan hesap PartnerLifecycle ile bütünüyle silinir.
 */
final class DemoSeed
{
    private const FILE = __DIR__.'/data/demo-seed.json';
    /** Bir kaydın başka kayda bağlandığı alanlar (örnek kayıt silinince bağlı kayıt da gider). */
    private const LINKS = ['owner', 'client', 'patient', 'sale', 'purchase', 'product', 'supplier', 'exam', 'stay', 'surgery', 'appointmentId', 'customer'];

    public function __construct(private readonly PDO $db) {}

    private static function template(): array
    {
        static $t = null;
        return $t ??= json_decode((string)file_get_contents(self::FILE), true, 64, JSON_THROW_ON_ERROR);
    }

    /** Şablondaki tüm tarihleri (YYYY-AA-GG) $days gün kaydırır; saat ve diğer metinler korunur. */
    private static function shift(string $value, int $days): string
    {
        if ($days === 0 || !preg_match('/20\d\d-\d\d-\d\d/', $value)) return $value;
        return (string)preg_replace_callback('/(?<!\d)(20\d\d-\d\d-\d\d)(?!\d)/', static fn($m) => (new \DateTimeImmutable($m[1]))->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d'), $value);
    }

    private static function today(int $now): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
    }

    /**
     * Demo örnek numaraları: 0500 000 0xxx (Türkiye'de tahsis edilmemiş blok). Bu numaralara SMS/WhatsApp kuyruğa hiç alınmaz;
     * demodaki örnek hasta sahiplerine yanlışlıkla gerçek bir kişiye mesaj gitmez.
     */
    public static function fakePhone(string $phone): bool
    {
        $d = (string)preg_replace('/\D/', '', $phone);
        $d = (string)preg_replace('/\A(?:0090|90|0)(?=5\d{9}\z)/', '', $d);
        return preg_match('/\A5000000\d{3}\z/', $d) === 1;
    }

    public static function isSeeded(object $state): bool
    {
        return ($state->preferences->demoSeeded ?? '') !== '';
    }

    /** Örnek kayıtları bugüne göre hazırlayıp duruma ekler (aynı kimlikli kayıt varsa atlanır). Eklenen kayıt sayısını döndürür. */
    public static function merge(object $state, int $now): int
    {
        $t = self::template();
        $days = (int)round(((new \DateTimeImmutable(self::today($now)))->getTimestamp() - (new \DateTimeImmutable($t['base']))->getTimestamp()) / 86400);
        $branch = 'merkez';
        foreach ($state->branches ?? [] as $b) if (($b->status ?? '') !== 'Pasif' && ($b->sharedWith ?? '') === '') { $branch = (string)$b->id; break; }
        $added = 0;
        foreach ($t['state'] as $collection => $rows) {
            if (!preg_match('/\A[a-zA-Z]{2,40}\z/', $collection)) continue;
            $have = [];
            foreach ($state->$collection ?? [] as $r) if (is_object($r) && isset($r->id)) $have[$r->id] = true;
            $list = is_array($state->$collection ?? null) ? $state->$collection : [];
            foreach ($rows as $row) {
                if (isset($have[$row['id']])) continue;
                $o = new \stdClass();
                foreach ($row as $k => $v) $o->$k = $k === 'branch' ? $branch : self::shift((string)$v, $days);
                $list[] = $o; $added++;
            }
            $state->$collection = $list;
        }
        if (!isset($state->preferences) || !is_object($state->preferences)) $state->preferences = new \stdClass();
        $state->preferences->demoSeeded = self::today($now);
        $state->preferences->demoPhones = '1';
        return $added;
    }

    /** Örnek kayıtları ve onlara bağlı kayıtları kaldırır (geçişte "boş veritabanı"). Kaldırılan kayıt sayısını döndürür. */
    public static function strip(object $state): int
    {
        $gone = [];
        foreach (get_object_vars($state) as $k => $rows) {
            if (!is_array($rows)) continue;
            foreach ($rows as $r) if (is_object($r) && ($r->demoSeed ?? '') === '1' && isset($r->id)) $gone[$r->id] = true;
        }
        if (!$gone) { unset($state->preferences->demoSeeded); return 0; }
        // Bağlı kayıtlar: örnek hastaya kullanıcının girdiği muayene, örnek satışa girilen tahsilat vb. de gider (döngüyle zincirleme).
        do {
            $more = false;
            foreach (get_object_vars($state) as $k => $rows) {
                if (!is_array($rows) || $k === 'branches') continue;
                foreach ($rows as $r) {
                    if (!is_object($r) || isset($gone[$r->id ?? ''])) continue;
                    foreach (self::LINKS as $f) if (isset($r->$f) && is_string($r->$f) && isset($gone[$r->$f])) { $gone[$r->id] = true; $more = true; break; }
                    if (!isset($gone[$r->id ?? '']) && isset($r->items) && is_string($r->items) && str_contains($r->items, '"demo-')) {
                        foreach ((array)json_decode($r->items, true) as $it) if (isset($it['product'], $gone[$it['product']])) { $gone[$r->id] = true; $more = true; break; }
                    }
                }
            }
        } while ($more);
        $removed = 0;
        foreach (get_object_vars($state) as $k => $rows) {
            if (!is_array($rows) || $k === 'branches') continue;
            $keep = array_values(array_filter($rows, static fn($r) => !is_object($r) || !isset($gone[$r->id ?? ''])));
            $removed += count($rows) - count($keep);
            $state->$k = $keep;
        }
        unset($state->preferences->demoSeeded);
        return $removed;
    }

    /** Demo açılışında: çalışma alanına örnek kayıtlar + gebelik ve onam tabloları. Bir kez çalışır. */
    public function apply(WorkspaceRepository $repo, string $partner, int $now, bool $refill = false): bool
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $partner)) return false;
        for ($try = 0; $try < 3; $try++) {
            $loaded = $repo->load('partner:'.$partner);
            $state = $loaded['state'] ?? self::blank($this->clinicName($partner));
            // Elle ekleme: işaret var ama örnek hastalar yoksa (sonradan silinmiş) yeniden eklenir.
            if ($refill && self::isSeeded($state) && !array_filter((array)($state->patients ?? []), static fn($p) => is_object($p) && ($p->demoSeed ?? '') === '1')) unset($state->preferences->demoSeeded);
            if (self::isSeeded($state)) return false;
            if (!$refill && ($state->preferences->demoCleared ?? '') !== '') return false; // üst pakete geçmiş klinik
            self::merge($state, $now);
            if ($repo->save('partner:'.$partner, (int)$loaded['revision'], $state) !== null) { $this->sideTables($partner, $state, $now); return true; }
        }
        return false;
    }

    /** Hiç açılmamış çalışma alanı: uygulamanın ilk açılışta oluşturduğu boş klinikle aynı temel (tercihler + merkez şube). */
    private static function blank(string $clinic): object
    {
        $state = (object)['version'=>1, 'demo'=>false,
            'preferences'=>(object)['menu'=>'left','customerLabel'=>'Müşteriler','showPublicNotes'=>'Evet','warnings'=>'Evet','opens'=>'10:00','closes'=>'23:00','slot'=>'30',
                'clinic'=>$clinic !== '' ? $clinic : 'VetZimo','themeColor'=>'#dcd8f4','phone'=>'','email'=>'','address'=>'','invoiceName'=>'','taxOffice'=>'','taxNo'=>''],
            'branches'=>[(object)['id'=>'merkez','name'=>'Merkez','city'=>'','status'=>'Aktif']]];
        foreach (['clients','patients','appointments','exams','labs','treatments','followups','prescriptions','stays','surgeries','tasks','products','suppliers','purchases',
            'sales','collections','payments','expenses','templates','weights','stockLots','stockMoves','clinicNotes','messages','users','dealers','activity','visitors',
            'vaccineCatalog','documents','support'] as $k) $state->$k = [];
        return $state;
    }

    private function clinicName(string $partner): string
    {
        try { $q = $this->db->prepare('SELECT name FROM partner_account WHERE id=?'); $q->execute([$partner]); return mb_substr((string)$q->fetchColumn(), 0, 120); }
        catch (\PDOException) { return ''; }
    }

    /** Örnek hasta sahiplerinin telefonlarını şablondaki sahte numaralara çevirir (kullanıcının eklediği kayıtlara dokunmaz). */
    public function fixPhones(WorkspaceRepository $repo, string $partner): bool
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $partner)) return false;
        $phones = [];
        foreach (self::template()['state']['clients'] ?? [] as $c) $phones[$c['id']] = $c['phone'];
        for ($try = 0; $try < 3; $try++) {
            $loaded = $repo->load('partner:'.$partner);
            $state = $loaded['state'] ?? null;
            if (!is_object($state)) return false;
            foreach ($state->clients ?? [] as $c) if (is_object($c) && ($c->demoSeed ?? '') === '1' && isset($phones[$c->id ?? ''])) $c->phone = $phones[$c->id];
            if (!isset($state->preferences) || !is_object($state->preferences)) $state->preferences = new \stdClass();
            $state->preferences->demoPhones = '1';
            if ($repo->save('partner:'.$partner, (int)$loaded['revision'], $state) !== null) return true;
        }
        return false;
    }

    /** Üst pakete geçişte / demo bitiminde: örnek kayıtları ve gebelik-onam örneklerini kaldırır. */
    public function clear(WorkspaceRepository $repo, string $partner): int
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $partner)) return 0;
        // Büyükbaş örnek işletmeleri çalışma alanından bağımsız tablolarda: her durumda temizlenir.
        try { (new Livestock($this->db))->clearDemo($partner); } catch (\Throwable) {}
        $removed = 0;
        for ($try = 0; $try < 3; $try++) {
            $loaded = $repo->load('partner:'.$partner);
            $state = $loaded['state'] ?? null;
            if (!is_object($state)) break;
            $had = self::isSeeded($state);
            $removed = self::strip($state);
            if (!$had && $removed === 0) break;
            // Temizlenen klinikte örnek veri kendiliğinden (açılışta / günlük görevde) yeniden eklenmez.
            if (!isset($state->preferences) || !is_object($state->preferences)) $state->preferences = new \stdClass();
            $state->preferences->demoCleared = gmdate('Y-m-d');
            if ($repo->save('partner:'.$partner, (int)$loaded['revision'], $state) !== null) break;
            $removed = 0;
        }
        $this->clearSideTables($partner);
        return $removed;
    }

    /**
     * Örnek hasta/hasta sahibi kimlikleri "demo-" ile başlar. Bunlara bağlı, çalışma alanı dışındaki tüm klinik tablolarındaki
     * kayıtlar (gebelik, onam, evden takip, teklif, ilan, ödeme, izin, mesaj vb.) silinir. Sorgu her zaman bayi kimliğiyle sınırlıdır.
     */
    private function clearSideTables(string $partner): int
    {
        $n = 0;
        try {
            $cols = $this->db->query("SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c
                JOIN information_schema.COLUMNS p ON p.TABLE_SCHEMA=c.TABLE_SCHEMA AND p.TABLE_NAME=c.TABLE_NAME AND p.COLUMN_NAME='partner_id'
                WHERE c.TABLE_SCHEMA=DATABASE() AND c.COLUMN_NAME IN ('patient_id','customer_id','client_id')")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) { return 0; }
        $by = [];
        foreach ($cols as $c) {
            $t = (string)$c['TABLE_NAME'];
            if (!preg_match('/\A(clinic|pet|owner|inbox)_[a-z0-9_]{1,60}\z/', $t)) continue; // kimlik ve büyükbaş tablolarına dokunulmaz
            $by[$t][] = (string)$c['COLUMN_NAME'];
        }
        foreach ($by as $t => $list) {
            $where = implode(' OR ', array_map(static fn($c) => "`$c` LIKE 'demo-%'", array_unique($list)));
            try { $q = $this->db->prepare("DELETE FROM `$t` WHERE partner_id=? AND ($where)"); $q->execute([$partner]); $n += $q->rowCount(); }
            catch (\PDOException) { /* tablo/sütun yoksa atlanır */ }
        }
        return $n;
    }

    /**
     * Bayi uygulamayı açtığında (çalışma alanı okunurken): bugün etkin demo (deneme) dönemi varsa, ücretli/atanmış dönemi
     * yoksa ve örnek veri henüz eklenmemişse hemen ekler. Demo olmayan klinikte tek küçük sorgu çalışır.
     * Günlük görev (cron) kurulmamış sunucularda da mevcut demoların örnek veriyi alması bunu sağlar.
     */
    public static function ensureActive(PDO $db, string $partner, int $now): bool
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $partner)) return false;
        $today = self::today($now);
        $q = $db->prepare("SELECT 1 FROM clinic_subscription s WHERE s.partner_id=? AND s.kind='trial' AND s.starts_on<=? AND s.ends_on>=?
            AND NOT EXISTS (SELECT 1 FROM clinic_subscription x WHERE x.partner_id=s.partner_id AND x.kind IN ('paid','assigned')) LIMIT 1");
        $q->execute([$partner, $today, $today]);
        if (!$q->fetchColumn()) return false;
        // Hızlı yol: çalışma alanı üst bilgisindeki tercihlerde işaret varsa kayıtlar yüklenmez.
        $m = $db->prepare('SELECT payload FROM clinic_workspace WHERE user_id=?');
        $m->execute(['partner:'.$partner]);
        $meta = json_decode((string)$m->fetchColumn());
        // Önceki sürümde eklenen örnek hasta sahiplerinin numaraları (0555…) bir kez sahte bloğa (0500 000 0xxx) çevrilir.
        if (is_object($meta) && ($meta->preferences->demoSeeded ?? '') !== '' && ($meta->preferences->demoPhones ?? '') !== '1') { (new self($db))->fixPhones(new WorkspaceRepository($db), $partner); return false; }
        if (is_object($meta) && (($meta->preferences->demoSeeded ?? '') !== '' || ($meta->preferences->demoCleared ?? '') !== '')) return false;
        return (new self($db))->apply(new WorkspaceRepository($db), $partner, $now);
    }

    /**
     * Merkez paneli · demo hesaplarında örnek veri: ücretli dönemi hiç olmayan etkin bayiler (deneme, yönetici ataması,
     * süreli deneme) ve örnek verinin durumu; neden eklenmediği açıkça yazılır.
     */
    public static function overview(PDO $db, int $now, int $limit = 300): array
    {
        $today = self::today($now);
        $q = $db->prepare("SELECT p.id,p.name,p.active,
              (SELECT GROUP_CONCAT(CONCAT(x.kind,':',x.starts_on,':',x.ends_on) ORDER BY x.ends_on DESC SEPARATOR '|') FROM clinic_subscription x WHERE x.partner_id=p.id) terms
            FROM partner_account p
            WHERE EXISTS (SELECT 1 FROM clinic_subscription t WHERE t.partner_id=p.id AND t.kind IN ('trial','upgrade','assigned') AND t.ends_on>=?)
              AND NOT EXISTS (SELECT 1 FROM clinic_subscription y WHERE y.partner_id=p.id AND y.kind='paid')
            ORDER BY p.created_at DESC LIMIT ".(int)$limit);
        $q->execute([$today]);
        $rows = [];
        $cnt = $db->prepare("SELECT COUNT(*) FROM clinic_record r JOIN clinic_record_set s ON s.id=r.set_id WHERE s.workspace_id=? AND r.collection='patients' AND r.record_id LIKE 'demo-%'");
        $meta = $db->prepare('SELECT payload,revision FROM clinic_workspace WHERE user_id=?');
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $terms = [];
            foreach (array_filter(explode('|', (string)$p['terms'])) as $t) { [$k, $a, $b] = explode(':', $t) + ['', '', '']; $terms[] = ['kind' => $k, 'starts' => $a, 'ends' => $b]; }
            $current = null;
            foreach ($terms as $t) if ($t['starts'] <= $today && $t['ends'] >= $today && $t['kind'] !== 'upgrade') { $current = $t; break; }
            $meta->execute(['partner:'.$p['id']]); $m = $meta->fetch(PDO::FETCH_ASSOC) ?: null;
            $pref = $m ? (json_decode((string)$m['payload'])->preferences ?? null) : null;
            $cnt->execute(['partner:'.$p['id']]); $patients = (int)$cnt->fetchColumn();
            $hasAssigned = (bool)array_filter($terms, static fn($t) => $t['kind'] === 'assigned');
            $reason = match (true) {
                (int)$p['active'] !== 1 => 'Hesap kapalı (süre bitmiş).',
                $current === null => 'Bugün geçerli dönemi yok (ileri tarihli veya yalnız süreli deneme).',
                $current['kind'] !== 'trial' || $hasAssigned => 'Dönem türü “Yönetici ataması”: otomatik eklenmez, isterseniz elle ekleyin.',
                default => '',
            };
            $rows[] = ['id' => $p['id'], 'name' => (string)$p['name'], 'active' => (int)$p['active'] === 1, 'kind' => $current['kind'] ?? '', 'ends' => $current['ends'] ?? ($terms[0]['ends'] ?? ''),
                'seeded' => is_object($pref) ? (string)($pref->demoSeeded ?? '') : '', 'patients' => $patients, 'workspace' => $m !== null, 'auto' => $reason === '', 'reason' => $reason];
        }
        return $rows;
    }

    /** Merkez: seçilen bayiye örnek veriyi elle ekler veya kaldırır. Hata mesajı olduğu gibi döner (tanı için). */
    public static function force(PDO $db, string $partner, string $action, int $now): array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $partner)) throw new \RuntimeException('Bayi geçersiz.', 422);
        $paid = $db->prepare("SELECT 1 FROM clinic_subscription WHERE partner_id=? AND kind='paid' LIMIT 1"); $paid->execute([$partner]);
        $seed = new self($db); $repo = new WorkspaceRepository($db);
        if ($action === 'add') {
            if ($paid->fetchColumn()) throw new \RuntimeException('Ücretli paketi olan bayiye örnek veri eklenmez.', 422);
            $ok = $seed->apply($repo, $partner, $now, true);
            return ['ok' => true, 'message' => $ok ? 'Örnek klinik verisi eklendi. Bayi sayfayı yenileyince görür.' : 'Bu bayide örnek veri zaten var.'];
        }
        if ($action === 'remove') { $n = $seed->clear($repo, $partner); return ['ok' => true, 'message' => $n > 0 ? $n.' örnek kayıt kaldırıldı.' : 'Kaldırılacak örnek veri yok.']; }
        throw new \RuntimeException('İşlem geçersiz.', 422);
    }

    /** Bugün etkin bir deneme dönemi olan ve ücretli/atanmış dönemi bulunmayan bayilere örnek veriyi ekler (bir kez). */
    public static function backfill(PDO $db, int $now, int $limit = 200): int
    {
        $today = self::today($now);
        $q = $db->prepare("SELECT DISTINCT s.partner_id FROM clinic_subscription s JOIN partner_account p ON p.id=s.partner_id AND p.active=1
            WHERE s.kind='trial' AND s.starts_on<=? AND s.ends_on>=?
              AND NOT EXISTS (SELECT 1 FROM clinic_subscription x WHERE x.partner_id=s.partner_id AND x.kind IN ('paid','assigned'))
            LIMIT ".(int)$limit);
        $q->execute([$today, $today]);
        $seed = new self($db); $repo = new WorkspaceRepository($db); $n = 0;
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $partner) if ($seed->apply($repo, (string)$partner, $now)) $n++;
        return $n;
    }

    private function sideTables(string $partner, object $state, int $now): void
    {
        $t = self::template();
        $days = (int)round(((new \DateTimeImmutable(self::today($now)))->getTimestamp() - (new \DateTimeImmutable($t['base']))->getTimestamp()) / 86400);
        $branch = 'merkez';
        foreach ($state->branches ?? [] as $b) if (($b->status ?? '') !== 'Pasif' && ($b->sharedWith ?? '') === '') { $branch = (string)$b->id; break; }
        try {
            if (!$this->db->inTransaction()) (new Pregnancy($this->db))->ensure(); // DDL dış işlemi örtük olarak bitirir
            $ins = $this->db->prepare('INSERT IGNORE INTO clinic_pregnancy(partner_id,patient_id,species,mating,source,author,updated_at,pet_name,expected,checks) VALUES (?,?,?,?,?,?,?,?,?,?)');
            foreach ($t['extra']['pregnancies'] as $p) {
                $checks = $p['checks'];
                foreach ($checks as &$c) $c['date'] = self::shift($c['date'], $days);
                unset($c);
                $ins->execute([$partner, $p['patient'], $p['species'], self::shift($p['mating'], $days), 'clinic', 'Örnek veri', $now, $p['petName'], $p['expected'], json_encode($checks, JSON_UNESCAPED_UNICODE)]);
            }
        } catch (\Throwable) { /* gebelik tablosu yoksa örnek atlanır */ }
        try {
            $ins = $this->db->prepare('INSERT IGNORE INTO clinic_consent(id,partner_id,branch_id,customer_id,patient_id,record_type,record_id,title,body,body_hash,status,created_by,created_at,decided_at,signer_name,signer_channel,note)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($t['extra']['consents'] as $i => $c) {
                $body = "Bu bir örnek onam formudur.\n\nHasta sahibi olarak, hayvanımın ".$c['title']." kapsamındaki işlemleri, olası riskleri ve tahmini ücreti hekimden öğrendiğimi; anestezi ve işlem sırasında beklenmedik durumlarda hekimin hayvanımın sağlığı için gerekli müdahaleyi yapmasına izin verdiğimi kabul ederim.";
                $at = $now + $c['day'] * 86400;
                $ins->execute([bin2hex(random_bytes(16)), $partner, $branch, $c['owner'], $c['patient'], $c['type'], $c['record'], $c['title'], $body, ClinicConsent::hash($c['title'], $body),
                    $c['status'], 'Örnek veri', $at - 3600, $c['status'] === 'signed' ? $at : null, $c['signer'], $c['channel'], 'Örnek kayıt']);
            }
        } catch (\Throwable) { /* onam tablosu yoksa örnek atlanır */ }
        // Demoda büyükbaş gösterilmez: önceki sürümden kalan örnek sürü varsa silinir.
        try { (new Livestock($this->db))->clearDemo($partner); } catch (\Throwable) { /* büyükbaş tablosu yoksa atlanır */ }
    }
}
