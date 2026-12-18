<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Büyükbaş ve küçükbaş (sığır, manda, koyun, keçi) klinik ve sürü sağlığı.
 * Aynı VetZimo hesabı, müşteri, ürün/stok ve satış altyapısını kullanır; hayvana özgü kayıtlar bu tablolardadır.
 *
 * Temel kurallar (kabul testleri):
 *  - Hayvanın kurum içi kimliği değişmez; küpe/RFID değişince eski değer geçmişe yazılır, geçmiş kayıtlar aynı hayvanda kalır.
 *  - Sağlık, üreme ve üretim durumları ayrı boyutlardır (biri diğerini ezmez).
 *  - Planlanan doz stok düşürmez; yalnız fiili uygulama tek parti hareketi oluşturur. Aynı işlem anahtarı ikinci kez gelirse yeni kayıt/stok hareketi oluşmaz.
 *  - Süt ve et arınması her uygulama için ayrı hesaplanır, hayvanın kısıtı en geç bitiştir; bilinmeyen süre sıfır sayılmaz (doğrulama bekleyen kısıt).
 *  - Arınma sürerken tanka katma / kesime sevk engellenir; vaka kapanınca arınma kalkmaz.
 *  - Toplu uygulamanın aday listesi oluşturulduğu andaki hâliyle saklanır; sonradan gruba giren hayvan etkilenmez.
 */
final class Livestock
{
    public const SPECIES = ['sigir'=>'Sığır','manda'=>'Manda','koyun'=>'Koyun','keci'=>'Keçi'];
    /** Tür bazlı başlangıç değerleri (gün). Hekim Ayarlar'dan değiştirir; sabit klinik doğru kabul edilmez. */
    public const DEFAULTS = [
        'sigir'=>['sponge'=>7,'gestation'=>283,'cycle'=>21,'dryOff'=>60,'pregCheck'=>32,'vwp'=>50],
        'manda'=>['sponge'=>7,'gestation'=>310,'cycle'=>21,'dryOff'=>60,'pregCheck'=>40,'vwp'=>60],
        'koyun'=>['sponge'=>12,'gestation'=>150,'cycle'=>17,'dryOff'=>45,'pregCheck'=>35,'vwp'=>40],
        'keci'=>['sponge'=>11,'gestation'=>150,'cycle'=>21,'dryOff'=>45,'pregCheck'=>35,'vwp'=>40],
    ];
    public const FARM_KINDS = ['sut'=>'Süt sığırcılığı','besi'=>'Besi','damizlik'=>'Damızlık','karma'=>'Karma işletme','manda'=>'Manda','koyun'=>'Koyunculuk','keci'=>'Keçicilik'];
    public const EVENT_KINDS = ['heat','insemination','pregcheck','calving','abort','dryoff','milk','weight','mastitis','hoof','vaccine','note','move','bcs','colostrum','weaning','sync_in','sync_out','fresh','famacha','fec','shearing','ram'];
    /** Sürüden çıkış nedenleri (ayıklama analizi). */
    public const EXIT_REASONS = ['ureme'=>'Üreme sorunu','meme'=>'Meme / mastitis','ayak'=>'Ayak / topallık','metabolik'=>'Metabolik','verim'=>'Düşük verim','yas'=>'Yaş','kaza'=>'Kaza / yaralanma','hastalik'=>'Diğer hastalık','satis'=>'Damızlık / canlı satış','besi'=>'Besi sonu kesim','diger'=>'Diğer'];
    public const OUTCOMES = ['iyilesti'=>'İyileşti','kismi'=>'Kısmi yanıt','devam'=>'Devam ediyor','sevk'=>'Sevk edildi','sonlandirildi'=>'Tedavi sonlandırıldı','kesim'=>'Kesime ayrıldı','oldu'=>'Öldü'];
    public const SYSTEMS = ['meme'=>'Meme','ayak'=>'Ayak / hareket','sindirim'=>'Sindirim','solunum'=>'Solunum','ureme'=>'Üreme','metabolik'=>'Metabolik / geçiş','buzagi'=>'Buzağı / genç','deri'=>'Deri / parazit','diger'=>'Diğer'];
    public const TZ = 'Europe/Istanbul';
    private static bool $ready = false;

    public function __construct(private readonly PDO $db) {}

    /* ------------------------------------------------------------------ şema */

