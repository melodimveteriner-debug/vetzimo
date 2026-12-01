<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * Bakım ekibi: hastaya ortak sahip, bakım veren ve ödeme sorumlusu ekleme (isteğe bağlı bitiş tarihli, hasta sahibi
 * uygulamasında görünür) ile sevk / ikinci görüş paylaşımı (süreli, tek kullanımlık bağlantı, otomatik vaka özeti,
 * karşı hekimin yazılı yanıtı).
 */
final class CareTeam
{
    public const ROLES = ['Ortak sahip', 'Bakım veren', 'Ödeme sorumlusu'];
    public const KINDS = ['Sevk', 'İkinci görüş'];
    public const PARTS = ['exams', 'labs', 'prescriptions', 'vaccines', 'weights'];

    public function __construct(private PDO $db) {}

    public function ensure(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_patient_access (
            partner_id char(32) NOT NULL, patient_id varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            client_id varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, role varchar(40) NOT NULL, until date NULL,
            portal tinyint(1) NOT NULL DEFAULT 1, note varchar(300) NOT NULL DEFAULT '', created_by varchar(160) NOT NULL DEFAULT '',
            created_at int unsigned NOT NULL, PRIMARY KEY (partner_id, patient_id, client_id), KEY clinic_patient_access_client (partner_id, client_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_case_share (
            id char(32) CHARACTER SET ascii NOT NULL PRIMARY KEY, partner_id char(32) NOT NULL, patient_id varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            token_hash binary(32) NOT NULL UNIQUE, kind varchar(20) NOT NULL, recipient varchar(160) NOT NULL DEFAULT '', note text NOT NULL,
            summary mediumtext NOT NULL, created_by varchar(160) NOT NULL DEFAULT '', created_at int unsigned NOT NULL, expires_at int unsigned NOT NULL,
            revoked tinyint(1) NOT NULL DEFAULT 0, replies mediumtext NOT NULL, views int unsigned NOT NULL DEFAULT 0, seen_at int unsigned NOT NULL DEFAULT 0,
            KEY clinic_case_share_patient (partner_id, patient_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private static function id(mixed $v, string $what): string
    {
        if (!is_string($v) || !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $v)) throw new RuntimeException($what.' seçin.', 422);
        return $v;
    }

    private static function who(array $actor): string
    {
        return mb_substr((string)(($actor['name'] ?? '') !== '' ? $actor['name'] : ($actor['identifier'] ?? 'Personel')), 0, 160);
    }

    private static function patient(object $state, array $actor, string $id): object
    {
        foreach ($state->patients ?? [] as $p) {
            if (($p->id ?? '') !== $id) continue;
            if ($actor['role'] !== 'dealer') {
                $branch = ClinicAccess::branch($state, (string)$actor['branch_id']);
                $data = $branch ? (($branch->sharedWith ?? '') ?: $branch->id) : '';
                if (($p->branch ?? '') !== $data) break;
            }
            return $p;
        }
        throw new RuntimeException('Hasta bulunamadı.', 404);
    }

    private static function guard(array $actor, string $feature, bool $write): void
    {
        if (!ClinicAccess::allowed($actor, 'patients', $write)) throw new RuntimeException('Hasta kayıtları için yetkiniz yok.', 403);
        if (!ClinicAccess::feature($actor, $feature, $write)) throw new RuntimeException('Bu özellik paketinizde veya yetkinizde kapalı.', 403);
    }

    public static function today(int $now): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
    }

    /** Hasta sahibi portalı: bu müşterinin ortak sahip / bakım veren olarak erişebildiği hastalar (süresi dolmamış). */
    public static function portalPatients(PDO $db, string $partner, string $client, int $now): array
    {
        try {
            $q = $db->prepare("SELECT patient_id, role FROM clinic_patient_access WHERE partner_id=? AND client_id=? AND portal=1 AND (until IS NULL OR until>=?)");
            $q->execute([$partner, $client, self::today($now)]);
            return $q->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (\PDOException $e) {
            if ($e->getCode() === '42S02') return [];
            throw $e;
        }
    }

    public function list(WorkspaceRepository $repo, array $actor, string $patient, int $now): array
    {
        self::guard($actor, 'careTeam', false);
        $this->ensure();
        $patient = self::id($patient, 'Hasta');
        $state = $repo->load('partner:'.$actor['partner_id'])['state'];
        $p = self::patient($state, $actor, $patient);
        $clients = []; foreach ($state->clients ?? [] as $c) $clients[$c->id] = $c;
        $q = $this->db->prepare('SELECT client_id, role, until, portal, note, created_by, created_at FROM clinic_patient_access WHERE partner_id=? AND patient_id=? ORDER BY created_at');
        $q->execute([$actor['partner_id'], $patient]);
        $today = self::today($now);
        $access = array_map(static fn($r) => ['client' => $r['client_id'], 'name' => $clients[$r['client_id']]->name ?? '—', 'phone' => $clients[$r['client_id']]->phone ?? '',
            'role' => $r['role'], 'until' => $r['until'] ?? '', 'portal' => (bool)$r['portal'], 'note' => $r['note'], 'by' => $r['created_by'],
            'active' => $r['until'] === null || $r['until'] >= $today], $q->fetchAll());
        $shares = [];
        if (ClinicAccess::feature($actor, 'referral')) {
            $q = $this->db->prepare('SELECT id, kind, recipient, note, created_by, created_at, expires_at, revoked, replies, views, seen_at FROM clinic_case_share WHERE partner_id=? AND patient_id=? ORDER BY created_at DESC LIMIT 50');
            $q->execute([$actor['partner_id'], $patient]);
            foreach ($q->fetchAll() as $r) {
                $replies = json_decode($r['replies'] ?: '[]', true) ?: [];
                $shares[] = ['id' => $r['id'], 'kind' => $r['kind'], 'recipient' => $r['recipient'], 'note' => $r['note'], 'by' => $r['created_by'],
                    'createdAt' => (int)$r['created_at'], 'expiresAt' => (int)$r['expires_at'], 'revoked' => (bool)$r['revoked'], 'views' => (int)$r['views'],
                    'replies' => $replies, 'unread' => count(array_filter($replies, static fn($x) => ($x['at'] ?? 0) > (int)$r['seen_at']))];
            }
            $this->db->prepare('UPDATE clinic_case_share SET seen_at=GREATEST(?,UNIX_TIMESTAMP()) WHERE partner_id=? AND patient_id=?')->execute([$now, $actor['partner_id'], $patient]);
        }
        return ['patient' => $patient, 'owner' => $p->owner ?? '', 'access' => $access, 'shares' => $shares, 'roles' => self::ROLES];
    }

    public function act(WorkspaceRepository $repo, array $actor, object $in, int $now, string $origin): array
    {
        $this->ensure();
        $action = (string)($in->action ?? '');
        $patient = self::id($in->patient ?? null, 'Hasta');
        if (in_array($action, ['access-add', 'access-remove'], true)) {
            self::guard($actor, 'careTeam', true);
            $state = $repo->load('partner:'.$actor['partner_id'])['state'];
            $p = self::patient($state, $actor, $patient);
            $client = self::id($in->client ?? null, 'Kişi');
            if ($action === 'access-remove') {
                $this->db->prepare('DELETE FROM clinic_patient_access WHERE partner_id=? AND patient_id=? AND client_id=?')->execute([$actor['partner_id'], $patient, $client]);
                return ['ok' => true];
            }
            $found = null; foreach ($state->clients ?? [] as $c) if ($c->id === $client && $c->branch === $p->branch) $found = $c;
            if (!$found) throw new RuntimeException('Kişi bu şubenin müşteri listesinde bulunamadı; önce müşteri kaydını oluşturun.', 422);
            if ($client === ($p->owner ?? '')) throw new RuntimeException('Bu kişi zaten hastanın sahibi.', 409);
            $role = (string)($in->role ?? '');
            if (!in_array($role, self::ROLES, true)) throw new RuntimeException('Rol seçin.', 422);
            $until = (string)($in->until ?? '');
            if ($until !== '' && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $until) || $until < self::today($now))) throw new RuntimeException('Bitiş tarihi bugün veya ileri bir tarih olmalı.', 422);
            $note = mb_substr(trim((string)($in->note ?? '')), 0, 300);
            $this->db->prepare('INSERT INTO clinic_patient_access(partner_id,patient_id,client_id,role,until,portal,note,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE role=VALUES(role), until=VALUES(until), portal=VALUES(portal), note=VALUES(note)')
                ->execute([$actor['partner_id'], $patient, $client, $role, $until !== '' ? $until : null, ($in->portal ?? true) ? 1 : 0, $note, self::who($actor), $now]);
            return ['ok' => true];
        }
        if ($action === 'summary') {
            self::guard($actor, 'referral', false);
            $state = $repo->load('partner:'.$actor['partner_id'])['state'];
            return ['summary' => self::summary($state, self::patient($state, $actor, $patient), self::PARTS, $now)];
        }
        if ($action === 'share-create') {
            self::guard($actor, 'referral', true);
            $kind = (string)($in->kind ?? '');
            if (!in_array($kind, self::KINDS, true)) throw new RuntimeException('Paylaşım türünü seçin.', 422);
            $parts = array_values(array_intersect(self::PARTS, is_array($in->parts ?? null) ? $in->parts : self::PARTS));
            $days = (int)($in->days ?? 14);
            if ($days < 1 || $days > 60) throw new RuntimeException('Geçerlilik 1–60 gün olmalı.', 422);
            $state = $repo->load('partner:'.$actor['partner_id'])['state'];
            $p = self::patient($state, $actor, $patient);
            $summary = self::summary($state, $p, $parts, $now);
            $q = $this->db->prepare('SELECT name, phone FROM partner_account WHERE id=?'); $q->execute([$actor['partner_id']]);
            $summary['clinic'] = ($q->fetch() ?: ['name' => '', 'phone' => '']);
            $summary['note'] = mb_substr(trim((string)($in->note ?? '')), 0, 2000);
            $summary['kind'] = $kind; $summary['by'] = self::who($actor);
            $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
            $id = bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO clinic_case_share(id,partner_id,patient_id,token_hash,kind,recipient,note,summary,created_by,created_at,expires_at,replies) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $actor['partner_id'], $patient, hash('sha256', $token, true), $kind, mb_substr(trim((string)($in->recipient ?? '')), 0, 160), $summary['note'],
                    json_encode($summary, JSON_UNESCAPED_UNICODE), self::who($actor), $now, $now + $days * 86400, '[]']);
            return ['id' => $id, 'url' => rtrim($origin, '/').'/vaka/'.$token, 'expiresAt' => $now + $days * 86400];
        }
        if ($action === 'share-revoke') {
            self::guard($actor, 'referral', true);
            $sid = (string)($in->id ?? '');
            if (!preg_match('/\A[a-f0-9]{32}\z/', $sid)) throw new RuntimeException('Paylaşım bulunamadı.', 404);
            $this->db->prepare('UPDATE clinic_case_share SET revoked=1 WHERE id=? AND partner_id=? AND patient_id=?')->execute([$sid, $actor['partner_id'], $patient]);
            return ['ok' => true];
        }
        throw new RuntimeException('İşlem geçersiz.', 422);
    }

