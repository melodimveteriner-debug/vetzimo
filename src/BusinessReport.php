<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * İşletme analizi (veri havuzu): seçilen dönemde ciro, KDV, satılan malın maliyeti, brüt/net kâr, gider, nakit akışı,
 * alacak yaşlandırması, ürün/hizmet/müşteri/personel sıralamaları, tür ve ödeme yöntemi dağılımı, stok değeri ve
 * önceki eşit dönemle karşılaştırma. Hesap sunucuda, arşivdeki (soğuk) kayıtlar dahil tüm satırlar üzerinden yapılır;
 * tarayıcıya yalnız özet gider. Satırlar tek tek okunur ve hemen işlenir (büyük kliniklerde bellek sınırlı kalır).
 *
 * Tutarlar kuruş (int). Maliyet: ürünün stok partilerindeki ağırlıklı alış fiyatı, yoksa son alış faturası birim
 * fiyatı; hizmetlerin maliyeti 0. Genel indirim satış kalemlerine oranla dağıtılır. "Borç silme" kasaya girmez.
 *
 * TAHSİLAT ESASI: ciro, maliyet ve kâr satışın parası alındığı gün (ve alınan oranda) yazılır. Hiç ödenmeyen satış
 * ciroda/kârda görünmez, yalnız açık alacakta durur; borç silinirse hiç kâra girmez. Personel sıralaması da bu kurala uyar.
 */
final class BusinessReport
{
    private const WRITE_OFF = 'Borç silme';
    private const LIMIT = 100;

    public function __construct(private readonly PDO $db) {}

