<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Sürü Zekâsı: büyükbaş/küçükbaş için sürü düzeyi hesaplar ve iş akışları.
 * Sensör/cihaz gerektirmez; bütün göstergeler hekimin ve işletmenin elle girdiği olaylardan hesaplanır.
 *
 *  - Günlük iş listesi (bugün yapılacaklar, gecikenler) ve protokol motoru (Ovsynch, sünger vb. takvimli adımlar)
 *  - Üreme KPI'ları: 21 günlük gebelik oranı (PR), kızgınlık tespit oranı (HDR), gebe kalma oranı (CR), ilk tohumlama CR,
 *    gebelik başına tohumlama, ilk tohumlama günü, boş gün, buzağılama aralığı, gebelik kaybı, ilk buzağılama yaşı
 *  - Geçiş dönemi risk puanı, meme sağlığı (SHS sınıfları, kuru dönem iyileşmesi), tırnak, genç hayvan, besi, küçükbaş (FAMACHA, FECRT)
 *  - Antimikrobiyal kullanım karnesi, biyogüvenlik ve aşı kapsamı, genetik/akrabalık kontrolü, işletme ekonomisi,
 *    resmi uyum (küpe biçimi, sevk uygunluğu, destek listesi), çok işletme risk sıralaması ve salt okunur üretici paneli.
 * Sonuçlar karar desteğidir; klinik karar hekimindir. Varsayımlar her yanıtta açıkça döner.
 */
final class LivestockHerd
{
    private static bool $ready = false;

    /** Hazır protokoller (gün = başlangıçtan itibaren). kind: tek dokunuşla açılacak kayıt türü. */
    public const BUILTIN = [
        'ovsynch' => ['name' => 'Ovsynch-56', 'species' => ['sigir', 'manda'], 'purpose' => 'Zamanlı tohumlama (TAI)', 'steps' => [
            [0, 'GnRH enjeksiyonu', '', '08:00'], [7, 'PGF2α enjeksiyonu', '', '08:00'], [9, 'GnRH enjeksiyonu (PGF2α\'dan 56 saat sonra)', '', '16:00'], [10, 'Zamanlı tohumlama (GnRH\'den 16–20 saat sonra)', 'insemination', '08:00']]],
        'cosynch72' => ['name' => 'CoSynch-72', 'species' => ['sigir', 'manda'], 'purpose' => 'Zamanlı tohumlama (TAI)', 'steps' => [
            [0, 'GnRH enjeksiyonu', '', '08:00'], [7, 'PGF2α enjeksiyonu', '', '08:00'], [10, 'GnRH + zamanlı tohumlama (PGF2α\'dan 72 saat sonra)', 'insemination', '08:00']]],
        'cosynch48' => ['name' => 'CoSynch-48', 'species' => ['sigir', 'manda'], 'purpose' => 'Zamanlı tohumlama (düve ve inek)', 'steps' => [
            [0, 'GnRH enjeksiyonu', '', '08:00'], [7, 'PGF2α enjeksiyonu', '', '08:00'], [9, 'GnRH + zamanlı tohumlama (PGF2α\'dan 48 saat sonra)', 'insemination', '08:00']]],
        'cosynch5' => ['name' => '5 günlük CoSynch + CIDR', 'species' => ['sigir', 'manda'], 'purpose' => 'Kısa progesteron protokolü, düvelerde yüksek gebelik', 'steps' => [
            [0, 'GnRH + CIDR takma', 'sync_in', '08:00'], [5, 'CIDR çıkarma + 1. PGF2α', 'sync_out', '08:00'], [6, '2. PGF2α (ilkinden 24 saat sonra)', '', '08:00'], [8, 'GnRH + zamanlı tohumlama (CIDR çıkarmadan 72 saat sonra)', 'insemination', '08:00']]],
        'g6g' => ['name' => 'G6G-Ovsynch', 'species' => ['sigir'], 'purpose' => 'Ovsynch öncesi ön senkronizasyon (ilk tohumlama)', 'steps' => [
            [0, 'PGF2α enjeksiyonu', '', '08:00'], [2, 'GnRH enjeksiyonu', '', '08:00'], [8, 'GnRH enjeksiyonu (Ovsynch başlangıcı)', '', '08:00'], [15, 'PGF2α enjeksiyonu', '', '08:00'], [17, 'GnRH enjeksiyonu (56 saat)', '', '16:00'], [18, 'Zamanlı tohumlama', 'insemination', '08:00']]],
        'resynch' => ['name' => 'Resynch (gebe çıkmayanlar)', 'species' => ['sigir', 'manda'], 'purpose' => 'Tohumlamadan 25 gün sonra yeniden senkronizasyon', 'steps' => [
            [0, 'GnRH enjeksiyonu (tohumlamadan 25. gün)', '', '08:00'], [7, 'Gebelik muayenesi; gebe değilse PGF2α', 'pregcheck', '08:00'], [9, 'GnRH enjeksiyonu (56 saat)', '', '16:00'], [10, 'Zamanlı tohumlama', 'insemination', '08:00']]],
        'pgf2x' => ['name' => 'Çift PGF2α (11 gün arayla)', 'species' => ['sigir', 'manda'], 'purpose' => 'Siklik düve/ineklerde kızgınlık toplama', 'steps' => [
            [0, '1. PGF2α enjeksiyonu', '', '08:00'], [11, '2. PGF2α enjeksiyonu', '', '08:00'], [13, 'Kızgınlık gözlemi (sabah-akşam)', 'heat', '07:00'], [14, 'Tohumlama (2. PGF2α\'dan 72–80 saat sonra)', 'insemination', '08:00']]],
        'prid' => ['name' => 'PRID-Synch (vajinal spiral)', 'species' => ['sigir', 'manda'], 'purpose' => 'Progesteron spirali ile zamanlı tohumlama', 'steps' => [
            [0, 'GnRH + PRID spiral takma', 'sync_in', '08:00'], [6, 'PGF2α enjeksiyonu (çıkarmadan 24 saat önce)', '', '08:00'], [7, 'PRID çıkarma', 'sync_out', '08:00'], [9, 'GnRH + zamanlı tohumlama (çıkarmadan 56 saat sonra)', 'insemination', '16:00']]],
        'crestar' => ['name' => 'Kulak implantı (norgestomet)', 'species' => ['sigir', 'manda'], 'purpose' => 'Kulak derisi altına progestagen implant ile senkronizasyon', 'steps' => [
            [0, 'Kulak implantı takma + GnRH', 'sync_in', '08:00'], [8, 'PGF2α enjeksiyonu (çıkarmadan 48 saat önce)', '', '08:00'], [10, 'Kulak implantı çıkarma + eCG', 'sync_out', '08:00'], [12, 'Zamanlı tohumlama (çıkarmadan 48–56 saat sonra)', 'insemination', '08:00']]],
        'presynch' => ['name' => 'Presynch-Ovsynch', 'species' => ['sigir', 'manda'], 'purpose' => 'İlk tohumlama öncesi ön senkronizasyon', 'steps' => [
            [0, 'PGF2α enjeksiyonu', ''], [14, 'PGF2α enjeksiyonu', ''], [26, 'GnRH enjeksiyonu', ''], [33, 'PGF2α enjeksiyonu', ''], [35, 'GnRH enjeksiyonu (56 saat)', ''], [36, 'Zamanlı tohumlama', 'insemination']]],
        'doubleovsynch' => ['name' => 'Double-Ovsynch', 'species' => ['sigir'], 'purpose' => 'Yüksek verimli ineklerde ilk tohumlama', 'steps' => [
            [0, 'GnRH enjeksiyonu', ''], [7, 'PGF2α enjeksiyonu', ''], [10, 'GnRH enjeksiyonu', ''], [17, 'GnRH enjeksiyonu', ''], [24, 'PGF2α enjeksiyonu', ''], [26, 'GnRH enjeksiyonu (56 saat)', ''], [27, 'Zamanlı tohumlama', 'insemination']]],
        'cidr' => ['name' => 'CIDR-Synch', 'species' => ['sigir', 'manda'], 'purpose' => 'Progesteron destekli senkronizasyon', 'steps' => [
            [0, 'GnRH + CIDR takma', 'sync_in', '08:00'], [7, 'CIDR çıkarma + PGF2α', 'sync_out', '08:00'], [10, 'GnRH + zamanlı tohumlama (çıkarmadan 56–72 saat sonra)', 'insemination', '08:00']]],
        'koyunsunger' => ['name' => 'Koyun sünger + eCG', 'species' => ['koyun'], 'purpose' => 'Mevsim dışı / toplu kızgınlık', 'steps' => [
            [0, 'Sünger takma', 'sync_in', '17:00'], [12, 'Sünger çıkarma + eCG', 'sync_out', '17:00'], [14, 'Koç katımı / tohumlama (48–56 saat)', 'ram', '17:00']]],
        'koyunkisa' => ['name' => 'Koyun kısa süreli sünger (6 gün)', 'species' => ['koyun', 'keci'], 'purpose' => 'Kısa progestagen + PGF2α + eCG', 'steps' => [
            [0, 'Sünger takma', 'sync_in', '17:00'], [6, 'Sünger çıkarma + PGF2α + eCG', 'sync_out', '17:00'], [8, 'Koç / teke katımı veya tohumlama (48–56 saat)', 'ram', '17:00']]],
        'melatonin' => ['name' => 'Melatonin kulak implantı', 'species' => ['koyun', 'keci'], 'purpose' => 'Mevsim dışı üreme; implant kulak dibine deri altına', 'steps' => [
            [0, 'Melatonin implantı kulak dibine (deri altı) + koçları sürüden ayırın', 'note', '09:00'], [35, 'Koç / teke katımı başlasın', 'ram', '09:00'], [52, 'Tekrar kızgınlık kontrolü (2. siklus)', 'heat', '09:00'], [70, 'Koç / teke çıkarma', 'note', '09:00'], [100, 'Gebelik muayenesi (ultrason)', 'pregcheck', '09:00']]],
        'kecisunger' => ['name' => 'Keçi sünger + eCG + PGF2α', 'species' => ['keci'], 'purpose' => 'Toplu kızgınlık', 'steps' => [
            [0, 'Sünger takma', 'sync_in', '17:00'], [9, 'PGF2α enjeksiyonu (çıkarmadan 48 saat önce)', '', '17:00'], [11, 'Sünger çıkarma + eCG', 'sync_out', '17:00'], [13, 'Teke katımı / tohumlama', 'ram', '17:00']]],
        'taze' => ['name' => 'Taze inek kontrolü (0–10 gün)', 'species' => ['sigir', 'manda'], 'purpose' => 'Geçiş dönemi hastalıklarını erken yakalama', 'steps' => [
            [1, 'Ateş, iştah, akıntı, BHB kontrolü', 'fresh'], [3, 'Ateş, iştah, akıntı, BHB kontrolü', 'fresh'], [5, 'Ateş, iştah, akıntı, BHB kontrolü', 'fresh'], [7, 'Kontrol + BCS', 'fresh'], [10, 'Son kontrol', 'fresh']]],
        'buzagi' => ['name' => 'Buzağı bakım programı', 'species' => ['sigir', 'manda'], 'purpose' => 'Kolostrum, pasif bağışıklık, büyüme', 'steps' => [
            [0, 'Kolostrum (ilk 2 saat, ≥ %10 canlı ağırlık) + göbek bakımı', 'colostrum'], [2, 'Serum total protein ölçümü (24 saat–7 gün)', 'colostrum'], [30, 'Tartım', 'weight'], [60, 'Tartım', 'weight'], [75, 'Sütten kesim + tartım', 'weaning']]],
        'kuru' => ['name' => 'Kuruya çıkış', 'species' => ['sigir', 'manda', 'koyun', 'keci'], 'purpose' => 'Kuru dönem meme sağlığı', 'steps' => [
            [0, 'Kuruya çıkış (seçici kuru dönem tedavisi kararı)', 'dryoff'], [3, 'Meme kontrolü (şişlik, sızıntı)', 'note'], [14, 'Meme kontrolü + BCS', 'bcs']]],
    ];

    public const VACCINES = [
        ['id' => 'sap', 'name' => 'Şap', 'keys' => 'şap,sap ,fmd,aftoz', 'species' => ['sigir', 'manda', 'koyun', 'keci'], 'months' => 6, 'minAge' => 4],
        ['id' => 'sarbon', 'name' => 'Şarbon', 'keys' => 'şarbon,sarbon,antraks,anthrax', 'species' => ['sigir', 'manda', 'koyun', 'keci'], 'months' => 12, 'minAge' => 4],
        ['id' => 'lsd', 'name' => 'Nodüler ekzantem (LSD)', 'keys' => 'lsd,nodüler,noduler,ekzantem,lumpy', 'species' => ['sigir', 'manda'], 'months' => 12, 'minAge' => 4],
        ['id' => 'brusella', 'name' => 'Brusella', 'keys' => 'brusella,brucella,s19,s 19,rev-1,rev 1', 'species' => ['sigir', 'manda', 'koyun', 'keci'], 'months' => 0, 'minAge' => 4, 'sex' => 'D'],
        ['id' => 'cicek', 'name' => 'Koyun-keçi çiçeği', 'keys' => 'çiçek,cicek,pox', 'species' => ['koyun', 'keci'], 'months' => 12, 'minAge' => 3],
        ['id' => 'ppr', 'name' => 'PPR (küçük ruminant vebası)', 'keys' => 'ppr,veba', 'species' => ['koyun', 'keci'], 'months' => 36, 'minAge' => 3],
        ['id' => 'entero', 'name' => 'Enterotoksemi', 'keys' => 'entero,clostrid,klostrid', 'species' => ['koyun', 'keci'], 'months' => 6, 'minAge' => 2],
    ];

    /** Antimikrobiyal sınıfları: [desen, sınıf, AMEG kategorisi]. B = kısıtlı (kritik önemli), C = dikkatli, D = ihtiyatlı. */
    private const AM = [
        ['/enrofloks|marbofloks|danofloks|norfloks|siprofloks|ciprofloks|difloks|orbifloks|pradofloks|enrofloxacin|marbofloxacin/u', 'Florokinolon', 'B'],
        ['/seftiofur|ceftiofur|sefkinom|cefquinom|sefoperazon|cefoperazon|sefovesin|cefovecin/u', '3./4. kuşak sefalosporin', 'B'],
        ['/kolistin|colistin|polimiksin|polymyxin/u', 'Polimiksin', 'B'],
        ['/tilozin|tylosin|tulatromisin|tulathromycin|gamitromisin|gamithromycin|tildipirosin|tilmikosin|tilmicosin|eritromisin|erythromycin|spiramisin|spiramycin|tilvalosin/u', 'Makrolid', 'C'],
        ['/florfenikol|florfenicol|tiamfenikol/u', 'Fenikol', 'C'],
        ['/streptomisin|streptomycin|gentamisin|gentamicin|neomisin|neomycin|kanamisin|kanamycin|spektinomisin|spectinomycin|apramisin|paromomisin/u', 'Aminoglikozid', 'C'],
        ['/linkomisin|lincomycin|pirlimisin|pirlimycin|klindamisin/u', 'Linkozamid', 'C'],
        ['/sefaleksin|cefalexin|sefapirin|cefapirin|sefalonyum|cefalonium|sefazolin|cefazolin|sefadroksil/u', '1./2. kuşak sefalosporin', 'C'],
        ['/tiamulin|valnemulin/u', 'Pleuromutilin', 'C'],
        ['/rifaksimin|rifaximin|rifamisin/u', 'Rifamisin', 'C'],
        ['/klavulan|clavulan/u', 'Penisilin + β-laktamaz inhibitörü', 'C'],
        ['/penisilin|penicillin|amoksisilin|amoxicillin|ampisilin|ampicillin|kloksasilin|cloxacillin|nafsilin|nafcillin|benzilpenisilin|benzathine|prokain|procaine|oksasilin/u', 'Penisilin', 'D'],
        ['/oksitetrasiklin|oxytetracycline|tetrasiklin|tetracycline|doksisiklin|doxycycline|klortetrasiklin|chlortetracycline/u', 'Tetrasiklin', 'D'],
        ['/sülfa|sulfa|sülfon|sulfon|trimetoprim|trimethoprim/u', 'Sülfonamid / trimetoprim', 'D'],
    ];

    public function __construct(private readonly PDO $db, private readonly Livestock $lv) {}

