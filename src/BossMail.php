<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Günlük patron raporu e-postası: Patron Ekranı'nın (BossBoard) o günkü verisi, önce tüm klinik toplamı sonra şube şube,
 * bayi yöneticisine her gün belirlenen saatte (varsayılan 20:00) tek e-posta olarak gider.
 *
 * - Ayar: Ayarlar › Bildirimler › E-posta ayarları › "Günlük patron raporu" (aç/kapa + saat). ClinicMailPrefs::boss.
 * - Yalnız Patron Ekranı paketinde açık, süresi geçerli bayilere gider; rakamlar ekrandaki hesaplamanın aynısıdır
 *   (yeni hesap yok, BossBoard::overview tazelenerek çağrılır).
 * - Bayi başına günde bir: gün, clinic_mail_pref.last_boss üzerinde karşılaştır-ve-yaz ile atomik sahiplenilir; aynı anda
 *   çalışan iki görev aynı raporu iki kez göndermez. Gönderilemezse (sağlayıcı kotası) sonraki çalışmada yeniden denenir;
 *   diğer hatalarda en fazla 3 deneme yapılır. Saati geçmiş ama gönderilmemiş rapor aynı gün içinde yine gider; ertesi
 *   güne taşınmaz.
 * - Binlerce bayide görev süre bütçesiyle çalışır: sırası gelenlerin bir kısmını gönderir, kalanlar sonraki çalışmaya kalır.
 */
final class BossMail
{
    private const TZ = 'Europe/Istanbul';
    private const MAX_TRIES = 3;

    public function __construct(private readonly PDO $db) {}

