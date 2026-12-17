<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Vade defteri: ödenecek tedarikçi faturaları ve alacaklar (senet, çek, ileri tarihli ödeme, açık hesap) tek tabloda.
 *
 * - Tedarikçi faturası (payable): Alışlar'daki faturadan (tedarikçi + fatura no) seçilirse tutar ve ödenen kısım alış
 *   kayıtlarından hesaplanır, ödeme alış kayıtlarına bağlı "Tedarikçi ödemesi" olarak yazılır. Alışı olmayan fatura (hizmet,
 *   kira faturası vb.) elle girilir; ödemesi Giderler'e "Tedarikçi faturası ödemesi" kategorisinde tek satır olarak düşer.
 * - Alacak (receivable): her zaman bir satışa bağlıdır; kalan bakiye taksitlere (senet/çek/ileri tarih) bölünebilir. "Tahsil et"
 *   satışa bağlı tahsilat kaydı açar; satış ekranından ayrıca alınan tahsilatlar otomatik olarak en erken vadeli alacağı kapatır.
 * - Kasa / mali defter: yazılan her tahsilat, ödeme ve gider satırı tam kayıt yolundaki (DealerWorkspace) finance_entry ve
 *   denetim satırlarının aynısını üretir; Finance kuralları (alt kaydın tarihi, şubesi, açık bakiyeyi aşmama) burada da uygulanır.
 * - Bildirim: vadeye 24 saat kala ve vade geçince patrona ve yetkili personele zil + telefon bildirimi (ClinicAlerts → AppHub) ile
 *   e-posta (bin/due-reminders.php). Bağlantı doğrudan ilgili faturayı / alacağı açar.
 * - Bayi izolasyonu: her sorgu partner_id ile süzülür; şube yöneticisi ve personel yalnız kendi şubesinin kayıtlarını görür.
 */
final class DueBook
{
    public const PAYABLE_KINDS = ['Fatura'];
    public const RECEIVABLE_KINDS = ['Açık hesap', 'İleri tarihli ödeme', 'Senet', 'Çek'];
    public const METHODS = ['Nakit', 'Kart', 'Havale', 'Çek', 'Diğer'];
    public const EXPENSE_CATEGORY = 'Tedarikçi faturası ödemesi';
    private const TZ = 'Europe/Istanbul';
    private const MAX_INSTALLMENTS = 36;
    private static bool $ready = false;

    public function __construct(private readonly PDO $db) {}

    public function ensure(): void
    {
        if (self::$ready) return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_due (
            id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
            partner_id VARCHAR(80) NOT NULL,
            branch_id VARCHAR(80) NOT NULL DEFAULT '',
            site_id VARCHAR(80) NOT NULL DEFAULT '',
            side VARCHAR(12) NOT NULL,
            kind VARCHAR(24) NOT NULL,
            party_id VARCHAR(80) NOT NULL DEFAULT '',
            party_name VARCHAR(160) NOT NULL DEFAULT '',
            sale_id VARCHAR(80) NOT NULL DEFAULT '',
            refs TEXT NULL,
            doc_no VARCHAR(60) NOT NULL DEFAULT '',
            bank VARCHAR(120) NOT NULL DEFAULT '',
            drawer VARCHAR(120) NOT NULL DEFAULT '',
            doc_date DATE NULL,
            due_date DATE NOT NULL,
            due_time CHAR(5) NOT NULL DEFAULT '09:00',
            seq SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            seq_total SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            amount_cents BIGINT NOT NULL,
            paid_cents BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(12) NOT NULL DEFAULT 'open',
            note VARCHAR(240) NOT NULL DEFAULT '',
            history TEXT NULL,
            created_by VARCHAR(120) NOT NULL DEFAULT '',
            created_by_id VARCHAR(80) NOT NULL DEFAULT '',
            request_id VARCHAR(64) NOT NULL,
            created_at INT UNSIGNED NOT NULL,
            updated_at INT UNSIGNED NOT NULL,
            remind_at INT UNSIGNED NOT NULL,
            overdue_at INT UNSIGNED NOT NULL,
            notified_at INT UNSIGNED NOT NULL DEFAULT 0,
            overdue_notified_at INT UNSIGNED NOT NULL DEFAULT 0,
            KEY clinic_due_list (partner_id, side, status, due_date),
            KEY clinic_due_remind (status, remind_at),
            KEY clinic_due_overdue (status, overdue_at),
            KEY clinic_due_sale (partner_id, sale_id),
            UNIQUE KEY clinic_due_request (partner_id, request_id, seq)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    // ───────────────────────── yardımcılar ─────────────────────────
    private static function tz(): \DateTimeZone { return new \DateTimeZone(self::TZ); }
    private static function today(int $now): string { return (new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->format('Y-m-d'); }
    private static function hm(int $now): string { return (new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->format('H:i'); }
    private static function text(mixed $v, int $max): string
    {
        $s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($v ?? '')) ?? '');
        return mb_substr($s, 0, $max, 'UTF-8');
    }
    private static function date(mixed $v, string $label, bool $optional = false): ?string
    {
        $d = (string)($v ?? '');
        if ($d === '' && $optional) return null;
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $d < '2000-01-01' || $d > '2100-12-31')
            throw new RuntimeException($label.' geçersiz.', 422);
        return $d;
    }
    private static function time(mixed $v): string
    {
        $t = (string)($v ?? '');
        if ($t === '') return '09:00';
        if (!preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $t)) throw new RuntimeException('Saat geçersiz (SS:DD).', 422);
        return $t;
    }
    private static function money(int $c): string { return intdiv($c, 100).'.'.sprintf('%02d', $c % 100); }
    private static function tl(int $c): string { return number_format($c / 100, 2, ',', '.').' ₺'; }
    private static function stamp(string $date, string $time): int
    {
        return (new \DateTimeImmutable($date.' '.$time.':00', self::tz()))->getTimestamp();
    }
    private static function addMonths(string $date, int $n): string
    {
        // Ayın son günü taşmaz: 31 Ocak + 1 ay = 28/29 Şubat.
        $d = new \DateTimeImmutable($date.' 12:00:00', self::tz());
        $day = (int)$d->format('d');
        $first = $d->modify('first day of this month')->modify(($n >= 0 ? '+' : '').$n.' months');
        $last = (int)$first->format('t');
        return $first->setDate((int)$first->format('Y'), (int)$first->format('m'), min($day, $last))->format('Y-m-d');
    }
    private static function rid(mixed $v): string
    {
        $r = (string)($v ?? '');
        return preg_match('/\A[a-f0-9]{16,64}\z/', $r) ? $r : bin2hex(random_bytes(16));
    }
    private static function key(mixed $v): string
    {
        $s = (string)($v ?? '');
        return preg_match('/\A[A-Za-z0-9_-]{1,80}\z/D', $s) ? $s : '';
    }
    private static function who(array $actor): string { return self::text(($actor['name'] ?? '') ?: ($actor['identifier'] ?? ''), 120); }

