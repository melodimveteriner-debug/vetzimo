<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

require_once __DIR__.'/CareTeam.php';
require_once __DIR__.'/PatientIdentity.php';
require_once __DIR__.'/UiLocale.php';

use PDO;
use RuntimeException;

/**
 * Acil QR kartı: hastanın alerji, kronik hastalık, kritik uyarı, son ilaçları ve klinik/sahip iletişimi tek bir
 * QR ile açılan salt okunur sayfada. Kart klinik veya hasta sahibi tarafından oluşturulur, istenince iptal edilir.
 * Sayfa her açılışta güncel kaydı gösterir (kopya tutulmaz); vefat/birleştirilmiş hastada kart kapanır.
 */
final class EmergencyCard
{
    public function __construct(private PDO $db) {}

    public function ensure(): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS clinic_emergency_card (
            partner_id char(32) NOT NULL, patient_id varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            token varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE, show_owner tinyint(1) NOT NULL DEFAULT 1,
            created_by varchar(160) NOT NULL DEFAULT '', created_at int unsigned NOT NULL, views int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (partner_id, patient_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function current(string $partner, string $patient): ?array
    {
        $q = $this->db->prepare('SELECT token, show_owner, created_at, views FROM clinic_emergency_card WHERE partner_id=? AND patient_id=?');
        $q->execute([$partner, $patient]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Klinik (patients yetkisi) veya hasta sahibi (kendi / bakım verdiği hasta) için kart işlemleri. */
    public function act(object $state, array $actor, string $patient, ?object $in, int $now, string $origin): array
    {
        $this->ensure();
        if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $patient)) throw new RuntimeException('Hasta seçin.', 422);
        $partner = (string)$actor['partner_id'];
        $p = null; foreach ($state->patients ?? [] as $x) if ($x->id === $patient) $p = $x;
        if (!$p) throw new RuntimeException('Hasta bulunamadı.', 404);
        if (($actor['role'] ?? '') === 'customer') {
            $shared = CareTeam::portalPatients($this->db, $partner, (string)$actor['customer_id'], $now);
            if (($p->owner ?? '') !== $actor['customer_id'] && !isset($shared[$patient])) throw new RuntimeException('Bu hastaya erişiminiz yok.', 403);
            if (PatientIdentity::hiddenFromOwner($p)) throw new RuntimeException('Hasta bulunamadı.', 404);
        } elseif (!ClinicAccess::allowed($actor, 'patients', $in !== null)) throw new RuntimeException('Hasta kayıtları için yetkiniz yok.', 403);
        $action = $in === null ? 'get' : (string)($in->action ?? '');
        if ($action === 'create') {
            if (PatientIdentity::inactive($p)) throw new RuntimeException('Pasif veya vefat etmiş hasta için acil kartı oluşturulamaz.', 422);
            $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
            $this->db->prepare('INSERT INTO clinic_emergency_card(partner_id,patient_id,token,show_owner,created_by,created_at) VALUES (?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE token=VALUES(token), show_owner=VALUES(show_owner), created_by=VALUES(created_by), created_at=VALUES(created_at), views=0')
                ->execute([$partner, $patient, $token, ($in->showOwner ?? true) ? 1 : 0, mb_substr((string)(($actor['name'] ?? '') ?: ($actor['identifier'] ?? '')), 0, 160), $now]);
        } elseif ($action === 'revoke') {
            $this->db->prepare('DELETE FROM clinic_emergency_card WHERE partner_id=? AND patient_id=?')->execute([$partner, $patient]);
        } elseif ($action !== 'get') throw new RuntimeException('İşlem geçersiz.', 422);
        $c = $this->current($partner, $patient);
        return $c ? ['active' => true, 'url' => rtrim($origin, '/').'/acil/'.$c['token'], 'showOwner' => (bool)$c['show_owner'], 'createdAt' => (int)$c['created_at'], 'views' => (int)$c['views'], 'name' => $p->name ?? '']
            : ['active' => false, 'name' => $p->name ?? ''];
    }

    public static function page(PDO $db, WorkspaceRepository $repo, string $token, int $now, string $lang = 'tr'): string
    {
        $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        // Kartı bulan kişi farklı dilde olabilir: sabit etiketler ui-copy sözlüğünden çevrilir (kayıt içeriği olduğu gibi kalır).
        $dict = [];
        if ($lang !== 'tr' && in_array($lang, UiLocale::LANGUAGES, true) && is_file($f = dirname(__DIR__).'/public/ui-copy/'.$lang.'.json')) $dict = json_decode((string)file_get_contents($f), true) ?: [];
        if (!$dict) $lang = 'tr';
        $t = static fn(string $v) => $dict[$v] ?? $v;
        $dir = $lang === 'fa' ? 'rtl' : 'ltr';
        $css = '<style>:root{--ink:#1f1b2e;--muted:#5b5670;--line:#e4e0f0;--paper:#fff;--bg:#fff5f5;--red:#b91c1c}@media (prefers-color-scheme:dark){:root{--ink:#ece9f6;--muted:#a8a3bd;--line:#332d48;--paper:#1b1729;--bg:#160b0d;--red:#f87171}}
*{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--bg);color:var(--ink)}main{max-width:640px;margin:0 auto;padding:16px max(16px,env(safe-area-inset-left))}
.head{background:var(--red);color:#fff;border-radius:16px;padding:14px 16px}.head h1{margin:0;font-size:1.5rem}.head p{margin:2px 0 0;opacity:.9}.card{background:var(--paper);border:1px solid var(--line);border-radius:16px;padding:14px 16px;margin:12px 0}
h2{font-size:1rem;margin:0 0 6px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:6px 14px}.grid div{min-width:0;overflow-wrap:anywhere}.grid b{display:block;font-size:.75rem;color:var(--muted)}
.alert{border-color:var(--red)}.alert h2{color:var(--red)}a.call{display:block;text-align:center;font-weight:700;padding:12px;border-radius:12px;background:var(--red);color:#fff;text-decoration:none;margin-top:8px}ul{margin:0;padding-left:18px}.muted{color:var(--muted);font-size:.85rem}</style>';
        $wrap = static fn(string $body) => '<!doctype html><html lang="'.$lang.'" dir="'.$dir.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>'.$h($t('Acil durum kartı')).'</title>'.$css.'</head><body><main>'.$body.'</main></body></html>';
        if (!preg_match('/\A[A-Za-z0-9_-]{16,64}\z/', $token)) return $wrap('<div class="card"><h1>'.$h($t('Kart bulunamadı')).'</h1></div>');
        try { $q = $db->prepare('SELECT * FROM clinic_emergency_card WHERE token=?'); $q->execute([$token]); $c = $q->fetch(PDO::FETCH_ASSOC); }
        catch (\PDOException) { $c = false; }
        if (!$c) return $wrap('<div class="card"><h1>'.$h($t('Kart geçersiz')).'</h1><p class="muted">'.$h($t('Bu acil durum kartı iptal edilmiş veya bulunamadı.')).'</p></div>');
        $state = $repo->load('partner:'.$c['partner_id'])['state'];
        $p = null; foreach ($state->patients ?? [] as $x) if ($x->id === $c['patient_id']) $p = $x;
        if (!$p || PatientIdentity::inactive($p)) return $wrap('<div class="card"><h1>'.$h($t('Kart kullanılamıyor')).'</h1><p class="muted">'.$h($t('Bu hasta için acil kartı artık geçerli değil.')).'</p></div>');
        $db->prepare('UPDATE clinic_emergency_card SET views=views+1 WHERE token=?')->execute([$token]);
        $owner = null; foreach ($state->clients ?? [] as $x) if ($x->id === ($p->owner ?? '')) $owner = $x;
        $branch = null; foreach ($state->branches ?? [] as $b) if ($b->id === ($p->branch ?? '')) $branch = $b;
        $q = $db->prepare('SELECT name, phone FROM partner_account WHERE id=?'); $q->execute([$c['partner_id']]); $clinic = $q->fetch(PDO::FETCH_ASSOC) ?: ['name' => '', 'phone' => ''];
        $phone = (string)($branch->phone ?? '') ?: (string)$clinic['phone'];
        $from = (new \DateTimeImmutable('@'.$now))->modify('-30 days')->format('Y-m-d');
        $meds = [];
        foreach ($state->prescriptions ?? [] as $r) if (($r->patient ?? '') === $p->id && (string)($r->date ?? '') >= $from) $meds[] = trim(($r->drug ?? '').' · '.($r->dose ?? '').' '.($r->frequency ?? ''));
        $age = '';
        if (!empty($p->birth) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string)$p->birth)) { $d = (new \DateTimeImmutable($p->birth))->diff(new \DateTimeImmutable('@'.$now)); $age = $d->y > 0 ? $d->y.' '.$t('yaş') : $d->m.' '.$t('ay'); }
        $kv = static function (array $pairs) use ($h): string { $o = ''; foreach ($pairs as $k => $v) if ((string)$v !== '') $o .= '<div><b>'.$h($k).'</b>'.$h($v).'</div>'; return '<div class="grid">'.$o.'</div>'; };
        $html = '<div class="head"><h1>'.$h($p->name ?? '').'</h1><p>'.$h($t('ACİL DURUM KARTI')).' · '.$h($clinic['name']).'</p></div>';
        $html .= '<div class="card">'.$kv([$t('Tür') => $t((string)($p->species ?? '')), $t('Irk') => $p->breed ?? '', $t('Cinsiyet') => $t((string)($p->sex ?? '')), $t('Yaş') => $age, $t('Kısırlaştırma') => $t((string)($p->neutered ?? '')), $t('Mikroçip') => $p->chip ?? '', $t('Kilo') => ($p->weight ?? '') !== '' ? $p->weight.' kg' : '']).'</div>';
        if (($p->allergies ?? '') !== '' || ($p->chronic ?? '') !== '' || ($p->warning ?? '') !== '') $html .= '<div class="card alert"><h2>⚠ '.$h($t('Önemli sağlık bilgileri')).'</h2>'.$kv([$t('Alerjiler') => $p->allergies ?? '', $t('Kronik hastalıklar') => $p->chronic ?? '', $t('Kritik uyarılar') => $p->warning ?? '']).'</div>';
        if ($meds) $html .= '<div class="card"><h2>'.$h($t('Son 30 gündeki ilaçlar')).'</h2><ul>'.implode('', array_map(static fn($m) => '<li>'.$h($m).'</li>', array_slice(array_unique($meds), 0, 10))).'</ul></div>';
        $html .= '<div class="card"><h2>'.$h($t('İletişim')).'</h2>'.$kv([$t('Klinik') => $clinic['name'], $t('Klinik telefonu') => $phone] + ($c['show_owner'] && $owner ? [$t('Sahip') => $owner->name ?? '', $t('Sahip telefonu') => $owner->phone ?? ''] : []))
            .($phone !== '' ? '<a class="call" href="tel:'.$h(preg_replace('/[^0-9+]/', '', $phone)).'">'.$h($t('Kliniği ara')).'</a>' : '').($c['show_owner'] && $owner && ($owner->phone ?? '') !== '' ? '<a class="call" href="tel:'.$h(preg_replace('/[^0-9+]/', '', (string)$owner->phone)).'">'.$h($t('Sahibini ara')).'</a>' : '').'</div>';
        $html .= '<p class="muted">'.$h($t('Bu bilgiler klinik kaydından anlık olarak gösterilir. Kayıp bir hayvan bulduysanız lütfen sahibini veya kliniği arayın.')).'</p>';
        return $wrap($html);
    }
}
