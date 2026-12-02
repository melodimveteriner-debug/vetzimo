<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;

/**
 * Sunucu hatalarının kısa kaydı (paylaşımlı barındırmada PHP hata günlüğüne erişim olmadığında tanı için).
 * Son 30 hata merkez_management içinde tutulur; yalnız merkez yöneticisi Sistem Sağlığı sayfasında görür.
 * Kullanıcıya yalnız hata kodu (ref) döner; ayrıntı yanıtta yer almaz.
 */
final class ServerErrors
{
    private const ID = '0000000000000000000000000000c003';
    private const KEEP = 30;

    public static function record(?PDO $db, \Throwable $e, string $path): string
    {
        $ref = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        if (!$db) return $ref;
        try {
            if ($db->inTransaction()) $db->rollBack();
            $q = $db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='server_errors'");
            $q->execute([self::ID]);
            $list = json_decode((string)$q->fetchColumn(), true) ?: [];
            array_unshift($list, ['ref' => $ref, 'at' => time(), 'path' => mb_substr(preg_replace('~[?#].*~', '', $path) ?? '', 0, 120),
                'type' => get_class($e), 'message' => mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '', 0, 300),
                'where' => basename($e->getFile()).':'.$e->getLine(), 'php' => PHP_VERSION]);
            $list = array_slice($list, 0, self::KEEP);
            $db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'server_errors',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
                ->execute([self::ID, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
        } catch (\Throwable) {}
        return $ref;
    }

    public static function recent(PDO $db): array
    {
        $q = $db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='server_errors'");
        $q->execute([self::ID]);
        return json_decode((string)$q->fetchColumn(), true) ?: [];
    }
}
