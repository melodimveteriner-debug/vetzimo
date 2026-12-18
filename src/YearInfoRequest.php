<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Yıl Özeti › "Yenilikler hakkında bilgi almak için tıklayın".
 * Bayi kullanıcısının talebi merkez paneline düşer (bayi adı, kullanıcı, bayinin kayıtlı telefonu, IP, tarih-saat) ve
 * merkez sahibine + bayi departmanına zil / e-posta / (açıksa) SMS ile bildirilir; merkez arayıp "Arandı" işaretler.
 * Aynı kullanıcı aynı gün ikinci kez tıklarsa yeni kayıt açılmaz (benzersiz anahtar; eşzamanlı tıklamalarda da tek kayıt).
 */
final class YearInfoRequest
{
    public const STATUSES = ['new' => 'Yeni', 'called' => 'Arandı', 'closed' => 'Kapandı'];

    public function __construct(private readonly PDO $db, private readonly string $key = '') {}

    public function ensure(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS year_info_request (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            partner_id CHAR(32) NOT NULL, account_id VARCHAR(64) NOT NULL DEFAULT '', day INT UNSIGNED NOT NULL,
            year SMALLINT UNSIGNED NOT NULL, segment VARCHAR(8) NOT NULL DEFAULT 'pet',
            dealer_name VARCHAR(160) NOT NULL DEFAULT '', user_name VARCHAR(160) NOT NULL DEFAULT '', username VARCHAR(160) NOT NULL DEFAULT '',
            role VARCHAR(12) NOT NULL DEFAULT '', dealer_phone VARCHAR(40) NOT NULL DEFAULT '', ip VARCHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(10) NOT NULL DEFAULT 'new', note VARCHAR(500) NOT NULL DEFAULT '',
            created_at INT UNSIGNED NOT NULL, called_at INT UNSIGNED NOT NULL DEFAULT 0, called_by VARCHAR(120) NOT NULL DEFAULT '',
            UNIQUE KEY one_a_day (partner_id, account_id, day), KEY by_status (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** Klinik kullanıcısının talebi. @return array{ok:bool,already:bool,id:int} */
    public function request(array $actor, int $year, string $segment, string $ip, int $now): array
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true)) throw new RuntimeException('Bu işlem için klinik hesabı gerekir.', 403);
        if ($year < 2024 || $year > 2100) throw new RuntimeException('Yıl geçersiz.', 422);
        $segment = $segment === 'lv' ? 'lv' : 'pet';
        $this->ensure();
        $p = (string)$actor['partner_id'];
        $partner = $this->db->prepare('SELECT name, phone FROM partner_account WHERE id=?');
        $partner->execute([$p]);
        $row = $partner->fetch(PDO::FETCH_ASSOC) ?: ['name' => (string)($actor['partner_name'] ?? ''), 'phone' => ''];
        $tz = new \DateTimeZone('Europe/Istanbul');
        $day = (int)(new \DateTimeImmutable('@'.$now))->setTimezone($tz)->format('Ymd');
        $vals = [$p, (string)($actor['account_id'] ?? ''), $day, $year, $segment,
            mb_substr((string)$row['name'], 0, 160), mb_substr((string)($actor['name'] ?? ''), 0, 160), mb_substr((string)($actor['identifier'] ?? ''), 0, 160),
            (string)$actor['role'], mb_substr((string)($row['phone'] ?? ''), 0, 40), mb_substr($ip, 0, 64), $now];
        $ins = $this->db->prepare('INSERT IGNORE INTO year_info_request (partner_id,account_id,day,year,segment,dealer_name,user_name,username,role,dealer_phone,ip,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $ins->execute($vals);
        if ($ins->rowCount() === 0) return ['ok' => true, 'already' => true, 'id' => 0];
        $id = (int)$this->db->lastInsertId();
        $when = (new \DateTimeImmutable('@'.$now))->setTimezone($tz)->format('d.m.Y H:i');
        $who = $vals[6] !== '' ? $vals[6] : $vals[7];
        $body = $vals[5].' bayisinden '.$who.' yeniliklerle ilgili bilgi almak istiyor. Bayi telefonu: '.($vals[9] !== '' ? $vals[9] : 'kayıtlı değil').'. '.$when.'.';
        $mail = "Yıl Özeti › Yenilikler hakkında bilgi talebi\n\nBayi: ".$vals[5]."\nKullanıcı: ".$who.($vals[7] !== '' && $vals[7] !== $who ? ' ('.$vals[7].')' : '').
            "\nBayi kayıtlı telefonu: ".($vals[9] !== '' ? $vals[9] : 'kayıtlı değil')."\nIP: ".($vals[10] !== '' ? $vals[10] : '—')."\nTarih ve saat: ".$when.
            "\nBölüm: ".($segment === 'lv' ? 'Büyükbaş' : 'Kedi-köpek')."\n\nArayarak bilgi verin; görüşmeden sonra yönetim panelinde \"Arandı\" olarak işaretleyin.";
        try {
            (new CenterContact($this->db, $this->key))->alert('Yenilikler için bilgi talebi', $body, '/yonetim?tab=bilgi-talepleri',
                'year-info:'.$id, $now, ['dealer'], 'system', 'VetZimo bilgi talebi: '.$vals[5].' ('.$who.') Tel: '.($vals[9] !== '' ? $vals[9] : '-'), $mail);
        } catch (\Throwable $e) { error_log('VetZimo year info alert: '.get_class($e)); }
        return ['ok' => true, 'already' => false, 'id' => $id];
    }

    /** Merkez listesi: en yeni üstte, durum süzgeci ve arama; sayfa başına 50. */
    public function list(string $status, string $q, int $page): array
    {
        $this->ensure();
        $w = []; $a = [];
        if (isset(self::STATUSES[$status])) { $w[] = 'status=?'; $a[] = $status; }
        $q = trim(mb_substr($q, 0, 80));
        if ($q !== '') { $w[] = '(dealer_name LIKE ? OR user_name LIKE ? OR username LIKE ? OR dealer_phone LIKE ?)'; $like = '%'.addcslashes($q, '%_\\').'%'; array_push($a, $like, $like, $like, $like); }
        $where = $w ? ' WHERE '.implode(' AND ', $w) : '';
        $page = max(1, $page); $size = 50;
        $c = $this->db->prepare('SELECT COUNT(*) FROM year_info_request'.$where); $c->execute($a);
        $s = $this->db->prepare('SELECT id,partner_id,year,segment,dealer_name,user_name,username,role,dealer_phone,ip,status,note,created_at,called_at,called_by FROM year_info_request'.$where.' ORDER BY created_at DESC, id DESC LIMIT '.$size.' OFFSET '.(($page - 1) * $size));
        $s->execute($a);
        $counts = [];
        foreach ($this->db->query('SELECT status, COUNT(*) n FROM year_info_request GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[$r['status']] = (int)$r['n'];
        return ['items' => $s->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$c->fetchColumn(), 'page' => $page, 'size' => $size, 'counts' => $counts, 'statuses' => self::STATUSES];
    }

    public function setStatus(int $id, string $status, string $note, string $by, int $now): void
    {
        if (!isset(self::STATUSES[$status])) throw new RuntimeException('Durum geçersiz.', 422);
        $this->ensure();
        $u = $this->db->prepare('UPDATE year_info_request SET status=?, note=?, called_at=IF(?=\'called\' AND called_at=0, ?, called_at), called_by=IF(?=\'called\', ?, called_by) WHERE id=?');
        $u->execute([$status, mb_substr($note, 0, 500), $status, $now, $status, mb_substr($by, 0, 120), $id]);
        if ($u->rowCount() === 0) {
            $e = $this->db->prepare('SELECT 1 FROM year_info_request WHERE id=?'); $e->execute([$id]);
            if (!$e->fetchColumn()) throw new RuntimeException('Talep bulunamadı.', 404);
        }
    }

    public function delete(int $id): void
    {
        $this->ensure();
        $this->db->prepare('DELETE FROM year_info_request WHERE id=?')->execute([$id]);
    }

    public function openCount(): int
    {
        try { return (int)$this->db->query("SELECT COUNT(*) FROM year_info_request WHERE status='new'")->fetchColumn(); } catch (\PDOException) { return 0; }
    }
}