    public function ensure(): void
    {
        if (self::$ready) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_farm (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, branch VARCHAR(80) NOT NULL DEFAULT '', client_id VARCHAR(80) NOT NULL DEFAULT '',
            name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'sut', reg_no VARCHAR(40) NOT NULL DEFAULT '', owner_name VARCHAR(160) NOT NULL DEFAULT '',
            phone VARCHAR(40) NOT NULL DEFAULT '', address VARCHAR(400) NOT NULL DEFAULT '', lat DECIMAL(9,6) NULL, lng DECIMAL(9,6) NULL,
            notes TEXT NULL, archived TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), KEY lv_farm_branch(partner_id,branch,archived)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_animal (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, species VARCHAR(10) NOT NULL,
            tag VARCHAR(40) NULL, rfid VARCHAR(40) NULL, name VARCHAR(80) NOT NULL DEFAULT '', breed VARCHAR(80) NOT NULL DEFAULT '', sex CHAR(1) NOT NULL DEFAULT 'D',
            birth DATE NULL, birth_estimated TINYINT(1) NOT NULL DEFAULT 0, dam_id CHAR(24) NULL, sire VARCHAR(120) NOT NULL DEFAULT '', grp VARCHAR(80) NOT NULL DEFAULT '',
            source VARCHAR(20) NOT NULL DEFAULT 'kayit', source_farm VARCHAR(160) NOT NULL DEFAULT '', arrived DATE NULL, color VARCHAR(80) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'aktif', status_at DATETIME NULL, status_note VARCHAR(400) NOT NULL DEFAULT '',
            lactation INT NOT NULL DEFAULT 0, notes TEXT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_animal_tag(partner_id,tag), UNIQUE KEY lv_animal_rfid(partner_id,rfid),
            KEY lv_animal_farm(partner_id,farm_id,status), KEY lv_animal_dam(partner_id,dam_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_tag_history (
            partner_id CHAR(32) NOT NULL, animal_id CHAR(24) NOT NULL, kind VARCHAR(6) NOT NULL, old_value VARCHAR(40) NOT NULL DEFAULT '',
            new_value VARCHAR(40) NOT NULL DEFAULT '', reason VARCHAR(200) NOT NULL DEFAULT '', at DATETIME NOT NULL, author VARCHAR(120) NOT NULL DEFAULT '',
            KEY lv_tag_a(partner_id,animal_id), KEY lv_tag_old(partner_id,old_value)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_case (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, animal_id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL,
            opened DATETIME NOT NULL, source VARCHAR(20) NOT NULL DEFAULT 'hekim', complaint VARCHAR(600) NOT NULL DEFAULT '', onset DATETIME NULL,
            sys VARCHAR(12) NOT NULL DEFAULT 'diger', dx_pre VARCHAR(200) NOT NULL DEFAULT '', dx_final VARCHAR(200) NOT NULL DEFAULT '', dx_kind VARCHAR(12) NOT NULL DEFAULT 'on',
            triage VARCHAR(10) NOT NULL DEFAULT 'normal', status VARCHAR(12) NOT NULL DEFAULT 'acik', outcome VARCHAR(16) NULL, outcome_at DATETIME NULL, outcome_note VARCHAR(600) NOT NULL DEFAULT '',
            relapse_of CHAR(24) NULL, quarter VARCHAR(8) NOT NULL DEFAULT '', author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), KEY lv_case_animal(partner_id,animal_id,status), KEY lv_case_farm(partner_id,farm_id,opened)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_exam (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, case_id CHAR(24) NULL, animal_id CHAR(24) NOT NULL, at DATETIME NOT NULL,
            temp DECIMAL(4,1) NULL, pulse SMALLINT NULL, resp SMALLINT NULL, rumen DECIMAL(4,1) NULL, bcs DECIMAL(3,2) NULL, weight DECIMAL(7,1) NULL, weight_src VARCHAR(12) NOT NULL DEFAULT '',
            appetite VARCHAR(20) NOT NULL DEFAULT '', hydration VARCHAR(20) NOT NULL DEFAULT '', mucosa VARCHAR(20) NOT NULL DEFAULT '', findings TEXT NULL, author VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL, PRIMARY KEY(partner_id,id), KEY lv_exam_a(partner_id,animal_id,at)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_rule (
            partner_id CHAR(32) NOT NULL, product_id VARCHAR(80) NOT NULL, species VARCHAR(10) NOT NULL, route VARCHAR(20) NOT NULL DEFAULT '',
            milk_h INT NULL, meat_h INT NULL, active_subst VARCHAR(160) NOT NULL DEFAULT '', conc VARCHAR(60) NOT NULL DEFAULT '', source VARCHAR(300) NOT NULL DEFAULT '',
            lactating_ok TINYINT(1) NOT NULL DEFAULT 1, pregnant_ok TINYINT(1) NOT NULL DEFAULT 1, author VARCHAR(120) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,product_id,species,route)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_plan (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, version INT NOT NULL DEFAULT 1, case_id CHAR(24) NULL, animal_id CHAR(24) NOT NULL,
            product_id VARCHAR(80) NOT NULL DEFAULT '', product_name VARCHAR(200) NOT NULL, route VARCHAR(80) NOT NULL DEFAULT '', dose VARCHAR(80) NOT NULL DEFAULT '',
            qty_each INT NOT NULL DEFAULT 1, doses INT NOT NULL DEFAULT 1, every_h INT NOT NULL DEFAULT 24, starts DATETIME NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'onayli', approved_by VARCHAR(120) NOT NULL DEFAULT '', note VARCHAR(400) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), KEY lv_plan_a(partner_id,animal_id,status)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_admin (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, op_key VARCHAR(64) NOT NULL, animal_id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL,
            case_id CHAR(24) NULL, plan_id CHAR(24) NULL, plan_version INT NULL, batch_id CHAR(24) NULL, product_id VARCHAR(80) NOT NULL DEFAULT '', product_name VARCHAR(200) NOT NULL,
            lot_id VARCHAR(80) NOT NULL DEFAULT '', lot_serial VARCHAR(80) NOT NULL DEFAULT '', lot_expiry VARCHAR(10) NOT NULL DEFAULT '', qty INT NOT NULL DEFAULT 0, dose VARCHAR(80) NOT NULL DEFAULT '',
            route VARCHAR(80) NOT NULL DEFAULT '', site VARCHAR(80) NOT NULL DEFAULT '', at DATETIME NOT NULL, author VARCHAR(120) NOT NULL DEFAULT '', device VARCHAR(64) NOT NULL DEFAULT '',
            skipped TINYINT(1) NOT NULL DEFAULT 0, skip_reason VARCHAR(300) NOT NULL DEFAULT '',
            milk_h INT NULL, meat_h INT NULL, milk_until DATETIME NULL, meat_until DATETIME NULL, wd_source VARCHAR(300) NOT NULL DEFAULT '',
            stock_move VARCHAR(64) NOT NULL DEFAULT '', review TINYINT(1) NOT NULL DEFAULT 0, review_note VARCHAR(300) NOT NULL DEFAULT '',
            voided TINYINT(1) NOT NULL DEFAULT 0, void_reason VARCHAR(300) NOT NULL DEFAULT '', voided_at DATETIME NULL, voided_by VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL, synced_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_admin_op(partner_id,op_key), KEY lv_admin_a(partner_id,animal_id,at), KEY lv_admin_lot(partner_id,lot_id), KEY lv_admin_batch(partner_id,batch_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_release (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, animal_id CHAR(24) NOT NULL, kind VARCHAR(4) NOT NULL, at DATETIME NOT NULL,
            reason VARCHAR(300) NOT NULL, test VARCHAR(200) NOT NULL DEFAULT '', author VARCHAR(120) NOT NULL DEFAULT '', PRIMARY KEY(partner_id,id), KEY lv_rel_a(partner_id,animal_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_batch (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, title VARCHAR(160) NOT NULL, product_id VARCHAR(80) NOT NULL DEFAULT '',
            product_name VARCHAR(200) NOT NULL, route VARCHAR(80) NOT NULL DEFAULT '', dose VARCHAR(80) NOT NULL DEFAULT '', qty_each INT NOT NULL DEFAULT 1, lot_id VARCHAR(80) NOT NULL DEFAULT '',
            criteria TEXT NULL, snapshot MEDIUMTEXT NOT NULL, approved_by VARCHAR(120) NOT NULL DEFAULT '', booster_days INT NULL, status VARCHAR(10) NOT NULL DEFAULT 'acik',
            created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(partner_id,id), KEY lv_batch_f(partner_id,farm_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_event (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, op_key VARCHAR(64) NOT NULL, animal_id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL,
            kind VARCHAR(12) NOT NULL, at DATETIME NOT NULL, data TEXT NULL, num DECIMAL(10,2) NULL, author VARCHAR(120) NOT NULL DEFAULT '', device VARCHAR(64) NOT NULL DEFAULT '',
            voided TINYINT(1) NOT NULL DEFAULT 0, void_reason VARCHAR(300) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_event_op(partner_id,op_key), KEY lv_event_a(partner_id,animal_id,kind,at), KEY lv_event_f(partner_id,farm_id,kind,at), KEY lv_event_k(partner_id,kind,at)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_tank (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, day DATE NOT NULL, session VARCHAR(8) NOT NULL DEFAULT 'gun',
            liters DECIMAL(9,1) NOT NULL, fat DECIMAL(4,2) NULL, protein DECIMAL(4,2) NULL, scc INT NULL, source VARCHAR(12) NOT NULL DEFAULT 'manuel', author VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL, PRIMARY KEY(partner_id,id), UNIQUE KEY lv_tank_day(partner_id,farm_id,day,session)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_lab (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, animal_id CHAR(24) NOT NULL, case_id CHAR(24) NULL, sample VARCHAR(40) NOT NULL, test VARCHAR(80) NOT NULL,
            lab VARCHAR(120) NOT NULL DEFAULT '', method VARCHAR(120) NOT NULL DEFAULT '', taken DATETIME NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'bekliyor',
            result TEXT NULL, received_at DATETIME NULL, quarantine_reason VARCHAR(300) NOT NULL DEFAULT '', author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), KEY lv_lab_a(partner_id,animal_id), KEY lv_lab_s(partner_id,status)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_visit (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, day DATE NOT NULL, tm VARCHAR(5) NOT NULL DEFAULT '', vet VARCHAR(120) NOT NULL DEFAULT '',
            purpose VARCHAR(300) NOT NULL DEFAULT '', status VARCHAR(10) NOT NULL DEFAULT 'planli', summary TEXT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), KEY lv_visit_d(partner_id,day)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_recall (
            partner_id CHAR(32) NOT NULL, lot_id VARCHAR(80) NOT NULL, reason VARCHAR(300) NOT NULL, at DATETIME NOT NULL, author VARCHAR(120) NOT NULL DEFAULT '',
            PRIMARY KEY(partner_id,lot_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_audit (
            partner_id CHAR(32) NOT NULL, at DATETIME(3) NOT NULL, author VARCHAR(120) NOT NULL DEFAULT '', action VARCHAR(40) NOT NULL, ref VARCHAR(64) NOT NULL DEFAULT '',
            detail VARCHAR(600) NOT NULL DEFAULT '', KEY lv_audit_p(partner_id,at)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_settings (partner_id CHAR(32) NOT NULL PRIMARY KEY, data TEXT NOT NULL) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_meta (k VARCHAR(40) NOT NULL PRIMARY KEY, v VARCHAR(200) NOT NULL) $t");
        $schema = (int)$this->db->query("SELECT v FROM lv_meta WHERE k='schema'")->fetchColumn();
        if ($schema < 2) {
            // Birden çok uygulama yolu (ör. "IM, SC") için yol alanı genişletildi; kayıtlar değişmez.
            // Bakanlık kataloğundan seçilen ilacın kimliği plan, toplu işlem ve uygulamada saklanır.
            foreach (['lv_plan', 'lv_admin', 'lv_batch'] as $tb) {
                $this->db->exec("ALTER TABLE $tb MODIFY route VARCHAR(80) NOT NULL DEFAULT ''");
                $has = $this->db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=\'catalog_id\'');
                $has->execute([$tb]);
                if (!(int)$has->fetchColumn()) $this->db->exec("ALTER TABLE $tb ADD COLUMN catalog_id VARCHAR(40) NOT NULL DEFAULT ''");
            }
            $this->db->exec("REPLACE INTO lv_meta(k,v) VALUES ('schema','2')");
        }
        if ($schema < 3) {
            // Rapor ve özetteki tür + tarih aralığı sorguları için dizin (yük altında tüm olay tablosunu taramasın).
            $has = $this->db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lv_event' AND INDEX_NAME='lv_event_k'")->fetchColumn();
            if (!(int)$has) $this->db->exec('ALTER TABLE lv_event ADD KEY lv_event_k(partner_id,kind,at)');
            $this->db->exec("REPLACE INTO lv_meta(k,v) VALUES ('schema','3')");
        }
        // Sürü Zekâsı tabloları da işlem (transaction) açılmadan kurulur.
        (new LivestockHerd($this->db, $this))->ensure();
        (new LivestockFarm($this->db, $this))->ensure();
        (new LivestockFeed($this->db, $this))->ensure();
        (new LivestockRecords($this->db, $this))->ensure();
        (new LivestockRoute($this->db, $this))->ensure();
        self::$ready = true;
    }

    /* ---------------------------------------------------------- yardımcılar */

    public static function id(): string { return bin2hex(random_bytes(12)); }
    public static function now(): string { return (new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->format('Y-m-d H:i:s'); }
    public static function who(array $a): string { return mb_substr((string)(($a['name'] ?? '') !== '' ? $a['name'] : ($a['identifier'] ?? 'Personel')), 0, 120); }

    public static function str(object $b, string $k, int $max, bool $req = false, string $label = ''): string
    {
        $v = $b->$k ?? '';
        if (is_int($v) || is_float($v)) $v = (string)$v;
        if (!is_string($v)) throw new RuntimeException(($label ?: $k).' geçersiz.', 422);
        $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? '');
        if ($req && $v === '') throw new RuntimeException(($label ?: $k).' gerekli.', 422);
        if (mb_strlen($v) > $max) throw new RuntimeException(($label ?: $k).' çok uzun.', 422);
        return $v;
    }
    public static function num(object $b, string $k, float $min, float $max, string $label): ?float
    {
        $v = $b->$k ?? null;
        if ($v === null || $v === '') return null;
        if (is_string($v)) $v = str_replace(',', '.', trim($v));
        if (!is_numeric($v)) throw new RuntimeException($label.' sayı olmalıdır.', 422);
        $v = (float)$v;
        if ($v < $min || $v > $max) throw new RuntimeException($label.' '.$min.'–'.$max.' aralığında olmalıdır.', 422);
        return $v;
    }
    /** Uygulama yolu: tek değer veya dizi (aynı uygulamada birden çok yol seçilebilir). "IM, SC" biçiminde saklanır. */
    private static function routes(object $b): string
    {
        $v = $b->route ?? '';
        $list = is_array($v) ? $v : preg_split('/\s*[,+]\s*/u', (string)$v);
        $out = [];
        foreach ($list as $r) {
            $r = trim((string)$r);
            if ($r === '') continue;
            if (!preg_match('/^[\p{L}\p{N} .\/\-]{1,20}$/u', $r)) throw new RuntimeException('Uygulama yolu geçersiz.', 422);
            if (!in_array($r, $out, true)) $out[] = $r;
        }
        if (count($out) > 6) throw new RuntimeException('En fazla 6 uygulama yolu seçilebilir.', 422);
        return mb_substr(implode(', ', $out), 0, 80);
    }

    private static function hours(object $b, string $k, string $label): ?int
    {
        $v = $b->$k ?? null;
        if ($v === null || $v === '') return null;
        if (!is_numeric($v) || (float)$v < 0 || (float)$v > 24 * 400 || (float)$v != (int)$v) throw new RuntimeException($label.' saat olarak 0 veya pozitif tam sayı olmalıdır.', 422);
        return (int)$v;
    }
    public static function when(object $b, string $k, bool $req = true, string $label = 'Tarih'): ?string
    {
        $v = $b->$k ?? '';
        if (!is_string($v) || $v === '') { if ($req) throw new RuntimeException($label.' gerekli.', 422); return null; }
        $v = str_replace('T', ' ', $v);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $v)) $v .= ' 00:00:00';
        elseif (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}\z/', $v)) $v .= ':00';
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, new \DateTimeZone(self::TZ));
        if (!$d || $d->format('Y-m-d H:i:s') !== $v) throw new RuntimeException($label.' geçersiz.', 422);
        if ($d > new \DateTimeImmutable('+2 days', new \DateTimeZone(self::TZ))) throw new RuntimeException($label.' ileri bir tarih olamaz.', 422);
        return $v;
    }
    public static function day(object $b, string $k, bool $req = false, string $label = 'Tarih'): ?string
    {
        $v = $b->$k ?? '';
        if (!is_string($v) || $v === '') { if ($req) throw new RuntimeException($label.' gerekli.', 422); return null; }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new RuntimeException($label.' geçersiz.', 422);
        return $v;
    }
    public static function opKey(object $b): string
    {
        $k = $b->opKey ?? '';
        if (!is_string($k) || !preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $k)) throw new RuntimeException('İşlem anahtarı eksik. Sayfayı yenileyip tekrar deneyin.', 422);
        return $k;
    }
    public function audit(string $p, array $a, string $action, string $ref, string $detail = ''): void
    {
        $this->db->prepare('INSERT INTO lv_audit(partner_id,at,author,action,ref,detail) VALUES (?,NOW(3),?,?,?,?)')->execute([$p, self::who($a), $action, $ref, mb_substr($detail, 0, 600)]);
    }
    /**
     * lv_settings tek JSON satırıdır; tür ayarları, sürü hedefleri ve demo işaretleri aynı satırı paylaşır.
     * Bu satıra YALNIZ bu yöntemle yazılır: satır kilitlenir, güncel içerik okunur, değişiklik birleştirilir.
     * Böylece aynı anda yapılan iki kayıt birbirinin anahtarını silemez.
     */
    public function patchSettings(string $p, callable $change): array
    {
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $this->db->prepare("INSERT IGNORE INTO lv_settings(partner_id,data) VALUES (?,'{}')")->execute([$p]);
            $raw = $this->one('SELECT data FROM lv_settings WHERE partner_id=? FOR UPDATE', [$p]);
            $set = json_decode((string)($raw['data'] ?? ''), true);
            $set = $change(is_array($set) ? $set : []);
            $this->db->prepare('UPDATE lv_settings SET data=? WHERE partner_id=?')->execute([json_encode($set, JSON_UNESCAPED_UNICODE), $p]);
            if ($own) $this->db->commit();
            return $set;
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
    public function one(string $sql, array $args): ?array
    {
        $q = $this->db->prepare($sql); $q->execute($args);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }
    public function all(string $sql, array $args): array
    {
        $q = $this->db->prepare($sql); $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function partner(array $a): string
    {
        $p = (string)($a['partner_id'] ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $p)) throw new RuntimeException('Çalışma alanı bulunamadı.', 403);
        return $p;
    }
    /** Bayi tüm şubeleri, şube/personel yalnız kendi şubesini görür. */
    public static function branchScope(array $a, ?string $wanted): ?string
    {
        if (($a['role'] ?? '') === 'dealer') return ($wanted !== null && $wanted !== '') ? $wanted : null;
        return (string)($a['branch_id'] ?? '');
    }
    public function farm(string $p, array $a, string $id): array
    {
        $f = $this->one('SELECT * FROM lv_farm WHERE partner_id=? AND id=?', [$p, $id]);
        if (!$f) throw new RuntimeException('İşletme bulunamadı.', 404);
        if (($a['role'] ?? '') !== 'dealer' && $f['branch'] !== (string)($a['branch_id'] ?? '')) throw new RuntimeException('Bu işletmeye erişim yetkiniz yok.', 403);
        return $f;
    }
    public function animal(string $p, array $a, string $id): array
    {
        if (!preg_match('/\A[a-f0-9]{24}\z/', $id)) throw new RuntimeException('Hayvan bulunamadı.', 404);
        $r = $this->one('SELECT * FROM lv_animal WHERE partner_id=? AND id=?', [$p, $id]);
        if (!$r) throw new RuntimeException('Hayvan bulunamadı.', 404);
        $r['farm'] = $this->farm($p, $a, $r['farm_id']);
        return $r;
    }
    public function settings(string $p): array
    {
        $raw = $this->one('SELECT data FROM lv_settings WHERE partner_id=?', [$p]);
        $s = $raw ? (json_decode($raw['data'], true) ?: []) : [];
        $out = [];
        foreach (self::DEFAULTS as $sp => $d) foreach ($d as $k => $v) $out[$sp][$k] = (int)($s[$sp][$k] ?? $v);
        return $out;
    }

    /* ------------------------------------------------------------ arınma */

    /** Hayvanın süt ve et kısıtı: en geç geçerli bitiş; bilinmeyen süreli uygulama "doğrulama bekliyor" kısıtıdır. */
    public function withdrawal(string $p, string $animal, ?string $at = null): array
    {
        $at ??= self::now();
        $rows = $this->all('SELECT id,product_name,at,milk_h,meat_h,milk_until,meat_until FROM lv_admin WHERE partner_id=? AND animal_id=? AND voided=0 AND skipped=0 ORDER BY at', [$p, $animal]);
        $rel = $this->all('SELECT kind,MAX(at) at FROM lv_release WHERE partner_id=? AND animal_id=? GROUP BY kind', [$p, $animal]);
        return self::withdrawalFrom($rows, array_column($rel, 'at', 'kind'), $at);
    }

    /** Çok hayvanın arınma durumu tek seferde (liste ve panolarda hayvan başına sorgu atılmaz). Sonuç withdrawal() ile birebir aynıdır. */
    public function withdrawalMany(string $p, array $ids, ?string $at = null): array
    {
        $at ??= self::now();
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $ids))), 500) as $ch) {
            $in = implode(',', array_fill(0, count($ch), '?'));
            $rows = []; $rel = [];
            foreach ($this->all("SELECT animal_id,id,product_name,at,milk_h,meat_h,milk_until,meat_until FROM lv_admin WHERE partner_id=? AND animal_id IN ($in) AND voided=0 AND skipped=0 ORDER BY at", [$p, ...$ch]) as $r) $rows[$r['animal_id']][] = $r;
            foreach ($this->all("SELECT animal_id,kind,MAX(at) at FROM lv_release WHERE partner_id=? AND animal_id IN ($in) GROUP BY animal_id,kind", [$p, ...$ch]) as $r) $rel[$r['animal_id']][$r['kind']] = $r['at'];
            foreach ($ch as $id) $out[$id] = self::withdrawalFrom($rows[$id] ?? [], $rel[$id] ?? [], $at);
        }
        return $out;
    }

    private static function withdrawalFrom(array $rows, array $released, string $at): array
    {
        $out = [];
        foreach (['milk', 'meat'] as $k) {
            $until = null; $unknown = []; $from = [];
            foreach ($rows as $r) {
                if (isset($released[$k]) && $r['at'] <= $released[$k]) continue;
                if ($r[$k.'_h'] === null) { $unknown[] = $r['product_name']; continue; }
                $u = $r[$k.'_until'];
                if ($u > $at) { $from[] = $r['product_name']; if ($until === null || $u > $until) $until = $u; }
            }
            $out[$k] = ['active' => $until !== null || $unknown !== [], 'until' => $until, 'unknown' => array_values(array_unique($unknown)), 'products' => array_values(array_unique($from))];
        }
        return $out;
    }

    /** Birden çok yolda her yolun kuralı aranır; en uzun süre ve en sıkı kısıt geçerlidir. Bir yolun süresi bilinmiyorsa sonuç bilinmiyor olur. */
    private function ruleFor(string $p, string $product, string $species, string $route): ?array
    {
        if ($product === '') return null;
        $routes = array_values(array_filter(array_map('trim', explode(',', $route)), 'strlen')) ?: [''];
        $out = null; $missing = false;
        foreach ($routes as $rt) {
            $r = $this->one('SELECT * FROM lv_rule WHERE partner_id=? AND product_id=? AND species=? AND route IN (?,\'\') ORDER BY route DESC LIMIT 1', [$p, $product, $species, $rt]);
            if (!$r) { $missing = true; continue; }
            if ($out === null) { $out = $r; continue; }
            foreach (['milk_h', 'meat_h'] as $k) $out[$k] = $out[$k] === null || $r[$k] === null ? null : max((int)$out[$k], (int)$r[$k]);
            $out['lactating_ok'] = min((int)$out['lactating_ok'], (int)$r['lactating_ok']); $out['pregnant_ok'] = min((int)$out['pregnant_ok'], (int)$r['pregnant_ok']);
            $out['source'] .= ' · '.$r['source'];
        }
        return $missing ? null : $out;
    }

    /* ------------------------------------------------------------ stok */

    /**
     * Fiili uygulamada seçilen partiden düşer (veya iptalde geri ekler). Çalışma alanı kilidi altında, aynı veritabanı işleminde çalışır.
     * @return array{move:string,serial:string,expiry:string}
     */
    private function stock(array $a, string $branch, string $productId, string $lotId, int $delta, string $reason, string $ref): array
    {
        $p = self::partner($a);
        $repo = new WorkspaceRepository($this->db);
        $ws = 'partner:'.$p;
        $lock = $this->db->prepare('SELECT revision FROM clinic_workspace WHERE user_id=? FOR UPDATE');
        $lock->execute([$ws]);
        $head = (int)$lock->fetchColumn();
        $cur = $repo->load($ws);
        if ($head < 1 || $cur['revision'] !== $head) throw new RuntimeException('Kayıtlar güncellendi. Tekrar deneyin.', 409);
        $state = $cur['state'];
        $product = null; $lot = null;
        foreach ($state->products ?? [] as $i => $row) if ($row->id === $productId) { $product = $i; break; }
        if ($product === null) throw new RuntimeException('Stok ürünü bulunamadı.', 422);
        $pr = $state->products[$product];
        if (($pr->branch ?? '') !== $branch) throw new RuntimeException('Ürün bu şubenin stoğunda değil.', 422);
        if (($pr->category ?? '') === 'Hizmet' || ($pr->track ?? '') === 'Hayır') return ['move' => '', 'serial' => '', 'expiry' => ''];
        foreach ($state->stockLots ?? [] as $i => $row) if ($row->id === $lotId) { $lot = $i; break; }
        // Partisi hiç açılmamış ürün (Excel ile ya da stokla doğrudan girilmiş): satış ekranındaki gibi "önceki stok bakiyesi"
        // partisi ilk kullanımda oluşturulur; ürün stoğu = parti toplamı kuralı korunur.
        if ($lot === null && $lotId === 'initial-'.$productId && $delta < 0 && (int)($pr->stock ?? 0) > 0) {
            $has = false;
            foreach ($state->stockLots ?? [] as $row) if (($row->product ?? '') === $productId && ($row->branch ?? '') === $branch) { $has = true; break; }
            if (!$has) {
                $state->stockLots[] = (object)['id' => $lotId, 'branch' => $branch, 'product' => $productId, 'received' => (string)(int)$pr->stock, 'remaining' => (string)(int)$pr->stock,
                    'expiry' => (string)($pr->expiry ?? ''), 'serial' => (string)($pr->batch ?? ''), 'reason' => 'Önceki stok bakiyesi', 'date' => '', 'supplier' => '', 'supplierName' => '', 'buy' => '', 'sell' => (string)($pr->price ?? '')];
                $lot = array_key_last($state->stockLots);
            }
        }
        if ($lot === null) throw new RuntimeException('Uygulamada kullanılan stok partisini seçin.', 422);
        $l = clone $state->stockLots[$lot];
        if ($l->product !== $productId || ($l->branch ?? '') !== $branch) throw new RuntimeException('Parti bu ürüne ait değil.', 422);
        $today = substr(self::now(), 0, 10);
        if ($delta < 0) {
            if (($l->expiry ?? '') !== '' && $l->expiry < $today) throw new RuntimeException('Son kullanma tarihi geçmiş parti seçilemez.', 422);
            if ($this->one('SELECT 1 FROM lv_recall WHERE partner_id=? AND lot_id=?', [$p, $lotId])) throw new RuntimeException('Geri çağrılan parti rutin uygulamada seçilemez.', 422);
        }
        $remaining = (int)$l->remaining + $delta;
        if ($remaining < 0) throw new RuntimeException('Partide yeterli stok yok (kalan '.(int)$l->remaining.').', 422);
        if ($remaining > (int)$l->received) throw new RuntimeException('Parti bakiyesi bu işleme uygun değil.', 422);
        $l->remaining = (string)$remaining;
        $state->stockLots[$lot] = $l;
        $pr = clone $pr; $pr->stock = (string)((int)$pr->stock + $delta); $state->products[$product] = $pr;
        $move = (object)['id' => bin2hex(random_bytes(16)), 'branch' => $branch, 'product' => $productId, 'lot' => $lotId, 'date' => $today,
            'delta' => (string)$delta, 'balance' => $l->remaining, 'source' => 'Büyükbaş uygulaması', 'reason' => $reason, 'livestockRef' => $ref, 'createdBy' => self::who($a)];
        array_unshift($state->stockMoves, $move);
        if ($repo->save($ws, $head, $state) === null) throw new RuntimeException('Kayıtlar güncellendi. Tekrar deneyin.', 409);
        return ['move' => $move->id, 'serial' => (string)($l->serial ?? ''), 'expiry' => (string)($l->expiry ?? '')];
    }

    /** Uygulama ekranı için şubedeki ürünler, kullanılabilir partiler (FEFO sırası) ve kayıtlı arınma kuralları. */
    public function products(array $a, string $branch): array
    {
        $p = self::partner($a);
        $state = (new WorkspaceRepository($this->db))->only('partner:'.$p, ['products', 'stockLots']);
        $recalled = array_column($this->all('SELECT lot_id FROM lv_recall WHERE partner_id=?', [$p]), 'lot_id', 'lot_id');
        $today = substr(self::now(), 0, 10);
        $lots = [];
        foreach ($state->stockLots ?? [] as $l) {
            if (($l->branch ?? '') !== $branch || (int)$l->remaining <= 0) continue;
            $lots[$l->product][] = ['id' => $l->id, 'serial' => (string)($l->serial ?? ''), 'expiry' => (string)($l->expiry ?? ''), 'remaining' => (int)$l->remaining,
                'expired' => ($l->expiry ?? '') !== '' && $l->expiry < $today, 'recalled' => isset($recalled[$l->id])];
        }
        // Partisi açılmamış, stoğu olan ürün: tek "önceki stok bakiyesi" partisi gösterilir (ilk kullanımda kalıcı olur).
        $withLots = [];
        foreach ($state->stockLots ?? [] as $l) if (($l->branch ?? '') === $branch) $withLots[$l->product] = true;
        foreach ($state->products ?? [] as $pr) {
            if (($pr->branch ?? '') !== $branch || isset($withLots[$pr->id]) || ($pr->category ?? '') === 'Hizmet' || ($pr->track ?? '') === 'Hayır' || (int)($pr->stock ?? 0) <= 0) continue;
            $exp = (string)($pr->expiry ?? '');
            $lots[$pr->id][] = ['id' => 'initial-'.$pr->id, 'serial' => (string)($pr->batch ?? ''), 'expiry' => $exp, 'remaining' => (int)$pr->stock,
                'expired' => $exp !== '' && $exp < $today, 'recalled' => isset($recalled['initial-'.$pr->id])];
        }
        foreach ($lots as &$ls) usort($ls, static fn($x, $y) => [$x['expiry'] === '' ? '9999' : $x['expiry']] <=> [$y['expiry'] === '' ? '9999' : $y['expiry']]);
        unset($ls);
        $rules = [];
        foreach ($this->all('SELECT * FROM lv_rule WHERE partner_id=?', [$p]) as $r) $rules[$r['product_id']][] = $r;
        $out = [];
        foreach ($state->products ?? [] as $pr) {
            if (($pr->branch ?? '') !== $branch || ($pr->status ?? '') === 'Pasif') continue;
            $tracked = ($pr->category ?? '') !== 'Hizmet' && ($pr->track ?? '') !== 'Hayır';
            $out[] = ['id' => $pr->id, 'name' => (string)$pr->name, 'unit' => (string)($pr->unit ?? ''), 'category' => (string)($pr->category ?? ''),
                'barcode' => (string)($pr->barcode ?? ''), 'sku' => (string)($pr->sku ?? ''),
                'tracked' => $tracked, 'stock' => (int)($pr->stock ?? 0), 'lots' => $lots[$pr->id] ?? [], 'rules' => $rules[$pr->id] ?? []];
        }
        usort($out, static fn($x, $y) => strcmp($x['name'], $y['name']));
        return ['products' => $out];
    }

    /* ----------------------------------------------------------- okuma */

    public function get(array $a, array $q): array
    {
        $this->ensure();
        $p = self::partner($a);
        $view = (string)($q['view'] ?? 'summary');
        $branch = self::branchScope($a, isset($q['branch']) ? (string)$q['branch'] : null);
        if ($view === 'summary') { try { $this->ensureDemo($p, (string)($branch ?? ($q['branch'] ?? 'merkez')), time()); } catch (\Throwable $e) { error_log('VetZimo livestock demo: '.$e->getMessage()); } }
        return match ($view) {
            'summary' => $this->summary($p, $a, $branch),
            'farms' => ['farms' => $this->farms($p, $branch)],
            'saleTargets' => $this->saleTargets($p, $branch, $q),
            'animals' => $this->animals($p, $a, $branch, $q),
            'animal' => $this->card($p, $a, (string)($q['id'] ?? '')),
            'farm' => $this->farmCard($p, $a, (string)($q['id'] ?? '')),
            'products' => $this->products($a, (string)($branch ?? ($q['branch'] ?? ''))),
            'batches' => ['batches' => $this->batches($p, $a, $branch)],
            'batch' => $this->batch($p, $a, (string)($q['id'] ?? '')),
            'repro' => $this->reproBoard($p, $a, $branch),
            'visits' => ['visits' => $this->visits($p, $branch, (string)($q['from'] ?? ''), (string)($q['to'] ?? ''))],
            'labs' => ['labs' => $this->labs($p, $branch, (string)($q['status'] ?? ''))],
            'reports' => $this->reports($p, $a, $branch, (string)($q['from'] ?? ''), (string)($q['to'] ?? ''), (string)($q['farm'] ?? '')),
            'recall' => $this->recallList($p, $a, (string)($q['lot'] ?? '')),
            'reviews' => ['reviews' => $this->reviews($p, $branch)],
            'settings' => ['settings' => $this->settings($p), 'species' => self::SPECIES],
            'export' => $this->export($p, $a, $branch, (string)($q['farm'] ?? '')),
            'drugs' => (new VetDrugCatalog($this->db))->search(mb_substr((string)($q['q'] ?? ''), 0, 80), (string)($q['species'] ?? ''), (int)($q['limit'] ?? 30)),
            'drug' => ['drug' => (new VetDrugCatalog($this->db))->get(mb_substr((string)($q['id'] ?? ''), 0, 40))],
            'druginfo' => ['info' => (new VetDrugCatalog($this->db))->info()],
            'forms' => (new LivestockForms($this->db, $this))->get($p, $a, $branch, $q),
            default => str_starts_with($view, 'herd.') ? (new LivestockHerd($this->db, $this))->get($p, $a, $branch, substr($view, 5), $q)
                : (str_starts_with($view, 'ext.') ? $this->ext($p, $a, $branch, substr($view, 4), $q, null) : throw new RuntimeException('Görünüm bulunamadı.', 404)),
        };
    }

    public function branchSql(?string $branch, string $alias = 'f'): array
    {
        return $branch === null ? ['', []] : [" AND $alias.branch=?", [$branch]];
    }

    private function farms(string $p, ?string $branch): array
    {
        [$w, $args] = $this->branchSql($branch);
        $rows = $this->all("SELECT f.*, (SELECT COUNT(*) FROM lv_animal a WHERE a.partner_id=f.partner_id AND a.farm_id=f.id AND a.status='aktif') animals,
            (SELECT COUNT(*) FROM lv_case c WHERE c.partner_id=f.partner_id AND c.farm_id=f.id AND c.status<>'kapandi') open_cases
            FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w ORDER BY f.name", [$p, ...$args]);
        foreach ($rows as &$r) { $r['kindLabel'] = self::FARM_KINDS[$r['kind']] ?? $r['kind']; $r['animals'] = (int)$r['animals']; $r['open_cases'] = (int)$r['open_cases']; }
        return $rows;
    }

    /**
     * Satış formu: seçilen müşteriye ait işletmeler ve aktif hayvanları. İşletme müşteriye üç yoldan bağlanır:
     * işletme kartındaki müşteri bağlantısı, aynı cep telefonu (son 10 hane) ya da aynı sahip adı. Büyük sürülerde
     * tek seferde en fazla 600 hayvan döner; küpe/ad aramasıyla daraltılır.
     */
    private function saleTargets(string $p, ?string $branch, array $q): array
    {
        $client = mb_substr(trim((string)($q['client'] ?? '')), 0, 80);
        $phone = substr(preg_replace('/\D+/', '', (string)($q['phone'] ?? '')), -10);
        $name = mb_substr(trim((string)($q['name'] ?? '')), 0, 160);
        $farmId = (string)($q['farm'] ?? '');
        $or = []; $args = [$p];
        if ($client !== '') { $or[] = 'f.client_id=?'; $args[] = $client; }
        if (strlen($phone) === 10) { $or[] = "RIGHT(REGEXP_REPLACE(f.phone,'[^0-9]',''),10)=?"; $args[] = $phone; }
        if (mb_strlen($name) >= 3) { $or[] = 'f.owner_name=?'; $args[] = $name; }
        if (preg_match('/\A[a-f0-9]{24}\z/', $farmId)) { $or[] = 'f.id=?'; $args[] = $farmId; }
        if (!$or) return ['farms' => [], 'more' => false];
        [$w, $bargs] = $this->branchSql($branch);
        $farms = $this->all('SELECT f.id,f.name,f.owner_name,f.kind FROM lv_farm f WHERE f.partner_id=? AND f.archived=0 AND ('.implode(' OR ', $or).')'.$w.' ORDER BY f.name LIMIT 40', [...$args, ...$bargs]);
        if (!$farms) return ['farms' => [], 'more' => false];
        $ids = array_column($farms, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT id,farm_id,tag,name,species,grp FROM lv_animal WHERE partner_id=? AND farm_id IN ($in) AND status='aktif'";
        $aargs = [$p, ...$ids];
        if (($term = trim((string)($q['q'] ?? ''))) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($term, 0, 40)).'%';
            $sql .= ' AND (tag LIKE ? OR rfid LIKE ? OR name LIKE ?)'; array_push($aargs, $like, $like, $like);
        }
        $rows = $this->all($sql.' ORDER BY farm_id, tag IS NULL, tag LIMIT 601', $aargs);
        $more = count($rows) > 600; if ($more) array_pop($rows);
        $by = [];
        foreach ($rows as $r) $by[$r['farm_id']][] = ['id' => $r['id'], 'tag' => (string)($r['tag'] ?? ''), 'name' => (string)$r['name'],
            'species' => self::SPECIES[$r['species']] ?? $r['species'], 'group' => (string)$r['grp']];
        $out = [];
        foreach ($farms as $f) $out[] = ['id' => $f['id'], 'name' => (string)$f['name'], 'owner' => (string)$f['owner_name'], 'animals' => $by[$f['id']] ?? []];
        return ['farms' => $out, 'more' => $more];
    }

    private function animals(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->branchSql($branch);
        $sql = " FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=?$w";
        $args = [$p, ...$args];
        if (($farm = (string)($q['farm'] ?? '')) !== '') { $sql .= ' AND a.farm_id=?'; $args[] = $farm; }
        if (($sp = (string)($q['species'] ?? '')) !== '' && isset(self::SPECIES[$sp])) { $sql .= ' AND a.species=?'; $args[] = $sp; }
        if (($g = (string)($q['group'] ?? '')) !== '') { $sql .= ' AND a.grp=?'; $args[] = $g; }
        $status = (string)($q['status'] ?? 'aktif');
        if ($status !== 'tum') { $sql .= ' AND a.status=?'; $args[] = in_array($status, ['aktif', 'satildi', 'oldu', 'kesim'], true) ? $status : 'aktif'; }
        if (($term = trim((string)($q['q'] ?? ''))) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($term, 0, 40)).'%';
            // Eski küpe numarasıyla arama da aynı hayvanı bulur.
            $sql .= ' AND (a.tag LIKE ? OR a.rfid LIKE ? OR a.name LIKE ? OR a.id IN (SELECT animal_id FROM lv_tag_history h WHERE h.partner_id=a.partner_id AND h.old_value LIKE ?))';
            array_push($args, $like, $like, $like, $like);
        }
        $total = (int)$this->one('SELECT COUNT(*) n'.$sql, $args)['n'];
        $limit = max(1, min(200, (int)($q['limit'] ?? 50)));
        $offset = max(0, (int)($q['offset'] ?? 0));
        $rows = $this->all('SELECT a.id,a.tag,a.rfid,a.name,a.species,a.breed,a.sex,a.birth,a.grp,a.status,a.lactation,a.farm_id,f.name farm_name'.$sql.' ORDER BY a.tag IS NULL, a.tag LIMIT '.$limit.' OFFSET '.$offset, $args);
        $now = self::now();
        $ids = array_column($rows, 'id');
        $flags = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach ($this->all("SELECT animal_id, COUNT(*) n FROM lv_case WHERE partner_id=? AND status<>'kapandi' AND animal_id IN ($in) GROUP BY animal_id", [$p, ...$ids]) as $r) $flags[$r['animal_id']]['cases'] = (int)$r['n'];
            $wdIds = array_column($this->all("SELECT DISTINCT animal_id FROM lv_admin WHERE partner_id=? AND voided=0 AND skipped=0 AND animal_id IN ($in) AND (milk_h IS NULL OR meat_h IS NULL OR milk_until>? OR meat_until>?)", [$p, ...$ids, $now, $now]), 'animal_id');
            foreach ($this->withdrawalMany($p, $wdIds, $now) as $aid => $wd) { $flags[$aid]['milk'] = $wd['milk']['active']; $flags[$aid]['meat'] = $wd['meat']['active']; }
            $evs = $this->reproEventsMany($p, $ids); $set = $this->settings($p); $byId = array_column($rows, null, 'id');
            foreach ($ids as $id) $flags[$id]['repro'] = $this->reproState($p, $id, ['species' => $byId[$id]['species'], 'sex' => $byId[$id]['sex'], 'birth' => $byId[$id]['birth']], false, $evs[$id] ?? [], $set)['label'] ?? '';
        }
        foreach ($rows as &$r) { $r['flags'] = $flags[$r['id']] ?? []; $r['speciesLabel'] = self::SPECIES[$r['species']] ?? $r['species']; }
        $groups = array_column($this->all('SELECT DISTINCT a.grp FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.grp<>\'\''.$w.' ORDER BY a.grp', [$p, ...($branch === null ? [] : [$branch])]), 'grp');
        return ['animals' => $rows, 'total' => $total, 'groups' => $groups];
    }

    /** Üreme durumu, olaylardan hesaplanır (sağlık ve üretimden bağımsız). */
    private const REPRO_KINDS = "'heat','insemination','pregcheck','calving','abort','dryoff','sync_in','sync_out'";

    /** Çok hayvanın üreme olayları tek sorguda (pano ve listelerde hayvan başına sorgu yerine). */
    public function reproEventsMany(string $p, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $ids))), 500) as $ch) {
            $in = implode(',', array_fill(0, count($ch), '?'));
            foreach ($this->all("SELECT animal_id,kind,at,data FROM lv_event WHERE partner_id=? AND animal_id IN ($in) AND voided=0 AND kind IN (".self::REPRO_KINDS.") ORDER BY at", [$p, ...$ch]) as $r) $out[$r['animal_id']][] = $r;
        }
        return $out;
    }

