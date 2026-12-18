<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Çiftlik ekibi ve saha uygulaması (büyükbaş, koyun, keçi).
 *
 * Hekim, işletmeye çiftlik ekibi (işletme sahibi, çoban, sağımcı, bakıcı, zooteknist) ekler. Her kişiye tek kullanımlık
 * davet bağlantısı gider; kişi bağlantıyı açıp 6 haneli PIN belirler. Sonraki girişler telefon + PIN ile yapılır.
 *
 * Kurallar:
 *  - Çiftlik ekibi yalnız kendi işletmesini görür; başka işletmenin hayvanına kayıt giremez (her istekte denetlenir).
 *  - Rolün izin vermediği kayıt türü sunucuda reddedilir (ekranda gizlemek yetmez).
 *  - İlaç / aşı uygulaması çiftlikten doğrudan kaydedilmez: "uygulama bildirimi" olarak hekime düşer, hekim arınma süresini
 *    doğrulayıp onaylayınca uygulama kaydı (süt-et arınmasıyla) oluşur.
 *  - Tüm çiftlik kayıtları mevcut büyükbaş kurallarından geçer (arınmadaki sütün tanka girmemesi, işlem anahtarıyla tekrar
 *    gönderimde çift kayıt oluşmaması vb.).
 */
final class LivestockFarm
{
    public const ROLES = ['sahip' => 'İşletme sahibi', 'coban' => 'Çoban', 'sagimci' => 'Sağımcı', 'bakici' => 'Bakıcı / yemci', 'zootekni' => 'Zooteknist / danışman'];
    /** Rol başına izinler: girilebilen olay türleri ve bölümler. */
    public const PERMS = [
        'sahip' => ['events' => ['heat', 'insemination', 'calving', 'weight', 'milk', 'bcs', 'note', 'colostrum', 'weaning', 'shearing', 'famacha', 'ram', 'move'],
            'animal' => true, 'exit' => true, 'report' => true, 'photo' => true, 'count' => true, 'feed' => true, 'finance' => true, 'import' => true, 'tank' => true, 'ration' => true],
        'coban' => ['events' => ['heat', 'insemination', 'calving', 'weight', 'bcs', 'note', 'colostrum', 'weaning', 'shearing', 'famacha', 'ram', 'move'],
            'animal' => true, 'exit' => false, 'report' => true, 'photo' => true, 'count' => true, 'feed' => false, 'finance' => false, 'import' => false, 'tank' => false, 'ration' => false],
        'sagimci' => ['events' => ['milk', 'heat', 'calving', 'note'],
            'animal' => false, 'exit' => false, 'report' => true, 'photo' => true, 'count' => false, 'feed' => false, 'finance' => false, 'import' => false, 'tank' => true, 'ration' => false],
        'bakici' => ['events' => ['weight', 'bcs', 'note', 'colostrum', 'weaning'],
            'animal' => false, 'exit' => false, 'report' => true, 'photo' => true, 'count' => true, 'feed' => true, 'finance' => false, 'import' => false, 'tank' => false, 'ration' => true],
        'zootekni' => ['events' => ['weight', 'bcs', 'note'],
            'animal' => false, 'exit' => false, 'report' => false, 'photo' => true, 'count' => false, 'feed' => true, 'finance' => false, 'import' => false, 'tank' => false, 'ration' => true],
    ];
    public const REPORT_KINDS = ['ilac' => 'İlaç / aşı uyguladım', 'hastalik' => 'Hasta hayvan', 'olum' => 'Ölüm', 'dogum_sorun' => 'Doğum sorunu', 'diger' => 'Diğer', 'cagri' => 'Veteriner hekim çağrısı'];
    private const SESSION_DAYS = 180;
    private const INVITE_DAYS = 14;
    private const PHOTO_MAX = 3;
    private const PHOTO_BYTES = 700_000;
    private static bool $ready = false;

    public function __construct(private readonly PDO $db, private readonly Livestock $lv) {}

    /* ------------------------------------------------------------------ şema */

