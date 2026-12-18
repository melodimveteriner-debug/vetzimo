<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use RuntimeException;

/**
 * Büyükbaş Yıl Özeti: seçilen dönemde (Aralık'ta bu yıl, Ocak'ta geçen yıl) bayinin / şubenin sürü çalışması.
 * Yalnız sayımlar ve adlar döner; tutar yoktur, bu yüzden her pakette ve her rolde (çiftçi hariç) gösterilebilir.
 * Tüm sorgular partner_id ile sınırlıdır; şube kullanıcısında işletme şubesi filtresi uygulanır.
 */
final class LivestockYear
{
    public function __construct(private readonly Livestock $lv) {}

    public function clinicGet(string $p, array $a, ?string $branch, string $view, array $q): array
    {
        return match ($view) {
            'summary' => $this->summary($p, $branch, (string)($q['from'] ?? ''), (string)($q['to'] ?? '')),
            default => throw new RuntimeException('Görünüm bulunamadı.', 404),
        };
    }

    public function clinicPost(string $p, array $a, string $op, object $b): array
    {
        throw new RuntimeException('İşlem bulunamadı.', 404);
    }

    private function summary(string $p, ?string $branch, string $from, string $to): array
    {
        $re = '/\A\d{4}-\d{2}-\d{2}\z/';
        if (!preg_match($re, $from) || !preg_match($re, $to) || $from > $to) throw new RuntimeException('Tarih aralığı geçersiz.', 422);
        if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 366) throw new RuntimeException('Dönem en çok bir yıl olabilir.', 422);
        $lo = $from.' 00:00:00'; $hi = $to.' 23:59:59';
        [$w, $wa] = $this->lv->branchSql($branch, 'f');
        $lv = $this->lv;
        $num = fn(string $sql, array $args): int => (int)(array_values($lv->one($sql, $args) ?? [0])[0] ?? 0);

