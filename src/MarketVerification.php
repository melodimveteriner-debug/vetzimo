<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Satış sitesi · arama motoru site doğrulama kodları (Google Search Console, Yandex Webmaster).
 * Yönetim panelinde (Satış Sitesi Stüdyosu › Arama motoru doğrulama) girilir; tüm satış sayfalarının <head> bölümüne
 * <meta name="google-site-verification"> ve <meta name="yandex-verification"> olarak eklenir.
 * Tam meta etiketi yapıştırılırsa yalnız content değeri alınır; başka HTML kabul edilmez.
 */
final class MarketVerification
{
    private const ID = '0000000000000000000000000000c001';
    public const ENGINES = ['google' => 'google-site-verification', 'yandex' => 'yandex-verification'];

    public function __construct(private readonly PDO $db) {}

    /** @return array{google:string,yandex:string,googleFile:string,updated_at:int} */
    public function settings(): array
    {
        $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='market_verification'");
        $q->execute([self::ID]);
        $s = json_decode((string)$q->fetchColumn(), true) ?: [];
        $out = ['updated_at' => (int)($s['updated_at'] ?? 0)];
        foreach (self::ENGINES as $k => $_) $out[$k] = is_string($s[$k] ?? null) && self::valid($s[$k]) ? $s[$k] : '';
        $out['googleFile'] = is_string($s['googleFile'] ?? null) && preg_match('/\Agoogle[0-9a-f]{8,40}\z/', $s['googleFile']) ? $s['googleFile'] : '';
        return $out;
    }

    public function save(object $body, int $now): array
    {
        $payload = ['updated_at' => $now];
        foreach (self::ENGINES as $k => $meta) {
            $raw = $body->$k ?? '';
            if (!is_string($raw)) throw new RuntimeException('Doğrulama kodu metin olmalıdır.', 422);
            $code = self::extract($raw, $meta);
            if ($code === null) throw new RuntimeException(($k === 'google' ? 'Google' : 'Yandex').' doğrulama kodu geçersiz. Yalnız kodu veya verilen meta etiketini yapıştırın.', 422);
            $payload[$k] = $code;
        }
        $file = $body->googleFile ?? '';
        if (!is_string($file)) throw new RuntimeException('Google HTML dosya adı metin olmalıdır.', 422);
        $file = self::googleFile($file);
        if ($file === null) throw new RuntimeException('Google HTML dosya adı geçersiz. Örnek: google1a2b3c4d5e6f7a8b.html', 422);
        $payload['googleFile'] = $file;
        $this->db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'market_verification',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
            ->execute([self::ID, json_encode($payload, JSON_THROW_ON_ERROR)]);
        return $this->settings();
    }

    /** Google HTML dosyası: "google….html", dosya içeriği ("google-site-verification: google….html") veya ad → "google…"; boş → "". */
    public static function googleFile(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') return '';
        if (preg_match('~\A(?:google-site-verification:\s*)?(?:https?://[^/\s]+/)?(google[0-9a-f]{8,40})(?:\.html)?\z~i', $raw, $m)) return strtolower($m[1]);
        return null;
    }

    /** Kök dizindeki doğrulama dosyaları: /yandex_KOD.html (Yandex kodu kayıtlıysa) ve /googleKOD.html (dosya adı kayıtlıysa). */
    public function file(string $path): ?string
    {
        $s = $this->settings();
        if ($s['yandex'] !== '' && $path === '/yandex_'.$s['yandex'].'.html')
            return '<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"></head><body>Verification: '.$s['yandex'].'</body></html>';
        if ($s['googleFile'] !== '' && $path === '/'.$s['googleFile'].'.html') return 'google-site-verification: '.$s['googleFile'].'.html';
        return null;
    }

    /** Boş metin → "" (kaldır); geçerli kod veya meta etiketi → kod; aksi halde null. */
    public static function extract(string $raw, string $meta): ?string
    {
        $raw = trim($raw);
        if ($raw === '') return '';
        if ($meta === 'yandex-verification') {
            if (preg_match('~\A(?:https?://[^/\s]+/)?yandex_([0-9a-f]{6,40})\.html\z~i', $raw, $m)) return strtolower($m[1]);
            if (preg_match('~\A<html>.*<body>\s*(?:Verification|Doğrulama)\s*:\s*([0-9a-f]{6,40})\s*</body>\s*</html>\z~isu', $raw, $m)) return strtolower($m[1]);
        }
        if (str_starts_with($raw, '<')) {
            if (!preg_match('~\A<meta\s+name\s*=\s*["\']([a-z-]+)["\']\s+content\s*=\s*["\']([^"\'<>]*)["\']\s*/?>\z~i', $raw, $m)) return null;
            if (strtolower($m[1]) !== $meta) return null;
            $raw = trim($m[2]);
        }
        return self::valid($raw) ? $raw : null;
    }

    private static function valid(string $code): bool
    {
        return (bool)preg_match('/\A[A-Za-z0-9_-]{6,100}\z/', $code);
    }

    /** Satış sayfası HTML'ine doğrulama etiketlerini ekler (eskileri çıkarır). */
    public function apply(string $html): string
    {
        return self::inject($html, $this->settings());
    }

    public static function inject(string $html, array $s): string
    {
        $html = preg_replace('~<meta name="(?:google-site-verification|yandex-verification)"[^>]*>~', '', $html) ?? $html;
        $tags = '';
        foreach (self::ENGINES as $k => $meta) {
            if (($s[$k] ?? '') !== '' && self::valid((string)$s[$k])) $tags .= '<meta name="'.$meta.'" content="'.htmlspecialchars((string)$s[$k], ENT_QUOTES, 'UTF-8').'">';
        }
        return $tags === '' ? $html : (preg_replace('~</head>~', $tags.'</head>', $html, 1) ?? $html);
    }
}
