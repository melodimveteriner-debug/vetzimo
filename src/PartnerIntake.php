<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Ortak web sitelerinden (ör. Melodim Veteriner) gelen randevu ve evde hizmet başvurularını, bir VetZimo bayisinin
 * kayıtlarına güvenli biçimde ekler. Sunucudan sunucuya çalışır; tarayıcı kullanmaz.
 *
 * Güvenlik:
 *  - Her istek HMAC-SHA256 ile imzalıdır: YÖNTEM \n YOL+SORGU \n ZAMAN \n NONCE \n sha256(gövde). Sır en az 32 karakter.
 *  - ±5 dakika zaman penceresi + tek kullanımlık nonce (tekrar oynatma saldırısı reddedilir).
 *  - İsteğe bağlı IP izin listesi; hatalı imzalar IP başına sınırlanır (kaba kuvvet); anahtar başına dakikada en çok 60 istek.
 *  - Gövde en çok 32 KB, yalnızca JSON; yalnızca izin verilen alanlar işlenir; değerler mevcut form doğrulamalarından geçer.
 *  - Idempotency-Key: ağ kesilirse aynı başvuru iki kez kaydedilmez.
 *
 * Yapılandırma (config.php):
 *   'partnerIntake' => ['melodim' => ['secret' => '32+ karakter rastgele', 'site' => 'bayi-web-sitesi-adresi',
 *                       'label' => 'Melodim Web Sitesi', 'ips' => ['203.0.113.10']]],   // ips isteğe bağlı
 */
final class PartnerIntake
{
    private const SKEW = 300;
    private const MAX_BODY = 32768;
    private const PER_MINUTE = 60;
    private const BOOKING = ['branch', 'date', 'time', 'staff', 'name', 'phone', 'email', 'animal', 'species', 'service', 'notes', 'consent'];
    private const VISIT = ['name', 'phone', 'email', 'animal', 'species', 'branch', 'date', 'from', 'to', 'notes', 'consent', 'address_confirm',
        'province', 'district', 'neighborhood', 'street', 'building', 'floor', 'unit', 'landmark', 'address', 'title', 'alt_phone', 'latitude', 'longitude', 'pin_confirm'];
    private static bool $ready = false;

    public function __construct(private readonly PDO $db, private readonly array $config) {}

    public static function configured(array $config): bool
    {
        return !empty($config['partnerIntake']) && is_array($config['partnerIntake']);
    }

    /** İmza için kanonik metin (Melodim tarafı aynı biçimi üretir). */
    public static function canonical(string $method, string $target, string $time, string $nonce, string $body): string
    {
        return strtoupper($method) . "\n" . $target . "\n" . $time . "\n" . $nonce . "\n" . hash('sha256', $body);
    }

    public static function sign(string $secret, string $method, string $target, string $time, string $nonce, string $body): string
    {
        return hash_hmac('sha256', self::canonical($method, $target, $time, $nonce, $body), $secret);
    }

    /** index.php girişi: isteği okur, dispatch eder, JSON yanıtlar. */
    public function handle(string $method, string $target, int $now): never
    {
        $headers = [];
        foreach (['X_VZ_KEY' => 'key', 'X_VZ_TIME' => 'time', 'X_VZ_NONCE' => 'nonce', 'X_VZ_SIGN' => 'sign', 'IDEMPOTENCY_KEY' => 'idem', 'CONTENT_TYPE' => 'type'] as $server => $name) {
            $headers[$name] = (string)($_SERVER['HTTP_' . $server] ?? ($name === 'type' ? ($_SERVER['CONTENT_TYPE'] ?? '') : ''));
        }
        $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        $body = $length > self::MAX_BODY ? str_repeat('x', self::MAX_BODY + 1) : (string)file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        [$status, $payload, $extra] = $this->dispatch($method, $target, $headers, $body, (string)($_SERVER['REMOTE_ADDR'] ?? ''), $now);
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        foreach ($extra as $line) header($line);
        \reply($payload, $status);
    }

