<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

require_once __DIR__.'/Totp.php';

use PDO;
use RuntimeException;

/**
 * VetZimo SMS (Netgsm v3 REST API) ve merkez WhatsApp Business (Meta WhatsApp Cloud API).
 *
 * - Bayi, Telefon Bağlantısı › Ayarlar'da "SMS'leri VetZimo'dan gönder" seçerse o bayinin SMS'leri telefon hattı yerine
 *   Netgsm'den gider; telefon SMS göndermez. Her SMS parçası bayinin satın aldığı SMS kredisinden düşer (kuyruğa alınırken
 *   ayrılır, gönderilemezse iade edilir). Mesaj metinleri telefon hattıyla aynı şablonlardan gelir; kuyruk (phone_outbox) ortaktır.
 * - Merkez mesajları (demo doğrulama kodu, yöneticiye uyarılar, abonelik hatırlatmaları) merkez ayarına göre telefon hattından
 *   ya da Netgsm'den (kredi düşmez) gider; WhatsApp için onaylı şablonla WhatsApp Cloud API kullanılabilir.
 * - Netgsm erişimi: API anahtarı (refresh token) → /auth/v3/token/refresh ile erişim belirteci (24 saat). Her yenilemede
 *   yeni refresh token döner ve saklanır; yenileme veritabanı kilidiyle tek süreçte yapılır (eşzamanlı istekler birbirini
 *   geçersiz kılmaz).
 */
final class SmsProvider
{
    public const CENTER_PARTNER = 'vetzimo-merkez';
    private const ID = '00000000000000000000000000000009';
    private const BASE = 'https://ext-api.netgsm.com.tr';
    private const GRAPH = 'https://graph.facebook.com';
    private const DEFAULTS = ['enabled' => false, 'sender' => '', 'iys' => 'NONE', 'centerSms' => 'netgsm', 'demoGift' => 0,
        'partnerCode' => '', 'waEnabled' => false, 'waVersion' => 'v21.0', 'waPhoneId' => '', 'waTemplate' => '', 'waLanguage' => 'tr', 'centerWa' => 'phone'];

    private static string $key = '';
    private static string $base = '';
    private static string $graph = '';
    private static bool $kicked = false;
    private static ?array $cache = null;
    private static bool $schema = false;

    public function __construct(private readonly PDO $db) {}

    /** index.php ve zamanlanmış görevler yapılandırmayı verir; testlerde Netgsm/Meta adresi yerel sahte sunucuya çevrilebilir. */
    public static function configure(array $config): void
    {
        self::$key = (string)($config['encryptionKey'] ?? '');
        self::$base = rtrim((string)($config['netgsmBase'] ?? ''), '/');
        self::$graph = rtrim((string)($config['whatsappGraphBase'] ?? ''), '/');
    }

    private static function key(): string
    {
        if (self::$key === '' && is_file(dirname(__DIR__).'/config.php')) {
            try { $c = require dirname(__DIR__).'/config.php'; if (is_array($c)) self::configure($c); } catch (\Throwable) {}
        }
        return self::$key;
    }