    private static function team(array $actor): void
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) || ($actor['partner_id'] ?? '') === '' || ($actor['account_id'] ?? '') === '')
            throw new RuntimeException('Vade defteri yalnız klinik ekibine açıktır.', 403);
    }
    public static function canPayables(array $actor, bool $write = false): bool
    {
        return in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) && ClinicAccess::allowed($actor, 'payments', $write);
    }
    public static function canReceivables(array $actor, bool $write = false): bool
    {
        return in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) && ClinicAccess::allowed($actor, 'collections', $write);
    }
    private static function canPlan(array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) && (ClinicAccess::allowed($actor, 'sales', true) || ClinicAccess::allowed($actor, 'collections', true));
    }
    /** Şube kapsamı: bayi yöneticisi tüm şubeler; diğerleri yalnız kendi şubesi (kayıt ya da çalışma şubesi). */
    private static function scope(array $actor): array
    {
        if (($actor['role'] ?? '') === 'dealer') return ['', []];
        $b = (string)($actor['branch_id'] ?? '');
        if ($b === '') throw new RuntimeException('Şube bilgisi bulunamadı.', 403);
        return [' AND (site_id=? OR branch_id=?)', [$b, $b]];
    }
    private function inScope(array $actor, array $row): bool
    {
        if (($actor['role'] ?? '') === 'dealer') return true;
        $b = (string)($actor['branch_id'] ?? '');
        return $b !== '' && ($row['site_id'] === $b || $row['branch_id'] === $b);
    }

    /** Çalışma alanı başlığı (şubeler, ayarlar) ve kayıt kümesi; eski biçimde tam durum. */
    private function head(string $ws): array
    {
        $q = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $q->execute([$ws]);
        $set = $q->fetchColumn();
        if ($set !== false) {
            $state = (new ClinicRecords($this->db))->collections($ws, []);
            if ($state) return [$state, (int)$set];
        }
        $state = (new WorkspaceRepository($this->db))->load($ws)['state'];
        if (!$state) throw new RuntimeException('Klinik verisi bulunamadı.', 404);
        return [$state, null];
    }
    /** Kimliğe göre satırlar (dizinli). $full verilirse eski biçimdeki tam durumdan süzülür. */
    private function byId(?int $set, ?object $full, string $coll, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(self::key(...), $ids))));
        if (!$ids) return [];
        if ($set === null) return array_values(array_filter($full->$coll ?? [], static fn($r) => in_array((string)($r->id ?? ''), $ids, true)));
        $out = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $q = $this->db->prepare('SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? AND record_id IN ('.implode(',', array_fill(0, count($chunk), '?')).')');
            $q->execute([$set, $coll, ...$chunk]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $j) $out[] = json_decode($j, false, 512, JSON_THROW_ON_ERROR);
        }
        return $out;
    }
    /** Bağlı alt kayıtlar: satışın tahsilatları (sale) / alışın ödemeleri (purchase). */
    private function byLink(?int $set, ?object $full, string $coll, array $parents): array
    {
        $parents = array_values(array_unique(array_filter(array_map(self::key(...), $parents))));
        if (!$parents) return [];
        $field = $coll === 'collections' ? 'sale' : 'purchase';
        if ($set === null) return array_values(array_filter($full->$coll ?? [], static fn($r) => in_array((string)($r->$field ?? ''), $parents, true)));
        $out = [];
        foreach (array_chunk($parents, 400) as $chunk) {
            $q = $this->db->prepare('SELECT record_data FROM clinic_record WHERE set_id=? AND collection=? AND link_key IN ('.implode(',', array_fill(0, count($chunk), '?')).')');
            $q->execute([$set, $coll, ...$chunk]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $j) $out[] = json_decode($j, false, 512, JSON_THROW_ON_ERROR);
        }
        return $out;
    }
    /** @return array<string,array{row:object,open:int,amount:int}> açık bakiyeler (kuruş) */
    private function balances(?int $set, ?object $full, string $parentColl, array $ids): array
    {
        $childColl = $parentColl === 'sales' ? 'collections' : 'payments';
        $field = $parentColl === 'sales' ? 'sale' : 'purchase';
        $out = [];
        foreach ($this->byId($set, $full, $parentColl, $ids) as $r) {
            $amount = Finance::money((string)$r->amount);
            $out[(string)$r->id] = ['row' => $r, 'amount' => $amount, 'open' => $amount - Finance::money((string)($r->paid ?? '0'))];
        }
        foreach ($this->byLink($set, $full, $childColl, array_keys($out)) as $c) if (isset($out[(string)$c->$field])) $out[(string)$c->$field]['open'] -= Finance::money((string)$c->amount);
        return $out;
    }

    private static function view(array $r, string $today): array
    {
        $open = max(0, (int)$r['amount_cents'] - (int)$r['paid_cents']);
        $days = (int)round((strtotime($r['due_date'].' 12:00:00') - strtotime($today.' 12:00:00')) / 86400);
        return ['id' => $r['id'], 'side' => $r['side'], 'kind' => $r['kind'], 'branch' => $r['branch_id'], 'site' => $r['site_id'], 'party' => $r['party_id'], 'partyName' => $r['party_name'],
            'sale' => $r['sale_id'], 'refs' => json_decode((string)($r['refs'] ?? '[]'), true) ?: [], 'docNo' => $r['doc_no'], 'bank' => $r['bank'], 'drawer' => $r['drawer'],
            'docDate' => (string)($r['doc_date'] ?? ''), 'dueDate' => $r['due_date'], 'dueTime' => $r['due_time'], 'seq' => (int)$r['seq'], 'seqTotal' => (int)$r['seq_total'],
            'amount' => (int)$r['amount_cents'], 'paid' => (int)$r['paid_cents'], 'open' => $open, 'status' => $r['status'], 'note' => $r['note'],
            'history' => json_decode((string)($r['history'] ?? '[]'), true) ?: [], 'createdBy' => $r['created_by'], 'createdAt' => (int)$r['created_at'], 'days' => $days];
    }

    // ───────────────────────── okuma ─────────────────────────
    /** Liste: açık kayıtların tümü + son 120 günde kapananlar. Açık kayıtlar önce kasadaki gerçek bakiyeyle eşitlenir. */
    public function overview(array $actor, array $q, int $now): array
    {
        self::team($actor);
        $this->ensure();
        $side = ($q['side'] ?? '') === 'receivable' ? 'receivable' : 'payable';
        $read = $side === 'payable' ? self::canPayables($actor) : self::canReceivables($actor);
        if (!$read) throw new RuntimeException($side === 'payable' ? 'Tedarikçi faturaları için Kasa ve Muhasebe yetkisi gerekir.' : 'Alacaklar için tahsilat yetkisi gerekir.', 403);
        $partner = (string)$actor['partner_id'];
        try { $this->reconcile($partner, $side, $now); } catch (\Throwable $e) { error_log('VetZimo vade eşitleme: '.get_class($e)); }
        [$where, $args] = self::scope($actor);
        $s = $this->db->prepare("SELECT * FROM clinic_due WHERE partner_id=? AND side=? AND (status='open' OR updated_at>=?)$where ORDER BY (status='open') DESC, due_date, seq, id LIMIT 2000");
        $s->execute([$partner, $side, $now - 120 * 86400, ...$args]);
        $today = self::today($now);
        $items = array_map(static fn($r) => self::view($r, $today), $s->fetchAll(PDO::FETCH_ASSOC));
        try { [$state] = $this->head('partner:'.$partner); } catch (RuntimeException $e) { if ($e->getCode() !== 404) throw $e; $state = (object)[]; }
        $branches = [];
        foreach ($state->branches ?? [] as $b) if (($b->status ?? '') !== 'Pasif') $branches[] = ['id' => (string)$b->id, 'name' => (string)($b->name ?? ''), 'data' => ((string)($b->sharedWith ?? '')) ?: (string)$b->id];
        return ['side' => $side, 'items' => $items, 'today' => $today, 'now' => self::hm($now), 'branches' => $branches,
            'kinds' => $side === 'payable' ? self::PAYABLE_KINDS : self::RECEIVABLE_KINDS, 'methods' => self::METHODS,
            'canWrite' => $side === 'payable' ? self::canPayables($actor, true) : self::canReceivables($actor, true), 'canPlan' => self::canPlan($actor)];
    }

    /**
     * Açık kayıtları kasadaki gerçek bakiyeye eşitler: alışa bağlı fatura başka ekrandan ödendiyse ödenmiş sayılır; satış ekranından
     * alınan tahsilat en erken vadeli alacağı kapatır; silinen satışın alacağı iptal olur.
     */
    public function reconcile(string $partner, string $side, int $now, array $only = []): int
    {
        $this->ensure();
        $sql = "SELECT id,sale_id,refs,amount_cents,paid_cents,due_date,seq,history FROM clinic_due WHERE partner_id=? AND side=? AND status='open'";
        $args = [$partner, $side];
        if ($only) { $sql .= ' AND id IN ('.implode(',', array_fill(0, count($only), '?')).')'; array_push($args, ...$only); }
        $q = $this->db->prepare($sql.' ORDER BY due_date, seq, id LIMIT 3000');
        $q->execute($args);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return 0;
        $ws = 'partner:'.$partner;
        [$state, $set] = $this->head($ws);
        $full = $set === null ? $state : null;
        $changed = 0;
        $upd = $this->db->prepare("UPDATE clinic_due SET paid_cents=?, status=?, history=?, updated_at=? WHERE id=? AND partner_id=? AND status='open' AND paid_cents=?");
        $log = static function (array $r, string $text, int $now): string {
            $h = json_decode((string)($r['history'] ?? '[]'), true) ?: [];
            $h[] = ['at' => $now, 'text' => $text];
            return json_encode(array_slice($h, -40), JSON_UNESCAPED_UNICODE);
        };
        if ($side === 'payable') {
            $refs = [];
            foreach ($rows as $r) foreach (json_decode((string)($r['refs'] ?? '[]'), true) ?: [] as $id) $refs[] = (string)$id;
            if (!$refs) return 0;
            $bal = $this->balances($set, $full, 'purchases', $refs);
            foreach ($rows as $r) {
                $ids = json_decode((string)($r['refs'] ?? '[]'), true) ?: [];
                if (!$ids) continue;
                $open = 0; $found = 0;
                foreach ($ids as $id) if (isset($bal[$id])) { $open += max(0, $bal[$id]['open']); $found++; }
                if ($found === 0) continue; // alışlar arşivde/silinmiş: elle yönetilir
                $paid = max(0, (int)$r['amount_cents'] - $open);
                if ($paid <= (int)$r['paid_cents']) continue;
                $status = $paid >= (int)$r['amount_cents'] ? 'paid' : 'open';
                $upd->execute([$paid, $status, $log($r, 'Tedarikçi ödemesi Alışlar / Kasa ekranından girildi: '.self::tl($paid - (int)$r['paid_cents']), $now), $now, $r['id'], $partner, $r['paid_cents']]);
                $changed += $upd->rowCount();
            }
            return $changed;
        }
        $sales = [];
        foreach ($rows as $r) if ($r['sale_id'] !== '') $sales[$r['sale_id']][] = $r;
        if (!$sales) return 0;
        $bal = $this->balances($set, $full, 'sales', array_keys($sales));
        foreach ($sales as $sale => $list) {
            if (!isset($bal[$sale])) {
                // Satış bulunamadı: silinmiş (ters kayıt) olabilir ya da arşivdedir. Yalnız açık bakiyeli satışlar arşive taşınmadığından iptal edilir.
                foreach ($list as $r) {
                    $this->db->prepare("UPDATE clinic_due SET status='cancelled', history=?, updated_at=? WHERE id=? AND partner_id=? AND status='open'")
                        ->execute([$log($r, 'Bağlı satış bulunamadı (silinmiş); alacak iptal edildi.', $now), $now, $r['id'], $partner]);
                    $changed++;
                }
                continue;
            }
            $saleOpen = max(0, $bal[$sale]['open']);
            $listOpen = array_sum(array_map(static fn($r) => max(0, (int)$r['amount_cents'] - (int)$r['paid_cents']), $list));
            $excess = $listOpen - $saleOpen;
            foreach ($list as $r) {
                if ($excess <= 0) break;
                $open = max(0, (int)$r['amount_cents'] - (int)$r['paid_cents']);
                $use = min($open, $excess);
                if ($use <= 0) continue;
                $excess -= $use;
                $paid = (int)$r['paid_cents'] + $use;
                $upd->execute([$paid, $paid >= (int)$r['amount_cents'] ? 'paid' : 'open', $log($r, 'Satış ekranından tahsil edildi: '.self::tl($use), $now), $now, $r['id'], $partner, $r['paid_cents']]);
                $changed += $upd->rowCount();
            }
        }
        return $changed;
    }

    // ───────────────────────── yazma ─────────────────────────
    public function act(array $actor, string $action, object $b, int $now): array
    {
        self::team($actor);
        $this->ensure();
        (new WorkspaceRepository($this->db))->ensureAppendLog();
        return match ($action) {
            'payable' => $this->addPayable($actor, $b, $now),
            'receivable' => $this->addReceivable($actor, $b, $now),
            'pay' => $this->settle($actor, $b, $now, 'payable'),
            'collect' => $this->settle($actor, $b, $now, 'receivable'),
            'status' => $this->setStatus($actor, $b, $now),
            'update' => $this->update($actor, $b, $now),
            default => throw new RuntimeException('İstenen işlem bulunamadı.', 404),
        };
    }

    private function dataBranch(object $state, array $actor, string $requested): array
    {
        $active = array_values(array_filter($state->branches ?? [], static fn($b) => ($b->status ?? '') !== 'Pasif'));
        $want = ($actor['role'] ?? '') === 'dealer' ? $requested : (string)($actor['branch_id'] ?? '');
        if ($want === '' && ($actor['role'] ?? '') === 'dealer' && count($active) === 1) $want = (string)$active[0]->id;
        foreach ($active as $b) if ((string)$b->id === $want) return [((string)($b->sharedWith ?? '')) ?: (string)$b->id, (string)$b->id];
        throw new RuntimeException($want === '' ? 'Şube seçin.' : 'Şube bulunamadı veya pasif.', 422);
    }
    /** Kaydın (alış/satış) şubesi kişinin erişebileceği şube mi? */
    private function rowBranchAllowed(object $state, array $actor, string $rowBranch): bool
    {
        if (($actor['role'] ?? '') === 'dealer') return true;
        $own = ClinicAccess::branch($state, (string)($actor['branch_id'] ?? ''));
        return $own !== null && in_array($rowBranch, [(string)$own->id, ((string)($own->sharedWith ?? '')) ?: (string)$own->id], true);
    }

    /** Bayi başına kayıt açma kilidi: aynı faturanın / satışın eşzamanlı iki kez plana alınmasını önler. */
    private function lock(string $partner): void
    {
        $q = $this->db->prepare('SELECT GET_LOCK(?, 8)');
        $q->execute(['vz-due-'.substr(hash('sha256', $partner), 0, 40)]);
        if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Kayıt şu anda başka bir işlemle güncelleniyor. Birkaç saniye sonra tekrar deneyin.', 409);
    }
    private function unlock(string $partner): void
    {
        $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute(['vz-due-'.substr(hash('sha256', $partner), 0, 40)]);
    }

    private function existing(string $partner, string $req): ?array
    {
        $q = $this->db->prepare('SELECT id FROM clinic_due WHERE partner_id=? AND request_id=? ORDER BY seq');
        $q->execute([$partner, $req]);
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        return $ids ? ['ok' => true, 'duplicate' => true, 'ids' => $ids] : null;
    }

    private function insert(array $actor, array $r, int $now): void
    {
        $remind = self::stamp($r['due_date'], $r['due_time']) - 86400;
        $this->db->prepare('INSERT INTO clinic_due(id,partner_id,branch_id,site_id,side,kind,party_id,party_name,sale_id,refs,doc_no,bank,drawer,doc_date,due_date,due_time,seq,seq_total,
                amount_cents,paid_cents,status,note,history,created_by,created_by_id,request_id,created_at,updated_at,remind_at,overdue_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$r['id'], $actor['partner_id'], $r['branch_id'], $r['site_id'], $r['side'], $r['kind'], $r['party_id'], $r['party_name'], $r['sale_id'] ?? '',
                json_encode($r['refs'] ?? []), $r['doc_no'], $r['bank'] ?? '', $r['drawer'] ?? '', $r['doc_date'], $r['due_date'], $r['due_time'], $r['seq'], $r['seq_total'],
                $r['amount_cents'], $r['paid_cents'] ?? 0, $r['status'] ?? 'open', $r['note'], json_encode([['at' => $now, 'text' => 'Kayıt oluşturuldu', 'by' => self::who($actor)]], JSON_UNESCAPED_UNICODE),
                self::who($actor), self::text($actor['membership_id'] ?? '', 80), $r['request_id'], $now, $now, max(0, $remind), self::stamp($r['due_date'], $r['due_time'])]);
    }

    /** Ödenecek tedarikçi faturası: alış faturasından (tedarikçi + fatura no) ya da elle. */
    private function addPayable(array $actor, object $b, int $now): array
    {
        if (!self::canPayables($actor, true)) throw new RuntimeException('Tedarikçi faturası için Kasa ve Muhasebe yazma yetkisi gerekir.', 403);
        $partner = (string)$actor['partner_id'];
        $req = self::rid($b->requestId ?? '');
        if ($dup = $this->existing($partner, $req)) return $dup;
        $due = self::date($b->dueDate ?? '', 'Vade tarihi');
        $dueTime = self::time($b->dueTime ?? '');
        $note = self::text($b->note ?? '', 240);
        $ws = 'partner:'.$partner;
        $this->lock($partner);
        try {
            [$state, $set] = $this->head($ws);
            $full = $set === null ? $state : null;
            $refs = array_values(array_unique(array_filter(array_map(self::key(...), is_array($b->purchases ?? null) ? array_slice($b->purchases, 0, 300) : []))));
            if ($refs) {
                $bal = $this->balances($set, $full, 'purchases', $refs);
                if (count($bal) !== count($refs)) throw new RuntimeException('Alış kaydı bulunamadı; listeyi yenileyip tekrar deneyin.', 422);
                $first = reset($bal)['row'];
                $supplier = (string)($first->supplier ?? ''); $invoice = (string)($first->invoice ?? ''); $branch = (string)$first->branch;
                $total = 0; $open = 0; $date = (string)$first->date;
                foreach ($bal as $x) {
                    $r = $x['row'];
                    if ((string)($r->supplier ?? '') !== $supplier || (string)($r->invoice ?? '') !== $invoice || (string)$r->branch !== $branch) throw new RuntimeException('Seçilen alışlar aynı tedarikçinin aynı faturası olmalıdır.', 422);
                    $total += $x['amount']; $open += max(0, $x['open']);
                    if ((string)$r->date < $date) $date = (string)$r->date;
                }
                if (!$this->rowBranchAllowed($state, $actor, $branch)) throw new RuntimeException('Bu şubenin faturasına erişiminiz yok.', 403);
                if ($open <= 0) throw new RuntimeException('Bu faturanın ödenecek bakiyesi yok.', 422);
                $dupQ = $this->db->prepare("SELECT COUNT(*) FROM clinic_due WHERE partner_id=? AND side='payable' AND status<>'cancelled' AND party_id=? AND doc_no=? AND branch_id=?");
                $dupQ->execute([$partner, $supplier, self::text($invoice, 60), $branch]);
                if ((int)$dupQ->fetchColumn() > 0) throw new RuntimeException('Bu fatura zaten vade takibinde.', 409);
                $sup = $this->byId($set, $full, 'suppliers', [$supplier])[0] ?? null;
                $site = $branch;
                foreach ($state->branches ?? [] as $br) if ((string)$br->id === (string)($first->site ?? '')) $site = (string)$br->id;
                $row = ['side' => 'payable', 'kind' => 'Fatura', 'party_id' => $supplier, 'party_name' => self::text($sup->name ?? ($b->supplierName ?? ''), 160), 'refs' => array_keys($bal),
                    'doc_no' => self::text($invoice, 60), 'doc_date' => $date, 'amount_cents' => $total, 'paid_cents' => $total - $open, 'branch_id' => $branch, 'site_id' => $site];
            } else {
                $name = self::text($b->supplierName ?? '', 160);
                $supplier = self::key($b->supplier ?? '');
                if ($supplier !== '') { $sup = $this->byId($set, $full, 'suppliers', [$supplier])[0] ?? null; if (!$sup) throw new RuntimeException('Tedarikçi bulunamadı.', 422); $name = self::text($sup->name ?? $name, 160); }
                if ($name === '') throw new RuntimeException('Tedarikçi adını girin.', 422);
                $invoice = self::text($b->invoiceNo ?? '', 60);
                if ($invoice === '') throw new RuntimeException('Fatura numarasını girin.', 422);
                $total = ExpenseBook::cents($b->total ?? '');
                [$dataBranch, $site] = $this->dataBranch($state, $actor, (string)($b->branch ?? ''));
                $dupQ = $this->db->prepare("SELECT COUNT(*) FROM clinic_due WHERE partner_id=? AND side='payable' AND status<>'cancelled' AND party_name=? AND doc_no=?");
                $dupQ->execute([$partner, $name, $invoice]);
                if ((int)$dupQ->fetchColumn() > 0) throw new RuntimeException('Bu tedarikçinin aynı numaralı faturası zaten kayıtlı.', 409);
                $row = ['side' => 'payable', 'kind' => 'Fatura', 'party_id' => $supplier, 'party_name' => $name, 'refs' => [], 'doc_no' => $invoice,
                    'doc_date' => self::date($b->invoiceDate ?? '', 'Fatura / alış tarihi'), 'amount_cents' => $total, 'paid_cents' => 0, 'branch_id' => $dataBranch, 'site_id' => $site];
            }
            if ($row['doc_date'] !== null && $due < $row['doc_date']) throw new RuntimeException('Vade tarihi fatura tarihinden önce olamaz.', 422);
            $row += ['id' => bin2hex(random_bytes(16)), 'due_date' => $due, 'due_time' => $dueTime, 'seq' => 1, 'seq_total' => 1, 'note' => $note, 'request_id' => $req];
            $this->insert($actor, $row, $now);
        } finally {
            $this->unlock($partner);
        }
        return ['ok' => true, 'id' => $row['id'], 'ids' => [$row['id']]];
    }

    /** Satışın kalan bakiyesi için ödeme planı (tek ya da taksitli senet/çek/ileri tarih). */
    private function addReceivable(array $actor, object $b, int $now): array
    {
        if (!self::canPlan($actor)) throw new RuntimeException('Alacak planı için satış veya tahsilat yazma yetkisi gerekir.', 403);
        $partner = (string)$actor['partner_id'];
        $req = self::rid($b->requestId ?? '');
        if ($dup = $this->existing($partner, $req)) return $dup;
        $kind = (string)($b->kind ?? '');
        if (!in_array($kind, self::RECEIVABLE_KINDS, true)) throw new RuntimeException('Alacak türünü seçin.', 422);
        $count = (int)($b->count ?? 1);
        if ($count < 1 || $count > self::MAX_INSTALLMENTS) throw new RuntimeException('Taksit sayısı 1 ile '.self::MAX_INSTALLMENTS.' arasında olmalı.', 422);
        $every = (int)($b->every ?? 1);
        if ($every < 0 || $every > 12) throw new RuntimeException('Taksit aralığı geçersiz.', 422);
        $first = self::date($b->dueDate ?? '', 'Vade tarihi');
        $dueTime = self::time($b->dueTime ?? '');
        $sale = self::key($b->sale ?? '');
        if ($sale === '') throw new RuntimeException('Satış seçin.', 422);
        $doc = self::text($b->docNo ?? '', 60); $bank = self::text($b->bank ?? '', 120); $drawer = self::text($b->drawer ?? '', 120); $note = self::text($b->note ?? '', 240);
        if ($kind === 'Çek' && $bank === '') throw new RuntimeException('Çekin bankasını / şubesini girin.', 422);
        $ws = 'partner:'.$partner;
        $this->lock($partner);
        try {
            [$state, $set] = $this->head($ws);
            $full = $set === null ? $state : null;
            $bal = $this->balances($set, $full, 'sales', [$sale]);
            if (!isset($bal[$sale])) throw new RuntimeException('Satış bulunamadı.', 404);
            $s = $bal[$sale]['row'];
            if (!$this->rowBranchAllowed($state, $actor, (string)$s->branch)) throw new RuntimeException('Bu şubenin satışına erişiminiz yok.', 403);
            if (($s->status ?? '') === 'İptal') throw new RuntimeException('İptal edilen satışa alacak planı eklenemez.', 422);
            if ($first < (string)$s->date) throw new RuntimeException('Vade tarihi satış tarihinden önce olamaz.', 422);
            $q = $this->db->prepare("SELECT COALESCE(SUM(amount_cents-paid_cents),0) FROM clinic_due WHERE partner_id=? AND side='receivable' AND status='open' AND sale_id=?");
            $q->execute([$partner, $sale]);
            $planned = (int)$q->fetchColumn();
            $free = $bal[$sale]['open'] - $planned;
            $total = trim((string)($b->amount ?? '')) === '' ? $free : ExpenseBook::cents($b->amount);
            if ($free <= 0) throw new RuntimeException($planned > 0 ? 'Satışın kalan bakiyesinin tamamı zaten alacak planında.' : 'Satışın açık bakiyesi yok.', 422);
            if ($total > $free) throw new RuntimeException('Plan tutarı planlanmamış açık bakiyeyi aşamaz ('.self::tl($free).').', 422);
            if ($total < $count) throw new RuntimeException('Taksit tutarı çok küçük.', 422);
            $client = (string)($s->client ?? '');
            $cname = '';
            if ($client !== '') { $c = $this->byId($set, $full, 'clients', [$client])[0] ?? null; $cname = self::text($c->name ?? '', 160); }
            if ($cname === '') $cname = self::text($drawer, 160);
            $part = intdiv($total, $count);
            $ids = [];
            for ($i = 1; $i <= $count; $i++) {
                $id = bin2hex(random_bytes(16)); $ids[] = $id;
                $this->insert($actor, ['id' => $id, 'side' => 'receivable', 'kind' => $kind, 'party_id' => $client, 'party_name' => $cname, 'sale_id' => $sale, 'refs' => [],
                    'doc_no' => $count > 1 && $doc !== '' ? $doc.'-'.$i : $doc, 'bank' => $bank, 'drawer' => $drawer, 'doc_date' => (string)$s->date,
                    'due_date' => $every === 0 ? $first : self::addMonths($first, ($i - 1) * $every), 'due_time' => $dueTime, 'seq' => $i, 'seq_total' => $count,
                    'amount_cents' => $i === $count ? $total - $part * ($count - 1) : $part, 'note' => $note, 'request_id' => $req,
                    'branch_id' => (string)$s->branch, 'site_id' => (string)(($s->site ?? '') ?: $s->branch)], $now);
            }
        } finally {
            $this->unlock($partner);
        }
        return ['ok' => true, 'ids' => $ids, 'id' => $ids[0]];
    }

    private function lockedItem(string $partner, string $id, string $side): array
    {
        $q = $this->db->prepare('SELECT * FROM clinic_due WHERE id=? AND partner_id=? AND side=? FOR UPDATE');
        $q->execute([self::key($id), $partner, $side]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('Kayıt bulunamadı.', 404);
        return $r;
    }

    /** Ödeme (fatura) / tahsilat (alacak): kasa kaydı + vade kaydı tek işlemde. Aynı istek kimliği ikinci kez yazmaz. */
    private function settle(array $actor, object $b, int $now, string $side): array
    {
        $write = $side === 'payable' ? self::canPayables($actor, true) : self::canReceivables($actor, true);
        if (!$write) throw new RuntimeException($side === 'payable' ? 'Ödeme için Kasa ve Muhasebe yazma yetkisi gerekir.' : 'Tahsilat eklemek için muhasebe yazma yetkisi gerekir.', 403);
        $partner = (string)$actor['partner_id'];
        $ws = 'partner:'.$partner;
        $method = (string)($b->method ?? 'Nakit');
        if (!in_array($method, self::METHODS, true)) throw new RuntimeException('Ödeme yöntemini seçin.', 422);
        $today = self::today($now);
        $date = self::date(($b->date ?? '') ?: $today, 'Tarih');
        if ($date > $today) throw new RuntimeException('İleri tarihli ödeme / tahsilat girilemez; ödendiği gün girin.', 422);
        $time = trim((string)($b->time ?? '')) === '' ? self::hm($now) : self::time($b->time);
        $req = self::rid($b->requestId ?? '');
        $repo = new WorkspaceRepository($this->db);
        for ($try = 0; $try < 4; $try++) {
            $this->db->beginTransaction();
            try {
                $lock = $this->db->prepare('SELECT revision FROM clinic_workspace WHERE user_id=? FOR UPDATE');
                $lock->execute([$ws]);
                $revision = $lock->fetchColumn();
                if ($revision === false) throw new RuntimeException('Klinik verisi bulunamadı.', 404);
                $item = $this->lockedItem($partner, (string)($b->id ?? ''), $side);
                if (!$this->inScope($actor, $item)) throw new RuntimeException('Bu şubenin kaydına erişiminiz yok.', 403);
                $hist = json_decode((string)($item['history'] ?? '[]'), true) ?: [];
                foreach ($hist as $h) if (($h['req'] ?? '') === $req) { $this->db->commit(); return ['ok' => true, 'duplicate' => true, 'id' => $item['id']]; }
                if ($item['status'] !== 'open') throw new RuntimeException($item['status'] === 'paid' ? 'Bu kayıt zaten kapanmış.' : 'Kapalı / iptal kayıtta işlem yapılamaz.', 409);
                $open = (int)$item['amount_cents'] - (int)$item['paid_cents'];
                $cents = trim((string)($b->amount ?? '')) === '' ? $open : ExpenseBook::cents($b->amount);
                if ($cents > $open) throw new RuntimeException('Tutar kalan bakiyeyi aşamaz ('.self::tl($open).').', 422);
                $fast = $repo->appendable($ws);
                [$state, $set] = $fast ? $this->head($ws) : [null, null];
                $full = null; $original = null;
                if (!$fast) { $data = $repo->load($ws); $full = $data['state']; $revision = $data['revision']; $original = unserialize(serialize($full)); $state = $full; }
                $rows = [];
                $who = self::who($actor);
                $base = ['createdAt' => gmdate('c', $now), 'createdBy' => $who, 'createdById' => self::text($actor['membership_id'] ?? '', 80), 'requestId' => $req];
                if ($side === 'receivable') {
                    $bal = $this->balances($set, $full, 'sales', [$item['sale_id']]);
                    $sale = $bal[$item['sale_id']] ?? null;
                    if (!$sale) throw new RuntimeException('Bağlı satış bulunamadı.', 404);
                    if ($cents > $sale['open']) throw new RuntimeException('Tahsilat satışın açık bakiyesini aşamaz ('.self::tl(max(0, $sale['open'])).').', 422);
                    if ($date < (string)$sale['row']->date) throw new RuntimeException('Tahsilat tarihi satış tarihinden önce olamaz.', 422);
                    $notes = trim($item['kind'].($item['doc_no'] !== '' ? ' '.$item['doc_no'] : '').((int)$item['seq_total'] > 1 ? ' ('.$item['seq'].'/'.$item['seq_total'].')' : '').' tahsilatı');
                    $row = (object)(['id' => bin2hex(random_bytes(16)), 'branch' => (string)$sale['row']->branch, 'sale' => $item['sale_id'], 'date' => $date, 'time' => $time,
                        'amount' => self::money($cents), 'method' => $method, 'notes' => $notes, 'dueItem' => $item['id']] + $base);
                    if (!empty($sale['row']->site)) $row->site = (string)$sale['row']->site;
                    $rows[] = ['collections', $row, $cents];
                } else {
                    $refs = json_decode((string)($item['refs'] ?? '[]'), true) ?: [];
                    if ($refs) {
                        $bal = $this->balances($set, $full, 'purchases', $refs);
                        uasort($bal, static fn($x, $y) => strcmp((string)$x['row']->date, (string)$y['row']->date));
                        $left = $cents;
                        foreach ($bal as $pid => $x) {
                            if ($left <= 0) break;
                            $use = min($left, max(0, $x['open']));
                            if ($use <= 0) continue;
                            if ($date < (string)$x['row']->date) throw new RuntimeException('Ödeme tarihi alış tarihinden önce olamaz.', 422);
                            $row = (object)(['id' => bin2hex(random_bytes(16)), 'branch' => (string)$x['row']->branch, 'purchase' => (string)$pid, 'date' => $date, 'time' => $time,
                                'amount' => self::money($use), 'method' => $method, 'notes' => 'Fatura '.$item['doc_no'].' ödemesi', 'dueItem' => $item['id']] + $base);
                            $rows[] = ['payments', $row, -$use];
                            $left -= $use;
                        }
                        if ($left > 0) throw new RuntimeException('Tutar faturanın alışlardaki açık bakiyesini aşıyor; listeyi yenileyin.', 422);
                    } else {
                        if ($date < (string)$item['doc_date'] && $item['doc_date'] !== null) throw new RuntimeException('Ödeme tarihi fatura tarihinden önce olamaz.', 422);
                        $em = in_array($method, ExpenseBook::METHODS, true) ? $method : 'Diğer';
                        $row = (object)(['id' => bin2hex(random_bytes(16)), 'branch' => $item['branch_id'], 'date' => $date, 'time' => $time, 'method' => $em, 'type' => 'Gider',
                            'category' => self::EXPENSE_CATEGORY, 'group' => ExpenseBook::groupOf(self::EXPENSE_CATEGORY) ?? 'Diğer',
                            'detail' => self::EXPENSE_CATEGORY.' · '.$item['party_name'].' · '.$item['doc_no'], 'amount' => self::money($cents),
                            'vendor' => mb_substr($item['party_name'], 0, 80, 'UTF-8'), 'docNo' => mb_substr($item['doc_no'], 0, 40, 'UTF-8'), 'source' => 'Vade defteri', 'dueItem' => $item['id']] + $base);
                        if ($item['site_id'] !== '' && $item['site_id'] !== $item['branch_id']) $row->site = $item['site_id'];
                        $rows[] = ['expenses', $row, -$cents];
                    }
                }
                $newRevision = (int)$revision;
                if ($fast) {
                    foreach ($rows as [$coll, $row]) {
                        $next = $repo->append($ws, $newRevision, $coll, $row);
                        if ($next === null) throw new \LogicException('retry');
                        $newRevision = $next;
                    }
                } else {
                    foreach ($rows as [$coll, $row]) $full->$coll[] = $row;
                    Finance::validate($original, $full);
                    if (($newRevision = $repo->save($ws, (int)$revision, $full, $original)) === null) throw new \LogicException('retry');
                }
                $ledger = $this->db->prepare('INSERT INTO finance_entry(partner_id,branch_id,source_type,source_id,entry_date,amount_cents,account_id) VALUES (?,?,?,?,?,?,?)');
                foreach ($rows as [$coll, $row, $signed]) $ledger->execute([$partner, $row->branch, $coll, $row->id, $row->date, $signed, $actor['account_id'] ?? '']);
                $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action,revision) VALUES (?,?,?,?)')
                    ->execute([$partner, $actor['account_id'] ?? '', $side === 'payable' ? 'due.paid' : 'due.collected', $newRevision]);
                $paid = (int)$item['paid_cents'] + $cents;
                $hist[] = ['at' => $now, 'text' => ($side === 'payable' ? 'Ödeme' : 'Tahsilat').': '.self::tl($cents).' · '.$method.' · '.$date.' '.$time, 'by' => $who, 'req' => $req];
                $this->db->prepare('UPDATE clinic_due SET paid_cents=?, status=?, history=?, updated_at=? WHERE id=? AND partner_id=?')
                    ->execute([$paid, $paid >= (int)$item['amount_cents'] ? 'paid' : 'open', json_encode(array_slice($hist, -40), JSON_UNESCAPED_UNICODE), $now, $item['id'], $partner]);
                $this->db->commit();
                return ['ok' => true, 'id' => $item['id'], 'revision' => $newRevision, 'paid' => $paid, 'status' => $paid >= (int)$item['amount_cents'] ? 'paid' : 'open'];
            } catch (\LogicException) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                usleep(random_int(20_000, 80_000));
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
        }
        throw new RuntimeException('Kayıt şu anda başka bir işlemle güncelleniyor. Birkaç saniye sonra tekrar deneyin.', 409);
    }

    /** Karşılıksız (çek/senet), iptal ya da yeniden açma. Kasaya kayıt yazmaz. */
    private function setStatus(array $actor, object $b, int $now): array
    {
        $side = ($b->side ?? '') === 'receivable' ? 'receivable' : 'payable';
        $write = $side === 'payable' ? self::canPayables($actor, true) : self::canReceivables($actor, true);
        if (!$write) throw new RuntimeException('Bu işlem için yazma yetkiniz yok.', 403);
        $to = (string)($b->status ?? '');
        $allowed = $side === 'payable' ? ['cancelled', 'open'] : ['bounced', 'cancelled', 'open'];
        if (!in_array($to, $allowed, true)) throw new RuntimeException('Durum geçersiz.', 422);
        $partner = (string)$actor['partner_id'];
        $this->db->beginTransaction();
        try {
            $item = $this->lockedItem($partner, (string)($b->id ?? ''), $side);
            if (!$this->inScope($actor, $item)) throw new RuntimeException('Bu şubenin kaydına erişiminiz yok.', 403);
            if ($to === 'bounced' && !in_array($item['kind'], ['Çek', 'Senet'], true)) throw new RuntimeException('Karşılıksız yalnız çek ve senet için işaretlenir.', 422);
            if ($to === 'open' && $item['status'] === 'paid') throw new RuntimeException('Kapanan kayıt yeniden açılamaz.', 409);
            if ($to !== 'open' && $item['status'] !== 'open') throw new RuntimeException('Yalnız açık kayıt değiştirilebilir.', 409);
            if ($to === 'open' && $item['status'] === 'open') { $this->db->commit(); return ['ok' => true, 'id' => $item['id'], 'status' => 'open']; }
            if ($to === 'open' && $side === 'receivable') {
                $q = $this->db->prepare("SELECT COALESCE(SUM(amount_cents-paid_cents),0) FROM clinic_due WHERE partner_id=? AND side='receivable' AND status='open' AND sale_id=?");
                $q->execute([$partner, $item['sale_id']]);
                [$state, $set] = $this->head('partner:'.$partner);
                $bal = $this->balances($set, $set === null ? $state : null, 'sales', [$item['sale_id']]);
                $saleOpen = $bal[$item['sale_id']]['open'] ?? 0;
                if ((int)$q->fetchColumn() + (int)$item['amount_cents'] - (int)$item['paid_cents'] > $saleOpen) throw new RuntimeException('Satışın açık bakiyesi bu alacağı yeniden açmaya yetmiyor.', 422);
            }
            $label = ['bounced' => 'Karşılıksız işaretlendi', 'cancelled' => 'İptal edildi', 'open' => 'Yeniden açıldı'][$to];
            $note = self::text($b->note ?? '', 200);
            $hist = json_decode((string)($item['history'] ?? '[]'), true) ?: [];
            $hist[] = ['at' => $now, 'text' => $label.($note !== '' ? ': '.$note : ''), 'by' => self::who($actor)];
            $this->db->prepare('UPDATE clinic_due SET status=?, history=?, updated_at=?, notified_at=IF(?=\'open\',0,notified_at), overdue_notified_at=IF(?=\'open\',0,overdue_notified_at) WHERE id=? AND partner_id=?')
                ->execute([$to, json_encode(array_slice($hist, -40), JSON_UNESCAPED_UNICODE), $now, $to, $to, $item['id'], $partner]);
            $this->db->commit();
            return ['ok' => true, 'id' => $item['id'], 'status' => $to];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Vade erteleme / belge bilgisi düzeltme: tutar değişmez; bildirimler yeni vadeye göre yeniden kurulur. */
    private function update(array $actor, object $b, int $now): array
    {
        $side = ($b->side ?? '') === 'receivable' ? 'receivable' : 'payable';
        $write = $side === 'payable' ? self::canPayables($actor, true) : self::canReceivables($actor, true);
        if (!$write) throw new RuntimeException('Bu işlem için yazma yetkiniz yok.', 403);
        $partner = (string)$actor['partner_id'];
        $this->db->beginTransaction();
        try {
            $item = $this->lockedItem($partner, (string)($b->id ?? ''), $side);
            if (!$this->inScope($actor, $item)) throw new RuntimeException('Bu şubenin kaydına erişiminiz yok.', 403);
            if ($item['status'] !== 'open') throw new RuntimeException('Yalnız açık kayıt düzenlenebilir.', 409);
            $due = self::date($b->dueDate ?? $item['due_date'], 'Vade tarihi');
            $time = self::time($b->dueTime ?? $item['due_time']);
            if ($item['doc_date'] !== null && $due < $item['doc_date']) throw new RuntimeException('Vade tarihi belge tarihinden önce olamaz.', 422);
            $doc = isset($b->docNo) && $item['refs'] === '[]' ? self::text($b->docNo, 60) : $item['doc_no'];
            $bank = isset($b->bank) ? self::text($b->bank, 120) : $item['bank'];
            $drawer = isset($b->drawer) ? self::text($b->drawer, 120) : $item['drawer'];
            $note = isset($b->note) ? self::text($b->note, 240) : $item['note'];
            $moved = $due !== $item['due_date'] || $time !== $item['due_time'];
            $hist = json_decode((string)($item['history'] ?? '[]'), true) ?: [];
            $hist[] = ['at' => $now, 'text' => $moved ? 'Vade değişti: '.$item['due_date'].' → '.$due : 'Bilgiler güncellendi', 'by' => self::who($actor)];
            $this->db->prepare('UPDATE clinic_due SET due_date=?, due_time=?, doc_no=?, bank=?, drawer=?, note=?, history=?, updated_at=?, remind_at=?, overdue_at=?,
                    notified_at=IF(?,0,notified_at), overdue_notified_at=IF(?,0,overdue_notified_at) WHERE id=? AND partner_id=?')
                ->execute([$due, $time, $doc, $bank, $drawer, $note, json_encode(array_slice($hist, -40), JSON_UNESCAPED_UNICODE), $now,
                    max(0, self::stamp($due, $time) - 86400), self::stamp($due, $time), $moved ? 1 : 0, $moved ? 1 : 0, $item['id'], $partner]);
            $this->db->commit();
            return ['ok' => true, 'id' => $item['id']];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    // ───────────────────────── bildirimler ─────────────────────────
    /** Zil + telefon bildirimi: vadesine 24 saatten az kalan ve vadesi geçen açık kayıtlar (yetki ve şube kapsamında). */
    public function alerts(array $actor, int $now): array
    {
        $pay = self::canPayables($actor); $rec = self::canReceivables($actor);
        if (!$pay && !$rec) return [];
        try {
            $this->ensure();
            [$where, $args] = self::scope($actor);
            $sides = array_values(array_filter([$pay ? 'payable' : '', $rec ? 'receivable' : '']));
            $q = $this->db->prepare("SELECT id,side,kind,party_name,doc_no,due_date,due_time,amount_cents,paid_cents,remind_at,overdue_at,seq,seq_total FROM clinic_due
                WHERE partner_id=? AND status='open' AND remind_at<=? AND side IN (".implode(',', array_fill(0, count($sides), '?')).")$where ORDER BY due_date, id LIMIT 30");
            $q->execute([(string)$actor['partner_id'], $now, ...$sides, ...$args]);
        } catch (\PDOException|RuntimeException) { return []; } // şubesi belirsiz kullanıcı ya da kurulmamış tablo: zil listesi bozulmaz
        $items = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $late = (int)$r['overdue_at'] <= $now;
            $open = self::tl((int)$r['amount_cents'] - (int)$r['paid_cents']);
            $date = (new \DateTimeImmutable($r['due_date']))->format('d.m.Y');
            $pay2 = $r['side'] === 'payable';
            $title = $pay2 ? ($late ? 'Fatura vadesi geçti' : 'Fatura vadesi doluyor') : ($late ? 'Alacağın vadesi geçti' : 'Alacağın vadesi geliyor');
            $what = $pay2 ? $r['party_name'].' · Fatura '.$r['doc_no'] : $r['party_name'].' · '.$r['kind'].($r['doc_no'] !== '' ? ' '.$r['doc_no'] : '').((int)$r['seq_total'] > 1 ? ' ('.$r['seq'].'/'.$r['seq_total'].')' : '');
            $items[] = ['key' => 'due:'.$r['id'].':'.($late ? 'late' : 'soon'), 'kind' => 'due', 'tone' => $late ? 'danger' : 'warn', 'title' => $title,
                'body' => $what.' · '.$open.' · '.$date.' '.$r['due_time'], 'bodyParts' => [$what, $open, $date.' '.$r['due_time']],
                'href' => $pay2 ? '#giderler/fatura/'.$r['id'] : '#alacaklar/'.$r['id'], 'time' => $late ? (int)$r['overdue_at'] : (int)$r['remind_at'], 'auto' => true];
        }
        return $items;
    }

    /** Sırası gelmiş e-posta bildirimleri (24 saat kala / vadesi geçince); bayi başına tek e-posta, alıcı başına yalnız yetkili olduğu kayıtlar. */
    public function remind(callable $recipient, string $origin, int $now, float $budget = 120.0): array
    {
        $this->ensure();
        $started = microtime(true);
        $stats = ['partners' => 0, 'mails' => 0, 'items' => 0, 'skipped' => 0];
        $q = $this->db->prepare("SELECT DISTINCT partner_id FROM clinic_due WHERE status='open' AND ((notified_at=0 AND remind_at<=?) OR (overdue_notified_at=0 AND overdue_at<=?)) LIMIT 1000");
        $q->execute([$now, $now]);
        $prefs = new ClinicMailPrefs($this->db);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $partner) {
            if (microtime(true) - $started > $budget) break;
            $partner = (string)$partner;
            // Bayi başına tek görev: paralel çalışan görevler aynı bayinin kayıtlarını bölüp iki ayrı e-posta göndermez.
            $lockName = 'vz-due-mail-'.substr(hash('sha256', $partner), 0, 36);
            $gl = $this->db->prepare('SELECT GET_LOCK(?, 0)');
            $gl->execute([$lockName]);
            if ((int)$gl->fetchColumn() !== 1) { $stats['skipped']++; continue; }
            try { $this->remindPartner($partner, $recipient, $origin, $now, $prefs, $stats); }
            finally { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); }
        }
        return $stats;
    }

    private function remindPartner(string $partner, callable $recipient, string $origin, int $now, ClinicMailPrefs $prefs, array &$stats): void
    {
        try {
            foreach (['payable', 'receivable'] as $side) $this->reconcile($partner, $side, $now);
        } catch (\Throwable $e) { error_log('VetZimo vade eşitleme: '.get_class($e)); }
        $decision = $prefs->decide($partner, 'dueDates', $now);
        if ($decision[0] === 'hold') { $stats['skipped']++; return; }
        $rows = $this->db->prepare("SELECT * FROM clinic_due WHERE partner_id=? AND status='open' AND ((notified_at=0 AND remind_at<=?) OR (overdue_notified_at=0 AND overdue_at<=?)) ORDER BY due_date, seq LIMIT 300");
        $rows->execute([$partner, $now, $now]);
        $claimed = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $late = (int)$r['overdue_at'] <= $now;
            // Atomik sahiplenme: aynı anda çalışan iki görev aynı kaydı iki kez göndermez. Vadesi geçmişse "yaklaşıyor" ayrıca gitmez.
            $col = $late ? 'overdue_notified_at' : 'notified_at';
            $c = $this->db->prepare("UPDATE clinic_due SET $col=?".($late ? ', notified_at=IF(notified_at=0,?,notified_at)' : '')." WHERE id=? AND $col=0");
            $c->execute($late ? [$now, $now, $r['id']] : [$now, $r['id']]);
            if ($c->rowCount() === 1) $claimed[] = $r + ['late' => $late];
        }
        if (!$claimed) return;
        $stats['partners']++; $stats['items'] += count($claimed);
        if ($decision[0] === 'digest') {
            // Günlük özet seçilmişse her kayıt özete tek satır olarak eklenir (aynı kayıt + aynı aşama bir kez).
            foreach ($claimed as $r) {
                $label = ($r['side'] === 'payable' ? ($r['late'] ? 'Fatura vadesi geçti: ' : 'Fatura vadesi doluyor: ') : ($r['late'] ? 'Alacağın vadesi geçti: ' : 'Alacağın vadesi geliyor: '))
                    .$r['party_name'].' · '.$r['doc_no'].' · '.self::tl((int)$r['amount_cents'] - (int)$r['paid_cents']);
                try { $prefs->addDigest($partner, 'dueDates', $label, '/clinic#'.($r['side'] === 'payable' ? 'giderler/fatura/' : 'alacaklar/').$r['id'], 'due:'.$r['id'].':'.($r['late'] ? 'late' : 'soon'), $now); }
                catch (\Throwable $e) { error_log('VetZimo vade özeti: '.get_class($e)); }
            }
            return;
        }
        if ($decision[0] !== 'send') return; // e-posta kapalı: zil ve telefon bildirimi yine görünür
        try {
            [$mailer, $boss, $clinic] = $recipient($partner);
            if (!$mailer) return;
            foreach ($this->recipients($partner, $boss, $claimed) as $email => $list) {
                [$subject, $body] = $this->compose($clinic, $origin, $list, $now);
                try { $mailer->send('smtp', $email, $subject, $body, true); $stats['mails']++; }
                catch (\Throwable $e) { if ($e->getCode() !== 429) error_log('VetZimo vade e-postası: '.get_class($e)); }
            }
        } catch (\Throwable $e) { error_log('VetZimo vade e-postası: '.get_class($e)); }
    }

    /** e-posta => o kişinin görebileceği kayıtlar. Patron (bayi yöneticisi) hepsini, şube yöneticisi/personel yetkili olduğu şubenin kayıtlarını alır. */
    private function recipients(string $partner, string $boss, array $items): array
    {
        $out = [];
        if ($boss !== '' && filter_var($boss, FILTER_VALIDATE_EMAIL)) $out[strtolower($boss)] = $items;
        $q = $this->db->prepare("SELECT m.id AS membership_id,m.account_id,m.partner_id,m.role,m.branch_id,m.customer_id,m.modules,m.name,a.identifier,a.kind,c.email
            FROM identity_membership m JOIN identity_account a ON a.id=m.account_id AND a.blocked=0 JOIN clinic_contact c ON c.membership_id=m.id AND c.email<>''
            WHERE m.partner_id=? AND m.status='active' AND m.role IN ('dealer','branch','staff') LIMIT 500");
        try { $q->execute([$partner]); } catch (\PDOException) { return $out; }
        $commerce = new Commerce($this->db);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $email = strtolower(trim((string)$m['email']));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
            try { $actor = $commerce->packageActor($m); } catch (\Throwable) { continue; }
            $mine = array_values(array_filter($items, fn($r) => ($r['side'] === 'payable' ? self::canPayables($actor) : self::canReceivables($actor)) && $this->inScope($actor, $r)));
            if (!$mine) continue;
            $have = array_column($out[$email] ?? [], 'id');
            foreach ($mine as $r) if (!in_array($r['id'], $have, true)) $out[$email][] = $r;
        }
        return $out;
    }

    /** @return array{0:string,1:string} */
    public function compose(string $clinic, string $origin, array $items, int $now): array
    {
        $base = rtrim($origin, '/');
        $groups = ['payable-soon' => [], 'payable-late' => [], 'receivable-soon' => [], 'receivable-late' => []];
        foreach ($items as $r) $groups[$r['side'].'-'.($r['late'] ? 'late' : 'soon')][] = $r;
        $title = ['payable-soon' => 'Vadesi yarın dolan tedarikçi faturaları', 'payable-late' => 'Vadesi geçen tedarikçi faturaları',
            'receivable-soon' => 'Vadesi gelen alacaklar (senet, çek, ileri tarihli ödeme)', 'receivable-late' => 'Vadesi geçen alacaklar'];
        $lines = [($clinic !== '' ? $clinic.' · ' : '').'Vade hatırlatması · '.(new \DateTimeImmutable('@'.$now))->setTimezone(self::tz())->format('d.m.Y H:i'), ''];
        $sumPay = 0; $sumRec = 0;
        foreach ($groups as $k => $list) {
            if (!$list) continue;
            $lines[] = '══ '.$title[$k].' ('.count($list).') ══';
            foreach ($list as $r) {
                $open = (int)$r['amount_cents'] - (int)$r['paid_cents'];
                if ($r['side'] === 'payable') $sumPay += $open; else $sumRec += $open;
                $when = (new \DateTimeImmutable($r['due_date']))->format('d.m.Y').' '.$r['due_time'];
                $what = $r['side'] === 'payable' ? $r['party_name'].' · Fatura no '.$r['doc_no'] : $r['party_name'].' · '.$r['kind'].($r['doc_no'] !== '' ? ' no '.$r['doc_no'] : '').((int)$r['seq_total'] > 1 ? ' ('.$r['seq'].'/'.$r['seq_total'].'. taksit)' : '').($r['bank'] !== '' ? ' · '.$r['bank'] : '');
                $lines[] = '• '.$what;
                $lines[] = '   Vade: '.$when.' · Kalan: '.self::tl($open);
                $lines[] = '   Aç: '.$base.'/clinic#'.($r['side'] === 'payable' ? 'giderler/fatura/' : 'alacaklar/').$r['id'];
            }
            $lines[] = '';
        }
        $lines[] = 'Tüm vadeler: '.$base.'/clinic#giderler/vadesi-yaklasanlar · '.$base.'/clinic#alacaklar';
        $lines[] = 'Bu e-postayı Ayarlar › Bildirimler › E-posta ayarları › "Vadesi gelen faturalar ve alacaklar" bölümünden kapatabilirsiniz: '.$base.'/clinic#bildirim-epostasi';
        $parts = [];
        if ($sumPay > 0) $parts[] = 'ödenecek '.self::tl($sumPay);
        if ($sumRec > 0) $parts[] = 'tahsil edilecek '.self::tl($sumRec);
        return ['VetZimo — Vade hatırlatması'.($parts ? ' · '.implode(', ', $parts) : ''), implode("\n", $lines)];
    }
}
