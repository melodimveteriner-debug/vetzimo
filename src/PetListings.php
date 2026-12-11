<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Hayvan ilanları: sahiplendirme (yuva arıyor), kayıp, bulundu ve çiftleştirme (eş arıyor).
 *
 * - Klinik ekibi hasta kartından (hasta bilgileri hazır gelir) ya da elle (sahipsiz kedi, köpek, kuş, diğer) ilan verir.
 * - Hasta sahibi kendi panelinden kendi hayvanı ya da sahipsiz bir hayvan için ilan verir; kendi ilanlarını düzenler,
 *   sonuçlandırır, siler. Bayinin tüm şubelerindeki etkin ilanları görür (iki şube tek ilan panosu).
 * - "Web sitemizde de yayınlanmasına izin veriyorum" kutusu varsayılan işaretlidir; işaret kaldırılırsa ilan yalnız
 *   VetZimo içinde kalır. İşaretli etkin ilanlar imzalı ortak site akışıyla (PartnerIntake) dış siteye aktarılır.
 * - Her şey bayi (partner_id) ile sınırlıdır; bir bayinin ilanı, fotoğrafı veya sayısı başka bayiye hiçbir yoldan görünmez.
 * - Fotoğraflar diskte (storage/pet-listings, web kökü dışında) yeniden kodlanmış JPEG olarak tutulur; EXIF/konum silinir.
 */
final class PetListings
{
    public const KINDS = ['adopt', 'lost', 'found', 'mate'];
    public const SPECIES = ['cat', 'dog', 'bird', 'other'];
    public const MAX_PHOTOS = 4;
    public const OWNER_ACTIVE_LIMIT = 10;
    private const DAYS = 90;
    private const UPLOAD_BYTES = 6_000_000;
    private const COLUMNS = 'id,partner_id,branch_id,branch_name,kind,species,species_note,patient_id,client_id,membership_id,author_role,author_name,
        pet_name,breed,sex,age,color,neutered,vaccinated,title,body,city,district,place,event_date,reward,contact_name,contact_phone,show_phone,
        web_publish,photos,status,created_at,updated_at,expires_at,closed_at';

    public function __construct(private readonly PDO $db, private readonly array $config = []) {}