    /** phone_outbox'a sağlayıcı sütunları (via, ext_id, dlr) eklenir; canlıda geçiş dosyası uygulanmamışsa ilk kullanımda kendisi ekler. */
    public static function schema(PDO $db): void
    {
        if (self::$schema) return;
        self::$schema = true;
        try {
            $has = $db->query("SHOW COLUMNS FROM phone_outbox LIKE 'dlr'")->fetchColumn();
            if ($has) return;
            $db->exec("ALTER TABLE phone_outbox ADD COLUMN IF NOT EXISTS via varchar(8) NOT NULL DEFAULT '', ADD COLUMN IF NOT EXISTS ext_id varchar(64) NOT NULL DEFAULT '',
                ADD COLUMN IF NOT EXISTS units smallint unsigned NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS dlr varchar(16) NOT NULL DEFAULT '',
                ADD COLUMN IF NOT EXISTS charge varchar(190) NOT NULL DEFAULT ''");
            $db->exec('ALTER TABLE phone_outbox ADD KEY IF NOT EXISTS via_pick (via,status,priority,id)');
        } catch (\PDOException $e) { error_log('VetZimo sms schema: '.$e->getCode()); }
    }

    // ───────────────────────────── ayarlar ─────────────────────────────
    private function raw(): array
    {
        if (self::$cache !== null) return self::$cache;
        try {
            $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='sms_provider'");
            $q->execute([self::ID]);
            $p = json_decode((string)$q->fetchColumn(), true);
        } catch (\PDOException) { $p = null; }
        return self::$cache = is_array($p) ? $p : [];
    }

    private function store(array $p): void
    {
        $this->db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'sms_provider',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
            ->execute([self::ID, json_encode($p, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        self::$cache = $p;
    }

    public function settings(): array
    {
        $p = $this->raw();
        $s = array_replace(self::DEFAULTS, array_intersect_key($p, self::DEFAULTS));
        // Merkez SMS'lerinin varsayılan yolu Netgsm'dir. Bu seçim eklenmeden önce kaydedilen 'phone' değeri eski varsayılandan
        // geldiği için seçim sayılmaz; yönetici telefon hattını bu sürümde açıkça seçerse (centerSmsSet) o geçerli olur.
        if (empty($p['centerSmsSet'])) $s['centerSms'] = 'netgsm';
        return $s;
    }

    /** Netgsm gönderime hazır mı (açık, API anahtarı ve gönderici başlığı kayıtlı)? Şifre çözmez; yalnız kayıt varlığına bakar. */
    public function ready(): bool
    {
        $p = $this->raw();
        return ($p['enabled'] ?? false) === true && ($p['apiKey'] ?? '') !== '' && ($p['sender'] ?? '') !== '';
    }

    public function waReady(): bool
    {
        $p = $this->raw();
        return ($p['waEnabled'] ?? false) === true && ($p['waToken'] ?? '') !== '' && ($p['waPhoneId'] ?? '') !== '' && ($p['waTemplate'] ?? '') !== '';
    }

    /** Merkez mesajının bu kanalda hangi yoldan gideceği: 'netgsm' | 'wacloud' | '' (telefon hattı). */
    public function centerVia(string $channel): string
    {
        $s = $this->settings();
        if ($channel === 'sms' && $s['centerSms'] === 'netgsm' && $this->ready()) return 'netgsm';
        if ($channel === 'whatsapp' && $s['centerWa'] === 'cloud' && $this->waReady()) return 'wacloud';
        return '';
    }

    /** Merkez mesajını kuyruğa alacak hesap: sağlayıcıyla gidiyorsa sanal merkez hesabı, değilse seçilen telefon hattı bayisi. */
    public function centerPartner(string $channel, string $linePartner): string
    {
        return $this->centerVia($channel) !== '' ? self::CENTER_PARTNER : $linePartner;
    }

    public function overview(): array
    {
        $p = $this->raw();
        $s = $this->settings();
        self::schema($this->db);
        $since = time() - 30 * 86400;
        $stats = ['sent' => 0, 'failed' => 0, 'queued' => 0, 'units' => 0, 'delivered' => 0];
        $log = [];
        try {
            $q = $this->db->prepare("SELECT status,dlr,COUNT(*) n,COALESCE(SUM(units),0) u FROM phone_outbox WHERE via IN ('netgsm','wacloud') AND created_at>=? GROUP BY status,dlr");
            $q->execute([$since]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = in_array($r['status'], ['sent', 'unknown'], true) ? 'sent' : ($r['status'] === 'queued' || $r['status'] === 'claimed' ? 'queued' : 'failed');
                $stats[$k] += (int)$r['n'];
                if ($k === 'sent') $stats['units'] += (int)$r['u'];
                if ($r['dlr'] === 'DELIVERED') $stats['delivered'] += (int)$r['n'];
            }
            $l = $this->db->query("SELECT o.id,o.partner_id,p.name partner,o.channel,o.via,o.phone,LEFT(o.body,140) body,o.source,o.status,o.error,o.units,o.dlr,o.created_at,o.done_at
                FROM phone_outbox o LEFT JOIN partner_account p ON p.id=o.partner_id WHERE o.via IN ('netgsm','wacloud') ORDER BY o.id DESC LIMIT 60");
            foreach ($l->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = preg_replace('/\D/', '', $r['phone']) ?? '';
                $log[] = ['id' => (int)$r['id'], 'partner' => $r['partner_id'] === self::CENTER_PARTNER ? 'VetZimo merkez' : (string)($r['partner'] ?? $r['partner_id']),
                    'channel' => $r['channel'], 'via' => $r['via'], 'phone' => '0'.substr($d, 2, 3).' *** ** '.substr($d, -2), 'body' => $r['body'], 'source' => $r['source'],
                    'status' => $r['status'], 'error' => $r['error'], 'units' => (int)$r['units'], 'dlr' => $r['dlr'], 'at' => (int)$r['created_at'], 'doneAt' => $r['done_at'] === null ? null : (int)$r['done_at']];
            }
            $c = $this->db->query("SELECT COUNT(*) FROM phone_gateway WHERE JSON_VALUE(settings,'$.smsVia')='vetzimo'");
            $clinics = (int)$c->fetchColumn();
        } catch (\PDOException) { $clinics = 0; }
        return ['settings' => $s + ['hasKey' => ($p['apiKey'] ?? '') !== '', 'hasWaToken' => ($p['waToken'] ?? '') !== '', 'tokenUntil' => (int)($p['accessExp'] ?? 0),
                'lastError' => (string)($p['lastError'] ?? ''), 'lastErrorAt' => (int)($p['lastErrorAt'] ?? 0)],
            'ready' => $this->ready(), 'waReady' => $this->waReady(), 'clinics' => $clinics, 'stats' => $stats, 'log' => $log,
            'balance' => $p['balance'] ?? null, 'balanceAt' => (int)($p['balanceAt'] ?? 0)];
    }

    public function save(object $b): array
    {
        $p = $this->raw();
        $str = static fn($v, int $max) => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        $sender = $str($b->sender ?? $p['sender'] ?? '', 11);
        if ($sender !== '' && !preg_match('/\A[\p{L}0-9 .\-&]{2,11}\z/u', $sender)) throw new RuntimeException('Gönderici başlığı (SMS başlığı) 2-11 karakter olmalı ve Netgsm panelinde onaylı başlıkla birebir aynı yazılmalıdır.', 422);
        $iys = in_array($b->iys ?? 'NONE', ['NONE', 'BRAND', 'RETAILER', 'BRAND_AND_RETAILER'], true) ? ($b->iys ?? 'NONE') : 'NONE';
        $gift = filter_var($b->demoGift ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000]]);
        if ($gift === false) throw new RuntimeException('Demo hediye SMS sayısı 0-1000 olmalı.', 422);
        $p['enabled'] = ($b->enabled ?? false) === true;
        $p['sender'] = $sender;
        $p['iys'] = $iys;
        $p['demoGift'] = $gift;
        $p['partnerCode'] = preg_replace('/[^A-Za-z0-9_-]/', '', $str($b->partnerCode ?? '', 40)) ?? '';
        if (isset($b->centerSms)) { $p['centerSms'] = $b->centerSms === 'netgsm' ? 'netgsm' : 'phone'; $p['centerSmsSet'] = true; }
        $key = $str($b->apiKey ?? '', 200);
        if ($key !== '') {
            if (!preg_match('/\A[A-Za-z0-9._~+\/=-]{16,200}\z/', $key)) throw new RuntimeException('Netgsm API anahtarı biçimi geçersiz. Netgsm panelinde Ayarlar › API Anahtarları bölümünden kopyalayın.', 422);
            $p['apiKey'] = Totp::encrypt($key, self::key());
            unset($p['refresh'], $p['access'], $p['accessExp'], $p['lastError'], $p['lastErrorAt']);
        }
        if ($p['enabled'] && (($p['apiKey'] ?? '') === '' || $p['sender'] === '')) throw new RuntimeException('Netgsm\'i açmak için API anahtarı ve onaylı gönderici başlığı girin.', 422);
        // WhatsApp Business (Meta WhatsApp Cloud API) — merkez mesajları için onaylı şablon.
        $p['waEnabled'] = ($b->waEnabled ?? false) === true;
        $ver = $str($b->waVersion ?? 'v21.0', 8);
        $p['waVersion'] = preg_match('/\Av\d{2}\.\d\z/', $ver) ? $ver : 'v21.0';
        $phoneId = $str($b->waPhoneId ?? '', 30);
        if ($phoneId !== '' && !preg_match('/\A\d{6,30}\z/', $phoneId)) throw new RuntimeException('WhatsApp telefon numarası kimliği (Phone number ID) yalnız rakamlardan oluşur.', 422);
        $p['waPhoneId'] = $phoneId;
        $tpl = $str($b->waTemplate ?? '', 60);
        if ($tpl !== '' && !preg_match('/\A[a-z0-9_]{1,60}\z/', $tpl)) throw new RuntimeException('WhatsApp şablon adı küçük harf, rakam ve alt çizgiden oluşur (Meta panelindeki adıyla aynı).', 422);
        $p['waTemplate'] = $tpl;
        $lang = $str($b->waLanguage ?? 'tr', 10);
        $p['waLanguage'] = preg_match('/\A[a-z]{2}(_[A-Z]{2})?\z/', $lang) ? $lang : 'tr';
        $p['centerWa'] = ($b->centerWa ?? '') === 'cloud' ? 'cloud' : 'phone';
        $token = $str($b->waToken ?? '', 600);
        if ($token !== '') {
            if (!preg_match('/\A[A-Za-z0-9._-]{30,600}\z/', $token)) throw new RuntimeException('WhatsApp erişim belirteci (kalıcı sistem kullanıcısı belirteci) biçimi geçersiz.', 422);
            $p['waToken'] = Totp::encrypt($token, self::key());
        }
        if ($p['waEnabled'] && (($p['waToken'] ?? '') === '' || $p['waPhoneId'] === '' || $p['waTemplate'] === '')) throw new RuntimeException('WhatsApp Business\'ı açmak için erişim belirteci, telefon numarası kimliği ve onaylı şablon adı girin.', 422);
        if (($b->removeKey ?? false) === true) { unset($p['apiKey'], $p['refresh'], $p['access'], $p['accessExp']); $p['enabled'] = false; }
        if (($b->removeWa ?? false) === true) { unset($p['waToken']); $p['waEnabled'] = false; }
        $this->store($p);
        return $this->overview();
    }

    // ───────────────────────────── HTTP ─────────────────────────────
    /** @return array{0:int,1:array,2:int} HTTP kodu, JSON gövde, curl hata kodu */
    private function http(string $method, string $url, ?array $body, array $headers): array
    {
        if (!function_exists('curl_init')) return [0, [], 2];
        $c = curl_init($url);
        $h = ['Accept: application/json'];
        foreach ($headers as $k => $v) $h[] = $k.': '.$v;
        if ($body !== null) $h[] = 'Content-Type: application/json';
        curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 20, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_FOLLOWLOCATION => false]);
        if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $raw = curl_exec($c);
        $err = curl_errno($c);
        $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        return [$code, is_array($json) ? $json : [], $err];
    }

    private function base(): string { return self::$base !== '' ? self::$base : self::BASE; }

    private function fail(string $message): void
    {
        $p = $this->raw();
        $p['lastError'] = mb_substr($message, 0, 240);
        $p['lastErrorAt'] = time();
        try { $this->store($p); } catch (\Throwable) {}
    }

    /** Geçerli erişim belirteci; süresi bitmeye 5 dakikadan az kaldıysa (veya $force) kilit altında yenilenir. */
    private function token(bool $force = false): string
    {
        $k = self::key();
        if ($k === '') throw new RuntimeException('Şifreleme anahtarı yok; Netgsm belirteci çözülemedi.', 503);
        $lock = $this->db->prepare('SELECT GET_LOCK(?,15)');
        $lock->execute(['vz-netgsm-token-'.substr(md5((string)$this->db->query('SELECT DATABASE()')->fetchColumn()), 0, 8)]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Netgsm oturumu yenileniyor, biraz sonra tekrar deneyin.', 503);
        try {
            self::$cache = null; // diğer süreç yenilemiş olabilir
            $p = $this->raw();
            if (!$force && ($p['access'] ?? '') !== '' && (int)($p['accessExp'] ?? 0) > time() + 300) {
                $t = Totp::decrypt($p['access'], $k);
                if ($t !== null && $t !== '') return $t;
            }
            if (($p['apiKey'] ?? '') === '') throw new RuntimeException('Netgsm API anahtarı girilmemiş.', 422);
            $candidates = [];
            if (($p['refresh'] ?? '') !== '' && ($r = Totp::decrypt($p['refresh'], $k))) $candidates[] = $r;
            if ($a = Totp::decrypt($p['apiKey'], $k)) $candidates[] = $a;
            $last = 'Netgsm oturumu açılamadı.';
            foreach (array_unique($candidates) as $refresh) {
                [$code, $j, $err] = $this->http('POST', $this->base().'/auth/v3/token/refresh', ['refresh_token' => $refresh], []);
                if ($err) { $last = 'Netgsm\'e bağlanılamadı (ağ hatası).'; break; }
                if ($code === 200 && is_string($j['access_token'] ?? null) && $j['access_token'] !== '') {
                    $p['access'] = Totp::encrypt($j['access_token'], $k);
                    $p['accessExp'] = time() + max(600, min(86400 * 7, (int)($j['expires_in'] ?? 86400)));
                    if (is_string($j['refresh_token'] ?? null) && $j['refresh_token'] !== '') $p['refresh'] = Totp::encrypt($j['refresh_token'], $k);
                    unset($p['lastError'], $p['lastErrorAt']);
                    $this->store($p);
                    return $j['access_token'];
                }
                $reason = (string)($j['error'] ?? $j['code'] ?? '');
                $last = match (true) {
                    $code === 403 && str_contains($reason, 'ip') => 'Netgsm bu sunucunun IP adresine izin vermiyor. Netgsm panelinde API anahtarının IP kısıtlamasına sunucu IP\'sini ekleyin.',
                    $code === 401, $code === 400 => 'Netgsm API anahtarı geçersiz veya iptal edilmiş. Netgsm panelinden yeni anahtar oluşturup buraya girin.',
                    default => 'Netgsm oturumu açılamadı (HTTP '.$code.($reason !== '' ? ' · '.$reason : '').').',
                };
            }
            $this->fail($last);
            throw new RuntimeException($last, 502);
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute(['vz-netgsm-token-'.substr(md5((string)$this->db->query('SELECT DATABASE()')->fetchColumn()), 0, 8)]);
        }
    }

    /** Belirteçli istek; 401 gelirse belirteç bir kez yenilenip tekrar denenir. */
    private function api(string $method, string $path, ?array $body = null): array
    {
        $token = $this->token();
        $r = $this->http($method, $this->base().$path, $body, ['Authorization' => 'Bearer '.$token]);
        if ($r[0] === 401 && !$r[2]) $r = $this->http($method, $this->base().$path, $body, ['Authorization' => 'Bearer '.$this->token(true)]);
        return $r;
    }

    // ───────────────────────────── metin ve parça hesabı ─────────────────────────────
    private const TR_SHIFT = 'ŞşĞğıİç€';
    private const GSM = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
    private const GSM_EXT = '^{}\\[~]|';

    /**
     * Netgsm kodlaması ve parça sayısı: GSM-7 (160/153), Türkçe (Türkçe tek kaydırma tablosu, 155/150; Ş ş Ğ ğ ı İ ç iki
     * karakter yer kaplar) veya Unicode (70/67). Kredi bu parça sayısı kadar düşer.
     * @return array{encoding:string,segments:int,length:int}
     */
    public static function plan(string $text): array
    {
        $len = 0;
        $mode = 'DEFAULT';
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            if (str_contains(self::GSM, $ch)) { $len++; continue; }
            if (str_contains(self::GSM_EXT, $ch)) { $len += 2; continue; }
            if (str_contains(self::TR_SHIFT, $ch)) { $len += 2; $mode = $mode === 'UNICODE' ? 'UNICODE' : 'TURKISH'; continue; }
            $mode = 'UNICODE';
        }
        if ($mode === 'UNICODE') {
            $u = mb_strlen($text, 'UTF-8') + preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $text);
            return ['encoding' => 'UNICODE', 'segments' => $u <= 70 ? 1 : (int)ceil($u / 67), 'length' => $u];
        }
        [$one, $multi] = $mode === 'TURKISH' ? [155, 150] : [160, 153];
        return ['encoding' => $mode, 'segments' => $len <= $one ? 1 : (int)ceil($len / $multi), 'length' => $len];
    }