    private static function local(int $now): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone(self::TZ));
    }

    /** Sırası gelmiş (saati geçmiş, bugün gönderilmemiş, raporu açık) bayiler. */
    public function due(int $now, int $limit = 200): array
    {
        (new ClinicMailPrefs($this->db))->ensure();
        $local = self::local($now);
        $today = $local->format('Y-m-d');
        $q = $this->db->prepare("SELECT p.id FROM partner_account p LEFT JOIN clinic_mail_pref m ON m.partner_id=p.id
            WHERE p.active=1 AND COALESCE(m.boss_on,1)=1 AND COALESCE(m.boss_at,?)<=?
              AND COALESCE(m.last_boss,'')<>? AND COALESCE(m.last_boss,'')<>?
              AND EXISTS (SELECT 1 FROM identity_membership d WHERE d.partner_id=p.id AND d.role='dealer' AND d.status='active')
            ORDER BY p.id LIMIT ".max(1, min(2000, $limit)));
        $q->execute([ClinicMailPrefs::DEFAULT_BOSS, $local->format('H:i'), $today, $today.'#'.self::MAX_TRIES]);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Sırası gelen bayilere raporu gönderir. $recipient(partner) => [Notifications, e-posta, klinik adı].
     * @return array{sent:int,skipped:int,failed:int,left:int}
     */
    public function run(callable $recipient, string $origin, int $now, float $budget = 200.0, int $limit = 200): array
    {
        $started = microtime(true);
        $stats = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'left' => 0];
        try { $partners = $this->due($now, $limit); } catch (\PDOException) { return $stats; }
        foreach ($partners as $i => $partner) {
            if (microtime(true) - $started > $budget) { $stats['left'] = count($partners) - $i; break; }
            $stats[$this->one((string)$partner, $recipient, $origin, $now)]++;
        }
        return $stats;
    }

    /** Tek bayi: 'sent' · 'skipped' (gönderilecek bir şey yok, bugün için kapandı) · 'failed' (yeniden denenecek). */
    public function one(string $partner, callable $recipient, string $origin, int $now): string
    {
        $prefs = new ClinicMailPrefs($this->db);
        $prefs->ensure();
        $today = self::local($now)->format('Y-m-d');
        $p = $prefs->load($partner);
        $this->db->prepare('INSERT IGNORE INTO clinic_mail_pref(partner_id,prefs,updated_at,boss_on,boss_at) VALUES (?,?,?,?,?)')
            ->execute([$partner, json_encode($p), $now, $p['boss']['on'] ? 1 : 0, $p['boss']['at']]);
        $q = $this->db->prepare('SELECT last_boss FROM clinic_mail_pref WHERE partner_id=?');
        $q->execute([$partner]);
        $previous = (string)$q->fetchColumn();
        if ($previous === $today || $previous === $today.'#'.self::MAX_TRIES) return 'skipped';
        // Karşılaştır-ve-yaz: aynı anda çalışan ikinci görev 0 satır günceller ve çekilir.
        $claim = $this->db->prepare('UPDATE clinic_mail_pref SET last_boss=? WHERE partner_id=? AND last_boss=?');
        $claim->execute([$today, $partner, $previous]);
        if ($claim->rowCount() !== 1) return 'skipped';
        $tries = str_starts_with($previous, $today.'#') ? (int)substr($previous, 11) : 0;
        $retry = function (bool $count) use ($partner, $today, $previous, $tries): void {
            $this->db->prepare('UPDATE clinic_mail_pref SET last_boss=? WHERE partner_id=? AND last_boss=?')
                ->execute([$count ? $today.'#'.min(self::MAX_TRIES, $tries + 1) : $previous, $partner, $today]);
        };
        try {
            $actor = $this->actor($partner, $now);
            if ($actor === null) return 'skipped';
            [$mailer, $email] = $recipient($partner);
            if (!$mailer || !$email) return 'skipped';
            [$subject, $body] = $this->compose($actor, $origin, $now);
            $mailer->send('smtp', $email, $subject, $body, true);
            return 'sent';
        } catch (\Throwable $e) {
            // Sağlayıcı kotası (429) deneme sayılmaz; diğer hatalar en fazla 3 kez denenir.
            $retry($e->getCode() !== 429);
            if ($e->getCode() !== 429) error_log('VetZimo patron raporu e-postası yeniden denenecek: '.get_class($e));
            return 'failed';
        }
    }

    /** Zamanlanmış görev için bayi yöneticisi kimliği (oturum çerezi yok): etkin üyelik + geçerli paket + Patron Ekranı izni. */
    private function actor(string $partner, int $now): ?array
    {
        $q = $this->db->prepare("SELECT m.id AS membership_id,m.account_id,m.partner_id,m.role,m.branch_id,m.customer_id,m.modules,m.name,
                a.identifier,a.kind,p.name AS partner_name
            FROM identity_membership m JOIN identity_account a ON a.id=m.account_id AND a.blocked=0
            JOIN partner_account p ON p.id=m.partner_id AND p.active=1
            WHERE m.partner_id=? AND m.role='dealer' AND m.status='active' ORDER BY m.id LIMIT 1");
        $q->execute([$partner]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        // Süresi biten bayiye (abonelik kaydı olup bugünü kapsamayan) rapor gitmez.
        try {
            $day = self::local($now)->format('Y-m-d');
            $s = $this->db->prepare('SELECT COUNT(*) AS n, SUM(starts_on<=? AND ends_on>=?) AS live FROM clinic_subscription WHERE partner_id=?');
            $s->execute([$day, $day, $partner]);
            $sub = $s->fetch(PDO::FETCH_ASSOC);
            if ((int)($sub['n'] ?? 0) > 0 && (int)($sub['live'] ?? 0) === 0) return null;
        } catch (\PDOException) {}
        $actor = (new Commerce($this->db))->packageActor($row);
        return ClinicAccess::feature($actor, 'bossBoard') ? $actor : null;
    }

    private static function tl(int $kurus): string
    {
        return number_format($kurus / 100, 2, ',', '.').' ₺';
    }

    private static function pct(int $now, int $before): string
    {
        if ($before <= 0) return '';
        $d = ($now - $before) * 100 / $before;
        return ' ('.($d >= 0 ? '+' : '').number_format($d, 1, ',', '.').'% dünkü güne göre)';
    }

    /** Uyarı anahtarlarının e-postadaki Türkçe karşılığı (ekrandaki uyarılarla aynı kurallar). */
    private static function alert(array $a): string
    {
        $n = (int)($a['n'] ?? 0); $amt = self::tl(abs((int)($a['amount'] ?? 0))); $br = ($a['branch'] ?? '') !== '' ? $a['branch'].': ' : '';
        return match ($a['key']) {
            'debt90' => '90 günden eski alacak: '.$amt,
            'overdueVaccines' => $n.' hastanın aşısı gecikmiş',
            'idleStock' => $n.' üründe hareketsiz stok ('.$amt.')',
            'loss' => 'Son 30 günde zarar: '.$amt,
            'noshowToday' => 'Bugün gelmeyen randevu: '.$n,
            'weekDrop' => 'Son 7 gün cirosu önceki haftaya göre %'.$n.' düştü',
            'cashDiff' => $br.'Kasa sayım farkı '.$amt,
            'cashUncounted' => $br.$n.' kasada gün sonu sayımı yapılmadı',
            'leavePending' => 'Onay bekleyen izin talebi: '.$n,
            'staffAbsent' => 'Vardiyasına gelmeyen personel: '.$n,
            'staffLate' => 'Geç kalan personel: '.$n,
            'queueLong' => $br.'Sırada en uzun bekleme '.$n.' dk',
            'packsExpiring' => $n.' aşı paketinin süresi yakında doluyor',
            default => (string)$a['key'],
        };
    }

    /** Bir kapsamın (tüm klinik ya da tek şube) satırları. */
    private static function section(array $o): array
    {
        $l = [];
        $f = $o['finance'] ?? null;
        if ($f) {
            $t = $f['today'];
            $l[] = 'Bugünkü ciro (tahsilat): '.self::tl((int)$t['revenue']).self::pct((int)$t['revenue'], (int)($f['yesterday']['revenue'] ?? 0));
            $l[] = 'Satış sayısı: '.(int)$t['count'].' · Ortalama sepet: '.self::tl((int)($t['avgTicket'] ?? 0)).' · Kâr: '.self::tl((int)$t['profit']);
            if ((int)($t['expenses'] ?? 0) > 0) $l[] = 'Bugünkü giderler: '.self::tl((int)$t['expenses']);
            $ap = $t['appointments'] ?? [];
            $l[] = 'Randevular: '.(int)($ap['total'] ?? 0).' (tamamlanan '.(int)($ap['done'] ?? 0).', gelmeyen '.(int)($ap['noshow'] ?? 0).', iptal '.(int)($ap['cancel'] ?? 0).')';
            $l[] = 'Muayene: '.(int)($t['exams'] ?? 0).' · Müşteri: '.(int)($t['customers'] ?? 0).' (yeni '.(int)($t['newCustomers'] ?? 0).')';
            if (!empty($f['methodsToday'])) $l[] = 'Ödeme yöntemleri: '.implode(', ', array_map(static fn($m) => $m['name'].' '.self::tl((int)$m['amount']), $f['methodsToday']));
            $m = $f['mtd'];
            $l[] = 'Bu ay: '.self::tl((int)$m['revenue']).' ('.(int)$m['days'].'/'.(int)$m['monthDays'].' gün)'.((int)($m['forecast'] ?? 0) > 0 ? ' · Ay sonu tahmini: '.self::tl((int)$m['forecast']) : '');
            if ((int)($o['target']['amount'] ?? 0) > 0) $l[] = 'Ay hedefi: '.self::tl((int)$o['target']['amount']).' · Gerçekleşme %'.number_format((float)($o['target']['progress'] ?? 0), 1, ',', '.');
            if ((int)$f['debt']['total'] > 0) $l[] = 'Açık alacak: '.self::tl((int)$f['debt']['total']).' ('.(int)$f['debt']['count'].' müşteri)';
            if (!empty($f['staff'])) $l[] = 'Personel (30 gün): '.implode(', ', array_map(static fn($s) => $s['name'].' '.self::tl((int)$s['revenue']), array_slice($f['staff'], 0, 3)));
        }
        $c = $o['cash'] ?? null;
        // Boş bölümler yazılmaz: kasası, vardiya planı ya da aşı paketi olmayan klinikte sıfır satırı kalabalık yapar.
        if ($c && array_sum(array_map(static fn($r) => (int)$r['boxes'], $c['rows'])) > 0) {
            $l[] = 'Kasalar: toplam '.self::tl((int)$c['total']);
            foreach ($c['rows'] as $r) if ((int)$r['boxes'] > 0) $l[] = '   '.($r['name'] ?: 'Şube').': '.self::tl((int)$r['total']).' · sayılan '.(int)$r['counted'].'/'.(int)$r['boxes'].((int)$r['diff'] !== 0 ? ' · fark '.self::tl((int)$r['diff']) : '');
        }
        $h = $o['hr'] ?? null;
        if ($h && ((int)$h['members'] > 0 && (count($h['onShift']) + count($h['onLeave']) + (int)$h['clockedIn'] + (int)$h['pending']) > 0)) $l[] = 'Ekip: '.count($h['onShift']).' vardiyada, '.(int)$h['clockedIn'].' içeride, '.count($h['onLeave']).' izinli, '.(int)$h['late'].' geç, '.(int)$h['absent'].' gelmedi'.((int)$h['pending'] > 0 ? ', '.(int)$h['pending'].' bekleyen izin talebi' : '');
        $q = $o['queue'] ?? null;
        if ($q && $q['rows'] && array_sum(array_column($q['rows'], 'total')) > 0) {
            $tot = array_sum(array_column($q['rows'], 'total')); $done = array_sum(array_column($q['rows'], 'done'));
            $l[] = 'Sıramatik: '.$tot.' sıra numarası, '.$done.' tamamlandı';
        }
        $p = $o['packs'] ?? null;
        if (is_array($p) && ((int)($p['active'] ?? 0) + (int)($p['monthCount'] ?? 0)) > 0) $l[] = 'Aşı paketleri: '.(int)$p['active'].' etkin'.((int)($p['expiringSoon'] ?? 0) > 0 ? ', '.(int)$p['expiringSoon'].' paketin süresi yakında doluyor' : '');
        if (($o['score']['value'] ?? null) !== null) $l[] = 'Klinik sağlık puanı: '.(int)$o['score']['value'].'/100';
        if (!empty($o['alerts'])) {
            $l[] = 'Dikkat:';
            foreach (array_slice($o['alerts'], 0, 8) as $a) $l[] = '   • '.self::alert($a);
        }
        if (!$l) $l[] = 'Bugün için kayıt yok.';
        return $l;
    }

    /** @return array{0:string,1:string} [konu, gövde] */
    public function compose(array $actor, string $origin, int $now): array
    {
        $board = new BossBoard($this->db);
        $all = $board->overview($actor, ['branch' => '', 'fresh' => '1'], $now);
        $date = self::local($now)->format('d.m.Y');
        $clinic = (string)($actor['partner_name'] ?? '');
        $base = rtrim($origin, '/');
        $lines = [($clinic !== '' ? $clinic.' · ' : '').'Günlük patron raporu · '.$date, '',
            '══ TÜM KLİNİK'.(count($all['branches']) > 1 ? ' ('.count($all['branches']).' şube)' : '').' ══', ...self::section($all), ''];
        $sites = $all['branches'];
        if (count($sites) > 1) {
            $league = array_column($all['finance']['branchLeague'] ?? [], null, 'id');
            foreach ($sites as $s) {
                $lines[] = '── '.$s['name'].' ──';
                try {
                    $one = $board->overview($actor, ['branch' => $s['id'], 'fresh' => '1'], $now);
                    array_push($lines, ...self::section($one));
                } catch (\RuntimeException $e) {
                    if (!in_array((int)$e->getCode(), [403, 404, 409], true)) throw $e;
                    $lg = $league[$s['id']] ?? null;
                    $lines[] = $lg ? 'Bugünkü ciro: '.self::tl((int)$lg['revenue']).' · Satış: '.(int)$lg['count'] : 'Şube özeti şu anda hazırlanamadı.';
                }
                $lines[] = '';
            }
        }
        $lines[] = 'Patron Ekranı: '.$base.'/clinic#patron-ekrani';
        $lines[] = 'Bu raporun saatini değiştirmek ya da kapatmak için: Ayarlar › Bildirimler › E-posta ayarları › Günlük patron raporu ('.$base.'/clinic#bildirim-epostasi)';
        $rev = (int)($all['finance']['today']['revenue'] ?? 0);
        return ['VetZimo — Günlük patron raporu '.$date.($all['finance'] ? ' · '.self::tl($rev) : ''), implode("\n", $lines)];
    }
}
