<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Gider defteri: kira, fatura, personel, araç, resmi/mali ve klinik işletme giderleri kategorili girilir.
 *
 * - Giderler klinik çalışma alanındaki "expenses" (Gelir ve gider kayıtları) listesine yazılır; böylece Kasa, Kasalar ve gün
 *   sonu, Raporlar, İşletme analizi ve Patron ekranı aynı kaydı kendiliğinden görür (ayrı bir defter yok, çift sayım yok).
 * - Personel (Kasa ve Muhasebe yetkisi olmasa da) gider GİREBİLİR; kayıt sunucuda tek satır olarak eklenir. Personel yalnız
 *   kendi girdiği son kayıtları görür; tüm giderleri, toplamları ve analizi yalnız Kasa ve Muhasebe okuma yetkisi olanlar
 *   (bayi yöneticisi = patron, şube yöneticisi, yetkili personel) görür. Bu ayrım istemcide değil burada uygulanır.
 * - Aynı istek kimliğiyle gelen ikinci gönderim (çift tıklama, ağ tekrarı, eşzamanlı süreçler) yeni satır açmaz.
 */
final class ExpenseBook
{
    /** Grup => kategoriler. İstemcideki (public/accounting.js) liste ile birebir aynı olmalıdır. */
    public const GROUPS = [
        'Sabit giderler' => ['Kira', 'Aidat / site gideri', 'İşyeri sigortası', 'Kredi / leasing taksiti', 'Yazılım ve abonelikler'],
        'Faturalar' => ['Elektrik', 'Su', 'Doğalgaz', 'İnternet', 'Telefon / GSM', 'Isınma yakıtı (kömür, odun, fuel-oil)'],
        'Personel' => ['Maaş', 'SGK primi', 'Muhtasar ve stopaj', 'Prim / ikramiye', 'Yemek', 'Servis / ulaşım', 'Eğitim ve kongre', 'İş kıyafeti'],
        'Araç' => ['Yakıt (araç)', 'Araç bakım / onarım', 'Lastik', 'Otopark / köprü / otoyol', 'MTV ve muayene', 'Araç sigortası (kasko / trafik)'],
        'Resmi ve mali' => ['Muhasebe / mali müşavir', 'Vergi (KDV, geçici vergi)', 'Belediye / ruhsat harçları', 'Meslek odası aidatı', 'Noter ve harçlar', 'Banka ve POS komisyonu'],
        'Klinik işletme' => ['Tıbbi sarf malzeme', 'Laboratuvar dış hizmet', 'Tıbbi atık bertarafı', 'Temizlik', 'Cihaz bakım ve kalibrasyon', 'Kırtasiye ve baskı', 'Mutfak / çay-kahve', 'Tedarikçi faturası ödemesi'],
        'Pazarlama' => ['Reklam (internet / sosyal medya)', 'Basılı reklam / tabela', 'Web sitesi ve alan adı', 'Sponsorluk / etkinlik'],
        'Bina ve demirbaş' => ['Tadilat / onarım', 'Demirbaş alımı', 'Güvenlik / alarm'],
        'Diğer' => ['Diğer gider'],
    ];
    /** Gider dışı (kasaya giren) gelir kategorileri: satış/tahsilat dışındaki gelirler. */
    public const INCOME = ['Diğer gelir', 'Kira geliri', 'Faiz / kur geliri', 'Teşvik / hibe', 'İade / tazminat'];
    public const METHODS = ['Nakit', 'Kart', 'Havale', 'Diğer'];
    public const VAT = ['0', '1', '10', '20'];
    private const OWN_DAYS = 60;

    public function __construct(private readonly PDO $db) {}

    public static function groupOf(string $category): ?string
    {
        foreach (self::GROUPS as $group => $list) if (in_array($category, $list, true)) return $group;
        return in_array($category, self::INCOME, true) ? 'Gelir' : null;
    }

