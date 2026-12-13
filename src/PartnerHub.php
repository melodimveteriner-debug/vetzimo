<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Bayi Merkezi (yönetim paneli): tek bayi sayfasında ödemeler, ödeme bildirimleri, demo geçmişi ve yönetici notları.
 * Yalnız okuma + not ekleme/düzeltme/silme yapar; mevcut abonelik, ek paket ve üyelik işlemleri kendi uçlarında kalır.
 * partner_note tablosu partner_id sütunu taşıdığı için bayi tamamen silinirken PartnerLifecycle tarafından otomatik temizlenir.
 */
final class PartnerHub
{
    public const NOTE_LENGTH = 2000;
    public const NOTE_LIMIT = 500;

    public function __construct(private readonly PDO $db) {}

    public static function ensure(PDO $db): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $db->exec("CREATE TABLE IF NOT EXISTS partner_note (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            partner_id VARCHAR(80) NOT NULL, body TEXT NOT NULL, remind_on DATE NULL, done TINYINT(1) NOT NULL DEFAULT 0,
            actor VARCHAR(160) NOT NULL DEFAULT '', created_at INT UNSIGNED NOT NULL,
            KEY partner_note_partner (partner_id, created_at), KEY partner_note_remind (remind_on, done))
            ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Özel not (girişte dikkat çekici uyarı) ve düzenleme bilgisi; eski kurulumlara bir kez eklenir.
        $cols = array_column($db->query('SHOW COLUMNS FROM partner_note')->fetchAll(PDO::FETCH_ASSOC), 'Field');
        if (!in_array('pinned', $cols, true)) $db->exec('ALTER TABLE partner_note ADD COLUMN IF NOT EXISTS pinned TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS updated_at INT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS editor VARCHAR(160) NOT NULL DEFAULT \'\'');
    }

    public static function day(int $now): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
    }

    public static function validId(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $id)) throw new RuntimeException('Bayi seçin.', 422);
        return $id;
    }

    private function partner(string $id): array
    {
        $q = $this->db->prepare('SELECT id,name,code,email,phone,active FROM partner_account WHERE id=?');
        $q->execute([$id]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new RuntimeException('Bayi bulunamadı.', 404);
        return $p;
    }

    public function hub(string $id, int $now): array
    {
        $id = self::validId($id);
        self::ensure($this->db);
        $partner = $this->partner($id);
        $today = self::day($now);

        $q = $this->db->prepare('SELECT id,plan_id,plan_name,period,amount,method,status,reference,instruction,starts_on,ends_on,created_at,paid_at FROM saas_order WHERE partner_id=? ORDER BY created_at DESC LIMIT 100');
        $q->execute([$id]);
        $orders = array_map(static fn(array $r): array => ['amount' => (int)$r['amount'], 'created_at' => (int)$r['created_at'],
            'paid_at' => $r['paid_at'] === null ? null : (int)$r['paid_at'], 'instruction' => SaasPayment::visible((string)$r['instruction'])] + $r, $q->fetchAll(PDO::FETCH_ASSOC));

        // Havale / elden ödeme bildirimleri (Yönetim › Ödemeler): bayiye ait olanlar.
        $q = $this->db->prepare("SELECT id,payload,updated_at FROM center_management WHERE kind='payments' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.partner'))=? ORDER BY updated_at DESC,id LIMIT 100");
        $q->execute([$id]);
        $notices = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $data = json_decode((string)$row['payload'], true) ?: [];
            $notices[] = ['id' => $row['id'], 'updated' => $row['updated_at']] + array_intersect_key($data, array_flip(['reference', 'amount', 'note', 'plan', 'starts_on', 'ends_on']));
        }

        // Bugün geçerli dönem; yoksa en son dönem (süresi bitmiş ya da ileri tarihli).
        $q = $this->db->prepare('SELECT plan_id,plan_name,kind,starts_on,ends_on FROM clinic_subscription WHERE partner_id=? ORDER BY (starts_on<=? AND ends_on>=?) DESC,ends_on DESC,id DESC LIMIT 1');
        $q->execute([$id, $today, $today]);
        $current = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $daysLeft = null;
        if ($current) $daysLeft = (int)floor((strtotime($current['ends_on'].' 00:00:00 UTC') - strtotime($today.' 00:00:00 UTC')) / 86400);

        $counts = ['branches' => 0, 'team' => 0, 'customers' => 0, 'pending' => 0];
        $q = $this->db->prepare("SELECT SUM(role IN ('dealer','branch','staff') AND status<>'revoked') team, SUM(role='customer' AND status<>'revoked') customers, SUM(status='pending') pending FROM identity_membership WHERE partner_id=?");
        $q->execute([$id]);
        $m = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $counts['team'] = (int)($m['team'] ?? 0);
        $counts['customers'] = (int)($m['customers'] ?? 0);
        $counts['pending'] = (int)($m['pending'] ?? 0);
        $counts['branches'] = count((new WorkspaceRepository($this->db))->branches('partner:'.$id));

        $paid = 0; $open = 0;
        foreach ($orders as $o) {
            if ($o['status'] === 'paid') $paid += $o['amount'];
            elseif (in_array($o['status'], ['pending', 'review'], true)) $open++;
        }

        return ['partner' => $partner, 'current' => $current, 'daysLeft' => $daysLeft, 'counts' => $counts,
            'orders' => $orders, 'notices' => $notices, 'paidTotal' => $paid, 'openOrders' => $open,
            'lead' => $this->lead($id), 'notes' => $this->notes($id), 'support' => $this->supportCounts($id)];
    }

    /** Destek talebi sayıları (sekme rozeti için). */
    private function supportCounts(string $id): array
    {
        $q = $this->db->prepare("SELECT COUNT(*) total, COALESCE(SUM(status='Açık'),0) open FROM clinic_support WHERE partner_id=?");
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['total' => (int)($r['total'] ?? 0), 'open' => (int)($r['open'] ?? 0)];
    }

    /** Bayinin tüm destek talepleri (son yanıt, yanıt sayısı). */
    public function support(string $id): array
    {
        $id = self::validId($id);
        $this->partner($id);
        $q = $this->db->prepare("SELECT s.id,s.subject,s.branch_name,s.department,s.urgency,s.status,s.updated_at,
            (SELECT COUNT(*) FROM clinic_support_reply r WHERE r.ticket_id=s.id) replies,
            (SELECT MAX(r.created_at) FROM clinic_support_reply r WHERE r.ticket_id=s.id) last_reply_at,
            (SELECT r.side FROM clinic_support_reply r WHERE r.ticket_id=s.id ORDER BY r.id DESC LIMIT 1) last_side
            FROM clinic_support s WHERE s.partner_id=? ORDER BY s.updated_at DESC LIMIT 300");
        $q->execute([$id]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['replies'] = (int)$r['replies'];
        return ['tickets' => $rows] + $this->supportCounts($id);
    }

    /** Tek talebin yazışması (yalnız bu bayiye aitse). */
    public function ticket(string $id, mixed $ticket): array
    {
        $id = self::validId($id);
        if (!is_string($ticket) || !preg_match('/\A[a-f0-9]{32}\z/', $ticket)) throw new RuntimeException('Talep seçin.', 422);
        $q = $this->db->prepare('SELECT id,subject,branch_name,department,urgency,status,updated_at FROM clinic_support WHERE id=? AND partner_id=?');
        $q->execute([$ticket, $id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Talep bulunamadı.', 404);
        $q = $this->db->prepare('SELECT author,side,body,created_at FROM clinic_support_reply WHERE ticket_id=? ORDER BY id LIMIT 500');
        $q->execute([$ticket]);
        return ['ticket' => $row, 'replies' => $q->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** Aldığı paketler: abonelik dönemleri, ek paket yüklemeleri ve ödenmiş siparişler. */
    public function packages(string $id, int $now): array
    {
        $id = self::validId($id);
        $this->partner($id);
        $today = self::day($now);
        $q = $this->db->prepare('SELECT id,plan_id,plan_name,kind,starts_on,ends_on FROM clinic_subscription WHERE partner_id=? ORDER BY starts_on DESC,id DESC LIMIT 200');
        $q->execute([$id]);
        $terms = array_map(static function (array $r) use ($today): array {
            $r['state'] = $r['starts_on'] > $today ? 'next' : ($r['ends_on'] < $today ? 'past' : 'current');
            $r['days'] = (int)round((strtotime($r['ends_on'].' UTC') - strtotime($r['starts_on'].' UTC')) / 86400) + 1;
            return $r;
        }, $q->fetchAll(PDO::FETCH_ASSOC));
        $addons = [];
        try {
            $q = $this->db->prepare("SELECT kind,delta,reason,actor,created_at FROM clinic_addon_ledger WHERE partner_id=? AND ref NOT LIKE 'use:%' ORDER BY created_at DESC,id DESC LIMIT 200");
            $q->execute([$id]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $addons[] = ['kind' => $r['kind'], 'label' => AddonPackages::KINDS[$r['kind']][0] ?? $r['kind'],
                'delta' => (int)$r['delta'], 'reason' => $r['reason'], 'actor' => $r['actor'], 'created_at' => (int)$r['created_at']];
        } catch (\PDOException) {}
        $q = $this->db->prepare("SELECT plan_name,period,amount,method,paid_at,starts_on,ends_on FROM saas_order WHERE partner_id=? AND status='paid' ORDER BY paid_at DESC LIMIT 200");
        $q->execute([$id]);
        $paid = array_map(static fn(array $r): array => ['amount' => (int)$r['amount'], 'paid_at' => $r['paid_at'] === null ? null : (int)$r['paid_at']] + $r, $q->fetchAll(PDO::FETCH_ASSOC));
        return ['terms' => $terms, 'addons' => $addons, 'paid' => $paid];
    }

    /**
     * Son işlemler: klinikte yapılan işlemler (kayıt silme, imza, üyelik…), günlük kayıt yoğunluğu,
     * merkezin bu bayi için yaptıkları, ödemeler, destek yanıtları ve finans hareketleri; en yeni üstte.
     */
    public function activity(string $id, int $now): array
    {
        $id = self::validId($id);
        $this->partner($id);
        $out = [];
        $since = date('Y-m-d H:i:s', $now - 90 * 86400);
        $q = $this->db->prepare("SELECT a.action,a.created_at,COALESCE(MAX(m.name),'') who FROM clinic_audit a LEFT JOIN identity_membership m ON m.account_id=a.account_id AND m.partner_id=a.partner_id
            WHERE a.partner_id=? AND a.created_at>=? AND a.action<>'workspace.saved' GROUP BY a.id ORDER BY a.created_at DESC LIMIT 120");
        $q->execute([$id, $since]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['at' => strtotime($r['created_at']), 'kind' => 'clinic', 'title' => self::actionLabel($r['action']), 'who' => $r['who']];
        $q = $this->db->prepare("SELECT DATE(created_at) d,COUNT(*) n,MAX(created_at) last FROM clinic_audit WHERE partner_id=? AND created_at>=? AND action='workspace.saved' GROUP BY DATE(created_at) ORDER BY d DESC LIMIT 30");
        $q->execute([$id, date('Y-m-d H:i:s', $now - 30 * 86400)]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['at' => strtotime($r['last']), 'kind' => 'usage', 'title' => 'Klinikte '.number_format((int)$r['n'], 0, ',', '.').' kayıt güncellemesi', 'who' => ''];
        $q = $this->db->prepare("SELECT c.action,c.created_at,COALESCE(a.identifier,'') who FROM center_audit c LEFT JOIN identity_account a ON a.id=c.account_id WHERE c.target_id=? ORDER BY c.id DESC LIMIT 60");
        $q->execute([$id]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['at' => strtotime($r['created_at']), 'kind' => 'center', 'title' => self::actionLabel($r['action']), 'who' => $r['who']];
        $q = $this->db->prepare('SELECT plan_name,amount,method,status,created_at,paid_at FROM saas_order WHERE partner_id=? ORDER BY created_at DESC LIMIT 40');
        $q->execute([$id]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['at' => (int)($r['paid_at'] ?: $r['created_at']), 'kind' => 'payment',
            'title' => $r['plan_name'].' · '.number_format((int)$r['amount'] / 100, 2, ',', '.').' ₺ · '.(['pending' => 'ödeme bekleniyor', 'review' => 'havale kontrolü', 'paid' => 'ödendi', 'failed' => 'başarısız', 'rejected' => 'reddedildi'][$r['status']] ?? $r['status']),
            'who' => $r['method'] === 'card' ? 'Kredi kartı' : 'EFT / Havale'];
        $q = $this->db->prepare('SELECT s.subject,r.side,r.author,r.created_at FROM clinic_support_reply r JOIN clinic_support s ON s.id=r.ticket_id WHERE s.partner_id=? ORDER BY r.id DESC LIMIT 40');
        $q->execute([$id]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['at' => strtotime((string)$r['created_at']) ?: 0, 'kind' => 'support', 'title' => ($r['side'] === 'Yönetim' ? 'Destek yanıtı: ' : 'Destek mesajı: ').$r['subject'], 'who' => $r['author']];
        $q = $this->db->prepare('SELECT source_type,amount_cents,UNIX_TIMESTAMP(created_at) t FROM finance_entry WHERE partner_id=? ORDER BY id DESC LIMIT 40');
        $q->execute([$id]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['at' => (int)$r['t'], 'kind' => 'finance', 'title' => (self::SOURCES[$r['source_type']] ?? $r['source_type']).' · '.number_format((int)$r['amount_cents'] / 100, 2, ',', '.').' ₺', 'who' => ''];
        usort($out, static fn($a, $b) => $b['at'] <=> $a['at']);
        return ['rows' => array_slice($out, 0, 200)];
    }

    public const SOURCES = ['sales' => 'Satışta alınan ödeme', 'collections' => 'Tahsilat', 'sales_void' => 'Satış iptali', 'collections_void' => 'Tahsilat iptali',
        'payments' => 'Tedarikçi ödemesi', 'payments_void' => 'Tedarikçi ödeme iptali', 'cash_adjust_income' => 'Kasa gelir düzeltmesi', 'cash_adjust_expense' => 'Kasa gider düzeltmesi',
        'expenses' => 'Gelir / gider kaydı', 'purchases' => 'Ürün alışı'];

    private static function actionLabel(string $action): string
    {
        static $map = ['sales.deleted' => 'Satış silindi', 'client.deleted' => 'Hasta sahibi silindi', 'patient.deleted' => 'Hasta silindi', 'clinicNotes.deleted' => 'Klinik notu silindi',
            'tasks.deleted' => 'Görev silindi', 'initialPayments.deleted' => 'Açılış ödemesi silindi', 'appointments.deleted' => 'Randevu silindi', 'collections.discounted' => 'Tahsilatta indirim',
            'followups.deleted' => 'Takip kaydı silindi', 'stays.deleted' => 'Yatış kaydı silindi', 'membership.activated' => 'Üyelik etkinleştirildi', 'agreement.signed' => 'Kullanım sözleşmesi imzalandı',
            'bridge.pair' => 'Bakanlık köprüsü eşleştirildi', 'addons.load' => 'Ek paket yüklendi', 'subscription.assigned' => 'Abonelik atandı', 'subscription.upgrade_trial' => 'Süreli üst paket denemesi',
            'partner.created' => 'Bayi oluşturuldu', 'web.package' => 'Web paketi güncellendi', 'web.site.edit' => 'Web sitesi düzenlendi', 'home_visit.package' => 'Evde hizmet paketi', 'status.updated' => 'Bayi durumu değişti'];
        return $map[$action] ?? $action;
    }

    // Gelir / gider sınıflandırması (Center::partnerFinance ile aynı kural).
    private const INCOME = "CASE WHEN (amount_cents>0 AND source_type NOT IN ('purchases','payments_void','cash_adjust_expense')) OR source_type IN ('sales_void','collections_void','cash_adjust_income') THEN amount_cents ELSE 0 END";
    private const EXPENSE = "CASE WHEN (amount_cents<0 AND source_type NOT IN ('sales_void','collections_void','cash_adjust_income')) OR source_type IN ('payments_void','cash_adjust_expense') THEN -amount_cents ELSE 0 END";

    private static function date(mixed $value): \DateTimeImmutable
    {
        $d = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('Europe/Istanbul')) : false;
        if (!$d || $d->format('Y-m-d') !== $value) throw new RuntimeException('Geçerli tarih aralığı girin.', 422);
        return $d;
    }

    /**
     * Gelir-gider-kârlılık: dönem (gün/hafta/ay/yıl/tümü/aralık), zaman serisi (gün/hafta/ay/yıl kırılımı),
     * önceki eşit dönemle karşılaştırma, hareket türü ve şube dağılımı, tahsilat ve ödeme listeleri.
     */
    public function finance(string $id, array $f, int $now): array
    {
        $id = self::validId($id);
        $this->partner($id);
        $today = new \DateTimeImmutable(self::day($now), new \DateTimeZone('Europe/Istanbul'));
        $period = (string)($f['period'] ?? 'month');
        [$from, $to] = match ($period) {
            'day' => [$today, $today],
            'week' => [$today->modify('monday this week'), $today],
            'month' => [$today->modify('first day of this month'), $today],
            'year' => [$today->setDate((int)$today->format('Y'), 1, 1), $today],
            'all' => [null, null],
            'custom' => [self::date($f['from'] ?? null), self::date($f['to'] ?? null)],
            default => throw new RuntimeException('Geçerli dönem seçin.', 422),
        };
        if ($from && $from > $to) throw new RuntimeException('Başlangıç bitişten sonra olamaz.', 422);
        if ($from && $from->diff($to)->days > 3700) throw new RuntimeException('En fazla 10 yıllık aralık seçin.', 422);
        if (!$from) {
            $q = $this->db->prepare('SELECT MIN(entry_date) a,MAX(entry_date) b FROM finance_entry WHERE partner_id=?');
            $q->execute([$id]);
            $span = $q->fetch(PDO::FETCH_ASSOC) ?: [];
            $from = $span['a'] ? new \DateTimeImmutable($span['a']) : $today;
            $to = $span['b'] && $span['b'] > $today->format('Y-m-d') ? new \DateTimeImmutable($span['b']) : $today;
        }
        $days = $from->diff($to)->days + 1;
        $group = (string)($f['group'] ?? '');
        if (!in_array($group, ['day', 'week', 'month', 'year'], true)) $group = $days <= 62 ? 'day' : ($days <= 1100 ? 'month' : 'year');
        if ($group === 'day' && $days > 400) $group = 'month';
        $bucket = ['day' => "DATE_FORMAT(entry_date,'%Y-%m-%d')", 'week' => "DATE_FORMAT(DATE_SUB(entry_date,INTERVAL WEEKDAY(entry_date) DAY),'%Y-%m-%d')",
            'month' => "DATE_FORMAT(entry_date,'%Y-%m')", 'year' => "DATE_FORMAT(entry_date,'%Y')"][$group];
        $args = [$id, $from->format('Y-m-d'), $to->format('Y-m-d')];
        $where = 'partner_id=? AND entry_date BETWEEN ? AND ?';
        $sum = function (string $a, string $b) use ($id): array {
            $q = $this->db->prepare('SELECT COALESCE(SUM('.self::INCOME.'),0) income,COALESCE(SUM('.self::EXPENSE.'),0) expense,COUNT(*) n FROM finance_entry WHERE partner_id=? AND entry_date BETWEEN ? AND ?');
            $q->execute([$id, $a, $b]);
            $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
            return ['income' => (int)$r['income'], 'expense' => (int)$r['expense'], 'net' => (int)$r['income'] - (int)$r['expense'], 'count' => (int)$r['n']];
        };
        $totals = $sum($args[1], $args[2]);
        $totals['margin'] = $totals['income'] > 0 ? round($totals['net'] * 100 / $totals['income'], 1) : null;
        $previous = $period === 'all' ? null : $sum($from->modify('-'.$days.' days')->format('Y-m-d'), $from->modify('-1 day')->format('Y-m-d'));
        $q = $this->db->prepare("SELECT $bucket k,COALESCE(SUM(".self::INCOME."),0) income,COALESCE(SUM(".self::EXPENSE."),0) expense FROM finance_entry WHERE $where GROUP BY k ORDER BY k");
        $q->execute($args);
        $found = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $found[$r['k']] = ['income' => (int)$r['income'], 'expense' => (int)$r['expense']];
        // Boş günler/aylar da sıfır olarak gelir (grafikte boşluk kalmaz).
        $series = [];
        $cursor = match ($group) { 'week' => $from->modify('monday this week'), 'month' => $from->modify('first day of this month'), 'year' => $from->setDate((int)$from->format('Y'), 1, 1), default => $from };
        $step = ['day' => '+1 day', 'week' => '+1 week', 'month' => '+1 month', 'year' => '+1 year'][$group];
        $fmt = ['day' => 'Y-m-d', 'week' => 'Y-m-d', 'month' => 'Y-m', 'year' => 'Y'][$group];
        for ($i = 0; $cursor <= $to && $i < 500; $i++, $cursor = $cursor->modify($step)) {
            $k = $cursor->format($fmt);
            $series[] = ['key' => $k] + ($found[$k] ?? ['income' => 0, 'expense' => 0]);
        }
        $q = $this->db->prepare("SELECT source_type type,COALESCE(SUM(".self::INCOME."),0) income,COALESCE(SUM(".self::EXPENSE."),0) expense,COUNT(*) n FROM finance_entry WHERE $where GROUP BY source_type ORDER BY SUM(ABS(amount_cents)) DESC");
        $q->execute($args);
        $sources = array_map(static fn(array $r): array => ['type' => $r['type'], 'label' => self::SOURCES[$r['type']] ?? $r['type'], 'income' => (int)$r['income'], 'expense' => (int)$r['expense'], 'count' => (int)$r['n']], $q->fetchAll(PDO::FETCH_ASSOC));
        $q = $this->db->prepare("SELECT branch_id branch,COALESCE(SUM(".self::INCOME."),0) income,COALESCE(SUM(".self::EXPENSE."),0) expense FROM finance_entry WHERE $where GROUP BY branch_id ORDER BY SUM(".self::INCOME.") DESC");
        $q->execute($args);
        $branches = array_map(static fn(array $r): array => ['branch' => $r['branch'], 'income' => (int)$r['income'], 'expense' => (int)$r['expense']], $q->fetchAll(PDO::FETCH_ASSOC));
        $q = $this->db->prepare("SELECT entry_date,source_type,amount_cents,branch_id,UNIX_TIMESTAMP(created_at) created FROM finance_entry WHERE $where ORDER BY entry_date DESC,id DESC LIMIT 500");
        $q->execute($args);
        $entries = array_map(static fn(array $r): array => ['amount_cents' => (int)$r['amount_cents'], 'created' => (int)$r['created']] + $r, $q->fetchAll(PDO::FETCH_ASSOC));
        return ['period' => $period, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'group' => $group, 'days' => $days,
            'totals' => $totals, 'previous' => $previous, 'series' => $series, 'sources' => $sources, 'branches' => $branches, 'entries' => $entries];
    }

    /** Bayi demo başvurusundan açıldıysa başvuru ve değerlendirme geçmişi. */
    private function lead(string $id): ?array
    {
        $q = $this->db->prepare('SELECT lead_id FROM clinic_lead_review WHERE trial_partner=? ORDER BY id DESC LIMIT 1');
        $q->execute([$id]);
        $leadId = $q->fetchColumn();
        if (!is_string($leadId) || $leadId === '') return null;
        $q = $this->db->prepare('SELECT id,kind,name,clinic,email,phone,message,current_program,plan_id,billing,stage,created_at FROM clinic_lead WHERE id=?');
        $q->execute([$leadId]);
        $lead = $q->fetch(PDO::FETCH_ASSOC);
        if (!$lead) return null;
        $h = $this->db->prepare('SELECT actor,stage,note,created_at FROM clinic_lead_review WHERE lead_id=? ORDER BY id DESC LIMIT 50');
        $h->execute([$leadId]);
        return ['lead' => $lead, 'history' => $h->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function notes(string $id): array
    {
        self::ensure($this->db);
        $q = $this->db->prepare('SELECT id,body,remind_on,done,pinned,actor,editor,created_at,updated_at FROM partner_note WHERE partner_id=? ORDER BY pinned DESC, done ASC, created_at DESC, id DESC LIMIT 200');
        $q->execute([self::validId($id)]);
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'done' => (int)$r['done'] === 1, 'pinned' => (int)$r['pinned'] === 1,
            'created_at' => (int)$r['created_at'], 'updated_at' => $r['updated_at'] === null ? null : (int)$r['updated_at']] + $r, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    public function note(object $body, string $actor, int $now): array
    {
        self::ensure($this->db);
        $id = self::validId($body->partnerId ?? null);
        $op = (string)($body->op ?? 'add');
        $text = static function (object $body): string {
            $text = is_string($body->body ?? null) ? trim($body->body) : '';
            if ($text === '' || mb_strlen($text) > self::NOTE_LENGTH) throw new RuntimeException('Not 1-'.self::NOTE_LENGTH.' karakter olmalı.', 422);
            return $text;
        };
        $remindOn = static function (object $body): ?string {
            $remind = $body->remindOn ?? null;
            if ($remind === '') $remind = null;
            if ($remind !== null && (!is_string($remind) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $remind) || !checkdate((int)substr($remind, 5, 2), (int)substr($remind, 8, 2), (int)substr($remind, 0, 4)))) {
                throw new RuntimeException('Hatırlatma tarihi geçersiz.', 422);
            }
            return $remind;
        };
        $noteId = static function (object $body): int {
            $noteId = $body->noteId ?? null;
            if (!is_int($noteId) || $noteId < 1) throw new RuntimeException('Not seçin.', 422);
            return $noteId;
        };
        if ($op === 'add') {
            $this->partner($id);
            $note = $text($body);
            $remind = $remindOn($body);
            $c = $this->db->prepare('SELECT COUNT(*) FROM partner_note WHERE partner_id=?');
            $c->execute([$id]);
            if ((int)$c->fetchColumn() >= self::NOTE_LIMIT) throw new RuntimeException('Bu bayi için not sınırına ulaşıldı; eski notları silin.', 422);
            $this->db->prepare('INSERT INTO partner_note(partner_id,body,remind_on,pinned,actor,created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$id, $note, $remind, !empty($body->pinned) ? 1 : 0, mb_substr($actor, 0, 160), $now]);
        } elseif ($op === 'edit') {
            $q = $this->db->prepare('UPDATE partner_note SET body=?,remind_on=?,pinned=?,updated_at=?,editor=? WHERE id=? AND partner_id=?');
            $q->execute([$text($body), $remindOn($body), !empty($body->pinned) ? 1 : 0, $now, mb_substr($actor, 0, 160), $noteId($body), $id]);
            if ($q->rowCount() === 0) {
                $e = $this->db->prepare('SELECT 1 FROM partner_note WHERE id=? AND partner_id=?');
                $e->execute([$body->noteId, $id]);
                if (!$e->fetchColumn()) throw new RuntimeException('Not bulunamadı.', 404);
            }
        } elseif ($op === 'pin' || $op === 'unpin') {
            $q = $this->db->prepare('UPDATE partner_note SET pinned='.($op === 'pin' ? 1 : 0).' WHERE id=? AND partner_id=?');
            $q->execute([$noteId($body), $id]);
        } elseif ($op === 'done' || $op === 'undo' || $op === 'delete') {
            $noteId = $noteId($body);
            // Bayi kimliği de koşulda: başka bayinin notu bu uçtan değiştirilemez.
            $q = $op === 'delete'
                ? $this->db->prepare('DELETE FROM partner_note WHERE id=? AND partner_id=?')
                : $this->db->prepare('UPDATE partner_note SET done='.($op === 'done' ? 1 : 0).' WHERE id=? AND partner_id=?');
            $q->execute([$noteId, $id]);
            if ($q->rowCount() === 0 && $op === 'delete') throw new RuntimeException('Not bulunamadı.', 404);
        } else {
            throw new RuntimeException('Geçersiz işlem.', 422);
        }
        return ['notes' => $this->notes($id)];
    }

    /** Bugün veya önceden hatırlatması gelen açık notlar (Genel Bakış / bayi listesi uyarısı için). */
    public function dueNotes(int $now, int $limit = 20): array
    {
        self::ensure($this->db);
        $q = $this->db->prepare('SELECT n.id,n.partner_id,n.body,n.remind_on,p.name FROM partner_note n JOIN partner_account p ON p.id=n.partner_id WHERE n.done=0 AND n.remind_on IS NOT NULL AND n.remind_on<=? ORDER BY n.remind_on,n.id LIMIT '.max(1, min(100, $limit)));
        $q->execute([self::day($now)]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