    public function ensure(): void
    {
        if (self::$ready) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_member (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, name VARCHAR(120) NOT NULL, phone VARCHAR(20) NOT NULL DEFAULT '',
            role VARCHAR(12) NOT NULL, pin_hash VARCHAR(255) NOT NULL DEFAULT '', invite_hash CHAR(64) NULL, invite_expires DATETIME NULL,
            status VARCHAR(8) NOT NULL DEFAULT 'aktif', notify TINYINT(1) NOT NULL DEFAULT 1, last_seen DATETIME NULL, author VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_member_inv(invite_hash), KEY lv_member_f(partner_id,farm_id,status), KEY lv_member_p(phone,status)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_member_session (
            token_hash CHAR(64) NOT NULL PRIMARY KEY, partner_id CHAR(32) NOT NULL, member_id CHAR(24) NOT NULL, device VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL, last_at DATETIME NOT NULL, expires DATETIME NOT NULL, KEY lv_ms_m(partner_id,member_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_field_report (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, op_key VARCHAR(64) NOT NULL, farm_id CHAR(24) NOT NULL, animal_id CHAR(24) NULL, member_id CHAR(24) NOT NULL,
            kind VARCHAR(12) NOT NULL, at DATETIME NOT NULL, data TEXT NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'bekliyor', admin_id CHAR(24) NULL,
            decided_by VARCHAR(120) NOT NULL DEFAULT '', decided_at DATETIME NULL, decision_note VARCHAR(400) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_fr_op(partner_id,op_key), KEY lv_fr_s(partner_id,status,created_at), KEY lv_fr_f(partner_id,farm_id,created_at)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_photo (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, animal_id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, caption VARCHAR(120) NOT NULL DEFAULT '',
            mime VARCHAR(20) NOT NULL, width INT NOT NULL DEFAULT 0, height INT NOT NULL DEFAULT 0, bytes INT NOT NULL DEFAULT 0, author VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL, PRIMARY KEY(partner_id,id), KEY lv_photo_a(partner_id,animal_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_notify_log (
            partner_id CHAR(32) NOT NULL, member_id CHAR(24) NOT NULL, day DATE NOT NULL, items INT NOT NULL DEFAULT 0, outbox_id BIGINT NULL, created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,member_id,day)) $t");
        self::$ready = true;
    }

    private static function today(): string { return (new \DateTimeImmutable('today', new \DateTimeZone(Livestock::TZ)))->format('Y-m-d'); }
    private static function plus(string $mod): string { return (new \DateTimeImmutable('now', new \DateTimeZone(Livestock::TZ)))->modify($mod)->format('Y-m-d H:i:s'); }
    private static function token(): string { return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '='); }
    public static function photoDir(): string { return rtrim((string)(getenv('VETNET_STORAGE') ?: dirname(__DIR__).'/storage'), '/').'/livestock-photos'; }
    private static function photoPath(string $p, string $id): string { return self::photoDir().'/'.substr($p, 0, 2).'/'.$p.'/'.$id.'.img'; }

    /* ------------------------------------------------------------ hekim (klinik) tarafı */

    public function clinicGet(string $p, array $a, ?string $branch, string $view, array $q): array
    {
        $this->ensure();
        return match ($view) {
            'team' => $this->team($p, $a, (string)($q['farm'] ?? '')),
            'reports' => $this->reports($p, $a, $branch, (string)($q['status'] ?? 'bekliyor')),
            'photos' => ['photos' => $this->photos($p, $a, (string)($q['animal'] ?? ''))],
            'photo' => $this->photoData($p, (string)($q['id'] ?? ''), fn(array $an) => $this->lv->animal($p, $a, $an['animal_id'])),
            'inbox' => $this->inbox($p, $a, $branch),
            default => throw new RuntimeException('Görünüm bulunamadı.', 404),
        };
    }

    public function clinicPost(string $p, array $a, string $op, object $b): array
    {
        $this->ensure();
        return match ($op) {
            'team.save' => $this->memberSave($p, $a, $b),
            'team.invite' => $this->memberInvite($p, $a, $b),
            'team.status' => $this->memberStatus($p, $a, $b),
            'report.decide' => $this->reportDecide($p, $a, $b),
            'photo.add' => $this->photoAdd($p, $a, $b, fn(string $id) => $this->lv->animal($p, $a, $id)),
            'photo.del' => $this->photoDel($p, $a, $b, fn(string $id) => $this->lv->animal($p, $a, $id), false),
            'import.animals' => $this->importAnimals($p, $a, $b, null),
            default => throw new RuntimeException('İşlem bulunamadı.', 404),
        };
    }

    private function team(string $p, array $a, string $farm): array
    {
        $f = $this->lv->farm($p, $a, $farm);
        $rows = $this->lv->all('SELECT id,name,phone,role,status,notify,last_seen,created_at,pin_hash<>\'\' active,invite_expires FROM lv_member WHERE partner_id=? AND farm_id=? ORDER BY status, name', [$p, $f['id']]);
        foreach ($rows as &$r) { $r['active'] = (bool)$r['active']; $r['roleLabel'] = self::ROLES[$r['role']] ?? $r['role']; $r['notify'] = (bool)$r['notify']; $r['invitePending'] = $r['invite_expires'] !== null && $r['invite_expires'] >= Livestock::now(); }
        return ['members' => $rows, 'roles' => self::ROLES, 'perms' => self::PERMS, 'farm' => ['id' => $f['id'], 'name' => $f['name'], 'phone' => $f['phone'], 'owner' => $f['owner_name']]];
    }

    private function memberSave(string $p, array $a, object $b): array
    {
        $f = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $id = (string)($b->id ?? '');
        $name = Livestock::str($b, 'name', 120, true, 'Ad soyad');
        $role = (string)($b->role ?? '');
        if (!isset(self::ROLES[$role])) throw new RuntimeException('Rol seçin.', 422);
        $phone = DealerLogin::normalizePhone(Livestock::str($b, 'phone', 30, true, 'Cep telefonu'));
        if ($phone === '') throw new RuntimeException('Türkiye cep telefonu numarası girin (05xx xxx xx xx).', 422);
        $now = Livestock::now();
        $dup = $this->lv->one('SELECT id FROM lv_member WHERE partner_id=? AND farm_id=? AND phone=? AND status=\'aktif\' AND id<>?', [$p, $f['id'], $phone, $id]);
        if ($dup) throw new RuntimeException('Bu telefon numarası bu işletmenin ekibinde zaten kayıtlı.', 409);
        $notify = !isset($b->notify) || !empty($b->notify) ? 1 : 0;
        if ($id === '') {
            $n = (int)$this->lv->one("SELECT COUNT(*) n FROM lv_member WHERE partner_id=? AND farm_id=? AND status='aktif'", [$p, $f['id']])['n'];
            if ($n >= 30) throw new RuntimeException('Bir işletmede en fazla 30 etkin ekip üyesi olabilir.', 409);
            $id = Livestock::id();
            $this->db->prepare('INSERT INTO lv_member(partner_id,id,farm_id,name,phone,role,notify,author,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$p, $id, $f['id'], $name, $phone, $role, $notify, Livestock::who($a), $now, $now]);
            $this->lv->audit($p, $a, 'farm.member.add', $id, $f['name'].' · '.$name.' · '.self::ROLES[$role]);
        } else {
            $m = $this->member($p, $id);
            if ($m['farm_id'] !== $f['id']) throw new RuntimeException('Ekip üyesi bu işletmeye ait değil.', 422);
            $this->db->prepare('UPDATE lv_member SET name=?,phone=?,role=?,notify=?,updated_at=? WHERE partner_id=? AND id=?')->execute([$name, $phone, $role, $notify, $now, $p, $id]);
            // Rol değişince açık oturumlar yeni yetkiyle devam eder (yetki her istekte veritabanından okunur).
            $this->lv->audit($p, $a, 'farm.member.update', $id, $name.' · '.self::ROLES[$role]);
        }
        return ['id' => $id] + (!empty($b->invite) ? $this->memberInvite($p, $a, (object)['id' => $id, 'send' => $b->send ?? false]) : []);
    }

    private function member(string $p, string $id): array
    {
        if (!preg_match('/\A[a-f0-9]{24}\z/', $id)) throw new RuntimeException('Ekip üyesi bulunamadı.', 404);
        $m = $this->lv->one('SELECT * FROM lv_member WHERE partner_id=? AND id=?', [$p, $id]);
        if (!$m) throw new RuntimeException('Ekip üyesi bulunamadı.', 404);
        return $m;
    }

    /** Yeni davet bağlantısı: eski davet ve PIN geçersiz olur, açık oturumlar kapanır (telefon kaybolduğunda da kullanılır). */
    private function memberInvite(string $p, array $a, object $b): array
    {
        $m = $this->member($p, (string)($b->id ?? ''));
        $f = $this->lv->farm($p, $a, $m['farm_id']);
        if ($m['status'] !== 'aktif') throw new RuntimeException('Pasif ekip üyesine davet gönderilemez.', 409);
        $tok = self::token();
        $exp = self::plus('+'.self::INVITE_DAYS.' days');
        $this->db->prepare('UPDATE lv_member SET invite_hash=?,invite_expires=?,pin_hash=\'\',updated_at=? WHERE partner_id=? AND id=?')->execute([hash('sha256', $tok), $exp, Livestock::now(), $p, $m['id']]);
        $this->db->prepare('DELETE FROM lv_member_session WHERE partner_id=? AND member_id=?')->execute([$p, $m['id']]);
        $path = '/ciftlik#d='.$tok;
        $sent = null;
        if (!empty($b->send)) {
            $origin = rtrim((string)($b->origin ?? ''), '/');
            if (!preg_match('~\Ahttps?://[A-Za-z0-9.\-:]+\z~', $origin)) $origin = '';
            $clinic = $this->clinicName($p);
            $text = 'Sayın '.$m['name'].', '.$clinic.' sizi '.$f['name'].' çiftlik ekibine ekledi. Uygulamayı açıp PIN belirleyin: '.$origin.$path;
            try {
                $sent = (new PhoneGateway($this->db))->enqueue($p, 'sms', $m['phone'], $text, 'manual', 'invite:lvm:'.$m['id'].':'.substr(hash('sha256', $tok), 0, 10), 0, time(), time() + 86400 * 2, Livestock::who($a));
            } catch (RuntimeException $e) { $sent = $e->getMessage(); }
        }
        $this->lv->audit($p, $a, 'farm.member.invite', $m['id'], $m['name']);
        return ['invite' => $path, 'expires' => $exp, 'sent' => is_int($sent) ? true : ($sent === null ? null : (string)$sent)];
    }

    private function memberStatus(string $p, array $a, object $b): array
    {
        $m = $this->member($p, (string)($b->id ?? ''));
        $this->lv->farm($p, $a, $m['farm_id']);
        $st = (string)($b->status ?? '');
        if (!in_array($st, ['aktif', 'pasif'], true)) throw new RuntimeException('Durum geçersiz.', 422);
        $this->db->prepare('UPDATE lv_member SET status=?,updated_at=?'.($st === 'pasif' ? ',invite_hash=NULL,invite_expires=NULL' : '').' WHERE partner_id=? AND id=?')->execute([$st, Livestock::now(), $p, $m['id']]);
        if ($st === 'pasif') $this->db->prepare('DELETE FROM lv_member_session WHERE partner_id=? AND member_id=?')->execute([$p, $m['id']]);
        $this->lv->audit($p, $a, 'farm.member.status', $m['id'], $m['name'].' · '.$st);
        return ['ok' => true];
    }

    private function clinicName(string $p): string
    {
        $r = $this->lv->one('SELECT name FROM partner_account WHERE id=?', [$p]);
        return mb_substr(trim((string)($r['name'] ?? '')) ?: 'Veteriner hekiminiz', 0, 60);
    }

    /** Çiftlikten gelenler: uygulama bildirimleri, hasta/ölüm bildirimleri ve mesajlar tek listede. */
    private function inbox(string $p, array $a, ?string $branch): array
    {
        [$w, $args] = $this->lv->branchSql($branch);
        $rep = $this->lv->all("SELECT r.id,r.kind,r.at,r.status,r.created_at,r.data,f.name farm,an.tag,an.name animal,m.name member,m.role FROM lv_field_report r JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=r.partner_id AND f.id=r.farm_id
            LEFT JOIN lv_animal an ON an.partner_id=r.partner_id AND an.id=r.animal_id LEFT JOIN lv_member m ON m.partner_id=r.partner_id AND m.id=r.member_id WHERE r.partner_id=? AND r.status='bekliyor'$w ORDER BY r.created_at DESC LIMIT 100", [$p, ...$args]);
        foreach ($rep as &$r) $r['data'] = json_decode($r['data'], true) ?: [];
        return ['reports' => $rep, 'kinds' => self::REPORT_KINDS];
    }

    private function reports(string $p, array $a, ?string $branch, string $status): array
    {
        [$w, $args] = $this->lv->branchSql($branch);
        $s = in_array($status, ['bekliyor', 'onaylandi', 'reddedildi'], true) ? $status : 'bekliyor';
        $rows = $this->lv->all("SELECT r.*,f.name farm,an.tag,an.name animal,an.species,m.name member,m.role FROM lv_field_report r JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=r.partner_id AND f.id=r.farm_id
            LEFT JOIN lv_animal an ON an.partner_id=r.partner_id AND an.id=r.animal_id LEFT JOIN lv_member m ON m.partner_id=r.partner_id AND m.id=r.member_id WHERE r.partner_id=? AND r.status=?$w ORDER BY r.created_at DESC LIMIT 300", [$p, $s, ...$args]);
        foreach ($rows as &$r) { $r['data'] = json_decode($r['data'], true) ?: []; $r['kindLabel'] = self::REPORT_KINDS[$r['kind']] ?? $r['kind']; $r['roleLabel'] = self::ROLES[$r['role'] ?? ''] ?? ''; }
        return ['reports' => $rows, 'kinds' => self::REPORT_KINDS];
    }

    /**
     * Hekim kararı. İlaç bildirimi onaylanınca uygulama kaydı oluşur: arınma süresini hekim girer veya kayıtlı ürün kuralından gelir
     * (çiftçinin yazdığı süre kullanılmaz). Reddedilen bildirimde gerekçe zorunludur.
     */
    private function reportDecide(string $p, array $a, object $b): array
    {
        $r = $this->lv->one('SELECT * FROM lv_field_report WHERE partner_id=? AND id=? FOR UPDATE', [$p, (string)($b->id ?? '')]);
        if (!$r) throw new RuntimeException('Bildirim bulunamadı.', 404);
        $this->lv->farm($p, $a, $r['farm_id']);
        if ($r['status'] !== 'bekliyor') throw new RuntimeException('Bu bildirim zaten sonuçlandırılmış.', 409);
        $dec = (string)($b->decision ?? '');
        $note = Livestock::str($b, 'note', 400);
        $adminId = null;
        if ($dec === 'red') {
            if ($note === '') throw new RuntimeException('Reddetme gerekçesi yazın.', 422);
        } elseif ($dec === 'onay') {
            $d = json_decode($r['data'], true) ?: [];
            if ($r['kind'] === 'ilac') {
                if (!$r['animal_id']) throw new RuntimeException('Bildirimde hayvan yok.', 422);
                $x = (object)['op' => 'admin.record', 'opKey' => 'fr-'.$r['id'], 'animal' => $r['animal_id'], 'at' => substr($r['at'], 0, 16),
                    'productName' => Livestock::str($b, 'productName', 200) ?: (string)($d['product'] ?? ''), 'catalog' => mb_substr((string)($b->catalog ?? ''), 0, 40),
                    'dose' => Livestock::str($b, 'dose', 80) ?: (string)($d['dose'] ?? ''), 'route' => $b->route ?? ($d['route'] ?? ''),
                    'milkH' => $b->milkH ?? null, 'meatH' => $b->meatH ?? null, 'wdSource' => Livestock::str($b, 'wdSource', 300), 'wdConfirmed' => !empty($b->wdConfirmed),
                    'override' => Livestock::str($b, 'override', 300), 'device' => 'ciftlik-onay'];
                $res = $this->lv->post($a, $x);
                $adminId = (string)($res['id'] ?? '');
            } elseif ($r['kind'] === 'olum' && $r['animal_id']) {
                $an = $this->lv->one('SELECT status FROM lv_animal WHERE partner_id=? AND id=?', [$p, $r['animal_id']]);
                if (($an['status'] ?? '') === 'aktif') $this->lv->post($a, (object)['op' => 'animal.status', 'id' => $r['animal_id'], 'status' => 'oldu', 'at' => substr($r['at'], 0, 16), 'reason' => (string)($d['reason'] ?? 'hastalik'), 'note' => 'Çiftlik bildirimi: '.mb_substr((string)($d['text'] ?? ''), 0, 300)]);
            } elseif (in_array($r['kind'], ['hastalik', 'dogum_sorun'], true) && $r['animal_id'] && !empty($b->openCase)) {
                $this->lv->post($a, (object)['op' => 'case.open', 'animal' => $r['animal_id'], 'complaint' => mb_substr('Çiftlik bildirimi: '.(string)($d['text'] ?? ''), 0, 600), 'source' => 'yetistirici', 'sys' => $r['kind'] === 'dogum_sorun' ? 'ureme' : 'diger', 'triage' => !empty($d['urgent']) ? 'acil' : 'normal']);
            }
        } else throw new RuntimeException('Karar seçin.', 422);
        // Reddedilen hekim çağrısı güzergahtan düşer (yola çıkılmışsa ziyaret korunur).
        if ($r['kind'] === 'cagri' && $dec === 'red') $this->db->prepare("UPDATE lv_visit SET status='iptal',summary=?,updated_at=? WHERE partner_id=? AND report_id=? AND status='planli'")->execute(['Çağrı reddedildi: '.$note, Livestock::now(), $p, $r['id']]);
        $this->db->prepare('UPDATE lv_field_report SET status=?,admin_id=?,decided_by=?,decided_at=?,decision_note=? WHERE partner_id=? AND id=?')
            ->execute([$dec === 'onay' ? 'onaylandi' : 'reddedildi', $adminId ?: null, Livestock::who($a), Livestock::now(), $note, $p, $r['id']]);
        $this->lv->audit($p, $a, 'farm.report.'.$dec, $r['id'], $r['kind']);
        return ['ok' => true, 'admin' => $adminId];
    }

    /* ------------------------------------------------------------ fotoğraflar */

    private function photos(string $p, array $a, string $animal): array
    {
        $this->lv->animal($p, $a, $animal);
        return $this->lv->all('SELECT id,caption,width,height,author,created_at FROM lv_photo WHERE partner_id=? AND animal_id=? ORDER BY created_at', [$p, $animal]);
    }

    private function photoData(string $p, string $id, callable $guard): array
    {
        if (!preg_match('/\A[a-f0-9]{24}\z/', $id)) throw new RuntimeException('Fotoğraf bulunamadı.', 404);
        $r = $this->lv->one('SELECT * FROM lv_photo WHERE partner_id=? AND id=?', [$p, $id]);
        if (!$r) throw new RuntimeException('Fotoğraf bulunamadı.', 404);
        $guard($r);
        $bytes = @file_get_contents(self::photoPath($p, $id));
        if ($bytes === false) throw new RuntimeException('Fotoğraf dosyası bulunamadı.', 404);
        return ['image' => 'data:'.$r['mime'].';base64,'.base64_encode($bytes), 'caption' => $r['caption']];
    }

    /**
     * Fotoğraf yeniden kodlanır (konum dahil cihaz bilgileri silinir), en uzun kenar 1280 piksele indirilir. Hayvan başına en çok 3.
     * Dosya web'e açık klasörün dışında saklanır.
     */
    private function photoAdd(string $p, array $a, object $b, callable $animalOf): array
    {
        $an = $animalOf((string)($b->animal ?? ''));
        $image = (string)($b->image ?? '');
        if (strlen($image) > (int)(self::PHOTO_BYTES * 1.4) + 100) throw new RuntimeException('Fotoğraf çok büyük. Daha küçük bir fotoğraf seçin.', 413);
        if (!preg_match('~\Adata:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)\z~', $image, $m)) throw new RuntimeException('Fotoğraf okunamadı. JPG, PNG veya WEBP seçin.', 422);
        $raw = base64_decode($m[2], true);
        if ($raw === false || strlen($raw) > self::PHOTO_BYTES) throw new RuntimeException('Fotoğraf çok büyük. Daha küçük bir fotoğraf seçin.', 413);
        $info = @getimagesizefromstring($raw);
        if (!$info || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true) || $info[0] < 32 || $info[1] < 32 || $info[0] * $info[1] > 40_000_000) throw new RuntimeException('Geçerli bir fotoğraf seçin.', 422);
        // Satır kilidi: aynı hayvana aynı anda gelen yüklemeler sınırı aşamaz.
        $this->lv->one('SELECT id FROM lv_animal WHERE partner_id=? AND id=? FOR UPDATE', [$p, $an['id']]);
        $n = (int)$this->lv->one('SELECT COUNT(*) n FROM lv_photo WHERE partner_id=? AND animal_id=? FOR UPDATE', [$p, $an['id']])['n'];
        if ($n >= self::PHOTO_MAX) throw new RuntimeException('Bir hayvana en çok '.self::PHOTO_MAX.' fotoğraf eklenebilir. Önce birini silin.', 409);
        [$bytes, $mime, $w, $h] = self::reencode($raw, $info);
        $id = Livestock::id();
        $path = self::photoPath($p, $id);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Fotoğraf kaydedilemedi.', 500);
        $root = self::photoDir();
        if (!is_file($root.'/.htaccess')) @file_put_contents($root.'/.htaccess', "Require all denied\nDeny from all\n");
        $tmp = $dir.'/.'.$id.'.tmp';
        if (@file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes) || !@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('Fotoğraf kaydedilemedi.', 500); }
        $this->db->prepare('INSERT INTO lv_photo(partner_id,id,animal_id,farm_id,caption,mime,width,height,bytes,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $an['id'], $an['farm_id'], Livestock::str($b, 'caption', 120), $mime, $w, $h, strlen($bytes), Livestock::who($a), Livestock::now()]);
        $this->lv->audit($p, $a, 'animal.photo', $an['id'], (string)strlen($bytes).' bayt');
        return ['id' => $id];
    }

    /** @return array{0:string,1:string,2:int,3:int} */
    private static function reencode(string $raw, array $info): array
    {
        if (!function_exists('imagecreatefromstring')) return [$raw, (string)$info['mime'], (int)$info[0], (int)$info[1]];
        $src = @imagecreatefromstring($raw);
        if (!$src) throw new RuntimeException('Fotoğraf okunamadı.', 422);
        $w = imagesx($src); $h = imagesy($src);
        $k = min(1, 1280 / max($w, $h));
        $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start(); imagejpeg($dst, null, 82); $out = (string)ob_get_clean();
        imagedestroy($src); imagedestroy($dst);
        return [$out, 'image/jpeg', $nw, $nh];
    }

    /** Hekim her fotoğrafı silebilir; çiftlik ekibi yalnız kendi eklediğini 24 saat içinde silebilir. */
    private function photoDel(string $p, array $a, object $b, callable $animalOf, bool $farmer): array
    {
        $r = $this->lv->one('SELECT * FROM lv_photo WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$r) throw new RuntimeException('Fotoğraf bulunamadı.', 404);
        $animalOf($r['animal_id']);
        if ($farmer && ($r['author'] !== Livestock::who($a) || $r['created_at'] < self::plus('-24 hours'))) throw new RuntimeException('Bu fotoğrafı yalnız hekiminiz silebilir.', 403);
        $this->db->prepare('DELETE FROM lv_photo WHERE partner_id=? AND id=?')->execute([$p, $r['id']]);
        @unlink(self::photoPath($p, $r['id']));
        $this->lv->audit($p, $a, 'animal.photo.del', $r['animal_id']);
        return ['ok' => true];
    }

    /* ------------------------------------------------------------ Excel / CSV toplu hayvan aktarımı */

    /**
     * Satırlar istemcide okunur (XLSX/CSV) ve sütunlar eşleştirilmiş olarak gelir. Önizleme (dry) hiçbir şey yazmaz.
     * Mükerrer küpe/RFID (dosya içinde veya kayıtlı) satır satır raporlanır; diğer satırlar eklenir. Aynı dosya ikinci kez
     * gönderilirse kayıtlı küpeler "zaten var" sayılır, çift hayvan oluşmaz.
     */
    private function importAnimals(string $p, array $a, object $b, ?array $member): array
    {
        $farmId = $member ? $member['farm_id'] : (string)($b->farm ?? '');
        $f = $this->lv->farm($p, $a, $farmId);
        $rows = $b->rows ?? [];
        if (!is_array($rows) || !$rows) throw new RuntimeException('Aktarılacak satır yok.', 422);
        if (count($rows) > 2000) throw new RuntimeException('Tek seferde en çok 2000 satır aktarılabilir; dosyayı bölün.', 422);
        $dry = !empty($b->dry);
        $start = max(0, (int)($b->start ?? 0));
        $seen = []; $added = 0; $existing = 0; $problems = []; $ready = 0;
        $tags = [];
        foreach ($rows as $r) if (is_object($r)) foreach (['tag', 'rfid'] as $k) { $v = self::cleanTag($r->$k ?? ''); if ($v !== '') $tags[] = $v; }
        $known = [];
        foreach (array_chunk(array_values(array_unique($tags)), 500) as $ch) {
            $in = implode(',', array_fill(0, count($ch), '?'));
            foreach ($this->lv->all("SELECT tag,rfid,farm_id FROM lv_animal WHERE partner_id=? AND (tag IN ($in) OR rfid IN ($in))", [$p, ...$ch, ...$ch]) as $k) {
                if ($k['tag'] !== null) $known[$k['tag']] = $k['farm_id'];
                if ($k['rfid'] !== null) $known[$k['rfid']] = $k['farm_id'];
            }
        }
        $SP = ['sigir' => 'sigir', 'inek' => 'sigir', 'dana' => 'sigir', 'duve' => 'sigir', 'boga' => 'sigir', 'tosun' => 'sigir', 'buzagi' => 'sigir', 'sığır' => 'sigir',
            'manda' => 'manda', 'koyun' => 'koyun', 'kuzu' => 'koyun', 'koc' => 'koyun', 'koç' => 'koyun', 'toklu' => 'koyun', 'keci' => 'keci', 'keçi' => 'keci', 'oglak' => 'keci', 'oğlak' => 'keci', 'teke' => 'keci'];
        $male = ['e', 'erkek', 'm', 'boga', 'boğa', 'tosun', 'koc', 'koç', 'teke', 'erkek dana'];
        foreach ($rows as $i => $r) {
            $n = $start + $i + 2;
            if (!is_object($r)) { $problems[] = ['row' => $n, 'msg' => 'Satır okunamadı.']; continue; }
            $tag = self::cleanTag($r->tag ?? ''); $rfid = self::cleanTag($r->rfid ?? '');
            if ($tag === '' && $rfid === '') { $problems[] = ['row' => $n, 'msg' => 'Küpe veya RFID yok.']; continue; }
            $dupKey = $tag !== '' ? $tag : $rfid;
            if (isset($seen[$dupKey])) { $problems[] = ['row' => $n, 'msg' => 'Dosyada tekrar eden küpe: '.$dupKey]; continue; }
            $seen[$dupKey] = 1;
            if (($tag !== '' && isset($known[$tag])) || ($rfid !== '' && isset($known[$rfid]))) {
                $kf = $known[$tag] ?? $known[$rfid];
                if ($kf === $f['id']) { $existing++; continue; }
                $problems[] = ['row' => $n, 'msg' => 'Küpe başka bir işletmede kayıtlı: '.$dupKey]; continue;
            }
            $spRaw = mb_strtolower(strtr(trim((string)($r->species ?? '')), ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
            $sp = $SP[$spRaw] ?? ($SP[strtr($spRaw, ['ı' => 'i', 'ğ' => 'g', 'ü' => 'u', 'ş' => 's', 'ö' => 'o', 'ç' => 'c'])] ?? (string)($b->species ?? ''));
            if (!isset(Livestock::SPECIES[$sp])) { $problems[] = ['row' => $n, 'msg' => 'Tür okunamadı (sığır, manda, koyun, keçi).']; continue; }
            $sexRaw = mb_strtolower(strtr(trim((string)($r->sex ?? '')), ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
            $sex = in_array($sexRaw, $male, true) || in_array($spRaw, ['boga', 'boğa', 'tosun', 'koc', 'koç', 'teke'], true) ? 'E' : 'D';
            $birth = self::date((string)($r->birth ?? ''));
            if (($r->birth ?? '') !== '' && $birth === null) { $problems[] = ['row' => $n, 'msg' => 'Doğum tarihi okunamadı: '.mb_substr((string)$r->birth, 0, 20)]; continue; }
            if ($birth && $birth > self::today()) { $problems[] = ['row' => $n, 'msg' => 'Doğum tarihi ileri olamaz.']; continue; }
            if ($tag !== '' && !LivestockHerd::tagValid($sp, $tag) && empty($b->allowBadTag)) { $problems[] = ['row' => $n, 'msg' => 'Küpe biçimi resmî biçime uymuyor: '.$tag.' (yine de aktarmak için "biçimi uymayan küpeleri de al" seçin)']; continue; }
            $ready++;
            if ($dry) continue;
            try {
                $this->lv->post($a, (object)['op' => 'animal.save', 'farm' => $f['id'], 'species' => $sp, 'sex' => $sex, 'tag' => $tag, 'rfid' => $rfid,
                    'name' => mb_substr(trim((string)($r->name ?? '')), 0, 80), 'breed' => mb_substr(trim((string)($r->breed ?? '')), 0, 80), 'birth' => $birth,
                    'sire' => mb_substr(trim((string)($r->sire ?? '')), 0, 120), 'group' => mb_substr(trim((string)($r->group ?? '')), 0, 80), 'color' => mb_substr(trim((string)($r->color ?? '')), 0, 80),
                    'source' => 'kayit', 'notes' => mb_substr(trim((string)($r->notes ?? '')), 0, 1000), 'allowNoTag' => true]);
                $added++;
                if ($tag !== '') $known[$tag] = $f['id'];
                if ($rfid !== '') $known[$rfid] = $f['id'];
            } catch (RuntimeException $e) {
                $problems[] = ['row' => $n, 'msg' => $e->getMessage()];
            }
        }
        // Anne bağı: annenin küpesi dosyada verilmişse ikinci geçişte bağlanır (anne dosyanın ilerisinde olsa da).
        $linked = 0;
        if (!$dry) foreach ($rows as $r) {
            if (!is_object($r)) continue;
            $dam = self::cleanTag($r->dam ?? ''); $tag = self::cleanTag($r->tag ?? '');
            if ($dam === '' || $tag === '') continue;
            $d = $this->lv->one("SELECT id FROM lv_animal WHERE partner_id=? AND farm_id=? AND tag=? AND sex='D'", [$p, $f['id'], $dam]);
            if (!$d) continue;
            $q = $this->db->prepare('UPDATE lv_animal SET dam_id=? WHERE partner_id=? AND farm_id=? AND tag=? AND dam_id IS NULL AND id<>?');
            $q->execute([$d['id'], $p, $f['id'], $tag, $d['id']]);
            $linked += $q->rowCount();
        }
        if (!$dry) $this->lv->audit($p, $a, 'animal.import', $f['id'], "$added eklendi, $existing zaten vardı, ".count($problems).' sorun');
        return ['dry' => $dry, 'ready' => $ready, 'added' => $added, 'existing' => $existing, 'linked' => $linked, 'problems' => array_slice($problems, 0, 200), 'problemCount' => count($problems)];
    }

    private static function cleanTag(mixed $v): string
    {
        if (is_float($v) || is_int($v)) $v = number_format((float)$v, 0, '', '');
        $v = strtoupper(preg_replace('/[\s\-.]+/u', '', trim((string)$v)) ?? '');
        return preg_match('/\A[A-Z0-9]{1,40}\z/', $v) ? $v : ($v === '' ? '' : mb_substr($v, 0, 40));
    }

    /** 31.12.2020, 31/12/2020, 2020-12-31 veya Excel seri günü. */
    private static function date(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') return null;
        if (preg_match('/\A(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})\z/', $v, $m)) $v = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        elseif (preg_match('/\A\d{5}(\.\d+)?\z/', $v)) $v = (new \DateTimeImmutable('1899-12-30'))->modify('+'.(int)$v.' days')->format('Y-m-d');
        elseif (preg_match('/\A(\d{4})-(\d{2})-(\d{2})/', $v, $m)) $v = "$m[1]-$m[2]-$m[3]";
        else return null;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d && $d->format('Y-m-d') === $v && $v >= '1980-01-01' ? $v : null;
    }

    /* ------------------------------------------------------------ çiftlik (saha) uygulaması */

    /** Oturumsuz uçlar: davet kontrolü, PIN belirleme, telefon + PIN ile giriş. */
    public function auth(object $b, string $ip, DealerLogin $limit, int $now): array
    {
        $this->lv->ensure(); $this->ensure();
        $op = (string)($b->op ?? '');
        if ($op === 'invite.check' || $op === 'invite.accept') {
            $tok = (string)($b->invite ?? '');
            if (!preg_match('/\A[A-Za-z0-9_-]{24,64}\z/', $tok)) throw new RuntimeException('Davet bağlantısı geçersiz.', 404);
            $limit->throttle('lv-farm-inv:'.$ip, $now);
            $m = $this->lv->one("SELECT m.*,f.name farm FROM lv_member m JOIN lv_farm f ON f.partner_id=m.partner_id AND f.id=m.farm_id WHERE m.invite_hash=? AND m.status='aktif' AND f.archived=0", [hash('sha256', $tok)]);
            if (!$m || $m['invite_expires'] < Livestock::now()) throw new RuntimeException('Davet bağlantısının süresi dolmuş veya kullanılmış. Veteriner hekiminizden yeni davet isteyin.', 410);
            if ($op === 'invite.check') return ['name' => $m['name'], 'farm' => $m['farm'], 'role' => self::ROLES[$m['role']] ?? $m['role'], 'clinic' => $this->clinicName($m['partner_id']), 'phone' => self::maskPhone($m['phone'])];
            $pin = self::pin($b);
            $this->db->prepare('UPDATE lv_member SET pin_hash=?,invite_hash=NULL,invite_expires=NULL,last_seen=?,updated_at=? WHERE partner_id=? AND id=? AND invite_hash=?')
                ->execute([password_hash($pin, PASSWORD_DEFAULT), Livestock::now(), Livestock::now(), $m['partner_id'], $m['id'], hash('sha256', $tok)]);
            return $this->session($m, (string)($b->device ?? ''));
        }
        if ($op === 'login') {
            $phone = DealerLogin::normalizePhone(Livestock::str($b, 'phone', 30, true, 'Telefon'));
            if ($phone === '') throw new RuntimeException('Cep telefonu numaranızı girin.', 422);
            $limit->throttle('lv-farm-ip:'.$ip, $now);
            $limit->throttle('lv-farm-ph:'.$phone, $now);
            $pin = self::pin($b);
            $rows = $this->lv->all("SELECT m.*,f.name farm FROM lv_member m JOIN lv_farm f ON f.partner_id=m.partner_id AND f.id=m.farm_id WHERE m.phone=? AND m.status='aktif' AND m.pin_hash<>'' AND f.archived=0 LIMIT 20", [$phone]);
            $ok = array_values(array_filter($rows, static fn($m) => password_verify($pin, $m['pin_hash'])));
            if (!$ok) throw new RuntimeException('Telefon numarası veya PIN hatalı.', 401);
            $pick = (string)($b->member ?? '');
            if (count($ok) > 1 && $pick === '') return ['choose' => array_map(fn($m) => ['member' => $m['id'], 'farm' => $m['farm'], 'role' => self::ROLES[$m['role']] ?? $m['role'], 'clinic' => $this->clinicName($m['partner_id'])], $ok)];
            $m = $pick !== '' ? (array_values(array_filter($ok, static fn($x) => $x['id'] === $pick))[0] ?? null) : $ok[0];
            if (!$m) throw new RuntimeException('İşletme seçin.', 422);
            return $this->session($m, (string)($b->device ?? ''));
        }
        throw new RuntimeException('İşlem bulunamadı.', 404);
    }

    private static function pin(object $b): string
    {
        $pin = (string)($b->pin ?? '');
        if (!preg_match('/\A\d{6}\z/', $pin)) throw new RuntimeException('PIN 6 rakam olmalıdır.', 422);
        if (preg_match('/\A(\d)\1{5}\z/', $pin) || in_array($pin, ['123456', '654321', '012345', '123123'], true)) throw new RuntimeException('Bu PIN tahmin edilmesi kolay. Başka bir PIN seçin.', 422);
        return $pin;
    }

    private static function maskPhone(string $p): string { return strlen($p) >= 7 ? substr($p, 0, 4).' *** ** '.substr($p, -2) : ''; }

    private function session(array $m, string $device): array
    {
        $tok = self::token().self::token();
        $now = Livestock::now();
        $this->db->prepare('INSERT INTO lv_member_session(token_hash,partner_id,member_id,device,created_at,last_at,expires) VALUES (?,?,?,?,?,?,?)')
            ->execute([hash('sha256', $tok), $m['partner_id'], $m['id'], mb_substr(preg_replace('/[^\p{L}\p{N} ._\-\/()]/u', '', $device) ?? '', 0, 120), $now, $now, self::plus('+'.self::SESSION_DAYS.' days')]);
        // Bir kişinin en çok 5 cihaz oturumu olur; en eskiler kapanır.
        $old = $this->lv->all('SELECT token_hash FROM lv_member_session WHERE partner_id=? AND member_id=? ORDER BY last_at DESC LIMIT 100 OFFSET 5', [$m['partner_id'], $m['id']]);
        foreach ($old as $o) $this->db->prepare('DELETE FROM lv_member_session WHERE token_hash=?')->execute([$o['token_hash']]);
        return ['session' => $tok];
    }

    /** Oturum belirteci → çiftlik kişisi ve yapay "aktör" (yetki her istekte veritabanından okunur). */
    public function actor(string $token): array
    {
        $this->lv->ensure(); $this->ensure();
        if (!preg_match('/\A[A-Za-z0-9_-]{40,128}\z/', $token)) throw new RuntimeException('Oturum açın.', 401);
        $s = $this->lv->one('SELECT * FROM lv_member_session WHERE token_hash=?', [hash('sha256', $token)]);
        if (!$s || $s['expires'] < Livestock::now()) throw new RuntimeException('Oturumun süresi doldu. Telefon ve PIN ile yeniden girin.', 401);
        $m = $this->lv->one("SELECT m.*,f.name farm,f.branch,f.kind farm_kind,f.archived FROM lv_member m JOIN lv_farm f ON f.partner_id=m.partner_id AND f.id=m.farm_id WHERE m.partner_id=? AND m.id=?", [$s['partner_id'], $s['member_id']]);
        if (!$m || $m['status'] !== 'aktif' || (int)$m['archived'] || $m['pin_hash'] === '') throw new RuntimeException('Hesabınız kapatılmış. Veteriner hekiminizle görüşün.', 401);
        if (substr($s['last_at'], 0, 13) !== substr(Livestock::now(), 0, 13)) {
            $this->db->prepare('UPDATE lv_member_session SET last_at=?,expires=? WHERE token_hash=?')->execute([Livestock::now(), self::plus('+'.self::SESSION_DAYS.' days'), $s['token_hash']]);
            $this->db->prepare('UPDATE lv_member SET last_seen=? WHERE partner_id=? AND id=?')->execute([Livestock::now(), $m['partner_id'], $m['id']]);
        }
        $m['perms'] = self::PERMS[$m['role']] ?? self::PERMS['zootekni'];
        $m['actor'] = ['partner_id' => $m['partner_id'], 'role' => 'farmer', 'branch_id' => $m['branch'], 'name' => mb_substr($m['name'].' ('.(self::ROLES[$m['role']] ?? 'Çiftlik').')', 0, 120), 'member_id' => $m['id']];
        $m['token_hash'] = $s['token_hash'];
        return $m;
    }

    /** Hayvan bu kişinin işletmesinde mi? Değilse "bulunamadı" (başka işletmenin varlığı bile sızdırılmaz). */
    private function own(array $m, string $animal): array
    {
        if (!preg_match('/\A[a-f0-9]{24}\z/', $animal)) throw new RuntimeException('Hayvan bulunamadı.', 404);
        $an = $this->lv->one('SELECT * FROM lv_animal WHERE partner_id=? AND id=? AND farm_id=?', [$m['partner_id'], $animal, $m['farm_id']]);
        if (!$an) throw new RuntimeException('Hayvan bulunamadı.', 404);
        return $an;
    }

    private static function need(array $m, string $perm): void
    {
        if (empty($m['perms'][$perm])) throw new RuntimeException('Bu işlem için yetkiniz yok. Veteriner hekiminizden yetki isteyin.', 403);
    }

    public function fieldGet(array $m, array $q): array
    {
        $p = $m['partner_id']; $view = (string)($q['view'] ?? 'home');
        return match ($view) {
            'home' => $this->fieldHome($m),
            'animals' => $this->fieldAnimals($m, $q),
            'animal' => $this->fieldAnimal($m, (string)($q['id'] ?? '')),
            'photo' => $this->photoData($p, (string)($q['id'] ?? ''), fn(array $r) => $this->own($m, $r['animal_id'])),
            'reports' => ['reports' => $this->fieldReports($m)],
            default => str_starts_with($view, 'feed.') || str_starts_with($view, 'fin.') || str_starts_with($view, 'ration.')
                ? (new LivestockFeed($this->db, $this->lv))->fieldGet($m, $view, $q)
                : (str_starts_with($view, 'rec.') ? (new LivestockRecords($this->db, $this->lv))->fieldGet($m, substr($view, 4), $q) : throw new RuntimeException('Görünüm bulunamadı.', 404)),
        };
    }

    public function fieldPost(array $m, object $b): array
    {
        $op = (string)($b->op ?? '');
        $a = $m['actor']; $p = $m['partner_id'];
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $out = match (true) {
                $op === 'event' => $this->fieldEvent($m, $b),
                $op === 'animal.add' => $this->fieldAnimalAdd($m, $b),
                $op === 'animal.exit' => $this->fieldExit($m, $b),
                $op === 'report' => $this->fieldReport($m, $b),
                $op === 'photo.add' => (function () use ($m, $b, $p, $a) { self::need($m, 'photo'); return $this->photoAdd($p, $a, $b, fn(string $id) => $this->own($m, $id)); })(),
                $op === 'photo.del' => $this->photoDel($p, $a, $b, fn(string $id) => $this->own($m, $id), true),
                $op === 'tank' => (function () use ($m, $b, $a) { self::need($m, 'tank'); $b->farm = $m['farm_id']; $b->op = 'tank.save'; return $this->lv->post($a, $b); })(),
                $op === 'msg' => $this->fieldMessage($m, $b),
                $op === 'call' => (function () use ($m, $b) { self::need($m, 'report'); return (new LivestockRoute($this->db, $this->lv))->call($m, $b); })(),
                $op === 'notify' => (function () use ($m, $b, $p) { $this->db->prepare('UPDATE lv_member SET notify=? WHERE partner_id=? AND id=?')->execute([!empty($b->on) ? 1 : 0, $p, $m['id']]); return ['ok' => true]; })(),
                $op === 'logout' => (function () use ($m) { $this->db->prepare('DELETE FROM lv_member_session WHERE token_hash=?')->execute([$m['token_hash']]); return ['ok' => true]; })(),
                $op === 'pin' => $this->fieldPin($m, $b),
                $op === 'import.animals' => (function () use ($m, $b, $p, $a) { self::need($m, 'import'); return $this->importAnimals($p, $a, $b, $m); })(),
                str_starts_with($op, 'feed.') || str_starts_with($op, 'fin.') || str_starts_with($op, 'ration.') => (new LivestockFeed($this->db, $this->lv))->fieldPost($m, $op, $b),
                str_starts_with($op, 'rec.') => (new LivestockRecords($this->db, $this->lv))->fieldPost($m, substr($op, 4), $b),
                default => throw new RuntimeException('İşlem bulunamadı.', 404),
            };
            if ($own) $this->db->commit();
            return $out;
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function fieldPin(array $m, object $b): array
    {
        $old = (string)($b->old ?? '');
        $cur = $this->lv->one('SELECT pin_hash FROM lv_member WHERE partner_id=? AND id=?', [$m['partner_id'], $m['id']]);
        if (!password_verify($old, (string)($cur['pin_hash'] ?? ''))) throw new RuntimeException('Mevcut PIN hatalı.', 403);
        $pin = self::pin($b);
        $this->db->prepare('UPDATE lv_member SET pin_hash=?,updated_at=? WHERE partner_id=? AND id=?')->execute([password_hash($pin, PASSWORD_DEFAULT), Livestock::now(), $m['partner_id'], $m['id']]);
        $this->db->prepare('DELETE FROM lv_member_session WHERE partner_id=? AND member_id=? AND token_hash<>?')->execute([$m['partner_id'], $m['id'], $m['token_hash']]);
        return ['ok' => true];
    }

    private function fieldEvent(array $m, object $b): array
    {
        $kind = (string)($b->kind ?? '');
        if (!in_array($kind, $m['perms']['events'] ?? [], true)) throw new RuntimeException('Bu kayıt türü için yetkiniz yok.', 403);
        $an = $this->own($m, (string)($b->animal ?? ''));
        $b->animal = $an['id'];
        $b->device = 'ciftlik:'.mb_substr((string)($b->device ?? ''), 0, 40);
        if ($kind === 'move') {
            $g = Livestock::str($b, 'group', 80);
            $this->db->prepare('UPDATE lv_animal SET grp=?,updated_at=? WHERE partner_id=? AND id=?')->execute([$g, Livestock::now(), $m['partner_id'], $an['id']]);
            $b->op = 'event.add'; $b->notes = mb_substr('Grup: '.($an['grp'] ?: '—').' → '.($g ?: '—'), 0, 300);
        }
        // Doğumda yeni yavru da bu işletmeye açılır (yetki: doğum kaydı girebilen).
        if ($kind === 'calving' && is_array($b->calves ?? null)) foreach ($b->calves as $c) if (is_object($c)) $c->group = $c->group ?? 'Yavru';
        $b->op = 'event.add';
        return $this->lv->post($m['actor'], $b);
    }

    private function fieldAnimalAdd(array $m, object $b): array
    {
        self::need($m, 'animal');
        $b->op = 'animal.save'; $b->farm = $m['farm_id']; unset($b->id);
        if (($b->dam ?? '') !== '') $this->own($m, (string)$b->dam);
        $b->source = in_array($b->source ?? '', ['kayit', 'satinalma', 'dogum'], true) ? $b->source : 'kayit';
        return $this->lv->post($m['actor'], $b);
    }

    private function fieldExit(array $m, object $b): array
    {
        self::need($m, 'exit');
        $an = $this->own($m, (string)($b->animal ?? ''));
        return $this->lv->post($m['actor'], (object)['op' => 'animal.status', 'id' => $an['id'], 'status' => (string)($b->status ?? ''), 'at' => $b->at ?? '', 'reason' => (string)($b->reason ?? ''), 'note' => Livestock::str($b, 'note', 400)]);
    }

    /** İlaç / hastalık / ölüm bildirimi: hekim onayına düşer. Aynı işlem anahtarı ikinci kez gelirse yeni bildirim açılmaz. */
    private function fieldReport(array $m, object $b): array
    {
        self::need($m, 'report');
        $op = Livestock::opKey($b);
        $p = $m['partner_id'];
        // Kişi satırı kilidi: aynı kişinin eşzamanlı gönderimleri sıraya girer (tekrar anahtarı güncel okunur).
        $this->lv->one('SELECT id FROM lv_member WHERE partner_id=? AND id=? FOR UPDATE', [$p, $m['id']]);
        if ($prev = $this->lv->one('SELECT id FROM lv_field_report WHERE partner_id=? AND op_key=? FOR UPDATE', [$p, $op])) return ['id' => $prev['id'], 'duplicate' => true];
        $kind = (string)($b->kind ?? '');
        if (!isset(self::REPORT_KINDS[$kind])) throw new RuntimeException('Bildirim türü seçin.', 422);
        if ($kind === 'cagri') throw new RuntimeException('Hekim çağırmak için "Veteriner Hekim Çağır" düğmesini kullanın.', 422);
        $animal = (string)($b->animal ?? '');
        $an = $animal !== '' ? $this->own($m, $animal) : null;
        if (in_array($kind, ['ilac', 'olum'], true) && !$an) throw new RuntimeException('Hayvanı seçin.', 422);
        $at = Livestock::when($b, 'at', true, 'Zaman');
        $d = ['text' => Livestock::str($b, 'text', 1000), 'urgent' => !empty($b->urgent)];
        if ($kind === 'ilac') {
            $d += ['product' => Livestock::str($b, 'product', 200, true, 'İlaç / aşı adı'), 'dose' => Livestock::str($b, 'dose', 80), 'route' => Livestock::str($b, 'route', 40), 'lot' => Livestock::str($b, 'lot', 60), 'by' => Livestock::str($b, 'by', 120)];
        }
        if ($kind === 'olum') $d['reason'] = isset(Livestock::EXIT_REASONS[$b->reason ?? '']) ? $b->reason : 'hastalik';
        $n = (int)$this->lv->one('SELECT COUNT(*) n FROM lv_field_report WHERE partner_id=? AND member_id=? AND created_at>=?', [$p, $m['id'], self::today().' 00:00:00'])['n'];
        if ($n >= 200) throw new RuntimeException('Bugünkü bildirim sınırına ulaşıldı. Acil durumda hekiminizi arayın.', 429);
        $id = Livestock::id();
        try {
            $this->db->prepare('INSERT INTO lv_field_report(partner_id,id,op_key,farm_id,animal_id,member_id,kind,at,data,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$p, $id, $op, $m['farm_id'], $an['id'] ?? null, $m['id'], $kind, $at, json_encode($d, JSON_UNESCAPED_UNICODE), Livestock::now()]);
        } catch (\PDOException $e) {
            // Aynı anahtarla eşzamanlı ikinci gönderim (zayıf bağlantıda tekrar): ilk kayıt döner.
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            $prev = $this->lv->one('SELECT id FROM lv_field_report WHERE partner_id=? AND op_key=? FOR UPDATE', [$p, $op]);
            return ['id' => $prev['id'] ?? '', 'duplicate' => true];
        }
        $this->lv->audit($p, $m['actor'], 'farm.report', $id, $kind);
        return ['id' => $id];
    }

    private function fieldMessage(array $m, object $b): array
    {
        $text = Livestock::str($b, 'text', 1000, true, 'Mesaj');
        $p = $m['partner_id'];
        $n = (int)$this->lv->one('SELECT COUNT(*) n FROM lv_farmer_msg WHERE partner_id=? AND share_id=? AND created_at>=?', [$p, $m['id'], self::today().' 00:00:00'])['n'];
        if ($n >= 30) throw new RuntimeException('Bugün için mesaj sınırına ulaşıldı. Acil durumda veteriner hekiminizi arayın.', 429);
        $tag = '';
        if (($b->animal ?? '') !== '') { $an = $this->own($m, (string)$b->animal); $tag = (string)($an['tag'] ?? $an['name']); }
        $this->db->prepare('INSERT INTO lv_farmer_msg(partner_id,id,farm_id,share_id,tag,name,text,urgent,created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$p, Livestock::id(), $m['farm_id'], $m['id'], mb_substr($tag, 0, 40), mb_substr($m['name'], 0, 80), $text, !empty($b->urgent) ? 1 : 0, Livestock::now()]);
        return ['ok' => true];
    }

    private function fieldReports(array $m): array
    {
        $rows = $this->lv->all('SELECT r.id,r.kind,r.at,r.status,r.decision_note,r.data,r.created_at,an.tag FROM lv_field_report r LEFT JOIN lv_animal an ON an.partner_id=r.partner_id AND an.id=r.animal_id WHERE r.partner_id=? AND r.farm_id=? ORDER BY r.created_at DESC LIMIT 60', [$m['partner_id'], $m['farm_id']]);
        foreach ($rows as &$r) { $r['data'] = json_decode($r['data'], true) ?: []; $r['kindLabel'] = self::REPORT_KINDS[$r['kind']] ?? $r['kind']; }
        return $rows;
    }

    /** Ana ekran: bugünkü işler, arınmadaki hayvanlar, sayılar, son kayıtlar ve hekimin sonraki ziyareti. */
    private function fieldHome(array $m): array
    {
        $p = $m['partner_id']; $farm = $m['farm_id']; $now = Livestock::now(); $today = self::today();
        $a = ['partner_id' => $p, 'role' => 'dealer', 'branch_id' => $m['branch'], 'name' => 'Çiftlik'];
        $wl = (new LivestockHerd($this->db, $this->lv))->get($p, $a, null, 'worklist', ['farm' => $farm, 'days' => 7]);
        $tasks = array_values(array_map(static fn($x) => ['due' => $x['due'] ?? null, 'tag' => $x['tag'] ?? '', 'animal' => $x['animal'] ?? ($x['animalId'] ?? null), 'title' => $x['title'] ?? '', 'type' => $x['type'] ?? '', 'late' => ($x['prio'] ?? 2) === 1],
            array_filter($wl['items'] ?? [], static fn($x) => in_array($x['type'] ?? '', ['calving', 'dryoff', 'protocol', 'dose', 'sync', 'heat', 'fresh', 'pregcheck', 'hoof'], true))));
        $wdRows = $this->lv->all("SELECT DISTINCT animal_id FROM lv_admin WHERE partner_id=? AND farm_id=? AND voided=0 AND skipped=0 AND (milk_h IS NULL OR meat_h IS NULL OR milk_until>? OR meat_until>?)", [$p, $farm, $now, $now]);
        $wdAll = $this->lv->withdrawalMany($p, array_column($wdRows, 'animal_id'), $now);
        $wd = [];
        foreach ($wdRows as $r) {
            $w = $wdAll[$r['animal_id']];
            if (!$w['milk']['active'] && !$w['meat']['active']) continue;
            $an = $this->lv->one('SELECT id,tag,name FROM lv_animal WHERE partner_id=? AND id=?', [$p, $r['animal_id']]);
            $wd[] = ['id' => $an['id'], 'tag' => $an['tag'] ?: $an['name'], 'milk' => $w['milk']['active'] ? ($w['milk']['until'] ?: 'bilinmiyor') : null, 'meat' => $w['meat']['active'] ? ($w['meat']['until'] ?: 'bilinmiyor') : null];
        }
        $counts = $this->lv->all("SELECT species, sex, COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' GROUP BY species, sex", [$p, $farm]);
        $groups = array_column($this->lv->all("SELECT DISTINCT grp FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' AND grp<>'' ORDER BY grp LIMIT 100", [$p, $farm]), 'grp');
        $mine = $this->lv->all("SELECT e.kind,e.at,e.num,a.tag FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id WHERE e.partner_id=? AND e.farm_id=? AND (e.author=? OR e.author LIKE ?) AND e.voided=0 ORDER BY e.created_at DESC LIMIT 15", [$p, $farm, $m['actor']['name'], addcslashes(mb_substr($m['name'], 0, 100), '%_\\').' (%)']);
        $next = $this->lv->one("SELECT day,tm,vet FROM lv_visit WHERE partner_id=? AND farm_id=? AND status IN ('planli','yolda') AND day>=? ORDER BY day,tm LIMIT 1", [$p, $farm, $today]);
        $pending = (int)$this->lv->one("SELECT COUNT(*) n FROM lv_field_report WHERE partner_id=? AND farm_id=? AND status='bekliyor'", [$p, $farm])['n'];
        $clinic = $this->lv->one('SELECT name,phone FROM partner_account WHERE id=?', [$p]);
        $farmRow = $this->lv->one('SELECT kind FROM lv_farm WHERE partner_id=? AND id=?', [$p, $farm]);
        return ['me' => ['name' => $m['name'], 'role' => $m['role'], 'roleLabel' => self::ROLES[$m['role']] ?? $m['role'], 'notify' => (bool)$m['notify'], 'perms' => $m['perms']],
            'farm' => ['name' => $m['farm'], 'kind' => $farmRow['kind'] ?? '', 'kindLabel' => Livestock::FARM_KINDS[$farmRow['kind'] ?? ''] ?? ''], 'clinic' => ['name' => $clinic['name'] ?? '', 'phone' => $clinic['phone'] ?? ''],
            'route' => (function () use ($p, $farm) { try { return (new LivestockRoute($this->db, $this->lv))->farmState($p, $farm); } catch (\Throwable $e) { error_log('VetZimo farm route: '.$e->getMessage()); return null; } })(),
            'tasks' => array_slice($tasks, 0, 80), 'withdrawals' => $wd, 'counts' => $counts, 'groups' => $groups, 'mine' => $mine, 'nextVisit' => $next, 'pendingReports' => $pending,
            'species' => Livestock::SPECIES, 'reportKinds' => array_diff_key(self::REPORT_KINDS, ['cagri' => 1]), 'exitReasons' => Livestock::EXIT_REASONS, 'generated' => $now];
    }

    private function fieldAnimals(array $m, array $q): array
    {
        $p = $m['partner_id'];
        $rows = $this->lv->all("SELECT id,tag,rfid,name,species,sex,breed,birth,grp,lactation,status,dam_id FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' ORDER BY tag LIMIT 5000", [$p, $m['farm_id']]);
        $ids = array_column($rows, 'id');
        $wd = $ids ? $this->lv->withdrawalMany($p, $ids) : [];
        $evs = $ids ? $this->lv->reproEventsMany($p, $ids) : [];
        $set = $this->lv->settings($p);
        $photos = [];
        foreach ($ids ? $this->lv->all('SELECT animal_id,COUNT(*) n FROM lv_photo WHERE partner_id=? AND farm_id=? GROUP BY animal_id', [$p, $m['farm_id']]) : [] as $r) $photos[$r['animal_id']] = (int)$r['n'];
        foreach ($rows as &$r) {
            $w = $wd[$r['id']] ?? null;
            $r['wdMilk'] = $w && $w['milk']['active']; $r['wdMeat'] = $w && $w['meat']['active'];
            $st = $r['sex'] === 'D' ? $this->lv->reproState($p, $r['id'], $r, false, $evs[$r['id']] ?? [], $set) : null;
            $r['repro'] = $st ? ['label' => $st['label'], 'state' => $st['state'], 'expected' => $st['expected']] : null;
            $r['photos'] = $photos[$r['id']] ?? 0;
        }
        return ['animals' => $rows];
    }

    private function fieldAnimal(array $m, string $id): array
    {
        $an = $this->own($m, $id);
        $p = $m['partner_id'];
        $ev = $this->lv->all('SELECT id,kind,at,num,data,author FROM lv_event WHERE partner_id=? AND animal_id=? AND voided=0 ORDER BY at DESC LIMIT 60', [$p, $id]);
        foreach ($ev as &$e) $e['data'] = json_decode((string)$e['data'], true) ?: [];
        unset($e);
        $adm = $this->lv->all('SELECT product_name,at,milk_until,meat_until,milk_h,meat_h FROM lv_admin WHERE partner_id=? AND animal_id=? AND voided=0 AND skipped=0 ORDER BY at DESC LIMIT 20', [$p, $id]);
        $weights = $this->lv->all("SELECT at,num FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='weight' AND voided=0 ORDER BY at LIMIT 200", [$p, $id]);
        $milk = $this->lv->all("SELECT DATE(at) day,SUM(num) l FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='milk' AND voided=0 AND at>=? GROUP BY DATE(at) ORDER BY day", [$p, $id, self::plus('-120 days')]);
        $dam = $an['dam_id'] ? $this->lv->one('SELECT id,tag,name FROM lv_animal WHERE partner_id=? AND id=? AND farm_id=?', [$p, $an['dam_id'], $m['farm_id']]) : null;
        $young = $this->lv->all('SELECT id,tag,name,birth,sex FROM lv_animal WHERE partner_id=? AND dam_id=? AND farm_id=? ORDER BY birth DESC LIMIT 20', [$p, $id, $m['farm_id']]);
        $repro = $an['sex'] === 'D' ? $this->lv->reproState($p, $id, $an) : null;
        return ['animal' => $an, 'events' => $ev, 'admins' => $adm, 'withdrawal' => $this->lv->withdrawal($p, $id), 'repro' => $repro, 'weights' => $weights, 'milk' => $milk,
            'dam' => $dam, 'young' => $young, 'photos' => $this->lv->all('SELECT id,caption,author,created_at FROM lv_photo WHERE partner_id=? AND animal_id=? ORDER BY created_at', [$p, $id])];
    }

    /* ------------------------------------------------------------ günlük çiftlik bildirimi */

    /**
     * Her ekip üyesine günde en çok bir SMS: bugün biten arınmalar, 7 gün içindeki doğumlar, bugünkü tedavi dozları ve gebelik
     * muayenesi. Bildirimi kapatan, pasif ya da hiç giriş yapmamış kişiye gitmez. Tekrar çalıştırmada ikinci SMS oluşmaz.
     */
    public function daily(int $now, int $limit = 5000): array
    {
        $this->lv->ensure(); $this->ensure();
        $today = self::today();
        $hour = (int)(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone(Livestock::TZ))->format('G');
        if ($hour < 7 || $hour >= 20) return ['sent' => 0, 'skipped' => 'saat'];
        $sent = 0; $seen = 0; $herd = new LivestockHerd($this->db, $this->lv); $gw = new PhoneGateway($this->db);
        $rows = $this->lv->all("SELECT m.*,f.branch,f.name farm FROM lv_member m JOIN lv_farm f ON f.partner_id=m.partner_id AND f.id=m.farm_id
            WHERE m.status='aktif' AND m.notify=1 AND m.pin_hash<>'' AND f.archived=0 AND NOT EXISTS (SELECT 1 FROM lv_notify_log l WHERE l.partner_id=m.partner_id AND l.member_id=m.id AND l.day=?) LIMIT $limit", [$today]);
        $cache = [];
        foreach ($rows as $m) {
            $seen++;
            $key = $m['partner_id'].':'.$m['farm_id'];
            if (!isset($cache[$key])) {
                $a = ['partner_id' => $m['partner_id'], 'role' => 'dealer', 'branch_id' => $m['branch'], 'name' => 'Günlük bildirim'];
                try { $wl = $herd->get($m['partner_id'], $a, null, 'worklist', ['farm' => $m['farm_id'], 'days' => 7]); } catch (\Throwable) { $wl = ['items' => []]; }
                $items = ['calving' => 0, 'dose' => 0, 'pregcheck' => 0, 'dryoff' => 0, 'protocol' => 0];
                foreach ($wl['items'] ?? [] as $x) if (isset($items[$x['type'] ?? '']) && (($x['type'] === 'calving') || ($x['due'] ?? '9') <= $today)) $items[$x['type']]++;
                $ends = $this->lv->all("SELECT a.tag FROM lv_admin d JOIN lv_animal a ON a.partner_id=d.partner_id AND a.id=d.animal_id WHERE d.partner_id=? AND d.farm_id=? AND d.voided=0 AND d.skipped=0 AND ((d.milk_until BETWEEN ? AND ?) OR (d.meat_until BETWEEN ? AND ?)) LIMIT 20",
                    [$m['partner_id'], $m['farm_id'], $today.' 00:00:00', $today.' 23:59:59', $today.' 00:00:00', $today.' 23:59:59']);
                $cache[$key] = [$items, array_values(array_unique(array_filter(array_column($ends, 'tag'))))];
            }
            [$items, $ends] = $cache[$key];
            $parts = [];
            if ($ends) $parts[] = 'Arınması bugün biten: '.implode(', ', array_slice($ends, 0, 4)).(count($ends) > 4 ? ' +'.(count($ends) - 4) : '');
            if ($items['dose']) $parts[] = 'Bugün tedavi dozu: '.$items['dose'];
            if ($items['protocol']) $parts[] = 'Üreme protokol adımı: '.$items['protocol'];
            if ($items['calving']) $parts[] = '7 gün içinde doğum: '.$items['calving'];
            if ($items['pregcheck']) $parts[] = 'Gebelik muayenesi: '.$items['pregcheck'];
            if ($items['dryoff']) $parts[] = 'Kuruya çıkacak: '.$items['dryoff'];
            $outbox = null;
            if ($parts) {
                $text = mb_substr($m['farm'].' bugün: '.implode('; ', $parts).'. Ayrıntı uygulamada. '.$this->clinicName($m['partner_id']), 0, 300);
                try { $outbox = $gw->enqueue($m['partner_id'], 'sms', $m['phone'], $text, 'reminder', 'lvfarm:'.$m['id'].':'.$today, 1, $now, $now + 6 * 3600); $sent++; }
                catch (RuntimeException) { $outbox = null; }
            }
            $this->db->prepare('INSERT IGNORE INTO lv_notify_log(partner_id,member_id,day,items,outbox_id,created_at) VALUES (?,?,?,?,?,?)')->execute([$m['partner_id'], $m['id'], $today, count($parts), $outbox, Livestock::now()]);
        }
        // 60 günden eski bildirim günlükleri ve süresi geçmiş oturumlar temizlenir.
        $this->db->prepare('DELETE FROM lv_notify_log WHERE day<?')->execute([(new \DateTimeImmutable($today))->modify('-60 days')->format('Y-m-d')]);
        $this->db->prepare('DELETE FROM lv_member_session WHERE expires<?')->execute([Livestock::now()]);
        return ['sent' => $sent, 'members' => $seen];
    }

    /* ------------------------------------------------------------ temizlik */

    public static function clearFarms(PDO $db, string $p, array $farms): void
    {
        if (!$farms) return;
        $in = implode(',', array_fill(0, count($farms), '?'));
        try {
            $q = $db->prepare("SELECT id FROM lv_photo WHERE partner_id=? AND farm_id IN ($in)"); $q->execute([$p, ...$farms]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) @unlink(self::photoPath($p, (string)$id));
        } catch (\PDOException) {}
        try { $q = $db->prepare("SELECT id FROM lv_member WHERE partner_id=? AND farm_id IN ($in)"); $q->execute([$p, ...$farms]); $mem = $q->fetchAll(PDO::FETCH_COLUMN); } catch (\PDOException) { $mem = []; }
        if ($mem) {
            $mi = implode(',', array_fill(0, count($mem), '?'));
            foreach (['lv_member_session', 'lv_notify_log'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=? AND member_id IN ($mi)")->execute([$p, ...$mem]); } catch (\PDOException) {} }
        }
        foreach (['lv_member', 'lv_field_report', 'lv_photo'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=? AND farm_id IN ($in)")->execute([$p, ...$farms]); } catch (\PDOException) {} }
    }

    public static function purge(PDO $db, string $p): void
    {
        foreach (['lv_member', 'lv_member_session', 'lv_field_report', 'lv_photo', 'lv_notify_log'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=?")->execute([$p]); } catch (\PDOException) {} }
        $dir = self::photoDir().'/'.substr($p, 0, 2).'/'.$p;
        if (preg_match('/\A[a-f0-9]{32}\z/', $p) && is_dir($dir)) { foreach (glob($dir.'/*') ?: [] as $f) @unlink($f); foreach (glob($dir.'/.*.tmp') ?: [] as $f) @unlink($f); @rmdir($dir); }
    }
}
