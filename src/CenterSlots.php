<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;

/**
 * center_management satırlarının kimlik çakışmalarını onarır.
 * Eski sürümlerde PayTR ayarları bildirim ayarlarıyla (…0002), VetZimo SMS/WhatsApp ayarları grafik bulanıklığıyla (…0009)
 * aynı kimliği kullanıyordu; birinin kaydı diğerinin içeriğini eziyordu. Bu sınıf karışmış içeriği alan adlarına göre ayırıp
 * her ayarı kendi kimliğine taşır. Her istekte en fazla bir kez çalışır ve onarılmış veride hiçbir şey değiştirmez.
 */
final class CenterSlots
{
    public const PAYTR = '0000000000000000000000000000b001';
    public const SMS = '0000000000000000000000000000b002';
    public const TEBPOS = '0000000000000000000000000000b003'; // TEB sanal POS ayarları (yalnız TebPos yazar)
    private const NOTIFY_KEYS = ['host','port','username','sender','admin','recipient','phoneId','apiVersion','template','language',
        'smtpEnabled','waEnabled','password','token','hourlyLimit'];
    private const BLUR_KEYS = ['mobile','tablet','desktop'];
    private static bool $done = false;

    public static function repair(PDO $db): void
    {
        if (self::$done) return;
        self::$done = true;
        try {
            self::split($db, '00000000000000000000000000000002', 'notifications', self::NOTIFY_KEYS, 'host', self::PAYTR, 'paytr');
            self::split($db, '00000000000000000000000000000009', 'chart_blur', self::BLUR_KEYS, 'mobile', self::SMS, 'sms_provider');
        } catch (\PDOException $e) {
            self::$done = false;
            error_log('VetZimo slot repair: '.$e->getCode());
        }
    }

    /** Eski kimlikteki satırı sahibine ait alanlar ve taşınan modülün alanları olarak ayırır. */
    private static function split(PDO $db, string $id, string $ownerKind, array $ownerKeys, string $marker, string $newId, string $newKind): void
    {
        $q = $db->prepare('SELECT kind,payload FROM center_management WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return;
        $payload = json_decode((string)$row['payload'], true);
        if (!is_array($payload)) return;
        $own = array_intersect_key($payload, array_flip($ownerKeys));
        $moved = array_diff_key($payload, $own);
        // Temiz satır (yalnız sahibin alanları, doğru tür): dokunulmaz.
        if (!$moved && $row['kind'] === $ownerKind) return;
        $ownTx = !$db->inTransaction();
        if ($ownTx) $db->beginTransaction();
        try {
            // Taşınan modülün yeni kimliğinde kaydı zaten varsa (yeni sürümde kaydedilmiş) o korunur.
            if ($moved) $db->prepare('INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,?,?)')
                ->execute([$newId, $newKind, json_encode($moved, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            if (array_key_exists($marker, $own)) {
                $db->prepare('UPDATE center_management SET kind=?, payload=? WHERE id=?')
                    ->execute([$ownerKind, json_encode($own, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]);
            } else {
                $db->prepare('DELETE FROM center_management WHERE id=?')->execute([$id]);
            }
            if ($ownTx) $db->commit();
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
