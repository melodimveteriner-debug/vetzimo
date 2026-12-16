<?php
declare(strict_types=1);

namespace VetNet\Cpanel;
require_once __DIR__ . '/ClinicChanges.php';

use PDO;

final class ClinicRecords
{
    public const COLLECTIONS = [
        'clients','patients','appointments','exams','followups','weights','vaccineCatalog','labs',
        'treatments','prescriptions','stays','surgeries','clinicNotes','products','suppliers','sales','purchases',
        'collections','payments','expenses','stockLots','stockMoves','templates','messages','users',
        'dealers','activity','visitors','documents','support','services','tasks',
    ];

    public function __construct(private readonly PDO $db) {}

    public static function encode(mixed $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function load(string $workspace, ?string $branch = null, ?array $actor = null): array
    {
        $params = [$workspace, $workspace];
        $scope = '';
        if ($branch !== null && $actor !== null) {
            $collections = array_values(array_filter(self::COLLECTIONS, static fn($name) => ClinicAccess::allowed($actor, $name)));
            $scope = ' AND 1=0';
            if ($collections) {
                $scope = ' AND r.branch_id=? AND r.collection IN ('.implode(',',array_fill(0,count($collections),'?')).')';
                array_push($params,$branch,...$collections);
            }
        }
        // The metadata and ordered records must come from one database snapshot.
        $query = $this->db->prepare(
            "SELECT 0 AS row_type, '' AS collection, 0 AS seq, w.revision AS revision, w.payload AS document
             FROM clinic_workspace w WHERE w.user_id=?
             UNION ALL
             SELECT 1, r.collection, r.ordinal, 0, r.record_data
             FROM clinic_record_set s JOIN clinic_record r ON r.set_id=s.id WHERE s.workspace_id=?$scope
             ORDER BY row_type, collection, seq"
        );
        $query->execute($params);
        $first = $query->fetch();
        if (!$first) return ['revision'=>0,'state'=>null];
        $state = json_decode($first['document'], false, 512, JSON_THROW_ON_ERROR);
        while ($row = $query->fetch()) {
            $state->{$row['collection']}[] = json_decode($row['document'], false, 512, JSON_THROW_ON_ERROR);
        }
        return ['revision'=>(int)$first['revision'], 'state'=>$state];
    }

    /**
     * Üst veri (şubeler, ayarlar) ve yalnız istenen kimliklerdeki satırlar. Tüm kliniği yüklemeden
     * hasta sahibi ve evden takip gibi tek kayda bakan işlemler için. Eski biçimdeki alanda null döner.
     * @param array<string,list<string>> $wanted koleksiyon => kimlikler
     */
    /** Yalnız istenen koleksiyonların tüm satırları (ör. ekip ekranı için müşteri/hasta/muayene/lab); diğerleri boş gelir. */
    public function collections(string $workspace, array $names): ?object
    {
        $head = $this->db->prepare('SELECT w.payload, s.id FROM clinic_workspace w JOIN clinic_record_set s ON s.workspace_id=w.user_id WHERE w.user_id=?');
        $head->execute([$workspace]);
        $row = $head->fetch(PDO::FETCH_NUM);
        if (!$row) return null;
        $state = json_decode($row[0], false, 512, JSON_THROW_ON_ERROR);
        if (!$state instanceof \stdClass) return null;
        foreach (self::COLLECTIONS as $collection) $state->$collection = [];
        $query = $this->db->prepare('SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? ORDER BY ordinal');
        foreach (array_intersect($names, self::COLLECTIONS) as $collection) {
            $query->execute([$row[1], $collection]);
            while (($json = $query->fetchColumn()) !== false) $state->$collection[] = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        }
        return $state;
    }

    /**
     * Otomatik hatırlatma taraması için hafif durum. Büyük klinikte (on binlerce aşı, randevu, hasta) tüm kayıtları belleğe
     * almak sunucunun bellek sınırını aşıp taramayı sessizce durduruyordu; burada kayıtlar parça parça okunur ve yalnız
     * gerekenler tutulur:
     *   · randevu ve aşı/takip: tarihi bugün ile 8 gün sonrası arasında olanlar,
     *   · hasta ve müşteri: bu kayıtlara bağlı olanlar, gebelik takibindeki hastalar ve (açıksa) bugün doğum günü olanlar,
     *   · mesaj şablonları: tümü (küçüktür).
     * Üst veri (şubeler, ayarlar) her zamanki gibi gelir. Eski (tek belge) biçimde null döner.
     * @param list<string> $extraPatients ayrıca yüklenecek hasta kimlikleri (gebelik takibi)
     */
    public function reminderState(string $workspace, int $now, array $extraPatients = []): ?object
    {
        $head = $this->db->prepare('SELECT w.payload, s.id FROM clinic_workspace w JOIN clinic_record_set s ON s.workspace_id=w.user_id WHERE w.user_id=?');
        $head->execute([$workspace]);
        $row = $head->fetch(PDO::FETCH_NUM);
        if (!$row) return null;
        $state = json_decode($row[0], false, 512, JSON_THROW_ON_ERROR);
        if (!$state instanceof \stdClass) return null;
        $set = (int)$row[1];
        foreach (self::COLLECTIONS as $collection) $state->$collection = [];
        $zone = new \DateTimeZone('Europe/Istanbul');
        $today = (new \DateTimeImmutable('@'.$now))->setTimezone($zone);
        $from = $today->format('Y-m-d'); $to = $today->modify('+8 days')->format('Y-m-d'); $monthDay = $today->format('m-d');
        $page = $this->db->prepare('SELECT ordinal, record_data FROM clinic_record WHERE set_id=? AND collection=? AND ordinal>? ORDER BY ordinal LIMIT 2000');
        // Parça parça okuma: aynı anda en çok 2000 ham satır bellekte durur; $keep yalnız gereken satırları döndürür.
        $stream = function (string $collection, callable $keep) use ($page, $set, $state): void {
            $last = PHP_INT_MIN;
            do {
                $page->execute([$set, $collection, $last]);
                $rows = $page->fetchAll(PDO::FETCH_NUM);
                $page->closeCursor();
                foreach ($rows as [$ordinal, $json]) {
                    $last = (int)$ordinal;
                    if (!$keep((string)$json)) continue;
                    $record = json_decode((string)$json, false, 512, JSON_THROW_ON_ERROR);
                    if (is_object($record)) $state->{$collection}[] = $record;
                }
            } while (count($rows) === 2000);
        };
        $dated = static function (string $json) use ($from, $to): bool {
            // Ön süzgeç geniş tutulur (iç içe bir "date" alanı da sayılır); kesin karar hatırlatma kurallarındadır.
            if (!preg_match_all('/"date"\s*:\s*"(\d{4}-\d{2}-\d{2})/', $json, $m)) return false;
            foreach ($m[1] as $d) if ($d >= $from && $d <= $to) return true;
            return false;
        };
        $stream('appointments', $dated);
        $stream('followups', $dated);
        $prefs = $state->preferences ?? (object)[];
        $born = static fn(string $json): bool => (bool)preg_match('/"birth"\s*:\s*"\d{4}-'.preg_quote($monthDay, '/').'/', $json);
        if (($prefs->customerReminder_patientBirthday_mode ?? '') === 'auto') $stream('patients', $born);
        if (($prefs->customerReminder_customerBirthday_mode ?? '') === 'auto') $stream('clients', $born);
        $stream('templates', static fn(): bool => true);
        $byId = function (string $collection, array $ids) use ($set, $state): void {
            $have = [];
            foreach ($state->$collection as $r) $have[(string)($r->id ?? '')] = true;
            $ids = array_values(array_filter(array_unique(array_map('strval', $ids)), static fn($id) => $id !== '' && strlen($id) <= 80 && !isset($have[$id])));
            foreach (array_chunk($ids, 500) as $chunk) {
                $q = $this->db->prepare('SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? AND record_id IN ('.implode(',', array_fill(0, count($chunk), '?')).') ORDER BY ordinal');
                $q->execute([$set, $collection, ...$chunk]);
                while (($json = $q->fetchColumn()) !== false) {
                    $record = json_decode((string)$json, false, 512, JSON_THROW_ON_ERROR);
                    if (is_object($record)) $state->{$collection}[] = $record;
                }
            }
        };
        $patients = $extraPatients;
        foreach (['appointments', 'followups'] as $c) foreach ($state->$c as $r) if (is_string($r->patient ?? null)) $patients[] = $r->patient;
        $byId('patients', $patients);
        $clients = [];
        foreach (['appointments', 'followups'] as $c) foreach ($state->$c as $r) if (is_string($r->client ?? null)) $clients[] = $r->client;
        foreach ($state->patients as $p) if (is_string($p->owner ?? null)) $clients[] = $p->owner;
        $byId('clients', $clients);
        return $state;
    }

    public function slice(string $workspace, array $wanted): ?object
    {
        $head = $this->db->prepare('SELECT w.payload, s.id FROM clinic_workspace w JOIN clinic_record_set s ON s.workspace_id=w.user_id WHERE w.user_id=?');
        $head->execute([$workspace]);
        $row = $head->fetch(PDO::FETCH_NUM);
        if (!$row) return null;
        $state = json_decode($row[0], false, 512, JSON_THROW_ON_ERROR);
        if (!$state instanceof \stdClass) return null;
        foreach (self::COLLECTIONS as $collection) $state->$collection = [];
        foreach ($wanted as $collection => $ids) {
            if (!in_array($collection, self::COLLECTIONS, true)) continue;
            $keys = array_values(array_unique(array_map(static fn($id) => '@'.$id, array_filter($ids, static fn($id) => self::key($id) !== null))));
            foreach (array_chunk($keys, 500) as $chunk) {
                $query = $this->db->prepare('SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? AND row_key IN ('.implode(',', array_fill(0, count($chunk), '?')).') ORDER BY ordinal');
                $query->execute([$row[1], $collection, ...$chunk]);
                while (($json = $query->fetchColumn()) !== false) $state->$collection[] = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            }
        }
        return $state;
    }

    /**
     * Çıktı şablonları için: açılan kayıt, hastası, sahibi, sahibin diğer hayvanları ve bu hayvanlara bağlı
     * muayene, aşı, yatış, ameliyat ve satış satırları; ürün ve tedarikçi listesi. Büyük klinikte tüm kliniği
     * belleğe almadan çalışır. Eski biçimde null döner.
     * @param array<string,string> $ref client, patient, vaccine, exam, stay, surgery, sale, purchase
     */
    public function printSlice(string $workspace, array $ref): ?object
    {
        $types = ['vaccine'=>'followups','exam'=>'exams','stay'=>'stays','surgery'=>'surgeries','sale'=>'sales','purchase'=>'purchases'];
        $wanted = [];
        foreach ($types as $key => $collection) if (isset($ref[$key])) $wanted[$collection][] = $ref[$key];
        if (isset($ref['patient'])) $wanted['patients'][] = $ref['patient'];
        if (isset($ref['client'])) $wanted['clients'][] = $ref['client'];
        $state = $this->slice($workspace, $wanted);
        if ($state === null) return null;
        $set = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $set->execute([$workspace]);
        $set = (int)$set->fetchColumn();
        $read = function (string $collection, string $column, array $values) use ($set, $state): void {
            $have = array_flip(array_map(static fn($row) => $row->id ?? '', $state->$collection));
            $values = array_values(array_unique(array_filter($values, static fn($value) => is_string($value) && self::key($value) !== null)));
            foreach (array_chunk($values, 500) as $chunk) {
                $query = $this->db->prepare("SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? AND $column IN (".implode(',', array_fill(0, count($chunk), '?')).') ORDER BY ordinal');
                $query->execute([$set, $collection, ...($column === 'row_key' ? array_map(static fn($id) => '@'.$id, $chunk) : $chunk)]);
                while (($json = $query->fetchColumn()) !== false) {
                    $row = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
                    if (isset($have[$row->id ?? ''])) continue;
                    $have[$row->id ?? ''] = true;
                    $state->$collection[] = $row;
                }
            }
        };
        $records = [];
        foreach ($types as $collection) foreach ($state->$collection as $row) $records[] = $row;
        $read('patients', 'row_key', array_map(static fn($row) => $row->patient ?? '', $records));
        $clients = array_merge(array_column($state->clients, 'id'), array_map(static fn($row) => $row->owner ?? '', $state->patients),
            array_map(static fn($row) => $row->client ?? '', $records));
        $read('clients', 'row_key', $clients);
        $read('patients', 'owner_id', array_column($state->clients, 'id'));
        $pets = array_column($state->patients, 'id');
        foreach (['exams', 'followups', 'stays', 'surgeries'] as $collection) $read($collection, 'patient_key', $pets);
        $read('sales', 'client_key', array_column($state->clients, 'id'));
        foreach (['products', 'suppliers'] as $collection) {
            $query = $this->db->prepare('SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? ORDER BY ordinal LIMIT 5000');
            $query->execute([$set, $collection]);
            $state->$collection = [];
            while (($json = $query->fetchColumn()) !== false) $state->$collection[] = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        }
        $query = $this->db->prepare("SELECT record_data FROM clinic_record WHERE set_id=? AND collection='purchases' ORDER BY ordinal DESC LIMIT 200");
        $query->execute([$set]);
        $have = array_flip(array_column($state->purchases, 'id'));
        while (($json = $query->fetchColumn()) !== false) {
            $row = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            if (!isset($have[$row->id ?? ''])) $state->purchases[] = $row;
        }
        return $state;
    }

    /**
     * Hasta sahibi portalı için: üst veri, sahibin kendi müşteri kaydı, hayvanları ve hayvanlarına/kendisine
     * bağlı aşı, randevu, muayene, tetkik, satış ve tahsilat satırları. Süzgeçleri çağıran kod aynen uygular;
     * bu yöntem yalnız tüm kliniği belleğe almadan gereken üst kümeyi okur. Eski biçimde null döner.
     */
    public function ownerSlice(string $workspace, string $customer, array $extraPatients = []): ?object
    {
        if (self::key($customer) === null) return null;
        $state = $this->slice($workspace, ['clients' => [$customer]]);
        if ($state === null) return null;
        $set = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $set->execute([$workspace]);
        $set = (int)$set->fetchColumn();
        $branches = array_values(array_filter(array_map(static fn($row) => is_object($row) ? self::key($row->id ?? null) : null, $state->branches ?? [])));
        $read = function (string $collection, string $column, array $values) use ($set, $state): void {
            $values = array_values(array_unique(array_filter($values, static fn($value) => is_string($value) && $value !== '')));
            foreach (array_chunk($values, 500) as $chunk) {
                $query = $this->db->prepare("SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? AND $column IN (".implode(',', array_fill(0, count($chunk), '?')).') ORDER BY ordinal');
                $query->execute([$set, $collection, ...$chunk]);
                while (($json = $query->fetchColumn()) !== false) $state->$collection[] = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            }
        };
        if ($branches) {
            $query = $this->db->prepare('SELECT record_data FROM clinic_record WHERE set_id=? AND collection=\'patients\' AND branch_id IN ('.implode(',', array_fill(0, count($branches), '?')).') AND owner_id=? ORDER BY ordinal');
            $query->execute([$set, ...$branches, $customer]);
            while (($json = $query->fetchColumn()) !== false) $state->patients[] = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        }
        $extraPatients = array_values(array_filter($extraPatients, static fn($id) => is_string($id) && self::key($id) !== null));
        if ($extraPatients && $branches) $read('patients', 'record_id', $extraPatients);
        $pets = array_values(array_unique(array_column($state->patients, 'id')));
        foreach (['followups', 'appointments', 'exams', 'labs'] as $collection) $read($collection, 'patient_key', $pets);
        $read('sales', 'client_key', [$customer]);
        $read('collections', 'link_key', array_column($state->sales, 'id'));
        return $state;
    }

    public static function metadata(object $state): object
    {
        $metadata = clone $state;
        foreach (self::COLLECTIONS as $collection) {
            if (isset($state->$collection) && is_array($state->$collection) && array_is_list($state->$collection)) {
                $metadata->$collection = [];
            }
        }
        return $metadata;
    }

    /** The caller holds the workspace row lock until the transaction commits. */
    public function store(string $workspace, object $state, ?object $original=null): void
    {
        $collections = self::COLLECTIONS;
        // A legacy workspace needs its complete first insert. Protocol fields may
        // have been synthesized on read, so always compare those two lists to SQL.
        if ($original !== null && $this->migrated($workspace)) {
            $collections = array_values(array_filter($collections, static function ($name) use ($original, $state) {
                if (in_array($name, ClinicProtocol::COLLECTIONS, true)) return true;
                $old = $original->$name ?? null;
                $new = $state->$name ?? null;
                if (!is_array($old) || !is_array($new) || !array_is_list($old) || !array_is_list($new)) return true;
                if (count($old) !== count($new)) return true;
                foreach ($old as $index => $row) {
                    if ($row !== $new[$index] && self::encode($row) !== self::encode($new[$index])) return true;
                }
                return false;
            }));
        }
        $set = $this->db->prepare(
            'INSERT INTO clinic_record_set(workspace_id,client_count,patient_count) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id),client_count=VALUES(client_count),patient_count=VALUES(patient_count)'
        );
        $set->execute([$workspace, self::count($state->clients ?? []), self::count($state->patients ?? [])]);
        $id = $this->db->lastInsertId();

        $slots = implode(',', array_fill(0,count($collections),'?'));
        $read = $this->db->prepare("SELECT collection,row_key,ordinal,content_hash FROM clinic_record WHERE set_id=? AND collection IN ($slots) ORDER BY collection,ordinal");
        $read->execute([$id,...$collections]);
        $previous = [];
        while ($row = $read->fetch()) {
            $previous[$row['collection']][$row['row_key']] = [$row['ordinal'], $row['content_hash']];
        }
        $upsert = $this->db->prepare(
            'INSERT INTO clinic_record(set_id,collection,row_key,ordinal,record_id,branch_id,owner_id,record_data,content_hash)
             VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE ordinal=VALUES(ordinal), record_id=VALUES(record_id),
             branch_id=VALUES(branch_id), owner_id=VALUES(owner_id), record_data=VALUES(record_data), content_hash=VALUES(content_hash)'
        );
        foreach ($collections as $collection) {
            $rows = $state->$collection ?? null;
            if (!is_array($rows) || !array_is_list($rows)) continue;
            $keys = self::recordKeys($rows);
            $offset = self::firstOrdinal($keys, $previous[$collection] ?? []);
            foreach ($rows as $index => $row) {
                $key = $keys[$index];
                $ordinal = $offset + $index;
                $recordId = self::key($row->id ?? null);
                $json = self::encode($row);
                $hash = hash('sha256', $json, true);
                $old = $previous[$collection][$key] ?? null;
                unset($previous[$collection][$key]);
                if ($old && (int)$old[0] === $ordinal && hash_equals($old[1], $hash)) continue;
                if (!$old || !hash_equals($old[1], $hash)) ClinicChanges::row($collection, $key);
                $upsert->execute([
                    $id, $collection, $key, $ordinal, $recordId, self::key($row->branch ?? null),
                    $collection === 'patients' ? self::key($row->owner ?? null) : null,
                    $json, $hash,
                ]);
            }
        }
        $delete = $this->db->prepare('DELETE FROM clinic_record WHERE set_id=? AND collection=? AND row_key=?');
        foreach ($previous as $collection => $rows) {
            foreach (array_keys($rows) as $key) { $delete->execute([$id, $collection, $key]); ClinicChanges::row($collection, $key); }
        }
    }

    public static function recordKeys(array $rows): array
    {
        $keys = $seen = [];
        foreach ($rows as $index => $row) {
            $id = self::key($row->id ?? null);
            $keys[] = $id === null || isset($seen[$id]) ? '#'.$index : '@'.$id;
            if ($id !== null) $seen[$id] = true;
        }
        return $keys;
    }

    public static function firstOrdinal(array $keys, array $previous): int
    {
        if (!$previous) return 0;
        $first = array_key_first($previous);
        $start = array_search($first, $keys, true);
        if ($start === false) return 0;
        $ordinal = (int)$previous[$first][0];
        $index = $start;
        foreach ($previous as $key => $row) {
            if (($keys[$index] ?? null) !== $key || (int)$row[0] !== $ordinal + $index - $start) return 0;
            $index++;
        }
        // Preserve every existing rank for common prepend and append saves.
        return $ordinal - $start;
    }

    public function bookingState(string $workspace, string $owner): ?object
    {
        // Join the record id's first occurrence, as the legacy membership check expects unique ids.
        // Filter by the owner's data branch before reading patient bodies.
        $query = $this->db->prepare(
            "SELECT w.request_branches AS branches, c.record_data AS client, p.record_data AS patient
             FROM clinic_record_set s JOIN clinic_workspace w ON w.user_id=s.workspace_id
             LEFT JOIN clinic_record c ON c.set_id=s.id AND c.collection='clients' AND c.row_key=?
             LEFT JOIN clinic_record p ON p.set_id=s.id AND p.collection='patients'
               AND p.branch_id=c.branch_id AND p.owner_id=c.record_id
             WHERE s.workspace_id=? ORDER BY p.ordinal"
        );
        $query->execute(['@'.$owner, $workspace]);
        $first = $query->fetch();
        if (!$first) return null;
        $decode = static fn(?string $value) => $value === null ? [] : json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        $state = (object)[
            'branches' => $decode($first['branches']),
            'clients' => $first['client'] === null ? [] : [$decode($first['client'])],
            'patients' => [],
        ];
        for ($row = $first; $row; $row = $query->fetch()) {
            if ($row['patient'] !== null) $state->patients[] = $decode($row['patient']);
        }
        return $state;
    }

    /**
     * Tek bir satırı listenin sonuna ekler (yalnız yeni kimlik; var olanı güncellemez). Çağıran, çalışma alanı satırını
     * kilitleyip revizyonu artırmış olmalıdır. Eski biçimde (kayıt kümesi yok) false döner.
     */
    public function append(string $workspace, string $collection, object $row): bool
    {
        if (!in_array($collection, self::COLLECTIONS, true) || in_array($collection, ClinicProtocol::COLLECTIONS, true)) return false;
        $id = self::key($row->id ?? null);
        if ($id === null) return false;
        $set = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $set->execute([$workspace]);
        $setId = $set->fetchColumn();
        if ($setId === false) return false;
        $next = $this->db->prepare('SELECT COALESCE(MAX(ordinal),-1)+1 FROM clinic_record WHERE set_id=? AND collection=?');
        $next->execute([$setId, $collection]);
        $json = self::encode($row);
        ClinicChanges::row($collection, '@'.$id);
        $this->db->prepare('INSERT INTO clinic_record(set_id,collection,row_key,ordinal,record_id,branch_id,owner_id,record_data,content_hash) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$setId, $collection, '@'.$id, (int)$next->fetchColumn(), $id, self::key($row->branch ?? null), null, $json, hash('sha256', $json, true)]);
        return true;
    }

    public function migrated(string $workspace): bool
    {
        $query = $this->db->prepare('SELECT 1 FROM clinic_record_set WHERE workspace_id=?');
        $query->execute([$workspace]);
        return (bool)$query->fetchColumn();
    }

    private static function count(mixed $rows): int
    {
        return is_array($rows) ? count($rows) : 0;
    }

    private static function key(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/D', $value) === 1 ? $value : null;
    }
}