    /** $events/$settings verilirse (toplu okuma) yeniden sorgulanmaz; hesap aynıdır. */
    public function reproState(string $p, string $animal, ?array $animalRow = null, bool $locked = false, ?array $events = null, ?array $settings = null): array
    {
        // $locked: yazma kontrolünde kilitli okuma; eşzamanlı işlemde eski anlık görüntü yerine son kayıt görülür.
        $ev = ($events !== null && !$locked) ? $events : $this->all("SELECT kind,at,data FROM lv_event WHERE partner_id=? AND animal_id=? AND voided=0 AND kind IN (".self::REPRO_KINDS.") ORDER BY at".($locked ? ' LOCK IN SHARE MODE' : ''), [$p, $animal]);
        $animalRow ??= $this->one('SELECT species,sex,birth FROM lv_animal WHERE partner_id=? AND id=?', [$p, $animal]);
        $sp = $animalRow['species'] ?? 'sigir';
        $set = ($settings ?? $this->settings($p))[$sp] ?? self::DEFAULTS['sigir'];
        $st = ['state' => 'bos', 'label' => '', 'lastCalving' => null, 'lastInsem' => null, 'pregnant' => false, 'expected' => null, 'dry' => false, 'insemCount' => 0, 'dim' => null, 'pregCheckDue' => null, 'dryOffDue' => null, 'nextHeat' => null, 'sync' => null, 'heatWindow' => null];
        if (($animalRow['sex'] ?? 'D') !== 'D') return ['state' => 'erkek', 'label' => ''] + $st;
        foreach ($ev as $e) {
            $d = json_decode((string)$e['data'], true) ?: [];
            switch ($e['kind']) {
                case 'calving': $st = ['lastCalving' => $e['at'], 'pregnant' => false, 'expected' => null, 'dry' => false, 'insemCount' => 0, 'lastInsem' => null] + $st; $st['lastCalving'] = $e['at']; $st['pregnant'] = false; $st['expected'] = null; $st['dry'] = false; $st['insemCount'] = 0; $st['lastInsem'] = null; break;
                case 'abort': $st['pregnant'] = false; $st['expected'] = null; $st['conceived'] = null; break;
                case 'insemination': $st['lastInsem'] = $e['at']; $st['insemCount']++; $st['pregnant'] = false; $st['expected'] = null; $st['conceived'] = null; break;
                case 'pregcheck':
                    if (($d['result'] ?? '') === 'gebe') {
                        $st['pregnant'] = true;
                        $base = $st['lastInsem'] ?? null;
                        if (!empty($d['conception'])) $base = $d['conception'].' 00:00:00';
                        $st['expected'] = $base ? (new \DateTimeImmutable($base))->modify('+'.$set['gestation'].' days')->format('Y-m-d') : null;
                        $st['conceived'] = $base ? substr($base, 0, 10) : null;
                    } elseif (($d['result'] ?? '') === 'bos') { $st['pregnant'] = false; $st['expected'] = null; $st['conceived'] = null; }
                    break;
                case 'dryoff': $st['dry'] = true; break;
                // Senkronizasyon: sünger / CIDR takıldı → çıkarma günü; çıkarılınca kızgınlık penceresi (24–72 saat).
                case 'sync_in': $st['sync'] = ['at' => $e['at'], 'due' => $d['due'] ?? null, 'device' => $d['device'] ?? 'sunger', 'ecg' => !empty($d['ecg'])]; $st['heatWindow'] = null; break;
                case 'sync_out':
                    $st['sync'] = null;
                    if (($d['outcome'] ?? '') !== 'dustu') {
                        $t = new \DateTimeImmutable($e['at']);
                        $st['heatWindow'] = ['from' => $t->modify('+24 hours')->format('Y-m-d H:i:s'), 'to' => $t->modify('+72 hours')->format('Y-m-d H:i:s')];
                    }
                    break;
            }
            if ($e['kind'] === 'insemination') { $st['sync'] = null; $st['heatWindow'] = null; }
        }
        $today = new \DateTimeImmutable('today', new \DateTimeZone(self::TZ));
        if ($st['lastCalving']) $st['dim'] = (int)$today->diff(new \DateTimeImmutable(substr($st['lastCalving'], 0, 10)))->days;
        if ($st['pregnant']) { $st['state'] = 'gebe'; $st['label'] = 'Gebe'; $st['gestation'] = (int)$set['gestation']; if ($st['expected']) $st['dryOffDue'] = (new \DateTimeImmutable($st['expected']))->modify('-'.$set['dryOff'].' days')->format('Y-m-d'); }
        elseif ($st['lastInsem']) {
            $st['state'] = 'tohumlandi'; $st['label'] = 'Tohumlandı';
            $st['pregCheckDue'] = (new \DateTimeImmutable($st['lastInsem']))->modify('+'.$set['pregCheck'].' days')->format('Y-m-d');
            $st['nextHeat'] = (new \DateTimeImmutable($st['lastInsem']))->modify('+'.$set['cycle'].' days')->format('Y-m-d');
        } elseif ($st['lastCalving'] && $st['dim'] !== null && $st['dim'] < $set['vwp']) { $st['state'] = 'lohusa'; $st['label'] = 'Bekleme döneminde'; }
        else { $st['state'] = 'bos'; $st['label'] = 'Tohumlamaya hazır'; }
        if ($st['sync'] && !$st['pregnant']) { $st['state'] = 'sungerli'; $st['label'] = match ($st['sync']['device']) { 'cidr' => 'CIDR takılı', 'prid' => 'PRID takılı', 'implant' => 'Kulak implantı takılı', default => 'Süngerli' }; }
        elseif ($st['heatWindow'] && !$st['pregnant'] && $st['heatWindow']['to'] >= self::now()) { $st['state'] = 'kizginlik'; $st['label'] = 'Kızgınlık bekleniyor'; }
        if ($st['dry']) $st['label'] .= ' · Kuru';
        return $st;
    }

    private function card(string $p, array $a, string $id): array
    {
        $an = $this->animal($p, $a, $id);
        $farm = $an['farm']; unset($an['farm']);
        $now = self::now();
        $cases = $this->all('SELECT * FROM lv_case WHERE partner_id=? AND animal_id=? ORDER BY opened DESC', [$p, $id]);
        $exams = $this->all('SELECT * FROM lv_exam WHERE partner_id=? AND animal_id=? ORDER BY at DESC LIMIT 200', [$p, $id]);
        $plans = $this->all('SELECT * FROM lv_plan WHERE partner_id=? AND animal_id=? ORDER BY created_at DESC', [$p, $id]);
        $admins = $this->all('SELECT * FROM lv_admin WHERE partner_id=? AND animal_id=? ORDER BY at DESC LIMIT 500', [$p, $id]);
        $events = $this->all('SELECT id,kind,at,data,num,author,voided,void_reason FROM lv_event WHERE partner_id=? AND animal_id=? ORDER BY at DESC LIMIT 1000', [$p, $id]);
        foreach ($events as &$e) $e['data'] = json_decode((string)$e['data'], true) ?: [];
        unset($e);
        $labs = $this->all('SELECT * FROM lv_lab WHERE partner_id=? AND animal_id=? ORDER BY taken DESC', [$p, $id]);
        foreach ($labs as &$l) $l['result'] = json_decode((string)$l['result'], true) ?: [];
        unset($l);
        $tags = $this->all('SELECT kind,old_value,new_value,reason,at,author FROM lv_tag_history WHERE partner_id=? AND animal_id=? ORDER BY at DESC', [$p, $id]);
        $releases = $this->all('SELECT * FROM lv_release WHERE partner_id=? AND animal_id=? ORDER BY at DESC', [$p, $id]);
        $calves = $this->all('SELECT id,tag,name,sex,birth,status FROM lv_animal WHERE partner_id=? AND dam_id=? ORDER BY birth DESC', [$p, $id]);
        $dam = $an['dam_id'] ? $this->one('SELECT id,tag,name FROM lv_animal WHERE partner_id=? AND id=?', [$p, $an['dam_id']]) : null;
        // Doz takvimi: onaylı planlardaki her doz için fiili uygulama / atlama / gecikme durumu.
        $due = [];
        foreach ($plans as $pl) {
            if ($pl['status'] !== 'onayli') continue;
            $done = array_values(array_filter($admins, static fn($x) => $x['plan_id'] === $pl['id'] && !$x['voided']));
            for ($i = 0; $i < (int)$pl['doses']; $i++) {
                $t = (new \DateTimeImmutable($pl['starts']))->modify('+'.($i * (int)$pl['every_h']).' hours')->format('Y-m-d H:i:s');
                $hit = $done[$i] ?? null;
                $due[] = ['plan' => $pl['id'], 'n' => $i + 1, 'of' => (int)$pl['doses'], 'product' => $pl['product_name'], 'dose' => $pl['dose'], 'route' => $pl['route'], 'at' => $t,
                    'state' => $hit ? ($hit['skipped'] ? 'atlandi' : 'yapildi') : ($t < $now ? 'gecikti' : 'bekliyor'), 'admin' => $hit['id'] ?? null];
            }
        }
        $weights = array_values(array_filter($events, static fn($e) => $e['kind'] === 'weight' && !$e['voided']));
        $exW = array_values(array_filter($exams, static fn($e) => $e['weight'] !== null));
        $lastWeight = $weights[0] ?? null;
        return [
            'animal' => $an + ['speciesLabel' => self::SPECIES[$an['species']] ?? $an['species'], 'ageDays' => $an['birth'] ? (int)(new \DateTimeImmutable('today'))->diff(new \DateTimeImmutable($an['birth']))->days : null],
            'farm' => ['id' => $farm['id'], 'name' => $farm['name'], 'kind' => $farm['kind'], 'owner' => $farm['owner_name'], 'phone' => $farm['phone']],
            'dam' => $dam, 'calves' => $calves, 'tags' => $tags,
            'health' => ['openCases' => count(array_filter($cases, static fn($c) => $c['status'] !== 'kapandi'))],
            'repro' => $this->reproState($p, $id, $an),
            'withdrawal' => $this->withdrawal($p, $id, $now), 'releases' => $releases,
            'cases' => $cases, 'exams' => $exams, 'plans' => $plans, 'due' => $due, 'admins' => $admins, 'events' => $events, 'labs' => $labs,
            'lastWeight' => $lastWeight ? ['kg' => (float)$lastWeight['num'], 'at' => $lastWeight['at']] : ($exW ? ['kg' => (float)$exW[0]['weight'], 'at' => $exW[0]['at'], 'estimated' => $exW[0]['weight_src'] === 'tahmini'] : null),
            'outcomes' => self::OUTCOMES, 'systems' => self::SYSTEMS,
        ];
    }

    private function farmCard(string $p, array $a, string $id): array
    {
        $f = $this->farm($p, $a, $id);
        $f['kindLabel'] = self::FARM_KINDS[$f['kind']] ?? $f['kind'];
        $counts = $this->all("SELECT species, sex, COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' GROUP BY species, sex", [$p, $id]);
        $groups = $this->all("SELECT grp, COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' GROUP BY grp ORDER BY grp", [$p, $id]);
        $cases = $this->all("SELECT c.*, a.tag FROM lv_case c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id WHERE c.partner_id=? AND c.farm_id=? AND c.status<>'kapandi' ORDER BY c.opened DESC LIMIT 100", [$p, $id]);
        $tank = $this->all('SELECT * FROM lv_tank WHERE partner_id=? AND farm_id=? ORDER BY day DESC, session LIMIT 60', [$p, $id]);
        $visits = $this->all('SELECT * FROM lv_visit WHERE partner_id=? AND farm_id=? ORDER BY day DESC LIMIT 30', [$p, $id]);
        return ['farm' => $f, 'counts' => $counts, 'groups' => $groups, 'cases' => $cases, 'tank' => $tank, 'visits' => $visits, 'kinds' => self::FARM_KINDS];
    }

    private function summary(string $p, array $a, ?string $branch): array
    {
        [$w, $bargs] = $this->branchSql($branch);
        $now = self::now();
        $today = substr($now, 0, 10);
        $farmCount = (int)$this->one("SELECT COUNT(*) n FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w", [$p, ...$bargs])['n'];
        $animalCounts = $this->all("SELECT a.species, COUNT(*) n FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.status='aktif'$w GROUP BY a.species", [$p, ...$bargs]);
        $open = $this->all("SELECT c.id,c.opened,c.complaint,c.dx_pre,c.dx_final,c.status,c.triage,c.sys,a.id animal_id,a.tag,a.name,f.name farm FROM lv_case c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.status<>'kapandi'$w ORDER BY c.triage='acil' DESC, c.opened DESC LIMIT 60", [$p, ...$bargs]);
        // Aktif arınma: süresi bilinmeyen veya bitişi gelecekte olan uygulamalar.
        $wdIds = $this->all("SELECT DISTINCT d.animal_id FROM lv_admin d JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=d.partner_id AND f.id=d.farm_id WHERE d.partner_id=? AND d.voided=0 AND d.skipped=0 AND (d.milk_h IS NULL OR d.meat_h IS NULL OR d.milk_until>? OR d.meat_until>?)$w LIMIT 400", [$p, $now, $now, ...$bargs]);
        $withdrawals = [];
        $wdAll = $this->withdrawalMany($p, array_column($wdIds, 'animal_id'), $now);
        $wdAct = array_keys(array_filter($wdAll, static fn($wd) => $wd['milk']['active'] || $wd['meat']['active']));
        $anInfo = [];
        foreach (array_chunk($wdAct, 500) as $ch) foreach ($this->all('SELECT a.id,a.tag,a.name,a.sex,f.name farm FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.id IN ('.implode(',', array_fill(0, count($ch), '?')).')', [$p, ...$ch]) as $r) $anInfo[$r['id']] = $r;
        foreach ($wdIds as $r) if (isset($anInfo[$r['animal_id']])) $withdrawals[] = $anInfo[$r['animal_id']] + ['wd' => $wdAll[$r['animal_id']]];
        // Geciken / bugünkü dozlar.
        $plans = $this->all("SELECT pl.*, a.tag, a.name, f.name farm FROM lv_plan pl JOIN lv_animal a ON a.partner_id=pl.partner_id AND a.id=pl.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE pl.partner_id=? AND pl.status='onayli' AND pl.starts<=?$w", [$p, $today.' 23:59:59', ...$bargs]);
        $doses = [];
        // Plan başına doz sayısı tek gruplu sorguyla (N+1 yerine).
        $given = [];
        foreach (array_chunk(array_column($plans, 'id'), 500) as $ch) {
            $in = implode(',', array_fill(0, count($ch), '?'));
            foreach ($this->all("SELECT plan_id, COUNT(*) n FROM lv_admin WHERE partner_id=? AND voided=0 AND plan_id IN ($in) GROUP BY plan_id", [$p, ...$ch]) as $r) $given[$r['plan_id']] = (int)$r['n'];
        }
        foreach ($plans as $pl) {
            $n = $given[$pl['id']] ?? 0;
            if ($n >= (int)$pl['doses']) continue;
            $t = (new \DateTimeImmutable($pl['starts']))->modify('+'.($n * (int)$pl['every_h']).' hours')->format('Y-m-d H:i:s');
            if ($t > $today.' 23:59:59') continue;
            $doses[] = ['plan' => $pl['id'], 'animal' => $pl['animal_id'], 'tag' => $pl['tag'], 'name' => $pl['name'], 'farm' => $pl['farm'], 'product' => $pl['product_name'], 'dose' => $pl['dose'], 'n' => $n + 1, 'of' => (int)$pl['doses'], 'at' => $t, 'late' => $t < $now];
        }
        $labs = $this->all("SELECT l.id,l.test,l.sample,l.taken,l.status,a.id animal_id,a.tag FROM lv_lab l JOIN lv_animal a ON a.partner_id=l.partner_id AND a.id=l.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE l.partner_id=? AND l.status IN ('bekliyor','karantina')$w ORDER BY l.taken LIMIT 50", [$p, ...$bargs]);
        $visits = $this->all("SELECT v.*, f.name farm, f.address FROM lv_visit v JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=v.partner_id AND f.id=v.farm_id WHERE v.partner_id=? AND v.day=?$w ORDER BY v.tm", [$p, $today, ...$bargs]);
        $board = $this->reproBoard($p, $a, $branch);
        $post = array_values(array_filter($board['rows'], static fn($r) => $r['dim'] !== null && $r['dim'] <= 21 && $r['state'] !== 'erkek'));
        $reviews = $this->reviews($p, $branch);
        $alerts = [];
        if ($withdrawals) $alerts[] = ['level' => 'warn', 'text' => count($withdrawals).' hayvanda süt veya et arınması sürüyor.', 'source' => 'Uygulama kayıtları'];
        $late = count(array_filter($doses, static fn($d) => $d['late']));
        if ($late) $alerts[] = ['level' => 'danger', 'text' => $late.' doz zamanı geçti ve uygulandı olarak kaydedilmedi.', 'source' => 'Onaylı tedavi planları'];
        $spDue = count(array_filter($board['sync'], static fn($r) => !empty($r['syncDue']) && $r['syncDue'] <= substr($now, 0, 10)));
        if ($spDue) $alerts[] = ['level' => 'warn', 'text' => $spDue.' hayvanda sünger / CIDR çıkarma günü geldi veya geçti.', 'source' => 'Senkronizasyon kayıtları'];
        $unknownWd = count(array_filter($withdrawals, static fn($x) => $x['wd']['milk']['unknown'] || $x['wd']['meat']['unknown']));
        if ($unknownWd) $alerts[] = ['level' => 'danger', 'text' => $unknownWd.' hayvanda arınma süresi bilinmiyor; doğrulanana kadar kısıt sürer.', 'source' => 'Ürün arınma kuralı eksik'];
        // Veri akışı kesintisi: düzenli gelen ölçüm (tank sütü, bireysel süt kaydı) 2 günden uzun süredir gelmiyorsa uyarı verilir;
        // gelmeyen ölçüm "sorun yok" sayılmaz. Düzenli akış = son 30 günde en az 5 farklı günde kayıt.
        foreach ($this->feedGaps($p, $branch, $now) as $g)
            $alerts[] = ['level' => 'warn', 'text' => $g['farm'].': '.$g['label'].' verisi gelmiyor (son kayıt '.$g['last'].'). Eksik ölçüm sağlıklı / sorunsuz sayılmaz.', 'source' => 'Veri akışı denetimi', 'feed' => $g];
        // Kümelenme: son 7 günde aynı işletme + aynı sistemde 3 veya daha fazla yeni vaka "inceleme gerekli" uyarısı üretir (kesin tanı değildir).
        foreach ($this->all("SELECT c.farm_id, f.name, c.sys, COUNT(*) n FROM lv_case c JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.opened>=DATE_SUB(?, INTERVAL 7 DAY)$w GROUP BY c.farm_id, f.name, c.sys HAVING n>=3", [$p, $now, ...$bargs]) as $c) {
            $alerts[] = ['level' => 'warn', 'text' => $c['name'].': son 7 günde '.$c['n'].' yeni '.(self::SYSTEMS[$c['sys']] ?? $c['sys']).' vakası. İnceleme gerekli (kesin salgın tanısı değildir).', 'source' => 'Vaka kümelenmesi'];
        }
        return ['farms' => $farmCount, 'animals' => $animalCounts, 'openCases' => $open, 'withdrawals' => $withdrawals, 'doses' => $doses, 'labs' => $labs, 'visits' => $visits,
            'calvingSoon' => $board['calvingSoon'], 'pregCheck' => $board['pregCheck'], 'dryOff' => $board['dryOff'], 'sync' => array_slice($board['sync'], 0, 200), 'postpartum' => $post, 'alerts' => $alerts, 'reviews' => count($reviews),
            'species' => self::SPECIES, 'farmKinds' => self::FARM_KINDS, 'systems' => self::SYSTEMS, 'generated' => $now];
    }

    public function reproBoard(string $p, array $a, ?string $branch): array
    {
        [$w, $bargs] = $this->branchSql($branch);
        $rows = $this->all("SELECT a.id,a.tag,a.name,a.species,a.sex,a.birth,a.grp,f.name farm FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.status='aktif' AND a.sex='D'$w AND EXISTS (SELECT 1 FROM lv_event e WHERE e.partner_id=a.partner_id AND e.animal_id=a.id AND e.voided=0 AND e.kind IN ('calving','insemination','pregcheck','heat','dryoff','sync_in','sync_out')) LIMIT 3000", [$p, ...$bargs]);
        $today = (new \DateTimeImmutable('today', new \DateTimeZone(self::TZ)))->format('Y-m-d');
        $in21 = (new \DateTimeImmutable('+21 days', new \DateTimeZone(self::TZ)))->format('Y-m-d');
        $out = []; $calving = []; $preg = []; $dry = []; $sync = [];
        $evs = $this->reproEventsMany($p, array_column($rows, 'id')); $set = $this->settings($p);
        foreach ($rows as $r) {
            $st = $this->reproState($p, $r['id'], $r, false, $evs[$r['id']] ?? [], $set);
            $row = $r + $st;
            $out[] = $row;
            if ($st['expected'] && $st['expected'] <= $in21) $calving[] = $row;
            if ($st['pregCheckDue'] && $st['pregCheckDue'] <= $today) $preg[] = $row;
            if ($st['dryOffDue'] && !$st['dry'] && $st['dryOffDue'] <= $in21) $dry[] = $row;
            if ($st['sync'] || ($st['state'] === 'kizginlik')) $sync[] = $row + ['syncDue' => $st['sync']['due'] ?? null, 'syncLate' => !empty($st['sync']['due']) && $st['sync']['due'] < $today];
        }
        usort($sync, static fn($x, $y) => strcmp((string)($x['syncDue'] ?? '9'), (string)($y['syncDue'] ?? '9')));
        usort($calving, static fn($x, $y) => strcmp((string)$x['expected'], (string)$y['expected']));
        return ['rows' => $out, 'calvingSoon' => $calving, 'pregCheck' => $preg, 'dryOff' => $dry, 'sync' => $sync];
    }

    private function batches(string $p, array $a, ?string $branch): array
    {
        [$w, $bargs] = $this->branchSql($branch);
        $rows = $this->all("SELECT b.id,b.title,b.product_name,b.dose,b.status,b.created_at,b.farm_id,f.name farm, (SELECT COUNT(*) FROM lv_admin d WHERE d.partner_id=b.partner_id AND d.batch_id=b.id AND d.voided=0 AND d.skipped=0) applied, JSON_LENGTH(b.snapshot) candidates FROM lv_batch b JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=b.partner_id AND f.id=b.farm_id WHERE b.partner_id=?$w ORDER BY b.created_at DESC LIMIT 200", [$p, ...$bargs]);
        return $rows;
    }

    private function batch(string $p, array $a, string $id): array
    {
        $b = $this->one('SELECT * FROM lv_batch WHERE partner_id=? AND id=?', [$p, $id]);
        if (!$b) throw new RuntimeException('Toplu işlem bulunamadı.', 404);
        $this->farm($p, $a, $b['farm_id']);
        $b['snapshot'] = json_decode($b['snapshot'], true) ?: [];
        $b['criteria'] = json_decode((string)$b['criteria'], true) ?: [];
        $done = [];
        foreach ($this->all('SELECT animal_id,id,at,skipped,skip_reason,voided,author,lot_serial,qty FROM lv_admin WHERE partner_id=? AND batch_id=?', [$p, $id]) as $r) if (!$r['voided']) $done[$r['animal_id']] = $r;
        foreach ($b['snapshot'] as &$s) $s['admin'] = $done[$s['id']] ?? null;
        unset($s);
        return ['batch' => $b];
    }

