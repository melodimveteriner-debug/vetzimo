<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

require_once __DIR__.'/CareTeam.php';
require_once __DIR__.'/CashBoxes.php';

use PDO;
use RuntimeException;

/**
 * Finans güvenceleri: çift tahsilat/satış engeli (aynı tutar + yöntem + kayıt 2 dakika içinde), POS gün sonu mutabakatı
 * (sistemdeki kart tahsilatı ↔ POS raporu, komisyon, fark) ve seçenekli tedavi/fiyat teklifi (sahibe bağlantı, onay).
 */
final class FinanceOps
{
    public const DUP_WINDOW = 120;

    public function __construct(private PDO $db) {}

    public function ensure(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_pos_recon (
            partner_id char(32) NOT NULL, branch_id varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, day date NOT NULL,
            system_cents bigint NOT NULL, pos_cents bigint NOT NULL, commission_cents bigint NOT NULL DEFAULT 0, terminal varchar(60) NOT NULL DEFAULT '',
            note varchar(500) NOT NULL DEFAULT '', by_name varchar(160) NOT NULL DEFAULT '', updated_at int unsigned NOT NULL,
            PRIMARY KEY (partner_id, branch_id, day, terminal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_quote (
            id char(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id char(32) NOT NULL, branch_id varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            patient_id varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, token_hash binary(32) NOT NULL UNIQUE, title varchar(160) NOT NULL,
            options mediumtext NOT NULL, note text NOT NULL, status varchar(20) NOT NULL DEFAULT 'Gönderildi', chosen tinyint NULL, signer varchar(120) NOT NULL DEFAULT '',
            decided_at int unsigned NULL, created_by varchar(160) NOT NULL DEFAULT '', created_at int unsigned NOT NULL, expires_at int unsigned NOT NULL,
            KEY clinic_quote_patient (partner_id, patient_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private static function cents(mixed $v): int
    {
        return (int)round(((float)str_replace(',', '.', (string)$v)) * 100);
    }

    private static function stamp(object $r): int
    {
        $t = strtotime((string)($r->createdAt ?? ''));
        return $t === false ? 0 : $t;
    }

    /**
     * Kayıt doğrulaması: yeni tahsilat/satış, 2 dakika içinde kaydedilmiş birebir aynısıyla çakışırsa reddedilir.
     * Bilerek tekrar alınıyorsa satıra duplicateOk="1" eklenir (alan kayda yazılmaz).
     */
    public static function guardDuplicates(object $next, object $original, int $now): void
    {
        $old = [];
        foreach (['collections', 'sales'] as $c) foreach ($original->$c ?? [] as $r) $old[$c][$r->id] = $r;
        $recent = static fn(object $r) => abs($now - self::stamp($r)) <= self::DUP_WINDOW;
        $seen = [];
        foreach ($next->collections ?? [] as $row) {
            if (isset($old['collections'][$row->id])) continue;
            $ok = ($row->duplicateOk ?? '') === '1'; unset($row->duplicateOk);
            $key = ($row->sale ?? '').'|'.self::cents($row->amount ?? 0).'|'.($row->method ?? '');
            if (!$ok) {
                foreach ($old['collections'] ?? [] as $o) {
                    if (($o->sale ?? '').'|'.self::cents($o->amount ?? 0).'|'.($o->method ?? '') === $key && $recent($o)) {
                        throw new RuntimeException('Çift tahsilat engellendi: aynı satışa aynı tutar ve yöntemle 2 dakika içinde tahsilat zaten kaydedildi. Bilerek tekrar alıyorsanız “Yine de kaydet” ile onaylayın.', 409);
                    }
                }
                if (isset($seen[$key])) throw new RuntimeException('Aynı tahsilat bu kayıtta iki kez yer alıyor.', 409);
            }
            $seen[$key] = true;
        }
        foreach ($next->sales ?? [] as $row) {
            if (isset($old['sales'][$row->id])) continue;
            $ok = ($row->duplicateOk ?? '') === '1'; unset($row->duplicateOk);
            if ($ok || ($row->client ?? '') === '') continue;
            // Büyükbaşta hasta alanı boştur; aynı çiftçiye farklı hayvanlar için yapılan satışlar çift sayılmaz.
            $key = ($row->client ?? '').'|'.($row->patient ?? '').'|'.(is_string($row->animal ?? null) ? $row->animal : '').'|'.(is_string($row->farm ?? null) ? $row->farm : '').'|'.self::cents($row->amount ?? 0).'|'.md5((string)($row->items ?? '').'|'.($row->detail ?? ''));
            foreach ($old['sales'] ?? [] as $o) {
                $ok2 = ($o->client ?? '').'|'.($o->patient ?? '').'|'.(is_string($o->animal ?? null) ? $o->animal : '').'|'.(is_string($o->farm ?? null) ? $o->farm : '').'|'.self::cents($o->amount ?? 0).'|'.md5((string)($o->items ?? '').'|'.($o->detail ?? ''));
                if ($ok2 === $key && $recent($o)) throw new RuntimeException('Çift satış engellendi: aynı müşteriye aynı kalemlerle 2 dakika içinde satış zaten kaydedildi. Bilerek tekrar kaydediyorsanız “Yine de kaydet” ile onaylayın.', 409);
            }
        }
    }

    private static function guard(array $actor, bool $write, string $collection = 'collections'): void
    {
        if (!ClinicAccess::allowed($actor, $collection, $write)) throw new RuntimeException('Bu işlem için muhasebe yetkiniz yok.', 403);
    }

    /** @return array{0:string,1:string} [veri şubesi, fiziksel şube] */
    private static function branchOf(array $actor, object $state, string $want): array
    {
        if ($actor['role'] !== 'dealer') {
            $b = ClinicAccess::branch($state, (string)$actor['branch_id']);
            if (!$b) throw new RuntimeException('Şube bulunamadı.', 422);
            return [(($b->sharedWith ?? '') ?: $b->id), $b->id];
        }
        foreach ($state->branches ?? [] as $b) if ($b->id === $want && ($b->status ?? '') !== 'Pasif') return [(($b->sharedWith ?? '') ?: $b->id), $b->id];
        throw new RuntimeException('Şube seçin.', 422);
    }

    /** Günün kart tahsilatları: satış ilk tahsilatı (yöntem Kart) + tahsilat satırları (yöntem Kart). */
    /**
     * $at: işlemin fiilen yapıldığı şube. Ortak kayıt kullanan şubede satışlar veri şubesine yazılır ve atBranch alanı
     * fiziksel şubeyi taşır; atBranch'ı olmayan (eski) kayıtlar veri şubesinin kendisine sayılır.
     */
    private static function atMatches(object $row, string $data, ?string $at, array $group = []): bool
    {
        if ($at === null) return true;
        $mark = CashBoxes::physical($row, $data, $group);
        return $at === $data ? ($mark === '' || $mark === $data) : $mark === $at;
    }

    public static function cardTotals(object $state, string $branch, string $day, ?string $at = null): array
    {
        $rows = [];
        $group = []; foreach ($state->branches ?? [] as $b) if (is_object($b) && isset($b->id)) $group[(string)$b->id] = (string)((($b->sharedWith ?? '') ?: $b->id));
        foreach ($state->sales ?? [] as $s) {
            if (($s->branch ?? '') !== $branch || substr((string)($s->date ?? ''), 0, 10) !== $day || ($s->method ?? '') !== 'Kart' || !self::atMatches($s, $branch, $at, $group)) continue;
            $c = self::cents($s->paid ?? 0); if ($c > 0) $rows[] = ['kind' => 'Satış', 'id' => $s->id, 'cents' => $c, 'time' => substr((string)($s->createdAt ?? ''), 11, 5), 'client' => $s->client ?? ''];
        }
        foreach ($state->collections ?? [] as $c) {
            if (($c->branch ?? '') !== $branch || substr((string)($c->date ?? ''), 0, 10) !== $day || ($c->method ?? '') !== 'Kart' || !self::atMatches($c, $branch, $at, $group)) continue;
            $rows[] = ['kind' => 'Tahsilat', 'id' => $c->id, 'cents' => self::cents($c->amount ?? 0), 'time' => substr((string)($c->createdAt ?? ''), 11, 5), 'client' => ''];
        }
        return ['rows' => $rows, 'total' => array_sum(array_column($rows, 'cents'))];
    }

    public function pos(WorkspaceRepository $repo, array $actor, ?object $in, string $branch, string $day, int $now): array
    {
        self::guard($actor, $in !== null);
        $this->ensure();
        $state = $repo->load('partner:'.$actor['partner_id'])['state'];
        if ($in === null && $branch === '*' && $actor['role'] === 'dealer') return $this->posSummary($state, (string)$actor['partner_id'], $day, $now);
        [$dataBranch, $branch] = self::branchOf($actor, $state, $in !== null ? (string)($in->branch ?? '') : $branch);
        $day = $in !== null ? (string)($in->day ?? '') : $day;
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) || $day > CareTeam::today($now)) throw new RuntimeException('Geçerli bir gün seçin.', 422);
        $sys = self::cardTotals($state, $dataBranch, $day, $branch);
        if ($in !== null) {
            $pos = self::cents($in->pos ?? ''); $com = self::cents($in->commission ?? 0);
            if ($pos < 0 || $com < 0 || $com > $pos) throw new RuntimeException('POS tutarı ve komisyon geçersiz.', 422);
            $terminal = mb_substr(trim((string)($in->terminal ?? '')), 0, 60);
            $this->db->prepare('INSERT INTO clinic_pos_recon(partner_id,branch_id,day,system_cents,pos_cents,commission_cents,terminal,note,by_name,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE system_cents=VALUES(system_cents), pos_cents=VALUES(pos_cents), commission_cents=VALUES(commission_cents), note=VALUES(note), by_name=VALUES(by_name), updated_at=VALUES(updated_at)')
                ->execute([$actor['partner_id'], $branch, $day, $sys['total'], $pos, $com, $terminal, mb_substr(trim((string)($in->note ?? '')), 0, 500),
                    mb_substr((string)(($actor['name'] ?? '') ?: ($actor['identifier'] ?? '')), 0, 160), $now]);
        }
        $q = $this->db->prepare('SELECT day, system_cents, pos_cents, commission_cents, terminal, note, by_name, updated_at FROM clinic_pos_recon WHERE partner_id=? AND branch_id=? ORDER BY day DESC, terminal LIMIT 60');
        $q->execute([$actor['partner_id'], $branch]);
        $history = array_map(static fn($r) => ['day' => $r['day'], 'system' => (int)$r['system_cents'], 'pos' => (int)$r['pos_cents'], 'commission' => (int)$r['commission_cents'],
            'diff' => (int)$r['pos_cents'] - (int)$r['system_cents'], 'net' => (int)$r['pos_cents'] - (int)$r['commission_cents'], 'terminal' => $r['terminal'], 'note' => $r['note'], 'by' => $r['by_name'], 'at' => (int)$r['updated_at']], $q->fetchAll(PDO::FETCH_ASSOC));
        return ['branch' => $branch, 'day' => $day, 'system' => $sys, 'history' => $history];
    }

    /** Yönetici: seçilen günde her şubenin kart tahsilatı, girilen POS toplamı ve farkı; ortak kayıtlı şubeler işlemin yapıldığı şubeye göre ayrılır. */
    private function posSummary(object $state, string $partner, string $day, int $now): array
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) || $day > CareTeam::today($now)) throw new RuntimeException('Geçerli bir gün seçin.', 422);
        $q = $this->db->prepare('SELECT branch_id, SUM(pos_cents) p, SUM(commission_cents) c, COUNT(*) n FROM clinic_pos_recon WHERE partner_id=? AND day=? GROUP BY branch_id');
        $q->execute([$partner, $day]);
        $saved = []; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $saved[$r['branch_id']] = $r;
        $rows = [];
        $names = []; foreach ($state->branches ?? [] as $b) $names[$b->id] = (string)($b->name ?? $b->id);
        foreach ($state->branches ?? [] as $b) {
            if (($b->status ?? '') === 'Pasif') continue;
            $data = ($b->sharedWith ?? '') ?: $b->id;
            $sys = self::cardTotals($state, $data, $day, $b->id)['total'];
            $r = $saved[$b->id] ?? null;
            $rows[] = ['branch' => $b->id, 'name' => (string)($b->name ?? $b->id), 'sharedWith' => $data !== $b->id ? ($names[$data] ?? $data) : '', 'system' => $sys, 'pos' => $r ? (int)$r['p'] : null,
                'commission' => $r ? (int)$r['c'] : 0, 'diff' => $r ? (int)$r['p'] - $sys : null, 'status' => $r ? ((int)$r['p'] === $sys ? 'ok' : 'diff') : ($sys > 0 ? 'missing' : 'empty')];
        }
        $sum = static fn(string $k) => array_sum(array_map(static fn($r) => (int)($r[$k] ?? 0), $rows));
        return ['branch' => '*', 'day' => $day, 'summary' => $rows, 'totals' => ['system' => $sum('system'), 'pos' => $sum('pos'), 'commission' => $sum('commission'), 'diff' => $sum('pos') - array_sum(array_map(static fn($r) => $r['pos'] === null ? 0 : $r['system'], $rows))]];
    }

    // ---- Tedavi seçenekleri ve fiyat teklifi ----
    private static function options(mixed $raw): array
    {
        $out = [];
        foreach (array_slice(is_array($raw) ? $raw : [], 0, 3) as $o) {
            $o = (array)$o;
            $name = mb_substr(trim((string)($o['name'] ?? '')), 0, 80);
            $items = [];
            foreach (array_slice(is_array($o['items'] ?? null) ? $o['items'] : [], 0, 40) as $it) {
                $it = (array)$it;
                $label = mb_substr(trim((string)($it['name'] ?? '')), 0, 160);
                $qty = (float)str_replace(',', '.', (string)($it['qty'] ?? 1));
                $price = self::cents($it['price'] ?? 0);
                if ($label === '' || $qty <= 0 || $qty > 10000 || $price < 0 || $price > 1e11) continue;
                $items[] = ['name' => $label, 'qty' => $qty, 'price' => $price, 'total' => (int)round($qty * $price)];
            }
            if ($name === '' || !$items) continue;
            $discount = max(0, min(100, (float)($o['discount'] ?? 0)));
            $sub = array_sum(array_column($items, 'total'));
            $out[] = ['name' => $name, 'items' => $items, 'note' => mb_substr(trim((string)($o['note'] ?? '')), 0, 1000), 'discount' => $discount,
                'subtotal' => $sub, 'total' => (int)round($sub * (1 - $discount / 100)), 'days' => max(0, min(365, (int)($o['days'] ?? 0)))];
        }
        if (!$out) throw new RuntimeException('En az bir seçenek ve en az bir kalem girin.', 422);
        return $out;
    }

    public function quote(WorkspaceRepository $repo, array $actor, ?object $in, string $patient, int $now, string $origin): array
    {
        self::guard($actor, $in !== null, 'sales');
        $this->ensure();
        $partner = (string)$actor['partner_id'];
        if ($in === null) {
            if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $patient)) throw new RuntimeException('Hasta seçin.', 422);
            $q = $this->db->prepare('SELECT id,title,options,note,status,chosen,signer,decided_at,created_by,created_at,expires_at FROM clinic_quote WHERE partner_id=? AND patient_id=? ORDER BY created_at DESC LIMIT 30');
            $q->execute([$partner, $patient]);
            return ['quotes' => array_map(static fn($r) => ['id' => $r['id'], 'title' => $r['title'], 'options' => json_decode($r['options'], true) ?: [], 'note' => $r['note'],
                'status' => (int)$r['expires_at'] < $now && $r['status'] === 'Gönderildi' ? 'Süresi doldu' : $r['status'], 'chosen' => $r['chosen'] === null ? null : (int)$r['chosen'],
                'signer' => $r['signer'], 'decidedAt' => $r['decided_at'] === null ? null : (int)$r['decided_at'], 'by' => $r['created_by'], 'createdAt' => (int)$r['created_at'], 'expiresAt' => (int)$r['expires_at']], $q->fetchAll(PDO::FETCH_ASSOC))];
        }
        $action = (string)($in->action ?? '');
        if ($action === 'create') {
            $pid = (string)($in->patient ?? '');
            $state = $repo->load('partner:'.$partner)['state'];
            $p = null; foreach ($state->patients ?? [] as $x) if ($x->id === $pid) $p = $x;
            if (!$p) throw new RuntimeException('Hasta bulunamadı.', 404);
            $opts = self::options(json_decode(json_encode($in->options ?? []), true));
            $days = max(1, min(60, (int)($in->days ?? 14)));
            $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
            $id = bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO clinic_quote(id,partner_id,branch_id,patient_id,token_hash,title,options,note,created_by,created_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $partner, $p->branch, $pid, hash('sha256', $token, true), mb_substr(trim((string)($in->title ?? '')) ?: 'Tedavi seçenekleri ve fiyat teklifi', 0, 160),
                    json_encode($opts, JSON_UNESCAPED_UNICODE), mb_substr(trim((string)($in->note ?? '')), 0, 2000), mb_substr((string)(($actor['name'] ?? '') ?: ($actor['identifier'] ?? '')), 0, 160), $now, $now + $days * 86400]);
            return ['id' => $id, 'url' => rtrim($origin, '/').'/teklif/'.$token];
        }
        if ($action === 'cancel') {
            $this->db->prepare("UPDATE clinic_quote SET status='İptal' WHERE id=? AND partner_id=? AND status='Gönderildi'")->execute([(string)($in->id ?? ''), $partner]);
            return ['ok' => true];
        }
        throw new RuntimeException('İşlem geçersiz.', 422);
    }

    private static function findQuote(PDO $db, string $token): ?array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{20,64}\z/', $token)) return null;
        try { $q = $db->prepare('SELECT * FROM clinic_quote WHERE token_hash=?'); $q->execute([hash('sha256', $token, true)]); return $q->fetch(PDO::FETCH_ASSOC) ?: null; }
        catch (\PDOException) { return null; }
    }

    /** Hasta sahibi seçenek onayı veya ret (tek sefer; eşzamanlı onaylarda yalnız ilki geçerli). */
    public static function decide(PDO $db, string $token, array $post, int $now): void
    {
        $row = self::findQuote($db, $token);
        if (!$row || $row['status'] !== 'Gönderildi' || (int)$row['expires_at'] < $now) throw new RuntimeException('Bu teklif artık yanıtlanamaz.', 410);
        $signer = mb_substr(trim((string)($post['signer'] ?? '')), 0, 120);
        if (mb_strlen($signer) < 3) throw new RuntimeException('Adınızı ve soyadınızı yazın.', 422);
        if (($post['decision'] ?? '') === 'reject') {
            $u = $db->prepare("UPDATE clinic_quote SET status='Reddedildi', signer=?, decided_at=? WHERE id=? AND status='Gönderildi'");
            $u->execute([$signer, $now, $row['id']]);
        } else {
            $opts = json_decode($row['options'], true) ?: [];
            $choice = (int)($post['choice'] ?? -1);
            if (!isset($opts[$choice])) throw new RuntimeException('Bir seçenek işaretleyin.', 422);
            if (($post['consent'] ?? '') !== '1') throw new RuntimeException('Onay kutusunu işaretleyin.', 422);
            $u = $db->prepare("UPDATE clinic_quote SET status='Onaylandı', chosen=?, signer=?, decided_at=? WHERE id=? AND status='Gönderildi'");
            $u->execute([$choice, $signer, $now, $row['id']]);
        }
        if ($u->rowCount() !== 1) throw new RuntimeException('Bu teklif az önce yanıtlandı.', 409);
    }

    public static function quotePage(PDO $db, string $token, int $now, string $notice = ''): string
    {
        $row = self::findQuote($db, $token);
        $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $money = static fn(int $c) => number_format($c / 100, 2, ',', '.').' ₺';
        $date = static fn(int $t) => (new \DateTimeImmutable('@'.$t))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('d.m.Y');
        $css = '<style>:root{--ink:#1f1b2e;--muted:#5b5670;--line:#e4e0f0;--paper:#fff;--bg:#f6f4fb;--accent:#6d28d9}@media (prefers-color-scheme:dark){:root{--ink:#ece9f6;--muted:#a8a3bd;--line:#332d48;--paper:#1b1729;--bg:#120f1c;--accent:#a78bfa}}
*{box-sizing:border-box}body{margin:0;font:15px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--bg);color:var(--ink)}main{max-width:860px;margin:0 auto;padding:20px max(16px,env(safe-area-inset-left))}
.card{background:var(--paper);border:1px solid var(--line);border-radius:16px;padding:16px 18px;margin:12px 0}h1{font-size:1.35rem;margin:.2em 0}h2{font-size:1.05rem;margin:0 0 8px}.muted{color:var(--muted)}
.opts{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px}.opt{display:grid;gap:8px;border:2px solid var(--line);border-radius:14px;padding:14px;cursor:pointer;min-width:0}
.opt:has(input:checked){border-color:var(--accent);box-shadow:0 0 0 3px color-mix(in srgb,var(--accent) 20%,transparent)}.opt table{width:100%;border-collapse:collapse;font-size:.9rem}.opt td{padding:3px 0;border-bottom:1px solid var(--line);overflow-wrap:anywhere}.opt td:last-child{text-align:end;white-space:nowrap}
.total{font-size:1.3rem;font-weight:700}label.f{display:grid;gap:4px;margin:8px 0;font-weight:600}input[type=text]{font:inherit;padding:10px;border:1px solid var(--line);border-radius:10px;background:var(--paper);color:var(--ink);width:100%}
.row{display:flex;flex-wrap:wrap;gap:10px}button{font:inherit;font-weight:600;padding:10px 18px;border:0;border-radius:12px;background:var(--accent);color:#fff;cursor:pointer}button.no{background:transparent;color:#b91c1c;border:1px solid #b91c1c}.ok{border-color:#16a34a}.err{border-color:#dc2626}</style>';
        $head = '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Fiyat teklifi</title>'.$css.'</head><body><main>';
        if (!$row) return $head.'<div class="card"><h1>Teklif bulunamadı</h1><p class="muted">Bağlantı geçersiz.</p></div></main></body></html>';
        $q = $db->prepare('SELECT name, phone FROM partner_account WHERE id=?'); $q->execute([$row['partner_id']]); $clinic = $q->fetch(PDO::FETCH_ASSOC) ?: ['name' => '', 'phone' => ''];
        $opts = json_decode($row['options'], true) ?: [];
        $open = $row['status'] === 'Gönderildi' && (int)$row['expires_at'] >= $now;
        $html = '<div class="card"><h1>'.$h($row['title']).'</h1><p class="muted">'.$h($clinic['name']).' · '.$h($clinic['phone']).' · Geçerlilik: '.$h($date((int)$row['expires_at'])).'</p>'.($row['note'] !== '' ? '<p>'.nl2br($h($row['note'])).'</p>' : '').'</div>';
        $html .= ($notice !== '' ? '<div class="card '.($notice === 'ok' ? 'ok' : 'err').'">'.($notice === 'ok' ? 'Yanıtınız kliniğe iletildi. Teşekkür ederiz.' : $h($notice)).'</div>' : '');
        $html .= $open ? '<form method="post">' : '';
        $html .= '<div class="opts">';
        foreach ($opts as $i => $o) {
            $rows = ''; foreach ($o['items'] as $it) $rows .= '<tr><td>'.$h($it['name']).($it['qty'] != 1 ? ' × '.$h(rtrim(rtrim(number_format($it['qty'], 2, ',', ''), '0'), ',')) : '').'</td><td>'.$h($money($it['total'])).'</td></tr>';
            $chosen = $row['chosen'] !== null && (int)$row['chosen'] === $i;
            $html .= '<label class="opt"'.($chosen ? ' style="border-color:#16a34a"' : '').'>'.($open ? '<span><input type="radio" name="choice" value="'.$i.'" required> <b>'.$h($o['name']).'</b></span>' : '<b>'.$h($o['name']).($chosen ? ' ✓' : '').'</b>')
                .'<table>'.$rows.'</table>'.($o['discount'] > 0 ? '<span class="muted">Ara toplam '.$h($money($o['subtotal'])).' · indirim %'.$h($o['discount']).'</span>' : '')
                .'<span class="total">'.$h($money($o['total'])).'</span>'.($o['days'] ? '<span class="muted">Tahmini süre: '.$h($o['days']).' gün</span>' : '').($o['note'] !== '' ? '<span class="muted">'.$h($o['note']).'</span>' : '').'</label>';
        }
        $html .= '</div>';
        if ($open) {
            $html .= '<div class="card"><label class="f">Adınız soyadınız<input type="text" name="signer" maxlength="120" required autocomplete="name"></label><label class="row" style="align-items:center;gap:8px;font-weight:500"><input type="checkbox" name="consent" value="1"> Seçtiğim seçeneğin içeriğini ve tahmini ücretini okudum; tedavi sırasında değişiklik gerekirse hekimin beni bilgilendireceğini kabul ediyorum.</label>'
                .'<div class="row"><button type="submit" name="decision" value="accept">Seçeneği onayla</button><button type="submit" name="decision" value="reject" class="no" formnovalidate>Teklifi reddet</button></div><p class="muted">Fiyatlar tahminidir; muayene ve tetkik bulgularına göre değişebilir.</p></div></form>';
        } else {
            $html .= '<div class="card"><b>Durum: '.$h((int)$row['expires_at'] < $now && $row['status'] === 'Gönderildi' ? 'Süresi doldu' : $row['status']).'</b>'.($row['signer'] !== '' ? ' · '.$h($row['signer']) : '').'</div>';
        }
        return $head.$html.'</main></body></html>';
    }
}
