<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;

/**
 * Merkez yönetim paneli ana sayfası: tek istekte yöneticinin ihtiyaç duyduğu özet göstergeler.
 * Yalnız dizinli, toplu sorgular kullanılır (bayi başına sorgu yoktur); her bölüm ayrı korunur, biri hata verirse diğerleri gelir.
 */
final class CenterDashboard
{
    public function __construct(private readonly PDO $db) {}

    public function get(int $now): array
    {
        $tz = new \DateTimeZone('Europe/Istanbul');
        $today = (new \DateTimeImmutable('@'.$now))->setTimezone($tz)->setTime(0, 0);
        $day = $today->format('Y-m-d');
        $months = [];
        for ($i = 11; $i >= 0; $i--) $months[] = $today->modify('first day of this month')->modify('-'.$i.' months')->format('Y-m');
        $out = ['day' => $day, 'months' => $months, 'generatedAt' => $now];
        $safe = function (string $key, callable $fn) use (&$out): void {
            try { $out[$key] = $fn(); } catch (\Throwable $e) { error_log('VetZimo dashboard '.$key.': '.$e->getMessage()); $out[$key] = null; }
        };

        $safe('partners', function () use ($months, $today) {
            $row = $this->db->query('SELECT COUNT(*) total,COALESCE(SUM(active=1),0) active FROM partner_account')->fetch(PDO::FETCH_ASSOC);
            $q = $this->db->prepare('SELECT SUBSTRING(created_at,1,7) m,COUNT(*) n FROM partner_account WHERE created_at>=? GROUP BY m');
            $q->execute([$months[0].'-01']);
            $by = $q->fetchAll(PDO::FETCH_KEY_PAIR);
            $seen = $this->db->prepare('SELECT COUNT(*) FROM partner_account WHERE last_seen>=?');
            $seen->execute([$today->modify('-7 days')->format('Y-m-d')]);
            return ['total' => (int)$row['total'], 'active' => (int)$row['active'], 'seen7' => (int)$seen->fetchColumn(),
                'monthly' => array_map(static fn($m) => (int)($by[$m] ?? 0), $months)];
        });

        $safe('subscriptions', function () use ($day, $today) {
            $q = $this->db->prepare("SELECT s.plan_id,MAX(s.plan_name) name,s.kind,COUNT(DISTINCT s.partner_id) n FROM clinic_subscription s
                WHERE s.starts_on<=? AND s.ends_on>=? GROUP BY s.plan_id,s.kind");
            $q->execute([$day, $day]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $plans = [];
            $kinds = ['paid' => 0, 'assigned' => 0, 'trial' => 0, 'upgrade' => 0];
            foreach ($rows as $r) {
                $kinds[$r['kind']] = ($kinds[$r['kind']] ?? 0) + (int)$r['n'];
                if ($r['kind'] === 'upgrade') continue;
                $plans[$r['plan_id']] ??= ['id' => $r['plan_id'], 'name' => $r['name'], 'total' => 0, 'trial' => 0];
                $plans[$r['plan_id']]['total'] += (int)$r['n'];
                if ($r['kind'] === 'trial') $plans[$r['plan_id']]['trial'] += (int)$r['n'];
            }
            usort($plans, static fn($a, $b) => $b['total'] <=> $a['total']);
            $exp = $this->db->prepare("SELECT s.partner_id,p.name,s.plan_name,s.kind,s.ends_on FROM clinic_subscription s JOIN partner_account p ON p.id=s.partner_id
                WHERE s.kind<>'upgrade' AND s.ends_on BETWEEN ? AND ?
                AND NOT EXISTS (SELECT 1 FROM clinic_subscription n WHERE n.partner_id=s.partner_id AND n.kind<>'upgrade' AND n.starts_on>s.ends_on)
                ORDER BY s.ends_on,s.id LIMIT 8");
            $exp->execute([$day, $today->modify('+30 days')->format('Y-m-d')]);
            $cnt = $this->db->prepare("SELECT COALESCE(SUM(s.ends_on<=?),0) d7,COUNT(*) d30 FROM clinic_subscription s WHERE s.kind<>'upgrade' AND s.ends_on BETWEEN ? AND ?
                AND NOT EXISTS (SELECT 1 FROM clinic_subscription n WHERE n.partner_id=s.partner_id AND n.kind<>'upgrade' AND n.starts_on>s.ends_on)");
            $cnt->execute([$today->modify('+7 days')->format('Y-m-d'), $day, $today->modify('+30 days')->format('Y-m-d')]);
            $c = $cnt->fetch(PDO::FETCH_ASSOC);
            return ['plans' => array_values($plans), 'kinds' => $kinds, 'expiring' => $exp->fetchAll(PDO::FETCH_ASSOC),
                'expiring7' => (int)$c['d7'], 'expiring30' => (int)$c['d30']];
        });

        $safe('revenue', function () use ($months, $tz) {
            $start = (new \DateTimeImmutable($months[0].'-01', $tz))->getTimestamp();
            $q = $this->db->prepare("SELECT paid_at,amount,period,method FROM saas_order WHERE status='paid' AND paid_at>=?");
            $q->execute([$start]);
            $sub = array_fill_keys($months, 0); $add = array_fill_keys($months, 0); $card = 0; $bank = 0;
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $m = (new \DateTimeImmutable('@'.(int)$r['paid_at']))->setTimezone($tz)->format('Y-m');
                if (!isset($sub[$m])) continue;
                if ($r['period'] === 'addon') $add[$m] += (int)$r['amount']; else $sub[$m] += (int)$r['amount'];
                if ($r['method'] === 'card') $card += (int)$r['amount']; else $bank += (int)$r['amount'];
            }
            $pending = $this->db->query("SELECT COUNT(*) n,COALESCE(SUM(amount),0) t FROM saas_order WHERE status IN ('pending','review') AND method='bank'")->fetch(PDO::FETCH_ASSOC);
            $recent = $this->db->query("SELECT o.plan_name,o.period,o.amount,o.method,o.paid_at,p.name FROM saas_order o LEFT JOIN partner_account p ON p.id=o.partner_id
                WHERE o.status='paid' ORDER BY o.paid_at DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
            return ['subscription' => array_values($sub), 'addon' => array_values($add), 'card' => $card, 'bank' => $bank,
                'pendingCount' => (int)$pending['n'], 'pendingAmount' => (int)$pending['t'], 'recent' => $recent];
        });

        $safe('leads', function () use ($today) {
            $stages = $this->db->query('SELECT stage,COUNT(*) FROM clinic_lead GROUP BY stage')->fetchAll(PDO::FETCH_KEY_PAIR);
            $q = $this->db->prepare('SELECT DATE(created_at) d,COUNT(*) n FROM clinic_lead WHERE created_at>=? GROUP BY d');
            $q->execute([$today->modify('-29 days')->format('Y-m-d')]);
            $by = $q->fetchAll(PDO::FETCH_KEY_PAIR);
            $days = [];
            for ($i = 29; $i >= 0; $i--) { $d = $today->modify('-'.$i.' days')->format('Y-m-d'); $days[] = [$d, (int)($by[$d] ?? 0)]; }
            // Demodan ücretli/atanmış döneme geçen bayiler (dönüşüm).
            $conv = $this->db->query("SELECT COUNT(DISTINCT t.partner_id) demos,COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM clinic_subscription x WHERE x.partner_id=t.partner_id AND x.kind IN ('paid','assigned') AND x.starts_on>=t.starts_on) THEN t.partner_id END) won
                FROM clinic_subscription t WHERE t.kind='trial'")->fetch(PDO::FETCH_ASSOC);
            return ['stages' => array_map('intval', $stages), 'daily' => $days, 'demos' => (int)$conv['demos'], 'converted' => (int)$conv['won']];
        });

        $safe('inbox', function () {
            $support = (int)$this->db->query("SELECT COUNT(*) FROM clinic_support WHERE status='Açık'")->fetchColumn();
            $contact = 0;
            try { $contact = (int)$this->db->query("SELECT COUNT(*) FROM site_contact_message WHERE status='new'")->fetchColumn(); } catch (\PDOException) {}
            return ['support' => $support, 'contact' => $contact];
        });

        $safe('gift', function () {
            $c = new Commerce($this->db);
            return $c->giftSettings() + ['stats' => $c->giftStats()];
        });

        $safe('activity', function () {
            return $this->db->query('SELECT action,target_id,created_at FROM center_audit ORDER BY id DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC);
        });

        return $out;
    }
}
