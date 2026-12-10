<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;

/**
 * Bölme (oda / kafes) çakışma koruması.
 *
 * İki kullanıcı aynı anda farklı hastaları aynı boş bölmeye yerleştirirse istemci tarafı
 * kontrol eski veriyle çalıştığından ikisini de kabul edebilir. Kayıt aynı işlemde
 * (çalışma alanı satırı kilitliyken) yazıldıktan sonra, değişen etkin konaklamaların
 * bölmesinde tarih aralığı çakışan başka etkin konaklama olup olmadığına veritabanından bakılır.
 */
final class StayRoomGuard
{
    private const ACTIVE = ['Yatışta', 'Planlandı'];

    public static function check(PDO $db, string $workspace, ?object $original, object $state): void
    {
        // Önceki durum verilmeyen kayıtlar (ör. sunucu tarafı silme) konaklama taşımaz; yalnız satır kaldırır.
        // Bu durumda tüm konaklamaları "değişmiş" saymak, eskiden kalma çift dolu bir bölme yüzünden her silmeyi reddediyordu.
        if ($original === null) return;
        $before = [];
        foreach (($original->stays ?? []) as $row) if (is_object($row) && isset($row->id)) $before[$row->id] = $row;
        $changed = [];
        foreach (($state->stays ?? []) as $row) {
            if (!is_object($row) || !self::active($row) || self::room($row) === '') continue;
            $old = $before[$row->id ?? ''] ?? null;
            if ($old && self::room($old) === self::room($row) && ($old->status ?? '') === ($row->status ?? '')
                && ($old->start ?? '') === ($row->start ?? '') && ($old->end ?? '') === ($row->end ?? '')
                && self::site($old) === self::site($row)) continue;
            $changed[] = $row;
        }
        if (!$changed || count($changed) > 200) return;
        $set = $db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $set->execute([$workspace]);
        $setId = $set->fetchColumn();
        if ($setId === false) return;
        $query = $db->prepare("SELECT record_id, record_data FROM clinic_record WHERE set_id=? AND collection='stays'
            AND LOWER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(record_data,'$.room'))))=?");
        foreach ($changed as $row) {
            $query->execute([$setId, self::room($row)]);
            foreach ($query->fetchAll(PDO::FETCH_NUM) as [$id, $json]) {
                if ($id === ($row->id ?? null)) continue;
                $other = json_decode((string)$json);
                if (!is_object($other) || !self::active($other) || self::site($other) !== self::site($row)) continue;
                if (self::overlaps($row, $other)) throw new \RuntimeException('Bu bölme az önce doldu; başka bir boş bölme seçin.', 422);
            }
        }
    }

    /** Ortak veri kullanan şubelerde kaydın fiziksel şubesi atBranch alanındadır. */
    private static function site(object $row): string
    {
        $at = $row->atBranch ?? '';
        if (is_string($at) && $at !== '') return $at;
        $site = $row->site ?? '';
        return is_string($site) && $site !== '' ? $site : (string)($row->branch ?? '');
    }

    private static function active(object $row): bool
    {
        $status = $row->status ?? '';
        if (!in_array($status, self::ACTIVE, true)) return false;
        // Çıkış tarihi geçmiş planlı kayıt bölmeyi tutmaz (istemcideki çakışma kuralıyla aynı).
        $end = substr((string)($row->end ?? ''), 0, 10);
        return !($status === 'Planlandı' && $end !== '' && $end < (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d'));
    }

    private static function room(object $row): string
    {
        $room = is_string($row->room ?? null) ? $row->room : '';
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $room) ?? ''), 'UTF-8');
    }

    private static function overlaps(object $a, object $b): bool
    {
        $start = fn(object $r) => substr((string)($r->start ?? ''), 0, 16);
        $end = fn(object $r) => substr((string)($r->end ?? ''), 0, 16);
        if ($end($a) !== '' && $start($b) !== '' && $end($a) < $start($b)) return false;
        if ($end($b) !== '' && $start($a) !== '' && $end($b) < $start($a)) return false;
        return true;
    }
}
