<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;

/**
 * İmza anındaki cihazın kimliği: imzayı kimin, hangi cihazdan attığını kanıtlamaya yetecek kadar bilgi
 * (cihaz türü, marka/model, işletim sistemi, tarayıcı, IP, ekran, saat dilimi, dil, dokunmatik). Parmak izi
 * çıkarılmaz; yalnız tarayıcının zaten gönderdiği veya sayfanın okuyabildiği temel bilgiler saklanır.
 * Tablo ilk kullanımda kurulur (ayrıca SQL gerekmez).
 */
final class SignDevice
{
    public function __construct(private readonly PDO $db) {}

    private function table(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_sign_device (
            kind varchar(10) CHARACTER SET ascii NOT NULL,
            record_id char(32) CHARACTER SET ascii NOT NULL,
            partner_id varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            data text NOT NULL,
            created_at int unsigned NOT NULL,
            PRIMARY KEY (kind,record_id),
            KEY clinic_sign_device_partner (partner_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private static function clean(mixed $v, int $max): string
    {
        if (!is_string($v) && !is_int($v) && !is_float($v)) return '';
        return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F<>]/u', '', (string)$v) ?? ''), 0, $max, 'UTF-8');
    }

    /** Sunucu başlıkları + sayfanın gönderdiği küçük cihaz özeti → saklanacak kayıt. */
    public static function capture(array $server, mixed $client, int $now): array
    {
        $ua = self::clean($server['HTTP_USER_AGENT'] ?? '', 400);
        $c = is_object($client) ? $client : (object)[];
        $out = self::parse($ua);
        // Chrome/Edge (Android) gerçek modeli yalnız istemci ipuçlarında verir; sayfa okuyabildiyse o esas alınır.
        $hintModel = self::clean($c->model ?? '', 60);
        if ($hintModel !== '' && in_array($out['model'], ['', 'K', 'Android cihaz'], true)) {
            $out['model'] = $hintModel;
            $out['brand'] = $out['brand'] !== '' ? $out['brand'] : self::brandOf($hintModel);
        }
        $pv = self::clean($c->platformVersion ?? '', 20);
        if ($pv !== '' && $out['os'] === 'Windows' && preg_match('/\A(\d+)/', $pv, $m)) $out['osVersion'] = (int)$m[1] >= 13 ? '11' : '10';
        elseif ($pv !== '' && $out['osVersion'] === '') $out['osVersion'] = $pv;
        $w = (int)($c->screenW ?? 0); $h = (int)($c->screenH ?? 0); $r = (float)($c->ratio ?? 0);
        if ($w > 0 && $w < 10000 && $h > 0 && $h < 10000) $out['screen'] = $w . '×' . $h . ($r > 0 && $r < 10 ? ' @' . rtrim(rtrim(number_format($r, 2, '.', ''), '0'), '.') . 'x' : '');
        $out['timezone'] = self::clean($c->tz ?? '', 60);
        $out['language'] = self::clean($c->lang ?? ($server['HTTP_ACCEPT_LANGUAGE'] ?? ''), 40);
        if (isset($c->touch)) $out['touch'] = (int)$c->touch > 0;
        if ($out['type'] === 'Bilgisayar' && ($out['touch'] ?? false) && $out['os'] === 'macOS') { $out['type'] = 'Tablet'; $out['brand'] = 'Apple'; $out['model'] = 'iPad'; $out['os'] = 'iPadOS'; }
        $out['ip'] = substr(preg_replace('/[^0-9a-fA-F:.]/', '', (string)($server['REMOTE_ADDR'] ?? '')) ?? '', 0, 64);
        $out['userAgent'] = $ua;
        $out['at'] = $now;
        return array_filter($out, static fn($v) => $v !== '' && $v !== null);
    }

    private static function brandOf(string $model): string
    {
        $m = strtoupper($model);
        foreach ([
            'SM-' => 'Samsung', 'GALAXY' => 'Samsung', 'REDMI' => 'Xiaomi', 'POCO' => 'Xiaomi', 'MI ' => 'Xiaomi', 'XIAOMI' => 'Xiaomi', 'M2' => 'Xiaomi', '2201' => 'Xiaomi', '2211' => 'Xiaomi', '2310' => 'Xiaomi', '2312' => 'Xiaomi', '2404' => 'Xiaomi',
            'PIXEL' => 'Google', 'CPH' => 'OPPO', 'RMX' => 'realme', 'V2' => 'vivo', 'VIVO' => 'vivo', 'TECNO' => 'Tecno', 'INFINIX' => 'Infinix',
            'HUAWEI' => 'Huawei', 'ELE-' => 'Huawei', 'VOG-' => 'Huawei', 'ANE-' => 'Huawei', 'HONOR' => 'Honor', 'MOTO' => 'Motorola', 'XT' => 'Motorola',
            'NOKIA' => 'Nokia', 'TA-' => 'Nokia', 'ONEPLUS' => 'OnePlus', 'GENERAL MOBILE' => 'General Mobile', 'GM ' => 'General Mobile', 'REEDER' => 'Reeder',
            'CASPER' => 'Casper', 'VESTEL' => 'Vestel', 'LENOVO' => 'Lenovo', 'TB-' => 'Lenovo', 'LG-' => 'LG', 'SONY' => 'Sony', 'NOTHING' => 'Nothing', 'A0' => 'Nothing',
        ] as $prefix => $brand) if (str_starts_with($m, (string)$prefix)) return $brand;
        return '';
    }

    /** User-Agent'tan tür, marka, model, işletim sistemi ve tarayıcı. */
    public static function parse(string $ua): array
    {
        $o = ['type' => 'Bilgisayar', 'brand' => '', 'model' => '', 'os' => '', 'osVersion' => '', 'browser' => '', 'browserVersion' => ''];
        if ($ua === '') { $o['type'] = ''; return $o; }
        if (preg_match('/\b(iPhone|iPad|iPod)\b/', $ua, $m)) {
            $o['type'] = $m[1] === 'iPad' ? 'Tablet' : 'Telefon'; $o['brand'] = 'Apple'; $o['model'] = $m[1];
            $o['os'] = $m[1] === 'iPad' ? 'iPadOS' : 'iOS';
            if (preg_match('/OS (\d+(?:_\d+){0,2})/', $ua, $v)) $o['osVersion'] = str_replace('_', '.', $v[1]);
        } elseif (preg_match('/Android\s*([\d.]+)?/', $ua, $m)) {
            $o['os'] = 'Android'; $o['osVersion'] = $m[1] ?? '';
            $o['type'] = str_contains($ua, 'Mobile') ? 'Telefon' : 'Tablet';
            if (preg_match('/Android[^;)]*;\s*(?:[a-z]{2}[-_][a-z]{2};\s*)?([^;)]+?)(?:\s+Build\/[^;)]*)?\s*[;)]/i', $ua, $d)) {
                $model = trim($d[1]);
                if (!in_array(strtolower($model), ['wv', 'linux', 'u', 'mobile', 'k'], true)) $o['model'] = $model;
            }
            $o['brand'] = self::brandOf($o['model']);
            if ($o['model'] === '') $o['model'] = 'Android cihaz';
        } elseif (preg_match('/Windows NT ([\d.]+)/', $ua, $m)) {
            $o['os'] = 'Windows'; $o['osVersion'] = ['10.0' => '10/11', '6.3' => '8.1', '6.2' => '8', '6.1' => '7'][$m[1]] ?? $m[1];
        } elseif (preg_match('/Mac OS X ([\d_]+)/', $ua, $m)) {
            $o['os'] = 'macOS'; $o['osVersion'] = str_replace('_', '.', $m[1]); $o['brand'] = 'Apple'; $o['model'] = 'Mac';
        } elseif (str_contains($ua, 'CrOS')) { $o['os'] = 'ChromeOS'; }
        elseif (str_contains($ua, 'Linux')) { $o['os'] = 'Linux'; }
        foreach ([
            ['Edge', '/Edg(?:A|iOS)?\/([\d.]+)/'], ['Opera', '/(?:OPR|OPT)\/([\d.]+)/'], ['Samsung Internet', '/SamsungBrowser\/([\d.]+)/'],
            ['Yandex', '/YaBrowser\/([\d.]+)/'], ['Firefox', '/(?:Firefox|FxiOS)\/([\d.]+)/'], ['Chrome', '/(?:Chrome|CriOS)\/([\d.]+)/'],
            ['Safari', '/Version\/([\d.]+).*Safari/'],
        ] as [$name, $re]) if (preg_match($re, $ua, $m)) { $o['browser'] = $name; $o['browserVersion'] = explode('.', $m[1])[0]; break; }
        if (preg_match('/\b(FBAN|FBAV|Instagram|WhatsApp)\b/', $ua, $m)) $o['browser'] = ['FBAN' => 'Facebook', 'FBAV' => 'Facebook'][$m[1]] ?? $m[1];
        if ($o['browser'] === '' && $o['os'] !== '' && in_array($o['os'], ['iOS', 'iPadOS'], true)) $o['browser'] = 'Uygulama içi tarayıcı';
        return $o;
    }

    /** Tek satırlık okunur özet: "Telefon · Samsung SM-S911B · Android 14 · Chrome 131". */
    public static function summary(array $d): string
    {
        $model = trim(($d['brand'] ?? '') . ' ' . (($d['model'] ?? '') !== ($d['brand'] ?? '') ? ($d['model'] ?? '') : ''));
        return implode(' · ', array_filter([$d['type'] ?? '', $model, trim(($d['os'] ?? '') . ' ' . ($d['osVersion'] ?? '')), trim(($d['browser'] ?? '') . ' ' . ($d['browserVersion'] ?? ''))]));
    }

    public function save(string $kind, string $id, string $partner, array $data): void
    {
        $sql = 'INSERT INTO clinic_sign_device(kind,record_id,partner_id,data,created_at) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE data=VALUES(data),created_at=VALUES(created_at)';
        $args = [$kind, $id, $partner, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)($data['at'] ?? time())];
        try { $this->db->prepare($sql)->execute($args); }
        catch (\PDOException $e) { if ($e->getCode() !== '42S02') throw $e; $this->table(); $this->db->prepare($sql)->execute($args); }
    }

    public function get(string $kind, string $id, string $partner): ?array
    {
        try {
            $q = $this->db->prepare('SELECT data FROM clinic_sign_device WHERE kind=? AND record_id=? AND partner_id=?');
            $q->execute([$kind, $id, $partner]);
            $raw = $q->fetchColumn();
        } catch (\PDOException) { return null; }
        if (!is_string($raw)) return null;
        $d = json_decode($raw, true);
        if (!is_array($d)) return null;
        $d['summary'] = self::summary($d);
        return $d;
    }
}