    private static function access(array $actor): void
    {
        if (!in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) || ($actor['partner_id'] ?? '') === '' || ($actor['account_id'] ?? '') === '') {
            throw new RuntimeException('Gider girişi yalnız klinik ekibine açıktır.', 403);
        }
    }

    /** Tüm giderleri ve analizi görme: Kasa ve Muhasebe okuma yetkisi (patron, şube yöneticisi, yetkili personel). */
    public static function canView(array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['dealer', 'branch', 'staff'], true) && ClinicAccess::allowed($actor, 'expenses');
    }

    private static function text(mixed $v, int $max): string
    {
        $s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($v ?? '')) ?? '');
        return mb_substr($s, 0, $max, 'UTF-8');
    }

    /** "1.250,50" / "1250.50" / "2.400" → kuruş. */
    public static function cents(mixed $v): int
    {
        $s = str_replace([' ', '₺', 'TL'], '', trim((string)($v ?? '')));
        if ($s === '') throw new RuntimeException('Tutarı girin.', 422);
        if (str_contains($s, ',')) $s = str_replace(['.', ','], ['', '.'], $s);
        elseif (preg_match('/\A\d{1,3}(\.\d{3})+\z/', $s)) $s = str_replace('.', '', $s);
        if (!preg_match('/\A\d{1,8}(\.\d{1,2})?\z/', $s)) throw new RuntimeException('Tutar geçersiz.', 422);
        $parts = explode('.', $s);
        $c = (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
        if ($c <= 0) throw new RuntimeException('Tutar sıfırdan büyük olmalı.', 422);
        if ($c > 1_000_000_000) throw new RuntimeException('Tutar sınırı aşıldı (en fazla 10.000.000 ₺).', 422);
        return $c;
    }

    private static function today(int $now): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
    }

    /** Personelin şubesi (veya bayi yöneticisinin seçtiği şube): [kayıt şubesi, girildiği şube]. */
    private static function branchOf(array $actor, object $state, string $requested): array
    {
        $want = ($actor['role'] ?? '') === 'dealer' ? $requested : (string)($actor['branch_id'] ?? '');
        $active = array_values(array_filter($state->branches ?? [], static fn($b) => ($b->status ?? '') !== 'Pasif'));
        if ($want === '' && ($actor['role'] ?? '') === 'dealer' && count($active) === 1) $want = (string)$active[0]->id;
        foreach ($active as $b) if ((string)$b->id === $want) return [((string)($b->sharedWith ?? '')) ?: (string)$b->id, (string)$b->id];
        throw new RuntimeException($want === '' ? 'Şube seçin.' : 'Şube bulunamadı veya pasif.', 422);
    }

    private static function who(array $actor): string
    {
        return self::text(($actor['name'] ?? '') ?: ($actor['identifier'] ?? ''), 120);
    }

    /** Gelen isteği doğrulanmış gider satırına çevirir. */
    public static function row(array $actor, object $b, string $dataBranch, string $site, int $now): object
    {
        $type = ($b->type ?? 'Gider') === 'Gelir' ? 'Gelir' : 'Gider';
        $category = self::text($b->category ?? '', 80);
        $group = self::groupOf($category);
        if ($group === null || ($type === 'Gelir') !== ($group === 'Gelir')) throw new RuntimeException('Gider kategorisini listeden seçin.', 422);
        $today = self::today($now);
        $date = (string)($b->date ?? '') ?: $today;
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new RuntimeException('Tarih geçersiz.', 422);
        if ($date > $today) throw new RuntimeException('İleri tarihli gider girilemez; ödendiği gün girin.', 422);
        $manager = in_array($actor['role'] ?? '', ['dealer', 'branch'], true) || self::canView($actor);
        if (!$manager && $date < date('Y-m-d', strtotime($today.' -31 days'))) throw new RuntimeException('Personel en fazla 31 gün önceki gideri girebilir; daha eskisi için yöneticinize başvurun.', 422);
        $method = (string)($b->method ?? 'Nakit');
        if (!in_array($method, self::METHODS, true)) throw new RuntimeException('Ödeme yöntemini seçin.', 422);
        $cents = self::cents($b->amount ?? '');
        $vat = (string)($b->vatRate ?? '');
        if ($vat !== '' && !in_array($vat, self::VAT, true)) throw new RuntimeException('KDV oranı geçersiz.', 422);
        $period = (string)($b->period ?? '');
        if ($period !== '' && !preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $period)) throw new RuntimeException('Dönem (ay) geçersiz.', 422);
        $num = static function (mixed $v, float $max, string $msg): string {
            $s = str_replace(',', '.', trim((string)($v ?? '')));
            if ($s === '') return '';
            if (!is_numeric($s) || (float)$s < 0 || (float)$s > $max) throw new RuntimeException($msg, 422);
            return rtrim(rtrim(number_format((float)$s, 2, '.', ''), '0'), '.');
        };
        $note = self::text($b->detail ?? '', 160);
        $row = (object)[
            'id' => bin2hex(random_bytes(16)), 'branch' => $dataBranch, 'date' => $date, 'method' => $method, 'type' => $type,
            'category' => $category, 'group' => $group,
            'detail' => $note !== '' ? $category.' · '.$note : $category,
            'amount' => intdiv($cents, 100).'.'.sprintf('%02d', $cents % 100),
        ];
        if ($site !== '' && $site !== $dataBranch) $row->site = $site;
        $opt = ['vendor' => self::text($b->vendor ?? '', 80), 'docNo' => self::text($b->docNo ?? '', 40), 'vatRate' => $vat, 'period' => $period,
            'plate' => strtoupper(self::text($b->plate ?? '', 12)), 'liters' => $num($b->liters ?? '', 100000, 'Litre geçersiz.'), 'km' => $num($b->km ?? '', 9999999, 'Kilometre geçersiz.'),
            'person' => self::text($b->person ?? '', 80), 'recurring' => ($b->recurring ?? '') === 'Evet' ? 'Evet' : ''];
        foreach ($opt as $k => $v) if ($v !== '') $row->$k = $v;
        $row->createdBy = self::who($actor);
        $row->createdById = self::text($actor['membership_id'] ?? '', 80);
        $row->createdAt = gmdate('c', $now);
        $row->source = $manager ? 'Gider defteri' : 'Personel girişi';
        $req = (string)($b->requestId ?? '');
        if (preg_match('/\A[a-f0-9]{16,64}\z/', $req)) $row->requestId = $req;
        return $row;
    }

    /** Personelin (veya yöneticinin) tek gider girişi. Aynı requestId tekrar gelirse önceki kayıt döner. */
    public function entry(array $actor, object $b, int $now): array
    {
        self::access($actor);
        $workspace = 'partner:'.$actor['partner_id'];
        $repo = new WorkspaceRepository($this->db);
        $repo->ensureAppendLog();
        for ($try = 0; $try < 4; $try++) {
            $this->db->beginTransaction();
            try {
                $lock = $this->db->prepare('SELECT revision FROM clinic_workspace WHERE user_id=? FOR UPDATE');
                $lock->execute([$workspace]);
                $revision = $lock->fetchColumn();
                if ($revision === false) throw new RuntimeException('Klinik verisi bulunamadı.', 404);
                $fast = $repo->appendable($workspace);
                $state = $fast ? (new ClinicRecords($this->db))->collections($workspace, ['expenses']) : null;
                if (!$state) { $fast = false; $data = $repo->load($workspace); $state = $data['state']; $revision = $data['revision']; }
                if (!$state) throw new RuntimeException('Klinik verisi bulunamadı.', 404);
                [$dataBranch, $site] = self::branchOf($actor, $state, (string)($b->branch ?? ''));
                $row = self::row($actor, $b, $dataBranch, $site, $now);
                if (isset($row->requestId)) foreach ($state->expenses ?? [] as $old) {
                    if (($old->requestId ?? '') === $row->requestId && ($old->createdById ?? '') === $row->createdById) {
                        $this->db->commit();
                        return ['ok' => true, 'id' => (string)$old->id, 'duplicate' => true, 'entry' => self::view($old)];
                    }
                }
                if ($fast) {
                    if (($newRevision = $repo->append($workspace, (int)$revision, 'expenses', $row)) === null) throw new \LogicException('retry');
                } else {
                    $original = unserialize(serialize($state));
                    $state->expenses[] = $row;
                    Finance::validate($original, $state);
                    if (($newRevision = $repo->save($workspace, (int)$revision, $state, $original)) === null) throw new \LogicException('retry');
                }
                // Mali defter ve denetim izi: tam kaydetme yolundaki (DealerWorkspace) satırların aynısı.
                $signed = Finance::money($row->amount) * ($row->type === 'Gider' ? -1 : 1);
                $this->db->prepare('INSERT INTO finance_entry(partner_id,branch_id,source_type,source_id,entry_date,amount_cents,account_id) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$actor['partner_id'], $row->branch, 'expenses', $row->id, $row->date, $signed, $actor['account_id'] ?? '']);
                $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action,revision) VALUES (?,?,?,?)')
                    ->execute([$actor['partner_id'], $actor['account_id'] ?? '', 'expense.entered', $newRevision]);
                $this->db->commit();
                return ['ok' => true, 'id' => $row->id, 'revision' => $newRevision, 'entry' => self::view($row)];
            } catch (\LogicException) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                usleep(random_int(20_000, 80_000));
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
        }
        throw new RuntimeException('Kayıt şu anda başka bir işlemle güncelleniyor. Birkaç saniye sonra tekrar deneyin.', 409);
    }

    private static function view(object $r): array
    {
        $keep = ['id', 'branch', 'site', 'date', 'type', 'category', 'group', 'detail', 'amount', 'method', 'vendor', 'docNo', 'vatRate', 'period', 'plate', 'liters', 'km', 'person', 'recurring', 'createdBy', 'createdAt', 'source'];
        $out = [];
        foreach ($keep as $k) if (isset($r->$k) && $r->$k !== '') $out[$k] = (string)$r->$k;
        return $out;
    }

    /** Kategori listesi + yalnız kişinin kendi girdiği son kayıtlar (toplam/başkalarının kayıtları dönmez). */
    public function mine(array $actor, int $now): array
    {
        self::access($actor);
        $workspace = 'partner:'.$actor['partner_id'];
        $state = (new ClinicRecords($this->db))->collections($workspace, ['expenses']) ?? (new WorkspaceRepository($this->db))->load($workspace)['state'];
        $me = (string)($actor['membership_id'] ?? '');
        $from = date('Y-m-d', strtotime(self::today($now).' -'.self::OWN_DAYS.' days'));
        $own = [];
        if ($me !== '' && $state) foreach ($state->expenses ?? [] as $r) {
            if (($r->createdById ?? '') === $me && (string)($r->date ?? '') >= $from) $own[] = self::view($r);
        }
        usort($own, static fn($a, $b) => [$b['date'], $b['createdAt'] ?? ''] <=> [$a['date'], $a['createdAt'] ?? '']);
        $branches = [];
        if (($actor['role'] ?? '') === 'dealer' && $state) foreach ($state->branches ?? [] as $br) if (($br->status ?? '') !== 'Pasif') $branches[] = ['id' => (string)$br->id, 'name' => (string)($br->name ?? '')];
        return ['groups' => self::GROUPS, 'income' => self::INCOME, 'methods' => self::METHODS, 'vat' => self::VAT, 'today' => self::today($now),
            'canView' => self::canView($actor), 'own' => array_slice($own, 0, 50), 'ownDays' => self::OWN_DAYS, 'branches' => $branches];
    }
}
