<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Hasta kimliği bütünlüğü:
 * - Mikroçip ve pasaport numarası (hasta), telefon ve T.C. kimlik numarası (hasta sahibi) bayi içinde (tüm şubelerde)
 *   tekildir; sunucu, tarayıcıda yüklü olmayan kayıtları da denetler.
 *   Başka bir bayide aynı çip bulunabilir (hasta başka kliniği tercih etmiş olabilir); bu bayiye engel değildir.
 * - Mükerrer hasta birleştirme: kaldırılan kaydın tüm klinik kayıtları (muayene, aşı, tetkik, satış, randevu, onam…)
 *   korunan hastaya taşınır; kaldırılan hasta silinmez, "birleştirildi" olarak pasife alınır. Her birleştirme günlüğe
 *   yazılır ve geri alınabilir (sonradan değişmiş alanların üzerine yazılmaz).
 * - Vefat: hasta pasif olur, hasta sahibi portalında görünmez, otomatik bildirimler durur; klinik tüm bilgileri görür.
 */
final class PatientIdentity
{
    /** Birleştirmede korunan hastanın boş alanlarına kaldırılan hastadan kopyalanan alanlar. */
    private const FILL = ['breed','birth','birthAccuracy','color','weight','neutered','chip','chipDate','passport','chipSite','temperament','blood','food','marking','registry','sex'];
    /** Birleştirmede iki kaydın metinlerinin birleştirildiği alanlar. */
    private const JOIN = ['allergies','chronic','warning','notes'];
    private static bool $ready = false;

    public function __construct(private readonly PDO $db) {}

    public static function chip(mixed $value): string
    {
        return is_string($value) ? strtoupper(preg_replace('/[\s.-]+/', '', $value) ?? '') : '';
    }

    /** Vefat etmiş, pasif ya da birleştirilmiş hasta: otomatik bildirim gönderilmez, sahibi portalda görmez (pasif hariç). */
    public static function inactive(?object $patient): bool
    {
        return $patient !== null && (($patient->status ?? '') === 'Pasif' || ($patient->deceased ?? '') === 'Evet' || !empty($patient->mergedInto));
    }

    public static function hiddenFromOwner(?object $patient): bool
    {
        return $patient !== null && (($patient->deceased ?? '') === 'Evet' || !empty($patient->mergedInto));
    }

    /** Kayıt sırasında: vefat → pasif; birleştirilmiş kayıt elle değiştirilemez. */
    public static function normalize(object $row, ?object $prior): void
    {
        if (($row->deceased ?? '') === 'Evet') {
            $row->status = 'Pasif';
            if (empty($row->deathDate)) $row->deathDate = gmdate('Y-m-d');
        } elseif ($prior && ($prior->deceased ?? '') === 'Evet' && ($row->deceased ?? '') !== 'Evet') {
            unset($row->deathDate, $row->deathCause);
        }
        if ($prior && !empty($prior->mergedInto)) {
            throw new RuntimeException('Birleştirilmiş hasta kaydı değiştirilemez; önce birleştirmeyi geri alın.', 409);
        }
        if (!$prior && !empty($row->mergedInto)) throw new RuntimeException('Hasta kaydı geçersiz.', 422);
    }

    /** Telefon: yalnız rakamlar, son 10 hane (0555…, +90 555…, 555… aynı numaradır). */
    public static function phoneKey(mixed $value): string
    {
        $digits = is_string($value) || is_int($value) ? (preg_replace('/\D+/', '', (string)$value) ?? '') : '';
        return strlen($digits) >= 7 ? substr($digits, -10) : '';
    }

    /** T.C. kimlik numarası: 11 hane. */
    public static function nationalKey(mixed $value): string
    {
        $digits = is_string($value) || is_int($value) ? (preg_replace('/\D+/', '', (string)$value) ?? '') : '';
        return strlen($digits) === 11 ? $digits : '';
    }

