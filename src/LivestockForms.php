<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Büyükbaş / küçükbaş çıktı şablonları: resmî kayıt belgeleri, sürü takip çizelgeleri ve klinik formları.
 * Yalnız okur (veri yazmaz). Yerleşim ve yazdırma tarayıcıda (public/livestock-forms.js) yapılır;
 * burada şablonun ihtiyaç duyduğu kayıtlar bayi + şube yetkisiyle süzülerek hazırlanır.
 * Her çıktı "boş form" olarak da basılabilir: sahada elle doldurulup sonradan sisteme girilir.
 */
final class LivestockForms
{
    /** Şablon anahtarı => [grup, gereken kapsam]. farm: işletme seçilmeli; animal: hayvan seçilmeli; none: kapsam yok (boş form). */
    public const FORMS = [
        // Resmî kayıt belgeleri
        'ilac-defteri' => ['resmi', 'farm'], 'arinma' => ['resmi', 'farm'], 'sevk' => ['resmi', 'farm'], 'dogum-bildirim' => ['resmi', 'farm'],
        'cikis-bildirim' => ['resmi', 'farm'], 'asi-tutanak' => ['resmi', 'farm'], 'ihbar' => ['resmi', 'farm'], 'kimlik-karti' => ['resmi', 'animal'],
        // Sürü takip çizelgeleri
        'ureme' => ['suru', 'farm'], 'dogum-takvim' => ['suru', 'farm'], 'asi-takvim' => ['suru', 'farm'], 'sut-meme' => ['suru', 'farm'],
        'tartim' => ['suru', 'farm'], 'buzagi' => ['suru', 'farm'], 'sayim' => ['suru', 'farm'], 'kucukbas' => ['suru', 'farm'],
        // Klinik formları
        'muayene' => ['klinik', 'animal'], 'recete' => ['klinik', 'animal'], 'tedavi-takip' => ['klinik', 'animal'], 'meme-tirnak' => ['klinik', 'animal'],
        'numune' => ['klinik', 'farm'], 'sevk-konsultasyon' => ['klinik', 'animal'], 'nekropsi' => ['klinik', 'animal'], 'saha-ziyaret' => ['klinik', 'farm'],
    ];
    private const MAX_ROWS = 1500;

    public function __construct(private readonly PDO $db, private readonly Livestock $lv) {}

    public function get(string $p, array $a, ?string $branch, array $q): array
    {
        $kind = (string)($q['form'] ?? '');
        if ($kind === '' || $kind === 'list') return $this->catalog($p, $a, $branch);
        if (!isset(self::FORMS[$kind])) throw new RuntimeException('Form bulunamadı.', 404);
        $blank = ($q['blank'] ?? '') === '1';
        [$from, $to] = self::range((string)($q['from'] ?? ''), (string)($q['to'] ?? ''));
        $farm = null; $animal = null;
        $animalId = (string)($q['animal'] ?? '');
        $farmId = (string)($q['farm'] ?? '');
        if ($animalId !== '') { $animal = $this->lv->animal($p, $a, $animalId); $farm = $animal['farm']; unset($animal['farm']); }
        elseif ($farmId !== '') $farm = $this->lv->farm($p, $a, $farmId);
        $need = self::FORMS[$kind][1];
        if (!$blank && $need === 'animal' && !$animal) throw new RuntimeException('Bu form için hayvan seçin (ya da boş form basın).', 422);
        if (!$blank && $need === 'farm' && !$farm) throw new RuntimeException('Bu form için işletme seçin (ya da boş form basın).', 422);
        $now = Livestock::now();
        $out = [
            'form' => $kind, 'group' => self::FORMS[$kind][0], 'blank' => $blank, 'from' => $from, 'to' => $to, 'printedAt' => $now,
            'docNo' => 'BB-'.date('ymd').'-'.strtoupper(substr(hash('sha256', $p.$kind.($farm['id'] ?? '').($animal['id'] ?? '').$now), 0, 6)),
            'head' => $this->head($p, $a),
            'farm' => $farm ? self::farmOut($farm) : null,
            'animal' => $animal ? self::animalOut($animal, $farm['name'] ?? '') : null,
            'rows' => [], 'extra' => [],
        ];
        if ($blank) return $out;
        $fid = $farm['id'] ?? '';
        $aid = $animal['id'] ?? '';
        switch ($kind) {
            case 'ilac-defteri': $out['rows'] = $this->drugLog($p, $fid, $from, $to); break;
            case 'arinma': $out['rows'] = $this->withdrawals($p, $fid, $now); break;
            case 'sevk': $out['rows'] = $this->movement($p, $fid, $now); break;
            case 'dogum-bildirim': $out['rows'] = $this->births($p, $fid, $from, $to); break;
            case 'cikis-bildirim': $out['rows'] = $this->exits($p, $fid, $from, $to); break;
            case 'asi-tutanak': [$out['rows'], $out['extra']] = $this->vaccination($p, $fid, $from, $to, (string)($q['batch'] ?? '')); break;
            case 'ihbar': $out['extra'] = $this->census($p, $fid); break;
            case 'kimlik-karti': $out['extra'] = $this->animalHistory($p, $aid); break;
            case 'ureme': case 'dogum-takvim': $out['rows'] = $this->repro($p, $fid, $kind === 'dogum-takvim'); break;
            case 'asi-takvim': $out['rows'] = $this->vaccineHistory($p, $fid); $out['extra'] = $this->census($p, $fid); break;
            case 'sut-meme': $out['rows'] = $this->milkUdder($p, $fid); break;
            case 'tartim': $out['rows'] = $this->weights($p, $fid); break;
            case 'buzagi': $out['rows'] = $this->calves($p, $fid); break;
            case 'sayim': $out['rows'] = $this->inventory($p, $fid); break;
            case 'kucukbas': $out['rows'] = $this->smallRuminants($p, $fid); break;
            case 'muayene': case 'sevk-konsultasyon': case 'nekropsi': $out['extra'] = $this->animalHistory($p, $aid); break;
            case 'recete': case 'tedavi-takip': $out['rows'] = $this->plans($p, $aid); $out['extra'] = $this->animalHistory($p, $aid); break;
            case 'meme-tirnak': $out['extra'] = $this->udderHoof($p, $aid); break;
            case 'numune': $out['rows'] = $this->labs($p, $fid, $aid); break;
            case 'saha-ziyaret': $out['extra'] = $this->visitData($p, $fid, $now); break;
        }
        $out['truncated'] = count($out['rows']) >= self::MAX_ROWS;
        return $out;
    }