    private function visits(string $p, ?string $branch, string $from, string $to): array
    {
        [$w, $bargs] = $this->branchSql($branch);
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $from)) $from = (new \DateTimeImmutable('-7 days'))->format('Y-m-d');
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $to)) $to = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');
        return $this->all("SELECT v.*, f.name farm, f.address, f.lat, f.lng, f.phone FROM lv_visit v JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=v.partner_id AND f.id=v.farm_id WHERE v.partner_id=? AND v.day BETWEEN ? AND ?$w ORDER BY v.day, v.tm", [$p, $from, $to, ...$bargs]);
    }

    private function labs(string $p, ?string $branch, string $status): array
    {
        [$w, $bargs] = $this->branchSql($branch);
        $s = in_array($status, ['bekliyor', 'karantina', 'dogrulandi'], true) ? ' AND l.status=?' : '';
        $rows = $this->all("SELECT l.*, a.tag, a.name, f.name farm FROM lv_lab l JOIN lv_animal a ON a.partner_id=l.partner_id AND a.id=l.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE l.partner_id=?$w$s ORDER BY l.taken DESC LIMIT 300", [$p, ...$bargs, ...($s ? [$status] : [])]);
        foreach ($rows as &$r) $r['result'] = json_decode((string)$r['result'], true) ?: [];
        return $rows;
    }

    private function reviews(string $p, ?string $branch): array
    {
        [$w, $bargs] = $this->branchSql($branch);
        return $this->all("SELECT d.id,d.animal_id,d.product_name,d.at,d.review_note,d.author,d.device,a.tag FROM lv_admin d JOIN lv_animal a ON a.partner_id=d.partner_id AND a.id=d.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=d.partner_id AND f.id=d.farm_id WHERE d.partner_id=? AND d.review=1$w ORDER BY d.at DESC LIMIT 200", [$p, ...$bargs]);
    }

    private function recallList(string $p, array $a, string $lot): array
    {
        if ($lot === '') throw new RuntimeException('Parti seçin.', 422);
        $rows = $this->all('SELECT d.animal_id,d.at,d.product_name,d.lot_serial,d.qty,a.tag,a.name,f.name farm,f.id farm_id FROM lv_admin d JOIN lv_animal a ON a.partner_id=d.partner_id AND a.id=d.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=d.partner_id AND f.id=d.farm_id WHERE d.partner_id=? AND d.lot_id=? AND d.voided=0 AND d.skipped=0 ORDER BY f.name, a.tag', [$p, $lot]);
        if (($a['role'] ?? '') !== 'dealer') $rows = array_values(array_filter($rows, fn($r) => $this->one('SELECT branch FROM lv_farm WHERE partner_id=? AND id=?', [$p, $r['farm_id']])['branch'] === (string)$a['branch_id']));
        return ['lot' => $lot, 'recall' => $this->one('SELECT * FROM lv_recall WHERE partner_id=? AND lot_id=?', [$p, $lot]), 'animals' => $rows];
    }

    /**
     * Raporlar: her gösterge zaman aralığı, pay, payda ve eksik veri oranıyla döner. Ham vaka sayısı "hastalık oranı" olarak sunulmaz.
     */
    private function reports(string $p, array $a, ?string $branch, string $from, string $to, string $farm): array
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $from)) $from = (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $to)) $to = (new \DateTimeImmutable('today'))->format('Y-m-d');
        if ($from > $to) [$from, $to] = [$to, $from];
        [$w, $bargs] = $this->branchSql($branch);
        $fw = ''; $fargs = [];
        if ($farm !== '') { $this->farm($p, $a, $farm); $fw = ' AND f.id=?'; $fargs = [$farm]; }
        $F = $from.' 00:00:00'; $T = $to.' 23:59:59';
        $days = max(1, (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1);
        $base = "FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=?$w$fw";
        $args = [$p, ...$bargs, ...$fargs];
        // Risk altındaki hayvan-gün: dönem içinde aktif olduğu günler (giriş/çıkış tarihleriyle sınırlı).
        $atRisk = (float)($this->one("SELECT COALESCE(SUM(GREATEST(0, DATEDIFF(LEAST(?, COALESCE(DATE(a.status_at), ?)), GREATEST(?, COALESCE(a.arrived, a.birth, DATE(a.created_at)))) + 1)),0) d $base AND (a.status='aktif' OR a.status_at>=?)", [$to, $to, $from, ...$args, $F])['d'] ?? 0);
        $population = (int)$this->one("SELECT COUNT(*) n $base AND a.status='aktif'", $args)['n'];
        $newCases = $this->all("SELECT c.sys, COUNT(*) n FROM lv_case c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.opened BETWEEN ? AND ?$w$fw GROUP BY c.sys", [$p, $F, $T, ...$bargs, ...$fargs]);
        $activeNow = (int)$this->one("SELECT COUNT(DISTINCT c.animal_id) n FROM lv_case c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.status<>'kapandi' AND a.status='aktif'$w$fw", [$p, ...$bargs, ...$fargs])['n'];
        $relapse = (int)$this->one("SELECT COUNT(*) n FROM lv_case c JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.relapse_of IS NOT NULL AND c.opened BETWEEN ? AND ?$w$fw", [$p, $F, $T, ...$bargs, ...$fargs])['n'];
        // Tedavi uyumu = dönemde zamanı gelen planlı dozlardan uygulanan veya gerekçeyle atlanan.
        $plans = $this->all("SELECT pl.id,pl.starts,pl.doses,pl.every_h FROM lv_plan pl JOIN lv_animal a ON a.partner_id=pl.partner_id AND a.id=pl.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE pl.partner_id=? AND pl.status='onayli' AND pl.starts<=?$w$fw", [$p, $T, ...$bargs, ...$fargs]);
        $dueN = 0; $doneN = 0; $givenBy = [];
        foreach (array_chunk(array_column($plans, 'id'), 500) as $ch) foreach ($this->all('SELECT plan_id, COUNT(*) n FROM lv_admin WHERE partner_id=? AND voided=0 AND plan_id IN ('.implode(',', array_fill(0, count($ch), '?')).') GROUP BY plan_id', [$p, ...$ch]) as $g) $givenBy[$g['plan_id']] = (int)$g['n'];
        foreach ($plans as $pl) {
            $given = $givenBy[$pl['id']] ?? 0;
            for ($i = 0; $i < (int)$pl['doses']; $i++) {
                $t = (new \DateTimeImmutable($pl['starts']))->modify('+'.($i * (int)$pl['every_h']).' hours')->format('Y-m-d H:i:s');
                if ($t < $F || $t > min($T, self::now())) continue;
                $dueN++; if ($i < $given) $doneN++;
            }
        }
        $deaths = $this->all("SELECT a.status, COUNT(*) n $base AND a.status IN ('oldu','kesim','satildi') AND a.status_at BETWEEN ? AND ? GROUP BY a.status", [...$args, $F, $T]);
        $ev = fn(string $kind) => (int)$this->one("SELECT COUNT(*) n FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind=? AND e.voided=0 AND e.at BETWEEN ? AND ?$w$fw", [$p, $kind, $F, $T, ...$bargs, ...$fargs])['n'];
        $mastitisQ = (int)$this->one("SELECT COUNT(*) n FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind='mastitis' AND e.voided=0 AND e.at BETWEEN ? AND ? AND JSON_EXTRACT(e.data,'$.clinical')=true$w$fw", [$p, $F, $T, ...$bargs, ...$fargs])['n'];
        $lactating = (int)$this->one("SELECT COUNT(DISTINCT e.animal_id) n FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind='milk' AND e.voided=0 AND e.at BETWEEN ? AND ?$w$fw", [$p, $F, $T, ...$bargs, ...$fargs])['n'];
        $pregchecks = $this->all("SELECT JSON_UNQUOTE(JSON_EXTRACT(e.data,'$.result')) r, COUNT(*) n FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind='pregcheck' AND e.voided=0 AND e.at BETWEEN ? AND ?$w$fw GROUP BY r", [$p, $F, $T, ...$bargs, ...$fargs]);
        $calves = $this->one("SELECT COUNT(*) n, SUM(JSON_EXTRACT(e.data,'$.alive')) alive, SUM(JSON_LENGTH(e.data,'$.calves')) born FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind='calving' AND e.voided=0 AND e.at BETWEEN ? AND ?$w$fw", [$p, $F, $T, ...$bargs, ...$fargs]);
        $milk = $this->one("SELECT COUNT(*) n, SUM(e.num) l, SUM(CASE WHEN JSON_EXTRACT(e.data,'$.discard')=true THEN e.num ELSE 0 END) discarded, SUM(CASE WHEN JSON_EXTRACT(e.data,'$.source')='tahmini' THEN 1 ELSE 0 END) est FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind='milk' AND e.voided=0 AND e.at BETWEEN ? AND ?$w$fw", [$p, $F, $T, ...$bargs, ...$fargs]);
        $tank = $this->one("SELECT COUNT(*) n, SUM(t.liters) l FROM lv_tank t JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=t.partner_id AND f.id=t.farm_id WHERE t.partner_id=? AND t.day BETWEEN ? AND ?$w$fw", [$p, $from, $to, ...$bargs, ...$fargs]);
        // Eksik veri: aktif hayvanlardan doğum tarihi veya küpesi olmayan ve dönemde hiç kaydı olmayan.
        $noBirth = (int)$this->one("SELECT COUNT(*) n $base AND a.status='aktif' AND a.birth IS NULL", $args)['n'];
        $noTag = (int)$this->one("SELECT COUNT(*) n $base AND a.status='aktif' AND a.tag IS NULL", $args)['n'];
        $hoof = $ev('hoof'); $weights = $ev('weight');
        $cost = $this->one("SELECT COUNT(*) n, SUM(d.qty) q FROM lv_admin d JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=d.partner_id AND f.id=d.farm_id WHERE d.partner_id=? AND d.voided=0 AND d.skipped=0 AND d.at BETWEEN ? AND ?$w$fw", [$p, $F, $T, ...$bargs, ...$fargs]);
        $nc = array_sum(array_map(static fn($r) => (int)$r['n'], $newCases));
        $pct = static fn($n, $d) => $d > 0 ? round($n * 100 / $d, 1) : null;
        return [
            'period' => ['from' => $from, 'to' => $to, 'days' => $days], 'population' => $population, 'animalDays' => $atRisk,
            'incidence' => ['cases' => $nc, 'per100AnimalMonths' => $atRisk > 0 ? round($nc / ($atRisk / 30.44) * 100, 2) : null, 'bySystem' => $newCases,
                'note' => 'Yeni vaka / risk altındaki hayvan-ay ×100. Payda: dönemde aktif olunan günler.'],
            'prevalence' => ['animals' => $activeNow, 'population' => $population, 'pct' => $pct($activeNow, $population), 'note' => 'Bugün açık vakası olan aktif hayvan / bugünkü aktif hayvan.'],
            'relapse' => ['n' => $relapse, 'of' => $nc, 'pct' => $pct($relapse, $nc)],
            'adherence' => ['done' => $doneN, 'due' => $dueN, 'pct' => $pct($doneN, $dueN), 'note' => 'Dönemde zamanı gelen planlı dozlardan uygulanan veya gerekçeyle atlanan.'],
            'exits' => $deaths,
            'mastitis' => ['clinicalQuarters' => $mastitisQ, 'lactatingAnimals' => $lactating, 'note' => 'Klinik mastitis kaydı / dönemde süt kaydı olan hayvan.'],
            'hoof' => ['records' => $hoof], 'weights' => ['records' => $weights],
            'reproduction' => ['pregchecks' => $pregchecks, 'calvings' => (int)($calves['n'] ?? 0), 'calvesBorn' => (int)($calves['born'] ?? 0)],
            'milk' => ['records' => (int)($milk['n'] ?? 0), 'liters' => round((float)($milk['l'] ?? 0), 1), 'discarded' => round((float)($milk['discarded'] ?? 0), 1), 'estimatedRecords' => (int)($milk['est'] ?? 0),
                'tankRecords' => (int)($tank['n'] ?? 0), 'tankLiters' => round((float)($tank['l'] ?? 0), 1), 'note' => 'Tank toplamı ayrı tutulur; bireysel hayvan verimi gibi raporlanmaz.'],
            'applications' => ['n' => (int)($cost['n'] ?? 0), 'units' => (int)($cost['q'] ?? 0)],
            'missing' => ['noBirth' => $noBirth, 'noTag' => $noTag, 'population' => $population, 'pctNoBirth' => $pct($noBirth, $population),
                'note' => 'Eksik kayıt "olay yok" sayılmaz; oranlar yalnız kaydı olan hayvanlar için anlamlıdır.'],
        ];
    }

    /** Düzenli gelen ölçüm akışlarından kesilenleri döndürür (işletme başına tank sütü ve bireysel süt kaydı). */
    public function feedGaps(string $p, ?string $branch, string $now): array
    {
        [$w, $bargs] = $this->branchSql($branch);
        $out = [];
        $sources = [
            ['Tank sütü', "SELECT t.farm_id, f.name, MAX(t.day) last, COUNT(DISTINCT t.day) days FROM lv_tank t JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=t.partner_id AND f.id=t.farm_id WHERE t.partner_id=? AND f.archived=0 AND t.day>=DATE_SUB(?, INTERVAL 30 DAY)$w GROUP BY t.farm_id, f.name"],
            ['Süt kaydı', "SELECT e.farm_id, f.name, DATE(MAX(e.at)) last, COUNT(DISTINCT DATE(e.at)) days FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind='milk' AND e.voided=0 AND f.archived=0 AND e.at>=DATE_SUB(?, INTERVAL 30 DAY)$w GROUP BY e.farm_id, f.name"],
        ];
        $limit = (new \DateTimeImmutable(substr($now, 0, 10)))->modify('-2 days')->format('Y-m-d');
        foreach ($sources as [$label, $sql]) foreach ($this->all($sql, [$p, $now, ...$bargs]) as $r)
            if ((int)$r['days'] >= 5 && (string)$r['last'] < $limit) $out[] = ['farmId' => $r['farm_id'], 'farm' => $r['name'], 'label' => $label, 'last' => (string)$r['last'], 'days' => (int)$r['days']];
        return $out;
    }

    /** Veri sahibi kendi kayıtlarını dışa aktarır (CSV/JSON için ham satırlar). */
    private function export(string $p, array $a, ?string $branch, string $farm): array
    {
        [$w, $bargs] = $this->branchSql($branch);
        $fw = ''; $fargs = [];
        if ($farm !== '') { $this->farm($p, $a, $farm); $fw = ' AND f.id=?'; $fargs = [$farm]; }
        $sets = [];
        $sets['farms'] = $this->all("SELECT f.* FROM lv_farm f WHERE f.partner_id=?$w$fw", [$p, ...$bargs, ...$fargs]);
        foreach (['animals' => 'lv_animal', 'cases' => 'lv_case', 'exams' => 'lv_exam', 'plans' => 'lv_plan', 'applications' => 'lv_admin', 'events' => 'lv_event', 'labs' => 'lv_lab', 'tagHistory' => 'lv_tag_history', 'releases' => 'lv_release'] as $k => $tb) {
            $sets[$k] = $this->all("SELECT x.* FROM $tb x JOIN lv_animal a ON a.partner_id=x.partner_id AND a.id=".($tb === 'lv_animal' ? 'x.id' : 'x.animal_id')." JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE x.partner_id=?$w$fw LIMIT 200000", [$p, ...$bargs, ...$fargs]);
        }
        $sets['batches'] = $this->all("SELECT bt.* FROM lv_batch bt JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=bt.partner_id AND f.id=bt.farm_id WHERE bt.partner_id=?$w$fw", [$p, ...$bargs, ...$fargs]);
        $sets['tank'] = $this->all("SELECT t.* FROM lv_tank t JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=t.partner_id AND f.id=t.farm_id WHERE t.partner_id=?$w$fw", [$p, ...$bargs, ...$fargs]);
        $sets['visits'] = $this->all("SELECT v.* FROM lv_visit v JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=v.partner_id AND f.id=v.farm_id WHERE v.partner_id=?$w$fw", [$p, ...$bargs, ...$fargs]);
        foreach ($sets as &$rows) foreach ($rows as &$r) unset($r['partner_id']);
        return ['format' => 'vetzimo-livestock-1', 'exported' => self::now(), 'data' => $sets];
    }

    /* ----------------------------------------------------------- yazma */

    /** Geri yükleme sırası: önce işletme, sonra hayvan, sonra hayvana/işletmeye bağlı kayıtlar. */
    public const RESTORE_SETS = ['farms' => 'lv_farm', 'animals' => 'lv_animal', 'tagHistory' => 'lv_tag_history', 'cases' => 'lv_case', 'exams' => 'lv_exam',
        'plans' => 'lv_plan', 'batches' => 'lv_batch', 'applications' => 'lv_admin', 'events' => 'lv_event', 'labs' => 'lv_lab', 'releases' => 'lv_release',
        'tank' => 'lv_tank', 'visits' => 'lv_visit'];

    /**
     * Dışa aktarılan büyükbaş verisini parça parça geri yükler. Kimlikler aynen korunur, böylece hayvan-işletme, vaka-uygulama,
     * plan-doz ve toplu işlem bağları bozulmaz. Var olan kayıt üzerine yazılmaz (tekrar yükleme güvenlidir); benzersiz alan
     * çakışması (ör. başka hayvanda kayıtlı küpe) sessizce yutulmaz, satır numarasıyla raporlanır. Yalnız klinik yöneticisi.
     */
    private function dataRestore(string $p, array $a, object $b): array
    {
        if (($a['role'] ?? '') !== 'dealer') throw new RuntimeException('Geri yükleme yalnız klinik yöneticisi tarafından yapılabilir.', 403);
        $set = (string)($b->set ?? '');
        $tb = self::RESTORE_SETS[$set] ?? null;
        if ($tb === null) throw new RuntimeException('Geri yükleme bölümü geçersiz.', 422);
        $rows = $b->rows ?? null;
        if (!is_array($rows) || count($rows) > 1000) throw new RuntimeException('Geri yükleme parçası 1–1000 satır olmalı.', 422);
        $st = $this->db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $st->execute([$tb]);
        $cols = array_values(array_diff($st->fetchAll(PDO::FETCH_COLUMN), ['partner_id']));
        $hasId = in_array('id', $cols, true);
        $added = 0; $existing = 0; $problems = [];
        foreach ($rows as $i => $r) {
            $n = $i + 1;
            if (!is_object($r)) { $problems[] = ['row' => $n, 'msg' => 'Biçim geçersiz.']; continue; }
            $vals = [];
            foreach ($cols as $c) {
                if (!property_exists($r, $c)) continue;
                $v = $r->$c;
                if ($v !== null && !is_scalar($v)) { $problems[] = ['row' => $n, 'msg' => 'Alan geçersiz: '.$c]; continue 2; }
                $vals[$c] = is_bool($v) ? (int)$v : $v;
            }
            if ($hasId && !is_string($vals['id'] ?? null)) { $problems[] = ['row' => $n, 'msg' => 'Kimlik yok.']; continue; }
            // Bağ denetimi: üst kayıt bu klinikte yoksa satır eklenmez (yetim kayıt oluşmaz).
            if (isset($vals['animal_id']) && !$this->one('SELECT id FROM lv_animal WHERE partner_id=? AND id=?', [$p, (string)$vals['animal_id']])) { $problems[] = ['row' => $n, 'msg' => 'Bağlı hayvan bulunamadı (önce hayvanlar yüklenmeli).']; continue; }
            if (!isset($vals['animal_id']) && isset($vals['farm_id']) && !$this->one('SELECT id FROM lv_farm WHERE partner_id=? AND id=?', [$p, (string)$vals['farm_id']])) { $problems[] = ['row' => $n, 'msg' => 'Bağlı işletme bulunamadı (önce işletmeler yüklenmeli).']; continue; }
            if ($tb === 'lv_tag_history') {
                $dup = $this->one('SELECT animal_id FROM lv_tag_history WHERE partner_id=? AND animal_id=? AND kind=? AND old_value=? AND new_value=? AND at=? LIMIT 1',
                    [$p, (string)$vals['animal_id'], (string)($vals['kind'] ?? ''), (string)($vals['old_value'] ?? ''), (string)($vals['new_value'] ?? ''), (string)($vals['at'] ?? '')]);
                if ($dup) { $existing++; continue; }
            } elseif ($hasId && $this->one("SELECT id FROM $tb WHERE partner_id=? AND id=?", [$p, (string)$vals['id']])) { $existing++; continue; }
            $vals = ['partner_id' => $p] + $vals;
            $names = array_keys($vals);
            try {
                $this->db->prepare("INSERT INTO $tb(".implode(',', $names).') VALUES ('.implode(',', array_fill(0, count($names), '?')).')')->execute(array_values($vals));
                $added++;
            } catch (\PDOException $e) {
                $code = (int)($e->errorInfo[1] ?? 0);
                $problems[] = ['row' => $n, 'msg' => ($code === 1062 ? (str_contains($e->getMessage(), 'tag') ? 'Bu küpe numarası başka bir hayvanda kayıtlı.' : (str_contains($e->getMessage(), 'rfid') ? 'Bu RFID başka bir hayvanda kayıtlı.' : 'Benzersiz alan çakışması.'))
                    : 'Değer geçersiz.')];
            }
        }
        $this->audit($p, $a, 'data.restore', $set, "$added eklendi, $existing zaten vardı, ".count($problems).' sorun');
        return ['set' => $set, 'added' => $added, 'existing' => $existing, 'problems' => array_slice($problems, 0, 50), 'problemCount' => count($problems)];
    }


    public function post(array $a, object $b): array
    {
        $this->ensure();
        $p = self::partner($a);
        $op = (string)($b->op ?? '');
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $out = match ($op) {
                'farm.save' => $this->farmSave($p, $a, $b),
                'farm.archive' => $this->farmArchive($p, $a, $b),
                'animal.save' => $this->animalSave($p, $a, $b),
                'animal.tag' => $this->animalTag($p, $a, $b),
                'animal.status' => $this->animalStatus($p, $a, $b),
                'animal.move' => $this->animalMove($p, $a, $b),
                'case.open' => $this->caseOpen($p, $a, $b),
                'case.update' => $this->caseUpdate($p, $a, $b),
                'case.close' => $this->caseClose($p, $a, $b),
                'exam.save' => $this->examSave($p, $a, $b),
                'rule.save' => $this->ruleSave($p, $a, $b),
                'plan.save' => $this->planSave($p, $a, $b),
                'plan.cancel' => $this->planCancel($p, $a, $b),
                'admin.record' => $this->adminRecord($p, $a, $b),
                'admin.void' => $this->adminVoid($p, $a, $b),
                'admin.review' => $this->adminReview($p, $a, $b),
                'release' => $this->release($p, $a, $b),
                'lot.recall' => $this->lotRecall($p, $a, $b),
                'batch.create' => $this->batchCreate($p, $a, $b),
                'batch.apply' => $this->batchApply($p, $a, $b),
                'batch.close' => $this->batchClose($p, $a, $b),
                'event.add' => $this->eventAdd($p, $a, $b),
                'sync.bulk' => $this->syncBulk($p, $a, $b),
                'event.void' => $this->eventVoid($p, $a, $b),
                'tank.save' => $this->tankSave($p, $a, $b),
                'lab.save' => $this->labSave($p, $a, $b),
                'lab.result' => $this->labResult($p, $a, $b),
                'visit.save' => $this->visitSave($p, $a, $b),
                'settings.save' => $this->settingsSave($p, $a, $b),
                'data.restore' => $this->dataRestore($p, $a, $b),
                default => str_starts_with($op, 'herd.') ? (new LivestockHerd($this->db, $this))->post($p, $a, substr($op, 5), $b)
                    : (str_starts_with($op, 'ext.') ? $this->ext($p, $a, null, substr($op, 4), [], $b) : throw new RuntimeException('İşlem bulunamadı.', 404)),
            };
            if ($own) $this->db->commit();
            return $out;
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            if ($e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                if (str_contains($e->getMessage(), 'lv_animal_tag')) throw new RuntimeException('Bu küpe numarası başka bir hayvanda kayıtlı.', 409);
                if (str_contains($e->getMessage(), 'lv_animal_rfid')) throw new RuntimeException('Bu RFID başka bir hayvanda kayıtlı.', 409);
                if (str_contains($e->getMessage(), 'lv_tank_day')) throw new RuntimeException('Bu gün ve sağım için tank kaydı zaten var.', 409);
            }
            throw $e;
        }
    }

    /**
     * Ek modüller (çiftlik ekibi, yem-rasyon-hesap, kayıtlar, saha güzergahı): ext.farm.*, ext.feed.*, ext.rec.*, ext.route.* — mevcut işlemlerle ad çakışmaz.
     * Çiftlik uygulamasının yapay aktörü ("farmer") klinik tarafındaki bu uçlara giremez.
     */
    private function ext(string $p, array $a, ?string $branch, string $name, array $q, ?object $b): array
    {
        if (($a['role'] ?? '') === 'farmer') throw new RuntimeException('Bu işlem için yetkiniz yok.', 403);
        [$mod, $rest] = array_pad(explode('.', $name, 2), 2, '');
        $obj = match ($mod) {
            'farm' => new LivestockFarm($this->db, $this),
            'feed' => new LivestockFeed($this->db, $this),
            'rec' => new LivestockRecords($this->db, $this),
            'route' => new LivestockRoute($this->db, $this),
            'year' => new LivestockYear($this),
            default => throw new RuntimeException($b ? 'İşlem bulunamadı.' : 'Görünüm bulunamadı.', 404),
        };
        return $b ? $obj->clinicPost($p, $a, $rest, $b) : $obj->clinicGet($p, $a, $branch, $rest, $q);
    }

    private function farmSave(string $p, array $a, object $b): array
    {
        $id = (string)($b->id ?? '');
        $now = self::now();
        $kind = self::str($b, 'kind', 20) ?: 'sut';
        if (!isset(self::FARM_KINDS[$kind])) throw new RuntimeException('İşletme türü geçersiz.', 422);
        $branch = ($a['role'] ?? '') === 'dealer' ? self::str($b, 'branch', 80) : (string)$a['branch_id'];
        if ($branch === '') throw new RuntimeException('Şube seçin.', 422);
        $lat = self::num($b, 'lat', -90, 90, 'Enlem'); $lng = self::num($b, 'lng', -180, 180, 'Boylam');
        $vals = [self::str($b, 'name', 160, true, 'İşletme adı'), $kind, self::str($b, 'regNo', 40), self::str($b, 'ownerName', 160), self::str($b, 'phone', 40),
            self::str($b, 'address', 400), $lat, $lng, self::str($b, 'notes', 4000), self::str($b, 'clientId', 80)];
        if ($id === '') {
            $id = self::id();
            $this->db->prepare('INSERT INTO lv_farm(partner_id,id,branch,name,kind,reg_no,owner_name,phone,address,lat,lng,notes,client_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$p, $id, $branch, ...$vals, $now, $now]);
            $this->audit($p, $a, 'farm.create', $id, $vals[0]);
        } else {
            $this->farm($p, $a, $id);
            $this->db->prepare('UPDATE lv_farm SET name=?,kind=?,reg_no=?,owner_name=?,phone=?,address=?,lat=?,lng=?,notes=?,client_id=?,updated_at=? WHERE partner_id=? AND id=?')
                ->execute([...$vals, $now, $p, $id]);
            $this->audit($p, $a, 'farm.update', $id, $vals[0]);
        }
        return ['id' => $id];
    }

    private function farmArchive(string $p, array $a, object $b): array
    {
        $f = $this->farm($p, $a, (string)($b->id ?? ''));
        $n = (int)$this->one("SELECT COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif'", [$p, $f['id']])['n'];
        if ($n > 0) throw new RuntimeException('İşletmede '.$n.' aktif hayvan var. Önce hayvanları başka işletmeye taşıyın veya çıkış kaydı girin.', 409);
        $this->db->prepare('UPDATE lv_farm SET archived=1,updated_at=? WHERE partner_id=? AND id=?')->execute([self::now(), $p, $f['id']]);
        $this->audit($p, $a, 'farm.archive', $f['id'], $f['name']);
        return ['ok' => true];
    }

    private static function tagValue(object $b, string $k, string $label): ?string
    {
        $v = self::str($b, $k, 40, false, $label);
        $v = strtoupper(preg_replace('/\s+/u', '', $v) ?? '');
        if ($v === '') return null;
        if (!preg_match('/\A[A-Z0-9.\-\/]{3,40}\z/', $v)) throw new RuntimeException($label.' yalnız harf, rakam, nokta, tire içerebilir.', 422);
        return $v;
    }

    private function animalSave(string $p, array $a, object $b): array
    {
        $id = (string)($b->id ?? '');
        $now = self::now();
        $farm = $this->farm($p, $a, (string)($b->farm ?? ''));
        $sp = (string)($b->species ?? '');
        if (!isset(self::SPECIES[$sp])) throw new RuntimeException('Tür seçin (sığır, manda, koyun, keçi).', 422);
        $sex = (string)($b->sex ?? 'D');
        if (!in_array($sex, ['D', 'E'], true)) throw new RuntimeException('Cinsiyet geçersiz.', 422);
        $birth = self::day($b, 'birth', false, 'Doğum tarihi');
        if ($birth && $birth > substr($now, 0, 10)) throw new RuntimeException('Doğum tarihi ileri olamaz.', 422);
        $dam = (string)($b->dam ?? '');
        if ($dam !== '') { $d = $this->animal($p, $a, $dam); if ($d['sex'] !== 'D') throw new RuntimeException('Anne dişi olmalıdır.', 422); if ($dam === $id) throw new RuntimeException('Hayvan kendi annesi olamaz.', 422); }
        $source = (string)($b->source ?? 'kayit');
        if (!in_array($source, ['kayit', 'dogum', 'satinalma'], true)) $source = 'kayit';
        $fields = ['species' => $sp, 'name' => self::str($b, 'name', 80), 'breed' => self::str($b, 'breed', 80), 'sex' => $sex, 'birth' => $birth, 'birth_estimated' => !empty($b->birthEstimated) ? 1 : 0,
            'dam_id' => $dam ?: null, 'sire' => self::str($b, 'sire', 120), 'grp' => self::str($b, 'group', 80), 'source' => $source, 'source_farm' => self::str($b, 'sourceFarm', 160),
            'arrived' => self::day($b, 'arrived', false, 'Geliş tarihi'), 'color' => self::str($b, 'color', 80), 'notes' => self::str($b, 'notes', 4000)];
        if ($id === '') {
            $id = self::id();
            $tag = self::tagValue($b, 'tag', 'Küpe numarası'); $rfid = self::tagValue($b, 'rfid', 'RFID');
            if ($tag === null && $rfid === null && empty($b->allowNoTag)) throw new RuntimeException('Küpe numarası veya RFID girin (yeni doğan için "küpe sonra" seçeneğini kullanın).', 422);
            $cols = array_keys($fields);
            $this->db->prepare('INSERT INTO lv_animal(partner_id,id,farm_id,tag,rfid,'.implode(',', $cols).',status,created_at,updated_at) VALUES (?,?,?,?,?,'.implode(',', array_fill(0, count($cols), '?')).',\'aktif\',?,?)')
                ->execute([$p, $id, $farm['id'], $tag, $rfid, ...array_values($fields), $now, $now]);
            $this->audit($p, $a, 'animal.create', $id, ($tag ?? '').' '.$farm['name']);
        } else {
            $cur = $this->animal($p, $a, $id);
            if ($cur['farm_id'] !== $farm['id']) throw new RuntimeException('İşletme değişikliği için "İşletmeye taşı" işlemini kullanın.', 422);
            if ($cur['species'] !== $sp && (int)$this->one('SELECT COUNT(*) n FROM lv_admin WHERE partner_id=? AND animal_id=?', [$p, $id])['n'] > 0) throw new RuntimeException('Uygulama kaydı olan hayvanın türü değiştirilemez.', 422);
            $set = implode(',', array_map(static fn($c) => "$c=?", array_keys($fields)));
            $this->db->prepare("UPDATE lv_animal SET $set,updated_at=? WHERE partner_id=? AND id=?")->execute([...array_values($fields), $now, $p, $id]);
            $this->audit($p, $a, 'animal.update', $id);
        }
        return ['id' => $id];
    }

    /** Küpe / RFID değişimi: kurum içi kimlik ve geçmiş aynı kalır; eski değer aranabilir. */
    private function animalTag(string $p, array $a, object $b): array
    {
        $an = $this->animal($p, $a, (string)($b->id ?? ''));
        $kind = (string)($b->kind ?? 'tag');
        if (!in_array($kind, ['tag', 'rfid'], true)) throw new RuntimeException('Kimlik türü geçersiz.', 422);
        $new = self::tagValue($b, 'value', $kind === 'tag' ? 'Yeni küpe' : 'Yeni RFID');
        if ($new === null) throw new RuntimeException('Yeni değeri girin.', 422);
        $old = (string)($an[$kind] ?? '');
        if ($old === $new) throw new RuntimeException('Yeni değer mevcut değerle aynı.', 422);
        $reason = self::str($b, 'reason', 200, true, 'Değişiklik nedeni');
        $this->db->prepare("UPDATE lv_animal SET $kind=?,updated_at=? WHERE partner_id=? AND id=?")->execute([$new, self::now(), $p, $an['id']]);
        $this->db->prepare('INSERT INTO lv_tag_history(partner_id,animal_id,kind,old_value,new_value,reason,at,author) VALUES (?,?,?,?,?,?,?,?)')->execute([$p, $an['id'], $kind, $old, $new, $reason, self::now(), self::who($a)]);
        $this->audit($p, $a, 'animal.tag', $an['id'], "$kind $old → $new");
        return ['ok' => true];
    }

    /** Çıkış (satış, ölüm, kesim). Et arınması sürerken kesime/satışa sevk engellenir; geçmiş tarihli kayıt yapılabilir. */
    private function animalStatus(string $p, array $a, object $b): array
    {
        $an = $this->animal($p, $a, (string)($b->id ?? ''));
        $status = (string)($b->status ?? '');
        if (!in_array($status, ['aktif', 'satildi', 'oldu', 'kesim'], true)) throw new RuntimeException('Durum geçersiz.', 422);
        $at = self::when($b, 'at', true, 'Tarih');
        $note = self::str($b, 'note', 400);
        if (in_array($status, ['kesim', 'satildi'], true)) {
            $wd = $this->withdrawal($p, $an['id'], $at);
            if ($wd['meat']['active']) {
                $override = self::str($b, 'override', 300);
                if ($override === '' || ($a['role'] ?? '') !== 'dealer') {
                    throw new RuntimeException('Et arınması sürüyor'.($wd['meat']['until'] ? ' ('.substr($wd['meat']['until'], 0, 16).' tarihine kadar)' : ' (süre bilinmiyor)').'. Kesime/satışa sevk engellendi'.($status === 'satildi' ? '; damızlık/canlı satış ise yetkili yönetici gerekçe yazarak onaylayabilir.' : '.'), 409);
                }
                if ($status === 'kesim') throw new RuntimeException('Et arınması sürerken kesim kaydı onaylanamaz.', 409);
                $note = trim($note.' · Arınma sürerken canlı satış onayı: '.$override);
            }
        }
        $this->db->prepare('UPDATE lv_animal SET status=?,status_at=?,status_note=?,updated_at=? WHERE partner_id=? AND id=?')->execute([$status, $status === 'aktif' ? null : $at, $note, self::now(), $p, $an['id']]);
        if ($status !== 'aktif') {
            $reason = (string)($b->reason ?? '');
            if (!isset(self::EXIT_REASONS[$reason])) $reason = $status === 'kesim' ? 'besi' : ($status === 'satildi' ? 'satis' : 'hastalik');
            $this->insertEvent($p, $a, $an, 'exit', $at, ['status' => $status, 'reason' => $reason, 'lactation' => (int)$an['lactation']], null, 'exit-'.$an['id'].'-'.self::id(), '');
        }
        // Ölen/satılan hayvanın ileri tarihli planları gözden geçirilmek üzere durdurulur.
        if ($status !== 'aktif') $this->db->prepare("UPDATE lv_plan SET status='durdu',note=CONCAT(note,' · Hayvan çıkışı'),updated_at=? WHERE partner_id=? AND animal_id=? AND status='onayli'")->execute([self::now(), $p, $an['id']]);
        $this->audit($p, $a, 'animal.status', $an['id'], $status.' '.$note);
        return ['ok' => true];
    }

    private function animalMove(string $p, array $a, object $b): array
    {
        $an = $this->animal($p, $a, (string)($b->id ?? ''));
        $to = $this->farm($p, $a, (string)($b->farm ?? ''));
        $grp = self::str($b, 'group', 80);
        $at = self::when($b, 'at', false) ?? self::now();
        $op = self::opKey($b);
        $this->db->prepare('UPDATE lv_animal SET farm_id=?,grp=?,updated_at=? WHERE partner_id=? AND id=?')->execute([$to['id'], $grp, self::now(), $p, $an['id']]);
        $this->insertEvent($p, $a, $an, 'move', $at, ['fromFarm' => $an['farm']['name'], 'toFarm' => $to['name'], 'fromGroup' => $an['grp'], 'toGroup' => $grp], null, $op, (string)($b->device ?? ''));
        return ['ok' => true];
    }

    private function caseOpen(string $p, array $a, object $b): array
    {
        $an = $this->animal($p, $a, (string)($b->animal ?? ''));
        if ($an['status'] !== 'aktif') throw new RuntimeException('Çıkışı yapılmış hayvana yeni vaka açılamaz.', 422);
        $sys = (string)($b->sys ?? 'diger');
        if (!isset(self::SYSTEMS[$sys])) $sys = 'diger';
        $relapse = null;
        if (!empty($b->relapseOf)) {
            $r = $this->one('SELECT id FROM lv_case WHERE partner_id=? AND id=? AND animal_id=?', [$p, (string)$b->relapseOf, $an['id']]);
            if (!$r) throw new RuntimeException('Önceki vaka bu hayvana ait değil.', 422);
            $relapse = $r['id'];
        }
        $id = self::id();
        $now = self::now();
        $triage = in_array($b->triage ?? '', ['acil', 'oncelikli', 'normal'], true) ? $b->triage : 'normal';
        $source = in_array($b->source ?? '', ['hekim', 'yetistirici', 'sensor', 'personel'], true) ? $b->source : 'hekim';
        $quarter = preg_match('/\A[SOLR]{0,4}\z/', (string)($b->quarter ?? '')) ? (string)($b->quarter ?? '') : '';
        $this->db->prepare('INSERT INTO lv_case(partner_id,id,animal_id,farm_id,opened,source,complaint,onset,sys,dx_pre,triage,relapse_of,quarter,author,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $an['id'], $an['farm_id'], self::when($b, 'opened', false) ?? $now, $source, self::str($b, 'complaint', 600, true, 'Şikâyet'), self::when($b, 'onset', false, 'Başlangıç'),
                $sys, self::str($b, 'dxPre', 200), $triage, $relapse, $quarter, self::who($a), $now, $now]);
        $this->audit($p, $a, 'case.open', $id, $an['tag'] ?? '');
        return ['id' => $id];
    }

    private function caseRow(string $p, array $a, string $id): array
    {
        $c = $this->one('SELECT * FROM lv_case WHERE partner_id=? AND id=?', [$p, $id]);
        if (!$c) throw new RuntimeException('Vaka bulunamadı.', 404);
        $this->farm($p, $a, $c['farm_id']);
        return $c;
    }

    private function caseUpdate(string $p, array $a, object $b): array
    {
        $c = $this->caseRow($p, $a, (string)($b->id ?? ''));
        if ($c['status'] === 'kapandi') throw new RuntimeException('Kapalı vaka değiştirilemez; gerekirse nüks olarak yeni vaka açın.', 409);
        $kind = in_array($b->dxKind ?? '', ['on', 'kesin', 'sensor'], true) ? $b->dxKind : $c['dx_kind'];
        $status = in_array($b->status ?? '', ['acik', 'kontrol'], true) ? $b->status : $c['status'];
        $sys = isset(self::SYSTEMS[$b->sys ?? '']) ? $b->sys : $c['sys'];
        $this->db->prepare('UPDATE lv_case SET dx_pre=?,dx_final=?,dx_kind=?,status=?,sys=?,complaint=?,updated_at=? WHERE partner_id=? AND id=?')
            ->execute([self::str($b, 'dxPre', 200) ?: $c['dx_pre'], self::str($b, 'dxFinal', 200) ?: $c['dx_final'], $kind, $status, $sys, self::str($b, 'complaint', 600) ?: $c['complaint'], self::now(), $p, $c['id']]);
        $this->audit($p, $a, 'case.update', $c['id']);
        return ['ok' => true];
    }

    /** Vaka kapanışı: sonuç + tarih + gerekçe. Arınma kısıtı kendi koşulu sağlanana kadar kalır. */
    private function caseClose(string $p, array $a, object $b): array
    {
        $c = $this->caseRow($p, $a, (string)($b->id ?? ''));
        $out = (string)($b->outcome ?? '');
        if (!isset(self::OUTCOMES[$out])) throw new RuntimeException('Vaka sonucu seçin.', 422);
        $at = self::when($b, 'at', true, 'Sonuç tarihi');
        $note = self::str($b, 'note', 600, $out !== 'iyilesti', 'Sonuç gerekçesi');
        $this->db->prepare("UPDATE lv_case SET status=?,outcome=?,outcome_at=?,outcome_note=?,updated_at=? WHERE partner_id=? AND id=?")
            ->execute([$out === 'devam' ? 'acik' : 'kapandi', $out, $at, $note, self::now(), $p, $c['id']]);
        if (in_array($out, ['oldu', 'kesim'], true)) {
            $an = $this->animal($p, $a, $c['animal_id']);
            if ($an['status'] === 'aktif') $this->animalStatus($p, $a, (object)['id' => $an['id'], 'status' => $out, 'at' => $at, 'note' => 'Vaka sonucu: '.$note]);
        }
        $this->audit($p, $a, 'case.close', $c['id'], $out);
        $wd = $this->withdrawal($p, $c['animal_id']);
        return ['ok' => true, 'withdrawal' => $wd];
    }

    private function examSave(string $p, array $a, object $b): array
    {
        $an = $this->animal($p, $a, (string)($b->animal ?? ''));
        $case = (string)($b->case ?? '');
        if ($case !== '') { $c = $this->caseRow($p, $a, $case); if ($c['animal_id'] !== $an['id']) throw new RuntimeException('Vaka bu hayvana ait değil.', 422); }
        $f = $b->findings ?? (object)[];
        if (!is_object($f)) throw new RuntimeException('Bulgular geçersiz.', 422);
        $clean = [];
        foreach (['anamnez', 'feces', 'sindirim', 'solunum', 'ureme', 'meme', 'hareket', 'diger', 'plan', 'kardiyo', 'goz', 'deri'] as $k) if (isset($f->$k)) $clean[$k] = mb_substr(trim((string)$f->$k), 0, 2000);
        $clean = array_filter($clean, static fn($v) => $v !== '');
        $ws = (string)($b->weightSrc ?? '');
        $vals = [self::num($b, 'temp', 30, 45, 'Vücut sıcaklığı'), self::num($b, 'pulse', 10, 300, 'Nabız'), self::num($b, 'resp', 4, 200, 'Solunum'),
            self::num($b, 'rumen', 0, 10, 'Geviş/rumen hareketi'), self::num($b, 'bcs', 1, 5, 'BCS'), self::num($b, 'weight', 1, 2500, 'Canlı ağırlık')];
        $words = [self::str($b, 'appetite', 20), self::str($b, 'hydration', 20), self::str($b, 'mucosa', 20)];
        // İçi boş muayene kaydı geçmişi kirletir: en az bir ölçüm veya bulgu gerekir.
        if (!array_filter($vals, static fn($v) => $v !== null) && !array_filter($words, static fn($v) => $v !== '') && !$clean)
            throw new RuntimeException('Muayene için en az bir ölçüm veya bulgu girin.', 422);
        $id = self::id();
        $this->db->prepare('INSERT INTO lv_exam(partner_id,id,case_id,animal_id,at,temp,pulse,resp,rumen,bcs,weight,weight_src,appetite,hydration,mucosa,findings,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $case ?: null, $an['id'], self::when($b, 'at', false) ?? self::now(), ...$vals,
                in_array($ws, ['tarti', 'serit', 'tahmini'], true) ? $ws : '', ...$words,
                json_encode($clean, JSON_UNESCAPED_UNICODE), self::who($a), self::now()]);
        return ['id' => $id];
    }

    private function ruleSave(string $p, array $a, object $b): array
    {
        $product = self::str($b, 'product', 80, true, 'Ürün');
        $sp = (string)($b->species ?? '');
        if (!isset(self::SPECIES[$sp])) throw new RuntimeException('Tür seçin.', 422);
        $route = self::str($b, 'route', 20);
        $source = self::str($b, 'source', 300, true, 'Kaynak (prospektüs / onaylı bilgi)');
        $this->db->prepare('REPLACE INTO lv_rule(partner_id,product_id,species,route,milk_h,meat_h,active_subst,conc,source,lactating_ok,pregnant_ok,author,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $product, $sp, $route, self::hours($b, 'milkH', 'Süt arınması'), self::hours($b, 'meatH', 'Et arınması'), self::str($b, 'active', 160), self::str($b, 'conc', 60), $source,
                empty($b->lactatingBlocked) ? 1 : 0, empty($b->pregnantBlocked) ? 1 : 0, self::who($a), self::now()]);
        $this->audit($p, $a, 'rule.save', $product, "$sp $route süt=".($b->milkH ?? '?').' et='.($b->meatH ?? '?'));
        return ['ok' => true];
    }

    private function planSave(string $p, array $a, object $b): array
    {
        $an = $this->animal($p, $a, (string)($b->animal ?? ''));
        $case = (string)($b->case ?? '');
        if ($case !== '') { $c = $this->caseRow($p, $a, $case); if ($c['animal_id'] !== $an['id']) throw new RuntimeException('Vaka bu hayvana ait değil.', 422); }
        $doses = (int)($b->doses ?? 1); $every = (int)($b->everyH ?? 24); $qty = (int)($b->qtyEach ?? 1);
        if ($doses < 1 || $doses > 60) throw new RuntimeException('Doz sayısı 1–60 olmalıdır.', 422);
        if ($every < 1 || $every > 24 * 60) throw new RuntimeException('Doz aralığı geçersiz.', 422);
        if ($qty < 0 || $qty > 10000) throw new RuntimeException('Stok miktarı geçersiz.', 422);
        $starts = self::when($b, 'starts', true, 'Başlangıç');
        $id = (string)($b->id ?? '');
        $now = self::now();
        $vals = [self::str($b, 'product', 80), self::str($b, 'productName', 200, true, 'Ürün'), self::routes($b), self::str($b, 'dose', 80, true, 'Doz'), $qty, $doses, $every, $starts, self::str($b, 'note', 400), self::str($b, 'catalog', 40)];
        if ($id === '') {
            $id = self::id();
            $this->db->prepare("INSERT INTO lv_plan(partner_id,id,version,case_id,animal_id,product_id,product_name,route,dose,qty_each,doses,every_h,starts,note,catalog_id,status,approved_by,created_at,updated_at) VALUES (?,?,1,?,?,?,?,?,?,?,?,?,?,?,?,'onayli',?,?,?)")
                ->execute([$p, $id, $case ?: null, $an['id'], ...$vals, self::who($a), $now, $now]);
        } else {
            // Protokol değişikliği geçmiş uygulamaların kayıtlı sürümünü değiştirmez: sürüm artar, eski uygulamalar eski sürümü taşır.
            $cur = $this->one('SELECT * FROM lv_plan WHERE partner_id=? AND id=? AND animal_id=?', [$p, $id, $an['id']]);
            if (!$cur) throw new RuntimeException('Plan bulunamadı.', 404);
            $this->db->prepare('UPDATE lv_plan SET version=version+1,product_id=?,product_name=?,route=?,dose=?,qty_each=?,doses=?,every_h=?,starts=?,note=?,catalog_id=?,approved_by=?,updated_at=? WHERE partner_id=? AND id=?')
                ->execute([...$vals, self::who($a), $now, $p, $id]);
        }
        $this->audit($p, $a, 'plan.save', $id, $vals[1].' '.$vals[3]);
        return ['id' => $id];
    }

    private function planCancel(string $p, array $a, object $b): array
    {
        $pl = $this->one('SELECT * FROM lv_plan WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$pl) throw new RuntimeException('Plan bulunamadı.', 404);
        $this->animal($p, $a, $pl['animal_id']);
        $this->db->prepare("UPDATE lv_plan SET status='iptal',note=?,updated_at=? WHERE partner_id=? AND id=?")->execute([self::str($b, 'reason', 400, true, 'İptal gerekçesi'), self::now(), $p, $pl['id']]);
        $this->audit($p, $a, 'plan.cancel', $pl['id']);
        return ['ok' => true];
    }

    /**
     * Fiili uygulama. İşlem anahtarı benzersizdir: ağ hatasıyla aynı istek tekrar gelirse ilk kayıt döner, ikinci stok hareketi oluşmaz.
     * Aynı hayvana aynı ürünün 2 saat içinde farklı cihazdan ikinci kaydı "olası mükerrer" olarak incelemeye düşer.
     */
    private function adminRecord(string $p, array $a, object $b, ?array $batch = null): array
    {
        $op = self::opKey($b);
        if ($prev = $this->one('SELECT id,milk_until,meat_until FROM lv_admin WHERE partner_id=? AND op_key=?', [$p, $op])) return ['id' => $prev['id'], 'duplicate' => true];
        $an = $this->animal($p, $a, (string)($b->animal ?? ''));
        if ($an['status'] !== 'aktif') throw new RuntimeException('Çıkışı yapılmış hayvana uygulama kaydedilemez.', 422);
        $at = self::when($b, 'at', true, 'Uygulama zamanı');
        $case = (string)($b->case ?? ''); $plan = (string)($b->plan ?? '');
        $pl = null;
        if ($plan !== '') {
            $pl = $this->one('SELECT * FROM lv_plan WHERE partner_id=? AND id=? AND animal_id=?', [$p, $plan, $an['id']]);
            if (!$pl || $pl['status'] !== 'onayli') throw new RuntimeException('Onaylı tedavi planı bulunamadı.', 422);
            $case = $case ?: (string)$pl['case_id'];
            $given = (int)$this->one('SELECT COUNT(*) n FROM lv_admin WHERE partner_id=? AND plan_id=? AND voided=0', [$p, $plan])['n'];
            if ($given >= (int)$pl['doses']) throw new RuntimeException('Bu planın bütün dozları kaydedilmiş.', 409);
        }
        if ($case !== '') { $c = $this->caseRow($p, $a, $case); if ($c['animal_id'] !== $an['id']) throw new RuntimeException('Vaka bu hayvana ait değil.', 422); }
        $skipped = !empty($b->skipped);
        $productId = self::str($b, 'product', 80) ?: (string)($pl['product_id'] ?? '');
        $productName = self::str($b, 'productName', 200) ?: (string)($pl['product_name'] ?? '');
        if ($productName === '') throw new RuntimeException('Ürün seçin.', 422);
        $route = self::routes($b) ?: (string)($pl['route'] ?? '');
        $qty = (int)($b->qty ?? ($pl['qty_each'] ?? 0));
        if ($qty < 0 || $qty > 10000) throw new RuntimeException('Kullanılan miktar geçersiz.', 422);
        $id = self::id();
        $now = self::now();
        $milkH = null; $meatH = null; $src = '';
        $mu = null; $tu = null; $stock = ['move' => '', 'serial' => '', 'expiry' => ''];
        $lot = self::str($b, 'lot', 80);
        $reason = '';
        if ($skipped) {
            $reason = self::str($b, 'skipReason', 300, true, 'Atlama / erteleme gerekçesi');
            $qty = 0;
        } else {
            // Arınma: ürün kuralı (tür + yol) öncelikli; kural yoksa hekimin bu uygulama için yazdığı süre; ikisi de yoksa bilinmiyor (sıfır sayılmaz).
            $rule = $this->ruleFor($p, $productId, $an['species'], $route);
            $repro = $this->reproState($p, $an['id'], $an);
            $catalog = mb_substr((string)($b->catalog ?? ''), 0, 40) ?: (string)($pl['catalog_id'] ?? ($batch['catalog_id'] ?? ''));
            if ($rule) {
                $milkH = $rule['milk_h'] !== null ? (int)$rule['milk_h'] : null; $meatH = $rule['meat_h'] !== null ? (int)$rule['meat_h'] : null; $src = 'Ürün kuralı: '.$rule['source'];
                $lact = $an['sex'] === 'D' && $repro['lastCalving'] && !$repro['dry'];
                if ((!$rule['lactating_ok'] && $lact) || (!$rule['pregnant_ok'] && $repro['pregnant'])) {
                    $why = self::str($b, 'override', 300);
                    if ($why === '') throw new RuntimeException('Ürün kuralı bu hayvan için uygun görünmüyor ('.(!$rule['lactating_ok'] && $lact ? 'sağmal' : 'gebe').'). Hekim gerekçesi yazmadan kaydedilemez.', 409);
                    $src .= ' · Hekim gerekçesi: '.$why;
                }
            } else {
                $milkH = self::hours($b, 'milkH', 'Süt arınması'); $meatH = self::hours($b, 'meatH', 'Et arınması');
                if ($milkH !== null || $meatH !== null) $src = self::str($b, 'wdSource', 300, true, 'Arınma bilgisinin kaynağı');
                elseif ($pl) {
                    // Planın sonraki dozu: hekimin ilk dozda girdiği (ve onayladığı) arınma süresi aynı ürün için geçerlidir; "bilinmiyor"a düşmez.
                    $pv = $this->one('SELECT milk_h,meat_h,wd_source FROM lv_admin WHERE partner_id=? AND plan_id=? AND voided=0 AND skipped=0 AND (milk_h IS NOT NULL OR meat_h IS NOT NULL) ORDER BY at DESC LIMIT 1', [$p, $pl['id']]);
                    if ($pv) { $milkH = $pv['milk_h'] !== null ? (int)$pv['milk_h'] : null; $meatH = $pv['meat_h'] !== null ? (int)$pv['meat_h'] : null; $src = mb_substr('Aynı planın önceki dozu: '.$pv['wd_source'], 0, 300); }
                }
                // Bakanlık ÜÖÖ'den otomatik okunan süre, hekim prospektüs metniyle karşılaştırdığını onaylamadan kullanılmaz.
                if ($catalog !== '' && ($milkH !== null || $meatH !== null) && str_starts_with($src, 'Bakanlık ÜÖÖ') && empty($b->wdConfirmed))
                    throw new RuntimeException('Prospektüsten okunan arınma süresini metinle karşılaştırıp onaylayın.', 422);
            }
            if ($catalog !== '') {
                $cf = (new VetDrugCatalog($this->db))->flags($catalog, $an['species']);
                $lact = $an['sex'] === 'D' && $repro['lastCalving'] && !$repro['dry'];
                $bad = !$cf ? '' : (!$cf['licensed'] ? (self::SPECIES[$an['species']] ?? $an['species']).' için ruhsatlı değildir (ruhsat dışı kullanım)'
                    : (!empty($cf['foodBanned']) ? 'gıda değeri olan hayvanlarda kullanılmaz'
                    : ($cf['milkBanned'] && $lact ? 'sağmal hayvanda kullanılmaz' : ($cf['pregnantBanned'] && $repro['pregnant'] ? 'gebe hayvanda kullanılmaz' : ''))));
                if ($bad !== '' && !str_contains($src, 'Hekim gerekçesi')) {
                    $why = self::str($b, 'override', 300);
                    if ($why === '') throw new RuntimeException('Bakanlık ürün bilgisine göre bu ilaç '.$bad.'. Hekim gerekçesi yazmadan kaydedilemez.', 409);
                    $src = trim($src.' · Prospektüs uyarısı ('.$bad.') · Hekim gerekçesi: '.$why, ' ·');
                }
            }
            $base = new \DateTimeImmutable($at, new \DateTimeZone(self::TZ));
            $mu = $milkH === null ? null : $base->modify("+$milkH hours")->format('Y-m-d H:i:s');
            $tu = $meatH === null ? null : $base->modify("+$meatH hours")->format('Y-m-d H:i:s');
            if ($productId !== '' && $qty > 0) {
                $stock = $this->stock($a, $an['farm']['branch'], $productId, $lot, -$qty, 'Büyükbaş uygulaması · '.($an['tag'] ?? $an['id']), $id);
            }
        }
        $device = mb_substr((string)($b->device ?? ''), 0, 64);
        $review = 0; $rnote = '';
        if (!$skipped && $productId !== '') {
            $near = $this->one('SELECT id,device,author FROM lv_admin WHERE partner_id=? AND animal_id=? AND product_id=? AND voided=0 AND skipped=0 AND ABS(TIMESTAMPDIFF(MINUTE,at,?))<=120 LIMIT 1', [$p, $an['id'], $productId, $at]);
            if ($near && (!$pl || $near['device'] !== $device)) { $review = 1; $rnote = 'Olası mükerrer: 2 saat içinde aynı ürün başka kayıtla da girildi ('.$near['author'].').'; }
        }
        $this->db->prepare('INSERT INTO lv_admin(partner_id,id,op_key,animal_id,farm_id,case_id,plan_id,plan_version,batch_id,product_id,product_name,lot_id,lot_serial,lot_expiry,qty,dose,route,site,at,author,device,skipped,skip_reason,milk_h,meat_h,milk_until,meat_until,wd_source,stock_move,review,review_note,created_at,synced_at,catalog_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $op, $an['id'], $an['farm_id'], $case ?: null, $pl['id'] ?? null, $pl['version'] ?? null, $batch['id'] ?? null, $productId, $productName,
                $skipped ? '' : $lot, $stock['serial'], $stock['expiry'], $qty, self::str($b, 'dose', 80) ?: (string)($pl['dose'] ?? ''), $route, self::str($b, 'site', 80), $at, self::who($a), $device,
                $skipped ? 1 : 0, $reason, $milkH, $meatH, $mu, $tu, mb_substr($src, 0, 300), $stock['move'], $review, $rnote, self::when($b, 'createdAt', false) ?? $now, $now, $catalog ?? '']);
        $this->audit($p, $a, $skipped ? 'admin.skip' : 'admin.record', $id, $productName.' '.($an['tag'] ?? ''));
        return ['id' => $id, 'withdrawal' => $this->withdrawal($p, $an['id']), 'review' => (bool)$review];
    }

    /** Uygulama iptali: stok geri eklenir; arınmayı etkiliyorsa denetim izi ve inceleme notu oluşur. */
    private function adminVoid(string $p, array $a, object $b): array
    {
        $d = $this->one('SELECT * FROM lv_admin WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$d) throw new RuntimeException('Uygulama bulunamadı.', 404);
        $an = $this->animal($p, $a, $d['animal_id']);
        if ($d['voided']) throw new RuntimeException('Uygulama zaten iptal edilmiş.', 409);
        $reason = self::str($b, 'reason', 300, true, 'İptal gerekçesi');
        $before = $this->withdrawal($p, $an['id']);
        if ($d['product_id'] !== '' && (int)$d['qty'] > 0 && $d['stock_move'] !== '') $this->stock($a, $an['farm']['branch'], $d['product_id'], $d['lot_id'], (int)$d['qty'], 'Büyükbaş uygulama iptali', $d['id']);
        $this->db->prepare('UPDATE lv_admin SET voided=1,void_reason=?,voided_at=?,voided_by=? WHERE partner_id=? AND id=?')->execute([$reason, self::now(), self::who($a), $p, $d['id']]);
        $after = $this->withdrawal($p, $an['id']);
        $changed = $before != $after;
        $this->audit($p, $a, 'admin.void', $d['id'], $reason.($changed ? ' · arınma değişti: süt '.($before['milk']['until'] ?? '-').'→'.($after['milk']['until'] ?? '-').', et '.($before['meat']['until'] ?? '-').'→'.($after['meat']['until'] ?? '-') : ''));
        return ['ok' => true, 'withdrawalChanged' => $changed, 'withdrawal' => $after];
    }

    private function adminReview(string $p, array $a, object $b): array
    {
        $d = $this->one('SELECT * FROM lv_admin WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$d) throw new RuntimeException('Uygulama bulunamadı.', 404);
        $this->animal($p, $a, $d['animal_id']);
        $decision = (string)($b->decision ?? '');
        if ($decision === 'void') return $this->adminVoid($p, $a, (object)['id' => $d['id'], 'reason' => 'İnceleme: mükerrer kayıt · '.self::str($b, 'note', 200)]);
        if ($decision !== 'keep') throw new RuntimeException('Karar seçin.', 422);
        $this->db->prepare('UPDATE lv_admin SET review=0,review_note=CONCAT(review_note,?) WHERE partner_id=? AND id=?')->execute([' · İncelendi, ayrı uygulama ('.self::who($a).')', $p, $d['id']]);
        $this->audit($p, $a, 'admin.review', $d['id'], 'keep');
        return ['ok' => true];
    }

    /** Erken serbest bırakma: yalnız süre dolmuşsa veya negatif test sonucuyla, hekim gerekçesiyle. */
    private function release(string $p, array $a, object $b): array
    {
        $an = $this->animal($p, $a, (string)($b->animal ?? ''));
        $kind = (string)($b->kind ?? '');
        if (!in_array($kind, ['milk', 'meat'], true)) throw new RuntimeException('Kısıt türü geçersiz.', 422);
        $wd = $this->withdrawal($p, $an['id'])[$kind];
        if (!$wd['active']) throw new RuntimeException('Aktif kısıt yok.', 409);
        $test = self::str($b, 'test', 200);
        $reason = self::str($b, 'reason', 300, true, 'Gerekçe');
        if ($test === '' && $wd['until'] !== null && $wd['until'] > self::now()) throw new RuntimeException('Süre dolmadan serbest bırakmak için kalıntı testi sonucunu yazın.', 422);
        if ($wd['unknown'] && $test === '' && empty($b->verifiedZero)) throw new RuntimeException('Süresi bilinmeyen ürün için onaylı kaynak doğrulaması veya test sonucu gerekir.', 422);
        if (!in_array($a['role'] ?? '', ['dealer', 'branch'], true) && !ClinicAccess::allowed($a, 'patients', true)) throw new RuntimeException('Serbest bırakma yetkiniz yok.', 403);
        $id = self::id();
        $this->db->prepare('INSERT INTO lv_release(partner_id,id,animal_id,kind,at,reason,test,author) VALUES (?,?,?,?,?,?,?,?)')->execute([$p, $id, $an['id'], $kind, self::now(), $reason, $test, self::who($a)]);
        $this->audit($p, $a, 'release', $an['id'], "$kind $reason $test");
        return ['ok' => true, 'withdrawal' => $this->withdrawal($p, $an['id'])];
    }

    private function lotRecall(string $p, array $a, object $b): array
    {
        if (($a['role'] ?? '') === 'staff' && !ClinicAccess::allowed($a, 'products', true)) throw new RuntimeException('Geri çağırma için stok yetkisi gerekir.', 403);
        $lot = self::str($b, 'lot', 80, true, 'Parti');
        $this->db->prepare('REPLACE INTO lv_recall(partner_id,lot_id,reason,at,author) VALUES (?,?,?,?,?)')->execute([$p, $lot, self::str($b, 'reason', 300, true, 'Geri çağırma nedeni'), self::now(), self::who($a)]);
        $this->audit($p, $a, 'lot.recall', $lot);
        return $this->recallList($p, $a, $lot);
    }

    /** Toplu işlem: aday listesi o anki hâliyle saklanır; hasta/gebe/yaş/ağırlık/arınma koşulları ayrı işaretlenir. */
    private function batchCreate(string $p, array $a, object $b): array
    {
        $farm = $this->farm($p, $a, (string)($b->farm ?? ''));
        $crit = $b->criteria ?? (object)[];
        if (!is_object($crit)) throw new RuntimeException('Seçim koşulları geçersiz.', 422);
        $sql = "SELECT id,tag,name,species,sex,birth,grp FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif'";
        $args = [$p, $farm['id']];
        if (!empty($crit->species) && isset(self::SPECIES[$crit->species])) { $sql .= ' AND species=?'; $args[] = $crit->species; }
        if (!empty($crit->group)) { $sql .= ' AND grp=?'; $args[] = (string)$crit->group; }
        if (!empty($crit->sex) && in_array($crit->sex, ['D', 'E'], true)) { $sql .= ' AND sex=?'; $args[] = $crit->sex; }
        $rows = $this->all($sql.' ORDER BY tag LIMIT 5000', $args);
        if (!$rows) throw new RuntimeException('Koşullara uyan aktif hayvan yok.', 422);
        $minAge = isset($crit->minAgeDays) && is_numeric($crit->minAgeDays) ? (int)$crit->minAgeDays : null;
        $maxAge = isset($crit->maxAgeDays) && is_numeric($crit->maxAgeDays) ? (int)$crit->maxAgeDays : null;
        $today = new \DateTimeImmutable('today', new \DateTimeZone(self::TZ));
        $snap = [];
        $ids = array_column($rows, 'id');
        $evs = $this->reproEventsMany($p, $ids); $set = $this->settings($p); $wds = $this->withdrawalMany($p, $ids);
        $openCase = [];
        foreach (array_chunk($ids, 500) as $ch) foreach ($this->all("SELECT animal_id, COUNT(*) n FROM lv_case WHERE partner_id=? AND status<>'kapandi' AND animal_id IN (".implode(',', array_fill(0, count($ch), '?')).") GROUP BY animal_id", [$p, ...$ch]) as $c) $openCase[$c['animal_id']] = (int)$c['n'];
        foreach ($rows as $r) {
            $flags = [];
            $age = $r['birth'] ? (int)$today->diff(new \DateTimeImmutable($r['birth']))->days : null;
            if ($age === null && ($minAge !== null || $maxAge !== null)) $flags[] = 'Yaşı bilinmiyor';
            elseif ($age !== null && (($minAge !== null && $age < $minAge) || ($maxAge !== null && $age > $maxAge))) $flags[] = 'Yaş sınırı dışında';
            if ($openCase[$r['id']] ?? 0) $flags[] = 'Açık vaka';
            $rs = $this->reproState($p, $r['id'], $r, false, $evs[$r['id']] ?? [], $set);
            if ($rs['pregnant'] && !empty($crit->excludePregnant)) $flags[] = 'Gebe';
            $wd = $wds[$r['id']];
            if ($wd['milk']['active'] || $wd['meat']['active']) $flags[] = 'Arınmada';
            if (!empty($crit->needsWeight)) {
                $w = $this->one("SELECT at FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='weight' AND voided=0 ORDER BY at DESC LIMIT 1", [$p, $r['id']]);
                if (!$w || $w['at'] < $today->modify('-30 days')->format('Y-m-d')) $flags[] = 'Güncel ağırlık yok';
            }
            $snap[] = ['id' => $r['id'], 'tag' => $r['tag'], 'name' => $r['name'], 'species' => $r['species'], 'sex' => $r['sex'], 'ageDays' => $age, 'group' => $r['grp'], 'flags' => $flags, 'include' => !$flags];
        }
        $id = self::id();
        $now = self::now();
        $booster = isset($b->boosterDays) && is_numeric($b->boosterDays) && (int)$b->boosterDays > 0 ? (int)$b->boosterDays : null;
        $this->db->prepare('INSERT INTO lv_batch(partner_id,id,farm_id,title,product_id,product_name,route,dose,qty_each,lot_id,criteria,snapshot,approved_by,booster_days,created_at,updated_at,catalog_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $farm['id'], self::str($b, 'title', 160, true, 'Başlık'), self::str($b, 'product', 80), self::str($b, 'productName', 200, true, 'Ürün'), self::routes($b),
                self::str($b, 'dose', 80, true, 'Doz'), max(0, min(10000, (int)($b->qtyEach ?? 1))), self::str($b, 'lot', 80), json_encode($crit, JSON_UNESCAPED_UNICODE), json_encode($snap, JSON_UNESCAPED_UNICODE), self::who($a), $booster, $now, $now, self::str($b, 'catalog', 40)]);
        $this->audit($p, $a, 'batch.create', $id, count($snap).' aday');
        return ['id' => $id, 'candidates' => count($snap), 'flagged' => count(array_filter($snap, static fn($s) => $s['flags']))];
    }

    /** Toplu uygulama: yalnız anlık listede olan hayvanlara; her hayvan ayrı işlem anahtarıyla (tekrar gönderimde ikinci stok düşmez). */
    private function batchApply(string $p, array $a, object $b): array
    {
        $bt = $this->one('SELECT * FROM lv_batch WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$bt) throw new RuntimeException('Toplu işlem bulunamadı.', 404);
        $this->farm($p, $a, $bt['farm_id']);
        if ($bt['status'] !== 'acik') throw new RuntimeException('Toplu işlem kapatılmış.', 409);
        $snap = array_column(json_decode($bt['snapshot'], true) ?: [], null, 'id');
        $items = $b->items ?? [];
        if (!is_array($items) || !$items || count($items) > 500) throw new RuntimeException('Uygulanan hayvanları seçin (en fazla 500).', 422);
        $done = []; $errors = [];
        foreach ($items as $it) {
            if (!is_object($it)) continue;
            $aid = (string)($it->animal ?? '');
            if (!isset($snap[$aid])) { $errors[] = ['animal' => $aid, 'error' => 'Bu hayvan toplu işlemin anlık listesinde yok.']; continue; }
            if ($snap[$aid]['flags'] && empty($it->confirmFlags)) { $errors[] = ['animal' => $aid, 'tag' => $snap[$aid]['tag'], 'error' => 'İşaretli hayvan: '.implode(', ', $snap[$aid]['flags']).' — ayrıca onay gerekir.']; continue; }
            $req = (object)['opKey' => $it->opKey ?? '', 'animal' => $aid, 'at' => $it->at ?? '', 'product' => $bt['product_id'], 'productName' => $bt['product_name'], 'route' => $bt['route'], 'dose' => $bt['dose'],
                'qty' => $it->qty ?? (int)$bt['qty_each'], 'lot' => $it->lot ?? $bt['lot_id'], 'skipped' => !empty($it->skipped), 'skipReason' => $it->skipReason ?? '', 'device' => $b->device ?? '',
                'milkH' => $b->milkH ?? null, 'meatH' => $b->meatH ?? null, 'wdSource' => $b->wdSource ?? '', 'wdConfirmed' => !empty($b->wdConfirmed), 'override' => ($it->override ?? '') ?: ($b->override ?? '')];
            // Türe göre arınma (katalogdan önerilip hekimce doğrulanan): sığır, koyun, keçi, manda için ayrı süreler.
            $ws = is_object($b->wdBySpecies ?? null) ? ($b->wdBySpecies->{$snap[$aid]['species']} ?? null) : null;
            if (is_object($ws)) { $req->milkH = $ws->milkH ?? null; $req->meatH = $ws->meatH ?? null; }
            $this->db->exec('SAVEPOINT lvb');
            try { $r = $this->adminRecord($p, $a, $req, $bt); $done[] = ['animal' => $aid] + $r; $this->db->exec('RELEASE SAVEPOINT lvb'); }
            catch (RuntimeException $e) { $this->db->exec('ROLLBACK TO SAVEPOINT lvb'); $errors[] = ['animal' => $aid, 'tag' => $snap[$aid]['tag'], 'error' => $e->getMessage()]; }
        }
        $this->db->prepare('UPDATE lv_batch SET updated_at=? WHERE partner_id=? AND id=?')->execute([self::now(), $p, $bt['id']]);
        return ['done' => $done, 'errors' => $errors];
    }

    private function batchClose(string $p, array $a, object $b): array
    {
        $bt = $this->one('SELECT * FROM lv_batch WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$bt) throw new RuntimeException('Toplu işlem bulunamadı.', 404);
        $this->farm($p, $a, $bt['farm_id']);
        $this->db->prepare("UPDATE lv_batch SET status='kapandi',updated_at=? WHERE partner_id=? AND id=?")->execute([self::now(), $p, $bt['id']]);
        // Rapel: yalnız fiilen uygulanan hayvanlara görev (plan) olarak açılır.
        $made = 0;
        if ($bt['booster_days']) {
            foreach ($this->all('SELECT animal_id, MAX(at) at FROM lv_admin WHERE partner_id=? AND batch_id=? AND voided=0 AND skipped=0 GROUP BY animal_id', [$p, $bt['id']]) as $r) {
                $starts = (new \DateTimeImmutable($r['at']))->modify('+'.(int)$bt['booster_days'].' days')->format('Y-m-d 09:00:00');
                $this->db->prepare("INSERT INTO lv_plan(partner_id,id,version,case_id,animal_id,product_id,product_name,route,dose,qty_each,doses,every_h,starts,note,status,approved_by,created_at,updated_at) VALUES (?,?,1,NULL,?,?,?,?,?,?,1,24,?,?,'onayli',?,?,?)")
                    ->execute([$p, self::id(), $r['animal_id'], $bt['product_id'], $bt['product_name'], $bt['route'], $bt['dose'], (int)$bt['qty_each'], $starts, 'Rapel · '.$bt['title'], self::who($a), self::now(), self::now()]);
                $made++;
            }
        }
        $this->audit($p, $a, 'batch.close', $bt['id'], $made.' rapel');
        return ['ok' => true, 'boosters' => $made];
    }

    public function insertEvent(string $p, array $a, array $an, string $kind, string $at, array $data, ?float $num, string $op, string $device): string
    {
        if ($prev = $this->one('SELECT id FROM lv_event WHERE partner_id=? AND op_key=?', [$p, $op])) return $prev['id'];
        $id = self::id();
        $this->db->prepare('INSERT INTO lv_event(partner_id,id,op_key,animal_id,farm_id,kind,at,data,num,author,device,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $op, $an['id'], $an['farm_id'], $kind, $at, json_encode($data, JSON_UNESCAPED_UNICODE), $num, self::who($a), mb_substr($device, 0, 64), self::now()]);
        return $id;
    }

    /** Sürüde toplu sünger / CIDR takma veya çıkarma: uygun olmayan hayvan atlanır ve nedeniyle listelenir. */
    private function syncBulk(string $p, array $a, object $b): array
    {
        $op = self::opKey($b);
        $kind = (string)($b->kind ?? '');
        if (!in_array($kind, ['sync_in', 'sync_out'], true)) throw new RuntimeException('Kayıt türü geçersiz.', 422);
        $ids = $b->animals ?? [];
        if (!is_array($ids) || !$ids) throw new RuntimeException('En az bir hayvan seçin.', 422);
        if (count($ids) > 1000) throw new RuntimeException('Tek seferde en fazla 1000 hayvan seçilebilir.', 422);
        $ids = array_values(array_unique(array_filter($ids, 'is_string')));
        $done = []; $skipped = [];
        foreach ($ids as $i => $id) {
            $x = clone $b;
            $x->animal = $id; $x->opKey = substr($op, 0, 40).'-'.substr(hash('sha256', $id), 0, 16);
            try {
                $r = $this->eventAdd($p, $a, $x);
                $done[] = $r['id'];
            } catch (RuntimeException $e) {
                if (!in_array($e->getCode(), [404, 409, 422], true)) throw $e;
                $t = $this->one('SELECT tag,name FROM lv_animal WHERE partner_id=? AND id=?', [$p, $id]);
                $skipped[] = ['animal' => $id, 'tag' => $t['tag'] ?? ($t['name'] ?? ''), 'reason' => $e->getMessage()];
            }
        }
        $this->audit($p, $a, 'sync.bulk', $kind, count($done).' kayıt, '.count($skipped).' atlandı');
        return ['done' => count($done), 'skipped' => $skipped];
    }

    /** Üreme, doğum, süt, tartım, meme, ayak ve diğer olaylar. */
    private function eventAdd(string $p, array $a, object $b): array
    {
        $op = self::opKey($b);
        if ($prev = $this->one('SELECT id FROM lv_event WHERE partner_id=? AND op_key=?', [$p, $op])) return ['id' => $prev['id'], 'duplicate' => true];
        $an = $this->animal($p, $a, (string)($b->animal ?? ''));
        $kind = (string)($b->kind ?? '');
        if (!in_array($kind, self::EVENT_KINDS, true)) throw new RuntimeException('Kayıt türü geçersiz.', 422);
        if ($an['status'] !== 'aktif' && !in_array($kind, ['note'], true)) throw new RuntimeException('Çıkışı yapılmış hayvana yeni olay girilemez.', 422);
        $at = self::when($b, 'at', true, 'Tarih');
        $d = []; $num = null; $extra = [];
        $female = static function () use ($an) { if ($an['sex'] !== 'D') throw new RuntimeException('Bu kayıt yalnız dişi hayvan için girilir.', 422); };
        switch ($kind) {
            case 'heat':
                $female();
                $d = ['source' => in_array($b->source ?? '', ['gozlem', 'sensor', 'pedometre'], true) ? $b->source : 'gozlem', 'signs' => self::str($b, 'signs', 300)];
                break;
            case 'insemination':
                $female();
                $d = ['method' => in_array($b->method ?? '', ['suni', 'dogal', 'et'], true) ? $b->method : 'suni', 'bull' => self::str($b, 'bull', 120, ($b->method ?? 'suni') !== 'et', 'Boğa / sperma'),
                    'straw' => self::str($b, 'straw', 80), 'tech' => self::str($b, 'tech', 120), 'protocol' => self::str($b, 'protocol', 120)];
                break;
            case 'pregcheck':
                $female();
                $res = (string)($b->result ?? '');
                if (!in_array($res, ['gebe', 'bos', 'supheli'], true)) throw new RuntimeException('Gebelik muayene sonucu seçin.', 422);
                $d = ['result' => $res, 'method' => in_array($b->method ?? '', ['rektal', 'ultrason', 'kan', 'sut'], true) ? $b->method : 'rektal', 'days' => self::num($b, 'days', 0, 320, 'Gebelik günü'),
                    'conception' => self::day($b, 'conception', false, 'Tahmini döllenme'), 'fetuses' => self::num($b, 'fetuses', 0, 6, 'Fetüs sayısı')];
                break;
            case 'calving':
                $female();
                $calves = $b->calves ?? [];
                if (!is_array($calves) || !$calves || count($calves) > 6) throw new RuntimeException('Yavru bilgisi girin (en fazla 6).', 422);
                $ease = (int)($b->ease ?? 1);
                if ($ease < 1 || $ease > 5) throw new RuntimeException('Doğum güçlüğü 1–5 arası olmalıdır.', 422);
                $made = []; $alive = 0;
                // İkiz/çoklu doğum: her yavru ayrı hayvan kimliği, ortak tek doğum olayı.
                foreach ($calves as $i => $c) {
                    if (!is_object($c)) throw new RuntimeException('Yavru bilgisi geçersiz.', 422);
                    $live = ($c->alive ?? true) !== false;
                    $sex = in_array($c->sex ?? '', ['D', 'E'], true) ? $c->sex : 'D';
                    if ($live) {
                        $alive++;
                        $calf = $this->animalSave($p, $a, (object)['farm' => $an['farm_id'], 'species' => $an['species'], 'sex' => $sex, 'birth' => substr($at, 0, 10), 'dam' => $an['id'],
                            'tag' => $c->tag ?? '', 'name' => $c->name ?? '', 'sire' => $c->sire ?? '', 'group' => $c->group ?? 'Buzağı', 'source' => 'dogum', 'breed' => $c->breed ?? $an['breed'], 'allowNoTag' => true]);
                        $made[] = ['id' => $calf['id'], 'sex' => $sex, 'alive' => true, 'weight' => self::num($c, 'weight', 0.5, 120, 'Doğum ağırlığı')];
                        if (($w = self::num($c, 'weight', 0.5, 120, 'Doğum ağırlığı')) !== null) $this->insertEvent($p, $a, ['id' => $calf['id'], 'farm_id' => $an['farm_id']], 'weight', $at, ['source' => 'tarti', 'note' => 'Doğum ağırlığı'], $w, $op.'-w'.$i, (string)($b->device ?? ''));
                    } else {
                        $made[] = ['id' => null, 'sex' => $sex, 'alive' => false, 'weight' => self::num($c, 'weight', 0.5, 120, 'Doğum ağırlığı'), 'note' => self::str($c, 'note', 200)];
                    }
                }
                $d = ['ease' => $ease, 'calves' => $made, 'alive' => $alive, 'retained' => !empty($b->retained), 'notes' => self::str($b, 'notes', 400)];
                $this->db->prepare('UPDATE lv_animal SET lactation=lactation+1,updated_at=? WHERE partner_id=? AND id=?')->execute([self::now(), $p, $an['id']]);
                $extra['calves'] = $made;
                break;
            case 'sync_in':
                $female();
                $this->one('SELECT id FROM lv_animal WHERE partner_id=? AND id=? FOR UPDATE', [$p, $an['id']]);
                if ($this->reproState($p, $an['id'], $an, true)['sync']) throw new RuntimeException('Bu hayvanda takılı sünger / CIDR zaten var; önce çıkarma kaydı girin.', 409);
                $days = self::num($b, 'days', 5, 21, 'Kalış süresi') ?? ($this->settings($p)[$an['species']]['sponge'] ?? 12);
                // Aygıt (sünger/CIDR) 'aygit' alanıyla gelir; 'device' istemci cihaz kimliğidir ve aygıt seçimini ezmemelidir.
                $ayg = (string)($b->aygit ?? $b->device ?? '');
                $d = ['device' => in_array($ayg, ['sunger', 'cidr', 'prid', 'implant', 'melatonin', 'diger'], true) ? $ayg : ($an['species'] === 'sigir' || $an['species'] === 'manda' ? 'cidr' : 'sunger'),
                    'product' => self::str($b, 'product', 160), 'lot' => self::str($b, 'lot', 60), 'days' => (int)$days, 'ecg' => !empty($b->ecg),
                    'due' => (new \DateTimeImmutable(substr($at, 0, 10)))->modify('+'.(int)$days.' days')->format('Y-m-d'), 'group' => self::str($b, 'group', 80), 'notes' => self::str($b, 'notes', 300)];
                break;
            case 'sync_out':
                $female();
                $this->one('SELECT id FROM lv_animal WHERE partner_id=? AND id=? FOR UPDATE', [$p, $an['id']]);
                $cur = $this->reproState($p, $an['id'], $an, true)['sync'];
                if (!$cur) throw new RuntimeException('Bu hayvanda takılı sünger / CIDR kaydı yok.', 409);
                if ($at < $cur['at']) throw new RuntimeException('Çıkarma tarihi takma tarihinden önce olamaz.', 422);
                $out = (string)($b->outcome ?? 'cikarildi');
                if (!in_array($out, ['cikarildi', 'dustu'], true)) throw new RuntimeException('Çıkarma sonucunu seçin.', 422);
                $d = ['outcome' => $out, 'ecgIu' => self::num($b, 'ecgIu', 0, 2000, 'eCG dozu'), 'discharge' => in_array($b->discharge ?? '', ['temiz', 'bulanik', 'irinli'], true) ? $b->discharge : null,
                    'insertedAt' => $cur['at'], 'lateDays' => $cur['due'] && substr($at, 0, 10) > $cur['due'] ? (int)(new \DateTimeImmutable($cur['due']))->diff(new \DateTimeImmutable(substr($at, 0, 10)))->days : 0, 'notes' => self::str($b, 'notes', 300)];
                break;
            case 'abort':
                $female();
                $d = ['suspected' => ($b->confirmed ?? false) !== true, 'fetusDays' => self::num($b, 'fetusDays', 0, 320, 'Fetüs yaşı'), 'notes' => self::str($b, 'notes', 400), 'sample' => !empty($b->sample)];
                break;
            case 'dryoff':
                $female();
                $d = ['product' => self::str($b, 'product', 200), 'selective' => !empty($b->selective), 'notes' => self::str($b, 'notes', 300)];
                break;
            case 'milk':
                $female();
                $num = self::num($b, 'liters', 0, 120, 'Süt miktarı');
                if ($num === null) throw new RuntimeException('Süt miktarını girin.', 422);
                $discard = !empty($b->discard);
                $wd = $this->withdrawal($p, $an['id'], $at);
                // Arınmadaki hayvanın sütü tanka katılamaz.
                if ($wd['milk']['active'] && !$discard) throw new RuntimeException('Süt arınması sürüyor'.($wd['milk']['until'] ? ' ('.substr($wd['milk']['until'], 0, 16).')' : ' (süre bilinmiyor)').'. Süt yalnız "imha / ayrı" olarak kaydedilebilir.', 409);
                $src = in_array($b->source ?? '', ['manuel', 'cihaz', 'tahmini'], true) ? $b->source : 'manuel';
                $d = ['session' => in_array($b->session ?? '', ['sabah', 'oglen', 'aksam', 'gun'], true) ? $b->session : 'gun', 'source' => $src, 'discard' => $discard,
                    'fat' => self::num($b, 'fat', 0, 15, 'Yağ'), 'protein' => self::num($b, 'protein', 0, 10, 'Protein'), 'scc' => self::num($b, 'scc', 0, 20000000, 'Somatik hücre'), 'cond' => self::num($b, 'cond', 0, 20, 'İletkenlik')];
                break;
            case 'weight':
                $num = self::num($b, 'kg', 0.5, 2500, 'Canlı ağırlık');
                if ($num === null) throw new RuntimeException('Canlı ağırlığı girin.', 422);
                $d = ['source' => in_array($b->source ?? '', ['tarti', 'serit', 'tahmini'], true) ? $b->source : 'tarti', 'device' => self::str($b, 'scale', 80), 'condition' => self::str($b, 'condition', 120)];
                // Günlük canlı ağırlık artışı: aynı gün veya ters tarihli tartımda bölme yapılmaz.
                $prevW = $this->one("SELECT at,num FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='weight' AND voided=0 AND at<? ORDER BY at DESC LIMIT 1", [$p, $an['id'], $at]);
                if ($prevW) {
                    $days = (int)(new \DateTimeImmutable(substr($prevW['at'], 0, 10)))->diff(new \DateTimeImmutable(substr($at, 0, 10)))->days;
                    $d['adg'] = $days >= 1 ? round(($num - (float)$prevW['num']) / $days, 3) : null;
                    $d['adgDays'] = $days;
                    $d['prev'] = (float)$prevW['num'];
                }
                break;
            case 'mastitis':
                $q = $b->quarters ?? null;
                if (!is_object($q)) throw new RuntimeException('Meme lobu bulgularını girin.', 422);
                $quarters = [];
                foreach (['SO' => 'Sol ön', 'SA' => 'Sol arka', 'RO' => 'Sağ ön', 'RA' => 'Sağ arka'] as $k => $label) {
                    $x = $q->$k ?? null;
                    if (!is_object($x)) continue;
                    $quarters[$k] = ['cmt' => in_array($x->cmt ?? '', ['N', 'T', '1', '2', '3'], true) ? $x->cmt : '', 'milk' => in_array($x->milk ?? '', ['normal', 'pihti', 'sulu', 'kanli', 'irin'], true) ? $x->milk : '',
                        'grade' => in_array((string)($x->grade ?? ''), ['1', '2', '3'], true) ? (string)$x->grade : '', 'blind' => !empty($x->blind)];
                }
                if (!$quarters) throw new RuntimeException('En az bir meme lobu için bulgu girin.', 422);
                $clinical = (bool)array_filter($quarters, static fn($x) => $x['grade'] !== '' || in_array($x['milk'], ['pihti', 'sulu', 'kanli', 'irin'], true));
                $d = ['quarters' => $quarters, 'clinical' => $clinical, 'scc' => self::num($b, 'scc', 0, 20000000, 'Somatik hücre'), 'culture' => self::str($b, 'culture', 200), 'notes' => self::str($b, 'notes', 400)];
                break;
            case 'hoof':
                $feet = $b->feet ?? null;
                if (!is_object($feet)) throw new RuntimeException('Ayak bulgularını girin.', 422);
                $clean = [];
                foreach (['SO', 'SA', 'RO', 'RA'] as $leg) {
                    $f = $feet->$leg ?? null;
                    if (!is_object($f)) continue;
                    $clean[$leg] = ['claw' => in_array($f->claw ?? '', ['ic', 'dis', 'ikisi', ''], true) ? ($f->claw ?? '') : '', 'lesion' => mb_substr((string)($f->lesion ?? ''), 0, 120), 'zone' => mb_substr((string)($f->zone ?? ''), 0, 20),
                        'treatment' => mb_substr((string)($f->treatment ?? ''), 0, 200), 'block' => !empty($f->block), 'bandage' => !empty($f->bandage)];
                }
                $score = self::num($b, 'score', 1, 5, 'Lokomosyon skoru');
                if (!$clean && $score === null) throw new RuntimeException('Lokomosyon skoru veya en az bir ayak bulgusu girin.', 422);
                $num = $score;
                $d = ['feet' => $clean, 'scale' => self::str($b, 'scale', 60) ?: '1–5 lokomosyon', 'recheck' => self::day($b, 'recheck', false, 'Kontrol tarihi'), 'trimmer' => self::str($b, 'trimmer', 120)];
                break;
            case 'bcs':
                $num = self::num($b, 'score', 1, 5, 'BCS');
                if ($num === null) throw new RuntimeException('BCS girin.', 422);
                $d = ['scale' => '1–5'];
                break;
            case 'colostrum':
                $d = ['liters' => self::num($b, 'liters', 0, 10, 'Kolostrum miktarı'), 'hoursAfterBirth' => self::num($b, 'hours', 0, 72, 'Doğumdan sonra saat'), 'brix' => self::num($b, 'brix', 0, 40, 'Brix'),
                    'method' => self::str($b, 'method', 40), 'navel' => !empty($b->navel), 'serumTp' => self::num($b, 'serumTp', 2, 12, 'Serum total protein')];
                break;
            case 'fresh':
                // Doğum sonrası (taze inek) kontrolü: risk puanı Sürü Zekâsı > Geçiş dönemi ekranında hesaplanır.
                $female();
                $d = ['temp' => self::num($b, 'temp', 35, 43, 'Ateş'), 'bhb' => self::num($b, 'bhb', 0, 10, 'BHB'), 'appetite' => in_array($b->appetite ?? '', ['normal', 'azalmis', 'yok'], true) ? $b->appetite : 'normal',
                    'discharge' => (int)(self::num($b, 'discharge', 0, 3, 'Akıntı skoru') ?? 0), 'milkFever' => !empty($b->milkFever), 'rp' => !empty($b->rp), 'da' => !empty($b->da), 'ketosis' => !empty($b->ketosis),
                    'rumen' => self::num($b, 'rumen', 0, 5, 'Rumen dolgunluğu'), 'notes' => self::str($b, 'notes', 300)];
                $num = self::num($b, 'bcs', 1, 5, 'BCS');
                break;
            case 'famacha':
                $num = self::num($b, 'score', 1, 5, 'FAMACHA');
                if ($num === null) throw new RuntimeException('FAMACHA skorunu girin.', 422);
                $d = ['treated' => !empty($b->treated), 'dag' => self::num($b, 'dag', 0, 5, 'Arka bölge kirlilik skoru')];
                break;
            case 'fec':
                $num = self::num($b, 'epg', 0, 200000, 'Gram dışkıda yumurta (EPG)');
                if ($num === null) throw new RuntimeException('EPG değerini girin.', 422);
                $d = ['stage' => in_array($b->stage ?? '', ['pre', 'post'], true) ? $b->stage : 'pre', 'product' => self::str($b, 'product', 160), 'group' => self::str($b, 'group', 80), 'parasite' => self::str($b, 'parasite', 80)];
                break;
            case 'shearing':
                $num = self::num($b, 'kg', 0, 30, 'Yapağı ağırlığı');
                $d = ['notes' => self::str($b, 'notes', 300)];
                break;
            case 'ram':
                $female();
                $d = ['ram' => self::str($b, 'ram', 120, true, 'Koç / teke'), 'until' => self::day($b, 'until', false, 'Katım bitişi'), 'group' => self::str($b, 'group', 80)];
                break;
            case 'weaning':
                $num = self::num($b, 'kg', 0.5, 800, 'Sütten kesim ağırlığı');
                $d = ['notes' => self::str($b, 'notes', 300)];
                break;
            case 'vaccine':
                $d = ['product' => self::str($b, 'product', 200, true, 'Aşı'), 'notes' => self::str($b, 'notes', 300)];
                break;
            case 'note': case 'move':
                $d = ['text' => self::str($b, 'text', 1000, true, 'Not')];
                break;
        }
        $id = $this->insertEvent($p, $a, $an, $kind, $at, $d, $num, $op, (string)($b->device ?? ''));
        $this->audit($p, $a, 'event.'.$kind, $id, $an['tag'] ?? '');
        return ['id' => $id] + $extra + ($kind === 'weight' ? ['adg' => $d['adg'] ?? null] : []);
    }

    private function eventVoid(string $p, array $a, object $b): array
    {
        $e = $this->one('SELECT * FROM lv_event WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$e) throw new RuntimeException('Kayıt bulunamadı.', 404);
        $this->animal($p, $a, $e['animal_id']);
        $reason = self::str($b, 'reason', 300, true, 'İptal gerekçesi');
        $this->db->prepare('UPDATE lv_event SET voided=1,void_reason=? WHERE partner_id=? AND id=?')->execute([$reason, $p, $e['id']]);
        if ($e['kind'] === 'calving') $this->db->prepare('UPDATE lv_animal SET lactation=GREATEST(0,lactation-1) WHERE partner_id=? AND id=?')->execute([$p, $e['animal_id']]);
        $this->audit($p, $a, 'event.void', $e['id'], $e['kind'].' '.$reason);
        return ['ok' => true];
    }

    /** Tank sütü çiftlik toplamıdır; hayvanlara dağıtılmaz. */
    private function tankSave(string $p, array $a, object $b): array
    {
        $farm = $this->farm($p, $a, (string)($b->farm ?? ''));
        $l = self::num($b, 'liters', 0, 1000000, 'Tank miktarı');
        if ($l === null) throw new RuntimeException('Tank miktarını girin.', 422);
        $id = self::id();
        $this->db->prepare('INSERT INTO lv_tank(partner_id,id,farm_id,day,session,liters,fat,protein,scc,source,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $farm['id'], self::day($b, 'day', true, 'Gün'), in_array($b->session ?? '', ['sabah', 'oglen', 'aksam', 'gun'], true) ? $b->session : 'gun', $l,
                self::num($b, 'fat', 0, 15, 'Yağ'), self::num($b, 'protein', 0, 10, 'Protein'), ($s = self::num($b, 'scc', 0, 20000000, 'Somatik hücre')) === null ? null : (int)$s,
                in_array($b->source ?? '', ['manuel', 'cihaz', 'mandira'], true) ? $b->source : 'manuel', self::who($a), self::now()]);
        return ['id' => $id];
    }

    private function labSave(string $p, array $a, object $b): array
    {
        $an = $this->animal($p, $a, (string)($b->animal ?? ''));
        $case = (string)($b->case ?? '');
        if ($case !== '') { $c = $this->caseRow($p, $a, $case); if ($c['animal_id'] !== $an['id']) throw new RuntimeException('Vaka bu hayvana ait değil.', 422); }
        $id = self::id();
        $this->db->prepare('INSERT INTO lv_lab(partner_id,id,animal_id,case_id,sample,test,lab,method,taken,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $an['id'], $case ?: null, self::str($b, 'sample', 40, true, 'Numune türü'), self::str($b, 'test', 80, true, 'Test'), self::str($b, 'lab', 120), self::str($b, 'method', 120),
                self::when($b, 'taken', true, 'Numune zamanı'), self::who($a), self::now()]);
        return ['id' => $id, 'sampleId' => strtoupper(substr($id, 0, 10))];
    }

    /**
     * Laboratuvar sonucu: küpe, birim veya tarih uyuşmazlığı varsa sonuç dosyaya sessizce işlenmez, karantinaya alınır.
     */
    private function labResult(string $p, array $a, object $b): array
    {
        $l = $this->one('SELECT * FROM lv_lab WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$l) throw new RuntimeException('Numune bulunamadı.', 404);
        $an = $this->animal($p, $a, $l['animal_id']);
        $items = $b->items ?? [];
        if (!is_array($items) || !$items || count($items) > 80) throw new RuntimeException('Sonuç satırlarını girin.', 422);
        $rows = [];
        foreach ($items as $it) {
            if (!is_object($it)) continue;
            $rows[] = ['name' => self::str($it, 'name', 80, true, 'Parametre'), 'value' => self::str($it, 'value', 60, true, 'Değer'), 'unit' => self::str($it, 'unit', 30), 'ref' => self::str($it, 'ref', 60), 'flag' => self::str($it, 'flag', 10)];
        }
        $problems = [];
        $tag = strtoupper(preg_replace('/\s+/u', '', (string)($b->reportedTag ?? '')) ?? '');
        if ($tag !== '' && $tag !== (string)$an['tag'] && $tag !== (string)$an['rfid']) {
            $old = $this->one('SELECT 1 FROM lv_tag_history WHERE partner_id=? AND animal_id=? AND old_value=?', [$p, $an['id'], $tag]);
            if (!$old) $problems[] = 'Rapordaki küpe ('.$tag.') bu hayvanla eşleşmiyor';
        }
        $reportedTaken = (string)($b->reportedTaken ?? '');
        if ($reportedTaken !== '' && substr($reportedTaken, 0, 10) !== substr($l['taken'], 0, 10)) $problems[] = 'Rapordaki numune tarihi kayıttan farklı';
        foreach ($rows as $r) if ($r['unit'] === '' && is_numeric(str_replace(',', '.', $r['value']))) { $problems[] = $r['name'].' biriminde eksik'; break; }
        $status = $problems ? 'karantina' : 'dogrulandi';
        if ($problems && !empty($b->confirm) && ($a['role'] ?? '') !== 'staff') { $status = 'dogrulandi'; $problems[] = 'Yetkili onayıyla kabul edildi ('.self::who($a).')'; }
        $this->db->prepare('UPDATE lv_lab SET status=?,result=?,received_at=?,quarantine_reason=? WHERE partner_id=? AND id=?')
            ->execute([$status, json_encode(['items' => $rows, 'file' => self::str($b, 'file', 200), 'reportedTag' => $tag], JSON_UNESCAPED_UNICODE), self::now(), implode('; ', $problems), $p, $l['id']]);
        $this->audit($p, $a, 'lab.result', $l['id'], $status);
        return ['status' => $status, 'problems' => $problems];
    }

    private function visitSave(string $p, array $a, object $b): array
    {
        $farm = $this->farm($p, $a, (string)($b->farm ?? ''));
        $id = (string)($b->id ?? '');
        $now = self::now();
        $tm = (string)($b->time ?? '');
        if ($tm !== '' && !preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $tm)) throw new RuntimeException('Saat geçersiz.', 422);
        $status = in_array($b->status ?? '', ['planli', 'yolda', 'tamam', 'iptal'], true) ? $b->status : 'planli';
        $vals = [$farm['id'], self::day($b, 'day', true, 'Gün'), $tm, self::str($b, 'vet', 120) ?: self::who($a), self::str($b, 'purpose', 300), $status, self::str($b, 'summary', 4000)];
        if ($id === '') {
            $id = self::id();
            $this->db->prepare('INSERT INTO lv_visit(partner_id,id,farm_id,day,tm,vet,purpose,status,summary,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$p, $id, ...$vals, $now, $now]);
        } else {
            if (!$this->one('SELECT 1 FROM lv_visit WHERE partner_id=? AND id=?', [$p, $id])) throw new RuntimeException('Ziyaret bulunamadı.', 404);
            $this->db->prepare('UPDATE lv_visit SET farm_id=?,day=?,tm=?,vet=?,purpose=?,status=?,summary=?,updated_at=? WHERE partner_id=? AND id=?')->execute([...$vals, $now, $p, $id]);
        }
        return ['id' => $id];
    }

    private function settingsSave(string $p, array $a, object $b): array
    {
        if (!in_array($a['role'] ?? '', ['dealer', 'branch'], true)) throw new RuntimeException('Bu ayarları yalnız yönetici değiştirir.', 403);
        $s = $this->settings($p);
        $in = $b->settings ?? null;
        if (!is_object($in)) throw new RuntimeException('Ayarlar geçersiz.', 422);
        $lim = ['gestation' => [100, 400], 'cycle' => [10, 40], 'dryOff' => [0, 120], 'pregCheck' => [20, 120], 'vwp' => [0, 150], 'sponge' => [5, 21]];
        foreach (self::SPECIES as $sp => $_) {
            $x = $in->$sp ?? null;
            if (!is_object($x)) continue;
            foreach ($lim as $k => [$lo, $hi]) if (isset($x->$k)) {
                $v = (int)$x->$k;
                if ($v < $lo || $v > $hi) throw new RuntimeException(self::SPECIES[$sp].' '.$k.' '.$lo.'–'.$hi.' gün olmalıdır.', 422);
                $s[$sp][$k] = $v;
            }
        }
        $this->patchSettings($p, static fn(array $keep) => array_replace($keep, $s));
        $this->audit($p, $a, 'settings.save', '', 'tür ayarları');
        return ['settings' => $s];
    }

    /**
     * Demo açılışında örnek sürü (kurgusal): iki işletme, sığır/manda/koyun/keçi, vaka-muayene-tedavi, arınma, üreme, doğum, süt, tartım.
     * İşletme kimlikleri ayarlarda "demoFarms" olarak tutulur; üst pakete geçişte bu işletmeler ve bağlı tüm kayıtlar silinir. Stok hareketi oluşturmaz.
     */
    public function seedDemo(string $p, string $branch, int $now): bool
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $p)) return false;
        $this->ensure();
        $raw = $this->one('SELECT data FROM lv_settings WHERE partner_id=?', [$p]);
        $set = $raw ? (json_decode($raw['data'], true) ?: []) : [];
        if (!empty($set['demoFarms'])) return false;
        $a = ['partner_id' => $p, 'role' => 'dealer', 'name' => 'Örnek veri'];
        $tz = new \DateTimeZone(self::TZ);
        $at = static fn(string $m) => (new \DateTimeImmutable('@'.$now))->setTimezone($tz)->modify($m)->format('Y-m-d H:i:s');
        $d = static fn(string $m) => substr($at($m), 0, 10);
        $k = static fn() => 'demo'.bin2hex(random_bytes(8));
        $P = fn(array $b) => $this->post($a, json_decode(json_encode($b)));
        $f1 = $P(['op' => 'farm.save', 'branch' => $branch, 'name' => 'Örnek Yayla Süt Çiftliği', 'kind' => 'sut', 'ownerName' => 'Örnek Yetiştirici', 'phone' => '', 'address' => 'Örnek köy (kurgusal)', 'notes' => 'Örnek veri: ücretli pakete geçişte silinir.'])['id'];
        $f2 = $P(['op' => 'farm.save', 'branch' => $branch, 'name' => 'Örnek Kekik Ağılı', 'kind' => 'koyun', 'ownerName' => 'Örnek Çoban', 'phone' => '', 'address' => 'Örnek mera (kurgusal)', 'notes' => 'Örnek veri: ücretli pakete geçişte silinir.'])['id'];
        $this->patchSettings($p, static fn(array $keep) => ['demoFarms' => [$f1, $f2]] + $keep);
        $tag = static fn(int $n) => sprintf('TR9900000%05d', $n);
        $cows = [];
        $names = ['Sarıkız', 'Benekli', 'Karagöz', 'Papatya', 'Menekşe', 'Ala', 'Yıldız', 'Nazlı', 'Sultan', 'Gülizar', 'Duman', 'Pamuk'];
        foreach ($names as $i => $n) $cows[] = $P(['op' => 'animal.save', 'farm' => $f1, 'species' => 'sigir', 'sex' => 'D', 'tag' => $tag(100 + $i), 'name' => $n, 'breed' => $i % 3 ? 'Holstein' : 'Simental', 'birth' => $d('-'.(3 + $i % 4).' years -'.($i * 17).' days'), 'group' => $i < 8 ? 'Sağmal' : 'Kuru / gebe düve'])['id'];
        $buf = $P(['op' => 'animal.save', 'farm' => $f1, 'species' => 'manda', 'sex' => 'D', 'tag' => $tag(140), 'name' => 'Kara Manda', 'breed' => 'Anadolu mandası', 'birth' => $d('-6 years'), 'group' => 'Sağmal'])['id'];
        $bull = $P(['op' => 'animal.save', 'farm' => $f1, 'species' => 'sigir', 'sex' => 'E', 'tag' => $tag(150), 'name' => 'Besi-1', 'breed' => 'Angus melezi', 'birth' => $d('-14 months'), 'group' => 'Besi', 'source' => 'satinalma', 'sourceFarm' => 'Örnek pazar', 'arrived' => $d('-90 days')])['id'];
        $sheep = [];
        for ($i = 0; $i < 10; $i++) $sheep[] = $P(['op' => 'animal.save', 'farm' => $f2, 'species' => $i < 7 ? 'koyun' : 'keci', 'sex' => $i === 9 ? 'E' : 'D', 'tag' => $tag(200 + $i), 'breed' => $i < 7 ? 'Merinos' : 'Saanen', 'birth' => $d('-'.(2 + $i % 3).' years'), 'group' => $i < 7 ? 'Koyun sürüsü' : 'Keçi sürüsü'])['id'];
        // Üreme: doğum → tohumlama → gebelik; bazıları tohumlandı (gebelik kontrolü yaklaşıyor), biri doğuma yakın.
        foreach ($cows as $i => $c) {
            if ($i >= 8) { // gebe düveler / kuru inekler
                $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'insemination', 'at' => $at('-'.(250 + $i * 3).' days 10:00'), 'bull' => 'Örnek boğa (kurgusal)', 'straw' => 'ÖRN-'.$i]);
                $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'pregcheck', 'at' => $at('-'.(210 + $i * 3).' days 10:00'), 'result' => 'gebe', 'method' => 'ultrason']);
                if ($i >= 10) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'dryoff', 'at' => $at('-'.(30 + $i).' days 09:00'), 'product' => 'Kuruya çıkış (örnek)', 'selective' => true]);
                continue;
            }
            $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'calving', 'at' => $at('-'.(40 + $i * 18).' days 05:30'), 'ease' => 1 + $i % 2, 'calves' => [['sex' => $i % 2 ? 'E' : 'D', 'weight' => 36 + $i, 'group' => 'Buzağı']]]);
            if ($i % 3 !== 0) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'insemination', 'at' => $at('-'.max(5, $i * 12 - 10).' days 09:00'), 'bull' => 'Örnek boğa (kurgusal)', 'straw' => 'ÖRN-'.(20 + $i), 'tech' => 'Örnek tohumlayıcı']);
            if ($i % 4 === 1 && $i > 1) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'pregcheck', 'at' => $at('-2 days 11:00'), 'result' => 'gebe', 'method' => 'rektal']);
            for ($day = 6; $day >= 1; $day--) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'milk', 'at' => $at("-$day days 07:00"), 'liters' => round(18 + $i * 1.7 - $day * 0.3, 1), 'source' => $i % 2 ? 'cihaz' : 'manuel', 'session' => 'gun']);
        }
        // Vaka + muayene + tedavi planı + uygulama (arınma süresi hekim kaynağıyla; örnek değerler).
        $case = $P(['op' => 'case.open', 'animal' => $cows[2], 'complaint' => 'Sağ arka lobda pıhtılı süt, hafif şişlik', 'sys' => 'meme', 'triage' => 'oncelikli', 'dxPre' => 'Klinik mastitis (hafif)', 'quarter' => 'RA', 'opened' => $at('-1 days 08:00')])['id'];
        $P(['op' => 'exam.save', 'animal' => $cows[2], 'case' => $case, 'at' => $at('-1 days 08:15'), 'temp' => 39.4, 'pulse' => 78, 'resp' => 32, 'rumen' => 2, 'bcs' => 3, 'appetite' => 'azalmış', 'findings' => ['meme' => 'RA lobda pıhtı, CMT 2', 'anamnez' => 'Sabah sağımında fark edildi']]);
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $cows[2], 'kind' => 'mastitis', 'at' => $at('-1 days 08:20'), 'quarters' => ['RA' => ['cmt' => '2', 'milk' => 'pihti', 'grade' => '1'], 'SO' => ['cmt' => 'N'], 'SA' => ['cmt' => 'T'], 'RO' => ['cmt' => 'N']]]);
        $plan = $P(['op' => 'plan.save', 'animal' => $cows[2], 'case' => $case, 'productName' => 'Sefapirin intramammer (örnek)', 'route' => 'IMM', 'dose' => '1 enjektör / lob', 'qtyEach' => 0, 'doses' => 3, 'everyH' => 24, 'starts' => $at('-1 days 09:00')])['id'];
        $P(['op' => 'admin.record', 'opKey' => $k(), 'animal' => $cows[2], 'plan' => $plan, 'qty' => 0, 'at' => $at('-1 days 09:05'), 'site' => 'Sağ arka lob', 'milkH' => 96, 'meatH' => 7 * 24, 'wdSource' => 'Örnek değer – gerçek kullanımda prospektüse göre girilir']);
        $c2 = $P(['op' => 'case.open', 'animal' => $cows[5], 'complaint' => 'Sol arka ayakta topallık', 'sys' => 'ayak', 'dxPre' => 'Taban ülseri şüphesi', 'opened' => $at('-3 days 10:00')])['id'];
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $cows[5], 'kind' => 'hoof', 'at' => $at('-3 days 10:30'), 'score' => 3, 'feet' => ['SA' => ['claw' => 'dis', 'lesion' => 'Taban ülseri', 'zone' => '4', 'treatment' => 'Tıraş + blok', 'block' => true]], 'recheck' => $d('+7 days')]);
        $P(['op' => 'admin.record', 'opKey' => $k(), 'animal' => $cows[5], 'case' => $c2, 'productName' => 'Meloksikam (örnek)', 'route' => 'IM', 'dose' => '1 mL / 45 kg', 'qty' => 0, 'at' => $at('-3 days 10:40')]);
        $P(['op' => 'case.open', 'animal' => $cows[7], 'complaint' => 'Doğum sonrası iştahsızlık, süt düşüşü', 'sys' => 'metabolik', 'dxPre' => 'Subklinik ketozis şüphesi', 'opened' => $at('-2 days 07:30')]);
        $lab = $P(['op' => 'lab.save', 'animal' => $cows[7], 'sample' => 'Kan', 'test' => 'BHBA', 'taken' => $at('-2 days 07:45')])['id'];
        $P(['op' => 'lab.result', 'id' => $lab, 'items' => [['name' => 'BHBA', 'value' => '1.6', 'unit' => 'mmol/L', 'ref' => '< 1.2', 'flag' => 'Y']]]);
        $P(['op' => 'lab.save', 'animal' => $cows[2], 'sample' => 'Süt', 'test' => 'Kültür + antibiyogram', 'taken' => $at('-1 days 08:25'), 'lab' => 'Örnek laboratuvar']);
        // Besi tartımı (günlük canlı ağırlık artışı) ve koyun-keçi toplu aşı.
        foreach ([[90, 312], [60, 348], [30, 379], [1, 410]] as [$ago, $kg]) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $bull, 'kind' => 'weight', 'at' => $at("-$ago days 08:00"), 'kg' => $kg, 'source' => 'tarti']);
        $batch = $P(['op' => 'batch.create', 'farm' => $f2, 'title' => 'Koyun-keçi çiçek aşısı (örnek)', 'productName' => 'Koyun-keçi aşısı (örnek)', 'route' => 'SC', 'dose' => '1 mL', 'qtyEach' => 0, 'criteria' => ['excludePregnant' => true], 'boosterDays' => 0]);
        $items = [];
        foreach (array_slice($sheep, 0, 8) as $s) $items[] = ['animal' => $s, 'opKey' => $k(), 'at' => $at('-5 days 09:00'), 'qty' => 0];
        $P(['op' => 'batch.apply', 'id' => $batch['id'], 'items' => $items, 'milkH' => 0, 'meatH' => 21 * 24, 'wdSource' => 'Örnek değer – gerçek kullanımda prospektüse göre girilir']);
        $twinDam = $sheep[1];
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $twinDam, 'kind' => 'calving', 'at' => $at('-12 days 04:00'), 'ease' => 1, 'calves' => [['sex' => 'D', 'weight' => 3.8, 'group' => 'Kuzu'], ['sex' => 'E', 'weight' => 4.1, 'group' => 'Kuzu']]]);
        // Senkronizasyon: koyunlarda toplu sünger (biri gecikmiş, biri çıkarılmış → kızgınlık bekleniyor), keçide sünger.
        $P(['op' => 'sync.bulk', 'opKey' => $k(), 'kind' => 'sync_in', 'animals' => [$sheep[2], $sheep[3], $sheep[4]], 'at' => $at('-10 days 17:00'), 'device' => 'sunger', 'product' => 'Progestagen sünger (örnek)', 'days' => 12, 'ecg' => true, 'group' => 'Koç katımı (örnek)']);
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $sheep[5], 'kind' => 'sync_in', 'at' => $at('-13 days 17:00'), 'device' => 'sunger', 'product' => 'Progestagen sünger (örnek)', 'days' => 12, 'ecg' => true]);
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $sheep[6], 'kind' => 'sync_in', 'at' => $at('-13 days 17:00'), 'device' => 'sunger', 'product' => 'Progestagen sünger (örnek)', 'days' => 12, 'ecg' => true]);
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $sheep[6], 'kind' => 'sync_out', 'at' => $at('-1 days 17:00'), 'outcome' => 'cikarildi', 'ecgIu' => 400, 'discharge' => 'temiz']);
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $sheep[7], 'kind' => 'sync_in', 'at' => $at('-3 days 18:00'), 'device' => 'sunger', 'product' => 'Progestagen sünger (örnek)', 'days' => 11]);
        foreach ([[7, 1180], [6, 1210], [5, 1195], [4, 1230], [3, 1240], [2, 1225], [1, 1250]] as [$ago, $l]) $P(['op' => 'tank.save', 'farm' => $f1, 'day' => $d("-$ago days"), 'session' => 'gun', 'liters' => $l, 'source' => 'mandira', 'scc' => 180000 + $ago * 4000]);
        $P(['op' => 'visit.save', 'farm' => $f1, 'day' => $d('+0 days'), 'time' => '09:30', 'purpose' => 'Gebelik muayeneleri ve mastitis kontrolü', 'status' => 'planli']);
        $P(['op' => 'visit.save', 'farm' => $f2, 'day' => $d('+3 days'), 'time' => '14:00', 'purpose' => 'Kuzu kontrolü ve parazit uygulaması', 'status' => 'planli']);
        try { (new LivestockHerd($this->db, $this))->seedDemo($p, $f1, $f2, $cows, $sheep, $P, $at, $d, $k); } catch (\Throwable $e) { error_log('Sürü zekâsı örnek verisi: '.$e->getMessage()); }
        return true;
    }

    /** Demoda büyükbaş örnek sürüsü eklenmez; önceki sürümden kalan örnek işletmeler büyükbaş alanı açılınca silinir. */
    public function ensureDemo(string $p, string $branch, int $now): void
    {
        $raw = $this->one('SELECT data FROM lv_settings WHERE partner_id=?', [$p]);
        $set = $raw ? (json_decode($raw['data'], true) ?: []) : [];
        if (!empty($set['demoFarms']) && !$this->db->inTransaction()) $this->clearDemo($p);
    }

    /** Üst pakete geçişte / demo bitiminde: örnek işletmeler ve onlara bağlı bütün büyükbaş kayıtları silinir. */
    public function clearDemo(string $p): int
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $p)) return 0;
        try { $raw = $this->one('SELECT data FROM lv_settings WHERE partner_id=?', [$p]); } catch (\PDOException) { return 0; }
        $set = $raw ? (json_decode($raw['data'], true) ?: []) : [];
        $farms = array_values(array_filter((array)($set['demoFarms'] ?? []), static fn($x) => is_string($x) && preg_match('/\A[a-f0-9]{24}\z/', $x)));
        if (!$farms) return 0;
        $in = implode(',', array_fill(0, count($farms), '?'));
        $ids = array_column($this->all("SELECT id FROM lv_animal WHERE partner_id=? AND farm_id IN ($in)", [$p, ...$farms]), 'id');
        $n = count($ids);
        foreach (array_chunk($ids, 500) as $chunk) {
            $ia = implode(',', array_fill(0, count($chunk), '?'));
            foreach (['lv_tag_history', 'lv_case', 'lv_exam', 'lv_plan', 'lv_admin', 'lv_release', 'lv_event', 'lv_lab'] as $t) $this->db->prepare("DELETE FROM $t WHERE partner_id=? AND animal_id IN ($ia)")->execute([$p, ...$chunk]);
        }
        LivestockHerd::clearFarms($this->db, $p, $farms);
        LivestockFarm::clearFarms($this->db, $p, $farms);
        LivestockFeed::clearFarms($this->db, $p, $farms);
        LivestockRecords::clearFarms($this->db, $p, $farms);
        LivestockRoute::clearFarms($this->db, $p, $farms);
        foreach (['lv_animal', 'lv_batch', 'lv_tank', 'lv_visit'] as $t) $this->db->prepare("DELETE FROM $t WHERE partner_id=? AND farm_id IN ($in)")->execute([$p, ...$farms]);
        $this->db->prepare("DELETE FROM lv_farm WHERE partner_id=? AND id IN ($in)")->execute([$p, ...$farms]);
        $this->patchSettings($p, static function (array $keep): array { unset($keep['demoFarms']); $keep['demoCleared'] = true; return $keep; });
        return $n;
    }

    /** Bayi tümüyle silinirken çağrılır. */
    public function purge(string $p): void
    {
        $this->ensure();
        foreach (['lv_farm', 'lv_animal', 'lv_tag_history', 'lv_case', 'lv_exam', 'lv_rule', 'lv_plan', 'lv_admin', 'lv_release', 'lv_batch', 'lv_event', 'lv_tank', 'lv_lab', 'lv_visit', 'lv_recall', 'lv_audit', 'lv_settings'] as $t) {
            if ($t === 'lv_farm') { LivestockHerd::purge($this->db, $p); LivestockFarm::purge($this->db, $p); LivestockFeed::purge($this->db, $p); LivestockRecords::purge($this->db, $p); LivestockRoute::purge($this->db, $p); }
            $this->db->prepare("DELETE FROM $t WHERE partner_id=?")->execute([$p]);
        }
    }
}