    /** Otomatik vaka özeti: kimlik, uyarılar, son muayeneler, tetkikler, aktif ilaçlar, aşılar ve kilo eğrisi. */
    public static function summary(object $state, object $p, array $parts, int $now): array
    {
        $pid = $p->id;
        $take = static function (string $coll, callable $map, int $limit) use ($state, $pid): array {
            $rows = array_values(array_filter($state->$coll ?? [], static fn($r) => ($r->patient ?? '') === $pid));
            usort($rows, static fn($a, $b) => strcmp((string)($b->date ?? ''), (string)($a->date ?? '')));
            return array_map($map, array_slice($rows, 0, $limit));
        };
        $owner = ''; foreach ($state->clients ?? [] as $c) if ($c->id === ($p->owner ?? '')) $owner = $c->name ?? '';
        $out = ['generatedAt' => $now, 'patient' => [
            'name' => $p->name ?? '', 'species' => $p->species ?? '', 'breed' => $p->breed ?? '', 'sex' => $p->sex ?? '', 'birth' => $p->birth ?? '',
            'birthAccuracy' => $p->birthAccuracy ?? '', 'neutered' => $p->neutered ?? '', 'chip' => $p->chip ?? '', 'owner' => $owner,
            'allergies' => $p->allergies ?? '', 'chronic' => $p->chronic ?? '', 'warning' => $p->warning ?? '', 'status' => $p->status ?? 'Aktif']];
        $t = static fn($v, int $n = 600) => mb_substr(trim((string)$v), 0, $n);
        if (in_array('exams', $parts, true)) $out['exams'] = $take('exams', static fn($e) => ['date' => $e->date ?? '', 'title' => $t($e->title ?? '', 160),
            'complaint' => $t($e->complaint ?? ''), 'findings' => $t($e->findings ?? ''), 'assessment' => $t($e->assessment ?? ''), 'problems' => $t($e->problems ?? ''),
            'differentials' => $t($e->differentials ?? ''), 'plan' => $t($e->plan ?? ''), 'vitals' => array_filter(['T' => $e->temperature ?? '', 'P' => $e->pulse ?? '',
            'R' => $e->respiratory ?? '', 'kg' => $e->weight ?? '', 'BCS' => $e->bcs ?? '', 'pain' => $e->pain ?? '']), 'signed' => !empty($e->signedAt)], 6);
        if (in_array('labs', $parts, true)) $out['labs'] = $take('labs', static fn($l) => ['date' => $l->date ?? '', 'title' => $t($l->title ?? '', 160), 'kind' => $l->kind ?? '',
            'result' => $t($l->result ?? '', 1200), 'values' => ($l->verified ?? '') === 'Evet' ? $t($l->values ?? '', 4000) : ''], 8);
        if (in_array('prescriptions', $parts, true)) $out['prescriptions'] = $take('prescriptions', static fn($r) => ['date' => $r->date ?? '', 'drug' => $t($r->drug ?? '', 160),
            'dose' => $t($r->dose ?? '', 80), 'frequency' => $t($r->frequency ?? '', 80), 'duration' => $t($r->duration ?? '', 80), 'route' => $t($r->route ?? '', 60)], 10);
        if (in_array('vaccines', $parts, true)) $out['vaccines'] = $take('followups', static fn($f) => ['date' => ($f->done ?? '') ?: ($f->date ?? ''), 'title' => $t($f->title ?? '', 120),
            'kind' => $f->kind ?? '', 'status' => $f->status ?? ''], 12);
        if (in_array('weights', $parts, true)) $out['weights'] = $take('weights', static fn($w) => ['date' => $w->date ?? '', 'weight' => $w->weight ?? ''], 10);
        return $out;
    }

