<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

/**
 * Klinik verisinin paylaşılan, önceden sıkıştırılmış anlık görüntüsü (ilk açılış hızı ve aynı anda gelen yüzlerce cihaz).
 *
 * Aynı kliniğin aynı revizyonunu aynı yetki görünümüyle isteyen tüm cihazlar için veri BİR KEZ hazırlanır ve gzip olarak
 * diske yazılır; sonraki istekler veritabanını taramadan ve yeniden sıkıştırmadan bu dosyayı alır. Aynı anda gelen
 * istekler için "tek uçuş" kilidi: yalnız biri hazırlar, diğerleri bekleyip hazır dosyayı okur.
 *
 * Anahtar = çalışma alanı + revizyon + rol + şube kapsamı + modül yetkileri + arşiv kesim tarihi. Kişiye özel hiçbir
 * süzme yoktur (ClinicAccess::visible yalnız rol/şube/modüle bakar); kişiye özel oturum bilgisi her istekte ayrıca
 * hesaplanır. Revizyon anahtarın parçası olduğundan her kayıt otomatik olarak yeni bir anlık görüntü doğurur (eski veri
 * sunulmaz). Dosyalar web kökü dışında, yalnız sunucu kullanıcısına açık (0600) ve kısa ömürlüdür.
 *
 * Paket bağlantısı imzalıdır: üyelik + anahtar + son geçerlilik zamanı HMAC ile bağlanır ve indirirken oturum ayrıca
 * doğrulanır; başka bir üyelik veya süresi geçmiş bağlantı veri alamaz.
 */
final class WorkspaceSnapshot
{
    public const TTL = 300;          // paket bağlantısının geçerlilik süresi (sn)
    private const KEEP = 900;        // kullanılmayan anlık görüntülerin diskte kalma süresi (sn)
    private const SLOTS = 4;         // sunucu genelinde aynı anda hazırlanabilecek anlık görüntü sayısı
    private const SLOT_WAIT = 20;    // boş yer için en çok bekleme (sn); dolmazsa 503 ve istemci yeniden dener
    private const VERSION = 'snap1';
    public static bool $enabled = true;

    public function __construct(private readonly \PDO $db, private readonly string $secret) {}

    public static function dir(): ?string
    {
        $dir = rtrim((string)(getenv('VETNET_STORAGE') ?: dirname(__DIR__).'/storage'), '/').'/ws-snap';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;
        if (!is_file($dir.'/.htaccess')) @file_put_contents($dir.'/.htaccess', "Require all denied\nDeny from all\n");
        return is_writable($dir) ? $dir : null;
    }