    /** Mükerrer denetiminde karşılaştırılan alanlar: koleksiyon → alan → [anahtar işlevi, mesaj]. */
    public const UNIQUE = [
        'clients' => [
            'phone' => ['phoneKey', 'Hasta sahibi önceden kayıtlı: bu telefon numarası {0} adına kayıtlı.'],
            'nationalId' => ['nationalKey', 'Hasta sahibi önceden kayıtlı: bu T.C. kimlik numarası {0} adına kayıtlı.'],
        ],
        'patients' => [
            'chip' => ['chip', 'Hasta önceden kayıtlı: bu mikroçip numarası {0} adlı hastada kayıtlı. Aynı hayvansa kayıtları birleştirin.'],
            'passport' => ['chip', 'Hasta önceden kayıtlı: bu pasaport numarası {0} adlı hastada kayıtlı. Aynı hayvansa kayıtları birleştirin.'],
        ],
    ];

    public static function key(string $collection, string $field, mixed $value): string
    {
        $fn = self::UNIQUE[$collection][$field][0] ?? null;
        return $fn === null ? '' : self::$fn($value);
    }

    public static function message(string $collection, string $field, object $other): string
    {
        $who = trim((string)($other->name ?? '')) ?: 'başka bir kayıt';
        $protocol = trim((string)($other->protocol ?? ''));
        // Kısa protokol numarası gösterilir; aktarımdan kalan uzun kimlik (HS-<uuid>) kullanıcıya anlamsızdır.
        if ($protocol !== '' && mb_strlen($protocol) <= 20) $who .= ' (' . $protocol . ')';
        return str_replace('{0}', $who, self::UNIQUE[$collection][$field][1]);
    }

    /**
     * Bayi içi (tüm şubeler) tekillik: telefon / T.C. (hasta sahibi), mikroçip / pasaport (hasta).
     * Yalnız yeni ya da değeri değişen alan denetlenir; eski verideki mükerrerler düzenlemeyi engellemez.
     * $known: bayinin tüm kayıtları (sunucudaki + bu istekte gönderilen), id → kayıt.
     */
    public static function duplicate(string $collection, object $row, ?object $prior, array $known): ?string
    {
        foreach (self::UNIQUE[$collection] ?? [] as $field => $_) {
            $value = self::key($collection, $field, $row->$field ?? '');
            if ($value === '' || ($prior && $value === self::key($collection, $field, $prior->$field ?? ''))) continue;
            foreach ($known as $other) {
                if (!is_object($other) || ($other->id ?? null) === ($row->id ?? null) || !empty($other->mergedInto)) continue;
                if (self::key($collection, $field, $other->$field ?? '') === $value) return self::message($collection, $field, $other);
            }
        }
        return null;
    }