    /** Seçim listesi: işletmeler (yetkili şube) ve antet. Hayvan araması mevcut 'animals' görünümünden yapılır. */
    private function catalog(string $p, array $a, ?string $branch): array
    {
        [$w, $args] = $this->lv->branchSql($branch);
        $farms = $this->lv->all("SELECT f.id,f.name,f.kind,f.reg_no,f.owner_name,(SELECT COUNT(*) FROM lv_animal x WHERE x.partner_id=f.partner_id AND x.farm_id=f.id AND x.status='aktif') animals
            FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w ORDER BY f.name LIMIT 2000", [$p, ...$args]);
        foreach ($farms as &$f) $f['animals'] = (int)$f['animals'];
        return ['forms' => array_map(static fn($k, $v) => ['id' => $k, 'group' => $v[0], 'needs' => $v[1]], array_keys(self::FORMS), self::FORMS), 'farms' => $farms, 'head' => $this->head($p, $a)];
    }

    private function head(string $p, array $a): array
    {
        $h = ['name' => '', 'title' => '', 'address' => '', 'phone' => '', 'email' => '', 'web' => '', 'logo' => null];
        try { $h = (new ClinicLegal($this->db))->letterhead($p) + $h; } catch (\Throwable) {}
        $h['vet'] = Livestock::who($a);
        return $h;
    }

    private static function range(string $from, string $to): array
    {
        $ok = static fn(string $d) => preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
        $today = (new \DateTimeImmutable('today', new \DateTimeZone(Livestock::TZ)));
        $to = $ok($to) ? $to : $today->format('Y-m-d');
        $from = $ok($from) ? $from : (new \DateTimeImmutable($to))->modify('-1 year')->format('Y-m-d');
        if ($from > $to) [$from, $to] = [$to, $from];
        // En çok 3 yıl: büyük işletmede çıktı sayfa sayısı ve sorgu yükü sınırlı kalır.
        $min = (new \DateTimeImmutable($to))->modify('-3 years')->format('Y-m-d');
        return [max($from, $min), $to];
    }

    private static function farmOut(array $f): array
    {
        return ['id' => $f['id'], 'name' => $f['name'], 'kind' => Livestock::FARM_KINDS[$f['kind']] ?? (string)$f['kind'], 'regNo' => (string)$f['reg_no'],
            'owner' => (string)$f['owner_name'], 'phone' => (string)$f['phone'], 'address' => (string)$f['address'], 'lat' => $f['lat'], 'lng' => $f['lng']];
    }

    private static function animalOut(array $r, string $farm = ''): array
    {
        return ['id' => $r['id'], 'tag' => (string)$r['tag'], 'rfid' => (string)$r['rfid'], 'name' => (string)$r['name'], 'species' => (string)$r['species'],
            'speciesLabel' => Livestock::SPECIES[$r['species']] ?? (string)$r['species'], 'breed' => (string)$r['breed'], 'sex' => (string)$r['sex'],
            'birth' => $r['birth'], 'birthEstimated' => !empty($r['birth_estimated']), 'group' => (string)($r['grp'] ?? ''), 'color' => (string)($r['color'] ?? ''),
            'status' => (string)$r['status'], 'lactation' => (int)($r['lactation'] ?? 0), 'sire' => (string)($r['sire'] ?? ''), 'damId' => $r['dam_id'] ?? null,
            'source' => (string)($r['source'] ?? ''), 'arrived' => $r['arrived'] ?? null, 'farm' => $farm];
    }

    private function activeAnimals(string $p, string $farm, string $extra = ''): array
    {
        return $this->lv->all("SELECT * FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif'$extra ORDER BY species,tag,name LIMIT ".self::MAX_ROWS, [$p, $farm]);
    }

    private function tags(string $p, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $out = [];
        foreach (array_chunk($ids, 500) as $ch) {
            foreach ($this->lv->all('SELECT id,tag,name FROM lv_animal WHERE partner_id=? AND id IN ('.implode(',', array_fill(0, count($ch), '?')).')', [$p, ...$ch]) as $r) $out[$r['id']] = $r['tag'] ?: $r['name'];
        }
        return $out;
    }

    /** İşletme ilaç kullanım kayıt defteri: her uygulama bir satır (ürün, seri, doz, yol, arınma bitişleri, uygulayan). */
    private function drugLog(string $p, string $farm, string $from, string $to): array
    {
        $rows = $this->lv->all("SELECT d.at,d.product_name,d.lot_serial,d.lot_expiry,d.dose,d.qty,d.route,d.site,d.milk_until,d.meat_until,d.milk_h,d.meat_h,d.author,d.batch_id,
                a.tag,a.name,a.species,c.dx_final,c.dx_pre,c.complaint
            FROM lv_admin d JOIN lv_animal a ON a.partner_id=d.partner_id AND a.id=d.animal_id LEFT JOIN lv_case c ON c.partner_id=d.partner_id AND c.id=d.case_id
            WHERE d.partner_id=? AND d.farm_id=? AND d.voided=0 AND d.skipped=0 AND d.at>=? AND d.at<? ORDER BY d.at LIMIT ".self::MAX_ROWS, [$p, $farm, $from.' 00:00:00', self::dayAfter($to)]);
        return array_map(static fn($r) => ['at' => $r['at'], 'tag' => $r['tag'] ?: $r['name'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'],
            'reason' => $r['dx_final'] ?: ($r['dx_pre'] ?: ($r['complaint'] ?: ($r['batch_id'] ? 'Toplu uygulama' : ''))), 'product' => $r['product_name'], 'lot' => $r['lot_serial'], 'expiry' => $r['lot_expiry'],
            'dose' => $r['dose'], 'qty' => $r['qty'], 'route' => $r['route'], 'site' => $r['site'], 'milkUntil' => $r['milk_until'], 'meatUntil' => $r['meat_until'],
            'unknownWd' => $r['milk_h'] === null || $r['meat_h'] === null, 'by' => $r['author']], $rows);
    }

    private static function dayAfter(string $d): string { return (new \DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d').' 00:00:00'; }

    /** Arınmadaki hayvanlar (süt / et), bitiş tarihiyle. */
    private function withdrawals(string $p, string $farm, string $now): array
    {
        $an = $this->activeAnimals($p, $farm);
        $wd = $this->lv->withdrawalMany($p, array_column($an, 'id'), $now);
        $out = [];
        foreach ($an as $r) {
            $w = $wd[$r['id']] ?? null;
            if (!$w || (!$w['milk']['active'] && !$w['meat']['active'])) continue;
            $out[] = ['tag' => $r['tag'] ?: $r['name'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'sex' => $r['sex'], 'group' => $r['grp'],
                'milk' => $w['milk'], 'meat' => $w['meat'], 'products' => array_values(array_unique(array_merge($w['milk']['products'], $w['meat']['products'], $w['milk']['unknown'], $w['meat']['unknown'])))];
        }
        return $out;
    }

    /** Sevk / hareket öncesi hayvan listesi: kimlik, arınma durumu ve son aşılar. */
    private function movement(string $p, string $farm, string $now): array
    {
        $an = $this->activeAnimals($p, $farm);
        $ids = array_column($an, 'id');
        $wd = $this->lv->withdrawalMany($p, $ids, $now);
        $vax = [];
        foreach (array_chunk($ids, 500) as $ch) {
            $in = implode(',', array_fill(0, count($ch), '?'));
            foreach ($this->lv->all("SELECT animal_id,at,data FROM lv_event WHERE partner_id=? AND animal_id IN ($in) AND kind='vaccine' AND voided=0 ORDER BY at", [$p, ...$ch]) as $e) {
                $d = json_decode((string)$e['data'], true) ?: [];
                $vax[$e['animal_id']][] = substr($e['at'], 0, 10).' '.($d['product'] ?? '');
            }
            foreach ($this->lv->all("SELECT d.animal_id,d.at,d.product_name FROM lv_admin d JOIN lv_batch b ON b.partner_id=d.partner_id AND b.id=d.batch_id WHERE d.partner_id=? AND d.animal_id IN ($in) AND d.voided=0 AND d.skipped=0 ORDER BY d.at", [$p, ...$ch]) as $e)
                $vax[$e['animal_id']][] = substr($e['at'], 0, 10).' '.$e['product_name'];
        }
        return array_map(static fn($r) => ['tag' => $r['tag'] ?: $r['name'], 'rfid' => $r['rfid'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'breed' => $r['breed'], 'sex' => $r['sex'],
            'birth' => $r['birth'], 'withdrawal' => ($wd[$r['id']]['milk']['active'] ?? false) || ($wd[$r['id']]['meat']['active'] ?? false), 'meatUntil' => $wd[$r['id']]['meat']['until'] ?? null,
            'vaccines' => array_slice(array_reverse($vax[$r['id']] ?? []), 0, 3)], $an);
    }

    /** Doğum bildirim listesi: dönemdeki doğumlar, yavru başına satır; küpesiz yavru işaretlenir. */
    private function births(string $p, string $farm, string $from, string $to): array
    {
        $ev = $this->lv->all("SELECT e.at,e.data,a.tag,a.name,a.species,a.breed FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id
            WHERE e.partner_id=? AND e.farm_id=? AND e.kind='calving' AND e.voided=0 AND e.at>=? AND e.at<? ORDER BY e.at LIMIT ".self::MAX_ROWS, [$p, $farm, $from.' 00:00:00', self::dayAfter($to)]);
        $calfIds = [];
        foreach ($ev as $e) foreach ((json_decode((string)$e['data'], true)['calves'] ?? []) as $c) if (!empty($c['id'])) $calfIds[] = $c['id'];
        $calves = [];
        foreach (array_chunk(array_values(array_unique($calfIds)), 500) as $ch)
            foreach ($this->lv->all('SELECT id,tag,rfid,sex,sire,breed FROM lv_animal WHERE partner_id=? AND id IN ('.implode(',', array_fill(0, count($ch), '?')).')', [$p, ...$ch]) as $r) $calves[$r['id']] = $r;
        $out = [];
        foreach ($ev as $e) {
            $d = json_decode((string)$e['data'], true) ?: [];
            foreach ($d['calves'] ?? [] as $c) {
                $cr = !empty($c['id']) ? ($calves[$c['id']] ?? null) : null;
                $out[] = ['date' => substr($e['at'], 0, 10), 'dam' => $e['tag'] ?: $e['name'], 'species' => Livestock::SPECIES[$e['species']] ?? $e['species'], 'breed' => $cr['breed'] ?? $e['breed'],
                    'calfTag' => $cr['tag'] ?? '', 'rfid' => $cr['rfid'] ?? '', 'sex' => $c['sex'] ?? '', 'sire' => $cr['sire'] ?? '', 'alive' => !empty($c['alive']), 'weight' => $c['weight'] ?? null,
                    'ease' => $d['ease'] ?? null, 'needsTag' => !empty($c['alive']) && ($cr['tag'] ?? '') === ''];
            }
        }
        return $out;
    }

    private function exits(string $p, string $farm, string $from, string $to): array
    {
        $rows = $this->lv->all("SELECT tag,name,rfid,species,breed,sex,birth,status,status_at,status_note FROM lv_animal WHERE partner_id=? AND farm_id=? AND status<>'aktif' AND status_at>=? AND status_at<? ORDER BY status_at LIMIT ".self::MAX_ROWS,
            [$p, $farm, $from.' 00:00:00', self::dayAfter($to)]);
        return array_map(static fn($r) => ['tag' => $r['tag'] ?: $r['name'], 'rfid' => $r['rfid'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'breed' => $r['breed'], 'sex' => $r['sex'],
            'birth' => $r['birth'], 'status' => $r['status'], 'date' => $r['status_at'], 'note' => $r['status_note']], $rows);
    }

    /** Aşılama / toplu uygulama tutanağı: seçili toplu uygulama ya da dönemdeki aşı kayıtları. */
    private function vaccination(string $p, string $farm, string $from, string $to, string $batch): array
    {
        if ($batch !== '') {
            $b = $this->lv->one('SELECT id,title,product_name,route,dose,approved_by,status,created_at,booster_days FROM lv_batch WHERE partner_id=? AND id=? AND farm_id=?', [$p, $batch, $farm]);
            if (!$b) throw new RuntimeException('Toplu uygulama bulunamadı.', 404);
            $rows = $this->lv->all("SELECT d.at,d.dose,d.route,d.lot_serial,d.lot_expiry,d.author,d.skipped,d.skip_reason,a.tag,a.name,a.species,a.sex FROM lv_admin d JOIN lv_animal a ON a.partner_id=d.partner_id AND a.id=d.animal_id
                WHERE d.partner_id=? AND d.batch_id=? AND d.voided=0 ORDER BY a.tag LIMIT ".self::MAX_ROWS, [$p, $batch]);
            return [array_map(static fn($r) => ['at' => $r['at'], 'tag' => $r['tag'] ?: $r['name'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'sex' => $r['sex'],
                'product' => '', 'dose' => $r['dose'], 'route' => $r['route'], 'lot' => $r['lot_serial'], 'expiry' => $r['lot_expiry'], 'by' => $r['author'], 'skipped' => (bool)$r['skipped'], 'skipReason' => $r['skip_reason']], $rows),
                ['batch' => $b]];
        }
        $rows = [];
        foreach ($this->lv->all("SELECT e.at,e.data,e.author,a.tag,a.name,a.species,a.sex FROM lv_event e JOIN lv_animal a ON a.partner_id=e.partner_id AND a.id=e.animal_id
            WHERE e.partner_id=? AND e.farm_id=? AND e.kind='vaccine' AND e.voided=0 AND e.at>=? AND e.at<? ORDER BY e.at LIMIT ".self::MAX_ROWS, [$p, $farm, $from.' 00:00:00', self::dayAfter($to)]) as $e) {
            $d = json_decode((string)$e['data'], true) ?: [];
            $rows[] = ['at' => $e['at'], 'tag' => $e['tag'] ?: $e['name'], 'species' => Livestock::SPECIES[$e['species']] ?? $e['species'], 'sex' => $e['sex'], 'product' => $d['product'] ?? '',
                'dose' => null, 'route' => '', 'lot' => '', 'expiry' => null, 'by' => $e['author'], 'skipped' => false, 'skipReason' => ''];
        }
        $batches = $this->lv->all('SELECT id,title,product_name,created_at,status FROM lv_batch WHERE partner_id=? AND farm_id=? ORDER BY created_at DESC LIMIT 50', [$p, $farm]);
        return [$rows, ['batches' => $batches]];
    }

    /** Tür / cinsiyet / yaş grubuna göre mevcut. */
    private function census(string $p, string $farm): array
    {
        $out = [];
        $today = new \DateTimeImmutable('today', new \DateTimeZone(Livestock::TZ));
        foreach ($this->lv->all("SELECT species,sex,birth FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif'", [$p, $farm]) as $r) {
            $months = $r['birth'] ? (int)floor($today->diff(new \DateTimeImmutable(substr((string)$r['birth'], 0, 10)))->days / 30.44) : null;
            $age = $months === null ? 'bilinmiyor' : ($months < 6 ? '0-6 ay' : ($months < 12 ? '6-12 ay' : ($months < 24 ? '1-2 yaş' : '2 yaş üstü')));
            $sp = $r['species'];
            $out[$sp]['label'] = Livestock::SPECIES[$sp] ?? $sp;
            $out[$sp]['total'] = ($out[$sp]['total'] ?? 0) + 1;
            $out[$sp][$r['sex'] === 'E' ? 'male' : 'female'] = ($out[$sp][$r['sex'] === 'E' ? 'male' : 'female'] ?? 0) + 1;
            $out[$sp]['ages'][$age] = ($out[$sp]['ages'][$age] ?? 0) + 1;
        }
        return ['census' => $out];
    }

    private function repro(string $p, string $farm, bool $dueOnly): array
    {
        $an = $this->activeAnimals($p, $farm, " AND sex='D'");
        $ev = $this->lv->reproEventsMany($p, array_column($an, 'id'));
        $set = $this->lv->settings($p);
        $out = [];
        foreach ($an as $r) {
            $st = $this->lv->reproState($p, $r['id'], $r, false, $ev[$r['id']] ?? [], $set);
            if ($dueOnly && !$st['pregnant']) continue;
            $out[] = ['tag' => $r['tag'] ?: $r['name'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'lactation' => (int)$r['lactation'], 'state' => $st['label'],
                'lastCalving' => $st['lastCalving'] ? substr($st['lastCalving'], 0, 10) : null, 'dim' => $st['dim'], 'lastInsem' => $st['lastInsem'] ? substr($st['lastInsem'], 0, 10) : null,
                'insemCount' => (int)$st['insemCount'], 'pregCheckDue' => $st['pregCheckDue'], 'nextHeat' => $st['nextHeat'], 'expected' => $st['expected'], 'dryOffDue' => $st['dryOffDue'], 'dry' => (bool)$st['dry']];
        }
        if ($dueOnly) usort($out, static fn($x, $y) => strcmp((string)$x['expected'], (string)$y['expected']));
        return $out;
    }

    /** Hayvan başına son aşı/parazit uygulamaları (yıllık takvim için geçmiş). */
    private function vaccineHistory(string $p, string $farm): array
    {
        $since = (new \DateTimeImmutable('today'))->modify('-18 months')->format('Y-m-d');
        $rows = [];
        foreach ($this->lv->all("SELECT at,data FROM lv_event WHERE partner_id=? AND farm_id=? AND kind='vaccine' AND voided=0 AND at>=? ORDER BY at", [$p, $farm, $since]) as $e) {
            $d = json_decode((string)$e['data'], true) ?: [];
            $k = mb_strtolower(trim((string)($d['product'] ?? '')));
            if ($k === '') continue;
            $rows[$k] = ['product' => $d['product'], 'last' => substr($e['at'], 0, 10), 'count' => ($rows[$k]['count'] ?? 0) + 1];
        }
        foreach ($this->lv->all("SELECT b.product_name,MAX(d.at) last,COUNT(*) n FROM lv_batch b JOIN lv_admin d ON d.partner_id=b.partner_id AND d.batch_id=b.id AND d.voided=0 AND d.skipped=0
            WHERE b.partner_id=? AND b.farm_id=? AND d.at>=? GROUP BY b.product_name", [$p, $farm, $since]) as $r) {
            $k = mb_strtolower(trim((string)$r['product_name']));
            if ($k !== '') $rows[$k] = ['product' => $r['product_name'], 'last' => substr((string)$r['last'], 0, 10), 'count' => ($rows[$k]['count'] ?? 0) + (int)$r['n']];
        }
        return array_values($rows);
    }

    /** Son değerler: hayvan başına tek sorgu yerine tür bazında toplu okuma. */
    private function lastEvents(string $p, array $ids, array $kinds, int $per = 1): array
    {
        $out = [];
        $kin = implode(',', array_fill(0, count($kinds), '?'));
        foreach (array_chunk($ids, 400) as $ch) {
            $in = implode(',', array_fill(0, count($ch), '?'));
            foreach ($this->lv->all("SELECT animal_id,kind,at,data,num FROM lv_event WHERE partner_id=? AND animal_id IN ($in) AND kind IN ($kin) AND voided=0 ORDER BY at DESC", [$p, ...$ch, ...$kinds]) as $e) {
                if (count($out[$e['animal_id']][$e['kind']] ?? []) >= $per) continue;
                $e['data'] = json_decode((string)$e['data'], true) ?: [];
                $out[$e['animal_id']][$e['kind']][] = $e;
            }
        }
        return $out;
    }

    private function milkUdder(string $p, string $farm): array
    {
        $an = $this->activeAnimals($p, $farm, " AND sex='D' AND lactation>0");
        $ev = $this->lastEvents($p, array_column($an, 'id'), ['milk', 'mastitis', 'calving'], 3);
        $wd = $this->lv->withdrawalMany($p, array_column($an, 'id'));
        $out = [];
        foreach ($an as $r) {
            $e = $ev[$r['id']] ?? [];
            $milk = $e['milk'] ?? [];
            $avg = $milk ? round(array_sum(array_map(static fn($m) => (float)$m['num'], $milk)) / count($milk), 1) : null;
            $scc = null; foreach ($milk as $m) if (($m['data']['scc'] ?? null) !== null) { $scc = $m['data']['scc']; break; }
            $mast = $e['mastitis'][0] ?? null;
            $out[] = ['tag' => $r['tag'] ?: $r['name'], 'lactation' => (int)$r['lactation'], 'lastCalving' => isset($e['calving'][0]) ? substr($e['calving'][0]['at'], 0, 10) : null,
                'milkAvg' => $avg, 'milkLast' => $milk ? (float)$milk[0]['num'] : null, 'scc' => $scc, 'mastitisAt' => $mast ? substr($mast['at'], 0, 10) : null,
                'quarters' => $mast['data']['quarters'] ?? null, 'milkWithdrawal' => $wd[$r['id']]['milk']['active'] ?? false, 'milkUntil' => $wd[$r['id']]['milk']['until'] ?? null];
        }
        return $out;
    }

    private function weights(string $p, string $farm): array
    {
        $an = $this->activeAnimals($p, $farm);
        $ev = $this->lastEvents($p, array_column($an, 'id'), ['weight', 'bcs'], 2);
        $out = [];
        foreach ($an as $r) {
            $w = $ev[$r['id']]['weight'] ?? [];
            $out[] = ['tag' => $r['tag'] ?: $r['name'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'sex' => $r['sex'], 'group' => $r['grp'], 'birth' => $r['birth'],
                'last' => $w ? (float)$w[0]['num'] : null, 'lastAt' => $w ? substr($w[0]['at'], 0, 10) : null, 'prev' => isset($w[1]) ? (float)$w[1]['num'] : null,
                'adg' => $w[0]['data']['adg'] ?? null, 'bcs' => isset($ev[$r['id']]['bcs'][0]) ? (float)$ev[$r['id']]['bcs'][0]['num'] : null];
        }
        return $out;
    }

    private function calves(string $p, string $farm): array
    {
        $since = (new \DateTimeImmutable('today'))->modify('-12 months')->format('Y-m-d');
        $an = $this->lv->all("SELECT * FROM lv_animal WHERE partner_id=? AND farm_id=? AND status='aktif' AND birth>=? ORDER BY birth DESC LIMIT ".self::MAX_ROWS, [$p, $farm, $since]);
        $ev = $this->lastEvents($p, array_column($an, 'id'), ['colostrum', 'weight', 'weaning', 'vaccine'], 3);
        $dams = $this->tags($p, array_column($an, 'dam_id'));
        $out = [];
        foreach ($an as $r) {
            $e = $ev[$r['id']] ?? [];
            $w = $e['weight'] ?? [];
            $col = $e['colostrum'][0]['data'] ?? null;
            $out[] = ['tag' => $r['tag'] ?: $r['name'], 'sex' => $r['sex'], 'birth' => $r['birth'], 'dam' => $dams[$r['dam_id'] ?? ''] ?? '', 'colostrum' => $col ? ['liters' => $col['liters'] ?? null, 'hours' => $col['hoursAfterBirth'] ?? null, 'brix' => $col['brix'] ?? null, 'tp' => $col['serumTp'] ?? null] : null,
                'birthWeight' => $w ? (float)end($w)['num'] : null, 'lastWeight' => $w ? (float)$w[0]['num'] : null, 'lastWeightAt' => $w ? substr($w[0]['at'], 0, 10) : null,
                'weaning' => isset($e['weaning'][0]) ? substr($e['weaning'][0]['at'], 0, 10) : null, 'vaccines' => array_map(static fn($v) => substr($v['at'], 0, 10).' '.($v['data']['product'] ?? ''), $e['vaccine'] ?? [])];
        }
        return $out;
    }

    private function inventory(string $p, string $farm): array
    {
        return array_map(static fn($r) => ['tag' => $r['tag'] ?: $r['name'], 'rfid' => $r['rfid'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'breed' => $r['breed'], 'sex' => $r['sex'],
            'birth' => $r['birth'], 'group' => $r['grp'], 'color' => $r['color']], $this->activeAnimals($p, $farm));
    }

    private function smallRuminants(string $p, string $farm): array
    {
        $an = $this->activeAnimals($p, $farm, " AND species IN ('koyun','keci')");
        $ev = $this->lastEvents($p, array_column($an, 'id'), ['famacha', 'fec', 'shearing', 'ram', 'bcs', 'weight'], 1);
        $out = [];
        foreach ($an as $r) {
            $e = $ev[$r['id']] ?? [];
            $out[] = ['tag' => $r['tag'] ?: $r['name'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'sex' => $r['sex'], 'birth' => $r['birth'], 'group' => $r['grp'],
                'famacha' => isset($e['famacha'][0]) ? (float)$e['famacha'][0]['num'] : null, 'famachaAt' => isset($e['famacha'][0]) ? substr($e['famacha'][0]['at'], 0, 10) : null,
                'epg' => isset($e['fec'][0]) ? (float)$e['fec'][0]['num'] : null, 'bcs' => isset($e['bcs'][0]) ? (float)$e['bcs'][0]['num'] : null,
                'weight' => isset($e['weight'][0]) ? (float)$e['weight'][0]['num'] : null, 'shearing' => isset($e['shearing'][0]) ? substr($e['shearing'][0]['at'], 0, 10) : null,
                'ram' => isset($e['ram'][0]) ? ($e['ram'][0]['data']['ram'] ?? '') : null, 'ramAt' => isset($e['ram'][0]) ? substr($e['ram'][0]['at'], 0, 10) : null];
        }
        return $out;
    }

    /** Hayvanın klinik özeti: açık/son vakalar, son muayeneler, uygulamalar, aşılar, lab, arınma, üreme. */
    private function animalHistory(string $p, string $id): array
    {
        $cases = $this->lv->all('SELECT id,opened,complaint,sys,dx_pre,dx_final,triage,status,outcome,outcome_at,quarter FROM lv_case WHERE partner_id=? AND animal_id=? ORDER BY opened DESC LIMIT 15', [$p, $id]);
        $exams = $this->lv->all('SELECT at,temp,pulse,resp,rumen,bcs,weight,appetite,hydration,mucosa,findings,author FROM lv_exam WHERE partner_id=? AND animal_id=? ORDER BY at DESC LIMIT 10', [$p, $id]);
        $admins = $this->lv->all('SELECT at,product_name,dose,route,lot_serial,milk_until,meat_until,author FROM lv_admin WHERE partner_id=? AND animal_id=? AND voided=0 AND skipped=0 ORDER BY at DESC LIMIT 40', [$p, $id]);
        $labs = $this->lv->all('SELECT sample,test,lab,taken,status,result,received_at FROM lv_lab WHERE partner_id=? AND animal_id=? ORDER BY taken DESC LIMIT 15', [$p, $id]);
        $events = $this->lv->all("SELECT kind,at,data,num FROM lv_event WHERE partner_id=? AND animal_id=? AND voided=0 AND kind IN ('vaccine','weight','bcs','calving','insemination','pregcheck','mastitis','hoof','abort','dryoff') ORDER BY at DESC LIMIT 60", [$p, $id]);
        foreach ($events as &$e) $e['data'] = json_decode((string)$e['data'], true) ?: [];
        $an = $this->lv->one('SELECT species,sex,birth,dam_id FROM lv_animal WHERE partner_id=? AND id=?', [$p, $id]);
        return ['cases' => $cases, 'exams' => $exams, 'admins' => $admins, 'labs' => $labs, 'events' => $events, 'withdrawal' => $this->lv->withdrawal($p, $id),
            'repro' => $an ? $this->lv->reproState($p, $id, $an) : null, 'dam' => $an && $an['dam_id'] ? ($this->tags($p, [$an['dam_id']])[$an['dam_id']] ?? '') : ''];
    }

    private function plans(string $p, string $id): array
    {
        $plans = $this->lv->all("SELECT pl.id,pl.product_name,pl.route,pl.dose,pl.qty_each,pl.doses,pl.every_h,pl.starts,pl.status,pl.note,pl.approved_by,c.dx_final,c.dx_pre,r.milk_h,r.meat_h
            FROM lv_plan pl LEFT JOIN lv_case c ON c.partner_id=pl.partner_id AND c.id=pl.case_id
            LEFT JOIN lv_animal a ON a.partner_id=pl.partner_id AND a.id=pl.animal_id
            LEFT JOIN lv_rule r ON r.partner_id=pl.partner_id AND r.product_id=pl.product_id AND r.species=a.species AND r.route=pl.route
            WHERE pl.partner_id=? AND pl.animal_id=? AND pl.status='onayli' ORDER BY pl.starts DESC LIMIT 20", [$p, $id]);
        if (!$plans) $plans = $this->lv->all("SELECT pl.id,pl.product_name,pl.route,pl.dose,pl.qty_each,pl.doses,pl.every_h,pl.starts,pl.status,pl.note,pl.approved_by,c.dx_final,c.dx_pre,NULL milk_h,NULL meat_h
            FROM lv_plan pl LEFT JOIN lv_case c ON c.partner_id=pl.partner_id AND c.id=pl.case_id WHERE pl.partner_id=? AND pl.animal_id=? ORDER BY pl.created_at DESC LIMIT 5", [$p, $id]);
        return $plans;
    }

    private function udderHoof(string $p, string $id): array
    {
        $ev = $this->lastEvents($p, [$id], ['mastitis', 'hoof', 'milk'], 3);
        return ['mastitis' => $ev[$id]['mastitis'] ?? [], 'hoof' => $ev[$id]['hoof'] ?? [], 'milk' => $ev[$id]['milk'] ?? []];
    }

    private function labs(string $p, string $farm, string $animal): array
    {
        $rows = $this->lv->all("SELECT l.sample,l.test,l.lab,l.method,l.taken,l.status,a.tag,a.name,a.species,a.sex FROM lv_lab l JOIN lv_animal a ON a.partner_id=l.partner_id AND a.id=l.animal_id
            WHERE l.partner_id=? AND a.farm_id=?".($animal !== '' ? ' AND l.animal_id=?' : '')." AND l.status IN ('bekliyor','karantina') ORDER BY l.taken DESC LIMIT 300", $animal !== '' ? [$p, $farm, $animal] : [$p, $farm]);
        return array_map(static fn($r) => ['tag' => $r['tag'] ?: $r['name'], 'species' => Livestock::SPECIES[$r['species']] ?? $r['species'], 'sex' => $r['sex'], 'sample' => $r['sample'], 'test' => $r['test'],
            'lab' => $r['lab'], 'method' => $r['method'], 'taken' => $r['taken'], 'status' => $r['status']], $rows);
    }

    private function visitData(string $p, string $farm, string $now): array
    {
        $open = $this->lv->all("SELECT c.opened,c.complaint,c.dx_pre,c.dx_final,c.triage,c.sys,a.tag,a.name FROM lv_case c JOIN lv_animal a ON a.partner_id=c.partner_id AND a.id=c.animal_id
            WHERE c.partner_id=? AND c.farm_id=? AND c.status<>'kapandi' ORDER BY c.opened DESC LIMIT 60", [$p, $farm]);
        $last = $this->lv->all('SELECT day,tm,vet,purpose,status,summary FROM lv_visit WHERE partner_id=? AND farm_id=? ORDER BY day DESC LIMIT 3', [$p, $farm]);
        $due = $this->repro($p, $farm, false);
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $soon = (new \DateTimeImmutable('today'))->modify('+14 days')->format('Y-m-d');
        $tasks = [];
        foreach ($due as $r) {
            if ($r['pregCheckDue'] && $r['pregCheckDue'] <= $soon) $tasks[] = ['tag' => $r['tag'], 'task' => 'Gebelik muayenesi', 'due' => $r['pregCheckDue']];
            if ($r['dryOffDue'] && !$r['dry'] && $r['dryOffDue'] <= $soon) $tasks[] = ['tag' => $r['tag'], 'task' => 'Kuruya ayırma', 'due' => $r['dryOffDue']];
            if ($r['expected'] && $r['expected'] <= $soon) $tasks[] = ['tag' => $r['tag'], 'task' => 'Beklenen doğum', 'due' => $r['expected']];
        }
        usort($tasks, static fn($x, $y) => strcmp($x['due'], $y['due']));
        return ['openCases' => array_map(static fn($c) => ['tag' => $c['tag'] ?: $c['name'], 'opened' => substr($c['opened'], 0, 10), 'problem' => $c['dx_final'] ?: ($c['dx_pre'] ?: $c['complaint']), 'sys' => Livestock::SYSTEMS[$c['sys']] ?? $c['sys'], 'triage' => $c['triage']], $open),
            'lastVisits' => $last, 'tasks' => array_slice($tasks, 0, 60), 'withdrawals' => $this->withdrawals($p, $farm, $now), 'census' => $this->census($p, $farm)['census'], 'today' => $today];
    }
}