    /** @return array{0:int,1:array,2:array} durum, gövde, ek başlıklar */
    public function dispatch(string $method, string $target, array $h, string $body, string $ip, int $now): array
    {
        $cfg = $this->config['partnerIntake'][$h['key'] ?? ''] ?? null;
        $secret = is_array($cfg) ? (string)($cfg['secret'] ?? '') : '';
        if ($cfg === null || strlen($secret) < 32 || ($h['key'] ?? '') === '' || !preg_match('/\A[a-z0-9_-]{1,40}\z/D', $h['key'])) {
            return $this->fail($ip, $now, 404, 'Bulunamadı.');
        }
        $key = $h['key'];
        if (!empty($cfg['ips']) && !in_array($ip, (array)$cfg['ips'], true)) return $this->fail($ip, $now, 403, 'Erişim reddedildi.');
        if (!in_array($method, ['GET', 'POST'], true)) return [405, ['ok' => false, 'error' => 'İşlem geçersiz.'], ['Allow: GET, POST']];
        if (strlen($body) > self::MAX_BODY) return [413, ['ok' => false, 'error' => 'İstek çok büyük.', 'permanent' => true], []];
        $time = $h['time'] ?? '';
        $nonce = $h['nonce'] ?? '';
        $sign = $h['sign'] ?? '';
        if (!preg_match('/\A\d{10}\z/D', $time) || !preg_match('/\A[a-f0-9]{32}\z/D', $nonce) || !preg_match('/\A[a-f0-9]{64}\z/D', $sign)) {
            return $this->fail($ip, $now, 401, 'Kimlik doğrulanamadı.');
        }
        if (abs($now - (int)$time) > self::SKEW) return $this->fail($ip, $now, 401, 'Saat farkı çok büyük; sunucu saatlerini kontrol edin.');
        if (!hash_equals(self::sign($secret, $method, $target, $time, $nonce, $body), $sign)) return $this->fail($ip, $now, 401, 'Kimlik doğrulanamadı.');
        try {
            $this->ensure();
            // Tek kullanımlık nonce: aynı imzalı istek ikinci kez işlenmez.
            $added = $this->db->prepare('INSERT IGNORE INTO partner_intake_nonce(key_id,nonce,created) VALUES (?,?,?)');
            $added->execute([$key, $nonce, $now]);
            if ($added->rowCount() !== 1) return [409, ['ok' => false, 'error' => 'İstek daha önce işlendi.', 'permanent' => true], []];
            if (random_int(1, 40) === 1) $this->db->prepare('DELETE FROM partner_intake_nonce WHERE created<?')->execute([$now - 2 * self::SKEW]);
            $recent = $this->db->prepare('SELECT COUNT(*) FROM partner_intake_nonce WHERE key_id=? AND created>=?');
            $recent->execute([$key, $now - 60]);
            if ((int)$recent->fetchColumn() > self::PER_MINUTE) return [429, ['ok' => false, 'error' => 'Çok fazla istek.', 'permanent' => false], ['Retry-After: 30']];
            return $this->route($method, $target, $h, $body, $key, $cfg);
        } catch (RuntimeException $e) {
            $code = in_array($e->getCode(), [403, 404, 409, 422, 429, 503], true) ? (int)$e->getCode() : 500;
            if ($code === 500) error_log('partner-intake: ' . $e->getMessage());
            return [$code, ['ok' => false, 'error' => $code === 500 ? 'Geçici bir hata oluştu.' : $e->getMessage(), 'permanent' => $code < 500 && $code !== 429 && $code !== 503], []];
        } catch (Throwable $e) {
            error_log('partner-intake: ' . get_class($e) . ' ' . $e->getMessage());
            return [500, ['ok' => false, 'error' => 'Geçici bir hata oluştu.', 'permanent' => false], []];
        }
    }

    /** Başarısız kimlik denemesi: IP başına sınırlanır; ayrıntı sızdırılmaz. */
    private function fail(string $ip, int $now, int $status, string $message): array
    {
        try {
            (new DealerLogin($this->db, (string)($this->config['rateSecret'] ?? '')))->throttle('partner-intake-fail:' . $ip, $now);
        } catch (RuntimeException $e) {
            return [429, ['ok' => false, 'error' => 'Çok fazla hatalı deneme.', 'permanent' => false], ['Retry-After: 900']];
        } catch (Throwable) {
        }
        return [$status, ['ok' => false, 'error' => $message, 'permanent' => $status !== 429], []];
    }