        $farms = $num("SELECT COUNT(*) FROM lv_farm f WHERE f.partner_id=? AND f.archived=0$w", [$p, ...$wa]);
        $species = [];
        foreach ($lv->all("SELECT a.species s, COUNT(*) n, SUM(a.created_at BETWEEN ? AND ?) nw FROM lv_animal a JOIN lv_farm f ON f.partner_id=a.partner_id AND f.id=a.farm_id
            WHERE a.partner_id=? AND a.status='aktif'$w GROUP BY a.species ORDER BY n DESC", [$lo, $hi, $p, ...$wa]) as $r) {
            $species[] = ['key' => $r['s'], 'name' => Livestock::SPECIES[$r['s']] ?? $r['s'], 'active' => (int)$r['n'], 'new' => (int)$r['nw']];
        }
        $active = array_sum(array_column($species, 'active'));
        $newAnimals = array_sum(array_column($species, 'new'));

        // Olaylar: tür bazında sayım + gebe sonuçlu muayeneler (iptal edilenler hariç).
        $ev = [];
        foreach ($lv->all("SELECT e.kind k, COUNT(*) n FROM lv_event e JOIN lv_farm f ON f.partner_id=e.partner_id AND f.id=e.farm_id
            WHERE e.partner_id=? AND e.voided=0 AND e.at BETWEEN ? AND ?$w GROUP BY e.kind", [$p, $lo, $hi, ...$wa]) as $r) $ev[$r['k']] = (int)$r['n'];
        $pregnant = $num("SELECT COUNT(*) FROM lv_event e JOIN lv_farm f ON f.partner_id=e.partner_id AND f.id=e.farm_id
            WHERE e.partner_id=? AND e.voided=0 AND e.kind='pregcheck' AND e.at BETWEEN ? AND ? AND e.data LIKE ?$w", [$p, $lo, $hi, '%"result":"gebe"%', ...$wa]);

        $cases = $num("SELECT COUNT(*) FROM lv_case c JOIN lv_farm f ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.opened BETWEEN ? AND ?$w", [$p, $lo, $hi, ...$wa]);
        $healed = $num("SELECT COUNT(*) FROM lv_case c JOIN lv_farm f ON f.partner_id=c.partner_id AND f.id=c.farm_id WHERE c.partner_id=? AND c.opened BETWEEN ? AND ? AND c.outcome IN ('iyilesti','iyilesme')$w", [$p, $lo, $hi, ...$wa]);
        $admins = $num("SELECT COUNT(*) FROM lv_admin x JOIN lv_farm f ON f.partner_id=x.partner_id AND f.id=x.farm_id WHERE x.partner_id=? AND x.voided=0 AND x.skipped=0 AND x.at BETWEEN ? AND ?$w", [$p, $lo, $hi, ...$wa]);
        $visits = $num("SELECT COUNT(*) FROM lv_visit v JOIN lv_farm f ON f.partner_id=v.partner_id AND f.id=v.farm_id WHERE v.partner_id=? AND v.day BETWEEN ? AND ? AND v.status<>'iptal'$w", [$p, $from, $to, ...$wa]);
        $runs = $this->safe(fn() => $num("SELECT COUNT(*) FROM lv_protocol_run r JOIN lv_farm f ON f.partner_id=r.partner_id AND f.id=r.farm_id WHERE r.partner_id=? AND r.start BETWEEN ? AND ?$w", [$p, $from, $to, ...$wa]), 0);
        $milk = (float)(array_values($lv->one("SELECT COALESCE(SUM(t.liters),0) FROM lv_tank t JOIN lv_farm f ON f.partner_id=t.partner_id AND f.id=t.farm_id WHERE t.partner_id=? AND t.day BETWEEN ? AND ?$w", [$p, $from, $to, ...$wa]) ?? [0])[0] ?? 0);

        // Aylık ritim: ziyaret + uygulama + olay.
        $months = [];
        $cur = new \DateTimeImmutable(substr($from, 0, 7).'-01');
        $end = substr($to, 0, 7);
        while ($cur->format('Y-m') <= $end) { $months[$cur->format('Y-m')] = 0; $cur = $cur->modify('+1 month'); }
        foreach ([
            ["SELECT DATE_FORMAT(e.at,'%Y-%m') m, COUNT(*) n FROM lv_event e JOIN lv_farm f ON f.partner_id=e.partner_id AND f.id=e.farm_id WHERE e.partner_id=? AND e.voided=0 AND e.at BETWEEN ? AND ?$w GROUP BY m", [$p, $lo, $hi, ...$wa]],
            ["SELECT DATE_FORMAT(x.at,'%Y-%m') m, COUNT(*) n FROM lv_admin x JOIN lv_farm f ON f.partner_id=x.partner_id AND f.id=x.farm_id WHERE x.partner_id=? AND x.voided=0 AND x.skipped=0 AND x.at BETWEEN ? AND ?$w GROUP BY m", [$p, $lo, $hi, ...$wa]],
            ["SELECT DATE_FORMAT(v.day,'%Y-%m') m, COUNT(*) n FROM lv_visit v JOIN lv_farm f ON f.partner_id=v.partner_id AND f.id=v.farm_id WHERE v.partner_id=? AND v.status<>'iptal' AND v.day BETWEEN ? AND ?$w GROUP BY m", [$p, $from, $to, ...$wa]],
        ] as [$sql, $args]) foreach ($lv->all($sql, $args) as $r) if (isset($months[$r['m']])) $months[$r['m']] += (int)$r['n'];
        $timeline = [];
        foreach ($months as $k => $n) $timeline[] = ['key' => $k, 'count' => $n];

        $topFarms = array_map(fn($r) => ['name' => $r['name'], 'count' => (int)$r['n']], $lv->all("SELECT f.name, COUNT(*) n FROM lv_visit v JOIN lv_farm f ON f.partner_id=v.partner_id AND f.id=v.farm_id
            WHERE v.partner_id=? AND v.status<>'iptal' AND v.day BETWEEN ? AND ?$w GROUP BY f.id, f.name ORDER BY n DESC, f.name LIMIT 3", [$p, $from, $to, ...$wa]));
        $products = array_map(fn($r) => ['name' => $r['product_name'], 'count' => (int)$r['n']], $lv->all("SELECT x.product_name, COUNT(*) n FROM lv_admin x JOIN lv_farm f ON f.partner_id=x.partner_id AND f.id=x.farm_id
            WHERE x.partner_id=? AND x.voided=0 AND x.skipped=0 AND x.at BETWEEN ? AND ?$w GROUP BY x.product_name ORDER BY n DESC LIMIT 3", [$p, $lo, $hi, ...$wa]));
        $vets = [];
        foreach ($lv->all("SELECT v.vet name, COUNT(*) n FROM lv_visit v JOIN lv_farm f ON f.partner_id=v.partner_id AND f.id=v.farm_id
            WHERE v.partner_id=? AND v.status='tamam' AND v.vet<>'' AND v.day BETWEEN ? AND ?$w GROUP BY v.vet ORDER BY n DESC LIMIT 3", [$p, $from, $to, ...$wa]) as $r) $vets[] = ['name' => $r['name'], 'visits' => (int)$r['n']];

        return [
            'segment' => 'lv', 'from' => $from, 'to' => $to,
            'farms' => $farms, 'animals' => ['active' => $active, 'new' => $newAnimals, 'species' => $species],
            'repro' => ['inseminations' => $ev['insemination'] ?? 0, 'pregnant' => $pregnant, 'calvings' => $ev['calving'] ?? 0, 'heats' => $ev['heat'] ?? 0, 'protocols' => $runs, 'syncs' => $ev['sync_in'] ?? 0],
            'health' => ['cases' => $cases, 'healed' => $healed, 'treatments' => $admins, 'vaccines' => $ev['vaccine'] ?? 0, 'hoof' => $ev['hoof'] ?? 0, 'mastitis' => $ev['mastitis'] ?? 0, 'weights' => $ev['weight'] ?? 0],
            'visits' => $visits, 'milkLiters' => round($milk), 'timeline' => $timeline,
            'topFarms' => $topFarms, 'products' => $products, 'vets' => $vets,
        ];
    }

    private function safe(callable $f, mixed $fallback): mixed
    {
        try { return $f(); } catch (\PDOException) { return $fallback; }
    }
}
