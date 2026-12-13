<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Bayi Merkezi (yönetim paneli): tek bayi sayfasında ödemeler, ödeme bildirimleri, demo geçmişi ve yönetici notları.
 * Yalnız okuma + not ekleme/silme yapar; mevcut abonelik, ek paket ve üyelik işlemleri kendi uçlarında kalır.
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
            'lead' => $this->lead($id), 'notes' => $this->notes($id)];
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
        $q = $this->db->prepare('SELECT id,body,remind_on,done,actor,created_at FROM partner_note WHERE partner_id=? ORDER BY done ASC, created_at DESC, id DESC LIMIT 200');
        $q->execute([self::validId($id)]);
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'done' => (int)$r['done'] === 1, 'created_at' => (int)$r['created_at']] + $r, $q->fetchAll(PDO::FETCH_ASSOC));
    }

    public function note(object $body, string $actor, int $now): array
    {
        self::ensure($this->db);
        $id = self::validId($body->partnerId ?? null);
        $op = (string)($body->op ?? 'add');
        if ($op === 'add') {
            $this->partner($id);
            $text = is_string($body->body ?? null) ? trim($body->body) : '';
            if ($text === '' || mb_strlen($text) > self::NOTE_LENGTH) throw new RuntimeException('Not 1-'.self::NOTE_LENGTH.' karakter olmalı.', 422);
            $remind = $body->remindOn ?? null;
            if ($remind === '' ) $remind = null;
            if ($remind !== null && (!is_string($remind) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $remind) || !checkdate((int)substr($remind, 5, 2), (int)substr($remind, 8, 2), (int)substr($remind, 0, 4)))) {
                throw new RuntimeException('Hatırlatma tarihi geçersiz.', 422);
            }
            $c = $this->db->prepare('SELECT COUNT(*) FROM partner_note WHERE partner_id=?');
            $c->execute([$id]);
            if ((int)$c->fetchColumn() >= self::NOTE_LIMIT) throw new RuntimeException('Bu bayi için not sınırına ulaşıldı; eski notları silin.', 422);
            $this->db->prepare('INSERT INTO partner_note(partner_id,body,remind_on,actor,created_at) VALUES (?,?,?,?,?)')
                ->execute([$id, $text, $remind, mb_substr($actor, 0, 160), $now]);
        } elseif ($op === 'done' || $op === 'undo' || $op === 'delete') {
            $noteId = $body->noteId ?? null;
            if (!is_int($noteId) || $noteId < 1) throw new RuntimeException('Not seçin.', 422);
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