    public static function ensure(PDO $db): void
    {
        static $done = false;
        if ($done) return;
        $db->exec('CREATE TABLE IF NOT EXISTS pet_listing (id CHAR(32) NOT NULL PRIMARY KEY, partner_id VARCHAR(80) NOT NULL,
            branch_id VARCHAR(80) NOT NULL DEFAULT \'\', branch_name VARCHAR(80) NOT NULL DEFAULT \'\', kind VARCHAR(8) NOT NULL,
            species VARCHAR(8) NOT NULL, species_note VARCHAR(40) NOT NULL DEFAULT \'\', patient_id VARCHAR(80) NOT NULL DEFAULT \'\',
            client_id VARCHAR(80) NOT NULL DEFAULT \'\', membership_id VARCHAR(80) NOT NULL DEFAULT \'\', author_role VARCHAR(10) NOT NULL,
            author_name VARCHAR(120) NOT NULL DEFAULT \'\', pet_name VARCHAR(60) NOT NULL DEFAULT \'\', breed VARCHAR(80) NOT NULL DEFAULT \'\',
            sex VARCHAR(8) NOT NULL DEFAULT \'unknown\', age VARCHAR(40) NOT NULL DEFAULT \'\', color VARCHAR(60) NOT NULL DEFAULT \'\',
            neutered TINYINT NULL, vaccinated TINYINT NULL, title VARCHAR(120) NOT NULL, body TEXT NOT NULL,
            city VARCHAR(60) NOT NULL DEFAULT \'\', district VARCHAR(60) NOT NULL DEFAULT \'\', place VARCHAR(160) NOT NULL DEFAULT \'\',
            event_date DATE NULL, reward VARCHAR(80) NOT NULL DEFAULT \'\', contact_name VARCHAR(80) NOT NULL DEFAULT \'\',
            contact_phone VARCHAR(20) NOT NULL DEFAULT \'\', show_phone TINYINT NOT NULL DEFAULT 0, web_publish TINYINT NOT NULL DEFAULT 1,
            photos VARCHAR(200) NOT NULL DEFAULT \'[]\', status VARCHAR(8) NOT NULL DEFAULT \'active\',
            created_at INT UNSIGNED NOT NULL, updated_at INT UNSIGNED NOT NULL, expires_at INT UNSIGNED NOT NULL, closed_at INT UNSIGNED NULL,
            KEY board (partner_id,status,expires_at,updated_at), KEY owner (partner_id,client_id,status), KEY feed (partner_id,web_publish,status,updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->exec('CREATE TABLE IF NOT EXISTS pet_listing_photo (id CHAR(32) NOT NULL PRIMARY KEY, listing_id CHAR(32) NOT NULL,
            partner_id VARCHAR(80) NOT NULL, bytes INT UNSIGNED NOT NULL, created_at INT UNSIGNED NOT NULL, KEY listing (listing_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $done = true;
    }

    /* ------------------------------------------------------------ dosyalar */

    public static function dir(): string
    {
        return rtrim((string)(getenv('VETNET_STORAGE') ?: dirname(__DIR__).'/storage'), '/').'/pet-listings';
    }

    private static function path(string $id): string { return self::dir().'/'.substr($id, 0, 2).'/'.$id.'.jpg'; }

    private static function writeFile(string $id, string $bytes): void
    {
        $root = self::dir();
        $dir = dirname(self::path($id));
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Fotoğraf kaydedilemedi (depolama).', 500);
        if (!is_file($root.'/.htaccess')) @file_put_contents($root.'/.htaccess', "Require all denied\nDeny from all\n");
        $tmp = $dir.'/.'.$id.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes) || !@rename($tmp, self::path($id))) {
            @unlink($tmp);
            throw new RuntimeException('Fotoğraf kaydedilemedi (depolama).', 500);
        }
        @chmod(self::path($id), 0640);
    }

    private static function removeFile(string $id): void
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $id)) @unlink(self::path($id));
    }

    /**
     * Yüklenen görseli doğrular, en fazla 1280 px'e küçültür ve JPEG olarak yeniden kodlar (EXIF, konum, gömülü içerik
     * atılır; dış siteye aktarım için ~350 KB altında kalır).
     */
    private static function encode(string $dataUrl): string
    {
        if (!preg_match('~\Adata:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)\z~', $dataUrl, $m)) throw new RuntimeException('Fotoğraf okunamadı. JPG, PNG veya WEBP seçin.', 422);
        $raw = base64_decode($m[2], true);
        if ($raw === false || strlen($raw) < 200 || strlen($raw) > self::UPLOAD_BYTES) throw new RuntimeException('Fotoğraf çok büyük; daha küçük bir fotoğraf seçin.', 422);
        $info = @getimagesizefromstring($raw);
        if (!$info || $info['mime'] !== 'image/'.$m[1] || $info[0] < 160 || $info[1] < 160 || $info[0] * $info[1] > 40_000_000) throw new RuntimeException('Fotoğraf geçersiz veya çok küçük.', 422);
        $src = @imagecreatefromstring($raw);
        if (!$src) throw new RuntimeException('Fotoğraf okunamadı.', 422);
        $w = imagesx($src); $h = imagesy($src);
        $scale = min(1, 1280 / max($w, $h));
        $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        $out = '';
        foreach ([82, 74, 64, 55] as $q) {
            ob_start(); imagejpeg($dst, null, $q); $out = (string)ob_get_clean();
            if (strlen($out) <= 360_000) break;
        }
        imagedestroy($dst);
        if ($out === '') throw new RuntimeException('Fotoğraf işlenemedi.', 422);
        return $out;
    }

    /* ------------------------------------------------------------ yardımcılar */

    private static function staff(array $actor): bool { return in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true); }

    private static function canRead(array $actor): bool
    {
        if (($actor['role'] ?? '') === 'customer') return true;
        return self::staff($actor) && (ClinicAccess::allowed($actor, 'patients') || ClinicAccess::allowed($actor, 'clients'));
    }

    private static function canWrite(array $actor): bool
    {
        if (($actor['role'] ?? '') === 'customer') return true;
        return self::staff($actor) && (ClinicAccess::allowed($actor, 'patients', true) || ClinicAccess::allowed($actor, 'clients', true));
    }

    private static function text(mixed $v, int $max, bool $multi = false): string
    {
        if (!is_string($v) && !is_int($v) && !is_float($v) && $v !== null) throw new RuntimeException('Alan biçimi geçersiz.', 422);
        $s = (string)($v ?? '');
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        $s = $multi ? trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $s)) ?? '') : trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        if (mb_strlen($s) > $max) throw new RuntimeException('Bir alan çok uzun (en fazla '.$max.' karakter).', 422);
        return $s;
    }

    private static function phone(string $raw): string
    {
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        if ($d === '') return '';
        if (str_starts_with($d, '90') && strlen($d) === 12) $d = '0'.substr($d, 2);
        if (strlen($d) === 10 && $d[0] === '5') $d = '0'.$d;
        if (!preg_match('/\A0[2-9]\d{9}\z/', $d)) throw new RuntimeException('İletişim telefonunu 05xx xxx xx xx biçiminde yazın.', 422);
        return $d;
    }

    private static function kindLabel(string $kind): string
    {
        return ['adopt' => 'Yuva arıyor', 'lost' => 'Kayıp', 'found' => 'Bulundu', 'mate' => 'Eş arıyor'][$kind] ?? 'İlan';
    }

    private static function speciesLabel(string $species, string $note = ''): string
    {
        if ($species === 'other' && $note !== '') return $note;
        return ['cat' => 'Kedi', 'dog' => 'Köpek', 'bird' => 'Kuş', 'other' => 'Diğer'][$species] ?? 'Diğer';
    }

    /** Türkçe tür adından (hasta kartı) ilan türüne. */
    public static function speciesFrom(string $raw): string
    {
        $s = mb_strtolower(trim($raw), 'UTF-8');
        if ($s === '') return 'other';
        if (preg_match('/kedi|cat|felis|kitten/u', $s)) return 'cat';
        if (preg_match('/köpek|kopek|dog|canis|puppy/u', $s)) return 'dog';
        if (preg_match('/kuş|kus|bird|muhabbet|papağan|papagan|kanarya|güvercin|guvercin|sultan|tavuk|ördek|kaz\b/u', $s)) return 'bird';
        return 'other';
    }

    /** @var array<string,array<string,string>> */
    private array $branchCache = [];

    private function branches(string $partner): array
    {
        if (isset($this->branchCache[$partner])) return $this->branchCache[$partner];
        $out = [];
        try {
            $state = (new HomeVisit($this->db, $this->config))->branchesOnly($partner);
            foreach ($state->branches ?? [] as $b) if (isset($b->id)) $out[(string)$b->id] = (string)($b->name ?? '');
        } catch (\Throwable) {}
        return $this->branchCache[$partner] = $out;
    }

    private function patient(string $partner, string $id): ?object
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $id)) return null;
        try {
            $state = (new HomeVisit($this->db, $this->config))->accessState($partner, null, [$id]);
            foreach ($state->patients ?? [] as $p) if ((string)($p->id ?? '') === $id) return $p;
        } catch (\Throwable) {}
        return null;
    }

    private function row(array $r, ?array $actor, int $now): array
    {
        $photos = json_decode((string)$r['photos'], true) ?: [];
        $mine = $actor && (($actor['role'] ?? '') === 'customer'
            ? (string)($actor['customer_id'] ?? '') !== '' && $r['client_id'] === (string)$actor['customer_id'] && $r['author_role'] === 'customer'
            : false);
        $status = $r['status'] === 'active' && (int)$r['expires_at'] <= $now ? 'expired' : $r['status'];
        $staff = $actor && self::staff($actor);
        $manage = $mine || ($staff && self::canWrite($actor) && (($actor['role'] ?? '') === 'dealer' || $r['branch_id'] === '' || $r['branch_id'] === (string)($actor['branch_id'] ?? '')));
        $phone = ($r['show_phone'] || $manage || $staff) ? (string)$r['contact_phone'] : '';
        return [
            'id' => $r['id'], 'kind' => $r['kind'], 'kindLabel' => self::kindLabel($r['kind']), 'species' => $r['species'], 'speciesNote' => $r['species_note'],
            'speciesLabel' => self::speciesLabel($r['species'], $r['species_note']), 'branch' => $r['branch_id'], 'branchName' => $r['branch_name'],
            'patient' => $staff || $mine ? $r['patient_id'] : '', 'petName' => $r['pet_name'], 'breed' => $r['breed'], 'sex' => $r['sex'], 'age' => $r['age'],
            'color' => $r['color'], 'neutered' => $r['neutered'] === null ? null : (bool)$r['neutered'], 'vaccinated' => $r['vaccinated'] === null ? null : (bool)$r['vaccinated'],
            'title' => $r['title'], 'body' => $r['body'], 'city' => $r['city'], 'district' => $r['district'], 'place' => $r['place'],
            'eventDate' => $r['event_date'], 'reward' => $r['reward'], 'contactName' => $r['contact_name'], 'contactPhone' => $phone,
            'showPhone' => (bool)$r['show_phone'], 'webPublish' => (bool)$r['web_publish'], 'status' => $status,
            'photos' => array_map(static fn($p) => ['id' => $p, 'url' => '/api/pet-listing-photo/'.$p], $photos),
            'authorRole' => $r['author_role'], 'authorName' => $staff ? $r['author_name'] : ($r['author_role'] === 'customer' ? '' : $r['author_name']),
            'byClinic' => $r['author_role'] !== 'customer', 'mine' => $mine, 'canManage' => $manage,
            'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at'], 'expiresAt' => (int)$r['expires_at'],
            'closedAt' => $r['closed_at'] === null ? null : (int)$r['closed_at'],
        ];
    }

    private function find(string $partner, string $id): ?array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) return null;
        $q = $this->db->prepare('SELECT '.self::COLUMNS.' FROM pet_listing WHERE id=? AND partner_id=?');
        $q->execute([$id, $partner]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Düzenleme/silme yetkisi: hasta sahibi yalnız kendi ilanı; şube/personel kendi şubesi; bayi tümü. */
    private function owned(array $actor, string $id): array
    {
        if (!self::canWrite($actor)) throw new RuntimeException('İlanları düzenleme yetkiniz yok.', 403);
        self::ensure($this->db);
        $r = $this->find((string)$actor['partner_id'], $id);
        if (!$r) throw new RuntimeException('İlan bulunamadı.', 404);
        if (($actor['role'] ?? '') === 'customer') {
            if ($r['author_role'] !== 'customer' || $r['client_id'] === '' || $r['client_id'] !== (string)($actor['customer_id'] ?? '')) throw new RuntimeException('İlan bulunamadı.', 404);
        } elseif (($actor['role'] ?? '') !== 'dealer' && $r['branch_id'] !== '' && $r['branch_id'] !== (string)($actor['branch_id'] ?? '')) {
            throw new RuntimeException('Bu ilan başka şubeye ait.', 403);
        }
        return $r;
    }

    /* ------------------------------------------------------------ uçlar */

    /** İlan panosu: süzgeçler (tür, hayvan, şube, arama, yalnız benimkiler, durum) ve sayfalama. */
    public function list(array $actor, array $query, int $now): array
    {
        if (!self::canRead($actor)) throw new RuntimeException('İlanları görme yetkiniz yok.', 403);
        try { self::ensure($this->db); } catch (PDOException) { return ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'counts' => []]; }
        $partner = (string)$actor['partner_id'];
        $customer = ($actor['role'] ?? '') === 'customer';
        $args = [$partner];
        $where = 'partner_id=?';
        $mine = ($query['mine'] ?? '') === '1';
        $state = (string)($query['status'] ?? 'active');
        if ($customer && $mine) {
            $where .= " AND client_id=? AND author_role='customer'";
            $args[] = (string)($actor['customer_id'] ?? '');
            if ($state === 'active') { $where .= " AND status='active' AND expires_at>?"; $args[] = $now; }
            elseif ($state !== 'all') { $where .= " AND (status IN ('active','closed'))"; }
        } elseif ($customer || $state === 'active') {
            $where .= " AND status='active' AND expires_at>?";
            $args[] = $now;
        } elseif ($state === 'closed') $where .= " AND status='closed'";
        elseif ($state === 'expired') { $where .= " AND status='active' AND expires_at<=?"; $args[] = $now; }
        elseif ($state === 'hidden') $where .= " AND status='hidden'";
        $base = $where; $baseArgs = $args;
        $kind = (string)($query['kind'] ?? '');
        if (in_array($kind, self::KINDS, true)) { $where .= ' AND kind=?'; $args[] = $kind; }
        $species = (string)($query['species'] ?? '');
        if (in_array($species, self::SPECIES, true)) { $where .= ' AND species=?'; $args[] = $species; }
        $sex = (string)($query['sex'] ?? '');
        if (in_array($sex, ['male', 'female'], true)) { $where .= ' AND sex=?'; $args[] = $sex; }
        $branch = (string)($query['branch'] ?? '');
        if ($branch !== '' && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $branch)) { $where .= ' AND branch_id=?'; $args[] = $branch; }
        if (!$customer && ($query['patient'] ?? '') !== '' && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', (string)$query['patient'])) { $where .= ' AND patient_id=?'; $args[] = (string)$query['patient']; }
        $q = trim(mb_substr((string)($query['q'] ?? ''), 0, 60));
        if ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $where .= ' AND (title LIKE ? OR pet_name LIKE ? OR breed LIKE ? OR city LIKE ? OR district LIKE ? OR color LIKE ? OR body LIKE ?)';
            array_push($args, $like, $like, $like, $like, $like, $like, $like);
        }
        $per = max(6, min(48, (int)($query['per'] ?? 12)));
        $c = $this->db->prepare('SELECT COUNT(*) FROM pet_listing WHERE '.$where);
        $c->execute($args);
        $total = (int)$c->fetchColumn();
        $pages = max(1, (int)ceil($total / $per));
        $page = min(max(1, (int)($query['page'] ?? 1)), $pages);
        $rows = [];
        if ($total) {
            $s = $this->db->prepare('SELECT '.self::COLUMNS.' FROM pet_listing WHERE '.$where.' ORDER BY updated_at DESC, id LIMIT '.$per.' OFFSET '.(($page - 1) * $per));
            $s->execute($args);
            $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        }
        $counts = ['all' => 0] + array_fill_keys(self::KINDS, 0);
        $k = $this->db->prepare('SELECT kind, COUNT(*) n FROM pet_listing WHERE '.$base.' GROUP BY kind');
        $k->execute($baseArgs);
        foreach ($k->fetchAll(PDO::FETCH_ASSOC) as $r) { $counts[$r['kind']] = (int)$r['n']; $counts['all'] += (int)$r['n']; }
        $mineCount = 0;
        if ($customer) {
            $m = $this->db->prepare("SELECT COUNT(*) FROM pet_listing WHERE partner_id=? AND client_id=? AND author_role='customer' AND status IN ('active','closed')");
            $m->execute([$partner, (string)($actor['customer_id'] ?? '')]);
            $mineCount = (int)$m->fetchColumn();
        }
        return ['items' => array_map(fn($r) => $this->row($r, $actor, $now), $rows), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per,
            'counts' => $counts, 'mineCount' => $mineCount, 'canCreate' => self::canWrite($actor), 'branches' => self::staff($actor) ? $this->branches($partner) : [],
            'maxPhotos' => self::MAX_PHOTOS];
    }

    /** Yeni ilan ya da düzenleme (body.id). Fotoğraflar: mevcut id'ler korunur, data: URL'ler yeni fotoğraftır. */
    public function save(array $actor, object $b, int $now): array
    {
        if (!self::canWrite($actor)) throw new RuntimeException('İlan vermek için yetkiniz yok.', 403);
        self::ensure($this->db);
        $partner = (string)$actor['partner_id'];
        $customer = ($actor['role'] ?? '') === 'customer';
        $id = is_string($b->id ?? null) && $b->id !== '' ? $b->id : '';
        $old = $id !== '' ? $this->owned($actor, $id) : null;

        $kind = (string)($b->kind ?? '');
        if (!in_array($kind, self::KINDS, true)) throw new RuntimeException('İlan türünü seçin.', 422);
        $species = (string)($b->species ?? '');
        if (!in_array($species, self::SPECIES, true)) throw new RuntimeException('Hayvan türünü seçin (kedi, köpek, kuş veya diğer).', 422);
        $sex = (string)($b->sex ?? 'unknown');
        if (!in_array($sex, ['male', 'female', 'unknown'], true)) $sex = 'unknown';
        if ($kind === 'mate' && $sex === 'unknown') throw new RuntimeException('Çiftleştirme ilanında cinsiyet seçilmelidir.', 422);
        $f = [
            'species_note' => self::text($b->speciesNote ?? '', 40), 'pet_name' => self::text($b->petName ?? '', 60), 'breed' => self::text($b->breed ?? '', 80),
            'age' => self::text($b->age ?? '', 40), 'color' => self::text($b->color ?? '', 60), 'title' => self::text($b->title ?? '', 120),
            'body' => self::text($b->body ?? '', 3000, true), 'city' => self::text($b->city ?? '', 60), 'district' => self::text($b->district ?? '', 60),
            'place' => self::text($b->place ?? '', 160), 'reward' => self::text($b->reward ?? '', 80), 'contact_name' => self::text($b->contactName ?? '', 80),
        ];
        if ($species === 'other' && $f['species_note'] === '') throw new RuntimeException('"Diğer" için hayvanın türünü yazın (ör. tavşan).', 422);
        if ($species !== 'other') $f['species_note'] = '';
        if (mb_strlen($f['body']) < 15) throw new RuntimeException('Açıklamayı biraz daha ayrıntılı yazın (en az 15 karakter).', 422);
        if ($f['city'] === '') throw new RuntimeException('İl yazın.', 422);
        $phone = self::phone(self::text($b->contactPhone ?? '', 20));
        if ($phone === '') throw new RuntimeException('İletişim telefonu yazın.', 422);
        $event = (string)($b->eventDate ?? '');
        if ($event !== '' && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $event) || !checkdate((int)substr($event, 5, 2), (int)substr($event, 8, 2), (int)substr($event, 0, 4))
            || strtotime($event.' 00:00:00') > $now + 86400 || strtotime($event.' 00:00:00') < $now - 3 * 365 * 86400)) throw new RuntimeException('Tarih geçersiz.', 422);
        $bool = static fn($v) => $v === true ? 1 : ($v === false ? 0 : null);
        if (!is_bool($b->webPublish ?? null)) throw new RuntimeException('Web sitesinde yayın iznini işaretleyin ya da kaldırın.', 422);

        // Hasta bağlantısı (isteğe bağlı): klinikte bayinin hastası olmalı; hasta sahibinde kendi hastası olmalı.
        $patientId = is_string($b->patient ?? null) ? $b->patient : ($old['patient_id'] ?? '');
        $client = $customer ? (string)($actor['customer_id'] ?? '') : ($old['client_id'] ?? '');
        if ($patientId !== '' && (!$old || $patientId !== $old['patient_id'])) {
            $pet = $this->patient($partner, $patientId);
            if (!$pet) throw new RuntimeException('Hasta bulunamadı.', 404);
            if ($customer && (string)($pet->owner ?? '') !== $client) throw new RuntimeException('Hasta bulunamadı.', 404);
            if (!$customer && ($actor['role'] ?? '') !== 'dealer' && (string)($pet->branch ?? '') !== (string)($actor['branch_id'] ?? '')) throw new RuntimeException('Bu hasta başka şubeye kayıtlı.', 403);
            if (!$customer) $client = (string)($pet->owner ?? '');
            if (PatientIdentity::hiddenFromOwner($pet)) throw new RuntimeException('Bu hasta için ilan verilemez.', 422);
        }
        if ($customer && $client === '') throw new RuntimeException('Hasta sahibi kaydı bulunamadı.', 403);

        $branch = $old['branch_id'] ?? (string)($actor['branch_id'] ?? '');
        if (!$old && !$customer && ($actor['role'] ?? '') === 'dealer' && is_string($b->branch ?? null) && preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $b->branch)) $branch = $b->branch;
        $branchNames = $this->branches($partner);
        if ($branch !== '' && $branchNames && !isset($branchNames[$branch])) throw new RuntimeException('Şube bulunamadı.', 422);
        $branchName = $branchNames[$branch] ?? ($old['branch_name'] ?? '');

        if ($f['title'] === '') {
            $base = $f['breed'] !== '' ? $f['breed'] : self::speciesLabel($species, $f['species_note']);
            $who = $f['pet_name'] !== '' ? $f['pet_name'].', '.$base : $base;
            $f['title'] = mb_substr(self::kindLabel($kind).': '.$who.($f['district'] !== '' ? ' · '.$f['district'] : ''), 0, 120);
        }

        // Fotoğraflar
        $keep = []; $new = [];
        $list = is_array($b->photos ?? null) ? $b->photos : [];
        if (count($list) > self::MAX_PHOTOS) throw new RuntimeException('En fazla '.self::MAX_PHOTOS.' fotoğraf ekleyebilirsiniz.', 422);
        $oldPhotos = $old ? (json_decode((string)$old['photos'], true) ?: []) : [];
        foreach ($list as $p) {
            if (!is_string($p)) throw new RuntimeException('Fotoğraf biçimi geçersiz.', 422);
            if (preg_match('/\A[a-f0-9]{32}\z/', $p)) { if (in_array($p, $oldPhotos, true) && !in_array($p, $keep, true)) $keep[] = $p; continue; }
            $new[] = self::encode($p);
        }
        $order = [];
        $created = [];
        $this->db->beginTransaction();
        try {
            // Aynı anda gelen istekler (iki sekme, ekip + hasta sahibi) sınırları aşamasın diye bayi satırı kilitlenir.
            $this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE')->execute([$partner]);
            if ($customer && (!$old || $old['status'] !== 'active')) {
                $c = $this->db->prepare("SELECT COUNT(*) FROM pet_listing WHERE partner_id=? AND client_id=? AND author_role='customer' AND status='active' AND expires_at>?");
                $c->execute([$partner, $client, $now]);
                if ((int)$c->fetchColumn() >= self::OWNER_ACTIVE_LIMIT) throw new RuntimeException('Aynı anda en fazla '.self::OWNER_ACTIVE_LIMIT.' etkin ilanınız olabilir. Sonuçlanan ilanları kapatın.', 422);
            }
            if (!$old) {
                // Kötüye kullanım sınırı: aynı hesap saatte en fazla 20 yeni ilan.
                $r = $this->db->prepare('SELECT COUNT(*) FROM pet_listing WHERE partner_id=? AND membership_id=? AND created_at>?');
                $r->execute([$partner, (string)($actor['membership_id'] ?? ''), $now - 3600]);
                if ((int)$r->fetchColumn() >= 20) throw new RuntimeException('Kısa sürede çok fazla ilan verildi; bir süre sonra yeniden deneyin.', 429);
                $c = $this->db->prepare("SELECT COUNT(*) FROM pet_listing WHERE partner_id=? AND status='active' AND expires_at>?");
                $c->execute([$partner, $now]);
                if ((int)$c->fetchColumn() >= 5000) throw new RuntimeException('Etkin ilan sınırına ulaşıldı; eski ilanları kapatın.', 422);
            }
            $id = $old ? $old['id'] : bin2hex(random_bytes(16));
            foreach ($new as $bytes) {
                $pid = bin2hex(random_bytes(16));
                self::writeFile($pid, $bytes);
                $created[] = $pid;
                $this->db->prepare('INSERT INTO pet_listing_photo(id,listing_id,partner_id,bytes,created_at) VALUES (?,?,?,?,?)')->execute([$pid, $id, $partner, strlen($bytes), $now]);
            }
            // Gönderilen sırayı koru: mevcutlar ve yeniler kullanıcının dizdiği sırayla.
            $ni = 0;
            foreach ($list as $p) {
                if (preg_match('/\A[a-f0-9]{32}\z/', $p)) { if (in_array($p, $keep, true) && !in_array($p, $order, true)) $order[] = $p; }
                else $order[] = $created[$ni++];
            }
            $vals = [
                'branch_id' => $branch, 'branch_name' => $branchName, 'kind' => $kind, 'species' => $species, 'species_note' => $f['species_note'],
                'patient_id' => $patientId, 'client_id' => $client, 'pet_name' => $f['pet_name'], 'breed' => $f['breed'], 'sex' => $sex, 'age' => $f['age'],
                'color' => $f['color'], 'neutered' => $bool($b->neutered ?? null), 'vaccinated' => $bool($b->vaccinated ?? null), 'title' => $f['title'],
                'body' => $f['body'], 'city' => $f['city'], 'district' => $f['district'], 'place' => $kind === 'lost' || $kind === 'found' ? $f['place'] : '',
                'event_date' => ($kind === 'lost' || $kind === 'found') && $event !== '' ? $event : null, 'reward' => $kind === 'lost' ? $f['reward'] : '',
                'contact_name' => $f['contact_name'], 'contact_phone' => $phone, 'show_phone' => ($b->showPhone ?? false) === true ? 1 : 0,
                'web_publish' => $b->webPublish ? 1 : 0, 'photos' => json_encode($order), 'updated_at' => $now,
            ];
            if ($old) {
                $set = implode(',', array_map(static fn($k) => $k.'=?', array_keys($vals)));
                $this->db->prepare('UPDATE pet_listing SET '.$set.' WHERE id=? AND partner_id=?')->execute([...array_values($vals), $id, $partner]);
                $drop = array_values(array_diff($oldPhotos, $order));
            } else {
                $vals += ['id' => $id, 'partner_id' => $partner, 'membership_id' => (string)($actor['membership_id'] ?? ''), 'author_role' => $customer ? 'customer' : (string)$actor['role'],
                    'author_name' => mb_substr((string)($actor['name'] ?? ''), 0, 120), 'status' => 'active', 'created_at' => $now, 'expires_at' => $now + self::DAYS * 86400];
                $this->db->prepare('INSERT INTO pet_listing('.implode(',', array_keys($vals)).') VALUES ('.implode(',', array_fill(0, count($vals), '?')).')')->execute(array_values($vals));
                $drop = [];
            }
            if ($drop) $this->db->prepare('DELETE FROM pet_listing_photo WHERE listing_id=? AND id IN ('.implode(',', array_fill(0, count($drop), '?')).')')->execute([$id, ...$drop]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            foreach ($created as $pid) self::removeFile($pid);
            throw $e;
        }
        foreach ($drop as $pid) self::removeFile($pid);
        return ['ok' => true, 'item' => $this->row($this->find($partner, $id), $actor, $now)];
    }

    /** close: sonuçlandı · renew: süreyi 90 gün uzat / yeniden aç · hide|unhide: klinik moderasyonu · delete: kalıcı sil. */
    public function act(array $actor, string $action, string $id, int $now): array
    {
        $r = $this->owned($actor, $id);
        $partner = (string)$actor['partner_id'];
        $customer = ($actor['role'] ?? '') === 'customer';
        if ($action === 'delete') {
            $this->db->prepare('DELETE FROM pet_listing WHERE id=? AND partner_id=?')->execute([$id, $partner]);
            $this->db->prepare('DELETE FROM pet_listing_photo WHERE listing_id=?')->execute([$id]);
            foreach (json_decode((string)$r['photos'], true) ?: [] as $p) self::removeFile((string)$p);
            return ['ok' => true, 'deleted' => true];
        }
        if (in_array($action, ['hide', 'unhide'], true) && $customer) throw new RuntimeException('Bu işlem yalnız klinik ekibine açıktır.', 403);
        if ($r['status'] === 'hidden' && $customer) throw new RuntimeException('Bu ilan klinik tarafından yayından kaldırıldı.', 403);
        if ($action === 'renew' && $customer && (int)$r['expires_at'] > $now + 60 * 86400 && $r['status'] === 'active') throw new RuntimeException('İlan zaten yayında; süresinin dolmasına 60 günden fazla var.', 422);
        if ($action === 'renew' && $customer && $r['status'] !== 'active') {
            $c = $this->db->prepare("SELECT COUNT(*) FROM pet_listing WHERE partner_id=? AND client_id=? AND author_role='customer' AND status='active' AND expires_at>?");
            $c->execute([$partner, (string)$r['client_id'], $now]);
            if ((int)$c->fetchColumn() >= self::OWNER_ACTIVE_LIMIT) throw new RuntimeException('Aynı anda en fazla '.self::OWNER_ACTIVE_LIMIT.' etkin ilanınız olabilir.', 422);
        }
        [$sql, $args] = match ($action) {
            'close' => ["status='closed',closed_at=?,updated_at=?", [$now, $now]],
            'renew' => ["status='active',closed_at=NULL,expires_at=?,updated_at=?", [$now + self::DAYS * 86400, $now]],
            'hide' => ["status='hidden',updated_at=?", [$now]],
            'unhide' => ["status='active',updated_at=?", [$now]],
            default => throw new RuntimeException('İstenen işlem bulunamadı.', 404),
        };
        $this->db->prepare('UPDATE pet_listing SET '.$sql.' WHERE id=? AND partner_id=?')->execute([...$args, $id, $partner]);
        return ['ok' => true, 'item' => $this->row($this->find($partner, $id), $actor, $now)];
    }

    /**
     * Fotoğraf: etkin + web yayın izni olan ilanın fotoğrafı herkese; aksi hâlde yalnız aynı bayinin oturumuna.
     * @return array{0:string,1:bool}|null [bayt, herkese açık mı]
     */
    public function photo(string $id, ?array $actor, int $now, ?string $partner = null): ?array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) return null;
        try {
            $q = $this->db->prepare('SELECT l.partner_id,l.status,l.web_publish,l.expires_at,l.client_id,l.author_role FROM pet_listing_photo p JOIN pet_listing l ON l.id=p.listing_id AND l.partner_id=p.partner_id WHERE p.id=?');
            $q->execute([$id]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) { return null; }
        if (!$r || ($partner !== null && $r['partner_id'] !== $partner)) return null;
        $public = $r['status'] === 'active' && (int)$r['expires_at'] > $now && (bool)$r['web_publish'];
        if (!$public) {
            if ($partner !== null || !$actor || ($actor['partner_id'] ?? '') !== $r['partner_id'] || !self::canRead($actor)) return null;
            if (($actor['role'] ?? '') === 'customer' && $r['status'] !== 'active' && $r['client_id'] !== (string)($actor['customer_id'] ?? '')) return null;
        }
        $bytes = @file_get_contents(self::path($id));
        return is_string($bytes) && $bytes !== '' ? [$bytes, $public] : null;
    }

    /**
     * Ortak site akışı (imzalı PartnerIntake): bayinin tüm şubelerinden, web yayın izni olan etkin ilanlar.
     * Dış site bu listede olmayan eski kayıtlarını yayından kaldırır. Kişisel veri: telefon yalnız "göster" seçiliyse.
     */
    public function feed(string $partner, int $now, int $page = 1, int $per = 50): array
    {
        try { self::ensure($this->db); } catch (PDOException) { return ['items' => [], 'more' => false, 'total' => 0]; }
        $per = max(1, min(50, $per));
        $page = max(1, min(40, $page));
        $c = $this->db->prepare("SELECT COUNT(*) FROM pet_listing WHERE partner_id=? AND status='active' AND web_publish=1 AND expires_at>?");
        $c->execute([$partner, $now]);
        $total = (int)$c->fetchColumn();
        $q = $this->db->prepare("SELECT ".self::COLUMNS." FROM pet_listing WHERE partner_id=? AND status='active' AND web_publish=1 AND expires_at>? ORDER BY created_at DESC, id LIMIT ".$per." OFFSET ".(($page - 1) * $per));
        $q->execute([$partner, $now]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['id' => $r['id'], 'kind' => $r['kind'], 'species' => $r['species'], 'speciesLabel' => self::speciesLabel($r['species'], $r['species_note']),
                'title' => $r['title'], 'body' => $r['body'], 'petName' => $r['pet_name'], 'breed' => $r['breed'], 'sex' => $r['sex'], 'age' => $r['age'],
                'color' => $r['color'], 'neutered' => $r['neutered'] === null ? null : (bool)$r['neutered'], 'vaccinated' => $r['vaccinated'] === null ? null : (bool)$r['vaccinated'],
                'city' => $r['city'], 'district' => $r['district'], 'place' => $r['place'], 'eventDate' => $r['event_date'], 'reward' => $r['reward'],
                'branchName' => $r['branch_name'], 'byClinic' => $r['author_role'] !== 'customer',
                'contactName' => $r['show_phone'] ? $r['contact_name'] : '', 'contactPhone' => $r['show_phone'] ? $r['contact_phone'] : '',
                'photos' => json_decode((string)$r['photos'], true) ?: [], 'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at'],
                'expiresAt' => (int)$r['expires_at']];
        }
        return ['items' => $out, 'total' => $total, 'page' => $page, 'more' => $page * $per < $total && $page < 40];
    }

    /** Bakım: kaydı silinmiş fotoğraf dosyaları ve 1 yıldır kapalı/süresi dolmuş ilanlar temizlenir. */
    public function maintain(int $now): array
    {
        $removed = 0;
        try {
            self::ensure($this->db);
            $old = $this->db->prepare("SELECT id,photos FROM pet_listing WHERE (status IN ('closed','hidden') AND updated_at<?) OR expires_at<? LIMIT 500");
            $old->execute([$now - 365 * 86400, $now - 365 * 86400]);
            foreach ($old->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $this->db->prepare('DELETE FROM pet_listing WHERE id=?')->execute([$r['id']]);
                $this->db->prepare('DELETE FROM pet_listing_photo WHERE listing_id=?')->execute([$r['id']]);
                foreach (json_decode((string)$r['photos'], true) ?: [] as $p) { self::removeFile((string)$p); $removed++; }
            }
        } catch (PDOException) {}
        $exists = $this->db->prepare('SELECT 1 FROM pet_listing_photo WHERE id=?');
        foreach (glob(self::dir().'/??/*.jpg') ?: [] as $file) {
            $pid = basename($file, '.jpg');
            if (!preg_match('/\A[a-f0-9]{32}\z/', $pid) || (int)@filemtime($file) > $now - 3600) continue;
            try { $exists->execute([$pid]); $keep = (bool)$exists->fetchColumn(); } catch (PDOException) { $keep = true; }
            if (!$keep && @unlink($file)) $removed++;
        }
        return ['removed' => $removed];
    }
}
