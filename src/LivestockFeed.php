<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Büyükbaş / küçükbaş 2. aşama: yem kütüphanesi, en düşük maliyetli rasyon (doğrusal programlama), yem deposu ve otomatik
 * günlük düşüm, çiftlik gelir-gideri (klinik muhasebesinden ayrı), ziyaret fişinden klinik carisine satış ve sürü grafikleri.
 *
 * Rasyon hesabı yardımcıdır: NRC (2001, 2007) yaklaşımına dayalı yaklaşık ihtiyaçlarla çalışır. Ekranda ve çıktıda
 * "son karar hekim / zooteknist" uyarısı her zaman görünür; hedefler elle değiştirilebilir.
 */
final class LivestockFeed
{
    /** Standart yem kütüphanesi (kuru madde bazında). dm %, nel Mcal/kg KM, cp/ndf/ca/p % KM, forage: kaba yem mi. Yaklaşık değerlerdir. */
    public const FEEDS = [
        'misir_silaj' => ['Mısır silajı', 'kaba', 33, 1.45, 8.0, 45, 0.25, 0.22, 1, 45],
        'yonca_kuru' => ['Yonca kuru otu', 'kaba', 89, 1.30, 18.0, 42, 1.40, 0.26, 1, 12],
        'yonca_haylaj' => ['Yonca haylajı', 'kaba', 45, 1.30, 19.0, 44, 1.40, 0.30, 1, 20],
        'cayir_kuru' => ['Çayır kuru otu', 'kaba', 88, 1.10, 10.0, 60, 0.50, 0.22, 1, 12],
        'fig_arpa' => ['Fiğ-arpa kuru otu', 'kaba', 88, 1.20, 13.0, 52, 0.70, 0.25, 1, 12],
        'bugday_saman' => ['Buğday samanı', 'kaba', 90, 0.90, 3.5, 75, 0.20, 0.06, 1, 6],
        'arpa_saman' => ['Arpa samanı', 'kaba', 90, 0.95, 4.0, 72, 0.30, 0.07, 1, 6],
        'pancar_posa' => ['Şeker pancarı posası (yaş)', 'yan', 22, 1.70, 9.5, 45, 0.90, 0.09, 0, 25],
        'arpa' => ['Arpa (ezme)', 'kesif', 88, 1.95, 12.5, 20, 0.06, 0.39, 0, 6],
        'misir' => ['Mısır (kırma)', 'kesif', 88, 2.00, 9.0, 10, 0.03, 0.30, 0, 6],
        'bugday_kepek' => ['Buğday kepeği', 'kesif', 89, 1.60, 17.0, 42, 0.13, 1.18, 0, 4],
        'soya_kuspe' => ['Soya küspesi (%44)', 'kesif', 89, 2.05, 49.0, 10, 0.35, 0.70, 0, 4],
        'aycicek_kuspe' => ['Ayçiçeği küspesi (%30)', 'kesif', 90, 1.40, 32.0, 40, 0.40, 1.00, 0, 4],
        'pamuk_kuspe' => ['Pamuk tohumu küspesi', 'kesif', 91, 1.60, 30.0, 38, 0.20, 1.10, 0, 3],
        'ddgs' => ['Mısır DDGS', 'kesif', 90, 2.00, 30.0, 38, 0.10, 0.85, 0, 4],
        'sut_yemi' => ['Süt yemi (%19 HP, ticari)', 'kesif', 89, 1.75, 21.0, 25, 1.00, 0.60, 0, 12],
        'besi_yemi' => ['Besi yemi (ticari)', 'kesif', 89, 1.80, 15.0, 22, 0.90, 0.50, 0, 12],
        'kuzu_yemi' => ['Kuzu / oğlak büyütme yemi', 'kesif', 89, 1.80, 18.0, 22, 0.90, 0.50, 0, 1.5],
        'melas' => ['Melas', 'kesif', 75, 1.85, 6.0, 0, 1.00, 0.10, 0, 1.5],
        'mermer_tozu' => ['Kireç taşı (mermer tozu)', 'mineral', 99, 0, 0, 0, 38.0, 0.0, 0, 0.25],
        'dcp' => ['Dikalsiyum fosfat (DCP)', 'mineral', 97, 0, 0, 0, 23.0, 18.0, 0, 0.2],
        'tuz' => ['Tuz', 'mineral', 99, 0, 0, 0, 0.0, 0.0, 0, 0.1],
    ];
    public const STAGES = [
        'sagmal' => 'Sağmal inek / manda', 'kuru' => 'Kuru dönem (uzak)', 'yakin' => 'Doğuma yakın (son 21 gün)', 'duve' => 'Düve', 'buzagi' => 'Sütten kesilmiş buzağı',
        'besi' => 'Besi sığırı', 'kucuk_sagmal' => 'Sağmal koyun / keçi', 'kucuk_bakim' => 'Koyun / keçi bakım ve gebelik', 'kuzu_besi' => 'Kuzu / oğlak besi',
    ];
    public const INCOME = ['sut' => 'Süt satışı', 'hayvan' => 'Hayvan satışı', 'gubre' => 'Gübre satışı', 'yapagi' => 'Yapağı / yün / kıl', 'destek' => 'Devlet desteği / hibe', 'diger_gelir' => 'Diğer gelir'];
    public const EXPENSE = ['yem' => 'Yem', 'veteriner' => 'Veteriner hizmeti', 'ilac' => 'İlaç / aşı (çiftlik alımı)', 'tohumlama' => 'Tohumlama / sperma', 'iscilik' => 'İşçilik',
        'enerji' => 'Elektrik / akaryakıt', 'su' => 'Su', 'kira' => 'Kira / arazi', 'bakim' => 'Bakım / onarım', 'hayvan_alim' => 'Hayvan alımı', 'sigorta' => 'Sigorta', 'diger_gider' => 'Diğer gider'];
    public const NOTE = 'Bu rasyon NRC (2001, 2007) yaklaşımıyla hesaplanmış yaklaşık bir öneridir. Yem analizleri, hayvanın durumu ve tüketim gözlemine göre son karar veteriner hekim / zooteknist tarafından verilir.';
    private static bool $ready = false;

    public function __construct(private readonly PDO $db, private readonly Livestock $lv) {}