    private static function find(PDO $db, string $token): ?array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{20,64}\z/', $token)) return null;
        try {
            $q = $db->prepare('SELECT * FROM clinic_case_share WHERE token_hash=?');
            $q->execute([hash('sha256', $token, true)]);
            return $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\PDOException) { return null; }
    }

    /** Karşı hekimin yanıtı (hesapsız form). */
    public static function reply(PDO $db, string $token, array $post, int $now): void
    {
        $row = self::find($db, $token);
        if (!$row || $row['revoked'] || (int)$row['expires_at'] < $now) throw new RuntimeException('Bağlantının süresi dolmuş veya geri alınmış.', 410);
        $name = mb_substr(trim((string)($post['name'] ?? '')), 0, 120);
        $clinic = mb_substr(trim((string)($post['clinic'] ?? '')), 0, 160);
        $text = mb_substr(trim((string)($post['text'] ?? '')), 0, 4000);
        if ($name === '' || mb_strlen($text) < 5) throw new RuntimeException('Adınızı ve en az 5 karakterlik görüşünüzü yazın.', 422);
        $db->beginTransaction();
        try {
            $q = $db->prepare('SELECT replies FROM clinic_case_share WHERE id=? FOR UPDATE'); $q->execute([$row['id']]);
            $list = json_decode((string)$q->fetchColumn() ?: '[]', true) ?: [];
            if (count($list) >= 10) throw new RuntimeException('Bu paylaşım için en fazla 10 yanıt yazılabilir.', 429);
            $list[] = ['at' => $now, 'name' => $name, 'clinic' => $clinic, 'text' => $text];
            $db->prepare('UPDATE clinic_case_share SET replies=? WHERE id=?')->execute([json_encode($list, JSON_UNESCAPED_UNICODE), $row['id']]);
            $db->commit();
        } catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }

    /** Hesapsız, salt okunur vaka sayfası (JavaScript gerektirmez). */
    public static function page(PDO $db, string $token, int $now, string $notice = ''): string
    {
        $row = self::find($db, $token);
        $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $date = static fn(string $f, int $t) => (new \DateTimeImmutable('@'.$t))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format($f);
        $css = '<style>:root{--ink:#1f1b2e;--muted:#5b5670;--line:#e4e0f0;--paper:#fff;--bg:#f6f4fb;--accent:#6d28d9}@media (prefers-color-scheme:dark){:root{--ink:#ece9f6;--muted:#a8a3bd;--line:#332d48;--paper:#1b1729;--bg:#120f1c;--accent:#a78bfa}}
*{box-sizing:border-box}body{margin:0;font:15px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--bg);color:var(--ink)}main{max-width:860px;margin:0 auto;padding:20px max(16px,env(safe-area-inset-left))}
.card{background:var(--paper);border:1px solid var(--line);border-radius:16px;padding:16px 18px;margin:12px 0}h1{font-size:1.4rem;margin:.2em 0}h2{font-size:1.05rem;margin:0 0 8px}
.muted{color:var(--muted)}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px 16px}.grid div{min-width:0;overflow-wrap:anywhere}.grid b{display:block;font-size:.78rem;color:var(--muted);font-weight:600}
.warn{border-color:#f59e0b;background:color-mix(in srgb,#f59e0b 10%,var(--paper))}ul{margin:0;padding-left:18px}li{margin:6px 0;overflow-wrap:anywhere}.tag{display:inline-block;font-size:.75rem;padding:1px 8px;border-radius:99px;background:color-mix(in srgb,var(--accent) 14%,var(--paper))}
pre{white-space:pre-wrap;font:inherit;margin:4px 0}label{display:grid;gap:4px;margin:8px 0;font-weight:600}input,textarea{font:inherit;padding:10px;border:1px solid var(--line);border-radius:10px;background:var(--paper);color:var(--ink);width:100%}
button{font:inherit;font-weight:600;padding:10px 18px;border:0;border-radius:12px;background:var(--accent);color:#fff;cursor:pointer}.ok{border-color:#16a34a}.err{border-color:#dc2626}</style>';
        if (!$row || $row['revoked'] || (int)$row['expires_at'] < $now) {
            return '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Vaka paylaşımı</title>'.$css.'</head><body><main><div class="card"><h1>Bağlantı geçersiz</h1><p class="muted">Bu vaka paylaşımının süresi dolmuş veya klinik tarafından geri alınmış.</p></div></main></body></html>';
        }
        $db->prepare('UPDATE clinic_case_share SET views=views+1 WHERE id=?')->execute([$row['id']]);
        $s = json_decode($row['summary'], true) ?: [];
        $p = $s['patient'] ?? [];
        $kv = static function (array $pairs) use ($h): string { $o = ''; foreach ($pairs as $k => $v) if ((string)$v !== '') $o .= '<div><b>'.$h($k).'</b>'.$h($v).'</div>'; return '<div class="grid">'.$o.'</div>'; };
        $html = '<div class="card"><span class="tag">'.$h($s['kind'] ?? 'Sevk').'</span><h1>'.$h($p['name'] ?? '').'</h1><p class="muted">'.$h(($s['clinic']['name'] ?? '').' · '.($s['by'] ?? '').' · '.$date('d.m.Y H:i', (int)$row['created_at'])).' · Geçerlilik: '.$h($date('d.m.Y', (int)$row['expires_at'])).'</p>'
            .$kv(['Tür' => $p['species'] ?? '', 'Irk' => $p['breed'] ?? '', 'Cinsiyet' => $p['sex'] ?? '', 'Doğum' => trim(($p['birth'] ?? '').' '.(($p['birthAccuracy'] ?? '') === 'Tahmini' ? '(tahmini)' : '')), 'Mikroçip' => $p['chip'] ?? '', 'Klinik telefonu' => $s['clinic']['phone'] ?? '']).'</div>';
        if (($p['allergies'] ?? '') !== '' || ($p['chronic'] ?? '') !== '' || ($p['warning'] ?? '') !== '') $html .= '<div class="card warn"><h2>Uyarılar</h2>'.$kv(['Alerjiler' => $p['allergies'] ?? '', 'Kronik hastalıklar' => $p['chronic'] ?? '', 'Kritik uyarı' => $p['warning'] ?? '']).'</div>';
        if (($s['note'] ?? '') !== '') $html .= '<div class="card"><h2>Hekim notu</h2><pre>'.$h($s['note']).'</pre></div>';
        $sec = static function (string $title, array $rows, callable $fn) use ($h): string { if (!$rows) return ''; return '<div class="card"><h2>'.$h($title).'</h2><ul>'.implode('', array_map($fn, $rows)).'</ul></div>'; };
        $html .= $sec('Muayeneler', $s['exams'] ?? [], static function ($e) use ($h) {
            $v = []; foreach ($e['vitals'] ?? [] as $k => $x) $v[] = $k.' '.$x;
            return '<li><b>'.$h($e['date']).' · '.$h($e['title']).'</b>'.($e['signed'] ? ' <span class="tag">imzalı</span>' : '').($v ? '<div class="muted">'.$h(implode(' · ', $v)).'</div>' : '')
                .(($e['complaint'] ?? '') !== '' ? '<pre>Anamnez: '.$h($e['complaint']).'</pre>' : '').(($e['findings'] ?? '') !== '' ? '<pre>Bulgular: '.$h($e['findings']).'</pre>' : '')
                .(($e['problems'] ?? '') !== '' ? '<pre>Problemler: '.$h($e['problems']).'</pre>' : '').(($e['assessment'] ?? '') !== '' ? '<pre>Değerlendirme: '.$h($e['assessment']).'</pre>' : '')
                .(($e['differentials'] ?? '') !== '' ? '<pre>Ayırıcı tanı: '.$h($e['differentials']).'</pre>' : '').(($e['plan'] ?? '') !== '' ? '<pre>Plan: '.$h($e['plan']).'</pre>' : '').'</li>';
        });
        $html .= $sec('Tetkikler', $s['labs'] ?? [], static fn($l) => '<li><b>'.$h($l['date']).' · '.$h($l['title']).'</b> <span class="muted">'.$h($l['kind']).'</span>'.(($l['values'] ?? '') !== '' ? '<pre>'.$h($l['values']).'</pre>' : '').(($l['result'] ?? '') !== '' ? '<pre>'.$h($l['result']).'</pre>' : '').'</li>');
        $html .= $sec('İlaçlar / reçeteler', $s['prescriptions'] ?? [], static fn($r) => '<li><b>'.$h($r['drug']).'</b> · '.$h(trim($r['dose'].' '.$r['route'].' '.$r['frequency'].' '.$r['duration'])).' <span class="muted">'.$h($r['date']).'</span></li>');
        $html .= $sec('Aşı ve takipler', $s['vaccines'] ?? [], static fn($f) => '<li>'.$h($f['date']).' · '.$h($f['title']).' <span class="muted">'.$h($f['kind'].' · '.$f['status']).'</span></li>');
        $html .= $sec('Kilo geçmişi', $s['weights'] ?? [], static fn($w) => '<li>'.$h($w['date']).' · '.$h($w['weight']).' kg</li>');
        $replies = json_decode($row['replies'] ?: '[]', true) ?: [];
        if ($replies) $html .= '<div class="card"><h2>Yazılan görüşler</h2><ul>'.implode('', array_map(static fn($r) => '<li><b>'.$h($r['name']).($r['clinic'] !== '' ? ' · '.$h($r['clinic']) : '').'</b> <span class="muted">'.$h($date('d.m.Y H:i', (int)$r['at'])).'</span><pre>'.$h($r['text']).'</pre></li>', $replies)).'</ul></div>';
        $html .= ($notice !== '' ? '<div class="card '.($notice === 'ok' ? 'ok' : 'err').'">'.($notice === 'ok' ? 'Görüşünüz kliniğe iletildi. Teşekkür ederiz.' : $h($notice)).'</div>' : '')
            .'<form class="card" method="post"><h2>Görüşünüzü yazın</h2><p class="muted">Yanıtınız yalnız bu vakayı paylaşan kliniğe iletilir.</p><label>Adınız soyadınız<input name="name" maxlength="120" required autocomplete="name"></label><label>Kliniğiniz<input name="clinic" maxlength="160" autocomplete="organization"></label><label>Görüş ve öneriniz<textarea name="text" rows="6" maxlength="4000" required></textarea></label><button type="submit">Kliniğe gönder</button></form>'
            .'<p class="muted" style="font-size:.8rem">Bu sayfa hasta bilgisi içerir; yalnız size iletilmiştir. Kişisel veriler 6698 sayılı KVKK kapsamında korunur.</p>';
        return '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Vaka · '.$h($p['name'] ?? '').'</title>'.$css.'</head><body><main>'.$html.'</main></body></html>';
    }
}