    // ───────────────────────────── gönderim ─────────────────────────────
    /** Doğrudan tek SMS (yönetim paneli deneme gönderimi). @return array{ok:bool,status:string,jobId:string,error:string} */
    public function sendSms(string $phone, string $text, string $reference = ''): array
    {
        $s = $this->settings();
        $plan = self::plan($text);
        $body = ['sender' => $s['sender'], 'messages' => [['text' => $text, 'recipient' => $phone]], 'encoding' => $plan['encoding'], 'iysFilter' => $s['iys'], 'appName' => 'VetZimo'];
        if ($reference !== '') $body['referenceId'] = mb_substr($reference, 0, 50);
        if ($s['partnerCode'] !== '') $body['partnerCode'] = $s['partnerCode'];
        try { [$code, $j, $err] = $this->api('POST', '/sms/v3/send', $body); }
        catch (RuntimeException $e) { return ['ok' => false, 'status' => $e->getCode() === 503 ? 'retry' : 'failed', 'jobId' => '', 'error' => $e->getMessage()]; }
        if ($err) {
            // Bağlantı hiç kurulamadıysa mesaj Netgsm'e ulaşmamıştır: yeniden denenebilir. Yanıt beklerken kopduysa sonuç belirsizdir.
            return in_array($err, [6, 7], true) ? ['ok' => false, 'status' => 'retry', 'jobId' => '', 'error' => 'Netgsm\'e bağlanılamadı.']
                : ['ok' => false, 'status' => 'unknown', 'jobId' => '', 'error' => 'Netgsm yanıtı alınamadı; çift gönderimi önlemek için yeniden denenmedi.'];
        }
        if ($code === 202 || $code === 200) {
            $job = (string)($j['jobId'] ?? $j['jobid'] ?? '');
            if ((int)($j['accepted'] ?? 1) >= 1) return ['ok' => true, 'status' => 'sent', 'jobId' => $job, 'error' => ''];
            $why = (string)($j['rejectedItems'][0]['reason'] ?? 'reddedildi');
            return ['ok' => false, 'status' => 'failed', 'jobId' => $job, 'error' => 'Netgsm numarayı reddetti: '.$why];
        }
        $reason = (string)($j['code'] ?? $j['error'] ?? '');
        $msg = match (true) {
            $code === 429 => 'Netgsm hız sınırı',
            $code === 422 && $reason === 'REJECTED_HEADER' => 'Gönderici başlığı Netgsm\'de onaylı değil',
            $code === 422 && $reason === 'REJECTED_IYS' => 'Alıcı İYS\'de ret kaydına sahip',
            $code === 422 => 'Netgsm mesajı kabul etmedi ('.$reason.')',
            $code === 403 => 'Netgsm yetki hatası (IP izni veya hesap yetkisi)',
            $code === 402 => 'Netgsm hesabında bakiye yetersiz',
            $code >= 500 => 'Netgsm geçici hata (HTTP '.$code.')',
            default => 'Netgsm hatası (HTTP '.$code.($reason !== '' ? ' · '.$reason : '').')',
        };
        if ($code === 429) return ['ok' => false, 'status' => 'retry', 'jobId' => '', 'error' => $msg];
        if ($code === 403 || $code === 402 || ($code === 422 && $reason === 'REJECTED_HEADER')) $this->fail($msg);
        return ['ok' => false, 'status' => $code >= 500 ? 'unknown' : 'failed', 'jobId' => '', 'error' => $msg];
    }

