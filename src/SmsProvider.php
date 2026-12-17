<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

require_once __DIR__.'/SmsCompliance.php';
require_once __DIR__ . '/CenterSlots.php';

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
    private const ID = CenterSlots::SMS; // eski …0009 grafik bulanıklığı ayarıyla çakışıyordu (CenterSlots onarır)
    private const BASE = 'https://ext-api.netgsm.com.tr';
    private const GRAPH = 'https://graph.facebook.com';
    private const DEFAULTS = ['enabled' => false, 'sender' => '', 'iys' => 'NONE', 'centerSms' => 'netgsm', 'demoGift' => 0,
        'partnerCode' => '', 'optOut' => SmsCompliance::DEFAULT_OPT_OUT, 'waEnabled' => false, 'waVersion' => 'v21.0', 'waPhoneId' => '', 'waTemplate' => '', 'waLanguage' => 'tr', 'centerWa' => 'phone'];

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
            // Mesaj başına İYS türü (11/12 ticari, boş bilgilendirme): canlıda geçiş dosyası uygulanmamışsa burada eklenir.
            if (!$db->query("SHOW COLUMNS FROM phone_outbox LIKE 'iys'")->fetchColumn()) {
                $db->exec("ALTER TABLE phone_outbox ADD COLUMN IF NOT EXISTS iys varchar(4) NOT NULL DEFAULT ''");
            }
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
        CenterSlots::repair($this->db);
        try {
            $q = $this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='sms_provider'");
            $q->execute([self::ID]);
            $p = json_decode((string)$q->fetchColumn(), true);
        } catch (\PDOException) { $p = null; }
        return self::$cache = is_array($p) ? $p : [];
    }

    private function store(array $p): void
    {
        CenterSlots::repair($this->db);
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
        // Ticari iletilere eklenen ücretsiz ret satırı (ör. "Ret: iys.org.tr" veya "RET yazip 3XXX'e gonderin").
        if (isset($b->optOut)) {
            $opt = SmsCompliance::clean($str($b->optOut, 60));
            if ($opt !== '' && !SmsCompliance::hasOptOut($opt)) throw new RuntimeException('Ret satırı alıcının nasıl reddedeceğini açıkça yazmalı (ör. "Ret: iys.org.tr").', 422);
            $p['optOut'] = $opt !== '' ? $opt : SmsCompliance::DEFAULT_OPT_OUT;
        }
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
    public function sendSms(string $phone, string $text, string $reference = '', string $iys = ''): array
    {
        $s = $this->settings();
        $text = SmsCompliance::clean($text);
        $plan = self::plan($text);
        // İYS süzgeci mesaj başına: bilgilendirme (hatırlatma, şifre, onam, ödeme) her zaman NONE; ticari ileti merkezin seçtiği
        // İYS kontrolüyle gider. Uygulama ticari iletiyi zaten yalnız ticari onayı (İYS) olan alıcıya kuyruğa alır.
        $filter = in_array($iys, SmsCompliance::COMMERCIAL, true) ? $s['iys'] : 'NONE';
        $body = ['sender' => $s['sender'], 'messages' => [['text' => $text, 'recipient' => self::msisdn($phone)]], 'encoding' => $plan['encoding'], 'iysFilter' => $filter, 'appName' => 'VetZimo'];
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
     * Yolu VetZimo SMS olan kliniklerin telefon kuyruğunda kalmış SMS'lerini VetZimo'ya taşır (zamanlanmış görev her
     * çalışmada çağırır). Yalnız telefonda bekleyen mesajı olan ve VetZimo yolunda olabilecek bayilere bakılır.
     * @return int taşınan mesaj
     */
    public function heal(int $now, int $maxPartners = 500): int
    {
        self::schema($this->db);
        $ready = $this->ready();
        try {
            // VetZimo SMS'te bekleyip yolu telefona dönen bayiler: telefon hattını açıkça seçenler ya da hizmet kapandıysa hepsi.
            $back = $this->db->query("SELECT DISTINCT partner_id FROM phone_outbox WHERE via='netgsm' AND status='queued' AND channel='sms' AND partner_id<>'".self::CENTER_PARTNER."' LIMIT 20000")->fetchAll(PDO::FETCH_COLUMN);
            if ($ready && $back) {
                $phone = $this->db->query("SELECT partner_id FROM phone_gateway WHERE settings LIKE '%\"smsViaSet\":true%' AND settings NOT LIKE '%\"smsVia\":\"vetzimo\"%'")->fetchAll(PDO::FETCH_COLUMN);
                $back = array_values(array_intersect($back, $phone));
            }
            $waiting = [];
            if ($ready) {
                // Telefonda bekleyip yolu VetZimo olan bayiler: SMS kredisi olanlar ya da VetZimo'yu açıkça seçenler (kesin karar smsVia ile).
                $waiting = $this->db->query("SELECT DISTINCT partner_id FROM phone_outbox WHERE via='' AND status='queued' AND channel='sms' LIMIT 20000")->fetchAll(PDO::FETCH_COLUMN);
                if ($waiting) {
                    $credit = $this->db->query("SELECT partner_id FROM clinic_addon_ledger WHERE kind='".AddonPackages::VSMS."' GROUP BY partner_id HAVING SUM(delta)>0")->fetchAll(PDO::FETCH_COLUMN);
                    $chosen = $this->db->query("SELECT partner_id FROM phone_gateway WHERE settings LIKE '%\"smsViaSet\":true%' AND settings LIKE '%\"smsVia\":\"vetzimo\"%'")->fetchAll(PDO::FETCH_COLUMN);
                    // Merkez mesajı bekleyen hat bayileri de (kredi gerekmez).
                    $center = $this->db->query("SELECT DISTINCT partner_id FROM phone_outbox WHERE via='' AND status='queued' AND channel='sms' AND source='center' LIMIT 1000")->fetchAll(PDO::FETCH_COLUMN);
                    $waiting = array_values(array_intersect($waiting, array_unique(array_merge($credit, $chosen, $center))));
                }
            }
        } catch (\PDOException) { return 0; }
        $candidates = array_values(array_unique(array_merge($back, $waiting)));
        shuffle($candidates);
        $gw = new PhoneGateway($this->db); $moved = 0;
        foreach (array_slice($candidates, 0, $maxPartners) as $partner) {
            try { $moved += $gw->healQueue((string)$partner, $now); } catch (\Throwable $e) { error_log('VetZimo sms heal: '.get_class($e)); }
        }
        return $moved;
    }

    /**
     * Toplu mesaj / kampanya hız sınırı (VetZimo SMS): aynı metnin kısa sürede yüzlerce numaraya gitmesi operatör ve telefonların
     * istenmeyen ileti süzgecine takılır. Bayi başına dakikada ve saatte en çok bu kadar toplu mesaj çıkar; şifre, onam ve
     * hatırlatmalar (öncelik 0-1) bu sınıra takılmaz. 1000 kişilik gönderim birkaç saate yayılır.
     */
    public const BULK_PER_MINUTE = 12;
    public const BULK_PER_HOUR = 300;

    /** Bayinin şu an gönderebileceği toplu mesaj sayısı (son 1 dakika ve son 1 saatte çıkanlara göre). */
    public function bulkRoom(string $partner, int $now): int
    {
        $q = $this->db->prepare("SELECT COALESCE(SUM(claimed_at>=?),0) m, COUNT(*) h FROM phone_outbox WHERE partner_id=? AND via='netgsm' AND priority>1 AND status IN ('claimed','sent','unknown','failed') AND claimed_at>=?");
        $q->execute([$now - 60, $partner, $now - 3600]);
        $r = $q->fetch(PDO::FETCH_ASSOC) ?: ['m' => 0, 'h' => 0];
        return max(0, min(self::BULK_PER_MINUTE - (int)$r['m'], self::BULK_PER_HOUR - (int)$r['h']));
    }

    /** Tüm bayilerin toplamında dakikada en çok toplu mesaj (Netgsm başlık itibarı / operatör hız süzgeci). */
    public const GLOBAL_BULK_PER_MINUTE = 400;

    public function globalBulkRoom(int $now): int
    {
        $q = $this->db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE via='netgsm' AND priority>1 AND status IN ('claimed','sent','unknown','failed') AND claimed_at>=?");
        $q->execute([$now - 60]);
        return max(0, self::GLOBAL_BULK_PER_MINUTE - (int)$q->fetchColumn());
    }

    /**
     * Sağlayıcıyla gidecek kuyruk kayıtlarını gönderir. Öncelikli işler (onam/onay bağlantısı, şifre, sohbet yanıtı, merkez
     * mesajı) hemen; hatırlatma ve toplu mesajlar kliniğin gönderim penceresinde gider. Aynı anda tek süreç çalışır.
     * @return int gönderilen
     */
    public function dispatch(int $now, int $limit = 300, float $seconds = 0): int
    {
        $stopAt = $seconds > 0 ? microtime(true) + $seconds : 0;
        self::schema($this->db);
        $name = 'vz-netgsm-dispatch-'.substr(md5((string)$this->db->query('SELECT DATABASE()')->fetchColumn()), 0, 8);
        $lock = $this->db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([$name]);
        if ((int)$lock->fetchColumn() !== 1) return 0;
        $sent = 0;
        try {
            $gw = new PhoneGateway($this->db);
            $settings = []; $today = []; $pace = [];
            $cap = max(1, min(1000, $limit * 3));
            // Öncelikli işler (ve merkez mesajları) önce; ardından her bayinin hatırlatma/toplu mesajları bayi bazında seçilir.
            // Böylece penceresi kapalı ya da günlük sınırı dolmuş bir bayinin binlerce bekleyen mesajı diğer bayileri sıradan atmaz.
            $q = $this->db->prepare("SELECT * FROM phone_outbox WHERE via IN ('netgsm','wacloud') AND status='queued' AND not_before<=? AND (priority=0 OR partner_id=?) ORDER BY priority,id LIMIT ".$cap);
            $q->execute([$now, self::CENTER_PARTNER]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $pp = $this->db->prepare("SELECT DISTINCT partner_id FROM phone_outbox WHERE via IN ('netgsm','wacloud') AND status='queued' AND priority>0 AND not_before<=? AND partner_id<>? LIMIT 5000");
            $pp->execute([$now, self::CENTER_PARTNER]);
            $partners = $pp->fetchAll(PDO::FETCH_COLUMN);
            shuffle($partners);
            $globalRoom = $this->globalBulkRoom($now);
            foreach ($partners as $p) {
                if (count($rows) >= $cap) break;
                $settings[$p] ??= $gw->settings($p);
                if (PhoneGateway::untilWindow($settings[$p], $now, 1) > 0) continue;
                $d = $this->db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=? AND via='netgsm' AND priority>0 AND status IN ('claimed','sent','unknown') AND claimed_at>=? AND NOT (source='bulk' AND source_ref LIKE 'kvkk:%')");
                $d->execute([$p, PhoneGateway::dayStart($now)]);
                $today[$p] = (int)$d->fetchColumn();
                // Hatırlatmalar (öncelik 1: randevu, aşı, doğum günü) günlük sınıra takılmaz, toplu mesajdan önce gider; günlük sınır
                // yalnız toplu mesaj/kampanyayı (öncelik 2) keser. Böylece kampanya hatırlatmaların hakkını tüketemez.
                $r = $this->db->prepare("SELECT * FROM phone_outbox WHERE partner_id=? AND via IN ('netgsm','wacloud') AND status='queued' AND priority=1 AND not_before<=? ORDER BY id LIMIT ".max(1, $cap - count($rows)));
                $r->execute([$p, $now]);
                array_push($rows, ...$r->fetchAll(PDO::FETCH_ASSOC));
                // KVKK onay kampanyası kendi "günlük gönderim sayısı" ile sınırlıdır (klinik kampanyada ayarlar); "günde en fazla SMS"
                // ayarı ona uygulanmaz. Diğer toplu mesajlar o ayara uyar.
                // Spam koruması: toplu mesaj + kampanya birlikte dakikalık/saatlik hızı aşamaz. Kliniğin elle gönderdiği toplu mesaj
                // kampanyanın önüne geçer; kampanya kalan hakla, kaldığı yerden sürer.
                // Toplu mesaj ve kampanya yalnız 09:00-20:00 (yasal saat) ve kliniğin penceresinde; tüm bayilerin toplamı da
                // dakikalık küresel sınırı aşamaz (yüzlerce bayi aynı anda gönderse bile Netgsm başlığı spam puanı almaz).
                if (PhoneGateway::untilWindow($settings[$p], $now, 2) > 0) continue;
                $pace[$p] = min($this->bulkRoom($p, $now), $globalRoom - count(array_filter($rows, static fn($x) => (int)$x['priority'] > 1)));
                if ($pace[$p] <= 0) continue;
                $room = min($cap - count($rows), (int)$settings[$p]['smsPerDay'] - $today[$p] - count(array_filter($rows, static fn($x) => $x['partner_id'] === $p && (int)$x['priority'] === 1)), $pace[$p]);
                if ($room > 0) {
                    $b = $this->db->prepare("SELECT * FROM phone_outbox WHERE partner_id=? AND via IN ('netgsm','wacloud') AND status='queued' AND priority>1 AND NOT (source='bulk' AND source_ref LIKE 'kvkk:%') AND not_before<=? ORDER BY priority,id LIMIT ".(int)$room);
                    $b->execute([$p, $now]);
                    array_push($rows, ...$b->fetchAll(PDO::FETCH_ASSOC));
                }
                $kRoom = min($pace[$p] - count(array_filter($rows, static fn($x) => $x['partner_id'] === $p && (int)$x['priority'] > 1 && $x['via'] === 'netgsm')), $cap - count($rows));
                if ($kRoom <= 0) continue;
                $k = $this->db->prepare("SELECT * FROM phone_outbox WHERE partner_id=? AND via='netgsm' AND status='queued' AND priority>1 AND source='bulk' AND source_ref LIKE 'kvkk:%' AND not_before<=? ORDER BY id LIMIT ".(int)$kRoom);
                $k->execute([$p, $now]);
                array_push($rows, ...$k->fetchAll(PDO::FETCH_ASSOC));
            }
            $ready = $this->ready();
            foreach ($rows as $row) {
                if ($sent >= $limit || ($stopAt && microtime(true) > $stopAt)) break;
                // VetZimo SMS hizmeti kapalıyken mesaj başarısız sayılmaz: sırada kalır (telefon bağlıysa heal() telefona taşır).
                if ($row['via'] === 'netgsm' && !$ready) continue;
                if ($row['expires_at'] !== null && (int)$row['expires_at'] <= $now) { $gw->complete($row, 'expired', 'Zamanında gönderilemedi.', $now); continue; }
                if ((int)$row['priority'] > 0 && $row['partner_id'] !== self::CENTER_PARTNER) {
                    // Hatırlatma ve toplu mesajlar telefon hattıyla aynı kurallara uyar: günlük gönderim penceresi ve günde en fazla SMS
                    // (KVKK kampanyası hariç: onun sınırı kampanyanın günlük sayısıdır).
                    // Öncelikli işler (deneme, onam/onay, şifre, sohbet yanıtı) beklemeden gider ve sınıra takılmaz.
                    $p = $row['partner_id'];
                    $settings[$p] ??= $gw->settings($p);
                    if (PhoneGateway::untilWindow($settings[$p], $now, (int)$row['priority'] === 1 ? 1 : 2) > 0) continue;
                    if ($row['via'] === 'netgsm') {
                        if (!isset($today[$p])) {
                            $d = $this->db->prepare("SELECT COUNT(*) FROM phone_outbox WHERE partner_id=? AND via='netgsm' AND priority>0 AND status IN ('claimed','sent','unknown') AND claimed_at>=? AND NOT (source='bulk' AND source_ref LIKE 'kvkk:%')");
                            $d->execute([$p, PhoneGateway::dayStart($now)]);
                            $today[$p] = (int)$d->fetchColumn();
                        }
                        if ((int)$row['priority'] > 1 && $today[$p] >= (int)$settings[$p]['smsPerDay'] && !($row['source'] === 'bulk' && str_starts_with((string)$row['source_ref'], 'kvkk:'))) continue;
                        // Toplu mesaj hız sınırı (istenmeyen ileti süzgecine takılmamak için yavaş ve dağıtılmış gönderim).
                        if ((int)$row['priority'] > 1) { $pace[$p] ??= $this->bulkRoom($p, $now); if ($pace[$p] <= 0) continue; }
                    }
                }
                $u = $this->db->prepare("UPDATE phone_outbox SET status='claimed',device_id=?,claimed_at=? WHERE id=? AND status='queued'");
                $u->execute([$row['via'], $now, $row['id']]);
                if ($u->rowCount() !== 1) continue;
                // Yol değişiminde taşınan mesaj iki kez gitmesin: aynı alıcıya aynı metin zaten gittiyse/gidiyorsa kapatılır.
                if ($row['partner_id'] !== self::CENTER_PARTNER && ($dup = $gw->duplicateOf($row))) { $gw->closeDuplicate($row, $dup, $now); continue; }
                if ((int)$row['priority'] > 1 && $row['via'] === 'netgsm' && isset($pace[$row['partner_id']])) $pace[$row['partner_id']]--;
                if ((int)$row['priority'] > 0 && $row['via'] === 'netgsm' && isset($today[$row['partner_id']]) && !($row['source'] === 'bulk' && str_starts_with((string)$row['source_ref'], 'kvkk:'))) $today[$row['partner_id']]++;
                $text = $row['body'];
                if ($row['via'] === 'netgsm' && $row['partner_id'] !== self::CENTER_PARTNER) {
                    $settings[$row['partner_id']] ??= $gw->settings($row['partner_id']);
                    if ($settings[$row['partner_id']]['smsAscii']) $text = PhoneGateway::gsm($text);
                }
                $r = $row['via'] === 'wacloud' ? $this->sendWhatsApp($row['phone'], $text) : $this->sendSms($row['phone'], $text, 'vz'.$row['id'], (string)($row['iys'] ?? ''));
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

    /** Netgsm alıcı biçimi: başında + olmadan 905XXXXXXXXX (operatör tarafında "geçersiz numara" sayılmasın). */
    public static function msisdn(string $phone): string
    {
        $d = preg_replace('/\D/', '', $phone);
        if (preg_match('/\A(?:0090|090|90|0)?(5\d{9})\z/', $d, $m)) return '90'.$m[1];
        return $d;
    }

    /** Operatörün iletilmedi gerekçesini Türkçe açıklar; ham kod parantezde kalır. */
    public static function failText(string $code): string
    {
        $c = strtoupper(trim($code));
        $tr = match ($c) {
            '' => 'operatör teslim edemedi',
            'INVALID_NUMBER' => 'numara geçersiz ya da hiçbir operatörde kayıtlı değil (yanlış yazılmış, kapatılmış veya sabit hat olabilir)',
            'EXPIRED', 'TIMEOUT' => 'telefon geçerlilik süresi boyunca kapalı/kapsama dışı kaldı',
            'BLACKLIST', 'BLACKLISTED', 'BLOCKED' => 'alıcı numara ileti almayı engellemiş',
            'REJECTED_IYS', 'IYS' => 'alıcının İYS ret kaydı var',
            'OPERATOR_ERROR', 'SYSTEM_ERROR' => 'operatör tarafında geçici hata',
            default => '',
        };
        return $tr === '' ? $code : $tr.($c !== '' ? ' ('.$c.')' : '');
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
                $job = (string)($r['jobId'] ?? '');
                $u->execute([$st, $st, mb_substr('İletilmedi: '.self::failText((string)($r['failReason'] ?? '')), 0, 300), $job]);
                $updated += $u->rowCount();
                if ($st === 'NOT_DELIVERED' && $job !== '') {
                    // Operatör teslim edemedi: alıcıya ulaşmayan SMS'in kredisi bayiye iade edilir (bir kez).
                    $c = $this->db->prepare("SELECT partner_id,charge FROM phone_outbox WHERE via='netgsm' AND ext_id=? AND charge<>'' AND dlr='NOT_DELIVERED'");
                    $c->execute([$job]);
                    foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $row) (new AddonPackages($this->db))->refundUnits($row['partner_id'], AddonPackages::VSMS, $row['charge'], $now);
                }
            }
        }
        return $updated;
    }

    // ───────────────────────────── detaylı inceleme ─────────────────────────────
    /** Rapor durumları: kuyruk durumu + operatör iletim raporu tek bir duruma indirgenir. */
    public const STATES = ['delivered', 'sent', 'not_delivered', 'pending', 'failed', 'expired', 'cancelled'];
    private const STATE_SQL = "CASE WHEN o.status IN ('queued','claimed') THEN 'pending'
        WHEN o.status IN ('sent','unknown') AND o.dlr='NOT_DELIVERED' THEN 'not_delivered'
        WHEN o.status IN ('sent','unknown') AND o.dlr='DELIVERED' THEN 'delivered'
        WHEN o.status IN ('sent','unknown') THEN 'sent' ELSE o.status END";
    /** Krediden düşülmüş sayılan (gönderilmiş ya da gönderilmek üzere ayrılmış) kayıt. */
    private const CHARGED_SQL = "o.charge<>'' AND o.status IN ('queued','claimed','sent','unknown') AND o.dlr<>'NOT_DELIVERED'";
    private const TZ = 10800; // Türkiye saati (UTC+3, yaz saati uygulaması yok)

    /**
     * Merkezden giden (Netgsm / WhatsApp Business) mesajların detaylı incelemesi: tarih, bayi, numara, durum, kanal ve kaynağa
     * göre süzülür; toplamlar, günlük ve aylık seri, bayi bazında kredi (yüklenen, gönderilen, bekleyen, iade, kalan) ve
     * kredi defteri ile kuyruk kayıtlarının mutabakatı döner. Gönderilmeyen mesajın kredisi düşülmüş sayılmaz.
     */
    public function report(array $f, int $now): array
    {
        self::schema($this->db);
        $this->reportIndex();
        $day = static fn(int $t): string => gmdate('Y-m-d', $t + self::TZ);
        $start = static function (string $d): ?int {
            if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
            return gmmktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]) - self::TZ;
        };
        $today = $start($day($now));
        $from = $start((string)($f['from'] ?? '')) ?? $start(substr($day($now), 0, 8).'01');
        $to = $start((string)($f['to'] ?? '')) ?? $today;
        if ($to < $from) [$from, $to] = [$to, $from];
        if ($to - $from > 400 * 86400) $from = $to - 400 * 86400;
        $until = $to + 86400;

        $where = ["o.via IN ('netgsm','wacloud')"]; $args = [];
        $partner = is_string($f['partner'] ?? null) ? mb_substr(trim($f['partner']), 0, 80) : '';
        if ($partner === 'center') $partner = self::CENTER_PARTNER;
        if ($partner !== '') { $where[] = 'o.partner_id=?'; $args[] = $partner; }
        $digits = preg_replace('/\D/', '', (string)($f['phone'] ?? '')) ?? '';
        if (strlen($digits) > 10) $digits = substr($digits, -10);
        if (strlen($digits) >= 4) { $where[] = 'o.phone LIKE ?'; $args[] = '%'.$digits; } else $digits = '';
        $channel = in_array($f['channel'] ?? '', ['sms', 'whatsapp'], true) ? $f['channel'] : '';
        if ($channel !== '') { $where[] = 'o.channel=?'; $args[] = $channel; }
        $source = in_array($f['source'] ?? '', ['reminder', 'bulk', 'inbox', 'test', 'manual', 'center'], true) ? $f['source'] : '';
        if ($source !== '') { $where[] = 'o.source=?'; $args[] = $source; }
        $base = implode(' AND ', $where);
        $range = $base.' AND o.created_at>=? AND o.created_at<?';
        $rangeArgs = [...$args, $from, $until];
        $state = in_array($f['state'] ?? '', [...self::STATES, 'ok', 'bad'], true) ? $f['state'] : '';
        $stateWhere = match ($state) {
            '' => '', 'ok' => " AND (".self::STATE_SQL.") IN ('delivered','sent')",
            'bad' => " AND (".self::STATE_SQL.") IN ('not_delivered','failed','expired','cancelled')",
            default => ' AND ('.self::STATE_SQL.')='.$this->db->quote($state),
        };
        $run = function (string $sql, array $a): array { $q = $this->db->prepare($sql); $q->execute($a); return $q->fetchAll(PDO::FETCH_ASSOC); };
        $blank = static fn(): array => array_fill_keys(self::STATES, 0);
        $credit = "SUM(IF(".self::CHARGED_SQL." AND o.status IN ('sent','unknown'),o.units,0))";

        // Toplamlar (süzgeçteki aralık): mesaj adedi, SMS parçası, kredi.
        $totals = ['count' => $blank(), 'units' => $blank(), 'messages' => 0, 'parts' => 0, 'creditSpent' => 0, 'creditPending' => 0, 'creditRefunded' => 0];
        foreach ($run('SELECT '.self::STATE_SQL." st,COUNT(*) n,COALESCE(SUM(o.units),0) u,COALESCE($credit,0) c,
                COALESCE(SUM(IF(".self::CHARGED_SQL." AND o.status IN ('queued','claimed'),o.units,0)),0) p,
                COALESCE(SUM(IF(o.charge<>'' AND NOT (".self::CHARGED_SQL."),o.units,0)),0) r
                FROM phone_outbox o WHERE $range GROUP BY st", $rangeArgs) as $r) {
            if (!isset($totals['count'][$r['st']])) continue;
            $totals['count'][$r['st']] += (int)$r['n']; $totals['units'][$r['st']] += (int)$r['u'];
            $totals['messages'] += (int)$r['n']; $totals['parts'] += (int)$r['u'];
            $totals['creditSpent'] += (int)$r['c']; $totals['creditPending'] += (int)$r['p']; $totals['creditRefunded'] += (int)$r['r'];
        }

        // Günlük seri (aralıktaki her gün) ve son 12 ayın aylık serisi (aralığın son ayına kadar).
        $series = function (string $fmt, int $a, int $b) use ($run, $base, $args, $blank, $credit): array {
            $out = [];
            foreach ($run("SELECT DATE_FORMAT(DATE_ADD('1970-01-01',INTERVAL o.created_at+".self::TZ." SECOND),'$fmt') k,".self::STATE_SQL." st,
                    COUNT(*) n,COALESCE(SUM(o.units),0) u,COALESCE($credit,0) c FROM phone_outbox o WHERE $base AND o.created_at>=? AND o.created_at<? GROUP BY k,st", [...$args, $a, $b]) as $r) {
                $out[$r['k']] ??= ['count' => $blank(), 'units' => 0, 'credit' => 0];
                if (isset($out[$r['k']]['count'][$r['st']])) $out[$r['k']]['count'][$r['st']] += (int)$r['n'];
                $out[$r['k']]['units'] += (int)$r['u']; $out[$r['k']]['credit'] += (int)$r['c'];
            }
            return $out;
        };
        $daily = [];
        $got = $series('%Y-%m-%d', $from, $until);
        for ($t = $to; $t >= $from; $t -= 86400) { $k = $day($t); $daily[] = ['day' => $k] + ($got[$k] ?? ['count' => $blank(), 'units' => 0, 'credit' => 0]); }
        [$y, $m] = array_map('intval', explode('-', $day($to)));
        $monthStart = static fn(int $y, int $m): int => gmmktime(0, 0, 0, $m, 1, $y) - self::TZ;
        $got = $series('%Y-%m', $monthStart($y, $m - 11), $monthStart($y, $m + 1));
        $monthly = [];
        for ($i = 0; $i < 12; $i++) { $k = gmdate('Y-m', gmmktime(0, 0, 0, $m - $i, 1, $y)); $monthly[] = ['month' => $k] + ($got[$k] ?? ['count' => $blank(), 'units' => 0, 'credit' => 0]); }

        // Bugün / bu ay / tüm zamanlar (tarih süzgecinden bağımsız; diğer süzgeçler geçerli).
        $mNow = $monthStart((int)gmdate('Y', $now + self::TZ), (int)gmdate('n', $now + self::TZ));
        $sent = "o.status IN ('sent','unknown') AND o.dlr<>'NOT_DELIVERED'";
        $bad = "(o.status IN ('failed','expired','cancelled') OR o.dlr='NOT_DELIVERED')";
        $p = $run("SELECT
            COUNT(CASE WHEN o.created_at>=? AND $sent THEN 1 END) ds, COALESCE(SUM(CASE WHEN o.created_at>=? AND $sent THEN o.units END),0) du, COUNT(CASE WHEN o.created_at>=? AND $bad THEN 1 END) db,
            COUNT(CASE WHEN o.created_at>=? AND $sent THEN 1 END) ms, COALESCE(SUM(CASE WHEN o.created_at>=? AND $sent THEN o.units END),0) mu, COUNT(CASE WHEN o.created_at>=? AND $bad THEN 1 END) mb,
            COUNT(CASE WHEN $sent THEN 1 END) als, COALESCE(SUM(CASE WHEN $sent THEN o.units END),0) alu, COUNT(CASE WHEN $bad THEN 1 END) alb,
            COUNT(CASE WHEN o.status IN ('queued','claimed') THEN 1 END) q
            FROM phone_outbox o WHERE $base", [$today, $today, $today, $mNow, $mNow, $mNow, ...$args])[0];
        $periods = ['today' => ['sent' => (int)$p['ds'], 'units' => (int)$p['du'], 'bad' => (int)$p['db']],
            'month' => ['sent' => (int)$p['ms'], 'units' => (int)$p['mu'], 'bad' => (int)$p['mb']],
            'all' => ['sent' => (int)$p['als'], 'units' => (int)$p['alu'], 'bad' => (int)$p['alb']], 'queued' => (int)$p['q']];

        // Bayi bazında kredi (defter) ve aralıktaki gönderimler.
        $partners = [];
        $lw = $partner !== '' ? ' AND partner_id=?' : '';
        try {
            foreach ($run("SELECT partner_id,
                    COALESCE(SUM(IF(delta>0 AND ref NOT LIKE 'refund:%',delta,0)),0) loaded,
                    COALESCE(SUM(IF(delta<0 AND ref NOT LIKE 'use:%',-delta,0)),0) removed,
                    COALESCE(SUM(IF(ref LIKE 'use:%',-delta,0)),0) used,
                    COALESCE(SUM(IF(ref LIKE 'refund:%',delta,0)),0) refunded,
                    COALESCE(SUM(delta),0) balance
                    FROM clinic_addon_ledger WHERE kind='vsms'$lw GROUP BY partner_id", $partner !== '' ? [$partner] : []) as $r) {
                $partners[$r['partner_id']] = array_map('intval', array_diff_key($r, ['partner_id' => 1]));
            }
        } catch (\PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }
        foreach ($run("SELECT o.partner_id,SUM(o.units) u FROM phone_outbox o WHERE o.via='netgsm' AND o.status IN ('queued','claimed') AND o.charge<>''".($partner !== '' ? ' AND o.partner_id=?' : '').' GROUP BY o.partner_id', $partner !== '' ? [$partner] : []) as $r) {
            $partners[$r['partner_id']] ??= ['loaded' => 0, 'removed' => 0, 'used' => 0, 'refunded' => 0, 'balance' => 0];
            $partners[$r['partner_id']]['pending'] = (int)$r['u'];
        }
        $inRange = [];
        foreach ($run('SELECT o.partner_id,'.self::STATE_SQL." st,COUNT(*) n,COALESCE(SUM(o.units),0) u FROM phone_outbox o WHERE $range GROUP BY o.partner_id,st", $rangeArgs) as $r) {
            $inRange[$r['partner_id']] ??= ['count' => $blank(), 'units' => 0];
            if (isset($inRange[$r['partner_id']]['count'][$r['st']])) $inRange[$r['partner_id']]['count'][$r['st']] += (int)$r['n'];
            $inRange[$r['partner_id']]['units'] += (int)$r['u'];
        }

        // Mutabakat: son 90 günde krediden düşülen her mesaj için defterdeki net düşüm (düşüm − iade), kuyruktaki
        // gönderilmiş/bekleyen kayıtların parça toplamına eşit olmalı. Fark varsa bayi satırında gösterilir.
        $since = $now - 90 * 86400;
        $check = [];
        try {
            foreach ($run("SELECT u.partner_id,SUM(-u.delta)-COALESCE(SUM(r.delta),0) net FROM clinic_addon_ledger u
                    LEFT JOIN clinic_addon_ledger r ON r.partner_id=u.partner_id AND r.ref=CONCAT('refund:',SUBSTRING(u.ref,5))
                    WHERE u.kind='vsms' AND u.created_at>=? AND u.ref LIKE 'use:nsms:%'".($partner !== '' ? ' AND u.partner_id=?' : '').' GROUP BY u.partner_id',
                    $partner !== '' ? [$since, $partner] : [$since]) as $r) $check[$r['partner_id']] = ['ledger' => (int)$r['net'], 'queue' => 0];
            foreach ($run("SELECT o.partner_id,SUM(o.units) u FROM phone_outbox o JOIN clinic_addon_ledger u ON u.partner_id=(o.partner_id COLLATE utf8mb4_bin) AND u.ref=CONCAT('use:',o.charge)
                    WHERE o.via='netgsm' AND ".self::CHARGED_SQL." AND o.created_at>=? AND u.created_at>=?".($partner !== '' ? ' AND o.partner_id=?' : '').' GROUP BY o.partner_id',
                    $partner !== '' ? [$since - 90 * 86400, $since, $partner] : [$since - 90 * 86400, $since]) as $r) {
                $check[$r['partner_id']] ??= ['ledger' => 0, 'queue' => 0];
                $check[$r['partner_id']]['queue'] = (int)$r['u'];
            }
        } catch (\PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }

        $ids = array_values(array_unique([...array_keys($partners), ...array_keys($inRange)]));
        $names = $this->partnerNames($ids);
        $rows = [];
        $sum = ['loaded' => 0, 'spent' => 0, 'pending' => 0, 'refunded' => 0, 'left' => 0, 'available' => 0];
        foreach ($ids as $id) {
            $l = ($partners[$id] ?? []) + ['loaded' => 0, 'removed' => 0, 'used' => 0, 'refunded' => 0, 'balance' => 0, 'pending' => 0];
            $spent = $l['used'] - $l['refunded'] - $l['pending'];
            $c = $check[$id] ?? ['ledger' => 0, 'queue' => 0];
            $row = ['id' => $id, 'name' => $id === self::CENTER_PARTNER ? 'VetZimo merkez' : ($names[$id] ?? $id), 'center' => $id === self::CENTER_PARTNER,
                'loaded' => $l['loaded'], 'removed' => $l['removed'], 'spent' => $spent, 'pending' => $l['pending'], 'refunded' => $l['refunded'],
                'left' => $l['balance'] + $l['pending'], 'available' => $l['balance'],
                'range' => $inRange[$id] ?? ['count' => $blank(), 'units' => 0], 'mismatch' => $c['ledger'] - $c['queue']];
            $rows[] = $row;
            foreach ($sum as $k => $_) $sum[$k] += $row[$k];
        }
        usort($rows, static fn($a, $b) => [$b['range']['units'], $b['spent'], $b['left']] <=> [$a['range']['units'], $a['spent'], $a['left']]);
        $mismatch = array_values(array_filter($rows, static fn($r) => $r['mismatch'] !== 0));

        // Mesaj listesi (sayfalı, en yeni üstte).
        $size = 50;
        $total = (int)$run("SELECT COUNT(*) n FROM phone_outbox o WHERE $range$stateWhere", $rangeArgs)[0]['n'];
        $pages = max(1, (int)ceil($total / $size));
        $page = max(1, min($pages, (int)($f['page'] ?? 1)));
        $list = [];
        $lr = $run('SELECT o.id,o.partner_id,o.channel,o.via,o.phone,LEFT(o.body,320) body,o.source,o.status,o.error,o.units,o.dlr,o.charge,o.created_at,o.done_at,'.self::STATE_SQL." st
            FROM phone_outbox o WHERE $range$stateWhere ORDER BY o.id DESC LIMIT $size OFFSET ".(($page - 1) * $size), $rangeArgs);
        $names += $this->partnerNames(array_diff(array_unique(array_column($lr, 'partner_id')), array_keys($names)));
        foreach ($lr as $r) {
            $d = preg_replace('/\D/', '', $r['phone']) ?? '';
            $list[] = ['id' => (int)$r['id'], 'partnerId' => $r['partner_id'] === self::CENTER_PARTNER ? 'center' : $r['partner_id'], 'partner' => $r['partner_id'] === self::CENTER_PARTNER ? 'VetZimo merkez' : ($names[$r['partner_id']] ?? $r['partner_id']),
                'channel' => $r['channel'], 'via' => $r['via'], 'phone' => strlen($d) === 12 ? '0'.substr($d, 2, 3).' '.substr($d, 5, 3).' '.substr($d, 8, 2).' '.substr($d, 10) : $r['phone'],
                'body' => $r['body'], 'source' => $r['source'], 'status' => $r['status'], 'state' => $r['st'], 'dlr' => $r['dlr'], 'error' => $r['error'], 'units' => (int)$r['units'],
                'charged' => $r['charge'] !== '', 'at' => (int)$r['created_at'], 'doneAt' => $r['done_at'] === null ? null : (int)$r['done_at']];
        }

        // Süzgeç için bayi seçenekleri: kredisi ya da merkezden gönderimi olan bayiler.
        $opts = [];
        try {
            $ids2 = $this->db->query("SELECT DISTINCT partner_id FROM clinic_addon_ledger WHERE kind='vsms' LIMIT 2000")->fetchAll(PDO::FETCH_COLUMN);
        } catch (\PDOException) { $ids2 = []; }
        $q = $this->db->prepare("SELECT DISTINCT partner_id FROM phone_outbox WHERE via IN ('netgsm','wacloud') AND created_at>=? LIMIT 2000");
        $q->execute([$now - 400 * 86400]);
        $ids2 = array_values(array_unique([...$ids2, ...$q->fetchAll(PDO::FETCH_COLUMN)]));
        $n2 = $this->partnerNames(array_diff($ids2, array_keys($names))) + $names;
        foreach ($ids2 as $id) $opts[] = ['id' => $id === self::CENTER_PARTNER ? 'center' : $id, 'name' => $id === self::CENTER_PARTNER ? 'VetZimo merkez' : ($n2[$id] ?? $id)];
        usort($opts, static fn($a, $b) => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])));

        return ['filter' => ['from' => $day($from), 'to' => $day($to), 'partner' => $partner === self::CENTER_PARTNER ? 'center' : $partner, 'phone' => $digits,
                'state' => $state, 'channel' => $channel, 'source' => $source, 'page' => $page],
            'totals' => $totals, 'periods' => $periods, 'daily' => $daily, 'monthly' => $monthly,
            'partners' => array_slice($rows, 0, 300), 'partnerCount' => count($rows), 'credit' => $sum, 'mismatch' => $mismatch,
            'list' => $list, 'total' => $total, 'pages' => $pages, 'pageSize' => $size, 'partnerOptions' => $opts, 'generatedAt' => $now];
    }

    /** @param list<string> $ids @return array<string,string> */
    private function partnerNames(array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn($i) => $i !== self::CENTER_PARTNER));
        $out = [];
        foreach (array_chunk($ids, 500) as $part) {
            $q = $this->db->prepare('SELECT id,name FROM partner_account WHERE id IN ('.implode(',', array_fill(0, count($part), '?')).')');
            $q->execute($part);
            $out += $q->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return $out;
    }

    /** Tarih aralığı sorguları için (via, created_at) indeksi; canlıda geçiş dosyası uygulanmamışsa bir kez eklenir. */
    private function reportIndex(): void
    {
        try {
            $q = $this->db->query("SHOW INDEX FROM phone_outbox WHERE Key_name='via_time'");
            if (!$q->fetch()) $this->db->exec('ALTER TABLE phone_outbox ADD KEY IF NOT EXISTS via_time (via,created_at)');
        } catch (\PDOException $e) { error_log('VetZimo sms report index: '.$e->getCode()); }
    }
}
