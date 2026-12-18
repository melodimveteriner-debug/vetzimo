<?php
declare(strict_types=1);
namespace VetNet\Cpanel;
require_once __DIR__ . '/CenterSlots.php';

use PDO;
use RuntimeException;

/**
 * TEB Sanal POS (NestPay / EST altyapısı, 3D_PAY_HOSTING modeli) protokol katmanı.
 *
 * - Kart bilgisi VetZimo'ya hiç gelmez: bayi tarayıcısı bankanın 3D Secure ödeme sayfasına yönlendirilir.
 * - İstek ve dönüş "ver3" imzasıyla (SHA-512, mağaza anahtarı) korunur; dönüş imzası sabit zamanlı karşılaştırılır.
 * - Ödemenin kesinliği ayrıca bankanın API'sinden (ORDERSTATUS sorgusu, sunucudan sunucuya, TLS) teyit edilir:
 *   tarayıcıdan gelen hiçbir bilgi tek başına paket açtırmaz.
 * - Mağaza anahtarı ve API şifresi veritabanında şifreli saklanır, hiçbir yanıtta ve kayıtta görünmez.
 * - Banka adresleri yalnız TEB / NestPay alan adlarına izin verilen beyaz listeden seçilebilir.
 *
 * Sipariş durumu (abonelik/ek paket açma) SaasPayment'tadır; bu sınıf yalnız bankayla konuşur ve deneme kayıtlarını tutar.
 */
final class TebPos
{
    public const GATE_PATH = '/fim/est3Dgate';
    public const API_PATH = '/fim/api';
    public const LIVE_HOST = 'sanalpos.teb.com.tr';
    public const TEST_HOST = 'entegrasyon.asseco-see.com.tr';
    /** İzin verilen banka alan adları (alt alan adları dahil). */
    private const HOST_SUFFIXES = ['teb.com.tr', 'asseco-see.com.tr'];
    private static bool $ready = false;

    /**
     * $override: bayinin kendi TEB üye işyeri bilgileri (hasta sahibi ödemeleri). Verilirse merkez ayarı hiç okunmaz;
     * biçim merkez ayarıyla aynıdır (anahtarlar şifreli).
     */
    public function __construct(private readonly PDO $db, private readonly string $key, private readonly array $config = [], private readonly ?array $override = null) {}

