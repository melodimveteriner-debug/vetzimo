<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Klinik kalite ağı: katılmayı seçen klinikler yalnız yüzde göstergelerini (kişisel veri değil) paylaşır;
 * her klinik kendi değerini ağın çeyrekleri ve ortancasıyla karşılaştırır. En az 5 katılımcı yoksa ağ değeri gösterilmez.
 */
final class QualityNetwork
{
    public const METRICS = ['diag', 'signed', 'pain', 'bcs', 'next', 'noshow', 'cancel', 'vacc', 'rxWarn', 'collect', 'revisit'];
    public const MIN_PEERS = 5;

    public function __construct(private PDO $db) {}

    public function ensure(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_quality_net (
            partner_id char(32) NOT NULL PRIMARY KEY, metrics text NOT NULL, updated_at int unsigned NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private static function pct(array $v, float $q): float
    {
        sort($v); $i = ($q * (count($v) - 1)); $lo = (int)floor($i); $hi = (int)ceil($i);
        return round($v[$lo] + ($v[$hi] - $v[$lo]) * ($i - $lo), 1);
    }

    public function act(array $actor, ?object $in, int $now): array
    {
        if (!ClinicAccess::allowed($actor, 'patients') || !ClinicAccess::feature($actor, 'qualityNetwork', $in !== null)) throw new RuntimeException('Kalite ağı paketinizde veya yetkinizde kapalı.', 403);
        $this->ensure();
        $partner = (string)$actor['partner_id'];
        if ($in !== null) {
            if (!in_array($actor['role'], ['dealer', 'branch'], true)) throw new RuntimeException('Kalite ağına katılımı klinik yöneticisi değiştirir.', 403);
            if (($in->optIn ?? null) === false) {
                $this->db->prepare('DELETE FROM clinic_quality_net WHERE partner_id=?')->execute([$partner]);
            } else {
                $m = [];
                foreach (self::METRICS as $k) {
                    $v = $in->metrics->$k ?? null;
                    if ($v === null || $v === '') continue;
                    if (!is_numeric($v) || $v < 0 || $v > 100) throw new RuntimeException('Gösterge değeri 0–100 olmalı.', 422);
                    $m[$k] = round((float)$v, 1);
                }
                if (!$m) throw new RuntimeException('Paylaşılacak gösterge yok.', 422);
                $this->db->prepare('INSERT INTO clinic_quality_net(partner_id,metrics,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE metrics=VALUES(metrics), updated_at=VALUES(updated_at)')
                    ->execute([$partner, json_encode($m), $now]);
            }
        }
        $rows = $this->db->query('SELECT partner_id, metrics FROM clinic_quality_net WHERE updated_at>='.(int)($now - 120 * 86400))->fetchAll(PDO::FETCH_KEY_PAIR);
        $mine = isset($rows[$partner]) ? array_map('floatval', (array)json_decode($rows[$partner], true)) : null;
        $net = [];
        foreach (self::METRICS as $k) {
            $vals = [];
            foreach ($rows as $json) { $d = json_decode($json, true); if (isset($d[$k])) $vals[] = (float)$d[$k]; }
            $net[$k] = count($vals) >= self::MIN_PEERS ? ['p25' => self::pct($vals, .25), 'median' => self::pct($vals, .5), 'p75' => self::pct($vals, .75), 'n' => count($vals)] : ['n' => count($vals)];
        }
        return ['optedIn' => $mine !== null, 'mine' => $mine, 'network' => $net, 'minPeers' => self::MIN_PEERS, 'peers' => count($rows)];
    }
}
