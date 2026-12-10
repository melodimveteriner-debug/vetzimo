<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;

/**
 * Sahipsiz hayvan numarası.
 *
 * Sahipsiz (kayıtlı olmayan) hayvanlara bayi içinde benzersiz, artan bir numara verilir ve adın başına
 * "S-001 · " biçiminde eklenir. Aynı adla ("Sahipsiz Kedi") açılan kayıtlar böylece birbirinden ayrılır.
 * Numara bir kez verilir, değişmez; ad düzenlense de önek korunur.
 */
final class StrayNumber
{
    private const PREFIX = '/\AS-\d+ · /u';

    public static function isStray(object $row): bool
    {
        return ($row->stray ?? '') === 'Evet';
    }

    public static function label(int $no): string
    {
        return sprintf('S-%03d', $no);
    }

    /** Ad önekini numarayla eşitler (eski önek varsa değiştirir). */
    public static function prefix(object $row): void
    {
        $no = (int)($row->strayNo ?? 0);
        if ($no < 1) return;
        $base = trim((string)preg_replace(self::PREFIX, '', (string)($row->name ?? '')));
        $row->name = self::label($no) . ' · ' . ($base !== '' ? $base : 'Sahipsiz');
    }

    /** Veritabanındaki (arşiv dahil) en büyük numara. */
    public static function highest(PDO $db, string $workspace): int
    {
        try {
            $set = $db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
            $set->execute([$workspace]);
            $setId = $set->fetchColumn();
            if ($setId === false) return 0;
            $max = $db->prepare("SELECT MAX(CAST(JSON_UNQUOTE(JSON_EXTRACT(record_data,'$.strayNo')) AS UNSIGNED))
                FROM clinic_record WHERE set_id=? AND collection='patients' AND JSON_EXTRACT(record_data,'$.strayNo') IS NOT NULL");
            $max->execute([$setId]);
            return (int)$max->fetchColumn();
        } catch (\PDOException) {
            return 0;
        }
    }

    /**
     * Kayıt sırasında: değişen sahipsiz hastalara numara verir / öneki korur.
     * @param array<string,object> $changed değişen hasta satırları
     * @param array<string,object> $prior   önceki sürümleri
     * @param iterable<object>     $all     bellekteki tüm hasta satırları (numara çakışmasın diye)
     */
    public static function seal(PDO $db, string $workspace, array $changed, array $prior, iterable $all): void
    {
        $next = null;
        foreach ($changed as $id => $row) {
            if (!self::isStray($row)) continue;
            $old = (int)(($prior[$id] ?? null)->strayNo ?? 0);
            if ($old > 0) $row->strayNo = (string)$old;
            if ((int)($row->strayNo ?? 0) < 1) {
                if ($next === null) {
                    $next = self::highest($db, $workspace);
                    foreach ($all as $other) $next = max($next, (int)($other->strayNo ?? 0));
                }
                $row->strayNo = (string)(++$next);
            }
            self::prefix($row);
        }
    }

    /** Eski sahipsiz kayıtları (numarasız olanlar) kayıt tarihine göre numaralar. Değişen satır sayısını döner. */
    public static function backfill(PDO $db, string $workspace, object $state): int
    {
        $todo = [];
        $next = self::highest($db, $workspace);
        foreach ($state->patients ?? [] as $row) {
            if (!is_object($row) || !self::isStray($row)) continue;
            $next = max($next, (int)($row->strayNo ?? 0));
            if ((int)($row->strayNo ?? 0) < 1) $todo[] = $row;
        }
        usort($todo, fn($a, $b) => [(string)($a->registered ?? ''), (string)$a->id] <=> [(string)($b->registered ?? ''), (string)$b->id]);
        foreach ($todo as $row) {
            $row->strayNo = (string)(++$next);
            self::prefix($row);
        }
        return count($todo);
    }
}