    /**
     * Formda yazarken denetim: bayinin tüm şubelerinde (tarayıcıda yüklü olmayanlar dahil) aynı değer var mı?
     * Sonuç yalnız çakışan kaydın adını ve protokolünü verir.
     */
    public function lookup(string $partner, string $collection, string $field, string $value, string $exceptId, array $skip = []): ?array
    {
        if (!isset(self::UNIQUE[$collection][$field])) throw new RuntimeException('Alan geçersiz.', 422);
        $key = self::key($collection, $field, $value);
        if ($key === '') return null;
        $column = ['phone' => 'phone_key', 'nationalId' => 'nid_key', 'chip' => 'chip_key', 'passport' => 'passport_key'][$field];
        $params = ['partner:' . $partner, $collection, $key, $field === 'chip' ? trim($value) : $key];
        try {
            $q = $this->db->prepare("SELECT r.record_data FROM clinic_record_set s JOIN clinic_record r ON r.set_id=s.id
                WHERE s.workspace_id=? AND r.collection=? AND r.$column IN (?,?) LIMIT 50");
            $q->execute($params);
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['42S22', '42000'], true)) throw $e;
            // Dizin henüz kurulmadıysa (veritabanı güncellemesi bekliyor): yalnız bu bayinin kayıtlarında tarama.
            $q = $this->db->prepare("SELECT r.record_data FROM clinic_record_set s JOIN clinic_record r ON r.set_id=s.id
                WHERE s.workspace_id=? AND r.collection=? AND JSON_UNQUOTE(JSON_EXTRACT(r.record_data, ?)) IS NOT NULL
                AND JSON_UNQUOTE(JSON_EXTRACT(r.record_data, ?)) <> ''");
            $q->execute(['partner:' . $partner, $collection, '$.' . $field, '$.' . $field]);
        }
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $data = json_decode((string)$json);
            if (!is_object($data) || ($data->id ?? '') === $exceptId || isset($skip[$data->id ?? '']) || !empty($data->mergedInto)) continue;
            if (self::key($collection, $field, $data->$field ?? '') !== $key) continue;
            return ['id' => (string)($data->id ?? ''), 'name' => (string)($data->name ?? ''), 'protocol' => (string)($data->protocol ?? ''),
                'branch' => (string)($data->branch ?? ''), 'message' => self::message($collection, $field, $data)];
        }
        return null;
    }

    // ───────────────────────────── birleştirme ─────────────────────────────

    private function ensure(): void
    {
        if (self::$ready) return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_patient_merge (
            id char(32) CHARACTER SET ascii NOT NULL,
            partner_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            keep_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            remove_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            keep_name varchar(160) NOT NULL DEFAULT '',
            remove_name varchar(160) NOT NULL DEFAULT '',
            moved mediumtext NOT NULL,
            created_by varchar(120) NOT NULL DEFAULT '',
            created_at int unsigned NOT NULL,
            undone_by varchar(120) NOT NULL DEFAULT '',
            undone_at int unsigned DEFAULT NULL,
            PRIMARY KEY (id),
            KEY clinic_patient_merge_keep (partner_id, keep_id),
            KEY clinic_patient_merge_remove (partner_id, remove_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    /** patient_id ve partner_id sütunu olan yardımcı tablolar (onam, gebelik, evden takip, dosyalar…). */
    private function sideTables(): array
    {
        $q = $this->db->query("SELECT c.TABLE_NAME FROM information_schema.COLUMNS c
            JOIN information_schema.COLUMNS p ON p.TABLE_SCHEMA=c.TABLE_SCHEMA AND p.TABLE_NAME=c.TABLE_NAME AND p.COLUMN_NAME='partner_id'
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.COLUMN_NAME='patient_id'");
        $tables = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (!preg_match('/\A[a-z0-9_]{1,64}\z/', (string)$table)) continue;
            $keys = $this->db->query("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . $table . "' AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
            if ($keys) $tables[$table] = array_values(array_filter($keys, static fn($k) => preg_match('/\A[a-z0-9_]{1,64}\z/', (string)$k)));
        }
        return $tables;
    }

    private static function allowed(array $actor, object $state, object $patient): void
    {
        if (!ClinicAccess::allowed($actor, 'patients', true) || !ClinicAccess::deleteAllowed($actor, 'patients')) {
            throw new RuntimeException('Hasta birleştirmek için hasta yazma ve silme yetkisi gerekir.', 403);
        }
        if ($actor['role'] !== 'dealer') {
            $branch = ClinicAccess::branch($state, $actor['branch_id']);
            if (!$branch || $patient->branch !== (($branch->sharedWith ?? '') ?: $branch->id)) throw new RuntimeException('Hasta bulunamadı.', 404);
        }
    }

    /** Çalışma alanını kilitleyip tam durumu yükler; $fn durumu değiştirir; kaydeder ve denetim kaydı yazar. */
    private function locked(DealerWorkspace $workspaces, WorkspaceRepository $repository, array $actor, string $scope, callable $fn, string $audit): array
    {
        if (!hash_equals($actor['membership_id'], $scope)) throw new RuntimeException('Çalışma alanı oturumu değişti.', 409);
        $this->ensure();
        $this->db->beginTransaction();
        try {
            $workspace = 'partner:' . $actor['partner_id'];
            $lock = $this->db->prepare('SELECT revision FROM clinic_workspace WHERE user_id=? FOR UPDATE');
            $lock->execute([$workspace]);
            $head = (int)$lock->fetchColumn();
            $current = $repository->load($workspace);
            if ($head < 1 || $current['revision'] !== $head) throw new RuntimeException('Kayıtlar güncellendi. Sayfayı yenileyip tekrar deneyin.', 409);
            $result = $fn($current['state']);
            $saved = $repository->save($workspace, $head, $current['state']);
            if ($saved === null) throw new RuntimeException('Kayıtlar güncellendi. Sayfayı yenileyip tekrar deneyin.', 409);
            $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action,revision) VALUES (?,?,?,?)')
                ->execute([$actor['partner_id'], $actor['account_id'] ?? '', $audit, $saved]);
            $this->db->commit();
            return $result + ['revision' => $saved, 'since' => $head];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private static function find(object $state, string $id): ?object
    {
        foreach ($state->patients ?? [] as $p) if (($p->id ?? '') === $id) return $p;
        return null;
    }

    public function merge(DealerWorkspace $workspaces, WorkspaceRepository $repository, array $actor, string $scope, object $input, int $now): array
    {
        $keepId = $input->keep ?? null;
        $removeId = $input->remove ?? null;
        foreach ([$keepId, $removeId] as $id) if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $id)) throw new RuntimeException('Hastaları seçin.', 422);
        if ($keepId === $removeId) throw new RuntimeException('Aynı hasta kendisiyle birleştirilemez.', 422);
        if (($input->confirm ?? null) !== true) throw new RuntimeException('Birleştirmeyi onaylayın.', 422);
        $tables = $this->sideTables();
        $logId = bin2hex(random_bytes(16));
        return $this->locked($workspaces, $repository, $actor, $scope, function (object $state) use ($actor, $keepId, $removeId, $tables, $logId, $now) {
            $keep = self::find($state, $keepId);
            $remove = self::find($state, $removeId);
            if (!$keep || !$remove) throw new RuntimeException('Hasta bulunamadı.', 404);
            self::allowed($actor, $state, $keep);
            self::allowed($actor, $state, $remove);
            if (!empty($keep->mergedInto) || !empty($remove->mergedInto)) throw new RuntimeException('Birleştirilmiş bir kayıt yeniden birleştirilemez.', 409);
            if ($keep->branch !== $remove->branch) throw new RuntimeException('Yalnız aynı şubedeki hastalar birleştirilebilir.', 422);
            if (($keep->owner ?? '') !== ($remove->owner ?? '')) throw new RuntimeException('İki hastanın sahibi farklı. Önce kaldırılacak hastanın sahibini korunacak hastanınkiyle aynı yapın.', 422);
            if (($keep->species ?? '') !== '' && ($remove->species ?? '') !== '' && $keep->species !== $remove->species) {
                throw new RuntimeException('İki hastanın türü farklı (' . $keep->species . ' / ' . $remove->species . '); aynı hayvan olduğundan emin olun ve türü düzeltin.', 422);
            }
            $log = ['records' => [], 'keepBefore' => [], 'keepAfter' => [], 'removeBefore' => [], 'side' => []];
            foreach (get_object_vars($state) as $collection => $rows) {
                if ($collection === 'patients' || !is_array($rows)) continue;
                foreach ($rows as $row) {
                    if (is_object($row) && ($row->patient ?? null) === $removeId) {
                        $row->patient = $keepId;
                        $log['records'][] = [$collection, (string)($row->id ?? '')];
                    }
                }
            }
            // Korunan hastanın boş alanları doldurulur; metin alanları birleştirilir.
            foreach (self::FILL as $f) {
                $from = trim((string)($remove->$f ?? ''));
                if ($from === '' || trim((string)($keep->$f ?? '')) !== '' || ($f === 'sex' && ($keep->sex ?? '') !== 'Bilinmiyor' && ($keep->sex ?? '') !== '')) continue;
                if ($f === 'sex' && $from === 'Bilinmiyor') continue;
                $log['keepBefore'][$f] = $keep->$f ?? null;
                $keep->$f = $remove->$f;
                $log['keepAfter'][$f] = $keep->$f;
            }
            foreach (self::JOIN as $f) {
                $from = trim((string)($remove->$f ?? ''));
                if ($from === '' || str_contains((string)($keep->$f ?? ''), $from)) continue;
                $log['keepBefore'][$f] = $keep->$f ?? null;
                $keep->$f = trim((string)($keep->$f ?? '')) === '' ? $from : trim((string)$keep->$f) . "\n" . $from;
                $log['keepAfter'][$f] = $keep->$f;
            }
            foreach (['chip', 'passport', 'status', 'mergedInto', 'mergedAt', 'mergedBy'] as $f) $log['removeBefore'][$f] = $remove->$f ?? null;
            // Kaldırılan hasta silinmez: pasif ve birleştirilmiş olarak saklanır (çip/pasaport korunan hastaya geçer).
            $remove->chip = '';
            $remove->passport = '';
            $remove->status = 'Pasif';
            $remove->mergedInto = $keepId;
            $remove->mergedAt = gmdate('c', $now);
            $remove->mergedBy = mb_substr((string)($actor['name'] ?? ''), 0, 120);
            foreach ($tables as $table => $keys) {
                $sel = $this->db->prepare('SELECT ' . implode(',', array_map(static fn($k) => '`' . $k . '`', $keys)) . ' FROM `' . $table . '` WHERE partner_id=? AND patient_id=?');
                $sel->execute([$actor['partner_id'], $removeId]);
                $pks = $sel->fetchAll(PDO::FETCH_ASSOC);
                if (!$pks) continue;
                $this->db->prepare('UPDATE `' . $table . '` SET patient_id=? WHERE partner_id=? AND patient_id=?')->execute([$keepId, $actor['partner_id'], $removeId]);
                $log['side'][$table] = $pks;
            }
            $this->db->prepare('INSERT INTO clinic_patient_merge(id,partner_id,keep_id,remove_id,keep_name,remove_name,moved,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$logId, $actor['partner_id'], $keepId, $removeId, mb_substr((string)($keep->name ?? ''), 0, 160), mb_substr((string)($remove->name ?? ''), 0, 160),
                    json_encode($log, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), mb_substr((string)($actor['name'] ?? ''), 0, 120), $now]);
            return ['merge' => $logId, 'moved' => count($log['records']) + array_sum(array_map('count', $log['side']))];
        }, 'patient.merged:' . $logId);
    }

    public function undo(DealerWorkspace $workspaces, WorkspaceRepository $repository, array $actor, string $scope, object $input, int $now): array
    {
        $id = $input->id ?? null;
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/', $id)) throw new RuntimeException('Birleştirme kaydı bulunamadı.', 404);
        $this->ensure();
        $q = $this->db->prepare('SELECT * FROM clinic_patient_merge WHERE id=? AND partner_id=?');
        $q->execute([$id, $actor['partner_id']]);
        $entry = $q->fetch(PDO::FETCH_ASSOC);
        if (!$entry) throw new RuntimeException('Birleştirme kaydı bulunamadı.', 404);
        if ($entry['undone_at'] !== null) throw new RuntimeException('Bu birleştirme zaten geri alındı.', 409);
        $log = json_decode((string)$entry['moved'], true, 512, JSON_THROW_ON_ERROR);
        return $this->locked($workspaces, $repository, $actor, $scope, function (object $state) use ($actor, $entry, $log, $id, $now) {
            $keep = self::find($state, $entry['keep_id']);
            $remove = self::find($state, $entry['remove_id']);
            if (!$keep || !$remove || ($remove->mergedInto ?? '') !== $entry['keep_id']) throw new RuntimeException('Hasta kayıtları birleştirmeden sonra değişmiş; geri alınamıyor.', 409);
            self::allowed($actor, $state, $keep);
            $moved = [];
            foreach ($log['records'] ?? [] as [$collection, $rowId]) $moved[$collection][$rowId] = true;
            $back = 0;
            foreach ($moved as $collection => $ids) {
                foreach ($state->$collection ?? [] as $row) {
                    if (is_object($row) && isset($ids[$row->id ?? '']) && ($row->patient ?? '') === $entry['keep_id']) { $row->patient = $entry['remove_id']; $back++; }
                }
            }
            foreach ($log['keepAfter'] ?? [] as $f => $after) {
                if (($keep->$f ?? null) !== $after) continue; // sonradan elle değişmişse dokunulmaz
                $before = $log['keepBefore'][$f] ?? null;
                if ($before === null) unset($keep->$f); else $keep->$f = $before;
            }
            foreach ($log['removeBefore'] ?? [] as $f => $before) {
                if ($before === null) unset($remove->$f); else $remove->$f = $before;
            }
            foreach ($log['side'] ?? [] as $table => $pks) {
                if (!preg_match('/\A[a-z0-9_]{1,64}\z/', (string)$table)) continue;
                foreach ($pks as $pk) {
                    $where = []; $args = [$entry['remove_id'], $actor['partner_id']];
                    foreach ($pk as $col => $val) { if (!preg_match('/\A[a-z0-9_]{1,64}\z/', (string)$col)) continue 2; $where[] = '`' . $col . '`=?'; $args[] = $val; }
                    $this->db->prepare('UPDATE `' . $table . '` SET patient_id=? WHERE partner_id=? AND ' . implode(' AND ', $where))->execute($args);
                    $back++;
                }
            }
            $this->db->prepare('UPDATE clinic_patient_merge SET undone_at=?, undone_by=? WHERE id=?')->execute([$now, mb_substr((string)($actor['name'] ?? ''), 0, 120), $id]);
            return ['restored' => $back];
        }, 'patient.unmerged:' . $id);
    }

    /** Hastanın birleştirme geçmişi (korunan ya da kaldırılan olarak). */
    public function history(array $actor, string $patient): array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $patient)) throw new RuntimeException('Hasta bulunamadı.', 404);
        if (!ClinicAccess::allowed($actor, 'patients')) throw new RuntimeException('Hasta yetkisi gerekli.', 403);
        $this->ensure();
        $q = $this->db->prepare('SELECT id,keep_id,remove_id,keep_name,remove_name,created_by,created_at,undone_by,undone_at,moved FROM clinic_patient_merge
            WHERE partner_id=? AND (keep_id=? OR remove_id=?) ORDER BY created_at DESC LIMIT 30');
        $q->execute([$actor['partner_id'], $patient, $patient]);
        return ['items' => array_map(static function ($r) {
            $log = json_decode((string)$r['moved'], true) ?: [];
            return ['id' => $r['id'], 'keep' => $r['keep_id'], 'remove' => $r['remove_id'], 'keepName' => $r['keep_name'], 'removeName' => $r['remove_name'],
                'by' => $r['created_by'], 'at' => (int)$r['created_at'], 'undoneBy' => $r['undone_by'], 'undoneAt' => $r['undone_at'] === null ? null : (int)$r['undone_at'],
                'records' => count($log['records'] ?? []) + array_sum(array_map('count', $log['side'] ?? []))];
        }, $q->fetchAll(PDO::FETCH_ASSOC))];
    }
}
