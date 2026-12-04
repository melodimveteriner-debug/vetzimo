<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Ruhsatlı veteriner ilaç kataloğu (T.C. Tarım ve Orman Bakanlığı listesi + Ürün Özellikleri Özetleri).
 * Ortak, salt okunur veridir: bayiye ait değildir, kişisel veri içermez. Kaynak dosya database/vet-drug-catalog.json.gz,
 * tools/vet-ilac-katalog.py ile üretilir. Sürüm değişince tablo bir kez (kilit altında) yeniden yüklenir.
 * Otomatik okunan sayılar (arınma, doz, konsantrasyon) yalnız öneridir; ekranda özgün prospektüs metniyle gösterilir.
 */
final class VetDrugCatalog
{
    public const SOURCE_URL = 'https://hbs.tarbil.gov.tr/Receipt/SearchProduct';
    private static bool $ready = false;
    private string $file;

    public function __construct(private readonly PDO $db, ?string $file = null)
    {
        $this->file = $file ?? dirname(__DIR__).'/database/vet-drug-catalog.json.gz';
    }

    public static function norm(string $s): string
    {
        $s = strtr($s, ['İ' => 'i', 'I' => 'ı', 'Ç' => 'ç', 'Ğ' => 'ğ', 'Ö' => 'ö', 'Ş' => 'ş', 'Ü' => 'ü']);
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'â' => 'a', 'î' => 'i', 'û' => 'u', 'é' => 'e']);
        $s = preg_replace('/[^a-z0-9%]+/u', ' ', $s) ?? '';
        return trim(preg_replace('/\s+/', ' ', $s) ?? '');
    }

    public function ensure(): void
    {
        if (self::$ready) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->db->exec("CREATE TABLE IF NOT EXISTS vet_drug (
            id VARCHAR(40) NOT NULL PRIMARY KEY, name VARCHAR(200) NOT NULL, name_norm VARCHAR(200) NOT NULL, actives VARCHAR(600) NOT NULL DEFAULT '',
            actives_norm VARCHAR(600) NOT NULL DEFAULT '', form VARCHAR(160) NOT NULL DEFAULT '', routes VARCHAR(200) NOT NULL DEFAULT '', species VARCHAR(200) NOT NULL DEFAULT '',
            grp VARCHAR(200) NOT NULL DEFAULT '', atc VARCHAR(24) NOT NULL DEFAULT '', holder VARCHAR(240) NOT NULL DEFAULT '', spc TINYINT(1) NOT NULL DEFAULT 0,
            summary TEXT NULL, data MEDIUMBLOB NULL, KEY vet_drug_name(name_norm(40))) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS vet_drug_meta (k VARCHAR(40) NOT NULL PRIMARY KEY, v VARCHAR(200) NOT NULL) $t");
        $this->load();
        self::$ready = true;
    }

    /** Dosyadaki sürüm tablodakinden farklıysa yükler. Eşzamanlı isteklerde yalnız biri yükler, diğerleri bekler. */
    private function load(): void
    {
        if (!is_file($this->file)) return;
        $stamp = (string)filemtime($this->file).':'.filesize($this->file);
        $cur = $this->db->query("SELECT v FROM vet_drug_meta WHERE k='file'")->fetchColumn();
        if ($cur === $stamp) return;
        if (!(int)$this->db->query("SELECT GET_LOCK('vetzimo_vet_drug',60)")->fetchColumn()) throw new RuntimeException('İlaç kataloğu güncelleniyor, birazdan tekrar deneyin.', 503);
        try {
            $cur = $this->db->query("SELECT v FROM vet_drug_meta WHERE k='file'")->fetchColumn();
            if ($cur === $stamp) return;
            $raw = gzdecode((string)file_get_contents($this->file));
            $data = $raw === false ? null : json_decode($raw, true);
            if (!is_array($data) || !is_array($data['items'] ?? null)) throw new RuntimeException('İlaç kataloğu dosyası okunamadı.', 500);
            $ver = (string)($data['version'] ?? '');
            $have = $this->db->query("SELECT v FROM vet_drug_meta WHERE k='version'")->fetchColumn();
            if ($have !== $ver) {
                $own = !$this->db->inTransaction();
                if ($own) $this->db->beginTransaction();
                try {
                    $this->db->exec('DELETE FROM vet_drug');
                    $ins = $this->db->prepare('INSERT IGNORE INTO vet_drug(id,name,name_norm,actives,actives_norm,form,routes,species,grp,atc,holder,spc,summary,data) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                    foreach ($data['items'] as $it) {
                        $sum = ['wd' => $it['wd'] ?? null, 'pack' => $it['pack'] ?? [], 'comp' => $it['comp'] ?? null];
                        $ins->execute([mb_substr((string)$it['id'], 0, 40), mb_substr((string)$it['name'], 0, 200), mb_substr(self::norm((string)$it['name']), 0, 200),
                            mb_substr((string)($it['actives'] ?? ''), 0, 600), mb_substr(self::norm((string)($it['actives'] ?? '')), 0, 600), mb_substr((string)($it['form'] ?? ''), 0, 160),
                            mb_substr(implode(',', $it['routes'] ?? []), 0, 200), mb_substr(implode(',', $it['sp'] ?? []), 0, 200), mb_substr((string)($it['group'] ?? ''), 0, 200),
                            mb_substr((string)($it['atc'] ?? ''), 0, 24), mb_substr((string)($it['holder'] ?? ''), 0, 240), !empty($it['spc']) ? 1 : 0,
                            json_encode($sum, JSON_UNESCAPED_UNICODE), gzcompress(json_encode($it, JSON_UNESCAPED_UNICODE), 6)]);
                    }
                    $this->db->prepare("REPLACE INTO vet_drug_meta(k,v) VALUES ('version',?),('source',?),('count',?)")
                        ->execute([$ver, mb_substr((string)($data['source'] ?? ''), 0, 200), (string)count($data['items'])]);
                    if ($own) $this->db->commit();
                } catch (\Throwable $e) {
                    if ($own && $this->db->inTransaction()) $this->db->rollBack();
                    throw $e;
                }
            }
            $this->db->prepare("REPLACE INTO vet_drug_meta(k,v) VALUES ('file',?)")->execute([$stamp]);
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('vetzimo_vet_drug')");
        }
    }

    public function info(): array
    {
        $this->ensure();
        $m = array_column($this->db->query('SELECT k,v FROM vet_drug_meta')->fetchAll(PDO::FETCH_ASSOC), 'v', 'k');
        $spc = (int)$this->db->query('SELECT COUNT(*) FROM vet_drug WHERE spc=1')->fetchColumn();
        return ['version' => $m['version'] ?? '', 'count' => (int)($m['count'] ?? 0), 'withSpc' => $spc, 'source' => $m['source'] ?? '', 'sourceUrl' => self::SOURCE_URL];
    }

    /** Ad, etken madde veya ATCvet ile arama. Tür verilirse o türe ruhsatlı ürünler önce gelir (diğerleri ayrıca işaretlenir). */
    public function search(string $q, string $species = '', int $limit = 30): array
    {
        $this->ensure();
        $n = self::norm($q);
        $limit = max(1, min(60, $limit));
        $args = [];
        $where = '1=1';
        if ($n !== '') {
            foreach (array_slice(explode(' ', $n), 0, 5) as $w) {
                $where .= ' AND (name_norm LIKE ? OR actives_norm LIKE ? OR atc LIKE ?)';
                array_push($args, '%'.$w.'%', '%'.$w.'%', strtoupper($w).'%');
            }
        }
        $sp = preg_match('/^[a-z]{2,10}$/', $species) ? $species : '';
        $order = 'CASE WHEN name_norm LIKE ? THEN 0 ELSE 1 END, '.($sp !== '' ? 'CASE WHEN FIND_IN_SET(?,species) THEN 0 ELSE 1 END, ' : '').'spc DESC, name';
        $oargs = [$n.'%'];
        if ($sp !== '') $oargs[] = $sp;
        $st = $this->db->prepare("SELECT id,name,actives,form,routes,species,holder,spc,atc,grp,summary FROM vet_drug WHERE $where ORDER BY $order LIMIT $limit");
        $st->execute([...$args, ...$oargs]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sum = json_decode((string)$r['summary'], true) ?: [];
            $spl = $r['species'] === '' ? [] : explode(',', $r['species']);
            $out[] = ['id' => $r['id'], 'name' => $r['name'], 'actives' => $r['actives'], 'form' => $r['form'], 'routes' => $r['routes'] === '' ? [] : explode(',', $r['routes']),
                'species' => $spl, 'forSpecies' => $sp === '' || in_array($sp, $spl, true), 'holder' => $r['holder'], 'spc' => (bool)$r['spc'], 'atc' => $r['atc'], 'group' => $r['grp'],
                'wd' => $sp !== '' ? ($sum['wd'][$sp] ?? null) : ($sum['wd'] ?? null), 'pack' => $sum['pack'] ?? []];
        }
        return ['drugs' => $out, 'info' => ['sourceUrl' => self::SOURCE_URL]];
    }

    public function get(string $id): array
    {
        $this->ensure();
        $st = $this->db->prepare('SELECT data FROM vet_drug WHERE id=?');
        $st->execute([$id]);
        $blob = $st->fetchColumn();
        if ($blob === false || $blob === null) throw new RuntimeException('İlaç katalogda bulunamadı.', 404);
        $it = json_decode((string)gzuncompress((string)$blob), true);
        if (!is_array($it)) throw new RuntimeException('İlaç kaydı okunamadı.', 500);
        $it['sourceUrl'] = self::SOURCE_URL;
        return $it;
    }

    /** Sunucu kuralları için: türe göre "sağmalda kullanılmaz / gebede kullanılmaz" işaretleri. */
    public function flags(string $id, string $species): array
    {
        $this->ensure();
        $st = $this->db->prepare('SELECT name,species,summary FROM vet_drug WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return [];
        $sum = json_decode((string)$r['summary'], true) ?: [];
        $w = $sum['wd'][$species] ?? [];
        $sp = $r['species'] === '' ? [] : explode(',', $r['species']);
        return ['name' => $r['name'], 'licensed' => !$sp || in_array($species, $sp, true), 'milkBanned' => !empty($w['milkBanned']), 'pregnantBanned' => !empty($w['pregnantBanned']), 'foodBanned' => !empty($w['foodBanned']),
            'milk' => $w['milk'] ?? null, 'meat' => $w['meat'] ?? null];
    }
}