    /** Merkez WhatsApp (Cloud API, onaylı şablon; metin tek parametre {{1}}). */
    public function sendWhatsApp(string $phone, string $text): array
    {
        $p = $this->raw();
        try { $token = ($p['waToken'] ?? '') !== '' ? Totp::decrypt((string)$p['waToken'], self::key()) : ''; } catch (\Throwable) { $token = ''; }
        if ($token === '') return ['ok' => false, 'status' => 'failed', 'jobId' => '', 'error' => 'WhatsApp erişim belirteci yok.'];
        // Şablon parametresinde satır sonu, sekme ve 4'ten fazla boşluk kullanılamaz.
        $param = mb_substr(trim(preg_replace('/ {4,}/', '   ', preg_replace('/[\r\n\t]+/', ' · ', $text) ?? '') ?? ''), 0, 1000);
        $body = ['messaging_product' => 'whatsapp', 'to' => ltrim($phone, '+'), 'type' => 'template', 'template' => ['name' => $p['waTemplate'],
            'language' => ['code' => $p['waLanguage'] ?? 'tr'], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $param]]]]]];
        $base = self::$graph !== '' ? self::$graph : self::GRAPH;
        [$code, $j, $err] = $this->http('POST', $base.'/'.($p['waVersion'] ?? 'v21.0').'/'.$p['waPhoneId'].'/messages', $body, ['Authorization' => 'Bearer '.$token]);
        if ($err) return ['ok' => false, 'status' => in_array($err, [6, 7], true) ? 'retry' : 'unknown', 'jobId' => '', 'error' => 'WhatsApp Cloud API\'ye ulaşılamadı.'];
        if ($code === 200 && is_string($j['messages'][0]['id'] ?? null)) return ['ok' => true, 'status' => 'sent', 'jobId' => mb_substr($j['messages'][0]['id'], 0, 64), 'error' => ''];
        $msg = 'WhatsApp Cloud API hatası (HTTP '.$code.(isset($j['error']['message']) ? ' · '.mb_substr((string)$j['error']['message'], 0, 120) : '').')';
        if ($code === 401 || $code === 403) $this->fail($msg);
        return ['ok' => false, 'status' => $code === 429 ? 'retry' : 'failed', 'jobId' => '', 'error' => $msg];
    }

    /** Netgsm bakiyesi (adet SMS veya TL kredi); 60 sn önbellek. */
    public function balance(bool $fresh = true): array
    {
        $p = $this->raw();
        if (!$fresh && isset($p['balance']) && time() - (int)($p['balanceAt'] ?? 0) < 60) return $p['balance'];
        [$code, $j, $err] = $this->api('GET', '/sms/v3/balance?stip=2');
        if ($err || $code !== 200) throw new RuntimeException('Netgsm bakiyesi alınamadı'.($err ? ' (ağ hatası).' : ' (HTTP '.$code.').'), 502);
        $out = ['value' => (string)($j['balance'] ?? ''), 'type' => (string)($j['type'] ?? '')];
        $p = $this->raw();
        $p['balance'] = $out; $p['balanceAt'] = time();
        $this->store($p);
        return $out;
    }

    /** Netgsm'de kayıtlı gönderici başlıkları. */
    public function senders(): array
    {
        [$code, $j, $err] = $this->api('GET', '/sms/v3/senders');
        if ($err || $code !== 200) throw new RuntimeException('Gönderici başlıkları alınamadı'.($err ? ' (ağ hatası).' : ' (HTTP '.$code.').'), 502);
        return array_values(array_map(static fn($s) => ['name' => (string)($s['name'] ?? ''), 'usable' => (bool)($s['usable'] ?? false), 'reason' => (string)($s['reason'] ?? '')],
            array_filter(is_array($j['senders'] ?? null) ? $j['senders'] : [], 'is_array')));
    }

    // ───────────────────────────── kuyruk dağıtımı ─────────────────────────────
    /** İstek yanıtlandıktan sonra sıradaki sağlayıcı mesajlarını gönderir (kullanıcı beklemez). */
    public static function kick(PDO $db): void
    {
        if (self::$kicked || PHP_SAPI === 'cli') return;
        self::$kicked = true;
        register_shutdown_function(static function () use ($db): void {
            if (function_exists('litespeed_finish_request')) litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try { (new self($db))->dispatch(time(), 40); } catch (\Throwable $e) { error_log('VetZimo sms dispatch: '.get_class($e)); }
        });
    }

    /**
     * Sağlayıcıyla gidecek kuyruk kayıtlarını gönderir. Öncelikli işler (onam/onay bağlantısı, şifre, sohbet yanıtı, merkez
     * mesajı) hemen; hatırlatma ve toplu mesajlar kliniğin gönderim penceresinde gider. Aynı anda tek süreç çalışır.
     * @return int gönderilen
     */
    public function dispatch(int $now, int $limit = 300): int
    {
        self::schema($this->db);
        $name = 'vz-netgsm-dispatch-'.substr(md5((string)$this->db->query('SELECT DATABASE()')->fetchColumn()), 0, 8);
        $lock = $this->db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([$name]);
        if ((int)$lock->fetchColumn() !== 1) return 0;
        $sent = 0;
        try {
            $gw = new PhoneGateway($this->db);
            $settings = [];
            $q = $this->db->prepare("SELECT * FROM phone_outbox WHERE via IN ('netgsm','wacloud') AND status='queued' AND not_before<=? ORDER BY priority,id LIMIT ".max(1, min(1000, $limit * 3)));
            $q->execute([$now]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($sent >= $limit) break;
                if ($row['expires_at'] !== null && (int)$row['expires_at'] <= $now) { $gw->complete($row, 'expired', 'Zamanında gönderilemedi.', $now); continue; }
                if ((int)$row['priority'] > 0 && $row['partner_id'] !== self::CENTER_PARTNER) {
                    $settings[$row['partner_id']] ??= $gw->settings($row['partner_id']);
                    if (PhoneGateway::untilWindow($settings[$row['partner_id']], $now) > 0) continue;
                }
                $u = $this->db->prepare("UPDATE phone_outbox SET status='claimed',device_id=?,claimed_at=? WHERE id=? AND status='queued'");
                $u->execute([$row['via'], $now, $row['id']]);
                if ($u->rowCount() !== 1) continue;
                $text = $row['body'];
                if ($row['via'] === 'netgsm' && $row['partner_id'] !== self::CENTER_PARTNER) {
                    $settings[$row['partner_id']] ??= $gw->settings($row['partner_id']);
                    if ($settings[$row['partner_id']]['smsAscii']) $text = PhoneGateway::gsm($text);
                }
                $r = $row['via'] === 'wacloud' ? $this->sendWhatsApp($row['phone'], $text) : $this->sendSms($row['phone'], $text, 'vz'.$row['id']);
                if ($r['status'] === 'retry') {
                    $this->db->prepare("UPDATE phone_outbox SET status='queued',device_id='',claimed_at=NULL,not_before=?,error=? WHERE id=?")
                        ->execute([$now + 120, mb_substr($r['error'], 0, 300), $row['id']]);
                    if (str_contains($r['error'], 'hız sınırı')) break;
                    continue;
                }
                if ($r['jobId'] !== '') $this->db->prepare('UPDATE phone_outbox SET ext_id=? WHERE id=?')->execute([$r['jobId'], $row['id']]);
                $gw->complete($row, $r['status'], $r['error'], $now);
                if ($r['ok']) $sent++;
            }
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
        return $sent;
    }

    /** Netgsm iletim raporları (son 3 gün, iletilmedi/iletildi). Zamanlanmış görevden çağrılır. */
    public function reports(int $now): int
    {
        if (!$this->ready()) return 0;
        self::schema($this->db);
        $q = $this->db->prepare("SELECT id,ext_id FROM phone_outbox WHERE via='netgsm' AND status='sent' AND ext_id<>'' AND dlr IN ('','PENDING') AND done_at>=? AND done_at<=? ORDER BY id LIMIT 100");
        $q->execute([$now - 3 * 86400, $now - 120]);
        $rows = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!$rows) return 0;
        $updated = 0;
        foreach (array_chunk(array_unique(array_values($rows)), 50) as $jobs) {
            [$code, $j, $err] = $this->api('GET', '/sms/v3/report?jobIds='.rawurlencode(implode(',', $jobs)));
            if ($err || $code !== 200) break;
            foreach (is_array($j['reports'] ?? null) ? $j['reports'] : [] as $r) {
                $st = (string)($r['status'] ?? '');
                if (!in_array($st, ['PENDING', 'DELIVERED', 'NOT_DELIVERED'], true)) continue;
                $u = $this->db->prepare("UPDATE phone_outbox SET dlr=?,error=IF(?='NOT_DELIVERED',?,error) WHERE via='netgsm' AND ext_id=?");
                $u->execute([$st, $st, mb_substr('İletilmedi: '.(string)($r['failReason'] ?? 'operatör teslim edemedi'), 0, 300), (string)($r['jobId'] ?? '')]);
                $updated += $u->rowCount();
            }
        }
        return $updated;
    }
}