    /** Yalnız klinik ekibi (bayi/şube/personel); diğer roller bilinen yoldan gider (ve orada reddedilir). */
    public static function eligible(array $actor): bool
    {
        return self::$enabled && in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true);
    }

    private static function partnerDir(string $root, string $workspace): string
    {
        return $root.'/'.substr(hash('sha256', 'ws|'.$workspace), 0, 24);
    }

    public static function key(string $workspace, int $revision, array $actor, ?string $branch): string
    {
        return substr(hash('sha256', json_encode([self::VERSION, $workspace, $revision, $actor['role'] ?? '', $actor['branch_id'] ?? '',
            $branch, ClinicAccess::modules($actor), ColdStorage::cutoff()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 40);
    }

    /**
     * Güncel revizyonun anlık görüntüsünü hazırlar (yoksa) ve üst bilgisini döndürür:
     * ['key','revision','branches','archive']. Hazırlanamazsa null (çağıran bilinen akıtma yoluna döner).
     */
    public function ensure(array $actor): ?array
    {
        if (!self::eligible($actor) || ($root = self::dir()) === null) return null;
        $workspace = 'partner:'.$actor['partner_id'];
        $q = $this->db->prepare('SELECT revision FROM clinic_workspace WHERE user_id=?');
        $q->execute([$workspace]);
        $revision = $q->fetchColumn();
        if ($revision === false) return null;
        $stream = new WorkspaceStream($this->db);
        $branch = $stream->branchScope($actor);
        $dir = self::partnerDir($root, $workspace);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;
        $key = self::key($workspace, (int)$revision, $actor, $branch);
        if (($meta = self::meta($dir, $key)) !== null) return $meta + ['key' => $key];

        // Tek uçuş: aynı anahtarı yalnız bir istek hazırlar; diğerleri kilidi bekler ve hazır dosyayı okur.
        $lock = @fopen($dir.'/'.$key.'.lock', 'c');
        if ($lock === false) return null;
        try {
            flock($lock, LOCK_EX);
            if (($meta = self::meta($dir, $key)) !== null) return $meta + ['key' => $key];
            // Sabah açılışı gibi anlarda onlarca büyük klinik aynı anda hazırlanırsa işlemciyi paylaşıp hepsi
            // yavaşlar (ölçüm: 50 eşzamanlı hazırlıkta açılış 40+ sn). Büyükler sırayla 4'er hazırlanır;
            // küçük klinikler (birkaç ms'lik hazırlık) sıraya girmez, büyüklerin arkasında beklemez.
            $slot = $this->heavy($dir, $workspace) ? $this->slot() : null;
            $tmp = $dir.'/'.$key.'.'.bin2hex(random_bytes(6)).'.tmp';
            try {
                $built = $stream->buildSnapshot($actor, $branch, $tmp);
            } catch (\Throwable $error) {
                @unlink($tmp);
                throw $error;
            } finally {
                if ($slot !== null) $this->release($slot);
            }
            if ($built === null) { @unlink($tmp); return null; }
            // Hazırlık sırasında revizyon ilerlediyse paket yeni revizyonun anahtarıyla saklanır (eski veri sunulmaz).
            $realKey = (int)$built['revision'] === (int)$revision ? $key : self::key($workspace, (int)$built['revision'], $actor, $branch);
            @chmod($tmp, 0600);
            if (!@rename($tmp, $dir.'/'.$realKey.'.json.gz')) { @unlink($tmp); return null; }
            $metaJson = json_encode($built, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $mtmp = $dir.'/'.$realKey.'.meta.'.bin2hex(random_bytes(4));
            file_put_contents($mtmp, $metaJson);
            @chmod($mtmp, 0600);
            rename($mtmp, $dir.'/'.$realKey.'.meta');
            self::sweep($dir, [$realKey, $key]);
            if (random_int(1, 200) === 1) self::sweepAll($root);
            return $built + ['key' => $realKey];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Büyük klinik mi? Önce önceki paketin boyutuna, yoksa (ilk açılış) sınırlı bir kayıt sayımına bakılır. */
    private function heavy(string $dir, string $workspace): bool
    {
        $sizes = array_map(static fn($f) => (int)@filesize($f), glob($dir.'/*.json.gz') ?: []);
        if ($sizes) return max($sizes) > 1048576;
        try {
            $q = $this->db->prepare('SELECT COUNT(*) FROM (SELECT 1 FROM clinic_record r JOIN clinic_record_set s ON s.id=r.set_id WHERE s.workspace_id=? LIMIT 5001) t');
            $q->execute([$workspace]);
            return (int)$q->fetchColumn() > 5000;
        } catch (\Throwable) {
            return true;
        }
    }

    private function slot(): string
    {
        $db = (string)$this->db->query('SELECT DATABASE()')->fetchColumn();
        $q = $this->db->prepare('SELECT GET_LOCK(?,0)');
        $until = microtime(true) + self::SLOT_WAIT;
        do {
            for ($i = 0; $i < self::SLOTS; $i++) {
                $name = 'vzsnap-slot-'.substr(md5($db), 0, 8).'-'.$i;
                $q->execute([$name]);
                if ((int)$q->fetchColumn() === 1) return $name;
            }
            usleep(120000);
        } while (microtime(true) < $until);
        throw new \RuntimeException('Sunucu şu an yoğun. Klinik verileri birkaç saniye içinde yeniden denenecek.', 503);
    }

    private function release(string $slot): void
    {
        try { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$slot]); } catch (\Throwable) {}
    }

    private static function meta(string $dir, string $key): ?array
    {
        $file = $dir.'/'.$key.'.meta';
        if (!is_file($file) || !is_file($dir.'/'.$key.'.json.gz')) return null;
        $meta = json_decode((string)@file_get_contents($file), true);
        if (!is_array($meta) || !isset($meta['revision'])) return null;
        @touch($file);
        return $meta;
    }

    /** Kliniğin eski anlık görüntüleri (son KEEP saniyede kullanılmayanlar) silinir; güncel olanlar korunur. */
    private static function sweep(string $dir, array $keep): void
    {
        $limit = time() - self::KEEP;
        foreach (glob($dir.'/*') ?: [] as $file) {
            $base = basename($file);
            foreach ($keep as $k) if (str_starts_with($base, $k.'.')) continue 2;
            $meta = preg_replace('/\.(json\.gz|lock)$/', '.meta', $file);
            $age = is_file($meta) ? (int)@filemtime($meta) : (int)@filemtime($file);
            if ($age < $limit) @unlink($file);
        }
    }

    /** Ara sıra tüm kliniklerin süresi geçmiş dosyaları temizlenir (uzun süre açılmayan klinikler için). */
    public static function sweepAll(string $root): void
    {
        foreach (glob($root.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            self::sweep($dir, []);
            if (count(glob($dir.'/*') ?: []) === 0) @rmdir($dir);
        }
    }

    public function token(array $actor, string $key, int $now): string
    {
        $exp = $now + self::TTL;
        $mac = substr(hash_hmac('sha256', 'ws-snap|'.$actor['membership_id'].'|'.$key.'|'.$exp, $this->secret), 0, 32);
        return '/api/workspace/snapshot?k='.$key.'&e='.$exp.'&m='.$mac;
    }

    /** İmzalı paket bağlantısını doğrular ve dosyayı (mümkünse olduğu gibi gzip) gönderir. */
    public function serve(array $actor, string $key, int $exp, string $mac, int $now): never
    {
        $ok = preg_match('/\A[a-f0-9]{40}\z/', $key) && $exp >= $now && $exp <= $now + self::TTL + 5
            && hash_equals(substr(hash_hmac('sha256', 'ws-snap|'.$actor['membership_id'].'|'.$key.'|'.$exp, $this->secret), 0, 32), $mac)
            && self::eligible($actor);
        $root = self::dir();
        $file = $root === null ? '' : self::partnerDir($root, 'partner:'.$actor['partner_id']).'/'.$key.'.json.gz';
        $fh = $ok && is_file($file) ? @fopen($file, 'rb') : false;
        if ($fh === false) {
            http_response_code($ok ? 410 : 403);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['error' => $ok ? 'Klinik verisi paketi yenilendi; yeniden deneyin.' : 'Paket bağlantısı geçersiz.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if (str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '')), 'gzip')) {
            header('Content-Encoding: gzip');
            header('Vary: Accept-Encoding');
            header('Content-Length: '.filesize($file));
            fpassthru($fh);
        } else {
            fclose($fh);
            readgzfile($file);
        }
        exit;
    }
}