    private function ensure(): void
    {
        if (self::$ready) return;
        try {
            $this->db->query('SELECT 1 FROM partner_intake_log LIMIT 0')->closeCursor();
            $this->db->query('SELECT 1 FROM partner_intake_nonce LIMIT 0')->closeCursor();
        } catch (PDOException) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS partner_intake_nonce (key_id VARCHAR(40) CHARACTER SET ascii NOT NULL, nonce CHAR(32) CHARACTER SET ascii NOT NULL,
                created INT UNSIGNED NOT NULL, PRIMARY KEY (key_id,nonce), KEY created (created)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->db->exec("CREATE TABLE IF NOT EXISTS partner_intake_log (key_id VARCHAR(40) CHARACTER SET ascii NOT NULL, idem CHAR(64) CHARACTER SET ascii NOT NULL,
                kind VARCHAR(20) CHARACTER SET ascii NOT NULL, status SMALLINT NOT NULL DEFAULT 0, response TEXT NOT NULL, created INT UNSIGNED NOT NULL,
                PRIMARY KEY (key_id,idem), KEY created (created)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        self::$ready = true;
    }

    private function route(string $method, string $target, array $h, string $body, string $key, array $cfg): array
    {
        $path = (string)parse_url($target, PHP_URL_PATH);
        parse_str((string)parse_url($target, PHP_URL_QUERY), $query);
        $web = new WebBuilder($this->db, $this->config);
        $site = $web->publicSite((string)($cfg['site'] ?? ''));
        if (!$site) throw new RuntimeException('Bayi web sitesi yayında değil.', 503);
        $partner = (string)$site['partner_id'];
        $draft = WebBuilder::decode((string)$site['snapshot']);
        $booking = new WebBooking($this->db, $web);
        $visits = new HomeVisit($this->db, $this->config);
        $label = mb_substr(trim((string)($cfg['label'] ?? 'Web Sitesi')), 0, 40) ?: 'Web Sitesi';
        $action = substr($path, strlen('/api/partner-intake/'));

        if ($method === 'GET') {
            return match ($action) {
                'info' => [200, ['ok' => true] + $this->info($web, $booking, $visits, $site, $draft, $partner), []],
                'slots' => [200, ['ok' => true] + $this->slots($booking, $site, $draft, $query), []],
                'locations' => [200, ['ok' => true, 'items' => $this->locations($query)], []],
                // Hayvan ilanları: bayinin tüm şubelerinden web yayın izni olan etkin ilanlar (dış site eşitler).
                'listings' => [200, ['ok' => true] + (new PetListings($this->db, $this->config))->feed($partner, time(), (int)($query['page'] ?? 1)), []],
                'listing-photo' => [200, ['ok' => true] + $this->listingPhoto($partner, (string)($query['id'] ?? '')), []],
                default => throw new RuntimeException('Bulunamadı.', 404),
            };
        }
        if (!in_array($action, ['appointment', 'home-visit'], true)) throw new RuntimeException('Bulunamadı.', 404);
        if (!str_contains(strtolower($h['type'] ?? ''), 'application/json')) throw new RuntimeException('İçerik türü JSON olmalı.', 422);
        try {
            $data = json_decode($body, true, 6, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('Geçersiz JSON.', 422);
        }
        if (!is_array($data)) throw new RuntimeException('Geçersiz JSON.', 422);
        $idem = $h['idem'] ?? '';
        if ($idem !== '' && !preg_match('/\A[A-Za-z0-9_-]{16,64}\z/D', $idem)) throw new RuntimeException('Idempotency-Key geçersiz.', 422);
        $idemKey = $idem === '' ? '' : hash('sha256', $idem);
        if ($idemKey !== '') {
            $reserve = $this->db->prepare('INSERT IGNORE INTO partner_intake_log(key_id,idem,kind,status,response,created) VALUES (?,?,?,0,?,?)');
            $reserve->execute([$key, $idemKey, $action, '', time()]);
            if ($reserve->rowCount() !== 1) {
                $old = $this->db->prepare('SELECT status,response FROM partner_intake_log WHERE key_id=? AND idem=?');
                $old->execute([$key, $idemKey]);
                $row = $old->fetch();
                if ($row && (int)$row['status'] === 200) return [200, (json_decode((string)$row['response'], true) ?: ['ok' => true]) + ['replay' => true], ['Idempotent-Replay: true']];
                throw new RuntimeException('Aynı başvuru işleniyor; kısa süre sonra yeniden deneyin.', 409);
            }
        }
        try {
            $result = $action === 'appointment'
                ? $this->book($booking, $site, $draft, $data, $label)
                : $this->visit($visits, $partner, $data, $label);
        } catch (Throwable $e) {
            if ($idemKey !== '') $this->db->prepare('DELETE FROM partner_intake_log WHERE key_id=? AND idem=?')->execute([$key, $idemKey]);
            throw $e;
        }
        if ($idemKey !== '') $this->db->prepare('UPDATE partner_intake_log SET status=200,response=? WHERE key_id=? AND idem=?')->execute([json_encode($result, JSON_UNESCAPED_UNICODE), $key, $idemKey]);
        if (random_int(1, 50) === 1) $this->db->prepare('DELETE FROM partner_intake_log WHERE created<?')->execute([time() - 14 * 86400]);
        return [200, $result, []];
    }

    /** Yayındaki ilan fotoğrafı (JPEG, ≤ ~360 KB) base64 olarak; yalnız bu bayinin etkin + yayın izinli ilanı. */
    private function listingPhoto(string $partner, string $id): array
    {
        $found = (new PetListings($this->db, $this->config))->photo($id, null, time(), $partner);
        if (!$found || !$found[1]) throw new RuntimeException('Fotoğraf bulunamadı.', 404);
        return ['id' => $id, 'mime' => 'image/jpeg', 'sha256' => hash('sha256', $found[0]), 'data' => base64_encode($found[0])];
    }

    private static function pick(array $data, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $value = $data[$field] ?? '';
            if (is_array($value) || is_object($value)) throw new RuntimeException('Alan biçimi geçersiz: ' . $field, 422);
            $out[$field] = is_bool($value) ? ($value ? 'yes' : '') : trim((string)$value);
            if (strlen($out[$field]) > 3000) throw new RuntimeException('Alan çok uzun: ' . $field, 422);
        }
        return $out;
    }

    private function info(WebBuilder $web, WebBooking $booking, HomeVisit $visits, array $site, array $draft, string $partner): array
    {
        $state = $visits->branchesOnly($partner);
        $allowed = $draft['booking']['branches'] ?? [];
        $branches = [];
        foreach ($state->branches ?? [] as $row) {
            if (($row->status ?? '') === 'Pasif') continue;
            $branches[] = ['id' => (string)$row->id, 'name' => (string)$row->name, 'booking' => !empty($draft['booking']['enabled']) && in_array($row->id, $allowed, true),
                'staff' => in_array($row->id, $allowed, true) ? (object)$booking->staffOptions($site, $draft, (string)$row->id) : (object)[]];
        }
        $catalog = $visits->publicCatalog($partner);
        $services = [];
        foreach ($catalog['services'] ?? [] as $id => $service) {
            if (empty($service['active'])) continue;
            $services[] = ['id' => (string)$id, 'label' => (string)($service['label'] ?? $id), 'description' => (string)($service['description'] ?? ''),
                'minutes' => (int)($service['minutes'] ?? 30), 'species' => (string)($service['species'] ?? ''), 'region' => (string)($service['region'] ?? '')];
        }
        $online = ((new Commerce($this->db))->packageActor(['partner_id' => $partner, 'role' => 'dealer'])['packageFeatures']['onlineBooking'] ?? true) !== false;
        return [
            'partner' => $web->partnerName($partner),
            'branches' => $branches,
            'appointment' => ['enabled' => $online && !empty($draft['booking']['enabled']) && $allowed !== [] && !empty($draft['booking']['privacy'])],
            'homeVisit' => ['enabled' => $catalog !== [], 'services' => $services, 'regions' => array_values($catalog['regions'] ?? [])],
            'serverTime' => time(),
        ];
    }

    private function slots(WebBooking $booking, array $site, array $draft, array $q): array
    {
        $branch = (string)($q['branch'] ?? '');
        $date = (string)($q['date'] ?? '');
        $staff = (string)($q['staff'] ?? '');
        if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/D', $branch) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date) || strlen($staff) > 80) throw new RuntimeException('Şube veya tarih geçersiz.', 422);
        $items = [];
        foreach ($booking->slots($site, $draft, $branch, $date, null, $staff) as $time => $slot) {
            $items[] = ['time' => (string)$time, 'end' => (string)($slot->endTime ?? ''), 'staff' => (string)($slot->clinician ?? '')];
        }
        return ['date' => $date, 'branch' => $branch, 'items' => $items];
    }

    private function locations(array $q): array
    {
        $kind = (string)($q['kind'] ?? 'provinces');
        if (!in_array($kind, ['provinces', 'districts', 'neighborhoods'], true)) throw new RuntimeException('Konum türü geçersiz.', 422);
        return array_map(static fn(array $e): array => ['id' => (int)$e[0], 'name' => (string)$e[1]], HomeVisit::location($kind, (int)($q['parent'] ?? 0)));
    }

    private function book(WebBooking $booking, array $site, array $draft, array $data, string $label): array
    {
        if (((new Commerce($this->db))->packageActor(['partner_id' => $site['partner_id'], 'role' => 'dealer'])['packageFeatures']['onlineBooking'] ?? true) === false) {
            throw new RuntimeException('Bu klinik şu anda web üzerinden randevu almıyor.', 403);
        }
        if (empty($draft['booking']['enabled'])) throw new RuntimeException('Çevrimiçi randevu şu anda kapalı.', 403);
        $post = self::pick($data, self::BOOKING);
        $id = $booking->book($site, $draft, null, $post, $label);
        return ['ok' => true, 'id' => $id, 'kind' => 'appointment', 'status' => !empty($draft['booking']['autoConfirm']) ? 'Onaylandı' : 'Onay Bekliyor'];
    }

    private function visit(HomeVisit $visits, string $partner, array $data, string $label): array
    {
        $post = self::pick($data, self::VISIT);
        $services = $data['services'] ?? [];
        if (!is_array($services) || count($services) > 12) throw new RuntimeException('En az bir, en fazla 12 hizmet seçin.', 422);
        $post['services'] = array_map(static fn($s): string => is_scalar($s) ? mb_substr((string)$s, 0, 32) : '', array_values($services));
        $post['source'] = $label;
        $id = $visits->request($partner, null, $post);
        return ['ok' => true, 'id' => $id, 'kind' => 'home-visit', 'status' => 'new'];
    }
}