    public static function allowed(array $actor): bool
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true)) return false;
        $modules = ClinicAccess::modules($actor);
        $reports = $modules->reports ?? ($actor['role'] === 'dealer' ? 'write' : 'none');
        if (!in_array($reports, ['read', 'write'], true)) return false;
        return ClinicAccess::allowed($actor, 'sales') && ClinicAccess::action($actor, 'overviewSales');
    }

    /** @param ?string $branch dealer için şube kimliği; '' = tüm şubeler. Şube/personel kendi şubesiyle sınırlıdır. */
    /**
     * İşletme analizi. Şube süzgecinde satış cirosu, kârı ve satış tahsilatları (kasa girişi) satışı yapan tek şubeli personelin
     * BUGÜNKÜ şubesine yazılır (CF1, moneySite); stok, gider, tedarikçi ödemesi, klinik kayıtlar ve fiziksel kasa çekmecesi
     * (CashBoxes gün sonu sayımı) işlemin yapıldığı şubede kalır. Personel bölümü de kişinin bugünkü şubesine göre kurulur:
     * şubesi değişen personelin tüm satışları ve cirosu yeni şubesinde görünür, eski şubeden anında çıkar.
     */
    /**
     * Yıl Özeti: ciro yetkisi olan kullanıcıya tam analiz; olmayana (tüm paketler, personel) yalnız klinik sayılar döner.
     * Kısıtlı yanıt beyaz listeyle kurulur: ciro, kâr, tahsilat, borç, gider ve tutar alanlarının hiçbiri gönderilmez.
     * Şube kapsamı her iki yolda da aynıdır (personel kendi şubesi, bayi yöneticisi tüm şubeler).
     */
    public function yearSummary(array $actor, string $from, string $to, ?string $branch): array
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true)) throw new RuntimeException('Yıl Özeti için klinik hesabı gerekir.', 403);
        if (self::allowed($actor)) return $this->build($actor, $from, $to, $branch) + ['limited' => false];
        $r = $this->physical($actor, $from, $to, $branch, false);
        $k = is_array($r['kpi'] ?? null) ? $r['kpi'] : [];
        $pick = static fn(array $row, array $keys): array => array_intersect_key($row, array_flip($keys));
        $pt = is_array($r['patients'] ?? null) ? $r['patients'] : [];
        return [
            'limited' => true,
            'kpi' => $pick($k, ['exams', 'customers', 'newCustomers', 'returningCustomers', 'appointments']),
            'patients' => $pick($pt, ['active', 'new', 'registered', 'exams', 'treatments', 'breeds', 'care']) + [
                'species' => array_map(static fn($x) => $pick((array)$x, ['name', 'active', 'new', 'exams', 'care']), $pt['species'] ?? [])],
            'timeline' => array_map(static fn($x) => ['key' => (string)($x['key'] ?? ''), 'count' => (int)($x['count'] ?? 0)], $r['timeline'] ?? []),
            'weekday' => array_map(static fn($x) => ['name' => (string)($x['name'] ?? ''), 'count' => (int)($x['count'] ?? 0)], $r['weekday'] ?? []),
            'services' => ['byRevenue' => array_map(static fn($x) => ['name' => (string)($x['name'] ?? ''), 'count' => (int)($x['count'] ?? 0)], array_slice($r['services']['byQty'] ?? [], 0, 5))],
            'products' => ['byQty' => array_map(static fn($x) => ['name' => (string)($x['name'] ?? ''), 'qty' => (float)($x['qty'] ?? 0)], array_slice($r['products']['byQty'] ?? [], 0, 5))],
            'staff' => array_map(static fn($x) => ['name' => (string)($x['name'] ?? ''), 'exams' => (int)($x['exams'] ?? 0), 'appointments' => (int)($x['appointments'] ?? 0)], array_slice($r['staff'] ?? [], 0, 50)),
        ];
    }

    public function build(array $actor, string $from, string $to, ?string $branch): array
    {
        $result = $this->physical($actor, $from, $to, $branch);
        if (!isset($result['staff']) || (($actor['role'] ?? '') === 'dealer' && ($branch === null || $branch === ''))) return $result;
        return $this->personal($actor, $from, $to, $result);
    }

    /** Personel bölümünü kişinin güncel şube(ler)ine göre yeniden kurar (tüm şubelerin raporundan; önbellekli). */
    private function personal(array $actor, string $from, string $to, array $result): array
    {
        $here = array_flip(array_map('strval', $result['branches'] ?? []));
        if (!$here) return $result;
        $q = $this->db->prepare("SELECT account_id, name, branch_id FROM identity_membership WHERE partner_id=? AND status='active' AND role IN ('branch','staff') AND name<>'' ORDER BY id");
        $q->execute([(string)$actor['partner_id']]);
        $home = []; $byAcc = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $k = mb_strtolower(trim((string)$m['name']), 'UTF-8');
            if ($k !== '') $home[$k][(string)$m['branch_id']] = true;
            $byAcc[(string)$m['account_id']][(string)$m['branch_id']] = true;
        }
        // Profildeki görünen ad ile girilmiş satışlar da aynı kişinin şubesine gider.
        try {
            $p = $this->db->prepare("SELECT account_id, display_name FROM staff_profile WHERE partner_id=? AND display_name<>''");
            $p->execute([(string)$actor['partner_id']]);
            foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = mb_strtolower(trim((string)$r['display_name']), 'UTF-8');
                if ($k !== '' && !isset($home[$k]) && isset($byAcc[(string)$r['account_id']])) $home[$k] = $byAcc[(string)$r['account_id']];
            }
        } catch (\PDOException) {}
        if (!$home) return $result;
        $system = ['partner_id' => (string)$actor['partner_id'], 'role' => 'dealer', 'branch_id' => '', 'modules' => '{}', 'membership_id' => '', 'account_id' => '', 'name' => ''];
        $full = $this->physical($system, $from, $to, null);
        $key = static fn($n): string => mb_strtolower(trim((string)$n), 'UTF-8');
        $rows = [];
        // Şubesi bilinmeyen adlar (eski kayıt adları, bayi yöneticisi) fiziksel şubede kalır.
        foreach ($result['staff'] ?? [] as $s) if (!isset($home[$key($s['name'] ?? '')])) $rows[] = $s;
        $mineAll = [];
        foreach ($full['staff'] ?? [] as $s) {
            $h = $home[$key($s['name'] ?? '')] ?? null;
            if ($h === null) continue;
            $inHere = array_intersect_key($h, $here);
            if (!$inHere) continue;
            $primary = (string)array_key_first($h);
            if (count($inHere) === count($h)) { $rows[] = $s; $mineAll[$key($s['name'])] = true; continue; }
            // Birden çok şubede çalışan kişi: kendi şubelerindeki satışlar o şubede; eski (artık çalışmadığı) şubelerdeki satışlar ana şubesinde.
            $r = $s; $r['revenue'] = 0; $r['profit'] = 0; $r['count'] = 0; $per = [];
            $bookKeys = ['sales', 'salesCount', 'serviceSales', 'productSales', 'collectedSales', 'openSales', 'salesProfit'];
            foreach ($bookKeys as $bk) $r[$bk] = 0;
            foreach ($s['branches'] ?? [] as $b) {
                $site = (string)($b['id'] ?? '');
                $take = isset($inHere[$site]) || (!isset($h[$site]) && isset($inHere[$primary]));
                if (!$take) continue;
                $r['revenue'] += (int)$b['revenue']; $r['profit'] += (int)$b['profit']; $r['count'] += (int)$b['count']; $per[] = $b;
                foreach ($bookKeys as $bk) $r[$bk] += (int)($b[$bk] ?? 0);
            }
            if ($r['revenue'] <= 0 && $r['count'] <= 0 && $r['salesCount'] <= 0 && !isset($inHere[$primary])) continue;
            $r['branches'] = $per; $r['avgTicket'] = $r['count'] ? intdiv($r['revenue'], $r['count']) : 0;
            if (isset($inHere[$primary])) $mineAll[$key($s['name'])] = true;
            $rows[] = $r;
        }
        usort($rows, static fn($a, $b) => $b['revenue'] <=> $a['revenue']);
        $result['staff'] = array_slice($rows, 0, 50);
        $pending = [];
        foreach ($result['staffPending'] ?? [] as $n => $v) if (!isset($home[$key($n)])) $pending[$n] = $v;
        foreach ($full['staffPending'] ?? [] as $n => $v) if (isset($mineAll[$key($n)])) $pending[$n] = $v;
        $result['staffPending'] = $pending;
        $result['staffByHome'] = true;
        return $result;
    }

    private function physical(array $actor, string $from, string $to, ?string $branch, bool $check = true): array
    {
        if ($check && !self::allowed($actor)) throw new RuntimeException('İşletme analizi için Raporlar ve "Ciro ve satış toplamları" yetkisi gerekir.', 403);
        foreach ([$from, $to] as $d) if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))) throw new RuntimeException('Tarih geçersiz.', 422);
        if ($from > $to) [$from, $to] = [$to, $from];
        $days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
        if ($days > 3700) throw new RuntimeException('En fazla 10 yıllık aralık seçilebilir.', 422);
        $prevTo = date('Y-m-d', strtotime($from) - 86400);
        $prevFrom = date('Y-m-d', strtotime($prevTo) - ($days - 1) * 86400);

        $workspace = 'partner:'.$actor['partner_id'];
        $branches = (new WorkspaceRepository($this->db))->branches($workspace);
        $allowedBranches = [];
        if ($actor['role'] === 'dealer') {
            foreach ($branches as $b) if (($b->status ?? '') !== 'Pasif' || $branch === $b->id) $allowedBranches[$b->id] = ($b->sharedWith ?? '') ?: $b->id;
            if ($branch !== null && $branch !== '') {
                if (!isset($allowedBranches[$branch])) throw new RuntimeException('Şube bulunamadı.', 404);
                $allowedBranches = [$branch => $allowedBranches[$branch]];
            }
        } else {
            $own = ClinicAccess::branch((object)['branches' => $branches], (string)$actor['branch_id']);
            if (!$own) throw new RuntimeException('Şube erişimi doğrulanamadı.', 403);
            $allowedBranches = [$own->id => ($own->sharedWith ?? '') ?: $own->id];
        }
        $dataBranches = array_flip(array_values($allowedBranches));
        $branchNames = []; foreach ($branches as $b) if (isset($b->id)) $branchNames[(string)$b->id] = (string)($b->name ?? '') ?: (string)$b->id;
        $allMode = $actor['role'] === 'dealer' && ($branch === null || $branch === '');
        $group = []; foreach ($branches as $b) if (isset($b->id)) $group[(string)$b->id] = (string)(($b->sharedWith ?? '') ?: $b->id);
        // Personelin şubesi: satış, muayene ve randevu, kaydı yapan personelin şubesine yazılır (yalnız tek şubede çalışan personel için).
        $staffSite = [];
        $sq = $this->db->prepare("SELECT name, branch_id FROM identity_membership WHERE partner_id=? AND status='active' AND role IN ('branch','staff') AND name<>''");
        $sq->execute([(string)$actor['partner_id']]);
        $seen = [];
        foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $m) { $k = mb_strtolower(trim((string)$m['name']), 'UTF-8'); $seen[$k][(string)$m['branch_id']] = true; }
        foreach ($seen as $k => $ids) if (count($ids) === 1 && isset($branchNames[array_key_first($ids)])) $staffSite[$k] = (string)array_key_first($ids);
        $q = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $q->execute([$workspace]);
        $set = $q->fetchColumn();
        $empty = ['period' => ['from' => $from, 'to' => $to, 'days' => $days, 'prevFrom' => $prevFrom, 'prevTo' => $prevTo]];
        if ($set === false) return $empty + self::blank();
        // Önbellek: aynı klinik + şube + aralık + gün, klinikte yeni kayıt olana kadar (en çok 10 dk) yeniden hesaplanmaz.
        // Aynı rapor eşzamanlı istenirse yalnız biri hesaplar; ağır hesaplar sunucu genelinde sınırlı sayıda yürür.
        $revision = (int)(new WorkspaceRepository($this->db))->revision($workspace);
        $key = sha1(json_encode(['v13-rapor-merkezi', $staffSite, $group, array_keys($allowedBranches), array_values($allowedBranches), $from, $to, date('Y-m-d')]));
        $cached = $this->cached((int)$set, $key, $revision);
        if ($cached !== null) return $cached;
        $lockName = 'vzrep-'.$set.'-'.substr($key, 0, 20);
        $lock = $this->db->prepare('SELECT GET_LOCK(?,25)'); $lock->execute([$lockName]);
        $slot = null;
        try {
            if (($cached = $this->cached((int)$set, $key, $revision)) !== null) return $cached;
            $slot = $this->slot();
            WorkspaceRepository::headroom(768);
            // Şubesi değişen personelin satışları başka veri şubesinde kalmış olabilir: bu şubeye bağlı personel varsa satış/tahsilat tüm veri şubelerinden okunur.
            $wideData = !$allMode && array_intersect($staffSite, array_keys($allowedBranches)) ? array_flip(array_values($group)) : [];
            $result = $empty + $this->compute($set, $from, $to, $prevFrom, $prevTo, $days, $allowedBranches, $dataBranches, $branchNames, $allMode, $staffSite, $group, $wideData);
            $this->store((int)$set, $key, $revision, $result);
            return $result;
        } finally {
            if ($slot !== null) $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$slot]);
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    /**
     * İşletme analizi · satış listesi: raporla aynı süzgeç (tarih aralığı, şube, satışın girildiği şube), en yeni en üstte, sayfalı.
     * Toplamlar raporun Ciro göstergesiyle aynı kurala göre hesaplanır (tutarı 0'dan büyük satışlar).
     */
    /**
     * Kaydın fiilen yapıldığı şube (tek kural, tüm raporlarda): 1) atBranch, 2) "site" (aynı veri grubundaki bir şubeyse),
     * 3) işaretsiz eski kayıtlarda yalnız tek şubede çalışan personelin şubesi (aynı veri grubundaysa), 4) veri şubesi.
     * Açık işaret (atBranch/site) personel eşlemesinden önce gelir; başka veri grubundaki şubeye asla yazılmaz.
     * @param array<string,string> $group şube → veri şubesi
     */
    public static function siteOf(array $r, array $group, array $staffSite = []): string
    {
        $data = (string)($r['branch'] ?? '');
        $same = static fn(string $id): bool => $id !== '' && ($group === [] ? true : ($group[$id] ?? null) === ($group[$data] ?? $data));
        $at = (string)($r['atBranch'] ?? '');
        if ($same($at)) return $at;
        $site = (string)($r['site'] ?? '');
        if ($same($site)) return $site;
        if ($at === '' && $site === '') {
            $who = mb_strtolower(trim((string)($r['clinician'] ?? '')), 'UTF-8');
            if ($who !== '' && isset($staffSite[$who]) && $same($staffSite[$who])) return $staffSite[$who];
        }
        return $data;
    }

    /**
     * Ciro/kasa şubesi (CF1): satışı yapan personel tek şubede çalışıyorsa satış ve tahsilatı kişinin BUGÜNKÜ şubesine yazılır
     * (personel başka şubeye geçirilince cirosu ve kasası da geçer; aynı bayinin şubeleri arasında). Diğer kayıtlar siteOf kuralıyla.
     * @param array<string,string> $staffSite küçük harfli ad → şube
     */
    public static function moneySite(array $r, array $group, array $staffSite = []): string
    {
        $who = mb_strtolower(trim((string)($r['clinician'] ?? '')), 'UTF-8');
        if ($who !== '' && isset($staffSite[$who]) && ($group === [] || isset($group[$staffSite[$who]]))) return $staffSite[$who];
        return self::siteOf($r, $group, $staffSite);
    }

    public const SALES_MAX = 5000;
    public function sales(array $actor, string $from, string $to, ?string $branch, int $page, int $size): array
    {
        if (!self::allowed($actor)) throw new RuntimeException('İşletme analizi için Raporlar ve "Ciro ve satış toplamları" yetkisi gerekir.', 403);
        foreach ([$from, $to] as $d) if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))) throw new RuntimeException('Tarih geçersiz.', 422);
        if ($from > $to) [$from, $to] = [$to, $from];
        if ((int)round((strtotime($to) - strtotime($from)) / 86400) + 1 > 3700) throw new RuntimeException('En fazla 10 yıllık aralık seçilebilir.', 422);
        $size = in_array($size, [15, 50, 100], true) ? $size : 0;
        $page = max(1, $page);
        $workspace = 'partner:'.$actor['partner_id'];
        $branches = (new WorkspaceRepository($this->db))->branches($workspace);
        $allowed = [];
        if ($actor['role'] === 'dealer') {
            foreach ($branches as $b) if (($b->status ?? '') !== 'Pasif' || $branch === $b->id) $allowed[$b->id] = ($b->sharedWith ?? '') ?: $b->id;
            if ($branch !== null && $branch !== '') {
                if (!isset($allowed[$branch])) throw new RuntimeException('Şube bulunamadı.', 404);
                $allowed = [$branch => $allowed[$branch]];
            }
        } else {
            $own = ClinicAccess::branch((object)['branches' => $branches], (string)$actor['branch_id']);
            if (!$own) throw new RuntimeException('Şube erişimi doğrulanamadı.', 403);
            $allowed = [$own->id => ($own->sharedWith ?? '') ?: $own->id];
        }
        $dataBranches = array_flip(array_map('strval', array_values($allowed)));
        $sites = array_flip(array_map('strval', array_keys($allowed)));
        $names = []; foreach ($branches as $b) if (isset($b->id)) $names[(string)$b->id] = (string)($b->name ?? '') ?: (string)$b->id;
        $allMode = $actor['role'] === 'dealer' && ($branch === null || $branch === '');
        $staffSite = []; $seen = [];
        $sq = $this->db->prepare("SELECT name, branch_id FROM identity_membership WHERE partner_id=? AND status='active' AND role IN ('branch','staff') AND name<>''");
        $sq->execute([(string)$actor['partner_id']]);
        foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $m) $seen[mb_strtolower(trim((string)$m['name']), 'UTF-8')][(string)$m['branch_id']] = true;
        foreach ($seen as $k => $ids) if (count($ids) === 1 && isset($names[array_key_first($ids)])) $staffSite[$k] = (string)array_key_first($ids);
        $group = []; foreach ($branches as $b) if (isset($b->id)) $group[(string)$b->id] = (string)(($b->sharedWith ?? '') ?: $b->id);
        $siteOf = static fn(array $r): string => self::moneySite($r, $group, $staffSite);
        $money = static function ($v): int {
            if (is_int($v)) return $v * 100;
            if (is_float($v)) return (int)round($v * 100);
            $t = trim((string)$v);
            if ($t === '' || !preg_match('/\A-?\d{1,10}(?:[.,]\d{1,4})?\z/', $t)) return 0;
            return (int)round((float)str_replace(',', '.', $t) * 100);
        };
        $out = ['period' => ['from' => $from, 'to' => $to], 'page' => $page, 'size' => $size, 'total' => 0, 'pages' => 1, 'sum' => ['revenue' => 0, 'paid' => 0, 'open' => 0], 'rows' => [], 'capped' => false];
        $q = $this->db->prepare('SELECT id FROM clinic_record_set WHERE workspace_id=?');
        $q->execute([$workspace]);
        $set = $q->fetchColumn();
        if ($set === false) return $out;
        WorkspaceRepository::headroom(256);
        // Tarih süzgeci veritabanında; şube ve "girildiği şube" kuralı raporla aynı.
        $s = $this->db->prepare("SELECT record_data FROM clinic_record WHERE set_id=? AND collection='sales' AND JSON_VALUE(record_data,'$.date') BETWEEN ? AND ?");
        $s->execute([(int)$set, $from, $to]);
        $all = [];
        while (($json = $s->fetchColumn()) !== false) {
            $r = json_decode((string)$json, true);
            if (!is_array($r) || ($r['status'] ?? '') === 'İptal') continue; // iptal satış listede ve toplamda yok (raporla aynı kural)
            // Şube süzgecinde: satışın ciro şubesi (personelin bugünkü şubesi) bu şubeyse, başka veri şubesinde kayıtlı olsa da listelenir.
            if ($allMode && !isset($dataBranches[(string)($r['branch'] ?? '')])) continue;
            $site = $siteOf($r);
            if (!$allMode && !isset($sites[$site])) continue;
            $id = (string)($r['id'] ?? ''); $d = (string)($r['date'] ?? ''); $amount = $money($r['amount'] ?? '0');
            if ($id === '' || $d < $from || $d > $to || $amount <= 0) continue;
            $detail = '';
            $raw = isset($r['items']) && is_string($r['items']) ? json_decode($r['items'], true) : null;
            if (is_array($raw)) { $n = []; foreach ($raw as $l) if (is_array($l) && trim((string)($l['name'] ?? '')) !== '') $n[] = trim((string)$l['name']).((float)($l['quantity'] ?? 1) > 1 ? ' ×'.rtrim(rtrim(number_format((float)$l['quantity'], 2, '.', ''), '0'), '.') : ''); $detail = implode(', ', $n); }
            if ($detail === '') $detail = trim((string)($r['detail'] ?? '')) ?: 'Satış';
            $all[] = ['id' => $id, 'date' => $d, 'at' => (string)($r['createdAt'] ?? ''), 'client' => (string)($r['client'] ?? ''), 'patient' => (string)($r['patient'] ?? ''),
                'detail' => mb_substr($detail, 0, 240), 'amount' => $amount, 'paid' => min($amount, max(0, $money($r['paid'] ?? '0'))), 'method' => (string)($r['method'] ?? ''),
                'clinician' => trim((string)($r['clinician'] ?? '')), 'site' => $site, 'siteName' => $names[$site] ?? ''];
        }
        $s->closeCursor();
        usort($all, static fn($a, $b) => [$b['date'], $b['at'], $b['id']] <=> [$a['date'], $a['at'], $a['id']]);
        $total = count($all);
        // Tahsilatlar ve borç silme: açık bakiye satır başına (yalnız seçili dönemin satışları için, link dizini ile).
        $coll = [];
        foreach (array_chunk(array_column($all, 'id'), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $c = $this->db->prepare("SELECT link_key, record_data FROM clinic_record WHERE set_id=? AND collection='collections' AND link_key IN ($in)");
            $c->execute([(int)$set, ...$chunk]);
            while ($row = $c->fetch(PDO::FETCH_NUM)) { $x = json_decode((string)$row[1], true); if (is_array($x)) $coll[(string)$row[0]] = ($coll[(string)$row[0]] ?? 0) + max(0, $money($x['amount'] ?? '0')); }
        }
        foreach ($all as &$r) {
            $r['open'] = max(0, $r['amount'] - $r['paid'] - ($coll[$r['id']] ?? 0));
            $out['sum']['revenue'] += $r['amount']; $out['sum']['paid'] += $r['amount'] - $r['open']; $out['sum']['open'] += $r['open'];
        }
        unset($r);
        $out['total'] = $total;
        if ($size) { $out['pages'] = max(1, (int)ceil($total / $size)); $page = min($page, $out['pages']); $out['page'] = $page; $rows = array_slice($all, ($page - 1) * $size, $size); }
        else { $rows = array_slice($all, 0, self::SALES_MAX); $out['capped'] = $total > self::SALES_MAX; }
        unset($all);
        // Müşteri / hasta adları yalnız gösterilen satırlar için.
        $lookup = function (string $collection, array $ids) use ($set): array {
            $ids = array_values(array_unique(array_filter($ids, static fn($x) => $x !== '' && strlen($x) <= 80)));
            $map = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $l = $this->db->prepare("SELECT record_id, record_data FROM clinic_record WHERE set_id=? AND collection=? AND record_id IN ($in)");
                $l->execute([(int)$set, $collection, ...$chunk]);
                while ($row = $l->fetch(PDO::FETCH_NUM)) { $x = json_decode((string)$row[1], true); if (is_array($x)) $map[(string)$row[0]] = trim((string)($x['name'] ?? '')); }
            }
            return $map;
        };
        $cn = $lookup('clients', array_column($rows, 'client'));
        $pn = $lookup('patients', array_column($rows, 'patient'));
        foreach ($rows as &$r) { $r['clientName'] = $cn[$r['client']] ?? ''; $r['patientName'] = $pn[$r['patient']] ?? ''; }
        unset($r);
        $out['rows'] = $rows;
        return $out;
    }

    /** Sunucu genelinde aynı anda en çok SLOTS ağır rapor hesaplanır; boş yer 10 sn içinde açılmazsa 503 (istemci yeniden dener). */
    private const SLOTS = 3;
    private function slot(): string
    {
        $db = (string)$this->db->query('SELECT DATABASE()')->fetchColumn();
        $q = $this->db->prepare('SELECT GET_LOCK(?,0)');
        $until = microtime(true) + 10;
        do {
            for ($i = 0; $i < self::SLOTS; $i++) {
                $name = 'vzrep-slot-'.substr(md5($db), 0, 8).'-'.$i;
                $q->execute([$name]);
                if ((int)$q->fetchColumn() === 1) return $name;
            }
            usleep(150000);
        } while (microtime(true) < $until);
        throw new RuntimeException('Sunucu şu an çok sayıda rapor hazırlıyor. Lütfen birkaç saniye sonra yeniden deneyin.', 503);
    }

    private function ensureCache(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS business_report_cache (set_id INT UNSIGNED NOT NULL, cache_key CHAR(40) NOT NULL, revision BIGINT NOT NULL,
            created_at INT UNSIGNED NOT NULL, payload MEDIUMBLOB NOT NULL, PRIMARY KEY (set_id,cache_key), KEY created_idx (created_at)) ENGINE=InnoDB');
    }

    private function cached(int $set, string $key, int $revision): ?array
    {
        try {
            $q = $this->db->prepare('SELECT payload FROM business_report_cache WHERE set_id=? AND cache_key=? AND revision=? AND created_at>?');
            $q->execute([$set, $key, $revision, time() - 600]);
            $raw = $q->fetchColumn();
        } catch (\PDOException $e) {
            if ($e->getCode() === '42S02') { $this->ensureCache(); return null; }
            throw $e;
        }
        if ($raw === false) return null;
        $json = gzuncompress((string)$raw);
        $data = $json === false ? null : json_decode($json, true);
        return is_array($data) ? $data + ['cached' => true] : null;
    }

    private function store(int $set, string $key, int $revision, array $result): void
    {
        try {
            $this->ensureCache();
            $this->db->prepare('REPLACE INTO business_report_cache (set_id,cache_key,revision,created_at,payload) VALUES (?,?,?,?,?)')
                ->execute([$set, $key, $revision, time(), gzcompress(json_encode($result, JSON_UNESCAPED_UNICODE), 6)]);
            if (random_int(1, 50) === 1) $this->db->prepare('DELETE FROM business_report_cache WHERE created_at<?')->execute([time() - 3600]);
        } catch (\PDOException) {}
    }

    private function compute(int|string $set, string $from, string $to, string $prevFrom, string $prevTo, int $days, array $allowedBranches, array $dataBranches, array $branchNames = [], bool $allMode = true, array $staffSite = [], array $group = [], array $wideData = []): array
    {
        // Girildiği şube: ortak kayıt/depo kullanan şubelerde işlemler "site" alanına göre ayrılır (eski kayıtlar kayıt şubesine yazılır).
        $sites = array_flip(array_map('strval', array_keys($allowedBranches)));
        $siteOf = static fn(array $r): string => self::siteOf($r, $group, $staffSite);
        $inSite = static fn(array $r): bool => $allMode || isset($sites[$siteOf($r)]);
        // Ciro ve kasa (CF1): satış ve satışa bağlı tahsilat, satışı yapan personelin BUGÜNKÜ şubesine yazılır (yalnız tek şubede
        // çalışan personel). Personel başka şubeye geçirilince cirosu ve tahsilatı da yeni şubeye geçer. Fiziksel kasa çekmecesi
        // (gün sonu sayımı), stok, gider ve klinik kayıtlar işlemin yapıldığı şubede kalır.
        $moneyOf = static fn(array $r): string => self::moneySite($r, $group, $staffSite);
        $inMoney = static fn(array $r): bool => $allMode || isset($sites[$moneyOf($r)]);
        $mapped = static fn(array $r): bool => isset($staffSite[mb_strtolower(trim((string)($r['clinician'] ?? '')), 'UTF-8')]);
        $bb = [];
        $bbRow = static fn(): array => ['revenue' => 0, 'profit' => 0, 'count' => 0, 'cashIn' => 0, 'expenses' => 0, 'income' => 0, 'supplier' => 0, 'exams' => 0, 'appointments' => 0, 'apptDone' => 0, 'customers' => []];

        $money = static function ($v): int {
            if (is_int($v)) return $v * 100;
            if (is_float($v)) return (int)round($v * 100);
            $s = trim((string)$v);
            if ($s === '' || !preg_match('/\A-?\d{1,10}(?:[.,]\d{1,4})?\z/', $s)) return 0;
            return (int)round((float)str_replace(',', '.', $s) * 100);
        };
        $inBranch = static fn(array $r) => isset($dataBranches[(string)($r['branch'] ?? '')]);
        $foreign = static fn(array $r): bool => !isset($dataBranches[(string)($r['branch'] ?? '')]);
        $inWide = static fn(array $r): bool => isset($dataBranches[(string)($r['branch'] ?? '')]) || isset($wideData[(string)($r['branch'] ?? '')]);
        $stream = function (string $collection, callable $fn, bool $wide = false) use ($set, $inBranch, $inWide, $wideData): void {
            $wide = $wide && $wideData !== [];
            $s = $this->db->prepare('SELECT record_data FROM clinic_record WHERE set_id=? AND collection=?');
            $s->execute([(int)$set, $collection]);
            while (($json = $s->fetchColumn()) !== false) {
                $r = json_decode((string)$json, true);
                if (is_array($r) && ($wide ? $inWide($r) : $inBranch($r))) $fn($r);
            }
            $s->closeCursor();
        };

        // ── Ana kayıtlar: ürün, müşteri, hasta (ad, tür, kategori)
        $products = []; $nameToProduct = []; $xProducts = []; $xName = [];
        $stream('products', function (array $p) use (&$products, &$nameToProduct, &$xProducts, &$xName, $money, $foreign) {
            $id = (string)($p['id'] ?? ''); if ($id === '') return;
            if ($foreign($p)) { // başka veri şubesinden taşınan personel satışları için yalnız ad/maliyet bilgisi (stok değerine girmez)
                $xProducts[$id] = ['name' => (string)($p['name'] ?? ''), 'service' => ($p['category'] ?? '') === 'Hizmet', 'category' => (string)($p['family'] ?? $p['category'] ?? ''),
                    'price' => $money($p['price'] ?? '0'), 'buy' => $money($p['buy'] ?? '0'), 'buyAt' => (string)($p['buyAt'] ?? ''), 'stock' => 0.0, 'track' => false, 'archived' => true];
                $k = mb_strtolower(trim((string)($p['name'] ?? '')), 'UTF-8'); if ($k !== '' && !isset($xName[$k])) $xName[$k] = $id;
                return;
            }
            $products[$id] = ['name' => (string)($p['name'] ?? ''), 'service' => ($p['category'] ?? '') === 'Hizmet', 'category' => (string)($p['family'] ?? $p['category'] ?? ''),
                'price' => $money($p['price'] ?? '0'), 'buy' => $money($p['buy'] ?? '0'), 'buyAt' => (string)($p['buyAt'] ?? ''), 'stock' => (float)($p['stock'] ?? 0), 'track' => ($p['track'] ?? '') !== 'Hayır', 'archived' => ($p['archived'] ?? '') === 'Evet'];
            $key = mb_strtolower(trim((string)($p['name'] ?? '')), 'UTF-8');
            if ($key !== '' && !isset($nameToProduct[$key])) $nameToProduct[$key] = $id;
        }, true);
        $lotCost = []; $lotValue = 0; $lotStock = [];
        $stream('stockLots', function (array $l) use (&$lotCost, &$lotValue, &$lotStock, $money, $foreign) {
            $pid = (string)($l['product'] ?? ''); $buy = $money($l['buy'] ?? '0');
            $rec = max(0.0, (float)($l['received'] ?? 0)); $rem = max(0.0, (float)($l['remaining'] ?? 0));
            if ($pid === '') return;
            if ($buy > 0 && $rec > 0) { $lotCost[$pid][0] = ($lotCost[$pid][0] ?? 0) + $buy * $rec; $lotCost[$pid][1] = ($lotCost[$pid][1] ?? 0) + $rec; }
            if ($foreign($l)) return; // başka şubenin stoğu bu şubenin stok değerine girmez
            $lotStock[$pid] = ($lotStock[$pid] ?? 0) + $rem;
            $lotValue += (int)round($buy * $rem);
        }, true);
        $purchaseCost = []; $purchasesIn = 0; $purchasesPrev = 0;
        $stream('purchases', function (array $p) use (&$purchaseCost, &$purchasesIn, &$purchasesPrev, $money, $from, $to, $prevFrom, $prevTo, $inSite) {
            $amount = $money($p['amount'] ?? '0'); $qty = max(0.0, (float)($p['quantity'] ?? 0)); $d = (string)($p['date'] ?? '');
            if (!empty($p['product']) && $qty > 0 && $amount > 0 && ($purchaseCost[$p['product']][1] ?? '') <= $d) $purchaseCost[$p['product']] = [(int)round($amount / $qty), $d];
            if (!$inSite($p)) return;
            if ($d >= $from && $d <= $to) $purchasesIn += $amount;
            elseif ($d >= $prevFrom && $d <= $prevTo) $purchasesPrev += $amount;
        }, true);
        $unitCost = [];
        foreach ($products + $xProducts as $id => $p) {
            // Hizmet: elle girilen alış (maliyet) fiyatı, yoksa 0. Ürün: stok partileri, yoksa son alış kaydı;
            // ürün kartında sonradan elle düzeltilen alış fiyatı, son alış kaydından yeniyse onun yerine geçer.
            if ($p['service']) { $unitCost[$id] = max(0, $p['buy']); continue; }
            if (isset($lotCost[$id]) && $lotCost[$id][1] > 0) $unitCost[$id] = (int)round($lotCost[$id][0] / $lotCost[$id][1]);
            elseif (isset($purchaseCost[$id]) && !($p['buy'] > 0 && $p['buyAt'] >= $purchaseCost[$id][1])) $unitCost[$id] = $purchaseCost[$id][0];
            elseif ($p['buy'] > 0) $unitCost[$id] = $p['buy'];
        }
        $clients = [];
        $stream('clients', function (array $c) use (&$clients) {
            $id = (string)($c['id'] ?? ''); if ($id !== '') $clients[$id] = ['name' => (string)($c['name'] ?? ''), 'phone' => (string)($c['phone'] ?? ''), 'registered' => (string)($c['registered'] ?? '')];
        }, true);
        $patients = []; $xPatients = [];
        $stream('patients', function (array $p) use (&$patients, &$xPatients, $foreign) {
            $id = (string)($p['id'] ?? ''); if ($id === '') return;
            if ($foreign($p)) { $xPatients[$id] = ['species' => (string)($p['species'] ?? '') ?: 'Belirtilmemiş']; return; }
            $patients[$id] = ['species' => (string)($p['species'] ?? '') ?: 'Belirtilmemiş', 'owner' => (string)($p['owner'] ?? ''), 'name' => (string)($p['name'] ?? ''),
                'reg' => substr((string)($p['registered'] ?? $p['createdAt'] ?? ''), 0, 10), 'birth' => substr((string)($p['birth'] ?? ''), 0, 10), 'sex' => (string)($p['sex'] ?? ''),
                'breed' => trim((string)($p['breed'] ?? '')), 'dead' => in_array($p['deceased'] ?? '', ['Evet', true, '1'], true), 'merged' => !empty($p['mergedInto'])];
        });

        // ── Tahsilatlar (satış bazında toplam; dönem içi nakit girişi; borç silme ayrı)
        // Tahsilat esası: ciro ve kâr, paranın alındığı gün yazılır. Bu yüzden dönemlere düşen her tahsilat satış bazında saklanır.
        $collectedBySale = []; $writeOffBySale = []; $cashIn = ['cur' => 0, 'prev' => 0]; $writeOffs = ['cur' => 0, 'prev' => 0]; $methods = []; $collectionSeries = [];
        $cashEvents = []; $looseCash = []; $deferred = [];
        // Tahsilatı kasa göstergelerine yazar (satışa bağlı olanlar satış okunurken, satışın şubesine göre).
        $applyCash = function (array $c, string $slot, bool $wo, int $amount, string $d, string $site) use (&$cashIn, &$writeOffs, &$methods, &$collectionSeries, &$bb, $bbRow): void {
            if ($wo) { $writeOffs[$slot] += $amount; return; }
            $cashIn[$slot] += $amount;
            if ($slot === 'cur') { $m = (string)($c['method'] ?? '') ?: 'Diğer'; $methods[$m] = ($methods[$m] ?? 0) + $amount; $collectionSeries[$d] = ($collectionSeries[$d] ?? 0) + $amount;
                $bb[$site] ??= $bbRow(); $bb[$site]['cashIn'] += $amount; }
        };
        $stream('collections', function (array $c) use (&$collectedBySale, &$writeOffBySale, &$cashEvents, &$looseCash, &$deferred, $applyCash, $siteOf, $inSite, $money, $from, $to, $prevFrom, $prevTo) {
            $amount = $money($c['amount'] ?? '0'); $sale = (string)($c['sale'] ?? ''); $d = (string)($c['date'] ?? '');
            $wo = in_array($c['method'] ?? '', [self::WRITE_OFF, 'İndirim'], true); // borç silme ve tahsilat indirimi kasaya girmez
            if ($wo) $writeOffBySale[$sale] = ($writeOffBySale[$sale] ?? 0) + $amount; else $collectedBySale[$sale] = ($collectedBySale[$sale] ?? 0) + $amount;
            $slot = $d >= $from && $d <= $to ? 'cur' : ($d >= $prevFrom && $d <= $prevTo ? 'prev' : null);
            if ($slot !== null && !$wo && $amount > 0) {
                if ($sale !== '') $cashEvents[$sale][] = [$d, $amount];
                elseif ($inSite($c)) $looseCash[] = [$d, $amount, $slot, $siteOf($c), (string)($c['client'] ?? '')];
            }
            if ($slot === null) return;
            if ($sale !== '') { $deferred[$sale][] = [$c, $slot, $wo, $amount, $d]; return; }
            if ($inSite($c)) $applyCash($c, $slot, $wo, $amount, $d, $siteOf($c));
        }, true);

        // ── Satışlar (tahsilat esası): satış, parası alındığı gün ve alınan oranda ciroya, maliyete ve kâra yazılır.
        // Hiç ödenmeyen satış ciroda ve kârda görünmez, yalnız açık alacakta durur; borç silinirse hiçbir zaman kâra girmez.
        // Kısmi ödemede kalemler, maliyet ve KDV ödenen oranda dağıtılır. Fazla ödeme satış tutarını aşamaz.
        $sum = ['cur' => self::bucket(), 'prev' => self::bucket()];
        $items = []; $customers = []; $staff = []; $species = []; $weekday = array_fill(0, 7, [0, 0]); $series = [];
        $firstSale = []; $periodClients = []; $receivables = [0, 0, 0, 0, 0]; $receivableTotal = 0; $debtors = [];
        $soldProducts = []; $unpaid = ['cur' => 0, 'prev' => 0]; $staffPending = [];
        // Rapor Merkezi: satış tarihi esaslı defter (kesilen satış), ciro köprüsü, iptaller, saat ısı haritası, personel defteri, müşteri ömrü.
        $ledger = ['cur' => self::ledgerRow(), 'prev' => self::ledgerRow()]; $bridge = ['fromPeriod' => 0, 'fromOlder' => 0, 'loose' => 0];
        $cancelled = ['cur' => [0, 0], 'prev' => [0, 0]]; $salesSeries = []; $heat = []; $staffBook = []; $life = []; $lastSale = [];
        $stream('sales', function (array $s) use (&$sum, &$items, &$customers, &$staff, &$species, &$weekday, &$series, &$firstSale, &$periodClients, &$receivables, &$receivableTotal, &$debtors, &$soldProducts, &$cashIn, &$methods, &$collectionSeries, &$cashEvents, &$unpaid, &$staffPending,
            $money, $products, $nameToProduct, $xProducts, $xName, $unitCost, $patients, $xPatients, $collectedBySale, $writeOffBySale, $from, $to, $prevFrom, $prevTo, &$bb, $bbRow, &$deferred, $applyCash, $siteOf, $inSite, $moneyOf, $inMoney, $mapped,
            &$ledger, &$bridge, &$cancelled, &$salesSeries, &$heat, &$staffBook, &$life, &$lastSale) {
            $id = (string)($s['id'] ?? '');
            $events = $id !== '' ? ($cashEvents[$id] ?? []) : [];
            if ($id !== '') unset($cashEvents[$id]); // satışa bağlı tahsilat satışla birlikte işlenir (şube süzgecinde de ayrı gelir sayılmaz)
            // İptal edilen satış: ciroya, kasaya, alacağa ve kâra hiç girmez (Genel Bakış ve satış listesiyle aynı kural); yalnız iptal sayısında görünür.
            if (($s['status'] ?? '') === 'İptal') {
                if ($id !== '') unset($deferred[$id]);
                $cd = (string)($s['date'] ?? ''); $cs = $cd >= $from && $cd <= $to ? 'cur' : ($cd >= $prevFrom && $cd <= $prevTo ? 'prev' : null);
                if ($cs !== null && $inMoney($s)) { $cancelled[$cs][0]++; $cancelled[$cs][1] += $money($s['amount'] ?? '0'); }
                return;
            }
            // Sonradan alınan tahsilatlar: personeli bilinen satışta satışın (personelin bugünkü) şubesine, diğerlerinde alındığı şubeye.
            $dfr = $id !== '' ? ($deferred[$id] ?? []) : [];
            if ($dfr) {
                unset($deferred[$id]);
                $follow = $mapped($s); $ms = $follow && $inMoney($s) ? $moneyOf($s) : null;
                foreach ($dfr as [$c0, $sl0, $wo0, $am0, $d0]) {
                    if ($follow) { if ($ms !== null) $applyCash($c0, $sl0, $wo0, $am0, $d0, $ms); }
                    elseif ($inSite($c0)) $applyCash($c0, $sl0, $wo0, $am0, $d0, $siteOf($c0));
                }
            }
            if (!$inMoney($s)) return;
            $d = (string)($s['date'] ?? ''); $amount = $money($s['amount'] ?? '0');
            if ($id === '' || $d === '' || $amount <= 0) return;
            $client = (string)($s['client'] ?? ''); $paid = $money($s['paid'] ?? '0');
            if ($client !== '' && (!isset($firstSale[$client]) || $d < $firstSale[$client])) $firstSale[$client] = $d;
            if ($client !== '' && $d <= $to) { $life[$client] = ($life[$client] ?? 0) + $amount; if ($d > ($lastSale[$client] ?? '')) $lastSale[$client] = $d; }
            // Alacak (bugün itibarıyla, tüm zamanlar): tutar − ilk tahsilat − sonraki tahsilatlar − borç silme
            $open = $amount - $paid - ($collectedBySale[$id] ?? 0) - ($writeOffBySale[$id] ?? 0);
            if ($open > 0) {
                $age = (int)floor((time() - strtotime($d)) / 86400);
                $receivables[$age <= 30 ? 0 : ($age <= 60 ? 1 : ($age <= 90 ? 2 : ($age <= 180 ? 3 : 4)))] += $open;
                $receivableTotal += $open;
                if ($client !== '') { $debtors[$client] = ($debtors[$client] ?? 0) + $open; }
            }
            $slotOf = static fn(string $x): ?string => $x >= $from && $x <= $to ? 'cur' : ($x >= $prevFrom && $x <= $prevTo ? 'prev' : null);
            $saleSlot = $slotOf($d);
            if ($saleSlot !== null && $paid > 0) {
                $cashIn[$saleSlot] += $paid;
                if ($saleSlot === 'cur') { $m = (string)($s['method'] ?? '') ?: 'Diğer'; $methods[$m] = ($methods[$m] ?? 0) + $paid; $collectionSeries[$d] = ($collectionSeries[$d] ?? 0) + $paid;
                    $bb[$moneyOf($s)] ??= $bbRow(); $bb[$moneyOf($s)]['cashIn'] += $paid; }
            }
            // Dönemde müşteriyle iş yapıldı (ziyaret, yeni/tekrar müşteri, satılan ürün): satış günü esas alınır.
            if ($saleSlot === 'cur' && $client !== '') {
                $periodClients[$client] = true;
                $c = &$customers[$client];
                $c ??= ['id' => $client, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'days' => [], 'last' => ''];
                $c['days'][$d] = true; if ($d > $c['last']) $c['last'] = $d;
                unset($c);
            }
            // Ödeme olayları: satış anındaki tahsilat + sonradan alınan tahsilatlar (yalnız seçili ve önceki döneme düşenler).
            $cash = [];
            if ($paid > 0 && $saleSlot !== null) $cash[] = [$d, $paid];
            foreach ($events as $ev) $cash[] = $ev;
            $totalCash = max(0, $paid) + ($collectedBySale[$id] ?? 0);
            $unpaidPart = max(0, $amount - $totalCash);
            if ($saleSlot !== null) $unpaid[$saleSlot] += $unpaidPart;
            // Personel başına bu dönemde yapılıp bugün hâlâ tahsil edilmemiş satışlar (Prim raporu ve personel kartı açıklaması için).
            if ($saleSlot === 'cur' && $open > 0) {
                $pw = trim((string)($s['clinician'] ?? '')) ?: 'Belirtilmemiş';
                $staffPending[$pw] ??= ['count' => 0, 'amount' => 0];
                $staffPending[$pw]['count']++; $staffPending[$pw]['amount'] += $open;
            }
            // Kalemler: KDV dahil kalem tutarı, kalem indirimi; genel indirim kalemlere oranla dağıtılır.
            $lines = [];
            $raw = isset($s['items']) && is_string($s['items']) ? json_decode($s['items'], true) : null;
            if (is_array($raw)) foreach ($raw as $l) {
                if (!is_array($l)) continue;
                $qty = max(0.0, (float)($l['quantity'] ?? 1)); $rate = max(0.0, min(100.0, (float)($l['vat'] ?? 0))) / 100;
                $base = isset($l['legacyAmount']) ? $money($l['legacyAmount']) : (int)round($money($l['price'] ?? '0') * $qty);
                $gross = ($l['taxMode'] ?? 'KDV Hariç') === 'KDV Dahil' ? $base : $base + (int)round($base * $rate);
                $after = max(0, $gross - min($gross, $money($l['discountAmount'] ?? '0')));
                $lines[] = ['product' => (string)($l['product'] ?? ''), 'name' => trim((string)($l['name'] ?? '')), 'qty' => $qty, 'rate' => $rate, 'after' => $after, 'gross' => $gross];
            }
            if (!$lines) $lines[] = ['product' => (string)($s['product'] ?? ''), 'name' => trim((string)($s['detail'] ?? '')) ?: 'Satış', 'qty' => max(1.0, (float)($s['quantity'] ?? 1)), 'rate' => 0.0, 'after' => $amount, 'gross' => $amount];
            $totalAfter = array_sum(array_column($lines, 'after'));
            $parts = []; $saleNet = 0; $saleCost = 0; $costKnown = true; $remaining = $amount; $n = count($lines);
            foreach ($lines as $i => $l) {
                $rev = $i === $n - 1 ? $remaining : ($totalAfter > 0 ? (int)round($amount * $l['after'] / $totalAfter) : intdiv($amount, $n));
                $remaining -= $rev;
                $net = (int)round($rev / (1 + $l['rate']));
                $pid = $l['product'] !== '' && (isset($products[$l['product']]) || isset($xProducts[$l['product']])) ? $l['product'] : ($nameToProduct[mb_strtolower($l['name'], 'UTF-8')] ?? $xName[mb_strtolower($l['name'], 'UTF-8')] ?? '');
                $p = $pid !== '' ? ($products[$pid] ?? $xProducts[$pid]) : null;
                $isService = !$p || $p['service'];
                $cost = 0;
                if (!$isService) { if (isset($unitCost[$pid])) $cost = (int)round($unitCost[$pid] * $l['qty']); else $costKnown = false; }
                elseif ($p && ($unitCost[$pid] ?? 0) > 0) $cost = (int)round($unitCost[$pid] * $l['qty']);
                $saleNet += $net; $saleCost += $cost;
                if ($saleSlot === 'cur' && !$isService && $pid !== '') $soldProducts[$pid] = true;
                $parts[] = ['pid' => $pid, 'p' => $p, 'name' => $l['name'], 'service' => $isService, 'qty' => $l['qty'], 'rev' => $rev, 'net' => $net, 'cost' => $cost];
            }
            $site = $moneyOf($s);
            $who = trim((string)($s['clinician'] ?? '')) ?: 'Belirtilmemiş';
            // Satış tarihi esaslı defter (kesilen satış): dönemde yapılan satışın tamamı, bugüne kadar tahsil edilen kısmı ve kalanı.
            if ($saleSlot !== null) {
                $svc = 0; $prd = 0; foreach ($parts as $pp) { if ($pp['service']) $svc += $pp['rev']; else $prd += $pp['rev']; }
                $got = min($amount, $totalCash); $left = max(0, $open);
                $L = &$ledger[$saleSlot];
                $L['gross'] += $amount; $L['net'] += $saleNet; $L['vat'] += $amount - $saleNet; $L['cost'] += $saleCost; $L['count']++;
                $L['qty'] += array_sum(array_column($lines, 'qty')); $L['discount'] += max(0, array_sum(array_column($lines, 'gross')) - $amount);
                $L['collected'] += $got; $L['open'] += $left; $L['service'] += $svc; $L['product'] += $prd; if (!$costKnown) $L['costUnknown']++;
                if ($client === '') $L['walkIn']++;
                unset($L);
                if ($saleSlot === 'cur') {
                    $salesSeries[$d] ??= [0, 0, 0]; $salesSeries[$d][0] += $amount; $salesSeries[$d][1]++; $salesSeries[$d][2] += $saleNet - $saleCost;
                    // Saat ısı haritası: kaydın girildiği yerel saat (yalnız satış günü girilen kayıtlar; sonradan/aktarımla girilenler saat vermez).
                    $ca = (string)($s['createdAt'] ?? '');
                    if ($ca !== '' && ($ts = strtotime($ca)) !== false) {
                        $loc = new \DateTimeImmutable('@'.$ts); $loc = $loc->setTimezone(new \DateTimeZone('Europe/Istanbul'));
                        if ($loc->format('Y-m-d') === $d) { $hk = ((int)$loc->format('N') - 1).':'.(int)$loc->format('G'); $heat[$hk] ??= [0, 0]; $heat[$hk][0]++; $heat[$hk][1] += $amount; }
                    }
                    $sb = &$staffBook[$who];
                    $sb ??= ['gross' => 0, 'count' => 0, 'service' => 0, 'product' => 0, 'collected' => 0, 'open' => 0, 'profit' => 0, 'sites' => []];
                    $sb['gross'] += $amount; $sb['count']++; $sb['service'] += $svc; $sb['product'] += $prd; $sb['collected'] += $got; $sb['open'] += $left; $sb['profit'] += $saleNet - $saleCost;
                    $sb['sites'][$site] ??= ['gross' => 0, 'count' => 0, 'service' => 0, 'product' => 0, 'collected' => 0, 'open' => 0, 'profit' => 0];
                    foreach (['gross' => $amount, 'count' => 1, 'service' => $svc, 'product' => $prd, 'collected' => $got, 'open' => $left, 'profit' => $saleNet - $saleCost] as $fk => $fv) $sb['sites'][$site][$fk] += $fv;
                    unset($sb);
                }
            }
            if (!$cash || $totalCash <= 0) return;
            $scale = $totalCash > $amount ? $amount / $totalCash : 1.0;
            $pt = (string)($s['patient'] ?? '');
            $sp = $pt !== '' && isset($patients[$pt]) ? $patients[$pt]['species'] : ($pt !== '' && isset($xPatients[$pt]) ? $xPatients[$pt]['species'] : 'Hasta seçilmemiş');
            $counted = [];
            foreach ($cash as [$ed, $ea]) {
                $slot = $slotOf((string)$ed);
                if ($slot === null) continue;
                $f = min(1.0, $ea * $scale / $amount);
                if ($f <= 0) continue;
                $first = !isset($counted[$slot]); $counted[$slot] = true;
                $rev = (int)round($amount * $f); $net = (int)round($saleNet * $f); $cost = (int)round($saleCost * $f); $profit = $net - $cost;
                $b = &$sum[$slot];
                $b['revenue'] += $rev; $b['net'] += $net; $b['vat'] += $rev - $net; $b['cost'] += $cost;
                if ($first) { $b['count']++; if (!$costKnown) $b['costUnknown']++; }
                unset($b);
                if ($slot !== 'cur') continue;
                if ($saleSlot === 'cur') $bridge['fromPeriod'] += $rev; else $bridge['fromOlder'] += $rev;
                foreach ($parts as $pp) {
                    $key = $pp['pid'] !== '' ? 'p:'.$pp['pid'] : 'n:'.mb_strtolower($pp['name'] ?: 'Satış', 'UTF-8');
                    $it = &$items[$key];
                    $it ??= ['key' => $key, 'id' => $pp['pid'], 'name' => $pp['p']['name'] ?? ($pp['name'] ?: 'Satış'), 'kind' => $pp['service'] ? 'service' : 'product', 'category' => $pp['p']['category'] ?? '', 'qty' => 0, 'revenue' => 0, 'net' => 0, 'cost' => 0, 'count' => 0, 'costKnown' => true, 'clients' => []];
                    $it['qty'] += $pp['qty'] * $f; $it['revenue'] += (int)round($pp['rev'] * $f); $it['net'] += (int)round($pp['net'] * $f); $it['cost'] += (int)round($pp['cost'] * $f);
                    if ($first) $it['count']++;
                    if (!$pp['service'] && !isset($unitCost[$pp['pid']])) $it['costKnown'] = false;
                    if ($client !== '' && count($it['clients']) < 5000) $it['clients'][$client] = true;
                    unset($it);
                }
                $bb[$site] ??= $bbRow();
                $bb[$site]['revenue'] += $rev; $bb[$site]['profit'] += $profit; if ($first) $bb[$site]['count']++; if ($client !== '') $bb[$site]['customers'][$client] = true;
                $series[$ed] = ($series[$ed] ?? [0, 0, 0, 0, 0]);
                $series[$ed][0] += $rev; $series[$ed][1] += $profit; if ($first) $series[$ed][2]++;
                $series[$ed][3] += $net; $series[$ed][4] += $cost;
                $w = (int)date('N', strtotime((string)$ed)) - 1; $weekday[$w][0] += $rev; if ($first) $weekday[$w][1]++;
                if ($client !== '') {
                    $c = &$customers[$client];
                    $c ??= ['id' => $client, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'days' => [], 'last' => ''];
                    $c['revenue'] += $rev; $c['profit'] += $profit; if ($first) $c['count']++;
                    unset($c);
                }
                $st = &$staff[$who];
                $st ??= ['name' => $who, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'services' => 0, 'products' => 0, 'exams' => 0, 'appointments' => 0, 'clients' => []];
                $st['revenue'] += $rev; $st['profit'] += $profit; if ($first) $st['count']++;
                if ($client !== '') $st['clients'][$client] = true;
                $st['sites'][$site] ??= ['revenue' => 0, 'profit' => 0, 'count' => 0];
                $st['sites'][$site]['revenue'] += $rev; $st['sites'][$site]['profit'] += $profit; if ($first) $st['sites'][$site]['count']++;
                unset($st);
                $species[$sp] = ($species[$sp] ?? [0, 0]); $species[$sp][0] += $rev; if ($first) $species[$sp][1]++;
            }
        }, true);
        // Satışı okunmayan (silinmiş ya da başka veri şubesinde) satışa bağlı tahsilatlar: alındığı şubenin kasasında kalır.
        foreach ($deferred as $list) foreach ($list as [$c0, $sl0, $wo0, $am0, $d0]) if ($inSite($c0)) $applyCash($c0, $sl0, $wo0, $am0, $d0, $siteOf($c0));
        unset($deferred);
        // Satışa bağlı olmayan tahsilatlar (ör. aktarımdan gelen eski borç ödemesi): kasaya giren para olduğu için ciroya ve kâra yazılır
        // (maliyeti bilinmez, KDV ayrıştırılmaz). Satışı silinmiş tahsilatlar da bu kurala girer.
        // Satışı bulunamayan (silinmiş) satışa bağlı tahsilatlar ciroya yazılmaz; yalnız Tahsilat kartında görünür.
        foreach ($looseCash as [$ed, $ea, $slot, $site, $client]) {
            $b = &$sum[$slot]; $b['revenue'] += $ea; $b['net'] += $ea; unset($b);
            if ($slot !== 'cur') continue;
            $bridge['loose'] += $ea;
            $bb[$site] ??= $bbRow(); $bb[$site]['revenue'] += $ea; $bb[$site]['profit'] += $ea;
            $series[$ed] = ($series[$ed] ?? [0, 0, 0, 0, 0]); $series[$ed][0] += $ea; $series[$ed][1] += $ea; $series[$ed][3] += $ea;
            $w = (int)date('N', strtotime((string)$ed)) - 1; $weekday[$w][0] += $ea;
            if ($client !== '') { $c = &$customers[$client]; $c ??= ['id' => $client, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'days' => [], 'last' => '']; $c['revenue'] += $ea; $c['profit'] += $ea; unset($c); }
        }
        unset($cashEvents, $looseCash);

        // ── Kasa hareketleri (gelir/gider) ve tedarikçi ödemeleri
        $expenses = ['cur' => 0, 'prev' => 0]; $income = ['cur' => 0, 'prev' => 0]; $expenseGroups = []; $expenseSeries = [];
        $incomeSeries = []; $catSeries = []; $expenseCats = []; $staffEntries = 0;
        $stream('expenses', function (array $e) use (&$expenses, &$income, &$expenseGroups, &$expenseSeries, &$incomeSeries, &$catSeries, &$expenseCats, &$staffEntries, &$bb, $bbRow, $siteOf, $inSite, $money, $from, $to, $prevFrom, $prevTo) {
            if (!$inSite($e)) return;
            $d = (string)($e['date'] ?? ''); $amount = $money($e['amount'] ?? '0');
            $slot = $d >= $from && $d <= $to ? 'cur' : ($d >= $prevFrom && $d <= $prevTo ? 'prev' : null);
            if ($slot === null) return;
            if ($slot === 'cur') $bb[$siteOf($e)] ??= $bbRow();
            if (($e['type'] ?? '') === 'Gelir') { $income[$slot] += $amount; if ($slot === 'cur') { $bb[$siteOf($e)]['income'] += $amount; $incomeSeries[$d] = ($incomeSeries[$d] ?? 0) + $amount; } return; }
            $expenses[$slot] += $amount;
            if ($slot === 'cur') $bb[$siteOf($e)]['expenses'] += $amount;
            if ($slot === 'cur') {
                // Gider defterinden gelen satırlar kategorisiyle, eski serbest satırlar açıklamasıyla gruplanır.
                $cat = trim(mb_substr((string)($e['category'] ?? ''), 0, 80, 'UTF-8'));
                $g = $cat ?: (trim(mb_substr((string)($e['detail'] ?? ''), 0, 60, 'UTF-8')) ?: 'Açıklamasız gider');
                $expenseGroups[$g] = ($expenseGroups[$g] ?? [0, 0]); $expenseGroups[$g][0] += $amount; $expenseGroups[$g][1]++;
                $expenseSeries[$d] = ($expenseSeries[$d] ?? 0) + $amount;
                $grp = $cat !== '' ? (ExpenseBook::groupOf($cat) ?? 'Diğer') : 'Sınıflandırılmamış';
                $ec = &$expenseCats[$cat !== '' ? $cat : 'Sınıflandırılmamış'];
                $ec ??= ['name' => $cat !== '' ? $cat : 'Sınıflandırılmamış', 'group' => $grp, 'amount' => 0, 'count' => 0];
                $ec['amount'] += $amount; $ec['count']++; unset($ec);
                $catSeries[$d][$grp] = ($catSeries[$d][$grp] ?? 0) + $amount;
                if (($e['source'] ?? '') === 'Personel girişi') $staffEntries++;
            }
        });
        $supplier = ['cur' => 0, 'prev' => 0]; $supplierSeries = [];
        $stream('payments', function (array $p) use (&$supplier, &$supplierSeries, &$expenseSeries, &$bb, $bbRow, $siteOf, $inSite, $money, $from, $to, $prevFrom, $prevTo) {
            if (!$inSite($p)) return;
            $d = (string)($p['date'] ?? ''); $amount = $money($p['amount'] ?? '0');
            if ($d >= $from && $d <= $to) { $supplier['cur'] += $amount; $supplierSeries[$d] = ($supplierSeries[$d] ?? 0) + $amount; $bb[$siteOf($p)] ??= $bbRow(); $bb[$siteOf($p)]['supplier'] += $amount; }
            elseif ($d >= $prevFrom && $d <= $prevTo) $supplier['prev'] += $amount;
        });

        // ── Ziyaret: satış, muayene ve tamamlanan randevu günleri (müşteri bazında)
        $examsCount = 0; $apptStats = ['total' => 0, 'done' => 0, 'noshow' => 0, 'cancel' => 0, 'waiting' => 0, 'online' => 0];
        $apptStaff = []; $apptWeek = array_fill(0, 7, [0, 0, 0]); $apptReasons = []; $examStaff = []; $apptHeat = [];
        $clinical = ['seen' => [], 'exams' => [], 'care' => [], 'careSpecies' => [], 'overdue' => 0, 'treatments' => 0, 'diag' => [],
            'vacc' => [], 'vaccSpecies' => [], 'vaccDone' => 0, 'vaccOverdue' => 0, 'vaccDue30' => 0, 'overdueKinds' => [], 'surgeries' => 0, 'stays' => 0, 'labs' => 0];
        $stream('exams', function (array $x) use (&$customers, &$staff, &$examsCount, &$bb, &$clinical, $bbRow, $siteOf, $inSite, $patients, $from, $to) {
            if (!$inSite($x)) return;
            $d = (string)($x['date'] ?? ''); if ($d < $from || $d > $to) return;
            $examsCount++;
            $pid = (string)($x['patient'] ?? ''); $sp = $patients[$pid]['species'] ?? 'Belirtilmemiş';
            if ($pid !== '') $clinical['seen'][$pid] = true;
            $clinical['exams'][$sp] = ($clinical['exams'][$sp] ?? 0) + 1; $bb[$siteOf($x)] ??= $bbRow(); $bb[$siteOf($x)]['exams']++;
            $owner = $patients[(string)($x['patient'] ?? '')]['owner'] ?? '';
            if ($owner !== '') { $c = &$customers[$owner]; $c ??= ['id' => $owner, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'days' => [], 'last' => '']; $c['days'][$d] = true; if ($d > $c['last']) $c['last'] = $d; unset($c); }
            $who = trim((string)($x['clinician'] ?? ''));
            if ($who !== '') { $st = &$staff[$who]; $st ??= ['name' => $who, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'services' => 0, 'products' => 0, 'exams' => 0, 'appointments' => 0, 'clients' => []]; $st['exams']++; unset($st); }
            $dg = trim(mb_substr((string)($x['title'] ?? ''), 0, 80, 'UTF-8'));
            if ($dg !== '') { $clinical['diag'][$dg] = ($clinical['diag'][$dg] ?? 0) + 1; }
        });
        $stream('appointments', function (array $a) use (&$customers, &$staff, &$apptStats, &$apptStaff, &$apptWeek, &$apptReasons, &$apptHeat, &$bb, $bbRow, $siteOf, $inSite, $from, $to) {
            if (!$inSite($a)) return;
            $d = (string)($a['date'] ?? ''); if ($d < $from || $d > $to) return;
            $status = (string)($a['status'] ?? '');
            // Rapor Merkezi: personel ve gün bazında randevu sonucu, randevu nedeni, web/online randevu payı.
            $col = in_array($status, ['Tamamlandı', 'Muayenede'], true) ? 'done' : ($status === 'Gelmedi' ? 'noshow' : ($status === 'İptal' ? 'cancel' : 'waiting'));
            if ($col === 'waiting') $apptStats['waiting']++;
            if (($a['source'] ?? '') !== '' && stripos((string)$a['source'], 'web') !== false) $apptStats['online']++;
            $aw = trim((string)($a['clinician'] ?? '')) ?: 'Atanmamış';
            $apptStaff[$aw] ??= ['name' => $aw, 'total' => 0, 'done' => 0, 'noshow' => 0, 'cancel' => 0, 'waiting' => 0];
            $apptStaff[$aw]['total']++; $apptStaff[$aw][$col]++;
            $wd = (int)date('N', strtotime($d)) - 1; $apptWeek[$wd][0]++; if ($col === 'done') $apptWeek[$wd][1]++; if ($col === 'noshow') $apptWeek[$wd][2]++;
            $rs = trim(mb_substr((string)($a['service'] ?? $a['type'] ?? $a['reason'] ?? ''), 0, 60, 'UTF-8'));
            if ($rs !== '') $apptReasons[$rs] = ($apptReasons[$rs] ?? 0) + 1;
            if ($col !== 'cancel' && preg_match('/\A(\d{1,2}):\d{2}/', (string)($a['time'] ?? ''), $tm) && (int)$tm[1] < 24) { $hk = $wd.':'.(int)$tm[1]; $apptHeat[$hk] = ($apptHeat[$hk] ?? 0) + 1; }
            $apptStats['total']++; $bb[$siteOf($a)] ??= $bbRow(); $bb[$siteOf($a)]['appointments']++;
            if (in_array($status, ['Tamamlandı', 'Muayenede'], true)) $bb[$siteOf($a)]['apptDone']++;
            if (in_array($status, ['Tamamlandı', 'Muayenede'], true)) $apptStats['done']++;
            elseif ($status === 'Gelmedi') $apptStats['noshow']++;
            elseif ($status === 'İptal') $apptStats['cancel']++;
            $client = (string)($a['client'] ?? '');
            if ($client !== '' && in_array($status, ['Tamamlandı', 'Muayenede'], true)) { $c = &$customers[$client]; $c ??= ['id' => $client, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'days' => [], 'last' => '']; $c['days'][$d] = true; if ($d > $c['last']) $c['last'] = $d; unset($c); }
            $who = trim((string)($a['clinician'] ?? ''));
            if ($who !== '') { $st = &$staff[$who]; $st ??= ['name' => $who, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'services' => 0, 'products' => 0, 'exams' => 0, 'appointments' => 0, 'clients' => []]; $st['appointments']++; unset($st); }
        });

        // Klinik hasta raporu: tamamlanan aşı/parazit/kontrol uygulamaları ve tedaviler (dönem içi), geciken planlı uygulamalar (bugün itibarıyla).
        $today = date('Y-m-d');
        $stream('followups', function (array $f) use (&$clinical, $inSite, $patients, $from, $to, $today) {
            if (!$inSite($f)) return;
            $status = (string)($f['status'] ?? ''); $pid = (string)($f['patient'] ?? '');
            $isVac = mb_strtolower((string)($f['kind'] ?? ''), 'UTF-8') === 'aşı';
            if ($status === 'Planlandı' && !($patients[$pid]['dead'] ?? false)) {
                $pd = (string)($f['date'] ?? '');
                if ($pd !== '' && $pd >= $today && $pd <= date('Y-m-d', strtotime($today) + 30 * 86400) && $isVac) $clinical['vaccDue30']++;
            }
            if ($status === 'Planlandı' && (string)($f['date'] ?? '') !== '' && (string)$f['date'] < $today && !($patients[$pid]['dead'] ?? false)) {
                $clinical['overdue']++; if ($isVac) $clinical['vaccOverdue']++;
                $ok = (string)($f['kind'] ?? '') ?: 'Diğer'; $clinical['overdueKinds'][$ok] = ($clinical['overdueKinds'][$ok] ?? 0) + 1;
                return;
            }
            $done = substr((string)($f['done'] ?? ''), 0, 10) ?: ($status === 'Tamamlandı' ? (string)($f['date'] ?? '') : '');
            if ($status !== 'Tamamlandı' || $done < $from || $done > $to) return;
            $kind = (string)($f['kind'] ?? '') ?: 'Diğer'; $sp = $patients[$pid]['species'] ?? 'Belirtilmemiş';
            $clinical['care'][$kind] = ($clinical['care'][$kind] ?? 0) + 1;
            $clinical['careSpecies'][$sp] = ($clinical['careSpecies'][$sp] ?? 0) + 1;
            if ($isVac) {
                $vn = trim(mb_substr((string)($f['title'] ?? ''), 0, 60, 'UTF-8')) ?: 'Aşı';
                $clinical['vaccDone']++; $clinical['vacc'][$vn] = ($clinical['vacc'][$vn] ?? 0) + 1; $clinical['vaccSpecies'][$sp] = ($clinical['vaccSpecies'][$sp] ?? 0) + 1;
            }
            if ($pid !== '') $clinical['seen'][$pid] = true;
        });
        $stream('treatments', function (array $t) use (&$clinical, $inSite, $from, $to) {
            if (!$inSite($t) || ($t['status'] ?? '') === 'İptal') return;
            $d = (string)($t['date'] ?? ''); if ($d < $from || $d > $to) return;
            $clinical['treatments']++; $pid = (string)($t['patient'] ?? ''); if ($pid !== '') $clinical['seen'][$pid] = true;
        });
        foreach (['surgeries' => 'surgeries', 'stays' => 'stays', 'labs' => 'labs'] as $coll => $ck) {
            $stream($coll, function (array $r) use (&$clinical, $ck, $inSite, $from, $to) {
                if (!$inSite($r) || ($r['status'] ?? '') === 'İptal') return;
                $d = substr((string)($r['date'] ?? $r['start'] ?? $r['admitted'] ?? ''), 0, 10); if ($d < $from || $d > $to) return;
                $clinical[$ck]++;
            });
        }

        // ── Sonuçlar
        $kpi = static function (array $b, int $expense, int $income, int $cashIn, int $supplier, int $writeOff): array {
            $gross = $b['net'] - $b['cost'];
            return ['revenue' => $b['revenue'], 'net' => $b['net'], 'vat' => $b['vat'], 'cost' => $b['cost'], 'grossProfit' => $gross,
                'margin' => $b['net'] > 0 ? round($gross * 100 / $b['net'], 1) : 0.0, 'expenses' => $expense, 'otherIncome' => $income,
                'netProfit' => $gross - $expense + $income, 'count' => $b['count'], 'avgTicket' => $b['count'] ? intdiv($b['revenue'], $b['count']) : 0,
                'cashIn' => $cashIn + $income, 'cashOut' => $expense + $supplier, 'supplierPayments' => $supplier, 'writeOffs' => $writeOff, 'costUnknown' => $b['costUnknown']];
        };
        $cur = $kpi($sum['cur'], $expenses['cur'], $income['cur'], $cashIn['cur'], $supplier['cur'], $writeOffs['cur']);
        $prev = $kpi($sum['prev'], $expenses['prev'], $income['prev'], $cashIn['prev'], $supplier['prev'], $writeOffs['prev']);
        // Tahsilat esası: dönemde yapılıp henüz parası alınmamış satış tutarı (ciroda değil, açık alacakta).
        $cur['unpaidSales'] = $unpaid['cur']; $prev['unpaidSales'] = $unpaid['prev']; $cur['basis'] = 'cash';
        $cur['purchases'] = $purchasesIn; $prev['purchases'] = $purchasesPrev;
        $newClients = 0; foreach ($periodClients as $id => $_) if (($firstSale[$id] ?? '') >= $from) $newClients++;
        $cur['customers'] = count($periodClients); $cur['newCustomers'] = $newClients; $cur['returningCustomers'] = count($periodClients) - $newClients;
        $cur['exams'] = $examsCount; $cur['appointments'] = $apptStats;

        $itemRows = [];
        foreach ($items as $it) {
            $it['profit'] = $it['net'] - $it['cost'];
            $it['margin'] = $it['net'] > 0 ? round($it['profit'] * 100 / $it['net'], 1) : 0.0;
            $it['customers'] = count($it['clients']); unset($it['clients']);
            $it['qty'] = round($it['qty'], 2);
            $itemRows[] = $it;
        }
        $top = static function (array $rows, string $by, int $limit = self::LIMIT): array { usort($rows, static fn($a, $b) => $b[$by] <=> $a[$by]); return array_slice($rows, 0, $limit); };
        $productRows = array_values(array_filter($itemRows, static fn($r) => $r['kind'] === 'product'));
        $serviceRows = array_values(array_filter($itemRows, static fn($r) => $r['kind'] === 'service'));
        $customerRows = [];
        foreach ($customers as $c) {
            $info = $clients[$c['id']] ?? null;
            $customerRows[] = ['id' => $c['id'], 'name' => $info['name'] ?? 'Silinmiş müşteri', 'phone' => $info['phone'] ?? '', 'revenue' => $c['revenue'], 'profit' => $c['profit'],
                'count' => $c['count'], 'visits' => count($c['days']), 'last' => $c['last'], 'debt' => $debtors[$c['id']] ?? 0, 'avgTicket' => $c['count'] ? intdiv($c['revenue'], $c['count']) : 0];
        }
        $debtorRows = [];
        foreach ($debtors as $id => $amount) $debtorRows[] = ['id' => $id, 'name' => $clients[$id]['name'] ?? 'Silinmiş müşteri', 'phone' => $clients[$id]['phone'] ?? '', 'debt' => $amount];
        $staffRows = [];
        $siteName = static fn(string $k): string => $branchNames[$k] ?? 'Diğer';
        // Personel defteri (satış tarihi esaslı): kesilen satış, hizmet/ürün payı, tahsil edilen ve kalan. Prim raporuyla aynı tabandır.
        foreach ($staffBook as $who => $sb) {
            $staff[$who] ??= ['name' => $who, 'revenue' => 0, 'profit' => 0, 'count' => 0, 'services' => 0, 'products' => 0, 'exams' => 0, 'appointments' => 0, 'clients' => []];
            foreach ($sb['sites'] as $k => $v) { $staff[$who]['sites'][$k] ??= ['revenue' => 0, 'profit' => 0, 'count' => 0]; $staff[$who]['sites'][$k] += self::bookFields($v); }
            $staff[$who] += self::bookFields($sb);
        }
        foreach ($staff as $s) {
            $s += self::bookFields([]);
            $s['customers'] = count($s['clients']); unset($s['clients']); $s['avgTicket'] = $s['count'] ? intdiv($s['revenue'], $s['count']) : 0;
            $per = [];
            foreach ($s['sites'] ?? [] as $k => $v) $per[] = ['id' => (string)$k, 'name' => $siteName((string)$k)] + $v + self::bookFields([]);
            usort($per, static fn($a, $b) => $b['revenue'] <=> $a['revenue']);
            $s['branches'] = $per; unset($s['sites']);
            $staffRows[] = $s;
        }
        $branchRows = [];
        foreach ($bb as $k => $v) {
            $v['customers'] = count($v['customers']);
            $v['netProfit'] = $v['profit'] - $v['expenses'] + $v['income'];
            $v['avgTicket'] = $v['count'] ? intdiv($v['revenue'], $v['count']) : 0;
            $branchRows[] = ['id' => (string)$k, 'name' => $siteName((string)$k)] + $v;
        }
        usort($branchRows, static fn($a, $b) => $b['revenue'] <=> $a['revenue']);

        // Zaman serisi: aralığa göre günlük / haftalık / aylık
        $grain = $days <= 45 ? 'day' : ($days <= 200 ? 'week' : 'month');
        $bucketKey = static function (string $d) use ($grain): string {
            if ($grain === 'day') return $d;
            if ($grain === 'month') return substr($d, 0, 7);
            $t = strtotime($d); return date('Y-m-d', $t - ((int)date('N', $t) - 1) * 86400);
        };
        $timeline = [];
        for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) $timeline[$bucketKey(date('Y-m-d', $t))] ??= ['key' => $bucketKey(date('Y-m-d', $t)), 'revenue' => 0, 'profit' => 0, 'count' => 0, 'collected' => 0, 'expenses' => 0, 'net' => 0, 'cost' => 0, 'income' => 0, 'supplier' => 0, 'groups' => []];
        foreach ($series as $d => [$r, $p, $n, $nt, $co]) { $k = $bucketKey($d); if (isset($timeline[$k])) { $timeline[$k]['revenue'] += $r; $timeline[$k]['profit'] += $p; $timeline[$k]['count'] += $n; $timeline[$k]['net'] += $nt; $timeline[$k]['cost'] += $co; } }
        foreach ($incomeSeries as $d => $v) { $k = $bucketKey($d); if (isset($timeline[$k])) $timeline[$k]['income'] += $v; }
        foreach ($supplierSeries as $d => $v) { $k = $bucketKey($d); if (isset($timeline[$k])) $timeline[$k]['supplier'] += $v; }
        foreach ($catSeries as $d => $gs) { $k = $bucketKey($d); if (isset($timeline[$k])) foreach ($gs as $g => $v) $timeline[$k]['groups'][$g] = ($timeline[$k]['groups'][$g] ?? 0) + $v; }
        foreach ($collectionSeries as $d => $v) { $k = $bucketKey($d); if (isset($timeline[$k])) $timeline[$k]['collected'] += $v; }
        foreach ($expenseSeries as $d => $v) { $k = $bucketKey($d); if (isset($timeline[$k])) $timeline[$k]['expenses'] += $v; }
        foreach ($timeline as &$tl) { $tl['netProfit'] = $tl['profit'] - $tl['expenses'] + $tl['income']; $tl['sales'] = 0; $tl['salesCount'] = 0; $tl['salesProfit'] = 0; } unset($tl);
        foreach ($salesSeries as $d => [$g, $n, $pf]) { $k = $bucketKey($d); if (isset($timeline[$k])) { $timeline[$k]['sales'] += $g; $timeline[$k]['salesCount'] += $n; $timeline[$k]['salesProfit'] += $pf; } }
        $daily = []; foreach ($salesSeries as $d => [$g, $n]) $daily[$d] = ['sales' => $g, 'count' => $n];
        foreach ($series as $d => [$r]) { $daily[$d] ??= ['sales' => 0, 'count' => 0]; $daily[$d]['revenue'] = $r; }
        ksort($daily);

        // Stok: eldeki stok değeri ve dönemde hiç satılmayan stoklu ürünler
        $stockValue = $lotValue; $idle = [];
        foreach ($products as $id => $p) {
            if ($p['service'] || $p['archived'] || !$p['track']) continue;
            $qty = $lotStock[$id] ?? $p['stock'];
            if (!isset($lotStock[$id])) $stockValue += (int)round(($unitCost[$id] ?? 0) * max(0, $qty));
            if ($qty > 0 && !isset($soldProducts[$id])) $idle[] = ['id' => $id, 'name' => $p['name'], 'stock' => round($qty, 2), 'value' => (int)round(($unitCost[$id] ?? 0) * $qty), 'price' => $p['price']];
        }

        // Hasta profili: dönemde görülen hastalar (muayene, uygulama veya tedavi) ve dönemde kaydolan yeni hastalar; türe, yaşa, cinsiyete, ırka göre.
        $spRows = []; $ages = ['0–1' => 0, '1–3' => 0, '3–7' => 0, '7–10' => 0, '10+' => 0, '?' => 0]; $sexes = []; $breeds = []; $newCount = 0; $alive = 0;
        foreach ($patients as $pid => $pt) {
            $sp = $pt['species']; $isNew = $pt['reg'] !== '' && $pt['reg'] >= $from && $pt['reg'] <= $to; $isSeen = isset($clinical['seen'][$pid]);
            if ($pt['merged']) continue; // birleştirilmiş mükerrer kayıt sayılmaz
            if (!$pt['dead']) $alive++;
            if (!$isNew && !$isSeen) continue;
            $row = &$spRows[$sp]; $row ??= ['name' => $sp, 'active' => 0, 'new' => 0, 'exams' => $clinical['exams'][$sp] ?? 0, 'care' => $clinical['careSpecies'][$sp] ?? 0, 'revenue' => $species[$sp][0] ?? 0];
            if ($isSeen) $row['active']++; if ($isNew) { $row['new']++; $newCount++; } unset($row);
            if (!$isSeen) continue;
            $age = $pt['birth'] !== '' && strtotime($pt['birth']) ? (strtotime($to) - strtotime($pt['birth'])) / 31557600 : null;
            $ages[$age === null || $age < 0 ? '?' : ($age < 1 ? '0–1' : ($age < 3 ? '1–3' : ($age < 7 ? '3–7' : ($age < 10 ? '7–10' : '10+'))))]++;
            $sx = in_array($pt['sex'], ['Dişi', 'Erkek'], true) ? $pt['sex'] : 'Belirtilmemiş'; $sexes[$sx] = ($sexes[$sx] ?? 0) + 1;
            if ($pt['breed'] !== '') { $bk = $sp.' · '.$pt['breed']; $breeds[$bk] = ($breeds[$bk] ?? 0) + 1; }
        }
        foreach ($clinical['exams'] as $sp => $n) $spRows[$sp] ??= ['name' => $sp, 'active' => 0, 'new' => 0, 'exams' => $n, 'care' => $clinical['careSpecies'][$sp] ?? 0, 'revenue' => $species[$sp][0] ?? 0];
        $spRows = array_values($spRows); usort($spRows, static fn($a, $b) => [$b['active'], $b['new']] <=> [$a['active'], $a['new']]);
        arsort($breeds); $breedRows = []; foreach (array_slice($breeds, 0, 12, true) as $k => $n) $breedRows[] = ['name' => $k, 'count' => $n];
        $careRows = []; foreach ($clinical['care'] as $k => $n) $careRows[] = ['name' => $k, 'count' => $n]; usort($careRows, static fn($a, $b) => $b['count'] <=> $a['count']);
        $ageRows = []; foreach ($ages as $k => $n) if ($k !== '?' || $n) $ageRows[] = ['name' => $k, 'count' => $n];
        $sexRows = []; foreach ($sexes as $k => $n) $sexRows[] = ['name' => $k, 'count' => $n];
        $patientReport = ['active' => count($clinical['seen']), 'new' => $newCount, 'registered' => $alive, 'exams' => $examsCount, 'treatments' => $clinical['treatments'],
            'overdue' => $clinical['overdue'], 'species' => array_slice($spRows, 0, 20), 'ages' => $ageRows, 'sexes' => $sexRows, 'breeds' => $breedRows, 'care' => $careRows];

        $methodRows = []; foreach ($methods as $m => $v) $methodRows[] = ['name' => $m, 'amount' => $v];
        // Müşteri ömrü: bugüne kadarki toplam satış; 90–365 gündür gelmeyen değerli müşteriler (geri kazanım listesi).
        $lapsed = []; $cut1 = date('Y-m-d', strtotime($to) - 90 * 86400); $cut2 = date('Y-m-d', strtotime($to) - 365 * 86400);
        foreach ($lastSale as $cid => $ld) if ($ld < $cut1 && $ld >= $cut2) $lapsed[] = ['id' => (string)$cid, 'name' => $clients[$cid]['name'] ?? 'Silinmiş müşteri', 'phone' => $clients[$cid]['phone'] ?? '', 'last' => $ld, 'life' => $life[$cid] ?? 0, 'debt' => $debtors[$cid] ?? 0];
        usort($lapsed, static fn($a, $b) => $b['life'] <=> $a['life']);
        $freq = ['1' => 0, '2' => 0, '3–5' => 0, '6+' => 0];
        foreach ($customers as $c) { $v = count($c['days']); if (!$v) continue; $freq[$v === 1 ? '1' : ($v === 2 ? '2' : ($v <= 5 ? '3–5' : '6+'))]++; }
        $regNew = 0; foreach ($clients as $c) { $rg = substr((string)$c['registered'], 0, 10); if ($rg !== '' && $rg >= $from && $rg <= $to) $regNew++; }
        $heatRows = []; foreach ($heat as $hk => [$n, $v]) { [$wd, $hr] = array_map('intval', explode(':', $hk)); $heatRows[] = [$wd, $hr, $n, $v]; }
        $apptStaffRows = array_values($apptStaff); usort($apptStaffRows, static fn($a, $b) => $b['total'] <=> $a['total']);
        $apptHeatRows = []; foreach ($apptHeat as $hk => $n) { [$wd, $hr] = array_map('intval', explode(':', $hk)); $apptHeatRows[] = [$wd, $hr, $n]; }
        $apptWeekRows = []; foreach ($apptWeek as $i => [$t, $dn, $ns]) $apptWeekRows[] = ['name' => ['Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi', 'Pazar'][$i], 'total' => $t, 'done' => $dn, 'noshow' => $ns];
        arsort($apptReasons); $reasonRows = []; foreach (array_slice($apptReasons, 0, 15, true) as $k => $n) $reasonRows[] = ['name' => (string)$k, 'count' => $n];
        $toRows = static function (array $m, int $lim = 20): array { arsort($m); $o = []; foreach (array_slice($m, 0, $lim, true) as $k => $n) $o[] = ['name' => (string)$k, 'count' => $n]; return $o; };
        $patientReport += ['vaccines' => ['done' => $clinical['vaccDone'], 'overdue' => $clinical['vaccOverdue'], 'due30' => $clinical['vaccDue30'], 'byName' => $toRows($clinical['vacc']), 'bySpecies' => $toRows($clinical['vaccSpecies'])],
            'examTypes' => $toRows($clinical['diag'], 15), 'overdueKinds' => $toRows($clinical['overdueKinds'], 10),
            'surgeries' => $clinical['surgeries'], 'stays' => $clinical['stays'], 'labs' => $clinical['labs']];
        $ledgerOut = ['cur' => $ledger['cur'] + ['cancelled' => $cancelled['cur'][0], 'cancelledAmount' => $cancelled['cur'][1]], 'prev' => $ledger['prev'] + ['cancelled' => $cancelled['prev'][0], 'cancelledAmount' => $cancelled['prev'][1]]];
        foreach (['cur', 'prev'] as $lk) { $lg = &$ledgerOut[$lk]; $lg['profit'] = $lg['net'] - $lg['cost']; $lg['avg'] = $lg['count'] ? intdiv($lg['gross'], $lg['count']) : 0; $lg['qty'] = round($lg['qty'], 2); unset($lg); }
        // Ciro köprüsü: dönem satışı → ciro (tahsilat esası) → kasa girişi. Her sayfadaki farkın kaynağı tek bakışta görünür.
        $bridgeOut = $bridge + ['sales' => $ledger['cur']['gross'], 'unpaidOfPeriod' => max(0, $ledger['cur']['gross'] - $bridge['fromPeriod']),
            'revenue' => $cur['revenue'], 'collections' => $cashIn['cur'], 'unmatched' => $cashIn['cur'] - $cur['revenue'], 'otherIncome' => $income['cur'], 'cashIn' => $cur['cashIn']];
        $speciesRows = []; foreach ($species as $k => [$v, $n]) $speciesRows[] = ['name' => $k, 'revenue' => $v, 'count' => $n];
        $expenseRows = []; foreach ($expenseGroups as $k => [$v, $n]) $expenseRows[] = ['name' => $k, 'amount' => $v, 'count' => $n];
        $names = ['Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi', 'Pazar'];
        $weekRows = []; foreach ($weekday as $i => [$v, $n]) $weekRows[] = ['name' => $names[$i], 'revenue' => $v, 'count' => $n];

        return [
            'branches' => array_keys($allowedBranches),
            'branchBreakdown' => $branchRows,
            'kpi' => $cur, 'previous' => $prev, 'grain' => $grain, 'timeline' => array_values($timeline),
            'products' => ['byRevenue' => $top($productRows, 'revenue'), 'byProfit' => $top($productRows, 'profit'), 'byQty' => $top($productRows, 'qty'), 'total' => count($productRows)],
            'services' => ['byRevenue' => $top($serviceRows, 'revenue'), 'byProfit' => $top($serviceRows, 'profit'), 'byQty' => $top($serviceRows, 'count'), 'total' => count($serviceRows)],
            'customers' => ['byRevenue' => $top($customerRows, 'revenue'), 'byProfit' => $top($customerRows, 'profit'), 'byVisits' => $top($customerRows, 'visits'), 'total' => count($customerRows)],
            'staff' => $top($staffRows, 'revenue', 50),
            'staffPending' => $staffPending,
            'debt' => ['total' => $receivableTotal, 'aging' => $receivables, 'top' => $top($debtorRows, 'debt', 50), 'count' => count($debtorRows)],
            'methods' => $top($methodRows, 'amount', 20), 'species' => $top($speciesRows, 'revenue', 20), 'weekday' => $weekRows,
            'expenseGroups' => $top($expenseRows, 'amount', 30),
            'expenseCategories' => $top(array_values($expenseCats), 'amount', 80),
            'staffExpenseEntries' => $staffEntries,
            'patients' => $patientReport,
            'stock' => ['value' => $stockValue, 'idle' => $top($idle, 'value', 50), 'idleCount' => count($idle)],
            'ledger' => $ledgerOut, 'bridge' => $bridgeOut, 'daily' => $daily, 'heat' => $heatRows,
            'appointments' => ['byStaff' => array_slice($apptStaffRows, 0, 40), 'byWeekday' => $apptWeekRows, 'reasons' => $reasonRows, 'heat' => $apptHeatRows],
            'clientsExtra' => ['lapsed' => array_slice($lapsed, 0, 60), 'lapsedCount' => count($lapsed), 'frequency' => $freq, 'registered' => $regNew],
        ];
    }

    private static function bucket(): array { return ['revenue' => 0, 'net' => 0, 'vat' => 0, 'cost' => 0, 'count' => 0, 'costUnknown' => 0]; }
    private static function ledgerRow(): array { return ['gross' => 0, 'net' => 0, 'vat' => 0, 'cost' => 0, 'count' => 0, 'qty' => 0.0, 'discount' => 0, 'collected' => 0, 'open' => 0, 'service' => 0, 'product' => 0, 'costUnknown' => 0, 'walkIn' => 0]; }
    /** Personel defteri alanları (satış tarihi esaslı); eksik olanlar 0. */
    private static function bookFields(array $b): array
    {
        return ['sales' => (int)($b['gross'] ?? 0), 'salesCount' => (int)($b['count'] ?? 0), 'serviceSales' => (int)($b['service'] ?? 0), 'productSales' => (int)($b['product'] ?? 0),
            'collectedSales' => (int)($b['collected'] ?? 0), 'openSales' => (int)($b['open'] ?? 0), 'salesProfit' => (int)($b['profit'] ?? 0)];
    }
    private static function blank(): array { return ['kpi' => null]; }
}