    public function ensure(): void
    {
        if (self::$ready) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_feedlib (
            partner_id CHAR(32) NOT NULL, id VARCHAR(40) NOT NULL, name VARCHAR(120) NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'kesif', dm DECIMAL(5,2) NOT NULL, nel DECIMAL(5,3) NOT NULL DEFAULT 0,
            cp DECIMAL(5,2) NOT NULL DEFAULT 0, ndf DECIMAL(5,2) NOT NULL DEFAULT 0, ca DECIMAL(5,2) NOT NULL DEFAULT 0, p DECIMAL(5,2) NOT NULL DEFAULT 0, forage TINYINT(1) NOT NULL DEFAULT 0,
            max_kg DECIMAL(7,2) NOT NULL DEFAULT 0, price DECIMAL(10,2) NOT NULL DEFAULT 0, source VARCHAR(160) NOT NULL DEFAULT '', archived TINYINT(1) NOT NULL DEFAULT 0,
            author VARCHAR(120) NOT NULL DEFAULT '', updated_at DATETIME NOT NULL, PRIMARY KEY(partner_id,id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_ration (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, grp VARCHAR(80) NOT NULL DEFAULT '', species VARCHAR(8) NOT NULL, name VARCHAR(120) NOT NULL,
            stage VARCHAR(16) NOT NULL, params TEXT NOT NULL, targets TEXT NOT NULL, items TEXT NOT NULL, result TEXT NOT NULL, head INT NOT NULL DEFAULT 0, cost_head DECIMAL(10,2) NOT NULL DEFAULT 0,
            deduct TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(8) NOT NULL DEFAULT 'taslak', author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), KEY lv_ration_f(partner_id,farm_id,status)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_feedmove (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, op_key VARCHAR(80) NOT NULL, farm_id CHAR(24) NOT NULL, feed_id VARCHAR(40) NOT NULL, kind VARCHAR(8) NOT NULL, day DATE NOT NULL,
            kg DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL DEFAULT 0, supplier VARCHAR(120) NOT NULL DEFAULT '', note VARCHAR(300) NOT NULL DEFAULT '', ration_id CHAR(24) NULL,
            author VARCHAR(120) NOT NULL DEFAULT '', voided TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_fm_op(partner_id,op_key), KEY lv_fm_f(partner_id,farm_id,feed_id,day)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_ledger (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, op_key VARCHAR(80) NOT NULL, farm_id CHAR(24) NOT NULL, day DATE NOT NULL, kind VARCHAR(6) NOT NULL, cat VARCHAR(16) NOT NULL,
            amount DECIMAL(12,2) NOT NULL, qty DECIMAL(12,2) NULL, unit VARCHAR(12) NOT NULL DEFAULT '', note VARCHAR(300) NOT NULL DEFAULT '', ref VARCHAR(60) NOT NULL DEFAULT '',
            author VARCHAR(120) NOT NULL DEFAULT '', voided TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_lg_op(partner_id,op_key), KEY lv_lg_f(partner_id,farm_id,day)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_bill (
            partner_id CHAR(32) NOT NULL, visit_id CHAR(24) NOT NULL, sale_id VARCHAR(40) NOT NULL, farm_id CHAR(24) NOT NULL, client_id VARCHAR(80) NOT NULL, amount DECIMAL(12,2) NOT NULL,
            author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, PRIMARY KEY(partner_id,visit_id)) $t");
        self::$ready = true;
    }

    private static function today(): string { return (new \DateTimeImmutable('today', new \DateTimeZone(Livestock::TZ)))->format('Y-m-d'); }
    private static function addDays(string $d, int $n): string { return (new \DateTimeImmutable($d))->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d'); }
    private static function money(float $v): string { return number_format(round($v, 2), 2, '.', ''); }

    /* ------------------------------------------------------------------ yönlendirme */

    public function clinicGet(string $p, array $a, ?string $branch, string $view, array $q): array
    {
        $this->ensure();
        return match ($view) {
            'library' => ['feeds' => $this->library($p, true), 'stages' => self::STAGES, 'note' => self::NOTE],
            'rations' => $this->rations($p, $this->lv->farm($p, $a, (string)($q['farm'] ?? ''))),
            'ration' => $this->ration($p, $a, (string)($q['id'] ?? '')),
            'needs' => ['targets' => self::applyGoal(self::requirements((string)($q['stage'] ?? ''), (string)($q['species'] ?? 'sigir'), $q), (string)($q['goal'] ?? 'denge'))],
            'stock' => $this->stockView($p, $this->lv->farm($p, $a, (string)($q['farm'] ?? ''))),
            'ledger' => $this->ledger($p, $this->lv->farm($p, $a, (string)($q['farm'] ?? '')), $q),
            'charts' => $this->charts($p, $a, $this->lv->farm($p, $a, (string)($q['farm'] ?? '')), $q),
            'curve' => $this->animalCurve($p, $this->lv->animal($p, $a, (string)($q['animal'] ?? ''))),
            'bill' => $this->billPrepare($p, $a, (string)($q['visit'] ?? '')),
            'clients' => ['clients' => $this->clients($p, $a, mb_substr((string)($q['q'] ?? ''), 0, 60))],
            default => throw new RuntimeException('Görünüm bulunamadı.', 404),
        };
    }

    public function clinicPost(string $p, array $a, string $op, object $b): array
    {
        $this->ensure();
        return match ($op) {
            'feed.save' => $this->feedSave($p, $a, $b),
            'ration.solve' => $this->solveRequest($p, $b),
            'ration.save' => $this->rationSave($p, $a, $b, null),
            'ration.status' => $this->rationStatus($p, $a, $b, null),
            'stock.move' => $this->stockMove($p, $a, $b, null),
            'stock.void' => $this->stockVoid($p, $a, $b, null),
            'stock.deduct' => ['added' => $this->autoDeduct($p, $this->lv->farm($p, $a, (string)($b->farm ?? ''))['id'], Livestock::day($b, 'day', false) ?? self::today())],
            'ledger.save' => $this->ledgerSave($p, $a, $b, null),
            'ledger.void' => $this->ledgerVoid($p, $a, $b, null),
            'ledger.milk' => $this->ledgerMilk($p, $a, $b, null),
            'bill.create' => $this->billCreate($p, $a, $b),
            'farm.client' => $this->farmClient($p, $a, $b),
            default => throw new RuntimeException('İşlem bulunamadı.', 404),
        };
    }

    /** Çiftlik uygulamasından: yem (feed), rasyon (ration) ve hesap (fin) — rol yetkisine bağlı. */
    public function fieldGet(array $m, string $view, array $q): array
    {
        $this->ensure();
        $p = $m['partner_id']; $farm = ['id' => $m['farm_id'], 'name' => $m['farm']];
        $need = str_starts_with($view, 'fin.') ? 'finance' : (str_starts_with($view, 'ration.') ? 'ration' : 'feed');
        if (empty($m['perms'][$need])) throw new RuntimeException('Bu bölüm için yetkiniz yok.', 403);
        return match ($view) {
            'feed.stock' => $this->stockView($p, $farm) + ['feeds' => $this->library($p, false)],
            'ration.list' => (function () use ($p, $farm, $m) { $d = $this->rations($p, $farm); if (empty($m['perms']['finance'])) foreach ($d['rations'] as &$r) $r['cost_head'] = null; return $d; })(),
            'ration.one' => $this->fieldRation($m, $farm, (string)($q['id'] ?? '')),
            'fin.ledger' => $this->ledger($p, $farm, $q),
            default => throw new RuntimeException('Görünüm bulunamadı.', 404),
        };
    }

    public function fieldPost(array $m, string $op, object $b): array
    {
        $this->ensure();
        $p = $m['partner_id']; $a = $m['actor'];
        $need = str_starts_with($op, 'fin.') ? 'finance' : (str_starts_with($op, 'ration.') ? 'ration' : 'feed');
        if (empty($m['perms'][$need])) throw new RuntimeException('Bu işlem için yetkiniz yok.', 403);
        $b->farm = $m['farm_id'];
        return match ($op) {
            'feed.move' => $this->stockMove($p, $a, $b, $m),
            'feed.void' => $this->stockVoid($p, $a, $b, $m),
            'fin.save' => $this->ledgerSave($p, $a, $b, $m),
            'fin.void' => $this->ledgerVoid($p, $a, $b, $m),
            default => throw new RuntimeException('İşlem bulunamadı.', 404),
        };
    }

    /* ------------------------------------------------------------------ yem kütüphanesi */

    /** Standart yemler + bayinin düzeltmeleri (aynı kimlik) + bayinin kendi yemleri. */
    public function library(string $p, bool $all): array
    {
        $out = [];
        foreach (self::FEEDS as $k => [$name, $kind, $dm, $nel, $cp, $ndf, $ca, $ph, $forage, $max]) {
            $out['std_'.$k] = ['id' => 'std_'.$k, 'name' => $name, 'kind' => $kind, 'dm' => $dm, 'nel' => $nel, 'cp' => $cp, 'ndf' => $ndf, 'ca' => $ca, 'p' => $ph, 'forage' => (bool)$forage,
                'maxKg' => $max, 'price' => 0.0, 'source' => 'Standart tablo (yaklaşık)', 'standard' => true, 'archived' => false];
        }
        foreach ($this->lv->all('SELECT * FROM lv_feedlib WHERE partner_id=? ORDER BY name', [$p]) as $r) {
            $out[$r['id']] = ['id' => $r['id'], 'name' => $r['name'], 'kind' => $r['kind'], 'dm' => (float)$r['dm'], 'nel' => (float)$r['nel'], 'cp' => (float)$r['cp'], 'ndf' => (float)$r['ndf'],
                'ca' => (float)$r['ca'], 'p' => (float)$r['p'], 'forage' => (bool)$r['forage'], 'maxKg' => (float)$r['max_kg'], 'price' => (float)$r['price'], 'source' => $r['source'],
                'standard' => str_starts_with($r['id'], 'std_'), 'archived' => (bool)$r['archived'], 'updated' => $r['updated_at']];
        }
        if (!$all) $out = array_filter($out, static fn($f) => !$f['archived']);
        uasort($out, static fn($x, $y) => [$x['kind'] !== 'kaba', $x['name']] <=> [$y['kind'] !== 'kaba', $y['name']]);
        return array_values($out);
    }

    private function feedSave(string $p, array $a, object $b): array
    {
        $id = (string)($b->id ?? '');
        if ($id !== '' && !preg_match('/\A(std_[a-z_]{2,30}|[a-f0-9]{24})\z/', $id)) throw new RuntimeException('Yem bulunamadı.', 404);
        if (str_starts_with($id, 'std_') && !isset(self::FEEDS[substr($id, 4)])) throw new RuntimeException('Yem bulunamadı.', 404);
        if ($id === '') $id = Livestock::id();
        $kind = in_array($b->kind ?? '', ['kaba', 'kesif', 'yan', 'mineral'], true) ? $b->kind : 'kesif';
        $n = static fn(string $k, float $lo, float $hi, string $l) => Livestock::num($b, $k, $lo, $hi, $l) ?? 0.0;
        $dm = Livestock::num($b, 'dm', 5, 100, 'Kuru madde');
        if ($dm === null) throw new RuntimeException('Kuru madde oranını girin.', 422);
        $vals = [Livestock::str($b, 'name', 120, true, 'Yem adı'), $kind, $dm, $n('nel', 0, 3.5, 'NEL'), $n('cp', 0, 95, 'Ham protein'), $n('ndf', 0, 95, 'NDF'), $n('ca', 0, 40, 'Kalsiyum'), $n('p', 0, 25, 'Fosfor'),
            !empty($b->forage) ? 1 : 0, $n('maxKg', 0, 100, 'En fazla miktar'), $n('price', 0, 1000000, 'Fiyat'), Livestock::str($b, 'source', 160), !empty($b->archived) ? 1 : 0, Livestock::who($a), Livestock::now()];
        $this->db->prepare('INSERT INTO lv_feedlib(partner_id,id,name,kind,dm,nel,cp,ndf,ca,p,forage,max_kg,price,source,archived,author,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE name=VALUES(name),kind=VALUES(kind),dm=VALUES(dm),nel=VALUES(nel),cp=VALUES(cp),ndf=VALUES(ndf),ca=VALUES(ca),p=VALUES(p),forage=VALUES(forage),max_kg=VALUES(max_kg),
            price=VALUES(price),source=VALUES(source),archived=VALUES(archived),author=VALUES(author),updated_at=VALUES(updated_at)')->execute([$p, $id, ...$vals]);
        $this->lv->audit($p, $a, 'feed.save', $id, $vals[0]);
        return ['id' => $id];
    }

    private function feedOf(string $p, string $id): array
    {
        foreach ($this->library($p, true) as $f) if ($f['id'] === $id) return $f;
        throw new RuntimeException('Yem bulunamadı.', 404);
    }

    /* ------------------------------------------------------------------ ihtiyaçlar */

    /**
     * Grup hedefleri (kuru madde bazında). Dönen alanlar: dmi (kg KM/gün), nel (Mcal/gün), cp/ndfMin/ndfMax/ca/p/forageMin (% KM).
     * Kaynak: NRC Dairy (2001) süt ve bakım denklemleri; küçükbaş ve besi için NRC (2007, 2016) yaklaşık yoğunlukları.
     */
    public static function requirements(string $stage, string $species, array|object $in): array
    {
        $g = static fn(string $k, float $def, float $lo, float $hi) => max($lo, min($hi, is_numeric(is_array($in) ? ($in[$k] ?? null) : ($in->$k ?? null)) ? (float)(is_array($in) ? $in[$k] : $in->$k) : $def));
        $small = in_array($species, ['koyun', 'keci'], true);
        if (!isset(self::STAGES[$stage])) $stage = $small ? 'kucuk_bakim' : 'sagmal';
        $bw = $g('bw', $small ? 60 : 600, 5, 1500); $mbw = $bw ** 0.75;
        $milk = $g('milk', 0, 0, 80); $fat = $g('fat', $species === 'manda' ? 7.0 : ($species === 'koyun' ? 6.5 : 3.8), 1, 12); $prot = $g('protein', 3.2, 1, 8);
        $adg = $g('adg', 0, 0, 2.5); $preg = $g('pregDays', 0, 0, 320); $targetBw = $g('targetBw', 0, 0, 1500);
        switch ($stage) {
            case 'sagmal':
                $fcm = 0.4 * $milk + 15 * $milk * $fat / 100;
                $dmi = 0.372 * $fcm + 0.0968 * $mbw;
                $nel = 0.08 * $mbw + $milk * (0.0929 * $fat + 0.0547 * $prot + 0.192) + ($preg >= 190 ? 3.0 : 0);
                $t = ['cp' => max(14.0, min(18.0, 12 + 0.15 * $milk)), 'ndfMin' => 28, 'ndfMax' => 40, 'ca' => 0.62, 'p' => 0.36, 'forageMin' => 40];
                break;
            case 'kuru':
                $dmi = 0.019 * $bw; $nel = 0.08 * $mbw + 2.5;
                $t = ['cp' => 12, 'ndfMin' => 35, 'ndfMax' => 60, 'ca' => 0.45, 'p' => 0.25, 'forageMin' => 60];
                break;
            case 'yakin':
                $dmi = 0.016 * $bw; $nel = 0.08 * $mbw + 3.5;
                $t = ['cp' => 14, 'ndfMin' => 32, 'ndfMax' => 48, 'ca' => 0.45, 'p' => 0.30, 'forageMin' => 50];
                break;
            case 'duve':
                $dmi = ($bw < 300 ? 0.026 : 0.023) * $bw; $nel = $dmi * ($bw < 250 ? 1.45 : 1.35) + ($preg >= 190 ? 2.5 : 0);
                $t = ['cp' => $bw < 200 ? 16 : ($bw < 300 ? 14.5 : 13), 'ndfMin' => 30, 'ndfMax' => 55, 'ca' => 0.50, 'p' => 0.30, 'forageMin' => 50];
                break;
            case 'buzagi':
                $dmi = 0.028 * $bw; $nel = $dmi * 1.65;
                $t = ['cp' => 17, 'ndfMin' => 20, 'ndfMax' => 40, 'ca' => 0.70, 'p' => 0.45, 'forageMin' => 15];
                break;
            case 'besi':
                $adg = $adg ?: 1.3;
                $dmi = 0.022 * $bw; $nel = 0.08 * $mbw + $adg * (3.0 + 0.006 * $bw);
                $t = ['cp' => $bw < 350 ? 14 : 12.5, 'ndfMin' => 18, 'ndfMax' => 35, 'ca' => 0.55, 'p' => 0.30, 'forageMin' => 12];
                break;
            case 'kucuk_sagmal':
                $dmi = 0.035 * $bw + 0.4 * $milk; $nel = 0.07 * $mbw * 1.15 + $milk * ($species === 'keci' ? 0.75 : 1.10);
                $t = ['cp' => 15, 'ndfMin' => 30, 'ndfMax' => 50, 'ca' => 0.50, 'p' => 0.32, 'forageMin' => 50];
                break;
            case 'kuzu_besi':
                $adg = $adg ?: 0.25;
                $dmi = 0.04 * $bw; $nel = 0.07 * $mbw + $adg * (3.5 + 0.02 * $bw);
                $t = ['cp' => $bw < 30 ? 16 : 15, 'ndfMin' => 18, 'ndfMax' => 35, 'ca' => 0.60, 'p' => 0.30, 'forageMin' => 15];
                break;
            default: // kucuk_bakim
                $dmi = 0.025 * $bw; $nel = 0.07 * $mbw * 1.2 * ($preg >= 100 ? 1.3 : 1.0);
                $t = ['cp' => $preg >= 100 ? 12 : 10, 'ndfMin' => 35, 'ndfMax' => 60, 'ca' => 0.40, 'p' => 0.25, 'forageMin' => 60];
        }
        return ['stage' => $stage, 'dmi' => round($dmi, 2), 'nel' => round($nel, 2)] + array_map(static fn($v) => round((float)$v, 2), $t)
            + ['caP' => $stage === 'kuzu_besi' ? 2.0 : 1.5, 'basis' => compact('bw', 'milk', 'fat', 'adg', 'preg') + ['prot' => $prot, 'targetBw' => $targetBw, 'species' => $species]];
    }

    /* ------------------------------------------------------------------ doğrusal programlama */

    /**
     * En küçükleme: c·x, A x (≤,≥,=) b, x ≥ 0. İki aşamalı simpleks, Bland kuralı (döngüye girmez). Küçük boyutlar için (≤ 60 değişken).
     * @return array{status:string,x:float[],z:float}
     */
    public static function simplex(array $c, array $A, array $b, array $type, bool $dantzig = false): array
    {
        $m = count($A); $n = count($c); $eps = 1e-9;
        // b ≥ 0 olacak biçimde satırları çevir.
        for ($i = 0; $i < $m; $i++) if ($b[$i] < 0) { $A[$i] = array_map(static fn($v) => -$v, $A[$i]); $b[$i] = -$b[$i]; $type[$i] = $type[$i] === '<=' ? '>=' : ($type[$i] === '>=' ? '<=' : '='); }
        $slack = 0; $art = 0;
        foreach ($type as $t) { if ($t !== '=') $slack++; if ($t !== '<=') $art++; }
        $N = $n + $slack + $art; $T = []; $basis = []; $s = $n; $r = $n + $slack; $arts = [];
        for ($i = 0; $i < $m; $i++) {
            $row = array_fill(0, $N + 1, 0.0);
            for ($j = 0; $j < $n; $j++) $row[$j] = (float)$A[$i][$j];
            if ($type[$i] === '<=') { $row[$s] = 1.0; $basis[$i] = $s++; }
            elseif ($type[$i] === '>=') { $row[$s++] = -1.0; $row[$r] = 1.0; $basis[$i] = $r; $arts[] = $r++; }
            else { $row[$r] = 1.0; $basis[$i] = $r; $arts[] = $r++; }
            $row[$N] = (float)$b[$i];
            $T[$i] = $row;
        }
        $run = static function (array &$T, array &$basis, array $obj, array $allowed) use ($m, $N, $eps, $dantzig): string {
            for ($iter = 0; $iter < 5000; $iter++) {
                // indirgenmiş maliyetler
                $enter = -1; $most = -$eps; $steep = $dantzig && $iter < 3000; // yedek yol: en negatif maliyet, sonra Bland (döngü koruması)
                for ($j = 0; $j < $N; $j++) {
                    if (!$allowed[$j]) continue;
                    $rc = $obj[$j];
                    for ($i = 0; $i < $m; $i++) $rc -= $obj[$basis[$i]] * $T[$i][$j];
                    if ($steep) { if ($rc < $most) { $most = $rc; $enter = $j; } continue; }
                    if ($rc < -$eps) { $enter = $j; break; } // Bland: en küçük indis
                }
                if ($enter < 0) return 'optimal';
                $leave = -1; $best = INF;
                for ($i = 0; $i < $m; $i++) if ($T[$i][$enter] > $eps) {
                    $ratio = $T[$i][$N] / $T[$i][$enter];
                    if ($ratio < $best - $eps || (abs($ratio - $best) <= $eps && $leave >= 0 && $basis[$i] < $basis[$leave])) { $best = $ratio; $leave = $i; }
                }
                if ($leave < 0) return 'unbounded';
                $pv = $T[$leave][$enter];
                for ($j = 0; $j <= $N; $j++) $T[$leave][$j] /= $pv;
                for ($i = 0; $i < $m; $i++) if ($i !== $leave && abs($T[$i][$enter]) > $eps) {
                    $f = $T[$i][$enter];
                    for ($j = 0; $j <= $N; $j++) $T[$i][$j] -= $f * $T[$leave][$j];
                }
                $basis[$leave] = $enter;
            }
            return 'limit';
        };
        $allowed = array_fill(0, $N, true);
        if ($arts) {
            $obj1 = array_fill(0, $N, 0.0);
            foreach ($arts as $j) $obj1[$j] = 1.0;
            $st = $run($T, $basis, $obj1, $allowed);
            $w = 0.0; for ($i = 0; $i < $m; $i++) $w += $obj1[$basis[$i]] * $T[$i][$N];
            if ($st !== 'optimal' || $w > 1e-6) return ['status' => 'infeasible', 'x' => array_fill(0, $n, 0.0), 'z' => 0.0];
            foreach ($arts as $j) $allowed[$j] = false;
            // Tabanda kalan (sıfır değerli) yapay değişkenleri dışarı al.
            for ($i = 0; $i < $m; $i++) if (in_array($basis[$i], $arts, true)) {
                for ($j = 0; $j < $n + $slack; $j++) if (abs($T[$i][$j]) > $eps) {
                    $pv = $T[$i][$j];
                    for ($k = 0; $k <= $N; $k++) $T[$i][$k] /= $pv;
                    for ($q = 0; $q < $m; $q++) if ($q !== $i && abs($T[$q][$j]) > $eps) { $f = $T[$q][$j]; for ($k = 0; $k <= $N; $k++) $T[$q][$k] -= $f * $T[$i][$k]; }
                    $basis[$i] = $j; break;
                }
            }
        }
        $obj = array_fill(0, $N, 0.0);
        for ($j = 0; $j < $n; $j++) $obj[$j] = (float)$c[$j];
        $st = $run($T, $basis, $obj, $allowed);
        if ($st !== 'optimal') return ['status' => $st, 'x' => array_fill(0, $n, 0.0), 'z' => 0.0];
        $x = array_fill(0, $n, 0.0);
        for ($i = 0; $i < $m; $i++) if ($basis[$i] < $n) $x[$basis[$i]] = max(0.0, $T[$i][$N]);
        $z = 0.0; for ($j = 0; $j < $n; $j++) $z += $c[$j] * $x[$j];
        return ['status' => 'optimal', 'x' => $x, 'z' => $z];
    }

    /**
     * En düşük maliyetli rasyon. Besin hedefleri yumuşak kısıttır: karşılanamayan hedef, büyük cezalı açık değişkeniyle raporlanır
     * (hesap her zaman bir sonuç verir; eksik/aşım satır satır gösterilir). Yem başına en az / en çok kg sert kısıttır.
     * $items: [['feed'=>yem dizisi,'min'=>kg,'max'=>kg]] (kg = yaş/olduğu gibi, baş başına günlük).
     */
    public static function optimize(array $items, array $t): array
    {
        $n = count($items);
        if ($n < 1 || $n > 30) throw new RuntimeException('Rasyona 1–30 yem ekleyin.', 422);
        $rows = []; $rhs = []; $type = []; $pen = []; $label = [];
        $d = []; $price = [];
        foreach ($items as $i => $it) {
            $f = $it['feed']; $d[$i] = $f['dm'] / 100; $price[$i] = max(0.0, (float)$f['price']);
        }
        $vec = static function (callable $fn) use ($items, $d, $n): array { $r = []; for ($i = 0; $i < $n; $i++) $r[] = $d[$i] * $fn($items[$i]['feed']); return $r; };
        // [katsayılar, tür, sağ taraf, ölçek, etiket]
        $soft = [
            [$vec(static fn($f) => 1), '>=', $t['dmi'] * 0.97, $t['dmi'], 'dmiMin'],
            [$vec(static fn($f) => 1), '<=', $t['dmi'] * 1.05, $t['dmi'], 'dmiMax'],
            [$vec(static fn($f) => $f['nel']), '>=', $t['nel'], $t['nel'], 'nel'],
            [$vec(static fn($f) => $f['nel']), '<=', $t['nel'] * 1.12, $t['nel'], 'nelMax'],
            [$vec(static fn($f) => $f['cp'] - $t['cp']), '>=', 0.0, $t['dmi'] * $t['cp'], 'cp'],
            [$vec(static fn($f) => $f['ndf'] - $t['ndfMin']), '>=', 0.0, $t['dmi'] * $t['ndfMin'], 'ndfMin'],
            [$vec(static fn($f) => $f['ndf'] - $t['ndfMax']), '<=', 0.0, $t['dmi'] * $t['ndfMax'], 'ndfMax'],
            [$vec(static fn($f) => $f['ca'] - $t['ca']), '>=', 0.0, max(0.1, $t['dmi'] * $t['ca']), 'ca'],
            [$vec(static fn($f) => $f['p'] - $t['p']), '>=', 0.0, max(0.1, $t['dmi'] * $t['p']), 'p'],
            [$vec(static fn($f) => ($f['forage'] ? 100 : 0) - $t['forageMin']), '>=', 0.0, $t['dmi'] * max(1, $t['forageMin']), 'forage'],
        ];
        // Hedef seçimine (üreme / süt / besi) bağlı ek üst sınırlar; "Dengeli" seçimde eklenmez, önceki sonuçlar değişmez.
        if (isset($t['cpMax'])) $soft[] = [$vec(static fn($f) => $f['cp'] - $t['cpMax']), '<=', 0.0, $t['dmi'] * $t['cpMax'], 'cpMax'];
        if (isset($t['caMax'])) $soft[] = [$vec(static fn($f) => $f['ca'] - $t['caMax']), '<=', 0.0, max(0.1, $t['dmi'] * $t['caMax']), 'caMax'];
        if (isset($t['fndfMin'])) $soft[] = [$vec(static fn($f) => ($f['forage'] ? $f['ndf'] : 0) - $t['fndfMin']), '>=', 0.0, $t['dmi'] * $t['fndfMin'], 'fndfMin'];
        if (isset($t['caPMin'])) $soft[] = [$vec(static fn($f) => $f['ca'] - $t['caPMin'] * $f['p']), '>=', 0.0, max(0.1, $t['dmi'] * $t['p']), 'caPMin'];
        if (isset($t['nfcMax'])) $soft[] = [$vec(static fn($f) => self::nfcOf($f) - $t['nfcMax']), '<=', 0.0, $t['dmi'] * $t['nfcMax'], 'nfcMax'];
        $k = count($soft);
        // Değişkenler: x (n) + her yumuşak kısıt için açık s (k). Ölçeklenmiş satır: (a·x)/ölçek ± s ≷ rhs/ölçek
        $A = []; $B = []; $TY = [];
        foreach ($soft as $j => [$coef, $ty, $r, $scale, $lab]) {
            $sc = max(1e-6, abs((float)$scale));
            $row = array_map(static fn($v) => $v / $sc, $coef);
            for ($q = 0; $q < $k; $q++) $row[] = $q === $j ? ($ty === '>=' ? 1.0 : -1.0) : 0.0;
            $A[] = $row; $B[] = $r / $sc; $TY[] = $ty;
        }
        foreach ($items as $i => $it) {
            $max = (float)($it['max'] ?? 0); $min = (float)($it['min'] ?? 0);
            if ($max > 0) { $row = array_fill(0, $n + $k, 0.0); $row[$i] = 1.0; $A[] = $row; $B[] = $max; $TY[] = '<='; }
            if ($min > 0) { $row = array_fill(0, $n + $k, 0.0); $row[$i] = 1.0; $A[] = $row; $B[] = $min; $TY[] = '>='; }
            if ($min > 0 && $max > 0 && $min > $max) throw new RuntimeException($it['feed']['name'].': en az miktar en çoktan büyük olamaz.', 422);
        }
        $weights = ['dmiMin' => 3, 'dmiMax' => 3, 'nel' => 5, 'nelMax' => 1, 'cp' => 5, 'ndfMin' => 3, 'ndfMax' => 2, 'ca' => 2, 'p' => 2, 'forage' => 3, 'cpMax' => 2, 'caMax' => 2, 'nfcMax' => 3, 'fndfMin' => 3, 'caPMin' => 2];
        $big = 1000 * max(1.0, max($price ?: [1.0]) * 10);
        $c = [];
        for ($i = 0; $i < $n; $i++) $c[] = $price[$i] + 0.0005; // fiyatsız yemde gereksiz kg'ı önlemek için küçük ağırlık
        foreach ($soft as [, , , , $lab]) $c[] = $big * $weights[$lab];
        $res = self::simplex($c, $A, $B, $TY);
        if ($res['status'] === 'limit') $res = self::simplex($c, $A, $B, $TY, true); // uzun sürerse ikinci yol (eski sonuçlar değişmez)
        if ($res['status'] !== 'optimal') throw new RuntimeException('Yem en az / en çok sınırları birbiriyle çelişiyor. Sınırları gevşetin.', 422);
        $x = array_slice($res['x'], 0, $n);
        $x = array_map(static fn($v) => round($v, 2), $x);
        return self::analyse($items, $x, $t);
    }

    /** Verilen miktarlarla rasyonun besin değerleri, hedeflere göre farkları ve maliyeti. */
    public static function analyse(array $items, array $x, array $t): array
    {
        $dm = 0.0; $nel = 0.0; $cp = 0.0; $ndf = 0.0; $ca = 0.0; $p = 0.0; $for = 0.0; $cost = 0.0; $asfed = 0.0; $lines = []; $nfc = 0.0; $fndf = 0.0;
        foreach ($items as $i => $it) {
            $f = $it['feed']; $kg = max(0.0, (float)($x[$i] ?? 0)); $kd = $kg * $f['dm'] / 100;
            $dm += $kd; $nel += $kd * $f['nel']; $cp += $kd * $f['cp'] / 100; $ndf += $kd * $f['ndf'] / 100; $ca += $kd * $f['ca'] / 100; $p += $kd * $f['p'] / 100;
            if ($f['forage']) { $for += $kd; $fndf += $kd * $f['ndf'] / 100; }
            $nfc += $kd * self::nfcOf($f) / 100;
            $cost += $kg * $f['price']; $asfed += $kg;
            $lines[] = ['feed' => $f['id'], 'name' => $f['name'], 'kind' => $f['kind'], 'kg' => round($kg, 2), 'dmKg' => round($kd, 2), 'cost' => round($kg * $f['price'], 2), 'min' => (float)($it['min'] ?? 0), 'max' => (float)($it['max'] ?? 0)];
        }
        $pct = static fn($v) => $dm > 0 ? round($v / $dm * 100, 2) : 0.0;
        $got = ['dmi' => round($dm, 2), 'nel' => round($nel, 2), 'cp' => $pct($cp), 'ndf' => $pct($ndf), 'ca' => $pct($ca), 'p' => $pct($p), 'forage' => $pct($for),
            'nelDensity' => $dm > 0 ? round($nel / $dm, 3) : 0, 'asfed' => round($asfed, 2), 'cost' => round($cost, 2), 'caP' => $p > 0 ? round($ca / $p, 2) : null,
            'nfc' => $pct($nfc), 'fndf' => $pct($fndf)];
        $checks = [];
        $chk = static function (string $k, string $label, float $v, ?float $lo, ?float $hi, string $unit) use (&$checks) {
            $ok = ($lo === null || $v >= $lo * 0.98) && ($hi === null || $v <= $hi * 1.02);
            $checks[] = ['key' => $k, 'label' => $label, 'value' => $v, 'min' => $lo, 'max' => $hi, 'unit' => $unit, 'ok' => $ok];
        };
        $chk('dmi', 'Kuru madde tüketimi', $got['dmi'], $t['dmi'] * 0.97, $t['dmi'] * 1.05, 'kg/gün');
        $chk('nel', 'Enerji (NEL)', $got['nel'], $t['nel'], $t['nel'] * 1.12, 'Mcal/gün');
        $chk('cp', 'Ham protein', $got['cp'], $t['cp'], $t['cpMax'] ?? null, '% KM');
        $chk('ndf', 'NDF (lif)', $got['ndf'], $t['ndfMin'], $t['ndfMax'], '% KM');
        $chk('ca', 'Kalsiyum', $got['ca'], $t['ca'], $t['caMax'] ?? null, '% KM');
        $chk('p', 'Fosfor', $got['p'], $t['p'], null, '% KM');
        $chk('forage', 'Kaba yem payı', $got['forage'], $t['forageMin'], null, '% KM');
        if (isset($t['nfcMax'])) $chk('nfc', 'Yapısal olmayan karbonhidrat (NFC)', $got['nfc'], null, $t['nfcMax'], '% KM');
        $warn = [];
        if ($got['caP'] !== null && $got['caP'] < ($t['caP'] ?? 1.5)) $warn[] = 'Ca:P oranı '.$got['caP'].' — en az '.($t['caP'] ?? 1.5).':1 önerilir'.(($t['stage'] ?? '') === 'kuzu_besi' ? ' (idrar taşı riski)' : '').'.';
        if ($got['forage'] < 30 && !in_array($t['stage'] ?? '', ['besi', 'kuzu_besi', 'buzagi'], true)) $warn[] = 'Kaba yem payı düşük: asidoz ve süt yağı düşüşü riski.';
        if (in_array($t['stage'] ?? '', ['besi', 'kuzu_besi'], true) && $got['forage'] < 10) $warn[] = 'Besi rasyonunda kaba yem %10\'un altında: asidoz ve karaciğer apsesi riski.';
        if ($got['dmi'] > 0 && $got['nelDensity'] > 1.85) $warn[] = 'Enerji yoğunluğu çok yüksek ('.$got['nelDensity'].' Mcal/kg KM): geçişi kademeli yapın.';
        return ['lines' => $lines, 'got' => $got, 'checks' => $checks, 'warnings' => $warn, 'targets' => $t, 'health' => self::assess($got, $t), 'note' => self::NOTE];
    }

    /** Yaklaşık NFC (% KM) = 100 − HP − NDF − yağ − kül. Mineral ve katkılarda 0. */
    public static function nfcOf(array $f): float
    {
        if (($f['kind'] ?? '') === 'mineral') return 0.0;
        $ash = ($f['kind'] ?? '') === 'kaba' ? 9.0 : (($f['kind'] ?? '') === 'yan' ? 6.0 : 5.0);
        return max(0.0, 100.0 - (float)$f['cp'] - (float)$f['ndf'] - 3.0 - $ash);
    }

    public const GOALS = ['denge', 'ureme', 'sut', 'besi'];
    /** Hangi dönemde hangi sağlık riskleri değerlendirilir. */
    private const RISKS = [
        'sagmal' => ['asidoz', 'deplasman', 'ayak', 'dol', 'sutDusus', 'sutYag', 'sutProtein', 'ketozis'],
        'yakin' => ['sutHummasi', 'ketozis', 'deplasman', 'dol', 'yaglanma', 'ayak'],
        'kuru' => ['yaglanma', 'sutHummasi', 'ketozis', 'dol'],
        'duve' => ['gelisim', 'dol', 'yaglanma', 'asidoz'],
        'buzagi' => ['gelisim', 'asidoz', 'sisme'],
        'besi' => ['gelisim', 'asidoz', 'sisme', 'ayak', 'idrarTasi'],
        'kuzu_besi' => ['gelisim', 'asidoz', 'sisme', 'idrarTasi'],
        'kucuk_sagmal' => ['asidoz', 'sutDusus', 'sutYag', 'ketozis', 'dol'],
        'kucuk_bakim' => ['ketozis', 'yaglanma', 'dol', 'idrarTasi'],
    ];

    /** Hedef seçimine göre ihtiyaçların ayarı (hekimin elle girdiği hedeflerden önce uygulanır). */
    public static function applyGoal(array $t, string $goal): array
    {
        $goal = in_array($goal, self::GOALS, true) ? $goal : 'denge';
        $st = $t['stage'];
        if ($goal === 'ureme') {
            // Negatif enerji dengesini ve aşırı proteini (yüksek süt üresi → embriyo kaybı) önler; Ca:P ve fosfor yeterli tutulur.
            if (in_array($st, ['sagmal', 'kucuk_sagmal', 'duve', 'kucuk_bakim'], true)) $t['nel'] = round($t['nel'] * 1.02, 2);
            $t['cpMax'] = round(max($t['cp'] + 0.5, in_array($st, ['sagmal', 'kucuk_sagmal'], true) ? 17.0 : 15.5), 2);
            $t['p'] = round(max($t['p'], in_array($st, ['sagmal'], true) ? 0.38 : $t['p']), 2);
            if ($st !== 'yakin') $t['caPMin'] = 1.5;
            if ($st === 'yakin') $t['caMax'] = 0.5; // doğum öncesi düşük Ca: süt humması ve retensiyo riskini azaltır
            if (in_array($st, ['sagmal', 'yakin'], true)) { $t['nfcMax'] = 40.0; $t['forageMin'] = max($t['forageMin'], 45); $t['fndfMin'] = 20.0; }
        } elseif ($goal === 'sut') {
            if (in_array($st, ['sagmal', 'kucuk_sagmal'], true)) {
                $t['nel'] = round($t['nel'] * 1.03, 2);
                $t['cp'] = round(min(18.0, $t['cp'] + 0.5), 2);
                $t['ndfMin'] = max($t['ndfMin'], 28);
                $t['nfcMax'] = 40.0; $t['cpMax'] = 18.5; $t['forageMin'] = max($t['forageMin'], 45); $t['fndfMin'] = 20.0; // süt yağını ve rumen sağlığını korur, fazla proteini engeller
            }
        } elseif ($goal === 'besi') {
            if (in_array($st, ['besi', 'kuzu_besi', 'buzagi', 'duve'], true)) {
                $t['forageMin'] = max($t['forageMin'], $st === 'duve' ? $t['forageMin'] : 15);
                $t['nfcMax'] = $st === 'duve' ? 45.0 : 58.0; // asidoz ve karaciğer apsesi sınırı
                $t['caPMin'] = (float)($t['caP'] ?? 1.5); // idrar taşı (ürolitiyazis) koruması
            }
        }
        $t['goal'] = $goal;
        return $t;
    }

    /**
     * Rasyonun sağlık ve verim karnesi: dönemine göre her risk için düzey (0 düşük, 1 orta, 2 yüksek) ve gerekçe kodları,
     * enerji/proteine göre beklenen süt, beklenen günlük canlı ağırlık artışı ve genel puan. Metinler ekranda dile çevrilir.
     */
    public static function assess(array $got, array $t): array
    {
        $st = (string)($t['stage'] ?? 'sagmal'); $b = $t['basis'] ?? [];
        $sp = (string)($b['species'] ?? 'sigir'); $small = in_array($sp, ['koyun', 'keci'], true);
        $bw = max(5.0, (float)($b['bw'] ?? 600)); $mbw = $bw ** 0.75;
        $milk = (float)($b['milk'] ?? 0); $fat = (float)($b['fat'] ?? 3.8); $prot = (float)($b['prot'] ?? 3.2); $adg = (float)($b['adg'] ?? 0); $preg = (float)($b['preg'] ?? 0);
        $f = (float)($got['forage'] ?? 0); $ndf = (float)($got['ndf'] ?? 0); $nfc = (float)($got['nfc'] ?? 0); $fndf = (float)($got['fndf'] ?? 0);
        $dens = (float)($got['nelDensity'] ?? 0); $cp = (float)($got['cp'] ?? 0); $ca = (float)($got['ca'] ?? 0); $ph = (float)($got['p'] ?? 0); $caP = (float)($got['caP'] ?? 0);
        $eb = ($t['nel'] ?? 0) > 0 ? (float)$got['nel'] / (float)$t['nel'] : 1.0;
        $dmiR = ($t['dmi'] ?? 0) > 0 ? (float)$got['dmi'] / (float)$t['dmi'] : 1.0;
        $cpR = ($t['cp'] ?? 0) > 0 ? $cp / (float)$t['cp'] : 1.0;
        $beef = in_array($st, ['besi', 'kuzu_besi'], true);
        // Beklenen performans
        $maint = $small ? 0.07 * $mbw * 1.15 : 0.08 * $mbw;
        $pregAdd = in_array($st, ['sagmal'], true) && $preg >= 190 ? 3.0 : 0.0;
        $perf = ['energyBalance' => round(((float)$got['nel'] - (float)($t['nel'] ?? 0)), 2), 'energyPct' => round($eb * 100, 1), 'proteinPct' => round($cpR * 100, 1)];
        if (in_array($st, ['sagmal', 'kucuk_sagmal'], true)) {
            $perL = $small ? ($sp === 'keci' ? 0.75 : 1.10) : 0.0929 * $fat + 0.0547 * $prot + 0.192;
            $mpSupply = (float)$got['dmi'] * $cp / 100 * 1000 * 0.64; $mpMaint = ($small ? 3.1 : 3.8) * $mbw; $mpPerL = $prot * 10 / 0.67;
            $perf['milkEnergy'] = round(max(0.0, ((float)$got['nel'] - $maint - $pregAdd) / max(0.1, $perL)), 1);
            $perf['milkProtein'] = round(max(0.0, ($mpSupply - $mpMaint) / max(1.0, $mpPerL)), 1);
            $perf['milkExpected'] = min($perf['milkEnergy'], $perf['milkProtein']);
            $perf['milkTarget'] = $milk;
            $perf['milkLimit'] = $perf['milkEnergy'] <= $perf['milkProtein'] ? 'energy' : 'protein';
        }
        if (in_array($st, ['besi', 'kuzu_besi', 'duve', 'buzagi'], true)) {
            $per = $st === 'kuzu_besi' ? 3.5 + 0.02 * $bw : 3.0 + 0.006 * $bw;
            $maintG = $st === 'kuzu_besi' ? 0.07 * $mbw : 0.08 * $mbw;
            $gain = max(0.0, ((float)$got['nel'] - $maintG) / $per);
            if (in_array($st, ['duve', 'buzagi'], true)) $gain = min($gain, $st === 'buzagi' ? 1.2 : 1.1);
            $perf['adgExpected'] = round($gain, 2); $perf['adgTarget'] = $adg ?: ($st === 'besi' ? 1.3 : ($st === 'kuzu_besi' ? 0.25 : 0));
            if ($gain > 0.01) {
                $perf['fcr'] = round((float)$got['dmi'] / $gain, 2);
                if ((float)($got['cost'] ?? 0) > 0) $perf['costPerKg'] = round((float)$got['cost'] / $gain, 2);
                $tb = (float)($b['targetBw'] ?? 0);
                if ($tb > $bw) $perf['daysToTarget'] = (int)ceil(($tb - $bw) / $gain);
                if ($tb > $bw) $perf['targetBw'] = $tb;
            }
        }
        $R = []; $lv = static fn(bool $hi, bool $md) => $hi ? 2 : ($md ? 1 : 0);
        $add = static function (string $k, int $level, array $why) use (&$R) { $R[] = ['key' => $k, 'level' => $level, 'why' => $why]; };
        $acid = $beef ? $lv($f < 8 || $nfc > 62, $f < 12 || $nfc > 57 || $dens > 2.0) : $lv($f < 35 || $fndf < 17 || $nfc > 45, $f < 45 || $fndf < 20 || $nfc > 40 || $ndf < 28);
        foreach (self::RISKS[$st] ?? [] as $k) {
            switch ($k) {
                case 'asidoz':
                    $add($k, $acid, [['forage', $f, $beef ? 12 : 45], ['nfc', $nfc, $beef ? 57 : 40], ['fndf', $fndf, $beef ? 6 : 20]]); break;
                case 'ayak':
                    $add($k, max($acid, $lv(false, $ndf < 26)), [['nfc', $nfc, $beef ? 57 : 40], ['forage', $f, $beef ? 12 : 45], ['ndf', $ndf, $beef ? 18 : 28]]); break;
                case 'deplasman':
                    $add($k, $lv($fndf < 17 || $dmiR < 0.9 || ($st === 'yakin' && $dens > 1.65), $fndf < 20 || $f < 45 || $eb < 0.95 || ($st === 'yakin' && $dens > 1.55)),
                        [['forage', $f, 45], ['fndf', $fndf, 20], ['dmi', round($dmiR * 100, 1), 96], ['dens', $dens, $st === 'yakin' ? 1.55 : 1.75]]); break;
                case 'dol':
                    $add($k, $lv($eb < 0.92 || $cp > 18.5 || $ph < 0.30, $eb < 0.97 || $cp > 17.5 || $caP < 1.3 || $ph < (float)($t['p'] ?? 0.3) * 0.97 || ($st !== 'sagmal' && $eb > 1.2)),
                        [['energy', round($eb * 100, 1), 97], ['cpHigh', $cp, 17.5], ['p', $ph, (float)($t['p'] ?? 0.3)], ['caP', $caP, 1.5]]); break;
                case 'sutDusus':
                    $exp = $perf['milkExpected'] ?? $milk;
                    $add($k, $lv($eb < 0.92 || $cpR < 0.9 || $dmiR < 0.9 || ($milk > 0 && $exp < $milk * 0.9), $eb < 0.97 || $cpR < 0.97 || $dmiR < 0.96 || ($milk > 0 && $exp < $milk * 0.97)),
                        [['energy', round($eb * 100, 1), 97], ['protein', round($cpR * 100, 1), 97], ['dmi', round($dmiR * 100, 1), 97], ['milk', $exp, $milk]]); break;
                case 'sutYag':
                    $add($k, $lv($f < 35 || $ndf < 26 || $fndf < 17 || $nfc > 45, $f < 45 || $ndf < 28 || $fndf < 20 || $nfc > 40), [['forage', $f, 45], ['fndf', $fndf, 20], ['ndf', $ndf, 28], ['nfc', $nfc, 40]]); break;
                case 'sutProtein':
                    $add($k, $lv($eb < 0.92 || $cpR < 0.9, $eb < 0.97 || $cpR < 0.97 || $nfc < 30), [['energy', round($eb * 100, 1), 97], ['protein', round($cpR * 100, 1), 97], ['nfcLow', $nfc, 30]]); break;
                case 'ketozis':
                    if ($st === 'kuru') $add($k, $lv($eb > 1.25, $eb > 1.15), [['energyHigh', round($eb * 100, 1), 115]]);
                    elseif ($st === 'yakin') $add($k, $lv($eb < 0.95 || $dmiR < 0.9, $eb < 0.985 || $dmiR < 0.96), [['energy', round($eb * 100, 1), 100], ['dmi', round($dmiR * 100, 1), 97]]);
                    else $add($k, $lv($eb < 0.9, $eb < 0.96 || $dmiR < 0.95), [['energy', round($eb * 100, 1), 96], ['dmi', round($dmiR * 100, 1), 95]]);
                    break;
                case 'sutHummasi':
                    $add($k, $lv($ca > 0.8 || $ph > 0.5, $ca > ($st === 'yakin' ? 0.55 : 0.7) || $ph > 0.42), [['caHigh', $ca, $st === 'yakin' ? 0.55 : 0.7], ['pHigh', $ph, 0.42]]); break;
                case 'yaglanma':
                    $add($k, $lv($eb > 1.25, $eb > 1.12), [['energyHigh', round($eb * 100, 1), 112]]); break;
                case 'gelisim':
                    $ag = $perf['adgExpected'] ?? 0; $at = $perf['adgTarget'] ?? 0;
                    $add($k, $lv($eb < 0.92 || $cpR < 0.9 || ($at > 0 && $ag < $at * 0.85), $eb < 0.97 || $cpR < 0.97 || ($at > 0 && $ag < $at * 0.95)),
                        [['energy', round($eb * 100, 1), 97], ['protein', round($cpR * 100, 1), 97], ['adg', $ag, $at]]); break;
                case 'sisme':
                    $add($k, $lv($f < 8 && $nfc > 60, $f < 12 || $nfc > 57), [['forage', $f, 12], ['nfc', $nfc, 57]]); break;
                case 'idrarTasi':
                    $tc = (float)($t['caP'] ?? 1.5);
                    $add($k, $lv($caP > 0 && $caP < $tc * 0.75 || $ph > 0.55, $caP > 0 && $caP < $tc || $ph > 0.45), [['caP', $caP, $tc], ['pHigh', $ph, 0.45]]); break;
            }
        }
        $sum = array_sum(array_map(static fn($r) => $r['level'], $R));
        $score = $R ? (int)round(100 - 100 * $sum / (2 * count($R))) : 100;
        return ['goal' => (string)($t['goal'] ?? 'denge'), 'stage' => $st, 'score' => $score, 'risks' => $R, 'perf' => $perf,
            'metrics' => ['nfc' => $nfc, 'fndf' => $fndf, 'dens' => $dens, 'caP' => $caP ?: null]];
    }

    private function rationItems(string $p, mixed $raw): array
    {
        if (!is_array($raw) || !$raw) throw new RuntimeException('Rasyona en az bir yem ekleyin.', 422);
        if (count($raw) > 30) throw new RuntimeException('Rasyonda en çok 30 yem olabilir.', 422);
        $lib = [];
        foreach ($this->library($p, true) as $f) $lib[$f['id']] = $f;
        $out = []; $seen = [];
        foreach ($raw as $r) {
            if (!is_object($r)) throw new RuntimeException('Yem satırı geçersiz.', 422);
            $id = (string)($r->feed ?? '');
            if (!isset($lib[$id])) throw new RuntimeException('Yem bulunamadı.', 422);
            if (isset($seen[$id])) continue;
            $seen[$id] = 1;
            $f = $lib[$id];
            if (isset($r->price) && is_numeric($r->price)) $f['price'] = max(0.0, min(1000000.0, (float)$r->price));
            $min = is_numeric($r->min ?? null) ? max(0.0, min(200.0, (float)$r->min)) : 0.0;
            $max = is_numeric($r->max ?? null) ? max(0.0, min(200.0, (float)$r->max)) : (float)$f['maxKg'];
            $out[] = ['feed' => $f, 'min' => $min, 'max' => $max, 'kg' => is_numeric($r->kg ?? null) ? max(0.0, min(200.0, (float)$r->kg)) : null];
        }
        return $out;
    }

    private function targets(object $b): array
    {
        $species = isset(Livestock::SPECIES[$b->species ?? '']) ? (string)$b->species : 'sigir';
        $t = self::applyGoal(self::requirements((string)($b->stage ?? ''), $species, $b->params ?? new \stdClass()), (string)($b->goal ?? 'denge'));
        // Hekim / zooteknist hedefi elle değiştirdiyse o değer kullanılır.
        if (isset($b->targets) && is_object($b->targets)) foreach (['dmi' => [0.1, 40], 'nel' => [0.1, 80], 'cp' => [5, 30], 'ndfMin' => [5, 80], 'ndfMax' => [10, 90], 'ca' => [0.1, 3], 'p' => [0.05, 2], 'forageMin' => [0, 100]] as $k => [$lo, $hi]) {
            if (isset($b->targets->$k) && is_numeric($b->targets->$k)) $t[$k] = max($lo, min($hi, (float)$b->targets->$k));
        }
        if ($t['ndfMax'] < $t['ndfMin']) throw new RuntimeException('NDF üst sınırı alt sınırdan küçük olamaz.', 422);
        return $t;
    }

    private function solveRequest(string $p, object $b): array
    {
        $items = $this->rationItems($p, $b->items ?? null);
        $t = $this->targets($b);
        if (($b->mode ?? 'optimize') === 'manual') return self::analyse($items, array_map(static fn($it) => (float)($it['kg'] ?? 0), $items), $t);
        return self::optimize($items, $t);
    }

    private function rations(string $p, array $farm): array
    {
        $rows = $this->lv->all('SELECT id,grp,species,name,stage,head,cost_head,deduct,status,updated_at,author FROM lv_ration WHERE partner_id=? AND farm_id=? AND status<>\'arsiv\' ORDER BY status, name', [$p, $farm['id']]);
        $groups = $this->lv->all("SELECT grp, species, COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' GROUP BY grp, species ORDER BY grp", [$p, $farm['id']]);
        return ['rations' => $rows, 'groups' => $groups, 'stages' => self::STAGES, 'note' => self::NOTE];
    }

    private function ration(string $p, array $a, string $id): array
    {
        $r = $this->lv->one('SELECT * FROM lv_ration WHERE partner_id=? AND id=?', [$p, $id]);
        if (!$r) throw new RuntimeException('Rasyon bulunamadı.', 404);
        $f = $this->lv->farm($p, $a, $r['farm_id']);
        foreach (['params', 'targets', 'items', 'result'] as $k) $r[$k] = json_decode($r[$k], true) ?: [];
        $r['headNow'] = $this->headCount($p, $r['farm_id'], $r['grp'], $r['species']);
        if (empty($r['result']['health']) && !empty($r['result']['got']) && $r['targets']) $r['result']['health'] = self::assess($r['result']['got'] + ['nfc' => 0, 'fndf' => 0], ['basis' => ($r['targets']['basis'] ?? []) + ['species' => $r['species']]] + $r['targets']);
        $r['farm'] = $f['name'];
        $r['mixing'] = self::mixing($r['result']['lines'] ?? [], max(1, (int)($r['head'] ?: $r['headNow'])));
        return ['ration' => $r, 'feeds' => $this->library($p, false), 'stages' => self::STAGES, 'note' => self::NOTE];
    }

    /** Çiftlik ekibi için rasyon: yalnız kendi işletmesi; karışım sırası ve baş başına miktar. Fiyat yalnız hesap yetkisi olana. */
    private function fieldRation(array $m, array $farm, string $id): array
    {
        $p = $m['partner_id'];
        $r = $this->lv->one("SELECT id,grp,species,name,stage,head,cost_head,status,result,updated_at,author FROM lv_ration WHERE partner_id=? AND id=? AND farm_id=? AND status<>'arsiv'", [$p, $id, $farm['id']]);
        if (!$r) throw new RuntimeException('Rasyon bulunamadı.', 404);
        $res = json_decode((string)$r['result'], true) ?: [];
        $head = max(1, (int)($r['head'] ?: $this->headCount($p, $farm['id'], $r['grp'], $r['species'])));
        $lines = array_values(array_map(static fn($l) => ['name' => (string)($l['name'] ?? ''), 'kind' => (string)($l['kind'] ?? ''), 'kg' => (float)($l['kg'] ?? 0), 'dmKg' => (float)($l['dmKg'] ?? 0)], array_filter($res['lines'] ?? [], static fn($l) => (float)($l['kg'] ?? 0) > 0)));
        $fin = !empty($m['perms']['finance']);
        unset($r['result']);
        if (!$fin) $r['cost_head'] = null;
        return ['ration' => $r + ['dmi' => $res['got']['dmi'] ?? null], 'lines' => $lines, 'mixing' => self::mixing($lines, $head), 'stages' => self::STAGES, 'note' => self::NOTE];
    }

    private function headCount(string $p, string $farm, string $grp, string $species): int
    {
        return (int)$this->lv->one("SELECT COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' AND species=?".($grp !== '' ? ' AND grp=?' : ''), [$p, $farm, $species, ...($grp !== '' ? [$grp] : [])])['n'];
    }

    /** Karma (TMR) yükleme çizelgesi: kuru kaba → yaş kaba / silaj → kesif → mineral sırası, grup toplamı. */
    public static function mixing(array $lines, int $head): array
    {
        $order = ['kaba' => 1, 'yan' => 2, 'kesif' => 3, 'mineral' => 4];
        usort($lines, static fn($x, $y) => [$order[$x['kind']] ?? 5, $x['name']] <=> [$order[$y['kind']] ?? 5, $y['name']]);
        $sum = 0.0; $rows = [];
        foreach ($lines as $l) {
            if ($l['kg'] <= 0) continue;
            $tot = round($l['kg'] * $head, 1); $sum += $tot;
            $rows[] = ['name' => $l['name'], 'perHead' => $l['kg'], 'total' => $tot, 'cumulative' => round($sum, 1)];
        }
        return ['head' => $head, 'rows' => $rows, 'total' => round($sum, 1)];
    }

    private function rationSave(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $id = (string)($b->id ?? '');
        $species = isset(Livestock::SPECIES[$b->species ?? '']) ? (string)$b->species : 'sigir';
        $items = $this->rationItems($p, $b->items ?? null);
        $t = $this->targets($b);
        $manual = ($b->mode ?? 'optimize') === 'manual';
        $res = $manual ? self::analyse($items, array_map(static fn($it) => (float)($it['kg'] ?? 0), $items), $t) : self::optimize($items, $t);
        $grp = Livestock::str($b, 'group', 80);
        $head = (int)($b->head ?? 0);
        if ($head < 0 || $head > 100000) throw new RuntimeException('Baş sayısı geçersiz.', 422);
        $params = is_object($b->params ?? null) ? array_intersect_key((array)$b->params, array_flip(['bw', 'milk', 'fat', 'protein', 'adg', 'pregDays', 'targetBw'])) : [];
        $vals = [$farm['id'], $grp, $species, Livestock::str($b, 'name', 120, true, 'Rasyon adı'), $t['stage'], json_encode($params), json_encode($t), json_encode(array_map(static fn($it) => ['feed' => $it['feed']['id'], 'min' => $it['min'], 'max' => $it['max'], 'price' => $it['feed']['price']], $items)),
            json_encode($res, JSON_UNESCAPED_UNICODE), $head, $res['got']['cost'], !empty($b->deduct) ? 1 : 0];
        $now = Livestock::now();
        if ($id === '') {
            $id = Livestock::id();
            $this->db->prepare('INSERT INTO lv_ration(partner_id,id,farm_id,grp,species,name,stage,params,targets,items,result,head,cost_head,deduct,author,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$p, $id, ...$vals, Livestock::who($a), $now, $now]);
        } else {
            $old = $this->lv->one('SELECT farm_id FROM lv_ration WHERE partner_id=? AND id=?', [$p, $id]);
            if (!$old || $old['farm_id'] !== $farm['id']) throw new RuntimeException('Rasyon bulunamadı.', 404);
            $this->db->prepare('UPDATE lv_ration SET farm_id=?,grp=?,species=?,name=?,stage=?,params=?,targets=?,items=?,result=?,head=?,cost_head=?,deduct=?,updated_at=? WHERE partner_id=? AND id=?')
                ->execute([...$vals, $now, $p, $id]);
        }
        $this->lv->audit($p, $a, 'ration.save', $id, $vals[3]);
        return ['id' => $id, 'result' => $res];
    }

    /** Aynı işletme + grup + türde yalnız bir rasyon etkin olur; yenisi etkinleşince eskisi arşive alınır. */
    private function rationStatus(string $p, array $a, object $b, ?array $m): array
    {
        $r = $this->lv->one('SELECT * FROM lv_ration WHERE partner_id=? AND id=? FOR UPDATE', [$p, (string)($b->id ?? '')]);
        if (!$r) throw new RuntimeException('Rasyon bulunamadı.', 404);
        $this->lv->farm($p, $a, $r['farm_id']);
        $st = (string)($b->status ?? '');
        if (!in_array($st, ['aktif', 'taslak', 'arsiv'], true)) throw new RuntimeException('Durum geçersiz.', 422);
        if ($st === 'aktif') $this->db->prepare("UPDATE lv_ration SET status='arsiv',updated_at=? WHERE partner_id=? AND farm_id=? AND grp=? AND species=? AND status='aktif' AND id<>?")->execute([Livestock::now(), $p, $r['farm_id'], $r['grp'], $r['species'], $r['id']]);
        $this->db->prepare('UPDATE lv_ration SET status=?,deduct=?,updated_at=? WHERE partner_id=? AND id=?')->execute([$st, isset($b->deduct) ? (!empty($b->deduct) ? 1 : 0) : (int)$r['deduct'], Livestock::now(), $p, $r['id']]);
        $this->lv->audit($p, $a, 'ration.status', $r['id'], $st);
        return ['ok' => true];
    }

    /* ------------------------------------------------------------------ yem deposu */

    private function stockView(string $p, array $farm): array
    {
        $lib = [];
        foreach ($this->library($p, true) as $f) $lib[$f['id']] = $f;
        $since = self::addDays(self::today(), -14);
        $rows = $this->lv->all("SELECT feed_id, SUM(kg) bal, SUM(CASE WHEN kg<0 AND kind IN ('tuketim','zayi') AND day>=? THEN -kg ELSE 0 END) used14,
            MAX(CASE WHEN kind='alim' THEN day END) last_buy FROM lv_feedmove WHERE partner_id=? AND farm_id=? AND voided=0 GROUP BY feed_id", [$since, $p, $farm['id']]);
        $price = [];
        foreach ($this->lv->all("SELECT feed_id, amount/kg unit FROM lv_feedmove m WHERE partner_id=? AND farm_id=? AND kind='alim' AND voided=0 AND kg>0 AND amount>0 AND day=(SELECT MAX(day) FROM lv_feedmove x WHERE x.partner_id=m.partner_id AND x.farm_id=m.farm_id AND x.feed_id=m.feed_id AND x.kind='alim' AND x.voided=0 AND x.amount>0)", [$p, $farm['id']]) as $r) $price[$r['feed_id']] = (float)$r['unit'];
        $out = []; $value = 0.0;
        foreach ($rows as $r) {
            $f = $lib[$r['feed_id']] ?? ['name' => $r['feed_id'], 'kind' => ''];
            $daily = round((float)$r['used14'] / 14, 2);
            $bal = round((float)$r['bal'], 2);
            $days = $daily > 0 ? (int)floor(max(0, $bal) / $daily) : null;
            $unit = $price[$r['feed_id']] ?? (float)($f['price'] ?? 0);
            $value += max(0, $bal) * $unit;
            $out[] = ['feed' => $r['feed_id'], 'name' => $f['name'], 'kind' => $f['kind'], 'balance' => $bal, 'daily' => $daily, 'daysLeft' => $days, 'unitPrice' => round($unit, 2),
                'lastBuy' => $r['last_buy'], 'level' => $bal < 0 ? 'eksik' : ($days !== null && $days < 7 ? 'kritik' : ($days !== null && $days < 14 ? 'az' : 'iyi'))];
        }
        usort($out, static fn($x, $y) => [$x['daysLeft'] ?? 9999, $x['name']] <=> [$y['daysLeft'] ?? 9999, $y['name']]);
        $moves = $this->lv->all('SELECT id,feed_id,kind,day,kg,amount,supplier,note,author,voided,ration_id FROM lv_feedmove WHERE partner_id=? AND farm_id=? ORDER BY day DESC, created_at DESC LIMIT 200', [$p, $farm['id']]);
        foreach ($moves as &$mv) $mv['name'] = $lib[$mv['feed_id']]['name'] ?? $mv['feed_id'];
        unset($mv);
        $active = $this->lv->all("SELECT id,name,grp,species,cost_head,head,deduct FROM lv_ration WHERE partner_id=? AND farm_id=? AND status='aktif'", [$p, $farm['id']]);
        $perHead = 0.0; $heads = 0;
        foreach ($active as &$ra) { $ra['headNow'] = $this->headCount($p, $farm['id'], $ra['grp'], $ra['species']); $perHead += (float)$ra['cost_head'] * $ra['headNow']; $heads += $ra['headNow']; }
        unset($ra);
        return ['stock' => $out, 'moves' => $moves, 'value' => round($value, 2), 'rations' => $active, 'dailyFeedCost' => round($perHead, 2), 'costPerHead' => $heads ? round($perHead / $heads, 2) : null];
    }

    /** Yem alımı (+), tüketim / zayi (−) ve sayım (fiili miktar → fark kaydı). Alım otomatik olarak çiftlik giderine yazılır. */
    private function stockMove(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $m ? ['id' => $m['farm_id'], 'name' => $m['farm']] : $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $op = Livestock::opKey($b);
        $this->lv->one('SELECT id FROM lv_farm WHERE partner_id=? AND id=? FOR UPDATE', [$p, $farm['id']]);
        if ($prev = $this->lv->one('SELECT id FROM lv_feedmove WHERE partner_id=? AND op_key=? FOR UPDATE', [$p, $op])) return ['id' => $prev['id'], 'duplicate' => true];
        $feed = $this->feedOf($p, (string)($b->feed ?? ''));
        $kind = (string)($b->kind ?? '');
        if (!in_array($kind, ['alim', 'tuketim', 'zayi', 'sayim'], true)) throw new RuntimeException('Hareket türü seçin.', 422);
        $day = Livestock::day($b, 'day', true, 'Tarih');
        if ($day > self::addDays(self::today(), 1)) throw new RuntimeException('İleri tarihli yem hareketi girilemez.', 422);
        $kg = Livestock::num($b, 'kg', 0, 10000000, 'Miktar');
        if ($kg === null || ($kg <= 0 && $kind !== 'sayim')) throw new RuntimeException('Miktarı (kg) girin.', 422);
        $amount = $kind === 'alim' ? (Livestock::num($b, 'amount', 0, 100000000, 'Tutar') ?? 0.0) : 0.0;
        if ($kind === 'sayim') {
            // Satır kilidi: aynı anda iki sayım farkı yazılmaz.
            $this->lv->one('SELECT id FROM lv_farm WHERE partner_id=? AND id=? FOR UPDATE', [$p, $farm['id']]);
            $bal = (float)$this->lv->one('SELECT COALESCE(SUM(kg),0) s FROM lv_feedmove WHERE partner_id=? AND farm_id=? AND feed_id=? AND voided=0 FOR UPDATE', [$p, $farm['id'], $feed['id']])['s'];
            $delta = round($kg - $bal, 2);
        } else $delta = $kind === 'alim' ? $kg : -$kg;
        $id = Livestock::id();
        try {
            $this->db->prepare('INSERT INTO lv_feedmove(partner_id,id,op_key,farm_id,feed_id,kind,day,kg,amount,supplier,note,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$p, $id, $op, $farm['id'], $feed['id'], $kind, $day, $delta, self::money($amount), Livestock::str($b, 'supplier', 120), Livestock::str($b, 'note', 300), Livestock::who($a), Livestock::now()]);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            $prev = $this->lv->one('SELECT id FROM lv_feedmove WHERE partner_id=? AND op_key=? FOR UPDATE', [$p, $op]);
            return ['id' => $prev['id'] ?? '', 'duplicate' => true];
        }
        if ($kind === 'alim' && $amount > 0) {
            $this->ledgerInsert($p, $a, $farm['id'], $day, 'gider', 'yem', $amount, $kg, 'kg', $feed['name'].($b->supplier ?? '' ? ' · '.Livestock::str($b, 'supplier', 120) : ''), 'feedmove:'.$id, 'fm:'.$id);
            // Son alım fiyatı kütüphanedeki birim fiyatı günceller (rasyon maliyeti gerçek fiyatla hesaplanır).
            $unit = round($amount / $kg, 2);
            $this->db->prepare('INSERT INTO lv_feedlib(partner_id,id,name,kind,dm,nel,cp,ndf,ca,p,forage,max_kg,price,source,author,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE price=VALUES(price),updated_at=VALUES(updated_at)')
                ->execute([$p, $feed['id'], $feed['name'], $feed['kind'], $feed['dm'], $feed['nel'], $feed['cp'], $feed['ndf'], $feed['ca'], $feed['p'], $feed['forage'] ? 1 : 0, $feed['maxKg'], $unit, $feed['source'], Livestock::who($a), Livestock::now()]);
        }
        $this->lv->audit($p, $a, 'feed.move', $id, $kind.' '.$feed['name'].' '.$delta);
        return ['id' => $id, 'delta' => $delta];
    }

    private function stockVoid(string $p, array $a, object $b, ?array $m): array
    {
        $r = $this->lv->one('SELECT * FROM lv_feedmove WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$r || ($m && $r['farm_id'] !== $m['farm_id'])) throw new RuntimeException('Hareket bulunamadı.', 404);
        if (!$m) $this->lv->farm($p, $a, $r['farm_id']);
        if ($m && ($r['author'] !== Livestock::who($a) || $r['created_at'] < (new \DateTimeImmutable('-24 hours', new \DateTimeZone(Livestock::TZ)))->format('Y-m-d H:i:s'))) throw new RuntimeException('Bu kaydı yalnız veteriner hekiminiz iptal edebilir.', 403);
        $this->db->prepare('UPDATE lv_feedmove SET voided=1 WHERE partner_id=? AND id=?')->execute([$p, $r['id']]);
        $this->db->prepare("UPDATE lv_ledger SET voided=1 WHERE partner_id=? AND ref=?")->execute([$p, 'feedmove:'.$r['id']]);
        $this->lv->audit($p, $a, 'feed.void', $r['id']);
        return ['ok' => true];
    }

    /**
     * Etkin rasyonu "depodan düş" işaretli gruplar için o günün tüketimini yazar. İşlem anahtarı rasyon + gün + yem olduğundan
     * görev iki kez çalışsa da (veya aynı anda iki süreç) çift düşüm olmaz. Günlük yem kaydına (lv_feed) da yazar; elle girilmiş
     * kayıt varsa ona dokunmaz.
     */
    public function autoDeduct(string $p, string $farm, string $day): int
    {
        $this->ensure();
        $added = 0;
        foreach ($this->lv->all("SELECT * FROM lv_ration WHERE partner_id=? AND farm_id=? AND status='aktif' AND deduct=1", [$p, $farm]) as $r) {
            $head = $this->headCount($p, $farm, $r['grp'], $r['species']);
            if ($head < 1) continue;
            $res = json_decode($r['result'], true) ?: [];
            $kgAll = 0.0; $dmAll = 0.0; $cost = 0.0;
            foreach ($res['lines'] ?? [] as $l) {
                if (($l['kg'] ?? 0) <= 0) continue;
                $kg = round($l['kg'] * $head, 2); $kgAll += $kg; $dmAll += $l['dmKg'] * $head; $cost += $l['cost'] * $head;
                $q = $this->db->prepare("INSERT IGNORE INTO lv_feedmove(partner_id,id,op_key,farm_id,feed_id,kind,day,kg,note,ration_id,author,created_at) VALUES (?,?,?,?,?,'tuketim',?,?,?,?,?,?)");
                $q->execute([$p, Livestock::id(), 'auto:'.$r['id'].':'.$day.':'.substr($l['feed'], 0, 40), $farm, $l['feed'], $day, -$kg, mb_substr('Otomatik düşüm · '.$r['name'].' · '.$head.' baş', 0, 300), $r['id'], 'Otomatik', Livestock::now()]);
                $added += $q->rowCount();
            }
            try {
                $this->db->prepare('INSERT IGNORE INTO lv_feed(partner_id,id,farm_id,grp,day,head,kg_asfed,kg_dm,cost,note,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$p, Livestock::id(), $farm, $r['grp'], $day, $head, round($kgAll, 1), round($dmAll, 1), round($cost, 2), mb_substr('Rasyon: '.$r['name'], 0, 300), Livestock::now()]);
            } catch (\PDOException) { /* günlük yem kaydının sütunları farklıysa depo düşümü yine geçerlidir */ }
        }
        return $added;
    }

    /* ------------------------------------------------------------------ çiftlik gelir-gideri */

    private function ledgerInsert(string $p, array $a, string $farm, string $day, string $kind, string $cat, float $amount, ?float $qty, string $unit, string $note, string $ref, string $op): string
    {
        $this->lv->one('SELECT id FROM lv_farm WHERE partner_id=? AND id=? FOR UPDATE', [$p, $farm]);
        if ($prev = $this->lv->one('SELECT id FROM lv_ledger WHERE partner_id=? AND op_key=? FOR UPDATE', [$p, $op])) return $prev['id'];
        $id = Livestock::id();
        try {
            $this->db->prepare('INSERT INTO lv_ledger(partner_id,id,op_key,farm_id,day,kind,cat,amount,qty,unit,note,ref,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$p, $id, $op, $farm, $day, $kind, $cat, self::money($amount), $qty === null ? null : round($qty, 2), mb_substr($unit, 0, 12), mb_substr($note, 0, 300), mb_substr($ref, 0, 60), Livestock::who($a), Livestock::now()]);
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            return (string)($this->lv->one('SELECT id FROM lv_ledger WHERE partner_id=? AND op_key=? FOR UPDATE', [$p, $op])['id'] ?? '');
        }
        return $id;
    }

    private function ledgerSave(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $m ? ['id' => $m['farm_id']] : $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $op = Livestock::opKey($b);
        $kind = (string)($b->kind ?? '');
        $cat = (string)($b->cat ?? '');
        if ($kind === 'gelir' ? !isset(self::INCOME[$cat]) : ($kind === 'gider' ? !isset(self::EXPENSE[$cat]) : true)) throw new RuntimeException('Gelir / gider türünü seçin.', 422);
        $amount = Livestock::num($b, 'amount', 0.01, 100000000, 'Tutar');
        if ($amount === null) throw new RuntimeException('Tutarı girin.', 422);
        $day = Livestock::day($b, 'day', true, 'Tarih');
        $id = $this->ledgerInsert($p, $a, $farm['id'], $day, $kind, $cat, $amount, Livestock::num($b, 'qty', 0, 100000000, 'Miktar'), Livestock::str($b, 'unit', 12), Livestock::str($b, 'note', 300), '', $op);
        $this->lv->audit($p, $a, 'ledger.save', $id, $kind.' '.$cat.' '.$amount);
        return ['id' => $id];
    }

    private function ledgerVoid(string $p, array $a, object $b, ?array $m): array
    {
        $r = $this->lv->one('SELECT * FROM lv_ledger WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$r || ($m && $r['farm_id'] !== $m['farm_id'])) throw new RuntimeException('Kayıt bulunamadı.', 404);
        if (!$m) $this->lv->farm($p, $a, $r['farm_id']);
        if (str_starts_with($r['ref'], 'feedmove:')) throw new RuntimeException('Yem alımından gelen gider, yem deposundaki alım iptal edilerek kaldırılır.', 409);
        if (str_starts_with($r['ref'], 'bill:')) throw new RuntimeException('Klinik fişinden gelen gider klinik muhasebesinden düzeltilir.', 409);
        $this->db->prepare('UPDATE lv_ledger SET voided=1 WHERE partner_id=? AND id=?')->execute([$p, $r['id']]);
        $this->lv->audit($p, $a, 'ledger.void', $r['id']);
        return ['ok' => true];
    }

    /** Ayın tank kayıtlarından süt geliri: litre × litre fiyatı. Aynı ay ikinci kez çalıştırılırsa yeni satır açılmaz. */
    private function ledgerMilk(string $p, array $a, object $b, ?array $m): array
    {
        $farm = $m ? ['id' => $m['farm_id']] : $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $month = (string)($b->month ?? '');
        if (!preg_match('/\A(20\d\d)-(0[1-9]|1[0-2])\z/', $month)) throw new RuntimeException('Ay seçin.', 422);
        $price = Livestock::num($b, 'price', 0.01, 10000, 'Süt litre fiyatı');
        if ($price === null) throw new RuntimeException('Süt litre fiyatını girin.', 422);
        $l = (float)$this->lv->one("SELECT COALESCE(SUM(liters),0) l FROM lv_tank WHERE partner_id=? AND farm_id=? AND day BETWEEN ? AND LAST_DAY(?)", [$p, $farm['id'], $month.'-01', $month.'-01'])['l'];
        if ($l <= 0) throw new RuntimeException('Bu ay için tank kaydı yok.', 422);
        $op = 'milk:'.$farm['id'].':'.$month;
        if ($this->lv->one('SELECT id FROM lv_ledger WHERE partner_id=? AND op_key=? AND voided=0', [$p, $op])) throw new RuntimeException('Bu ayın süt geliri zaten yazılmış. Değiştirmek için önce mevcut kaydı iptal edin.', 409);
        $this->db->prepare('DELETE FROM lv_ledger WHERE partner_id=? AND op_key=? AND voided=1')->execute([$p, $op]);
        $last = (new \DateTimeImmutable($month.'-01'))->modify('last day of this month')->format('Y-m-d');
        $id = $this->ledgerInsert($p, $a, $farm['id'], min($last, self::today()), 'gelir', 'sut', $l * $price, $l, 'litre', 'Tank kayıtlarından süt geliri · '.$month.' · '.$price.' TL/L', 'milk:'.$month, $op);
        return ['id' => $id, 'liters' => $l, 'amount' => round($l * $price, 2)];
    }

    private function ledger(string $p, array $farm, array $q): array
    {
        $to = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string)($q['to'] ?? '')) ? $q['to'] : self::today();
        $from = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string)($q['from'] ?? '')) ? $q['from'] : (new \DateTimeImmutable($to))->modify('first day of this month')->modify('-11 months')->format('Y-m-d');
        if ($from > $to) [$from, $to] = [$to, $from];
        $rows = $this->lv->all('SELECT id,day,kind,cat,amount,qty,unit,note,ref,author,voided FROM lv_ledger WHERE partner_id=? AND farm_id=? AND day BETWEEN ? AND ? ORDER BY day DESC, created_at DESC LIMIT 1000', [$p, $farm['id'], $from, $to]);
        $months = []; $cats = []; $inc = 0.0; $exp = 0.0;
        foreach ($rows as $r) {
            if ((int)$r['voided']) continue;
            $mo = substr($r['day'], 0, 7); $v = (float)$r['amount'];
            $months[$mo] ??= ['month' => $mo, 'gelir' => 0.0, 'gider' => 0.0];
            $months[$mo][$r['kind']] += $v;
            $cats[$r['kind'].':'.$r['cat']] = ($cats[$r['kind'].':'.$r['cat']] ?? 0) + $v;
            if ($r['kind'] === 'gelir') $inc += $v; else $exp += $v;
        }
        ksort($months);
        $catList = [];
        foreach ($cats as $k => $v) { [$kind, $cat] = explode(':', $k); $catList[] = ['kind' => $kind, 'cat' => $cat, 'label' => ($kind === 'gelir' ? self::INCOME : self::EXPENSE)[$cat] ?? $cat, 'amount' => round($v, 2)]; }
        usort($catList, static fn($x, $y) => $y['amount'] <=> $x['amount']);
        $liters = (float)$this->lv->one('SELECT COALESCE(SUM(liters),0) l FROM lv_tank WHERE partner_id=? AND farm_id=? AND day BETWEEN ? AND ?', [$p, $farm['id'], $from, $to])['l'];
        $head = (int)$this->lv->one("SELECT COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif'", [$p, $farm['id']])['n'];
        $days = max(1, (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1);
        $feed = $cats['gider:yem'] ?? 0.0; $milkInc = $cats['gelir:sut'] ?? 0.0;
        return ['rows' => $rows, 'months' => array_values(array_map(static fn($r) => ['month' => $r['month'], 'gelir' => round($r['gelir'], 2), 'gider' => round($r['gider'], 2), 'net' => round($r['gelir'] - $r['gider'], 2)], $months)),
            'cats' => $catList, 'income' => round($inc, 2), 'expense' => round($exp, 2), 'net' => round($inc - $exp, 2), 'from' => $from, 'to' => $to,
            'kpi' => ['liters' => round($liters, 1), 'costPerLiter' => $liters > 0 ? round($exp / $liters, 2) : null, 'feedShare' => $exp > 0 ? round($feed / $exp * 100, 1) : null,
                'costPerHeadDay' => $head ? round($exp / $head / $days, 2) : null, 'iofc' => $head ? round(($milkInc - $feed) / $head / $days, 2) : null, 'head' => $head, 'days' => $days],
            'income_cats' => self::INCOME, 'expense_cats' => self::EXPENSE, 'separate' => 'Çiftlik hesabı klinik muhasebesinden ayrıdır; klinik kasasını ve cirosunu etkilemez.'];
    }

    /* ------------------------------------------------------------------ ziyaret fişi → klinik carisi */

    private function clients(string $p, array $a, string $q): array
    {
        if (!ClinicAccess::allowed($a, 'clients')) throw new RuntimeException('Müşteri listesini görme yetkiniz yok.', 403);
        $state = (new WorkspaceRepository($this->db))->only('partner:'.$p, ['clients']);
        $q = mb_strtolower(trim($q), 'UTF-8'); $digits = preg_replace('/\D/', '', $q) ?? '';
        $out = [];
        foreach ($state->clients ?? [] as $c) {
            if (($a['role'] ?? '') !== 'dealer' && isset($c->branch) && $c->branch !== '' && $c->branch !== (string)($a['branch_id'] ?? '')) continue;
            $name = (string)($c->name ?? '');
            if ($q !== '' && !str_contains(mb_strtolower($name, 'UTF-8'), $q) && !($digits !== '' && str_contains(preg_replace('/\D/', '', (string)($c->phone ?? '')) ?? '', $digits))) continue;
            $out[] = ['id' => (string)$c->id, 'name' => $name, 'phone' => (string)($c->phone ?? '')];
            if (count($out) >= 20) break;
        }
        return $out;
    }

    private function farmClient(string $p, array $a, object $b): array
    {
        $f = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $id = mb_substr((string)($b->client ?? ''), 0, 80);
        if ($id !== '' && !$this->clientRow($p, $id)) throw new RuntimeException('Müşteri bulunamadı.', 404);
        $this->db->prepare('UPDATE lv_farm SET client_id=?,updated_at=? WHERE partner_id=? AND id=?')->execute([$id, Livestock::now(), $p, $f['id']]);
        $this->lv->audit($p, $a, 'farm.client', $f['id'], $id);
        return ['ok' => true];
    }

    private function clientRow(string $p, string $id): ?object
    {
        $state = (new WorkspaceRepository($this->db))->only('partner:'.$p, ['clients']);
        foreach ($state->clients ?? [] as $c) if ((string)$c->id === $id) return $c;
        return null;
    }

    /** Fiş önerisi: ziyaret günü işletmede kaydedilen uygulamalar (ilaç adı, miktar) + ziyaret ücreti satırı. */
    private function billPrepare(string $p, array $a, string $visit): array
    {
        $v = $this->lv->one('SELECT * FROM lv_visit WHERE partner_id=? AND id=?', [$p, $visit]);
        if (!$v) throw new RuntimeException('Ziyaret bulunamadı.', 404);
        $f = $this->lv->farm($p, $a, $v['farm_id']);
        $done = $this->lv->one('SELECT sale_id,amount,created_at,author FROM lv_bill WHERE partner_id=? AND visit_id=?', [$p, $visit]);
        $adm = $this->lv->all("SELECT d.product_id,d.product_name,SUM(GREATEST(d.qty,1)) qty,COUNT(*) n FROM lv_admin d WHERE d.partner_id=? AND d.farm_id=? AND d.voided=0 AND d.skipped=0 AND DATE(d.at)=? GROUP BY d.product_id,d.product_name", [$p, $f['id'], $v['day']]);
        $prices = [];
        if ($adm) {
            $st = (new WorkspaceRepository($this->db))->only('partner:'.$p, ['products']);
            foreach ($st->products ?? [] as $pr) $prices[$pr->id] = (string)($pr->price ?? '0');
        }
        $lines = [['name' => 'Saha ziyareti · '.$f['name'], 'quantity' => 1, 'price' => '', 'vat' => '20']];
        foreach ($adm as $r) $lines[] = ['name' => $r['product_name'].' ('.$r['n'].' uygulama)', 'quantity' => (int)$r['qty'], 'price' => $prices[$r['product_id']] ?? '', 'vat' => '10'];
        $client = $f['client_id'] !== '' ? $this->clientRow($p, $f['client_id']) : null;
        return ['visit' => $v, 'farm' => ['id' => $f['id'], 'name' => $f['name'], 'owner' => $f['owner_name'], 'phone' => $f['phone']],
            'client' => $client ? ['id' => (string)$client->id, 'name' => (string)($client->name ?? ''), 'phone' => (string)($client->phone ?? '')] : null, 'lines' => $lines, 'billed' => $done,
            'hint' => 'İlaç satırları stoktan ikinci kez düşülmez (uygulama kaydında düşüldü). Fiş, müşterinin carisine açık satış (ödenmedi) olarak yazılır.'];
    }

    private function billCreate(string $p, array $a, object $b): array
    {
        if (!ClinicAccess::allowed($a, 'sales', true)) throw new RuntimeException('Satış ekleme yetkiniz yok.', 403);
        $v = $this->lv->one('SELECT * FROM lv_visit WHERE partner_id=? AND id=? FOR UPDATE', [$p, (string)($b->visit ?? '')]);
        if (!$v) throw new RuntimeException('Ziyaret bulunamadı.', 404);
        $f = $this->lv->farm($p, $a, $v['farm_id']);
        if ($this->lv->one('SELECT 1 FROM lv_bill WHERE partner_id=? AND visit_id=? FOR UPDATE', [$p, $v['id']])) throw new RuntimeException('Bu ziyaretin fişi zaten carisine yazılmış.', 409);
        $clientId = mb_substr((string)($b->client ?? ''), 0, 80);
        $raw = $b->lines ?? [];
        if (!is_array($raw) || !$raw || count($raw) > 30) throw new RuntimeException('Fişte 1–30 satır olmalıdır.', 422);
        $repo = new WorkspaceRepository($this->db);
        $ws = 'partner:'.$p;
        $lock = $this->db->prepare('SELECT revision FROM clinic_workspace WHERE user_id=? FOR UPDATE');
        $lock->execute([$ws]);
        $head = (int)$lock->fetchColumn();
        $cur = $repo->load($ws);
        if ($head < 1 || $cur['revision'] !== $head) throw new RuntimeException('Kayıtlar güncellendi. Tekrar deneyin.', 409);
        $state = $cur['state']; $old = clone $state;
        foreach (['sales', 'collections', 'purchases', 'payments', 'expenses', 'stockMoves', 'stockLots', 'products'] as $k) $old->$k = $state->$k ?? [];
        $client = null;
        foreach ($state->clients ?? [] as $c) if ((string)$c->id === $clientId) { $client = $c; break; }
        if (!$client) throw new RuntimeException('Fişin yazılacağı müşteriyi (cari) seçin.', 422);
        $lines = [];
        foreach ($raw as $l) {
            if (!is_object($l)) throw new RuntimeException('Fiş satırı geçersiz.', 422);
            $name = trim(mb_substr((string)($l->name ?? ''), 0, 160));
            if ($name === '') throw new RuntimeException('Satır adı boş olamaz.', 422);
            $qty = (int)($l->quantity ?? 1);
            if ($qty < 1 || $qty > 100000) throw new RuntimeException($name.': adet geçersiz.', 422);
            $price = str_replace(',', '.', trim((string)($l->price ?? '')));
            if (!preg_match('/\A\d{1,8}(\.\d{1,2})?\z/', $price)) throw new RuntimeException($name.': birim fiyatı girin.', 422);
            $vat = in_array((string)($l->vat ?? '20'), ['0', '1', '10', '20'], true) ? (string)$l->vat : '20';
            // Ürün kimliği bağlanmaz: stok uygulama kaydında düşüldü, burada ikinci kez düşülmez.
            $lines[] = ['product' => '', 'name' => $name, 'quantity' => (string)$qty, 'price' => self::money((float)$price), 'vat' => $vat, 'taxMode' => 'KDV Dahil', 'discountAmount' => '0', 'stock' => 'Hayır'];
        }
        $id = bin2hex(random_bytes(16));
        $sale = (object)['id' => $id, 'branch' => $f['branch'], 'date' => self::today(), 'detail' => mb_substr('Büyükbaş saha ziyareti · '.$f['name'], 0, 160), 'client' => (string)$client->id, 'patient' => '',
            'items' => WebBuilder::json($lines), 'stockAllocations' => '[]', 'amount' => '0', 'discount' => self::money(max(0.0, (float)($b->discount ?? 0))), 'discountType' => 'GenelToplamTL', 'paid' => '0', 'method' => '',
            'publicNotes' => 'Büyükbaş ziyareti · '.$v['day'], 'livestockVisit' => $v['id'], 'createdBy' => Livestock::who($a)];
        $sale->amount = HomeVisit::decimal(Finance::saleTotal($sale, Finance::index($state->products ?? [])));
        if (Finance::money($sale->amount) <= 0) throw new RuntimeException('Fiş tutarı sıfır olamaz.', 422);
        $state->sales[] = $sale;
        Finance::validate($old, $state);
        if ($repo->save($ws, $head, $state) === null) throw new RuntimeException('Kayıtlar güncellendi. Tekrar deneyin.', 409);
        $this->db->prepare('INSERT INTO lv_bill(partner_id,visit_id,sale_id,farm_id,client_id,amount,author,created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$p, $v['id'], $id, $f['id'], (string)$client->id, $sale->amount, Livestock::who($a), Livestock::now()]);
        if ($f['client_id'] === '') $this->db->prepare('UPDATE lv_farm SET client_id=? WHERE partner_id=? AND id=?')->execute([(string)$client->id, $p, $f['id']]);
        // Aynı tutar çiftlik hesabına "veteriner hizmeti" gideri olarak yansır (çiftçinin kendi kâr-zararı için).
        $this->ledgerInsert($p, $a, $f['id'], self::today(), 'gider', 'veteriner', (float)$sale->amount, null, '', 'Klinik fişi · '.$v['day'], 'bill:'.$id, 'bill:'.$v['id']);
        $this->lv->audit($p, $a, 'visit.bill', $v['id'], $sale->amount);
        return ['sale' => $id, 'amount' => $sale->amount];
    }

    /* ------------------------------------------------------------------ grafikler */

    /** Wood eğrisi y = a·t^b·e^(−ct): log-doğrusal en küçük kareler. En az 3 farklı gün gerekir. */
    public static function wood(array $pts): ?array
    {
        $pts = array_values(array_filter($pts, static fn($x) => $x[0] >= 1 && $x[1] > 0));
        if (count($pts) < 3) return null;
        // Normal denklemler: ln y = ln a + b ln t − c t
        $S = array_fill(0, 3, array_fill(0, 4, 0.0));
        foreach ($pts as [$t, $y]) {
            $r = [1.0, log($t), -$t]; $v = log($y);
            for ($i = 0; $i < 3; $i++) { for ($j = 0; $j < 3; $j++) $S[$i][$j] += $r[$i] * $r[$j]; $S[$i][3] += $r[$i] * $v; }
        }
        for ($i = 0; $i < 3; $i++) {
            $mx = $i; for ($k = $i + 1; $k < 3; $k++) if (abs($S[$k][$i]) > abs($S[$mx][$i])) $mx = $k;
            [$S[$i], $S[$mx]] = [$S[$mx], $S[$i]];
            if (abs($S[$i][$i]) < 1e-12) return null;
            for ($k = 0; $k < 3; $k++) if ($k !== $i) { $f = $S[$k][$i] / $S[$i][$i]; for ($j = $i; $j < 4; $j++) $S[$k][$j] -= $f * $S[$i][$j]; }
        }
        $la = $S[0][3] / $S[0][0]; $b = $S[1][3] / $S[1][1]; $c = $S[2][3] / $S[2][2];
        if (!is_finite($la) || !is_finite($b) || !is_finite($c) || $b <= 0 || $c <= 0 || $b > 1.5 || $c > 0.05) return null;
        return ['a' => exp($la), 'b' => $b, 'c' => $c];
    }

    /** 305 gün tahmini: girilmiş günlerde gerçek, diğer günlerde eğri (eğri kurulamazsa son 30 gün ortalamasıyla). */
    public static function project305(array $pts, ?array $w): ?float
    {
        if (!$pts) return null;
        $byDay = [];
        foreach ($pts as [$t, $y]) if ($t >= 1 && $t <= 305) $byDay[(int)$t] = $y;
        $last = max(array_keys($byDay) ?: [0]);
        if (!$last) return null;
        $tail = array_slice(array_values($byDay), -30);
        $avg = array_sum($tail) / max(1, count($tail));
        $sum = 0.0;
        for ($t = 1; $t <= 305; $t++) {
            if (isset($byDay[$t])) $sum += $byDay[$t];
            elseif ($w) $sum += $w['a'] * $t ** $w['b'] * exp(-$w['c'] * $t);
            elseif ($t > $last) $sum += $avg * max(0.0, 1 - 0.0025 * ($t - $last));
            else $sum += $avg;
        }
        return round($sum, 0);
    }

    private function lactationPoints(string $p, string $animal, string $calving): array
    {
        $rows = $this->lv->all("SELECT DATE(at) d, SUM(num) l FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='milk' AND voided=0 AND at>=? AND at<DATE_ADD(?, INTERVAL 320 DAY) GROUP BY DATE(at) ORDER BY d", [$p, $animal, $calving, $calving]);
        $c = new \DateTimeImmutable(substr($calving, 0, 10));
        return array_map(static fn($r) => [(int)$c->diff(new \DateTimeImmutable($r['d']))->days, (float)$r['l']], $rows);
    }

    private function animalCurve(string $p, array $an): array
    {
        $calv = $this->lv->all("SELECT at FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='calving' AND voided=0 ORDER BY at DESC LIMIT 4", [$p, $an['id']]);
        $out = [];
        foreach ($calv as $i => $c) {
            $pts = $this->lactationPoints($p, $an['id'], $c['at']);
            $w = self::wood($pts);
            $out[] = ['calving' => substr($c['at'], 0, 10), 'lactation' => max(1, (int)$an['lactation'] - $i), 'points' => $pts, 'wood' => $w, 'est305' => self::project305($pts, $w),
                'peak' => $w ? ['dim' => (int)round($w['b'] / $w['c']), 'liters' => round($w['a'] * ($w['b'] / $w['c']) ** $w['b'] * exp(-$w['b']), 1)] : null];
        }
        $weights = $this->lv->all("SELECT DATE(at) d, num kg FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='weight' AND voided=0 ORDER BY at LIMIT 300", [$p, $an['id']]);
        return ['lactations' => $out, 'weights' => $weights, 'birth' => $an['birth'], 'species' => $an['species']];
    }

    /**
     * İşletme grafikleri: sürü laktasyon eğrisi (1., 2., 3+ laktasyon ortalaması, 10 günlük dilimler) ve 305 gün tahminleri,
     * büyüme eğrisi (yaşa göre ağırlık noktaları + hedef çizgi), gebelik dağılımı (beklenen doğum ayları ve üreme durumu).
     */
    private function charts(string $p, array $a, array $farm, array $q): array
    {
        $since = (new \DateTimeImmutable('today', new \DateTimeZone(Livestock::TZ)))->modify('-420 days')->format('Y-m-d');
        $cows = $this->lv->all("SELECT a.id,a.tag,a.name,a.lactation,a.species,(SELECT MAX(e.at) FROM lv_event e WHERE e.partner_id=a.partner_id AND e.animal_id=a.id AND e.kind='calving' AND e.voided=0) calved
            FROM lv_animal a WHERE a.partner_id=? AND a.farm_id=? AND a.status='aktif' AND a.sex='D' AND a.lactation>0 LIMIT 3000", [$p, $farm['id']]);
        $bins = ['1' => [], '2' => [], '3' => []]; $est = [];
        foreach ($cows as $c) {
            if (!$c['calved'] || $c['calved'] < $since) continue;
            $pts = $this->lactationPoints($p, $c['id'], $c['calved']);
            if (!$pts) continue;
            $grp = (string)min(3, max(1, (int)$c['lactation']));
            foreach ($pts as [$t, $y]) { $k = (int)floor($t / 10) * 10 + 5; if ($k <= 305) $bins[$grp][$k][] = $y; }
            $w = self::wood($pts);
            $e = self::project305($pts, $w);
            if ($e !== null) $est[] = ['id' => $c['id'], 'tag' => $c['tag'] ?: $c['name'], 'lactation' => (int)$c['lactation'], 'dim' => end($pts)[0], 'est305' => $e, 'fit' => (bool)$w];
        }
        $curves = [];
        foreach ($bins as $g => $b) {
            ksort($b);
            $curves[] = ['lactation' => $g === '3' ? '3+' : $g, 'points' => array_map(static fn($k, $v) => [$k, round(array_sum($v) / count($v), 1), count($v)], array_keys($b), array_values($b))];
        }
        usort($est, static fn($x, $y) => $y['est305'] <=> $x['est305']);
        // Büyüme: son 2 yılda doğan hayvanların tartımları (yaş günü, kg).
        $growth = $this->lv->all("SELECT a.id,a.tag,a.species,a.sex,DATEDIFF(e.at,a.birth) age,e.num kg FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id
            WHERE e.partner_id=? AND e.farm_id=? AND e.kind='weight' AND e.voided=0 AND a.birth IS NOT NULL AND a.birth>=DATE_SUB(CURDATE(), INTERVAL 30 MONTH) AND a.status='aktif' ORDER BY a.id,e.at LIMIT 6000", [$p, $farm['id']]);
        $sp = $this->lv->one("SELECT species, COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' GROUP BY species ORDER BY n DESC LIMIT 1", [$p, $farm['id']])['species'] ?? 'sigir';
        $target = match ($sp) {
            'koyun', 'keci' => [[0, 4], [60, 18], [120, 30], [240, 42], [365, 50], [540, 58]],
            'manda' => [[0, 35], [90, 95], [180, 150], [365, 250], [540, 340], [730, 420]],
            default => [[0, 40], [60, 85], [180, 190], [365, 330], [450, 380], [540, 430], [730, 560]],
        };
        // Gebelik dağılımı
        $fem = $this->lv->all("SELECT id,species,sex,birth FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' AND sex='D' LIMIT 5000", [$p, $farm['id']]);
        $evs = $fem ? $this->lv->reproEventsMany($p, array_column($fem, 'id')) : [];
        $set = $this->lv->settings($p);
        $states = []; $months = [];
        $today = self::today();
        for ($i = 0; $i < 12; $i++) $months[(new \DateTimeImmutable($today))->modify('first day of this month')->modify("+$i months")->format('Y-m')] = 0;
        foreach ($fem as $r) {
            if (empty($evs[$r['id']])) continue;
            $st = $this->lv->reproState($p, $r['id'], $r, false, $evs[$r['id']], $set);
            $lab = $st['label'] ?: $st['state'];
            $states[$lab] = ($states[$lab] ?? 0) + 1;
            if (!empty($st['expected']) && isset($months[substr($st['expected'], 0, 7)])) $months[substr($st['expected'], 0, 7)]++;
        }
        arsort($states);
        return ['curves' => $curves, 'est305' => array_slice($est, 0, 200), 'growth' => $growth, 'target' => $target, 'species' => $sp,
            'pregStates' => array_map(static fn($k, $v) => ['label' => $k, 'n' => $v], array_keys($states), array_values($states)),
            'calvingMonths' => array_map(static fn($k, $v) => ['month' => $k, 'n' => $v], array_keys($months), array_values($months))];
    }

    /* ------------------------------------------------------------------ temizlik */

    public static function clearFarms(PDO $db, string $p, array $farms): void
    {
        if (!$farms) return;
        $in = implode(',', array_fill(0, count($farms), '?'));
        foreach (['lv_ration', 'lv_feedmove', 'lv_ledger', 'lv_bill'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=? AND farm_id IN ($in)")->execute([$p, ...$farms]); } catch (\PDOException) {} }
    }

    public static function purge(PDO $db, string $p): void
    {
        foreach (['lv_feedlib', 'lv_ration', 'lv_feedmove', 'lv_ledger', 'lv_bill'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=?")->execute([$p]); } catch (\PDOException) {} }
    }
}