    public function ensure(): void
    {
        if (self::$ready) return;
        $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_protocol (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, name VARCHAR(120) NOT NULL, species VARCHAR(60) NOT NULL DEFAULT '', purpose VARCHAR(200) NOT NULL DEFAULT '',
            steps TEXT NOT NULL, archived TINYINT(1) NOT NULL DEFAULT 0, author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_protocol_run (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, op_key VARCHAR(80) NOT NULL, animal_id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL,
            protocol_id VARCHAR(24) NOT NULL, name VARCHAR(120) NOT NULL, start DATE NOT NULL, steps TEXT NOT NULL, done TEXT NULL, status VARCHAR(8) NOT NULL DEFAULT 'aktif',
            author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_run_op(partner_id,op_key), KEY lv_run_s(partner_id,status,farm_id), KEY lv_run_a(partner_id,animal_id,status)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_feed (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, grp VARCHAR(80) NOT NULL DEFAULT '', day DATE NOT NULL, head INT NOT NULL DEFAULT 0,
            kg_asfed DECIMAL(10,1) NULL, kg_dm DECIMAL(10,1) NULL, cost DECIMAL(12,2) NULL, note VARCHAR(200) NOT NULL DEFAULT '', author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_feed_day(partner_id,farm_id,grp,day)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_visitor (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, at DATETIME NOT NULL, name VARCHAR(120) NOT NULL, company VARCHAR(120) NOT NULL DEFAULT '',
            purpose VARCHAR(200) NOT NULL DEFAULT '', other_farm_h INT NULL, disinfected TINYINT(1) NOT NULL DEFAULT 0, boots TINYINT(1) NOT NULL DEFAULT 0, vehicle VARCHAR(20) NOT NULL DEFAULT '',
            author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, PRIMARY KEY(partner_id,id), KEY lv_visitor_f(partner_id,farm_id,at)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_share (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, token_hash CHAR(64) NOT NULL, expires DATE NOT NULL, revoked TINYINT(1) NOT NULL DEFAULT 0,
            views INT NOT NULL DEFAULT 0, last_view DATETIME NULL, author VARCHAR(120) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), UNIQUE KEY lv_share_t(token_hash), KEY lv_share_f(partner_id,farm_id)) $t");
        $this->db->exec("CREATE TABLE IF NOT EXISTS lv_farmer_msg (
            partner_id CHAR(32) NOT NULL, id CHAR(24) NOT NULL, farm_id CHAR(24) NOT NULL, share_id CHAR(24) NOT NULL, tag VARCHAR(40) NOT NULL DEFAULT '', name VARCHAR(80) NOT NULL DEFAULT '',
            text VARCHAR(1000) NOT NULL, urgent TINYINT(1) NOT NULL DEFAULT 0, seen TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL,
            PRIMARY KEY(partner_id,id), KEY lv_msg_f(partner_id,seen,created_at)) $t");
        self::$ready = true;
    }

    /* ------------------------------------------------------------ yardımcılar */

    private static function today(): string { return (new \DateTimeImmutable('today', new \DateTimeZone(Livestock::TZ)))->format('Y-m-d'); }
    private static function addDays(string $d, int $n): string { return (new \DateTimeImmutable(substr($d, 0, 10)))->modify(($n >= 0 ? '+' : '').$n.' days')->format('Y-m-d'); }
    private static function diffDays(string $a, string $b): int { $x = new \DateTimeImmutable(substr($a, 0, 10)); $y = new \DateTimeImmutable(substr($b, 0, 10)); return (int)$x->diff($y)->format('%r%a'); }
    private static function months(?string $from, string $to): ?float { return $from ? round(self::diffDays($from, $to) / 30.4375, 1) : null; }
    private static function pct(float|int $n, float|int $d, int $dec = 1): ?float { return $d > 0 ? round($n / $d * 100, $dec) : null; }
    private static function avg(array $v, int $dec = 1): ?float { $v = array_values(array_filter($v, static fn($x) => $x !== null)); return $v ? round(array_sum($v) / count($v), $dec) : null; }
    /** 2026-09-25 [10:00] → 25.09.2026 [10:00] (ekranda gösterilen açıklamalar için). */
    private static function tr(string $s, bool $time = false): string { return strlen($s) < 10 ? $s : substr($s, 8, 2).'.'.substr($s, 5, 2).'.'.substr($s, 0, 4).($time && strlen($s) >= 16 ? ' '.substr($s, 11, 5) : ''); }
    private static function norm(string $s): string { return trim(mb_strtolower(preg_replace('/\s+/u', ' ', $s) ?? '')); }
    private static function data(?string $j): array { return $j ? (json_decode($j, true) ?: []) : []; }
    private static function status(?float $v, ?float $target, bool $higherBetter = true): string
    {
        if ($v === null || $target === null) return 'none';
        $r = $higherBetter ? $v / max($target, 0.0001) : $target / max($v, 0.0001);
        return $r >= 1 ? 'good' : ($r >= 0.85 ? 'warn' : 'bad');
    }

    /** Kapsam: şube + isteğe bağlı işletme filtresi. [sql, args] — alias f (lv_farm). */
    private function scope(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->lv->branchSql($branch);
        $farm = (string)($q['farm'] ?? '');
        if ($farm !== '') { $this->lv->farm($p, $a, $farm); $w .= ' AND f.id=?'; $args[] = $farm; }
        return [$w, $args];
    }
    private static function speciesSet(string $s): array
    {
        return match ($s) { 'buyuk' => ['sigir', 'manda'], 'kucuk' => ['koyun', 'keci'], 'sigir', 'manda', 'koyun', 'keci' => [$s], default => ['sigir', 'manda', 'koyun', 'keci'] };
    }
    private static function in(array $v): string { return implode(',', array_fill(0, max(1, count($v)), '?')); }

    public function herdSettings(string $p): array
    {
        $raw = $this->lv->one('SELECT data FROM lv_settings WHERE partner_id=?', [$p]);
        $h = $raw ? ((json_decode($raw['data'], true) ?: [])['herd'] ?? []) : [];
        $d = [
            'targets' => ['pr' => 20, 'hdr' => 60, 'cr' => 40, 'fscr' => 40, 'spc' => 2.5, 'dimFirst' => 75, 'daysOpen' => 130, 'ci' => 13.5, 'loss' => 8, 'afc' => 24, 'scc' => 200, 'clinMast' => 25, 'lame' => 15, 'fpt' => 10, 'calfMort' => 5],
            'milkPrice' => 18.0,
            'costs' => ['mastitis' => 6500, 'lameness' => 5500, 'metritis' => 4500, 'ketosis' => 3500, 'da' => 14000, 'rp' => 3500, 'milkFever' => 4500, 'abort' => 16000, 'dayOpen' => 120, 'calfDeath' => 22000],
            'matureWeight' => ['sigir' => 650, 'manda' => 600, 'koyun' => 65, 'keci' => 55],
            'saleWeight' => ['sigir' => 620, 'manda' => 550, 'koyun' => 45, 'keci' => 40],
            'quarantineDays' => 21,
            'vaccines' => array_column(self::VACCINES, 'id'),
        ];
        foreach (['targets', 'costs', 'matureWeight', 'saleWeight'] as $k) foreach ($d[$k] as $kk => $v) if (isset($h[$k][$kk]) && is_numeric($h[$k][$kk])) $d[$k][$kk] = (float)$h[$k][$kk];
        if (isset($h['milkPrice']) && is_numeric($h['milkPrice'])) $d['milkPrice'] = (float)$h['milkPrice'];
        if (isset($h['quarantineDays']) && is_numeric($h['quarantineDays'])) $d['quarantineDays'] = (int)$h['quarantineDays'];
        if (isset($h['vaccines']) && is_array($h['vaccines'])) $d['vaccines'] = array_values(array_intersect(array_column(self::VACCINES, 'id'), $h['vaccines']));
        return $d;
    }

    /* ------------------------------------------------------------ yönlendirme */

    public function get(string $p, array $a, ?string $branch, string $view, array $q): array
    {
        $this->ensure();
        return match ($view) {
            'worklist' => $this->worklist($p, $a, $branch, $q),
            'protocols' => $this->protocols($p, $a, $branch, $q),
            'kpi' => $this->kpi($p, $a, $branch, $q),
            'transition' => $this->transition($p, $a, $branch, $q),
            'udder' => $this->udder($p, $a, $branch, $q),
            'hoof' => $this->hoof($p, $a, $branch, $q),
            'youngstock' => $this->youngstock($p, $a, $branch, $q),
            'feedlot' => $this->feedlot($p, $a, $branch, $q),
            'smallrum' => $this->smallrum($p, $a, $branch, $q),
            'amu' => $this->amu($p, $a, $branch, $q),
            'biosec' => $this->biosec($p, $a, $branch, $q),
            'genetics' => $this->genetics($p, $a, $branch, $q),
            'mating' => $this->mating($p, $a, (string)($q['animal'] ?? ''), (string)($q['bull'] ?? '')),
            'economy' => $this->economy($p, $a, $branch, $q),
            'compliance' => $this->compliance($p, $a, $branch, $q),
            'portfolio' => $this->portfolio($p, $a, $branch, $q),
            'visitreport' => $this->visitReport($p, $a, (string)($q['farm'] ?? ''), (string)($q['day'] ?? self::today())),
            'shares' => $this->shares($p, $a, (string)($q['farm'] ?? '')),
            'messages' => $this->messages($p, $branch),
            'settings' => ['settings' => $this->herdSettings($p), 'vaccines' => self::VACCINES, 'exitReasons' => Livestock::EXIT_REASONS],
            default => throw new RuntimeException('Görünüm bulunamadı.', 404),
        };
    }

    public function post(string $p, array $a, string $op, object $b): array
    {
        $this->ensure();
        return match ($op) {
            'protocol.save' => $this->protocolSave($p, $a, $b),
            'protocol.archive' => $this->protocolArchive($p, $a, $b),
            'enroll' => $this->enroll($p, $a, $b),
            'step' => $this->step($p, $a, $b),
            'run.cancel' => $this->runCancel($p, $a, $b),
            'feed.save' => $this->feedSave($p, $a, $b),
            'visitor.save' => $this->visitorSave($p, $a, $b),
            'settings.save' => $this->settingsSave($p, $a, $b),
            'share.create' => $this->shareCreate($p, $a, $b),
            'share.revoke' => $this->shareRevoke($p, $a, $b),
            'msg.seen' => $this->msgSeen($p, $a, $b),
            default => throw new RuntimeException('İşlem bulunamadı.', 404),
        };
    }

    /* ------------------------------------------------------------ olay yükleme */

    /** Kapsamdaki hayvanlar (aktif + son 2 yılda çıkan) ve seçilen olay türleri; hayvan başına sıralı zaman çizelgesi. */
    private function herd(string $p, string $w, array $args, array $species, array $kinds, string $since, bool $activeOnly = false): array
    {
        $in = self::in($species);
        $rows = $this->lv->all("SELECT a.id,a.tag,a.name,a.species,a.sex,a.birth,a.grp,a.status,a.status_at,a.lactation,a.dam_id,a.sire,a.source,a.arrived,a.breed,a.farm_id,f.name farm
            FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id
            WHERE a.partner_id=? AND f.archived=0 AND a.species IN ($in)".($activeOnly ? " AND a.status='aktif'" : " AND (a.status='aktif' OR a.status_at>=?)")."$w LIMIT 20000",
            [$p, ...$species, ...($activeOnly ? [] : [$since.' 00:00:00']), ...$args]);
        $herd = [];
        foreach ($rows as $r) { $r['ev'] = []; $herd[$r['id']] = $r; }
        if (!$herd || !$kinds) return $herd;
        $kin = self::in($kinds);
        foreach (array_chunk(array_keys($herd), 1000) as $chunk) {
            $ia = self::in($chunk);
            $q = $this->db->prepare("SELECT animal_id,kind,at,data,num FROM lv_event WHERE partner_id=? AND voided=0 AND kind IN ($kin) AND at>=? AND animal_id IN ($ia) ORDER BY at");
            $q->execute([$p, ...$kinds, $since.' 00:00:00', ...$chunk]);
            while ($e = $q->fetch(PDO::FETCH_ASSOC)) $herd[$e['animal_id']]['ev'][] = $e;
        }
        return $herd;
    }

    /**
     * Üreme zaman çizelgesi: doğumlar, tohumlamalar (sonuçlarıyla), gebelik aralıkları, kayıplar.
     * Tohumlama sonucu: sonraki ilk gebelik muayenesi/tohumlama/doğuma göre gebe | boş | bilinmiyor.
     */
    private static function repro(array $an, int $gestation): array
    {
        $calv = []; $ins = []; $checks = []; $aborts = []; $exit = null;
        foreach ($an['ev'] as $e) {
            $d = self::data($e['data']);
            switch ($e['kind']) {
                case 'calving': $calv[] = ['at' => substr($e['at'], 0, 10), 'ease' => (int)($d['ease'] ?? 1), 'n' => count($d['calves'] ?? []), 'alive' => (int)($d['alive'] ?? 0), 'retained' => !empty($d['retained'])]; break;
                case 'insemination': case 'ram': $ins[] = ['at' => substr($e['at'], 0, 10), 'bull' => (string)($d['bull'] ?? $d['ram'] ?? ''), 'outcome' => 'bilinmiyor', 'kind' => $e['kind'], 'protocol' => (string)($d['protocol'] ?? '')]; break;
                case 'pregcheck': $checks[] = ['at' => substr($e['at'], 0, 10), 'result' => $d['result'] ?? '', 'conception' => $d['conception'] ?? null]; break;
                case 'abort': $aborts[] = substr($e['at'], 0, 10); break;
                case 'exit': $exit = ['at' => substr($e['at'], 0, 10), 'reason' => $d['reason'] ?? 'diger']; break;
            }
        }
        // Tohumlama sonuçları
        $n = count($ins);
        for ($i = 0; $i < $n; $i++) {
            $from = $ins[$i]['at']; $to = $ins[$i + 1]['at'] ?? '9999-12-31';
            foreach ($checks as $c) {
                if ($c['at'] <= $from || $c['at'] >= $to) continue;
                if ($c['result'] === 'gebe') { $ins[$i]['outcome'] = 'gebe'; $ins[$i]['conception'] = $c['conception'] ?: $from; break; }
                if ($c['result'] === 'bos') { $ins[$i]['outcome'] = 'bos'; break; }
            }
            if ($ins[$i]['outcome'] === 'bilinmiyor') {
                foreach ($calv as $c) if ($c['at'] > $from && self::diffDays($from, $c['at']) >= $gestation - 30 && self::diffDays($from, $c['at']) <= $gestation + 25) { $ins[$i]['outcome'] = 'gebe'; $ins[$i]['conception'] = $from; break; }
            }
            if ($ins[$i]['outcome'] === 'bilinmiyor' && isset($ins[$i + 1]) && self::diffDays($from, $ins[$i + 1]['at']) >= 3) $ins[$i]['outcome'] = 'bos';
        }
        // Gebelik aralıkları ve kayıplar
        $preg = []; $loss = 0; $confirmed = 0;
        foreach ($ins as $x) {
            if ($x['outcome'] !== 'gebe') continue;
            $confirmed++;
            $start = $x['conception'] ?? $x['at']; $end = null; $lost = false;
            foreach ($calv as $c) if ($c['at'] > $start) { $end = $c['at']; break; }
            foreach ($aborts as $ab) if ($ab > $start && ($end === null || $ab < $end)) { $end = $ab; $lost = true; break; }
            foreach ($checks as $c) if ($c['at'] > $start && $c['result'] === 'bos' && ($end === null || $c['at'] < $end)) { $end = $c['at']; $lost = true; break; }
            if ($lost) $loss++;
            $preg[] = ['from' => $start, 'to' => $end, 'lost' => $lost];
        }
        // İlk tohumlama işareti + tohumlama anındaki laktasyon günü
        foreach ($ins as &$x) {
            $last = null; foreach ($calv as $c) if ($c['at'] <= $x['at']) $last = $c['at'];
            $x['calving'] = $last; $x['dim'] = $last ? self::diffDays($last, $x['at']) : null;
        }
        unset($x);
        $seen = [];
        foreach ($ins as &$x) { $k = $x['calving'] ?? 'heifer'; $x['first'] = !isset($seen[$k]); $seen[$k] = true; }
        unset($x);
        return ['calvings' => $calv, 'ins' => $ins, 'preg' => $preg, 'loss' => $loss, 'confirmed' => $confirmed, 'aborts' => $aborts, 'exit' => $exit];
    }

    private static function pregnantOn(array $r, string $day): bool
    {
        foreach ($r['preg'] as $g) if ($g['from'] <= $day && ($g['to'] === null || $g['to'] > $day)) return true;
        return false;
    }

    /* ------------------------------------------------------------ iş listesi */

    private function worklist(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today();
        $ahead = max(0, min(14, (int)($q['days'] ?? 0)));
        $until = self::addDays($today, $ahead);
        $set = $this->lv->settings($p);
        $items = [];
        $add = static function (array $x) use (&$items) { $items[] = $x + ['prio' => 2, 'animal' => null, 'tag' => '', 'detail' => '', 'kind' => '', 'run' => null, 'idx' => null]; };

        // 1) Protokol adımları
        foreach ($this->lv->all("SELECT r.*, a.tag, a.name aname, f.name farm FROM lv_protocol_run r JOIN lv_animal a ON a.partner_id=r.partner_id AND a.id=r.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=r.partner_id AND f.id=r.farm_id
            WHERE r.partner_id=? AND r.status='aktif' AND a.status='aktif'$w LIMIT 3000", [$p, ...$args]) as $r) {
            $steps = self::data($r['steps']); $done = self::data($r['done']);
            foreach ($steps as $i => $s) {
                if (isset($done[$i])) continue;
                $due = self::addDays($r['start'], (int)$s['day']);
                if ($due > $until) break;
                $add(['type' => 'protocol', 'prio' => $due < $today ? 1 : 2, 'due' => $due, 'farm' => $r['farm'], 'farmId' => $r['farm_id'], 'animal' => $r['animal_id'], 'tag' => $r['tag'] ?: $r['aname'],
                    'title' => $s['title'], 'detail' => $r['name'].' · '.($i + 1).'/'.count($steps), 'kind' => $s['kind'] ?? '', 'run' => $r['id'], 'idx' => $i, 'hour' => (string)($s['hour'] ?? '')]);
            }
        }
        // 2) Üreme panosu (gebelik muayenesi, kuruya çıkış, doğum, sünger)
        $board = $this->lv->reproBoard($p, $a, $branch);
        $farmFilter = (string)($q['farm'] ?? '');
        $farmIds = [];
        if ($farmFilter !== '') $farmIds[$farmFilter] = true;
        $farmOf = [];
        if ($board['rows']) {
            $ids = array_column($board['rows'], 'id');
            foreach (array_chunk($ids, 1000) as $c) foreach ($this->lv->all('SELECT id,farm_id FROM lv_animal WHERE partner_id=? AND id IN ('.self::in($c).')', [$p, ...$c]) as $r) $farmOf[$r['id']] = $r['farm_id'];
        }
        $inFarm = static fn($id) => $farmFilter === '' || ($farmOf[$id] ?? '') === $farmFilter;
        foreach ($board['rows'] as $r) {
            if (!$inFarm($r['id'])) continue;
            $base = ['farm' => $r['farm'], 'farmId' => $farmOf[$r['id']] ?? '', 'animal' => $r['id'], 'tag' => $r['tag'] ?: $r['name']];
            if ($r['pregCheckDue'] && $r['pregCheckDue'] <= $until) $add($base + ['type' => 'pregcheck', 'prio' => $r['pregCheckDue'] < self::addDays($today, -7) ? 1 : 2, 'due' => $r['pregCheckDue'], 'title' => 'Gebelik muayenesi', 'detail' => 'Tohumlama: '.self::tr((string)$r['lastInsem']), 'kind' => 'pregcheck']);
            if ($r['dryOffDue'] && !$r['dry'] && $r['dryOffDue'] <= self::addDays($until, 3)) $add($base + ['type' => 'dryoff', 'due' => $r['dryOffDue'], 'title' => 'Kuruya çıkış', 'detail' => 'Beklenen doğum: '.self::tr((string)$r['expected']), 'kind' => 'dryoff']);
            if ($r['expected'] && $r['expected'] <= self::addDays($until, 7)) $add($base + ['type' => 'calving', 'prio' => $r['expected'] <= $today ? 1 : 2, 'due' => $r['expected'], 'title' => 'Doğum yaklaşıyor', 'detail' => 'Doğum bölmesine alın, doğum kitini hazırlayın', 'kind' => 'calving']);
            if (!empty($r['sync']['due']) && $r['sync']['due'] <= $until) $add($base + ['type' => 'sync', 'prio' => $r['sync']['due'] < $today ? 1 : 2, 'due' => $r['sync']['due'], 'title' => ($r['sync']['device'] ?? '') === 'cidr' ? 'CIDR çıkarma' : 'Sünger çıkarma', 'kind' => 'sync_out']);
            if ($r['state'] === 'kizginlik' && !empty($r['heatWindow'])) $add($base + ['type' => 'heat', 'prio' => 1, 'due' => substr($r['heatWindow']['from'], 0, 10), 'title' => 'Kızgınlık penceresi: tohumlama', 'detail' => self::tr($r['heatWindow']['from'], true).' – '.self::tr($r['heatWindow']['to'], true), 'kind' => 'insemination']);
            $sp = $r['species'];
            $vwp = (int)($set[$sp]['vwp'] ?? 50);
            if ($r['state'] === 'bos' && $r['dim'] !== null && $r['dim'] >= $vwp + 21 && in_array($sp, ['sigir', 'manda'], true)) $add($base + ['type' => 'anestrus', 'prio' => 3, 'due' => $today, 'title' => 'Tohumlanmamış inek (anöstrus kontrolü)', 'detail' => 'Laktasyon günü '.$r['dim'], 'kind' => 'heat']);
            if ($r['dim'] !== null && $r['dim'] <= 10 && in_array($sp, ['sigir', 'manda'], true)) {
                $last = $this->lv->one("SELECT MAX(at) at FROM lv_event WHERE partner_id=? AND animal_id=? AND kind='fresh' AND voided=0 AND at>=?", [$p, $r['id'], $r['lastCalving']]);
                if (!$last['at'] || substr($last['at'], 0, 10) < self::addDays($today, -1)) $add($base + ['type' => 'fresh', 'prio' => 2, 'due' => $today, 'title' => 'Taze inek kontrolü', 'detail' => 'Doğumdan sonra '.$r['dim'].'. gün', 'kind' => 'fresh']);
            }
        }
        // 3) Tedavi dozları (onaylı plan)
        foreach ($this->lv->all("SELECT pl.*, a.tag, a.name aname, f.name farm, f.id fid FROM lv_plan pl JOIN lv_animal a ON a.partner_id=pl.partner_id AND a.id=pl.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id
            WHERE pl.partner_id=? AND pl.status='onayli' AND pl.starts<=?$w LIMIT 2000", [$p, $until.' 23:59:59', ...$args]) as $pl) {
            $n = (int)$this->lv->one('SELECT COUNT(*) n FROM lv_admin WHERE partner_id=? AND plan_id=? AND voided=0', [$p, $pl['id']])['n'];
            if ($n >= (int)$pl['doses']) continue;
            $t = (new \DateTimeImmutable($pl['starts']))->modify('+'.($n * (int)$pl['every_h']).' hours')->format('Y-m-d H:i:s');
            if (substr($t, 0, 10) > $until) continue;
            $add(['type' => 'dose', 'prio' => $t < Livestock::now() ? 1 : 2, 'due' => substr($t, 0, 10), 'farm' => $pl['farm'], 'farmId' => $pl['fid'], 'animal' => $pl['animal_id'], 'tag' => $pl['tag'] ?: $pl['aname'],
                'title' => 'Doz: '.$pl['product_name'], 'detail' => ($n + 1).'/'.$pl['doses'].' · '.substr($t, 11, 5), 'kind' => 'dose']);
        }
        // 4) Tırnak kontrolleri
        foreach ($this->lv->all("SELECT e.animal_id, e.at, e.data, a.tag, a.name aname, f.name farm, f.id fid FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id
            WHERE e.partner_id=? AND e.kind='hoof' AND e.voided=0 AND a.status='aktif' AND e.at>=DATE_SUB(?, INTERVAL 120 DAY)$w ORDER BY e.at", [$p, $today, ...$args]) as $e) {
            $d = self::data($e['data']);
            $hoofLast[$e['animal_id']] = $e + ['recheck' => $d['recheck'] ?? null];
        }
        foreach (($hoofLast ?? []) as $e) if ($e['recheck'] && $e['recheck'] <= $until) $add(['type' => 'hoof', 'prio' => $e['recheck'] < $today ? 1 : 2, 'due' => $e['recheck'], 'farm' => $e['farm'], 'farmId' => $e['fid'], 'animal' => $e['animal_id'], 'tag' => $e['tag'] ?: $e['aname'], 'title' => 'Tırnak kontrolü', 'kind' => 'hoof']);
        // 5) Acil vakalar, karantina bitişi, üretici mesajları
        foreach ($this->lv->all("SELECT c.id,c.animal_id,c.complaint,c.dx_pre,c.opened,a.tag,a.name aname,f.name farm,f.id fid FROM lv_case c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id
            WHERE c.partner_id=? AND c.status<>'kapandi' AND c.triage='acil'$w LIMIT 200", [$p, ...$args]) as $c)
            $add(['type' => 'case', 'prio' => 1, 'due' => substr($c['opened'], 0, 10), 'farm' => $c['farm'], 'farmId' => $c['fid'], 'animal' => $c['animal_id'], 'tag' => $c['tag'] ?: $c['aname'], 'title' => 'Acil vaka: '.($c['dx_pre'] ?: $c['complaint']), 'kind' => 'case']);
        $qd = (int)$this->herdSettings($p)['quarantineDays'];
        foreach ($this->lv->all("SELECT a.id,a.tag,a.name aname,a.arrived,f.name farm,f.id fid FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.status='aktif' AND a.source='satinalma' AND a.arrived>=?$w LIMIT 500", [$p, self::addDays($today, -$qd), ...$args]) as $r) {
            $end = self::addDays($r['arrived'], $qd);
            if ($end <= $until) $add(['type' => 'quarantine', 'prio' => 3, 'due' => $end, 'farm' => $r['farm'], 'farmId' => $r['fid'], 'animal' => $r['id'], 'tag' => $r['tag'] ?: $r['aname'], 'title' => 'Karantina bitiyor: sürüye katılım kontrolü']);
        }
        foreach ($this->lv->all("SELECT m.*, f.name farm FROM lv_farmer_msg m JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=m.partner_id AND f.id=m.farm_id WHERE m.partner_id=? AND m.seen=0$w ORDER BY m.created_at DESC LIMIT 100", [$p, ...$args]) as $m)
            $add(['type' => 'message', 'prio' => $m['urgent'] ? 1 : 2, 'due' => substr($m['created_at'], 0, 10), 'farm' => $m['farm'], 'farmId' => $m['farm_id'], 'tag' => $m['tag'], 'title' => 'Üretici bildirimi'.($m['urgent'] ? ' (acil)' : ''), 'detail' => $m['text'], 'kind' => 'message', 'run' => $m['id']]);
        usort($items, static fn($x, $y) => [$x['prio'], $x['due'], $x['farm'], $x['tag']] <=> [$y['prio'], $y['due'], $y['farm'], $y['tag']]);
        $count = ['total' => count($items), 'late' => count(array_filter($items, static fn($x) => $x['due'] < $today)), 'urgent' => count(array_filter($items, static fn($x) => $x['prio'] === 1))];
        $byType = [];
        foreach ($items as $x) $byType[$x['type']] = ($byType[$x['type']] ?? 0) + 1;
        return ['items' => array_slice($items, 0, 1500), 'count' => $count, 'byType' => $byType, 'today' => $today, 'until' => $until];
    }

    /**
     * Zil / telefon hatırlatması: bugün (ve geciken) protokol adımları tek özet bildirimde; saati belli adımlar
     * saatinden 2 saat önce ayrıca hatırlatılır. Hekim unutmasın diye anahtar günlük/saatlik değişir; "tamamlandı" denen bir daha çıkmaz.
     * @return list<array<string,mixed>>
     */
    public function alerts(array $a, int $now): array
    {
        $p = (string)($a['partner_id'] ?? '');
        if ($p === '') return [];
        $this->ensure();
        $branch = ($a['role'] ?? '') === 'dealer' ? null : (string)($a['branch_id'] ?? '');
        if ($branch === '') $branch = ($a['role'] ?? '') === 'dealer' ? null : '-';
        [$w, $args] = $this->lv->branchSql($branch);
        $tz = new \DateTimeZone(Livestock::TZ);
        $nowAt = (new \DateTimeImmutable('@'.$now))->setTimezone($tz);
        $today = $nowAt->format('Y-m-d');
        $rows = $this->lv->all("SELECT r.id,r.name,r.start,r.steps,r.done,a.tag,a.name aname,f.name farm FROM lv_protocol_run r JOIN lv_animal a ON a.partner_id=r.partner_id AND a.id=r.animal_id
            JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=r.partner_id AND f.id=r.farm_id WHERE r.partner_id=? AND r.status='aktif' AND a.status='aktif' AND f.archived=0$w LIMIT 2000", [$p, ...$args]);
        $due = 0; $late = 0; $farms = []; $titles = []; $soon = [];
        foreach ($rows as $r) {
            $steps = self::data($r['steps']); $done = self::data($r['done']);
            foreach ($steps as $i => $st) {
                if (isset($done[$i])) continue;
                $day = self::addDays($r['start'], (int)($st['day'] ?? 0));
                if ($day > $today) break;
                $day < $today ? $late++ : $due++;
                $farms[$r['farm']] = true; $titles[$st['title']] = ($titles[$st['title']] ?? 0) + 1;
                $hour = (string)($st['hour'] ?? '');
                if ($day === $today && $hour !== '') {
                    $at = new \DateTimeImmutable($today.' '.$hour, $tz);
                    $diff = $at->getTimestamp() - $now;
                    if ($diff > -1800 && $diff <= 7200) $soon[$hour][] = ($r['tag'] ?: $r['aname']).' · '.$st['title'];
                }
                break;
            }
        }
        $items = [];
        if ($due + $late > 0) {
            arsort($titles);
            $top = array_slice(array_map(static fn($t, $n) => $n.' × '.$t, array_keys($titles), $titles), 0, 3);
            $items[] = ['key' => 'herd:'.str_replace('-', '', $today).':'.$due.'-'.$late, 'kind' => 'herd', 'tone' => $late ? 'warn' : 'info',
                'title' => 'Üreme protokolü: bugün '.($due + $late).' adım'.($late ? ' ('.$late.' gecikmiş)' : ''),
                'body' => implode(' · ', $top).' — '.implode(', ', array_slice(array_keys($farms), 0, 3)), 'href' => '#buyukbas/isler', 'time' => $now, 'auto' => true];
        }
        ksort($soon);
        foreach ($soon as $hour => $list) $items[] = ['key' => 'herd:h'.str_replace('-', '', $today).str_replace(':', '', $hour), 'kind' => 'herd', 'tone' => 'warn',
            'title' => 'Saat '.$hour.' protokol adımı ('.count($list).' hayvan)', 'body' => implode(' · ', array_slice($list, 0, 4)).(count($list) > 4 ? ' +'.(count($list) - 4) : ''),
            'href' => '#buyukbas/isler', 'time' => $now, 'auto' => true];
        return $items;
    }

    /* ------------------------------------------------------------ protokoller */

    private function protocolList(string $p): array
    {
        $out = [];
        foreach (self::BUILTIN as $id => $x) $out[] = ['id' => $id, 'builtin' => true, 'name' => $x['name'], 'species' => $x['species'], 'purpose' => $x['purpose'],
            'steps' => array_map(static fn($s) => ['day' => $s[0], 'title' => $s[1], 'kind' => $s[2], 'hour' => $s[3] ?? ''], $x['steps'])];
        foreach ($this->lv->all('SELECT * FROM lv_protocol WHERE partner_id=? AND archived=0 ORDER BY name', [$p]) as $r)
            $out[] = ['id' => $r['id'], 'builtin' => false, 'name' => $r['name'], 'species' => array_values(array_filter(explode(',', $r['species']))), 'purpose' => $r['purpose'], 'steps' => self::data($r['steps'])];
        return $out;
    }

    private function protocols(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $animal = (string)($q['animal'] ?? '');
        if ($animal !== '' && preg_match('/\A[a-f0-9]{24}\z/', $animal)) { $w .= ' AND r.animal_id=?'; $args[] = $animal; }
        $runs = $this->lv->all("SELECT r.id,r.animal_id,r.protocol_id,r.name,r.start,r.steps,r.done,r.status,a.tag,a.name aname,f.name farm FROM lv_protocol_run r JOIN lv_animal a ON a.partner_id=r.partner_id AND a.id=r.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=r.partner_id AND f.id=r.farm_id
            WHERE r.partner_id=? AND (r.status='aktif' OR r.updated_at>=DATE_SUB(NOW(), INTERVAL 30 DAY))$w ORDER BY r.status='aktif' DESC, r.start DESC LIMIT 500", [$p, ...$args]);
        $today = self::today();
        foreach ($runs as &$r) {
            $steps = self::data($r['steps']); $done = self::data($r['done']);
            $r['total'] = count($steps); $r['doneCount'] = count($done); $r['next'] = null;
            foreach ($steps as $i => $s) if (!isset($done[$i])) { $r['next'] = ['idx' => $i, 'title' => $s['title'], 'due' => self::addDays($r['start'], (int)$s['day']), 'late' => self::addDays($r['start'], (int)$s['day']) < $today, 'kind' => $s['kind'] ?? '', 'hour' => (string)($s['hour'] ?? '')]; break; }
            $r['steps'] = array_map(static fn($s, $i) => $s + ['due' => self::addDays($r['start'], (int)$s['day']), 'done' => $done[$i] ?? null], $steps, array_keys($steps));
            unset($r['done']);
        }
        unset($r);
        return ['protocols' => $this->protocolList($p), 'runs' => $runs];
    }

    private function protocolSave(string $p, array $a, object $b): array
    {
        $name = Livestock::str($b, 'name', 120, true, 'Protokol adı');
        $steps = [];
        foreach ((array)($b->steps ?? []) as $s) {
            if (!is_object($s)) continue;
            $title = Livestock::str($s, 'title', 160);
            if ($title === '') continue;
            $day = Livestock::num($s, 'day', 0, 400, 'Adım günü');
            if ($day === null) throw new RuntimeException('Her adıma gün yazın.', 422);
            $kind = (string)($s->kind ?? '');
            if ($kind !== '' && !in_array($kind, Livestock::EVENT_KINDS, true)) $kind = '';
            $hour = (string)($s->hour ?? '');
            if (!preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $hour)) $hour = '';
            $steps[] = ['day' => (int)$day, 'title' => $title, 'kind' => $kind, 'hour' => $hour];
        }
        if (!$steps || count($steps) > 30) throw new RuntimeException('Protokole 1–30 adım ekleyin.', 422);
        usort($steps, static fn($x, $y) => $x['day'] <=> $y['day']);
        $species = array_values(array_intersect(array_keys(Livestock::SPECIES), array_map('strval', (array)($b->species ?? []))));
        $id = (string)($b->id ?? ''); $now = Livestock::now();
        if ($id !== '' && preg_match('/\A[a-f0-9]{24}\z/', $id) && $this->lv->one('SELECT 1 FROM lv_protocol WHERE partner_id=? AND id=?', [$p, $id])) {
            $this->db->prepare('UPDATE lv_protocol SET name=?,species=?,purpose=?,steps=?,updated_at=? WHERE partner_id=? AND id=?')->execute([$name, implode(',', $species), Livestock::str($b, 'purpose', 200), json_encode($steps, JSON_UNESCAPED_UNICODE), $now, $p, $id]);
        } else {
            $id = bin2hex(random_bytes(12));
            $this->db->prepare('INSERT INTO lv_protocol(partner_id,id,name,species,purpose,steps,author,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$p, $id, $name, implode(',', $species), Livestock::str($b, 'purpose', 200), json_encode($steps, JSON_UNESCAPED_UNICODE), Livestock::who($a), $now, $now]);
        }
        $this->lv->audit($p, $a, 'herd.protocol', $id, $name);
        return ['id' => $id];
    }

    private function protocolArchive(string $p, array $a, object $b): array
    {
        $this->db->prepare('UPDATE lv_protocol SET archived=1,updated_at=? WHERE partner_id=? AND id=?')->execute([Livestock::now(), $p, (string)($b->id ?? '')]);
        return ['ok' => true];
    }

    /** Protokole kayıt: aynı protokolde aktif çalışması olan veya türü uymayan hayvan atlanır (neden listelenir). Aynı işlem anahtarı tekrar gelirse yeni kayıt oluşmaz. */
    private function enroll(string $p, array $a, object $b): array
    {
        $op = Livestock::opKey($b);
        $pid = (string)($b->protocol ?? '');
        $proto = null;
        foreach ($this->protocolList($p) as $x) if ($x['id'] === $pid) $proto = $x;
        if (!$proto) throw new RuntimeException('Protokol bulunamadı.', 404);
        $start = Livestock::day($b, 'start', true, 'Başlangıç günü');
        if ($start < self::addDays(self::today(), -60) || $start > self::addDays(self::today(), 60)) throw new RuntimeException('Başlangıç bugünden en fazla 60 gün önce/sonra olabilir.', 422);
        $ids = array_values(array_unique(array_filter(array_map('strval', (array)($b->animals ?? [])))));
        if (!$ids || count($ids) > 300) throw new RuntimeException('1–300 hayvan seçin.', 422);
        $made = []; $skipped = [];
        foreach ($ids as $i => $id) {
            $key = substr($op, 0, 64).'-'.$i;
            if ($prev = $this->lv->one('SELECT id FROM lv_protocol_run WHERE partner_id=? AND op_key=? FOR UPDATE', [$p, $key])) { $made[] = $prev['id']; continue; }
            $an = $this->lv->animal($p, $a, $id);
            $label = $an['tag'] ?: $an['name'];
            if ($an['status'] !== 'aktif') { $skipped[] = ['tag' => $label, 'reason' => 'Aktif değil']; continue; }
            if ($proto['species'] && !in_array($an['species'], $proto['species'], true)) { $skipped[] = ['tag' => $label, 'reason' => 'Tür protokole uymuyor']; continue; }
            $this->lv->one('SELECT id FROM lv_animal WHERE partner_id=? AND id=? FOR UPDATE', [$p, $an['id']]);
            if ($this->lv->one("SELECT 1 FROM lv_protocol_run WHERE partner_id=? AND animal_id=? AND protocol_id=? AND status='aktif' FOR UPDATE", [$p, $an['id'], $pid])) { $skipped[] = ['tag' => $label, 'reason' => 'Bu protokolde zaten aktif']; continue; }
            $rid = bin2hex(random_bytes(12)); $now = Livestock::now();
            $this->db->prepare('INSERT INTO lv_protocol_run(partner_id,id,op_key,animal_id,farm_id,protocol_id,name,start,steps,done,author,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$p, $rid, $key, $an['id'], $an['farm_id'], $pid, $proto['name'], $start, json_encode($proto['steps'], JSON_UNESCAPED_UNICODE), '{}', Livestock::who($a), $now, $now]);
            $made[] = $rid;
        }
        $this->lv->audit($p, $a, 'herd.enroll', $pid, count($made).' kayıt, '.count($skipped).' atlandı');
        return ['enrolled' => count($made), 'runs' => $made, 'skipped' => $skipped];
    }

    private function run(string $p, array $a, string $id): array
    {
        $r = $this->lv->one('SELECT * FROM lv_protocol_run WHERE partner_id=? AND id=? FOR UPDATE', [$p, $id]);
        if (!$r) throw new RuntimeException('Protokol kaydı bulunamadı.', 404);
        $this->lv->farm($p, $a, $r['farm_id']);
        return $r;
    }

    /** Adım tamam / atlandı. Aynı adım iki kez işaretlenirse ilk kayıt korunur. */
    private function step(string $p, array $a, object $b): array
    {
        $r = $this->run($p, $a, (string)($b->run ?? ''));
        if ($r['status'] !== 'aktif') throw new RuntimeException('Bu protokol kaydı kapalı.', 409);
        $steps = self::data($r['steps']); $done = self::data($r['done']);
        $i = (int)($b->idx ?? -1);
        if (!isset($steps[$i])) throw new RuntimeException('Adım bulunamadı.', 404);
        if (isset($done[$i])) return ['ok' => true, 'duplicate' => true, 'status' => $r['status']];
        $done[$i] = ['at' => Livestock::now(), 'by' => Livestock::who($a), 'skip' => !empty($b->skip), 'note' => Livestock::str($b, 'note', 200), 'event' => preg_match('/\A[a-f0-9]{24}\z/', (string)($b->event ?? '')) ? $b->event : null];
        $status = count($done) >= count($steps) ? 'tamam' : 'aktif';
        $this->db->prepare('UPDATE lv_protocol_run SET done=?,status=?,updated_at=? WHERE partner_id=? AND id=?')->execute([json_encode($done, JSON_UNESCAPED_UNICODE), $status, Livestock::now(), $p, $r['id']]);
        $this->lv->audit($p, $a, 'herd.step', $r['id'], ($i + 1).'. adım'.(!empty($b->skip) ? ' atlandı' : ''));
        return ['ok' => true, 'status' => $status];
    }

    private function runCancel(string $p, array $a, object $b): array
    {
        $r = $this->run($p, $a, (string)($b->run ?? ''));
        $this->db->prepare("UPDATE lv_protocol_run SET status='iptal',updated_at=? WHERE partner_id=? AND id=?")->execute([Livestock::now(), $p, $r['id']]);
        $this->lv->audit($p, $a, 'herd.run.cancel', $r['id'], Livestock::str($b, 'reason', 200));
        return ['ok' => true];
    }

    /* ------------------------------------------------------------ üreme KPI */

    private function kpi(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $species = self::speciesSet((string)($q['species'] ?? 'buyuk'));
        $today = self::today();
        $set = $this->lv->settings($p); $hs = $this->herdSettings($p); $tg = $hs['targets'];
        $sp0 = $species[0];
        $vwp = (int)($set[$sp0]['vwp'] ?? 50); $gest = (int)($set[$sp0]['gestation'] ?? 283); $lag = (int)($set[$sp0]['pregCheck'] ?? 32); $cycle = (int)($set[$sp0]['cycle'] ?? 21);
        $since = self::addDays($today, -760);
        $herd = $this->herd($p, $w, $args, $species, ['calving', 'insemination', 'ram', 'pregcheck', 'abort', 'exit'], $since);
        $R = [];
        foreach ($herd as $id => $an) if ($an['sex'] === 'D') $R[$id] = self::repro($an, $gest);
        $yearAgo = self::addDays($today, -365);
        // Hizmet (tohumlama) göstergeleri: son 12 ay
        $known = 0; $conc = 0; $fsKnown = 0; $fsConc = 0; $services = 0; $dimFirst = []; $daysOpen = []; $ci = []; $afc = []; $loss = 0; $confirmed = 0; $byProto = [];
        foreach ($R as $id => $r) {
            foreach ($r['ins'] as $x) {
                if ($x['at'] < $yearAgo) continue;
                $services++;
                if ($x['outcome'] !== 'bilinmiyor') { $known++; if ($x['outcome'] === 'gebe') $conc++; if ($x['first'] && $x['calving']) { $fsKnown++; if ($x['outcome'] === 'gebe') $fsConc++; } }
                if ($x['first'] && $x['dim'] !== null && $x['dim'] < 400) $dimFirst[] = $x['dim'];
                $pk = $x['protocol'] !== '' ? 'Protokol (TAI)' : 'Gözlenen kızgınlık';
                if ($x['outcome'] !== 'bilinmiyor') { $byProto[$pk]['n'] = ($byProto[$pk]['n'] ?? 0) + 1; $byProto[$pk]['c'] = ($byProto[$pk]['c'] ?? 0) + ($x['outcome'] === 'gebe' ? 1 : 0); }
                if ($x['outcome'] === 'gebe' && $x['calving']) $daysOpen[] = self::diffDays($x['calving'], $x['conception'] ?? $x['at']);
            }
            $cs = array_column($r['calvings'], 'at');
            for ($i = 1; $i < count($cs); $i++) if ($cs[$i] >= $yearAgo) $ci[] = round(self::diffDays($cs[$i - 1], $cs[$i]) / 30.4375, 1);
            if ($cs && $cs[0] >= $yearAgo && $herd[$id]['birth'] && (int)$herd[$id]['lactation'] <= 1) $afc[] = self::months($herd[$id]['birth'], $cs[0]);
            foreach ($r['preg'] as $g) if ($g['from'] >= $yearAgo) { $confirmed++; if ($g['lost']) $loss++; }
        }
        // 21 günlük döngüler (son 12 döngü): uygun = gönüllü bekleme süresini geçmiş, gebe değil, sürüde
        $cycles = [];
        $end0 = self::addDays($today, 1);
        for ($k = 11; $k >= 0; $k--) {
            $s = self::addDays($end0, -($k + 1) * $cycle); $e = self::addDays($s, $cycle);
            $elig = 0; $bred = 0; $preg = 0;
            foreach ($R as $id => $r) {
                $an = $herd[$id];
                if ($r['exit'] && $r['exit']['at'] <= $s) continue;
                if ($an['status'] !== 'aktif' && $an['status_at'] && substr($an['status_at'], 0, 10) <= $s) continue;
                $last = null; foreach ($r['calvings'] as $c) if ($c['at'] <= $s) $last = $c['at'];
                if (!$last || self::addDays($last, $vwp) > $s) continue;
                if (self::pregnantOn($r, $s)) continue;
                $elig++;
                $b = false; $g = false;
                foreach ($r['ins'] as $x) if ($x['at'] >= $s && $x['at'] < $e) { $b = true; if ($x['outcome'] === 'gebe') $g = true; }
                if ($b) $bred++; if ($g) $preg++;
            }
            $pending = $e > self::addDays($today, -$lag);
            $cycles[] = ['start' => $s, 'end' => self::addDays($e, -1), 'eligible' => $elig, 'bred' => $bred, 'preg' => $preg, 'hdr' => self::pct($bred, $elig), 'pr' => $pending ? null : self::pct($preg, $elig), 'pending' => $pending];
        }
        $done = array_filter($cycles, static fn($c) => !$c['pending']);
        $sumE = array_sum(array_column($done, 'eligible')); $sumP = array_sum(array_column($done, 'preg'));
        $sumEA = array_sum(array_column($cycles, 'eligible')); $sumB = array_sum(array_column($cycles, 'bred'));
        $pr = self::pct($sumP, $sumE); $hdr = self::pct($sumB, $sumEA);
        $cr = self::pct($conc, $known); $fscr = self::pct($fsConc, $fsKnown);
        $spc = $conc ? round($known / $conc, 2) : null;
        $m = [
            'pr' => ['label' => '21 günlük gebelik oranı', 'value' => $pr, 'unit' => '%', 'target' => $tg['pr'], 'status' => self::status($pr, $tg['pr']), 'n' => $sumE, 'help' => 'Uygun ineklerden her 21 günde gebe kalanların oranı. Sürü üreme performansının en kapsamlı göstergesi (HDR × CR).'],
            'hdr' => ['label' => 'Kızgınlık tespit / tohumlama oranı', 'value' => $hdr, 'unit' => '%', 'target' => $tg['hdr'], 'status' => self::status($hdr, $tg['hdr']), 'n' => $sumEA, 'help' => 'Uygun ineklerden 21 günde tohumlananların oranı.'],
            'cr' => ['label' => 'Gebe kalma oranı (tüm tohumlamalar)', 'value' => $cr, 'unit' => '%', 'target' => $tg['cr'], 'status' => self::status($cr, $tg['cr']), 'n' => $known, 'help' => 'Sonucu bilinen tohumlamalardan gebelikle sonuçlananlar.'],
            'fscr' => ['label' => 'İlk tohumlamada gebe kalma', 'value' => $fscr, 'unit' => '%', 'target' => $tg['fscr'], 'status' => self::status($fscr, $tg['fscr']), 'n' => $fsKnown, 'help' => 'Doğumdan sonraki ilk tohumlamanın başarısı.'],
            'spc' => ['label' => 'Gebelik başına tohumlama', 'value' => $spc, 'unit' => '', 'target' => $tg['spc'], 'status' => self::status($spc, $tg['spc'], false), 'n' => $known, 'help' => 'Düşük olması iyidir.'],
            'dimFirst' => ['label' => 'İlk tohumlama günü (ort.)', 'value' => self::avg($dimFirst, 0), 'unit' => 'gün', 'target' => $tg['dimFirst'], 'status' => self::status(self::avg($dimFirst, 0), $tg['dimFirst'], false), 'n' => count($dimFirst), 'help' => 'Doğumdan ilk tohumlamaya kadar geçen gün.'],
            'daysOpen' => ['label' => 'Boş gün (ort.)', 'value' => self::avg($daysOpen, 0), 'unit' => 'gün', 'target' => $tg['daysOpen'], 'status' => self::status(self::avg($daysOpen, 0), $tg['daysOpen'], false), 'n' => count($daysOpen), 'help' => 'Doğumdan gebe kalmaya kadar geçen gün.'],
            'ci' => ['label' => 'Buzağılama aralığı (ort.)', 'value' => self::avg($ci), 'unit' => 'ay', 'target' => $tg['ci'], 'status' => self::status(self::avg($ci), $tg['ci'], false), 'n' => count($ci), 'help' => 'Ardışık iki doğum arası.'],
            'loss' => ['label' => 'Gebelik kaybı', 'value' => self::pct($loss, $confirmed), 'unit' => '%', 'target' => $tg['loss'], 'status' => self::status(self::pct($loss, $confirmed), $tg['loss'], false), 'n' => $confirmed, 'help' => 'Doğrulanmış gebeliklerden abort veya sonradan boş bulunanlar.'],
            'afc' => ['label' => 'İlk buzağılama yaşı', 'value' => self::avg($afc), 'unit' => 'ay', 'target' => $tg['afc'], 'status' => self::status(self::avg($afc), $tg['afc'], false), 'n' => count($afc), 'help' => 'Düvelerin ilk doğum yaşı.'],
        ];
        // Sorunlu inekler
        $problem = [];
        foreach ($R as $id => $r) {
            $an = $herd[$id];
            if ($an['status'] !== 'aktif' || !$r['calvings']) continue;
            $lastC = end($r['calvings'])['at'];
            $dim = self::diffDays($lastC, $today);
            if (self::pregnantOn($r, $today)) continue;
            $svc = count(array_filter($r['ins'], static fn($x) => $x['at'] >= $lastC));
            $why = [];
            if ($svc >= 3) $why[] = $svc.' tohumlama, gebe değil';
            if ($dim > 150) $why[] = 'Laktasyon '.$dim.'. gün, gebe değil';
            if ($svc === 0 && $dim > $vwp + 30) $why[] = 'Tohumlanmamış ('.$dim.'. gün)';
            if ($why) $problem[] = ['id' => $id, 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'dim' => $dim, 'services' => $svc, 'why' => $why];
        }
        usort($problem, static fn($x, $y) => $y['dim'] <=> $x['dim']);
        // Sürüden çıkışlar
        $exits = []; $early = 0; $exitN = 0;
        foreach ($R as $id => $r) if ($r['exit'] && $r['exit']['at'] >= $yearAgo) {
            $exitN++; $exits[$r['exit']['reason']] = ($exits[$r['exit']['reason']] ?? 0) + 1;
            $lastC = null; foreach ($r['calvings'] as $c) if ($c['at'] <= $r['exit']['at']) $lastC = $c['at'];
            if ($lastC && self::diffDays($lastC, $r['exit']['at']) <= 60) $early++;
        }
        arsort($exits);
        $proto = [];
        foreach ($byProto as $k => $v) $proto[] = ['label' => $k, 'n' => $v['n'], 'cr' => self::pct($v['c'], $v['n'])];
        $females = count(array_filter($herd, static fn($x) => $x['sex'] === 'D' && $x['status'] === 'aktif'));
        return ['metrics' => $m, 'cycles' => $cycles, 'problem' => array_slice($problem, 0, 200), 'problemTotal' => count($problem), 'byMethod' => $proto,
            'exits' => ['total' => $exitN, 'early' => $early, 'earlyPct' => self::pct($early, $exitN), 'reasons' => array_map(static fn($k, $v) => ['reason' => $k, 'label' => Livestock::EXIT_REASONS[$k] ?? $k, 'n' => $v], array_keys($exits), $exits), 'rate' => self::pct($exitN, max(1, $females + $exitN))],
            'females' => $females, 'assumptions' => ['vwp' => $vwp, 'cycle' => $cycle, 'pregCheckLag' => $lag, 'gestation' => $gest, 'species' => $species,
                'note' => 'Son '.$lag.' günde biten döngülerin gebelik sonucu henüz bilinmediği için PR ortalamasına katılmaz.']];
    }

    /* ------------------------------------------------------------ geçiş dönemi */

    private static function freshRisk(array $calv, array $fresh, ?float $bcsPre): array
    {
        $score = 0; $why = [];
        if ($calv['ease'] >= 3) { $score += 1; $why[] = 'Güç doğum'; }
        if ($calv['n'] >= 2) { $score += 1; $why[] = 'İkiz'; }
        if ($calv['retained']) { $score += 2; $why[] = 'Son atılmadı'; }
        if ($bcsPre !== null && ($bcsPre >= 4 || $bcsPre <= 2.5)) { $score += 1; $why[] = 'Doğum öncesi BCS '.$bcsPre; }
        foreach ($fresh as $f) {
            $d = $f['d'];
            if (($d['temp'] ?? 0) >= 39.5) { $score += 2; $why[] = 'Ateş '.$d['temp']; }
            if (($d['bhb'] ?? 0) >= 3.0) { $score += 3; $why[] = 'BHB '.$d['bhb'].' (klinik ketozis)'; } elseif (($d['bhb'] ?? 0) >= 1.2 || !empty($d['ketosis'])) { $score += 2; $why[] = 'Subklinik ketozis'; }
            if (($d['appetite'] ?? '') === 'yok') { $score += 2; $why[] = 'İştah yok'; } elseif (($d['appetite'] ?? '') === 'azalmis') { $score += 1; $why[] = 'İştah azalmış'; }
            if (($d['discharge'] ?? 0) >= 2) { $score += 2; $why[] = 'Metritis şüphesi (akıntı '.$d['discharge'].')'; }
            if (!empty($d['milkFever'])) { $score += 2; $why[] = 'Süt humması'; }
            if (!empty($d['rp'])) { $score += 2; $why[] = 'Son atılmadı'; }
            if (!empty($d['da'])) { $score += 3; $why[] = 'Abomazum deplasmanı'; }
        }
        $why = array_values(array_unique($why));
        return ['score' => $score, 'level' => $score >= 4 ? 'yuksek' : ($score >= 2 ? 'orta' : 'dusuk'), 'why' => $why];
    }

    private function transition(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today();
        $herd = $this->herd($p, $w, $args, ['sigir', 'manda'], ['calving', 'fresh', 'bcs', 'mastitis', 'exit', 'pregcheck', 'insemination'], self::addDays($today, -400));
        $set = $this->lv->settings($p);
        $fresh = []; $close = [];
        $stats = ['calvings' => 0, 'rp' => 0, 'milkFever' => 0, 'ketosis' => 0, 'da' => 0, 'metritis' => 0, 'mastitis30' => 0, 'exit60' => 0, 'checked' => 0];
        $yearAgo = self::addDays($today, -365);
        foreach ($herd as $id => $an) {
            if ($an['sex'] !== 'D') continue;
            $calv = []; $fr = []; $bcs = []; $mast = []; $exit = null; $lastPreg = null;
            foreach ($an['ev'] as $e) {
                $d = self::data($e['data']); $day = substr($e['at'], 0, 10);
                if ($e['kind'] === 'calving') $calv[] = ['at' => $day, 'ease' => (int)($d['ease'] ?? 1), 'n' => count($d['calves'] ?? []), 'retained' => !empty($d['retained'])];
                elseif ($e['kind'] === 'fresh') $fr[] = ['at' => $day, 'd' => $d, 'bcs' => $e['num']];
                elseif ($e['kind'] === 'bcs') $bcs[] = ['at' => $day, 'v' => (float)$e['num']];
                elseif ($e['kind'] === 'mastitis' && !empty($d['clinical'])) $mast[] = $day;
                elseif ($e['kind'] === 'exit') $exit = $day;
                elseif ($e['kind'] === 'pregcheck' && ($d['result'] ?? '') === 'gebe') $lastPreg = $day;
            }
            foreach ($calv as $ci => $c) {
                $next = $calv[$ci + 1]['at'] ?? '9999-12-31';
                $f = array_values(array_filter($fr, static fn($x) => $x['at'] >= $c['at'] && $x['at'] < $next && self::diffDays($c['at'], $x['at']) <= 30));
                $pre = null; foreach ($bcs as $x) if ($x['at'] < $c['at'] && self::diffDays($x['at'], $c['at']) <= 45) $pre = $x['v'];
                if ($c['at'] >= $yearAgo) {
                    $stats['calvings']++;
                    if ($f) $stats['checked']++;
                    $flags = ['rp' => $c['retained'], 'milkFever' => false, 'ketosis' => false, 'da' => false, 'metritis' => false];
                    foreach ($f as $x) { $d = $x['d']; $flags['rp'] = $flags['rp'] || !empty($d['rp']); $flags['milkFever'] = $flags['milkFever'] || !empty($d['milkFever']); $flags['ketosis'] = $flags['ketosis'] || !empty($d['ketosis']) || ($d['bhb'] ?? 0) >= 1.2; $flags['da'] = $flags['da'] || !empty($d['da']); $flags['metritis'] = $flags['metritis'] || ($d['discharge'] ?? 0) >= 2; }
                    foreach ($flags as $k => $v) if ($v) $stats[$k]++;
                    foreach ($mast as $m) if ($m >= $c['at'] && self::diffDays($c['at'], $m) <= 30) { $stats['mastitis30']++; break; }
                    if ($exit && $exit >= $c['at'] && self::diffDays($c['at'], $exit) <= 60) $stats['exit60']++;
                }
                $dim = self::diffDays($c['at'], $today);
                if ($ci === count($calv) - 1 && $dim <= 30 && $an['status'] === 'aktif') {
                    $risk = self::freshRisk($c, $f, $pre);
                    $lastF = $f ? end($f) : null;
                    $fresh[] = ['id' => $id, 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'dim' => $dim, 'calving' => $c['at'], 'lactation' => (int)$an['lactation'], 'checks' => count($f),
                        'lastCheck' => $lastF['at'] ?? null, 'temp' => $lastF['d']['temp'] ?? null, 'bhb' => $lastF['d']['bhb'] ?? null, 'appetite' => $lastF['d']['appetite'] ?? null] + $risk;
                }
            }
            // Yakın kuru (doğuma ≤21 gün)
            if ($an['status'] === 'aktif' && $lastPreg) {
                $st = $this->lv->reproState($p, $id, $an);
                if ($st['pregnant'] && $st['expected'] && $st['expected'] >= $today && $st['expected'] <= self::addDays($today, 21)) {
                    $b = $bcs ? end($bcs)['v'] : null;
                    $close[] = ['id' => $id, 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'expected' => $st['expected'], 'days' => self::diffDays($today, $st['expected']), 'bcs' => $b, 'dry' => $st['dry'],
                        'risk' => ($b !== null && ($b >= 4 || $b <= 2.5)) || (int)$an['lactation'] >= 3 ? 'dikkat' : 'normal'];
                }
            }
        }
        usort($fresh, static fn($x, $y) => [$y['score'], $x['dim']] <=> [$x['score'], $y['dim']]);
        usort($close, static fn($x, $y) => $x['days'] <=> $y['days']);
        $n = max(1, $stats['calvings']);
        $inc = [];
        foreach (['rp' => ['Son atılmaması (RP)', 8], 'milkFever' => ['Süt humması', 5], 'ketosis' => ['Ketozis (klinik + subklinik)', 15], 'da' => ['Abomazum deplasmanı', 3], 'metritis' => ['Metritis', 10], 'mastitis30' => ['İlk 30 gün klinik mastitis', 8], 'exit60' => ['İlk 60 günde sürüden çıkış', 6]] as $k => [$label, $t])
            $inc[] = ['key' => $k, 'label' => $label, 'n' => $stats[$k], 'pct' => self::pct($stats[$k], $stats['calvings']), 'target' => $t, 'status' => self::status(self::pct($stats[$k], $stats['calvings']), $t, false)];
        return ['fresh' => $fresh, 'close' => $close, 'incidence' => $inc, 'calvings' => $stats['calvings'], 'checkedPct' => self::pct($stats['checked'], $n),
            'assumptions' => 'Risk puanı: güç doğum/ikiz/BCS +1; ateş ≥39,5 °C, BHB ≥1,2 mmol/L, akıntı ≥2, süt humması, son atılmama +2; BHB ≥3,0 ve abomazum deplasmanı +3. ≥4 yüksek, 2–3 orta.'];
    }

    /* ------------------------------------------------------------ meme sağlığı */

    private function udder(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today();
        $thr = (float)$this->herdSettings($p)['targets']['scc'] * 1000;
        $tests = [];
        foreach ($this->lv->all("SELECT e.animal_id,e.at,e.kind,e.num,JSON_VALUE(e.data,'$.scc') scc FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id
            WHERE e.partner_id=? AND e.voided=0 AND e.kind IN ('milk','mastitis') AND e.at>=? AND JSON_VALUE(e.data,'$.scc') IS NOT NULL AND JSON_VALUE(e.data,'$.scc')<>'null'$w ORDER BY e.at", [$p, self::addDays($today, -500).' 00:00:00', ...$args]) as $r)
            if (is_numeric($r['scc'])) $tests[$r['animal_id']][] = ['at' => substr($r['at'], 0, 10), 'scc' => (float)$r['scc'], 'liters' => $r['kind'] === 'milk' ? (float)$r['num'] : null];
        $herd = $this->herd($p, $w, $args, ['sigir', 'manda', 'koyun', 'keci'], ['calving', 'dryoff', 'mastitis'], self::addDays($today, -500));
        $cls = ['saglikli' => 0, 'yeni' => 0, 'kronik' => 0, 'iyilesti' => 0]; $list = []; $top = [];
        foreach ($tests as $id => $t) {
            if (!isset($herd[$id]) || $herd[$id]['status'] !== 'aktif') continue;
            $recent = array_values(array_filter($t, static fn($x) => $x['at'] >= self::addDays($today, -60)));
            if (!$recent) continue;
            $cur = end($recent); $prev = null;
            foreach (array_reverse($t) as $x) if ($x['at'] < $cur['at'] && self::diffDays($x['at'], $cur['at']) >= 14) { $prev = $x; break; }
            $hi = $cur['scc'] >= $thr; $phi = $prev ? $prev['scc'] >= $thr : null;
            $c = $phi === null ? ($hi ? 'yeni' : 'saglikli') : ($hi ? ($phi ? 'kronik' : 'yeni') : ($phi ? 'iyilesti' : 'saglikli'));
            $cls[$c]++;
            $top[] = ['id' => $id, 'tag' => $herd[$id]['tag'] ?: $herd[$id]['name'], 'farm' => $herd[$id]['farm'], 'scc' => $cur['scc'], 'prev' => $prev['scc'] ?? null, 'class' => $c, 'at' => $cur['at'], 'ls' => round(log($cur['scc'] / 100000, 2) + 3, 1), 'liters' => $cur['liters']];
        }
        usort($top, static fn($x, $y) => $y['scc'] <=> $x['scc']);
        $tested = array_sum($cls);
        // Tankın en yüksek SHS'li ineklere göre katkısı (litre biliniyorsa)
        $load = 0; foreach ($top as $x) $load += $x['scc'] * ($x['liters'] ?: 1);
        foreach ($top as &$x) $x['share'] = $load > 0 ? round($x['scc'] * ($x['liters'] ?: 1) / $load * 100, 1) : null;
        unset($x);
        // Klinik mastitis
        $yearAgo = self::addDays($today, -365); $clin = 0; $repeat = []; $quarters = ['SO' => 0, 'SA' => 0, 'RO' => 0, 'RA' => 0]; $grades = ['1' => 0, '2' => 0, '3' => 0]; $monthly = [];
        $dry = ['n' => 0, 'cured' => 0, 'new' => 0, 'chronic' => 0, 'healthy' => 0];
        foreach ($herd as $id => $an) {
            $cal = []; $dries = [];
            foreach ($an['ev'] as $e) {
                $d = self::data($e['data']); $day = substr($e['at'], 0, 10);
                if ($e['kind'] === 'mastitis' && !empty($d['clinical']) && $day >= $yearAgo) {
                    $clin++; $repeat[$id] = ($repeat[$id] ?? 0) + 1; $monthly[substr($day, 0, 7)] = ($monthly[substr($day, 0, 7)] ?? 0) + 1;
                    foreach (($d['quarters'] ?? []) as $k => $qq) if (isset($quarters[$k]) && (($qq['grade'] ?? '') !== '' || in_array($qq['milk'] ?? '', ['pihti', 'sulu', 'kanli', 'irin'], true))) { $quarters[$k]++; if (isset($grades[$qq['grade'] ?? ''])) $grades[$qq['grade']]++; }
                }
                if ($e['kind'] === 'calving') $cal[] = $day;
                if ($e['kind'] === 'dryoff') $dries[] = $day;
            }
            $t = $tests[$id] ?? [];
            foreach ($dries as $dd) {
                $next = null; foreach ($cal as $c) if ($c > $dd) { $next = $c; break; }
                if (!$next) continue;
                $before = null; foreach ($t as $x) if ($x['at'] <= $dd && self::diffDays($x['at'], $dd) <= 60) $before = $x['scc'];
                $after = null; foreach ($t as $x) if ($x['at'] >= $next && self::diffDays($next, $x['at']) <= 60) { $after = $x['scc']; break; }
                if ($before === null || $after === null) continue;
                $dry['n']++;
                $k = $before >= $thr ? ($after >= $thr ? 'chronic' : 'cured') : ($after >= $thr ? 'new' : 'healthy');
                $dry[$k]++;
            }
        }
        $cows = count(array_filter($herd, static fn($x) => $x['status'] === 'aktif' && $x['sex'] === 'D' && (int)$x['lactation'] > 0));
        $tank = $this->lv->all("SELECT t.day, SUM(t.liters) liters, ROUND(SUM(t.scc*t.liters)/NULLIF(SUM(CASE WHEN t.scc IS NULL THEN 0 ELSE t.liters END),0)) scc, AVG(t.fat) fat, AVG(t.protein) protein FROM lv_tank t JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=t.partner_id AND f.id=t.farm_id
            WHERE t.partner_id=? AND t.day>=?$w GROUP BY t.day ORDER BY t.day", [$p, self::addDays($today, -90), ...$args]);
        ksort($monthly);
        $hiDry = $dry['cured'] + $dry['chronic'];
        $lowDry = $dry['new'] + $dry['healthy'];
        return ['threshold' => $thr, 'classes' => $cls, 'tested' => $tested, 'highPct' => self::pct($cls['yeni'] + $cls['kronik'], $tested), 'newPct' => self::pct($cls['yeni'], $cls['saglikli'] + $cls['yeni']),
            'chronicPct' => self::pct($cls['kronik'], $tested), 'top' => array_slice($top, 0, 25),
            'clinical' => ['cases' => $clin, 'cows' => $cows, 'rate' => $cows ? round($clin / $cows * 100, 1) : null, 'target' => $this->herdSettings($p)['targets']['clinMast'], 'repeat' => count(array_filter($repeat, static fn($n) => $n >= 2)), 'quarters' => $quarters, 'grades' => $grades,
                'monthly' => array_map(static fn($k, $v) => ['month' => $k, 'n' => $v], array_keys($monthly), $monthly)],
            'dry' => $dry + ['curePct' => self::pct($dry['cured'], $hiDry), 'newPct' => self::pct($dry['new'], $lowDry)],
            'tank' => array_map(static fn($r) => ['day' => $r['day'], 'liters' => (float)$r['liters'], 'scc' => $r['scc'] !== null ? (int)$r['scc'] : null, 'fat' => $r['fat'] !== null ? round((float)$r['fat'], 2) : null, 'protein' => $r['protein'] !== null ? round((float)$r['protein'], 2) : null], $tank),
            'assumptions' => 'Somatik hücre eşiği '.number_format($thr, 0, ',', '.').'/mL. Yeni enfeksiyon: önceki test altında, son test üstünde (testler arası ≥14 gün). Kuru dönem: kuruya çıkıştan önceki 60 gün ve doğumdan sonraki 60 gün içindeki testler.'];
    }

    /* ------------------------------------------------------------ tırnak */

    private function hoof(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today();
        $rows = $this->lv->all("SELECT e.animal_id,e.at,e.num,e.data,a.tag,a.name aname,a.status,f.name farm FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id
            WHERE e.partner_id=? AND e.kind='hoof' AND e.voided=0 AND e.at>=?$w ORDER BY e.at", [$p, self::addDays($today, -365).' 00:00:00', ...$args]);
        $latest = []; $lesions = []; $zones = []; $legs = ['SO' => 0, 'SA' => 0, 'RO' => 0, 'RA' => 0]; $monthly = []; $recheck = [];
        foreach ($rows as $r) {
            $d = self::data($r['data']); $m = substr($r['at'], 0, 7);
            if ($r['num'] !== null) { $monthly[$m]['n'] = ($monthly[$m]['n'] ?? 0) + 1; if ((float)$r['num'] >= 3) $monthly[$m]['lame'] = ($monthly[$m]['lame'] ?? 0) + 1; }
            foreach (($d['feet'] ?? []) as $leg => $f) {
                if (isset($legs[$leg]) && ($f['lesion'] ?? '') !== '') $legs[$leg]++;
                if (($f['lesion'] ?? '') !== '') $lesions[$f['lesion']] = ($lesions[$f['lesion']] ?? 0) + 1;
                if (($f['zone'] ?? '') !== '') $zones[$f['zone']] = ($zones[$f['zone']] ?? 0) + 1;
            }
            if ($r['status'] === 'aktif') $latest[$r['animal_id']] = ['id' => $r['animal_id'], 'tag' => $r['tag'] ?: $r['aname'], 'farm' => $r['farm'], 'at' => substr($r['at'], 0, 10), 'score' => $r['num'] !== null ? (float)$r['num'] : null, 'recheck' => $d['recheck'] ?? null,
                'lesion' => implode(', ', array_filter(array_map(static fn($f) => $f['lesion'] ?? '', $d['feet'] ?? [])))];
        }
        $scored = array_filter($latest, static fn($x) => $x['score'] !== null && $x['at'] >= self::addDays($today, -90));
        $lame = array_filter($scored, static fn($x) => $x['score'] >= 3); $severe = array_filter($scored, static fn($x) => $x['score'] >= 4);
        foreach ($latest as $x) if ($x['recheck'] && $x['recheck'] <= self::addDays($today, 14)) $recheck[] = $x;
        usort($recheck, static fn($x, $y) => strcmp($x['recheck'], $y['recheck']));
        arsort($lesions); arsort($zones); ksort($monthly);
        $lameList = array_values($lame); usort($lameList, static fn($x, $y) => $y['score'] <=> $x['score']);
        return ['scored' => count($scored), 'lame' => count($lame), 'severe' => count($severe), 'prevalence' => self::pct(count($lame), count($scored)), 'target' => $this->herdSettings($p)['targets']['lame'],
            'lesions' => array_map(static fn($k, $v) => ['label' => $k, 'n' => $v], array_keys($lesions), $lesions), 'zones' => array_map(static fn($k, $v) => ['zone' => (string)$k, 'n' => $v], array_keys($zones), $zones), 'legs' => $legs,
            'monthly' => array_map(static fn($k, $v) => ['month' => $k, 'n' => $v['n'] ?? 0, 'pct' => self::pct($v['lame'] ?? 0, $v['n'] ?? 0)], array_keys($monthly), $monthly),
            'lameList' => array_slice($lameList, 0, 60), 'recheck' => $recheck, 'assumptions' => 'Topallık: son 90 günde skorlanan hayvanlarda son lokomosyon skoru ≥3 (1–5 ölçeği); ≥4 ağır.'];
    }

    /* ------------------------------------------------------------ genç hayvan */

    private function youngstock(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today(); $yearAgo = self::addDays($today, -365);
        $hs = $this->herdSettings($p);
        $herd = $this->herd($p, $w, $args, ['sigir', 'manda'], ['colostrum', 'weight', 'weaning', 'calving', 'exit', 'insemination'], self::addDays($today, -1100));
        $calves = []; $brix = []; $tp = []; $hrs = []; $dead = 0; $born = 0; $adg = []; $wean = [];
        $stillborn = 0; $calvedTotal = 0;
        foreach ($herd as $id => $an) {
            foreach ($an['ev'] as $e) if ($e['kind'] === 'calving' && substr($e['at'], 0, 10) >= $yearAgo) { $d = self::data($e['data']); foreach ($d['calves'] ?? [] as $c) { $calvedTotal++; if (empty($c['alive'])) $stillborn++; } }
            if (!$an['birth'] || $an['birth'] < $yearAgo) continue;
            $born++;
            $col = null; $ws = []; $exit = null; $wn = null;
            foreach ($an['ev'] as $e) {
                $d = self::data($e['data']);
                if ($e['kind'] === 'colostrum') { $col ??= []; if (isset($d['brix']) && $d['brix'] !== null) $col['brix'] = (float)$d['brix']; if (isset($d['hoursAfterBirth']) && $d['hoursAfterBirth'] !== null) $col['hours'] ??= (float)$d['hoursAfterBirth']; if (isset($d['serumTp']) && $d['serumTp'] !== null) $col['tp'] = (float)$d['serumTp']; }
                if ($e['kind'] === 'weight') $ws[] = ['at' => substr($e['at'], 0, 10), 'kg' => (float)$e['num']];
                if ($e['kind'] === 'weaning') $wn = ['at' => substr($e['at'], 0, 10), 'kg' => $e['num'] !== null ? (float)$e['num'] : null];
                if ($e['kind'] === 'exit') $exit = self::data($e['data']) + ['at' => substr($e['at'], 0, 10)];
            }
            if (isset($col['brix'])) $brix[] = $col['brix'];
            if (isset($col['tp'])) $tp[] = $col['tp'];
            if (isset($col['hours'])) $hrs[] = $col['hours'];
            $died = $an['status'] === 'oldu' && $an['status_at'] && self::diffDays($an['birth'], substr($an['status_at'], 0, 10)) <= 90;
            if ($died) $dead++;
            $g = null;
            $pre = array_values(array_filter($ws, static fn($x) => self::diffDays($an['birth'], $x['at']) <= 120));
            if (count($pre) >= 2) { $d0 = $pre[0]; $d1 = end($pre); $days = self::diffDays($d0['at'], $d1['at']); if ($days >= 7) { $g = round(($d1['kg'] - $d0['kg']) / $days, 3); $adg[] = $g; } }
            if ($wn && $wn['kg']) $wean[] = ['kg' => $wn['kg'], 'age' => self::diffDays($an['birth'], $wn['at'])];
            $calves[] = ['id' => $id, 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'birth' => $an['birth'], 'age' => self::diffDays($an['birth'], $today), 'sex' => $an['sex'], 'brix' => $col['brix'] ?? null,
                'tp' => $col['tp'] ?? null, 'hours' => $col['hours'] ?? null, 'adg' => $g, 'died' => $died, 'status' => $an['status'],
                'tpClass' => isset($col['tp']) ? ($col['tp'] >= 6.2 ? 'mukemmel' : ($col['tp'] >= 5.8 ? 'iyi' : ($col['tp'] >= 5.1 ? 'orta' : 'zayif'))) : null];
        }
        $tpCls = ['mukemmel' => 0, 'iyi' => 0, 'orta' => 0, 'zayif' => 0];
        foreach ($calves as $c) if ($c['tpClass']) $tpCls[$c['tpClass']]++;
        // Düveler: dişi, hiç doğurmamış, 6–30 ay
        $heifers = []; $afc = [];
        foreach ($herd as $id => $an) {
            if ($an['sex'] !== 'D' || !$an['birth']) continue;
            $calv = array_values(array_filter($an['ev'], static fn($e) => $e['kind'] === 'calving'));
            if ($calv) { if (substr($calv[0]['at'], 0, 10) >= $yearAgo && (int)$an['lactation'] <= 1) $afc[] = self::months($an['birth'], substr($calv[0]['at'], 0, 10)); continue; }
            if ($an['status'] !== 'aktif') continue;
            $age = self::months($an['birth'], $today);
            if ($age < 6 || $age > 30) continue;
            $lw = null; foreach ($an['ev'] as $e) if ($e['kind'] === 'weight') $lw = ['kg' => (float)$e['num'], 'at' => substr($e['at'], 0, 10)];
            $mature = (float)($hs['matureWeight'][$an['species']] ?? 650);
            $target = round($mature * 0.55);
            $bred = (bool)array_filter($an['ev'], static fn($e) => $e['kind'] === 'insemination');
            $pctM = $lw ? round($lw['kg'] / $mature * 100) : null;
            $state = $bred ? 'tohumlandi' : ($lw === null ? 'tartim-yok' : ($lw['kg'] >= $target && $age >= 12 ? 'hazir' : ($age >= 15 && $lw['kg'] < $target ? 'geride' : 'buyuyor')));
            $heifers[] = ['id' => $id, 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'age' => $age, 'weight' => $lw['kg'] ?? null, 'weighed' => $lw['at'] ?? null, 'target' => $target, 'pctMature' => $pctM, 'state' => $state];
        }
        usort($heifers, static fn($x, $y) => $y['age'] <=> $x['age']);
        $tpN = count($tp); $fpt = $tpCls['zayif'];
        return ['born' => $born, 'calves' => array_slice($calves, 0, 300), 'mortality' => ['dead' => $dead, 'pct' => self::pct($dead, $born), 'target' => $hs['targets']['calfMort'], 'stillborn' => $stillborn, 'stillbornPct' => self::pct($stillborn, $calvedTotal)],
            'colostrum' => ['n' => count($brix), 'brixAvg' => self::avg($brix), 'brixGood' => self::pct(count(array_filter($brix, static fn($x) => $x >= 22)), count($brix)), 'within2h' => self::pct(count(array_filter($hrs, static fn($x) => $x <= 2)), count($hrs)), 'within6h' => self::pct(count(array_filter($hrs, static fn($x) => $x <= 6)), count($hrs))],
            'passive' => ['n' => $tpN, 'classes' => $tpCls, 'fptPct' => self::pct($fpt, $tpN), 'target' => $hs['targets']['fpt']],
            'adg' => ['avg' => self::avg($adg, 3), 'n' => count($adg)], 'weaning' => ['n' => count($wean), 'kg' => self::avg(array_column($wean, 'kg')), 'age' => self::avg(array_column($wean, 'age'), 0)],
            'heifers' => $heifers, 'afc' => ['avg' => self::avg($afc), 'n' => count($afc), 'target' => $hs['targets']['afc']],
            'assumptions' => 'Kolostrum kalitesi Brix ≥%22. Pasif bağışıklık (serum total protein, g/dL): mükemmel ≥6,2; iyi 5,8–6,1; orta 5,1–5,7; zayıf <5,1. Düve tohumlama hedefi ergin ağırlığın %55\'i ve ≥12 ay.'];
    }

    /* ------------------------------------------------------------ besi */

    private function feedlot(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today();
        $period = max(7, min(180, (int)($q['period'] ?? 30)));
        $from = self::addDays($today, -$period);
        $hs = $this->herdSettings($p);
        $herd = $this->herd($p, $w, $args, ['sigir', 'manda', 'koyun', 'keci'], ['weight'], self::addDays($today, -400), true);
        $groups = [];
        foreach ($herd as $id => $an) {
            $ws = array_map(static fn($e) => ['at' => substr($e['at'], 0, 10), 'kg' => (float)$e['num']], $an['ev']);
            if (!$ws) continue;
            $key = $an['farm_id'].'|'.($an['grp'] ?: 'Grupsuz');
            $g = &$groups[$key];
            $g ??= ['farmId' => $an['farm_id'], 'farm' => $an['farm'], 'grp' => $an['grp'] ?: 'Grupsuz', 'species' => $an['species'], 'head' => 0, 'weights' => [], 'adg' => [], 'periodGain' => 0.0, 'animals' => []];
            $g['head']++;
            $last = end($ws); $g['weights'][] = $last['kg'];
            $adg = null;
            if (count($ws) >= 2) { $days = self::diffDays($ws[0]['at'], $last['at']); if ($days >= 7) { $adg = ($last['kg'] - $ws[0]['kg']) / $days; $g['adg'][] = $adg; } }
            // Dönem kazancı: dönem başına en yakın tartım ile son tartım arası
            $base = null; foreach ($ws as $x) if ($x['at'] <= $from) $base = $x;
            $base ??= $ws[0];
            if ($last['at'] > $base['at']) {
                $span = self::diffDays($base['at'], $last['at']);
                $g['periodGain'] += ($last['kg'] - $base['kg']) * min(1, $period / max(1, $span));
            }
            $sale = (float)($hs['saleWeight'][$an['species']] ?? 600);
            $g['animals'][] = ['id' => $id, 'tag' => $an['tag'] ?: $an['name'], 'kg' => $last['kg'], 'at' => $last['at'], 'adg' => $adg !== null ? round($adg, 3) : null,
                'ready' => $adg && $adg > 0 ? ($last['kg'] >= $sale ? $today : self::addDays($today, (int)ceil(($sale - $last['kg']) / $adg))) : null];
            unset($g);
        }
        $feed = [];
        foreach ($this->lv->all("SELECT t.farm_id, t.grp, SUM(t.kg_dm) dm, SUM(t.kg_asfed) asfed, SUM(t.cost) cost, COUNT(*) days, AVG(t.head) head FROM lv_feed t JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=t.partner_id AND f.id=t.farm_id
            WHERE t.partner_id=? AND t.day>?$w GROUP BY t.farm_id, t.grp", [$p, $from, ...$args]) as $r) $feed[$r['farm_id'].'|'.($r['grp'] ?: 'Grupsuz')] = $r;
        $out = [];
        foreach ($groups as $k => $g) {
            $f = $feed[$k] ?? null;
            $adg = self::avg($g['adg'], 3);
            $avgW = self::avg($g['weights']);
            $gain = round($g['periodGain'], 1);
            $dm = $f ? (float)$f['dm'] : null; $cost = $f ? (float)$f['cost'] : null;
            $sale = (float)($hs['saleWeight'][$g['species']] ?? 600);
            usort($g['animals'], static fn($x, $y) => ($y['adg'] ?? -9) <=> ($x['adg'] ?? -9));
            $out[] = ['farm' => $g['farm'], 'farmId' => $g['farmId'], 'grp' => $g['grp'], 'species' => $g['species'], 'head' => $g['head'], 'avgWeight' => $avgW, 'adg' => $adg, 'gain' => $gain,
                'dmPerHead' => $f && $f['head'] > 0 ? round($dm / max(1, (int)$f['days']) / (float)$f['head'], 1) : null, 'fcr' => $dm && $gain > 0 ? round($dm / $gain, 2) : null, 'costPerKg' => $cost && $gain > 0 ? round($cost / $gain, 2) : null,
                'feedDays' => $f ? (int)$f['days'] : 0, 'saleWeight' => $sale, 'readyDate' => $adg && $adg > 0 && $avgW !== null ? ($avgW >= $sale ? $today : self::addDays($today, (int)ceil(($sale - $avgW) / $adg))) : null,
                'slow' => array_values(array_filter($g['animals'], static fn($x) => $x['adg'] !== null && $adg !== null && $x['adg'] < $adg * 0.7)), 'animals' => array_slice($g['animals'], 0, 200)];
        }
        usort($out, static fn($x, $y) => [$x['farm'], $x['grp']] <=> [$y['farm'], $y['grp']]);
        return ['groups' => $out, 'period' => $period, 'assumptions' => 'Yem dönüşüm oranı = dönemdeki toplam kuru madde ÷ grubun dönem içindeki canlı ağırlık artışı. Kazanç, dönem başına en yakın tartımdan son tartıma kadar hesaplanır. Satış tarihi tahmini ortalama GCAA ile doğrusal varsayımdır.'];
    }

    /* ------------------------------------------------------------ küçükbaş */

    private function smallrum(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today(); $yearAgo = self::addDays($today, -365);
        $herd = $this->herd($p, $w, $args, ['koyun', 'keci'], ['famacha', 'fec', 'ram', 'insemination', 'calving', 'shearing', 'bcs'], self::addDays($today, -400));
        $fam = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0]; $treat = []; $fec = []; $joined = 0; $lambed = 0; $lambs = 0; $alive = 0; $fleece = []; $bcs = [];
        foreach ($herd as $id => $an) {
            $lf = null; $j = false; $l = false; $lb = 0; $la = 0; $lastBcs = null;
            foreach ($an['ev'] as $e) {
                $d = self::data($e['data']); $day = substr($e['at'], 0, 10);
                if ($e['kind'] === 'famacha' && $day >= self::addDays($today, -60)) $lf = ['score' => (int)$e['num'], 'at' => $day, 'treated' => !empty($d['treated'])];
                if ($e['kind'] === 'fec') { $g = ($d['group'] ?? '') !== '' ? $d['group'] : $an['farm'].' · '.($an['grp'] ?: 'Sürü'); $fec[$g][] = ['at' => $day, 'epg' => (float)$e['num'], 'stage' => $d['stage'] ?? 'pre', 'product' => $d['product'] ?? '', 'species' => $an['species']]; }
                if (in_array($e['kind'], ['ram', 'insemination'], true) && $day >= $yearAgo) $j = true;
                if ($e['kind'] === 'calving' && $day >= $yearAgo) { $l = true; $lb += count($d['calves'] ?? []); $la += (int)($d['alive'] ?? 0); }
                if ($e['kind'] === 'shearing' && $day >= $yearAgo && $e['num'] !== null) $fleece[] = (float)$e['num'];
                if ($e['kind'] === 'bcs') $lastBcs = (float)$e['num'];
            }
            if ($an['status'] !== 'aktif') continue;
            if ($lf) { $fam[max(1, min(5, $lf['score']))]++; if ($lf['score'] >= 4 || ($lf['score'] === 3 && $lastBcs !== null && $lastBcs < 2)) $treat[] = ['id' => $id, 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'score' => $lf['score'], 'at' => $lf['at'], 'treated' => $lf['treated'], 'species' => $an['species']]; }
            if ($an['sex'] === 'D') { if ($j || $l) $joined++; if ($l) { $lambed++; $lambs += $lb; $alive += $la; } }
            if ($lastBcs !== null) $bcs[] = $lastBcs;
        }
        $fecrt = [];
        foreach ($fec as $g => $list) {
            $pre = array_values(array_filter($list, static fn($x) => $x['stage'] === 'pre'));
            $post = array_values(array_filter($list, static fn($x) => $x['stage'] === 'post'));
            if (!$pre) continue;
            $lastPre = max(array_column($pre, 'at'));
            $post = array_values(array_filter($post, static fn($x) => $x['at'] > $lastPre && self::diffDays($lastPre, $x['at']) >= 7 && self::diffDays($lastPre, $x['at']) <= 21));
            $pm = self::avg(array_column($pre, 'epg'), 0); $qm = self::avg(array_column($post, 'epg'), 0);
            $red = $post && $pm > 0 ? round((1 - $qm / $pm) * 100, 1) : null;
            $fecrt[] = ['group' => $g, 'product' => $post[0]['product'] ?? ($pre[0]['product'] ?? ''), 'preN' => count($pre), 'postN' => count($post), 'preMean' => $pm, 'postMean' => $qm, 'reduction' => $red,
                'verdict' => $red === null ? 'bekliyor' : ($red >= 95 ? 'etkili' : ($red >= 90 ? 'supheli' : 'direnc'))];
        }
        usort($treat, static fn($x, $y) => $y['score'] <=> $x['score']);
        $scored = array_sum($fam);
        return ['famacha' => ['dist' => $fam, 'scored' => $scored, 'anemicPct' => self::pct($fam[4] + $fam[5], $scored), 'treatPct' => self::pct(count($treat), $scored), 'treat' => $treat],
            'fecrt' => $fecrt, 'lambing' => ['joined' => $joined, 'lambed' => $lambed, 'lambs' => $lambs, 'alive' => $alive, 'fertility' => self::pct($lambed, $joined), 'rate' => self::pct($lambs, $joined), 'prolificacy' => $lambed ? round($lambs / $lambed, 2) : null, 'survival' => self::pct($alive, $lambs)],
            'fleece' => ['n' => count($fleece), 'avg' => self::avg($fleece, 2)], 'bcs' => ['avg' => self::avg($bcs, 2), 'low' => count(array_filter($bcs, static fn($x) => $x < 2)), 'n' => count($bcs)],
            'assumptions' => 'Hedefli seçici tedavi: FAMACHA 4–5 (veya 3 ve BCS <2). FECRT: grup ön sayım ortalaması ile ilaçtan 7–21 gün sonraki sayım ortalaması; azalma ≥%95 etkili, %90–95 şüpheli, <%90 direnç kuşkusu (doğrulama önerilir).'];
    }

    /* ------------------------------------------------------------ antimikrobiyal kullanım */

    public static function amClass(string $text, string $atc = ''): ?array
    {
        $t = self::norm($text);
        foreach (self::AM as [$re, $cls, $cat]) if (preg_match($re, $t)) return ['class' => $cls, 'cat' => $cat];
        $atc = strtoupper($atc);
        if ($atc !== '' && preg_match('/\AQ(J01|J51|G01A|A07A|D06A|S01A)/', $atc)) return ['class' => 'Diğer antibakteriyel', 'cat' => 'D'];
        return null;
    }

    private function amu(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today();
        $from = Livestock::day((object)$q, 'from', false) ?? self::addDays($today, -365);
        $to = Livestock::day((object)$q, 'to', false) ?? $today;
        if ($from > $to) [$from, $to] = [$to, $from];
        $rows = $this->lv->all("SELECT d.animal_id,d.product_name,d.route,d.at,d.catalog_id,d.case_id,a.species,f.id fid,f.name farm FROM lv_admin d JOIN lv_animal a ON a.partner_id=d.partner_id AND a.id=d.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=d.partner_id AND f.id=d.farm_id
            WHERE d.partner_id=? AND d.voided=0 AND d.skipped=0 AND d.at BETWEEN ? AND ?$w", [$p, $from.' 00:00:00', $to.' 23:59:59', ...$args]);
        $cat = [];
        $ids = array_values(array_unique(array_filter(array_column($rows, 'catalog_id'))));
        if ($ids) { try { foreach (array_chunk($ids, 500) as $c) foreach ($this->lv->all('SELECT id,atc,actives FROM vet_drug WHERE id IN ('.self::in($c).')', $c) as $r) $cat[$r['id']] = $r; } catch (\PDOException) {} }
        $days = []; $byClass = []; $byFarm = []; $byRoute = ['sistemik' => 0, 'meme' => 0, 'uterus' => 0, 'diger' => 0]; $byProduct = []; $monthly = [];
        foreach ($rows as $r) {
            $c = $cat[$r['catalog_id']] ?? null;
            $am = self::amClass($r['product_name'].' '.($c['actives'] ?? ''), (string)($c['atc'] ?? ''));
            if (!$am) continue;
            $key = $r['animal_id'].'|'.substr($r['at'], 0, 10).'|'.$am['class'];
            if (isset($days[$key])) continue;
            $days[$key] = true;
            $byClass[$am['class']] ??= ['class' => $am['class'], 'cat' => $am['cat'], 'n' => 0];
            $byClass[$am['class']]['n']++;
            $byFarm[$r['fid']] ??= ['farm' => $r['farm'], 'n' => 0, 'critical' => 0];
            $byFarm[$r['fid']]['n']++; if ($am['cat'] === 'B') $byFarm[$r['fid']]['critical']++;
            $rt = self::norm($r['route'].' '.$r['product_name']);
            $route = preg_match('/intramam|meme|imm|kuru dönem|kuru donem/u', $rt) ? 'meme' : (preg_match('/uter|intraut/u', $rt) ? 'uterus' : (preg_match('/\b(im|iv|sc|po|oral|ağız|agiz)\b/u', $rt) ? 'sistemik' : 'diger'));
            $byRoute[$route]++;
            $byProduct[$r['product_name']] = ($byProduct[$r['product_name']] ?? 0) + 1;
            $monthly[substr($r['at'], 0, 7)] = ($monthly[substr($r['at'], 0, 7)] ?? 0) + 1;
        }
        $total = count($days);
        $critical = array_sum(array_map(static fn($x) => $x['cat'] === 'B' ? $x['n'] : 0, $byClass));
        $animals = (int)$this->lv->one("SELECT COUNT(*) n FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.status='aktif'$w", [$p, ...$args])['n'];
        $span = max(1, self::diffDays($from, $to) + 1);
        $ti = $animals ? round($total / ($animals * $span) * 1000, 2) : null;
        usort($byClass, static fn($x, $y) => $y['n'] <=> $x['n']);
        $farms = array_values($byFarm);
        foreach ($farms as &$f) $f['criticalPct'] = self::pct($f['critical'], $f['n']);
        unset($f);
        usort($farms, static fn($x, $y) => $y['n'] <=> $x['n']);
        arsort($byProduct); ksort($monthly);
        return ['from' => $from, 'to' => $to, 'treatmentDays' => $total, 'animals' => $animals, 'ti1000' => $ti, 'criticalDays' => $critical, 'criticalPct' => self::pct($critical, $total),
            'classes' => $byClass, 'routes' => $byRoute, 'farms' => $farms, 'products' => array_slice(array_map(static fn($k, $v) => ['name' => $k, 'n' => $v], array_keys($byProduct), $byProduct), 0, 15),
            'monthly' => array_map(static fn($k, $v) => ['month' => $k, 'n' => $v], array_keys($monthly), $monthly),
            'assumptions' => 'Birim: hayvan-gün (aynı hayvana aynı gün aynı sınıftan uygulama bir kez sayılır). Tedavi yoğunluğu = 1000 hayvan-gün başına antimikrobiyal hayvan-gün. Kategoriler Avrupa İlaç Ajansı AMEG sınıflamasına göredir: B kısıtlı (florokinolon, 3./4. kuşak sefalosporin, polimiksin), C dikkatli, D ihtiyatlı. mg/PCU hesabı için doz miktarı (mg) gerekir; bu karne uygulama günü esaslıdır.'];
    }

    /* ------------------------------------------------------------ biyogüvenlik ve aşı */

    private function biosec(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today(); $hs = $this->herdSettings($p);
        $animals = $this->lv->all("SELECT a.id,a.tag,a.name,a.species,a.sex,a.birth,a.source,a.arrived,f.name farm FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.status='aktif' AND f.archived=0$w LIMIT 20000", [$p, ...$args]);
        $last = [];
        $vax = array_values(array_filter(self::VACCINES, static fn($v) => in_array($v['id'], $hs['vaccines'], true)));
        $match = static function (string $name) use ($vax): array {
            $n = ' '.self::norm($name).' '; $hit = [];
            foreach ($vax as $v) foreach (explode(',', $v['keys']) as $k) if ($k !== '' && str_contains($n, $k)) { $hit[] = $v['id']; break; }
            return $hit;
        };
        if ($animals) {
            foreach ($this->lv->all("SELECT e.animal_id, e.at, e.data FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind='vaccine' AND e.voided=0 AND e.at>=?$w", [$p, self::addDays($today, -1200).' 00:00:00', ...$args]) as $e)
                foreach ($match((string)(self::data($e['data'])['product'] ?? '')) as $vid) $last[$e['animal_id']][$vid] = max($last[$e['animal_id']][$vid] ?? '', substr($e['at'], 0, 10));
            foreach ($this->lv->all("SELECT d.animal_id, d.at, d.product_name FROM lv_admin d JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=d.partner_id AND f.id=d.farm_id WHERE d.partner_id=? AND d.voided=0 AND d.skipped=0 AND d.at>=?$w", [$p, self::addDays($today, -1200).' 00:00:00', ...$args]) as $e)
                foreach ($match($e['product_name']) as $vid) $last[$e['animal_id']][$vid] = max($last[$e['animal_id']][$vid] ?? '', substr($e['at'], 0, 10));
        }
        $cov = [];
        foreach ($vax as $v) {
            $elig = 0; $ok = 0; $missing = [];
            foreach ($animals as $an) {
                if (!in_array($an['species'], $v['species'], true)) continue;
                if (!empty($v['sex']) && $an['sex'] !== $v['sex']) continue;
                if ($an['birth'] && self::months($an['birth'], $today) < $v['minAge']) continue;
                $elig++;
                $l = $last[$an['id']][$v['id']] ?? null;
                $valid = $l && ($v['months'] === 0 || $l >= self::addDays($today, -(int)round($v['months'] * 30.4375)));
                if ($valid) $ok++; elseif (count($missing) < 80) $missing[] = ['id' => $an['id'], 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'last' => $l];
            }
            $cov[] = ['id' => $v['id'], 'name' => $v['name'], 'months' => $v['months'], 'eligible' => $elig, 'covered' => $ok, 'pct' => self::pct($ok, $elig), 'missing' => $missing];
        }
        $qd = (int)$hs['quarantineDays']; $quar = [];
        foreach ($animals as $an) if ($an['source'] === 'satinalma' && $an['arrived'] && $an['arrived'] >= self::addDays($today, -$qd)) $quar[] = ['id' => $an['id'], 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'arrived' => $an['arrived'], 'ends' => self::addDays($an['arrived'], $qd), 'left' => self::diffDays($today, self::addDays($an['arrived'], $qd))];
        $visitors = $this->lv->all("SELECT v.*, f.name farm FROM lv_visitor v JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=v.partner_id AND f.id=v.farm_id WHERE v.partner_id=? AND v.at>=?$w ORDER BY v.at DESC LIMIT 200", [$p, self::addDays($today, -60).' 00:00:00', ...$args]);
        foreach ($visitors as &$v) { $v['risk'] = ($v['other_farm_h'] !== null && (int)$v['other_farm_h'] < 48) || !(int)$v['disinfected'] || !(int)$v['boots']; }
        unset($v);
        $cluster = $this->lv->all("SELECT f.name farm, c.sys, COUNT(*) n FROM lv_case c JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.opened>=?$w GROUP BY f.name, c.sys HAVING n>=3 ORDER BY n DESC", [$p, self::addDays($today, -14).' 00:00:00', ...$args]);
        foreach ($cluster as &$c) $c['sysLabel'] = Livestock::SYSTEMS[$c['sys']] ?? $c['sys'];
        unset($c);
        $score = 100;
        // Aşı kapsamı: izlenen aşıların %90 hedefinden ortalama açığı en çok 50 puan düşürür (tek bir eksik aşı puanı sıfırlamasın).
        $gaps = array_map(static fn($c) => max(0, 90 - $c['pct']), array_filter($cov, static fn($c) => $c['pct'] !== null));
        if ($gaps) $score -= (int)round(array_sum($gaps) / count($gaps) / 90 * 50);
        $score -= min(15, count(array_filter($visitors, static fn($v) => $v['risk'])) * 2);
        $score -= min(15, count($cluster) * 5);
        return ['coverage' => $cov, 'quarantine' => $quar, 'quarantineDays' => $qd, 'visitors' => $visitors, 'clusters' => $cluster, 'score' => max(0, $score),
            'assumptions' => 'Aşı kapsamı, aşı olay kaydı veya uygulama kaydındaki ürün adından eşleştirilir (ör. "şap", "LSD"). Tekrar aralığı Ayarlar\'dan değişir; resmi aşılama takvimi il müdürlüğü programına göre doğrulanmalıdır.'];
    }

    /* ------------------------------------------------------------ genetik */

    private function genetics(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today();
        $set = $this->lv->settings($p);
        $herd = $this->herd($p, $w, $args, ['sigir', 'manda', 'koyun', 'keci'], ['calving', 'insemination', 'ram', 'pregcheck', 'abort'], self::addDays($today, -760));
        $bulls = [];
        foreach ($herd as $id => $an) {
            if ($an['sex'] !== 'D') continue;
            $r = self::repro($an, (int)($set[$an['species']]['gestation'] ?? 283));
            foreach ($r['ins'] as $x) {
                $k = self::norm($x['bull']);
                if ($k === '') continue;
                $bulls[$k] ??= ['bull' => $x['bull'], 'n' => 0, 'known' => 0, 'preg' => 0, 'species' => $an['species'], 'last' => ''];
                $bulls[$k]['n']++; $bulls[$k]['last'] = max($bulls[$k]['last'], $x['at']);
                if ($x['outcome'] !== 'bilinmiyor') { $bulls[$k]['known']++; if ($x['outcome'] === 'gebe') $bulls[$k]['preg']++; }
            }
        }
        $list = array_values($bulls);
        foreach ($list as &$b) $b['cr'] = self::pct($b['preg'], $b['known']);
        unset($b);
        usort($list, static fn($x, $y) => $y['n'] <=> $x['n']);
        $avgCr = self::pct(array_sum(array_column($list, 'preg')), array_sum(array_column($list, 'known')));
        // Soy bilgisi eksikliği
        $active = array_filter($herd, static fn($x) => $x['status'] === 'aktif');
        $noSire = count(array_filter($active, static fn($x) => trim((string)$x['sire']) === ''));
        $noDam = count(array_filter($active, static fn($x) => !$x['dam_id'] && $x['source'] === 'dogum'));
        return ['bulls' => $list, 'avgCr' => $avgCr, 'pedigree' => ['animals' => count($active), 'noSire' => $noSire, 'noDam' => $noDam, 'sirePct' => self::pct(count($active) - $noSire, count($active))],
            'assumptions' => 'Boğa gebe bırakma oranı yalnız sonucu bilinen tohumlamalardan hesaplanır; 20\'den az tohumlamada yorumlanırken dikkatli olun.'];
    }

    /** Akrabalık kontrolü: seçilen boğa, dişinin babası, ana tarafı dedesi veya büyük dedesiyse uyarı verir (yaklaşık akrabalık katsayısı). */
    private function mating(string $p, array $a, string $id, string $bull): array
    {
        $an = $this->lv->animal($p, $a, $id);
        $b = self::norm($bull);
        if ($b === '') throw new RuntimeException('Boğa / koç adını veya kodunu yazın.', 422);
        $chain = [['rel' => 'Babası', 'sire' => $an['sire'], 'f' => 25.0]];
        $dam = $an['dam_id'] ? $this->lv->one('SELECT id,sire,dam_id,tag FROM lv_animal WHERE partner_id=? AND id=?', [$p, $an['dam_id']]) : null;
        if ($dam) {
            $chain[] = ['rel' => 'Annesinin babası (ana tarafı dede)', 'sire' => $dam['sire'], 'f' => 12.5];
            $gd = $dam['dam_id'] ? $this->lv->one('SELECT sire FROM lv_animal WHERE partner_id=? AND id=?', [$p, $dam['dam_id']]) : null;
            if ($gd) $chain[] = ['rel' => 'Büyükannesinin babası', 'sire' => $gd['sire'], 'f' => 6.25];
        }
        $warn = [];
        foreach ($chain as $c) if (trim((string)$c['sire']) !== '' && self::norm($c['sire']) === $b) $warn[] = ['relation' => $c['rel'], 'inbreeding' => $c['f']];
        // Boğa sürüde kayıtlıysa: aynı babadan (üvey kardeş) kontrolü
        $own = $this->lv->one("SELECT sire FROM lv_animal WHERE partner_id=? AND sex='E' AND (LOWER(tag)=? OR LOWER(name)=?) LIMIT 1", [$p, $b, $b]);
        if ($own && trim((string)$own['sire']) !== '' && self::norm($own['sire']) === self::norm((string)$an['sire'])) $warn[] = ['relation' => 'Baba bir kardeş (aynı babadan)', 'inbreeding' => 12.5];
        $known = count(array_filter($chain, static fn($c) => trim((string)$c['sire']) !== ''));
        return ['animal' => $an['tag'] ?: $an['name'], 'bull' => $bull, 'warnings' => $warn, 'ok' => !$warn, 'checked' => $known,
            'note' => $known < 2 ? 'Soy kaydı eksik: yalnız '.$known.' kuşak kontrol edilebildi.' : 'Üç kuşak kontrol edildi.'];
    }

    /* ------------------------------------------------------------ ekonomi */

    private function economy(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today(); $yearAgo = self::addDays($today, -365);
        $hs = $this->herdSettings($p); $c = $hs['costs']; $tg = $hs['targets'];
        $set = $this->lv->settings($p);
        $herd = $this->herd($p, $w, $args, ['sigir', 'manda', 'koyun', 'keci'], ['mastitis', 'hoof', 'fresh', 'calving', 'abort', 'insemination', 'pregcheck', 'exit', 'milk'], self::addDays($today, -760));
        $n = ['mastitis' => 0, 'lameness' => 0, 'metritis' => 0, 'ketosis' => 0, 'da' => 0, 'rp' => 0, 'milkFever' => 0, 'abort' => 0, 'calfDeath' => 0];
        $openDays = 0; $discard = 0.0; $milkL = 0.0;
        foreach ($herd as $id => $an) {
            $lameMonths = [];
            foreach ($an['ev'] as $e) {
                $day = substr($e['at'], 0, 10);
                if ($day < $yearAgo) continue;
                $d = self::data($e['data']);
                switch ($e['kind']) {
                    case 'mastitis': if (!empty($d['clinical'])) $n['mastitis']++; break;
                    case 'hoof': if (((float)$e['num']) >= 3 || array_filter($d['feet'] ?? [], static fn($f) => ($f['lesion'] ?? '') !== '')) $lameMonths[substr($day, 0, 7)] = true; break;
                    case 'fresh': if (($d['discharge'] ?? 0) >= 2) $n['metritis']++; if (!empty($d['ketosis']) || ($d['bhb'] ?? 0) >= 1.2) $n['ketosis']++; if (!empty($d['da'])) $n['da']++; if (!empty($d['rp'])) $n['rp']++; if (!empty($d['milkFever'])) $n['milkFever']++; break;
                    case 'calving': if (!empty($d['retained'])) $n['rp']++; foreach ($d['calves'] ?? [] as $cv) if (empty($cv['alive'])) $n['calfDeath']++; break;
                    case 'abort': $n['abort']++; break;
                    case 'milk': $milkL += (float)$e['num']; if (!empty($d['discard'])) $discard += (float)$e['num']; break;
                }
            }
            $n['lameness'] += count($lameMonths);
            if ($an['sex'] === 'D' && in_array($an['species'], ['sigir', 'manda'], true)) {
                $r = self::repro($an, (int)($set[$an['species']]['gestation'] ?? 283));
                foreach ($r['ins'] as $x) if ($x['outcome'] === 'gebe' && $x['calving'] && ($x['conception'] ?? $x['at']) >= $yearAgo) $openDays += max(0, self::diffDays($x['calving'], $x['conception'] ?? $x['at']) - (int)$tg['daysOpen']);
                if ($an['status'] === 'aktif' && $r['calvings'] && !self::pregnantOn($r, $today)) { $dim = self::diffDays(end($r['calvings'])['at'], $today); $openDays += max(0, $dim - (int)$tg['daysOpen']); }
            }
            if ($an['status'] === 'oldu' && $an['birth'] && $an['status_at'] && substr($an['status_at'], 0, 10) >= $yearAgo && self::diffDays($an['birth'], substr($an['status_at'], 0, 10)) <= 90) $n['calfDeath']++;
        }
        $labels = ['mastitis' => 'Klinik mastitis', 'lameness' => 'Topallık (hayvan-ay)', 'metritis' => 'Metritis', 'ketosis' => 'Ketozis', 'da' => 'Abomazum deplasmanı', 'rp' => 'Son atılmaması', 'milkFever' => 'Süt humması', 'abort' => 'Abort', 'calfDeath' => 'Yavru ölümü'];
        $lines = [];
        foreach ($n as $k => $v) $lines[] = ['key' => $k, 'label' => $labels[$k], 'n' => $v, 'unit' => (float)$c[$k], 'total' => round($v * (float)$c[$k])];
        $lines[] = ['key' => 'dayOpen', 'label' => 'Hedefi aşan boş gün', 'n' => $openDays, 'unit' => (float)$c['dayOpen'], 'total' => round($openDays * (float)$c['dayOpen'])];
        $lines[] = ['key' => 'discard', 'label' => 'İmha / ayrı sağılan süt (L)', 'n' => round($discard), 'unit' => $hs['milkPrice'], 'total' => round($discard * $hs['milkPrice'])];
        usort($lines, static fn($x, $y) => $y['total'] <=> $x['total']);
        $total = array_sum(array_column($lines, 'total'));
        $cows = count(array_filter($herd, static fn($x) => $x['status'] === 'aktif' && $x['sex'] === 'D' && (int)$x['lactation'] > 0));
        $feed = $this->lv->one("SELECT SUM(t.cost) cost FROM lv_feed t JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=t.partner_id AND f.id=t.farm_id WHERE t.partner_id=? AND t.day>=?$w", [$p, $yearAgo, ...$args]);
        return ['lines' => $lines, 'total' => $total, 'perCow' => $cows ? round($total / $cows) : null, 'cows' => $cows, 'milkLiters' => round($milkL), 'milkRevenue' => round($milkL * $hs['milkPrice']), 'feedCost' => $feed['cost'] !== null ? round((float)$feed['cost']) : null,
            'milkPrice' => $hs['milkPrice'], 'assumptions' => 'Son 12 ay. Birim maliyetler (tedavi, süt kaybı, iş gücü, ayıklama riski) Ayarlar\'dan işletmeye göre değiştirilebilir tahminlerdir; muhasebe kaydı değildir.'];
    }

    /* ------------------------------------------------------------ resmi uyum */

    public static function tagValid(string $species, ?string $tag): bool
    {
        $t = strtoupper(str_replace([' ', '-', '.'], '', (string)$tag));
        if ($t === '') return false;
        return in_array($species, ['sigir', 'manda'], true) ? (bool)preg_match('/\ATR\d{12}\z/', $t) : (bool)preg_match('/\ATR\d{9,12}\z/', $t);
    }

    private function compliance(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->scope($p, $a, $branch, $q);
        $today = self::today(); $now = Livestock::now(); $hs = $this->herdSettings($p);
        $animals = $this->lv->all("SELECT a.id,a.tag,a.name,a.species,a.sex,a.birth,a.breed,a.dam_id,a.sire,a.source,a.arrived,a.grp,f.id fid,f.name farm,f.reg_no FROM lv_animal a JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id WHERE a.partner_id=? AND a.status='aktif' AND f.archived=0$w ORDER BY f.name,a.tag LIMIT 20000", [$p, ...$args]);
        $wd = [];
        foreach ($this->lv->all("SELECT DISTINCT d.animal_id FROM lv_admin d JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=d.partner_id AND f.id=d.farm_id WHERE d.partner_id=? AND d.voided=0 AND d.skipped=0 AND (d.milk_h IS NULL OR d.meat_h IS NULL OR d.milk_until>? OR d.meat_until>?)$w", [$p, $now, $now, ...$args]) as $r) $wd[$r['animal_id']] = $this->lv->withdrawal($p, $r['animal_id'], $now);
        $acute = array_column($this->lv->all("SELECT DISTINCT c.animal_id FROM lv_case c JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.status<>'kapandi' AND c.triage='acil'$w", [$p, ...$args]), 'animal_id', 'animal_id');
        $sap = [];
        foreach ($this->lv->all("SELECT e.animal_id, MAX(e.at) at FROM lv_event e JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.kind='vaccine' AND e.voided=0 AND (LOWER(e.data) LIKE '%şap%' OR LOWER(e.data) LIKE '%fmd%')$w GROUP BY e.animal_id", [$p, ...$args]) as $r) $sap[$r['animal_id']] = substr($r['at'], 0, 10);
        foreach ($this->lv->all("SELECT d.animal_id, MAX(d.at) at FROM lv_admin d JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=d.partner_id AND f.id=d.farm_id WHERE d.partner_id=? AND d.voided=0 AND d.skipped=0 AND (LOWER(d.product_name) LIKE '%şap%' OR LOWER(d.product_name) LIKE '%fmd%')$w GROUP BY d.animal_id", [$p, ...$args]) as $r) $sap[$r['animal_id']] = max($sap[$r['animal_id']] ?? '', substr($r['at'], 0, 10));
        $badTags = []; $eligible = 0; $blocked = [];
        foreach ($animals as $an) {
            $why = [];
            if (!self::tagValid($an['species'], $an['tag'])) { $why[] = $an['tag'] ? 'Küpe biçimi geçersiz' : 'Küpe yok'; if (count($badTags) < 300) $badTags[] = ['id' => $an['id'], 'tag' => $an['tag'], 'name' => $an['name'], 'farm' => $an['farm'], 'species' => $an['species']]; }
            if (isset($wd[$an['id']]) && $wd[$an['id']]['meat']['active']) $why[] = 'Et arınması sürüyor'.($wd[$an['id']]['meat']['until'] ? ' ('.self::tr($wd[$an['id']]['meat']['until']).')' : '');
            if (isset($acute[$an['id']])) $why[] = 'Açık acil vaka';
            if ($an['source'] === 'satinalma' && $an['arrived'] && $an['arrived'] > self::addDays($today, -(int)$hs['quarantineDays'])) $why[] = 'Karantinada';
            $s = $sap[$an['id']] ?? null;
            if (!$s || $s < self::addDays($today, -183)) $why[] = 'Şap aşısı son 6 ayda yok';
            elseif ($s > self::addDays($today, -15)) $why[] = 'Şap aşısından bu yana 15 gün geçmedi';
            if ($why) { if (count($blocked) < 500) $blocked[] = ['id' => $an['id'], 'tag' => $an['tag'] ?: $an['name'], 'farm' => $an['farm'], 'why' => $why]; } else $eligible++;
        }
        $year = (int)($q['year'] ?? date('Y'));
        if ($year < 2015 || $year > 2100) $year = (int)date('Y');
        $support = [];
        if (!empty($q['support'])) {
            foreach ($this->lv->all("SELECT e.kind,e.at,e.data,a.tag,a.species,a.breed,a.birth,a.id aid,f.name farm,f.reg_no FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=a.partner_id AND f.id=a.farm_id
                WHERE e.partner_id=? AND e.voided=0 AND e.kind IN ('insemination','calving') AND e.at BETWEEN ? AND ?$w ORDER BY f.name,e.at LIMIT 20000", [$p, $year.'-01-01 00:00:00', $year.'-12-31 23:59:59', ...$args]) as $e) {
                $d = self::data($e['data']);
                $calfTags = [];
                if ($e['kind'] === 'calving') foreach ($d['calves'] ?? [] as $c) if (!empty($c['id'])) { $t = $this->lv->one('SELECT tag,sex FROM lv_animal WHERE partner_id=? AND id=?', [$p, $c['id']]); if ($t) $calfTags[] = ($t['tag'] ?: '?').' ('.$t['sex'].')'; }
                $support[] = ['farm' => $e['farm'], 'regNo' => $e['reg_no'], 'kind' => $e['kind'] === 'insemination' ? 'Tohumlama' : 'Doğum', 'date' => substr($e['at'], 0, 10), 'tag' => $e['tag'], 'species' => Livestock::SPECIES[$e['species']] ?? $e['species'], 'breed' => $e['breed'],
                    'bull' => $d['bull'] ?? '', 'straw' => $d['straw'] ?? '', 'method' => $d['method'] ?? '', 'tech' => $d['tech'] ?? '', 'calves' => implode(', ', $calfTags), 'alive' => $e['kind'] === 'calving' ? (int)($d['alive'] ?? 0) : null];
            }
        }
        $farmsNoReg = $this->lv->all("SELECT f.id,f.name FROM lv_farm f WHERE f.partner_id=? AND f.archived=0 AND f.reg_no=''$w", [$p, ...$args]);
        return ['animals' => count($animals), 'badTags' => $badTags, 'badTagCount' => count(array_filter($animals, static fn($x) => !self::tagValid($x['species'], $x['tag']))), 'eligible' => $eligible, 'blocked' => $blocked, 'blockedCount' => count($animals) - $eligible,
            'farmsNoReg' => $farmsNoReg, 'year' => $year, 'support' => $support,
            'assumptions' => 'Küpe: sığır ve manda TR + 12 hane; koyun-keçi TR ile başlayan 9–12 hane. Sevk kontrolü bilgilendirme amaçlıdır; veteriner sağlık raporu ve TÜRKVET/KKKS kayıtları resmi sistemde düzenlenir. Destek listesi, il/ilçe müdürlüğüne verilecek başvurulara hazırlık içindir.'];
    }

    /* ------------------------------------------------------------ çok işletme */

    private function portfolio(string $p, array $a, ?string $branch, array $q): array
    {
        [$w, $args] = $this->lv->branchSql($branch);
        $today = self::today(); $now = Livestock::now();
        $farms = $this->lv->all("SELECT f.id,f.name,f.kind,f.lat,f.lng,f.address,f.phone,f.owner_name,
            (SELECT COUNT(*) FROM lv_animal a WHERE a.partner_id=f.partner_id AND a.farm_id=f.id AND a.status='aktif') animals,
            (SELECT COUNT(*) FROM lv_case c WHERE c.partner_id=f.partner_id AND c.farm_id=f.id AND c.status<>'kapandi') open_cases,
            (SELECT COUNT(*) FROM lv_case c WHERE c.partner_id=f.partner_id AND c.farm_id=f.id AND c.status<>'kapandi' AND c.triage='acil') acute,
            (SELECT COUNT(DISTINCT d.animal_id) FROM lv_admin d WHERE d.partner_id=f.partner_id AND d.farm_id=f.id AND d.voided=0 AND d.skipped=0 AND (d.milk_until>? OR d.meat_until>? OR d.milk_h IS NULL OR d.meat_h IS NULL)) wd,
            (SELECT MAX(v.day) FROM lv_visit v WHERE v.partner_id=f.partner_id AND v.farm_id=f.id AND v.status='tamam') last_visit,
            (SELECT t.scc FROM lv_tank t WHERE t.partner_id=f.partner_id AND t.farm_id=f.id AND t.scc IS NOT NULL ORDER BY t.day DESC LIMIT 1) tank_scc,
            (SELECT COUNT(*) FROM lv_farmer_msg m WHERE m.partner_id=f.partner_id AND m.farm_id=f.id AND m.seen=0) msgs,
            (SELECT COUNT(*) FROM lv_case c WHERE c.partner_id=f.partner_id AND c.farm_id=f.id AND c.opened>=?) cases30
            FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w ORDER BY f.name LIMIT 500", [$now, $now, self::addDays($today, -30).' 00:00:00', $p, ...$args]);
        $wl = $this->worklist($p, $a, $branch, ['days' => 0]);
        $late = []; $due = [];
        foreach ($wl['items'] as $x) { $due[$x['farmId']] = ($due[$x['farmId']] ?? 0) + 1; if ($x['due'] < $today) $late[$x['farmId']] = ($late[$x['farmId']] ?? 0) + 1; }
        $visits = array_column($this->lv->all("SELECT v.farm_id, v.tm, v.status, v.id FROM lv_visit v JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=v.partner_id AND f.id=v.farm_id WHERE v.partner_id=? AND v.day=?$w", [$p, $today, ...$args]), null, 'farm_id');
        foreach ($farms as &$f) {
            $since = $f['last_visit'] ? self::diffDays($f['last_visit'], $today) : null;
            $score = (int)$f['acute'] * 5 + (int)$f['open_cases'] + min(10, (int)($late[$f['id']] ?? 0)) + (int)$f['msgs'] * 2 + ($since === null || $since > 30 ? 3 : 0) + ($f['tank_scc'] !== null ? ((int)$f['tank_scc'] > 400000 ? 3 : ((int)$f['tank_scc'] > 250000 ? 1 : 0)) : 0);
            $f += ['due' => $due[$f['id']] ?? 0, 'late' => $late[$f['id']] ?? 0, 'sinceVisit' => $since, 'score' => $score, 'level' => $score >= 10 ? 'yuksek' : ($score >= 4 ? 'orta' : 'dusuk'), 'visitToday' => $visits[$f['id']] ?? null, 'kindLabel' => Livestock::FARM_KINDS[$f['kind']] ?? $f['kind']];
            foreach (['animals', 'open_cases', 'acute', 'wd', 'msgs', 'cases30'] as $k) $f[$k] = (int)$f[$k];
            $f['tank_scc'] = $f['tank_scc'] !== null ? (int)$f['tank_scc'] : null;
        }
        unset($f);
        usort($farms, static fn($x, $y) => $y['score'] <=> $x['score']);
        // Bugünkü rota: planlı ziyaretler + yüksek riskli ve 30 gündür görülmeyen işletmeler; konumu olanlar en yakın komşu sırasıyla.
        $stops = array_values(array_filter($farms, static fn($f) => $f['visitToday'] || ($f['level'] === 'yuksek')));
        $geo = array_values(array_filter($stops, static fn($f) => $f['lat'] !== null && $f['lng'] !== null));
        $nogeo = array_values(array_filter($stops, static fn($f) => $f['lat'] === null || $f['lng'] === null));
        $route = [];
        if ($geo) {
            usort($geo, static fn($x, $y) => strcmp((string)($x['visitToday']['tm'] ?? '99'), (string)($y['visitToday']['tm'] ?? '99')));
            $cur = array_shift($geo); $route[] = $cur; $km = 0.0;
            while ($geo) {
                $best = 0; $bd = INF;
                foreach ($geo as $i => $g) { $d = self::km((float)$cur['lat'], (float)$cur['lng'], (float)$g['lat'], (float)$g['lng']); if ($d < $bd) { $bd = $d; $best = $i; } }
                $km += $bd; $cur = $geo[$best]; $route[] = $cur; array_splice($geo, $best, 1);
            }
        }
        $route = array_merge($route, $nogeo);
        $pts = array_values(array_filter($route, static fn($f) => $f['lat'] !== null));
        $maps = count($pts) >= 1 ? 'https://www.google.com/maps/dir/'.implode('/', array_map(static fn($f) => $f['lat'].','.$f['lng'], array_slice($pts, 0, 10))) : null;
        return ['farms' => $farms, 'route' => array_map(static fn($f) => ['id' => $f['id'], 'name' => $f['name'], 'level' => $f['level'], 'tm' => $f['visitToday']['tm'] ?? '', 'address' => $f['address'], 'phone' => $f['phone'], 'due' => $f['due'], 'geo' => $f['lat'] !== null], $route),
            'routeKm' => isset($km) ? round($km, 1) : null, 'mapsUrl' => $maps, 'totals' => ['farms' => count($farms), 'high' => count(array_filter($farms, static fn($f) => $f['level'] === 'yuksek')), 'due' => array_sum($due), 'late' => array_sum($late)]];
    }

    private static function km(float $a1, float $o1, float $a2, float $o2): float
    {
        $r = 6371.0; $dA = deg2rad($a2 - $a1); $dO = deg2rad($o2 - $o1);
        $h = sin($dA / 2) ** 2 + cos(deg2rad($a1)) * cos(deg2rad($a2)) * sin($dO / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($h)));
    }

    /* ------------------------------------------------------------ ziyaret raporu */

    private function visitReport(string $p, array $a, string $farmId, string $day): array
    {
        $farm = $this->lv->farm($p, $a, $farmId);
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day)) $day = self::today();
        $from = $day.' 00:00:00'; $to = $day.' 23:59:59';
        $events = $this->lv->all("SELECT e.kind,e.at,e.num,e.data,a.tag,a.name FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id WHERE e.partner_id=? AND e.farm_id=? AND e.voided=0 AND e.at BETWEEN ? AND ? AND e.kind<>'exit' ORDER BY e.at", [$p, $farm['id'], $from, $to]);
        $admins = $this->lv->all("SELECT d.product_name,d.dose,d.route,d.at,d.milk_until,d.meat_until,d.milk_h,d.meat_h,a.tag,a.name FROM lv_admin d JOIN lv_animal a ON a.partner_id=d.partner_id AND a.id=d.animal_id WHERE d.partner_id=? AND d.farm_id=? AND d.voided=0 AND d.skipped=0 AND d.at BETWEEN ? AND ? ORDER BY d.at", [$p, $farm['id'], $from, $to]);
        $cases = $this->lv->all("SELECT c.opened,c.complaint,c.dx_pre,c.dx_final,c.status,c.triage,a.tag,a.name FROM lv_case c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id WHERE c.partner_id=? AND c.farm_id=? AND (c.opened BETWEEN ? AND ? OR c.updated_at BETWEEN ? AND ?)", [$p, $farm['id'], $from, $to, $from, $to]);
        $visit = $this->lv->one('SELECT * FROM lv_visit WHERE partner_id=? AND farm_id=? AND day=? ORDER BY updated_at DESC LIMIT 1', [$p, $farm['id'], $day]);
        $counts = [];
        foreach ($events as &$e) { $e['data'] = self::data($e['data']); $counts[$e['kind']] = ($counts[$e['kind']] ?? 0) + 1; }
        unset($e);
        $preg = array_filter($events, static fn($e) => $e['kind'] === 'pregcheck');
        $wl = $this->worklist($p, $a, null, ['farm' => $farm['id'], 'days' => 14]);
        $kpi = $this->kpi($p, $a, null, ['farm' => $farm['id']]);
        return ['farm' => ['name' => $farm['name'], 'owner' => $farm['owner_name'], 'regNo' => $farm['reg_no'], 'address' => $farm['address'], 'phone' => $farm['phone']], 'day' => $day, 'visit' => $visit,
            'events' => $events, 'counts' => $counts, 'admins' => $admins, 'cases' => $cases,
            'preg' => ['checked' => count($preg), 'pregnant' => count(array_filter($preg, static fn($e) => ($e['data']['result'] ?? '') === 'gebe')), 'open' => count(array_filter($preg, static fn($e) => ($e['data']['result'] ?? '') === 'bos'))],
            'next' => array_slice(array_values(array_filter($wl['items'], static fn($x) => $x['due'] > $day)), 0, 40), 'kpi' => ['pr' => $kpi['metrics']['pr'], 'cr' => $kpi['metrics']['cr'], 'daysOpen' => $kpi['metrics']['daysOpen']], 'vet' => Livestock::who($a)];
    }

    /* ------------------------------------------------------------ kayıtlar */

    private function feedSave(string $p, array $a, object $b): array
    {
        $farm = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $day = Livestock::day($b, 'day', true, 'Gün');
        if ($day > self::addDays(self::today(), 1)) throw new RuntimeException('Gün ileri bir tarih olamaz.', 422);
        $grp = Livestock::str($b, 'group', 80);
        $vals = [(int)(Livestock::num($b, 'head', 0, 100000, 'Hayvan sayısı') ?? 0), Livestock::num($b, 'kgAsfed', 0, 1000000, 'Verilen yem'), Livestock::num($b, 'kgDm', 0, 1000000, 'Kuru madde'), Livestock::num($b, 'cost', 0, 100000000, 'Yem maliyeti'), Livestock::str($b, 'note', 200)];
        if ($vals[2] === null && $vals[1] !== null) $vals[2] = round($vals[1] * ((Livestock::num($b, 'dmPct', 10, 100, 'Kuru madde %') ?? 50) / 100), 1);
        $this->db->prepare('INSERT INTO lv_feed(partner_id,id,farm_id,grp,day,head,kg_asfed,kg_dm,cost,note,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE head=VALUES(head),kg_asfed=VALUES(kg_asfed),kg_dm=VALUES(kg_dm),cost=VALUES(cost),note=VALUES(note),author=VALUES(author)')
            ->execute([$p, bin2hex(random_bytes(12)), $farm['id'], $grp, $day, ...$vals, Livestock::who($a), Livestock::now()]);
        $this->lv->audit($p, $a, 'herd.feed', $farm['id'], $grp.' '.$day);
        return ['ok' => true];
    }

    private function visitorSave(string $p, array $a, object $b): array
    {
        $farm = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $id = bin2hex(random_bytes(12));
        $h = Livestock::num($b, 'otherFarmHours', 0, 100000, 'Başka işletme teması');
        $this->db->prepare('INSERT INTO lv_visitor(partner_id,id,farm_id,at,name,company,purpose,other_farm_h,disinfected,boots,vehicle,author,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$p, $id, $farm['id'], Livestock::when($b, 'at', true, 'Tarih'), Livestock::str($b, 'name', 120, true, 'Ziyaretçi'), Livestock::str($b, 'company', 120), Livestock::str($b, 'purpose', 200),
                $h === null ? null : (int)$h, !empty($b->disinfected) ? 1 : 0, !empty($b->boots) ? 1 : 0, mb_strtoupper(Livestock::str($b, 'vehicle', 20)), Livestock::who($a), Livestock::now()]);
        return ['id' => $id];
    }

    private function settingsSave(string $p, array $a, object $b): array
    {
        if (!in_array($a['role'] ?? '', ['dealer', 'branch'], true)) throw new RuntimeException('Bu ayarları yalnız yönetici değiştirir.', 403);
        $cur = $this->herdSettings($p);
        $in = $b->settings ?? null;
        if (!is_object($in)) throw new RuntimeException('Ayarlar geçersiz.', 422);
        $lims = ['targets' => [0, 1000], 'costs' => [0, 10000000], 'matureWeight' => [10, 1500], 'saleWeight' => [10, 1500]];
        foreach ($lims as $k => [$lo, $hi]) if (isset($in->$k) && is_object($in->$k)) foreach ($cur[$k] as $kk => $_) if (isset($in->$k->$kk) && $in->$k->$kk !== '') {
            $v = $in->$k->$kk;
            if (!is_numeric($v) || (float)$v < $lo || (float)$v > $hi) throw new RuntimeException('Ayar değeri geçersiz: '.$kk, 422);
            $cur[$k][$kk] = (float)$v;
        }
        if (isset($in->milkPrice)) { if (!is_numeric($in->milkPrice) || $in->milkPrice < 0 || $in->milkPrice > 10000) throw new RuntimeException('Süt fiyatı geçersiz.', 422); $cur['milkPrice'] = (float)$in->milkPrice; }
        if (isset($in->quarantineDays)) { $v = (int)$in->quarantineDays; if ($v < 0 || $v > 120) throw new RuntimeException('Karantina süresi 0–120 gün olmalıdır.', 422); $cur['quarantineDays'] = $v; }
        if (isset($in->vaccines) && is_array($in->vaccines)) $cur['vaccines'] = array_values(array_intersect(array_column(self::VACCINES, 'id'), array_map('strval', $in->vaccines)));
        $this->lv->patchSettings($p, static fn(array $keep) => ['herd' => $cur] + $keep);
        $this->lv->audit($p, $a, 'herd.settings', '', 'sürü hedefleri');
        return ['settings' => $cur];
    }

    /* ------------------------------------------------------------ üretici paneli */

    private function shares(string $p, array $a, string $farm): array
    {
        $f = $this->lv->farm($p, $a, $farm);
        return ['shares' => $this->lv->all('SELECT id,expires,revoked,views,last_view,created_at,author FROM lv_share WHERE partner_id=? AND farm_id=? ORDER BY created_at DESC LIMIT 20', [$p, $f['id']]),
            'messages' => $this->lv->all('SELECT * FROM lv_farmer_msg WHERE partner_id=? AND farm_id=? ORDER BY created_at DESC LIMIT 50', [$p, $f['id']])];
    }

    private function messages(string $p, ?string $branch): array
    {
        [$w, $args] = $this->lv->branchSql($branch);
        return ['messages' => $this->lv->all("SELECT m.*, f.name farm FROM lv_farmer_msg m JOIN lv_farm f FORCE INDEX(PRIMARY) ON f.partner_id=m.partner_id AND f.id=m.farm_id WHERE m.partner_id=?$w ORDER BY m.seen, m.created_at DESC LIMIT 100", [$p, ...$args])];
    }

    /** Salt okunur üretici bağlantısı: belirteç yalnız bir kez gösterilir, veritabanında özeti saklanır. */
    private function shareCreate(string $p, array $a, object $b): array
    {
        $f = $this->lv->farm($p, $a, (string)($b->farm ?? ''));
        $days = (int)(Livestock::num($b, 'days', 1, 366, 'Geçerlilik') ?? 90);
        $active = (int)$this->lv->one('SELECT COUNT(*) n FROM lv_share WHERE partner_id=? AND farm_id=? AND revoked=0 AND expires>=?', [$p, $f['id'], self::today()])['n'];
        if ($active >= 5) throw new RuntimeException('Bu işletme için en fazla 5 etkin bağlantı olabilir; eskisini kapatın.', 409);
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $id = bin2hex(random_bytes(12));
        $this->db->prepare('INSERT INTO lv_share(partner_id,id,farm_id,token_hash,expires,author,created_at) VALUES (?,?,?,?,?,?,?)')->execute([$p, $id, $f['id'], hash('sha256', $token), self::addDays(self::today(), $days), Livestock::who($a), Livestock::now()]);
        $this->lv->audit($p, $a, 'herd.share', $f['id'], $days.' gün');
        return ['id' => $id, 'token' => $token, 'path' => '/uretici#'.$token, 'expires' => self::addDays(self::today(), $days)];
    }

    private function shareRevoke(string $p, array $a, object $b): array
    {
        $s = $this->lv->one('SELECT farm_id FROM lv_share WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$s) throw new RuntimeException('Bağlantı bulunamadı.', 404);
        $this->lv->farm($p, $a, $s['farm_id']);
        $this->db->prepare('UPDATE lv_share SET revoked=1 WHERE partner_id=? AND id=?')->execute([$p, (string)$b->id]);
        $this->lv->audit($p, $a, 'herd.share.revoke', (string)$b->id);
        return ['ok' => true];
    }

    private function msgSeen(string $p, array $a, object $b): array
    {
        $m = $this->lv->one('SELECT farm_id FROM lv_farmer_msg WHERE partner_id=? AND id=?', [$p, (string)($b->id ?? '')]);
        if (!$m) throw new RuntimeException('Mesaj bulunamadı.', 404);
        $this->lv->farm($p, $a, $m['farm_id']);
        $this->db->prepare('UPDATE lv_farmer_msg SET seen=1 WHERE partner_id=? AND id=?')->execute([$p, (string)$b->id]);
        return ['ok' => true];
    }

    private function shareRow(string $token): array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{24,64}\z/', $token)) throw new RuntimeException('Bağlantı geçersiz.', 404);
        $s = $this->lv->one('SELECT * FROM lv_share WHERE token_hash=?', [hash('sha256', $token)]);
        if (!$s || (int)$s['revoked'] || $s['expires'] < self::today()) throw new RuntimeException('Bağlantının süresi dolmuş veya kapatılmış. Veteriner hekiminizden yeni bağlantı isteyin.', 410);
        return $s;
    }

    /** Herkese açık (oturumsuz) üretici paneli: yalnız işletmenin tank/kesim kısıtları, yaklaşan işler ve son ziyaret özetleri. */
    public function panel(string $token): array
    {
        $this->lv->ensure(); $this->ensure();
        $s = $this->shareRow($token);
        $p = $s['partner_id'];
        $farm = $this->lv->one('SELECT id,name,owner_name,kind,branch FROM lv_farm WHERE partner_id=? AND id=? AND archived=0', [$p, $s['farm_id']]);
        if (!$farm) throw new RuntimeException('İşletme bulunamadı.', 404);
        $this->db->prepare('UPDATE lv_share SET views=views+1,last_view=? WHERE partner_id=? AND id=?')->execute([Livestock::now(), $p, $s['id']]);
        $now = Livestock::now(); $today = self::today();
        $a = ['partner_id' => $p, 'role' => 'dealer', 'branch_id' => $farm['branch'], 'name' => 'Üretici paneli'];
        $wd = [];
        $wdRows = $this->lv->all("SELECT DISTINCT d.animal_id FROM lv_admin d WHERE d.partner_id=? AND d.farm_id=? AND d.voided=0 AND d.skipped=0 AND (d.milk_h IS NULL OR d.meat_h IS NULL OR d.milk_until>? OR d.meat_until>?)", [$p, $farm['id'], $now, $now]);
        $wdAll = $this->lv->withdrawalMany($p, array_column($wdRows, 'animal_id'), $now);
        foreach ($wdRows as $r) {
            $w = $wdAll[$r['animal_id']];
            if (!$w['milk']['active'] && !$w['meat']['active']) continue;
            $an = $this->lv->one('SELECT tag,name FROM lv_animal WHERE partner_id=? AND id=?', [$p, $r['animal_id']]);
            $wd[] = ['tag' => $an['tag'] ?: $an['name'], 'milk' => $w['milk']['active'] ? ($w['milk']['until'] ? substr($w['milk']['until'], 0, 16) : 'bilinmiyor') : null, 'meat' => $w['meat']['active'] ? ($w['meat']['until'] ? substr($w['meat']['until'], 0, 16) : 'bilinmiyor') : null];
        }
        $wl = $this->worklist($p, $a, null, ['farm' => $farm['id'], 'days' => 7]);
        $tasks = array_values(array_map(static fn($x) => ['due' => $x['due'], 'tag' => $x['tag'], 'title' => $x['title']], array_filter($wl['items'], static fn($x) => in_array($x['type'], ['calving', 'dryoff', 'protocol', 'dose', 'sync', 'heat', 'fresh'], true))));
        $counts = $this->lv->all("SELECT species, COUNT(*) n FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' GROUP BY species", [$p, $farm['id']]);
        $visits = $this->lv->all("SELECT day,vet,purpose,summary FROM lv_visit WHERE partner_id=? AND farm_id=? AND status='tamam' ORDER BY day DESC LIMIT 3", [$p, $farm['id']]);
        $next = $this->lv->one("SELECT day,tm FROM lv_visit WHERE partner_id=? AND farm_id=? AND status IN ('planli','yolda') AND day>=? ORDER BY day,tm LIMIT 1", [$p, $farm['id'], $today]);
        $tank = $this->lv->all('SELECT day,SUM(liters) liters,MAX(scc) scc FROM lv_tank WHERE partner_id=? AND farm_id=? AND day>=? GROUP BY day ORDER BY day', [$p, $farm['id'], self::addDays($today, -30)]);
        return ['farm' => ['name' => $farm['name'], 'owner' => $farm['owner_name'], 'kind' => Livestock::FARM_KINDS[$farm['kind']] ?? $farm['kind']], 'withdrawals' => $wd, 'tasks' => array_slice($tasks, 0, 60),
            'animals' => array_map(static fn($r) => ['species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'n' => (int)$r['n']], $counts), 'visits' => $visits, 'nextVisit' => $next, 'tank' => $tank,
            'expires' => $s['expires'], 'generated' => $now];
    }

    public function panelMessage(string $token, object $b): array
    {
        $this->lv->ensure(); $this->ensure();
        $s = $this->shareRow($token);
        $text = Livestock::str($b, 'text', 1000, true, 'Mesaj');
        $n = (int)$this->lv->one('SELECT COUNT(*) n FROM lv_farmer_msg WHERE partner_id=? AND share_id=? AND created_at>=?', [$s['partner_id'], $s['id'], self::today().' 00:00:00'])['n'];
        if ($n >= 20) throw new RuntimeException('Bugün için mesaj sınırına ulaşıldı. Acil durumda veteriner hekiminizi arayın.', 429);
        $id = bin2hex(random_bytes(12));
        $this->db->prepare('INSERT INTO lv_farmer_msg(partner_id,id,farm_id,share_id,tag,name,text,urgent,created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$s['partner_id'], $id, $s['farm_id'], $s['id'], Livestock::str($b, 'tag', 40), Livestock::str($b, 'name', 80), $text, !empty($b->urgent) ? 1 : 0, Livestock::now()]);
        return ['ok' => true];
    }

    /* ------------------------------------------------------------ temizlik */

    /**
     * Demo (deneme) hesabındaki örnek sürüye Sürü Zekâsı örnekleri: taze inek, protokol, SHS testleri, FAMACHA/EPG,
     * kolostrum, yem, ziyaretçi ve üretici bildirimi. Tamamı kurgusaldır; örnek işletmelerle birlikte silinir.
     * @param callable $P işlem gönderici, $at/$d tarih üreticileri, $k tekil işlem anahtarı
     */
    public function seedDemo(string $p, string $f1, string $f2, array $cows, array $sheep, callable $P, callable $at, callable $d, callable $k): void
    {
        // Taze inek: doğuma yakın gebe ineklerden biri yeni doğurmuş olsun; ilk kontrolde hafif ketozis bulgusu.
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $cows[8], 'kind' => 'calving', 'at' => $at('-5 days 04:40'), 'ease' => 2, 'calves' => [['sex' => 'D', 'weight' => 39, 'group' => 'Buzağı']]]);
        $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $cows[8], 'kind' => 'fresh', 'at' => $at('-2 days 08:00'), 'temp' => 39.6, 'bhb' => 1.4, 'appetite' => 'azalmis', 'discharge' => 1, 'rumen' => 3, 'bcs' => 3.25, 'notes' => 'Örnek kontrol']);
        foreach ($this->lv->all('SELECT id FROM lv_animal WHERE partner_id=? AND farm_id=? AND species IN (\'sigir\',\'manda\') AND dam_id IS NOT NULL ORDER BY birth DESC LIMIT 8', [$p, $f1]) as $i => $c)
            $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c['id'], 'kind' => 'colostrum', 'at' => $at('-'.(4 + $i * 12).' days 07:00'), 'liters' => 4, 'hours' => [1.5, 3, 1, 5, 2, 7, 1.5, 2][$i] ?? 2, 'brix' => [24, 21, 26, 19, 23, 22, 25, 20][$i] ?? 22, 'serumTp' => [6.2, 5.4, 6.8, 4.9, 5.9, 5.1, 6.4, 5.6][$i] ?? 5.5, 'navel' => true, 'method' => 'biberon']);
        // Bireysel süt kontrolü (somatik hücre): iki test, biri yeni enfeksiyon, biri kronik.
        $scc = [[90, 120], [140, 610], [380, 420], [70, 95], [110, 180], [260, 90], [60, 80], [150, 330]];
        foreach (array_slice($cows, 0, 8) as $i => $c) foreach ([[38, 0], [8, 1]] as [$ago, $j])
            $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'milk', 'at' => $at("-$ago days 06:30"), 'liters' => 22 + $i, 'scc' => $scc[$i][$j] * 1000, 'fat' => 3.8, 'protein' => 3.2, 'source' => 'manuel', 'session' => 'gun', 'discard' => in_array($i, [2, 5], true)]);
        // Tırnak skorları (lokomosyon).
        foreach ([[0, 1], [1, 2], [3, 1], [4, 2], [6, 4], [7, 1]] as [$i, $sc]) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $cows[$i], 'kind' => 'hoof', 'at' => $at('-'.(6 + $i).' days 10:00'), 'score' => $sc,
            'feet' => $sc >= 3 ? ['SO' => ['claw' => 'ic', 'lesion' => 'Dijital dermatit', 'zone' => '10', 'treatment' => 'Topikal + bandaj']] : new \stdClass(), 'recheck' => $sc >= 3 ? $d('+4 days') : null]);
        // Senkronizasyon protokolü: tohumlanmamış iki inek Ovsynch'e alındı.
        $P(['op' => 'herd.enroll', 'protocol' => 'ovsynch', 'start' => $d('-7 days'), 'animals' => [$cows[0], $cows[3]], 'opKey' => $k()]);
        // Koyun-keçi: FAMACHA ve dışkıda yumurta sayımı (ilaç öncesi/sonrası).
        foreach ([1, 2, 4, 3, 2, 5, 2, 3] as $i => $sc) if (isset($sheep[$i])) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $sheep[$i], 'kind' => 'famacha', 'at' => $at('-6 days 10:00'), 'score' => $sc, 'treated' => $sc >= 4]);
        foreach ([[0, 1200, 60], [1, 900, 0], [2, 1500, 40], [3, 800, 20], [4, 1100, 0]] as [$i, $pre, $post]) {
            $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $sheep[$i], 'kind' => 'fec', 'at' => $at('-20 days 09:00'), 'epg' => $pre, 'stage' => 'pre', 'group' => 'Koyun-1', 'product' => 'Antelmintik (örnek)']);
            $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $sheep[$i], 'kind' => 'fec', 'at' => $at('-6 days 09:00'), 'epg' => $post, 'stage' => 'post', 'group' => 'Koyun-1', 'product' => 'Antelmintik (örnek)']);
        }
        foreach (array_slice($sheep, 0, 4) as $i => $s) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $s, 'kind' => 'shearing', 'at' => $at('-40 days 09:00'), 'kg' => 3.2 + $i * 0.3]);
        // Aşı kayıtları (biyogüvenlik / aşı kapsamı ekranı için): sağmal ineklerde şap ve LSD, koyunlarda çiçek.
        foreach (array_slice($cows, 0, 10) as $i => $c) {
            $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'vaccine', 'at' => $at('-'.(40 + $i).' days 09:00'), 'product' => 'Şap aşısı (örnek)']);
            if ($i < 7) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $c, 'kind' => 'vaccine', 'at' => $at('-'.(70 + $i).' days 09:00'), 'product' => 'LSD (nodüler ekzantem) aşısı (örnek)']);
        }
        foreach (array_slice($sheep, 0, 9) as $s) $P(['op' => 'event.add', 'opKey' => $k(), 'animal' => $s, 'kind' => 'vaccine', 'at' => $at('-50 days 10:00'), 'product' => 'Koyun-keçi çiçek aşısı (örnek)']);
        // Besi grubu yem kaydı (30 gün) ve ziyaretçi defteri.
        for ($i = 29; $i >= 0; $i--) $P(['op' => 'herd.feed.save', 'farm' => $f1, 'group' => 'Besi', 'day' => $d("-$i days"), 'head' => 1, 'kgAsfed' => 22, 'dmPct' => 48, 'cost' => 165]);
        $P(['op' => 'herd.visitor.save', 'farm' => $f1, 'at' => $at('-3 days 11:00'), 'name' => 'Örnek yem temsilcisi', 'company' => 'Örnek yem (kurgusal)', 'purpose' => 'Rasyon görüşmesi', 'otherFarmHours' => 6, 'disinfected' => false, 'boots' => true]);
        $P(['op' => 'herd.visitor.save', 'farm' => $f1, 'at' => $at('-9 days 15:00'), 'name' => 'Örnek süt toplayıcı', 'company' => 'Örnek mandıra (kurgusal)', 'purpose' => 'Süt alımı', 'otherFarmHours' => 72, 'disinfected' => true, 'boots' => true]);
        // Üretici paneli: paylaşım bağlantısı ve yetiştiriciden gelen örnek bildirim.
        $sh = $P(['op' => 'herd.share.create', 'farm' => $f1, 'days' => 30]);
        if (!empty($sh['token'])) $this->panelMessage($sh['token'], (object)['tag' => 'TR990000000105', 'name' => 'Örnek Yetiştirici', 'text' => 'Menekşe bu sabah yemini yarım yedi, sütü biraz düştü (örnek bildirim).', 'urgent' => false]);
    }

    public static function clearFarms(PDO $db, string $p, array $farms): void
    {
        if (!$farms) return;
        $in = self::in($farms);
        // Tablo henüz yoksa atlanır (CREATE TABLE açık işlemi kapatacağı için burada şema kurulmaz).
        foreach (['lv_protocol_run', 'lv_feed', 'lv_visitor', 'lv_share', 'lv_farmer_msg'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=? AND farm_id IN ($in)")->execute([$p, ...$farms]); } catch (\PDOException) {} }
    }

    public static function purge(PDO $db, string $p): void
    {
        foreach (['lv_protocol', 'lv_protocol_run', 'lv_feed', 'lv_visitor', 'lv_share', 'lv_farmer_msg'] as $t) { try { $db->prepare("DELETE FROM $t WHERE partner_id=?")->execute([$p]); } catch (\PDOException) {} }
    }
}