    /** Kart denemeleri tablosu (canlıda migration da hazırlar; ilk kullanımda yoksa burada oluşur). */
    public function ensure(): void
    {
        if (self::$ready) return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS saas_card_attempt (
            oid VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            order_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            partner_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            gateway VARCHAR(8) NOT NULL DEFAULT 'teb',
            amount INT UNSIGNED NOT NULL,
            token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'open',
            launches TINYINT UNSIGNED NOT NULL DEFAULT 0,
            test TINYINT(1) NOT NULL DEFAULT 0,
            proc_code VARCHAR(8) NOT NULL DEFAULT '',
            md_status VARCHAR(4) NOT NULL DEFAULT '',
            auth_code VARCHAR(16) NOT NULL DEFAULT '',
            trans_id VARCHAR(64) NOT NULL DEFAULT '',
            note VARCHAR(255) NOT NULL DEFAULT '',
            ip VARCHAR(64) NOT NULL DEFAULT '',
            checks SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at INT UNSIGNED NOT NULL,
            launched_at INT UNSIGNED NOT NULL DEFAULT 0,
            checked_at INT UNSIGNED NOT NULL DEFAULT 0,
            finished_at INT UNSIGNED NOT NULL DEFAULT 0,
            UNIQUE KEY saas_card_attempt_token (token),
            KEY saas_card_attempt_order (order_id, created_at),
            KEY saas_card_attempt_status (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    // ---------------- Ayarlar ----------------
    private function raw(): array
    {
        if ($this->override !== null) return $this->override;
        CenterSlots::repair($this->db);
        $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='tebpos'");
        $q->execute([CenterSlots::TEBPOS]);
        return json_decode((string)$q->fetchColumn(), true) ?: [];
    }

    public static function defaults(bool $test): array
    {
        $host = 'https://'.($test ? self::TEST_HOST : self::LIVE_HOST);
        return ['gate' => $host.self::GATE_PATH, 'api' => $host.self::API_PATH];
    }

    public function settings(bool $withSecrets = false): array
    {
        $s = $this->raw();
        $test = ($s['test'] ?? true) === true;
        $def = self::defaults($test);
        $out = ['enabled' => ($s['enabled'] ?? false) === true, 'test' => $test, 'clientId' => (string)($s['clientId'] ?? ''),
            'apiUser' => (string)($s['apiUser'] ?? ''), 'gate' => (string)(($s['gate'] ?? '') ?: $def['gate']), 'api' => (string)(($s['api'] ?? '') ?: $def['api']),
            'hasStoreKey' => ($s['storeKey'] ?? '') !== '', 'hasApiPass' => ($s['apiPass'] ?? '') !== '', 'defaults' => ['test' => self::defaults(true), 'live' => self::defaults(false)]];
        if ($withSecrets) {
            $out['storeKey'] = ($s['storeKey'] ?? '') !== '' ? Totp::decrypt($s['storeKey'], $this->key) : '';
            $out['apiPass'] = ($s['apiPass'] ?? '') !== '' ? Totp::decrypt($s['apiPass'], $this->key) : '';
        }
        return $out;
    }

    public function enabled(): bool
    {
        return $this->settings()['enabled'];
    }

    public function saveSettings(object $b): array
    {
        $new = $this->build($b, $this->raw());
        $this->db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'tebpos',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
            ->execute([CenterSlots::TEBPOS, json_encode($new, JSON_THROW_ON_ERROR)]);
        return $this->settings();
    }

    /** Formdan gelen ayarı doğrular, boş bırakılan sırları korur, sırları şifreler (merkez ve bayi ayarı aynı kurallarla). */
    public function build(object $b, array $old): array
    {
        $test = ($b->test ?? true) === true;
        $client = trim((string)($b->clientId ?? ''));
        if ($client !== '' && !preg_match('/\A[0-9]{5,20}\z/', $client)) throw new RuntimeException('TEB mağaza numarası (Client ID) yalnız rakamlardan oluşur.', 422);
        $user = trim((string)($b->apiUser ?? ''));
        if ($user !== '' && !preg_match('/\A[A-Za-z0-9._@-]{3,64}\z/', $user)) throw new RuntimeException('API kullanıcı adı geçersiz.', 422);
        $def = self::defaults($test);
        $gate = trim((string)($b->gate ?? '')) ?: $def['gate'];
        $api = trim((string)($b->api ?? '')) ?: $def['api'];
        $this->checkUrl($gate, self::GATE_PATH);
        $this->checkUrl($api, self::API_PATH);
        $new = ['enabled' => ($b->enabled ?? false) === true, 'test' => $test, 'clientId' => $client, 'apiUser' => $user,
            'gate' => $gate === $def['gate'] ? '' : $gate, 'api' => $api === $def['api'] ? '' : $api,
            'storeKey' => $old['storeKey'] ?? '', 'apiPass' => $old['apiPass'] ?? ''];
        foreach (['storeKey' => 'Mağaza anahtarı (Store Key)', 'apiPass' => 'API şifresi'] as $f => $label) {
            $v = (string)($b->$f ?? '');
            if ($v === '') continue;
            if (!preg_match('/\A[\x21-\x7E]{6,128}\z/', $v)) throw new RuntimeException($label.' geçersiz (boşluksuz 6-128 karakter).', 422);
            $new[$f] = Totp::encrypt($v, $this->key);
        }
        if ($new['enabled'] && ($new['clientId'] === '' || $new['storeKey'] === '' || $new['apiUser'] === '' || $new['apiPass'] === '')) {
            throw new RuntimeException('TEB ile kart ödemesini açmak için mağaza numarası, mağaza anahtarı, API kullanıcı adı ve API şifresi gerekli.', 422);
        }
        return $new;
    }

    /** Banka adresi beyaz listesi: https + TEB/NestPay alan adı + beklenen yol. Testlerde yalnız config ile 127.0.0.1 açılır. */
    private function checkUrl(string $url, string $path): void
    {
        if (($this->config['tebAllowLocal'] ?? false) === true && preg_match('~\Ahttp://127\.0\.0\.1:\d{2,5}'.preg_quote($path, '~').'\z~', $url)) return;
        $p = parse_url($url);
        $host = strtolower((string)($p['host'] ?? ''));
        $okHost = false;
        foreach (self::HOST_SUFFIXES as $suffix) if ($host === $suffix || str_ends_with($host, '.'.$suffix)) $okHost = true;
        if (($p['scheme'] ?? '') !== 'https' || !$okHost || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || isset($p['port']) && (int)$p['port'] !== 443 || ($p['path'] ?? '') !== $path || !preg_match('/\A[a-z0-9.-]+\z/', $host)) {
            throw new RuntimeException('Banka adresi geçersiz: yalnız TEB sanal POS adresleri (https://…'.$path.') kullanılabilir.', 422);
        }
    }

    // ---------------- İmza (ver3) ----------------
    private static function esc(string $v): string
    {
        return str_replace('|', '\\|', str_replace('\\', '\\\\', $v));
    }

    /** NestPay ver3: alan adlarına göre (büyük/küçük harf duyarsız, doğal) sıralı değerler | ile + mağaza anahtarı → SHA-512 → base64. */
    public static function hash(array $fields, string $storeKey): string
    {
        $keys = array_keys($fields);
        natcasesort($keys);
        $plain = '';
        foreach ($keys as $k) {
            $lk = strtolower((string)$k);
            if ($lk === 'hash' || $lk === 'encoding') continue;
            $plain .= self::esc((string)$fields[$k]).'|';
        }
        return base64_encode(hash('sha512', $plain.self::esc($storeKey), true));
    }

    /** Bankaya gönderilecek form (3D_PAY_HOSTING). Kart alanı yoktur. */
    public function form(array $attempt, string $origin, string $returnPath = '/api/saas/teb/return'): array
    {
        $s = $this->settings(true);
        if (!$s['enabled'] || $s['storeKey'] === '') throw new RuntimeException('Kartla ödeme şu anda kapalı.', 422);
        $this->checkUrl($s['gate'], self::GATE_PATH);
        if (!in_array($returnPath, ['/api/saas/teb/return', '/api/owner-pay/teb/return'], true)) throw new RuntimeException('Dönüş adresi geçersiz.', 500);
        $back = rtrim($origin, '/').$returnPath;
        $fields = ['clientid' => $s['clientId'], 'storetype' => '3D_PAY_HOSTING', 'hashAlgorithm' => 'ver3', 'TranType' => 'Auth',
            'amount' => number_format(((int)$attempt['amount']) / 100, 2, '.', ''), 'currency' => '949', 'oid' => (string)$attempt['oid'],
            'okUrl' => $back, 'failUrl' => $back, 'rnd' => bin2hex(random_bytes(10)), 'lang' => 'tr', 'Instalment' => '', 'refreshtime' => '5'];
        $fields['hash'] = self::hash($fields, $s['storeKey']);
        return ['url' => $s['gate'], 'fields' => $fields];
    }

    /** application/x-www-form-urlencoded gövdeyi alan adlarını değiştirmeden çözer (PHP $_POST "." ve boşluğu "_" yapar, imza bozulur). */
    public static function parseBody(string $raw): array
    {
        $out = [];
        if ($raw === '') return $out;
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') continue;
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $k = urldecode($k);
            if ($k === '' || strlen($k) > 64 || isset($out[$k])) continue;
            $out[$k] = urldecode($v);
        }
        return $out;
    }

    private static function field(array $p, string $name): string
    {
        foreach ($p as $k => $v) if (strcasecmp((string)$k, $name) === 0) return (string)$v;
        return '';
    }

    /**
     * Tarayıcının bankadan getirdiği dönüşü çözümler. İmza geçersizse 'valid'=false; bu durumda alanlara güvenilmez
     * (yalnız sipariş numarası banka sorgusu için kullanılır).
     */
    public function readReturn(array $p): array
    {
        $s = $this->settings(true);
        $given = self::field($p, 'hash');
        $valid = $s['storeKey'] !== '' && $given !== '' && hash_equals(self::hash($p, $s['storeKey']), $given);
        $md = self::field($p, 'mdStatus');
        $approved = $valid && in_array($md, ['1', '2', '3', '4'], true) && self::field($p, 'Response') === 'Approved'
            && self::field($p, 'ProcReturnCode') === '00' && self::field($p, 'clientid') === $s['clientId'];
        $msg = self::field($p, 'ErrMsg') ?: self::field($p, 'mdErrorMsg');
        if ($msg !== '' && !mb_check_encoding($msg, 'UTF-8')) $msg = (string)@mb_convert_encoding($msg, 'UTF-8', 'ISO-8859-9');
        return ['valid' => $valid, 'approved' => $approved, 'oid' => self::field($p, 'oid') ?: self::field($p, 'ReturnOid'),
            'amount' => self::kurus(self::field($p, 'amount')), 'currency' => self::field($p, 'currency'), 'md' => mb_substr($md, 0, 4),
            'proc' => mb_substr(self::field($p, 'ProcReturnCode'), 0, 8), 'auth' => mb_substr(self::field($p, 'AuthCode'), 0, 16),
            'trans' => mb_substr(self::field($p, 'TransId'), 0, 64), 'message' => mb_substr(trim(preg_replace('/[\p{Cc}]+/u', ' ', $msg) ?? ''), 0, 180)];
    }

    /** "1200.00" / "1200,00" → 120000 kuruş; yalnız rakam ise zaten kuruştur (API alanları). */
    public static function kurus(string $v, bool $plainIsKurus = false): ?int
    {
        $v = trim($v);
        if ($v === '') return null;
        if (preg_match('/\A(\d{1,9})[.,](\d{1,2})\z/', $v, $m)) return (int)$m[1] * 100 + (int)str_pad($m[2], 2, '0');
        if (preg_match('/\A\d{1,11}\z/', $v)) return $plainIsKurus ? (int)$v : (int)$v * 100;
        return null;
    }

    // ---------------- Banka API (sunucudan sunucuya) ----------------
    private function api(string $inner): ?\SimpleXMLElement
    {
        $s = $this->settings(true);
        if ($s['apiUser'] === '' || $s['apiPass'] === '' || $s['clientId'] === '') return null;
        $this->checkUrl($s['api'], self::API_PATH);
        $x = fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $xml = '<?xml version="1.0" encoding="UTF-8"?><CC5Request><Name>'.$x($s['apiUser']).'</Name><Password>'.$x($s['apiPass']).'</Password><ClientId>'.$x($s['clientId']).'</ClientId>'.$inner.'</CC5Request>';
        $c = curl_init($s['api']);
        $local = str_starts_with($s['api'], 'http://127.0.0.1:');
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'DATA='.rawurlencode($xml), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'], CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => $local ? CURLPROTO_HTTP : CURLPROTO_HTTPS]);
        $raw = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        unset($xml);
        if (!is_string($raw) || $code !== 200 || $raw === '' || strlen($raw) > 262144 || stripos($raw, '<!DOCTYPE') !== false || stripos($raw, '<!ENTITY') !== false) return null;
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($raw, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $doc instanceof \SimpleXMLElement ? $doc : null;
    }

    /**
     * Siparişin bankadaki kesin durumu: approved (tahsil edildi) / declined (reddedildi, iptal) / missing (bankada yok) / unknown (yanıt yok).
     * Tutar kuruş olarak döner; para birimi 949 değilse onaylı sayılmaz.
     */
    public function status(string $oid): array
    {
        $doc = $this->api('<OrderId>'.htmlspecialchars($oid, ENT_XML1, 'UTF-8').'</OrderId><Extra><ORDERSTATUS>QUERY</ORDERSTATUS></Extra>');
        if (!$doc) return ['state' => 'unknown'];
        $extra = [];
        if (isset($doc->Extra)) foreach ($doc->Extra->children() as $k => $v) $extra[strtoupper((string)$k)] = trim((string)$v);
        // Bazı sürümler ayrıntıyı ORDERSTATUS alanında "ANAHTAR:değer" sekmeyle ayrılmış metin olarak verir.
        foreach (preg_split('/[\t\r\n]+/', $extra['ORDERSTATUS'] ?? '') ?: [] as $part) {
            if (preg_match('/\A([A-Z0-9_]+):(.*)\z/', trim($part), $m) && !isset($extra[$m[1]])) $extra[$m[1]] = trim($m[2]);
        }
        $resp = (string)$doc->Response;
        $stat = strtoupper($extra['TRANS_STAT'] ?? '');
        $orderId = (string)$doc->OrderId ?: ($extra['ORD_ID'] ?? '');
        if ($stat === '' && ($resp === 'Error' || $resp === 'Declined')) {
            $err = strtolower((string)$doc->ErrMsg.' '.($extra['ERRORCODE'] ?? ''));
            return ['state' => str_contains($err, 'no record') || str_contains($err, 'bulunamad') || str_contains($err, 'not found') ? 'missing' : 'unknown'];
        }
        if ($orderId !== '' && $orderId !== $oid) return ['state' => 'unknown'];
        $amount = self::kurus($extra['CAPTURE_AMT'] ?? '', true) ?? self::kurus($extra['ORIG_TRANS_AMT'] ?? '', true);
        $currency = $extra['CURRENCY'] ?? $extra['CURRENCY_CODE'] ?? '949';
        if (in_array($stat, ['C', 'S'], true) && $resp === 'Approved' && $currency === '949' && $amount !== null) {
            return ['state' => 'approved', 'amount' => $amount, 'auth' => mb_substr($extra['AUTH_CODE'] ?? '', 0, 16), 'trans' => mb_substr((string)$doc->TransId ?: ($extra['TRANS_ID'] ?? ''), 0, 64)];
        }
        if (in_array($stat, ['D', 'V', 'R', 'E', 'ERR', 'CNCL'], true)) return ['state' => 'declined', 'stat' => $stat];
        return ['state' => 'unknown'];
    }

    /** Aynı gün iptal (Void): çift ödemede kullanılır. Başarılıysa true. */
    public function void(string $oid): bool
    {
        $doc = $this->api('<Type>Void</Type><OrderId>'.htmlspecialchars($oid, ENT_XML1, 'UTF-8').'</OrderId>');
        return $doc && (string)$doc->Response === 'Approved' && (string)$doc->ProcReturnCode === '00';
    }

    /** İade (Credit): gün sonundan sonra çift ödemenin geri verilmesi (yönetici onayıyla). */
    public function refund(string $oid, int $amount): bool
    {
        $doc = $this->api('<Type>Credit</Type><OrderId>'.htmlspecialchars($oid, ENT_XML1, 'UTF-8').'</OrderId><Total>'.number_format($amount / 100, 2, '.', '').'</Total><Currency>949</Currency>');
        return $doc && (string)$doc->Response === 'Approved' && (string)$doc->ProcReturnCode === '00';
    }

    /** Tarayıcıyı bankaya taşıyan otomatik gönderimli sayfa (kart alanı yok; bankanın sayfası açılır). */
    public static function launchPage(array $form, string $nonce): string
    {
        $h = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $inputs = '';
        foreach ($form['fields'] as $k => $v) $inputs .= '<input type="hidden" name="'.$h((string)$k).'" value="'.$h((string)$v).'">';
        return '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            .'<title>Güvenli ödeme · TEB</title><style>:root{color-scheme:light dark}body{margin:0;min-height:100vh;display:grid;place-items:center;font:16px system-ui,sans-serif;background:#f4f7fb;color:#14213d}'
            .'@media(prefers-color-scheme:dark){body{background:#0f172a;color:#e2e8f0}.c{background:#111c33!important;border-color:#24324f!important}}'
            .'.c{max-width:420px;margin:16px;padding:28px 24px;border:1px solid #d8e1ee;border-radius:18px;background:#fff;text-align:center;box-shadow:0 12px 40px rgba(20,33,61,.08)}'
            .'.s{width:42px;height:42px;margin:0 auto 14px;border-radius:50%;border:4px solid #c7d6ea;border-top-color:#00a19a;animation:r 1s linear infinite}@keyframes r{to{transform:rotate(1turn)}}'
            .'@media(prefers-reduced-motion:reduce){.s{animation:none}}h1{font-size:1.15rem;margin:0 0 8px}p{margin:0 0 16px;opacity:.8;line-height:1.5}.k{display:flex;justify-content:center;gap:8px;margin:0 0 18px;padding:0;list-style:none}.k li{width:64px;height:36px;padding:5px 7px;box-sizing:border-box;border-radius:8px;background:#fff;border:1px solid #d8e1ee;display:grid;place-items:center}.k img{width:100%;height:100%;object-fit:contain}button{font:inherit;font-weight:700;padding:12px 20px;border:0;border-radius:12px;background:#00a19a;color:#fff;cursor:pointer}</style></head>'
            .'<body><main class="c"><div class="s" aria-hidden="true"></div><h1>TEB güvenli ödeme sayfasına yönlendiriliyorsunuz</h1>'
            .'<p>Kart bilgileriniz VetZimo’ya gelmez; ödeme bankanın sayfasında 3D Secure ile yapılır.</p>'
            .'<ul class="k" aria-label="Kabul edilen kartlar"><li><img src="/img/pay/troy.svg" alt="TROY" width="56" height="26"></li><li><img src="/img/pay/mastercard.svg" alt="Mastercard" width="56" height="26"></li><li><img src="/img/pay/visa.svg" alt="Visa" width="56" height="26"></li></ul>'
            .'<form id="teb" method="post" action="'.$h($form['url']).'">'.$inputs.'<button type="submit">Ödeme sayfasına geç</button></form></main>'
            .'<script nonce="'.$h($nonce).'">document.getElementById("teb").submit()</script></body></html>';
    }
}
